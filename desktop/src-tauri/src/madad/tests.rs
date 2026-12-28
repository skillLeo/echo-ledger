//! The two commands, the switch and what the app says: what can be looked at without an app that runs. All words are
//! invented.

use std::path::Path;
use std::sync::atomic::AtomicBool;
use std::time::Duration;

use madad_record::input::{Break, Input};
use madad_record::record::Side;
use serde_json::{Value, json};
use tokio::sync::mpsc::unbounded_channel;

use super::door::{Next, queue};
use super::recorded::Place;
use super::*;
use crate::audio::sleep::Reading;

fn root() -> &'static Path {
    Path::new(env!("CARGO_MANIFEST_DIR"))
}

// ---- the commands

#[test]
fn their_voice_stays_off_until_it_is_on_again_or_the_recording_is_over() {
    let one = || Some("one".to_string());
    assert!(is_off(one(), one));
    assert!(!is_off(None, || unreachable!("nobody switched it off")), "the recording is not asked for each piece of sound");
    assert!(!is_off(one(), || None) && !is_off(one(), || Some("two".into())), "over, and the next one starts with both voices");
    // It is written with the press, and asked without the window's switch: a call goes on when that goes off.
    let code = include_str!("mod.rs");
    let body = |head: &str| {
        let from = &code[code.find(head).unwrap_or_else(|| panic!("{head}"))..];
        &from[..from.find("\n}\n").unwrap()]
    };
    let press = body("pub fn madad_voice(");
    assert!(press.find("calls.mute(side, off)").unwrap() < press.find("*theirs_off() = recording_now(").unwrap(), "{press}");
    assert!(!body("pub fn their_voice_off(").contains("runs()"));
}

#[test]
fn every_command_of_the_contract_goes_to_the_worker_as_it_came() {
    let mut count = 0;
    let samples = root().join("../../docs/madad-samples/commands");
    for file in std::fs::read_dir(samples).expect("the samples").flatten() {
        let name = file.path().display().to_string();
        let sent: Value =
            serde_json::from_str(&std::fs::read_to_string(file.path()).expect("a sample"))
                .expect("JSON");
        let command: UserCommand =
            serde_json::from_value(sent.clone()).unwrap_or_else(|e| panic!("{name}: {e}"));
        let Some(Order::Command(got)) = order_of(command) else {
            panic!("{name} is dropped");
        };
        let back = json!({"v": 1, "command": got.command, "command_id": got.command_id, "call": got.call, "data": got.data});
        assert_eq!(back, sent, "{name}");
        count += 1;
    }
    assert!(count >= 18, "{count} samples");
}

#[test]
fn a_command_of_another_version_is_dropped() {
    let command = |v: u32| -> UserCommand {
        serde_json::from_value(
            json!({"v": v, "command": "say.missed", "command_id": "k-1", "call": "c_1"}),
        )
        .expect("a command")
    };
    assert!(
        order_of(command(1)).is_some(),
        "without data it is whole too"
    );
    assert!(order_of(command(2)).is_none());
}

