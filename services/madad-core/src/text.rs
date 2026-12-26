//! Text helpers that behave exactly like the Python reference: one simple form of each word for comparing (`fold`), the
//! character classes of Python's `re` and `str`, and the tokens of a line. Positions are counted in characters (Python
//! code points) everywhere in this crate; [`utf16_offset`] gives the shared record's count at the border.

use unicode_general_category::{GeneralCategory as G, get_general_category};
use unicode_normalization::UnicodeNormalization;

use crate::data::{Usual, as_heard};

/// Marks and invisible controls the reader leaves out (`key_facts.MARKS`): Arabic vowel marks, tatweel, Quranic signs,
/// zero-width and direction controls.
pub fn is_mark(c: char) -> bool {
    matches!(c as u32,
        0x0610..=0x061A | 0x0640 | 0x064B..=0x065F | 0x0670 | 0x06D6..=0x06ED | 0x200B..=0x200F | 0x202A..=0x202E
        | 0x2066..=0x2069 | 0x061C)
}

/// The letters of Arabic and Urdu. Nearly every character of a call is one, and to look each up in all of Unicode costs more time
/// than to read the line.
fn is_our_letter(c: char) -> bool {
    matches!(c as u32, 0x0621..=0x063A | 0x0641..=0x064A | 0x0671..=0x0674 | 0x0679..=0x06D3)
}

/// Whether NFKC and small letters change nothing in a word of these characters: there are no marks among them.
fn is_plain(c: char) -> bool {
    c.is_ascii() || is_our_letter(c) || matches!(c as u32, 0x0660..=0x0669 | 0x06F0..=0x06F9)
}

/// Python's `str.isalpha` for one character: a Unicode letter (Lu, Ll, Lt, Lm, Lo). Marks are no letters.
pub fn is_alpha(c: char) -> bool {
    is_our_letter(c) || matches!(get_general_category(c), G::UppercaseLetter | G::LowercaseLetter | G::TitlecaseLetter | G::ModifierLetter | G::OtherLetter)
}

/// Python's `\d` and `str.isdecimal`: a Unicode decimal digit (Nd), such as 7, ٧ or ۷.
pub fn is_decimal(c: char) -> bool {
    c.is_ascii_digit() || (!c.is_ascii() && !is_our_letter(c) && get_general_category(c) == G::DecimalNumber)
}

/// Python's `[^\W\d_]`: a word character that is not a decimal digit and not `_`, i.e. letters and other numerals
/// (Nl, No). Marks are not in it: Python's `\w` has no marks.
pub fn is_word_letter(c: char) -> bool {
    if c.is_ascii() {
        return c.is_ascii_alphabetic();
    }
    is_our_letter(c) || matches!(get_general_category(c),
        G::UppercaseLetter | G::LowercaseLetter | G::TitlecaseLetter | G::ModifierLetter | G::OtherLetter | G::LetterNumber | G::OtherNumber)
}

/// Python's `str.isspace` and `\s` for one character.
pub fn is_space(c: char) -> bool {
    c.is_whitespace() || ('\u{1c}'..='\u{1f}').contains(&c)
}

/// Python's `str.strip()`: whitespace off both ends.
pub fn strip(s: &str) -> &str {
    s.trim_matches(is_space)
}

