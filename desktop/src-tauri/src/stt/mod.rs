//! Live captions controller: mints a token from the server (never holds provider keys), opens one provider
//! session per channel, and fans caption events out to the overlay and main window. Every run (sockets opened
//! together, closed by stop, pause or the end of the recording) is reported once to `usage.json` (A5.4), naming its
//! token's grant, and checkpointed while it streams so a crash costs what it streamed (API 2.0.0-bx). A run hands over
//! to the next one before its grant runs out, unseen (API 2.0.0-by, `handover`).

pub mod captions;
pub mod catch_up;
pub mod ear_clock;
pub mod handover;
pub mod heard;
pub mod kept;
pub mod latency;
pub mod one_stream;
pub mod practice_mic;
pub mod protocol;
pub mod resume;
pub mod seam;
pub mod shared;
pub mod sounds;
pub mod stream;
pub mod terms;

/// The parts of the first ear that need nothing of this computer.
pub use madad_ear::{cut, echo};

use std::sync::atomic::{AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant, SystemTime, UNIX_EPOCH};

use tauri::{AppHandle, Manager};
use tokio::sync::Notify;
use tokio::sync::mpsc::UnboundedSender;
use tokio::sync::watch;

use crate::audio::live_feed::LiveSink;
use crate::audio::types::Channel;
use crate::dictation::waiting::{server_heard, Waiting};
use crate::error::{AppError, AppResult};
use crate::net::models::UsageReport;
use crate::net::uploader::{UsageSink, UsageStep};
use captions::{CaptionEvent, CaptionHub, FinalTurn, Heard};
use protocol::SttEvent;
use stream::SessionUsage;

pub fn now_ms() -> u64 {
    SystemTime::now().duration_since(UNIX_EPOCH).map(|d| d.as_millis() as u64).unwrap_or(0)
}

/// Shown (caption status and `app:error`) when the server refuses tokens for the month (docs/API.md).
pub const BUDGET_REACHED: &str = "Monthly limit reached — raise it in Settings";
/// `409 session_not_recording`: the open session is no longer recording or older than 4 hours.
pub const CAPTIONS_TOO_LONG: &str = "Live captions stopped: this recording is too long for captions. Recording continues.";
/// The server's caption engine is off (its token's mode `off`).
pub const CAPTIONS_OFF_IN_ADMIN: &str = "Live captions are turned off in admin Settings.";
/// Network trouble or a provider outage while starting captions.
pub const CAPTIONS_UNAVAILABLE: &str = "Live captions are unavailable right now. Recording continues.";
/// Someone else signed in while a speech token was asked for: the token is the account's before, and its run never
/// starts (the stream tries again as after a lost connection; dictation says this).
pub const ACCOUNT_CHANGED: &str = "You signed in as someone else while this started. Try again.";

fn is_transient(e: &AppError) -> bool {
    match e {
        AppError::Network(_) => true,
        AppError::Server { status, .. } => *status == 408 || *status == 429 || *status >= 500,
        _ => false,
    }
}

/// The message a failed token (or open session) request shows (pure). `budget_exceeded` reads the same for every
/// use case; for live captions a too-long session, a lost session and transient failures get their own copy,
/// because the recording itself always continues.
pub fn token_error(use_case: &str, e: AppError) -> AppError {
    let captions = use_case == "live_captions";
    match e.code() {
        Some("budget_exceeded") => AppError::msg(BUDGET_REACHED),
        Some("session_not_recording") if captions => AppError::msg(CAPTIONS_TOO_LONG),
        Some("session_not_found") if captions => AppError::msg(CAPTIONS_UNAVAILABLE),
        _ if captions && is_transient(&e) => AppError::msg(CAPTIONS_UNAVAILABLE),
        _ => e,
    }
}

/// The usage report of one run (pure): `streamed_ms` is the longest socket (provider seconds × 1000 when known,
/// else the measured open time), `channels` the sockets that were opened. A run none of whose sockets opened (the
/// connect failed, or it ended first) reports 0 ms on its channels, so the server closes its grant at nothing instead
/// of counting it at its full length (API 2.0.0-bf). Every report names the run's token's grant, `grant_id` (API
/// 2.0.0-bx; none from a server that keeps none), and keeps the run's `report_id`, its checkpoints' too. `None` with no
/// grant: no provider, or no socket asked for.
pub fn usage_report(report_id: &str, use_case: &str, provider: &str, session_id: Option<String>, grant_id: Option<String>, sockets: &[SessionUsage], ended_at: &str) -> Option<UsageReport> {
    if sockets.is_empty() || provider.is_empty() {
        return None;
    }
    let opened: Vec<&SessionUsage> = sockets.iter().filter(|s| s.opened()).collect();
    const MAX_STREAMED_MS: u64 = 86_400_000; // docs/API.md: 0-86 400 000 per channel
    let streamed_ms = opened.iter().map(|s| s.streamed_ms()).max().unwrap_or(0).min(MAX_STREAMED_MS);
    let channels = if opened.is_empty() { sockets.len() } else { opened.len() };
    Some(UsageReport {
        report_id: report_id.to_string(),
        use_case: use_case.to_string(),
        provider: provider.to_string(),
        session_id,
        streamed_ms,
        channels: channels.clamp(1, 2) as u8,
        ended_at: ended_at.to_string(),
        grant_id,
    })
}

/// The 0 ms report of a grant no socket will use (pure apart from its new `report_id`): on its channels (one, when none
/// of them was asked for), naming its grant (API 2.0.0-bx), so the server closes it at nothing.
fn unopened_report(use_case: &str, session_id: Option<String>, granted: &Granted, ended_at: &str) -> Option<UsageReport> {
    let sockets = vec![SessionUsage::default(); granted.grants.len().max(1)];
    let provider = granted.provider.clone().unwrap_or_default();
    usage_report(&uuid::Uuid::new_v4().to_string(), use_case, &provider, session_id, granted.grant_id.clone(), &sockets, ended_at)
}

/// Queues the 0 ms report of a grant no socket will use (a run that ended while its token came), so the server closes
/// it at nothing; it is the account's its token was asked for as ([`Granted::sign_in`]), held when another is signed in.
fn unopened(app: &AppHandle, use_case: &str, session_id: Option<String>, granted: &Granted) {
    if let Some(report) = unopened_report(use_case, session_id, granted, &chrono::Utc::now().to_rfc3339())
        && let Err(e) = crate::actions::queue_usage_report(app, report, &granted.sign_in)
    {
        eprintln!("[echoledger] usage report not queued: {e}");
    }
}

/// Sockets of one run and what they reported so far. Its checkpoints and its final report have one `report_id` and name
/// its token's grant (API 2.0.0-bx): one token is one grant, whatever its channels. They are the account's its token was
/// granted to, whoever is signed in when they are sent.
struct RunUsage {
    report_id: String,
    use_case: String,
    provider: String,
    session_id: Option<String>,
    grant_id: Option<String>,
    /// The sign-in its token was asked for in.
    sign_in: crate::owner::SignIn,
    /// Each socket's clock (set when it opened) and, once it ended, what it used.
    sockets: Vec<(Arc<stream::OpenClock>, Option<SessionUsage>)>,
    /// Told when the last socket ended: its checkpoints stop.
    ended: Arc<Notify>,
}

impl RunUsage {
    fn new(use_case: String, session_id: Option<String>, provider: String, grant_id: Option<String>, sign_in: crate::owner::SignIn, sockets: usize) -> Self {
        Self {
            report_id: uuid::Uuid::new_v4().to_string(),
            use_case,
            provider,
            session_id,
            grant_id,
            sign_in,
            sockets: (0..sockets).map(|_| (Arc::new(stream::OpenClock::default()), None)).collect(),
            ended: Arc::new(Notify::new()),
        }
    }

    /// With the clocks its sockets set as they open, one per socket.
    fn with_clocks(mut self, clocks: Vec<Arc<stream::OpenClock>>) -> Self {
        self.sockets = clocks.into_iter().map(|clock| (clock, None)).collect();
        self
    }

    /// The clock socket `index` sets when it opens.
    #[cfg(test)]
    fn clock(&self, index: usize) -> Arc<stream::OpenClock> {
        self.sockets.get(index).map(|(clock, _)| clock.clone()).unwrap_or_default()
    }

    /// Every socket has ended (its report is on its way).
    fn finished(&self) -> bool {
        self.sockets.iter().all(|(_, used)| used.is_some())
    }

    fn report(&self, sockets: &[SessionUsage], ended_at: &str) -> Option<UsageReport> {
        usage_report(&self.report_id, &self.use_case, &self.provider, self.session_id.clone(), self.grant_id.clone(), sockets, ended_at)
    }

    /// Records socket `index`'s end; returns the run's report once every socket has ended.
    fn finish_one(&mut self, index: usize, usage: SessionUsage) -> Option<UsageReport> {
        if let Some((_, used)) = self.sockets.get_mut(index) {
            *used = Some(usage);
        }
        if !self.finished() {
            return None;
        }
        self.ended.notify_one();
        let used: Vec<SessionUsage> = self.sockets.iter().filter_map(|(_, used)| *used).collect();
        self.report(&used, &chrono::Utc::now().to_rfc3339())
    }

    /// The run's report as it would be sent now, its checkpoint (API 2.0.0-bx): sockets that ended as they ended, open
    /// ones so far. None before any socket opened (nothing streamed yet) or once the run ended (its report is on its way).
    fn checkpoint(&self, ended_at: &str) -> Option<UsageReport> {
        if self.finished() {
            return None;
        }
        let so_far: Vec<SessionUsage> = self
            .sockets
            .iter()
            .map(|(clock, used)| used.unwrap_or(SessionUsage { open_ms: clock.open_ms().unwrap_or(0), provider_session_s: None, ..SessionUsage::default() }))
            .collect();
        if !so_far.iter().any(SessionUsage::opened) {
            return None;
        }
        self.report(&so_far, ended_at)
    }
}

/// About every `sink.every` while a run streams, its report as it would be sent now is kept (API 2.0.0-bx), so a crash
/// costs what it streamed up to there. Kept under the run's lock, which its last socket's end takes too: no checkpoint
/// is kept once its final report is on its way, which drops the one before.
fn spawn_checkpoints(run: Arc<Mutex<RunUsage>>, sink: UsageSink) {
    let ended = run.lock().unwrap_or_else(|p| p.into_inner()).ended.clone();
    tauri::async_runtime::spawn(async move {
        let mut ticks = tokio::time::interval_at(tokio::time::Instant::now() + sink.every, sink.every);
        ticks.set_missed_tick_behavior(tokio::time::MissedTickBehavior::Delay);
        loop {
            tokio::select! {
                () = ended.notified() => return,
                _ = ticks.tick() => {}
            }
            let run = run.lock().unwrap_or_else(|p| p.into_inner());
            if run.finished() {
                return;
            }
            if let Some(report) = run.checkpoint(&chrono::Utc::now().to_rfc3339()) {
                sink.send(UsageStep::Checkpoint(report, run.sign_in.clone()));
            }
        }
    });
}

struct Live {
    /// The runs of its chain still listed: the one hearing, during a hand-over the next one (`handover`), and one that handed
    /// over until it has ended. A stop stops them all.
    runs: Vec<Arc<handover::Run>>,
    provider: Option<String>,
    /// The one stream's run this is (`shared::SharedStream`); 0 for dictation.
    generation: u64,
    /// Its sockets still open, every run of the chain's, to wait for its own last turns ([`Closing`]).
    open: Arc<RunOpen>,
    chain: Arc<handover::Chain>,
    /// How its runs are asked for, and the sign-in of its first token: another language opens the next one at once.
    spec: RunSpec,
    sign_in: crate::owner::SignIn,
}

impl Live {
    /// The run of its chain that hears now (none: it has not started yet, or it broke and the stream opens another).
    fn hearing(&self) -> Option<Arc<handover::Run>> {
        self.runs.iter().find(|run| self.chain.is_current(run.serial) && run.hears()).cloned()
    }

    /// Whether these are the captions of `recording`.
    fn is_of(&self, recording: &str) -> bool {
        self.spec.use_case == "live_captions" && self.spec.record_turns.as_deref() == Some(recording)
    }

    /// Asks every socket of every listed run to terminate (they flush their final turn first).
    fn stop(self) {
        for run in self.runs {
            run.stop();
        }
    }
}

/// The PCM senders of a run's sockets, one per channel, to attach to the capture.
pub type Senders = Vec<(Channel, UnboundedSender<Vec<u8>>)>;

/// What a run of the one stream (PILL-05) adds to its sockets: its number, so a late end or Begin of an older run is
/// ignored, its audio gate, and what its token is asked for and its usage reported as when that isn't its use case.
#[derive(Clone)]
pub struct RunHooks {
    pub generation: u64,
    pub audio: Arc<std::sync::atomic::AtomicBool>,
    pub usage: Option<UsageAs>,
    /// The token asks for Soniox (CA-A9: AssemblyAI refused this start as busy, and its two retries too).
    pub fallback: bool,
    /// The engine that refused the run before this one as full. Named by the first token this run asks for and by no
    /// later one: its hand-over a quarter of an hour on is no refusal.
    pub refused_by: Arc<Mutex<Option<String>>>,
}

/// What a run's token is asked for as and its usage report says it was (a practice: `practice` and its Live Assist
/// session, API 2.0.0-ax, so the server grants it against Practice's budget and counts it there, never as dictation).
/// The run itself still hears as its use case does (a practice: as dictation, the microphone alone).
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct UsageAs {
    pub use_case: String,
    pub session_id: Option<String>,
}

/// The use case and session a run's usage report names (pure): `usage`'s when given, else the token's.
pub fn reported_as(use_case: &str, session_id: Option<String>, usage: Option<&UsageAs>) -> (String, Option<String>) {
    match usage {
        Some(usage) => (usage.use_case.clone(), usage.session_id.clone()),
        None => (use_case.to_string(), session_id),
    }
}

/// A token's grants for the channels asked for, and the provider (the part of a start before any socket opens).
#[derive(Clone)]
struct Granted {
    provider: Option<String>,
    grants: Vec<(Channel, crate::net::models::Grant)>,
    /// The grant the server keeps for the token (API 2.0.0-bx), named by the run's every report.
    grant_id: Option<String>,
    /// The sign-in the token was asked for in, read with the API client that asked ([`crate::AppState::api_signed_in`]):
    /// the run's every report is its account's, whoever is signed in when it is sent.
    sign_in: crate::owner::SignIn,
    /// Its streams translate what they hear ([`RunSpec::translated_grants`]).
    translated: bool,
    /// The server has another engine should this one refuse the stream as full; none: it never changes engines.
    other_engine: Option<bool>,
    /// Another engine stands behind this one ([`one_stream::StreamPlan::falls_back`]).
    falls_back: bool,
    /// Its streams get what was said since the token was asked for.
    keeps_sound: bool,
}

impl Granted {
    /// The grants of `channels` in `token`, asked for in sign-in `sign_in`.
    fn of(token: crate::net::models::SttTokenResponse, channels: &[Channel], sign_in: crate::owner::SignIn) -> Self {
        Self { provider: token.provider, grants: grants_on(token.grants, channels), grant_id: token.grant_id, sign_in, translated: false, other_engine: token.other_engine, falls_back: token.falls_back, keeps_sound: token.keeps_sound }
    }

