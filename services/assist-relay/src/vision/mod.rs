//! Screen help: the person picks one window (their own editor or browser, or the meeting window showing the other
//! side's shared screen) and asks about it. The app sends one picture of that window with the question; the relay asks
//! a vision model and answers with what the person can say out loud, plus code with where it goes.
//!
//! Three kinds of question (`Intent`):
//! - **explain** (plan CA-C2): what is on the screen (a repo, a page, a file, some code) in Natural spoken style, with
//!   the key lines copied from the screen and short notes; a repo home or a file list gets "Let me open … first", a
//!   long file "Let me scroll down a little";
//! - **change** (CA-C4, the answer side): planned first (the files to change), the smallest change per file, and an
//!   honest spoken caveat with the time for exact, tested code scaled to the size of the change (added by the relay,
//!   never left to the model);
//! - **write** (CA-C3): new code, SQL, a schema or logic, explained in two or three spoken sentences; no picture needed.
//!
//! What the model may say is only what it can read in the picture, the question, the call's last 30 seconds, the brief
//! and the session's short screen memory (the files and functions seen before). Without a picture, a file name the
//! model gives that none of those name (and that its plan doesn't mark new) is dropped.
//!
//! Pictures live in memory for one request: never stored, never logged (sizes only), never sent to the server. The
//! screen memory is names only, in memory, and goes when the session ends.

pub mod eval;
pub mod image;
pub mod lint;
pub mod sandbox;

use std::fmt;
use std::sync::Arc;
use std::time::Duration;

use futures_util::StreamExt;
use serde::{Deserialize, Serialize};

use crate::background::TaskOutcome;
use crate::config::Limits;
use crate::context::{CallContext, Context, Role, Segment, SegmentKind, TranscriptTurn};
use crate::domain::{Plan, ProviderKind};
use crate::provider::{CompletionRequest, ImageInput, ProviderError, Providers, Purpose, StreamEvent, Usage, worded};
use crate::text::estimate_tokens;

/// The screen-help rules the model reads first (cached).
pub const RULES: &str = include_str!("screen_help.md");

/// The longest window name the app may send.
const MAX_SOURCE_CHARS: usize = 200;
/// The model's spoken sentences, at most, per kind (the relay's own lines come on top).
const EXPLAIN_SENTENCES: usize = 4;
const CHANGE_SENTENCES: usize = 3;
const WRITE_SENTENCES: usize = 3;
/// Key words marked ⟦like this⟧ in the spoken part, at most.
pub const MAX_KEY_WORDS: usize = 4;
/// Files in one answer, at most.
const MAX_BLOCKS: usize = 6;
/// Entries in the session's screen memory, and the longest one.
pub const MEMORY_ENTRIES: usize = 12;
const MEMORY_CHARS: usize = 300;

/// Shows a text field's length instead of its words.
struct Len<'a>(&'a str);

impl fmt::Debug for Len<'_> {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "<{} chars>", self.0.chars().count())
    }
}

// ---------------------------------------------------------------------------------------------------------------
// Messages
// ---------------------------------------------------------------------------------------------------------------

/// What the person wants from the screen.
#[derive(Debug, Clone, Copy, Default, PartialEq, Eq, PartialOrd, Ord, Hash, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Intent {
    /// The relay decides from the question (requests only; an answer always names one of the others).
    #[default]
    Auto,
    Explain,
    Change,
    Write,
}

impl Intent {
    pub fn as_str(self) -> &'static str {
        match self {
            Intent::Auto => "auto",
            Intent::Explain => "explain",
            Intent::Change => "change",
            Intent::Write => "write",
        }
    }
}

/// Whose screen the picture shows: it decides how the person asks for the next step ("Let me open…" on my own
/// screen, "Can you open…?" on theirs).
#[derive(Debug, Clone, Copy, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum ScreenOf {
    #[default]
    Me,
    Other,
}

/// Why the app sent the picture.
#[derive(Debug, Clone, Copy, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Trigger {
    /// The person tapped Look at screen (or Help me now).
    #[default]
    Tap,
    /// The question was about the screen and the picture had changed: sent on its own.
    Auto,
}

/// A value this relay doesn't know (an app newer than it) is the default.
fn lenient<'de, D, T>(deserializer: D) -> Result<T, D::Error>
where
    D: serde::Deserializer<'de>,
    T: serde::de::DeserializeOwned + Default,
{
    let value = serde_json::Value::deserialize(deserializer)?;
    Ok(serde_json::from_value(value).unwrap_or_default())
}

/// `screen_help` (app -> relay).
#[derive(Clone, Default, Deserialize)]
pub struct ScreenHelpRequest {
    /// The question; absent or empty: the line `turn_id` names, or the other side's latest line, or "explain what's
    /// on the screen".
    #[serde(default)]
    pub question: Option<String>,
    #[serde(default)]
    pub turn_id: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub intent: Intent,
    #[serde(default, deserialize_with = "lenient")]
    pub trigger: Trigger,
    /// Ask again on the plan's Go deeper model (counted as one Go deeper).
    #[serde(default)]
    pub deeper: bool,
    /// Files from the person's connected project folder (read-only copies): at most 8 files and 48 KB of text. A request
    /// with files runs on the Go deeper route.
    #[serde(default)]
    pub project: Option<ProjectData>,
    /// One picture of the window; absent for a question that needs no screen.
    #[serde(default)]
    pub frame: Option<FrameData>,
}

/// `screen_help.project`.
#[derive(Clone, Default, Deserialize)]
pub struct ProjectData {
    /// The folder is connected with Apply: only then may the answer carry `edits`.
    #[serde(default)]
    pub connected: bool,
    #[serde(default)]
    pub files: Vec<ProjectFile>,
}

impl fmt::Debug for ProjectData {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("ProjectData").field("connected", &self.connected).field("files", &self.files).finish()
    }
}

/// One file of the project: its path in the folder and its text. Never logged or stored, like pictures.
#[derive(Clone, Default, PartialEq, Eq, Deserialize)]
pub struct ProjectFile {
    pub path: String,
    pub text: String,
}

impl fmt::Debug for ProjectFile {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("ProjectFile").field("path", &Len(&self.path)).field("text", &Len(&self.text)).finish()
    }
}

impl ProjectData {
    /// Within the settings' limits (8 files, 48 KB of text in all, paths of at most 300 characters).
    pub fn fits(&self, config: &ScreenHelpConfig) -> bool {
        let bytes: usize = self.files.iter().map(|f| f.text.len()).sum();
        self.files.len() <= config.max_project_files
            && bytes <= config.max_project_bytes
            && self.files.iter().all(|f| !f.path.trim().is_empty() && f.path.chars().count() <= 300)
    }
}

impl fmt::Debug for ScreenHelpRequest {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("ScreenHelpRequest")
            .field("question", &self.question.as_deref().map(Len))
            .field("turn_id", &self.turn_id)
            .field("intent", &self.intent)
            .field("trigger", &self.trigger)
            .field("deeper", &self.deeper)
            .field("project", &self.project)
            .field("frame", &self.frame)
            .finish()
    }
}

/// The picture as the app sends it.
#[derive(Clone, Deserialize)]
pub struct FrameData {
    /// `image/jpeg` or `image/png` (the bytes decide, so it may be left out).
    #[serde(default)]
    pub media_type: String,
    /// Base64 (standard alphabet; a `data:` URL prefix is accepted).
    pub data: String,
    /// The app's numbers, for its own records; the relay reads the size from the picture itself.
    #[serde(default)]
    pub width: Option<u32>,
    #[serde(default)]
    pub height: Option<u32>,
    /// The window's name ("Zoom Meeting", "UserController.php - shop-admin"). Told to the model; never logged.
    #[serde(default)]
    pub source: String,
    #[serde(default, deserialize_with = "lenient")]
    pub screen_of: ScreenOf,
}

impl fmt::Debug for FrameData {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("FrameData")
            .field("media_type", &self.media_type)
            .field("base64_bytes", &self.data.len())
            .field("width", &self.width)
            .field("height", &self.height)
            .field("source", &Len(&self.source))
            .field("screen_of", &self.screen_of)
            .finish()
    }
}

