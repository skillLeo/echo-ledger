//! The desktop's encoded picture, as a full `screen_help` message, is one the relay takes (plan V23-16/V23-17).
//!
//! The desktop writes `docs/v2/fixtures/screen-frame-desktop.json` from its real encoder; until it has, the relay's
//! placeholder (`tests/fixtures/screen-frame-placeholder.json`, a JPEG from the eval's pictures) stands in.

mod common;

use std::path::{Path, PathBuf};

use assist_relay::config::RelayConfig;
use assist_relay::protocol::ClientMessage;
use assist_relay::vision::image;
use common::*;
use serde_json::Value;

fn fixture() -> (PathBuf, Value) {
    let root = Path::new(env!("CARGO_MANIFEST_DIR"));
    let desktop = root.join("../../docs/v2/fixtures/screen-frame-desktop.json");
    let path = if desktop.exists() { desktop } else { root.join("tests/fixtures/screen-frame-placeholder.json") };
    let text = std::fs::read_to_string(&path).expect("the fixture");
    (path, serde_json::from_str(&text).expect("JSON"))
}

#[test]
fn the_desktop_s_screen_help_message_parses_and_its_picture_is_accepted() {
    let (path, message) = fixture();
    let config = RelayConfig::built_in();
    assert!(message.to_string().len() < config.limits.max_message_bytes, "{}", path.display());
    let parsed: ClientMessage = serde_json::from_value(message).expect("a screen_help message");
    parsed.validate(&config.limits).expect("valid sizes");
    let ClientMessage::ScreenHelp(request) = parsed else { panic!("not screen_help: {}", path.display()) };
    assert_eq!(request.trigger, assist_relay::vision::Trigger::Tap);
    let frame = image::decode(request.frame.as_ref().expect("a frame"), &config.screen_help).expect("an accepted picture");
    assert_eq!(frame.media_type, "image/jpeg");
    assert!(frame.width <= 1920, "1,280 px wide (Look closer 1,920)");
}

#[tokio::test(start_paused = true)]
async fn the_desktop_s_message_gets_an_answer() {
    let (_, message) = fixture();
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-cross"));
    assert_eq!(s.next().await["type"], "ready");
    s.send(message).await;
    let seen = s.until("suggestion_end").await;
    assert!(seen.iter().any(|m| m["type"] == "screen_answer"), "{seen:?}");
}
