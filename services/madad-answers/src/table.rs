//! `data/answers.json`: every sentence, and the words that decide before a question is read, compiled in and read once.

use std::collections::{BTreeMap, HashMap};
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
pub(crate) struct Known {
    /// Before everything else: it is no answer.
    pub lead: Tri,
    pub file: Tri,
    pub call: Tri,
    /// The day is not known.
    pub bare: Tri,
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
    phrases: BTreeMap<String, BTreeMap<String, Vec<String>>>,
}

#[derive(Deserialize)]
struct File {
    on: On,
    has: Count,
    set: Count,
    told: Count,
    passed: Tri,
    known: Known,
    say: Vec<Row>,
    note: Vec<Row>,
    words: WordLists,
}

pub(crate) struct Table {
    pub on: On,
    pub has: Count,
    pub set: Count,
    pub told: Count,
    /// Only for our user, after an answer with a day that is over.
    pub passed: Tri,
    /// Only for our user, before what is known about a thing in a question that was not understood.
    pub known: Known,
    say: Vec<Row>,
    note: Vec<Row>,
    phrases: Vec<Phrase>,
    /// Where to look for a word: the phrases that begin with it, and those that begin with a stem.
    begins: HashMap<String, Vec<usize>>,
    stems: Vec<(String, usize)>,
}

pub(crate) fn table() -> &'static Table {
    static TABLE: OnceLock<Table> = OnceLock::new();
    TABLE.get_or_init(|| {
        let f: File = serde_json::from_str(include_str!("../data/answers.json")).expect("data/answers.json is valid");
        let mut phrases = Vec::new();
        for (name, by_lang) in f.words.phrases {
            for (lang, list) in by_lang {
                phrases.extend(list.iter().map(|p| Phrase { list: name.clone(), lang: lang.clone(), slots: slots(p) }));
            }
        }
        let (mut begins, mut stems) = (HashMap::<String, Vec<usize>>::new(), Vec::new());
        for (n, phrase) in phrases.iter().enumerate() {
            let Some(Slot::One(any)) = phrase.slots.first() else { panic!("a phrase of {} begins with a gap", phrase.list) };
            for (word, open) in any {
                if *open { stems.push((word.clone(), n)) } else { begins.entry(word.clone()).or_default().push(n) }
            }
        }
        Table { on: f.on, has: f.has, set: f.set, told: f.told, passed: f.passed, known: f.known, say: f.say, note: f.note, phrases, begins, stems }
    })
}

impl Table {
    /// The wording for our user alone when there is one, otherwise the one to say.
    pub fn row(&self, key: &str, note: bool) -> &Row {
        let own = self.note.iter().filter(|_| note).chain(&self.say).find(|r| r.key == key);
        own.unwrap_or_else(|| panic!("data/answers.json has no row {key}"))
    }

    /// For each list, the words of every phrase that stands in the text. What only fills a gap is not one of them.
    pub fn find(&self, langs: &[&str], words: &[Word]) -> HashMap<&str, Vec<Vec<usize>>> {
        let mut out: HashMap<&str, Vec<Vec<usize>>> = HashMap::new();
        for (i, word) in words.iter().enumerate() {
            let exact = word.forms.iter().filter_map(|f| self.begins.get(f)).flatten().copied();
            let open = self.stems.iter().filter(|(stem, _)| word.forms.iter().any(|f| f.starts_with(stem.as_str()))).map(|(_, n)| *n);
            let mut all: Vec<usize> = exact.chain(open).collect();
            all.sort_unstable();
            all.dedup();
            for p in all.into_iter().map(|n| &self.phrases[n]).filter(|p| langs.contains(&p.lang.as_str())) {
                if let Some(hit) = hits(&p.slots, words, i) {
                    out.entry(&p.list).or_default().push(hit);
                }
            }
        }
        out
    }

    /// Does a phrase of this list stand in the text, in any language? People say "VAT" in all of them.
    pub fn says(&self, list: &str, text: &str) -> bool {
        // "V.A.T." is three words with marks between them, so the text is read without its points too.
        [words_of(text), words_of(&text.replace('.', ""))].iter().any(|words| self.phrases.iter().filter(|p| p.list == list).any(|p| (0..words.len()).any(|i| hits(&p.slots, words, i).is_some())))
    }
}

