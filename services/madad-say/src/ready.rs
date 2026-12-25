//! The finished sentences of a card. Every word stands in `data/sentences.json`; code puts the values in.

use std::collections::{HashMap, HashSet};
use std::fmt;

use crate::date::Day;
use crate::input::{Card, Lang, When};
use crate::table::{Row, sentences};
use crate::write;

/// More words than this need a second breath.
pub const MAX_WORDS: usize = 22;

/// A sentence for our user to say, and what it means in the language he reads.
#[derive(Clone)]
pub struct Sentence {
    lang: Lang,
    text: String,
    meaning: Option<(Lang, String)>,
    by: By,
}

/// Who chose the words of a sentence.
#[derive(Clone, Copy, PartialEq, Eq)]
enum By {
    /// A model, a person, anybody.
    Anybody,
    /// The caller, in a table that is checked in.
    Table,
    /// The table of this crate, unchanged.
    Here,
    /// The same, for the points of the deal one after the other. `free`: a value in it is said in words that nobody here chose.
    ReadBack { free: bool },
}

impl Sentence {
    /// A sentence that a model or anybody else wrote.
    pub fn new(lang: Lang, text: impl Into<String>) -> Sentence {
        Sentence { lang, text: text.into(), meaning: None, by: By::Anybody }
    }

    /// A sentence that code filled from a table that is checked in: "You said {value} for {topic}". Never for words that a model wrote,
    /// and its meaning must come from the table too. It may be shown also when the person has a rule without a number ("never on a
    /// Friday"), for its words were chosen before anybody knew the rule. Every other guard looks at it as at any sentence: no number of
    /// a rule, no value that was not allowed (a doubtful one never is), no days counted, no words that speak of a limit.
    pub fn from_table(lang: Lang, text: impl Into<String>) -> Sentence {
        Sentence { by: By::Table, ..Sentence::new(lang, text) }
    }

    pub fn with_meaning(mut self, lang: Lang, text: impl Into<String>) -> Sentence {
        self.meaning = Some((lang, text.into()));
        if matches!(self.by, By::Here | By::ReadBack { .. }) {
            self.by = By::Anybody;
        }
        self
    }

    pub fn lang(&self) -> Lang {
        self.lang
    }

    pub fn text(&self) -> &str {
        &self.text
    }

    pub fn meaning(&self) -> Option<(Lang, &str)> {
        self.meaning.as_ref().map(|(lang, text)| (*lang, text.as_str()))
    }

    /// The points of the deal, as this crate wrote them.
    pub(crate) fn read_back(lang: Lang, text: String, meaning: Option<(Lang, String)>, free: bool) -> Sentence {
        Sentence { lang, text, meaning, by: By::ReadBack { free } }
    }

    pub(crate) fn is_from_table(&self) -> bool {
        !matches!(self.by, By::Anybody | By::ReadBack { free: true })
    }

    pub(crate) fn is_read_back(&self) -> bool {
        matches!(self.by, By::ReadBack { .. })
    }
}

impl fmt::Debug for Sentence {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "Sentence({})", self.lang.code())
    }
}

/// One wording for a card.
#[derive(Clone, Debug)]
pub struct Ready {
    /// `deal.keep`: the row of the table, for counting and for the native check.
    pub key: &'static str,
    pub say: Sentence,
    /// No native speaker has read this row yet, in the language that is spoken or in the one that is read.
    pub needs_native_check: bool,
}

/// All wordings for the card, the best one first. `speak` is the language our user speaks, `read` the one he reads, `today` the day
/// where he is (`2026-12-25`).
///
/// They are written from the values of this card. When the same card comes once more with another day as `better`, ask again: a kept
/// sentence would name the old day.
///
/// Empty for a private card: a sentence about the person's own rule would tell the other side that there is one. Empty also for a card
/// that needs no answer (checks 7 and 9). Take the first one that passes [`crate::check`], and the next one for "Another".
pub fn ready(card: &Card, speak: Lang, read: Lang, today: &str) -> Vec<Ready> {
    if card.is_private() {
        return Vec::new();
    }
    let today = Day::read(today);
    let (said, meant) = (slots(card, speak, today), slots(card, read, today));
    let there = |key: &str| said.contains_key(key) && meant.contains_key(key);
    let facts = facts(card, &there);
    let check = if card.check == 8 && !facts.contains("clock") && !facts.contains("number") { 0 } else { card.check };
    let fits = |when: &str| when.split_whitespace().all(|w| w.strip_prefix('!').map_or_else(|| facts.contains(w), |w| !facts.contains(w)));
    rows(check).filter(|r| fits(&r.when)).filter_map(|r| sentence(r, (speak, &said), (read, &meant))).collect()
}

