//! Screen help's looks leave nothing on disk (plan V23-17): what one look sends is built in memory only. Alone in its
//! own test binary: it points the temp and data folders at empty ones for the whole process.

use std::path::{Path, PathBuf};

use desktop_lib::assist::protocol::ClientMessage;
use desktop_lib::assist::screen_help::{Looked, take_look};
use desktop_lib::screens::ocr::read_pixels_whole;
use desktop_lib::screens::platform::Target;

mod screen_fakes;
use screen_fakes::{System, window};

/// Every file under `dir`.
fn files_under(dir: &Path) -> Vec<PathBuf> {
    let mut out = Vec::new();
    let mut stack = vec![dir.to_path_buf()];
    while let Some(at) = stack.pop() {
        for entry in std::fs::read_dir(&at).into_iter().flatten().flatten() {
            let path = entry.path();
            if path.is_dir() { stack.push(path) } else { out.push(path) }
        }
    }
    out
}

#[test]
fn twenty_looks_leave_no_picture_anywhere() {
    let temp = tempfile::tempdir().unwrap();
    let data = tempfile::tempdir().unwrap();
    // Anything the pipeline wrote to the temp folder or the app's data folder would land in these two.
    unsafe {
        std::env::set_var(if cfg!(windows) { "TMP" } else { "TMPDIR" }, temp.path());
        std::env::set_var("TEMP", temp.path());
        for home in ["HOME", "APPDATA", "LOCALAPPDATA", "XDG_DATA_HOME"] {
            std::env::set_var(home, data.path());
        }
    }
    let window = window();
    for n in 0..20 {
        // Every look the way a press takes it (the fake window captured, its text read on this computer, checked,
        // encoded), Look closer every fifth time; one that asks first is sent anyway, as the person's Send anyway does.
        let looked = take_look(&System, Some((Target::Window(1), &window)), false, "What does this do?", &[], None, n % 5 == 4, &read_pixels_whole);
        let ready = match looked {
            Looked::Ready(ready) | Looked::AskFirst(_, ready) => ready,
            Looked::Refused(why) => panic!("{why}"),
        };
        assert!(ready.message.frame.is_some());
        let message = ClientMessage::ScreenHelp(Box::new(ready.message));
        assert!(message.frame(n + 1).len() < 2 * 1024 * 1024);
    }
    assert_eq!(files_under(temp.path()), Vec::<PathBuf>::new(), "nothing in the temp folder");
    assert_eq!(files_under(data.path()), Vec::<PathBuf>::new(), "nothing in the app's folder");
}
