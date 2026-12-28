//! A row of `data/promise_cases.json` or `data/rule_cases.json` as a call. Each row has lines that give a card, and nearly the
//! same lines that give none.
//!
//! A line is `[side, text, look]`. The look is what the small model answers: `"promise logo-payment"` is the act and the topic of
//! every value it was asked about, an object says more. A line without one must not be asked about, and one that has it must be.
#![allow(dead_code)]

use madad_checks::{Checks, Counts, Look, Out, Step};
use serde_json::{Value, json};

use crate::talk::{answer, call, give_pack, json as json_of, line, state};

/// What came out of some lines.
pub struct Heard {
    /// Everything, in its order.
    pub out: Vec<Value>,
    pub counts: Counts,
}

impl Heard {
    pub fn cards(&self, check: u8) -> Vec<&Value> {
        self.out.iter().filter_map(|out| out.get("card")).map(|card| &card["item"]).filter(|card| card["check"] == check).collect()
    }

    /// The ids of the cards that went away because they had their answer.
    pub fn answered(&self) -> Vec<&Value> {
        self.out.iter().filter_map(|out| out.get("gone")).filter(|gone| gone["reason"] == "answered").map(|gone| &gone["id"]).collect()
    }
}

/// The file with every topic, every promise and these rules of the two tables.
pub fn everything(rules: impl Fn(&str) -> bool) -> Value {
    let read = |table: &str| -> Value { serde_json::from_str(table).expect("valid JSON") };
    let (promises, prices) = (read(include_str!("../../data/promise_cases.json")), read(include_str!("../../data/rule_cases.json")));
    let mut file = prices["file"].clone();
    let topics = file["topics"].as_array_mut().expect("topics");
    for topic in promises["file"]["topics"].as_array().expect("topics") {
        if topics.iter().all(|known| known["id"] != topic["id"]) {
            topics.push(topic.clone());
        }
    }
    file["promises"] = promises["file"]["promises"].clone();
    let rules: Vec<&Value> = prices["rules"].as_array().expect("rules").iter().filter(|rule| rules(rule["id"].as_str().unwrap_or_default())).collect();
    file["private"] = json!({"rules": rules});
    file
}

/// A call with this pack open.
pub fn open(pack: &Value, wall: Option<&str>) -> Checks {
    let mut checks = Checks::new().with_extra_work();
    let mut call = call(pack["file_id"].as_str());
    if let Some(wall) = wall {
        call["wall"] = json!(wall);
    }
    state(&mut checks, &call, 0);
    give_pack(&mut checks, pack);
    checks
}

/// The answer of the first look for the line that is asked about.
pub fn look(question: &Value, says: &Value) -> Value {
    let text = says.as_str().unwrap_or_default();
    let (act, topic) = text.split_once(' ').unwrap_or((text, "none"));
    let field = |name: &str, or: &str| says.get(name).cloned().unwrap_or(json!(or));
    let act = field("act", act);
    let topic = field("topic", topic);
    let ids: Vec<&str> = question["facts"].as_array().into_iter().flatten().filter_map(|fact| fact["f"].as_str()).collect();
    let topic_of = |at: usize| says["topics"].get(at).and_then(Value::as_str).or(topic.as_str()).unwrap_or("none");
    let facts: Vec<(&str, &str)> = ids.iter().enumerate().map(|(at, f)| (*f, topic_of(at))).collect();
    let mut look = answer(act.as_str().expect("an act"), &facts);
    look["use"] = field("use", "now");
    look["includes"] = says.get("includes").cloned().unwrap_or(json!([]));
    look["open"] = says.get("open").cloned().unwrap_or(json!([]));
    for (at, fact) in look["facts"].as_array_mut().into_iter().flatten().enumerate() {
        fact["use"] = says["uses"].get(at).cloned().unwrap_or(field("fact_use", "now"));
        fact["is"] = says["are"].get(at).cloned().unwrap_or(field("is", "total"));
        if says["stance"].is_string() {
            fact["stance"] = says["stance"].clone();
        }
        fact["covers"] = says.get("covers").cloned().unwrap_or(json!([]));
    }
    look
}

/// One line of a row. The error says what is wrong with the row itself.
pub fn hear(checks: &mut Checks, at: usize, said: &Value) -> Result<Vec<Value>, String> {
    let (side, text) = (said[0].as_str().expect("a side"), said[1].as_str().expect("a text"));
    let (step, mut out) = checks.line(&line(&format!("{side}-{}", at + 1), 4_000 * at as u64, text));
    match (step, said.get(2)) {
        (Step::Quiet, None) => {}
        (Step::Look(id), Some(says)) if says == "late" => out.extend(checks.no_look(&id)),
        (Step::Look(id), Some(says)) => {
            let question: Value = serde_json::from_str(&checks.question(&id).expect("it waits").call()).expect("JSON");
            let lies = checks.counts().lies;
            out.extend(checks.look(&id, Look::new(look(&question["line"], says))));
            if checks.counts().lies > lies {
                return Err(format!("the answer does not fit the question about \"{text}\""));
            }
        }
        (Step::Quiet, Some(_)) => return Err(format!("nobody asks about \"{text}\"")),
        (Step::Look(_), None) => return Err(format!("\"{text}\" is asked about")),
    }
    Ok(sent(out))
}

pub fn all(pack: &Value, wall: Option<&str>, lines: &Value) -> Result<Heard, String> {
    let mut checks = open(pack, wall);
    let mut out = Vec::new();
    for (at, said) in lines.as_array().expect("lines").iter().enumerate() {
        out.extend(hear(&mut checks, at, said)?);
    }
    Ok(Heard { out, counts: checks.counts() })
}

fn sent(out: Vec<Out>) -> Vec<Value> {
    json_of(out)
}
