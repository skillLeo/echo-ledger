//! Key facts reader: finds prices, percents, numbers, how long, times, dates, weekdays, prayer
//! times, codes and every "not", in Arabic (standard and Gulf), Urdu, Roman Urdu and English. It only reads; it never
//! changes a word that was heard. Every word lives in `data/number_words.json`; every reader passes
//! `data/key_facts.json`.
//!
//! Where the Python reference crashes, this reader does the safe thing instead (each is a line in the shared table):
//! a token that folds to nothing (a lone ء) is no number and no "not"; a slash number that is no date (`1/2:3/4`,
//! `15.5/2/3`) is skipped. A language without its own word lists reads with the English lists, and every number in it
//! counts as one that sounds like another (it always gets the extra check).

use std::cell::Cell;
use std::collections::{HashMap, HashSet};
use std::sync::OnceLock;
use std::sync::atomic::{AtomicU64, Ordering};

use serde_json::Value as J;

pub use crate::compare::{Doubt, compare, same, sounds_like_another};
use crate::data::{number_words, strings};
use crate::difflib::SequenceMatcher;
use crate::text::{Token, fold, is_alpha, is_decimal, is_space, slice, strip, tokens, tokens_of};
use crate::value::{Value, is_int, num_str, py_floordiv, py_mod, py_round_int, tidy};

static NEXT_UID: AtomicU64 = AtomicU64::new(1);

/// A fresh identity for a fact: Python compares facts by identity (`id(f)`) in `settle`.
pub fn next_uid() -> u64 {
    NEXT_UID.fetch_add(1, Ordering::Relaxed)
}

/// One fact of a line (`key_facts.Fact`). Positions count characters; -1 = not set.
#[derive(Clone, Debug)]
pub struct Fact {
    /// amount, percent, number, duration, time, date, code, per, month, weekday, day, prayer, event, not, name, word
    pub kind: String,
    pub value: Value,
    /// riyal, SAR, week, am, pm, before, after, a year for a date
    pub unit: Option<String>,
    /// The words as heard.
    pub text: String,
    pub start: i64,
    pub end: i64,
    /// Other right readings: "nine fifty" = 950 or 9:50.
    pub also: Vec<(String, Value)>,
    /// Urdu "kal" = yesterday or tomorrow.
    pub two_meanings: Vec<String>,
    /// "a week": never a reason for a red line when the other side leaves it out.
    pub soft: bool,
    /// The scale of the last part (1000 in "fifteen thousand"), for ranges; Python's `getattr(f, "size", 1)`.
    pub size: Option<f64>,
    /// "two" in دو تین دن counts only as the start of "two or three days".
    pub maybe: bool,
    /// A number word that is often an ordinary word ("one", ألف, دو) and stood alone. `read` leaves it out; the two ears
    /// are still compared on it, so "a thousand" against "a hundred" is a doubt.
    pub weak: bool,
    /// The number began with a scale and nothing before it ("thousand riyals"): the word in front may be a number word
    /// nobody could read.
    pub bare: bool,
    /// A "no" that answers ("No, we can"), not a "not" inside the sentence.
    pub reply: bool,
    /// Identity (Python `id`), not part of equality.
    pub uid: u64,
}

impl Fact {
    pub fn new(kind: &str, value: impl Into<Value>, unit: Option<&str>) -> Self {
        Fact {
            kind: kind.to_string(),
            value: value.into(),
            unit: unit.map(str::to_string),
            text: String::new(),
            start: -1,
            end: -1,
            also: Vec::new(),
            two_meanings: Vec::new(),
            soft: false,
            size: None,
            maybe: false,
            weak: false,
            bare: false,
            reply: false,
            uid: next_uid(),
        }
    }

    fn with_also(mut self, also: &[(String, Value)]) -> Self {
        self.also = also.to_vec();
        self
    }

    fn sized(mut self, size: f64) -> Self {
        self.size = Some(size);
        self
    }
}

/// Equality of what was said: every field but the notes for the reader (`size`, `maybe`, `weak`, `bare`, `reply`) and the
/// identity.
impl PartialEq for Fact {
    fn eq(&self, o: &Self) -> bool {
        self.kind == o.kind
            && self.value == o.value
            && self.unit == o.unit
            && self.text == o.text
            && self.start == o.start
            && self.end == o.end
            && self.also == o.also
            && self.two_meanings == o.two_meanings
            && self.soft == o.soft
    }
}

// ---------------------------------------------------------------- word lists

/// What a phrase stands for: `True`, a name (a unit, a weekday, "am", "before", "yes"), or a unit with its number
/// (ريالين = two riyals).
#[derive(Clone, Debug, PartialEq)]
pub enum Pv {
    Yes,
    Name(String),
    Pair(String, f64),
}

impl Pv {
    fn name(&self) -> String {
        match self {
            Pv::Name(n) | Pv::Pair(n, _) => n.clone(),
            Pv::Yes => String::new(),
        }
    }
}

/// A Python dict built in order: a repeated key keeps its first place and takes the last value.
#[derive(Default)]
struct Ordered {
    items: Vec<(String, Pv)>,
    at: HashMap<String, usize>,
}

impl Ordered {
    fn put(&mut self, key: String, value: Pv) {
        match self.at.get(&key) {
            Some(&i) => self.items[i].1 = value,
            None => {
                self.at.insert(key.clone(), self.items.len());
                self.items.push((key, value));
            }
        }
    }

    /// `{p: True for p in list}`
    fn yes(list: &[String]) -> Self {
        let mut o = Ordered::default();
        for p in list {
            o.put(p.clone(), Pv::Yes);
        }
        o
    }

    /// `{p: name for p in list}`
    fn named(list: &[String], name: &str) -> Self {
        let mut o = Ordered::default();
        for p in list {
            o.put(p.clone(), Pv::Name(name.to_string()));
        }
        o
    }

    /// `flip(table)`: every word of a list points to the list's name.
    fn flip(table: &J) -> Self {
        let mut o = Ordered::default();
        if let Some(map) = table.as_object() {
            for (name, words) in map {
                for w in strings(words) {
                    o.put(w, Pv::Name(name.clone()));
                }
            }
        }
        o
    }

    /// A table of phrase -> [unit, number].
    fn pairs(table: &J) -> Self {
        let mut o = Ordered::default();
        if let Some(map) = table.as_object() {
            for (phrase, v) in map {
                let unit = v.get(0).and_then(J::as_str).unwrap_or_default().to_string();
                let n = v.get(1).and_then(J::as_f64).unwrap_or(0.0);
                o.put(phrase.clone(), Pv::Pair(unit, n));
            }
        }
        o
    }
}

const PREFIXES: [&str; 16] = ["وبال", "وال", "بال", "فال", "كال", "هال", "ولل", "لل", "ال", "وب", "ول", "و", "ب", "ل", "ف", "ك"];

/// وخمسين -> (و, خمسين). Arabic writes "and", "the", "for", "with" inside the next word.
pub fn arabic_prefixes(word: &str) -> Vec<(&'static str, String)> {
    let len = word.chars().count();
    PREFIXES
        .iter()
        .filter(|p| word.starts_with(**p) && len - p.chars().count() >= 2)
        .map(|p| (*p, word[p.len()..].to_string()))
        .collect()
}

/// Finds the longest known phrase that starts at a token (`key_facts.Phrases`).
pub struct Phrases {
    by_first: HashMap<String, Vec<(Vec<String>, Pv)>>,
}

impl Phrases {
    fn new(table: &Ordered, lang: &str) -> Self {
        let other = not_in(lang);
        let mut by_first: HashMap<String, Vec<(Vec<String>, Pv)>> = HashMap::new();
        for (phrase, value) in &table.items {
            if other.contains(phrase) {
                continue;
            }
            let mut key: Vec<String> = tokens(phrase, lang).into_iter().map(|t| t.word).collect();
            if key.is_empty() {
                key.push(fold(phrase, lang));
            }
            by_first.entry(key[0].clone()).or_default().push((key, value.clone()));
        }
        for rows in by_first.values_mut() {
            rows.sort_by_key(|r| std::cmp::Reverse(r.0.len())); // stable, as Python's sort
        }
        Phrases { by_first }
    }

    /// The phrase at token `i` and how many tokens it takes. `strip`: an Arabic prefix may stand in front.
    pub fn at(&self, toks: &[Token], i: usize, strip: bool) -> Option<(Pv, usize)> {
        let first = &toks.get(i)?.word;
        let mut forms = vec![first.clone()];
        forms.extend(first.strip_suffix("'s").map(str::to_string)); // tomorrow's meeting
        if strip {
            forms.extend(arabic_prefixes(first).into_iter().map(|(_, rest)| rest));
        }
        for word in &forms {
            for (key, value) in self.by_first.get(word).map(Vec::as_slice).unwrap_or_default() {
                if key.len() <= toks.len() - i && (1..key.len()).all(|n| toks[i + n].word == key[n]) {
                    return Some((value.clone(), key.len()));
                }
            }
        }
        None
    }
}

fn not_in(lang: &str) -> Vec<String> {
    number_words()["not_in"].get(lang).map(strings).unwrap_or_default()
}

/// The number words of one language (`key_facts.Words`).
pub struct Words {
    lang: String,
    value: HashMap<String, f64>,
    hundred: HashSet<String>,
    hundreds: HashMap<String, f64>,
    scale: HashMap<String, f64>,
    dual: HashMap<String, f64>,
    /// The number and its thousand in one word: سبعتالاف.
    joined: HashMap<String, f64>,
    ordinal: HashMap<String, f64>,
    /// Ordinals that are ordinary words when they stand alone: "the first time".
    ordinal_weak: HashSet<String>,
    /// Endings that make an ordinal of a number word: پندرہ + ویں.
    ordinal_end: Vec<String>,
    /// English numbers in other letters: engines spell them in many ways.
    loan: Vec<String>,
    weak: HashSet<String>,
    and: HashSet<String>,
    point: HashSet<String>,
    part_after: HashMap<String, f64>,
    less: HashSet<String>,
    prefix_part: HashMap<String, f64>,
    /// سوا and پون with no number behind them: 1.25 and 0.75.
    prefix_alone: HashMap<String, f64>,
    /// ڈیر, دیر: "one and a half" written like an ordinary word, so only before a hundred or a thousand.
    before_scale: HashMap<String, f64>,
    /// عرب is "Arab", and a billion between a number and money.
    scale_before_money: HashMap<String, f64>,
    /// Dozen.
    times: HashMap<String, f64>,
    /// "a few thousand": nobody said how many.
    vague: HashSet<String>,
    minus: HashSet<String>,
    /// Roman Urdu "so" is a hundred only right after a number.
    hundred_after: HashSet<String>,
    /// Ordinary words one letter away from a number word.
    like_no_number: HashSet<String>,
    /// Ordinary words that fold to a number word, with their last letter as it is written: ملیں and ملین.
    other_end: HashSet<(String, char)>,
    /// The number words with every double letter written once, for a slip of the pen: سبعيين.
    once: HashMap<String, String>,
    half: HashSet<String>,
    quarter: HashSet<String>,
    skip: Phrases,
}

impl Words {
    fn new(lang: &str) -> Self {
        let src = &number_words()["numbers"][lang];
        let f = |w: &str| fold(w, lang);
        let map = |key: &str| -> HashMap<String, f64> {
            src.get(key)
                .and_then(J::as_object)
                .map(|m| m.iter().filter_map(|(w, v)| v.as_f64().map(|v| (f(w), v))).collect())
                .unwrap_or_default()
        };
        let set = |key: &str| -> HashSet<String> { src.get(key).map(strings).unwrap_or_default().iter().map(|w| f(w)).collect() };
        let mut once: HashMap<String, Option<(String, f64)>> = HashMap::new();
        for (word, value) in ["value", "hundreds", "scale", "dual_scale", "joined_scale", "times"].iter().flat_map(|k| map(k)) {
            let other = once.entry(letters_once(&word)).or_insert_with(|| Some((word.clone(), value)));
            if other.as_ref().is_some_and(|(_, v)| *v != value) {
                *other = None; // two different numbers
            }
        }
        let once = once.into_iter().filter_map(|(short, word)| Some((short, word?.0))).collect();
        Words {
            lang: lang.to_string(),
            value: map("value"),
            hundred: set("hundred"),
            hundreds: map("hundreds"),
            scale: map("scale"),
            dual: map("dual_scale"),
            joined: map("joined_scale"),
            ordinal: map("ordinal"),
            ordinal_weak: set("ordinal_weak"),
            ordinal_end: strings(&src["ordinal_end"]).iter().map(|w| f(w)).collect(),
            loan: strings(&src["loan"]).iter().map(|w| f(w)).filter(|w| w.chars().count() >= 4).collect(),
            weak: set("weak"),
            and: set("and"),
            point: set("point"),
            part_after: map("part_after"),
            less: set("part_less"),
            prefix_part: map("prefix_part"),
            prefix_alone: map("prefix_alone"),
            before_scale: map("before_scale"),
            scale_before_money: map("scale_before_money"),
            times: map("times"),
            vague: set("vague"),
            minus: set("minus"),
            hundred_after: set("hundred_after"),
            like_no_number: set("like_no_number"),
            other_end: src.get("other_end").map(strings).unwrap_or_default().iter().filter_map(|w| Some((f(w), w.chars().last()?))).collect(),
            once,
            half: set("half"),
            quarter: set("quarter"),
            skip: Phrases::new(&Ordered::yes(&strings(&src["skip_phrases"])), lang),
        }
    }
}

impl Words {
    /// The number word a slip of the pen stands for: وسبعيين, الااف. Not اللف, "the turn".
    fn slip(&self, w: &str) -> Option<&String> {
        let short = letters_once(w);
        if short == w || w.chars().count() < 4 || w.starts_with("الل") {
            return None;
        }
        self.once.get(&short)
    }
}

