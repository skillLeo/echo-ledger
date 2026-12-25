//! Key facts reader: finds prices, percents, numbers, how long, times, dates, weekdays, prayer
//! times, codes and every "not", in Arabic (standard and Gulf), Urdu, Roman Urdu and English. It only reads; it never
//! changes a word that was heard. Every word lives in `data/number_words.json`; every reader passes
//! `data/key_facts.json`.
//!
//! Where the Python reference crashes, this reader does the safe thing instead (each is a line in the shared table):
//! a token that folds to nothing (a lone ء) is no number and no "not"; a slash number that is no date (`1/2:3/4`,
//! `15.5/2/3`) is skipped. A language without its own word lists reads with the English lists, and every number in it
//! counts as one that sounds like another (it always gets the extra check).

use std::collections::{HashMap, HashSet};
use std::sync::OnceLock;
use std::sync::atomic::{AtomicU64, Ordering};

use serde_json::Value as J;

use crate::data::{number_words, strings};
use crate::text::{Token, fold, is_alpha, slice, strip, tokens, tokens_of};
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

/// Python dataclass equality: every field but the ones Python sets later (`size`, `maybe`) and the identity.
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

/// Two readings of the same sound that differ (`key_facts.Doubt`).
#[derive(Clone, Debug, PartialEq)]
pub struct Doubt {
    pub kind: String,
    /// What ear 1 heard.
    pub first: Option<Fact>,
    /// What ear 2 heard.
    pub second: Option<Fact>,
    /// differs, only first, only second
    pub reason: &'static str,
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
    weak: HashSet<String>,
    and: HashSet<String>,
    point: HashSet<String>,
    part_after: HashMap<String, f64>,
    less: HashSet<String>,
    prefix_part: HashMap<String, f64>,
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
        Words {
            lang: lang.to_string(),
            value: map("value"),
            hundred: set("hundred"),
            hundreds: map("hundreds"),
            scale: map("scale"),
            dual: map("dual_scale"),
            weak: set("weak"),
            and: set("and"),
            point: set("point"),
            part_after: map("part_after"),
            less: set("part_less"),
            prefix_part: map("prefix_part"),
            half: set("half"),
            quarter: set("quarter"),
            skip: Phrases::new(&Ordered::yes(&strings(&src["skip_phrases"])), lang),
        }
    }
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
    day: Phrases,
    prayer: Phrases,
    event: Phrases,
    before: Phrases,
    after: Phrases,
    not: HashSet<String>,
    not_skip: Phrases,
    answer: Phrases,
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
            day: Phrases::new(&Ordered::flip(&w["day_word"]), lang),
            prayer: Phrases::new(&Ordered::flip(&w["prayer"]), lang),
            event: Phrases::new(&Ordered::flip(&w["event"]), lang),
            before: Phrases::new(&Ordered::named(&list(&w["before"]), "before"), lang),
            after: Phrases::new(&Ordered::named(&list(&w["after"]), "after"), lang),
            not: negation.iter().map(|x| fold(x, lang)).collect(),
            not_skip: Phrases::new(&Ordered::yes(&negation_skip), lang),
            answer: Phrases::new(&Ordered::flip(&m["answer"]), lang),
        }
    }
}

/// The languages with their own word lists.
pub const LANGS: [&str; 4] = ["ar", "ur", "ur-Latn", "en"];

struct Lists {
    books: HashMap<&'static str, Book>,
    range_words: HashSet<String>,
    between: HashSet<String>,
    same_money: Vec<HashSet<String>>,
    month_needs_day: Vec<String>,
    two_meanings: HashMap<String, Vec<String>>,
    confusable: HashMap<String, Vec<Vec<f64>>>,
}

