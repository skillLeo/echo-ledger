//! Screen moments (docs/API.md "Screen moments", since v1.5): during a meeting the desktop keeps what was on the
//! shared screen at each moment, on the recording's clock, so the transcript and an AI reading it know what "this
//! page" meant. A capture thread runs beside every call recording: once a second (`sampler`) it checks the privacy
//! rules (`privacy`), finds the meeting window or the screen (`platform`), samples one frame and lets the detector
//! (`detect`) decide; a kept frame is encoded (`encode`) and sealed on disk (`store`) until the recording reached the
//! server, then sent and deleted (`upload`).

pub mod detect;
pub mod encode;
pub mod ocr;
pub mod platform;
pub mod privacy;
pub mod repeat;
pub mod sampler;
pub mod secrets;
pub mod store;
pub mod upload;
pub mod words;

use std::collections::HashSet;
use std::sync::atomic::{AtomicBool, AtomicU8, AtomicU32, Ordering};
use std::sync::{Arc, Condvar, Mutex, MutexGuard};
use std::thread::JoinHandle;
use std::time::{Duration, Instant};

use chrono::Utc;
use serde::Serialize;
use tauri::{AppHandle, Emitter, Manager};

use crate::audio::{RecordingInfo, RecordingMode};
use crate::net::api::ApiClient;
use crate::net::models::ServerConfig;
use crate::owner::Owner;
use crate::settings::ScreensDuring;
use platform::ScreenSystem;
use privacy::{Facts, HoldReason};
use sampler::{Sample, Sampler};
use store::{KeySource, ScreenKey, ScreenStore};

/// One sample a second, never more.
const SAMPLE_EVERY: Duration = Duration::from_millis(1_000);
/// The project's switch is read at the start of a recording, each try waiting this long for the server. Until it
/// answered nothing is kept (the switch fails closed), and it is read again before anything is sent.
const PROJECT_CHECK_FOR: Duration = Duration::from_secs(10);
/// How long the next try waits after the server could not answer (offline, away or slow).
const PROJECT_RETRY_EVERY: Duration = Duration::from_secs(30);

/// Sent when a screen asked for with "Capture screen now" was kept: `{"count": n}`, the recording's screens so far.
pub const CAPTURED_EVENT: &str = "screens:captured";
/// Sent when a press of "Capture screen now" came to nothing after all (the screen could not be read): `{"text": …}`.
pub const MISSED_EVENT: &str = "screens:missed";
/// What the pill says then.
pub const MISSED: &str = "Couldn't capture the screen. Try again.";
/// macOS without Screen Recording for EchoLedger: the pill's button and its refusal.
pub const ALLOW_SCREEN_CAPTURE: &str = "Allow screen capture for EchoLedger in System Settings.";

/// Why "Capture screen now" can't keep a screen now (pure), from what the pill shows: none while screens are on, not
/// sampled yet, or only waiting for the meeting window (a press then takes the meeting's screen).
pub fn press_refusal(pill: Option<&ScreensPill>) -> Option<&'static str> {
    hold_sentence(pill.filter(|p| !p.on)?.reason?)
}

/// What the pill says when a press came to nothing in `sample` (pure): the hold's own sentence (an app kept out of
/// screens showing, the permission…), else [`MISSED`].
pub fn missed_words(sample: &sampler::Sample) -> &'static str {
    match sample {
        sampler::Sample::Held(reason) => hold_sentence(*reason).unwrap_or(MISSED),
        _ => MISSED,
    }
}

/// A hold's sentence for a press (pure); none for waiting on the meeting window (a press takes the meeting's screen).
fn hold_sentence(reason: HoldReason) -> Option<&'static str> {
    Some(match reason {
        HoldReason::NoWindow | HoldReason::Minimised => return None,
        HoldReason::Permission => ALLOW_SCREEN_CAPTURE,
        HoldReason::You => "Screens are paused. Turn them on to capture this screen.",
        HoldReason::RecordingPaused => "Resume the recording to capture the screen.",
        HoldReason::ExcludedApp => "An app you keep out of screens is showing, so nothing was captured.",
        HoldReason::Starting => "Screens are still starting. Try again in a moment.",
    })
}

/// A press was waiting before a sample (`asked`), is gone after it (`waiting`: still set) and the sample kept nothing:
/// it came to nothing, and the pill says so once (pure).
pub fn press_missed(asked: bool, waiting: bool, sample: &sampler::Sample) -> bool {
    asked && !waiting && !matches!(sample, sampler::Sample::Keep { .. })
}

/// What the recording pill shows (`RecordingState.screens`); none while screens are off for this recording.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct ScreensPill {
    /// Screens are being kept now; false while paused, and `reason` says why.
    pub on: bool,
    pub reason: Option<HoldReason>,
    /// Screens kept during this recording.
    pub count: u32,
}

/// What Settings → Screen moments says about this computer and server (`screens_status`).
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct ScreensStatus {
    /// This system can capture windows and screens.
    pub supported: bool,
    /// `windows`, `macos` or `other`.
    pub platform: String,
    /// The capture draws no border (Windows 11); on Windows 10 a yellow border shows around what is captured.
    pub borderless: bool,
    /// macOS: Screen Recording is allowed for EchoLedger (always true elsewhere).
    pub permission: bool,
    /// The workspace's plan has screen moments.
    pub in_plan: bool,
    /// The server has screen moments (false once its config showed it is older, or it answered that it has no such
    /// route).
    pub on_server: bool,
}

/// How long the end of a recording waits for the screen that is just being written. The capture of its sound stops only after that,
/// and this thread asks the computer things that may never be answered (Screen Recording, the windows).
const ENDS_WITHIN: Duration = Duration::from_secs(3);

/// Wakes the capture thread early (stop).
#[derive(Default)]
struct Wake {
    stop: Mutex<bool>,
    signal: Condvar,
    /// Nobody waits for the thread any more: its recording is over, and the next one may run.
    left: AtomicBool,
}

impl Wake {
    /// Sleeps `for_` or until stopped; true when stopped.
    fn wait(&self, for_: Duration) -> bool {
        let stop = self.stop.lock().unwrap_or_else(|p| p.into_inner());
        if *stop {
            return true;
        }
        let (stop, _) = self.signal.wait_timeout(stop, for_).unwrap_or_else(|p| p.into_inner());
        *stop
    }

    fn stop(&self) {
        *self.stop.lock().unwrap_or_else(|p| p.into_inner()) = true;
        self.signal.notify_all();
    }

    fn stopped(&self) -> bool {
        *self.stop.lock().unwrap_or_else(|p| p.into_inner())
    }

    fn is_left(&self) -> bool {
        self.left.load(Ordering::SeqCst)
    }
}

/// What the capture thread shares with the pill and the captions.
#[derive(Default)]
struct Live {
    user_paused: AtomicBool,
    /// Pointing words were heard since the last sample.
    words: AtomicBool,
    /// "Capture screen now" was pressed since the last sample.
    manual: AtomicBool,
    count: AtomicU32,
    pill: Mutex<Option<ScreensPill>>,
    /// The last sample found screens off for this recording (Settings, the plan, the server, the project).
    off: AtomicBool,
    /// The person turned screens on or off in the pill during this recording (SCR-01): their choice stands until the
    /// recording ends, whatever the default says.
    chosen: AtomicBool,
    /// This recording is a call: it started as one, or a meeting app came on while it ran (it stays one until it ends).
    call: AtomicBool,
    /// A picture screen help already took, kept at the next sample as if "Capture screen now" took it (screen help's
    /// Keep): only while screens are on and not held (but for want of the meeting window: [`takes_given`]), and only in
    /// the recording it was given in.
    given: Mutex<Option<Given>>,
}

/// Screen help's picture for screen moments, for exactly one recording, and its reply.
struct Given {
    recording: String,
    frame: platform::Frame,
    /// When screen help took it: its moment in the recording ([`Taken::at_ms`]).
    taken: Taken,
    reply: KeepReply,
}

/// When screen help took a picture it gives to Keep: the instant, and the recording that ran then with its own clock
/// (read together at the look; none when no recording ran).
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Taken {
    pub at: Instant,
    pub moment: Option<crate::audio::Moment>,
}

impl Taken {
    /// Its moment on `recording`'s clock, kept by the sample at `sample_at_ms`, `age` after it was taken (pure): the
    /// recording's own clock noted at the look when it is this recording (paused time left out, as that clock leaves
    /// it out), else the sample's moment less its age ([`given_at_ms`]).
    pub fn at_ms(&self, recording: &str, sample_at_ms: u64, age: Duration) -> u64 {
        match &self.moment {
            Some(moment) if moment.recording == recording => moment.elapsed_ms.min(sample_at_ms),
            _ => given_at_ms(sample_at_ms, age),
        }
    }
}

