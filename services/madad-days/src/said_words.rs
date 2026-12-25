//! What a line names when it speaks of a day, for [`crate::said`]: the reader's facts plus the words beside them that change
//! the day ("next", "before", "the end of"), from the table `said_days.json`. Only words that stand together count: any
//! other word ends the group, so "before the meeting, on Friday" is Friday. The same rules as in the server's
//! `SaidWords.php`.

use std::collections::HashMap;
use std::ops::Range;
use std::sync::OnceLock;

use serde_json::Value;

use crate::date::Weekday;
use crate::said::{Found, Said, table};

const LONGEST: usize = 6;

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum Unit {
    Day,
    Week,
    Month,
    Year,
    Weekend,
}

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum Mod {
    This,
    Next,
    Coming,
    AfterNext,
    Past,
}

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum Part {
    Start,
    Middle,
    End,
}

/// The word that ties a day to what is said about it. `Mein` is the Urdu "in", which also means "within".
#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum Link {
    Before,
    By,
    After,
    Within,
    In,
    Mein,
    From,
    Later,
    Ago,
    DayAfter,
    DayBefore,
}

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum Day {
    Today,
    Tomorrow,
    Yesterday,
    AfterTomorrow,
    Kal,
}

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum Month {
    Of(i32),
    Ramadan,
}

/// A number and its unit: "two weeks".
pub type Length = (i32, Unit);

/// One meaning. `anchored`: something else than a bare length is named.
#[derive(Clone, Default, Debug)]
pub struct Meaning {
    pub weekday: Option<Weekday>,
    /// Day of the month, month, year.
    pub date: Option<(i32, Option<Month>, Option<i32>)>,
    pub day: Option<Day>,
    /// Month and year.
    pub month: Option<(i32, Option<i32>)>,
    pub event: Option<&'static str>,
    pub unit: Option<Unit>,
    pub modifier: Option<Mod>,
    pub part: Option<Part>,
    pub last_day: bool,
    pub length: Option<Length>,
    pub link: Option<Link>,
    pub anchored: bool,
}

#[derive(Clone, Copy, Debug)]
enum What<'a> {
    Fact(&'a Found),
    /// A word of the table; true: it stands after what it belongs to.
    Tag(&'static str, bool),
    Other,
}

#[derive(Clone, Copy, Debug)]
struct Item<'a> {
    what: What<'a>,
    /// What stands before it: 0 nothing, 1 a comma, 2 the end of a sentence.
    gap: u8,
}

impl Item<'_> {
    fn tag(&self) -> &str {
        match self.what {
            What::Fact(f) => &f.kind,
            What::Tag(tag, _) => tag,
            What::Other => "other",
        }
    }
}

struct Token {
    word: String,
    start: usize,
    end: usize,
    gap: u8,
}

