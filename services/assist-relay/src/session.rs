//! One assist session: a single task that owns the call's context, transcript, budget and suggestions, outlives a
//! dropped connection for `resume_grace_secs`, and talks to whichever connection is attached.
//!
//! Suggestions start on the other person's words only, never on mine:
//! - speculatively, when a partial looks like a question and the speech engine reports at least 128 ms of silence;
//!   more words within 700 ms cancel it, and the next pause starts it again;
//! - at the end of the turn, unless the speculative suggestion already answers the same words;
//! - when I ask (help now, regenerate, shorter, formal, translate).
//!
//! A hard question in Balanced also goes to the upgrade model; its answer replaces the draft only if I have not started
//! speaking. Every request is priced against the session's budget, which steps the mode down and, at the end, leaves
//! captions only, without ever closing the connection for it.

use std::collections::{HashMap, VecDeque};
use std::sync::Arc;
use std::time::Duration;

use tokio::sync::mpsc;
use tokio::task::JoinHandle;
use tokio::time::Instant;

use crate::auth::{AuthError, Claims, TokenVerifier};
use crate::budget::{Cause, allowed_modes, bound_micros, choose_mode, cost_micros, estimate_micros, micros_to_usd, worst_micros};
use crate::config::{RelayConfig, Shared, TranscriptScope, caches_an_hour};
use crate::context::{CallContext, Context, ContextBuilder, Reader, RewriteKind, Task, Transcript, TranscriptTurn};
use crate::domain::{
    AnswerLanguage, Channel, DeeperTier, EffectiveMode, KeyWords, LanguageHelp, MeetingType, Mode, PracticeLevel, ProviderKind, Thinking, UiLanguage,
};
use crate::background::{self, LineBuffer, TaskKind, TaskRun};
use crate::internal::{FactsReport, Report, ReportSink, SuggestionText, SummaryReport, UsageRecord};
use crate::pack::Pack;
use crate::protocol::{
    BetterReady, ClientMessage, ContextUpdate, EndStatus, ErrorMessage, Latency, ModeChanged, ModeReason, NewQuestion, PROTOCOL_VERSION, Ready,
    Notice, UpgradeHint,
    ReadyLimits, ServerMessage, Skip, SuggestionEnd, SuggestionKind, SuggestionStart, ThinkingInfo, TokenChunk, TokenRefreshed,
    Fact, PracticeDone, PracticeEnglish, PracticeFeedback, PracticeQuestion, PreparedQuestion, TurnMessage, UsageReport,
};
use crate::provider::{CompletionRequest, ProviderError, Providers, Purpose, StreamEvent, Usage, has_word, worded};
use crate::registry::{Ledger, Registry};
use crate::plain::Plain;
use crate::skip::{GateEnd, SkipGate, is_skip};
use crate::telemetry::{Outcome, SessionEvent, SuggestionRecord, TelemetrySink, Trigger};
use crate::text::{
    SmallTalk, best_prepared, estimate_tokens, filler_count, has_phrase, is_backchannel, looks_like_question, normalize, prepared_score, same_question,
    small_talk, upper_tokens, words,
};
use crate::time::{iso8601, ms, unix_now};

mod companion;
mod screen;

/// WebSocket close codes the relay uses.
pub mod close {
    pub const TOO_BIG: u16 = 1009;
    pub const SERVICE_RESTART: u16 = 1012;
    pub const TOKEN_EXPIRED: u16 = 4401;
    pub const WRONG_SESSION: u16 = 4403;
    /// A companion token for a session that isn't running here, or isn't shown on the phone (V23-33).
    pub const NOT_LIVE: u16 = 4404;
    pub const IDLE: u16 = 4408;
    pub const REPLACED: u16 = 4409;
    /// The phone's view closed: the session ended, or the desktop stopped showing it (after `companion_end`).
    pub const ENDED: u16 = 4410;
}

/// How long one `me_speaking {on: true}` holds without a refresh.
const ME_SPEAKING_TTL: Duration = Duration::from_secs(4);

/// The charged live time a session needs before the month's minutes running out gives it a grace.
const GRACE_AFTER: Duration = Duration::from_secs(60);

/// What this relay can do beyond protocol 1, in `ready.features`.
/// Since pack 2.1: `prep` (context_update.prep), `prepared` (prepared answers at once), `opening` (the client opening at
/// the start) and `practice_feedback` (practice_answered, practice_retry, practice_in_english). Since V23-33
/// `companion` (companion_offer: the session on my phone).
const FEATURES: [&str; 9] = ["go_deeper", "me_speaking", "task_lines_v2", "plan_limits", "prep", "prepared", "opening", "practice_feedback", "companion"];

/// The model name of a suggestion the relay shows with no model call: Me's prepared answer, intro or opening.
pub const PREPARED: &str = "prepared";

/// A model's warm-up key among the reservations.
fn warm_key(model: &str) -> String {
    format!("warm:{model}")
}
/// The longest a cache warm-up may take.
const WARM_TIMEOUT: Duration = Duration::from_secs(15);

/// Tries at one practice question before practice stops.
const PRACTICE_ATTEMPTS: u32 = 3;

/// A provider keeps a written prefix about this long after its last use.
const CACHE_TTL: Duration = Duration::from_secs(300);
/// A live answer's model that is seen thinking (it may, though thinking is off) gets this many times its wait for the first
/// word, when the second model has none either: measured, it speaks after 2.8 to 3.6 s.
const THINKING_PATIENCE: u32 = 2;
/// What a model that is seen thinking writes in a second, at most (measured: 170 to 200 tokens). It counts for an answer that
/// is given up before the provider's final counts.
const THOUGHT_TOKENS_PER_SECOND: u64 = 200;
/// After the first token, a stream that sends nothing for this long has failed.
const STALL_TIMEOUT: Duration = Duration::from_secs(10);
/// Suggestions kept for regenerate, shorter, formal and translate.
const HISTORY: usize = 20;
/// The card's rewrites (Regenerate, Shorter, Detailed…) one at a time and at least this far apart: pressed again sooner,
/// or while one is still being written, the press is answered `rate_limited` with `retry`.
const REWRITE_GAP: Duration = Duration::from_millis(1500);

/// Which route a request runs on (`[routes]`): the fast lane for answers and rewrites, Go deeper, or the automatic
/// upgrade (the mode's upgrade model, when it is turned on).
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
enum RouteKind {
    Answer,
    Deeper,
    Upgrade,
}

impl RouteKind {
    fn as_str(self) -> &'static str {
        match self {
            RouteKind::Answer => "answer",
            RouteKind::Deeper => "deeper",
            RouteKind::Upgrade => "upgrade",
        }
    }
}

/// How one request runs on its model: the pinned options, the longest answer, the wait for the first words, and
/// whether it streams even from a model held until complete.
#[derive(Debug, Clone)]
struct Lane {
    route: RouteKind,
    options: toml::Table,
    max_output_tokens: u32,
    first_token_timeout: Duration,
    stream: bool,
    /// The thinking room within `max_output_tokens` (Go deeper's adaptive thinking): billed in full when the answer
    /// ends before the provider's final counts, since the thinking is never seen.
    thinking_tokens: u32,
    /// The room on top of the words' cap for a model that may think first (`RelayConfig::room`).
    room: u32,
}
/// The question and task lines, for estimates before the request is built.
const QUESTION_TOKENS: u32 = 80;

/// A message from the app, with its `seq` and the time the relay read it from the socket (the "end of turn" of a
/// suggestion).
#[derive(Debug)]
pub struct Inbound {
    pub message: ClientMessage,
    pub seq: Option<u64>,
    pub received_at: Instant,
}

/// What the session sends to its connection's writer.
#[derive(Debug, Clone)]
pub enum Outbound {
    Message(ServerMessage),
    Close { code: u16, reason: &'static str },
}

/// A verified connection, handed to a session.
#[derive(Debug)]
pub struct Connection {
    pub id: u64,
    pub claims: Claims,
    pub out: mpsc::Sender<Outbound>,
    pub inbound: mpsc::Receiver<Inbound>,
}

#[derive(Debug)]
pub(crate) enum Control {
    // Boxed: a connection is large and the other variant carries nothing.
    Attach(Box<Connection>),
    /// The person's phone, with a companion token for this session (V23-33).
    Companion(Box<Connection>),
    Shutdown,
}

/// What every session needs, shared.
#[derive(Debug, Clone)]
pub struct SessionDeps {
    /// The settings in use (the server's catalog replaces the file's models and modes when it arrives).
    pub config: Arc<Shared<RelayConfig>>,
    pub pack: Arc<Shared<Pack>>,
    pub providers: Arc<Providers>,
    pub telemetry: Arc<dyn TelemetrySink>,
    /// Usage and suggestion texts for the server.
    pub reports: Arc<dyn ReportSink>,
    pub verifier: Arc<TokenVerifier>,
    /// The wait for the first words per model and thinking level, shared by every session.
    pub latency: Arc<crate::latency::LatencyBook>,
}

/// Where a suggestion came from, with the words it answers.
#[derive(Clone)]
enum Origin {
    Speculative { turn_id: String, text: String },
    Final { turn_id: String, text: String },
    HelpNow { turn_id: Option<String>, question: String },
    Rewrite { kind: RewriteKind, turn_id: Option<String>, question: String, previous: String },
}

impl Origin {
    fn trigger(&self) -> Trigger {
        match self {
            Origin::Speculative { .. } => Trigger::Speculative,
            Origin::Final { .. } => Trigger::Final,
            Origin::HelpNow { .. } => Trigger::HelpNow,
            Origin::Rewrite { kind, .. } => match kind {
                RewriteKind::Regenerate => Trigger::Regenerate,
                RewriteKind::Shorter => Trigger::Shorter,
                RewriteKind::Formal => Trigger::Formal,
                RewriteKind::Detailed => Trigger::Detailed,
                RewriteKind::Humanize => Trigger::Humanize,
                RewriteKind::Deeper => Trigger::Deeper,
                RewriteKind::Simpler => Trigger::Simpler,
                RewriteKind::Translate(_) => Trigger::Translate,
            },
        }
    }

    /// The route the admin's speed and cost are counted by: `answer` (help now too), `shorter`, `go_deeper`, or
    /// `rewrite` for the other rewrites.
    fn route(&self) -> &'static str {
        match self {
            Origin::Speculative { .. } | Origin::Final { .. } | Origin::HelpNow { .. } => "answer",
            Origin::Rewrite { kind: RewriteKind::Shorter, .. } => "shorter",
            Origin::Rewrite { kind: RewriteKind::Deeper, .. } => "go_deeper",
            Origin::Rewrite { .. } => "rewrite",
        }
    }

    fn kind(&self) -> SuggestionKind {
        match self {
            Origin::Speculative { .. } | Origin::Final { .. } => SuggestionKind::Answer,
            Origin::HelpNow { .. } => SuggestionKind::HelpNow,
            Origin::Rewrite { kind, .. } => match kind {
                RewriteKind::Regenerate => SuggestionKind::Regenerate,
                RewriteKind::Shorter => SuggestionKind::Shorter,
                RewriteKind::Formal => SuggestionKind::Formal,
                RewriteKind::Detailed => SuggestionKind::Detailed,
                RewriteKind::Humanize => SuggestionKind::Humanize,
                RewriteKind::Deeper => SuggestionKind::Deeper,
                RewriteKind::Simpler => SuggestionKind::Simpler,
                RewriteKind::Translate(_) => SuggestionKind::Translate,
            },
        }
    }

    fn purpose(&self) -> Purpose {
        match self {
            Origin::Speculative { .. } | Origin::Final { .. } => Purpose::Answer,
            Origin::HelpNow { .. } => Purpose::HelpNow,
            Origin::Rewrite { kind, .. } => match kind {
                RewriteKind::Regenerate => Purpose::Regenerate,
                RewriteKind::Shorter => Purpose::Shorter,
                RewriteKind::Formal => Purpose::Formal,
                RewriteKind::Detailed => Purpose::Detailed,
                RewriteKind::Humanize => Purpose::Humanize,
                RewriteKind::Deeper => Purpose::Deeper,
                RewriteKind::Simpler => Purpose::Simpler,
                RewriteKind::Translate(_) => Purpose::Translate,
            },
        }
    }

    fn turn_id(&self) -> Option<&str> {
        match self {
            Origin::Speculative { turn_id, .. } | Origin::Final { turn_id, .. } => Some(turn_id),
            Origin::HelpNow { turn_id, .. } | Origin::Rewrite { turn_id, .. } => turn_id.as_deref(),
        }
    }

    fn question(&self) -> &str {
        match self {
            Origin::Speculative { text, .. } | Origin::Final { text, .. } => text,
            Origin::HelpNow { question, .. } | Origin::Rewrite { question, .. } => question,
        }
    }

    /// Asked for by me, so I hear back even when no suggestion can be made.
    fn explicit(&self) -> bool {
        matches!(self, Origin::HelpNow { .. } | Origin::Rewrite { .. })
    }

    fn task(&self) -> Task<'_> {
        match self {
            Origin::Speculative { turn_id, text } => Task::Answer { turn_id: Some(turn_id.as_str()), text, partial: true },
            Origin::Final { turn_id, text } => Task::Answer { turn_id: Some(turn_id.as_str()), text, partial: false },
            Origin::HelpNow { question, .. } => Task::HelpNow { latest: Some(question.as_str()) },
            Origin::Rewrite { kind, question, previous, .. } => Task::Rewrite { kind: *kind, question, previous },
        }
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
enum Visibility {
    /// Streamed to the card.
    Shown,
    /// Balanced's upgrade, held until it is complete.
    Upgrade,
    /// The answer fitted to a question that showed Me's prepared answer: unseen until its first words, then it replaces
    /// the prepared answer (on the card for `swap_ms` or less, Me not speaking) or comes as `better_ready`.
    Tailored,
}

struct Active {
    id: String,
    visibility: Visibility,
    origin: Origin,
    mode: Mode,
    model: String,
    provider: ProviderKind,
    fallback: Option<String>,
    fallback_used: bool,
    /// Why the model before the fallback gave no answer (`ProviderError::then`).
    before: Option<ProviderError>,
    attempt: u32,
    t0: Instant,
    requested_at: Instant,
    provider_first_token_at: Option<Instant>,
    /// The model's latest word: for an answer held until complete, the model's share runs to here.
    provider_last_token_at: Option<Instant>,
    /// This answer is held until complete (`hold_until_complete`).
    held: bool,
    first_sent_at: Option<Instant>,
    gate: SkipGate,
    /// The natural style: the model's words made one plain paragraph before anything else sees them.
    plain: Option<Plain>,
    text: String,
    usage: Option<Usage>,
    context: Arc<Context>,
    task: JoinHandle<()>,
    /// A shown draft: its upgrade. An upgrade: its draft.
    linked: Option<String>,
    /// Attempts given up for the fallback model: their (estimated) usage and cost, already in the spend, added to this
    /// suggestion's usage report.
    abandoned: Option<(Usage, u64)>,
    /// How it runs on its model (route, options, output, waits).
    lane: Lane,
    /// The provider sent its final counts (the stream ended): until then `usage` holds the input side only.
    usage_complete: bool,
    /// A hidden answer that comes as `better_ready` whatever was said meanwhile (a fallback's answer while I spoke).
    better: bool,
    /// A Go deeper's units in tenths (Standard 10, Best 25; 0 otherwise), counted once its first words are shown.
    deeper_units: u32,
    counted: bool,
    /// The hedge model asked beside it, while the race lasts: charged if the answer ends first.
    hedge: Option<String>,
    /// The hedge was asked and gave no answer (it failed, or neither spoke in time): its model was tried too.
    hedge_spent: bool,
    /// The provider's server-side fallback answered: each attempt's model and counts, each priced by its own model.
    attempts: Option<Vec<(String, Usage)>>,
    /// The provider's server-side fallback handed over mid-answer: each next attempt's model and how much of `text` was
    /// written before it (so a cancel bills each attempt at its own model).
    handoffs: Vec<(String, usize)>,
    /// A fitted answer: when its prepared draft (`linked`) reached the card.
    draft_shown_at: Option<Instant>,
    /// A model refused on the way (handed over to a fallback, or the answer ended): its category, for the counts.
    refusal: Option<String>,
    /// The model stopped at its output limit; from its end on: and its words break off in the middle.
    cut: bool,
    /// The model that is asked now ended without a word, and whether any model asked for this answer did.
    empty: bool,
    had_empty: bool,
    /// The model that is asked now was seen thinking.
    thinks: bool,
}

impl Active {
    /// What each opened attempt cost when the provider sent no final counts (a cancel, a failure), each at its own
    /// model: the first with the input side the provider counted (or the context, uncached) and its words until a
    /// handoff; each attempt the provider's server-side fallback handed over to with the context, uncached, and its
    /// own words (an unnamed model at the dearest known price). Every attempt's output also takes the lane's whole
    /// thinking room: the thinking is never seen, so it is billed as if used. Without one, what it may have thought so far.
    fn estimate(&self, config: &RelayConfig) -> Vec<(String, Usage, u64)> {
        let thinking = self.lane.thinking_tokens.max(self.thought());
        let words = |from: usize, to: usize| estimate_tokens(self.text.get(from..to).unwrap_or_default()).saturating_add(thinking);
        let mut cuts: Vec<usize> = self.handoffs.iter().map(|(_, at)| *at).collect();
        cuts.push(self.text.len());
        let output = words(0, cuts[0]);
        let first = match self.usage {
            Some(usage) => Usage { output_tokens: usage.output_tokens.max(output), ..usage },
            None => Usage { input_tokens: self.context.tokens(), output_tokens: output, ..Usage::default() },
        };
        let mut attempts = vec![(self.model.clone(), first, priced(config, &self.model, &first))];
        for (i, (model, at)) in self.handoffs.iter().enumerate() {
            let usage = Usage { input_tokens: self.context.tokens(), output_tokens: words(*at, cuts[i + 1]), ..Usage::default() };
            attempts.push((model.clone(), usage, priced(config, model, &usage)));
        }
        attempts
    }

    /// What a model on the fast lane that was seen thinking has thought until now, about, and at most its room. Nothing once
    /// the provider's final counts are here: they have it.
    fn thought(&self) -> u32 {
        if !self.thinks || self.usage_complete {
            return 0;
        }
        let tokens = self.requested_at.elapsed().as_millis() as u64 * THOUGHT_TOKENS_PER_SECOND / 1000;
        u32::try_from(tokens).unwrap_or(u32::MAX).min(self.lane.room)
    }

