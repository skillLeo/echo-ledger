//! The Call Assistant card takes the keyboard only while its Ask field is in use (screen help's "Ask about this
//! window"). The card never takes it otherwise: on macOS it is a panel that never becomes key, on Windows a window that
//! never activates, so the app in front keeps the keyboard during the call and a field on the card could take no
//! typing. A press on the field asks for it (`assist_keyboard`); leaving the field (Esc, sending, a press elsewhere, the
//! field gone, the card hidden) gives it back to the app that had it.
//!
//! macOS: the panel answers yes to `canBecomeKeyWindow` for as long as it was asked, and is made key; it stays a
//! non-activating panel, so the app in front stays the active app ([`super::macos::keyboard`]). Windows: the window may
//! activate for as long as it was asked (`WS_EX_NOACTIVATE` cleared, [`super::styles`]) and is brought to
//! the foreground; given back, the window that was in front before is brought back to the foreground.

use std::sync::atomic::{AtomicBool, Ordering};

use tauri::{AppHandle, Manager, Runtime, WebviewWindow};

use super::ASSIST;

/// Whether the card has the keyboard (its Ask field is in use).
static HELD: AtomicBool = AtomicBool::new(false);

/// Esc was still down as the field gave the keyboard back: that press was the field's (it left the field), so the card's
/// Esc poll never reads it as a new one, until it is let go.
static ESCAPE_SEEN: AtomicBool = AtomicBool::new(false);

/// The window in front before the card took the keyboard (Windows: its handle; 0: none).
#[cfg(windows)]
static BEFORE: std::sync::atomic::AtomicIsize = std::sync::atomic::AtomicIsize::new(0);

/// Whether the keyboard is with the window `label`: the card while its Ask field is in use, never another window.
pub fn held(label: &str) -> bool {
    label == ASSIST && HELD.load(Ordering::SeqCst)
}

/// Whether the card's Esc poll leaves a held Esc alone (pure), and whether the field's last press is still to be let go
/// after this read: while the field has the keyboard (`held`), and after it gave it back with Esc still down (`seen`)
/// until Esc is let go (`escape_down` false); a press after that is the card's again.
pub fn quiet_now(held: bool, seen: bool, escape_down: bool) -> (bool, bool) {
    if held {
        return (true, seen);
    }
    let seen = seen && escape_down;
    (seen, seen)
}

/// [`quiet_now`] for the window `label` (the card's only), with Esc down or not now; read by the Esc poll each tick.
pub fn quiet(label: &str, escape_down: bool) -> bool {
    if label != ASSIST {
        return false;
    }
    let (quiet, seen) = quiet_now(HELD.load(Ordering::SeqCst), ESCAPE_SEEN.load(Ordering::SeqCst), escape_down);
    if !seen {
        ESCAPE_SEEN.store(false, Ordering::SeqCst);
    }
    quiet
}

/// What a request changes (pure): `Some(on)` when the card's keyboard goes from `was` to `on`, `None` when it is already
/// so (a second press on the field, a blur after Esc gave it back).
pub fn change(was: bool, on: bool) -> Option<bool> {
    (was != on).then_some(on)
}

/// The card's page asks for the keyboard (`on`: a press on its Ask field) or gives it back (`off`).
pub fn set<R: Runtime>(app: &AppHandle<R>, on: bool) {
    let Some(window) = app.get_webview_window(ASSIST) else {
        forget();
        return;
    };
    // Given back with Esc down (the field's own Esc): that press is marked as seen before the poll can read the card as
    // without the keyboard, so it never reaches the card's ×.
    if !on && super::pointer::escape_held() {
        ESCAPE_SEEN.store(true, Ordering::SeqCst);
    }
    let was = HELD.swap(on, Ordering::SeqCst);
    if change(was, on).is_some() {
        apply(&window, on);
    }
}

/// The card hides or goes: the keyboard is given back, if the card had it.
pub fn give_back<R: Runtime>(app: &AppHandle<R>) {
    set(app, false);
}