fn lists() -> &'static Lists {
    static LISTS: OnceLock<Lists> = OnceLock::new();
    LISTS.get_or_init(|| {
        let d = number_words();
        let range = strings(&d["range_link"]["words"]);
        Lists {
            books: LANGS.iter().map(|l| (*l, Book::new(l))).collect(),
            range_words: range.iter().map(|w| fold(w, "ur")).chain(range.iter().map(|w| fold(w, "ar"))).collect(),
            between: strings(&d["range_link"]["between"]).iter().map(|w| fold(w, "ar")).collect(),
            same_money: d["units"]["same_currency"].as_array().into_iter().flatten().map(|p| strings(p).into_iter().collect()).collect(),
            month_needs_day: strings(&d["when"]["month_needs_day"]),
            two_meanings: d["when"]["two_meanings"].as_object().into_iter().flatten().map(|(k, v)| (k.clone(), strings(v))).collect(),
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

/// The book of a language; a language without its own lists reads with the English ones.
pub fn book(lang: &str) -> &'static Book {
    let l = lists();
    l.books.get(lang).unwrap_or_else(|| &l.books["en"])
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
}

type Got = Option<(Option<Fact>, usize)>;

const TEEN_FIRST: [&str; 7] = ["احد", "احدي", "اثنا", "اثني", "اثنتا", "اثنتي", "ثنتا"];

struct Reader<'a> {
    chars: Vec<char>,
    lang: &'a str,
    b: &'static Book,
    toks: Vec<Token>,
}

impl<'a> Reader<'a> {
    fn new(text: &str, lang: &'a str) -> Self {
        let chars: Vec<char> = text.chars().collect();
        let toks = tokens_of(&chars, lang);
        Reader { chars, lang, b: book(lang), toks }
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
        let lists: Vec<&Words> = if t.latin && matches!(self.lang, "ar" | "ur" | "en") {
            vec![&self.b.en]
        } else if t.latin {
            vec![&self.b.words, &self.b.en]
        } else {
            vec![&self.b.words]
        };
        for l in lists {
            let mut forms: Vec<(&str, String)> = vec![("", t.word.clone())];
            if l.lang == "ar" {
                forms.extend(arabic_prefixes(&t.word));
            }
            for (joined, w) in forms {
                let has_and = joined.starts_with('و');
                if joined.ends_with("ال") && l.value.get(&w) == Some(&1.0) {
                    continue; // الوحدة = the unit, الواحد = each one
                }
                if l.lang == "ar" && TEEN_FIRST.contains(&w.as_str()) && matches!(self.word(i + 1), "عشر" | "عشره") {
                    return look(K::Teen, if w.starts_with("احد") { 11.0 } else { 12.0 }, has_and);
                }
                if let Some(&v) = l.value.get(&w) {
                    return look(K::Value, v, has_and);
                }
                if l.hundred.contains(&w) {
                    return look(K::Hundred, 100.0, has_and);
                }
                if let Some(&v) = l.hundreds.get(&w) {
                    return look(K::Hundreds, v, has_and);
                }
                if let Some(&v) = l.scale.get(&w) {
                    return look(K::Scale, v, has_and);
                }
                if let Some(&v) = l.dual.get(&w) {
                    return look(K::Dual, v, has_and);
                }
                if let Some(&v) = l.part_after.get(&w) {
                    return look(K::Part, v, has_and);
                }
                if l.less.contains(&w) && joined.is_empty() {
                    return look(K::Less, 0.0, false);
                }
                if let Some(&v) = l.prefix_part.get(&w) {
                    return look(K::BeforePart, v, false);
                }
                if l.half.contains(&w) {
                    return look(K::Half, 0.5, false);
                }
                if l.quarter.contains(&w) {
                    return look(K::Quarter, 0.25, false);
                }
                if l.point.contains(&w) {
                    return look(K::Point, 0.0, false);
                }
                if l.and.contains(&w) && joined.is_empty() {
                    return look(K::And, 0.0, false);
                }
            }
        }
        if small_word(&t.word) {
            return look(K::Small, 0.0, false);
        }
        None
    }

    fn is_weak(&self, i: usize) -> bool {
        let t = &self.toks[i];
        let l = if t.latin && matches!(self.lang, "ar" | "ur" | "en") { &self.b.en } else { &self.b.words };
        l.weak.contains(&t.word) || (l.lang == "ar" && arabic_prefixes(&t.word).iter().any(|(_, rest)| l.weak.contains(rest)))
    }

    // ---- a whole number phrase
    /// Reads the number that starts at token i (`Reader.number`).
    fn number(&self, i: usize) -> Option<NumberRead> {
        let (mut total, mut cur, mut last_scale): (f64, Option<f64>, Option<f64>) = (0.0, None, None);
        let mut also: Vec<(String, Value)> = Vec::new();
        let mut j = i;
        let mut said_and = false;
        while let Some(k) = self.look(j) {
            let has_and = k.and || said_and;
            if j > i && !self.may_join(j, if cur.is_none() { last_scale } else { None }) {
                break;
            }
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
                let fits = nxt.is_some_and(|n| matches!(n.kind, K::Hundred | K::Scale | K::Half | K::Quarter));
                let big = nxt.is_some_and(|n| matches!(n.kind, K::Hundred | K::Scale));
                if !fits || (cur.is_some_and(|c| c != 0.5) && big) {
                    break;
                }
                j += 1;
                continue;
            }
            let mut step: Option<usize> = None;
            match k.kind {
                K::Digits => {
                    let Some((got, more)) = read_digits(self.word(j)) else { break };
                    if cur.is_some() || (total != 0.0 && got >= last_scale.unwrap_or(0.0)) {
                        break;
                    }
                    cur = Some(got);
                    also.extend(more);
                    step = Some(1);
                    if let Some(s) = self.toks.get(j + 1)
                        && matches!(s.word.as_str(), "k" | "m" | "mn" | "bn")
                        && (s.gap.is_empty() || s.word == "k")
                    {
                        let times = match s.word.as_str() {
                            "k" => 1e3,
                            "m" | "mn" => 1e6,
                            _ => 1e9,
                        };
                        total += got * times;
                        cur = None;
                        last_scale = Some(1000.0);
                        step = Some(2);
                    }
                }
                K::Teen => {
                    if cur.is_none_or(|c| py_mod(c, 100.0) == 0.0) {
                        cur = Some(cur.unwrap_or(0.0) + k.v);
                        step = Some(2);
                    }
                }
                K::Value => {
                    let only_space = strip(&self.toks[j].gap).is_empty();
                    if let Some(new) = self.join(cur, k.v, has_and, total, only_space) {
                        if let Some(c) = cur
                            && (1.0..=12.0).contains(&c)
                            && new >= 100.0
                            && k.v < 60.0
                        {
                            also.push(("time".into(), Value::Num(c * 60.0 + k.v)));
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
                        cur = Some(c * 100.0);
                        step = Some(1);
                    }
                    _ => {}
                },
                K::Hundreds => {
                    if cur.is_none() {
                        cur = Some(k.v);
                        step = Some(1);
                    }
                }
                K::Scale | K::Dual => {
                    let times = if k.kind == K::Dual { 2.0 } else { 1.0 };
                    let size = py_floordiv(k.v, times);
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
                    if let Some(c) = cur {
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
            total += c * 1000.0; // five hundred K
            cur = None;
            last_scale = Some(1000.0);
            j += 1;
        }
        if j == i || (cur.is_none() && total == 0.0) {
            return None;
        }
        let value = tidy(total + cur.unwrap_or(0.0));
        let size = if cur.is_none() { last_scale.filter(|s| *s != 0.0).unwrap_or(1.0) } else { 1.0 };
        Some(NumberRead { value, next: j, also, size })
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
        if lang == "en" && (1.0..=99.0).contains(&cur) && (10.0..=99.0).contains(&v) && !has_and && total == 0.0 && only_space {
            return Some(cur * 100.0 + v); // nine fifty, twenty twenty six
        }
        None
    }

    fn english_pair(&self, v: f64) -> bool {
        self.lang == "en" || self.toks.iter().any(|t| t.latin && self.b.en.value.get(&t.word) == Some(&v))
    }

    fn may_join(&self, j: usize, after_scale: Option<f64>) -> bool {
        let gap = &self.toks[j].gap;
        if gap.chars().any(|c| matches!(c, '.' | '?' | '!' | '؟' | ';' | ':' | '/' | '\n')) {
            return false;
        }
        !gap.chars().any(|c| c == ',' || c == '،') || after_scale.is_some_and(|s| s != 0.0)
    }

    /// 'half' and 'ربع' count only in front of a million, a percent or an hour.
    fn has_thing_after(&self, j: usize) -> bool {
        let mut j = j;
        while j < self.toks.len() && small_word(&self.toks[j].word) {
            j += 1;
        }
        self.look(j).is_some_and(|k| matches!(k.kind, K::Scale | K::Hundred))
            || (j < self.toks.len() && (self.b.duration.at(&self.toks, j, false).is_some() || self.b.percent.at(&self.toks, j, false).is_some()))
    }

    fn clock_context(&self, i: usize) -> bool {
        i > 0 && self.b.clock_before.at(&self.toks, i - 1, false).is_some()
    }

    // ---- the whole line
    fn facts(&self) -> Vec<Fact> {
        let t = &self.toks;
        let mut out: Vec<Fact> = Vec::new();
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
                    f.start = t[i].start as i64;
                }
                f.end = t[nxt.max(1) - 1].end as i64;
                f.text = slice(&self.chars, f.start as usize, f.end.max(0) as usize);
                out.push(f);
            }
            i = nxt.max(i + 1);
        }
        share_range(&mut out, &self.chars);
        out.retain(|f| !(f.maybe && f.kind == "number" && f.value.num().is_some_and(|v| v < 100.0)));
        out
    }

    fn skip_phrase(&self, i: usize) -> Got {
        let hit = self.b.words.skip.at(&self.toks, i, false).or_else(|| self.b.en.skip.at(&self.toks, i, false))?;
        Some((None, i + hit.1))
    }

    /// 500 a month and 500 a year are not the same price.
    fn how_often(&self, i: usize, out: &[Fact]) -> Got {
        let (per, n) = self.b.per.at(&self.toks, i, false)?;
        if small_word(&self.toks[i].word)
            && !out.last().is_some_and(|l| matches!(l.kind.as_str(), "amount" | "number" | "percent") && self.toks[i].start as i64 - l.end <= 1)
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
        if self.b.not.contains(w) {
            return Some((Some(Fact::new("not", "not", None)), i + 1));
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
            && (0.0..=24.0).contains(&n.value)
        {
            return Some(self.time_fact(n.value, n.next, i));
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

    fn time_fact(&self, hours: f64, j: usize, i: usize) -> (Option<Fact>, usize) {
        let (mut minutes, mut half): (f64, Option<String>) = (py_round_int(hours * 60.0), None);
        let mut j = j;
        let end = (j + 3).min(self.toks.len());
        for n in j..end {
            if let Some((hit, m)) = self.b.pm.at(&self.toks, n, false).or_else(|| self.b.am.at(&self.toks, n, false)) {
                half = Some(hit.name());
                j = n + m;
                break;
            }
        }
        if half.is_none() {
            // شام پانچ بجے: the part of the day comes first
            for back in 1..=3 {
                if i >= back
                    && let Some((hit, _)) = self.b.pm.at(&self.toks, i - back, false).or_else(|| self.b.am.at(&self.toks, i - back, false))
                {
                    half = Some(hit.name());
                    break;
                }
            }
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
            && hit.name() == "ramadan"
        {
            return Some((Some(Fact::new("event", hit.name(), None)), i + n));
        }
        if let Some((hit, n)) = b.day.at(t, i, false) {
            let name = hit.name();
            let mut f = Fact::new("day", name.clone(), None);
            f.two_meanings = lists().two_meanings.get(&name).cloned().unwrap_or_default();
            return Some((Some(f), i + n));
        }
        let weekday = b.weekday.at(t, i, false).or_else(|| {
            let first = t[i].word.chars().next();
            if self.lang == "ar" && first.is_some_and(|c| "وبلف".contains(c)) { b.weekday.at(t, i, true) } else { None }
        });
        if let Some((hit, n)) = weekday {
            return Some((Some(Fact::new("weekday", hit.name(), None)), i + n));
        }
        if self.lang.starts_with("ur")
            && matches!(t[i].word.as_str(), "هفته" | "هفتي" | "hafta" | "hafte")
            && i + 1 < t.len()
            && matches!(t[i + 1].word.as_str(), "كو" | "ko")
        {
            let mut f = Fact::new("weekday", "saturday", None);
            f.two_meanings = vec!["week".into(), "saturday".into()];
            return Some((Some(f), i + 2));
        }
        if let Some((hit, mn)) = b.month.at(t, i, false) {
            let month = hit.name();
            let nxt = i + mn;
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
            if !lists().month_needs_day.contains(&t[i].word) {
                return Some((Some(Fact::new("month", month, None)), nxt));
            }
        }
        None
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
        let len = w.chars().count();
        if len > 0 && w.chars().all(|c| c.is_ascii_digit()) && (len >= 7 || (len > 1 && w.starts_with('0'))) {
            return Some((Some(Fact::new("code", w, None)), i + 1));
        }
        None
    }

    fn number_fact(&self, i: usize, _out: &[Fact]) -> Got {
        let (t, b) = (&self.toks, self.b);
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
            if w.contains('/') {
                let p: Vec<&str> = w.split('/').collect();
                if p.len() == 3
                    && let (Some(d), Some(mo)) = (py_int(p[0]), py_int(p[1]))
                    && d <= 31
                    && mo <= 12
                {
                    return Some((Some(Fact::new("date", format!("{d}-{mo}"), None)), i + 1));
                }
                return Some((None, i + 1));
            }
        }
        let Some(n) = self.number(i) else { return self.one_unit(i) };
        let (value, mut j, also, size) = (n.value, n.next, n.also, n.size);
        let single = j == i + 1;
        let mut fact = Fact::new("number", value, None).with_also(&also).sized(size);
        let nxt = j;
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
                let f = Fact::new("amount", value, Some(&unit.name())).with_also(&also).sized(size);
                return Some((Some(f), j + hn));
            }
            let mut k = j;
            while k < t.len() && k < j + 2 && matches!(t[k].word.as_str(), "business" | "working" | "calendar" | "full" | "more" | "كامله" | "مكمل") {
                k += 1;
            }
            let hit = if k < t.len() { b.duration.at(t, k, false) } else { None };
            if let Some((unit, hn)) = hit
                && !(unit.name() == "week" && k + 1 < t.len() && matches!(t[k + 1].word.as_str(), "كو" | "ko"))
            {
                let mut f = Fact::new("duration", value, Some(&unit.name())).with_also(&also);
                f.soft = value == 1.0;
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
            let mut f = Fact::new("amount", value, Some(&unit)).with_also(&also).sized(size);
            f.start = t[at].start as i64;
            return Some((Some(f), nxt));
        }
        if single && self.is_weak(i) {
            let k = if j < t.len() && lists().range_words.contains(&t[j].word) { j + 1 } else { j };
            let n2 = if k < t.len() && self.may_join(k, None) { self.number(k) } else { None };
            if n2.is_none_or(|n2| n2.value <= value) {
                return Some((None, nxt));
            }
            fact.maybe = true; // دو تین دن: "two" counts only as the start of "two or three days"
        }
        Some((Some(fact), nxt))
    }

    /// SAR 9,000 or $500 or Rs. 5000 or ريال 500.
    fn unit_before(&self, i: usize) -> Option<(String, usize)> {
        for n in 1..=3 {
            if i >= n
                && let Some((unit, hn)) = self.b.currency.at(&self.toks, i - n, false)
                && hn == n
                && (self.toks[i - n].latin || n > 1 || "$€£".contains(self.toks[i - n].text.as_str()))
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
        if a {
            let mut f = Fact::new("duration", 1.0, Some(&unit));
            f.soft = true;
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

/// '10 to 15 thousand' and دس پندرہ ہزار: the first number takes the thousand and the unit of the second.
fn share_range(facts: &mut [Fact], chars: &[char]) {
    let l = lists();
    for idx in 0..facts.len().saturating_sub(1) {
        let (left, right) = facts.split_at_mut(idx + 1);
        let (a, b) = (&mut left[idx], &right[0]);
        if a.kind != "number" || !matches!(b.kind.as_str(), "number" | "amount" | "percent" | "duration") {
            continue;
        }
        let (Some(av), Some(bv)) = (a.value.num(), b.value.num()) else { continue };
        let middle_raw = slice(chars, a.end.max(0) as usize, b.start.max(0) as usize);
        let middle = fold(middle_raw.trim_matches(|c| matches!(c, ' ' | '-' | '–' | 'ـ')), "ar");
        let before_toks = tokens_of(&chars[..(a.start.max(0) as usize).min(chars.len())], "ar");
        let before: Vec<&str> = before_toks.iter().rev().take(2).map(|t| t.word.as_str()).collect();
        let joined = middle.is_empty()
            || l.range_words.contains(&middle)
            || middle == "ل"
            || (matches!(middle.as_str(), "and" | "و" | "اور" | "aur") && before.iter().any(|w| l.between.contains(*w)));
        if !joined {
            continue;
        }
        let size = b.size.unwrap_or(1.0);
        let mut av = av;
        if size > 1.0 && av < bv / size && av < 1000.0 {
            av = tidy(av * size);
            a.value = Value::Num(av);
        }
        if (av < bv && b.unit.as_ref().is_some_and(|u| !u.is_empty())) || b.kind == "percent" {
            a.kind = b.kind.clone();
            a.unit = b.unit.clone();
        }
    }
}

// ---------------------------------------------------------------- what the app calls

const ROMAN: [&str; 37] = [
    "hai", "hain", "nahi", "nahin", "ka", "ki", "ke", "ko", "se", "mein", "aur", "kya", "karo", "karna", "hoga", "kal", "aaj", "theek", "acha", "bhi", "tak",
    "hazar", "rupay", "wala", "yeh", "mujhe", "hum", "aap", "baje", "ga", "gi", "ge", "ji", "haan", "ka", "ki", "ke",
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

/// 'yes', 'no' or 'not yet' for a short reply. Inshallah and 'let me see' are 'not yet', never 'yes'.
pub fn answer(text: &str, lang: Option<&str>) -> Option<&'static str> {
    let lang = lang.unwrap_or_else(|| guess_lang(text));
    let toks = tokens(text, lang);
    let b = book(lang);
    let mut found: Vec<String> = Vec::new();
    let mut i = 0;
    while i < toks.len() {
        match b.answer.at(&toks, i, false) {
            Some((hit, n)) => {
                found.push(hit.name());
                i += n;
            }
            None => i += 1,
        }
    }
    let but: HashSet<String> = ["but", "if", "only if", "بس", "لكن", "لو", "إذا", "لیکن", "مگر", "اگر", "lekin", "magar", "agar", "par"]
        .iter()
        .map(|w| fold(w, lang))
        .collect();
    let has = |x: &str| found.iter().any(|f| f == x);
    if !found.is_empty() && has("yes") && toks.iter().any(|t| but.contains(&t.word)) {
        return Some("not yet"); // "yes, but ..." is not a clear yes
    }
    ["not yet", "no", "yes"].into_iter().find(|best| has(best))
}

/// Urdu 'kal' is yesterday or tomorrow. The verb tells which one. None = ask, do not guess.
pub fn which_day(text: &str, lang: Option<&str>) -> Option<&'static str> {
    let lang = lang.unwrap_or_else(|| guess_lang(text));
    let w: HashSet<String> = tokens(text, lang).into_iter().map(|t| t.word).collect();
    let mut future: HashSet<String> = ["گا", "گی", "گے", "ga", "gi", "ge", "gay", "gy", "رہا", "رہے", "رہی"].iter().map(|x| fold(x, lang)).collect();
    future.extend(["ga", "gi", "ge", "gay", "hoga", "hogi", "karenge", "karunga", "ayega", "dunga"].map(String::from));
    let mut past: HashSet<String> = ["تھا", "تھی", "تھے", "گیا", "گئی", "دیا", "آیا"].iter().map(|x| fold(x, lang)).collect();
    past.extend(["tha", "thi", "thay", "gaya", "gayi", "diya", "aya", "kiya"].map(String::from));
    let (f, p) = (w.iter().any(|x| future.contains(x)), w.iter().any(|x| past.contains(x)));
    if f == p {
        return None;
    }
    Some(if f { "tomorrow" } else { "yesterday" })
}

/// True when the engine wrote in the wrong letters (Urdu in Hindi letters is the common one). Ask another engine.
pub fn wrong_script(text: &str, lang: &str) -> bool {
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

const COUNT: [&str; 7] = ["amount", "percent", "number", "duration", "time", "date", "code"];
const MIXED: [&str; 6] = ["amount", "number", "duration", "time", "date", "code"];

fn readings(f: &Fact) -> Vec<(String, Value)> {
    let kind = if f.kind == "time" || f.kind == "date" { f.kind.clone() } else { "number".to_string() };
    let mut out = vec![(kind, f.value.clone())];
    out.extend(f.also.iter().cloned());
    out
}

fn units_fit(a: &Fact, b: &Fact) -> bool {
    a.unit == b.unit || a.unit.is_none() || b.unit.is_none()
}

/// Whether two facts of two readings say the same (`key_facts.same`).
pub fn same(a: &Fact, b: &Fact) -> bool {
    if a.kind == "day" && b.kind == "day" {
        let in_list = |v: &Value, list: &[String]| v.as_str().is_some_and(|v| list.iter().any(|m| m == v));
        return a.value == b.value || in_list(&b.value, &a.two_meanings) || in_list(&a.value, &b.two_meanings);
    }
    if a.kind != b.kind && !(MIXED.contains(&a.kind.as_str()) && MIXED.contains(&b.kind.as_str())) {
        return false;
    }
    if a.kind == "code" || b.kind == "code" {
        return a.value.py_str() == b.value.py_str();
    }
    if a.kind == "date" && b.kind == "date" {
        // "the 15th" and "15 January" can be the same day
        let (x, y) = (a.value.py_str(), b.value.py_str());
        return x.split('-').zip(y.split('-')).all(|(p, q)| p == q) && units_fit(a, b);
    }
    if a.kind == "time" && b.kind == "time" {
        let fit = match (a.value.num(), b.value.num()) {
            (Some(x), Some(y)) => py_mod(x, 720.0) == py_mod(y, 720.0),
            _ => false,
        };
        return fit && units_fit(a, b);
    }
    let (ra, rb) = (readings(a), readings(b));
    if !ra.iter().any(|x| rb.iter().any(|y| x.0 == y.0 && x.1 == y.1)) {
        return false;
    }
    if units_fit(a, b) {
        return true;
    }
    let pair: HashSet<String> = [a.unit.clone().unwrap_or_default(), b.unit.clone().unwrap_or_default()].into_iter().collect();
    lists().same_money.contains(&pair)
}

/// Lines up the facts of two readings of the same sound. Everything that does not match is a doubt.
pub fn compare_facts(a_all: &[Fact], b_all: &[Fact], other_language: bool) -> Vec<Doubt> {
    let mut out = Vec::new();
    let groups: [&[&str]; 4] = [&COUNT, &["month", "weekday", "day", "prayer", "event"], &["per"], &["not"]];
    for group in groups {
        let a: Vec<&Fact> = a_all.iter().filter(|f| group.contains(&f.kind.as_str())).collect();
        let b: Vec<&Fact> = b_all.iter().filter(|f| group.contains(&f.kind.as_str())).collect();
        if group == ["not"] {
            if other_language && a.is_empty() == b.is_empty() {
                continue;
            }
            if a.len() != b.len() {
                let first_longer = a.len() > b.len();
                out.push(Doubt {
                    kind: "not".into(),
                    first: if first_longer { a.last().map(|f| (*f).clone()) } else { None },
                    second: if first_longer { None } else { b.last().map(|f| (*f).clone()) },
                    reason: if first_longer { "only first" } else { "only second" },
                });
            }
            continue;
        }
        // longest common row of equal facts
        let (n, m) = (a.len(), b.len());
        let mut l = vec![vec![0usize; m + 1]; n + 1];
        for i in (0..n).rev() {
            for j in (0..m).rev() {
                l[i][j] = if same(a[i], b[j]) { l[i + 1][j + 1] + 1 } else { l[i + 1][j].max(l[i][j + 1]) };
            }
        }
        let (mut i, mut j) = (0, 0);
        let (mut left_a, mut left_b): (Vec<&Fact>, Vec<&Fact>) = (Vec::new(), Vec::new());
        let flush = |left_a: &mut Vec<&Fact>, left_b: &mut Vec<&Fact>, out: &mut Vec<Doubt>| {
            for k in 0..left_a.len().max(left_b.len()) {
                let (x, y) = (left_a.get(k).copied(), left_b.get(k).copied());
                if (x.is_none() && y.is_some_and(|y| y.soft)) || (y.is_none() && x.is_some_and(|x| x.soft)) {
                    continue;
                }
                let kind = x.or(y).map(|f| f.kind.clone()).unwrap_or_default();
                let reason = match (x, y) {
                    (Some(_), Some(_)) => "differs",
                    (Some(_), None) => "only first",
                    _ => "only second",
                };
                out.push(Doubt { kind, first: x.cloned(), second: y.cloned(), reason });
            }
            left_a.clear();
            left_b.clear();
        };
        while i < n || j < m {
            if i < n && j < m && same(a[i], b[j]) && l[i][j] == l[i + 1][j + 1] + 1 {
                flush(&mut left_a, &mut left_b, &mut out);
                i += 1;
                j += 1;
            } else if j >= m || (i < n && l[i + 1][j] >= l[i][j + 1]) {
                left_a.push(a[i]);
                i += 1;
            } else {
                left_b.push(b[j]);
                j += 1;
            }
        }
        flush(&mut left_a, &mut left_b, &mut out);
    }
    out
}

/// Two readings of the same sound (ear 1 and ear 2), or a line and its translation (give `second_lang`).
pub fn compare(first: &str, second: &str, lang: Option<&str>, second_lang: Option<&str>) -> Vec<Doubt> {
    let mut a = read(first, lang);
    let b = read(second, second_lang.or(lang));
    let other = second_lang.is_some_and(|s| !s.is_empty() && Some(s) != lang);
    if other {
        for f in a.iter_mut() {
            // کل is already decided by the verb when it can be
            if f.kind == "day"
                && !f.two_meanings.is_empty()
                && let Some(d) = which_day(first, lang)
                && f.value == Value::from("kal")
            {
                f.value = Value::from(d);
                f.two_meanings.clear();
            }
        }
    }
    compare_facts(&a, &b, other)
}

/// Seven and nine, fifteen and fifty: ask the second engine even when the first one is sure.
pub fn sounds_like_another(fact: &Fact, lang: &str) -> bool {
    let Some(v) = fact.value.num() else { return false };
    let Some(pairs) = lists().confusable.get(lang) else { return true };
    let mut parts = vec![v];
    for s in [1000.0, 100000.0, 1000000.0, 10000000.0] {
        if v >= s {
            parts.push(v / s);
            parts.push(py_mod(v, s));
        }
    }
    parts.iter().filter(|p| **p != 0.0).any(|p| pairs.iter().any(|pair| pair.contains(p)))
}