    fn latency(&self, now: Instant) -> Latency {
        let request = self.requested_at.saturating_duration_since(self.t0);
        let provider = self.provider_first_token_at.map(|at| at.saturating_duration_since(self.requested_at));
        let shown = self.first_sent_at.map(|at| at.saturating_duration_since(self.t0));
        // The model's share of the wait for the first word on the card: to its first word, or, for an answer held
        // until complete, to its last.
        let model_share = if self.held { self.provider_last_token_at } else { self.provider_first_token_at }
            .map(|at| at.saturating_duration_since(self.requested_at));
        let overhead = match (shown, model_share, self.visibility) {
            (Some(shown), Some(model), Visibility::Shown) => Some(shown.saturating_sub(model)),
            _ => None,
        };
        Latency {
            end_of_turn_to_request_ms: ms(request),
            request_to_first_token_ms: provider.map(ms),
            end_of_turn_to_first_token_ms: shown.map(ms),
            relay_overhead_ms: overhead.map(ms),
            total_ms: ms(now.saturating_duration_since(self.t0)),
        }
    }
}

/// A finished suggestion, kept for rewrites and for `replaces`.
/// The fixed part of a request (rules to memory): its estimated tokens, for the mode choice, and their upper bound
/// (`text::upper_tokens`), for budget bounds. Measured together, so neither is ever missing.
#[derive(Debug, Clone, Copy)]
struct Fixed {
    tokens: u32,
    upper: u32,
}

#[derive(Clone)]
struct Finished {
    id: String,
    turn_id: Option<String>,
    question: String,
    text: String,
    /// A `better_ready` answer the card may never have shown: never a target of Go deeper.
    hidden: bool,
}

/// A speculative start, until the end of the turn.
struct Speculation {
    turn_id: String,
    text: String,
    started: Instant,
    suggestion_id: String,
}

enum Feed {
    Stream { id: String, attempt: u32, at: Instant, item: Item },
    Warmed { model: String, result: Result<Usage, ProviderError> },
    Task { kind: TaskKind, run: TaskRun },
    Screen { id: String, run: crate::vision::VisionRun },
    ScreenSay { id: String, attempt: usize, text: String },
    ScreenRefused { id: String, model: String },
}

/// A guard's last word to its session, from a destructor: at once when the channel has room, otherwise from a task
/// of its own that waits for room (a closed channel means the session is gone, and nothing is lost).
fn deliver(feed: &mpsc::Sender<Feed>, item: Feed) {
    if let Err(mpsc::error::TrySendError::Full(item)) = feed.try_send(item)
        && let Ok(runtime) = tokio::runtime::Handle::try_current()
    {
        let feed = feed.clone();
        runtime.spawn(async move {
            let _ = feed.send(item).await;
        });
    }
}

/// Ends a suggestion attempt with an error when its task ends without sending its last item (it panicked).
struct AttemptGuard {
    feed: mpsc::Sender<Feed>,
    id: Option<String>,
    attempt: u32,
}

impl Drop for AttemptGuard {
    fn drop(&mut self) {
        if let Some(id) = self.id.take() {
            let item = Item::Error(ProviderError::Unavailable);
            deliver(&self.feed, Feed::Stream { id, attempt: self.attempt, at: Instant::now(), item });
        }
    }
}

/// Sends the warm-up's failure when its task ends without a result (it panicked).
struct WarmGuard {
    feed: mpsc::Sender<Feed>,
    model: Option<String>,
}

impl Drop for WarmGuard {
    fn drop(&mut self) {
        if let Some(model) = self.model.take() {
            deliver(&self.feed, Feed::Warmed { model, result: Err(ProviderError::Unavailable) });
        }
    }
}

/// Sends a background task's failure to its session when the task ends without sending its result (it panicked).
struct TaskGuard {
    feed: mpsc::Sender<Feed>,
    kind: Option<TaskKind>,
}

impl Drop for TaskGuard {
    fn drop(&mut self) {
        if let Some(kind) = self.kind.take() {
            let run = TaskRun { result: Err(ProviderError::Unavailable), abandoned: Vec::new(), empty: Vec::new() };
            deliver(&self.feed, Feed::Task { kind, run });
        }
    }
}

enum Item {
    Event(StreamEvent),
    Error(ProviderError),
    End,
    /// The hedge was asked (no first word after `hedge_after_ms`): until the race ends, a cancel charges it too.
    HedgeStarted { model: String },
    /// The hedge spoke first (or the first model failed meanwhile): the answer goes on with `model`; the first model's
    /// request was cancelled (its input side when it had counted it), charged unless the provider turned it away.
    /// The hedge spoke first: the first model's request is abandoned (charged unless it `failed` unprocessed), and a
    /// refusal of the first model's is kept for the counts.
    Hedged { model: String, abandoned: Option<Usage>, failed: Option<ProviderError>, refusal: Option<String> },
    /// The first model spoke first, or neither did in time: the hedge on `model` was cancelled, charged unless it `failed`
    /// unprocessed. `spent`: the fallback was tried this way, so it isn't asked again. `usage`: what it had counted.
    HedgeLost { model: String, spent: bool, failed: Option<ProviderError>, usage: Option<Usage> },
}

/// How a shown suggestion ends.
enum Finish {
    Done,
    Skip,
    Cancelled,
    Superseded,
    Error(ProviderError),
}

/// Why the mode is being looked at again.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
enum Why {
    Settings,
    Spend,
    Refresh,
    Request,
}

struct Attached {
    out: mpsc::Sender<Outbound>,
    inbound: mpsc::Receiver<Inbound>,
}

pub(crate) struct Engine {
    deps: SessionDeps,
    registry: Arc<Registry>,
    generation: u64,
    session_id: String,
    user: String,
    claims: Claims,
    nonce: String,
    seq: u64,
    conn: Option<Attached>,
    ever_attached: bool,
    broken: Option<&'static str>,
    token_deadline: Option<Instant>,
    grace_deadline: Option<Instant>,
    call: CallContext,
    transcript: Transcript,
    /// The fixed part's size (rules to memory), measured once per context change (`fixed()`).
    fixed: Option<Fixed>,
    requested: Mode,
    effective: EffectiveMode,
    /// The thinking level the card shows (told back; live answers never think).
    thinking: Thinking,
    /// Whether the app takes key words marked `⟦like this⟧`; otherwise the marks are taken out of what it is sent.
    key_words: KeyWords,
    /// The other side's last question that got an answer: its words, when, its turn and its suggestion. The same
    /// words again within `repeat_window_ms` keep that answer on the card.
    last_answered: Option<(String, Instant, String, String)>,
    /// When the last rewrite was asked for (`REWRITE_GAP`).
    last_rewrite_at: Option<Instant>,
    paused: bool,
    spent: u64,
    spec: Option<Speculation>,
    active: HashMap<String, Active>,
    history: VecDeque<Finished>,
    last_me_speech: Option<Instant>,
    model_used_at: HashMap<String, Instant>,
    last_warm: Option<Instant>,
    /// What the session has spent and how long it was connected, and both when the current token arrived: the
    /// token's `cents_left` and `seconds_left` count down from there.
    ledger: Ledger,
    connected_since: Option<Instant>,
    assist_used_up: bool,
    /// The last mode change was the budget's: a refresh that raises the mode restores budget.
    budget_limited: bool,
    /// The app has had `budget_light` for the deep jobs running on Light (the month's 90 % line, or the budget's step
    /// down to the fast model): the line comes once, until the money is there again.
    light_noticed: bool,
    /// The `seq` of the app's message being handled (quoted in errors about it).
    replying_to: Option<u64>,
    /// Background calls in flight and their worst-case cost: held back from the budget until their result arrives.
    reserved: HashMap<String, u64>,
    /// The last question at the end of a turn the budget gate turned away (its origin, when it came, what it
    /// replaces): started once reservations are released, unless it is older than `hold_max_ms`, the other side has
    /// said more since, Me has spoken since, or the app went away.
    pending: Option<(Origin, Instant, Option<String>)>,
    /// Reservations were released since the run loop last looked: time to try the pending suggestion again.
    retry_due: bool,
    feed_tx: mpsc::Sender<Feed>,
    feed_rx: mpsc::Receiver<Feed>,
    suggestions: u64,
    /// Practice: the questions asked, and one being written.
    practice_asked: Vec<String>,
    practice_busy: bool,
    /// Failed attempts at the current question; at the cap, practice stops (practice_done).
    practice_failures: u32,
    practice_stopped: bool,
    /// Final lines since the last facts call and the last summary, and whether one is running.
    facts_lines: LineBuffer,
    facts_busy: bool,
    summary_lines: LineBuffer,
    summary_busy: bool,
    /// The running summary is written again from this moment.
    summary_due: Instant,
    /// Screen help (session/screen.rs).
    screen: screen::ScreenState,
    /// I am speaking (`me_speaking`) until this moment: the card's text is never swapped meanwhile. The app refreshes
    /// it while I speak; without a refresh it lapses, so a lost `on: false` never sticks.
    me_speaking_until: Option<Instant>,
    /// The model Go deeper uses, as I chose it (`settings.deeper`), and the tier the next one runs on.
    deeper_choice: DeeperTier,
    deeper_tier: DeeperTier,
    /// The app shows the upgrade line (`settings.app_features` has `upgrade_hint`): a Go deeper the plan doesn't give
    /// gets only `upgrade_hint` and nothing starts. An older app gets the Light answer it always had, with the code.
    shows_upgrade_hint: bool,
    /// The last Go deeper (`deeper_gap_ms` apart).
    last_deeper_at: Option<Instant>,
    /// The month's live minutes ran out during the call: Light answers go on until this moment (`grace_minutes`).
    grace_until: Option<Instant>,
    /// Every model has failed since this moment (the first failed answer's start): time not charged once it ends.
    outage_since: Option<Instant>,
    /// Answers in a row that failed on every model (`outage_after_failures` start an outage), and the first one's start.
    outage_failures: u32,
    outage_first_at: Option<Instant>,
    /// The last request to the answer model, and Go deeper's model and its last use: their cached prefixes are kept
    /// warm while the session is quiet.
    last_answer_at: Instant,
    deeper_used: Option<(String, toml::Table, Instant)>,
    /// The client opening may still be shown (the session's first connection; whether it was shown, and whether the
    /// other side spoke, are in the ledger).
    opening_due: bool,
    /// Practice: the level, the app's language, the next prepared question (in practice_order()), prepared questions
    /// since the last follow-up, whether Tough's question outside the role was asked, the current question, my final
    /// turns since it was asked (words and audio times), my earlier attempt at it, and feedback or English being
    /// written.
    practice_level: PracticeLevel,
    ui_language: UiLanguage,
    practice_prepared_next: usize,
    practice_since_follow: u32,
    practice_out_of_scope: bool,
    practice_current: Option<PracticeCurrent>,
    practice_answer: Vec<(String, Option<u64>, Option<u64>)>,
    practice_earlier: Option<String>,
    practice_side_busy: bool,
    /// The phone's view of the session (session/companion.rs).
    companion: companion::Companion,
}

/// The practice question being answered.
#[derive(Debug, Clone)]
struct PracticeCurrent {
    question_id: String,
    text: String,
    index: u32,
    total: u32,
    attempt: u32,
    prepared: bool,
    follow_up: bool,
}

async fn next_inbound(conn: &mut Option<Attached>) -> Option<Inbound> {
    match conn {
        Some(attached) => attached.inbound.recv().await,
        None => std::future::pending().await,
    }
}

async fn sleep_until(deadline: Option<Instant>) {
    match deadline {
        Some(deadline) => tokio::time::sleep_until(deadline).await,
        None => std::future::pending().await,
    }
}

impl Engine {
    pub(crate) fn new(registry: Arc<Registry>, generation: u64, claims: Claims, ledger: Ledger) -> Self {
        let deps = registry.deps().clone();
        let summary_every = Duration::from_secs(deps.config.get().background.summary_every_secs);
        let (feed_tx, feed_rx) = mpsc::channel(1024);
        let transcript = Transcript::new(&deps.config.get().context);
        let nonce = format!("{:x}", (unix_now().unsigned_abs() << 16) ^ generation);
        Engine {
            session_id: claims.sid.clone(),
            user: claims.sub.clone(),
            deps,
            registry,
            generation,
            claims,
            nonce,
            seq: 0,
            conn: None,
            ever_attached: false,
            broken: None,
            token_deadline: None,
            grace_deadline: None,
            call: CallContext { tag: material_tag(), ..CallContext::default() },
            transcript,
            fixed: None,
            requested: Mode::Balanced,
            effective: EffectiveMode::CaptionsOnly,
            thinking: Thinking::default(),
            key_words: KeyWords::default(),
            last_answered: None,
            last_rewrite_at: None,
            paused: false,
            spent: ledger.spent,
            spec: None,
            active: HashMap::new(),
            history: VecDeque::new(),
            last_me_speech: None,
            model_used_at: HashMap::new(),
            last_warm: None,
            ledger,
            connected_since: None,
            assist_used_up: false,
            budget_limited: false,
            light_noticed: false,
            replying_to: None,
            reserved: HashMap::new(),
            pending: None,
            retry_due: false,
            feed_tx,
            feed_rx,
            suggestions: 0,
            practice_asked: Vec::new(),
            practice_busy: false,
            practice_failures: 0,
            practice_stopped: false,
            facts_lines: LineBuffer::default(),
            facts_busy: false,
            summary_lines: LineBuffer::default(),
            summary_busy: false,
            summary_due: Instant::now() + summary_every,
            screen: screen::ScreenState::default(),
            me_speaking_until: None,
            deeper_choice: DeeperTier::default(),
            deeper_tier: DeeperTier::default(),
            shows_upgrade_hint: false,
            last_deeper_at: None,
            last_answer_at: Instant::now(),
            grace_until: None,
            outage_since: None,
            outage_failures: 0,
            outage_first_at: None,
            deeper_used: None,
            opening_due: false,
            practice_level: PracticeLevel::default(),
            ui_language: UiLanguage::default(),
            practice_prepared_next: 0,
            practice_since_follow: 0,
            practice_out_of_scope: false,
            practice_current: None,
            practice_answer: Vec::new(),
            practice_earlier: None,
            practice_side_busy: false,
            companion: companion::Companion::default(),
        }
    }

    pub(crate) async fn run(mut self, mut control: mpsc::UnboundedReceiver<Control>) {
        loop {
            let token_deadline = self.token_deadline;
            let grace_deadline = self.grace_deadline;
            let assist_deadline = self.assist_deadline();
            let refresh_deadline = self.refresh_deadline();
            let companion_deadline = self.companion.deadline();
            tokio::select! {
                biased;
                message = control.recv() => match message {
                    Some(Control::Attach(connection)) => self.attach(*connection),
                    Some(Control::Companion(connection)) => self.attach_companion(*connection),
                    Some(Control::Shutdown) | None => {
                        self.shutdown();
                        break;
                    }
                },
                inbound = next_inbound(&mut self.conn) => match inbound {
                    Some(inbound) => self.on_message(inbound),
                    None => self.detach("closed"),
                },
                inbound = companion::next_inbound(&mut self.companion) => match inbound {
                    Some(inbound) => self.on_companion_message(inbound),
                    None => self.companion_left("closed"),
                },
                () = sleep_until(companion_deadline) => self.on_companion_token_expired(),
                Some(feed) = self.feed_rx.recv() => self.on_feed(feed),
                () = sleep_until(token_deadline) => self.on_token_expired(),
                () = sleep_until(assist_deadline) => self.on_assist_time_up(),
                () = sleep_until(refresh_deadline) => self.on_refresh(),
                () = sleep_until(grace_deadline) => {
                    match self.registry.finish(&self.session_id, self.generation, &mut control) {
                        Some(Control::Attach(connection)) => self.attach(*connection),
                        // A phone that came while the session was ending: it follows the session while it is
                        // offered (the grace runs out again at once unless the desktop is back).
                        Some(Control::Companion(connection)) => self.attach_companion(*connection),
                        Some(Control::Shutdown) => {
                            self.shutdown();
                            break;
                        }
                        None => {
                            self.end();
                            return;
                        }
                    }
                }
            }
            if let Some(reason) = self.broken.take() {
                self.detach(reason);
            }
            if std::mem::take(&mut self.retry_due) {
                self.retry_pending();
            }
        }
        self.registry.remove(&self.session_id, self.generation);
        self.end();
    }

    // -----------------------------------------------------------------------------------------------------------
    // Connections
    // -----------------------------------------------------------------------------------------------------------

    fn config(&self) -> Arc<RelayConfig> {
        self.deps.config.get()
    }

    fn attach(&mut self, connection: Connection) {
        if !self.ledger.accepts(connection.claims.iat) {
            // Checked before the upgrade too; this covers a token that raced a refresh. The current connection stays.
            let error = AuthError::Superseded;
            let refused = ServerMessage::Error(ErrorMessage::new(error.code(), error.to_string()).fatal());
            let _ = connection.out.try_send(Outbound::Message(refused));
            let _ = connection.out.try_send(Outbound::Close { code: close::TOKEN_EXPIRED, reason: "an older token" });
            self.deps.telemetry.event(&SessionEvent::AuthRejected { reason: error.reason() });
            return;
        }
        let resumed = self.ever_attached;
        if let Some(old) = self.conn.take() {
            let _ = old.out.try_send(Outbound::Close { code: close::REPLACED, reason: "replaced by a newer connection" });
        }
        self.cancel_all();
        self.stop_clock();
        // A new connection starts with nobody speaking.
        self.me_speaking_until = None;
        self.take_token(connection.claims);
        self.grace_deadline = None;
        self.conn = Some(Attached { out: connection.out, inbound: connection.inbound });
        self.connected_since = Some(Instant::now());
        self.ever_attached = true;
        self.effective = self.compute_mode().0;
        let config = self.config();
        let ready = Ready {
            protocol: PROTOCOL_VERSION,
            session_id: self.session_id.clone(),
            mode: self.effective,
            requested_mode: self.requested,
            allowed_modes: allowed_modes(&config, &self.claims),
            expires_at: iso8601(self.claims.exp),
            resumed,
            practice: self.claims.practice,
            limits: ReadyLimits {
                max_message_bytes: config.limits.max_message_bytes,
                max_turn_chars: config.limits.max_turn_chars,
                messages_per_second: config.limits.messages_per_second,
            },
            thinking: self.thinking_info(),
            features: FEATURES.to_vec(),
            rewrites: self.rewrites(),
            key_words: true,
        };
        self.emit(ServerMessage::Ready(Box::new(ready)));
        // Shown on my phone: where that stands, for a desktop that reconnected.
        if self.companion_offered() {
            self.companion_status();
        }
        // Past the month's 90 % line from the start: the line once (not again on a reconnect).
        self.notice_light();
        self.deps.telemetry.event(&SessionEvent::Attached { session: self.session_id.clone(), resumed });
        // The opening belongs to the session's first connection only: a reconnect never shows it again.
        self.opening_due = !resumed;
        self.maybe_opening();
    }

    /// The card's rewrites (`ready.rewrites`, the phone's `companion_ready` too): `deeper` only where it can run, a plan
    /// with Standard or Best (the signed token's), outside Practice.
    fn rewrites(&self) -> Vec<&'static str> {
        crate::protocol::REWRITES.iter().copied().filter(|r| *r != "deeper" || (self.plan_has_deeper() && !self.claims.practice)).collect()
    }

    /// Counts from a token's first arrival: a new token from now, a token seen before (a reconnect, or one used
    /// earlier) from where it first arrived. The caller has checked that it is not older than the newest one.
    fn take_token(&mut self, claims: Claims) {
        if claims.token_key() != self.ledger.token_key {
            let (spent, charged) = (self.spent, self.charged_time());
            self.ledger.switch_to(claims.token_key(), spent, charged);
        }
        self.claims = claims;
        self.token_deadline = Some(deadline_for(self.claims.exp));
        // A token without the project folder drops the project memory a token before it allowed.
        if !self.call.memory.is_empty() && !self.has_feature("project_folder") {
            self.call.memory.clear();
            self.fixed = None;
        }
        if self.time_left().is_zero() {
            // A call in its grace keeps it; otherwise (no grace, or it is over) no live minutes, no suggestions.
            self.assist_used_up = !self.in_grace();
        } else {
            self.assist_used_up = false;
            self.grace_until = None;
        }
        self.save_ledger();
    }

    fn connected_time(&self) -> Duration {
        self.ledger.connected + self.connected_since.map_or(Duration::ZERO, |since| since.elapsed())
    }

    fn stop_clock(&mut self) {
        if let Some(since) = self.connected_since.take() {
            self.ledger.connected += since.elapsed();
        }
    }

    /// Connected time less the time lost to our own failures: what counts as assist time.
    fn charged_time(&self) -> Duration {
        self.connected_time().saturating_sub(self.ledger.uncharged)
    }

    /// Assist time left on the current token.
    fn time_left(&self) -> Duration {
        let used = self.charged_time().saturating_sub(self.ledger.time_base);
        Duration::from_secs(self.claims.budget.seconds_left).saturating_sub(used)
    }

    fn save_ledger(&mut self) {
        self.ledger.spent = self.spent;
        let mut ledger = self.ledger.clone();
        ledger.connected = self.connected_time();
        self.registry.save_ledger(&self.session_id, ledger);
    }

    fn detach(&mut self, reason: &'static str) {
        if self.conn.take().is_none() {
            return;
        }
        // No one is there to see a held question answered. Assist time stops with the connection, and so does an outage.
        self.close_outage("provider_outage");
        self.pending = None;
        self.cancel_all();
        self.spec = None;
        self.token_deadline = None;
        self.stop_clock();
        self.save_ledger();
        self.grace_deadline = Some(Instant::now() + self.config().session.resume_grace());
        self.deps.telemetry.event(&SessionEvent::Detached { session: self.session_id.clone(), reason });
    }

    fn shutdown(&mut self) {
        self.close_outage("relay_restart");
        if let Some(conn) = self.conn.take() {
            let _ = conn.out.try_send(Outbound::Close { code: close::SERVICE_RESTART, reason: "relay restarting" });
        }
        self.shutdown_companion();
        self.cancel_all();
    }

    fn end(&mut self) {
        // The call is over: the phone's view closes with it.
        self.end_companion("session_ended");
        self.cancel_all();
        self.close_outage("provider_outage");
        self.deps.telemetry.event(&SessionEvent::Ended {
            session: self.session_id.clone(),
            suggestions: self.suggestions,
            spent_micros: self.spent,
        });
    }

    fn emit(&mut self, message: ServerMessage) {
        // The phone (when one follows the session) gets the card's events in the same moment.
        self.forward_to_companion(&message);
        let Some(conn) = &self.conn else {
            return;
        };
        match conn.out.try_send(Outbound::Message(message)) {
            Ok(()) => {}
            Err(mpsc::error::TrySendError::Full(_)) => self.broken = Some("too_slow"),
            Err(mpsc::error::TrySendError::Closed(_)) => self.broken = Some("closed"),
        }
    }

    /// An error, quoting the `seq` of the message being handled.
    fn error(&mut self, error: ErrorMessage) {
        let seq = self.replying_to;
        // About a press on the phone: the phone hears it, not the desktop.
        if self.companion.replying() {
            self.tell_phone(ServerMessage::Error(error.in_reply_to(seq)));
            return;
        }
        self.emit(ServerMessage::Error(error.in_reply_to(seq)));
    }

    fn on_token_expired(&mut self) {
        self.error(ErrorMessage::new("token_expired", "The session token has expired. Connect again with a new token.").retry().fatal());
        if let Some(conn) = &self.conn {
            let _ = conn.out.try_send(Outbound::Close { code: close::TOKEN_EXPIRED, reason: "token expired" });
        }
        self.detach("token_expired");
    }

    fn on_token_refresh(&mut self, token: &str) {
        match self.deps.verifier.verify_for_session(token, &self.session_id, unix_now()) {
            // The phone's token never runs the session.
            Ok(claims) if claims.is_companion() => self.error(ErrorMessage::new("token_refresh_rejected", "This token is the phone's.")),
            Ok(claims) if claims.sub == self.user && !self.ledger.accepts(claims.iat) => {
                self.deps.telemetry.event(&SessionEvent::AuthRejected { reason: AuthError::Superseded.reason() });
                self.error(ErrorMessage::new("token_refresh_rejected", AuthError::Superseded.to_string()));
            }
            Ok(claims) if claims.sub == self.user => {
                self.take_token(claims);
                self.emit(ServerMessage::TokenRefreshed(TokenRefreshed { expires_at: iso8601(self.claims.exp) }));
                self.deps.telemetry.event(&SessionEvent::TokenRefreshed { session: self.session_id.clone() });
                self.evaluate_mode(Why::Refresh);
            }
            Ok(_) => self.error(ErrorMessage::new("token_refresh_rejected", "The new token is for another person.")),
            Err(error) => {
                self.deps.telemetry.event(&SessionEvent::AuthRejected { reason: error.reason() });
                self.error(ErrorMessage::new("token_refresh_rejected", error.to_string()));
            }
        }
    }

    // -----------------------------------------------------------------------------------------------------------
    // Messages from the app
    // -----------------------------------------------------------------------------------------------------------

    fn on_message(&mut self, inbound: Inbound) {
        let at = inbound.received_at;
        self.replying_to = inbound.seq;
        match inbound.message {
            ClientMessage::Auth(_) => {
                self.error(ErrorMessage::new("bad_message", "The connection is signed in already; use token_refresh for a new token."));
            }
            ClientMessage::ContextUpdate(update) => self.on_context(*update),
            ClientMessage::TurnPartial(turn) => self.on_partial(turn, at),
            ClientMessage::TurnFinal(turn) => self.on_final(turn, at),
            ClientMessage::HelpNow(help) => self.on_help_now(help.turn_id, at),
            ClientMessage::Regenerate(rewrite) => self.on_rewrite(RewriteKind::Regenerate, rewrite.suggestion_id, at),
            ClientMessage::Shorter(rewrite) => self.on_rewrite(RewriteKind::Shorter, rewrite.suggestion_id, at),
            ClientMessage::Formal(rewrite) => self.on_rewrite(RewriteKind::Formal, rewrite.suggestion_id, at),
            ClientMessage::Detailed(rewrite) => self.on_rewrite(RewriteKind::Detailed, rewrite.suggestion_id, at),
            ClientMessage::Humanize(rewrite) => self.on_rewrite(RewriteKind::Humanize, rewrite.suggestion_id, at),
            ClientMessage::Deeper(rewrite) => self.on_go_deeper(None, rewrite.suggestion_id, at),
            ClientMessage::Simpler(rewrite) => self.on_rewrite(RewriteKind::Simpler, rewrite.suggestion_id, at),
            ClientMessage::Translate(translate) => {
                self.on_rewrite(RewriteKind::Translate(translate.language), translate.suggestion_id, at);
            }
            ClientMessage::Cancel(cancel) => self.on_cancel(cancel.suggestion_id),
            ClientMessage::TokenRefresh(refresh) => self.on_token_refresh(&refresh.token),
            ClientMessage::PracticeNext(_) => self.on_practice_next(),
            ClientMessage::ScreenHelp(request) => self.on_screen_help(request, at),
            ClientMessage::GoDeeper(deeper) => self.on_go_deeper(deeper.turn_id, None, at),
            ClientMessage::MeSpeaking(speaking) => self.me_speaking_until = speaking.on.then(|| at + ME_SPEAKING_TTL),
            ClientMessage::PracticeAnswered(answered) => self.on_practice_answered(answered.question_id, false),
            ClientMessage::PracticeInEnglish(answered) => self.on_practice_answered(answered.question_id, true),
            ClientMessage::PracticeRetry(_) => self.on_practice_retry(),
            ClientMessage::CompanionOffer(offer) => self.on_companion_offer(offer),
        }
        self.replying_to = None;
    }

