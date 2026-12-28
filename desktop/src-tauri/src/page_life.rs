//! A window's page runs in a process of its own, and that process can end while EchoLedger runs: a crash, a computer out
//! of memory, a person who ends it in Task Manager. Recording never depends on it (`audio`), but the window stays empty
//! until its page is loaded again. On Windows nothing did that. On a Mac the window library asked for it once and never
//! looked whether it worked: a page that ended twice within a second stayed away (macOS 15, December 2026). So
//! EchoLedger does it itself, on both:
//! - a page's process ended: the page is loaded again, and reads the state of now as it does when it starts. One that
//!   does not say within [`BACK_AFTER`] that it listens is loaded once more, then its window is built again;
//! - the browser process under every window ended (Windows): WebView2 has closed them all, and nothing in them can be
//!   loaded again, so each one that is still asked for is built again (`lifecycle::lost`), once the main thread answers
//!   quickly again ([`wait_for_calm`]).
//!
//! A page that only answers slowly is left alone, and WebView2 starts its helper processes (graphics, sound) again
//! itself.

use std::collections::HashMap;
use std::sync::{Condvar, LazyLock, Mutex};
use std::time::{Duration, Instant};

use tauri::{AppHandle, Runtime, WebviewWindow};

/// A page that ended this often within [`LATELY`] is loaded again at once; after that it waits [`LATER`] each time.
pub const AT_ONCE: usize = 3;
pub const LATELY: Duration = Duration::from_secs(60);
pub const LATER: Duration = Duration::from_secs(30);
/// How long a page that is loaded again may take to say that it listens.
pub const BACK_AFTER: Duration = Duration::from_secs(10);

/// The ends of one window's page: the late ones, and how many there ever were.
#[derive(Debug, Default)]
pub struct Ends {
    late: Vec<Instant>,
    count: u64,
}

impl Ends {
    /// The page ended `now`: which end it is, and how long it waits before it is loaded again (pure). One that ends each
    /// time it is loaded must not take the processor from a running recording.
    pub fn another(&mut self, now: Instant) -> (u64, Duration) {
        self.late.retain(|end| now.saturating_duration_since(*end) < LATELY);
        self.late.push(now);
        self.count += 1;
        (self.count, if self.late.len() <= AT_ONCE { Duration::ZERO } else { LATER })
    }
}

/// By the window's label.
static ENDS: LazyLock<Mutex<HashMap<String, Ends>>> = LazyLock::new(Mutex::default);

fn ends() -> std::sync::MutexGuard<'static, HashMap<String, Ends>> {
    ENDS.lock().unwrap_or_else(|p| p.into_inner())
}

/// What comes next, [`BACK_AFTER`] after a page was loaded again (pure).
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Next {
    /// It is back, or it ended once more and that end is seen to by itself, or this window's page never says it listens,
    /// or the window was closed, and what is under its label now is another one.
    Nothing,
    LoadAgain,
    BuildAgain,
}

/// `tries` is how often it was loaded since it ended, `standing` which window it was and how often its page had said that
/// it listens (`lifecycle::standing`), as it ended and now.
pub fn next(tries: u32, standing: Option<((u64, u64), (u64, u64))>, ended_again: bool) -> Next {
    match standing {
        Some((then, now)) if now.0 == then.0 && now.1 <= then.1 && !ended_again => {
            if tries < 2 {
                Next::LoadAgain
            } else {
                Next::BuildAgain
            }
        }
        _ => Next::Nothing,
    }
}

/// The process of `window`'s page ended. Returns at once: the page is never loaded from inside the system's own event.
pub fn ended<R: Runtime>(window: WebviewWindow<R>) {
    let (end, wait) = ends().entry(window.label().to_string()).or_default().another(Instant::now());
    let then = crate::lifecycle::standing(&window);
    eprintln!("[echoledger] the page of the {} window ended; it is loaded again in {} s", window.label(), wait.as_secs());
    tauri::async_runtime::spawn(async move {
        tokio::time::sleep(wait).await;
        let mut tries = 0;
        loop {
            if let Err(e) = window.reload() {
                eprintln!("[echoledger] the page of the {} window could not be loaded again: {e}", window.label());
            }
            tries += 1;
            tokio::time::sleep(BACK_AFTER).await;
            let ended_again = ends().get(window.label()).is_some_and(|ends| ends.count != end);
            match next(tries, then.zip(crate::lifecycle::standing(&window)), ended_again) {
                Next::Nothing => return,
                Next::LoadAgain => eprintln!("[echoledger] the page of the {} window is not back after {} s: once more", window.label(), BACK_AFTER.as_secs()),
                Next::BuildAgain => {
                    eprintln!("[echoledger] the page of the {} window does not come back: the window is built again", window.label());
                    tauri::async_runtime::spawn_blocking(move || crate::lifecycle::lost(&window, then.map_or(0, |(number, _)| number)));
                    return;
                }
            }
        }
    });
}

