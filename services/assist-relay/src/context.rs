//! Building what a model reads: the pack's template for the meeting type with every block filled, in the template's
//! cache order, and cut into segments at the blocks:
//!
//! 1. the system rules (cache point; the same for every session), the meeting's lines and the brief, Your
//!    preparation (pack 2.1), the documents, the project memory (cache point), then the facts ledger and the running
//!    summary;
//! 2. the older transcript in blocks of about 1,500 tokens (cache point after the last full block);
//! 3. the last turns word for word, "Now" (hint level and language help), and the question.
//!
//! Everything above the question changes rarely and a full transcript block never changes again, so each request
//! re-reads most of its input from the provider's cache. Fast mode leaves the older blocks out; every mode gets the
//! facts and the summary. With a preparation, the fast answer route reads it in place of the documents ([`Reader`]);
//! Go deeper reads both. Joined, the segments are exactly what the server's renderer makes of the same blocks.

use std::fmt;
use std::fmt::Write as _;

use crate::config::{ContextConfig, TranscriptScope};
use crate::domain::{AnswerLanguage, Channel, HintLevel, LanguageHelp};
use crate::pack::{NONE, Pack};
use crate::protocol::{Brief, Document, Fact, PrepPack};
use crate::text::estimate_tokens;

/// The relay's own lines for asks the pack has no wording for (help now and the rewrites).
pub mod asks {
    pub const PARTIAL: &str = "(Them may still be finishing this sentence.)";
    pub const HELP_NOW: &str = "(Me asked for help now: suggest what Me can say next.)";
    pub const HELP_NOW_OPENING: &str =
        "(Me asked for help now, before Them said anything: suggest how Me can open the call, from the brief.)";
    pub const REGENERATE: &str = "Write a different suggestion for these words. Do not repeat the previous one.";
    pub const SHORTER: &str = "Make the previous suggestion shorter: the first line only, at most 12 words, and at most one bullet.";
    pub const SHORTER_NATURAL: &str = "Make the previous suggestion shorter: keep its main point, in 1 or 2 short sentences.";
    pub const FORMAL: &str = "Rewrite the previous suggestion in a more formal, polite tone. Keep the same facts; do not make it longer.";
    pub const DETAILED: &str =
        "Make the previous suggestion more detailed: add the reason, or one example or number from the brief, the documents or the call.";
    pub const DEEPER: &str = "Go deeper on the previous suggestion: explain how and why, from the brief, the documents, the project memory and the call.";
    pub const SIMPLER: &str = "Say the previous suggestion again in simpler words, for someone still learning English.";
    pub const HUMANIZE: &str = "Rewrite the previous suggestion the way Me would say it out loud: one short spoken paragraph, in Me's own voice.";
    /// `{language}` is "Urdu", "Roman Urdu" or "Arabic".
    pub const TRANSLATE: &str =
        "Explain the previous suggestion in {language} in one or two simple lines, then give the English line to say.";
    /// The Now block of a rewrite, in place of the pack's (which asks for a new answer or SKIP, in the hint level's
    /// shape). `{target}` is one of the `REWRITE_*` lines.
    pub const REWRITE_NOW: &str = "\n\n## Now\nRewrite the previous suggestion below. This is not a new answer: do not \
output SKIP, keep its facts, and add nothing that is not in the brief, the documents or the call.\n{target}\n\n\
## The suggestion to rewrite\nWhat Them said, the previous suggestion, and what Me asked for.\n\n";
    // The rewrite targets. `{language}` is the answer language ("English", "Roman Urdu", "Urdu", "Arabic").
    pub const REWRITE_REGENERATE: &str =
        "Language: {language}. Write a different suggestion with the same shape as the previous one: a first line of at most 20 words, at most 2 bullets with the key words in **bold**, at most 35 words in all.";
    /// The natural style: a different suggestion in the same spoken paragraph.
    pub const REWRITE_REGENERATE_NATURAL: &str = "Language: {language}. Write a different answer in the natural style: start with \
the point, 2 to 4 short spoken sentences, at most 45 words, first person, with contractions, 2 to 4 key words in ⟦ ⟧, and no question \
back. No bullets, no bold, no headings, no lists.";
    /// Said right after "Hint level: natural", so the paragraph is asked for before anything else in Now.
    pub const NATURAL_NOW: &str =
        " (one spoken paragraph of plain sentences with 2 to 4 key words in ⟦ ⟧: no bullets, no bold, no headings, no lists)";
    pub const REWRITE_SHORTER: &str = "Language: {language}. Only a first line of at most 12 words, and at most one bullet.";
    pub const REWRITE_SHORTER_NATURAL: &str = "Language: {language}. The natural style, shorter: 1 or 2 short sentences, at most \
20 words in all, with the main point and 2 or 3 key words in ⟦ ⟧. No bullets, no bold, no question back.";
    pub const REWRITE_FORMAL: &str = "Language: {language}. A formal, polite tone; the same shape and length as the previous suggestion.";
    pub const REWRITE_FORMAL_NATURAL: &str = "Language: {language}. A professional, polite tone, still spoken and plain: the \
same facts, 2 to 4 sentences, at most 45 words, 2 to 4 key words in ⟦ ⟧. Start with the point. No bullets, no bold, no question back.";
    pub const REWRITE_DETAILED: &str = "Language: {language}. A first line Me can say at once, then at most 4 bullets with the key words in **bold**: \
the reason, and one concrete example or number from the brief, the documents or the call when there is one. At most 70 words in all.";
    pub const REWRITE_DETAILED_NATURAL: &str = "Language: {language}. More detail in the natural style: 4 to 6 spoken \
sentences, at most 90 words in all, with one concrete example from the brief, the documents or the call, and 2 to 4 key words in ⟦ ⟧. \
Start with the point; plain sentences in one paragraph, no bullets, no bold, no question back.";
    pub const REWRITE_DEEPER: &str = "Language: {language}. Go deeper: lean on the brief, the documents and the project memory, \
and explain how and why, with one concrete example. Spoken sentences first, at most 160 words in all, with 2 to 4 key words in ⟦ ⟧, \
no bullets and no bold. When code helps, put it after the spoken part: a line \"Code:\", then the code, at most 15 lines.";
    /// `{simple}` is "Simple English" for an English answer, "Simple, everyday words" otherwise.
    pub const REWRITE_SIMPLER: &str = "Language: {language}. {simple}: short, common words (A2 to B1 level), 2 to 4 sentences \
of at most 12 words each, at most 45 words in all, the same facts, 2 to 4 key words in ⟦ ⟧. Start with the point. No bullets, no \
bold, no question back.";
    pub const REWRITE_HUMANIZE: &str = "Language: {language}. Rewrite it in the natural style. Start with the point: 2 to 4 \
short spoken sentences, at most 45 words, first person, with contractions, 2 to 4 key words in ⟦ ⟧, and no question back. No filler \
opener, no bullets, no bold, no lists.";
    /// `{language}` is "Urdu", "Roman Urdu" or "Arabic".
    pub const REWRITE_TRANSLATE: &str = "Language: {language}, then English. First one or two simple lines in {language} that \
start with \"{language}:\" and explain the previous suggestion; then one line that starts with \"Say:\" and gives the \
English words to say.";
    /// Before the first block, once the oldest blocks were dropped.
    pub const EARLIER_DROPPED: &str = "(The earliest parts of the call are left out; the running summary covers them.)";
    /// Fast mode leaves the older transcript out.
    pub const OLDER_LEFT_OUT: &str = "(not included in this mode; the running summary covers it)";
    /// The fast answers read Your preparation instead of the documents (Go deeper reads them).
    pub const DOCUMENTS_IN_PREP: &str = "(left out of quick answers: Your preparation covers them)";
}

