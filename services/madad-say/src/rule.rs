//! Would somebody who hears a value know the rule? A day has many names: the rule "29 December" is told by "Tuesday", "on the 29th",
//! "in December" and "in four days", and on the day before by "tomorrow". So both sides are turned into whole days, as far as the day
//! of the call and the days of the card allow it. Where nobody can tell, it counts as told: "after Eid" can be any day.

use crate::allowed::{Allowed, Part};
use crate::date::Day;
use crate::value::{Kind, RAMADAN, What, base};

/// What is known about the days and the clocks of this call.
pub(crate) struct Calendar {
    today: Option<Day>,
    /// The whole days that the sentence may say.
    known: Vec<Day>,
    /// The same moment on the clocks of both sides.
    clocks: Vec<What>,
}

/// Does `seen` tell the rule?
pub(crate) fn tells(rule: &What, seen: &What, cal: &Calendar) -> bool {
    match (rule, seen) {
        (What::Count { kind, n, unit }, What::Count { kind: other, n: m, unit: of }) => {
            let same = (n - m).abs() < 1e-6;
            let bare = *kind == Kind::Number || *other == Kind::Number;
            match (in_days(rule), in_days(seen)) {
                // "Two weeks" is fourteen days, and fifteen in Arabic and Urdu; "a month" is thirty days or four weeks.
                (Some(a), Some(b)) => (a - b).abs() <= 0.09 * a.max(b),
                _ => same && (kind == other && (*kind != Kind::Length || unit == of) || bare || *n >= 100.0),
            }
        }
        // "On 15", "at 5", "at 5.30": a number alone can be a day or an hour.
        (What::Date { d, .. }, What::Count { kind: Kind::Number, n, .. }) => *n == f64::from(*d),
        (What::Clock { min, .. }, What::Count { kind: Kind::Number, n, .. }) => {
            let off = (n - f64::from(min / 60) - f64::from(min % 60) / 100.0).rem_euclid(12.0);
            *n < 25.0 && (off < 1e-6 || off > 12.0 - 1e-6)
        }
        (What::Clock { .. }, What::Clock { .. }) => same_clock(rule, seen) || (cal.on_a_clock(rule) && cal.on_a_clock(seen)),
        (What::Code(a), What::Code(b)) => a == b,
        (What::Count { n, .. }, What::Code(code)) | (What::Code(code), What::Count { n, .. }) => {
            code.split(|c: char| !c.is_ascii_digit()).filter_map(|part| part.parse::<f64>().ok()).any(|m| m == *n)
        }
        (What::Near { what, .. }, What::Near { what: other, .. }) if quarter(what).is_none() && quarter(other).is_none() => what == other,
        // The sun decides when it is Maghrib, and "in two hours" needs a clock.
        _ if is_hour(rule) && is_hour(seen) => true,
        // A whole week has every day of the week in it and tells none of them.
        (What::Weekday(_), What::Vague(word)) if word == "next week" => false,
        _ if names_day(rule) && names_day(seen) => match (cal.meant(rule, seen), cal.meant(seen, rule)) {
            (Some(rules), Some(all)) => rules.iter().any(|r| all.iter().any(|s| cal.same(r, s))),
            _ => true,
        },
        _ => false,
    }
}

fn same_clock(a: &What, b: &What) -> bool {
    matches!((a, b), (What::Clock { min, pm }, What::Clock { min: at, pm: half }) if min == at && (pm.is_none() || half.is_none() || pm == half))
}

/// A length of time in days. None for anything else, also for "three installments".
pub(crate) fn in_days(what: &What) -> Option<f64> {
    let What::Count { kind: Kind::Length, n, unit } = what else { return None };
    match base(*n, unit) {
        (n, "minute") => Some(n / 1440.0),
        (n, "day") => Some(n),
        (n, "month") => Some(n * 30.4),
        _ => None,
    }
}

fn is_prayer(what: &str) -> bool {
    ["fajr", "dhuhr", "asr", "maghrib", "isha"].contains(&what)
}

/// `q3` is the third quarter of the year.
fn quarter(what: &str) -> Option<u32> {
    what.strip_prefix('q').and_then(|q| q.parse().ok()).filter(|q| (1..=4).contains(q))
}

/// It says something about the time of the day.
fn is_hour(what: &What) -> bool {
    match what {
        What::Clock { .. } => true,
        What::Near { what, .. } => is_prayer(what),
        What::Count { unit, .. } => in_days(what).is_some() && base(1.0, unit).1 == "minute",
        _ => false,
    }
}

/// It says something about the day: also "after Eid" and "in two weeks".
pub(crate) fn names_day(what: &What) -> bool {
    match what {
        What::Near { what, .. } => !is_prayer(what),
        What::Count { .. } => in_days(what).is_some(),
        _ => what.is_day(),
    }
}

impl Calendar {
    pub fn new(allowed: &Allowed) -> Calendar {
        let clock = |part: Part| matches!(part, Part::MyClock | Part::TheirClock);
        Calendar {
            today: allowed.today,
            known: allowed.values.iter().filter_map(|v| v.what.whole()).collect(),
            clocks: allowed.values.iter().filter(|v| clock(v.part)).map(|v| v.what.clone()).collect(),
        }
    }

    fn on_a_clock(&self, time: &What) -> bool {
        self.clocks.iter().any(|c| same_clock(c, time))
    }

    /// The day so many days from today.
    fn day(&self, n: i64) -> Option<What> {
        self.today.map(|t| What::day(Day::of(t.number() + n)))
    }

    /// The months in which so many months from today end: a month has 30 days, or 31, or lasts to the same day of the next one.
    fn months(&self, n: i64) -> Option<[What; 3]> {
        let t = self.today?;
        let month = (i64::from(t.m) - 1 + n).rem_euclid(12) as u32 + 1;
        Some([month, Day::of(t.number() + 30 * n).m, Day::of(t.number() + 31 * n).m].map(What::Month))
    }

