//! The call window on a Mac: a floating panel like the other floating windows, but with the system's own title strip and
//! its three buttons. Red and yellow close the window (during a call the small bar comes); yellow never sends it to the
//! Dock, whose small picture of it could show in a screen share. Green makes it as large as the screen allows, never
//! full screen, and back.

use objc2::runtime::{AnyClass, AnyObject, NSObjectProtocol};
use objc2::{msg_send, sel};
use objc2_app_kit::{NSEventType, NSWindow, NSWindowButton, NSWindowCollectionBehavior};
use tauri::utils::config::Color;
use tauri::{Manager, Runtime, Theme, TitleBarStyle, WebviewWindow, WebviewWindowBuilder};

use super::{BAR, CALL};
use crate::overlay::geometry::{MAC_FLOATING_LEVEL, MAC_OVERLAY_BEHAVIOUR, MAC_OVERLAY_LEVEL};

/// The strip's colour in the dark and the light look: the page's top bar's, so that the two are one.
const STRIP: [Color; 2] = [Color(0x18, 0x18, 0x1b, 255), Color(255, 255, 255, 255)];

/// The strip in the look the window has now.
pub fn colour_strip<R: Runtime>(window: &WebviewWindow<R>) {
    let light = window.theme().is_ok_and(|theme| theme == Theme::Light);
    let _ = window.set_background_color(Some(STRIP[usize::from(light)]));
}

/// The strip above the page, in the page's colour, with nothing written in it.
pub fn with_strip<'a, R: Runtime, M: Manager<R>>(builder: WebviewWindowBuilder<'a, R, M>) -> WebviewWindowBuilder<'a, R, M> {
    builder
        .decorations(true)
        .title_bar_style(TitleBarStyle::Transparent)
        .hidden_title(true)
        .background_color(STRIP[0])
}

/// The level the window floats at (pure): the large one above ordinary windows only, so the bar with which a meeting app
/// says that the screen is shared stays in front of it, or among them when it is not kept on top; the small bar above
/// everything, as the recording controls are.
pub fn level(label: &str, on_top: bool) -> isize {
    match (label == BAR, on_top) {
        (true, _) => MAC_OVERLAY_LEVEL,
        (false, true) => MAC_FLOATING_LEVEL,
        (false, false) => 0,
    }
}

/// Above ordinary windows, or among them. Tauri's own switch sets another level than [`level`], and its answer knows
/// only that one.
pub fn keep_on_top<R: Runtime>(window: &WebviewWindow<R>, on_top: bool) {
    let target = window.clone();
    let _ = window.run_on_main_thread(move || {
        let Ok(pointer) = target.ns_window() else { return };
        // SAFETY: the window's own NSWindow (alive while `target` is), on the main thread.
        let ns_window: &NSWindow = unsafe { &*(pointer as *const NSWindow) };
        ns_window.setLevel(level(target.label(), on_top));
    });
}

/// Whether it is above ordinary windows now, read from the window. It waits for the main thread.
pub fn is_on_top<R: Runtime>(window: &WebviewWindow<R>) -> bool {
    let (tx, rx) = std::sync::mpsc::channel();
    let target = window.clone();
    let asked = window.run_on_main_thread(move || {
        // SAFETY: as in `keep_on_top`.
        let above = target.ns_window().is_ok_and(|pointer| unsafe { &*(pointer as *const NSWindow) }.level() > 0);
        let _ = tx.send(above);
    });
    asked.is_ok() && rx.recv_timeout(std::time::Duration::from_secs(2)).unwrap_or(false)
}

