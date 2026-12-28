//! A value of the call record as the shared comparison of `madad-core` holds it.

use std::cmp::Ordering;

use madad_core::key_facts::{Fact as Core, same as core_same};
use madad_core::value::{Value as Raw, tidy};
use madad_days::date::Date;
use madad_record::keeper::LEFT_AWAY;
use madad_record::record::{Fact, Names, Worth};
use serde_json::{Value, json};

use crate::known::Known;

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

/// Between a tenth and ten times as much. What is farther away is hardly about the same thing.
pub(crate) fn is_near(size: f64, number: f64) -> bool {
    (size / 10.0..=size * 10.0).contains(&number)
}

/// What a bare number stands for beside a price of this size, when it is far too small itself: between half and double of the price.
pub(crate) fn as_a_short_one(size: f64, number: f64) -> Option<f64> {
    LEFT_AWAY.iter().map(|by| number * by).find(|whole| !is_near(size, number) && (size / 2.0..=size * 2.0).contains(whole))
}

/// "Seventeen" and 17,000.
pub(crate) fn is_short_for(number: Option<&Value>, whole: &Worth) -> bool {
    number.and_then(Value::as_f64).zip(self::number(whole)).is_some_and(|(number, whole)| LEFT_AWAY.iter().any(|by| tidy(number * by) == whole))
}

/// Both are of one kind and of one money, and still too far apart to be about the same thing. Zero is meant as it is said.
pub(crate) fn is_out_of_reach(known: &Known, deal: &Worth, said: &Worth) -> bool {
    deal.kind == said.kind && number(said) != Some(0.0) && sizes(known, deal, said).is_some_and(|(deal, said)| !is_near(deal, said))
}

/// How `said` stands to `limit` (docs/MADAD_PACK.md, section 5): `Greater` when it is more, or later. `None`: nobody can compare
/// the two, because they are not of one kind, of one money or for the same time. What only the line knows (a range, "around", a
/// tax) is for the caller.
pub(crate) fn compare(known: &Known, limit: &Worth, said: &Worth) -> Option<Ordering> {
    if limit.kind != said.kind {
        return None;
    }
    match limit.kind.as_str() {
        "amount" | "percent" | "number" | "duration" => {
            let (a, b) = sizes(known, limit, said)?;
            // "So it's four thousand" for what costs five thousand a month, "four visits a week" for the "3" of the file: near enough to
            // be about the same thing. Money every month is another thing than money once.
            let says_one_time = said.per.is_none() || (limit.per.is_none() && limit.kind == "number");
            let is_same_time = limit.per == said.per || (says_one_time && a.min(b) * 2.0 > a.max(b));
            is_same_time.then(|| b.partial_cmp(&a)).flatten()
        }
        "date" | "month" if same(limit, said) => Some(Ordering::Equal),
        // Without a year nobody knows which of two days comes first.
        "date" => Some(day_of(said)?.cmp(&day_of(limit)?)),
        _ => None,
    }
}

/// How a value stands to the one before it.
#[derive(Clone, Copy, PartialEq, Eq)]
pub(crate) enum Stands {
    Less,
    Same,
    More,
    /// Another one, and nobody knows which of the two is more or later: 15 January and 25 January without a year, two months.
    Other,
}

/// `None`: nobody can compare the two (see `compare`).
pub(crate) fn stands(known: &Known, before: &Worth, now: &Worth) -> Option<Stands> {
    let has_month = |date: &Worth| date.kind == "month" || date.value.as_ref().is_some_and(|value| value.get("day").is_some() && value.get("month").is_some());
    match compare(known, before, now) {
        Some(Ordering::Less) => Some(Stands::Less),
        Some(Ordering::Equal) => Some(Stands::Same),
        Some(Ordering::Greater) => Some(Stands::More),
        None if matches!(before.kind.as_str(), "date" | "month") && before.kind == now.kind && has_month(before) && has_month(now) => Some(Stands::Other),
        None => None,
    }
}

/// How far two values are from each other. `None`: nobody can say it.
pub(crate) fn distance(known: &Known, a: &Worth, b: &Worth) -> Option<f64> {
    if a.kind != b.kind {
        return None;
    }
    if a.kind == "date" {
        let date = |worth: &Worth| day_of(worth).and_then(|[year, month, day]| Date::new(year.try_into().ok()?, month.try_into().ok()?, day.try_into().ok()?));
        return Some(f64::from(date(a)?.since(date(b)?).abs()));
    }
    sizes(known, a, b).map(|(a, b)| (a - b).abs())
}

