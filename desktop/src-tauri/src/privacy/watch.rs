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
//! EchoLedger windows"; a bar still on screen takes them off again at the next look).
//!
//! It looks every 140 ms only while a meeting is detected, once a second otherwise, and every few seconds without the
//! Screen Recording permission (the privacy page says it can't work then). A look in a meeting reads only the on-screen
//! windows' numbers, about a fifth of the window server's time a whole list takes and no titles; the whole list is read
//! when they changed (a bar is a new window), at each look for a moment after, and about once a second in any case
//! ([`Pace`]). While the windows are off for a share only its end is looked for, once a second. The setting Off, "I
//! share one window or a tab", the tray's demo and the guided test turn it off. Public APIs only; EchoLedger stays in
//! every window list.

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
            Some(m) if meeting == Some(m) => {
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
/// (they are a second apart); in a meeting the on-screen windows' numbers at each look, the whole list when they
/// changed, at each look for [`BURST`] after, and about once a [`CALM_READ`] in any case.
#[derive(Debug, Default)]
pub struct Pace {
    /// When the whole list was last read; none: at the next look.
    listed_at: Option<Instant>,
    /// The on-screen windows' numbers, as last read, in order.
    numbers: Option<Vec<u32>>,
    /// The whole list is read at each look until then: a window came or went.
    fast_until: Option<Instant>,
}

impl Pace {
    /// Whether this look reads the whole list.
    pub fn list_due(&self, s: &Situation, hidden: bool, now: Instant) -> bool {
        hidden
            || s.meeting.is_none()
            || self.fast_until.is_some_and(|until| now < until)
            || self.listed_at.is_none_or(|at| now.saturating_duration_since(at) + POLL / 2 >= CALM_READ)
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

    /// The whole list was read, with its windows' numbers when the system answered; a read that failed is made again
    /// at the next look.
    pub fn listed(&mut self, numbers: Option<Vec<u32>>, now: Instant) {
        match numbers.filter(|n| !n.is_empty()) {
            Some(numbers) => {
                self.saw(numbers, now);
                self.listed_at = Some(now);
            }
            None => (self.listed_at, self.numbers) = (None, None),
        }
    }

    /// The whole list at the next look ("Show EchoLedger windows" was chosen).
    pub fn wake(&mut self) {
        self.listed_at = None;
    }
}

/// One read of the whole window list: the windows other than EchoLedger's, and every on-screen window's number.
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct Listing {
    pub windows: Vec<Listed>,
    pub numbers: Vec<u32>,
}

/// The window system as the safety net reads it: the Mac's window server, or a stand-in in tests.
pub trait WindowSystem {
    /// The on-screen windows' numbers, nothing else; none when the system did not answer.
    fn numbers(&mut self) -> Option<Vec<u32>>;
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
        // The numbers alone; when they did not come, the whole list is read.
        if !self.pace.list_due(s, self.watcher.hidden(), now) && windows.numbers().filter(|n| !n.is_empty()).is_some_and(|n| !self.pace.saw(n, now)) {
            return self.watcher.unchanged(s);
        }
        let (read, numbers) = windows.list().map(|l| (l.windows, l.numbers)).unzip();
        self.pace.listed(numbers, now);
        self.watcher.look(s, read.as_deref(), patterns, confirmed, now)
    }
}

/// The apps the guided test confirmed hidden for their installed version on this macOS version, read at most once a
/// [`CONFIRMED_TTL`] or after a new answer (`generation`), never per look.
#[derive(Debug, Default)]
pub struct Confirmed {
    read: Option<(Instant, u64)>,
    apps: BTreeMap<MeetingApp, bool>,
}

impl Confirmed {
    pub fn get(&mut self, app: MeetingApp, now: Instant, generation: u64, read: impl FnOnce() -> BTreeMap<MeetingApp, bool>) -> bool {
        let fresh = self.read.is_some_and(|(at, g)| g == generation && now.saturating_duration_since(at) < CONFIRMED_TTL);
        if !fresh {
            self.apps = read();
            self.read = Some((now, generation));
        }
        self.apps.get(&app).copied().unwrap_or(false)
    }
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

/// The window list now (macOS): every on-screen window's number, and the owner, layer and (for a floating window, the
/// only kind a bar can be) title of each that is not EchoLedger's; none when the system did not answer.
#[cfg(target_os = "macos")]
pub fn window_list() -> Option<Listing> {
    use objc2_core_foundation::{CFDictionary, CFNumber, CFString, CFType};
    use objc2_core_graphics::{CGWindowListCopyWindowInfo, kCGWindowLayer, kCGWindowName, kCGWindowNumber, kCGWindowOwnerName, kCGWindowOwnerPID};

    let own = std::process::id() as i64;
    let list = CGWindowListCopyWindowInfo(on_screen(), 0)?;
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
        out.numbers.push(number(number_key) as u32);
        if number(pid_key) == own {
            continue;
        }
        let layer = number(layer_key);
        // A window at the normal layer is never a bar (`bars::can_be_bar`): its title, the person's page, chat or
        // document, is not read.
        let title = if super::bars::can_be_bar("macos", layer) { text(name_key) } else { String::new() };
        out.windows.push(Listed { owner: text(owner_key), title, layer });
    }
    Some(out)
}

/// The Mac's window server.
#[cfg(target_os = "macos")]
struct MacWindows;

#[cfg(target_os = "macos")]
impl WindowSystem for MacWindows {
    fn numbers(&mut self) -> Option<Vec<u32>> {
        window_numbers()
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
            let mut patterns = super::bars::current(&state.data_dir);
            let mut patterns_at = Instant::now();
            let mut sealed_at = Instant::now();
            let mut net = Net::default();
            let mut windows = MacWindows;
            let mut confirmed = Confirmed::default();
            let mut points = super::Points::default();
            loop {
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
                if now.saturating_duration_since(patterns_at) >= PATTERNS_EVERY {
                    patterns = super::bars::current(&state.data_dir);
                    patterns_at = now;
                }
                let one_window = state.settings_with(|s| s.share_one_window);
                let guided = app.get_webview_window(super::GUIDED_CARD).is_some();
                let situation = Situation {
                    allowed: allowed(&super::choice_now(&app), one_window, guided),
                    // Kept for the whole app: macOS is asked at most every few seconds.
                    permission: crate::screens::platform::macos::permission(),
                    meeting: state.detect.meeting().map(|m| (m.root_pid, m.app)),
                };
                if privacy.take_share_release() {
                    net.release();
                }
                let generation = privacy.guided_generation();
                let step = net.look(&situation, &mut windows, &patterns, |a| {
                    confirmed.get(a, now, generation, || {
                        let store = super::check::Store::load(&state.data_dir);
                        let os = super::check::os_version();
                        MeetingApp::ALL.into_iter().map(|m| (m, super::apps::confirmed_hidden(m, super::apps::version(m).as_deref(), &os, &store.guided))).collect()
                    })
                }, now);
                if step.recheck {
                    crate::permissions::macos::screen_ask_sooner();
                }
                for line in &step.unknown {
                    if !super::diag::has(&state.data_dir, line) {
                        super::diag::log(&state.data_dir, line);
                    }
                }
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
                std::thread::sleep(step.next);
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
        Situation { allowed: true, permission: true, meeting }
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
        let choice = |hiding, demo, shown: bool, main_hidden| super::super::Choice { hiding, demo, main_hidden, show_card: shown, show_captions: shown };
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

    /// What a read costs in the budget: far more than a Mac measured (0.1 to 0.3 ms for the numbers, 0.2 to 0.9 ms for
    /// the whole list, from the window server's answer to the last window turned into a [`Listed`]).
    const NUMBERS_READ: Duration = Duration::from_millis(10);
    const LIST_READ: Duration = Duration::from_millis(40);
    /// The windows ordered out, posted to the main thread.
    const ORDER_OUT: Duration = Duration::from_millis(60);

    /// How a sharing bar comes on screen.
    #[derive(Clone, Copy, Debug, PartialEq, Eq)]
    enum Comes {
        /// A new window: Zoom's toolbar, the browsers' bars, Teams', Slack's, WhatsApp's.
        New,
        /// A new window as another closes, the count staying the same (the share's picker).
        AsPickerCloses,
        /// A window already on screen takes a bar's title.
        Retitled,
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
        lists: u32,
    }

    impl Screen {
        fn new(at: Instant, costs: bool) -> Self {
            Self { at, costs, bar_from: None, comes: Comes::New, churn: Vec::new(), numbers: 0, lists: 0 }
        }

        fn bar(&self) -> bool {
            self.bar_from.is_some_and(|from| self.at >= from)
        }

        fn ids(&self) -> Vec<u32> {
            let mut ids = vec![10, 11];
            if self.churn.iter().filter(|c| **c <= self.at).count() % 2 == 1 {
                ids.push(30);
            }
            match (self.comes, self.bar()) {
                (Comes::New | Comes::AsPickerCloses, true) => ids.push(20),
                (Comes::AsPickerCloses, false) | (Comes::Retitled, _) => ids.push(21),
                (Comes::New, false) => {}
            }
            ids
        }

        fn spend(&mut self, cost: Duration) {
            if self.costs {
                self.at += cost;
            }
        }
    }

    impl WindowSystem for Screen {
        fn numbers(&mut self) -> Option<Vec<u32>> {
            let ids = self.ids();
            self.numbers += 1;
            self.spend(NUMBERS_READ);
            Some(ids)
        }

        fn list(&mut self) -> Option<Listing> {
            let listing = Listing { windows: desk(self.bar()), numbers: self.ids() };
            self.lists += 1;
            self.spend(LIST_READ);
            Some(listing)
        }
    }

    /// The loop for `length` from where the screen is: a look, then the wait it asks for. Returns when the windows first
    /// had to leave, once that look's reads were done.
    fn run(net: &mut Net, screen: &mut Screen, situation: Situation, length: Duration) -> Option<Instant> {
        thread_local!(static PATTERNS: Patterns = patterns());
        let until = screen.at + length;
        let mut left = None;
        while screen.at < until {
            let now = screen.at;
            let step = PATTERNS.with(|p| net.look(&situation, screen, p, |_| false, now));
            if step.hide && left.is_none() {
                left = Some(screen.at);
            }
            screen.at += step.next;
        }
        left
    }

    /// What the window server is asked in one minute of a state, after 5 s to settle: (whole lists, numbers).
    fn a_minute(situation: Situation, bar: bool, churn_every: Option<Duration>) -> (u32, u32) {
        let t0 = Instant::now();
        let mut screen = Screen::new(t0, false);
        screen.bar_from = bar.then_some(t0);
        if let Some(every) = churn_every {
            screen.churn = (1..100).map(|k| t0 + every * k).collect();
        }
        let mut net = Net::default();
        run(&mut net, &mut screen, situation, Duration::from_secs(5));
        let settled = (screen.lists, screen.numbers);
        run(&mut net, &mut screen, situation, Duration::from_secs(60));
        (screen.lists - settled.0, screen.numbers - settled.1)
    }

    #[test]
    fn the_window_server_is_asked_little_in_each_state() {
        let calm = a_minute(watching(MEETING), false, None);
        let busy = a_minute(watching(MEETING), false, Some(Duration::from_secs(5)));
        let share = a_minute(watching(MEETING), true, None);
        let alone = a_minute(watching(None), false, None);
        eprintln!("a minute (whole lists, numbers): meeting {calm:?}, meeting with a window coming or going every 5 s {busy:?}, share {share:?}, no meeting {alone:?}");
        assert!(calm.0 <= 62, "a meeting: the whole list about once a second, not {} times a minute", calm.0);
        assert!(busy.0 <= 130, "a window coming or going every 5 s: {} whole lists", busy.0);
        assert!(share.0 <= 62 && share.1 == 0, "the windows off for a share: only its end is looked for, once a second: {share:?}");
        assert!(alone.0 <= 62 && alone.1 == 0, "{alone:?}");
        // Never less than the safety net needs: the whole list once a second at least.
        for (lists, _) in [calm, busy, share, alone] {
            assert!(lists >= 55, "{lists}");
        }
    }

    #[test]
    fn the_windows_leave_within_300_ms() {
        // A simulated meeting, the loop as it runs with reads far slower than a Mac's: a bar comes at each 5 ms of a 2 s
        // span (just after a look, just before one, just after a whole-list read, in the moment of fast looks after a
        // tooltip came), as a new window or as the share's picker closes. The look that first sees it asks for the hide;
        // the ordering out (posted to the main thread) must fit in what is left of the budget.
        let mut worst = Duration::ZERO;
        for comes in [Comes::New, Comes::AsPickerCloses] {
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
    fn a_window_that_takes_a_bars_title_is_seen_within_about_a_second() {
        // No bar known works this way; the whole list read about once a second still catches it.
        for offset in (0..2000).step_by(5) {
            let t0 = Instant::now();
            let mut screen = Screen::new(t0, true);
            let appears = t0 + Duration::from_millis(3000 + offset);
            (screen.bar_from, screen.comes) = (Some(appears), Comes::Retitled);
            let left = run(&mut Net::default(), &mut screen, watching(MEETING), Duration::from_secs(6)).expect("seen");
            let latency = left.duration_since(appears) + ORDER_OUT;
            assert!(latency <= CALM_READ + POLL + Duration::from_millis(100) + ORDER_OUT, "{latency:?} at {offset} ms");
        }
    }

    #[test]
    fn a_look_that_finds_the_same_windows_keeps_what_the_last_one_said() {
        // A tab shared from Chrome: no hide, but the status says so, look after look, and nothing is read twice.
        struct Tab(u32, u32);
        impl WindowSystem for Tab {
            fn numbers(&mut self) -> Option<Vec<u32>> {
                self.0 += 1;
                Some(vec![10, 20])
            }
            fn list(&mut self) -> Option<Listing> {
                self.1 += 1;
                let bar = Listed { owner: "Google Chrome".into(), title: "meet.google.com is sharing a tab".into(), layer: 3 };
                Some(Listing { windows: vec![bar], numbers: vec![20, 10] })
            }
        }
        let mut net = Net::default();
        let mut tab = Tab(0, 0);
        let t0 = Instant::now();
        let first = net.look(&watching(MEETING), &mut tab, &patterns(), |_| false, t0);
        assert!(!first.hide && first.seen.as_ref().is_some_and(|s| s.mode == Mode::Tab));
        for k in 1..7 {
            let step = net.look(&watching(MEETING), &mut tab, &patterns(), |_| false, t0 + POLL * k);
            assert_eq!(step, Step { unknown: Vec::new(), ..first.clone() }, "look {k}");
        }
        assert_eq!((tab.0, tab.1), (6, 1), "the numbers six times, in any order the same: the whole list once");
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
    fn a_failed_whole_list_is_read_again_at_the_next_look() {
        struct Failing(u32);
        impl WindowSystem for Failing {
            fn numbers(&mut self) -> Option<Vec<u32>> {
                Some(vec![1])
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
    }

    #[test]
    fn the_guided_results_are_read_twice_a_minute_or_after_an_answer() {
        let mut c = Confirmed::default();
        let reads = std::cell::Cell::new(0);
        let read = || {
            reads.set(reads.get() + 1);
            BTreeMap::from([(MeetingApp::Zoom, true)])
        };
        let t0 = Instant::now();
        assert!(c.get(MeetingApp::Zoom, t0, 0, read));
        assert!(!c.get(MeetingApp::Teams, t0 + Duration::from_secs(5), 0, read));
        assert_eq!(reads.get(), 1, "no share-check.json or Info.plist per look");
        c.get(MeetingApp::Zoom, t0 + Duration::from_secs(6), 1, read);
        assert_eq!(reads.get(), 2, "a new answer is read at once");
        c.get(MeetingApp::Zoom, t0 + Duration::from_secs(6) + CONFIRMED_TTL, 1, read);
        assert_eq!(reads.get(), 3);
    }
}