impl ScreenHelpRequest {
    /// Sizes and ids; the picture's bytes are checked by the session (`image::decode`).
    pub fn validate(&self, limits: &Limits) -> Result<(), &'static str> {
        if self.question.as_ref().is_some_and(|q| q.chars().count() > limits.max_turn_chars) {
            return Err("The question is too long.");
        }
        if let Some(id) = &self.turn_id
            && (id.is_empty() || id.chars().count() > 64)
        {
            return Err("An id is empty or longer than 64 characters.");
        }
        if let Some(frame) = &self.frame {
            if frame.data.trim().is_empty() {
                return Err("The screen picture is empty.");
            }
            if frame.media_type.len() > 64 || frame.source.chars().count() > MAX_SOURCE_CHARS {
                return Err("The screen picture's media type or window name is too long.");
            }
        }
        Ok(())
    }
}

/// `screen_answer` (relay -> app): between `suggestion_start` (kind `screen_help`) and `suggestion_end`.
#[derive(Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct ScreenAnswer {
    pub suggestion_id: String,
    pub intent: Intent,
    /// What the person says out loud: Natural spoken sentences with 2 to 4 ⟦key words⟧ (the card tints them and Copy
    /// drops the marks), no markdown, no code.
    pub say: String,
    /// Where a change goes ("In app/Http/Controllers/UserController.php, in the store method.").
    #[serde(rename = "where")]
    pub where_: Option<String>,
    /// A change's or new code's files, planned first.
    pub plan: Vec<PlanItem>,
    /// The code, one block per file (or one snippet), each with Copy on the card.
    pub code: Vec<CodeBlock>,
    /// The file or page to open next (also said in `say`).
    pub open_next: Option<String>,
    /// The answer is further down: scroll (also said in `say`).
    pub scroll_down: bool,
    /// A change's time for exact, tested code after the call (also said in `say`).
    pub estimate: Option<Estimate>,
    /// The answer reached its output limit, so the code may be incomplete (the card says so).
    #[serde(default)]
    pub truncated: bool,
    /// Edits to the connected project folder, applied only when the person taps Apply. Present only when the request's
    /// project was connected.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub edits: Option<Vec<Edit>>,
    /// Screen-help pictures still allowed (this session, and this month when the token carries the count).
    pub looks_left: Option<u32>,
}

impl fmt::Debug for ScreenAnswer {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("ScreenAnswer")
            .field("suggestion_id", &self.suggestion_id)
            .field("intent", &self.intent)
            .field("say", &Len(&self.say))
            .field("plan", &self.plan.len())
            .field("code", &self.code)
            .field("estimate", &self.estimate)
            .field("looks_left", &self.looks_left)
            .finish()
    }
}

/// `say_delta` (relay -> app): the next finished sentence of the Say tab, before `screen_answer`. `reset`: the earlier
/// ones are gone (the fallback model took over), clear them first.
#[derive(Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct SayDelta {
    pub suggestion_id: String,
    pub text: String,
    pub reset: bool,
}

impl fmt::Debug for SayDelta {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("SayDelta").field("suggestion_id", &self.suggestion_id).field("text", &Len(&self.text)).field("reset", &self.reset).finish()
    }
}

/// One edit to a project file: `find` exactly as the file has it (once), replaced by `replace`; `find` empty for a new
/// file.
#[derive(Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct Edit {
    pub path: String,
    pub find: String,
    pub replace: String,
}

impl fmt::Debug for Edit {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("Edit").field("path", &Len(&self.path)).field("find", &Len(&self.find)).field("replace", &Len(&self.replace)).finish()
    }
}

#[derive(Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct PlanItem {
    pub file: String,
    /// "new", "+1 line", "edit".
    pub change: String,
}

impl fmt::Debug for PlanItem {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("PlanItem").field("file", &Len(&self.file)).field("change", &self.change).finish()
    }
}

#[derive(Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct CodeBlock {
    /// Lower case (`php`, `sql`, `tsx`…); `text` when unknown.
    pub language: String,
    pub code: String,
    /// The file it belongs in; `null` for a snippet.
    pub file_hint: Option<String>,
    /// One short line on what the block does.
    pub note: Option<String>,
}

impl fmt::Debug for CodeBlock {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("CodeBlock").field("language", &self.language).field("code", &Len(&self.code)).finish()
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
pub struct Estimate {
    pub min_minutes: u32,
    pub max_minutes: u32,
}

impl Estimate {
    /// The time for exact, tested code, by the size of the change (its non-empty lines, every file together).
    pub fn for_lines(lines: usize) -> Estimate {
        let (min_minutes, max_minutes) = match lines {
            0..=20 => (15, 30),
            21..=100 => (30, 60),
            _ => (60, 120),
        };
        Estimate { min_minutes, max_minutes }
    }

    /// "15 to 30 minutes", "30 to 60 minutes", "1 to 2 hours".
    pub fn spoken(self) -> String {
        if self.min_minutes == self.max_minutes {
            format!("{} minutes", self.min_minutes)
        } else if self.min_minutes >= 60 && self.min_minutes.is_multiple_of(60) && self.max_minutes.is_multiple_of(60) {
            format!("{} to {} hours", self.min_minutes / 60, self.max_minutes / 60)
        } else {
            format!("{} to {} minutes", self.min_minutes, self.max_minutes)
        }
    }

    /// The sentence every change answer ends with, in the person's voice.
    pub fn closing(self) -> String {
        format!("The logic is right. To make it exact and tested, I'd need about {} after the call.", self.spoken())
    }

    /// The honest lines after a change with code: what was written, then the closing sentence.
    pub fn caveat(self) -> String {
        format!("I've written this without going through the whole project. {}", self.closing())
    }
}

// ---------------------------------------------------------------------------------------------------------------
// Settings
// ---------------------------------------------------------------------------------------------------------------

/// One value per plan (Business is `ultra` in the token).
#[derive(Debug, Clone, PartialEq, Eq, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct PerPlan<T> {
    pub free: T,
    pub pro: T,
    pub ultra: T,
}

