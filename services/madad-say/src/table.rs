//! The two tables of this crate, compiled in and read once: `data/sentences.json` (every sentence and every word that code writes)
//! and `data/words.json` (every word the check looks for).

use std::collections::{BTreeMap, HashMap, HashSet};
use std::sync::OnceLock;

use madad_core::data::{number_words, strings};
use madad_core::text::fold;
use serde::Deserialize;
use serde_json::Value as J;

use crate::input::{Lang, Names};
use crate::view::Word;

/// One thing for each language.
#[derive(Deserialize)]
pub(crate) struct Tri<T> {
    pub en: T,
    pub ar: T,
    pub ur: T,
}

impl<T> Tri<T> {
    pub fn get(&self, lang: Lang) -> &T {
        match lang {
            Lang::En => &self.en,
            Lang::Ar => &self.ar,
            Lang::Ur => &self.ur,
        }
    }
}

type Forms = Tri<Vec<String>>;

#[derive(Deserialize)]
pub(crate) struct DateForm {
    pub en: String,
    pub ar: String,
    pub ur: String,
    pub first: Tri<String>,
}

#[derive(Deserialize)]
pub(crate) struct Big {
    pub million: Million,
    pub lakh: String,
    pub crore: String,
    pub thousand: String,
}

#[derive(Deserialize)]
pub(crate) struct Million {
    pub en: String,
    pub ar: Vec<String>,
}

#[derive(Deserialize)]
pub(crate) struct On {
    pub date: Tri<String>,
    pub today: Tri<String>,
    pub call: Tri<String>,
}

#[derive(Deserialize)]
pub(crate) struct Noun {
    pub the: String,
    pub plain: String,
    pub small: String,
}

/// `one` or `many`: Urdu verbs and English "has" follow the number of what is counted.
#[derive(Deserialize)]
pub(crate) struct Count {
    pub one: String,
    pub many: String,
}

impl Count {
    pub fn get(&self, many: bool) -> &str {
        if many { &self.many } else { &self.one }
    }
}

#[derive(Deserialize)]
pub(crate) struct Row {
    pub key: String,
    pub check: u8,
    /// What must be there, and with `!` what must not.
    pub when: String,
    pub needs_native_check: String,
    #[serde(flatten)]
    pub text: Tri<String>,
}

/// The sentences of a read back. `points` has for each kind of value the form for a name in the letters of the language, and behind it
/// the one for a name in Latin letters.
#[derive(Deserialize)]
pub(crate) struct ReadBackForms {
    pub needs_native_check: String,
    pub start: Tri<String>,
    pub end: Tri<String>,
    /// The English name "Go live" inside a sentence.
    pub go_live: String,
    pub is: Tri<Count>,
    pub points: BTreeMap<String, Tri<Vec<String>>>,
    /// For a name that says itself what its value is: "Delivery date".
    pub itself: Tri<String>,
    pub itself_words: String,
    /// "Included", "not included" and "separate price" as people write them, in all three languages.
    pub sorts: BTreeMap<String, Vec<String>>,
}

#[derive(Deserialize)]
pub(crate) struct Sentences {
    pub money: BTreeMap<String, Forms>,
    pub money_code: BTreeMap<String, String>,
    pub per: BTreeMap<String, Tri<String>>,
    pub length: BTreeMap<String, Forms>,
    pub weekday: BTreeMap<String, Tri<String>>,
    pub month: Vec<Tri<String>>,
    pub date: DateForm,
    pub time: Tri<Vec<(u32, String)>>,
    pub time_on: Tri<String>,
    pub big: Big,
    pub on: On,
    pub country: BTreeMap<String, Tri<String>>,
    pub eid: Names,
    pub noun: Noun,
    pub go_live: BTreeMap<String, String>,
    pub deal: BTreeMap<String, Tri<String>>,
    pub deal_only: Tri<String>,
    pub set: Count,
    pub own_price: Count,
    pub read_back: ReadBackForms,
    pub sentences: Vec<Row>,
}

pub(crate) fn sentences() -> &'static Sentences {
    static TABLE: OnceLock<Sentences> = OnceLock::new();
    TABLE.get_or_init(|| serde_json::from_str(include_str!("../data/sentences.json")).expect("data/sentences.json is valid"))
}

/// One simple form of a word for comparing, the same for all three languages.
pub(crate) fn plain(word: &str) -> String {
    fold(word, "ar")
}

