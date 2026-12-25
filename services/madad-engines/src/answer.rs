//! What a driver gives back, checked once for all engines before anybody reads it: the length, the characters, the places
//! of the words, that no word is missing in their list, and that somebody said more than the names we sent. A vendor's text
//! goes on to our own code and into prompts, so it is not taken as it is.

use madad_core::text::fold;

use crate::engine::{Answer, Word, confidence, lowest};
use crate::error::EngineError;

/// The most a voice says in a second, and a little more for a very short clip. Three times as fast as anybody speaks.
const CHARS_A_SECOND: u64 = 60;
const WORDS_A_SECOND: u64 = 20;
const SPARE_CHARS: u64 = 200;
const SPARE_WORDS: u64 = 20;
/// Engines count in steps, so their last word may end a little after the clip.
const OVER_THE_END_MS: u64 = 500;

/// Signs that are spoken. Any other mark on its own is no word.
const SPOKEN_SIGNS: &str = "%٪‰$€£¥₹₨﷼+=&@#°";

/// The answer with plain text and words in their places; [`EngineError::TooLarge`] when nobody can have said so much.
/// `language` is the clip's, by code; `names` are the ones the engine was sent.
pub(crate) fn checked(answer: Answer, clip_ms: u64, language: &str, names: &[String]) -> Result<Answer, EngineError> {
    let said = |chars: usize, words: usize| {
        chars as u64 <= SPARE_CHARS + clip_ms * CHARS_A_SECOND / 1000 && words as u64 <= SPARE_WORDS + clip_ms * WORDS_A_SECOND / 1000
    };
    let text = plain(&answer.text);
    // The weak word counts, also when its place is of no use: a mean would hide it.
    let confidence = lowest(answer.words.iter().map(|word| word.confidence).chain([answer.confidence]));
    let words = in_place(answer.words, clip_ms).into_iter().map(|word| Word { text: plain(&word.text), ..word });
    let mut words: Vec<Word> = words.filter(|word| is_word(&word.text)).collect();
    let in_words = words.iter().map(|word| word.text.chars().count()).sum();
    if !said(text.chars().count(), text.split_whitespace().count()) || !said(in_words, words.len()) {
        return Err(EngineError::TooLarge);
    }
    let heard = letters([text.as_str()], language);
    if !is_word(&text) || only_names(&heard, names, language) {
        return Ok(Answer::default());
    }
    // A hole in the list would look like silence at that place. Then the text alone counts.
    if letters(words.iter().map(|word| word.text.as_str()), language) != heard {
        words.clear();
    }
    Ok(Answer { text, words, confidence })
}

fn is_word(text: &str) -> bool {
    text.chars().any(|c| c.is_alphanumeric() || SPOKEN_SIGNS.contains(c))
}

/// Whether these letters are nothing but names we sent, one or more of them. Where nobody spoke, an engine often writes the
/// first ones of its list.
fn only_names(heard: &str, names: &[String], language: &str) -> bool {
    let names: Vec<_> = names.iter().map(|name| letters([name.as_str()], language)).filter(|name| !name.is_empty()).collect();
    // Up to which places the names so far can reach.
    let mut reached = vec![false; heard.len() + 1];
    reached[0] = true;
    for from in 0..heard.len() {
        if reached[from] {
            for name in names.iter().filter(|name| heard[from..].starts_with(name.as_str())) {
                reached[from + name.len()] = true;
            }
        }
    }
    !heard.is_empty() && reached[heard.len()]
}

/// The letters and digits, folded as for every comparison of two texts. Marks and spaces do not count: engines part a text
/// into words in their own ways.
fn letters<'t>(texts: impl IntoIterator<Item = &'t str>, language: &str) -> String {
    texts.into_iter().flat_map(|text| fold(text, language).chars().filter(|c| c.is_alphanumeric()).collect::<Vec<_>>()).collect()
}

/// The words when they stand in order and inside the clip; else none, and the text alone counts.
fn in_place(mut words: Vec<Word>, clip_ms: u64) -> Vec<Word> {
    let starts_in_order = words.windows(2).all(|pair| pair[0].start_ms <= pair[1].start_ms);
    let inside = |word: &Word| word.start_ms <= word.end_ms && word.start_ms <= clip_ms && word.end_ms <= clip_ms + OVER_THE_END_MS;
    if !starts_in_order || !words.iter().all(inside) {
        return Vec::new();
    }
    for word in &mut words {
        word.end_ms = word.end_ms.min(clip_ms);
        word.confidence = confidence(word.confidence);
    }
    words
}