    /// Whether every one of `channels` has a stream this app can open.
    fn hears(&self, channels: &[Channel]) -> bool {
        channels.iter().all(|channel| self.grants.iter().any(|(granted, grant)| granted == channel && stream::Protocol::from_grant(grant).is_some()))
    }
}

/// How long a call's translated streams are waited for: captions then start without a translation.
const TRANSLATED_WAIT: Duration = Duration::from_secs(5);

/// The answer of `asked` when it comes within `limit`. None: it didn't, and what it still brings goes to `late`.
pub async fn in_time<T: Send + 'static>(asked: impl Future<Output = AppResult<T>> + Send + 'static, limit: Duration, late: impl FnOnce(T) + Send + 'static) -> Option<AppResult<T>> {
    let mut asked = tauri::async_runtime::spawn(asked);
    match tokio::time::timeout(limit, &mut asked).await {
        Ok(answer) => answer.ok(),
        Err(_) => {
            tauri::async_runtime::spawn(async move {
                if let Ok(Ok(answer)) = asked.await {
                    late(answer);
                }
            });
            None
        }
    }
}

/// Whether a token asked for in sign-in `asked` may start its run with `now` the sign-in here (pure): only on a positive
/// match, the same sign-in (its account read since or not), or both accounts known and the same. Else someone signed in
/// or out while it came: the grant is settled for its own account and nothing opens.
fn still_theirs(asked: &crate::owner::SignIn, now: &crate::owner::SignIn) -> bool {
    asked.same_as(now)
}

/// One chain's provider sockets still open (also after `stop`, until they have closed).
#[derive(Default)]
struct RunOpen {
    sockets: AtomicUsize,
    closed: Notify,
}

impl RunOpen {
    fn opened(&self) {
        self.sockets.fetch_add(1, Ordering::SeqCst);
    }

    fn closed_one(&self) {
        if self.sockets.fetch_sub(1, Ordering::SeqCst) == 1 {
            self.closed.notify_waiters();
        }
    }
}

/// A stopped run of captions while its sockets close ([`LiveCaptions::stop_run`]): its own last turns are waited for,
/// never another run's (a call's captions may start meanwhile).
pub struct Closing(Arc<RunOpen>);

impl Closing {
    /// Waits until this run's sockets have closed (their final turns are in), at most `limit`.
    pub async fn wait(&self, limit: Duration) {
        let deadline = tokio::time::Instant::now() + limit;
        loop {
            let notified = self.0.closed.notified();
            if self.0.sockets.load(Ordering::SeqCst) == 0 {
                return;
            }
            if tokio::time::timeout_at(deadline, notified).await.is_err() {
                return;
            }
        }
    }
}

#[derive(Default)]
pub struct LiveCaptions {
    live: Arc<Mutex<Option<Live>>>,
    /// Provider sockets still running (also after `stop`, until they have closed).
    running: Arc<AtomicUsize>,
    idle: Arc<Notify>,
    /// A Call Assistant session's names for the recording's captions (V23-32): its live captions sockets listen.
    pub terms: Arc<terms::AssistTerms>,
    /// The call whose sound is kept while its stream is opened again (`kept`; none with its flags off).
    kept: Mutex<Option<KeptCall>>,
    /// The dictation that runs, or whose words are still to come: what it does while no engine has room.
    waiting: Mutex<Option<Arc<Waiting>>>,
}

/// A dictation its person has finished ([`LiveCaptions::finish`]): its own wait and its own sockets.
pub struct Finishing {
    waiting: Option<Arc<Waiting>>,
    closing: Option<Closing>,
}

impl Finishing {
    /// No other one could start since it was finished, unless it was cancelled.
    pub fn held_its_place(&self) -> bool {
        self.waiting.as_ref().is_some_and(|waiting| waiting.holds_its_place())
    }
}

/// A call's kept sound, and the senders the capture gives it to for the whole recording.
struct KeptCall {
    kept: Arc<kept::Kept>,
    /// Only for captions that waited for an engine with room ([`LiveCaptions::keep_for_room`]).
    for_room: bool,
    inputs: [UnboundedSender<Vec<u8>>; 2],
}

/// The sound of a call kept since a token was asked for. It goes again, also when the ask fails, unless the answer needs it.
struct FromTheAsk {
    app: AppHandle,
    /// None: the answer needs it.
    kept: Option<Arc<kept::Kept>>,
    channels: Vec<Channel>,
}

impl Drop for FromTheAsk {
    fn drop(&mut self) {
        let state = self.app.state::<crate::AppState>();
        if self.kept.as_ref().is_some_and(|kept| state.live.let_go(kept)) {
            for channel in &self.channels {
                state.capture.set_live_sink(*channel, None);
            }
        }
    }
}

/// How long a stream that is opened again waits for the last words of the one before: they say where its sound starts.
const LAST_WORDS: Duration = Duration::from_millis(3_500);

/// What every run of one start shares (a recording's captions, a dictation, a practice), so a run can open the next
/// one itself before its grant runs out (API 2.0.0-by, `handover`): how it hears and where its words go, and what its
/// token is asked for as.
#[derive(Clone)]
struct RunSpec {
    app: AppHandle,
    /// How it hears (its sockets' options).
    use_case: String,
    targets: &'static [&'static str],
    /// The recording whose finals are kept (none: dictation's).
    record_turns: Option<String>,
    /// The recording's server session (a Call Assistant session's names are the ones beside it).
    session_id: Option<String>,
    /// What its token is asked for as and its usage reported as.
    token_use_case: String,
    token_session: Option<String>,
    channels: Vec<Channel>,
    language: Option<String>,
    hooks: Option<RunHooks>,
    live: Arc<Mutex<Option<Live>>>,
    running: Arc<AtomicUsize>,
    idle: Arc<Notify>,
    terms: Arc<terms::AssistTerms>,
    /// The call's record hears the recording's words (`heard`; none with its flags off, and for anything but a
    /// recording's captions).
    heard: Option<heard::Recording>,
    /// Its sound, kept while no stream hears it (only with `heard`).
    kept: Option<Arc<kept::Kept>>,
    /// Another language was picked: this one run is translated as these say. The call itself says so only once it hears.
    anew: Option<heard::Languages>,
    /// A dictation's: how it waits for an engine with room. None for every other: the one stream opens its next session
    /// itself.
    waiting: Option<Arc<Waiting>>,
}

impl RunSpec {
    /// Before a token is asked for: whether a Call Assistant session's names may be built into it (a recording's
    /// captions only, the session beside this recording).
    fn names(&self) -> Option<terms::TermsListener> {
        listens_for_terms(&self.use_case).then(|| self.terms.listen(self.session_id.as_deref()))
    }

    /// The token for a run, as a start asks for it (`fallback`: Soniox, CA-A9). A call that is translated asks for its
    /// translated streams first.
    async fn grants(&self, fallback: bool) -> AppResult<Granted> {
        let refused = self.hooks.as_ref().and_then(|hooks| hooks.refused_by.lock().unwrap_or_else(|p| p.into_inner()).take());
        // An engine that has no room has none for a translated stream either: captions go on at another one.
        if !fallback && refused.is_none() && let Some(granted) = self.translated_grants().await {
            return granted;
        }
        grants_for(&self.app, self.person(), &self.token_use_case, &self.channels, self.token_session.as_deref(), self.language.clone(), fallback, refused).await
    }

    /// Who the recorded call is with, asked for anew for every stream: another person can be picked at any time.
    fn person(&self) -> Option<String> {
        let recording = self.record_turns.as_deref().filter(|_| self.use_case == "live_captions")?;
        crate::madad::after::person_of(&self.app, recording)
    }

    /// The grants of the streams that translate what they hear. None: this isn't a call that is translated, or the server
    /// gave none in time, and captions start as they always do; its answer, when it still comes, is settled at nothing.
    async fn translated_grants(&self) -> Option<AppResult<Granted>> {
        let heard = self.heard.as_ref()?;
        let session = self.token_session.clone()?;
        let sides = match &self.anew {
            Some(languages) => heard.sides(languages, &self.channels),
            None => heard.translated(&self.channels, Instant::now())?,
        };
        let state = self.app.state::<crate::AppState>();
        let (api, sign_in) = state.api_signed_in().ok()?;
        let (person, project) = (self.person(), state.settings().client_id.clone());
        let ask = || {
            let asked = {
                let (api, session, sides, person, project) = (api.clone(), session.clone(), sides.clone(), person.clone(), project.clone());
                async move {
                    let ask = |file: Option<String>| {
                        let (api, session, sides) = (&api, &session, &sides);
                        async move { api.call_ear(session, sides, file.as_deref()).await }
                    };
                    match with_person(person, &ask).await {
                        Some(answer) => answer,
                        None => ask(project).await,
                    }
                }
            };
            let (app, use_case, session, channels, sign_in) = (self.app.clone(), self.token_use_case.clone(), session.clone(), self.channels.clone(), sign_in.clone());
            in_time(asked, TRANSLATED_WAIT, move |token| unopened(&app, &use_case, Some(session), &Granted::of(token, &channels, sign_in)))
        };
        // Only for a picked language does another ear hear meanwhile. A call that starts, or whose stream is about to end, waits for
        // nothing.
        let waits: &[Duration] = if self.anew.is_some() { &heard::ASK_SOON } else { &[] };
        match heard::with_patience(waits, ask).await? {
            Ok(token) => {
                let granted = Granted { translated: true, ..Granted::of(token, &self.channels, sign_in) };
                if granted.hears(&self.channels) {
                    return Some(openable(&self.app, &self.token_use_case, Some(session), granted));
                }
                // A side would have no captions at all.
                unopened(&self.app, &self.token_use_case, Some(session), &granted);
                None
            }
            Err(error) => {
                eprintln!("[echoledger] captions: no translated streams ({}), they start without", error.status().map_or("no answer".into(), |status| status.to_string()));
                heard.not_translated(&error, Instant::now());
                None
            }
        }
    }

    /// The chain's first run on `granted`: its sockets, and the relays its channels' audio goes through for the whole
    /// chain (their senders are what the capture or the microphone keeps). Its hand-over is started once it is listed.
    fn open_first(&self, granted: Granted, base_offset_ms: u64, names: Option<terms::TermsListener>, asked_at: Instant) -> (Senders, Live) {
        let chain = handover::Chain::new();
        // A recording's captions and a practice keep finished turns: a turn a hand-over cuts is kept as one (`seam`). A
        // dictation joins its words itself.
        if let Some(recording) = self.record_turns.clone() {
            let (app, targets, heard) = (self.app.clone(), self.targets, self.heard.clone());
            chain.seams.keep_with(Arc::new(move |channel, words| {
                let told = heard.as_ref().map(|_| words.clone());
                let became = keep_cut_half(&app, channel, targets, &recording, words);
                if let (Some(heard), Some(words)) = (&heard, told) {
                    heard.kept(channel, &words, &became);
                }
            }));
        }
        let open = Arc::new(RunOpen::default());
        let start = Instant::now();
        let timelines: Vec<_> = granted.grants.iter().map(|(channel, _)| (*channel, handover::Timeline::new(base_offset_ms, start))).collect();
        let (provider, sign_in) = (granted.provider.clone(), granted.sign_in.clone());
        let run = self.spawn_run(granted, chain.clone(), true, &timelines, names, open.clone(), asked_at);
        let mut senders = Vec::new();
        let mut relays = Vec::new();
        for socket in &run.sockets {
            if let Some(target) = socket.take_input() {
                let (input, relay) = handover::relay(target, socket.timeline.clone());
                senders.push((socket.channel, input));
                relays.push((socket.channel, relay));
            }
        }
        chain.set_relays(relays);
        let generation = self.hooks.as_ref().map_or(0, |h| h.generation);
        (senders, Live { runs: vec![run], provider, generation, open, chain, spec: self.clone(), sign_in })
    }

    /// Hands the chain's first run over before its grant runs out, and every run after it in its turn (`handover`).
    fn hand_over(&self, live: &Live, sign_in: crate::owner::SignIn) {
        let Some(run) = live.runs.first().cloned() else { return };
        let opener = Arc::new(AppOpener { spec: self.clone(), open: live.open.clone(), sign_in, anew: Mutex::default() });
        handover::spawn_hand_over(opener, run, one_stream::HandoverTiming::GRANTS, latency::enabled());
    }

