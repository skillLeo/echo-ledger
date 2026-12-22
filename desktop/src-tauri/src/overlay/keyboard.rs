//! The Call Assistant card takes the keyboard only while its Ask field is in use (screen help's "Ask about this
//! window"). The card never takes it otherwise: on macOS it is a panel that never becomes key, on Windows a window that
//! never activates, so the app in front keeps the keyboard during the call and a field on the card could take no
//! typing. A press on the field asks for it (`assist_keyboard`); leaving the field (Esc, sending, a press elsewhere, the
//! field gone, the card hidden) gives it back to the app that had it.
//!
//! macOS: the panel answers yes to `canBecomeKeyWindow` for as long as it was asked, and is made key; it stays a
//! non-activating panel, so the app in front stays the active app ([`super::macos::keyboard`]). Windows: the window may
//! activate for as long as it was asked (tao's focusable flag, which is `WS_EX_NOACTIVATE` cleared) and is brought to
//! the foreground; given back, the window that was in front before is brought back to the foreground.

use std::sync::atomic::{AtomicBool, Ordering};

use tauri::{AppHandle, Manager, Runtime, WebviewWindow};

use super::ASSIST;

/// Whether the card has the keyboard (its Ask field is in use).
static HELD: AtomicBool = AtomicBool::new(false);

/// The window in front before the card took the keyboard (Windows: its handle; 0: none).
#[cfg(windows)]
static BEFORE: std::sync::atomic::AtomicIsize = std::sync::atomic::AtomicIsize::new(0);

/// Whether the keyboard is with the window `label`: the card while its Ask field is in use, never another window.
pub fn held(label: &str) -> bool {
    label == ASSIST && HELD.load(Ordering::SeqCst)
}

/// What a request changes (pure): `Some(on)` when the card's keyboard goes from `was` to `on`, `None` when it is already
/// so (a second press on the field, a blur after Esc gave it back).
pub fn change(was: bool, on: bool) -> Option<bool> {
    (was != on).then_some(on)
}

/// The card's page asks for the keyboard (`on`: a press on its Ask field) or gives it back (`off`).
pub fn set<R: Runtime>(app: &AppHandle<R>, on: bool) {
    let Some(window) = app.get_webview_window(ASSIST) else {
        // The card is gone: nothing has the keyboard, and no later window takes it by its place.
        HELD.store(false, Ordering::SeqCst);
        #[cfg(target_os = "macos")]
        super::macos::forget_keyboard();
        return;
    };
    let was = HELD.swap(on, Ordering::SeqCst);
    if change(was, on).is_some() {
        apply(&window, on);
    }
}

/// The card hides or goes: the keyboard is given back, if the card had it.
pub fn give_back<R: Runtime>(app: &AppHandle<R>) {
    set(app, false);
}

#[cfg(target_os = "macos")]
fn apply<R: Runtime>(window: &WebviewWindow<R>, on: bool) {
    super::macos::keyboard(window, on);
}

#[cfg(windows)]
fn apply<R: Runtime>(window: &WebviewWindow<R>, on: bool) {
    use windows::Win32::Foundation::HWND;
    use windows::Win32::UI::WindowsAndMessaging::{GetForegroundWindow, IsWindow, SetForegroundWindow};
    let Ok(own) = window.hwnd() else { return };
    let own = own.0 as isize;
    if on {
        // SAFETY: GetForegroundWindow takes nothing and only answers a handle (null: none).
        let front = unsafe { GetForegroundWindow() }.0 as isize;
        BEFORE.store(if front == own { 0 } else { front }, Ordering::SeqCst);
        let _ = window.set_focusable(true);
        // The press on the field was the last input, so the system lets the card come to the foreground.
        let _ = window.set_focus();
    } else {
        let _ = window.set_focusable(false);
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
    let _ = window.set_focusable(on);
    if on {
        let _ = window.set_focus();
    }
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
    fn the_card_hidden_gives_the_keyboard_back_and_its_esc_poll_leaves_the_card_open() {
        let here = env!("CARGO_MANIFEST_DIR");
        let live = std::fs::read_to_string(format!("{here}/src/assist/live.rs")).unwrap();
        let hide = &live[live.find("pub fn hide_card").unwrap()..];
        let hide = &hide[..hide.find("\n}\n").unwrap()];
        assert!(hide.contains("crate::overlay::keyboard::give_back(app)"), "hiding the card gives the keyboard back");
        let overlay = std::fs::read_to_string(format!("{here}/src/overlay/mod.rs")).unwrap();
        let poll = &overlay[overlay.find("if CLOSE_ON_ESCAPE.contains(&label) {").unwrap()..];
        let poll = &poll[..poll.find("escape_over.insert(label, escape);").unwrap()];
        assert!(poll.contains("keyboard::held(label)"), "Esc in the card's field is the field's, never the card's ×");
        let commands = std::fs::read_to_string(format!("{here}/src/commands.rs")).unwrap();
        assert!(commands.contains("pub fn assist_keyboard(app: AppHandle, on: bool)"));
    }
}