    /// The dates, weekdays and months that a value can mean when somebody thinks of the other one. None: nobody can tell.
    fn meant(&self, what: &What, other: &What) -> Option<Vec<What>> {
        let days = |mut all: std::ops::RangeInclusive<i64>| all.try_fold(Vec::new(), |mut list, n| {
            list.push(self.day(n)?);
            Some(list)
        });
        let both = |from: i64, to: i64| Some([days(from..=to)?, days(-to..=-from)?].concat());
        match what {
            What::Rel(n) => days(*n..=*n),
            What::Vague(word) => match word.as_str() {
                "kal" => both(1, 1),
                "parson" => both(2, 2),
                "next week" => days(1..=13),
                "next month" => Some(self.months(1)?.to_vec()),
                _ => None,
            },
            // "In four days" and "four days ago". Hours can end today or tomorrow.
            What::Count { n, unit, .. } => match (base(*n, unit), in_days(what)?.min(40_000.0)) {
                ((n, "month"), _) => {
                    let (from, to) = (n.min(1200.0).floor() as i64, n.min(1200.0).ceil() as i64);
                    [from, to, -from, -to].into_iter().map(|n| self.months(n)).collect::<Option<Vec<_>>>().map(|all| all.concat())
                }
                // "In two weeks" is some day of that week, but it names no day of the week, except the one of today.
                (_, n) if n >= 7.0 && !matches!(other, What::Weekday(_)) => both(n.floor() as i64 - 3, n.ceil() as i64 + 6),
                (_, n) => both(n.floor() as i64, n.ceil() as i64),
            },
            What::Near { what, .. } => quarter(what).map(|q| (3 * q - 2..=3 * q).map(What::Month).collect()),
            _ => Some(vec![what.clone()]),
        }
    }

    /// Both are a date, a weekday or a month.
    fn same(&self, rule: &What, seen: &What) -> bool {
        let moon = |w: &What| matches!(w, What::Month(RAMADAN) | What::Date { m: Some(RAMADAN), .. });
        match (rule, seen) {
            (What::Weekday(a), What::Weekday(b)) => a == b,
            // Every month has all seven days of the week, so it tells none of them.
            (What::Weekday(_), What::Month(_)) => false,
            // Ramadan moves through the year.
            _ if moon(rule) != moon(seen) => true,
            (What::Month(a), What::Month(b)) => a == b,
            (What::Date { d, m, .. }, What::Date { d: day, m: month, .. }) => d == day && (m.is_none() || month.is_none() || m == month),
            (What::Date { .. }, What::Weekday(w)) => falls_on(rule, *w, &self.whole(rule, true)),
            (What::Weekday(w), What::Date { .. }) => falls_on(seen, *w, &self.whole(seen, false)),
            (What::Date { .. }, What::Month(m)) => falls_in(rule, *m, &self.whole(rule, true)),
            (What::Month(m), What::Date { .. }) => falls_in(seen, *m, &self.whole(seen, false)),
            (What::Month(m), What::Weekday(w)) => {
                let days = self.weekday(*w);
                days.is_empty() || days.iter().any(|d| d.m == *m)
            }
            _ => true,
        }
    }

    /// The whole days that a date can mean. What is missing comes from the days the sentence may say, otherwise from the last and the
    /// next such day. A rule was written without looking at this card, so for a rule it is both. Empty: nobody can tell.
    fn whole(&self, date: &What, rule: bool) -> Vec<Day> {
        let What::Date { d, m, y, .. } = date else { return Vec::new() };
        if let Some(day) = date.whole() {
            return vec![day];
        }
        let fits = |day: &Day| day.d == *d && m.is_none_or(|m| m == day.m) && y.is_none_or(|y| y == day.y);
        let mut out: Vec<Day> = self.known.iter().copied().filter(fits).collect();
        if let Some(today) = self.today.filter(|_| out.is_empty() || rule) {
            let (years, months) = (y.map_or(today.y - 4..=today.y + 4, |y| y..=y), m.map_or(1..=12, |m| m..=m));
            let all: Vec<Day> = years.flat_map(|y| months.clone().filter_map(move |m| Day::new(y, m, *d))).collect();
            let (past, next): (Vec<Day>, Vec<Day>) = all.into_iter().partition(|day| day.number() <= today.number());
            out.extend(past.into_iter().max_by_key(|day| day.number()));
            out.extend(next.into_iter().min_by_key(|day| day.number()));
        }
        out
    }

    /// The days that "Friday" can mean: those the sentence may say, otherwise the ones close to today.
    fn weekday(&self, w: usize) -> Vec<Day> {
        let known: Vec<Day> = self.known.iter().copied().filter(|d| d.weekday() == w).collect();
        let near = |t: Day| (-7..=13).map(|n| Day::of(t.number() + n)).filter(|d| d.weekday() == w).collect();
        if known.is_empty() { self.today.map(near).unwrap_or_default() } else { known }
    }
}

/// Is the date on this day of the week, as it was said or as the calendar has it?
fn falls_on(date: &What, w: usize, days: &[Day]) -> bool {
    let said = if let What::Date { weekday, .. } = date { *weekday } else { None };
    let fits = |d: &Day| said.is_none_or(|s| s == d.weekday());
    said == Some(w) || days.is_empty() || days.iter().any(|d| d.weekday() == w && (fits(d) || !days.iter().any(fits)))
}

fn falls_in(date: &What, month: u32, days: &[Day]) -> bool {
    match date {
        What::Date { m: Some(m), .. } => *m == month,
        _ => days.is_empty() || days.iter().any(|d| d.m == month),
    }
}
