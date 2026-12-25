//! `answers tests/call.jsonl`: what the crate itself answers to that file, without the phone's layer. Kotlin's answers are
//! held against this, byte for byte (`build.sh --here` writes it beside the library, `KeeperLibraryTest` reads it).

use std::io::Write;

fn main() {
    let file = std::env::args().nth(1).expect("the file with the call");
    let text = std::fs::read_to_string(&file).expect("the call");
    let answers = madad_phone::call::answers_of(&text).join("");
    std::io::stdout().write_all(answers.as_bytes()).expect("somewhere to write");
}
