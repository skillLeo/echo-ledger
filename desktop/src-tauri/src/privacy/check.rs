//! Share Check, "See what others see": a protected test window (a magenta check pattern, built like the overlays) and
//! an unprotected green control window open side by side on the main screen for about a second, the screen is captured
//! the way meeting apps capture it ([`super::capture`]), and the colours are counted ([`super::pixels`]). The captured
//! picture goes to the page that asked, scaled down, and is never kept or uploaded. What is kept on this computer
//! (`share-check.json`) is each run's result per system version and app version and each guided test's answer; only
//! {platform, OS build, app version, method, result, reason} go to the server, and only with "Send diagnostics" on.
//!
//! The check runs from Settings, the badge and onboarding, and by itself after an app update, a system update and once
//! a week ([`due`]); Live Assist will call [`before_call`] two minutes before a scheduled call.

use std::path::{Path, PathBuf};
use std::sync::atomic::{AtomicBool, Ordering};
use std::time::Duration;

use base64::Engine;
use chrono::{DateTime, Utc};
use serde::{Deserialize, Serialize};
use tauri::{AppHandle, Emitter, Manager, WebviewUrl, WebviewWindowBuilder};

use super::apps::{self, Guided, MeetingApp};
use super::capture::{self, Failure};
use super::pixels::{self, Outcome, Rect};
use super::status::{self, Badge, Facts, Platform};
use super::{CHECK_CONTROL, CHECK_TEST, GUIDED_CARD, Kind, Privacy, diag};
use crate::error::{AppError, AppResult};
use crate::net::models::ShareCheckReport;

/// Why a check ran.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Why {
    Asked,
    Onboarding,
    First,
    AppUpdate,
    SystemUpdate,
    Weekly,
    BeforeCall,
    /// The last automatic run measured nothing (an Error): tried again at the next tick, a few times.
    Retry,
}

/// One capture method's result in a run.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct MethodResult {
    pub method: String,
    pub result: Outcome,
    /// `permission_missing` | `capture_failed` | `control_missing`.
    pub reason: Option<String>,
    /// What the capture showed: test pixels, control pixels and the control's area (none when nothing was captured).
    #[serde(default)]
    pub counts: Option<pixels::Counts>,
    /// Why the capture failed, in the system's words (for the diagnostics; never a picture or a title).
    #[serde(default)]
    pub detail: Option<String>,
    /// The capture came back one colour all over (no screen session): the smoke test skips rather than fails then.
    #[serde(default)]
    pub blank: bool,
}

/// One run, as kept.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct Record {
    pub at: DateTime<Utc>,
    pub os_build: String,
    pub app_version: String,
    pub result: Outcome,
    pub reason: Option<String>,
    pub methods: Vec<MethodResult>,
    pub why: Why,
}

#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(default, rename_all = "camelCase")]
pub struct Store {
    /// The last runs, oldest first.
    pub checks: Vec<Record>,
    pub guided: Vec<Guided>,
}

const KEEP_CHECKS: usize = 30;
/// A week: the automatic check runs again after this long.
pub const WEEKLY: chrono::TimeDelta = chrono::TimeDelta::days(7);
/// How many automatic runs in a row may measure nothing on one system and app version before the check waits a week.
pub const RETRIES: usize = 3;

pub fn store_path(data_dir: &Path) -> PathBuf {
    data_dir.join("share-check.json")
}

impl Store {
    pub fn load(data_dir: &Path) -> Self {
        std::fs::read(store_path(data_dir)).ok().and_then(|b| serde_json::from_slice(&b).ok()).unwrap_or_default()
    }

    pub fn save(&self, data_dir: &Path) {
        if let Ok(bytes) = serde_json::to_vec_pretty(self) {
            let _ = diag::write_atomic(&store_path(data_dir), &bytes);
        }
    }

    /// Changes the kept store under one lock: the checks, the guided answers and the commands all write it, and each
    /// change starts from the last one (a written file is replaced whole, never read half-written).
    pub fn update(data_dir: &Path, change: impl FnOnce(&mut Store)) -> Store {
        static WRITING: std::sync::Mutex<()> = std::sync::Mutex::new(());
        let _one_at_a_time = WRITING.lock().unwrap_or_else(|p| p.into_inner());
        let mut store = Store::load(data_dir);
        change(&mut store);
        store.save(data_dir);
        // What a window's line says follows the new result (last_check_passed reads it again).
        *LAST_CHECK.lock().unwrap_or_else(|p| p.into_inner()) = None;
        store
    }

    pub fn add(&mut self, record: Record) {
        self.checks.push(record);
        if self.checks.len() > KEEP_CHECKS {
            let extra = self.checks.len() - KEEP_CHECKS;
            self.checks.drain(..extra);
        }
    }

    /// The last run on this system version and app version that measured something (an Error measured nothing, but
    /// it is still the last word when nothing else is there).
    pub fn last_for(&self, os_build: &str, app_version: &str) -> Option<&Record> {
        let here = |r: &&Record| r.os_build == os_build && r.app_version == app_version;
        self.checks.iter().rev().filter(here).find(|r| r.result != Outcome::Error).or_else(|| self.checks.iter().rev().find(here))
    }
}

/// Whether the automatic check is due, and why (pure): never run, the app or the system changed since the last run, a
/// week went by, or the last run measured nothing (tried again at the next tick, [`RETRIES`] times in a row at most).
pub fn due(store: &Store, os_build: &str, app_version: &str, now: DateTime<Utc>) -> Option<Why> {
    let Some(last) = store.checks.last() else { return Some(Why::First) };
    let errors_in_a_row = store.checks.iter().rev().take_while(|r| r.os_build == os_build && r.app_version == app_version && r.result == Outcome::Error).count();
    if last.app_version != app_version {
        Some(Why::AppUpdate)
    } else if last.os_build != os_build {
        Some(Why::SystemUpdate)
    } else if now - last.at >= WEEKLY {
        Some(Why::Weekly)
    } else if last.result == Outcome::Error && errors_in_a_row < RETRIES {
        Some(Why::Retry)
    } else {
        None
    }
}

/// What the last Share Check on this system and app version measured (docs/capture-matrix.md "The line"): passed, failed
/// (it saw EchoLedger's test window in the capture), or none (never ran, or could not measure). Read from the file once
/// and kept ([`LAST_CHECK`]) until the store changes ([`Store::update`]).
pub fn last_check_passed(data_dir: &Path) -> Option<bool> {
    let mut kept = LAST_CHECK.lock().unwrap_or_else(|p| p.into_inner());
    if let Some(known) = *kept {
        return known;
    }
    let known = Store::load(data_dir).last_for(&os_build(), app_version()).and_then(|r| match r.result {
        Outcome::Pass => Some(true),
        Outcome::Fail => Some(false),
        Outcome::Error => None,
    });
    *kept = Some(known);
    known
}

/// [`last_check_passed`] as last read; none until read, and again after every change of the store.
static LAST_CHECK: std::sync::Mutex<Option<Option<bool>>> = std::sync::Mutex::new(None);

/// This system's version as the server gets it: "27.3 (26C5035r)" on a Mac, "10.0.26100" on Windows.
pub fn os_build() -> String {
    #[cfg(target_os = "macos")]
    {
        let build = crate::mac_check::native::sysctl_text(c"kern.osversion");
        let version = crate::mac_check::native::version_string();
        if build.is_empty() { version } else { format!("{version} ({build})") }
    }
    #[cfg(windows)]
    {
        crate::audio::platform::windows::os_build().map_or_else(|| "10.0".to_string(), |b| format!("10.0.{b}"))
    }
    #[cfg(not(any(windows, target_os = "macos")))]
    {
        std::env::consts::OS.to_string()
    }
}

/// macOS's version ("27.3"), the key of guided results; the OS build elsewhere.
pub fn os_version() -> String {
    #[cfg(target_os = "macos")]
    {
        crate::mac_check::native::version_string()
    }
    #[cfg(not(target_os = "macos"))]
    {
        os_build()
    }
}

pub fn app_version() -> &'static str {
    env!("CARGO_PKG_VERSION")
}

fn platform_wire() -> &'static str {
    if cfg!(windows) { "windows" } else if cfg!(target_os = "macos") { "macos" } else { std::env::consts::OS }
}

fn windows_build() -> Option<u32> {
    #[cfg(windows)]
    {
        crate::audio::platform::windows::os_build()
    }
    #[cfg(not(windows))]
    {
        None
    }
}

fn remote_session() -> bool {
    #[cfg(windows)]
    {
        <super::win::System as super::win::Affinity>::remote_session(&super::win::System)
    }
    #[cfg(not(windows))]
    {
        false
    }
}

/// The system's name for people ("Windows 11 24H2", "macOS 27.3").
pub fn system_name() -> String {
    status::system_name(Platform::here(), windows_build(), &os_version())
}

// ---- The run -------------------------------------------------------------------------------------------------------

static RUNNING: AtomicBool = AtomicBool::new(false);

