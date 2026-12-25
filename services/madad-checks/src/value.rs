//! A value of the call record as the shared comparison of `madad-core` holds it.

use madad_core::key_facts::{Fact as Core, same as core_same};
use madad_core::value::{Value as Raw, tidy};
use madad_record::record::{Fact, Names, Worth};
use serde_json::Value;

/// The kinds that hold a number of a deal. A time of day, a weekday or a phone number is none.
const NUMBERS: [&str; 6] = ["amount", "percent", "number", "duration", "date", "month"];

pub(crate) fn is_number(fact: &Fact) -> bool {
    NUMBERS.contains(&fact.kind.as_str())
}

/// "On Friday", "tomorrow", "after Eid": no value of a deal, but a day of something.
pub(crate) fn is_day(fact: &Fact) -> bool {
    matches!(fact.kind.as_str(), "weekday" | "day" | "event")
}

/// `None`: words, or something nobody can compare.
fn core(kind: &str, value: &Value, unit: Option<&str>) -> Option<Core> {
    match kind {
        "amount" | "number" | "percent" | "duration" => Some(Core::new(kind, value.as_f64()?, unit)),
        "date" => {
            let day = value.get("day")?.as_u64()?;
            let words = match value.get("month") {
                Some(Value::String(month)) => format!("{day}-{month}"),
                Some(month) => format!("{day}-{}", month.as_u64()?),
                None => day.to_string(),
            };
            let year = value.get("year").and_then(Value::as_i64).map(|year| year.to_string());
            Some(Core::new(kind, words, year.as_deref()))
        }
        "month" => Some(Core::new(kind, Raw::from(value.as_u64()?.to_string()), None)),
        _ => None,
    }
}

pub(crate) fn of(worth: &Worth) -> Option<Core> {
    core(&worth.kind, worth.value.as_ref()?, worth.unit.as_deref())
}

/// The shared comparison says that both are the same.
pub(crate) fn same(a: &Worth, b: &Worth) -> bool {
    a.kind == b.kind && of(a).zip(of(b)).is_some_and(|(a, b)| core_same(&a, &b))
}

pub(crate) fn number(worth: &Worth) -> Option<f64> {
    worth.value.as_ref()?.as_f64()
}

/// Between two prices of the same money and the same time.
pub(crate) fn difference(a: &Worth, b: &Worth) -> Option<Worth> {
    let is_price = a.kind == "amount" && b.kind == "amount" && a.unit == b.unit && a.per == b.per;
    let between = tidy((number(a)? - number(b)?).abs());
    // 1000, not 1000.0
    let value = if between.fract() == 0.0 { Value::from(between as u64) } else { Value::from(between) };
    (is_price && between > 0.0).then(|| Worth { value: Some(value), ..a.clone() })
}

/// What has no number: "Included".
fn words(en: &str, ar: &str, ur: &str) -> Worth {
    Worth { kind: "text".into(), value: None, unit: None, per: None, names: Some(Names { en: en.into(), ar: ar.into(), ur: ur.into() }) }
}

pub(crate) fn included() -> Worth {
    words("Included", "ضمن السعر", "قیمت میں شامل")
}

#[cfg(test)]
mod tests {
    use serde_json::json;

    use super::*;

    #[test]
    fn values_that_are_the_same() {
        let worth = |value: Value| -> Worth { serde_json::from_value(value).expect("a value") };
        let price = worth(json!({"kind": "amount", "value": 5000, "unit": "SAR"}));
        assert!(same(&price, &worth(json!({"kind": "amount", "value": 5000.0, "unit": "SAR"}))));
        assert!(!same(&price, &worth(json!({"kind": "amount", "value": 4000, "unit": "SAR"}))));
        assert!(!same(&price, &worth(json!({"kind": "amount", "value": 5000, "unit": "USD"}))));
        assert!(!same(&price, &worth(json!({"kind": "number", "value": 5000}))));
        assert!(!same(&price, &included()) && !same(&included(), &included()), "words are never compared");
        assert_eq!(serde_json::to_value(difference(&price, &worth(json!({"kind": "amount", "value": 4000.0, "unit": "SAR"})))).expect("a value"), json!({"kind": "amount", "value": 1000, "unit": "SAR"}));
        assert!(difference(&price, &price).is_none() && difference(&price, &worth(json!({"kind": "amount", "value": 4000, "unit": "SAR", "per": "month"}))).is_none());
        let day = |value: Value| worth(json!({"kind": "date", "value": value}));
        assert!(same(&day(json!({"day": 15, "month": 1})), &day(json!({"day": 15, "month": 1, "year": 2027}))));
        assert!(!same(&day(json!({"day": 15, "month": 1})), &day(json!({"day": 25, "month": 1}))));
    }
}
