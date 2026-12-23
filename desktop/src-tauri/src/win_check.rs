//! Settings → Help & diagnostics → Run Windows check: the Mac check's Windows side (mac_check.rs), with the same results,
//! report, Copy report and Send to my admin. One check per thing Windows can get wrong, each ending as ok, limited, off
//! or failed with a plain sentence and, where Windows Settings has a page for it, a button there.
//!
//! Every check here is pure: what it needs from the system comes in as a value or a closure, so tests run on fakes.
//! The report holds no names, no paths with a user name and no account (`mac_check::scrub`).

use crate::audio::platform::supports_process_loopback;
use crate::detect::classify::{classify_windows, is_browser_image};
use crate::mac_check::{CheckFix, CheckItem, CheckState, item, item_said, tone_heard};
use crate::permissions::Access;
use crate::sentence::Sentence;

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

#[cfg(test)]
mod tests {
    use super::*;
    use crate::audio::types::TARGET_RATE;
    use crate::mac_check::{TONE_HZ, TONE_LEVEL};

    fn sine(hz: f32, amplitude: f32, seconds: f32) -> Vec<f32> {
        (0..(seconds * TARGET_RATE as f32) as usize).map(|i| (2.0 * std::f32::consts::PI * hz * i as f32 / TARGET_RATE as f32).sin() * amplitude).collect()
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
    fn every_line_these_checks_can_say_has_its_urdu() {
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
        items.extend([check_meeting_apps(|_| true), check_meeting_apps(|_| false)]);
        let mut lines: Vec<&str> = vec!["none"];
        for item in &items {
            lines.push(item.title);
            lines.push(item.sentence.as_ref().map_or(item.detail.as_str(), |s| s.line));
            lines.extend(item.fix.as_ref().map(|f| f.label));
        }
        assert!(lines.len() > 40, "{}", lines.len());
        assert_eq!(crate::sentence::missing_urdu(lines), Vec::<String>::new());
    }
}
