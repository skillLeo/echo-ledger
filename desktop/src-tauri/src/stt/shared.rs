//! The one live stream of the running recording (PILL-05): carries out [`StreamPlan`]'s steps with the caption sockets
//! of [`super::LiveCaptions`], ticks its timers, notices sleep, and tells the caption window where it stands in calm
//! words. Captions and Live Assist subscribe with [`SharedStream::want`] and [`SharedStream::release`]; the recording's
//! end ends it ([`SharedStream::end`]). The recording itself never depends on it.

use std::sync::atomic::{AtomicBool, AtomicU64, Ordering};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

use tauri::{AppHandle, Manager};

use super::RunHooks;
use super::captions::{CaptionEvent, CaptionHub};
use super::one_stream::{Ended, Feature, Shown, Step, StreamPlan, UNAVAILABLE, classify, message};
use crate::audio::sleep::{SleepClock, SystemClock};
use crate::audio::types::Channel;
use crate::error::AppError;

/// The windows that show live captions.
pub const TARGETS: &[&str] = &[crate::overlay::OVERLAY, "main"];

/// An open whose run the stream has moved on from (never shown).
pub const STALE_RUN: &str = "This caption run has ended.";

/// How long the language chip rests before the stream reopens in the new language (a few clicks through the
/// languages reopen it once).
pub const LANGUAGE_SETTLE: Duration = Duration::from_millis(1_500);

/// More than this asleep between two ticks: the computer slept, so the session is ended and reopened.
const SLEPT: Duration = Duration::from_secs(2);

/// The longest the server's queue may hold a start back before it is asked again.
const MAX_QUEUE_WAIT: Duration = Duration::from_secs(60);

#[derive(Default)]
pub struct SharedStream {
    plan: Mutex<StreamPlan>,
    /// The current run's number: ends and Begins of older runs are ignored.
    generation: AtomicU64,
    /// The current run's audio gate.
    audio: Mutex<Arc<AtomicBool>>,
    ticking: AtomicBool,
    /// A sentence of the server's own (the monthly limit, captions off in admin) shown instead of "aren't available".
    note: Mutex<Option<String>>,
    language_changes: AtomicU64,
}