/// Where a segment goes in a provider request: the fixed system part, or the user message.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Role {
    System,
    User,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum SegmentKind {
    Rules,
    Brief,
    Prep,
    Documents,
    Memory,
    Facts,
    Summary,
    TranscriptBlock,
    LastTurns,
    Now,
    Question,
}

impl SegmentKind {
    pub fn as_str(self) -> &'static str {
        match self {
            SegmentKind::Rules => "system rules",
            SegmentKind::Brief => "meeting and brief",
            SegmentKind::Prep => "your preparation",
            SegmentKind::Documents => "documents",
            SegmentKind::Memory => "project memory",
            SegmentKind::Facts => "facts ledger",
            SegmentKind::Summary => "running summary",
            SegmentKind::TranscriptBlock => "transcript block",
            SegmentKind::LastTurns => "last turns",
            SegmentKind::Now => "now",
            SegmentKind::Question => "question",
        }
    }
}

#[derive(Clone)]
pub struct Segment {
    pub kind: SegmentKind,
    pub role: Role,
    pub text: String,
    pub tokens: u32,
    /// A cache breakpoint after this segment (Anthropic `cache_control`; other providers cache prefixes by themselves).
    pub cache_after: bool,
}

impl fmt::Debug for Segment {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("Segment")
            .field("kind", &self.kind)
            .field("role", &self.role)
            .field("tokens", &self.tokens)
            .field("cache_after", &self.cache_after)
            .finish()
    }
}

