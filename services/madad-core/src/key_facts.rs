//! Key facts reader: finds prices, percents, numbers, how long, times, dates, weekdays, prayer
//! times, codes and every "not", in Arabic (standard and Gulf), Urdu, Roman Urdu and English. It only reads; it never
//! changes a word that was heard. Every word lives in `data/number_words.json`; every reader passes
//! `data/key_facts.json`.
//!
//! Where the Python reference crashes, this reader does the safe thing instead (each is a line in the shared table):
//! a token that folds to nothing (a lone ء) is no number and no "not"; a slash number that is no date (`1/2:3/4`,
//! `15.5/2/3`) is skipped. A language without its own word lists reads with the English lists, and every number in it
//! counts as one that sounds like another (it always gets the extra check).

use std::cell::{Cell, OnceCell};
use std::collections::{HashMap, HashSet};
use std::sync::OnceLock;
use std::sync::atomic::{AtomicU64, Ordering};

use serde_json::Value as J;

pub use crate::compare::{Doubt, compare, same, sound_alike, sounds_like_another, two_prices};
use crate::data::{number_words, strings};
use crate::difflib::SequenceMatcher;
use crate::text::{Token, fold, is_alpha, is_decimal, is_mark, is_space, slice, strip, tokens, tokens_of};
use crate::value::{Value, is_int, num_str, num_with_commas, py_floordiv, py_mod, py_round_int, tidy};

mod one_breath;
use one_breath::OneBreath;

static NEXT_UID: AtomicU64 = AtomicU64::new(1);

/// A fresh identity for a fact: Python compares facts by identity (`id(f)`) in `settle`.
pub fn next_uid() -> u64 {
    NEXT_UID.fetch_add(1, Ordering::Relaxed)
}

/// Two numbers that may be one, as an engine writes what it hears: "200 and 50 dirhams", "7,000, 200 rupees", "9 to 7,000". One
/// text alone says two.
#[derive(Clone, Debug, PartialEq)]
pub struct Pieces {
    /// Where the two stand, without what follows them.
    pub at: (i64, i64),
    pub value: f64,
    /// The number in one, "250".
    pub written: Option<String>,
    /// When both ears wrote the pieces, somebody has to say what was meant.
    pub alone: bool,
    /// The second piece is never clear alone, for no other reason than that it is a piece ([`Fact::odd`]): as one number it has no mark.
    pub cut: bool,
    pub or: Or,
}

/// What else two pieces of one number can be.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Or {
    /// Nothing: nobody says "9 to 7,000" or "8, and 60,000". It is 97,000, and 68,000.
    Nothing,
    /// Something that people say as well: "6 to 7,000" is 67,000 or a range, واحد ثلاثين ألف is 31,000 or "one: 30,000". Beside the whole
    /// number in the other ear it is a question too.
    Said,
    /// "200 and 50 dirhams" is 250, or two prices.
    Two,
    /// Behind a full stop, "3 thousand. 2 hundred went to the driver": the whole number, or a new sentence that begins with the second one. An ear that
    /// writes no full stop has the whole number for both, so beside that one it is a question too.
    Sentence,
}

/// "500 reels": films, or riyals.
#[derive(Clone, Debug, PartialEq)]
pub struct LateCoin {
    pub unit: String,
    pub end: i64,
    pub beside_a_price: bool,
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
    /// Urdu "kal" that may be kul too, "in total": کل کتنے جوڑے چاہییں. Its translation may say either.
    pub or_total: bool,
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
    /// "4,000 to 5,000": the `uid` of the other end, and which end this one is. Not for "4,000 or 5,000".
    pub range: Option<(u64, End)>,
    /// "SAR 500 a month": how often the amount is paid (hour, day, week, month, year), or "piece". Both ends of a range have it.
    pub per: Option<String>,
    /// Written as nobody says it: an end of "6-6,000 dollars" (sixty-six thousand), or a part of a word such as "3hirtwo". It
    /// is never clear, not even when both ears wrote the same.
    pub odd: bool,
    /// The word for its coin is an ordinary one too: "1,200 reels" are 1,200 riyals, or films. Or its number may be two:
    /// "7,000, 200 rupees". Clear only when the other ear heard the coin, or the one number.
    pub late: bool,
    /// One sound with another value, whoever writes it: "with 150" and سات سو پچاس, 750. Clear only when somebody writes it plainly, also
    /// when three engines wrote the same.
    pub alike: bool,
    /// With the number before it this may be one number. Two ears decide it.
    pub pieces: Option<Pieces>,
    /// The word behind this number may be its coin. Two ears decide it.
    pub coin: Option<LateCoin>,
    /// "this one fifty riyals" is 50 riyals. This is the value if the "one" is a part of the number: 150.
    pub with_one: Option<f64>,
    /// What else the same sound may be: صبح تین لاکھ is 300,000, or سوا تین لاکھ, 325,000. 2,004 is ألفين وأربعة, or ألفين وربع, 2,250. Nobody can
    /// hear which, so two ears that wrote the same have two readings.
    pub or_else: Option<f64>,
    /// A "not" that takes one thing out: "except", إلا, سوائے. "But" is its partner in another language too.
    pub except: bool,
    /// Identity (Python `id`), not part of equality.
    pub uid: u64,
}

/// An end of a range.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum End {
    Low,
    High,
}

impl Fact {
    /// Two pieces of one number as they were written: "9 to 7,000 rupees" with the value of its last piece. Nobody knows what was said.
    pub fn is_as_written(&self) -> bool {
        self.pieces.as_ref().is_some_and(|p| self.start <= p.at.0 && self.value.num() != Some(p.value))
    }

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
            or_total: false,
            soft: false,
            size: None,
            maybe: false,
            weak: false,
            bare: false,
            reply: false,
            range: None,
            per: None,
            odd: false,
            late: false,
            alike: false,
            pieces: None,
            coin: None,
            with_one: None,
            or_else: None,
            except: false,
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

/// Equality of what was said: every field but the notes for the reader (`or_total`, `size`, `maybe`, `weak`, `bare`, `reply`, `late`, `alike`),
/// what stands beside it (`range`, `per`, `odd`, `with_one`, `or_else`) and the identity.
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
            // a JSON object has no order, so a table must never need one
            debug_assert!(rows.iter().enumerate().all(|(n, (key, v))| rows[..n].iter().all(|(k, w)| k != key || w == v)), "{lang}: one phrase, two meanings: {rows:?}");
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

/// A "not" written into its verb, told by the beginning and the ending: ماقدرنا, لاتسلم, مايدفعون, مانقدرش.
#[derive(Default)]
struct NotInVerb {
    /// The words for "not", whether the past and "will" may follow, and how the verb then ends.
    groups: Vec<(Vec<String>, bool, bool, Vec<String>)>,
    now: Vec<String>,
    past: Vec<String>,
    /// These are a past only with an ending: شف of شفنا.
    past_with_end: Vec<String>,
    person: Vec<String>,
    will: Vec<String>,
    now_ends: Vec<String>,
    past_ends: Vec<String>,
    whom: Vec<String>,
    never: HashSet<String>,
    not_after: HashSet<String>,
}

impl NotInVerb {
    fn new(v: &J, lang: &str) -> Self {
        let list = |v: &J| strings(v).iter().map(|x| fold(x, lang)).collect::<Vec<String>>();
        let is = |v: &J| v.as_bool() == Some(true);
        NotInVerb {
            groups: v["groups"].as_array().into_iter().flatten().map(|g| (list(&g["first"]), is(&g["past"]), is(&g["will"]), list(&g["last"]))).collect(),
            now: list(&v["now"]),
            past: list(&v["past"]),
            past_with_end: list(&v["past_with_end"]),
            person: list(&v["person"]),
            will: list(&v["will"]),
            now_ends: list(&v["now_ends"]),
            past_ends: list(&v["past_ends"]),
            whom: list(&v["whom"]),
            never: list(&v["never"]).into_iter().collect(),
            not_after: list(&v["not_after"]).into_iter().collect(),
        }
    }

    fn holds(&self, w: &str) -> bool {
        let after = |rest: &str, list: &[String], last: &[String], fits: &dyn Fn(&str, &[String]) -> bool| list.iter().filter_map(|x| rest.strip_prefix(x.as_str())).any(|rest| fits(rest, last));
        let ends = |rest: &str, last: &[String]| self.whom.iter().filter_map(|x| rest.strip_prefix(x.as_str())).any(|rest| last.iter().any(|x| x == rest));
        let now = |rest: &str, last: &[String]| after(rest, &self.now, last, &|rest, last| after(rest, &self.now_ends, last, &ends));
        let person = |rest: &str, last: &[String]| after(rest, &self.person, last, &now);
        let past = |rest: &str, last: &[String]| after(rest, &self.past, last, &|rest, last| after(rest, &self.past_ends, last, &ends));
        let short = |rest: &str, last: &[String]| {
            let some: Vec<String> = self.past_ends.iter().filter(|x| !x.is_empty()).cloned().collect();
            after(rest, &self.past_with_end, last, &|rest, last| after(rest, &some, last, &ends))
        };
        let verb = |rest: &str, g: &(Vec<String>, bool, bool, Vec<String>)| {
            let (_, was, will, last) = g;
            person(rest, last) || (*will && after(rest, &self.will, last, &person)) || (*was && (past(rest, last) || short(rest, last)))
        };
        let may = |g: &(Vec<String>, bool, bool, Vec<String>)| g.3.iter().any(|x| w.ends_with(x.as_str()));
        let fits = |g: &(Vec<String>, bool, bool, Vec<String>)| may(g) && g.0.iter().filter_map(|x| w.strip_prefix(x.as_str())).any(|rest| verb(rest, g));
        self.groups.iter().any(fits) && !self.never.contains(w)
    }
}

/// مؤكدة, "confirmed", is no مو كده.
fn holds_hamza(t: &Token) -> bool {
    t.text.contains('ؤ')
}

/// What a weak number can count, by the word behind it.
#[derive(Default)]
struct Counted {
    numbers: HashSet<String>,
    words: HashSet<String>,
    /// The endings of a plural, for words of at least `min` letters.
    ends: Vec<String>,
    min: usize,
    not: HashSet<String>,
}

/// "this one", "the new one": there "one" names a thing.
struct ThatOne {
    /// this, which, another, second: right before the "one".
    beside: HashSet<String>,
    /// new, red, big: behind a word of `the`, or where a part of the line begins.
    kind: HashSet<String>,
    the: HashSet<String>,
    /// "make that one fifty" is 150.
    not_after: HashSet<String>,
    /// A container is twenty or forty foot long: these numbers before these words.
    foot: (Vec<f64>, HashSet<String>),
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
    /// All of them, also "hundred", "thousand" and "point": two of them side by side join as in English.
    english: HashSet<String>,
    /// ون, فور, تو: ordinary words too, so they are numbers only beside another one of `english`, a hundred or a thousand.
    english_beside: HashMap<String, f64>,
    /// The English "and" in the letters of this language.
    english_and: HashSet<String>,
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
    /// ساتھ is "with", and right before a lakh or a thousand سات, seven: nobody says "with lakh". Not behind "of" and "my":
    /// کے ساتھ لاکھ روپے is "with it a lakh rupees".
    with_before_scale: HashMap<String, f64>,
    with_not_behind: HashSet<String>,
    /// سارے is ساڑھے as it sounds, and "all": before 6,000 in digits it is "all".
    part_or_all: HashSet<String>,
    /// A scale that counts only behind a number or before money: "the LAC unit" is the AC unit.
    scale_behind: HashSet<String>,
    /// الفان is "the van" too: two thousand only with its hamza or before money.
    dual_or_thing: HashSet<String>,
    /// عرب is "Arab", and a billion between a number and money.
    scale_before_money: HashMap<String, f64>,
    /// أحد عشر ألفا: a thousand only behind a number. ألفا alone is a company.
    scale_after: HashMap<String, f64>,
    /// آلاف, ہزاروں, "thousands": with no number in front nobody said how many.
    scale_plural: HashSet<String>,
    /// Dozen.
    times: HashMap<String, f64>,
    /// "a few thousand": nobody said how many.
    vague: HashSet<String>,
    minus: HashSet<String>,
    /// "double five", "triple zero" in a code: how many times.
    again: HashMap<String, f64>,
    /// Roman Urdu "so" is a hundred only right after a number or before money.
    hundred_after: HashSet<String>,
    /// Ordinary words one letter away from a number word.
    like_no_number: HashSet<String>,
    /// Room, package, floor, day: the number behind such a word belongs to it, غرفة 5.
    own_number: HashSet<String>,
    /// ان تیس is "those thirty", سن تیس "listen, thirty": words that are never the first piece of a cut number word.
    cut_not_first: HashSet<String>,
    /// The second piece of a number, and no word: سٹھ of تری سٹھ.
    cut_end: HashSet<String>,
    counted: Counted,
    /// English ordinals in the letters of this language: سکسٹینتھ, فيفتينث.
    loan_ordinal: HashMap<String, f64>,
    /// The number words with every double letter written once, for a slip of the pen: سبعيين. Of two spellings of one number
    /// the first one of the file.
    once: HashMap<String, String>,
    /// The weak words in the same form.
    once_weak: HashSet<String>,
    /// Weak only where a part of the line begins: سو میں نے کہا, "so I said".
    weak_first: HashSet<String>,
    half: HashSet<String>,
    quarter: HashSet<String>,
    skip: Phrases,
    that_one: ThatOne,
}

impl Words {
    fn new(lang: &str) -> Self {
        let src = &number_words()["numbers"][lang];
        let f = |w: &str| fold(w, lang);
        // in one fixed order, so that every start of the program gives the same answers
        let list = |key: &str| -> Vec<(String, f64)> {
            src.get(key).and_then(J::as_object).into_iter().flatten().filter_map(|(w, v)| v.as_f64().map(|v| (f(w), v))).collect()
        };
        let map = |key: &str| -> HashMap<String, f64> {
            let words = list(key);
            debug_assert!(words.iter().enumerate().all(|(n, (w, v))| words[..n].iter().all(|(x, u)| x != w || u == v)), "{lang}, {key}: one word, two numbers");
            words.into_iter().collect()
        };
        let set = |key: &str| -> HashSet<String> { src.get(key).map(strings).unwrap_or_default().iter().map(|w| f(w)).collect() };
        let mut once: HashMap<String, Option<(String, f64)>> = HashMap::new();
        for (word, value) in ["value", "hundreds", "scale", "dual_scale", "joined_scale", "times"].iter().flat_map(|k| list(k)) {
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
            english: set("english"),
            english_beside: map("english_beside"),
            english_and: set("english_and"),
            weak: set("weak"),
            and: set("and"),
            point: set("point"),
            part_after: map("part_after"),
            less: set("part_less"),
            prefix_part: map("prefix_part"),
            prefix_alone: map("prefix_alone"),
            before_scale: map("before_scale"),
            with_before_scale: map("with_before_scale"),
            with_not_behind: set("with_not_behind"),
            part_or_all: set("part_or_all"),
            scale_behind: set("scale_behind"),
            dual_or_thing: set("dual_or_thing"),
            scale_before_money: map("scale_before_money"),
            scale_after: map("scale_after"),
            scale_plural: set("scale_plural"),
            times: map("times"),
            vague: set("vague"),
            minus: set("minus"),
            again: map("again"),
            hundred_after: set("hundred_after"),
            like_no_number: set("like_no_number"),
            own_number: set("own_number"),
            cut_not_first: set("cut_not_first"),
            cut_end: set("cut_end"),
            counted: src.get("counted").map_or_else(Counted::default, |c| {
                let list = |k: &str| -> HashSet<String> { strings(&c[k]).iter().map(|w| f(w)).collect() };
                Counted { numbers: list("numbers"), words: list("words"), ends: list("ends").into_iter().collect(), min: c["min"].as_u64().unwrap_or(0) as usize, not: list("not") }
            }),
            loan_ordinal: map("loan_ordinal"),
            once,
            once_weak: set("weak").iter().map(|w| letters_once(w)).collect(),
            weak_first: set("weak_first"),
            half: set("half"),
            quarter: set("quarter"),
            skip: Phrases::new(&Ordered::yes(&strings(&src["skip_phrases"])), lang),
            that_one: {
                let list = |w: &J| -> HashSet<String> { strings(w).iter().map(|w| f(w)).collect() };
                let [beside, kind, the, not_after] = ["beside", "kind", "the", "not_after"].map(|k| list(&src["that_one"][k]));
                let sizes = src["foot"]["sizes"].as_array().into_iter().flatten().filter_map(J::as_f64).collect();
                ThatOne { beside, kind, the, not_after, foot: (sizes, list(&src["foot"]["words"])) }
            },
        }
    }
}

impl Words {
    /// The number word a slip of the pen stands for: وسبعيين, الااف. Not اللف, "the turn".
    fn slip(&self, w: &str) -> Option<&String> {
        let short = letters_once(w);
        if short == w || w.chars().count() < 4 || w.starts_with("الل") || self.like_no_number.contains(w) {
            return None; // تتسع, "it seats"
        }
        self.once.get(&short)
    }

    /// An ordinary word too: "one", دو, "sat". A slip is weak when it could be a slip of such a word; a number word of the
    /// list itself is no slip ("saat" is seven, although "sat" is weak).
    fn is_weak(&self, w: &str) -> bool {
        let listed = || [&self.value, &self.hundreds, &self.scale, &self.dual, &self.joined, &self.times].iter().any(|t| t.contains_key(w));
        self.weak.contains(w) || (!listed() && self.slip(w).is_some() && self.once_weak.contains(&letters_once(w)))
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
    /// اسے, منڈی, غداء: written like this they are other words than the listed ones they fold to.
    other_words: HashSet<String>,
    currency: Phrases,
    currency_dual: Phrases,
    /// "reels" behind 1,000 or more: riyals.
    late_money: (f64, HashMap<String, String>),
    /// From how much on, and by how much, a round number before them is money too: "the 500 reels".
    late_round: Option<(f64, f64)>,
    /// Beside a price they are the coin and nothing else: words before the number, behind the coin, and between.
    late_price: [HashSet<String>; 3],
    late_money_before: HashMap<String, HashSet<String>>,
    /// Behind "a thousand riyals and five hundred riyals" they tell that it is one price: لهذا المشروع, مع الضريبة.
    whole_price: HashSet<String>,
    /// غيّر is "change it": what is changed, and what stands behind it.
    change_what: HashSet<String>,
    change_please: Phrases,
    change_to: HashSet<String>,
    /// غيّر لي, "change it for me".
    change_for: HashSet<String>,
    /// Paisa, fils, cents: the words, and how many of them make one of each money.
    small_money: Vec<(Phrases, HashMap<String, f64>)>,
    /// A half, a third: in percent. And the words about paying that must stand beside it.
    payment_part: Phrases,
    payment: Phrases,
    percent: Phrases,
    duration: Phrases,
    duration_dual: Phrases,
    clock_before: Phrases,
    clock_after: Phrases,
    /// midnight, noon: a time without a number.
    clock_named: Phrases,
    /// الساعة السابعة: the hours by their names.
    clock_hours: Phrases,
    am: Phrases,
    pm: Phrases,
    night: Phrases,
    weekday: Phrases,
    month: Phrases,
    per: Phrases,
    per_after_amount: Phrases,
    per_not_before: HashSet<String>,
    per_not: [HashSet<String>; 2],
    /// `perhaps_another` in the lists: to, after, seventy, most, nor, coming, wale, works, fourth, half, past, may and minutes; and `delay`, exactly as it is written.
    perhaps: [HashSet<String>; 13],
    delay: Vec<String>,
    not_in_latin: HashSet<String>,
    one_unit_after: HashSet<String>,
    never_one: HashSet<String>,
    day: Phrases,
    kal_total: [HashSet<String>; 7],
    /// How this language says "in total".
    pub(crate) total_said: HashSet<String>,
    event_near: [HashSet<String>; 3],
    /// Ramadan and the quarters of a year need no such word.
    event_always: HashSet<String>,
    prayer: Phrases,
    event: Phrases,
    before: Phrases,
    after: Phrases,
    pub(crate) not: HashSet<String>,
    /// A "not" written into the next word or the one before: ماندفع, نہیںہے.
    not_joined: HashSet<String>,
    not_in_verb: NotInVerb,
    /// The names that look like a word of `not_skip` (علي and على), as they are written, and the words before which they are none.
    name_before_not: [HashSet<String>; 2],
    /// The same in a form that people do not write: مموافق and أنامو for مو موافق. The other ear's words are better then.
    not_rough: HashSet<String>,
    /// A "not" only before these words: نا کریں is "do not", نا alone "is it not".
    not_before: Phrases,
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
    /// "we'll see", نشوف, دیکھتے ہیں: an answer only with little else around it.
    answer_alone: Phrases,
    /// إي, زين, خلاص: a yes only as a part of the line for itself; what may stand beside it there; and the words of a question.
    answer_short: (Phrases, HashSet<String>, HashSet<String>),
    /// "except", إلا, سوائے; "apart from", کے علاوہ, that another language may say without one; اس کے علاوہ, that is none.
    except: [Phrases; 3],
    /// "every day but Friday", in the other language.
    except_but: HashSet<String>,
    /// "no one"; and ولا ريال, only where a part of the line begins.
    nobody: [Phrases; 2],
    /// "five thousand is fine"
    accepts: HashSet<String>,
    asks: HashSet<String>,
    buts: HashSet<String>,
    but: Phrases,
    /// پر is a "but" only right behind the yes or where a part of the line begins.
    but_next: HashSet<String>,
    /// ten past five, twenty to six; پانچ بج کر دس منٹ, پانچ بجنے میں دس منٹ
    past: HashSet<String>,
    to: HashSet<String>,
    /// "half", "quarter", "past" and "to" of an hour, all but "to" also in other letters: ہاف پاسٹ.
    parts: [HashSet<String>; 4],
    past_ur: Phrases,
    to_ur: Phrases,
    /// "meeting at nine forty five"
    time_near: HashSet<String>,
    /// "the euro is at 4.10": a rate, no hour.
    no_hour: HashSet<String>,
    /// Months that are also other words: march, may; in Arabic جون is a man's name.
    month_needs_day: HashSet<String>,
    /// "in May", "by March", في جون: behind these words they are the month.
    month_sure_after: HashMap<String, HashSet<String>>,
    /// What may follow the day in "March 5".
    month_first: HashSet<String>,
    /// شهر in "شهر ثلاثة", what it does not follow there (كل), and what stands between a day and its month.
    month_word: HashSet<String>,
    month_word_not_after: HashSet<String>,
    /// "month" in "month 3", in a translation of شهر 3.
    pub(crate) month_said: HashSet<String>,
    month_link: HashSet<String>,
    /// 7 ليونيو: the letter in the month's own word, and what stands before the day.
    month_joined: (String, HashSet<String>),
    /// "of the month", من كل شهر: the number before it is a day.
    of_month: Phrases,
    /// یکم is always the first of a month, پہلی before a month or تاریخ.
    first_day: [HashSet<String>; 2],
    date_word: HashSet<String>,
    /// What stands between the two numbers of a range.
    range_words: HashSet<String>,
    /// The words before and after a number that can be an hour: "at 3", تین سے.
    pub(crate) clock_plain: [HashSet<String>; 2],
    /// ہفتہ is Saturday and a week: the word, what follows a Saturday, what stands before a week, and what may stand between
    /// a Saturday and another day.
    saturday: [HashSet<String>; 4],
    /// The Arabic hour without الساعة: what stands before it (surely, often, and not behind these), its forms, "to", and what
    /// may follow it.
    hour_before: [HashSet<String>; 3],
    hour_words: HashSet<String>,
    hour_to: HashSet<String>,
    hour_then: HashSet<String>,
    /// وتلت behind an hour: a third of it, 20 minutes.
    clock_third: HashSet<String>,
    /// الساعة 5 م and 5 ص: pm and am.
    clock_letter: HashMap<String, String>,
    /// دن کے in دن کے پانچ ہزار روپے.
    per_before_money: Phrases,
    point_not_after: HashSet<String>,
    /// "on" in "on the third", and what an ordinal can count ("the fifth floor"): then it is no day.
    ordinal_day: [HashSet<String>; 2],
    /// "not only", ما عليك أمر: the other language may say it without a "not"; "no problem" only as a part of its own.
    polite_not: [Phrases; 2],
    /// Less and more, buy and sell, لیں and دیں: the pair and the side of each word, and what makes such a verb a small one.
    opposites: HashMap<String, Vec<(usize, bool)>>,
    pub(crate) opposites_not_after: HashSet<String>,
    pub(crate) limits: LimitWords,
    /// Before and after: a translation must not turn them round.
    pub(crate) turned: Vec<[Phrases; 2]>,
    /// How a translation may say the time of a prayer: "in the afternoon".
    pub(crate) prayer_said: HashMap<String, HashSet<String>>,
    /// What may stand in one word with digits, before them (و50, رقم5) and behind them (3rd, 5kg, 5م).
    with_digits: [HashSet<String>; 2],
    /// "from", "between": such a range is meant as one.
    range_from: HashSet<String>,
    one_breath: OneBreath,
}

/// How a language says a limit: "at least", "not more than". A side is 0 for 5,000 or more and 1 for 5,000 or less.
pub(crate) struct LimitWords {
    pub(crate) groups: Vec<LimitGroup>,
    /// "More or less", سب سے زیادہ: no limit.
    pub(crate) neither: Phrases,
    /// Beside a number these say as much as "not more than" and "not less than": تک, "only".
    pub(crate) says: [Phrases; 2],
    /// Words that a "not" does not reach over: "but", "because", an Urdu ہے.
    pub(crate) clause: HashSet<String>,
}

pub(crate) struct LimitGroup {
    pub(crate) side: usize,
    /// A "not" makes it the other side: "not more than". It does not with "at least".
    pub(crate) turns: bool,
    /// Only beside a number: "over 5,000", not "over the phone".
    pub(crate) number: bool,
    pub(crate) words: Phrases,
}

/// The end of a word in [`Book::is_other`], a sign that no list has and that is left out of every text.
const OTHER: char = '\u{200b}';

impl Book {
    /// A verb that can have ما written into it: بيجي, نقدر.
    /// ڈیلے, exactly as it is written: "delay", or "daily".
    pub(crate) fn is_delay(&self, f: &Fact) -> bool {
        f.kind == "per" && self.delay.contains(&f.text)
    }

    pub(crate) fn takes_a_not(&self, w: &str) -> bool {
        let joined = format!("ما{w}");
        self.not_joined.contains(&joined) || self.not_in_verb.holds(&joined)
    }

    /// Whether a word is another one than the listed word with the same letters. A vowel sign that is not in the list
    /// changes nothing: اِسے is اسے, but اسی is not اِسی.
    pub(crate) fn is_other(&self, text: &str) -> bool {
        let bare = || text.chars().filter(|c| !is_mark(*c)).collect::<String>();
        !self.other_words.is_empty() && (self.other_words.contains(text) || (text.contains(is_mark) && self.other_words.contains(&bare())))
    }

