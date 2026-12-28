//! How EchoLedger runs and quits as an app.
//!
//! On a Mac it is a normal app (since v1.8.1): in the Dock with its dot, in ⌘Tab and in Force Quit Applications, with its
//! menu bar icon as well. Closing the main window keeps it running, as Slack and Zoom do: the Dock icon and the menu bar
//! icon stay, and a click on the Dock icon opens the window again (`RunEvent::Reopen`). Started at login (`--autostart`)
//! it is in the Dock with no window and leaves the focus where it was. On Windows it lives in the notification area as
//! before. EchoLedger hides its windows from screen sharing only, never itself from other software (`privacy`).
//!
//! Every quit really quits, and none loses a recording: the menu bar icon's and the app menu's Quit (⌘Q) stop and keep a
//! running recording first ([`keep`]), then exit; on a Mac, so do the Dock's Quit and logging out,
//! restarting or shutting down, which macOS asks through `applicationShouldTerminate:` (`mac`). One keeping serves every
//! quit ([`QuitSave`]): a second Quit while it runs waits for it, and macOS is told to wait while it runs. When Windows says
//! that its log-out was called off, the recording goes on ([`goes_on`]).

use std::future::Future;
use std::sync::OnceLock;
use std::sync::atomic::{AtomicBool, Ordering};
use std::time::Duration;
#[cfg(any(windows, test))]
use std::time::Instant;

use tokio::sync::watch;

pub mod goes_on;

/// What the run loop does with an exit request (pure): the last window closing (no code) keeps EchoLedger running, in
/// the notification area or the menu bar and on a Mac the Dock; an explicit quit (`AppHandle::exit`: the menu bar icon's
/// and the app menu's Quit) or the updater's restart (a code) exits.
pub fn keep_running(code: Option<i32>) -> bool {
    code.is_none()
}

/// Whether a start takes the focus from the app in front (pure). Opened by the person, it does (macOS brings a newly
/// opened app forward); started at login, or as the smoke test beside the person's own work, it does not.
#[cfg(any(target_os = "macos", test))]
pub fn takes_focus_at_launch(autostart: bool, smoke: bool) -> bool {
    !autostart && !smoke
}

/// The keeping of a running recording before a quit, one for every quit: the first quit runs it, a quit that comes while
/// it runs (⌘Q twice, the Dock's Quit during the menu's) waits for it, and a quit after it goes on at once. Its end is
/// sent even when the keeping panics, so nobody waits for ever. A quit that came to nothing makes it ready for the next
/// one ([`QuitSave::again`]).
pub struct QuitSave {
    at: watch::Sender<Kept>,
}

/// Where the keeping stands.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
enum Kept {
    NotYet,
    Runs,
    Done,
}

impl Default for QuitSave {
    fn default() -> Self {
        Self { at: watch::Sender::new(Kept::NotYet) }
    }
}

/// Sends the end of the keeping when it is dropped: after the save, or while a panic unwinds through it.
struct Finished<'a>(&'a watch::Sender<Kept>);

impl Drop for Finished<'_> {
    fn drop(&mut self) {
        self.0.send_replace(Kept::Done);
    }
}

impl QuitSave {
    /// A quit is keeping the recording now.
    pub fn saving(&self) -> bool {
        *self.at.borrow() == Kept::Runs
    }

    /// Runs `save` for the first quit; any other waits until it ended.
    pub async fn run<F: Future<Output = ()>>(&self, save: impl FnOnce() -> F) {
        let first = self.at.send_if_modified(|at| {
            let first = *at == Kept::NotYet;
            if first {
                *at = Kept::Runs;
            }
            first
        });
        if !first {
            let _ = self.at.subscribe().wait_for(|at| *at != Kept::Runs).await;
            return;
        }
        let _finished = Finished(&self.at);
        save().await;
    }

    /// The quit that was kept for did not come (a log-out was called off), or something records after it: the next quit keeps
    /// again. A keeping that runs goes on, and whoever waits for it.
    pub fn again(&self) {
        self.at.send_if_modified(|at| {
            let kept = *at == Kept::Done;
            if kept {
                *at = Kept::NotYet;
            }
            kept
        });
    }
}

/// Windows ends the app (`win::ends`).
static ENDING: AtomicBool = AtomicBool::new(false);

/// Whether the app is being ended from outside, and nothing calls that off any more.
pub fn ending() -> bool {
    ENDING.load(Ordering::SeqCst)
}

/// The recordings that somebody stopped a moment ago: their files are still being finished. Not one whose stop failed: the mark
/// of it goes, or its sign-in is let go of, and nothing is waited for.
fn being_stopped(state: &crate::AppState) -> Vec<String> {
    let mut stopped = state.session_link.lock().unwrap_or_else(|p| p.into_inner()).all_being_stopped().to_vec();
    stopped.retain(|one| state.recording_sign_ins.of(one).is_some());
    stopped
}

tokio::task_local! {
    /// The stop that runs here is a quit's own ([`keep`]).
    static BY_QUIT: ();
}

/// Whether a quit stops the recording here, and not the person or the end of its call.
pub fn by_quit() -> bool {
    BY_QUIT.try_with(|()| ()).is_ok()
}

/// `step` as a quit's own.
#[cfg(test)]
pub fn as_quit<T>(step: impl FnOnce() -> T) -> T {
    BY_QUIT.sync_scope((), step)
}

/// How often a quit looks whether a stopped recording is stored, and how long it may take once its files are finished.
const STORED_POLL: Duration = Duration::from_millis(50);
const STORED_WITHIN: Duration = Duration::from_secs(3);

/// What every quit keeps before it ends the app: a running recording, and one that was stopped a moment ago. An end in the
/// middle of finishing its files can leave some that no later start can read.
pub async fn keep(app: &tauri::AppHandle) {
    use tauri::Manager;
    // Still starting: nothing records yet. A keeping that another quit began is waited for all the same.
    let Some(state) = app.try_state::<crate::AppState>() else {
        if quit_save().saving() {
            crate::actions::save_before_quit(app).await;
        }
        return;
    };
    let runs = state.capture.info().map(|info| info.client_ref);
    // Somebody stopped it already, and its last words may still be waited for.
    let mut stopped = being_stopped(&state);
    stopped.extend(runs.clone().filter(|runs| state.stream.ended(runs)));
    let still_runs = || runs.is_some() && state.capture.info().map(|info| info.client_ref) == runs;
    BY_QUIT.scope((), keep_also(quit_save(), still_runs, || crate::actions::save_before_quit(app))).await;
    rest(&state, stopped, runs).await;
}

/// `save` keeps as the first quit, or waits for the keeping that runs. That one may have begun before the recording which this
/// quit has to keep, and leaves it running (`still_runs`): then once more.
async fn keep_also<F: Future<Output = ()>>(quits: &QuitSave, still_runs: impl Fn() -> bool, save: impl Fn() -> F) {
    save().await;
    if still_runs() {
        quits.again();
        save().await;
    }
}

/// The recordings that are not stored yet once the quit's own stop is through: `stopped`, which somebody else had stopped before,
/// and the one that ran, `runs`, if somebody has stopped it since. One that only the quit stopped is stored by now, or its files
/// could not be finished (a full disk): nobody finishes it any more, so nothing waits for it.
async fn rest(state: &crate::AppState, mut stopped: Vec<String>, runs: Option<String>) {
    if let Some(runs) = runs.filter(|runs| !stopped.contains(runs))
        && !state.session_link.lock().unwrap_or_else(|p| p.into_inner()).quit_failed(&runs)
    {
        stopped.push(runs);
    }
    stored(state, &stopped).await;
}

/// Waits until each of `stopped` has its files and its decision, all together at most [`SAVE_LIMIT`] and [`STORED_WITHIN`]: a
/// stop that never ends holds no quit up for ever.
async fn stored(state: &crate::AppState, stopped: &[String]) {
    let _ = tokio::time::timeout(SAVE_LIMIT, async {
        while being_stopped(state).iter().any(|one| stopped.contains(one)) {
            tokio::time::sleep(STORED_POLL).await;
        }
    })
    .await;
    // Its decision is stored right after that, and its sign-in let go of with it.
    let _ = tokio::time::timeout(STORED_WITHIN, async {
        while stopped.iter().any(|one| state.recording_sign_ins.of(one).is_some()) {
            tokio::time::sleep(STORED_POLL).await;
        }
    })
    .await;
}

/// Since when a question or an end of Windows is waited for, now (pure). Both share one [`SAVE_LIMIT`], also when the question's
/// ran out and its keeping goes on (`keeping`) or gave up a moment ago: Restart Manager ends an app by force 30 s after it asked.
/// `before`: since when the last one was, and for which recording, unless it was called off. A recording that began since
/// (`runs`) has a limit of its own: nothing of it is kept yet.
#[cfg(any(windows, test))]
fn waited_since(before: Option<Waited>, runs: Option<String>, keeping: bool, now: Instant) -> Waited {
    const ONE_ASK: Duration = Duration::from_secs(30);
    before
        .filter(|(since, _)| keeping || now.saturating_duration_since(*since) < ONE_ASK)
        .filter(|(_, recording)| runs.is_none() || runs == *recording)
        .unwrap_or((now, runs))
}

/// Since when, and the recording that ran then.
#[cfg(any(windows, test))]
type Waited = (Instant, Option<String>);

/// The question before a quit while recording (FIX-11): its words and buttons.
pub const QUIT_WHILE_RECORDING: (&str, &str, &str, &str) = (
    "Stop the recording and quit?",
    "The recording is saved first.",
    "Stop and Quit",
    "Cancel",
);

