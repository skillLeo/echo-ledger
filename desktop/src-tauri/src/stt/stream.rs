//! One provider WebSocket session for one mono channel: connect with the server-minted token URL (WebPKI TLS,
//! no pin — third-party host), send init messages after the session-start message, stream PCM frames, and on stop
//! send the provider's terminate message and wait for the last transcript. Soniox (`soniox_rt`, the CA-A9 fallback)
//! sends nothing first: its configuration is the first frame and the audio follows at once, but the session has started
//! only at its first reply that is no error, or [`SONIOX_GRACE`] on with neither an error nor a close. A Soniox that
//! sends nothing for [`SONIOX_QUIET`] is pinged, and one that answers neither the ping nor anything else within half as
//! long again has dropped (a quiet one, during silence, answers the ping). A provider that never finishes opening
//! (its handshake) is given up after the stream's open timeout, at once when the session is stopped meanwhile.

use std::time::Duration;

use futures_util::stream::FuturesUnordered;
use futures_util::{SinkExt, StreamExt};
use tokio::sync::mpsc::UnboundedReceiver;
use tokio::sync::watch;
use tokio_tungstenite::tungstenite::protocol::frame::coding::CloseCode;
use tokio_tungstenite::tungstenite::{ClientRequestBuilder, Message, http::Uri};
use tokio_tungstenite::{Connector, connect_async_tls_with_config};

use super::catch_up::{CatchUp, Next};
use super::protocol::{
    ASSEMBLYAI_FORCE_ENDPOINT, ASSEMBLYAI_KEEPALIVE, ASSEMBLYAI_TERMINATE, SONIOX_END_OF_AUDIO, SONIOX_KEEPALIVE, SonioxLines, SttEvent, TurnWords, assemblyai_session_seconds,
    elevenlabs_audio_message, parse_assemblyai, parse_elevenlabs, provider_error_text,
};
use super::resume::{Due, NOT_RESUMED_ERROR, Read, Resume, ResumeTiming, Resumed};
use super::handover::Timeline;
use super::sounds::{self, Sounds};
use crate::net::models::Grant;
use crate::net::pinning::public_tls_config;

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Protocol {
    AssemblyAiV3,
    ElevenLabsRealtime,
    /// Soniox's real-time stream (CA-A9): the server's fallback when AssemblyAI is busy. Its key goes with the connection
    /// ([`soniox_opening`]): `soniox_rt_header` grants (API 2.0.0-ck) carry it as `api_key`, an older server's `soniox_rt`
    /// grants inside their first message.
    SonioxRt,
}

impl Protocol {
    pub fn from_grant(grant: &Grant) -> Option<Self> {
        match grant.protocol.as_deref() {
            Some("assemblyai_v3") => Some(Self::AssemblyAiV3),
            Some("elevenlabs_realtime") => Some(Self::ElevenLabsRealtime),
            Some("soniox_rt_header" | "soniox_rt") => Some(Self::SonioxRt),
            _ => None,
        }
    }

    /// Whose stream it is, as the lines of a call say it (`madad_record::input::Words::ear1`).
    pub fn engine(self) -> madad_ear::Engine {
        match self {
            Self::AssemblyAiV3 => madad_ear::Engine::AssemblyAi,
            Self::ElevenLabsRealtime => madad_ear::Engine::ElevenLabs,
            Self::SonioxRt => madad_ear::Engine::Soniox,
        }
    }

    /// One message's event (Soniox's lines need their stream's state: [`SonioxLines`]).
    fn parse(self, raw: &str) -> Option<SttEvent> {
        match self {
            Self::AssemblyAiV3 => parse_assemblyai(raw),
            Self::ElevenLabsRealtime => parse_elevenlabs(raw),
            Self::SonioxRt => None,
        }
    }

    /// The message that keeps a quiet session open: AssemblyAI's and Soniox's (ElevenLabs is sent silence instead).
    fn keepalive(self) -> Option<&'static str> {
        match self {
            Self::AssemblyAiV3 => Some(ASSEMBLYAI_KEEPALIVE),
            Self::SonioxRt => Some(SONIOX_KEEPALIVE),
            Self::ElevenLabsRealtime => None,
        }
    }
}

/// How long one provider socket was open (A5.4): `open_ms` from the successful connect to the close, and the
/// provider's own count of billed seconds when it reported one (AssemblyAI `Termination.session_duration_seconds`).
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub struct SessionUsage {
    pub open_ms: u64,
    pub provider_session_s: Option<u64>,
    /// It was stopped while its engine still had to catch up with the call, and never said that it heard the rest: the last
    /// lines may not be all there was.
    pub unheard: bool,
}

impl SessionUsage {
    /// True when the socket was opened at all (only such sockets are reported).
    pub fn opened(&self) -> bool {
        self.open_ms > 0 || self.provider_session_s.is_some()
    }

    /// Billed length of this socket: the provider's seconds when known, else the measured open time.
    pub fn streamed_ms(&self) -> u64 {
        self.provider_session_s.map(|s| s.saturating_mul(1000)).unwrap_or(self.open_ms)
    }
}

/// When a socket opened (API 2.0.0-bx): set at its successful connect, so its run's checkpoints read how long it has
/// streamed while it is still open (`super::RunUsage`). And what its words are timed by.
#[derive(Debug, Default)]
pub struct OpenClock {
    opened: std::sync::OnceLock<std::time::Instant>,
    timeline: Option<std::sync::Arc<Timeline>>,
}

impl OpenClock {
    /// Of a socket whose words lie on `timeline`: they leave it with the times that they have in the recording.
    pub fn on(timeline: std::sync::Arc<Timeline>) -> Self {
        Self { timeline: Some(timeline), ..Self::default() }
    }

    pub fn opened_at(&self, at: std::time::Instant) {
        let _ = self.opened.set(at);
    }

    /// The socket's [`SessionUsage::open_ms`] as it would be now; none before it opened.
    pub fn open_ms(&self) -> Option<u64> {
        self.opened.get().map(|at| (at.elapsed().as_millis() as u64).max(1))
    }

    /// When it opened; none before it did.
    pub fn opened(&self) -> Option<std::time::Instant> {
        self.opened.get().copied()
    }
}

/// A new grant for a socket whose token ran out before its stream started (API 2.0.0-by: 15 s to open; a slow network):
/// asked for once by [`run_session_into`]. None: no new grant (refused, or the run's token is in use by another socket).
#[derive(Clone)]
pub struct Fresh(std::sync::Arc<dyn Fn() -> futures_util::future::BoxFuture<'static, Option<Grant>> + Send + Sync>);

impl Fresh {
    pub fn new(ask: impl Fn() -> futures_util::future::BoxFuture<'static, Option<Grant>> + Send + Sync + 'static) -> Self {
        Self(std::sync::Arc::new(ask))
    }
}

impl std::fmt::Debug for Fresh {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str("Fresh")
    }
}

/// Whether a grant's time to open (`redeem_by`, RFC 3339) has passed at `now` (pure). A grant that names none, or one
/// that can't be read, has not.
pub fn ran_out(redeem_by: Option<&str>, now: chrono::DateTime<chrono::Utc>) -> bool {
    redeem_by.and_then(|t| chrono::DateTime::parse_from_rfc3339(t).ok()).is_some_and(|t| now >= t)
}

/// How a socket whose token ran out before it opened ends when no new one opened it (a dropped connection to
/// `one_stream::classify`: the next start asks for a new token, never a refusal for good).
pub const TOKEN_RAN_OUT_ERROR: &str = "The stream's token ran out before it opened.";

