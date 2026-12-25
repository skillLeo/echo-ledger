//! A clock time in both cities, also on the days when the clocks change in the UK and the USA.

use std::sync::OnceLock;

use serde_json::Value;

use crate::date::{Date, Weekday};

#[derive(Clone, PartialEq, Debug)]
pub struct City {
    pub id: String,
    pub country: String,
    /// The part of the country, for the tables of days off.
    pub part: Option<String>,
    pub en: String,
    pub ar: String,
    pub ur: String,
    pub lat: f64,
    pub lon: f64,
    /// Standard time, in minutes ahead of UTC.
    pub minutes: i32,
    summer: Option<Summer>,
}

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
enum Summer {
    Eu,
    Us,
}

/// A day and the minutes since midnight on a clock on the wall.
#[derive(Clone, Copy, PartialEq, Eq, PartialOrd, Ord, Debug)]
pub struct Local {
    pub day: Date,
    pub minute: i32,
}

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum There {
    At(Local),
    /// The clock goes back that night, so this time comes twice: the first and the second.
    Twice(Local, Local),
    /// The clock jumps over this time that night.
    Never,
}

/// What the clock in `to` shows when the clock in `from` shows `at`.
pub fn there(from: &City, at: Local, to: &City) -> There {
    let utc = |offset: i32| shift(at, -offset);
    let fits = |offset: i32| from.offset(utc(offset)) == offset;
    let (summer, winter) = (from.minutes + 60, from.minutes);
    let show = |offset: i32| shift(utc(offset), to.offset(utc(offset)));
    match (from.summer.is_some() && fits(summer), fits(winter)) {
        (true, true) => There::Twice(show(summer), show(winter)),
        (true, false) => There::At(show(summer)),
        (false, true) => There::At(show(winter)),
        (false, false) => There::Never,
    }
}

impl City {
    /// Minutes ahead of UTC at this moment, given in UTC.
    pub fn offset(&self, utc: Local) -> i32 {
        let year = utc.day.year();
        let (start, end) = match self.summer {
            None => return self.minutes,
            Some(Summer::Eu) => (
                at_utc(last_sunday(year, 3), 60),
                at_utc(last_sunday(year, 10), 60),
            ),
            // 02:00 on the wall: standard time in March, summer time in November.
            Some(Summer::Us) => (
                at_utc(sunday_from(year, 3, 8), 120 - self.minutes),
                at_utc(sunday_from(year, 11, 1), 60 - self.minutes),
            ),
        };
        if start <= utc && utc < end {
            self.minutes + 60
        } else {
            self.minutes
        }
    }
}

pub fn city(id: &str) -> Option<&'static City> {
    cities().iter().find(|c| c.id == id)
}

pub fn cities() -> &'static [City] {
    static ALL: OnceLock<Vec<City>> = OnceLock::new();
    ALL.get_or_init(|| {
        read(include_str!("../data/cities.json")).expect("data/cities.json is broken")
    })
}

fn read(text: &str) -> Option<Vec<City>> {
    let v: Value = serde_json::from_str(text).ok()?;
    let one = |c: &Value| {
        let word = |key: &str| c[key].as_str().map(str::to_owned);
        Some(City {
            id: word("id")?,
            country: word("country")?,
            part: word("where"),
            en: word("en")?,
            ar: word("ar")?,
            ur: word("ur")?,
            lat: c["lat"].as_f64()?,
            lon: c["lon"].as_f64()?,
            minutes: i32::try_from(c["minutes"].as_i64()?).ok()?,
            summer: match c["summer"].as_str() {
                None => None,
                Some("eu") => Some(Summer::Eu),
                Some("us") => Some(Summer::Us),
                Some(_) => return None,
            },
        })
    };
    v["cities"].as_array()?.iter().map(one).collect()
}

pub(crate) fn shift(at: Local, minutes: i32) -> Local {
    let all = at.minute + minutes;
    Local {
        day: at.day.plus(all.div_euclid(1440)),
        minute: all.rem_euclid(1440),
    }
}

fn at_utc(day: Date, minute: i32) -> Local {
    shift(Local { day, minute: 0 }, minute)
}

/// The first Sunday on or after this day of the month.
fn sunday_from(year: i32, month: u32, day: u32) -> Date {
    let mut d = Date::new(year, month, day).expect("a day that exists");
    while d.weekday() != Weekday::Sun {
        d = d.plus(1);
    }
    d
}

/// The last Sunday of March or October, which both have 31 days.
fn last_sunday(year: i32, month: u32) -> Date {
    sunday_from(year, month, 25)
}
