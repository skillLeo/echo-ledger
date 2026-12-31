//! The Mac safety net: when a whole-screen share starts in a meeting app that is not confirmed hidden on this Mac,
//! EchoLedger's floating windows (and the main window with "All EchoLedger windows") stop drawing and leave the screen
//! within 300 ms. The share is seen from the system's window list (`CGWindowListCopyWindowInfo`, which shows other
//! apps' titles only with the Screen Recording permission EchoLedger already has for screen moments), matched against
//! the sharing-bar patterns and told apart with the meeting auto mode detected (`detect`).
//!
//! Once a share took the windows off they stay off while the meeting seen with it goes on: a browser's bar can be
//! hidden and Zoom can hide its controls while the share goes on, so a missing bar alone proves nothing. They come back
//! once that meeting has ended (or none was seen with the share) and no bar has shown for a moment over several reads
//! in a row; a read of the window list that failed changes nothing. The person can ask for them sooner ("Show
//! EchoLedger windows"; a bar still on screen takes them off again at the next look). A meeting in a browser goes on
//! while that browser holds the microphone and plays sound, whichever of its pages is in front. A call page beside a
//! never-record site is one here too (`DetectState::meeting_for_share`).
//!
//! It looks every 140 ms only while a meeting is detected, once a second otherwise, and every few seconds without the
//! Screen Recording permission (the privacy page says it can't work then). A look in a meeting reads the on-screen
//! windows' numbers and describes only the windows that could be a bar (those of an app a pattern names): about
//! 0.1 ms of the window server's time whatever the number of windows, where the whole list costs about 8 µs a window.
//! The whole list is read when either changed, at each look for a moment after a window came or went, and about once a
//! second in any case ([`Pace`]). While the windows are off for a share only its end is looked for, once a second. The
//! setting Off, "I share one window or a tab", the tray's demo and the guided test turn it off. Public APIs only;
//! EchoLedger stays in every window list.
//!
//! Windows (PARITY 34, [`WinShare`]): the same patterns, read from the visible windows of other apps (`EnumWindows`, by
//! their program's file name and title) once a second, twice a second in a meeting. Nothing leaves the screen there:
//! Windows keeps EchoLedger's windows out of captures by their own flag, read back every 5 s. The share seen is for
//! what follows a share on both systems: notifications wait for its end (Windows draws them itself, outside any
//! window's flag), screen moments slow down, screen help leaves the shared screen out, and the privacy page's status
//! names it. What Windows can't tell:
//! - which windows float above the others the way a Mac's bars do: a bar is known by its app and title only. A
//!   browser's page windows are left out by their title's ending ("… - Google Chrome"), so no page passes for one;
//!   another window of a meeting app titled like a bar counts as a share while it is open;
//! - a share with no bar window of its own (an app that only draws a border, or shows its controls inside its main
//!   window): Windows has no public list of the captures running, so such a share is not seen;
//! - whether a bar means the whole screen or one window, unless its words say so (a browser's do): other bars count
//!   as the whole screen;
//! - a bar that hides itself (Zoom's controls) is kept while its meeting goes on, as on a Mac; one seen without a
//!   meeting ends about 3 s after the bar goes.

use std::collections::{BTreeMap, BTreeSet};
use std::time::{Duration, Instant};

use serde::Serialize;

use super::apps::MeetingApp;
use super::bars::{Found, Listed, Mode, Patterns};
use crate::detect::classify::SourceApp;

/// How often the window system is looked at while a meeting is detected: a bar appearing just after a look is seen one
/// period later, inside the 300 ms budget with the reads and the ordering out.
pub const POLL: Duration = Duration::from_millis(140);
/// No meeting detected: shares start in meetings, so once a second is enough.
pub const SLOW_POLL: Duration = Duration::from_secs(1);
/// The windows are off for a share: only its end is looked for.
pub const HIDDEN_POLL: Duration = Duration::from_secs(1);
/// In a meeting the whole window list is read about this often whatever the numbers say: a bar that took a closing
/// window's number, or a title that changed, shows there.
pub const CALM_READ: Duration = Duration::from_secs(1);
/// After a window came or went the whole list is read at each look for this long: a bar can be titled a moment after
/// it shows, and a share's picker closes just before its bar comes.
pub const BURST: Duration = Duration::from_millis(700);
/// The safety net is off (the setting, one window, the demo, the guided test): only a change of that is looked for.
pub const IDLE_POLL: Duration = Duration::from_secs(1);
/// Without the Screen Recording permission nothing can be seen: only the permission coming back is looked for.
pub const NO_PERMISSION_POLL: Duration = Duration::from_secs(5);
/// From the bar appearing to the windows leaving the screen, at most.
pub const BUDGET: Duration = Duration::from_millis(300);
/// The windows come back once no bar has shown for this long over at least [`RELEASE_READS`] reads in a row...
pub const RELEASE_AFTER: Duration = Duration::from_millis(1500);
pub const RELEASE_READS: u32 = 3;
/// ...and the meeting seen with the share has been gone this long (detection can miss a beat).
pub const MEETING_GONE: Duration = Duration::from_secs(3);
/// How long the apps the guided test confirmed are believed before they are read again (an answer reads them at once).
pub const CONFIRMED_TTL: Duration = Duration::from_secs(30);

/// The share the safety net saw.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Seen {
    pub app: Option<MeetingApp>,
    pub mode: Mode,
    /// EchoLedger's windows left the screen for it.
    pub hid: bool,
}

/// The meeting app of a share: the bar's own app, or for a browser's bar the meeting auto mode detected in it.
pub fn app_of(found: &Found, meeting: Option<SourceApp>) -> Option<MeetingApp> {
    let from_meeting = meeting.and_then(|m| match m {
        SourceApp::Zoom => Some(MeetingApp::Zoom),
        SourceApp::MicrosoftTeams => Some(MeetingApp::Teams),
        SourceApp::GoogleMeet => Some(MeetingApp::Meet),
        SourceApp::Whatsapp | SourceApp::WhatsappBusiness | SourceApp::WhatsappWeb => Some(MeetingApp::Whatsapp),
        _ => None,
    });
    match MeetingApp::from_wire(&found.app) {
        // A browser's bar: the meeting in that browser says which app it is (Teams or WhatsApp on the web).
        Some(MeetingApp::Meet) => from_meeting.or(Some(MeetingApp::Meet)),
        other => other.or(from_meeting),
    }
}

/// Whether EchoLedger's windows must leave the screen for the share in this look (pure).
pub fn should_hide(found: Option<&Found>, meeting: Option<SourceApp>, one_window: bool, off: bool, confirmed: impl FnOnce(MeetingApp) -> bool) -> Option<Seen> {
    let found = found?;
    let app = app_of(found, meeting);
    let hid = !off && !one_window && found.mode == Mode::Screen && !app.is_some_and(confirmed);
    Some(Seen { app, mode: found.mode, hid })
}

/// Whether the safety net works now (pure): some window is hidden from screen shares (none is while every window is
/// shown on purpose: `hideFromSharing` Off or the demo, the card and the captions shown by the person, the main window
/// not hidden), "I share one window or a tab", and the guided test (it shares the whole screen on purpose, and its
/// answer is given in the main window).
pub fn allowed(choice: &super::Choice, one_window: bool, guided: bool) -> bool {
    (choice.main_hidden || choice.any_floating_hidden()) && !one_window && !guided
}

/// What the loop knows before a look, gathered cheaply each time.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Situation {
    /// [`allowed`].
    pub allowed: bool,
    /// macOS Screen Recording is allowed: without it other apps' titles read empty and no bar can be seen.
    pub permission: bool,
    /// The meeting detected now: its process tree and app.
    pub meeting: Option<(u32, SourceApp)>,
    /// Which read of the guided test's answers and of the sharing-bar patterns the look decides with: when either
    /// changed, the whole list is read again rather than the last decision kept.
    pub guided: u64,
    pub patterns: u64,
}

/// How long until the next look (pure).
pub fn period(s: &Situation, hidden: bool) -> Duration {
    if !s.allowed {
        IDLE_POLL
    } else if !s.permission {
        NO_PERMISSION_POLL
    } else if hidden {
        HIDDEN_POLL
    } else if s.meeting.is_some() {
        POLL
    } else {
        SLOW_POLL
    }
}

/// Keeps the windows off once a whole-screen share took them off (pure; see the module's text).
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct Latch {
    on: bool,
    /// The meeting detected with the share (its process tree), when there was one.
    meeting: Option<u32>,
    /// Since when, and over how many reads in a row, no bar that hides the windows was seen.
    clear_since: Option<Instant>,
    clear_reads: u32,
    /// Since when the meeting seen with the share is gone.
    gone_since: Option<Instant>,
    /// The browser that holds the microphone and plays sound while no meeting is known, said before each look: it keeps
    /// the meeting seen with the share going, and never becomes it.
    browser: Option<u32>,
}

impl Latch {
    pub fn on(&self) -> bool {
        self.on
    }

    pub fn release(&mut self) {
        *self = Self::default();
    }