/// One simple form for comparing, the same for all languages.
pub(crate) fn plain(word: &str) -> String {
    fold(word, "ar")
}

// ---------------------------------------------------------------- words and phrases

pub(crate) struct Word {
    /// As it stands there, in the one simple form.
    pub plain: String,
    /// As it stands there, and without the small Arabic words that grow onto it: وللموقع is للموقع and موقع.
    pub forms: Vec<String>,
    /// A mark stands between the word before and this one.
    pub pause: bool,
    /// A sentence ended between the two.
    pub stop: bool,
    pub start: usize,
    pub end: usize,
}

pub(crate) fn words_of(text: &str) -> Vec<Word> {
    let word = |t: Token| {
        let (plain, stop) = (plain(&t.text), t.gap.contains(['.', '?', '!', ';', '؟', '۔', '؛', '…', '\n']));
        Word { pause: t.gap.contains([',', '.', '?', '!', ':', ';', '،', '؟', '۔', '؛']), stop, start: t.start, end: t.end, forms: forms(&plain), plain }
    };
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

struct Phrase {
    list: String,
    lang: String,
    slots: Vec<Slot>,
}

fn slots(phrase: &str) -> Vec<Slot> {
    let one = |s: &str| s.split('|').map(|w| w.strip_suffix('*').map_or((plain(w), false), |stem| (plain(stem), true))).collect();
    phrase.split_whitespace().map(|s| if s == "_" { Slot::Gap } else { Slot::One(one(s)) }).collect()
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
        let finds = |phrase: &str, text: &str| (0..words_of(text).len()).any(|i| hits(&slots(phrase), &words_of(text), i).is_some());
        assert!(finds("can _ do|make", "can you please do it") && finds("can _ do", "can do"));
        assert!(!finds("can _ do", "can you tell me what we do") && !finds("best price", "the best, price"));
        assert!(finds("discount*", "any discounts?"));
    }

    #[test]
    fn a_tax_is_heard_in_every_language() {
        let with = [
            "Five thousand plus VAT.",
            "5,000+VAT",
            "It is 5,000 (V.A.T. extra).",
            "nine hundred, tax-free",
            "Nine thousand before taxes",
            "900 and GST on top",
            "خمسة آلاف غير شامل الضريبة",
            "خمسة آلاف وضريبتها عليكم",
            "5,000 بالضريبة",
            "ألف زائد القيمة المضافة",
            "ألف للقيمة المضافة",
            "خمسة آلاف بدون VAT",
            "پانچ ہزار، ٹیکس الگ",
            "پانچ ہزار جمع وی اے ٹی",
            "نو سو اور جی ایس ٹی",
            "paanch hazar, tax alag",
        ];
        for text in with {
            assert!(table().says("tax", text), "{text}");
        }
        for text in ["Five thousand for the website is fine.", "The taxi was fifty.", "خمسة آلاف للموقع", "السعر قيمة جيدة", "ویب سائٹ کے پانچ ہزار"] {
            assert!(!table().says("tax", text), "{text}");
        }
    }

    #[test]
    fn every_row_and_every_list_has_all_languages() {
        let t = table();
        for r in t.say.iter().chain(&t.note) {
            assert!([Lang::En, Lang::Ar, Lang::Ur].iter().all(|l| !r.text.get(*l).is_empty()), "{}", r.key);
            assert!(r.needs_native_check.split_whitespace().all(|l| ["ar", "ur"].contains(&l)), "{}", r.key);
        }
        assert!([Lang::En, Lang::Ar, Lang::Ur].iter().all(|l| !t.passed.get(*l).is_empty()));
        let lists = ["limit", "offer", "tax", "recall", "include", "when", "how_long", "how_much", "asking", "wish", "wish_first", "title"];
        for name in lists {
            assert!(["en", "ar", "ur", "ur-Latn"].iter().all(|l| t.phrases.iter().any(|p| p.list == name && p.lang == *l)), "{name}");
        }
    }
}