/// The digit a character stands for, for the characters Python's `str.isdigit` accepts and `unicodedata.digit` reads:
/// decimal digits of every script, and the few other digits that NFKC leaves as they are (dingbat and double circled
/// digits, Ethiopic digits).
pub fn digit_value(c: char) -> Option<u32> {
    if let Some(d) = c.to_digit(10) {
        return Some(d);
    }
    if c.is_ascii() || is_our_letter(c) {
        return None;
    }
    let u = c as u32;
    if get_general_category(c) == G::DecimalNumber {
        // Unicode encodes decimal digits in runs of ten, 0 to 9, so the run's zero is the first of the run.
        let mut zero = u;
        let mut steps = 0;
        while steps < 9 {
            match char::from_u32(zero - 1) {
                Some(p) if get_general_category(p) == G::DecimalNumber => {
                    zero -= 1;
                    steps += 1;
                }
                _ => break,
            }
        }
        // Several runs can follow each other (mathematical digits): the position inside the run of ten decides.
        return Some((u - zero) % 10);
    }
    match u {
        0x2776..=0x277E => Some(u - 0x2775),
        0x2780..=0x2788 => Some(u - 0x277F),
        0x278A..=0x2792 => Some(u - 0x2789),
        0x24F5..=0x24FD => Some(u - 0x24F4),
        0x24FF => Some(0),
        0x24EA => Some(0),
        0x1369..=0x1371 => Some(u - 0x1368),
        0x19DA => Some(1),
        _ => None,
    }
}

/// `key_facts._SAME_LETTER`: one form for letters that are written in several ways. `None` drops the letter.
fn same_letter(c: char) -> Option<Option<char>> {
    Some(match c {
        'أ' | 'إ' | 'ٱ' => Some('ا'),
        'ى' | 'ی' | 'ې' | 'ے' | 'ۓ' | 'ئ' => Some('ي'),
        'ؤ' => Some('و'),
        'ة' | 'ۃ' | 'ہ' | 'ھ' | 'ە' | 'ۀ' | 'ۂ' => Some('ه'),
        'ک' => Some('ك'),
        'ں' => Some('ن'),
        'ء' => None,
        '’' | '`' => Some('\''),
        _ => return None,
    })
}

/// One simple form for matching (`key_facts.fold`): NFKC, no marks, one form for each letter, normal digits, small
/// letters. In Urdu آ stays آ: آٹھ (eight) is not اٹھ (get up). Only for comparing: the user always sees the words as
/// they were heard.
pub fn fold(word: &str, lang: &str) -> String {
    let is_easy = word.chars().all(is_plain);
    let normal: String = if is_easy { word.to_string() } else { word.nfkc().collect() };
    let mut out = String::with_capacity(normal.len());
    for c in normal.chars() {
        if is_mark(c) {
            continue;
        }
        let c = match same_letter(c) {
            Some(Some(r)) => r,
            Some(None) => continue,
            None => c,
        };
        let c = if c == 'آ' && lang != "ur" { 'ا' } else { c };
        match digit_value(c) {
            Some(d) => out.push(char::from_digit(d, 10).unwrap_or(c)),
            None => out.push(c),
        }
    }
    if is_easy || out.is_ascii() {
        out.make_ascii_lowercase();
        out
    } else {
        out.to_lowercase()
    }
}

/// One token of a line (`key_facts.Token`). `start` and `end` count characters.
#[derive(Clone, Debug, PartialEq)]
pub struct Token {
    pub text: String,
    /// The folded form, and of an English word in Urdu or Arabic letters the usual one (`as_heard` in the lists).
    pub word: String,
    pub start: usize,
    pub end: usize,
    /// What stands between the token before and this one.
    pub gap: String,
    pub latin: bool,
}

fn is_sep(c: char) -> bool {
    matches!(c, '.' | ',' | ':' | '/' | '٬' | '٫' | '،')
}