/// Whether the person's own Quit (⌘Q, the menu bar icon's) goes on (pure on the answer): nothing to ask when nothing
/// records or a quit already keeps it; else only Stop and Quit does.
pub fn quit_goes_on(recording: bool, saving: bool, answer: Option<bool>) -> bool {
    !recording || saving || answer == Some(true)
}

/// Asks before the person's own Quit while a recording runs: Stop and Quit, or Cancel. On a Mac the question is the app's
/// own alert, hidden from screen shares as its other windows are (`mac::ask_quit`); the Dock's Quit and ⌘Tab then Q ask
/// it too, while logging out, restarting and shutting down never wait for it (`mac`).
pub async fn may_quit(app: &tauri::AppHandle) -> bool {
    use tauri::Manager;
    let recording = app.try_state::<crate::AppState>().is_some_and(|s| s.capture.is_recording());
    if recording {
        quit_save().again();
    }
    if quit_goes_on(recording, quit_save().saving(), None) {
        return true;
    }
    quit_goes_on(recording, false, Some(ask(app).await))
}

/// A quit of the person's own from outside a menu (FIX-12: ✕ with "When I close the window" set to Quit): asked first
/// while recording, then as the tray's Quit (the recording kept, then exit).
pub async fn quit(app: &tauri::AppHandle) {
    if !may_quit(app).await {
        return;
    }
    keep(app).await;
    if !terminate_pending() {
        app.exit(0);
    }
}

/// The question itself: true for Stop and Quit.
async fn ask(app: &tauri::AppHandle) -> bool {
    #[cfg(target_os = "macos")]
    {
        let (tx, rx) = tokio::sync::oneshot::channel();
        let handle = app.clone();
        let _ = app.run_on_main_thread(move || {
            let _ = tx.send(objc2::MainThreadMarker::new().is_some_and(|mtm| mac::ask_quit(&handle, mtm)));
        });
        rx.await.unwrap_or(false)
    }
    #[cfg(windows)]
    {
        let _ = app;
        let (title, body, stop, cancel) = QUIT_WHILE_RECORDING;
        tauri::async_runtime::spawn_blocking(move || win::ask(title, body, stop, cancel)).await.unwrap_or(false)
    }
    // Neither of the two: no app is made for it, only its tests are built. Nobody can answer, so the recording goes on.
    #[cfg(not(any(target_os = "macos", windows)))]
    {
        let _ = app;
        false
    }
}

/// The question's capture flag on Windows (pure on the build): left out of every capture from Windows 10 version 2004,
/// a black box before it, whatever the settings, as the Mac's alert is (its sharing type none).
#[cfg(any(windows, test))]
pub fn question_affinity(build: Option<u32>) -> u32 {
    crate::privacy::win::affinity(true, true, build, crate::settings::OldWindowsSharing::BlackBox)
}

/// Which button of the Windows question was pressed (pure): only its first, Stop and Quit (`IDOK`), goes on.
#[cfg(any(windows, test))]
pub fn quit_answer(pressed: i32) -> bool {
    pressed == 1
}

/// Windows: the question as the system's message box, its buttons named as on the Mac, and left out of screen shares
/// from before it is first drawn. A hook on this thread catches the box as it is activated (`HCBT_ACTIVATE`, before it
/// shows), sets its capture flag and its buttons' names, and goes.
///
/// Windows: logging out, restarting and shutting down keep a running recording first, as on a Mac. Windows asks every
/// top-level window whether the session may end (`WM_QUERYENDSESSION`) before it ends it (`WM_ENDSESSION`), so a hidden
/// top-level window of EchoLedger's own hears the question. While something
/// records, it gives Windows a reason ([`SAVING_REASON`]: shown on the screen that lists the apps still closing; a hidden
/// window with a reason is waited for, not ended after 5 s), keeps the recording within [`SAVE_LIMIT`] while the app's
/// own messages go on running (the keeping needs the main thread), takes the reason back and says yes, so the log-out
/// goes on by itself. Nothing is asked. Restart Manager's request (an installer closing EchoLedger) is kept the same
/// way. Someone who chooses to shut down anyway ends EchoLedger there and then: what was written by then comes back as
/// a recovered recording at the next start.
///
/// The end itself (`WM_ENDSESSION`) goes to tao's hidden event window, and tao would end the process inside that message.
/// It panics there when the message comes in the middle of one of its handlers (a web view being made or closed, the
/// tray icon: they run messages while they wait), and the app ended as after a crash. So [`win::ends`] stands in front
/// of tao: it waits for a keeping that still runs, then EchoLedger quits as Quit does, once that handler is done.
///
/// Restart Manager sends one more (Microsoft's "Guidelines for Applications"): whoever has not ended at `WM_ENDSESSION` gets
/// `WM_CLOSE` in every window, hidden ones too. tao's event window would be destroyed by it, and the quit that waits in its
/// queue would be lost: the app went on without a loop until it was ended by force after 30 s. So neither that window nor
/// the one that hears the question can be closed. And should the quit itself hang, the process ends all the same
/// ([`win::HANGS_AFTER`]).
///
/// A log-out that somebody calls off, or that another app holds up, sends `WM_ENDSESSION` too, with 0: the window that heard
/// the question hears it, and the recording that the question stopped goes on ([`super::goes_on`]).
#[cfg(windows)]
pub mod win {
    use std::cell::RefCell;
    use std::sync::OnceLock;
    use std::sync::mpsc;
    use std::time::{Duration, Instant};

    use tauri::{AppHandle, Manager};
    use windows::Win32::Foundation::{HINSTANCE, HWND, LPARAM, LRESULT, WPARAM};
    use windows::Win32::System::LibraryLoader::GetModuleHandleW;
    use windows::Win32::System::Shutdown::{ShutdownBlockReasonCreate, ShutdownBlockReasonDestroy};
    use windows::Win32::System::Threading::{GetCurrentProcess, GetCurrentThreadId, TerminateProcess};
    use windows::Win32::UI::WindowsAndMessaging::{
        CallNextHookEx, CreateWindowExW, DefWindowProcW, DispatchMessageW, EndMenu, EnumThreadWindows, GetClassNameW, HCBT_ACTIVATE, HHOOK, IDCANCEL, IDOK,
        MB_ICONWARNING, MB_OKCANCEL, MB_SETFOREGROUND, MSG, MessageBoxW, PM_REMOVE, PeekMessageW, PostQuitMessage, RegisterClassW, SetDlgItemTextW,
        SetWindowsHookExW, TranslateMessage, UnhookWindowsHookEx, WH_CBT, WM_CLOSE, WM_ENDSESSION, WM_QUERYENDSESSION, WM_QUIT, WNDCLASSW, WS_EX_NOACTIVATE,
        WS_EX_TOOLWINDOW, WS_POPUP,
    };
    use windows::Win32::UI::Shell::{DefSubclassProc, SetWindowSubclass};
    use windows::core::{BOOL, HSTRING, PCWSTR, w};

    use super::{SAVE_LIMIT, SAVING_REASON, TerminatePlan, saving_now, terminate_plan, wait_pumping};

    thread_local! {
        /// This thread's hook and the two buttons' names while its question comes up.
        static PENDING: RefCell<Option<(HHOOK, HSTRING, HSTRING)>> = const { RefCell::new(None) };
        /// Since when this thread waits for the keeping that runs: the question and the end share one [`SAVE_LIMIT`].
        static KEEPING_SINCE: RefCell<Option<super::Waited>> = const { RefCell::new(None) };
    }

    unsafe extern "system" fn activating(code: i32, wparam: WPARAM, lparam: LPARAM) -> LRESULT {
        if code == HCBT_ACTIVATE as i32 && let Some((hook, stop, cancel)) = PENDING.with(|p| p.borrow_mut().take()) {
            use crate::privacy::win::Affinity;
            let system = crate::privacy::win::System;
            let hwnd = HWND(wparam.0 as *mut core::ffi::c_void);
            let _ = system.set(hwnd.0 as isize, super::question_affinity(system.build()));
            unsafe {
                let _ = SetDlgItemTextW(hwnd, IDOK.0, &stop);
                let _ = SetDlgItemTextW(hwnd, IDCANCEL.0, &cancel);
                let _ = UnhookWindowsHookEx(hook);
            }
        }
        unsafe { CallNextHookEx(None, code, wparam, lparam) }
    }

    /// Asks on this thread (a blocking one); true for Stop and Quit.
    pub fn ask(title: &str, body: &str, stop: &str, cancel: &str) -> bool {
        if let Ok(hook) = unsafe { SetWindowsHookExW(WH_CBT, Some(activating), None, GetCurrentThreadId()) } {
            PENDING.with(|p| *p.borrow_mut() = Some((hook, HSTRING::from(stop), HSTRING::from(cancel))));
        }
        let pressed = unsafe { MessageBoxW(None, &HSTRING::from(body), &HSTRING::from(title), MB_OKCANCEL | MB_ICONWARNING | MB_SETFOREGROUND) };
        // A box that never came up leaves no hook behind.
        if let Some((hook, ..)) = PENDING.with(|p| p.borrow_mut().take()) {
            let _ = unsafe { UnhookWindowsHookEx(hook) };
        }
        super::quit_answer(pressed.0)
    }

    static APP: OnceLock<AppHandle> = OnceLock::new();

    /// How long one wait lasts before the messages that came meanwhile run.
    const SLICE: Duration = Duration::from_millis(15);

    /// The class of the hidden window through which tao hears its events (tao `create_event_target_window`).
    const TAO_EVENTS: &str = "Tao Thread Event Target";

    /// How long the end waits for the last words to the servers: what each may take at a quit, and a little.
    const LAST_WORDS: Duration = Duration::from_secs(3);