    fn on_context(&mut self, mut update: ContextUpdate) {
        let mut fixed_changed = false;
        let prep = update.take_prep();
        if let Some(prep) = prep
            && prep != self.call.prep
        {
            self.call.prep = prep;
            fixed_changed = true;
        }
        if let Some(brief) = update.brief
            && brief != self.call.brief
        {
            self.call.brief = brief;
            fixed_changed = true;
        }
        if let Some(documents) = update.documents {
            let tokens: u32 = documents.iter().map(|d| estimate_tokens(&d.text)).sum();
            let most = self.config().context.max_document_tokens;
            if tokens > most {
                self.error(ErrorMessage::new(
                    "documents_too_large",
                    format!("The documents are too long for live suggestions (about {tokens} tokens; at most {most}). Send the parts that matter most."),
                ));
            } else if documents != self.call.documents {
                self.call.documents = documents;
                fixed_changed = true;
            }
        }
        if let Some(memory) = update.memory
            && memory.0 != self.call.memory
        {
            // The project memory is the project folder's: a plan without it gets none (the rest of the update applies).
            if memory.0.trim().is_empty() || self.has_feature("project_folder") {
                self.call.memory = memory.0;
                fixed_changed = true;
            } else {
                self.feature_locked("project_folder");
            }
        }
        if let Some(facts) = update.facts {
            self.call.facts = facts;
        }
        if let Some(summary) = update.summary {
            self.call.summary = summary.0;
        }
        if let Some(settings) = update.settings {
            // The hint level and the language help sit near the end of the request ("Now"), so they change nothing
            // that is cached.
            if let Some(hint) = settings.hint_level {
                self.call.hint_level = Some(hint);
            }
            if let Some(language) = settings.language_help {
                self.call.language_help = language;
            }
            if let Some(language) = settings.answer_language {
                self.call.answer_language = language;
            }
            if let Some(key_words) = settings.key_words {
                self.key_words = key_words;
            }
            if let Some(level) = settings.practice_level {
                self.practice_level = level;
            }
            if let Some(language) = settings.ui_language {
                self.ui_language = language;
            }
            if let Some(assist) = settings.assist {
                self.set_paused(assist == crate::domain::AssistState::Paused);
            }
            if let Some(tier) = settings.deeper {
                self.deeper_choice = tier;
            }
            if let Some(features) = settings.app_features {
                self.shows_upgrade_hint = features.upgrade_hint;
            }
            if let Some(level) = settings.thinking {
                // Older apps still send it: kept and told back, and it changes nothing in a request (live answers
                // never think).
                self.thinking = level;
            }
            let mode_before = self.effective;
            if let Some(mode) = settings.mode {
                self.requested = mode;
                self.evaluate_mode(Why::Settings);
            }
            // A new mode told it already, with its model's waits.
            if settings.thinking.is_some() && self.effective == mode_before {
                self.emit(ServerMessage::Thinking(self.thinking_info()));
            }
        }
        if fixed_changed {
            self.fixed = None;
            self.warm();
        }
        self.maybe_opening();
    }

    fn set_paused(&mut self, paused: bool) {
        if paused == self.paused {
            return;
        }
        self.paused = paused;
        if paused {
            self.spec = None;
            for id in self.shown_ids() {
                self.finish_shown(&id, Finish::Cancelled);
            }
            for id in self.tailored_ids() {
                self.discard_upgrade(&id);
            }
        }
    }

    fn suggestions_on(&self) -> bool {
        self.conn.is_some() && !self.paused && self.effective != EffectiveMode::CaptionsOnly
    }

    fn on_partial(&mut self, turn: TurnMessage, at: Instant) {
        if turn.text.trim().is_empty() {
            return;
        }
        if turn.channel == Channel::Me {
            // Never a trigger. It only tells an upgrade that I have started answering.
            self.last_me_speech = Some(at);
            return;
        }
        // The other side says more: a held question's moment has passed.
        self.pending = None;
        let config = self.config();
        let window = Duration::from_millis(config.speculative.restart_window_ms);
        if let Some(spec) = &self.spec {
            if spec.turn_id != turn.turn_id {
                // A new turn: the earlier speculation stays as it is.
                self.spec = None;
            } else if normalize(&spec.text) == normalize(&turn.text) {
                // Only the silence grew.
                return;
            } else if at.saturating_duration_since(spec.started) <= window {
                // They kept talking: cancel, and start again at the next pause.
                let id = spec.suggestion_id.clone();
                self.spec = None;
                if self.active.contains_key(&id) {
                    self.finish_shown(&id, Finish::Cancelled);
                }
            } else {
                // Past the window the suggestion stands; the end of the turn decides.
                return;
            }
        }
        if !self.suggestions_on() {
            return;
        }
        let silence = turn.silence_ms.unwrap_or(0);
        if silence >= config.speculative.min_silence_ms
            && looks_like_question(&turn.text)
            && !is_backchannel(&turn.text)
            && small_talk(&turn.text).is_none()
            && !self.repeats(&turn.turn_id, &turn.text, at)
            // One of Me's prepared questions waits for the end of the turn: its prepared answer comes at once then.
            && self.prepared_for(&turn.text).is_none()
        {
            self.start(Origin::Speculative { turn_id: turn.turn_id, text: turn.text }, at, None);
        }
    }

    fn on_final(&mut self, turn: TurnMessage, at: Instant) {
        let text = turn.text.trim().to_owned();
        if text.is_empty() {
            return;
        }
        let final_turn = TranscriptTurn { turn_id: turn.turn_id.clone(), channel: turn.channel, text: text.clone(), start_ms: turn.start_ms };
        // "Okay", "theek hai": nothing for the facts or the summary, so they don't bring the next call closer.
        if !is_backchannel(&text) {
            self.background_line(final_turn.line());
        }
        self.transcript.push(final_turn);
        if turn.channel == Channel::Me {
            self.last_me_speech = Some(at);
            if self.claims.practice && self.practice_current.is_some() && self.practice_answer.len() < 200 {
                self.practice_answer.push((text, turn.start_ms, turn.end_ms));
            }
            return;
        }
        // A newer line from the other side, a question or not: a held question's moment has passed.
        self.pending = None;
        if !self.ledger.other_spoke {
            self.ledger.other_spoke = true;
            self.save_ledger();
        }
        let spec = self.spec.take().filter(|spec| spec.turn_id == turn.turn_id);
        let mut replaces = None;
        if let Some(spec) = spec {
            if same_question(&spec.text, &text) {
                // The speculative suggestion already answers these words.
                return;
            }
            if self.active.contains_key(&spec.suggestion_id) {
                self.finish_shown(&spec.suggestion_id, Finish::Superseded);
            } else if self.history.iter().any(|h| h.id == spec.suggestion_id) {
                replaces = Some(spec.suggestion_id);
            }
        } else if is_backchannel(&text) {
            return;
        }
        if !self.suggestions_on() || self.repeats(&turn.turn_id, &text, at) {
            return;
        }
        match small_talk(&text) {
            // A tech check: answered at once, with no model.
            Some(kind @ (SmallTalk::HearMe | SmallTalk::SeeScreen)) => self.instant(turn.turn_id, text, kind, at),
            // "Hello", "one second": nothing to answer.
            Some(SmallTalk::Other) => {}
            None => self.answer_final(turn.turn_id, text, at, replaces),
        }
    }

    /// Whether the other side's words repeat the last question that got an answer (another turn, within
    /// `repeat_window_ms`, at most a word in ten changed) while that answer is still on the card or being written.
    fn repeats(&self, turn_id: &str, text: &str, at: Instant) -> bool {
        let window = Duration::from_millis(self.config().speculative.repeat_window_ms);
        self.last_answered.as_ref().is_some_and(|(said, when, turn, id)| {
            turn != turn_id
                && at.saturating_duration_since(*when) <= window
                && same_question(said, text)
                && (self.active.contains_key(id) || self.history.iter().any(|h| &h.id == id))
        })
    }

    /// The relay's own reply to a tech check ("Can you hear me?"), in the answer language: one suggestion with no model
    /// call, no cost and no report, kept for the rewrites like any other.
    fn instant(&mut self, turn_id: String, question: String, kind: SmallTalk, at: Instant) {
        let Some(mode) = self.effective.mode() else { return };
        let text = instant_reply(kind, self.call.answer_language).to_owned();
        for id in self.shown_ids() {
            self.finish_shown(&id, Finish::Superseded);
        }
        let id = self.next_id();
        self.emit(ServerMessage::SuggestionStart(SuggestionStart {
            suggestion_id: id.clone(),
            turn_id: Some(turn_id.clone()),
            kind: SuggestionKind::Answer,
            mode,
            model: INSTANT.to_owned(),
            speculative: false,
            draft: false,
            replaces: None,
        }));
        self.emit(ServerMessage::Token(TokenChunk { suggestion_id: id.clone(), text: text.clone() }));
        let shown = ms(at.elapsed());
        self.emit(ServerMessage::SuggestionEnd(SuggestionEnd {
            suggestion_id: id.clone(),
            status: EndStatus::Done,
            model: INSTANT.to_owned(),
            latency: Latency {
                end_of_turn_to_request_ms: 0.0,
                request_to_first_token_ms: None,
                end_of_turn_to_first_token_ms: Some(shown),
                relay_overhead_ms: Some(shown),
                total_ms: shown,
            },
            usage: UsageReport::default(),
            answer: Some(Box::new(crate::protocol::AnswerParts::of(&text, false))),
        }));
        self.last_answered = Some((question.clone(), at, turn_id.clone(), id.clone()));
        self.history.push_back(Finished { id, turn_id: Some(turn_id), question, text, hidden: false });
        while self.history.len() > HISTORY {
            self.history.pop_front();
        }
    }

    /// Whether the other side has said anything in this session (on this connection or an earlier one).
    fn other_spoke(&self) -> bool {
        self.ledger.other_spoke || self.transcript.last_from(Channel::Other).is_some()
    }

    /// Me's prepared answer for Them's words, when they match one of the prepared questions (`prepared.match_score`).
    fn prepared_for(&self, text: &str) -> Option<String> {
        let questions = &self.call.prep.questions;
        if questions.is_empty() {
            return None;
        }
        let (index, _) = best_prepared(text, questions.iter().map(|q| q.q.as_str()), self.config().prepared.match_score)?;
        questions.get(index).map(|q| q.answer.trim().to_owned()).filter(|answer| !answer.is_empty())
    }

    /// The end of Them's question: when it matches a prepared question, Me's prepared answer at once (a draft, no model
    /// call), then the answer fitted to Them's words (`Visibility::Tailored`); otherwise a suggestion as usual.
    fn answer_final(&mut self, turn_id: String, text: String, at: Instant, replaces: Option<String>) {
        let Some(answer) = self.prepared_for(&text) else {
            self.start(Origin::Final { turn_id, text }, at, replaces);
            return;
        };
        let speaking = self.speaking();
        if !speaking {
            for id in self.shown_ids() {
                self.finish_shown(&id, Finish::Superseded);
            }
        }
        for id in self.tailored_ids() {
            self.discard_upgrade(&id);
        }
        let Some(draft) = self.show_prepared(SuggestionKind::Prepared, Some(turn_id.clone()), text.clone(), answer, true, at, replaces) else {
            return;
        };
        self.start_with(Origin::Final { turn_id, text }, at, None, Some((draft, Instant::now())));
    }

    /// A suggestion the relay shows with no model call, no cost and no usage (Me's prepared answer, introduction or
    /// opening): start, its words, end at once; kept for the rewrites like any other. While Me speaks a prepared answer
    /// is announced beside the card (`new_question`) and replaces nothing. Its id, or none with suggestions off.
    #[allow(clippy::too_many_arguments)]
    fn show_prepared(
        &mut self,
        kind: SuggestionKind,
        turn_id: Option<String>,
        question: String,
        text: String,
        draft: bool,
        at: Instant,
        replaces: Option<String>,
    ) -> Option<String> {
        let mode = self.effective.mode()?;
        let id = self.next_id();
        let replaces = if self.speaking() {
            if turn_id.is_some() {
                self.emit(ServerMessage::NewQuestion(NewQuestion { suggestion_id: id.clone(), turn_id: turn_id.clone() }));
            }
            None
        } else {
            replaces
        };
        self.emit(ServerMessage::SuggestionStart(SuggestionStart {
            suggestion_id: id.clone(),
            turn_id: turn_id.clone(),
            kind,
            mode,
            model: PREPARED.to_owned(),
            speculative: false,
            draft,
            replaces,
        }));
        self.emit(ServerMessage::Token(TokenChunk { suggestion_id: id.clone(), text: self.for_app(text.clone()) }));
        let shown = ms(at.elapsed());
        self.emit(ServerMessage::SuggestionEnd(SuggestionEnd {
            suggestion_id: id.clone(),
            status: EndStatus::Done,
            model: PREPARED.to_owned(),
            latency: Latency {
                end_of_turn_to_request_ms: 0.0,
                request_to_first_token_ms: None,
                end_of_turn_to_first_token_ms: Some(shown),
                relay_overhead_ms: Some(shown),
                total_ms: shown,
            },
            usage: UsageReport::default(),
            answer: Some(Box::new(crate::protocol::AnswerParts::of(&text, false))),
        }));
        // The call's report on the server keeps what the card showed.
        self.deps.reports.report(Report::Suggestion(SuggestionText {
            suggestion_id: id.clone(),
            session_id: self.session_id.clone(),
            turn_id: turn_id.clone(),
            kind,
            mode,
            model: PREPARED.to_owned(),
            replaces: None,
            text: crate::marks::unmarked(&text),
            at: iso8601(unix_now()),
        }));
        if let Some(turn) = &turn_id {
            self.last_answered = Some((question.clone(), at, turn.clone(), id.clone()));
        }
        self.history.push_back(Finished { id: id.clone(), turn_id, question, text, hidden: false });
        while self.history.len() > HISTORY {
            self.history.pop_front();
        }
        Some(id)
    }

    /// The client opening (pack 2.1): at the session's first connection, for a meeting that isn't an interview, once
    /// the preparation with an opening is known and before Them said anything. No model call.
    fn maybe_opening(&mut self) {
        if !self.opening_due || self.ledger.opening_sent || self.claims.practice || self.call.brief.meeting_type == MeetingType::Interview {
            return;
        }
        let opening = self.call.prep.opening.trim().to_owned();
        if opening.is_empty() || self.other_spoke() || !self.suggestions_on() {
            return;
        }
        self.ledger.opening_sent = true;
        self.save_ledger();
        self.show_prepared(SuggestionKind::Opening, None, String::new(), opening, false, Instant::now(), None);
    }

    fn on_help_now(&mut self, turn_id: Option<String>, at: Instant) {
        // An interview before anyone spoke: Me's prepared introduction, at once.
        let intro = self.call.prep.intro.trim();
        if turn_id.is_none()
            && self.call.brief.meeting_type == MeetingType::Interview
            && !intro.is_empty()
            && !self.other_spoke()
            && self.suggestions_on()
        {
            let intro = intro.to_owned();
            for id in self.shown_ids() {
                self.finish_shown(&id, Finish::Superseded);
            }
            self.show_prepared(SuggestionKind::Prepared, None, String::new(), intro, false, at, None);
            return;
        }
        let turn = match &turn_id {
            Some(id) => self.transcript.find(id),
            None => self.transcript.last_from(Channel::Other),
        };
        let question = turn.map(|t| t.text.clone()).unwrap_or_default();
        let turn_id = turn.map(|t| t.turn_id.clone());
        self.start(Origin::HelpNow { turn_id, question }, at, None);
    }

    fn on_rewrite(&mut self, kind: RewriteKind, suggestion_id: Option<String>, at: Instant) {
        let target = match &suggestion_id {
            Some(id) => self.history.iter().rev().find(|h| &h.id == id),
            None => self.history.back(),
        };
        let Some(target) = target.cloned() else {
            self.error(ErrorMessage::new("nothing_to_rewrite", "There is no finished suggestion to change yet."));
            return;
        };
        if let RewriteKind::Translate(LanguageHelp::Off) = kind {
            return;
        }
        let writing = self.active.values().any(|a| matches!(a.origin, Origin::Rewrite { .. }));
        if writing || self.last_rewrite_at.is_some_and(|last| at.saturating_duration_since(last) < REWRITE_GAP) {
            self.error(ErrorMessage::new("rate_limited", "One change at a time: try again in a moment.").retry());
            return;
        }
        self.last_rewrite_at = Some(at);
        let origin = Origin::Rewrite { kind, turn_id: target.turn_id, question: target.question, previous: target.text };
        self.start(origin, at, Some(target.id));
    }

    /// Go deeper (`go_deeper` with a turn, or the `deeper` rewrite with a suggestion): the card's answer made fuller on
    /// the heavier model, streamed, one at a time and `deeper_gap_ms` apart. The tier is my choice within what the plan
    /// and the token allow; with no heavier model, the fast one answers with the Go deeper task and the app gets
    /// `upgrade_hint`.
    fn on_go_deeper(&mut self, turn_id: Option<String>, suggestion_id: Option<String>, at: Instant) {
        let config = self.config();
        let gap = Duration::from_millis(config.routes.deeper_gap_ms);
        let running = self.active.values().any(|a| matches!(a.origin, Origin::Rewrite { kind: RewriteKind::Deeper, .. }));
        if running || self.last_deeper_at.is_some_and(|last| at.saturating_duration_since(last) < gap) {
            self.error(ErrorMessage::new("rate_limited", "One Go deeper at a time: try again in a moment.").retry());
            return;
        }
        if self.in_grace() {
            // The grace after the month's live minutes is for Light answers only.
            self.error(ErrorMessage::new("deeper_unavailable_in_grace", "Go deeper is off until your live minutes are topped up. Answers go on."));
            return;
        }
        // The card's answer to go deeper on: the one named, the one for that turn, or the card's current answer. While
        // a newer answer is still being written, the card shows that one, so neither the latest finished answer nor an
        // older turn is taken: ask again in a moment.
        if suggestion_id.is_none()
            && self.active.values().any(|a| a.visibility == Visibility::Shown && !matches!(a.origin, Origin::Rewrite { kind: RewriteKind::Deeper, .. }))
        {
            self.error(ErrorMessage::new("nothing_to_rewrite", "The answer is still being written: try again in a moment.").retry());
            return;
        }
        let shown = self.history.iter().rev().filter(|h| !h.hidden);
        let target = match (&suggestion_id, &turn_id) {
            (Some(id), _) => shown.clone().find(|h| &h.id == id),
            (None, Some(turn)) => shown.clone().find(|h| h.turn_id.as_deref() == Some(turn.as_str())),
            (None, None) => shown.clone().next(),
        };
        let Some(target) = target.cloned() else {
            self.error(ErrorMessage::new("nothing_to_rewrite", "There is no finished suggestion to go deeper on yet."));
            return;
        };
        let (has_best, has_standard) = (self.has_tier(DeeperTier::Best), self.has_tier(DeeperTier::Standard));
        let has = |tier: DeeperTier| match tier {
            DeeperTier::Best => has_best,
            DeeperTier::Standard => has_standard,
            DeeperTier::Light => true,
        };
        let mut tier = if !self.plan_has_deeper() {
            // Free has no Go deeper (CA-A10): the upgrade line's code. An app that shows it gets only that, and nothing
            // starts. Fast answers go on.
            self.emit(ServerMessage::UpgradeHint(UpgradeHint::tier("tier_locked", DeeperTier::Standard.as_str())));
            if self.shows_upgrade_hint {
                return;
            }
            // Legacy Light Go deeper for apps without upgrade_hint; remove once desktop and Android both declare it
            // (planned after the next release). The plan comes from the signed token alone (plan_has_deeper), so
            // whatever the app sends (`deeper`, `app_features`) this is Light: the fast model, no unit, and nothing
            // below raises a tier. It is charged to the live budget like any fast answer (charge, kind `deeper`).
            DeeperTier::Light
        } else if self.light_zone() {
            // Past the month's 90 % line Go deeper runs on Light, quietly: no upgrade line (whatever tier was asked
            // for), no unit.
            DeeperTier::Light
        } else {
            let tier = match self.deeper_choice {
                DeeperTier::Best if has(DeeperTier::Best) => DeeperTier::Best,
                DeeperTier::Best | DeeperTier::Standard if has(DeeperTier::Standard) => {
                    if self.deeper_choice == DeeperTier::Best {
                        self.emit(ServerMessage::UpgradeHint(UpgradeHint::tier("tier_locked", "best")));
                    }
                    DeeperTier::Standard
                }
                choice => {
                    if choice != DeeperTier::Light {
                        self.emit(ServerMessage::UpgradeHint(UpgradeHint::tier("tier_locked", "standard")));
                    }
                    DeeperTier::Light
                }
            };
            // The budget ladder steps the deep jobs down first: a mode stepped down for budget lowers the tier
            // quietly.
            let budget_cap = self.effective.mode().map_or(DeeperTier::Light, mode_tier);
            if self.budget_limited { tier.min(budget_cap) } else { tier }
        };
        // The month's Go deeper (Standard 1 unit, Best 2.5): Best steps to Standard when only Standard's unit is
        // left; nothing left, refused at once. Fast answers go on.
        if let Some(left) = self.deeper_units_left() {
            if tier == DeeperTier::Best && left < deeper_units(DeeperTier::Best) && has(DeeperTier::Standard) {
                tier = DeeperTier::Standard;
            }
            if left < deeper_units(tier) {
                self.emit(ServerMessage::UpgradeHint(UpgradeHint::tier("deeper_used_up", tier.as_str())));
                return;
            }
        }
        // The session's own cap (`deeper_per_session`, kept in the ledger across reconnects), shared with screen help's
        // Go deeper, with or without the month's count. A screen Go deeper in flight holds its place.
        let per_session = *self.config().screen_help.deeper_per_session.get(self.claims.plan);
        if tier != DeeperTier::Light && !self.counts_nothing() && self.ledger.deepers.saturating_add(u32::from(self.screen_units_held() > 0)) >= per_session {
            self.emit(ServerMessage::UpgradeHint(UpgradeHint::tier("deeper_used_up", tier.as_str())));
            return;
        }
        self.deeper_tier = tier;
        let origin = Origin::Rewrite { kind: RewriteKind::Deeper, turn_id: target.turn_id, question: target.question, previous: target.text };
        self.start(origin, at, Some(target.id));
    }

