//! Prayer times worked out from the place and the day, with the way each country does it. Every number about a country
//! stands in `data/prayer.json` with its source. A time is always "about": a mosque may add minutes of its own.

use std::sync::OnceLock;

use serde_json::Value;

use crate::clock::{City, Local, shift};
use crate::date::Date;

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum Prayer {
    Fajr,
    Sunrise,
    Dhuhr,
    Asr,
    Maghrib,
    Isha,
}

/// The same names as in the shared table of number words.
const NAMES: [(&str, Prayer); 6] = [
    ("fajr", Prayer::Fajr),
    ("sunrise", Prayer::Sunrise),
    ("dhuhr", Prayer::Dhuhr),
    ("asr", Prayer::Asr),
    ("maghrib", Prayer::Maghrib),
    ("isha", Prayer::Isha),
];

impl Prayer {
    pub fn parse(text: &str) -> Option<Self> {
        NAMES.iter().find(|(n, _)| *n == text).map(|(_, p)| *p)
    }
}

/// Between `from` and `to` on the clock of the city. They are the same where the whole country counts one way.
#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub struct About {
    pub from: Local,
    pub to: Local,
    /// How many minutes a mosque's own calendar may lie outside.
    pub margin: i32,
}

impl About {
    /// One time to say with "about", to the nearest five minutes. None when mosques differ by more than ten minutes:
    /// then say from when to when.
    pub fn one(&self) -> Option<Local> {
        let wide = self.to.day.since(self.from.day) * 1440 + self.to.minute - self.from.minute;
        if wide > 10 {
            return None;
        }
        let middle = self.from.minute + wide / 2;
        Some(shift(
            self.from,
            (middle + 2).div_euclid(5) * 5 - self.from.minute,
        ))
    }
}

/// None when it is not known: in a country without a row, in months when mosques follow no common rule, and where the
/// sun does not go deep enough.
pub fn about(city: &City, day: Date, prayer: Prayer) -> Option<About> {
    let rule = rules().iter().find(|r| r.country == city.country)?;
    let times = rule.ways[prayer as usize]
        .iter()
        .map(|way| way.minute(city, day, prayer))
        .collect::<Option<Vec<f64>>>()?;
    let on_the_wall = |minute: f64| {
        let utc = shift(Local { day, minute: 0 }, minute.round() as i32);
        shift(utc, city.offset(utc))
    };
    Some(About {
        from: on_the_wall(times.iter().copied().reduce(f64::min)?),
        to: on_the_wall(times.iter().copied().reduce(f64::max)?),
        margin: rule.margin,
    })
}

struct Rule {
    country: String,
    margin: i32,
    ways: [Vec<Way>; 6],
}

struct Way {
    how: How,
    plus: f64,
    /// Empty: all year.
    months: Vec<u32>,
}

enum How {
    /// Sunrise, noon or sunset itself.
    Sun,
    Angle(f64),
    Shadow(f64),
    AfterSunset {
        minutes: f64,
        ramadan: Option<f64>,
    },
}

impl Way {
    /// Minutes after midnight UTC of this day.
    fn minute(&self, city: &City, day: Date, prayer: Prayer) -> Option<f64> {
        if !self.months.is_empty() && !self.months.contains(&day.ymd().1) {
            return None;
        }
        let side = match prayer {
            Prayer::Fajr | Prayer::Sunrise => -1.0,
            _ => 1.0,
        };
        // The upper edge of the sun, with the light bent by the air.
        let edge = |side| crossing(city, day, side, |_| -0.833);
        let minute = match self.how {
            How::Sun if prayer == Prayer::Dhuhr => noon(city, day),
            How::Sun => edge(side)?,
            How::Angle(degrees) => crossing(city, day, side, |_| -degrees)?,
            How::Shadow(lengths) => crossing(city, day, side, |declination| {
                let at_noon = (city.lat.to_radians() - declination).abs().tan();
                (1.0 / (lengths + at_noon)).atan().to_degrees()
            })?,
            How::AfterSunset { minutes, ramadan } => {
                let more = match (ramadan, in_ramadan(day)) {
                    (Some(0.0), _) | (_, Some(false)) => 0.0,
                    (Some(more), Some(true)) => more,
                    _ => return None,
                };
                edge(1.0)? + minutes + more
            }
        };
        Some(minute + self.plus)
    }
}

