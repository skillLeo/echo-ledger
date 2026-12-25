//! The answer: this call before the file, what was agreed before what one side said, and "I am not sure" before anything that is not
//! certain.

use std::fmt;

use madad_say::write::{names as write_names, worth};
use madad_say::{Allowed, Checked, Day, Lang, Part, Rule, Sentence, Topic, Worth, check};
use serde_json::{Value as J, json};

use crate::about::{About, Asks, Thing, Wants, about};
use crate::input::{Apart, By, Deal, Known, Last, PackTopic, Promise, Question, opens};
use crate::table::table;

/// More than two things in one question are too much for one sentence.
const MOST_THINGS: usize = 2;

/// Where an answer comes from.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum From {
    Call,
    File,
}

/// What a question gets.
#[derive(Clone)]
pub enum Answer {
    /// Show nothing: it was no question for these facts. An offer, small talk, or a question about a limit, which is the same whether
    /// there is one or not.
    Nothing,
    /// The answer, and from where: from the call when both have a part in it.
    Found(From, Reply),
    /// It is not known here. The web may be asked next; otherwise show this.
    NotSure(Reply),
}

/// One answer. What the other side asked has `say`, with its meaning; what our user typed has only `note`, in the language they read.
#[derive(Clone, Default)]
pub struct Reply {
    pub say: Option<Checked>,
    pub note: Option<Checked>,
    /// The proof, entry by entry as it stands in the pack and in the call.
    pub sources: Vec<J>,
    /// The rows of `data/answers.json` it was written with, for counting. Never a word or a value.
    pub keys: Vec<&'static str>,
    /// No native speaker has read one of these rows yet.
    pub needs_native_check: bool,
}

impl fmt::Debug for Reply {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "Reply({}, {} sources)", self.keys.join("+"), self.sources.len())
    }
}

impl fmt::Debug for Answer {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Answer::Nothing => f.write_str("Nothing"),
            Answer::Found(from, reply) => write!(f, "Found({from:?}, {reply:?})"),
            Answer::NotSure(reply) => write!(f, "NotSure({reply:?})"),
        }
    }
}

/// Everything that is known about one topic, from the call and from the file.
struct Subject<'a> {
    topic: Topic,
    call_deal: Option<&'a Deal>,
    said: Vec<&'a crate::input::Said>,
    file: Option<&'a PackTopic>,
    promise: Option<&'a Promise>,
}

/// One thing that can be told, with the row that tells it.
#[derive(Clone)]
struct Told {
    key: &'static str,
    from: From,
    part: Part,
    value: Option<Worth>,
    on: Option<String>,
    topic: Topic,
    sources: Vec<J>,
}

/// Answers `q` from what is known. `speak` is the language the other side hears, `read` the one our user reads.
pub fn answer(q: &Question, k: &Known, speak: Lang, read: Lang) -> Answer {
    let subjects = subjects(k);
    let things: Vec<Thing> = subjects.iter().map(|s| Thing::new(&s.topic.names, s.file.iter().flat_map(|f| f.words.values().flatten()))).collect();
    let told = |i: usize, asks: Asks| tell(&subjects[i], asks.wants, asks.by).filter(|t| asks.kind.fits(t.value.as_ref().map(|v| v.kind.as_str())));
    let found: Option<Vec<Told>> = match about(q, k, &things) {
        About::Nothing => return Answer::Nothing,
        About::Unknown => None,
        About::Things { named, .. } if named.len() > MOST_THINGS => None,
        // "Is the app in the price of the website?" asks about the one that is apart.
        About::Things { named, asks } if asks.wants == Wants::Included => {
            let all: Vec<Told> = named.iter().flatten().filter_map(|i| tell(&subjects[*i], Wants::Included, asks.by)).collect();
            let apart = |t: &Told| t.key.starts_with("apart");
            match all.iter().filter(|t| apart(t)).count() {
                0 if all.len() == named.len() => Some(all),
                1 => Some(all.into_iter().filter(apart).collect()),
                _ => None,
            }
        }
        // Two things with the same name: only when one of them alone has something to tell.
        About::Things { named, asks } => named.iter().map(|same| only(same.iter().filter_map(|i| told(*i, asks)))).collect(),
        About::Open { hint: Some(id), asks } => subjects.iter().position(|s| s.topic.id == id).and_then(|i| told(i, asks)).map(|t| vec![t]),
        About::Open { hint: None, asks } => only((0..subjects.len()).filter_map(|i| told(i, asks))).map(|t| vec![t]),
    };
    let rules: &[Rule] = k.pack.map(|p| p.private.rules.as_slice()).unwrap_or_default();
    let written = found.filter(|f| !f.is_empty()).and_then(|f| {
        // Too long for one breath: the days go first, they stand in the proof.
        let mut short = f.clone();
        short.iter_mut().for_each(|t| t.on = None);
        let of = |f: &[Told]| reply(f, q.by, k.today, rules, (speak, read));
        Some((from(&f), of(&f).or_else(|| of(&short).filter(|_| f.len() > 1))?))
    });
    match written {
        Some((from, reply)) => Answer::Found(from, reply),
        None => Answer::NotSure(not_sure(q.by, k.today, rules, (speak, read))),
    }
}