/// Every double letter written once.
fn letters_once(word: &str) -> String {
    let mut out = String::with_capacity(word.len());
    for c in word.chars() {
        if !out.ends_with(c) {
            out.push(c);
        }
    }
    out
}

/// At most one letter more, less or other.
fn one_slip(x: &str, y: &str) -> bool {
    let (a, b): (Vec<char>, Vec<char>) = (x.chars().collect(), y.chars().collect());
    let (a, b) = if a.len() <= b.len() { (a, b) } else { (b, a) };
    if b.len() - a.len() > 1 {
        return false;
    }
    let same = a.iter().zip(&b).take_while(|(p, q)| p == q).count();
    let rest = if a.len() == b.len() { (same + 1).min(a.len()) } else { same };
    a[rest..] == b[same + usize::from(same < b.len())..]
}

/// Everything that is the same for all languages, folded for one language (`key_facts.book`).
pub struct Book {
    words: Words,
    en: Words,
    currency: Phrases,
    currency_dual: Phrases,
    percent: Phrases,
    duration: Phrases,
    duration_dual: Phrases,
    clock_before: Phrases,
    clock_after: Phrases,
    am: Phrases,
    pm: Phrases,
    weekday: Phrases,
    month: Phrases,
    per: Phrases,
    per_after_amount: Phrases,
    per_not_before: HashSet<String>,
    per_not: [HashSet<String>; 2],
    one_unit_after: HashSet<String>,
    day: Phrases,
    kal_total: [HashSet<String>; 2],
    event_near: [HashSet<String>; 3],
    prayer: Phrases,
    event: Phrases,
    before: Phrases,
    after: Phrases,
    not: HashSet<String>,
    /// ما written into the next word: ماندفع.
    not_joined: HashSet<String>,
    pub(crate) reply_no: HashSet<String>,
    reply_then: HashSet<String>,
    pub(crate) not_prefix: Vec<String>,
    pub(crate) not_listed: HashSet<String>,
    maybe_not: Phrases,
    only: HashSet<String>,
    until: Phrases,
    include: HashSet<String>,
    not_skip: Phrases,
    answer: Phrases,
    /// "five thousand is fine"
    accepts: HashSet<String>,
    asks: HashSet<String>,
    buts: HashSet<String>,
    /// ten past five, twenty to six; پانچ بج کر دس منٹ, پانچ بجنے میں دس منٹ
    past: HashSet<String>,
    to: HashSet<String>,
    past_ur: Phrases,
    to_ur: Phrases,
    /// "meeting at nine forty five"
    time_near: HashSet<String>,
    /// What stands between the two numbers of a range.
    range_words: HashSet<String>,
    /// ہفتہ is Saturday and a week: the word, what follows a Saturday, and what stands before a week.
    saturday: [HashSet<String>; 3],
    point_not_after: HashSet<String>,
}

impl Book {
    fn new(lang: &str) -> Self {
        let d = number_words();
        let (u, w, m) = (&d["units"], &d["when"], &d["meaning"]);
        let list = |v: &J| strings(v);
        let mut negation = list(&m["negation"][lang]);
        if lang != "en" {
            negation.extend(list(&m["negation"]["en"]));
        }
        let mut negation_skip = list(&m["negation_skip"][lang]);
        negation_skip.extend(list(&m["negation_skip"]["en"]));
        let other = not_in(lang);
        let folded = |v: &J| -> HashSet<String> { strings(v).iter().filter(|x| !other.contains(x)).map(|x| fold(x, lang)).collect() };
        let mut maybe_not = list(&m["maybe_not"]["words"][lang]);
        if lang != "en" {
            maybe_not.extend(list(&m["maybe_not"]["words"]["en"]));
        }
        let first = m["joined_not"]["before"].as_str().unwrap_or_default();
        let joined: HashSet<String> =
            if lang == "ar" { strings(&m["joined_not"]["then"]).iter().map(|x| fold(&format!("{first}{x}"), lang)).collect() } else { HashSet::new() };
        let clock_before: Vec<String> = list(&u["clock_before"]).into_iter().take(2).collect();
        Book {
            words: Words::new(lang),
            en: Words::new("en"),
            currency: Phrases::new(&Ordered::flip(&u["currency"]), lang),
            currency_dual: Phrases::new(&Ordered::pairs(&u["currency_dual"]), lang),
            percent: Phrases::new(&Ordered::yes(&list(&u["percent"])), lang),
            duration: Phrases::new(&Ordered::flip(&u["duration"]), lang),
            duration_dual: Phrases::new(&Ordered::pairs(&u["duration_dual"]), lang),
            clock_before: Phrases::new(&Ordered::yes(&clock_before), lang),
            clock_after: Phrases::new(&Ordered::yes(&list(&u["clock_after"])), lang),
            am: Phrases::new(&Ordered::named(&list(&u["am"]), "am"), lang),
            pm: Phrases::new(&Ordered::named(&list(&u["pm"]), "pm"), lang),
            weekday: Phrases::new(&Ordered::flip(&w["weekday"]), lang),
            month: Phrases::new(&Ordered::flip(&w["month"]), lang),
            per: Phrases::new(&Ordered::flip(&w["per"]), lang),
            per_after_amount: Phrases::new(&Ordered::flip(&w["per_after_amount"]["words"]), lang),
            per_not_before: folded(&w["per_after_amount"]["not_before"]),
            per_not: ["after", "before"].map(|k| folded(&w["per_not"][k])),
            one_unit_after: folded(&w["one_unit_after"][lang]),
            day: Phrases::new(&Ordered::flip(&w["day_word"]), lang),
            kal_total: ["always", "before_number"].map(|k| folded(&w["kal_total"][k])),
            event_near: ["after", "before", "not_before"].map(|k| folded(&w["event_near"][k])),
            prayer: Phrases::new(&Ordered::flip(&w["prayer"]), lang),
            event: Phrases::new(&Ordered::flip(&w["event"]), lang),
            before: Phrases::new(&Ordered::named(&list(&w["before"]), "before"), lang),
            after: Phrases::new(&Ordered::named(&list(&w["after"]), "after"), lang),
            not: negation.iter().map(|x| fold(x, lang)).collect(),
            not_joined: joined,
            reply_no: folded(&m["reply_no"]["words"]),
            reply_then: folded(&m["reply_no"]["then"]),
            not_prefix: strings(&m["not_prefix"][lang.split('-').next().unwrap_or(lang)]).iter().map(|x| fold(x, lang)).collect(),
            not_listed: folded(&m["not_prefix"]["listed"]),
            maybe_not: Phrases::new(&Ordered::yes(&maybe_not), lang),
            only: folded(&m["maybe_not"]["only"][lang]),
            until: Phrases::new(&Ordered::yes(&list(&m["maybe_not"]["until"][lang])), lang),
            include: folded(&m["maybe_not"]["include"]),
            not_skip: Phrases::new(&Ordered::yes(&negation_skip), lang),
            answer: Phrases::new(&Ordered::flip(&m["answer"]), lang),
            accepts: folded(&m["answer_with_value"]["words"]),
            asks: folded(&m["answer_asks"]["words"]),
            buts: folded(&m["answer_but"]["words"]),
            past: folded(&w["clock_minutes"]["past"]),
            to: folded(&w["clock_minutes"]["to"]),
            past_ur: Phrases::new(&Ordered::yes(&list(&w["clock_minutes"]["ur_past"])), lang),
            to_ur: Phrases::new(&Ordered::yes(&list(&w["clock_minutes"]["ur_to"])), lang),
            time_near: folded(&w["time_near"]["words"]),
            range_words: folded(&d["range_link"]["words"]),
            saturday: ["words", "then", "not_after"].map(|k| if lang.starts_with("ur") { folded(&w["saturday_or_week"][k]) } else { HashSet::new() }),
            point_not_after: folded(&m["point_not_after"]["words"]),
        }
    }
}

/// The languages with their own word lists.
pub const LANGS: [&str; 4] = ["ar", "ur", "ur-Latn", "en"];

pub(crate) struct Lists {
    books: HashMap<&'static str, Book>,
    /// "ara" -> "ar"
    languages: HashMap<String, &'static str>,
    /// "ninety or nineteen dollars": the unit belongs to both, also when the first is the bigger one.
    or_words: HashSet<String>,
    between: HashSet<String>,
    pub(crate) same_money: Vec<HashSet<String>>,
    /// hour -> (minute, 60): 90 minutes are an hour and a half. A month is no number of days.
    pub(crate) lengths: HashMap<String, (String, f64)>,
    month_needs_day: Vec<String>,
    two_meanings: HashMap<String, Vec<String>>,
    pub(crate) confusable: HashMap<String, Vec<Vec<f64>>>,
    /// (kind, language) -> names that sound alike: June and July.
    pub(crate) confusable_names: HashMap<(String, String), Vec<Vec<String>>>,
    kal: HashMap<&'static str, HashSet<String>>,
}

pub(crate) fn lists() -> &'static Lists {
    static LISTS: OnceLock<Lists> = OnceLock::new();
    LISTS.get_or_init(|| {
        let d = number_words();
        Lists {
            books: LANGS.iter().map(|l| (*l, Book::new(l))).collect(),
            languages: LANGS.iter().flat_map(|l| strings(&d["languages"][l]).into_iter().map(move |name| (name, *l))).collect(),
            or_words: ["or", "أو", "او", "ولا", "یا", "ya"].iter().map(|w| fold(w, "ar")).collect(),
            between: strings(&d["range_link"]["between"]).iter().map(|w| fold(w, "ar")).collect(),
            same_money: d["units"]["same_currency"].as_array().into_iter().flatten().map(|p| strings(p).into_iter().collect()).collect(),
            lengths: d["units"]["duration_length"]
                .as_object()
                .into_iter()
                .flatten()
                .filter_map(|(unit, v)| Some((unit.clone(), (v.get(0)?.as_str()?.to_string(), v.get(1)?.as_f64()?))))
                .collect(),
            month_needs_day: strings(&d["when"]["month_needs_day"]),
            two_meanings: d["when"]["two_meanings"].as_object().into_iter().flatten().map(|(k, v)| (k.clone(), strings(v))).collect(),
            confusable_names: d["confusable_names"]
                .as_object()
                .into_iter()
                .flatten()
                .filter_map(|(kind, by_lang)| Some((kind, by_lang.as_object()?)))
                .flat_map(|(kind, by_lang)| by_lang.iter().map(|(lang, p)| ((kind.clone(), lang.clone()), p.as_array().into_iter().flatten().map(strings).collect())))
                .collect(),
            kal: ["future", "past", "done", "plan", "unclear_after"]
                .into_iter()
                .map(|k| (k, strings(&d["when"]["kal_verbs"][k]).iter().map(|w| fold(w, "ur")).collect()))
                .collect(),
            confusable: d["confusable"]
                .as_object()
                .into_iter()
                .flatten()
                .filter_map(|(lang, pairs)| {
                    let pairs = pairs.as_array()?;
                    Some((lang.clone(), pairs.iter().map(|p| p.as_array().into_iter().flatten().filter_map(J::as_f64).collect()).collect()))
                })
                .collect(),
        }
    })
}

/// The language of a tag as the engines write it: "ar-AE", "ar_SA", "ara" and "Arabic" are "ar", "ur-Latn-PK" is
/// "ur-Latn". A language without its own word lists stays as it is.
pub fn language(tag: &str) -> &str {
    if LANGS.contains(&tag) {
        return tag;
    }
    let mut parts = tag.split(['-', '_']);
    let first = parts.next().unwrap_or_default().to_lowercase();
    match lists().languages.get(&first) {
        Some(&"ur") if parts.any(|p| p.eq_ignore_ascii_case("latn")) => "ur-Latn",
        Some(lang) => lang,
        None => tag,
    }
}

/// The book of a language; a language without its own lists reads with the English ones.
pub fn book(lang: &str) -> &'static Book {
    let l = lists();
    l.books.get(language(lang)).unwrap_or_else(|| &l.books["en"])
}

/// "ten fifteen", "thirty forty": two ends of a range, and not one number.
fn is_range(first: f64, second: f64) -> bool {
    first < second && second <= 2.0 * first
}

const SMALL_WORDS: [&str; 2] = ["a", "an"];

fn small_word(w: &str) -> bool {
    SMALL_WORDS.contains(&w)
}

fn first_is_digit(word: &str) -> bool {
    word.chars().next().is_some_and(|c| c.is_ascii_digit())
}

// ---------------------------------------------------------------- facts

/// What one word can be inside a number (`Reader.look`).
#[derive(Clone, Copy, Debug, PartialEq)]
enum K {
    Digits,
    Value,
    Teen,
    Hundred,
    Hundreds,
    Scale,
    Dual,
    Joined,
    Times,
    Part,
    Less,
    BeforePart,
    Half,
    Quarter,
    Point,
    And,
    Small,
}

#[derive(Clone, Copy, Debug)]
struct Look {
    kind: K,
    v: f64,
    /// "and" was written inside the word (وخمسين).
    and: bool,
}

fn look(kind: K, v: f64, and: bool) -> Option<Look> {
    Some(Look { kind, v, and })
}

/// A number phrase: its value, the next token, other readings, and the scale of its last part.
struct NumberRead {
    value: f64,
    next: usize,
    also: Vec<(String, Value)>,
    size: f64,
    /// What the first number of a range takes: 100 in "four to five hundred", 1000 in "5 to 10,000".
    range: f64,
    /// It began with a scale: nothing readable stood in front of "thousand".
    bare: bool,
}

type Got = Option<(Option<Fact>, usize)>;
type KindUnit = (String, Option<String>);

const TEEN_FIRST: [&str; 7] = ["احد", "احدي", "اثنا", "اثني", "اثنتا", "اثنتي", "ثنتا"];

