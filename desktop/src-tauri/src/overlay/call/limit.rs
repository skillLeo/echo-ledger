//! Windows: an end for building a window. The window library builds the web view on the app's main thread and waits there
//! for WebView2 in a loop of its own, which ends with WebView2's answer and with nothing else (webview2-com,
//! `wait_with_pump`). On a computer that was busy the answer never came, and the whole app stood still for the rest of the
//! call (27 December 2026, 3 of 14 times).
//!
//! That loop has one other way out: Windows' word that a program ends (`WM_QUIT`). So a timer on the same thread says that
//! word after [`WITHIN`], the loop gives up, and the library says that the window was not built. The app's own loop would end
//! the app at the same word, in the middle of a recording: it never sees it, because the word is taken back on the same
//! thread before anything else runs there ([`take_back`]).

use std::cell::Cell;
use std::time::Duration;

use tauri::{AppHandle, Runtime};
use windows::Win32::Foundation::HWND;
use windows::Win32::System::Threading::GetCurrentThreadId;
use windows::Win32::UI::WindowsAndMessaging::{KillTimer, MSG, PM_QS_POSTMESSAGE, PM_REMOVE, PeekMessageW, PostMessageW, PostThreadMessageW, SetTimer, WM_QUIT};

/// A first web view on a computer with nothing to spare took 17 s. The one asked for here follows others.
pub const WITHIN: Duration = Duration::from_secs(20);

thread_local! {
    /// The timer of the build that runs on this thread now; 0: none.
    static TIMER: Cell<usize> = const { Cell::new(0) };
    /// It said the word.
    static SAID: Cell<bool> = const { Cell::new(false) };
}

/// Runs `build` on this thread, which has a loop for messages, and has whatever waits in it for a message give up after
/// `within`.
pub fn ends_within<T>(within: Duration, build: impl FnOnce() -> T) -> T {
    let _until = Until::begin(within);
    build()
}

/// Runs `build` on the app's main thread with that end, and waits for it: never called on that thread. None: it was not begun,
/// because one before it had no answer and the computer is to be calm first; it may be asked for again after that
/// (`page_life::until_calm`). So the app never stands still for two of them, one right after the other.
pub fn on_main<R: Runtime, T: Send + 'static>(app: &AppHandle<R>, build: impl FnOnce(&AppHandle<R>) -> tauri::Result<T> + Send + 'static) -> Option<tauri::Result<T>> {
    let (tell, told) = std::sync::mpsc::channel();
    let on_main = app.clone();
    let asked = app.run_on_main_thread(move || {
        let built = (!crate::page_life::builds_wait()).then(|| ends_within(WITHIN, || build(&on_main)));
        if matches!(built, Some(Err(_))) {
            crate::page_life::wait_for_calm(&on_main);
        }
        let _ = tell.send(built);
    });
    if let Err(e) = asked {
        return Some(Err(e));
    }
    told.recv().unwrap_or(Some(Err(tauri::Error::FailedToReceiveMessage)))
}

/// Lets go of the timer and takes the word back, however the build ended.
struct Until;

impl Until {
    fn begin(within: Duration) -> Self {
        SAID.set(false);
        // SAFETY: a timer of this thread alone, without a window; its function has the form Windows wants and touches only
        // what belongs to this thread. Without a timer (0) the build has no end, as before.
        TIMER.set(unsafe { SetTimer(None, 0, u32::try_from(within.as_millis()).unwrap_or(u32::MAX), Some(too_long)) });
        Self
    }
}

impl Drop for Until {
    fn drop(&mut self) {
        let timer = TIMER.replace(0);
        if timer != 0 {
            // SAFETY: this thread's own timer; one that is gone already is no harm.
            let _ = unsafe { KillTimer(None, timer) };
        }
        if SAID.replace(false) {
            take_back();
            eprintln!("[echoledger] a window took longer than it may to be built: the web view did not answer, and the app goes on");
        }
    }
}

/// Takes the word out of this thread's queue, if the loop that waited has not taken it. It stands there in one of two ways:
/// as the message that the timer posted, which is found among any others; or, where another loop of the system saw it first
/// and passed it on (`PostQuitMessage`), as a mark that Windows shows only once no posted message is left. So those are set
/// aside, and posted again in their order.
fn take_back() {
    let mut next = MSG::default();
    // SAFETY: it reads this thread's own messages.
    if unsafe { PeekMessageW(&mut next, None, WM_QUIT, WM_QUIT, PM_REMOVE) }.as_bool() {
        return;
    }
    let mut others = Vec::new();
    // SAFETY: as above. Never more than Windows keeps for one thread.
    while others.len() < 10_000 && unsafe { PeekMessageW(&mut next, None, 0, 0, PM_REMOVE | PM_QS_POSTMESSAGE) }.as_bool() {
        if next.message == WM_QUIT {
            break;
        }
        others.push(next);
    }
    for MSG { hwnd, message, wParam, lParam, .. } in others {
        // SAFETY: a message that was on its way to this thread, sent on to the same window, or to the thread itself. One whose
        // window has gone meanwhile is refused, as it would have been thrown away.
        let _ = unsafe { if hwnd.is_invalid() { PostThreadMessageW(GetCurrentThreadId(), message, wParam, lParam) } else { PostMessageW(Some(hwnd), message, wParam, lParam) } };
    }
}