    /// Opens one socket per grant of `granted` as a run of `chain` (`first`: the chain's first run, its Begins and ends
    /// the stream's; else a run that may take over, unseen until it does), each socket's words timed by its channel's
    /// timeline. Every run reports its own usage, naming its own grant, as its token's account.
    #[allow(clippy::too_many_arguments)]
    fn spawn_run(&self, granted: Granted, chain: Arc<handover::Chain>, first: bool, timelines: &[(Channel, Arc<handover::Timeline>)], names: Option<terms::TermsListener>, open: Arc<RunOpen>, asked_at: Instant) -> Arc<handover::Run> {
        let app = &self.app;
        // The run is the account's its token was asked for as.
        let sink = crate::actions::usage_sink(app);
        let provider = granted.provider.clone();
        let mut options = stream::SessionOptions::for_use_case(&self.use_case);
        if let Some(hooks) = &self.hooks {
            options = options.with_audio_gate(hooks.audio.clone());
            // It goes on for a run that broke: what was said meanwhile comes first.
            if first && app.state::<crate::AppState>().stream.resumes() {
                options = options.resumed();
            }
        }
        // A recording's captions hear a Call Assistant session's names (V23-32); dictation and practice never do
        // (`names`: taken before their token was asked for).
        if let Some(names) = names {
            options = options.with_terms(names);
        }
        options = options.with_words(self.heard.is_some());
        // The same calls' streams go on by themselves after a drop, where their engine can (Soniox).
        options = options.with_resume(self.heard.is_some().then_some(resume::ResumeTiming::SONIOX));
        // The kept sound is there before the stream has started.
        if self.kept.is_some() {
            options = options.with_pre_begin(kept::KEPT_MAX);
        }
        // Development only (`ECHOLEDGER_LATENCY_PROBE=1` in a debug build): timings of speech to word on screen.
        let probing = latency::enabled() && self.use_case == "live_captions";
        let mut sockets = Vec::new();
        let mut receivers = Vec::new();
        for (channel, grant) in &granted.grants {
            let timeline = timelines.iter().find(|(c, _)| c == channel).map(|(_, t)| t.clone()).unwrap_or_else(|| handover::Timeline::new(0, Instant::now()));
            let (socket, pcm, stop) = handover::Socket::new(*channel, grant.max_session_seconds, timeline);
            sockets.push(socket);
            receivers.push((grant.clone(), pcm, stop));
        }
        // Its checkpoints read the clocks its sockets set as they open.
        let clocks = sockets.iter().map(|socket| socket.clock.clone()).collect();
        let usage = Arc::new(Mutex::new(RunUsage::new(self.token_use_case.clone(), self.token_session.clone(), granted.provider.clone().unwrap_or_default(), granted.grant_id.clone(), granted.sign_in.clone(), 0).with_clocks(clocks)));
        let provider_name = provider.clone().unwrap_or_default();
        let run = if first { handover::Run::first(chain, sockets, provider_name, asked_at) } else { handover::Run::next(chain, sockets, provider_name, asked_at) };
        run.translates.store(granted.translated, Ordering::SeqCst);
        if !granted.grants.is_empty() {
            spawn_checkpoints(usage.clone(), sink.clone());
        }
        // A token that runs out before the run's sockets open is asked for again once, for them all.
        let fresh = Arc::new(tokio::sync::OnceCell::<Option<Granted>>::new());
        for (index, (grant, pcm_rx, stop_rx)) in receivers.into_iter().enumerate() {
            let socket_run = run.clone();
            let channel = run.sockets[index].channel;
            let probe = probing.then(latency::Probe::new_registered);
            let mut options = options.clone().with_probe(probe.clone()).with_clock(run.sockets[index].clock.clone()).with_fresh(self.fresh_grant(&run, index, &granted, &usage, &fresh));
            if first && let Some(waiting) = self.waiting.as_ref().filter(|_| granted.other_engine.is_some() || granted.provider.is_none()) {
                waiting.moves_on();
                options = options.with_audio_gate(waiting.gate()).with_another(self.another_engine(&run, index, &granted, &usage, waiting));
            }
            // A stream of a call stays with its engine to its end (`fresh_grant`); a run that takes over has ears of its own.
            let engine = stream::Protocol::from_grant(&grant).map(stream::Protocol::engine);
            let ear = self.heard.as_ref().map(|heard| Arc::new(heard.ear_of(channel, run.serial, engine)));
            let hear = {
                let (app, spec, run, ear) = (app.clone(), self.clone(), run.clone(), ear.clone());
                let event_probe = probe.clone();
                let said_started = std::sync::atomic::AtomicBool::new(false);
                move |event: SttEvent| {
                    let socket = &run.sockets[index];
                    if let SttEvent::Started = &event
                        && !said_started.swap(true, Ordering::SeqCst)
                    {
                        // A run that takes over starts unseen: the stream hears only of the chain's first run.
                        let news = run.socket_started();
                        if let Some(hooks) = &spec.hooks {
                            let stream = &app.state::<crate::AppState>().stream;
                            match news {
                                handover::StartNews::All => stream.started(&app, hooks.generation),
                                handover::StartNews::Some => stream.started_some(&app, hooks.generation),
                                handover::StartNews::Quiet => {}
                            }
                        }
                        if news == handover::StartNews::All {
                            crate::madad::others_hear();
                        }
                    }
                    if let Some(waiting) = &spec.waiting {
                        // Cancelled, or done: no word of it reaches the box or the text, which are the next dictation's.
                        if !waiting.wanted() {
                            return;
                        }
                        // It had waited for this engine: the box says no more that it waits.
                        if matches!(event, SttEvent::Started) && waiting.waited() {
                            spec.say(true, None);
                        }
                    }
                    // The provider's words never reach a window: the one stream says what went wrong in its own
                    // words, and a run of its own (dictation) in plain ones, only while it is the one hearing.
                    if let SttEvent::Error(error) = &event {
                        if spec.hooks.is_none() && run.chain.is_current(run.serial) {
                            let line = one_stream::plain_end(&spec.use_case, error).to_string();
                            app.state::<CaptionHub>().send(spec.targets, CaptionEvent::Status { live: false, recording: false, provider: None, message: Some(line), retry: false, plan: None });
                        }
                        return;
                    }
                    // The words behind the captions (only a stream that keeps them says any) are the call's record's.
                    if matches!(event, SttEvent::Line(_) | SttEvent::Translated { .. }) {
                        if let Some(ear) = &ear {
                            ear.words(event, socket.timeline.get().0, socket.moved_on(), Instant::now());
                        }
                        return;
                    }
                    // Once the audio moved on to the next run, this one's in-progress words would only fight its; its
                    // last turn still comes, timed where it was said.
                    if matches!(event, SttEvent::Partial { .. }) && socket.moved_on() {
                        return;
                    }
                    // Around a hand-over, a turn the switch cut is kept as one (`seam`); the windows show each caption
                    // as it comes.
                    let caption = caption_event(channel, socket.timeline.get(), &event);
                    if let (Some(CaptionEvent::Final { text, end_ms, .. }), Some(recording), Some(_)) = (&caption, &spec.record_turns, &spec.hooks)
                        && !text.is_empty()
                    {
                        app.state::<crate::AppState>().stream.heard(recording, channel, *end_ms);
                    }
                    let part = ear.as_ref().and_then(|ear| {
                        let (base_ms, since) = socket.timeline.get();
                        ear.part(caption.as_ref(), base_ms + since.elapsed().as_millis() as u64)
                    });
                    let said = caption.as_ref().and_then(seam::Said::of).map(|said| said.with(part.as_ref()));
                    run.chain.seams.hear(channel, run.serial, said, Instant::now(), |treat| {
                        let told = part.map(|part| (part, treat.clone()));
                        let became = on_stt_event(&app, channel, spec.targets, spec.record_turns.as_deref(), caption, treat, event_probe.as_deref());
                        if let (Some(ear), Some((part, treat))) = (&ear, told) {
                            ear.became(part, &treat, &became, socket.moved_on(), Instant::now());
                        }
                    });
                    // What is finished is never heard again.
                    if let Some(kept) = &spec.kept {
                        match &event {
                            SttEvent::Final { end_ms: Some(end), .. } => kept.finished(channel, socket.timeline.get().0 + end),
                            SttEvent::Final { .. } => kept.finished_before_the_pause(channel),
                            _ => {}
                        }
                        if let Some(to) = ear.as_ref().and_then(|ear| ear.finished_to()) {
                            kept.finished(channel, to);
                        }
                    }
                }
            };
            let end = {
                let (app, spec, provider, falls_back) = (app.clone(), self.clone(), provider.clone(), granted.falls_back);
                move |result: Result<(), String>| match (&spec.hooks, result) {
                    (Some(hooks), result) => {
                        let stream = &app.state::<crate::AppState>().stream;
                        // Of a run that took over unseen the stream has not heard who stands behind its engine.
                        stream.falls_back(hooks.generation, falls_back);
                        stream.session_ended(&app, hooks.generation, provider.as_deref(), result);
                    }
                    (None, Err(e)) => {
                        if reports_refusals(provider.as_deref())
                            && !spec.waiting.as_ref().is_some_and(|waiting| waiting.refusal_told())
                            && let (Some(kind), Some(source)) = (one_stream::refusal_kind(&e), refusal_source(&spec.use_case))
                        {
                            report_refusal(&app, kind, source);
                        }
                        // Cancelled while it waited: its box is closed, or another dictation's by now.
                        if spec.waiting.as_ref().is_some_and(|waiting| !waiting.wanted()) {
                            return;
                        }
                        let line = one_stream::plain_end(&spec.use_case, &e).to_string();
                        app.state::<CaptionHub>().send(spec.targets, CaptionEvent::Status { live: false, recording: false, provider: None, message: Some(line), retry: false, plan: None });
                    }
                    (None, Ok(())) => {
                        if let Some(waiting) = &spec.waiting {
                            waiting.heard_out();
                        }
                    }
                }
            };
            let (running, idle, open) = (self.running.clone(), self.idle.clone(), open.clone());
            let (seams, serial) = (run.chain.seams.clone(), run.serial);
            let (chain, broke) = (run.chain.clone(), (app.clone(), self.clone()));
            running.fetch_add(1, Ordering::SeqCst);
            open.opened();
            spawn_socket(SocketTask { run: socket_run, index, grant, pcm: pcm_rx, stop: stop_rx, options, usage: usage.clone(), sink: sink.clone() }, hear, move |result, unheard| {
                // A turn's half a hand-over cut that waited for this socket is kept before its end goes anywhere, and
                // before a stop that waits for its last turns hears it closed.
                seams.ended(channel, serial);
                // What it had not finished goes to the next stream, and what it had is a turn of its own.
                let (app, spec) = broke;
                if let (Some(_), Some(ear), Some(recording)) = (&spec.kept, &ear, &spec.record_turns)
                    && chain.is_current(serial)
                    && let Some(half) = ear.heard_again()
                {
                    keep_cut_half(&app, channel, spec.targets, recording, half);
                }
                if let Some(ear) = &ear {
                    // Only the end of the run that hears is a break: for one that handed over, another hears the side.
                    ear.ended(result.as_ref().is_some_and(|result| result.is_err() || unheard));
                }
                // Only the end of the run that hears now is the stream's: one that handed over, or one that never took
                // over, ends quietly.
                if let Some(result) = result {
                    end(result);
                }
                open.closed_one();
                if running.fetch_sub(1, Ordering::SeqCst) == 1 {
                    idle.notify_waiters();
                }
            });
        }
        run
    }

    /// Socket `index` of `run` asks this when its token ran out before it opened (API 2.0.0-by): one new token for the
    /// run, asked for once and only while none of its sockets has started (else the first token is in use). The first
    /// token's grant is settled at nothing, and the run's report names the new one.
    fn fresh_grant(&self, run: &Arc<handover::Run>, index: usize, granted: &Granted, usage: &Arc<Mutex<RunUsage>>, fresh: &Arc<tokio::sync::OnceCell<Option<Granted>>>) -> stream::Fresh {
        let (spec, run, first, usage, fresh) = (self.clone(), Arc::downgrade(run), granted.clone(), usage.clone(), fresh.clone());
        stream::Fresh::new(move || {
            let (spec, run, first, usage, fresh) = (spec.clone(), run.clone(), first.clone(), usage.clone(), fresh.clone());
            Box::pin(async move {
                let run = run.upgrade()?;
                let granted = fresh
                    .get_or_init(|| async {
                        if run.any_started() {
                            return None;
                        }
                        let fallback = spec.hooks.as_ref().is_some_and(|h| h.fallback) && first.provider.as_deref() == Some("soniox");
                        let next = spec.grants(fallback).await.ok()?;
                        if !still_theirs(&first.sign_in, &next.sign_in) || next.provider != first.provider {
                            unopened(&spec.app, &spec.token_use_case, spec.token_session.clone(), &next);
                            return None;
                        }
                        // The first token's grant opened nothing: settled at nothing; the run is the new one's.
                        unopened(&spec.app, &spec.token_use_case, spec.token_session.clone(), &first);
                        usage.lock().unwrap_or_else(|p| p.into_inner()).grant_id = next.grant_id.clone();
                        run.translates.store(next.translated, Ordering::SeqCst);
                        Some(next)
                    })
                    .await;
                let socket = &run.sockets[index];
                let (_, grant) = granted.as_ref()?.grants.iter().find(|(channel, _)| *channel == socket.channel)?;
                socket.set_limit(grant.max_session_seconds);
                Some(grant.clone())
            })
        })
    }
}

impl RunSpec {
    /// The start of a dictation no engine has room for: a stream with nobody at its other end yet.
    fn no_engine_yet(&self) -> Granted {
        let grants = self.channels.iter().map(|channel| (*channel, crate::net::models::Grant { channel: channel.grant_name().into(), ..Default::default() })).collect();
        let sign_in = self.app.state::<crate::AppState>().signed_in_now();
        Granted { provider: None, grants, grant_id: None, sign_in, translated: false, other_engine: Some(true), falls_back: false, keeps_sound: false }
    }

    /// One line in this run's own windows (a dictation's box).
    fn say(&self, live: bool, line: Option<&str>) {
        self.app.state::<CaptionHub>().send(self.targets, CaptionEvent::Status { live, recording: false, provider: None, message: line.map(str::to_string), retry: false, plan: None });
    }

    /// A dictation's engine has no room: another one's grant, asked for until there is one or the sound that waits would
    /// be more than is kept. The engine that refused is named once, and its grant is settled at nothing.
    fn another_engine(&self, run: &Arc<handover::Run>, index: usize, granted: &Granted, usage: &Arc<Mutex<RunUsage>>, waiting: &Arc<Waiting>) -> stream::Fresh {
        let (spec, run, usage, waiting) = (self.clone(), Arc::downgrade(run), usage.clone(), waiting.clone());
        let has = Arc::new(Mutex::new(granted.clone()));
        stream::Fresh::new(move || {
            let (spec, run, usage, waiting, has) = (spec.clone(), run.clone(), usage.clone(), waiting.clone(), has.clone());
            Box::pin(async move {
                let before = has.lock().unwrap_or_else(|p| p.into_inner()).clone();
                let mut refused = before.provider.clone();
                if reports_refusals(refused.as_deref()) && let Some(source) = refusal_source(&spec.use_case) {
                    report_refusal(&spec.app, "too_many", source);
                }
                waiting.no_room(Instant::now());
                if waiting.wanted() {
                    spec.say(false, Some(one_stream::DICTATION_WAITS));
                }
                let next = loop {
                    if !waiting.wanted() {
                        return None;
                    }
                    let asked = grants_for(&spec.app, spec.person(), &spec.token_use_case, &spec.channels, spec.token_session.as_deref(), spec.language.clone(), false, refused.clone()).await;
                    // Named once, but to a server that heard it: without network the next question names it again.
                    if server_heard(&asked) {
                        refused = None;
                    }
                    match asked {
                        Ok(next) => break next,
                        Err(e) => {
                            let wait = waiting.ask_again(&e, Instant::now())?;
                            waiting.pause(wait).await.then_some(())?;
                        }
                    }
                };
                let run = run.upgrade();
                let grant = next.grants.first().map(|(_, grant)| grant.clone());
                let (Some(run), Some(grant), true, true) = (run, grant, waiting.wanted(), still_theirs(&before.sign_in, &next.sign_in)) else {
                    unopened(&spec.app, &spec.token_use_case, spec.token_session.clone(), &next);
                    return None;
                };
                if before.grant_id.is_some() {
                    unopened(&spec.app, &spec.token_use_case, spec.token_session.clone(), &before);
                }
                {
                    let mut usage = usage.lock().unwrap_or_else(|p| p.into_inner());
                    usage.grant_id = next.grant_id.clone();
                    usage.provider = next.provider.clone().unwrap_or_default();
                    usage.sign_in = next.sign_in.clone();
                }
                waiting.moved();
                run.sockets[index].set_limit(grant.max_session_seconds);
                *has.lock().unwrap_or_else(|p| p.into_inner()) = next;
                Some(grant)
            })
        })
    }
}

/// What the hand-over asks of the app (`handover::Opener`): the next token as the run's was, its sockets, and the
/// stream's list of runs to stop.
struct AppOpener {
    spec: RunSpec,
    open: Arc<RunOpen>,
    /// The sign-in the chain's first token was asked for in: a token of another sign-in takes over only for the same
    /// known account ([`still_theirs`]).
    sign_in: crate::owner::SignIn,
    /// What the next run is asked for with, once ([`RunSpec::anew`]).
    anew: Mutex<Option<heard::Languages>>,
}

impl AppOpener {
    /// `f` on the stream's entry when it is still `chain`'s.
    fn with_live(&self, chain: &Arc<handover::Chain>, f: impl FnOnce(&mut Live)) -> bool {
        let mut live = self.spec.live.lock().unwrap_or_else(|p| p.into_inner());
        match live.as_mut() {
            Some(entry) if Arc::ptr_eq(&entry.chain, chain) => {
                f(entry);
                true
            }
            _ => false,
        }
    }
}