/// What the page shows after a run.
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct View {
    pub result: Outcome,
    /// `permission_missing` | `capture_failed` | `control_missing`.
    pub reason: Option<String>,
    pub methods: Vec<MethodResult>,
    /// "macOS 27.3", "Windows 11 24H2".
    pub system: String,
    pub at: DateTime<Utc>,
    /// The captured screen, scaled down (a `data:` URL), for "What others see"; none when nothing was captured.
    pub picture: Option<String>,
    pub width: u32,
    pub height: u32,
    /// Where the test and control windows are in the picture, as fractions of its size (x, y, w, h).
    pub test_area: Option<[f64; 4]>,
    pub control_area: Option<[f64; 4]>,
    /// The app whose window stood in front of the test window at every place it tried, when the check measured nothing
    /// for that ("covered"; a Mac names it, BA-03); none otherwise.
    pub covered_by: Option<String>,
}

/// The check windows' size, in window units (points on a Mac, logical pixels elsewhere).
const PATCH: (f64, f64) = (220.0, 150.0);
const GAP: f64 = 24.0;
/// How long the windows may take to draw, and how long the compositor is given after that.
const DRAW_WAIT: Duration = Duration::from_secs(4);
const SETTLE: Duration = Duration::from_millis(450);
/// The preview's long side.
const PREVIEW_LONG: u32 = 960;

/// One of the check's two windows. On a Mac a non-activating panel from the start, built on the main thread, like the
/// floating windows it stands in for (`overlay::macos::build_on_main_as_panel`).
fn build_patch(app: &AppHandle, label: &str, kind: Kind, at: (f64, f64)) -> tauri::Result<tauri::WebviewWindow> {
    #[cfg(target_os = "macos")]
    let window = {
        let (handle, label) = (app.clone(), label.to_string());
        crate::overlay::macos::build_on_main_as_panel(app, move || build_patch_window(&handle, &label, kind, at)).unwrap_or(Err(tauri::Error::FailedToReceiveMessage))?
    };
    #[cfg(not(target_os = "macos"))]
    let window = build_patch_window(app, label, kind, at)?;
    #[cfg(target_os = "macos")]
    crate::overlay::macos::keep_above_everything(&window);
    Ok(window)
}

/// Whether the check keeps its two windows between runs, hidden, rather than closing them (pure). A Mac kept every closed
/// one alive, hidden, until EchoLedger quit (BA-08: one more after each run), so there the two are hidden after a run
/// and shown again for the next, never more than two. Windows closes them: one shown again there could take the focus
/// from a meeting.
pub fn keeps_windows(macos: bool) -> bool {
    macos
}

/// One of the check's windows at `at`: the one kept from the last run, put there, shown again ([`keeps_windows`]) and
/// its page loaded again, so it says it drew for this run as a new one does (a page that drew last time proves nothing
/// now); else built. One that won't show or reload is closed and built again. A kept one has the capture flag the
/// setting wants now: `apply_all` sets it on every registered window that exists, hidden or not, whenever the setting
/// changes (as for the Live Assist card kept built for its session).
async fn open_patch(app: &AppHandle, label: &'static str, kind: Kind, at: (f64, f64)) -> Result<tauri::WebviewWindow, String> {
    if let Some(window) = app.get_webview_window(label) {
        let _ = window.set_size(tauri::LogicalSize::new(PATCH.0, PATCH.1));
        let _ = window.set_position(tauri::LogicalPosition::new(at.0, at.1));
        if window.show().is_ok() && window.reload().is_ok() {
            #[cfg(target_os = "macos")]
            crate::overlay::macos::keep_above_everything(&window);
            return Ok(window);
        }
        let _ = window.destroy();
    }
    build_patch_blocking(app, label, kind, at).await
}

/// [`build_patch`] on a blocking thread: a build waits for the main thread to make its webview, never on an async worker
/// (the check runs at a cold start after an update, when WebView2 is slowest).
async fn build_patch_blocking(app: &AppHandle, label: &'static str, kind: Kind, at: (f64, f64)) -> Result<tauri::WebviewWindow, String> {
    let app = app.clone();
    match tauri::async_runtime::spawn_blocking(move || build_patch(&app, label, kind, at)).await {
        Ok(built) => built.map_err(|e| e.to_string()),
        Err(e) => Err(e.to_string()),
    }
}

fn build_patch_window(app: &AppHandle, label: &str, kind: Kind, at: (f64, f64)) -> tauri::Result<tauri::WebviewWindow> {
    let builder = WebviewWindowBuilder::new(app, label, WebviewUrl::App("index.html".into()))
        .title(if kind == Kind::Test { "EchoLedger screen-share privacy test" } else { "EchoLedger screen-share privacy control" })
        .inner_size(PATCH.0, PATCH.1)
        .position(at.0, at.1)
        .decorations(false)
        .shadow(false)
        .resizable(false)
        .always_on_top(true)
        .skip_taskbar(true)
        .focused(false)
        .focusable(false)
        .visible(true);
    super::window(app, crate::smoke::isolate(builder), label, kind, |b| b)
}

/// Where the two windows go on each try (logical units from the main screen's corner): [`spots`] on the main screen.
fn places(app: &AppHandle) -> [((f64, f64), (f64, f64)); 3] {
    let (origin, size) = app
        .primary_monitor()
        .ok()
        .flatten()
        .map(|m| {
            let scale = m.scale_factor();
            ((f64::from(m.position().x) / scale, f64::from(m.position().y) / scale), (f64::from(m.size().width) / scale, f64::from(m.size().height) / scale))
        })
        .unwrap_or(((0.0, 0.0), (1280.0, 800.0)));
    spots(origin, size)
}

/// Where the test and the control window go on each try (pure): side by side across the middle of the screen, then a
/// quarter of the way down, then three quarters. A small window of another app in front of the first place (BA-03: a
/// 78×21 widget) leaves another one clear, so the check moves there rather than measure nothing.
pub fn spots(origin: (f64, f64), size: (f64, f64)) -> [((f64, f64), (f64, f64)); 3] {
    let left = origin.0 + size.0 / 2.0 - PATCH.0 - GAP / 2.0;
    let at = |down: f64| {
        let y = origin.1 + (size.1 * down - PATCH.1 / 2.0).clamp(0.0, (size.1 - PATCH.1).max(0.0));
        ((left, y), (left + PATCH.0 + GAP, y))
    };
    [at(0.5), at(0.25), at(0.75)]
}

/// A window's frame in the units [`capture::Shot`] uses (points on a Mac, physical pixels on Windows).
fn frame_units(window: &tauri::WebviewWindow) -> Option<Frame> {
    let (position, size) = (window.inner_position().ok()?, window.inner_size().ok()?);
    let scale = if cfg!(target_os = "macos") { window.scale_factor().ok()? } else { 1.0 };
    Some(((f64::from(position.x) / scale, f64::from(position.y) / scale), (f64::from(size.width) / scale, f64::from(size.height) / scale)))
}

fn reason_of(failure: &Failure) -> &'static str {
    match failure {
        Failure::Permission => "permission_missing",
        Failure::Capture(_) => "capture_failed",
    }
}

fn fraction(r: Rect, width: u32, height: u32) -> [f64; 4] {
    let (w, h) = (f64::from(width.max(1)), f64::from(height.max(1)));
    [f64::from(r.x) / w, f64::from(r.y) / h, f64::from(r.w) / w, f64::from(r.h) / h]
}

/// The preview of a shot as a WebP `data:` URL.
fn preview(frame: &crate::screens::platform::Frame) -> Option<(String, u32, u32)> {
    let encoded = crate::screens::encode::preview(&frame.bgra, frame.width, frame.height, frame.stride, PREVIEW_LONG).ok()?;
    Some((format!("data:image/webp;base64,{}", base64::engine::general_purpose::STANDARD.encode(&encoded.webp)), encoded.width, encoded.height))
}

/// A window's frame: its top-left corner and its size.
pub type Frame = ((f64, f64), (f64, f64));

/// Whether something lies over the test window (pure): a window in front of it whose frame overlaps its frame. A covered
/// test window could read as hidden while it is not, so the check measures nothing then.
pub fn covered(test: Frame, in_front: &[Frame]) -> bool {
    covering(test, in_front).is_some()
}

/// The first of the windows in front of the test window (front to back) that lies over it (pure), if any.
pub fn covering(test: Frame, in_front: &[Frame]) -> Option<usize> {
    let ((x, y), (w, h)) = test;
    in_front.iter().position(|((fx, fy), (fw, fh))| *fx < x + w && x < fx + fw && *fy < y + h && y < fy + fh)
}

/// What a run says covered the test window (pure): in the diagnostics, the app's name when the system gave it (never a
/// window's title), and the name alone for the page.
pub fn covered_words(app: Option<&str>) -> (String, Option<String>) {
    match app.map(str::trim).filter(|name| !name.is_empty()) {
        Some(name) => (format!("a window of {name} in front of it"), Some(name.to_string())),
        None => ("a window in front of it".to_string(), None),
    }
}

