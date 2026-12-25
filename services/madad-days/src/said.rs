//! Which calendar day "Friday", "the 15th", "next week" or "after Eid" means: from the day of the call where the speaker
//! is, and the speaker's country. The caller brings both; there is no clock here. The rules are the same as in the
//! server's `SaidDay.php`, from one table (`data/said_days.json`) and one list of cases (`data/said_cases.json`). Never a
//! guess: when two readings are possible it gives both, and what is not clear stays unclear.

use std::sync::OnceLock;

use serde_json::Value;

use crate::date::{Date, Weekday};
use crate::said_words::{self, Day, Length, Link, Meaning, Mod, Month, Part, Unit};

/// Farther away than this, the feast in between is one that the table does not know.
const TOO_FAR: i32 = 300;

/// The first and the last day, both counted.
#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub struct Span {
    pub from: Date,
    pub to: Date,
}

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum When {
    Day(Date),
    Days(Date, Date),
    /// Both can be meant ("Friday" said on a Friday): the checks stay quiet.
    Either(Span, Span),
    Unclear,
}

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub struct Answer {
    pub when: When,
    /// It follows the moon, which may move it by a day, or the state has not named the day yet.
    pub expected: bool,
    /// "After Eid", "from Monday": the first day it can be, with no last one.
    pub open: bool,
    /// "Last Friday": all of it lies before the day of the call.
    pub past: bool,
}

const UNCLEAR: Answer = Answer {
    when: When::Unclear,
    expected: false,
    open: false,
    past: false,
};

/// A fact as the reader found it (contract 4.3). `start` and `end` count characters of the line.
#[derive(Clone, Debug)]
pub struct Found {
    pub kind: String,
    pub value: Value,
    pub unit: Option<String>,
    pub text: String,
    pub start: usize,
    pub end: usize,
    /// "About": `soft` in the reader.
    pub soft: bool,
    /// The same words can mean something else (`also`, or `two_meanings` other than those of "kal").
    pub doubtful: bool,
}

/// What was said: the line, its language, the reader's facts, and what "kal" means here (`which_day` of the reader).
#[derive(Clone, Copy, Debug)]
pub struct Said<'a> {
    pub text: &'a str,
    pub lang: &'a str,
    pub facts: &'a [Found],
    pub which_day: Option<&'a str>,
}

/// What a line says about days.
pub fn when(said: &Said, on: Date, country: Option<&str>) -> Answer {
    let mut answer: Option<Answer> = None;
    for meaning in said_words::read(said) {
        let now = meaning.map_or(UNCLEAR, |m| Call::new(on, country).answer(&m));
        // Two places in one line that do not say the same: nobody knows here which one is asked for.
        if answer.is_some_and(|old| old != now) {
            return UNCLEAR;
        }
        answer = Some(now);
    }
    answer.unwrap_or(UNCLEAR)
}

/// What one kept fact says (kind `date`, `weekday`, `day`, `month` or `event`), without the words beside it.
pub fn fact(
    kind: &str,
    value: &Value,
    unit: Option<&str>,
    on: Date,
    country: Option<&str>,
) -> Answer {
    said_words::fact(kind, value, unit, None).map_or(UNCLEAR, |m| Call::new(on, country).answer(&m))
}

/// The last day that fits the words, so "not kept" never comes too early. None when it is unclear, when two readings are
/// possible, when the words have no last day ("after Eid"), and when the day is over: nobody promises last Friday. A day of
/// the moon may come one day later.
pub fn last_moment(answer: &Answer) -> Option<Date> {
    match answer.when {
        When::Day(to) | When::Days(_, to) if !answer.open && !answer.past => {
            Some(to.plus(i32::from(answer.expected)))
        }
        _ => None,
    }
}

/// The shared table.
pub(crate) fn table() -> &'static Value {
    static TABLE: OnceLock<Value> = OnceLock::new();
    TABLE.get_or_init(|| {
        serde_json::from_str(include_str!("../data/said_days.json")).expect("said_days.json")
    })
}

/// One reading: the first day, the last one, and the latest day it may begin.
type Reading = (Date, Date, Date);

struct Call {
    on: Date,
    year: i32,
    month: i32,
    day: i32,
    /// Two capital letters, or none.
    country: String,
    expected: bool,
}

impl Call {
    fn new(on: Date, country: Option<&str>) -> Self {
        let (year, month, day) = on.ymd();
        Self {
            on,
            year,
            month: month as i32,
            day: day as i32,
            country: country.unwrap_or("").to_ascii_uppercase(),
            expected: false,
        }
    }