struct Reader<'a> {
    chars: Vec<char>,
    lang: &'a str,
    b: &'static Book,
    toks: Vec<Token>,
    /// The token after the last fact.
    used: Cell<usize>,
}

impl<'a> Reader<'a> {
    fn new(text: &str, lang: &'a str) -> Self {
        let lang = language(lang);
        let chars: Vec<char> = text.chars().collect();
        let toks = tokens_of(&chars, lang);
        Reader { chars, lang, b: book(lang), toks, used: Cell::new(0) }
    }

    fn word(&self, i: usize) -> &str {
        self.toks.get(i).map(|t| t.word.as_str()).unwrap_or("")
    }

    // ---- one word -> what it can be inside a number
    fn look(&self, i: usize) -> Option<Look> {
        let t = self.toks.get(i)?;
        if first_is_digit(&t.word) {
            return look(K::Digits, 0.0, false);
        }
        if self.b.percent.at(&self.toks, i, false).is_some() {
            return None; // بالمية is 'percent', not 'with a hundred'
        }
        for l in self.lists(i) {
            if !l.other_end.is_empty() && t.text.chars().last().is_some_and(|c| l.other_end.contains(&(t.word.clone(), c))) {
                return None; // ہم کل ملیں گے
            }
            let mut forms: Vec<(&str, String)> = vec![("", t.word.clone())];
            if l.lang == "ar" {
                forms.extend(arabic_prefixes(&t.word));
            }
            let slips = forms.iter().filter_map(|(joined, w)| Some((*joined, l.slip(w)?.clone())));
            if let Some(k) = forms.iter().cloned().chain(slips).find_map(|(joined, w)| self.find(l, joined, &w, i)) {
                return Some(k);
            }
        }
        if small_word(&t.word) {
            return look(K::Small, 0.0, false);
        }
        None
    }