/// The kept picture's moment on the recording's clock when it wasn't noted at the look (pure): the sample's moment
/// less the picture's age, never before the recording began.
pub fn given_at_ms(sample_at_ms: u64, age: Duration) -> u64 {
    sample_at_ms.saturating_sub(u64::try_from(age.as_millis()).unwrap_or(u64::MAX))
}

/// Whether a sample keeps screen help's picture given for it (pure): while screens are on, and while they are held only
/// for want of the meeting window (not found, or minimised): the picture was taken already and doesn't need it, as a
/// press doesn't (the sampler takes the screen for one). Any other hold (paused, the permission, an app kept out,
/// starting) or screens off drops it, and its reply says it wasn't kept.
pub fn takes_given(sample: &Sample) -> bool {
    matches!(sample, Sample::Watching | Sample::Keep { .. } | Sample::Held(HoldReason::NoWindow | HoldReason::Minimised))
}

/// Says once whether screen help's picture was kept: `true` once it is stored; dropped unsaid (screens off or held,
/// a failure, its recording ended, another recording began) it says `false`.
pub struct KeepReply(Option<Box<dyn FnOnce(bool) + Send>>);

impl KeepReply {
    pub fn new(reply: impl FnOnce(bool) + Send + 'static) -> Self {
        KeepReply(Some(Box::new(reply)))
    }

    fn say(mut self, kept: bool) {
        if let Some(reply) = self.0.take() {
            reply(kept);
        }
    }

    /// Never said (the caller says why at once).
    fn unsaid(mut self) {
        self.0 = None;
    }
}

impl Drop for KeepReply {
    fn drop(&mut self) {
        if let Some(reply) = self.0.take() {
            reply(false);
        }
    }
}

/// Whether a recording of `mode` can keep screens at all (pure): a two-sided recording (a call, or a meeting started by
/// hand); a voice note never does, and dictation is no recording.
pub fn captures(mode: RecordingMode) -> bool {
    mode == RecordingMode::Call
}

/// Whether a recording starts with screens on (pure, SCR-01): a call does; a meeting started by hand only when the
/// person chose every meeting in Settings.
pub fn starts_on(during: ScreensDuring, call: bool) -> bool {
    call || during == ScreensDuring::AllMeetings
}

/// Whether a two-sided recording is a call (pure, SCR-01): started by itself (call detection, the Record? chip, the
/// backup start), for a meeting app (Record now with Zoom on, Live Assist beside Meet), or with a meeting app on now.
/// A recording started by hand with nothing on (the shortcut, Captions, the Record page) is not.
pub fn is_call(auto: bool, source_app: &str, meeting_on: bool) -> bool {
    auto || meeting_on || (!source_app.is_empty() && source_app != crate::detect::classify::SourceApp::Other.as_str())
}

impl Live {
    /// A new recording: nothing kept or chosen yet, and screens on or off as the default says for it. What the last
    /// recording was (a call, the person's choice) ends with it: the next one starts from its own default.
    fn begin(&self, call: bool, during: ScreensDuring) {
        self.words.store(false, Ordering::SeqCst);
        self.manual.store(false, Ordering::SeqCst);
        self.count.store(0, Ordering::SeqCst);
        self.off.store(false, Ordering::SeqCst);
        self.chosen.store(false, Ordering::SeqCst);
        self.call.store(call, Ordering::SeqCst);
        self.user_paused.store(!starts_on(during, call), Ordering::SeqCst);
        *lock(&self.pill) = None;
        // A picture given in the recording before never becomes a moment of this one (it says it wasn't kept).
        let before = lock(&self.given).take();
        drop(before);
    }

    /// Screen help's picture for the sample of `recording`, only its own: one given in another recording (a new one
    /// starting while this capture ends) stays where it is ([`Self::begin`] clears what is left of an older one).
    fn take_given(&self, recording: &str) -> Option<Given> {
        let mut given = lock(&self.given);
        if given.as_ref().is_some_and(|g| g.recording == recording) { given.take() } else { None }
    }

    /// Each sample: a meeting app that came on makes the recording a call, and screens follow the default for it until
    /// the person chose in the pill (their choice and a `screenMoments: false` in Settings always stand).
    fn follow(&self, during: ScreensDuring, meeting_on: bool) {
        if meeting_on {
            self.call.store(true, Ordering::SeqCst);
        }
        if !self.chosen.load(Ordering::SeqCst) {
            self.user_paused.store(!starts_on(during, self.call.load(Ordering::SeqCst)), Ordering::SeqCst);
        }
    }
}

/// The recording's project switch, one per recording (a read still going for the last recording never reaches the
/// next one): 0 not known yet, 1 keeps screens, 2 screens off.
fn project_of(cell: &AtomicU8) -> Option<bool> {
    match cell.load(Ordering::SeqCst) {
        1 => Some(true),
        2 => Some(false),
        _ => None,
    }
}

struct Running {
    recording: String,
    wake: Arc<Wake>,
    thread: JoinHandle<()>,
}

impl Running {
    /// Waits up to `within` for the thread, which was told to stop. One that hangs is left behind: it keeps no screen any more and
    /// leaves `live` to the next recording.
    fn end(self, live: &Live, within: Duration) {
        let hung = self.wake.clone();
        crate::audio::in_time::ends_within([self.thread], within);
        hung.left.store(true, Ordering::SeqCst);
        *lock(&live.pill) = None;
    }
}

/// Screen moments of the app: the key, what the server and the plan said, and the capture of the running recording.
pub struct Screens {
    system: Box<dyn ScreenSystem>,
    keys: Box<dyn KeySource>,
    key: Mutex<Option<Arc<ScreenKey>>>,
    /// The plan leaves screen moments out (`403 feature_not_in_plan`, or the config's plan) until a config says otherwise.
    plan_off: AtomicBool,
    /// The server answered that it has no screen routes (`404 not_found`); for this run.
    server_missing: AtomicBool,
    /// The last server config came from a server older than screen moments: it has no `plan`, which every v1.5 config
    /// has. Read from each fresh config (at start and before each upload round), never from cached library items,
    /// which keep the shape they had before the server was updated.
    server_old: AtomicBool,
    /// Windows: EchoLedger's main window is hidden from screen captures while a whole screen is captured, so a main
    /// window built meanwhile starts hidden too.
    own_hidden: AtomicBool,
    running: Mutex<Option<Running>>,
    live: Arc<Live>,
}

fn lock<T>(m: &Mutex<T>) -> MutexGuard<'_, T> {
    m.lock().unwrap_or_else(|p| p.into_inner())
}

impl Screens {
    pub fn new(system: Box<dyn ScreenSystem>, keys: Box<dyn KeySource>) -> Self {
        Self {
            system,
            keys,
            key: Mutex::new(None),
            plan_off: AtomicBool::new(false),
            server_missing: AtomicBool::new(false),
            server_old: AtomicBool::new(false),
            own_hidden: AtomicBool::new(false),
            running: Mutex::new(None),
            live: Arc::default(),
        }
    }

    /// The system's capture (Windows.Graphics.Capture, ScreenCaptureKit), or a stand-in in tests.
    pub fn system(&self) -> &dyn ScreenSystem {
        self.system.as_ref()
    }

    /// The key screens are sealed with, read from the keychain (or made) on first use.
    pub fn key(&self) -> Option<Arc<ScreenKey>> {
        let mut key = lock(&self.key);
        if key.is_none() {
            match self.keys.load_or_create() {
                Ok(bytes) => *key = Some(Arc::new(ScreenKey::from_bytes(&bytes))),
                Err(e) => eprintln!("[echoledger] screen key unavailable: {e}"),
            }
        }
        key.clone()
    }

    /// A fresh server config: its plan says whether screen moments are in it. A config without a plan comes from a
    /// server older than screen moments (plans and screens are both v1.5); it says nothing about the plan, so a
    /// `403 feature_not_in_plan` it answered stays in force.
    pub fn note_config(&self, config: &ServerConfig) {
        self.server_old.store(config.plan.is_none(), Ordering::SeqCst);
        if let Some(in_plan) = config.screens_in_plan() {
            self.plan_off.store(!in_plan, Ordering::SeqCst);
        }
    }

    pub fn in_plan(&self) -> bool {
        !self.plan_off.load(Ordering::SeqCst)
    }

    /// The server answered `403 feature_not_in_plan`: nothing is captured until a config says the plan has screens.
    pub fn plan_lacks_screens(&self) {
        self.plan_off.store(true, Ordering::SeqCst);
    }