/// The words of a language: their tags, and whether they stand after what they belong to.
type Words = HashMap<String, (Vec<&'static str>, bool)>;

/// Each group of words that names a day. None in the list: it does, and it stays unclear.
pub fn read(said: &Said) -> Vec<Option<Meaning>> {
    let behind = table()["relation_stands"][said.lang] == "after";
    let mut out = Vec::new();
    for group in groups(&items(said)) {
        let Some(meaning) = meaning(&group, said) else {
            continue;
        };
        // "Friday or Saturday", "not before Friday", "not on Friday".
        let or = group.beside.contains(&"or");
        let not = group.beside.contains(&"not");
        let not_it = (if behind { group.back } else { group.front }) == "not";
        out.push(
            meaning.filter(|m| {
                !or && !not_it && !(not && m.link.is_some()) && !over(m, said.which_day)
            }),
        );
    }
    out
}

/// Whether a line of the past ("Monday ko bhej diya tha") leaves this day open: not "kal", "last Monday" or "two days ago".
fn over(m: &Meaning, which_day: Option<&str>) -> bool {
    which_day == Some("yesterday")
        && m.day.is_none()
        && m.modifier != Some(Mod::Past)
        && (m.anchored || m.link != Some(Link::Before))
}

/// One kept fact (contract 4.3).
pub fn fact(
    kind: &str,
    value: &Value,
    unit: Option<&str>,
    which_day: Option<&str>,
) -> Option<Meaning> {
    let mut m = Meaning {
        anchored: true,
        ..Meaning::default()
    };
    match kind {
        "weekday" => m.weekday = Some(Weekday::parse(value.as_str()?.get(..3)?)?),
        "day" => {
            m.day = Some(match value.as_str()? {
                "next week" => {
                    (m.unit, m.modifier) = (Some(Unit::Week), Some(Mod::Next));
                    return Some(m);
                }
                "next month" => {
                    (m.unit, m.modifier) = (Some(Unit::Month), Some(Mod::Next));
                    return Some(m);
                }
                "today" => Day::Today,
                "tomorrow" => Day::Tomorrow,
                "yesterday" => Day::Yesterday,
                "day after tomorrow" => Day::AfterTomorrow,
                "kal" => match which_day {
                    Some("tomorrow") => Day::Tomorrow,
                    Some("yesterday") => Day::Yesterday,
                    _ => Day::Kal,
                },
                _ => return None,
            });
        }
        "month" => {
            let month = whole(value).filter(|n| (1..=12).contains(n))?;
            m.month = Some((month, unit.and_then(|u| u.parse().ok())));
        }
        "event" => {
            m.event = Some(match value.as_str()? {
                "eid" => "eid",
                "ramadan" => "ramadan",
                "national day" => "national_day",
                _ => return None,
            });
            m.link = match unit {
                Some("after") => Some(Link::After),
                Some("before") => Some(Link::Before),
                _ => None,
            };
        }
        "date" => {
            // {"day": 15, "month": 1, "year": 2027} in the contract; "15", "15-1", "15-ramadan" and the year as unit in
            // the reader.
            let (day, month, year) = if value.is_object() {
                (
                    value["day"].clone(),
                    value["month"].clone(),
                    whole(&value["year"]),
                )
            } else {
                let text = value
                    .as_str()
                    .map_or_else(|| value.to_string(), str::to_string);
                let (day, month) = text
                    .split_once('-')
                    .map_or((text.as_str(), None), |(d, m)| (d, Some(Value::from(m))));
                (
                    Value::from(day),
                    month.unwrap_or(Value::Null),
                    unit.and_then(|u| u.parse().ok()),
                )
            };
            let month = match &month {
                Value::Null => None,
                Value::String(name) if name == "ramadan" => Some(Month::Ramadan),
                other => Some(Month::Of(whole(other).filter(|n| (1..=12).contains(n))?)),
            };
            let day = whole(&day).filter(|n| (1..=31).contains(n))?;
            m.date = Some((day, month, year));
        }
        _ => return None,
    }
    Some(m)
}

fn whole(value: &Value) -> Option<i32> {
    let number = value
        .as_f64()
        .or_else(|| value.as_str()?.parse::<f64>().ok())?;
    (number.fract() == 0.0 && number.abs() < 100_000.0).then_some(number as i32)
}

/// The line as facts and tags, in order.
fn items<'a>(said: &Said<'a>) -> Vec<Item<'a>> {
    let tokens = tokens(said.text);
    // Feasts are read with the words of the table, which knows which Eid; what belongs to a price stays out.
    let cover: Vec<Option<&Found>> = tokens
        .iter()
        .map(|t| {
            said.facts.iter().find(|f| {
                f.kind != "event" && f.kind != "per" && t.start < f.end && t.end > f.start
            })
        })
        .collect();
    let words = words(said.lang);
    let mut out = Vec::new();
    let mut i = 0;
    while i < tokens.len() {
        let mut gap = tokens[i].gap;
        if let Some((tags, length)) = phrase(&tokens, &cover, i, words, said.lang == "ar") {
            for (tag, after) in tags {
                out.push(Item {
                    what: What::Tag(tag, after),
                    gap,
                });
                gap = 0;
            }
            i += length;
            continue;
        }
        let mut next = i + 1;
        while cover[i].is_some() && next < tokens.len() && same(cover[i], cover[next]) {
            next += 1;
        }
        // The reader of key facts takes "كل جمعة" as one weekday.
        let many = cover[i].is_some_and(|f| match f.kind.as_str() {
            "weekday" => words
                .get(&tokens[i].word)
                .is_some_and(|(tags, _)| *tags == ["every"]),
            "date" => is_range(said, &tokens, &cover, i..next),
            _ => false,
        });
        if many {
            out.push(Item {
                what: What::Tag("every", false),
                gap,
            });
            gap = 0;
        }
        match cover[i] {
            // "15 people" beside a day is no second day.
            Some(f) if f.kind == "number" && counted(said.lang, &tokens, next) => out.push(Item {
                what: What::Other,
                gap,
            }),
            Some(f)
                if f.kind == "day"
                    && matches!(f.value.as_str(), Some("next week" | "next month")) =>
            {
                let unit = if f.value == "next week" {
                    "week"
                } else {
                    "month"
                };
                out.push(Item {
                    what: What::Tag("next", false),
                    gap,
                });
                out.push(Item {
                    what: What::Tag(unit, false),
                    gap: 0,
                });
            }
            Some(f)
                if matches!(
                    f.kind.as_str(),
                    "weekday" | "date" | "day" | "month" | "duration" | "not" | "number"
                ) =>
            {
                out.push(Item {
                    what: What::Fact(f),
                    gap,
                });
            }
            Some(f) if matches!(f.kind.as_str(), "prayer" | "time") => out.push(Item {
                what: What::Tag("daytime", false),
                gap,
            }),
            _ => out.push(Item {
                what: What::Other,
                gap,
            }),
        }
        i = next;
    }
    // "Early Monday" is that Monday, "early next week" a part of the week; "30 minutes on Friday" says how long it takes.
    for i in 0..out.len() {
        let near = |step: isize, over: &[&str]| {
            let mut at = i.checked_add_signed(step);
            while let Some(item) = at.and_then(|n| out.get(n)) {
                if !over.contains(&item.tag()) {
                    return item.tag();
                }
                at = at.and_then(|n| n.checked_add_signed(step));
            }
            ""
        };
        let is_name = |tag: &str| matches!(tag, "weekday" | "date" | "day" | "today");
        let daytime = match out[i].what {
            What::Tag("early", _) => {
                let next = near(1, &["skip", "in", "of", "this", "next", "coming"]);
                let period = matches!(next, "week" | "month" | "year" | "weekend" | "ramadan");
                is_name(next) || (!period && is_name(near(-1, &["skip"])))
            }
            What::Fact(f) if f.kind == "duration" && has_hours(f) => {
                let (before, after) = (near(-1, &["skip", "ko"]), near(1, &["skip", "ko"]));
                (is_name(before) && link(after).is_none())
                    || (is_name(after) && link(before).is_none())
            }
            _ => continue,
        };
        if daytime {
            out[i].what = What::Tag("daytime", false);
        } else if out[i].tag() == "early" {
            out[i].what = What::Tag("start", false);
        }
    }
    // "Last Friday" is one, "ten past five on Monday" is not, and "past the 15th" is no day at all.
    if said.lang != "ar" {
        for i in 0..out.len() {
            let tag = |n: usize| out.get(n).map_or("", Item::tag);
            if tag(i) == "past" && !can_be_last(tag(i + 1)) {
                let day = tag(i + 1) == "skip" && matches!(tag(i + 2), "weekday" | "date");
                out[i].what = if day {
                    What::Tag("since", false)
                } else {
                    What::Other
                };
            }
        }
    }
    out
}

