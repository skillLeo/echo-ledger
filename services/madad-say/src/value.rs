//! A value as the check compares it, however it was written: "5,000 riyals", خمسة آلاف ريال and SAR 5000 are one value.

use madad_core::key_facts::Fact;
use serde_json::Value as J;

use crate::date::{Day, WEEKDAYS};
use crate::input::Worth;
use crate::table::sentences;

#[derive(Clone, Copy, PartialEq, Eq)]
pub(crate) enum Kind {
    Amount,
    Percent,
    Number,
    Length,
}

/// Ramadan stands where the number of a month stands.
const RAMADAN: u32 = 99;

#[derive(Clone, PartialEq)]
pub(crate) enum What {
    Count { kind: Kind, n: f64, unit: String },
    Date { d: u32, m: Option<u32>, y: Option<i32>, weekday: Option<usize> },
    Weekday(usize),
    Month(u32),
    /// Days from today.
    Rel(i64),
    /// Minutes after 12 o'clock.
    Clock { min: u32, pm: Option<bool> },
    /// After Maghrib, before Eid.
    Near { what: String, side: Option<String> },
    /// A word for time that names no day: "next week", کل
    Vague(String),
    Code(String),
}

pub(crate) enum Fit {
    No,
    /// The same number with another unit.
    Nearly,
    Yes,
}

impl What {
    pub fn day(day: Day) -> What {
        What::Date { d: day.d, m: Some(day.m), y: Some(day.y), weekday: Some(day.weekday()) }
    }

    pub fn clock(minutes: u32) -> What {
        What::Clock { min: minutes % 720, pm: Some(minutes >= 720) }
    }

    /// The whole day, when all of it is known.
    pub fn whole(&self) -> Option<Day> {
        match self {
            What::Date { d, m: Some(m), y: Some(y), .. } => Day::new(*y, *m, *d),
            _ => None,
        }
    }

    /// The day of the week of a date: worked out from the whole date, otherwise as it was said.
    fn weekday(&self) -> Option<usize> {
        match self {
            What::Date { weekday, .. } => self.whole().map(Day::weekday).or(*weekday),
            _ => None,
        }
    }

    pub fn is_day(&self) -> bool {
        matches!(self, What::Date { .. } | What::Weekday(_) | What::Month(_) | What::Rel(_) | What::Vague(_))
    }

    /// A value of a card, of the call or of a rule. None for a kind that cannot be compared.
    pub fn of(w: &Worth, today: Option<Day>) -> Option<What> {
        let n = w.value.as_f64();
        let word = w.value.as_str();
        let unit = w.unit.clone().unwrap_or_default();
        let part = |key: &str| w.value.get(key).and_then(J::as_u64).map(|v| v as u32);
        let count = |kind| n.map(|n| What::Count { kind, n, unit: unit.clone() });
        match w.kind.as_str() {
            "amount" => count(Kind::Amount),
            "percent" => count(Kind::Percent),
            "number" => count(Kind::Number),
            "duration" => count(Kind::Length),
            "time" => Some(What::Clock { min: part("min")? % 720, pm: w.value.get("half").and_then(J::as_str).map(|h| h == "pm") }),
            "date" => {
                let m = part("month").or_else(|| w.value.get("month").and_then(J::as_str).filter(|m| *m == "ramadan").map(|_| RAMADAN));
                let (d, y) = (part("day")?, part("year").map(|y| y as i32));
                let weekday = y.zip(m).and_then(|(y, m)| Day::new(y, m, d)).map(Day::weekday);
                Some(What::Date { d, m, y, weekday })
            }
            "weekday" => WEEKDAYS.iter().position(|w| Some(*w) == word).map(What::Weekday),
            "month" => n.map(|n| What::Month(n as u32)),
            "day" => Some(match (relative(word?), today) {
                (What::Rel(n), Some(t)) => What::day(Day::of(t.number() + n)),
                (other, _) => other,
            }),
            "prayer" | "event" => Some(What::Near { what: word?.to_string(), side: w.unit.clone() }),
            "code" => word.map(|c| What::Code(c.to_string())),
            _ => None,
        }
    }

