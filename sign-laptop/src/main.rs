//! One double-click: the code is compared, the key is found, three files are signed, the text for the chat is copied.
#![cfg_attr(windows, windows_subsystem = "windows")]

#[cfg(windows)]
mod windows;

#[cfg(windows)]
fn main() {
    windows::run();
}

#[cfg(not(windows))]
fn main() {
    eprintln!("This program is for Windows.");
}