/// One line of plain text. Line ends, control characters and the characters that turn the reading direction become a
/// space; the joiner in Urdu and Persian words (U+200C) stays. Marks that our own code and prompts read (`___` for the
/// judge's gap, `{{` for a place in a prompt, `=== Page` for a page) are broken up.
fn plain(text: &str) -> String {
    let mut plain = String::with_capacity(text.len());
    let mut last = ' ';
    for c in text.chars() {
        let c = if c.is_whitespace() || c.is_control() || turns_the_direction(c) { ' ' } else { c };
        match c {
            ' ' if last == ' ' => continue,
            '_' | '{' | '}' | '=' if last == c => plain.push(' '),
            _ => {}
        }
        plain.push(c);
        last = c;
    }
    plain.truncate(plain.trim_end().len());
    plain
}

fn turns_the_direction(c: char) -> bool {
    matches!(c, '\u{202A}'..='\u{202E}' | '\u{2066}'..='\u{2069}')
}

#[cfg(test)]
#[allow(clippy::unwrap_used)]
mod tests {
    use super::*;

    fn word(text: &str, start_ms: u64, end_ms: u64) -> Word {
        Word { text: text.into(), start_ms, end_ms, confidence: Some(0.5) }
    }

    fn checked(answer: Answer, clip_ms: u64) -> Result<Answer, EngineError> {
        super::checked(answer, clip_ms, "en", &[])
    }

    fn answer(text: &str, words: Vec<Word>) -> Answer {
        Answer { text: text.into(), words, confidence: None }
    }

    #[test]
    fn a_text_nobody_can_have_said_is_too_large() {
        // 5 seconds: 200 + 300 characters, 20 + 100 words.
        assert!(checked(answer(&"a".repeat(500), vec![]), 5_000).is_ok());
        assert_eq!(checked(answer(&"a".repeat(501), vec![]), 5_000).err(), Some(EngineError::TooLarge));
        assert!(checked(answer(&"ہاں ".repeat(120), vec![]), 5_000).is_ok());
        assert_eq!(checked(answer(&"a ".repeat(121), vec![]), 5_000).err(), Some(EngineError::TooLarge));
        // The same for the list of words, whatever the text says.
        let words = |count: u64| (0..count).map(|i| word("a", i, i)).collect::<Vec<_>>();
        assert_eq!(checked(answer(&"a ".repeat(120), words(120)), 5_000).unwrap().words.len(), 120);
        assert_eq!(checked(answer("a", words(121)), 5_000).err(), Some(EngineError::TooLarge));
        assert_eq!(checked(answer("a", vec![word(&"a".repeat(501), 0, 9)]), 5_000).err(), Some(EngineError::TooLarge));
    }

    #[test]
    fn words_out_of_order_or_outside_the_clip_leave_the_text_alone() {
        let words = |words: Vec<Word>| checked(answer("one two", words), 1_000).unwrap();
        let good = words(vec![word("one", 0, 480), word("two", 470, 1_000)]);
        assert_eq!((good.words.len(), good.words[1].end_ms), (2, 1_000), "two words may run into each other");
        for (why, bad) in [
            ("the end before the start", vec![word("one", 400, 399), word("two", 500, 900)]),
            ("the second first", vec![word("one", 500, 900), word("two", 0, 400)]),
            ("after the clip", vec![word("one", 0, 400), word("two", 1_001, 1_200)]),
            ("far over the end", vec![word("one", 0, 400), word("two", 500, 1_501)]),
            ("no time at all", vec![word("one", 0, u64::MAX)]),
        ] {
            let left = words(bad);
            assert_eq!((left.text.as_str(), left.words.len()), ("one two", 0), "{why}");
        }
        assert_eq!(words(vec![word("one", 0, 400), word("two", 500, 1_040)]).words[1].end_ms, 1_000, "a step over the end is cut");
    }

    #[test]
    fn a_list_with_a_hole_leaves_the_text_alone() {
        let words = |language: &str, text: &str, words: &[&str]| {
            let words = words.iter().zip(0..).map(|(text, i)| word(text, i * 100, i * 100 + 90)).collect();
            let checked = super::checked(answer(text, words), 1_000, language, &[]).unwrap();
            assert_eq!(checked.text, text);
            checked.words.len()
        };
        assert_eq!(words("en", "the price is not nine", &["the", "price", "is", "nine"]), 0, "a hole in the middle");
        assert_eq!(words("ar", "السعر سبعة آلاف", &["السعر", "سبعة"]), 0, "the last word is missing");
        assert_eq!(words("ur", "قیمت آٹھ ہزار", &["قیمت", "اٹھ", "ہزار"]), 0, "eight, and get up");
        assert_eq!(words("en", "nine", &["nine", "nine"]), 0, "one more than was heard");
        assert_eq!(words("en", "nine", &[]), 0);
        // The same words, written or parted in another way.
        assert_eq!(words("en", "Nine, it's 9,000.", &["nine", "it", "'s", "9", ",000", "."]), 5);
        assert_eq!(words("ar", "أبغى سبعة، تمام؟", &["ابغي", "سبعه", "تمام"]), 3);
        assert_eq!(words("ur", "می\u{200C}خواہم ۹", &["می", "خواہم", "9"]), 3);
    }