impl<T> PerPlan<T> {
    pub fn get(&self, plan: Plan) -> &T {
        match plan {
            Plan::Free => &self.free,
            Plan::Pro => &self.pro,
            Plan::Ultra => &self.ultra,
        }
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct PerIntent {
    pub explain: u32,
    pub change: u32,
    pub write: u32,
}

impl PerIntent {
    pub fn get(&self, intent: Intent) -> u32 {
        match intent {
            Intent::Auto | Intent::Explain => self.explain,
            Intent::Change => self.change,
            Intent::Write => self.write,
        }
    }
}

/// `[screen_help]` in relay.toml.
#[derive(Debug, Clone, PartialEq, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct ScreenHelpConfig {
    /// Plain looks on Standard and Best (every mode but Fast): the first the token allows answers, the next is its
    /// fallback. Anthropic vision models only (any other is skipped).
    pub models: Vec<String>,
    /// Plain looks on Light (Fast: Free, Practice, or a budget stepped down).
    pub light_models: Vec<String>,
    /// Screen Go deeper (`deeper: true`, or a request with project files), Standard: the plan's Go deeper model, with
    /// the plain model as its fallback.
    pub deeper_models: Vec<String>,
    /// Screen Go deeper when the person chose Best (mode `deep` or `max`) and the plan has it.
    pub best_models: Vec<String>,
    /// Screen Go deeper answers one session may have, per plan (counted once their words are shown).
    pub deeper_per_session: PerPlan<u32>,
    /// Project files in one request, at most, and their text in bytes.
    pub max_project_files: usize,
    pub max_project_bytes: usize,
    /// Pictures one session may send, per plan, when the token carries no month count (`screen_looks_left`).
    pub looks_per_session: PerPlan<u32>,
    /// The longest answer, per kind.
    pub max_output_tokens: PerIntent,
    /// The largest picture, decoded.
    pub max_frame_bytes: usize,
    /// The longest side of a picture, in pixels (the API refuses more than 8,000).
    pub max_frame_edge: u32,
    /// A picture's input tokens at most, for the budget's worst case.
    pub image_tokens_max: u32,
    /// Added to each model's first-token timeout: reading a picture takes longer.
    pub first_token_extra_ms: u64,
    /// The whole answer, at most.
    pub answer_timeout_secs: u64,
    /// Requests closer together than this are answered `rate_limited`.
    pub min_gap_ms: u64,
    /// The call's last seconds the model reads (by the turns' start times), and at most this many turns.
    pub transcript_secs: u64,
    pub recent_turns: usize,
    /// Send the spoken part sentence by sentence (`say_delta`) from models held until complete too (Claude Sonnet 5.5
    /// and Opus 5.5, `hold_until_complete`): a hold never holds back the first words (plan CA-A8). A refusal that
    /// comes at the end replaces what was shown with `REFUSAL_LINE` at once. Off: those models answer whole.
    #[serde(default = "default_true")]
    pub stream_held_models: bool,
}

impl Default for ScreenHelpConfig {
    fn default() -> Self {
        ScreenHelpConfig {
            models: vec!["claude-sonnet-5-5".to_owned(), "claude-haiku-5-5".to_owned()],
            light_models: vec!["claude-haiku-5-5".to_owned()],
            deeper_models: vec!["claude-sonnet-5-5".to_owned(), "claude-haiku-5-5".to_owned()],
            best_models: vec!["claude-opus-5-5".to_owned(), "claude-haiku-5-5".to_owned()],
            deeper_per_session: PerPlan { free: 0, pro: 10, ultra: 20 },
            max_project_files: 8,
            max_project_bytes: 48 * 1024,
            looks_per_session: PerPlan { free: 5, pro: 60, ultra: 200 },
            max_output_tokens: PerIntent { explain: 500, change: 1500, write: 1500 },
            max_frame_bytes: 1_400_000,
            max_frame_edge: 8000,
            image_tokens_max: 4800,
            first_token_extra_ms: 3000,
            answer_timeout_secs: 45,
            min_gap_ms: 1000,
            transcript_secs: 30,
            recent_turns: 8,
            stream_held_models: true,
        }
    }
}

fn default_true() -> bool {
    true
}

/// What replaces streamed words when the answer ends in a refusal: calm, and true to what happens next.
pub const REFUSAL_LINE: &str = "Let me take a closer look at that and come back to it.";

impl ScreenHelpConfig {
    pub fn first_token_extra(&self) -> Duration {
        Duration::from_millis(self.first_token_extra_ms)
    }
}

/// The call's last `secs` seconds, by the turns' start times, at most `most` turns (the newest; turns without times
/// count as recent).
pub fn last_seconds(turns: &[TranscriptTurn], secs: u64, most: usize) -> Vec<String> {
    let newest = turns.iter().rev().find_map(|t| t.start_ms);
    let window = secs.saturating_mul(1000);
    let recent: Vec<&TranscriptTurn> = turns
        .iter()
        .rev()
        .take_while(|t| match (t.start_ms, newest) {
            (Some(at), Some(newest)) => newest.saturating_sub(at) <= window,
            _ => true,
        })
        .take(most)
        .collect();
    recent.into_iter().rev().map(TranscriptTurn::line).collect()
}

// ---------------------------------------------------------------------------------------------------------------
// The question
// ---------------------------------------------------------------------------------------------------------------

/// Words that ask what something on screen is.
const EXPLAIN_WORDS: [&str; 9] =
    ["explain", "walk me through", "what does", "what is", "what's", "describe", "tell me what", "how does", "show us how"];

/// Words that ask for a change to code someone already has.
const CHANGE_WORDS: [&str; 23] = [
    "change", "add ", "adding", "modify", "update", "fix", "refactor", "rename", "remove", "delete", "implement",
    "make it", "make the", "can you make", "where would", "where do i", "where should", "how would you add", "move ",
    "replace", "extend", "hook up", "disable",
];

/// Words that ask for new code.
const WRITE_WORDS: [&str; 9] = ["write", "create", "design", "generate", "build", "draft", "give me the code", "code for", "query for"];

/// Things new code is made of: new code when nothing else decides.
const WRITE_NOUNS: [&str; 9] = ["sql", "schema", "query", "table", "migration", "function", "regex", "script", "endpoint"];

/// The kind of question: the app's when it names one, otherwise from the words. With a picture, "explain" and "what
/// does" ask about the screen and a change verb works on it; new code is asked for with "write", "create", "design"; a
/// change verb without a picture of the code is new code too.
pub fn classify(requested: Intent, question: &str, has_frame: bool) -> Intent {
    if requested != Intent::Auto {
        return requested;
    }
    let lower = format!(" {} ", question.to_lowercase());
    let has = |words: &[&str]| words.iter().any(|w| lower.contains(w));
    if has_frame && has(&EXPLAIN_WORDS) {
        Intent::Explain
    } else if has_frame && has(&CHANGE_WORDS) {
        Intent::Change
    } else if has(&WRITE_WORDS) || has(&CHANGE_WORDS) {
        Intent::Write
    } else if has_frame || has(&EXPLAIN_WORDS) {
        Intent::Explain
    } else if has(&WRITE_NOUNS) {
        Intent::Write
    } else {
        Intent::Explain
    }
}

/// What the model is told about the picture (never logged).
#[derive(Clone, PartialEq, Eq)]
pub struct FrameInfo {
    pub width: u32,
    pub height: u32,
    pub source: String,
    pub screen_of: ScreenOf,
}

impl fmt::Debug for FrameInfo {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("FrameInfo")
            .field("width", &self.width)
            .field("height", &self.height)
            .field("source", &Len(&self.source))
            .field("screen_of", &self.screen_of)
            .finish()
    }
}

const TASK_EXPLAIN: &str = "Explain what is on the screen: what it is (a repo, a page, a file or code) and what it \
does, as Me telling the other person. CODE: the 3 to 10 key lines copied exactly from the screen, with a short note as \
a comment on the important ones (no FILE when the picture shows no file name). A page with no code: no block. PLAN \
and WHERE: NONE.";

const TASK_CHANGE: &str = "Me has to change the code on screen. Plan first: PLAN lists every file to change or add. Then \
one block per file with the smallest change. SAY: 2 or 3 sentences on what you'd change and why. Don't add a time \
estimate or a note about reviewing the project: that is added for you.";

const TASK_WRITE: &str = "Write the new code, SQL, schema or logic asked for, complete and runnable. SAY: 2 or 3 \
sentences on the approach. Use the names from the question, the call, the brief or the picture; where none are given, \
choose plain, obvious ones. The language from the brief or the screen. Several files: PLAN lists them, each marked new.";

/// Added to the task when Me's project folder is connected: edits Apply can write.
const PROJECT_EDITS: &str = " The project folder is connected: after the blocks, write one edit per change to a project \
file, each as EDIT: the file's path, then FIND: and the exact lines copied from that file (enough to appear once; \
nothing for a new file), then REPLACE: and the new lines, then END EDIT.";

fn segment(kind: SegmentKind, role: Role, text: String, cache_after: bool) -> Segment {
    Segment { kind, role, tokens: estimate_tokens(&text), text, cache_after }
}

fn brief_lines(call: &CallContext) -> String {
    let brief = &call.brief;
    let lines: Vec<String> = [
        ("Title", &brief.title),
        ("With", &brief.counterpart),
        ("Company", &brief.company),
        ("Goals", &brief.goals),
        ("Done", &brief.done),
        ("Not done", &brief.not_done),
        ("Me's instructions", &brief.instructions),
    ]
    .into_iter()
    .filter(|(_, value)| !value.trim().is_empty())
    .map(|(label, value)| format!("{label}: {}", value.trim()))
    .collect();
    if lines.is_empty() { "(none)".to_owned() } else { lines.join("\n") }
}

/// The text a file name may come from when there is no picture: the question, the call, the brief, the screen memory.
pub fn text_sources(call: &CallContext, lines: &[String], question: &str, memory: &[String]) -> String {
    format!("{question}\n{}\n{}\n{}", lines.join("\n"), brief_lines(call), memory.join("\n"))
}

