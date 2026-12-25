//! Is this day off in this country, and the next working day for both sides.

use std::sync::OnceLock;

use serde_json::Value;

use crate::date::{Date, Weekday};

const TABLES: [&str; 9] = [
    include_str!("../data/days/AE.json"),
    include_str!("../data/days/BH.json"),
    include_str!("../data/days/GB.json"),
    include_str!("../data/days/KW.json"),
    include_str!("../data/days/OM.json"),
    include_str!("../data/days/PK.json"),
    include_str!("../data/days/QA.json"),
    include_str!("../data/days/SA.json"),
    include_str!("../data/days/US.json"),
];

/// Days that follow the moon: an `expected` one may come a day earlier or later.
const MOON: [&str; 8] = [
    "arafah",
    "ashura",
    "eid_al_adha",
    "eid_al_fitr",
    "hijri_year",
    "isra",
    "prophet",
    "zakat",
];

/// Whose day it is. `Private` is any firm that is not a bank or a public office.
#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum Who {
    Private,
    Government,
    Bank,
}

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum State {
    Fixed,
    Announced,
    Expected,
}

/// A place where somebody works: the country's two letters and, where it matters, the part of the country.
#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub struct Side<'a> {
    pub country: &'a str,
    pub part: Option<&'a str>,
    pub who: Who,
}

/// One row of a table.
#[derive(Clone, PartialEq, Eq, Debug)]
pub struct Holiday {
    pub from: Date,
    pub to: Date,
    /// The key of its names, see [`name`].
    pub day: String,
    pub parts: Vec<String>,
    pub who: Vec<String>,
    pub state: State,
    pub why: String,
    pub sources: Vec<String>,
}

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum Answer {
    /// The country is not in the tables, or the table does not reach this day.
    NotKnown,
    Weekend,
    /// Off. Say "expected" when the row's state is `Expected`.
    Holiday(&'static Holiday),
    /// Open as far as the table goes, but ask: see [`Doubt`].
    MaybeOff(&'static Holiday, Doubt),
    HalfDay,
    Open,
}

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum Doubt {
    /// Public offices, banks or private firms are off, but not surely this side.
    OthersAreOff,
    /// Off in a part of the country, and the part is not known.
    PartOfCountry,
    /// The day before or after a moon day that is not announced yet.
    MoonMayMove,
    /// The holiday touched a weekend, and this may be the day given back for it.
    GivenBack,
}

impl Answer {
    pub fn is_off(self) -> bool {
        matches!(self, Self::Weekend | Self::Holiday(_))
    }
}

struct Weekend {
    from: Option<Date>,
    parts: Vec<String>,
    days: Vec<Weekday>,
    half: Vec<Weekday>,
    sources: Vec<String>,
}

struct Country {
    code: String,
    first: Date,
    last: Date,
    weekend: Vec<Weekend>,
    given_back: bool,
    names: Value,
    rows: Vec<Holiday>,
}

/// Is this day off for this side?
pub fn day_off(side: Side<'_>, day: Date) -> Answer {
    let Some(country) = country(side.country) else {
        return Answer::NotKnown;
    };
    if day < country.first || day > country.last {
        return Answer::NotKnown;
    }
    let on_day = |d: Date| {
        country
            .rows
            .iter()
            .filter(move |r| r.from <= d && d <= r.to)
    };
    if let Some(row) =
        on_day(day).find(|r| r.is_for(side.who) && r.in_part(side.part) == Some(true))
    {
        return Answer::Holiday(row);
    }
    let weekend = country.weekend(side.part, day);
    let is_weekend = |d: Date| weekend.is_some_and(|w| w.days.contains(&d.weekday()));
    if is_weekend(day) {
        return Answer::Weekend;
    }
    if let Some(row) = on_day(day).find(|r| r.is_for(side.who) && r.in_part(side.part).is_none()) {
        return Answer::MaybeOff(row, Doubt::PartOfCountry);
    }
    if let Some(row) = on_day(day).find(|r| r.in_part(side.part) != Some(false)) {
        return Answer::MaybeOff(row, Doubt::OthersAreOff);
    }
    let mine = |r: &&'static Holiday| r.is_for(side.who) && r.in_part(side.part) != Some(false);
    let moves = |r: &&'static Holiday| r.state == State::Expected && MOON.contains(&r.day.as_str());
    let beside = country
        .rows
        .iter()
        .filter(mine)
        .filter(moves)
        .find(|r| r.to.plus(1) == day || day.plus(1) == r.from);
    if let Some(row) = beside {
        return Answer::MaybeOff(row, Doubt::MoonMayMove);
    }
    if country.given_back {
        // Back through the days off that end just before this day.
        let mut before = day.plus(-1);
        while let Some(row) = on_day(before)
            .find(mine)
            .map(Some)
            .or(is_weekend(before).then_some(None))
        {
            if let (Some(row), true) = (row, is_weekend(before)) {
                return Answer::MaybeOff(row, Doubt::GivenBack);
            }
            before = before.plus(-1);
        }
    }
    if weekend.is_some_and(|w| w.half.contains(&day.weekday())) {
        Answer::HalfDay
    } else {
        Answer::Open
    }
}

/// The first day after `after` on which no side is off, and whether that is sure. `None` when a table ends first or a
/// country is not known.
pub fn next_working_day(sides: &[Side<'_>], after: Date) -> Option<(Date, bool)> {
    let mut day = after.plus(1);
    loop {
        let answers = sides.iter().map(|s| day_off(*s, day));
        let (mut off, mut sure) = (false, true);
        for answer in answers {
            match answer {
                Answer::NotKnown => return None,
                Answer::Weekend | Answer::Holiday(_) => off = true,
                Answer::MaybeOff(..) => sure = false,
                Answer::HalfDay | Answer::Open => {}
            }
        }
        if !off {
            return (!sides.is_empty()).then_some((day, sure));
        }
        day = day.plus(1);
    }
}

/// The first and the last day a country's table covers.
pub fn covers(code: &str) -> Option<(Date, Date)> {
    country(code).map(|c| (c.first, c.last))
}

/// A holiday's name in `en`, `ar` or `ur`.
pub fn name(code: &str, day: &str, language: &str) -> Option<&'static str> {
    country(code)?.names.get(day)?.get(language)?.as_str()
}

/// Where it stands that this side is off on this day: who says it, and under which title. `None` when it is not off.
pub fn source(side: Side<'_>, day: Date) -> Option<String> {
    let id = match day_off(side, day) {
        Answer::Holiday(row) => row.sources.first()?,
        Answer::Weekend => country(side.country)?
            .weekend(side.part, day)?
            .sources
            .first()?,
        _ => return None,
    };
    static ALL: OnceLock<Value> = OnceLock::new();
    let all = ALL.get_or_init(|| {
        serde_json::from_str(include_str!("../data/sources.json"))
            .expect("data/sources.json is broken")
    });
    let source = all["sources"].as_array()?.iter().find(|s| s["id"] == *id)?;
    let text = |key: &str| source[key].as_str();
    Some(format!("{}, {}", text("publisher")?, text("title")?))
}

pub fn holidays(code: &str) -> &'static [Holiday] {
    country(code).map_or(&[], |c| &c.rows)
}

impl Holiday {
    fn is_for(&self, who: Who) -> bool {
        let word = match who {
            Who::Private => "private",
            Who::Government => "government",
            Who::Bank => "banks",
        };
        self.who.iter().any(|w| w == "everyone" || w == word)
    }

    /// `None`: only for a part of the country, and the caller does not know the part.
    fn in_part(&self, part: Option<&str>) -> Option<bool> {
        if self.parts.is_empty() {
            return Some(true);
        }
        part.map(|p| self.parts.iter().any(|x| x == p))
    }
}

impl Country {
    fn weekend(&self, part: Option<&str>, day: Date) -> Option<&Weekend> {
        let valid = |w: &&Weekend| w.from.is_none_or(|f| f <= day);
        let own = self
            .weekend
            .iter()
            .filter(valid)
            .find(|w| part.is_some_and(|p| w.parts.iter().any(|x| x == p)));
        own.or_else(|| {
            self.weekend
                .iter()
                .filter(valid)
                .find(|w| w.parts.is_empty())
        })
    }
}

fn country(code: &str) -> Option<&'static Country> {
    static ALL: OnceLock<Vec<Country>> = OnceLock::new();
    let all = ALL.get_or_init(|| {
        TABLES
            .iter()
            .map(|t| read(t).expect("a table in data/days is broken"))
            .collect()
    });
    all.iter().find(|c| c.code == code)
}