/// For "inshallah" and "we will see", when no day was said.
pub fn soft_yes(speak: Lang, read: Lang) -> Vec<Ready> {
    let none = HashMap::new();
    rows(0).filter_map(|r| sentence(r, (speak, &none), (read, &none))).collect()
}

fn rows(check: u8) -> impl Iterator<Item = &'static Row> {
    sentences().sentences.iter().filter(move |r| r.check == check)
}

pub(crate) type Slots = HashMap<&'static str, String>;

fn sentence(row: &'static Row, (speak, said): (Lang, &Slots), (read, meant): (Lang, &Slots)) -> Option<Ready> {
    let text = fill(row.text.get(speak), said, speak)?;
    // Both languages must have it: a meaning that is missing would leave our user alone with the words.
    let meaning = fill(row.text.get(read), meant, read)?;
    let unread = |l: Lang| row.needs_native_check.split_whitespace().any(|c| c == l.code());
    let say = Sentence { lang: speak, text, meaning: (speak != read).then_some((read, meaning)), by: By::Here };
    Some(Ready { key: &row.key, say, needs_native_check: unread(speak) || unread(read) })
}

/// The form with its values. None when a needed one is missing.
pub(crate) fn put_in(form: &str, slots: &Slots) -> Option<String> {
    let mut out = String::new();
    let mut rest = form;
    while let Some((before, after)) = rest.split_once('{') {
        let (key, tail) = after.split_once('}')?;
        out.push_str(before);
        match slots.get(key.trim_end_matches('?')) {
            Some(value) => out.push_str(value),
            None if key.ends_with('?') => {}
            None => return None,
        }
        rest = tail;
    }
    out.push_str(rest);
    let mut text = out.split_whitespace().collect::<Vec<_>>().join(" ");
    for mark in ['.', ',', '?', ':', '؟', '۔', '،'] {
        text = text.replace(&format!(" {mark}"), &mark.to_string());
    }
    Some(text)
}

fn fill(form: &str, slots: &Slots, lang: Lang) -> Option<String> {
    whole(form, slots, lang, MAX_WORDS)
}

/// A whole sentence. None when it is too long, or when the first letter of an Arabic or Urdu line would be a Latin one: a screen takes the
/// direction from it and would turn the line around. A number is no letter: "14 جنوری" stays from right to left.
pub(crate) fn whole(form: &str, slots: &Slots, lang: Lang, most: usize) -> Option<String> {
    let text = put_in(form, slots)?;
    let turned = lang != Lang::En && text.chars().find(|c| c.is_alphabetic()).is_some_and(|c| c.is_ascii_alphabetic());
    if turned || text.split(' ').count() > most {
        return None;
    }
    let mut start = lang == Lang::En;
    let capital = |c: char| {
        let out = if start { c.to_ascii_uppercase() } else { c };
        start = lang == Lang::En && (matches!(c, '.' | '?') || (start && !c.is_alphanumeric()));
        out
    };
    Some(text.chars().map(capital).collect())
}

/// What is known about the card, for the column `when` of the table.
fn facts(card: &Card, there: &dyn Fn(&str) -> bool) -> HashSet<&'static str> {
    let mut out: HashSet<&'static str> = ["extra", "before", "now", "better", "off", "holiday", "new", "own", "their_time", "my_time", "number"].into_iter().filter(|k| there(k)).collect();
    let mut add = |name, yes: bool| {
        if yes {
            out.insert(name);
        }
    };
    let first_by = |side: &str| card.proof.first().and_then(|p| p.said_by.as_deref()) == Some(side);
    let extra = card.extra_topics().len();
    add("deal", there("deal"));
    add("amount", there("agreed") && card.worth("agreed").is_some_and(|w| w.kind == "amount"));
    // Something they put into the price has no usable name: then no sentence may sound as if nothing was added.
    add("extra", extra > 0);
    // Every added part has a proof of its own that it was not in the price.
    add("apart", extra > 0 && card.proof.len() >= extra + card.agreed_topics().len());
    add("theirs", !card.said_by_us());
    add("by_them", if card.check == 5 { card.text("by") == Some("them") } else { first_by("them") });
    add("by_me", card.text("by") == Some("me"));
    add("priced", card.vars.contains_key("own_price"));
    add("clock", card.vars.contains_key("clock"));
    add("expected", card.expected());
    out
}