impl SharedStream {
    fn plan(&self) -> std::sync::MutexGuard<'_, StreamPlan> {
        self.plan.lock().unwrap_or_else(|p| p.into_inner())
    }

    /// Live captions are on (whatever the connection is doing).
    pub fn captions_on(&self) -> bool {
        self.plan().wants(Feature::Captions)
    }

    pub fn shown(&self, feature: Feature) -> Shown {
        self.plan().shown(feature)
    }

    /// Run `generation` is the one the stream is on.
    pub fn is_current(&self, generation: u64) -> bool {
        self.generation.load(Ordering::SeqCst) == generation
    }

    /// `feature` needs the stream: the session that runs (or lingers) is used, else one opens.
    pub fn want(&self, app: &AppHandle, feature: Feature) {
        if feature == Feature::Captions {
            *self.note.lock().unwrap_or_else(|p| p.into_inner()) = None;
        }
        let steps = self.plan().want(feature, Instant::now());
        self.apply(app, steps);
    }

    /// `feature` no longer needs the stream: the last one keeps the audio back and the session ends a minute later
    /// unless something wants it again.
    pub fn release(&self, app: &AppHandle, feature: Feature) {
        let steps = self.plan().release(feature, Instant::now());
        self.apply(app, steps);
    }

    /// The caption window's Retry.
    pub fn retry(&self, app: &AppHandle) {
        *self.note.lock().unwrap_or_else(|p| p.into_inner()) = None;
        let steps = self.plan().retry(Instant::now());
        self.apply(app, steps);
    }

    /// The recording ended (stop, discard, quit): the session ends now. True when one was open or opening.
    pub fn end(&self, app: &AppHandle) -> bool {
        let steps = self.plan().stop();
        let ended = !steps.is_empty();
        *self.note.lock().unwrap_or_else(|p| p.into_inner()) = None;
        self.apply(app, steps);
        ended
    }

    /// The recording's language changed: once the chip has rested, the session reopens in it (within the start window).
    pub fn language_changed(&self, app: &AppHandle) {
        let change = self.language_changes.fetch_add(1, Ordering::SeqCst) + 1;
        let app = app.clone();
        tauri::async_runtime::spawn(async move {
            tokio::time::sleep(LANGUAGE_SETTLE).await;
            let stream = &app.state::<crate::AppState>().stream;
            if stream.language_changes.load(Ordering::SeqCst) != change {
                return;
            }
            let steps = stream.plan().restart(Instant::now());
            stream.apply(&app, steps);
        });
    }

    /// The provider started run `generation` (its Begin).
    pub fn started(&self, app: &AppHandle, generation: u64) {
        if !self.is_current(generation) {
            return;
        }
        let steps = self.plan().started(Instant::now());
        self.apply(app, steps);
    }

    /// A socket of run `generation` ended. One we did not end is a failure of the run: the plan decides whether, and
    /// when, to try again.
    pub fn session_ended(&self, app: &AppHandle, generation: u64, result: Result<(), String>) {
        if !self.is_current(generation) {
            return;
        }
        let how = match &result {
            Ok(()) => Ended::Dropped,
            Err(e) => classify(e),
        };
        // Counts and the kind of end only: never the provider's words or anything said.
        eprintln!("[echoledger] live stream: run {generation} ended ({how:?}); {} sessions opened for this recording", self.plan().opened_total());
        let steps = self.plan().ended(how, Instant::now());
        self.apply(app, steps);
    }

    /// Carries out the plan's steps, then tells the windows where the stream stands.
    fn apply(&self, app: &AppHandle, steps: Vec<Step>) {
        for step in steps {
            match step {
                Step::Terminate => self.terminate(app),
                Step::Open => self.open(app),
                Step::Audio(on) => self.audio.lock().unwrap_or_else(|p| p.into_inner()).store(on, Ordering::SeqCst),
            }
        }
        self.announce(app);
        self.keep_ticking(app);
    }

    fn terminate(&self, app: &AppHandle) {
        let state = app.state::<crate::AppState>();
        // The number moves on under the sockets' lock: a run being opened now never registers after this, and a newer
        // run is never ended by it.
        state.live.stop_through(|| self.generation.fetch_add(1, Ordering::SeqCst));
        state.capture.set_live_sink(Channel::Mic, None);
        state.capture.set_live_sink(Channel::System, None);
    }

    fn open(&self, app: &AppHandle) {
        let generation = self.generation.fetch_add(1, Ordering::SeqCst) + 1;
        let gate = Arc::new(AtomicBool::new(self.plan().listening()));
        *self.audio.lock().unwrap_or_else(|p| p.into_inner()) = gate.clone();
        let app = app.clone();
        tauri::async_runtime::spawn(async move {
            let result = open_run(&app, RunHooks { generation, audio: gate }).await;
            if let Err(e) = result {
                app.state::<crate::AppState>().stream.open_failed(&app, generation, e);
            }
        });
    }

    /// Run `generation` could not open (no token, no server session, or its sockets). The server's queue waits, a lost
    /// connection backs off, and a refusal with plain words of the server's own shows them.
    fn open_failed(&self, app: &AppHandle, generation: u64, e: AppError) {
        if !self.is_current(generation) || e.to_string() == STALE_RUN {
            return;
        }
        let now = Instant::now();
        let steps = match open_failure(&e) {
            OpenFailure::Queued(wait) => self.plan().queued(now, wait),
            OpenFailure::Throttled(wait) => self.plan().throttled(now, wait),
            OpenFailure::Dropped => self.plan().ended(Ended::Dropped, now),
            OpenFailure::Note(note) => {
                *self.note.lock().unwrap_or_else(|p| p.into_inner()) = note;
                self.plan().gave_up()
            }
        };
        eprintln!("[echoledger] live stream: run {generation} did not open ({})", e.code().unwrap_or("error"));
        self.apply(app, steps);
    }

    /// Tells the caption windows where the stream stands (nothing while captions are off: turning them off says so).
    fn announce(&self, app: &AppHandle) {
        let shown = self.plan().shown(Feature::Captions);
        if shown == Shown::Off {
            crate::actions::emit_status(app);
            return;
        }
        let state = app.state::<crate::AppState>();
        let note = self.note.lock().unwrap_or_else(|p| p.into_inner()).clone();
        let line = match shown {
            Shown::Unavailable => Some(note.unwrap_or_else(|| UNAVAILABLE.to_string())),
            other => message(other).map(str::to_string),
        };
        let event = CaptionEvent::Status {
            live: shown == Shown::Live,
            recording: state.capture.is_recording(),
            provider: state.live.provider(),
            message: line,
            retry: matches!(shown, Shown::Reconnecting | Shown::Unavailable),
        };
        app.state::<CaptionHub>().send(TARGETS, event);
        crate::actions::emit_status(app);
    }

    /// Ticks once a second while a session runs or a wait is pending: lingers and waits end, and a sleep of the
    /// computer ends the session (reopened when still wanted).
    fn keep_ticking(&self, app: &AppHandle) {
        if self.ticking.swap(true, Ordering::SeqCst) {
            return;
        }
        let app = app.clone();
        tauri::async_runtime::spawn(async move {
            let stream = &app.state::<crate::AppState>().stream;
            let mut asleep = SystemClock.read().asleep_ns;
            loop {
                tokio::time::sleep(Duration::from_secs(1)).await;
                let now = Instant::now();
                let reading = SystemClock.read().asleep_ns;
                let slept = Duration::from_nanos(reading.saturating_sub(asleep)) > SLEPT;
                asleep = reading;
                let steps = {
                    let mut plan = stream.plan();
                    if !plan.running() && plan.due().is_none() {
                        stream.ticking.store(false, Ordering::SeqCst);
                        return;
                    }
                    let mut steps = if slept { plan.interrupt(now) } else { Vec::new() };
                    steps.extend(plan.tick(now));
                    steps
                };
                if !steps.is_empty() {
                    stream.apply(&app, steps);
                }
            }
        });
    }
}