/// `None` for a table with anything missing or unknown in it, so that a test finds it and not a user.
fn read(text: &str) -> Option<Country> {
    let v: Value = serde_json::from_str(text).ok()?;
    let year = |at: usize| i32::try_from(v["years"][at].as_i64()?).ok();
    let mut weekend = Vec::new();
    for w in v["weekend"].as_array()? {
        weekend.push(Weekend {
            from: if w["from"].is_null() {
                None
            } else {
                Some(Date::parse(w["from"].as_str()?)?)
            },
            parts: words(&w["where"])?,
            days: words(&w["days"])?
                .iter()
                .map(|d| Weekday::parse(d))
                .collect::<Option<_>>()?,
            half: words(&w["half"])?
                .iter()
                .map(|d| Weekday::parse(d))
                .collect::<Option<_>>()?,
            sources: words(&w["sources"])?,
        });
    }
    let mut rows = Vec::new();
    for r in v["rows"].as_array()? {
        let day = r["day"].as_str()?.to_owned();
        v["days"].get(&day)?;
        rows.push(Holiday {
            from: Date::parse(r["from"].as_str()?)?,
            to: Date::parse(r["to"].as_str()?)?,
            day,
            parts: words(&r["where"])?,
            who: words(&r["who"])?,
            state: match r["state"].as_str()? {
                "fixed" => State::Fixed,
                "announced" => State::Announced,
                "expected" => State::Expected,
                _ => return None,
            },
            why: r["why"].as_str()?.to_owned(),
            sources: words(&r["sources"])?,
        });
    }
    Some(Country {
        code: v["country"].as_str()?.to_owned(),
        first: Date::new(year(0)?, 1, 1)?,
        last: Date::new(year(1)?, 12, 31)?,
        weekend,
        given_back: match v["moved"]["given_back"].as_str()? {
            "yes" | "maybe" => true,
            "no" | "listed" => false,
            _ => return None,
        },
        names: v["days"].clone(),
        rows,
    })
}

/// A list of words; a missing one is empty.
fn words(v: &Value) -> Option<Vec<String>> {
    match v {
        Value::Null => Some(Vec::new()),
        Value::Array(a) => a.iter().map(|x| x.as_str().map(str::to_owned)).collect(),
        _ => None,
    }
}