/// The frames (points, the main display's top-left corner at 0, 0) of every visible window in front of window
/// `number`, from the system's window list (front to back), each with its app's name (the owner's, which needs no
/// permission; never the window's title); none when it is not in the list.
#[cfg(target_os = "macos")]
fn windows_in_front_of(number: i64) -> Option<Vec<(Frame, Option<String>)>> {
    use objc2_core_foundation::{CFDictionary, CFNumber, CFString, CFType};
    use objc2_core_graphics::{CGWindowListCopyWindowInfo, CGWindowListOption, kCGWindowAlpha, kCGWindowBounds, kCGWindowNumber, kCGWindowOwnerName};

    fn value<'a>(dict: &'a CFDictionary, key: &CFString) -> Option<&'a CFType> {
        // SAFETY: the key is a CFString; the value, when present, is a CF object the dictionary keeps alive.
        let value = unsafe { dict.value((key as *const CFString).cast()) } as *const CFType;
        unsafe { value.as_ref() }
    }
    fn number_of<'a>(dict: &'a CFDictionary, key: &CFString) -> Option<&'a CFNumber> {
        value(dict, key).and_then(|v| v.downcast_ref::<CFNumber>())
    }
    let list = CGWindowListCopyWindowInfo(CGWindowListOption::OptionOnScreenOnly | CGWindowListOption::ExcludeDesktopElements, 0)?;
    // SAFETY: the window-list keys are constants of CoreGraphics.
    let (number_key, bounds_key, alpha_key, owner_key) = unsafe { (kCGWindowNumber, kCGWindowBounds, kCGWindowAlpha, kCGWindowOwnerName) };
    let mut front = Vec::new();
    for i in 0..list.count() {
        // SAFETY: the index is in range; each value of this array is a CFDictionary the array keeps alive.
        let item = unsafe { list.value_at_index(i) } as *const CFType;
        let Some(dict) = (unsafe { item.as_ref() }).and_then(|t| t.downcast_ref::<CFDictionary>()) else { continue };
        if number_of(dict, number_key).and_then(|n| n.as_i64()) == Some(number) {
            return Some(front);
        }
        if number_of(dict, alpha_key).and_then(|a| a.as_f64()).is_some_and(|a| a <= 0.01) {
            continue;
        }
        let Some(bounds) = value(dict, bounds_key).and_then(|v| v.downcast_ref::<CFDictionary>()) else { continue };
        let field = |name: &'static str| number_of(bounds, &CFString::from_static_str(name)).and_then(|n| n.as_f64());
        if let (Some(x), Some(y), Some(w), Some(h)) = (field("X"), field("Y"), field("Width"), field("Height")) {
            let owner = value(dict, owner_key).and_then(|v| v.downcast_ref::<CFString>()).map(|name| name.to_string());
            front.push((((x, y), (w, h)), owner));
        }
    }
    None
}

/// What covers the test window now, for the diagnostics and (a Mac) the app's name for the page: none when nothing does,
/// and none of either when the system could not say. On a Mac the windows in front of it in the window list; on Windows
/// the window hit at its four corners and its middle, named by its class and whose it is (never its title), with the
/// test window's own frame, so a run can tell a window in front from a test window the system does not show where it
/// says it is.
fn test_window_covered(window: &tauri::WebviewWindow, frame: Frame) -> Option<Option<(String, Option<String>)>> {
    #[cfg(target_os = "macos")]
    {
        let pointer = window.ns_window().ok()?;
        // SAFETY: Tauri hands out the window's own NSWindow, alive while `window` is; the number is a plain read.
        let number = unsafe { &*(pointer as *const objc2_app_kit::NSWindow) }.windowNumber() as i64;
        windows_in_front_of(number).map(|front| {
            let frames: Vec<Frame> = front.iter().map(|(frame, _)| *frame).collect();
            covering(frame, &frames).map(|at| covered_words(front[at].1.as_deref()))
        })
    }
    #[cfg(windows)]
    {
        use windows::Win32::Foundation::POINT;
        use windows::Win32::System::Threading::GetCurrentProcessId;
        use windows::Win32::UI::WindowsAndMessaging::{GA_ROOT, GetAncestor, GetClassNameW, GetWindowThreadProcessId, WindowFromPoint};
        let own = window.hwnd().ok()?.0 as isize;
        let ((x, y), (w, h)) = frame;
        let points = [(x + 8.0, y + 8.0), (x + w - 8.0, y + 8.0), (x + 8.0, y + h - 8.0), (x + w - 8.0, y + h - 8.0), (x + w / 2.0, y + h / 2.0)];
        Some(points.iter().find_map(|(px, py)| {
            // SAFETY: plain queries of the window under a screen point, its top-level window, its class and its process.
            unsafe {
                let hit = GetAncestor(WindowFromPoint(POINT { x: *px as i32, y: *py as i32 }), GA_ROOT);
                if hit.0 as isize == own {
                    return None;
                }
                let mut class = [0u16; 128];
                let length = GetClassNameW(hit, &mut class).max(0) as usize;
                let mut pid = 0u32;
                GetWindowThreadProcessId(hit, Some(&raw mut pid));
                let whose = if pid == GetCurrentProcessId() { "EchoLedger's" } else { "another process's" };
                Some((format!("at {px:.0},{py:.0} the screen has {whose} window of class {:?}; the test window is at {x:.0},{y:.0} {w:.0}x{h:.0}", String::from_utf16_lossy(&class[..length.min(class.len())])), None))
            }
        }))
    }
    #[cfg(not(any(windows, target_os = "macos")))]
    {
        let _ = (window, frame);
        None
    }
}

/// Runs the Share Check now. One at a time, never while the guided test's card is open; the windows close (a Mac: hide,
/// [`keeps_windows`]) whatever happens.
pub async fn run(app: &AppHandle, why: Why) -> AppResult<View> {
    if app.get_webview_window(GUIDED_CARD).is_some() {
        return Err(AppError::msg("The test with your phone is still open. Finish it first."));
    }
    if RUNNING.swap(true, Ordering::SeqCst) {
        return Err(AppError::msg("EchoLedger is already checking screen-share privacy."));
    }
    let result = run_inner(app, why).await;
    for label in [CHECK_TEST, CHECK_CONTROL] {
        if let Some(w) = app.get_webview_window(label) {
            if keeps_windows(cfg!(target_os = "macos")) {
                let _ = w.hide();
            } else {
                let _ = w.destroy();
            }
        }
        // The check's windows are gone: their read-back no longer speaks for EchoLedger's own windows.
        app.state::<Privacy>().watch.lock().unwrap_or_else(|p| p.into_inner()).forget(label);
    }
    RUNNING.store(false, Ordering::SeqCst);
    let view = result?;
    let _ = app.emit("privacy:changed", ());
    crate::actions::emit_status(app);
    Ok(view)
}