// ---------------------------------------------------------------- phrases

enum Slot {
    /// Up to so many words of any kind.
    Gap(usize),
    /// One of these words; `true`: with any ending.
    One(Vec<(String, bool)>),
    /// The same, or none.
    Maybe(Vec<(String, bool)>),
    /// `#`: a value of the sentence, all its words; `#day`: only a day or a time; `#ours`: only one that is not just the wish of the
    /// other side; `@`: a name that is allowed; or one of these words. `true`: or none. Only `cover` knows them.
    Is(Known, Vec<(String, bool)>, bool),
}

/// What a word is without any phrase, and what a phrase asks for.
#[derive(Clone, Copy, PartialEq, Eq)]
pub(crate) struct Known(u8);

impl Known {
    /// Nothing explains it.
    pub const NO: Known = Known(0);
    pub const VALUE: Known = Known(1);
    pub const DAY: Known = Known(2);
    pub const OURS: Known = Known(4);
    pub const NAME: Known = Known(8);
    /// Nobody has to explain it, but no phrase asks for it either.
    pub const FINE: Known = Known(16);

    pub fn and(self, more: Known, there: bool) -> Known {
        if there { Known(self.0 | more.0) } else { self }
    }

    fn is(self, asked: Known) -> bool {
        self.0 & asked.0 != 0
    }
}

pub(crate) struct Phrase(Vec<Slot>);

impl Phrase {
    fn new(text: &str) -> Phrase {
        let sign = |w: &str| match w {
            "#" => Some(Known::VALUE),
            "#day" => Some(Known::DAY),
            "#ours" => Some(Known::OURS),
            "@" => Some(Known::NAME),
            _ => None,
        };
        let any = |s: &str| {
            let list = s.split('|').filter(|w| sign(w).is_none());
            list.map(|w| w.strip_suffix('*').map_or((plain(w), false), |stem| (plain(stem), true))).collect()
        };
        let slot = |s: &str| {
            let (list, maybe) = s.strip_suffix('?').map_or((s, false), |s| (s, true));
            match (s, list.split('|').find_map(sign)) {
                ("_", _) => Slot::Gap(3),
                ("__", _) => Slot::Gap(12),
                (_, Some(known)) => Slot::Is(known, any(list), maybe),
                _ if maybe => Slot::Maybe(any(list)),
                _ => Slot::One(any(list)),
            }
        };
        Phrase(text.split_whitespace().map(slot).collect())
    }

    /// The end of the phrase when it stands at word `i`, not going past `to`.
    pub fn at(&self, words: &[Word], i: usize, to: usize) -> Option<usize> {
        ends(&self.0, words, i, to)
    }
}

fn is_one(any: &[(String, bool)], words: &[Word], i: usize, to: usize) -> bool {
    i < to && any.iter().any(|(w, open)| words[i].is(w, *open))
}

/// Every end that these slots can have from word `i` on.
fn every_end(slots: &[Slot], words: &[Word], known: &[Known], i: usize, to: usize, found: &mut impl FnMut(usize)) {
    match slots.split_first() {
        None => found(i),
        Some((Slot::Gap(most), rest)) => (i..=(i + most).min(to)).for_each(|n| every_end(rest, words, known, n, to, found)),
        Some((Slot::Is(what, any, maybe), rest)) => {
            (i..to).take_while(|&k| known[k].is(*what)).for_each(|k| every_end(rest, words, known, k + 1, to, found));
            if is_one(any, words, i, to) {
                every_end(rest, words, known, i + 1, to, found);
            }
            if *maybe {
                every_end(rest, words, known, i, to, found);
            }
        }
        Some((Slot::One(any) | Slot::Maybe(any), rest)) if is_one(any, words, i, to) => {
            every_end(rest, words, known, i + 1, to, found);
            if let Slot::Maybe(_) = slots[0] {
                every_end(rest, words, known, i, to, found);
            }
        }
        Some((Slot::One(_), _)) => {}
        Some((Slot::Maybe(_), rest)) => every_end(rest, words, known, i, to, found),
    }
}

