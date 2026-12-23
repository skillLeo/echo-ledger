//! Settings → Help & diagnostics → Run Windows check: the Mac check's Windows side (mac_check.rs), with the same results,
//! report, Copy report and Send to my admin. One check per thing Windows can get wrong, each ending as ok, limited, off
//! or failed with a plain sentence and, where Windows Settings has a page for it, a button there.
//!
//! The checks run one at a time ([`run_all`]). Everything that touches the system is behind [`WinProbe`], so tests run
//! on fakes. The report holds no names, no paths with a user name and no account (`mac_check::scrub`).

use crate::audio::platform::supports_process_loopback;
use crate::detect::classify::{classify_windows, is_browser_image};
use crate::mac_check::{CheckFix, CheckItem, CheckProgress, CheckState, FrameProblem, MICROPHONE_TEST_SECONDS, TONE_TEST_SECONDS, item, item_said, tone_heard};
use crate::permissions::Access;
use crate::privacy::win::EXCLUDE_BUILD;
use crate::sentence::Sentence;

#[cfg(windows)]
pub mod native;

/// Windows 11 starts at build 22000.
pub const WINDOWS_11_FROM: u32 = 22_000;

/// A meeting app as Windows knows it: its program file, and its Store package family when it comes from the Store.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct WinApp {
    pub name: &'static str,
    pub image: &'static str,
    pub package: Option<&'static str>,
}

/// The meeting apps a person is most likely to use on Windows.
pub const MEETING_APPS: [WinApp; 6] = [
    WinApp { name: "Zoom", image: "zoom.exe", package: None },
    WinApp { name: "Teams", image: "ms-teams.exe", package: Some("MSTeams_8wekyb3d8bbwe") },
    WinApp { name: "WhatsApp", image: "whatsapp.exe", package: Some("5319275A.WhatsAppDesktop_cv1g1gvanyjgm") },
    WinApp { name: "Chrome", image: "chrome.exe", package: None },
    WinApp { name: "Edge", image: "msedge.exe", package: None },
    WinApp { name: "Firefox", image: "firefox.exe", package: None },
];

/// The auto-mode detector knows this app: as a call app, or as a browser whose tab it can read.
pub fn known_to_detector(app: &WinApp) -> bool {
    classify_windows(app.image, app.package).is_some() || is_browser_image(app.image)
}

pub const OPEN_SETTINGS: &str = "Open Settings";

/// A button to a Windows Settings page (`privacy_settings_url`).
pub fn fix(settings: &'static str) -> Option<CheckFix> {
    Some(CheckFix { label: OPEN_SETTINGS, settings, reopen: false })
}

/// "Windows 11, build 26100": the name and the build as one value, so a right-to-left window keeps their order.
pub fn windows_named(build: u32) -> String {
    let major = if build >= WINDOWS_11_FROM { 11 } else { 10 };
    format!("Windows {major}, build {build}")
}

/// A registry text value as `RegGetValueW` left it in `buffer`, `size` being the bytes it reported. The size is capped
/// at the buffer, since a value that did not fit reports the bytes it needs, and the closing NUL goes.
pub fn registry_string(buffer: &[u16], size: u32) -> String {
    let filled = &buffer[..(size as usize / 2).min(buffer.len())];
    let end = filled.iter().position(|&unit| unit == 0).unwrap_or(filled.len());
    String::from_utf16_lossy(&filled[..end]).trim().to_string()
}

pub fn check_version(build: Option<u32>) -> CheckItem {
    const KEY: &str = "windows_version";
    const TITLE: &str = "Windows version";
    let Some(build) = build else {
        return item(KEY, TITLE, CheckState::Limited, "Windows did not say which version this is.", None);
    };
    let line = if supports_process_loopback(build) {
        ":version: the other side of a call is recorded without EchoLedger's own sounds."
    } else {
        ":version: this Windows records all sound playing on this computer, not just the call."
    };
    item_said(KEY, TITLE, CheckState::Ok, Sentence::new(line).text("version", windows_named(build)), None)
}