/// What the model reads: the rules (cached), the meeting and the brief, what was seen on screen before, the call's
/// last seconds and the picture's description, then the task and the question. The picture itself goes before the
/// text of the user turn (the provider places it).
pub fn context(
    call: &CallContext,
    lines: &[String],
    memory: &[String],
    question: &str,
    intent: Intent,
    frame: Option<&FrameInfo>,
    project: Option<&ProjectData>,
) -> Context {
    let call_text = if lines.is_empty() { "(nothing yet)".to_owned() } else { lines.join("\n") };
    let seen = if memory.is_empty() { "(nothing yet)".to_owned() } else { memory.join("\n") };
    let screen = match frame {
        Some(frame) => {
            let source = if frame.source.trim().is_empty() { "a window" } else { frame.source.trim() };
            let whose = match frame.screen_of {
                ScreenOf::Me => "Me's own screen",
                ScreenOf::Other => "the other side's shared screen, seen in the meeting window",
            };
            format!("## The picture\nOne window: {source}, {} x {} pixels, {whose}.", frame.width, frame.height)
        }
        None => "## The picture\nNone: answer from the question, the call and the brief.".to_owned(),
    };
    let task = match intent {
        Intent::Auto | Intent::Explain => TASK_EXPLAIN,
        Intent::Change => TASK_CHANGE,
        Intent::Write => TASK_WRITE,
    };
    let question = if question.trim().is_empty() { "(none: explain what is on the screen)" } else { question.trim() };
    let mut task = task.to_owned();
    let files = match project.filter(|p| !p.files.is_empty()) {
        Some(project) => {
            if project.connected {
                task.push_str(PROJECT_EDITS);
            }
            let listed: Vec<String> = project.files.iter().map(|f| format!("### {}\n```\n{}\n```", f.path.trim(), f.text)).collect();
            format!("\n\n## Files from Me's project (read-only copies)\n{}", listed.join("\n\n"))
        }
        None => String::new(),
    };
    Context {
        segments: vec![
            segment(SegmentKind::Rules, Role::System, RULES.trim_end().to_owned(), true),
            segment(
                SegmentKind::Brief,
                Role::System,
                format!("\n\n## The meeting\n{}\n{}", call.brief.meeting_type.as_str(), brief_lines(call)),
                false,
            ),
            segment(SegmentKind::Memory, Role::User, format!("## Seen earlier on screen\n{seen}"), false),
            segment(SegmentKind::LastTurns, Role::User, format!("\n\n## The call's last 30 seconds\n{call_text}\n\n{screen}{files}"), false),
            segment(SegmentKind::Now, Role::User, format!("\n\n## The task\n{task}"), false),
            segment(SegmentKind::Question, Role::User, format!("\n\n## The question\n{question}"), false),
        ],
        plain: false,
        answer_language: crate::domain::AnswerLanguage::English,
    }
}

// ---------------------------------------------------------------------------------------------------------------
// The answer
// ---------------------------------------------------------------------------------------------------------------

/// The next step the model asked for.
#[derive(Debug, Clone, Default, PartialEq, Eq)]
pub enum Next {
    #[default]
    None,
    Open(String),
    Scroll,
}

/// One block as the model wrote it.
#[derive(Debug, Clone, Default, PartialEq, Eq)]
pub struct RawBlock {
    pub file: String,
    pub language: String,
    pub note: String,
    pub code: String,
}