    fn new(lang: &str) -> Self {
        let d = number_words();
        let (u, w, m) = (&d["units"], &d["when"], &d["meaning"]);
        let list = |v: &J| strings(v);
        // the words of the language, and the English ones that stand in every line
        let both = |v: &J| -> Vec<String> { [Some(lang), Some("en").filter(|en| *en != lang)].into_iter().flatten().flat_map(|l| strings(&v[l])).collect() };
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
        let (mut joined, mut rough, mut apart): (HashSet<String>, HashSet<String>, Vec<String>) = Default::default();
        for group in m["joined_not"][lang].as_array().into_iter().flatten() {
            for a in strings(&group["first"]) {
                let then = strings(&group["then"]);
                let words = then.iter().map(|b| fold(&format!("{a}{b}"), lang));
                match (group["apart"] == true, group["rough"] == true) {
                    (true, _) => apart.extend(then.iter().map(|b| format!("{a} {b}"))),
                    (_, true) => rough.extend(words),
                    _ => joined.extend(words),
                }
            }
        }
        let clock_before: Vec<String> = list(&u["clock_before"]).into_iter().take(2).collect();
        Book {
            words: Words::new(lang),
            en: Words::new("en"),
            other_words: strings(&d["other_words"][lang]).into_iter().collect(),
            currency: Phrases::new(&Ordered::flip(&u["currency"]), lang),
            currency_dual: Phrases::new(&Ordered::pairs(&u["currency_dual"]), lang),
            late_money: (
                u["late_money"]["from"].as_f64().unwrap_or(f64::MAX),
                u["late_money"]["words"].as_object().into_iter().flatten().filter_map(|(x, coin)| Some((fold(x, lang), coin.as_str()?.to_string()))).collect(),
            ),
            late_round: u["late_money"]["round"][0].as_f64().zip(u["late_money"]["round"][1].as_f64()),
            late_price: ["price_before", "price_behind", "price_between"].map(|k| folded(&u["late_money"][k])),
            late_money_before: u["late_money"]["only_before"].as_object().into_iter().flatten().map(|(x, then)| (fold(x, lang), strings(then).iter().map(|x| fold(x, lang)).collect())).collect(),
            whole_price: folded(&u["whole_price"]["words"]),
            change_what: folded(&m["change_it"]["what"]),
            change_please: Phrases::new(&Ordered::yes(&strings(&m["change_it"]["please"])), lang),
            change_to: folded(&m["change_it"]["to"]),
            change_for: folded(&m["change_it"]["for"]),
            small_money: u["small_money"]
                .as_object()
                .into_iter()
                .flatten()
                .filter_map(|(_, m)| Some((Phrases::new(&Ordered::yes(&list(m.get("words")?)), lang), m.get("in")?.as_object()?)))
                .map(|(words, of)| (words, of.iter().filter_map(|(unit, n)| Some((unit.clone(), n.as_f64()?))).collect()))
                .collect(),
            payment_part: Phrases::new(&Ordered::pairs(&m["part_of_payment"]["parts"]), lang),
            payment: Phrases::new(&Ordered::yes(&list(&m["part_of_payment"]["beside"])), lang),
            percent: Phrases::new(&Ordered::yes(&list(&u["percent"])), lang),
            duration: Phrases::new(&Ordered::flip(&u["duration"]), lang),
            duration_dual: Phrases::new(&Ordered::pairs(&u["duration_dual"]), lang),
            clock_before: Phrases::new(&Ordered::yes(&clock_before), lang),
            clock_after: Phrases::new(&Ordered::yes(&list(&u["clock_after"])), lang),
            clock_named: Phrases::new(&Ordered::pairs(&u["clock_named"]), lang),
            clock_hours: if lang == "ar" { Phrases::new(&Ordered::pairs(&u["clock_hours"]), lang) } else { Phrases::new(&Ordered::default(), lang) },
            am: Phrases::new(&Ordered::named(&list(&u["am"]), "am"), lang),
            pm: Phrases::new(&Ordered::named(&list(&u["pm"]), "pm"), lang),
            night: Phrases::new(&Ordered::named(&list(&u["night"]), "night"), lang),
            weekday: Phrases::new(&Ordered::flip(&w["weekday"]), lang),
            month: Phrases::new(&Ordered::flip(&w["month"]), lang),
            per: Phrases::new(&Ordered::flip(&w["per"]), lang),
            per_after_amount: Phrases::new(&Ordered::flip(&w["per_after_amount"]["words"]), lang),
            per_not_before: folded(&w["per_after_amount"]["not_before"]),
            per_not: ["after", "before"].map(|k| folded(&w["per_not"][k])),
            perhaps: ["to", "after", "seventy", "most", "nor", "coming", "wale", "works", "fourth", "half", "past", "may", "minutes"].map(|k| folded(&number_words()["perhaps_another"][k])),
            delay: strings(&number_words()["perhaps_another"]["delay"]),
            not_in_latin: folded(&number_words()["perhaps_another"]["not"]),
            one_unit_after: folded(&w["one_unit_after"][lang]),
            never_one: folded(&w["never_one"][lang]),
            day: Phrases::new(&Ordered::flip(&w["day_word"]), lang),
            kal_total: ["always", "before_number", "how_many", "clock", "comes_to", "is", "will_be"].map(|k| folded(&w["kal_total"][k])),
            total_said: folded(&w["kal_total"]["said"][lang]),
            event_near: ["after", "before", "not_before"].map(|k| folded(&w["event_near"][k])),
            event_always: strings(&w["event_near"]["always"]).into_iter().collect(),
            prayer: Phrases::new(&Ordered::flip(&w["prayer"]), lang),
            event: Phrases::new(&Ordered::flip(&w["event"]), lang),
            before: Phrases::new(&Ordered::named(&list(&w["before"]), "before"), lang),
            after: Phrases::new(&Ordered::named(&list(&w["after"]), "after"), lang),
            not: negation.iter().map(|x| fold(x, lang)).collect(),
            not_joined: joined,
            not_in_verb: NotInVerb::new(&m["not_in_verb"][lang], lang),
            name_before_not: [strings(&m["name_before_not"]["names"][lang]).into_iter().collect(), folded(&m["name_before_not"]["not_before"][lang])],
            not_rough: rough,
            not_before: Phrases::new(&Ordered::yes(&apart), lang),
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
            answer_alone: Phrases::new(&Ordered::yes(&strings(&m["answer_alone"]["words"])), lang),
            answer_short: (
                Phrases::new(&Ordered::yes(&strings(&m["answer_short"]["words"])), lang),
                folded(&m["answer_short"]["with"]),
                folded(&J::from(both(&m["answer_short"]["question"]))),
            ),
            except: ["words", "soft", "skip"].map(|k| Phrases::new(&Ordered::yes(&both(&m["except"][k])), lang)),
            except_but: folded(&m["except"]["but"]),
            nobody: ["words", "first"].map(|k| Phrases::new(&Ordered::yes(&both(&m["nobody"][k])), lang)),
            accepts: folded(&m["answer_with_value"]["words"]),
            asks: folded(&m["answer_asks"]["words"]),
            buts: folded(&m["answer_but"]["words"]),
            but: Phrases::new(&Ordered::yes(&strings(&m["answer_but"]["words"])), lang),
            but_next: folded(&m["answer_but"]["next"]),
            past: folded(&w["clock_minutes"]["past"]),
            to: folded(&w["clock_minutes"]["to"]),
            parts: ["half", "quarter", "past", "to"].map(|part| folded(&w["clock_minutes"]["parts"][part])),
            past_ur: Phrases::new(&Ordered::yes(&list(&w["clock_minutes"]["ur_past"])), lang),
            to_ur: Phrases::new(&Ordered::yes(&list(&w["clock_minutes"]["ur_to"])), lang),
            time_near: folded(&w["time_near"]["words"]),
            no_hour: folded(&w["no_hour"]["words"]),
            month_needs_day: folded(&w["month_needs_day"]["any"]).into_iter().chain(folded(&w["month_needs_day"][lang])).collect(),
            month_sure_after: w["month_needs_day"]["sure_after"][lang].as_object().into_iter().flatten().map(|(k, v)| (fold(k, lang), folded(v))).collect(),
            month_first: folded(&w["month_first"]["then"]),
            month_word: if lang == "ar" { folded(&w["month_by_number"]["words"]) } else { HashSet::new() }, // Urdu شہر is a city
            month_word_not_after: folded(&w["month_by_number"]["not_after"]),
            month_said: folded(&w["month_by_number"]["words"]).into_iter().chain(folded(&w["month_by_number"]["other"])).collect(),
            month_link: folded(&w["month_link"]["words"]),
            month_joined: (
                w["month_link"]["joined"][lang]["letter"].as_str().unwrap_or_default().to_string(),
                strings(&w["month_link"]["joined"][lang]["behind"]).iter().map(|x| fold(x, lang)).collect(),
            ),
            of_month: Phrases::new(&Ordered::yes(&list(&w["of_month"]["words"])), lang),
            first_day: ["always", "before_month"].map(|k| folded(&w["first_day"][k])),
            date_word: folded(&w["date_word"]["words"]),
            range_words: folded(&d["range_link"]["words"]),
            clock_plain: ["before", "after"].map(|k| folded(&u["clock_plain"][k])),
            saturday: ["words", "then", "not_after", "between"].map(|k| if lang.starts_with("ur") { folded(&w["saturday_or_week"][k]) } else { HashSet::new() }),
            hour_before: ["sure", "open", "not_after"].map(|k| folded(&u["hour_plain"][k])),
            hour_words: folded(&u["hour_plain"]["words"]),
            hour_to: folded(&u["hour_plain"]["to"]),
            hour_then: folded(&u["hour_plain"]["then"]),
            clock_third: folded(&u["clock_third"]["words"]),
            clock_letter: u["clock_letter"][lang].as_object().into_iter().flatten().filter_map(|(w, v)| Some((fold(w, lang), v.as_str()?.to_string()))).collect(),
            per_before_money: Phrases::new(&Ordered::flip(&w["per_before_money"]["words"]), lang),
            point_not_after: folded(&m["point_not_after"]["words"]),
            ordinal_day: ["after", "not_before"].map(|k| folded(&w["ordinal_day"][k])),
            polite_not: ["words", "alone"].map(|k| Phrases::new(&Ordered::yes(&list(&m["polite_not"][k])), lang)),
            opposites: {
                let mut sides: HashMap<String, Vec<(usize, bool)>> = HashMap::new();
                for (n, pair) in m["opposites"]["pairs"].as_array().into_iter().flatten().enumerate() {
                    for (list, other) in [(&pair[0], false), (&pair[1], true)] {
                        folded(list).into_iter().for_each(|x| sides.entry(x).or_default().push((n, other)));
                    }
                }
                sides
            },
            opposites_not_after: folded(&m["opposites"]["not_after"]),
            limits: {
                let phrases = |v: &J| Phrases::new(&Ordered::yes(&list(v)), lang);
                let (v, is) = (&m["limits"], |v: &J| v.as_bool() == Some(true));
                let group = |g: &J| LimitGroup { side: usize::from(g["side"] == "most"), turns: is(&g["turns"]), number: is(&g["number"]), words: phrases(&g["words"]) };
                LimitWords {
                    groups: v["groups"].as_array().into_iter().flatten().map(group).collect(),
                    neither: phrases(&v["neither"]),
                    says: ["least", "most"].map(|k| phrases(&v["says"][k])),
                    clause: folded(&v["clause"][lang]),
                }
            },
            turned: m["turned"]["pairs"].as_array().into_iter().flatten().map(|pair| [0, 1].map(|n| Phrases::new(&Ordered::yes(&list(&pair[n])), lang))).collect(),
            prayer_said: w["prayer_said"].as_object().into_iter().flatten().filter(|(_, v)| v.is_array()).map(|(k, v)| (k.clone(), folded(v))).collect(),
            with_digits: ["before", "after"].map(|k| folded(&m["with_digits"][k])),
            range_from: folded(&d["range_link"]["from"]),
            one_breath: OneBreath::new(&d["one_breath"], lang),
        }
    }

    /// A number, a day or a month that is one word: a "not" may be written into it, موثلاثة.
    pub(crate) fn is_fact_word(&self, word: &str) -> bool {
        let (toks, w) = (tokens(word, "ar"), fold(word, "ar"));
        let number = [&self.words.value, &self.words.hundreds, &self.words.scale, &self.words.dual].iter().any(|t| t.contains_key(&w));
        (number && !self.words.weak.contains(&w)) || (toks.len() == 1 && [&self.weekday, &self.month, &self.day].iter().any(|p| p.at(&toks, 0, false).is_some()))
    }

    /// Whether a coin is written at this token: درہم, "US dollars".
    pub(crate) fn is_coin_at(&self, toks: &[Token], i: usize) -> bool {
        self.currency.at(toks, i, false).is_some()
    }

    /// Whether the word is a coin behind a thousand or more: reels.
    /// From how much on such a word is always read as a coin.
    pub(crate) fn late_money_from(&self) -> f64 {
        self.late_money.0
    }

    pub(crate) fn is_late_money(&self, word: &str) -> bool {
        self.late_money.1.contains_key(word)
    }

    /// Two words that turn the meaning round: "less" and "more", "inclusive" and "exclusive".
    pub(crate) fn opposite(&self, x: &str, y: &str) -> bool {
        let sides = |w: &str| self.opposites.get(w).map(Vec::as_slice).unwrap_or_default();
        sides(x).iter().any(|(n, side)| sides(y).contains(&(*n, !side)))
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
    /// Money with three digits after its point: 12.500 KWD is twelve and a half.
    pub(crate) three_decimals: HashSet<String>,
    pub(crate) three_decimals_maybe: HashSet<String>,
    /// hour -> (minute, 60): 90 minutes are an hour and a half. A month is no number of days.
    pub(crate) lengths: HashMap<String, (String, f64)>,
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
            three_decimals: strings(&d["units"]["three_decimals"]).into_iter().collect(),
            three_decimals_maybe: strings(&d["units"]["three_decimals_maybe"]).into_iter().collect(),
            lengths: d["units"]["duration_length"]
                .as_object()
                .into_iter()
                .flatten()
                .filter_map(|(unit, v)| Some((unit.clone(), (v.get(0)?.as_str()?.to_string(), v.get(1)?.as_f64()?))))
                .collect(),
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
    /// "to", "for" or "with" was (لعشر, بعشرة): a number of its own begins, من خمس لعشر is five to ten and not fifteen.
    own: bool,
}

fn look(kind: K, v: f64, and: bool) -> Option<Look> {
    Some(Look { kind, v, and, own: false })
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

/// The same, as a fact that is never clear when `odd`.
/// A month is shorter than a year.
fn is_shorter(unit: &str, than: &str) -> bool {
    const UNITS: [&str; 7] = ["second", "minute", "hour", "day", "week", "month", "year"];
    let place = |u: &str| UNITS.iter().position(|x| *x == u);
    // an instalment has no place here, and is no shorter than an hour
    place(unit).is_some_and(|at| Some(at) < place(than))
}

fn never_clear((mut f, next): (Option<Fact>, usize), odd: bool) -> (Option<Fact>, usize) {
    f.iter_mut().for_each(|f| f.odd |= odd);
    (f, next)
}
type KindUnit = (String, Option<String>);

const TEEN_FIRST: [&str; 7] = ["احد", "احدي", "اثنا", "اثني", "اثنتا", "اثنتي", "ثنتا"];

/// Inside a word a long آ is a plain one: آون in اکیاون.
fn one_word(x: &str, y: &str) -> String {
    format!("{x}{}", y.strip_prefix('آ').map_or(y.to_string(), |rest| format!("ا{rest}")))
}

/// The number words that an engine cut in two, in one piece again: اکی آون ہزار is 51,000, "for ty percent" 40.
fn join_cut(b: &Book, lang: &str, toks: &mut Vec<Token>, chars: &[char]) {
    let mut i = 0;
    while i + 1 < toks.len() {
        if is_cut(b, lang, toks, i) {
            let next = toks.remove(i + 1);
            let t = &mut toks[i];
            t.word = one_word(&t.word, &next.word);
            (t.end, t.text) = (next.end, slice(chars, t.start, next.end));
        }
        i += 1;
    }
}

/// Only in front of a hundred, a thousand or a unit, unless the second piece is no word (تری سٹھ لوگ), and never when both
/// pieces are numbers: نو اسی is nine, eighty.
fn is_cut(b: &Book, lang: &str, toks: &[Token], i: usize) -> bool {
    let (x, y) = (&toks[i], &toks[i + 1]);
    let letters = |t: &Token| t.word.chars().count();
    if x.latin != y.latin || letters(x) < 2 || letters(y) < 2 || !strip(&y.gap).is_empty() {
        return false;
    }
    let word = one_word(&x.word, &y.word);
    let is_number = |l: &Words, w: &str| l.value.contains_key(w) || l.hundreds.contains_key(w) || l.hundred.contains(w) || l.scale.contains_key(w);
    let cut = |l: &Words| l.value.get(&word).is_some_and(|v| *v >= 10.0) && (!is_number(l, &y.word) || (!is_number(l, &x.word) && !l.cut_not_first.contains(&x.word)));
    let (own, en) = (!x.latin || !matches!(lang, "ar" | "ur" | "en"), x.latin);
    if !(own && cut(&b.words) || en && cut(&b.en)) {
        return false;
    }
    if b.words.cut_end.contains(&y.word) {
        return true;
    }
    let Some(then) = toks.get(i + 2).filter(|then| strip(&then.gap).is_empty()) else { return false };
    let scale = |l: &Words| l.hundred.contains(&then.word) || l.scale.contains_key(&then.word);
    scale(&b.words) || (then.latin && scale(&b.en)) || [&b.currency, &b.percent, &b.duration].iter().any(|p| p.at(toks, i + 2, lang == "ar").is_some())
}

/// What the whole line says about one word of it, found once: every word asks, and a line can be long.
struct Whole {
    question: bool,
    /// The last "but", "only" or إلا that belongs to a "not".
    first_until: Option<usize>,
    /// The English numbers from one to nine that stand in the line.
    english: Vec<f64>,
}

struct Reader<'a> {
    chars: Vec<char>,
    lang: &'a str,
    b: &'static Book,
    toks: Vec<Token>,
    whole: OnceCell<Whole>,
    /// The token after the last fact.
    used: Cell<usize>,
    /// How many times a word was looked up: a test holds it near the length of the line.
    looks: Cell<usize>,
}

/// The longest number phrase, in words: "nine hundred and ninety nine billion nine hundred ..." has 26.
const LONGEST: usize = 40;

impl<'a> Reader<'a> {
    fn new(text: &str, lang: &'a str) -> Self {
        let lang = language(lang);
        Reader::with(text, lang, book(lang))
    }

    fn with(text: &str, lang: &'a str, b: &'static Book) -> Self {
        let chars: Vec<char> = text.chars().collect();
        let mut toks = tokens_of(&chars, lang);
        for t in toks.iter_mut().filter(|t| b.is_other(&t.text)) {
            t.word.push(OTHER); // no list has it like this
        }
        join_cut(b, lang, &mut toks, &chars);
        Reader { chars, lang, b, toks, whole: OnceCell::new(), used: Cell::new(0), looks: Cell::new(0) }
    }

    fn whole(&self) -> &Whole {
        self.whole.get_or_init(|| {
            let (t, b) = (&self.toks, self.b);
            Whole {
                question: self.chars.iter().rev().find(|c| !c.is_whitespace()).is_some_and(|c| matches!(c, '?' | '؟')),
                first_until: (0..t.len()).find(|n| b.until.at(t, *n, false).is_some()),
                english: t.iter().filter(|x| x.latin).filter_map(|x| b.en.value.get(&x.word).copied()).filter(|v| *v < 10.0).collect(),
            }
        })
    }

    fn word(&self, i: usize) -> &str {
        self.toks.get(i).map(|t| t.word.as_str()).unwrap_or("")
    }

    // ---- one word -> what it can be inside a number
    fn look(&self, i: usize) -> Option<Look> {
        self.look_on(i, 2)
    }

    /// `ahead`: how many more words may be asked about this one. ڈیر عرب روپے asks about عرب, and that about روپے.
    fn look_on(&self, i: usize, ahead: usize) -> Option<Look> {
        self.looks.set(self.looks.get() + 1);
        let t = self.toks.get(i)?;
        if first_is_digit(&t.word) {
            return if self.is_again(i) { None } else { look(K::Digits, 0.0, false) };
        }
        if self.b.percent.at(&self.toks, i, false).is_some() || self.is_again(i) || i > 0 && self.is_again(i - 1) {
            return None; // بالمية is 'percent', not 'with a hundred'
        }
        for l in self.lists(i) {
            let mut forms: Vec<(&str, String)> = vec![("", t.word.clone())];
            if l.lang == "ar" && !(self.b.not.contains(&t.word) && !self.unit_at(i + 1)) {
                // لست ساعات is "for six hours", لست موافق "I am not"; كمية is a quantity, and nobody writes "like a hundred" so
                forms.extend(arabic_prefixes(&t.word).into_iter().filter(|(p, _)| !p.starts_with('ك')));
            }
            let slips = forms.iter().filter_map(|(joined, w)| Some((*joined, l.slip(w)?.clone())));
            let found = |(joined, w): (&str, String)| {
                let own = !matches!(joined, "" | "و" | "ال" | "وال");
                self.find(l, joined, &w, i, ahead).map(|k| Look { own, ..k })
            };
            if let Some(k) = forms.iter().cloned().chain(slips).find_map(found) {
                return Some(k);
            }
        }
        if small_word(&t.word) {
            return look(K::Small, 0.0, false);
        }
        None
    }

    /// الفان وخمسمية is 2,500: a van is not followed by "and five hundred".
    fn hundreds_with_and(&self, i: usize, ahead: usize) -> bool {
        let n = if self.word(i) == "و" { i + 1 } else { i };
        let and = n > i || self.word(i).starts_with('و');
        let digits = read_digits(self.word(n).trim_start_matches('و')).map(|(v, _)| v);
        let value = || ahead.checked_sub(1).and_then(|ahead| self.look_on(n, ahead)).map(|k| k.v);
        and && self.toks.get(i).is_some_and(|t| strip(&t.gap).is_empty()) && digits.or_else(value).is_some_and(|v| (100.0..1000.0).contains(&v))
    }

    /// دوبارہ, "again", as an engine writes it that puts digits for numbers: "2 بارہ". Not two at twelve o'clock, and two words may
    /// be a number: "room دو بارہ".
    fn is_again(&self, i: usize) -> bool {
        self.lang == "ur"
            && self.word(i + 1) == "باره"
            && self.word(i) == "2"
            && strip(&self.toks[i + 1].gap).is_empty()
            && self.b.clock_after.at(&self.toks, i + 2, false).is_none()
            && !(self.unit_at(i + 2) || self.thing_after(i + 1) || self.is_size(i + 2))
    }