    fn answer(mut self, m: &Meaning) -> Answer {
        let mut link = m.link;
        let mut readings = self.readings(m);
        if let Some(length) = m.length {
            if m.anchored {
                let sign = if link == Some(Link::Before) { -1 } else { 1 };
                readings = readings.map(|r| shifted(&r, length, sign));
            }
            link = None;
        }
        let mut out: Vec<Reading> = Vec::new();
        for (from, to, begin) in readings.unwrap_or_default() {
            let (a, b) = match link {
                // "Before the end of January" lasts to its last day; before anything else ends on the day before it.
                Some(Link::Before) if m.part == Some(Part::End) || m.last_day => (self.on, to),
                Some(Link::Before) => (self.on, begin.plus(-1)),
                Some(Link::After | Link::DayAfter) => (to.plus(1), to.plus(1)),
                Some(Link::DayBefore) => (from.min(begin).plus(-1), begin.plus(-1)),
                Some(Link::From) => (from, from),
                _ => (from, to),
            };
            if a <= b {
                out.push((a, b, a));
            }
        }
        let out = merged(&out);
        let span = |r: &Reading| Span { from: r.0, to: r.1 };
        let when = match out.as_slice() {
            [(from, to, _)] if from == to => When::Day(*from),
            [(from, to, _)] => When::Days(*from, *to),
            [one, other] => When::Either(span(one), span(other)),
            _ => return UNCLEAR,
        };
        let open = matches!(link, Some(Link::After | Link::From));
        Answer {
            when,
            expected: self.expected,
            open,
            past: !open && out.iter().all(|r| r.1 < self.on),
        }
    }

    /// The readings of what was named; None: unclear.
    fn readings(&mut self, m: &Meaning) -> Option<Vec<Reading>> {
        if !m.anchored {
            return self.counted(m.length?, m.link?);
        }
        // Two names of one day must agree ("Friday the fifteenth").
        let mut named: Option<Vec<Reading>> = None;
        if let Some(day) = m.day {
            let away: &[i32] = match day {
                Day::Today => &[0],
                Day::Tomorrow => &[1],
                Day::Yesterday => &[-1],
                Day::AfterTomorrow => &[2],
                Day::Kal => &[-1, 1],
            };
            named = Some(away.iter().map(|d| one(self.on.plus(*d))).collect());
        }
        if m.date.is_some() {
            let dates = self.dates(m).unwrap_or_default();
            named = Some(match named {
                None => dates,
                Some(old) => old.into_iter().filter(|r| dates.contains(r)).collect(),
            });
        }
        if let Some(weekday) = m.weekday {
            named = match named {
                None => self.weekdays(weekday, m.modifier, m.unit == Some(Unit::Week)),
                Some(old) => Some(
                    old.into_iter()
                        .filter(|r| r.0.weekday() == weekday)
                        .collect(),
                ),
            };
            return named;
        }
        if named.is_some() {
            return named;
        }
        if m.month.is_some() {
            return self.months(m);
        }
        if let Some(event) = m.event {
            return self.events(event);
        }
        match m.unit? {
            Unit::Weekend => self.weekend(m.modifier),
            unit => self.period(unit, m.modifier, m.part, m.last_day),
        }
    }

    /// "In two weeks", "within ten days", "two days ago".
    fn counted(&self, (count, unit): Length, link: Link) -> Option<Vec<Reading>> {
        if link == Link::Before {
            return (unit == Unit::Day).then(|| vec![one(self.on.plus(-count))]);
        }
        let day = plus(self.on, count, unit)?;
        let long = if unit == Unit::Month {
            day.max(self.on.plus(30 * count))
        } else {
            day
        };
        // Nobody means the 14th day to the day: "in two weeks" lasts to the end of that week, "in a year" of that month.
        let end = match unit {
            Unit::Day => day,
            Unit::Year => last_of_month(day)?,
            _ => self.week(long, 0, true, None).iter().map(|w| w.1).max()?,
        };
        Some(vec![match link {
            Link::After => (day, end, day),
            Link::Mein => (self.on, end, self.on),
            Link::Within => (self.on, long, self.on),
            _ => return None,
        }])
    }