    fn on_cancel(&mut self, suggestion_id: Option<String>) {
        // I am there and pressing things: an outage (if any) is over, whether or not something was being written.
        self.close_outage("provider_outage");
        self.screen_cancel(suggestion_id.as_deref());
        // A cancel also drops a fitted answer still being written for a prepared one: the card keeps what it shows.
        for id in self.tailored_ids() {
            if suggestion_id.is_none() || self.active.get(&id).and_then(|a| a.linked.as_deref()) == suggestion_id.as_deref() {
                self.discard_upgrade(&id);
            }
        }
        let ids = match suggestion_id {
            Some(id) => vec![id],
            None => self.shown_ids(),
        };
        for id in ids {
            if self.active.get(&id).is_some_and(|a| a.visibility == Visibility::Shown) {
                if self.spec.as_ref().is_some_and(|spec| spec.suggestion_id == id) {
                    self.spec = None;
                }
                self.finish_shown(&id, Finish::Cancelled);
            }
        }
    }

    // -----------------------------------------------------------------------------------------------------------
    // Suggestions
    // -----------------------------------------------------------------------------------------------------------

    fn next_id(&mut self) -> String {
        self.seq += 1;
        format!("{}-{}", self.nonce, self.seq)
    }

    fn shown_ids(&self) -> Vec<String> {
        self.active.values().filter(|a| a.visibility == Visibility::Shown).map(|a| a.id.clone()).collect()
    }

    fn is_hard(&self, question: &str) -> bool {
        let config = self.config();
        let normalized = normalize(question);
        words(&normalized).len() >= config.upgrade.min_words || has_phrase(question, &config.upgrade.phrases)
    }

    fn model_allowed(&self, model: &str) -> bool {
        self.claims.models.iter().any(|m| m == model) && self.config().model(model).is_some_and(|spec| spec.enabled)
    }

    /// Starts the suggestion the budget gate turned away, now that reservations were released, unless its moment has
    /// passed: Me has spoken since, or it is older than `hold_max_ms`. Newer lines from the other side already dropped
    /// it (`on_partial`, `on_final`).
    fn retry_pending(&mut self) {
        let Some((origin, t0, replaces)) = self.pending.take() else { return };
        let stale = t0.elapsed() > self.config().budget.hold_max();
        if self.conn.is_none() || stale || self.last_me_speech.is_some_and(|at| at > t0) {
            return;
        }
        self.start(origin, t0, replaces);
    }

    /// How `model` runs on `route` (`[routes]`; the upgrade on its mode's settings). Answers and rewrites always at the
    /// thinking level Less, whatever the card asks: one effort for the whole session keeps the cache valid.
    fn lane(&self, route: RouteKind, model: &str, mode: Mode, origin: &Origin) -> Lane {
        let config = self.config();
        let routes = &config.routes;
        // The kind's cap (`[answers]`, with the language rooms); Go deeper's within its route's.
        let cap = self.answer_tokens(origin);
        let Some(spec) = config.model(model) else {
            return Lane {
                route,
                options: toml::Table::new(),
                max_output_tokens: cap,
                first_token_timeout: Duration::from_secs(5),
                stream: false,
                thinking_tokens: 0,
                room: 0,
            };
        };
        let room = config.room(spec);
        let on = |r: &crate::config::Route| Lane {
            route,
            options: r.options_with(spec),
            // Go deeper: its visible cap within the route's, and room for its thinking on top (held by the budget too).
            max_output_tokens: if route == RouteKind::Deeper { cap.min(r.max_output_tokens).saturating_add(r.thinking_tokens) } else { cap.saturating_add(room) },
            first_token_timeout: r.first_token_timeout(spec),
            stream: r.stream,
            thinking_tokens: if route == RouteKind::Deeper { r.thinking_tokens } else { 0 },
            room,
        };
        match route {
            RouteKind::Answer => on(&routes.answer),
            RouteKind::Deeper if model == routes.deeper_best.model => on(&routes.deeper_best),
            RouteKind::Deeper if model == routes.deeper_standard.model => on(&routes.deeper_standard),
            // Go deeper on the fast model (no heavier one in the plan): its options, Go deeper's room.
            RouteKind::Deeper => Lane { max_output_tokens: cap.min(routes.deeper_standard.max_output_tokens).saturating_add(room), ..on(&routes.answer) },
            RouteKind::Upgrade => Lane {
                route,
                options: spec.options.clone(),
                max_output_tokens: config.modes.get(mode).max_output_tokens,
                first_token_timeout: spec.first_token_timeout(),
                stream: false,
                thinking_tokens: 0,
                room: 0,
            },
        }
    }

    /// Go deeper's model for a tier.
    fn deeper_model(&self, tier: DeeperTier) -> String {
        let routes = &self.config().routes;
        match tier {
            DeeperTier::Light => routes.answer.model.clone(),
            DeeperTier::Standard => routes.deeper_standard.model.clone(),
            DeeperTier::Best => routes.deeper_best.model.clone(),
        }
    }

    fn start(&mut self, origin: Origin, t0: Instant, replaces: Option<String>) {
        self.start_with(origin, t0, replaces, None);
    }

    /// Starts a suggestion; with [`tailor`] (a prepared draft's id and when it reached the card) the answer is written
    /// unseen and fitted in later (`Visibility::Tailored`).
    fn start_with(&mut self, origin: Origin, t0: Instant, replaces: Option<String>, tailor: Option<(String, Instant)>) {
        // A newer question replaces whatever was waiting for budget.
        self.pending = None;
        self.evaluate_mode(Why::Request);
        let Some(mode) = self.effective.mode() else {
            if origin.explicit() {
                let message = if self.assist_used_up {
                    "Suggestions are off: this plan's assist time is used up. Captions continue."
                } else if allowed_modes(&self.config(), &self.claims).is_empty() {
                    "Suggestions are off: this plan has no live suggestions (Practice has them). Captions continue."
                } else {
                    "Suggestions are off: this session's budget is used up. Captions continue."
                };
                self.error(ErrorMessage::new("budget_exhausted", message));
            }
            return;
        };
        // One answer on the card at a time; but while I speak, the answer I'm reading finishes, and the new question's
        // answer is announced beside it (`new_question`).
        let new_question = matches!(origin, Origin::Speculative { .. } | Origin::Final { .. } | Origin::HelpNow { .. });
        if !(self.speaking() && new_question) {
            for id in self.shown_ids() {
                self.finish_shown(&id, Finish::Superseded);
            }
        }
        // A fitted answer for an earlier prepared one would only come late now.
        if new_question {
            for id in self.tailored_ids() {
                self.discard_upgrade(&id);
            }
        }
        let config = self.config();
        let pack = self.deps.pack.get();
        let builder = ContextBuilder { pack: &pack, config: &config.context };
        // Routes, not modes: the whole transcript (its closed blocks stay cached), one fast model for answers and
        // rewrites; Go deeper on its tier's model, a lighter tier when the budget free can't take the heavier one.
        // With a preparation, the fast route reads it and not the documents; Go deeper reads both.
        let reader = if matches!(origin, Origin::Rewrite { kind: RewriteKind::Deeper, .. }) { Reader::Deep } else { Reader::Fast };
        let context = Arc::new(builder.build_for(&self.call, &self.transcript, origin.task(), TranscriptScope::Full, reader));
        let mut candidates: Vec<(String, Option<String>, RouteKind)> = match &origin {
            Origin::Rewrite { kind: RewriteKind::Deeper, .. } => {
                let tier = self.deeper_tier;
                let tiers = [DeeperTier::Best, DeeperTier::Standard, DeeperTier::Light].into_iter().filter(|t| *t <= tier);
                tiers
                    .map(|t| {
                        let fallback = (t == DeeperTier::Light).then(|| config.routes.answer.fallback.clone()).flatten();
                        (self.deeper_model(t), fallback, RouteKind::Deeper)
                    })
                    .collect()
            }
            _ => vec![(config.routes.answer.model.clone(), config.routes.answer.fallback.clone(), RouteKind::Answer)],
        };
        candidates.retain(|(model, _, _)| self.model_allowed(model));
        // A hard question in Balanced also goes to the upgrade model, when the automatic upgrade is on: never on an
        // early start, never for Go deeper or a rewrite.
        let upgrade = config.modes.get(mode).upgrade.clone().filter(|model| {
            tailor.is_none()
                && config.upgrade.automatic
                && matches!(origin, Origin::Final { .. } | Origin::HelpNow { .. })
                && self.model_allowed(model)
                && self.is_hard(origin.question())
        });
        let free = self.remaining();
        let mut chosen = None;
        for (model, fallback, route) in candidates {
            let fallback = fallback.filter(|f| self.model_allowed(f));
            let lane = self.lane(route, &model, mode, &origin);
            let base = self.lane_worst(&model, fallback.as_deref(), &context, lane.max_output_tokens, &lane.options);
            let upgrade_worst = upgrade.as_deref().map_or(0, |m| self.worst_case(m, None, &context, self.lane(RouteKind::Upgrade, m, mode, &origin).max_output_tokens));
            if base.saturating_add(upgrade_worst) <= free {
                chosen = Some((model, fallback, lane, upgrade.clone()));
                break;
            }
            if base <= free {
                chosen = Some((model, fallback, lane, None));
                break;
            }
        }
        let Some((model, fallback, lane, upgrade)) = chosen else {
            if origin.explicit() {
                // The person asked: they hear why and may ask again.
                self.error(ErrorMessage::new("budget_exhausted", "Not enough budget is free for a suggestion right now. Try again in a moment.").retry());
            } else if matches!(origin, Origin::Final { .. }) {
                // The end of a turn: held quietly and started when background calls or other suggestions release
                // their reservations. A speculative one is not held: the turn's final comes anyway.
                self.pending = Some((origin, t0, replaces));
            }
            return;
        };
        let id = self.next_id();
        self.suggestions += 1;
        if let Some((draft, shown_at)) = tailor {
            // Unseen until its first words (resolve_tailored); the prepared draft holds the card meanwhile.
            if lane.route == RouteKind::Answer {
                self.last_answer_at = Instant::now();
            }
            self.launch(id.clone(), Visibility::Tailored, origin, mode, model, fallback, context, t0, Some(draft), lane);
            if let Some(active) = self.active.get_mut(&id) {
                active.draft_shown_at = Some(shown_at);
            }
            return;
        }
        // While I speak, nothing takes the card's place: a new question is announced, and nothing carries `replaces`.
        let replaces = if self.speaking() {
            if matches!(origin, Origin::Speculative { .. } | Origin::Final { .. } | Origin::HelpNow { .. }) {
                self.emit(ServerMessage::NewQuestion(NewQuestion { suggestion_id: id.clone(), turn_id: origin.turn_id().map(str::to_owned) }));
            }
            None
        } else {
            replaces
        };
        self.emit(ServerMessage::SuggestionStart(SuggestionStart {
            suggestion_id: id.clone(),
            turn_id: origin.turn_id().map(str::to_owned),
            kind: origin.kind(),
            mode,
            model: model.clone(),
            speculative: matches!(origin, Origin::Speculative { .. }),
            draft: upgrade.is_some(),
            replaces,
        }));
        if let Origin::Speculative { turn_id, text } = &origin {
            self.spec = Some(Speculation { turn_id: turn_id.clone(), text: text.clone(), started: t0, suggestion_id: id.clone() });
        }
        if lane.route == RouteKind::Deeper {
            // Go deeper's 5 s gap counts from an answer that started, not from a press the budget refused.
            self.last_deeper_at = Some(t0);
            self.deeper_used = Some((model.clone(), lane.options.clone(), Instant::now()));
        } else {
            self.last_answer_at = Instant::now();
        }
        if let Origin::Speculative { turn_id, text } | Origin::Final { turn_id, text } = &origin {
            self.last_answered = Some((text.clone(), t0, turn_id.clone(), id.clone()));
        }
        let upgrade_id = upgrade.as_ref().map(|_| self.next_id());
        let units = match &origin {
            Origin::Rewrite { kind: RewriteKind::Deeper, .. } if model == config.routes.deeper_best.model => deeper_units(DeeperTier::Best),
            Origin::Rewrite { kind: RewriteKind::Deeper, .. } if model == config.routes.deeper_standard.model => deeper_units(DeeperTier::Standard),
            _ => 0,
        };
        self.launch(id.clone(), Visibility::Shown, origin.clone(), mode, model, fallback, context.clone(), t0, upgrade_id.clone(), lane);
        if let Some(active) = self.active.get_mut(&id) {
            active.deeper_units = u32::try_from(units).unwrap_or(0);
        }
        if let (Some(model), Some(upgrade_id)) = (upgrade, upgrade_id) {
            self.suggestions += 1;
            let lane = self.lane(RouteKind::Upgrade, &model, mode, &origin);
            self.launch(upgrade_id, Visibility::Upgrade, origin, mode, model, None, context, t0, Some(id), lane);
        }
    }

    #[allow(clippy::too_many_arguments)]
    fn launch(
        &mut self,
        id: String,
        visibility: Visibility,
        origin: Origin,
        mode: Mode,
        model: String,
        fallback: Option<String>,
        context: Arc<Context>,
        t0: Instant,
        linked: Option<String>,
        lane: Lane,
    ) {
        let config = self.config();
        let provider = config.model(&model).map_or(ProviderKind::Anthropic, |spec| spec.provider);
        // Held back from the budget until the suggestion is charged (charge() releases it).
        let worst = self.lane_worst(&model, fallback.as_deref(), &context, lane.max_output_tokens, &lane.options);
        self.reserved.insert(id.clone(), worst);
        // A slow first word on the fast lane: the fallback is asked too after `hedge_after_ms`.
        let hedge = fallback
            .clone()
            .filter(|_| lane.route == RouteKind::Answer && visibility != Visibility::Upgrade && config.routes.hedge_after_ms > 0)
            .map(|model| {
                let lane = self.lane(RouteKind::Answer, &model, mode, &origin);
                (model, lane)
            });
        let task = self.spawn_attempt(&id, 1, &model, &context, &lane, &origin, hedge);
        let active = Active {
            id: id.clone(),
            visibility,
            origin,
            mode,
            model,
            provider,
            fallback,
            fallback_used: false,
            before: None,
            attempt: 1,
            t0,
            requested_at: Instant::now(),
            provider_first_token_at: None,
            provider_last_token_at: None,
            held: false,
            first_sent_at: None,
            gate: SkipGate::default(),
            plain: context.plain.then(|| Plain::for_language(context.answer_language)),
            text: String::new(),
            usage: None,
            context,
            task,
            linked,
            abandoned: None,
            lane,
            usage_complete: false,
            better: false,
            deeper_units: 0,
            counted: false,
            hedge: None,
            hedge_spent: false,
            attempts: None,
            handoffs: Vec::new(),
            refusal: None,
            draft_shown_at: None,
            cut: false,
            empty: false,
            had_empty: false,
            thinks: false,
        };
        self.active.insert(id, active);
    }

    fn request(&self, model: &str, context: &Arc<Context>, lane: &Lane, origin: &Origin) -> CompletionRequest {
        CompletionRequest {
            model: model.to_owned(),
            context: context.clone(),
            max_output_tokens: lane.max_output_tokens,
            options: lane.options.clone(),
            purpose: origin.purpose(),
            question: origin.question().to_owned(),
            image: None,
        }
    }

    /// Streams one attempt in its own task. Aborting the task drops the provider stream, which cancels the request.
    /// With `hedge`, the hedge model is asked too when the first word hasn't come after `hedge_after_ms`; whichever
    /// speaks first goes on, and the other request is cancelled.
    #[allow(clippy::too_many_arguments)]
    fn spawn_attempt(
        &self,
        id: &str,
        attempt: u32,
        model: &str,
        context: &Arc<Context>,
        lane: &Lane,
        origin: &Origin,
        hedge: Option<(String, Lane)>,
    ) -> JoinHandle<()> {
        let config = self.config();
        let provider_of = |model: &str| self.deps.providers.get(config.model(model).map_or(ProviderKind::Anthropic, |s| s.provider));
        let provider = provider_of(model);
        let first_token_timeout = lane.first_token_timeout;
        let request = self.request(model, context, lane, origin);
        let hedge = hedge.map(|(model, lane)| (provider_of(&model), self.request(&model, context, &lane, origin), model));
        let hedge_after = Duration::from_millis(config.routes.hedge_after_ms);
        let feed = self.feed_tx.clone();
        let id = id.to_owned();
        tokio::spawn(async move {
            use futures_util::StreamExt;
            // A panic (or an abort) ends the attempt with an error item, so the suggestion and its reservation are
            // never left hanging; for an attempt the session gave up, the item is ignored.
            let mut guard = AttemptGuard { feed: feed.clone(), id: Some(id.clone()), attempt };
            let started = Instant::now();
            let mut stream = worded(provider.stream(request));
            // Items read before the first word (the input counts), held until it is known who speaks first.
            let mut early: Vec<Item> = Vec::new();
            let mut waiting_for_text = true;
            let mut patience = first_token_timeout;
            let mut thinks = false;
            let thinking = || Feed::Stream { id: id.clone(), attempt, at: Instant::now(), item: Item::Event(StreamEvent::Thinking) };
            if let Some((hedge_provider, hedge_request, hedge_model)) = hedge {
                let first = async {
                    loop {
                        match stream.next().await {
                            // Counts and refusal marks before the first word are held, not taken for it.
                            Some(Ok(event @ (StreamEvent::Usage(_) | StreamEvent::Refusal(_) | StreamEvent::Handoff(_)))) => early.push(Item::Event(event)),
                            Some(Ok(StreamEvent::Thinking)) => {
                                patience = first_token_timeout * THINKING_PATIENCE;
                                if !std::mem::replace(&mut thinks, true) {
                                    let _ = feed.send(thinking()).await;
                                }
                            }
                            other => return other,
                        }
                    }
                };
                let first = tokio::time::timeout(hedge_after, first).await;
                let item = match first {
                    Ok(item) => Some(item),
                    Err(_) => {
                        // No first word yet: ask the hedge as well, and keep whichever speaks first. The session hears
                        // of it at once, so a race cut short (a new question, a cancel) still charges the hedge.
                        let started_at = Instant::now();
                        let _ = feed.send(Feed::Stream { id: id.clone(), attempt, at: started_at, item: Item::HedgeStarted { model: hedge_model.clone() } }).await;
                        let mut second = worded(hedge_provider.stream(hedge_request));
                        let left = patience.saturating_sub(started.elapsed());
                        let race = async {
                            let mut primary_items = Vec::new();
                            let mut second_items = Vec::new();
                            loop {
                                tokio::select! {
                                    item = stream.next() => match item {
                                        Some(Ok(event @ (StreamEvent::Usage(_) | StreamEvent::Refusal(_) | StreamEvent::Handoff(_)))) => primary_items.push(Item::Event(event)),
                                        Some(Ok(StreamEvent::Thinking)) => {
                                            if !std::mem::replace(&mut thinks, true) {
                                                let _ = feed.send(thinking()).await;
                                            }
                                        }
                                        // The first model failed: the hedge already running answers (no new attempt).
                                        Some(Err(_)) | None => {
                                            let failed = match item {
                                                Some(Err(error)) => error,
                                                _ => ProviderError::Unavailable,
                                            };
                                            loop {
                                                match second.next().await {
                                                    Some(Ok(event @ (StreamEvent::Usage(_) | StreamEvent::Refusal(_) | StreamEvent::Handoff(_)))) => second_items.push(Item::Event(event)),
                                                    Some(Ok(StreamEvent::Thinking)) => {}
                                                    other => return (true, other, primary_items, second_items, Some(failed), None),
                                                }
                                            }
                                        }
                                        other => return (false, other, primary_items, second_items, None, None),
                                    },
                                    item = second.next() => match item {
                                        Some(Ok(event @ (StreamEvent::Usage(_) | StreamEvent::Refusal(_) | StreamEvent::Handoff(_)))) => second_items.push(Item::Event(event)),
                                        Some(Ok(StreamEvent::Thinking)) => {}
                                        // The hedge failed: the first model goes on alone.
                                        Some(Err(_)) | None => {
                                            let failed = match item {
                                                Some(Err(error)) => error,
                                                _ => ProviderError::Unavailable,
                                            };
                                            let next = stream.next().await;
                                            return (false, next, primary_items, second_items, None, Some(failed));
                                        }
                                        other => return (true, other, primary_items, second_items, None, None),
                                    },
                                }
                            }
                        };
                        let counted = |items: &[Item]| {
                            items.iter().rev().find_map(|i| match i {
                                Item::Event(StreamEvent::Usage(usage)) => Some(*usage),
                                _ => None,
                            })
                        };
                        match tokio::time::timeout(left, race).await {
                            Err(_) => {
                                // Neither spoke in time: the fallback was asked already, so the answer ends here.
                                early.push(Item::HedgeLost { model: hedge_model.clone(), spent: true, failed: None, usage: None });
                                Some(Some(Err(ProviderError::Timeout)))
                            }
                            Ok((false, item, primary_items, second_items, _, hedge_failed)) => {
                                early.extend(primary_items);
                                early.push(Item::HedgeLost {
                                    model: hedge_model.clone(),
                                    spent: hedge_failed.is_some(),
                                    failed: hedge_failed,
                                    usage: counted(&second_items),
                                });
                                drop(second);
                                Some(item)
                            }
                            Ok((true, item, primary_items, second_items, first_failed, _)) => {
                                let abandoned = counted(&primary_items).or_else(|| counted(&early));
                                early.clear();
                                let refusal = primary_items
                                    .iter()
                                    .chain(early.iter())
                                    .find_map(|i| match i {
                                        Item::Event(StreamEvent::Refusal(category)) => Some(category.clone()),
                                        _ => None,
                                    })
                                    .or_else(|| (first_failed == Some(ProviderError::Declined)).then(|| crate::provider::anthropic::refusal_category(None)));
                                early.push(Item::Hedged { model: hedge_model.clone(), abandoned, failed: first_failed, refusal });
                                early.extend(second_items);
                                stream = second;
                                Some(item)
                            }
                        }
                    }
                };
                if let Some(item) = item {
                    let at = Instant::now();
                    let item = match item {
                        None => Item::End,
                        Some(Ok(event)) => {
                            waiting_for_text = !matches!(event, StreamEvent::Text(_));
                            Item::Event(event)
                        }
                        Some(Err(error)) => Item::Error(error),
                    };
                    early.push(item);
                    for item in early.drain(..) {
                        let last = matches!(item, Item::End | Item::Error(_));
                        if last {
                            guard.id = None;
                        }
                        if feed.send(Feed::Stream { id: id.clone(), attempt, at, item }).await.is_err() || last {
                            return;
                        }
                    }
                }
            }
            loop {
                let wait = if waiting_for_text { patience.saturating_sub(started.elapsed()).max(Duration::from_millis(1)) } else { STALL_TIMEOUT };
                let next = tokio::time::timeout(wait, stream.next()).await;
                let at = Instant::now();
                let item = match next {
                    Err(_) => Item::Error(ProviderError::Timeout),
                    Ok(None) => Item::End,
                    // Thinking is never shown: it only keeps the wait for the first words alive, as a stall's.
                    Ok(Some(Ok(StreamEvent::Thinking))) => {
                        waiting_for_text = false;
                        if !std::mem::replace(&mut thinks, true) {
                            let _ = feed.send(thinking()).await;
                        }
                        continue;
                    }
                    Ok(Some(Ok(event))) => {
                        if matches!(event, StreamEvent::Text(_)) {
                            waiting_for_text = false;
                        }
                        Item::Event(event)
                    }
                    Ok(Some(Err(error))) => Item::Error(error),
                };
                let last = matches!(item, Item::End | Item::Error(_));
                if last {
                    guard.id = None;
                }
                if feed.send(Feed::Stream { id: id.clone(), attempt, at, item }).await.is_err() || last {
                    return;
                }
            }
        })
    }

