//! Where sound plays on this computer, and which device a recording of their voice listens on where Windows records
//! one device only: before build 20348 there is no process loopback, only the loopback of one device (Windows 10).
//!
//! [`SoundRoutes`] reads the system: every active device sound plays on, by its friendly name ([`friendly`]), with the
//! apps' sessions on it (which process, whether it plays now, its peak). Windows reads it from WASAPI
//! (`platform::windows::WasapiRoutes`); the tests here use fakes. [`choose`] is the rule and [`Follow`] keeps a running
//! recording on its answer, both pure:
//!
//! - the device where the call app (the meeting app the microphone detection knows, [`call_app`]) has an active
//!   session;
//! - on more than one, the one where its sessions peaked highest lately, then the one a running recording is on already
//!   (a quiet moment never moves it), then the default device for calls (communications), then the default device
//!   (console);
//! - no call app, no session of it, or the server's switch off ([`FLAG`]): the default device, followed when it changes,
//!   as it always was.
//!
//! A browser plays a call's sound from a child process (Chrome's and Edge's audio service), so a session counts for the
//! call app when its process descends from the app's root (a parent that started after its child is a newer process
//! with an old pid, never the child's). A running recording moves only when two looks in a row (one
//! every [`LOOK_EVERY`], and one when a device comes, goes or becomes the default) gave the same other answer, so a
//! moment's change never moves it. EchoLedger only chooses what it listens on: where anything plays is never changed.

use std::collections::{HashMap, HashSet, VecDeque};
use std::sync::Arc;
use std::sync::atomic::{AtomicBool, AtomicU32, Ordering};
use std::sync::mpsc::{Receiver, SyncSender};
use std::thread::JoinHandle;
use std::time::{Duration, Instant};

/// The server's switch for following the call app (`ui_flags` in `GET /api/config`): on unless the server sends `false`
/// (`ui_flags::on_unless_off`), so an older server or a missing flag leaves it on.
pub const FLAG: &str = "aud_win10_follow";

/// How often a running recording looks where the call plays (and at once when a device comes, goes or becomes the
/// default).
pub const LOOK_EVERY: Duration = Duration::from_secs(2);

/// How many looks the call app's peaks are kept for (about 6 s: speech has its pauses).
pub const PEAK_LOOKS: usize = 3;

/// A peak under this is silence (about -60 dBFS): a quiet session is no louder than a silent one.
pub const QUIET_PEAK: f32 = 0.001;

/// A device a stream couldn't be opened on is passed over for this long.
pub const REFUSED_FOR: Duration = Duration::from_secs(30);

/// How far up the process tree a session's process is followed to the call app's root (helpers sit 1 to 4 levels
/// below their app; the mic detection climbs as far).
const MAX_ANCESTORS: usize = 8;

/// One app's sound on a device: its process, whether it plays now (an active session), and its peak (0 to 1).
#[derive(Clone, Debug, PartialEq)]
pub struct Session {
    pub pid: u32,
    pub active: bool,
    pub peak: f32,
}

/// A device sound plays on (speakers, headphones, a headset, a display), by the system's id (never shown) and its
/// friendly name, with the sessions on it.
#[derive(Clone, Debug, PartialEq)]
pub struct PlayDevice {
    pub id: String,
    pub name: String,
    pub sessions: Vec<Session>,
}

/// The system's default devices for sound: the one for calls (communications) and the one for everything else (console).
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct Defaults {
    pub communications: Option<String>,
    pub console: Option<String>,
}

/// One look at where sound plays, as [`Follow`] takes it.
#[derive(Clone, Debug, Default, PartialEq)]
pub struct Look {
    pub devices: Vec<PlayDevice>,
    pub defaults: Defaults,
    /// The call app's root process, when there is a call app to follow.
    pub call: Option<u32>,
    /// Each process's parent (pid → parent pid), read only when some session plays.
    pub parents: HashMap<u32, u32>,
    /// When the processes on the playing sessions' climbs started (pid → a time that only grows), as far as known.
    pub created: HashMap<u32, u64>,
}

/// What the system says about where sound plays (Windows: WASAPI and the process list; the tests: fakes).
pub trait SoundRoutes {
    /// Every active device sound plays on, with its friendly name and the sessions on it.
    fn devices(&mut self) -> Vec<PlayDevice>;
    /// The default devices now.
    fn defaults(&mut self) -> Defaults;
    /// Each running process's parent.
    fn parents(&mut self) -> HashMap<u32, u32>;
    /// When the process `pid` started (a time that only grows), none when that can't be read.
    fn created(&mut self, pid: u32) -> Option<u64>;
}

/// One look (pure but for `routes`). The devices and their sessions are read only while there is a call app (`call`)
/// and the server's switch lets the recording follow it (`allowed`); the defaults always (two quick reads).
pub fn look(routes: &mut impl SoundRoutes, call: Option<u32>, allowed: bool) -> Look {
    let defaults = routes.defaults();
    let Some(call) = call.filter(|_| allowed) else { return Look { defaults, ..Look::default() } };
    let devices = routes.devices();
    // The process tree only when some session plays: a browser's sound comes from a child process.
    if !devices.iter().any(|d| d.sessions.iter().any(|s| s.active)) {
        return Look { devices, defaults, call: Some(call), ..Look::default() };
    }
    let parents = routes.parents();
    let created = start_times(routes, &devices, &parents, call);
    Look { devices, defaults, call: Some(call), parents, created }
}

/// When each process on the climbs from the active sessions to the call app's root (`root`) started, read for those
/// processes only (at most [`MAX_ANCESTORS`] + 1 a session, each once).
fn start_times(routes: &mut impl SoundRoutes, devices: &[PlayDevice], parents: &HashMap<u32, u32>, root: u32) -> HashMap<u32, u64> {
    let mut created = HashMap::new();
    let mut asked = HashSet::new();
    for session in devices.iter().flat_map(|d| &d.sessions).filter(|s| s.active && s.pid != 0) {
        let mut pid = session.pid;
        for _ in 0..=MAX_ANCESTORS {
            if !asked.insert(pid) {
                break; // this climb joins one read already
            }
            if let Some(at) = routes.created(pid) {
                created.insert(pid, at);
            }
            if pid == root {
                break;
            }
            match parents.get(&pid) {
                Some(&parent) if parent != 0 && parent != pid => pid = parent,
                _ => break,
            }
        }
    }
    created
}

/// Whether `pid` is the process `root` or one of its descendants within 8 levels (pure): a browser's sound from its
/// audio service; on Windows also EchoLedger's own WebView2 processes and the windows of a browser tree.
pub fn descends_from(pid: u32, root: u32, parents: &HashMap<u32, u32>) -> bool {
    descends_from_timed(pid, root, parents, &HashMap::new())
}

/// [`descends_from`], where the climb also stops at a parent that started after its child (`created`, when each
/// process started as far as known): Windows gave that parent's pid to a newer process after the real parent ended,
/// so the child is no longer in its tree. A time that isn't known leaves the climb as it was.
pub fn descends_from_timed(pid: u32, root: u32, parents: &HashMap<u32, u32>, created: &HashMap<u32, u64>) -> bool {
    let mut current = pid;
    for _ in 0..=MAX_ANCESTORS {
        if current == root {
            return true;
        }
        match parents.get(&current) {
            Some(&parent) if parent != 0 && parent != current && !started_after(parent, current, created) => current = parent,
            _ => return false,
        }
    }
    false
}

