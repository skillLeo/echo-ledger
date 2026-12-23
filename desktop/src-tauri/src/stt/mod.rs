//! Live captions controller: mints a token from the server (never holds provider keys), opens one provider
//! session per channel, and fans caption events out to the overlay and main window. Every run (sockets opened
//! together, closed by stop, pause or the end of the recording) is reported once to `usage.json` (A5.4).

pub mod captions;
pub mod echo;
pub mod latency;
pub mod one_stream;
pub mod practice_mic;
pub mod protocol;
pub mod shared;
pub mod stream;
pub mod terms;

use std::sync::atomic::{AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant, SystemTime, UNIX_EPOCH};

use tauri::{AppHandle, Manager};
use tokio::sync::Notify;
use tokio::sync::mpsc::{UnboundedSender, unbounded_channel};
use tokio::sync::watch;

use crate::audio::types::Channel;
use crate::error::{AppError, AppResult};
use crate::net::models::UsageReport;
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
/// of counting it at its full length (API 2.0.0-bf). `None` with no grant: no provider, or no socket asked for.
pub fn usage_report(use_case: &str, provider: &str, session_id: Option<String>, sockets: &[SessionUsage], ended_at: &str) -> Option<UsageReport> {
    if sockets.is_empty() || provider.is_empty() {
        return None;
    }
    let opened: Vec<&SessionUsage> = sockets.iter().filter(|s| s.opened()).collect();
    const MAX_STREAMED_MS: u64 = 86_400_000; // docs/API.md: 0-86 400 000 per channel
    let streamed_ms = opened.iter().map(|s| s.streamed_ms()).max().unwrap_or(0).min(MAX_STREAMED_MS);
    let channels = if opened.is_empty() { sockets.len() } else { opened.len() };
    Some(UsageReport {
        report_id: uuid::Uuid::new_v4().to_string(),
        use_case: use_case.to_string(),
        provider: provider.to_string(),
        session_id,
        streamed_ms,
        channels: channels.clamp(1, 2) as u8,
        ended_at: ended_at.to_string(),
    })
}

/// Queues the 0 ms report of a grant no socket will use (a run that ended while its token came), so the server closes
/// it at nothing.
fn unopened(app: &AppHandle, use_case: &str, session_id: Option<String>, granted: &Granted) {
    let sockets = vec![SessionUsage::default(); granted.grants.len()];
    let provider = granted.provider.clone().unwrap_or_default();
    if let Some(report) = usage_report(use_case, &provider, session_id, &sockets, &chrono::Utc::now().to_rfc3339())
        && let Err(e) = crate::actions::queue_usage_report(app, report)
    {
        eprintln!("[echoledger] usage report not queued: {e}");
    }
}

/// Sockets of one run and what they reported so far.
struct RunUsage {
    use_case: String,
    provider: String,
    session_id: Option<String>,
    expected: usize,
    done: Vec<SessionUsage>,
}

impl RunUsage {
    /// Records one socket; returns the run's report once every socket has ended.
    fn finish_one(&mut self, usage: SessionUsage) -> Option<UsageReport> {
        self.done.push(usage);
        if self.done.len() < self.expected {
            return None;
        }
        usage_report(&self.use_case, &self.provider, self.session_id.clone(), &self.done, &chrono::Utc::now().to_rfc3339())
    }
}

struct Live {
    stops: Vec<watch::Sender<bool>>,
    provider: Option<String>,
    /// The one stream's run this is (`shared::SharedStream`); 0 for dictation.
    generation: u64,
    /// Its sockets still open, to wait for its own last turns ([`Closing`]).
    open: Arc<RunOpen>,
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
struct Granted {
    provider: Option<String>,
    grants: Vec<(Channel, crate::net::models::Grant)>,
}

/// One run's provider sockets still open (also after `stop`, until they have closed).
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
    live: Mutex<Option<Live>>,
    /// Provider sockets still running (also after `stop`, until they have closed).
    running: Arc<AtomicUsize>,
    idle: Arc<Notify>,
    /// A Call Assistant session's names for the recording's captions (V23-32): its live captions sockets listen.
    pub terms: terms::AssistTerms,
}

impl LiveCaptions {
    pub fn is_live(&self) -> bool {
        self.live.lock().map(|l| l.is_some()).unwrap_or(false)
    }

    pub fn provider(&self) -> Option<String> {
        self.live.lock().ok()?.as_ref()?.provider.clone()
    }