/// The model's labelled answer, before the relay makes it safe to show.
#[derive(Debug, Clone, Default, PartialEq, Eq)]
pub struct Parsed {
    pub say: String,
    pub where_: String,
    pub next: Next,
    pub seen: String,
    pub plan: Vec<PlanItem>,
    pub blocks: Vec<RawBlock>,
    pub edits: Vec<Edit>,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
enum Label {
    Say,
    Where,
    Next,
    Open,
    Seen,
    Plan,
    File,
    Language,
    Note,
    Code,
    Edit,
}

/// The label a line starts with ("SAY:", "**Where:**"), and the rest of the line.
fn label_of(line: &str) -> Option<(Label, &str)> {
    let stripped = line.trim_start().trim_start_matches(['*', '#', '-', ' ', '_']);
    let (name, rest) = stripped.split_once(':')?;
    let name = name.trim_end_matches(['*', '_', ' ']);
    let label = match name.to_ascii_uppercase().as_str() {
        "SAY" => Label::Say,
        "WHERE" => Label::Where,
        "NEXT" => Label::Next,
        "OPEN" => Label::Open,
        "SEEN" => Label::Seen,
        "PLAN" => Label::Plan,
        "FILE" => Label::File,
        "LANGUAGE" => Label::Language,
        "NOTE" => Label::Note,
        "CODE" => Label::Code,
        "EDIT" => Label::Edit,
        _ => return None,
    };
    Some((label, rest.trim_start_matches(['*', '_']).trim()))
}

fn is_none(text: &str) -> bool {
    let bare = text.trim().trim_end_matches('.').trim_matches(['*', '_', '`']);
    matches!(bare.to_ascii_uppercase().as_str(), "NONE" | "N/A" | "NULL" | "-" | "")
}

fn none_to_empty(text: &str) -> String {
    if is_none(text) { String::new() } else { text.trim().to_owned() }
}

fn is_end_code(line: &str) -> bool {
    matches!(line.trim().trim_matches(['*', '_']).to_ascii_uppercase().as_str(), "END CODE" | "END_CODE" | "ENDCODE")
}

/// A plan line: "routes/web.php (+1 line)", "- ChatController.php: new".
fn plan_item(line: &str) -> Option<PlanItem> {
    let line = line.trim().trim_start_matches(['-', '*', '\u{2022}', ' ']).trim();
    if is_none(line) {
        return None;
    }
    let (file, change) = match line.split_once('(') {
        Some((file, rest)) => (file.trim(), rest.trim_end().trim_end_matches(')').trim()),
        None => match line.split_once(": ").or_else(|| line.split_once(" - ")).or_else(|| line.split_once(" \u{2014} ")) {
            Some((file, change)) => (file.trim(), change.trim()),
            None => (line, "edit"),
        },
    };
    let file = file.trim_matches(['`', '*', '"']).trim();
    (!file.is_empty()).then(|| PlanItem { file: file.to_owned(), change: if change.is_empty() { "edit".to_owned() } else { change.to_owned() } })
}

/// Reads the labelled shape. A block's code runs from `CODE:` to `END CODE`, or to a bare `FILE:` at the start of a
/// line (a model that forgot `END CODE`); a comment such as `# File: app.py` or `-- File: report.sql` is code. An
/// answer with no labels at all is taken as the spoken part, with its fenced blocks as code.
pub fn parse(text: &str) -> Parsed {
    let mut parsed = Parsed::default();
    let mut current: Option<Label> = None;
    let mut seen_label = false;
    let mut block = RawBlock::default();
    let mut in_code = false;
    let mut code_lines: Vec<&str> = Vec::new();
    let mut next_text = String::new();

    let flush = |parsed: &mut Parsed, block: &mut RawBlock, code_lines: &mut Vec<&str>| {
        let (code, fence_language) = strip_fences(&code_lines.join("\n"));
        code_lines.clear();
        let mut done = std::mem::take(block);
        done.code = if is_none(&code) { String::new() } else { code };
        if done.language.is_empty() {
            done.language = fence_language;
        }
        if !done.code.trim().is_empty() {
            parsed.blocks.push(done);
        }
    };

    // An edit being read: its path, the FIND lines, the REPLACE lines, and which of the two is being read.
    let mut edit: Option<(String, Vec<&str>, Vec<&str>, bool)> = None;
    for line in text.lines() {
        if let Some((path, find, replace, in_replace)) = edit.as_mut() {
            let bare = line.trim().trim_matches(['*', '_']).to_ascii_uppercase();
            if bare == "END EDIT" || bare == "END_EDIT" {
                let (find_text, _) = strip_fences(&find.join("\n"));
                let (replace_text, _) = strip_fences(&replace.join("\n"));
                parsed.edits.push(Edit { path: std::mem::take(path), find: find_text, replace: replace_text });
                edit = None;
            } else if let Some(rest) = line.strip_prefix("FIND:").filter(|_| !*in_replace) {
                let rest = rest.trim();
                if !rest.is_empty() {
                    find.push(rest);
                }
            } else if let Some(rest) = line.strip_prefix("REPLACE:") {
                *in_replace = true;
                let rest = rest.trim();
                if !rest.is_empty() {
                    replace.push(rest);
                }
            } else if *in_replace {
                replace.push(line);
            } else {
                find.push(line);
            }
            continue;
        }
        if in_code {
            if is_end_code(line) {
                in_code = false;
                flush(&mut parsed, &mut block, &mut code_lines);
                current = None;
                continue;
            }
            if let Some(rest) = line.strip_prefix("EDIT:") {
                // A model that went on to its edits without END CODE.
                in_code = false;
                flush(&mut parsed, &mut block, &mut code_lines);
                edit = Some((rest.trim().trim_matches(['`', '"']).to_owned(), Vec::new(), Vec::new(), false));
                current = None;
                continue;
            }
            match line.strip_prefix("FILE:") {
                Some(rest) => {
                    in_code = false;
                    flush(&mut parsed, &mut block, &mut code_lines);
                    block.file = none_to_empty(rest);
                    current = Some(Label::File);
                }
                None => code_lines.push(line),
            }
            continue;
        }
        if let Some((label, rest)) = label_of(line) {
            seen_label = true;
            current = Some(label);
            match label {
                Label::Edit => {
                    seen_label = true;
                    edit = Some((rest.trim_matches(['`', '"']).to_owned(), Vec::new(), Vec::new(), false));
                }
                Label::Code => {
                    in_code = true;
                    if !rest.is_empty() {
                        code_lines.push(rest);
                    }
                }
                Label::File => block.file = none_to_empty(rest),
                Label::Language => block.language = none_to_empty(rest).to_ascii_lowercase(),
                Label::Note => block.note = none_to_empty(rest),
                Label::Plan => parsed.plan.extend(plan_item(rest)),
                Label::Next => next_text = rest.to_owned(),
                Label::Open => next_text = if is_none(rest) { String::new() } else { format!("OPEN {rest}") },
                Label::Say | Label::Where | Label::Seen => append(text_field(&mut parsed, label), rest),
            }
            continue;
        }
        match current {
            Some(Label::Plan) => parsed.plan.extend(plan_item(line)),
            Some(label @ (Label::Say | Label::Where | Label::Seen)) => append(text_field(&mut parsed, label), line),
            _ => {}
        }
    }
    if in_code {
        flush(&mut parsed, &mut block, &mut code_lines);
    }
    if !seen_label {
        return unlabelled(text);
    }
    parsed.say = none_to_empty(&parsed.say);
    parsed.where_ = none_to_empty(&parsed.where_);
    parsed.seen = none_to_empty(&parsed.seen);
    parsed.next = next_of(&next_text);
    parsed
}

fn append(field: &mut String, line: &str) {
    if line.trim().is_empty() {
        return;
    }
    if !field.is_empty() {
        field.push('\n');
    }
    field.push_str(line.trim());
}

fn text_field(parsed: &mut Parsed, label: Label) -> &mut String {
    match label {
        Label::Where => &mut parsed.where_,
        Label::Seen => &mut parsed.seen,
        _ => &mut parsed.say,
    }
}

fn next_of(text: &str) -> Next {
    let text = text.trim();
    if is_none(text) {
        return Next::None;
    }
    let upper = text.to_ascii_uppercase();
    if upper.starts_with("SCROLL") {
        return Next::Scroll;
    }
    let name = if upper.starts_with("OPEN") { text[4..].trim_start_matches([':', ' ']) } else { text };
    let name = name.trim().trim_matches(['`', '"', '\'', '*', '\u{27E6}', '\u{27E7}']).trim_end_matches(['.', '?']).trim();
    if name.is_empty() { Next::None } else { Next::Open(name.to_owned()) }
}

/// The code without ``` fences, and the fence's language when it named one.
fn strip_fences(code: &str) -> (String, String) {
    let mut lines: Vec<&str> = code.lines().collect();
    let mut language = String::new();
    while lines.first().is_some_and(|l| l.trim().is_empty()) {
        lines.remove(0);
    }
    if let Some(first) = lines.first()
        && let Some(rest) = first.trim().strip_prefix("```")
    {
        language = rest.trim().to_ascii_lowercase();
        lines.remove(0);
    }
    while lines.last().is_some_and(|l| l.trim().is_empty()) {
        lines.pop();
    }
    if lines.last().is_some_and(|l| l.trim() == "```") {
        lines.pop();
    }
    (lines.join("\n").trim_end().to_owned(), language)
}

/// An answer without labels: the text outside fenced blocks is the spoken part, each block a snippet.
fn unlabelled(text: &str) -> Parsed {
    let mut parsed = Parsed::default();
    let mut say = Vec::new();
    let mut rest = text;
    while let Some(start) = rest.find("```") {
        say.push(rest[..start].trim().to_owned());
        let after = &rest[start + 3..];
        let (inside, tail) = match after.find("```") {
            Some(end) => (&after[..end], &after[end + 3..]),
            None => (after, ""),
        };
        let (language, code) = match inside.split_once('\n') {
            Some((first, body)) if !first.trim().contains(' ') => (first.trim().to_ascii_lowercase(), body),
            _ => (String::new(), inside),
        };
        let code = code.trim_matches('\n').trim_end().to_owned();
        if !code.is_empty() {
            parsed.blocks.push(RawBlock { language, code, ..RawBlock::default() });
        }
        rest = tail;
    }
    say.push(rest.trim().to_owned());
    parsed.say = say.into_iter().filter(|s| !s.is_empty()).collect::<Vec<_>>().join(" ");
    parsed
}

/// Splits spoken text into sentences at `.`, `?` or `!` followed by a space (so "web.php" stays whole).
pub fn sentences(text: &str) -> Vec<String> {
    let mut out = Vec::new();
    let mut current = String::new();
    let chars: Vec<char> = text.chars().collect();
    for (i, c) in chars.iter().enumerate() {
        current.push(*c);
        let end = matches!(c, '.' | '?' | '!') && chars.get(i + 1).is_none_or(|next| next.is_whitespace());
        if end {
            let sentence = current.trim().to_owned();
            if !sentence.is_empty() {
                out.push(sentence);
            }
            current.clear();
        }
    }
    let rest = current.trim();
    if !rest.is_empty() {
        out.push(rest.to_owned());
    }
    out
}

/// `**bold**` as a key word: ⟦bold⟧ (an unpaired `**` is dropped).
fn bold_to_marks(line: &str) -> String {
    let parts: Vec<&str> = line.split("**").collect();
    if parts.len().is_multiple_of(2) {
        return parts.concat();
    }
    let mut out = String::with_capacity(line.len());
    for (i, part) in parts.iter().enumerate() {
        if i > 0 {
            out.push(if i % 2 == 1 { '\u{27E6}' } else { '\u{27E7}' });
        }
        out.push_str(part);
    }
    out
}

/// `*italic*` as plain words: a `*` that opens a word and one that closes it. Any other `*` ("5 * 3", "*.php") stays.
fn strip_italics(line: &str) -> String {
    let chars: Vec<char> = line.chars().collect();
    let opens = |i: usize| {
        chars[i] == '*'
            && i.checked_sub(1).is_none_or(|j| !chars[j].is_alphanumeric())
            && chars.get(i + 1).is_some_and(|c| c.is_alphanumeric() || *c == '\u{27E6}')
    };
    let closes = |i: usize| {
        chars[i] == '*'
            && i.checked_sub(1).is_some_and(|j| chars[j].is_alphanumeric() || matches!(chars[j], '\u{27E7}' | '.' | ',' | '?' | '!'))
            && chars.get(i + 1).is_none_or(|c| !c.is_alphanumeric())
    };
    let mut drop = vec![false; chars.len()];
    let mut open: Option<usize> = None;
    for i in 0..chars.len() {
        match open {
            Some(at) if closes(i) => {
                drop[at] = true;
                drop[i] = true;
                open = None;
            }
            None if opens(i) => open = Some(i),
            _ => {}
        }
    }
    chars.iter().zip(drop).filter(|(_, d)| !d).map(|(c, _)| *c).collect()
}

/// Key-word marks made well formed: a mark inside a mark (`**⟦x⟧**` becomes ⟦⟦x⟧⟧) collapses into one, an empty
/// mark and an unpaired ⟦ or ⟧ go.
pub fn fix_marks(text: &str) -> String {
    let mut out = String::with_capacity(text.len());
    let mut depth = 0usize;
    let mut open_at: Option<usize> = None;
    for c in text.chars() {
        match c {
            '\u{27E6}' => {
                if depth == 0 {
                    open_at = Some(out.len());
                    out.push(c);
                }
                depth += 1;
            }
            '\u{27E7}' => match depth {
                0 => {}
                1 => {
                    depth = 0;
                    match open_at.take() {
                        // An empty mark: nothing to tint.
                        Some(at) if out.len() == at + '\u{27E6}'.len_utf8() => {
                            out.truncate(at);
                        }
                        _ => out.push(c),
                    }
                }
                _ => depth -= 1,
            },
            _ => out.push(c),
        }
    }
    if depth > 0
        && let Some(at) = open_at
    {
        out.remove(at);
    }
    out
}

/// A line that starts a sentence of its own: a heading or a list item. Returns the line without its marker.
fn structural(line: &str) -> Option<&str> {
    if let Some(rest) = line.strip_prefix('#') {
        return Some(rest.trim_start_matches('#').trim_start());
    }
    for marker in ["- ", "* ", "\u{2022} ", "> "] {
        if let Some(rest) = line.strip_prefix(marker) {
            return Some(rest.trim_start());
        }
    }
    let digits = line.chars().take_while(char::is_ascii_digit).count();
    if (1..3).contains(&digits) {
        let rest = &line[digits..];
        return rest.strip_prefix(". ").or_else(|| rest.strip_prefix(") ")).map(str::trim_start);
    }
    None
}

/// The spoken part as plain sentences: headings, list markers, code ticks and italics go, bold becomes a ⟦key word⟧,
/// a heading or a list item ends as a sentence while wrapped lines join, and everything is one paragraph. "the
/// store() method" becomes "the store method".
pub fn spoken(text: &str) -> String {
    let mut parts: Vec<String> = Vec::new();
    let mut current = String::new();
    let flush = |current: &mut String, parts: &mut Vec<String>| {
        let mut sentence = std::mem::take(current).trim().to_owned();
        if sentence.is_empty() {
            return;
        }
        if !sentence.ends_with(['.', '?', '!', ':', ',', '…']) {
            sentence.push('.');
        }
        parts.push(sentence);
    };
    for line in text.lines() {
        let line = line.trim();
        if line.is_empty() {
            flush(&mut current, &mut parts);
            continue;
        }
        let (line, own) = match structural(line) {
            Some(rest) => (rest, true),
            None => (line, false),
        };
        let line = line.strip_prefix("Say:").or_else(|| line.strip_prefix("SAY:")).map_or(line, str::trim_start);
        let cleaned = strip_italics(&bold_to_marks(line)).replace('`', "").replace("()", "");
        if own {
            flush(&mut current, &mut parts);
        }
        if !current.is_empty() {
            current.push(' ');
        }
        current.push_str(cleaned.trim());
        if own {
            flush(&mut current, &mut parts);
        }
    }
    flush(&mut current, &mut parts);
    fix_marks(&parts.join(" ").split_whitespace().collect::<Vec<_>>().join(" "))
}

/// Keeps the first `most` ⟦key words⟧; later marks are dropped, their words kept.
pub fn cap_marks(text: &str, most: usize) -> String {
    let mut out = String::with_capacity(text.len());
    let mut opened = 0usize;
    let mut inside = false;
    for c in text.chars() {
        match c {
            '\u{27E6}' => {
                opened += 1;
                inside = true;
                if opened <= most {
                    out.push(c);
                }
            }
            '\u{27E7}' => {
                if inside && opened <= most {
                    out.push(c);
                }
                inside = false;
            }
            _ => out.push(c),
        }
    }
    out
}

/// The ⟦key words⟧ in a text.
pub fn key_words(text: &str) -> Vec<String> {
    let mut words = Vec::new();
    let mut rest = text;
    while let Some(start) = rest.find('\u{27E6}') {
        let after = &rest[start + '\u{27E6}'.len_utf8()..];
        let Some(end) = after.find('\u{27E7}') else { break };
        words.push(after[..end].to_owned());
        rest = &after[end + '\u{27E7}'.len_utf8()..];
    }
    words
}

/// Sentences the relay says itself (the change caveat, the next step), or that only fill: dropped from the model's.
fn is_dropped_sentence(sentence: &str) -> bool {
    let lower = sentence.to_lowercase();
    let bare = lower.trim_end_matches(['.', '!']).trim();
    lower.contains("without reviewing")
        || lower.contains("without going through")
        || lower.contains("exact and tested")
        || lower.contains("tested code")
        || lower.contains("the logic is right")
        || (lower.contains("minutes") && lower.contains("after the call"))
        || lower.contains("let me open")
        || lower.contains("can you open")
        || lower.contains("scroll down")
        || matches!(bare, "great question" | "certainly" | "sure" | "absolutely" | "of course" | "good question")
}

const CODE_EXTENSIONS: [&str; 52] = [
    "php", "js", "jsx", "ts", "tsx", "mjs", "cjs", "py", "rb", "go", "rs", "java", "kt", "kts", "swift", "sql", "vue",
    "svelte", "css", "scss", "sass", "less", "html", "htm", "json", "yml", "yaml", "toml", "xml", "md", "env", "c", "h",
    "cpp", "hpp", "cc", "cs", "dart", "sh", "ps1", "gradle", "lock", "ini", "conf", "twig", "erb", "ejs", "hbs",
    "graphql", "gql", "prisma", "tf",
];

/// Names that end like a file but are products ("Node.js", "Next.js").
const NOT_FILES: [&str; 19] = [
    "node", "next", "vue", "nuxt", "express", "react", "angular", "three", "d3", "chart", "socket", "ember", "backbone", "deno",
    "alpine", "inertia", "day", "moment", "nest",
];

/// Folders a project path usually starts with: "src/components" is a path, "client-side/server-side" is not.
const PATH_ROOTS: [&str; 24] = [
    "app", "src", "lib", "routes", "database", "resources", "public", "config", "tests", "test", "components", "pages",
    "includes", "assets", "sql", "scripts", "bootstrap", "storage", "views", "api", "server", "client", "packages", "docs",
];

/// The file names and paths in a text: words with a code file's extension or a path with a slash (never a URL).
pub fn file_names(text: &str) -> Vec<String> {
    let mut names = Vec::new();
    for word in text.split_whitespace() {
        let word = word.trim_matches(|c: char| {
            matches!(c, ',' | ';' | ':' | '(' | ')' | '[' | ']' | '"' | '\'' | '?' | '!' | '`' | '*' | '\u{27E6}' | '\u{27E7}')
        });
        let word = word.trim_end_matches('.');
        if word.contains("://") || word.len() < 3 {
            continue;
        }
        let extension = word.rsplit_once('.').filter(|(stem, ext)| {
            !stem.is_empty() && !stem.ends_with('/') && CODE_EXTENSIONS.contains(&ext.to_ascii_lowercase().as_str())
        });
        let parts: Vec<&str> = word.split('/').filter(|part| !part.is_empty()).collect();
        let first = parts.first().map(|p| p.trim_start_matches('.').to_ascii_lowercase()).unwrap_or_default();
        // A project path: three or more parts, or a known first folder, or a folder ending in "/".
        let is_path = word.contains('/')
            && !word.contains("//")
            && !parts.is_empty()
            && word.chars().any(char::is_alphabetic)
            && (parts.len() >= 3 || (parts.len() == 2 && PATH_ROOTS.contains(&first.as_str())) || (parts.len() == 1 && word.ends_with('/') && PATH_ROOTS.contains(&first.as_str())));
        let product = extension.is_some_and(|(stem, _)| !word.contains('/') && NOT_FILES.contains(&stem.to_ascii_lowercase().as_str()));
        if (extension.is_some() || is_path) && !product {
            names.push(word.to_owned());
        }
    }
    names
}

/// Whether `name` appears in `sources`, by its whole path or (for a path) its last part.
pub fn name_in(name: &str, sources: &str) -> bool {
    let haystack = sources.to_lowercase();
    let lower = name.to_lowercase();
    haystack.contains(&lower) || lower.rsplit('/').next().is_some_and(|base| base.contains('.') && haystack.contains(base))
}

/// The language from a file's extension, when the model named none.
fn language_of(file: &str) -> Option<&'static str> {
    let ext = file.rsplit_once('.')?.1.to_ascii_lowercase();
    Some(match ext.as_str() {
        "php" => "php",
        "js" | "mjs" | "cjs" => "javascript",
        "jsx" => "jsx",
        "ts" => "typescript",
        "tsx" => "tsx",
        "py" => "python",
        "rb" => "ruby",
        "go" => "go",
        "rs" => "rust",
        "java" => "java",
        "kt" | "kts" => "kotlin",
        "swift" => "swift",
        "sql" => "sql",
        "vue" => "vue",
        "dart" => "dart",
        "cs" => "csharp",
        "json" => "json",
        "html" | "htm" => "html",
        "css" => "css",
        _ => return None,
    })
}