    fn dates(&mut self, m: &Meaning) -> Option<Vec<Reading>> {
        let (day, month, year) = m.date?;
        let this = self.year;
        let of_year = |m: &Meaning| {
            (m.unit == Some(Unit::Year))
                .then_some(m.modifier)
                .flatten()
                .map(|w| this + away(w))
        };
        match month {
            Some(Month::Ramadan) => {
                self.expected = true;
                let days = rows("ramadan")
                    .iter()
                    .filter(|r| year.is_none_or(|y| r.from.year() == y))
                    .map(|r| (r.from.plus(day - 1), r.to))
                    .filter(|(d, to)| d <= to)
                    .map(|(d, _)| one(d))
                    .collect::<Vec<_>>();
                self.nearest(&days, TOO_FAR, true)
            }
            None => {
                // A month without that day ("the 31st" in June) leaves it unclear.
                let of = |k: i32| ymd(self.year, self.month + k, day);
                let asked = (m.unit == Some(Unit::Month))
                    .then_some(m.modifier)
                    .flatten();
                let days = match asked {
                    Some(word) => vec![of(away(word))?],
                    None => {
                        let now = of(0)?;
                        match day.cmp(&self.day) {
                            std::cmp::Ordering::Less => vec![of(1)?],
                            std::cmp::Ordering::Equal => vec![now, of(1)?],
                            std::cmp::Ordering::Greater => vec![now],
                        }
                    }
                };
                Some(days.into_iter().map(one).collect())
            }
            Some(Month::Of(month)) => match year.or_else(|| of_year(m)) {
                Some(y) => Some(vec![one(ymd(y, month, day)?)]),
                None => {
                    let days: Vec<Reading> = (this - 1..=this + 1)
                        .filter_map(|y| ymd(y, month, day))
                        .map(one)
                        .collect();
                    self.nearest(&days, 366, true)
                }
            },
        }
    }

    fn weekdays(
        &self,
        weekday: Weekday,
        modifier: Option<Mod>,
        of_week: bool,
    ) -> Option<Vec<Reading>> {
        let in_week = |k: i32| {
            self.week(self.on, k, false, None)
                .into_iter()
                .map(move |w| w.0.plus(until(w.0, weekday)))
        };
        let ahead = until(self.on, weekday);
        let strict = self.on.plus(if ahead == 0 { 7 } else { ahead });
        let mut days: Vec<Date> = Vec::new();
        match modifier {
            Some(word) if of_week => days.extend(in_week(away(word))),
            None if of_week => return None,
            Some(Mod::Past) => {
                days.push(strict.plus(if strict.plus(-7) == self.on { -14 } else { -7 }));
            }
            Some(Mod::Coming) => days.push(strict),
            // "Next Friday" on a Monday: this week's or the one of next week.
            Some(Mod::Next) => {
                days.push(strict);
                days.extend(in_week(1));
            }
            Some(Mod::AfterNext) => return None,
            _ if ahead == 0 => days.extend([self.on, strict]),
            _ => days.push(strict),
        }
        Some(once(days).into_iter().map(one).collect())
    }

    fn months(&self, m: &Meaning) -> Option<Vec<Reading>> {
        let (month, year) = m.month?;
        let of = |y: i32| self.part_of(Unit::Month, m.part, m.last_day, y, month);
        let asked = (m.unit == Some(Unit::Year)).then_some(m.modifier).flatten();
        if let Some(y) = year.or_else(|| asked.map(|w| self.year + away(w))) {
            return Some(vec![of(y)?]);
        }
        let next = self.year + i32::from(month <= self.month);
        let word = if m.unit == Some(Unit::Month) {
            None
        } else {
            m.modifier
        };
        match word {
            Some(Mod::Past) => Some(vec![of(self.year - i32::from(month >= self.month))?]),
            Some(Mod::Coming) => Some(vec![of(next)?]),
            Some(Mod::Next) if next > self.year => Some(vec![of(next)?]),
            Some(Mod::Next) => Some(vec![of(next)?, of(self.year + 1)?]),
            Some(Mod::AfterNext) => None,
            _ => {
                let all = [of(self.year - 1)?, of(self.year)?, of(self.year + 1)?];
                self.nearest(&all, 366, false)
            }
        }
    }

    fn events(&mut self, event: &str) -> Option<Vec<Reading>> {
        let first = table()["events_from"].as_str().and_then(Date::parse)?;
        if self.on < first {
            return None;
        }
        let mine: &str = if event == "ramadan" {
            "ramadan"
        } else if table()["events"].get(&self.country).is_some() {
            &self.country
        } else if event == "national_day" {
            return None;
        } else {
            "other"
        };
        let mut found = Vec::new();
        for r in rows(mine) {
            if r.event == event || (event == "eid" && r.event.starts_with("eid_")) {
                self.expected |= r.expected;
                found.push((r.from, r.to, r.day));
            }
        }
        self.nearest(&found, TOO_FAR, false)
    }