    /// A quit that takes longer than this once everything is kept hangs. What it does itself takes up to 3 s
    /// (`RunEvent::Exit`: the clipboard, the last error report).
    pub const HANGS_AFTER: Duration = Duration::from_secs(4);

    /// Makes the hidden window that hears a session's end, and stands in front of tao for the end itself. On the main
    /// thread (its messages run in tao's loop), after the app is built and before it runs. True when both are in place.
    pub fn answer_session_end(app: &AppHandle) -> bool {
        let _ = APP.set(app.clone());
        let before_tao = stand_before_tao();
        // SAFETY: plain Win32 calls on this thread; the class name and the title are static wide strings, and the window
        // procedure lives as long as the program. The window is never shown (no WS_VISIBLE), nor in the taskbar or
        // Alt+Tab (a tool window).
        unsafe {
            let Ok(module) = GetModuleHandleW(PCWSTR::null()) else { return false };
            let instance = HINSTANCE(module.0);
            let class = WNDCLASSW { lpfnWndProc: Some(procedure), hInstance: instance, lpszClassName: w!("EchoLedgerSessionEnd"), ..Default::default() };
            if RegisterClassW(&raw const class) == 0 {
                return false;
            }
            CreateWindowExW(WS_EX_TOOLWINDOW | WS_EX_NOACTIVATE, w!("EchoLedgerSessionEnd"), w!("EchoLedger"), WS_POPUP, 0, 0, 0, 0, None, None, Some(instance), None).is_ok() && before_tao
        }
    }

    unsafe extern "system" fn procedure(window: HWND, message: u32, wparam: WPARAM, lparam: LPARAM) -> LRESULT {
        if message == WM_QUERYENDSESSION {
            keep_before_session_end(window);
            // Yes, the session may end: Windows then sends WM_ENDSESSION (`ends`).
            return LRESULT(1);
        }
        if message == WM_ENDSESSION && wparam.0 == 0 && let Some(app) = APP.get() {
            KEEPING_SINCE.set(None);
            super::goes_on::called_off(app);
        }
        if message == WM_CLOSE {
            return LRESULT(0);
        }
        // SAFETY: any other message, as Windows handles it.
        unsafe { DefWindowProcW(window, message, wparam, lparam) }
    }

    /// Puts [`ends`] in front of the window procedure of tao's event window on this thread. False when there is none (a new
    /// tao names it otherwise: the tests in `ends.rs` say so).
    fn stand_before_tao() -> bool {
        unsafe extern "system" fn events_of_tao(window: HWND, found: LPARAM) -> BOOL {
            let mut class = [0u16; 64];
            // SAFETY: the buffer lives as long as the call, and `found` is the variable below, alive while the windows are
            // gone through.
            unsafe {
                let length = GetClassNameW(window, &mut class).max(0) as usize;
                if String::from_utf16_lossy(&class[..length]) != TAO_EVENTS {
                    return BOOL(1);
                }
                *(found.0 as *mut Option<HWND>) = Some(window);
            }
            BOOL(0)
        }
        let mut found: Option<HWND> = None;
        // SAFETY: this thread's own windows; the subclass's procedure lives as long as the program.
        unsafe {
            let _ = EnumThreadWindows(GetCurrentThreadId(), Some(events_of_tao), LPARAM(&raw mut found as isize));
            found.is_some_and(|window| SetWindowSubclass(window, Some(ends), 1, 0).as_bool())
        }
    }

    /// The session ends, or Restart Manager ends the app (`WM_ENDSESSION`, its first word true): tao never sees it. It may
    /// come in the middle of any handler of the main thread, so nothing here asks tauri for more than a quit, which goes
    /// through the queue and waits there for that handler.
    unsafe extern "system" fn ends(window: HWND, message: u32, wparam: WPARAM, lparam: LPARAM, _id: usize, _data: usize) -> LRESULT {
        // Nobody closes this window but Restart Manager, after the end below: with it the quit would be gone.
        if message == WM_CLOSE {
            return LRESULT(0);
        }
        if message == WM_ENDSESSION && wparam.0 != 0 && let Some(app) = APP.get() {
            super::ENDING.store(true, std::sync::atomic::Ordering::SeqCst);
            // Kept already, as a rule: the question came first. Not when nobody waited for its answer.
            keep_before_session_end(window);
            // Windows may end the process as soon as this returns: what a quit says last (lib.rs `RunEvent::Exit`) is said now,
            // away from this thread, whose handler may hold what it needs.
            let (done, ended) = mpsc::channel::<()>();
            std::thread::spawn(move || {
                crate::madad::app_ends();
                crate::error_reports::flush();
                let _ = done.send(());
            });
            wait_running_messages(LAST_WORDS, &ended);
            // An open menu (the tray icon's, a right click's) holds this thread until somebody chooses: it closes.
            // SAFETY: this thread's own menu, if one is open.
            let _ = unsafe { EndMenu() };
            app.exit(0);
            std::thread::spawn(|| {
                std::thread::sleep(HANGS_AFTER);
                eprintln!("[echoledger] the quit hangs: the app is ended without it");
                // SAFETY: this very process. Everything is kept and said by now.
                let _ = unsafe { TerminateProcess(GetCurrentProcess(), 0) };
            });
            return LRESULT(0);
        }
        // SAFETY: any other message, and a log-out that was called off, as before.
        unsafe { DefSubclassProc(window, message, wparam, lparam) }
    }

    /// Waits for `ended` at most `limit`, while this thread's messages go on running.
    fn wait_running_messages(limit: Duration, ended: &mpsc::Receiver<()>) {
        let mut quit = None;
        wait_pumping(limit, SLICE, |slice| !matches!(ended.recv_timeout(slice), Err(mpsc::RecvTimeoutError::Timeout)), || pump(&mut quit));
        if let Some(code) = quit {
            // SAFETY: gives tao's loop back the quit this wait took from the queue.
            unsafe { PostQuitMessage(code) };
        }
    }

    /// Keeps a running recording (and voice notes still being kept) before the session ends, as a Mac does when it logs
    /// out: no question, at most [`SAVE_LIMIT`].
    fn keep_before_session_end(window: HWND) {
        let Some(app) = APP.get() else { return };
        // Still starting: nothing records yet.
        let state = app.try_state::<crate::AppState>();
        let recording = state.as_ref().is_some_and(|state| state.capture.is_recording());
        let keeping = state.as_ref().is_some_and(|state| !crate::actions::notes_being_kept(state).is_empty() || !super::being_stopped(state).is_empty());
        if terminate_plan(recording, saving_now(super::quit_save().saving(), keeping, recording), true) == TerminatePlan::Now {
            return;
        }
        // It began after whatever was kept before.
        if recording {
            super::quit_save().again();
        }
        // The end after a question that was not waited for to its end: only what is left. Restart Manager ends the app by
        // force 30 s after it asked.
        let runs = state.as_ref().and_then(|state| state.capture.info()).map(|info| info.client_ref);
        let (since, recording) = super::waited_since(KEEPING_SINCE.take(), runs, super::goes_on::keeping(), Instant::now());
        KEEPING_SINCE.set(Some((since, recording)));
        let reason = HSTRING::from(crate::words::tr(SAVING_REASON));
        // SAFETY: this thread's own top-level window; the system copies the reason.
        let blocked = unsafe { ShutdownBlockReasonCreate(window, PCWSTR(reason.as_ptr())) }.is_ok();
        let (done, ended) = mpsc::channel::<()>();
        let app = app.clone();
        let asked = super::goes_on::asked();
        tauri::async_runtime::spawn(async move {
            asked.remember(&app);
            let following = tauri::async_runtime::spawn(super::goes_on::follow(app.clone()));
            // A task of its own: a panic in the keeping ends it like a finish.
            let keeping = tauri::async_runtime::spawn(async move { super::keep(&app).await });
            let _ = keeping.await;
            following.abort();
            drop(asked);
            let _ = done.send(());
        });
        wait_running_messages(SAVE_LIMIT.saturating_sub(since.elapsed()), &ended);
        if blocked {
            // SAFETY: the reason this window gave above.
            let _ = unsafe { ShutdownBlockReasonDestroy(window) };
        }
    }

    /// Runs the messages waiting on this thread, as a message loop does; a quit is kept for later, and none run after it.
    fn pump(quit: &mut Option<i32>) {
        if quit.is_some() {
            return;
        }
        let mut message = MSG::default();
        // SAFETY: the thread's own queue, read and dispatched as tao's loop would.
        unsafe {
            while PeekMessageW(&raw mut message, None, 0, 0, PM_REMOVE).as_bool() {
                if message.message == WM_QUIT {
                    *quit = Some(message.wParam.0 as i32);
                    return;
                }
                let _ = TranslateMessage(&raw const message);
                DispatchMessageW(&raw const message);
            }
        }
    }
}

/// The app's one [`QuitSave`].
pub fn quit_save() -> &'static QuitSave {
    static SAVE: OnceLock<QuitSave> = OnceLock::new();
    SAVE.get_or_init(QuitSave::default)
}

/// macOS asked whether EchoLedger may quit (the Dock's Quit, logging out) and was told to wait: that answer ends the app,
/// so a Quit of EchoLedger's own that finishes its keeping meanwhile leaves the exit to it. Never on Windows.
pub fn terminate_pending() -> bool {
    #[cfg(target_os = "macos")]
    {
        mac::pending()
    }
    #[cfg(not(target_os = "macos"))]
    {
        false
    }
}

/// The answer to a quit from outside the app on a Mac (pure): the Dock's Quit, logging out, restarting, shutting down.
#[cfg(any(target_os = "macos", windows, test))]
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum TerminateReply {
    /// Nothing to keep and no keeping running: quit now.
    Now,
    /// A recording runs, or a quit is keeping it: quit once it is kept.
    Later,
}

