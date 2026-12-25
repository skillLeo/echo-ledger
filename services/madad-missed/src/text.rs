//! One text of a line: its words, its sentences, and what is hidden in it. Places count characters, `[from, to)`; the
//! contract counts UTF-16 units, and only [`Text::span`] knows both.

use madad_core::text::{Token, slice, tokens_of};
use madad_record::record::Place;

pub(crate) type Span = (usize, usize);

const HIDDEN: &str = "…";
/// A dot behind these ends no sentence.
const SHORT: [&str; 9] = ["mr", "mrs", "ms", "dr", "eng", "st", "vs", "approx", "etc"];

pub(crate) struct Text<'a> {
    pub lang: &'a str,
    chars: Vec<char>,
    pub words: Vec<Token>,
    /// Where each character begins, in UTF-16 units; one more for the end.
    units: Vec<usize>,
    hidden: Vec<Span>,
}

pub(crate) fn overlap(a: Span, b: Span) -> bool {
    a.0 < b.1 && b.0 < a.1
}

impl<'a> Text<'a> {
    pub fn new(raw: &str, lang: &'a str) -> Self {
        let chars: Vec<char> = raw.chars().collect();
        let words = tokens_of(&chars, lang);
        let mut units = vec![0];
        units.extend(chars.iter().scan(0, |at, c| {
            *at += c.len_utf16();
            Some(*at)
        }));
        Text { lang, chars, words, units, hidden: Vec::new() }
    }

    /// Every character of it, also what is hidden: only for reading, never for showing.
    pub fn raw(&self) -> String {
        self.chars.iter().collect()
    }

    pub fn all(&self) -> Span {
        (0, self.chars.len())
    }

    /// `None`: not a place of this text.
    pub fn span(&self, [from, to]: Place) -> Option<Span> {
        let span = (self.units.binary_search(&from).ok()?, self.units.binary_search(&to).ok()?);
        (span.0 < span.1).then_some(span)
    }

    /// From here on "…" stands for it, with all of every word it touches: also what stands beside it without a gap, as the
    /// splitter makes two words of "B12".
    pub fn hide(&mut self, span: Span) {
        let widen = |all: Span, word: &Token| if word.start <= all.1 && all.0 <= word.end { (all.0.min(word.start), all.1.max(word.end)) } else { all };
        let to_the_end = self.words.iter().fold(span, widen);
        self.hidden.push(self.words.iter().rev().fold(to_the_end, widen));
        self.hidden.sort_unstable();
    }

    pub fn is_hidden(&self, span: Span) -> bool {
        self.hidden.iter().any(|hidden| overlap(*hidden, span))
    }

    /// The text between two places as it may be shown.
    pub fn shown(&self, (from, to): Span) -> String {
        let (mut out, mut at) = (String::new(), from);
        for hidden in self.hidden.iter().filter(|hidden| overlap(**hidden, (from, to))) {
            if hidden.0 >= at {
                out += &slice(&self.chars, at, hidden.0);
                out += HIDDEN;
            }
            at = at.max(hidden.1);
        }
        out += &slice(&self.chars, at, to);
        out.trim().to_string()
    }

    /// Whether a word that can be read stands there.
    pub fn has_words(&self, span: Span) -> bool {
        self.words.iter().any(|word| overlap((word.start, word.end), span) && !self.is_hidden((word.start, word.end)))
    }

    /// The sentences, each with its mark. Too few are never wrong, too many are: a comma or a dash ends none.
    pub fn sentences(&self) -> Vec<Span> {
        let mut out = Vec::new();
        let mut from = 0;
        for (word, next) in self.words.iter().zip(self.words.iter().skip(1)) {
            let gap = self.chars.get(word.end..next.start).unwrap_or_default();
            let Some(mark) = gap.iter().rposition(|c| matches!(c, '.' | '!' | '?' | '؟' | '۔' | ';' | '؛' | '…' | '\n')) else { continue };
            let space = gap.get(mark + 1).is_some_and(|c| c.is_whitespace());
            let short = gap.first() == Some(&'.') && (word.text.chars().count() == 1 || SHORT.contains(&word.word.as_str()));
            if (space || gap[mark] == '\n') && !short {
                let end = word.end + mark + 1;
                out.push((from, end));
                from = end;
            }
        }
        out.push((from, self.chars.len()));
        out
    }

    /// Where a sentence can be cut so that at most `letters` stand before it: behind a word, and never beside one of
    /// `near`, so that a price keeps its currency and its "a month".
    pub fn cut(&self, (from, to): Span, letters: usize, near: &[Span]) -> Option<Span> {
        let words: Vec<Span> = self.words.iter().map(|word| (word.start, word.end)).filter(|word| overlap(*word, (from, to))).collect();
        let free = |k: usize| words.get(k).is_none_or(|word| !near.iter().any(|fact| overlap(*fact, *word)) && !self.is_hidden(*word));
        (1..words.len())
            .rev()
            .filter(|k| [k.wrapping_sub(2), k - 1, *k, k + 1].into_iter().all(free))
            .map(|k| (from, words[k - 1].1))
            .find(|cut| self.shown(*cut).chars().count() <= letters)
    }
}