    /// The word lists a word is looked up in.
    fn lists(&self, i: usize) -> Vec<&'static Words> {
        match (self.toks[i].latin, self.lang) {
            (true, "ar" | "ur" | "en") => vec![&self.b.en],
            (true, _) => vec![&self.b.words, &self.b.en],
            _ => vec![&self.b.words],
        }
    }

    /// One form of word `i` in one list. `joined`: what Arabic wrote in front of it.
    fn find(&self, l: &Words, joined: &str, w: &str, i: usize) -> Option<Look> {
        let has_and = joined.starts_with('و');
        if joined.ends_with("ال") && l.value.get(w) == Some(&1.0) {
            return None; // الوحدة = the unit, الواحد = each one
        }
        if l.lang == "ar" && TEEN_FIRST.contains(&w) && matches!(self.word(i + 1), "عشر" | "عشره") {
            return look(K::Teen, if w.starts_with("احد") { 11.0 } else { 12.0 }, has_and);
        }
        for (table, kind) in [(&l.value, K::Value), (&l.hundreds, K::Hundreds), (&l.scale, K::Scale), (&l.dual, K::Dual), (&l.joined, K::Joined), (&l.times, K::Times), (&l.part_after, K::Part)] {
            if let Some(&v) = table.get(w) {
                return look(kind, v, has_and);
            }
        }
        if l.hundred.contains(w) && (!l.hundred_after.contains(w) || self.after_number(i, l)) {
            return look(K::Hundred, 100.0, has_and);
        }
        if !joined.is_empty() {
            return None;
        }
        let next = || self.look(i + 1).map(|n| n.kind);
        if let Some(&v) = l.before_scale.get(w)
            && matches!(next(), Some(K::Hundred | K::Scale))
        {
            return look(K::Value, v, false);
        }
        if let Some(&v) = l.scale_before_money.get(w)
            && self.after_number(i, l)
            && (self.b.currency.at(&self.toks, i + 1, false).is_some() || matches!(next(), Some(K::Value | K::Digits)))
        {
            return look(K::Scale, v, false);
        }
        if let Some(&v) = l.prefix_part.get(w) {
            // ساڑھی with another last letter is a sari, ساری is "all"
            let other = l.lang == "ur" && self.toks[i].text.ends_with(['ی', 'ي']);
            return if other { None } else { look(K::BeforePart, v, false) };
        }
        if l.less.contains(w) {
            return look(K::Less, 0.0, false);
        }
        if l.half.contains(w) {
            return look(K::Half, 0.5, false);
        }
        if l.quarter.contains(w) {
            return look(K::Quarter, 0.25, false);
        }
        if l.point.contains(w) {
            return look(K::Point, 0.0, false);
        }
        if l.and.contains(w) { look(K::And, 0.0, false) } else { None }
    }

    /// The word before is a number, with nothing but a space between.
    fn after_number(&self, i: usize, l: &Words) -> bool {
        let Some(p) = i.checked_sub(1) else { return false };
        let word = self.word(p);
        strip(&self.toks[i].gap).is_empty() && (first_is_digit(word) || l.value.contains_key(word) || l.before_scale.contains_key(word))
    }

    fn is_weak(&self, i: usize) -> bool {
        let (t, l) = (&self.toks[i], self.lists(i)[0]);
        let mut forms = vec![t.word.clone()];
        if l.lang == "ar" {
            forms.extend(arabic_prefixes(&t.word).into_iter().map(|(_, rest)| rest));
        }
        forms.iter().any(|w| l.weak.contains(w) || l.slip(w).is_some_and(|w| l.weak.contains(w)))
    }

    // ---- a whole number phrase
    /// Reads the number that starts at token i (`Reader.number`).
    fn number(&self, i: usize) -> Option<NumberRead> {
        let (mut total, mut cur, mut last_scale): (f64, Option<f64>, Option<f64>) = (0.0, None, None);
        let mut also: Vec<(String, Value)> = Vec::new();
        let mut j = i;
        let mut said_and = false;
        // where the part after the last thousand began
        let mut mark: Option<(usize, usize)> = None;
        // "ten fifteen": where the second number stands, and the first one
        let mut pair: Option<(usize, f64, usize)> = None;
        let mut hundred = false;
        loop {
            let Some(k) = self.look(j) else {
                match self.scale_after_of(j, cur) {
                    Some(at) if j > i && !said_and => j = at, // three quarters of a million
                    _ => break,
                }
                continue;
            };
            let has_and = k.and || said_and;
            if j > i && !self.may_join(j, if cur.is_none() { last_scale } else { None }) {
                break;
            }
            if j > i && cur.is_none() && !has_and && k.kind != K::And && !self.goes_on(j, last_scale) {
                break;
            }
            let (from, had, also_had) = (if said_and { j - 1 } else { j }, cur.is_some(), also.len());
            if k.kind == K::And {
                let nxt = self.look(j + 1);
                if (total == 0.0 && cur.is_none()) || nxt.is_none_or(|n| matches!(n.kind, K::And | K::Digits | K::BeforePart)) {
                    break;
                }
                said_and = true;
                j += 1;
                continue;
            }
            if k.kind == K::Small {
                // a hundred, half a million, and a half
                let nxt = self.look(j + 1);
                let fits = nxt.is_some_and(|n| matches!(n.kind, K::Hundred | K::Scale | K::Half | K::Quarter | K::Times));
                let big = nxt.is_some_and(|n| matches!(n.kind, K::Hundred | K::Scale | K::Times));
                if !fits || (cur.is_some_and(|c| c != 0.5) && big) {
                    break;
                }
                j += 1;
                continue;
            }
            let mut step: Option<usize> = None;
            // ten fifteen thousand = 10,000 to 15,000; two fifty thousand = 250,000
            if matches!(k.kind, K::Hundred | K::Scale)
                && let (Some(c), Some((at, first, n))) = (cur, pair)
                && is_range(first, c - first * 100.0)
            {
                (j, cur) = (at, Some(first));
                also.truncate(n);
                break;
            }
            match k.kind {
                K::Digits => {
                    let read = if j == i { self.after_point(j).map(|v| (v, Vec::new())) } else { None };
                    let Some((got, more)) = read.or_else(|| read_digits(self.word(j))) else { break };
                    if cur.is_some() || (total != 0.0 && got >= last_scale.unwrap_or(0.0)) {
                        break;
                    }
                    cur = Some(got);
                    also.extend(more);
                    step = Some(1);
                    if self.spaced_thousands(j) {
                        cur = self.word(j + 1).parse::<f64>().ok().map(|rest| got * 1000.0 + rest);
                        step = Some(2);
                    }
                    if let Some(s) = self.toks.get(j + 1)
                        && matches!(s.word.as_str(), "k" | "m" | "mn" | "bn")
                        && (s.gap.is_empty() || s.word == "k")
                    {
                        let times = match s.word.as_str() {
                            "k" => 1e3,
                            "m" | "mn" => 1e6,
                            _ => 1e9,
                        };
                        if last_scale.is_some_and(|ls| times >= ls) {
                            break; // 30k, 13k
                        }
                        total += got * times;
                        cur = None;
                        last_scale = Some(times);
                        step = Some(2);
                    }
                }
                K::Teen => {
                    if cur.is_none_or(|c| py_mod(c, 100.0) == 0.0) {
                        cur = Some(cur.unwrap_or(0.0) + k.v);
                        step = Some(2);
                    }
                }
                // five hundred and six hundred: two numbers, never 506
                K::Value if cur.is_some_and(|c| c >= 100.0) && self.look(j + 1).is_some_and(|n| n.kind == K::Hundred) => {}
                K::Value => {
                    let gap = strip(&self.toks[j].gap);
                    let only_space = gap.is_empty() || (gap == "-" && k.v > 12.0 && cur.is_some_and(|c| c < 20.0)); // two-fifty; not "five-ten", "fifty-fifty"
                    if let Some(new) = self.join(cur, k.v, has_and, total, only_space) {
                        if let Some(c) = cur
                            && c < 100.0
                            && new >= 100.0
                        {
                            pair = Some((j, c, also.len()));
                        }
                        if let Some((_, first, n)) = pair {
                            // nine fifty = 950, 9:50 or 9.50, and so on with "nine forty five"
                            let rest = new - first * 100.0;
                            also.truncate(n);
                            if (1.0..=12.0).contains(&first) && rest < 60.0 {
                                also.push(("time".into(), Value::Num(first * 60.0 + rest)));
                            }
                            also.push(("number".into(), Value::Num(tidy(first + rest / 100.0))));
                        }
                        cur = Some(new);
                        step = Some(1);
                    }
                }
                K::Hundred => match cur {
                    None => {
                        cur = Some(100.0);
                        step = Some(1);
                    }
                    Some(c) if 0.0 < c && c < 100.0 && !has_and => {
                        if let Some((at, n)) = mark.filter(|_| last_scale.is_some_and(|s| c * 100.0 >= s)) {
                            // ہزار بارہ سو: a thousand to twelve hundred
                            (j, cur) = (at, None);
                            also.truncate(n);
                            break;
                        }
                        cur = Some(c * 100.0);
                        step = Some(1);
                    }
                    _ => {}
                },
                K::Times => {
                    // two dozen, half a dozen, a dozen
                    if total == 0.0 && !has_and && cur.is_none_or(|c| c < 100.0) {
                        cur = Some(cur.unwrap_or(1.0) * k.v);
                        step = Some(1);
                    }
                }
                K::Hundreds => {
                    if cur.is_none() {
                        cur = Some(k.v);
                        step = Some(1);
                    }
                }
                K::Scale | K::Dual | K::Joined => {
                    let size = match k.kind {
                        K::Dual => py_floordiv(k.v, 2.0),
                        K::Joined => 1000.0,
                        _ => k.v,
                    };
                    if last_scale.is_none_or(|ls| size < ls) {
                        match cur {
                            None => {
                                total += k.v;
                                last_scale = Some(size);
                                step = Some(1);
                            }
                            Some(c) if k.kind == K::Scale && !k.and => {
                                total += c * k.v;
                                cur = None;
                                last_scale = Some(size);
                                step = Some(1);
                            }
                            _ => {}
                        }
                    } else if let (Some(_), Some((at, n))) = (cur, mark) {
                        // ثلاثين ألف، ثلاثطعش ألف: two numbers, never 30013
                        (j, cur, said_and) = (at, None, false);
                        also.truncate(n);
                        break;
                    }
                }
                K::Part => {
                    // Arabic: خمسة ونص, مليون وربع
                    if has_and && cur.is_some() {
                        cur = cur.map(|c| c + k.v);
                        step = Some(1);
                    } else if has_and && last_scale.is_some_and(|s| s != 0.0) {
                        total += k.v * last_scale.unwrap_or(0.0);
                        step = Some(1);
                    } else if cur.is_none() && total == 0.0 && self.has_thing_after(j + 1) {
                        cur = Some(k.v);
                        step = Some(1);
                    }
                }
                K::Less => {
                    // Arabic: خمسة إلا ربع, ألف إلا خمسين
                    if let Some(n) = self.look(j + 1) {
                        if n.kind == K::Part && cur.is_some() {
                            cur = cur.map(|c| c - n.v);
                            step = Some(2);
                        } else if matches!(n.kind, K::Value | K::Hundred) && (cur.is_some() || total != 0.0) {
                            if self.clock_context(i) {
                                cur = Some(cur.unwrap_or(0.0) - n.v / 60.0);
                            } else {
                                total = total + cur.unwrap_or(0.0) - n.v;
                                cur = Some(0.0);
                            }
                            step = Some(2);
                        }
                    }
                }
                K::BeforePart => {
                    // Urdu: سوا, ساڑھے, پونے
                    if cur.is_none()
                        && let Some(n) = self.look(j + 1)
                    {
                        if n.kind == K::Value && n.v >= 1.0 {
                            cur = Some(n.v + k.v);
                            step = Some(2);
                        } else if n.kind == K::Digits && read_digits(self.word(j + 1)).is_some() {
                            cur = read_digits(self.word(j + 1)).map(|(d, _)| d + k.v);
                            step = Some(2);
                        } else if matches!(n.kind, K::Hundred | K::Scale) && k.v != 0.5 {
                            cur = Some(1.0 + k.v);
                            step = Some(1);
                        }
                    }
                    if cur.is_none()
                        && let Some(&v) = self.lists(j)[0].prefix_alone.get(self.word(j))
                        && (self.has_thing_after(j + 1) || self.b.clock_after.at(&self.toks, j + 1, false).is_some())
                    {
                        (cur, step) = (Some(v), Some(1)); // سوا بجے = 1:15, پون گھنٹہ = 45 minutes
                    }
                }
                K::Half | K::Quarter => {
                    if k.kind == K::Quarter && cur.is_some_and(|c| c == 1.0 || c == 2.0 || c == 3.0) && !has_and {
                        cur = cur.map(|c| c * 0.25); // three quarters
                        step = Some(1);
                    } else if cur.is_some() && has_and {
                        cur = cur.map(|c| c + k.v);
                        step = Some(1);
                    } else if cur.is_none() && total != 0.0 && has_and {
                        if let Some(ls) = last_scale {
                            total += k.v * ls;
                            step = Some(1);
                        }
                    } else if cur.is_none() && total == 0.0 && self.has_thing_after(j + 1) {
                        cur = Some(k.v);
                        step = Some(1);
                    }
                }
                K::Point => {
                    let starts = j == i && (i == 0 || !self.b.point_not_after.contains(self.word(i - 1)));
                    if let Some(c) = cur.or(starts.then_some(0.0)) {
                        let (mut tail, mut n) = (String::new(), 1);
                        while let Some(d) = self.look(j + n) {
                            let digit = (d.kind == K::Value && is_int(d.v) && d.v < 100.0) || d.kind == K::Digits;
                            if !digit || self.toks[j + n].gap.chars().any(|g| matches!(g, ',' | '،' | '.' | '?' | '!')) {
                                break;
                            }
                            if d.kind == K::Value {
                                tail.push_str(&num_str(d.v));
                            } else {
                                tail.push_str(self.word(j + n));
                            }
                            n += 1;
                        }
                        if !tail.is_empty()
                            && tail.chars().all(|x| x.is_ascii_digit())
                            && (cur.is_some() || self.has_unit_after(j + n))
                            && let Ok(f) = format!("0.{tail}").parse::<f64>()
                        {
                            cur = Some(c + f);
                            step = Some(n);
                        }
                    }
                }
                K::And | K::Small => {}
            }
            let Some(st) = step else { break };
            if !had && cur.is_some() && last_scale.is_some() {
                mark = Some((from, also_had));
            }
            hundred = matches!(k.kind, K::Hundred | K::Hundreds);
            said_and = false;
            j += st;
        }
        if said_and {
            j -= 1;
        }
        if let Some(c) = cur
            && j < self.toks.len()
            && self.toks[j].word == "k"
            && matches!(self.toks[j].gap.as_str(), "" | " ")
        {
            if let Some((at, first, n)) = pair
                && is_range(first, c - first * 100.0)
            {
                (j, cur) = (at, Some(first)); // ten fifteen K
                also.truncate(n);
            } else {
                total += c * 1000.0; // five hundred K
                cur = None;
                last_scale = Some(1000.0);
                j += 1;
            }
        }
        if j == i || (cur.is_none() && total == 0.0) {
            return None;
        }
        let value = tidy(total + cur.unwrap_or(0.0));
        let size = if cur.is_none() { last_scale.filter(|s| *s != 0.0).unwrap_or(1.0) } else { 1.0 };
        let first = self.look(i).map(|k| k.kind);
        let bare = matches!(first, Some(K::Scale | K::Hundred));
        let round = |s: f64| value >= s && py_mod(value, s) == 0.0;
        let range = match cur {
            None => size,
            Some(_) if hundred && total == 0.0 => 100.0,
            Some(_) if first == Some(K::Digits) && j == i + 1 && round(1e3) => if round(1e6) { 1e6 } else { 1e3 },
            Some(_) => 1.0,
        };
        Some(NumberRead { value, next: j, also, size, range, bare })
    }

    /// "three quarters of a million", "a couple of thousand": where the million stands.
    fn scale_after_of(&self, j: usize, cur: Option<f64>) -> Option<usize> {
        if self.word(j) != "of" || !(cur.is_some_and(|c| c < 1.0) || (j > 0 && self.word(j - 1) == "couple")) {
            return None;
        }
        let at = if small_word(self.word(j + 1)) { j + 2 } else { j + 1 };
        self.look(at).is_some_and(|k| matches!(k.kind, K::Hundred | K::Scale)).then_some(at)
    }

    /// ".75": digits right behind a point that has nothing in front of it.
    fn after_point(&self, j: usize) -> Option<f64> {
        let t = &self.toks[j];
        let mut before = t.gap.chars().rev();
        if !all_digits(&t.word) || !matches!(before.next(), Some('.' | '٫')) {
            return None;
        }
        let open = match before.next() {
            Some(c) => is_space(c),
            None => j == 0,
        };
        if open { format!("0.{}", t.word).parse().ok() } else { None }
    }

    /// Money, percent, a time or a thousand stands there.
    fn has_unit_after(&self, j: usize) -> bool {
        let (t, b) = (&self.toks, self.b);
        self.look(j).is_some_and(|k| k.kind == K::Scale) || [&b.percent, &b.currency, &b.duration].iter().any(|p| p.at(t, j, false).is_some())
    }

    /// After a thousand: does the next part belong to the same number? With an "and" it does. Without one, a comma lets only
    /// a part of a hundred or more go on ("one million, two hundred thousand"), and Arabic needs the "and" after a comma
    /// and before a single digit (ألفين ثلاثة = two or three thousand).
    fn goes_on(&self, j: usize, last_scale: Option<f64>) -> bool {
        let Some(scale) = last_scale else { return true };
        let arabic = self.lang == "ar" && !self.toks[j].latin;
        if self.toks[j].gap.contains([',', '،']) {
            return !arabic && self.number(j).is_some_and(|n| (100.0..scale).contains(&n.value));
        }
        let single = self.look(j).is_some_and(|k| k.kind == K::Value && k.v < 10.0);
        !arabic || !single || self.look(j + 1).is_some_and(|k| matches!(k.kind, K::Hundred | K::Scale))
    }

    /// "15 000": one to three digits, one space, then three digits that end in 00.
    fn spaced_thousands(&self, j: usize) -> bool {
        let (a, b) = (self.word(j), self.word(j + 1));
        all_digits(a) && a.len() <= 3 && !a.starts_with('0') && all_digits(b) && b.len() == 3 && b.ends_with("00") && matches!(self.toks[j + 1].gap.as_str(), " " | "\u{a0}" | "\u{202f}")
    }

    /// Can v follow cur inside one number? (`Reader.join`)
    fn join(&self, cur: Option<f64>, v: f64, has_and: bool, total: f64, only_space: bool) -> Option<f64> {
        let Some(cur) = cur else { return Some(v) };
        if !is_int(v) || !is_int(cur) {
            return None;
        }
        let low = py_mod(cur, 100.0);
        let lang = self.lang;
        if cur >= 100.0 && low == 0.0 && v < 100.0 {
            return Some(cur + v);
        }
        if lang == "ar" && (1.0..=9.0).contains(&low) && v == 10.0 && !has_and {
            return Some(cur + 10.0); // ثلاثة عشر
        }
        if lang == "ar" && (1.0..=9.0).contains(&low) && (20.0..=90.0).contains(&v) && py_mod(v, 10.0) == 0.0 && has_and {
            return Some(cur + v); // خمسة وعشرين
        }
        if matches!(lang, "en" | "ur-Latn" | "ar" | "ur")
            && (20.0..=90.0).contains(&low)
            && py_mod(low, 10.0) == 0.0
            && (1.0..=9.0).contains(&v)
            && !has_and
            && self.english_pair(v)
        {
            return Some(cur + v); // twenty five
        }
        let tens = cur >= 30.0 && py_mod(cur, 10.0) == 0.0 && (v == cur || v == cur + 10.0); // fifty fifty, thirty forty
        if lang == "en" && (1.0..=99.0).contains(&cur) && (10.0..=99.0).contains(&v) && !has_and && total == 0.0 && only_space && !tens {
            return Some(cur * 100.0 + v); // nine fifty, twenty twenty six
        }
        None
    }

    fn english_pair(&self, v: f64) -> bool {
        self.lang == "en" || self.toks.iter().any(|t| t.latin && self.b.en.value.get(&t.word) == Some(&v))
    }

    fn may_join(&self, j: usize, after_scale: Option<f64>) -> bool {
        let gap = &self.toks[j].gap;
        if gap.chars().any(|c| matches!(c, '.' | '?' | '!' | '؟' | ';' | '؛' | ':' | '/' | '\n' | '۔' | '…' | '(' | ')' | '—')) || gap.contains(" -") {
            return false;
        }
        !gap.chars().any(|c| c == ',' || c == '،') || after_scale.is_some_and(|s| s != 0.0)
    }

    /// 'half' and 'ربع' count only in front of a million, a percent, an hour or money.
    fn has_thing_after(&self, j: usize) -> bool {
        let mut j = j;
        while j < self.toks.len() && small_word(&self.toks[j].word) {
            j += 1;
        }
        self.look(j).is_some_and(|k| matches!(k.kind, K::Scale | K::Hundred | K::Times))
            || self.scale_after_of(j, Some(0.5)).is_some()
            || [&self.b.duration, &self.b.percent, &self.b.currency].iter().any(|p| p.at(&self.toks, j, false).is_some())
    }

    fn clock_context(&self, i: usize) -> bool {
        i > 0 && self.b.clock_before.at(&self.toks, i - 1, false).is_some()
    }

    // ---- the whole line
    fn facts(&self) -> Vec<Fact> {
        self.facts_and_weak().0
    }

    /// The facts of the line, and apart from them the weak numbers: words such as "one", ألف or دو that stood alone.
    fn facts_and_weak(&self) -> (Vec<Fact>, Vec<Fact>) {
        let t = &self.toks;
        let mut out: Vec<Fact> = Vec::new();
        let mut weak: Vec<Fact> = Vec::new();
        let mut i = 0;
        while i < t.len() {
            if i > 0 && t[i].gap.is_empty() && first_is_digit(&t[i].word) && t[i - 1].latin && self.b.currency.at(t, i - 1, false).is_none() {
                i += 1; // Q1, B2B, v2
                continue;
            }
            let got = self
                .skip_phrase(i)
                .or_else(|| self.how_often(i, &out))
                .or_else(|| self.clock_words(i))
                .or_else(|| self.named_day(i))
                .or_else(|| self.dual_word(i))
                .or_else(|| self.number_fact(i, &out))
                .or_else(|| self.no_word(i));
            let Some((fact, nxt)) = got else {
                i += 1;
                continue;
            };
            if let Some(mut f) = fact {
                if f.start < 0 {
                    f.start = t[i].start as i64 - i64::from(self.after_point(i).is_some());
                }
                if matches!(f.kind.as_str(), "amount" | "percent" | "number")
                    && let Some(v) = f.value.num().filter(|v| *v > 0.0)
                    && let Some(from) = self.below_zero(i)
                {
                    f.value = Value::Num(-v);
                    f.start = f.start.min(from);
                    f.also.clear();
                }
                // "one lakh pachas... thousand": the number in front is a part of what nobody can read
                while out.last().is_some_and(|l| l.start >= f.start) {
                    out.pop();
                }
                f.end = t[nxt.max(1) - 1].end as i64;
                f.text = slice(&self.chars, f.start as usize, f.end.max(0) as usize);
                if f.weak { weak.push(f) } else { out.push(f) }
                self.used.set(nxt);
            }
            i = nxt.max(i + 1);
        }
        share_range(&mut out, &self.chars, self.lang);
        out.retain_mut(|f| {
            if f.maybe && f.kind == "number" && f.value.num().is_some_and(|v| v < 100.0) {
                f.weak = true;
                weak.push(f.clone());
                return false;
            }
            f.maybe &= f.kind == "per"; // "two" got its thousand or its days from the number behind it
            true
        });
        (out, weak)
    }

    /// "minus five percent", "-5%": below zero, and where it begins. Not "ten minus two", not "10 -15".
    fn below_zero(&self, i: usize) -> Option<i64> {
        let number = |n: usize| n > 0 && (first_is_digit(self.word(n - 1)) || self.look(n - 1).is_some());
        let t = &self.toks[i];
        let mut gap = t.gap.chars().rev();
        if matches!(gap.next(), Some('-' | '\u{2212}')) {
            let open = gap.next().map_or(i == 0, is_space);
            return (open && first_is_digit(&t.word) && !number(i)).then_some(t.start as i64 - 1);
        }
        let said = i > 0 && strip(&t.gap).is_empty() && self.lists(i - 1).iter().any(|l| l.minus.contains(self.word(i - 1)));
        (said && !number(i - 1)).then(|| self.toks[i - 1].start as i64)
    }

    fn skip_phrase(&self, i: usize) -> Got {
        let hit = self.b.words.skip.at(&self.toks, i, false).or_else(|| self.b.en.skip.at(&self.toks, i, false))?;
        Some((None, i + hit.1))
    }

    /// 500 a month and 500 a year are not the same price.
    fn how_often(&self, i: usize, out: &[Fact]) -> Got {
        self.per_word(i, out).or_else(|| self.per_after_amount(i, out))
    }

    /// ألفين ريال في الشهر, بیس ہزار روپے مہینہ: only right after an amount, and not before "next", "in" or a number.
    fn per_after_amount(&self, i: usize, out: &[Fact]) -> Got {
        let last = out.last()?;
        let near = self.toks[i].start as i64 - last.end <= 2 && strip(&self.toks[i].gap).is_empty();
        if !near || !matches!(last.kind.as_str(), "amount" | "number" | "percent") {
            return None;
        }
        let (per, n) = self.b.per_after_amount.at(&self.toks, i, false)?;
        let next = i + n;
        if next < self.toks.len() && (self.b.per_not_before.contains(self.word(next)) || self.number(next).is_some()) {
            return None;
        }
        let mut f = Fact::new("per", per.name(), None);
        f.maybe = true;
        Some((Some(f), next))
    }

    fn per_word(&self, i: usize, out: &[Fact]) -> Got {
        // $500/month
        if i > 0
            && strip(&self.toks[i].gap) == "/"
            && out.last().is_some_and(|l| matches!(l.kind.as_str(), "amount" | "number" | "percent") && l.end == self.toks[i - 1].end as i64)
            && let Some((unit, n)) = self.b.duration.at(&self.toks, i, false)
        {
            return Some((Some(Fact::new("per", unit.name(), None)), i + n));
        }
        let (per, n) = self.b.per.at(&self.toks, i, false)?;
        if small_word(&self.toks[i].word)
            && !out.last().is_some_and(|l| matches!(l.kind.as_str(), "amount" | "number" | "percent") && self.toks[i].start as i64 - l.end <= 1)
        {
            return None;
        }
        // مہینے کے: not in "by the end of this month"
        if n > 1 && self.b.per_not[1].contains(self.word(i + n)) && self.lang.starts_with("ur")
            || i > 0 && n > 1 && self.lang.starts_with("ur") && self.b.per_not[0].contains(self.word(i - 1))
        {
            return None;
        }
        Some((Some(Fact::new("per", per.name(), None)), i + n))
    }

    fn no_word(&self, i: usize) -> Got {
        if let Some((_, n)) = self.b.not_skip.at(&self.toks, i, false) {
            return Some((None, i + n));
        }
        let w = &self.toks[i].word;
        if self.b.not.contains(w) || self.b.not_joined.contains(w) {
            let mut f = Fact::new("not", "not", None);
            f.reply = self.is_reply(i);
            f.soft = !f.reply && self.maybe_no_partner(i);
            return Some((Some(f), i + 1));
        }
        if self.lang == "ar" {
            let mut cs = w.chars();
            if let Some(c0) = cs.next()
                && (c0 == 'و' || c0 == 'ف')
                && self.b.not.contains(cs.as_str())
                && w != "ولا"
                && w != "ومن"
            {
                return Some((Some(Fact::new("not", "not", None)), i + 1));
            }
        }
        None
    }

    /// "No, we can deliver", "لا، ما نقدر", "لا ما نقدر": a no that answers, not the "not" of the sentence.
    fn is_reply(&self, i: usize) -> bool {
        if !self.b.reply_no.contains(self.word(i)) {
            return false;
        }
        let Some(next) = self.toks.get(i + 1) else { return true };
        next.gap.chars().any(|c| matches!(c, ',' | '،' | '.' | '!' | '?' | '؟' | ';' | '؛' | ':' | '۔'))
            || next.word == self.word(i)
            || self.b.not.contains(&next.word)
            || self.b.reply_then.contains(&next.word)
    }

    /// A "not" that the other language may say without one: "I only have" (ما عندي إلا), "until" (جب تک ... نہ), "right?"
    /// (مو صح؟), "what is" (ما هو؟), and a لا or نہیں that may be the answer or the "not" of the sentence.
    fn maybe_no_partner(&self, i: usize) -> bool {
        let (t, w) = (&self.toks, self.word(i));
        let mark = |x: &Token| x.gap.chars().any(|c| matches!(c, ',' | '،' | '.' | '!' | '?' | '؟' | ';' | '؛' | ':' | '۔'));
        let question = self.chars.iter().rev().find(|c| !c.is_whitespace()).is_some_and(|c| matches!(c, '?' | '؟'));
        if question && (i + 3 >= t.len() || (w == "ما" && (i == 0 || mark(&t[i])))) {
            return true;
        }
        if (i + 1..t.len()).any(|n| self.b.only.contains(self.word(n)) && self.look(n - 1).is_none()) || (0..i).any(|n| self.b.until.at(t, n, false).is_some()) {
            return true;
        }
        if !self.b.reply_no.contains(w) || t[i].latin && self.lang != "ur-Latn" {
            return false;
        }
        let next = self.word(i + 1);
        if self.lang == "ar" {
            // لا + a verb is the "not" of the sentence; لا الأحد أفضل may be "no, Sunday is better"
            return next.starts_with("ال") || next.chars().count() < 3 || !next.starts_with(['ت', 'ي', 'ن', 'ا']);
        }
        self.lang.starts_with("ur") && (i == 0 || mark(&t[i]))
    }

    /// Arabic hides a number in the word ending: أسبوعين = two weeks, ريالين = two riyals.
    fn dual_word(&self, i: usize) -> Got {
        if self.lang != "ar" {
            return None;
        }
        for (table, kind) in [(&self.b.duration_dual, "duration"), (&self.b.currency_dual, "amount")] {
            if let Some((hit, n)) = table.at(&self.toks, i, true) {
                let Pv::Pair(unit, mut value) = hit else { continue };
                let mut nxt = i + n;
                if let Some(extra) = self.look(nxt)
                    && extra.kind == K::Part
                    && extra.and
                {
                    value += extra.v;
                    nxt += 1;
                }
                return Some((Some(Fact::new(kind, value, Some(&unit))), nxt));
            }
        }
        None
    }

    /// الساعة ثلاث ونص, half past three, quarter to five.
    fn clock_words(&self, i: usize) -> Got {
        let t = &self.toks;
        if self.b.clock_before.at(t, i, false).is_some()
            && let Some(n) = self.number(i + 1)
        {
            let minute_word = |j: usize| self.b.duration.at(t, j, false).filter(|(u, _)| u.name() == "minute").map(|(_, m)| j + m);
            let (hour, minutes) = (py_mod(n.value, 10.0), n.value - py_mod(n.value, 10.0));
            if n.next == i + 3 && hour > 0.0 && (20.0..60.0).contains(&minutes) && (n.value > 24.0 || minute_word(n.next).is_some()) {
                // الساعة خمس وعشرين دقيقة = 5:20
                return Some(self.time_fact(hour + minutes / 60.0, minute_word(n.next).unwrap_or(n.next), i));
            }
            if (0.0..=24.0).contains(&n.value) {
                // الساعة خمس وعشر = 5:10, ثلاث ونص وخمس = 3:35
                let more = self.look(n.next).filter(|k| k.and && matches!(k.kind, K::Value)).and_then(|_| self.number(n.next)).filter(|m| is_int(m.value) && m.value < 60.0);
                let (hours, next) = more.map_or((n.value, n.next), |m| (n.value + m.value / 60.0, m.next));
                return Some(self.time_fact(hours, minute_word(next).unwrap_or(next), i));
            }
        }
        if matches!(t[i].word.as_str(), "half" | "quarter")
            && i + 2 < t.len()
            && matches!(t[i + 1].word.as_str(), "past" | "to")
            && let Some(n) = self.number(i + 2)
            && (1.0..=12.0).contains(&n.value)
        {
            let part = if t[i].word == "half" { 0.5 } else { 0.25 };
            let hours = n.value + if t[i + 1].word == "past" { part } else { -part };
            return Some(self.time_fact(hours, n.next, i));
        }
        None
    }

    /// ten past five, twenty to six, پانچ بج کر دس منٹ, پانچ بجنے میں دس منٹ, نو پینتالیس بجے. `value` is the number at `i`,
    /// `j` the next word.
    fn minutes_and_hour(&self, i: usize, value: f64, j: usize) -> Got {
        let (t, b) = (&self.toks, self.b);
        if self.lang.starts_with("ur")
            && is_int(value)
            && (1.0..=12.0).contains(&value)
            && t.get(j).is_some_and(|x| strip(&x.gap).is_empty())
            && let Some(m) = self.number(j).filter(|m| is_int(m.value) && (13.0..60.0).contains(&m.value))
            && let Some((_, n)) = b.clock_after.at(t, m.next, false)
        {
            return Some(self.time_fact(value + m.value / 60.0, m.next + n, i)); // not دس گیارہ بجے, "ten or eleven"
        }
        let minute_word = |j: usize| b.duration.at(t, j, false).filter(|(u, _)| u.name() == "minute").map_or(j, |(_, m)| j + m);
        for (table, sign) in [(&b.past_ur, 1.0), (&b.to_ur, -1.0)] {
            if let Some((_, n)) = table.at(t, j, false)
                && (1.0..=24.0).contains(&value)
                && let Some(m) = self.number(j + n)
                && m.value < 60.0
            {
                return Some(self.time_fact(value + sign * m.value / 60.0, minute_word(m.next), i));
            }
        }
        let k = minute_word(j);
        let (word, at) = (self.word(k), i.checked_sub(1).map_or("", |p| self.word(p)));
        if !t.get(k).is_some_and(|x| x.latin) || !is_int(value) || !(1.0..60.0).contains(&value) {
            return None;
        }
        let hour = self.number(k + 1).filter(|h| is_int(h.value) && (1.0..=12.0).contains(&h.value) && !self.has_unit_after(h.next))?;
        let five = py_mod(value, 5.0) == 0.0;
        if word == "past" || (b.past.contains(word) && five) {
            return Some(self.time_fact(hour.value + value / 60.0, hour.next, i));
        }
        // "five to ten" is a range, "at five to ten" and "ten to five" are not
        if b.to.contains(word) && five && value < 30.0 && (value > hour.value || at == "at") {
            return Some(self.time_fact(hour.value - value / 60.0, hour.next, i));
        }
        None
    }

    fn part_of_day(&self, n: usize) -> Option<(String, usize)> {
        self.b.pm.at(&self.toks, n, false).or_else(|| self.b.am.at(&self.toks, n, false)).map(|(hit, m)| (hit.name(), m))
    }

    fn time_fact(&self, hours: f64, j: usize, i: usize) -> (Option<Fact>, usize) {
        let (mut minutes, mut half): (f64, Option<String>) = (py_round_int(hours * 60.0), None);
        let mut j = j;
        // صبح نو بجے: the part of the day directly before, when no other fact has used it
        for back in 1..=2 {
            if i >= back + self.used.get()
                && let Some((hit, m)) = self.part_of_day(i - back)
                && m == back
            {
                half = Some(hit);
                break;
            }
        }
        if half.is_none() {
            let mut comma = false;
            for n in j..(j + 3).min(self.toks.len()) {
                let t = &self.toks[n];
                comma |= t.gap.contains([',', '،']);
                if self.b.not.contains(&t.word) || t.gap.contains(['.', ';', '؛', '?', '؟', '!', '۔', '\n']) {
                    break; // نو بجے نہیں، رات دس بجے
                }
                let Some((hit, m)) = self.part_of_day(n) else { continue };
                let next = n + m;
                let other = next < self.toks.len() && (self.number(next).is_some() || self.b.clock_before.at(&self.toks, next, false).is_some());
                if other && (n > j || comma) {
                    break; // it belongs to the next hour
                }
                half = Some(hit);
                j = next;
                break;
            }
        }
        if half.is_none() {
            // شام کو پانچ بجے
            half = (1..=3).find_map(|back| if i >= back { self.part_of_day(i - back) } else { None }).map(|(hit, _)| hit);
        }
        if minutes >= 13.0 * 60.0 {
            minutes -= 12.0 * 60.0;
            half = Some("pm".into());
        }
        (Some(Fact::new("time", minutes, half.as_deref())), j)
    }

    fn named_day(&self, i: usize) -> Got {
        let (t, b) = (&self.toks, self.b);
        for rel in [&b.before, &b.after] {
            // بعد العصر, after Eid
            if let Some((r, rn)) = rel.at(t, i, false)
                && i + rn < t.len()
            {
                for (kind, table) in [("prayer", &b.prayer), ("event", &b.event)] {
                    if let Some((hit, hn)) = table.at(t, i + rn, false) {
                        return Some((Some(Fact::new(kind, hit.name(), Some(&r.name()))), i + rn + hn));
                    }
                }
            }
        }
        for (kind, table) in [("prayer", &b.prayer), ("event", &b.event)] {
            // عصر کے بعد, eid se pehle
            if let Some((hit, hn)) = table.at(t, i, false)
                && i + hn < t.len()
                && self.lang.starts_with("ur")
            {
                for rel in [&b.before, &b.after] {
                    if let Some((r, rn)) = rel.at(t, i + hn, false) {
                        return Some((Some(Fact::new(kind, hit.name(), Some(&r.name()))), i + hn + rn));
                    }
                }
            }
        }
        if let Some((hit, n)) = b.event.at(t, i, false)
            && (hit.name() == "ramadan" || self.event_is_near(i, n))
        {
            return Some((Some(Fact::new("event", hit.name(), None)), i + n));
        }
        if let Some((hit, n)) = b.day.at(t, i, false) {
            let name = hit.name();
            let mut f = Fact::new("day", name.clone(), None);
            f.two_meanings = lists().two_meanings.get(&name).cloned().unwrap_or_default();
            f.weak = name == "kal" && self.is_total(i + n);
            return Some((Some(f), i + n));
        }
        let weekday = b.weekday.at(t, i, false).or_else(|| {
            let first = t[i].word.chars().next();
            if self.lang == "ar" && first.is_some_and(|c| "وبلف".contains(c)) { b.weekday.at(t, i, true) } else { None }
        });
        // يوم اثنين وعشرين is the 22nd, يوم اثنين مايو the 2nd of May
        let day_number = |n: usize| {
            let tens = self.look(n).is_some_and(|k| k.and && k.kind == K::Value && k.v >= 20.0);
            self.lang == "ar" && !self.word(n - 1).starts_with("ال") && (tens || b.month.at(t, n, false).is_some())
        };
        if let Some((hit, n)) = weekday
            && !day_number(i + n)
        {
            return Some((Some(Fact::new("weekday", hit.name(), None)), i + n));
        }
        let [saturday, then, not_after] = &b.saturday;
        if saturday.contains(&t[i].word) && then.contains(self.word(i + 1)) && !(i > 0 && not_after.contains(self.word(i - 1))) {
            // ہفتے کو, ہفتے تک: on Saturday, by Saturday, and perhaps the week
            let mut f = Fact::new("weekday", "saturday", None);
            f.two_meanings = vec!["week".into(), "saturday".into()];
            return Some((Some(f), i + 2));
        }
        if let Some((hit, mn)) = b.month.at(t, i, false) {
            let month = hit.name();
            let nxt = i + mn;
            if let Some((day, after)) = self.ordinal(nxt)
                && t[i].latin
                && !t[nxt].gap.contains(',')
            {
                return Some(self.with_year(day, &month, after));
            }
            let n = if nxt < t.len() { self.number(nxt) } else { None };
            if let Some(n) = n
                && is_int(n.value)
                && (1.0..=31.0).contains(&n.value)
                && t[i].latin
                && !t[nxt].gap.contains(',')
            {
                let mut after = n.next;
                if after < t.len() && matches!(t[after].word.as_str(), "st" | "nd" | "rd" | "th") {
                    after += 1;
                }
                return Some(self.with_year(n.value, &month, after));
            }
            let mut f = Fact::new("month", month, None);
            f.weak = lists().month_needs_day.contains(&t[i].word); // march, may
            return Some((Some(f), nxt));
        }
        None
    }

    /// "during Eid", عید پر: a date. "Eid Mubarak" is not.
    fn event_is_near(&self, i: usize, n: usize) -> bool {
        let [after, before, not_before] = &self.b.event_near;
        !not_before.contains(self.word(i + n)) && (i > 0 && after.contains(self.word(i - 1)) || before.contains(self.word(i + n)))
    }

    /// کل رقم ساڑھے چار لاکھ: kul, "in total", written like kal.
    fn is_total(&self, j: usize) -> bool {
        let [always, before_number] = &self.b.kal_total;
        always.contains(self.word(j)) || (before_number.contains(self.word(j)) && self.number(j + 1).is_some())
    }

    /// 15 January 2027: the year goes in `unit`.
    fn with_year(&self, day: f64, month: &str, j: usize) -> (Option<Fact>, usize) {
        let value = format!("{}-{}", num_str(day), month);
        if j < self.toks.len()
            && let Some(n) = self.number(j)
            && is_int(n.value)
            && (1990.0..=2100.0).contains(&n.value)
        {
            return (Some(Fact::new("date", value, Some(&num_str(n.value)))), n.next);
        }
        (Some(Fact::new("date", value, None)), j)
    }

    /// 'zero five five one two...' is a phone or order number: keep the digits, do not add them up.
    fn spelled_code(&self, i: usize) -> Got {
        let (mut digits, mut j) = (String::new(), i);
        while let Some(k) = self.look(j) {
            let one = (k.kind == K::Value && is_int(k.v) && k.v <= 9.0 && !k.and) || (k.kind == K::Digits && self.word(j).chars().count() == 1);
            if !one {
                break;
            }
            if k.kind == K::Value {
                digits.push_str(&num_str(k.v));
            } else {
                digits.push_str(self.word(j));
            }
            j += 1;
        }
        if digits.chars().count() >= 4 {
            return Some((Some(Fact::new("code", digits, None)), j));
        }
        let w = self.word(i);
        if !all_digits(w) {
            return None;
        }
        // 055-123-4567, +971 50 123 4567
        let (mut whole, mut groups, mut j) = (w.to_string(), 1, i + 1);
        while (2..=5).contains(&self.word(j).len()) && all_digits(self.word(j)) && matches!(self.toks[j].gap.as_str(), " " | "-") {
            whole.push_str(self.word(j));
            (groups, j) = (groups + 1, j + 1);
        }
        let dashed = groups >= 3 && (i + 1..j).all(|n| self.toks[n].gap == "-");
        if groups > 1 && (9..=15).contains(&whole.len()) && (w.starts_with('0') && w.len() > 1 || self.toks[i].gap.ends_with('+') || dashed) {
            return Some((Some(Fact::new("code", whole, None)), j));
        }
        let money = self.has_unit_after(i + 1) || self.unit_before(i).is_some() || (w.ends_with("000") && !w.starts_with('0'));
        if (w.len() >= 7 || (w.len() > 1 && w.starts_with('0'))) && !(money && w.len() < 10) {
            return Some((Some(Fact::new("code", w, None)), i + 1));
        }
        None
    }

    /// 15/1/2027, 2027-01-15, 15.01.2027, 15/3: the day and the month, and the year when it was said.
    fn digit_date(&self, i: usize) -> Got {
        let w = self.word(i);
        let dashes = (i + 1..=i + 2).all(|n| all_digits(self.word(n)) && self.toks[n].gap == "-");
        let (parts, next): (Vec<&str>, usize) = if w.contains('/') {
            (w.split('/').collect(), i + 1)
        } else if w.matches('.').count() == 2 {
            (w.split('.').collect(), i + 1)
        } else if all_digits(w) && dashes {
            (vec![w, self.word(i + 1), self.word(i + 2)], i + 3)
        } else {
            return None;
        };
        let slash = w.contains('/');
        let year = |x: &str| match (py_int(x)?, x.len()) {
            (y @ 1900..=2100, 4) => Some(y),
            (y, 2) if slash => Some(2000 + y),
            _ => None,
        };
        let date = |a: &str, b: &str| {
            let (a, b) = (py_int(a)?, py_int(b)?);
            let (d, m) = if b > 12 && a <= 12 { (b, a) } else { (a, b) }; // 1/15/2027
            ((1..=31).contains(&d) && (1..=12).contains(&m)).then(|| format!("{d}-{m}"))
        };
        let fact = |value: String, year: Option<u64>| Fact::new("date", value, year.map(|y| y.to_string()).as_deref());
        match parts[..] {
            [a, b, c] => {
                if a.len() == 4
                    && let (Some(y), Some(value)) = (year(a), date(c, b))
                {
                    return Some((Some(fact(value, Some(y))), next));
                }
                let known = year(c);
                match date(a, b) {
                    Some(value) if known.is_some() || slash => Some((Some(fact(value, known)), next)),
                    _ => slash.then_some((None, next)),
                }
            }
            // 15/3 is a date, 24/7 and 1/2 are not; 5/3 may be one: it is compared, not listed
            [a, b] if slash => {
                let part = matches!((a, b), ("1", "2" | "3" | "4") | ("2", "3") | ("3", "4") | ("24", "7"));
                let Some(value) = date(a, b).filter(|_| !part) else { return Some((None, next)) };
                let mut f = fact(value, None);
                f.weak = py_int(a).is_some_and(|d| d <= 12) && py_int(b).is_some_and(|m| m <= 12);
                Some((Some(f), next))
            }
            _ => slash.then_some((None, next)),
        }
    }

    /// يومين ثلاث = two or three days, ألفين ثلاثة = two or three thousand: a bare three after a word that means two.
    /// Gives the size of the "two" and its kind and unit.
    fn after_a_pair(&self, i: usize, out: &[Fact]) -> Option<(f64, Option<KindUnit>)> {
        let (t, last) = (&self.toks, out.last()?);
        let k = self.look(i)?;
        if self.lang != "ar" || i == 0 || !strip(&t[i].gap).is_empty() || k.kind != K::Value || k.v != 3.0 || k.and {
            return None;
        }
        if last.start != t[i - 1].start as i64 || last.end != t[i - 1].end as i64 {
            return None;
        }
        if self.look(i - 1).is_some_and(|p| p.kind == K::Dual) {
            return Some((last.value.num()? / 2.0, None));
        }
        let pair = last.value == Value::Num(2.0) && matches!(last.kind.as_str(), "duration" | "amount");
        pair.then(|| (1.0, Some((last.kind.clone(), last.unit.clone()))))
    }

    /// The word before a bare "thousand" looks like an English number in other letters, spelled in a way no list has.
    fn unread_before(&self, i: usize) -> bool {
        if i == 0 || i <= self.used.get() || !strip(&self.toks[i].gap).is_empty() || self.look(i - 1).is_some() || self.known(i - 1) {
            return false;
        }
        let (word, l) = (self.word(i - 1), &self.b.words);
        let first = word.chars().next();
        let chars: Vec<char> = word.chars().collect();
        let close = |x: &String, from: f64| {
            let y: Vec<char> = x.chars().collect();
            y.first().copied() == first && SequenceMatcher::new(&chars, &y).ratio() >= from
        };
        chars.len() >= 4 && l.loan.iter().any(|x| close(x, 0.75)) || chars.len() >= 5 && l.value.keys().filter(|x| x.chars().count() >= 5).any(|x| close(x, 0.8))
    }

    /// A word of another list: money, a week, a day, "after", "not".
    fn known(&self, i: usize) -> bool {
        let (t, b) = (&self.toks, self.b);
        let tables = [&b.currency, &b.percent, &b.duration, &b.per, &b.weekday, &b.month, &b.day, &b.prayer, &b.event, &b.before, &b.after, &b.maybe_not];
        tables.iter().any(|p| p.at(t, i, self.lang == "ar").is_some()) || b.not.contains(self.word(i))
    }

    /// Where a number begins that nobody can read whole, although a part of it can be read: سیوون تھاؤزنڈ is no 1000,
    /// ساھے تین لاکھ no 300,000, and "one lakh pachs thousand" neither 100,000 nor 1,000.
    fn unread_from(&self, i: usize, bare: bool, out: &[Fact]) -> Option<i64> {
        let t = &self.toks;
        let alone = i > 0 && i > self.used.get() && strip(&t[i].gap).is_empty() && self.look(i - 1).is_none() && !self.known(i - 1);
        if !alone {
            return None;
        }
        let (word, l) = (self.word(i - 1), &self.b.words);
        if l.like_no_number.contains(word) {
            return None;
        }
        let long = |x: &str, n: usize| x.chars().count() >= n;
        let first = |x: &str| x.chars().next() == word.chars().next();
        if long(word, 4) && l.prefix_part.keys().any(|k| long(k, 5) && first(k) && one_slip(k, word)) {
            return Some(t[i - 1].start as i64);
        }
        if !bare {
            return None;
        }
        let whole = |f: &&Fact| i >= 2 && f.kind == "number" && f.value.num().is_some() && f.end == t[i - 2].end as i64 && strip(&t[i - 1].gap).is_empty();
        let before = out.last().filter(whole);
        if self.unread_before(i) {
            return Some(before.map_or(t[i - 1].start as i64, |f| f.start));
        }
        let near = |k: &String| long(k, 3) && first(k) && one_slip(k, word);
        before.filter(|_| long(word, 3) && l.value.keys().chain(l.hundreds.keys()).any(near)).map(|f| f.start)
    }

    fn number_fact(&self, i: usize, out: &[Fact]) -> Got {
        let (t, b) = (&self.toks, self.b);
        if first_is_digit(&t[i].word)
            && let Some(date) = self.digit_date(i)
        {
            return Some(date);
        }
        if let Some(code) = self.spelled_code(i) {
            return Some(code);
        }
        if matches!(t[i].word.as_str(), "تاريخ" | "يوم")
            && self.lang == "ar"
            && i + 1 < t.len()
            && let Some(n) = self.number(i + 1)
            && is_int(n.value)
            && (1.0..=31.0).contains(&n.value)
            && t[i + 1].word != "واحد"
            && b.weekday.at(t, i + 1, false).is_none()
        {
            let m = if n.next < t.len() { b.month.at(t, n.next, false) } else { None };
            return Some(match m {
                Some((month, mn)) => self.with_year(n.value, &month.name(), n.next + mn),
                None => (Some(Fact::new("date", num_str(n.value), None)), n.next),
            });
        }
        if first_is_digit(&t[i].word) {
            let w = t[i].word.as_str();
            if let Some((h, m)) = clock_digits(w)
                && h <= 24
                && m < 60
            {
                return Some(self.time_fact(h as f64 + m as f64 / 60.0, i + 1, i));
            }
        }
        if let Some((day, after)) = self.ordinal(i) {
            return self.ordinal_fact(i, day, after);
        }
        let Some(n) = self.number(i) else { return self.one_unit(i) };
        let (mut value, mut j, mut also, size, mut range, bare) = (n.value, n.next, n.also, n.size, n.range, n.bare);
        let single = j == i + 1;
        let mut pair_unit = None;
        if single && let Some((times, unit)) = self.after_a_pair(i, out) {
            (value, range, pair_unit) = (value * times, times, unit);
        }
        if let Some(from) = self.unread_from(i, bare, out) {
            return Some(self.unread(from, j));
        }
        if bare && i > 0 && strip(&t[i].gap).is_empty() && self.lists(i - 1).iter().any(|l| l.vague.contains(self.word(i - 1))) {
            // "a few thousand": compared with what the other ear heard, never listed
            let mut f = Fact::new("number", slice(&self.chars, t[i - 1].start, t[j - 1].end), None);
            (f.weak, f.start) = (true, t[i - 1].start as i64);
            return Some((Some(f), j));
        }
        if let Some(time) = self.minutes_and_hour(i, value, j) {
            return Some(time);
        }
        let nxt = j;
        let couple = self.word(j - 1) == "couple";
        if value < 1.0 || couple {
            // half a percent, half a riyal, a couple of days
            let k = if self.word(j) == "of" { j + 1 } else { j };
            let k = if small_word(self.word(k)) { k + 1 } else { k };
            if k > j && [&b.percent, &b.currency, &b.duration].iter().any(|p| p.at(t, k, false).is_some()) {
                j = k;
            }
        }
        let unit = self.has_unit_after(j);
        if !unit && let Some((_, Value::Num(minutes))) = also.iter().find(|a| a.0 == "time") {
            // "meeting at nine forty five", "nine forty five in the morning"
            let near = self.word(i.wrapping_sub(1)) == "at" || (1..=3).any(|n| i >= n && self.word(i - n) != "at" && b.time_near.contains(self.word(i - n)));
            if near || self.part_of_day(j).is_some() {
                let (time, next) = self.time_fact(minutes / 60.0, j, i);
                return Some((time.map(|f| f.with_also(&[("number".into(), Value::Num(value))])), next));
            }
        }
        if !unit && 0.0 < value && value <= 12.0 && matches!(self.lang, "ar" | "en") && t.get(j).is_some_and(|x| strip(&x.gap).is_empty()) && self.part_of_day(j).is_some() {
            return Some(self.time_fact(value, j, i)); // خمسة العصر, ten in the morning
        }
        if !unit && i > 0 && self.word(i - 1) == "at" && is_int(value) && (1.0..=12.0).contains(&value) {
            also.push(("time".into(), Value::Num(value * 60.0))); // "at ten" may be ten o'clock
        }
        let mut fact = Fact::new("number", value, None).with_also(&also).sized(range);
        fact.bare = bare;
        let after = if j < t.len() { t[j].word.clone() } else { String::new() };
        if matches!(after.as_str(), "st" | "nd" | "rd" | "th") {
            j += 1;
            let nxt = j;
            if j < t.len() && t[j].word == "of" {
                j += 1;
            }
            let m = if j < t.len() { b.month.at(t, j, false) } else { None };
            return Some(match m {
                Some((month, mn)) => self.with_year(value, &month.name(), j + mn),
                None => (Some(Fact::new("date", num_str(value), None)), nxt),
            });
        }
        if j < t.len() {
            if let Some((month, mn)) = b.month.at(t, j, false)
                && is_int(value)
                && (1.0..=31.0).contains(&value)
                && self.may_join(j, None)
            {
                return Some(self.with_year(value, &month.name(), j + mn));
            }
            if let Some((hit, hn)) = b.event.at(t, j, false)
                && hit.name() == "ramadan"
                && is_int(value)
                && (1.0..=30.0).contains(&value)
            {
                return Some((Some(Fact::new("date", format!("{}-ramadan", num_str(value)), None)), j + hn));
            }
            if matches!(after.as_str(), "تاريخ" | "tareekh" | "tarikh" | "tareeq") && is_int(value) && (1.0..=31.0).contains(&value) {
                return Some((Some(Fact::new("date", num_str(value), None)), j + 1));
            }
            if let Some((_, hn)) = b.clock_after.at(t, j, false)
                && 0.0 < value
                && value <= 24.0
            {
                return Some(self.time_fact(value, j + hn, i));
            }
            if t[j].latin && matches!(t[j].word.as_str(), "am" | "pm" | "a.m" | "p.m" | "a.m." | "p.m.") && 0.0 < value && value <= 12.0 {
                return Some(self.time_fact(value, j, i));
            }
            if let Some((_, hn)) = b.percent.at(t, j, false) {
                return Some((Some(Fact::new("percent", value, None).with_also(&also)), j + hn));
            }
            if let Some((unit, hn)) = b.currency.at(t, j, false).or_else(|| b.currency.at(t, j, self.lang == "ar")) {
                let mut f = Fact::new("amount", value, Some(&unit.name())).with_also(&also).sized(range);
                f.bare = bare;
                if let Some(extra) = self.look(j + hn)
                    && extra.kind == K::Part
                    && extra.and
                {
                    // تسعة دنانير ونص = 9.5, مليون ريال ونص = 1,500,000
                    f.value = Value::Num(tidy(value + extra.v * size));
                    return Some((Some(f), j + hn + 1));
                }
                return Some((Some(f), j + hn));
            }
            let mut k = j;
            while k < t.len() && k < j + 2 && matches!(t[k].word.as_str(), "business" | "working" | "calendar" | "full" | "more" | "كامله" | "مكمل") {
                k += 1;
            }
            let hit = if k < t.len() && strip(&t[k].gap) != "/" { b.duration.at(t, k, false) } else { None };
            if let Some((unit, hn)) = hit
                && !(unit.name() == "week" && k + 1 < t.len() && matches!(t[k + 1].word.as_str(), "كو" | "ko"))
            {
                let mut f = Fact::new("duration", value, Some(&unit.name())).with_also(&also);
                f.soft = value == 1.0 || couple;
                let mut nxt = k + hn;
                if let Some(extra) = self.look(nxt)
                    && extra.kind == K::Part
                    && extra.and
                {
                    f.value = Value::Num(value + extra.v); // ساعة ونص
                    f.soft = false;
                    nxt += 1;
                }
                return Some((Some(f), nxt));
            }
        }
        if i > 0
            && let Some((unit, at)) = self.unit_before(i)
        {
            let mut f = Fact::new("amount", value, Some(&unit)).with_also(&also).sized(range);
            f.bare = bare;
            f.start = t[at].start as i64;
            return Some((Some(f), nxt));
        }
        if let Some((kind, unit)) = pair_unit {
            return Some((Some(Fact::new(&kind, value, unit.as_deref())), nxt));
        }
        if single && value >= 100.0 && i > 0 && self.b.not.contains(self.word(i - 1)) {
            return Some((Some(fact), nxt)); // مو ألف: a correction
        }
        if single && self.is_weak(i) {
            let k = if j < t.len() && b.range_words.contains(&t[j].word) { j + 1 } else { j };
            let n2 = if k < t.len() && self.may_join(k, None) { self.number(k) } else { None };
            if n2.is_none_or(|n2| n2.value <= value) {
                fact.weak = true;
                return Some((Some(fact), nxt));
            }
            fact.maybe = true; // دو تین دن: "two" counts only as the start of "two or three days"
        }
        Some((Some(fact), nxt))
    }

    /// سیوون تھاؤزنڈ روپے: the words themselves are the value, never 1000. With its unit when one follows.
    fn unread(&self, from: i64, j: usize) -> (Option<Fact>, usize) {
        let t = &self.toks;
        let text = slice(&self.chars, from as usize, t[j - 1].end);
        let unit = if j < t.len() { self.b.currency.at(t, j, false).or_else(|| self.b.currency.at(t, j, self.lang == "ar")) } else { None };
        let mut f = match &unit {
            Some((u, _)) => Fact::new("amount", text, Some(&u.name())),
            None => Fact::new("number", text, None),
        };
        f.start = from;
        (Some(f), j + unit.map_or(0, |(_, n)| n))
    }

    /// thirteenth, twenty first, السابع, الرابع عشر, الخامس والعشرين: the number and the next token.
    fn ordinal(&self, i: usize) -> Option<(f64, usize)> {
        let t = self.toks.get(i)?;
        let l = if t.latin && matches!(self.lang, "ar" | "ur" | "en") { &self.b.en } else { &self.b.words };
        let near = |j: usize| self.toks.get(j).is_some_and(|x| matches!(strip(&x.gap), "" | "-"));
        if l.lang == "en" {
            if let Some(&v) = l.ordinal.get(&t.word) {
                return Some((v, i + 1));
            }
            let tens = *l.value.get(&t.word)?;
            let ones = *l.ordinal.get(self.word(i + 1))?;
            return ((tens == 20.0 || tens == 30.0) && ones < 10.0 && near(i + 1)).then_some((tens + ones, i + 2));
        }
        let mut forms = vec![t.word.clone()];
        if l.lang == "ar" {
            forms.extend(arabic_prefixes(&t.word).into_iter().map(|(_, rest)| rest));
        }
        let ended = |w: &String| l.ordinal_end.iter().filter_map(|e| w.strip_suffix(e.as_str())).find_map(|b| l.value.get(b)).filter(|v| is_int(**v) && **v <= 31.0);
        let v = forms.iter().find_map(|w| l.ordinal.get(w).or_else(|| ended(w))).copied()?;
        if l.lang == "ar" && near(i + 1) {
            let next = self.word(i + 1);
            if matches!(next, "عشر" | "عشره") {
                return Some((v + 10.0, i + 2));
            }
            let tens = arabic_prefixes(next).into_iter().filter(|(p, _)| p.starts_with('و')).find_map(|(_, w)| l.value.get(&w).copied());
            if let Some(tens) = tens.filter(|x| (*x == 20.0 || *x == 30.0) && v < 10.0) {
                return Some((v + tens, i + 2));
            }
        }
        Some((v, i + 1))
    }

    /// An ordinal is a day of a month when the month follows, or in English from "fourth" on, as "13th" is. Anything else
    /// ("the first time", السابع) is a weak number.
    fn ordinal_fact(&self, i: usize, day: f64, after: usize) -> Got {
        let (t, b) = (&self.toks, self.b);
        let link = matches!(self.word(after), "of" | "من");
        let at = if link { after + 1 } else { after };
        if day <= 31.0
            && at < t.len()
            && let Some((month, mn)) = b.month.at(t, at, false)
            && (link || self.may_join(at, None))
        {
            return Some(self.with_year(day, &month.name(), at + mn));
        }
        let english = t[i].latin && matches!(self.lang, "ar" | "ur" | "en");
        if english && !(after == i + 1 && b.en.ordinal_weak.contains(&t[i].word)) {
            return Some((Some(Fact::new("date", num_str(day), None)), after));
        }
        let mut f = Fact::new("number", day, None);
        f.weak = true;
        Some((Some(f), after))
    }

    /// SAR 9,000 or $500 or Rs. 5000 or ريال 500.
    fn unit_before(&self, i: usize) -> Option<(String, usize)> {
        for n in 1..=3 {
            if i >= n + self.used.get()
                && let Some((unit, hn)) = self.b.currency.at(&self.toks, i - n, false)
                && hn == n
                && (self.toks[i - n].latin || n > 1 || "$€£₹".contains(self.toks[i - n].text.as_str()))
                && !self.toks[i].gap.chars().any(|c| c == ',' || c == '،')
            {
                return Some((unit.name(), i - n));
            }
        }
        None
    }

    /// 'a week', 'an hour and a half', ساعة ونص, 'one' left out.
    fn one_unit(&self, i: usize) -> Got {
        let t = &self.toks;
        let a = small_word(&t[i].word);
        let j = if a { i + 1 } else { i };
        if j >= t.len() {
            return None;
        }
        let (unit, hn) = self.b.duration.at(t, j, false)?;
        let unit = unit.name();
        let nxt = j + hn;
        if let Some(extra) = self.look(nxt)
            && extra.kind == K::Part
            && extra.and
        {
            return Some((Some(Fact::new("duration", 1.0 + extra.v, Some(&unit))), nxt + 1));
        }
        let next3: Vec<&str> = t.iter().skip(nxt).take(3).map(|x| x.word.as_str()).collect();
        if a && next3 == ["and", "a", "half"] {
            return Some((Some(Fact::new("duration", 1.5, Some(&unit))), nxt + 3));
        }
        let after = !a && i > 0 && hn == 1 && self.b.one_unit_after.contains(self.word(i - 1)) && (nxt >= t.len() || self.b.weekday.at(t, nxt, false).is_none());
        if a || after {
            let mut f = Fact::new("duration", 1.0, Some(&unit));
            f.soft = true;
            f.weak = after; // لمدة شهر: compared, not listed
            return Some((Some(f), nxt));
        }
        None
    }
}