/// What a quit from outside does on a Mac (pure): nothing records, it quits now; a quit already keeps the recording (or
/// a voice note a call took over is still being kept), or the system quits (logging out, restarting, shutting down: the
/// Apple event's quit reason), the recording is kept first without a question, so a logout never waits for the person;
/// any other (the Dock's Quit, ⌘Tab then Q, a script) asks first, as ⌘Q does.
#[cfg(any(target_os = "macos", windows, test))]
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum TerminatePlan {
    Now,
    Keep,
    Ask,
}

#[cfg(any(target_os = "macos", windows, test))]
pub fn terminate_plan(recording: bool, saving: bool, system_quit: bool) -> TerminatePlan {
    match terminate_reply(recording, saving) {
        TerminateReply::Now => TerminatePlan::Now,
        TerminateReply::Later if saving || system_quit => TerminatePlan::Keep,
        TerminateReply::Later => TerminatePlan::Ask,
    }
}

/// Whether a quit from outside finds a keeping under way (pure): a quit already keeping the recording, or voice notes
/// calls took over still being kept while nothing records. With a call recording the notes count for nothing: the
/// Dock's Quit asks first, as it does without them (logging out keeps them all).
#[cfg(any(target_os = "macos", windows, test))]
pub fn saving_now(quit_saving: bool, notes_kept: bool, recording: bool) -> bool {
    quit_saving || (notes_kept && !recording)
}

#[cfg(any(target_os = "macos", windows, test))]
pub fn terminate_reply(recording: bool, saving: bool) -> TerminateReply {
    if recording || saving { TerminateReply::Later } else { TerminateReply::Now }
}

/// How long a quit from outside waits for the recording to be kept before the Mac quits anyway (what was written by then
/// comes back as a recovered recording at the next start). Every quit keeps a voice note a call took over within it.
pub const SAVE_LIMIT: Duration = Duration::from_secs(20);

/// The main queue's own timer answers this much later, should the async runtime be stuck.
#[cfg(any(target_os = "macos", test))]
pub const SAVE_LIMIT_BACKSTOP: Duration = Duration::from_secs(22);

/// The sentence Windows shows for EchoLedger on the screen that lists the apps still closing, while a log-out, restart
/// or shutdown waits for the recording to be kept (`win`).
pub const SAVING_REASON: &str = "EchoLedger is saving your recording.";

/// Waits for a keeping on a thread that must go on running its messages (pure on what it is given): `ended` waits at
/// most the slice it is given and says whether the keeping ended, `pump` runs the messages that came meanwhile, and it
/// gives up once `limit` has passed. True when the keeping ended in time.
#[cfg(any(windows, test))]
pub fn wait_pumping(limit: Duration, slice: Duration, mut ended: impl FnMut(Duration) -> bool, mut pump: impl FnMut()) -> bool {
    let start = std::time::Instant::now();
    loop {
        let left = limit.saturating_sub(start.elapsed());
        if left.is_zero() {
            return false;
        }
        if ended(left.min(slice)) {
            return true;
        }
        pump();
    }
}


/// macOS: the Dock's Quit and the system's quit (logging out, restarting, shutting down) go through the same keeping of a
/// running recording as the app's own Quit. tao's application delegate does not answer `applicationShouldTerminate:`,
/// so EchoLedger adds that answer to it, once, before the event loop runs (public Objective-C runtime and AppKit API).
#[cfg(target_os = "macos")]
pub mod mac {
    use std::sync::OnceLock;
    use std::sync::atomic::{AtomicBool, Ordering};

    use objc2::MainThreadMarker;
    use objc2::runtime::{AnyClass, AnyObject, Imp, NSObjectProtocol, Sel};
    use objc2_app_kit::{NSAlert, NSAlertFirstButtonReturn, NSAlertStyle, NSApplication, NSApplicationTerminateReply};
    use objc2_foundation::{NSAppleEventManager, NSString};
    use tauri::{AppHandle, Manager};

    use super::{QUIT_WHILE_RECORDING, SAVE_LIMIT, SAVE_LIMIT_BACKSTOP, TerminatePlan, saving_now, terminate_plan};

    /// The Apple event's quit reason (`keyAEQuitReason`, 'why?'): present when the system quits the app (logging out,
    /// restarting, shutting down), absent for the Dock's Quit, ⌘Tab then Q or a script.
    const KEY_AE_QUIT_REASON: u32 = u32::from_be_bytes(*b"why?");

    fn system_quit() -> bool {
        let Some(event) = NSAppleEventManager::sharedAppleEventManager().currentAppleEvent() else { return false };
        // SAFETY: `attributeDescriptorForKeyword:` takes an AEKeyword (a FourCharCode, u32) and returns an
        // NSAppleEventDescriptor or nil; only whether it is nil is read.
        let reason: *mut AnyObject = unsafe { objc2::msg_send![&*event, attributeDescriptorForKeyword: KEY_AE_QUIT_REASON] };
        !reason.is_null()
    }

    /// "Stop the recording and quit?" as the app's own alert, hidden from screen shares as its other windows are. True
    /// for Stop and Quit. On the main thread; it waits for the answer.
    pub fn ask_quit(app: &AppHandle, mtm: MainThreadMarker) -> bool {
        let (title, body, stop, cancel) = QUIT_WHILE_RECORDING;
        let alert = NSAlert::new(mtm);
        alert.setAlertStyle(NSAlertStyle::Warning);
        alert.setMessageText(&NSString::from_str(title));
        alert.setInformativeText(&NSString::from_str(body));
        alert.addButtonWithTitle(&NSString::from_str(stop));
        alert.addButtonWithTitle(&NSString::from_str(cancel));
        let window = alert.window();
        crate::privacy::hide_question(app, &window);
        let answer = alert.runModal() == NSAlertFirstButtonReturn;
        crate::privacy::question_closed(app, &window);
        answer
    }

    static APP: OnceLock<AppHandle> = OnceLock::new();
    /// The delegate answers `applicationShouldTerminate:` (the smoke test fails without it).
    static ANSWERS: AtomicBool = AtomicBool::new(false);
    /// macOS waits for EchoLedger's answer.
    static PENDING: AtomicBool = AtomicBool::new(false);
    /// The answer went: it is sent once, whichever comes first (the keeping, its time limit, the main queue's timer).
    static REPLIED: AtomicBool = AtomicBool::new(false);

    /// Teaches the application delegate to answer `applicationShouldTerminate:`. On the main thread, after the app is
    /// built and before it runs (the delegate exists then and its launch has not begun). True when the answer is in.
    pub fn answer_quits_from_outside(app: &AppHandle) -> bool {
        let _ = APP.set(app.clone());
        let Some(mtm) = MainThreadMarker::new() else { return false };
        let answers = install(&NSApplication::sharedApplication(mtm));
        ANSWERS.store(answers, Ordering::SeqCst);
        answers
    }

    /// Whether the delegate answers quits from outside (`answer_quits_from_outside` worked).
    pub fn answers_quits() -> bool {
        ANSWERS.load(Ordering::SeqCst)
    }

    pub fn pending() -> bool {
        PENDING.load(Ordering::SeqCst)
    }

    /// Adds `applicationShouldTerminate:` to the delegate's class; false when there is no delegate or its class already
    /// answers it (an update of tao or Tauri may add its own: then theirs runs and the smoke test says so).
    pub fn install(ns_app: &NSApplication) -> bool {
        let Some(delegate) = ns_app.delegate() else { return false };
        let object: &AnyObject = AsRef::<AnyObject>::as_ref(&*delegate);
        let class: *const AnyClass = object.class();
        let answer: extern "C-unwind" fn(&AnyObject, Sel, *mut AnyObject) -> usize = should_terminate;
        // SAFETY: `answer` has the signature of `applicationShouldTerminate:` ("Q@:@": NSUInteger from self, _cmd and the
        // sender); a method the class already has is left as it is (class_addMethod refuses to replace one).
        let added = unsafe { objc2::ffi::class_addMethod(class.cast_mut(), objc2::sel!(applicationShouldTerminate:), std::mem::transmute::<extern "C-unwind" fn(&AnyObject, Sel, *mut AnyObject) -> usize, Imp>(answer), c"Q@:@".as_ptr()) };
        if !added.as_bool() {
            eprintln!("[echoledger] the application delegate already answers applicationShouldTerminate:");
            return false;
        }
        // AppKit may have noted what the delegate answers when it was set: set it again so the new answer counts.
        ns_app.setDelegate(Some(&delegate));
        delegate.respondsToSelector(objc2::sel!(applicationShouldTerminate:))
    }

    extern "C-unwind" fn should_terminate(_delegate: &AnyObject, _cmd: Sel, _sender: *mut AnyObject) -> usize {
        let Some(app) = APP.get() else { return NSApplicationTerminateReply::TerminateNow.0 };
        let recording = app.try_state::<crate::AppState>().is_some_and(|s| s.capture.is_recording());
        // Voice notes calls took over, still being kept: waited for like a keeping that runs, once nothing records.
        let keeping = app.try_state::<crate::AppState>().is_some_and(|s| !crate::actions::notes_being_kept(&s).is_empty() || !super::being_stopped(&s).is_empty());
        match terminate_plan(recording, saving_now(super::quit_save().saving(), keeping, recording), system_quit()) {
            TerminatePlan::Now => return NSApplicationTerminateReply::TerminateNow.0,
            TerminatePlan::Keep => {}
            // The Dock's Quit: asked first, here (AppKit waits for this answer); Cancel and nothing quits.
            TerminatePlan::Ask => match MainThreadMarker::new() {
                Some(mtm) if ask_quit(app, mtm) => {}
                _ => return NSApplicationTerminateReply::TerminateCancel.0,
            },
        }
        // The recording is kept, then the app quits: the 22 s backstop starts only now (after Stop and Quit).
        if !PENDING.swap(true, Ordering::SeqCst) {
            // Whatever happens to the keeping, the main queue answers once its time is up.
            if let Ok(when) = dispatch2::DispatchTime::try_from(SAVE_LIMIT_BACKSTOP) {
                let _ = dispatch2::DispatchQueue::main().after(when, reply_once);
            }
            let app = app.clone();
            tauri::async_runtime::spawn(async move {
                // The keeping runs as a task of its own (it blocks while the recorder finishes its files), so its time limit
                // fires while it still works, and a panic in it ends it like a finish.
                let keeping = tauri::async_runtime::spawn(async move { super::keep(&app).await });
                let _ = tokio::time::timeout(SAVE_LIMIT, keeping).await;
                reply_once();
            });
        }
        NSApplicationTerminateReply::TerminateLater.0
    }

