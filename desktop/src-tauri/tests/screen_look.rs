//! Screen help's looks (plan V23-17): the desktop's real encoder writes the message the relay's cross-test reads
//! (`docs/v2/fixtures/screen-frame-desktop.json`). That nothing of a look is left on disk is in
//! `screen_look_leaves_nothing.rs`, alone in its binary (it points the temp and data folders elsewhere).

use std::path::Path;

use desktop_lib::assist::protocol::ClientMessage;
use desktop_lib::assist::screen_help::{self, encode, request};

mod screen_fakes;
use screen_fakes::{editor, window};

#[test]
fn the_desktop_s_screen_help_message_is_the_committed_fixture() {
    let frame = editor(1600, 1000);
    let encoded = encode(&frame, screen_help::MAX_IMAGE).unwrap();
    let message = ClientMessage::ScreenHelp(Box::new(request("What does this controller do?", Some(encoded), Some(&window()), None)));
    let value: serde_json::Value = serde_json::from_str(&message.frame(15)).unwrap();
    let written = serde_json::to_string_pretty(&value).unwrap() + "\n";
    let path = Path::new(env!("CARGO_MANIFEST_DIR")).join("../../docs/v2/fixtures/screen-frame-desktop.json");
    if std::env::var_os("UPDATE_FIXTURES").is_some() {
        std::fs::write(&path, &written).unwrap();
    }
    let committed = std::fs::read_to_string(&path).expect("docs/v2/fixtures/screen-frame-desktop.json (UPDATE_FIXTURES=1 writes it)");
    // Compared as what they say: in which order a build writes the fields depends on the features of its JSON library.
    let committed: serde_json::Value = serde_json::from_str(&committed).expect("the fixture is JSON");
    assert!(committed == value, "the encoder or the message changed: run with UPDATE_FIXTURES=1 and commit the file");
    assert_eq!(value["frame"]["media_type"], "image/jpeg");
    assert!(value["frame"]["width"].as_u64().is_some_and(|w| w <= 1280), "1,280 px wide at most");
    assert_eq!(value["trigger"], "tap");
}
