//! The internet is away from 70 to 190 s of a call, in the middle of a sentence. What was said meanwhile is kept, and the new
//! stream of ear 1 gets it first, a little faster than people speak: so for minutes its words were said long before they
//! come. A line has to end where its last word ended and not where the recording stands when it comes.
//!
//! Measured on 27 December 2026 with the built app on macOS 15: a line of five seconds stood from 72.6 to 192.6 s, on both
//! sides, over 25 lines that were said after it.

use madad_record::{Keeper, Now, Out, Settings};
use serde_json::{Value, json};

const START: u64 = 5_000_000;
const AWAY: u64 = 70_000;
const BACK: u64 = 190_000;
/// The new stream begins with the sentence that the old one was in the middle of.
const AGAIN_FROM: u64 = 69_000;
const WORD_MS: u64 = 450;
/// The words of ear 1 end about where they were said. More than this is not the end of the last word.
const NEAR_MS: u64 = 2_000;

/// Every sentence with where it begins. With its words ear 1 says where the last one of them ended (`until_ms`). The first one is the one the outage came into.
const SAID: [(u64, &str); 4] = [
    (69_200, "We pay 4,500 dollars for the first machines in March and nothing before."),
    (76_000, "The second part comes later."),
    (79_500, "Let us talk about the workshop."),
    (84_000, "It is ready since last week."),
];

/// When the new stream has heard the kept sound up to `said`.
fn comes(said: u64) -> u64 {
    BACK + 400 + (said - AGAIN_FROM) * 4 / 5
}

struct Call {
    keeper: Keeper,
    sent: Vec<Value>,
}

impl Call {
    fn new() -> Self {
        let state = json!({"contract": "1.3.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-22T11:00:00+03:00", "level": "needed",
            "sides": {"me": {"lang": "en"}, "them": {"lang": "en"}}});
        let (keeper, first) = Keeper::new("c_1", Now { steady_ms: START, rec_ms: 0 }, serde_json::from_value(state).unwrap(), Settings { hear_all_of_me: true });
        let mut call = Self { keeper, sent: Vec::new() };
        call.give(first);
        call
    }

    fn give(&mut self, outs: Vec<Out>) {
        let sent = outs.into_iter().filter_map(|out| if let Out::Send(message) = out { Some(serde_json::from_str(&message.json).unwrap()) } else { None });
        self.sent.extend(sent);
    }

    fn until(&mut self, at: u64) {
        while let Some(due) = self.keeper.next_ms().filter(|due| *due <= START + at) {
            let out = self.keeper.tick(Now { steady_ms: due, rec_ms: due - START });
            self.give(out);
        }
    }

    fn put(&mut self, at: u64, name: &str, data: &Value) {
        self.until(at);
        let input = serde_json::from_value(json!({"in": name, "data": data})).unwrap();
        let out = self.keeper.take(Now { steady_ms: START + at, rec_ms: at }, input);
        self.give(out);
    }

    /// The lines of one side as the readers have them at the end, by their place in the call.
    fn lines(&self, side: &str) -> Vec<Value> {
        let mut all: Vec<Value> = Vec::new();
        for data in self.sent.iter().map(|message| &message["data"]) {
            if data["line_id"].is_string() && data["reason"].is_string() {
                all.retain(|line| line["id"] != data["line_id"]);
            }
            let line = &data["line"];
            if line["side"] != side {
                continue;
            }
            all.retain(|old| old["id"] != line["id"]);
            all.push(line.clone());
        }
        all.sort_by_key(|line| (line["start_ms"].as_u64(), line["n"].as_u64()));
        all
    }
}

