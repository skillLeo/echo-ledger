//! For the tests of a translation: a call in which only the other side speaks, and only one line, and the shared tables that are
//! played through it.
#![allow(dead_code, reason = "each test file uses its own part of it")]

use std::collections::HashMap;

use madad_core::names::{NameIn, NameList};
use madad_record::facts::{self, Ear2Words};
use madad_record::output::{SecondEar, Translate};
use madad_record::{Input, Job, Keeper, Now, Out, Settings};
use serde_json::{Value, json};

pub const START: u64 = 5_000_000;

/// A call in which only the other side speaks, and only one line.
pub struct Call {
    pub keeper: Keeper,
    pub names: NameList,
    pub sent: Vec<Value>,
    pub ear2: Option<SecondEar>,
    pub asked: Vec<Translate>,
    /// The words of the line, as ear 1 ended it.
    said: String,
}

impl Call {
    pub fn new(from: &str, to: &str, names: &[Vec<&str>]) -> Self {
        let state = json!({"contract": "1.3.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-22T11:00:00+03:00", "level": "needed",
            "sides": {"me": {"lang": to}, "them": {"lang": from}}, "file_id": "p_1"});
        let state = serde_json::from_value(state).expect("a call.state");
        let (keeper, first) = Keeper::new("c_1", Now { steady_ms: START, rec_ms: 0 }, state, Settings { hear_all_of_me: true });
        let row = |(n, forms): (usize, &Vec<&str>)| (format!("n{n}"), forms.iter().map(ToString::to_string).collect::<Vec<_>>());
        let rows: Vec<_> = names.iter().enumerate().map(row).collect();
        let list: Vec<NameIn> = rows.iter().map(|(id, forms)| NameIn { id: id.clone(), kind: Some("person".into()), forms: forms.clone() }).collect();
        let mut call = Call { keeper, names: NameList::new(&list), sent: Vec::new(), ear2: None, asked: Vec::new(), said: String::new() };
        call.give(first);
        call.put(0, "names", json!(rows.iter().map(|(id, forms)| json!({"id": id, "kind": "person", "forms": forms})).collect::<Vec<_>>()));
        call
    }

    pub fn put(&mut self, at: u64, name: &str, data: Value) {
        self.take(at, serde_json::from_value(json!({"in": name, "data": data})).expect("an input"));
    }

    /// `at` ms after the start, and everything that was due before.
    pub fn take(&mut self, at: u64, input: Input) {
        self.until(at);
        let out = self.keeper.take(Now { steady_ms: START + at, rec_ms: at }, input);
        self.give(out);
    }

    pub fn until(&mut self, at: u64) {
        let mut last = (0, 0);
        while let Some(due) = self.keeper.next_ms().filter(|due| *due <= START + at) {
            last = if last.0 == due { (due, last.1 + 1) } else { (due, 0) };
            assert!(last.1 < 100, "something is due at {} for ever: {}", due - START, self.now());
            let out = self.keeper.tick(Now { steady_ms: due, rec_ms: due - START });
            self.give(out);
        }
    }

    pub fn give(&mut self, outs: Vec<Out>) {
        for out in outs {
            match out {
                Out::Send(message) => self.sent.push(serde_json::from_str(&message.json).expect("a message")),
                Out::Do(Job::SecondEar(job)) => self.ear2 = Some(job),
                Out::Do(Job::Translate(job)) => self.asked.push(job),
                Out::Do(_) => {}
            }
        }
    }

    /// Ear 1's own live translation, while the line is spoken.
    pub fn live(&mut self, line: &str, live: Option<&str>) {
        let first: Vec<_> = line.split_whitespace().take(1).collect();
        let live = live.map(|live| json!({"fixed": live.split_whitespace().collect::<Vec<_>>()}));
        self.put(1_500, "words", json!({"side": "them", "ear_line": 1, "start_ms": 1_000, "fixed": first, "translation": live}));
    }

    /// The line ends 2 s after the start.
    pub fn end(&mut self, line: &str, from: &str) {
        self.end_with(line, from, None);
    }

    /// With ear 1's own translation of all of it, when that is there already.
    pub fn end_with(&mut self, line: &str, from: &str, own: Option<&str>) {
        let end = json!({"side": "them", "ear_line": 1, "start_ms": 1_000, "end_ms": 2_000, "text": line, "lang": from, "translation": own});
        self.said = line.to_string();
        self.put(2_100, "end", end);
    }

    /// A line of which ear 1 was sure of every word.
    pub fn end_sure(&mut self, line: &str, from: &str) {
        let words: Vec<&str> = line.split_whitespace().collect();
        let time = |n: usize| 1_000 + 1_000 * n as u64 / words.len() as u64;
        self.said = line.to_string();
        let words: Vec<Value> = words.iter().enumerate().map(|(n, word)| json!({"text": word, "start_ms": time(n), "end_ms": time(n + 1), "conf": 0.99})).collect();
        self.put(2_100, "end", json!({"side": "them", "ear_line": 1, "start_ms": 1_000, "end_ms": 2_000, "text": line, "lang": from, "words": words}));
    }

    /// Ear 1's own translation of all of it, when it comes later.
    pub fn own(&mut self, at: u64, text: &str) {
        let own = json!({"side": "them", "ear_line": 1, "made_from": self.said, "text": text});
        self.put(at, "own_translation", own);
    }