/// Whether `parent` started after `child` (pure); no when either time isn't known.
fn started_after(parent: u32, child: u32, created: &HashMap<u32, u64>) -> bool {
    matches!((created.get(&parent), created.get(&child)), (Some(parent), Some(child)) if parent > child)
}

/// Where a recording of their voice listens.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Listen {
    /// The default device, followed when it changes: the way it always was.
    Default,
    /// The device the call app plays on (the system's id for it).
    Call(String),
}

/// The call app's loudest active session on each device of `look` where it has one (pure). A session counts for the
/// call app when its process is the app's root or descends from it.
pub fn call_peaks(look: &Look) -> HashMap<String, f32> {
    let Some(root) = look.call else { return HashMap::new() };
    look.devices
        .iter()
        .filter_map(|device| {
            let ours = device.sessions.iter().filter(|s| s.active && s.pid != 0 && descends_from_timed(s.pid, root, &look.parents, &look.created));
            ours.map(|s| s.peak).reduce(f32::max).map(|peak| (device.id.clone(), peak))
        })
        .collect()
}

/// The rule (pure): the device where the call app has an active session; on more than one, the loudest lately (`recent`,
/// with this look's own peaks), then the device a running stream is on (`current`), then the default device for calls,
/// then the default device, then the first listed. So a running stream leaves its device only when the call app has no
/// session there any more or plays louder on another: never for a quiet moment. `refused` devices are passed over.
/// None of them: [`Listen::Default`].
pub fn choose(look: &Look, recent: &HashMap<String, f32>, current: Option<&str>, refused: &dyn Fn(&str) -> bool) -> Listen {
    let here = call_peaks(look);
    let loud = |id: &str| {
        let peak = recent.get(id).copied().unwrap_or(0.0).max(here.get(id).copied().unwrap_or(0.0));
        if peak < QUIET_PEAK { 0.0 } else { peak }
    };
    let is = |default: &Option<String>, id: &str| default.as_deref() == Some(id);
    let (calls, console) = (&look.defaults.communications, &look.defaults.console);
    look.devices
        .iter()
        .enumerate()
        .filter(|(_, d)| here.contains_key(&d.id) && !refused(&d.id))
        .max_by(|(i, a), (j, b)| {
            loud(&a.id)
                .total_cmp(&loud(&b.id))
                .then_with(|| (current == Some(a.id.as_str())).cmp(&(current == Some(b.id.as_str()))))
                .then_with(|| is(calls, &a.id).cmp(&is(calls, &b.id)))
                .then_with(|| is(console, &a.id).cmp(&is(console, &b.id)))
                .then_with(|| j.cmp(i))
        })
        .map_or(Listen::Default, |(_, d)| Listen::Call(d.id.clone()))
}

/// What a look asks of the running stream.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Step {
    /// Go on as it is, now by this answer: it is the device the stream is on already (only whether a change of the
    /// default moves it changes).
    Keep(Listen),
    /// Open the stream again on this answer's device.
    Move(Listen),
}

/// Keeps a recording of their voice where the call plays (pure): what the open stream listens on and the device it is
/// on, the other answer waiting for a second look, the call app's recent peaks, and the devices that couldn't be opened.
#[derive(Clone, Debug, Default)]
pub struct Follow {
    open: Option<(Listen, String)>,
    pending: Option<Listen>,
    peaks: VecDeque<HashMap<String, f32>>,
    refused: HashMap<String, Instant>,
}

impl Follow {
    fn keep_peaks(&mut self, look: &Look) {
        self.peaks.push_back(call_peaks(look));
        while self.peaks.len() > PEAK_LOOKS {
            self.peaks.pop_front();
        }
    }

    /// The call app's highest peak on each device over the kept looks.
    fn recent(&self) -> HashMap<String, f32> {
        let mut recent: HashMap<String, f32> = HashMap::new();
        for (id, peak) in self.peaks.iter().flatten() {
            let kept = recent.entry(id.clone()).or_insert(0.0);
            *kept = kept.max(*peak);
        }
        recent
    }

    /// The rule's answer now, a running stream's device first among equals.
    fn answer(&self, look: &Look, now: Instant) -> Listen {
        let refused = |id: &str| self.refused.get(id).is_some_and(|at| now.saturating_duration_since(*at) < REFUSED_FOR);
        let current = self.open.as_ref().map(|(_, device)| device.as_str());
        choose(look, &self.recent(), current, &refused)
    }

    /// Where a stream opens now: the rule's answer at once (no stream runs, so nothing waits for a second look).
    pub fn open(&mut self, look: &Look, now: Instant) -> Listen {
        self.keep_peaks(look);
        self.open = None;
        self.pending = None;
        self.answer(look, now)
    }

    /// The stream runs, on `device` for `listen`.
    pub fn opened(&mut self, listen: Listen, device: String) {
        self.open = Some((listen, device));
        self.pending = None;
    }

    /// The stream ended: its device went or it failed. `refused`: the call app's device it couldn't open, passed over
    /// for [`REFUSED_FOR`].
    pub fn ended(&mut self, refused: Option<&str>, now: Instant) {
        self.refused.retain(|_, at| now.saturating_duration_since(*at) < REFUSED_FOR);
        if let Some(id) = refused {
            self.refused.insert(id.to_string(), now);
        }
        self.open = None;
        self.pending = None;
    }

    /// What the running stream listens on, and the device it is on.
    pub fn listening(&self) -> Option<&(Listen, String)> {
        self.open.as_ref()
    }

    /// One look while the stream runs: a step once the rule gave the same other answer twice in a row, none otherwise.
    /// While there is a call app but it plays on no device (the call ended and an auto stop comes, or it is on hold),
    /// the stream stays where it is: that look says nothing about where their voice comes next, and is not one of the
    /// row.
    pub fn check(&mut self, look: &Look, now: Instant) -> Option<Step> {
        self.keep_peaks(look);
        let (listening, device) = self.open.clone()?;
        if look.call.is_some() && call_peaks(look).is_empty() {
            self.pending = None;
            return None;
        }
        let answer = self.answer(look, now);
        if answer == listening {
            self.pending = None;
            return None;
        }
        if self.pending.as_ref() != Some(&answer) {
            self.pending = Some(answer);
            return None;
        }
        self.pending = None;
        let same = match &answer {
            Listen::Call(id) => *id == device,
            Listen::Default => look.defaults.console.as_deref() == Some(device.as_str()),
        };
        if same {
            self.open = Some((answer.clone(), device));
            Some(Step::Keep(answer))
        } else {
            self.open = None;
            Some(Step::Move(answer))
        }
    }
}

/// The looks' side of a [`Following`], for the thread that takes them: each look goes to `give`, `woken` hears that a
/// device changed (the system's notices send on `wake`), and `stop` ends it.
pub struct Looker {
    pub stop: Arc<AtomicBool>,
    pub wake: SyncSender<()>,
    pub woken: Receiver<()>,
    pub give: SyncSender<Look>,
}

/// A recording's follow on its capture thread (Windows 10's their voice): where each stream opens, the looks that come
/// from their own thread while it runs, and that thread, stopped when this is dropped. `R` reads the look each stream
/// opens with (WASAPI on Windows, a fake in the tests).
pub struct Following<R: SoundRoutes> {
    follow: Follow,
    routes: R,
    /// Where the next stream opens (the stream's own while it runs).
    listen: Listen,
    /// A look moved the stream here from a running one: its own line when it opens.
    moving: bool,
    /// The device the running stream opened on (none until it opens).
    opened: Option<String>,
    looks: Receiver<Look>,
    wake: SyncSender<()>,
    stop: Arc<AtomicBool>,
    thread: Option<JoinHandle<()>>,
}