/// The main thread answers within this on a computer that has time for it.
pub const QUICK: Duration = Duration::from_millis(100);
/// It answered that quickly for so long: windows are built again.
pub const CALM_FOR: Duration = Duration::from_secs(3);
/// A computer that is never calm: built all the same after this. Nobody is to be without a window for more than a minute.
pub const CALM_AT_LATEST: Duration = Duration::from_secs(20);

/// Whether windows may be built again after the browser process under all of them ended (pure). To build one holds the app's
/// main thread until WebView2 answers, and on a computer that was busy it never did (27 December 2026): so it is asked
/// first how fast it answers. That makes such a freeze rarer. It does not rule it out.
#[derive(Clone, Copy, Debug)]
pub struct Calm {
    from: Instant,
    quick_since: Option<Instant>,
}

impl Calm {
    pub fn new(now: Instant) -> Self {
        Self { from: now, quick_since: None }
    }

    /// The main thread was asked at `asked` and answered `now`: true when windows may be built. Only an answer says so: a
    /// main thread that stands still is given nothing more to do.
    pub fn answered(&mut self, asked: Instant, now: Instant) -> bool {
        if now.saturating_duration_since(asked) > QUICK {
            self.quick_since = None;
        } else {
            self.quick_since.get_or_insert(asked);
        }
        self.quick_since.is_some_and(|since| now.saturating_duration_since(since) >= CALM_FOR) || now.saturating_duration_since(self.from) >= CALM_AT_LATEST
    }
}

/// Windows wait to be built.
static WAITS: Mutex<bool> = Mutex::new(false);
/// They had to, at some time since the app started.
static WAITED: std::sync::atomic::AtomicBool = std::sync::atomic::AtomicBool::new(false);
static CALM: Condvar = Condvar::new();

/// Whether a window that has to be built waits for a calm main thread.
pub fn builds_wait() -> bool {
    *WAITS.lock().unwrap_or_else(|p| p.into_inner())
}

/// Whether the browser process ended, a window had no answer or the call window was given up since the app started: from then
/// on the building of every window has an end (`overlay::call::limit`). Not before: a first web view on a cold computer may take
/// longer, and without the main window there is no app.
pub fn has_waited() -> bool {
    WAITED.load(std::sync::atomic::Ordering::SeqCst)
}

/// Returns once windows may be built. Never on the main thread or a thread of the runtime.
pub fn until_calm() {
    let waits = WAITS.lock().unwrap_or_else(|p| p.into_inner());
    drop(CALM.wait_while(waits, |waits| *waits).unwrap_or_else(|p| p.into_inner()));
}

/// From now on windows wait to be built until the main thread is calm ([`Calm`]). Told by every window whose browser process
/// ended, and by the call window as it is given up; the first one counts.
pub fn wait_for_calm<R: Runtime>(app: &AppHandle<R>) {
    if std::mem::replace(&mut *WAITS.lock().unwrap_or_else(|p| p.into_inner()), true) {
        return;
    }
    WAITED.store(true, std::sync::atomic::Ordering::SeqCst);
    let app = app.clone();
    std::thread::spawn(move || {
        let from = Instant::now();
        let (mut calm, mut slowest) = (Calm::new(from), Duration::ZERO);
        loop {
            let (answer, answered) = std::sync::mpsc::channel();
            let asked = Instant::now();
            // No answer at all: the app is ending.
            if app.run_on_main_thread(move || { let _ = answer.send(()); }).is_err() || answered.recv().is_err() {
                break;
            }
            slowest = slowest.max(asked.elapsed());
            if calm.answered(asked, Instant::now()) {
                break;
            }
            std::thread::sleep(QUICK);
        }
        eprintln!("[echoledger] windows are built again after {:.1} s; the main thread's slowest answer took {} ms", from.elapsed().as_secs_f32(), slowest.as_millis());
        *WAITS.lock().unwrap_or_else(|p| p.into_inner()) = false;
        // A call's small bar and window first: the bar alone says that the recording goes on.
        crate::overlay::call::may_build();
        std::thread::sleep(QUICK * 3);
        CALM.notify_all();
    });
}

