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
use crate::config::{RelayConfig, Shared, TranscriptScope};
use crate::context::{CallContext, Context, ContextBuilder, RewriteKind, Task, Transcript, TranscriptTurn};
use crate::domain::{AnswerLanguage, Channel, EffectiveMode, KeyWords, LanguageHelp, Mode, ProviderKind, Thinking};
use crate::background::{self, LineBuffer, TaskKind, TaskRun};
use crate::internal::{FactsReport, Report, ReportSink, SuggestionText, SummaryReport, UsageRecord};
use crate::pack::Pack;
use crate::protocol::{
    ClientMessage, ContextUpdate, EndStatus, ErrorMessage, Latency, ModeChanged, ModeReason, PROTOCOL_VERSION, Ready,
    ReadyLimits, ServerMessage, Skip, SuggestionEnd, SuggestionKind, SuggestionStart, ThinkingInfo, TokenChunk, TokenRefreshed,
    Fact, PracticeDone, PracticeQuestion, TurnMessage, UsageReport,
};
use crate::provider::{CompletionRequest, ProviderError, Providers, Purpose, StreamEvent, Usage};
use crate::registry::{Ledger, Registry};
use crate::plain::Plain;
use crate::skip::{GateEnd, SkipGate, is_skip};
use crate::telemetry::{Outcome, SessionEvent, SuggestionRecord, TelemetrySink, Trigger};
use crate::text::{SmallTalk, estimate_tokens, has_phrase, is_backchannel, looks_like_question, normalize, same_question, small_talk, upper_tokens, words};
use crate::time::{iso8601, ms, unix_now};

mod screen;

/// WebSocket close codes the relay uses.
pub mod close {
    pub const TOO_BIG: u16 = 1009;
    pub const SERVICE_RESTART: u16 = 1012;
    pub const TOKEN_EXPIRED: u16 = 4401;
    pub const WRONG_SESSION: u16 = 4403;
    pub const IDLE: u16 = 4408;
    pub const REPLACED: u16 = 4409;
}

/// The warm-up's key among the reservations.
const WARM_KEY: &str = "warm";
/// The longest a cache warm-up may take.
const WARM_TIMEOUT: Duration = Duration::from_secs(15);

/// Tries at one practice question before practice stops.
const PRACTICE_ATTEMPTS: u32 = 3;

/// A provider keeps a written prefix about this long after its last use.
const CACHE_TTL: Duration = Duration::from_secs(300);
/// After the first token, a stream that sends nothing for this long has failed.
const STALL_TIMEOUT: Duration = Duration::from_secs(10);
/// Suggestions kept for regenerate, shorter, formal and translate.
const HISTORY: usize = 20;
/// The card's rewrites (Regenerate, Shorter, Detailed…) one at a time and at least this far apart: pressed again sooner,
/// or while one is still being written, the press is answered `rate_limited` with `retry`.
const REWRITE_GAP: Duration = Duration::from_millis(1500);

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
}

struct Active {
    id: String,
    visibility: Visibility,
    origin: Origin,
    mode: Mode,
    model: String,
    provider: ProviderKind,
    /// The most tokens it may write (its kind's cap): the fallback gets the same.
    max_output_tokens: u32,
    fallback: Option<String>,
    fallback_used: bool,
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
}

impl Active {
    fn usage(&self) -> (Usage, bool) {
        match self.usage {
            Some(usage) => (usage, false),
            // Cancelled before the provider counted: everything as uncached input, the words so far as output.
            None => (
                Usage {
                    input_tokens: self.context.tokens(),
                    cached_input_tokens: 0,
                    cache_write_tokens: 0,
                    output_tokens: estimate_tokens(&self.text),
                },
                true,
            ),
        }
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
            let run = TaskRun { result: Err(ProviderError::Unavailable), abandoned: Vec::new() };
            deliver(&self.feed, Feed::Task { kind, run });
        }
    }
}