/// `(\d{1,2}):(\d{2})` on a folded word.
fn clock_digits(w: &str) -> Option<(u32, u32)> {
    let (h, m) = w.split_once(':')?;
    let digits = |s: &str| !s.is_empty() && s.chars().all(|c| c.is_ascii_digit());
    if !(digits(h) && digits(m) && (1..=2).contains(&h.len()) && m.len() == 2) {
        return None;
    }
    Some((h.parse().ok()?, m.parse().ok()?))
}

/// Python's `int(s)` for a string of digits; None where Python would raise.
fn py_int(s: &str) -> Option<u64> {
    let s = strip(s);
    if s.is_empty() || !s.chars().all(|c| c.is_ascii_digit()) {
        return None;
    }
    s.parse().ok()
}

fn all_digits(s: &str) -> bool {
    !s.is_empty() && s.chars().all(|c| c.is_ascii_digit())
}

/// '15,000' -> (15000, []); '1,50,000' -> (150000, []); '15.000' -> (15000, [15]); '2.5' -> (2.5, []).
pub fn read_digits(word: &str) -> Option<(f64, Vec<(String, Value)>)> {
    let w = word.replace(['٬', '،'], ",").replace('٫', ".");
    if w.contains(':') || w.contains('/') {
        return None;
    }
    let num = |s: &str| s.parse::<f64>().ok().map(tidy);
    // \d{1,3}(,\d{2,3})*,\d{3}(\.\d+)?
    let (int_part, frac) = match w.split_once('.') {
        Some((a, b)) => (a, Some(b)),
        None => (w.as_str(), None),
    };
    let groups: Vec<&str> = int_part.split(',').collect();
    let indian = groups.len() >= 2
        && groups.iter().all(|g| all_digits(g))
        && (1..=3).contains(&groups[0].len())
        && groups[1..groups.len() - 1].iter().all(|g| (2..=3).contains(&g.len()))
        && groups[groups.len() - 1].len() == 3
        && frac.is_none_or(all_digits);
    if indian {
        return Some((num(&w.replace(',', ""))?, Vec::new()));
    }
    // \d{1,3}(\.\d{3})+
    let dots: Vec<&str> = w.split('.').collect();
    if dots.len() >= 2 && dots.iter().all(|g| all_digits(g)) && (1..=3).contains(&dots[0].len()) && dots[1..].iter().all(|g| g.len() == 3) {
        let big = num(&w.replace('.', ""))?;
        let also = if dots.len() == 2 { vec![("number".to_string(), Value::Num(num(&w)?))] } else { Vec::new() };
        return Some((big, also));
    }
    // \d{1,3}(\.\d{3})+,\d{1,2}: 1.234,56
    if let Some((a, b)) = w.split_once(',')
        && a.contains('.')
        && all_digits(b)
        && b.len() <= 2
        && a.split('.').enumerate().all(|(n, g)| all_digits(g) && if n == 0 { g.len() <= 3 } else { g.len() == 3 })
    {
        return Some((num(&format!("{}.{b}", a.replace('.', "")))?, Vec::new()));
    }
    // \d+,\d{1,2}
    if let Some((a, b)) = w.split_once(',')
        && all_digits(a)
        && all_digits(b)
        && (1..=2).contains(&b.len())
    {
        return Some((num(&w.replace(',', "."))?, Vec::new()));
    }
    // \d+(\.\d+)?
    let plain = match w.split_once('.') {
        Some((a, b)) => all_digits(a) && all_digits(b),
        None => all_digits(&w),
    };
    if plain {
        return Some((num(&w)?, Vec::new()));
    }
    None
}