impl handover::Opener for AppOpener {
    fn open_next(&self, run: &Arc<handover::Run>) -> futures_util::future::BoxFuture<'static, Result<Arc<handover::Run>, String>> {
        let (mut spec, open, sign_in, run) = (self.spec.clone(), self.open.clone(), self.sign_in.clone(), run.clone());
        spec.anew = self.anew.lock().unwrap_or_else(|p| p.into_inner()).take();
        Box::pin(async move {
            let names = spec.names();
            let asked_at = Instant::now();
            // Asked for as the run's was: the same use case, channels, session and language; Soniox only again for the
            // busy fallback's run.
            let fallback = spec.hooks.as_ref().is_some_and(|h| h.fallback) && run.provider == "soniox";
            let granted = spec.grants(fallback).await.map_err(|e| e.code().unwrap_or("no token").to_string())?;
            if !still_theirs(&sign_in, &granted.sign_in) {
                unopened(&spec.app, &spec.token_use_case, spec.token_session.clone(), &granted);
                return Err("another account".into());
            }
            // Timed from where the old run's audio ends, once it moves.
            let timelines: Vec<_> = granted.grants.iter().map(|(channel, _)| (*channel, handover::Timeline::new(0, Instant::now()))).collect();
            Ok(spec.spawn_run(granted, run.chain.clone(), false, &timelines, names, open, asked_at))
        })
    }

    fn list(&self, run: &handover::Run, next: &Arc<handover::Run>) -> bool {
        self.with_live(&run.chain, |live| live.runs.push(next.clone()))
    }

    fn unlist(&self, run: &handover::Run) {
        self.with_live(&run.chain, |live| live.runs.retain(|listed| listed.serial != run.serial));
    }

    fn took_over(&self, next: &handover::Run) {
        self.with_live(&next.chain, |live| {
            live.provider = Some(next.provider.clone()).filter(|p| !p.is_empty());
            live.spec.language.clone_from(&self.spec.language);
        });
        // The next run may translate no more, or again: the stream hears nothing of a hand-over, so the window is told here.
        if self.spec.record_turns.as_deref().and_then(shared::read_only_run).is_some() {
            crate::read_only::app::stream_changed(&self.spec.app);
        }
        crate::madad::others_hear();
    }

    fn until_early(&self, run: &Arc<handover::Run>) -> futures_util::future::BoxFuture<'static, ()> {
        match &self.spec.heard {
            Some(heard) if run.translates.load(Ordering::SeqCst) => Box::pin(heard.until_turned_off(run.asked_at)),
            _ => Box::pin(std::future::pending()),
        }
    }
}

/// One socket's task as [`spawn_socket`] runs it.
struct SocketTask {
    run: Arc<handover::Run>,
    index: usize,
    grant: crate::net::models::Grant,
    pcm: tokio::sync::mpsc::UnboundedReceiver<Vec<u8>>,
    stop: watch::Receiver<bool>,
    options: stream::SessionOptions,
    usage: Arc<Mutex<RunUsage>>,
    sink: UsageSink,
}

/// Streams one socket of a run until it ends: `hear` gets its events, its usage goes to its run's report (the run's
/// last socket sends it), and `ended` gets its result when that end is the stream's (the run hearing now), else none, and
/// whether some of its sound may never have been heard ([`SessionUsage::unheard`]).
fn spawn_socket(task: SocketTask, hear: impl Fn(SttEvent) + Send + Sync + 'static, ended: impl FnOnce(Option<Result<(), String>>, bool) + Send + 'static) {
    let SocketTask { run, index, grant, pcm, stop, options, usage: run_usage, sink } = task;
    let probe = options.probe.clone();
    let channel = run.sockets[index].channel;
    tokio::spawn(async move {
        let mut usage = SessionUsage::default();
        let result = stream::run_session_into(grant, pcm, stop, hear, options, &mut usage).await;
        if let Some(probe) = probe {
            eprintln!("[echoledger] {} (channel {})", probe.summary().line(), channel.grant_name());
        }
        let reported = run.socket_ended();
        ended(reported.then_some(result), usage.unheard);
        // The run's last socket: its report, which drops its checkpoint (API 2.0.0-bx).
        let (report, sign_in) = {
            let mut run_usage = run_usage.lock().unwrap_or_else(|p| p.into_inner());
            (run_usage.finish_one(index, usage), run_usage.sign_in.clone())
        };
        if let Some(report) = report {
            sink.send(UsageStep::Final(report, sign_in));
        }
    });
}

impl LiveCaptions {
    pub fn is_live(&self) -> bool {
        self.live.lock().map(|l| l.is_some()).unwrap_or(false)
    }

    pub fn provider(&self) -> Option<String> {
        self.live.lock().ok()?.as_ref()?.provider.clone()
    }

    /// Whether the run that hears now translates what it hears. None: none hears.
    pub fn translates(&self) -> Option<bool> {
        let live = self.live.lock().unwrap_or_else(|p| p.into_inner());
        Some(live.as_ref()?.hearing()?.translates.load(Ordering::SeqCst))
    }

    /// Whether the streams that hear the call `recording` now name the language of both sides ([`handover::Run::names_languages`]).
    /// None: nothing hears it at this moment.
    pub fn names_languages(&self, recording: &str) -> Option<bool> {
        let live = self.live.lock().unwrap_or_else(|p| p.into_inner());
        Some(live.as_ref().filter(|live| live.is_of(recording))?.hearing()?.names_languages())
    }