/// What a session is for, as far as the socket cares.
#[derive(Clone, Debug)]
pub struct SessionOptions {
    /// Audio kept while the provider has not started (the newest, in whole frames).
    pub pre_begin: Duration,
    /// The latency probe (development and tests only, [`super::latency`]): timings of speech sent and words back.
    pub probe: Option<std::sync::Arc<super::latency::Probe>>,
    /// AssemblyAI: after this long with nothing sent (a quiet side whose capture sends no packets, a paused capture,
    /// audio held back) a KeepAlive goes, so the session's inactivity timeout (3006) never ends it.
    pub keepalive: Duration,
    /// The one stream's gate (PILL-05): while it is false no feature listens, so the audio is dropped here and only
    /// KeepAlive goes. None: always open.
    pub audio: Option<std::sync::Arc<std::sync::atomic::AtomicBool>>,
    /// A recording's captions (V23-32): the Call Assistant session's names to send, as they change; only an AssemblyAI
    /// socket sends them. None: nothing is ever sent (dictation, practice).
    pub terms: Option<super::terms::TermsListener>,
    /// Soniox: after this long with nothing from it a WebSocket ping goes, and with nothing within half as long again
    /// (not even its pong) the run has dropped ([`SONIOX_QUIET`]).
    pub quiet: Duration,
    /// Set when the socket opens, for its run's checkpoints (API 2.0.0-bx). None: nobody reads it.
    pub clock: Option<std::sync::Arc<OpenClock>>,
    /// Asked once for a new grant when the token ran out before the stream started (API 2.0.0-by). None: the socket
    /// ends as a dropped connection then.
    pub fresh: Option<Fresh>,
    /// A dictation: asked for another engine's grant when this one has no room (it refused the stream as busy, or the
    /// server had none at the start). It waits for one as long as it is worth it; the sound of that time is kept and goes
    /// to that engine first. None: a full engine ends the session, and the one stream opens the next itself.
    pub another: Option<Fresh>,
    /// The words behind the captions are told too ([`SttEvent::Line`], `heard`). Off, the session says exactly what it
    /// always said.
    pub words: bool,
    /// Soniox: a stream whose connection drops goes on over a new one (`resume`). None: a drop ends the session.
    pub resume: Option<ResumeTiming>,
    /// It goes on for a stream that broke: its first sound was said before it was opened, and leaves at the pace of
    /// [`super::catch_up`].
    pub resumes: bool,
}

impl PartialEq for SessionOptions {
    fn eq(&self, other: &Self) -> bool {
        fn same<T>(a: &Option<std::sync::Arc<T>>, b: &Option<std::sync::Arc<T>>) -> bool {
            match (a, b) {
                (None, None) => true,
                (Some(a), Some(b)) => std::sync::Arc::ptr_eq(a, b),
                _ => false,
            }
        }
        let same_terms = match (&self.terms, &other.terms) {
            (None, None) => true,
            (Some(a), Some(b)) => a.same_channel(b),
            _ => false,
        };
        self.pre_begin == other.pre_begin
            && self.keepalive == other.keepalive
            && self.quiet == other.quiet
            && self.words == other.words
            && self.resume == other.resume
            && self.resumes == other.resumes
            && same(&self.probe, &other.probe)
            && same(&self.audio, &other.audio)
            && same(&self.clock, &other.clock)
            && match (&self.fresh, &other.fresh) {
                (None, None) => true,
                (Some(a), Some(b)) => std::sync::Arc::ptr_eq(&a.0, &b.0),
                _ => false,
            }
            && match (&self.another, &other.another) {
                (None, None) => true,
                (Some(a), Some(b)) => std::sync::Arc::ptr_eq(&a.0, &b.0),
                _ => false,
            }
            && same_terms
    }
}

impl SessionOptions {
    /// Captions and Live Assist: one second, so a provider throttled to about 1.25x real time never starts behind.
    pub const LIVE: Self = Self { pre_begin: Duration::from_secs(1), probe: None, keepalive: KEEPALIVE_AFTER, audio: None, terms: None, quiet: SONIOX_QUIET, clock: None, fresh: None, another: None, resumes: false, words: false, resume: None };
    /// Dictation: ten seconds, because its first words are the result.
    pub const DICTATION: Self = Self { pre_begin: Duration::from_secs(10), probe: None, keepalive: KEEPALIVE_AFTER, audio: None, terms: None, quiet: SONIOX_QUIET, clock: None, fresh: None, another: None, resumes: false, words: false, resume: None };

    /// The same options with a latency probe.
    pub fn with_probe(self, probe: Option<std::sync::Arc<super::latency::Probe>>) -> Self {
        Self { probe, ..self }
    }

    /// The same options with another KeepAlive interval.
    pub fn with_keepalive(self, keepalive: Duration) -> Self {
        Self { keepalive, ..self }
    }

    /// The same options with another wait before a quiet Soniox is pinged.
    pub fn with_quiet(self, quiet: Duration) -> Self {
        Self { quiet, ..self }
    }

    /// The same options with the one stream's audio gate.
    pub fn with_audio_gate(self, audio: std::sync::Arc<std::sync::atomic::AtomicBool>) -> Self {
        Self { audio: Some(audio), ..self }
    }

    /// The same options listening to a Call Assistant session's names ([`super::terms::AssistTerms::listen`]).
    pub fn with_terms(self, terms: super::terms::TermsListener) -> Self {
        Self { terms: Some(terms), ..self }
    }

    /// The same options with a clock the socket sets when it opens ([`OpenClock`]).
    pub fn with_clock(self, clock: std::sync::Arc<OpenClock>) -> Self {
        Self { clock: Some(clock), ..self }
    }

    /// The same options asking `fresh` for a new grant once, should the token run out before the stream started.
    pub fn with_fresh(self, fresh: Fresh) -> Self {
        Self { fresh: Some(fresh), ..self }
    }

    /// The same options asking `another` for another engine's grant while an engine has no room. All sound of the wait is
    /// kept until that engine has started.
    pub fn with_another(self, another: Fresh) -> Self {
        Self { another: Some(another), pre_begin: super::sounds::UNHEARD_MAX, ..self }
    }

    /// The same options telling the words behind the captions too, or not.
    pub fn with_words(self, words: bool) -> Self {
        Self { words, ..self }
    }

    /// The same options keeping this much of the sound that comes before the provider has started.
    pub fn with_pre_begin(self, pre_begin: Duration) -> Self {
        Self { pre_begin, ..self }
    }

    /// The same options for a stream that goes on after its connection drops, or not.
    pub fn with_resume(self, resume: Option<ResumeTiming>) -> Self {
        Self { resume, ..self }
    }

    /// The same options for a stream that goes on where a broken one stopped: what was said meanwhile
    /// (`audio::live_feed::KEPT`), and while it opens, is not cut.
    pub fn resumed(self) -> Self {
        Self { pre_begin: Duration::from_secs(20), resumes: true, ..self }
    }

    /// Whether audio may go to the provider now.
    fn audio_open(&self) -> bool {
        self.audio.as_ref().is_none_or(|gate| gate.load(std::sync::atomic::Ordering::SeqCst))
    }

    /// The options for a token's use case (pure): `dictation` keeps its first words, everything else is live.
    pub fn for_use_case(use_case: &str) -> Self {
        if use_case == "dictation" { Self::DICTATION } else { Self::LIVE }
    }
}

/// Runs until `stop` flips to true or the provider closes. `on_event` receives parsed events.
pub async fn run_session(
    grant: Grant,
    pcm: UnboundedReceiver<Vec<u8>>,
    stop: watch::Receiver<bool>,
    on_event: impl Fn(SttEvent) + Send + 'static,
) -> Result<(), String> {
    run_session_with(grant, pcm, stop, on_event, SessionOptions::LIVE).await
}

/// [`run_session`] with the session's options.
pub async fn run_session_with(
    grant: Grant,
    pcm: UnboundedReceiver<Vec<u8>>,
    stop: watch::Receiver<bool>,
    on_event: impl Fn(SttEvent) + Send + 'static,
    options: SessionOptions,
) -> Result<(), String> {
    let mut usage = SessionUsage::default();
    run_session_into(grant, pcm, stop, on_event, options, &mut usage).await
}

/// [`run_session`] that also returns how long the socket was open.
pub async fn run_session_with_usage(
    grant: Grant,
    pcm: UnboundedReceiver<Vec<u8>>,
    stop: watch::Receiver<bool>,
    on_event: impl Fn(SttEvent) + Send + 'static,
) -> Result<SessionUsage, String> {
    let mut usage = SessionUsage::default();
    run_session_into(grant, pcm, stop, on_event, SessionOptions::LIVE, &mut usage).await.map(|_| usage)
}