    /// A screen list as the pages show it: `None` hides screen moments on a server without them (`404 not_found`) or a
    /// plan without them (`403 feature_not_in_plan`, which also stops the capture until a config says otherwise).
    pub fn listed(&self, answer: crate::error::AppResult<serde_json::Value>) -> crate::error::AppResult<Option<serde_json::Value>> {
        match answer {
            Err(e) if e.code() == Some("feature_not_in_plan") => {
                self.plan_lacks_screens();
                Ok(None)
            }
            other => crate::commands::when_available(other),
        }
    }

    /// The server has screen moments, as far as is known: neither its config nor a `404 not_found` said otherwise.
    /// Before the first config (offline at start) it counts as yes; a 404 from the first upload then ends it.
    pub fn on_server(&self) -> bool {
        !self.server_missing.load(Ordering::SeqCst) && !self.server_old.load(Ordering::SeqCst)
    }

    /// EchoLedger's main window is to be hidden from screen captures now (Windows, while a whole screen is captured).
    pub fn own_hidden(&self) -> bool {
        self.own_hidden.load(Ordering::SeqCst)
    }

    /// The pill's chip while a recording captures screens (or could, once a pause ends).
    pub fn pill(&self) -> Option<ScreensPill> {
        if lock(&self.running).is_none() {
            return None;
        }
        lock(&self.live.pill).clone()
    }

    /// One tap in the pill: screens off or on for this recording; the choice stands until it ends (SCR-01).
    pub fn set_paused(&self, paused: bool) {
        self.live.chosen.store(true, Ordering::SeqCst);
        self.live.user_paused.store(paused, Ordering::SeqCst);
        let mut pill = lock(&self.live.pill);
        if let Some(pill) = pill.as_mut() {
            if paused {
                pill.on = false;
                pill.reason = Some(HoldReason::You);
            } else if pill.reason == Some(HoldReason::You) {
                // Until the next sample says on or why it waits, the chip reads "starting" instead of "paused by you".
                pill.reason = None;
            }
        }
    }

    /// The running recording captures screens: a call whose screens are not off (Settings, the plan, the server, the
    /// project). Capture screen now is offered only then.
    pub fn on(&self) -> bool {
        lock(&self.running).is_some() && !self.live.off.load(Ordering::SeqCst)
    }

    /// Why a press of "Capture screen now" can't keep a screen now (see [`press_refusal`]).
    pub fn refusal(&self) -> Option<&'static str> {
        if lock(&self.running).is_none() {
            return None;
        }
        press_refusal(lock(&self.live.pill).as_ref())
    }

    /// "Capture screen now" in the pill (or its shortcut): the next sample keeps the screen whatever it shows. False when no
    /// recording captures screens, or its screens are off.
    pub fn capture_now(&self) -> bool {
        if !self.on() {
            return false;
        }
        self.live.manual.store(true, Ordering::SeqCst);
        true
    }

    /// Screen help's Keep: `frame` (the picture it looked at, `taken` then) is kept at the next sample as a screen
    /// moment of the running recording, as "Capture screen now" keeps one, at the moment it was taken; `reply` hears
    /// whether it was stored. False (and no reply) when no recording captures screens, or its screens are off; a sample
    /// that finds them held (but for want of the meeting window, [`takes_given`]) drops it, and the reply says it
    /// wasn't kept, as it does when the recording ends first.
    pub fn keep_frame(&self, frame: platform::Frame, taken: Taken, reply: KeepReply) -> bool {
        // Given while the recording is held: one that ends meanwhile finds it at its capture's end and drops it.
        let before = {
            let running = lock(&self.running);
            match running.as_ref() {
                Some(running) if !self.live.off.load(Ordering::SeqCst) => {
                    lock(&self.live.given).replace(Given { recording: running.recording.clone(), frame, taken, reply })
                }
                _ => {
                    // No reply: the person hears why at once.
                    reply.unsaid();
                    return false;
                }
            }
        };
        drop(before);
        true
    }

    /// A caption line of the running recording: pointing words take a screen at the next sample.
    pub fn heard(&self, text: &str) {
        if lock(&self.running).is_some() && words::points_at_screen(text) {
            self.live.words.store(true, Ordering::SeqCst);
        }
    }

    pub fn status(&self) -> ScreensStatus {
        let platform = if cfg!(windows) {
            "windows"
        } else if cfg!(target_os = "macos") {
            "macos"
        } else {
            "other"
        };
        ScreensStatus {
            supported: self.system.supported(),
            platform: platform.into(),
            borderless: self.system.borderless(),
            permission: self.system.permission(),
            in_plan: self.in_plan(),
            on_server: self.on_server(),
        }
    }
}

/// The project's `screens` switch in a `GET /api/clients` answer (pure). A missing switch is on (a server older than
/// it); a project the list does not have keeps none (deleted, or not this workspace's); `None` when the answer is not
/// a list.
fn project_flag(list: &serde_json::Value, client_id: &str) -> Option<bool> {
    let list = list["data"].as_array()?;
    Some(list.iter().find(|c| c["id"].as_str() == Some(client_id)).is_some_and(|c| c.get("screens").and_then(serde_json::Value::as_bool).unwrap_or(true)))
}

/// Does the project `client_id` keep screens? `None` while it cannot be known: not paired, the server away or slower
/// than [`PROJECT_CHECK_FOR`].
async fn read_project(app: AppHandle, client_id: String) -> Option<bool> {
    let api = app.state::<crate::AppState>().api().ok()?;
    let list = tokio::time::timeout(PROJECT_CHECK_FOR, api.clients()).await.ok()?.ok()?;
    project_flag(&list, &client_id)
}

/// Reads the project's switch into `cell` until the server answered, a try every `retry`, while `running` says the
/// recording goes on. Until then the cell says "not known" and the capture keeps nothing.
async fn settle_project<F, Fut>(mut read: F, cell: &AtomicU8, running: impl Fn() -> bool, retry: Duration)
where
    F: FnMut() -> Fut,
    Fut: std::future::Future<Output = Option<bool>>,
{
    while running() {
        if let Some(keeps) = read().await {
            cell.store(if keeps { 1 } else { 2 }, Ordering::SeqCst);
            return;
        }
        tokio::time::sleep(retry).await;
    }
}

/// "Capture slides automatically" for a meeting in `app` (pure): on unless the person turned it off for that app.
pub fn automatic_for(off: &[String], app: &str) -> bool {
    !off.iter().any(|a| a == app)
}

/// The mode the capture looks with now (pure): the one chosen in Settings, but the meeting window while only a call page beside
/// a never-record site is there (`beside`). No meeting is known then, so which screen that call is on can't be told, and the
/// main one may show anything: the capture holds, but for a press.
fn mode_now(chosen: &str, beside: bool) -> &str {
    if beside { privacy::MEETING_WINDOW } else { chosen }
}

/// The most characters of a window title the server keeps (`window_title`, docs/API.md).
pub const WINDOW_TITLE_CHARS: usize = 255;

/// What a kept screen shows (AIX-01, pure): for a capture of the meeting window (`target`), the meeting's app (else
/// the recording's own, when it is an app) and the window's title. Nothing for a whole screen, which may show any app,
/// nor when the app is on the excluded list, by its process, its name or its key. Sent with the screen so the For AI
/// export can say where each screen came from.
pub fn about_screen(
    source_app: &str,
    meeting: Option<&platform::MeetingTree>,
    target: Option<platform::Target>,
    window_title: Option<&str>,
    excluded: &[String],
) -> store::ScreenAbout {
    use crate::detect::classify::SourceApp;
    if !matches!(target, Some(platform::Target::Window(_))) {
        return store::ScreenAbout::default();
    }
    let app = meeting.map(|m| m.app).or_else(|| SourceApp::from_wire(source_app)).filter(|a| !matches!(a, SourceApp::Other | SourceApp::VoiceNote | SourceApp::PhoneCall));
    let listed = meeting.is_some_and(|m| privacy::is_excluded(&m.name, excluded))
        || app.is_some_and(|a| privacy::is_excluded(a.label(), excluded) || privacy::is_excluded(a.as_str(), excluded));
    if listed {
        return store::ScreenAbout::default();
    }
    let window_title = window_title
        .map(|t| t.split_whitespace().collect::<Vec<_>>().join(" "))
        .filter(|t| !t.is_empty())
        .map(|t| t.chars().take(WINDOW_TITLE_CHARS).collect());
    store::ScreenAbout { app: app.map(|a| a.label().to_string()), window_title }
}

/// The apps with automatic slides off after the pill's switch for `app` (pure).
pub fn with_automatic(off: &[String], app: &str, on: bool) -> Vec<String> {
    let mut list: Vec<String> = off.iter().filter(|a| a.as_str() != app).cloned().collect();
    if !on {
        list.push(app.to_string());
    }
    list
}

