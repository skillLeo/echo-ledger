//! A call that is written down with its times, played through the app's own record into the running relay. `phone` says each line at
//! the moment it is given; here a line ended when the call says so, and the second ear may have heard something else.

use std::sync::Arc;
use std::time::Duration;

use futures_util::{SinkExt, StreamExt};
use madad_core::names::NameList;
use madad_record::facts::{self, Ear2Words};
use madad_record::output::{SecondEar, Translate};
use madad_record::way::{Next, Says, Way};
use madad_record::{Input, Job, Keeper, Now, Out, Settings};
use serde_json::{Value, json};
use tokio::io::DuplexStream;
use tokio::time::{Instant, timeout_at};
use tokio_tungstenite::WebSocketStream;
use tokio_tungstenite::tungstenite::Message;

use crate::checks::{World, with_file};
use crate::hearing::ticket;
use crate::phone::AT_LAST;

/// So often it is looked whether something is there that no message tells of.
const A_LOOK: Duration = Duration::from_millis(10);

#[derive(Debug, Clone, Copy)]
pub struct Said<'a> {
    pub side: &'a str,
    pub start_ms: u64,
    pub end_ms: u64,
    pub text: &'a str,
    pub lang: &'a str,
    /// In the language that our user reads.
    pub means: Option<&'a str>,
    /// What the second ear heard, when it heard something else.
    pub ear2: Option<&'a str>,
}

pub struct Call {
    socket: WebSocketStream<DuplexStream>,
    way: Way,
    keeper: Keeper,
    pub id: String,
    began: Instant,
    /// The recording is this much further than the test.
    ahead_ms: u64,
    /// What the windows got.
    pub windows: Vec<Value>,
    is_ready: bool,
    to_hear: Vec<SecondEar>,
    /// The call says what a line means, and no engine is asked.
    to_translate: Vec<Translate>,
}

impl Call {
    /// A call with this file, whose pack the relay has.
    pub async fn new(world: &World, user: usize, file_id: &str, sides: &Value) -> Call {
        let app = world.relay.open(&with_file(1, file_id, ticket(&user.to_string(), "12", &format!("c-{user}")))).await.expect("a place");
        let state = json!({"contract": "1.8.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-25T11:00:00+03:00", "level": "needed", "file_id": file_id, "sides": sides});
        let first = Now { steady_ms: 1_000_000, rec_ms: 0 };
        let (keeper, out) = Keeper::new(&app.call, first, serde_json::from_value(state).expect("a state"), Settings { hear_all_of_me: true });
        let way = Way::new(Arc::from(&*app.call), first.steady_ms);
        let mut call = Call { socket: app.socket, way, keeper, id: app.call, began: Instant::now(), ahead_ms: 0, windows: Vec::new(), is_ready: false, to_hear: Vec::new(), to_translate: Vec::new() };
        call.give(out).await;
        call.put("relay", json!("away")).await;
        assert!(call.until(AT_LAST, |call| call.is_ready).await, "the relay has no pack");
        call
    }

    fn now(&self) -> Now {
        let ms = self.test_ms() + self.ahead_ms;
        Now { steady_ms: 1_000_000 + ms, rec_ms: ms }
    }

    fn test_ms(&self) -> u64 {
        u64::try_from(self.began.elapsed().as_millis()).expect("a short test")
    }

    /// The recording is so far now. It never goes back.
    pub fn is_at(&mut self, rec_ms: u64) {
        self.ahead_ms = self.ahead_ms.max(rec_ms.saturating_sub(self.test_ms()));
    }

    /// What the record gives out goes to the windows and to the relay.
    async fn give(&mut self, out: Vec<Out>) {
        for out in out {
            match out {
                Out::Do(Job::SecondEar(job)) => {
                    self.to_hear.push(job);
                    continue;
                }
                Out::Do(Job::Translate(job)) => {
                    self.to_translate.push(job);
                    continue;
                }
                Out::Send(ref message) => self.windows.push(serde_json::from_str(&message.json).expect("JSON")),
                Out::Do(_) => {}
            }
            self.way.give(self.now(), &out);
        }
        while self.way.next(self.now().steady_ms) != Next::Nothing {
            let text = self.way.take().expect("a text");
            self.socket.send(Message::Text(text.into())).await.expect("sent");
        }
    }

    async fn take(&mut self, input: Input) {
        let out = self.keeper.take(self.now(), input);
        self.give(out).await;
    }

    pub async fn put(&mut self, name: &str, data: Value) {
        self.take(serde_json::from_value(json!({"in": name, "data": data})).expect("an input of the record")).await;
    }

    /// The line ends, the second ear answers, and it is translated.
    pub async fn hears(&mut self, said: &Said<'_>) {
        self.is_at(said.end_ms + 100);
        let words: Vec<Value> = said.text.split_whitespace().map(|word| json!({"text": word, "conf": 0.97})).collect();
        self.put("end", json!({"side": said.side, "ear_line": said.end_ms, "start_ms": said.start_ms, "end_ms": said.end_ms, "text": said.text, "words": words, "conf": 0.95, "lang": said.lang})).await;
        for job in std::mem::take(&mut self.to_hear) {
            let ear2 = Ear2Words { text: said.ear2.unwrap_or(&job.heard).to_owned(), lang: job.lang.clone(), words: Vec::new(), ms: 800 };
            self.put("settled", json!(facts::with_ear2(&job, &ear2, &NameList::new(&[])))).await;
        }
        // The record asks once more when a translation does not look right to it: the second engine says the same.
        for _ in 0..3 {
            for job in std::mem::take(&mut self.to_translate) {
                match said.means {
                    Some(means) => self.put("translation", json!({"line_id": job.line_id, "made_from": job.text, "text": means, "again": job.again})).await,
                    None => self.put("not_translated", json!({"line_id": job.line_id})).await,
                }
            }
        }
    }

    /// Lets the time go by until it `is_there`. `false`: it did not come.
    pub async fn until(&mut self, long: Duration, is_there: impl Fn(&Call) -> bool) -> bool {
        let end = Instant::now() + long;
        while !is_there(self) {
            let due = self.keeper.next_ms().map_or(end, |due| Instant::now() + Duration::from_millis(due.saturating_sub(self.now().steady_ms).max(1)));
            match timeout_at(due.min(end).min(Instant::now() + A_LOOK), self.socket.next()).await {
                Ok(Some(Ok(Message::Text(text)))) => self.heard(&text).await,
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

    async fn heard(&mut self, text: &str) {
        let said: Value = serde_json::from_str(text).expect("JSON");
        self.is_ready |= said["type"] == "pack" && said["state"] == "ready";
        let mut says = Vec::new();
        if said["type"] == "ready" {
            says.push(self.way.ready(self.now().steady_ms, text));
        }
        says.extend(self.way.heard(text));
        for says in says {
            match says {
                Says::Is(relay) => self.take(Input::Relay(relay)).await,
                Says::Result(json) => self.take(serde_json::from_str(&json).expect("the record knows every result")).await,
                Says::Whole => {}
            }
        }
    }
}