    /// A hundred, a thousand, a lakh: دو بارہ ہزار is two or twelve thousand, and not "a thousand again".
    fn is_size(&self, i: usize) -> bool {
        i < self.toks.len() && self.lists(i).iter().any(|l| l.hundred.contains(self.word(i)) || l.scale.contains_key(self.word(i)))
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
    fn find(&self, l: &Words, joined: &str, w: &str, i: usize, ahead: usize) -> Option<Look> {
        let has_and = joined.starts_with('و');
        if joined.ends_with("ال") && l.value.get(w) == Some(&1.0) {
            return None; // الوحدة = the unit, الواحد = each one
        }
        if l.lang == "ar" && TEEN_FIRST.contains(&w) && matches!(self.word(i + 1), "عشر" | "عشره") {
            return look(K::Teen, if w.starts_with("احد") { 11.0 } else { 12.0 }, has_and);
        }
        let before_money = || [&self.b.currency, &self.b.percent].iter().any(|p| p.at(&self.toks, i + 1, false).is_some());
        // Only the word itself is looked at: in a line of nothing else each one would ask all those before it.
        let part = |w: &str| small_word(w) || l.half.contains(w) || l.hundred.contains(w) || l.prefix_part.contains_key(w);
        let behind = || self.after_number(i, l) || i > 0 && strip(&self.toks[i].gap).is_empty() && part(self.word(i - 1));
        if (l.scale_behind.contains(w) && !behind() || l.dual_or_thing.contains(w) && !self.toks[i].text.contains('أ') && !self.hundreds_with_and(i + 1, ahead)) && !before_money() {
            return None;
        }
        for (table, kind) in [(&l.value, K::Value), (&l.hundreds, K::Hundreds), (&l.scale, K::Scale), (&l.dual, K::Dual), (&l.joined, K::Joined), (&l.times, K::Times), (&l.part_after, K::Part)] {
            if let Some(&v) = table.get(w) {
                return look(kind, v, has_and);
            }
        }
        if l.hundred.contains(w) && (!l.hundred_after.contains(w) || self.after_number(i, l) || before_money()) {
            return look(K::Hundred, 100.0, has_and);
        }
        let next = || ahead.checked_sub(1).and_then(|ahead| self.look_on(i + 1, ahead)).map(|n| n.kind);
        if let Some(&v) = l.before_scale.get(w)
            && matches!(next(), Some(K::Hundred | K::Scale))
        {
            return look(K::Value, v, has_and);
        }
        if let Some(&v) = l.with_before_scale.get(w)
            && !(i > 0 && l.with_not_behind.contains(self.word(i - 1)))
            && matches!(next(), Some(K::Hundred | K::Scale))
        {
            return look(K::Value, v, false);
        }
        if !joined.is_empty() {
            return None;
        }
        if let Some(&v) = l.scale_after.get(w) {
            if self.number_behind(i) {
                return look(K::Scale, v, false);
            }
            if before_money() {
                return look(K::Dual, 2.0 * v, has_and); // ألفا ريال: two thousand
            }
        }
        if let Some(&v) = l.english_beside.get(w) {
            // فور هندرد, تونتي فور, ون پوائنٹ فائیو; and فور التوقيع is "upon signing"
            let tens = |p: usize| l.value.get(self.word(p)).is_some_and(|v| (20.0..=90.0).contains(v)) || l.point.contains(self.word(p));
            let behind = i.checked_sub(1).is_some_and(|p| self.english_word(p) && tens(p)) && strip(&self.toks[i].gap).is_empty() && !self.word(i + 1).starts_with("ال");
            // never beside ألف or مية: تو ألف is "a thousand, just now"
            if behind || self.english_word(i + 1) {
                return look(K::Value, v, false);
            }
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
            let all = l.part_or_all.contains(w) && read_digits(self.word(i + 1)).is_some_and(|(v, _)| v >= 100.0);
            return if other || all { None } else { look(K::BeforePart, v, false) };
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
        // ٹو ہنڈرڈ اینڈ ففٹی: the English "and", only between two English number words
        let and = l.and.contains(w) || l.english_and.contains(w) && i > 0 && self.english_number(i - 1) && self.english_number(i + 1);
        and.then(|| look(K::And, 0.0, false)).flatten()
    }

    /// An English number word in other letters stands there: فيفتي, ہنڈرڈ, پوائنٹ.
    fn english_word(&self, i: usize) -> bool {
        self.toks.get(i).is_some_and(|t| !t.latin && self.b.words.english.contains(&t.word))
    }

    /// [`Reader::english_word`], or one of those that are ordinary words too: ون, فور.
    fn english_number(&self, i: usize) -> bool {
        self.english_word(i) || self.toks.get(i).is_some_and(|t| self.b.words.english_beside.contains_key(&t.word))
    }

    /// The word before is a number, with nothing but a space between.
    fn after_number(&self, i: usize, l: &Words) -> bool {
        let Some(p) = i.checked_sub(1) else { return false };
        let word = self.word(p);
        strip(&self.toks[i].gap).is_empty() && (first_is_digit(word) || l.value.contains_key(word) || l.before_scale.contains_key(word))
    }

    /// The word before is a number or the end of one, with nothing but a space between: مئة وخمسين ألفا. Another ألفا is
    /// none, and is not asked: in a line of nothing else each word would ask all those before it.
    fn number_behind(&self, i: usize) -> bool {
        let counts = |k: Look| matches!(k.kind, K::Digits | K::Value | K::Teen | K::Hundred | K::Hundreds);
        let same = |k: usize| self.lists(k).iter().any(|l| l.scale_after.contains_key(self.word(k)));
        i > 0 && strip(&self.toks[i].gap).is_empty() && !same(i - 1) && self.look_on(i - 1, 0).is_some_and(counts)
    }

    /// "two devices", دو کرسیاں, اسی لوگ (80 people; اسی alone is "this very"): a weak number right before what it counts.
    fn counts_things(&self, i: usize) -> bool {
        self.counted_by(i).numbers.contains(self.word(i)) && self.thing_after(i)
    }

    fn counted_by(&self, i: usize) -> &Counted {
        if self.toks[i].latin && matches!(self.lang, "ar" | "ur") { &self.b.en.counted } else { &self.b.words.counted }
    }

    /// Something that can be counted stands right behind word `i`.
    fn thing_after(&self, i: usize) -> bool {
        let (c, Some(next)) = (self.counted_by(i), self.toks.get(i + 1).filter(|t| strip(&t.gap).is_empty())) else { return false };
        let ending = || next.word.chars().count() >= c.min && c.ends.iter().any(|e| next.word.ends_with(e.as_str())) && !c.not.contains(&next.word);
        c.words.contains(&next.word) || ending()
    }

    fn is_weak(&self, i: usize) -> bool {
        let (t, l) = (&self.toks[i], self.lists(i)[0]);
        let mut forms = vec![t.word.clone()];
        if l.lang == "ar" {
            forms.extend(arabic_prefixes(&t.word).into_iter().map(|(_, rest)| rest));
        }
        let first = || l.weak_first.contains(&t.word) && self.begins_part(i) && !self.ends_part(i + 1);
        !self.is_sure(i) && (forms.iter().any(|w| l.is_weak(w)) || first())
    }

    /// اسّی with its double letter written is eighty, اسی may be "this very".
    fn is_sure(&self, i: usize) -> bool {
        self.lang == "ur" && self.toks[i].text.contains('\u{0651}')
    }

    /// A new part of the line begins at word `i`.
    fn begins_part(&self, i: usize) -> bool {
        i == 0 || self.toks.get(i).is_some_and(|t| t.gap.contains([',', '،', '.', '!', '?', '؟', ';', '؛', ':', '۔', '…', '\n']))
    }

    /// Nothing more of this part of the line stands at word `i`.
    fn ends_part(&self, i: usize) -> bool {
        i >= self.toks.len() || self.begins_part(i)
    }

    // ---- a whole number phrase
    /// الساعة خمسة إلا خمس, إلا عشر دقايق, إلا عشرين دقيقة: the word at `at` says the minutes before the hour at word `i`. Not behind من, where إلا may be
    /// a misheard إلى ("from five to ten"), and not إلا عشرة, which may be the hour ten.
    fn minutes_before(&self, i: usize, at: usize) -> bool {
        let minutes = self.look(at).is_some_and(|k| k.kind == K::Value && !k.and && matches!(k.v as i64, 5 | 10 | 20)) && !first_is_digit(self.word(at));
        let unit = self.b.duration.at(&self.toks, at + 1, false).is_some_and(|(unit, _)| unit.name() == "minute");
        let alone = || self.ends_part(at + 1) || self.part_of_day(at + 1).is_some() || !self.has_unit_after(at + 1) && !self.thing_after(at) && self.look(at + 1).is_none();
        minutes && !(i > 1 && self.b.range_from.contains(self.word(i - 2))) && (unit || !self.word(at).ends_with('ه') && alone())
    }

    /// Reads the number that starts at token i (`Reader.number`).
    fn number(&self, i: usize) -> Option<NumberRead> {
        self.phrase(i, true)
    }

    /// `commas`: may the number go on after a comma ("one million, two hundred thousand")? The look at the part behind a
    /// comma ends at the next one: it must not start a look of its own, or every comma would double the work.
    fn phrase(&self, i: usize, commas: bool) -> Option<NumberRead> {
        self.phrase_of(i, commas, self.names_a_thing(i))
    }

    /// `thing`: the word at `i` is the "one" of "this one".
    fn phrase_of(&self, i: usize, commas: bool, thing: bool) -> Option<NumberRead> {
        let (mut total, mut cur, mut last_scale): (f64, Option<f64>, Option<f64>) = (0.0, None, None);
        let mut also: Vec<(String, Value)> = Vec::new();
        let mut j = i;
        let mut said_and = false;
        // where the part after the last thousand began
        let mut mark: Option<(usize, usize)> = None;
        // "ten fifteen": where the second number stands, and the first one
        let mut pair: Option<(usize, f64, usize)> = None;
        let mut hundred = false;
        let spelled = self.spelled(i);
        while j < i + LONGEST {
            let Some(k) = self.look(j) else {
                match self.scale_after_of(j, cur) {
                    Some(at) if j > i && !said_and => j = at, // three quarters of a million
                    _ => break,
                }
                continue;
            };
            let has_and = k.and || said_and;
            // 5,000 ten-inch boxes
            let whole = j == i + 1 && first_is_digit(self.word(i)) && !has_and && cur.is_some_and(|c| c >= 100.0) && matches!(k.kind, K::Value | K::Teen);
            let apart = j == i + 1 && matches!(k.kind, K::Value | K::Teen) && (thing || self.foot_long(j));
            if j > i && (k.own || whole || apart || self.hyphened(j) || !self.may_join(j, if commas && cur.is_none() { last_scale } else { None })) {
                break;
            }
            if j > i && cur.is_none() && !has_and && k.kind != K::And && !self.goes_on(j, last_scale) {
                break;
            }
            let (from, had, also_had) = (if said_and { j - 1 } else { j }, cur.is_some(), also.len());
            if k.kind == K::And {
                let nxt = self.look(j + 1);
                let digits = nxt.is_some_and(|n| n.kind == K::Digits) && (cur.is_none() && self.digits_go_on(j + 1, last_scale));
                if (total == 0.0 && cur.is_none()) || (!digits && nxt.is_none_or(|n| matches!(n.kind, K::And | K::Digits | K::BeforePart))) {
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
                    if let Some((whole, n)) = self.spaced_thousands(j) {
                        (cur, step) = (Some(whole), Some(n));
                    }
                    if step == Some(1)
                        && let Some(s) = self.toks.get(j + 1)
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
                K::Value if j == i && spelled.is_some() => {
                    cur = spelled.map(|(v, _)| v);
                    step = spelled.map(|(_, n)| n);
                }
                // fourteen five hundred is 14,500, twenty five hundred is 2,500
                K::Value if self.is_thousand_and_hundred(i, j, cur, k.v) && !has_and && total == 0.0 => {
                    cur = cur.map(|c| c * 1000.0 + k.v * 100.0);
                    step = Some(2);
                }
                // five hundred and six hundred: two numbers, never 506
                K::Value if cur.is_some_and(|c| c >= 100.0) && self.look(j + 1).is_some_and(|n| n.kind == K::Hundred) => {}
                K::Value => {
                    let gap = strip(&self.toks[j].gap);
                    let only_space = gap.is_empty() || (gap == "-" && k.v > 12.0 && cur.is_some_and(|c| c < 20.0)); // two-fifty; not "five-ten", "fifty-fifty"
                    let english = j > 0 && self.english_number(j - 1) && self.english_number(j);
                    if let Some(new) = self.join(cur, k.v, has_and, total, only_space, (english, self.toks[j].latin)) {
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
                        // مليون ونص المليون
                        let again = self.word(j + 1).strip_prefix("ال").is_some_and(|w| self.b.words.scale.get(w) == last_scale.as_ref());
                        step = Some(if again { 2 } else { 1 });
                    } else if cur.is_none() && total == 0.0 && self.has_thing_after(j + 1) {
                        cur = Some(k.v);
                        step = Some(1);
                    }
                }
                K::Less => {
                    // Arabic: خمسة إلا ربع, ألفين إلا ربع (1,750), السابعة إلا ثلث. Nothing else is taken away: in ما دفع من 5000 إلا 2000 it is "only", and
                    // behind من a misheard إلى, "to". There both numbers stay as they are said, and they are a question
                    if let Some(n) = self.look(j + 1).filter(|n| !n.and) {
                        let hour = self.clock_context(i);
                        if hour && cur.is_some() && self.b.clock_third.contains(self.word(j + 1)) {
                            (cur, step) = (cur.map(|c| c - 1.0 / 3.0), Some(2));
                        } else if let Some(c) = cur.filter(|_| n.kind == K::Part && (hour || !self.is_not_before(i))) {
                            (cur, step) = (Some(c - n.v), Some(2));
                        } else if let Some(c) = cur.filter(|c| hour && is_int(*c) && (1.0..=12.0).contains(c) && self.minutes_before(i, j + 1)) {
                            (cur, step) = (Some(c - n.v / 60.0), Some(2)); // الساعة خمسة إلا خمس دقايق
                        } else if let Some(scale) = last_scale.filter(|s| *s != 0.0 && cur.is_none() && n.kind == K::Part && n.v == 0.25)
                            // Only where the quarter can belong to nothing else: in خمسة آلاف إلا ربع المبلغ it is a quarter of the price, in
                            // عشرة آلاف إلا ربع ساعة one of an hour. Nobody says مية ألف إلا ربع for 99,750
                            && total < 100.0 * scale
                            && (self.ends_part(j + 2) || self.b.currency.at(&self.toks, j + 2, false).is_some())
                            && !self.is_not_before(i)
                        {
                            total -= n.v * scale;
                            j += 2;
                            break;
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
                            // ساڑھے 6,000 is 6,500: the half belongs to the thousand that the digits stand for
                            cur = read_digits(self.word(j + 1)).map(|(d, _)| with_part(d, k.v).0);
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
                        while n < LONGEST
                            && let Some(d) = self.look(j + n)
                        {
                            let digit = (d.kind == K::Value && is_int(d.v) && d.v < 100.0) || d.kind == K::Digits;
                            if !digit || self.toks[j + n].gap.chars().any(|g| matches!(g, ',' | '،' | '.' | '?' | '!')) {
                                break;
                            }
                            // three point seventy five, ثلاثة فاصلة خمسة وسبعين
                            let tens = |v: f64| (20.0..=90.0).contains(&v) && py_mod(v, 10.0) == 0.0;
                            let last = self.look(j + n - 1).filter(|k| n > 1 && k.kind == K::Value && !k.and).map(|k| k.v);
                            let both = last.filter(|l| d.kind == K::Value && if d.and { (1.0..10.0).contains(l) && tens(d.v) } else { tens(*l) && (1.0..10.0).contains(&d.v) });
                            if let Some(last) = both {
                                tail.truncate(tail.len() - num_str(last).len());
                                tail.push_str(&num_str(last + d.v));
                            } else if d.kind == K::Value {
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
        // ایک لاکھ ستر is 170,000 and دو کروڑ بیس 2 crore 20 lakh: nobody says 100,070. ایک لاکھ ایک is a present, 100,001
        if let (Some(c), Some(s), Some((at, _))) = (cur, last_scale, mark)
            && (s == 1e5 || s == 1e7 || s == 1e9 && self.lang.starts_with("ur"))
            && is_int(c)
            && (2.0..100.0).contains(&c)
            && strip(&self.toks[at].gap).is_empty()
            && self.look(at).is_some_and(|k| !k.and && k.kind != K::And)
        {
            total += c * s / 100.0;
            (cur, last_scale) = (None, Some(s / 100.0));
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

    /// "fourteen five hundred": the number so far counts thousands. Only in English, and never in "twenty five hundred".
    fn is_thousand_and_hundred(&self, i: usize, j: usize, cur: Option<f64>, v: f64) -> bool {
        self.lists(j)[0].lang == "en"
            && !first_is_digit(self.word(i))
            && strip(&self.toks[j].gap).is_empty()
            && (1.0..10.0).contains(&v)
            && cur.is_some_and(|c| (10.0..20.0).contains(&c) || (20.0..100.0).contains(&c) && py_mod(c, 10.0) != 0.0)
            && self.look(j + 1).is_some_and(|n| n.kind == K::Hundred)
    }

    /// "this one fifty riyals", "the new one thirty thousand dollars", "second one twenty": the "one" at `i` names a thing and
    /// is no part of the number behind it. "The price one fifty" and "make that one fifty" are 150.
    fn names_a_thing(&self, i: usize) -> bool {
        let beside = |k: usize| k > 0 && self.toks.get(k).is_some_and(|t| strip(&t.gap).is_empty());
        if !beside(i) {
            return false;
        }
        let word = self.word(i);
        let one = |l: &&Words| l.value.get(word) == Some(&1.0) || l.english_beside.get(word) == Some(&1.0);
        let Some(known) = self.lists(i).into_iter().find(one).map(|l| &l.that_one) else { return false };
        if known.beside.contains(self.word(i - 1)) {
            return !(beside(i - 1) && known.not_after.contains(self.word(i - 2)));
        }
        let from = (0..i).rev().take_while(|k| known.kind.contains(self.word(*k)) && beside(k + 1)).last();
        from.is_some_and(|k| self.begins_part(k) || known.the.contains(self.word(k - 1)))
    }

    /// "one twenty foot container", "two forty foot containers": the number at `j` is how long the thing is.
    fn foot_long(&self, j: usize) -> bool {
        let Some(tens) = self.look(j).filter(|k| matches!(k.kind, K::Value | K::Digits)) else { return false };
        let (sizes, words) = &self.lists(j)[0].that_one.foot;
        let ones = self.look(j + 1).filter(|k| k.kind == K::Value && k.v < 10.0 && !k.and && py_mod(tens.v, 10.0) == 0.0);
        let size = if tens.kind == K::Digits { read_digits(self.word(j)).map_or(0.0, |(v, _)| v) } else { tens.v };
        let (size, next) = ones.map_or((size, j + 1), |k| (size + k.v, j + 2));
        sizes.contains(&size) && words.contains(self.word(next))
    }

    /// "ten-inch", "twenty-five-year": the number at `j` belongs to the word behind its hyphen, and is one of its own. Not
    /// before money: "one hundred fifty-dollar" is 150.
    fn hyphened(&self, j: usize) -> bool {
        let joined = |n: usize| self.toks.get(n).is_some_and(|t| t.gap == "-");
        let end = (j + 1..j + 4).take_while(|n| joined(*n)).find(|n| self.look(*n).is_none());
        self.toks[j].gap != "-" && end.is_some_and(|n| [&self.b.currency, &self.b.percent].iter().all(|p| p.at(&self.toks, n, false).is_none()))
    }

    /// "five-zero" = 50, "one-five" = 15, "two five zero" = 250, خمسة صفر: said digit by digit to make it clear. The value and
    /// how many words it takes. Two digits count when the second one is zero, or in "one-five" with its hyphen or alone in
    /// its part of the line. "Two three days" is a range, "one three bedroom flat" one flat, and four digits are a code.
    fn spelled(&self, i: usize) -> Option<(f64, usize)> {
        let digit = |n: usize| self.look(n).filter(|k| k.kind == K::Value && is_int(k.v) && k.v < 10.0 && !k.and && !(k.own && n > i)).map(|k| k.v);
        let mut said = [0.0; 4];
        let mut n = 0;
        while n < said.len()
            && (n == 0 || self.toks.get(i + n).is_some_and(|t| matches!(t.gap.as_str(), " " | "-")))
            && let Some(v) = digit(i + n)
        {
            said[n] = v;
            n += 1;
        }
        let (next, hyphen) = (i + n, self.toks.get(i + 1).is_some_and(|t| t.gap == "-"));
        let clear = match said[..n] {
            [a, 0.0] => a > 0.0,
            [1.0, b] => b > 2.0 && self.b.duration.at(&self.toks, next, false).is_none() && (hyphen || (self.begins_part(i) && self.ends_part(next))),
            [a, b, c] => a > 0.0 && !(b == a + 1.0 && c == b + 1.0),
            _ => false,
        };
        clear.then(|| (said[..n].iter().fold(0.0, |sum, d| sum * 10.0 + d), n))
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
        self.look(j).is_some_and(|k| k.kind == K::Scale) || self.unit_at(j)
    }

    /// Money, percent or a time stands there.
    fn unit_at(&self, j: usize) -> bool {
        let b = self.b;
        [&b.percent, &b.currency].iter().any(|p| p.at(&self.toks, j, false).is_some()) || self.duration_at(j).is_some()
    }

    /// A length of time. Not the week of ہفتے کو, "on Saturday", and not the day of قبل سبع يوم الأحد, "before seven on Sunday".
    fn duration_at(&self, j: usize) -> Option<(Pv, usize)> {
        let (unit, n) = self.b.duration.at(&self.toks, j, false)?;
        let next = self.word(j + n);
        let saturday = unit.name() == "week" && matches!(next, "كو" | "ko");
        let on_a_day = self.lang == "ar" && unit.name() == "day" && self.b.weekday.at(&self.toks, j + n, false).is_some();
        (!saturday && !on_a_day).then_some((unit, n))
    }

    /// After a thousand: does the next part belong to the same number? With an "and" it does. Without one, a comma lets only
    /// a part of a hundred or more go on ("one million, two hundred thousand"), and Arabic needs the "and" after a comma
    /// and before a single digit (ألفين ثلاثة = two or three thousand).
    fn goes_on(&self, j: usize, last_scale: Option<f64>) -> bool {
        let Some(scale) = last_scale else { return true };
        let arabic = self.lang == "ar" && !self.toks[j].latin;
        if self.toks[j].gap.contains([',', '،']) {
            return !arabic && self.phrase(j, false).is_some_and(|n| (100.0..scale).contains(&n.value));
        }
        let single = self.look(j).is_some_and(|k| k.kind == K::Value && k.v < 10.0);
        !arabic || !single || self.look(j + 1).is_some_and(|k| matches!(k.kind, K::Hundred | K::Scale))
    }

    /// A "not" stands in the line before word `i`, also as ولا, and also behind a comma: ما حضر أحد، من 30 إلا 5.
    fn is_not_before(&self, i: usize) -> bool {
        let is_not = |w: &str| self.b.not.contains(w) || w.strip_prefix(['و', 'ف']).is_some_and(|w| self.b.not.contains(w));
        (i.saturating_sub(60)..i).any(|k| is_not(self.word(k)) || self.not_inside(k, self.word(k)))
    }

    /// Digits behind an "and" that belong to the number before it: "38 thousand and 880", "2 million and 500 thousand", ألف
    /// و50 ريال. Only a part smaller than the last thousand, and from a hundred on, right behind its و, or before money. What
    /// has a percent, a length of time, an hour or a month behind it is a number of its own: 50 ألف و3 شهور.
    fn digits_go_on(&self, at: usize, last_scale: Option<f64>) -> bool {
        let (Some(scale), Some((digits, _))) = (last_scale, read_digits(self.word(at))) else { return false };
        let b = self.b;
        // ألف و 5 مية: the hundred counts with its five
        let own = self.look(at + 1).and_then(|k| if k.kind == K::Hundred { Some(100.0) } else { (k.kind == K::Scale).then_some(k.v) });
        let (value, next) = own.map_or((digits, at + 1), |by| (digits * by, at + 2));
        let has = |p: &Phrases| p.at(&self.toks, next, false).is_some();
        let other = [&b.percent, &b.duration, &b.clock_after, &b.month].into_iter().any(has) || self.part_of_day(next).is_some();
        value < scale && !other && (value >= 100.0 || self.toks[at].gap.is_empty() || has(&b.currency))
    }

    /// "15 000", "1 500 000", "74 ,000", "74, 000": groups of three digits with a space, or with a comma that slipped. The whole
    /// number and how many words it takes. With nothing but spaces the last group ends in 00, and "200 300" stays two numbers.
    fn spaced_thousands(&self, j: usize) -> Option<(f64, usize)> {
        let first = self.word(j);
        if !all_digits(first) || first.len() > 3 || first.starts_with('0') {
            return None;
        }
        let comma = |n: usize| matches!(self.toks[n].gap.as_str(), " ," | " ،") || (self.word(n) == "000" && matches!(strip(&self.toks[n].gap), "," | "،"));
        let space = |n: usize| matches!(self.toks[n].gap.as_str(), " " | "\u{a0}" | "\u{202f}");
        let mut end = (j + 1..j + 5).take_while(|n| all_digits(self.word(*n)) && self.word(*n).len() == 3 && (comma(*n) || space(*n))).last().map_or(j + 1, |n| n + 1);
        while end > j + 1 && !comma(end - 1) && !self.word(end - 1).ends_with("00") {
            end -= 1;
        }
        let two = end == j + 2 && first.len() == 3 && first.ends_with("00") && self.word(j + 1) != "000";
        if end == j + 1 || two {
            return None;
        }
        (j..end).map(|n| self.word(n)).collect::<String>().parse().ok().map(|whole| (whole, end - j))
    }

    /// "20 500 riyal notes", "150 ,200 and 300": one number, or a count and what is counted. Not "15 000", because nobody
    /// says three zeros, and not three groups. By their characters.
    fn perhaps_two(&self) -> Vec<(usize, usize)> {
        let two = |j: usize| self.spaced_thousands(j).is_some_and(|(_, n)| n == 2) && self.word(j + 1) != "000";
        (0..self.toks.len()).filter(|j| two(*j)).map(|j| (self.toks[j].start, self.toks[j + 1].end)).collect()
    }

    /// Can v follow cur inside one number? (`Reader.join`) `english`: both are English words in other letters. `latin`: v stands in Latin letters.
    fn join(&self, cur: Option<f64>, v: f64, has_and: bool, total: f64, only_space: bool, (english, latin): (bool, bool)) -> Option<f64> {
        let Some(cur) = cur else { return Some(v) };
        if !is_int(v) || !is_int(cur) {
            return None;
        }
        let low = py_mod(cur, 100.0);
        let lang = self.lang;
        if cur >= 100.0 && low == 0.0 && v < 100.0 {
            return Some(cur + v);
        }
        if lang == "ar" && (1.0..=9.0).contains(&low) && v == 10.0 && !has_and && !latin {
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
            && (english || self.english_pair(v))
        {
            return Some(cur + v); // twenty five, سیونٹی فور
        }
        let tens = cur >= 30.0 && py_mod(cur, 10.0) == 0.0 && (v == cur || v == cur + 10.0); // fifty fifty, thirty forty
        if (lang == "en" || english) && (1.0..=99.0).contains(&cur) && (10.0..=99.0).contains(&v) && !has_and && total == 0.0 && only_space && !tens {
            return Some(cur * 100.0 + v); // nine fifty, twenty twenty six
        }
        None
    }

    fn english_pair(&self, v: f64) -> bool {
        self.lang == "en" || self.whole().english.contains(&v)
    }

    fn may_join(&self, j: usize, after_scale: Option<f64>) -> bool {
        let gap = &self.toks[j].gap;
        if gap.chars().any(|c| matches!(c, '.' | '?' | '!' | '؟' | ';' | '؛' | ':' | '/' | '\n' | '۔' | '…' | '(' | ')' | '—')) || gap.contains(" -") {
            return false;
        }
        !gap.chars().any(|c| c == ',' || c == '،') || after_scale.is_some_and(|s| s != 0.0)
    }

    /// The small money behind an amount: 2 روپے 40 پیسے is 2.40, خمسة دراهم وخمسين فلس 5.50, and a dinar has 1,000 fils. The whole
    /// value and the next token.
    fn with_small_money(&self, value: f64, unit: &str, j: usize) -> Option<(f64, usize)> {
        let k = if self.look(j).is_some_and(|k| k.kind == K::And) { j + 1 } else { j };
        let n = self.number(k).filter(|n| is_int(value) && is_int(n.value) && n.value > 0.0 && self.may_join(k, None))?;
        self.b.small_money.iter().find_map(|(words, of)| {
            let size = *of.get(unit)?;
            let (_, m) = words.at(&self.toks, n.next, false)?;
            (n.value < size).then(|| (tidy((value * size + n.value) / size), n.next + m))
        })
    }

    /// "Half upfront", نص المبلغ مقدم, آدھا ایڈوانس, "a third on delivery": a part of a payment is a percent. Only beside a word
    /// about paying: half a day and "the first half" are none.
    fn part_of_payment(&self, i: usize, out: &[Fact]) -> Got {
        let b = self.b;
        let (hit, n) = b.payment_part.at(&self.toks, i, false).or_else(|| b.payment_part.at(&self.toks, i, self.lang == "ar"))?;
        let Pv::Pair(_, percent) = hit else { return None };
        let end = (i + n..self.toks.len()).find(|k| self.begins_part(*k)).unwrap_or(self.toks.len());
        let paying = |from: usize, to: usize| (from..to).any(|k| b.payment.at(&self.toks, k, false).is_some());
        let from = (0..=i).rev().find(|k| self.begins_part(*k)).unwrap_or(0);
        let behind = paying(i + n, end.min(i + n + 4));
        // السعر بدرهم ونص is a dirham and a half, not half of the price: a half with "and" needs its paying behind it, or right before
        // it (نص مقدم ونص بعد شهر, نص عند التوقيع ونص). Behind a coin or a time it may be both, بدولار ونص المبلغ: never clear.
        let paid = |k: usize| (k.saturating_sub(2)..=k).any(|s| b.payment.at(&self.toks, s, false).is_some_and(|(_, len)| s + len == k + 1));
        // والتسليم الوحدة ونص: delivery at half past one, and no second half
        let hour = |k: usize| b.clock_hours.at(&self.toks, k, false).is_some_and(|(_, len)| len == 1);
        let before = || paying(from.max(i.saturating_sub(3)), i);
        // نص المبلغ كاش ونص تحويل: the first half was a part of the payment, so the second one is too
        let (beside, odd) = match self.before_and_half(i) {
            Some(k) => {
                let (unit, second) = (self.is_one_unit(k) || self.is_measure(k), !hour(k) && before() && self.has_paid_part(out, i));
                (behind || !unit && (paid(k) || second), unit || !behind && !paid(k) && !self.ends_a_payment(k))
            }
            None => (behind || before(), false),
        };
        // نص مليون is 500,000, "half a percent" 0.5
        (beside && !self.unit_at(i + n) && !self.has_thing_after(i + n)).then(|| never_clear((Some(Fact::new("percent", percent, None)), i + n), odd))
    }

    /// The word before an Arabic "and a half" at `i`, بدرهم ونص and بدرهم و نص.
    fn before_and_half(&self, i: usize) -> Option<usize> {
        let joined = |k: usize| strip(&self.toks[k].gap).is_empty();
        let part = self.look(i).filter(|k| self.lang == "ar" && i > 0 && k.kind == K::Part && joined(i))?;
        if part.and { Some(i - 1) } else { (i > 1 && self.word(i - 1) == "و" && joined(i - 1)).then(|| i - 2) }
    }

    /// A coin or a time ends at `k`: بدرهم, بدينار كويتي, بساعة. Not "in the dollar", بالدولار: that is no one dollar.
    fn is_one_unit(&self, k: usize) -> bool {
        (0..3.min(k + 1)).any(|n| {
            let the = arabic_prefixes(self.word(k - n)).iter().any(|(p, _)| p.ends_with("ال") || p.ends_with("لل"));
            !the && [&self.b.currency, &self.b.duration].iter().any(|p| p.at(&self.toks, k - n, true).is_some_and(|(_, len)| len == n + 1))
        })
    }

    /// 'half' and 'ربع' count only in front of a million, a percent, an hour or money, "a quarter of an hour" too.
    fn has_thing_after(&self, j: usize) -> bool {
        let mut j = if self.word(j) == "of" && small_word(self.word(j + 1)) { j + 1 } else { j };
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
                .or_else(|| self.clock_words(i, &out))
                .or_else(|| self.named_day(i))
                .or_else(|| self.dual_word(i))
                .or_else(|| self.number_fact(i, &out))
                .or_else(|| self.wrong_groups(i))
                .or_else(|| self.lost_percent(i))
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
                if i > 0 && matches!(f.kind.as_str(), "amount" | "percent" | "number" | "duration") && self.names_a_thing(i - 1) {
                    let whole = self.phrase_of(i - 1, true, false).filter(|n| n.next > i).map(|n| n.value);
                    f.with_one = whole.filter(|v| f.value.num().is_some_and(|own| own != *v));
                }
                if f.weak { weak.push(f) } else { out.push(f) }
                self.used.set(nxt);
            }
            i = nxt.max(i + 1);
        }
        self.share_range(&mut out);
        out.retain_mut(|f| {
            if f.maybe && f.kind == "number" && f.value.num().is_some_and(|v| v < 100.0) {
                f.weak = true;
                weak.push(f.clone());
                return false;
            }
            f.maybe &= f.kind == "per"; // "two" got its thousand or its days from the number behind it
            true
        });
        self.late_money(&mut out);
        self.perhaps_another(&mut out);
        self.pieces(&mut out, &weak);
        self.one_price_or_two(&mut out);
        self.share_per(&mut out);
        self.odd_ranges(&mut out);
        self.lost_and(&mut out);
        self.one_breath(&mut out);
        self.the_day_or_the_one(&mut out);
        self.a_price_beside_a_day(&mut out);
        for (start, end) in self.broken_words().into_iter().chain(self.perhaps_two()) {
            // "3hirtwo thousand": the thousand too
            let touches = |f: &Fact| (f.start < end as i64 || (f.bare && f.start <= end as i64 + 1)) && f.end > start as i64;
            for f in out.iter_mut().chain(&mut weak).filter(|f| touches(f)) {
                f.odd = true;
                f.pieces.iter_mut().for_each(|p| p.cut = false);
            }
        }
        (out, weak)
    }

    /// Which two numbers may be one, for the comparison of two ears. The first one may be a weak word: واحد ثلاثين ألف.
    fn pieces(&self, facts: &mut [Fact], weak: &[Fact]) {
        for n in 0..facts.len() {
            let start = facts[n].start;
            let before = facts[..n].last().into_iter().chain(weak.iter().filter(|w| w.start < start)).max_by_key(|f| f.start);
            facts[n].pieces = before.and_then(|a| self.as_one(a, &facts[n]));
        }
        for n in 1..facts.len() {
            if let Some(one) = self.never_two(&facts[n - 1], &facts[n]) {
                facts[n].pieces = Some(one);
                (facts[n - 1].odd, facts[n].odd) = (true, true);
            }
        }
        // the first piece may be a weak word: "for a thousand. Five hundred", بألف. خمسمية
        for n in 0..facts.len() {
            let start = facts[n].start;
            let before = facts[..n].last().into_iter().chain(weak.iter().filter(|w| w.start < start)).max_by_key(|f| f.start);
            let Some((uid, one)) = before.and_then(|a| Some((a.uid, self.cut_by_a_stop(a, &facts[n])?))) else { continue };
            // `ones_apart` knows how "35. ألف" is written
            if facts[n].pieces.as_ref().is_none_or(|known| !known.alone || known.or != Or::Nothing || known.value != one.value) {
                facts[n].pieces = Some(one);
            }
            facts[..=n].iter_mut().filter(|f| f.uid == uid || f.start == start).for_each(|f| f.odd = true);
            // "2 lakh. Fifty 3 k": the third one was a question together with the second
            facts[n + 1..].iter_mut().take(1).filter(|f| f.pieces.is_some()).for_each(|f| f.odd = true);
        }
    }

    /// "2 crore. 10 lakh", "2 million. 500 thousand", "5,000. 600 riyals" and "5. thousand riyals": a full stop inside of one number, as an engine
    /// writes a short break of the voice. Both ears hear the same break, so it is a question also when they wrote the same, with the whole number
    /// first. The two are read as before and only lose their certainty. A word or a coin between them makes them two. In Arabic a comma does the same behind
    /// a number word; English and Urdu read "2 crore, 10 lakh" as one number already.
    fn cut_by_a_stop(&self, a: &Fact, b: &Fact) -> Option<Pieces> {
        let (last, first, end) = (self.token_at(a.end - 1)?, self.token_at(b.start)?, self.token_at(b.end - 1)?);
        let is_sum = |f: &Fact| matches!(f.kind.as_str(), "number" | "amount") && !f.soft;
        let gap = strip(&self.toks[last + 1].gap);
        let and = first == last + 2 && strip(&self.toks[first].gap).is_empty() && self.look(last + 1).is_some_and(|k| k.kind == K::And);
        let is_comma = self.lang == "ar" && matches!(gap, "," | "،") && !first_is_digit(self.word(last));
        let is_stop = is_comma || !gap.is_empty() && gap.chars().all(|c| matches!(c, '.' | '…' | '۔'));
        if !is_sum(a) || !is_sum(b) || !(and || first == last + 1) || !is_stop {
            return None;
        }
        let (x, y) = (a.value.num().filter(|x| is_int(*x))?, b.value.num().filter(|y| is_int(*y))?);
        let its_word = self.look(first).filter(|k| k.kind == K::Scale && !k.and && !and && b.bare && (2.0..1000.0).contains(&x));
        let value = match its_word {
            Some(k) => x * k.v + y - k.v,
            None => self.with_its_word(last, first, x, b).or_else(|| self.fits_below(last, x, y, is_comma).then_some(x + y))?,
        };
        let of_number = (first..=end).rev().find(|n| first_is_digit(self.word(*n)) || self.look(*n).is_some())?; // not its coin
        let written = if its_word.is_some() { None } else { self.in_one_piece([last, first], value) };
        Some(Pieces { at: (a.start, self.toks[of_number].end as i64), value, written, alone: true, cut: false, or: Or::Sentence })
    }

    /// "2 crore 10. lakh": the ten has its word behind the full stop, and the reader may have read 2 crore 10 lakh already.
    fn with_its_word(&self, last: usize, first: usize, x: f64, b: &Fact) -> Option<f64> {
        let k = self.look(first).filter(|k| k.kind == K::Scale && !k.and && b.bare && first == last + 1 && b.value.num() == Some(k.v))?;
        let ones = self.one_number(last).filter(|v| (1.0..100.0).contains(v) && x >= k.v)?;
        let whole = if py_mod(x, 1000.0) == ones { x - ones + ones * k.v } else { x };
        (py_mod(whole, k.v * 100.0) == ones * k.v).then_some(whole)
    }

    /// Whether `y` fits below the last word of `x`, which ends with word `last`: a lakh, thousands or five hundred behind a crore, fifty behind a
    /// thousand. Nothing is said behind two and a half million, and behind a comma only what is not much smaller: "not thirty thousand, thirteen".
    fn fits_below(&self, last: usize, x: f64, y: f64, is_comma: bool) -> bool {
        let of_word = || self.look(last).filter(|k| matches!(k.kind, K::Hundred | K::Hundreds | K::Scale | K::Dual | K::Joined)).map(|k| k.v);
        let unit = if first_is_digit(self.word(last)) { Some(x).filter(|x| *x >= 1000.0) } else { of_word() };
        let size = unit.and_then(|unit| [1e9, 1e7, 1e6, 1e5, 1e3, 1e2].into_iter().find(|size| unit >= *size && py_mod(x, *size) == 0.0));
        size.is_some_and(|size| (if is_comma { (size / 10.0).min(1000.0) } else { 1.0 }..size).contains(&y))
    }

    /// Two numbers that nobody says one behind the other: together they are one, and the text alone does not say it for sure. Neither of them is
    /// ever clear, and beside the whole number in the other ear they are one question.
    fn never_two(&self, a: &Fact, b: &Fact) -> Option<Pieces> {
        let (last, first, end) = (self.token_at(a.end - 1)?, self.token_at(b.start)?, self.token_at(b.end - 1)?);
        let is_number = a.kind == "number" && matches!(b.kind.as_str(), "number" | "amount") && first > last;
        let value = is_number.then(|| self.hundreds_unsaid(a, b, (last, first, end)).or_else(|| self.with_word_hundred(a, b, (last, first)))).flatten()?;
        Some(Pieces { at: (a.start, b.end), value, written: None, alone: false, cut: false, or: Or::Said })
    }

    /// "Four thousand five fifty" is 4,550 with its "hundred" left out, and no 4,005 and 50. "In two thousand five fifty people came" is a year
    /// and people.
    fn hundreds_unsaid(&self, a: &Fact, b: &Fact, (last, first, end): (usize, usize, usize)) -> Option<f64> {
        let (x, y) = (a.value.num().filter(|x| is_int(*x) && *x >= 1000.0)?, b.value.num().filter(|y| is_int(*y) && *y >= 10.0)?);
        let in_words = [last, first].iter().all(|n| !first_is_digit(self.word(*n)));
        let is_year = (1900.0..2100.0).contains(&x) && b.kind == "number" && self.thing_after(end);
        let ones = py_mod(x, 1000.0);
        if first != last + 1 || !strip(&self.toks[first].gap).is_empty() || !in_words || is_year {
            return None;
        }
        // in Arabic letters "five fifty" is 550 already
        if ones == 0.0 { (100.0..1000.0).contains(&y).then_some(x + y) } else { (ones < 10.0 && y < 100.0).then_some(x + ones * 99.0 + y) }
    }

    /// "4000 and 5 hundred riyals": an engine that writes the thousands in digits and the hundred as a word. "4000 and 500 riyals" may be two
    /// prices.
    fn with_word_hundred(&self, a: &Fact, b: &Fact, (last, first): (usize, usize)) -> Option<f64> {
        let digits = |n: usize| read_digits(self.word(n)).map(|(v, _)| v).filter(|_| first_is_digit(self.word(n)));
        let (x, y) = (digits(last).filter(|x| a.value.num() == Some(*x) && *x >= 1000.0 && py_mod(*x, 1000.0) == 0.0)?, digits(first).filter(|y| (1.0..10.0).contains(y))?);
        let and = first == last + 2 && self.look(last + 1).is_some_and(|k| k.kind == K::And) || first == last + 1 && self.look(first).is_some_and(|k| k.and);
        let is_hundred = b.kind == "amount" && b.value.num() == Some(y * 100.0) && !first_is_digit(self.word(first + 1));
        (and && is_hundred).then_some(x + y * 100.0)
    }

    /// The two as one number that an engine wrote in two pieces, as it sounds.
    fn as_one(&self, a: &Fact, b: &Fact) -> Option<Pieces> {
        let counts = |f: &Fact| matches!(f.kind.as_str(), "number" | "amount" | "percent");
        let (last, first, end) = (self.token_at(a.end - 1)?, self.token_at(b.start)?, self.token_at(b.end - 1)?);
        if !counts(a) || !counts(b) || first <= last {
            return None;
        }
        self.like_a_range(a, b, (last, first, end)).or_else(|| self.ones_apart(a, b, (last, first))).or_else(|| self.two_or_one(a, b, (last, first, end)))
    }

    /// What stands at word `n`: a number in digits, or one of the number words.
    fn one_number(&self, n: usize) -> Option<f64> {
        if first_is_digit(self.word(n)) {
            return read_digits(self.word(n)).map(|(v, _)| v).filter(|v| is_int(*v) && !self.word(n).starts_with('0'));
        }
        self.look(n).filter(|k| matches!(k.kind, K::Value | K::Hundreds) && !k.own).map(|k| k.v)
    }

    /// The thousand of a number that begins with word `n`: 1,000 in "7,000", and in "7 thousand" the word behind it. Its second
    /// value says whether the digits hold it.
    fn thousand_of(&self, n: usize, v: f64) -> (f64, bool) {
        let digits = [1e9, 1e6, 1e3].into_iter().find(|s| v >= *s);
        let word = || match self.look(n + 1).filter(|_| strip(&self.toks[n + 1].gap).is_empty()) {
            Some(k) => (k.kind == K::Scale).then_some(k.v),
            None => (self.word(n + 1) == "k").then_some(1e3),
        };
        digits.map(|s| (s, true)).or_else(|| word().map(|s| (s, false))).unwrap_or((1.0, true))
    }

    /// The number of both pieces as the screen writes it, in the place of the first and the second word. Not among digits of another
    /// script.
    fn in_one_piece(&self, words: [usize; 2], value: f64) -> Option<String> {
        let texts = words.map(|n| &self.toks[n].text);
        let other = texts.iter().any(|t| t.chars().any(|c| is_decimal(c) && !c.is_ascii()));
        let commas = value >= 10_000.0 || texts.iter().any(|t| t.contains(','));
        (!other).then(|| if commas { num_with_commas(value) } else { num_str(value) })
    }

    /// "9 to 7,000", "9-7 thousand" and "6,000 to 1,000" are 97,000 and 61,000: an engine wrote the tens and the ones of one number as a
    /// range that nobody says. "6 to 7,000" may be a range too, and "2 to 3,000", or one behind "from", always is. "60 6,000" is 66,000.
    /// In front of what is counted also without a thousand, never in front of hours or days. Arabic says the ones first, and Urdu has a
    /// word for each number.
    fn like_a_range(&self, a: &Fact, b: &Fact, (last, first, end): (usize, usize, usize)) -> Option<Pieces> {
        let gap = |n: usize| strip(&self.toks[n].gap);
        let to = first == last + 2 && self.word(last + 1) == "to" && self.lang != "ur-Latn" && gap(last + 1).is_empty() && gap(first).is_empty();
        let hyphen = self.lang == "en" && first == last + 1 && matches!(gap(first), "-" | "–");
        let space = self.lang == "en" && first == last + 1 && gap(first).is_empty();
        let begin = self.token_at(a.start)?;
        // one word, or a coin and one word: "$9"
        let is_one = begin == last || self.b.currency.at(&self.toks, begin, false).is_some_and(|(_, n)| begin + n == last);
        if !(to || hyphen || space) || !is_one || (1..=2).any(|k| begin >= k && self.b.range_from.contains(self.word(begin - k))) {
            return None;
        }
        let (x, y) = (self.one_number(last)?, self.one_number(first)?);
        let (size, in_digits) = self.thousand_of(first, y);
        let ones = if in_digits { (y / size).floor() } else { y };
        let own = if x >= 1000.0 && in_digits { x / size } else { x };
        let value = b.value.num().filter(|v| (ones * size..(ones + 1.0) * size).contains(v))?;
        let tens = (20.0..=90.0).contains(&own) && py_mod(own, 10.0) == 0.0;
        if !(1.0..10.0).contains(&ones) || size == 1.0 && !(b.kind != "number" || self.thing_after(end)) {
            return None;
        }
        let notes = b.kind == "amount" && self.thing_after(end); // "20 5,000 rupee notes"
        let or = if tens && x == own && (hyphen || space) && !notes {
            Or::Nothing
        } else if !(2.0..10.0).contains(&own) || !is_int(own) || space {
            return None;
        } else if own >= ones {
            Or::Nothing
        } else if size > 1.0 && ![2.0, 3.0, 5.0].contains(&own) {
            Or::Said
        } else {
            return None;
        };
        let front = if tens { own } else { own * 10.0 };
        let written = if in_digits { front * size + y } else { front + y };
        Some(Pieces { at: (self.toks[last].start as i64, self.toks[first].end as i64), value: front * size + value, written: self.in_one_piece([last, first], written), alone: true, cut: false, or })
    }

    /// "8، و60,000" and "8 40,000" are 68,000 and 48,000 in Arabic, and "35. ألف" is 35,000: a comma, a full stop or a lost و inside of one
    /// number. Not behind a word that has a number of its own: "package 8, 40,000 riyals". "8 و60,000" without a comma stays two numbers:
    /// the 8 may be a day or a count, and nobody can tell it from the words in front. Only right behind "the price" it is none of them: there the
    /// two are one question beside 68,000 in the other ear, and not one for each piece. In both ears both are marked.
    fn ones_apart(&self, a: &Fact, b: &Fact, (last, first): (usize, usize)) -> Option<Pieces> {
        if self.lang != "ar" || a.start != self.toks[last].start as i64 || self.has_own_number(last) {
            return None;
        }
        let gap = |n: usize| strip(&self.toks[n].gap);
        let cut = |n: usize| matches!(gap(n), "," | "،" | ".");
        let x = self.one_number(last)?;
        let k = self.look(first)?;
        let and = first == last + 2 && self.look(last + 1).is_some_and(|k| k.kind == K::And);
        let at = (a.start, self.toks[first].end as i64);
        if k.kind == K::Scale && !k.and && b.bare && first == last + 1 && cut(first) && (2.0..1000.0).contains(&x) {
            let written = format!("{} {}", self.toks[last].text, self.toks[first].text);
            return Some(Pieces { at, value: x * k.v + b.value.num()? - k.v, written: Some(written), alone: true, cut: false, or: Or::Nothing });
        }
        // not behind بـ, which is "on" as well
        let behind_price = |n: usize| self.word(n).chars().count() > 2 && self.b.late_price[0].contains(self.word(n));
        let is_price = and && !cut(last + 1) && gap(last).is_empty() && gap(last + 1).is_empty() && last.checked_sub(1).is_some_and(behind_price);
        let is_apart = match (and, first == last + 1) {
            (true, _) => (cut(last + 1) || is_price) && gap(first).is_empty(),
            (_, true) => if k.and { cut(first) } else { gap(first).is_empty() },
            _ => false,
        };
        let y = self.one_number(first).filter(|_| is_apart && (1.0..10.0).contains(&x))?;
        let (size, in_digits) = self.thousand_of(first, y);
        let tens = if in_digits { (y / size).floor() } else { y };
        let is_tens = (20.0..=90.0).contains(&tens) && py_mod(tens, 10.0) == 0.0;
        let value = b.value.num().filter(|v| is_tens && (tens * size..(tens + 1.0) * size).contains(v))?;
        if size == 1.0 && b.kind == "number" {
            return None;
        }
        let written = if in_digits { x * size + y } else { x + y };
        let or = if is_price || !and && !k.and && x == 1.0 { Or::Said } else { Or::Nothing };
        Some(Pieces { at, value: x * size + value, written: self.in_one_piece([last, first], written), alone: !is_price, cut: false, or })
    }

    /// The word before this number has a number of its own: room 5, package 8, the 3rd of a month, 7 o'clock.
    fn has_own_number(&self, i: usize) -> bool {
        let Some(p) = i.checked_sub(1).filter(|_| strip(&self.toks[i].gap).is_empty()) else { return false };
        let word = self.word(p);
        let named = |w: &str| self.b.words.own_number.contains(w);
        let when = |p: &Phrases| (1..=i.min(3)).any(|k| p.at(&self.toks, i - k, false).is_some_and(|(_, n)| n == k));
        let b = self.b;
        named(word)
            || arabic_prefixes(word).iter().any(|(_, w)| named(w))
            || b.clock_before.at(&self.toks, p, false).is_some()
            || lists().between.contains(word)
            || [&b.weekday, &b.month, &b.day, &b.prayer, &b.am, &b.pm, &b.night].iter().any(|list| when(list))
    }

    /// "200 and 50 dirhams", "7,000, 200 rupees". Not between two ends.
    fn two_or_one(&self, a: &Fact, b: &Fact, (last, first, end): (usize, usize, usize)) -> Option<Pieces> {
        let digits = |n: usize| self.toks.get(n).filter(|t| first_is_digit(&t.word) && !t.word.starts_with('0')).and_then(|t| Some(read_digits(&t.word)?.0)).filter(|v| is_int(*v));
        // ميتين و50,000: Arabic has a word for two hundred
        let word = || self.look(last).filter(|k| self.lang == "ar" && matches!(k.kind, K::Hundred | K::Hundreds)).map(|k| k.v);
        let x = digits(last).or_else(word).filter(|x| a.kind == "number" && a.value.num() == Some(*x) && a.start == self.toks[last].start as i64)?;
        let y = digits(first)?;
        let times = b.value.num()? / y; // 200 and 50 thousand
        let hundreds = py_mod(x, 100.0) == 0.0;
        // Everybody says "and" inside "two hundred and fifty", only Arabic also inside "two thousand and five hundred".
        let (whole, usual) = if py_mod(x, 1000.0) == 0.0 && y < 1000.0 && times == 1.0 || hundreds && y < 100.0 && (times == 1.0 || x < 1000.0 && times >= 1000.0) {
            (x + y, y < 100.0 || self.lang == "ar")
        } else if hundreds && x < 1000.0 && py_mod(y, 1000.0) == 0.0 && y < 100_000.0 && times == 1.0 {
            (x * 1000.0 + y, y >= 10_000.0) // "500 and 2,000 dirhams" are two prices more often than 502,000
        } else {
            return None;
        };
        let gap = |n: usize| self.toks.get(n).map_or("", |t| strip(&t.gap));
        let and = first == last + 2 && self.look(last + 1).is_some_and(|k| k.kind == K::And);
        let behind = end + if b.coin.is_some() { 2 } else { 1 };
        let between = |n: usize| lists().between.contains(self.word(n));
        if !(and || first == last + 1) || last > 0 && between(last - 1) || between(behind) || between(behind + 1) {
            return None;
        }
        // Urdu has no "and" inside a number.
        let close = and && usual && gap(last + 1).is_empty() && gap(first).is_empty() && (self.lang != "ur" || self.toks[last + 1].latin);
        let ends = || self.ends_part(behind) || gap(first) != "." && (self.b.per.at(&self.toks, behind, false).is_some() || self.b.whole_price.contains(self.word(behind)) || self.b.limits.clause.contains(self.word(behind)));
        let listed = last > 0 && digits(last - 1).is_some() && !gap(last).is_empty();
        let apart = || first == last + 1 && (gap(first).is_empty() || x >= 1000.0 && matches!(gap(first), "," | "،" | ".")) && !listed && ends();
        Some(Pieces {
            at: (a.start, self.toks[first].end as i64),
            value: whole * times,
            written: self.in_one_piece([last, first], whole),
            alone: (b.kind == "amount" || b.coin.is_some()) && (close || apart()),
            cut: false,
            or: Or::Two,
        })
    }

    /// "the price is 500 rails", "92,000 rails off the invoice", and not "the price of 1,200 rails". `first`: the number, `coin`: the word.
    fn beside_a_price(&self, first: usize, coin: usize) -> bool {
        let [before, behind, between] = &self.b.late_price;
        let part = |n: usize| !self.begins_part(n + 1);
        let own = (0..first).rev().take(4).take_while(|n| part(*n)).find(|n| !between.contains(self.word(*n)));
        let next = (coin + 1..self.toks.len()).take(4).take_while(|n| !self.begins_part(*n)).find(|n| !between.contains(self.word(*n)));
        own.is_some_and(|n| before.contains(self.word(n))) || next.is_some_and(|n| behind.contains(self.word(n)))
    }

    /// "32,000 reels" are riyals, "30 reels" are films.
    fn late_money(&self, facts: &mut [Fact]) {
        let (from, words) = &self.b.late_money;
        let round = |v: f64| self.b.late_round.is_some_and(|(from, by)| v >= from && py_mod(v, by) == 0.0);
        for f in facts.iter_mut().filter(|f| f.kind == "number" && f.value.num().is_some_and(|v| v >= *from || round(v))) {
            let Some(n) = self.token_at(f.end - 1).map(|n| n + 1) else { continue };
            // "8,200 real a year", and not "8,200 real people"
            let ends = |then: &HashSet<String>| self.toks.get(n + 1).is_none_or(|t| !strip(&t.gap).is_empty() || then.contains(&t.word));
            let fits = |t: &&Token| strip(&t.gap).is_empty() && self.b.late_money_before.get(&t.word).is_none_or(ends);
            if let Some((t, coin)) = self.toks.get(n).filter(fits).and_then(|t| Some((t, words.get(&t.word)?))) {
                let beside_a_price = self.token_at(f.start).is_some_and(|first| self.beside_a_price(first, n));
                f.coin = Some(LateCoin { unit: coin.clone(), end: t.end as i64, beside_a_price });
                if f.value.num() < Some(*from) {
                    continue; // "500 reels" may be films
                }
                (f.kind, f.unit, f.end, f.late) = ("amount".into(), Some(coin.clone()), t.end as i64, !beside_a_price);
                f.text = slice(&self.chars, f.start as usize, t.end);
            }
        }
    }

    /// "سارے 6,000" is "all 6,000" or six and a half thousand, "ساتھ لاکھ" nearly always سات لاکھ: clear only when the other ear heard
    /// it plainly.
    fn perhaps_another(&self, facts: &mut Vec<Fact>) {
        // فورت is "fourth" and the half of Fortnite: a day only beside its month, and clear only when the other ear wrote it plainly
        let fourth = |f: &Fact| f.kind == "date" && self.words_of(f).any(|k| self.b.perhaps[8].contains(self.word(k)));
        facts.retain(|f| !fourth(f) || f.value.as_str().is_some_and(|v| v.contains('-')));
        facts.iter_mut().filter(|f| fourth(f)).for_each(|f| f.late = true);
        for f in facts.iter_mut().filter(|f| matches!(f.kind.as_str(), "amount" | "number" | "percent" | "duration")) {
            let Some(at) = self.token_at(f.start) else { continue };
            let l = self.lists(at)[0];
            let all = at > 0 && f.value.num() >= Some(100.0) && first_is_digit(self.word(at)) && self.lists(at - 1)[0].part_or_all.contains(self.word(at - 1));
            let held = l.prefix_part.get(self.word(at)).zip(read_digits(self.word(at + 1))).is_some_and(|(part, (d, _))| with_part(d, *part).1);
            f.late |= all || held || l.with_before_scale.contains_key(self.word(at));
            // 56,00 dirhams: fifty six, or 5,600 with its comma in a wrong place
            f.late |= self.words_of(f).any(|k| odd_comma(self.word(k)));
            // ٹو ہنڈرڈ اینڈ ففٹی: a 200 and a 50, or 250
            f.late |= self.words_of(f).any(|k| self.lists(k)[0].english_and.contains(self.word(k)));
            // ٹین منٹس: ten minutes, or ten months
            if f.kind == "duration" && self.words_of(f).any(|k| self.b.perhaps[12].contains(self.word(k))) {
                (f.late, f.alike) = (true, true);
            }
            // ستر and ستتر, 70 and 77, are one word for an engine: two ears wrote 70 for a 77 two times of six
            f.late |= self.lang.starts_with("ur") && self.says_seventy(f);
        }
        self.half_and_past(facts);
        for n in 0..facts.len() {
            let Some(at) = self.token_at(facts[n].start).filter(|at| *at > 0) else { continue };
            if n > 0 && self.day_in_two(&facts[n - 1], &facts[n]) {
                (facts[n - 1].odd, facts[n].odd) = (true, true);
            }
            // کے ساتھ 150, "with 150", is one sound with سات سو پچاس, 750. "With one hundred and fifty" can only be 150
            let month = n > 0 && self.month_in_not(at, &facts[n - 1], &facts[n]);
            if month || self.perhaps_seven(at, &facts[n]) {
                (facts[n].late, facts[n].alike) = (true, true);
            }
            if month || n > 0 && self.has_its_unit(&facts[n - 1], &facts[n]) {
                (facts[n - 1].late, facts[n - 1].alike) = (true, true);
            }
            if self.says_another(at, &facts[n]) {
                facts[n].odd = true;
                // "between 5 and quarter to 7": 5.25, or five and 6:45
                let quarter = |f: &&mut Fact| at > 1 && self.token_at(f.end - 1) == Some(at - 2) && self.b.parts[1].contains(self.word(at - 2));
                facts[..n].iter_mut().rev().take(1).filter(quarter).for_each(|f| f.odd = true);
            } else if self.lost_ten(at) {
                facts[n].odd = true;
                facts[..n].iter_mut().rev().take(1).filter(|f| self.token_at(f.end - 1) == Some(at - 1)).for_each(|f| f.odd = true);
            }
        }
    }

    /// "5 and a half past 6" is five, and 6:30, or five and a half, past six. What was read there stays, and all of it is never clear.
    /// Only word by word: "It is 5 and a half. Past 6 it is 8." is no such place.
    fn half_and_past(&self, facts: &mut [Fact]) {
        let b = self.b;
        let near = |n: usize| self.toks.get(n).is_some_and(|t| strip(&t.gap).is_empty());
        let part = |w: &str| b.parts[..2].iter().any(|p| p.contains(w)) || b.perhaps[9].contains(w);
        let and = |n: usize| self.look(n).is_some_and(|k| k.kind == K::And) || self.lists(n)[0].english_and.contains(self.word(n));
        for h in 0..self.toks.len() {
            let past = b.parts[2].contains(self.word(h + 1)) || b.perhaps[10].contains(self.word(h + 1));
            let glued = self.lang == "ar" && self.word(h).strip_prefix('و').is_some_and(part); // وهاف
            let hour = || self.one_number(h + 2).is_some_and(|v| (1.0..=12.0).contains(&v));
            if !past || !glued && !part(self.word(h)) || !hour() || !near(h + 1) || !near(h + 2) {
                continue;
            }
            // the "and", before the half or in one word with it, and the number right before it
            let first = if glued { Some(h) } else { h.checked_sub(1).and_then(|n| n.checked_sub(usize::from(small_word(self.word(n))))).filter(|n| and(*n)) };
            // "9 am and half past 5": no bare number, and the half is not read into it
            let takes = |n: usize, f: &Fact| f.kind != "time" && self.one_number(n).is_some() || f.end > self.toks[n + 1].start as i64;
            let over = |n: usize, f: &Fact| f.start < self.toks[n].end as i64 && f.end > self.toks[n].start as i64;
            let stands = |n: &usize| (n + 1..=h).all(near) && facts.iter().any(|f| over(*n, f) && takes(*n, f));
            // وهاف باست 6 is read as a six: also alone it is never clear
            let Some(from) = first.and_then(|n| n.checked_sub(1)).filter(stands).or(glued.then_some(h)) else { continue };
            let (from, to) = (self.toks[from].start as i64, self.toks[h + 2].end as i64);
            facts.iter_mut().filter(|f| f.start < to && f.end > from).for_each(|f| f.odd = true);
        }
    }

    /// "8:10 أكتوبر" is the eighteenth, ثمانية عشر, and "6 و20 فبراير" the twenty sixth, or two days: an engine cut one day in two.
    fn day_in_two(&self, a: &Fact, b: &Fact) -> bool {
        if self.lang != "ar" || a.end > b.start {
            return false;
        }
        let between = slice(&self.chars, a.end as usize, b.start as usize);
        let between = strip(&between);
        match (a.kind.as_str(), b.kind.as_str()) {
            ("time", "month") => between.is_empty() && a.value.num().is_some_and(|v| v % 60.0 == 10.0 && (3.0..10.0).contains(&((v / 60.0).floor() % 12.0))),
            ("number" | "date", "date") => {
                let ones = a.value.num().or_else(|| a.value.as_str().and_then(|v| v.parse().ok()));
                let tens = b.value.as_str().and_then(|v| v.split('-').next()).unwrap_or_default();
                between == "و" && ones.is_some_and(|v| v == 1.0 || tens == "20" && is_int(v) && (2.0..10.0).contains(&v)) && matches!(tens, "20" | "30")
            }
            _ => false,
        }
    }

    /// "10 سے 15 منٹس": the first number has no word of its own, so it is as doubtful as the منٹس of the second.
    fn has_its_unit(&self, a: &Fact, b: &Fact) -> bool {
        (a.kind.as_str(), b.kind.as_str()) == ("duration", "duration")
            && a.unit == b.unit
            && self.words_of(b).any(|k| self.b.perhaps[12].contains(self.word(k)))
            && self.words_of(a).all(|k| self.b.duration.at(&self.toks, k, false).is_none())
    }

    /// کے ساتھ 150 and کے ساتھ سو پچاس: a hundred, a thousand or a lakh that nobody counted, behind a word that is "with" or سات, seven.
    fn perhaps_seven(&self, at: usize, f: &Fact) -> bool {
        let digits = || first_is_digit(self.word(at)) && f.value.num().is_some_and(|v| [1e2, 1e3, 1e5, 1e7].iter().any(|by| (v / by).floor() == 1.0));
        matches!(f.kind.as_str(), "amount" | "number" | "percent" | "duration")
            && self.b.words.with_before_scale.contains_key(self.word(at - 1)) // also "saath" in an Urdu line
            && strip(&self.toks[at].gap).is_empty()
            && (digits() || self.look(at).is_some_and(|k| k.kind == K::Hundred))
    }

    /// قبل 12 ما يطلع, "before 12 it does not go up", or قبل 12 مايو يطلع, "before 12 May it goes up": one sound for an engine. `at` is the
    /// "not", `day` the number right before it. An hour that says so (الساعة 5) has no month.
    fn month_in_not(&self, at: usize, day: &Fact, not: &Fact) -> bool {
        let near = |n: usize| self.toks.get(n).is_some_and(|t| strip(&t.gap).is_empty());
        let v = match day.kind.as_str() {
            "number" => day.value.num(),
            "date" => day.value.as_str().and_then(|v| v.parse().ok()), // the day alone
            "time" if self.token_at(day.start) == Some(at - 1) => day.value.num().map(|v| v / 60.0),
            _ => None,
        };
        not.kind == "not"
            && self.lang == "ar"
            && self.b.perhaps[11].contains(self.word(at))
            && self.word(at + 1).starts_with('ي')
            && near(at)
            && near(at + 1)
            && self.token_at(day.end - 1) == Some(at - 1)
            && v.is_some_and(|v| is_int(v) && (1.0..=31.0).contains(&v))
    }

    /// The words of a fact.
    fn words_of(&self, f: &Fact) -> impl Iterator<Item = usize> + use<'_> {
        let end = f.end;
        (self.token_at(f.start).unwrap_or(self.toks.len())..self.toks.len()).take_while(move |k| self.toks[*k].end as i64 <= end)
    }

    /// ستر is said there, also inside a number: 70, 270, 70,000, 1,70,000 and 1.70 لاکھ. In words only where it is this word and no سیونٹی.
    fn says_seventy(&self, f: &Fact) -> bool {
        let inside = |v: f64| [1.0, 1e3, 1e5, 1e7].iter().any(|by| (v / by).floor() % 100.0 == 70.0);
        self.words_of(f).any(|k| self.b.perhaps[2].contains(self.word(k)) || first_is_digit(self.word(k)) && f.value.num().is_some_and(inside))
    }

    /// The word in front makes another value of it, and an ear writes both in the same way. کے ساتھ لاکھ is "with a lakh" or سات لاکھ, seven.
    /// کوارٹر ٹو 6 is "quarter to six" or "quarter two" and a six. "After tomorrow" is the day after tomorrow or any later one.
    fn says_another(&self, at: usize, f: &Fact) -> bool {
        let before = self.word(at - 1);
        let counts = matches!(f.kind.as_str(), "amount" | "number" | "percent" | "duration");
        let with = counts && self.b.words.with_before_scale.contains_key(before) && self.look(at).is_some_and(|k| k.kind == K::Scale);
        let hour = || f.value.num().is_some_and(|v| is_int(v) && (1.0..=12.0).contains(&v));
        let to = || at > 1 && self.b.perhaps[0].contains(before) && self.b.parts[1].contains(self.word(at - 2)) && hour();
        let after = || f.kind == "day" && f.value.as_str() == Some("tomorrow") && self.b.perhaps[1].contains(before);
        with || counts && to() || after()
    }

    /// "8-10 أكتوبر", "8، 10": ثمانية عشر, eighteen, is said as an eight and a ten. Not in a row of numbers.
    fn lost_ten(&self, at: usize) -> bool {
        let gap = |n: usize| matches!(strip(&self.toks[n].gap), "" | "-" | "–" | "," | "،");
        let row = at > 1 && self.one_number(at - 2).is_some() && strip(&self.toks[at - 1].gap).contains([',', '،']);
        self.lang == "ar" && !row && gap(at) && self.one_number(at) == Some(10.0) && self.one_number(at - 1).is_some_and(|v| (3.0..10.0).contains(&v))
    }

    /// "6-6,000 dollars" is sixty-six thousand, "six to three chairs" sixty-three, and so is "60 3 chairs": an engine wrote one
    /// number as a range that nobody says. Not behind "from" or "between", and only before money or something counted.
    fn odd_ranges(&self, facts: &mut [Fact]) {
        let counts = |f: &Fact| matches!(f.kind.as_str(), "number" | "amount" | "percent" | "duration");
        for n in 1..facts.len() {
            let (left, right) = facts.split_at_mut(n);
            let (a, b) = (&mut left[n - 1], &mut right[0]);
            let (Some(x), Some(y)) = (a.value.num().filter(|v| is_int(*v) && *v >= 2.0), b.value.num().filter(|v| is_int(*v) && *v >= 1.0)) else { continue };
            let (Some(last), Some(first), Some(begin), Some(end)) = (self.token_at(a.end - 1), self.token_at(b.start), self.token_at(a.start), self.token_at(b.end - 1)) else { continue };
            if !counts(a) || !counts(b) || self.look(last).is_none() || (b.kind == "number" && !self.thing_after(end)) {
                continue;
            }
            let gap = |n: usize| self.toks.get(n).map_or("", |t| strip(&t.gap));
            let to = first == last + 2 && self.word(last + 1) == "to" && self.lang != "ur-Latn" && gap(last + 1).is_empty() && gap(first).is_empty();
            let (hyphen, space) = (first == last + 1 && matches!(gap(first), "-" | "–"), first == last + 1 && gap(first).is_empty());
            let tens = (20.0..=90.0).contains(&x) && py_mod(x, 10.0) == 0.0 && y / b.size.unwrap_or(1.0) < 10.0;
            let from = (1..=2).any(|k| begin >= k && self.b.range_from.contains(self.word(begin - k)));
            if !from && ((to || hyphen) && (y <= x || y >= 100.0 * x) || (hyphen || space) && tens) {
                (a.odd, b.odd) = (true, true);
            }
        }
    }

    /// واحد ثلاثين ألف: nobody says ones and tens without their "and". It is 31,000 with a lost و, or "one: 30,000". Not behind
    /// كل واحد, "each one", which is a fact of its own. And قیمت one fifty rupees is 150 in English, no 50.
    fn lost_and(&self, facts: &mut [Fact]) {
        let english = |n: usize| self.b.en.value.get(self.word(n)).copied().filter(|_| self.toks[n].latin);
        let hundreds = |at: usize, f: &Fact| {
            let digits = || self.one_number(at - 1).filter(|_| first_is_digit(self.word(at - 1)));
            let (Some(a), Some(b)) = (english(at - 1).or_else(digits), english(at)) else { return false };
            // "five ten minutes" and "ten fifteen rupees" are ranges, "twelve fifty" and "eleven twenty" none
            let counted = matches!(f.kind.as_str(), "duration" | "percent") || self.token_at(f.end - 1).is_some_and(|n| self.thing_after(n));
            let range = one_breath::is_usual_range(a, b) && (counted || a >= 10.0 && py_mod(a, 5.0) == 0.0);
            (10.0..=90.0).contains(&b) && (1.0..=19.0).contains(&a) && !range
        };
        let number = |n: usize, low: f64, high: f64| self.look(n).is_some_and(|k| k.kind == K::Value && !k.and && !k.own && is_int(k.v) && (low..=high).contains(&k.v));
        for n in 0..facts.len() {
            let Some(at) = self.token_at(facts[n].start).filter(|at| *at > 0) else { continue };
            let gap = strip(&self.toks[at].gap);
            if !gap.is_empty() && (gap != "-" || english(at).is_none()) {
                continue;
            }
            let before = n.checked_sub(1).filter(|p| self.token_at(facts[*p].end - 1) == Some(at - 1));
            let counted = matches!(facts[n].kind.as_str(), "amount" | "percent" | "number" | "duration");
            let two = match self.lang {
                "ar" => gap.is_empty() && number(at, 20.0, 90.0) && number(at - 1, 1.0, 9.0) || hundreds(at, &facts[n]),
                "ur" | "ur-Latn" => hundreds(at, &facts[n]),
                _ => false,
            };
            if counted && two && before.is_none_or(|p| facts[p].kind != "per") {
                facts[n].odd = true;
                before.into_iter().for_each(|p| facts[p].odd = true);
                // أربعة آلاف خمسة خمسين: the thousand in front of them too
                let thousand = before.and_then(|p| p.checked_sub(1)).filter(|p| at > 1 && facts[*p].kind == "number" && facts[*p].value.num() >= Some(1000.0));
                thousand.filter(|p| self.token_at(facts[*p].end - 1) == Some(at - 2) && strip(&self.toks[at - 1].gap).is_empty()).into_iter().for_each(|p| facts[p].odd = true);
            }
        }
    }

    /// The words that mix digits and letters as nobody writes them, by their characters.
    fn broken_words(&self) -> Vec<(usize, usize)> {
        let t = &self.toks;
        let whole = |i: usize| {
            let from = (0..i).rev().take_while(|n| t[n + 1].gap.is_empty()).last().unwrap_or(i);
            let to = (i..t.len()).take_while(|n| *n == i || t[*n].gap.is_empty()).last().unwrap_or(i);
            (t[from].start, t[to].end)
        };
        (1..t.len()).filter(|i| self.is_broken(*i)).map(whole).collect()
    }

    /// Digits and letters meet at word `i`: "3hirtwo", 3اث, ٦ت. "3rd", "5kg", "A15", و50 and "15days" are fine.
    fn is_broken(&self, i: usize) -> bool {
        let (left, right) = (&self.toks[i - 1], &self.toks[i]);
        let (before, after) = (first_is_digit(&right.word), first_is_digit(&left.word));
        let (letters, n) = if after { (right, i) } else { (left, i - 1) };
        if !right.gap.is_empty() || before == after || !letters.word.chars().next().is_some_and(is_alpha) || self.b.with_digits[usize::from(after)].contains(&letters.word) {
            return false;
        }
        let len = letters.word.chars().count();
        let clock = || self.b.clock_after.at(&self.toks, n, false).is_some() || self.part_of_day(n).is_some();
        if self.look(n).is_some() || self.known(n) || clock() || (after && self.thing_after(i - 1)) {
            return false;
        }
        if letters.latin {
            return after && len > 1 && !letters.text.chars().any(char::is_uppercase); // A15, 3D, 5GB
        }
        // 3لاثة: the rest of a number word
        let rest = || self.b.words.value.keys().any(|w| w.char_indices().nth(1).is_some_and(|(at, _)| w[at..] == letters.word));
        if before { (2..=3).contains(&len) } else { len <= 3 || rest() }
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
        if self.is_sure(i) {
            return None;
        }
        let hit = self.b.words.skip.at(&self.toks, i, false).or_else(|| self.b.en.skip.at(&self.toks, i, false))?;
        if self.b.event.at(&self.toks, i, false).is_some_and(|(_, n)| n > hit.1) {
            return None; // الربع are the guys, الربع الثالث is the third quarter
        }
        Some((None, i + hit.1))
    }

    /// 500 a month and 500 a year are not the same price.
    fn how_often(&self, i: usize, out: &[Fact]) -> Got {
        self.per_word(i, out).or_else(|| self.per_after_amount(i, out))
    }

    /// ألفين ريال في الشهر, بیس ہزار روپے مہینہ: only right after an amount, and not before "next", "in" or a number. 5000 لليوم 25 is for the 25th, or a
    /// price a day: it asks.
    fn per_after_amount(&self, i: usize, out: &[Fact]) -> Got {
        let last = out.last()?;
        let near = self.toks[i].start as i64 - last.end <= 2 && strip(&self.toks[i].gap).is_empty();
        if !near || !matches!(last.kind.as_str(), "amount" | "number" | "percent") {
            return None;
        }
        // پانچ ہزار روپے روز, روز کے, روز کا: a price for each day. پیر کے روز, on Monday, does not stand right behind a price; روز بروز is "day by day",
        // روز مرہ "everyday", روز اول "the first day" and روز جمعہ "on Friday". Without a coin 10 روز are ten days, and 5000 روز may be both: it asks
        let coin = last.kind != "number";
        let daily = self.lang.starts_with("ur")
            && matches!(self.word(i), "روز" | "roz")
            && !matches!(self.word(i + 1), "بروز" | "مره" | "اول" | "baroz" | "marra" | "awwal" | "awal")
            && self.b.weekday.at(&self.toks, i + 1, false).is_none()
            && (coin || last.value.num().is_some_and(|v| v >= 1000.0));
        let (per, n) = if daily { ("day".to_string(), 1) } else { self.b.per_after_amount.at(&self.toks, i, false).map(|(per, n)| (per.name(), n))? };
        let next = i + n;
        let not = self.b.per_not_before.contains(self.word(next)) && !(daily && matches!(self.word(next), "كي" | "كا" | "ke" | "ka" | "kay"));
        let counted = self.number(next).is_some();
        if not || counted && !(self.word(i) == "لليوم" && self.is_day_of_month(next, out, false)) {
            return None;
        }
        let mut f = Fact::new("per", per, None);
        (f.maybe, f.odd) = (true, counted || daily && !coin);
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
        let before_money = || {
            // في اليوم خمسة آلاف ريال, في اليوم الواحد خمسة آلاف ريال: the price for each day stands right behind it, or نوصل في اليوم 50 ريال, the
            // price for what is done within the day. So it asks where no price stands before it
            if let Some(n) = self.arabic_day_before(i) {
                return self.number(i + n).is_some_and(|m| self.b.currency.at(&self.toks, m.next, false).is_some()).then(|| ("day".to_string(), n));
            }
            // دن کے پانچ ہزار روپے, ہفتے کے صرف دس ہزار روپے
            let (per, n) = self.b.per_before_money.at(&self.toks, i, false)?;
            let money = |k: usize| self.number(k).is_some_and(|m| self.b.currency.at(&self.toks, m.next, false).is_some());
            (money(i + n) || (self.look(i + n).is_none() && money(i + n + 1))).then(|| (per.name(), n))
        };
        let (per, n) = self.b.per.at(&self.toks, i, false).map(|(per, n)| (per.name(), n)).or_else(before_money)?;
        let behind_price = out.last().is_some_and(|l| matches!(l.kind.as_str(), "amount" | "number" | "percent") && self.toks[i].start as i64 - l.end <= 1);
        let money = |k: usize| self.number(k).is_some_and(|m| self.b.currency.at(&self.toks, m.next, false).is_some());
        // ڈیلے is "delay", and only beside a price perhaps "daily": 5 ڈیلے ہوئے are five delays. Clear only when the other ear says "daily".
        // Without a price it is a weak word of its own: only a "daily" of the other ear makes a question of it
        let delay = self.b.delay.contains(&self.toks[i].text);
        let no_price = delay && !behind_price && !money(i + n);
        if small_word(&self.toks[i].word) && !behind_price {
            return None;
        }
        // مہینے کے: not in "by the end of this month"
        // ٹیوشن والے گھنٹے کے 26,000 ریال: "the tutors", each hour, or "of the last hour" (پچھلے والے): the other ear has to say it plainly
        let people = || i > 1 && self.b.perhaps[6].contains(self.word(i - 1)) && !self.b.perhaps[5].contains(self.word(i - 2)) && money(i + n);
        let behind_wale = i > 0 && n > 1 && self.lang.starts_with("ur") && self.b.per_not[0].contains(self.word(i - 1));
        if n > 1 && self.b.per_not[1].contains(self.word(i + n)) && self.lang.starts_with("ur") || behind_wale && !people() {
            return None;
        }
        let mut f = Fact::new("per", if no_price { "delay".to_string() } else { per }, None);
        (f.late, f.weak) = (delay || behind_wale, no_price);
        f.odd = !behind_price && self.arabic_day_before(i).is_some();
        Some((Some(f), i + n))
    }

    fn no_word(&self, i: usize) -> Got {
        if let Some(found) = self.takes_out(i) {
            return Some(found);
        }
        // "no one"; ولا ريال زيادة, "not one riyal more", and درهم ولا ريال is "a dirham or a riyal"
        let [nobody, first] = &self.b.nobody;
        let nobody = nobody.at(&self.toks, i, false).map(|(_, n)| n);
        if let Some(n) = nobody.or_else(|| first.at(&self.toks, i, false).filter(|_| self.begins_part(i)).map(|_| 1)) {
            return Some((Some(Fact::new("not", "not", None)), i + n));
        }
        if let Some(found) = self.nor(i) {
            return Some(found);
        }
        if let Some((_, n)) = self.b.not_skip.at(&self.toks, i, false).filter(|(_, n)| *n != 2 || !self.is_name_before_not(i, i + 2)) {
            // ہے نہ is "isn't it", and in یہ نہ 550 کا ہے نہ 73,000 کا it is "nor"
            let nor = n == 2 && self.lang.starts_with("ur") && self.b.perhaps[4].contains(self.word(i + 1)) && self.number(i + 2).is_some() && !self.whole().question;
            return if nor { None } else { Some((None, i + n)) };
        }
        if let Some(n) = self.whatever(i) {
            return Some((None, i + n));
        }
        if self.is_change(i) {
            return None;
        }
        let w = &self.toks[i].word;
        if self.lang == "ar" && self.perhaps_not(i) {
            return Some((Some(self.maybe_a_not()), i + 1));
        }
        // الساعة 5 م موافق is "at 5 pm, agreed"
        let before = || self.b.not_before.at(&self.toks, i, false).is_some() && (w.chars().count() > 1 || self.used.get() != i);
        if self.b.not.contains(w) || self.not_inside(i, w) || (self.b.not_rough.contains(w) && !holds_hamza(&self.toks[i])) || before() {
            let mut f = Fact::new("not", "not", None);
            f.reply = self.is_reply(i);
            f.soft = !f.reply && self.maybe_no_partner(i);
            // أكثر ما تتحمل, "the most it can carry", or "more it cannot"; غير للحجز, "change the booking", or "not for the booking"
            let most = self.lang == "ar" && w == "ما" && i > 0 && strip(&self.toks[i].gap).is_empty() && self.b.perhaps[3].contains(self.word(i - 1));
            // یہ 89,000 کا ہے، نہ 7,300 کا: "nor" alone, so the first one is lost, "it is neither"
            let nor = |n: usize| self.b.perhaps[4].contains(self.word(n));
            let lone = self.lang.starts_with("ur") && i > 0 && nor(i) && self.number(i + 1).is_some() && !(0..i).any(nor);
            // العيال مشغالين, "busy", or مش شغالين, "do not work"
            let busy = self.lang == "ar" && w.strip_prefix('م').is_some_and(|w| self.b.perhaps[7].contains(w));
            f.late = busy;
            f.odd = most || lone || self.lang == "ar" && w == "غير" && self.begins_part(i) && self.is_change_for(i + 1);
            return Some((Some(f), i + 1));
        }
        if self.lang == "ar" {
            let mut cs = w.chars();
            if let Some(c0) = cs.next()
                && (c0 == 'و' || c0 == 'ف')
                && (self.b.not.contains(cs.as_str()) || self.not_inside(i, cs.as_str()))
                && w != "ولا"
                && w != "ومن"
            {
                return Some((Some(Fact::new("not", "not", None)), i + 1));
            }
        }
        None
    }

    /// وكل ما كلمته, "and whenever I called": a phrase that ends in ما and is no "not", behind an "and".
    fn whatever(&self, i: usize) -> Option<usize> {
        let first = self.word(i).strip_prefix(['و', 'ف']).filter(|w| self.lang == "ar" && w.chars().count() > 1)?;
        let alone = [Token { word: first.to_string(), ..self.toks[i].clone() }, self.toks.get(i + 1)?.clone()];
        (alone[1].word == "ما" && self.b.not_skip.at(&alone, 0, false).is_some_and(|(_, n)| n == 2)).then_some(2)
    }

    /// Words that are a "not" or none: clear only when the other ear has a plain one, and the other language need not have it.
    fn maybe_a_not(&self) -> Fact {
        let mut f = Fact::new("not", "not", None);
        (f.soft, f.late) = (true, true);
        f
    }

    /// Words that may be a "not", as their neighbours show. ماشي خصم عندنا, "there is no discount with us", or "okay, a discount"; ماشي، الخصم
    /// عندنا is only "okay". أقل ممكن is "less is possible", or أقل مب ممكن with its "not" lost in the م behind it.
    fn perhaps_not(&self, i: usize) -> bool {
        let plain = |n: usize| !self.ends_part(n) && self.look(n).is_none() && !self.known(n) && !self.toks[n].latin;
        if self.word(i) == "ماشي" && self.begins_part(i) && plain(i + 1) && !self.word(i + 1).starts_with("ال") && plain(i + 2) && self.word(i + 2).starts_with("عند") {
            return true;
        }
        // الـ item موب available, in English letters: "move available", where the part of the line ends
        let last = || !self.ends_part(i + 1) && self.toks[i + 1].latin && self.ends_part(i + 2);
        if i > 0 && self.toks[i].latin && self.b.not_in_latin.contains(self.word(i)) && self.toks[i - 1].latin && last() {
            return true;
        }
        let from = if i > 1 && self.word(i - 1) == "من" { i.checked_sub(2) } else { i.checked_sub(1) };
        let less = from.is_some_and(|n| self.b.perhaps[3].contains(self.word(n)) && (n + 1..=i).all(|k| strip(&self.toks[k].gap).is_empty()));
        self.word(i) == "ممكن" && less && self.ends_part(i + 1) && !self.whole().question
    }

    /// للحجز, "for the booking", behind غير.
    fn is_change_for(&self, i: usize) -> bool {
        self.word(i).strip_prefix("لل").is_some_and(|w| self.b.change_what.contains(&format!("ال{w}")))
    }

    /// فیصد پارٹنر کا, "percent is the partner's": a part of the line begins with it, so its number is lost. Never clear.
    fn lost_percent(&self, i: usize) -> Got {
        let (_, n) = self.b.percent.at(&self.toks, i, false)?;
        let number = |k: usize| first_is_digit(self.word(k)) || self.look(k).is_some();
        let lost = i > 0 && self.lang.starts_with("ur") && self.begins_part(i) && !number(i - 1) && !self.ends_part(i + n) && !number(i + n) && !self.whole().question;
        lost.then(|| self.unread(self.toks[i].start as i64, i + n))
    }

    /// "5,0600 riyals": no number has its commas there, so nobody can say which one it is. Never clear.
    fn wrong_groups(&self, i: usize) -> Got {
        let w = self.word(i);
        let wrong = first_is_digit(w) && w.contains([',', '٬', '،']) && !w.contains([':', '/']) && read_digits(w).is_none();
        wrong.then(|| self.unread(self.toks[i].start as i64, i + 1))
    }

    /// ولا is "and not", "no" or "or", and all are written the same: كود الباب 03791 ولا تعطيه أحد is "do not give it to anyone", ولا أقبل أقل
    /// "I do not accept less". So it is never clear. It is no "not" where it can only be "or": between two that are alike (اليوم ولا بكرة,
    /// الأول ولا الثاني) and in a question, and none of its own in ما ندفع ولا ريال, "we do not pay even a riyal". But a question mark behind ولا محل يعطيك هالسعر, "no shop gives you this price", tells nothing:
    /// one ear writes it and the other does not.
    /// Between two ears none of this counts, see [`every_nor`].
    fn nor(&self, i: usize) -> Got {
        if self.lang != "ar" || self.word(i) != "ولا" || self.ends_part(i + 1) {
            return None;
        }
        let begins = self.begins_part(i);
        let fact = |n: usize| self.look(n).is_some() || self.known(n);
        let alike = || self.word(i - 1) == self.word(i + 1) || [i - 1, i + 1].iter().all(|n| self.word(*n).starts_with("ال")) || fact(i - 1) && fact(i + 1);
        let verb = |n: usize| !self.ends_part(n) && !self.toks[n].latin && self.word(n).starts_with(['ت', 'ي', 'ن']) && self.b.takes_a_not(self.word(n));
        let no_shop = || begins && !fact(i + 1) && verb(i + 2);
        let said = |k: usize| self.b.not.contains(self.word(k)) || self.not_inside(k, self.word(k));
        let even = || self.b.nobody[1].at(&self.toks, i, false).is_some() && (0..i).rev().take_while(|k| !self.begins_part(k + 1)).any(said);
        // "…, do not give it to anyone. All right?": the question mark is that of another part
        let end = (i + 1..self.toks.len()).find(|k| self.begins_part(*k));
        let asked = end.map_or(self.whole().question, |k| self.toks[k].gap.contains(['?', '؟']));
        let is_not = if asked { no_shop() } else { begins || !alike() && !even() };
        is_not.then(|| (Some(self.maybe_a_not()), i + 1))
    }

    /// غيّر الموعد, "change the day", and no "not": with its double letter, or as what somebody asks for. See `change_it` in the lists.
    fn is_change(&self, i: usize) -> bool {
        let (t, b) = (&self.toks, self.b);
        if self.lang != "ar" || !matches!(t[i].word.as_str(), "غير" | "وغير" | "فغير") {
            return false;
        }
        if has_double_letter(&t[i]) {
            // an engine may write one that nobody said: غيّر متأكد is "not sure"
            let what = if !self.ends_part(i + 1) && b.change_for.contains(&t[i + 1].word) { i + 2 } else { i + 1 };
            return !self.ends_part(what) && b.change_what.contains(&t[what].word);
        }
        let please = |n: usize| b.change_please.at(t, n, false).map(|(_, m)| n + m);
        let end = (i + 1..t.len()).find(|n| self.begins_part(*n)).unwrap_or(t.len());
        // غير لي الحجز, "change my booking": nobody begins with "not for me the booking"
        if self.begins_part(i) && i + 2 < end && b.change_for.contains(&t[i + 1].word) && b.change_what.contains(&t[i + 2].word) {
            return true;
        }
        if i + 1 >= end || !b.change_what.contains(&t[i + 1].word) {
            return false;
        }
        let asked = (i.saturating_sub(3)..i).any(|n| self.begins_part(n) && please(n) == Some(i));
        let to = || (i + 2..end.min(i + 4)).any(|n| b.change_to.contains(&t[n].word));
        asked || self.begins_part(i) && (to() || (i + 2..end).any(|n| please(n).is_some_and(|m| m <= end)))
    }

    /// "Everything except the delivery", كل شي إلا التوصيل. Behind another "not" it is "only" (ما عندي إلا ألف), and as the first
    /// word of a line إلا is "by the way".
    fn takes_out(&self, i: usize) -> Got {
        let at = |k: usize| self.b.except[k].at(&self.toks, i, false).map(|(_, n)| n);
        if let Some(n) = at(2) {
            return Some((None, i + n));
        }
        let (n, soft) = at(0).map(|n| (n, false)).or_else(|| at(1).map(|n| (n, true)))?;
        let begins = |k: &usize| *k == 0 || self.toks[*k].gap.contains(['.', '!', '?', '؟', '۔', '\n']);
        let from = (0..=i).rev().find(begins).unwrap_or(0);
        let not = (from..i).any(|k| self.b.not.contains(self.word(k)) || self.not_inside(k, self.word(k)));
        if not || (i == 0 && self.lang == "ar" && n == 1) {
            return Some((None, i + n));
        }
        let mut f = Fact::new("not", "not", None);
        (f.soft, f.except) = (soft, true);
        Some((Some(f), i + n))
    }

    /// ماندفع, ماقدرنا, لاتسلم, نہیںہے; not in كل ماندفع, "whatever we pay".
    fn not_inside(&self, i: usize, w: &str) -> bool {
        let found = !holds_hamza(&self.toks[i]) && (self.b.not_joined.contains(w) || self.b.not_in_verb.holds(w));
        found && !(w.starts_with("ما") && i > 0 && self.b.not_in_verb.not_after.contains(self.word(i - 1)) && !self.is_name_before_not(i - 1, i))
    }

    /// علي ما بيجي, "Ali is not coming": with a ي it is the name. على ما يبدو is "as it seems", and Egypt writes that with a ي too.
    fn is_name_before_not(&self, i: usize, verb: usize) -> bool {
        let [names, as_it_seems] = &self.b.name_before_not;
        let verb = || self.toks.get(verb).map(|t| t.word.strip_prefix("ما").filter(|w| !w.is_empty()).unwrap_or(&t.word));
        names.contains(&self.toks[i].text) && verb().is_some_and(|v| !as_it_seems.contains(v) && self.b.takes_a_not(v))
    }

    /// "No, we can deliver", "لا، ما نقدر", "لا ما نقدر": a no that answers, not the "not" of the sentence.
    fn is_reply(&self, i: usize) -> bool {
        if !self.b.reply_no.contains(self.word(i)) {
            return false;
        }
        // ہفتے نہیں، اتوار کو: not on Saturday
        if i > 0 && self.used.get() == i && strip(&self.toks[i].gap).is_empty() && !self.b.not.contains(self.word(i - 1)) {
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
        let [polite, alone] = &self.b.polite_not;
        let covers = |p: &Phrases, k: usize| p.at(t, k, false).map(|(_, n)| k + n).filter(|end| *end > i);
        if (i.saturating_sub(4)..=i).any(|k| covers(polite, k).is_some() || (self.begins_part(k) && covers(alone, k).is_some_and(|end| self.ends_part(end)))) {
            return true;
        }
        let whole = self.whole();
        if whole.question && (i + 3 >= t.len() || (w == "ما" && (i == 0 || mark(&t[i])))) {
            return true;
        }
        if whole.first_until.is_some_and(|n| n < i) || self.only_behind(i) {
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

    /// ما عندي اليوم إلا ألف, "I only have a thousand": the إلا or غير of this "not", with no mark and no number between. In
    /// ما ندفع أكثر من 500 وهذا غير مقبول there are two "nots".
    fn only_behind(&self, i: usize) -> bool {
        let free = |k: &usize| !self.toks[*k].gap.contains([',', '،', '.', '!', '?', '؟', ';', '؛', ':', '۔', '\n']) && self.look(k - 1).is_none();
        (i + 1..self.toks.len().min(i + 7)).take_while(free).any(|k| self.b.only.contains(self.word(k)))
    }

    /// Arabic hides a number in the word ending: أسبوعين = two weeks, ريالين = two riyals.
    fn dual_word(&self, i: usize) -> Got {
        if !matches!(self.lang, "ar" | "en") {
            return None;
        }
        for (table, kind) in [(&self.b.duration_dual, "duration"), (&self.b.currency_dual, "amount")] {
            if let Some((hit, n)) = table.at(&self.toks, i, self.lang == "ar") {
                let Pv::Pair(unit, mut value) = hit else { continue };
                let mut nxt = i + n;
                // في الأسبوع واحد وعشرين ألف is 21,000 in the week, and no "one week"
                let tens = |k: Look| k.and && k.kind == K::Value && (20.0..=90.0).contains(&k.v);
                if n > 1 && self.one_number(nxt - 1) == Some(1.0) && strip(self.toks.get(nxt).map_or("", |t| t.gap.as_str())).is_empty() && self.look(nxt).is_some_and(tens) {
                    continue;
                }
                if let Some(extra) = self.and_a_part(nxt) {
                    value += extra;
                    nxt += 1;
                }
                return Some((Some(Fact::new(kind, value, Some(&unit))), nxt));
            }
        }
        None
    }

    /// What stands behind an hour with a name: الساعة السابعة والنصف, إلا ربعا, وعشر دقائق. The time in hours and the next token.
    fn hour_and_minutes(&self, hour: f64, j: usize) -> (f64, usize) {
        let minute_word = |j: usize| self.b.duration.at(&self.toks, j, false).filter(|(u, _)| u.name() == "minute").map_or(j, |(_, m)| j + m);
        let (sign, k) = match self.look(j) {
            Some(k) if k.kind == K::Less => (-1.0, j + 1),
            Some(k) if k.kind == K::And => (1.0, j + 1),
            Some(k) if k.and => (1.0, j),
            _ => return (hour, j),
        };
        match self.look(k) {
            Some(part) if part.kind == K::Part => (hour + sign * part.v, k + 1),
            // من السابعة إلا 10: "to ten", or ten minutes less. Only a third is as sure as a quarter
            Some(_) if sign < 0.0 => if self.b.clock_third.contains(self.word(k)) { (hour - 1.0 / 3.0, k + 1) } else { (hour, j) },
            Some(m) if matches!(m.kind, K::Value | K::Digits) => match self.number(k).filter(|m| is_int(m.value) && m.value < 60.0) {
                Some(m) => (hour + sign * m.value / 60.0, minute_word(m.next)),
                None => (hour, j),
            },
            _ => (hour, j),
        }
    }

    /// وتلت, وثلث: and a third of the hour. The next word.
    fn and_a_third(&self, j: usize) -> Option<usize> {
        let word = self.word(j);
        let third = |w: &str| self.b.clock_third.contains(w);
        if self.lang != "ar" || !self.toks.get(j).is_some_and(|t| strip(&t.gap).is_empty()) {
            return None;
        }
        if word.strip_prefix('و').is_some_and(third) {
            return Some(j + 1);
        }
        (word == "و" && third(self.word(j + 1))).then_some(j + 2)
    }

    /// الساعة ثلاث ونص, الساعة السابعة, half past three, quarter to five.
    fn clock_words(&self, i: usize, out: &[Fact]) -> Got {
        let t = &self.toks;
        if let Some((hit, n)) = self.b.clock_named.at(t, i, false)
            && let Pv::Pair(half, minutes) = hit
        {
            return Some((Some(Fact::new("time", minutes, Some(&half))), i + n)); // midnight, noon
        }
        let said = self.b.clock_before.at(t, i, false).map_or(0, |(_, n)| n);
        // المرحلة الثانية مساء: the second phase
        let after_noun = said == 0 && i > 0 && strip(&t[i].gap).is_empty() && self.word(i - 1).starts_with("ال") && self.word(i - 1).ends_with('ه');
        if let Some((hit, n)) = self.b.clock_hours.at(t, i + said, false).or_else(|| self.b.clock_hours.at(t, i + said, true))
            && let Pv::Pair(_, hour) = hit
            && !after_noun
        {
            let (hours, next) = self.hour_and_minutes(hour, i + said + n);
            // قبل السابعة, بعد الثامنة والنصف; "the first" and "the second" are more often something else
            let plain = || (hour > 2.0 || hours != hour) && self.before_hour(i, hour, out).is_some_and(|sure| self.hour_ends(next, sure));
            if said > 0 || self.part_of_day(next).is_some() || plain() {
                return Some(self.time_fact(hours, next, i));
            }
            // نلتقي الوحدة ونص, الموعد السابعة إلا ربع, السابعة إلا خمس: an hour, or "the seventh" of something. Not الوحدة ونص المبلغ
            let at = i + said + n;
            let less = || self.look(at).is_some_and(|k| k.kind == K::Less) && self.look(at + 1).is_some_and(|k| matches!(k.kind, K::Part | K::Value | K::Digits));
            let part = self.and_a_part(at).is_some() || less();
            if part && !self.owns_the_part(next) && !(strip(t.get(next).map_or("", |t| t.gap.as_str())).is_empty() && self.look(next).is_none() && self.word(next).starts_with("ال")) {
                return Some(never_clear(self.time_fact(hours, next, i), true));
            }
        }
        if self.b.clock_before.at(t, i, false).is_some()
            && !self.is_rate(i)
            && let Some(n) = self.number(i + 1)
        {
            let minute_word = |j: usize| self.b.duration.at(t, j, false).filter(|(u, _)| u.name() == "minute").map(|(_, m)| j + m);
            let (hour, minutes) = (py_mod(n.value, 10.0), n.value - py_mod(n.value, 10.0));
            if n.next == i + 3 && hour > 0.0 && (20.0..60.0).contains(&minutes) && (n.value > 24.0 || minute_word(n.next).is_some()) {
                // الساعة خمس وعشرين دقيقة = 5:20
                return Some(self.time_fact(hour + minutes / 60.0, minute_word(n.next).unwrap_or(n.next), i));
            }
            if let Some(next) = self.and_a_third(n.next).filter(|_| is_int(n.value) && (1.0..=12.0).contains(&n.value)) {
                return Some(self.time_fact(n.value + 1.0 / 3.0, next, i)); // الساعة حداشر وتلت
            }
            if let Some(hours) = self.hour_with_dot(i + 1).filter(|_| n.next == i + 2) {
                return Some(self.time_fact(hours, n.next, i)); // الساعة 5.30
            }
            if (0.0..=24.0).contains(&n.value) {
                // الساعة خمس وعشر = 5:10, ثلاث ونص وخمس = 3:35
                let more = self.look(n.next).filter(|k| k.and && matches!(k.kind, K::Value)).and_then(|_| self.number(n.next)).filter(|m| is_int(m.value) && m.value < 60.0);
                let (hours, next) = more.map_or((n.value, n.next), |m| (n.value + m.value / 60.0, m.next));
                return Some(self.time_fact(hours, minute_word(next).unwrap_or(next), i));
            }
        }
        if let Some((part, plain)) = self.part_of_hour(i)
            && let Some(n) = self.number(i + 2)
            && (1.0..=12.0).contains(&n.value)
            && (t[i].latin && plain || !self.has_unit_after(n.next) && !self.thing_after(n.next - 1))
            && (plain || self.is_hour_alone(i + 1, n.next))
        {
            return Some(never_clear(self.time_fact(n.value + part, n.next, i), !plain));
        }
        // "half eight" is 8:30 in Britain; not "a half eight", "one and a half eight", "half eight hundred"
        if t[i].word == "half"
            && !i.checked_sub(1).is_some_and(|p| matches!(self.word(p), "a" | "and" | "the" | "first" | "second" | "other") || self.look(p).is_some())
            && t.get(i + 1).is_some_and(|x| (x.latin || first_is_digit(&x.word)) && strip(&x.gap).is_empty())
            && self.look(i + 1).is_some_and(|k| matches!(k.kind, K::Value | K::Digits))
            && let Some(n) = self.number(i + 1)
            && is_int(n.value)
            && (1.0..=12.0).contains(&n.value)
            && !self.has_unit_after(n.next)
            && !self.counted_by(i).words.contains(self.word(n.next))
        {
            return Some(self.time_fact(n.value + 0.5, n.next, i));
        }
        None
    }

    /// An hour that lost its "past" counts only when nothing stands between its words and no month behind them: ہاف پاس 5 مئی is the fifth of May.
    fn is_hour_alone(&self, from: usize, next: usize) -> bool {
        let near = |n: usize| self.toks.get(n).is_some_and(|t| matches!(strip(&t.gap), "" | "-"));
        (from..next).all(near) && !(near(next) && self.b.month.at(&self.toks, next, false).is_some())
    }

    /// "half past" and "quarter to", the first also in other letters: ہاف پاسٹ. What it adds to the hour. کوارٹر ٹو is "quarter two" and a house as
    /// well, so it is no time. ہاف پاس 6 has lost its t: `false`, it is a time that is never clear.
    fn part_of_hour(&self, i: usize) -> Option<(f64, bool)> {
        let [half, quarter, past, to] = &self.b.parts;
        let (part, side) = (self.word(i), self.word(i + 1));
        let (cut_half, cut_past) = (self.b.perhaps[9].contains(part), self.b.perhaps[10].contains(side));
        let part = if half.contains(part) || cut_half { 0.5 } else { quarter.contains(part).then_some(0.25)? };
        if past.contains(side) || cut_past { Some((part, !cut_half && !cut_past)) } else { to.contains(side).then_some((-part, !cut_half)) }
    }

    /// على سبع, قبل ثنتين ونص, لين عشر, من تسع لخمس: the Gulf leaves الساعة out. Such a word stands before the hour; `Some(true)`
    /// when nothing but an hour or something counted can follow it (قبل, لين).
    fn before_hour(&self, i: usize, value: f64, out: &[Fact]) -> Option<bool> {
        let [sure, open, not_after] = &self.b.hour_before;
        let p = i.checked_sub(1).filter(|_| self.lang == "ar" && strip(&self.toks[i].gap).is_empty())?;
        let ends = |n: usize| self.toks.get(n).map_or(-1, |t| t.end as i64);
        let hour = |at: Option<usize>| at.and_then(|at| out.last().filter(|f| f.kind == "time" && f.end == ends(at)));
        // من تسع لخمس, من تسع إلى خمس, على سبع ثمان
        let next = |f: &Fact| f.value.num().is_some_and(|v| v + 60.0 == value * 60.0);
        if hour(Some(p)).is_some_and(|f| self.look(i).is_some_and(|k| k.own) || next(f)) || (self.b.hour_to.contains(self.word(p)) && hour(p.checked_sub(1)).is_some()) {
            return Some(true);
        }
        // نقسمها على خمس, تسع على عشر, ثلاث من خمس
        let counted = p.checked_sub(1).is_some_and(|q| first_is_digit(self.word(q)) || self.look(q).is_some() || not_after.contains(self.word(q)));
        if sure.contains(self.word(p)) {
            return Some(true);
        }
        (open.contains(self.word(p)) && !counted).then_some(false)
    }

    /// Nothing that is counted follows the hour before word `j`: على سبع إن شاء الله, and not على خمس مراحل.
    fn hour_ends(&self, j: usize, sure: bool) -> bool {
        if self.ends_part(j) {
            return true;
        }
        if self.unit_at(j) || self.thing_after(j - 1) || self.month_behind(j).is_some() {
            return false; // قبل اثنا عشر يونيو
        }
        // من ثلاث إلى خمس أيام, من خمس لسبعة آلاف
        let to = if self.b.hour_to.contains(self.word(j)) { j + 1 } else { j };
        if let Some(n) = self.number(to).filter(|_| to > j || self.look(j).is_some_and(|k| k.own || !k.and)) {
            return n.value < 13.0 && !self.unit_at(n.next) && !self.thing_after(n.next - 1);
        }
        let and = self.word(j).starts_with('و') && self.look(j).is_none();
        sure || and || self.known(j) || self.b.hour_then.contains(self.word(j))
    }

    /// سبع and not سبعة: the form an hour has. الثلاث and الأربع may be a Tuesday and a Wednesday.
    fn hour_form(&self, i: usize, value: f64) -> bool {
        let word = self.word(i);
        let day = |w: &str| w.starts_with("ثلا") || w.starts_with("تلا") || w.starts_with("ارب");
        let forms = arabic_prefixes(word).into_iter().filter(|(p, w)| !(p.ends_with("ال") || p.ends_with("لل")) || !day(w)).map(|(_, w)| w);
        (11.0..13.0).contains(&value) && !first_is_digit(word) || self.b.hour_words.contains(word) || forms.into_iter().any(|w| self.b.hour_words.contains(&w))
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
        let near = |n: usize| t.get(n).is_some_and(|x| matches!(strip(&x.gap), "" | "-"));
        let other_letters = t.get(k).is_some_and(|x| !x.latin) && (self.b.parts[2].contains(word) || self.b.perhaps[10].contains(word) && self.english_word(i) && self.english_word(k + 1)); // ٹین پاسٹ فائیو, "ten past five"
        if !other_letters && !t.get(k).is_some_and(|x| x.latin) || !near(k) || !near(k + 1) || !is_int(value) || !(1.0..60.0).contains(&value) {
            return None; // "(version 5) before 1 pm"
        }
        let counted = |n: usize| self.counted_by(k).words.contains(self.word(n));
        let hour = self.number(k + 1).filter(|h| is_int(h.value) && (1.0..=12.0).contains(&h.value) && !self.has_unit_after(h.next) && !counted(h.next))?;
        let five = py_mod(value, 5.0) == 0.0;
        if other_letters {
            return (five && self.is_hour_alone(k, hour.next)).then(|| never_clear(self.time_fact(hour.value + value / 60.0, hour.next, i), true));
        }
        if word == "past" || (b.past.contains(word) && five) {
            return Some(self.time_fact(hour.value + value / 60.0, hour.next, i));
        }
        // "five to ten" is a range, "at five to ten" and "ten to five" are not
        if b.to.contains(word) && five && value < 30.0 && (value > hour.value || at == "at") {
            return Some(self.time_fact(hour.value - value / 60.0, hour.next, i));
        }
        None
    }

    /// am, pm or night: which half of the day the night is depends on the hour.
    fn part_of_day(&self, n: usize) -> Option<(String, usize)> {
        let b = self.b;
        [&b.night, &b.pm, &b.am].iter().filter_map(|p| p.at(&self.toks, n, false)).max_by_key(|(_, m)| *m).map(|(hit, m)| (hit.name(), m))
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
        if half.is_none()
            && let Some(letter) = self.toks.get(j).filter(|t| strip(&t.gap).is_empty() && !self.toks.get(j + 1).is_some_and(|n| n.gap.starts_with('.')))
            && let Some(name) = self.b.clock_letter.get(&letter.word)
        {
            (half, j) = (Some(name.clone()), j + 1); // الساعة 5 م; not م. خالد
        }
        if half.is_none() {
            let mut comma = false;
            for n in j..(j + 3).min(self.toks.len()) {
                let t = &self.toks[n];
                comma |= t.gap.contains([',', '،']);
                if self.b.not.contains(&t.word) || t.gap.contains(['.', ';', '؛', '?', '؟', '!', '۔', '\n']) {
                    break; // نو بجے نہیں، رات دس بجے
                }
                if self.look(n).is_some_and(|k| matches!(k.kind, K::Value | K::Digits | K::Teen)) {
                    break; // من تسع إلى خمس العصر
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
        if minutes >= 24.0 * 60.0 {
            minutes -= 24.0 * 60.0; // 24:00
        } else if minutes >= 13.0 * 60.0 {
            minutes -= 12.0 * 60.0;
            half = Some("pm".into());
        }
        if half.as_deref() == Some("night") {
            // رات دو بجے is 2 am, رات دس بجے 10 pm, and twelve at night is midnight
            half = Some(if minutes >= 12.0 * 60.0 || minutes < 5.0 * 60.0 { "am" } else { "pm" }.into());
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
            && (b.event_always.contains(&hit.name()) || self.event_is_near(i, n))
        {
            return Some((Some(Fact::new("event", hit.name(), None)), i + n));
        }
        // اليوم الخامس عشر is the fifteenth day; اليوم الثالثة عصرا is today at three
        let the_day = |i: usize| self.lang == "ar" && self.word(i) == "اليوم" && self.word(i + 1).strip_prefix("ال").is_some_and(|w| b.words.ordinal.contains_key(w));
        if let Some((hit, n)) = b.day.at(t, i, false).filter(|_| !the_day(i)) {
            let name = hit.name();
            let mut f = Fact::new("day", name.clone(), None);
            f.two_meanings = lists().two_meanings.get(&name).cloned().unwrap_or_default();
            if name == "kal" {
                (f.weak, f.or_total) = (self.is_total(i + n), self.may_be_total(i + n));
            }
            return Some((Some(f), i + n));
        }
        // كل جمعة: the day begins behind the "every"
        let every = |i: usize| self.lang == "ar" && self.word(i) == "كل";
        let behind = |i: usize| i.checked_sub(1).filter(|p| every(*p)).and_then(|p| b.weekday.at(t, p, false)).filter(|(_, n)| *n > 1).map(|(hit, n)| (hit, n - 1));
        let weekday = b.weekday.at(t, i, false).filter(|_| !every(i)).or_else(|| behind(i)).or_else(|| {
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
        let [saturday, then, not_after, between] = &b.saturday;
        if saturday.contains(&t[i].word) && !(i > 0 && not_after.contains(self.word(i - 1))) {
            // ہفتے کو, ہفتے تک: on Saturday, by Saturday, and perhaps the week. ہفتے نہیں، اتوار کو and ہفتہ اتوار: beside
            // another day it is one too
            let day = |k: usize| b.weekday.at(t, k, false).is_some();
            let link = |k: usize| between.contains(self.word(k)) || b.not.contains(self.word(k));
            let behind = (i + 1..(i + 5).min(t.len())).take_while(|k| *k == i + 1 || link(k - 1)).any(day);
            let before = (i.saturating_sub(4)..i).rev().take_while(|k| *k + 1 == i || link(k + 1)).any(day);
            let to = then.contains(self.word(i + 1));
            if to || behind || before {
                let mut f = Fact::new("weekday", "saturday", None);
                f.two_meanings = vec!["week".into(), "saturday".into()];
                return Some((Some(f), if to { i + 2 } else { i + 1 }));
            }
        }
        if let Some(date) = self.first_of_month(i) {
            return Some(date);
        }
        if let Some((month, next)) = self.month_by_number(i) {
            return Some((Some(Fact::new("month", month, None)), next));
        }
        if let Some((hit, mn)) = b.month.at(t, i, false) {
            let month = hit.name();
            let nxt = i + mn;
            // "May the fifth"
            let nxt = if t[i].latin && self.word(nxt) == "the" && self.ordinal(nxt + 1).is_some() { nxt + 1 } else { nxt };
            // نومبر کی پچیس تاریخ, مارچ کی پہلی تاریخ
            let first = || b.first_day[1].contains(self.word(nxt + 1)).then_some((1.0, nxt + 2));
            let day = || self.number(nxt + 1).map(|n| (n.value, n.next)).or_else(|| self.ordinal(nxt + 1)).or_else(first);
            if self.lang.starts_with("ur")
                && let Some((day, next)) = day().filter(|(day, _)| is_int(*day) && (1.0..=31.0).contains(day))
                && b.date_word.contains(self.word(next))
            {
                return Some(self.with_year(day, &month, next + 1));
            }
            // "March 5"; in other letters only an ordinal (مارچ سکسٹینتھ) or a number that counts nothing: نبدأ ماي 6
            let last = |n: usize| n >= t.len() || t[n].gap.contains(['.', ',', '،', '?', '؟', '!', '۔', ':']) || b.month_first.contains(self.word(n));
            if let Some((day, after)) = self.ordinal(nxt)
                && (t[i].latin || b.words.loan_ordinal.contains_key(self.word(after - 1)))
                && !t[nxt].gap.contains(',')
            {
                return Some(self.with_year(day, &month, after));
            }
            let n = if nxt < t.len() { self.number(nxt) } else { None };
            if let Some(n) = n
                && is_int(n.value)
                && (1.0..=31.0).contains(&n.value)
                && (t[i].latin || last(n.next))
                && !t[nxt].gap.contains([',', '،'])
            {
                let mut after = n.next;
                if after < t.len() && matches!(t[after].word.as_str(), "st" | "nd" | "rd" | "th") {
                    after += 1;
                }
                return Some(self.with_year(n.value, &month, after));
            }
            let mut f = Fact::new("month", month, None);
            let sure = i > 0 && b.month_sure_after.get(self.word(i - 1)).is_some_and(|months| months.contains(&t[i].word));
            f.weak = b.month_needs_day.contains(&t[i].word) && !sure; // march, may, جون
            return Some((Some(f), nxt));
        }
        None
    }

    /// شهر ثلاثة is March, as the Gulf says it. شهر واحد is one month as well, and "every month 5" is no May.
    fn month_by_number(&self, i: usize) -> Option<(String, usize)> {
        let (word, b) = (self.word(i), self.b);
        let named = b.month_word.contains(word) || arabic_prefixes(word).iter().any(|(p, w)| !p.ends_with("ال") && b.month_word.contains(w));
        if self.lang != "ar" || !named || (i > 0 && b.month_word_not_after.contains(self.word(i - 1))) {
            return None;
        }
        let n = self.number(i + 1).filter(|n| is_int(n.value) && (2.0..=12.0).contains(&n.value) && strip(&self.toks[i + 1].gap).is_empty())?;
        let counts = self.unit_at(n.next) || self.thing_after(n.next - 1);
        (!counts).then(|| (num_str(n.value), n.next))
    }

    /// The month behind a day: "15 January", "15th of January", 15 من يناير, يوم 15 شهر 3.
    fn month_behind(&self, j: usize) -> Option<(String, usize)> {
        let (t, b) = (&self.toks, self.b);
        let mut at = if matches!(self.word(j), "st" | "nd" | "rd" | "th") { j + 1 } else { j };
        let link = b.month_link.contains(self.word(at));
        at += usize::from(link);
        if at >= t.len() || !(link || self.may_join(at, None)) {
            return None;
        }
        if let Some(month) = self.month_by_number(at) {
            return Some(month);
        }
        at += usize::from(b.month_word.contains(self.word(at)));
        let (letter, behind) = &b.month_joined;
        let joined = || !letter.is_empty() && self.word(at).starts_with(letter.as_str()) && j >= 2 && behind.contains(self.word(j - 2));
        b.month.at(t, at, false).or_else(|| b.month.at(t, at, true).filter(|_| joined())).map(|(month, n)| (month.name(), at + n))
    }

    /// یکم دسمبر, پہلی دسمبر, پہلی تاریخ: the first of a month.
    fn first_of_month(&self, i: usize) -> Got {
        let [always, before] = &self.b.first_day;
        let word = self.word(i);
        if !always.contains(word) && !before.contains(word) {
            return None;
        }
        if let Some((month, next)) = self.month_behind(i + 1) {
            return Some(self.with_year(1.0, &month, next));
        }
        let date = usize::from(self.b.date_word.contains(self.word(i + 1)));
        (always.contains(word) || date > 0).then(|| (Some(Fact::new("date", "1", None)), i + 1 + date))
    }

    /// "during Eid", عید پر: a date. "Eid Mubarak" is not.
    fn event_is_near(&self, i: usize, n: usize) -> bool {
        let [after, before, not_before] = &self.b.event_near;
        !not_before.contains(self.word(i + n)) && (i > 0 && after.contains(self.word(i - 1)) || before.contains(self.word(i + n)))
    }

    /// کل رقم ساڑھے چار لاکھ, کل رقم کتنی ہے, کل ساٹھ لاکھ بنتے ہیں: kul, "in total", written like kal. As soon as somebody does
    /// something (کل کتنے پیسے دیں گے, کل 5 لاکھ دیں گے تو 10 لاکھ بنتے ہیں) it is a day.
    fn is_total(&self, j: usize) -> bool {
        let [always, before_number, how_many, _, comes_to, is, _] = &self.b.kal_total;
        let has = |list: &HashSet<String>, n: usize| list.contains(self.word(n));
        let sums_up = |n: usize| has(comes_to, n);
        has(always, j)
            || has(before_number, j) && (self.number(j + 1).is_some() || has(how_many, j + 1) && self.is_then(j + 2, &|n| has(is, n) || sums_up(n)))
            || has(how_many, j) && self.is_then(j + 1, &sums_up)
            || self.number(j).is_some_and(|sum| self.is_then(sum.next, &sums_up))
    }

    /// کل کتنے جوڑے چاہییں, کل خرچہ کتنا آئے گا: "in total" or tomorrow, and nobody can read which. کل کتنے بجے is a day.
    fn may_be_total(&self, j: usize) -> bool {
        let [_, before_number, how_many, _, _, is, will_be] = &self.b.kal_total;
        let has = |list: &HashSet<String>, n: usize| list.contains(self.word(n));
        let will_be = |n: usize| has(will_be, n) || self.is_in_this_part(n + 1) && will_be.contains(&format!("{} {}", self.word(n), self.word(n + 1)));
        !self.is_total(j)
            && (has(how_many, j) && self.is_then(j + 1, &|n| has(is, n)) || has(before_number, j) && has(how_many, j + 1) && self.is_then(j + 2, &will_be))
    }

    fn is_in_this_part(&self, n: usize) -> bool {
        n < self.toks.len() && !self.begins_part(n)
    }

    /// The verb right here, or behind the one word that is counted: روپے, جوڑے.
    fn is_then(&self, n: usize, verb: &dyn Fn(usize) -> bool) -> bool {
        let clock = &self.b.kal_total[3];
        let is_done = |n: usize| ["future", "past", "done", "plan"].iter().any(|k| lists().kal[*k].contains(&fold(self.word(n), "ur")));
        self.is_in_this_part(n) && !clock.contains(self.word(n)) && (verb(n) || self.is_in_this_part(n + 1) && !is_done(n) && verb(n + 1))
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

    /// One digit of a code, also "double five" and "triple zero": what it writes, and the next word.
    fn said_digit(&self, j: usize) -> Option<(String, usize)> {
        let again = self.toks.get(j).and_then(|t| self.lists(j).iter().find_map(|l| l.again.get(&t.word)));
        let at = j + usize::from(again.is_some());
        let digit = match self.look(at)? {
            k if k.kind == K::Value && is_int(k.v) && k.v <= 9.0 && !k.and => num_str(k.v),
            k if k.kind == K::Digits && self.word(at).chars().count() == 1 => self.word(at).to_string(),
            _ => return None,
        };
        if self.look(at + 1).is_some_and(|k| matches!(k.kind, K::Hundred | K::Scale)) {
            return None; // صفر تین سو پینتالیس
        }
        Some((digit.repeat(again.map_or(1, |n| *n as usize)), at + 1))
    }

    /// 'zero five five one two...' is a phone or order number: keep the digits, do not add them up.
    fn spelled_code(&self, i: usize) -> Got {
        let (mut digits, mut j) = (String::new(), i);
        while let Some((digit, next)) = self.said_digit(j) {
            digits.push_str(&digit);
            j = next;
        }
        if digits.starts_with('0') {
            // صفر تین سو پینتالیس، بارہ چونتیس: a number that begins with a zero goes on in groups
            let (mut whole, mut at) = (digits.clone(), j);
            let near = |n: usize| self.toks.get(n).is_some_and(|t| matches!(strip(&t.gap), "" | "," | "،" | "-"));
            // a single digit only when more of the number follows it, or nothing at all
            let goes_on = |n: usize| self.ends_part(n) || self.look(n).is_some();
            let group = |at: usize| {
                let one = self.said_digit(at).filter(|(_, next)| goes_on(*next));
                one.or_else(|| self.number(at).filter(|n| is_int(n.value) && n.value >= 10.0).map(|n| (num_str(n.value), n.next)))
            };
            while let Some((digits, next)) = near(at).then(|| group(at)).flatten()
                && !self.has_unit_after(next)
                && whole.len() + digits.len() <= 15
            {
                whole.push_str(&digits);
                at = next;
            }
            if at > j && whole.len() >= 7 {
                return Some((Some(Fact::new("code", whole, None)), at));
            }
        }
        if digits.chars().count() >= 4 {
            return Some((Some(Fact::new("code", digits, None)), j));
        }
        let w = self.word(i);
        if !all_digits(w) {
            return None;
        }
        // 055-123-4567, +971 50 123 4567
        // 0300 1234567; at most 15 digits, and the price behind a whole number is not a part of it
        let (mut whole, mut groups, mut j) = (w.to_string(), 1, i + 1);
        while (2..=10).contains(&self.word(j).len())
            && whole.len() + self.word(j).len() <= 15
            && all_digits(self.word(j))
            && matches!(self.toks[j].gap.as_str(), " " | "-")
            && !(whole.len() >= 9 && self.has_unit_after(j + 1))
        {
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
        if l.like_no_number.contains(word) || word.ends_with(OTHER) {
            return None;
        }
        let long = |x: &str, n: usize| x.chars().count() >= n;
        let first = |x: &str| x.chars().next() == word.chars().next();
        if long(word, 4) && !l.part_or_all.contains(word) && l.prefix_part.keys().any(|k| long(k, 5) && first(k) && one_slip(k, word)) {
            return Some(t[i - 1].start as i64);
        }
        if !bare {
            return None;
        }
        let whole = |f: &&Fact| i >= 2 && f.kind == "number" && f.value.num().is_some() && f.end == t[i - 2].end as i64 && strip(&t[i - 1].gap).is_empty();
        let before = out.last().filter(whole);
        // آون for باون: the first letter is lost
        let end = one_word("", word);
        let headless = |k: &String| long(word, 3) && k.char_indices().nth(1).is_some_and(|(n, _)| k[n..] == *end);
        if self.unread_before(i) || l.value.keys().any(headless) {
            return Some(before.map_or(t[i - 1].start as i64, |f| f.start));
        }
        // سٹر سٹھ ہزار: a number word in two pieces, and one letter of it is another
        if i >= self.used.get() + 2 && strip(&t[i - 1].gap).is_empty() {
            let both = one_word(self.word(i - 2), word);
            if l.value.keys().any(|k| long(k, 5) && k.chars().next() == both.chars().next() && one_slip(k, &both)) {
                return Some(t[i - 2].start as i64);
            }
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
            && !self.is_one_alone(i + 1)
            && self.look(i + 1).is_none_or(|k| !k.and) // يوم وثلاث ساعات: a day and three hours
            && b.weekday.at(t, i + 1, false).is_none()
            // يوم twenty seventh of January: the seventh belongs to the twenty
            && self.ordinal(i + 1).is_none_or(|(_, next)| next <= n.next)
        {
            // يوم خمسة ثلاثة: the 5th of March. يوم 25 الاثنين is Monday the 25th, and not February
            let bare = |j: usize| {
                let m = self.number(j).filter(|m| b.weekday.at(t, j, false).is_none() && is_int(m.value) && (1.0..=12.0).contains(&m.value) && t[j].gap == " " && !self.unit_at(m.next) && !self.thing_after(m.next - 1))?;
                Some((num_str(m.value), m.next))
            };
            let day_end = if matches!(self.word(n.next), "st" | "nd" | "rd" | "th") { n.next + 1 } else { n.next };
            return Some(match self.month_behind(n.next).or_else(|| bare(n.next)) {
                Some((month, next)) => self.with_year(n.value, &month, next),
                None => (Some(Fact::new("date", num_str(n.value), None)), day_end),
            });
        }
        if let Some(day) = self.arabic_day_in_words(i, out) {
            return Some(day);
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
        if let Some(part) = self.part_of_payment(i, out) {
            return Some(part);
        }
        if let Some((day, after)) = self.ordinal(i) {
            return self.ordinal_fact(i, day, after);
        }
        let Some(n) = self.number(i) else {
            // ثمن دولارات ونص is eight and a half, and ثمن is no number for us: the one and a half stays, and is never clear
            let more = self.b.never_one.contains(self.word(i + usize::from(small_word(self.word(i)))));
            return self.one_unit(i).map(|got| { let odd = more && got.0.as_ref().is_some_and(|f| !f.weak); never_clear(got, odd) });
        };
        let (mut value, mut j, mut also, size, mut range, bare) = (n.value, n.next, n.also, n.size, n.range, n.bare);
        let single = j == i + 1;
        // what the number says as an hour
        let hour = self.hour_with_dot(i).filter(|_| single).unwrap_or(value);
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
        if bare && self.is_plural(i) {
            // خمشة آلاف ريال: the number in front is lost. آلاف الريالات and "thousands of riyals" are none
            if self.lang == "ar" && b.currency.at(t, j, false).is_some() {
                return Some(self.unread(t[if self.like_a_number_before(i) { i - 1 } else { i }].start as i64, j));
            }
            let mut f = Fact::new("number", slice(&self.chars, t[i].start, t[j - 1].end), None);
            f.weak = true;
            return Some((Some(f), j));
        }
        if let Some(time) = self.minutes_and_hour(i, value, j) {
            return Some(time);
        }
        if let Some((minutes, next)) = self.after_oh(i, value, j) {
            return Some(self.time_fact(value + minutes / 60.0, next, i)); // five oh five pm
        }
        // حداشر وتلت: nothing else is counted in thirds, unless a unit stands behind it
        if is_int(value)
            && (1.0..=12.0).contains(&value)
            && let Some(next) = self.and_a_third(j).filter(|next| !self.has_unit_after(*next) && !self.thing_after(next - 1))
        {
            return Some(self.time_fact(value + 1.0 / 3.0, next, i));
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
        if let Some(small) = self.three_after_point(i, j).filter(|_| pair_unit.is_none()) {
            (value, range) = (small, 1.0);
            also.clear();
        }
        let unit = self.has_unit_after(j);
        let at = i > 0 && self.word(i - 1) == "at";
        let rate = at && self.is_rate(i - 1);
        if !unit && !rate && let Some((_, Value::Num(minutes))) = also.iter().find(|a| a.0 == "time") {
            // "meeting at nine forty five", "nine forty five in the morning"
            let near = at || (1..=3).any(|n| i >= n && self.word(i - n) != "at" && b.time_near.contains(self.word(i - n)));
            if near || self.part_of_day(j).is_some() {
                let (time, next) = self.time_fact(minutes / 60.0, j, i);
                return Some((time.map(|f| f.with_also(&[("number".into(), Value::Num(value))])), next));
            }
        }
        if !unit && 0.0 < value && value <= 12.0 && matches!(self.lang, "ar" | "en") && t.get(j).is_some_and(|x| strip(&x.gap).is_empty()) && self.part_of_day(j).is_some() {
            return Some(self.time_fact(hour, j, i)); // خمسة العصر, ten in the morning
        }
        if !unit
            && (1.0..13.0).contains(&value)
            && let Some(sure) = self.before_hour(i, value, out)
            && self.hour_ends(j, sure)
        {
            if self.hour_form(i, value) {
                let (time, next) = self.time_fact(hour, j, i);
                return Some((time.map(|f| f.with_also(&[("number".into(), Value::Num(value))])), next));
            }
            also.push(("time".into(), Value::Num(tidy(hour * 60.0)))); // على سبعة, قبل 7
        }
        if !unit && at && !rate && hour != value && self.ends_part(j) {
            return Some(self.time_fact(hour, j, i)); // at 5.30
        }
        if !unit && at && !rate && is_int(value) && (1.0..=12.0).contains(&value) {
            also.push(("time".into(), Value::Num(value * 60.0))); // "at ten" may be ten o'clock
        }
        let mut fact = Fact::new("number", value, None).with_also(&also).sized(range);
        fact.bare = bare;
        let after = if j < t.len() { t[j].word.clone() } else { String::new() };
        if matches!(after.as_str(), "st" | "nd" | "rd" | "th") {
            if let Some((month, next)) = self.month_behind(j) {
                return Some(self.with_year(value, &month, next));
            }
            fact.weak = true;
            let thing = self.ordinal_counts(j + 1);
            return Some((Some(if thing { fact } else { Fact::new("date", num_str(value), None) }), j + 1));
        }
        if j < t.len() {
            if is_int(value)
                && (1.0..=31.0).contains(&value)
                && let Some((month, next)) = self.month_behind(j)
            {
                return Some(self.with_year(value, &month, next));
            }
            if let Some((hit, hn)) = b.event.at(t, j, false)
                && hit.name() == "ramadan"
                && is_int(value)
                && (1.0..=30.0).contains(&value)
            {
                return Some((Some(Fact::new("date", format!("{}-ramadan", num_str(value)), None)), j + hn));
            }
            if is_int(value) && (1.0..=31.0).contains(&value) && b.of_month.at(t, j, false).is_some() {
                return Some((Some(Fact::new("date", num_str(value), None)), j)); // 15 من كل شهر
            }
            if b.date_word.contains(&after) && is_int(value) && (1.0..=31.0).contains(&value) {
                return Some((Some(Fact::new("date", num_str(value), None)), j + 1));
            }
            if let Some((_, hn)) = b.clock_after.at(t, j, false)
                && 0.0 < value
                && value <= 24.0
            {
                return Some(self.time_fact(hour, j + hn, i));
            }
            if t[j].latin && matches!(t[j].word.as_str(), "am" | "pm" | "a.m" | "p.m" | "a.m." | "p.m.") && 0.0 < value && value <= 12.0 {
                return Some(self.time_fact(hour, j, i));
            }
            if let Some((_, hn)) = b.percent.at(t, j, false) {
                return Some((Some(Fact::new("percent", value, None).with_also(&also)), j + hn));
            }
            if let Some((unit, hn)) = b.currency.at(t, j, false).or_else(|| b.currency.at(t, j, self.lang == "ar")) {
                if let Some((whole, next)) = self.with_small_money(value, &unit.name(), j + hn) {
                    return Some((Some(Fact::new("amount", whole, Some(&unit.name()))), next));
                }
                if let Some((whole, next)) = self.with_hundreds(value, &unit.name(), j + hn) {
                    return Some((Some(Fact::new("amount", whole, Some(&unit.name()))), next));
                }
                let mut f = Fact::new("amount", value, Some(&unit.name())).with_also(&also).sized(range);
                f.bare = bare;
                if let Some(extra) = self.and_a_part(j + hn) {
                    // تسعة دنانير ونص = 9.5, مليون ريال ونص = 1,500,000
                    f.value = Value::Num(tidy(value + extra * size));
                    return Some((Some(f), j + hn + 1));
                }
                return Some((Some(f), j + hn));
            }
            let mut k = j;
            while k < t.len() && k < j + 2 && matches!(t[k].word.as_str(), "business" | "working" | "calendar" | "full" | "more" | "كامله" | "مكمل") {
                k += 1;
            }
            let hit = if k < t.len() && strip(&t[k].gap) != "/" { self.duration_at(k) } else { None };
            // 5000 يوم 25 is 5,000 on the 25th and no 5,000 days; 30 يوم 25, ألف يوم 25 and مدة العقد 1000 يوم 20 may be both, and 5000 يوم واحد is for one
            // day, so they ask
            let which = hit.is_some() && self.says_which_day(k, out);
            if let Some((unit, hn)) = hit.filter(|_| !which || value < 1000.0 || bare && single || self.is_one_alone(k + 1) || self.may_count_days(i, k, out)) {
                let mut f = Fact::new("duration", value, Some(&unit.name())).with_also(&also);
                f.odd = which;
                f.soft = value == 1.0 || couple;
                let mut nxt = k + hn;
                if let Some(extra) = self.and_a_part(nxt) {
                    f.value = Value::Num(value + extra); // ساعة ونص
                    f.soft = false;
                    nxt += 1;
                }
                return Some((Some(f), nxt));
            }
        }
        if i > 0
            && let Some((unit, at)) = self.unit_before(i)
        {
            let small = self.with_small_money(value, &unit, nxt);
            let mut f = match small {
                Some((whole, _)) => Fact::new("amount", whole, Some(&unit)),
                None => Fact::new("amount", value, Some(&unit)).with_also(&also).sized(range),
            };
            f.bare = bare;
            f.start = t[at].start as i64;
            return Some((Some(f), small.map_or(nxt, |(_, next)| next)));
        }
        if let Some((kind, unit)) = pair_unit {
            return Some((Some(Fact::new(&kind, value, unit.as_deref())), nxt));
        }
        if single && value >= 100.0 && i > 0 && self.b.not.contains(self.word(i - 1)) {
            return Some((Some(fact), nxt)); // مو ألف: a correction
        }
        // ألف إلا خمسين, سبعة إلا عشر: both are a part of the question, and none is left out as a word without weight
        let is_less = |k: usize| self.look(k).is_some_and(|k| k.kind == K::Less);
        let ends = |f: &Fact| i > 1 && matches!(f.kind.as_str(), "number" | "time" | "amount") && f.end == self.toks[i - 2].end as i64;
        let beside_less = || is_less(j) || i > 1 && is_less(i - 1) && out.iter().rev().take(2).any(ends);
        if single && self.is_weak(i) && !self.counts_things(i) && !self.foot_long(j) && !beside_less() {
            // "between two and three"
            let between = || i > 0 && lists().between.contains(self.word(i - 1)) && self.look(j).is_some_and(|k| k.kind == K::And);
            let k = if j < t.len() && (b.range_words.contains(&t[j].word) || between()) { j + 1 } else { j };
            let n2 = if k < t.len() && self.may_join(k, None) { self.number(k) } else { None };
            // نو سے پانچ بجے: nine is an hour here
            let hour = k > j && n2.as_ref().is_some_and(|n| b.clock_after.at(t, n.next, false).is_some() || self.part_of_day(n.next).is_some());
            if n2.as_ref().is_none_or(|n2| n2.value <= value) && !hour {
                fact.weak = true;
                return Some((Some(fact), nxt));
            }
            fact.maybe = true; // دو تین دن: "two" counts only as the start of "two or three days"
            // "between two and three thousand" is plain. "Between one and one fifty" may be 100 and 150, and "between one and two hundred" one, or a hundred
            let far = |n: &NumberRead| n.value / if n.size >= 1000.0 { n.size } else { 1.0 } > 12.0;
            fact.odd = between() && n2.as_ref().is_some_and(far);
        }
        Some((Some(fact), nxt))
    }

    /// 12.500 دينار is twelve and a half: Kuwait, Bahrain and Oman write three digits after the point. "12.500 riyals" is 12,500. The number
    /// is the word at `i`, and its coin stands at `j` or in front of it.
    fn three_after_point(&self, i: usize, j: usize) -> Option<f64> {
        if j != i + 1 {
            return None;
        }
        let small = small_point(self.word(i))?;
        let behind = self.b.currency.at(&self.toks, j, false).or_else(|| self.b.currency.at(&self.toks, j, self.lang == "ar")).map(|(unit, _)| unit.name());
        let unit = behind.or_else(|| self.unit_before(i).filter(|_| i > 0).map(|(unit, _)| unit))?;
        lists().three_decimals.contains(&unit).then_some(small)
    }

    /// "The euro is at 4.10", "interest stands at 4.25", and not "the price meeting is at 4.10": what stands in front of "at".
    fn is_rate(&self, i: usize) -> bool {
        let same = |k: &usize| !self.toks[k + 1].gap.contains([',', '،', '.', '!', '?', '؟', ';', '۔', '\n']);
        let mut before = (i.saturating_sub(6)..i).rev().take_while(same).map(|k| self.word(k));
        self.word(i) == "at" && before.find(|w| self.b.no_hour.contains(*w) || self.b.time_near.contains(*w)).is_some_and(|w| self.b.no_hour.contains(w))
    }

    /// 5.30 as an hour, half past five. As a number it is 5.3.
    fn hour_with_dot(&self, i: usize) -> Option<f64> {
        let (h, m) = self.word(i).split_once('.').filter(|(h, m)| (1..=2).contains(&h.len()) && m.len() == 2 && all_digits(h) && all_digits(m))?;
        let (h, m): (f64, f64) = (h.parse().ok()?, m.parse().ok()?);
        (h <= 24.0 && m < 60.0).then_some(h + m / 60.0)
    }

    /// "five oh five" is 5:05, when "at" or a part of the day stands beside it: the minutes and the next token.
    fn after_oh(&self, i: usize, value: f64, j: usize) -> Option<(f64, usize)> {
        if self.lang != "en" || self.word(j) != "oh" || !is_int(value) || !(1.0..=12.0).contains(&value) {
            return None;
        }
        let k = self.look(j + 1).filter(|k| k.kind == K::Value && (1.0..10.0).contains(&k.v))?;
        let day = matches!(self.word(j + 2), "am" | "pm" | "a.m" | "p.m") || self.part_of_day(j + 2).is_some();
        (day || i > 0 && self.word(i - 1) == "at").then_some((k.v, j + 2))
    }

    /// The word at `i` is آلاف, ہزاروں or "thousands", also with a letter in front: بآلاف.
    fn is_plural(&self, i: usize) -> bool {
        let word = self.word(i);
        self.lists(i).iter().any(|l| l.scale_plural.contains(word) || l.lang == "ar" && arabic_prefixes(word).iter().any(|(_, w)| l.scale_plural.contains(w)))
    }

    /// The word before is a number word but for one letter: خمشة.
    fn like_a_number_before(&self, i: usize) -> bool {
        if i == 0 || i <= self.used.get() || !strip(&self.toks[i].gap).is_empty() || self.look(i - 1).is_some() || self.known(i - 1) {
            return false;
        }
        let word = self.word(i - 1);
        self.b.words.value.keys().any(|k| k.chars().count() >= 4 && k.chars().next() == word.chars().next() && one_slip(k, word))
    }

    /// أحد عشر ألف ريال وخمسمئة ريال is one price, 11,500: the hundreds behind a thousand and its coin. خمسة آلاف ريال وخمسمية
    /// توصيل is two, something stands behind the second.
    fn with_hundreds(&self, value: f64, unit: &str, j: usize) -> Option<(f64, usize)> {
        if self.lang != "ar" || value < 1000.0 || py_mod(value, 1000.0) != 0.0 {
            return None;
        }
        let and = self.look(j).filter(|k| k.and || k.kind == K::And)?;
        let k = if and.kind == K::And { j + 1 } else { j };
        let n = self.number(k).filter(|n| is_int(n.value) && (100.0..1000.0).contains(&n.value) && self.may_join(j, None) && self.may_join(k, None))?;
        let end = match self.b.currency.at(&self.toks, n.next, false) {
            Some((same, m)) => (same.name() == unit).then_some(n.next + m)?,
            None => n.next,
        };
        (self.ends_part(end) || self.b.per.at(&self.toks, end, false).is_some() || self.b.whole_price.contains(self.word(end))).then_some((value + n.value, end))
    }

    /// خمسة آلاف ريال وخمسمية ريال للتوصيل: 5,000 and 500 for the delivery, or 5,500 for it. Nobody can tell.
    fn one_price_or_two(&self, facts: &mut [Fact]) {
        for n in 1..facts.len() {
            let (left, right) = facts.split_at_mut(n);
            let (a, b) = (&mut left[n - 1], &mut right[0]);
            let (Some(x), Some(y), Some(last), Some(first), Some(end)) = (a.value.num(), b.value.num(), self.token_at(a.end - 1), self.token_at(b.start), self.token_at(b.end - 1)) else { continue };
            let and = first == last + 1 && self.look(first).is_some_and(|k| k.and) || first == last + 2 && self.look(last + 1).is_some_and(|k| k.kind == K::And);
            let same = b.kind == "number" || b.kind == "amount" && b.unit == a.unit;
            let sizes = x >= 1000.0 && py_mod(x, 1000.0) == 0.0 && (100.0..1000.0).contains(&y);
            if self.lang == "ar" && a.kind == "amount" && same && sizes && and && !self.ends_part(end + 1) && self.word(end + 1).starts_with("لل") {
                (a.odd, b.odd) = (true, true);
            }
        }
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
        if let Some(tens) = l.value.get(&t.word).filter(|v| (**v == 20.0 || **v == 30.0) && l.loan.contains(&t.word))
            && let Some(ones) = l.loan_ordinal.get(self.word(i + 1)).filter(|v| **v < 10.0 && near(i + 1))
        {
            return Some((tens + ones, i + 2)); // ٹوینٹی فرسٹ
        }
        let v = forms.iter().find_map(|w| l.ordinal.get(w).or_else(|| l.loan_ordinal.get(w)).or_else(|| ended(w))).copied()?;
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
        if day <= 31.0
            && let Some((month, next)) = self.month_behind(after)
        {
            return Some(self.with_year(day, &month, next));
        }
        if day <= 31.0 && b.date_word.contains(self.word(after)) {
            return Some((Some(Fact::new("date", num_str(day), None)), after + 1)); // پانچویں تاریخ
        }
        if day <= 31.0 && b.of_month.at(t, after, false).is_some() {
            return Some((Some(Fact::new("date", num_str(day), None)), after)); // the first of the month
        }
        let english = (t[i].latin && matches!(self.lang, "ar" | "ur" | "en")) || (day > 3.0 && (i..after).any(|n| b.words.loan_ordinal.contains_key(self.word(n))));
        let before = |n: usize| i.checked_sub(n).map_or("", |k| self.word(k));
        // "a fifth" is a part, "the fifth floor" a floor; "on the third" with nothing behind it is a day, "the third" may be anything
        let part = matches!(before(1), "a" | "an" | "one" | "two" | "three" | "four");
        let on_the = before(1) == "the" && b.ordinal_day[0].contains(before(2)) && self.ends_part(after);
        let weak = after == i + 1 && b.en.ordinal_weak.contains(&t[i].word) && !on_the;
        if english && !part && !weak && !self.ordinal_counts(after) {
            return Some((Some(Fact::new("date", num_str(day), None)), after));
        }
        let mut f = Fact::new("number", day, None);
        f.weak = true;
        Some((Some(f), after))
    }

    /// "the fifth floor", "the 3rd time": what stands at `j` is counted by the ordinal before it.
    fn ordinal_counts(&self, j: usize) -> bool {
        self.toks.get(j).is_some_and(|t| strip(&t.gap).is_empty() && self.b.ordinal_day[1].contains(&t.word))
    }

    /// SAR 9,000 or $500 or Rs. 5000 or ريال 500.
    fn unit_before(&self, i: usize) -> Option<(String, usize)> {
        for n in 1..=3 {
            if i >= n + self.used.get()
                && let Some((unit, hn)) = self.b.currency.at(&self.toks, i - n, false)
                && hn == n
                && (self.toks[i - n].latin || n > 1 || "$€£₹".contains(self.toks[i - n].text.as_str()) || self.coin_in_front(i))
                && !self.toks[i].gap.chars().any(|c| c == ',' || c == '،')
            {
                return Some((unit.name(), i - n));
            }
        }
        None
    }

    /// السعر ريال 11500: a coin that belongs to no number before it, and the digits behind it count nothing.
    fn coin_in_front(&self, i: usize) -> bool {
        first_is_digit(self.word(i)) && !self.thing_after(i) && !self.unread_before(i - 1)
    }

    /// '10 to 15 thousand', دس پندرہ ہزار, "four to five hundred", "between 5 and 10,000": the first number takes the
    /// thousand and the unit of the second. "12 thousand and 15 thousand dollars": only the unit. "SAR 4,000 to 5,000", "$4 to
    /// 5 million": the money stands in front, and the second number takes it. نو سے پانچ بجے: both are hours.
    fn share_range(&self, facts: &mut [Fact]) {
        let (l, range_words, chars) = (lists(), &self.b.range_words, &self.chars);
        for idx in 0..facts.len().saturating_sub(1) {
            let (left, right) = facts.split_at_mut(idx + 1);
            let (a, b) = (&mut left[idx], &mut right[0]);
            let in_front = a.kind == "amount" && b.kind == "number" && self.money_in_front(a) && !self.token_at(b.end - 1).is_some_and(|n| self.thing_after(n));
            if !(a.kind == "number" || in_front) || !matches!(b.kind.as_str(), "number" | "amount" | "percent" | "duration" | "time") {
                continue;
            }
            // "10.500 to 12.500 KWD": both ends have three digits after the point
            let small = |own: &Fact, other: &Fact| {
                let three = own.kind == "number" && other.kind == "amount" && other.unit.as_ref().is_some_and(|u| lists().three_decimals.contains(u));
                small_point(&fold(&own.text, self.lang)).filter(|_| three)
            };
            let (small_a, small_b) = (small(a, b), small(b, a).filter(|_| in_front));
            let (Some(mut av), Some(bv)) = (small_a.or(a.value.num()), small_b.or(b.value.num())) else { continue };
            let raw = slice(chars, a.end.max(0) as usize, b.start.max(0) as usize);
            let link = raw.trim_matches(|c| matches!(c, ' ' | '-' | '–' | 'ـ'));
            let middle = fold(link, "ar");
            let (hyphen, or) = (raw.contains(['-', '–']), l.or_words.contains(&middle));
            let size = b.size.unwrap_or(1.0);
            let digits = |f: &Fact| f.text.chars().any(is_decimal);
            // "4 10,000 riyal cheques": two numbers in digits with only a space between are a range when they are close
            let apart = digits(a) && digits(b) && !hyphen && bv > 3.0 * av * size;
            let and = matches!(middle.as_str(), "and" | "و" | "اور" | "aur");
            let between = || {
                let to = (a.start.max(0) as usize).min(chars.len());
                let words = tokens_of(&chars[to.saturating_sub(24)..to], "ar");
                words.iter().rev().take(2).any(|t| l.between.contains(&t.word))
            };
            let joined = (middle.is_empty() && !apart) || range_words.contains(&fold(link, self.lang)) || middle == "ل" || (and && between());
            let bare = middle.is_empty() && !hyphen;
            // "the big one two hundred", ایک پچاس روپے: not "one or fifty rupees"
            if bare && av == 1.0 && (bv > 2.0 * size || self.token_at(a.start).is_some_and(|n| self.names_a_thing(n))) {
                continue;
            }
            if b.kind == "time" && b.odd {
                continue; // a doubtful time makes no hour of the number beside it
            }
            if b.kind == "time" {
                let next_hour = py_mod(av, 12.0) + 1.0 == (bv / 60.0).floor();
                if joined && is_int(av) && (1.0..=12.0).contains(&av) && (!bare || next_hour) {
                    (a.kind, a.value) = ("time".into(), Value::Num(av * 60.0)); // the half of the day is the other one's: 9 to 5 pm
                    a.also.clear();
                    self.two_ends(a, b, or);
                }
                continue;
            }
            let scaled = joined && size > 1.0 && av < bv / size && av < 1000.0;
            let whole = if scaled { tidy(av * size) } else { av };
            // من خمسة إلى ستة آلاف إلا مية: beside a number that asks, the five asks for its thousand too
            if scaled && self.token_at(b.end - 1).and_then(|n| self.look(n + 1)).is_some_and(|k| k.kind == K::Less) {
                a.odd = true;
            }
            if in_front && (!joined || bare || whole >= bv) || !joined && !(and && size > 1.0 && a.size == b.size) {
                continue; // SAR 4,000, 5 times
            }
            for (f, small) in [(&mut *a, small_a), (&mut *b, small_b)] {
                if let Some(v) = small {
                    f.value = Value::Num(v);
                    f.also.clear();
                }
            }
            if scaled {
                let zeros = b.text.contains("000") || (digits(b) && fold(&b.text, "ar").contains("000"));
                if zeros {
                    a.also.push(("number".into(), Value::Num(av))); // or five riyals to 10,000
                }
                av = whole;
                a.value = Value::Num(av);
            }
            if in_front {
                (b.kind, b.unit) = (a.kind.clone(), a.unit.clone());
            } else if ((av < bv || or || !joined) && b.unit.as_ref().is_some_and(|u| !u.is_empty())) || b.kind == "percent" {
                a.kind = b.kind.clone();
                a.unit = b.unit.clone();
                a.soft |= a.kind == "duration" && av == 1.0 && bv == 2.0; // ایک دو دن is "a couple of days" too
            }
            if joined && av < bv && a.kind == b.kind && (!bare || a.kind != "number") {
                self.two_ends(a, b, or);
            }
        }
    }

    /// Two facts are the ends of one range. "Ten or fifteen" is a choice, and "ten or eleven" the same.
    fn two_ends(&self, a: &mut Fact, b: &mut Fact, or: bool) {
        if !or {
            (a.range, b.range) = (Some((b.uid, End::Low)), Some((a.uid, End::High)));
        }
    }

    /// SAR 4,000, $4: the money stands before its number.
    fn money_in_front(&self, f: &Fact) -> bool {
        self.token_at(f.start).is_some_and(|n| self.b.currency.at(&self.toks, n, false).is_some())
    }

    /// "SAR 500 a month", "monthly SAR 500": the amount beside a "per" knows how often, and so does the other end of its
    /// range. At most one word between them ("5,000 riyals paid monthly"), and no comma.
    fn share_per(&self, facts: &mut [Fact]) {
        let price = |f: &Fact| matches!(f.kind.as_str(), "amount" | "number" | "percent");
        let near = |a: &Fact, b: &Fact| {
            let (from, to) = (self.toks.partition_point(|t| (t.end as i64) < a.end) + 1, self.toks.partition_point(|t| (t.start as i64) < b.start));
            to >= from && to - from <= 1 && (from..=to).all(|n| !self.begins_part(n) || n == 0)
        };
        for k in (0..facts.len()).filter(|k| facts[*k].kind == "per").collect::<Vec<usize>>() {
            let before = k.checked_sub(1).filter(|n| price(&facts[*n]) && near(&facts[*n], &facts[k]));
            let after = Some(k + 1).filter(|n| facts.get(*n).is_some_and(|f| price(f) && f.per.is_none() && near(&facts[k], f)));
            let Some(n) = before.or(after) else { continue };
            let (per, other) = (facts[k].value.as_str().map(str::to_string), facts[n].range.map(|(uid, _)| uid));
            for f in facts.iter_mut().enumerate().filter(|(i, f)| *i == n || Some(f.uid) == other).map(|(_, f)| f) {
                f.per = per.clone();
            }
        }
    }

    /// The word that covers a character of the line.
    fn token_at(&self, at: i64) -> Option<usize> {
        Some(self.toks.partition_point(|t| (t.end as i64) <= at)).filter(|n| self.toks.get(*n).is_some_and(|t| (t.start as i64) <= at))
    }

    /// سنة وستة أشهر, ساعة وعشر دقائق, أسبوع ويومين: a smaller length with its "and" stands at word `n`, so the bare one before it is one.
    fn has_smaller_unit(&self, unit: &str, n: usize) -> bool {
        let n = if self.b.one_breath.is_the_one(self.word(n)) && self.one_number(n + 1).is_some_and(|v| v < 20.0) { n + 1 } else { n }; // سنة واحدة وستة أشهر
        let near = |n: usize| self.toks.get(n).is_some_and(|t| strip(&t.gap).is_empty());
        if self.lang != "ar" || !near(n) || !self.word(n).starts_with('و') {
            return false;
        }
        let n = if self.word(n) == "و" && near(n + 1) { n + 1 } else { n };
        let two = || match self.b.duration_dual.at(&self.toks, n, true) {
            Some((Pv::Pair(u, _), _)) => Some(u),
            _ => None,
        };
        let counted = || self.number(n).and_then(|k| self.b.duration.at(&self.toks, k.next, false)).map(|(u, _)| u.name());
        two().or_else(counted).is_some_and(|u| is_shorter(&u, unit))
    }

    /// 'a week', 'an hour and a half', ساعة ونص, 'one' left out.
    fn one_unit(&self, i: usize) -> Got {
        let t = &self.toks;
        let a = small_word(&t[i].word);
        let j = if a { i + 1 } else { i };
        if j >= t.len() {
            return None;
        }
        // "a dollar and a half", "an hour and three quarters". Not "a dollar and a quarter of the rest", "a month and a quarter deposit"
        let is_coin = self.b.currency.at(t, j, false).is_some();
        let has = |n: usize| self.line_ends(n) || is_coin && !self.owns_the_part(n);
        let a_part = |n: usize| match [self.word(n), self.word(n + 1), self.word(n + 2)] {
            ["and", "a", "half"] => Some(0.5),
            _ if (n..n + 3).any(|k| self.line_ends(k)) => None, // "after a month, and a quarter after two months"
            ["and", "a", "quarter"] if has(n + 3) => Some(0.25),
            ["and", "three", "quarters"] if has(n + 3) => Some(0.75),
            _ => None,
        };
        // السعر بدرهم ونص, and not بدرهم وربع مليون
        let with_in = || self.b.currency.at(t, j, true).filter(|(_, n)| !self.owns_the_part(j + n + 1) && self.lang == "ar" && self.word(j).starts_with('ب') && !self.word(j).starts_with("بال"));
        if let Some((unit, hn)) = self.b.currency.at(t, j, false).or_else(with_in) {
            // السعر ريال ونص, "a dollar and a half". A number word that nobody could read is no "one"
            let part = self.and_a_part(j + hn).map(|part| (1.0 + part, j + hn + 1));
            let half = || a_part(j + hn).filter(|_| a).map(|part| (1.0 + part, j + hn + 3));
            let (v, next) = part.or_else(half).filter(|_| !self.unread_before(i))?;
            return Some((Some(Fact::new("amount", v, Some(&unit.name()))), next));
        }
        let (unit, hn) = self.b.duration.at(t, j, false)?;
        let unit = unit.name();
        let nxt = j + hn;
        if let Some(extra) = self.and_a_part(nxt) {
            return Some((Some(Fact::new("duration", 1.0 + extra, Some(&unit))), nxt + 1));
        }
        if let Some(part) = a_part(nxt).filter(|_| a) {
            return Some((Some(Fact::new("duration", 1.0 + part, Some(&unit))), nxt + 3));
        }
        let after = !a && i > 0 && hn == 1 && self.b.one_unit_after.contains(self.word(i - 1)) && (nxt >= t.len() || self.b.weekday.at(t, nxt, false).is_none());
        // أول شهر وعشرة أيام: the first month
        let smaller = self.has_smaller_unit(&unit, nxt) && !(i > 0 && strip(&t[i].gap).is_empty() && self.b.one_breath.is_no_one_behind(self.word(i - 1)));
        if a || after || smaller {
            let mut f = Fact::new("duration", 1.0, Some(&unit));
            f.soft = true;
            f.weak = after && !smaller; // لمدة شهر: compared, not listed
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

/// A half or a quarter spoken in front of digits, and whether the digits held it already: ساڑھے 6,000 is 6,500, and so is ساڑھے 6,500,
/// where the engine wrote the whole number behind its first word.
fn with_part(digits: f64, part: f64) -> (f64, bool) {
    for scale in [1e7, 1e5, 1e3, 1e2].into_iter().filter(|scale| digits >= *scale) {
        let rest = py_mod(digits, scale);
        if rest == 0.0 {
            return (digits + part * scale, false);
        }
        if rest == py_mod(part, 1.0) * scale {
            return (digits, true);
        }
    }
    (digits + part, false)
}

/// غيّر with its double letter written.
fn has_double_letter(t: &Token) -> bool {
    t.text.contains('\u{0651}')
}

/// غيّر with its double letter: "the manager changed the price". The same words without that letter are "not the price".
pub(crate) fn is_changed_by_a_letter(toks: &[Token], i: usize) -> bool {
    toks.get(i).is_some_and(|t| has_double_letter(t) && t.word.ends_with("غير"))
}

/// Money that has three digits after its point in one country and none in another one: a dinar with no country.
pub fn has_maybe_three_decimals(unit: &str) -> bool {
    lists().three_decimals_maybe.contains(unit)
}

/// The word for this coin that is an ordinary one too, as an ear wrote it: the "reels" of "1,200 reels" for a riyal.
pub fn maybe_coin(words: &str, unit: &str) -> Option<String> {
    let lang = guess_lang(words);
    let coins = &book(lang).late_money.1;
    tokens(words, lang).into_iter().rfind(|t| coins.get(&t.word).is_some_and(|coin| coin == unit)).map(|t| t.text)
}

/// A dinar with no country and three digits after the point, "750.000 دينار": 750,000 in Iraq and 750 in Kuwait. The smaller one.
pub fn or_a_thousandth(f: &Fact) -> Option<f64> {
    let is_maybe = f.kind == "amount" && f.unit.as_deref().is_some_and(has_maybe_three_decimals);
    let v = f.value.num().filter(|_| is_maybe)?;
    f.also.iter().filter_map(|(_, small)| small.num()).find(|small| *small * 1000.0 == v)
}

/// The 12.5 of "12.500": what it is when three digits stand after the point.
fn small_point(word: &str) -> Option<f64> {
    let w = word.replace('٫', ".");
    let (a, b) = w.split_once('.')?;
    let is_point = all_digits(a) && all_digits(b) && a.len() <= 3 && b.len() == 3;
    is_point.then(|| w.parse().ok()).flatten().map(tidy)
}

/// A comma that may stand in a wrong place, although the number can be read: "56,00", "5,6", "0,600".
fn odd_comma(word: &str) -> bool {
    let w = word.replace(['٬', '،'], ",");
    w.split_once(',').is_some_and(|(a, b)| first_is_digit(&w) && (a.starts_with('0') || all_digits(a) && all_digits(b) && b.len() <= 2))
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
    /// A "but" that takes one thing out may stand in it: "every day but Friday".
    pub but: bool,
    /// The first word that nobody writes like this, by its characters: digits and letters mixed, or a "not" inside it.
    pub broken: Option<(usize, usize)>,
    /// What [`answer_at`] says of it.
    pub answer: Option<(&'static str, usize, usize)>,
    /// The words في اليوم, اليوم with a day of the month behind them, and whether "on" stands before them.
    pub days: Vec<(usize, bool)>,
}

/// Between two ears each ولا of an Arabic line is a "not" that waits, always: also where the line seems to say "or", which is no "not" for
/// [`read`], and beside a plain لا of the other ear ("500 or less", "500, no less"). When only one ear has the word, it is a question.
pub(crate) fn every_nor(toks: &[Token], facts: &mut Vec<Fact>, lang: &str) {
    for t in toks.iter().filter(|t| lang == "ar" && t.word == "ولا") {
        let (start, end) = (t.start as i64, t.end as i64);
        if let Some(f) = facts.iter_mut().find(|f| f.kind == "not" && f.start <= start && f.end >= end) {
            f.odd |= f.late;
            continue;
        }
        let mut f = Fact::new("not", "not", None);
        (f.soft, f.odd, f.start, f.end, f.text) = (true, true, start, end, t.text.clone());
        facts.push(f);
    }
    facts.sort_by_key(|f| f.start);
}

pub(crate) fn line(text: &str, lang: &str) -> Line {
    let r = Reader::new(text, lang);
    let (mut every, weak) = r.facts_and_weak();
    let answer = answer_in(&r, text, &every, &weak);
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
        but: t.iter().any(|x| b.except_but.contains(&x.word)),
        broken: r.broken_words().first().copied().or_else(|| t.iter().find(|x| b.not_rough.contains(&x.word) && !holds_hamza(x)).map(|x| (x.start, x.end))),
        maybe_not,
        answer,
        days: r.words_before_a_day(&every),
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
    answer_at(text, lang).map(|(said, ..)| said)
}

/// [`answer`], and the word that says it: its first character and the first one behind it.
pub fn answer_at(text: &str, lang: Option<&str>) -> Option<(&'static str, usize, usize)> {
    let r = Reader::new(text, lang.unwrap_or_else(|| guess_lang(text)));
    let (facts, weak) = r.facts_and_weak();
    answer_in(&r, text, &facts, &weak)
}

/// [`answer_at`] for a line whose facts are read already.
fn answer_in(r: &Reader, text: &str, facts: &[Fact], weak: &[Fact]) -> Option<(&'static str, usize, usize)> {
    let (toks, b) = (&r.toks, r.b);
    let mut found: Vec<(String, usize, usize)> = Vec::new();
    let mut explained = vec![false; toks.len()];
    let mut i = 0;
    // "we'll see", "we'll see and let you know"; not "we'll see the plan tomorrow", and not ہم مل کر دیکھتے ہیں
    let answers = |i: usize, n: usize| {
        let from = (0..=i).rev().find(|k| r.begins_part(*k)).unwrap_or(0);
        let to = (i + n..toks.len()).find(|k| r.begins_part(*k)).unwrap_or(toks.len());
        let and = toks.get(i + n).is_some_and(|t| b.words.and.contains(&t.word) || (r.lang == "ar" && arabic_prefixes(&t.word).iter().any(|(p, _)| *p == "و")));
        b.answer_alone.at(toks, i, false).is_none() || (i - from <= 2 && (to - (i + n) <= 1 || and))
    };
    // "yes, but", ولكن; never a word inside an hour or a number (خمسة إلا ربع)
    let is_but = |i: usize| {
        let (t, whole) = (&toks[i], |f: &Fact| f.kind != "not" && f.start <= toks[i].start as i64 && f.end >= toks[i].end as i64);
        let and = || r.lang == "ar" && t.word.strip_prefix(['و', 'ف']).is_some_and(|w| b.buts.contains(w));
        (b.but.at(toks, i, false).is_some() || and()) && !facts.iter().any(whole)
    };
    // إي, زين, خلاص: a part of the line for itself, or right in front of a "but"; طيب شو السعر asks
    let (short, beside, question) = &b.answer_short;
    let asked = || r.whole().question || toks.iter().any(|t| question.contains(&t.word));
    let is_short = |i: usize, n: usize| {
        let from = (0..=i).rev().find(|k| r.begins_part(*k)).unwrap_or(0);
        let to = (i + n..toks.len()).find(|k| r.begins_part(*k) || is_but(*k) || b.but_next.contains(&toks[*k].word)).unwrap_or(toks.len());
        (from..to).all(|k| (i..i + n).contains(&k) || beside.contains(&toks[k].word) || b.answer.at(toks, k, false).is_some()) && !asked()
    };
    while i < toks.len() {
        let hit = b.answer.at(toks, i, false).filter(|(_, n)| answers(i, *n)).map(|(hit, n)| (hit.name(), n));
        match hit.or_else(|| short.at(toks, i, false).filter(|(_, n)| is_short(i, *n)).map(|(_, n)| ("yes".to_string(), n))) {
            Some((hit, n)) => {
                found.push((hit, toks[i].start, toks[i + n - 1].end));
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
    let value = facts.iter().any(|f| matches!(f.kind.as_str(), "amount" | "percent" | "number" | "duration" | "time" | "date"))
        || weak.iter().any(|f| f.value.num().is_some_and(|v| v >= 100.0));
    let not = facts.iter().any(|f| f.kind == "not" && toks.iter().zip(&explained).any(|(t, known)| t.start as i64 == f.start && !known));
    let fine = (0..toks.len()).find(|n| accepts(*n)).filter(|_| value || (0..toks.len()).all(accepts)).map(|n| (toks[n].start, toks[n].end));
    let said = |x: &str| found.iter().find(|f| f.0 == x).map(|f| (f.1, f.2));
    // پر is "on" too: only right behind the yes or where a part of the line begins
    let but = (0..toks.len()).any(|k| is_but(k) || b.but_next.contains(&toks[k].word) && (r.begins_part(k) || k > 0 && explained[k - 1]));
    // جی ہاں پر آج نہیں: the no belongs to the "but" behind the yes
    if but && let Some(yes) = found.first().filter(|f| f.0 == "yes") {
        return Some(("not yet", yes.1, yes.2));
    }
    for word in ["not yet", "no"] {
        if let Some((start, end)) = said(word) {
            return Some((word, start, end));
        }
    }
    let (start, end) = said("yes").or(fine)?;
    let answer = match (not, said("yes").is_some()) {
        _ if but => "not yet",
        (false, _) => "yes",
        (true, true) => "not yet",
        (true, false) => "no",
    };
    Some((answer, start, end))
}

/// Urdu 'kal' is yesterday or tomorrow. The verb tells which one, first the verb of its own part of the line. None = ask,
/// do not guess. A line without a 'kal' gives its tense: پیر کو بات ہوئی تھی was a Monday that is over.
pub fn which_day(text: &str, lang: Option<&str>) -> Option<&'static str> {
    let lang = language(lang.unwrap_or_else(|| guess_lang(text)));
    let toks = tokens(text, lang);
    let kal = &lists().kal;
    let Some(k) = (0..toks.len()).find(|n| book(lang).day.at(&toks, *n, false).is_some_and(|(day, _)| day.name() == "kal")) else {
        let has = |k: &str| toks.iter().any(|t| kal[k].contains(&fold(&t.word, "ur")));
        return match (has("future"), has("past")) {
            (true, false) => Some("tomorrow"),
            (false, true) => Some("yesterday"),
            _ => None,
        };
    };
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

#[cfg(test)]
mod tests {
    use super::*;

    /// The lists are hash maps with another order on every start of the program. The answers must not depend on it: every row
    /// of the table, and every word of the number lists alone, before "log" (people) and money, and with one letter doubled.
    #[test]
    fn every_start_reads_the_same() {
        let table: J = serde_json::from_str(include_str!("../data/key_facts.json")).unwrap();
        for lang in LANGS {
            let mut lines: Vec<String> = table["read"].as_array().unwrap().iter().filter(|r| r["lang"] == lang).filter_map(|r| r["text"].as_str().map(String::from)).collect();
            let rows = lines.len();
            for list in number_words()["numbers"][lang].as_object().unwrap().values() {
                let words = list.as_object().map_or_else(|| strings(list), |map| map.keys().cloned().collect());
                for w in words {
                    let double: String = w.chars().enumerate().flat_map(|(n, c)| std::iter::repeat_n(c, if n == 1 { 2 } else { 1 })).collect();
                    lines.extend([w.clone(), format!("{w} log"), format!("{w} SAR"), format!("{double} log")]);
                }
            }
            assert!(rows > 50 && lines.len() > rows + 400, "{lang}: {rows} rows, {} lines", lines.len());
            let answers = |b: &'static Book| -> Vec<(Vec<Fact>, Vec<Fact>)> { lines.iter().map(|text| Reader::with(text, lang, b).facts_and_weak()).collect() };
            let first = answers(book(lang));
            for _ in 0..4 {
                let again = answers(Box::leak(Box::new(Book::new(lang))));
                for (text, (a, b)) in lines.iter().zip(first.iter().zip(&again)) {
                    assert_eq!(a, b, "{lang}: {text}");
                }
            }
        }
    }

    /// Nobody may stop the relay with a long line ("1 billion, 1 million, 1 thousand, 1 billion, ..."): the work grows with
    /// the line, whatever stands in it.
    #[test]
    fn a_long_line_is_no_trap() {
        const MOST: usize = 600;
        for lang in LANGS {
            let b = book(lang);
            let mut words: Vec<String> = ["5", "15", "0", "500", "1,000", "2027", "k", "a", "of", "at", "to", "not", "per", "%", "$"].map(String::from).to_vec();
            for l in [&b.words, &b.en] {
                let tables = [&l.value, &l.hundreds, &l.scale, &l.dual, &l.joined, &l.ordinal, &l.part_after, &l.prefix_part, &l.prefix_alone, &l.before_scale, &l.scale_before_money, &l.times];
                let sets = [&l.hundred, &l.weak, &l.and, &l.point, &l.less, &l.half, &l.quarter, &l.vague, &l.minus];
                for mut list in tables.iter().map(|t| t.keys().cloned().collect::<Vec<String>>()).chain(sets.iter().map(|t| t.iter().cloned().collect())) {
                    list.sort();
                    let step = list.len().div_ceil(6).max(1);
                    words.extend(list.into_iter().step_by(step));
                }
            }
            let mut seed: u64 = 7;
            let mut pick = |n: usize| {
                seed = seed.wrapping_mul(6_364_136_223_846_793_005).wrapping_add(1_442_695_040_888_963_407);
                (seed >> 33) as usize % n
            };
            let mut parts = vec!["1 billion, 1 million, 1 thousand, ".to_string(), "one million, two hundred thousand, ".into(), "one hundred minus one ".into()];
            parts.extend((0..60).map(|_| (0..=pick(6)).map(|_| format!("{}{}", words[pick(words.len())], [" ", " ", ", ", "-"][pick(4)])).collect()));
            for part in parts {
                let r = Reader::with(&part.repeat(120 / part.split(' ').count().max(1) + 1), lang, b);
                r.facts_and_weak();
                (0..r.toks.len()).for_each(|i| drop(r.number(i)));
                let each = r.looks.get() / r.toks.len().max(1);
                assert!(each < MOST, "{lang}: {each} looks for each word of {part:?}, again and again");
            }
        }
    }

    /// The same for one word again and again, as an engine that hangs writes it: ألفا ألفا ألفا. Every list of the table, so
    /// that a new one is not forgotten.
    #[test]
    fn one_word_again_and_again_is_no_trap() {
        fn lists(v: &J, out: &mut Vec<String>) {
            let mut words: Vec<String> = match v {
                J::Object(o) => o.keys().cloned().collect(),
                J::Array(a) => a.iter().filter_map(|x| x.as_str().map(String::from)).collect(),
                _ => return,
            };
            words.sort();
            let step = words.len().div_ceil(3).max(1);
            out.extend(words.into_iter().step_by(step));
            match v {
                J::Object(o) => o.values().for_each(|x| lists(x, out)),
                J::Array(a) => a.iter().for_each(|x| lists(x, out)),
                _ => {}
            }
        }
        let d: J = serde_json::from_str(crate::data::NUMBER_WORDS).unwrap();
        for lang in LANGS {
            let mut words = Vec::new();
            for part in [&d["numbers"][lang], &d["numbers"]["en"], &d["units"]] {
                lists(part, &mut words);
            }
            words.sort();
            words.dedup();
            assert!(words.len() > 150, "{lang}: {} words", words.len());
            for word in words {
                let each = |times: usize| {
                    let r = Reader::with(&format!("{word} ").repeat(times), lang, book(lang));
                    r.facts_and_weak();
                    (0..r.toks.len()).for_each(|i| drop(r.number(i)));
                    r.looks.get() / r.toks.len().max(1)
                };
                let (few, many) = (each(20), each(80));
                assert!(many <= 2 * few + 20, "{lang}: {word:?} needs {few} looks a word 20 times in a row, and {many} looks 80 times");
            }
        }
    }
}