pub fn check_microphone_permission(access: Access) -> CheckItem {
    const KEY: &str = "microphone_permission";
    const TITLE: &str = "Microphone permission";
    match access {
        Access::Allowed => item(KEY, TITLE, CheckState::Ok, "Allowed.", None),
        Access::Denied => item(KEY, TITLE, CheckState::Off, "Off. Without it a recording has the other side of the call, not your voice.", fix("microphone")),
        Access::Unknown | Access::Reopen => {
            item(KEY, TITLE, CheckState::Limited, "Windows does not say. Check Settings → Privacy & security → Microphone.", fix("microphone"))
        }
    }
}

/// The Mac check's microphone test, its buttons opening Windows Settings.
pub fn check_microphone_test(access: Access, heard: impl FnOnce() -> Result<f32, String>) -> CheckItem {
    let mut item = crate::mac_check::check_microphone_test(access, heard);
    if let Some(fix) = item.fix.as_mut() {
        fix.label = OPEN_SETTINGS;
    }
    item
}

/// What this computer recorded of its own speakers while the test tone played.
pub fn check_tone_test(captured: impl FnOnce() -> Result<Vec<f32>, String>) -> CheckItem {
    const KEY: &str = "system_audio_test";
    const TITLE: &str = "System audio test";
    match captured() {
        Ok(samples) if tone_heard(&samples) => item(KEY, TITLE, CheckState::Ok, "EchoLedger heard the test tone this computer played.", None),
        Ok(_) => item(
            KEY,
            TITLE,
            CheckState::Failed,
            "The test tone played, but EchoLedger did not hear it, so the other side of a call may be missing. Check that the sound is on and not muted.",
            fix("sound"),
        ),
        Err(e) => item_said(KEY, TITLE, CheckState::Failed, Sentence::new("This computer's sound could not be recorded: :error").text("error", e), fix("sound")),
    }
}

pub fn check_meeting_apps(installed: impl Fn(&WinApp) -> bool) -> CheckItem {
    const KEY: &str = "meeting_apps";
    const TITLE: &str = "Meeting apps";
    let (mut here, mut not_here, mut unknown) = (Vec::new(), Vec::new(), Vec::new());
    for app in &MEETING_APPS {
        if !known_to_detector(app) {
            unknown.push(app.name);
        }
        if installed(app) { here.push(app.name) } else { not_here.push(app.name) }
    }
    if !unknown.is_empty() {
        return item_said(KEY, TITLE, CheckState::Failed, Sentence::new("EchoLedger does not recognise :apps.").list("apps", unknown), None);
    }
    let found = Sentence::new("Installed: :installed. Not installed: :missing. EchoLedger recognises all of them.").list("installed", here).list("missing", not_here);
    item_said(KEY, TITLE, CheckState::Ok, found, None)
}

/// One of EchoLedger's floating windows as Windows sees it.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct WinWindow {
    pub label: &'static str,
    pub exists: bool,
    pub visible: bool,
    pub on_screen: bool,
    /// `WS_EX_TOPMOST`: above other windows, a full-screen meeting's too.
    pub topmost: bool,
    /// `WS_EX_NOACTIVATE`: a click on it leaves the meeting in front.
    pub no_activate: bool,
    /// Its display affinity read back: left out of screen captures; none when Windows did not say.
    pub hidden_from_capture: Option<bool>,
    /// The capture policy leaves it out of screen shares now (`privacy::wanted_for`).
    pub wanted_hidden: bool,
}

impl WinWindow {
    /// A window that could not be opened or read.
    pub fn missing(label: &'static str) -> Self {
        Self { label, exists: false, visible: false, on_screen: false, topmost: false, no_activate: false, hidden_from_capture: None, wanted_hidden: false }
    }
}

/// Everything the check asks of Windows. The tests answer with fakes, so they never reach a real microphone, speaker,
/// window or capture.
pub trait WinProbe {
    /// The build number (19045, 26100…).
    fn build(&self) -> Option<u32>;
    /// The microphone switches in Settings → Privacy & security → Microphone.
    fn microphone(&self) -> Access;
    /// Listens to the microphone and returns the loudest 100 ms (RMS, 0-1). `stop` ends it early (a recording started).
    fn listen_to_microphone(&self, seconds: u32, stop: &dyn Fn() -> bool) -> Result<f32, String>;
    /// Records this computer's speakers while the soft tone plays and returns it (16 kHz mono). `stop` ends it and the
    /// tone early: a recording that starts now must not get the tone in it.
    fn record_while_tone_plays(&self, seconds: u32, stop: &dyn Fn() -> bool) -> Result<Vec<f32>, String>;
    fn is_installed(&self, app: &WinApp) -> bool;
    /// Opens the captions and the recording controls (their content stays hidden) and says how they stand, their
    /// capture flags too.
    fn overlay_windows(&self) -> Vec<WinWindow>;
    /// Takes one frame of the screen and throws it away.
    fn capture_one_frame(&self) -> Result<(), FrameProblem>;
}

