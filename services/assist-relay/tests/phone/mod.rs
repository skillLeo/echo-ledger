//! The recording app as a test needs it: its own record of the call (`madad-record`) and its own way to the relay. What counts is
//! what its windows get, not what the relay sends.
#![allow(dead_code, reason = "each test file uses its own part")]

use std::sync::Arc;
use std::time::Duration;

use futures_util::{SinkExt, StreamExt};
use madad_record::way::{Next, Says, Way};
use madad_record::{Input, Job, Keeper, Now, Out, Settings};
use serde_json::{Value, json};
use tokio::io::DuplexStream;
use tokio::time::{Instant, timeout_at};
use tokio_tungstenite::WebSocketStream;
use tokio_tungstenite::tungstenite::Message;

use crate::checks::{World, with_file};
use crate::hearing::ticket;

/// So often it is looked whether something is there that no message tells of.
const A_LOOK: Duration = Duration::from_millis(20);
/// However busy this machine is, by then it is there.
pub const AT_LAST: Duration = Duration::from_secs(30);

/// What our user reads, and what James speaks, who sits in this country.
pub fn sides(me: &str, them: &str, country: &str) -> Value {
    let tz = if country == "SA" { "Asia/Riyadh" } else { "Europe/London" };
    json!({"me": {"lang": me, "tz": "Asia/Riyadh", "country": "SA"}, "them": {"lang": them, "name": "James", "tz": tz, "country": country}})
}

pub struct Phone {
    socket: WebSocketStream<DuplexStream>,
    way: Way,
    keeper: Keeper,
    pub call: String,
    began: Instant,
    /// The recording is this much further than the test: a line of two seconds is said in none.
    ahead_ms: u64,
    /// What the windows got.
    pub windows: Vec<Value>,
    /// What the relay sent.
    pub relay: Vec<Value>,
    /// What the second ear is asked for.
    to_hear: Vec<Value>,
}

impl Phone {
    /// A call with this file, whose pack the relay has.
    pub async fn new(world: &World, user: usize, file_id: &str, sides: &Value) -> Phone {
        let app = world.relay.open(&with_file(1, file_id, ticket(&user.to_string(), "12", &format!("c-{user}")))).await.expect("a place");
        let state = json!({"contract": "1.8.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-25T11:00:00+03:00", "level": "needed", "file_id": file_id, "sides": sides});
        let first = Now { steady_ms: 1_000_000, rec_ms: 0 };
        let (keeper, out) = Keeper::new(&app.call, first, serde_json::from_value(state).expect("a state"), Settings { hear_all_of_me: true });
        let way = Way::new(Arc::from(&*app.call), first.steady_ms);
        let mut phone = Phone { socket: app.socket, way, keeper, call: app.call, began: Instant::now(), ahead_ms: 0, windows: Vec::new(), relay: Vec::new(), to_hear: Vec::new() };
        phone.give(out).await;
        phone.put("relay", json!("away")).await;
        assert!(phone.until(AT_LAST, |phone| phone.relay.iter().any(|said| said["type"] == "pack" && said["state"] == "ready")).await, "{:?}", phone.relay);
        phone
    }

    fn now(&self) -> Now {
        let ms = u64::try_from(self.began.elapsed().as_millis()).expect("a short test") + self.ahead_ms;
        Now { steady_ms: 1_000_000 + ms, rec_ms: ms }
    }

    /// What the record gives out goes to the windows and to the relay.
    async fn give(&mut self, out: Vec<Out>) {
        for out in out {
            match &out {
                // The second ear has a test of its own (`second_ear.rs`). Here it agrees with the first one.
                Out::Do(Job::SecondEar(job)) => {
                    self.to_hear.push(json!(job));
                    continue;
                }
                Out::Send(message) => self.windows.push(serde_json::from_str(&message.json).expect("JSON")),
                Out::Do(_) => {}
            }
            self.way.give(self.now(), &out);
        }
        while self.way.next(self.now().steady_ms) != Next::Nothing {
            let text = self.way.take().expect("a text");
            self.socket.send(Message::Text(text.into())).await.expect("sent");
        }
    }