fn only<T>(mut all: impl Iterator<Item = T>) -> Option<T> {
    all.next().filter(|_| all.next().is_none())
}

fn from(told: &[Told]) -> From {
    if told.iter().any(|t| t.from == From::Call) { From::Call } else { From::File }
}

fn subjects<'a>(k: &Known<'a>) -> Vec<Subject<'a>> {
    let mut out: Vec<Subject<'a>> = Vec::new();
    let empty = |topic: Topic| Subject { topic, call_deal: None, said: Vec::new(), file: None, promise: None };
    for f in k.pack.iter().flat_map(|p| &p.topics) {
        out.push(Subject { file: Some(f), ..empty(Topic { id: f.id.clone(), names: f.names.clone() }) });
    }
    for p in k.pack.iter().flat_map(|p| &p.promises) {
        out.push(Subject { promise: Some(p), ..empty(Topic { id: p.id.clone(), names: p.what.clone() }) });
    }
    let at = |out: &mut Vec<Subject<'a>>, topic: &Topic| match out.iter().position(|s| s.topic.id == topic.id) {
        Some(i) => i,
        None => {
            out.push(empty(topic.clone()));
            out.len() - 1
        }
    };
    for item in &k.call.agreed {
        let i = at(&mut out, &item.topic);
        out[i].call_deal = item.deal.as_ref();
    }
    for said in k.call.said.iter().filter(|s| !s.asked) {
        let i = at(&mut out, &said.topic);
        out[i].said.push(said);
    }
    out
}

/// What can be told about one subject. The order is the rule: what both agreed in this call, what both agreed before, what was said in
/// this call, what one side said before, that it is apart.
fn tell(s: &Subject, wants: Wants, by: Option<By>) -> Option<Told> {
    let told = |key, from, part, value: &Worth, on, sources: &[J]| Told { key, from, part, value: Some(value.clone()), on, topic: s.topic.clone(), sources: sources.to_vec() };
    let agreed = |d: &Deal, from| (opens(&d.proof) && deal_row(&d.value).is_some()).then(|| told(deal_row(&d.value).unwrap_or_default(), from, Part::Agreed, &d.value, d.at.clone(), &d.proof));
    let apart = |a: &Apart| {
        let key = match a.how.as_str() {
            "own_price" => "apart.own_price",
            "not_included" => "apart.not_included",
            _ => return None,
        };
        opens(&a.proof).then(|| Told { key, from: From::File, part: Part::Page, value: None, on: None, topic: s.topic.clone(), sources: a.proof.clone() })
    };
    let fits = |side: By| by.is_none_or(|b| b == side);
    let deal = || s.call_deal.and_then(|d| agreed(d, From::Call)).or_else(|| s.file?.deal.as_ref().and_then(|d| agreed(d, From::File)));
    let separate = || s.file?.apart.as_ref().and_then(apart);
    if wants == Wants::Included {
        // A price that one side named does not say what is inside it.
        return separate().or_else(deal);
    }
    let said = || {
        let last = s.said.iter().rev().find(|v| fits(v.side) && opens(&v.proof) && deal_row(&v.value).is_some())?;
        Some(match last.side {
            By::Them => told("they.call", From::Call, Part::Before, &last.value, None, &last.proof),
            By::Me => told("we.call", From::Call, Part::Ours, &last.value, None, &last.proof),
        })
    };
    let last = || {
        let l: &Last = s.file?.last.as_ref().filter(|l| fits(l.by) && opens(&l.proof) && l.at.as_deref().and_then(parts).is_some() && deal_row(&l.value).is_some())?;
        Some(match l.by {
            By::Them => told("they.file", From::File, Part::Theirs, &l.value, l.at.clone(), &l.proof),
            By::Me => told("we.file", From::File, Part::Ours, &l.value, l.at.clone(), &l.proof),
        })
    };
    let promised = || {
        let p = s.promise.filter(|p| fits(p.by) && opens(&p.proof))?;
        let due = day_of(&p.due)?;
        Some(match p.by {
            By::Them => told("they.file", From::File, Part::Theirs, &due, None, &p.proof),
            By::Me => told("we.file", From::File, Part::Ours, &due, None, &p.proof),
        })
    };
    // "What did I just say?" asks for their words, not for what was agreed.
    let first = if by.is_some() { said().or_else(deal) } else { deal().or_else(said) };
    first.or_else(last).or_else(promised).or_else(separate)
}

