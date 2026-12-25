//! The computer's clock jumps by an hour in the middle of a call. The app says the new time of day when the recording goes
//! on after a pause, and nothing else may change: the same call is kept twice, with the jump and without it, and both have
//! to be the same but for the time of day.

use madad_record::{Input, Keeper, Now, Out, Settings};
use serde_json::{Value, json};

const HOUR_MS: i64 = 3_600_000;
/// The steady clock when the call starts.
const START: u64 = 5_000_000;

struct Call {
    keeper: Keeper,
    sent: Vec<Value>,
    /// How long the recording stood still so far.
    stood: u64,
}

impl Call {
    fn new() -> Self {
        let state = json!({"contract": "1.3.0", "state": "live", "captions": "on", "checks": "on", "wall": wall(0, 0), "level": "needed",
            "sides": {"me": {"lang": "ar"}, "them": {"lang": "en"}}, "file_id": "p_1"});
        let state = serde_json::from_value(state).expect("a state of the call");
        let (keeper, first) = Keeper::new("c_1", Now { steady_ms: START, rec_ms: 0 }, state, Settings { hear_all_of_me: true });
        let mut call = Call { keeper, sent: Vec::new(), stood: 0 };
        call.keep(first);
        call
    }

    fn now(&self, steady: u64) -> Now {
        Now { steady_ms: START + steady, rec_ms: steady - self.stood }
    }

    /// `steady` ms after the start, with everything that was due before.
    fn put(&mut self, steady: u64, name: &str, data: Value) {
        while let Some(due) = self.keeper.next_ms().filter(|due| *due <= START + steady) {
            let out = self.keeper.tick(self.now(due - START));
            self.keep(out);
        }
        let input: Input = serde_json::from_value(json!({"in": name, "data": data})).expect("an input");
        let out = self.keeper.take(self.now(steady), input);
        self.keep(out);
    }

    fn keep(&mut self, outs: Vec<Out>) {
        self.sent.extend(outs.iter().filter_map(|out| match out {
            Out::Send(message) => Some(serde_json::from_str(&message.json).expect("a message")),
            Out::Do(_) => None,
        }));
    }

    /// A sentence with a price in it that both ears heard in the same way.
    fn line(&mut self, steady: u64, number: u64, price: u64) {
        let start = steady - self.stood;
        let text = format!("The price is {price} dirhams.");
        self.put(steady + 1_100, "end", json!({"side": "them", "ear_line": number, "start_ms": start, "end_ms": start + 1_000, "text": text, "lang": "en"}));
        let last = self.sent.iter().rev().find(|message| message["type"] == "line.final").expect("a finished line");
        let id = last["data"]["line"]["id"].clone();
        let at = [13, 13 + price.to_string().len()];
        let fact = json!({"id": format!("{}/f1", id.as_str().unwrap()), "kind": "price", "value": price, "unit": "AED", "state": "clear", "ears": 2, "tries": 0,
            "in_heard": at, "in_shown": at, "sound": [start + 400, start + 800], "readings": [{"value": price, "text": price.to_string(), "ears": 2}]});
        self.put(steady + 1_900, "settled", json!({"line_id": id, "made_from": text, "shown": {"text": text, "from": "ear1"}, "ears": 2,
            "ear2": {"ms": 800, "agrees": true}, "facts": [fact]}));
    }
}

/// The time of day `ms` after the call began at eleven, on a clock that was set `by` ms further.
fn wall(ms: i64, by: i64) -> String {
    let seconds = 11 * 3600 + (ms + by) / 1000;
    format!("2026-12-22T{:02}:{:02}:{:02}+03:00", seconds / 3600, seconds / 60 % 60, seconds % 60)
}

/// A call with a pause of ten seconds. The clock jumps by `by` before it.
fn play(by: i64) -> Call {
    let mut call = Call::new();
    call.line(5_000, 1, 9_000);
    call.line(20_000, 2, 8_500);
    call.put(60_000, "call", json!({"state": "paused", "wall": wall(60_000, by)}));
    // The recording stands still for ten seconds; the steady clock goes on.
    for steady in [62_000, 66_000] {
        call.stood = steady - 60_000;
        call.put(steady, "names", json!([]));
    }
    call.stood = 10_000;
    call.put(70_000, "call", json!({"state": "live", "wall": wall(70_000, by)}));
    call.line(80_000, 3, 7_000);
    call.line(200_000, 4, 6_000);
    call.put(230_000, "names", json!([]));
    call
}

/// Every message without its time of day, and those times in their order.
fn apart(sent: &[Value]) -> (Vec<String>, Vec<String>) {
    let mut walls = Vec::new();
    let rest = sent.iter().map(|message| {
        let mut message = message.clone();
        for place in ["/data/wall", "/data/call/wall"] {
            if let Some(wall) = message.pointer_mut(place) {
                walls.push(wall.as_str().unwrap_or_default().to_string());
                *wall = Value::Null;
            }
        }
        message.to_string()
    });
    (rest.collect(), walls)
}

#[test]
fn an_hour_on_the_computer_s_clock_changes_only_the_time_of_day() {
    let quiet = play(0);
    assert!(quiet.sent.iter().filter(|message| message["type"] == "line.settled").count() >= 4, "four settled lines are in the call");
    let mut problems = Vec::new();
    for by in [HOUR_MS, -HOUR_MS] {
        let jumped = play(by);
        let (rest, walls) = apart(&jumped.sent);
        let (wanted, _) = apart(&quiet.sent);
        for (n, (mine, other)) in rest.iter().zip(&wanted).enumerate() {
            if mine != other {
                problems.push(format!("message {} is another one after a jump of {} hour", n + 1, by / HOUR_MS));
            }
        }
        if rest.len() != wanted.len() {
            problems.push(format!("{} messages, not {}", rest.len(), wanted.len()));
        }
        let times = [wall(0, 0), wall(60_000, by), wall(70_000, by)];
        if walls != times {
            problems.push(format!("the time of day goes {walls:?}, not {times:?}"));
        }
        // The recording's own clock never goes back.
        let clocks: Vec<u64> = jumped.sent.iter().filter_map(|message| message["at_ms"].as_u64()).collect();
        if clocks.len() != jumped.sent.len() || clocks.windows(2).any(|two| two[1] < two[0]) {
            problems.push("the recording's clock went back".to_string());
        }
        // A late reader gets the time of day of this moment, counted from the last one.
        let late = jumped.keeper.catch_up(None, None);
        let first: Value = serde_json::from_str(&late[0].json).expect("a snapshot");
        if first.pointer("/data/call/wall") != Some(&json!(wall(230_000, by))) {
            problems.push(format!("a late reader is told {:?}, not {}", first.pointer("/data/call/wall"), wall(230_000, by)));
        }
    }
    println!("number: 2 jumps, {} messages each", quiet.sent.len());
    assert!(problems.is_empty(), "\nproblem: {}", problems.join("\nproblem: "));
}
