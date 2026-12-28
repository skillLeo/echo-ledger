//! The word lists of `data/facts.json`, ready to look up: every phrase as its words in their simplest form.

use std::collections::{HashMap, HashSet};
use std::sync::OnceLock;

use madad_core::data::{number_words, strings};
use madad_core::key_facts::arabic_prefixes;
use madad_core::text::{Token, fold, tokens};
use serde_json::Value;

/// Phrases of one language, by their first word, the longest first, each with what it stands for.
pub(super) struct Phrases<T>(HashMap<String, Vec<(Vec<String>, T)>>);

impl<T: Clone> Phrases<T> {
    fn new(list: impl IntoIterator<Item = (String, T)>, lang: &str) -> Self {
        let mut by_first: HashMap<String, Vec<(Vec<String>, T)>> = HashMap::new();
        for (phrase, value) in list {
            let words: Vec<String> = tokens(&phrase, lang).into_iter().map(|t| t.word).collect();
            if let Some(first) = words.first() {
                by_first.entry(first.clone()).or_default().push((words, value));
            }
        }
        for rows in by_first.values_mut() {
            rows.sort_by_key(|(words, _)| std::cmp::Reverse(words.len()));
        }
        Phrases(by_first)
    }

    /// The longest phrase that starts at word `k`, and how many words it takes.
    pub fn at(&self, words: &[Token], k: usize) -> Option<(T, usize)> {
        self.starting(&words.get(k)?.word, words, k)
    }

    /// The same with another form of word `k`.
    fn starting(&self, first: &str, words: &[Token], k: usize) -> Option<(T, usize)> {
        let rows = self.0.get(first)?;
        let fits = |phrase: &[String]| phrase.iter().enumerate().skip(1).all(|(n, w)| words.get(k + n).is_some_and(|t| t.word == *w));
        rows.iter().find(|(phrase, _)| fits(phrase)).map(|(phrase, value)| (value.clone(), phrase.len()))
    }

    /// Whether one of them stands anywhere, also with an 's or behind a letter that Arabic writes in one piece with it: وأكثر.
    pub fn is_in(&self, words: &[Token]) -> bool {
        words.iter().enumerate().any(|(k, word)| {
            let is_one = |first: &str| self.starting(first, words, k).is_some();
            is_one(&word.word) || word.word.strip_suffix("'s").is_some_and(is_one) || arabic_prefixes(&word.word).iter().any(|(_, rest)| is_one(rest))
        })
    }

    /// Those that are one word.
    fn single(&self) -> impl Iterator<Item = &String> {
        self.0.iter().filter(|(_, rows)| rows.iter().any(|(words, _)| words.len() == 1)).map(|(first, _)| first)
    }

    /// The longest phrase that ends just before word `k`.
    pub fn before(&self, words: &[Token], k: usize) -> Option<(T, usize)> {
        (1..=4.min(k)).rev().find_map(|n| self.at(words, k - n).filter(|(_, len)| *len == n))
    }
}

/// Which answer a phrase gives, and where in a sentence it counts.
#[derive(Clone, Copy, PartialEq, Eq)]
pub(super) struct Answer {
    /// "yes", "no" or "not yet"
    pub value: &'static str,
    /// It is a yes also with other words right behind it: "Yes I can."
    pub first: bool,
    /// A word that is only ever a yes, so that a question behind it changes nothing: "Yes can you send it?"
    pub plain: bool,
    pub god_willing: bool,
}

/// The lists of one language.
pub(super) struct Words {
    pub soft_before: Phrases<()>,
    pub soft_after: Phrases<()>,
    pub to: Phrases<()>,
    pub and: Phrases<()>,
    pub between: Phrases<()>,
    pub or: Phrases<()>,
    pub answers: Phrases<Answer>,
    /// The same, with the words a translation may use too.
    pub answers_in_translation: Phrases<&'static str>,
    pub praise: Phrases<()>,
    pub but: Phrases<()>,
    pub if_: Phrases<()>,
    pub before_answer: Phrases<()>,
    pub after_answer: Phrases<()>,
    pub verbs: Phrases<()>,
    /// Beside a number of days: "in two days", "two days from now".
    pub ahead_before: Phrases<()>,
    pub ahead_after: Phrases<()>,
    /// "Two days ago", "قبل يومين".
    pub back_before: Phrases<()>,
    pub back_after: Phrases<()>,
    /// Words for money, percent and time as they stand beside a number.
    pub units: Phrases<()>,
    /// "At least", "more than", and "before", "after": all that a translation can turn round, of every language.
    pub limits: Phrases<()>,
    pub deadlines: Phrases<()>,
    counted: Counted,
}