fn has_hours(f: &Found) -> bool {
    matches!(f.unit.as_deref(), Some("minute" | "hour"))
}

/// Is this word one of that kind in the table's `ranges`?
fn joins(lang: &str, kind: &str, word: &str) -> bool {
    let mixed = table()["also_english"]
        .as_array()
        .is_some_and(|l| l.iter().any(|x| x == lang));
    std::iter::once(lang)
        .chain(mixed.then_some("en"))
        .filter_map(|lang| table()["ranges"][kind][lang].as_array())
        .flatten()
        .filter_map(Value::as_str)
        .any(|known| fold(known) == word)
}

/// Does a word that is counted stand here: "people", "boxes"?
fn counted(lang: &str, tokens: &[Token], i: usize) -> bool {
    let word = tokens.get(i).filter(|t| t.gap == 0);
    word.is_some_and(|t| joins(lang, "counted", &t.word))
}

/// "11 to 15 January", "January 11-15", "January 11, 15 and 20": the date in these tokens is one end of more days.
fn is_range(said: &Said, tokens: &[Token], cover: &[Option<&Found>], date: Range<usize>) -> bool {
    let day = |i: usize| {
        let f = (*cover.get(i)?)?;
        whole(&f.value).filter(|n| f.kind == "number" && (1..=31).contains(n))
    };
    let joins = |word: &str| joins(said.lang, "to", word) || joins(said.lang, "and", word);
    let between = |i: usize, signs: &[&str]| {
        let (Some(one), Some(next)) = (tokens.get(i), tokens.get(i + 1)) else {
            return false;
        };
        let text = said.text.chars().skip(one.end).take(next.start - one.end);
        signs.contains(&text.collect::<String>().trim())
    };
    let sign = |i: usize| between(i, &["-", "–", "—", "&"]);
    let comma = |i: usize| between(i, &[",", "،"]);
    let word = |i: usize| cover.get(i).is_some_and(Option::is_none) && joins(&tokens[i].word);
    // Arabic writes the word on to the number: "من 11 ل15 يناير".
    let glued = |i: usize| {
        let Some(word) = tokens.get(i).map(|t| &t.word) else {
            return false;
        };
        let letters: String = word.chars().take_while(|c| c.is_alphabetic()).collect();
        word[letters.len()..].starts_with(char::is_numeric) && joins(&letters)
    };

    if let Some(before) = date.start.checked_sub(1) {
        // "11, 15 January" is two days; the 11 of "Room 11, 15 January" is none.
        let list = comma(before) && (before == 0 || tokens[before].gap > 0);
        if (glued(date.start) || sign(before) || list) && day(before).is_some() {
            return true;
        }
        if word(before) && before.checked_sub(1).and_then(day).is_some() {
            return true;
        }
    }
    let at = date.end + usize::from(word(date.end));
    let joined = at > date.end || sign(date.end - 1) || comma(date.end - 1) || glued(date.end);
    let last = day(at).filter(|_| joined && !counted(said.lang, tokens, at + 1));
    // "On 11 January to 3 people" and "on January 11 and 15 people come" are one day.
    let first = cover[date.start]
        .and_then(|f| fact("date", &f.value, None, None)?.date)
        .map_or(31, |(day, _, _)| day);
    last.is_some_and(|last| last > first)
}

