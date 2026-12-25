//! The word lists of `data/facts.json`, ready to look up: every phrase as its words in their simplest form.

use std::collections::{HashMap, HashSet};
use std::sync::OnceLock;

use madad_core::data::{number_words, strings};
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
        let rows = self.0.get(&words.get(k)?.word)?;
        let fits = |phrase: &[String]| phrase.iter().enumerate().all(|(n, w)| words.get(k + n).is_some_and(|t| t.word == *w));
        rows.iter().find(|(phrase, _)| fits(phrase)).map(|(phrase, value)| (value.clone(), phrase.len()))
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
    pub or: Phrases<()>,
    pub and: Phrases<()>,
    pub between: Phrases<()>,
    pub not_a_number: Phrases<()>,
    pub answers: Phrases<Answer>,
    /// The same, with the words a translation may use too.
    pub answers_in_translation: Phrases<&'static str>,
    /// "No problem", لا تشيل هم: a phrase with a "not" that another language may say without one.
    pub polite_not: Phrases<()>,
    pub but: Phrases<()>,
    pub if_: Phrases<()>,
    pub before_answer: Phrases<()>,
    pub after_answer: Phrases<()>,
    pub verbs: Phrases<()>,
    /// Words for money, percent and time as they stand beside a number.
    pub units: Phrases<()>,
    /// "zero" to "nine"
    pub digits: HashMap<String, char>,
}

pub(super) struct Lists {
    by_lang: HashMap<&'static str, Words>,
    /// The code of a country's money → the plain name first, then the signs that do not name the country.
    pub plain_money: Vec<(String, Vec<String>)>,
    /// Months that sound alike, weekdays that sound alike.
    pub alike: Vec<(String, Vec<Vec<Value>>)>,
}

impl Lists {
    /// A language without its own lists reads with the English ones, like the shared reader.
    pub fn of(&self, lang: &str) -> &Words {
        self.by_lang.get(lang).unwrap_or(&self.by_lang["en"])
    }
}

const ANSWERS: [&str; 3] = ["yes", "no", "not yet"];

pub(super) fn lists() -> &'static Lists {
    static LISTS: OnceLock<Lists> = OnceLock::new();
    LISTS.get_or_init(|| {
        let own: Value = serde_json::from_str(include_str!("../../data/facts.json")).expect("data/facts.json is JSON");
        Lists {
            by_lang: madad_core::key_facts::LANGS.into_iter().map(|lang| (lang, words(&own, lang))).collect(),
            plain_money: rows(&own["plain_money"]).map(|(code, v)| (code, strings(v).iter().map(|w| fold(w, "ar")).collect())).collect(),
            alike: rows(&own["sounds_alike"])
                .map(|(kind, sets)| (kind, sets.as_array().into_iter().flatten().filter_map(|s| s.as_array().cloned()).collect()))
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
            let answer = Answer { value, plain: is_plain, first: is_plain || first.contains(&words), god_willing: willing.contains(&words) };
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
    let mut digits = HashMap::new();
    for from in ["en", lang] {
        for (word, value) in rows(&shared["numbers"][from]["value"]) {
            if let Some(digit) = value.as_u64().filter(|v| *v <= 9).and_then(|v| char::from_digit(v as u32, 10)) {
                digits.insert(fold(&word, lang), digit);
            }
        }
    }
    Words {
        soft_before: of("soft_before"),
        soft_after: of("soft_after"),
        to: of("to"),
        or: of("or"),
        and: of("and"),
        between: of("between"),
        not_a_number: of("not_a_number"),
        answers: Phrases::new(answers, lang),
        answers_in_translation: Phrases::new(in_translation, lang),
        polite_not: phrases(["words", "alone"].iter().flat_map(|list| strings(&shared["meaning"]["polite_not"][*list])).collect()),
        but: of("but"),
        if_: of("if"),
        before_answer: of("before_answer"),
        after_answer: of("after_answer"),
        verbs: of("verbs"),
        units: phrases(beside),
        digits,
    }
}