#[test]
fn a_window_gets_every_message_as_it_is_until_it_is_gone() {
    let (sends, got) = std::sync::mpsc::channel();
    let there = Arc::new(AtomicBool::new(true));
    let window = there.clone();
    let page = Page {
        window: Box::new(move || window.load(Ordering::SeqCst)),
        channel: Channel::new(move |body| {
            sends.send(body).expect("the test waits");
            Ok(())
        }),
    };
    let message = |seq: u64| {
        Message {
        seq,
        kind: "line.gone",
        json: format!(r#"{{"v":1,"seq":{seq},"type":"line.gone","call":"c_1","at_ms":7,"data":{{"id":"them-1"}}}}"#).into(),
    }
    };
    assert!(page.give(&message(1)) && page.give(&message(2)));
    there.store(false, Ordering::SeqCst);
    assert!(!page.is_there() && !page.give(&message(3)));
    let texts: Vec<String> = got
        .try_iter()
        .map(|body| match body {
            InvokeResponseBody::Json(text) => text,
            InvokeResponseBody::Raw(_) => panic!("a window reads JSON"),
        })
        .collect();
    assert_eq!(texts, [1, 2].map(|seq| message(seq).json.to_string()));
}

// ---- the switch

/// Every statement of the app's own code that begins in a line with `words`, with its file under src. Tests are left out: a
/// file `tests.rs`, and what stands behind a file's last `#[cfg(test)]`.
fn statements_with(words: &str) -> Vec<(String, String)> {
    fn read(folder: &Path, words: &str, found: &mut Vec<(String, String)>) {
        for entry in std::fs::read_dir(folder).expect("a folder").flatten() {
            let path = entry.path();
            if path.is_dir() {
                read(&path, words, found);
            } else if path.extension().is_some_and(|end| end == "rs")
                && entry.file_name() != "tests.rs"
            {
                let text = std::fs::read_to_string(&path).expect("a source");
                let code = text
                    .rsplit_once("#[cfg(test)]")
                    .map_or(text.as_str(), |(code, _)| code);
                let file = path.strip_prefix(root().join("src")).expect("under src");
                let file = file.display().to_string().replace('\\', "/");
                for (at, _) in code.match_indices(words) {
                    let start = code[..at].rfind('\n').map_or(0, |line| line + 1);
                    let end = code[at..].find(';').map_or(code.len(), |end| at + end);
                    let statement: Vec<&str> = code[start..end].split_whitespace().collect();
                    found.push((file.clone(), statement.join(" ")));
                }
            }
        }
    }
    let mut found = Vec::new();
    read(&root().join("src"), words, &mut found);
    found.sort();
    found
}

#[test]
fn nothing_starts_while_the_switch_is_off() {
    // The worker starts in one place, and that place is only asked together with the switch.
    let starts: Vec<String> = statements_with("desk::start(")
        .into_iter()
        .map(|(file, _)| file)
        .collect();
    assert_eq!(starts, ["madad/mod.rs"]);
    let mut asked = statements_with("follow_flag(");
    asked.retain(|(file, statement)| {
        (file == "madad/mod.rs" || statement.contains("madad::follow_flag("))
            && !statement.contains("fn follow_flag(")
    });
    let files: Vec<&str> = asked.iter().map(|(file, _)| file.as_str()).collect();
    // The made-up call of the test app asks as everybody does. Only its own beginning lets the worker start without the
    // switch, and that begins in one place, the call window's test, for which the app that people get has no word.
    assert_eq!(files, ["lib.rs", "madad/mod.rs", "smoke/stands.rs", "ui_flags.rs"]);
    let begins = |words: &str| {
        let mut files: Vec<String> = statements_with(words).into_iter().map(|(file, _)| file).collect();
        files.dedup();
        files
    };
    assert_eq!(begins("begin_made_up_call("), ["smoke.rs", "smoke/stands.rs"]);
    assert_eq!(begins("SINCE.get_or_init("), ["smoke/stands.rs"]);
    assert!(!crate::smoke::stands::made_up_call_runs());
    for (file, statement) in &asked {
        assert!(
            statement.contains(".is_on(") && statement.contains("FLAG)"),
            "{file}: {statement}"
        );
    }
    // Without it both commands find nobody, and wake nobody.
    let command =
        json!({"v": 1, "command": "say.missed", "command_id": "k-1", "call": "c_1", "data": {}});
    madad_command(serde_json::from_value(command).expect("a command"));
    assert!(runs().is_none());
}

// ---- what the app says

#[test]
fn how_the_captions_are_in_the_words_of_the_contract() {
    let all = [
        (Shown::Off, Captions::Off),
        (Shown::Connecting, Captions::On),
        (Shown::Starting, Captions::Reconnecting),
        (Shown::NoRoom, Captions::Reconnecting),
        (Shown::Live, Captions::On),
        (Shown::Reconnecting, Captions::Reconnecting),
        (Shown::Unavailable, Captions::Off),
    ];
    for (shown, said) in all {
        assert_eq!(captions(shown), said, "{shown:?}");
    }
}

#[test]
fn both_clocks_go_forward_and_the_time_of_day_has_its_offset() {
    let (first, wall) = (time(), wall());
    let then = time();
    assert!(then.steady_ms >= first.steady_ms && then.at >= first.at);
    assert!(
        chrono::DateTime::parse_from_rfc3339(&wall).is_ok(),
        "{wall}"
    );
}

/// How far a recording is, on the computer's clocks moved by hand: seconds awake, and seconds asleep.
#[test]
fn the_place_in_the_recording_stands_still_in_a_sleep_and_every_limit_runs_on() {
    let time = |awake: u64, asleep: u64| {
        Time::of(Reading {
            awake_ns: (1_000 + awake) * 1_000_000_000,
            asleep_ns: (500 + asleep) * 1_000_000_000,
        })
    };
    let recorded = |paused, elapsed_ms| Recorded {
        keeps_nothing: false,
        recording: "r1".into(),
        paused,
        elapsed_ms,
        captions: Captions::On,
        app: None,
        reads: "en".into(),
        speaks: None,
        with: None,
    };
    let begins = time(0, 0);
    let limit = |now: Time| now.steady_ms - begins.steady_ms;
    let mut place = Place::of(&recorded(false, 10_000), begins);
    let cases = [
        ("no sleep", time(5, 0), 15_000, 5_000),
        ("right after a sleep", time(5, 60), 15_000, 65_000),
        ("two sleeps", time(9, 3_660), 19_000, 3_669_000),
    ];
    for (what, now, ms, steady_ms) in cases {
        assert_eq!((place.ms(now), limit(now)), (ms, steady_ms), "{what}");
    }
    // It ends right after the second sleep, and stays there.
    place.stop(time(9, 3_660));
    assert_eq!(place.ms(time(20, 7_200)), 19_000);
    // A pause with a sleep in it.
    let place = Place::of(&recorded(true, 19_000), time(9, 3_660));
    assert_eq!(place.ms(time(12, 7_200)), 19_000);
}

#[tokio::test]
async fn ear_1_is_passed_on_in_its_order_for_as_long_as_both_are_there() {
    let told = |recording: &str| Told {
        recording: recording.into(),
        input: Input::Break(Break { side: Side::Them }),
    };
    let (door, orders) = queue();
    let (tells, heard) = unbounded_channel();
    for recording in ["r1", "r2", "r3"] {
        assert!(tells.send(told(recording)).is_ok());
    }
    drop(tells);
    // It ends with ear 1.
    pass_on(heard, door.clone(), |_| {}).await;
    for recording in ["r1", "r2", "r3"] {
        let Next::Order(Order::Heard(got)) = orders.next(Some(Duration::from_secs(5))) else {
            panic!("{recording} did not come");
        };
        assert_eq!(&*got.recording, recording);
    }
    // And with the worker, although ear 1 goes on.
    drop(orders);
    let (tells, heard) = unbounded_channel();
    assert!(tells.send(told("r4")).is_ok());
    let ends = tokio::time::timeout(Duration::from_secs(30), pass_on(heard, door, |_| {})).await;
    assert!(ends.is_ok());
}

#[test]
fn what_this_computer_hears_goes_to_the_worker_that_is_there_now() {
    let (before, forgotten) = queue();
    hears(&before, |_| {});
    // The switch went off and on again.
    let (door, orders) = queue();
    hears(&door, |_| {});
    let ear = ears()
        .start("r5", false)
        .ear(crate::audio::types::Channel::System, 1);
    ear.ended(true);
    let Next::Order(Order::Heard(told)) = orders.next(Some(Duration::from_secs(5))) else {
        panic!("nobody told the record");
    };
    assert_eq!(&*told.recording, "r5");
    assert!(matches!(&told.input, Input::Break(of) if of.side == Side::Them));
    assert!(matches!(
        forgotten.next(Some(Duration::ZERO)),
        Next::Nothing
    ));
    // Nobody else in the app takes ear 1 away from the record.
    let listens: Vec<String> = statements_with("ears().listen(")
        .into_iter()
        .map(|(file, _)| file)
        .collect();
    assert_eq!(listens, ["madad/mod.rs"]);
}