/// [`run_session`] writing the socket's usage into `usage` on every way out, so a session that fails after it
/// connected is still reported (the provider bills it). A socket whose token ran out before its stream started (a slow
/// network: a grant's `redeem_by` is 15 s after the answer since API 2.0.0-by) asks `options.fresh` for a new grant once
/// and opens again before anything is said; with none it ends as a dropped connection ([`TOKEN_RAN_OUT_ERROR`]).
pub async fn run_session_into(
    grant: Grant,
    pcm: UnboundedReceiver<Vec<u8>>,
    stop: watch::Receiver<bool>,
    on_event: impl Fn(SttEvent) + Send + 'static,
    options: SessionOptions,
    usage: &mut SessionUsage,
) -> Result<(), String> {
    let mut sounds = Sounds::new(pcm, options.audio.clone(), options.words);
    let mut options = options;
    let mut stop = stop;
    let answered = std::sync::Arc::new(std::sync::atomic::AtomicBool::new(false));
    let moves_on = options.another.is_some();
    if moves_on {
        sounds.keep_until(answered.clone());
    }
    let started = std::sync::Arc::new(std::sync::atomic::AtomicBool::new(false));
    let on_event = {
        // The engine times its words by the sound it got; they leave here timed by the sound the run was given, and that by the
        // recording, when sound came late.
        let (started, clock, answered) = (started.clone(), sounds.clock(), answered.clone());
        let timeline = options.clock.as_ref().and_then(|clock| clock.timeline.clone());
        move |mut event: SttEvent| {
            sounds::place(&clock, &mut event);
            if let Some(timeline) = &timeline {
                timeline.place(&mut event);
            }
            if matches!(event, SttEvent::Started) {
                started.store(true, std::sync::atomic::Ordering::SeqCst);
            }
            if matches!(event, SttEvent::Partial { .. } | SttEvent::Final { .. }) {
                answered.store(true, std::sync::atomic::Ordering::SeqCst);
            }
            // Another engine is asked for: that this one is full is no end.
            if moves_on && !answered.load(std::sync::atomic::Ordering::SeqCst) && matches!(&event, SttEvent::Error(error) if super::one_stream::classify(error) == super::one_stream::Ended::TooManySessions) {
                return;
            }
            on_event(event)
        }
    };
    let mut grant = grant;
    let mut asked_again = false;
    loop {
        sounds.begin();
        // No engine had room when the dictation began: its sound waits from its first moment.
        let none_yet = moves_on && grant.ws_url.is_none();
        let result = if none_yet { Err(NO_ENGINE_YET_ERROR.to_string()) } else { run_grant(&grant, &mut sounds, stop.clone(), &on_event, options.clone(), usage).await };
        let Err(error) = &result else { return result };
        // The next engine's token ran out before its stream started: there is no first one to go back to.
        let too_late = moves_on && options.resumes && !started.load(std::sync::atomic::Ordering::SeqCst) && ran_out(grant.redeem_by.as_deref(), chrono::Utc::now());
        let full = none_yet || too_late || super::one_stream::classify(error) == super::one_stream::Ended::TooManySessions;
        if full
            && !answered.load(std::sync::atomic::Ordering::SeqCst)
            && let Some(another) = options.another.clone()
        {
            let Some(next) = (another.0)().await else { return result };
            // The person may have finished by now. What they said is heard all the same: the sound ends there, and the
            // engine's session with it.
            sounds.again(stop.clone());
            stop = stop_late(stop, options.audio.clone());
            started.store(false, std::sync::atomic::Ordering::SeqCst);
            // Its first sound was said before it opened: it leaves at the engine's pace, and none of the wait is cut.
            options.resumes = true;
            grant = next;
            asked_again = true;
            continue;
        }
        // Only a stream that never started, whose token's time to open has passed, and that is still wanted.
        if started.load(std::sync::atomic::Ordering::SeqCst) || !ran_out(grant.redeem_by.as_deref(), chrono::Utc::now()) || *stop.borrow() {
            return result;
        }
        if !asked_again && let Some(fresh) = options.fresh.as_ref() {
            asked_again = true;
            if let Some(next) = (fresh.0)().await {
                grant = next;
                continue;
            }
        }
        // A token that ran out reads as a refusal from some engines (Soniox's 401): a new token fixes it.
        return match super::one_stream::classify(error) {
            super::one_stream::Ended::Refused => Err(TOKEN_RAN_OUT_ERROR.to_string()),
            _ => result,
        };
    }
}

/// How a session ends that no engine had room for ([`SessionOptions::another`]): busy to `one_stream::classify`.
pub const NO_ENGINE_YET_ERROR: &str = "Too many concurrent sessions: no engine had room.";

/// The stop of a session that hears the sound of a wait: `outer`'s, but only [`LATE_WORDS`] after it. The end of the
/// sound ends it before that, and so does a cancel (its `gate` is closed) at once.
fn stop_late(mut outer: watch::Receiver<bool>, gate: Option<std::sync::Arc<std::sync::atomic::AtomicBool>>) -> watch::Receiver<bool> {
    let (late, stop) = watch::channel(false);
    tokio::spawn(async move {
        let its_time = async {
            stopped(&mut outer).await;
            tokio::time::sleep(LATE_WORDS).await;
        };
        let cancelled = async {
            while gate.as_ref().is_none_or(|gate| gate.load(std::sync::atomic::Ordering::SeqCst)) {
                tokio::time::sleep(Duration::from_millis(100)).await;
            }
        };
        tokio::select! {
            () = its_time => {
                let _ = late.send(true);
            }
            () = cancelled => {
                let _ = late.send(true);
            }
            () = late.closed() => {}
        }
    });
    stop
}

/// How long after its end a dictation's words may still come, when it waited for an engine.
pub const LATE_WORDS: Duration = Duration::from_secs(60);

