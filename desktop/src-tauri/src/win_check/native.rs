//! The real [`WinProbe`]: the Windows build, the microphone switches, the microphone and this computer's speakers
//! through the capture backend, the meeting apps by their program or Store package, the captions and the recording
//! controls as Windows sees them, one screen frame through the screen capture. Only "Run Windows check" uses it; nothing
//! it hears or captures is kept. The tests use fakes (`win_check.rs`), so this part is proved by the manual check on a
//! real Windows computer (docs/MANUAL_QA.md).

use std::path::PathBuf;
use std::sync::mpsc::channel;
use std::time::{Duration, Instant};

use tauri::{AppHandle, Manager};
use windows::Win32::Foundation::{HWND, RECT};
use windows::Win32::Graphics::Gdi::{MONITOR_DEFAULTTONULL, MonitorFromRect};
use windows::Win32::Media::Audio::{PlaySoundW, SND_ASYNC, SND_MEMORY, SND_NODEFAULT};
use windows::Win32::System::Registry::{HKEY, HKEY_CURRENT_USER, HKEY_LOCAL_MACHINE, REG_ROUTINE_FLAGS, RRF_RT_ANY, RRF_RT_REG_SZ, RRF_SUBKEY_WOW6432KEY, RegGetValueW};
use windows::Win32::UI::WindowsAndMessaging::{GWL_EXSTYLE, GetWindowLongPtrW, GetWindowRect, IsWindowVisible, WS_EX_NOACTIVATE, WS_EX_TOPMOST};
use windows::core::{HSTRING, PCWSTR};

use super::{WinApp, WinProbe, WinWindow, registry_string};
use crate::audio::health::peak_level;
use crate::audio::platform::windows::{WindowsBackend, os_build};
use crate::audio::platform::{self, CaptureBackend, Streams};
use crate::audio::types::{AudioChunk, Channel};
use crate::lifecycle::{self, Phase};
use crate::mac_check::{FrameProblem, collect_samples, tone_wav};
use crate::overlay;
use crate::permissions::Access;
use crate::screens::platform::{Native, ScreenSystem, Wanted};
use crate::screens::privacy::{HoldReason, WHOLE_SCREEN};

/// What `lifecycle` calls the check's use of a window.
const USE: &str = "win_check";
/// How long the captions and the pill may take to open.
const WINDOW_WAIT: Duration = Duration::from_secs(5);

/// Runs a started capture for `seconds`, or until `stop`, and returns the samples of `wanted`.
fn listen(mut backend: Box<dyn CaptureBackend>, rx: std::sync::mpsc::Receiver<AudioChunk>, wanted: Channel, seconds: u32, stop: &dyn Fn() -> bool, meanwhile: impl FnOnce()) -> Vec<f32> {
    meanwhile();
    let samples = collect_samples(&rx, wanted, Duration::from_secs(u64::from(seconds)), stop);
    backend.stop();
    samples
}

/// A text value from the registry; none when it is not there.
fn registry_text(root: HKEY, key: &str, value: &str) -> Option<String> {
    let mut buffer = [0u16; 256];
    let mut size = (buffer.len() * 2) as u32;
    let (key, value) = (HSTRING::from(key), HSTRING::from(value));
    // SAFETY: the buffer and its size in bytes are valid for the call, which writes at most that many bytes.
    let status = unsafe { RegGetValueW(root, &key, &value, RRF_RT_REG_SZ, None, Some(buffer.as_mut_ptr().cast()), Some(&mut size)) };
    // A value that did not fit (ERROR_MORE_DATA) leaves `size` at the bytes it needs: nothing is read then.
    if !status.is_ok() {
        return None;
    }
    let text = registry_string(&buffer, size);
    (!text.is_empty()).then_some(text)
}

/// The maker and the model as the computer's firmware gives them ("Dell Inc.", "XPS 13 9340"); empty when not given.
pub fn brand_and_model() -> (String, String) {
    const BIOS: &str = r"HARDWARE\DESCRIPTION\System\BIOS";
    let read = |value| registry_text(HKEY_LOCAL_MACHINE, BIOS, value).unwrap_or_default();
    (read("SystemManufacturer"), read("SystemProductName"))
}

pub struct NativeProbe {
    pub app: AppHandle,
}

impl WinProbe for NativeProbe {
    fn build(&self) -> Option<u32> {
        os_build()
    }

    fn microphone(&self) -> Access {
        match crate::audio::health::microphone_permission() {
            "allowed" => Access::Allowed,
            "denied" => Access::Denied,
            _ => Access::Unknown,
        }
    }

    fn listen_to_microphone(&self, seconds: u32, stop: &dyn Fn() -> bool) -> Result<f32, String> {
        let (tx, rx) = channel();
        let backend = platform::start(Streams { mic: true, system: false }, tx).map_err(|e| e.to_string())?;
        Ok(peak_level(&listen(backend, rx, Channel::Mic, seconds, stop, || {})))
    }