/// A two-sided recording started: its capture thread starts too (it keeps nothing until the rules allow it). Voice
/// notes and dictation never capture. A call starts with screens on, a meeting started by hand with them off (SCR-01:
/// `screensDuring`), and the pill turns them on or off. The sound tests never come here, and a real call that starts
/// during one keeps its moments.
pub fn on_recording_started(app: &AppHandle, info: &RecordingInfo) {
    if !captures(info.mode) {
        return;
    }
    let state = app.state::<crate::AppState>();
    let screens = &state.screens;
    let mut running = lock(&screens.running);
    if running.is_some() {
        return;
    }
    let live = screens.live.clone();
    let auto = state.auto_started.load(Ordering::SeqCst);
    live.begin(is_call(auto, &info.source_app, state.detect.meeting().is_some()), state.settings().screens_during);
    let wake = Arc::new(Wake::default());
    // The Inbox keeps screens; a project's switch is read first.
    let project = Arc::new(AtomicU8::new(if info.client_id.is_some() { 0 } else { 1 }));
    if let Some(client) = info.client_id.clone() {
        let (app, project, wake) = (app.clone(), project.clone(), wake.clone());
        tauri::async_runtime::spawn(async move {
            settle_project(|| read_project(app.clone(), client.clone()), &project, || !wake.stopped(), PROJECT_RETRY_EVERY).await;
        });
    }
    let recording = info.client_ref.clone();
    let thread = {
        let (app, recording, wake, source) = (app.clone(), recording.clone(), wake.clone(), info.source_app.clone());
        std::thread::Builder::new().name("el-screens".into()).spawn(move || capture_loop(&app, &recording, &source, &live, &project, &wake))
    };
    match thread {
        Ok(thread) => *running = Some(Running { recording, wake, thread }),
        Err(e) => eprintln!("[echoledger] screen capture thread: {e}"),
    }
}

/// The recording ended: the capture stops (a screen being written is finished first, when the computer lets it: [`ENDS_WITHIN`]). Returns the recording whose
/// capture ran.
pub async fn on_recording_ended(app: &AppHandle) -> Option<String> {
    let running = lock(&app.state::<crate::AppState>().screens.running).take()?;
    running.wake.stop();
    let recording = running.recording.clone();
    let live = app.state::<crate::AppState>().screens.live.clone();
    let _ = tauri::async_runtime::spawn_blocking(move || running.end(&live, ENDS_WITHIN)).await;
    Some(recording)
}

/// Deletes every stored screen of `recording` (the recording was discarded, undone, cut or skipped for good).
pub fn forget(app: &AppHandle, recording: &str) {
    ScreenStore::in_dir(&app.state::<crate::AppState>().data_dir).forget(recording);
}

/// The kept recording reached the server as `session_id`: its screens may go.
pub fn link(app: &AppHandle, recording: &str, session_id: &str) {
    if let Err(e) = ScreenStore::in_dir(&app.state::<crate::AppState>().data_dir).link(recording, session_id) {
        eprintln!("[echoledger] linking screens of {recording}: {e}");
    }
}

/// Deletes what can never be sent; `waiting`: the recordings still deciding, queued or skipped.
pub fn sweep(app: &AppHandle, mut waiting: HashSet<String>) {
    let state = app.state::<crate::AppState>();
    if let Some(running) = lock(&state.screens.running).as_ref() {
        waiting.insert(running.recording.clone());
    }
    ScreenStore::in_dir(&state.data_dir).sweep(&waiting, state.owner().as_ref(), Utc::now());
}

/// Whether screens are due to be sent now.
pub fn due(app: &AppHandle) -> bool {
    let state = app.state::<crate::AppState>();
    !ScreenStore::in_dir(&state.data_dir).due(Utc::now(), state.owner().as_ref()).is_empty()
}

/// Sends the screens that are due (the upload worker, after the recordings) for `current`, the account of the sign-in
/// `api` is (read with it, never later: a sign-in since does not send its screens with this token). A server without
/// screen moments or a plan without them ends the capture and deletes the stored screens of that account: they could
/// never be sent (another account's wait for it). Returns how many were sent.
pub async fn send(app: &AppHandle, api: &ApiClient, current: Option<&Owner>) -> usize {
    let state = app.state::<crate::AppState>();
    let store = ScreenStore::in_dir(&state.data_dir);
    let current = current.cloned();
    if store.due(Utc::now(), current.as_ref()).is_empty() {
        return 0;
    }
    let Some(key) = state.screens.key() else { return 0 };
    let drain = upload::drain(api, &store, &key, current.as_ref(), Utc::now()).await;
    // The server was busy decoding pictures: the upload worker comes back after its wait instead of its usual 30 s.
    if let Some(after) = drain.busy_for {
        let app = app.clone();
        tauri::async_runtime::spawn(async move {
            tokio::time::sleep(Duration::from_secs(after)).await;
            app.state::<crate::AppState>().upload_notify.notify_one();
        });
    }
    match drain.stopped {
        Some(upload::Next::ServerMissing) => {
            state.screens.server_missing.store(true, Ordering::SeqCst);
            store.forget_for(current.as_ref());
        }
        Some(upload::Next::NotInPlan) => {
            state.screens.plan_lacks_screens();
            store.forget_for(current.as_ref());
        }
        _ => {}
    }
    drain.sent
}

/// How long the capture thread waits for the main thread to hide EchoLedger's windows (Windows).
#[cfg(windows)]
const SHIELD_WAIT: Duration = Duration::from_secs(2);

/// Windows: a monitor's capture cannot leave EchoLedger's own windows out of its picture as macOS does, so while a
/// whole screen is captured every EchoLedger window (the main window, the pill, the captions, the Live Assist card…) is
/// hidden from screen captures whatever "Hide EchoLedger from screen sharing" says (a black box on Windows before 19041,
/// which cannot leave it out), and given back to that setting once the capture closed (the privacy service sets each
/// flag and reads it back: `privacy::capture_hidden`). Waits until Windows applied them; true when every window's flag
/// reads back as asked (a screen is captured only then).
#[cfg(windows)]
fn hide_own_windows(app: &AppHandle, hidden: bool) -> bool {
    app.state::<crate::AppState>().screens.own_hidden.store(hidden, Ordering::SeqCst);
    let handle = app.clone();
    let (tx, rx) = std::sync::mpsc::channel();
    let posted = app.run_on_main_thread(move || {
        // On the main thread the change takes effect before the call returns; the capture policy decides each affinity
        // (the shield is part of it), never this caller.
        let labels = handle.try_state::<crate::privacy::Privacy>().map(|p| p.registered().into_iter().map(|(label, _)| label).collect::<Vec<_>>()).unwrap_or_default();
        let done = crate::privacy::apply_each(labels, |label| handle.get_webview_window(label).map(|_| crate::privacy::apply_policy(&handle, label)));
        let _ = tx.send(done);
    });
    posted.is_ok() && rx.recv_timeout(SHIELD_WAIT).unwrap_or(false)
}

/// A screen "Capture screen now" asked for could not be written (encoding or storing failed): the pill says so.
fn missed(app: &AppHandle, trigger: detect::Trigger) {
    if trigger == detect::Trigger::Manual {
        let _ = app.emit(MISSED_EVENT, serde_json::json!({ "text": MISSED }));
    }
}

