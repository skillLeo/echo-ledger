//! When two values are the same, and when a line still says a value. The comparison is the one of `madad-core`.

use madad_core::key_facts::{Fact as Core, same as core_same};
use madad_core::value::Value as Raw;
use madad_record::record::{Fact, State, Worth};
use serde_json::Value;

use crate::words::{Known, List, Said};

/// A value of the contract as the shared reader holds it. `None`: words, or something that cannot be compared.
fn core(kind: &str, value: &Value, unit: Option<&str>) -> Option<Core> {
    match kind {
        "amount" | "number" | "percent" | "duration" => {
            Some(Core::new(kind, value.as_f64()?, unit))
        }
        "time" => Some(Core::new(
            kind,
            value.get("min")?.as_f64()?,
            value.get("half").and_then(Value::as_str),
        )),
        "date" => {
            let mut words = value.get("day")?.as_u64()?.to_string();
            match value.get("month") {
                Some(Value::String(month)) => words.extend(["-", month]),
                Some(month) => words.extend(["-", &month.as_u64()?.to_string()]),
                None => {}
            }
            let year = value
                .get("year")
                .and_then(Value::as_i64)
                .map(|year| year.to_string());
            Some(Core::new(kind, words, year.as_deref()))
        }
        "month" => Some(Core::new(kind, value.as_u64()?.to_string(), None)),
        "text" => None,
        _ => Some(Core::new(kind, Raw::from(value.as_str()?), unit)),
    }
}

pub fn of_worth(worth: &Worth) -> Option<Core> {
    core(&worth.kind, worth.value.as_ref()?, worth.unit.as_deref())
}

fn of_fact(fact: &Fact) -> Option<Core> {
    core(&fact.kind, fact.value.as_ref()?, fact.unit.as_deref())
}

/// It has a value, or words in three languages. Everything else cannot stand in the deal.
pub fn is_whole(worth: &Worth) -> bool {
    if worth.kind == "text" {
        worth.names.is_some()
    } else {
        of_worth(worth).is_some()
    }
}

/// "Included", "not included", "separate price": a value that people say in many words. The whole name must mean it, so
/// "included for one year" is none of them. "Cancelled" is none either: "I don't want it" may be a no to the price.
pub fn class(worth: &Worth) -> Option<List> {
    let names = worth.names.as_ref().filter(|_| worth.kind == "text")?;
    let said = Said::new(&names.en, Some("en"));
    let is_it = |list: &List| {
        !said.hits(*list).is_empty()
            && Known::new(&said, &[*list, List::WithYes]).all(0..said.words.len())
    };
    [List::NotIncluded, List::OwnPrice, List::Included]
        .into_iter()
        .find(is_it)
}

/// `said` is what stands already. A value without a `per` is paid once: "5,000" may be short for the "5,000 a month" that
/// stands, but "5,000 a month" beside a "5,000" is another price.
pub fn same(stands: &Worth, said: &Worth) -> bool {
    match (of_worth(stands), of_worth(said)) {
        (Some(x), Some(y)) => core_same(&x, &y) && (said.per.is_none() || said.per == stands.per),
        (None, None) => match (class(stands), class(said)) {
            (None, None) => stands.names.is_some() && stands.names == said.names,
            (x, y) => x == y,
        },
        _ => false,
    }
}

fn number(fact: &Fact) -> Option<f64> {
    fact.value.as_ref()?.as_f64()
}

/// The line still says this value at this fact. The checks may have given a bare number its kind and a date its year.
pub fn stands(fact: &Fact, worth: &Worth) -> bool {
    if fact.state != State::Clear {
        return false;
    }
    let Some(wanted) = of_worth(worth) else {
        return worth.kind == "text";
    };
    if of_fact(fact).is_some_and(|said| core_same(&said, &wanted)) {
        return true;
    }
    match (worth.kind.as_str(), fact.kind.as_str()) {
        ("amount" | "percent" | "duration", "number") => number(fact) == wanted.value.num(),
        ("date", "weekday") => fact.value.as_ref().and_then(Value::as_str) == weekday(worth),
        ("date", "day") => fact.value.is_some(),
        _ => false,
    }
}

/// Our user read exactly this value aloud, and it was heard well.
pub fn is_read(fact: &Fact, worth: &Worth, others: &[Fact]) -> bool {
    fact.state == State::Clear && is_exact(fact, worth, others)
}