impl Segment {
    fn new(kind: SegmentKind, role: Role, text: String) -> Self {
        let tokens = estimate_tokens(&text);
        Segment { kind, role, text, tokens, cache_after: false }
    }

    fn cached(mut self) -> Self {
        self.cache_after = true;
        self
    }
}

/// What one request sends, segment by segment.
#[derive(Debug, Clone, Default)]
pub struct Context {
    pub segments: Vec<Segment>,
    /// The answer must be one plain paragraph (the natural style, or Humanize): see `plain`.
    pub plain: bool,
}

impl Context {
    pub fn tokens(&self) -> u32 {
        self.segments.iter().map(|s| s.tokens).sum()
    }

    /// An upper bound of the input tokens (`text::upper_tokens`), for budget bounds.
    pub fn upper_tokens(&self) -> u32 {
        self.segments.iter().map(|s| crate::text::upper_tokens(&s.text)).fold(0u32, u32::saturating_add)
    }

    /// The upper bound of the part up to the last cache breakpoint.
    pub fn upper_cacheable_tokens(&self) -> u32 {
        let last = self.segments.iter().rposition(|s| s.cache_after);
        last.map_or(0, |i| self.segments[..=i].iter().map(|s| crate::text::upper_tokens(&s.text)).fold(0u32, u32::saturating_add))
    }

    /// Tokens up to and including the last cache breakpoint.
    pub fn cacheable_tokens(&self) -> u32 {
        let last = self.segments.iter().rposition(|s| s.cache_after);
        last.map_or(0, |i| self.segments[..=i].iter().map(|s| s.tokens).sum())
    }

    pub fn breakpoints(&self) -> usize {
        self.segments.iter().filter(|s| s.cache_after).count()
    }

    /// The whole text, as one string (what the server's renderer makes of the same blocks).
    pub fn text(&self) -> String {
        self.segments.iter().map(|s| s.text.as_str()).collect()
    }

    /// A picture of the request with its segment boundaries, for the snapshot tests and nothing else (never logged).
    pub fn render(&self) -> String {
        let mut out = String::new();
        for segment in &self.segments {
            let role = match segment.role {
                Role::System => "system",
                Role::User => "user",
            };
            let cache = if segment.cache_after { " | cache" } else { "" };
            let _ = writeln!(out, "<<< {role} | {} | ~{} tokens{cache} >>>", segment.kind.as_str(), segment.tokens);
            out.push_str(&segment.text);
            if !segment.text.ends_with('\n') {
                out.push('\n');
            }
        }
        out
    }
}

/// The call as the app described it in `context_update`.
#[derive(Debug, Clone, Default)]
pub struct CallContext {
    pub brief: Brief,
    /// `None`: the meeting type's default from the pack.
    pub hint_level: Option<HintLevel>,
    pub language_help: LanguageHelp,
    /// The language Me answers in (English unless the session says otherwise).
    pub answer_language: AnswerLanguage,
    pub documents: Vec<Document>,
    pub memory: String,
    pub facts: Vec<Fact>,
    pub summary: String,
    /// What Get ready prepared (pack 2.1; empty without one).
    pub prep: PrepPack,
}

/// One final turn.
#[derive(Clone)]
pub struct TranscriptTurn {
    pub turn_id: String,
    pub channel: Channel,
    pub text: String,
    pub start_ms: Option<u64>,
}

impl fmt::Debug for TranscriptTurn {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("TranscriptTurn").field("turn_id", &self.turn_id).field("channel", &self.channel).finish()
    }
}

impl TranscriptTurn {
    pub fn line(&self) -> String {
        let who = match self.channel {
            Channel::Me => "Me",
            Channel::Other => "Them",
        };
        match self.start_ms {
            Some(ms) => {
                let seconds = ms / 1000;
                format!("[{:02}:{:02}] {who}: {}", seconds / 60, seconds % 60, self.text)
            }
            None => format!("{who}: {}", self.text),
        }
    }
}

#[derive(Clone, Default)]
struct Block {
    text: String,
    tokens: u32,
}

/// Turns already in blocks that are kept as turns too (for help now on a turn id, and the last thing each side said).
const KEPT_BLOCK_TURNS: usize = 48;

