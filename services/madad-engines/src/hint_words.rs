//! Days, months, prices, money and number words among the names ("Monday", "half price", "شباط"): an engine that is given one
//! can write it where nobody said it. Which words those are stands in madad-core's `number_words.json` (`hint_words`). They are
//! cut out of a name here as the server cuts them (web/app/Stt/HintWords.php): of "April Johnson" goes "Johnson". The names of a
//! call come here as people wrote them, the server only keeps back those with a number in them.

use std::collections::{HashMap, HashSet};
use std::sync::LazyLock;

use madad_core::data::{number_words, strings};
use madad_core::key_facts::arabic_prefixes;
use madad_core::text::{Token, fold, is_alpha, is_mark, is_space, is_word_letter, slice, tokens};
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
    /// Small words that no name ends with, folded, and whether a name may begin with them.
    small: HashMap<String, bool>,
    /// Words that only belong to a number or a price ("kg"), folded.
    no_name: HashSet<String>,
}

static WORDS: LazyLock<Words> = LazyLock::new(read);

/// `term` without the words of the list: its longest part between two of them, or nothing when no name is left. Without such a
/// word it stays as it is. What is left is asked again until it stays: in "Monday.Abdul Ahad" the name loses its first half with
/// the dot, and Ahad is Sunday.
pub(crate) fn without(term: &str) -> String {
    let left = cut(term);
    if left != term {
        return without(&left);
    }
    match spaced(term) {
        Some(spaced) if cut(&spaced) != spaced => without(&spaced),
        _ => left,
    }
}

/// Signs without a width. They stand inside a word and in place of a space (جمعہ\u{200C}کو): a term with one is read both ways.
fn is_gap(c: char) -> bool {
    matches!(c, '\u{200B}'..='\u{200F}' | '\u{061C}' | '\u{202A}'..='\u{202E}' | '\u{2066}'..='\u{2069}')
}

/// `term` with a space for every such sign; nothing when it has none.
pub(crate) fn spaced(term: &str) -> Option<String> {
    term.contains(is_gap).then(|| term.replace(is_gap, " "))
}

/// What is left of `term` as it is written.
fn cut(term: &str) -> String {
    let read = &read_initials(term);
    let mut words: Vec<(Token, bool)> = tokens(read, "ur").into_iter().zip(places(read)).collect();
    if !words.iter().any(|(_, goes)| *goes) {
        return term.to_owned();
    }
    // What hangs together with a dot is one word: "www.monday.com".
    for word in words.chunk_by_mut(|_, (next, _)| next.gap == ".") {
        let one_goes = word.iter().any(|(_, goes)| *goes);
        word.iter_mut().for_each(|(_, goes)| *goes = one_goes);
    }
    // The parts are not put together: "Omar Friday Khan" is no Omar Khan. Of two equal ones the first goes.
    let parts = words.split(|(_, goes)| *goes).map(without_small);
    let names = parts.filter(|part| part.iter().any(|(token, _)| is_name(&token.word)));
    let best = names.rev().max_by_key(|part| part.len()).unwrap_or_default();
    let (Some((first, _)), Some((last, _))) = (best.first(), best.last()) else { return String::new() };
    // A bracket or a quotation mark can have lost the other one of its pair.
    let left = slice(&signs(term), first.start, last.end).replace(['(', ')', '"', '“', '”', '«', '»'], " ");
    let is_no_end = |c: char| !is_alpha(c) && (!is_mark(c) || is_gap(c));
    let left = left.trim_start_matches(|c| !is_alpha(c)).trim_end_matches(is_no_end);
    left.split_whitespace().collect::<Vec<_>>().join(" ")
}

fn signs(term: &str) -> Vec<char> {
    term.chars().collect()
}

/// "Rabi al", "meeting on": what is left of a name neither begins nor ends with a small word.
fn without_small(mut part: &[(Token, bool)]) -> &[(Token, bool)] {
    while let [(first, _), rest @ ..] = part
        && WORDS.small.get(&folded(first)) == Some(&false)
    {
        part = rest;
    }
    while let [rest @ .., (last, _)] = part
        && WORDS.small.contains_key(&folded(last))
    {
        part = rest;
    }
    part
}

/// Whether a word can be a name when it is all that is left: no initial, and no "kg" of "half kg".
fn is_name(word: &str) -> bool {
    let word = &fold(word, "ar");
    let is_none = |word: &str| WORDS.no_name.contains(word);
    word.chars().count() > 1 && !is_none(word) && !word.strip_prefix("ال").is_some_and(is_none)
}

/// `term` with a space for the dot of an initial in front of a word: "A. March", د. كانون, ر. سعيد. The reader of facts cuts the
/// first letter off that word, for "a.m.", a dinar (د.ك) or a riyal (ر.س).
fn read_initials(term: &str) -> String {
    let mut signs = signs(term);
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

/// Which words of `term` are listed.
fn places(term: &str) -> Vec<bool> {
    let mut goes = Vec::new();
    // A name has no language, and each of them has its own ways to write an English word.
    for lang in ["ar", "ur"] {
        let tokens = tokens(term, lang);
        goes.resize(tokens.len(), false);
        let written: Vec<String> = tokens.iter().map(written).collect();
        let folded: Vec<String> = tokens.iter().map(folded).collect();
        let mut at = 0;
        while at < tokens.len() {
            // The longest phrase first; one that only looks like a listed one is passed over whole.
            let mut length = MAX_WORDS.min(tokens.len() - at);
            while length > 0 && !WORDS.stays.contains(&written[at..at + length].join(" ")) {
                if is_listed(&folded[at..at + length].join(" "), lang) {
                    goes[at..at + length].fill(true);
                    break;
                }
                length -= 1;
            }
            at += length.max(1);
        }
    }
    goes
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
    let mut small = HashMap::new();
    for (words, may_begin) in [(&book["not_last"], true), (&book["not_at_an_end"], false)] {
        for word in strings(words) {
            small.entry(fold(&word, "ar")).or_insert(may_begin);
        }
    }
    let no_name = strings(&book["no_name"]).iter().map(|word| fold(word, "ar")).collect();
    Words { listed, stays, small, no_name }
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
    use crate::terms::{TermRules, check, holds_a_number};

    /// A list whose name is written wrongly, or that is made in a way `words()` does not know, would let its words out.
    #[test]
    fn no_word_of_any_list_goes_out_alone_or_beside_a_name() {
        let data = number_words();
        let book = &data["hint_words"];
        let goes = |term: &str| check(&[term.to_owned()], &TermRules::up_to(1)).terms;
        let none_goes = |list: &[String]| {
            !list.is_empty() && list.iter().all(|word| {
                let beside = format!("Falcon {word}");
                let name: &[&str] = if holds_a_number(&beside) { &[] } else { &["Falcon"] };
                goes(word).is_empty() && goes(&beside) == name
            })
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