/// The call of `sides`. `seen_at`: when the app found out that its stream was dead, at once or only as the internet came back.
fn call(sides: &[&str], seen_at: u64) -> Call {
    let mut inputs: Vec<(u64, String, Value)> = Vec::new();
    for (k, side) in sides.iter().enumerate() {
        // Both sides speak at the same time, one a moment after the other.
        let k = k as u64 * 30;
        let mut put = |at: u64, name: &str, data: Value| {
            let mut data = data;
            data["side"] = json!(side);
            inputs.push((at + k, name.to_string(), data));
        };
        put(68_700, "end", json!({"ear_line": 1, "start_ms": 66_000 + k, "end_ms": 68_300 + k, "text": "Good morning to you all.", "lang": "en"}));
        put(69_950, "words", json!({"ear_line": 2, "start_ms": SAID[0].0 + k, "until_ms": SAID[0].0 + WORD_MS + k, "fixed": ["We"], "lang": "en"}));
        put(seen_at, "break", json!({}));
        // Its words come again: what stood there of them goes.
        put(comes(SAID[0].0 + WORD_MS), "gone", json!({"ear_line": 2, "reason": "empty"}));
        for (n, (from, text)) in SAID.iter().enumerate() {
            let (n, words) = (n as u64 + 3, text.split(' ').collect::<Vec<_>>());
            for so_far in 1..=words.len() {
                let until = from + so_far as u64 * WORD_MS;
                put(comes(until), "words", json!({"ear_line": n, "start_ms": from + k, "until_ms": until + k, "fixed": words[..so_far], "lang": "en"}));
            }
            let to = from + words.len() as u64 * WORD_MS;
            put(comes(to + 500), "end", json!({"ear_line": n, "start_ms": from + k, "end_ms": to + k, "text": text, "lang": "en"}));
        }
    }
    // The first words of the new stream are there before the captions are said to be on again.
    inputs.push((seen_at + 1, "call".into(), json!({"captions": "reconnecting"})));
    inputs.push((comes(SAID[0].0 + 2 * WORD_MS) + 40, "call".into(), json!({"captions": "on"})));
    inputs.sort_by_key(|(at, ..)| *at);
    let mut call = Call::new();
    for (at, name, data) in &inputs {
        call.put(*at, name, data);
    }
    call.until(comes(SAID[3].0) + 30_000);
    call
}

fn ms(line: &Value, key: &str) -> u64 {
    line[key].as_u64().unwrap_or_else(|| panic!("a line without {key}: {line}"))
}

/// What is wrong with the places of the lines of one side.
fn wrong(lines: &[Value]) -> Vec<String> {
    let mut wrong = Vec::new();
    let place = |line: &Value| format!("{:?} from {} to {}", line["shown"]["text"].as_str().unwrap(), ms(line, "start_ms"), ms(line, "end_ms"));
    for line in lines {
        let most = line["shown"]["text"].as_str().unwrap().split(' ').count() as u64 * WORD_MS + NEAR_MS;
        if ms(line, "end_ms") - ms(line, "start_ms") > most {
            wrong.push(format!("{} is longer than {most} ms", place(line)));
        }
    }
    for pair in lines.windows(2) {
        if ms(&pair[1], "start_ms") + 500 < ms(&pair[0], "end_ms") {
            wrong.push(format!("{} stands inside {}", place(&pair[1]), place(&pair[0])));
        }
    }
    let read = lines.iter().map(|line| line["shown"]["text"].as_str().unwrap()).collect::<Vec<_>>().join(" ");
    let said = std::iter::once("Good morning to you all.").chain(SAID.iter().map(|(_, text)| *text)).collect::<Vec<_>>().join(" ");
    if read != said {
        wrong.push(format!("the call reads {read:?}"));
    }
    wrong
}

fn holds(sides: &[&str]) {
    let mut all = Vec::new();
    for (when, seen_at) in [("the app sees at once that it is away", AWAY + 3_000), ("the app sees it only as it comes back", BACK + 350)] {
        let call = call(sides, seen_at);
        for side in sides {
            all.extend(wrong(&call.lines(side)).into_iter().map(|what| format!("{when}, {side}: {what}")));
        }
    }
    assert!(all.is_empty(), "{all:#?}");
}

#[test]
fn a_line_of_the_other_side_ends_at_its_last_word_after_an_outage() {
    holds(&["them"]);
}

#[test]
fn a_line_of_our_user_ends_at_its_last_word_after_an_outage() {
    holds(&["me"]);
}

#[test]
fn the_lines_of_both_sides_end_at_their_last_words_after_an_outage() {
    holds(&["me", "them"]);
}

/// The number stands in the sentence the outage came into. One ear heard it: nobody may take it for sure.
#[test]
fn a_number_in_the_line_that_an_outage_came_into_never_looks_sure() {
    for seen_at in [AWAY + 3_000, BACK + 350] {
        let call = call(&["me", "them"], seen_at);
        for side in ["me", "them"] {
            let lines = call.lines(side);
            let with: Vec<&Value> = lines.iter().filter(|line| line["shown"]["text"].as_str().unwrap().contains("4,500")).collect();
            assert_eq!(with.len(), 1, "{side}: {lines:#?}");
            println!("{side}, seen at {seen_at}: cut {}, state {}, ears {}, facts {}", with[0]["cut"], with[0]["state"], with[0]["ears"], with[0]["facts"]);
            // Cut or whole: no second ear answers in this call.
            assert_eq!(with[0]["ears"], 1, "{side}: {}", with[0]);
            assert_ne!(with[0]["state"], "clear", "{side}: {}", with[0]);
            let facts = with[0]["facts"].as_array().unwrap();
            assert!(!facts.is_empty() && facts.iter().all(|fact| fact["state"] != "clear"), "{side}: {}", with[0]);
        }
    }
}
