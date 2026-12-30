//! Days, months, prices, money and number words among the names ("Monday", "half price", "شباط"): an engine that is given one
//! can write it where nobody said it. Which words those are stands in madad-core's `number_words.json` (`hint_words`), and the
//! server's filter (web/app/Stt/HintWords.php) reads the same list. It cuts such a word out of a name; this is the second lock,
//! and here the whole name is dropped.

use std::collections::{HashMap, HashSet};
use std::sync::LazyLock;

use madad_core::data::{number_words, strings};
use madad_core::key_facts::arabic_prefixes;
use madad_core::text::{Token, fold, is_mark, is_space, is_word_letter, tokens};
use serde_json::Value;

use crate::terms::MAX_WORDS;

/// So long is a word at least behind an Arabic "and" or "for": باب is a door and no "in August" (آب).
const LEAST: usize = 3;
/// Letters that only Urdu writes: Arabic writes none of its "and" and "for" onto a word with one of them.
const URDU: &str = "ٹڈڑںےۓہۃھکیگچپژ";

struct Words {
    /// The words that never go, folded, and whether Arabic may write its "and" and "for" onto them.
    listed: HashMap<String, bool>,
    /// Words that only look like one of them, as they are written.
    stays: HashSet<String>,
}

static WORDS: LazyLock<Words> = LazyLock::new(read);

/// Whether a word of the list stands in `term`.
pub(crate) fn holds(term: &str) -> bool {
    stands_in(term) || spaced(term).is_some_and(|term| stands_in(&term))
}

/// Signs without a width. They stand inside a word and in place of a space (جمعہ\u{200C}کو): a term with one is read both ways.
fn is_gap(c: char) -> bool {
    matches!(c, '\u{200B}'..='\u{200F}' | '\u{061C}' | '\u{202A}'..='\u{202E}' | '\u{2066}'..='\u{2069}')
}

/// `term` with a space for every such sign, so as long as before; nothing when it has none.
pub(crate) fn spaced(term: &str) -> Option<String> {
    term.contains(is_gap).then(|| term.replace(is_gap, " "))
}

/// `term` with a space for the dot of an initial in front of a word: "A. March", د. كانون, ر. سعيد. The reader of facts cuts the
/// first letter off that word, for "a.m.", a dinar (د.ك) or a riyal (ر.س).
fn read_initials(term: &str) -> String {
    let mut signs: Vec<char> = term.chars().collect();
    for i in 1..signs.len() {
        let seconds: &[char] = match signs[i - 1] {
            'A' | 'a' | 'P' | 'p' => &['M', 'm'],
            'د' => &['إ', 'ك'],
            'ر' => &['س', 'ق', 'ع'],
            _ => continue,
        };
        let alone = i < 2 || !(is_word_letter(signs[i - 2]) || is_mark(signs[i - 2]));
        let at = i + 1 + usize::from(signs.get(i + 1).is_some_and(|c| is_space(*c)));
        let goes_on = || signs[at + 1..].iter().find(|c| !is_mark(**c)).is_some_and(|c| is_word_letter(*c));
        if signs[i] == '.' && alone && signs.get(at).is_some_and(|c| seconds.contains(c)) && goes_on() {
            signs[i] = ' ';
        }
    }
    signs.into_iter().collect()
}

fn stands_in(term: &str) -> bool {
    let term = &read_initials(term);
    // A name has no language, and each of them has its own ways to write an English word.
    ["ar", "ur"].iter().any(|lang| {
        let tokens = tokens(term, lang);
        let written: Vec<String> = tokens.iter().map(written).collect();
        let folded: Vec<String> = tokens.iter().map(folded).collect();
        let mut at = 0;
        while at < tokens.len() {
            // The longest phrase first; one that only looks like a listed one is passed over whole.
            let mut length = MAX_WORDS.min(tokens.len() - at);
            while length > 0 && !WORDS.stays.contains(&written[at..at + length].join(" ")) {
                if is_listed(&folded[at..at + length].join(" "), lang) {
                    return true;
                }
                length -= 1;
            }
            at += length.max(1);
        }
        false
    })
}

fn is_listed(words: &str, lang: &str) -> bool {
    // عالخميس, هالأسبوع: "on the" and "this" of spoken Arabic, one letter in front of "the".
    let rest = words.strip_prefix(['ع', 'ه']).filter(|rest| rest.starts_with("ال")).unwrap_or(words);
    let joined = |(_, word): &(&str, String)| word.chars().count() >= LEAST && WORDS.listed.get(word) == Some(&true);
    WORDS.listed.contains_key(words) || (lang == "ar" && arabic_prefixes(rest).iter().any(joined))
}

/// A vowel sign counts only where the table has this very spelling: اِسی.
fn written(token: &Token) -> String {
    let text = token.text.to_lowercase();
    if WORDS.stays.contains(&text) { text } else { text.chars().filter(|c| !is_mark(*c)).collect() }
}