/// Year, month and day of `2026-12-01T15:12:00+03:00`. None when there is no such day.
fn parts(at: &str) -> Option<(i32, u32, u32)> {
    Day::read(at)?;
    let mut p = at.get(..10)?.split('-');
    Some((p.next()?.parse().ok()?, p.next()?.parse().ok()?, p.next()?.parse().ok()?))
}

/// A day as a value of the pack.
fn day_of(at: &str) -> Option<Worth> {
    let (y, m, d) = parts(at)?;
    serde_json::from_value(json!({"kind": "date", "value": {"day": d, "month": m, "year": y}})).ok()
}

/// The row for what was agreed, by the kind of its value. None for a kind that has no sentence.
fn deal_row(w: &Worth) -> Option<&'static str> {
    Some(match w.kind.as_str() {
        "amount" | "percent" | "number" | "duration" => "deal.count",
        "date" => "deal.date",
        "weekday" => "deal.weekday",
        "month" => "deal.month",
        "time" => "deal.time",
        _ => return None,
    })
}

// ---------------------------------------------------------------- writing

fn reply(told: &[Told], by: By, today: &str, rules: &[Rule], (speak, read): (Lang, Lang)) -> Option<Reply> {
    let note = by == By::Me;
    let line = |lang: Lang| told.iter().map(|t| write(t, note, lang, today)).collect::<Option<Vec<_>>>().map(|l| l.join(" "));
    let allowed = told.iter().fold(Allowed::new(today), |a, t| allow(a, t, note));
    let sentence = if note { Sentence::from_table(read, line(read)?) } else { with_meaning(speak, line(speak)?, read, line(read)?) };
    let checked = check(&sentence, &allowed, rules).ok()?;
    let mut out = Reply { sources: told.iter().flat_map(|t| t.sources.clone()).collect(), ..Reply::default() };
    out.finish(checked, note, told.iter().map(|t| t.key), (speak, read));
    Some(out)
}

fn not_sure(by: By, today: &str, rules: &[Rule], (speak, read): (Lang, Lang)) -> Reply {
    let mut out = Reply::default();
    let text = |lang, note| table().row("not_sure", note).text.get(lang).to_string();
    // Our user reads what to do, and gets the polite sentence for it when the other side waits.
    let note = check(&Sentence::from_table(read, text(read, true)), &Allowed::new(today), rules).ok();
    let say = (by == By::Them).then(|| check(&with_meaning(speak, text(speak, false), read, text(read, false)), &Allowed::new(today), rules).ok()).flatten();
    for (checked, is_note) in [(note, true), (say, false)] {
        if let Some(c) = checked {
            out.finish(c, is_note, std::iter::once("not_sure"), (speak, read));
        }
    }
    out
}

fn with_meaning(speak: Lang, text: String, read: Lang, meaning: String) -> Sentence {
    let s = Sentence::from_table(speak, text);
    if speak == read { s } else { s.with_meaning(read, meaning) }
}

impl Reply {
    fn finish(&mut self, checked: Checked, note: bool, keys: impl Iterator<Item = &'static str>, (speak, read): (Lang, Lang)) {
        for key in keys {
            let row = table().row(key, note);
            let unread = |l: Lang| row.needs_native_check.split_whitespace().any(|c| c == l.code());
            self.needs_native_check |= unread(read) || (!note && unread(speak));
            if !self.keys.contains(&key) {
                self.keys.push(key);
            }
        }
        *(if note { &mut self.note } else { &mut self.say }) = Some(checked);
    }
}

/// What the check has to know about this value: its part, and what it was said for.
fn allow(a: Allowed, t: &Told, note: bool) -> Allowed {
    let topic = std::slice::from_ref(&t.topic);
    let Some(value) = &t.value else { return a.apart(&t.topic) };
    // In a note "they said" speaks of the other side, and in a sentence "you said" speaks to it.
    let part = if note && matches!(t.part, Part::Theirs | Part::Before) { Part::Page } else { t.part };
    let a = a.value_for(part, value, topic);
    match t.on.as_deref().and_then(day_of) {
        Some(day) => a.value_for(if part == Part::Agreed { Part::AgreedOn } else { part }, &day, if part == Part::Agreed { &[] } else { topic }),
        None => a,
    }
}