/// The timer's own function: Windows runs it on this thread, inside the loop that waits. One that comes after the build says
/// nothing.
unsafe extern "system" fn too_long(_: HWND, _: u32, timer: usize, _: u32) {
    if timer != 0 && TIMER.get() == timer && !SAID.replace(true) {
        // SAFETY: it only puts a message into this thread's own queue.
        let _ = unsafe { PostThreadMessageW(GetCurrentThreadId(), WM_QUIT, Default::default(), Default::default()) };
    }
}

#[cfg(test)]
mod tests {
    use std::sync::mpsc::channel;
    use std::time::Instant;

    use windows::Win32::UI::WindowsAndMessaging::{DispatchMessageW, PM_NOREMOVE, PostQuitMessage, TranslateMessage, WM_APP};

    use super::*;

    /// What stands in this thread's queue, looked at without taking it: whether the app's own loop would end now.
    fn would_end() -> bool {
        let mut next = MSG::default();
        unsafe { PeekMessageW(&mut next, None, WM_QUIT, WM_QUIT, PM_NOREMOVE) }.as_bool() && next.message == WM_QUIT
    }

    /// Handles this thread's messages for so long, as the app's own loop does. True when the app would have ended.
    fn ends_in(long: Duration) -> bool {
        let from = Instant::now();
        let mut message = MSG::default();
        while from.elapsed() < long {
            if unsafe { PeekMessageW(&mut message, None, 0, 0, PM_REMOVE) }.as_bool() {
                if message.message == WM_QUIT {
                    return true;
                }
                unsafe {
                    let _ = TranslateMessage(&message);
                    DispatchMessageW(&message);
                }
            } else {
                std::thread::sleep(Duration::from_millis(5));
            }
        }
        false
    }

    #[test]
    fn a_wait_without_an_answer_ends_and_the_app_does_not() {
        for _ in 0..3 {
            // The library's own loop, and nobody ever answers.
            let (_nobody, answer) = channel::<()>();
            let from = Instant::now();
            assert!(ends_within(Duration::from_millis(200), || webview2_com::wait_with_pump(answer)).is_err());
            assert!(from.elapsed() >= Duration::from_millis(150) && from.elapsed() < Duration::from_secs(10), "{:?}", from.elapsed());
            assert!(!would_end() && !ends_in(Duration::from_millis(400)), "the word is taken back");
        }
    }

    #[test]
    fn a_window_that_is_built_in_time_leaves_no_word_behind() {
        let (tell, answer) = channel();
        tell.send(7).unwrap();
        assert_eq!(ends_within(Duration::from_millis(100), || webview2_com::wait_with_pump(answer)).ok(), Some(7));
        assert!(!ends_in(Duration::from_millis(400)), "its timer is gone with it");
    }

    /// Handles only the timer's messages until it has said the word.
    fn until_said() {
        use windows::Win32::UI::WindowsAndMessaging::WM_TIMER;
        let (from, mut message) = (Instant::now(), MSG::default());
        while !SAID.get() {
            assert!(from.elapsed() < Duration::from_secs(10), "the timer never came");
            if unsafe { PeekMessageW(&mut message, None, WM_TIMER, WM_TIMER, PM_REMOVE) }.as_bool() {
                unsafe { DispatchMessageW(&message) };
            } else {
                std::thread::sleep(Duration::from_millis(5));
            }
        }
    }

    /// The timer has spoken, and before the loop hears it the answer comes, while other messages wait. Whichever way the
    /// word stands there, it goes, or the app would end a moment later; the others stay, in their order.
    #[test]
    fn an_answer_in_the_same_moment_as_the_word_counts_and_only_the_word_goes() {
        let thread = unsafe { GetCurrentThreadId() };
        let others = || (1..=3).for_each(|n| unsafe { PostThreadMessageW(thread, WM_APP + n, Default::default(), Default::default()) }.unwrap());
        for passed_on in [false, true] {
            let built = ends_within(Duration::from_millis(50), || {
                until_said();
                if passed_on {
                    // Another loop of the system took it and said it again in its own way.
                    let mut word = MSG::default();
                    assert!(unsafe { PeekMessageW(&mut word, None, WM_QUIT, WM_QUIT, PM_REMOVE) }.as_bool());
                    unsafe { PostQuitMessage(0) };
                }
                others();
                "built"
            });
            assert_eq!(built, "built");
            let mut message = MSG::default();
            for n in 1..=3 {
                assert!(unsafe { PeekMessageW(&mut message, None, 0, 0, PM_REMOVE) }.as_bool() && message.message == WM_APP + n, "passed on: {passed_on}, the {n}. is {}", message.message);
            }
            assert!(!would_end() && !ends_in(Duration::from_millis(200)), "passed on: {passed_on}");
        }
    }
}
