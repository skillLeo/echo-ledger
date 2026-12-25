//! The answer: this call before the file, what was agreed before what one side said, and "I am not sure" before anything that is not
//! certain.

use std::fmt;
use std::sync::OnceLock;

use madad_say::write::{names as write_names, worth};
use madad_say::{Allowed, Checked, Day, Lang, MAX_WORDS, Part, Rule, Sentence, Topic, Worth, check};
use serde_json::{Value as J, json};

use crate::about::{About, Asks, Kind, Thing, Wants, about};
use crate::input::{Apart, By, Deal, Known, Last, PackTopic, Promise, Question, opens, paper};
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
    /// It is not known here. The web may be asked next; otherwise show this. With `sources` it is known, but only our user may know
    /// it: `say` is the polite sentence and `note` says what is known. Then show this and do not ask the web.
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
    topic: &'a Topic,
    call_deal: Option<&'a Deal>,
    said: Vec<&'a crate::input::Said>,
    file: Option<&'a PackTopic>,
    promise: Option<&'a Promise>,
    /// A line of this call put it inside the price.
    inside: bool,
}

/// One thing that can be told, with the row that tells it.
#[derive(Clone)]
struct Told<'a> {
    key: &'static str,
    from: From,
    part: Part,
    value: Option<Worth>,
    on: Option<String>,
    topic: &'a Topic,
    sources: &'a [J],
    /// False: it is there, but not well enough to tell it. It still stands for its topic, so that nothing older is told in its place.
    sure: bool,
}

impl Told<'_> {
    /// Well enough to tell it, and no tax was named with the price: the number alone would be another price.
    fn is_sure(&self) -> bool {
        let price = self.value.as_ref().is_some_and(|v| Kind::Amount.fits(Some(&v.kind)));
        let mut words = self.sources.iter().flat_map(|p| [p.get("quote"), p.get("text")]).flatten().filter_map(J::as_str);
        self.sure && !(price && words.any(|w| table().says("tax", w)))
    }

    /// The other side may never have seen or said it. `one_person`: everything in the file is about them.
    fn is_ours(&self, one_person: bool) -> bool {
        (self.value.is_some() && self.sources.iter().any(paper)) || (self.from == From::File && !one_person)
    }
}