impl<R: SoundRoutes> Following<R> {
    /// Starts following: `routes` for the look each stream opens with, and the looks' own thread, which `spawn` starts.
    /// None when that thread can't start: their voice is then recorded from the default device, as before.
    pub fn start(routes: R, spawn: impl FnOnce(Looker) -> std::io::Result<JoinHandle<()>>) -> Option<Self> {
        let (wake, woken) = std::sync::mpsc::sync_channel(1);
        let (give, looks) = std::sync::mpsc::sync_channel(4);
        let stop = Arc::new(AtomicBool::new(false));
        match spawn(Looker { stop: stop.clone(), wake: wake.clone(), woken, give }) {
            Ok(thread) => Some(Self { follow: Follow::default(), routes, listen: Listen::Default, moving: false, opened: None, looks, wake, stop, thread: Some(thread) }),
            Err(e) => {
                eprintln!("[echoledger] the looks where the call plays couldn't start ({e}); their voice is recorded from the default device");
                None
            }
        }
    }

    /// Before a stream opens: where. A look's move goes where it said; any other open (the first, after a failure, after
    /// the default changed) takes the rule's answer now, from a look of its own (`call`: the call app now; `allowed`: the
    /// server's switch).
    pub fn prepare(&mut self, call: Option<u32>, allowed: bool, now: Instant) {
        self.opened = None;
        while self.looks.try_recv().is_ok() {} // taken for the stream that ended
        if !self.moving {
            let look = look(&mut self.routes, call, allowed);
            self.listen = self.follow.open(&look, now);
        }
    }

    /// The device the call app plays on, when the stream opens there.
    pub fn call_device(&self) -> Option<&str> {
        match &self.listen {
            Listen::Call(id) => Some(id),
            Listen::Default => None,
        }
    }

    /// Whether a look moved the stream that opens next.
    pub fn moving(&self) -> bool {
        self.moving
    }

    /// The stream runs, on the device `id`.
    pub fn opened(&mut self, id: String) {
        self.follow.opened(self.listen.clone(), id.clone());
        self.opened = Some(id);
        self.moving = false;
    }

    /// The looks that came since the last call, in order: what the first that asks something asks.
    pub fn poll(&mut self, now: Instant) -> Option<Step> {
        while let Ok(look) = self.looks.try_recv() {
            match self.follow.check(&look, now) {
                Some(Step::Move(listen)) => {
                    self.listen = listen.clone();
                    self.moving = true;
                    return Some(Step::Move(listen));
                }
                Some(Step::Keep(listen)) => {
                    self.listen = listen.clone();
                    return Some(Step::Keep(listen));
                }
                None => {}
            }
        }
        None
    }

    /// The stream failed, or couldn't open: a device of the call app's it never opened on (a look's move there, or the
    /// first open) is passed over for [`REFUSED_FOR`].
    pub fn failed(&mut self, now: Instant) {
        let refused = match (&self.listen, &self.opened) {
            (Listen::Call(id), None) => Some(id.clone()),
            _ => None,
        };
        self.follow.ended(refused.as_deref(), now);
        self.moving = false;
    }
}

impl<R: SoundRoutes> Drop for Following<R> {
    fn drop(&mut self) {
        self.stop.store(true, Ordering::SeqCst);
        let _ = self.wake.try_send(());
        if let Some(thread) = self.thread.take() {
            let _ = thread.join();
        }
    }
}

/// A device's name as people know it (pure): the system's friendly name without its "(R)" and "(TM)" marks (and ® and
/// ™), its spaces tidied: "Speakers (Realtek(R) Audio)" is "Speakers (Realtek Audio)".
pub fn friendly(name: &str) -> String {
    // ASCII lowercasing keeps every byte where it was, so the two strings share their positions.
    let lower = name.to_ascii_lowercase();
    let mut kept = String::with_capacity(name.len());
    let mut at = 0;
    while let Some(ch) = name[at..].chars().next() {
        if let Some(mark) = ["(r)", "(tm)"].into_iter().find(|mark| lower[at..].starts_with(mark)) {
            at += mark.len();
            continue;
        }
        if ch != '®' && ch != '™' {
            kept.push(ch);
        }
        at += ch.len_utf8();
    }
    kept.split_whitespace().collect::<Vec<_>>().join(" ").replace("( ", "(").replace(" )", ")")
}

/// How a device is connected, as far as its device instance id says.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub enum Bus {
    Bluetooth,
    Usb,
    /// The computer's own audio chip (its speakers, its jack, a display's sound through its graphics).
    BuiltIn,
    Other,
    #[default]
    Unknown,
}

/// The bus in an endpoint's device instance id (pure): "{1}.BTHENUM\…" Bluetooth, "{1}.USB\VID_…" USB, "{1}.HDAUDIO\…"
/// or "{1}.INTELAUDIO\…" the computer's own chip; none or empty is unknown.
pub fn bus_of(instance_id: Option<&str>) -> Bus {
    let Some(id) = instance_id.map(str::trim).filter(|id| !id.is_empty()) else { return Bus::Unknown };
    if crate::audio::platform::bus_of_instance_id(Some(id)) == crate::audio::platform::MicBus::Bluetooth {
        return Bus::Bluetooth;
    }
    let id = id.to_ascii_uppercase();
    if id.contains(".USB\\") || id.starts_with("USB\\") {
        Bus::Usb
    } else if ["HDAUDIO", "INTELAUDIO"].iter().any(|bus| id.contains(bus)) {
        Bus::BuiltIn
    } else {
        Bus::Other
    }
}

/// What a device is, for the log: its form factor (`PKEY_AudioEndpoint_FormFactor`, when the system says) and its bus.
/// Never its name, which can hold a person's.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub struct DeviceKind {
    pub form_factor: Option<u32>,
    pub bus: Bus,
}

impl std::fmt::Display for DeviceKind {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        let bus = match self.bus {
            Bus::Bluetooth => "Bluetooth ",
            Bus::Usb => "USB ",
            Bus::BuiltIn => "built-in ",
            Bus::Other | Bus::Unknown => "",
        };
        let form = match self.form_factor {
            Some(0) => "network device",
            Some(1) => "speakers",
            Some(2) => "line level device",
            Some(3) => "headphones",
            Some(4) => "microphone",
            Some(5) => "headset",
            Some(6) => "handset",
            Some(7) => "digital passthrough",
            Some(8) => "S/PDIF device",
            Some(9) => "display",
            _ => "device of an unknown type",
        };
        write!(f, "{bus}{form}")
    }
}

/// The call app's root process as the microphone detection saw it last (0: none). Its loop sets it every second.
static CALL_APP: AtomicU32 = AtomicU32::new(0);

/// The call app a recording of their voice follows (pure): while a recording runs, the app auto mode records
/// (`recorded`), kept until the recording stops, also once the app has let the microphone go just before an auto stop;
/// otherwise (no recording, or one started by hand) the meeting app of this moment (`meeting`, `detect::meeting_tree`).
pub fn call_app_root(recording: bool, recorded: Option<u32>, meeting: Option<u32>) -> Option<u32> {
    recorded.filter(|_| recording).or(meeting)
}