/// Two prices of the same money and the same time together.
pub(crate) fn sum(a: &Worth, b: &Worth) -> Option<Worth> {
    let is_price = a.kind == "amount" && b.kind == "amount" && a.unit == b.unit && a.per == b.per;
    is_price.then_some(())?;
    Some(Worth { value: Some(plain(number(a)? + number(b)?)), ..a.clone() })
}

/// 1000, not 1000.0
pub(crate) fn plain(number: f64) -> Value {
    let number = tidy(number);
    if number.fract() == 0.0 && number >= 0.0 { Value::from(number as u64) } else { Value::from(number) }
}

/// Both numbers in one unit. `None`: there is none for both.
fn sizes(known: &Known, a: &Worth, b: &Worth) -> Option<(f64, f64)> {
    let (x, y) = (number(a)?, number(b)?);
    let (unit, other) = (a.unit.as_deref().map(|unit| known.money(unit)), b.unit.as_deref().map(|unit| known.money(unit)));
    if unit == other {
        return Some((x, y));
    }
    let (unit, other) = (unit?, other?);
    let (x, y) = (x * minutes(unit)?, y * minutes(other)?);
    // A month has no fixed length: four weeks are one month.
    let in_months = |unit: &str| matches!(unit, "month" | "year");
    let is_same = in_months(unit) != in_months(other) && (x - y).abs() < 0.12 * x.max(y);
    Some(if is_same { (x, x) } else { (x, y) })
}

/// How long a unit of time is. An instalment has no length.
fn minutes(unit: &str) -> Option<f64> {
    const DAY: f64 = 1_440.0;
    Some(match unit {
        "minute" => 1.0,
        "hour" => 60.0,
        "day" => DAY,
        "week" => 7.0 * DAY,
        "month" => 365.0 * DAY / 12.0,
        "year" => 365.0 * DAY,
        _ => return None,
    })
}

/// "monday" for a day whose year is known.
pub(crate) fn weekday_of(date: &Worth) -> Option<&'static str> {
    const NAMES: [&str; 7] = ["monday", "tuesday", "wednesday", "thursday", "friday", "saturday", "sunday"];
    let [year, month, day] = day_of(date).filter(|_| date.kind == "date")?;
    let date = Date::new(i32::try_from(year).ok()?, u32::try_from(month).ok()?, u32::try_from(day).ok()?)?;
    NAMES.get(date.weekday() as usize).copied()
}

/// Year, month and day, when all three are known as numbers.
fn day_of(date: &Worth) -> Option<[i64; 3]> {
    let part = |name: &str| date.value.as_ref()?.get(name)?.as_i64();
    Some([part("year")?, part("month")?, part("day")?])
}

/// So long a day without a year is still the one that has just been, and not the one of next year.
const JUST_BEEN_DAYS: i32 = 60;

/// A day without a year ("not after 27 January") as the one that comes next. Which one that is depends on today and never on the day that was
/// said: "20 August 2027" lies nearer to the January behind it. `None`: nobody knows what day it is.
pub(crate) fn with_the_next_year(limit: &Worth, today: Option<Date>) -> Option<Worth> {
    let part = |name: &str| limit.value.as_ref()?.get(name)?.as_i64();
    let ([Some(day), Some(month)], None) = ([part("day"), part("month")], part("year")) else { return Some(limit.clone()) };
    let (day_of_month, month_of_year) = (u32::try_from(day).ok()?, u32::try_from(month).ok()?);
    let from = today?.plus(-JUST_BEEN_DAYS);
    // The 29th of February is not in every year.
    let year = (from.year()..=from.year() + 8).find(|year| Date::new(*year, month_of_year, day_of_month).is_some_and(|date| date.since(from) >= 0))?;
    Some(Worth { value: Some(json!({"day": day, "month": month, "year": year})), ..limit.clone() })
}

/// Between two prices of the same money and the same time.
pub(crate) fn difference(a: &Worth, b: &Worth) -> Option<Worth> {
    let is_price = a.kind == "amount" && b.kind == "amount" && a.unit == b.unit && a.per == b.per;
    let between = (number(a)? - number(b)?).abs();
    (is_price && between > 0.0).then(|| Worth { value: Some(plain(between)), ..a.clone() })
}