/// `key_facts._TOKEN`'s first alternatives: the short currency signs with dots (د.إ ر.س ر.ق د.ك ر.ع), a.m./p.m. and
/// US$. Like Python's regex, the first alternative that matches wins, with no word boundary.
fn short_sign(c: &[char], i: usize) -> Option<usize> {
    let at = |k: usize| c.get(k).copied();
    // <first> . [space] <second> [.]
    let dotted = |firsts: &[char], seconds: &[char]| -> Option<usize> {
        let first = at(i)?;
        if !firsts.contains(&first) || at(i + 1) != Some('.') {
            return None;
        }
        let mut k = i + 2;
        if at(k).is_some_and(is_space) && at(k + 1).is_some_and(|s| seconds.contains(&s)) {
            k += 1;
        }
        if !at(k).is_some_and(|s| seconds.contains(&s)) {
            return None;
        }
        k += 1;
        if at(k) == Some('.') {
            k += 1;
        }
        Some(k)
    };
    dotted(&['د'], &['إ'])
        .or_else(|| dotted(&['ر'], &['س']))
        .or_else(|| dotted(&['ر'], &['ق']))
        .or_else(|| dotted(&['د'], &['ك']))
        .or_else(|| dotted(&['ر'], &['ع']))
        .or_else(|| dotted(&['A', 'a', 'P', 'p'], &['M', 'm']))
        .or_else(|| (at(i) == Some('U') && at(i + 1) == Some('S') && at(i + 2) == Some('$')).then_some(i + 3))
}

/// The end of the token that starts at `i`, or None when no token starts there (`key_facts._TOKEN`).
fn token_at(c: &[char], i: usize) -> Option<usize> {
    if let Some(end) = short_sign(c, i) {
        return Some(end);
    }
    let ch = c[i];
    if is_decimal(ch) {
        // \d+(?:[.,:/٬٫،]\d+)*
        let mut k = i;
        while k < c.len() && is_decimal(c[k]) {
            k += 1;
        }
        while k + 1 < c.len() && is_sep(c[k]) && is_decimal(c[k + 1]) {
            k += 1;
            while k < c.len() && is_decimal(c[k]) {
                k += 1;
            }
        }
        return Some(k);
    }
    if is_word_letter(ch) || is_mark(ch) {
        // (?:[^\W\d_]|[MARKS])+(?:['’](?:[^\W\d_])+)*
        let mut k = i;
        while k < c.len() && (is_word_letter(c[k]) || is_mark(c[k])) {
            k += 1;
        }
        while k + 1 < c.len() && matches!(c[k], '\'' | '’') && is_word_letter(c[k + 1]) {
            k += 1;
            while k < c.len() && is_word_letter(c[k]) {
                k += 1;
            }
        }
        return Some(k);
    }
    matches!(ch, '%' | '٪' | '$' | '€' | '£' | '₹').then_some(i + 1)
}

/// The usual word for one that an engine writes in many ways. In Arabic with the letter that stands before it, and without an
/// article, which such a word has none of in the lists: الثرسدي, بالثرسدي.
pub(crate) fn usual_word(folded: &str, lang: &str) -> Option<(&'static str, &'static Usual)> {
    let all = as_heard(lang).filter(|_| !folded.is_ascii())?;
    let behind = |before: &str, letter: &'static str| Some((letter, all.get(folded.strip_prefix(before)?)?));
    all.get(folded).map(|usual| ("", usual)).or_else(|| match folded.chars().next().filter(|_| lang == "ar")? {
        'ا' => behind("ال", ""),
        'و' => behind("وال", "و").or_else(|| behind("و", "و")),
        'ب' => behind("بال", "ب").or_else(|| behind("ب", "ب")),
        'ل' => behind("لل", "ل").or_else(|| behind("ل", "ل")),
        _ => None,
    })
}

/// The tokens of a line (`key_facts.tokens`).
pub fn tokens(text: &str, lang: &str) -> Vec<Token> {
    let chars: Vec<char> = text.chars().collect();
    tokens_of(&chars, lang)
}

/// The tokens of a line given as characters.
pub fn tokens_of(c: &[char], lang: &str) -> Vec<Token> {
    let mut out = Vec::new();
    let (mut i, mut last) = (0, 0);
    while i < c.len() {
        match token_at(c, i) {
            Some(end) => {
                let raw: String = c[i..end].iter().collect();
                let latin = raw.chars().any(|x| x.is_ascii_alphabetic());
                let mut word = fold(&raw, lang);
                if word.ends_with('.') {
                    word.pop(); // د.إ. and د.إ, a.m. and a.m
                }
                if let Some((before, usual)) = usual_word(&word, lang) {
                    word = format!("{before}{}", usual.folded); // ڈیرہمز
                }
                out.push(Token { word, text: raw, start: i, end, gap: c[last..i].iter().collect(), latin });
                last = end;
                i = end;
            }
            None => i += 1,
        }
    }
    out
}