async fn run_inner(app: &AppHandle, why: Why) -> AppResult<View> {
    let state = app.state::<crate::AppState>();
    let privacy = app.state::<Privacy>();
    let system = system_name();
    #[cfg(target_os = "macos")]
    let allowed = crate::screens::platform::macos::permission();
    #[cfg(not(target_os = "macos"))]
    let allowed = true;
    let mut methods: Vec<MethodResult> = Vec::new();
    let mut best: Option<(capture::Shot, Rect, Rect, Outcome)> = None;
    let mut covered_by: Option<String> = None;
    if !allowed {
        methods.push(MethodResult { method: "sck".into(), result: Outcome::Error, reason: Some("permission_missing".into()), counts: None, detail: None, blank: false });
    } else {
        // Each window says it drew for this run, a kept one too (its page loads again).
        privacy.drawn_labels.lock().unwrap_or_else(|p| p.into_inner()).clear();
        let spots = places(app);
        let (test_at, control_at) = spots[0];
        let test = open_patch(app, CHECK_TEST, Kind::Test, test_at).await.map_err(|e| AppError::msg(format!("The test window could not open: {e}")))?;
        let control = open_patch(app, CHECK_CONTROL, Kind::Control, control_at).await.map_err(|e| AppError::msg(format!("The control window could not open: {e}")))?;
        // Both of the check's own windows by name: the guided card's page says it drew too, and must not count.
        let both_drawn = || {
            let drawn = privacy.drawn_labels.lock().unwrap_or_else(|p| p.into_inner());
            drawn.contains(CHECK_TEST) && drawn.contains(CHECK_CONTROL)
        };
        let deadline = tokio::time::Instant::now() + DRAW_WAIT;
        while !both_drawn() && tokio::time::Instant::now() < deadline {
            let _ = tokio::time::timeout(Duration::from_millis(200), privacy.drawn.notified()).await;
        }
        tokio::time::sleep(SETTLE).await;
        // A window that never drew shows no colour at all, and one something covers shows what covers it: measuring
        // either would pass for nothing. Covered, the two move to the next place and look again (BA-03).
        let drawn = both_drawn();
        let mut frames = None;
        let mut covering = None;
        for (tried, (test_at, control_at)) in spots.iter().enumerate() {
            if tried > 0 {
                let _ = test.set_position(tauri::LogicalPosition::new(test_at.0, test_at.1));
                let _ = control.set_position(tauri::LogicalPosition::new(control_at.0, control_at.1));
                tokio::time::sleep(SETTLE).await;
            }
            frames = frame_units(&test).zip(frame_units(&control));
            let Some((test_frame, _)) = frames else { break };
            covering = if drawn { test_window_covered(&test, test_frame).flatten() } else { None };
            if covering.is_none() {
                break;
            }
        }
        let Some((test_frame, control_frame)) = frames else {
            return Err(AppError::msg("The check's windows did not open."));
        };
        covered_by = covering.as_ref().and_then(|(_, app)| app.clone());
        let is_covered = covering.is_some();
        if !drawn {
            diag::log(&state.data_dir, "Privacy check: the check's windows did not draw.");
            methods.push(MethodResult { method: "none".into(), result: Outcome::Error, reason: Some("capture_failed".into()), counts: None, detail: Some("the check's windows did not draw".into()), blank: false });
        } else if let Some((what, _)) = covering {
            diag::log(&state.data_dir, "Privacy check: another window covered the test window.");
            methods.push(MethodResult { method: "none".into(), result: Outcome::Error, reason: Some("covered".into()), counts: None, detail: Some(format!("another window covered the test window ({what})")), blank: false });
        }
        let shots = if !drawn || is_covered { Vec::new() } else { tokio::task::spawn_blocking(capture::screen_shots).await.map_err(|e| AppError::msg(e.to_string()))? };
        for (method, shot) in shots {
            match shot {
                Ok(shot) => {
                    let test_rect = capture::rect_in(shot.origin, shot.scale, test_frame, 6);
                    let control_rect = capture::rect_in(shot.origin, shot.scale, control_frame, 6);
                    let picture = pixels::Picture { width: shot.frame.width, height: shot.frame.height, stride: shot.frame.stride, bgra: &shot.frame.bgra };
                    let counts = pixels::measure(&picture, test_rect, control_rect);
                    let result = pixels::verdict(counts);
                    let reason = (result == Outcome::Error).then(|| "control_missing".to_string());
                    diag::log(&state.data_dir, &format!("Privacy check {method}: {result:?} (test {} of {} px, control {} of {} px).", counts.test, counts.test_area, counts.control, counts.control_area));
                    let detail = (result != Outcome::Pass).then(|| {
                        let rgb = |r: Option<[u8; 3]>| r.map_or_else(|| "nothing".to_string(), |c| format!("rgb({}, {}, {})", c[0], c[1], c[2]));
                        format!("the control area averages {}, the test area {}, picture {}x{}", rgb(pixels::average(&picture, control_rect)), rgb(pixels::average(&picture, test_rect)), shot.frame.width, shot.frame.height)
                    });
                    let blank = result == Outcome::Error && pixels::uniform(&picture);
                    methods.push(MethodResult { method: method.into(), result, reason, counts: Some(counts), detail, blank });
                    // "What others see": a picture that shows the test window first, else the first that showed the screen.
                    let rank = |o: Outcome| match o {
                        Outcome::Fail => 2,
                        Outcome::Pass => 1,
                        Outcome::Error => 0,
                    };
                    if best.as_ref().is_none_or(|(_, _, _, kept)| rank(result) > rank(*kept)) {
                        best = Some((shot, test_rect, control_rect, result));
                    }
                }
                Err(failure) => {
                    let detail = match &failure {
                        Failure::Capture(message) => {
                            diag::log(&state.data_dir, &format!("Privacy check {method}: the capture failed ({message})."));
                            Some(message.clone())
                        }
                        Failure::Permission => None,
                    };
                    methods.push(MethodResult { method: method.into(), result: Outcome::Error, reason: Some(reason_of(&failure).into()), counts: None, detail, blank: false });
                }
            }
        }
    }
    let outcomes: Vec<Outcome> = methods.iter().map(|m| m.result).collect();
    let result = pixels::combined(&outcomes);
    // Windows before 19041 with "Black box": hidden as a black box, which the result says (and the server hears).
    let black_box = result == Outcome::Pass && black_box_here(state.settings().old_windows_sharing);
    if black_box {
        methods.iter_mut().filter(|m| m.result == Outcome::Pass).for_each(|m| m.reason = Some("old_windows".into()));
    }
    let reason = if result == Outcome::Error { methods.iter().find_map(|m| m.reason.clone()) } else if black_box { Some("old_windows".into()) } else { None };
    let at = Utc::now();
    let record = Record { at, os_build: os_build(), app_version: app_version().into(), result, reason: reason.clone(), methods: methods.clone(), why };
    let before = Store::update(&state.data_dir, |store| store.add(record)).checks.iter().rev().skip(1).find(|r| r.os_build == os_build() && r.app_version == app_version() && r.result != Outcome::Error).map(|r| r.result);
    if let Some((title, body)) = change_notice(before, result, why) {
        use crate::notifications::{Category, allowed, local_minutes, show};
        let settings = state.settings();
        if allowed(&settings, Category::Account, local_minutes()) {
            show(app, &settings, Category::Account, title, body);
        }
    }
    for m in methods.iter().filter(|m| m.method != "none") {
        report(app, ShareCheckReport {
            platform: platform_wire().into(),
            os_build: os_build().chars().take(64).collect(),
            app_version: app_version().into(),
            method: m.method.clone(),
            result: wire(m.result).into(),
            reason: m.reason.clone(),
            meeting_app: None,
            meeting_app_version: None,
            share_mode: None,
        });
    }
    let (picture, width, height, test_area, control_area) = match best.as_ref().and_then(|(shot, t, c, _)| preview(&shot.frame).map(|p| (p, shot, *t, *c))) {
        Some(((url, w, h), shot, t, c)) => (Some(url), w, h, Some(fraction(t, shot.frame.width, shot.frame.height)), Some(fraction(c, shot.frame.width, shot.frame.height))),
        None => (None, 0, 0, None, None),
    };
    Ok(View { result, reason, methods, system, at, picture, width, height, test_area, control_area, covered_by })
}

/// What to tell the person when a run they did not start changed the result on this system and app version (pure),
/// above all that EchoLedger became visible in screen share. A run that measured nothing says nothing.
pub fn change_notice(before: Option<Outcome>, after: Outcome, why: Why) -> Option<(&'static str, &'static str)> {
    if matches!(why, Why::Asked | Why::Onboarding) || after == Outcome::Error || before == Some(after) {
        return None;
    }
    match after {
        Outcome::Fail => Some((
            "EchoLedger may be visible in screen share",
            "The automatic check found EchoLedger in a screen capture on this computer. Open Check screen-share privacy to see what others see.",
        )),
        Outcome::Pass if before == Some(Outcome::Fail) => Some(("EchoLedger is hidden from screen share again", "The automatic check no longer finds it in a screen capture.")),
        _ => None,
    }
}

/// Windows before build 19041 gives a black box instead of leaving the window out (with the setting "Black box").
fn black_box_here(old: crate::settings::OldWindowsSharing) -> bool {
    Platform::here() == Platform::Windows && super::win::wanted(true, windows_build(), old) == super::win::WDA_MONITOR
}

pub fn wire(outcome: Outcome) -> &'static str {
    match outcome {
        Outcome::Pass => "pass",
        Outcome::Fail => "fail",
        Outcome::Error => "error",
    }
}

/// Sends one result to the server, only with "Send diagnostics" on and a signed-in computer; failures are dropped.
pub fn report(app: &AppHandle, body: ShareCheckReport) {
    let state = app.state::<crate::AppState>();
    if !state.settings().send_diagnostics {
        return;
    }
    let Ok(api) = state.api() else { return };
    tauri::async_runtime::spawn(async move {
        let _ = api.share_check_report(&body).await;
    });
}

/// Windows: a window's flag did not read back as set; with diagnostics on the server hears it once per run.
pub fn report_mismatch<R: tauri::Runtime>(app: &tauri::AppHandle<R>) {
    static SENT: AtomicBool = AtomicBool::new(false);
    let Some(state) = app.try_state::<crate::AppState>() else { return };
    if !state.settings().send_diagnostics || SENT.swap(true, Ordering::SeqCst) {
        return;
    }
    let Ok(api) = state.api() else { return };
    let body = ShareCheckReport {
        platform: platform_wire().into(),
        os_build: os_build(),
        app_version: app_version().into(),
        method: "readback".into(),
        result: "fail".into(),
        reason: Some("flag_mismatch".into()),
        meeting_app: None,
        meeting_app_version: None,
        share_mode: None,
    };
    tauri::async_runtime::spawn(async move {
        let _ = api.share_check_report(&body).await;
    });
}

/// For Live Assist (Phase L): two minutes before a scheduled call, the check runs if it is due, and the warning to say
/// once is given for the meeting app when it is not confirmed hidden on this Mac.
pub async fn before_call(app: &AppHandle, meeting: Option<MeetingApp>) -> (Option<View>, Option<String>) {
    let state = app.state::<crate::AppState>();
    let store = Store::load(&state.data_dir);
    let view = if due(&store, &os_build(), app_version(), Utc::now()).is_some() { run(app, Why::BeforeCall).await.ok() } else { None };
    let warning = meeting.filter(|_| cfg!(target_os = "macos")).and_then(|m| {
        let state_now = apps::state_of(m, apps::version(m).as_deref(), &os_version(), &Store::load(&state.data_dir).guided);
        apps::warning_before_call(m, state_now)
    });
    (view, warning)
}

/// The automatic runs: a while after the start, then every few hours, the check runs when it is due and nothing is
/// going on (no recording, no meeting, no share running, onboarding done; on a Mac only with the permission, so it
/// never asks by itself).
pub fn spawn_auto(app: AppHandle) {
    tauri::async_runtime::spawn(async move {
        tokio::time::sleep(Duration::from_secs(90)).await;
        loop {
            let state = app.state::<crate::AppState>();
            let settings = state.settings();
            #[cfg(target_os = "macos")]
            let allowed = crate::screens::platform::macos::permission();
            #[cfg(not(target_os = "macos"))]
            let allowed = true;
            let busy = state.capture.is_recording() || state.detect.meeting().is_some() || app.state::<Privacy>().share_seen.lock().unwrap_or_else(|p| p.into_inner()).is_some();
            let store = Store::load(&state.data_dir);
            if allowed && !busy && settings.onboarding_done && let Some(why) = due(&store, &os_build(), app_version(), Utc::now()) {
                let _ = run(&app, why).await;
            }
            tokio::time::sleep(Duration::from_secs(6 * 60 * 60)).await;
        }
    });
}

