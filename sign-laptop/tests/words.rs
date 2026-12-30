//! What a person reads. These sentences also stand in HOW_TO_SIGN.md and in the test on Windows.
mod common;

use std::path::Path;

use common::Key;
use sign_laptop::words;

#[test]
fn the_first_window_shows_what_will_be_signed() {
    let list = Key::new("").parsed();
    let start = words::start(&list);
    assert_eq!(start.main, format!("Code: {}", list.code_for_people()));
    assert_eq!(
        start.text,
        "Is this the same code as in the chat?\n\nVersion 9.9.9, three files:\n\
         EchoLedger_9.9.9_x64-setup.exe (Windows)\nEchoLedger.app.tar.gz (Mac, Apple chip)\nEchoLedger.app.tar.gz (Mac, Intel)"
    );
}

#[test]
fn the_last_window_says_where_the_text_is() {
    let good = words::done(true, Some("EchoLedger 9.9.9 signatures.txt"), None);
    assert_eq!(good.main, "Done. The three files are signed.");
    assert_eq!(
        good.text,
        "The text is copied. Send it to yourself, then paste it into the chat. It is no secret.\n\n\
         It is also on your desktop:\nEchoLedger 9.9.9 signatures.txt"
    );
    let bad = words::done(false, None, Some(Path::new("D:\\old\\a.key"))).text;
    assert!(bad.starts_with("Please copy the text from the window that opened"));
    assert!(bad.contains("did not let me write it to your desktop") && bad.ends_with("The key was in another place:\nD:\\old\\a.key"));
}