    /// What every run of a start shares ([`RunSpec`]).
    #[allow(clippy::too_many_arguments)]
    fn spec(&self, app: &AppHandle, use_case: &str, channels: &[Channel], targets: &'static [&'static str], record_turns: Option<String>, session_id: Option<String>, language: Option<String>, hooks: Option<RunHooks>) -> RunSpec {
        let (token_use_case, token_session) = reported_as(use_case, session_id.clone(), hooks.as_ref().and_then(|h| h.usage.as_ref()));
        let heard = self.heard(app, use_case, record_turns.as_deref());
        RunSpec {
            app: app.clone(),
            use_case: use_case.to_string(),
            targets,
            record_turns,
            session_id,
            token_use_case,
            token_session,
            channels: channels.to_vec(),
            language,
            hooks,
            live: self.live.clone(),
            running: self.running.clone(),
            idle: self.idle.clone(),
            terms: self.terms.clone(),
            heard,
            kept: None,
            anew: None,
            waiting: None,
        }
    }

    /// Who hears the words of `recording` for the call's record: nobody with its flags off, nor for a dictation or a
    /// practice. Only its streams keep their words; every other says exactly what it always said.
    fn heard(&self, app: &AppHandle, use_case: &str, recording: Option<&str>) -> Option<heard::Recording> {
        let recording = recording.filter(|recording| use_case == "live_captions" && *recording != shared::PRACTICE_RUN)?;
        let state = app.state::<crate::AppState>();
        heard::wanted(&crate::ui_flags::cached(&state)).then(|| {
            let everybody = state.capture.info().is_some_and(|info| info.mode == crate::audio::RecordingMode::MicNote);
            // A line of one or two words is too short to be found out as an echo: the levels over it say which side spoke.
            let (app, read_only) = (app.clone(), shared::read_only_run(recording).is_some());
            let heard = heard::ears().start(recording, everybody);
            // No relay says for this call what it is translated into, and the call before it may still end.
            let heard = if read_only { heard.with_languages(crate::hearing::app::read_only_translated(recording, state.settings().transcription_language.as_deref())) } else { heard };
            heard.with_other_side(Arc::new(move |channel: Channel, length_ms: u64| {
                let (from, to) = echo::heard_span(&FinalTurn { wall_ms: now_ms(), channel, text: String::new(), start_ms: 0, end_ms: length_ms });
                let levels = if read_only { crate::read_only::app::levels(&app, from, to) } else { app.state::<crate::AppState>().capture.levels_between(from, to) };
                heard::is_the_other_side(channel, levels)
            }))
        })
    }

    /// Starts provider sessions for `channels` and returns PCM senders to attach to the capture.
    /// `targets` are the window labels that receive caption events; `record_turns` is the recording (its client_ref)
    /// whose live transcript and copy-last-2-minutes the finals are kept for (none: they are dictation's); `base_offset_ms` is the recording time at stream start (paused time
    /// excluded), so caption times sit on the recording timeline; `session_id` is the open server session of the
    /// recording (live captions on a v1.1 server), sent with the token request and the usage report; `language` is
    /// the recording's language chip (none: the server decides). Before its grant runs out the run hands over to the
    /// next one by itself (`handover`); the senders stay the same.
    #[allow(clippy::too_many_arguments)]
    pub async fn start(
        &self,
        app: &AppHandle,
        use_case: &str,
        channels: &[Channel],
        targets: &'static [&'static str],
        record_turns: Option<String>,
        base_offset_ms: u64,
        session_id: Option<String>,
        language: Option<String>,
    ) -> AppResult<Vec<(Channel, UnboundedSender<Vec<u8>>)>> {
        self.stop();
        let mut spec = self.spec(app, use_case, channels, targets, record_turns, session_id, language, None);
        spec.waiting = (use_case == "dictation").then(Arc::default);
        // A cancel reaches it from here on.
        self.waiting.lock().unwrap_or_else(|p| p.into_inner()).clone_from(&spec.waiting);
        // Before the token is asked for: whether a Call Assistant session's names may be built into it.
        let names = spec.names();
        let asked_at = Instant::now();
        let mut waits = false;
        let granted = match spec.grants(false).await {
            // The person speaks already: the sound waits for the first engine that has room.
            Err(e) if spec.waiting.is_some() && e.code() == Some("engines_full") => {
                waits = true;
                spec.no_engine_yet()
            }
            granted => granted.map_err(|e| token_error(use_case, e))?,
        };
        let (provider, sign_in) = (granted.provider.clone(), granted.sign_in.clone());
        let state = app.state::<crate::AppState>();
        // Before its stream runs, which says by itself how it goes on from here: after it, this line would wipe that out.
        let line = waits.then(|| one_stream::DICTATION_WAITS.to_string());
        app.state::<CaptionHub>().send(targets, CaptionEvent::Status { live: !waits, recording: state.capture.is_recording(), provider, message: line, retry: false, plan: None });
        let senders = {
            let mut live = self.live.lock().unwrap_or_else(|p| p.into_inner());
            let (senders, entry) = spec.open_first(granted, base_offset_ms, names, asked_at);
            spec.hand_over(&entry, sign_in);
            // Never two runs at once: one that started meanwhile (two starts close together) is stopped; the latest runs.
            if let Some(earlier) = live.replace(entry) {
                earlier.stop();
            }
            senders
        };
        Ok(senders)
    }

    /// A run of the one stream (`shared::SharedStream`) for the recording `recording` (its client_ref, whose turns the
    /// finals are; a practice's [`shared::PRACTICE_RUN`]): `use_case`'s token (live captions', or dictation's for a
    /// practice, which records nothing) and sockets, the audio behind `hooks`' gate. The provider's Begin and every socket's end go to the stream, never to a window; errors come back as they
    /// are, for the stream to tell a busy minute from a refusal. A run whose number is no longer the stream's opens
    /// nothing. Before its grant runs out it hands over to the next run by itself, unseen by the stream (`handover`).
    #[allow(clippy::too_many_arguments)]
    pub async fn start_shared(
        &self,
        app: &AppHandle,
        use_case: &str,
        channels: &[Channel],
        targets: &'static [&'static str],
        base_offset_ms: u64,
        session_id: Option<String>,
        language: Option<String>,
        hooks: RunHooks,
        recording: String,
    ) -> AppResult<Senders> {
        let generation = hooks.generation;
        let fallback = hooks.fallback;
        // The token is asked for as the run is reported (a practice's: `practice` with its session); a call's as its own.
        let mut spec = self.spec(app, use_case, channels, targets, Some(recording.clone()), session_id, language, Some(hooks));
        // What is said while the server chooses an engine, which may take its time: its answer says whether that is needed.
        // Captions that go on, and a call whose words are kept, have their sound already.
        let from_the_ask = use_case == "live_captions" && spec.heard.is_none() && !app.state::<crate::AppState>().stream.resumes()
            && self.keep_for_room(app, &recording, base_offset_ms, &channels.iter().map(|channel| (*channel, 0)).collect::<Vec<_>>());
        let mut inputs = self.kept_call(app, &mut spec, &recording, base_offset_ms);
        let mut early = from_the_ask.then(|| FromTheAsk { app: app.clone(), kept: spec.kept.clone(), channels: channels.to_vec() });
        // Before the token is asked for: whether a Call Assistant session's names may be built into it (the session
        // beside this recording).
        let names = spec.names();
        let asked_at = Instant::now();
        let granted = spec.grants(fallback).await.inspect_err(|e| {
            // Asked for again soon: what was said since this ask waits for whoever has room then.
            if let Some(early) = early.as_mut().filter(|_| shared::waits_with_its_sound(e) && app.state::<crate::AppState>().stream.is_current(generation)) {
                early.kept = None;
            }
        })?;
        if let Some(early) = &mut early {
            if granted.keeps_sound {
                early.kept = None;
            } else {
                // As always: a stream hears from its token on.
                (spec.kept, inputs) = (None, None);
            }
        }
        drop(early);
        if spec.kept.is_some() {
            self.wait_closed(LAST_WORDS).await;
        }
        let stream = &app.state::<crate::AppState>().stream;
        let mut live = self.live.lock().unwrap_or_else(|p| p.into_inner());
        // Checked under the lock the stream's Terminate also takes: a run ended meanwhile never registers.
        if !stream.is_current(generation) {
            drop(live);
            unopened(app, &spec.token_use_case, spec.token_session.clone(), &granted);
            return Err(AppError::msg(shared::STALE_RUN));
        }
        if let Some(old) = live.take() {
            old.stop();
        }
        stream.other_engine(granted.other_engine);
        stream.falls_back(generation, granted.falls_back);
        let sign_in = granted.sign_in.clone();
        let (mut senders, entry) = spec.open_first(granted, base_offset_ms, names, asked_at);
        if let (Some(kept), Some(inputs)) = (&spec.kept, inputs) {
            for (channel, sender) in &mut senders {
                kept.hand(*channel, std::mem::replace(sender, inputs[channel.index()].clone()));
                if let Some(socket) = entry.runs[0].sockets.iter().find(|socket| socket.channel == *channel) {
                    kept.timed_by(*channel, socket.timeline.clone());
                }
            }
        }
        spec.hand_over(&entry, sign_in);
        *live = Some(entry);
        Ok(senders)
    }

    /// The captions of `recording` go on in `language` from the next pause between words, without a gap: the next run is
    /// opened at once, and the one that hears now goes on until then. `languages`: what a call that is translated is
    /// translated into from there. `None`: nothing hears it at this moment (captions are off, or only start), so there is
    /// nothing to hand over. Err: the next run could not be opened, and the one that hears goes on.
    pub async fn speaks(&self, recording: &str, language: Option<String>, languages: Option<heard::Languages>) -> Result<Option<handover::Changed>, String> {
        self.goes_on(recording, language, languages, |_| true).await
    }

    /// The server gives the call `recording` its translated streams again: its captions go on in one at once, in the language they
    /// are in, when the stream that hears then translates nothing. If it can't be opened, that one goes on. After a press on the
    /// language button the stream opens anew by itself, so that comes first.
    pub async fn translates_again(&self, recording: &str) {
        tokio::time::sleep(shared::LANGUAGE_SETTLE * 2).await;
        let is_plain = |run: &handover::Run| !run.translates.load(Ordering::SeqCst);
        let now = {
            let live = self.live.lock().unwrap_or_else(|p| p.into_inner());
            live.as_ref().filter(|live| live.is_of(recording) && live.hearing().is_some_and(|run| is_plain(&run))).and_then(|live| Some((live.spec.language.clone(), live.spec.heard.as_ref()?.languages()?)))
        };
        let Some((language, languages)) = now else { return };
        if let Err(why) = self.goes_on(recording, language, Some(languages), is_plain).await {
            eprintln!("[echoledger] captions: no translated stream yet ({why}), the one before goes on");
        }
    }

    /// [`Self::speaks`], when the run that hears once its turn has come is one that `counts`.
    async fn goes_on(&self, recording: &str, language: Option<String>, languages: Option<heard::Languages>, counts: impl Fn(&handover::Run) -> bool) -> Result<Option<handover::Changed>, String> {
        let (chain, opener) = {
            let live = self.live.lock().unwrap_or_else(|p| p.into_inner());
            let Some(live) = live.as_ref().filter(|live| live.is_of(recording) && live.hearing().is_some()) else { return Ok(None) };
            // Also while the server said to ask later: that was about the language before.
            let is_translated = live.spec.heard.as_ref().is_some_and(|heard| heard.languages().is_some());
            let spec = RunSpec { language, ..live.spec.clone() };
            let opener = AppOpener { spec, open: live.open.clone(), sign_in: live.sign_in.clone(), anew: Mutex::new(languages.filter(|_| is_translated)) };
            (live.chain.clone(), Arc::new(opener))
        };
        let current = {
            let (live, chain) = (self.live.clone(), chain.clone());
            move || live.lock().unwrap_or_else(|p| p.into_inner()).as_ref().filter(|live| Arc::ptr_eq(&live.chain, &chain)).and_then(Live::hearing).filter(|run| counts(run))
        };
        handover::hand_over_now(opener, chain, current, handover::NowTiming::LANGUAGE, one_stream::HandoverTiming::GRANTS, latency::enabled()).await.map(Some)
    }

    /// The kept sound of `recording` for `spec`'s runs, when the words behind its captions are kept too, and the senders
    /// the capture has for it: those of its stream before, or new ones from `at_ms` on.
    fn kept_call(&self, app: &AppHandle, spec: &mut RunSpec, recording: &str, at_ms: u64) -> Option<[UnboundedSender<Vec<u8>>; 2]> {
        let mut call = self.kept.lock().unwrap_or_else(|p| p.into_inner());
        // Captions that waited for an engine with room ([`Self::keep_for_room`]) go on with what was kept.
        if spec.heard.is_none()
            && let Some(waited) = call.as_ref().filter(|call| call.kept.recording() == recording)
        {
            spec.kept = Some(waited.kept.clone());
            return Some(waited.inputs.clone());
        }
        let Some(heard) = spec.heard.as_ref().filter(|_| sound_waits(recording)) else {
            *call = None;
            return None;
        };
        if call.as_ref().is_none_or(|call| call.kept.recording() != recording) {
            let kept = Arc::new(kept::Kept::new(recording, at_ms).measured_by(heard.sounds().clone()));
            let inputs = [Channel::Mic, Channel::System].map(|channel| {
                let app = app.clone();
                kept.feed(channel, move || app.state::<crate::AppState>().stream.call_wants())
            });
            // From here on, not from the moment a stream is there: what is said while the first one opens is kept too.
            for channel in &spec.channels {
                app.state::<crate::AppState>().capture.set_live_sink(*channel, Some(kept.sink(*channel, inputs[channel.index()].clone())));
            }
            *call = Some(KeptCall { kept, for_room: false, inputs });
        }
        let call = call.as_ref()?;
        spec.kept = Some(call.kept.clone());
        Some(call.inputs.clone())
    }

    /// The stream ends now. `goes_on`: captions still want it, so what is said until the next one opens is kept. Returns
    /// whether it is: the capture keeps its senders then.
    pub fn keep_sound(&self, goes_on: bool) -> bool {
        let mut call = self.kept.lock().unwrap_or_else(|p| p.into_inner());
        if !goes_on {
            *call = None;
        }
        call.iter().for_each(|call| call.kept.park());
        call.is_some()
    }

    /// No engine has room for the captions of `recording`: from now on (`at_ms`) up to a minute of what `sides` say is
    /// kept for the one that has, behind what the capture still has of each (since its last finished line, `ms`). A call
    /// whose words are kept has its sound already. Returns whether it is kept from now on, and was not before.
    pub fn keep_for_room(&self, app: &AppHandle, recording: &str, at_ms: u64, sides: &[(Channel, u64)]) -> bool {
        let mut call = self.kept.lock().unwrap_or_else(|p| p.into_inner());
        if !sound_waits(recording) || call.as_ref().is_some_and(|call| call.kept.recording() == recording) {
            return false;
        }
        // The plan may be carried out on a thread of its own; the sound goes through a task.
        let _within = tauri::async_runtime::handle().inner().enter();
        let kept = Arc::new(kept::Kept::new(recording, at_ms).at_most(kept::FOR_ROOM));
        let inputs = [Channel::Mic, Channel::System].map(|channel| {
            let app = app.clone();
            kept.feed(channel, move || app.state::<crate::AppState>().stream.call_wants())
        });
        for (channel, since) in sides {
            app.state::<crate::AppState>().capture.set_live_sink(*channel, Some(kept.sink_since(*channel, inputs[channel.index()].clone(), *since)));
        }
        *call = Some(KeptCall { kept, for_room: true, inputs });
        true
    }

    /// `kept` is not needed after all. Returns whether it was still the one the capture gives its sound to: captions that
    /// were switched off and on again meanwhile have another one.
    fn let_go(&self, kept: &Arc<kept::Kept>) -> bool {
        let mut call = self.kept.lock().unwrap_or_else(|p| p.into_inner());
        let mine = call.as_ref().is_some_and(|call| Arc::ptr_eq(&call.kept, kept));
        if mine {
            *call = None;
        }
        mine
    }

    /// No next stream is on its way. Nobody `listens` any more, or the wait for an engine with room is over: what was kept
    /// goes. Returns whether the capture has to let go of it too: captions that gave up still listen, but to nothing.
    pub fn forget_kept(&self, listens: bool) -> bool {
        let mut call = self.kept.lock().unwrap_or_else(|p| p.into_inner());
        let waited = call.as_ref().is_some_and(|call| call.for_room);
        if waited || !listens {
            *call = None;
        }
        waited && listens
    }

    /// `to` as the capture takes it, when it is `channel`'s sender of the kept call.
    pub fn kept_sink(&self, channel: Channel, to: &UnboundedSender<Vec<u8>>) -> Option<LiveSink> {
        let call = self.kept.lock().unwrap_or_else(|p| p.into_inner());
        let call = call.as_ref().filter(|call| call.inputs[channel.index()].same_channel(to))?;
        Some(call.kept.sink(channel, to.clone()))
    }

    /// The timelines of run `generation` of the one stream, one per channel; none once another one runs.
    pub fn timelines(&self, generation: u64) -> Vec<(Channel, Arc<handover::Timeline>)> {
        let live = self.live.lock().unwrap_or_else(|p| p.into_inner());
        let run = live.as_ref().filter(|live| live.generation == generation).and_then(|live| live.runs.first());
        run.map(|run| run.sockets.iter().map(|socket| (socket.channel, socket.timeline.clone())).collect()).unwrap_or_default()
    }

    /// Asks every session to terminate (they flush their final turn first).
    pub fn stop(&self) {
        let _ = self.stop_run();
    }

    /// A dictation that is cancelled: it stops, and what still waits of its sound goes to nobody. Whether it had to wait
    /// for an engine, so its words were still to come.
    pub fn cancel(&self) -> bool {
        let waiting = self.waiting.lock().unwrap_or_else(|p| p.into_inner()).take();
        let to_come = waiting.as_ref().is_some_and(|waiting| waiting.holds_its_place());
        if let Some(waiting) = waiting {
            waiting.cancel();
        }
        self.stop();
        to_come
    }

    /// The words of a dictation are still to come ([`Waiting::holds_its_place`]): no other one starts meanwhile.
    pub fn words_to_come(&self) -> bool {
        self.waiting.lock().unwrap_or_else(|p| p.into_inner()).as_ref().is_some_and(|waiting| waiting.holds_its_place())
    }

    /// The person has finished their dictation: it stops. What is returned is this one's own, whatever starts after it.
    pub fn finish(&self) -> Finishing {
        let waiting = self.waiting.lock().unwrap_or_else(|p| p.into_inner()).clone();
        if let Some(waiting) = &waiting {
            waiting.finish();
        }
        Finishing { waiting, closing: self.stop_run() }
    }

    /// The last words of the dictation that `ends`, when it had to wait for an engine: they are waited for here, however
    /// long all of its sound takes. `heard`: words of it have come; one without any may still be refused now. Returned:
    /// whether its box has to say why no word came ([`Waiting::says_why`]).
    pub async fn late_words(&self, ends: Finishing, heard: bool) -> bool {
        let Some(waiting) = ends.waiting else { return false };
        if waiting.may_still_wait(heard)
            && let Some(closing) = &ends.closing
        {
            tokio::select! {
                () = closing.wait(sounds::UNHEARD_MAX + stream::LATE_WORDS) => {}
                _ = waiting.pause(sounds::UNHEARD_MAX + stream::LATE_WORDS) => {}
            }
        }
        let says_why = waiting.says_why();
        // Done: nothing more of it leaves this computer, and no word of it is taken for the next one's. Only this one's
        // place is given back, should a cancel and another start have come meanwhile.
        waiting.cancel();
        let mut held = self.waiting.lock().unwrap_or_else(|p| p.into_inner());
        if held.as_ref().is_some_and(|now| Arc::ptr_eq(now, &waiting)) {
            *held = None;
        }
        says_why
    }

    /// [`Self::stop`], returning the run that was live, to wait for its own last turns ([`Closing::wait`]).
    pub fn stop_run(&self) -> Option<Closing> {
        let live = self.live.lock().unwrap_or_else(|p| p.into_inner()).take()?;
        let open = live.open.clone();
        live.stop();
        Some(Closing(open))
    }

    /// The one stream's Terminate: `end` moves the stream's number on (under this lock) and returns the run it ends;
    /// the run registered here is stopped if it is that one or older, never a newer one.
    pub fn stop_through(&self, end: impl FnOnce() -> u64) {
        let mut live = self.live.lock().unwrap_or_else(|p| p.into_inner());
        let generation = end();
        if live.as_ref().is_some_and(|l| l.generation <= generation)
            && let Some(live) = live.take()
        {
            live.stop();
        }
    }

    /// Waits until every socket has closed (and its run is reported), at most `limit`.
    pub async fn wait_closed(&self, limit: Duration) {
        let deadline = tokio::time::Instant::now() + limit;
        loop {
            let notified = self.idle.notified();
            if self.running.load(Ordering::SeqCst) == 0 {
                return;
            }
            if tokio::time::timeout_at(deadline, notified).await.is_err() {
                return;
            }
        }
    }
}

/// The answer to `ask` for the person the call is with. None: nobody was picked, or the server does not know them for this
/// account, and the stream is asked for as if nobody was.
async fn with_person<T, F, Fut>(person: Option<String>, ask: F) -> Option<AppResult<T>>
where
    F: Fn(Option<String>) -> Fut,
    Fut: Future<Output = AppResult<T>>,
{
    match ask(Some(person?)).await {
        Err(e) if e.code() == Some("client_not_found") => None,
        answer => Some(answer),
    }
}

/// A token from the server for `use_case` and the grants of `channels` (no socket opened yet), Soniox asked for with
/// `fallback` (CA-A9). A refused token comes back as the server's error (`budget_exceeded` also blocks captions until
/// the next config read).
#[allow(clippy::too_many_arguments)]
async fn grants_for(app: &AppHandle, person: Option<String>, use_case: &str, channels: &[Channel], session_id: Option<&str>, language: Option<String>, fallback: bool, refused: Option<String>) -> AppResult<Granted> {
    let state = app.state::<crate::AppState>();
    // The client and the sign-in it is, together: the grant is that sign-in's account's.
    let (api, sign_in) = state.api_signed_in()?;
    let names: Vec<&'static str> = channels.iter().map(|c| c.grant_name()).collect();
    let client_id = state.settings().client_id.clone();
    let session_id = session_id.map(str::to_string);
    let ask = |client: Option<String>| {
        let (api, names, session, language, refused) = (api.clone(), names.clone(), session_id.clone(), language.clone(), refused.clone());
        let use_case = use_case.to_string();
        async move { api.stt_token_with(&use_case, &names, client.as_deref(), session.as_deref(), language.as_deref(), fallback, refused.as_deref()).await }
    };
    let fetched = match with_person(person, &ask).await {
        Some(answer) => answer.map(|token| (token, None)),
        None => crate::net::api::with_client_fallback(client_id, &ask).await,
    };
    let token = match fetched {
        Ok((token, cleared)) => {
            if let Some(client) = cleared {
                crate::actions::forget_client(app, &client);
            }
            token
        }
        Err(e) => {
            if e.code() == Some("budget_exceeded") {
                state.budget_blocked.store(true, Ordering::SeqCst);
                crate::actions::emit_status(app);
            }
            return Err(e);
        }
    };
    if token.mode != "cloud" || token.grants.is_empty() {
        let message = match token.mode.as_str() {
            "off" => CAPTIONS_OFF_IN_ADMIN,
            "on_device" => "The selected engine runs on-device; live captions need a cloud engine.",
            _ => "No live caption credentials were returned.",
        };
        return Err(AppError::msg(message));
    }
    openable(app, use_case, session_id, Granted::of(token, channels, sign_in))
}

/// `granted`, when its sockets may open: for whoever is signed in now, on engines this app speaks. Else it is settled at
/// nothing.
fn openable(app: &AppHandle, use_case: &str, session_id: Option<String>, granted: Granted) -> AppResult<Granted> {
    let state = app.state::<crate::AppState>();
    // Someone signed in or out while it came: settled for the account it was asked for as (held for it), never opened.
    if !still_theirs(&granted.sign_in, &state.signed_in_now()) {
        unopened(app, use_case, session_id, &granted);
        return Err(AppError::msg(ACCOUNT_CHANGED));
    }
    if let Some(why) = unusable(&granted) {
        // No socket will use it: a grant the server keeps is settled at nothing (API 2.0.0-bx).
        if granted.grant_id.is_some() {
            unopened(app, use_case, session_id, &granted);
        }
        return Err(AppError::msg(why));
    }
    Ok(granted)
}

/// A token's grants on the sides asked for (pure): one for another side would hear nothing.
fn grants_on(grants: Vec<crate::net::models::Grant>, channels: &[Channel]) -> Vec<(Channel, crate::net::models::Grant)> {
    let side = |grant: &crate::net::models::Grant| if grant.channel == "client" { Channel::System } else { Channel::Mic };
    grants.into_iter().map(|grant| (side(&grant), grant)).filter(|(channel, _)| channels.contains(channel)).collect()
}

/// Why no socket can open on `granted` (pure): none of its grants is for a side asked for (the admin's "Client only" and
/// a note on the microphone), or an engine this app does not speak. Final, both: a new token would be the same, and each
/// one is a grant.
fn unusable(granted: &Granted) -> Option<&'static str> {
    if granted.grants.is_empty() {
        return Some(CAPTIONS_OFF_IN_ADMIN);
    }
    let unknown = granted.grants.iter().any(|(_, grant)| stream::Protocol::from_grant(grant).is_none());
    unknown.then_some("This live-caption engine is not supported on desktop yet. Choose AssemblyAI or ElevenLabs for live captions.")
}