fn clean_language(language: &str) -> String {
    language
        .trim()
        .to_ascii_lowercase()
        .chars()
        .filter(|c| c.is_ascii_alphanumeric() || matches!(c, '+' | '#' | '-' | '.'))
        .take(24)
        .collect()
}

/// A finished answer without its ids.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct AnswerBody {
    pub intent: Intent,
    pub say: String,
    pub where_: Option<String>,
    pub plan: Vec<PlanItem>,
    pub code: Vec<CodeBlock>,
    pub open_next: Option<String>,
    pub scroll_down: bool,
    pub estimate: Option<Estimate>,
    /// What the model read on the screen, for the session's screen memory (names only).
    pub seen: Option<String>,
    /// The answer reached its output limit: the code may be cut.
    pub truncated: bool,
    /// Edits to the connected project (`None` when it isn't connected).
    pub edits: Option<Vec<Edit>>,
}

impl AnswerBody {
    pub fn into_answer(self, suggestion_id: String, looks_left: Option<u32>) -> ScreenAnswer {
        ScreenAnswer {
            suggestion_id,
            intent: self.intent,
            say: self.say,
            where_: self.where_,
            plan: self.plan,
            code: self.code,
            open_next: self.open_next,
            scroll_down: self.scroll_down,
            estimate: self.estimate,
            truncated: self.truncated,
            edits: self.edits,
            looks_left,
        }
    }
}