/// Do these phrases, one behind the other, take in every word of `from..to`? `known` says for each word what it is without them.
/// A word of `risky` can only stand in a phrase of `strict`: "price" and "less" are harmless beside the agreed value, and nowhere else.
pub(crate) fn cover(plain: &[&Phrases], strict: &[&Phrases], risky: &Phrases, lang: Lang, words: &[Word], (from, to): (usize, usize), known: &[Known]) -> bool {
    let all = |tables: &[&Phrases], i: usize, found: &mut dyn FnMut(usize)| {
        for p in tables.iter().flat_map(|t| t.of(lang.code())) {
            every_end(&p.0, words, known, i, to, &mut |end| found(end));
        }
    };
    let is_risky = |i: &usize| {
        let mut yes = false;
        all(&[risky], *i, &mut |_| yes = true);
        yes && known[*i] == Known::NO
    };
    let mut reached = vec![false; to - from + 1];
    reached[0] = true;
    for i in from..to {
        if !reached[i - from] {
            continue;
        }
        if known[i] != Known::NO {
            reached[i + 1 - from] = true;
        }
        let stop = (i..to).find(is_risky).unwrap_or(to);
        all(plain, i, &mut |end| reached[end - from] |= end <= stop);
        all(strict, i, &mut |end| reached[end - from] = true);
    }
    reached[to - from]
}

fn ends(slots: &[Slot], words: &[Word], i: usize, to: usize) -> Option<usize> {
    match slots.split_first() {
        None => Some(i),
        Some((Slot::Is(..), _)) => None,
        Some((Slot::Gap(most), rest)) => (i..=(i + most).min(to)).find_map(|n| ends(rest, words, n, to)),
        Some((Slot::One(any), rest)) => is_one(any, words, i, to).then(|| ends(rest, words, i + 1, to)).flatten(),
        Some((Slot::Maybe(any), rest)) => is_one(any, words, i, to).then(|| ends(rest, words, i + 1, to)).flatten().or_else(|| ends(rest, words, i, to)),
    }
}

/// The phrases of one table, by language.
pub(crate) struct Phrases(HashMap<String, Vec<Phrase>>);

impl Phrases {
    fn new(table: &J) -> Phrases {
        Phrases(table.as_object().into_iter().flatten().map(|(lang, list)| (lang.clone(), strings(list).iter().map(|p| Phrase::new(p)).collect())).collect())
    }

    /// The phrases of another table too, when they have more than one word.
    fn add(&mut self, table: &J) {
        for (lang, list) in table.as_object().into_iter().flatten() {
            let more = strings(list).into_iter().filter(|p| p.contains(' ')).map(|p| Phrase::new(&p));
            self.0.entry(lang.clone()).or_default().extend(more);
        }
    }

    fn of(&self, lang: &str) -> &[Phrase] {
        self.0.get(lang).map(Vec::as_slice).unwrap_or_default()
    }

    /// The longest phrase of this language that stands at word `i`.
    pub fn at(&self, lang: Lang, words: &[Word], i: usize, to: usize) -> Option<usize> {
        self.of(lang.code()).iter().filter_map(|p| p.at(words, i, to)).max()
    }

    /// Every place in `from..to` where a phrase stands.
    pub fn all(&self, lang: Lang, words: &[Word], from: usize, to: usize) -> Vec<(usize, usize)> {
        (from..to).filter_map(|i| self.at(lang, words, i, to).map(|end| (i, end))).collect()
    }

    pub fn any(&self, lang: Lang, words: &[Word], from: usize, to: usize) -> bool {
        (from..to).any(|i| self.of(lang.code()).iter().any(|p| p.at(words, i, to).is_some()))
    }

    /// The same with the phrases for Urdu in Latin letters.
    pub fn any_roman(&self, words: &[Word], from: usize, to: usize) -> bool {
        (from..to).any(|i| self.of("ur-Latn").iter().any(|p| p.at(words, i, to).is_some()))
    }
}

// ---------------------------------------------------------------- the words of the check