/// What people count: some words of a language, and the ends of its plurals.
#[derive(Default)]
pub(super) struct Counted {
    words: HashSet<String>,
    ends: Vec<String>,
    /// So many letters a word has at least when only its end says it.
    min: usize,
    not: HashSet<String>,
}

impl Counted {
    fn new(list: &Value, lang: &str) -> Self {
        let folded = |name: &str| strings(&list[name]).iter().map(|word| fold(word, lang)).collect();
        let min = list["min"].as_u64().and_then(|min| usize::try_from(min).ok()).unwrap_or(0);
        Counted { words: folded("words"), ends: strings(&list["ends"]).iter().map(|end| fold(end, lang)).collect(), min, not: folded("not") }
    }

    fn contains(&self, word: &str) -> bool {
        let has_end = || word.chars().count() >= self.min && self.ends.iter().any(|end| word.ends_with(end.as_str()));
        self.words.contains(word) || (has_end() && !self.not.contains(word))
    }
}

pub(super) struct Lists {
    by_lang: HashMap<&'static str, Words>,
    /// The single words of all languages that stand beside any number and say nothing about what it is for: a coin, "to", "about", "yes".
    small: HashSet<String>,
    /// The code of a country's money → the plain name first, then the signs that do not name the country.
    pub plain_money: Vec<(String, Vec<String>)>,
    /// A word → the month it names.
    pub months: HashMap<String, u8>,
    /// Beside these a number up to 12 can be an hour: "at 3", "تین سے".
    pub hour_before: HashSet<String>,
    pub hour_after: HashSet<String>,
    /// "one" to "twelve"
    pub hours: HashMap<String, u8>,
}

impl Lists {
    /// A language without its own lists reads with the English ones, like the shared reader.
    pub fn of(&self, lang: &str) -> &Words {
        self.by_lang.get(lang).unwrap_or(&self.by_lang["en"])
    }
}

impl Lists {
    /// Whether a word is such a small one, also with an 's or behind a letter that Arabic writes in one piece with it.
    pub fn is_small(&self, word: &str) -> bool {
        ["ar", "ur"].into_iter().map(|lang| fold(word, lang)).any(|word| {
            let is_one = |word: &str| self.small.contains(word);
            is_one(&word) || word.strip_suffix("'s").is_some_and(is_one) || arabic_prefixes(&word).iter().any(|(_, rest)| is_one(rest))
        })
    }

    /// Whether a word is something that people count, "pages" and کرسیاں, by the list of the shared reader.
    pub fn is_counted(&self, word: &str) -> bool {
        !["works", "sounds", "thanks", "boss"].contains(&word) && self.by_lang.values().any(|words| words.counted.contains(word))
    }

    /// Whether a word is "and", or begins with it as Arabic writes it.
    pub fn is_and(&self, word: &str, lang: &str) -> bool {
        self.by_lang.values().any(|words| words.and.single().any(|and| and == word)) || (lang.starts_with("ar") && word.starts_with('و') && word.chars().count() > 3)
    }
}

fn small(words: &Words) -> impl Iterator<Item = String> {
    let lists = [
        &words.units, &words.verbs, &words.soft_before, &words.soft_after, &words.to, &words.and, &words.or, &words.between, &words.but, &words.if_, &words.praise,
    ];
    lists.into_iter().flat_map(Phrases::single).chain(words.answers.single()).cloned()
}

const ANSWERS: [&str; 3] = ["yes", "no", "not yet"];