/// What has no number: "Included".
fn words(en: &str, ar: &str, ur: &str) -> Worth {
    Worth { kind: "text".into(), value: None, unit: None, per: None, names: Some(Names { en: en.into(), ar: ar.into(), ur: ur.into() }) }
}

pub(crate) fn included() -> Worth {
    words("Included", "ضمن السعر", "قیمت میں شامل")
}

/// It has a price of its own, and nobody said which one.
pub(crate) fn separate() -> Worth {
    words("Separate price", "سعر منفصل", "الگ قیمت")
}

#[cfg(test)]
mod tests {
    use serde_json::json;

    use super::*;
    use crate::pack::Pack;

    fn worth(value: Value) -> Worth {
        serde_json::from_value(value).expect("a value")
    }

    #[test]
    fn how_a_value_stands_to_a_limit() {
        let mut known = Known::default();
        let pack = json!({"pack": "1.0", "version": 1, "file_id": "p_test", "kind": "client", "money": {"riyal": "SAR", "dollar": "USD"}, "topics": []});
        known.pack = Pack::read(&pack.to_string()).ok();
        let amount = |value: f64, unit: &str| worth(json!({"kind": "amount", "value": value, "unit": unit}));
        let monthly = |value: f64| worth(json!({"kind": "amount", "value": value, "unit": "SAR", "per": "month"}));
        let long = |value: f64, unit: &str| worth(json!({"kind": "duration", "value": value, "unit": unit}));
        let date = |value: Value| worth(json!({"kind": "date", "value": value}));
        let month = |value: u32| worth(json!({"kind": "month", "value": value}));
        let percent = |value: f64| worth(json!({"kind": "percent", "value": value}));
        let number = |value: f64| worth(json!({"kind": "number", "value": value}));
        let (less, equal, greater) = (Some(Ordering::Less), Some(Ordering::Equal), Some(Ordering::Greater));
        for (row, limit, said, stands) in [
            (1, amount(700.0, "SAR"), amount(900.0, "SAR"), greater),
            (2, amount(4500.0, "SAR"), amount(4000.0, "riyal"), less),
            (3, amount(4500.0, "riyal"), amount(4500.0, "SAR"), equal),
            (4, amount(4500.0, "SAR"), amount(900.0, "USD"), None),
            (5, amount(4500.0, "SAR"), amount(900.0, "dollar"), None),
            (6, amount(30.0, "SAR"), percent(30.0), None),
            (7, percent(30.0), percent(50.0), greater),
            (8, number(3.0), number(2.0), less),
            // For the same time, or near enough when only the limit says for which one.
            (9, monthly(500.0), monthly(400.0), less),
            (10, monthly(500.0), amount(400.0, "SAR"), less),
            (11, monthly(500.0), amount(250.0, "SAR"), None),
            (12, monthly(500.0), amount(5000.0, "SAR"), None),
            (13, amount(500.0, "SAR"), monthly(500.0), None),
            // A month has no fixed length, but two weeks are fourteen days.
            (14, long(1.0, "month"), long(4.0, "week"), equal),
            (15, long(1.0, "month"), long(30.0, "day"), equal),
            (16, long(1.0, "month"), long(6.0, "week"), greater),
            (17, long(2.0, "week"), long(14.0, "day"), equal),
            (18, long(2.0, "week"), long(13.0, "day"), less),
            (19, long(1.5, "hour"), long(90.0, "minute"), equal),
            (20, long(1.0, "year"), long(11.0, "month"), less),
            (21, long(3.0, "installment"), long(4.0, "installment"), greater),
            (22, long(3.0, "installment"), long(3.0, "month"), None),
            (23, date(json!({"day": 15, "month": 1, "year": 2027})), date(json!({"day": 20, "month": 12, "year": 2026})), less),
            (24, date(json!({"day": 15, "month": 1, "year": 2027})), date(json!({"day": 15, "month": 1})), equal),
            (25, date(json!({"day": 15, "month": 1})), date(json!({"day": 20, "month": 12})), None),
            (26, month(3), month(3), equal),
            (27, month(3), month(4), None),
            (28, amount(500.0, "SAR"), included(), None),
            (29, included(), included(), None),
        ] {
            assert!(compare(&known, &limit, &said) == stands, "row {row}");
        }
    }

    #[test]
    fn values_that_are_the_same() {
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
