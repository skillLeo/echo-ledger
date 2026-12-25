//! One text: its characters, its words, and places in it. The shared rules count characters, the contract counts UTF-16
//! units; the change from one to the other happens only here.

pub(super) use madad_core::key_facts::language;
use madad_core::text::{Token, is_mark, tokens_of};

use crate::record::Place;

pub(super) fn has_lists(lang: &str) -> bool {
    madad_core::key_facts::LANGS.contains(&lang)
}

/// Urdu in Latin letters is read with the words of Urdu in Latin letters, whatever the engine calls it, and the other way round.
fn as_written<'a>(text: &str, lang: &'a str) -> &'a str {
    let letters = || text.chars().filter(|c| c.is_alphabetic());
    let other = letters().filter(|c| !c.is_ascii()).count();
    match language(lang) {
        "ur" if other == 0 && letters().next().is_some() => "ur-Latn",
        "ur-Latn" if other * 2 > letters().count() => "ur",
        lang => lang,
    }
}

/// A text with its words. Places inside this module count characters, `[from, to)`.
pub(super) struct Text<'a> {
    pub raw: &'a str,
    pub lang: &'a str,
    pub chars: Vec<char>,
    pub words: Vec<Token>,
    /// Where each character begins, in UTF-16 units; one more for the end.
    units: Vec<usize>,
}

impl<'a> Text<'a> {
    pub fn new(raw: &'a str, lang: &'a str) -> Self {
        let lang = as_written(raw, lang);
        let chars: Vec<char> = raw.chars().collect();
        let words = tokens_of(&chars, lang);
        let mut units = Vec::with_capacity(chars.len() + 1);
        let mut at = 0;
        units.push(0);
        for c in &chars {
            at += c.len_utf16();
            units.push(at);
        }
        Text { raw, lang, chars, words, units }
    }

    /// Characters to UTF-16 units.
    pub fn place(&self, (from, to): (usize, usize)) -> Place {
        let last = self.chars.len();
        [self.units[from.min(last)], self.units[to.min(last)]]
    }

    /// UTF-16 units to characters. `None`: not a place of this text.
    pub fn span(&self, [from, to]: Place) -> Option<(usize, usize)> {
        let span = (self.units.binary_search(&from).ok()?, self.units.binary_search(&to).ok()?);
        (span.0 < span.1).then_some(span)
    }

    pub fn slice(&self, (from, to): (usize, usize)) -> String {
        madad_core::text::slice(&self.chars, from, to)
    }

    /// What stands between two places.
    pub fn between(&self, end: usize, start: usize) -> &[char] {
        if end <= start && start <= self.chars.len() { &self.chars[end..start] } else { &[] }
    }

    /// What stands behind word `k`, up to the next one or the end.
    pub fn behind(&self, k: usize) -> &[char] {
        let end = self.words.get(k).map_or(self.chars.len(), |w| w.end);
        self.between(end, self.words.get(k + 1).map_or(self.chars.len(), |w| w.start))
    }

    /// The words `[from, to)` that touch the place.
    pub fn words_at(&self, (start, end): (usize, usize)) -> (usize, usize) {
        let from = self.words.partition_point(|w| w.end <= start);
        (from, self.words.partition_point(|w| w.start < end).max(from))
    }

    /// From the first to the last of the words `[from, to)`.
    pub fn span_of(&self, (from, to): (usize, usize)) -> Option<(usize, usize)> {
        let (first, last) = (self.words.get(from)?, self.words.get(to.checked_sub(1)?)?);
        (first.start < last.end).then_some((first.start, last.end))
    }

    /// The place, grown to whole words with their marks: what the contract calls whole.
    pub fn whole(&self, (mut from, mut to): (usize, usize)) -> (usize, usize) {
        while from > 0 && self.inside(from) {
            from -= 1;
        }
        while to < self.chars.len() && self.inside(to) {
            to += 1;
        }
        (from, to)
    }

    /// The place with the marks that belong to its last letter, for one that cannot grow to whole words.
    pub fn with_marks(&self, (from, mut to): (usize, usize)) -> (usize, usize) {
        while self.chars.get(to).copied().is_some_and(joins) {
            to += 1;
        }
        (from, to)
    }