macro_rules! words_of_the_check {
    ($($name:ident),* $(,)?) => {
        /// The tables of phrases in `data/words.json`.
        pub(crate) const TABLES: &[&str] = &[$(stringify!($name)),*];

        pub(crate) struct Words {
            $(pub $name: Phrases,)*
            /// First names and places: only when they were allowed.
            pub names: HashMap<Lang, HashSet<String>>,
            /// Latin words that need nobody's leave: VAT, WhatsApp, Arabic.
            pub proper: HashSet<String>,
            /// "not" in every form.
            pub not: HashMap<Lang, HashSet<String>>,
            /// Number words of the shared reader.
            pub number: Tri<HashSet<String>>,
            /// Words that count or multiply and that the reader does not know: "twice", "third", چند.
            pub number_more: Tri<HashSet<String>>,
            /// Only in exactly these letters: چھٹے is "sixth", چھٹی mostly "a day off".
            pub number_exact: HashSet<String>,
            pub number_fine: HashMap<Lang, HashSet<String>>,
            /// Zero to nine, for a number said digit by digit.
            pub digit: Tri<HashMap<String, u32>>,
            /// The same words of all languages, also of Urdu in Latin letters.
            pub any_digit: HashSet<String>,
            pub month: HashMap<String, u32>,
            /// A unit alone that says "one": شهر, مہینے. The words of `ar_after` do so only after a word for time, for أي يوم is "which day".
            pub one_unit: HashMap<String, HashMap<String, String>>,
            /// First, second, third and so on, as they stand in a date.
            pub ordinal: Forms,
            pub generic: HashSet<String>,
            pub in_order: HashSet<String>,
            /// What a point is called by although a guard looks for it, and the words of a name that is a sentence.
            pub called: HashSet<String>,
            pub acts: HashSet<String>,
            /// What people count: pages, pictures. And English words behind a number that end with s and are none.
            pub counted: HashSet<String>,
            pub counted_fine: HashSet<String>,
            /// What people buy and sell: only when it was allowed by its name.
            pub things: HashSet<String>,
            pub for_fine: HashSet<String>,
            /// The words around a name that tell nothing alone: for, the, کے.
            pub small: HashSet<String>,
            pub adjective: HashSet<String>,
            pub urdu: HashSet<String>,
            pub arabic: HashSet<String>,
            pub known: HashSet<String>,
            pub money: HashSet<String>,
        }

        impl Words {
            fn read(d: &J) -> Words {
                let mut out = Words {
                    $($name: Phrases::new(&d[stringify!($name)]),)*
                    names: Lang::ALL.iter().map(|l| (*l, set(&d["names"][l.code()]).into_iter().chain(set(&d["places"][l.code()])).map(|w| bare(&w).to_string()).collect())).collect(),
                    proper: set(&d["proper"]),
                    not: Lang::ALL.iter().map(|l| (*l, set(&d["not"][l.code()]))).collect(),
                    number: Tri { en: numbers("en"), ar: numbers("ar"), ur: numbers("ur") },
                    number_more: Tri { en: set(&d["number"]["en"]), ar: set(&d["number"]["ar"]), ur: urdu_set(&d["number"]["ur"]) },
                    number_exact: d["number_exact"].as_str().unwrap_or_default().split_whitespace().map(str::to_string).collect(),
                    number_fine: Lang::ALL.iter().map(|l| (*l, set(&d["number_fine"][l.code()]))).collect(),
                    digit: Tri { en: digits("en"), ar: digits("ar"), ur: digits("ur") },
                    any_digit: ["en", "ar", "ur", "ur-Latn"].into_iter().flat_map(digits).map(|(word, _)| word).collect(),
                    month: months(),
                    one_unit: d["one_unit"].as_object().into_iter().flatten().map(|(lang, t)| (lang.clone(), by_word(t))).collect(),
                    ordinal: Tri { en: strings(&d["ordinal"]["en"]), ar: strings(&d["ordinal"]["ar"]), ur: strings(&d["ordinal"]["ur"]) },
                    generic: set(&d["generic"]).iter().map(|w| bare(w).to_string()).collect(),
                    in_order: set(&d["in_order"]),
                    called: set(&d["called"]),
                    acts: set(&d["acts"]),
                    counted: set(&d["counted"]).iter().map(|w| bare(w).to_string()).collect(),
                    counted_fine: set(&d["counted_fine"]),
                    things: things(d),
                    for_fine: Lang::ALL.iter().flat_map(|l| set(&d["for_fine"][l.code()])).collect(),
                    small: Lang::ALL.iter().flat_map(|l| set(&d["small"][l.code()])).collect(),
                    adjective: sentences().noun.small.split_whitespace().map(plain).collect(),
                    urdu: set(&d["urdu"]),
                    arabic: set(&d["arabic"]),
                    known: d["known"].as_array().into_iter().flatten().flat_map(set).collect(),
                    money: money(),
                };
                // "ما زال" is no "not" for the shared reader, and so not here.
                out.not_a_not.add(&number_words()["meaning"]["negation_skip"]);
                out
            }
        }
    };
}