    /// One successful read: `hide` = it showed a whole-screen share that takes the windows off; `meeting` = the meeting
    /// detected now. True while the windows must stay off.
    pub fn look(&mut self, hide: bool, meeting: Option<u32>, now: Instant) -> bool {
        if hide {
            self.on = true;
            if meeting.is_some() {
                self.meeting = meeting;
            }
            (self.clear_since, self.clear_reads, self.gone_since) = (None, 0, None);
            return true;
        }
        if !self.on {
            return false;
        }
        self.clear_reads += 1;
        let clear_since = *self.clear_since.get_or_insert(now);
        let meeting_over = match self.meeting {
            // Behind another page no meeting is detected: its browser on the microphone says that it goes on.
            Some(m) if meeting == Some(m) || self.browser == Some(m) => {
                self.gone_since = None;
                false
            }
            Some(_) => now.saturating_duration_since(*self.gone_since.get_or_insert(now)) >= MEETING_GONE,
            None => true,
        };
        if meeting_over && self.clear_reads >= RELEASE_READS && now.saturating_duration_since(clear_since) >= RELEASE_AFTER {
            self.release();
        }
        self.on
    }
}

/// What one look decided.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Step {
    /// The windows must be off the screen now.
    pub hide: bool,
    /// This read saw a sharing bar that takes the windows off ("Show EchoLedger windows" can't bring them back now).
    pub bar: bool,
    /// The share for the status: the one seen now, or the one that keeps the windows off.
    pub seen: Option<Seen>,
    /// Lines about bars no pattern knows, new this run (the loop logs each once).
    pub unknown: Vec<String>,
    /// The first read that failed after one that worked: Screen Recording is asked again at once (once a run of them).
    pub recheck: bool,
    pub next: Duration,
}

/// The safety net's memory between looks (pure apart from `confirmed`).
#[derive(Debug, Default)]
pub struct Watcher {
    latch: Latch,
    holding: Option<Seen>,
    logged: BTreeSet<String>,
    /// The last read saw a sharing bar that takes the windows off.
    bar: bool,
    /// The share the last look gave the status, kept while the windows on screen stay the same.
    said: Option<Seen>,
    /// The last read failed.
    failed: bool,
}

impl Watcher {
    pub fn hidden(&self) -> bool {
        self.latch.on()
    }

    /// "Show EchoLedger windows" during a share, or the safety net turned off: the windows may come back (a bar still on
    /// screen takes them off again at the next look).
    pub fn release(&mut self) {
        self.latch.release();
        self.holding = None;
        self.bar = false;
        self.said = None;
    }

    /// One look. `read` is the window list; none when the system did not answer (an empty list counts as that: the Dock
    /// and the menu bar are always in it).
    pub fn look(&mut self, s: &Situation, read: Option<&[Listed]>, patterns: &Patterns, confirmed: impl FnOnce(MeetingApp) -> bool, now: Instant) -> Step {
        if !s.allowed || !s.permission {
            self.release();
            self.failed = false;
            return Step { hide: false, bar: false, seen: None, unknown: Vec::new(), recheck: false, next: period(s, false) };
        }
        let Some(windows) = read.filter(|w| !w.is_empty()) else {
            let recheck = !std::mem::replace(&mut self.failed, true);
            self.said = self.holding.clone();
            return Step { hide: self.latch.on(), bar: self.bar, seen: self.holding.clone(), unknown: Vec::new(), recheck, next: period(s, self.latch.on()) };
        };
        self.failed = false;
        let found = super::bars::find(patterns, "macos", windows);
        let unknown = super::bars::unknown(patterns, "macos", windows).iter().map(super::bars::unknown_line).filter(|line| self.logged.insert(line.clone())).collect();
        let seen = should_hide(found.as_ref(), s.meeting.map(|m| m.1), false, false, confirmed);
        let hid_now = seen.as_ref().is_some_and(|x| x.hid);
        if hid_now {
            self.holding = seen.clone();
        }
        let hide = self.latch.look(hid_now, s.meeting.map(|m| m.0), now);
        if !hide {
            self.holding = None;
        }
        self.bar = hid_now;
        self.said = if hide { self.holding.clone() } else { seen };
        Step { hide, bar: hid_now, seen: self.said.clone(), unknown, recheck: false, next: period(s, hide) }
    }

    /// A look that found the same windows on screen as the last read: what the last look said.
    pub fn unchanged(&self, s: &Situation) -> Step {
        Step { hide: self.latch.on(), bar: self.bar, seen: self.said.clone(), unknown: Vec::new(), recheck: false, next: period(s, self.latch.on()) }
    }
}

/// When the safety net reads what (pure): during a share and without a meeting the whole window list at each look
/// (they are a second apart). In a meeting each look reads the on-screen windows' numbers and describes the windows that
/// could ever be a bar (those of an app a pattern names, at any layer: a title or a layer can change); the whole list is
/// read when either is not what the last whole read said, when the meeting, the guided answers or the patterns
/// changed, at each look for [`BURST`] after a window came or went, and about once a [`CALM_READ`] in any case.
#[derive(Debug, Default)]
pub struct Pace {
    /// When the whole list was last read; none: at the next look.
    listed_at: Option<Instant>,
    /// The on-screen windows' numbers, as last read, in order.
    numbers: Option<Vec<u32>>,
    /// The windows that could be a bar, as the last whole read saw them (number, window), in order.
    watched: Vec<(u32, Listed)>,
    /// What the last whole read decided with: the meeting, the guided answers' and the patterns' reads.
    context: Option<Context>,
    /// The whole list is read at each look until then: a window came or went.
    fast_until: Option<Instant>,
}

/// What a whole read decided with: the meeting, the guided answers' and the patterns' reads.
type Context = (Option<(u32, SourceApp)>, u64, u64);

fn context_of(s: &Situation) -> Context {
    (s.meeting, s.guided, s.patterns)
}

impl Pace {
    /// Whether this look reads the whole list whatever the numbers say.
    pub fn list_due(&self, s: &Situation, hidden: bool, now: Instant) -> bool {
        hidden
            || s.meeting.is_none()
            || self.context != Some(context_of(s))
            || self.fast_until.is_some_and(|until| now < until)
            || self.listed_at.is_none_or(|at| now.saturating_duration_since(at) + POLL / 2 >= CALM_READ)
    }

    /// The windows to describe at a look between whole reads.
    pub fn watched(&self) -> Vec<u32> {
        self.watched.iter().map(|(n, _)| *n).collect()
    }

    /// Whether the windows described are as the last whole read saw them (one that closed meanwhile is not described,
    /// which counts as a change).
    pub fn same_watched(&self, described: &[(u32, Listed)]) -> bool {
        let mut described = described.to_vec();
        described.sort_by_key(|(n, _)| *n);
        described == self.watched
    }

    /// Takes in the on-screen windows' numbers: true when they are not the last ones read (none were known, or a window
    /// came or went, which starts a moment of reading the whole list at each look).
    pub fn saw(&mut self, mut numbers: Vec<u32>, now: Instant) -> bool {
        numbers.sort_unstable();
        let changed = self.numbers.as_ref() != Some(&numbers);
        if changed {
            if self.numbers.is_some() {
                self.fast_until = Some(now + BURST);
            }
            self.numbers = Some(numbers);
        }
        changed
    }

    /// The whole list was read (when the system answered) for situation `s`; a read that failed is made again at the
    /// next look.
    pub fn listed(&mut self, listing: Option<&Listing>, s: &Situation, patterns: &Patterns, now: Instant) {
        match listing.filter(|l| !l.numbers.is_empty()) {
            Some(listing) => {
                self.saw(listing.numbers.clone(), now);
                self.watched = listing.windows.iter().filter(|(_, w)| patterns.may_show_bar("macos", &w.owner)).cloned().collect();
                self.watched.sort_by_key(|(n, _)| *n);
                self.listed_at = Some(now);
                self.context = Some(context_of(s));
            }
            None => (self.listed_at, self.numbers) = (None, None),
        }
    }

    /// The whole list at the next look ("Show EchoLedger windows" was chosen, or nothing could be read).
    pub fn wake(&mut self) {
        self.listed_at = None;
    }
}

/// One read of the whole window list: the windows other than EchoLedger's with their numbers, and every on-screen
/// window's number.
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct Listing {
    pub windows: Vec<(u32, Listed)>,
    pub numbers: Vec<u32>,
}

/// The window system as the safety net reads it: the Mac's window server, or a stand-in in tests.
pub trait WindowSystem {
    /// The on-screen windows' numbers, nothing else; none when the system did not answer.
    fn numbers(&mut self) -> Option<Vec<u32>>;
    /// The windows `numbers` that are still open, described as the whole list describes them; none when the system
    /// did not answer.
    fn describe(&mut self, numbers: &[u32]) -> Option<Vec<(u32, Listed)>>;
    /// The whole list; none when the system did not answer.
    fn list(&mut self) -> Option<Listing>;
}

/// The safety net between looks: what it saw ([`Watcher`]) and when it reads what ([`Pace`]).
#[derive(Debug, Default)]
pub struct Net {
    watcher: Watcher,
    pace: Pace,
}

impl Net {
    pub fn hidden(&self) -> bool {
        self.watcher.hidden()
    }

    /// See [`Watcher::release`]; the whole list is read at the next look.
    pub fn release(&mut self) {
        self.watcher.release();
        self.pace.wake();
    }

