//! The shared word lists, compiled in: the relay and the desktop app carry exactly the tables they were tested with.
//! One copy in the repository (`data/`); the Python reference and the PHP reader read the same files.

use std::collections::HashMap;
use std::sync::OnceLock;

use serde_json::Value as J;

use crate::text::fold;

/// `data/number_words.json`: number words, units, days, prayer times, "not" words, sound-alike numbers.
pub const NUMBER_WORDS: &str = include_str!("../data/number_words.json");

/// The word lists, read once.
pub fn number_words() -> &'static J {
    static WORDS: OnceLock<J> = OnceLock::new();
    WORDS.get_or_init(|| serde_json::from_str(NUMBER_WORDS).expect("data/number_words.json is valid JSON"))
}

/// The strings of a JSON list (others are skipped).
pub fn strings(v: &J) -> Vec<String> {
    v.as_array().map(|a| a.iter().filter_map(|x| x.as_str().map(str::to_string)).collect()).unwrap_or_default()
}

/// The usual word for one that an engine writes in many ways.
pub(crate) struct Usual {
    pub word: String,
    pub folded: String,
    /// The screen shows it too.
    pub shown: bool,
}

/// English words as an engine writes them in Urdu or Arabic letters, by their folded spelling: ڈیرہمز is درہم.
pub(crate) fn as_heard(lang: &str) -> Option<&'static HashMap<String, Usual>> {
    static WORDS: OnceLock<[HashMap<String, Usual>; 2]> = OnceLock::new();
    let at = ["ur", "ar"].iter().position(|l| *l == lang)?;
    let words = WORDS.get_or_init(|| {
        ["ur", "ar"].map(|lang| {
            let (mut all, only_read) = (HashMap::new(), strings(&number_words()["as_heard"]["only_read"]));
            for (word, patterns) in number_words()["as_heard"][lang].as_object().into_iter().flatten() {
                let folded = fold(word, lang);
                for spelling in strings(patterns).iter().flat_map(|p| spellings(p)).map(|x| fold(&x, lang)).filter(|x| *x != folded) {
                    all.entry(spelling).or_insert_with(|| Usual { word: word.clone(), folded: folded.clone(), shown: !only_read.contains(word) });
                }
            }
            all
        })
    });
    Some(&words[at])
}

/// Every spelling of a pattern: `ج(|ا)ن` is جن and جان.
fn spellings(pattern: &str) -> Vec<String> {
    let mut parts = pattern.split('(');
    let mut out = vec![parts.next().unwrap_or_default().to_string()];
    for part in parts {
        let (letters, rest) = part.split_once(')').unwrap_or((part, ""));
        out = out.iter().flat_map(|begin| letters.split('|').map(move |x| format!("{begin}{x}{rest}"))).collect();
    }
    out
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_pattern_gives_every_spelling() {
        assert_eq!(spellings("ab"), ["ab"]);
        assert_eq!(spellings("a(|b|c)d(e|f)"), ["ade", "adf", "abde", "abdf", "acde", "acdf"]);
    }

    /// A spelling that is a word of the lists with another meaning would hide it, and the usual word has to be known.
    #[test]
    fn no_spelling_hides_a_word() {
        for lang in ["ur", "ar"] {
            let all = as_heard(lang).unwrap();
            assert!(all.len() > 100, "{lang}: {}", all.len());
            for (spelling, usual) in all {
                assert!(!all.contains_key(&usual.folded), "{spelling} leads to {}, and that is one of the spellings", usual.word);
            }
        }
        assert!(as_heard("en").is_none());
    }
}