    fn weekend(&self, modifier: Option<Mod>) -> Option<Vec<Reading>> {
        let row = self.of_country("weekends");
        let first = Weekday::parse(row[0].as_str()?)?;
        let (length, later) = (number(&row[1])?, number(&row[2])?);
        let start = self.on.plus(-until_back(self.on, first));
        let inside = self.on < start.plus(length);
        let next = start.plus(7);
        let mut starts = Vec::new();
        match modifier {
            None | Some(Mod::This) if inside => starts.extend([start, next]),
            None | Some(Mod::This | Mod::Coming) => starts.push(next),
            Some(Mod::Next) => {
                starts.push(next);
                let weeks = self.week(self.on, 1, false, None);
                starts.extend(weeks.iter().map(|w| w.0.plus(until(w.0, first))));
            }
            Some(Mod::Past) => starts.push(if inside { start.plus(-7) } else { start }),
            Some(Mod::AfterNext) => return None,
        }
        let reading = |s: Date| (s, s.plus(length - 1), s.plus(later));
        Some(once(starts).into_iter().map(reading).collect())
    }

    /// A week, a month or a year, or its start, middle or end.
    fn period(
        &self,
        unit: Unit,
        modifier: Option<Mod>,
        part: Option<Part>,
        last_day: bool,
    ) -> Option<Vec<Reading>> {
        if unit == Unit::Week && last_day {
            return None;
        }
        let of = |k: i32| -> Option<Vec<Reading>> {
            match unit {
                Unit::Week => Some(self.week(self.on, k, true, part)),
                Unit::Month => Some(vec![self.part_of(
                    unit,
                    part,
                    last_day,
                    self.year,
                    self.month + k,
                )?]),
                _ => Some(vec![self.part_of(
                    unit,
                    part,
                    last_day,
                    self.year + k,
                    1,
                )?]),
            }
        };
        if let Some(word) = modifier
            && (word != Mod::This || part.is_some() || last_day)
        {
            return of(away(word));
        }
        // On its last day "this week" and "the end of the month" can already mean the next one.
        let next = of(1)?;
        let mut out = Vec::new();
        for (i, (from, to, begin)) in of(0)?.into_iter().enumerate() {
            let grace = if unit == Unit::Week {
                self.weeks()[i].1
            } else {
                0
            };
            let early = matches!(part, Some(Part::Start | Part::Middle));
            if self.on <= to {
                out.push((from, to, begin));
            }
            if self.on >= to.plus(-grace) || (early && self.on >= from) {
                out.push(next[i]);
            }
        }
        Some(merged(&out))
    }

    /// The week `k` weeks after the one of `day`, once for each week the country may count in. With `grace` it may end a
    /// day later: see `weeks` in the table.
    fn week(&self, day: Date, k: i32, grace: bool, part: Option<Part>) -> Vec<Reading> {
        let (from, to) = part.map_or((0, 6), |p| part_days("week", p));
        self.weeks()
            .into_iter()
            .map(|(first, later)| {
                let start = day.plus(-until_back(day, first) + 7 * k);
                let later = if grace { later } else { 0 };
                (
                    start.plus(from),
                    start.plus(to + later),
                    start.plus(from + later),
                )
            })
            .collect()
    }

    fn weeks(&self) -> Vec<(Weekday, i32)> {
        let rows = self.of_country("weeks").as_array();
        rows.into_iter()
            .flatten()
            .filter_map(|w| Some((Weekday::parse(w[0].as_str()?)?, number(&w[1])?)))
            .collect()
    }

    fn of_country(&self, what: &str) -> &'static Value {
        let all = &table()[what];
        all.get(&self.country).unwrap_or(&all["other"])
    }

    /// A month or a year, or a part of it.
    fn part_of(
        &self,
        unit: Unit,
        part: Option<Part>,
        last_day: bool,
        year: i32,
        month: i32,
    ) -> Option<Reading> {
        let (from, to) = if unit == Unit::Year {
            let (a, b) = part.map_or((1, 12), |p| part_days("year", p));
            (ymd(year, a, 1)?, last_of_month(ymd(year, b, 1)?)?)
        } else {
            let (a, b) = part.map_or((1, 31), |p| part_days("month", p));
            let first = ymd(year, month, 1)?;
            (
                first.plus(a - 1),
                last_of_month(first)?.min(first.plus(b - 1)),
            )
        };
        Some(if last_day { one(to) } else { (from, to, from) })
    }

    /// The one that runs now, else the next one. One that ended nearer than the next one begins can be meant as well.
    fn nearest(&self, all: &[Reading], too_far: i32, one_day: bool) -> Option<Vec<Reading>> {
        let past = all.iter().rfind(|r| r.1 < self.on);
        let next = all.iter().find(|r| r.0 > self.on);
        let mut now: Vec<Reading> = all
            .iter()
            .filter(|r| r.0 <= self.on && self.on <= r.1)
            .copied()
            .collect();
        if !now.is_empty() {
            // A date said on the day itself: today, or the next one.
            now.extend(next.filter(|_| one_day));
            return Some(now);
        }
        let next = next.filter(|r| r.0.since(self.on) <= too_far)?;
        Some(match past {
            Some(p) if self.on.since(p.1) < next.0.since(self.on) => vec![*p, *next],
            _ => vec![*next],
        })
    }
}