/// The capture thread of one recording: once a second the sampler, and a kept frame encoded and sealed on disk.
fn capture_loop(app: &AppHandle, recording: &str, source_app: &str, live: &Live, project: &AtomicU8, wake: &Wake) {
    let state = app.state::<crate::AppState>();
    let system = state.screens.system();
    system.thread_init();
    let store = ScreenStore::in_dir(&state.data_dir);
    let key = state.screens.key();
    let clock = Instant::now();
    #[cfg(not(windows))]
    let mut sampler = Sampler::new(system);
    #[cfg(windows)]
    let mut sampler = Sampler::new(system).with_shield(Box::new(|hidden| hide_own_windows(app, hidden)));
    let show = |pill: Option<ScreensPill>| *lock(&live.pill) = pill;
    // The last screen kept in this recording that is not itself a repeat, and its stored file: a repeat of it soon after
    // is stored marked as one, and sent only if the server does not hold it (`repeat`, `upload`). Repeats never move
    // it, so a chain of them never reaches past the window.
    let mut base: Option<(repeat::Fingerprint, String)> = None;
    while !wake.wait(SAMPLE_EVERY) {
        let settings = state.settings();
        let meeting = state.detect.meeting();
        live.follow(settings.screens_during, meeting.is_some());
        sampler.set_automatic(automatic_for(&settings.screen_auto_off, source_app));
        // Another app shares the screen (the share safety net saw its bar): it captures the screen itself, so the
        // screen moments look every few seconds instead of every second (`sampler::SHARE_LOOK_EVERY_MS`).
        sampler.set_sharing(app.try_state::<crate::privacy::Privacy>().is_some_and(|p| p.share_seen.lock().unwrap_or_else(|e| e.into_inner()).is_some()));
        let facts = Facts {
            enabled: settings.screen_moments,
            call: true,
            plan: state.screens.in_plan(),
            server: state.screens.on_server(),
            project: project_of(project),
            supported: true,
            keychain: key.is_some(),
            permission: true,
            user_paused: live.user_paused.load(Ordering::SeqCst),
            recording_paused: state.capture.is_paused(),
        };
        let beside = meeting.is_none() && state.detect.meeting_for_share().is_some();
        let wanted = platform::Wanted { mode: mode_now(&settings.screen_target, beside), meeting: meeting.as_ref(), excluded: &settings.screen_excluded_apps, site_rules: &settings.site_rules };
        let asked = live.manual.load(Ordering::SeqCst);
        let sample = sampler.tick_asked(facts, &wanted, clock.elapsed().as_millis() as u64, &live.words, &live.manual);
        // It hung there, and the end of its recording did not wait for it.
        if wake.is_left() {
            break;
        }
        if press_missed(asked, live.manual.load(Ordering::SeqCst), &sample) {
            let _ = app.emit(MISSED_EVENT, serde_json::json!({ "text": missed_words(&sample) }));
        }
        let count = live.count.load(Ordering::SeqCst);
        // Screens off or back on for this recording: Capture screen now greys or comes back (`AppStatus.screensOn`).
        if live.off.swap(matches!(sample, Sample::Off(_)), Ordering::SeqCst) != matches!(sample, Sample::Off(_)) {
            crate::actions::emit_status(app);
        }
        // Screen help's Keep: its picture, while screens are on or wait only for the meeting window ([`takes_given`]), in
        // the recording it was given in; else it is dropped, and its reply says it wasn't kept.
        let given = live.take_given(recording).filter(|_| takes_given(&sample));
        let from_screen_help = given.is_some();
        // A hold the picture is kept through stays on the pill.
        let held = if let Sample::Held(reason) = &sample { Some(*reason) } else { None };
        let mut reply = None;
        let mut taken = None;
        let (frame, trigger) = match (sample, given) {
            (_, Some(given)) => {
                reply = Some(given.reply);
                taken = Some(given.taken);
                (given.frame, detect::Trigger::Manual)
            }
            (Sample::Off(_), None) => {
                show(None);
                continue;
            }
            (Sample::Held(reason), None) => {
                show(Some(ScreensPill { on: false, reason: Some(reason), count }));
                continue;
            }
            (Sample::Watching, None) => {
                show(Some(ScreensPill { on: true, reason: None, count }));
                continue;
            }
            (Sample::Keep { frame, trigger }, None) => (frame, trigger),
        };
        // The moment on the recording's clock, read before encoding takes its time; screen help's picture at the moment
        // it was taken (on this recording's clock as noted at the look).
        let sample_at_ms = state.capture.elapsed_ms();
        let at_ms = taken.map_or(sample_at_ms, |taken| taken.at_ms(recording, sample_at_ms, taken.at.elapsed()));
        // The app and window it shows, for a capture of the meeting window only (never a whole screen, nor an excluded app);
        // nothing about a picture screen help took of another window.
        let target = if from_screen_help { None } else { sampler.target() };
        let about = about_screen(source_app, meeting.as_ref(), target, target.and_then(|t| system.window_title(t)).as_deref(), &settings.screen_excluded_apps);
        let print = repeat::Fingerprint::of(&frame.bgra, frame.width, frame.height, frame.stride, at_ms);
        let repeat_of = match (print.as_ref(), base.as_ref()) {
            (Some(print), Some((last, file))) if print.repeats(last) => Some(file.clone()),
            _ => None,
        };
        if let Some(key) = key.as_ref()
            && !wake.stopped()
        {
            match encode::encode_kept(&frame.bgra, frame.width, frame.height, frame.stride) {
                // Its recording may be sent or deleted already: nothing is added to it any more.
                Ok(_) if wake.is_left() => {
                    eprintln!("[echoledger] a screen was ready only after the end of its recording; it is not kept");
                    break;
                }
                Ok(encoded) if encoded.webp.len() <= encode::MAX_BYTES => {
                    let added = store.add(recording, key, &encoded.webp, at_ms, encoded.width, encoded.height, trigger.as_str(), Utc::now());
                    if let Ok(stored) = added.as_ref()
                        && let Err(e) = store.describe(recording, key, &stored.file, &about)
                    {
                        eprintln!("[echoledger] keeping what a screen shows: {e}");
                    }
                    // Screen help hears its picture was kept (a failure below drops the reply: not kept).
                    if added.is_ok()
                        && let Some(reply) = reply.take()
                    {
                        reply.say(true);
                    }
                    match added {
                        Ok(stored) if repeat_of.is_some() => {
                            // Not a new screen for the pill: it goes only if the server lacks the one it repeats.
                            if let Err(e) = store.mark_repeat(recording, &stored.file, repeat_of.as_deref().unwrap_or_default()) {
                                eprintln!("[echoledger] marking a repeated screen: {e}");
                            }
                            if wake.is_left() {
                                break;
                            }
                            if trigger == detect::Trigger::Manual {
                                let _ = app.emit(CAPTURED_EVENT, serde_json::json!({ "count": live.count.load(Ordering::SeqCst) }));
                            }
                        }
                        Ok(stored) => {
                            // Stored for its own recording; the count and the pill are the next one's already.
                            if wake.is_left() {
                                break;
                            }
                            base = print.map(|print| (print, stored.file));
                            let count = live.count.fetch_add(1, Ordering::SeqCst) + 1;
                            // "Capture screen now" kept it: the pill flashes to confirm.
                            if trigger == detect::Trigger::Manual {
                                let _ = app.emit(CAPTURED_EVENT, serde_json::json!({ "count": count }));
                            }
                        }
                        Err(e) => {
                            eprintln!("[echoledger] storing a screen: {e}");
                            missed(app, trigger);
                        }
                    }
                }
                Ok(_) => missed(app, trigger),
                Err(e) => {
                    eprintln!("[echoledger] encoding a screen: {e}");
                    missed(app, trigger);
                }
            }
        }
        if wake.is_left() {
            break;
        }
        show(Some(ScreensPill { on: held.is_none(), reason: held, count: live.count.load(Ordering::SeqCst) }));
    }
    drop(sampler);
    if !wake.is_left() {
        show(None);
    }
    // A picture screen help gave too late for this recording's last sample is never kept in another one (a newer
    // recording's own stays).
    let left = live.take_given(recording);
    drop(left);
}

#[cfg(test)]
mod tests {
    use serde_json::json;

    use super::*;
    use crate::error::AppError;
    use crate::net::models::ServerConfig;
    use platform::{Grab, Target, Wanted};
    use store::MemoryKeys;

    /// A computer that cannot capture: these tests never reach a capture.
    struct NoCapture;

    impl ScreenSystem for NoCapture {
        fn supported(&self) -> bool {
            false
        }
        fn borderless(&self) -> bool {
            false
        }
        fn permission(&self) -> bool {
            false
        }
        fn request_permission(&self) -> bool {
            false
        }
        fn find_target(&self, _: &Wanted<'_>) -> Result<Target, HoldReason> {
            Err(HoldReason::NoWindow)
        }
        fn open(&self, _: Target) -> Result<Box<dyn Grab>, String> {
            Err("no capture in tests".into())
        }
    }

    fn screens() -> Screens {
        Screens::new(Box::new(NoCapture), Box::new(MemoryKeys::default()))
    }

    fn server(status: u16, code: &str) -> AppError {
        AppError::Server { status, message: "x".into(), code: Some(code.into()), retry_after_secs: None }
    }

    #[test]
    fn a_plan_without_screen_moments_hides_the_lists_and_stops_the_capture() {
        let s = screens();
        assert!(s.in_plan());
        assert_eq!(s.listed(Err(server(403, "feature_not_in_plan"))).unwrap(), None);
        assert!(!s.in_plan(), "nothing is captured any more");
        // A config whose plan has them again brings them back.
        let mut config: ServerConfig = serde_json::from_str(include_str!("../../tests/fixtures/config.json")).unwrap();
        config.plan = serde_json::from_value(json!({"key": "team", "features": {"screen_moments": true}})).unwrap();
        s.note_config(&config);
        assert!(s.in_plan());
    }