fn folded(token: &Token) -> String {
    let word = fold(&token.word, "ar");
    word.strip_suffix("'s").map(str::to_owned).unwrap_or(word) // Monday's
}

fn read() -> Words {
    let data = number_words();
    let book = &data["hint_words"];
    // A name with dots is a way into the file.
    let lists = |names: &Value| -> Vec<String> {
        strings(names).iter().flat_map(|name| words("", name.split('.').fold(data, |list, part| &list[part]))).collect()
    };
    let numbers = |lang: &str| -> Vec<String> {
        strings(&book["numbers"]).iter().filter_map(|name| Some(words(name, data["numbers"][lang].get(name)?))).flatten().collect()
    };
    let mut arabic = [strings(&book["words"]["ar"]), lists(&book["lists"])].concat();
    // الخميس is listed: خميس without "the" is one as well.
    let bare = |word: &String| word.strip_prefix("ال").filter(|rest| rest.chars().count() >= LEAST).map(str::to_owned);
    arabic.extend(arabic.iter().filter_map(bare).collect::<Vec<_>>());
    let mut others = arabic.clone();
    for lang in ["ur", "ur-Latn", "en"] {
        others.extend([strings(&book["words"][lang]), numbers(lang)].concat());
    }
    others.extend(ordinals(&data["numbers"], &strings(&book["ordinal_end"])));
    arabic.extend(numbers("ar"));
    arabic.retain(|word| !word.contains(|c| URDU.contains(c)));
    let mut listed = HashMap::new();
    for (words, joined) in [(lists(&book["loans"]), false), (arabic, true), (others, false)] {
        for word in words {
            listed.entry(fold(&word, "ar")).or_insert(joined);
        }
    }
    let stays = [&book["stays"], &data["other_words"]["ar"], &data["other_words"]["ur"]].into_iter().flat_map(strings).collect();
    Words { listed, stays }
}

/// گیارہویں, "gyarahwen", "gyarhwan": an ordinal of Urdu is its number and an ending, as the reader of facts takes it. The first
/// four and the sixth have words of their own, and a shorter front would make names of people: Chevin, Nouwen. `more` are endings
/// that the reader of facts does not have.
fn ordinals(numbers: &Value, more: &[String]) -> Vec<String> {
    let mut made = Vec::new();
    for (lang, least) in [("ur", 3), ("ur-Latn", 4)] {
        let ends = [strings(&numbers[lang]["ordinal_end"]), more.to_vec()].concat();
        for (number, value) in numbers[lang]["value"].as_object().into_iter().flatten() {
            if !value.as_f64().is_some_and(|value| value == 5.0 || value > 6.0) {
                continue;
            }
            // In front of the ending the last vowel of گیارہ and "gyarah" is often not written, or the whole end.
            let thin = number.strip_suffix("ah").map(|front| format!("{front}h"));
            let short = number.strip_suffix('ہ').or(number.strip_suffix("ah")).or(number.strip_suffix('a')).map(str::to_owned);
            for front in [Some(number.clone()), thin, short].into_iter().flatten() {
                if front.chars().count() >= least && !front.ends_with('a') {
                    made.extend(ends.iter().map(|end| format!("{front}{end}")));
                }
            }
        }
    }
    made
}

/// The words of a list, however it is made: ["percent"], {"riyal": ["ريال"]}, {"ten": 10}, {"noon": ["pm", 720]}.
fn words(name: &str, list: &Value) -> Vec<String> {
    match list {
        _ if name == "about" => Vec::new(),
        Value::String(word) => vec![word.clone()],
        Value::Array(items) if !items.iter().any(Value::is_number) => items.iter().flat_map(|item| words("", item)).collect(),
        Value::Object(items) => items.iter().flat_map(|(name, item)| words(name, item)).collect(),
        _ => vec![name.to_owned()],
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::terms::{TermRules, check};

    /// A list whose name is written wrongly, or that is made in a way `words()` does not know, would let its words out.
    #[test]
    fn no_word_of_any_list_goes_out_alone_or_beside_a_name() {
        let data = number_words();
        let book = &data["hint_words"];
        let none_goes = |list: &[String]| {
            let terms: Vec<String> = list.iter().flat_map(|word| [word.clone(), format!("Falcon {word}")]).collect();
            !terms.is_empty() && check(&terms, &TermRules::up_to(terms.len())).terms.is_empty()
        };
        for name in strings(&book["lists"]).iter().chain(&strings(&book["loans"])) {
            assert!(none_goes(&words("", name.split('.').fold(data, |list, part| &list[part]))), "{name}");
        }
        for name in strings(&book["numbers"]) {
            let list = ["ar", "ur", "ur-Latn", "en"].iter().filter_map(|lang| data["numbers"][lang].get(&name)).flat_map(|list| words(&name, list));
            assert!(none_goes(&list.collect::<Vec<_>>()), "{name}");
        }
        assert!(none_goes(&words("", &book["words"])));
    }
}
