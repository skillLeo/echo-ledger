//! One text: its characters, its words, and places in it. The shared rules count characters, the contract counts UTF-16
//! units; the change from one to the other happens only here.

pub(super) use madad_core::key_facts::language;
use madad_core::text::{Token, tokens_of};

use crate::edges::{is_added, is_blank, is_inside};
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

    /// The place, grown to whole words with their marks, and without the signs at its ends that nobody sees: what the contract calls
    /// whole.
    pub fn whole(&self, at: (usize, usize)) -> (usize, usize) {
        let (mut from, mut to) = self.seen(at);
        while from > 0 && self.inside(from) {
            from -= 1;
        }
        while to < self.chars.len() && self.inside(to) {
            to += 1;
        }
        (from, to)
    }

    /// The place with the marks that belong to its last letter, for one that cannot grow to whole words.
    pub fn with_marks(&self, at: (usize, usize)) -> (usize, usize) {
        let (from, mut to) = self.seen(at);
        while self.chars.get(to).copied().is_some_and(is_added) {
            to += 1;
        }
        (from, to)
    }

    /// The place without space and without signs that nobody sees at its ends. The shared rules count them as a part of the word.
    fn seen(&self, (from, to): (usize, usize)) -> (usize, usize) {
        let Some(chars) = self.chars.get(from..to) else { return (from, to) };
        let first = chars.iter().position(|c| !is_blank(*c));
        let last = chars.iter().rposition(|c| !is_blank(*c));
        first.zip(last).map_or((from, to), |(first, last)| (from + first, from + last + 1))
    }

    /// Whether position `p` cuts a word, a number or a sign.
    fn inside(&self, p: usize) -> bool {
        is_inside(self.chars[..p].iter().rev().copied(), self.chars[p..].iter().copied())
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