fn can_be_last(tag: &str) -> bool {
    matches!(
        tag,
        "weekday"
            | "date"
            | "month"
            | "duration"
            | "week"
            | "year"
            | "weekend"
            | "ramadan"
            | "eid"
            | "eid_al_fitr"
            | "eid_al_adha"
    )
}

fn same(a: Option<&Found>, b: Option<&Found>) -> bool {
    matches!((a, b), (Some(a), Some(b)) if std::ptr::eq(a, b))
}

fn tokens(text: &str) -> Vec<Token> {
    let letters: Vec<char> = text.chars().collect();
    let inside = |i: usize| letters.get(i).is_some_and(|c| in_word(*c));
    let mut out = Vec::new();
    let (mut i, mut gap) = (0, 0_u8);
    while i < letters.len() {
        if !inside(i) {
            gap = gap.max(match letters[i] {
                '.' | '?' | '!' | ';' | ':' | '؟' | '۔' | '؛' | '…' | '(' | ')' | '\n' => 2,
                ',' | '،' | '–' | '—' => 1,
                _ => 0,
            });
            i += 1;
            continue;
        }
        let start = i;
        while inside(i) || (matches!(letters.get(i), Some('\'' | '’')) && inside(i + 1)) {
            i += 1;
        }
        out.push(Token {
            word: fold(&letters[start..i].iter().collect::<String>()),
            start,
            end: i,
            gap,
        });
        gap = 0;
    }
    out
}

fn is_mark(c: char) -> bool {
    matches!(c, '\u{0640}' | '\u{064B}'..='\u{065F}' | '\u{0670}' | '\u{06D6}'..='\u{06ED}')
}

fn in_word(c: char) -> bool {
    c.is_alphanumeric()
        || is_mark(c)
        || matches!(c, '\u{0300}'..='\u{036F}' | '\u{0610}'..='\u{061A}')
}

/// Small letters, one form for each letter, no vowel marks.
fn fold(word: &str) -> String {
    let same = &table()["letters"];
    let mut out = String::new();
    for c in word.to_lowercase().chars().filter(|c| !is_mark(*c)) {
        match same.get(c.to_string().as_str()).and_then(Value::as_str) {
            Some(other) => out.push_str(other),
            None => out.push(c),
        }
    }
    out
}

fn words(lang: &str) -> &'static Words {
    static ALL: OnceLock<HashMap<String, Words>> = OnceLock::new();
    static NONE: OnceLock<Words> = OnceLock::new();
    let all = ALL.get_or_init(|| {
        let languages = table()["words"].as_object();
        languages
            .into_iter()
            .flatten()
            .map(|(lang, _)| (lang.clone(), words_of(lang)))
            .collect()
    });
    all.get(lang)
        .unwrap_or_else(|| NONE.get_or_init(HashMap::new))
}

