//! One text: its characters, its words, and places in it. The shared rules count characters, the contract counts UTF-16
//! units; the change from one to the other happens only here.

use std::borrow::Cow;

use madad_core::glued::part;
pub(super) use madad_core::key_facts::language;
use madad_core::names::NameList;
use madad_core::text::{Token, tokens_of};

use crate::edges::{is_added, is_blank, is_inside};
use crate::record::Place;

pub(super) fn has_lists(lang: &str) -> bool {
    madad_core::key_facts::LANGS.contains(&lang)
}

/// The language of the Arabic or Urdu words in a line that is read as English. An engine gives a line in two languages the one of most of
/// its words, and the English lists know no مو. The other lists do not know all that is said in English ("one fifty", "March"), so the
/// line keeps its own, and only a "not" is looked for in both.
fn beside_english(text: &str, lang: &str) -> Option<&'static str> {
    if language(lang) != "en" || !text.chars().any(is_arabic) {
        return None;
    }
    // Urdu writes these two in its own way, also in a word that has no other letter of its own: کل, کی.
    let other = if text.contains(['ک', 'ی']) { "ur" } else { madad_core::key_facts::guess_lang(text) };
    ["ar", "ur"].contains(&other).then_some(other)
}

/// Whether these words show by their letters that they are of the other one of the two languages. Many show nothing: مت is a "not" in Urdu,
/// and مو one in Arabic. (Some write ك and ي also in Urdu, and چ in Arabic, so these say nothing.)
fn is_surely_not(other: &str, words: &[char]) -> bool {
    let letters = if other == "ar" { ['ٹ', 'ڈ', 'ڑ', 'ں', 'ے', 'ہ', 'ھ', 'ک', 'ی'].as_slice() } else { &['ة', 'ى', 'أ', 'إ'] };
    words.iter().any(|c| letters.contains(c))
}

/// Where such a line has a "not" in an Arabic or Urdu word. It may have words of both, so each row of them is read in every language that it
/// can be.
fn nots_beside_english(text: &str, lang: &str) -> Vec<(usize, usize)> {
    if beside_english(text, lang).is_none() {
        return Vec::new();
    }
    let chars: Vec<char> = text.chars().collect();
    let mut rows: Vec<(usize, usize)> = Vec::new();
    for at in (0..chars.len()).filter(|at| is_arabic(chars[*at])) {
        match rows.last_mut() {
            Some((_, to)) if !chars[*to..at].iter().any(|c| c.is_alphabetic()) => *to = at + 1,
            _ => rows.push((at, at + 1)),
        }
    }
    let mut found = Vec::new();
    for other in ["ar", "ur"] {
        let own: Vec<(usize, usize)> = rows.iter().copied().filter(|(from, to)| !is_surely_not(other, &chars[*from..*to])).collect();
        if own.is_empty() {
            continue;
        }
        let nots = madad_core::key_facts::read(text, Some(other)).into_iter().filter(|fact| fact.kind == "not");
        let places = nots.filter_map(|fact| Some((usize::try_from(fact.start).ok()?, usize::try_from(fact.end).ok()?)));
        found.extend(places.filter(|(from, to)| own.iter().any(|row| *from < row.1 && row.0 < *to)));
    }
    found.sort_unstable();
    found.dedup();
    found
}

/// Urdu in Latin letters is read with the words of Urdu in Latin letters, whatever the engine calls it, and the other way round.
pub(super) fn as_written<'a>(text: &str, lang: &'a str) -> &'a str {
    let letters = || text.chars().filter(|c| c.is_alphabetic());
    let other = letters().filter(|c| !c.is_ascii()).count();
    match language(lang) {
        "ur" if other == 0 && letters().next().is_some() => "ur-Latn",
        "ur-Latn" if other * 2 > letters().count() => "ur",
        lang => lang,
    }
}

/// The letters of Arabic and Urdu. Their digits and marks alone say nothing about the language.
fn is_arabic(c: char) -> bool {
    c.is_alphabetic() && matches!(c, '\u{0600}'..='\u{06ff}' | '\u{fb50}'..='\u{fdff}' | '\u{fe70}'..='\u{feff}')
}

/// Where each character begins, in UTF-16 units; one more for the end.
pub(super) fn units(text: &str) -> Vec<usize> {
    let mut at = 0;
    let ends = text.chars().map(|c| {
        at += c.len_utf16();
        at
    });
    std::iter::once(0).chain(ends).collect()
}