/// One grant's socket: connect, stream until a stop or the provider's end, its usage written on every way out.
async fn run_grant(
    grant: &Grant,
    sounds: &mut Sounds,
    stop: watch::Receiver<bool>,
    on_event: &(impl Fn(SttEvent) + Send + 'static),
    options: SessionOptions,
    usage: &mut SessionUsage,
) -> Result<(), String> {
    let protocol = Protocol::from_grant(grant).ok_or_else(|| format!("unsupported streaming protocol {:?}", grant.protocol))?;
    let url = grant.ws_url.clone().ok_or("grant has no ws_url")?;
    let uri: Uri = url.parse().map_err(|e| format!("invalid ws url: {e}"))?;
    let mut request = request(uri.clone());
    let mut resume = None;
    // Soniox's key goes with the connection and no message carries it (MA-01): the grant's frames, without it, are what
    // this socket sends.
    let opened;
    let grant = if protocol == Protocol::SonioxRt {
        let (key, mut init_messages) = soniox_opening(grant);
        if let Some(key) = key {
            let key = format!("Bearer {key}");
            request = request.with_header("Authorization", key.clone());
            // Soniox keeps a stream only when its first message asks for it, and takes it up again with the same key.
            if let (Some(timing), Some(first)) = (options.resume, init_messages.first_mut().and_then(serde_json::Value::as_object_mut)) {
                first.insert("enable_reconnect".into(), true.into());
                resume = Some((Resume::new(uri, timing, tokio::time::Instant::now()), key));
            }
        }
        opened = Grant { init_messages, api_key: None, ..grant.clone() };
        &opened
    } else {
        grant
    };
    let connect = connect_async_tls_with_config(request, None, true, Some(Connector::Rustls(public_tls_config())));
    // A dictation that may move on to another engine is heard whole, also when it is let go while this one is being opened.
    let late = (options.another.is_some() && !options.resumes).then(|| stop_late(stop.clone(), options.audio.clone()));
    // Stopped while it opens: nothing opened, nothing to close.
    let Some((ws, _)) = open_within(connect, super::one_stream::OPEN_TIMEOUT, late.as_ref().unwrap_or(&stop)).await? else { return Ok(()) };
    let (stop, options) = match late {
        Some(late) if *stop.borrow() => {
            sounds.ends_with(stop);
            (late, SessionOptions { resumes: true, ..options })
        }
        _ => (stop, options),
    };
    let connected = std::time::Instant::now();
    if let Some(clock) = &options.clock {
        clock.opened_at(connected);
    }
    let mut provider_seconds: Option<u64> = None;
    // The provider bills open time: the grant's limit counts from here, and ends the socket as a stop does.
    let (stop, limit_hit) = stop_at_limit(stop, session_limit(protocol, grant.max_session_seconds));
    let mut unheard = false;
    let result = stream_socket(ws, grant, protocol, sounds, stop, on_event, options, resume, &mut provider_seconds, &mut unheard).await;
    usage.open_ms = (connected.elapsed().as_millis() as u64).max(1);
    usage.provider_session_s = provider_seconds;
    usage.unheard = unheard;
    // At its limit the run has dropped (its user asks for a new token, as after AssemblyAI's own end there).
    if limit_hit.load(std::sync::atomic::Ordering::SeqCst) {
        return Err(SESSION_LIMIT_ERROR.to_string());
    }
    result
}

/// How long a socket may stay open (pure): its grant's `max_session_seconds`, for an engine that can't end a stream at a
/// length itself (Soniox, ElevenLabs); none for AssemblyAI, which ends its own there, or a grant that names none.
pub fn session_limit(protocol: Protocol, max_session_seconds: Option<u64>) -> Option<Duration> {
    max_session_seconds.filter(|s| *s > 0 && protocol != Protocol::AssemblyAiV3).map(Duration::from_secs)
}

/// A Soniox grant's key and the frames its socket sends first (pure, MA-01). From 15 January 2027 Soniox refuses a key sent
/// only in the first message, so the key goes with the connection as `Authorization: Bearer` and no frame carries it: the
/// grant's own `api_key` (API 2.0.0-ck, `soniox_rt_header`), else the one an older server put in its first message
/// (`soniox_rt`), which is taken out of every frame either way. None when the grant has neither: Soniox then refuses the
/// stream, as it would any stream without a key.
pub fn soniox_opening(grant: &Grant) -> (Option<String>, Vec<serde_json::Value>) {
    let mut key = grant.api_key.clone().filter(|k| !k.is_empty());
    let frames = grant
        .init_messages
        .iter()
        .map(|frame| {
            let mut frame = frame.clone();
            if let Some(serde_json::Value::String(inside)) = frame.as_object_mut().and_then(|fields| fields.remove("api_key"))
                && key.is_none()
                && !inside.is_empty()
            {
                key = Some(inside);
            }
            frame
        })
        .collect();
    (key, frames)
}

/// How a run its grant's limit ended ends (a dropped connection to `one_stream::classify`: a new token follows).
pub const SESSION_LIMIT_ERROR: &str = "The stream reached its grant's time limit.";

/// The stop a socket follows (its caller's), also set once `limit` has passed: it then ends as a stop does (its last
/// words asked for and kept), and the flag says the limit ended it. No limit: the caller's stop as it is.
pub fn stop_at_limit(mut outer: watch::Receiver<bool>, limit: Option<Duration>) -> (watch::Receiver<bool>, std::sync::Arc<std::sync::atomic::AtomicBool>) {
    let hit = std::sync::Arc::new(std::sync::atomic::AtomicBool::new(false));
    let Some(limit) = limit else { return (outer, hit) };
    let (tx, rx) = watch::channel(*outer.borrow());
    let flag = hit.clone();
    tokio::spawn(async move {
        let stopped = async {
            // The caller's stop, or its sender gone (read as a stop, as the socket reads it).
            while outer.changed().await.is_ok() {
                if *outer.borrow() {
                    break;
                }
            }
        };
        tokio::select! {
            _ = stopped => {}
            _ = tokio::time::sleep(limit) => flag.store(true, std::sync::atomic::Ordering::SeqCst),
            // The socket ended first: nothing more to tell it.
            _ = tx.closed() => return,
        }
        let _ = tx.send(true);
    });
    (rx, hit)
}

type Socket = tokio_tungstenite::WebSocketStream<tokio_tungstenite::MaybeTlsStream<tokio::net::TcpStream>>;

#[allow(clippy::too_many_arguments)]
async fn stream_socket(
    ws: Socket,
    grant: &Grant,
    protocol: Protocol,
    sounds: &mut Sounds,
    mut stop: watch::Receiver<bool>,
    on_event: &(impl Fn(SttEvent) + Send + 'static),
    options: SessionOptions,
    resume: Option<(Resume, String)>,
    provider_seconds: &mut Option<u64>,
    unheard: &mut bool,
) -> Result<(), String> {
    // Soniox takes pieces of any length, and each word is there sooner with short ones. AssemblyAI takes none under 50 ms.
    let shortest = if protocol == Protocol::SonioxRt { 20 } else { 50 };
    let frame_ms = grant.audio.as_ref().map(|a| a.frame_ms).unwrap_or(50).clamp(shortest, 250);
    let frame_bytes = (16_000 * 2 * frame_ms / 1000) as usize;
    let (tx, mut rx) = ws.split();
    let mut tx = Out { tx, resume, lost: false };

    let mut started = false;
    let mut pending: Vec<u8> = Vec::new();
    // Before Begin: live sessions keep one second (more, sent at once, leaves a provider throttled to about 1.25x real
    // time catching up for four times as long); dictation keeps ten, its first words being the result.
    let max_buffer = pre_begin_bytes(frame_bytes, options.pre_begin);
    // A stream that goes on for a broken one: its pace, and when the next of its waiting sound may leave.
    let mut catch_up = options.resumes.then(|| CatchUp::new(tokio::time::Instant::now()));
    let mut goes_on: Option<tokio::time::Instant> = None;
    // Its sound has ended (the next run has it), and some still waits for its pace: that is heard first.
    let mut no_more = false;
    // A dictation that may move on to another engine: let go before this one has begun, it is heard once it has, and this is
    // how long that may take.
    let mut may_be_early = options.another.is_some() && !options.resumes;
    let mut begins_by: Option<tokio::time::Instant> = None;
    // A provider that holds its turn open is made to end it (CAPTION_WAIT, backing off when that brings nothing back).
    let mut waits = CaptionWait::default();
    let mut terminating = false;
    // Once Terminate is sent, the provider gets this long to confirm before the socket is closed (A6.DR11).
    let mut terminate_deadline: Option<tokio::time::Instant> = None;
    let mut idle = tokio::time::interval(Duration::from_secs(5));
    // The last time anything went to the provider: KeepAlive follows `options.keepalive` of silence (AssemblyAI).
    let mut last_sent = tokio::time::Instant::now();
    // The provider's own words for an error, kept for the close that follows it (its reason is only "See Error message").
    let mut provider_error: Option<String> = None;
    // A Call Assistant session's names (V23-32): AssemblyAI's only; another engine never hears of them. Each with this
    // socket's streaming model's own turn silence (API_ASSIST 1.10.8).
    let mut terms = options.terms.clone().filter(|_| protocol == Protocol::AssemblyAiV3);
    let model = grant.ws_url.as_deref().and_then(super::terms::speech_model);
    // Soniox sends nothing first: its configuration (the grant's one init message) goes now and the audio after it, but
    // the session has started (the stream's Started: it is live, its busy count cleared) only at Soniox's first reply
    // that is no error, or once SONIOX_GRACE passed with neither; until then the stream's open timeout still runs.
    let mut soniox = (protocol == Protocol::SonioxRt).then(|| SonioxLines::new(options.words));
    // The other engines say of a turn only what it is now: its words are read beside its caption.
    let mut turns = TurnWords::new(options.words);
    let mut soniox_grace: Option<tokio::time::Instant> = None;
    // The last time Soniox sent anything (a reply, a pong), and when a ping went since: nothing within `options.quiet`
    // sends a ping, nothing within half as long again ends the run (a dropped connection).
    let mut heard_at = tokio::time::Instant::now();
    let mut pinged: Option<tokio::time::Instant> = None;
    if soniox.is_some() {
        for init in &grant.init_messages {
            tx.open_with(Message::text(init.to_string())).await?;
        }
        started = true;
        last_sent = tokio::time::Instant::now();
        soniox_grace = Some(last_sent + SONIOX_GRACE);
    }

    loop {
        // The connection dropped under a stream that goes on: its next one, and what the last one didn't bring. The sound
        // of the meantime waits in `sounds`.
        if tx.lost {
            rx = tx.go_on(&stop, terminate_deadline).await.ok_or(NOT_RESUMED_ERROR)?;
            continue;
        }
        tokio::select! {
            changed = stop.changed(), if !terminating => {
                if changed.is_err() || *stop.borrow() {
                    if !started && std::mem::take(&mut may_be_early) && options.audio_open() {
                        sounds.ends_with(stop.clone());
                        stop = stop_late(stop, options.audio.clone());
                        catch_up.get_or_insert_with(|| CatchUp::new(tokio::time::Instant::now()));
                        continue;
                    }
                    terminating = true;
                    // What was said while the connection was gone is still on its way here.
                    if tx.goes_on() {
                        pending.extend(sounds.waiting().await.into_iter().flatten());
                    }
                    if catch_up.is_some() && !options.audio_open() {
                        pending.clear(); // nobody listens any more
                    }
                    // More waits than its engine may have time for: true until the engine says that it is through.
                    *unheard = catch_up.is_some() && pending.len() >= frame_bytes;
                    let (until, all_sent) = send_the_end(&mut tx, protocol, started, &mut pending, frame_bytes).await;
                    *unheard |= !all_sent;
                    terminate_deadline = Some(until);
                    if protocol == Protocol::ElevenLabsRealtime {
                        last_answers(&mut rx, &mut tx, &mut waits, &mut turns, on_event, until).await;
                        return Ok(());
                    }
                }
            }
            msg = rx.next() => {
                if tx.goes_on() && matches!(msg, None | Some(Err(_) | Ok(Message::Close(_)))) {
                    tx.lost = true;
                    continue;
                }
                // Anything from Soniox (a reply, its pong) says it is there.
                if soniox.is_some() && matches!(msg, Some(Ok(_))) {
                    heard_at = tokio::time::Instant::now();
                    pinged = None;
                }
                match msg {
                    // The offer to go on after a drop, the answer to a ping: Soniox took the stream, and said no words.
                    Some(Ok(Message::Text(text))) if tx.read(text.as_str()) == Read::Own => {
                        if soniox_grace.take().is_some() && !terminating {
                            on_event(SttEvent::Started);
                        }
                    }
                    Some(Ok(Message::Text(text))) if soniox.is_some() => {
                        let lines = soniox.as_mut().expect("a Soniox stream");
                        let events = lines.take(text.as_str());
                        // Its first reply that is no error: Soniox took the stream.
                        if soniox_grace.is_some() && !terminating && !matches!(events.first(), Some(SttEvent::Error(_))) {
                            soniox_grace = None;
                            on_event(SttEvent::Started);
                        }
                        for event in events {
                            match event {
                                // An error reply ends the stream with its code (a busy Soniox is retried as a busy
                                // AssemblyAI is: `one_stream::classify`).
                                SttEvent::Error(error) => {
                                    tx.close().await;
                                    return Err(error);
                                }
                                SttEvent::Terminated => {
                                    *unheard = false;
                                    on_event(SttEvent::Terminated);
                                    tx.close().await;
                                    return Ok(());
                                }
                                event => {
                                    if let SttEvent::Partial { text } | SttEvent::Final { text, .. } = &event
                                        && !text.is_empty()
                                        && let Some(probe) = &options.probe
                                    {
                                        probe.word(std::time::Instant::now());
                                    }
                                    on_event(event);
                                }
                            }
                        }
                    }
                    Some(Ok(Message::Text(text))) => {
                        if protocol == Protocol::AssemblyAiV3
                            && let Some(seconds) = assemblyai_session_seconds(text.as_str())
                        {
                            *provider_seconds = Some(seconds);
                        }
                        if let Some(error) = provider_error_text(text.as_str()) {
                            provider_error = Some(error);
                        }
                        // The answer to a forced end: with text, a caption; without (or throttled, or "not enough
                        // audio"), the wait grows. A refusal after a forced commit is no failure: logged, never shown.
                        if let Some(answer) = commit_answer(protocol, text.as_str())
                            && waits.answered(answer)
                        {
                            eprintln!("[echoledger] captions: the provider declined a forced commit; the wait is now {} ms", waits.wait.as_millis());
                            continue;
                        }
                        if let Some(event) = protocol.parse(text.as_str()) {
                            // An interim word goes to the window as it arrives: neither the wait above nor anything else
                            // holds it back (the forced end only brings a final sooner).
                            if let SttEvent::Partial { text } | SttEvent::Final { text, .. } = &event
                                && !text.is_empty()
                            {
                                waits.caption();
                                if let Some(probe) = &options.probe {
                                    probe.word(std::time::Instant::now());
                                }
                            }
                            match &event {
                                SttEvent::Started if !started => {
                                    started = true;
                                    for init in &grant.init_messages {
                                        tx.send(Message::text(init.to_string())).await?;
                                    }
                                    // A session's names before the first words: a stream that opens while it runs hears
                                    // them from the start; one whose token was made with them hears the restore of a
                                    // session that ended before it began.
                                    if let Some(frame) = terms.as_mut().and_then(|t| t.at_begin()) {
                                        tx.send(Message::text(frame.text_for(model).to_string())).await?;
                                    }
                                    // Whole frames only: AssemblyAI ends the session (3007) on a chunk shorter than
                                    // 50 ms, so a remainder waits in `pending` for the next audio (A6.DR1).
                                    goes_on = send_waiting(&mut tx, protocol, &mut pending, frame_bytes, sounds, &mut waits, &options, &mut catch_up, &mut last_sent, &stop).await?;
                                    last_sent = tokio::time::Instant::now();
                                }
                                SttEvent::Terminated => { *unheard = false; on_event(event); tx.close().await; return Ok(()); }
                                _ => {}
                            }
                            if let Some(words) = turns.of(text.as_str(), &event) {
                                on_event(words);
                            }
                            on_event(event);
                        }
                    }
                    // A close with a code other than normal is a refusal or a failure, told with the provider's reason (a
                    // 1008 for too many new sessions is retried later, every other 1008 never: `one_stream::classify`).
                    Some(Ok(Message::Close(Some(frame)))) if !matches!(frame.code, CloseCode::Normal | CloseCode::Away) => {
                        return Err(super::one_stream::closed_error(u16::from(frame.code), frame.reason.as_str(), provider_error.as_deref()));
                    }
                    Some(Ok(Message::Close(_))) | None => return Ok(()),
                    Some(Ok(_)) => {}
                    Some(Err(e)) => return Err(format!("websocket: {e}")),
                }
            }
            // While no feature listens the audio stays on this computer (KeepAlive keeps the session).
            audio = sounds.recv(), if !terminating && !(no_more && (goes_on.is_some() || !started)) => {
                match audio {
                    Some(bytes) => {
                        pending.extend_from_slice(&bytes);
                        if started {
                            goes_on = send_waiting(&mut tx, protocol, &mut pending, frame_bytes, sounds, &mut waits, &options, &mut catch_up, &mut last_sent, &stop).await?;
                        } else if pending.len() > max_buffer {
                            let excess = pending.len() - max_buffer;
                            sounds.skip(pending.len(), excess);
                            pending.drain(..excess);
                        }
                    }
                    // All was said before its engine has begun: it waits here for that.
                    None if !started && options.another.is_some() => {
                        no_more = true;
                        begins_by = Some(tokio::time::Instant::now() + super::one_stream::OPEN_TIMEOUT);
                        catch_up.get_or_insert_with(|| CatchUp::new(tokio::time::Instant::now()));
                    }
                    // Sent at once it would be lost: an engine hears little faster than people speak, and gets
                    // TERMINATE_WAIT after its end. A stop still ends it.
                    None if catch_up.is_some() && goes_on.is_some() => no_more = true,
                    None => {
                        let (until, all_sent) = send_the_end(&mut tx, protocol, started, &mut pending, frame_bytes).await;
                        *unheard |= !all_sent;
                        // Its audio ended (a run that handed over, a microphone that stopped): ElevenLabs keeps the
                        // socket open after the commit, so its last answers are waited for as after a stop.
                        if protocol == Protocol::ElevenLabsRealtime {
                            last_answers(&mut rx, &mut tx, &mut waits, &mut turns, on_event, until).await;
                            return Ok(());
                        }
                        terminating = true;
                        terminate_deadline = Some(until);
                    }
                }
            }
            _ = tokio::time::sleep_until(begins_by.unwrap_or_else(tokio::time::Instant::now)), if begins_by.is_some() && !started && !terminating => {
                tx.close().await;
                return Err(format!("connect: no answer in {:?}", super::one_stream::OPEN_TIMEOUT));
            }
            // Sound from before the stream opened: the next of it may leave now.
            _ = tokio::time::sleep_until(goes_on.unwrap_or_else(tokio::time::Instant::now)), if started && !terminating && goes_on.is_some() => {
                goes_on = send_waiting(&mut tx, protocol, &mut pending, frame_bytes, sounds, &mut waits, &options, &mut catch_up, &mut last_sent, &stop).await?;
            }
            // Soniox said nothing for SONIOX_GRACE after its configuration, and neither refused it nor closed: started.
            _ = tokio::time::sleep_until(soniox_grace.unwrap_or_else(tokio::time::Instant::now)), if soniox_grace.is_some() && !terminating => {
                soniox_grace = None;
                on_event(SttEvent::Started);
            }
            // Soniox sent nothing for `options.quiet`: a ping (a quiet Soniox answers it during silence too). Nothing
            // within half as long again, not even its pong: the run has dropped (a new one, or AssemblyAI, takes over),
            // never shown as live with no words.
            _ = tokio::time::sleep_until(pinged.map_or(heard_at + options.quiet, |at| at + options.quiet / 2)), if soniox.is_some() && !tx.goes_on() && !terminating => {
                if pinged.is_some() {
                    tx.close().await;
                    return Err(SONIOX_SILENT_ERROR.to_string());
                }
                tx.send(Message::Ping(Default::default())).await?;
                pinged = Some(tokio::time::Instant::now());
            }
            // A stream that goes on after a drop is asked often whether it is there: also while it ends, and while sound goes.
            _ = tokio::time::sleep_until(tx.due().unwrap_or_else(tokio::time::Instant::now)), if tx.due().is_some() => tx.tick().await?,
            _ = tokio::time::sleep_until(terminate_deadline.unwrap_or_else(tokio::time::Instant::now)), if terminate_deadline.is_some() => {
                // The provider never confirmed the end: close and return instead of holding the session open.
                tx.close().await;
                return Ok(());
            }
            // Soniox ends its lines itself (endpoint detection) and shows each word as it comes: never forced.
            _ = tokio::time::sleep_until(waits.due().unwrap_or_else(tokio::time::Instant::now)), if started && !terminating && waits.due().is_some() && protocol != Protocol::SonioxRt => {
                // Speech went out and nothing came back for the wait: the provider holds the turn open (music or noise
                // under the voice keeps it from hearing a pause). Ending the turn brings its text back now.
                let waited = waits.since.map(|at| at.elapsed().as_millis()).unwrap_or_default();
                eprintln!("[echoledger] captions: no caption {waited} ms after speech, the turn is ended now ({protocol:?})");
                waits.forced_end();
                end_turn(&mut tx, protocol).await?;
                last_sent = tokio::time::Instant::now();
            }
            changed = next_terms(&mut terms), if started && !terminating && terms.is_some() => {
                match changed {
                    // A Call Assistant session started, its names changed, or it ended (their restore).
                    Some(Some(frame)) => {
                        tx.send(Message::text(frame.text_for(model).to_string())).await?;
                        last_sent = tokio::time::Instant::now();
                    }
                    Some(None) => {}
                    // Nothing more will come.
                    None => terms = None,
                }
            }
            _ = tokio::time::sleep_until(last_sent + options.keepalive), if started && !terminating && protocol.keepalive().is_some() && !tx.goes_on() => {
                // Silence, or audio held back: the session stays open without a new one being started (PILL-05).
                tx.send(Message::text(protocol.keepalive().unwrap_or(ASSEMBLYAI_KEEPALIVE))).await?;
                last_sent = tokio::time::Instant::now();
            }
            _ = idle.tick(), if started && !terminating && protocol == Protocol::ElevenLabsRealtime => {
                // ElevenLabs closes after 15 s without frames; keep the session alive with silence.
                if pending.is_empty() {
                    send_audio(&mut tx, protocol, &vec![0u8; frame_bytes]).await?;
                    sounds.added(frame_bytes);
                }
            }
        }
    }
}

/// The next frame a Call Assistant session sends the socket: `Some` with it as it changes, `None` once nothing more can
/// come (never resolves without a listener).
async fn next_terms(terms: &mut Option<super::terms::TermsListener>) -> Option<Option<super::terms::TermsFrame>> {
    match terms {
        Some(listener) => listener.next().await,
        None => std::future::pending().await,
    }
}

/// The probe hears of a frame sent (development and tests only).
fn probe_sent(options: &SessionOptions, frame: &[u8]) {
    if let Some(probe) = &options.probe {
        probe.sent(voiced(frame), std::time::Instant::now());
    }
}

/// AssemblyAI KeepAlive after this long with nothing sent (the server's grants set `inactivity_timeout` to 120 s).
pub const KEEPALIVE_AFTER: Duration = Duration::from_secs(10);

/// How long a stopped session waits for the provider's end-of-session message.
pub const TERMINATE_WAIT: Duration = Duration::from_secs(3);

/// The last part of it, for the answers alone: what still waits may take the rest of it to leave, over a slow connection too.
const ANSWERS_WAIT: Duration = Duration::from_millis(500);

/// How long the last Close may take: a connection that takes nothing any more is let go without one.
const CLOSE_WAIT: Duration = Duration::from_millis(200);

/// Soniox's configuration went and it neither replied, refused it nor closed for this long: the stream has started.
pub const SONIOX_GRACE: Duration = Duration::from_millis(1_500);

/// A Soniox stream that sent nothing for this long is pinged; with nothing within half as long again (5 s), not even
/// its pong, it has dropped.
pub const SONIOX_QUIET: Duration = Duration::from_secs(10);

/// How a run that [`SONIOX_QUIET`] ended ends (a dropped connection to `one_stream::classify`).
pub const SONIOX_SILENT_ERROR: &str = "Soniox answered neither its audio nor a ping.";

/// `connect` until it opens, at most `limit`: a provider that takes the connection and never finishes its handshake
/// holds nothing (the run ends, a dropped connection to `one_stream::classify`). None when the session is stopped
/// meanwhile, at once.
pub async fn open_within<T, E: std::fmt::Display>(connect: impl std::future::Future<Output = Result<T, E>>, limit: Duration, stop: &watch::Receiver<bool>) -> Result<Option<T>, String> {
    let mut stopping = stop.clone();
    tokio::select! {
        opened = tokio::time::timeout(limit, connect) => match opened {
            Ok(opened) => opened.map(Some).map_err(|e| format!("connect: {e}")),
            Err(_) => Err(format!("connect: no answer in {limit:?}")),
        },
        _ = stopped(&mut stopping) => Ok(None),
    }
}

/// Resolves once the session is asked to stop (or nothing can ask any more).
pub(super) async fn stopped(stop: &mut watch::Receiver<bool>) {
    loop {
        if *stop.borrow_and_update() {
            return;
        }
        if stop.changed().await.is_err() {
            return;
        }
    }
}

/// After an answer that follows Stop's commit, how long one more in flight may take to arrive once two have come.
const STOP_GRACE: Duration = Duration::from_millis(500);

/// The same while fewer than two have come: the first may be a commit already in flight, with Stop's own behind it.
const STOP_GRACE_FIRST: Duration = Duration::from_millis(1_500);

/// How long to wait for the next answer after the `answers`-th one since Stop (pure).
pub fn stop_grace(answers: usize) -> Duration {
    if answers < 2 { STOP_GRACE_FIRST } else { STOP_GRACE }
}

/// How long after a forced end a provider's refusal (`commit_throttled`, `insufficient_audio_activity`) is taken as its
/// answer: logged, never shown. Its answers carry no id, so time is what ties them to the forced end.
pub const REFUSAL_WINDOW: Duration = Duration::from_secs(4);

/// The longest a caption waits once speech has gone out: then the turn is ended (AssemblyAI `ForceEndpoint`, an
/// ElevenLabs commit) and its text comes back. Never reached while the provider sends partials.
pub const CAPTION_WAIT: Duration = Duration::from_secs(2);

/// The longest the wait grows to after forced ends that brought nothing back.
pub const CAPTION_WAIT_MAX: Duration = Duration::from_secs(8);

/// What is kept before the provider's Begin: `keep` of 16 kHz audio, in whole frames (pure).
pub fn pre_begin_bytes(frame_bytes: usize, keep: Duration) -> usize {
    let bytes = (16_000 * 2 * keep.as_millis() / 1000) as usize;
    bytes.div_ceil(frame_bytes).max(1) * frame_bytes
}

/// How a provider answered a forced end of its turn.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Answer {
    /// The turn's text came back.
    Text,
    /// The turn ended with no text (noise, no words).
    Empty,
    /// ElevenLabs declined the commit: `commit_throttled`, `insufficient_audio_activity`.
    Refused,
}

/// A provider message that ends a turn, and how (pure): AssemblyAI's final (formatted) Turn; ElevenLabs' committed
/// transcript, or its refusal of a commit. Anything else: none.
pub fn commit_answer(protocol: Protocol, raw: &str) -> Option<Answer> {
    let v: serde_json::Value = serde_json::from_str(raw).ok()?;
    let text = |key: &str| v.get(key).and_then(serde_json::Value::as_str).is_some_and(|t| !t.trim().is_empty());
    match protocol {
        Protocol::AssemblyAiV3 => {
            let ends = v.get("type")?.as_str()? == "Turn"
                && v.get("end_of_turn").and_then(serde_json::Value::as_bool) == Some(true)
                && v.get("turn_is_formatted").and_then(serde_json::Value::as_bool) == Some(true);
            ends.then(|| if text("transcript") { Answer::Text } else { Answer::Empty })
        }
        Protocol::ElevenLabsRealtime => match v.get("message_type")?.as_str()? {
            "committed_transcript" | "committed_transcript_with_timestamps" => Some(if text("text") { Answer::Text } else { Answer::Empty }),
            "commit_throttled" | "insufficient_audio_activity" => Some(Answer::Refused),
            _ => None,
        },
        // Never asked to end a turn.
        Protocol::SonioxRt => None,
    }
}

/// When a caption is overdue, and the turns ended to bring one (pure, the clock passed in where it matters).
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct CaptionWait {
    /// The first speech sent since the last caption.
    pub since: Option<tokio::time::Instant>,
    /// How long a caption may take: CAPTION_WAIT, doubled after each forced end that brought no text (to
    /// CAPTION_WAIT_MAX), back to CAPTION_WAIT with the next caption.
    pub wait: Duration,
    /// When the turn was last ended by force (or by Stop): refusals within [`REFUSAL_WINDOW`] of it are its answer.
    pub forced_at: Option<tokio::time::Instant>,
    /// That forced end has not been answered yet (by text, or by nothing).
    pub open: bool,
}

impl Default for CaptionWait {
    fn default() -> Self {
        Self { since: None, wait: CAPTION_WAIT, forced_at: None, open: false }
    }
}

impl CaptionWait {
    /// A frame went out: the first speech since the last caption starts the wait.
    pub fn sent(&mut self, frame: &[u8]) {
        self.sent_at(frame, tokio::time::Instant::now());
    }

    pub fn sent_at(&mut self, frame: &[u8], now: tokio::time::Instant) {
        if self.since.is_none() && voiced(frame) {
            self.since = Some(now);
        }
    }

    /// When the turn is ended, if speech is waiting for a caption.
    pub fn due(&self) -> Option<tokio::time::Instant> {
        self.since.map(|at| at + self.wait)
    }

    /// A caption with text came: the wait starts over.
    pub fn caption(&mut self) {
        self.since = None;
        self.wait = CAPTION_WAIT;
        self.open = false;
    }

    /// The turn was ended now.
    pub fn forced_end(&mut self) {
        self.forced_end_at(tokio::time::Instant::now());
    }

    pub fn forced_end_at(&mut self, now: tokio::time::Instant) {
        self.since = None;
        self.forced_at = Some(now);
        self.open = true;
    }

    /// A turn ended (by force, or the provider's own VAD: the answer does not say). Text resets the wait; the first
    /// nothing (or refusal) within the window of an open forced end doubles it. True for a refusal within the window:
    /// the forced end's answer, logged and never shown.
    pub fn answered(&mut self, answer: Answer) -> bool {
        self.answered_at(answer, tokio::time::Instant::now())
    }

    pub fn answered_at(&mut self, answer: Answer, now: tokio::time::Instant) -> bool {
        let in_window = self.forced_at.is_some_and(|at| now.saturating_duration_since(at) <= REFUSAL_WINDOW);
        match answer {
            Answer::Text => self.caption(),
            Answer::Empty | Answer::Refused if self.open && in_window => {
                self.wait = (self.wait * 2).min(CAPTION_WAIT_MAX);
                self.open = false;
            }
            _ => {}
        }
        answer == Answer::Refused && in_window
    }
}

/// A 16-bit PCM frame loud enough to be someone speaking (pure): room tone and the silence of a quiet app are not.
pub fn voiced(frame: &[u8]) -> bool {
    loudness(frame) >= VOICE_RMS
}

/// The level of a 16-bit PCM frame (the RMS of its samples; pure).
pub fn loudness(frame: &[u8]) -> f64 {
    let samples = frame.len() / 2;
    if samples == 0 {
        return 0.0;
    }
    let energy: f64 = frame.as_chunks::<2>().0.iter().map(|b| f64::from(i16::from_le_bytes(*b)).powi(2)).sum();
    (energy / samples as f64).sqrt()
}

/// The level (RMS of 16-bit samples, about -36 dBFS) above which a frame counts as speech for [`CAPTION_WAIT`] (and for
/// Live Assist's real silence and the person speaking, `assist::turns::SpeechConfig`).
pub const VOICE_RMS: f64 = 500.0;

/// Ends the provider's current turn so its text comes back now.
async fn end_turn(tx: &mut Out, protocol: Protocol) -> Result<(), String> {
    let msg = match protocol {
        Protocol::AssemblyAiV3 => Message::text(ASSEMBLYAI_FORCE_ENDPOINT),
        Protocol::ElevenLabsRealtime => Message::text(elevenlabs_audio_message(&[], true)),
        // Soniox's turns are never forced (its endpoint detection ends them).
        Protocol::SonioxRt => return Ok(()),
    };
    tx.send(msg).await
}

/// Sends the whole frames of `pending`. A stream that goes on for a broken one has sound from before it opened: that
/// leaves at its pace (`catch_up`), its long silences go to nobody, and what is returned is when to go on.
#[allow(clippy::too_many_arguments)]
async fn send_waiting(
    tx: &mut Out,
    protocol: Protocol,
    pending: &mut Vec<u8>,
    frame_bytes: usize,
    sounds: &Sounds,
    waits: &mut CaptionWait,
    options: &SessionOptions,
    catch_up: &mut Option<CatchUp>,
    last_sent: &mut tokio::time::Instant,
    stop: &watch::Receiver<bool>,
) -> Result<Option<tokio::time::Instant>, String> {
    let mut stopping = stop.clone();
    if catch_up.is_some() && !options.audio_open() {
        // Nobody listens any more: what still waits stays on this computer too.
        sounds.skip(pending.len(), pending.len());
        pending.clear();
    }
    while pending.len() >= frame_bytes {
        if tx.lost {
            // First the stream's next connection: what waits goes there.
            return Ok(Some(tokio::time::Instant::now()));
        }
        match catch_up.as_mut().map_or(Next::Send, |pace| pace.next(pending, frame_bytes, tokio::time::Instant::now())) {
            Next::Wait(until) => return Ok(Some(until)),
            Next::LeaveOut => {
                sounds.skip(pending.len(), frame_bytes);
                pending.drain(..frame_bytes);
            }
            Next::Send => {
                let frame: Vec<u8> = pending.drain(..frame_bytes).collect();
                tokio::select! {
                    biased;
                    sent = send_audio(tx, protocol, &frame) => sent?,
                    // The connection takes nothing at the moment, and a stop isn't waited for until it does.
                    _ = stopped(&mut stopping) => return Ok(None),
                }
                waits.sent(&frame);
                probe_sent(options, &frame);
                *last_sent = tokio::time::Instant::now();
            }
        }
    }
    Ok(None)
}

/// At the end of a session: sends what is left in `pending` padded with silence to a whole frame, so the last
/// words reach the provider without a short frame (A6.DR1).
async fn flush_remainder(tx: &mut Out, protocol: Protocol, pending: &mut Vec<u8>, frame_bytes: usize) -> Result<(), String> {
    if pending.is_empty() {
        return Ok(());
    }
    let padded = pending.len().div_ceil(frame_bytes) * frame_bytes;
    pending.resize(padded, 0);
    for frame in pending.chunks(frame_bytes) {
        send_audio(tx, protocol, frame).await?;
    }
    pending.clear();
    Ok(())
}

/// The end of a stream: what still waits of its sound, then the word that it was all. When its socket is closed at the latest,
/// whatever came back by then, and whether all of it has left: over a slow connection it may not have.
async fn send_the_end(tx: &mut Out, protocol: Protocol, started: bool, pending: &mut Vec<u8>, frame_bytes: usize) -> (tokio::time::Instant, bool) {
    let until = tokio::time::Instant::now() + TERMINATE_WAIT;
    let all = async {
        if started {
            let _ = flush_remainder(tx, protocol, pending, frame_bytes).await;
        }
        let _ = stop_now(tx, protocol).await;
    };
    (until, tokio::time::timeout_at(until - ANSWERS_WAIT, all).await.is_ok())
}

type WsSink = futures_util::stream::SplitSink<tokio_tungstenite::WebSocketStream<tokio_tungstenite::MaybeTlsStream<tokio::net::TcpStream>>, Message>;

/// A socket's messages on their way out. Those of a stream that goes on after a drop are counted and kept until they have
/// arrived (`resume`), so one that can't be sent is no error: the connection is `lost`, and the message goes over the next.
struct Out {
    tx: WsSink,
    /// With what its connections are opened with (`Authorization`).
    resume: Option<(Resume, String)>,
    lost: bool,
}

impl Out {
    /// The first message of a stream: never sent again.
    async fn open_with(&mut self, message: Message) -> Result<(), String> {
        self.tx.send(message).await.map_err(|e| e.to_string())
    }

    async fn send(&mut self, message: Message) -> Result<(), String> {
        let Some((resume, _)) = &mut self.resume else { return self.open_with(message).await };
        if !message.is_close() && !message.is_ping() {
            resume.sent(&message);
        }
        self.put(message).await
    }

    /// The goodbye of a stream that is over, for a connection that still takes it.
    async fn close(&mut self) {
        let _ = tokio::time::timeout(CLOSE_WAIT, self.send(Message::Close(None))).await;
    }

    /// `message` within the time of a ping: a connection that dropped in silence takes nothing more at some point.
    async fn put(&mut self, message: Message) -> Result<(), String> {
        let limit = self.resume.as_ref().map_or(ResumeTiming::SONIOX.ping, |(resume, _)| resume.timing().ping);
        let sent = match tokio::time::timeout(limit, self.tx.send(message)).await {
            Ok(sent) => sent.map_err(|e| e.to_string()),
            Err(_) => Err(format!("websocket: nothing could be sent for {limit:?}")),
        };
        match sent {
            Err(_) if self.goes_on() => self.lost = true,
            sent => return sent,
        }
        Ok(())
    }

    /// Whether the stream goes on when its connection drops now.
    fn goes_on(&self) -> bool {
        self.resume.as_ref().is_some_and(|(resume, _)| resume.offered())
    }

    fn read(&mut self, raw: &str) -> Read {
        self.resume.as_mut().map_or(Read::Reply, |(resume, _)| resume.read(raw, tokio::time::Instant::now()))
    }

    fn due(&self) -> Option<tokio::time::Instant> {
        self.resume.as_ref().and_then(|(resume, _)| resume.due())
    }

    async fn tick(&mut self) -> Result<(), String> {
        let Some((resume, _)) = &mut self.resume else { return Ok(()) };
        match resume.tick(tokio::time::Instant::now()) {
            Due::Ping(ping) => self.put(Message::text(ping)).await?,
            Due::Lost => self.lost = true,
            Due::Nothing => {}
        }
        Ok(())
    }

    /// The stream's next connection, with what the last one didn't bring sent again. It is tried for as long as the stream is
    /// waited for; a session that ends (`end`, or `stop` meanwhile) waits for its last words as long as it always does.
    /// None: the stream is gone. The old connection is let go without a goodbye: that would end the stream.
    async fn go_on(&mut self, stop: &watch::Receiver<bool>, end: Option<tokio::time::Instant>) -> Option<WsStream> {
        let (resume, key) = self.resume.as_mut()?;
        let timing = resume.timing();
        let (mut until, mut stopping, mut ends) = (resume.until().min(end.unwrap_or_else(|| resume.until())), stop.clone(), end.is_some());
        let since = tokio::time::Instant::now();
        while tokio::time::Instant::now() < until {
            let (uri, first) = resume.request()?;
            let attempt = take_over(uri, key.clone(), first, timing);
            tokio::pin!(attempt);
            let answer = loop {
                tokio::select! {
                    answer = &mut attempt => break answer.ok(),
                    _ = tokio::time::sleep_until(until) => break None,
                    _ = stopped(&mut stopping), if !ends => {
                        ends = true;
                        until = until.min(tokio::time::Instant::now() + TERMINATE_WAIT);
                    }
                }
            };
            if let Some((ws, answer)) = answer {
                match resume.resumed(&answer, tokio::time::Instant::now()) {
                    Resumed::With(missed) => {
                        // Counts and times only.
                        eprintln!("[echoledger] captions: the stream goes on after {} ms, {} messages sent again", since.elapsed().as_millis(), missed.len());
                        let (tx, rx) = ws.split();
                        (self.tx, self.lost) = (tx, false);
                        for message in missed {
                            self.put(message).await.ok()?;
                            if self.lost {
                                break;
                            }
                        }
                        return Some(rx);
                    }
                    Resumed::Refused => return None,
                    Resumed::Again => {}
                }
            }
            tokio::time::sleep_until(until.min(tokio::time::Instant::now() + timing.retry)).await;
        }
        None
    }
}

/// A socket's connection, before its key and its first message.
fn request(uri: Uri) -> ClientRequestBuilder {
    ClientRequestBuilder::new(uri).with_header("User-Agent", concat!("EchoLedger-Desktop/", env!("CARGO_PKG_VERSION")))
}

/// Connects to where a stream is taken over, asks for it, and waits for the answer.
async fn take_over(uri: Uri, key: String, ask: String, timing: ResumeTiming) -> Result<(Socket, String), String> {
    let mut ws = reached(uri, key, timing).await;
    let answer = async {
        ws.send(Message::text(ask)).await.map_err(|e| e.to_string())?;
        while let Some(message) = ws.next().await {
            match message.map_err(|e| e.to_string())? {
                Message::Text(answer) => return Ok(answer.to_string()),
                Message::Close(_) => break,
                _ => {}
            }
        }
        Err("closed without an answer".to_string())
    };
    let answer = tokio::time::timeout(timing.ping, answer).await.map_err(|e| e.to_string())??;
    Ok((ws, answer))
}

/// The first connection that is made. One begun while there is no network can hang long after it is back (the computer has
/// another address by then), so another is begun beside it every third of a ping. Only one of them asks for the stream.
async fn reached(uri: Uri, key: String, timing: ResumeTiming) -> Socket {
    let mut tries = FuturesUnordered::new();
    loop {
        let request = request(uri.clone()).with_header("Authorization", key.clone());
        tries.push(connect_async_tls_with_config(request, None, true, Some(Connector::Rustls(public_tls_config()))));
        let next = tokio::time::sleep(timing.ping / 3);
        tokio::pin!(next);
        loop {
            tokio::select! {
                Some(tried) = tries.next() => match tried {
                    Ok((ws, _)) => return ws,
                    Err(_) if tries.is_empty() => {
                        let soon = next.deadline().min(tokio::time::Instant::now() + timing.retry);
                        next.as_mut().reset(soon);
                    }
                    Err(_) => {}
                },
                _ = &mut next => break,
            }
        }
    }
}

type WsStream = futures_util::stream::SplitStream<tokio_tungstenite::WebSocketStream<tokio_tungstenite::MaybeTlsStream<tokio::net::TcpStream>>>;

/// ElevenLabs commits and keeps the socket open after its end was asked for. Its answers carry no id, and a commit
/// already in flight (a forced one, a VAD one) can answer first: so until two answers have come (that one and the end's
/// own) the wait after an answer is STOP_GRACE_FIRST, then STOP_GRACE; never past `until`. A provider that
/// answers the end's commit more than STOP_GRACE_FIRST after an earlier answer loses that last answer: the limit of
/// telling answers apart by order. Then the socket is closed.
async fn last_answers(rx: &mut WsStream, tx: &mut Out, waits: &mut CaptionWait, turns: &mut TurnWords, on_event: &(impl Fn(SttEvent) + Send + 'static), until: tokio::time::Instant) {
    let protocol = Protocol::ElevenLabsRealtime;
    waits.forced_end();
    let mut close_at = until;
    let mut answers = 0usize;
    while let Ok(Some(Ok(message))) = tokio::time::timeout_at(close_at, rx.next()).await {
        let Message::Text(t) = message else { continue };
        let raw = t.as_str();
        if let Some(answer) = commit_answer(protocol, raw) {
            answers += 1;
            close_at = close_at.min(tokio::time::Instant::now() + stop_grace(answers));
            if waits.answered(answer) || answer != Answer::Text {
                continue;
            }
        }
        if let Some(ev) = protocol.parse(raw) {
            if let Some(words) = turns.of(raw, &ev) {
                on_event(words);
            }
            on_event(ev);
        }
    }
    tx.close().await;
}

async fn send_audio(tx: &mut Out, protocol: Protocol, frame: &[u8]) -> Result<(), String> {
    let msg = match protocol {
        Protocol::AssemblyAiV3 | Protocol::SonioxRt => Message::binary(frame.to_vec()),
        Protocol::ElevenLabsRealtime => Message::text(elevenlabs_audio_message(frame, false)),
    };
    tx.send(msg).await
}

async fn stop_now(tx: &mut Out, protocol: Protocol) -> Result<(), String> {
    let msg = match protocol {
        Protocol::AssemblyAiV3 => Message::text(ASSEMBLYAI_TERMINATE),
        Protocol::ElevenLabsRealtime => Message::text(elevenlabs_audio_message(&[], true)),
        // An empty frame: Soniox sends what it still has, then its last reply (`finished`).
        Protocol::SonioxRt => Message::text(SONIOX_END_OF_AUDIO),
    };
    tx.send(msg).await
}
