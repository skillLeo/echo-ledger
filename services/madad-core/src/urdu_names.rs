//! Names in Urdu letters. Urdu says ط, ت and ٹ nearly alike, and so ث, س and ص: an engine that does not know a name writes it as it
//! hears it, تارک for طارق, آئیشہ for عائشہ. [`key`] is the same for both. The long vowels stay: سالم is not سلیم.

use std::collections::{HashMap, HashSet};
use std::sync::OnceLock;

use serde_json::Value as J;

use crate::data::strings;
use crate::text::{is_mark, is_space};

/// A letter the way Urdu writes it, without a hamza. None: a sign that nobody says.
fn letter(c: char) -> Option<char> {
    Some(match c {
        'ي' | 'ى' | 'ے' | 'ئ' => 'ی',
        'ك' => 'ک',
        'ه' | 'ة' | 'ۃ' | 'ۂ' | 'ۀ' | 'ھ' => 'ہ',
        'أ' | 'إ' | 'ٱ' => 'ا',
        'ؤ' => 'و',
        'ں' => 'ن',
        'ء' => return None,
        _ => c,
    })
}

/// The letter that stands for all that sound like it.
fn sound(c: char) -> char {
    match c {
        'ٹ' | 'ط' => 'ت',
        'ڈ' => 'د',
        'ڑ' => 'ر',
        'ث' | 'ص' => 'س',
        'ذ' | 'ض' | 'ظ' => 'ز',
        'ق' => 'ک',
        'ح' => 'ہ',
        _ => c,
    }
}

fn letters(word: &str) -> Vec<char> {
    word.chars().filter(|c| !is_mark(*c)).filter_map(letter).collect()
}

/// How a name sounds, by its letters, without its spaces. Empty when that says too little: with three letters عمر (Omar) would be
/// امر (a matter).
fn key(name: &str) -> String {
    let (mut out, mut long) = (String::new(), 0);
    for word in name.split(is_space) {
        let mut word = letters(word);
        match (word.first(), word.get(1)) {
            (Some('ع'), Some('ا')) => word.splice(..2, ['آ']).for_each(drop),
            (Some('ع'), _) => word[0] = 'ا',
            _ => {}
        }
        if let [_, _, .., last @ 'ہ'] = word.as_mut_slice() {
            *last = 'ا'; // نورہ and نورا
        }
        for c in word.into_iter().map(sound) {
            if !out.ends_with(c) {
                out.push(c);
                long += if c == 'آ' { 2 } else { 1 };
            }
        }
    }
    if long >= 4 { out } else { String::new() }
}

/// Whether two keys are one name.
fn same_key(one: &str, two: &str) -> bool {
    let plain = |c: char| if c == 'ز' { 'ج' } else { c };
    !one.is_empty() && one.chars().map(plain).eq(two.chars().map(plain))
}

/// A key without what an engine puts into a name that it does not know: the ھ behind a consonant and the long آ at the start of
/// آدھنان for عدنان. Empty when the rest says too little: عادل would be عدل.
fn soft_key(name: &str) -> String {
    let mut out: Vec<char> = Vec::new();
    for c in name.chars() {
        if c != 'ھ' || !out.last().is_some_and(|last| "بپتٹجچدڈڑکگ".contains(*last)) {
            out.push(c);
        }
    }
    let key = key(&out.into_iter().collect::<String>()).replacen('آ', "ا", 1);
    if key.chars().count() >= 5 { key } else { String::new() }
}

/// Both keys of a name or of a word that was heard.
#[derive(Clone, Debug, Default)]
pub(crate) struct Keys {
    key: String,
    soft: String,
}

impl Keys {
    pub(crate) fn of(word: &str) -> Self {
        Keys { key: key(word), soft: soft_key(word) }
    }

    /// Whether a word that was heard is this name. Many say ج for a ز: جینب is زینب.
    pub(crate) fn is(&self, name: &Keys) -> bool {
        same_key(&self.key, &name.key) || same_key(&self.soft, &name.soft)
    }
}

/// Whether two names sound alike, short ones too: علی and الی. For names that everybody knows, where no word is meant.
pub(crate) fn sound_alike(one: &str, two: &str) -> bool {
    let sounds = |name: &str| {
        let mut word: Vec<char> = letters(name).into_iter().map(|c| if c == 'ع' { 'ا' } else { sound(c) }).collect();
        if let Some(last @ 'ہ') = word.last_mut() {
            *last = 'ا';
        }
        word
    };
    sounds(one) == sounds(two) || same_key(&key(one), &key(two))
}