    /// One look: reads what the pace asks for, then decides as [`Watcher::look`] does.
    pub fn look(&mut self, s: &Situation, windows: &mut impl WindowSystem, patterns: &Patterns, confirmed: impl FnOnce(MeetingApp) -> bool, now: Instant) -> Step {
        if !s.allowed || !s.permission {
            // Nothing is read; once it works again, the whole list first.
            self.pace.wake();
            return self.watcher.look(s, None, patterns, confirmed, now);
        }
        if !self.pace.list_due(s, self.watcher.hidden(), now) && self.same_as_last(windows, now) {
            return self.watcher.unchanged(s);
        }
        let listing = windows.list();
        self.pace.listed(listing.as_ref(), s, patterns, now);
        let read: Option<Vec<Listed>> = listing.map(|l| l.windows.into_iter().map(|(_, w)| w).collect());
        self.watcher.look(s, read.as_deref(), patterns, confirmed, now)
    }

    /// The numbers and the windows that could be a bar are as the last whole read saw them (anything the system did not
    /// answer counts as changed).
    fn same_as_last(&mut self, windows: &mut impl WindowSystem, now: Instant) -> bool {
        let Some(numbers) = windows.numbers().filter(|n| !n.is_empty()) else { return false };
        if self.pace.saw(numbers, now) {
            return false;
        }
        let watched = self.pace.watched();
        watched.is_empty() || windows.describe(&watched).is_some_and(|d| self.pace.same_watched(&d))
    }
}

/// The apps the guided test confirmed hidden for their installed version on this macOS version: read after a look,
/// at most once a [`CONFIRMED_TTL`] or after a new answer (`generation`), so a look only looks them up.
#[derive(Debug, Default)]
pub struct Confirmed {
    read: Option<(Instant, u64)>,
    apps: BTreeMap<MeetingApp, bool>,
    /// How many times they were read: a look decides with this read ([`Situation::guided`]).
    reads: u64,
}

impl Confirmed {
    /// Reads them again when they are old or a new answer came; true when it did.
    pub fn refresh(&mut self, now: Instant, generation: u64, read: impl FnOnce() -> BTreeMap<MeetingApp, bool>) -> bool {
        let fresh = self.read.is_some_and(|(at, g)| g == generation && now.saturating_duration_since(at) < CONFIRMED_TTL);
        if !fresh {
            self.apps = read();
            self.read = Some((now, generation));
            self.reads += 1;
        }
        !fresh
    }

    pub fn get(&self, app: MeetingApp) -> bool {
        self.apps.get(&app).copied().unwrap_or(false)
    }

    pub fn reads(&self) -> u64 {
        self.reads
    }
}

/// How often Windows' window list is read for a sharing bar while a meeting is detected; once a second otherwise.
pub const WIN_POLL: Duration = Duration::from_millis(500);

/// How long until Windows' next look (pure).
pub fn win_period(allowed: bool, meeting: bool) -> Duration {
    if !allowed {
        IDLE_POLL
    } else if meeting {
        WIN_POLL
    } else {
        SLOW_POLL
    }
}

/// Windows: the share the window list shows, kept while its meeting goes on (pure; see the module's text). Nothing
/// leaves the screen for it (`hid` is always false).
#[derive(Debug, Default)]
pub struct WinShare {
    latch: Latch,
    holding: Option<Seen>,
}

impl WinShare {
    /// One look: `read` is the visible windows of other apps (their program's file name and title); none when they could
    /// not be read, which changes nothing. The share for the status, none without one.
    pub fn look(&mut self, allowed: bool, read: Option<&[Listed]>, patterns: &Patterns, meeting: Option<(u32, SourceApp)>, now: Instant) -> Option<Seen> {
        if !allowed {
            *self = Self::default();
            return None;
        }
        let Some(windows) = read else { return self.holding.clone() };
        let seen = super::bars::find(patterns, "windows", windows).map(|found| Seen { app: app_of(&found, meeting.map(|m| m.1)), mode: found.mode, hid: false });
        let whole = seen.as_ref().is_some_and(|s| s.mode == Mode::Screen);
        if whole {
            self.holding = seen.clone();
        }
        if self.latch.look(whole, meeting.map(|m| m.0), now) {
            self.holding.clone()
        } else {
            self.holding = None;
            seen
        }
    }
}

/// A program's file name as the Windows patterns name it (pure): its path's last part, in lower case.
pub fn program_file(path: &str) -> String {
    path.rsplit(['\\', '/']).next().unwrap_or(path).trim().to_lowercase()
}

/// The visible windows of other apps, each by its program's file name and its title (never a message to any window:
/// `audio::platform::windows::visible_window_titles`); each program is looked up once a look.
#[cfg(windows)]
fn windows_now() -> Vec<Listed> {
    use crate::audio::platform::windows::{image_path, visible_window_titles};
    let mut owners: BTreeMap<u32, String> = BTreeMap::new();
    visible_window_titles()
        .into_iter()
        .map(|(pid, _, title)| {
            let owner = owners.entry(pid).or_insert_with(|| image_path(pid).map(|path| program_file(&path)).unwrap_or_default()).clone();
            Listed { owner, title, layer: 0 }
        })
        .collect()
}

/// Windows' watcher (PARITY 34): reads the window list and keeps the share seen for the rest of the app.
#[cfg(windows)]
pub fn spawn_windows(app: tauri::AppHandle) {
    use tauri::{Emitter, Manager};
    const PATTERNS_EVERY: Duration = Duration::from_secs(600);
    std::thread::Builder::new()
        .name("el-share-watch".into())
        .spawn(move || {
            let state = app.state::<crate::AppState>();
            let privacy = app.state::<super::Privacy>();
            let mut patterns = (super::bars::current(&state.data_dir), Instant::now());
            let mut share = WinShare::default();
            loop {
                let started = Instant::now();
                let one_window = state.settings_with(|s| s.share_one_window);
                let guided = app.get_webview_window(super::GUIDED_CARD).is_some();
                let allowed = allowed(&super::choice_now(&app), one_window, guided);
                let meeting = state.detect.meeting_for_share();
                let read = allowed.then(windows_now);
                share.latch.browser = state.detect.browser_on_mic();
                let seen = share.look(allowed, read.as_deref(), &patterns.0, meeting, started);
                let changed = {
                    let mut kept = privacy.share_seen.lock().unwrap_or_else(|p| p.into_inner());
                    let changed = *kept != seen;
                    *kept = seen;
                    changed
                };
                if changed {
                    let _ = app.emit("privacy:changed", ());
                    // Notifications wait or go now (`notifications_held`), and the status follows.
                    crate::actions::emit_status(&app);
                }
                if started.saturating_duration_since(patterns.1) >= PATTERNS_EVERY {
                    patterns = (super::bars::current(&state.data_dir), Instant::now());
                }
                std::thread::sleep(win_period(allowed, meeting.is_some()).saturating_sub(started.elapsed()));
            }
        })
        .ok();
}

/// The windows the safety net reads: those on screen, without the desktop's.
#[cfg(target_os = "macos")]
fn on_screen() -> objc2_core_graphics::CGWindowListOption {
    use objc2_core_graphics::CGWindowListOption;
    CGWindowListOption::OptionOnScreenOnly | CGWindowListOption::ExcludeDesktopElements
}

/// The on-screen windows' numbers now (macOS), nothing else (`CGWindowListCreate`: no owners, no titles); none when
/// the system did not answer.
#[cfg(target_os = "macos")]
pub fn window_numbers() -> Option<Vec<u32>> {
    let list = objc2_core_graphics::CGWindowListCreate(on_screen(), 0)?;
    // SAFETY: the index is in range; this array holds the window numbers themselves, not CF objects.
    Some((0..list.count()).map(|i| unsafe { list.value_at_index(i) } as usize as u32).collect())
}

/// The windows of a window-list answer (macOS): each one's number, and the owner, layer and (for a floating window,
/// the only kind a bar can be) title of each that is not EchoLedger's.
#[cfg(target_os = "macos")]
fn windows_of(list: &objc2_core_foundation::CFArray) -> Listing {
    use objc2_core_foundation::{CFDictionary, CFNumber, CFString, CFType};
    use objc2_core_graphics::{kCGWindowLayer, kCGWindowName, kCGWindowNumber, kCGWindowOwnerName, kCGWindowOwnerPID};

    let own = std::process::id() as i64;
    let mut out = Listing::default();
    for i in 0..list.count() {
        // SAFETY: the index is in range; each value of this array is a CFDictionary the array keeps alive.
        let item = unsafe { list.value_at_index(i) } as *const CFType;
        let Some(dict) = (unsafe { item.as_ref() }).and_then(|t| t.downcast_ref::<CFDictionary>()) else { continue };
        let get = |key: &CFString| -> Option<&CFType> {
            // SAFETY: the key is a CFString; the value, when present, is a CF object owned by the dictionary.
            let value = unsafe { dict.value((key as *const CFString).cast()) } as *const CFType;
            unsafe { value.as_ref() }
        };
        // SAFETY: the window-list keys are constants of CoreGraphics.
        let (owner_key, name_key, layer_key, pid_key, number_key) = unsafe { (kCGWindowOwnerName, kCGWindowName, kCGWindowLayer, kCGWindowOwnerPID, kCGWindowNumber) };
        let text = |key: &CFString| get(key).and_then(|v| v.downcast_ref::<CFString>()).map(|s| s.to_string()).unwrap_or_default();
        let number = |key: &CFString| get(key).and_then(|v| v.downcast_ref::<CFNumber>()).and_then(|n| n.as_i64()).unwrap_or(0);
        let id = number(number_key) as u32;
        out.numbers.push(id);
        if number(pid_key) == own {
            continue;
        }
        let layer = number(layer_key);
        // A window at the normal layer is never a bar (`bars::can_be_bar`): its title, the person's page, chat or
        // document, is not read.
        let title = if super::bars::can_be_bar("macos", layer) { text(name_key) } else { String::new() };
        out.windows.push((id, Listed { owner: text(owner_key), title, layer }));
    }
    out
}