    /// Whether position `p` cuts a word, a number or a sign.
    fn inside(&self, p: usize) -> bool {
        let at = |k: Option<usize>| k.and_then(|k| self.chars.get(k)).copied().unwrap_or(' ');
        let (before, here) = (at(p.checked_sub(1)), at(Some(p)));
        if joins(here) || before == '\u{200d}' || (in_word(before) && in_word(here)) {
            return true;
        }
        let digit = |c: char| c.is_numeric();
        let letter = |c: char| in_word(c) && !digit(c);
        let (two_before, next) = (at(p.checked_sub(2)), at(Some(p + 1)));
        (letter(before) && sign_in_word(here) && letter(next))
            || (letter(two_before) && sign_in_word(before) && letter(here))
            || (digit(before) && sign_in_number(here) && digit(next))
            || (digit(two_before) && sign_in_number(before) && digit(here))
    }

    /// Whether a sentence ends in these characters.
    pub fn stops(gap: &[char]) -> bool {
        gap.iter().any(|c| matches!(c, '.' | '!' | '?' | '؟' | '۔' | ';' | '؛' | ':' | '…' | '\n'))
    }

    /// Whether a part of a sentence ends in these characters.
    pub fn pauses(gap: &[char]) -> bool {
        Self::stops(gap) || gap.iter().any(|c| matches!(c, ',' | '،' | '—' | '–')) || gap.windows(3).any(|w| w == [' ', '-', ' '])
    }

    pub fn asks(gap: &[char]) -> bool {
        gap.iter().any(|c| matches!(c, '?' | '؟'))
    }
}

/// can't, twenty-five
fn sign_in_word(c: char) -> bool {
    matches!(c, '\'' | '’' | '-')
}

/// 5,000 and 3:30 and 15/1
fn sign_in_number(c: char) -> bool {
    matches!(c, '.' | ',' | ':' | '/' | '٫' | '٬')
}

fn in_word(c: char) -> bool {
    c.is_alphanumeric() || is_mark(c) || joins(c)
}

/// A sign that belongs to the character before it: accents, vowel marks, the parts of an emoji.
fn joins(c: char) -> bool {
    if c.is_ascii() {
        return false;
    }
    matches!(c as u32,
        0x0300..=0x036F | 0x0483..=0x0489 | 0x0591..=0x05BD | 0x05BF..=0x05C7 | 0x0610..=0x061A | 0x064B..=0x065F | 0x0670
        | 0x06D6..=0x06DC | 0x06DF..=0x06E4 | 0x06E7..=0x06E8 | 0x06EA..=0x06ED | 0x0711 | 0x0730..=0x074A | 0x07A6..=0x07B0
        | 0x0816..=0x082D | 0x0859..=0x085B | 0x0897..=0x089F | 0x08CA..=0x0903 | 0x093A..=0x093C | 0x093E..=0x094F
        | 0x0951..=0x0957 | 0x0962..=0x0963 | 0x200C..=0x200D | 0x1AB0..=0x1ACE | 0x1DC0..=0x1DFF | 0x20D0..=0x20F0
        | 0x302A..=0x302F | 0x3099..=0x309A | 0xFE00..=0xFE0F | 0xFE20..=0xFE2F | 0x1F3FB..=0x1F3FF | 0xE0020..=0xE007F
        | 0xE0100..=0xE01EF)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn places_count_like_javascript() {
        let text = Text::new("👍🏽 9,000 ريال", "ar");
        assert_eq!(text.place(text.whole((3, 8))), [5, 10]);
        assert_eq!(text.span([5, 10]), Some((3, 8)));
        assert_eq!(text.span([1, 10]), None, "in the middle of an emoji");
        assert_eq!(text.span([5, 5]), None, "empty");
        assert_eq!(text.span([5, 400]), None, "behind the end");
    }

    #[test]
    fn a_place_grows_to_whole_words() {
        let whole = |t: &str, from: usize, to: usize| {
            let text = Text::new(t, "en");
            text.slice(text.whole((from, to)))
        };
        assert_eq!(whole("I can’t pay", 2, 5), "can’t");
        assert_eq!(whole("twenty-five riyals", 7, 11), "twenty-five");
        assert_eq!(whole("5,000 riyals", 0, 1), "5,000");
        assert_eq!(whole("cafe\u{301} on 5", 0, 4), "cafe\u{301}");
        assert_eq!(whole("5 - 6 days", 0, 1), "5");
        assert_eq!(whole("و\u{64e}خمسين", 2, 5), "و\u{64e}خمسين");
    }

    #[test]
    fn a_language_is_found_in_its_tag() {
        assert_eq!(["ar-SA", "en_GB", "ur-Latn-PK", "ur-PK", "hi"].map(language), ["ar", "en", "ur-Latn", "ur", "hi"]);
    }
}
