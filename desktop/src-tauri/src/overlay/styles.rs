//! Whether clicks go through a floating window, and whether a press gives it the keyboard.
//!
//! On Windows EchoLedger changes these two itself and never asks the window library. The library keeps its own record of
//! whether a window is shown, and with every change of any style it shows or hides the window to match. EchoLedger shows
//! and puts away its floating windows without the library (`privacy::put_away`: the library would take the focus), so
//! that record stays as it was when the window was built: the captions and the card, built hidden, left the screen as
//! soon as clicks went through them, and a window that was put away would have come back.

use tauri::{Runtime, WebviewWindow};

/// Windows' bits of a window's extended style: `WS_EX_TRANSPARENT`, `WS_EX_LAYERED` and `WS_EX_NOACTIVATE`.
pub const TRANSPARENT: u32 = 0x20;
pub const LAYERED: u32 = 0x8_0000;
pub const NO_ACTIVATE: u32 = 0x800_0000;

/// What changes.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Style {
    /// Clicks go to what is under the window.
    ClickThrough(bool),
    /// A press in the window makes it the window in front.
    KeyboardByPress(bool),
}

/// The extended style of a window after `style` changed, from what it is `now`: every other bit stays (pure).
pub fn after(now: u32, style: Style) -> u32 {
    let (bits, on) = match style {
        // The two together: a window that is only transparent still takes the clicks meant for another program's window.
        Style::ClickThrough(on) => (TRANSPARENT | LAYERED, on),
        Style::KeyboardByPress(on) => (NO_ACTIVATE, !on),
    };
    if on { now | bits } else { now & !bits }
}

/// Clicks go through the window to what is under it, or to the window. Posted to the main thread, never waited for.
pub fn click_through<R: Runtime>(window: &WebviewWindow<R>, through: bool) -> tauri::Result<()> {
    #[cfg(windows)]
    if !cfg!(debug_assertions) {
        let before = window;
        return before.set_ignore_cursor_events(through);
    }
    #[cfg(windows)]
    return post(window, Style::ClickThrough(through));
    #[cfg(not(windows))]
    window.set_ignore_cursor_events(through)
}

/// Whether a press in the window gives it the keyboard. It never takes it by this. Posted as [`click_through`].
pub fn keyboard_by_press<R: Runtime>(window: &WebviewWindow<R>, on: bool) -> tauri::Result<()> {
    #[cfg(windows)]
    if !cfg!(debug_assertions) {
        let before = window;
        return before.set_focusable(on);
    }
    #[cfg(windows)]
    return post(window, Style::KeyboardByPress(on));
    #[cfg(not(windows))]
    window.set_focusable(on)
}

#[cfg(windows)]
fn post<R: Runtime>(window: &WebviewWindow<R>, style: Style) -> tauri::Result<()> {
    let target = window.clone();
    window.run_on_main_thread(move || {
        let Ok(own) = target.hwnd() else { return };
        if !set(own.0 as isize, style) {
            crate::privacy::flag_lost(&target);
        }
    })
}

/// On the main thread: the change itself, and nothing when the window is so already. False when the window lost its
/// capture flag with it and Windows did not take it back.
#[cfg(windows)]
fn set(hwnd: isize, style: Style) -> bool {
    use windows::Win32::Foundation::HWND;
    use windows::Win32::UI::WindowsAndMessaging::{
        GWL_EXSTYLE, GetWindowLongPtrW, SWP_FRAMECHANGED, SWP_NOACTIVATE, SWP_NOMOVE, SWP_NOSIZE, SWP_NOZORDER, SetWindowLongPtrW, SetWindowPos,
    };
    let own = HWND(hwnd as *mut _);
    // SAFETY: it takes any handle and only reads.
    let now = unsafe { GetWindowLongPtrW(own, GWL_EXSTYLE) } as u32;
    let next = after(now, style);
    if next == now {
        return true;
    }
    crate::privacy::win::kept_through(&crate::privacy::win::System, hwnd, || {
        // SAFETY: EchoLedger's own window, on the thread that owns it. The second call neither moves, sizes, raises nor
        // activates it: it makes Windows read the new style.
        unsafe {
            SetWindowLongPtrW(own, GWL_EXSTYLE, next as isize);
            let _ = SetWindowPos(own, None, 0, 0, 0, 0, SWP_FRAMECHANGED | SWP_NOMOVE | SWP_NOSIZE | SWP_NOZORDER | SWP_NOACTIVATE);
        }
    })
}