fn words_of(lang: &str) -> Words {
    let mut out = Words::new();
    let mixed = table()["also_english"]
        .as_array()
        .is_some_and(|l| l.iter().any(|x| x == lang));
    // People mix: "next week tak". The language's own words win.
    for of in std::iter::once(lang).chain(mixed.then_some("en")) {
        let after = table()["relation_stands"][of] == "after";
        for (tag, phrases) in table()["words"][of].as_object().into_iter().flatten() {
            for phrase in phrases
                .as_array()
                .into_iter()
                .flatten()
                .filter_map(Value::as_str)
            {
                out.entry(fold(phrase))
                    .or_insert_with(|| (tag.split('+').collect(), after));
            }
        }
    }
    out
}

/// The longest phrase of the table that starts here: its tags, and how many words they took. One word never wins over a
/// fact, two or more do ("اسی ہفتے" is this week, not 80 of them), and none may cut a fact in two.
fn phrase(
    tokens: &[Token],
    cover: &[Option<&Found>],
    i: usize,
    words: &Words,
    arabic: bool,
) -> Option<(Vec<(&'static str, bool)>, usize)> {
    let mut starts: Vec<(String, Vec<(&'static str, bool)>)> =
        vec![(tokens[i].word.clone(), vec![])];
    if arabic {
        // و، ب، ل and هال stand inside the word: "لآخر الشهر", "هالأسبوع".
        for _ in 0..2 {
            for (word, tags) in starts.clone() {
                for row in table()["arabic_prefixes"].as_array().into_iter().flatten() {
                    let part = move |n: usize| row[n].as_str().unwrap_or("");
                    let Some(rest) = word.strip_prefix(part(0)).filter(|rest| rest.len() > 2)
                    else {
                        continue;
                    };
                    let mut tags = tags.clone();
                    if !part(1).is_empty() {
                        tags.push((part(1), false));
                    }
                    starts.push((format!("{}{rest}", part(2)), tags));
                }
            }
        }
    }
    'length: for length in (1..=LONGEST.min(tokens.len() - i)).rev() {
        let mut rest = String::new();
        for j in i..i + length {
            let cut = (i > 0 && same(cover[j], cover[i - 1]))
                || cover.get(i + length).is_some_and(|c| same(cover[j], *c));
            if cut || (cover[j].is_some() && length == 1) || (j > i && tokens[j].gap > 0) {
                continue 'length;
            }
            if j > i {
                rest.push(' ');
                rest.push_str(&tokens[j].word);
            }
        }
        for (word, tags) in &starts {
            if let Some((own, after)) = words.get(&format!("{word}{rest}")) {
                let mut all = tags.clone();
                all.extend(own.iter().map(|t| (*t, *after)));
                return Some((all, length));
            }
        }
    }
    None
}

/// Words that stand together, and what touches them: `beside` also over a comma, `front` and `back` only directly.
struct Group<'a> {
    items: Vec<Item<'a>>,
    beside: Vec<&'static str>,
    front: &'static str,
    back: &'static str,
}

fn groups<'a>(items: &[Item<'a>]) -> Vec<Group<'a>> {
    let mut all: Vec<(Group, bool)> = Vec::new();
    let mut now: Vec<Item> = Vec::new();
    let mut front = "";
    let last = Item {
        what: What::Other,
        gap: 2,
    };
    for item in items.iter().chain([&last]) {
        let edge = match item.tag() {
            "or" => "or",
            "not" => "not",
            "other" => "other",
            "then" => "then",
            "daytime" => "daytime",
            _ => "",
        };
        if !now.is_empty() && (!edge.is_empty() || item.gap > 0) {
            let near = if item.gap < 2 { edge } else { "" };
            let group = Group {
                items: std::mem::take(&mut now),
                beside: [front, near]
                    .into_iter()
                    .filter(|e| !e.is_empty())
                    .collect(),
                front,
                back: if item.gap == 0 { edge } else { "" },
            };
            all.push((group, item.gap == 1 && edge.is_empty()));
            front = "";
        }
        if !edge.is_empty() {
            front = edge;
            continue;
        }
        if now.is_empty() && item.gap > 0 {
            front = "";
        }
        now.push(*item);
    }
    // "Friday, the 15th" and "tomorrow, Friday" name one day in two ways.
    let is_name = |tag: &str| matches!(tag, "weekday" | "date" | "day");
    let mut out: Vec<Group> = Vec::new();
    let mut joins = false;
    for (group, comma) in all {
        let tags = group.items.iter().map(Item::tag);
        let mut here = tags.filter(|t| !matches!(*t, "skip" | "of"));
        let name = here.next().filter(|t| is_name(t) && here.next().is_none());
        match (name, out.last_mut()) {
            (Some(name), Some(last))
                if joins
                    && last.items.iter().any(|x| is_name(x.tag()))
                    && last.items.iter().all(|x| x.tag() != name) =>
            {
                last.beside.extend(&group.beside);
                last.items.extend(&group.items);
                last.back = group.back;
            }
            _ => out.push(group),
        }
        joins = comma;
    }
    out
}