/// The values and names of the card in the words of one language.
fn slots(card: &Card, lang: Lang, today: Option<Day>) -> Slots {
    let t = sentences();
    let mut out = Slots::new();
    let mut put = |key: &'static str, text: Option<String>| {
        if let Some(text) = text {
            out.insert(key, text);
        }
    };
    let worth = |key: &str| card.worth(key).and_then(|w| write::worth(&w, today, lang));
    let topics = |list: &[crate::input::Topic]| write::topics(list, lang);
    match card.check {
        1 => {
            let deal = topics(&card.agreed_topics());
            let on = card.deal_when().and_then(|when| match when {
                When::ThisCall => Some(t.on.call.get(lang).clone()),
                When::On(day) if Some(day) == today => Some(t.on.today.get(lang).clone()),
                When::On(day) if today.is_some_and(|t| day.number() > t.number()) => None,
                When::On(day) => Some(t.on.date.get(lang).replace("{date}", &write::past_day(day, today, lang)?)),
            });
            let mut small = Slots::new();
            if let Some(d) = &deal {
                small.extend([("for", d.on.clone()), ("of", format!("{} کے", d.text))]);
                put("for", Some(d.on.clone()));
                put("topic", Some(d.text.clone()));
            }
            if let Some(on) = on {
                small.insert("on", on.clone());
                put("on", Some(on));
            }
            if let Some(v) = worth("agreed") {
                small.extend([("v", v.text.clone()), ("set", t.set.get(v.many).to_string())]);
                put("deal", t.deal.get(v.kind).and_then(|form| put_in(form.get(lang), &small)));
                if matches!(v.kind, "amount" | "percent" | "number" | "duration") {
                    put("deal_only", put_in(t.deal_only.get(lang), &small));
                }
                put("agreed", Some(v.text));
            }
            if let Some(e) = topics(&card.extra_topics()) {
                put("extra", Some(e.text));
                put("for_extra", Some(e.on));
                put("has_own", Some(t.own_price.get(e.many).to_string()));
            }
        }
        2 => {
            put("for", card.topic.clone().and_then(|c| topics(&[c])).map(|s| s.on));
            put("before", worth("before").map(|w| w.text));
            put("now", worth("now").map(|w| w.text));
        }
        3 => {
            if let Some(p) = card.part().and_then(|p| topics(&[p])) {
                put("part", Some(p.text));
                put("for_part", Some(p.on));
                put("has_own", Some(t.own_price.get(p.many).to_string()));
            }
            put("own", worth("own_price").map(|w| w.text));
        }
        4 => {
            put("off", card.day("date").and_then(|d| write::full_day(d, today, lang)));
            put("better", card.day("better").and_then(|d| write::full_day(d, today, lang)));
            put("country", card.text("country").and_then(|c| t.country.get(c)).map(|c| c.get(lang).clone()));
            put("holiday", card.names("holiday").and_then(|n| write::holiday(&n, lang)));
        }
        5 => {
            put("what", card.names("what").and_then(|n| write::names(&[&n], lang)).map(|s| s.text));
            put("due", card.day("due").and_then(|d| write::past_day(d, today, lang)));
            put("new", card.day("new_due").and_then(|d| write::full_day(d, today, lang)));
        }
        8 => {
            let (me, them) = (card.clock("me"), card.clock("them"));
            let here = me.as_ref().and_then(|c| c.1);
            put("my_time", me.and_then(|c| write::time(c.0, lang)));
            put("their_time", them.and_then(|(minutes, day, _)| write::time_on(minutes, day.filter(|d| here.is_some_and(|h| h != *d)), today, lang)));
            put("number", worth("number").map(|w| w.text));
        }
        _ => {}
    }
    out
}