enum Item {
    Event(StreamEvent),
    Error(ProviderError),
    End,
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
            call: CallContext::default(),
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
        }
    }

    pub(crate) async fn run(mut self, mut control: mpsc::UnboundedReceiver<Control>) {
        loop {
            let token_deadline = self.token_deadline;
            let grace_deadline = self.grace_deadline;
            let assist_deadline = self.assist_deadline();
            tokio::select! {
                biased;
                message = control.recv() => match message {
                    Some(Control::Attach(connection)) => self.attach(*connection),
                    Some(Control::Shutdown) | None => {
                        self.shutdown();
                        break;
                    }
                },
                inbound = next_inbound(&mut self.conn) => match inbound {
                    Some(inbound) => self.on_message(inbound),
                    None => self.detach("closed"),
                },
                Some(feed) = self.feed_rx.recv() => self.on_feed(feed),
                () = sleep_until(token_deadline) => self.on_token_expired(),
                () = sleep_until(assist_deadline) => self.on_assist_time_up(),
                () = sleep_until(grace_deadline) => {
                    match self.registry.finish(&self.session_id, self.generation, &mut control) {
                        Some(Control::Attach(connection)) => self.attach(*connection),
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
            rewrites: crate::protocol::REWRITES.to_vec(),
            key_words: true,
        };
        self.emit(ServerMessage::Ready(ready));
        self.deps.telemetry.event(&SessionEvent::Attached { session: self.session_id.clone(), resumed });
    }

    /// Counts from a token's first arrival: a new token from now, a token seen before (a reconnect, or one used
    /// earlier) from where it first arrived. The caller has checked that it is not older than the newest one.
    fn take_token(&mut self, claims: Claims) {
        if claims.token_key() != self.ledger.token_key {
            let (spent, connected) = (self.spent, self.connected_time());
            self.ledger.switch_to(claims.token_key(), spent, connected);
        }
        self.claims = claims;
        self.token_deadline = Some(deadline_for(self.claims.exp));
        self.assist_used_up = self.time_left().is_zero();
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

    /// Assist time left on the current token.
    fn time_left(&self) -> Duration {
        let used = self.connected_time().saturating_sub(self.ledger.time_base);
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
        // No one is there to see a held question answered.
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
        if let Some(conn) = self.conn.take() {
            let _ = conn.out.try_send(Outbound::Close { code: close::SERVICE_RESTART, reason: "relay restarting" });
        }
        self.cancel_all();
    }

    fn end(&mut self) {
        self.cancel_all();
        self.deps.telemetry.event(&SessionEvent::Ended {
            session: self.session_id.clone(),
            suggestions: self.suggestions,
            spent_micros: self.spent,
        });
    }

    fn emit(&mut self, message: ServerMessage) {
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
            ClientMessage::ContextUpdate(update) => self.on_context(update),
            ClientMessage::TurnPartial(turn) => self.on_partial(turn, at),
            ClientMessage::TurnFinal(turn) => self.on_final(turn, at),
            ClientMessage::HelpNow(help) => self.on_help_now(help.turn_id, at),
            ClientMessage::Regenerate(rewrite) => self.on_rewrite(RewriteKind::Regenerate, rewrite.suggestion_id, at),
            ClientMessage::Shorter(rewrite) => self.on_rewrite(RewriteKind::Shorter, rewrite.suggestion_id, at),
            ClientMessage::Formal(rewrite) => self.on_rewrite(RewriteKind::Formal, rewrite.suggestion_id, at),
            ClientMessage::Detailed(rewrite) => self.on_rewrite(RewriteKind::Detailed, rewrite.suggestion_id, at),
            ClientMessage::Humanize(rewrite) => self.on_rewrite(RewriteKind::Humanize, rewrite.suggestion_id, at),
            ClientMessage::Deeper(rewrite) => self.on_rewrite(RewriteKind::Deeper, rewrite.suggestion_id, at),
            ClientMessage::Simpler(rewrite) => self.on_rewrite(RewriteKind::Simpler, rewrite.suggestion_id, at),
            ClientMessage::Translate(translate) => {
                self.on_rewrite(RewriteKind::Translate(translate.language), translate.suggestion_id, at);
            }
            ClientMessage::Cancel(cancel) => self.on_cancel(cancel.suggestion_id),
            ClientMessage::TokenRefresh(refresh) => self.on_token_refresh(&refresh.token),
            ClientMessage::PracticeNext(_) => self.on_practice_next(),
            ClientMessage::ScreenHelp(request) => self.on_screen_help(request, at),
        }
        self.replying_to = None;
    }

    fn on_context(&mut self, update: ContextUpdate) {
        let mut fixed_changed = false;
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
            self.call.memory = memory.0;
            fixed_changed = true;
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
            if let Some(assist) = settings.assist {
                self.set_paused(assist == crate::domain::AssistState::Paused);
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
            return;
        }
        // A newer line from the other side, a question or not: a held question's moment has passed.
        self.pending = None;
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
            None => self.start(Origin::Final { turn_id: turn.turn_id, text }, at, replaces),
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
        self.history.push_back(Finished { id, turn_id: Some(turn_id), question, text });
        while self.history.len() > HISTORY {
            self.history.pop_front();
        }
    }

    fn on_help_now(&mut self, turn_id: Option<String>, at: Instant) {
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

    fn on_cancel(&mut self, suggestion_id: Option<String>) {
        self.screen_cancel(suggestion_id.as_deref());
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

    fn start(&mut self, origin: Origin, t0: Instant, replaces: Option<String>) {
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
        // One answer on the card at a time.
        for id in self.shown_ids() {
            self.finish_shown(&id, Finish::Superseded);
        }
        let config = self.config();
        let pack = self.deps.pack.get();
        let builder = ContextBuilder { pack: &pack, config: &config.context };
        // A hard gate on the budget actually free (background calls and other suggestions in flight held back): this
        // suggestion's worst case must fit. If the mode's doesn't, a cheaper allowed mode takes this one suggestion,
        // without mode_changed (it passes as the reservations are released); if none fits, it is refused for now.
        let cheaper = allowed_modes(&config, &self.claims).into_iter().filter(|m| *m < mode);
        let mut chosen = None;
        // Each mode's models in turn; Go deeper tries its stronger model first, then the mode's own when the budget
        // free doesn't cover the stronger one.
        let mut tries: Vec<(Mode, String, Option<String>)> = Vec::new();
        for candidate in std::iter::once(mode).chain(cheaper) {
            let plan = config.modes.get(candidate);
            let own = (plan.primary.clone(), plan.fallback.clone().filter(|model| self.model_allowed(model)));
            if let Origin::Rewrite { kind: RewriteKind::Deeper, .. } = origin {
                let deeper = self.deeper_models(candidate);
                if deeper.0 != own.0 {
                    tries.push((candidate, deeper.0, deeper.1));
                }
            }
            tries.push((candidate, own.0, own.1));
        }
        for (candidate, primary, fallback) in tries {
            let plan = config.modes.get(candidate);
            if !self.model_allowed(&primary) {
                continue;
            }
            let context = Arc::new(builder.build(&self.call, &self.transcript, origin.task(), plan.transcript));
            let upgrade = plan.upgrade.clone().filter(|model| {
                matches!(origin, Origin::Speculative { .. } | Origin::Final { .. } | Origin::HelpNow { .. })
                    && self.model_allowed(model)
                    && self.is_hard(origin.question())
            });
            let output = self.answer_tokens(&origin);
            let base = self.worst_case(&primary, fallback.as_deref(), &context, output);
            let with_upgrade = base.saturating_add(upgrade.as_deref().map_or(0, |model| self.worst_case(model, None, &context, output)));
            let free = self.remaining();
            if with_upgrade <= free {
                chosen = Some((candidate, primary, context, upgrade, fallback));
                break;
            }
            if base <= free {
                // No room for the upgrade beside the draft: the draft alone, in this mode.
                chosen = Some((candidate, primary, context, None, fallback));
                break;
            }
        }
        let Some((mode, primary, context, upgrade, fallback)) = chosen else {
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
        self.emit(ServerMessage::SuggestionStart(SuggestionStart {
            suggestion_id: id.clone(),
            turn_id: origin.turn_id().map(str::to_owned),
            kind: origin.kind(),
            mode,
            model: primary.clone(),
            speculative: matches!(origin, Origin::Speculative { .. }),
            draft: upgrade.is_some(),
            replaces,
        }));
        if let Origin::Speculative { turn_id, text } = &origin {
            self.spec = Some(Speculation { turn_id: turn_id.clone(), text: text.clone(), started: t0, suggestion_id: id.clone() });
        }
        if let Origin::Speculative { turn_id, text } | Origin::Final { turn_id, text } = &origin {
            self.last_answered = Some((text.clone(), t0, turn_id.clone(), id.clone()));
        }
        let upgrade_id = upgrade.as_ref().map(|_| self.next_id());
        self.launch(id.clone(), Visibility::Shown, origin.clone(), mode, primary, fallback, context.clone(), t0, upgrade_id.clone());
        if let (Some(model), Some(upgrade_id)) = (upgrade, upgrade_id) {
            self.suggestions += 1;
            self.launch(upgrade_id, Visibility::Upgrade, origin, mode, model, None, context, t0, Some(id));
        }
    }

    /// Go deeper's model and its fallback in `mode`: a stronger model where the plan allows (the Deep mode's model when
    /// the token allows Deep, else this mode's upgrade model), the mode's own model in Deep and Max; the mode's model
    /// is then the fallback. Without a stronger model, the mode's model and its fallback, with more room to write.
    fn deeper_models(&self, mode: Mode) -> (String, Option<String>) {
        let config = self.config();
        let plan = config.modes.get(mode);
        let deep_allowed = allowed_modes(&config, &self.claims).contains(&Mode::Deep);
        let stronger = if mode >= Mode::Deep {
            None
        } else {
            [deep_allowed.then(|| config.modes.get(Mode::Deep).primary.clone()), plan.upgrade.clone()]
                .into_iter()
                .flatten()
                .find(|model| model != &plan.primary && self.model_allowed(model))
        };
        match stronger {
            Some(model) => (model, Some(plan.primary.clone()).filter(|m| self.model_allowed(m))),
            None => (plan.primary.clone(), plan.fallback.clone().filter(|m| self.model_allowed(m))),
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
    ) {
        let config = self.config();
        let provider = config.model(&model).map_or(ProviderKind::Anthropic, |spec| spec.provider);
        let max_output_tokens = self.answer_tokens(&origin);
        // Held back from the budget until the suggestion is charged (charge() releases it).
        let worst = self.worst_case(&model, fallback.as_deref(), &context, max_output_tokens);
        self.reserved.insert(id.clone(), worst);
        let task = self.spawn_attempt(&id, 1, &model, &context, max_output_tokens, &origin);
        let active = Active {
            id: id.clone(),
            visibility,
            origin,
            mode,
            model,
            provider,
            max_output_tokens,
            fallback,
            fallback_used: false,
            attempt: 1,
            t0,
            requested_at: Instant::now(),
            provider_first_token_at: None,
            provider_last_token_at: None,
            held: false,
            first_sent_at: None,
            gate: SkipGate::default(),
            plain: context.plain.then(Plain::new),
            text: String::new(),
            usage: None,
            context,
            task,
            linked,
            abandoned: None,
        };
        self.active.insert(id, active);
    }

    /// Streams one attempt in its own task. Aborting the task drops the provider stream, which cancels the request.
    /// Every live answer runs the model's plain options: no extended thinking, no reasoning beyond the model's least.
    fn spawn_attempt(&self, id: &str, attempt: u32, model: &str, context: &Arc<Context>, max_output_tokens: u32, origin: &Origin) -> JoinHandle<()> {
        let config = self.config();
        let spec = config.model(model);
        let provider = self.deps.providers.get(spec.map_or(ProviderKind::Anthropic, |s| s.provider));
        let first_token_timeout = self.first_token_timeout(model);
        let request = CompletionRequest {
            model: model.to_owned(),
            context: context.clone(),
            max_output_tokens,
            options: spec.map(|s| s.options.clone()).unwrap_or_default(),
            purpose: origin.purpose(),
            question: origin.question().to_owned(),
            image: None,
        };
        let feed = self.feed_tx.clone();
        let id = id.to_owned();
        tokio::spawn(async move {
            use futures_util::StreamExt;
            // A panic (or an abort) ends the attempt with an error item, so the suggestion and its reservation are
            // never left hanging; for an attempt the session gave up, the item is ignored.
            let mut guard = AttemptGuard { feed: feed.clone(), id: Some(id.clone()), attempt };
            let mut stream = provider.stream(request);
            let mut waiting_for_text = true;
            loop {
                let wait = if waiting_for_text { first_token_timeout } else { STALL_TIMEOUT };
                let next = tokio::time::timeout(wait, stream.next()).await;
                let at = Instant::now();
                let item = match next {
                    Err(_) => Item::Error(ProviderError::Timeout),
                    Ok(None) => Item::End,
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
                    Item::Error(error) => self.on_attempt_error(&id, error),
                    Item::End => self.on_attempt_end(&id),
                }
            }
        }
    }

    /// Whether a model's words wait for the end of its answer before any is shown (`hold_until_complete`): a model
    /// with safety classifiers can end in a refusal after streaming words, and a refusal is never shown.
    fn holds_text(&self, model: &str) -> bool {
        self.config().model(model).is_some_and(|spec| spec.hold_until_complete)
    }

    fn on_text(&mut self, id: &str, at: Instant, text: &str) {
        let holds = self.active.get(id).is_some_and(|active| self.holds_text(&active.model));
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
        let Some(release) = active.gate.feed(text) else {
            return;
        };
        self.send_text(id, release);
    }

    /// Sends the next words to the app: with the key-word marks only to an app that asked for them.
    fn send_text(&mut self, id: &str, text: String) {
        let text = self.for_app(text);
        if text.is_empty() {
            return;
        }
        self.emit(ServerMessage::Token(TokenChunk { suggestion_id: id.to_owned(), text }));
        if let Some(active) = self.active.get_mut(id) {
            active.first_sent_at.get_or_insert_with(Instant::now);
        }
    }

    fn on_attempt_error(&mut self, id: &str, error: ProviderError) {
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
            let abandoned = match error {
                ProviderError::NotConfigured(_) | ProviderError::RateLimited | ProviderError::Invalid | ProviderError::ImageRejected => None,
                _ => {
                    let (usage, _) = active.usage();
                    Some((usage, config.model(&active.model).map_or(0, |spec| cost_micros(spec, &usage))))
                }
            };
            let attempt = active.attempt + 1;
            // The fallback writes within the same cap, as held back for it.
            let task = self.spawn_attempt(id, attempt, &fallback, &active.context, active.max_output_tokens, &active.origin);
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
                    active.plain = Some(Plain::new());
                }
                active.usage = None;
                active.provider_first_token_at = None;
                active.provider_last_token_at = None;
                active.held = false;
                if let Some((usage, cost)) = abandoned {
                    let (before, before_cost) = active.abandoned.unwrap_or_default();
                    active.abandoned = Some((add_usage(before, usage), before_cost.saturating_add(cost)));
                }
            }
            if let Some((_, cost)) = abandoned {
                let model = self.active.get(id).map(|a| a.model.clone()).unwrap_or_default();
                self.add_spend(cost, &model);
            }
            return;
        }
        if active.visibility == Visibility::Shown
            && let Some(fallback) = active.fallback.clone()
        {
            // Words already reached the card: the fallback model answers again as a new suggestion in its place.
            self.replace_on_fallback(id, fallback);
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
        let (origin, mode, context, t0) = (active.origin.clone(), active.mode, active.context.clone(), active.t0);
        self.finish_shown(id, Finish::Superseded);
        let new_id = self.next_id();
        self.suggestions += 1;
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
        self.launch(new_id.clone(), Visibility::Shown, origin, mode, fallback, None, context, t0, upgrade.clone());
        if let Some(upgrade) = upgrade.and_then(|upgrade| self.active.get_mut(&upgrade)) {
            upgrade.linked = Some(new_id.clone());
        }
        if let Some(active) = self.active.get_mut(&new_id) {
            active.fallback_used = true;
        }
    }

    fn on_attempt_end(&mut self, id: &str) {
        let holds = self.active.get(id).is_some_and(|active| self.holds_text(&active.model));
        let Some(active) = self.active.get_mut(id) else {
            return;
        };
        // The words the plain filter still held (the start of a last line).
        let rest = active.plain.as_mut().map(Plain::finish).unwrap_or_default();
        if !rest.is_empty() {
            active.text.push_str(&rest);
            if active.visibility == Visibility::Shown
                && !holds
                && let Some(release) = active.gate.feed(&rest)
            {
                self.send_text(id, release);
            }
        }
        let Some(active) = self.active.get_mut(id) else {
            return;
        };
        if active.visibility == Visibility::Upgrade {
            self.finish_upgrade(id, None);
            return;
        }
        let model = active.model.clone();
        if self.holds_text(&model) {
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

    /// The most tokens an answer may write: its kind's cap (`[answers]`), with room for the language-help line on an
    /// answer or help now (the rewrites have no such line; Explain in Urdu is its own cap).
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
                let message = ErrorMessage::new(error.code(), plain_error(error)).for_suggestion(&active.id);
                self.emit(ServerMessage::Error(if retryable(error) { message.retry() } else { message }));
                (Outcome::Error, Some(error.code()))
            }
        };
        if outcome == Outcome::Done {
            self.report_text(&active, None);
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

    /// An upgrade finished (or failed): it replaces its draft if I have not started speaking.
    fn finish_upgrade(&mut self, id: &str, error: Option<ProviderError>) {
        let Some(upgrade) = self.active.remove(id) else {
            return;
        };
        upgrade.task.abort();
        let now = Instant::now();
        let report = self.charge(&upgrade);
        let draft = upgrade.linked.clone().unwrap_or_default();
        let draft_on_card = self.active.contains_key(&draft) || self.history.iter().any(|h| h.id == draft);
        let i_spoke = self.last_me_speech.is_some_and(|at| at > upgrade.t0);
        if error.is_some() || is_skip(&upgrade.text) || upgrade.text.trim().is_empty() || i_spoke || !draft_on_card {
            let outcome = if error.is_some() { Outcome::Error } else { Outcome::Discarded };
            self.record(&upgrade, outcome, upgrade.latency(now), report, error.map(ProviderError::code));
            self.evaluate_mode(Why::Spend);
            return;
        }
        if self.active.contains_key(&draft) {
            self.finish_shown(&draft, Finish::Superseded);
        }
        self.emit(ServerMessage::SuggestionStart(SuggestionStart {
            suggestion_id: upgrade.id.clone(),
            turn_id: upgrade.origin.turn_id().map(str::to_owned),
            kind: SuggestionKind::Upgrade,
            mode: upgrade.mode,
            model: upgrade.model.clone(),
            speculative: false,
            draft: false,
            replaces: Some(draft),
        }));
        let whole = self.for_app(upgrade.text.clone());
        self.emit(ServerMessage::Token(TokenChunk { suggestion_id: upgrade.id.clone(), text: whole }));
        let mut shown = upgrade;
        shown.first_sent_at = Some(Instant::now());
        let latency = shown.latency(now);
        self.emit(ServerMessage::SuggestionEnd(SuggestionEnd {
            suggestion_id: shown.id.clone(),
            status: EndStatus::Done,
            model: shown.model.clone(),
            latency,
            usage: report,
            answer: Some(Box::new(answer_parts(&shown))),
        }));
        self.remember(&shown);
        self.report_text(&shown, shown.linked.clone());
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
            deeper: false,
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
        let plan = config.modes.get(mode);
        // The longest automatic answer (an answer to Them's words, with its language line).
        let output = self.answer_tokens(&Origin::HelpNow { turn_id: None, question: String::new() });
        // Upper bounds throughout, as the gate counts them (`text::upper_tokens`).
        let fixed = fixed.upper;
        let ledger: u32 =
            self.call.facts.iter().map(|f| upper_tokens(&f.text) + 2).sum::<u32>() + upper_tokens(&self.call.summary);
        let tokens = fixed + ledger + self.transcript.upper_tokens(plan.transcript) + QUESTION_TOKENS * 2;
        // The cacheable part as the context places its breakpoints (`Context::upper_cacheable_tokens`).
        let cacheable = match plan.transcript {
            TranscriptScope::Recent => fixed,
            TranscriptScope::Full => fixed + ledger + self.transcript.upper_full_block_tokens(),
        };
        std::iter::once(plan.primary.as_str())
            .chain(plan.fallback.as_deref())
            .map(|m| config.model(m).map_or(u64::MAX / 16, |spec| bound_micros(spec, tokens, cacheable, output)))
            .fold(0u64, u64::saturating_add)
    }

    /// A model's worst case for a context: no cache, the longest answer; with its fallback, both (both can bill).
    fn worst_case(&self, model: &str, fallback: Option<&str>, context: &Context, max_output_tokens: u32) -> u64 {
        let config = self.config();
        std::iter::once(model)
            .chain(fallback)
            .map(|m| config.model(m).map_or(u64::MAX / 16, |spec| worst_micros(spec, context, max_output_tokens)))
            .fold(0u64, u64::saturating_add)
    }

    fn charge(&mut self, active: &Active) -> UsageReport {
        self.reserved.remove(&active.id);
        self.retry_due = true;
        let (usage, estimated) = active.usage();
        let cost = self.config().model(&active.model).map_or(0, |spec| cost_micros(spec, &usage));
        self.add_spend(cost, &active.model);
        // Abandoned attempts were charged when they were given up; the report counts them too.
        let (usage, cost, estimated) = match active.abandoned {
            Some((before, before_cost)) => (add_usage(before, usage), cost.saturating_add(before_cost), true),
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
        let context = builder.build(&self.call, &empty, Task::HelpNow { latest: None }, TranscriptScope::Recent);
        let tokens = context.cacheable_tokens();
        let fixed = Fixed { tokens, upper: context.upper_cacheable_tokens() };
        self.fixed = Some(fixed);
        fixed
    }

    fn estimate(&self, mode: Mode, fixed: u32) -> u64 {
        let config = self.config();
        let plan = config.modes.get(mode);
        let ledger: u32 = self.call.facts.iter().map(|f| estimate_tokens(&f.text) + 2).sum::<u32>() + estimate_tokens(&self.call.summary);
        let tokens = fixed + ledger + self.transcript.tokens(plan.transcript) + QUESTION_TOKENS;
        let cacheable = match plan.transcript {
            TranscriptScope::Recent => fixed,
            TranscriptScope::Full => fixed + ledger + self.transcript.full_block_tokens(),
        };
        let output = config.budget.expected_output_tokens;
        let one = |model: &str| -> u64 {
            let Some(spec) = config.model(model) else {
                return u64::MAX / 16;
            };
            let warm = self.model_used_at.get(model).is_some_and(|at| at.elapsed() < CACHE_TTL);
            estimate_micros(spec, tokens, cacheable, warm, output)
        };
        let mut micros = one(&plan.primary);
        if let Some(upgrade) = &plan.upgrade
            && self.model_allowed(upgrade)
        {
            // Only hard questions go to the upgrade model.
            micros = micros.saturating_add((one(upgrade) as f64 * config.budget.upgrade_share).ceil() as u64);
        }
        micros
    }

    fn compute_mode(&mut self) -> (EffectiveMode, Option<Cause>) {
        if self.assist_used_up {
            return (EffectiveMode::CaptionsOnly, None);
        }
        let fixed = self.fixed();
        let config = self.config();
        let allowed = allowed_modes(&config, &self.claims);
        let reserve = config.budget.reserve_suggestions;
        let (mode, cause) = choose_mode(
            self.requested,
            &allowed,
            self.budget_left(),
            reserve,
            |mode| self.estimate(mode, fixed.tokens),
            |mode| self.mode_worst(mode, fixed),
        );
        (mode, Some(cause))
    }

    fn evaluate_mode(&mut self, why: Why) {
        let (next, cause) = self.compute_mode();
        let previous = self.effective;
        if next == previous {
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
        self.effective = next;
        self.budget_limited = matches!(reason, ModeReason::Budget);
        self.emit(ServerMessage::ModeChanged(ModeChanged { from: previous, to: next, reason }));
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

    /// When the token's assist time runs out (assist time is wall-clock time with the relay connected).
    fn assist_deadline(&self) -> Option<Instant> {
        if self.assist_used_up || self.connected_since.is_none() {
            return None;
        }
        Some(Instant::now() + self.time_left())
    }

    fn on_assist_time_up(&mut self) {
        self.assist_used_up = true;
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
            .map(|spec| worst_micros(spec, &context, max_output_tokens))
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
        let total = config.practice.questions;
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
        let lines: Vec<String> = self.transcript.latest().iter().map(TranscriptTurn::line).collect();
        let context = background::practice_context(&self.call, &self.practice_asked, &lines, index, total);
        let question_id = format!("pq-{}", self.next_id());
        if self.background_models().is_empty() {
            self.error(ErrorMessage::new("provider_not_configured", plain_error(ProviderError::NotConfigured(ProviderKind::Anthropic))));
            return;
        }
        self.practice_busy = self.spawn_task(TaskKind::PracticeQuestion { question_id, index }, context, index.to_string(), config.practice.max_output_tokens);
        if !self.practice_busy {
            self.error(ErrorMessage::new("budget_exhausted", "Practice is off: this session's allowance is used up."));
        }
    }

    fn on_task(&mut self, kind: TaskKind, run: TaskRun) {
        self.reserved.remove(kind.id());
        self.retry_due = true;
        match &kind {
            TaskKind::PracticeQuestion { .. } => self.practice_busy = false,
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
        let outcome = match run.result {
            Ok(outcome) => outcome,
            Err(error) => {
                if let Some((model, provider, _)) = run.abandoned.last() {
                    self.record_task(&kind, model, *provider, true, "error", abandoned_usage, abandoned_cost, true);
                }
                self.deps.telemetry.event(&SessionEvent::Background {
                    session: self.session_id.clone(),
                    task: kind.trigger(),
                    model: String::new(),
                    cost_micros: abandoned_cost,
                    error: Some(error.code()),
                });
                if let TaskKind::PracticeQuestion { .. } = kind {
                    self.practice_failed(ErrorMessage::new(error.code(), plain_error(error)), retryable(error));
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
            TaskKind::PracticeQuestion { question_id, index } => {
                let Some(question) = background::clean_question(&outcome.text) else {
                    self.practice_failed(ErrorMessage::new("provider_unavailable", plain_error(ProviderError::Protocol)), true);
                    return;
                };
                self.practice_failures = 0;
                let turn_id = format!("q-{index}");
                self.emit(ServerMessage::PracticeQuestion(PracticeQuestion {
                    question_id,
                    turn_id: turn_id.clone(),
                    index,
                    total: self.config().practice.questions,
                    text: question.clone(),
                }));
                self.practice_asked.push(question.clone());
                let turn = TranscriptTurn { turn_id: turn_id.clone(), channel: Channel::Other, text: question.clone(), start_ms: None };
                self.background_line(turn.line());
                self.transcript.push(turn);
                // A hint for the question, as for any question, unless I paused suggestions.
                if self.suggestions_on() {
                    self.start(Origin::Final { turn_id, text: question }, Instant::now(), None);
                }
            }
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
            kind: suggestion_kind,
            trigger: kind.trigger(),
            deeper: false,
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

    /// After the context changes, writes the provider cache for the new fixed part (at most once a minute).
    fn warm(&mut self) {
        let Some(mode) = self.effective.mode() else {
            return;
        };
        if self.conn.is_none() {
            return;
        }
        let config = self.config();
        let interval = Duration::from_secs(config.session.warm_min_interval_secs);
        if self.last_warm.is_some_and(|at| at.elapsed() < interval) {
            return;
        }
        let pack = self.deps.pack.get();
        let plan = config.modes.get(mode);
        let model = plan.primary.clone();
        let Some(spec) = config.model(&model).filter(|_| self.model_allowed(&model)) else {
            return;
        };
        let builder = ContextBuilder { pack: &pack, config: &config.context };
        let context = builder.build(&self.call, &self.transcript, Task::HelpNow { latest: None }, plan.transcript);
        let request = CompletionRequest {
            model: model.clone(),
            context: Arc::new(context),
            max_output_tokens: 0,
            options: spec.options.clone(),
            purpose: Purpose::Warm,
            question: String::new(),
            image: None,
        };
        // The warm-up spends too (a cache write): it starts only when its worst case fits what is free, and holds it.
        let tokens = request.context.upper_tokens();
        let worst = bound_micros(spec, tokens, tokens, 1);
        if self.reserved.contains_key(WARM_KEY) || worst > self.remaining() {
            return;
        }
        self.reserved.insert(WARM_KEY.to_owned(), worst);
        let provider = self.deps.providers.get(spec.provider);
        let feed = self.feed_tx.clone();
        self.last_warm = Some(Instant::now());
        tokio::spawn(async move {
            let mut guard = WarmGuard { feed: feed.clone(), model: Some(model.clone()) };
            let result = tokio::time::timeout(WARM_TIMEOUT, provider.warm(request)).await.unwrap_or(Err(ProviderError::Timeout));
            guard.model = None;
            let _ = feed.send(Feed::Warmed { model, result }).await;
        });
    }

    fn on_warmed(&mut self, model: String, result: Result<Usage, ProviderError>) {
        // What it reserved is its estimate: charged when it failed after its request was taken (a timeout, an error,
        // a dropped connection), not when the provider turned it away unprocessed (rate limited, no key).
        let estimate = self.reserved.remove(WARM_KEY).unwrap_or(0);
        self.retry_due = true;
        let (cost, error) = match result {
            Ok(usage) => (self.config().model(&model).map_or(0, |spec| cost_micros(spec, &usage)), None),
            Err(error @ (ProviderError::NotConfigured(_) | ProviderError::RateLimited | ProviderError::Invalid | ProviderError::ImageRejected)) => {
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
        output_tokens: a.output_tokens.saturating_add(b.output_tokens),
    }
}

/// The tokio instant at which the token expiring at unix time `exp` stops being valid (with the clock leeway).
fn deadline_for(exp: i64) -> Instant {
    let left = exp.saturating_add(crate::auth::LEEWAY_SECS).saturating_sub(unix_now()).max(0);
    Instant::now() + Duration::from_secs(left.unsigned_abs())
}

/// Whether the same request may work a little later.
fn retryable(error: ProviderError) -> bool {
    matches!(error, ProviderError::Unavailable | ProviderError::RateLimited | ProviderError::Timeout | ProviderError::Protocol)
}

/// The sentence the app may show for a failed suggestion.
fn plain_error(error: ProviderError) -> String {
    match error {
        // No vendor name for the app: the provider is in the log (the suggestion record's `provider`) only.
        ProviderError::NotConfigured(_) => "Live Assist is not set up on the server yet. Ask your admin.".to_owned(),
        ProviderError::Timeout => "The model did not answer in time. Try again.".to_owned(),
        ProviderError::Declined => "The model declined to answer this one.".to_owned(),
        ProviderError::Invalid => "The model couldn't take this request.".to_owned(),
        ProviderError::ImageRejected => "The model couldn't read the screen picture. Take a new one.".to_owned(),
        ProviderError::Unavailable | ProviderError::RateLimited | ProviderError::Protocol => {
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