/// Exactly this value: nothing rough, no range, and with its "per month" or without one.
pub fn is_exact(fact: &Fact, worth: &Worth, others: &[Fact]) -> bool {
    let of = |fact: &Fact| fact.value.as_ref().and_then(Value::as_str).map(str::to_string);
    let has_per = |per: &String| {
        fact.per.as_ref() == Some(per)
            || others
                .iter()
                .any(|f| f.kind == "per" && of(f).as_ref() == Some(per))
    };
    // "5,000 a month", "per month it is 5,000": the first thing behind the price or in front of it says how often. In front it
    // may belong to the price that it touches: "500 a month, and the website is 5,000".
    let is_once = || {
        let beside = || others.iter().filter(|f| counts(&f.kind) || f.kind == "per");
        let behind = beside().filter(|f| f.in_shown[0] >= fact.in_shown[1]).min_by_key(|f| f.in_shown[0]);
        let before = beside().filter(|f| f.in_shown[1] <= fact.in_shown[0]).max_by_key(|f| f.in_shown[1]);
        // A day carries none: "from 14 January per month it is 5,000".
        let is_price = |f: &Fact| matches!(f.kind.as_str(), "amount" | "number");
        let is_of_other = |per: &Fact| {
            beside().any(|f| is_price(f) && f.in_shown[1] <= per.in_shown[0] && per.in_shown[0] - f.in_shown[1] <= 1)
        };
        fact.per.is_none()
            && behind.is_none_or(|f| f.kind != "per")
            && before.is_none_or(|f| f.kind != "per" || is_of_other(f))
    };
    let per = worth.per.as_ref().map_or_else(is_once, has_per);
    let exact = !fact.soft && fact.range.is_none() && fact.two_meanings.is_empty();
    exact
        && per
        && of_fact(fact)
            .zip(of_worth(worth))
            .is_some_and(|(said, wanted)| core_same(&said, &wanted))
}

/// The weekday of a full date.
pub fn weekday(worth: &Worth) -> Option<&'static str> {
    const DAYS: [&str; 7] = [
        "sunday",
        "monday",
        "tuesday",
        "wednesday",
        "thursday",
        "friday",
        "saturday",
    ];
    const SHIFT: [i64; 12] = [0, 3, 2, 5, 0, 3, 5, 1, 4, 6, 2, 4];
    let date = worth.value.as_ref().filter(|_| worth.kind == "date")?;
    let part = |name: &str| date.get(name).and_then(Value::as_i64);
    let (day, month, year) = (part("day")?, part("month")?, part("year")?);
    if !(1..=31).contains(&day) || !(1..=12).contains(&month) || !(1..=9999).contains(&year) {
        return None;
    }
    let y = if month < 3 { year - 1 } else { year };
    let sum = y + y / 4 - y / 100 + y / 400 + SHIFT[(month - 1) as usize] + day;
    DAYS.get(sum.rem_euclid(7) as usize).copied()
}

/// Kinds with a number or a day in them: one that was not read back is a new value.
pub fn counts(kind: &str) -> bool {
    matches!(
        kind,
        "amount" | "percent" | "number" | "duration" | "date" | "time" | "code"
    )
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    fn worth(value: Value) -> Worth {
        serde_json::from_value(value).expect("a value")
    }

    #[test]
    fn values_that_are_the_same() {
        let price = worth(json!({"kind": "amount", "value": 5000, "unit": "SAR"}));
        assert!(same(
            &price,
            &worth(json!({"kind": "amount", "value": 5000.0, "unit": "riyal"}))
        ));
        assert!(!same(
            &price,
            &worth(json!({"kind": "amount", "value": 5000, "unit": "dollar"}))
        ));
        assert!(!same(
            &price,
            &worth(json!({"kind": "percent", "value": 5000}))
        ));
        let apart =
            |en: &str| worth(json!({"kind": "text", "names": {"en": en, "ar": "a", "ur": "b"}}));
        assert!(same(&apart("Separate price"), &apart("Own price")));
        assert!(!same(&apart("Included"), &apart("Not included")));
        assert!(!same(&apart("Included"), &price));
    }

    #[test]
    fn weekdays() {
        let day = |d, m, y| {
            weekday(&worth(
                json!({"kind": "date", "value": {"day": d, "month": m, "year": y}}),
            ))
        };
        assert_eq!(day(14, 1, 2027), Some("thursday"));
        assert_eq!(day(29, 2, 2028), Some("tuesday"));
        assert_eq!(
            weekday(&worth(json!({"kind": "date", "value": {"day": 14}}))),
            None
        );
    }
}