    fn on_feed(&mut self, feed: Feed) {
        match feed {
            Feed::Warmed { model, result } => self.on_warmed(model, result),
            Feed::Task { kind, run } => self.on_task(kind, run),
            Feed::Screen { id, run } => self.on_screen_result(&id, run),
            Feed::ScreenSay { id, attempt, text } => self.on_screen_say(&id, attempt, text),
            Feed::ScreenRefused { id, model } => self.on_screen_refused(&id, &model),
            Feed::Stream { id, attempt, at, item } => {
                if self.active.get(&id).is_none_or(|active| active.attempt != attempt) {
                    return;
                }
                match item {
                    Item::Event(StreamEvent::Text(text)) => self.on_text(&id, at, &text),
                    Item::Event(StreamEvent::Usage(usage)) => {
                        if let Some(active) = self.active.get_mut(&id) {
                            active.usage = Some(usage);
                        }
                    }
                    // Told once for an attempt (it keeps the wait alive there): never shown, but it is billed.
                    Item::Event(StreamEvent::Thinking) => {
                        if let Some(active) = self.active.get_mut(&id) {
                            active.thinks = true;
                        }
                    }
                    Item::Event(StreamEvent::Refusal(category)) => {
                        if let Some(active) = self.active.get_mut(&id) {
                            active.refusal.get_or_insert(category);
                        }
                    }
                    Item::Event(StreamEvent::Attempts(attempts)) => {
                        if let Some(active) = self.active.get_mut(&id) {
                            active.attempts = Some(attempts);
                        }
                    }
                    Item::Event(StreamEvent::Handoff(model)) => {
                        if let Some(active) = self.active.get_mut(&id) {
                            let at = active.text.len();
                            active.handoffs.push((model, at));
                        }
                    }
                    Item::Event(StreamEvent::Cut) => {
                        if let Some(active) = self.active.get_mut(&id) {
                            active.cut = true;
                        }
                    }
                    Item::Error(error) => self.on_attempt_error(&id, error),
                    Item::End => self.on_attempt_end(&id),
                    Item::HedgeStarted { model } => {
                        if let Some(active) = self.active.get_mut(&id) {
                            active.hedge = Some(model);
                        }
                    }
                    Item::Hedged { model, abandoned, failed, refusal } => {
                        if let (Some(category), Some(active)) = (refusal, self.active.get_mut(&id)) {
                            active.refusal.get_or_insert(category);
                        }
                        self.on_hedged(&id, model, abandoned, failed);
                    }
                    Item::HedgeLost { model, spent, failed, usage } => self.on_hedge_lost(&id, &model, spent, failed, usage),
                }
            }
        }
    }

    /// Whether a model's words wait for the end of its answer before any is shown (`hold_until_complete`): a model
    /// with safety classifiers can end in a refusal after streaming words, and a refusal is never shown.
    /// I am speaking: `me_speaking` was on and refreshed within the last few seconds.
    fn speaking(&self) -> bool {
        self.me_speaking_until.is_some_and(|until| Instant::now() < until)
    }

    fn holds(&self, active: &Active) -> bool {
        !active.lane.stream && self.holds_text(&active.model)
    }

    /// The hedge spoke first: the answer goes on with its model; the first request is charged (its input side, or the
    /// whole context as input when it hadn't counted it) and kept in the usage report.
    fn on_hedged(&mut self, id: &str, model: String, abandoned: Option<Usage>, failed: Option<ProviderError>) {
        let config = self.config();
        let Some(active) = self.active.get_mut(id) else {
            return;
        };
        active.hedge = None;
        let mut usage = hedge_usage(active, abandoned, failed);
        if failed.is_none() {
            // Given up while it was still thinking: the provider bills that too.
            usage.output_tokens = usage.output_tokens.max(active.thought());
        }
        active.thinks = false;
        let cost = config.model(&active.model).map_or(0, |spec| cost_micros(spec, &usage));
        let first_model = std::mem::replace(&mut active.model, model);
        active.provider = config.model(&active.model).map_or(active.provider, |spec| spec.provider);
        active.fallback = None;
        active.fallback_used = true;
        active.usage = None;
        self.abandon(id, &first_model, usage, cost, failed);
    }

    /// The first model spoke first: the hedge's request was cancelled (charged as its context, uncached, as input).
    fn on_hedge_lost(&mut self, id: &str, model: &str, spent: bool, failed: Option<ProviderError>, usage: Option<Usage>) {
        let config = self.config();
        let Some(active) = self.active.get_mut(id) else {
            return;
        };
        active.hedge = None;
        if spent {
            active.fallback = None;
            active.hedge_spent = true;
        }
        if failed.is_some_and(ProviderError::unprocessed) {
            return;
        }
        // Its own counts are final only when it ended by itself.
        let usage = hedge_usage(active, usage.filter(|_| failed == Some(ProviderError::Empty)), failed);
        let cost = config.model(model).map_or(0, |spec| cost_micros(spec, &usage));
        self.abandon(id, model, usage, cost, failed);
    }

    /// The request of `model`, given up in a race, is spent, and goes on the bill of its suggestion, unless it ended without
    /// a word and the session has free ones left.
    fn abandon(&mut self, id: &str, model: &str, usage: Usage, cost: u64, failed: Option<ProviderError>) {
        self.add_spend(cost, model);
        let empty = failed == Some(ProviderError::Empty);
        let free = empty && self.empty_answer(model, usage, cost);
        let Some(active) = self.active.get_mut(id) else {
            return;
        };
        active.had_empty |= empty;
        if !free {
            let (before, before_cost) = active.abandoned.unwrap_or_default();
            active.abandoned = Some((add_usage(before, usage), before_cost.saturating_add(cost)));
        }
    }

    fn holds_text(&self, model: &str) -> bool {
        self.config().model(model).is_some_and(|spec| spec.hold_until_complete)
    }

    fn on_text(&mut self, id: &str, at: Instant, text: &str) {
        let holds = self.active.get(id).is_some_and(|active| self.holds(active));
        let Some(active) = self.active.get_mut(id) else {
            return;
        };
        active.provider_first_token_at.get_or_insert(at);
        active.provider_last_token_at = Some(at);
        active.held = holds;
        let plain;
        let text = match active.plain.as_mut() {
            Some(filter) => {
                plain = filter.feed(text);
                plain.as_str()
            }
            None => text,
        };
        active.text.push_str(text);
        if active.visibility == Visibility::Upgrade || holds {
            return;
        }
        let tailored = active.visibility == Visibility::Tailored;
        let Some(release) = active.gate.feed(text) else {
            return;
        };
        if tailored && !self.resolve_tailored(id) {
            return;
        }
        self.send_text(id, release);
    }

    /// A fitted answer's first words are here (or its whole answer, held): it replaces the prepared draft when the draft
    /// has been on the card for `swap_ms` or less, is still the card's answer, and Me is not speaking; otherwise it is
    /// written on unseen and comes as `better_ready` (Me may be reading the draft). A draft no longer on the card drops
    /// it. True when it is now shown.
    fn resolve_tailored(&mut self, id: &str) -> bool {
        let swap = Duration::from_millis(self.config().prepared.swap_ms);
        let speaking = self.speaking();
        let Some(active) = self.active.get(id) else {
            return false;
        };
        let draft = active.linked.clone().unwrap_or_default();
        let on_card = self.history.back().is_some_and(|h| h.id == draft)
            && !self.active.values().any(|a| a.visibility == Visibility::Shown && a.id != id);
        if !on_card {
            self.discard_upgrade(id);
            return false;
        }
        let fresh = active.draft_shown_at.is_some_and(|at| Instant::now().saturating_duration_since(at) <= swap);
        if fresh && !speaking {
            let start = SuggestionStart {
                suggestion_id: id.to_owned(),
                turn_id: active.origin.turn_id().map(str::to_owned),
                kind: active.origin.kind(),
                mode: active.mode,
                model: active.model.clone(),
                speculative: false,
                draft: false,
                replaces: Some(draft),
            };
            if let Some(active) = self.active.get_mut(id) {
                active.visibility = Visibility::Shown;
            }
            self.emit(ServerMessage::SuggestionStart(start));
            return true;
        }
        if let Some(active) = self.active.get_mut(id) {
            active.visibility = Visibility::Upgrade;
            active.better = true;
        }
        false
    }

    fn tailored_ids(&self) -> Vec<String> {
        self.active.values().filter(|a| a.visibility == Visibility::Tailored).map(|a| a.id.clone()).collect()
    }

    /// Sends the next words to the app: with the key-word marks only to an app that asked for them.
    fn send_text(&mut self, id: &str, text: String) {
        let text = self.for_app(text);
        if text.is_empty() {
            return;
        }
        self.emit(ServerMessage::Token(TokenChunk { suggestion_id: id.to_owned(), text }));
        let mut units = 0;
        if let Some(active) = self.active.get_mut(id) {
            active.first_sent_at.get_or_insert_with(Instant::now);
            if active.deeper_units > 0 && !active.counted {
                active.counted = true;
                units = active.deeper_units;
            }
        }
        // A Go deeper's first words are on the card: it counts against the month's Go deeper and the session's cap,
        // whatever happens next.
        if units > 0 {
            self.ledger.deeper_units = self.ledger.deeper_units.saturating_add(units);
            self.ledger.deepers = self.ledger.deepers.saturating_add(1);
            self.save_ledger();
        }
        // Words reached the card: the models answer again, so an outage (if any) is over.
        self.close_outage("provider_outage");
    }

    /// Go deeper units (tenths) the current token still allows: its `deeper_left` less what this session counted since
    /// it arrived, less the units held by Go deepers in flight (the card's and screen help's), so two started together
    /// can't both pass on the last unit. A hold ends when its answer counts (then it is in the ledger) or when it is
    /// cancelled or fails before counting (then it is given back). None: not counted (no claim).
    fn deeper_units_left(&self) -> Option<i64> {
        let left = self.claims.deeper_left?;
        let used = i64::from(self.ledger.deeper_units.saturating_sub(self.ledger.deeper_base));
        let held = self.active.values().filter(|a| !a.counted).map(|a| i64::from(a.deeper_units)).sum::<i64>() + i64::from(self.screen_units_held());
        Some((left * 10.0).round() as i64 - used - held)
    }

    /// The card's Go deepers in flight that haven't counted yet (each holds its place against the session's cap).
    fn card_deepers_held(&self) -> u32 {
        u32::try_from(self.active.values().filter(|a| a.deeper_units > 0 && !a.counted).count()).unwrap_or(u32::MAX)
    }

    /// Whether the plan gives a Go deeper tier: the token's `tiers` when it has them, otherwise the plan's modes.
    fn tier_allowed(&self, tier: DeeperTier) -> bool {
        match &self.claims.tiers {
            Some(tiers) => tiers.iter().any(|t| t == tier.as_str()),
            None => match tier {
                DeeperTier::Light => true,
                DeeperTier::Standard => self.claims.plan.allows(Mode::Balanced),
                DeeperTier::Best => self.claims.plan.allows(Mode::Deep),
            },
        }
    }

    /// Whether the plan has Go deeper at all: a tier above Light (Free has none).
    fn plan_has_deeper(&self) -> bool {
        self.tier_allowed(DeeperTier::Standard) || self.tier_allowed(DeeperTier::Best)
    }

    /// The super admin's token: the plan claims (`tiers`) without a month's Go deeper count. Their usage is recorded
    /// and nothing is counted against them, so the session caps (Go deeper, looks) don't apply either.
    fn counts_nothing(&self) -> bool {
        self.claims.tiers.is_some() && self.claims.deeper_left.is_none()
    }

    /// Whether the plan gives a Go deeper tier and the token allows its model.
    fn has_tier(&self, tier: DeeperTier) -> bool {
        self.tier_allowed(tier) && self.model_allowed(&self.deeper_model(tier))
    }

    /// A feature the plan doesn't have (`screen_help`, `project_folder`): refused with a code and an upgrade hint.
    fn feature_locked(&mut self, feature: &'static str) {
        self.emit(ServerMessage::UpgradeHint(UpgradeHint { code: "tier_locked", tier: "standard", feature: Some(feature) }));
        self.error(ErrorMessage::new("tier_locked", "This plan doesn't include that. Fast answers still work."));
    }

    /// Whether the plan has a feature (`screen_help`, `project_folder`): every one when the token lists none.
    fn has_feature(&self, feature: &str) -> bool {
        self.claims.features.as_ref().is_none_or(|features| features.iter().any(|f| f == feature))
    }

    /// An answer failed. It counts toward an outage only when it was ours to fail: a live answer (not a rewrite, an
    /// upgrade or a hidden answer) on which every model was tried (its fallback or its hedge as well) and every one
    /// failed on the provider's side (unavailable, no first word in time, a broken stream). Errors a client can bring
    /// about (a model not configured for a mode it asked for, a refusal, a request turned away as invalid or rate
    /// limited) never do. `outage_after_failures` such answers in a row start the outage, from the first one's start.
    fn note_failure(&mut self, active: &Active, error: ProviderError) {
        // A timeout on a very large context may be the context's doing (a client can send a big one): not ours then.
        let small = active.context.tokens() <= self.config().budget.outage_timeout_max_tokens;
        let ours = match error {
            // A client can bring about an answer without a word, by what it asks.
            _ if active.had_empty => false,
            // Resting: our account gets no answers, and no other company answered either.
            ProviderError::Unavailable | ProviderError::Protocol | ProviderError::Resting(_) => true,
            ProviderError::Timeout => small,
            _ => false,
        };
        let every_model = active.fallback.is_none() && (active.fallback_used || active.hedge_spent);
        let live = active.visibility == Visibility::Shown && active.lane.route == RouteKind::Answer && !matches!(active.origin, Origin::Rewrite { .. });
        if !(ours && every_model && live) {
            return;
        }
        if self.outage_failures == 0 {
            self.outage_first_at = Some(active.t0);
        }
        self.outage_failures = self.outage_failures.saturating_add(1);
        if self.outage_since.is_none() && self.outage_failures >= self.config().budget.outage_after_failures.max(1) {
            self.outage_since = self.outage_first_at;
        }
    }

    /// The outage is over (an answer's first words reached the card, a cancel or a skip, a mode change, the connection
    /// ended): the time since every model started failing is ours, not charged. It is posted as uncharged seconds and
    /// left out of the token's assist time, at most `uncharged_per_outage_secs` per outage and
    /// `uncharged_per_session_secs` per session.
    fn close_outage(&mut self, reason: &'static str) {
        self.outage_failures = 0;
        self.outage_first_at = None;
        let Some(since) = self.outage_since.take() else { return };
        let config = self.config();
        let budget = &config.budget;
        let session_room = Duration::from_secs(budget.uncharged_per_session_secs).saturating_sub(self.ledger.uncharged);
        let lost = since.elapsed().min(Duration::from_secs(budget.uncharged_per_outage_secs)).min(session_room);
        let seconds = lost.as_secs();
        if seconds == 0 {
            return;
        }
        // Whole seconds only, so the server's count and the relay's agree.
        self.ledger.uncharged += Duration::from_secs(seconds);
        self.save_ledger();
        let id = format!("uncharged-{}", self.next_id());
        self.deps.reports.report(Report::Uncharged(crate::internal::UnchargedTime {
            id,
            session_id: self.session_id.clone(),
            seconds,
            reason,
            at: iso8601(unix_now()),
        }));
    }

    fn on_attempt_error(&mut self, id: &str, error: ProviderError) {
        if error == ProviderError::Empty
            && let Some(active) = self.active.get_mut(id)
        {
            // It was written to its end: the counts are final, and without any it counts as all that it may write.
            let most = Usage { input_tokens: active.context.tokens(), output_tokens: active.lane.max_output_tokens, ..Usage::default() };
            active.usage_complete = active.usage.is_some();
            active.usage.get_or_insert(most);
            (active.empty, active.had_empty) = (true, true);
        }
        let error = match self.active.get_mut(id) {
            Some(active) => *active.before.insert(active.before.map_or(error, |before| before.then(error))),
            None => error,
        };
        if error == ProviderError::Declined
            && let Some(active) = self.active.get_mut(id)
        {
            active.refusal.get_or_insert_with(|| crate::provider::anthropic::refusal_category(None));
        }
        let Some(active) = self.active.get(id) else {
            return;
        };
        // A model that never wrote its first word in time counts in the median at the time it was given, so the card's
        // wait doesn't look better than it is.
        if matches!(error, ProviderError::Timeout) && active.visibility == Visibility::Shown && !active.fallback_used && active.first_sent_at.is_none() {
            let ms = u64::try_from(self.first_token_timeout(&active.model).as_millis()).unwrap_or(u64::MAX);
            let model = active.model.clone();
            self.deps.latency.record(&model, Thinking::Less, ms, self.config().thinking.window);
        }
        let Some(active) = self.active.get(id) else {
            return;
        };
        if active.visibility == Visibility::Upgrade {
            self.finish_upgrade(id, Some(error));
            return;
        }
        if !active.gate.is_open()
            && let Some(fallback) = active.fallback.clone()
        {
            // Nothing reached the card yet: the same suggestion on the fallback model. The abandoned attempt is charged
            // first (its estimate when the provider sent no counts), unless the provider turned the request away
            // unprocessed (rate limited, or no key): that bills nothing.
            let config = self.config();
            let spent = if error.unprocessed() {
                Vec::new()
            } else {
                active
                    .estimate(&config)
                    .into_iter()
                    .map(|(model, usage, micros)| (if model.is_empty() { active.model.clone() } else { model }, usage, micros))
                    .collect()
            };
            let sum = spent.iter().fold((Usage::default(), 0u64), |(usage, cost), (_, one, micros)| (add_usage(usage, *one), cost.saturating_add(*micros)));
            let wordless = active.empty.then(|| active.model.clone());
            let free = wordless.is_some_and(|model| self.empty_answer(&model, sum.0, sum.1));
            let abandoned = (!spent.is_empty() && !free).then_some(sum);
            let Some(active) = self.active.get(id) else {
                return;
            };
            let attempt = active.attempt + 1;
            // The fallback answers on the same route, within what was held back for it.
            let lane = self.lane(active.lane.route, &fallback, active.mode, &active.origin);
            let task = self.spawn_attempt(id, attempt, &fallback, &active.context, &lane, &active.origin, None);
            let provider = config.model(&fallback).map_or(active.provider, |spec| spec.provider);
            if let Some(active) = self.active.get_mut(id) {
                active.task.abort();
                active.task = task;
                active.attempt = attempt;
                active.model = fallback;
                active.provider = provider;
                active.fallback = None;
                active.fallback_used = true;
                active.text.clear();
                active.gate = SkipGate::default();
                if active.plain.is_some() {
                    active.plain = Some(Plain::for_language(active.context.answer_language));
                }
                active.usage = None;
                active.provider_first_token_at = None;
                active.provider_last_token_at = None;
                active.held = false;
                active.usage_complete = false;
                active.handoffs.clear();
                active.cut = false;
                active.empty = false;
                active.thinks = false;
                active.lane = lane;
                if let Some((usage, cost)) = abandoned {
                    let (before, before_cost) = active.abandoned.unwrap_or_default();
                    active.abandoned = Some((add_usage(before, usage), before_cost.saturating_add(cost)));
                }
            }
            // Each abandoned attempt is spent on its own model (the one it ran on, not the fallback taking over).
            for (model, _, micros) in spent {
                self.add_spend(micros, &model);
            }
            return;
        }
        if active.visibility == Visibility::Tailored {
            // The prepared answer stays on the card.
            self.discard_upgrade(id);
            return;
        }
        if active.visibility == Visibility::Shown
            && let Some(fallback) = active.fallback.clone()
        {
            // Words already reached the card: the fallback model answers again as a new suggestion in its place.
            self.replace_on_fallback(id, fallback);
            return;
        }
        if matches!(active.origin, Origin::Rewrite { kind: RewriteKind::Deeper, .. }) && error == ProviderError::Declined {
            // Go deeper refused with no fallback left: it ends, and the card keeps the fast answer it was to replace.
            self.finish_shown(id, Finish::Superseded);
            return;
        }
        self.finish_shown(id, Finish::Error(error));
    }