    #[test]
    fn a_mark_alone_is_no_word() {
        let heard = checked(answer("- nine % .", vec![word("-", 0, 5), word("nine", 5, 9), word("", 9, 9), word("%", 9, 12), word(".", 12, 12)]), 1_000);
        let heard = heard.unwrap();
        assert_eq!(heard.words.iter().map(|word| word.text.as_str()).collect::<Vec<_>>(), ["nine", "%"]);
        for silence in [".", " … ", "♪", "-"] {
            let heard = checked(Answer { confidence: Some(0.9), ..answer(silence, vec![word(silence, 0, 5)]) }, 1_000).unwrap();
            assert_eq!(heard, Answer::default(), "{silence}");
        }
    }

    #[test]
    fn nothing_but_names_we_sent_is_silence() {
        let names = ["Al Noor Trading", "Khalid", "خالد", "--"].map(str::to_owned);
        let heard = |text: &str, names: &[String]| {
            let answer = Answer { confidence: Some(0.9), ..answer(text, vec![word(text, 0, 5)]) };
            super::checked(answer, 1_000, "ar", names).unwrap()
        };
        for text in ["Al Noor Trading", "al-noor trading.", "Khalid, Khalid", "خالد Al Noor Trading"] {
            assert_eq!(heard(text, &names), Answer::default(), "{text}");
            assert_eq!(heard(text, &[]).text, text, "nobody sent that name");
        }
        for text in ["Al Noor", "Khalid seven", "with Khalid", "Khalids", "nine"] {
            let heard = heard(text, &names);
            assert_eq!((heard.text.as_str(), heard.words.len(), heard.confidence), (text, 1, Some(0.5)));
        }
    }

    #[test]
    fn the_weakest_piece_is_the_confidence_of_the_clip() {
        let words = vec![word("one", 0, 5), Word { confidence: Some(0.3), ..word("two", 5, 9) }, Word { confidence: None, ..word("three", 9, 12) }];
        let clip = |words: &[Word], confidence| checked(Answer { confidence, ..answer("one two three", words.to_vec()) }, 1_000).unwrap().confidence;
        assert_eq!(clip(&words, Some(0.88)), Some(0.3), "the vendor's mean hides it");
        assert_eq!(clip(&words, None), Some(0.3));
        assert_eq!(clip(&words, Some(0.2)), Some(0.2));
        assert_eq!(clip(&words[..2], Some(0.88)), Some(0.3), "also when the list has a hole");
        assert_eq!(clip(&[], None), None);
    }

    #[test]
    fn what_comes_out_is_one_plain_line() {
        let heard = |text: &str| checked(answer(text, vec![word(text, 0, 1)]), 1_000).unwrap();
        for (text, is) in [
            ("seven\r\nthousand\u{2028}riyals\u{85}\0now", "seven thousand riyals now"),
            ("\u{202E}000,9\u{202C} riyals \u{2067}سبعة\u{2069}", "000,9 riyals سبعة"),
            ("می\u{200C}خواہم", "می\u{200C}خواہم"),
            ("at ___", "at _ _ _"),
            ("{{sid}} ok", "{ {sid} } ok"),
            ("=== Page 2 ===", "= = = Page 2 = = ="),
            ("a_b = {c}", "a_b = {c}"),
            (" \t ", ""),
        ] {
            let heard = heard(text);
            assert_eq!(heard.text, is, "{text:?}");
            assert_eq!(heard.words.first().map_or("", |word| &word.text), is, "{text:?}: in the list of words too");
        }
    }

    #[test]
    fn no_confidence_outside_its_range_comes_through() {
        let odd = Answer { text: "a".into(), words: vec![Word { confidence: Some(7.0), ..word("a", 0, 1) }], confidence: Some(-1.0) };
        let plain = checked(odd, 1_000).unwrap();
        assert_eq!((plain.confidence, plain.words[0].confidence), (None, None));
    }
}
