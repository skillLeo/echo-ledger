//! Finds the phrases of a table in a text. Every word is compared in its folded form (`madad_core::text::fold`), so
//! spelling forms, marks and capitals do not count. An Arabic word may carry "and", "the", "in" or "for" in front, and
//! an English one "'s" behind.

use std::collections::HashMap;

use madad_core::key_facts::arabic_prefixes;
use madad_core::text;

/// Arabic, Urdu and English words are all folded in one way here, whatever the language of the text is.
const FOLD: &str = "ar";

/// A word of a text, with every form it is looked up in: as it is written first.
#[derive(Clone, Debug)]
pub(crate) struct Word {
    pub raw: String,
    pub forms: Vec<String>,
    /// Characters, as the positions of a fact.
    pub start: usize,
    pub end: usize,
    /// What stands between the word before and this one.
    pub gap: String,
}

impl Word {
    pub fn is(&self, word: &str) -> bool {
        self.forms.iter().any(|f| f == word)
    }
}

pub(crate) fn words(text: &str) -> Vec<Word> {
    text::tokens(text, FOLD)
        .into_iter()
        .map(|t| {
            let mut forms = vec![t.word.clone()];
            if let Some(owner) = t.word.strip_suffix("'s") {
                forms.push(owner.to_owned());
            }
            if text::arabic_letters(&t.word) {
                forms.extend(arabic_prefixes(&t.word).into_iter().map(|(_, rest)| rest));
            }
            Word { raw: t.text, forms, start: t.start, end: t.end, gap: t.gap }
        })
        .collect()
}

/// A phrase that was found: the words `from..to`.
#[derive(Clone, Debug)]
pub(crate) struct Hit<T> {
    pub what: T,
    pub from: usize,
    pub to: usize,
}

#[derive(Debug)]
pub(crate) struct Book<T> {
    by_first: HashMap<String, Vec<(Vec<String>, T)>>,
}

impl<T: Clone> Book<T> {
    pub fn new() -> Self {
        Book { by_first: HashMap::new() }
    }

    pub fn add(&mut self, phrase: &str, what: T) {
        let key: Vec<String> = text::tokens(phrase, FOLD).into_iter().map(|t| t.word).collect();
        if let Some(first) = key.first() {
            self.by_first.entry(first.clone()).or_default().push((key, what));
        }
    }

    pub fn add_all<'a>(&mut self, phrases: impl IntoIterator<Item = &'a String>, what: T) {
        for phrase in phrases {
            self.add(phrase, what.clone());
        }
    }

    /// From left to right, the longest phrase at every place; with all its meanings, when it has several ("how much").
    pub fn scan(&self, words: &[Word]) -> Vec<Hit<T>> {
        let mut hits = Vec::new();
        let mut at = 0;
        while at < words.len() {
            let mut best: (usize, Vec<T>) = (0, Vec::new());
            for form in &words[at].forms {
                let mut here: (usize, Vec<T>) = (0, Vec::new());
                for (key, what) in self.by_first.get(form).into_iter().flatten() {
                    let rest = words.get(at + 1..at + key.len());
                    if key.len() < here.0 || !rest.is_some_and(|rest| rest.iter().zip(&key[1..]).all(|(word, k)| word.is(k))) {
                        continue;
                    }
                    if key.len() > here.0 {
                        here = (key.len(), Vec::new());
                    }
                    here.1.push(what.clone());
                }
                // The word as it is written wins over the word without its "and" or "the" when both are as long.
                if here.0 > best.0 {
                    best = here;
                }
            }
            hits.extend(best.1.into_iter().map(|what| Hit { what, from: at, to: at + best.0 }));
            at += best.0.max(1);
        }
        hits
    }
}

/// Money whose short form is written with a dot: "Rs. 40,000".
const MONEY: [&str; 3] = ["rs", "dhs", "sr"];
/// "a.m." and "p.m." without their last dot.
const HALF_DAY: [&str; 2] = ["a.m", "p.m"];

/// Whether the dot at `at` belongs to a short form and the sentence goes on: before a number for money, before a small
/// letter or a dash for "a.m." and "p.m.". Only these: two sentences read as one could take a number for another subject.
fn short_form(chars: &[char], at: usize) -> bool {
    let word = word_before(chars, at);
    let next = chars[at + 1..].iter().find(|c| **c != ' ');
    (MONEY.contains(&word.as_str()) && next.is_some_and(|c| c.is_numeric()))
        || (HALF_DAY.contains(&word.as_str()) && next.is_some_and(|c| c.is_ascii_lowercase() || matches!(c, '-' | '–')))
}

/// The Latin letters and dots right before `at`, small.
fn word_before(chars: &[char], at: usize) -> String {
    let before = chars[..at].iter().rev().take_while(|c| c.is_ascii_alphabetic() || **c == '.').count();
    chars[at - before..at].iter().collect::<String>().to_ascii_lowercase()
}

/// The sentences of a text, without the signs that end them. A dot inside a number, a web address or a short form ends
/// nothing.
pub(crate) fn sentences(text: &str) -> Vec<String> {
    let chars: Vec<char> = text.chars().collect();
    let mut out = Vec::new();
    let mut now = String::new();
    for (i, &c) in chars.iter().enumerate() {
        let inside = c == '.'
            && i.checked_sub(1).is_some_and(|p| chars[p].is_alphanumeric())
            && chars.get(i + 1).is_some_and(|n| n.is_alphanumeric());
        let inside = inside || (c == '.' && short_form(&chars, i));
        if !inside && matches!(c, '.' | '!' | '?' | '؟' | '۔' | ';' | '؛' | '\n' | '\r') {
            // The last dot of "5:00 p.m." is a part of the time, also where the sentence ends with it.
            if c == '.' && HALF_DAY.contains(&word_before(&chars, i).as_str()) {
                now.push(c);
            }
            out.push(std::mem::take(&mut now));
        } else {
            now.push(c);
        }
    }
    out.push(now);
    out.into_iter().map(|s| s.trim().to_owned()).filter(|s| !s.is_empty()).collect()
}