// ---- The guided test (Mac) ---------------------------------------------------------------------------------------------

/// A window's bounds in logical points: x, y, width, height.
pub type Bounds = (f64, f64, f64, f64);

/// The test card's size: big enough to read on a phone in a screen share, and the smallest it is made to fit beside
/// the main window (16:9 both).
pub const CARD_SIZE: (f64, f64) = (640.0, 360.0);
pub const CARD_SMALLEST: (f64, f64) = (480.0, 270.0);
const CARD_MARGIN: f64 = 16.0;

fn overlap(a: Bounds, b: Bounds) -> f64 {
    let w = (a.0 + a.2).min(b.0 + b.2) - a.0.max(b.0);
    let h = (a.1 + a.3).min(b.1 + b.3) - a.1.max(b.1);
    if w > 0.0 && h > 0.0 { w * h } else { 0.0 }
}

/// Where the phone-test card goes on `screen` (pure): beside the main window where it fits, right, left, below or above
/// it (made smaller down to [`CARD_SMALLEST`] to fit), so it never covers the question and its answer buttons; with no
/// room beside it, the smallest card in a top corner of the screen (the one that covers less of the window, the left
/// one on a tie): there it covers the window's title and the top of its page, while the question is the page's last
/// section. Centred only when there is no main window.
pub fn card_frame(screen: Bounds, main: Option<Bounds>) -> Bounds {
    let (sx, sy, sw, sh) = screen;
    let Some(m) = main else {
        let (w, h) = CARD_SIZE;
        return (sx + (sw - w) / 2.0, sy + (sh - h) / 2.0, w, h);
    };
    let fit = |room_w: f64, room_h: f64| -> Option<(f64, f64)> {
        let w = CARD_SIZE.0.min(room_w).min(room_h * 16.0 / 9.0);
        (w >= CARD_SMALLEST.0).then_some((w, w * 9.0 / 16.0))
    };
    let clamp_y = |h: f64| (m.1 + (m.3 - h) / 2.0).clamp(sy + CARD_MARGIN, sy + sh - h - CARD_MARGIN);
    let clamp_x = |w: f64| (m.0 + (m.2 - w) / 2.0).clamp(sx + CARD_MARGIN, sx + sw - w - CARD_MARGIN);
    let full_h = sh - 2.0 * CARD_MARGIN;
    let full_w = sw - 2.0 * CARD_MARGIN;
    let right = sx + sw - (m.0 + m.2) - 2.0 * CARD_MARGIN;
    if let Some((w, h)) = fit(right, full_h) {
        return (m.0 + m.2 + CARD_MARGIN, clamp_y(h), w, h);
    }
    let left = m.0 - sx - 2.0 * CARD_MARGIN;
    if let Some((w, h)) = fit(left, full_h) {
        return (m.0 - CARD_MARGIN - w, clamp_y(h), w, h);
    }
    let below = sy + sh - (m.1 + m.3) - 2.0 * CARD_MARGIN;
    if let Some((w, h)) = fit(full_w, below) {
        return (clamp_x(w), m.1 + m.3 + CARD_MARGIN, w, h);
    }
    let above = m.1 - sy - 2.0 * CARD_MARGIN;
    if let Some((w, h)) = fit(full_w, above) {
        return (clamp_x(w), m.1 - CARD_MARGIN - h, w, h);
    }
    let (w, h) = CARD_SMALLEST;
    let top_left = (sx + CARD_MARGIN, sy + CARD_MARGIN, w, h);
    let top_right = (sx + sw - w - CARD_MARGIN, sy + CARD_MARGIN, w, h);
    if overlap(top_right, m) < overlap(top_left, m) { top_right } else { top_left }
}

/// The main window's frame in logical points and the display it is on, when it is on screen.
fn main_frame(app: &AppHandle) -> Option<(Bounds, Option<tauri::Monitor>)> {
    let window = app.get_webview_window(crate::lifecycle::MAIN)?;
    if !window.is_visible().unwrap_or(false) || window.is_minimized().unwrap_or(false) {
        return None;
    }
    let scale = window.scale_factor().ok()?;
    let (at, size) = (window.outer_position().ok()?, window.outer_size().ok()?);
    let frame = (f64::from(at.x) / scale, f64::from(at.y) / scale, f64::from(size.width) / scale, f64::from(size.height) / scale);
    Some((frame, window.current_monitor().ok().flatten()))
}

/// The test with the phone is the Mac's (pure): its card opens there only.
pub fn guided_here(macos: bool) -> AppResult<()> {
    if macos { Ok(()) } else { Err(AppError::msg("The test with your phone is on the Mac. On Windows, Check screen-share privacy shows what others see.")) }
}

/// Opens the big test card (protected like every EchoLedger window) for the guided test of one meeting app. It never
/// takes the focus (the keyboard and VoiceOver stay on the question in the main window) and sits clear of the main
/// window, so it never covers the answer buttons.
pub fn guided_open(app: &AppHandle) -> AppResult<()> {
    if app.get_webview_window(GUIDED_CARD).is_some() {
        return Ok(());
    }
    if RUNNING.load(Ordering::SeqCst) {
        return Err(AppError::msg("Wait for the check to finish, then test with your phone."));
    }
    let (main, shown_on) = main_frame(app).map_or((None, None), |(frame, monitor)| (Some(frame), monitor));
    // The display the main window is on (the primary one without it).
    let monitor = shown_on.or_else(|| app.primary_monitor().ok().flatten());
    let screen = monitor.map_or((0.0, 0.0, 1280.0, 800.0), |m| {
        let s = m.scale_factor();
        (f64::from(m.position().x) / s, f64::from(m.position().y) / s, f64::from(m.size().width) / s, f64::from(m.size().height) / s)
    });
    let (x, y, w, h) = card_frame(screen, main);
    let builder = WebviewWindowBuilder::new(app, GUIDED_CARD, WebviewUrl::App("index.html".into()))
        .title("EchoLedger test card")
        .inner_size(w, h)
        .position(x, y)
        .decorations(false)
        .resizable(false)
        .always_on_top(true)
        .skip_taskbar(true)
        .focused(false)
        .focusable(false)
        .visible(true);
    // A sync command: already on the main thread, where it is built as a panel from the start (it never takes the focus).
    #[cfg(target_os = "macos")]
    let window = crate::overlay::macos::build_as_panel(|| super::window(app, crate::smoke::isolate(builder), GUIDED_CARD, Kind::Test, |b| b));
    #[cfg(not(target_os = "macos"))]
    let window = super::window(app, crate::smoke::isolate(builder), GUIDED_CARD, Kind::Test, |b| b);
    let window = window.map_err(|e| AppError::msg(e.to_string()))?;
    // Its panel style, and it stays on screen while the meeting app is in front (a panel would hide then).
    #[cfg(target_os = "macos")]
    if let Ok(pointer) = window.ns_window() {
        // SAFETY: Tauri hands out the window's own NSWindow, alive while `window` is, on the main thread here.
        let _ = crate::overlay::macos::make_panel(unsafe { &*(pointer as *const objc2_app_kit::NSWindow) });
    }
    #[cfg(not(target_os = "macos"))]
    let _ = window;
    Ok(())
}

pub fn guided_close(app: &AppHandle) {
    if let Some(w) = app.get_webview_window(GUIDED_CARD) {
        let _ = w.destroy();
    }
    app.state::<Privacy>().watch.lock().unwrap_or_else(|p| p.into_inner()).forget(GUIDED_CARD);
}

/// Keeps the answer of a guided test for this app version on this macOS version.
pub fn guided_answer(app: &AppHandle, meeting: MeetingApp, visible: bool) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    let version = apps::installed_version(meeting).unwrap_or_else(|| "unknown".into());
    Store::update(&state.data_dir, |store| store.guided.push(Guided { app: meeting, app_version: version.clone(), os_version: os_version(), visible, at: Utc::now() }));
    app.state::<Privacy>().note_guided_answer();
    diag::log(&state.data_dir, &format!("Guided test, {} {version}: {}.", meeting.name(), if visible { "visible" } else { "hidden" }));
    report(app, ShareCheckReport {
        platform: platform_wire().into(),
        os_build: os_build(),
        app_version: app_version().into(),
        method: "guided".into(),
        result: if visible { "fail" } else { "pass" }.into(),
        reason: None,
        meeting_app: Some(meeting.wire().into()),
        meeting_app_version: Some(version.chars().take(32).collect()),
        share_mode: Some("screen".into()),
    });
    guided_close(app);
    let _ = app.emit("privacy:changed", ());
    crate::actions::emit_status(app);
    Ok(())
}

// ---- The status ----------------------------------------------------------------------------------------------------

/// One meeting app on a Mac, for the badge's list and Settings.
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct AppRow {
    pub app: MeetingApp,
    pub name: &'static str,
    pub version: Option<String>,
    pub state: apps::AppState,
    pub line: String,
    pub needs_test: bool,
}

/// The last run, as the page shows it.
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct LastCheck {
    pub at: DateTime<Utc>,
    pub result: Outcome,
    pub reason: Option<String>,
    pub methods: Vec<MethodResult>,
}