/// Whether a name may be used: with a picture any (the relay can't check what the model read), without one only a name
/// in `sources` or in `new_files` (what the answer marks new).
fn known(name: &str, sources: Option<&str>, new_files: &[String]) -> bool {
    sources.is_none_or(|sources| name_in(name, sources)) || new_files.iter().any(|new| name_in(name, new))
}

fn invented(text: &str, sources: Option<&str>, new_files: &[String]) -> bool {
    file_names(text).iter().any(|name| !known(name, sources, new_files))
}

/// The files an answer marks new: its plan's `new` lines, and for new code (`write`) every block's file.
fn new_files(parsed: &Parsed, intent: Intent) -> Vec<String> {
    let planned = parsed.plan.iter().filter(|item| item.change.to_lowercase().contains("new")).map(|item| item.file.clone());
    let written = parsed.blocks.iter().filter(|_| intent == Intent::Write).map(|block| block.file.trim().to_owned());
    planned.chain(written).filter(|f| !f.is_empty()).collect()
}

/// The model's spoken sentences as the card may show them: plain, none of the relay's own lines or fillers, no file
/// name nothing shows, at most the kind's count.
fn model_sentences(say: &str, intent: Intent, sources: Option<&str>, new_files: &[String]) -> Vec<String> {
    let limit = match intent {
        Intent::Auto | Intent::Explain => EXPLAIN_SENTENCES,
        Intent::Change => CHANGE_SENTENCES,
        Intent::Write => WRITE_SENTENCES,
    };
    sentences(&spoken(say)).into_iter().filter(|s| !is_dropped_sentence(s) && !invented(s, sources, new_files)).take(limit).collect()
}

/// The model's answer made safe to show and say.
///
/// `sources` is the question, the call, the brief and the screen memory when there was no picture: a file name the
/// model gives that is not in them (and that the answer doesn't mark new) is dropped. With a picture the relay can't
/// check what the model read; the rules and the eval's lint guard it. `screen_of` decides how the next step is said.
/// `None` when nothing usable is left.
pub fn finish(parsed: Parsed, intent: Intent, sources: Option<&str>, screen_of: ScreenOf, project: Option<&ProjectData>) -> Option<AnswerBody> {
    let new_files = new_files(&parsed, intent);
    let invented = |text: &str| invented(text, sources, &new_files);

    let plan: Vec<PlanItem> = parsed
        .plan
        .iter()
        .filter(|item| !invented(&item.file))
        .take(MAX_BLOCKS)
        .map(|item| PlanItem { file: unmarked(&item.file), change: unmarked(&item.change) })
        .collect();
    let edits = project.filter(|p| p.connected).map(|project| checked_edits(&parsed.edits, project));
    let where_ = Some(spoken(&parsed.where_).replace(['\u{27E6}', '\u{27E7}'], "")).filter(|w| !w.is_empty() && !invented(w));
    let (open_next, scroll_down) = match &parsed.next {
        Next::Open(name) if !invented(name) => (Some(name.clone()), false),
        Next::Scroll => (None, true),
        _ => (None, false),
    };
    let mut kept = model_sentences(&parsed.say, intent, sources, &new_files);

    let code: Vec<CodeBlock> = parsed
        .blocks
        .iter()
        .take(MAX_BLOCKS)
        .map(|block| {
            let file_hint = Some(block.file.trim().trim_matches('`').to_owned()).filter(|f| !f.is_empty() && !invented(f));
            let language = match clean_language(&block.language) {
                language if !language.is_empty() => language,
                _ => file_hint.as_deref().and_then(language_of).unwrap_or("text").to_owned(),
            };
            let note = Some(spoken(&block.note).replace(['\u{27E6}', '\u{27E7}'], "")).filter(|n| !n.is_empty());
            CodeBlock { language, code: unmarked(&block.code), file_hint: file_hint.map(|f| unmarked(&f)), note }
        })
        .collect();

    if kept.is_empty() && !code.is_empty() {
        kept.push("Here's how I'd \u{27E6}write\u{27E7} it.".to_owned());
    }
    // The relay's next-step line marks its file: the model keeps one key word fewer.
    let model_marks = if open_next.is_some() { MAX_KEY_WORDS - 1 } else { MAX_KEY_WORDS };
    let mut say = cap_marks(&kept.join(" "), model_marks);
    let mut add = |line: String| {
        if !say.is_empty() {
            say.push(' ');
        }
        say.push_str(&line);
    };
    match (&open_next, scroll_down, screen_of) {
        (Some(open), _, ScreenOf::Me) => add(format!("Let me open \u{27E6}{open}\u{27E7} first.")),
        (Some(open), _, ScreenOf::Other) => add(format!("Can you open \u{27E6}{open}\u{27E7}?")),
        (None, true, ScreenOf::Me) => add("Let me scroll down a little.".to_owned()),
        (None, true, ScreenOf::Other) => add("Can you scroll down a little?".to_owned()),
        _ => {}
    }
    // Every change answer ends with the honest line, its time by the size of the change (code and edits together).
    let estimate = (intent == Intent::Change).then(|| {
        let changed = code.iter().map(|block| block.code.as_str()).chain(edits.iter().flatten().map(|e| e.replace.as_str()));
        Estimate::for_lines(changed.flat_map(str::lines).filter(|l| !l.trim().is_empty()).count())
    });
    let wrote = !code.is_empty() || edits.as_ref().is_some_and(|e| !e.is_empty());
    if let Some(estimate) = estimate {
        add(if wrote { estimate.caveat() } else { estimate.closing() });
    }
    // Marks well formed once more over the joined lines, within the cap.
    let say = cap_marks(&fix_marks(&say), MAX_KEY_WORDS);
    if say.trim().is_empty() {
        return None;
    }
    let where_ = where_.or_else(|| {
        (intent == Intent::Change).then(|| code.iter().find_map(|block| block.file_hint.clone()).map(|f| format!("In {f}."))).flatten()
    });
    let seen = Some(parsed.seen.chars().take(MEMORY_CHARS).collect::<String>()).filter(|s| !s.trim().is_empty());
    Some(AnswerBody { intent, say, where_, plan, code, open_next, scroll_down, estimate, seen, truncated: false, edits })
}

/// Text without key-word marks: they belong in `say` only.
fn unmarked(text: &str) -> String {
    text.replace(['\u{27E6}', '\u{27E7}'], "")
}

/// A new file's path the app may create inside the connected folder: relative, plain parts, no `..`, `\\`, `:`, `~`
/// or leading `./`.
fn safe_new_path(path: &str) -> bool {
    !path.is_empty()
        && !path.starts_with('/')
        && !path.starts_with("./")
        && !path.contains(['\\', ':', '~'])
        && path.split('/').all(|part| !part.is_empty() && part != "." && part != "..")
}

/// The edits Apply may write: to a project file, `find` exactly as the file has it, once; a new file (not one of the
/// project's) with `find` empty. Anything else is dropped. At most `MAX_BLOCKS * 2`.
fn checked_edits(edits: &[Edit], project: &ProjectData) -> Vec<Edit> {
    edits
        .iter()
        .filter_map(|edit| {
            let path = unmarked(edit.path.trim());
            let (find, replace) = (unmarked(&edit.find), unmarked(&edit.replace));
            let ok = match project.files.iter().find(|f| f.path.trim() == path) {
                Some(file) => !find.trim().is_empty() && file.text.matches(find.as_str()).count() == 1,
                None => find.trim().is_empty() && safe_new_path(&path),
            };
            ok.then_some(Edit { path, find, replace })
        })
        .take(MAX_BLOCKS * 2)
        .collect()
}