    /// Tells macOS it may quit now, once.
    fn reply_once() {
        if REPLIED.swap(true, Ordering::SeqCst) {
            return;
        }
        // AppKit waits for the answer in its modal run loop mode, where the main dispatch queue still runs.
        dispatch2::DispatchQueue::main().exec_async(|| {
            if let Some(mtm) = MainThreadMarker::new() {
                NSApplication::sharedApplication(mtm).replyToApplicationShouldTerminate(true);
            }
        });
    }
}

#[cfg(all(test, windows))]
mod ends;

#[cfg(test)]
mod tests {
    use super::*;

    /// The app's own code (test modules left out) of a file under src/.
    fn code(file: &str) -> String {
        let text = std::fs::read_to_string(std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("src").join(file)).unwrap();
        text.split("\n#[cfg(test)]\nmod tests").next().unwrap().to_string()
    }

    #[test]
    fn logging_out_of_windows_keeps_the_recording_first_behind_a_reason_and_then_lets_the_session_end() {
        // PARITY 35: a log-out, restart or shutdown of Windows is a system quit: kept without a question, never asked.
        for (recording, saving) in [(false, false), (true, false), (false, true), (true, true)] {
            let plan = terminate_plan(recording, saving, true);
            assert_eq!(plan, if recording || saving { TerminatePlan::Keep } else { TerminatePlan::Now }, "{recording} {saving}");
        }
        let all = code("app_life.rs");
        // One Windows module here (the quit question's and the session end's): only Windows builds it, so a second one
        // would pass every Mac check and break only the Windows build.
        assert_eq!(all.matches("mod win {").count(), 1, "one `mod win` in app_life.rs");
        let win = &all[all.find("pub mod win {").expect("the Windows part")..all.find("pub mod mac {").unwrap()];
        // The question (WM_QUERYENDSESSION) comes to every top-level window before the end (WM_ENDSESSION): it is answered
        // there, yes once kept.
        let answer = &win[win.find("unsafe extern \"system\" fn procedure(").unwrap()..];
        let answer = &answer[..answer.find("\n    }\n").unwrap()];
        assert!(answer.contains("if message == WM_QUERYENDSESSION {\n            keep_before_session_end(window);"), "{answer}");
        assert!(answer.contains("return LRESULT(1);"), "the session may end once kept");
        // Called off (`WM_ENDSESSION` with 0): what the question stopped goes on (MX-61).
        assert!(answer.contains("if message == WM_ENDSESSION && wparam.0 == 0 && let Some(app) = APP.get() {\n            KEEPING_SINCE.set(None);\n            super::goes_on::called_off(app);"), "{answer}");
        assert!(!win.contains("ExitWindowsEx"), "nothing restarts a log-out");
        // The end itself never reaches tao, which would end the process in the middle of its own handler (MX-55): what still
        // is being kept is waited for, then the app quits as Quit does. A log-out that was called off is nobody's end.
        // `ends.rs` does it for real on Windows.
        let ends = &win[win.find("unsafe extern \"system\" fn ends(").expect("in front of tao")..];
        let ends = &ends[..ends.find("\n    }\n").unwrap()];
        let order = ["if message == WM_ENDSESSION && wparam.0 != 0", "ENDING.store(true", "keep_before_session_end(window);", "EndMenu()", "app.exit(0);", "sleep(HANGS_AFTER)", "TerminateProcess(GetCurrentProcess(), 0)", "DefSubclassProc("];
        let at: Vec<usize> = order.iter().map(|step| ends.find(step).unwrap_or_else(|| panic!("{step}: {ends}"))).collect();
        assert!(at.is_sorted(), "{ends}");
        // Restart Manager's WM_CLOSE reaches neither of the two windows that the end needs.
        for hears in [ends, answer] {
            assert!(hears.contains("if message == WM_CLOSE {\n            return LRESULT(0);"), "{hears}");
        }
        assert!(!ends.contains("process::exit") && !ends.contains("cleanup_before_exit"), "a handler may be running: {ends}");
        // Kept as every system quit is: no question, the same keeping as Quit, within the 20 s, behind the reason.
        let keep = &win[win.find("fn keep_before_session_end(").unwrap()..];
        let keep = &keep[..keep.find("\n    }\n").unwrap()];
        assert!(keep.contains("terminate_plan(recording, saving_now(super::quit_save().saving(), keeping, recording), true) == TerminatePlan::Now"));
        // What records is remembered before it is stopped, and whoever hears of a log-out called off waits until it is kept.
        let order = ["== TerminatePlan::Now {", "if recording {\n            super::quit_save().again();", "let asked = super::goes_on::asked();", "asked.remember(&app);", "spawn(super::goes_on::follow(app.clone()))", "super::keep(&app)", "keeping.await;", "following.abort();", "drop(asked);"];
        let at: Vec<usize> = order.iter().map(|step| keep.find(step).unwrap_or_else(|| panic!("{step}: {keep}"))).collect();
        assert!(at.is_sorted(), "{keep}");
        assert!(keep.contains("super::waited_since(KEEPING_SINCE.take(), runs, super::goes_on::keeping(), Instant::now())"), "one limit for the question and the end");
        let reason = keep.find("ShutdownBlockReasonCreate(window, PCWSTR(reason.as_ptr()))").expect("a reason first");
        let saved = keep.find("super::keep(&app).await").expect("the keeping Quit uses");
        let waited = keep.find("wait_running_messages(SAVE_LIMIT.saturating_sub(since.elapsed()), &ended)").expect("within the quit's limit, the messages running");
        let back = keep.find("ShutdownBlockReasonDestroy(window)").expect("the reason taken back");
        assert!(reason < saved && saved < waited && waited < back, "{keep}");
        assert!(keep.contains("crate::words::tr(SAVING_REASON)"), "in the window's language");
        let wait = &win[win.find("fn wait_running_messages(").unwrap()..];
        let wait = &wait[..wait.find("\n    }\n").unwrap()];
        assert!(wait.contains("wait_pumping(limit, SLICE,") && wait.contains("unsafe { PostQuitMessage(code) };"), "a quit taken from the queue goes back to tao's loop");
        // Hidden: no WS_VISIBLE, a tool window, never activated; made on the main thread before the app runs.
        let make = &win[win.find("pub fn answer_session_end(").unwrap()..];
        let make = make.lines().find(|line| line.contains("CreateWindowExW(")).expect("the window");
        assert!(make.contains("CreateWindowExW(WS_EX_TOOLWINDOW | WS_EX_NOACTIVATE,") && make.contains(", WS_POPUP, 0, 0, 0, 0,") && !make.contains("WS_VISIBLE"), "{make}");
        let lib = code("lib.rs");
        let installed = lib.find("if !app_life::win::answer_session_end(app.handle()) {").expect("installed");
        assert!(lib[..installed].ends_with("#[cfg(windows)]\n    ") && installed < lib.find("app.run(|handle, event| {").unwrap());
        assert_eq!(SAVING_REASON, "EchoLedger is saving your recording.");
    }

    #[tokio::test]
    async fn a_quit_does_not_wait_for_files_that_it_could_not_finish_itself() {
        let data = tempfile::tempdir().unwrap();
        let state = &crate::AppState::load(data.path().to_path_buf(), None);
        let link = || state.session_link.lock().unwrap();
        let begins = |recording: &str| {
            assert!(state.recording_sign_ins.bind(recording, crate::owner::SignIn::default()));
            link().start(recording);
        };
        let took = async |stopped: Option<&str>, runs: Option<&str>| {
            let since = Instant::now();
            rest(state, stopped.map(str::to_owned).into_iter().collect(), runs.map(str::to_owned)).await;
            since.elapsed()
        };
        let quit_stops = || as_quit(|| link().begin_stop());
        let at_once = Duration::from_millis(100);
        // A full disk: the quit's own stop comes back with an error, and leaves both marks behind.
        begins("rec-1");
        quit_stops();
        let waited = took(None, Some("rec-1")).await;
        assert!(waited < at_once, "nobody finishes it any more: {waited:?}");
        assert!(being_stopped(state).is_empty(), "the end after the question finds nothing to keep either");
        // Stored by the quit: nothing to wait for.
        begins("rec-2");
        quit_stops();
        link().end_stop("rec-2");
        state.recording_sign_ins.forget("rec-2");
        assert!(took(None, Some("rec-2")).await < at_once);
        // Somebody pressed Stop as well: before the quit, while it stopped, or in the moment between its first look and its own
        // stop, which then found nothing to stop. Whoever has the files, they are waited for.
        for (recording, before, quit_too) in [("rec-3", true, false), ("rec-4", false, true), ("rec-5", false, false)] {
            begins(recording);
            if quit_too {
                quit_stops();
            }
            link().begin_stop();
            let (waited, ()) = tokio::join!(took(before.then_some(recording), (!before).then_some(recording)), async {
                tokio::time::sleep(Duration::from_millis(300)).await;
                link().end_stop(recording);
                state.recording_sign_ins.forget(recording);
            });
            assert!(waited >= Duration::from_millis(300) && waited < Duration::from_secs(3), "{recording}: {waited:?}");
        }
        // A voice note was being kept as the call that took over ran, and that one failed: each its own.
        begins("note");
        link().begin_stop();
        link().end_stop("note");
        state.recording_sign_ins.forget("note");
        begins("call");
        quit_stops();
        assert!(took(Some("note"), Some("call")).await < at_once);
        assert!(being_stopped(state).is_empty());
    }

