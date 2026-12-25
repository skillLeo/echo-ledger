//! `data/answers.json`: every sentence and every word that is looked for, compiled in and read once.

use std::collections::{BTreeMap, HashMap, HashSet};
use std::sync::OnceLock;

use madad_core::text::{Token, arabic_letters, fold, tokens};
use madad_say::Lang;
use serde::Deserialize;

#[derive(Deserialize)]
pub(crate) struct Tri {
    en: String,
    ar: String,
    ur: String,
}

impl Tri {
    pub fn get(&self, lang: Lang) -> &str {
        match lang {
            Lang::En => &self.en,
            Lang::Ar => &self.ar,
            Lang::Ur => &self.ur,
        }
    }
}

#[derive(Deserialize)]
pub(crate) struct Count {
    one: String,
    many: String,
}

impl Count {
    pub fn get(&self, many: bool) -> &str {
        if many { &self.many } else { &self.one }
    }
}

#[derive(Deserialize)]
pub(crate) struct On {
    pub date: Tri,
    pub today: Tri,
    pub call: Tri,
}

#[derive(Deserialize)]
pub(crate) struct Row {
    pub key: String,
    pub needs_native_check: String,
    #[serde(flatten)]
    pub text: Tri,
}

#[derive(Deserialize)]
struct WordLists {
    #[serde(flatten)]
    phrases: BTreeMap<String, BTreeMap<String, Entry>>,
}

/// A list of phrases, or a line of single words.
#[derive(Deserialize)]
#[serde(untagged)]
enum Entry {
    Phrases(Vec<String>),
    Words(String),
}

#[derive(Deserialize)]
struct File {
    on: On,
    has: Count,
    set: Count,
    told: Count,
    say: Vec<Row>,
    note: Vec<Row>,
    words: WordLists,
}

pub(crate) struct Table {
    pub on: On,
    pub has: Count,
    pub set: Count,
    pub told: Count,
    say: Vec<Row>,
    note: Vec<Row>,
    phrases: HashMap<(String, String), Vec<Phrase>>,
    words: HashMap<(String, String), HashSet<String>>,
}

pub(crate) fn table() -> &'static Table {
    static TABLE: OnceLock<Table> = OnceLock::new();
    TABLE.get_or_init(|| {
        let f: File = serde_json::from_str(include_str!("../data/answers.json")).expect("data/answers.json is valid");
        let (mut phrases, mut words) = (HashMap::new(), HashMap::new());
        for (name, by_lang) in f.words.phrases {
            for (lang, entry) in by_lang {
                let key = (name.clone(), lang);
                match entry {
                    Entry::Phrases(list) => drop(phrases.insert(key, list.iter().map(|p| Phrase::new(p)).collect())),
                    Entry::Words(line) => drop(words.insert(key, line.split_whitespace().map(plain).collect())),
                }
            }
        }
        Table { on: f.on, has: f.has, set: f.set, told: f.told, say: f.say, note: f.note, phrases, words }
    })
}

impl Table {
    /// The wording for our user alone when there is one, otherwise the one to say.
    pub fn row(&self, key: &str, note: bool) -> &Row {
        let own = self.note.iter().filter(|_| note).chain(&self.say).find(|r| r.key == key);
        own.unwrap_or_else(|| panic!("data/answers.json has no row {key}"))
    }

    /// The words of every phrase of this list that stands in the text. What only fills a gap is not one of them.
    pub fn found(&self, name: &str, langs: &[&str], words: &[Word]) -> Vec<Vec<usize>> {
        let lists = langs.iter().filter_map(|l| self.phrases.get(&(name.to_string(), l.to_string()))).flatten();
        lists.flat_map(|p| (0..words.len()).filter_map(|i| hits(&p.0, words, i))).collect()
    }

    pub fn is_in(&self, name: &str, langs: &[&str], word: &Word) -> bool {
        langs.iter().filter_map(|l| self.words.get(&(name.to_string(), l.to_string()))).any(|set| word.forms.iter().any(|f| set.contains(f)))
    }
}

/// One simple form for comparing, the same for all languages.
pub(crate) fn plain(word: &str) -> String {
    fold(word, "ar")
}

// ---------------------------------------------------------------- words and phrases

pub(crate) struct Word {
    /// As it stands there, and without the small Arabic words that grow onto it: وللموقع is للموقع and موقع.
    pub forms: Vec<String>,
    /// A mark stands between the word before and this one.
    pub pause: bool,
    pub start: usize,
    pub end: usize,
}

pub(crate) fn words_of(text: &str) -> Vec<Word> {
    let word = |t: Token| Word { pause: t.gap.contains([',', '.', '?', '!', ':', ';', '،', '؟', '۔', '؛']), start: t.start, end: t.end, forms: forms(&plain(&t.text)) };
    tokens(text, "ar").into_iter().map(word).collect()
}