/// The spoken part while the model writes it: each finished sentence of SAY, cleaned as `finish` cleans it, so the
/// card can show the first words before the code is written. `screen_answer.say` replaces them at the end (it adds
/// the next step and the caveat, and may differ a little).
#[derive(Debug, Clone)]
pub struct SayStream {
    raw: String,
    intent: Intent,
    sources: Option<String>,
    /// Sentences of SAY looked at so far, and those sent.
    seen: usize,
    sent: usize,
    marks: usize,
    done: bool,
}

impl SayStream {
    pub fn new(intent: Intent, sources: Option<String>) -> Self {
        SayStream { raw: String::new(), intent, sources, seen: 0, sent: 0, marks: 0, done: false }
    }

    /// The SAY text so far, and whether it is finished (the next label began).
    fn say_so_far(&self) -> Option<(String, bool)> {
        let mut say = String::new();
        let mut inside = false;
        for line in self.raw.split_inclusive('\n') {
            match label_of(line.trim_end()) {
                Some((Label::Say, rest)) if !inside => {
                    inside = true;
                    say.push_str(rest);
                    if line.ends_with('\n') {
                        say.push('\n');
                    }
                }
                // The next label (its colon is written): SAY is finished.
                Some(_) if inside => return Some((say, true)),
                _ if inside => say.push_str(line),
                _ => {}
            }
        }
        inside.then_some((say, false))
    }

    /// Adds the model's next words; the sentences that are now finished, each ready to show.
    pub fn push(&mut self, piece: &str) -> Vec<String> {
        if self.done {
            return Vec::new();
        }
        self.raw.push_str(piece);
        let Some((say, finished)) = self.say_so_far() else {
            return Vec::new();
        };
        self.done = finished;
        let mut all = sentences(&spoken(&say));
        if !finished {
            // The last one may still be growing.
            all.pop();
        }
        let limit = match self.intent {
            Intent::Auto | Intent::Explain => EXPLAIN_SENTENCES,
            Intent::Change => CHANGE_SENTENCES,
            Intent::Write => WRITE_SENTENCES,
        };
        let mut out = Vec::new();
        for sentence in all.into_iter().skip(self.seen) {
            self.seen += 1;
            // Files the answer marks new come later: without a picture, a sentence naming any file waits for the end.
            if self.sent >= limit || is_dropped_sentence(&sentence) || invented(&sentence, self.sources.as_deref(), &[]) {
                continue;
            }
            let room = (MAX_KEY_WORDS - 1).saturating_sub(self.marks);
            let sentence = fix_marks(&cap_marks(&fix_marks(&sentence), room));
            self.marks += key_words(&sentence).len();
            self.sent += 1;
            out.push(sentence);
        }
        out
    }
}

// ---------------------------------------------------------------------------------------------------------------
// The request
// ---------------------------------------------------------------------------------------------------------------

/// A screen-help call's result, as a background call's (`background::TaskRun`), with the model's time to its first
/// words and whether the answer reached its output limit (the code may be cut).
#[derive(Debug, Clone)]
pub struct VisionRun {
    pub result: Result<TaskOutcome, ProviderError>,
    pub abandoned: Vec<(String, ProviderKind, Usage)>,
    /// Attempts that ended without a word (`background::TaskRun`).
    pub empty: Vec<(String, ProviderKind, Usage)>,
    pub first_token: Option<Duration>,
    pub truncated: bool,
}

/// What a running call reports as it goes.
#[derive(Debug, Clone, Copy)]
pub enum RunEvent<'a> {
    /// An attempt's next words (the attempt's number from 0, its model, the words).
    Text(usize, &'a str, &'a str),
    /// An attempt failed (the next model, if any, comes next).
    Failed(usize, &'a str, ProviderError),
}

/// One screen-help call, whole: each model in turn until one answers. The first words must come within the model's
/// first-token timeout plus `first_token_extra`, the whole answer within `answer_timeout_secs`. `on_event` hears each
/// attempt's words as they come and each attempt that fails.
///
/// An attempt that fails after its request was taken is counted as abandoned (estimated: the text and the picture as
/// input). A request the provider turned away unprocessed (no key, rate limited, invalid) costs nothing; one whose
/// picture was refused is not tried on the next model either, which would get the same picture.
#[allow(clippy::too_many_arguments)]
pub async fn run(
    providers: Arc<Providers>,
    config: Arc<crate::config::RelayConfig>,
    models: Vec<String>,
    context: Arc<Context>,
    image: Option<Arc<ImageInput>>,
    image_tokens: u32,
    question: String,
    max_output_tokens: u32,
    mut on_event: impl FnMut(RunEvent<'_>) + Send,
) -> VisionRun {
    let screen = &config.screen_help;
    let timeout = Duration::from_secs(screen.answer_timeout_secs);
    let mut last: Option<ProviderError> = None;
    let mut abandoned = Vec::new();
    let mut empty = Vec::new();
    let input_estimate = context.tokens().saturating_add(image_tokens);
    for (attempt, model) in models.iter().enumerate() {
        let Some(spec) = config.model(model) else { continue };
        let max_output_tokens = max_output_tokens.saturating_add(config.room(spec));
        let request = CompletionRequest {
            model: model.clone(),
            context: context.clone(),
            max_output_tokens,
            options: spec.options.clone(),
            purpose: Purpose::ScreenHelp,
            question: question.clone(),
            image: image.clone(),
        };
        let started = tokio::time::Instant::now();
        let mut first_token = None;
        let mut stream = worded(providers.get(spec.provider).stream(request));
        let mut text = String::new();
        let mut usage = None;
        let mut truncated = false;
        let collected = tokio::time::timeout(timeout, async {
            let mut wait = spec.first_token_timeout() + screen.first_token_extra();
            loop {
                match tokio::time::timeout(wait, stream.next()).await {
                    Err(_) => return Err(ProviderError::Timeout),
                    Ok(None) => return Ok(()),
                    Ok(Some(Err(error))) => return Err(error),
                    Ok(Some(Ok(StreamEvent::Text(piece)))) => {
                        first_token.get_or_insert_with(|| started.elapsed());
                        on_event(RunEvent::Text(attempt, model, &piece));
                        text.push_str(&piece);
                        wait = timeout;
                    }
                    Ok(Some(Ok(StreamEvent::Usage(counts)))) => usage = Some(counts),
                    Ok(Some(Ok(StreamEvent::Thinking))) => wait = timeout,
                    Ok(Some(Ok(StreamEvent::Cut))) => truncated = true,
                    // Screen help never asks for the server-side fallback: one model per attempt, priced as such.
                    Ok(Some(Ok(StreamEvent::Attempts(_) | StreamEvent::Refusal(_) | StreamEvent::Handoff(_)))) => {}
                }
            }
        })
        .await
        .unwrap_or(Err(ProviderError::Timeout));
        let estimate = || Usage { input_tokens: input_estimate, output_tokens: estimate_tokens(&text), ..Usage::default() };
        match collected {
            Ok(()) => {
                let estimated = usage.is_none() || !abandoned.is_empty();
                // The provider said so, or counted as many output tokens as it was allowed: the answer was cut there.
                let truncated = truncated || usage.is_some_and(|u| u.output_tokens >= max_output_tokens);
                let usage = usage.unwrap_or_else(estimate);
                let outcome = TaskOutcome { model: model.clone(), provider: spec.provider, text, usage, fallback_used: attempt > 0, estimated };
                return VisionRun { result: Ok(outcome), abandoned, empty, first_token, truncated };
            }
            Err(error) => {
                on_event(RunEvent::Failed(attempt, model, error));
                if error == ProviderError::Empty {
                    let most = Usage { input_tokens: input_estimate, output_tokens: max_output_tokens, ..Usage::default() };
                    empty.push((model.clone(), spec.provider, usage.unwrap_or(most)));
                } else if !error.unprocessed() {
                    // The input side the provider counted, with the words so far; an estimate when it counted nothing.
                    let spent = match usage {
                        Some(counted) => Usage { output_tokens: counted.output_tokens.max(estimate_tokens(&text)), ..counted },
                        None => estimate(),
                    };
                    abandoned.push((model.clone(), spec.provider, spent));
                }
                last = Some(last.map_or(error, |before| before.then(error)));
                // The picture itself was refused: the next model would get the same picture. Any other invalid request
                // (a model the provider doesn't know, 404) moves on.
                if error == ProviderError::ImageRejected {
                    break;
                }
            }
        }
    }
    VisionRun { result: Err(last.unwrap_or(ProviderError::Unavailable)), abandoned, empty, first_token: None, truncated: false }
}

#[cfg(test)]
mod tests;