fn who(label: &str) -> &'static str {
    if label == crate::overlay::PILL { "The recording controls" } else { "The captions" }
}

pub fn check_overlay_windows(windows: &[WinWindow]) -> CheckItem {
    const KEY: &str = "overlay_windows";
    const TITLE: &str = "Captions and recording controls on screen";
    if windows.is_empty() {
        return item(KEY, TITLE, CheckState::Failed, "The captions and the recording controls could not be opened.", None);
    }
    for window in windows {
        let who = who(window.label);
        let problem = if !window.exists {
            Some(format!("{who} could not be opened."))
        } else if !window.visible {
            Some(format!("{who} did not show."))
        } else if !window.on_screen {
            Some(format!("{who} are off screen."))
        } else if !window.topmost {
            Some(format!("{who} are not above other windows."))
        } else if !window.no_activate {
            Some(format!("{who} may bring EchoLedger to the front when clicked."))
        } else {
            None
        };
        if let Some(problem) = problem {
            return item(KEY, TITLE, CheckState::Failed, problem, None);
        }
    }
    item(KEY, TITLE, CheckState::Ok, "The captions and the recording controls are on screen and above other windows, full-screen meetings too.", None)
}

/// The captions and the recording controls are in screen shares or out of them as the settings say (the capture
/// policy), read back from Windows window by window.
pub fn check_share_flag(build: Option<u32>, windows: &[WinWindow]) -> CheckItem {
    const KEY: &str = "share_flag";
    const TITLE: &str = "Captions and recording controls in screen shares";
    let open: Vec<&WinWindow> = windows.iter().filter(|w| w.exists).collect();
    if open.is_empty() {
        return item(KEY, TITLE, CheckState::Failed, "The captions and the recording controls could not be opened.", None);
    }
    if build.is_some_and(|b| b < EXCLUDE_BUILD) && open.iter().any(|w| w.wanted_hidden) {
        return item(KEY, TITLE, CheckState::Limited, "This Windows cannot leave windows out of screen shares: that needs Windows 10 version 2004 or newer.", fix("software_update"));
    }
    for window in &open {
        let who = who(window.label);
        match (window.wanted_hidden, window.hidden_from_capture) {
            (true, Some(false)) => return item(KEY, TITLE, CheckState::Failed, format!("{who} are in screen shares, though your settings hide them."), None),
            (false, Some(true)) => return item(KEY, TITLE, CheckState::Failed, format!("{who} are left out of screen shares, though your settings show them."), None),
            _ => {}
        }
    }
    if open.iter().any(|w| w.hidden_from_capture.is_none()) {
        return item(KEY, TITLE, CheckState::Limited, "Windows did not say whether they are in screen shares.", None);
    }
    item(KEY, TITLE, CheckState::Ok, "In screen shares or out of them, as your settings say.", None)
}

pub fn check_screen_capture(frame: impl FnOnce() -> Result<(), FrameProblem>) -> CheckItem {
    const KEY: &str = "screen_capture_test";
    const TITLE: &str = "Screen moment test";
    match frame() {
        Ok(()) => item(KEY, TITLE, CheckState::Ok, "One frame captured and thrown away. Nothing was stored.", None),
        Err(FrameProblem::Permission) => item(KEY, TITLE, CheckState::Off, "Windows did not let EchoLedger capture the screen. Recordings keep their sound without screen moments.", None),
        Err(FrameProblem::Other(e)) => item_said(KEY, TITLE, CheckState::Failed, Sentence::new("No frame came back: :error").text("error", e), None),
    }
}

/// Why the check does not run now; none when it may.
pub fn refusal(recording: bool, dictating: bool, test_running: bool) -> Option<&'static str> {
    if recording || dictating {
        Some("Finish the current recording to run the Windows check.")
    } else if test_running {
        Some(crate::mac_check::TEST_RUNNING)
    } else {
        None
    }
}