/// The card's window is gone (destroyed): nothing has the keyboard, no Esc of the field's is still to be let go, and no
/// later window takes the keyboard by its place, nor brings back a window that was in front before it.
pub fn forget() {
    HELD.store(false, Ordering::SeqCst);
    ESCAPE_SEEN.store(false, Ordering::SeqCst);
    #[cfg(target_os = "macos")]
    super::macos::forget_keyboard();
    #[cfg(windows)]
    BEFORE.store(0, Ordering::SeqCst);
}

#[cfg(target_os = "macos")]
fn apply<R: Runtime>(window: &WebviewWindow<R>, on: bool) {
    super::macos::keyboard(window, on);
}

/// Posted to the main thread, never waited for: a hide or a call's end that gives the keyboard back may hold a lock. It
/// still comes before anything posted after it (the card's window hidden).
#[cfg(windows)]
fn apply<R: Runtime>(window: &WebviewWindow<R>, on: bool) {
    let target = window.clone();
    let _ = window.run_on_main_thread(move || apply_now(&target, on));
}

#[cfg(windows)]
fn apply_now<R: Runtime>(window: &WebviewWindow<R>, on: bool) {
    use windows::Win32::Foundation::HWND;
    use windows::Win32::UI::WindowsAndMessaging::{GetForegroundWindow, IsWindow, SetForegroundWindow};
    let Ok(own_window) = window.hwnd() else { return };
    let own = own_window.0 as isize;
    if on {
        // SAFETY: GetForegroundWindow takes nothing and only answers a handle (null: none).
        let front = unsafe { GetForegroundWindow() }.0 as isize;
        BEFORE.store(if front == own { 0 } else { front }, Ordering::SeqCst);
        let _ = super::styles::keyboard_by_press(window, true);
        // The press on the field was the last input, so the system lets the card come to the foreground. Not the window
        // library's `set_focus`: it does nothing for a window that it did not show itself (`styles`).
        // SAFETY: it takes any handle; the card's own.
        let _ = unsafe { SetForegroundWindow(own_window) };
    } else {
        let _ = super::styles::keyboard_by_press(window, false);
        let before = BEFORE.swap(0, Ordering::SeqCst);
        // SAFETY: as above.
        let front = unsafe { GetForegroundWindow() }.0 as isize;
        // Only while the card is still in front: a press on another window already gave it the keyboard.
        if front == own && before != 0 {
            let before = HWND(before as *mut _);
            // SAFETY: IsWindow and SetForegroundWindow take any handle; one destroyed meanwhile is never brought back.
            unsafe {
                if IsWindow(Some(before)).as_bool() {
                    let _ = SetForegroundWindow(before);
                }
            }
        }
    }
}

