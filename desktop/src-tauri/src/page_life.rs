//! A window's page runs in a process of its own, and that process can end while EchoLedger runs: a crash, a computer out
//! of memory, a person who ends it in Task Manager. Recording never depends on it (`audio`), but the window stays empty
//! until its page is loaded again. On a Mac the window library does that by itself. On Windows nothing did: the window
//! stayed empty for as long as it was open. So each window EchoLedger builds is watched here (`privacy::window`):
//! - its page's process ended: the page is loaded again, and reads the state of now as it does when it starts;
//! - the browser process under every window ended: WebView2 has closed them all, and nothing in them can be loaded
//!   again, so each one that is still asked for is built again (`lifecycle::lost`).
//!
//! A page that only answers slowly is left alone, and WebView2 starts its helper processes (graphics, sound) again
//! itself.

use std::time::{Duration, Instant};

use tauri::{Runtime, WebviewWindow};

/// A page that ended this often within [`LATELY`] is loaded again at once; after that it waits [`LATER`] each time.
pub const AT_ONCE: usize = 3;
pub const LATELY: Duration = Duration::from_secs(60);
pub const LATER: Duration = Duration::from_secs(30);

/// How long a page that ended `now` waits before it is loaded again (pure); `ends` are its ends before, kept here. One
/// that ends each time it is loaded must not take the processor from a running recording.
pub fn wait(ends: &mut Vec<Instant>, now: Instant) -> Duration {
    ends.retain(|end| now.saturating_duration_since(*end) < LATELY);
    ends.push(now);
    if ends.len() <= AT_ONCE { Duration::ZERO } else { LATER }
}

/// Watches the window's processes for as long as it is open (Windows; a Mac's window library does it itself).
pub fn watch<R: Runtime>(window: &WebviewWindow<R>) {
    #[cfg(windows)]
    if cfg!(debug_assertions) {
        let watched = window.clone();
        let _ = window.with_webview(move |webview| {
            use webview2_com::Microsoft::Web::WebView2::Win32::{
                COREWEBVIEW2_PROCESS_FAILED_KIND, COREWEBVIEW2_PROCESS_FAILED_KIND_BROWSER_PROCESS_EXITED, COREWEBVIEW2_PROCESS_FAILED_KIND_RENDER_PROCESS_EXITED,
            };
            use webview2_com::ProcessFailedEventHandler;
            let mut ends = Vec::new();
            let heard = ProcessFailedEventHandler::create(Box::new(move |_, args| {
                let Some(args) = args else { return Ok(()) };
                let mut kind = COREWEBVIEW2_PROCESS_FAILED_KIND::default();
                // SAFETY: WebView2's own event, read on the thread it is given on.
                unsafe { args.ProcessFailedKind(&mut kind)? };
                // Never from inside the event: WebView2 is still in the middle of it.
                let window = watched.clone();
                if kind == COREWEBVIEW2_PROCESS_FAILED_KIND_RENDER_PROCESS_EXITED {
                    let wait = wait(&mut ends, Instant::now());
                    eprintln!("[echoledger] the page of the {} window ended; it is loaded again in {} s", window.label(), wait.as_secs());
                    tauri::async_runtime::spawn(async move {
                        tokio::time::sleep(wait).await;
                        if let Err(e) = window.reload() {
                            eprintln!("[echoledger] the page of the {} window could not be loaded again: {e}", window.label());
                        }
                    });
                } else if kind == COREWEBVIEW2_PROCESS_FAILED_KIND_BROWSER_PROCESS_EXITED {
                    eprintln!("[echoledger] the browser under the {} window ended", window.label());
                    tauri::async_runtime::spawn_blocking(move || crate::lifecycle::lost(&window));
                }
                Ok(())
            }));
            let mut token = 0i64;
            // SAFETY: WebView2's COM calls on the controller this window owns, made on the thread Tauri runs this on.
            unsafe {
                if let Ok(core) = webview.controller().CoreWebView2() {
                    let _ = core.add_ProcessFailed(&heard, &mut token);
                }
            }
        });
    }
    #[cfg(not(windows))]
    let _ = window;
}

/// What the smoke test ends ([`end`]).
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Under {
    Pages,
    /// The one process under every window (Windows; a Mac's web views share none that a page's window depends on).
    Browser,
}

/// The smoke test only: ends the processes of `windows` as a crash does, and says how many there were.
pub fn end<R: Runtime>(windows: &[WebviewWindow<R>], under: Under) -> Result<usize, String> {
    let mut ids: Vec<u32> = Vec::new();
    for window in windows {
        let (answer, answered) = std::sync::mpsc::channel();
        window
            .with_webview(move |webview| {
                let _ = answer.send(processes(&webview, under));
            })
            .map_err(|e| e.to_string())?;
        ids.extend(answered.recv_timeout(Duration::from_secs(10)).map_err(|_| format!("the {} window gave no answer", window.label()))??);
    }
    ids.sort_unstable();
    ids.dedup();
    ids.iter().try_for_each(|id| kill(*id))?;
    Ok(ids.len())
}