/// '10 to 15 thousand', دس پندرہ ہزار, "four to five hundred", "between 5 and 10,000": the first number takes the
/// thousand and the unit of the second. "12 thousand and 15 thousand dollars": only the unit.
fn share_range(facts: &mut [Fact], chars: &[char], lang: &str) {
    let (l, range_words) = (lists(), &book(lang).range_words);
    for idx in 0..facts.len().saturating_sub(1) {
        let (left, right) = facts.split_at_mut(idx + 1);
        let (a, b) = (&mut left[idx], &right[0]);
        if a.kind != "number" || !matches!(b.kind.as_str(), "number" | "amount" | "percent" | "duration") {
            continue;
        }
        let (Some(mut av), Some(bv)) = (a.value.num(), b.value.num()) else { continue };
        let raw = slice(chars, a.end.max(0) as usize, b.start.max(0) as usize);
        let link = raw.trim_matches(|c| matches!(c, ' ' | '-' | '–' | 'ـ'));
        let middle = fold(link, "ar");
        let size = b.size.unwrap_or(1.0);
        let digits = |f: &Fact| f.text.chars().any(is_decimal);
        // "4 10,000 riyal cheques": two numbers in digits with only a space between are a range when they are close
        let apart = digits(a) && digits(b) && !raw.contains(['-', '–']) && bv > 3.0 * av * size;
        let and = matches!(middle.as_str(), "and" | "و" | "اور" | "aur");
        let between = || {
            let to = (a.start.max(0) as usize).min(chars.len());
            let words = tokens_of(&chars[to.saturating_sub(24)..to], "ar");
            words.iter().rev().take(2).any(|t| l.between.contains(&t.word))
        };
        let joined = (middle.is_empty() && !apart) || range_words.contains(&fold(link, lang)) || middle == "ل" || (and && between());
        if !joined && !(and && size > 1.0 && a.size == b.size) {
            continue;
        }
        if joined && size > 1.0 && av < bv / size && av < 1000.0 {
            let zeros = b.text.contains("000") || (digits(b) && fold(&b.text, "ar").contains("000"));
            if zeros {
                a.also.push(("number".into(), Value::Num(av))); // or five riyals to 10,000
            }
            av = tidy(av * size);
            a.value = Value::Num(av);
        }
        if ((av < bv || l.or_words.contains(&middle) || !joined) && b.unit.as_ref().is_some_and(|u| !u.is_empty())) || b.kind == "percent" {
            a.kind = b.kind.clone();
            a.unit = b.unit.clone();
            a.soft |= a.kind == "duration" && av == 1.0 && bv == 2.0; // ایک دو دن is "a couple of days" too
        }
    }
}