/// The final turns of the call. Turns older than the last few go into blocks; a block closes at about `block_tokens`
/// and never changes after that.
///
/// A session's transcript is bounded: the full blocks hold at most `max_transcript_tokens` (past it the oldest are
/// dropped together, down to three quarters, so the cached prefix changes rarely), and only the last
/// [`KEPT_BLOCK_TURNS`] turns already in blocks are kept as turns. Parts keep their numbers after a drop.
#[derive(Clone)]
pub struct Transcript {
    turns: Vec<TranscriptTurn>,
    /// `turns[..in_blocks]` are in `full` or `open`.
    in_blocks: usize,
    full: Vec<Block>,
    open: Block,
    /// Full blocks dropped from the front.
    dropped: usize,
    block_tokens: u32,
    recent_turns: usize,
    max_tokens: u32,
}

impl fmt::Debug for Transcript {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("Transcript").field("turns", &self.turns.len()).field("full_blocks", &self.full.len()).finish()
    }
}

impl Transcript {
    pub fn new(config: &ContextConfig) -> Self {
        Transcript {
            turns: Vec::new(),
            in_blocks: 0,
            full: Vec::new(),
            open: Block::default(),
            dropped: 0,
            block_tokens: config.block_tokens,
            recent_turns: config.recent_turns,
            max_tokens: config.max_transcript_tokens.max(config.block_tokens),
        }
    }

    pub fn push(&mut self, turn: TranscriptTurn) {
        self.turns.push(turn);
        while self.turns.len() - self.in_blocks > self.recent_turns {
            let line = self.turns[self.in_blocks].line();
            if !self.open.text.is_empty() {
                self.open.text.push('\n');
            }
            self.open.text.push_str(&line);
            self.open.tokens = estimate_tokens(&self.open.text);
            self.in_blocks += 1;
            if self.open.tokens >= self.block_tokens {
                self.full.push(std::mem::take(&mut self.open));
                self.drop_oldest_blocks();
            }
        }
        if self.in_blocks > 2 * KEPT_BLOCK_TURNS {
            let forget = self.in_blocks - KEPT_BLOCK_TURNS;
            self.turns.drain(..forget);
            self.in_blocks -= forget;
        }
    }

    fn drop_oldest_blocks(&mut self) {
        let mut total = self.full_block_tokens();
        if total <= self.max_tokens {
            return;
        }
        let target = self.max_tokens / 4 * 3;
        let mut drop = 0;
        while total > target && drop + 1 < self.full.len() {
            total -= self.full[drop].tokens;
            drop += 1;
        }
        self.full.drain(..drop);
        self.dropped += drop;
    }

    /// The text this transcript holds, in bytes (turns and blocks).
    pub fn held_bytes(&self) -> usize {
        self.turns.iter().map(|t| t.text.len() + t.turn_id.len()).sum::<usize>()
            + self.full.iter().map(|b| b.text.len()).sum::<usize>()
            + self.open.text.len()
    }

    pub fn len(&self) -> usize {
        self.turns.len()
    }

    pub fn is_empty(&self) -> bool {
        self.turns.is_empty()
    }

    pub fn latest(&self) -> &[TranscriptTurn] {
        &self.turns[self.in_blocks..]
    }

    pub fn last_from(&self, channel: Channel) -> Option<&TranscriptTurn> {
        self.turns.iter().rev().find(|t| t.channel == channel)
    }

    pub fn find(&self, turn_id: &str) -> Option<&TranscriptTurn> {
        self.turns.iter().rev().find(|t| t.turn_id == turn_id)
    }

    pub fn full_blocks(&self) -> usize {
        self.full.len()
    }

    /// Tokens in the full blocks (the cached part of the transcript).
    pub fn full_block_tokens(&self) -> u32 {
        self.full.iter().map(|b| b.tokens).sum()
    }

    /// The upper bound of the closed blocks' tokens (`text::upper_tokens`), as `full_block_tokens`.
    pub fn upper_full_block_tokens(&self) -> u32 {
        self.full.iter().map(|b| crate::text::upper_tokens(&b.text)).sum()
    }

    /// Tokens the transcript adds to a request in `scope`.
    pub fn tokens(&self, scope: TranscriptScope) -> u32 {
        let latest: u32 = self.latest().iter().map(|t| estimate_tokens(&t.line()) + 1).sum();
        match scope {
            TranscriptScope::Recent => latest,
            TranscriptScope::Full => latest + self.full_block_tokens() + self.open.tokens,
        }
    }

    /// An upper bound of what the transcript adds to a request in `scope` (`text::upper_tokens`).
    pub fn upper_tokens(&self, scope: TranscriptScope) -> u32 {
        let latest: u32 = self.latest().iter().map(|t| crate::text::upper_tokens(&t.line()) + 1).sum();
        match scope {
            TranscriptScope::Recent => latest,
            TranscriptScope::Full => {
                latest + self.full.iter().map(|b| crate::text::upper_tokens(&b.text)).sum::<u32>() + crate::text::upper_tokens(&self.open.text)
            }
        }
    }
}