#[cfg(not(any(target_os = "macos", windows)))]
fn apply<R: Runtime>(window: &WebviewWindow<R>, on: bool) {
    let target = window.clone();
    let _ = window.run_on_main_thread(move || {
        let _ = super::styles::keyboard_by_press(&target, on);
        if on {
            let _ = target.set_focus();
        }
    });
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn only_the_card_ever_has_the_keyboard_and_a_request_changes_it_once() {
        HELD.store(true, Ordering::SeqCst);
        assert!(held(ASSIST));
        for other in [super::super::OVERLAY, super::super::DICTATION, super::super::PILL, super::super::REVIEW, super::super::MIC_PROMPT] {
            assert!(!held(other), "{other}");
        }
        HELD.store(false, Ordering::SeqCst);
        assert!(!held(ASSIST));
        // A press on the field takes it once; a second press, or a blur after Esc gave it back, changes nothing.
        assert_eq!(change(false, true), Some(true));
        assert_eq!(change(true, true), None);
        assert_eq!(change(true, false), Some(false));
        assert_eq!(change(false, false), None);
    }

    #[test]
    fn esc_that_left_the_field_is_the_field_s_until_it_is_let_go_and_a_new_press_is_the_card_s() {
        // The poll each tick: quiet (the field's), else a new press over the card is its × (escape_news).
        let mut seen = false;
        let mut was_down = false;
        let mut tick = |held: bool, seen_now: &mut bool, down: bool| -> bool {
            let (quiet, still) = quiet_now(held, *seen_now, down);
            *seen_now = still;
            let close = !quiet && super::super::escape_news(was_down, down, true);
            was_down = down;
            close
        };
        // The field has the keyboard, Esc up.
        assert!(!tick(true, &mut seen, false));
        // Esc pressed: the field gives the keyboard back before the poll's next tick reads it, Esc still down (`set`
        // marks the press as seen).
        seen = true;
        assert!(!tick(false, &mut seen, true), "the field's Esc never closes the card");
        assert!(!tick(false, &mut seen, true), "still down: no new press");
        assert!(!tick(false, &mut seen, false), "let go");
        assert!(!seen);
        assert!(tick(false, &mut seen, true), "a new press over the card is its ×");
        // While the field has the keyboard, any Esc is the field's.
        assert_eq!(quiet_now(true, false, true), (true, false));
        // Marked before the keyboard goes: the poll never reads the card without it and the press unmarked.
        let code = include_str!("keyboard.rs");
        let set = &code[code.find("pub fn set<R: Runtime>").unwrap()..];
        let set = &set[..set.find("\n}\n").unwrap()];
        let marked = set.find("ESCAPE_SEEN.store(true").unwrap();
        assert!(marked < set.find("HELD.swap(on").unwrap() && set.contains("super::pointer::escape_held()"), "{set}");
    }

    #[test]
    fn the_card_hidden_gives_the_keyboard_back_and_its_esc_poll_leaves_the_card_open() {
        let here = env!("CARGO_MANIFEST_DIR");
        let live = std::fs::read_to_string(format!("{here}/src/assist/live.rs")).unwrap();
        let hide = &live[live.find("pub fn hide_card").unwrap()..];
        let hide = &hide[..hide.find("\n}\n").unwrap()];
        assert!(hide.contains("crate::overlay::keyboard::give_back(app)"), "hiding the card gives the keyboard back");
        // Every other way the card's window goes (a start with no session, a call's end, an end without its last turns).
        let hides: Vec<usize> = live.match_indices("crate::lifecycle::hide(app, WINDOW, \"assist\");").map(|(i, _)| i).collect();
        assert!(hides.len() >= 4);
        for at in hides {
            let before = &live[..at];
            let within = &before[before.rfind("fn ").unwrap()..];
            assert!(within.contains("crate::overlay::keyboard::give_back(app);"), "the keyboard given back first: {within}");
        }
        // The card's window destroyed: nothing keeps its keyboard.
        let lifecycle = std::fs::read_to_string(format!("{here}/src/lifecycle.rs")).unwrap();
        let destroyed = &lifecycle[lifecycle.find("pub fn on_destroyed(").unwrap()..];
        let destroyed = &destroyed[..destroyed.find("\n}\n").unwrap()];
        assert!(destroyed.contains("if label == overlay::ASSIST {\n        overlay::keyboard::forget();"), "{destroyed}");
        let overlay = std::fs::read_to_string(format!("{here}/src/overlay/mod.rs")).unwrap();
        let poll = &overlay[overlay.find("if CLOSE_ON_ESCAPE.contains(&label) {").unwrap()..];
        let poll = &poll[..poll.find("escape_over.insert(label, escape);").unwrap()];
        assert!(poll.contains("!keyboard::quiet(label, pointer::escape_held())"), "Esc in the card's field is the field's, never the card's ×");
        // Only the card asks for its keyboard.
        let commands = std::fs::read_to_string(format!("{here}/src/commands.rs")).unwrap();
        let command = &commands[commands.find("pub fn assist_keyboard(").unwrap()..];
        let command = &command[..command.find("\n}\n").unwrap()];
        assert!(command.contains("window: WebviewWindow") && command.contains("if window.label() != crate::overlay::ASSIST {\n        return;"), "{command}");
    }
}