pub(super) fn lists() -> &'static Lists {
    static LISTS: OnceLock<Lists> = OnceLock::new();
    LISTS.get_or_init(|| {
        let own: Value = serde_json::from_str(include_str!("../../data/facts.json")).expect("data/facts.json is JSON");
        let shared = number_words();
        let simple = |list: &Value| strings(list).into_iter().map(|w| fold(&w, "ar")).collect::<HashSet<String>>();
        let by_lang: HashMap<&'static str, Words> = madad_core::key_facts::LANGS.into_iter().map(|lang| (lang, words(&own, lang))).collect();
        Lists {
            small: by_lang.values().flat_map(small).collect(),
            by_lang,
            plain_money: rows(&own["plain_money"]).map(|(code, v)| (code, strings(v).iter().map(|w| fold(w, "ar")).collect())).collect(),
            months: rows(&shared["when"]["month"])
                .flat_map(|(k, words)| simple(words).into_iter().filter_map(move |w| Some((w, k.parse().ok()?))))
                .collect(),
            hour_before: simple(&shared["units"]["clock_plain"]["before"]),
            hour_after: simple(&shared["units"]["clock_plain"]["after"]),
            hours: madad_core::key_facts::LANGS
                .iter()
                .flat_map(|lang| rows(&shared["numbers"][lang]["value"]))
                .filter_map(|(w, v)| Some((fold(&w, "ar"), u8::try_from(v.as_u64()?).ok().filter(|v| (1..=12).contains(v))?)))
                .collect(),
        }
    })
}

fn rows(table: &Value) -> impl Iterator<Item = (String, &Value)> {
    table.as_object().into_iter().flatten().map(|(k, v)| (k.clone(), v))
}

fn words(own: &Value, lang: &'static str) -> Words {
    let phrases = |list: Vec<String>| Phrases::new(list.into_iter().map(|p| (p, ())), lang);
    let of = |name: &str| phrases(strings(&own[name][lang]));
    let simple = |list: &Value| -> HashSet<Vec<String>> {
        strings(list).iter().map(|p| tokens(p, lang).into_iter().map(|t| t.word).collect()).collect()
    };
    let shared = number_words();
    let (plain, first, willing) = (simple(&own["yes"][lang]), simple(&own["also_first"][lang]), simple(&own["god_willing"][lang]));
    let mut answers = Vec::new();
    let mut in_translation = Vec::new();
    for value in ANSWERS {
        for phrase in strings(&shared["meaning"]["answer"][value]) {
            let words: Vec<String> = tokens(&phrase, lang).into_iter().map(|t| t.word).collect();
            let is_plain = plain.contains(&words);
            let answer =
                Answer { value, plain: is_plain, first: is_plain || first.contains(&words), god_willing: willing.contains(&words) };
            in_translation.push((phrase.clone(), value));
            answers.push((phrase, answer));
        }
        in_translation.extend(strings(&own["in_translation"][value][lang]).into_iter().map(|p| (p, value)));
    }
    let units = &shared["units"];
    let mut beside: Vec<String> = strings(&units["percent"]);
    for table in ["currency", "duration"] {
        beside.extend(rows(&units[table]).flat_map(|(_, words)| strings(words)));
    }
    let meaning = &shared["meaning"];
    let limits = meaning["limits"]["groups"].as_array().into_iter().flatten().flat_map(|group| strings(&group["words"]));
    let deadlines = meaning["turned"]["pairs"].as_array().into_iter().flatten().filter_map(Value::as_array).flatten().flat_map(strings);
    Words {
        counted: Counted::new(&shared["numbers"][lang]["counted"], lang),
        limits: phrases(limits.collect()),
        deadlines: phrases(deadlines.collect()),
        soft_before: of("soft_before"),
        soft_after: of("soft_after"),
        to: of("to"),
        and: of("and"),
        between: of("between"),
        or: of("or"),
        answers: Phrases::new(answers, lang),
        answers_in_translation: Phrases::new(in_translation, lang),
        praise: of("praise"),
        but: of("but"),
        if_: of("if"),
        before_answer: of("before_answer"),
        after_answer: of("after_answer"),
        verbs: of("verbs"),
        ahead_before: of("ahead_before"),
        ahead_after: of("ahead_after"),
        back_before: of("back_before"),
        back_after: of("back_after"),
        units: phrases(beside),
    }
}