/// A rewrite of an earlier suggestion.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum RewriteKind {
    /// New answer.
    Regenerate,
    Shorter,
    /// Professional tone.
    Formal,
    /// More detail.
    Detailed,
    /// Go deeper: the prep's context, a stronger model where the plan allows, code when it helps.
    Deeper,
    /// Simple English.
    Simpler,
    /// The natural style (older apps' Humanize).
    Humanize,
    /// Explain in Urdu (or Roman Urdu or Arabic): for Me to read, not to say.
    Translate(LanguageHelp),
}

/// What the request asks for.
#[derive(Clone, Copy)]
pub enum Task<'a> {
    /// Answer Them's words: a partial (speculative start) or the final turn.
    Answer { turn_id: Option<&'a str>, text: &'a str, partial: bool },
    /// Me asked for help; `latest` is Them's last turn, when there is one.
    HelpNow { latest: Option<&'a str> },
    Rewrite { kind: RewriteKind, question: &'a str, previous: &'a str },
}

impl fmt::Debug for Task<'_> {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Task::Answer { partial, .. } => f.debug_struct("Answer").field("partial", partial).finish(),
            Task::HelpNow { latest } => f.debug_struct("HelpNow").field("has_latest", &latest.is_some()).finish(),
            Task::Rewrite { kind, .. } => f.debug_struct("Rewrite").field("kind", kind).finish(),
        }
    }
}

/// Who reads a request: the fast answer route (with a preparation, it reads Your preparation and not the documents)
/// or a deeper one (Go deeper, the automatic upgrade: both).
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Reader {
    Fast,
    Deep,
}

#[derive(Debug, Clone, Copy)]
pub struct ContextBuilder<'a> {
    pub pack: &'a Pack,
    pub config: &'a ContextConfig,
}

impl ContextBuilder<'_> {
    /// Everything, documents too (Go deeper, the upgrade, the tests of the server renderer's text).
    pub fn build(&self, call: &CallContext, transcript: &Transcript, task: Task<'_>, scope: TranscriptScope) -> Context {
        self.build_for(call, transcript, task, scope, Reader::Deep)
    }

    pub fn build_for(&self, call: &CallContext, transcript: &Transcript, task: Task<'_>, scope: TranscriptScope, reader: Reader) -> Context {
        let template = self.pack.template(call.brief.meeting_type);
        let piece = |i: usize| template.pieces[i].as_str();
        let block = |i: usize, value: &str| format!("{}{}", piece(i), or_none(value));
        let has_documents = call.documents.iter().any(|d| !d.text.trim().is_empty());
        let documents_text = if reader == Reader::Fast && !call.prep.pack.trim().is_empty() && has_documents {
            asks::DOCUMENTS_IN_PREP.to_owned()
        } else {
            documents(&call.documents)
        };
        let mut segments = vec![
            Segment::new(SegmentKind::Rules, Role::System, format!("{}{}", piece(0), self.pack.system_rules())).cached(),
            Segment::new(SegmentKind::Brief, Role::System, block(1, &brief(&call.brief))),
            Segment::new(SegmentKind::Prep, Role::System, block(2, &prep_block(&call.prep.pack))),
            Segment::new(SegmentKind::Documents, Role::System, block(3, &documents_text)),
            Segment::new(SegmentKind::Memory, Role::System, block(4, &call.memory)).cached(),
            Segment::new(SegmentKind::Facts, Role::User, block(5, &facts(&call.facts))),
            Segment::new(SegmentKind::Summary, Role::User, block(6, &call.summary)),
        ];
        let mut blocks: Vec<(String, bool)> = Vec::new();
        if scope == TranscriptScope::Full {
            let first = transcript.dropped + 1;
            for (index, full) in transcript.full.iter().enumerate() {
                blocks.push((format!("Part {}\n{}", first + index, full.text), true));
            }
            if !transcript.open.text.is_empty() {
                blocks.push((format!("Part {}\n{}", first + transcript.full.len(), transcript.open.text), false));
            }
            if transcript.dropped > 0
                && let Some((text, _)) = blocks.first_mut()
            {
                *text = format!("{}\n\n{text}", asks::EARLIER_DROPPED);
            }
        }
        if blocks.is_empty() {
            let older = transcript.in_blocks > 0;
            let value = if older && scope == TranscriptScope::Recent { asks::OLDER_LEFT_OUT } else { NONE };
            segments.push(Segment::new(SegmentKind::TranscriptBlock, Role::User, format!("{}{value}", piece(7))));
        } else {
            for (index, (text, full)) in blocks.into_iter().enumerate() {
                let text = if index == 0 { format!("{}{text}", piece(7)) } else { format!("\n\n{text}") };
                let mut segment = Segment::new(SegmentKind::TranscriptBlock, Role::User, text);
                segment.cache_after = full;
                segments.push(segment);
            }
            // Only the last full block is a cache point (the earlier ones are inside its prefix).
            let last_full = segments.iter().rposition(|s| s.kind == SegmentKind::TranscriptBlock && s.cache_after);
            for (index, segment) in segments.iter_mut().enumerate() {
                if segment.kind == SegmentKind::TranscriptBlock && Some(index) != last_full {
                    segment.cache_after = false;
                }
            }
        }
        let skip_turn = match task {
            Task::Answer { turn_id, partial: false, .. } => turn_id,
            _ => None,
        };
        let latest: Vec<String> =
            transcript.latest().iter().filter(|t| Some(t.turn_id.as_str()) != skip_turn).map(TranscriptTurn::line).collect();
        segments.push(Segment::new(SegmentKind::LastTurns, Role::User, block(8, &latest.join("\n"))));
        let hint = call.hint_level.unwrap_or(template.default_hint_level);
        let now = match task {
            Task::Rewrite { kind, .. } => rewrite_now(kind, hint, call.answer_language),
            _ => {
                let natural = if hint == HintLevel::Natural { asks::NATURAL_NOW } else { "" };
                // English, the default, adds nothing: the Now block is then the server renderer's, word for word.
                let answer = match call.answer_language {
                    AnswerLanguage::English => String::new(),
                    other => format!("\nAnswer language: {}", other.label()),
                };
                format!("{}{}{natural}{}{}{answer}{}", piece(9), hint_name(hint), piece(10), language_name(call.language_help), piece(11))
            }
        };
        segments.push(Segment::new(SegmentKind::Now, Role::User, now));
        segments.push(Segment::new(SegmentKind::Question, Role::User, format!("{}{}", question(task, hint), piece(12))));
        Context { segments, plain: crate::plain::applies(&task, hint) }
    }
}