/// The sun's declination in radians and how far the sundial is ahead of the clock, in minutes. The formulas of NOAA's
/// solar calculator, after Jean Meeus.
fn sun(day: Date, minute: f64) -> (f64, f64) {
    let noon_2000 = Date::new(2000, 1, 1).expect("a day that exists");
    let t = (f64::from(day.since(noon_2000)) - 0.5 + minute / 1440.0) / 36_525.0;
    let long = (280.46646 + t * (36_000.769_83 + t * 0.0003032)).rem_euclid(360.0);
    let m = (357.52911 + t * (35_999.050_29 - 0.0001537 * t)).to_radians();
    let centre = (1.914602 - t * (0.004817 + 0.000014 * t)) * m.sin()
        + (0.019993 - 0.000101 * t) * (2.0 * m).sin()
        + 0.000289 * (3.0 * m).sin();
    let node = (125.04 - 1934.136 * t).to_radians();
    let seen = (long + centre - 0.00569 - 0.00478 * node.sin()).to_radians();
    let seconds = 21.448 - t * (46.815 + t * (0.00059 - t * 0.001813));
    let tilt = (23.0 + (26.0 + seconds / 60.0) / 60.0 + 0.00256 * node.cos()).to_radians();
    let ascension = (tilt.cos() * seen.sin()).atan2(seen.cos()).to_degrees();
    let ahead = (long - 0.0057183 - ascension + 180.0).rem_euclid(360.0) - 180.0;
    ((tilt.sin() * seen.sin()).asin(), ahead * 4.0)
}

fn noon(city: &City, day: Date) -> f64 {
    let mean = 720.0 - 4.0 * city.lon;
    let first = mean - sun(day, mean).1;
    mean - sun(day, first).1
}

/// When the sun stands at this height, before noon (`side` -1) or after it (1).
fn crossing(city: &City, day: Date, side: f64, height: impl Fn(f64) -> f64) -> Option<f64> {
    let lat = city.lat.to_radians();
    let mut minute = noon(city, day) + side * 360.0;
    for _ in 0..5 {
        let (declination, ahead) = sun(day, minute);
        let x = (height(declination).to_radians().sin() - lat.sin() * declination.sin())
            / (lat.cos() * declination.cos());
        if !(-1.0..=1.0).contains(&x) {
            return None;
        }
        minute = 720.0 - 4.0 * city.lon - ahead + side * 4.0 * x.acos().to_degrees();
    }
    Some(minute)
}

/// None outside the years of the table.
fn in_ramadan(day: Date) -> Option<bool> {
    let (years, months) = ramadans();
    (years[0] <= day.year() && day.year() <= years[1]).then(|| {
        months
            .iter()
            .any(|(first, last)| *first <= day && day <= *last)
    })
}

fn table() -> &'static Value {
    static ALL: OnceLock<Value> = OnceLock::new();
    ALL.get_or_init(|| {
        serde_json::from_str(include_str!("../data/prayer.json"))
            .expect("data/prayer.json is broken")
    })
}

type Ramadans = ([i32; 2], Vec<(Date, Date)>);

fn ramadans() -> &'static Ramadans {
    static ALL: OnceLock<Ramadans> = OnceLock::new();
    ALL.get_or_init(|| {
        read_ramadans(&table()["ramadan"]).expect("data/prayer.json: ramadan is broken")
    })
}

fn read_ramadans(v: &Value) -> Option<Ramadans> {
    let year = |at: usize| i32::try_from(v["years"][at].as_i64()?).ok();
    let month = |m: &Value| Some((Date::parse(m[0].as_str()?)?, Date::parse(m[1].as_str()?)?));
    let months = v["months"]
        .as_array()?
        .iter()
        .map(month)
        .collect::<Option<_>>()?;
    Some(([year(0)?, year(1)?], months))
}

fn rules() -> &'static [Rule] {
    static ALL: OnceLock<Vec<Rule>> = OnceLock::new();
    ALL.get_or_init(|| {
        read_rules(&table()["countries"]).expect("data/prayer.json: a country is broken")
    })
}

fn read_rules(v: &Value) -> Option<Vec<Rule>> {
    let one = |(country, r): (&String, &Value)| {
        let mut ways: [Vec<Way>; 6] = Default::default();
        for (name, prayer) in NAMES {
            ways[prayer as usize] = r[name]
                .as_array()?
                .iter()
                .map(read_way)
                .collect::<Option<_>>()?;
        }
        Some(Rule {
            country: country.clone(),
            margin: i32::try_from(r["margin"].as_i64()?).ok()?,
            ways,
        })
    };
    v.as_object()?.iter().map(one).collect()
}

fn read_way(v: &Value) -> Option<Way> {
    let how = if let Some(degrees) = v["angle"].as_f64() {
        How::Angle(degrees)
    } else if let Some(lengths) = v["shadow"].as_f64() {
        How::Shadow(lengths)
    } else if let Some(minutes) = v["after_sunset"].as_f64() {
        How::AfterSunset {
            minutes,
            ramadan: v["ramadan"].as_f64(),
        }
    } else {
        How::Sun
    };
    let month = |m: &Value| u32::try_from(m.as_u64()?).ok();
    Some(Way {
        how,
        plus: v["plus"].as_f64().unwrap_or(0.0),
        months: match v["months"].as_array() {
            Some(all) => all.iter().map(month).collect::<Option<_>>()?,
            None => Vec::new(),
        },
    })
}
