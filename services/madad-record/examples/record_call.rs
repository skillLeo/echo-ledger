//! Plays a call through the keeper and writes what comes out as a saved call:
//!
//! ```text
//! cargo run --example record_call -- in.jsonl out.jsonl
//! node tools/madad-pretend-call/cli.mjs check out.jsonl
//! ```
//!
//! `in.jsonl` is a saved call (its inputs are worked out from its messages), or a file of inputs with one in each row:
//!
//! ```text
//! {"call": "c_1", "state": {"contract": "1.5.0", "state": "live", ...}, "hear_all_of_me": true}
//! {"at_ms": 1200, "in": "words", "data": {"side": "them", "start_ms": 900, "fixed": [], "moving": ["Good"], "lang": "en"}}
//! ```
//!
//! The first row says how the call begins and may be missing. `at_ms` counts on through a pause. A row may also be
//! `{"at_ms", "text"}` (what the relay sent, readable or not), `{"at_ms", "sleep_ms"}` or `{"at_ms", "late_reader": {"lines": 200}}`.
//! With `--inputs` as a third word the inputs are written, not what comes out. Without `out.jsonl` it goes to the screen.

#[path = "../tests/support/mod.rs"]
mod support;

use std::io::Write;
use std::process::ExitCode;

use support::compare::compare;
use support::run::{AsWritten, facts_are_read, play};
use support::saved::{Saved, read_moves, write, write_moves};
use support::unplay::unplay;

fn main() -> ExitCode {
    match run(&std::env::args().skip(1).collect::<Vec<_>>()) {
        Ok(broken) => ExitCode::from(u8::from(broken)),
        Err(wrong) => {
            eprintln!("{wrong}");
            ExitCode::from(2)
        }
    }
}

/// Whether a rule was broken.
fn run(words: &[String]) -> Result<bool, String> {
    let (options, files): (Vec<&String>, Vec<&String>) = words.iter().partition(|word| word.starts_with("--"));
    let only_inputs = options.iter().any(|option| *option == "--inputs");
    let [from, rest @ ..] = &files[..] else { return Err("record_call in.jsonl [out.jsonl] [--inputs]".into()) };
    let text = std::fs::read_to_string(from).map_err(|wrong| format!("{from}: {wrong}"))?;
    let name = std::path::Path::new(from).file_stem().map_or("a call".into(), |name| name.to_string_lossy().into_owned());

    let saved = Saved::read(&text).ok();
    let (begin, moves, played) = match &saved {
        Some(saved) => {
            let mut script = unplay(saved);
            let played = play(&script.begin, &script.moves, &mut script.ids);
            (script.begin, script.moves, played)
        }
        None => {
            let (begin, moves) = read_moves(&text)?;
            let played = play(&begin, &moves, &mut AsWritten);
            (begin, moves, played)
        }
    };
    let (played, _) = played.judged();

    let out = if only_inputs { write_moves(&begin, if played.fed.is_empty() { &moves } else { &played.fed }) } else { write(&name, &played.sent) };
    match rest.first() {
        Some(to) => std::fs::write(to, out).map_err(|wrong| format!("{to}: {wrong}"))?,
        None => std::io::stdout().write_all(out.as_bytes()).map_err(|wrong| wrong.to_string())?,
    }

    // What is told here holds ids, states and counts, never the words of the call.
    eprintln!("{name}: {} inputs, {} messages, {} jobs", played.fed.len(), played.sent.len(), played.jobs.len());
    for broken in &played.broken {
        eprintln!("  broken: {broken}");
    }
    if let Some(saved) = &saved {
        for difference in compare(&saved.sent, &played.sent, facts_are_read()).list {
            eprintln!("  another one: {difference}");
        }
    }
    Ok(!played.broken.is_empty())
}
