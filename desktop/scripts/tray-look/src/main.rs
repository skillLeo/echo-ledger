//! One tray icon, made with the crate the app uses, and the MSIX check's own code asked about it in every state: shown,
//! behind the small arrow, made invisible, really removed, added late (branch ci/tray-2022 only, never merged).
use std::time::{Duration, Instant};

use tray_icon::{Icon, TrayIcon, TrayIconBuilder};
use windows::Win32::Foundation::{HWND, LPARAM, WPARAM};
use windows::Win32::UI::Shell::{NIM_DELETE, NIM_MODIFY, NOTIFYICONDATAW, NOTIFYICONIDENTIFIER, Shell_NotifyIconW};
use windows::Win32::UI::WindowsAndMessaging::{DispatchMessageW, GetDesktopWindow, MSG, PM_REMOVE, PeekMessageW, PostMessageW, RegisterWindowMessageW, TranslateMessage};
use windows::core::w;

include!("from_the_app.rs");

/// The answer as Windows gives it, S_OK and S_FALSE kept apart.
mod raw {
    use windows::Win32::Foundation::RECT;
    use windows::Win32::UI::Shell::NOTIFYICONIDENTIFIER;
    #[link(name = "shell32")]
    unsafe extern "system" {
        pub fn Shell_NotifyIconGetRect(icon: *const NOTIFYICONIDENTIFIER, place: *mut RECT) -> i32;
    }
}

fn pump() {
    let mut message = MSG::default();
    unsafe {
        while PeekMessageW(&mut message, None, 0, 0, PM_REMOVE).as_bool() {
            let _ = TranslateMessage(&message);
            DispatchMessageW(&message);
        }
    }
}

/// As the check's `tray` looks: the crate's `rect`, and without one the small arrow's place.
fn look(icon: &TrayIcon) -> Result<Option<TrayPlace>, String> {
    pump();
    Ok(match icon.rect() {
        Some(rect) => Some(TrayPlace::Shown { position: format!("{:?}", rect.position), size: format!("{:?}", rect.size) }),
        None => arrow_of(icon.window_handle() as isize),
    })
}

fn says(window: isize) -> String {
    let answers: Vec<String> = (1..=4u32)
        .map(|number| {
            let icon = NOTIFYICONIDENTIFIER { cbSize: std::mem::size_of::<NOTIFYICONIDENTIFIER>() as u32, hWnd: HWND(window as *mut _), uID: number, ..Default::default() };
            let mut place = windows::Win32::Foundation::RECT::default();
            let answer = unsafe { raw::Shell_NotifyIconGetRect(&icon, &mut place) };
            format!("{number}: 0x{answer:08X} ({}, {}) {}x{}", place.left, place.top, place.right - place.left, place.bottom - place.top)
        })
        .collect();
    answers.join("; ")
}

/// A call about the icon from outside the crate: which numbers Windows took it for.
fn call(window: isize, what: windows::Win32::UI::Shell::NOTIFY_ICON_MESSAGE) -> Vec<u32> {
    (1..=TRAY_NUMBERS)
        .filter(|number| {
            let data = NOTIFYICONDATAW { cbSize: std::mem::size_of::<NOTIFYICONDATAW>() as u32, hWnd: HWND(window as *mut _), uID: *number, ..Default::default() };
            unsafe { Shell_NotifyIconW(what, &data) }.as_bool()
        })
        .collect()
}

fn main() {
    let clock = Instant::now();
    let mut wrong = 0;
    let mut row = |what: &str, wait: Duration, icon: &TrayIcon, expected: Option<bool>| {
        let window = icon.window_handle() as isize;
        println!("[{:6.1}] {what}: Windows says {}", clock.elapsed().as_secs_f32(), says(window));
        let started = Instant::now();
        let row = tray_row(wait, || look(icon), taskbar_in_session);
        let right = expected.is_none_or(|passes| passes == row.is_ok());
        wrong += u32::from(!right);
        println!("[{:6.1}] {what}: the row after {:.1} s: {} {}{}", clock.elapsed().as_secs_f32(), started.elapsed().as_secs_f32(), if row.is_ok() { "pass" } else { "FAIL" }, row.unwrap_or_else(|e| e), if right { "" } else { "   <-- NOT AS EXPECTED" });
    };

    let picture = Icon::from_rgba([40, 90, 220, 255].repeat(32 * 32), 32, 32).expect("a picture");
    let icon = TrayIconBuilder::new().with_tooltip("Tray look").with_icon(picture).build().expect("a tray icon");
    let window = icon.window_handle() as isize;
    row("just added", TRAY_WAIT, &icon, Some(true));
    let started = Instant::now();
    while !matches!(look(&icon), Ok(Some(TrayPlace::BehindTheArrow { .. }))) && started.elapsed() < Duration::from_secs(120) {
        std::thread::sleep(Duration::from_millis(100));
    }
    println!("[{:6.1}] behind the small arrow: {}", clock.elapsed().as_secs_f32(), matches!(look(&icon), Ok(Some(TrayPlace::BehindTheArrow { .. }))));
    row("after waiting for the hidden part", TRAY_WAIT, &icon, Some(true));
    println!("[{:6.1}] a change of nothing (NIM_MODIFY) is taken for number {:?}", clock.elapsed().as_secs_f32(), call(window, NIM_MODIFY));

    // Made invisible by the program itself: a person sees none. What Windows says of it is only noted.
    let _ = icon.set_visible(false);
    row("made invisible", Duration::from_secs(2), &icon, None);
    println!("[{:6.1}] made invisible: a change of nothing is taken for number {:?}", clock.elapsed().as_secs_f32(), call(window, NIM_MODIFY));
    let _ = icon.set_visible(true);
    row("made visible again", TRAY_WAIT, &icon, Some(true));

    // Really missing: taken away behind the crate's back, as when Windows never took it.
    println!("[{:6.1}] removed (NIM_DELETE) for number {:?}", clock.elapsed().as_secs_f32(), call(window, NIM_DELETE));
    row("really missing", TRAY_WAIT, &icon, Some(false));
    println!("[{:6.1}] really missing: a change of nothing is taken for number {:?}", clock.elapsed().as_secs_f32(), call(window, NIM_MODIFY));

    // Added late: the taskbar says it was made (TaskbarCreated) 5 s into the wait, and the crate adds the icon again.
    std::thread::spawn(move || {
        std::thread::sleep(Duration::from_secs(5));
        unsafe {
            let made = RegisterWindowMessageW(w!("TaskbarCreated"));
            let _ = PostMessageW(Some(HWND(window as *mut _)), made, WPARAM(0), LPARAM(0));
        }
    });
    row("added late", TRAY_WAIT, &icon, Some(true));

    println!("[{:6.1}] an icon that was never added (the desktop's window): {:?}", clock.elapsed().as_secs_f32(), arrow_of(unsafe { GetDesktopWindow() }.0 as isize));
    println!("{wrong} not as expected");
    std::process::exit(wrong.min(1) as i32);
}