/// The preparation as it goes into its block: without its own "## Your preparation" heading (the template has it),
/// and with every other line that starts a Markdown heading made a plain line, so nothing in it reads as a section of
/// the prompt. The server's renderer does the same (PromptBuilder::prep).
pub fn prep_block(pack: &str) -> String {
    let mut lines: Vec<&str> = Vec::new();
    let mut first = true;
    for line in pack.lines() {
        let trimmed = line.trim_start();
        if first && !trimmed.is_empty() {
            first = false;
            if trimmed.trim_start_matches('#').trim().eq_ignore_ascii_case("your preparation") && trimmed.starts_with('#') {
                continue;
            }
        }
        lines.push(if trimmed.starts_with('#') { trimmed.trim_start_matches('#').trim_start() } else { line });
    }
    lines.join("\n").trim().to_owned()
}

fn or_none(value: &str) -> &str {
    let value = value.trim();
    if value.is_empty() { NONE } else { value }
}

fn hint_name(hint: HintLevel) -> &'static str {
    match hint {
        HintLevel::Keywords => "keywords",
        HintLevel::Outline => "outline",
        HintLevel::Full => "full",
        HintLevel::Natural => "natural",
    }
}

fn language_name(language: LanguageHelp) -> &'static str {
    match language {
        LanguageHelp::Off => "off",
        LanguageHelp::Urdu => "urdu",
        LanguageHelp::RomanUrdu => "roman_urdu",
        LanguageHelp::Arabic => "arabic",
    }
}

