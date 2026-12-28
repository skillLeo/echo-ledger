//! What the tests of the facts share: the names of an invented call, and a fact in one short row.
#![allow(dead_code)]

use madad_core::names::{NameIn, NameList};
use madad_record::facts::{Ear2Words, HeardLine, finished};
use madad_record::input::{HeardWord, Settled};
use madad_record::output::SecondEar;
use madad_record::record::{Fact, Place, RangeEnd, Reading, Shown, Side, State};
use serde_json::Value;

pub fn names() -> NameList {
    let name = |id: &str, forms: &[&str]| NameIn { id: id.into(), kind: None, forms: forms.iter().map(|f| f.to_string()).collect() };
    NameList::new(&[
        name("khalid", &["Khalid Al Mansoori", "خالد المنصوري", "خالد المنصوری"]),
        name("walid", &["Walid", "وليد", "ولید"]),
        name("five", &["Five Star Trading", "فايف ستار للتجارة"]),
        name("sara", &["سارة", "Sara", "سارہ"]),
        name("olaya", &["العليا", "Olaya"]),
        name("falcon", &["Blue Falcon"]),
    ])
}

pub fn heard<'a>(text: &'a str, lang: &'a str) -> HeardLine<'a> {
    HeardLine { text, lang, start_ms: 10_000, end_ms: 14_000, words: &[] }
}

pub fn at(text: &str, [from, to]: Place) -> String {
    String::from_utf16(&text.encode_utf16().skip(from).take(to - from).collect::<Vec<_>>()).unwrap()
}

pub fn value(v: Option<&Value>) -> String {
    match v {
        None => "?".into(),
        Some(Value::Null) => "null".into(),
        Some(Value::String(s)) => s.replace(' ', "_"),
        Some(Value::Object(o)) if o.contains_key("min") => {
            let min = o["min"].as_u64().unwrap();
            format!("{}:{:02}{}", min / 60, min % 60, o.get("half").and_then(Value::as_str).unwrap_or(""))
        }
        Some(Value::Object(o)) => {
            ["day", "month", "year"].iter().filter_map(|k| o.get(*k)).map(|v| v.to_string().replace('"', "")).collect::<Vec<_>>().join(".")
        }
        Some(v) => v.to_string(),
    }
}

/// `amount 9000 riyal /month ~ low «9,000 ريال»`
pub fn row(fact: &Fact, shown: &str) -> String {
    let mut out = format!("{} {}", fact.kind, value(fact.value.as_ref()));
    if let Some(unit) = &fact.unit {
        out += &format!(" {unit}");
    }
    if let Some(per) = &fact.per {
        out += &format!(" /{per}");
    }
    if fact.soft {
        out += " ~";
    }
    if let Some(range) = &fact.range {
        out += if range.end == RangeEnd::Low { " low" } else { " high" };
    }
    if let Some(id) = &fact.name_id {
        out += &format!(" ={id}");
    }
    for also in &fact.also {
        out += &format!(" also {} {}", also.kind, value(Some(&also.value)));
    }
    if !fact.two_meanings.is_empty() {
        out += &format!(" ({})", fact.two_meanings.join("|"));
    }
    out + &format!(" «{}»", at(shown, fact.in_shown))
}

pub fn rows(facts: &[Fact], shown: &str) -> String {
    facts.iter().map(|f| row(f, shown)).collect::<Vec<_>>().join(" · ")
}

pub fn state(fact: &Fact) -> &'static str {
    match fact.state {
        State::Held => "held",
        State::Clear => "clear",
        State::Checking => "checking",
        State::Ask => "ask",
        _ => "other",
    }
}

pub fn reading(r: &Reading) -> String {
    let kind = r.kind.as_ref().map_or(String::new(), |k| format!("{k}:"));
    let unit = r.unit.as_ref().map_or(String::new(), |u| format!(" {u}"));
    format!("{kind}{}{unit}={}({})", value(r.value.as_ref()), r.text, r.ears)
}

/// `checking percent 15 «15%» [15=15%(1) 50=50%(1)]`
pub fn settled_row(fact: &Fact, shown: &str) -> String {
    let readings = fact.readings.iter().map(reading).collect::<Vec<_>>().join(" | ");
    let missing = if fact.missing.is_empty() { String::new() } else { format!(" -{}", fact.missing.join("-")) };
    format!("{} {}{missing} [{readings}]", state(fact), row(fact, shown))
}

/// Ear 1's words with these confidences, spread over the line.
pub fn words(text: &str, unsure: &[&str]) -> Vec<HeardWord> {
    let all: Vec<&str> = text.split_whitespace().collect();
    let step = 4000 / all.len().max(1) as u64;
    let one = |(k, w): (usize, &&str)| {
        let start_ms = 10_000 + k as u64 * step;
        HeardWord {
            text: w.to_string(),
            start_ms: Some(start_ms),
            end_ms: Some(start_ms + step),
            conf: Some(if unsure.contains(w) { 0.4 } else { 0.95 }),
        }
    };
    all.iter().enumerate().map(one).collect()
}

pub fn job(text: &str, lang: &str, words: Vec<HeardWord>, names: &NameList) -> SecondEar {
    let (_, facts) = finished(&HeardLine { words: &words, ..heard(text, lang) }, names);
    let id = |(k, f): (usize, Fact)| Fact { id: format!("them-1/f{}", k + 1), ..f };
    let mut facts: Vec<Fact> = facts.into_iter().enumerate().map(id).collect();
    for f in &mut facts {
        if let Some(range) = &mut f.range {
            range.with = format!("them-1/f{}", range.with[1..].parse::<usize>().unwrap() + 1);
        }
    }
    let (line_id, heard) = ("them-1".to_string(), text.to_string());
    SecondEar { line_id, side: Side::Them, start_ms: 10_000, end_ms: 14_000, lang: Some(lang.into()), heard, words, facts, ear1: None }
}

pub fn ear2(text: &str) -> Ear2Words {
    Ear2Words { text: text.into(), lang: None, words: Vec::new(), ms: 640 }
}

pub fn settled_text(s: &Settled) -> String {
    s.facts.iter().map(|f| settled_row(f, &s.shown.text)).collect::<Vec<_>>().join(" · ")
}

pub fn shown(text: &str) -> Shown {
    Shown { text: text.into(), from: madad_record::record::Ear::Ear1, names: false, corrected: false, stable: None }
}
