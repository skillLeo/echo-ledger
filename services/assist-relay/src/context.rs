//! Building what a model reads: the pack's template for the meeting type with every block filled, in the template's
//! cache order, and cut into segments at the blocks:
//!
//! 1. the system rules (cache point; the same for every session), the meeting's lines and the brief, the documents,
//!    the project memory (cache point), then the facts ledger and the running summary;
//! 2. the older transcript in blocks of about 1,500 tokens (cache point after the last full block);
//! 3. the last turns word for word, "Now" (hint level and language help), and the question.
//!
//! Everything above the question changes rarely and a full transcript block never changes again, so each request
//! re-reads most of its input from the provider's cache. Fast mode leaves the older blocks out; every mode gets the
//! facts and the summary. Joined, the segments are exactly what the server's renderer makes of the same blocks.

use std::fmt;
use std::fmt::Write as _;

use crate::config::{ContextConfig, TranscriptScope};
use crate::domain::{AnswerLanguage, Channel, HintLevel, LanguageHelp, MeetingType};
use crate::pack::{NONE, Pack};
use crate::protocol::{Brief, Document, Fact, PrepPack};
use crate::text::estimate_tokens;

/// The relay's task lines (pack 2.0, research 3.6): what each request asks for, under now, after the cached prefix, so
/// changing them costs nothing in cache. The server's copy (web PromptBuilder) uses the same words.
pub mod asks {
    /// A new answer in the natural style (the default).
    pub const ANSWER: &str = "Answer the question as Me, following the rules: the direct answer first, plain spoken sentences, and the length the question needs, with 2 to 4 key words in ⟦ ⟧. Or output exactly SKIP.";
    /// A new answer in one of the older styles; `{style}` is keywords, outline or full.
    pub const ANSWER_STYLE: &str = "Answer the question as Me, in the {style} style of the rules. Or output exactly SKIP.";
    pub const PARTIAL: &str = "Them may still be finishing this sentence. Answer what is already clear.";
    pub const HELP_NOW: &str = "Me pressed Help me now. Answer Them's last words as Me. If they need no reply, suggest the most useful next thing Me can say: a short answer to the last open question, a check question, or a next step. Do not output SKIP.";
    /// Help now before Them said anything, in a client or boss meeting: the opening update.
    pub const OPENING_UPDATE: &str = "Me pressed Help me now before Them said anything. Write the opening Me can say as the meeting starts. Begin with a short hello, and add Me's name if Them may not know Me well or several people are on the call. Then say what is done, most important first, and what it means for Them when the brief says. Then say what is left, with dates only from the brief, and leave this part out completely when nothing is left. Then make one clear ask if the brief has one. End by handing over, for example by asking what they'd like to look at first. Say a group of items as one sentence, not as a list. Use three to five short sentences, at most 45 words, with 2 to 4 key words in ⟦ ⟧. Do not output SKIP.";
    /// Help now before the interview started.
    pub const OPENING_INTERVIEW: &str = "Me pressed Help me now before the interview started. Write a short, warm hello Me can say, in one or two sentences, using Them's name if the brief has it. Do not output SKIP.";
    /// Help now before Them said anything, in another kind of meeting.
    pub const OPENING: &str = "Me pressed Help me now before Them said anything. Suggest how Me can open the call, from the brief, in one or two short sentences. Do not output SKIP.";
    pub const REGENERATE: &str = "Write a different answer to the same words: another angle or another real example, with the same rules, at most 45 words and 2 to 4 key words in ⟦ ⟧. Do not begin with the same words as the previous answer. This is a rewrite: do not output SKIP.";
    pub const REGENERATE_STYLE: &str = "Write a different answer to the same words, in the {style} style of the rules: another angle or another real example. Do not begin with the same words as the previous answer. This is a rewrite: do not output SKIP.";
    pub const SHORTER: &str = "Rewrite the previous answer shorter, for when Me needs to say less. Keep its main point, its key fact or number, and Me's voice. Write one or two full spoken sentences, at most 20 words, with 2 or 3 key words in ⟦ ⟧. If the previous answer is already one sentence, keep only its core, in about 10 words. This is a rewrite: do not output SKIP.";
    pub const SHORTER_STYLE: &str = "Rewrite the previous answer shorter: only a first line of at most 12 words, and at most one line that starts with \"- \". This is a rewrite: do not output SKIP.";
    pub const DETAILED: &str = "Rewrite the previous answer fuller, for when Them wants more. Keep its first sentence or its idea. Add what it is missing from these: the reason or how it worked, one concrete example or number from the brief, the documents or the call, and the result or what it means for Them. Use 4 to 6 spoken sentences in one paragraph, at most 90 words, with 2 to 4 key words in ⟦ ⟧. Add nothing that is not in the brief, the documents, the memory or the call. This is a rewrite: do not output SKIP.";
    pub const DETAILED_STYLE: &str = "Rewrite the previous answer fuller, in the {style} style of the rules: a first line Me can say at once, then at most 4 lines that start with \"- \", with the reason and one concrete example or number from the brief, the documents or the call. At most 70 words in all. This is a rewrite: do not output SKIP.";
    pub const DEEPER: &str = "Go deeper: write a stronger answer to the same question. Use everything you have: the job description and the CV, or what the client expects and Me's work status, the brief, the documents and the project memory, the facts and the whole call. Work out what Them really wants to know and which of Me's real experience fits best, then write the answer in Me's voice, ready to say. Start with a direct first sentence. Then give the reasoning and one or two concrete details from the material, and when it helps, one honest trade-off or limit. For technical questions, be precise and correct, and prefer a simple true statement to an impressive vague one. Use spoken sentences, at most 160 words in all, with 2 to 4 key words in ⟦ ⟧. Make it better than the previous answer, not just longer. Invent nothing: when the material lacks a fact, say so in Me's honest words. When code helps, put it after the spoken part: a line \"Code:\", then the code, at most 15 lines. This is a rewrite: do not output SKIP.";
    pub const FORMAL: &str = "Rewrite the previous answer for a formal setting. Keep the same facts, the same meaning and the first person. Use polished, complete sentences. Replace casual words, such as yeah, stuff, kind of or gonna, with plain professional ones, and drop any thinking sounds. Use fewer contractions, but keep it warm and natural, not stiff. Do not add jargon or long words. Keep the same length or shorter, with 2 to 4 key words in ⟦ ⟧. This is a rewrite: do not output SKIP.";
    pub const FORMAL_STYLE: &str = "Rewrite the previous answer in a formal, polite tone, in the same {style} style and the same length or shorter. This is a rewrite: do not output SKIP.";
    /// `{simple}` is "Simple English" for an English answer, "Simple, everyday words" otherwise.
    pub const SIMPLER: &str = "Say the previous answer again in {simple}: short, common words (A2 to B1 level), 2 to 4 sentences of at most 12 words each, at most 45 words in all, the same facts, with 2 to 4 key words in ⟦ ⟧. Start with the point. This is a rewrite: do not output SKIP.";
    pub const HUMANIZE: &str = "Rewrite the previous answer in Me's natural spoken voice, following the voice rules: the direct answer first, 2 to 4 short sentences, first person, contractions, no stock phrases, at most 45 words, with 2 to 4 key words in ⟦ ⟧. Keep the facts. This is a rewrite: do not output SKIP.";
    /// Explain in Urdu (Roman Urdu, Arabic): `{prefix}` is "Urdu:", "Roman Urdu:" or "Arabic:", `{script}` how it is
    /// written, `{language}` the language.
    pub const TRANSLATE: &str = "Help Me understand this moment in {language}, then give the English words to say. Write exactly two lines. The first line starts with {prefix} and is written in {script}, in simple everyday {language} as people speak it at work. In one or two short sentences, say what Them is asking or wants, and what the answer says. Explain the meaning rather than translating word for word: when Them used an idiom or a technical term, say what it means. Keep work and technical words in English letters, for example notice period, deadline, bugs, API or database. The second line starts with Say: and gives the English answer to say: the previous answer with the same facts, in simpler words if it had hard ones, at most 60 words. This is a rewrite: do not output SKIP.";
    /// Before the first block, once the oldest blocks were dropped.
    pub const EARLIER_DROPPED: &str = "(The earliest parts of the call are left out; the running summary covers them.)";
    /// Fast mode leaves the older transcript out.
    pub const OLDER_LEFT_OUT: &str = "(not included in this mode; the running summary covers it)";
    /// The tag id when the session gave none (tests and tools).
    pub const DEFAULT_TAG: &str = "s0";
    /// The fast answers read Me's preparation instead of the documents (Go deeper reads them).
    pub const DOCUMENTS_IN_PREP: &str = "(left out of quick answers: Me's preparation covers them)";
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
    /// The language the answer is written in (its symbols are made speakable in that script's words).
    pub answer_language: AnswerLanguage,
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
    /// The session's random id in the material tags (`<brief id="…">`): a call's words can't close a tag they can't
    /// guess. Empty: `asks::DEFAULT_TAG`.
    pub tag: String,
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
    /// What Get ready prepared (pack 2.1 and later; empty without one).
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

#[derive(Debug, Clone, Copy)]
pub struct ContextBuilder<'a> {
    pub pack: &'a Pack,
    pub config: &'a ContextConfig,
}

