//! Screen help's looks (plan V23-17): what one look sends is built in memory only, and the desktop's real encoder
//! writes the message the relay's cross-test reads (`docs/v2/fixtures/screen-frame-desktop.json`).

use std::path::{Path, PathBuf};

use desktop_lib::assist::protocol::ClientMessage;
use desktop_lib::assist::screen_help::{self, Kind, Looked, Picked, encode, request, take_look};
use desktop_lib::screens::ocr::read_picture_whole;
use desktop_lib::screens::platform::{Frame, Grab, ScreenSystem, Target, Wanted};
use desktop_lib::screens::privacy::HoldReason;

/// A made-up editor window: dark lines of "code" on a light page, the same every time.
fn editor(width: u32, height: u32) -> Frame {
    let mut bgra = Vec::with_capacity((width * height * 4) as usize);
    for y in 0..height {
        for x in 0..width {
            let gutter = x < width / 12;
            // A few short lines of "code" near the top: the picture stays small in the committed file.
            let line = y < 240 && (y / 20) % 2 == 0 && (x / 40) % 3 != 0 && x > width / 10 && x < width / 2;
            let [r, g, b] = if gutter { [40, 44, 52] } else if line { [33, 90, 170] } else { [250, 250, 248] };
            bgra.extend_from_slice(&[b, g, r, 255]);
        }
    }
    Frame { width, height, stride: width as usize * 4, bgra }
}

struct Window;
impl Grab for Window {
    fn target(&self) -> Target {
        Target::Window(1)
    }
    fn grab(&mut self) -> Result<Option<Frame>, String> {
        Ok(Some(editor(1600, 1000)))
    }
}
struct System;
impl ScreenSystem for System {
    fn supported(&self) -> bool {
        true
    }
    fn borderless(&self) -> bool {
        true
    }
    fn permission(&self) -> bool {
        true
    }
    fn request_permission(&self) -> bool {
        true
    }
    fn find_target(&self, _: &Wanted<'_>) -> Result<Target, HoldReason> {
        Ok(Target::Window(1))
    }
    fn open(&self, _: Target) -> Result<Box<dyn Grab>, String> {
        Ok(Box::new(Window))
    }
}

fn window() -> Picked {
    Picked { kind: Kind::Window, id: 1, title: "UserController.php - shop-admin - Visual Studio Code".into(), app: "Code".into() }
}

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
        let looked = take_look(&System, Some((Target::Window(1), &window)), false, "What does this do?", &[], None, n % 5 == 4, &read_picture_whole);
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

#[test]
fn the_desktop_s_screen_help_message_is_the_committed_fixture() {
    let frame = editor(1600, 1000);
    let encoded = encode(&frame, screen_help::MAX_IMAGE).unwrap();
    let message = ClientMessage::ScreenHelp(Box::new(request("What does this controller do?", Some(encoded), Some(&window()), &[], None)));
    let value: serde_json::Value = serde_json::from_str(&message.frame(15)).unwrap();
    let written = serde_json::to_string_pretty(&value).unwrap() + "\n";
    let path = Path::new(env!("CARGO_MANIFEST_DIR")).join("../../docs/v2/fixtures/screen-frame-desktop.json");
    if std::env::var_os("UPDATE_FIXTURES").is_some() {
        std::fs::write(&path, &written).unwrap();
    }
    let committed = std::fs::read_to_string(&path).expect("docs/v2/fixtures/screen-frame-desktop.json (UPDATE_FIXTURES=1 writes it)");
    assert_eq!(committed, written, "the encoder or the message changed: run with UPDATE_FIXTURES=1 and commit the file");
    assert_eq!(value["frame"]["media_type"], "image/jpeg");
    assert!(value["frame"]["width"].as_u64().is_some_and(|w| w <= 1280), "1,280 px wide at most");
    assert_eq!(value["trigger"], "tap");
}