/// The same letters, and at the end a long a in one letter or in another: نورا and نورہ.
pub(crate) fn same_letters(one: &str, two: &str) -> bool {
    let word = |name: &str| {
        let mut word = letters(name);
        if let Some(last @ 'ہ') = word.last_mut() {
            *last = 'ا';
        }
        word
    };
    word(one) == word(two)
}

/// What `data/names.json` says of names in Urdu letters.
struct Names {
    /// `urdu_names` by their key. None: two names sound like this (نذیر, نظیر).
    by_key: HashMap<String, Option<String>>,
    by_soft_key: HashMap<String, Option<String>>,
    own: HashSet<Vec<char>>,
    /// `urdu_words`: everyday words that sound like a name (مزید, "more", and مجید).
    everyday: HashSet<Vec<char>>,
    /// `rare_words`: a word that is only taken for a name when the name is on the list of the call.
    rare: HashSet<Vec<char>>,
}

fn names() -> &'static Names {
    static NAMES: OnceLock<Names> = OnceLock::new();
    NAMES.get_or_init(|| {
        let table: J = serde_json::from_str(crate::names::NAMES).expect("data/names.json is valid JSON");
        let set = |list: &[String]| list.iter().map(|w| letters(w)).collect();
        let list = strings(&table["urdu_names"]);
        let by = |key: fn(&str) -> String| {
            let mut by_key: HashMap<String, Option<String>> = HashMap::new();
            for name in &list {
                let (key, own) = (key(name), Some(name.clone()));
                if key.is_empty() {
                    continue;
                }
                // عیسیٰ and عیسی are one name, and the first is how it is written
                by_key.entry(key).and_modify(|one| if one.as_ref().is_none_or(|one| letters(one) != letters(name)) { *one = None }).or_insert(own);
            }
            by_key
        };
        Names { by_key: by(key), by_soft_key: by(soft_key), own: set(&list), everyday: set(&strings(&table["urdu_words"])), rare: set(&strings(&table["rare_words"])) }
    })
}

/// A common name as it stands, and no other one written wrongly.
pub(crate) fn is_own(word: &str) -> bool {
    names().own.contains(&letters(word))
}

/// An everyday word that sounds like a name: ایسے, "in this way", and عیسیٰ.
pub(crate) fn is_everyday(word: &str) -> bool {
    names().everyday.contains(&letters(word))
}

/// How a common name is written that an engine wrote as it heard it: عدنان for ادنان. None for a name as it is and for a word that
/// is one of its own.
pub(crate) fn usual(word: &str) -> Option<&'static str> {
    let names = names();
    let own = letters(word);
    if [&names.own, &names.everyday, &names.rare].iter().any(|list| list.contains(&own)) {
        return None;
    }
    names.by_key.get(&key(word)).or_else(|| names.by_soft_key.get(&soft_key(word)))?.as_deref()
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_key_tells_how_a_name_sounds() {
        for (one, two) in [
            ("طارق", "تارک"),
            ("عائشہ", "آئیشہ"),
            ("عثمان", "اسمان"),
            ("مسقط", "مسکٹ"),
            ("نورہ", "نورا"),
            ("گرین بوتل", "گرین بوٹل"),
            ("عیسیٰ", "عیسی"),
            ("محمّد", "محمد"),
            ("عارف", "آرف"),
        ] {
            assert_eq!(key(one), key(two), "{one} and {two}");
            assert!(!key(one).is_empty(), "{one}");
        }
        for (one, two) in [("سالم", "سلیم"), ("آمنہ", "امینہ"), ("حامد", "حمید"), ("خالد", "خالدہ")] {
            assert_ne!(key(one), key(two), "{one} and {two}");
        }
        assert!(key("عمر").is_empty() && key("علی").is_empty() && key("").is_empty());
    }

    #[test]
    fn a_common_name_has_its_usual_letters() {
        for (heard, usual_one) in [("ادنان", "عدنان"), ("آئیشہ", "عائشہ"), ("امران", "عمران"), ("ثادق", "صادق")] {
            assert_eq!(usual(heard), Some(usual_one), "{heard}");
        }
        // names as they are, everyday words, rare words, two names with one sound, and no name at all
        for word in ["عدنان", "عیسی", "زہیر", "ایسی", "ایسے", "سارا", "ڈرانے", "اسمان", "تارک", "نزیر", "کتاب", "مزید", "آسمان", "آسمانی", "آسماں", "زکیہ", "ذکیہ", ""] {
            assert_eq!(usual(word), None, "{word}");
        }
    }
}