    /// How long a quit waits for what was stopped before it.
    async fn rest_takes(state: &crate::AppState) -> Duration {
        let since = Instant::now();
        rest(state, being_stopped(state), None).await;
        since.elapsed()
    }

    #[tokio::test]
    async fn a_quit_waits_for_files_that_take_longer_than_their_decision_may() {
        let data = tempfile::tempdir().unwrap();
        let state = &crate::AppState::load(data.path().to_path_buf(), None);
        assert!(state.recording_sign_ins.bind("a-long-call", crate::owner::SignIn::default()));
        state.session_link.lock().unwrap().start("a-long-call");
        state.session_link.lock().unwrap().begin_stop();
        let takes = STORED_WITHIN + Duration::from_millis(500);
        let (waited, ()) = tokio::join!(rest_takes(state), async {
            tokio::time::sleep(takes).await;
            state.session_link.lock().unwrap().end_stop("a-long-call");
            state.recording_sign_ins.forget("a-long-call");
        });
        assert!(waited >= takes && waited < takes + Duration::from_secs(2), "{waited:?}");
    }

    #[test]
    fn the_question_and_the_end_of_windows_share_one_limit() {
        let asked = Instant::now();
        let after = |seconds: u64| asked + Duration::from_secs(seconds);
        // Nothing records at the end: the question has stopped it.
        let waited_since = |before: Option<Instant>, keeping, now| super::waited_since(before.map(|before| (before, Some("rec-1".into()))), None, keeping, now).0;
        assert_eq!(waited_since(None, false, after(1)), after(1), "the first question");
        assert_eq!(waited_since(Some(asked), true, after(21)), asked, "the question's time ran out, and its keeping goes on");
        assert_eq!(waited_since(Some(asked), false, after(23)), asked, "it gave up: the end waits no second time");
        assert_eq!(waited_since(Some(asked), true, after(40)), asked, "however long it goes on");
        assert_eq!(waited_since(Some(asked), false, after(60)), after(60), "another log-out");
    }

    #[test]
    fn a_recording_that_begins_between_the_question_and_the_end_gets_a_time_of_its_own() {
        let asked = Instant::now();
        let end = asked + Duration::from_secs(25);
        let named = |recording: &str| Some(recording.to_string());
        for keeping in [false, true] {
            assert_eq!(waited_since(Some((asked, named("rec-1"))), named("rec-2"), keeping, end), (end, named("rec-2")), "nothing of it is kept yet");
            assert_eq!(waited_since(Some((asked, None)), named("rec-2"), keeping, end), (end, named("rec-2")), "the question had kept a voice note");
            assert_eq!(waited_since(Some((asked, named("rec-1"))), named("rec-1"), keeping, end), (asked, named("rec-1")), "the same one: its last words are waited for");
        }
        // And that one shares its own limit from there on.
        let later = end + Duration::from_secs(5);
        assert_eq!(waited_since(Some((end, named("rec-2"))), None, true, later), (end, named("rec-2")));
    }

    #[tokio::test]
    async fn a_recording_that_begins_while_the_one_before_is_kept_is_kept_as_well() {
        use std::cell::{Cell, RefCell};
        let quits = &QuitSave::default();
        let records = &Cell::new(Some("rec-1"));
        let kept = &RefCell::new(Vec::new());
        // `actions::save_before_quit`: what records is stopped at once, and its files take their time.
        let save = || {
            quits.run(|| async {
                assert!(by_quit(), "whoever keeps, it is a quit's own stop");
                let stopped = records.take();
                tokio::time::sleep(Duration::from_millis(200)).await;
                kept.borrow_mut().extend(stopped);
            })
        };
        let quit = |of: &'static str| BY_QUIT.scope((), keep_also(quits, move || records.get() == Some(of), save));
        tokio::join!(quit("rec-1"), async {
            tokio::time::sleep(Duration::from_millis(50)).await;
            records.set(Some("rec-2"));
            quit("rec-2").await;
            assert_eq!(*kept.borrow(), ["rec-1", "rec-2"], "the app ends right after this");
        });
        // The question that stopped the first one leaves the next one alone: its log-out may still be called off.
        records.set(Some("rec-3"));
        quits.again();
        tokio::join!(quit("rec-3"), async {
            tokio::time::sleep(Duration::from_millis(50)).await;
            records.set(Some("rec-4"));
        });
        assert_eq!((kept.borrow().last(), records.get()), (Some(&"rec-3"), Some("rec-4")));
    }

    #[tokio::test]
    async fn a_quit_waits_for_the_recording_that_is_being_stopped_until_it_is_stored_and_for_no_other() {
        let data = tempfile::tempdir().unwrap();
        let state = &crate::AppState::load(data.path().to_path_buf(), None);
        let link = || state.session_link.lock().unwrap();
        let begins = |recording: &str| {
            assert!(state.recording_sign_ins.bind(recording, crate::owner::SignIn::default()));
            link().start(recording);
        };
        begins("rec-1");
        assert!(being_stopped(state).is_empty(), "it runs");
        link().begin_stop();
        assert_eq!(being_stopped(state), ["rec-1"]);
        link().begin_stop();
        assert_eq!(being_stopped(state), ["rec-1"], "the quit stops once more what stops already");
        let since = Instant::now();
        let (waited, ()) = tokio::join!(
            async {
                stored(state, &["rec-1".to_owned()]).await;
                since.elapsed()
            },
            async {
                tokio::time::sleep(Duration::from_millis(200)).await;
                link().end_stop("rec-1");
                tokio::time::sleep(Duration::from_millis(200)).await;
                state.recording_sign_ins.forget("rec-1");
            }
        );
        assert!(waited >= Duration::from_millis(400) && waited < Duration::from_secs(3), "its files, then its decision: {waited:?}");
        // One whose stop failed, whichever mark it left, is not waited for; neither is one that is stored.
        begins("rec-2");
        link().begin_stop();
        state.recording_sign_ins.forget("rec-2");
        assert!(being_stopped(state).is_empty());
        let since = Instant::now();
        stored(state, &["rec-2".to_owned()]).await;
        stored(state, &["rec-1".to_owned()]).await;
        assert!(since.elapsed() < Duration::from_millis(100), "{:?}", since.elapsed());
        // One that began beside unfinished files and is stored before them takes nobody's place.
        begins("long");
        link().begin_stop();
        begins("short");
        link().begin_stop();
        link().end_stop("short");
        state.recording_sign_ins.forget("short");
        assert_eq!(being_stopped(state), ["long"], "its files are still being finished");
        assert_eq!(link().being_stopped(), None, "but the pill's buttons are for the last one only");
        let (waited, ()) = tokio::join!(rest_takes(state), async {
            tokio::time::sleep(Duration::from_millis(200)).await;
            link().end_stop("long");
            state.recording_sign_ins.forget("long");
        });
        assert!(waited >= Duration::from_millis(200), "the quit waits for them: {waited:?}");
        assert!(being_stopped(state).is_empty());
        // The next recording is no reason to wait for the one before.
        begins("rec-3");
        link().begin_stop();
        let since = Instant::now();
        stored(state, &["rec-2".to_owned()]).await;
        assert!(since.elapsed() < Duration::from_millis(100), "{:?}", since.elapsed());
    }

    #[test]
    fn the_wait_for_the_keeping_runs_the_messages_between_its_slices_and_gives_up_at_its_limit() {
        use std::sync::mpsc;
        use std::time::Instant;
        let ended = |rx: &mpsc::Receiver<()>, slice: Duration| !matches!(rx.recv_timeout(slice), Err(mpsc::RecvTimeoutError::Timeout));
        // Kept once the messages have run twice (the keeping finishes only then, so no sleep decides it): true, with the
        // messages run meanwhile.
        let (tx, rx) = mpsc::channel();
        let (tick, ticks) = mpsc::channel::<()>();
        std::thread::spawn(move || {
            if ticks.recv().is_ok() && ticks.recv().is_ok() {
                let _ = tx.send(());
            }
        });
        let mut pumped = 0;
        let pump = || {
            pumped += 1;
            let _ = tick.send(());
        };
        assert!(wait_pumping(Duration::from_secs(5), Duration::from_millis(10), |slice| ended(&rx, slice), pump));
        assert!(pumped >= 2, "messages ran while it waited: {pumped}");
        // A keeping that panicked drops its sender: over at once, as a finish.
        let (tx, rx) = mpsc::channel::<()>();
        drop(tx);
        assert!(wait_pumping(Duration::from_secs(5), Duration::from_millis(10), |slice| ended(&rx, slice), || {}));
        // Never kept: false once the limit has passed, and not much later (a loaded runner's slices run long).
        let (_tx, rx) = mpsc::channel::<()>();
        let start = Instant::now();
        assert!(!wait_pumping(Duration::from_millis(120), Duration::from_millis(15), |slice| ended(&rx, slice), || {}));
        let took = start.elapsed();
        assert!(took >= Duration::from_millis(120) && took < Duration::from_secs(2), "{took:?}");
    }