// ---------------------------------------------------------------- what the app calls

const ROMAN: [&str; 34] = [
    "hai", "hain", "nahi", "nahin", "ka", "ki", "ke", "ko", "se", "mein", "aur", "kya", "karo", "karna", "hoga", "kal", "aaj", "theek", "acha", "bhi", "tak",
    "hazar", "rupay", "wala", "yeh", "mujhe", "hum", "aap", "baje", "ga", "gi", "ge", "ji", "haan",
];

/// Only for tests and old files. In a call, the speech engine tells the language of each word.
pub fn guess_lang(text: &str) -> &'static str {
    if text.chars().any(|c| "ٹڈڑںےھہگچپژ".contains(c)) || text.contains("ہے") || text.contains("ہیں") {
        return "ur";
    }
    if text.chars().any(|c| ('\u{0600}'..='\u{06ff}').contains(&c)) {
        return "ar";
    }
    let lower = text.to_lowercase();
    let roman = lower.split(|c: char| !c.is_ascii_lowercase()).filter(|w| !w.is_empty()).any(|w| ROMAN.contains(&w));
    if roman { "ur-Latn" } else { "en" }
}

/// Every fact of a line.
pub fn read(text: &str, lang: Option<&str>) -> Vec<Fact> {
    let lang = lang.unwrap_or_else(|| guess_lang(text));
    Reader::new(text, lang).facts()
}

