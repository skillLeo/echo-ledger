//! In a call with the small windows' flag on (RD-1, `ui_compact_floating`), nothing piles up over the call:
//! - the after-call window and the "Record?" prompt ([`PANELS`]) show one at a time: one asked for while the other is on
//!   the screen waits its turn, first come first served, and shows once the other has gone. The captions, the card, the
//!   pill and the dictation box always show (the dictation box says the microphone is on, so it never waits);
//! - the system's notifications wait for the call's end (they are in Activity already, its badge counting them); then
//!   the newest [`SHOWN_AFTER`] show, the rest stay in Activity only.
//!
//! "In a call": a meeting is detected (`privacy::call_detected`), with the flag on as the server last said it.

use std::collections::VecDeque;
use std::sync::Mutex;
use std::time::{Duration, Instant};

use tauri::{AppHandle, Manager, Runtime};

use super::{MIC_PROMPT, REVIEW};

/// The pop-up panels that show one at a time in a call.
pub const PANELS: [&str; 2] = [REVIEW, MIC_PROMPT];

/// How many held notifications show once the call is over.
pub const SHOWN_AFTER: usize = 3;

/// How long a notification waits for a call to end at most (as one held for a screen share).
pub const HELD_AT_MOST: Duration = crate::privacy::HELD_AT_MOST;

/// Whether this is a call with the flag on.
pub fn on<R: Runtime>(app: &AppHandle<R>) -> bool {
    crate::privacy::call_detected(app) && app.try_state::<crate::AppState>().is_some_and(|state| crate::ui_flags::cached(&state).is_on(super::floating::FLAG))
}

type Show = Box<dyn FnOnce() + Send>;

/// The panels waiting their turn: the window, what asked for it, and how to show it then.
static WAITING: Mutex<VecDeque<(&'static str, &'static str, Show)>> = Mutex::new(VecDeque::new());

/// Whether `label` waits (pure): in a call with the flag on, it is one of the panels and another of them is on the
/// screen. The same window asked for again (the after-call window's chip over its card, a prompt in the place of another)
/// never waits, for itself or for the other panel: it is on the screen already (both came before the call), and what it
/// shows changes in place.
pub fn must_wait(label: &str, in_call: bool, on_screen: &[&str]) -> bool {
    in_call && PANELS.contains(&label) && !on_screen.contains(&label) && on_screen.iter().any(|other| PANELS.contains(other))
}

/// The queue with `label`'s show for `reason` added (pure on the queue): at the end, or in the place of the one it waits
/// with already for the same reason (the newest content, its turn kept).
pub fn queued<T>(queue: &mut VecDeque<(&'static str, &'static str, T)>, label: &'static str, reason: &'static str, show: T) {
    match queue.iter_mut().find(|(l, r, _)| *l == label && *r == reason) {
        Some(entry) => entry.2 = show,
        None => queue.push_back((label, reason, show)),
    }
}

fn panels_on_screen<R: Runtime>(app: &AppHandle<R>) -> Vec<&'static str> {
    PANELS.into_iter().filter(|label| crate::lifecycle::on_screen(app, label)).collect()
}

/// A panel is asked for: true when it waits its turn (`show` runs then, to show it with what it was asked to show); false
/// when it shows now.
pub fn waits(app: &AppHandle, label: &'static str, reason: &'static str, show: impl FnOnce() + Send + 'static) -> bool {
    if !must_wait(label, on(app), &panels_on_screen(app)) {
        return false;
    }
    queued(&mut WAITING.lock().unwrap_or_else(|p| p.into_inner()), label, reason, Box::new(show) as Show);
    true
}

/// A show of `label` for `reason` still waiting is not wanted any more (what it was to show has gone). True when one
/// was waiting.
pub fn forget(label: &str, reason: &str) -> bool {
    let mut waiting = WAITING.lock().unwrap_or_else(|p| p.into_inner());
    let before = waiting.len();
    waiting.retain(|(l, r, _)| !(*l == label && *r == reason));
    waiting.len() != before
}

/// `label` was let go for `reason` (`lifecycle::hide`): a show of it still waiting is not wanted any more, and a panel
/// that went makes room for the next one waiting (on a task of its own: the caller may hold its own locks).
pub fn hidden(app: &AppHandle, label: &str, reason: &str) {
    forget(label, reason);
    let any = !WAITING.lock().unwrap_or_else(|p| p.into_inner()).is_empty();
    if any && PANELS.contains(&label) {
        let app = app.clone();
        tauri::async_runtime::spawn(async move { next(&app) });
    }
}

/// Shows the panels waiting while there is room: one while a call goes on, every one once it is over.
fn next(app: &AppHandle) {
    loop {
        if on(app) && !panels_on_screen(app).is_empty() {
            return;
        }
        let Some((_, _, show)) = WAITING.lock().unwrap_or_else(|p| p.into_inner()).pop_front() else { return };
        show();
    }
}

/// The notifications held for the call, oldest first, and whether a task waits for the call's end.
static HELD: Mutex<(Vec<Show>, bool)> = Mutex::new((Vec::new(), false));

/// The held notifications that show after the call (pure): the newest [`SHOWN_AFTER`], in the order they came, so the
/// newest ends on top.
pub fn shown_after<T>(mut held: Vec<T>) -> Vec<T> {
    let skip = held.len().saturating_sub(SHOWN_AFTER);
    held.drain(..skip);
    held
}

/// A notification during a call with the flag on: `show` runs once the call is over (or after [`HELD_AT_MOST`]), if it
/// is among the newest [`SHOWN_AFTER`] then. False when there is no such call (it shows now). `show` must not wait for
/// the call again (`notifications::show_now`), or the call would hold it past [`HELD_AT_MOST`].
pub fn holds(app: &AppHandle, show: impl FnOnce() + Send + 'static) -> bool {
    if !on(app) {
        return false;
    }
    let mut held = HELD.lock().unwrap_or_else(|p| p.into_inner());
    held.0.push(Box::new(show));
    // Only the newest ever show: the older ones are let go now (they stay in Activity).
    held.0 = shown_after(std::mem::take(&mut held.0));
    if !std::mem::replace(&mut held.1, true) {
        let app = app.clone();
        tauri::async_runtime::spawn(async move {
            let started = Instant::now();
            while on(&app) && started.elapsed() < HELD_AT_MOST {
                tokio::time::sleep(Duration::from_secs(1)).await;
            }
            // Taken and the waiter let go in one step: a notification held right after gets a waiter of its own.
            let list = {
                let mut held = HELD.lock().unwrap_or_else(|p| p.into_inner());
                held.1 = false;
                std::mem::take(&mut held.0)
            };
            for show in shown_after(list) {
                // A Mac's notification can wait for its answer on the thread that shows it: never on the runtime's.
                let _ = tokio::task::spawn_blocking(show).await;
            }
        });
    }
    true
}

#[cfg(test)]
mod tests;
