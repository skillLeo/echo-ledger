//! A value as the shared rules hold it, and as the contract writes it.

use madad_core::key_facts::Fact as Core;
use madad_core::text::fold;
use madad_core::value::{Value as Raw, is_int, num_str, py_mod};
use serde_json::{Map, Value, json};

use super::ears;
use super::words::lists;
use crate::record::{Fact, Reading, Worth};

/// The kinds with one number in them.
pub(super) fn counts(kind: &str) -> bool {
    matches!(kind, "amount" | "number" | "percent" | "duration")
}

/// A number of the contract: whole ones without a point.
pub(super) fn number(v: f64) -> Option<Value> {
    if !v.is_finite() {
        return None;
    }
    Some(if is_int(v) && v.abs() < 9e15 { json!(v as i64) } else { json!(v) })
}

const DAYS: [&str; 8] = ["today", "tomorrow", "yesterday", "day after tomorrow", "kal", "parson", "next week", "next month"];
const WEEKDAYS: [&str; 7] = ["monday", "tuesday", "wednesday", "thursday", "friday", "saturday", "sunday"];
const PERIODS: [&str; 6] = ["hour", "day", "week", "month", "year", "piece"];
const PRAYERS: [&str; 5] = ["fajr", "dhuhr", "asr", "maghrib", "isha"];
const EVENTS: [&str; 7] = ["ramadan", "eid", "national day", "q1", "q2", "q3", "q4"];
const ANSWERS: [&str; 3] = ["yes", "no", "not yet"];

/// The value of the contract for what the shared reader found. `None`: heard, but not a value the contract knows.
pub(super) fn of_core(fact: &Core) -> Option<Value> {
    let one_of = |list: &[&str]| fact.value.as_str().filter(|v| list.contains(v)).map(|v| json!(v));
    match fact.kind.as_str() {
        "amount" | "number" | "percent" | "duration" => number(fact.value.num()?),
        "time" => time(fact.value.num()?, half(fact)),
        "date" => date(fact),
        "month" => fact.value.as_str()?.parse::<u8>().ok().filter(|m| (1..=12).contains(m)).map(|m| json!(m)),
        "weekday" => one_of(&WEEKDAYS),
        "day" => one_of(&DAYS),
        "per" => one_of(&PERIODS),
        "prayer" => one_of(&PRAYERS),
        "event" => one_of(&EVENTS),
        "yesno" => one_of(&ANSWERS),
        "not" => Some(json!("not")),
        "code" => Some(json!(fact.value.py_str())),
        _ => None,
    }
}

fn half(fact: &Core) -> Option<&str> {
    fact.unit.as_deref().filter(|u| matches!(*u, "am" | "pm"))
}

fn time(minutes: f64, half: Option<&str>) -> Option<Value> {
    let mut out = Map::new();
    out.insert("min".into(), number(py_mod(minutes, 720.0))?);
    if let Some(half) = half {
        out.insert("half".into(), json!(half));
    }
    Some(Value::Object(out))
}

fn date(fact: &Core) -> Option<Value> {
    let words = fact.value.py_str();
    let (day, month) = match words.split_once('-') {
        Some((day, month)) => (day, Some(month)),
        None => (words.as_str(), None),
    };
    let day = day.parse::<u8>().ok().filter(|d| (1..=31).contains(d))?;
    let mut out = Map::new();
    out.insert("day".into(), json!(day));
    match month {
        Some("ramadan") => _ = out.insert("month".into(), json!("ramadan")),
        Some(month) => _ = out.insert("month".into(), json!(month.parse::<u8>().ok().filter(|m| (1..=12).contains(m))?)),
        None => {}
    }
    if let Some(year) = fact.unit.as_deref().and_then(|y| y.parse::<i64>().ok()).or_else(|| year_in_digits(&fact.text)) {
        out.insert("year".into(), json!(year));
    }
    Some(Value::Object(out))
}

/// 15/1/2027 and 15/1/27
fn year_in_digits(words: &str) -> Option<i64> {
    let year = fold(words, "ar").split('/').nth(2)?.parse::<i64>().ok()?;
    match year {
        0..=99 => Some(2000 + year),
        1900..=2100 => Some(year),
        _ => None,
    }
}

/// The unit of the contract: a country's money only when the country was said. "$" and "Rs" do not say it.
pub(super) fn unit_of(fact: &Core) -> Option<String> {
    if !matches!(fact.kind.as_str(), "amount" | "duration" | "prayer" | "event") {
        return None;
    }
    let unit = fact.unit.as_deref().filter(|u| !u.is_empty())?;
    if let Some((_, plain)) = lists().plain_money.iter().find(|(code, _)| code == unit)
        && let Some((name, signs)) = plain.split_first()
        && madad_core::text::tokens(&fact.text, "ar").iter().any(|t| signs.contains(&t.word))
    {
        return Some(name.clone());
    }
    Some(unit.to_string())
}

pub(super) fn also_of(fact: &Core) -> Vec<crate::record::Also> {
    let mut out = Vec::new();
    for (kind, value) in &fact.also {
        let value = value.num().and_then(|v| if kind == "time" { time(v, None) } else { number(v) });
        if let Some(value) = value {
            out.push(crate::record::Also { kind: kind.clone(), value });
        }
    }
    out
}