    #[test]
    fn an_older_server_hides_the_lists_and_other_errors_stay_errors() {
        let s = screens();
        assert_eq!(s.listed(Err(server(404, "not_found"))).unwrap(), None);
        assert_eq!(s.listed(Ok(json!({"data": []}))).unwrap(), Some(json!({"data": []})));
        assert!(s.listed(Err(server(500, "server_error"))).is_err());
        assert!(s.in_plan(), "only the plan's answer stops the capture");
    }

    #[test]
    fn capture_now_asks_the_running_capture_only() {
        let s = screens();
        assert!(!s.capture_now(), "no recording captures screens");
        assert!(!s.live.manual.load(Ordering::SeqCst));
        *lock(&s.running) = Some(Running { recording: "rec-1".into(), wake: Arc::default(), thread: std::thread::spawn(|| ()) });
        assert!(s.capture_now());
        assert!(s.live.manual.load(Ordering::SeqCst), "the next sample keeps the screen");
        assert!(s.on(), "offered (the menu item, the shortcut)");
        // Screens off for this recording (Settings, the plan, the project): not offered, and a press is refused.
        s.live.manual.store(false, Ordering::SeqCst);
        s.live.off.store(true, Ordering::SeqCst);
        assert!(!s.on());
        assert!(!s.capture_now());
        assert!(!s.live.manual.load(Ordering::SeqCst));
    }

    #[test]
    fn screen_help_s_keep_hands_its_picture_to_the_running_capture_only() {
        let picture = || platform::Frame { width: 2, height: 1, stride: 8, bgra: vec![0; 8] };
        let now = || Taken { at: Instant::now(), moment: None };
        let heard = Arc::new(Mutex::new(Vec::<bool>::new()));
        let reply = || {
            let heard = heard.clone();
            KeepReply::new(move |kept| lock(&heard).push(kept))
        };
        let s = screens();
        assert!(!s.keep_frame(picture(), now(), reply()), "no recording captures screens");
        assert!(lock(&s.live.given).is_none());
        *lock(&s.running) = Some(Running { recording: "rec-1".into(), wake: Arc::default(), thread: std::thread::spawn(|| ()) });
        assert!(s.keep_frame(picture(), now(), reply()));
        let given = s.live.take_given("rec-1").expect("kept at the next sample of its recording");
        given.reply.say(true);
        s.live.off.store(true, Ordering::SeqCst);
        assert!(!s.keep_frame(picture(), now(), reply()), "screens off for this recording");
        assert!(lock(&s.live.given).is_none());
        assert_eq!(*lock(&heard), vec![true], "a refused Keep says why at once, never twice");
    }

    #[test]
    fn a_kept_picture_never_reaches_the_next_recording() {
        let picture = || platform::Frame { width: 2, height: 1, stride: 8, bgra: vec![0; 8] };
        let now = || Taken { at: Instant::now(), moment: None };
        let heard = Arc::new(Mutex::new(Vec::<bool>::new()));
        let reply = || {
            let heard = heard.clone();
            KeepReply::new(move |kept| lock(&heard).push(kept))
        };
        let s = screens();
        let run = |recording: &str| Some(Running { recording: recording.into(), wake: Arc::default(), thread: std::thread::spawn(|| ()) });
        // Keep, then the recording stops before its next sample, and a new one starts: nothing of it is stored there.
        *lock(&s.running) = run("rec-1");
        assert!(s.keep_frame(picture(), now(), reply()));
        lock(&s.running).take();
        *lock(&s.running) = run("rec-2");
        s.live.begin(true, ScreensDuring::default());
        assert!(s.live.take_given("rec-2").is_none(), "begun clean");
        assert_eq!(*lock(&heard), vec![false], "it says it wasn't kept");
        // The new recording's picture, while the old capture still ends: the old one never takes it or drops it.
        assert!(s.keep_frame(picture(), now(), reply()));
        assert!(s.live.take_given("rec-1").is_none());
        assert!(lock(&s.live.given).is_some(), "left for its own recording");
        assert_eq!(*lock(&heard), vec![false]);
        // Its own recording's sample takes it; a reply never said says false once it is dropped.
        drop(s.live.take_given("rec-2"));
        assert_eq!(*lock(&heard), vec![false, false]);
        // The capture loop takes only its own recording's, at its end too.
        let source = include_str!("mod.rs");
        let tail = &source[source.find("fn capture_loop(").unwrap()..];
        let tail = &tail[..tail.find("\n}\n").unwrap()];
        assert!(tail.contains("let given = live.take_given(recording).filter(") && tail.contains("let left = live.take_given(recording);"));
        assert!(!tail.contains("lock(&live.given).take()"));
    }

    #[test]
    fn a_kept_picture_is_stamped_when_it_was_taken() {
        assert_eq!(given_at_ms(90_000, Duration::from_secs(12)), 78_000, "taken 12 s before the sample");
        assert_eq!(given_at_ms(5_000, Duration::from_secs(12)), 0, "never before the recording began");
        assert_eq!(given_at_ms(5_000, Duration::ZERO), 5_000);
        // The look noted its recording's own clock: that moment, paused time left out (a 12 s look, 30 s paused since,
        // is still 12 s in), in that recording only; never later than the sample.
        let taken = |recording: &str, elapsed_ms| Taken { at: Instant::now(), moment: Some(crate::audio::Moment { recording: recording.into(), elapsed_ms }) };
        assert_eq!(taken("rec-1", 12_000).at_ms("rec-1", 15_000, Duration::from_secs(33)), 12_000, "its own clock, not the wall clock's 33 s");
        assert_eq!(taken("rec-1", 12_000).at_ms("rec-1", 9_000, Duration::ZERO), 9_000);
        // Looked during another recording or none: the sample's moment less its age.
        assert_eq!(taken("rec-0", 12_000).at_ms("rec-1", 90_000, Duration::from_secs(12)), 78_000);
        assert_eq!(Taken { at: Instant::now(), moment: None }.at_ms("rec-1", 90_000, Duration::from_secs(12)), 78_000);
        let source = include_str!("mod.rs");
        assert!(source.contains("taken = Some(given.taken);"));
        assert!(source.contains("let at_ms = taken.map_or(sample_at_ms, |taken| taken.at_ms(recording, sample_at_ms, taken.at.elapsed()));"));
    }

    #[test]
    fn screen_help_s_picture_is_kept_while_only_the_meeting_window_is_missing() {
        let frame = || platform::Frame { width: 2, height: 1, stride: 8, bgra: vec![0; 8] };
        // On, or waiting only for the meeting window (not found, minimised): the picture needs no window, as a press doesn't.
        let kept = [Sample::Watching, Sample::Keep { frame: frame(), trigger: detect::Trigger::Manual }, Sample::Held(HoldReason::NoWindow), Sample::Held(HoldReason::Minimised)];
        for (n, sample) in kept.iter().enumerate() {
            assert!(takes_given(sample), "sample {n}");
        }
        // Any other hold, or screens off: dropped, and its reply says it wasn't kept.
        for reason in [HoldReason::Permission, HoldReason::You, HoldReason::RecordingPaused, HoldReason::ExcludedApp, HoldReason::Starting] {
            assert!(!takes_given(&Sample::Held(reason)), "{reason:?}");
        }
        // The same holds Keep is offered in (no reason said at once).
        for reason in [HoldReason::NoWindow, HoldReason::Minimised] {
            assert_eq!(press_refusal(Some(&ScreensPill { on: false, reason: Some(reason), count: 0 })), None);
        }
        // The loop keeps it through such a hold, and the pill still says the hold.
        let source = include_str!("mod.rs");
        let tail = &source[source.find("fn capture_loop(").unwrap()..];
        assert!(tail.contains("let given = live.take_given(recording).filter(|_| takes_given(&sample));"));
        assert!(tail.contains("show(Some(ScreensPill { on: held.is_none(), reason: held, count: live.count.load(Ordering::SeqCst) }));"));
    }

    #[test]
    fn capture_now_says_why_when_it_cannot_keep_the_screen() {
        let held = |reason| Some(ScreensPill { on: false, reason: Some(reason), count: 2 });
        // On, not sampled yet, or only the meeting window missing: the press goes ahead (the screen is taken instead).
        for can in [Some(ScreensPill { on: true, reason: None, count: 0 }), None, held(HoldReason::NoWindow), held(HoldReason::Minimised), Some(ScreensPill { on: false, reason: None, count: 0 })] {
            assert_eq!(press_refusal(can.as_ref()), None, "{can:?}");
        }
        let said = |reason| press_refusal(held(reason).as_ref()).unwrap_or_default();
        assert_eq!(said(HoldReason::Permission), ALLOW_SCREEN_CAPTURE);
        assert_eq!(said(HoldReason::You), "Screens are paused. Turn them on to capture this screen.");
        assert_eq!(said(HoldReason::RecordingPaused), "Resume the recording to capture the screen.");
        assert_eq!(said(HoldReason::ExcludedApp), "An app you keep out of screens is showing, so nothing was captured.");
        assert_eq!(said(HoldReason::Starting), "Screens are still starting. Try again in a moment.");
    }