/// The checks in the order they run, each with its progress line.
pub const STEPS: [(&str, &str); 8] = [
    ("windows_version", "Reading the Windows version…"),
    ("microphone_permission", "Reading the microphone permission…"),
    ("microphone_test", "Listening to the microphone for 5 seconds: say something…"),
    ("system_audio_test", "Playing a soft tone and listening for it, 5 seconds…"),
    ("meeting_apps", "Looking for meeting apps…"),
    ("overlay_windows", "Opening the captions and the recording controls…"),
    ("share_flag", "Reading how they show in screen shares…"),
    ("screen_capture_test", "Capturing one frame of the screen…"),
];

/// Runs every check, one at a time, as `mac_check::run_all` does: `on_step` is told before each; `stop_reason` is asked
/// before each and all through the two listening tests, and a reason ends the check there. A test cut short leaves no
/// result. The windows are opened once and read for both of their checks.
pub fn run_all(probe: &dyn WinProbe, mut on_step: impl FnMut(CheckProgress), stop_reason: impl Fn() -> Option<String>) -> (Vec<CheckItem>, Option<String>) {
    let mut items: Vec<CheckItem> = Vec::new();
    let build = probe.build();
    let stop = || stop_reason().is_some();
    let mut windows: Option<Vec<WinWindow>> = None;
    for (index, (key, line)) in STEPS.into_iter().enumerate() {
        if let Some(reason) = stop_reason() {
            return (items, Some(reason));
        }
        on_step(CheckProgress { index, total: STEPS.len(), line, done: items.clone() });
        let result = match key {
            "windows_version" => check_version(build),
            "microphone_permission" => check_microphone_permission(probe.microphone()),
            "microphone_test" => check_microphone_test(probe.microphone(), || probe.listen_to_microphone(MICROPHONE_TEST_SECONDS, &stop)),
            "system_audio_test" => check_tone_test(|| probe.record_while_tone_plays(TONE_TEST_SECONDS, &stop)),
            "meeting_apps" => check_meeting_apps(|app| probe.is_installed(app)),
            "overlay_windows" => check_overlay_windows(windows.get_or_insert_with(|| probe.overlay_windows())),
            "share_flag" => check_share_flag(build, windows.get_or_insert_with(|| probe.overlay_windows())),
            _ => check_screen_capture(|| probe.capture_one_frame()),
        };
        if let Some(reason) = stop_reason() {
            return (items, Some(reason));
        }
        items.push(result);
    }
    (items, None)
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::audio::types::TARGET_RATE;
    use crate::mac_check::{TONE_HZ, TONE_LEVEL, interrupted};
    use std::cell::{Cell, RefCell};

    #[test]
    fn a_registry_value_longer_than_the_buffer_is_cut_to_it_instead_of_read_past_it() {
        let wide = |text: &str| text.encode_utf16().collect::<Vec<u16>>();
        let mut dell = wide("Dell Inc.");
        dell.push(0);
        assert_eq!(registry_string(&dell, 20), "Dell Inc.");
        // A value that did not fit reports the bytes it needs, more than the buffer holds.
        assert_eq!(registry_string(&wide("ABCD"), 300), "ABCD");
        assert_eq!(registry_string(&wide(" XPS 13 9340 \0\0"), 34), "XPS 13 9340");
        assert_eq!(registry_string(&wide("ABCD"), 0), "");
    }

    fn sine(hz: f32, amplitude: f32, seconds: f32) -> Vec<f32> {
        (0..(seconds * TARGET_RATE as f32) as usize).map(|i| (2.0 * std::f32::consts::PI * hz * i as f32 / TARGET_RATE as f32).sin() * amplitude).collect()
    }

    fn good_windows() -> Vec<WinWindow> {
        [crate::overlay::OVERLAY, crate::overlay::PILL]
            .map(|label| WinWindow { label, exists: true, visible: true, on_screen: true, topmost: true, no_activate: true, hidden_from_capture: Some(true), wanted_hidden: true })
            .to_vec()
    }

    /// A Windows computer on which everything works; each test changes what it is about.
    struct FakeWin {
        build: Option<u32>,
        microphone: Access,
        frame: Result<(), FrameProblem>,
        ran: RefCell<Vec<&'static str>>,
        opened: Cell<u32>,
        recording_starts_in: Option<&'static str>,
        recording: Cell<bool>,
    }

    impl Default for FakeWin {
        fn default() -> Self {
            Self {
                build: Some(26_100),
                microphone: Access::Allowed,
                frame: Ok(()),
                ran: RefCell::default(),
                opened: Cell::new(0),
                recording_starts_in: None,
                recording: Cell::new(false),
            }
        }
    }

    impl FakeWin {
        fn listening(&self, name: &'static str, stop: &dyn Fn() -> bool) {
            self.ran.borrow_mut().push(name);
            assert!(!stop(), "nothing has started yet");
            if self.recording_starts_in == Some(name) {
                self.recording.set(true);
                assert!(stop(), "the test hears that a recording started");
            }
        }
    }

    impl WinProbe for FakeWin {
        fn build(&self) -> Option<u32> {
            self.build
        }
        fn microphone(&self) -> Access {
            self.microphone
        }
        fn listen_to_microphone(&self, seconds: u32, stop: &dyn Fn() -> bool) -> Result<f32, String> {
            assert_eq!(seconds, 5);
            self.listening("microphone", stop);
            Ok(0.1)
        }
        fn record_while_tone_plays(&self, seconds: u32, stop: &dyn Fn() -> bool) -> Result<Vec<f32>, String> {
            assert_eq!(seconds, 5);
            self.listening("tone", stop);
            Ok(sine(TONE_HZ, TONE_LEVEL, 3.0))
        }
        fn is_installed(&self, app: &WinApp) -> bool {
            matches!(app.name, "Zoom" | "Edge")
        }
        fn overlay_windows(&self) -> Vec<WinWindow> {
            self.opened.set(self.opened.get() + 1);
            good_windows()
        }
        fn capture_one_frame(&self) -> Result<(), FrameProblem> {
            self.ran.borrow_mut().push("frame");
            self.frame.clone()
        }
    }

    fn run(win: &FakeWin) -> Vec<CheckItem> {
        run_all(win, |_| {}, || interrupted(win.recording.get(), false).map(str::to_string)).0
    }

    #[test]
    fn a_healthy_computer_passes_every_check_in_order_and_opens_the_windows_once() {
        let win = FakeWin::default();
        let items = run(&win);
        assert_eq!(items.iter().map(|i| i.key).collect::<Vec<_>>(), STEPS.map(|(k, _)| k));
        assert!(items.iter().all(|i| i.state == CheckState::Ok && i.fix.is_none()), "{items:#?}");
        assert_eq!(win.opened.get(), 1);
        assert_eq!(*win.ran.borrow(), ["microphone", "tone", "frame"]);
    }

    #[test]
    fn a_microphone_switched_off_is_not_opened_by_the_check() {
        let win = FakeWin { microphone: Access::Denied, build: None, ..FakeWin::default() };
        let items = run(&win);
        assert_eq!(items.iter().map(|i| i.state).take(3).collect::<Vec<_>>(), [CheckState::Limited, CheckState::Off, CheckState::Off]);
        assert_eq!(*win.ran.borrow(), ["tone", "frame"]);
    }

    #[test]
    fn a_recording_that_starts_stops_the_check_and_leaves_the_cut_test_out() {
        let win = FakeWin { recording_starts_in: Some("tone"), ..FakeWin::default() };
        let (items, stopped) = run_all(&win, |_| {}, || interrupted(win.recording.get(), false).map(str::to_string));
        assert_eq!(stopped.as_deref(), Some("A recording started, so the check stopped."));
        assert_eq!(items.iter().map(|i| i.key).collect::<Vec<_>>(), ["windows_version", "microphone_permission", "microphone_test"]);
        assert!(!win.ran.borrow().contains(&"frame"));
        assert_eq!(win.opened.get(), 0);
    }

    #[test]
    fn each_step_is_told_before_it_runs() {
        let win = FakeWin::default();
        let mut seen = Vec::new();
        run_all(&win, |p| seen.push((p.index, p.total, p.line, p.done.len())), || None);
        assert_eq!(seen.len(), STEPS.len());
        assert!(seen.iter().enumerate().all(|(i, (index, total, line, done))| *index == i && *total == STEPS.len() && *line == STEPS[i].1 && *done == i));
    }

    #[test]
    fn a_window_that_is_not_on_top_or_takes_the_click_fails_the_window_check() {
        let mut windows = good_windows();
        windows[1].topmost = false;
        assert_eq!(check_overlay_windows(&windows).detail, "The recording controls are not above other windows.");
        let mut windows = good_windows();
        windows[0].no_activate = false;
        assert_eq!(check_overlay_windows(&windows).detail, "The captions may bring EchoLedger to the front when clicked.");
        assert_eq!(check_overlay_windows(&[WinWindow::missing(crate::overlay::PILL)]).detail, "The recording controls could not be opened.");
        assert_eq!(check_overlay_windows(&[]).state, CheckState::Failed);
    }

    #[test]
    fn the_share_flags_follow_the_settings_window_by_window() {
        let mut windows = good_windows();
        windows[0].hidden_from_capture = Some(false);
        let item = check_share_flag(Some(26_100), &windows);
        assert_eq!((item.state, item.detail.as_str()), (CheckState::Failed, "The captions are in screen shares, though your settings hide them."));
        // The recording controls shown on purpose, and Windows shows them: nothing to fix.
        windows[0].hidden_from_capture = Some(true);
        (windows[1].wanted_hidden, windows[1].hidden_from_capture) = (false, Some(false));
        assert_eq!(check_share_flag(Some(26_100), &windows).state, CheckState::Ok);
        windows[1].hidden_from_capture = Some(true);
        assert_eq!(check_share_flag(Some(26_100), &windows).detail, "The recording controls are left out of screen shares, though your settings show them.");
        let old = check_share_flag(Some(18_363), &good_windows());
        assert_eq!((old.state, old.fix.map(|f| f.settings)), (CheckState::Limited, Some("software_update")));
        let mut unread = good_windows();
        unread[1].hidden_from_capture = None;
        assert_eq!(check_share_flag(Some(26_100), &unread).state, CheckState::Limited);
        assert_eq!(check_share_flag(Some(26_100), &[WinWindow::missing(crate::overlay::OVERLAY)]).state, CheckState::Failed);
    }

    #[test]
    fn a_screen_that_gives_no_frame_says_why() {
        let win = FakeWin { frame: Err(FrameProblem::Other("no monitor".into())), ..FakeWin::default() };
        let items = run(&win);
        assert_eq!(items.last().map(|i| i.detail.as_str()), Some("No frame came back: no monitor"));
        assert_eq!(check_screen_capture(|| Err(FrameProblem::Permission)).state, CheckState::Off);
    }

    #[test]
    fn a_recording_or_a_running_test_keeps_the_check_from_starting() {
        assert_eq!(refusal(true, false, false), Some("Finish the current recording to run the Windows check."));
        assert_eq!(refusal(false, true, false), refusal(true, false, false));
        assert_eq!(refusal(false, false, true), Some("A test is already running."));
        assert_eq!(refusal(false, false, false), None);
    }

    #[test]
    fn says_the_windows_version_and_how_the_other_side_is_recorded_on_it() {
        let eleven = check_version(Some(26_100));
        assert_eq!((eleven.state, eleven.detail.as_str()), (CheckState::Ok, "Windows 11, build 26100: the other side of a call is recorded without EchoLedger's own sounds."));
        let ten = check_version(Some(19_045));
        assert_eq!(ten.detail, "Windows 10, build 19045: this Windows records all sound playing on this computer, not just the call.");
        // Server 2022 and the last Windows 10 Insider builds have process loopback too.
        assert!(check_version(Some(20_348)).detail.ends_with("without EchoLedger's own sounds."));
        assert_eq!(check_version(None).state, CheckState::Limited);
    }

    #[test]
    fn a_microphone_switched_off_is_said_with_windows_settings_to_open() {
        let off = check_microphone_permission(Access::Denied);
        assert_eq!(off.state, CheckState::Off);
        assert_eq!(off.fix, Some(CheckFix { label: "Open Settings", settings: "microphone", reopen: false }));
        assert_eq!(check_microphone_permission(Access::Unknown).state, CheckState::Limited);
        assert_eq!((check_microphone_permission(Access::Allowed).state, check_microphone_permission(Access::Allowed).fix), (CheckState::Ok, None));
    }

    #[test]
    fn the_microphone_test_says_what_it_heard_and_opens_windows_settings() {
        let mut opened = false;
        let off = check_microphone_test(Access::Denied, || {
            opened = true;
            Ok(1.0)
        });
        assert!(!opened, "a microphone that is off is not opened");
        assert_eq!((off.state, off.fix.map(|f| f.label)), (CheckState::Off, Some("Open Settings")));
        let quiet = check_microphone_test(Access::Allowed, || Ok(0.0));
        assert_eq!((quiet.state, quiet.fix), (CheckState::Limited, Some(CheckFix { label: "Open Settings", settings: "sound", reopen: false })));
        let failed = check_microphone_test(Access::Allowed, || Err("device busy".into()));
        assert_eq!((failed.state, failed.detail.as_str()), (CheckState::Failed, "The microphone could not be opened: device busy"));
        assert_eq!(check_microphone_test(Access::Allowed, || Ok(0.1)).state, CheckState::Ok);
    }

    #[test]
    fn the_tone_test_needs_the_tone_itself_not_any_sound() {
        assert_eq!(check_tone_test(|| Ok(sine(TONE_HZ, TONE_LEVEL, 3.0))).state, CheckState::Ok);
        let other = check_tone_test(|| Ok(sine(440.0, 0.3, 3.0)));
        assert_eq!((other.state, other.fix.map(|f| f.settings)), (CheckState::Failed, Some("sound")));
        assert_eq!(check_tone_test(|| Err("no device".into())).detail, "This computer's sound could not be recorded: no device");
    }

    #[test]
    fn lists_the_meeting_apps_found_and_every_one_is_known_to_the_detector() {
        assert!(MEETING_APPS.iter().all(known_to_detector));
        assert!(!known_to_detector(&WinApp { name: "Mystery", image: "mystery.exe", package: None }));
        let found = check_meeting_apps(|app| matches!(app.name, "Zoom" | "Edge"));
        assert_eq!((found.state, found.detail.as_str()), (CheckState::Ok, "Installed: Zoom, Edge. Not installed: Teams, WhatsApp, Chrome, Firefox. EchoLedger recognises all of them."));
    }

    #[test]
    fn every_line_the_check_can_say_has_its_urdu() {
        let mut items = vec![check_version(None), check_version(Some(19_045)), check_version(Some(26_100))];
        for access in [Access::Allowed, Access::Denied, Access::Unknown, Access::Reopen] {
            items.push(check_microphone_permission(access));
            for heard in [Ok(0.5), Ok(0.0), Err("busy".to_string())] {
                items.push(check_microphone_test(access, || heard));
            }
        }
        for captured in [Ok(sine(TONE_HZ, TONE_LEVEL, 3.0)), Ok(Vec::new()), Err("busy".to_string())] {
            items.push(check_tone_test(|| captured));
        }
        items.extend([check_meeting_apps(|_| true), check_meeting_apps(|_| false), check_overlay_windows(&[]), check_overlay_windows(&good_windows())]);
        for frame in [Ok(()), Err(FrameProblem::Permission), Err(FrameProblem::Other("busy".into()))] {
            items.push(check_screen_capture(|| frame));
        }
        items.extend([check_share_flag(Some(18_363), &good_windows()), check_share_flag(Some(26_100), &good_windows()), check_share_flag(Some(26_100), &[])]);
        for at in 0..2 {
            for broken in 0..5 {
                let mut windows = good_windows();
                let w = &mut windows[at];
                *[&mut w.exists, &mut w.visible, &mut w.on_screen, &mut w.topmost, &mut w.no_activate][broken] = false;
                items.push(check_overlay_windows(&windows));
            }
            for (wanted, read) in [(true, Some(false)), (false, Some(true)), (true, None)] {
                let mut windows = good_windows();
                (windows[at].wanted_hidden, windows[at].hidden_from_capture) = (wanted, read);
                items.push(check_share_flag(Some(26_100), &windows));
            }
        }
        let mut lines: Vec<&str> = vec!["none"];
        for item in &items {
            lines.push(item.title);
            lines.push(item.sentence.as_ref().map_or(item.detail.as_str(), |s| s.line));
            lines.extend(item.fix.as_ref().map(|f| f.label));
        }
        lines.extend(STEPS.map(|(_, line)| line));
        lines.extend([interrupted(true, false), interrupted(false, true), refusal(true, false, false), refusal(false, false, true)].into_iter().flatten());
        assert!(lines.len() > 90, "{}", lines.len());
        assert_eq!(crate::sentence::missing_urdu(lines), Vec::<String>::new());
    }
}