/// The process of this view's page; none while a new one is being started.
#[cfg(target_os = "macos")]
fn processes(webview: &tauri::webview::PlatformWebview, under: Under) -> Result<Vec<u32>, String> {
    use objc2::runtime::AnyObject;
    use objc2::{msg_send, sel};
    if under == Under::Browser {
        return Ok(Vec::new());
    }
    let view: *mut AnyObject = webview.inner().cast();
    // SAFETY: the window's own WKWebView, on the main thread, asked first whether it has the method.
    unsafe {
        let Some(view) = view.as_ref() else { return Err("no web view".into()) };
        let known: bool = msg_send![view, respondsToSelector: sel!(_webProcessIdentifier)];
        if !known {
            return Err("this macOS does not say which process a page is in".into());
        }
        let id: i32 = msg_send![view, _webProcessIdentifier];
        Ok(u32::try_from(id).ok().filter(|id| *id > 1).into_iter().collect())
    }
}

/// The processes of that kind under this view's browser, as WebView2 lists them.
#[cfg(windows)]
fn processes(webview: &tauri::webview::PlatformWebview, under: Under) -> Result<Vec<u32>, String> {
    use webview2_com::Microsoft::Web::WebView2::Win32::{COREWEBVIEW2_PROCESS_KIND, COREWEBVIEW2_PROCESS_KIND_BROWSER, COREWEBVIEW2_PROCESS_KIND_RENDERER, ICoreWebView2Environment8};
    use windows::core::Interface;
    let wanted = match under {
        Under::Pages => COREWEBVIEW2_PROCESS_KIND_RENDERER,
        Under::Browser => COREWEBVIEW2_PROCESS_KIND_BROWSER,
    };
    let list = || -> windows::core::Result<Vec<u32>> {
        let mut found = Vec::new();
        // SAFETY: WebView2's COM calls on this window's own environment, on the thread Tauri runs this on.
        unsafe {
            let all = webview.environment().cast::<ICoreWebView2Environment8>()?.GetProcessInfos()?;
            let mut count = 0u32;
            all.Count(&mut count)?;
            for index in 0..count {
                let process = all.GetValueAtIndex(index)?;
                let (mut kind, mut id) = (COREWEBVIEW2_PROCESS_KIND::default(), 0i32);
                process.Kind(&mut kind)?;
                process.ProcessId(&mut id)?;
                if kind == wanted {
                    found.extend(u32::try_from(id).ok().filter(|id| *id > 0));
                }
            }
        }
        Ok(found)
    };
    list().map_err(|e| e.to_string())
}

#[cfg(not(any(target_os = "macos", windows)))]
fn processes(_: &tauri::webview::PlatformWebview, _: Under) -> Result<Vec<u32>, String> {
    Err("only on Windows and a Mac".into())
}

/// One that ended by itself meanwhile is no error.
#[cfg(unix)]
fn kill(id: u32) -> Result<(), String> {
    #[cfg(target_os = "macos")]
    if let Ok(id) = i32::try_from(id) {
        // SAFETY: it takes any number; this one is a page of this app's own.
        if unsafe { libc::kill(id, libc::SIGKILL) } != 0 {
            let why = std::io::Error::last_os_error();
            if why.raw_os_error() != Some(libc::ESRCH) {
                return Err(format!("the page's process could not be ended: {why}"));
            }
        }
    }
    let _ = id;
    Ok(())
}

#[cfg(windows)]
fn kill(id: u32) -> Result<(), String> {
    use windows::Win32::Foundation::CloseHandle;
    use windows::Win32::System::Threading::{OpenProcess, PROCESS_TERMINATE, TerminateProcess};
    // SAFETY: a process under this app's own windows; its handle is closed here.
    unsafe {
        let Ok(process) = OpenProcess(PROCESS_TERMINATE, false, id) else { return Ok(()) };
        let ended = TerminateProcess(process, 1);
        let _ = CloseHandle(process);
        ended.map_err(|e| format!("the process could not be ended: {e}"))
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_page_that_ended_is_loaded_again_at_once_and_one_that_keeps_ending_waits() {
        let start = Instant::now();
        let at = |seconds: u64| start + Duration::from_secs(seconds);
        let mut ends = Vec::new();
        assert_eq!([0, 1, 2].map(|s| wait(&mut ends, at(s))), [Duration::ZERO; 3], "also when it ends again while it loads");
        assert_eq!(wait(&mut ends, at(3)), LATER);
        assert_eq!(wait(&mut ends, at(34)), LATER, "still ending at every load");
        // A quiet minute: as new, and nothing is kept of a long day.
        assert_eq!(wait(&mut ends, at(34 + LATELY.as_secs())), Duration::ZERO);
        assert_eq!(ends.len(), 1);
    }

    #[test]
    fn every_window_is_watched() {
        let privacy = include_str!("privacy/mod.rs");
        let window = &privacy[privacy.find("pub fn window<'a").unwrap()..];
        assert!(window[..window.find("\n}\n").unwrap()].contains("crate::page_life::watch(&window);"), "the one place where windows are built");
        let own = include_str!("page_life.rs");
        let watch = &own[own.find("pub fn watch<").unwrap()..own.find("pub enum Under").unwrap()];
        for step in ["add_ProcessFailed(", "window.reload()", "crate::lifecycle::lost(&window)"] {
            assert!(watch.contains(step), "{step}");
        }
    }
}