/// The window list now (macOS): every on-screen window; none when the system did not answer.
#[cfg(target_os = "macos")]
pub fn window_list() -> Option<Listing> {
    let list = objc2_core_graphics::CGWindowListCopyWindowInfo(on_screen(), 0)?;
    Some(windows_of(&list))
}

/// The windows `numbers` still open, as [`window_list`] describes them (`CGWindowListCreateDescriptionFromArray`);
/// none when the system did not answer.
#[cfg(target_os = "macos")]
pub fn describe_windows(numbers: &[u32]) -> Option<Vec<(u32, Listed)>> {
    let mut values: Vec<*const std::ffi::c_void> = numbers.iter().map(|n| *n as usize as *const std::ffi::c_void).collect();
    // SAFETY: an array of plain values (no callbacks): the window numbers themselves, as CoreGraphics takes them. The
    // values buffer lives for the call, which copies it.
    let ids = unsafe { objc2_core_foundation::CFArray::new(None, values.as_mut_ptr(), values.len() as isize, std::ptr::null()) }?;
    // SAFETY: the array holds window numbers, the type this call reads.
    let list = unsafe { objc2_core_graphics::CGWindowListCreateDescriptionFromArray(Some(&ids)) }?;
    Some(windows_of(&list).windows)
}

/// The Mac's window server.
#[cfg(target_os = "macos")]
struct MacWindows;

#[cfg(target_os = "macos")]
impl WindowSystem for MacWindows {
    fn numbers(&mut self) -> Option<Vec<u32>> {
        window_numbers()
    }

    fn describe(&mut self, numbers: &[u32]) -> Option<Vec<(u32, Listed)>> {
        describe_windows(numbers)
    }

    fn list(&mut self) -> Option<Listing> {
        window_list()
    }
}