/// The call window and its small bar have a watch of their own (`overlay::call::crash`), which also finds a page that hangs
/// and gives one up that keeps failing. Two would load each page twice, and close a window the other one builds. On a Mac
/// theirs is told nothing, so [`ended`] loads the page there, as the window library did.
fn has_its_own_watch(label: &str) -> bool {
    crate::overlay::call::WINDOWS.contains(&label)
}

/// Watches the window's processes for as long as it is open (Windows; a Mac tells the app: `lib.rs`).
pub fn watch<R: Runtime>(window: &WebviewWindow<R>) {
    if has_its_own_watch(window.label()) {
        return;
    }
    #[cfg(windows)]
    {
        let watched = window.clone();
        let number = crate::lifecycle::standing(window).map_or(0, |(number, _)| number);
        let _ = window.with_webview(move |webview| {
            use webview2_com::Microsoft::Web::WebView2::Win32::{
                COREWEBVIEW2_PROCESS_FAILED_KIND, COREWEBVIEW2_PROCESS_FAILED_KIND_BROWSER_PROCESS_EXITED, COREWEBVIEW2_PROCESS_FAILED_KIND_RENDER_PROCESS_EXITED,
            };
            use tauri::Manager;
            use webview2_com::ProcessFailedEventHandler;
            let heard = ProcessFailedEventHandler::create(Box::new(move |_, args| {
                let Some(args) = args else { return Ok(()) };
                let mut kind = COREWEBVIEW2_PROCESS_FAILED_KIND::default();
                // SAFETY: WebView2's own event, read on the thread it is given on.
                unsafe { args.ProcessFailedKind(&mut kind)? };
                let window = watched.clone();
                if kind == COREWEBVIEW2_PROCESS_FAILED_KIND_RENDER_PROCESS_EXITED {
                    ended(window);
                } else if kind == COREWEBVIEW2_PROCESS_FAILED_KIND_BROWSER_PROCESS_EXITED {
                    eprintln!("[echoledger] the browser under the {} window ended", window.label());
                    wait_for_calm(window.app_handle());
                    tauri::async_runtime::spawn_blocking(move || crate::lifecycle::lost(&window, number));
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

/// The window library believes that the main window is off the screen, because [`show_behind`] put it there without it.
#[cfg(windows)]
static UNKNOWN_TO_THE_LIBRARY: std::sync::atomic::AtomicBool = std::sync::atomic::AtomicBool::new(false);

/// Puts a window on the screen behind all others, without the keyboard. Not by the library, whose show brings it in front.
pub fn show_behind<R: Runtime>(window: &WebviewWindow<R>) {
    let target = window.clone();
    let _ = window.run_on_main_thread(move || {
        #[cfg(target_os = "macos")]
        if let Ok(pointer) = target.ns_window() {
            // SAFETY: the window's own NSWindow, on the main thread.
            let ns_window: &objc2_app_kit::NSWindow = unsafe { &*(pointer as *const objc2_app_kit::NSWindow) };
            ns_window.orderBack(None);
        }
        #[cfg(windows)]
        if let Ok(own) = target.hwnd() {
            use windows::Win32::UI::WindowsAndMessaging::{HWND_BOTTOM, SWP_NOACTIVATE, SWP_NOMOVE, SWP_NOSIZE, SWP_SHOWWINDOW, SetWindowPos};
            UNKNOWN_TO_THE_LIBRARY.store(true, std::sync::atomic::Ordering::SeqCst);
            // SAFETY: EchoLedger's own window, on the thread that owns it.
            let _ = unsafe { SetWindowPos(own, Some(HWND_BOTTOM), 0, 0, 0, 0, SWP_NOMOVE | SWP_NOSIZE | SWP_NOACTIVATE | SWP_SHOWWINDOW) };
        }
        #[cfg(not(any(target_os = "macos", windows)))]
        let _ = target.show();
    });
}

/// The main window came in front. After [`show_behind`] the library hears now that it is on the screen: else it would
/// take it off with the next change of a style (Maximize), as it did with the captions (`overlay::styles`).
pub fn main_in_front(window: &tauri::Window) {
    #[cfg(windows)]
    if UNKNOWN_TO_THE_LIBRARY.swap(false, std::sync::atomic::Ordering::SeqCst) {
        let _ = window.show();
    }
    #[cfg(not(windows))]
    let _ = window;
}

/// What the smoke test ends ([`end`]).
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Under {
    Pages,
    /// The one process under every window (Windows only).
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
    use windows::Win32::Foundation::{CloseHandle, WAIT_OBJECT_0};
    use windows::Win32::System::Threading::{OpenProcess, PROCESS_SYNCHRONIZE, PROCESS_TERMINATE, TerminateProcess, WaitForSingleObject};
    // SAFETY: a process under this app's own windows; its handle is closed here.
    unsafe {
        let Ok(process) = OpenProcess(PROCESS_TERMINATE | PROCESS_SYNCHRONIZE, false, id) else { return Ok(()) };
        let ended = TerminateProcess(process, 1);
        // For one that is ending by itself at this moment Windows says "access denied".
        let is_over = ended.is_ok() || WaitForSingleObject(process, 5_000) == WAIT_OBJECT_0;
        let _ = CloseHandle(process);
        if is_over { Ok(()) } else { ended.map_err(|e| format!("the process could not be ended: {e}")) }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_page_that_ended_is_loaded_again_at_once_and_one_that_keeps_ending_waits() {
        let start = Instant::now();
        let at = |seconds: u64| start + Duration::from_secs(seconds);
        let mut ends = Ends::default();
        assert_eq!([0, 1, 2].map(|s| ends.another(at(s))), [(1, Duration::ZERO), (2, Duration::ZERO), (3, Duration::ZERO)], "also when it ends again while it loads");
        assert_eq!(ends.another(at(3)), (4, LATER));
        assert_eq!(ends.another(at(34)), (5, LATER), "still ending at every load");
        // A quiet minute: as new, and nothing is kept of a long day.
        assert_eq!(ends.another(at(34 + LATELY.as_secs())), (6, Duration::ZERO));
        assert_eq!(ends.late.len(), 1);
    }

    #[test]
    fn a_page_that_does_not_come_back_is_loaded_once_more_and_then_its_window_is_built_again() {
        let (silent, back) = (Some(((1, 1), (1, 1))), Some(((1, 1), (1, 2))));
        assert_eq!(next(1, back, false), Next::Nothing, "it said that it listens");
        assert_eq!(next(1, silent, false), Next::LoadAgain);
        assert_eq!(next(2, silent, false), Next::BuildAgain);
        assert_eq!(next(2, back, false), Next::Nothing);
        // Closed and opened again meanwhile: the new window is not judged by the old one's page.
        assert_eq!(next(1, Some(((1, 1), (2, 1))), false), Next::Nothing);
        // Two ends at once: only the later one goes on, so no window is built twice.
        assert_eq!(next(1, silent, true), Next::Nothing);
        assert_eq!(next(2, silent, true), Next::Nothing);
        assert_eq!(next(1, None, false), Next::Nothing, "a window whose page never says it, or one that is gone");
        // Both steps fit into what the smoke test waits.
        assert!(BACK_AFTER * 2 < crate::smoke::BACK_WITHIN);
    }

    #[test]
    fn windows_are_built_again_once_the_main_thread_is_calm_and_at_the_latest_after_twenty_seconds() {
        let start = Instant::now();
        // When windows are built, if the main thread takes `took` to answer the question asked at that time.
        let built = |took: &dyn Fn(Duration) -> Duration| {
            let (mut calm, mut at) = (Calm::new(start), Duration::ZERO);
            loop {
                let answer = at + took(at);
                if calm.answered(start + at, start + answer) {
                    return answer;
                }
                at = answer + QUICK;
            }
        };
        let (ms, secs) = (Duration::from_millis, Duration::from_secs);
        let calm = built(&|_| ms(2));
        assert!(calm >= CALM_FOR && calm < CALM_FOR + ms(200), "{calm:?}");
        // One slow answer, and the three seconds begin anew.
        let once = built(&|at| if at >= ms(2_500) && at < ms(2_700) { ms(400) } else { ms(2) });
        assert!(once >= ms(2_500) + CALM_FOR && once < secs(7), "{once:?}");
        // Always busy: not before the last moment, and then with the first answer.
        for took in [ms(101), ms(700), secs(4)] {
            let never = built(&|_| took);
            assert!(never >= CALM_AT_LATEST && never <= CALM_AT_LATEST + took + QUICK, "{took:?}: {never:?}");
        }
        // It stood still for a minute: with its first answer, not before.
        assert_eq!(built(&|_| secs(60)), secs(60));
        // A window that waits so long is still back in what the smoke test waits, and has most of its minute left.
        assert!(CALM_AT_LATEST < crate::smoke::BACK_WITHIN);
        assert!(CALM_FOR < CALM_AT_LATEST && CALM_AT_LATEST * 2 < crate::overlay::call::crash::LOAD_WITHIN);
    }

    #[test]
    fn every_window_waits_for_the_calm_before_it_is_built_again() {
        assert!(!builds_wait(), "nothing waits in an app whose browser process lives");
        until_calm();
        let own = include_str!("page_life.rs");
        let watch = &own[own.find("pub fn watch<").unwrap()..own.find("pub enum Under").unwrap()];
        assert!(watch.find("wait_for_calm(window.app_handle());").unwrap() < watch.find("crate::lifecycle::lost(&window, number)").unwrap());
        let lifecycle = include_str!("lifecycle.rs");
        let build = &lifecycle[lifecycle.find("fn spawn_build(").unwrap()..];
        let build = &build[..build.find("\n}\n").unwrap()];
        let waits = build.find("crate::page_life::until_calm();").unwrap();
        assert!(build.find("spawn_blocking(").unwrap() < waits && waits < build.find("build_now(&app, label)").unwrap(), "{build}");
        // After it had to wait once each of them has an end, and one that was ended is tried again; at a start none has.
        assert!(!has_waited());
        let now = &lifecycle[lifecycle.find("fn build_now(").unwrap()..];
        let now = &now[..now.find("\n}\n").unwrap()];
        assert!(now.contains("#[cfg(windows)]\n    if crate::page_life::has_waited() {\n        return crate::overlay::call::limit::on_main(app, build);"), "{now}");
        assert!(build.contains("let again = built.is_err() && left > 0 && crate::page_life::has_waited() && slots(&app).still_building(label);"), "{build}");
        // The call's own first.
        let calm = &own[own.find("pub fn wait_for_calm<").unwrap()..own.find("pub fn watch<").unwrap()];
        assert!(calm.find("crate::overlay::call::may_build();").unwrap() < calm.find("CALM.notify_all();").unwrap(), "{calm}");
    }

    #[test]
    fn the_call_window_is_watched_once() {
        for label in crate::overlay::call::WINDOWS {
            assert!(has_its_own_watch(label), "{label}");
        }
        for label in crate::lifecycle::LABELS.into_iter().chain([crate::translate::WINDOW]) {
            assert!(!has_its_own_watch(label), "{label}");
        }
        let own = include_str!("page_life.rs");
        let watch = &own[own.find("pub fn watch<").unwrap()..];
        assert!(watch.find("if has_its_own_watch(window.label()) {\n        return;\n    }").unwrap() < watch.find("add_ProcessFailed(").unwrap());
        assert!(include_str!("overlay/call/mod.rs").contains("core.add_ProcessFailed("), "its own");
        // A Mac's: loaded once each time, never built again from here (no window of the two says that it listens there).
        assert!(crate::overlay::call::WINDOWS.iter().all(|label| !crate::lifecycle::LABELS.contains(label)));
        assert_eq!(next(1, None, false), Next::Nothing);
    }

    #[test]
    fn every_window_is_watched_on_both_systems() {
        let privacy = include_str!("privacy/mod.rs");
        let window = &privacy[privacy.find("pub fn window<'a").unwrap()..];
        assert!(window[..window.find("\n}\n").unwrap()].contains("crate::page_life::watch(&window);"), "the one place where windows are built");
        let own = include_str!("page_life.rs");
        let watch = &own[own.find("pub fn watch<").unwrap()..own.find("pub enum Under").unwrap()];
        for step in ["add_ProcessFailed(", "ended(window)", "crate::lifecycle::lost(&window, number)"] {
            assert!(watch.contains(step), "{step}");
        }
        let lib = include_str!("lib.rs");
        let mac = lib.find("builder = builder.on_web_content_process_terminate(").expect("a Mac's");
        assert!(lib[..mac].trim_end().ends_with("#[cfg(target_os = \"macos\")]\n    {"));
        assert!(lib[mac..].split("});").next().unwrap().contains("page_life::ended(window)"));
    }
}