/// Everything the badge and Settings → Screen-share privacy show.
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct PrivacyStatus {
    pub platform: &'static str,
    pub badge: Badge,
    pub badge_label: &'static str,
    pub system: String,
    pub hiding: crate::settings::ShareHiding,
    /// Windows before build 19041.
    pub old_windows: bool,
    pub lines: Vec<super::win::Line>,
    pub demo_seconds_left: Option<u64>,
    pub hidden_by_shortcut: bool,
    /// The safety net took EchoLedger off the screen for a share (macOS).
    pub hidden_for_share: bool,
    /// The person opened the main window during that share: it says it may be in the screen share.
    pub main_in_share: bool,
    /// The main window is hidden from screen shares (v2.0), and until when ("until 14:30"); none: shown.
    pub main_hide: Option<super::share::MainHide>,
    pub main_hidden_until: Option<String>,
    /// A call is detected: "Until this call ends" is offered.
    pub call_detected: bool,
    /// The four windows in screen shares now (their toggles, or the default: hidden during a call, a recording or Live
    /// Assist; outside one the main window is shown).
    pub show_main: bool,
    pub show_pill: bool,
    pub show_card: bool,
    pub show_captions: bool,
    /// A call, a recording or Live Assist is on.
    pub in_call: bool,
    /// Which share that is, counted in this run: the notice closed in one share shows again in the next.
    pub share_number: u64,
    /// The share's sharing bar is on screen: "Show EchoLedger windows" is not offered (they come back when it ends).
    pub bar_on_screen: bool,
    pub share: Option<super::watch::Seen>,
    pub last_check: Option<LastCheck>,
    pub check_running: bool,
    /// The automatic check would run now, and why.
    pub check_due: Option<Why>,
    pub apps: Vec<AppRow>,
    pub zoom_installed: bool,
    /// macOS Screen Recording is allowed (always true elsewhere).
    pub permission: bool,
    /// One of the floating windows is open: "Move to the other display" has something to move.
    pub floating_open: bool,
    pub displays: usize,
}

/// What the badge is made of now: the system, the setting, what the watch saw and the last Share Check here.
fn facts_now(app: &AppHandle, settings: &crate::settings::Settings, last: Option<&Record>) -> (Facts, bool) {
    let privacy = app.state::<Privacy>();
    let platform = Platform::here();
    let build = windows_build();
    let remote = remote_session();
    let watch = privacy.watch.lock().unwrap_or_else(|p| p.into_inner());
    let (mismatch, held, changed_outside) = (watch.any_mismatch(), watch.any_held(), watch.changed_outside());
    drop(watch);
    let black_box = platform == Platform::Windows && build.is_none_or(|b| b < super::win::EXCLUDE_BUILD) && settings.old_windows_sharing == crate::settings::OldWindowsSharing::BlackBox;
    let demo = privacy.demo_active(std::time::Instant::now());
    (Facts { platform, hiding: settings.hide_from_sharing, demo, build, remote, mismatch, held, check: last.map(|r| r.result), black_box }, changed_outside)
}

/// The privacy badge now, without the rest of the status (the Ready check reads it every few seconds; nothing here
/// waits for the main thread).
pub fn badge_now(app: &AppHandle) -> Badge {
    let state = app.state::<crate::AppState>();
    let settings = state.settings();
    let store = Store::load(&state.data_dir);
    status::badge(&facts_now(app, &settings, store.last_for(&os_build(), app_version())).0)
}

pub fn status(app: &AppHandle) -> PrivacyStatus {
    let state = app.state::<crate::AppState>();
    let privacy = app.state::<Privacy>();
    let settings = state.settings();
    let store = Store::load(&state.data_dir);
    let (os, version) = (os_build(), app_version());
    let last = store.last_for(&os, version);
    let (facts, changed_outside) = facts_now(app, &settings, last);
    let (platform, build, remote, mismatch) = (facts.platform, facts.build, facts.remote, facts.mismatch);
    let now = std::time::Instant::now();
    let badge = status::badge(&facts);
    let choice = super::choice_now(app);
    #[cfg(target_os = "macos")]
    let permission = crate::screens::platform::macos::permission();
    #[cfg(not(target_os = "macos"))]
    let permission = true;
    let mut lines = match platform {
        Platform::Windows => super::win::lines(build, remote, settings.old_windows_sharing, mismatch, changed_outside),
        Platform::Mac => mac_lines(permission, super::watch::allowed(&choice, settings.share_one_window, false)),
        Platform::Other => Vec::new(),
    };
    // A card or captions kept off because its flag did not hold: said first.
    for label in privacy.held_back().iter().rev() {
        lines.insert(0, super::win::Line::warning(&super::held_back_line(label)));
    }
    let mac_version = os_version();
    // Read before the answer is put together: no lock is held while the displays are asked of the main thread below.
    let share = privacy.share_seen.lock().unwrap_or_else(|p| p.into_inner()).clone();
    let apps: Vec<AppRow> = if platform == Platform::Mac {
        MeetingApp::ALL
            .into_iter()
            .map(|app| {
                let version = apps::version(app);
                let state = apps::state_of(app, version.as_deref(), &mac_version, &store.guided);
                AppRow { app, name: app.name(), needs_test: apps::needs_test(version.as_deref(), state), line: apps::line(app, state), version, state }
            })
            .collect()
    } else {
        Vec::new()
    };
    PrivacyStatus {
        platform: platform_wire(),
        badge,
        badge_label: badge.label(),
        system: system_name(),
        hiding: settings.hide_from_sharing,
        old_windows: platform == Platform::Windows && build.is_none_or(|b| b < super::win::EXCLUDE_BUILD),
        lines,
        demo_seconds_left: privacy.demo_left(now).map(|d| d.as_secs().max(1)),
        hidden_by_shortcut: privacy.hidden_for(super::HideReason::Person),
        hidden_for_share: privacy.hidden_for(super::HideReason::Share),
        main_in_share: privacy.main_in_share(choice.main_hidden),
        main_hide: settings.main_share_hide.filter(|_| choice.main_hidden),
        main_hidden_until: settings.main_share_hide.filter(|_| choice.main_hidden).map(|h| super::share::until_words(&h, chrono::Local::now())),
        call_detected: super::call_detected(app),
        show_main: !choice.main_hidden,
        show_pill: choice.show_pill,
        show_card: choice.show_card,
        show_captions: choice.show_captions,
        in_call: choice.in_call,
        share_number: privacy.share_number(),
        bar_on_screen: privacy.bar_holds(),
        share,
        last_check: last.map(|r| LastCheck { at: r.at, result: r.result, reason: r.reason.clone(), methods: r.methods.clone() }),
        check_running: RUNNING.load(Ordering::SeqCst),
        check_due: due(&store, &os, version, Utc::now()),
        zoom_installed: apps.iter().any(|a| a.app == MeetingApp::Zoom && a.version.is_some()),
        apps,
        permission,
        floating_open: crate::overlay::floating_open(app),
        displays: app.available_monitors().map(|m| m.len()).unwrap_or(1),
    }
}

/// Without the Screen Recording permission other apps' window titles read empty, so the safety net can't see a share.
pub const NO_PERMISSION_LINE: &str = "EchoLedger needs the Screen Recording permission to notice when you share your whole screen and hide its windows. Allow it in System Settings.";

/// The Mac's amber lines (pure): the safety net can't work without the permission (said only while it is meant to).
pub fn mac_lines(permission: bool, safety_net_on: bool) -> Vec<super::win::Line> {
    if permission || !safety_net_on {
        return Vec::new();
    }
    vec![super::win::Line { fix: Some(super::win::Fix::OpenSettings), ..super::win::Line::warning(NO_PERMISSION_LINE) }]
}

/// "Copy diagnostics": the system, the setting, the last checks and the log lines.
pub fn diagnostics_text(app: &AppHandle) -> String {
    let state = app.state::<crate::AppState>();
    let s = status(app);
    let mut header = vec![
        format!("EchoLedger {} on {} ({})", app_version(), s.system, os_build()),
        format!("Hide from screen sharing: {:?}; badge: {}", s.hiding, s.badge_label),
    ];
    if let Some(last) = &s.last_check {
        let methods: Vec<String> = last.methods.iter().map(|m| format!("{} {}", m.method, wire(m.result))).collect();
        header.push(format!("Last privacy check: {} on {} ({})", wire(last.result), last.at.format("%Y-%m-%d %H:%M"), methods.join(", ")));
    }
    for row in &s.apps {
        header.push(format!("{} ({})", row.line, row.version.as_deref().unwrap_or("not installed")));
    }
    for line in &s.lines {
        header.push(line.text.clone());
    }
    // A Mac: each open floating window's class and style (a non-activating panel floats over a full-screen meeting).
    #[cfg(target_os = "macos")]
    for label in crate::overlay::WINDOWS.into_iter().chain([crate::translate::WINDOW]) {
        if let Some(facts) = app.get_webview_window(label).and_then(|window| crate::overlay::macos::window_facts(&window, label)) {
            header.push(format!("The {}: {}", super::window_name(label), facts.line()));
        }
    }
    diag::text(&header, &diag::read(&state.data_dir))
}

#[cfg(test)]
mod tests {
    use super::*;