/// A rewrite's own Now block: no SKIP, no hint-level shape, and the language to write in. At the natural level the
/// rewrites keep the natural style; Go deeper, Simple English and Humanize are natural at every level.
fn rewrite_now(kind: RewriteKind, hint: HintLevel, language: AnswerLanguage) -> String {
    let natural = hint == HintLevel::Natural;
    let target = match kind {
        RewriteKind::Regenerate if natural => asks::REWRITE_REGENERATE_NATURAL,
        RewriteKind::Regenerate => asks::REWRITE_REGENERATE,
        RewriteKind::Shorter if natural => asks::REWRITE_SHORTER_NATURAL,
        RewriteKind::Shorter => asks::REWRITE_SHORTER,
        RewriteKind::Formal if natural => asks::REWRITE_FORMAL_NATURAL,
        RewriteKind::Formal => asks::REWRITE_FORMAL,
        RewriteKind::Detailed if natural => asks::REWRITE_DETAILED_NATURAL,
        RewriteKind::Detailed => asks::REWRITE_DETAILED,
        RewriteKind::Deeper => asks::REWRITE_DEEPER,
        RewriteKind::Simpler => asks::REWRITE_SIMPLER,
        RewriteKind::Humanize => asks::REWRITE_HUMANIZE,
        RewriteKind::Translate(help) => return asks::REWRITE_NOW.replace("{target}", &asks::REWRITE_TRANSLATE.replace("{language}", help.label())),
    };
    let simple = if language == AnswerLanguage::English { "Simple English" } else { "Simple, everyday words" };
    let target = target.replace("{language}", language.label()).replace("{simple}", simple);
    asks::REWRITE_NOW.replace("{target}", &target)
}

/// The question block: Them's words, and for help now and the rewrites what Me asked for.
fn question(task: Task<'_>, hint: HintLevel) -> String {
    match task {
        Task::Answer { text, partial: false, .. } => text.trim().to_owned(),
        Task::Answer { text, partial: true, .. } => format!("{}\n{}", text.trim(), asks::PARTIAL),
        Task::HelpNow { latest: Some(latest) } if !latest.trim().is_empty() => format!("{}\n\n{}", latest.trim(), asks::HELP_NOW),
        Task::HelpNow { .. } => asks::HELP_NOW_OPENING.to_owned(),
        Task::Rewrite { kind, question, previous } => {
            let ask = match kind {
                RewriteKind::Regenerate => asks::REGENERATE.to_owned(),
                RewriteKind::Shorter if hint == HintLevel::Natural => asks::SHORTER_NATURAL.to_owned(),
                RewriteKind::Shorter => asks::SHORTER.to_owned(),
                RewriteKind::Formal => asks::FORMAL.to_owned(),
                RewriteKind::Detailed => asks::DETAILED.to_owned(),
                RewriteKind::Deeper => asks::DEEPER.to_owned(),
                RewriteKind::Simpler => asks::SIMPLER.to_owned(),
                RewriteKind::Humanize => asks::HUMANIZE.to_owned(),
                RewriteKind::Translate(language) => asks::TRANSLATE.replace("{language}", language.label()),
            };
            let words = if question.trim().is_empty() { "(Me asked for help.)" } else { question.trim() };
            format!("{words}\n\nThe previous suggestion:\n{}\n\n{ask}", previous.trim())
        }
    }
}

fn brief(brief: &Brief) -> String {
    let with = match (brief.counterpart.trim(), brief.company.trim()) {
        ("", "") => String::new(),
        (person, "") => person.to_owned(),
        ("", company) => company.to_owned(),
        (person, company) => format!("{person} ({company})"),
    };
    let mut lines = Vec::new();
    for (label, value) in [
        ("Title", brief.title.trim()),
        ("With", with.as_str()),
        ("Goals", brief.goals.trim()),
        ("Done", brief.done.trim()),
        ("Not done", brief.not_done.trim()),
        ("To discuss", brief.to_discuss.trim()),
        ("Me's instructions", brief.instructions.trim()),
    ] {
        if !value.is_empty() {
            lines.push(format!("{label}: {value}"));
        }
    }
    lines.join("\n")
}

fn documents(documents: &[Document]) -> String {
    let mut text = String::new();
    for document in documents.iter().filter(|d| !d.text.trim().is_empty()) {
        if !text.is_empty() {
            text.push_str("\n\n");
        }
        let title = if document.title.trim().is_empty() { document.id.as_str() } else { document.title.trim() };
        let _ = write!(text, "[{title}]\n{}", document.text.trim());
    }
    text
}