/// What a word can mean for a price, a date or a "not" when no fact explains it.
#[derive(Clone, Copy, Debug, PartialEq)]
pub(crate) enum Mark {
    None,
    Digits,
    Number,
    /// Money, percent, a week, a month.
    Unit,
    /// Before, after, in the morning, at night.
    Side,
}

/// A line read for comparing it with another one.
pub(crate) struct Line {
    pub chars: Vec<char>,
    pub toks: Vec<Token>,
    /// The facts and the weak numbers, in the order of the line.
    pub every: Vec<Fact>,
    pub marks: Vec<Mark>,
    /// The number that starts at each word, also where it is no fact ("one thing").
    pub loose: Vec<Option<f64>>,
    /// "wrong", "free", "only": the other language may say them with a "not".
    pub maybe_not: Vec<Fact>,
    /// "including", شامل.
    pub include: bool,
}

pub(crate) fn line(text: &str, lang: &str) -> Line {
    let r = Reader::new(text, lang);
    let (mut every, weak) = r.facts_and_weak();
    every.extend(weak);
    every.sort_by_key(|f| f.start);
    let (b, t) = (r.b, &r.toks);
    let arabic = r.lang == "ar";
    let mark = |i: usize| {
        if t[i].word.chars().any(|c| c.is_ascii_digit()) {
            return Mark::Digits;
        }
        let number = r.look(i).is_some_and(|k| !matches!(k.kind, K::Digits | K::Point | K::And | K::Small | K::Less));
        if number || r.ordinal(i).is_some() {
            return Mark::Number;
        }
        let unit = [&b.currency, &b.percent, &b.duration].iter().any(|p| p.at(t, i, arabic).is_some());
        if unit || (arabic && [&b.currency_dual, &b.duration_dual].iter().any(|p| p.at(t, i, true).is_some())) {
            return Mark::Unit;
        }
        if [&b.before, &b.after].iter().any(|p| p.at(t, i, false).is_some()) || r.part_of_day(i).is_some() { Mark::Side } else { Mark::None }
    };
    let maybe_not = (0..t.len())
        .filter_map(|i| {
            let (_, n) = b.maybe_not.at(t, i, false)?;
            let mut f = Fact::new("not", "not", None);
            (f.start, f.end) = (t[i].start as i64, t[i + n - 1].end as i64);
            f.text = slice(&r.chars, t[i].start, t[i + n - 1].end);
            Some(f)
        })
        .collect();
    Line {
        marks: (0..t.len()).map(mark).collect(),
        loose: (0..t.len()).map(|i| r.number(i).map(|n| n.value)).collect(),
        include: t.iter().any(|x| b.include.contains(&x.word)),
        maybe_not,
        every,
        toks: r.toks.clone(),
        chars: r.chars,
    }
}

/// Every number in a short answer, also digit by digit: 'fifty, five-zero' -> {50}, 'one five' -> {15}. Used to close
/// the question 'One-five or five-zero?' when the other person answers it. Sorted, each once.
pub fn said_numbers(text: &str, lang: Option<&str>) -> Vec<f64> {
    let lang = lang.unwrap_or_else(|| guess_lang(text));
    let r = Reader::new(text, lang);
    let mut out: Vec<f64> = Vec::new();
    for v in r.facts().iter().filter_map(|f| f.value.num()) {
        if !out.contains(&v) {
            out.push(v);
        }
    }
    let mut run = String::new();
    for i in 0..=r.toks.len() {
        let k = if i < r.toks.len() { r.look(i) } else { None };
        if let Some(k) = k
            && k.kind == K::Value
            && is_int(k.v)
            && k.v <= 9.0
            && !k.and
        {
            run.push_str(&num_str(k.v));
            continue;
        }
        if run.chars().count() >= 2 {
            let singles: Vec<f64> = run.chars().filter_map(|c| c.to_digit(10)).map(f64::from).collect();
            out.retain(|v| !singles.contains(v));
            if let Ok(whole) = run.parse::<f64>()
                && !out.contains(&whole)
            {
                out.push(whole);
            }
        }
        run.clear();
    }
    out.sort_by(f64::total_cmp);
    out
}

/// 'yes', 'no' or 'not yet' for a reply. Inshallah and 'let me see' are 'not yet', never 'yes', and so is a yes with a
/// 'but', an 'if' or a 'not' behind it. "Five thousand is fine" is a yes; a question never answers.
pub fn answer(text: &str, lang: Option<&str>) -> Option<&'static str> {
    let lang = lang.unwrap_or_else(|| guess_lang(text));
    let r = Reader::new(text, lang);
    let (toks, b) = (&r.toks, r.b);
    let mut found: Vec<String> = Vec::new();
    let mut explained = vec![false; toks.len()];
    let mut i = 0;
    while i < toks.len() {
        match b.answer.at(toks, i, false) {
            Some((hit, n)) => {
                found.push(hit.name());
                explained[i..i + n].fill(true);
                i += n;
            }
            None => i += 1,
        }
    }
    let accepts = |n: usize| toks.get(n).is_some_and(|t| b.accepts.contains(&t.word));
    let asks = toks.first().is_some_and(|t| b.asks.contains(&t.word)) && !explained[0] && !accepts(1) && !explained.get(1).is_some_and(|x| *x);
    if asks || text.trim_end().ends_with(['?', '؟']) {
        return None;
    }
    let (facts, weak) = r.facts_and_weak();
    let value = facts.iter().any(|f| matches!(f.kind.as_str(), "amount" | "percent" | "number" | "duration" | "time" | "date"))
        || weak.iter().any(|f| f.value.num().is_some_and(|v| v >= 100.0));
    let not = facts.iter().any(|f| f.kind == "not" && toks.iter().zip(&explained).any(|(t, known)| t.start as i64 == f.start && !known));
    let accepted = (0..toks.len()).any(accepts) && (value || (0..toks.len()).all(accepts));
    let has = |x: &str| found.iter().any(|f| f == x);
    if has("not yet") || has("no") {
        return Some(if has("not yet") { "not yet" } else { "no" });
    }
    if !has("yes") && !accepted {
        return None;
    }
    if toks.iter().any(|t| b.buts.contains(&t.word)) {
        return Some("not yet");
    }
    Some(match (not, has("yes")) {
        (false, _) => "yes",
        (true, true) => "not yet",
        (true, false) => "no",
    })
}

/// Urdu 'kal' is yesterday or tomorrow. The verb tells which one, first the verb of its own part of the line. None = ask,
/// do not guess.
pub fn which_day(text: &str, lang: Option<&str>) -> Option<&'static str> {
    let lang = language(lang.unwrap_or_else(|| guess_lang(text)));
    let toks = tokens(text, lang);
    let kal = &lists().kal;
    // nothing to decide without a "kal"
    let k = (0..toks.len()).find(|n| book(lang).day.at(&toks, *n, false).is_some_and(|(day, _)| day.name() == "kal"))?;
    if toks.get(k + 1).is_some_and(|t| t.gap.trim().is_empty() && kal["unclear_after"].contains(&fold(&t.word, "ur"))) {
        return None; // کل کی میٹنگ, کل سے
    }
    let mark = |t: &Token| t.gap.contains([',', '،', '.', '!', '?', '؟', ';', '؛', '۔']);
    let from = (1..=k).rev().find(|n| mark(&toks[*n])).unwrap_or(0);
    let to = (k + 1..toks.len()).find(|n| mark(&toks[*n])).unwrap_or(toks.len());
    let decide = |toks: &[Token]| {
        let has = |k: &str| toks.iter().any(|t| kal[k].contains(&fold(&t.word, "ur")));
        match (has("future"), has("past"), has("done"), has("plan")) {
            (true, true, ..) => None,
            (true, ..) => Some(true),
            (_, true, ..) | (_, _, true, _) => Some(false),
            (.., plan) => plan.then_some(true),
        }
    };
    decide(&toks[from..to]).or_else(|| decide(&toks)).map(|future| if future { "tomorrow" } else { "yesterday" })
}

/// True when the engine wrote in the wrong letters (Urdu in Hindi letters is the common one). Ask another engine.
pub fn wrong_script(text: &str, lang: &str) -> bool {
    let lang = language(lang);
    let letters: Vec<char> = text.chars().filter(|c| is_alpha(*c)).collect();
    if letters.is_empty() {
        return false;
    }
    let hindi = letters.iter().filter(|c| ('\u{0900}'..='\u{097f}').contains(*c)).count();
    let arabic = letters.iter().filter(|c| ('\u{0600}'..='\u{06ff}').contains(*c) || ('\u{fb50}'..='\u{feff}').contains(*c)).count();
    if hindi > 0 {
        return true;
    }
    if lang == "ar" && text.chars().filter(|c| "ٹڈڑںےہ".contains(*c)).count() >= 2 {
        return true;
    }
    lang == "ar" && arabic == 0
}
