//! The package check (Windows, the Microsoft Store's MSIX): `EchoLedger.exe --smoke-test --package-check` with
//! [`OUT_ENV`] naming the results file, run by CI through the package's execution alias, so it runs as the packaged app (desktop/scripts/msix-check.ps1). It starts
//! as the smoke test does (a temporary folder, no account, no network) and checks, inside the package, what a package
//! changes:
//! - the package identity;
//! - EchoLedger's own updater stays off (the real check, which must say the Store updates it);
//! - start at login: the StartupTask turned off and on again through the setting's own path, and Windows saying so;
//! - a global shortcut: a test key held as every shortcut is, then pressed by sent key strokes, and heard;
//! - the tray icon: Windows has it, in the notification area or in its hidden part behind the small arrow ([`TrayPlace`]:
//!   Windows picks at every start), asked again for up to [`TRAY_WAIT`]; a session with no taskbar at all says
//!   [`NO_TRAY_HOST`];
//! - sound (with a virtual sound card that plays a tone, [`TONE_PID_ENV`] the player's process): one app's sound
//!   (Windows 11's per-app loopback), all sound (Windows 10's), a recording's system sound and the microphone;
//! - a notification is taken by Windows (not on the Store list, but every call result needs it).
//!
//! It writes every result to the file, as JSON, and exits 0 when all passed, [`EXIT_FAILED`] when any did not. The
//! script decides which may fail where (no sound card: the sound rows). Nothing of it runs outside this mode.
//!
//! The file comes only from the environment, never from the command line: a link or a file opened with EchoLedger
//! reaches its arguments, never its environment. It must be a full path that does not exist yet: nothing is overwritten.

use std::path::PathBuf;
use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};
use std::time::{Duration, Instant};

use serde::Serialize;
use tauri::{AppHandle, Manager};

pub const ARG: &str = "--package-check";
/// The results file: a full path, made new by the check.
pub const OUT_ENV: &str = "ECHOLEDGER_PACKAGE_CHECK_OUT";
/// The process whose sound is "one app's" (the script's tone player).
pub const TONE_PID_ENV: &str = "ECHOLEDGER_PACKAGE_CHECK_TONE_PID";
/// Some check did not pass (not 2–11: the smoke test's and the Share Check's).
pub const EXIT_FAILED: i32 = 12;
/// The whole check, from the event loop running to the file written.
pub const TIMEOUT: Duration = Duration::from_secs(120);
/// How long each sound is listened to.
pub const LISTEN: Duration = Duration::from_secs(3);
/// A level over this is the tone (a 0.5 sine is about 0.35; a quiet card's noise is far under).
pub const HEARD: f32 = 0.01;
/// The test key: held by no shortcut of EchoLedger's (shortcuts.rs) and pressed only by this check.
pub const TEST_KEY: &str = "Ctrl+Alt+Shift+F9";
/// How long the tray row asks Windows for the icon before it fails: a taskbar made after the app started has it added
/// again (TaskbarCreated).
pub const TRAY_WAIT: Duration = Duration::from_secs(30);
/// Windows knows an icon by its window and a number, which tray-icon keeps to itself: it counts up from 1, and the app makes
/// one icon as it starts. The numbers up to this one are asked; the window is the icon's alone, so any it has is this icon.
#[cfg(windows)]
const TRAY_NUMBERS: u32 = 16;
/// How the tray row's detail starts when this session has no taskbar at all: nothing an icon could be placed in. The
/// script reports that row as info only when it finds no taskbar either (desktop/scripts/msix-check.ps1).
pub const NO_TRAY_HOST: &str = "no tray host";

/// The file the results go to, when this mode is asked for (pure): [`ARG`] on the command line and a full path in
/// [`OUT_ENV`], both.
pub fn requested(args: impl IntoIterator<Item = String>, out: Option<String>) -> Option<PathBuf> {
    let out = PathBuf::from(out?.trim());
    (out.is_absolute() && args.into_iter().any(|a| a == ARG)).then_some(out)
}

/// Writes the results to a file that does not exist yet (an existing one is an error, never overwritten).
fn write_new(out: &std::path::Path, bytes: &[u8]) -> std::io::Result<()> {
    use std::io::Write;
    std::fs::OpenOptions::new().write(true).create_new(true).open(out)?.write_all(bytes)
}

#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct Check {
    pub name: String,
    pub pass: bool,
    pub detail: String,
}

