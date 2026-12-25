//! What our user reads aloud before both sides say yes: every point of the deal in one short sentence, and one question at the end. The
//! words stand in `data/sentences.json`; code puts the names and the values in, and what comes out has passed the check.

use std::collections::HashSet;

use serde::Deserialize;

use crate::allowed::Allowed;
use crate::check::{Checked, Reason, check, holds_the_words};
use crate::date::Day;
use crate::input::{Lang, Rule, Topic, Worth};
use crate::ready::{Sentence, Slots, whole};
use crate::table::{plain, sentences};
use crate::view::is_name;
use crate::write::{self, Said};

/// So many points at once: nobody keeps more in mind until the question comes.
pub const MAX_POINTS: usize = 6;
/// More words than this in the sentence of one point need a second breath.
pub(crate) const POINT_WORDS: usize = 12;

/// One frozen point of the deal: `items[]` of `agreed.changed` with the value that is read back.
#[derive(Clone, Debug, Deserialize)]
pub struct Point {
    pub item_id: String,
    pub topic: Topic,
    pub value: Worth,
}

/// Why a point is not in the text.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum NotSaid {
    /// Six are said already: it belongs to the next read back.
    More,
    /// Its name or its value cannot be said well, or another point has the same name.
    Unclear,
    /// It would tell a rule of the person. Only for our own user: whoever else learns this knows that there is a rule.
    Private,
}

#[derive(Clone, Debug)]
pub struct LeftOut {
    pub item_id: String,
    pub why: NotSaid,
}

/// A read back. Every point that went in is either in `said` or in `left_out`.
#[derive(Clone, Debug)]
pub struct ReadBack {
    /// The whole text with its meaning, checked. None when no point can be said.
    pub say: Option<Checked>,
    /// The points in it, in the order in which they are said. A yes covers these and no other.
    pub said: Vec<String>,
    pub left_out: Vec<LeftOut>,
    /// No native speaker has read these sentences yet, in the language that is spoken or in the one that is read.
    pub needs_native_check: bool,
}

/// What kind of point it is, for the words around it.
#[derive(Clone, Copy, PartialEq, Eq)]
pub(crate) enum Sort {
    Included,
    NotIncluded,
    OwnPrice,
    /// Other words without a number: "Colour: dark blue".
    Words,
    Value,
}

/// The sentence of one point in both languages.
struct Line<'a> {
    at: usize,
    point: &'a Point,
    sort: Sort,
    text: String,
    meaning: String,
}

/// Writes the read back of these points and checks it: `speak` is the language our user speaks, `read` the one he reads, `today` the day
/// where he is (`2026-12-25`), and `private` holds all rules of the person, as for [`check`].
///
/// At most [`MAX_POINTS`] points are said at once. The others are in `left_out`, each with its reason, and so is every point that
/// cannot be said: a yes to this text is no yes to them.
pub fn read_back(points: &[Point], speak: Lang, read: Lang, today: &str, private: &[Rule]) -> ReadBack {
    let day = Day::read(today);
    let mut left: Vec<(usize, NotSaid)> = Vec::new();
    let mut lines: Vec<Line> = Vec::new();
    for (at, point) in points.iter().enumerate() {
        let sort = sort_of(&point.value);
        let said = |lang| sentence(point, sort, day, lang);
        if sort == Sort::Words && point.value.names.as_ref().is_some_and(|n| holds_the_words(n, private)) {
            left.push((at, NotSaid::Private));
            continue;
        }
        match said(speak).zip(said(read)).filter(|_| is_the_only_one(points, at)) {
            Some((text, meaning)) => lines.push(Line { at, point, sort, text, meaning }),
            None => left.push((at, NotSaid::Unclear)),
        }
    }
    let ask = |lines: &[&Line]| {
        let allowed = lines.iter().fold(Allowed::new(today), |a, l| a.point(&l.point.topic, &l.point.value, l.sort));
        check(&text_of(lines, speak, read), &allowed, private)
    };
    let mut kept: Vec<&Line> = lines.iter().take(MAX_POINTS).collect();
    let mut say = ask(&kept).ok().filter(|_| !kept.is_empty());
    if say.is_none() {
        // One of them may not be said. Each one is tried behind those that may.
        kept.clear();
        for line in lines.iter() {
            if kept.len() == MAX_POINTS {
                break;
            }
            kept.push(line);
            match ask(&kept) {
                Ok(text) => say = Some(text),
                Err(why) => {
                    kept.pop();
                    left.push((line.at, if why == Reason::Private { NotSaid::Private } else { NotSaid::Unclear }));
                }
            }
        }
    }
    let known: HashSet<usize> = kept.iter().map(|l| l.at).chain(left.iter().map(|l| l.0)).collect();
    left.extend(lines.iter().filter(|l| !known.contains(&l.at)).map(|l| (l.at, NotSaid::More)));
    left.sort_by_key(|(at, _)| *at);
    let unread = |l: Lang| sentences().read_back.needs_native_check.split_whitespace().any(|c| c == l.code());
    ReadBack {
        say,
        said: kept.iter().map(|l| l.point.item_id.clone()).collect(),
        left_out: left.into_iter().map(|(at, why)| LeftOut { item_id: points[at].item_id.clone(), why }).collect(),
        needs_native_check: unread(speak) || unread(read),
    }
}