    /// Starts provider sessions for `channels` and returns PCM senders to attach to the capture.
    /// `targets` are the window labels that receive caption events; `record_turns` is the recording (its client_ref)
    /// whose live transcript and copy-last-2-minutes the finals are kept for (none: they are dictation's); `base_offset_ms` is the recording time at stream start (paused time
    /// excluded), so caption times sit on the recording timeline; `session_id` is the open server session of the
    /// recording (live captions on a v1.1 server), sent with the token request and the usage report; `language` is
    /// the recording's language chip (none: the server decides).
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
        // Before the token is asked for: whether a Call Assistant session's names may be built into it (the session
        // beside this recording, `session_id`).
        let names = listens_for_terms(use_case).then(|| self.terms.listen(session_id.as_deref()));
        let granted = grants_for(app, use_case, channels, session_id.as_deref(), language, false).await.map_err(|e| token_error(use_case, e))?;
        let provider = granted.provider.clone();
        let senders = {
            let mut live = self.live.lock().unwrap_or_else(|p| p.into_inner());
            let (senders, stops, open) = self.spawn_sockets(app, use_case, granted, targets, record_turns, base_offset_ms, session_id, None, names);
            // Never two runs at once: one that started meanwhile (two starts close together) is stopped; the latest runs.
            if let Some(earlier) = live.replace(Live { stops, provider: provider.clone(), generation: 0, open }) {
                for stop in earlier.stops {
                    let _ = stop.send(true);
                }
            }
            senders
        };
        let state = app.state::<crate::AppState>();
        app.state::<CaptionHub>().send(targets, CaptionEvent::Status { live: true, recording: state.capture.is_recording(), provider, message: None, retry: false });
        Ok(senders)
    }

    /// A run of the one stream (`shared::SharedStream`) for the recording `recording` (its client_ref, whose turns the
    /// finals are; a practice's [`shared::PRACTICE_RUN`]): `use_case`'s token (live captions', or dictation's for a
    /// practice, which records nothing) and sockets, the audio behind `hooks`' gate. The provider's Begin and every socket's end go to the stream, never to a window; errors come back as they
    /// are, for the stream to tell a busy minute from a refusal. A run whose number is no longer the stream's opens
    /// nothing.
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
        // Before the token is asked for: whether a Call Assistant session's names may be built into it (the session
        // beside this recording, `session_id`).
        let names = listens_for_terms(use_case).then(|| self.terms.listen(session_id.as_deref()));
        // The token is asked for as the run is reported (a practice's: `practice` with its session); a call's as its own.
        let (token_use_case, token_session) = reported_as(use_case, session_id.clone(), hooks.usage.as_ref());
        let granted = grants_for(app, &token_use_case, channels, token_session.as_deref(), language, hooks.fallback).await?;
        let stream = &app.state::<crate::AppState>().stream;
        let mut live = self.live.lock().unwrap_or_else(|p| p.into_inner());
        // Checked under the lock the stream's Terminate also takes: a run ended meanwhile never registers.
        if !stream.is_current(hooks.generation) {
            drop(live);
            unopened(app, &token_use_case, token_session.clone(), &granted);
            return Err(AppError::msg(shared::STALE_RUN));
        }
        if let Some(old) = live.take() {
            for stop in old.stops {
                let _ = stop.send(true);
            }
        }
        let provider = granted.provider.clone();
        let generation = hooks.generation;
        let (senders, stops, open) = self.spawn_sockets(app, use_case, granted, targets, Some(recording), base_offset_ms, session_id, Some(hooks), names);
        *live = Some(Live { stops, provider, generation, open });
        Ok(senders)
    }

    /// Opens one socket per grant and returns their PCM senders, stop switches and open count. `record_turns` is the
    /// recording whose finals are kept (none: dictation's).
    #[allow(clippy::too_many_arguments)]
    fn spawn_sockets(
        &self,
        app: &AppHandle,
        use_case: &str,
        granted: Granted,
        targets: &'static [&'static str],
        record_turns: Option<String>,
        base_offset_ms: u64,
        session_id: Option<String>,
        hooks: Option<RunHooks>,
        names: Option<terms::TermsListener>,
    ) -> (Senders, Vec<watch::Sender<bool>>, Arc<RunOpen>) {
        let (reported_use_case, reported_session) = reported_as(use_case, session_id, hooks.as_ref().and_then(|h| h.usage.as_ref()));
        let run = Arc::new(Mutex::new(RunUsage {
            use_case: reported_use_case,
            provider: granted.provider.clone().unwrap_or_default(),
            session_id: reported_session,
            expected: granted.grants.len(),
            done: Vec::new(),
        }));
        let provider = granted.provider.clone();
        let mut options = stream::SessionOptions::for_use_case(use_case);
        if let Some(hooks) = &hooks {
            options = options.with_audio_gate(hooks.audio.clone());
        }
        // A recording's captions hear a Call Assistant session's names (V23-32); dictation and practice never do
        // (`names`: taken before their token was asked for).
        if let Some(names) = names {
            options = options.with_terms(names);
        }
        // Development only (`ECHOLEDGER_LATENCY_PROBE=1` in a debug build): timings of speech to word on screen.
        let probing = latency::enabled() && use_case == "live_captions";
        let mut senders = Vec::new();
        let mut stops = Vec::new();
        let open = Arc::new(RunOpen::default());
        // The run is started for the stream once every socket of it is: a busy refusal of one beside another let in
        // still counts toward Soniox (CA-A9).
        let set = Arc::new(one_stream::SetStarts::new(granted.grants.len()));
        for (channel, grant) in granted.grants {
            let (pcm_tx, pcm_rx) = unbounded_channel::<Vec<u8>>();
            let (stop_tx, stop_rx) = watch::channel(false);
            let handle = app.clone();
            let stream_start = Instant::now();
            let (run, running, idle, open, set) = (run.clone(), self.running.clone(), self.idle.clone(), open.clone(), set.clone());
            let said_started = std::sync::atomic::AtomicBool::new(false);
            let recording = record_turns.clone();
            let probe = probing.then(latency::Probe::new_registered);
            let options = options.clone().with_probe(probe.clone());
            let hooks = hooks.clone();
            let (use_case, use_case_name, provider) = (use_case.to_string(), use_case.to_string(), provider.clone());
            running.fetch_add(1, Ordering::SeqCst);
            open.opened();
            tauri::async_runtime::spawn(async move {
                let hub_app = handle.clone();
                let mut usage = SessionUsage::default();
                let event_probe = probe.clone();
                let begun = hooks.as_ref().map(|h| h.generation);
                let use_case = use_case.clone();
                let result = stream::run_session_into(
                    grant,
                    pcm_rx,
                    stop_rx,
                    move |event| {
                        if let (Some(generation), SttEvent::Started) = (begun, &event)
                            && !said_started.swap(true, Ordering::SeqCst)
                        {
                            let stream = &hub_app.state::<crate::AppState>().stream;
                            if set.one_started() {
                                stream.started(&hub_app, generation);
                            } else {
                                stream.started_some(&hub_app, generation);
                            }
                        }
                        // The provider's words never reach a window: the one stream says what went wrong in its own
                        // words, and a run of its own (dictation) in plain ones.
                        if let SttEvent::Error(error) = &event {
                            if begun.is_none() {
                                let line = one_stream::plain_end(&use_case, error).to_string();
                                hub_app.state::<CaptionHub>().send(targets, CaptionEvent::Status { live: false, recording: false, provider: None, message: Some(line), retry: false });
                            }
                            return;
                        }
                        on_stt_event(&hub_app, channel, targets, recording.as_deref(), (base_offset_ms, stream_start), event, event_probe.as_deref())
                    },
                    options,
                    &mut usage,
                )
                .await;
                if let Some(probe) = probe {
                    eprintln!("[echoledger] {} (channel {})", probe.summary().line(), channel.grant_name());
                }
                match (&hooks, result) {
                    (Some(hooks), result) => handle.state::<crate::AppState>().stream.session_ended(&handle, hooks.generation, provider.as_deref(), result),
                    (None, Err(e)) => {
                        if reports_refusals(provider.as_deref())
                            && let (Some(kind), Some(source)) = (one_stream::refusal_kind(&e), refusal_source(&use_case_name))
                        {
                            report_refusal(&handle, kind, source);
                        }
                        let line = one_stream::plain_end(&use_case_name, &e).to_string();
                        handle.state::<CaptionHub>().send(targets, CaptionEvent::Status { live: false, recording: false, provider: None, message: Some(line), retry: false });
                    }
                    (None, Ok(())) => {}
                }
                let report = run.lock().unwrap_or_else(|p| p.into_inner()).finish_one(usage);
                if let Some(report) = report
                    && let Err(e) = crate::actions::queue_usage_report(&handle, report)
                {
                    eprintln!("[echoledger] usage report not queued: {e}");
                }
                open.closed_one();
                if running.fetch_sub(1, Ordering::SeqCst) == 1 {
                    idle.notify_waiters();
                }
            });
            senders.push((channel, pcm_tx));
            stops.push(stop_tx);
        }
        (senders, stops, open)
    }

    /// Asks every session to terminate (they flush their final turn first).
    pub fn stop(&self) {
        let _ = self.stop_run();
    }

    /// [`Self::stop`], returning the run that was live, to wait for its own last turns ([`Closing::wait`]).
    pub fn stop_run(&self) -> Option<Closing> {
        let live = self.live.lock().unwrap_or_else(|p| p.into_inner()).take()?;
        for stop in live.stops {
            let _ = stop.send(true);
        }
        Some(Closing(live.open))
    }

    /// The one stream's Terminate: `end` moves the stream's number on (under this lock) and returns the run it ends;
    /// the run registered here is stopped if it is that one or older, never a newer one.
    pub fn stop_through(&self, end: impl FnOnce() -> u64) {
        let mut live = self.live.lock().unwrap_or_else(|p| p.into_inner());
        let generation = end();
        if live.as_ref().is_some_and(|l| l.generation <= generation)
            && let Some(live) = live.take()
        {
            for stop in live.stops {
                let _ = stop.send(true);
            }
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

/// A token from the server for `use_case` and the grants of `channels` (no socket opened yet), Soniox asked for with
/// `fallback` (CA-A9). A refused token comes back as the server's error (`budget_exceeded` also blocks captions until
/// the next config read).
async fn grants_for(app: &AppHandle, use_case: &str, channels: &[Channel], session_id: Option<&str>, language: Option<String>, fallback: bool) -> AppResult<Granted> {
    let state = app.state::<crate::AppState>();
    let api = state.api()?;
    let names: Vec<&'static str> = channels.iter().map(|c| c.grant_name()).collect();
    let client_id = state.settings().client_id.clone();
    let session_id = session_id.map(str::to_string);
    let fetched = crate::net::api::with_client_fallback(client_id, |client| {
        let (api, names, session, language) = (api.clone(), names.clone(), session_id.clone(), language.clone());
        let use_case = use_case.to_string();
        async move { api.stt_token_with(&use_case, &names, client.as_deref(), session.as_deref(), language.as_deref(), fallback).await }
    })
    .await;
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
    let grants: Vec<_> = token
        .grants
        .into_iter()
        .filter_map(|grant| {
            let channel = match grant.channel.as_str() {
                "client" => Channel::System,
                _ => Channel::Mic,
            };
            channels.contains(&channel).then_some((channel, grant))
        })
        .collect();
    if grants.iter().any(|(_, grant)| stream::Protocol::from_grant(grant).is_none()) {
        return Err(AppError::msg("This live-caption engine is not supported on desktop yet. Choose AssemblyAI or ElevenLabs for live captions."));
    }
    Ok(Granted { provider: token.provider, grants })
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

/// `stream`: the stream's offset into the recording (ms) and the instant the stream started; `probe`: the latency probe
/// (development only), whose word id follows its caption to the window.
fn on_stt_event(app: &AppHandle, channel: Channel, targets: &[&str], record_turns: Option<&str>, stream: (u64, Instant), event: SttEvent, probe: Option<&latency::Probe>) {
    on_caption(app, channel, targets, record_turns, stream, event);
    if let Some(probe) = probe
        && let Some(id) = probe.take_unreported()
    {
        app.state::<CaptionHub>().send(targets, CaptionEvent::Probe { id });
        let samples = probe.samples().len();
        if samples % latency::LOG_EVERY_WORDS == 0 {
            eprintln!("[echoledger] {}", probe.summary().line());
        }
    }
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
        SttEvent::Error(_) | SttEvent::Started | SttEvent::Terminated => None,
    }
}

/// A practice's words (V23-08): partials for the card, finals for the relay as the person's answer.
fn practice_heard(app: &AppHandle, channel: Channel, event: &SttEvent, caption: Option<&CaptionEvent>) {
    let state = app.state::<crate::AppState>();
    let line = match (event, caption) {
        (SttEvent::Partial { text }, _) => state.assist.heard_partial(channel, text),
        (SttEvent::Final { text, .. }, Some(CaptionEvent::Final { start_ms, end_ms, .. })) => state.assist.heard_final(channel, text, *start_ms, *end_ms),
        _ => return,
    };
    crate::assist::live::emit_line(app, line);
}

fn on_caption(app: &AppHandle, channel: Channel, targets: &[&str], recording: Option<&str>, stream: (u64, Instant), event: SttEvent) {
    let caption = caption_event(channel, stream, &event);
    // Practice (V23-08): the person's words on the microphone alone go to Live Assist as their turns, and nowhere else
    // (no recording's captions, no screen moments, no dictation).
    if recording == Some(shared::PRACTICE_RUN) {
        practice_heard(app, channel, &event, caption.as_ref());
        return;
    }
    let hub = app.state::<CaptionHub>();
    let record_turns = recording.is_some();
    let state = app.state::<crate::AppState>();
    // Screen moments: "look at this page" in a recording's captions takes a screen (since v1.5).
    if record_turns && let SttEvent::Partial { text } | SttEvent::Final { text, .. } = &event {
        state.screens.heard(text);
    }
    // A recording's last turns once another records (a call that took over from a voice note) are kept with it, never
    // shown under the other's captions; nor do they reach the in-progress filter, which is about what is shown.
    let running = state.capture.info().map(|i| i.client_ref);
    let shows = caption.is_some() && shows_turn(recording, running.as_deref(), state.recording_switch.load(Ordering::SeqCst));
    let mut heard = Heard::Kept;
    let mut partial = None;
    match (&event, &caption) {
        (SttEvent::Partial { text }, _) => {
            // Live Assist (1.9.0-e): the other person's words as they come; never the microphone's.
            if record_turns {
                let line = state.assist.heard_partial(channel, text);
                crate::assist::live::emit_line(app, line);
                if shows {
                    partial = Some(state.captions.lock().unwrap().gate.partial(channel, text));
                }
            }
        }
        (SttEvent::Final { text, .. }, Some(CaptionEvent::Final { start_ms: start, end_ms: end, .. })) => {
            let (start, end, text) = (*start, *end, text.clone());
            if record_turns {
                // One sentence heard on both channels (the microphone re-hearing the speakers) is kept once, on the
                // side it was said on, judged by each channel's level over each line.
                let turn = FinalTurn { wall_ms: now_ms(), channel, text: text.clone(), start_ms: start, end_ms: end };
                let levels = |t: &FinalTurn| {
                    let (from, to) = echo::heard_span(t);
                    state.capture.levels_between(from, to)
                };
                let mut captions = state.captions.lock().unwrap();
                heard = captions.push_heard(recording.unwrap_or_default(), turn, levels);
                if shows {
                    partial = Some(match &heard {
                        Heard::Echo { .. } => captions.gate.echo(channel, &text),
                        _ => {
                            captions.gate.kept(channel);
                            echo::PartialShow::Nothing
                        }
                    });
                }
                drop(captions);
                // Live Assist: every finished turn, the microphone's as context; never an echo, and one sent before it
                // was found to be one no longer goes with the session's turns.
                if let Heard::Replaced { echo } = &heard {
                    state.assist.unheard_final(echo.channel, &echo.text);
                }
                if !matches!(heard, Heard::Echo { .. }) {
                    let line = state.assist.heard_final(channel, &text, start, end);
                    crate::assist::live::emit_line(app, line);
                    crate::assist::screen_help::heard(app, channel, &text);
                }
            } else {
                state.dictation_text.lock().unwrap().push(text);
            }
        }
        _ => {}
    }
    if let Some(caption) = caption
        && shows
    {
        for event in shown_events(caption, &heard, partial.as_ref()) {
            hub.send(targets, event);
        }
    }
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
        let report = usage_report("live_captions", "assemblyai", Some("s1".into()), &never, at).expect("a report of 0 ms");
        assert_eq!((report.streamed_ms, report.channels), (0, 2));
        assert_eq!((report.use_case.as_str(), report.provider.as_str(), report.session_id.as_deref()), ("live_captions", "assemblyai", Some("s1")));
        // A socket that opened: its own time, as before (the one that never did adds nothing).
        let one = [SessionUsage { open_ms: 4_000, provider_session_s: None }, SessionUsage::default()];
        let report = usage_report("dictation", "soniox", None, &one, at).unwrap();
        assert_eq!((report.streamed_ms, report.channels), (4_000, 1));
        // No grant: nothing to close.
        assert!(usage_report("live_captions", "", None, &never, at).is_none());
        assert!(usage_report("live_captions", "assemblyai", None, &[], at).is_none());
    }

    #[test]
    fn a_run_that_ends_while_its_token_comes_reports_its_grant_too() {
        let src = include_str!("mod.rs");
        let start = &src[src.find("pub async fn start_shared(").unwrap()..];
        let stale = &start[..start.find("return Err(AppError::msg(shared::STALE_RUN));").expect("the stale run's return")];
        let check = stale.rfind("if !stream.is_current(hooks.generation) {").expect("the check");
        assert!(stale[check..].contains("unopened(app, &token_use_case, token_session.clone(), &granted)"), "its 0 ms report is queued before it returns");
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