    /// On Windows 11 a recording leaves EchoLedger's own sound out (process loopback), so it could not hear a tone the
    /// app plays: the check listens to the speakers as a whole instead (endpoint loopback, as Windows 10 records) while
    /// the app plays the tone. The tone stops the moment `stop` says a recording started.
    fn record_while_tone_plays(&self, seconds: u32, stop: &dyn Fn() -> bool) -> Result<Vec<f32>, String> {
        let tone = tone_wav()?;
        let (tx, rx) = channel();
        let backend = WindowsBackend::start_endpoint(Streams { mic: false, system: true }, tx).map_err(|e| e.to_string())?;
        let samples = listen(Box::new(backend), rx, Channel::System, seconds, stop, || {
            std::thread::sleep(Duration::from_millis(300)); // the capture settles first
            if !stop() {
                // SAFETY: SND_MEMORY plays the bytes in place; `tone` outlives the sound, which is stopped below before
                // it is dropped.
                let _ = unsafe { PlaySoundW(PCWSTR(tone.as_ptr().cast()), None, SND_MEMORY | SND_ASYNC | SND_NODEFAULT) };
            }
        });
        // SAFETY: a null sound stops whatever this process plays.
        let _ = unsafe { PlaySoundW(PCWSTR::null(), None, SND_MEMORY) };
        drop(tone);
        Ok(samples)
    }

    fn is_installed(&self, app: &WinApp) -> bool {
        installed(app)
    }

    fn overlay_windows(&self) -> Vec<WinWindow> {
        const LABELS: [&str; 2] = [overlay::OVERLAY, overlay::PILL];
        for label in LABELS {
            lifecycle::show(&self.app, label, USE);
        }
        let until = Instant::now() + WINDOW_WAIT;
        while Instant::now() < until && lifecycle::phases(&self.app, &LABELS).iter().any(|(_, phase)| *phase != Phase::Ready) {
            std::thread::sleep(Duration::from_millis(100));
        }
        let facts = LABELS.map(|label| {
            let wanted_hidden = crate::privacy::wanted_for(&self.app, label).unwrap_or(false);
            self.app
                .get_webview_window(label)
                .and_then(|window| window.hwnd().ok())
                .map(|hwnd| window_facts(label, hwnd.0 as isize, wanted_hidden))
                .unwrap_or_else(|| WinWindow::missing(label))
        });
        for label in LABELS {
            lifecycle::hide(&self.app, label, USE);
        }
        facts.to_vec()
    }

    fn capture_one_frame(&self) -> Result<(), FrameProblem> {
        let wanted = Wanted { mode: WHOLE_SCREEN, meeting: None, excluded: &[], site_rules: &[] };
        let target = Native.find_target(&wanted).map_err(|reason| match reason {
            HoldReason::Permission => FrameProblem::Permission,
            other => FrameProblem::Other(format!("{other:?}")),
        })?;
        let mut capture = Native.open(target).map_err(FrameProblem::Other)?;
        // The frame is dropped here: nothing is written anywhere.
        match capture.grab().map_err(FrameProblem::Other)? {
            Some(_frame) => Ok(()),
            None => Err(FrameProblem::Other("The screen did not answer.".into())),
        }
    }
}

/// One floating window as Windows sees it.
fn window_facts(label: &'static str, hwnd: isize, wanted_hidden: bool) -> WinWindow {
    let handle = HWND(hwnd as *mut _);
    // SAFETY: reading a window's style, rectangle and visibility; a handle that went away meanwhile reads as zero.
    let style = unsafe { GetWindowLongPtrW(handle, GWL_EXSTYLE) } as u32;
    let mut rect = RECT::default();
    let on_screen = unsafe { GetWindowRect(handle, &mut rect) }.is_ok() && !unsafe { MonitorFromRect(&rect, MONITOR_DEFAULTTONULL) }.0.is_null();
    WinWindow {
        label,
        exists: true,
        visible: unsafe { IsWindowVisible(handle) }.as_bool(),
        on_screen,
        topmost: style & WS_EX_TOPMOST.0 != 0,
        no_activate: style & WS_EX_NOACTIVATE.0 != 0,
        hidden_from_capture: crate::screens::platform::windows::hidden_from_capture(hwnd),
        wanted_hidden,
    }
}

/// Where an app may be: the folder Windows keeps for a Store package of this user, the folders Zoom installs to (for
/// this user or for all), and the App Paths entry the other installers register (Chrome, Edge, Firefox).
fn installed(app: &WinApp) -> bool {
    let env = |name: &str| std::env::var_os(name).map(PathBuf::from);
    if let Some(package) = app.package
        && env("LOCALAPPDATA").is_some_and(|local| local.join("Packages").join(package).is_dir())
    {
        return true;
    }
    if app.image == "zoom.exe" {
        let zoom = |root: Option<PathBuf>| root.is_some_and(|root| root.join("Zoom").join("bin").join("Zoom.exe").is_file());
        if zoom(env("APPDATA")) || zoom(env("ProgramFiles")) || zoom(env("ProgramFiles(x86)")) {
            return true;
        }
    }
    app_path_registered(app.image)
}

/// `Software\Microsoft\Windows\CurrentVersion\App Paths\<image>` is there, for this user or for all (either view).
fn app_path_registered(image: &str) -> bool {
    let key = HSTRING::from(format!(r"Software\Microsoft\Windows\CurrentVersion\App Paths\{image}"));
    let views = [RRF_RT_ANY, RRF_RT_ANY | RRF_SUBKEY_WOW6432KEY];
    [HKEY_CURRENT_USER, HKEY_LOCAL_MACHINE].into_iter().any(|root| {
        views.into_iter().any(|flags: REG_ROUTINE_FLAGS| {
            let mut size = 0u32;
            // SAFETY: asks only for the default value's size; no data is written.
            unsafe { RegGetValueW(root, &key, PCWSTR::null(), flags, None, None, Some(&mut size)) }.is_ok()
        })
    })
}
