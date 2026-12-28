//! For the unit tests of the rules: a small call from a list of inputs, each with the moment it comes.

use serde_json::{Value, json};

use super::{Keeper, Now, Settings};
use crate::output::{Job, Out};

pub const START: u64 = 5_000_000;

pub struct Call {
    pub keeper: Keeper,
    /// What was sent, and what a web page gets of it.
    pub sent: Vec<Value>,
    pub web: Vec<String>,
    pub jobs: Vec<Job>,
    /// Where the recording stands, while it does.
    pub stands: Option<u64>,
}

impl Call {
    /// A live call of our Arabic user with an English side.
    pub fn new() -> Self {
        let state = json!({"contract": "1.3.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-22T11:00:00+03:00", "level": "needed",
            "sides": {"me": {"lang": "ar"}, "them": {"lang": "en"}}, "file_id": "p_1"});
        let state = serde_json::from_value(state).expect("a call.state");
        let (keeper, first) = Keeper::new("c_1", Now { steady_ms: START, rec_ms: 0 }, state, Settings { hear_all_of_me: true });
        let mut call = Call { keeper, sent: Vec::new(), web: Vec::new(), jobs: Vec::new(), stands: None };
        call.give(first);
        call
    }

    /// `at` ms after the start, and everything that was due before.
    pub fn put(&mut self, at: u64, name: &str, data: Value) {
        self.until(at);
        let input = serde_json::from_value(json!({"in": name, "data": data})).expect("an input");
        let out = self.keeper.take(self.now(at), input);
        self.give(out);
    }

    pub fn until(&mut self, at: u64) {
        while let Some(due) = self.keeper.next_ms().filter(|due| *due <= START + at) {
            let out = self.keeper.tick(self.now(due - START));
            self.give(out);
        }
    }

    fn now(&self, at: u64) -> Now {
        Now { steady_ms: START + at, rec_ms: self.stands.unwrap_or(at) }
    }

    fn give(&mut self, outs: Vec<Out>) {
        for out in outs {
            match out {
                Out::Send(message) => {
                    self.web.push(message.for_web().json.to_string());
                    self.sent.push(serde_json::from_str(&message.json).expect("a message"));
                }
                Out::Do(job) => self.jobs.push(job),
            }
        }
    }

    /// A finished line of the other side that both ears heard in the same way. Its number is its start.
    pub fn line(&mut self, start: u64, text: &str, facts: Value) {
        self.line_in("en", start, text, facts);
    }

    pub fn line_in(&mut self, lang: &str, start: u64, text: &str, facts: Value) {
        let end = start + 1_000;
        self.put(end + 100, "end", json!({"side": "them", "ear_line": start, "start_ms": start, "end_ms": end, "text": text, "lang": lang}));
        let id = self.newest("line.final")["line"]["id"].clone();
        let shown = json!({"text": text, "from": "ear1"});
        self.put(end + 900, "settled", json!({"line_id": id, "made_from": text, "shown": shown, "ears": 2, "ear2": {"ms": 900, "agrees": true}, "facts": facts}));
    }

    /// The data of the newest message of a type.
    pub fn newest(&self, kind: &str) -> &Value {
        &self.sent.iter().rev().find(|message| message["type"] == kind).unwrap_or_else(|| panic!("no {kind}"))["data"]
    }

    /// The line as the newest message about one has it.
    pub fn newest_line(&self) -> &Value {
        self.sent.iter().rev().map(|message| &message["data"]["line"]).find(|line| line.is_object()).expect("a line")
    }

    /// The types of all messages from number `seq` on.
    pub fn kinds(&self, seq: usize) -> Vec<&str> {
        self.sent[seq.min(self.sent.len())..].iter().filter_map(|message| message["type"].as_str()).collect()
    }
}