/// Whether a run of `use_case` listens for a Call Assistant session's names (pure): a recording's live captions only.
pub fn listens_for_terms(use_case: &str) -> bool {
    use_case == "live_captions"
}

/// The feature a provider refused, as `POST /api/v1/stt/refusals` names it. Live Translate is never one: it runs on
/// Soniox, and the server takes no refusals for it.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum RefusalSource {
    Captions,
    Assist,
    Dictation,
}

impl RefusalSource {
    pub const ALL: [Self; 3] = [Self::Captions, Self::Assist, Self::Dictation];

    pub fn as_str(self) -> &'static str {
        match self {
            Self::Captions => "captions",
            Self::Assist => "assist",
            Self::Dictation => "dictation",
        }
    }
}

/// Whether a run's refusals are told to the server: AssemblyAI's only, whose close reasons [`one_stream::refusal_kind`]
/// reads (another engine's ends read differently, and the server counts AssemblyAI's).
pub fn reports_refusals(provider: Option<&str>) -> bool {
    provider == Some("assemblyai")
}

/// The feature a run's use case reports a refusal for (`POST /api/v1/stt/refusals`); none for one that reports none.
pub fn refusal_source(use_case: &str) -> Option<RefusalSource> {
    match use_case {
        "dictation" => Some(RefusalSource::Dictation),
        "live_captions" => Some(RefusalSource::Captions),
        _ => None,
    }
}

/// Tells the server, in the background, that the provider refused a session: its kind and the feature, never the
/// provider's words. A server without the route yet is fine.
pub fn report_refusal(app: &AppHandle, kind: &'static str, source: RefusalSource) {
    let Ok(api) = app.state::<crate::AppState>().api() else { return };
    tauri::async_runtime::spawn(async move {
        if let Err(e) = api.stt_refusal(kind, source.as_str()).await {
            eprintln!("[echoledger] provider refusal not reported ({})", e.code().unwrap_or("error"));
        }
    });
}

/// `caption`: what a provider event became for the windows ([`caption_event`]), and `treat` what is kept of it around a
/// hand-over (`seam`); `probe`: the latency probe (development only), whose word id follows its caption to the window.
fn on_stt_event(app: &AppHandle, channel: Channel, targets: &[&str], record_turns: Option<&str>, caption: Option<CaptionEvent>, treat: seam::Treat, probe: Option<&latency::Probe>) -> heard::Became {
    let became = on_caption(app, channel, targets, record_turns, caption, treat);
    if let Some(probe) = probe
        && let Some(id) = probe.take_unreported()
    {
        app.state::<CaptionHub>().send(targets, CaptionEvent::Probe { id });
        let samples = probe.samples().len();
        if samples % latency::LOG_EVERY_WORDS == 0 {
            eprintln!("[echoledger] {}", probe.summary().line());
        }
    }
    became
}

/// The caption event a provider event becomes for the windows (pure apart from the clock): the speaker and channel
/// of `channel`, a final's times on the recording timeline. None for the session's own events. The latency harness
/// sends these through a [`CaptionHub`] exactly as the app does.
pub fn caption_event(channel: Channel, stream: (u64, Instant), event: &SttEvent) -> Option<CaptionEvent> {
    let speaker = channel.speaker().to_string();
    let index = (channel.index() + 1) as u8;
    match event {
        SttEvent::Partial { text } => Some(CaptionEvent::Partial { speaker, channel: index, text: text.clone() }),
        SttEvent::Final { text, start_ms, end_ms } => {
            let arrived_ms = stream.1.elapsed().as_millis() as u64;
            let (start, end) = captions::turn_times(stream.0, *start_ms, *end_ms, arrived_ms);
            Some(CaptionEvent::Final { speaker, channel: index, text: text.clone(), start_ms: start, end_ms: end })
        }
        // The provider's words are never shown: the run that hears an error says it in its own (`one_stream`).
        // The words behind a caption are no caption (`heard`).
        SttEvent::Error(_) | SttEvent::Started | SttEvent::Terminated | SttEvent::Line(_) | SttEvent::Translated { .. } => None,
    }
}

/// A practice's words (V23-08), as they are kept (`seam`): partials for the card, finals for the relay as the person's
/// answer.
fn practice_heard(app: &AppHandle, channel: Channel, kept: Option<&seam::Said>) {
    let state = app.state::<crate::AppState>();
    let line = match kept {
        Some(seam::Said::Partial(text)) => state.assist.heard_partial(shared::PRACTICE_RUN, channel, text),
        Some(seam::Said::Final(words)) => state.assist.heard_final(shared::PRACTICE_RUN, channel, &words.text, words.start_ms, words.end_ms),
        None => return,
    };
    crate::assist::live::emit_line(app, line);
}

/// `words`, a finished turn of `recording`, into its transcript, where one sentence heard on both channels (the
/// microphone re-hearing the speakers) is kept once, on the side it was said on, judged by each channel's level over
/// each line.
pub(crate) fn push_kept(captions: &mut captions::CaptionBuffer, state: &crate::AppState, recording: &str, channel: Channel, words: &seam::Words) -> Heard {
    let turn = FinalTurn { wall_ms: now_ms(), channel, text: words.text.clone(), start_ms: words.start_ms, end_ms: words.end_ms };
    let levels = |t: &FinalTurn| {
        let (from, to) = echo::heard_span(t);
        state.capture.levels_between(from, to)
    };
    captions.push_heard(recording, turn, levels)
}

/// Live Assist hears every finished turn of its recording that is kept ([`session_hears`]). Screen help hears it too.
fn assist_heard(app: &AppHandle, recording: &str, channel: Channel, words: &seam::Words, heard: &Heard) {
    if let Some(line) = session_hears(&app.state::<crate::AppState>(), recording, channel, words, heard) {
        crate::assist::live::emit_line(app, line);
        crate::assist::screen_help::heard(app, channel, &words.text);
    }
}

/// A finished turn of `recording` for the session of that recording, the microphone's as context; never an echo, and one sent
/// before it was found to be one no longer goes with the session's turns. None: nothing of it is the session's that runs, or the
/// person wants that recording gone.
pub(crate) fn session_hears(state: &crate::AppState, recording: &str, channel: Channel, words: &seam::Words, heard: &Heard) -> Option<crate::assist::Line> {
    let assist = &state.assist;
    if let Heard::Replaced { echo } = heard {
        assist.unheard_final(recording, echo.channel, &echo.text);
    }
    if matches!(heard, Heard::Echo { .. }) || !assist.hears(recording) || crate::assist::live::unwanted(state, recording) {
        return None;
    }
    Some(assist.heard_final(recording, channel, &words.text, words.start_ms, words.end_ms))
}

/// [`session_hears`] for words of `recording` as they come.
pub(crate) fn session_hears_partial(state: &crate::AppState, recording: &str, channel: Channel, text: &str) -> crate::assist::Line {
    if !state.assist.hears(recording) || crate::assist::live::unwanted(state, recording) {
        return crate::assist::Line::default();
    }
    state.assist.heard_partial(recording, channel, text)
}

/// A turn's half that a hand-over cut and nothing followed (`seam`): shown when it came, kept now on its own as any
/// final is. One that turns out to be an echo, or to replace one, takes that line back from the windows. Returns what
/// became of it.
fn keep_cut_half(app: &AppHandle, channel: Channel, targets: &[&str], recording: &str, words: seam::Words) -> Heard {
    if recording == shared::PRACTICE_RUN {
        practice_heard(app, channel, Some(&seam::Said::Final(words)));
        return Heard::Kept;
    }
    if let Some(run) = shared::read_only_run(recording) {
        return crate::read_only::app::cut_half(app, run, channel, &words);
    }
    let state = app.state::<crate::AppState>();
    state.screens.heard(&words.text);
    let heard = push_kept(&mut state.captions.lock().unwrap(), &state, recording, channel, &words);
    assist_heard(app, recording, channel, &words, &heard);
    let running = state.capture.info().map(|i| i.client_ref);
    if !shows_turn(Some(recording), running.as_deref(), state.recording_switch.load(Ordering::SeqCst)) {
        return heard;
    }
    let back = match &heard {
        Heard::Kept => None,
        Heard::Echo { .. } => Some((channel, words.text)),
        Heard::Replaced { echo } => Some((echo.channel, echo.text.clone())),
    };
    if let Some((channel, text)) = back {
        app.state::<CaptionHub>().send(targets, CaptionEvent::Retract { channel: (channel.index() + 1) as u8, text });
    }
    heard
}

/// A caption of `channel` (none: a provider event that is none) for the windows `targets` and, as `treat` says, for
/// what keeps the words of `recording` (none: a dictation's). Returns what became of it.
fn on_caption(app: &AppHandle, channel: Channel, targets: &[&str], recording: Option<&str>, caption: Option<CaptionEvent>, treat: seam::Treat) -> heard::Became {
    let Some(caption) = caption else { return heard::Became::default() };
    // What is kept of it: itself, its turn joined across a hand-over, the in-progress line with the cut half in front,
    // or nothing yet (`seam`). The windows show it as it came.
    let kept = treat.kept(&caption);
    // Practice (V23-08): the person's words on the microphone alone go to Live Assist as their turns, and nowhere else
    // (no recording's captions, no screen moments, no dictation).
    if recording == Some(shared::PRACTICE_RUN) {
        practice_heard(app, channel, kept.as_ref());
        return heard::Became::default();
    }
    // A call that is read only: its words go to its own window (`heard`), and nowhere else either. Nothing of them is kept
    // to copy, to send or to answer.
    if let Some(run) = recording.and_then(shared::read_only_run) {
        return crate::read_only::app::heard(app, run, channel, &caption, kept.as_ref());
    }
    let hub = app.state::<CaptionHub>();
    let state = app.state::<crate::AppState>();
    // Screen moments: "look at this page" in a recording's captions takes a screen (since v1.5).
    if recording.is_some()
        && let Some(said) = &kept
    {
        state.screens.heard(said.text());
    }
    // A recording's last turns once another records (a call that took over from a voice note) are kept with it, never
    // shown under the other's captions; nor do they reach the in-progress filter, which is about what is shown.
    let running = state.capture.info().map(|i| i.client_ref);
    let shows = shows_turn(recording, running.as_deref(), state.recording_switch.load(Ordering::SeqCst));
    let mut heard = Heard::Kept;
    let mut partial = None;
    match (&caption, recording) {
        (CaptionEvent::Partial { text, .. }, Some(recording)) => {
            // Live Assist (1.9.0-e): the other person's words as they come, of its own recording; never the microphone's.
            if let Some(seam::Said::Partial(words)) = &kept {
                let line = session_hears_partial(&state, recording, channel, words);
                crate::assist::live::emit_line(app, line);
            }
            if shows {
                partial = Some(state.captions.lock().unwrap().gate.partial(channel, text));
            }
        }
        (CaptionEvent::Final { text, .. }, Some(recording)) => {
            let kept = match &kept {
                Some(seam::Said::Final(words)) => Some(words),
                _ => None,
            };
            let mut captions = state.captions.lock().unwrap();
            // A cut half waiting for the rest of its turn is shown as a line of its own; it is kept once joined.
            if let Some(words) = kept {
                heard = push_kept(&mut captions, &state, recording, channel, words);
            }
            if shows {
                partial = Some(match &heard {
                    Heard::Echo { .. } => captions.gate.echo(channel, text),
                    _ => {
                        captions.gate.kept(channel);
                        echo::PartialShow::Nothing
                    }
                });
            }
            drop(captions);
            if let Some(words) = kept {
                assist_heard(app, recording, channel, words, &heard);
            }
        }
        (CaptionEvent::Final { text, .. }, None) => state.dictation_text.lock().unwrap().push(text.clone()),
        _ => {}
    }
    if !shows {
        return heard::Became { heard, partial };
    }
    // A turn joined across a hand-over that was an echo: its half shown before goes too.
    if let (Heard::Echo { .. }, seam::Treat::Joined { shown_before, .. }) = (&heard, &treat) {
        hub.send(targets, CaptionEvent::Retract { channel: (channel.index() + 1) as u8, text: shown_before.clone() });
    }
    for event in shown_events(caption, &heard, partial.as_ref()) {
        hub.send(targets, event);
    }
    heard::Became { heard, partial }
}

/// What the caption windows are sent for a caption (pure). A final the echo of the other channel's line is held back,
/// and an in-progress line the echo of system audio's too: each clears its channel's in-progress line only when the
/// gate says it showed the echo's own words (`partial`), never your own. A final that replaces an echo shown before
/// takes that line back first.
pub fn shown_events(caption: CaptionEvent, heard: &Heard, partial: Option<&echo::PartialShow>) -> Vec<CaptionEvent> {
    use echo::PartialShow;
    let clear = |speaker: String, channel: u8| vec![CaptionEvent::Partial { speaker, channel, text: String::new() }];
    match (caption, heard, partial) {
        (CaptionEvent::Final { speaker, channel, .. }, Heard::Echo { .. }, Some(PartialShow::Clear)) => clear(speaker, channel),
        (CaptionEvent::Final { .. }, Heard::Echo { .. }, _) => vec![],
        (CaptionEvent::Partial { speaker, channel, .. }, _, Some(PartialShow::Clear)) => clear(speaker, channel),
        (CaptionEvent::Partial { .. }, _, Some(PartialShow::Nothing)) => vec![],
        (caption, Heard::Replaced { echo }, _) => {
            vec![CaptionEvent::Retract { channel: (echo.channel.index() + 1) as u8, text: echo.text.clone() }, caption]
        }
        (caption, _, _) => vec![caption],
    }
}

/// Whether what is said while `recording`'s stream is away may wait for the next one: never in a call that keeps nothing
/// (`read_only`), whose sound goes to a stream or to nobody.
fn sound_waits(recording: &str) -> bool {
    shared::read_only_run(recording).is_none()
}