    /// A shown suggestion broke after its first words (the connection dropped, or the model declined mid-answer). It
    /// ends `superseded`, and the fallback model answers the same request as a new suggestion that `replaces` it, timed
    /// from the same end of turn. The fallback gets no fallback of its own. A Balanced draft's upgrade carries over:
    /// the fallback's answer becomes the draft it may replace, with the same rule as before.
    fn replace_on_fallback(&mut self, id: &str, fallback: String) {
        let Some(active) = self.active.get_mut(id) else {
            return;
        };
        // Taken off the broken draft so that finishing it does not discard the upgrade.
        let upgrade = active.linked.take();
        let (origin, mode, context, t0, route) = (active.origin.clone(), active.mode, active.context.clone(), active.t0, active.lane.route);
        self.finish_shown(id, Finish::Superseded);
        let new_id = self.next_id();
        self.suggestions += 1;
        let lane = self.lane(route, &fallback, mode, &origin);
        if self.speaking() {
            // While I speak the card's text is never swapped: the fallback writes its answer unseen and it comes as
            // better_ready for the broken one.
            if let Some(upgrade) = upgrade {
                self.discard_upgrade(&upgrade);
            }
            self.launch(new_id.clone(), Visibility::Upgrade, origin, mode, fallback, None, context, t0, Some(id.to_owned()), lane);
            if let Some(active) = self.active.get_mut(&new_id) {
                active.fallback_used = true;
                active.better = true;
            }
            return;
        }
        self.emit(ServerMessage::SuggestionStart(SuggestionStart {
            suggestion_id: new_id.clone(),
            turn_id: origin.turn_id().map(str::to_owned),
            kind: origin.kind(),
            mode,
            model: fallback.clone(),
            speculative: false,
            draft: upgrade.is_some(),
            replaces: Some(id.to_owned()),
        }));
        if let Some(spec) = self.spec.as_mut()
            && spec.suggestion_id == id
        {
            spec.suggestion_id = new_id.clone();
        }
        self.launch(new_id.clone(), Visibility::Shown, origin, mode, fallback, None, context, t0, upgrade.clone(), lane);
        if let Some(upgrade) = upgrade.and_then(|upgrade| self.active.get_mut(&upgrade)) {
            upgrade.linked = Some(new_id.clone());
        }
        if let Some(active) = self.active.get_mut(&new_id) {
            active.fallback_used = true;
        }
    }

    fn on_attempt_end(&mut self, id: &str) {
        let holds = self.active.get(id).is_some_and(|active| self.holds(active));
        let Some(active) = self.active.get_mut(id) else {
            return;
        };
        // The provider's counts are final now.
        active.usage_complete = true;
        // The words the plain filter still held (the start of a last line).
        let mut rest = active.plain.as_mut().map(Plain::finish).unwrap_or_default();
        let whole = format!("{}{rest}", active.text);
        if !has_word(&whole) {
            // Nothing the card could show: as a model that failed before its first word.
            self.on_attempt_error(id, ProviderError::Empty);
            return;
        }
        if active.cut {
            let mark = crate::marks::broken_off(&whole);
            active.cut = !mark.is_empty();
            rest.push_str(mark);
        }
        if !rest.is_empty() {
            active.text.push_str(&rest);
            let tailored = active.visibility == Visibility::Tailored;
            if (active.visibility == Visibility::Shown || tailored)
                && !holds
                && let Some(release) = active.gate.feed(&rest)
                && (!tailored || self.resolve_tailored(id))
            {
                self.send_text(id, release);
            }
        }
        let Some(active) = self.active.get_mut(id) else {
            return;
        };
        if active.visibility == Visibility::Tailored {
            // Nothing was released yet: a SKIP or words that break off leave the prepared answer as it is; a short or held
            // answer is fitted in now.
            if is_skip(&active.text) || active.cut {
                self.discard_upgrade(id);
                return;
            }
            self.resolve_tailored(id);
        }
        let Some(active) = self.active.get_mut(id) else {
            return;
        };
        if active.visibility == Visibility::Upgrade {
            self.finish_upgrade(id, None);
            return;
        }
        if holds {
            // The whole answer arrived without a refusal: now it may be shown.
            let Some(active) = self.active.get_mut(id) else {
                return;
            };
            let text = active.text.clone();
            if let Some(release) = active.gate.feed(&text) {
                self.send_text(id, release);
            }
        }
        let Some(active) = self.active.get_mut(id) else {
            return;
        };
        match active.gate.finish() {
            GateEnd::Skip => self.finish_shown(id, Finish::Skip),
            GateEnd::Flush(rest) => {
                self.send_text(id, rest);
                self.finish_shown(id, Finish::Done);
            }
        }
    }

    /// What the app is sent of a suggestion's words: the key-word marks only when it asked for them.
    fn for_app(&self, text: String) -> String {
        match self.key_words {
            KeyWords::Marked => text,
            KeyWords::Plain => crate::marks::unmarked(&text),
        }
    }

    /// The tokens an answer's words are given: its kind's cap (`[answers]`), with room for the language-help line on an
    /// answer or help now (the rewrites have no such line; Explain in Urdu is its own cap). Its request may write `room`
    /// more (`lane`).
    fn answer_tokens(&self, origin: &Origin) -> u32 {
        let answers = self.config().answers;
        let base = match origin {
            Origin::Rewrite { kind: RewriteKind::Shorter, .. } => answers.shorter,
            Origin::Rewrite { kind: RewriteKind::Detailed, .. } => answers.detailed,
            Origin::Rewrite { kind: RewriteKind::Deeper, .. } => answers.deeper,
            Origin::Rewrite { kind: RewriteKind::Translate(_), .. } => answers.translate,
            _ => answers.natural,
        };
        let line = !matches!(origin, Origin::Rewrite { .. }) && self.call.language_help != LanguageHelp::Off;
        // The answer language's room, for answers and rewrites alike (Explain in Urdu has its own cap): Roman Urdu is
        // longer than English, and Urdu and Arabic script cost about a token a letter.
        let language = match self.call.answer_language {
            _ if matches!(origin, Origin::Rewrite { kind: RewriteKind::Translate(_), .. }) => 0,
            AnswerLanguage::English => 0,
            AnswerLanguage::RomanUrdu => answers.roman_urdu,
            AnswerLanguage::Urdu | AnswerLanguage::Arabic => answers.urdu_script,
        };
        base.saturating_add(if line { answers.language_line } else { 0 }).saturating_add(language)
    }

    /// How long `model` may take to its first token: its own timeout, whatever thinking level the card shows.
    fn first_token_timeout(&self, model: &str) -> Duration {
        self.config().model(model).map_or(Duration::from_secs(5), |s| s.first_token_timeout())
    }

    /// The thinking level the card shows, and the expected wait for the first words with the mode's model (the same for
    /// every level: live answers never think).
    fn thinking_info(&self) -> ThinkingInfo {
        let config = self.config();
        let mode = self.effective.mode().unwrap_or(self.requested);
        let model = config.modes.get(mode).primary.clone();
        let first_words_ms = self.deps.latency.first_words(&model, &config.thinking);
        ThinkingInfo { level: self.thinking, model, first_words_ms }
    }

    /// Ends a shown suggestion: tells the app, records it, charges it.
    fn finish_shown(&mut self, id: &str, finish: Finish) {
        let Some(active) = self.active.remove(id) else {
            return;
        };
        active.task.abort();
        let now = Instant::now();
        if matches!(finish, Finish::Done) && !active.fallback_used {
            // The wait the card showed, from the request to the first words on it.
            if let Some(first) = active.first_sent_at {
                let ms = u64::try_from(first.saturating_duration_since(active.requested_at).as_millis()).unwrap_or(u64::MAX);
                self.deps.latency.record(&active.model, Thinking::Less, ms, self.config().thinking.window);
            }
        }
        let latency = active.latency(now);
        let report = self.charge(&active);
        let (outcome, error) = match finish {
            Finish::Done => {
                self.emit(ServerMessage::SuggestionEnd(SuggestionEnd {
                    suggestion_id: active.id.clone(),
                    status: EndStatus::Done,
                    model: active.model.clone(),
                    latency,
                    usage: report,
                    answer: Some(Box::new(answer_parts(&active))),
                }));
                self.remember(&active);
                (Outcome::Done, None)
            }
            Finish::Skip => {
                self.emit(ServerMessage::Skip(Skip {
                    suggestion_id: active.id.clone(),
                    turn_id: active.origin.turn_id().map(str::to_owned),
                    latency,
                    usage: report,
                }));
                (Outcome::Skip, None)
            }
            Finish::Cancelled | Finish::Superseded => {
                let superseded = matches!(finish, Finish::Superseded);
                self.emit(ServerMessage::SuggestionEnd(SuggestionEnd {
                    suggestion_id: active.id.clone(),
                    status: if superseded { EndStatus::Superseded } else { EndStatus::Cancelled },
                    model: active.model.clone(),
                    latency,
                    usage: report,
                    answer: None,
                }));
                (if superseded { Outcome::Superseded } else { Outcome::Cancelled }, None)
            }
            Finish::Error(error) => {
                self.note_failure(&active, error);
                let message = ErrorMessage::new(error.code(), plain_error(error)).for_suggestion(&active.id);
                self.emit(ServerMessage::Error(if retryable(error) { message.retry() } else { message }));
                (Outcome::Error, Some(error.code()))
            }
        };
        if outcome == Outcome::Done {
            self.report_text(&active, None);
        }
        // A cancel or a skip: I am there and the session works, so an outage (if any) is over.
        if matches!(outcome, Outcome::Cancelled | Outcome::Skip) {
            self.close_outage("provider_outage");
        }
        // A draft that will not stay on the card needs no upgrade.
        if outcome != Outcome::Done
            && let Some(upgrade) = &active.linked
        {
            self.discard_upgrade(upgrade);
        }
        self.record(&active, outcome, latency, report, error);
        self.evaluate_mode(Why::Spend);
    }

    /// A hidden answer finished (or failed): the automatic upgrade, or a fallback's answer while I spoke. It comes as
    /// `better_ready` for the card's suggestion, never swapping its text: the app shows it when I tap it. An upgrade is
    /// dropped when it failed, was a SKIP, its draft is gone, or I started speaking after the question. Words that break off
    /// are no better than the whole answer on the card: only when that one broke too are they offered.
    fn finish_upgrade(&mut self, id: &str, error: Option<ProviderError>) {
        let Some(upgrade) = self.active.remove(id) else {
            return;
        };
        upgrade.task.abort();
        let now = Instant::now();
        let report = self.charge(&upgrade);
        let draft = upgrade.linked.clone().unwrap_or_default();
        let draft_on_card = upgrade.better || self.active.contains_key(&draft) || self.history.iter().any(|h| h.id == draft);
        let i_spoke = !upgrade.better && self.last_me_speech.is_some_and(|at| at > upgrade.t0);
        let whole_on_card = !upgrade.better || upgrade.draft_shown_at.is_some();
        if error.is_some() || is_skip(&upgrade.text) || (upgrade.cut && whole_on_card) || i_spoke || !draft_on_card {
            let outcome = if error.is_some() { Outcome::Error } else { Outcome::Discarded };
            self.record(&upgrade, outcome, upgrade.latency(now), report, error.map(ProviderError::code));
            self.evaluate_mode(Why::Spend);
            return;
        }
        self.emit(ServerMessage::BetterReady(BetterReady {
            suggestion_id: upgrade.id.clone(),
            for_suggestion: draft.clone(),
            text: self.for_app(upgrade.text.clone()),
        }));
        let mut shown = upgrade;
        shown.first_sent_at = Some(Instant::now());
        let latency = shown.latency(now);
        self.remember(&shown);
        self.report_text(&shown, Some(draft));
        self.record(&shown, Outcome::Done, latency, report, None);
        self.evaluate_mode(Why::Spend);
    }

    fn discard_upgrade(&mut self, id: &str) {
        let Some(upgrade) = self.active.remove(id) else {
            return;
        };
        upgrade.task.abort();
        let report = self.charge(&upgrade);
        let latency = upgrade.latency(Instant::now());
        self.record(&upgrade, Outcome::Discarded, latency, report, None);
    }

    /// Stops every suggestion (the connection went, or a new one took over).
    fn cancel_all(&mut self) {
        self.screen_stop(EndStatus::Cancelled);
        for id in self.shown_ids() {
            self.finish_shown(&id, Finish::Cancelled);
        }
        let upgrades: Vec<String> = self.active.keys().cloned().collect();
        for id in upgrades {
            self.discard_upgrade(&id);
        }
    }

    /// The words of a suggestion that was shown, for the call's report on the server.
    fn report_text(&self, active: &Active, replaces: Option<String>) {
        let kind = if active.visibility == Visibility::Upgrade { SuggestionKind::Upgrade } else { active.origin.kind() };
        self.deps.reports.report(Report::Suggestion(SuggestionText {
            suggestion_id: active.id.clone(),
            session_id: self.session_id.clone(),
            turn_id: active.origin.turn_id().map(str::to_owned),
            kind,
            mode: active.mode,
            model: active.model.clone(),
            replaces,
            // The words as the card shows them, without the key-word marks.
            text: crate::marks::unmarked(&active.text),
            at: iso8601(unix_now()),
        }));
    }

    fn remember(&mut self, active: &Active) {
        self.history.push_back(Finished {
            id: active.id.clone(),
            turn_id: active.origin.turn_id().map(str::to_owned),
            question: active.origin.question().to_owned(),
            text: active.text.clone(),
            hidden: active.visibility == Visibility::Upgrade,
        });
        while self.history.len() > HISTORY {
            self.history.pop_front();
        }
    }

    /// Telemetry for the log, and the usage record for the server.
    fn record(&self, active: &Active, outcome: Outcome, latency: Latency, usage: UsageReport, error: Option<&'static str>) {
        // An answer shown whole with its language line in the wrong letters: counted, never its words.
        if outcome == Outcome::Done
            && let Some(line) = crate::text::language_line_problem(&active.text)
        {
            self.deps.telemetry.event(&SessionEvent::LanguageScript {
                session: self.session_id.clone(),
                suggestion: active.id.clone(),
                model: active.model.clone(),
                line,
            });
        }
        let trigger = if active.visibility == Visibility::Upgrade { Trigger::Upgrade } else { active.origin.trigger() };
        let kind = if active.visibility == Visibility::Upgrade { SuggestionKind::Upgrade } else { active.origin.kind() };
        self.deps.reports.report(Report::Usage(UsageRecord {
            suggestion_id: active.id.clone(),
            session_id: self.session_id.clone(),
            model: active.model.clone(),
            provider: active.provider,
            mode: active.mode,
            kind: self.config().usage_kind(kind),
            trigger: trigger.as_str(),
            // A better answer (a fallback's while I spoke) is the route it answers for; only the automatic upgrade is
            // `upgrade`.
            route: if active.visibility == Visibility::Upgrade && !active.better { "upgrade" } else { active.origin.route() },
            error,
            refusal: active.refusal.clone(),
            deeper: active.deeper_units > 0,
            deeper_units: if active.counted { f64::from(active.deeper_units) / 10.0 } else { 0.0 },
            grace: self.in_grace(),
            outcome: outcome.as_str(),
            fallback: active.fallback_used,
            tokens: UsageRecord::tokens_of(&usage),
            cost_usd: usage.cost_usd,
            estimated: usage.estimated,
            latency,
            at: iso8601(unix_now()),
        }));
        self.deps.telemetry.suggestion(&SuggestionRecord {
            session: self.session_id.clone(),
            suggestion: active.id.clone(),
            trigger,
            route: active.lane.route.as_str(),
            outcome,
            mode: active.mode,
            model: active.model.clone(),
            provider: active.provider,
            fallback_used: active.fallback_used,
            latency,
            usage,
            error,
        });
    }

    // -----------------------------------------------------------------------------------------------------------
    // Budget and mode
    // -----------------------------------------------------------------------------------------------------------

    /// Adds what a request cost to the session's spend (kept by the registry across reconnects).
    /// One suggestion's worst case in `mode` with the session's context as it is: the primary and the fallback, no
    /// cache, an answer's longest (`[answers]`; the upgrade is not counted: without room, a draft runs without it).
    fn mode_worst(&self, mode: Mode, fixed: Fixed) -> u64 {
        let config = self.config();
        let routes = &config.routes;
        // Upper bounds throughout, as the gate counts them (`text::upper_tokens`); the whole transcript, as routes send.
        let fixed = fixed.upper;
        let ledger: u32 =
            self.call.facts.iter().map(|f| upper_tokens(&f.text) + 2).sum::<u32>() + upper_tokens(&self.call.summary);
        let tokens = fixed + ledger + self.transcript.upper_tokens(TranscriptScope::Full) + QUESTION_TOKENS * 2;
        // The cacheable part as the context places its breakpoints (`Context::upper_cacheable_tokens`).
        let cacheable = fixed + ledger + self.transcript.upper_full_block_tokens();
        let bound =
            |model: &str, hour: bool, output: u32| config.model(model).map_or(u64::MAX / 16, |spec| bound_micros(spec, tokens, cacheable, hour, output));
        // One answer on the fast lane (its model and its fallback can both bill), and the mode's Go deeper.
        let answer = std::iter::once(routes.answer.model.as_str())
            .chain(routes.answer.fallback.as_deref())
            .map(|m| {
                let words = self.answer_tokens(&Origin::HelpNow { turn_id: None, question: String::new() });
                bound(m, false, words.saturating_add(config.model(m).map_or(0, |spec| config.room(spec))))
            })
            .fold(0u64, u64::saturating_add);
        // On a route with the server-side fallback, the dearest known model's bound (the fallback may be dearer).
        let server_fallback = match mode_tier(mode) {
            DeeperTier::Best => has_server_fallback(&routes.deeper_best.options),
            DeeperTier::Standard => has_server_fallback(&routes.deeper_standard.options),
            DeeperTier::Light => false,
        };
        let deeper = self.mode_deeper(mode).map_or(0, |(model, output, hour)| {
            let own = bound(&model, hour, output);
            if server_fallback { config.models.keys().map(|m| bound(m, hour, output)).fold(own, u64::max) } else { own }
        });
        answer.saturating_add(deeper)
    }

    /// The Go deeper tier a mode stands for (the budget ladder steps the deep jobs down first: Best, Standard, then
    /// none): its model, its longest answer and whether its cache is kept for an hour, when the token allows it.
    fn mode_deeper(&self, mode: Mode) -> Option<(String, u32, bool)> {
        let config = self.config();
        let routes = &config.routes;
        let route = match mode_tier(mode) {
            DeeperTier::Best => &routes.deeper_best,
            DeeperTier::Standard => &routes.deeper_standard,
            DeeperTier::Light => return None,
        };
        // What a Go deeper request asks for: the visible cap and the thinking room on top (both can bill).
        let tokens = config.answers.deeper.min(route.max_output_tokens).saturating_add(route.thinking_tokens);
        self.model_allowed(&route.model).then(|| (route.model.clone(), tokens, caches_an_hour(&route.options)))
    }

    /// A model's worst case for a context: no cache, the longest answer; with its fallback, both (both can bill).
    fn worst_case(&self, model: &str, fallback: Option<&str>, context: &Context, max_output_tokens: u32) -> u64 {
        self.lane_worst(model, fallback, context, max_output_tokens, &toml::Table::new())
    }

    /// As `worst_case`, with a route's `options`: a cache kept for an hour costs more to write, and with the provider's
    /// server-side fallback (`fallbacks`), the model may hand over to
    /// one this relay doesn't price, so its part is held at the dearest known model's worst case (at least its own).
    fn lane_worst(&self, model: &str, fallback: Option<&str>, context: &Context, max_output_tokens: u32, options: &toml::Table) -> u64 {
        let config = self.config();
        let (server_fallback, hour) = (has_server_fallback(options), caches_an_hour(options));
        let worst = |m: &str| config.model(m).map_or(u64::MAX / 16, |spec| worst_micros(spec, context, hour, max_output_tokens));
        let dearest = || config.models.values().map(|spec| worst_micros(spec, context, hour, max_output_tokens)).max().unwrap_or(0);
        let first = if server_fallback { worst(model).max(dearest()) } else { worst(model) };
        fallback.map_or(0, worst).saturating_add(first)
    }

    fn charge(&mut self, active: &Active) -> UsageReport {
        self.reserved.remove(&active.id);
        self.retry_due = true;
        let config = self.config();
        let (usage, cost, estimated) = match &active.attempts {
            // Server-side fallback: every attempt billed at its own model's price, and spent on that model.
            Some(attempts) if active.usage_complete => {
                let mut total = 0u64;
                for (model, usage) in attempts {
                    let one = priced(&config, model, usage);
                    self.add_spend(one, if model.is_empty() { &active.model } else { model });
                    total = total.saturating_add(one);
                }
                (active.usage.unwrap_or_default(), total, false)
            }
            _ if active.usage_complete && active.usage.is_some() => {
                let usage = active.usage.unwrap_or_default();
                // Handed over (the provider's server-side fallback) without each attempt's counts: the whole answer
                // at the dearest model involved, so a handover never bills less than it cost.
                // A model the provider didn't name, or this relay doesn't price, counts as the dearest one it knows.
                let (model, cost) = if active.handoffs.is_empty() {
                    (active.model.clone(), config.model(&active.model).map_or(0, |spec| cost_micros(spec, &usage)))
                } else {
                    std::iter::once(&active.model)
                        .chain(active.handoffs.iter().map(|(model, _)| model))
                        .map(|model| (model, priced(&config, model, &usage)))
                        .fold((active.model.clone(), 0u64), |dearest, (model, cost)| {
                            if cost > dearest.1 { (if model.is_empty() { active.model.clone() } else { model.clone() }, cost) } else { dearest }
                        })
                };
                self.add_spend(cost, &model);
                (usage, cost, false)
            }
            // No final counts (a cancel, a failure, a provider that sends none): every opened attempt's estimate, each
            // spent on its own model.
            _ => {
                let (mut usage, mut total) = (Usage::default(), 0u64);
                for (model, one, micros) in active.estimate(&config) {
                    self.add_spend(micros, if model.is_empty() { &active.model } else { &model });
                    usage = add_usage(usage, one);
                    total = total.saturating_add(micros);
                }
                (usage, total, true)
            }
        };
        // Without a word: in the spend, and on the person's bill only when the session's free ones are used up.
        let free = active.empty && self.empty_answer(&active.model, usage, cost);
        let (usage, cost, estimated) = if free { (Usage::default(), 0, false) } else { (usage, cost, estimated) };
        // Abandoned attempts were charged when they were given up; the report counts them too.
        let (usage, cost, estimated) = match active.abandoned {
            Some((before, before_cost)) => (add_usage(before, usage), cost.saturating_add(before_cost), true),
            None => (usage, cost, estimated),
        };
        // A hedge still racing when the answer ended (a new question, a cancel): its request was taken, charged as the
        // context, uncached, as input.
        let (usage, cost, estimated) = match &active.hedge {
            Some(model) => {
                let hedge = Usage { input_tokens: active.context.tokens(), ..Usage::default() };
                let hedge_cost = self.config().model(model).map_or(0, |spec| cost_micros(spec, &hedge));
                self.add_spend(hedge_cost, model);
                (add_usage(usage, hedge), cost.saturating_add(hedge_cost), true)
            }
            None => (usage, cost, estimated),
        };
        UsageReport {
            input_tokens: usage.input_tokens,
            cached_input_tokens: usage.cached_input_tokens,
            cache_write_tokens: usage.cache_write_tokens,
            output_tokens: usage.output_tokens,
            cost_usd: micros_to_usd(cost),
            estimated,
        }
    }