impl Check {
    fn of(name: &str, result: Result<String, String>) -> Self {
        match result {
            Ok(detail) => Check { name: name.into(), pass: true, detail },
            Err(detail) => Check { name: name.into(), pass: false, detail },
        }
    }
}

/// A sound row (pure): heard when its level is over [`HEARD`].
pub fn sound_row(name: &str, level: Result<f32, String>) -> Check {
    Check::of(
        name,
        level.and_then(|l| if l > HEARD { Ok(format!("level {l:.3}")) } else { Err(format!("level {l:.3}: nothing heard")) }),
    )
}

/// Where Windows has the tray icon. Windows 10 shows a new program's icon for a while first, or puts it behind the small
/// arrow at once, as it always did while Explorer had run for less than about three minutes (Server 2022, run
/// 51751041369); some runners are that new. The icon is there, and answers clicks, in both.
#[derive(Clone, Debug, PartialEq)]
pub enum TrayPlace {
    /// At this place in the notification area. On Windows 11 it is the small arrow's own when the icon is behind it, where
    /// every new program's icon goes there (Server 2025, run 51756991422).
    Placed { position: String, size: String },
    /// In the hidden part, behind the small arrow (^) at this place, as Windows 10 says it.
    BehindTheArrow { x: i32, y: i32 },
}

/// `place`, unless it holds nothing (pure): an empty one is what Windows 11 gives for an icon the app itself has hidden,
/// which nobody can see (run 51756991422).
fn unless_empty(place: TrayPlace, width: f64, height: f64) -> Option<TrayPlace> {
    (width > 0.0 && height > 0.0).then_some(place)
}

/// The tray row when Windows has the icon (pure): where, and after how long when it was not at once.
pub fn tray_placed(place: &TrayPlace, waited: Duration) -> String {
    let late = if waited >= Duration::from_secs(1) { format!(" (placed after {:.1} s)", waited.as_secs_f32()) } else { String::new() };
    match place {
        TrayPlace::Placed { position, size } => format!("in the notification area at {position}, size {size}{late}"),
        TrayPlace::BehindTheArrow { x, y } => format!("in the hidden part of the notification area, behind the small arrow at ({x}, {y}){late}"),
    }
}

/// The tray row when Windows did not have the icon within `waited` (pure): no taskbar in this session is
/// [`NO_TRAY_HOST`]; a taskbar without the icon, or one not known, stays the failure.
pub fn tray_unplaced(taskbar: Option<bool>, waited: Duration) -> String {
    let seconds = waited.as_secs();
    match taskbar {
        Some(false) => format!("{NO_TRAY_HOST} in this session: no taskbar (Shell_TrayWnd) after {seconds} s"),
        Some(true) => format!("Windows knows no place for it after {seconds} s, not behind the small arrow either, with the taskbar there"),
        None => format!("Windows knows no place for it after {seconds} s, not behind the small arrow either"),
    }
}

/// The tray row: `look` asked every 250 ms until Windows has the icon, for up to `wait`. An icon Windows never has fails.
fn tray_row(wait: Duration, mut look: impl FnMut() -> Result<Option<TrayPlace>, String>, taskbar: impl FnOnce() -> Option<bool>) -> Result<String, String> {
    let started = Instant::now();
    loop {
        if let Some(place) = look()? {
            return Ok(tray_placed(&place, started.elapsed()));
        }
        if started.elapsed() >= wait {
            return Err(tray_unplaced(taskbar(), wait));
        }
        std::thread::sleep(Duration::from_millis(250));
    }
}

/// The exit code for the results (pure).
pub fn exit_code(checks: &[Check]) -> i32 {
    if !checks.is_empty() && checks.iter().all(|c| c.pass) { 0 } else { EXIT_FAILED }
}

fn say(line: &str) {
    eprintln!("[echoledger] package check: {line}");
}