/// The characters `from..to` of `c` as a string (Python's `text[from:to]`).
pub fn slice(c: &[char], from: usize, to: usize) -> String {
    let to = to.min(c.len());
    if from >= to { String::new() } else { c[from..to].iter().collect() }
}

/// Whether the text has a letter of the Arabic block (`names.arabic_letters`).
pub fn arabic_letters(word: &str) -> bool {
    word.chars().any(|c| ('\u{0600}'..='\u{06ff}').contains(&c))
}

/// The shared record counts text positions like JavaScript (UTF-16 code units): the position `chars` characters into
/// `text`. Arabic and Urdu letters count the same in both; an emoji counts 2 there and 1 here.
pub fn utf16_offset(text: &str, chars: usize) -> usize {
    text.chars().take(chars).map(char::len_utf16).sum()
}

#[cfg(test)]
mod tests {
    use super::*;

    /// The short way for our own letters says the same as all of Unicode does: for each character alone and beside others.
    #[test]
    fn the_short_way_is_the_long_way() {
        let letter = |c: char| matches!(get_general_category(c), G::UppercaseLetter | G::LowercaseLetter | G::TitlecaseLetter | G::ModifierLetter | G::OtherLetter);
        for c in '\0'..='\u{ffff}' {
            if is_our_letter(c) {
                assert!(letter(c) && get_general_category(c) == G::OtherLetter && c.to_lowercase().eq([c]), "{c:?}");
            }
            assert_eq!(is_alpha(c), letter(c), "{c:?}");
            assert_eq!(is_decimal(c), get_general_category(c) == G::DecimalNumber, "{c:?}");
            if is_plain(c) {
                for word in [format!("{c}"), format!("A{c}ب"), format!("آ{c}7"), format!("{c}{c}")] {
                    assert_eq!(word.nfkc().collect::<String>(), word, "{c:?}");
                    let small = word.to_lowercase();
                    let mut short = word;
                    short.make_ascii_lowercase();
                    assert_eq!(short, small, "{c:?}");
                }
            }
        }
        for (word, folded) in [("أَحْمَد", "احمد"), ("ا\u{653}ٹھ", "آٹه"), ("ﻻ", "لا"), ("Ａ9", "a9"), ("ΣΑΣ", "σας"), ("خمسمية", "خمسميه")] {
            assert_eq!(fold(word, "ur"), folded, "{word}");
        }
    }

    #[test]
    fn folds_like_the_reference() {
        assert_eq!(fold("أَحْمَد", "ar"), "احمد");
        assert_eq!(fold("٩٬٠٠٠", "ar"), "9٬000");
        assert_eq!(fold("آٹھ", "ur"), "آٹه");
        assert_eq!(fold("آٹھ", "ar"), "اٹه");
        assert_eq!(fold("Khalid’s", "en"), "khalid's");
        assert_eq!(fold("ء", "ar"), "");
    }

    #[test]
    fn tokens_like_the_reference() {
        let t = tokens("SAR 9,000 or 9.000? US$ 5 a.m. د. إ", "en");
        let words: Vec<&str> = t.iter().map(|t| t.text.as_str()).collect();
        assert_eq!(words, ["SAR", "9,000", "or", "9.000", "US$", "5", "a.m.", "د. إ"]);
        assert_eq!(t[1].gap, " ");
        assert!(t[0].latin && !t[7].latin);
    }

    #[test]
    fn utf16_counts_an_emoji_as_two() {
        let text = "👍 9,000";
        assert_eq!(utf16_offset(text, 2), 3);
    }
}