/// How a failed open reads for the plan.
#[derive(Debug, PartialEq, Eq)]
pub enum OpenFailure {
    /// The server holds new sessions back for this long (its queue of new sessions: `429 streaming_busy`).
    Queued(Duration),
    /// The server's limit on asking (another `429`): reconnecting, after at least this long.
    Throttled(Duration),
    /// The network or the server failed for now: back off and try again.
    Dropped,
    /// Refused for good: the server's own plain sentence when it has one (else "aren't available").
    Note(Option<String>),
}

/// Reads a failed open (pure): the server's queue (`429 streaming_busy`) waits for `Retry-After`; its throttle (any
/// other `429`), a lost connection or a provider hiccup back off; anything else stops trying with the server's own plain
/// sentence where there is one.
pub fn open_failure(e: &AppError) -> OpenFailure {
    match e {
        AppError::Network(_) => OpenFailure::Dropped,
        AppError::Server { status: 429, retry_after_secs, code, .. } => {
            let wait = Duration::from_secs(retry_after_secs.unwrap_or(15).clamp(1, MAX_QUEUE_WAIT.as_secs()));
            if code.as_deref() == Some("streaming_busy") { OpenFailure::Queued(wait) } else { OpenFailure::Throttled(wait) }
        }
        AppError::Server { code: Some(code), .. } if code == "budget_exceeded" => OpenFailure::Note(Some(super::BUDGET_REACHED.to_string())),
        AppError::Server { code: Some(code), .. } if code == "session_not_recording" => OpenFailure::Note(Some(super::CAPTIONS_TOO_LONG.to_string())),
        AppError::Server { code: Some(code), message, .. } if code == "provider_not_configured" => OpenFailure::Note(Some(message.clone())),
        AppError::Server { status, .. } if *status == 408 || *status >= 500 => OpenFailure::Dropped,
        // The server session could not be opened for now (`token_error` words a lost connection or a lost session so).
        AppError::Message(sentence) if sentence == super::CAPTIONS_UNAVAILABLE => OpenFailure::Dropped,
        AppError::Message(sentence) => OpenFailure::Note(Some(sentence.clone())),
        _ => OpenFailure::Note(None),
    }
}

/// Opens run `hooks.generation` for the running recording: its server session (a v1.1 server gives tokens only for an
/// open one), a token and one socket per channel, attached to the capture.
async fn open_run(app: &AppHandle, hooks: RunHooks) -> Result<(), AppError> {
    let state = app.state::<crate::AppState>();
    let Some(info) = state.capture.info() else {
        return Err(AppError::msg(STALE_RUN));
    };
    let channels = match state.server_caption_channels().as_str() {
        "client_only" => vec![Channel::System],
        _ => vec![Channel::Mic, Channel::System],
    };
    let session_id = if state.server_is_v1_1() { Some(crate::actions::ensure_server_session(app, &info).await?) } else { None };
    let language = state.recording_language(&info.client_ref);
    let base_offset_ms = state.capture.elapsed_ms();
    let generation = hooks.generation;
    let senders = state.live.start_shared(app, &channels, TARGETS, base_offset_ms, session_id, language, hooks).await?;
    // Attached only while this run is still the stream's (its Terminate detaches them).
    if state.stream.is_current(generation) {
        for (channel, sink) in senders {
            state.capture.set_live_sink(channel, Some(sink));
        }
    }
    Ok(())
}