/// Makes a window just built a floating panel of ours. On the main thread, in the build itself, before a first frame.
pub fn frame<R: Runtime>(window: &WebviewWindow<R>, on_top: bool) {
    let Ok(pointer) = window.ns_window() else { return };
    // SAFETY: Tauri hands out the window's own NSWindow, alive while `window` is; the build runs on the main thread.
    let ns_window: &NSWindow = unsafe { &*(pointer as *const NSWindow) };
    if let Err(why) = crate::overlay::macos::make_panel(ns_window) {
        eprintln!("[echoledger] the {} is not a floating panel: {why}", crate::privacy::window_name(window.label()));
    }
    ns_window.setLevel(level(window.label(), on_top));
    ns_window.setCollectionBehavior(NSWindowCollectionBehavior(MAC_OVERLAY_BEHAVIOUR));
    ns_window.setCanHide(false);
    ns_window.setExcludedFromWindowsMenu(true);
    // Yellow does what red does.
    if window.label() == CALL
        && let Some(yellow) = ns_window.standardWindowButton(NSWindowButton::MiniaturizeButton)
    {
        // SAFETY: the button's target is its own window, which outlives it, and `performClose:` is NSWindow's own.
        unsafe {
            yellow.setTarget(Some(ns_window));
            yellow.setAction(Some(sel!(performClose:)));
        }
    }
}

/// A press near the page's lower left corner and its end, as AppKit hands them over (the smoke test only: the pointer
/// stays where it is).
pub fn press<R: Runtime>(window: &WebviewWindow<R>) {
    let target = window.clone();
    let _ = window.run_on_main_thread(move || {
        let (Ok(pointer), Some(class)) = (target.ns_window(), AnyClass::get(c"NSEvent")) else { return };
        // SAFETY: as in `keep_on_top`.
        let ns_window: &NSWindow = unsafe { &*(pointer as *const NSWindow) };
        let number = ns_window.windowNumber();
        let at = objc2_foundation::NSPoint::new(20.0, 20.0);
        for (kind, pressure) in [(NSEventType::LeftMouseDown.0, 1.0f32), (NSEventType::LeftMouseUp.0, 0.0f32)] {
            // SAFETY: NSEvent's own maker of a mouse event, on the main thread; its answer is checked before it is used.
            unsafe {
                let event: *mut AnyObject = msg_send![class, mouseEventWithType: kind, location: at, modifierFlags: 0usize, timestamp: 0.0f64, windowNumber: number, context: std::ptr::null_mut::<AnyObject>(), eventNumber: 0isize, clickCount: 1isize, pressure: pressure];
                if let Some(event) = event.as_ref() {
                    let _: () = msg_send![ns_window, sendEvent: event];
                }
            }
        }
    });
}

/// Kills the process that draws the window's page (`super::kill_page`).
pub fn kill_page<R: Runtime>(window: &WebviewWindow<R>) -> bool {
    page_process(window).is_some_and(|pid| std::process::Command::new("/bin/kill").args(["-9", &pid.to_string()]).status().is_ok_and(|done| done.success()))
}

/// The process that draws the window's page. WebKit has no public name for it, so this is asked for by the smoke test only,
/// and only when the web view answers it.
pub fn page_process<R: Runtime>(window: &WebviewWindow<R>) -> Option<i32> {
    let (tx, rx) = std::sync::mpsc::channel();
    let asked = window.with_webview(move |webview| {
        // SAFETY: Tauri hands out the window's own WKWebView, on the main thread, alive for this call.
        let view = unsafe { (webview.inner() as *const objc2::runtime::NSObject).as_ref() };
        let process = view.filter(|view| view.respondsToSelector(sel!(_webProcessIdentifier))).map(|view| {
            // SAFETY: the selector exists on this view (asked just above); it takes nothing and answers a pid.
            let pid: i32 = unsafe { msg_send![view, _webProcessIdentifier] };
            pid
        });
        let _ = tx.send(process);
    });
    let process = asked.ok().and_then(|()| rx.recv_timeout(std::time::Duration::from_secs(2)).ok().flatten());
    // Never 0 (this process' group) or a negative one (another group).
    process.filter(|pid| *pid > 1)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn the_large_window_stays_under_the_meeting_app_s_share_bar_and_the_small_bar_above_everything() {
        assert_eq!(level(CALL, true), 3);
        assert_eq!(level(CALL, false), 0, "not kept on top: among the ordinary windows");
        assert_eq!([true, false].map(|on_top| level(BAR, on_top)), [25; 2]);
        assert_eq!([true, false].map(|on_top| level(crate::madad::page_window::PAGE, on_top)), [3, 0], "the page after a call goes back among them, too");
    }
}