    #[test]
    fn the_dock_s_quit_asks_too_and_logging_out_never_waits_for_an_answer() {
        assert_eq!(terminate_plan(false, false, false), TerminatePlan::Now, "nothing records");
        assert_eq!(terminate_plan(false, false, true), TerminatePlan::Now);
        assert_eq!(terminate_plan(true, false, false), TerminatePlan::Ask, "the Dock's Quit, ⌘Tab then Q: asked as ⌘Q is");
        assert_eq!(terminate_plan(true, false, true), TerminatePlan::Keep, "logging out, restarting, shutting down: kept, no question");
        assert_eq!(terminate_plan(true, true, false), TerminatePlan::Keep, "a quit already keeps it");
        // Told apart by the Apple event's quit reason ('why?'); Cancel answers TerminateCancel; the backstop starts only
        // after the answer.
        let mac = code("app_life.rs");
        let mac = mac.split("pub mod mac").nth(1).unwrap();
        assert!(mac.contains("u32::from_be_bytes(*b\"why?\")") && mac.contains("attributeDescriptorForKeyword: KEY_AE_QUIT_REASON"));
        assert!(mac.contains("_ => return NSApplicationTerminateReply::TerminateCancel.0,"));
        let ask = mac.find("TerminatePlan::Ask =>").unwrap();
        assert!(ask < mac.find("dispatch2::DispatchQueue::main().after(when, reply_once)").unwrap(), "the backstop after the question");
        // The question is the app's own alert, hidden from screen shares.
        assert!(mac.contains("crate::privacy::hide_question(app, &window);"), "hidden by the privacy service, as every window is");
    }

    #[test]
    fn quitting_while_recording_asks_first_and_only_stop_and_quit_goes_on() {
        assert!(quit_goes_on(false, false, None), "nothing records: quits at once, no question");
        assert!(quit_goes_on(true, true, None), "a quit is already keeping the recording");
        assert!(!quit_goes_on(true, false, None), "recording: asked first");
        assert!(quit_goes_on(true, false, Some(true)), "Stop and Quit");
        assert!(!quit_goes_on(true, false, Some(false)), "Cancel: the recording goes on");
        assert_eq!(QUIT_WHILE_RECORDING.0, "Stop the recording and quit?");
        assert_eq!((QUIT_WHILE_RECORDING.2, QUIT_WHILE_RECORDING.3), ("Stop and Quit", "Cancel"));
        // Windows: only Stop and Quit (the box's first button) goes on, and the box is out of every capture whatever the
        // settings, set before it shows, with its buttons named as on the Mac (rfd's box said OK and answered Ok, never
        // the custom Stop and Quit the code waited for).
        assert!(quit_answer(1) && !quit_answer(2) && !quit_answer(0), "IDOK only; IDCANCEL, Esc and a failed box cancel");
        assert_eq!(question_affinity(Some(19_041)), crate::privacy::win::WDA_EXCLUDEFROMCAPTURE);
        assert_eq!(question_affinity(Some(18_363)), crate::privacy::win::WDA_MONITOR, "a black box before 2004");
        let win = code("app_life.rs");
        let win = &win[win.find("mod win {").unwrap()..];
        let hook = &win[win.find("unsafe extern \"system\" fn activating").unwrap()..win.find("pub fn ask(").unwrap()];
        assert!(hook.contains("code == HCBT_ACTIVATE as i32 && let Some((hook, stop, cancel))") && hook.contains("system.set(hwnd.0 as isize, super::question_affinity(system.build()))"));
        assert!(hook.find("system.set(").unwrap() < hook.find("UnhookWindowsHookEx(hook)").unwrap());
        assert!(hook.contains("SetDlgItemTextW(hwnd, IDOK.0, &stop)") && hook.contains("SetDlgItemTextW(hwnd, IDCANCEL.0, &cancel)"));
        let ask = &win[win.find("pub fn ask(").unwrap()..];
        assert!(ask.find("SetWindowsHookExW(WH_CBT, Some(activating), None, GetCurrentThreadId())").unwrap() < ask.find("MessageBoxW(").unwrap());
        assert!(code("app_life.rs").contains("tauri::async_runtime::spawn_blocking(move || win::ask(title, body, stop, cancel))"));
        // ⌘Q and the menu bar icon's Quit ask; the Dock's Quit and logging out (applicationShouldTerminate:) never do.
        assert!(include_str!("tray.rs").contains("\"quit\" if !crate::app_life::may_quit(&app).await => Ok(()),"));
        assert!(!code("app_life.rs").split("pub mod mac").nth(1).unwrap().contains("may_quit"));
    }

    #[test]
    fn closing_the_last_window_keeps_echoledger_running_and_a_quit_quits() {
        assert!(keep_running(None), "the last window closed: in the Dock, the menu bar or the notification area");
        assert!(!keep_running(Some(0)), "Quit (the menu bar icon, the app menu, ⌘Q): app.exit(0)");
        assert!(!keep_running(Some(tauri::RESTART_EXIT_CODE)), "the updater's restart");
        // The run loop asks exactly this, and nothing else keeps EchoLedger from exiting.
        let lib = code("lib.rs");
        let exit = &lib[lib.find("if let RunEvent::ExitRequested { code, api, .. } = &event {").expect("the run loop hears exit requests")..];
        let exit = &exit[..exit.find("\n        }\n").unwrap()];
        assert!(exit.contains("if app_life::keep_running(*code) {\n                api.prevent_exit();\n            }"), "{exit}");
        assert_eq!(lib.matches("prevent_exit()").count(), 1);
    }

    #[test]
    fn every_quit_keeps_a_running_recording_first() {
        // From outside on a Mac (the Dock's Quit, logging out): nothing to keep quits now; a recording, or a keeping that
        // runs, makes macOS wait.
        assert_eq!(terminate_reply(false, false), TerminateReply::Now);
        assert_eq!(terminate_reply(true, false), TerminateReply::Later);
        assert_eq!(terminate_reply(true, true), TerminateReply::Later);
        assert_eq!(terminate_reply(false, true), TerminateReply::Later, "the menu's Quit is keeping it: the Dock's waits");
        assert!(SAVE_LIMIT.as_secs() >= 10 && SAVE_LIMIT.as_secs() <= 30, "long enough to finish the files, short enough for a logout");
        assert!(SAVE_LIMIT_BACKSTOP > SAVE_LIMIT);
        // One keeping for every quit: it stops a running recording the way the menu bar icon's Quit always did.
        let actions = code("actions.rs");
        let keep = &actions[actions.find("pub async fn save_before_quit(").unwrap()..];
        let keep = &keep[..keep.find("\n}\n").unwrap()];
        assert!(keep.contains("crate::app_life::quit_save()") && keep.contains("capture.is_recording()") && keep.contains("stop_recording_for_quit(app).await"), "{keep}");
        // The menu bar icon's and the app menu's Quit (⌘Q) keep it, then exit, unless macOS's own quit already waits.
        let tray = code("tray.rs");
        let quit = &tray[tray.find("\"quit\" => {").unwrap()..];
        let quit = &quit[..quit.find("Ok(())").unwrap()];
        assert!(quit.contains("crate::app_life::keep(&app).await;") && quit.contains("if !crate::app_life::terminate_pending() {\n                            app.exit(0);"), "{quit}");
        // And one that was stopped a moment ago, whichever quit it is: its files are finished and it is stored.
        let all = code("app_life.rs");
        let keep = &all[all.find("pub async fn keep(").unwrap()..];
        let keep = &keep[..keep.find("\n}\n").unwrap()];
        // Still starting: only a keeping that runs already is waited for.
        let (starting, keep) = keep.split_once("\n    };\n").expect("no state yet");
        assert!(starting.contains("app.try_state::<crate::AppState>() else {\n        if quit_save().saving() {\n            crate::actions::save_before_quit(app).await;"), "{starting}");
        let order = ["state.capture.info()", "let mut stopped = being_stopped(&state);", "stopped.extend(runs.clone().filter(|runs| state.stream.ended(runs)));", "let still_runs = || runs.is_some() && state.capture.info().map(|info| info.client_ref) == runs;", "BY_QUIT.scope((), keep_also(quit_save(), still_runs, || crate::actions::save_before_quit(app))).await;", "rest(&state, stopped, runs).await;"];
        let at: Vec<usize> = order.iter().map(|step| keep.find(step).unwrap_or_else(|| panic!("{step}: {keep}"))).collect();
        assert!(at.is_sorted(), "{keep}");
        assert!(!starting.contains("app.state::") && !keep.contains("app.state::"), "a log-out while the app starts must not panic: {keep}");
        assert_eq!(all.matches("save_before_quit(").count(), 2, "no quit goes past it");
        assert_eq!(all.matches("|| !super::being_stopped(state).is_empty()").count() + all.matches("|| !super::being_stopped(&s).is_empty()").count(), 2, "a log-out and the Dock's Quit wait for it too");
        // The Dock's Quit and the system's: kept in a task of its own under the time limit, a timer on the main queue
        // besides, and one answer.
        let mac = code("app_life.rs");
        let answer = &mac[mac.find("extern \"C-unwind\" fn should_terminate(").unwrap()..];
        let answer = &answer[..answer.find("\n    }\n").unwrap()];
        for step in ["DispatchQueue::main().after(when, reply_once)", "let keeping = tauri::async_runtime::spawn(", "tokio::time::timeout(SAVE_LIMIT, keeping).await", "reply_once();"] {
            assert!(answer.contains(step), "{step}");
        }
        // A voice note a call took over, still being kept with nothing recording: the Dock's Quit, logging out and
        // shutting down wait for it too, under the same limit and without a question (as a keeping that runs).
        assert!(answer.contains("!crate::actions::notes_being_kept(&s).is_empty()"), "{answer}");
        assert!(answer.contains("terminate_plan(recording, saving_now(super::quit_save().saving(), keeping, recording), system_quit())"), "{answer}");
        assert_eq!(terminate_plan(false, saving_now(false, true, false), false), TerminatePlan::Keep, "only the note: no question");
        assert_eq!(terminate_plan(false, saving_now(false, true, false), true), TerminatePlan::Keep);
        // A call records as well: the Dock's Quit asks first, as it does without the note; logging out keeps them both.
        assert_eq!(terminate_plan(true, saving_now(false, true, true), false), TerminatePlan::Ask, "never kept and quit without a word");
        assert_eq!(terminate_plan(true, saving_now(false, true, true), true), TerminatePlan::Keep);
        assert_eq!(terminate_plan(true, saving_now(true, true, true), false), TerminatePlan::Keep, "a quit already keeping it");
        assert!(mac.contains("if REPLIED.swap(true, Ordering::SeqCst) {\n            return;"), "answered once");
        // Installed after the app is built and before it runs, in every run (the smoke test checks it).
        let lib = code("lib.rs");
        let (built, runs) = (lib.find(".build(tauri::generate_context!())").unwrap(), lib.find("app.run(|handle, event|").unwrap());
        let installed = lib.find("app_life::mac::answer_quits_from_outside(app.handle())").expect("installed");
        assert!(built < installed && installed < runs);
        assert!(code("smoke.rs").contains("crate::app_life::mac::answers_quits()"));
    }