    fn at(s: &str) -> DateTime<Utc> {
        DateTime::parse_from_rfc3339(s).unwrap().with_timezone(&Utc)
    }

    fn record(when: &str, os: &str, app: &str, result: Outcome) -> Record {
        Record { at: at(when), os_build: os.into(), app_version: app.into(), result, reason: None, methods: Vec::new(), why: Why::Asked }
    }

    #[test]
    fn the_automatic_check_runs_first_after_updates_and_weekly() {
        let mut store = Store::default();
        let now = at("2026-11-16T10:00:00Z");
        assert_eq!(due(&store, "27.3 (26C5035r)", "1.8.1", now), Some(Why::First));
        store.add(record("2026-11-16T09:00:00Z", "27.3 (26C5035r)", "1.8.1", Outcome::Pass));
        assert_eq!(due(&store, "27.3 (26C5035r)", "1.8.1", now), None, "just checked");
        assert_eq!(due(&store, "27.3 (26C5035r)", "1.8.2", now), Some(Why::AppUpdate));
        assert_eq!(due(&store, "27.4 (26D10)", "1.8.1", now), Some(Why::SystemUpdate));
        assert_eq!(due(&store, "27.3 (26C5035r)", "1.8.1", at("2026-11-23T09:00:00Z")), Some(Why::Weekly));
        assert_eq!(due(&store, "27.3 (26C5035r)", "1.8.1", at("2026-11-23T08:59:00Z")), None);
    }

    #[test]
    fn an_automatic_run_that_measured_nothing_is_tried_again_a_few_times() {
        let mut store = Store::default();
        let now = at("2026-11-16T18:00:00Z");
        store.add(record("2026-11-16T09:00:00Z", "27.3", "1.8.1", Outcome::Pass));
        store.add(record("2026-11-16T10:00:00Z", "27.3", "1.8.1", Outcome::Error));
        assert_eq!(due(&store, "27.3", "1.8.1", now), Some(Why::Retry), "not counted as done for a week");
        store.add(record("2026-11-16T16:00:00Z", "27.3", "1.8.1", Outcome::Error));
        assert_eq!(due(&store, "27.3", "1.8.1", now), Some(Why::Retry));
        store.add(record("2026-11-16T22:00:00Z", "27.3", "1.8.1", Outcome::Error));
        assert_eq!(due(&store, "27.3", "1.8.1", now), None, "three in a row: it waits a week, not every 6 h for ever");
        store.add(record("2026-11-17T04:00:00Z", "27.3", "1.8.1", Outcome::Pass));
        assert_eq!(due(&store, "27.3", "1.8.1", at("2026-11-17T05:00:00Z")), None, "measured again");
    }

    #[test]
    fn the_store_written_from_several_threads_keeps_every_answer() {
        let dir = tempfile::tempdir().unwrap();
        let threads: Vec<_> = (0..8)
            .map(|t| {
                let dir = dir.path().to_path_buf();
                std::thread::spawn(move || {
                    for i in 0..10 {
                        Store::update(&dir, |s| s.guided.push(Guided { app: MeetingApp::Zoom, app_version: format!("{t}.{i}"), os_version: "27.3".into(), visible: false, at: Utc::now() }));
                    }
                })
            })
            .collect();
        threads.into_iter().for_each(|t| t.join().unwrap());
        assert_eq!(Store::load(dir.path()).guided.len(), 80, "no change was lost and no torn read emptied the file");
    }

    #[test]
    fn an_automatic_run_says_when_the_result_changed_above_all_to_visible() {
        let visible = change_notice(Some(Outcome::Pass), Outcome::Fail, Why::Weekly).unwrap();
        assert_eq!(visible.0, "EchoLedger may be visible in screen share");
        assert!(change_notice(None, Outcome::Fail, Why::AppUpdate).is_some(), "the first measure after an update");
        assert_eq!(change_notice(Some(Outcome::Fail), Outcome::Pass, Why::SystemUpdate).map(|n| n.0), Some("EchoLedger is hidden from screen share again"));
        assert_eq!(change_notice(Some(Outcome::Pass), Outcome::Pass, Why::Weekly), None, "nothing changed");
        assert_eq!(change_notice(None, Outcome::Pass, Why::First), None, "hidden from the start needs no news");
        assert_eq!(change_notice(Some(Outcome::Pass), Outcome::Error, Why::Retry), None, "nothing was measured");
        assert_eq!(change_notice(Some(Outcome::Pass), Outcome::Fail, Why::Asked), None, "the person sees the result on the page");
    }

    #[test]
    fn a_covered_test_window_is_told_apart() {
        let test = ((540.0, 400.0), (220.0, 150.0));
        assert!(!covered(test, &[]));
        assert!(!covered(test, &[((0.0, 0.0), (1312.0, 25.0)), ((784.0, 400.0), (220.0, 150.0))]), "the menu bar and the control beside it");
        assert!(covered(test, &[((600.0, 440.0), (40.0, 30.0))]), "a small window over the patch");
        assert!(covered(test, &[((0.0, 0.0), (1312.0, 848.0))]), "a full-screen window in front");
        assert!(!covered(test, &[((760.0, 400.0), (24.0, 150.0))]), "touching its edge is not over it");
    }

    #[test]
    fn a_covered_check_tries_two_more_places_and_names_the_app_in_front() {
        // BA-03: a 78×21 widget of another app at 592,412 stood over the middle of a 1312×848 screen, every time.
        let screen = ((0.0, 0.0), (1312.0, 848.0));
        let places = spots(screen.0, screen.1);
        let widget = ((592.0, 412.0), (78.0, 21.0));
        let test_at = |n: usize| (places[n].0, PATCH);
        assert!(covered(test_at(0), &[widget]), "the middle, as before");
        assert_eq!(places[0], ((1312.0 / 2.0 - PATCH.0 - GAP / 2.0, (848.0 - PATCH.1) / 2.0), (1312.0 / 2.0 + GAP / 2.0, (848.0 - PATCH.1) / 2.0)));
        assert!(!covered(test_at(1), &[widget]) && !covered(test_at(2), &[widget]), "the other two places are clear of it");
        for (test, control) in places {
            assert_eq!(control.0 - test.0, PATCH.0 + GAP, "side by side");
            assert_eq!(control.1, test.1);
            assert!(test.1 >= 0.0 && test.1 + PATCH.1 <= 848.0, "on the screen: {test:?}");
        }
        assert!(places[1].0.1 < places[0].0.1 && places[0].0.1 < places[2].0.1);
        // A screen too short for three apart keeps them on it.
        for (test, _) in spots((0.0, 25.0), (800.0, 160.0)) {
            assert!(test.1 >= 25.0 && test.1 + PATCH.1 <= 185.0, "{test:?}");
        }
        // The first window over it is the one named, by its app (never a window's title); without a name, a window.
        assert_eq!(covering(test_at(0), &[((0.0, 0.0), (1312.0, 25.0)), widget, ((0.0, 0.0), (1312.0, 848.0))]), Some(1));
        assert_eq!(covered_words(Some("WPS Office")), ("a window of WPS Office in front of it".to_string(), Some("WPS Office".to_string())));
        assert_eq!(covered_words(Some("  ")), ("a window in front of it".to_string(), None));
        assert_eq!(covered_words(None).1, None);
        // The run moves both windows to the next place and looks again, and the page hears whose window it was.
        let code = include_str!("check.rs");
        let inner = &code[code.find("async fn run_inner(").unwrap()..];
        let inner = &inner[..inner.find("\n}\n").unwrap()];
        assert!(inner.contains("for (tried, (test_at, control_at)) in spots.iter().enumerate() {"));
        assert!(inner.contains("let _ = test.set_position(tauri::LogicalPosition::new(test_at.0, test_at.1));"));
        assert!(inner.contains("if covering.is_none() {\n                break;"));
        assert!(inner.contains("covered_by = covering.as_ref().and_then(|(_, app)| app.clone());"));
        assert!(inner.contains("control_area, covered_by })"));
    }

    #[test]
    fn a_mac_hides_the_check_s_two_windows_after_a_run_and_shows_them_again_for_the_next() {
        // BA-08: each run on a Mac left one more test window alive, hidden, until EchoLedger quit.
        assert!(keeps_windows(true));
        assert!(!keeps_windows(false), "Windows closes them");
        let code = include_str!("check.rs");
        let run = &code[code.find("pub async fn run(app: &AppHandle, why: Why)").unwrap()..];
        let run = &run[..run.find("\n}\n").unwrap()];
        assert!(run.contains("if keeps_windows(cfg!(target_os = \"macos\")) {\n                let _ = w.hide();\n            } else {\n                let _ = w.destroy();"));
        // The next run takes the kept windows rather than build two more, and each must say it drew for this run: a kept
        // page that drew last time proves nothing now (one not on screen would read as hidden).
        let inner = &code[code.find("async fn run_inner(").unwrap()..];
        let inner = &inner[..inner.find("\n}\n").unwrap()];
        assert!(inner.contains("let test = open_patch(app, CHECK_TEST, Kind::Test, test_at)"));
        assert!(inner.contains("let control = open_patch(app, CHECK_CONTROL, Kind::Control, control_at)"));
        assert!(!inner.contains("build_patch_blocking("));
        let cleared = inner.find("privacy.drawn_labels.lock().unwrap_or_else(|p| p.into_inner()).clear();").expect("drawn cleared each run");
        assert!(cleared < inner.find("let test = open_patch(").unwrap());
        assert!(!inner.contains(".retain("), "nothing from the last run counts as drawn");
        let open = &code[code.find("async fn open_patch(").unwrap()..];
        let open = &open[..open.find("\n}\n").unwrap()];
        // Shown again where this run puts it, at its size, and its page loaded again; one that won't is closed and built
        // again, as is a missing one. Its capture flag follows the setting while it is kept, as every registered
        // window's does.
        for line in ["window.set_size(tauri::LogicalSize::new(PATCH.0, PATCH.1));", "window.set_position(tauri::LogicalPosition::new(at.0, at.1));", "if window.show().is_ok() && window.reload().is_ok() {", "let _ = window.destroy();"] {
            assert!(open.contains(line), "{line}");
        }
        assert!(open.trim_end().ends_with("build_patch_blocking(app, label, kind, at).await"), "built when none is kept or the kept one failed");
        let all = include_str!("mod.rs");
        let all = &all[all.find("pub fn apply_all<").unwrap()..];
        assert!(all.contains("for (label, kind) in privacy.registered() {\n        let Some(window) = app.get_webview_window(&label) else { continue };"));
    }