/// One row with its values. None when something in it cannot be said well in this language.
fn write(t: &Told, note: bool, lang: Lang, today: &str) -> Option<String> {
    let tab = table();
    let now = Day::read(today);
    let name = write_names(&[&t.topic.names], lang)?;
    let mut slots: Vec<(&str, String)> = vec![("topic", name.text), ("for", name.on), ("has", tab.has.get(name.many).to_string())];
    if let Some(v) = &t.value {
        let v = worth(v, now, lang)?;
        slots.extend([("v", v.text), ("set", tab.set.get(v.many).to_string()), ("told", tab.told.get(v.many).to_string())]);
    }
    // Two days in one sentence are one too many.
    let a_day = t.value.as_ref().is_some_and(|v| matches!(v.kind.as_str(), "date" | "weekday" | "month"));
    let on = match (t.from, &t.on) {
        _ if a_day => None,
        (From::Call, _) => Some(tab.on.call.get(lang).to_string()),
        (From::File, Some(at)) if parts(at) == parts(today) => Some(tab.on.today.get(lang).to_string()),
        (From::File, Some(at)) => Some(tab.on.date.get(lang).replace("{date}", &past(at, today, lang)?)),
        _ => None,
    };
    slots.extend(on.map(|on| ("on", on)));
    fill(tab.row(t.key, note).text.get(lang), &slots, lang)
}

/// "1 December", and with its year when that would not be clear without it.
fn past(at: &str, today: &str, lang: Lang) -> Option<String> {
    let (y, m, d) = parts(at)?;
    let near = parts(today).is_none_or(|t| ((t.0 - y) * 12 + t.1 as i32 - m as i32).abs() < 10);
    let text = worth(&serde_json::from_value(json!({"kind": "date", "value": {"day": d, "month": m}})).ok()?, None, lang)?.text;
    Some(if near { text } else { format!("{text} {y}") })
}

fn fill(form: &str, slots: &[(&str, String)], lang: Lang) -> Option<String> {
    let mut out = String::new();
    let mut rest = form;
    while let Some((before, after)) = rest.split_once('{') {
        let (key, tail) = after.split_once('}')?;
        out.push_str(before);
        match slots.iter().find(|(k, _)| *k == key.trim_end_matches('?')) {
            Some((_, value)) => out.push_str(value),
            None if key.ends_with('?') => {}
            None => return None,
        }
        rest = tail;
    }
    out.push_str(rest);
    let mut text = out.split_whitespace().collect::<Vec<_>>().join(" ");
    for mark in ['.', ',', '?', '؟', '۔', '،'] {
        text = text.replace(&format!(" {mark}"), &mark.to_string());
    }
    // A screen that takes the direction from the first letter would turn such a line around.
    if lang != Lang::En && text.starts_with(|c: char| c.is_numeric() || c.is_ascii_alphabetic()) {
        return None;
    }
    let mut letters = text.chars();
    let first = letters.next()?;
    Some(if lang == Lang::En { first.to_ascii_uppercase().to_string() + letters.as_str() } else { text })
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_missing_value_gives_no_sentence_and_a_missing_day_leaves_no_gap() {
        let slots = [("v", "5,000 riyals".to_string()), ("for", "for the website".to_string())];
        assert_eq!(fill("We agreed {v} {for} {on?}.", &slots, Lang::En).as_deref(), Some("We agreed 5,000 riyals for the website."));
        assert_eq!(fill("{topic} has it.", &slots, Lang::En), None);
        assert_eq!(fill("{v} طے", &slots, Lang::Ur), None);
    }

    #[test]
    fn the_year_stands_there_only_when_it_is_needed() {
        let of = |day: &str| past(day, "2026-12-25", Lang::En);
        assert_eq!(of("2026-12-01").as_deref(), Some("1 December"));
        assert_eq!(of("2025-12-01").as_deref(), Some("1 December 2025"));
    }

    #[test]
    fn nothing_prints_a_word_or_a_value() {
        let r = Reply { keys: vec!["deal.count"], ..Reply::default() };
        assert_eq!(format!("{:?}", Answer::Found(From::File, r)), "Found(File, Reply(deal.count, 0 sources))");
    }
}