/// Runs the checks on a thread of its own once the event loop runs, writes `out` and ends the process.
pub fn drive(app: AppHandle, out: PathBuf) {
    crate::package::TRACE.store(true, Ordering::Relaxed);
    std::thread::spawn(|| {
        std::thread::sleep(TIMEOUT);
        say(&format!("failed: no result after {} s", TIMEOUT.as_secs()));
        crate::smoke::end(EXIT_FAILED);
    });
    std::thread::spawn(move || {
        // The plugins' calls wait for the main thread: only once its loop runs.
        let (tx, rx) = std::sync::mpsc::channel();
        let _ = app.run_on_main_thread(move || {
            let _ = tx.send(());
        });
        if rx.recv_timeout(Duration::from_secs(60)).is_err() {
            say("failed: the event loop did not start");
            crate::smoke::end(EXIT_FAILED);
        }
        let checks = run(&app);
        let report = serde_json::json!({ "packaged": crate::package::packaged(), "checks": checks });
        if let Err(e) = write_new(&out, &serde_json::to_vec_pretty(&report).unwrap_or_default()) {
            say(&format!("failed: the results were not written to {}: {e}", out.display()));
            crate::smoke::end(EXIT_FAILED);
        }
        crate::smoke::end(exit_code(&checks));
    });
}

/// One result as it comes, on the error stream too (the script reads them back if the process ends before the file).
fn said(check: Check) -> Check {
    say(&format!("{} {}: {}", if check.pass { "PASS" } else { "FAIL" }, check.name, check.detail));
    check
}

/// Runs one check, saying first which (so a check that takes the process down is named by the last such line).
fn one(name: &str, check: impl FnOnce() -> Result<String, String>) -> Check {
    say(&format!("checking {name}"));
    said(Check::of(name, check()))
}

fn run(app: &AppHandle) -> Vec<Check> {
    let checks = vec![
        one("package identity", || match (crate::package::packaged(), crate::package::family_name()) {
            (true, Some(family)) => Ok(family),
            (packaged, family) => Err(format!("packaged {packaged}, family {family:?}")),
        }),
        one("updater off", || updater_off(app)),
        one("start at login", || start_at_login(app)),
        one("global shortcut", || shortcut(app)),
        one("tray icon", || tray(app)),
        one("notification", || notification(app)),
    ];
    // Sound last: it opens the same streams a recording does, in this process.
    #[cfg(windows)]
    let checks = {
        let mut checks = checks;
        say("checking sound");
        let tone = std::env::var(TONE_PID_ENV).ok().and_then(|v| v.trim().parse().ok());
        for (name, level) in crate::audio::platform::windows::sound_check(tone, LISTEN) {
            checks.push(said(sound_row(name, level)));
        }
        checks
    };
    checks
}

/// The real check, as Check for updates runs it: in a package it asks nothing and says the Store updates EchoLedger.
fn updater_off(app: &AppHandle) -> Result<String, String> {
    if crate::updates::runs(crate::package::packaged()) {
        return Err("EchoLedger's own updater would run".into());
    }
    tauri::async_runtime::block_on(crate::updates::check(app.clone(), false));
    let status = app.state::<crate::AppState>().updates.status();
    match (status.phase, status.message.as_deref()) {
        (crate::updates::UpdatePhase::Unavailable, Some(crate::updates::FROM_THE_STORE)) => Ok(crate::updates::FROM_THE_STORE.into()),
        (phase, message) => Err(format!("the check said {phase:?}: {message:?}")),
    }
}

/// Off, then on, through the setting's path; each time Windows' own StartupTask must agree. Left on: the script reads
/// Windows' record of it too, and the uninstall takes it away.
fn start_at_login(app: &AppHandle) -> Result<String, String> {
    for on in [false, true] {
        // From the UI thread, as the setting's command runs (update_settings is a command without async).
        let (tx, rx) = std::sync::mpsc::channel();
        let handle = app.clone();
        app.run_on_main_thread(move || {
            let _ = tx.send(crate::package::set_start_at_login(&handle, on));
        })
        .map_err(|e| e.to_string())?;
        let now = rx.recv_timeout(Duration::from_secs(30)).map_err(|_| format!("asked {on}: no answer within 30 s"))??;
        let windows = crate::package::startup_task_on();
        if now != on || windows != Some(on) {
            return Err(format!("asked {on}: the setting says {now}, Windows {windows:?}"));
        }
    }
    Ok(format!("StartupTask {} turned off and on, Windows agrees", crate::package::STARTUP_TASK))
}