/// "The Friday after next", "agle se agle hafte": one word for both. After "is se agle" nobody knows from where.
fn after_next<'a>(items: &[Item<'a>]) -> Vec<Item<'a>> {
    let tag = |i: usize| items.get(i).map_or("", Item::tag);
    let mut out = items.to_vec();
    for (i, item) in items.iter().enumerate() {
        let ends = items.iter().skip(i + 2).all(|x| x.tag() == "skip");
        let (word, length) = match item.what {
            What::Tag("after", false) if ends && matches!(tag(i + 1), "next" | "coming") => {
                ("next2", 2)
            }
            What::Tag("this", _) if tag(i + 1) == "from" && tag(i + 2) == "next" => ("after_it", 3),
            What::Tag("next" | "coming", _) if tag(i + 1) == "from" && tag(i + 2) == "next" => {
                ("next2", 3)
            }
            _ => continue,
        };
        let one = Item {
            what: What::Tag(word, false),
            gap: item.gap,
        };
        out.splice(i..i + length, [one]);
        break;
    }
    out
}

/// What a group names. None: no day. Some(None): a day, and nobody can say which.
fn meaning(group: &Group, said: &Said) -> Option<Option<Meaning>> {
    let items = after_next(&group.items);
    let mut m = Meaning::default();
    let mut mods: Vec<Mod> = Vec::new();
    let mut links: Vec<(Link, bool, usize)> = Vec::new();
    let mut named: Vec<&'static str> = Vec::new();
    let mut single: Option<Unit> = None;
    let mut length: Option<&Found> = None;
    let mut unclear = false;
    for (i, item) in items.iter().enumerate() {
        match item.what {
            What::Fact(f) => match f.kind.as_str() {
                "duration" => {
                    unclear |= length.is_some();
                    length = Some(f);
                }
                "number" => {
                    // "January 2027".
                    let year = whole(&f.value).filter(|y| (2000..=2100).contains(y));
                    let follows = i > 0 && items[i - 1].tag() == "month";
                    match (&mut m.month, year) {
                        (Some(month), Some(_)) if follows => month.1 = year,
                        _ => unclear |= !named.is_empty(),
                    }
                }
                kind => {
                    let read = fact(kind, &f.value, f.unit.as_deref(), said.which_day);
                    unclear |= read.is_none() || f.doubtful;
                    let read = read.unwrap_or_default();
                    match kind {
                        "weekday" => {
                            unclear |= m.weekday.is_some();
                            m.weekday = read.weekday;
                            named.push("weekday");
                        }
                        "date" => {
                            unclear |= m.date.is_some();
                            m.date = read.date;
                            named.push("date");
                        }
                        "day" => {
                            unclear |= m.day.is_some();
                            m.day = read.day;
                            named.push("day");
                        }
                        _ => {
                            unclear |= m.month.is_some();
                            m.month = read.month;
                            named.push("month");
                        }
                    }
                }
            },
            What::Other => {}
            What::Tag(tag, after) => match tag {
                "week" | "month" | "year" | "weekend" => {
                    unclear |=
                        m.unit.is_some() || items.get(i + 1).is_some_and(|x| x.tag() == "ko");
                    m.unit = unit(tag);
                }
                "one_week" | "one_month" | "one_year" => {
                    unclear |= single.is_some();
                    single = unit(&tag[4..]);
                }
                "today" => {
                    unclear |= m.day.is_some_and(|d| d != Day::Today);
                    m.day = Some(Day::Today);
                    named.push("day");
                }
                "eid" | "eid_al_fitr" | "eid_al_adha" | "ramadan" | "national_day" => {
                    unclear |= m.event.is_some();
                    m.event = Some(tag);
                    named.push("event");
                }
                "start" | "middle" | "end" => {
                    unclear |= m.part.is_some();
                    m.part = Some(match tag {
                        "start" => Part::Start,
                        "middle" => Part::Middle,
                        _ => Part::End,
                    });
                }
                "last_day" => m.last_day = true,
                "every" | "working" | "since" | "after_it" => unclear = true,
                _ => {
                    if let Some(word) = modifier(tag) {
                        if !mods.contains(&word) {
                            mods.push(word);
                        }
                    } else if let Some(link) = link(tag) {
                        links.push((link, after, i));
                    }
                }
            },
        }
    }

    if let (Some("ramadan"), Some(date @ (_, None, _))) = (m.event, &mut m.date) {
        date.1 = Some(Month::Ramadan);
        m.event = None;
        named.retain(|n| *n != "event");
    }

    // Which day: the words this, next, coming, last.
    m.modifier = match mods.as_slice() {
        [] => None,
        [word] => Some(*word),
        many if many
            .iter()
            .all(|w| matches!(w, Mod::This | Mod::Next | Mod::Coming)) =>
        {
            Some(Mod::Coming)
        }
        _ => {
            unclear = true;
            None
        }
    };
    let with_month = m.month.is_some()
        || m.event == Some("ramadan")
        || matches!(m.date, Some((_, Some(Month::Ramadan), _)));
    if let Some(unit) = single.filter(|_| !with_month) {
        if m.modifier.is_some() && m.unit.is_none() {
            m.unit = Some(unit);
        } else {
            m.length = Some((1, unit));
        }
    }
    if let Some(f) = length {
        let count = whole(&f.value).filter(|n| (1..=400).contains(n));
        let unit = f.unit.as_deref().and_then(unit);
        unclear |= m.length.is_some()
            || count.is_none()
            || unit.is_none()
            || (f.soft && unit == Some(Unit::Day))
            || has_working(&f.text);
        m.length = Some((count.unwrap_or(1), unit.unwrap_or(Unit::Day)));
    }

    // "Week" alone is no day; "next week" and "the end of the month" are.
    let period = m.unit.is_some_and(|u| {
        u == Unit::Weekend || m.modifier.is_some() || m.part.is_some() || m.last_day
    });
    if period && named.is_empty() {
        named.push("unit");
    }
    m.anchored = !named.is_empty();

    // A link belongs to what follows it, in Urdu to what stands before it.
    let has = |part: &[Item]| {
        part.iter().any(|x| {
            let tag = x.tag();
            !matches!(tag, "skip" | "of" | "ko") && link(tag).is_none() && modifier(tag).is_none()
        })
    };
    let last_word = items.iter().rposition(|x| x.tag() != "skip");
    let mut found: Vec<Link> = Vec::new();
    for (link, after, i) in links {
        if !after && matches!(link, Link::Before | Link::After) {
            // "Friday after the meeting", "Friday after next week": counted from there, not from here. "Friday after lunch"
            // is Friday.
            unclear |= if last_word == Some(i) {
                group.back != "daytime"
            } else {
                let is_day = |tag: &str| matches!(tag, "weekday" | "date" | "day" | "month");
                items[..i].iter().any(|x| is_day(x.tag()))
            };
        }
        let after = after || matches!(link, Link::Later | Link::Ago);
        if has(if after { &items[..i] } else { &items[i + 1..] }) {
            if !found.contains(&link) {
                found.push(link);
            }
        } else if after && matches!(link, Link::Before | Link::After) {
            // "پہلے جمعے" is the first Friday, not a day before it.
            unclear |= m.anchored;
        }
    }
    // "عید سے دو دن پہلے", "aaj se do din baad": the "from" belongs to the count. "Within two weeks from now" is within.
    let has_one = |links: &[Link]| links.iter().any(|l| found.contains(l));
    let counts = has_one(&[Link::Before])
        || (m.length.is_some() && has_one(&[Link::After, Link::Within, Link::Mein]));
    let later = !has_one(&[Link::After, Link::Within]);
    let strong: Vec<Link> = found
        .iter()
        .copied()
        .filter(|l| !matches!(l, Link::By | Link::In | Link::Mein))
        .filter(|l| !(counts && *l == Link::From) && (later || *l != Link::Later))
        .collect();
    unclear |= strong.len() > 1;
    let strong = strong.first().copied();
    // "Within two weeks from today" is within two weeks.
    let within = strong == Some(Link::Within) || (strong.is_none() && found.contains(&Link::Mein));
    if within
        && m.length.is_some()
        && m.day == Some(Day::Today)
        && named.iter().all(|n| *n == "day")
    {
        m.day = None;
        m.anchored = false;
    }

    // "Within 14 days of the invoice", "invoice ke do din baad": counted from something else than today.
    let starts = |word: Option<&Item>, edge: &str, after: bool| {
        let link = matches!(word.map(|w| w.what),
            Some(What::Tag("of" | "from" | "before" | "after", stands)) if stands == after);
        link && matches!(edge, "other" | "then")
    };
    let first = items.iter().find(|x| x.tag() != "skip");
    let elsewhere = starts(last_word.map(|i| &items[i]), group.back, false)
        || starts(first, group.front, true)
        || group.front == "then"
        || group.back == "then";

    if !m.anchored {
        // A bare length is no day: "two weeks" can be how long it takes.
        m.length?;
        m.link = match strong {
            Some(Link::Within) => Some(Link::Within),
            None if m.modifier.is_some_and(|w| w != Mod::Past) => Some(Link::Within),
            Some(Link::After | Link::Later) => Some(Link::After),
            None if found.contains(&Link::In) => Some(Link::After),
            Some(Link::Before | Link::Ago) => Some(Link::Before),
            None if found.contains(&Link::Mein) => Some(Link::Mein),
            _ => None,
        };
        m.link?;
        return Some((!unclear && !elsewhere).then_some(m));
    }
    m.link = strong;
    // "من الأحد" is since or from Sunday.
    if said.lang == "ar" && m.length.is_none() {
        let words: Vec<&str> = items
            .iter()
            .map(Item::tag)
            .filter(|t| *t != "skip")
            .collect();
        let is_day = |tag: &str| matches!(tag, "weekday" | "date" | "day");
        unclear |= words.windows(2).any(|w| w[0] == "of" && is_day(w[1]));
    }
    named.sort_unstable();
    named.dedup();
    let fits = fits(&m, &named, period);
    Some((!unclear && fits).then_some(m))
}

