//! The phone's layer says what the crate says: nothing more, nothing less, in the same order.

use madad_phone::call::{Call, INVENTED_START_MS, answers_of};
use madad_record::keeper::Now;
use serde_json::Value;

const CALL: &str = include_str!("call.jsonl");
const STATE: &str = r#"{"contract":"1.3.0","state":"live","captions":"on","checks":"on","wall":"2026-12-22T11:00:00+03:00","level":"needed","sides":{"me":{"lang":"ur"},"them":{"lang":"en"}}}"#;

fn at(ms: u64) -> Now {
    Now { steady_ms: INVENTED_START_MS + ms, rec_ms: ms }
}

fn play(call: &mut Call, step: &Value) -> String {
    let (now, text) = (at(step["at"].as_u64().expect("a time")), step["text"].as_str().expect("a text"));
    match step["from"].as_str().expect("from") {
        "open" => call.open("c_1", now, text, true),
        "app" => call.app(now, text),
        "relay" => call.relay(now, text),
        _ => call.tick(now),
    }
}

fn steps() -> Vec<Value> {
    CALL.lines().map(|line| serde_json::from_str(line).expect("a step")).collect()
}

fn messages(answer: &str) -> Vec<&str> {
    answer.lines().filter(|line| line.starts_with('m')).collect()
}

#[test]
fn every_answer_is_the_crates_own() {
    let own = answers_of(CALL);
    assert!((150..=400).contains(&own.len()), "{} steps", own.len());
    let mut call = Call::default();
    for (i, (step, own)) in steps().iter().zip(&own).enumerate() {
        assert_eq!(&play(&mut call, step), own, "step {i}");
    }
    // The file is worth something only when all of this is in it.
    let all = own.concat();
    for wanted in ["line.words", "line.final", "line.settled", "call.state", "\njsecond_ear", "\"ended\"", "سارة", "😀", "پندرہ"] {
        let found = match wanted.strip_prefix("\nj") {
            Some(job) => all.contains(&format!("\nj{{\"do\":\"{job}\"")),
            None => all.contains(wanted) || CALL.contains(wanted),
        };
        assert!(found, "nothing of {wanted}");
    }
}

#[test]
fn the_first_message_comes_with_the_opening_and_numbers_go_on() {
    let mut call = Call::default();
    let mut seq = 0;
    for step in steps() {
        for message in messages(&play(&mut call, &step)) {
            seq += 1;
            let mut parts = message[1..].splitn(3, ' ');
            assert_eq!(parts.next(), Some(seq.to_string().as_str()));
            let kind = parts.next().expect("a type");
            let json: Value = serde_json::from_str(parts.next().expect("a message")).expect("json");
            assert_eq!((json["seq"].as_u64(), json["type"].as_str()), (Some(seq), Some(kind)));
        }
        if step["from"] == "open" {
            assert_eq!(seq, 1, "call.state is message 1");
        }
    }
}

#[test]
fn a_screen_that_comes_late_gets_what_it_missed() {
    let mut call = Call::default();
    let mut sent = Vec::new();
    for step in steps().iter().take(100) {
        sent.extend(messages(&play(&mut call, step)).into_iter().map(str::to_string));
    }
    let missed = call.catch_up(Some(sent.len() as u64 - 2), None);
    assert_eq!(messages(&missed), sent[sent.len() - 3..].iter().map(String::as_str).collect::<Vec<_>>());
    assert!(messages(&call.catch_up(Some(sent.len() as u64 + 1), None)).is_empty(), "nothing is missing");
    for from in [None, Some(sent.len() as u64 + 2)] {
        let whole = call.catch_up(from, Some(2));
        assert!(whole.contains(" call.snapshot ") || whole.contains("snapshot"), "{from:?}: {}", &whole[..whole.len().min(200)]);
    }
}

#[test]
fn what_cannot_be_read_does_no_harm() {
    let mut call = Call::default();
    assert_eq!(call.tick(at(0)), "bno call is open\n");
    assert!(call.open("c_1", at(0), "{}", true).starts_with('b'));
    assert!(call.open("c_1", at(0), STATE, true).starts_with('n'));
    for rubbish in ["", "null", "{\"in\":\"words\"}", "{\"in\":\"nothing we know\",\"data\":{}}"] {
        assert_eq!(call.app(at(10), rubbish), "n-1\n");
        assert_eq!(call.relay(at(10), rubbish), "n-1\n");
    }
    assert!(call.counts().contains("messages: 1"), "{}", call.counts());
}

/// A clock that stood still for the app and jumped: everything that was due is done at once, in its order.
#[test]
fn after_a_long_sleep_everything_due_comes_at_once() {
    let mut call = Call::default();
    call.open("c_1", at(0), STATE, true);
    let words = r#"{"in":"words","data":{"side":"them","ear_line":1,"start_ms":100,"fixed":["I","can","pay"],"moving":["fifteen","percent"],"lang":"en"}}"#;
    let end = r#"{"in":"end","data":{"side":"them","ear_line":1,"start_ms":100,"end_ms":2000,"text":"I can pay fifteen percent first.","lang":"en"}}"#;
    call.app(at(500), words);
    let due: i64 = call.app(at(2_100), end).lines().next().expect("a line")[1..].parse().expect("a time");
    assert!(due > 0, "the line waits for its second ear");
    let woken = call.tick(Now { steady_ms: INVENTED_START_MS + 62_100, rec_ms: 2_100 });
    let kinds: Vec<_> = messages(&woken).iter().map(|line| line.split(' ').nth(1).expect("a type")).collect();
    assert!(kinds.contains(&"line.settled"), "{kinds:?}");
    assert!(woken.starts_with("n-1\n"), "{}", &woken[..20]);
}

#[cfg(feature = "trial")]
#[test]
fn a_fault_ends_the_record_and_nothing_else() {
    let mut call = Call::default();
    call.open("c_1", at(0), STATE, true);
    let broke = call.break_down("fifty percent on Sunday");
    assert!(broke.starts_with("bsrc/call.rs:"), "{broke}");
    assert_eq!(call.tick(at(10)), "bno call is open\n");
    let again = call.open("c_2", at(20), STATE, true);
    assert!(messages(&again)[0].starts_with("m1 call.state ") && again.contains("\"c_2\""), "{again}");
}