    /// `model` ended without a word, which cost us `micros`: the provider bills that, so the caller adds it to the session's
    /// spend as any request. True when the person doesn't pay for it: a session has so many free ones, up to so much money
    /// (`[budget] free_empty_answers`, `free_empty_cents`), kept across reconnects. Past that it is charged as any answer.
    fn empty_answer(&mut self, model: &str, usage: Usage, micros: u64) -> bool {
        let config = self.config();
        let given = self.ledger.free_empty_micros.saturating_add(micros);
        let free = self.ledger.free_empty < config.budget.free_empty_answers && given <= u64::from(config.budget.free_empty_cents) * 10_000;
        if free {
            self.ledger.free_empty += 1;
            self.ledger.free_empty_micros = given;
            self.save_ledger();
        }
        self.deps.telemetry.event(&SessionEvent::EmptyAnswer {
            session: self.session_id.clone(),
            model: model.to_owned(),
            output_tokens: usage.output_tokens,
            cost_micros: micros,
            free,
        });
        free
    }

    fn add_spend(&mut self, micros: u64, model: &str) {
        self.spent = self.spent.saturating_add(micros);
        self.model_used_at.insert(model.to_owned(), Instant::now());
        self.save_ledger();
    }

    /// Model budget left on the current token: its `cents_left`, less what was spent since it arrived.
    /// The budget left on the current token: what the mode choice reads. Background reservations are not in it, so a
    /// call in flight never moves the mode down and back up.
    fn budget_left(&self) -> u64 {
        self.claims.budget_micros().saturating_sub(self.spent.saturating_sub(self.ledger.spend_base))
    }

    /// The budget left less the background calls in flight at their worst case, so calls running together can't
    /// cross the budget between them: what a background call checks before it starts.
    fn remaining(&self) -> u64 {
        let reserved = self.reserved.values().fold(0u64, |sum, r| sum.saturating_add(*r));
        self.budget_left().saturating_sub(reserved)
    }

    /// The fixed part (rules to memory), measured once per context change.
    fn fixed(&mut self) -> Fixed {
        if let Some(fixed) = self.fixed {
            return fixed;
        }
        let config = self.config();
        let pack = self.deps.pack.get();
        let empty = Transcript::new(&config.context);
        let builder = ContextBuilder { pack: &pack, config: &config.context };
        let context = builder.build_for(&self.call, &empty, Task::HelpNow { latest: None }, TranscriptScope::Recent, Reader::Fast);
        let tokens = context.cacheable_tokens();
        let fixed = Fixed { tokens, upper: context.upper_cacheable_tokens() };
        self.fixed = Some(fixed);
        fixed
    }

    fn estimate(&self, mode: Mode, fixed: u32) -> u64 {
        let config = self.config();
        let plan = config.modes.get(mode);
        let ledger: u32 = self.call.facts.iter().map(|f| estimate_tokens(&f.text) + 2).sum::<u32>() + estimate_tokens(&self.call.summary);
        let tokens = fixed + ledger + self.transcript.tokens(TranscriptScope::Full) + QUESTION_TOKENS;
        let cacheable = fixed + ledger + self.transcript.full_block_tokens();
        let output = config.budget.expected_output_tokens;
        let one = |model: &str, hour: bool| -> u64 {
            let Some(spec) = config.model(model) else {
                return u64::MAX / 16;
            };
            let warm = self.model_used_at.get(model).is_some_and(|at| at.elapsed() < CACHE_TTL);
            estimate_micros(spec, tokens, cacheable, warm, hour, output)
        };
        // Every answer on the fast lane; a share of them asked again on the mode's Go deeper model.
        let mut micros = one(&config.routes.answer.model, false);
        if let Some((model, _, hour)) = self.mode_deeper(mode) {
            micros = micros.saturating_add((one(&model, hour) as f64 * config.budget.upgrade_share).ceil() as u64);
        }
        if config.upgrade.automatic
            && let Some(upgrade) = &plan.upgrade
            && self.model_allowed(upgrade)
        {
            // Only hard questions go to the upgrade model.
            micros = micros.saturating_add((one(upgrade, false) as f64 * config.budget.upgrade_share).ceil() as u64);
        }
        micros
    }

    fn compute_mode(&mut self) -> (EffectiveMode, Option<Cause>) {
        if self.assist_used_up {
            return (EffectiveMode::CaptionsOnly, None);
        }
        let fixed = self.fixed();
        let config = self.config();
        let mut allowed = allowed_modes(&config, &self.claims);
        if self.in_grace() {
            // The grace after the month's live minutes: Light answers only, told as the assist time's change.
            allowed.retain(|m| *m == Mode::Fast);
            let reserve = config.budget.reserve_suggestions;
            let (mode, _) =
                choose_mode(Mode::Fast, &allowed, self.budget_left(), reserve, |m| self.estimate(m, fixed.tokens), |m| self.mode_worst(m, fixed));
            return (mode, None);
        }
        // Past the month's 90 % line the deep jobs run on Light (CA-A10): the mode asked for steps down to Fast, for the
        // budget, when the plan gave more.
        let requested = if self.light_zone() && allowed.iter().any(|&m| m > Mode::Fast && m <= self.requested) && allowed.contains(&Mode::Fast) {
            Mode::Fast
        } else {
            self.requested
        };
        let reserve = config.budget.reserve_suggestions;
        let (mode, cause) = choose_mode(
            requested,
            &allowed,
            self.budget_left(),
            reserve,
            |mode| self.estimate(mode, fixed.tokens),
            |mode| self.mode_worst(mode, fixed),
        );
        let cause = if requested != self.requested && cause == Cause::Requested { Cause::Budget } else { cause };
        (mode, Some(cause))
    }

    /// Whether the month's money is past its Light line (90 % spent): what is left on the token, less what this session
    /// spent since, is at most the token's `budget.light_at_cents` (from the server's one setting).
    /// Never without the claim.
    fn light_zone(&self) -> bool {
        self.claims.budget.light_at_cents.is_some_and(|line| self.budget_left() <= line.saturating_mul(10_000))
    }

    /// `budget_light` once while the deep jobs run on Light, whatever stepped them down: past the month's 90 % line
    /// even when Light was already the mode (Go deeper runs on it now), on a plan with Go deeper in a live session
    /// (Free and Practice have nothing above Light to step down). It may come again once the money is back.
    fn notice_light(&mut self) {
        let past_line = self.light_zone() && !self.claims.practice && self.plan_has_deeper();
        let light = past_line || (self.budget_limited && self.effective.mode() == Some(Mode::Fast));
        if !light {
            self.light_noticed = false;
        } else if !self.light_noticed && self.effective.mode().is_some() {
            self.light_noticed = true;
            self.emit(ServerMessage::Notice(Notice { code: "budget_light" }));
        }
    }

    fn evaluate_mode(&mut self, why: Why) {
        let (next, cause) = self.compute_mode();
        let previous = self.effective;
        if next == previous {
            self.notice_light();
            return;
        }
        let rank = |mode: EffectiveMode| mode.mode().map_or(0, |m| m as u8 + 1);
        let rising = rank(next) > rank(previous);
        let reason = match cause {
            // The budget had held the mode down and a new token raised it: that is the change, even when the plan
            // now caps how far it goes.
            _ if rising && why == Why::Refresh && self.budget_limited => ModeReason::BudgetRestored,
            None => ModeReason::AssistTime,
            Some(Cause::Budget) => ModeReason::Budget,
            Some(Cause::Plan) => ModeReason::Plan,
            Some(Cause::Requested) if why == Why::Settings => ModeReason::Requested,
            Some(Cause::Requested) if rising => ModeReason::BudgetRestored,
            Some(Cause::Requested) => ModeReason::Requested,
        };
        // Another mode, other models: an outage on the old ones (if any) ends here.
        self.close_outage("provider_outage");
        self.effective = next;
        self.budget_limited = matches!(reason, ModeReason::Budget);
        self.emit(ServerMessage::ModeChanged(ModeChanged { from: previous, to: next, reason }));
        // The budget stepped the deep jobs down (Best, then Standard, then Light): one line on the card. The step to
        // Light (the month's 90 % line, or the reserve) says it once.
        let tier = |mode: EffectiveMode| mode.mode().map_or(DeeperTier::Light, mode_tier);
        if reason == ModeReason::Budget && next.mode().is_some() && tier(next) < tier(previous) {
            if tier(next) == DeeperTier::Light {
                self.light_noticed = false;
                self.notice_light();
            } else {
                self.emit(ServerMessage::Notice(Notice { code: "budget_light" }));
            }
        } else {
            self.notice_light();
        }
        // Another model: its own expected waits.
        if next.mode().is_some() {
            self.emit(ServerMessage::Thinking(self.thinking_info()));
        }
        self.deps.telemetry.event(&SessionEvent::ModeChanged {
            session: self.session_id.clone(),
            from: previous,
            to: next,
            reason: reason.as_str(),
        });
    }

    /// When the token's assist time runs out (assist time is wall-clock time with the relay connected, less the time
    /// lost to our failures), or the grace after it.
    fn assist_deadline(&self) -> Option<Instant> {
        if self.assist_used_up || self.connected_since.is_none() {
            return None;
        }
        Some(self.grace_until.unwrap_or_else(|| Instant::now() + self.time_left()))
    }

    /// Whether the grace after the month's live minutes is running now.
    fn in_grace(&self) -> bool {
        !self.assist_used_up && self.grace_until.is_some_and(|until| Instant::now() < until)
    }

    /// The month's live minutes ran out. During a call that never cuts it: Light answers go on for `grace_minutes`
    /// (or the token's `grace_left_secs`, if less); when that is over too (or there is no grace), suggestions stop with
    /// the code `live_minutes_used` and captions continue. The grace comes at most once per session, and only to a
    /// call that had at least `GRACE_AFTER` of charged live time in this session (not to one that connects with
    /// seconds left).
    fn on_assist_time_up(&mut self) {
        let mut grace = Duration::from_secs(self.config().budget.grace_minutes.saturating_mul(60));
        if let Some(left) = self.claims.grace_left_secs {
            grace = grace.min(Duration::from_secs(left));
        }
        let earned = self.charged_time() >= GRACE_AFTER;
        match self.grace_until {
            None if !grace.is_zero() && self.conn.is_some() && earned && !self.ledger.grace_used => {
                self.grace_until = Some(Instant::now() + grace);
                self.ledger.grace_used = true;
                self.save_ledger();
            }
            Some(until) if Instant::now() < until => return,
            _ => {
                self.assist_used_up = true;
                self.emit(ServerMessage::Notice(Notice { code: "live_minutes_used" }));
            }
        }
        self.evaluate_mode(Why::Spend);
    }

    // -----------------------------------------------------------------------------------------------------------
    // Practice, the facts ledger and the running summary (src/background.rs)
    // -----------------------------------------------------------------------------------------------------------

    /// The Fast model and its fallback, as far as the token allows them: the models of the relay's own calls.
    fn background_models(&self) -> Vec<String> {
        let config = self.config();
        let plan = config.modes.get(Mode::Fast);
        [Some(&plan.primary), plan.fallback.as_ref()].into_iter().flatten().filter(|m| self.model_allowed(m)).cloned().collect()
    }

    /// Starts one of the relay's own calls, unless no model is allowed or its worst case (the call's whole context as
    /// uncached input, its longest answer as output, on both its models) would leave less than the reserved
    /// suggestions' worst cases in the budget free (`remaining()`).
    fn spawn_task(&mut self, kind: TaskKind, context: Context, question: String, max_output_tokens: u32) -> bool {
        let models = self.background_models();
        if models.is_empty() {
            return false;
        }
        let config = self.config();
        // The primary and the fallback can both bill (the primary failing after its request was taken); upper-bound
        // tokens (`text::upper_tokens`).
        let worst = models
            .iter()
            .filter_map(|model| config.model(model))
            .map(|spec| worst_micros(spec, &context, false, max_output_tokens.saturating_add(config.room(spec))))
            .fold(0u64, u64::saturating_add);
        // Room for the suggestions too: the budget's reserve in the mode that runs (one suggestion in Fast).
        let keep = match self.effective.mode() {
            Some(mode) => {
                let fixed = self.fixed();
                let count = if mode == Mode::Fast { 1 } else { u64::from(config.budget.reserve_suggestions) };
                // The gate's own measure: what a suggestion in this mode may cost at most.
                self.mode_worst(mode, fixed).saturating_mul(count)
            }
            None => 0,
        };
        if worst.saturating_add(keep) > self.remaining() {
            self.deps.telemetry.event(&SessionEvent::Background {
                session: self.session_id.clone(),
                task: kind.trigger(),
                model: String::new(),
                cost_micros: 0,
                error: Some("budget"),
            });
            return false;
        }
        self.reserved.insert(kind.id().to_owned(), worst);
        let (providers, config, feed) = (self.deps.providers.clone(), self.config(), self.feed_tx.clone());
        let purpose = kind.purpose();
        tokio::spawn(async move {
            // Whatever ends the task (a panic included), the session hears back: its busy flag and its reservation
            // must not stay set for good.
            let mut guard = TaskGuard { feed: feed.clone(), kind: Some(kind) };
            let run = background::run(providers, config, models, Arc::new(context), purpose, question, max_output_tokens).await;
            if let Some(kind) = guard.kind.take() {
                let _ = feed.send(Feed::Task { kind, run }).await;
            }
        });
        true
    }

    /// A final line of the call (or a practice question): counted toward the next facts call and summary.
    fn background_line(&mut self, line: String) {
        self.facts_lines.push(line.clone());
        self.summary_lines.push(line);
        self.run_background();
    }

    /// Starts the facts call after enough new final lines, and the summary when it is due; never while the budget
    /// leaves captions only.
    fn run_background(&mut self) {
        if self.effective == EffectiveMode::CaptionsOnly || self.conn.is_none() {
            return;
        }
        let config = self.config();
        // The lines leave their buffer only when the call starts: a call the budget can't take keeps them.
        if !self.facts_busy && self.facts_lines.len() >= config.background.facts_every_finals.max(1) as usize {
            let lines = self.facts_lines.lines();
            let context = background::facts_context(&self.call, &lines);
            let id = format!("facts-{}", self.next_id());
            self.facts_busy = self.spawn_task(TaskKind::Facts { id }, context, lines.join("\n"), config.background.max_output_tokens);
            if self.facts_busy {
                self.facts_lines.take();
            }
        }
        if !self.summary_busy && !self.summary_lines.is_empty() && Instant::now() >= self.summary_due {
            let lines = self.summary_lines.lines();
            let context = background::summary_context(&self.call, &lines);
            let id = format!("summary-{}", self.next_id());
            self.summary_busy = self.spawn_task(TaskKind::Summary { id }, context, lines.join("\n"), config.background.max_output_tokens);
            if self.summary_busy {
                self.summary_lines.take();
                self.summary_due = Instant::now() + Duration::from_secs(config.background.summary_every_secs);
            }
        }
    }

    /// Me's prepared questions in the order practice asks them: Gentle the introduction first and nothing outside the
    /// role, Real in order and nothing outside the role, Tough all of them in order.
    fn practice_order(&self) -> Vec<usize> {
        let questions = &self.call.prep.questions;
        let outside = |q: &PreparedQuestion| q.kind == "out_of_scope";
        let mut order: Vec<usize> = (0..questions.len()).filter(|i| self.practice_level == PracticeLevel::Tough || !outside(&questions[*i])).collect();
        if self.practice_level == PracticeLevel::Gentle {
            let intro = |q: &PreparedQuestion| q.kind == "intro" || prepared_score("Tell me about yourself", &q.q) >= 0.6;
            if let Some(position) = order.iter().position(|i| intro(&questions[*i])) {
                let first = order.remove(position);
                order.insert(0, first);
            }
        }
        order
    }

    fn on_practice_next(&mut self) {
        if !self.claims.practice {
            self.error(ErrorMessage::new("not_practice", "This is not a practice session."));
            return;
        }
        if self.practice_busy {
            self.error(ErrorMessage::new("practice_busy", "The next question is on its way.").retry());
            return;
        }
        let config = self.config();
        let order = self.practice_order();
        let total = config.practice.questions.max(u32::try_from(order.len()).unwrap_or(u32::MAX));
        let asked = u32::try_from(self.practice_asked.len()).unwrap_or(u32::MAX);
        if asked >= total || self.practice_stopped {
            self.emit(ServerMessage::PracticeDone(PracticeDone { asked }));
            return;
        }
        if self.effective == EffectiveMode::CaptionsOnly {
            self.error(ErrorMessage::new("budget_exhausted", "Practice is off: this session's allowance is used up."));
            return;
        }
        let index = asked + 1;
        let question_id = format!("pq-{}", self.next_id());
        // Real follows up after every second prepared question, Tough after each, on an answer Me gave; Tough asks one
        // question outside the role (when the preparation has none) from the third on. Gentle never.
        let answered = !self.practice_answer.is_empty();
        let follow_up = answered
            && self.practice_current.as_ref().is_some_and(|c| !c.follow_up)
            && match self.practice_level {
                PracticeLevel::Gentle => false,
                PracticeLevel::Real => self.practice_since_follow >= 2,
                PracticeLevel::Tough => self.practice_since_follow >= 1,
            };
        let has_outside = self.call.prep.questions.iter().any(|q| q.kind == "out_of_scope");
        let outside = !follow_up && self.practice_level == PracticeLevel::Tough && !has_outside && !self.practice_out_of_scope && asked >= 2;
        if !follow_up && !outside && let Some(&next) = order.get(self.practice_prepared_next) {
            // A prepared question: asked at once, with no model call.
            self.practice_prepared_next += 1;
            self.practice_since_follow += 1;
            let text = self.call.prep.questions[next].q.trim().to_owned();
            self.ask_practice(PracticeCurrent { question_id, text, index, total, attempt: 1, prepared: true, follow_up: false });
            return;
        }
        let ask = if follow_up {
            background::PracticeAsk::FollowUp
        } else if outside {
            background::PracticeAsk::OutOfScope
        } else {
            background::PracticeAsk::Next
        };
        let lines: Vec<String> = self.transcript.latest().iter().map(TranscriptTurn::line).collect();
        let context = background::practice_context_for(&self.call, &self.practice_asked, &lines, index, total, ask);
        if self.background_models().is_empty() {
            self.error(ErrorMessage::new("provider_not_configured", plain_error(ProviderError::NotConfigured(ProviderKind::Anthropic))));
            return;
        }
        let kind = TaskKind::PracticeQuestion { question_id, index, follow_up };
        self.practice_busy = self.spawn_task(kind, context, index.to_string(), config.practice.max_output_tokens);
        if !self.practice_busy {
            self.error(ErrorMessage::new("budget_exhausted", "Practice is off: this session's allowance is used up."));
            return;
        }
        if follow_up {
            self.practice_since_follow = 0;
        }
        if outside {
            self.practice_out_of_scope = true;
        }
    }

    /// Asks a practice question: shown to the app, kept in the transcript as Them's turn, and a hint for it as in a
    /// live call (Me's prepared answer at once when it is one of theirs).
    fn ask_practice(&mut self, current: PracticeCurrent) {
        let turn_id = if current.attempt > 1 { format!("q-{}-{}", current.index, current.attempt) } else { format!("q-{}", current.index) };
        self.emit(ServerMessage::PracticeQuestion(PracticeQuestion {
            question_id: current.question_id.clone(),
            turn_id: turn_id.clone(),
            index: current.index,
            total: current.total,
            text: current.text.clone(),
            prepared: current.prepared,
            follow_up: current.follow_up,
            attempt: current.attempt,
        }));
        let question = current.text.clone();
        let first = current.attempt == 1;
        let prepared = current.prepared;
        if first {
            self.practice_asked.push(question.clone());
            self.practice_earlier = None;
        }
        self.practice_answer.clear();
        self.practice_current = Some(current);
        let turn = TranscriptTurn { turn_id: turn_id.clone(), channel: Channel::Other, text: question.clone(), start_ms: None };
        self.background_line(turn.line());
        self.transcript.push(turn);
        // A hint for a question the model wrote, as for any question, unless I paused suggestions (a retry has seen it
        // already). A prepared question gets none: Me answers first, and Me's prepared answer comes with the feedback.
        if first && !prepared && self.suggestions_on() {
            self.start(Origin::Final { turn_id, text: question }, Instant::now(), None);
        }
    }

    /// Me's prepared answer to a prepared question (by its words).
    fn prepared_answer_of(&self, question: &str) -> Option<String> {
        self.call.prep.questions.iter().find(|q| q.q.trim() == question.trim()).map(|q| q.answer.trim().to_owned()).filter(|a| !a.is_empty())
    }

    /// "Try again": the same question once more, with no model call; the next feedback compares the attempts.
    fn on_practice_retry(&mut self) {
        let Some(mut current) = self.practice_current.clone().filter(|_| self.claims.practice) else {
            self.error(ErrorMessage::new("nothing_to_retry", "There is no practice question to try again yet."));
            return;
        };
        let answer = self.practice_answer_text();
        if !answer.is_empty() {
            self.practice_earlier = Some(answer);
        }
        current.attempt += 1;
        self.ask_practice(current);
    }

    /// My answer to the current practice question so far: my final turns since it was asked.
    fn practice_answer_text(&self) -> String {
        self.practice_answer.iter().map(|(text, _, _)| text.as_str()).collect::<Vec<_>>().join(" ").trim().to_owned()
    }