/// Which names of a day may stand together.
fn fits(m: &Meaning, named: &[&str], period: bool) -> bool {
    let whole_month = m.unit == Some(Unit::Month) && !period;
    let together = match named {
        ["unit"] => true,
        ["weekday"] => m.unit.is_none() || (m.unit == Some(Unit::Week) && m.modifier.is_some()),
        ["day"] | ["day", "weekday"] | ["date", "day"] => m.unit.is_none(),
        ["date"] | ["date", "weekday"] => match (m.unit, m.date) {
            (None, _) | (Some(Unit::Month), Some((_, None, _))) => true,
            (Some(Unit::Year), Some((_, Some(Month::Of(_)), _))) => period,
            _ => false,
        },
        ["month"] => m.unit.is_none() || whole_month || (m.unit == Some(Unit::Year) && period),
        ["event"] => m.unit.is_none() || (whole_month && m.event == Some("ramadan")),
        _ => false,
    };
    // The start, middle or end of a day, of a date or of a feast is nothing we can count.
    let whole = (m.part.is_none() && !m.last_day)
        || m.day.is_some()
        || matches!(named, ["unit"] | ["month"]);
    let counted =
        m.length.is_none() || matches!(m.link, Some(Link::Before | Link::After | Link::From));
    together && whole && counted
}