/// Whether a turn heard in `recording` shows in the caption windows (pure): one of no recording (dictation's), or of
/// the recording `running` now, or the last ones after a recording stopped. Never another's, and never in the moment a
/// call takes over from a voice note (`switching`: nothing records yet, and the note's late turns are not the call's).
fn shows_turn(recording: Option<&str>, running: Option<&str>, switching: bool) -> bool {
    match (recording, running) {
        (None, _) => true,
        (Some(heard), Some(now)) => heard == now,
        (Some(_), None) => !switching,
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_call_that_keeps_nothing_keeps_no_sound_between_two_streams() {
        assert!(sound_waits("rec-1"), "a call with Madad: what is said in a break comes late, but it comes");
        assert!(!sound_waits(&shared::read_only_name(3)));
        // Asked before any sound is kept.
        let code = include_str!("mod.rs");
        let call = &code[code.find("fn kept_call(").unwrap()..];
        assert!(call.find("spec.heard.as_ref().filter(|_| sound_waits(recording)) else {").unwrap() < call.find("kept::Kept::new(").unwrap());
    }

    #[tokio::test]
    async fn the_sound_of_a_wait_is_gone_with_it() {
        let live = LiveCaptions::default();
        let keep = |for_room: bool| {
            let kept = Arc::new(kept::Kept::new("rec-1", 0));
            let gone = Arc::downgrade(&kept);
            let inputs = [Channel::Mic, Channel::System].map(|channel| kept.feed(channel, || true));
            *live.kept.lock().unwrap() = Some(KeptCall { kept, for_room, inputs });
            gone
        };
        // The recording ended, or captions were switched off, while they waited; and captions that gave up.
        for (for_room, listens, capture_too) in [(true, false, false), (true, true, true), (false, false, false)] {
            let gone = keep(for_room);
            assert_eq!(live.forget_kept(listens), capture_too);
            // Its tasks end with the last sender.
            for _ in 0..100 {
                tokio::task::yield_now().await;
            }
            assert!(gone.upgrade().is_none(), "for room: {for_room}, listens: {listens}");
        }
        // The server's answer needs no sound from before it: it goes, but never what a newer start keeps.
        let old = keep(true).upgrade().unwrap();
        let new = keep(true);
        assert!(!live.let_go(&old));
        assert!(live.let_go(&new.upgrade().unwrap()));
        assert!(live.kept.lock().unwrap().is_none());
        // A call whose words are kept: its own sound stays while somebody listens.
        let kept = keep(false);
        assert!(!live.forget_kept(true));
        assert!(kept.upgrade().is_some());
    }

    /// The languages themselves: `hearing::app`; that they stay its own: `tests/stt_heard.rs`.
    #[test]
    fn a_call_that_is_read_only_asks_with_its_own_languages_and_its_window_hears_of_each_hand_over() {
        let code = include_str!("mod.rs");
        let of = |name: &str| code[code.find(name).unwrap()..].split("\n    }\n").next().unwrap();
        let heard = of("fn heard(&self, app: &AppHandle");
        assert!(heard.contains("if read_only { heard.with_languages(crate::hearing::app::read_only_translated(recording, state.settings().transcription_language.as_deref())) } else { heard };"), "{heard}");
        assert!(heard.contains("read_only) = (app.clone(), shared::read_only_run(recording).is_some());"));
        // Its record goes by the same two languages: the engine never says into which one it translated.
        let record = include_str!("../madad/mod.rs");
        let record = record[record.find("fn read_now(").unwrap()..].split("\n}\n").next().unwrap();
        assert!(record.contains("let reads = languages::reads(&read.name);") && record.contains(".transcription_language,"), "{record}");
        let took_over = of("fn took_over(&self, next: &handover::Run)");
        assert!(took_over.contains("and_then(shared::read_only_run).is_some() {\n            crate::read_only::app::stream_changed(&self.spec.app);"), "{took_over}");
    }

    /// The ticket of a call goes by the stream that hears it now (`madad::call::Here::names_language`), so whoever begins to hear
    /// says so: the first run once all of its sockets hear, and each one that takes over.
    #[test]
    fn a_call_hears_which_stream_hears_it_now() {
        let code = include_str!("mod.rs");
        let of = |name: &str| code[code.find(name).unwrap()..].split("\n    }\n").next().unwrap();
        assert!(of("fn spawn_run(").contains("if news == handover::StartNews::All {\n                            crate::madad::others_hear();"));
        assert!(of("fn took_over(&self, next: &handover::Run)").ends_with("        crate::madad::others_hear();"));
        assert!(of("fn spawn_run(").contains("heard.ear_of(channel, run.serial, engine)"), "its lines say whose they are");
        assert!(of("fn fresh_grant(").contains("run.translates.store(next.translated, Ordering::SeqCst);"), "another token may be one for plain captions");
        let names = of("pub fn names_languages(&self, recording: &str)");
        assert!(names.contains("filter(|live| live.is_of(recording))?.hearing()?.names_languages()"), "{names}");
        let app = include_str!("../hearing/app.rs");
        assert!(app.contains("self.0.state::<AppState>().live.names_languages(recording)") && app.contains("choice.names(names);"));
    }

    #[tokio::test]
    async fn a_stream_is_asked_for_with_the_person_of_the_call_and_without_them_only_when_the_server_does_not_know_them() {
        async fn asks(person: Option<&str>, answers: Result<&'static str, (u16, &'static str)>) -> (Option<Result<&'static str, Option<String>>>, Vec<String>) {
            let asked = Mutex::new(Vec::new());
            let answer = with_person(person.map(str::to_owned), |person| {
                asked.lock().unwrap().push(person.unwrap());
                async move { answers.map_err(|(status, code)| AppError::Server { status, code: Some(code.into()), message: "No".into(), retry_after_secs: None }) }
            })
            .await;
            (answer.map(|answer| answer.map_err(|e| e.code().map(str::to_owned))), asked.into_inner().unwrap())
        }
        let once = vec!["f-1".to_owned()];
        assert_eq!(asks(None, Ok("a stream")).await, (None, vec![]), "nobody was picked: as always");
        assert_eq!(asks(Some("f-1"), Ok("a stream")).await, (Some(Ok("a stream")), once.clone()));
        assert_eq!(asks(Some("f-1"), Err((404, "client_not_found"))).await, (None, once.clone()), "of another account, or deleted: as always");
        assert_eq!(asks(Some("f-1"), Err((402, "budget_exceeded"))).await, (Some(Err(Some("budget_exceeded".into()))), once), "any other no is the answer, and nobody asks twice");
    }

    #[test]
    fn both_ways_to_a_stream_ask_for_the_person_of_the_call_anew_each_time_before_the_project_of_the_settings() {
        let src = include_str!("mod.rs");
        let of = |start: &str| src[src.find(start).unwrap()..].split("\n    }\n").next().unwrap().split("\n}\n").next().unwrap();
        for (way, asks) in [("async fn translated_grants(&self)", "api.call_ear("), ("async fn grants_for(", "api.stt_token_with(")] {
            let way = of(way);
            let person = way.find("with_person(person, &ask).await").unwrap_or_else(|| panic!("the person first: {way}"));
            assert!(way.find(asks).unwrap() < person, "{way}");
            assert!(way[person..].contains("None => "), "then as always: {way}");
        }
        assert!(of("async fn translated_grants(&self)").contains("let (person, project) = (self.person(), "));
        // A picked language is asked for again while there is no room (`tests/madad_languages.rs`), a start of captions never.
        let translated = of("async fn translated_grants(&self)");
        assert!(translated.contains("let waits: &[Duration] = if self.anew.is_some() { &heard::ASK_SOON } else { &[] };\n        match heard::with_patience(waits, ask).await? {"), "{translated}");
        assert!(of("async fn grants(&self, fallback: bool)").contains("grants_for(&self.app, self.person(), "));
        // A dictation and the speech of a practice have nobody.
        assert!(of("fn person(&self)").contains("self.record_turns.as_deref().filter(|_| self.use_case == \"live_captions\")?;"));
    }

    #[test]
    fn a_recording_s_turn_shows_only_while_it_records_and_never_in_a_call_s_takeover_gap() {
        assert!(shows_turn(None, None, false), "dictation's own");
        assert!(shows_turn(None, Some("call"), true));
        assert!(shows_turn(Some("call"), Some("call"), false), "the recording now");
        assert!(!shows_turn(Some("note"), Some("call"), false), "a note's last turns under the call's captions");
        assert!(shows_turn(Some("note"), None, false), "its last turns after Stop");
        // A call takes over from a voice note: nothing records for a moment, and the note's late turns are still not
        // the call's to show.
        assert!(!shows_turn(Some("note"), None, true));
        let on_caption = &include_str!("mod.rs")[include_str!("mod.rs").find("fn on_caption(").unwrap()..];
        assert!(on_caption.contains("state.recording_switch.load(Ordering::SeqCst)"), "the gap is read in on_caption");
    }

    #[test]
    fn the_in_progress_filter_hears_only_the_words_shown() {
        // Another recording's late words never show here: the gate is left as it was, or it would hold back, or clear,
        // the words of the recording now.
        let src = include_str!("mod.rs");
        let on_caption = &src[src.find("fn on_caption(").unwrap()..src.find("pub fn shown_events(").unwrap()];
        let shows = on_caption.find("let shows = ").expect("whether the turn shows is known first");
        for call in ["gate.partial(", "gate.echo(", "gate.kept("] {
            let at = on_caption.find(call).unwrap_or_else(|| panic!("{call}"));
            assert!(shows < at, "{call} after the turn is known to show");
            let guard = on_caption[..at].rfind("if shows {").unwrap_or_else(|| panic!("{call} only when it shows"));
            assert!(guard > shows && !on_caption[guard..at].contains("\n    }\n"), "{call} inside that guard");
        }
    }

    #[test]
    fn a_run_whose_sockets_never_opened_reports_nothing_used_so_the_server_closes_its_grant() {
        let at = "2026-12-23T04:00:00Z";
        let never = [SessionUsage::default(); 2];
        let report = usage_report("r1", "live_captions", "assemblyai", Some("s1".into()), Some("G1".into()), &never, at).expect("a report of 0 ms");
        assert_eq!((report.streamed_ms, report.channels), (0, 2));
        assert_eq!((report.use_case.as_str(), report.provider.as_str(), report.session_id.as_deref()), ("live_captions", "assemblyai", Some("s1")));
        assert_eq!((report.report_id.as_str(), report.grant_id.as_deref()), ("r1", Some("G1")), "it names its token's grant (API 2.0.0-bx)");
        // A socket that opened: its own time, as before (the one that never did adds nothing).
        let one = [SessionUsage { open_ms: 4_000, provider_session_s: None, ..SessionUsage::default() }, SessionUsage::default()];
        let report = usage_report("r2", "dictation", "soniox", None, None, &one, at).unwrap();
        assert_eq!((report.streamed_ms, report.channels, report.grant_id), (4_000, 1, None));
        // No grant: nothing to close.
        assert!(usage_report("r3", "live_captions", "", None, None, &never, at).is_none());
        assert!(usage_report("r4", "live_captions", "assemblyai", None, None, &[], at).is_none());
    }

    #[test]
    fn a_token_s_grant_is_read_and_named_by_the_0_ms_report_of_a_run_that_never_streamed() {
        use crate::net::models::{Grant, SttTokenResponse};
        let token: SttTokenResponse = serde_json::from_value(serde_json::json!({
            "provider": "assemblyai", "mode": "cloud", "expires_at": null, "grants": [], "grant_id": "01JGRANT00000000000000000A"
        }))
        .unwrap();
        assert_eq!(token.grant_id.as_deref(), Some("01JGRANT00000000000000000A"));
        let older: SttTokenResponse = serde_json::from_value(serde_json::json!({"provider": "assemblyai", "mode": "cloud", "expires_at": null})).unwrap();
        assert_eq!(older.grant_id, None, "a server that keeps no grant");
        // A run that ended while its token came: 0 ms on both channels, its grant named (one token, one grant).
        let at = "2026-12-23T04:00:00Z";
        let granted = Granted { provider: Some("assemblyai".into()), grants: vec![(Channel::Mic, Grant::default()), (Channel::System, Grant::default())], grant_id: token.grant_id, sign_in: crate::owner::SignIn::default(), translated: false, other_engine: None, falls_back: false, keeps_sound: false };
        let report = unopened_report("live_captions", Some("s1".into()), &granted, at).expect("its report");
        assert_eq!((report.streamed_ms, report.channels, report.grant_id.as_deref()), (0, 2, Some("01JGRANT00000000000000000A")));
        assert_eq!(serde_json::to_value(&report).unwrap()["grant_id"], "01JGRANT00000000000000000A");
        // None: left out of what is sent, so the server matches it by time as before.
        let older = Granted { grant_id: None, ..granted };
        let sent = serde_json::to_value(unopened_report("live_captions", Some("s1".into()), &older, at).unwrap()).unwrap();
        assert!(sent.get("grant_id").is_none(), "{sent}");
        assert_eq!(sent["streamed_ms"], 0);
    }

    #[test]
    fn a_token_for_the_other_side_alone_is_settled_once_and_never_asked_for_again() {
        // The admin's "Client only" and a note on the microphone: a server that answers with the client's side only.
        let token: crate::net::models::SttTokenResponse = serde_json::from_value(serde_json::json!({
            "provider": "assemblyai", "mode": "cloud", "expires_at": null, "grant_id": "G-CLIENT",
            "grants": [{"channel": "client", "transport": "websocket", "protocol": "assemblyai_v3", "ws_url": "wss://example.test/ws"}]
        }))
        .unwrap();
        let on = |channels: &[Channel]| Granted { provider: token.provider.clone(), grants: grants_on(token.grants.clone(), channels), grant_id: token.grant_id.clone(), sign_in: crate::owner::SignIn::default(), translated: false, other_engine: None, falls_back: false, keeps_sound: false };
        let call = on(&[Channel::Mic, Channel::System]);
        assert_eq!((call.grants.len(), call.grants[0].0, unusable(&call)), (1, Channel::System, None), "a call hears the client");

        let note = on(&[Channel::Mic]);
        assert_eq!(unusable(&note), Some(CAPTIONS_OFF_IN_ADMIN));
        let report = unopened_report("live_captions", Some("s1".into()), &note, "2026-12-25T17:00:00Z").expect("its 0 ms report");
        assert_eq!((report.streamed_ms, report.channels, report.grant_id.as_deref()), (0, 1, Some("G-CLIENT")));
        assert_eq!(shared::open_failure(&AppError::msg(CAPTIONS_OFF_IN_ADMIN)), shared::OpenFailure::Note(Some(CAPTIONS_OFF_IN_ADMIN.into())), "the plan gives up: no second token");
        let src = include_str!("mod.rs");
        let asks = &src[src.find("async fn grants_for(").unwrap()..src.find("fn grants_on(").unwrap()];
        let refused = &asks[asks.find("if let Some(why) = unusable(&granted) {").expect("asked before a run opens")..];
        assert!(refused.find("unopened(app, use_case, session_id, &granted);") < refused.find("return Err(AppError::msg(why));"), "{refused}");
        assert!(refused.find("return Err(AppError::msg(why));") < refused.find("Ok(granted)"), "{refused}");
    }

    #[test]
    fn a_run_s_checkpoints_and_its_final_report_share_one_report_id_and_its_token_s_grant() {
        use futures_util::FutureExt;
        let at = "2026-12-23T04:00:00Z";
        let mut run = RunUsage::new("live_captions".into(), Some("s1".into()), "assemblyai".into(), Some("G1".into()), crate::owner::SignIn::default(), 2);
        assert!(run.checkpoint(at).is_none(), "nothing streamed yet: nothing to keep");
        // The system audio's socket opened 40 s ago.
        run.clock(1).opened_at(Instant::now() - Duration::from_secs(40));
        let first = run.checkpoint(at).expect("a checkpoint while it streams");
        assert_eq!((first.grant_id.as_deref(), first.channels, first.session_id.as_deref(), first.ended_at.as_str()), (Some("G1"), 1, Some("s1"), at));
        assert!((40_000..45_000).contains(&first.streamed_ms), "streamed so far: {first:?}");
        // The microphone's opened too, later.
        run.clock(0).opened_at(Instant::now() - Duration::from_secs(10));
        let second = run.checkpoint(at).unwrap();
        assert_eq!((second.report_id.as_str(), second.channels), (first.report_id.as_str(), 2));
        assert!(second.streamed_ms >= first.streamed_ms);
        // The microphone's ends first: as it ended; the other still so far.
        assert!(run.finish_one(0, SessionUsage { open_ms: 10_000, provider_session_s: None, ..SessionUsage::default() }).is_none());
        let third = run.checkpoint(at).unwrap();
        assert_eq!((third.report_id.as_str(), third.channels), (first.report_id.as_str(), 2));
        assert!(third.streamed_ms >= 40_000, "{third:?}");
        // The last socket's end: the run's report, under the same id, naming the same grant; no checkpoint after it.
        let last = run.finish_one(1, SessionUsage { open_ms: 41_000, provider_session_s: Some(42), ..SessionUsage::default() }).expect("the run's report");
        assert_eq!((last.report_id.as_str(), last.grant_id.as_deref(), last.streamed_ms, last.channels), (first.report_id.as_str(), Some("G1"), 42_000, 2));
        assert!(run.checkpoint(at).is_none(), "its report is on its way");
        assert!(run.ended.notified().now_or_never().is_some(), "its checkpoints are told to stop");
        // Another run: another id.
        assert_ne!(RunUsage::new("dictation".into(), None, "soniox".into(), None, crate::owner::SignIn::default(), 1).report_id, first.report_id);
        // A run's checkpoints read its sockets' own clocks: the one a socket sets as it opens.
        let socket_clock = Arc::new(stream::OpenClock::default());
        let shared = RunUsage::new("live_captions".into(), None, "assemblyai".into(), Some("G2".into()), crate::owner::SignIn::default(), 0).with_clocks(vec![socket_clock.clone()]);
        assert!(shared.checkpoint(at).is_none());
        socket_clock.opened_at(Instant::now() - Duration::from_secs(5));
        assert!(shared.checkpoint(at).is_some_and(|c| c.streamed_ms >= 5_000 && c.channels == 1), "the socket's opening is the run's");
        // In the app: each socket sets its clock, the run is checkpointed while it streams, and its last socket's end
        // sends the final report (which drops the checkpoint); a checkpoint is kept under the run's lock, never after
        // the run ended.
        let src = include_str!("mod.rs");
        let spawn = &src[src.find("    fn spawn_run(").unwrap()..src.find("    /// Socket `index` of `run` asks this when its token ran out").unwrap()];
        for step in ["spawn_checkpoints(usage.clone(), sink.clone());", ".with_clock(run.sockets[index].clock.clone())", "let clocks = sockets.iter().map(|socket| socket.clock.clone()).collect();", ".with_clocks(clocks)"] {
            assert!(spawn.contains(step), "{step}");
        }
        let socket = &src[src.find("fn spawn_socket(").unwrap()..src.find("impl LiveCaptions {").unwrap()];
        for step in ["(run_usage.finish_one(index, usage), run_usage.sign_in.clone())", "sink.send(UsageStep::Final(report, sign_in));"] {
            assert!(socket.contains(step), "{step}");
        }
        let ticker = &src[src.find("fn spawn_checkpoints(").unwrap()..src.find("/// The PCM senders of a run's sockets").unwrap()];
        let locked = ticker.find("let run = run.lock()").expect("under the run's lock");
        let finished = ticker.find("if run.finished() {").expect("never after the run ended");
        assert!(locked < finished && finished < ticker.find("sink.send(UsageStep::Checkpoint(report, run.sign_in.clone()));").unwrap(), "{ticker}");
        // The run is the account's its token was asked for as.
        assert!(spawn.contains("granted.grant_id.clone(), granted.sign_in.clone(), 0).with_clocks(clocks)"), "{spawn}");
    }

    #[test]
    fn a_token_that_comes_after_someone_else_signed_in_is_settled_for_the_account_it_was_asked_for_as() {
        use crate::net::models::Grant;
        use crate::net::sync::paths;
        use crate::net::uploader::UsageQueue;
        use crate::owner::{Owner, SignIn};
        const SERVER: &str = "https://ledger.example.test";
        let a = Owner::new(SERVER, Some("ayesha@example.test"));
        let b = Owner::new(SERVER, Some("sara@example.test"));
        let unknown = Owner::new(SERVER, None);
        let at = |number, owner: &Owner| SignIn { number, signed_in: true, owner: Some(owner.clone()) };
        // Asked for as Ayesha (the client and the sign-in read together); Sara signed in before it came.
        assert!(!still_theirs(&at(1, &a), &at(2, &b)), "someone else: nothing opens");
        assert!(still_theirs(&at(1, &a), &at(1, &a)));
        assert!(still_theirs(&at(1, &a), &at(2, &a)), "signed out and in again as Ayesha");
        assert!(still_theirs(&at(1, &unknown), &at(1, &a)), "the same sign-in, its account read meanwhile");
        // An account not known is never taken for the one signed in since: only a positive match goes on.
        assert!(!still_theirs(&at(1, &unknown), &at(2, &a)), "someone signed in while it came, the account it was asked as not known");
        assert!(!still_theirs(&at(1, &unknown), &at(2, &unknown)));
        assert!(!still_theirs(&at(1, &a), &at(2, &Owner::new("https://other.example.test", Some("ayesha@example.test")))), "another server");
        // Signed out while it came: nobody is signed in, though the account is still named (account.json is kept until
        // the next sign-in), so neither its number nor its email lets the grant go on.
        let signed_out = |number| SignIn { number, signed_in: false, owner: Some(a.clone()) };
        assert!(!still_theirs(&at(1, &a), &signed_out(2)), "a sign-out while the token was in flight: not adopted");
        assert!(!still_theirs(&at(1, &a), &signed_out(1)), "nobody signed in: never a match");
        assert!(still_theirs(&at(1, &a), &at(3, &a)), "Ayesha signed in again before it came");
        // Its grant is settled at 0 ms for Ayesha: held for her, never in the queue Sara's token sends.
        let data = tempfile::tempdir().unwrap();
        let dir = data.path();
        b.save(dir).unwrap();
        let granted = Granted { provider: Some("assemblyai".into()), grants: vec![(Channel::Mic, Grant::default())], grant_id: Some("G-A".into()), sign_in: at(1, &a), translated: false, other_engine: None, falls_back: false, keeps_sound: false };
        let report = unopened_report("live_captions", Some("s1".into()), &granted, "2026-12-23T04:00:00Z").unwrap();
        let (owner, switched) = crate::owner::whose(&granted.sign_in, &at(2, &b), None);
        crate::net::uploader::finish_report(dir, report, owner.as_ref(), Some(&b), switched).unwrap();
        assert!(UsageQueue::load(&paths::usage(dir)).items.is_empty(), "nothing of Ayesha's goes with Sara's token");
        // Ayesha signs in again: her grant's report is hers to send.
        assert!(crate::owner::hand_over(dir, Some(&b), &a, true).unwrap());
        let queued = UsageQueue::load(&paths::usage(dir)).items;
        assert_eq!((queued.len(), queued[0].grant_id.as_deref(), queued[0].streamed_ms), (1, Some("G-A"), 0));
        // In the app: the client and the sign-in are read together before the token is asked for, and the sign-in again
        // once it came; another sign-in's grant is settled and the run never starts.
        let src = include_str!("mod.rs");
        let asks = &src[src.find("async fn grants_for(").unwrap()..src.find("pub fn listens_for_terms(").unwrap()];
        let read = asks.find("let (api, sign_in) = state.api_signed_in()?;").expect("together");
        let fetched = asks.find("api.stt_token_with(").unwrap();
        let check = asks.find("if !still_theirs(&granted.sign_in, &state.signed_in_now()) {").expect("checked once it came");
        assert!(read < fetched && fetched < check, "{asks}");
        let settled = &asks[check..];
        assert!(settled.find("unopened(app, use_case, session_id, &granted);") < settled.find("return Err(AppError::msg(ACCOUNT_CHANGED));"), "{settled}");
        assert_eq!(shared::open_failure(&AppError::msg(ACCOUNT_CHANGED)), shared::OpenFailure::Dropped, "the stream asks again, as after a lost connection");
    }

    #[test]
    fn a_run_that_ends_while_its_token_comes_reports_its_grant_too() {
        let src = include_str!("mod.rs");
        let start = &src[src.find("pub async fn start_shared(").unwrap()..];
        let stale = &start[..start.find("return Err(AppError::msg(shared::STALE_RUN));").expect("the stale run's return")];
        let check = stale.rfind("if !stream.is_current(generation) {").expect("the check");
        assert!(stale[check..].contains("unopened(app, &spec.token_use_case, spec.token_session.clone(), &granted)"), "its 0 ms report is queued before it returns");
    }

    #[test]
    fn a_run_that_takes_over_is_never_news_to_the_stream_and_its_grant_is_its_own() {
        // API 2.0.0-by: the hand-over counts no reconnect and sends no status. The stream hears a Begin only from the
        // chain's first run, an end only from the run hearing now; dictation's plain lines likewise.
        let src = include_str!("mod.rs");
        let spawn = &src[src.find("    fn spawn_run(").unwrap()..src.find("    /// Socket `index` of `run` asks this when its token ran out").unwrap()];
        assert!(spawn.contains("handover::StartNews::All => stream.started(&app, hooks.generation),"));
        assert!(spawn.contains("handover::StartNews::Some => stream.started_some(&app, hooks.generation),"));
        assert!(spawn.contains("handover::StartNews::Quiet => {}"));
        assert!(spawn.contains("if spec.hooks.is_none() && run.chain.is_current(run.serial) {"), "a dictation's error line only from the run hearing");
        assert!(spawn.contains("if let Some(result) = result {\n                    end(result);"), "{spawn}");
        let socket = &src[src.find("fn spawn_socket(").unwrap()..src.find("impl LiveCaptions {").unwrap()];
        assert!(socket.contains("let reported = run.socket_ended();\n        ended(reported.then_some(result), usage.unheard);"), "{socket}");
        // Every start opens its chain's first run and hands it over; the next token is asked for as the run's was.
        for start in ["pub async fn start(", "pub async fn start_shared("] {
            let body = &src[src.find(start).unwrap()..];
            let body = &body[..body.find("\n    }\n").unwrap()];
            assert!(body.contains("spec.open_first(granted, base_offset_ms, names, asked_at);") && body.contains("spec.hand_over(&entry, sign_in);"), "{start}");
        }
        let next = &src[src.find("    fn open_next(").unwrap()..src.find("    fn list(").unwrap()];
        assert!(next.contains("let fallback = spec.hooks.as_ref().is_some_and(|h| h.fallback) && run.provider == \"soniox\";"));
        assert!(next.contains("let granted = spec.grants(fallback).await"));
        assert!(next.contains("if !still_theirs(&sign_in, &granted.sign_in) {"), "never another account's token");
        assert!(next.contains("Ok(spec.spawn_run(granted, run.chain.clone(), false, &timelines, names, open, asked_at))"));
        // A token that ran out before the run's sockets opened: one new token for the run, the first grant settled.
        let fresh = &src[src.find("    fn fresh_grant(").unwrap()..src.find("/// What the hand-over asks of the app").unwrap()];
        let settled = fresh.find("unopened(&spec.app, &spec.token_use_case, spec.token_session.clone(), &first);").expect("the first grant at nothing");
        assert!(fresh.find("if run.any_started() {").unwrap() < settled && settled < fresh.find("usage.lock().unwrap_or_else(|p| p.into_inner()).grant_id = next.grant_id.clone();").unwrap());
    }

    #[test]
    fn a_turn_a_hand_over_cuts_is_kept_once_by_everything_that_keeps_turns_and_shown_as_it_came() {
        let src = include_str!("mod.rs");
        // Every caption of a run goes through its chain's seams; what waited for a socket is kept before its end goes
        // anywhere (and before a stop waiting for its last turns hears it closed).
        let spawn = &src[src.find("    fn spawn_run(").unwrap()..src.find("    /// Socket `index` of `run` asks this when its token ran out").unwrap()];
        let seam = spawn.find("run.chain.seams.hear(channel, run.serial, said, Instant::now(), |treat| {").expect("through its seam");
        let heard = spawn.find("on_stt_event(&app, channel, spec.targets, spec.record_turns.as_deref(), caption, treat, event_probe.as_deref())").expect("then on");
        assert!(seam < heard && !spawn[seam..heard].contains("});"), "under the seam's lock");
        let ended = spawn.find("seams.ended(channel, serial);").expect("the socket's end at its seam");
        assert!(ended < spawn.find("if let Some(result) = result {").unwrap() && ended < spawn.find("open.closed_one();").unwrap());
        // A run that was stopped before its engine had heard all that waited is a break for the call's record, as a lost one is.
        assert!(spawn.contains("ear.ended(result.as_ref().is_some_and(|result| result.is_err() || unheard));"));
        // Only a chain whose finals are kept holds: a dictation joins its words itself.
        let first = &src[src.find("    fn open_first(").unwrap()..src.find("    fn hand_over(").unwrap()];
        assert!(first.contains("if let Some(recording) = self.record_turns.clone() {") && first.contains("chain.seams.keep_with("));
        // Everything that keeps turns hears what is kept, never the caption as it came; the windows and a dictation do.
        let on_caption = &src[src.find("fn on_caption(").unwrap()..src.find("pub fn shown_events(").unwrap()];
        assert!(on_caption.contains("let kept = treat.kept(&caption);"));
        assert!(on_caption.contains("practice_heard(app, channel, kept.as_ref());"));
        assert!(on_caption.contains("&& let Some(said) = &kept\n    {\n        state.screens.heard(said.text());"));
        assert!(on_caption.contains("if let Some(seam::Said::Partial(words)) = &kept {\n                let line = session_hears_partial(&state, recording, channel, words);"));
        assert!(on_caption.contains("if let Some(words) = kept {\n                heard = push_kept(&mut captions, &state, recording, channel, words);"));
        assert!(on_caption.contains("if let Some(words) = kept {\n                assist_heard(app, recording, channel, words, &heard);"));
        assert!(on_caption.contains("(CaptionEvent::Final { text, .. }, None) => state.dictation_text.lock().unwrap().push(text.clone()),"));
        for call in ["heard_final(", "push_heard(", "screen_help::heard(", "unheard_final("] {
            assert!(!on_caption.contains(call), "{call} only through what is kept");
        }
        // A cut half nothing followed is kept as any final is, and taken back from the windows when it was an echo.
        let half = &src[src.find("fn keep_cut_half(").unwrap()..src.find("fn on_caption(").unwrap()];
        for step in ["practice_heard(app, channel, Some(&seam::Said::Final(words)));", "state.screens.heard(&words.text);", "push_kept(&mut state.captions.lock().unwrap(), &state, recording, channel, &words);", "assist_heard(app, recording, channel, &words, &heard);", "CaptionEvent::Retract {"] {
            assert!(half.contains(step), "{step}");
        }
    }

    #[tokio::test]
    async fn a_stopped_run_waits_for_its_own_last_turns_not_for_the_next_run_s() {
        // A voice note's captions close while a call's already run: the note waits for its own sockets only.
        let note = Arc::new(RunOpen::default());
        note.opened();
        let call = Arc::new(RunOpen::default());
        call.opened(); // never closes here
        let closing = Closing(note.clone());
        let started = Instant::now();
        tokio::spawn(async move {
            tokio::time::sleep(Duration::from_millis(30)).await;
            note.closed_one();
        });
        closing.wait(Duration::from_secs(3)).await;
        assert!(started.elapsed() < Duration::from_secs(1), "its own sockets closed: {:?}", started.elapsed());
        assert_eq!(call.sockets.load(Ordering::SeqCst), 1, "the call's still runs");
        // One with nothing open returns at once.
        Closing(Arc::new(RunOpen::default())).wait(Duration::from_secs(3)).await;
    }
}