/// Answers `q` from what is known. `speak` is the language the other side hears, `read` the one our user reads.
pub fn answer(q: &Question, k: &Known, speak: Lang, read: Lang) -> Answer {
    let subjects = subjects(k);
    let ready = k.pack.map(|p| p.things.as_slice()).unwrap_or_default();
    let new: Vec<Thing> = subjects[ready.len()..].iter().map(|s| Thing::new(&s.topic.names, std::iter::empty())).collect();
    let things: Vec<&Thing> = ready.iter().map(|t| &t.1).chain(&new).collect();
    let told = |i: usize, asks: Asks| tell(&subjects[i], asks.wants, asks.by).filter(|t| asks.kind.fits(t.value.as_ref().map(|v| v.kind.as_str())));
    let found: Option<Vec<Told>> = match about(q, k, &things) {
        About::Nothing => return Answer::Nothing,
        About::Unknown => None,
        About::Things { named, .. } if named.len() > MOST_THINGS => None,
        // Whatever the file says about the other one, it is no answer after a line of this call put this one inside.
        About::Things { named, asks } if asks.wants == Wants::Included && named.iter().flatten().any(|i| subjects[*i].inside) => None,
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
    let written = found.filter(|f| !f.is_empty() && f.iter().all(Told::is_sure)).and_then(|f| {
        // Too long for one breath: the days go first, they stand in the proof.
        let mut short = f.clone();
        short.iter_mut().for_each(|t| t.on = None);
        let one_person = k.pack.is_some_and(|p| p.one_person);
        let by = if f.iter().any(|t| t.is_ours(one_person)) { By::Me } else { q.by };
        let of = |f: &[Told]| reply(f, by, k.today, rules, (speak, read));
        Some((from(&f), by, of(&f).or_else(|| of(&short).filter(|_| f.len() > 1))?))
    });
    match written {
        Some((from, by, reply)) if by == q.by => Answer::Found(from, reply),
        Some((_, _, note)) => Answer::NotSure(for_us(note, (speak, read))),
        None => Answer::NotSure(not_sure(q.by, (speak, read))),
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
    let empty = |topic: &'a Topic| Subject { topic, call_deal: None, said: Vec::new(), file: None, promise: None, inside: k.call.includes.contains(&topic.id) };
    if let Some(p) = k.pack {
        let (topics, promises) = p.things.split_at(p.topics.len());
        out.extend(topics.iter().zip(&p.topics).map(|(t, f)| Subject { file: Some(f), ..empty(&t.0) }));
        out.extend(promises.iter().zip(&p.promises).map(|(t, p)| Subject { promise: Some(p), ..empty(&t.0) }));
    }
    let at = |out: &mut Vec<Subject<'a>>, topic: &'a Topic| match out.iter().position(|s| s.topic.id == topic.id) {
        Some(i) => i,
        None => {
            out.push(empty(topic));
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
fn tell<'a>(s: &Subject<'a>, wants: Wants, by: Option<By>) -> Option<Told<'a>> {
    let told = |key, from, part, value: &Worth, on, sources: &'a [J]| Told { key, from, part, value: Some(value.clone()), on, topic: s.topic, sources, sure: true };
    let agreed = |d: &'a Deal, from| {
        let key = deal_row(&d.value).filter(|_| opens(&d.proof))?;
        Some(Told { sure: d.tax.is_null(), ..told(key, from, Part::Agreed, &d.value, d.at.clone(), &d.proof) })
    };
    let apart = |a: &'a Apart| {
        let key = match a.how.as_str() {
            "own_price" => "apart.own_price",
            "not_included" => "apart.not_included",
            _ => return None,
        };
        opens(&a.proof).then(|| Told { key, from: From::File, part: Part::Page, value: None, on: None, topic: s.topic, sources: &a.proof, sure: !s.inside })
    };
    let fits = |side: By| by.is_none_or(|b| b == side);
    let last = s.file.and_then(|f| f.last.as_ref());
    // Called off: nothing older counts any more, and there is no sentence for it yet. Only this call can say something new.
    let off = last.filter(|l| l.status == "cancelled");
    let stands = |d: &&'a Deal| off.is_none_or(|l| d.at.as_deref().and_then(parts) > l.at.as_deref().and_then(parts) && l.at.is_some());
    let deal = || s.call_deal.and_then(|d| agreed(d, From::Call)).or_else(|| s.file?.deal.as_ref().filter(stands).and_then(|d| agreed(d, From::File)));
    let separate = || s.file?.apart.as_ref().and_then(apart);
    if wants == Wants::Included {
        // A price that one side named does not say what is inside it. After a line of this call put it inside, no older price of its
        // own says that it is not.
        return separate().or_else(|| deal().map(|t| Told { sure: t.sure && !s.inside, ..t }));
    }
    let said = || {
        let last = s.said.iter().rev().find(|v| fits(v.side) && opens(&v.proof) && deal_row(&v.value).is_some())?;
        let (key, part) = match last.side {
            By::Them => ("they.call", Part::Before),
            By::Me => ("we.call", Part::Ours),
        };
        Some(Told { sure: last.tax.is_null(), ..told(key, From::Call, part, &last.value, None, &last.proof) })
    };
    // Whatever its state is, it is told as said and never as agreed. "About 800" is not told: no sentence may say "about", and 800
    // alone is more than was said.
    let told_before = || {
        let l: &Last = last.filter(|l| !l.soft && matches!(l.status.as_str(), "said" | "offered" | "accepted" | "agreed"))?;
        let value = l.value.as_ref().filter(|v| deal_row(v).is_some() && opens(&l.proof) && l.at.as_deref().and_then(parts).is_some())?;
        let (key, part) = match l.by {
            Some(By::Them) => ("they.file", Part::Theirs),
            Some(By::Me) => ("we.file", Part::Ours),
            None => ("paper.file", Part::Page),
        };
        // Without a speaker it is a paper only when a paper is its proof. Otherwise nobody knows who said it.
        let sure = l.tax.is_null() && (l.by.is_some() || l.proof.iter().all(paper));
        l.by.map_or(by.is_none(), fits).then(|| Told { sure, ..told(key, From::File, part, value, l.at.clone(), &l.proof) })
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
    if off.is_some() {
        return first;
    }
    first.or_else(told_before).or_else(promised).or_else(separate)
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
    let first = line(if note { read } else { speak })?;
    if first.split_whitespace().count() > MAX_WORDS {
        return None; // the check would say the same, after ten times the work
    }
    let sentence = if note { Sentence::from_table(read, first) } else { with_meaning(speak, first, read, line(read)?) };
    let checked = check(&sentence, &allowed, rules).ok()?;
    let mut out = Reply { sources: told.iter().flat_map(|t| t.sources).cloned().collect(), ..Reply::default() };
    out.finish(checked, note, told.iter().map(|t| t.key), (speak, read));
    Some(out)
}

/// "I am not sure" for one who asks, and for the two languages of the call.
struct Ready {
    by: By,
    langs: (Lang, Lang),
    reply: Reply,
}

/// The same few sentences for every question, without a value that a rule could forbid: they are checked once.
pub fn not_sure(by: By, langs: (Lang, Lang)) -> Reply {
    const ALL: [Lang; 3] = [Lang::En, Lang::Ar, Lang::Ur];
    static READY: OnceLock<Vec<Ready>> = OnceLock::new();
    let ready = READY.get_or_init(|| {
        let pairs = ALL.iter().flat_map(|speak| ALL.iter().map(move |read| (*speak, *read)));
        pairs.flat_map(|langs| [By::Me, By::Them].map(|by| Ready { by, langs, reply: write_not_sure(by, langs) })).collect()
    });
    ready.iter().find(|r| r.by == by && r.langs == langs).map(|r| r.reply.clone()).unwrap_or_default()
}

/// The other side hears that our user will check it first. Our user reads what is known, with its proof.
fn for_us(note: Reply, langs: (Lang, Lang)) -> Reply {
    let polite = not_sure(By::Them, langs);
    let keys = polite.keys.iter().chain(&note.keys).copied().collect();
    Reply { say: polite.say, keys, needs_native_check: polite.needs_native_check || note.needs_native_check, ..note }
}

fn write_not_sure(by: By, (speak, read): (Lang, Lang)) -> Reply {
    let mut out = Reply::default();
    let text = |lang, note| table().row("not_sure", note).text.get(lang).to_string();
    let passes = |s: Sentence| check(&s, &Allowed::new(""), &[]).ok();
    // Our user reads what to do, and gets the polite sentence for it when the other side waits.
    let note = passes(Sentence::from_table(read, text(read, true)));
    let say = (by == By::Them).then(|| passes(with_meaning(speak, text(speak, false), read, text(read, false)))).flatten();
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
    let topic = std::slice::from_ref(t.topic);
    let Some(value) = &t.value else { return a.apart(t.topic) };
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
    fn not_sure_has_its_sentences_in_every_pair_of_languages() {
        for (speak, read) in [Lang::En, Lang::Ar, Lang::Ur].iter().flat_map(|s| [Lang::En, Lang::Ar, Lang::Ur].map(|r| (*s, r))) {
            let (me, them) = (not_sure(By::Me, (speak, read)), not_sure(By::Them, (speak, read)));
            assert!(me.note.is_some() && me.say.is_none() && them.note.is_some() && them.say.is_some());
        }
    }

    #[test]
    fn nothing_prints_a_word_or_a_value() {
        let r = Reply { keys: vec!["deal.count"], ..Reply::default() };
        assert_eq!(format!("{:?}", Answer::Found(From::File, r)), "Found(File, Reply(deal.count, 0 sources))");
    }
}