#[cfg(test)]
mod tests {
    use super::*;

    /// A floating window as it is built: above the others, off the taskbar, never activated by a press.
    const BUILT: u32 = 0x8 | 0x80 | NO_ACTIVATE | 0x20_0000;

    #[test]
    fn a_change_touches_its_own_bits_only() {
        let through = after(BUILT, Style::ClickThrough(true));
        assert_eq!(through, BUILT | TRANSPARENT | LAYERED);
        assert_eq!(after(through, Style::ClickThrough(true)), through, "so already: nothing changes");
        assert_eq!(after(through, Style::ClickThrough(false)), BUILT);
        let typing = after(BUILT, Style::KeyboardByPress(true));
        assert_eq!(typing, BUILT & !NO_ACTIVATE);
        assert_eq!(after(typing, Style::KeyboardByPress(false)), BUILT);
        // One does not undo the other.
        assert_eq!(after(through, Style::KeyboardByPress(true)), through & !NO_ACTIVATE);
        assert_eq!(after(typing, Style::ClickThrough(true)), typing | TRANSPARENT | LAYERED);
    }

    /// The calls of the window library that would bring its own record of a floating window's visibility to the screen.
    #[test]
    fn no_floating_window_asks_the_library_for_a_style_on_windows() {
        fn sources(dir: &std::path::Path, files: &mut Vec<std::path::PathBuf>) {
            for entry in std::fs::read_dir(dir).unwrap() {
                let path = entry.unwrap().path();
                if path.is_dir() {
                    sources(&path, files);
                } else if path.extension().is_some_and(|e| e == "rs") {
                    files.push(path);
                }
            }
        }
        let mut files = Vec::new();
        sources(&std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("src"), &mut files);
        assert!(files.len() > 100, "{}", files.len());
        let elsewhere = "#[cfg(not(any(target_os = \"macos\", windows)))]";
        for file in files.iter().filter(|f| !f.ends_with("overlay/styles.rs")) {
            let text = std::fs::read_to_string(file).unwrap();
            let code = text.split("\n#[cfg(test)]\nmod tests").next().unwrap();
            let lines: Vec<&str> = code.lines().collect();
            // `set_focus` does nothing for a window the library counts as hidden: a floating window comes in front by
            // `keyboard` alone. The main window and recordings' own are the library's to show.
            let floats = file.components().any(|c| c.as_os_str() == "overlay") || file.ends_with("translate/mod.rs");
            let calls = [".set_ignore_cursor_events(", ".set_focusable(", ".set_always_on_top(", ".set_focus("];
            for (i, line) in lines.iter().enumerate() {
                for call in &calls[..if floats { 4 } else { 3 }] {
                    // The line itself, or the function it is in, is for a system that is neither.
                    let function = lines[..i].iter().rposition(|l| l.starts_with("fn ") || l.starts_with("pub")).unwrap_or(0);
                    let allowed = [i, function].iter().any(|at| *at > 0 && lines[at - 1].trim() == elsewhere);
                    assert!(!line.contains(call) || allowed, "{}:{} asks the library: {}", file.display(), i + 1, line.trim());
                }
            }
        }
        // Here only where it is not Windows.
        let own = include_str!("styles.rs");
        let own = &own[..own.find("#[cfg(test)]").unwrap()];
        for call in ["window.set_ignore_cursor_events(", "window.set_focusable("] {
            let at: Vec<usize> = own.match_indices(call).map(|(at, _)| at).collect();
            assert_eq!(at.len(), 1, "{call}");
            assert!(own[..at[0]].trim_end().ends_with("#[cfg(not(windows))]"), "{call}");
        }
        assert!(own.contains("kept_through("), "the capture flag is looked at with each change");
    }
}
