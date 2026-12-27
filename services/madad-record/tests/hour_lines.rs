//! What two real ears wrote in one invented call of an hour, read again with the rules of today: only words, no sound and no money. A fact
//! that nobody said may be sure only where it stands in `BOTH_HEARD_IT_WRONG`, and that list may only become shorter.

mod facts_help;

use facts_help::{ear2, heard, job, words};
use madad_core::names::{NameIn, NameList};
use madad_record::facts::{HeardLine, alone, finished, with_ear2};
use madad_record::record::{Fact, State};
use serde_json::{Value, json};

/// The line, and what stands there as sure though it was not said. Nobody can see these: both ears wrote the same.
const BOTH_HEARD_IT_WRONG: [(u64, &str); 2] = [(176, "code \"0209\""), (275, "number 50")];
const COUNTS: [&str; 7] = ["amount", "number", "percent", "duration", "time", "date", "code"];

fn data() -> Value {
    serde_json::from_str(include_str!("../data/hour_lines.json")).unwrap()
}

/// As the sheet writes a value: minutes of half a day, and "25-11" for a date.
fn plain(value: &Value) -> Value {
    match value {
        Value::Object(o) if o.contains_key("min") => json!(o["min"].as_u64().unwrap() % 720),
        Value::Object(o) if o.contains_key("month") => json!(format!("{}-{}", o["day"], o["month"])),
        other => other.clone(),
    }
}

fn not_said(row: &Value, facts: &[Fact]) -> Vec<String> {
    let mut said: Vec<(String, Value)> = Vec::new();
    for fact in row["said"].as_array().unwrap() {
        let value = if fact[0] == "time" { json!(fact[1].as_u64().unwrap() % 720) } else { fact[1].clone() };
        said.push((fact[0].as_str().unwrap().into(), value));
    }
    let mut wrong = Vec::new();
    for fact in facts.iter().filter(|f| f.state == State::Clear && COUNTS.contains(&f.kind.as_str())) {
        let value = fact.value.as_ref().map_or(Value::Null, plain);
        let is = |(kind, one): &(String, Value)| *kind == fact.kind && (*one == value || one.as_f64().is_some() && one.as_f64() == value.as_f64());
        match said.iter().position(is) {
            Some(i) => drop(said.remove(i)),
            None => wrong.push(format!("{} {value}", fact.kind)),
        }
    }
    wrong
}

fn is_red_or_grey(facts: &[Fact]) -> bool {
    facts.iter().any(|fact| fact.state != State::Clear)
}

/// Every line, with the one ear that wrote it and, where the second one wrote the same, with both.
fn every_line(mut see: impl FnMut(&Value, &[Fact], bool)) {
    let data = data();
    let name = |row: &Value| NameIn {
        id: row["id"].as_str().unwrap().into(),
        kind: row["kind"].as_str().map(Into::into),
        forms: row["forms"].as_array().unwrap().iter().map(|form| form.as_str().unwrap().into()).collect(),
    };
    let list: Vec<NameIn> = data["names"].as_array().unwrap().iter().map(name).collect();
    let names = NameList::new(&list);
    let lines = data["lines"].as_array().unwrap();
    assert_eq!(lines.len(), 719);
    for row in lines {
        let (text, lang) = (row["text"].as_str().unwrap(), row["lang"].as_str().unwrap());
        let words = words(text, &[]);
        let line = HeardLine { words: &words, ..heard(text, lang) };
        see(row, &alone(&line, finished(&line, &names).1), false);
        if row["both"] == true {
            see(row, &with_ear2(&job(text, lang, words.clone(), &names), &ear2(text), &names).facts, true);
        }
    }
}

#[test]
fn a_number_that_nobody_said_is_sure_only_where_both_ears_wrote_it() {
    let (mut one_ear, mut two_ears) = (Vec::new(), Vec::new());
    every_line(|row, facts, both| {
        let wrong = not_said(row, facts).into_iter().map(|fact| (row["n"].as_u64().unwrap(), fact));
        if both { two_ears.extend(wrong) } else { one_ear.extend(wrong) }
    });
    assert_eq!(one_ear, [], "sure with one ear");
    assert_eq!(two_ears, BOTH_HEARD_IT_WRONG.map(|(n, fact)| (n, fact.to_string())), "sure with two ears");
}

#[test]
fn a_not_that_was_said_is_on_the_line_or_the_line_is_not_sure() {
    let mut lost = Vec::new();
    every_line(|row, facts, both| {
        let said = row["said"].as_array().unwrap().iter().filter(|fact| fact[0] == "not").count();
        // The sheet calls the "No" that answers a "not" too; on the line it is an answer.
        let there = facts.iter().filter(|fact| fact.kind == "not" || fact.kind == "yesno" && fact.value == Some(json!("no"))).count();
        if both && said > there && !is_red_or_grey(facts) {
            lost.push(row["n"].as_u64().unwrap());
        }
    });
    assert_eq!(lost, Vec::<u64>::new());
}