    #[test]
    fn a_press_that_came_to_nothing_is_said_once() {
        let kept = sampler::Sample::Watching;
        assert!(press_missed(true, false, &kept), "asked, the press is gone, nothing kept");
        assert!(!press_missed(true, true, &kept), "still waiting for a frame (Windows' first frame)");
        assert!(!press_missed(false, false, &kept), "nothing was asked");
    }

    #[test]
    fn a_pause_in_the_pill_shows_at_once_and_a_resume_waits_for_the_next_sample() {
        let s = screens();
        *lock(&s.live.pill) = Some(ScreensPill { on: true, reason: None, count: 2 });
        s.set_paused(true);
        assert_eq!(*lock(&s.live.pill), Some(ScreensPill { on: false, reason: Some(HoldReason::You), count: 2 }));
        assert!(s.live.user_paused.load(Ordering::SeqCst));
        s.set_paused(false);
        assert_eq!(*lock(&s.live.pill), Some(ScreensPill { on: false, reason: None, count: 2 }), "not on before a sample says so");
        assert!(!s.live.user_paused.load(Ordering::SeqCst));
        // A resume never hides another reason to wait.
        *lock(&s.live.pill) = Some(ScreensPill { on: false, reason: Some(HoldReason::Minimised), count: 2 });
        s.set_paused(false);
        assert_eq!(lock(&s.live.pill).as_ref().and_then(|p| p.reason), Some(HoldReason::Minimised));
    }

    #[test]
    fn the_projects_switch_is_read_from_the_clients_list_and_fails_closed() {
        let list = json!({"data": [{"id": "p1", "name": "Acme", "screens": false}, {"id": "p2", "name": "Beta", "screens": true}, {"id": "p3", "name": "Old"}]});
        assert_eq!(project_flag(&list, "p1"), Some(false));
        assert_eq!(project_flag(&list, "p2"), Some(true));
        assert_eq!(project_flag(&list, "p3"), Some(true), "no switch (a server older than it): on");
        assert_eq!(project_flag(&list, "gone"), Some(false), "a project the list does not have keeps nothing");
        assert_eq!(project_flag(&json!({"message": "x"}), "p1"), None, "not a list: not known");
        assert_eq!(project_of(&AtomicU8::new(0)), None);
        assert_eq!(project_of(&AtomicU8::new(2)), Some(false));
    }

    #[tokio::test]
    async fn the_projects_switch_is_tried_again_until_the_server_answers() {
        // Offline twice, then the server says the project keeps no screens.
        let tries = std::cell::Cell::new(0);
        let cell = AtomicU8::new(0);
        let answers = [None, None, Some(false)];
        settle_project(
            || {
                let n = tries.get();
                tries.set(n + 1);
                async move { answers[n] }
            },
            &cell,
            || true,
            Duration::from_millis(1),
        )
        .await;
        assert_eq!((tries.get(), project_of(&cell)), (3, Some(false)));

        // The recording ended while the server was away: the switch stays unknown, so nothing was kept.
        let tries = std::cell::Cell::new(0);
        let cell = AtomicU8::new(0);
        settle_project(
            || {
                tries.set(tries.get() + 1);
                async { None }
            },
            &cell,
            || tries.get() < 4,
            Duration::from_millis(1),
        )
        .await;
        assert_eq!((tries.get(), project_of(&cell)), (4, None));
    }

    #[test]
    fn a_config_without_a_plan_comes_from_an_older_server() {
        let s = screens();
        assert!(s.on_server(), "no config yet (offline at start): not known, so not off");
        let mut old: ServerConfig = serde_json::from_str(include_str!("../../tests/fixtures/config.json")).unwrap();
        old.plan = None;
        s.note_config(&old);
        assert!(!s.on_server() && !s.status().on_server, "nothing is captured, and Settings says why");
        assert!(s.in_plan(), "an older server says nothing about the plan");
        // The server was updated: the next config has a plan, whatever the cached library items still look like.
        let mut updated = old.clone();
        updated.plan = serde_json::from_value(json!({"key": "personal", "features": {}})).unwrap();
        s.note_config(&updated);
        assert!(s.on_server());
        // A 404 from the screen routes outlasts any config of this run.
        s.server_missing.store(true, Ordering::SeqCst);
        s.note_config(&updated);
        assert!(!s.on_server());
    }

    #[test]
    fn slides_are_captured_automatically_unless_turned_off_for_the_meeting_s_app() {
        let off: Vec<String> = Vec::new();
        assert!(automatic_for(&off, "zoom"), "on by default");
        let off = with_automatic(&off, "zoom", false);
        assert_eq!(off, ["zoom"]);
        assert!(!automatic_for(&off, "zoom"));
        assert!(automatic_for(&off, "google_meet"), "remembered per app");
        assert_eq!(with_automatic(&off, "zoom", false), ["zoom"], "never twice");
        assert!(with_automatic(&off, "zoom", true).is_empty());
    }

    #[test]
    fn beside_a_never_record_site_no_picture_is_taken_of_the_whole_screen() {
        use crate::detect::classify::SourceApp;
        use platform::{MeetingTree, Snapshot, SysWindow, choose};
        use privacy::{MEETING_WINDOW, WHOLE_SCREEN, WindowFacts};
        // The call's window is on the second screen; the main one shows whatever the person turned to.
        let facts = WindowFacts { title: "Meet - abc-defg-hij - Google Chrome".into(), process: "chrome.exe".into(), visible: true, area: 1_000_000, ..Default::default() };
        let takes = |mode: &str, meeting: Option<&MeetingTree>| {
            let window = SysWindow { id: 7, meeting: meeting.is_some(), displays: vec![2], facts: facts.clone(), ..Default::default() };
            choose(&Wanted { mode, meeting, excluded: &[], site_rules: &[] }, &Snapshot { windows: vec![window], main: Some(1) })
        };
        // Only a call page beside such a site: no picture, whichever is chosen.
        for chosen in [WHOLE_SCREEN, MEETING_WINDOW] {
            assert_eq!(takes(mode_now(chosen, true), None), Err(HoldReason::NoWindow), "{chosen}");
        }
        // Else as chosen: a known call's own screen or window, and the main screen for a recording with no call page there.
        let meet = MeetingTree { root_pid: 4_200, app: SourceApp::GoogleMeet, name: "chrome.exe".into(), browser: true };
        assert_eq!(takes(mode_now(WHOLE_SCREEN, false), Some(&meet)), Ok(Target::Display(2)));
        assert_eq!(takes(mode_now(MEETING_WINDOW, false), Some(&meet)), Ok(Target::Window(7)));
        assert_eq!(takes(mode_now(WHOLE_SCREEN, false), None), Ok(Target::Display(1)));
        // The capture asks it each second, and never while a meeting is known.
        let source = include_str!("mod.rs");
        let body = &source[source.find("fn capture_loop(").unwrap()..];
        let body = &body[..body.find("\n}\n").unwrap()];
        let says = "let beside = meeting.is_none() && state.detect.meeting_for_share().is_some();\n        let wanted = platform::Wanted { mode: mode_now(&settings.screen_target, beside), meeting: meeting.as_ref(),";
        assert!(body.contains(says) && body.contains("sampler.tick_asked(facts, &wanted, "));
        assert_eq!(body.matches("settings.screen_target").count(), 1);
    }

    /// Whether the running recording's screens are on (not turned off by the default or the person).
    fn screens_on(s: &Screens) -> bool {
        !s.live.user_paused.load(Ordering::SeqCst)
    }

    #[test]
    fn a_voice_note_and_a_meeting_started_by_hand_start_with_screens_off() {
        assert!(!captures(RecordingMode::VoiceNote) && !captures(RecordingMode::MicNote), "a voice note never keeps screens");
        assert!(captures(RecordingMode::Call));
        // The shortcut, Captions or the Record page with no call on: no call.
        assert!(!is_call(false, "other", false));
        assert!(!is_call(false, "", false));
        let s = screens();
        s.live.begin(is_call(false, "other", false), ScreensDuring::default());
        assert!(!screens_on(&s), "off by default");
        s.live.follow(ScreensDuring::Calls, false);
        assert!(!screens_on(&s), "and it stays off while no call comes on");
    }