    #[test]
    fn the_badge_reads_the_last_measured_check_of_this_version() {
        let mut store = Store::default();
        store.add(record("2026-11-10T09:00:00Z", "27.2", "1.8.1", Outcome::Fail));
        store.add(record("2026-11-16T09:00:00Z", "27.3", "1.8.1", Outcome::Pass));
        store.add(record("2026-11-16T10:00:00Z", "27.3", "1.8.1", Outcome::Error));
        assert_eq!(store.last_for("27.3", "1.8.1").map(|r| r.result), Some(Outcome::Pass), "an error measured nothing");
        assert_eq!(store.last_for("27.2", "1.8.1").map(|r| r.result), Some(Outcome::Fail));
        assert_eq!(store.last_for("27.4", "1.8.1"), None, "a new macOS is not checked yet");
        let mut only_error = Store::default();
        only_error.add(record("2026-11-16T10:00:00Z", "27.3", "1.8.1", Outcome::Error));
        assert_eq!(only_error.last_for("27.3", "1.8.1").map(|r| r.result), Some(Outcome::Error));
    }

    #[test]
    fn the_store_keeps_its_last_runs_and_survives_a_restart() {
        let dir = tempfile::tempdir().unwrap();
        let mut store = Store::default();
        for i in 0..(KEEP_CHECKS + 3) {
            store.add(record("2026-11-16T09:00:00Z", "27.3", &format!("1.8.{i}"), Outcome::Pass));
        }
        store.save(dir.path());
        let back = Store::load(dir.path());
        assert_eq!(back.checks.len(), KEEP_CHECKS);
        assert_eq!(back, store);
        // What is kept: results only, no picture.
        let text = std::fs::read_to_string(store_path(dir.path())).unwrap();
        assert!(!text.contains("data:image") && !text.contains("picture"));
    }

    #[test]
    fn the_phone_test_card_sits_clear_of_the_main_window() {
        let laptop = (0.0, 0.0, 1512.0, 982.0);
        // The main window on the left half: the card beside it, full size, level with it.
        let left_half = (0.0, 38.0, 756.0, 900.0);
        let card = card_frame(laptop, Some(left_half));
        assert_eq!((card.2, card.3), CARD_SIZE);
        assert_eq!(card.0, 756.0 + 16.0);
        assert_eq!(overlap(card, left_half), 0.0);
        // Settings' usual size in the middle of a laptop: no room beside it, so the smallest card in the top left
        // corner, over the window's title and the top of the page, well above the question at the page's end.
        let middle = (256.0, 120.0, 1000.0, 740.0);
        let card = card_frame(laptop, Some(middle));
        assert_eq!(card, (16.0, 16.0, CARD_SMALLEST.0, CARD_SMALLEST.1));
        assert!(card.1 + card.3 <= middle.1 + middle.3 / 2.0, "it covers at most the window's top part");
        // On a wider screen the same window has room to its right, at a smaller size.
        let wide = card_frame((0.0, 0.0, 1920.0, 1080.0), Some((300.0, 120.0, 1000.0, 740.0)));
        assert_eq!(overlap(wide, (300.0, 120.0, 1000.0, 740.0)), 0.0, "{wide:?}");
        assert!(wide.2 >= CARD_SMALLEST.0 && (wide.2 / wide.3 - 16.0 / 9.0).abs() < 1e-9);
        // A wide window high up: below it.
        let top = (100.0, 40.0, 1300.0, 520.0);
        let card = card_frame(laptop, Some(top));
        assert!(card.1 >= 40.0 + 520.0 && overlap(card, top) == 0.0, "{card:?}");
        // Full screen: the smallest card in the top left corner, never centred over the question.
        let full = (0.0, 0.0, 1512.0, 982.0);
        let card = card_frame(laptop, Some(full));
        assert_eq!(card, (16.0, 16.0, CARD_SMALLEST.0, CARD_SMALLEST.1));
        assert!(card.1 + card.3 < 982.0 / 2.0, "the top half only");
        // The main window kept to the left: the top right corner covers less of it.
        let narrow_left = (0.0, 0.0, 1300.0, 982.0);
        assert_eq!(card_frame(laptop, Some(narrow_left)).0, 1512.0 - 480.0 - 16.0);
        // A main window pushed to the top right: the corner that covers the least of it.
        let top_right = (900.0, 0.0, 612.0, 600.0);
        let card = card_frame((0.0, 0.0, 1100.0, 650.0), Some(top_right));
        assert_eq!(overlap(card, top_right), 0.0, "{card:?}");
        // No main window on screen: centred.
        assert_eq!(card_frame(laptop, None), ((1512.0 - 640.0) / 2.0, (982.0 - 360.0) / 2.0, 640.0, 360.0));
    }

    #[test]
    fn the_status_reads_its_locks_before_it_asks_the_main_thread() {
        // The answer asks the main thread for the displays: a lock read in the same statement would be held across that
        // wait (the kind of lock that froze the Mac build), so every lock is read before the answer is put together.
        let source = include_str!("check.rs");
        let status = &source[source.find("pub fn status(app: &AppHandle) -> PrivacyStatus {").unwrap()..];
        let status = &status[..status.find("\n}\n").unwrap()];
        let literal = &status[status.find("\n    PrivacyStatus {").expect("the answer is a PrivacyStatus literal")..];
        assert!(literal.contains("app.available_monitors()"), "the displays are asked inside the answer");
        for lock in [".lock()", "lock(&", ".read()", ".write()", ".try_lock()"] {
            assert!(!literal.contains(lock), "`{lock}` inside the PrivacyStatus literal is held while the main thread is asked");
        }
        assert!(status.find("let share = privacy.share_seen.lock()").unwrap() < status.find("\n    PrivacyStatus {").unwrap(), "the share is read first");
    }

    #[test]
    fn the_phone_test_card_opens_on_a_mac_only() {
        assert!(guided_here(true).is_ok());
        let refused = guided_here(false).unwrap_err().to_string();
        assert!(refused.contains("on the Mac") && refused.contains("Check screen-share privacy"), "{refused}");
        // The sync command asks before it builds the card (on Windows a window built there would deadlock).
        let commands = include_str!("../commands.rs");
        let card = &commands[commands.find("pub fn share_check_card(").unwrap()..];
        let card = &card[..card.find("\n}\n").unwrap()];
        assert!(card.find("guided_here(cfg!(target_os = \"macos\"))?").unwrap() < card.find("guided_open(&app)").unwrap());
    }

    #[test]
    fn the_phone_test_card_never_takes_the_focus() {
        let source = include_str!("check.rs");
        let open = &source[source.find("pub fn guided_open(").unwrap()..];
        let open = &open[..open.find("\n}\n").unwrap()];
        assert!(open.contains(".focused(false)") && open.contains(".focusable(false)"), "the keyboard and VoiceOver stay on the question");
        assert!(open.contains("card_frame(screen, main)"), "placed clear of the main window");
    }

    #[test]
    fn a_mac_without_screen_recording_is_told_the_safety_net_cannot_work() {
        let lines = mac_lines(false, true);
        assert_eq!(lines.len(), 1);
        assert_eq!(lines[0].text, NO_PERMISSION_LINE);
        assert_eq!(lines[0].fix, Some(super::super::win::Fix::OpenSettings), "with the button to System Settings");
        assert!(lines[0].warning);
        assert!(mac_lines(true, true).is_empty());
        assert!(mac_lines(false, false).is_empty(), "the safety net is off anyway (Off, one window)");
    }

    #[test]
    fn the_report_carries_only_the_documented_fields() {
        let body = ShareCheckReport {
            platform: "macos".into(),
            os_build: "27.3 (26C5035r)".into(),
            app_version: "1.8.1".into(),
            method: "sck".into(),
            result: "pass".into(),
            reason: None,
            meeting_app: None,
            meeting_app_version: None,
            share_mode: None,
        };
        let json = serde_json::to_value(&body).unwrap();
        let mut keys: Vec<&str> = json.as_object().unwrap().keys().map(String::as_str).collect();
        keys.sort();
        assert_eq!(keys, ["app_version", "meeting_app", "meeting_app_version", "method", "os_build", "platform", "reason", "result", "share_mode"]);
    }
}