    #[tokio::test]
    async fn a_second_quit_waits_for_the_first_keeping() {
        let save = std::sync::Arc::new(QuitSave::default());
        let runs = std::sync::Arc::new(std::sync::atomic::AtomicU32::new(0));
        let (release, released) = tokio::sync::oneshot::channel::<()>();
        let first = {
            let (save, runs) = (save.clone(), runs.clone());
            tokio::spawn(async move {
                save.run(|| async move {
                    runs.fetch_add(1, Ordering::SeqCst);
                    let _ = released.await;
                })
                .await
            })
        };
        while !save.saving() {
            tokio::task::yield_now().await;
        }
        let second = {
            let (save, runs) = (save.clone(), runs.clone());
            tokio::spawn(async move { save.run(|| async move { runs.fetch_add(1, Ordering::SeqCst); }).await })
        };
        tokio::time::sleep(Duration::from_millis(50)).await;
        assert!(!second.is_finished(), "the second Quit waits while the first keeps the recording");
        assert!(save.saving());
        release.send(()).unwrap();
        first.await.unwrap();
        tokio::time::timeout(Duration::from_secs(1), second).await.expect("it goes on once the keeping ended").unwrap();
        assert!(!save.saving());
        assert_eq!(runs.load(Ordering::SeqCst), 1, "kept once");
        // A quit after it goes on at once.
        tokio::time::timeout(Duration::from_millis(100), save.run(|| async { panic!("never kept twice") })).await.unwrap();
    }

    #[tokio::test]
    async fn after_a_quit_that_came_to_nothing_the_next_one_keeps_again() {
        let save = std::sync::Arc::new(QuitSave::default());
        let runs = std::sync::Arc::new(std::sync::atomic::AtomicU32::new(0));
        let keep = |save: &std::sync::Arc<QuitSave>| {
            let (save, runs) = (save.clone(), runs.clone());
            async move { save.run(|| async move { runs.fetch_add(1, Ordering::SeqCst); }).await }
        };
        save.again();
        keep(&save).await;
        keep(&save).await;
        assert_eq!(runs.load(Ordering::SeqCst), 1);
        // The log-out was called off, two times over; the next quit keeps what records by then.
        save.again();
        save.again();
        assert!(!save.saving());
        keep(&save).await;
        keep(&save).await;
        assert_eq!(runs.load(Ordering::SeqCst), 2, "kept again, and once");
        // While a keeping runs nothing changes: no second one beside it, and whoever waits for it goes on waiting.
        let save = std::sync::Arc::new(QuitSave::default());
        let (release, released) = tokio::sync::oneshot::channel::<()>();
        let first = {
            let save = save.clone();
            tokio::spawn(async move { save.run(|| async move { let _ = released.await; }).await })
        };
        while !save.saving() {
            tokio::task::yield_now().await;
        }
        let second = tokio::spawn(keep(&save));
        save.again();
        tokio::time::sleep(Duration::from_millis(50)).await;
        assert!(save.saving() && !second.is_finished());
        release.send(()).unwrap();
        first.await.unwrap();
        tokio::time::timeout(Duration::from_secs(1), second).await.expect("it goes on once the keeping ended").unwrap();
        assert_eq!(runs.load(Ordering::SeqCst), 2);
        // The person's own Quit asks whether something records, and that began after whatever was kept before.
        let all = code("app_life.rs");
        let may_quit = &all[all.find("pub async fn may_quit(").unwrap()..];
        let may_quit = &may_quit[..may_quit.find("\n}\n").unwrap()];
        assert!(may_quit.find("if recording {\n        quit_save().again();").unwrap() < may_quit.find("quit_goes_on(").unwrap(), "{may_quit}");
    }

    #[tokio::test]
    async fn a_keeping_that_panics_still_lets_the_others_go() {
        let save = std::sync::Arc::new(QuitSave::default());
        let first = {
            let save = save.clone();
            tokio::spawn(async move { save.run(|| async { panic!("the keeping failed") }).await })
        };
        assert!(first.await.is_err(), "it panicked");
        assert!(!save.saving());
        tokio::time::timeout(Duration::from_millis(100), save.run(|| async {})).await.expect("nobody waits for ever");
    }

    #[test]
    fn echoledger_is_a_normal_mac_app() {
        // Never the Dock-less modes, in any run: not in the code, not in Info.plist. The one exception is spaces.rs (a
        // product decision): while the display in use shows another app in a real full-screen Space, EchoLedger's menu
        // bar menu opens over it only without the Dock icon, which comes back as soon as it does not. No other code
        // changes the activation policy at all: lib.rs sets Regular for the run and the smoke test, spaces.rs's check
        // switches between Regular and Accessory, and nothing else calls either setter.
        let root = std::path::Path::new(env!("CARGO_MANIFEST_DIR"));
        let mut files = Vec::new();
        fn walk(dir: &std::path::Path, out: &mut Vec<std::path::PathBuf>) {
            for entry in std::fs::read_dir(dir).unwrap().flatten() {
                let path = entry.path();
                if path.is_dir() {
                    walk(&path, out);
                } else if path.extension().is_some_and(|e| e == "rs") && path.file_name().is_some_and(|n| n != "tests.rs") {
                    out.push(path);
                }
            }
        }
        walk(&root.join("src"), &mut files);
        let mut setters = 0;
        for file in &files {
            let text = std::fs::read_to_string(file).unwrap();
            let app_code = text.split("\n#[cfg(test)]\nmod tests").next().unwrap();
            // Every way to call it: AppKit's method, its selector (msg_send!, sel!), Tauri's two setters.
            let calls = ["setActivationPolicy(", "setActivationPolicy:", "set_activation_policy(", "set_activation_policy_at_runtime("]
                .iter()
                .map(|form| app_code.matches(form).count())
                .sum::<usize>();
            setters += calls;
            let name = file.file_name().unwrap().to_string_lossy();
            match name.as_ref() {
                "spaces.rs" => {
                    assert_eq!(calls, 1, "spaces.rs: one switch");
                    assert_eq!(app_code.matches("ActivationPolicy::Accessory").count(), 1, "only the full-screen switch");
                    let check = &app_code[app_code.find("    pub fn check() {").unwrap()..];
                    let check = &check[..check.find("\n    }\n").unwrap()];
                    assert!(check.contains("app.setActivationPolicy(wanted);") && check.contains("Dock::Away => NSApplicationActivationPolicy::Accessory,"), "the switch lives in check()");
                }
                "lib.rs" => assert_eq!(calls, 2, "lib.rs: Regular for the run and the smoke test"),
                _ => assert_eq!(calls, 0, "{}: changes the activation policy", file.display()),
            }
            for dockless in ["ActivationPolicy::Prohibited", "set_dock_visibility(false)"] {
                assert!(!app_code.contains(dockless), "{}: {dockless}", file.display());
            }
            if name != "spaces.rs" {
                assert!(!app_code.contains("ActivationPolicy::Accessory"), "{}: ActivationPolicy::Accessory", file.display());
            }
        }
        assert_eq!(setters, 3);
        let plist = std::fs::read_to_string(root.join("Info.plist")).unwrap();
        assert!(!plist.contains("LSUIElement") && !plist.contains("LSBackgroundOnly"), "an agent app has no Dock icon, no ⌘Tab and no Force Quit");
        // Regular for the whole run (the smoke test too), and a start at login leaves the focus where it was.
        let lib = code("lib.rs");
        assert_eq!(lib.matches("set_activation_policy(tauri::ActivationPolicy::Regular)").count(), 2, "the run and the smoke test");
        assert!(lib.contains(".activate_ignoring_other_apps(app_life::takes_focus_at_launch(autostart, smoke_dir.is_some()))"));
        assert!(takes_focus_at_launch(false, false), "opened by the person");
        assert!(!takes_focus_at_launch(true, false), "at login: in the Dock with its dot, no window, the focus stays");
        assert!(!takes_focus_at_launch(false, true), "the smoke test beside the person's work");
        assert!(lib.contains("if !autostart {\n                tray::show_main(&handle);"), "no window at login");
        // A click on the Dock icon opens the window (the reopen macOS sends a running app).
        assert!(lib.contains("if let RunEvent::Reopen { .. } = &event {\n            actions::show_main_from_outside(handle, &[]);"));
    }
}