    #[test]
    fn a_call_starts_with_screens_on() {
        assert!(is_call(true, "other", false), "detected: the watchdog, the Record? chip");
        assert!(is_call(false, "zoom", false), "Record now with a meeting app on");
        assert!(is_call(false, "other", true), "a meeting app on when it started");
        let s = screens();
        s.live.begin(is_call(true, "google_meet", false), ScreensDuring::Calls);
        assert!(screens_on(&s));
        // A meeting started by hand where a call comes on later: screens turn on with it, and stay on after it.
        s.live.begin(false, ScreensDuring::Calls);
        s.live.follow(ScreensDuring::Calls, true);
        assert!(screens_on(&s));
        s.live.follow(ScreensDuring::Calls, false);
        assert!(screens_on(&s), "still the call's recording");
    }

    #[test]
    fn the_persons_choice_stands() {
        let s = screens();
        // Every meeting, chosen in Settings: a meeting started by hand keeps screens too.
        s.live.begin(false, ScreensDuring::AllMeetings);
        assert!(screens_on(&s));
        // Turned on in the pill during a meeting started by hand: on until it ends.
        s.live.begin(false, ScreensDuring::Calls);
        s.set_paused(false);
        s.live.follow(ScreensDuring::Calls, false);
        assert!(screens_on(&s));
        // Turned off during a call: a call app coming on again never turns them back on.
        s.live.begin(true, ScreensDuring::Calls);
        s.set_paused(true);
        s.live.follow(ScreensDuring::Calls, true);
        assert!(!screens_on(&s));
        assert!(!starts_on(ScreensDuring::Calls, false));
        assert!(starts_on(ScreensDuring::AllMeetings, false));
    }

    #[test]
    fn the_default_comes_back_when_the_call_recording_ends() {
        let s = screens();
        s.live.begin(true, ScreensDuring::Calls);
        assert!(screens_on(&s));
        s.set_paused(true);
        s.live.count.store(3, Ordering::SeqCst);
        // The call ended; the next recording is started by hand: off, nothing chosen, nothing counted.
        s.live.begin(false, ScreensDuring::Calls);
        assert!(!screens_on(&s));
        assert!(!s.live.chosen.load(Ordering::SeqCst) && !s.live.call.load(Ordering::SeqCst));
        assert_eq!(s.live.count.load(Ordering::SeqCst), 0);
        // And the next call is on again, though the last one was turned off.
        s.live.begin(true, ScreensDuring::Calls);
        assert!(screens_on(&s));
    }

    #[test]
    fn the_end_of_a_recording_never_waits_long_for_a_screen_that_the_computer_does_not_answer_about() {
        // macOS says nothing about Screen Recording, so this thread hangs in its look. The sound stops only after this wait: without
        // an end to it the microphone went on recording after the person's Stop.
        let s = screens();
        let pill = || Some(ScreensPill { on: true, reason: None, count: 1 });
        let (answers, asks) = std::sync::mpsc::channel::<()>();
        let (wake, over) = (Arc::new(Wake::default()), Arc::new(AtomicBool::new(false)));
        let thread = {
            let over = over.clone();
            std::thread::spawn(move || {
                let _ = asks.recv();
                over.store(true, Ordering::SeqCst);
            })
        };
        *lock(&s.live.pill) = pill();
        wake.stop();
        Running { recording: "rec-1".into(), wake: wake.clone(), thread }.end(&s.live, Duration::from_millis(50));
        assert!(!over.load(Ordering::SeqCst), "it still hangs, and the end went on");
        assert!(wake.is_left() && s.live.pill.lock().unwrap().is_none());
        drop(answers);

        // One that is only writing its last screen is waited for.
        let (wake, over) = (Arc::new(Wake::default()), Arc::new(AtomicBool::new(false)));
        let thread = {
            let (wake, over) = (wake.clone(), over.clone());
            std::thread::spawn(move || {
                std::thread::sleep(Duration::from_millis(50));
                over.store(!wake.is_left(), Ordering::SeqCst);
            })
        };
        wake.stop();
        Running { recording: "rec-2".into(), wake, thread }.end(&s.live, Duration::from_secs(600));
        assert!(over.load(Ordering::SeqCst), "written before the end goes on");

        let code = include_str!("mod.rs").split("#[cfg(test)]\nmod tests").next().unwrap();
        assert!(code.contains("spawn_blocking(move || running.end(&live, ENDS_WITHIN)).await;") && !code.contains(".join()"));
        assert_eq!(ENDS_WITHIN, Duration::from_secs(3), "the person pressed Stop and is still heard");
        // Left behind, it keeps no screen of a recording that may be sent or deleted already, and the pill, its count and its flash
        // are the next one's, also when its last screen was just being stored.
        let body = &code[code.find("fn capture_loop(").unwrap()..];
        let mut at = 0;
        for next in ["sampler.tick_asked(", "if wake.is_left() {\n            break;\n        }", "show(None);\n                continue;", "encode::encode_kept(", "Ok(_) if wake.is_left() => {\n                    eprintln!(\"[echoledger] a screen was ready only after the end of its recording; it is not kept\");\n                    break;", "store.add(", "store.mark_repeat(", "if wake.is_left() {\n                                break;", "app.emit(CAPTURED_EVENT", "if wake.is_left() {\n                                break;", "live.count.fetch_add(", "app.emit(CAPTURED_EVENT", "if wake.is_left() {\n            break;\n        }\n        show(Some(", "drop(sampler);", "if !wake.is_left() {\n        show(None);\n    }"] {
            at += body[at..].find(next).unwrap_or_else(|| panic!("{next}")) + next.len();
        }
    }

    #[test]
    fn the_capture_thread_slows_down_while_the_safety_net_sees_a_share() {
        let code = include_str!("mod.rs");
        let body = &code[code.find("fn capture_loop(").unwrap()..];
        let body = &body[..body.find("\n}\n").unwrap()];
        let sharing = body.find("sampler.set_sharing(").expect("told of the share");
        assert!(body[sharing..].starts_with("sampler.set_sharing(app.try_state::<crate::privacy::Privacy>().is_some_and(|p| p.share_seen.lock()"));
        assert!(sharing < body.find("sampler.tick_asked(").unwrap(), "before the second's sample");
    }

    #[test]
    fn the_settings_page_reads_the_system_and_the_server() {
        let s = screens();
        let status = s.status();
        assert!(!status.supported && !status.borderless && !status.permission, "asked of the system given, never of this computer's");
        assert!(status.in_plan && status.on_server);
        assert_eq!(s.pill(), None, "no recording, no chip");
    }

    #[test]
    fn a_kept_screen_says_its_meeting_app_and_window_and_nothing_for_a_whole_screen_or_an_excluded_app() {
        use crate::detect::classify::SourceApp;
        use platform::{MeetingTree, Target};
        let zoom = MeetingTree { root_pid: 1, app: SourceApp::Zoom, name: "Zoom.exe".into(), browser: false };
        let none: Vec<String> = Vec::new();
        let window = Some(Target::Window(7));
        assert_eq!(
            about_screen("zoom", Some(&zoom), window, Some("  Acme weekly\nsync "), &none),
            store::ScreenAbout { app: Some("Zoom".into()), window_title: Some("Acme weekly sync".into()) }
        );
        // The meeting window without a title: the app only.
        assert_eq!(about_screen("zoom", Some(&zoom), window, None, &none), store::ScreenAbout { app: Some("Zoom".into()), window_title: None });
        // A whole screen may show any app: neither the app nor a title.
        assert_eq!(about_screen("zoom", Some(&zoom), Some(Target::Display(1)), Some("Acme weekly sync"), &none), store::ScreenAbout::default());
        assert_eq!(about_screen("zoom", Some(&zoom), None, None, &none), store::ScreenAbout::default());
        // No meeting known: the recording's own app, when it is one.
        assert_eq!(about_screen("google_meet", None, window, None, &none).app.as_deref(), Some("Google Meet"));
        assert_eq!(about_screen("other", None, window, Some("Notes"), &none), store::ScreenAbout { app: None, window_title: Some("Notes".into()) });
        assert_eq!(about_screen("voice_note", None, window, None, &none), store::ScreenAbout::default());
        // An excluded app, by its process, its name or its key: nothing at all.
        for listed in ["Zoom.exe", "Zoom", "zoom"] {
            assert_eq!(about_screen("zoom", Some(&zoom), window, Some("Acme weekly sync"), &[listed.to_string()]), store::ScreenAbout::default(), "{listed}");
        }
        assert_eq!(about_screen("google_meet", None, window, Some("Meet"), &["Google Meet".to_string()]), store::ScreenAbout::default());
        // A long title is cut as the server keeps it.
        assert_eq!(about_screen("zoom", Some(&zoom), window, Some(&"x".repeat(400)), &none).window_title.map(|t| t.chars().count()), Some(255));
    }
}