/// A value of the contract as the shared rules hold it. `None` for a kind they do not compare.
pub(super) fn to_core(kind: &str, value: &Value, unit: Option<&str>) -> Option<Core> {
    let raw = match kind {
        "amount" | "number" | "percent" | "duration" => Raw::Num(value.as_f64()?),
        "time" => {
            let half = value.get("half").and_then(Value::as_str);
            return Some(Core::new(kind, value.get("min")?.as_f64()?, half));
        }
        "date" => {
            let day = value.get("day")?.as_f64()?;
            let year = value.get("year").and_then(Value::as_i64).map(|y| y.to_string());
            let words = match value.get("month") {
                Some(Value::String(month)) => format!("{}-{month}", num_str(day)),
                Some(month) => format!("{}-{}", num_str(day), num_str(month.as_f64()?)),
                None => num_str(day),
            };
            return Some(Core::new(kind, words, year.as_deref()));
        }
        "month" => Raw::Str(num_str(value.as_f64()?)),
        "weekday" | "day" | "per" | "prayer" | "event" | "code" | "not" => Raw::Str(value.as_str()?.to_string()),
        _ => return None,
    };
    Some(Core::new(kind, raw, unit))
}

/// The same letters, however they are written.
pub(super) fn alike(a: &str, b: &str) -> bool {
    let simple = |s: &str| -> Vec<String> { madad_core::text::tokens(s, "ar").into_iter().map(|t| t.word).collect() };
    a == b || simple(a) == simple(b)
}

/// Whether two readings, each with the kind it is of, say the same: 9,000 and SAR 9,000 do, 9,000 riyals and 9,000 dollars do not. "The 14th" and
/// "14 August" do not either: only one of them says the month. So it is with a year.
pub(super) fn same_reading(kind: &str, a: &Reading, b: &Reading) -> bool {
    let (a_kind, b_kind) = (a.kind.as_deref().unwrap_or(kind), b.kind.as_deref().unwrap_or(kind));
    let (Some(x), Some(y)) = (&a.value, &b.value) else {
        return a.value.is_none() && b.value.is_none() && alike(&a.text, &b.text);
    };
    same_value(a_kind, x, b_kind, y, || {
        let (a, b) = (to_core(a_kind, x, a.unit.as_deref()), to_core(b_kind, y, b.unit.as_deref()));
        matches!((a, b), (Some(a), Some(b)) if ears::same(&a, &b) && !ears::is_part_in_one(&a, &b))
    })
}

pub(super) fn has_month(date: &Reading) -> bool {
    date.value.as_ref().is_some_and(|value| value.get("month").is_some())
}

pub(super) fn has_year(date: &Reading) -> bool {
    date.value.as_ref().is_some_and(|value| value.get("year").is_some())
}

/// Whether one of the two is the day of the other one without its month.
pub(super) fn is_month_in_one(kind: &str, a: &Reading, b: &Reading) -> bool {
    both(kind, a, b).is_some_and(|(a, b)| ears::is_month_in_one(&a, &b))
}

/// Whether one of the two is the date of the other one without its year.
pub(super) fn is_year_in_one(kind: &str, a: &Reading, b: &Reading) -> bool {
    both(kind, a, b).is_some_and(|(a, b)| ears::is_year_in_one(&a, &b))
}

fn both(kind: &str, a: &Reading, b: &Reading) -> Option<(Core, Core)> {
    let core = |one: &Reading| to_core(one.kind.as_deref().unwrap_or(kind), one.value.as_ref()?, one.unit.as_deref());
    core(a).zip(core(b))
}

fn same_value(a_kind: &str, a: &Value, b_kind: &str, b: &Value, core: impl Fn() -> bool) -> bool {
    match (a.is_null(), b.is_null()) {
        (true, true) => true,
        (false, false) if matches!(a_kind, "yesno" | "word" | "name") || matches!(b_kind, "yesno" | "word" | "name") => {
            a_kind == b_kind && matches!((a.as_str(), b.as_str()), (Some(a), Some(b)) if alike(a, b))
        }
        (false, false) => core(),
        _ => false,
    }
}

/// See [`super::same`].
pub(super) fn same(a: &Fact, b: &Fact) -> bool {
    if a.kind == "name" && b.kind == "name" && a.name_id.is_some() && b.name_id.is_some() {
        return a.name_id == b.name_id && a.value.as_ref().is_some_and(Value::is_null) == b.value.as_ref().is_some_and(Value::is_null);
    }
    match (&a.value, &b.value) {
        (Some(x), Some(y)) => {
            same_value(&a.kind, x, &b.kind, y, || matches!((whole(a), whole(b)), (Some(a), Some(b)) if ears::same(&a, &b) && !ears::is_part_in_one(&a, &b)))
        }
        (None, None) => {
            let words = |f: &Fact| f.readings.first().map(|r| r.text.clone()).unwrap_or_default();
            a.kind == b.kind && alike(&words(a), &words(b))
        }
        _ => false,
    }
}

/// See [`super::same_worth`].
pub(super) fn same_worth(a: &Worth, b: &Worth) -> bool {
    let core = |worth: &Worth| to_core(&worth.kind, worth.value.as_ref()?, worth.unit.as_deref());
    matches!((core(a), core(b)), (Some(a), Some(b)) if ears::same(&a, &b))
}

/// A fact of the contract with everything the shared comparison looks at.
pub(super) fn whole(fact: &Fact) -> Option<Core> {
    let mut core = to_core(&fact.kind, fact.value.as_ref()?, fact.unit.as_deref())?;
    core.two_meanings.clone_from(&fact.two_meanings);
    for also in &fact.also {
        if let Some(other) = to_core(&also.kind, &also.value, None) {
            core.also.push((also.kind.clone(), other.value));
        }
    }
    Some(core)
}