/// The word, and the word without what has grown onto it.
pub(crate) fn forms(word: &str) -> Vec<String> {
    let mut out = vec![word.to_string()];
    if !arabic_letters(word) {
        // "James's", "what's", "I'm", "we'll"
        out.extend(["'s", "'m", "'re", "'ll", "'ve", "'d"].iter().find_map(|end| word.strip_suffix(end)).map(str::to_string));
        return out;
    }
    let long = |w: &str, least: usize| w.chars().count() >= least;
    let mut stems = vec![word];
    stems.extend(word.strip_prefix(['و', 'ف']).filter(|w| long(w, 3)));
    for stem in stems {
        out.push(stem.to_string());
        if let Some(rest) = stem.strip_prefix("لل").filter(|w| long(w, 2)) {
            out.extend([rest.to_string(), format!("ل{rest}")]);
        }
        let the = ["بال", "كال", "ال"].iter().find_map(|p| stem.strip_prefix(p)).filter(|w| long(w, 2));
        let small = stem.strip_prefix(['ب', 'ل', 'ك']).filter(|w| long(w, 3));
        out.extend(the.or(small).map(str::to_string));
    }
    out.sort_unstable();
    out.dedup();
    out
}

enum Slot {
    /// Up to three words of any kind.
    Gap,
    /// One of these; `true`: with any ending.
    One(Vec<(String, bool)>),
}

struct Phrase(Vec<Slot>);

impl Phrase {
    fn new(text: &str) -> Phrase {
        let one = |s: &str| s.split('|').map(|w| w.strip_suffix('*').map_or((plain(w), false), |stem| (plain(stem), true))).collect();
        Phrase(text.split_whitespace().map(|s| if s == "_" { Slot::Gap } else { Slot::One(one(s)) }).collect())
    }
}

/// The words of the phrase when it stands at word `i`. It never goes over a mark.
fn hits(slots: &[Slot], words: &[Word], i: usize) -> Option<Vec<usize>> {
    let goes_on = |n: usize| words.get(n).is_some_and(|w| !w.pause);
    match slots.split_first() {
        None => Some(Vec::new()),
        Some((Slot::Gap, rest)) => (i..=i + 3).take_while(|n| goes_on(*n)).find_map(|n| hits(rest, words, n)),
        Some((Slot::One(any), rest)) => {
            let word = words.get(i)?;
            let here = any.iter().any(|(w, open)| word.forms.iter().any(|f| if *open { f.starts_with(w.as_str()) } else { f == w }));
            if !here || !(rest.is_empty() || goes_on(i + 1)) {
                return None;
            }
            let mut all = hits(rest, words, i + 1)?;
            all.push(i);
            Some(all)
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn small_words_that_grew_onto_an_arabic_word_come_off() {
        for (word, stem) in [("وللموقع", "موقع"), ("بالسعر", "سعر"), ("للوجو", "لوجو"), ("والتطبيق", "تطبيق"), ("لموقع", "موقع")] {
            assert!(forms(&plain(word)).contains(&plain(stem)), "{word}");
        }
        assert_eq!(forms("website"), ["website"]);
        assert_eq!(forms("what's"), ["what's", "what"]);
    }

    #[test]
    fn a_phrase_has_gaps_and_never_goes_over_a_mark() {
        let finds = |phrase: &str, text: &str| (0..words_of(text).len()).any(|i| hits(&Phrase::new(phrase).0, &words_of(text), i).is_some());
        assert!(finds("can _ do|make", "can you please do it") && finds("can _ do", "can do"));
        assert!(!finds("can _ do", "can you tell me what we do") && !finds("best price", "the best, price"));
        assert!(finds("discount*", "any discounts?"));
    }

    #[test]
    fn every_row_and_every_list_has_all_languages() {
        let t = table();
        for r in t.say.iter().chain(&t.note) {
            assert!([Lang::En, Lang::Ar, Lang::Ur].iter().all(|l| !r.text.get(*l).is_empty()), "{}", r.key);
            assert!(r.needs_native_check.split_whitespace().all(|l| ["ar", "ur"].contains(&l)), "{}", r.key);
        }
        let lists = ["limit", "offer", "tax", "recall", "follow", "noise", "client", "include", "elsewhere", "i_said", "you_said", "they_said", "when", "when_agreed", "how_long", "how_much"];
        for name in lists {
            assert!(["en", "ar", "ur", "ur-Latn"].iter().all(|l| t.phrases.contains_key(&(name.to_string(), l.to_string()))), "{name}");
        }
        assert!(["en", "ar", "ur", "ur-Latn"].iter().all(|l| t.words.contains_key(&("fine".to_string(), l.to_string()))));
    }
}