fn unit(name: &str) -> Option<Unit> {
    Some(match name {
        "day" => Unit::Day,
        "week" => Unit::Week,
        "month" => Unit::Month,
        "year" => Unit::Year,
        "weekend" => Unit::Weekend,
        _ => return None,
    })
}

fn modifier(tag: &str) -> Option<Mod> {
    Some(match tag {
        "this" => Mod::This,
        "next" => Mod::Next,
        "coming" => Mod::Coming,
        "next2" => Mod::AfterNext,
        "past" => Mod::Past,
        _ => return None,
    })
}

fn link(tag: &str) -> Option<Link> {
    Some(match tag {
        "before" => Link::Before,
        "by" => Link::By,
        "after" => Link::After,
        "within" => Link::Within,
        "in" => Link::In,
        "mein" => Link::Mein,
        "from" => Link::From,
        "later" => Link::Later,
        "ago" => Link::Ago,
        "day_after" => Link::DayAfter,
        "day_before" => Link::DayBefore,
        _ => return None,
    })
}

/// "Five working days": the days off are not counted here.
fn has_working(text: &str) -> bool {
    text.split_whitespace().any(|word| {
        let word = fold(word);
        ["en", "ar"].iter().any(|lang| {
            words(lang)
                .get(&word)
                .is_some_and(|(tags, _)| tags.first() == Some(&"working"))
        })
    })
}