fn facts(facts: &[Fact]) -> String {
    facts.iter().filter(|f| !f.text.trim().is_empty()).map(|f| format!("- {}", f.text.trim())).collect::<Vec<_>>().join("\n")
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::config::RelayConfig;

    fn turn(id: usize, channel: Channel, words: usize) -> TranscriptTurn {
        TranscriptTurn {
            turn_id: format!("t{id}"),
            channel,
            text: format!("turn {id} {}", "word ".repeat(words)).trim().to_owned(),
            start_ms: Some(id as u64 * 7_000),
        }
    }

    #[test]
    fn full_blocks_never_change_as_the_call_goes_on() {
        let config = RelayConfig::built_in().context;
        let mut transcript = Transcript::new(&config);
        for id in 0..40 {
            transcript.push(turn(id, if id % 2 == 0 { Channel::Other } else { Channel::Me }, 60));
        }
        let first = transcript.full.iter().map(|b| b.text.clone()).collect::<Vec<_>>();
        assert!(!first.is_empty());
        for id in 40..80 {
            transcript.push(turn(id, Channel::Other, 60));
        }
        assert!(transcript.full.len() > first.len());
        for (before, after) in first.iter().zip(&transcript.full) {
            assert_eq!(before, &after.text);
        }
        assert!(transcript.full.iter().all(|b| b.tokens >= config.block_tokens));
        assert_eq!(transcript.latest().len(), config.recent_turns);
    }

    #[test]
    fn a_long_call_keeps_a_bounded_transcript_and_request() {
        let config = RelayConfig::built_in().context;
        let pack = Pack::built_in();
        let mut transcript = Transcript::new(&config);
        // Ten hours of the longest turns the protocol allows, far beyond the cap.
        let long = "word ".repeat(799);
        for id in 0..3000 {
            transcript.push(TranscriptTurn {
                turn_id: format!("t{id}"),
                channel: if id % 2 == 0 { Channel::Other } else { Channel::Me },
                text: format!("turn {id} {long}"),
                start_ms: Some(id as u64 * 12_000),
            });
            assert!(transcript.full_block_tokens() <= config.max_transcript_tokens, "turn {id}");
        }
        assert!(transcript.dropped > 0);
        assert!(transcript.turns.len() <= 2 * KEPT_BLOCK_TURNS + config.recent_turns);
        assert!(transcript.held_bytes() < 1024 * 1024, "{} bytes held", transcript.held_bytes());
        assert!(transcript.find("t2999").is_some() && transcript.find("t5").is_none());

        let context = ContextBuilder { pack: &pack, config: &config }.build(
            &CallContext::default(),
            &transcript,
            Task::Answer { turn_id: None, text: "And the budget?", partial: false },
            TranscriptScope::Full,
        );
        let blocks: u32 = context.segments.iter().filter(|s| s.kind == SegmentKind::TranscriptBlock).map(|s| s.tokens).sum();
        assert!(blocks <= config.max_transcript_tokens + 200, "{blocks} transcript tokens in one request");
        let text = context.text();
        assert!(text.contains(asks::EARLIER_DROPPED));
        assert!(!text.contains("Part 1\n"), "the dropped parts are gone and the rest keep their numbers");

        // Between drops, the blocks kept never change, so their cache stays valid.
        let before: Vec<String> = transcript.full.iter().map(|b| b.text.clone()).collect();
        let dropped = transcript.dropped;
        transcript.push(TranscriptTurn { turn_id: "x".into(), channel: Channel::Other, text: "short".into(), start_ms: None });
        if transcript.dropped == dropped {
            assert!(before.iter().zip(&transcript.full).all(|(a, b)| a == &b.text));
        }
    }

    #[test]
    fn breakpoints_stay_within_the_providers_limit() {
        let config = RelayConfig::built_in().context;
        let pack = Pack::built_in();
        let mut transcript = Transcript::new(&config);
        for id in 0..200 {
            transcript.push(turn(id, Channel::Other, 40));
        }
        let builder = ContextBuilder { pack: &pack, config: &config };
        let context = builder.build(&CallContext::default(), &transcript, Task::HelpNow { latest: None }, TranscriptScope::Full);
        assert_eq!(context.breakpoints(), 3);
        assert!(context.cacheable_tokens() < context.tokens());
    }

    #[test]
    fn every_placeholder_is_filled_and_empty_blocks_say_none() {
        let config = RelayConfig::built_in().context;
        let pack = Pack::built_in();
        let builder = ContextBuilder { pack: &pack, config: &config };
        let context = builder.build(
            &CallContext::default(),
            &Transcript::new(&config),
            Task::Answer { turn_id: Some("o-1"), text: "What is your notice period?", partial: false },
            TranscriptScope::Full,
        );
        let text = context.text();
        assert!(!text.contains("{{"), "a placeholder was left");
        assert!(text.contains("## The brief\n"));
        assert!(text.contains("Hint level: natural (one spoken paragraph"), "the natural style is the default");
        assert!(text.contains("Language help: off\n\nAt hint level natural"), "English adds no answer-language line");
        assert!(text.ends_with("What is your notice period?\n"));
        assert!(text.matches(NONE).count() >= 8);
        assert!(text.contains("## Your preparation\n"), "pack 2.1");
    }
}