    pub async fn put(&mut self, name: &str, data: Value) {
        let input: Input = serde_json::from_value(json!({"in": name, "data": data})).expect("an input of the record");
        let out = self.keeper.take(self.now(), input);
        self.give(out).await;
    }

    async fn tell(&mut self, says: Vec<Says>) {
        for says in says {
            let input = match says {
                Says::Is(relay) => Input::Relay(relay),
                Says::Result(json) => serde_json::from_str(&json).expect("the record knows every result"),
                Says::Whole => continue,
            };
            let out = self.keeper.take(self.now(), input);
            self.give(out).await;
        }
    }

    /// Lets the time go by until it `is_there`. `false`: it did not come.
    pub async fn until(&mut self, long: Duration, is_there: impl Fn(&Phone) -> bool) -> bool {
        let end = Instant::now() + long;
        while !is_there(self) {
            let due = self.keeper.next_ms().map_or(end, |due| Instant::now() + Duration::from_millis(due.saturating_sub(self.now().steady_ms).max(1)));
            match timeout_at(due.min(end).min(Instant::now() + A_LOOK), self.socket.next()).await {
                Ok(Some(Ok(Message::Text(text)))) => {
                    let said: Value = serde_json::from_str(&text).expect("JSON");
                    let mut says = Vec::new();
                    if said["type"] == "ready" {
                        says.push(self.way.ready(self.now().steady_ms, &text));
                    }
                    says.extend(self.way.heard(&text));
                    self.relay.push(said);
                    self.tell(says).await;
                }
                Ok(Some(Ok(_))) => {}
                Ok(over) => panic!("the connection is over: {over:?}"),
                Err(_) => {
                    let out = self.keeper.tick(self.now());
                    self.give(out).await;
                    if Instant::now() >= end {
                        return is_there(self);
                    }
                }
            }
        }
        true
    }

    /// A line of two seconds ends, and both ears heard the same.
    pub async fn line(&mut self, side: &str, text: &str, lang: &str) {
        let start_ms = self.now().rec_ms + 500;
        let end_ms = start_ms + 2_000;
        self.ahead_ms += 2_500;
        let words: Vec<Value> = text.split_whitespace().map(|word| json!({"text": word, "conf": 0.97})).collect();
        self.put("end", json!({"side": side, "ear_line": start_ms, "start_ms": start_ms, "end_ms": end_ms, "text": text, "words": words, "conf": 0.95, "lang": lang})).await;
        for job in std::mem::take(&mut self.to_hear) {
            let mut facts = job["facts"].clone();
            for fact in facts.as_array_mut().expect("facts") {
                (fact["state"], fact["ears"], fact["readings"][0]["ears"]) = (json!("clear"), json!(2), json!(2));
            }
            self.put("settled", json!({"line_id": job["line_id"], "made_from": job["heard"], "shown": {"text": job["heard"], "from": "ear1"}, "ears": 2, "facts": facts})).await;
        }
    }

    /// The sentences that a window has shown.
    pub fn says(&self) -> Vec<&Value> {
        self.windows.iter().filter(|message| message["type"] == "say.text").map(|message| &message["data"]).collect()
    }
}

// ---- what may not be seen

/// The text with plain digits and nothing between them.
pub fn digits(text: &str) -> String {
    let plain = |c: char| match c {
        '٠'..='٩' => char::from_digit(u32::from(c) - 0x660, 10),
        '۰'..='۹' => char::from_digit(u32::from(c) - 0x6F0, 10),
        ',' | '.' | '٬' | '،' | '\u{a0}' | '\u{202f}' => None,
        c => Some(c),
    };
    text.chars().filter_map(plain).collect()
}

/// Whether our user's own number stands in it. Times and counts are no texts.
pub fn tells(value: &Value, own: u32) -> bool {
    match value {
        Value::String(text) => digits(text).contains(&own.to_string()),
        Value::Array(all) => all.iter().any(|value| tells(value, own)),
        Value::Object(fields) => fields.iter().any(|(name, value)| if name == "value" && value.is_number() { *value == json!(own) } else { tells(value, own) }),
        _ => false,
    }
}

pub fn is_private_card(message: &Value) -> bool {
    [&message["data"]["card"], &message["data"]["item"]].iter().any(|card| card["check"].is_number() && card["private"] == true)
}