/// A text with its words. Places inside this module count characters, `[from, to)`, of the text as it is read.
pub(super) struct Text<'a> {
    /// What came in.
    pub raw: &'a str,
    /// The same, but for what an ear heard: a "not" that its engine wrote into another word stands apart here, مو كراتشي for موكراتشي.
    pub read: Cow<'a, str>,
    pub lang: &'a str,
    pub chars: Vec<char>,
    pub words: Vec<Token>,
    /// Words that may hold such a "not", مديفيد: nobody can tell.
    pub maybe: Vec<(usize, usize)>,
    /// Each "not" of an Arabic or Urdu word in a line that is read as English.
    pub nots: Vec<(usize, usize)>,
    /// Words of its facts that the screen writes in their usual form, "riyals" for "reals", and that form.
    pub usual: Vec<((usize, usize), String)>,
    /// Where each character begins in `raw`, in UTF-16 units; one more for the end. A space that only `read` has is empty there.
    units: Vec<usize>,
    /// What was one word in `raw`.
    joined: Vec<(usize, usize)>,
}

impl<'a> Text<'a> {
    pub fn new(raw: &'a str, lang: &'a str) -> Self {
        let lang = as_written(raw, lang);
        let chars: Vec<char> = raw.chars().collect();
        let words = tokens_of(&chars, lang);
        let nots = nots_beside_english(raw, lang);
        Text { raw, read: Cow::Borrowed(raw), lang, chars, words, maybe: Vec::new(), nots, usual: Vec::new(), units: units(raw), joined: Vec::new() }
    }

    /// The words of an ear.
    pub fn heard(raw: &'a str, lang: &'a str, names: &NameList) -> Self {
        let lang = as_written(raw, lang);
        let parted = part(raw, beside_english(raw, lang).unwrap_or(lang), Some(names));
        if parted.is_same() {
            return Text { maybe: parted.maybe, ..Self::new(raw, lang) };
        }
        let chars: Vec<char> = parted.text.chars().collect();
        let (words, own) = (tokens_of(&chars, lang), units(raw));
        let units = (0..=chars.len()).map(|at| own[parted.back(at).min(own.len() - 1)]).collect();
        let nots = nots_beside_english(&parted.text, lang);
        let mut text = Text { raw, read: Cow::Borrowed(""), lang, chars, words, maybe: Vec::new(), nots, usual: Vec::new(), units, joined: Vec::new() };
        for space in (1..text.chars.len()).filter(|at| text.units[*at] == text.units[*at + 1]) {
            let (from, to) = (text.whole((space - 1, space)).0, text.whole((space + 1, space + 2)).1);
            match text.joined.last_mut() {
                Some(last) if from < last.1 => last.1 = to, // لهورمودبي, with a "not" in its middle
                _ => text.joined.push((from, to)),
            }
        }
        Text { read: Cow::Owned(parted.text), maybe: parted.maybe, ..text }
    }

    /// Characters to UTF-16 units of the text that came in. What was one word there has one place, so that a place never cuts a word.
    pub fn place(&self, (from, to): (usize, usize)) -> Place {
        let last = self.chars.len();
        let (mut from, mut to) = (from.min(last), to.min(last));
        for (start, end) in &self.joined {
            if *start < to && from < *end {
                (from, to) = (from.min(*start), to.max(*end));
            }
        }
        [self.units[from], self.units[to]]
    }

    /// UTF-16 units of the text that came in to characters. `None`: not a place of it.
    pub fn span(&self, [from, to]: Place) -> Option<(usize, usize)> {
        let first = self.units.partition_point(|unit| *unit <= from).checked_sub(1)?;
        let last = self.units.partition_point(|unit| *unit < to);
        (first < last && self.units[first] == from && self.units.get(last) == Some(&to)).then_some((first, last))
    }

    pub fn slice(&self, (from, to): (usize, usize)) -> String {
        madad_core::text::slice(&self.chars, from, to)
    }

    /// The words of a fact as the screen writes them.
    pub fn written(&self, (from, to): (usize, usize)) -> String {
        let mut out = String::new();
        let mut at = from;
        for ((start, end), word) in self.usual.iter().filter(|(word, _)| from <= word.0 && word.1 <= to) {
            out.push_str(&self.slice((at, *start)));
            out.push_str(word);
            at = *end;
        }
        out + &self.slice((at, to))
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