/// Who reads a request: the fast answer route (with a preparation, it reads Me's preparation and not the documents)
/// or a deeper one (Go deeper, the automatic upgrade: both).
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Reader {
    Fast,
    Deep,
}

impl ContextBuilder<'_> {
    /// Everything, documents too (Go deeper, the upgrade, the tests of the server renderer's text).
    pub fn build(&self, call: &CallContext, transcript: &Transcript, task: Task<'_>, scope: TranscriptScope) -> Context {
        self.build_for(call, transcript, task, scope, Reader::Deep)
    }

    pub fn build_for(&self, call: &CallContext, transcript: &Transcript, task: Task<'_>, scope: TranscriptScope, reader: Reader) -> Context {
        let template = self.pack.template(call.brief.meeting_type);
        let tag = if call.tag.trim().is_empty() { asks::DEFAULT_TAG } else { call.tag.trim() };
        let pieces: Vec<String> = template.pieces.iter().map(|p| p.replace(crate::pack::SID, tag)).collect();
        // A block's closing tag (the start of the next piece) goes with the block's own segment, except the
        // transcript's, which goes with the facts so a cached transcript block stays the same as the call goes on.
        let open = |i: usize| split_close(&pieces[i]).1;
        let close = |i: usize| split_close(&pieces[i]).0;
        let block = |i: usize, value: &str, closing: &str| format!("{}{}{closing}", open(i), or_none(value));
        let has_documents = call.documents.iter().any(|d| !d.text.trim().is_empty());
        let documents_text = if reader == Reader::Fast && !call.prep.pack.trim().is_empty() && has_documents {
            asks::DOCUMENTS_IN_PREP.to_owned()
        } else {
            documents(&call.documents)
        };
        let mut segments = vec![
            Segment::new(SegmentKind::Rules, Role::System, format!("{}{}", pieces[0], self.pack.system_rules())).cached(),
            Segment::new(SegmentKind::Brief, Role::System, block(1, &brief(&call.brief), close(2))),
            Segment::new(SegmentKind::Prep, Role::System, block(2, &prep_block(&call.prep.pack), close(3))),
            Segment::new(SegmentKind::Documents, Role::System, block(3, &documents_text, close(4))),
            Segment::new(SegmentKind::Memory, Role::System, block(4, &call.memory, close(5))).cached(),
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
            segments.push(Segment::new(SegmentKind::TranscriptBlock, Role::User, format!("{}{value}", open(5))));
        } else {
            for (index, (text, full)) in blocks.into_iter().enumerate() {
                let text = if index == 0 { format!("{}{text}", open(5)) } else { format!("\n\n{text}") };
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
        segments.push(Segment::new(SegmentKind::Facts, Role::User, format!("{}{}", close(6), block(6, &facts(&call.facts), close(7)))));
        segments.push(Segment::new(SegmentKind::Summary, Role::User, block(7, &call.summary, close(8))));
        let skip_turn = match task {
            Task::Answer { turn_id, partial: false, .. } => turn_id,
            _ => None,
        };
        let latest: Vec<String> =
            transcript.latest().iter().filter(|t| Some(t.turn_id.as_str()) != skip_turn).map(TranscriptTurn::line).collect();
        segments.push(Segment::new(SegmentKind::LastTurns, Role::User, block(8, &latest.join("\n"), close(9))));
        let hint = call.hint_level.unwrap_or(template.default_hint_level);
        let previous = match task {
            Task::Rewrite { previous, .. } => previous,
            _ => "",
        };
        let question = format!("{}{}", block(9, question(task), close(10)), block(10, previous, close(11)));
        segments.push(Segment::new(SegmentKind::Question, Role::User, question));
        let now = format!("{}{}{}", open(11), now(call, task, hint), pieces[12]);
        segments.push(Segment::new(SegmentKind::Now, Role::User, now));
        Context { segments, plain: crate::plain::applies(&task, hint), answer_language: call.answer_language }
    }
}

/// The preparation as it goes into its block: without its own "## Your preparation" heading, and with every other
/// line that starts a Markdown heading made a plain line, so nothing in it reads as a section of the prompt. The
/// server's renderer does the same (PromptBuilder::prep).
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

/// A piece's leading closing tag (`\n</brief id="…">`), and the rest.
fn split_close(piece: &str) -> (&str, &str) {
    let start = piece.len() - piece.trim_start_matches('\n').len();
    if !piece[start..].starts_with("</") {
        return ("", piece);
    }
    let end = piece[start..].find('\n').map_or(piece.len(), |i| start + i);
    (&piece[..end], &piece[end..])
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

/// The now block: the settings, the question-type hint for a new natural answer, and the task.
fn now(call: &CallContext, task: Task<'_>, hint: HintLevel) -> String {
    let style = hint_name(hint);
    let natural = hint == HintLevel::Natural;
    let mut lines = vec![format!(
        "Style: {style}. Answer language: {}. Language help: {}.",
        call.answer_language.label(),
        language_name(call.language_help)
    )];
    let words = match task {
        Task::Answer { text, .. } => Some(text),
        Task::HelpNow { latest: Some(latest) } if !latest.trim().is_empty() => Some(latest),
        _ => None,
    };
    if natural && let Some(kind) = words.and_then(crate::text::question_type) {
        lines.push(format!("{} Use this as a hint and follow the question.", kind.hint()));
    }
    let with_style = |line: &str| line.replace("{style}", style);
    let task_line = match task {
        Task::Answer { partial, .. } => {
            let answer = if natural { asks::ANSWER.to_owned() } else { with_style(asks::ANSWER_STYLE) };
            if partial { format!("{answer} {}", asks::PARTIAL) } else { answer }
        }
        Task::HelpNow { latest: Some(latest) } if !latest.trim().is_empty() => asks::HELP_NOW.to_owned(),
        Task::HelpNow { .. } => match call.brief.meeting_type {
            MeetingType::ExistingClient | MeetingType::Boss => asks::OPENING_UPDATE.to_owned(),
            MeetingType::Interview => asks::OPENING_INTERVIEW.to_owned(),
            MeetingType::NewClient | MeetingType::General => asks::OPENING.to_owned(),
        },
        Task::Rewrite { kind, .. } => rewrite_task(kind, hint, call.answer_language),
    };
    lines.push(format!("Task: {task_line}"));
    lines.join("\n")
}

/// A rewrite's task line. At the natural level the rewrites keep the natural style; Go deeper, Simple English and
/// Humanize are natural at every level.
fn rewrite_task(kind: RewriteKind, hint: HintLevel, language: AnswerLanguage) -> String {
    let natural = hint == HintLevel::Natural;
    let line = match kind {
        RewriteKind::Regenerate if natural => asks::REGENERATE,
        RewriteKind::Regenerate => asks::REGENERATE_STYLE,
        RewriteKind::Shorter if natural => asks::SHORTER,
        RewriteKind::Shorter => asks::SHORTER_STYLE,
        RewriteKind::Formal if natural => asks::FORMAL,
        RewriteKind::Formal => asks::FORMAL_STYLE,
        RewriteKind::Detailed if natural => asks::DETAILED,
        RewriteKind::Detailed => asks::DETAILED_STYLE,
        RewriteKind::Deeper => asks::DEEPER,
        RewriteKind::Simpler => asks::SIMPLER,
        RewriteKind::Humanize => asks::HUMANIZE,
        RewriteKind::Translate(help) => {
            let (prefix, script, name) = match help {
                LanguageHelp::RomanUrdu => ("Roman Urdu:", "English letters", "Urdu"),
                LanguageHelp::Arabic => ("Arabic:", "Arabic script", "Arabic"),
                LanguageHelp::Urdu | LanguageHelp::Off => ("Urdu:", "Urdu script", "Urdu"),
            };
            return asks::TRANSLATE.replace("{prefix}", prefix).replace("{script}", script).replace("{language}", name);
        }
    };
    let simple = if language == AnswerLanguage::English { "Simple English" } else { "simple, everyday words" };
    line.replace("{style}", hint_name(hint)).replace("{simple}", simple)
}

/// The question block: Them's words (for help now, Them's last words; none before Them spoke).
fn question(task: Task<'_>) -> &str {
    match task {
        Task::Answer { text, .. } => text,
        Task::HelpNow { latest } => latest.unwrap_or(""),
        Task::Rewrite { question, .. } => question,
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
        ("Meeting", brief.title.trim()),
        ("With", with.as_str()),
        ("Me's name", brief.me_name.trim()),
        ("Goals", brief.goals.trim()),
        ("What the client expects", brief.client_expects.trim()),
        ("What I've done", brief.done.trim()),
        ("What's not done yet", brief.not_done.trim()),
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
            text.push('\n');
        }
        let title = if document.title.trim().is_empty() { document.id.as_str() } else { document.title.trim() };
        // The title is the app's text: no quote or angle bracket can end the tag early.
        let title: String = title.chars().map(|c| if matches!(c, '"' | '<' | '>') { '\'' } else { c }).collect();
        // The text is the app's too: its own document tags can't open or close one.
        let body = document.text.trim().replace("</document", "&lt;/document").replace("<document", "&lt;document");
        let _ = write!(text, "<document kind=\"{}\" title=\"{title}\">\n{body}\n</document>", document.kind.as_str());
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
        assert!(text.contains("<brief id=\"s0\">\n(none)\n</brief id=\"s0\">"), "the default tag, and an empty block says none");
        assert!(text.contains("<now>\nStyle: natural. Answer language: English. Language help: off.\n"), "the natural style is the default");
        assert!(text.contains("<question id=\"s0\">\nWhat is your notice period?\n</question id=\"s0\">"));
        assert!(text.contains("Task: Answer the question as Me"));
        assert!(text.ends_with("</now>\n"), "the settings and the task come last");
        assert!(text.matches(NONE).count() >= 8);
    }
}