fn text_of(lines: &[&Line], speak: Lang, read: Lang) -> Sentence {
    let t = &sentences().read_back;
    let all = |lang: Lang, points: Vec<&str>| {
        let (start, end) = (t.start.get(lang).as_str(), t.end.get(lang).as_str());
        [vec![start], points, vec![end]].concat().join(" ")
    };
    let meaning = (speak != read).then(|| (read, all(read, lines.iter().map(|l| l.meaning.as_str()).collect())));
    Sentence::read_back(speak, all(speak, lines.iter().map(|l| l.text.as_str()).collect()), meaning, lines.iter().any(|l| l.sort == Sort::Words))
}

/// Two points with one name: nobody would know which of them the value is for. Only the price and the date of the same thing may stand
/// beside each other.
fn is_the_only_one(points: &[Point], at: usize) -> bool {
    let one = &points[at];
    let names = |p: &Point| -> HashSet<String> { p.topic.names.all().map(in_plain).collect() };
    points.iter().enumerate().filter(|(i, _)| *i != at).all(|(_, other)| {
        let same = one.topic.id == other.topic.id || !names(one).is_disjoint(&names(other));
        let words = one.value.kind == "text" || other.value.kind == "text";
        !same || (one.topic.id == other.topic.id && !words && one.value.kind != other.value.kind)
    })
}

fn in_plain(text: &str) -> String {
    text.split_whitespace().map(plain).collect::<Vec<_>>().join(" ")
}

/// "Included", "not included" and "separate price" get our own words, and only when every language that is there says the same.
fn sort_of(value: &Worth) -> Sort {
    if value.kind != "text" {
        return Sort::Value;
    }
    let names: Vec<String> = value.names.iter().flat_map(|n| n.all()).map(in_plain).collect();
    let is = |key: &str| !names.is_empty() && sentences().read_back.sorts.get(key).is_some_and(|list| names.iter().all(|n| list.iter().any(|s| in_plain(s) == *n)));
    [("included", Sort::Included), ("not_included", Sort::NotIncluded), ("own_price", Sort::OwnPrice)].into_iter().find(|(key, _)| is(key)).map_or(Sort::Words, |(_, sort)| sort)
}

/// The point in the words of one language. None when its name or its value cannot be said there, or when it is too long.
fn sentence(point: &Point, sort: Sort, today: Option<Day>, lang: Lang) -> Option<String> {
    let t = &sentences().read_back;
    let mut topic = write::topics(std::slice::from_ref(&point.topic), lang)?;
    let name = point.topic.names.get(lang)?.to_string();
    if lang == Lang::En && write::go_live(&name).is_some() {
        // With its name in it: who listens for the points (`madad-agreed`) does not hear "going live" as "Go live".
        topic = Said { on: format!("for {}", t.go_live), text: t.go_live.clone(), many: false };
    }
    let count = t.is.get(lang);
    let mut slots = Slots::from([("name", name.clone()), ("topic", topic.text), ("for", topic.on), ("is", count.get(topic.many).to_string()), ("has_own", sentences().own_price.get(topic.many).to_string())]);
    let kind = match sort {
        Sort::Included => "included",
        Sort::NotIncluded => "not_included",
        Sort::OwnPrice => "own_price",
        Sort::Words => {
            let words = point.value.names.as_ref()?.get(lang).filter(|n| is_name(n, false))?;
            slots.insert("v", words.to_string());
            "words"
        }
        Sort::Value => {
            let v = write::worth(&point.value, today, lang)?;
            slots.extend([("v", v.text), ("v_is", count.get(v.many).to_string())]);
            if v.kind == "duration" && point.value.unit.as_deref() == Some("installment") { "installment" } else { v.kind }
        }
    };
    // "Delivery date": then no other word for the day.
    let itself = |w: &str| t.itself_words.split(' ').any(|known| plain(known) == plain(w));
    let latin = lang != Lang::En && name.contains(|c: char| c.is_ascii_alphabetic());
    if !latin && (matches!(kind, "number" | "duration" | "time" | "date" | "weekday") || (kind == "month" && lang != Lang::En)) && name.split_whitespace().any(itself) {
        return whole(t.itself.get(lang), &slots, lang, POINT_WORDS);
    }
    let forms = t.points.get(kind)?.get(lang);
    let form = if latin { forms.last() } else { forms.first() };
    whole(form?, &slots, lang, POINT_WORDS)
}