/// The safety net's loop (macOS).
#[cfg(target_os = "macos")]
pub fn spawn(app: tauri::AppHandle) {
    use tauri::{Emitter, Manager};
    /// How often EchoLedger's own windows are sealed again and the patterns read again.
    const SEAL_EVERY: Duration = Duration::from_secs(5);
    const PATTERNS_EVERY: Duration = Duration::from_secs(600);
    std::thread::Builder::new()
        .name("el-share-watch".into())
        .spawn(move || {
            let state = app.state::<crate::AppState>();
            let privacy = app.state::<super::Privacy>();
            let read_confirmed = || {
                let store = super::check::Store::load(&state.data_dir);
                let os = super::check::os_version();
                MeetingApp::ALL.into_iter().map(|m| (m, super::apps::confirmed_hidden(m, super::apps::version(m).as_deref(), &os, &store.guided))).collect()
            };
            let mut patterns = (super::bars::current(&state.data_dir), Instant::now(), 0_u64);
            let mut sealed_at = Instant::now();
            let mut net = Net::default();
            let mut windows = MacWindows;
            let mut confirmed = Confirmed::default();
            confirmed.refresh(Instant::now(), privacy.guided_generation(), read_confirmed);
            let mut permission = crate::permissions::macos::screen_allowed_unless_busy();
            let mut points = super::Points::default();
            loop {
                // Only the reads and the decision come between the start of a look and the windows leaving the screen;
                // everything slower is done after it, within the period.
                let started = Instant::now();
                let one_window = state.settings_with(|s| s.share_one_window);
                let guided = app.get_webview_window(super::GUIDED_CARD).is_some();
                let situation = Situation {
                    allowed: allowed(&super::choice_now(&app), one_window, guided),
                    permission,
                    meeting: state.detect.meeting_for_share(),
                    guided: confirmed.reads(),
                    patterns: patterns.2,
                };
                if privacy.take_share_release() {
                    net.release();
                }
                net.watcher.latch.browser = state.detect.browser_on_mic();
                let step = net.look(&situation, &mut windows, &patterns.0, |a| confirmed.get(a), started);
                let seen_changed = {
                    let mut seen = privacy.share_seen.lock().unwrap_or_else(|p| p.into_inner());
                    let changed = *seen != step.seen;
                    *seen = step.seen.clone();
                    changed
                };
                let bar_before = privacy.bar_holds();
                privacy.set_bar_on_screen(step.bar);
                if step.hide != privacy.hidden_for(super::HideReason::Share) {
                    super::set_hidden(&app, super::HideReason::Share, step.hide); // the tray and the pages follow
                } else if privacy.bar_holds() != bar_before {
                    // "Show EchoLedger windows" comes back once the bar is hidden, and goes while it is on screen.
                    let _ = app.emit("privacy:changed", ());
                    crate::actions::emit_status(&app);
                } else if seen_changed {
                    let _ = app.emit("privacy:changed", ());
                }
                if step.recheck {
                    crate::permissions::macos::screen_ask_sooner();
                }
                for line in &step.unknown {
                    if !super::diag::has(&state.data_dir, line) {
                        super::diag::log(&state.data_dir, line);
                    }
                }
                let now = Instant::now();
                if now.saturating_duration_since(sealed_at) >= SEAL_EVERY {
                    sealed_at = now;
                    // The system makes windows of its own in this process later (TextInputUI's, once a page loaded).
                    super::seal_others(&app);
                    // Woken from sleep, or the displays changed: every flag is set again (EchoLedger's own lifecycle points).
                    if let Some(point) = points.tick(std::time::SystemTime::now(), SEAL_EVERY, super::displays(&app)) {
                        super::at_point(&app, point);
                    }
                }
                if now.saturating_duration_since(patterns.1) >= PATTERNS_EVERY {
                    patterns = (super::bars::current(&state.data_dir), now, patterns.2 + 1);
                }
                confirmed.refresh(now, privacy.guided_generation(), read_confirmed);
                // Kept for the whole app (macOS is asked at most every few seconds); never waited for while another part
                // of the app asks.
                permission = crate::permissions::macos::screen_allowed_unless_busy();
                std::thread::sleep(step.next.saturating_sub(started.elapsed()));
            }
        })
        .ok();
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::privacy::bars::Mode;

    fn found(app: &str, mode: Mode) -> Found {
        Found { pattern: "p".into(), app: app.into(), mode }
    }

    fn patterns() -> Patterns {
        Patterns::fallback()
    }

    fn zoom_bar() -> Listed {
        Listed { owner: "zoom.us".into(), title: "zoom share toolbar window".into(), layer: 25 }
    }

    fn desk(bar: bool) -> Vec<Listed> {
        let mut windows = vec![Listed { owner: "zoom.us".into(), title: "Zoom Meeting".into(), layer: 0 }, Listed { owner: "Dock".into(), title: String::new(), layer: 20 }];
        if bar {
            windows.push(zoom_bar());
        }
        windows
    }

    const MEETING: Option<(u32, SourceApp)> = Some((4242, SourceApp::Zoom));

    fn watching(meeting: Option<(u32, SourceApp)>) -> Situation {
        Situation { allowed: true, permission: true, meeting, guided: 0, patterns: 0 }
    }

    fn win(owner: &str, title: &str) -> Listed {
        Listed { owner: owner.into(), title: title.into(), layer: 0 }
    }

    #[test]
    fn windows_sees_a_share_by_its_bar_and_keeps_a_whole_screen_one_while_its_meeting_goes_on() {
        // PARITY 34: the same patterns as the server's, for Windows' program file names; nothing ever leaves the screen.
        let p = patterns();
        let t0 = Instant::now();
        let at = |ms: u64| t0 + Duration::from_millis(ms);
        let desk = vec![win("zoom.exe", "Zoom Meeting"), win("explorer.exe", "Program Manager")];
        let mut bar = desk.clone();
        bar.push(win("zoom.exe", "Share Toolbar"));
        let mut share = WinShare::default();
        assert_eq!(share.look(true, Some(&desk), &p, MEETING, at(0)), None, "a meeting alone is no share");
        let seen = share.look(true, Some(&bar), &p, MEETING, at(500)).expect("Zoom's toolbar");
        assert_eq!((seen.app, seen.mode, seen.hid), (Some(MeetingApp::Zoom), Mode::Screen, false));
        // Zoom hides its controls while the share goes on: still seen, for as long as the meeting does.
        for ms in [1000, 2000, 5000, 60_000] {
            assert_eq!(share.look(true, Some(&desk), &p, MEETING, at(ms)).map(|s| s.app), Some(Some(MeetingApp::Zoom)), "{ms}");
        }
        assert_eq!(share.look(true, None, &p, MEETING, at(61_000)).map(|s| s.mode), Some(Mode::Screen), "an unread list changes nothing");
        // The meeting ends: over about 3 s later.
        assert!(share.look(true, Some(&desk), &p, None, at(62_000)).is_some());
        assert!(share.look(true, Some(&desk), &p, None, at(64_000)).is_some());
        assert_eq!(share.look(true, Some(&desk), &p, None, at(65_500)), None);

        // A browser's tab or window share: seen while its bar shows, never held, never the whole screen.
        let mut share = WinShare::default();
        let tab = vec![win("chrome.exe", "meet.google.com is sharing a tab.")];
        assert_eq!(share.look(true, Some(&tab), &p, None, at(0)).map(|s| (s.app, s.mode)), Some((Some(MeetingApp::Meet), Mode::Tab)));
        assert_eq!(share.look(true, Some(&desk), &p, None, at(1000)), None);
        // Teams' and the browsers' bars, by the program's file name (any case, with or without .exe).
        for (owner, title, app) in [("ms-teams.exe", "Sharing control bar", MeetingApp::Teams), ("msedge.exe", "teams.microsoft.com is sharing your screen.", MeetingApp::Meet), ("slack.exe", "You're sharing your screen", MeetingApp::Slack), ("whatsapp.exe", "You're sharing", MeetingApp::Whatsapp)] {
            let mut share = WinShare::default();
            let seen = share.look(true, Some(&[win(owner, title)]), &p, None, at(0)).unwrap_or_else(|| panic!("{owner}"));
            assert_eq!((seen.app, seen.mode), (Some(app), Mode::Screen), "{owner}");
        }
        // A page titled like a bar is a browser's own window ("… - Google Chrome"): never a share, whatever it says.
        let mut share = WinShare::default();
        for title in ["meet.google.com is sharing your screen. - Google Chrome", "x is sharing your screen - Microsoft\u{200b} Edge", "Is sharing your screen - Brave"] {
            let owner = if title.contains("Edge") { "msedge.exe" } else if title.contains("Brave") { "brave.exe" } else { "chrome.exe" };
            assert_eq!(share.look(true, Some(&[win(owner, title)]), &p, MEETING, at(0)), None, "{title}");
        }
        assert!(share.look(true, Some(&[win("chrome.exe", "meet.google.com is sharing your screen.")]), &p, MEETING, at(0)).is_some(), "the bar itself");
        // Turned off (nothing hidden, I share one window, the guided test): nothing seen, nothing kept.
        let mut share = WinShare::default();
        assert!(share.look(true, Some(&bar), &p, MEETING, at(0)).is_some());
        assert_eq!(share.look(false, Some(&bar), &p, MEETING, at(500)), None);
        assert_eq!(share.look(true, Some(&desk), &p, MEETING, at(1000)), None, "nothing held from before");
        // Twice a second in a meeting, once a second otherwise, idle when off.
        assert_eq!((win_period(true, true), win_period(true, false), win_period(false, true)), (WIN_POLL, SLOW_POLL, IDLE_POLL));
        assert_eq!(program_file("C:\\Program Files\\Zoom\\bin\\Zoom.exe"), "zoom.exe");
        assert_eq!(program_file("C:/x/MS-Teams.EXE"), "ms-teams.exe");
    }

    #[test]
    fn windows_watches_from_the_start_and_tells_the_app_when_the_share_changes() {
        let lib = include_str!("../lib.rs");
        let start = lib.find("#[cfg(windows)]\n            privacy::watch::spawn_windows(handle.clone());").expect("started on Windows");
        assert!(lib[..start].contains("privacy::watch::spawn(handle.clone());"), "beside the Mac's");
        let code = include_str!("watch.rs");
        let body = &code[code.find("pub fn spawn_windows(").unwrap()..];
        let body = &body[..body.find("\n}\n").unwrap()];
        assert!(body.contains("let allowed = allowed(&super::choice_now(&app), one_window, guided);"), "off as the Mac's is");
        assert!(body.contains("let read = allowed.then(windows_now);"), "nothing read while off");
        let set = body.find("*kept = seen;").expect("the share for the rest of the app");
        assert!(set < body.find("let _ = app.emit(\"privacy:changed\", ());").unwrap() && body.contains("crate::actions::emit_status(&app);"));
        assert!(!body.contains("set_hidden("), "nothing leaves the screen on Windows");
        // Titles read without a message to any window.
        let list = &code[code.find("fn windows_now()").unwrap()..];
        assert!(list[..list.find("\n}\n").unwrap()].contains("use crate::audio::platform::windows::{image_path, visible_window_titles};"));
    }

    #[test]
    fn a_whole_screen_share_in_an_unconfirmed_app_hides_the_windows() {
        let unconfirmed = |_| false;
        let seen = should_hide(Some(&found("teams", Mode::Screen)), None, false, false, unconfirmed).unwrap();
        assert!(seen.hid);
        assert_eq!(seen.app, Some(MeetingApp::Teams));
        assert_eq!(should_hide(None, None, false, false, unconfirmed), None, "no share: nothing to do");
    }

    #[test]
    fn a_confirmed_app_a_tab_or_one_window_keeps_them() {
        let zoom_ok = |a| a == MeetingApp::Zoom;
        assert!(!should_hide(Some(&found("zoom", Mode::Screen)), None, false, false, zoom_ok).unwrap().hid, "the guided test said hidden");
        assert!(!should_hide(Some(&found("meet", Mode::Tab)), None, false, false, |_| false).unwrap().hid, "a tab never shows EchoLedger");
        assert!(!should_hide(Some(&found("meet", Mode::Window)), None, false, false, |_| false).unwrap().hid);
        assert!(!should_hide(Some(&found("teams", Mode::Screen)), None, true, false, |_| false).unwrap().hid, "I share one window or a tab");
        assert!(!should_hide(Some(&found("teams", Mode::Screen)), None, false, true, |_| false).unwrap().hid, "the setting is off");
    }

    #[test]
    fn a_browser_bar_takes_its_app_from_the_meeting_detected() {
        let bar = found("meet", Mode::Screen);
        assert_eq!(app_of(&bar, Some(SourceApp::MicrosoftTeams)), Some(MeetingApp::Teams), "Teams on the web");
        assert_eq!(app_of(&bar, None), Some(MeetingApp::Meet));
        assert_eq!(app_of(&found("zoom", Mode::Screen), Some(SourceApp::GoogleMeet)), Some(MeetingApp::Zoom), "Zoom's own bar is Zoom");
        // Teams on the web confirmed hidden does not hide; Meet in the same browser would.
        let teams_ok = |a| a == MeetingApp::Teams;
        assert!(!should_hide(Some(&bar), Some(SourceApp::MicrosoftTeams), false, false, teams_ok).unwrap().hid);
        assert!(should_hide(Some(&bar), Some(SourceApp::GoogleMeet), false, false, teams_ok).unwrap().hid);
    }

    #[test]
    fn the_demo_the_setting_one_window_and_the_guided_test_turn_the_safety_net_off() {
        use crate::settings::ShareHiding::*;
        let choice = |hiding, demo, shown: bool, main_hidden| super::super::Choice { hiding, demo, in_call: true, private: true, main_hidden, show_pill: shown, show_card: shown, show_captions: shown, call: None, page: false };
        assert!(allowed(&choice(All, false, false, false), false, false));
        assert!(allowed(&choice(Floating, false, false, false), false, false), "the floating windows still leave");
        assert!(allowed(&choice(Off, false, false, false), false, false), "the card and the captions are hidden whatever the setting");
        assert!(allowed(&choice(All, true, false, false), false, false), "the demo never shows the card or the captions");
        assert!(!allowed(&choice(All, true, true, false), false, false), "Show in screen share for 10 minutes with the card and captions shown: shown on purpose");
        assert!(!allowed(&choice(Off, false, true, false), false, false), "every window shown on purpose");
        assert!(allowed(&choice(Off, false, true, true), false, false), "the main window is hidden");
        assert!(!allowed(&choice(All, false, false, false), true, false), "I share one window or a tab");
        assert!(!allowed(&choice(All, false, false, false), false, true), "the guided test shares the whole screen on purpose");
    }

    #[test]
    fn it_looks_fast_only_in_a_meeting_and_slowly_without_the_permission() {
        assert_eq!(period(&watching(MEETING), false), POLL);
        assert_eq!(period(&watching(None), false), SLOW_POLL, "no meeting: once a second, not 7 times");
        assert_eq!(period(&watching(MEETING), true), HIDDEN_POLL, "off the screen: only the end is looked for");
        assert_eq!(period(&Situation { permission: false, ..watching(MEETING) }, false), NO_PERMISSION_POLL);
        assert_eq!(period(&Situation { allowed: false, ..watching(MEETING) }, false), IDLE_POLL);
    }

    #[test]
    fn a_hidden_bar_keeps_the_windows_off_while_the_meeting_goes_on() {
        let mut w = Watcher::default();
        let t0 = Instant::now();
        assert!(w.look(&watching(MEETING), Some(&desk(true)), &patterns(), |_| false, t0).hide);
        // Chrome's Hide, Zoom's hidden controls: no bar for a minute, the same meeting goes on.
        for s in 1..=60 {
            let step = w.look(&watching(MEETING), Some(&desk(false)), &patterns(), |_| false, t0 + Duration::from_secs(s));
            assert!(step.hide, "still off at {s} s");
            assert_eq!(step.seen.as_ref().map(|x| x.app), Some(Some(MeetingApp::Zoom)), "the status keeps the share");
        }
    }

    #[test]
    fn they_come_back_once_the_meeting_ended_and_no_bar_showed_for_a_moment() {
        let mut w = Watcher::default();
        let t0 = Instant::now();
        assert!(w.look(&watching(MEETING), Some(&desk(true)), &patterns(), |_| false, t0).hide);
        let at = |ms: u64| t0 + Duration::from_millis(ms);
        // The meeting ends with the share: off a little longer, in case detection missed a beat.
        assert!(w.look(&watching(None), Some(&desk(false)), &patterns(), |_| false, at(300)).hide);
        assert!(w.look(&watching(None), Some(&desk(false)), &patterns(), |_| false, at(2000)).hide, "the meeting is gone only 1.7 s");
        let back = w.look(&watching(None), Some(&desk(false)), &patterns(), |_| false, at(3400));
        assert!(!back.hide, "gone 3 s, no bar for 3 s over 3 reads");
        assert_eq!(back.seen, None);
        assert_eq!(back.next, SLOW_POLL);
    }

    #[test]
    fn without_a_meeting_the_bar_must_stay_away_for_several_reads() {
        let mut w = Watcher::default();
        let t0 = Instant::now();
        let at = |ms: u64| t0 + Duration::from_millis(ms);
        assert!(w.look(&watching(None), Some(&desk(true)), &patterns(), |_| false, t0).hide);
        assert!(w.look(&watching(None), Some(&desk(false)), &patterns(), |_| false, at(280)).hide, "one read without the bar is not the end");
        assert!(w.look(&watching(None), Some(&desk(true)), &patterns(), |_| false, at(560)).hide, "it was back: start again");
        assert!(w.look(&watching(None), Some(&desk(false)), &patterns(), |_| false, at(840)).hide);
        assert!(w.look(&watching(None), Some(&desk(false)), &patterns(), |_| false, at(2400)).hide, "two reads in 1.6 s");
        assert!(!w.look(&watching(None), Some(&desk(false)), &patterns(), |_| false, at(2680)).hide, "three reads over 1.8 s");
    }

    const MEET: Option<(u32, SourceApp)> = Some((900, SourceApp::GoogleMeet));

    /// A browser that shares the whole screen, as each system's loop follows it.
    #[derive(Default)]
    struct BrowserShare {
        mac: Watcher,
        windows: WinShare,
    }

    impl BrowserShare {
        /// One look on both: the browser's own bar shows or not, the meeting detected, the browser on the microphone.
        /// Whether the share goes on (a Mac's windows are off, Windows names it), the same on both.
        fn look(&mut self, bar: bool, meeting: Option<(u32, SourceApp)>, browser: Option<u32>, now: Instant) -> bool {
            let screen = |owner: &str, layer: i64| {
                let mut windows = vec![win(owner, "Claude - Google Chrome")];
                if bar {
                    windows.push(Listed { layer, ..win(owner, "meet.google.com is sharing your screen.") });
                }
                windows
            };
            (self.mac.latch.browser, self.windows.latch.browser) = (browser, browser);
            let off = self.mac.look(&watching(meeting), Some(&screen("Google Chrome", 3)), &patterns(), |_| false, now).hide;
            let named = self.windows.look(true, Some(&screen("chrome.exe", 0)), &patterns(), meeting, now).is_some();
            assert_eq!(off, named, "the same on a Mac and on Windows");
            off
        }
    }

    #[test]
    fn a_meeting_behind_another_page_goes_on_while_its_browser_uses_the_microphone() {
        let mut share = BrowserShare::default();
        let t0 = Instant::now();
        assert!(share.look(true, MEET, None, t0));
        // The bar hidden, then an AI page in front for a minute: no meeting is detected, its browser keeps the microphone.
        assert!(share.look(false, MEET, None, t0 + Duration::from_secs(1)));
        for s in 2..=60 {
            assert!(share.look(false, None, Some(900), t0 + Duration::from_secs(s)), "still off at {s} s");
        }
        // Both loops say the browser before their look.
        let code = include_str!("watch.rs");
        for (start, said, look) in [
            ("pub fn spawn_windows(", "share.latch.browser = state.detect.browser_on_mic();", "share.look("),
            ("pub fn spawn(", "net.watcher.latch.browser = state.detect.browser_on_mic();", "net.look("),
            // And the meeting, also a call page beside a never-record site.
            ("pub fn spawn_windows(", "let meeting = state.detect.meeting_for_share();", "share.look("),
            ("pub fn spawn(", "meeting: state.detect.meeting_for_share(),", "net.look("),
        ] {
            let body = &code[code.find(start).unwrap()..];
            let body = &body[..body.find("\n}\n").unwrap()];
            assert!(body.find(said).expect(start) < body.find(look).unwrap(), "{start}");
        }
    }

    #[test]
    fn a_share_that_begins_with_another_page_beside_the_meeting_lasts_as_long_as_that_meeting() {
        // The meeting is said by its browser then (`DetectState::meeting_for_share`), which is also the one on the microphone.
        let mut share = BrowserShare::default();
        let t0 = Instant::now();
        let at = |ms: u64| t0 + Duration::from_millis(ms);
        assert!(share.look(true, MEET, Some(900), t0));
        // "Hide" on the browser's bar, for a minute, also where the page of the call can't be named for a look.
        for (s, meeting) in (1..=60).zip([MEET, None].into_iter().cycle()) {
            assert!(share.look(false, meeting, Some(900), at(s * 1_000)), "still off at {s} s");
        }
        // It let the microphone go.
        assert!(share.look(false, None, None, at(61_000)) && share.look(false, None, None, at(63_900)), "gone only 2.9 s");
        assert!(!share.look(false, None, None, at(64_000)), "gone 3 s");
    }

    #[test]
    fn they_come_back_once_the_meeting_s_browser_let_the_microphone_go() {
        // Nothing on the microphone afterwards, or another browser: that one is not the meeting's.
        for after in [None, Some(500)] {
            let mut share = BrowserShare::default();
            let t0 = Instant::now();
            let at = |ms: u64| t0 + Duration::from_millis(ms);
            assert!(share.look(true, MEET, None, t0));
            assert!(share.look(false, None, Some(900), at(1000)));
            // Away for a moment only: its 3 s start again.
            assert!(share.look(false, None, after, at(2000)) && share.look(false, None, after, at(4000)));
            assert!(share.look(false, None, Some(900), at(5000)));
            assert!(share.look(false, None, after, at(6000)));
            assert!(share.look(false, None, after, at(8900)), "gone only 2.9 s");
            assert!(!share.look(false, None, after, at(9000)), "gone 3 s");
        }
    }

    #[test]
    fn a_share_seen_with_no_meeting_does_not_wait_for_a_browser_on_the_microphone() {
        // A page nobody knows, its browser on the microphone all along: over 1.5 s after its bar went.
        let mut share = BrowserShare::default();
        let t0 = Instant::now();
        let at = |ms: u64| t0 + Duration::from_millis(ms);
        assert!(share.look(true, None, Some(900), t0));
        assert!(share.look(false, None, Some(900), at(1000)) && share.look(false, None, Some(900), at(2000)));
        assert!(!share.look(false, None, Some(900), at(2500)), "three reads over 1.5 s");
    }

    #[test]
    fn a_failed_or_empty_read_never_brings_the_windows_back() {
        let mut w = Watcher::default();
        let t0 = Instant::now();
        assert!(w.look(&watching(None), Some(&desk(true)), &patterns(), |_| false, t0).hide);
        for s in 1..=30 {
            let now = t0 + Duration::from_secs(s);
            assert!(w.look(&watching(None), None, &patterns(), |_| false, now).hide, "the system did not answer at {s} s");
            assert!(w.look(&watching(None), Some(&[]), &patterns(), |_| false, now).hide, "an empty list is a failed read");
        }
        // And a failed read never takes them off either.
        let mut fresh = Watcher::default();
        assert!(!fresh.look(&watching(MEETING), None, &patterns(), |_| false, t0).hide);
    }

    #[test]
    fn the_person_can_ask_for_the_windows_but_a_bar_on_screen_takes_them_off_again() {
        let mut w = Watcher::default();
        let t0 = Instant::now();
        assert!(w.look(&watching(MEETING), Some(&desk(true)), &patterns(), |_| false, t0).hide);
        // Show EchoLedger windows after the share, the meeting still on.
        w.release();
        assert!(!w.look(&watching(MEETING), Some(&desk(false)), &patterns(), |_| false, t0 + Duration::from_secs(1)).hide);
        // Pressed while the bar is still there: off again at the next look.
        w.release();
        assert!(w.look(&watching(MEETING), Some(&desk(true)), &patterns(), |_| false, t0 + Duration::from_secs(2)).hide);
    }

    #[test]
    fn each_look_says_whether_the_sharing_bar_is_on_screen() {
        let mut w = Watcher::default();
        let t0 = Instant::now();
        let first = w.look(&watching(MEETING), Some(&desk(true)), &patterns(), |_| false, t0);
        assert!(first.hide && first.bar, "the bar is there: Show is not offered");
        // Zoom hides its controls while the share goes on: still off, but Show can bring them back now.
        let hidden_bar = w.look(&watching(MEETING), Some(&desk(false)), &patterns(), |_| false, t0 + Duration::from_secs(1));
        assert!(hidden_bar.hide && !hidden_bar.bar);
        // A read the system did not answer keeps what the last one saw.
        w.look(&watching(MEETING), Some(&desk(true)), &patterns(), |_| false, t0 + Duration::from_secs(2));
        assert!(w.look(&watching(MEETING), None, &patterns(), |_| false, t0 + Duration::from_secs(3)).bar);
        w.release();
        assert!(!w.look(&watching(MEETING), None, &patterns(), |_| false, t0 + Duration::from_secs(4)).bar);
    }

    #[test]
    fn turning_the_safety_net_off_or_losing_the_permission_lets_the_windows_back_and_clears_the_share() {
        let mut w = Watcher::default();
        let t0 = Instant::now();
        assert!(w.look(&watching(MEETING), Some(&desk(true)), &patterns(), |_| false, t0).hide);
        let off = w.look(&Situation { allowed: false, ..watching(MEETING) }, None, &patterns(), |_| false, t0);
        assert_eq!(off, Step { hide: false, bar: false, seen: None, unknown: Vec::new(), recheck: false, next: IDLE_POLL }, "no share stays in the status");
        assert!(!w.hidden());
        assert!(w.look(&watching(MEETING), Some(&desk(true)), &patterns(), |_| false, t0).hide);
        let no_permission = w.look(&Situation { permission: false, ..watching(MEETING) }, None, &patterns(), |_| false, t0);
        assert!(!no_permission.hide && no_permission.seen.is_none());
    }

    #[test]
    fn an_unknown_bar_is_reported_once_a_run() {
        let mut w = Watcher::default();
        let odd = vec![Listed { owner: "zoom.us".into(), title: "Screen sharing meeting controls".into(), layer: 25 }];
        let first = w.look(&watching(MEETING), Some(&odd), &patterns(), |_| false, Instant::now());
        assert_eq!(first.unknown, vec!["Sharing bar no pattern knows: app \"zoom.us\", title \"Screen sharing meeting controls\".".to_string()]);
        assert!(w.look(&watching(MEETING), Some(&odd), &patterns(), |_| false, Instant::now()).unknown.is_empty(), "not read back from the log each look");
    }

    /// What a read costs in the budget: far more than a Mac measured (0.1 to 0.3 ms for the numbers or a description
    /// of a few windows, 0.2 to 0.9 ms for the whole list, from the window server's answer to the last window turned
    /// into a [`Listed`]).
    const NUMBERS_READ: Duration = Duration::from_millis(10);
    const DESCRIBE_READ: Duration = Duration::from_millis(20);
    const LIST_READ: Duration = Duration::from_millis(40);
    /// What the loop reads before a look (the settings, the meeting, which windows are hidden).
    const BEFORE_LOOK: Duration = Duration::from_millis(10);
    /// What the loop does after a look, within the period: the status, sealing, the guided answers, the permission.
    const AFTER_LOOK: Duration = Duration::from_millis(60);
    /// The windows ordered out, posted to the main thread.
    const ORDER_OUT: Duration = Duration::from_millis(60);

    /// How a sharing bar comes on screen.
    #[derive(Clone, Copy, Debug, PartialEq, Eq)]
    enum Comes {
        /// A new window: Zoom's toolbar, the browsers' bars, Teams', Slack's, WhatsApp's.
        New,
        /// A new window as another closes, the count staying the same (the share's picker).
        AsPickerCloses,
        /// A floating window already on screen takes a bar's title.
        Retitled,
        /// A window of the meeting app at the normal layer floats up with a bar's title.
        FloatsUp,
    }

    /// A Mac's screen as the loop reads it: a meeting window and the Dock, a bar from `bar_from`, and a window that
    /// comes or goes at each of `churn` (a tooltip, a notification). Each read is made at `at` and moves it on by its
    /// cost when `costs`; the counts are what the window server was asked.
    struct Screen {
        at: Instant,
        costs: bool,
        bar_from: Option<Instant>,
        comes: Comes,
        churn: Vec<Instant>,
        numbers: u32,
        describes: u32,
        lists: u32,
    }

    impl Screen {
        fn new(at: Instant, costs: bool) -> Self {
            Self { at, costs, bar_from: None, comes: Comes::New, churn: Vec::new(), numbers: 0, describes: 0, lists: 0 }
        }

        fn bar(&self) -> bool {
            self.bar_from.is_some_and(|from| self.at >= from)
        }

        fn windows(&self) -> Vec<(u32, Listed)> {
            let zoom = |title: &str, layer| Listed { owner: "zoom.us".into(), title: title.into(), layer };
            let mut out = vec![(10, zoom("Zoom Meeting", 0)), (11, Listed { owner: "Dock".into(), title: String::new(), layer: 20 })];
            if self.churn.iter().filter(|c| **c <= self.at).count() % 2 == 1 {
                out.push((30, Listed { owner: "Finder".into(), title: "Tooltip".into(), layer: 3 }));
            }
            let bar = self.bar();
            match self.comes {
                Comes::New if bar => out.push((20, zoom_bar())),
                Comes::New => {}
                Comes::AsPickerCloses => out.push(if bar { (20, zoom_bar()) } else { (21, zoom("Select a window or an application", 3)) }),
                Comes::Retitled => out.push((21, if bar { zoom_bar() } else { zoom("Zoom", 25) })),
                Comes::FloatsUp => out.push((21, if bar { zoom_bar() } else { zoom("", 0) })),
            }
            out
        }

        fn spend(&mut self, cost: Duration) {
            if self.costs {
                self.at += cost;
            }
        }
    }

    impl WindowSystem for Screen {
        fn numbers(&mut self) -> Option<Vec<u32>> {
            let ids = self.windows().into_iter().map(|(n, _)| n).collect();
            self.numbers += 1;
            self.spend(NUMBERS_READ);
            Some(ids)
        }

        fn describe(&mut self, numbers: &[u32]) -> Option<Vec<(u32, Listed)>> {
            let described = self.windows().into_iter().filter(|(n, _)| numbers.contains(n)).collect();
            self.describes += 1;
            self.spend(DESCRIBE_READ);
            Some(described)
        }

        fn list(&mut self) -> Option<Listing> {
            let windows = self.windows();
            let listing = Listing { numbers: windows.iter().map(|(n, _)| *n).collect(), windows };
            self.lists += 1;
            self.spend(LIST_READ);
            Some(listing)
        }
    }

    /// The loop for `length` from where the screen is, as `spawn` runs it: what it reads before a look, the look, what
    /// it does after, then the rest of the period. Returns when the windows first had to leave, once that look's reads
    /// were done.
    fn run(net: &mut Net, screen: &mut Screen, situation: Situation, length: Duration) -> Option<Instant> {
        thread_local!(static PATTERNS: Patterns = patterns());
        let until = screen.at + length;
        let mut left = None;
        while screen.at < until {
            let started = screen.at;
            screen.spend(BEFORE_LOOK);
            let step = PATTERNS.with(|p| net.look(&situation, screen, p, |_| false, started));
            if step.hide && left.is_none() {
                left = Some(screen.at);
            }
            screen.spend(AFTER_LOOK);
            screen.at = screen.at.max(started + step.next);
        }
        left
    }

    /// What the window server is asked in one minute of a state, after 5 s to settle: (whole lists, numbers,
    /// descriptions).
    fn a_minute(situation: Situation, bar: bool, churn_every: Option<Duration>) -> (u32, u32, u32) {
        let t0 = Instant::now();
        let mut screen = Screen::new(t0, false);
        screen.bar_from = bar.then_some(t0);
        if let Some(every) = churn_every {
            screen.churn = (1..100).map(|k| t0 + every * k).collect();
        }
        let mut net = Net::default();
        run(&mut net, &mut screen, situation, Duration::from_secs(5));
        let settled = (screen.lists, screen.numbers, screen.describes);
        run(&mut net, &mut screen, situation, Duration::from_secs(60));
        (screen.lists - settled.0, screen.numbers - settled.1, screen.describes - settled.2)
    }

    #[test]
    fn the_window_server_is_asked_little_in_each_state() {
        let calm = a_minute(watching(MEETING), false, None);
        let busy = a_minute(watching(MEETING), false, Some(Duration::from_secs(5)));
        let share = a_minute(watching(MEETING), true, None);
        let alone = a_minute(watching(None), false, None);
        eprintln!("a minute (whole lists, numbers, descriptions): meeting {calm:?}, meeting with a window coming or going every 5 s {busy:?}, share {share:?}, no meeting {alone:?}");
        assert!(calm.0 <= 62, "a meeting: the whole list about once a second, not {} times a minute", calm.0);
        assert!(busy.0 <= 130, "a window coming or going every 5 s: {} whole lists", busy.0);
        assert!(share.0 <= 62 && share.1 == 0 && share.2 == 0, "the windows off for a share: only its end is looked for, once a second: {share:?}");
        assert!(alone.0 <= 62 && alone.1 == 0, "{alone:?}");
        // Never less than the safety net needs: the whole list once a second at least.
        for (lists, ..) in [calm, busy, share, alone] {
            assert!(lists >= 55, "{lists}");
        }
    }

    #[test]
    fn the_windows_leave_within_300_ms() {
        // A simulated meeting, the loop as it runs with reads far slower than a Mac's: a bar comes at each 5 ms of a 2 s
        // span (just after a look, just before one, just after a whole-list read, in the moment of fast looks after a
        // tooltip came) in each way a bar comes. The look that first sees it asks for the hide; the ordering out
        // (posted to the main thread) must fit in what is left of the budget.
        let mut worst = Duration::ZERO;
        for comes in [Comes::New, Comes::AsPickerCloses, Comes::Retitled, Comes::FloatsUp] {
            for tooltip in [false, true] {
                for offset in (0..2000).step_by(5) {
                    let t0 = Instant::now();
                    let mut screen = Screen::new(t0, true);
                    let appears = t0 + Duration::from_millis(3000 + offset);
                    (screen.bar_from, screen.comes) = (Some(appears), comes);
                    if tooltip {
                        screen.churn = vec![t0 + Duration::from_millis(3900)];
                    }
                    let left = run(&mut Net::default(), &mut screen, watching(MEETING), Duration::from_secs(6)).expect("seen");
                    let latency = left.duration_since(appears) + ORDER_OUT;
                    assert!(latency <= BUDGET, "{latency:?} for a bar coming {comes:?} at {offset} ms");
                    worst = worst.max(latency);
                }
            }
        }
        eprintln!("the windows left at most {worst:?} after a bar came");
        assert_eq!(BUDGET, Duration::from_millis(300));
    }

    #[test]
    fn a_new_meeting_new_guided_answers_or_new_patterns_read_the_whole_list() {
        let t0 = Instant::now();
        let mut screen = Screen::new(t0, false);
        let mut net = Net::default();
        run(&mut net, &mut screen, watching(MEETING), Duration::from_secs(3));
        let changed = [
            watching(Some((5151, SourceApp::MicrosoftTeams))),
            Situation { guided: 1, ..watching(MEETING) },
            Situation { patterns: 1, ..watching(MEETING) },
        ];
        for (k, situation) in changed.into_iter().enumerate() {
            // Just after a whole read, with the same windows on screen.
            screen.at += CALM_READ / 4;
            let now = screen.at;
            net.look(&watching(MEETING), &mut screen, &patterns(), |_| false, now);
            let lists = screen.lists;
            net.look(&situation, &mut screen, &patterns(), |_| false, now + POLL);
            assert_eq!(screen.lists, lists + 1, "change {k}: decided again from the whole list");
            net.look(&watching(MEETING), &mut screen, &patterns(), |_| false, now + POLL * 2);
            screen.at = now + POLL * 2;
        }
    }

    #[test]
    fn a_look_that_finds_the_same_windows_keeps_what_the_last_one_said() {
        // A tab shared from Chrome: no hide, but the status says so, look after look, and nothing is read twice.
        struct Tab(u32, u32, u32);
        fn bar() -> (u32, Listed) {
            (20, Listed { owner: "Google Chrome".into(), title: "meet.google.com is sharing a tab".into(), layer: 3 })
        }
        impl WindowSystem for Tab {
            fn numbers(&mut self) -> Option<Vec<u32>> {
                self.0 += 1;
                Some(vec![10, 20])
            }
            fn describe(&mut self, numbers: &[u32]) -> Option<Vec<(u32, Listed)>> {
                self.2 += 1;
                assert_eq!(numbers, [20], "only the windows that could be a bar");
                Some(vec![bar()])
            }
            fn list(&mut self) -> Option<Listing> {
                self.1 += 1;
                Some(Listing { windows: vec![bar(), (10, Listed { owner: "Notes".into(), title: String::new(), layer: 0 })], numbers: vec![20, 10] })
            }
        }
        let mut net = Net::default();
        let mut tab = Tab(0, 0, 0);
        let t0 = Instant::now();
        let first = net.look(&watching(MEETING), &mut tab, &patterns(), |_| false, t0);
        assert!(!first.hide && first.seen.as_ref().is_some_and(|s| s.mode == Mode::Tab));
        for k in 1..7 {
            let step = net.look(&watching(MEETING), &mut tab, &patterns(), |_| false, t0 + POLL * k);
            assert_eq!(step, Step { unknown: Vec::new(), ..first.clone() }, "look {k}");
        }
        assert_eq!((tab.0, tab.1, tab.2), (6, 1, 6), "the numbers and the bar's window six times, in any order the same: the whole list once");
    }

    #[test]
    fn show_echoledger_windows_reads_the_whole_list_at_the_next_look() {
        let t0 = Instant::now();
        let mut screen = Screen::new(t0, false);
        screen.bar_from = Some(t0);
        let mut net = Net::default();
        assert!(run(&mut net, &mut screen, watching(MEETING), Duration::from_secs(3)).is_some());
        net.release();
        let lists = screen.lists;
        let now = screen.at;
        assert!(net.look(&watching(MEETING), &mut screen, &patterns(), |_| false, now).hide, "the bar is still there: off again at once");
        assert_eq!(screen.lists, lists + 1);
    }

    #[test]
    fn a_run_of_failed_reads_asks_for_the_permission_once() {
        let mut w = Watcher::default();
        let t0 = Instant::now();
        let look = |w: &mut Watcher, read: Option<&[Listed]>| w.look(&watching(MEETING), read, &patterns(), |_| false, t0).recheck;
        assert!(!look(&mut w, Some(&desk(false))));
        assert!(look(&mut w, None), "the first read that failed");
        for _ in 0..20 {
            assert!(!look(&mut w, None) && !look(&mut w, Some(&[])), "not again while they keep failing");
        }
        assert!(!look(&mut w, Some(&desk(false))));
        assert!(look(&mut w, Some(&[])), "a new run");
    }

    #[test]
    fn a_failed_whole_list_or_description_is_read_again_at_the_next_look() {
        struct Failing(u32);
        impl WindowSystem for Failing {
            fn numbers(&mut self) -> Option<Vec<u32>> {
                Some(vec![1])
            }
            fn describe(&mut self, _: &[u32]) -> Option<Vec<(u32, Listed)>> {
                None
            }
            fn list(&mut self) -> Option<Listing> {
                self.0 += 1;
                None
            }
        }
        let mut net = Net::default();
        let mut failing = Failing(0);
        let t0 = Instant::now();
        for k in 0..5 {
            net.look(&watching(MEETING), &mut failing, &patterns(), |_| false, t0 + POLL * k);
        }
        assert_eq!(failing.0, 5, "a bar is never missed for a read that failed");
        // The whole list works, the description of the bar's windows does not: the whole list again.
        let t0 = Instant::now();
        let mut screen = Screen::new(t0, false);
        screen.comes = Comes::Retitled;
        let mut net = Net::default();
        run(&mut net, &mut screen, watching(MEETING), Duration::from_secs(2));
        struct NoDescription<'a>(&'a mut Screen);
        impl WindowSystem for NoDescription<'_> {
            fn numbers(&mut self) -> Option<Vec<u32>> {
                self.0.numbers()
            }
            fn describe(&mut self, _: &[u32]) -> Option<Vec<(u32, Listed)>> {
                None
            }
            fn list(&mut self) -> Option<Listing> {
                self.0.list()
            }
        }
        let lists = screen.lists;
        let now = screen.at + POLL;
        net.look(&watching(MEETING), &mut NoDescription(&mut screen), &patterns(), |_| false, now);
        assert_eq!(screen.lists, lists + 1);
    }

    #[test]
    fn the_guided_results_are_read_after_a_look_twice_a_minute_or_after_an_answer() {
        let mut c = Confirmed::default();
        let reads = std::cell::Cell::new(0);
        let read = || {
            reads.set(reads.get() + 1);
            BTreeMap::from([(MeetingApp::Zoom, true)])
        };
        let t0 = Instant::now();
        assert!(c.refresh(t0, 0, read));
        assert!(c.get(MeetingApp::Zoom) && !c.get(MeetingApp::Teams));
        assert!(!c.refresh(t0 + Duration::from_secs(5), 0, read));
        assert_eq!((reads.get(), c.reads()), (1, 1), "no share-check.json or Info.plist per look");
        c.refresh(t0 + Duration::from_secs(6), 1, read);
        assert_eq!((reads.get(), c.reads()), (2, 2), "a new answer is read at once");
        c.refresh(t0 + Duration::from_secs(6) + CONFIRMED_TTL, 1, read);
        assert_eq!(reads.get(), 3);
        // The loop: a look only looks them up; the reads, the sealing and the permission come after the windows left.
        let watch = include_str!("watch.rs");
        let body = &watch[watch.find("            loop {\n                // Only the reads").unwrap()..];
        let look = body.find("let step = net.look(").unwrap();
        assert!(body[look..].starts_with("let step = net.look(&situation, &mut windows, &patterns.0, |a| confirmed.get(a), started);"));
        let hide = body.find("super::set_hidden(&app, super::HideReason::Share, step.hide)").unwrap();
        for after in ["confirmed.refresh(", "super::seal_others(&app)", "screen_allowed_unless_busy()", "super::bars::current("] {
            assert!(body.find(after).unwrap() > hide, "{after} after the windows left");
        }
        assert!(body.contains("std::thread::sleep(step.next.saturating_sub(started.elapsed()));"));
    }
}