    /// `practice_answered` (feedback) or `practice_in_english`: one model call on my answer, its numbers counted here.
    fn on_practice_answered(&mut self, question_id: Option<String>, english: bool) {
        let current = self.practice_current.clone().filter(|_| self.claims.practice);
        let Some(current) = current.filter(|c| question_id.as_ref().is_none_or(|id| *id == c.question_id)) else {
            self.error(ErrorMessage::new("not_practice", "There is no practice question with that id."));
            return;
        };
        if self.practice_side_busy {
            self.error(ErrorMessage::new("practice_busy", "The feedback is on its way.").retry());
            return;
        }
        let answer = self.practice_answer_text();
        if answer.is_empty() {
            self.error(ErrorMessage::new("no_answer", "Answer the question out loud first."));
            return;
        }
        let config = self.config();
        let id = format!("pf-{}", self.next_id());
        let (kind, context) = if english {
            (TaskKind::PracticeEnglish { id, question_id: current.question_id.clone() }, background::english_context(&self.call, &current.text, &answer))
        } else {
            let normalized = normalize(&answer);
            let words = u32::try_from(words(&normalized).len()).unwrap_or(u32::MAX);
            // Words a minute from the audio clock: the first of my turns' start to the last one's end.
            let start = self.practice_answer.iter().find_map(|(_, start, _)| *start);
            let end = self.practice_answer.iter().rev().find_map(|(_, start, end)| end.or(*start));
            let wpm = match (start, end) {
                (Some(start), Some(end)) if end >= start + 1000 => u32::try_from(u64::from(words) * 60_000 / (end - start)).ok(),
                _ => None,
            };
            let kind = TaskKind::PracticeFeedback {
                id,
                prepared_answer: current.prepared.then(|| self.prepared_answer_of(&current.text)).flatten(),
                question_id: current.question_id.clone(),
                attempt: current.attempt,
                words,
                wpm,
                fillers: filler_count(&answer),
            };
            (kind, background::feedback_context(&self.call, self.ui_language, &current.text, self.practice_earlier.as_deref(), &answer))
        };
        self.practice_side_busy = self.spawn_task(kind, context, answer, config.practice.feedback_max_output_tokens);
        if !self.practice_side_busy {
            self.error(ErrorMessage::new("budget_exhausted", "Practice is off: this session's allowance is used up."));
        }
    }

    fn on_task(&mut self, kind: TaskKind, run: TaskRun) {
        self.reserved.remove(kind.id());
        self.retry_due = true;
        match &kind {
            TaskKind::PracticeQuestion { .. } => self.practice_busy = false,
            TaskKind::PracticeFeedback { .. } | TaskKind::PracticeEnglish { .. } => self.practice_side_busy = false,
            TaskKind::Facts { .. } => self.facts_busy = false,
            TaskKind::Summary { .. } => self.summary_busy = false,
        }
        // Attempts that failed after their request was taken: charged now, whatever the result.
        let config = self.config();
        let mut abandoned_usage = Usage::default();
        let mut abandoned_cost = 0u64;
        for (model, _, usage) in &run.abandoned {
            let cost = config.model(model).map_or(0, |spec| cost_micros(spec, usage));
            self.add_spend(cost, model);
            abandoned_cost = abandoned_cost.saturating_add(cost);
            abandoned_usage = add_usage(abandoned_usage, *usage);
        }
        // Without a word: spent too, and on the person's bill once the session's free ones are used up.
        let mut billed = run.abandoned;
        for (model, provider, usage) in run.empty {
            let cost = config.model(&model).map_or(0, |spec| cost_micros(spec, &usage));
            self.add_spend(cost, &model);
            if !self.empty_answer(&model, usage, cost) {
                abandoned_cost = abandoned_cost.saturating_add(cost);
                abandoned_usage = add_usage(abandoned_usage, usage);
                billed.push((model, provider, usage));
            }
        }
        let outcome = match run.result {
            Ok(outcome) => outcome,
            Err(error) => {
                if let Some((model, provider, _)) = billed.last() {
                    self.record_task(&kind, model, *provider, true, "error", abandoned_usage, abandoned_cost, true);
                }
                self.deps.telemetry.event(&SessionEvent::Background {
                    session: self.session_id.clone(),
                    task: kind.trigger(),
                    model: String::new(),
                    cost_micros: abandoned_cost,
                    error: Some(error.code()),
                });
                match kind {
                    // No try of this question: practice goes on where it stood once the AI answers again.
                    TaskKind::PracticeQuestion { .. } | TaskKind::PracticeFeedback { .. } | TaskKind::PracticeEnglish { .. }
                        if matches!(error, ProviderError::Resting(_)) =>
                    {
                        self.error(ErrorMessage::new(error.code(), PRACTICE_RESTS));
                    }
                    TaskKind::PracticeQuestion { .. } => self.practice_failed(ErrorMessage::new(error.code(), plain_error(error)), retryable(error)),
                    TaskKind::PracticeFeedback { .. } | TaskKind::PracticeEnglish { .. } => {
                        let message = ErrorMessage::new(error.code(), plain_error(error));
                        self.error(if retryable(error) { message.retry() } else { message });
                    }
                    TaskKind::Facts { .. } | TaskKind::Summary { .. } => {}
                }
                self.evaluate_mode(Why::Spend);
                return;
            }
        };
        let cost = config.model(&outcome.model).map_or(0, |spec| cost_micros(spec, &outcome.usage));
        self.add_spend(cost, &outcome.model);
        self.record_task(
            &kind,
            &outcome.model,
            outcome.provider,
            outcome.fallback_used,
            "done",
            add_usage(abandoned_usage, outcome.usage),
            cost.saturating_add(abandoned_cost),
            outcome.estimated,
        );
        let now = iso8601(unix_now());
        match kind {
            TaskKind::PracticeQuestion { question_id, index, follow_up } => {
                let Some(question) = background::clean_question(&outcome.text) else {
                    self.practice_failed(ErrorMessage::new("provider_unavailable", plain_error(ProviderError::Protocol)), true);
                    return;
                };
                self.practice_failures = 0;
                let total = self.config().practice.questions.max(u32::try_from(self.practice_order().len()).unwrap_or(u32::MAX));
                self.ask_practice(PracticeCurrent { question_id, text: question, index, total, attempt: 1, prepared: false, follow_up });
            }
            TaskKind::PracticeFeedback { question_id, attempt, words, wpm, fillers, prepared_answer, .. } => match background::parse_feedback(&outcome.text) {
                Some((good, tip, better_answer, english_fix)) => {
                    self.emit(ServerMessage::PracticeFeedback(PracticeFeedback {
                        question_id,
                        attempt,
                        good,
                        tip,
                        better_answer: self.for_app(better_answer),
                        english_fix,
                        words,
                        wpm,
                        fillers,
                        prepared_answer: prepared_answer.map(|a| self.for_app(a)),
                    }));
                }
                None => self.error(ErrorMessage::new("provider_unavailable", plain_error(ProviderError::Protocol)).retry()),
            },
            TaskKind::PracticeEnglish { question_id, .. } => match background::clean_english(&outcome.text) {
                Some(text) => self.emit(ServerMessage::PracticeEnglish(PracticeEnglish { question_id, text })),
                None => self.error(ErrorMessage::new("provider_unavailable", plain_error(ProviderError::Protocol)).retry()),
            },
            TaskKind::Facts { .. } => {
                let limit = self.config().limits.max_facts;
                let known: Vec<String> = self.call.facts.iter().map(|f| crate::text::normalize(&f.text)).collect();
                let mut added = false;
                for fact in background::parse_facts(&outcome.text) {
                    if !known.contains(&crate::text::normalize(&fact)) {
                        let id = format!("r{}", self.call.facts.len() + 1);
                        self.call.facts.push(Fact { id: Some(id), text: fact });
                        added = true;
                    }
                }
                if self.call.facts.len() > limit {
                    let excess = self.call.facts.len() - limit;
                    self.call.facts.drain(..excess);
                }
                if added {
                    let facts = self.call.facts.iter().map(|f| f.text.clone()).collect();
                    self.deps.reports.report(Report::Facts(FactsReport { session_id: self.session_id.clone(), facts, at: now }));
                }
            }
            TaskKind::Summary { .. } => {
                if let Some(summary) = background::clean_summary(&outcome.text) {
                    self.call.summary = summary.clone();
                    self.deps.reports.report(Report::Summary(SummaryReport { session_id: self.session_id.clone(), summary, at: now }));
                }
            }
        }
        self.evaluate_mode(Why::Spend);
    }

    /// A practice question could not be written. Up to [`PRACTICE_ATTEMPTS`] tries per question the app may ask again;
    /// then practice stops: this error says so (`retry: false`) and the next `practice_next` gets `practice_done`.
    fn practice_failed(&mut self, message: ErrorMessage, retryable: bool) {
        self.practice_failures += 1;
        if self.practice_failures >= PRACTICE_ATTEMPTS {
            self.practice_stopped = true;
            self.error(message);
        } else {
            self.error(if retryable { message.retry() } else { message });
        }
    }

    /// The usage of one of the relay's own calls, for the server's ledger (kind practice_question, facts or summary):
    /// the answer and any attempt given up on the way, together.
    #[allow(clippy::too_many_arguments)]
    fn record_task(
        &self,
        kind: &TaskKind,
        model: &str,
        provider: ProviderKind,
        fallback: bool,
        outcome: &'static str,
        usage: Usage,
        cost: u64,
        estimated: bool,
    ) {
        let suggestion_kind = match kind {
            TaskKind::PracticeQuestion { .. } => SuggestionKind::PracticeQuestion,
            TaskKind::PracticeFeedback { .. } => SuggestionKind::PracticeFeedback,
            TaskKind::PracticeEnglish { .. } => SuggestionKind::PracticeEnglish,
            TaskKind::Facts { .. } => SuggestionKind::Facts,
            TaskKind::Summary { .. } => SuggestionKind::Summary,
        };
        let report = UsageReport {
            input_tokens: usage.input_tokens,
            cached_input_tokens: usage.cached_input_tokens,
            cache_write_tokens: usage.cache_write_tokens,
            output_tokens: usage.output_tokens,
            cost_usd: micros_to_usd(cost),
            estimated,
        };
        self.deps.reports.report(Report::Usage(UsageRecord {
            suggestion_id: kind.id().to_owned(),
            session_id: self.session_id.clone(),
            model: model.to_owned(),
            provider,
            mode: Mode::Fast,
            kind: self.config().usage_kind(suggestion_kind),
            trigger: kind.trigger(),
            route: match kind {
                TaskKind::PracticeQuestion { .. } | TaskKind::PracticeFeedback { .. } | TaskKind::PracticeEnglish { .. } => "practice",
                TaskKind::Facts { .. } => "facts",
                TaskKind::Summary { .. } => "summary",
            },
            error: None,
            refusal: None,
            deeper: false,
            deeper_units: 0.0,
            grace: self.in_grace(),
            outcome,
            fallback,
            tokens: UsageRecord::tokens_of(&report),
            cost_usd: report.cost_usd,
            estimated,
            latency: Latency::default(),
            at: iso8601(unix_now()),
        }));
        if outcome == "done" {
            self.deps.telemetry.event(&SessionEvent::Background {
                session: self.session_id.clone(),
                task: kind.trigger(),
                model: model.to_owned(),
                cost_micros: cost,
                error: None,
            });
        }
    }

    // -----------------------------------------------------------------------------------------------------------
    // Warm-up
    // -----------------------------------------------------------------------------------------------------------

    /// After the context changes, writes the provider cache for the new fixed part (at most once a minute), for the
    /// answer route's model.
    fn warm(&mut self) {
        let config = self.config();
        let interval = Duration::from_secs(config.session.warm_min_interval_secs);
        if self.last_warm.is_some_and(|at| at.elapsed() < interval) {
            return;
        }
        let route = config.routes.answer.clone();
        let options = config.model(&route.model).map(|spec| route.options_with(spec)).unwrap_or_default();
        if self.warm_model(&route.model, options) {
            self.last_warm = Some(Instant::now());
        }
    }

    /// When the next quiet-time refresh is due: the answer model's prefix `idle_refresh_secs` after its last request,
    /// Go deeper's `deeper_refresh_secs` after its last use. None while nothing could use them.
    fn refresh_deadline(&self) -> Option<Instant> {
        if self.conn.is_none() || self.effective.mode().is_none() || self.paused {
            return None;
        }
        let routes = &self.config().routes;
        let answer = self.last_answer_at + Duration::from_secs(routes.idle_refresh_secs.max(1));
        let deeper = self.deeper_used.as_ref().map(|(_, _, at)| *at + Duration::from_secs(routes.deeper_refresh_secs.max(1)));
        Some(deeper.map_or(answer, |deeper| deeper.min(answer)))
    }

    /// Keeps the cached prefixes warm while the session is quiet (a cache read costs a tenth of an input token).
    fn on_refresh(&mut self) {
        let now = Instant::now();
        let config = self.config();
        let routes = config.routes.clone();
        if now >= self.last_answer_at + Duration::from_secs(routes.idle_refresh_secs.max(1)) {
            self.last_answer_at = now;
            let options = config.model(&routes.answer.model).map(|spec| routes.answer.options_with(spec)).unwrap_or_default();
            self.warm_model(&routes.answer.model, options);
        }
        if let Some((model, options, at)) = self.deeper_used.clone()
            && now >= at + Duration::from_secs(routes.deeper_refresh_secs.max(1))
        {
            self.deeper_used = Some((model.clone(), options.clone(), now));
            self.warm_model(&model, options);
        }
    }

    /// Writes (or refreshes) `model`'s cache for the session's fixed prefix, with the options its real requests use
    /// (or the entry would never be read). `max_tokens: 0` without streaming: the prompt-caching page's pre-warming,
    /// which bills the cache write (or read) and no output. True when it started.
    fn warm_model(&mut self, model: &str, options: toml::Table) -> bool {
        if self.effective.mode().is_none() || self.conn.is_none() {
            return false;
        }
        let config = self.config();
        let Some(spec) = config.model(model).filter(|_| self.model_allowed(model)) else {
            return false;
        };
        let pack = self.deps.pack.get();
        let builder = ContextBuilder { pack: &pack, config: &config.context };
        // The answer model's prefix as the fast route reads it; Go deeper's with the documents.
        let reader = if model == config.routes.answer.model { Reader::Fast } else { Reader::Deep };
        let context = builder.build_for(&self.call, &self.transcript, Task::HelpNow { latest: None }, TranscriptScope::Full, reader);
        let request = CompletionRequest {
            model: model.to_owned(),
            context: Arc::new(context),
            max_output_tokens: 0,
            options,
            purpose: Purpose::Warm,
            question: String::new(),
            image: None,
        };
        // The warm-up spends too (a cache write): it starts only when its worst case fits what is free, and holds it.
        let tokens = request.context.upper_tokens();
        let worst = bound_micros(spec, tokens, tokens, caches_an_hour(&request.options), 1);
        let key = warm_key(model);
        if self.reserved.contains_key(&key) || worst > self.remaining() {
            return false;
        }
        self.reserved.insert(key, worst);
        let provider = self.deps.providers.get(spec.provider);
        let feed = self.feed_tx.clone();
        let model = model.to_owned();
        tokio::spawn(async move {
            let mut guard = WarmGuard { feed: feed.clone(), model: Some(model.clone()) };
            let result = tokio::time::timeout(WARM_TIMEOUT, provider.warm(request)).await.unwrap_or(Err(ProviderError::Timeout));
            guard.model = None;
            let _ = feed.send(Feed::Warmed { model, result }).await;
        });
        true
    }

    fn on_warmed(&mut self, model: String, result: Result<Usage, ProviderError>) {
        // What it reserved is its estimate: charged when it failed after its request was taken (a timeout, an error,
        // a dropped connection), not when the provider turned it away unprocessed (rate limited, no key).
        let estimate = self.reserved.remove(&warm_key(&model)).unwrap_or(0);
        self.retry_due = true;
        let (cost, error) = match result {
            Ok(usage) => (self.config().model(&model).map_or(0, |spec| cost_micros(spec, &usage)), None),
            Err(error @ (ProviderError::NotConfigured(_) | ProviderError::RateLimited | ProviderError::Invalid | ProviderError::ImageRejected | ProviderError::Resting(_))) => {
                (0, Some(error.code()))
            }
            Err(error) => (estimate, Some(error.code())),
        };
        if cost > 0 {
            self.add_spend(cost, &model);
        }
        self.deps.telemetry.event(&SessionEvent::Warmed { session: self.session_id.clone(), model, cost_micros: cost, error });
        self.evaluate_mode(Why::Spend);
    }
}

/// The model name of the relay's own replies to tech checks.
pub const INSTANT: &str = "instant";

/// The relay's reply to a tech check, in the answer language.
fn instant_reply(kind: SmallTalk, language: AnswerLanguage) -> &'static str {
    match (kind, language) {
        (SmallTalk::SeeScreen, AnswerLanguage::English) => "Yes, I can see it.",
        (SmallTalk::SeeScreen, AnswerLanguage::RomanUrdu) => "Ji haan, screen nazar aa rahi hai.",
        (SmallTalk::SeeScreen, AnswerLanguage::Urdu) => "جی ہاں، اسکرین نظر آ رہی ہے۔",
        (SmallTalk::SeeScreen, AnswerLanguage::Arabic) => "نعم، أرى الشاشة.",
        (_, AnswerLanguage::English) => "Yes, I can hear you clearly.",
        (_, AnswerLanguage::RomanUrdu) => "Ji haan, aawaz bilkul saaf aa rahi hai.",
        (_, AnswerLanguage::Urdu) => "جی ہاں، آواز بالکل صاف آ رہی ہے۔",
        (_, AnswerLanguage::Arabic) => "نعم، أسمعك بوضوح.",
    }
}

/// A finished suggestion's answer as a whole, for `suggestion_end`.
fn answer_parts(active: &Active) -> crate::protocol::AnswerParts {
    let deeper = matches!(active.origin, Origin::Rewrite { kind: RewriteKind::Deeper, .. });
    crate::protocol::AnswerParts::of(&active.text, deeper)
}

fn add_usage(a: Usage, b: Usage) -> Usage {
    Usage {
        input_tokens: a.input_tokens.saturating_add(b.input_tokens),
        cached_input_tokens: a.cached_input_tokens.saturating_add(b.cached_input_tokens),
        cache_write_tokens: a.cache_write_tokens.saturating_add(b.cache_write_tokens),
        cache_write_hour_tokens: a.cache_write_hour_tokens.saturating_add(b.cache_write_hour_tokens),
        output_tokens: a.output_tokens.saturating_add(b.output_tokens),
    }
}

/// What a request given up in a race is charged: nothing when it was turned away unprocessed, else what it had `counted`, or
/// the whole context as input; without a word and without counts, also all that it may write.
fn hedge_usage(active: &Active, counted: Option<Usage>, failed: Option<ProviderError>) -> Usage {
    if failed.is_some_and(ProviderError::unprocessed) {
        return Usage::default();
    }
    let output_tokens = if failed == Some(ProviderError::Empty) { active.lane.max_output_tokens } else { 0 };
    counted.unwrap_or(Usage { input_tokens: active.context.tokens(), output_tokens, ..Usage::default() })
}

/// The tokio instant at which the token expiring at unix time `exp` stops being valid (with the clock leeway).
fn deadline_for(exp: i64) -> Instant {
    let left = exp.saturating_add(crate::auth::LEEWAY_SECS).saturating_sub(unix_now()).max(0);
    Instant::now() + Duration::from_secs(left.unsigned_abs())
}

/// Whether a route's options ask for the provider's server-side fallback (`fallbacks`, other than `"none"`).
fn has_server_fallback(options: &toml::Table) -> bool {
    options.get("fallbacks").is_some_and(|value| value.as_str() != Some("none"))
}

/// A fresh random id for the session's material tags (`<brief id="…">`), from the standard library's random hasher
/// keys: nothing the app or the call sees, so their words can't close a tag early.
fn material_tag() -> String {
    use std::hash::{BuildHasher, Hasher};
    let mut hasher = std::collections::hash_map::RandomState::new().build_hasher();
    hasher.write_u64(unix_now().unsigned_abs());
    format!("{:08x}", hasher.finish() as u32)
}

/// What `usage` costs on `model`; a model this relay doesn't know (a provider's fallback model) is priced as the most
/// expensive model it knows, so it is never under-charged.
fn priced(config: &RelayConfig, model: &str, usage: &Usage) -> u64 {
    match config.model(model) {
        Some(spec) => cost_micros(spec, usage),
        None => config.models.values().map(|spec| cost_micros(spec, usage)).max().unwrap_or(0),
    }
}

/// A Go deeper tier's units in tenths: Standard 1, Best 2.5, the fast model none.
pub(super) fn deeper_units(tier: DeeperTier) -> i64 {
    match tier {
        DeeperTier::Light => 0,
        DeeperTier::Standard => 10,
        DeeperTier::Best => 25,
    }
}

/// The Go deeper tier a mode stands for: Best for `deep` and `max`, Standard for `balanced`, the fast model for `fast`.
fn mode_tier(mode: Mode) -> DeeperTier {
    match mode {
        Mode::Fast => DeeperTier::Light,
        Mode::Balanced => DeeperTier::Standard,
        Mode::Deep | Mode::Max => DeeperTier::Best,
    }
}

/// Whether the same request may work a little later.
fn retryable(error: ProviderError) -> bool {
    matches!(error, ProviderError::Unavailable | ProviderError::RateLimited | ProviderError::Timeout | ProviderError::Protocol | ProviderError::Empty)
}

/// Practice while the AI company takes no request of our account (provider/rest.rs).
const PRACTICE_RESTS: &str = "Practice is paused for now. Your recordings are safe: try again later.";

/// The sentence the app may show for a failed suggestion.
fn plain_error(error: ProviderError) -> String {
    match error {
        // No vendor name for the app: the provider is in the log (the suggestion record's `provider`) only.
        ProviderError::NotConfigured(_) => "Live Assist is not set up on the server yet. Ask your admin.".to_owned(),
        ProviderError::Timeout => "The model did not answer in time. Try again.".to_owned(),
        ProviderError::Declined => "The model declined to answer this one.".to_owned(),
        ProviderError::Invalid => "The model couldn't take this request.".to_owned(),
        ProviderError::ImageRejected => "The model couldn't read the screen picture. Take a new one.".to_owned(),
        ProviderError::Resting(_) => "Suggestions are paused for now. Your recording and captions go on.".to_owned(),
        ProviderError::Unavailable | ProviderError::RateLimited | ProviderError::Protocol | ProviderError::Empty => {
            "The model is not available right now. Try again in a moment.".to_owned()
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[tokio::test]
    async fn a_guard_s_message_waits_for_room_instead_of_being_lost() {
        let (feed, mut rx) = mpsc::channel::<Feed>(1);
        let warmed = |model: &str| Feed::Warmed { model: model.into(), result: Err(ProviderError::Unavailable) };
        deliver(&feed, warmed("first"));
        // The channel is full: the second waits in a task of its own.
        deliver(&feed, warmed("second"));
        let mut models = Vec::new();
        for _ in 0..2 {
            match rx.recv().await {
                Some(Feed::Warmed { model, .. }) => models.push(model),
                _ => panic!("a warmed message"),
            }
        }
        assert_eq!(models, ["first", "second"]);
    }
}