    /// A fact that the shared reader found in a sentence.
    pub fn read(f: &Fact) -> Option<What> {
        let unit = f.unit.clone().unwrap_or_default();
        let count = |kind| f.value.num().map(|n| What::Count { kind, n, unit: unit.clone() });
        match f.kind.as_str() {
            "amount" => count(Kind::Amount),
            "percent" => count(Kind::Percent),
            "number" => count(Kind::Number),
            "duration" => count(Kind::Length),
            "time" => f.value.num().map(|min| What::Clock { min: min as u32 % 720, pm: f.unit.as_deref().map(|h| h == "pm") }),
            "date" => {
                let value = f.value.py_str();
                let (d, m) = value.split_once('-').map_or((value.as_str(), None), |(d, m)| (d, Some(m)));
                let m = m.and_then(|m| if m == "ramadan" { Some(RAMADAN) } else { m.parse().ok() });
                Some(What::Date { d: d.parse().ok()?, m, y: unit.parse().ok(), weekday: None })
            }
            "weekday" => WEEKDAYS.iter().position(|w| f.value.as_str() == Some(*w)).map(What::Weekday),
            "month" => Some(f.value.py_str().parse::<u32>().map_or(What::Vague("month".into()), What::Month)),
            "day" => f.value.as_str().map(relative),
            "prayer" | "event" => Some(What::Near { what: f.value.py_str(), side: f.unit.clone() }),
            "code" => Some(What::Code(f.value.py_str())),
            _ => None,
        }
    }
}

fn relative(word: &str) -> What {
    match word {
        "today" => What::Rel(0),
        "tomorrow" => What::Rel(1),
        "day after tomorrow" => What::Rel(2),
        "yesterday" => What::Rel(-1),
        _ => What::Vague(word.to_string()),
    }
}

/// Two weeks are fourteen days, a year is twelve months.
fn base(n: f64, unit: &str) -> (f64, &str) {
    match unit {
        "hour" => (n * 60.0, "minute"),
        "week" => (n * 7.0, "day"),
        "year" => (n * 12.0, "month"),
        _ => (n, unit),
    }
}

fn is_code(unit: &str) -> bool {
    unit.len() == 3 && unit.bytes().all(|b| b.is_ascii_uppercase())
}

/// The plain name of a money: SAR, QAR and OMR are all "riyal" when people speak.
fn money_name(unit: &str) -> &str {
    let name = sentences().money_code.get(unit).map_or(unit, String::as_str);
    if name == "rial" { "riyal" } else { name }
}

/// A country that nobody named is never added: "riyals" fits SAR, but SAR does not fit riyals.
fn same_money(seen: &str, value: &str) -> bool {
    seen == value || (!is_code(seen) && !seen.is_empty() && seen == money_name(value)) || (seen == "EUR" && money_name(value) == "euro")
}

/// Does the sentence say this value?
pub(crate) fn fits(seen: &What, value: &What, today: Option<Day>) -> Fit {
    let yes = |b: bool| if b { Fit::Yes } else { Fit::No };
    match (seen, value) {
        (What::Count { kind, n, unit }, What::Count { kind: other, n: m, unit: of }) => {
            let same = (n - m).abs() < 1e-6;
            match (kind, other) {
                (Kind::Length, Kind::Length) if base(*n, unit) == base(*m, of) => Fit::Yes,
                _ if !same => Fit::No,
                (Kind::Number, Kind::Amount | Kind::Percent | Kind::Number) | (Kind::Percent, Kind::Percent) => Fit::Yes,
                (Kind::Amount, Kind::Amount) if same_money(unit, of) => Fit::Yes,
                _ => Fit::Nearly,
            }
        }
        (What::Date { d, m, y, weekday }, What::Date { d: day, m: month, y: year, .. }) => {
            let known = |a: &Option<u32>, b: &Option<u32>| a.is_none() || a == b;
            yes(d == day && known(m, month) && (y.is_none() || y == year) && (weekday.is_none() || *weekday == value.weekday()))
        }
        (What::Weekday(w), What::Date { .. }) => yes(value.weekday() == Some(*w)),
        (What::Month(m), What::Date { m: month, .. }) => yes(Some(*m) == *month),
        (What::Rel(n), What::Date { .. }) => yes(today.zip(value.whole()).is_some_and(|(t, v)| t.number() + n == v.number())),
        _ => yes(seen == value),
    }
}

/// Would somebody who hears `seen` know the value of the rule? Here a doubt counts as yes.
pub(crate) fn tells(rule: &What, seen: &What) -> bool {
    match (rule, seen) {
        (What::Count { kind, n, unit }, What::Count { kind: other, n: m, unit: of }) => {
            let same = (n - m).abs() < 1e-6;
            let one_is_bare = *kind == Kind::Number || *other == Kind::Number;
            same && (kind == other && *kind != Kind::Length || one_is_bare || *n >= 100.0) || (*kind == Kind::Length && *other == Kind::Length && base(*n, unit) == base(*m, of))
        }
        (What::Date { d, m, .. }, What::Date { d: day, m: month, .. }) => d == day && (m.is_none() || month.is_none() || m == month),
        (What::Weekday(w), What::Date { weekday, .. }) => *weekday == Some(*w),
        (What::Month(m), What::Date { m: month, .. }) => Some(*m) == *month,
        (What::Clock { min, pm }, What::Clock { min: at, pm: half }) => min == at && (pm.is_none() || half.is_none() || pm == half),
        (What::Near { what, .. }, What::Near { what: other, .. }) => what == other,
        _ => rule == seen,
    }
}