/// The microphone detection's call app now ([`call_app_root`]): its root process, none without one.
pub fn set_call_app(root: Option<u32>) {
    CALL_APP.store(root.unwrap_or(0), Ordering::Relaxed);
}

/// The call app's root process now, none without one.
pub fn call_app() -> Option<u32> {
    Some(CALL_APP.load(Ordering::Relaxed)).filter(|pid| *pid != 0)
}

/// The server's switch ([`FLAG`]) as the last config said it; on until one says otherwise.
static ALLOWED: AtomicBool = AtomicBool::new(true);

/// The server's config said whether recordings follow the call app (`AppState::apply_config`).
pub fn set_allowed(on: bool) {
    ALLOWED.store(on, Ordering::Relaxed);
}

/// Whether recordings follow the call app (the switch last taken).
pub fn allowed() -> bool {
    ALLOWED.load(Ordering::Relaxed)
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::cell::RefCell;
    use std::rc::Rc;

    const SPEAKERS: &str = "{0.0.0.00000000}.{speakers}";
    const HEADSET: &str = "{0.0.0.00000000}.{headset}";
    const MONITOR: &str = "{0.0.0.00000000}.{monitor}";
    /// The call app's root (Zoom, or Chrome's browser process) and Chrome's audio service under it.
    const APP: u32 = 4_100;
    const AUDIO_SERVICE: u32 = 4_160;
    const OTHER_APP: u32 = 7_000;

    fn session(pid: u32, peak: f32) -> Session {
        Session { pid, active: true, peak }
    }

    fn device(id: &str, name: &str, sessions: Vec<Session>) -> PlayDevice {
        PlayDevice { id: id.into(), name: name.into(), sessions }
    }

    /// The speakers are the default for everything; the headset only where an app chose it.
    fn speakers_default() -> Defaults {
        Defaults { communications: Some(SPEAKERS.into()), console: Some(SPEAKERS.into()) }
    }

    /// A fake system: what it plays where, which can change between looks, and how often it was read.
    #[derive(Default)]
    struct FakeRoutes {
        devices: Vec<PlayDevice>,
        defaults: Defaults,
        parents: HashMap<u32, u32>,
        created: HashMap<u32, u64>,
        device_reads: usize,
        parent_reads: usize,
        times_read: Vec<u32>,
    }

    impl SoundRoutes for FakeRoutes {
        fn devices(&mut self) -> Vec<PlayDevice> {
            self.device_reads += 1;
            self.devices.clone()
        }
        fn defaults(&mut self) -> Defaults {
            self.defaults.clone()
        }
        fn parents(&mut self) -> HashMap<u32, u32> {
            self.parent_reads += 1;
            self.parents.clone()
        }
        fn created(&mut self, pid: u32) -> Option<u64> {
            self.times_read.push(pid);
            self.created.get(&pid).copied()
        }
    }

    fn system(devices: Vec<PlayDevice>) -> FakeRoutes {
        FakeRoutes { devices, defaults: speakers_default(), parents: HashMap::from([(AUDIO_SERVICE, APP), (APP, 1_000)]), ..FakeRoutes::default() }
    }

    fn never(_: &str) -> bool {
        false
    }

    fn rule(look: &Look) -> Listen {
        choose(look, &HashMap::new(), None, &never)
    }

    #[test]
    fn the_call_app_on_a_headset_while_the_speakers_are_the_default_is_heard_on_the_headset() {
        // The bug: Meet on a USB headset, the speakers the default, and only the person's own voice in the recording.
        let mut routes = system(vec![
            device(SPEAKERS, "Speakers (Realtek Audio)", vec![session(OTHER_APP, 0.4)]),
            device(HEADSET, "Headset (Jabra Evolve2)", vec![session(APP, 0.2)]),
        ]);
        let look = look(&mut routes, Some(APP), true);
        assert_eq!(rule(&look), Listen::Call(HEADSET.into()));
        // Another app louder on the speakers never pulls it there: only the call app's sessions count.
        assert_eq!(call_peaks(&look), HashMap::from([(HEADSET.to_string(), 0.2)]));
    }

    #[test]
    fn a_browser_s_sound_from_its_child_process_counts_for_the_browser() {
        // Chrome and Edge play from their audio service, a child of the browser process the detection names.
        let mut routes = system(vec![device(SPEAKERS, "Speakers", vec![]), device(HEADSET, "Headphones", vec![session(AUDIO_SERVICE, 0.3)])]);
        let look = look(&mut routes, Some(APP), true);
        assert_eq!(rule(&look), Listen::Call(HEADSET.into()));
        // Two levels down too (a helper's helper), never a process of another tree.
        let parents = HashMap::from([(5_002, 5_001), (5_001, APP), (OTHER_APP, 1_000)]);
        assert!(descends_from(5_002, APP, &parents));
        assert!(!descends_from(OTHER_APP, APP, &parents));
        // A cycle or a process that is its own parent ends the climb.
        assert!(!descends_from(9, APP, &HashMap::from([(9, 9)])));
        assert!(!descends_from(9, APP, &HashMap::from([(9, 8), (8, 9)])));
        // Without the process tree only the root's own sessions count.
        let alone = Look { parents: HashMap::new(), ..look };
        assert_eq!(rule(&alone), Listen::Default);
    }

    #[test]
    fn on_two_devices_the_louder_lately_wins_then_the_device_for_calls_then_the_default() {
        let two = |headset_peak: f32, monitor_peak: f32, defaults: Defaults| Look {
            devices: vec![
                device(SPEAKERS, "Speakers", vec![]),
                device(MONITOR, "DELL U2720Q", vec![session(APP, monitor_peak)]),
                device(HEADSET, "Headset", vec![session(AUDIO_SERVICE, headset_peak)]),
            ],
            defaults,
            call: Some(APP),
            parents: HashMap::from([(AUDIO_SERVICE, APP)]),
            created: HashMap::new(),
        };
        // The call's voice on the headset, a notification sound on the monitor: the louder one is the call.
        assert_eq!(rule(&two(0.30, 0.05, speakers_default())), Listen::Call(HEADSET.into()));
        assert_eq!(rule(&two(0.05, 0.30, speakers_default())), Listen::Call(MONITOR.into()));
        // Lately counts, not this instant: a pause in the call is not silence.
        let recent = HashMap::from([(HEADSET.to_string(), 0.5)]);
        assert_eq!(choose(&two(0.0, 0.2, speakers_default()), &recent, None, &never), Listen::Call(HEADSET.into()));
        // Both silent (under -60 dBFS is silence): the device for calls, then the default, then the first listed.
        let calls = Defaults { communications: Some(HEADSET.into()), console: Some(MONITOR.into()) };
        assert_eq!(rule(&two(0.0005, 0.0, calls)), Listen::Call(HEADSET.into()));
        let console = Defaults { communications: Some(SPEAKERS.into()), console: Some(HEADSET.into()) };
        assert_eq!(rule(&two(0.0, 0.0, console)), Listen::Call(HEADSET.into()));
        assert_eq!(rule(&two(0.0, 0.0, speakers_default())), Listen::Call(MONITOR.into()), "the first listed");
        // A device that couldn't be opened is passed over while it is refused.
        let refused = |id: &str| id == HEADSET;
        assert_eq!(choose(&two(0.30, 0.05, speakers_default()), &HashMap::new(), None, &refused), Listen::Call(MONITOR.into()));
    }

    #[test]
    fn no_call_app_no_session_or_the_switch_off_is_the_default_device_as_before() {
        let playing = vec![device(SPEAKERS, "Speakers", vec![session(OTHER_APP, 0.4)]), device(HEADSET, "Headset", vec![session(APP, 0.2)])];
        // No call app: nothing is read but the defaults.
        let mut routes = system(playing.clone());
        let none = look(&mut routes, None, true);
        assert_eq!(rule(&none), Listen::Default);
        assert_eq!((routes.device_reads, routes.parent_reads), (0, 0));
        assert_eq!(none.defaults, speakers_default(), "the defaults are read for the same-device check");
        // A call app with no session anywhere (it plays nothing yet), or only an inactive one.
        let mut quiet = system(vec![device(SPEAKERS, "Speakers", vec![Session { pid: APP, active: false, peak: 0.0 }])]);
        let look_quiet = look(&mut quiet, Some(APP), true);
        assert_eq!(rule(&look_quiet), Listen::Default);
        assert_eq!(quiet.parent_reads, 0, "no session plays: the process tree isn't read");
        // The server's switch off: the default device whatever plays where, nothing read.
        let mut off = system(playing);
        assert_eq!(rule(&look(&mut off, Some(APP), false)), Listen::Default);
        assert_eq!(off.device_reads, 0);
        // No devices at all (a runner with no sound devices): the default, which the capture can't open and says so.
        let mut empty = FakeRoutes::default();
        assert_eq!(rule(&look(&mut empty, Some(APP), true)), Listen::Default);
    }

    #[test]
    fn a_running_recording_moves_only_after_the_same_answer_twice_in_a_row() {
        let t0 = Instant::now();
        let on_speakers = Look { devices: vec![device(SPEAKERS, "Speakers", vec![session(APP, 0.2)]), device(HEADSET, "Headset", vec![])], defaults: speakers_default(), call: Some(APP), ..Look::default() };
        let on_headset = Look { devices: vec![device(SPEAKERS, "Speakers", vec![]), device(HEADSET, "Headset", vec![session(APP, 0.2)])], ..on_speakers.clone() };
        let mut follow = Follow::default();
        assert_eq!(follow.open(&on_speakers, t0), Listen::Call(SPEAKERS.into()));
        follow.opened(Listen::Call(SPEAKERS.into()), SPEAKERS.into());
        // The call app moves to the headset: once is not enough.
        assert_eq!(follow.check(&on_headset, t0 + LOOK_EVERY), None);
        // Back on the speakers before the second look: nothing moves, and the count starts over.
        assert_eq!(follow.check(&on_speakers, t0 + LOOK_EVERY * 2), None);
        assert_eq!(follow.check(&on_headset, t0 + LOOK_EVERY * 3), None);
        // Twice in a row: it moves.
        assert_eq!(follow.check(&on_headset, t0 + LOOK_EVERY * 4), Some(Step::Move(Listen::Call(HEADSET.into()))));
        assert_eq!(follow.listening(), None, "until the stream opens there");
        follow.opened(Listen::Call(HEADSET.into()), HEADSET.into());
        assert_eq!(follow.check(&on_headset, t0 + LOOK_EVERY * 5), None, "where it should be");
        // The call ends, its app still there (no session anywhere until the auto stop): the stream stays where it is,
        // however many looks.
        let ended = Look { devices: vec![device(SPEAKERS, "Speakers", vec![]), device(HEADSET, "Headset", vec![])], ..on_speakers.clone() };
        assert_eq!(follow.check(&ended, t0 + LOOK_EVERY * 6), None);
        assert_eq!(follow.check(&ended, t0 + LOOK_EVERY * 7), None);
        assert_eq!(follow.check(&ended, t0 + LOOK_EVERY * 8), None);
        // No call app any more: back to the default device, also only after two looks.
        let gone = Look { call: None, ..ended };
        assert_eq!(follow.check(&gone, t0 + LOOK_EVERY * 9), None);
        assert_eq!(follow.check(&gone, t0 + LOOK_EVERY * 10), Some(Step::Move(Listen::Default)));
    }

    #[test]
    fn the_same_device_by_another_answer_is_kept_without_opening_it_again() {
        let t0 = Instant::now();
        // The call app plays on the default speakers: the stream already listens there by the default.
        let playing = Look { devices: vec![device(SPEAKERS, "Speakers", vec![session(APP, 0.2)])], defaults: speakers_default(), call: Some(APP), ..Look::default() };
        let mut follow = Follow::default();
        follow.opened(Listen::Default, SPEAKERS.into());
        assert_eq!(follow.check(&playing, t0), None);
        assert_eq!(follow.check(&playing, t0 + LOOK_EVERY), Some(Step::Keep(Listen::Call(SPEAKERS.into()))));
        // Now it follows the call app there: a change of the default alone no longer moves it.
        assert_eq!(follow.listening(), Some(&(Listen::Call(SPEAKERS.into()), SPEAKERS.to_string())));
        assert_eq!(follow.check(&playing, t0 + LOOK_EVERY * 2), None);
        // The call app stops playing, still there: the stream stays by the call.
        let stopped = Look { devices: vec![device(SPEAKERS, "Speakers", vec![])], ..playing };
        assert_eq!(follow.check(&stopped, t0 + LOOK_EVERY * 3), None);
        assert_eq!(follow.check(&stopped, t0 + LOOK_EVERY * 4), None);
        // No call app any more, the speakers still the default: the default again, on the same stream.
        let gone = Look { call: None, ..stopped };
        assert_eq!(follow.check(&gone, t0 + LOOK_EVERY * 5), None);
        assert_eq!(follow.check(&gone, t0 + LOOK_EVERY * 6), Some(Step::Keep(Listen::Default)));
    }

    #[test]
    fn a_device_removed_mid_call_opens_at_once_where_the_call_plays_now() {
        let t0 = Instant::now();
        let on_headset = Look { devices: vec![device(SPEAKERS, "Speakers", vec![]), device(HEADSET, "Headset", vec![session(APP, 0.2)])], defaults: speakers_default(), call: Some(APP), ..Look::default() };
        let mut follow = Follow::default();
        assert_eq!(follow.open(&on_headset, t0), Listen::Call(HEADSET.into()));
        follow.opened(Listen::Call(HEADSET.into()), HEADSET.into());
        // The headset is unplugged: a look that no longer lists it waits for a second look as any other answer…
        let unplugged = Look { devices: vec![device(SPEAKERS, "Speakers", vec![])], ..on_headset.clone() };
        assert_eq!(follow.check(&unplugged, t0 + LOOK_EVERY), None);
        // …but its stream ends at once (the device is gone), and the next stream opens on the rule's answer now, with no
        // second look: the default until the call app plays somewhere again,
        follow.ended(None, t0 + LOOK_EVERY);
        assert_eq!(follow.open(&unplugged, t0 + LOOK_EVERY), Listen::Default);
        follow.opened(Listen::Default, SPEAKERS.into());
        // then where it plays, after two looks again.
        let moved = Look { devices: vec![device(SPEAKERS, "Speakers", vec![]), device(MONITOR, "Monitor", vec![session(APP, 0.2)])], ..on_headset.clone() };
        assert_eq!(follow.check(&moved, t0 + LOOK_EVERY * 2), None);
        assert_eq!(follow.check(&moved, t0 + LOOK_EVERY * 3), Some(Step::Move(Listen::Call(MONITOR.into()))));
        // A device that won't open is passed over for a while, then tried again.
        follow.ended(Some(MONITOR), t0 + LOOK_EVERY * 3);
        assert_eq!(follow.open(&moved, t0 + LOOK_EVERY * 3), Listen::Default);
        assert_eq!(follow.open(&moved, t0 + LOOK_EVERY * 3 + REFUSED_FOR), Listen::Call(MONITOR.into()));
    }

    #[test]
    fn the_switch_turned_off_mid_call_brings_the_recording_back_to_the_default() {
        let t0 = Instant::now();
        let mut routes = system(vec![device(SPEAKERS, "Speakers", vec![]), device(HEADSET, "Headset", vec![session(APP, 0.2)])]);
        let mut follow = Follow::default();
        assert_eq!(follow.open(&look(&mut routes, Some(APP), true), t0), Listen::Call(HEADSET.into()));
        follow.opened(Listen::Call(HEADSET.into()), HEADSET.into());
        // The server says false: the next looks read nothing but the defaults, and the recording goes back.
        let reads = routes.device_reads;
        assert_eq!(follow.check(&look(&mut routes, Some(APP), false), t0 + LOOK_EVERY), None);
        assert_eq!(follow.check(&look(&mut routes, Some(APP), false), t0 + LOOK_EVERY * 2), Some(Step::Move(Listen::Default)));
        assert_eq!(routes.device_reads, reads);
    }

    #[test]
    fn recent_peaks_are_the_last_three_looks() {
        let t0 = Instant::now();
        let with = |headset: f32, monitor: f32| Look {
            devices: vec![device(HEADSET, "Headset", vec![session(APP, headset)]), device(MONITOR, "Monitor", vec![session(APP, monitor)])],
            defaults: speakers_default(),
            call: Some(APP),
            parents: HashMap::new(),
            created: HashMap::new(),
        };
        let mut follow = Follow::default();
        assert_eq!(follow.open(&with(0.6, 0.1), t0), Listen::Call(HEADSET.into()));
        follow.opened(Listen::Call(HEADSET.into()), HEADSET.into());
        // A pause on the headset while the monitor plays a little: the headset's 0.6 still counts for three looks.
        assert_eq!(follow.check(&with(0.0, 0.2), t0 + LOOK_EVERY), None);
        assert_eq!(follow.check(&with(0.0, 0.2), t0 + LOOK_EVERY * 2), None);
        // Then it is older than the kept looks: the monitor has been louder since, twice.
        assert_eq!(follow.check(&with(0.0, 0.2), t0 + LOOK_EVERY * 3), None);
        assert_eq!(follow.check(&with(0.0, 0.2), t0 + LOOK_EVERY * 4), Some(Step::Move(Listen::Call(MONITOR.into()))));
    }

    #[test]
    fn a_quiet_moment_never_moves_a_running_stream_off_its_device() {
        let t0 = Instant::now();
        // The call app has a session on the headset (the call) and one on the speakers, the default (its ringtone's).
        let both = |headset: f32, speakers: f32| Look {
            devices: vec![device(SPEAKERS, "Speakers", vec![session(APP, speakers)]), device(HEADSET, "Headset", vec![session(APP, headset)])],
            defaults: speakers_default(),
            call: Some(APP),
            ..Look::default()
        };
        let mut follow = Follow::default();
        assert_eq!(follow.open(&both(0.3, 0.0), t0), Listen::Call(HEADSET.into()));
        follow.opened(Listen::Call(HEADSET.into()), HEADSET.into());
        // Both quiet for longer than the peaks are kept (they listen, a pause): no step, the stream stays on the headset.
        for n in 1..=6 {
            assert_eq!(follow.check(&both(0.0, 0.0), t0 + LOOK_EVERY * n), None, "look {n}");
        }
        assert_eq!(follow.listening(), Some(&(Listen::Call(HEADSET.into()), HEADSET.to_string())));
        // With no stream running the same look takes the defaults, as before.
        assert_eq!(rule(&both(0.0, 0.0)), Listen::Call(SPEAKERS.into()));
        // The call app louder on the speakers, twice: it moves there.
        assert_eq!(follow.check(&both(0.0, 0.3), t0 + LOOK_EVERY * 7), None);
        assert_eq!(follow.check(&both(0.0, 0.3), t0 + LOOK_EVERY * 8), Some(Step::Move(Listen::Call(SPEAKERS.into()))));
        follow.opened(Listen::Call(SPEAKERS.into()), SPEAKERS.into());
        for n in 9..=14 {
            assert_eq!(follow.check(&both(0.0, 0.0), t0 + LOOK_EVERY * n), None, "look {n}: quiet keeps it on the speakers too");
        }
        // The device it is on loses the call app's session: it moves to where the call app still has one, quiet or not.
        let left = Look { devices: vec![device(SPEAKERS, "Speakers", vec![]), device(HEADSET, "Headset", vec![session(APP, 0.0)])], ..both(0.0, 0.0) };
        assert_eq!(follow.check(&left, t0 + LOOK_EVERY * 15), None);
        assert_eq!(follow.check(&left, t0 + LOOK_EVERY * 16), Some(Step::Move(Listen::Call(HEADSET.into()))));
    }

    #[test]
    fn a_parent_that_started_after_its_child_is_a_newer_process_with_an_old_pid() {
        // Chrome's audio service under the browser the detection names, which started before it, as a parent does.
        let parents = HashMap::from([(AUDIO_SERVICE, APP), (APP, 1_000)]);
        assert!(descends_from_timed(AUDIO_SERVICE, APP, &parents, &HashMap::from([(APP, 100), (AUDIO_SERVICE, 200)])));
        // Its parent ended and Windows gave that pid to the call app later: the service is no part of the call app.
        assert!(!descends_from_timed(AUDIO_SERVICE, APP, &parents, &HashMap::from([(APP, 300), (AUDIO_SERVICE, 200)])));
        // Higher up too: a helper's helper whose own parent's pid was taken stops there.
        let deeper = HashMap::from([(5_002, 5_001), (5_001, APP)]);
        assert!(descends_from_timed(5_002, APP, &deeper, &HashMap::from([(APP, 100), (5_001, 200), (5_002, 300)])));
        assert!(!descends_from_timed(5_002, APP, &deeper, &HashMap::from([(APP, 100), (5_001, 400), (5_002, 300)])));
        // A time that can't be read (the process ended, or can't be opened) leaves the climb as it was.
        assert!(descends_from_timed(AUDIO_SERVICE, APP, &parents, &HashMap::from([(AUDIO_SERVICE, 200)])));
        assert!(descends_from(AUDIO_SERVICE, APP, &parents), "no times at all: as before");
        // A look reads the times of the playing sessions' climbs only, each process once and none above the call app.
        let mut routes = system(vec![
            device(SPEAKERS, "Speakers", vec![session(OTHER_APP, 0.4), Session { pid: 9_000, active: false, peak: 0.0 }]),
            device(HEADSET, "Headset", vec![session(AUDIO_SERVICE, 0.3), session(AUDIO_SERVICE, 0.1)]),
        ]);
        routes.created = HashMap::from([(APP, 300), (AUDIO_SERVICE, 200)]);
        let reused = look(&mut routes, Some(APP), true);
        assert_eq!(routes.times_read, [OTHER_APP, AUDIO_SERVICE, APP]);
        assert_eq!(reused.created, HashMap::from([(APP, 300), (AUDIO_SERVICE, 200)]));
        // The session under the reused pid is not the call app's: nothing to follow.
        assert_eq!(rule(&reused), Listen::Default);
        // With the times in order it is the call app's again.
        routes.created = HashMap::from([(APP, 100), (AUDIO_SERVICE, 200)]);
        assert_eq!(rule(&look(&mut routes, Some(APP), true)), Listen::Call(HEADSET.into()));
        // Nothing plays: no time is read.
        let mut quiet = system(vec![device(HEADSET, "Headset", vec![Session { pid: AUDIO_SERVICE, active: false, peak: 0.0 }])]);
        let _ = look(&mut quiet, Some(APP), true);
        assert!(quiet.times_read.is_empty());
    }

    #[test]
    fn while_auto_mode_records_a_call_their_voice_follows_that_app_until_the_recording_stops() {
        // The call ended and its app let the microphone go: auto mode stops in a few seconds, the recording keeps the app.
        assert_eq!(call_app_root(true, Some(APP), None), Some(APP));
        // Another app holding the microphone meanwhile doesn't take it over.
        assert_eq!(call_app_root(true, Some(APP), Some(OTHER_APP)), Some(APP));
        // A recording started by hand (auto mode records no app): the meeting app of this moment, none without one.
        assert_eq!(call_app_root(true, None, Some(APP)), Some(APP));
        assert_eq!(call_app_root(true, None, None), None);
        // No recording: the meeting app of this moment.
        assert_eq!(call_app_root(false, Some(APP), Some(OTHER_APP)), Some(OTHER_APP));
        assert_eq!(call_app_root(false, None, None), None);
    }

    /// The fake system shared with the test while a [`Following`] reads it.
    type Shared = Rc<RefCell<FakeRoutes>>;

    impl SoundRoutes for Shared {
        fn devices(&mut self) -> Vec<PlayDevice> {
            self.borrow_mut().devices()
        }
        fn defaults(&mut self) -> Defaults {
            self.borrow_mut().defaults()
        }
        fn parents(&mut self) -> HashMap<u32, u32> {
            self.borrow_mut().parents()
        }
        fn created(&mut self, pid: u32) -> Option<u64> {
            self.borrow_mut().created(pid)
        }
    }

    fn shared(devices: Vec<PlayDevice>) -> Shared {
        Rc::new(RefCell::new(system(devices)))
    }

    /// A follow on the fake system, the looks' side kept by the test (its thread ends at once).
    fn following(routes: Shared) -> (Following<Shared>, Looker) {
        let mut side = None;
        let following = Following::start(routes, |looker| {
            side = Some(looker);
            std::thread::Builder::new().name("el-test-looks".into()).spawn(|| ())
        });
        (following.expect("started"), side.expect("the looks' side"))
    }

    /// One look with the call app's session on `id` (none: it plays nowhere).
    fn playing_on(id: Option<&str>) -> Look {
        let on = |d: &str| if id == Some(d) { vec![session(APP, 0.2)] } else { vec![] };
        Look {
            devices: vec![device(SPEAKERS, "Speakers", on(SPEAKERS)), device(HEADSET, "Headset", on(HEADSET)), device(MONITOR, "Monitor", on(MONITOR))],
            defaults: speakers_default(),
            call: Some(APP),
            ..Look::default()
        }
    }

    #[test]
    fn without_its_looks_thread_the_follow_never_starts_and_their_voice_comes_from_the_default_device() {
        let failed = Following::start(shared(vec![device(HEADSET, "Headset", vec![session(APP, 0.2)])]), |_| Err(std::io::Error::other("no more threads")));
        assert!(failed.is_none());
        // The capture thread then takes no follow (the default device, as before), and never panics for it.
        let windows = include_str!("platform/windows.rs");
        assert!(windows.contains("let mut following = (channel == Channel::System && !process_loopback).then(start_following).flatten();"));
        let start = &windows[windows.find("fn start_following()").expect("the starter")..];
        let start = &start[..start.find("\n}\n").unwrap()];
        assert!(start.contains("std::thread::Builder::new().name(\"el-audio-follow\".into()).spawn(move || look_loop(looker))"), "a spawn that can fail");
        assert!(!start.contains("expect(") && !start.contains("unwrap"), "{start}");
    }

    #[test]
    fn each_stream_opens_on_a_look_of_its_own_and_the_looks_while_it_runs_are_taken_in_order() {
        let t0 = Instant::now();
        let routes = shared(playing_on(Some(HEADSET)).devices);
        let (mut following, looker) = following(routes.clone());
        // A look still waiting from the stream before goes with it: the first open takes a look of its own.
        looker.give.try_send(playing_on(Some(MONITOR))).unwrap();
        following.prepare(Some(APP), true, t0);
        assert_eq!(following.call_device(), Some(HEADSET));
        assert!(!following.moving());
        assert_eq!(routes.borrow().device_reads, 1);
        following.opened(HEADSET.into());
        assert_eq!(following.poll(t0), None, "nothing came since it opened");
        // Two looks with the call app on the monitor: the first asks nothing, the second moves the stream.
        looker.give.try_send(playing_on(Some(MONITOR))).unwrap();
        assert_eq!(following.poll(t0 + LOOK_EVERY), None);
        looker.give.try_send(playing_on(Some(MONITOR))).unwrap();
        looker.give.try_send(playing_on(Some(HEADSET))).unwrap();
        assert_eq!(following.poll(t0 + LOOK_EVERY * 2), Some(Step::Move(Listen::Call(MONITOR.into()))), "the first that asks");
        assert!(following.moving());
        // The move opens where its look said, without a look of its own; the look after it went with the old stream.
        following.prepare(Some(APP), true, t0 + LOOK_EVERY * 2);
        assert_eq!((following.call_device(), routes.borrow().device_reads), (Some(MONITOR), 1));
        following.opened(MONITOR.into());
        assert!(!following.moving());
        assert_eq!(following.poll(t0 + LOOK_EVERY * 2), None);
        // The call app stops on the monitor and plays on the speakers, the default: a move there, by the call.
        looker.give.try_send(playing_on(Some(SPEAKERS))).unwrap();
        looker.give.try_send(playing_on(Some(SPEAKERS))).unwrap();
        assert_eq!(following.poll(t0 + LOOK_EVERY * 3), Some(Step::Move(Listen::Call(SPEAKERS.into()))));
        following.prepare(Some(APP), true, t0 + LOOK_EVERY * 3);
        following.opened(SPEAKERS.into());
        // Then it plays nowhere, still the call app: the stream stays on the speakers by the call, no step.
        looker.give.try_send(playing_on(None)).unwrap();
        looker.give.try_send(playing_on(None)).unwrap();
        assert_eq!(following.poll(t0 + LOOK_EVERY * 4), None);
        assert_eq!((following.call_device(), following.moving()), (Some(SPEAKERS), false));
        // No call app any more: the default device, which is the one the stream is on: kept, with no new stream.
        looker.give.try_send(Look { call: None, ..playing_on(None) }).unwrap();
        looker.give.try_send(Look { call: None, ..playing_on(None) }).unwrap();
        assert_eq!(following.poll(t0 + LOOK_EVERY * 5), Some(Step::Keep(Listen::Default)));
        assert_eq!((following.call_device(), following.moving()), (None, false));
    }

    #[test]
    fn the_call_app_quiet_on_every_device_keeps_the_stream_where_it_is() {
        let t0 = Instant::now();
        let routes = shared(playing_on(Some(HEADSET)).devices);
        let (mut following, looker) = following(routes);
        following.prepare(Some(APP), true, t0);
        following.opened(HEADSET.into());
        // The call ends or is put on hold: the app's session on the headset goes inactive, it plays nowhere. Looks well
        // past two (and past the auto stop's 5 s) ask nothing: never the speakers before the recording stops.
        let quiet = || {
            let mut look = playing_on(None);
            look.devices[1].sessions = vec![Session { pid: APP, active: false, peak: 0.0 }];
            look
        };
        for n in 1..=4 {
            looker.give.try_send(quiet()).unwrap();
            looker.give.try_send(quiet()).unwrap();
            assert_eq!(following.poll(t0 + LOOK_EVERY * n), None, "look pair {n}");
        }
        assert_eq!((following.call_device(), following.moving()), (Some(HEADSET), false));
        // Their voice comes back on the headset: still nothing to do.
        looker.give.try_send(playing_on(Some(HEADSET))).unwrap();
        assert_eq!(following.poll(t0 + LOOK_EVERY * 5), None);
        // A quiet look between two on the monitor breaks the row: only two in a row move it.
        looker.give.try_send(playing_on(Some(MONITOR))).unwrap();
        looker.give.try_send(quiet()).unwrap();
        looker.give.try_send(playing_on(Some(MONITOR))).unwrap();
        assert_eq!(following.poll(t0 + LOOK_EVERY * 6), None);
        looker.give.try_send(playing_on(Some(MONITOR))).unwrap();
        assert_eq!(following.poll(t0 + LOOK_EVERY * 7), Some(Step::Move(Listen::Call(MONITOR.into()))));
    }

    #[test]
    fn a_device_that_will_not_open_is_passed_over_for_a_while() {
        let t0 = Instant::now();
        let routes = shared(playing_on(Some(HEADSET)).devices);
        let (mut following, looker) = following(routes.clone());
        following.prepare(Some(APP), true, t0);
        following.opened(HEADSET.into());
        // A look moves it to the monitor, which won't open: the stream fails before it runs.
        looker.give.try_send(playing_on(Some(MONITOR))).unwrap();
        looker.give.try_send(playing_on(Some(MONITOR))).unwrap();
        assert_eq!(following.poll(t0 + LOOK_EVERY), Some(Step::Move(Listen::Call(MONITOR.into()))));
        following.prepare(Some(APP), true, t0 + LOOK_EVERY);
        following.failed(t0 + LOOK_EVERY);
        assert!(!following.moving());
        // The next open looks again: the call app plays on the monitor, passed over now, so the default device.
        routes.borrow_mut().devices = playing_on(Some(MONITOR)).devices;
        following.prepare(Some(APP), true, t0 + LOOK_EVERY);
        assert_eq!(following.call_device(), None);
        following.opened(SPEAKERS.into());
        // Looks while it is passed over keep the stream where it is.
        looker.give.try_send(playing_on(Some(MONITOR))).unwrap();
        looker.give.try_send(playing_on(Some(MONITOR))).unwrap();
        assert_eq!(following.poll(t0 + LOOK_EVERY * 2), None);
        // Later the monitor is tried again: the next two looks move there.
        looker.give.try_send(playing_on(Some(MONITOR))).unwrap();
        looker.give.try_send(playing_on(Some(MONITOR))).unwrap();
        assert_eq!(following.poll(t0 + LOOK_EVERY + REFUSED_FOR), Some(Step::Move(Listen::Call(MONITOR.into()))));
        following.prepare(Some(APP), true, t0 + LOOK_EVERY + REFUSED_FOR);
        following.opened(MONITOR.into());
        // A stream that ran and then failed (its device went) passes nothing over: the next open goes there again.
        following.failed(t0 + LOOK_EVERY * 2 + REFUSED_FOR);
        following.prepare(Some(APP), true, t0 + LOOK_EVERY * 2 + REFUSED_FOR);
        assert_eq!(following.call_device(), Some(MONITOR));
        // The first open failing passes its device over too.
        following.failed(t0 + LOOK_EVERY * 2 + REFUSED_FOR);
        following.prepare(Some(APP), true, t0 + LOOK_EVERY * 2 + REFUSED_FOR);
        assert_eq!(following.call_device(), None, "the default meanwhile");
    }

    #[test]
    fn names_lose_their_trademark_marks_and_the_log_says_only_the_kind() {
        assert_eq!(friendly("Speakers (Realtek(R) Audio)"), "Speakers (Realtek Audio)");
        assert_eq!(friendly("Headphones (Intel(r) Display Audio)"), "Headphones (Intel Display Audio)");
        assert_eq!(friendly("Logitech G Pro(TM) X  Gaming Headset"), "Logitech G Pro X Gaming Headset");
        assert_eq!(friendly("Speakers (Realtek® Audio™ )"), "Speakers (Realtek Audio)");
        assert_eq!(friendly("  Headset (Jabra Evolve2 65)  "), "Headset (Jabra Evolve2 65)");
        assert_eq!(friendly("ہیڈسیٹ (علی کے)"), "ہیڈسیٹ (علی کے)", "another script is kept as it is");
        assert_eq!(friendly("Speakers (Tr) (Rx)"), "Speakers (Tr) (Rx)", "only the marks themselves");
        // The bus from the device instance id; the log's words from it and the form factor, never a name.
        assert_eq!(bus_of(Some("{1}.BTHENUM\\{0000110b-0000-1000-8000-00805f9b34fb}_VID&0001004c")), Bus::Bluetooth);
        assert_eq!(bus_of(Some("{1}.USB\\VID_0B0E&PID_24E3&MI_00\\7&2B5D1C3F&0&0000")), Bus::Usb);
        assert_eq!(bus_of(Some("{1}.HDAUDIO\\FUNC_01&VEN_10EC&DEV_0256")), Bus::BuiltIn);
        assert_eq!(bus_of(Some("{1}.SWD\\MMDEVAPI\\something")), Bus::Other);
        assert_eq!([None, Some(""), Some("  ")].map(bus_of), [Bus::Unknown; 3]);
        assert_eq!(DeviceKind { form_factor: Some(5), bus: Bus::Usb }.to_string(), "USB headset");
        assert_eq!(DeviceKind { form_factor: Some(3), bus: Bus::Bluetooth }.to_string(), "Bluetooth headphones");
        assert_eq!(DeviceKind { form_factor: Some(1), bus: Bus::BuiltIn }.to_string(), "built-in speakers");
        assert_eq!(DeviceKind::default().to_string(), "device of an unknown type");
    }

    #[test]
    fn the_call_app_and_the_switch_are_kept_for_the_capture_thread() {
        // Set by the detection's loop and the config; on until the server says otherwise.
        assert_eq!(FLAG, "aud_win10_follow");
        let source = include_str!("sound_route.rs");
        assert!(source.contains("static ALLOWED: AtomicBool = AtomicBool::new(true);"));
        let detect = include_str!("../detect/mod.rs");
        assert!(detect.contains("let follows = crate::audio::sound_route::call_app_root(recording, recorded.map(|(pid, _)| pid), meeting.as_ref().map(|m| m.root_pid));"));
        assert!(detect.contains("crate::audio::sound_route::set_call_app(follows);"));
        assert_eq!(detect.matches("set_call_app(").count(), 1, "one place says which app");
        let lib = include_str!("../lib.rs");
        assert!(lib.contains("audio::sound_route::set_allowed(ui_flags::on_unless_off(config.ui_flags.as_ref(), audio::sound_route::FLAG));"));
    }
}