words_of_the_check!(
    limit, typed_calm, typed_limit, undo, gives_in, gives_in_fine, about_fine, today_fine, yes_first, yes_alone, praise_first, praise_alone, yes_any, yes_day, promise, promise_fine, promise_calm, can, can_fine, tone,
    about_us, agreed, you_said, asks_why, wants, others, keep, earlier, off, less, more, less_than, more_than, gap, everything, both_fine, settled, ahead, tax, soft_before, soft_after, day_before, day_after, long_before, long_after, your_time, my_time, include, include_with,
    apart, without, or, and, not_a_not, what, not_sure, not_heard, not_clear, doubt, maybe, asks, vague_day, title, title_after, title_free, per_piece, tag, link, offers, calm, calm_ask, calm_not, risky, strict, strict_ask,
    you_gave, takes, which, asks_which, it, keeps_deal, same, holds
);

pub(crate) const WORDS: &str = include_str!("../data/words.json");

pub(crate) fn words() -> &'static Words {
    static TABLE: OnceLock<Words> = OnceLock::new();
    TABLE.get_or_init(|| Words::read(&serde_json::from_str(WORDS).expect("data/words.json is valid")))
}

/// `{"week": "أسبوع أسبوعا"}`: each word with its key.
fn by_word(table: &J) -> HashMap<String, String> {
    table.as_object().into_iter().flatten().flat_map(|(key, all)| set(all).into_iter().map(move |w| (w, key.clone()))).collect()
}

/// The words of a text with spaces, in their simple form.
fn set(text: &J) -> HashSet<String> {
    text.as_str().unwrap_or_default().split_whitespace().map(plain).collect()
}

/// Without the Arabic "the".
pub(crate) fn bare(word: &str) -> &str {
    word.strip_prefix("ال").filter(|w| w.chars().count() >= 2).unwrap_or(word)
}

/// The English ones are the nouns that `data/sentences.json` knows.
fn things(d: &J) -> HashSet<String> {
    let noun = &sentences().noun;
    let generic = set(&d["generic"]);
    let english = J::from(format!("{} {}", noun.the, noun.plain));
    let all = [&english, &d["things"]["ar"], &d["things"]["ur"]].into_iter().flat_map(set);
    all.filter(|w| !generic.contains(w)).collect()
}

/// Urdu keeps آ apart: آٹھ is eight, اٹھ is "get up".
fn urdu_set(text: &J) -> HashSet<String> {
    text.as_str().unwrap_or_default().split_whitespace().map(|w| fold(w, "ur")).collect()
}

/// Every word that is a number or a part of one for the shared reader.
fn numbers(lang: &str) -> HashSet<String> {
    let own = if lang == "ur" { "ur" } else { "ar" };
    let src = &number_words()["numbers"][lang];
    let mut out = HashSet::new();
    for key in ["value", "hundreds", "scale", "dual_scale", "joined_scale", "part_after", "prefix_part", "before_scale", "prefix_alone", "times"] {
        out.extend(src[key].as_object().into_iter().flatten().map(|(w, _)| fold(w, own)));
    }
    for key in ["hundred", "half", "quarter"] {
        out.extend(strings(&src[key]).iter().map(|w| fold(w, own)));
    }
    out
}

fn digits(lang: &str) -> HashMap<String, u32> {
    let own = if lang == "ur" { "ur" } else { "ar" };
    let one = |(w, v): (&String, &J)| v.as_f64().filter(|v| v.fract() == 0.0 && *v <= 9.0).map(|v| (fold(w, own), v as u32));
    number_words()["numbers"][lang]["value"].as_object().into_iter().flatten().filter_map(one).collect()
}

fn months() -> HashMap<String, u32> {
    let one = |(n, words): (&String, &J)| -> Vec<(String, u32)> { n.parse::<u32>().map(|n| strings(words).iter().map(|w| (plain(w), n)).collect()).unwrap_or_default() };
    number_words()["when"]["month"].as_object().into_iter().flatten().flat_map(one).collect()
}

/// The words for money that are one word: "riyals", "SAR", "$".
fn money() -> HashSet<String> {
    let lists = number_words()["units"]["currency"].as_object().into_iter().flatten().flat_map(|(_, words)| strings(words));
    lists.filter(|w| !w.trim().contains(' ')).map(|w| plain(&w)).collect()
}