/// One row of `events`.
struct Row {
    event: &'static str,
    from: Date,
    day: Date,
    to: Date,
    expected: bool,
}

fn rows(of: &str) -> Vec<Row> {
    let day = |r: &Value, key: &str| r[key].as_str().and_then(Date::parse);
    let all = table()["events"][of].as_array();
    all.into_iter()
        .flatten()
        .filter_map(|r| {
            Some(Row {
                event: r["event"].as_str()?,
                from: day(r, "from")?,
                day: day(r, "day")?,
                to: day(r, "to")?,
                expected: r["expected"] == Value::Bool(true),
            })
        })
        .collect()
}

/// "Two days after Eid", counted from its first or its last day.
fn shifted(readings: &[Reading], (count, unit): Length, sign: i32) -> Vec<Reading> {
    readings
        .iter()
        .filter_map(|(from, to, begin)| {
            let (a, b) = if sign < 0 { (from, begin) } else { (begin, to) };
            let end = plus(*b, sign * count, unit)?;
            Some((plus(*a, sign * count, unit)?, end, end))
        })
        .collect()
}

/// Readings with the same last day are one; in order of that day.
fn merged(readings: &[Reading]) -> Vec<Reading> {
    let mut out: Vec<Reading> = Vec::new();
    for r in readings {
        match out.iter_mut().find(|o| o.1 == r.1) {
            Some(o) => *o = (o.0.min(r.0), r.1, o.2.max(r.2)),
            None => out.push(*r),
        }
    }
    out.sort_by_key(|r| r.1);
    out
}

fn once(days: Vec<Date>) -> Vec<Date> {
    let mut out: Vec<Date> = Vec::new();
    for d in days {
        if !out.contains(&d) {
            out.push(d);
        }
    }
    out
}

fn one(day: Date) -> Reading {
    (day, day, day)
}

fn away(word: Mod) -> i32 {
    match word {
        Mod::Past => -1,
        Mod::This => 0,
        Mod::Coming | Mod::Next => 1,
        Mod::AfterNext => 2,
    }
}

fn number(value: &Value) -> Option<i32> {
    value.as_i64().and_then(|n| i32::try_from(n).ok())
}

fn part_days(unit: &str, part: Part) -> (i32, i32) {
    let name = match part {
        Part::Start => "start",
        Part::Middle => "middle",
        Part::End => "end",
    };
    let row = &table()["parts"][unit][name];
    (number(&row[0]).unwrap_or(1), number(&row[1]).unwrap_or(1))
}

/// Days from `day` to the next `weekday`, 0 on the day itself.
fn until(day: Date, weekday: Weekday) -> i32 {
    (0..7)
        .find(|n| day.plus(*n).weekday() == weekday)
        .unwrap_or(0)
}

/// Days from the last `weekday` to `day`, 0 on the day itself.
fn until_back(day: Date, weekday: Weekday) -> i32 {
    (7 - until(day, weekday)) % 7
}

/// A month above 12 or below 1 runs into the next or the last year. None: no such day.
fn ymd(year: i32, month: i32, day: i32) -> Option<Date> {
    let months = year * 12 + month - 1;
    let day = u32::try_from(day).ok()?;
    Date::new(months.div_euclid(12), months.rem_euclid(12) as u32 + 1, day)
}

fn last_of_month(day: Date) -> Option<Date> {
    let (y, m, _) = day.ymd();
    Some(ymd(y, m as i32 + 1, 1)?.plus(-1))
}

fn plus(day: Date, count: i32, unit: Unit) -> Option<Date> {
    let months = match unit {
        Unit::Day | Unit::Weekend => return Some(day.plus(count)),
        Unit::Week => return Some(day.plus(7 * count)),
        Unit::Month => count,
        Unit::Year => 12 * count,
    };
    let (y, m, d) = day.ymd();
    let first = ymd(y, m as i32 + months, 1)?;
    Some(last_of_month(first)?.min(first.plus(d as i32 - 1)))
}