    /// Ear 2 heard these words.
    pub fn heard(&mut self, at: u64, words: &str) {
        let job = self.ear2.take().expect("the other side's lines go to ear 2");
        let heard = Ear2Words { text: words.to_string(), lang: job.lang.clone(), words: Vec::new(), ms: at - 2_000 };
        let settled = facts::with_ear2(&job, &heard, &self.names);
        self.take(at, Input::Settled(settled));
    }

    /// The answer to the newest job for these words.
    pub fn answer(&mut self, at: u64, made_from: &str, text: &str) {
        let again = self.asked.iter().rev().find(|job| job.text == made_from).is_some_and(|job| job.again);
        self.answer_of_try(at, made_from, text, Some(again));
    }

    /// `again`: whether it is the answer of the second try. `None`: from a relay that does not say it yet.
    pub fn answer_of_try(&mut self, at: u64, made_from: &str, text: &str, again: Option<bool>) {
        let mut data = json!({"line_id": "them-1", "made_from": made_from, "text": text});
        if let Some(again) = again {
            data["again"] = json!(again);
        }
        self.put(at, "translation", data);
    }

    /// The line in every message of this kind.
    pub fn lines(&self, kind: &str) -> impl DoubleEndedIterator<Item = &Value> {
        self.sent.iter().filter(move |message| message["type"] == kind).map(|message| &message["data"]["line"])
    }

    /// The line as the readers have it at the end.
    pub fn now(&self) -> &Value {
        self.sent.iter().rev().map(|message| &message["data"]["line"]).find(|line| line.is_object()).expect("a line")
    }
}

/// "Translation may be wrong" stands somewhere in it.
pub fn is_marked(line: &Value) -> bool {
    line["translation"]["doubt"].as_array().is_some_and(|doubts| !doubts.is_empty())
}

/// A line in one language for a reader of another one.
pub struct Row<'a> {
    pub from: &'a str,
    pub to: &'a str,
    pub line: &'a str,
    pub names: Vec<Vec<&'a str>>,
}

/// A row of a table: a line with a right or a wrong translation.
pub struct Case {
    row: Value,
    /// Somebody else's right translation of the same line.
    pub other: Option<String>,
}

impl Case {
    pub fn id(&self) -> &str {
        text(&self.row, "id")
    }

    pub fn of(&self) -> Row<'_> {
        let names = self.row["names"].as_array().into_iter().flatten().map(texts).collect();
        Row { from: text(&self.row, "lang"), to: text(&self.row, "to"), line: text(&self.row, "source"), names }
    }

    pub fn translation(&self) -> &str {
        text(&self.row, "translation")
    }

    pub fn is_right(&self) -> bool {
        self.row["doubts"].as_array().is_some_and(Vec::is_empty) && self.row["check"].is_null() && !self.only_asks()
    }

    /// A wrong one that only looks different: it asks a second engine, and what two engines say alike is believed.
    pub fn only_asks(&self) -> bool {
        self.row["asks"].is_string() && self.row["doubts"].as_array().is_some_and(Vec::is_empty)
    }
}

/// madad-core says of these three itself that it cannot see the mistake: two amounts in different money have changed places.
const NOBODY_SEES: [&str; 3] = ["T226", "T227", "T228"];

/// Those three, each with a right translation of the same line.
pub fn unseen(json: &str) -> Vec<(Case, String)> {
    let right = [
        "ڈیزائن کے لیے 5,000 ریال اور پرنٹنگ کے لیے 3,000 ڈالر",
        "The design is 5,000 riyals and the printing is 3,000 dollars",
        "2,000 dirhams in advance and the remaining 900 dollars",
    ];
    let rows = table(json, "cases").into_iter().filter(|row| NOBODY_SEES.contains(&text(row, "id")));
    let all: Vec<_> = rows.map(|row| Case { row, other: None }).zip(right.map(str::to_string)).collect();
    assert_eq!(all.len(), NOBODY_SEES.len());
    all
}

/// Every row of a table of translations whose mistake can be seen.
pub fn cases(json: &str) -> Vec<Case> {
    let rows = table(json, "cases").into_iter().filter(|row| !NOBODY_SEES.contains(&text(row, "id")));
    let mut all: Vec<Case> = rows.map(|row| Case { row, other: None }).collect();
    let mut right: HashMap<(String, String), Vec<String>> = HashMap::new();
    let key = |case: &Case| (text(&case.row, "source").to_string(), text(&case.row, "to").to_string());
    for case in all.iter().filter(|case| case.is_right()) {
        right.entry(key(case)).or_default().push(case.translation().to_string());
    }
    for case in &mut all {
        case.other = right.get(&key(case)).and_then(|all| all.iter().find(|one| **one != case.translation())).cloned();
    }
    all
}

/// Whether anybody could read this answer as a finished translation without a mark, at any moment.
pub fn came_through(call: &Call, answer: &str) -> bool {
    let is_it = |line: &Value| line["translation"]["state"] == "settled" && line["translation"]["text"] == answer && !is_marked(line);
    call.sent.iter().map(|message| &message["data"]["line"]).any(is_it)
}

/// The table is built into the test: on a phone there is no folder to read it from.
pub fn table(json: &str, rows: &str) -> Vec<Value> {
    let mut table: Value = serde_json::from_str(json).expect("the table");
    let Value::Array(rows) = table[rows].take() else { panic!("no {rows}") };
    rows
}

pub fn text<'a>(row: &'a Value, key: &str) -> &'a str {
    row[key].as_str().unwrap_or_else(|| panic!("{} has no {key}", row["id"]))
}

pub fn texts(value: &Value) -> Vec<&str> {
    value.as_array().into_iter().flatten().filter_map(Value::as_str).collect()
}