/// The test key, held as EchoLedger holds its shortcuts, pressed by sent key strokes, and heard within 3 s.
fn shortcut(app: &AppHandle) -> Result<String, String> {
    use tauri_plugin_global_shortcut::{GlobalShortcutExt, Shortcut, ShortcutState};
    let key: Shortcut = TEST_KEY.parse().map_err(|e| format!("{e}"))?;
    let heard = Arc::new(AtomicBool::new(false));
    let hearing = heard.clone();
    app.global_shortcut()
        .on_shortcut(key, move |_, _, event| {
            if event.state() == ShortcutState::Pressed {
                hearing.store(true, Ordering::SeqCst);
            }
        })
        .map_err(|e| format!("not held: {e}"))?;
    let sent = press_test_key();
    let started = Instant::now();
    while !heard.load(Ordering::SeqCst) && started.elapsed() < Duration::from_secs(3) {
        std::thread::sleep(Duration::from_millis(50));
    }
    let _ = app.global_shortcut().unregister(key);
    sent?;
    if heard.load(Ordering::SeqCst) { Ok(format!("{TEST_KEY} held and heard in {} ms", started.elapsed().as_millis())) } else { Err(format!("{TEST_KEY} held, pressed, not heard")) }
}

#[cfg(windows)]
fn press_test_key() -> Result<(), String> {
    use windows::Win32::UI::Input::KeyboardAndMouse::{INPUT, INPUT_0, INPUT_KEYBOARD, KEYBD_EVENT_FLAGS, KEYBDINPUT, KEYEVENTF_KEYUP, SendInput, VIRTUAL_KEY, VK_CONTROL, VK_F9, VK_MENU, VK_SHIFT};
    let key = |vk: VIRTUAL_KEY, flags: KEYBD_EVENT_FLAGS| INPUT { r#type: INPUT_KEYBOARD, Anonymous: INPUT_0 { ki: KEYBDINPUT { wVk: vk, wScan: 0, dwFlags: flags, time: 0, dwExtraInfo: 0 } } };
    let down = KEYBD_EVENT_FLAGS(0);
    let inputs = [
        key(VK_CONTROL, down),
        key(VK_MENU, down),
        key(VK_SHIFT, down),
        key(VK_F9, down),
        key(VK_F9, KEYEVENTF_KEYUP),
        key(VK_SHIFT, KEYEVENTF_KEYUP),
        key(VK_MENU, KEYEVENTF_KEYUP),
        key(VK_CONTROL, KEYEVENTF_KEYUP),
    ];
    // SAFETY: a slice of fully built keyboard inputs, with their own size.
    let sent = unsafe { SendInput(&inputs, std::mem::size_of::<INPUT>() as i32) };
    if sent as usize == inputs.len() { Ok(()) } else { Err(format!("Windows took {sent} of {} key strokes", inputs.len())) }
}

#[cfg(not(windows))]
fn press_test_key() -> Result<(), String> {
    Err("the package check runs on Windows".into())
}

/// Whether Windows has the icon, and where. It is added as the app starts, and a failure there is not an error (tray-icon
/// adds it again when the taskbar says TaskbarCreated), so Windows is asked: tray-icon's `rect` for the icon's own place,
/// and without one whether it is behind the small arrow. One that is in neither place through [`TRAY_WAIT`] fails.
fn tray(app: &AppHandle) -> Result<String, String> {
    let icon = app.tray_by_id(crate::tray::TRAY_ID).ok_or("no tray icon was made")?;
    let look = || {
        let placed = icon.rect().map_err(|e| e.to_string())?.and_then(|rect| {
            let size = rect.size.to_physical::<f64>(1.0);
            unless_empty(TrayPlace::Placed { position: format!("{:?}", rect.position), size: format!("{:?}", rect.size) }, size.width, size.height)
        });
        if placed.is_some() { Ok(placed) } else { behind_the_arrow(&icon) }
    };
    tray_row(TRAY_WAIT, look, taskbar_in_session)
}

/// The small arrow's place while the icon is in the hidden part behind it, or none.
#[cfg(windows)]
fn behind_the_arrow(icon: &tauri::tray::TrayIcon) -> Result<Option<TrayPlace>, String> {
    let window = icon.with_inner_tray_icon(|inner| inner.window_handle() as isize).map_err(|e| e.to_string())?;
    Ok(arrow_of(window))
}

#[cfg(not(windows))]
fn behind_the_arrow(_icon: &tauri::tray::TrayIcon) -> Result<Option<TrayPlace>, String> {
    Ok(None)
}

/// `Shell_NotifyIconGetRect` for the icon of `window`: S_OK with its place ([`TrayPlace::Placed`]), S_FALSE with the small
/// arrow's while the icon is behind it, and an error (E_FAIL) for an icon Windows does not have. tray-icon's `rect` takes
/// only S_OK, so what is left here is the arrow's.
#[cfg(windows)]
fn arrow_of(window: isize) -> Option<TrayPlace> {
    use windows::Win32::Foundation::HWND;
    use windows::Win32::UI::Shell::{NOTIFYICONIDENTIFIER, Shell_NotifyIconGetRect};
    (1..=TRAY_NUMBERS).find_map(|number| {
        let icon = NOTIFYICONIDENTIFIER { cbSize: std::mem::size_of::<NOTIFYICONIDENTIFIER>() as u32, hWnd: HWND(window as *mut _), uID: number, ..Default::default() };
        // SAFETY: a fully built identifier with its own size, which Windows only reads.
        let arrow = unsafe { Shell_NotifyIconGetRect(&icon) }.ok()?;
        unless_empty(TrayPlace::BehindTheArrow { x: arrow.left, y: arrow.top }, f64::from(arrow.right - arrow.left), f64::from(arrow.bottom - arrow.top))
    })
}

/// Whether this session has a taskbar: the window Windows adds notification area icons to (`Shell_TrayWnd`).
#[cfg(windows)]
fn taskbar_in_session() -> Option<bool> {
    use windows::Win32::UI::WindowsAndMessaging::FindWindowW;
    use windows::core::{PCWSTR, w};
    // SAFETY: a class name from `w!`, no window name; only whether a window was found is kept.
    Some(unsafe { FindWindowW(w!("Shell_TrayWnd"), PCWSTR::null()) }.is_ok())
}

#[cfg(not(windows))]
fn taskbar_in_session() -> Option<bool> {
    None
}

fn notification(app: &AppHandle) -> Result<String, String> {
    use tauri_plugin_notification::NotificationExt;
    app.notification().builder().title("EchoLedger").body("The package check's notification.").show().map(|()| "taken by Windows".into()).map_err(|e| e.to_string())
}

#[cfg(test)]
mod tests {
    use super::*;

    fn args(list: &[&str]) -> Vec<String> {
        list.iter().map(|a| a.to_string()).collect()
    }

    #[test]
    fn the_check_runs_only_when_asked_with_a_file_from_the_environment_never_the_command_line() {
        let full = std::env::temp_dir().join("package-check.json");
        let env = || Some(full.display().to_string());
        assert_eq!(requested(args(&["EchoLedger.exe", "--smoke-test", "--package-check"]), env()), Some(full.clone()));
        assert_eq!(requested(args(&["EchoLedger.exe", "--smoke-test"]), env()), None, "not asked for");
        assert_eq!(requested(args(&["EchoLedger.exe", "--smoke-test", "--package-check"]), None), None, "no file, no check");
        assert_eq!(requested(args(&["EchoLedger.exe", "--package-check"]), Some(" ".into())), None);
        assert_eq!(requested(args(&["EchoLedger.exe", "--package-check"]), Some("out.json".into())), None, "a full path only");
        // A file named on the command line (as a link could) is never taken.
        let named = format!("--package-check={}", full.display());
        assert_eq!(requested(args(&["EchoLedger.exe", "--smoke-test", &named]), None), None);
        assert_eq!(requested(args(&["EchoLedger.exe", "echoledger://x", "--package-check"]), None), None);
    }

    #[test]
    fn the_results_never_overwrite_a_file() {
        let dir = std::env::temp_dir().join(format!("el-package-check-{}", std::process::id()));
        let _ = std::fs::remove_dir_all(&dir);
        std::fs::create_dir_all(&dir).unwrap();
        let out = dir.join("results.json");
        write_new(&out, b"first").unwrap();
        assert!(write_new(&out, b"second").is_err());
        assert_eq!(std::fs::read(&out).unwrap(), b"first");
        let _ = std::fs::remove_dir_all(&dir);
    }

    #[test]
    fn a_sound_passes_only_when_the_tone_is_heard_and_any_failure_fails_the_run() {
        assert!(sound_row("microphone", Ok(0.35)).pass);
        assert!(!sound_row("microphone", Ok(0.001)).pass, "silence is not the tone");
        assert!(!sound_row("microphone", Err("no sound came".into())).pass);
        let pass = Check::of("a", Ok("fine".into()));
        let fail = Check::of("b", Err("broken".into()));
        assert_eq!(exit_code(std::slice::from_ref(&pass)), 0);
        assert_eq!(exit_code(&[pass, fail]), EXIT_FAILED);
        assert_eq!(exit_code(&[]), EXIT_FAILED, "nothing checked is no pass");
    }

    #[test]
    fn a_tray_icon_shown_or_behind_the_small_arrow_passes_and_one_windows_does_not_have_fails() {
        let shown = TrayPlace::Placed { position: "(835, 728)".into(), size: "(24, 40)".into() };
        let behind = TrayPlace::BehindTheArrow { x: 835, y: 728 };
        assert_eq!(tray_placed(&shown, Duration::from_millis(300)), "in the notification area at (835, 728), size (24, 40)");
        assert_eq!(tray_placed(&shown, Duration::from_millis(2500)), "in the notification area at (835, 728), size (24, 40) (placed after 2.5 s)");
        assert_eq!(tray_placed(&behind, Duration::from_millis(300)), "in the hidden part of the notification area, behind the small arrow at (835, 728)");

        let taskbar = || Some(true);
        assert_eq!(tray_row(TRAY_WAIT, || Ok(Some(behind.clone())), taskbar), Ok(tray_placed(&behind, Duration::ZERO)), "found at once, never waited for");
        // Added late (the taskbar came after the app): asked again until Windows has it.
        let mut looks = 0;
        let late = || {
            looks += 1;
            Ok((looks == 3).then(|| shown.clone()))
        };
        let found = tray_row(TRAY_WAIT, late, taskbar).unwrap();
        assert!(found.starts_with("in the notification area at (835, 728), size (24, 40)"), "{found}");
        assert_eq!(looks, 3);
        // A place that holds nothing is none: the icon is there for Windows 11, but the app has hidden it.
        assert_eq!(unless_empty(shown.clone(), 32.0, 48.0), Some(shown.clone()));
        assert_eq!(unless_empty(shown, 32.0, 0.0), None);
        assert_eq!(unless_empty(behind, 0.0, 0.0), None);
        // In neither place when the wait is over: missing, a failure.
        assert_eq!(tray_row(Duration::ZERO, || Ok(None), taskbar), Err(tray_unplaced(Some(true), Duration::ZERO)));
        assert_eq!(tray_row(TRAY_WAIT, || Err("not asked".into()), taskbar), Err("not asked".into()));
    }

    #[cfg(windows)]
    #[test]
    fn windows_has_no_place_for_an_icon_that_was_never_added() {
        // SAFETY: asks for the desktop's own window, which has no icon.
        let window = unsafe { windows::Win32::UI::WindowsAndMessaging::GetDesktopWindow() };
        assert_eq!(arrow_of(window.0 as isize), None);
    }

    #[test]
    fn the_tray_row_says_no_tray_host_only_without_a_taskbar_and_a_taskbar_with_no_place_fails() {
        assert_eq!(tray_unplaced(Some(false), TRAY_WAIT), format!("{NO_TRAY_HOST} in this session: no taskbar (Shell_TrayWnd) after 30 s"));
        for taskbar in [Some(true), None] {
            let detail = tray_unplaced(taskbar, TRAY_WAIT);
            assert!(detail.starts_with("Windows knows no place for it after 30 s, not behind the small arrow either"), "{detail}");
            assert!(!detail.contains(NO_TRAY_HOST), "{detail}");
        }
        // The script makes only that row info, and only when it finds no taskbar either; the wait fits the whole check.
        assert!(include_str!("../../scripts/msix-check.ps1").contains(&format!("$check.detail -like '{NO_TRAY_HOST}*'")));
        assert!(TRAY_WAIT * 3 <= TIMEOUT);
    }

    #[test]
    fn the_test_key_is_none_of_echoledgers_shortcuts() {
        let ours: Vec<String> = crate::shortcuts::default_map().values().map(|k| k.to_lowercase()).collect();
        assert!(!ours.is_empty());
        assert!(!ours.iter().any(|k| k.contains("f9")), "{ours:?}");
        // Only the smoke test's start reaches it, beside the Share Check.
        let lib = include_str!("lib.rs");
        let smoke = &lib[lib.find("if smoke_test {").unwrap()..];
        let asked = "crate::package_check::requested(std::env::args(), std::env::var(crate::package_check::OUT_ENV).ok())";
        assert!(smoke.find(asked).unwrap() < smoke.find("return Ok(());").unwrap());
    }
}
