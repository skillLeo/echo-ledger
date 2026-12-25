//! A finished line as the checks see it: its words, its sentences, the words each fact stands on, and which numbers a "not"
//! takes away.

use std::hash::{DefaultHasher, Hash, Hasher};
use std::ops::Range;

use madad_core::key_facts::{LANGS, guess_lang, language};
use madad_core::text::{Token, tokens, utf16_offset};
use madad_record::record::{Fact, Line, Proof, Side, State};

use crate::look::{Answer, Looked};
use crate::said::Said;
use crate::value::{is_day, is_number};
use crate::words::{self, List};

pub(crate) struct Seen {
    /// As it came, without its translation and readings: nobody here needs them.
    pub line: Line,
    /// `ar`, `ur`, `ur-Latn` or `en`.
    pub lang: &'static str,
    pub words: Vec<Token>,
    pub sentences: Vec<Sentence>,
    /// The words of each fact, in the order of `line.facts`.
    pub places: Vec<Range<usize>>,
    /// Of its text and the values of its facts. A question to the first look belongs to these words, whatever the states are.
    pub hash: u64,
    pub look: Looked,
    /// Its turn was there, and nothing it stands on has changed since.
    pub is_checked: bool,
    /// What was given out for it.
    pub said: Vec<Said>,
    /// The rules that kept something of it back.
    pub kept_quiet: Vec<&'static str>,
    /// How many cards it had, for their ids. The private ones are counted for themselves: the id of another card would tell of them.
    pub cards: u32,
    pub private_cards: u32,
}

pub(crate) struct Sentence {
    pub words: Range<usize>,
    /// The signs behind its last word.
    end: String,
}

const ENDS: [char; 8] = ['.', '!', '?', '؟', '۔', '…', '\n', '\r'];
const COMMAS: [char; 4] = [',', '،', ';', '؛'];

fn is_word(fact: &Fact) -> bool {
    matches!(fact.kind.as_str(), "word" | "name")
}

impl Seen {
    pub fn new(line: &Line) -> Self {
        let text = &line.shown.text;
        let lang = line.lang.as_deref().map_or_else(|| guess_lang(text), language);
        let lang = LANGS.into_iter().find(|known| *known == lang).unwrap_or("en");
        let words = tokens(text, lang);
        let units: Vec<Range<usize>> = {
            // Places count UTF-16 units, words count characters. Nearly every text has only letters that are one of both.
            let is_same = text.chars().all(|c| c.len_utf16() == 1);
            let unit = |chars: usize| if is_same { chars } else { utf16_offset(text, chars) };
            words.iter().map(|word| unit(word.start)..unit(word.end)).collect()
        };
        let place = |fact: &Fact| {
            let [from, to] = fact.in_shown;
            let first = units.iter().position(|word| word.end > from).unwrap_or(units.len());
            first..units.iter().rposition(|word| word.start < to).map_or(first, |last| (last + 1).max(first))
        };
        let mut line = line.clone();
        (line.translation, line.heard, line.ear2) = (None, None, None);
        line.facts.iter_mut().for_each(|fact| fact.readings.clear());
        Seen {
            lang,
            sentences: sentences(text, &words),
            places: line.facts.iter().map(place).collect(),
            hash: hash(&line),
            words,
            line,
            look: Looked::NotAsked,
            is_checked: false,
            said: Vec::new(),
            kept_quiet: Vec::new(),
            cards: 0,
            private_cards: 0,
        }
    }

    /// Finished, from one of the two sides, and no loudspeaker.
    pub fn is_spoken(&self) -> bool {
        matches!(self.line.side, Side::Me | Side::Them) && !self.line.echo && !matches!(self.line.state, State::Moving | State::Unknown)
    }

    /// It may be used: everything in it that matters is clear.
    pub fn counts(&self) -> bool {
        let mut facts = self.line.facts.iter().filter(|fact| !is_word(fact)).peekable();
        let is_settled = facts.peek().is_some() || !matches!(self.line.state, State::Held | State::NotChecked);
        self.is_spoken() && is_settled && facts.all(|fact| fact.state == State::Clear)
    }

    /// The first look may be asked already: nothing in it is in doubt, although the second ear may not have answered yet.
    pub fn may_be_asked(&self) -> bool {
        self.is_spoken() && self.line.facts.iter().all(|fact| is_word(fact) || matches!(fact.state, State::Clear | State::Held))
    }

    /// The second ear or the first look has not answered yet, but soon will. Only for a line that the first look has to see: no
    /// other one changes what a later line means.
    pub fn is_on_its_way(&self) -> bool {
        match self.look {
            Looked::Waiting => true,
            Looked::Fits(_) => !self.counts() && self.may_be_asked(),
            _ => false,
        }
    }

    pub fn end_ms(&self) -> u64 {
        self.line.end_ms.unwrap_or(self.line.start_ms)
    }

    /// The facts with a number, with their place in `line.facts`.
    pub fn numbers(&self) -> impl DoubleEndedIterator<Item = (usize, &Fact)> {
        self.line.facts.iter().enumerate().filter(|(_, fact)| is_number(fact))
    }

    /// What the first look can point at: its numbers and its days.
    pub fn pointable(&self) -> impl Iterator<Item = (usize, &Fact)> {
        self.line.facts.iter().enumerate().filter(|(_, fact)| is_number(fact) || is_day(fact))
    }

    /// What the first look says, when it was asked and its answer fits.
    pub fn answer(&self) -> Option<&Answer> {
        if let Looked::Answer(answer) = &self.look { Some(answer) } else { None }
    }

    /// `f1` for `them-5/f1`.
    pub fn short_id(fact: &Fact) -> &str {
        fact.id.rsplit('/').next().unwrap_or_default()
    }

    /// No word here belongs to a fact in doubt.
    pub fn is_sure(&self, words: &Range<usize>) -> bool {
        let overlaps = |place: &Range<usize>| place.start < words.end && words.start < place.end;
        !self.line.facts.iter().zip(&self.places).any(|(fact, place)| fact.state != State::Clear && overlaps(place))
    }

    pub fn holds(&self, list: List) -> bool {
        !words::find(list, &self.words, self.lang).is_empty()
    }

    pub fn sentence_of(&self, word: usize) -> Option<&Sentence> {
        self.sentences.iter().find(|sentence| sentence.words.contains(&word))
    }

    /// The signs between two words that follow each other: what stands before word `at`.
    fn has_sign_before(&self, at: usize, signs: &[char]) -> bool {
        self.words.get(at).is_some_and(|word| word.gap.contains(signs))
    }

    /// The words around these without a sign between them.
    pub fn clause(&self, at: &Range<usize>) -> Range<usize> {
        let breaks = |word: usize| self.words[word].gap.contains([',', '،', ';', '؛', '.', '!', '?', '؟', '۔', '…', '\n', ':']);
        let start = (1..=at.start).rev().find(|word| breaks(*word)).unwrap_or(0);
        let end = (at.end..self.words.len()).find(|word| breaks(*word)).unwrap_or(self.words.len());
        start..end
    }

    /// Every "not" and "no" of the line.
    pub fn nots(&self) -> impl Iterator<Item = &Range<usize>> {
        let is_not = |fact: &Fact| fact.kind == "not" || (fact.kind == "yesno" && fact.value.as_ref().is_some_and(|value| value == "no"));
        self.line.facts.iter().zip(&self.places).filter(move |(fact, place)| is_not(fact) && !place.is_empty()).map(|(_, place)| place)
    }

    /// The numbers that a "not" or a "no" takes away, as places in `line.facts`. The word itself says which side it looks at,
    /// because people mix languages:
    /// - "no", لا: the number before it. "No, four thousand" is a clear four thousand. But لا with a word behind it is a
    ///   "do not": then the number behind that does not count.
    /// - نہیں, "nahi": the number before it, when no comma stands between.
    /// - "not", مو, ليس and all others: the number behind it, when no other word stands between.
    pub fn denied(&self) -> Vec<usize> {
        let no_words = words::find(List::No, &self.words, self.lang);
        let mut denied = Vec::new();
        for (fact, place) in self.line.facts.iter().zip(&self.places) {
            let is_no = fact.kind == "not" || (fact.kind == "yesno" && fact.value.as_ref().and_then(|v| v.as_str()) == Some("no"));
            if !is_no || place.is_empty() {
                continue;
            }
            let before = self.numbers().rfind(|(i, _)| self.places[*i].end <= place.start);
            let after = self.numbers().find(|(i, _)| self.places[*i].start >= place.end);
            // A sign between two places: any gap from the word behind the first one to the first word of the second.
            let sign = |from: usize, to: usize, signs: &[&[char]]| (from..=to).any(|at| signs.iter().any(|signs| self.has_sign_before(at, signs)));
            let taken = match no_words.iter().find(|(at, _)| at.start < place.end && place.start < at.end).map(|(_, writing)| *writing) {
                Some("ur" | "ur-Latn") => before.filter(|(i, _)| !sign(self.places[*i].end, place.start, &[&COMMAS, &ENDS])),
                Some("ar") => {
                    let do_not = after.filter(|(i, _)| {
                        let number = self.places[*i].start;
                        number > place.end && !self.has_sign_before(place.end, &COMMAS) && !sign(place.end, number, &[&ENDS])
                    });
                    do_not.or(before)
                }
                Some(_) => before,
                None => after.filter(|(i, _)| self.places[*i].start == place.end),
            };
            denied.extend(taken.map(|(i, _)| i));
        }
        denied
    }

    /// Whether these words are asked: "can it be the fifteenth?". A question that only hangs on ("…, right?") asks nothing.
    /// `is_question`: what the first look says, for an engine that writes no question marks.
    pub fn is_asked(&self, words: &Range<usize>, is_question: bool) -> bool {
        let Some(sentence) = self.sentence_of(words.start) else { return false };
        let has_marks = self.sentences.iter().any(|sentence| sentence.end.contains(['?', '؟']));
        let asks = if has_marks { sentence.end.contains(['?', '؟']) } else { is_question };
        let tag = words::find(List::Tags, &self.words, self.lang).into_iter().find(|(at, _)| at.end == sentence.words.end && at.start > words.start);
        asks && !tag.is_some_and(|(at, _)| at.start >= words.end)
    }

    /// One of its sentences is a question: three words at least, with a question mark behind them or a question word before them.
    /// "Right?" and "You know?" ask nothing.
    pub fn holds_a_question(&self) -> bool {
        let question_words = [List::Asks, List::AsksFirst].map(|list| words::find(list, &self.words, self.lang));
        let begins = |sentence: &Sentence| question_words.iter().flatten().any(|(at, _)| at.start == sentence.words.start);
        self.sentences.iter().any(|sentence| sentence.words.len() >= 3 && (sentence.end.contains(['?', '؟']) || begins(sentence)))
    }

    /// The sentence with these words, word for word, as a proof from this call. A line has times only for its facts, so the times
    /// reach from the fact before the sentence to the fact behind it: they play a little more at most, never less.
    pub fn quote(&self, fact: Option<usize>) -> Option<Proof> {
        let line = &self.line;
        let end = line.end_ms.filter(|end| *end > line.start_ms)?;
        let words = match fact.and_then(|fact| self.places.get(fact)).filter(|place| !place.is_empty()) {
            Some(place) => self.sentence_of(place.start)?.words.start..self.sentence_of(place.end - 1)?.words.end,
            None => 0..self.words.len(),
        };
        let (first, last) = (self.words.get(words.start)?, self.words.get(words.end.checked_sub(1)?)?);
        // The signs behind the last word belong to the sentence, a space does not.
        let behind = self.words.get(words.end).map_or_else(|| line.shown.text.chars().count(), |next| next.start);
        let from = if words.start == 0 { 0 } else { first.start };
        let quote: String = line.shown.text.chars().skip(from).take(behind.max(last.end) - from).collect();
        let sounds = line.facts.iter().zip(&self.places).filter_map(|(fact, place)| Some((place, fact.sound?)));
        let (mut start_ms, mut end_ms) = (line.start_ms, end);
        for (place, [starts, ends]) in sounds {
            if place.end <= words.start {
                start_ms = start_ms.max(ends);
            } else if place.start >= words.end {
                end_ms = end_ms.min(starts);
            }
        }
        if start_ms >= end_ms || end_ms > end {
            (start_ms, end_ms) = (line.start_ms, end);
        }
        Some(Proof::ThisCall {
            line_id: line.id.clone(),
            fact_id: fact.and_then(|fact| line.facts.get(fact)).map(|fact| fact.id.clone()),
            start_ms,
            end_ms,
            said_by: line.side,
            quote: quote.trim().into(),
            quote_lang: line.lang.clone().unwrap_or_else(|| self.lang.into()),
        })
    }
}

fn hash(line: &Line) -> u64 {
    let mut hasher = DefaultHasher::new();
    line.shown.text.hash(&mut hasher);
    for fact in &line.facts {
        let value = fact.value.as_ref().map(ToString::to_string);
        let range = fact.range.as_ref().map(|range| &range.with);
        (&fact.id, &fact.kind, value, &fact.unit, &fact.per, range, fact.soft, &fact.two_meanings, fact.also.len(), fact.in_shown).hash(&mut hasher);
    }
    hasher.finish()
}

/// A dot inside a number or a sign of money (5.000, د.إ) belongs to its word, so every dot between two words ends a sentence.
fn sentences(text: &str, words: &[Token]) -> Vec<Sentence> {
    let mut sentences = Vec::new();
    let mut start = 0;
    for at in 1..=words.len() {
        let gap = match words.get(at) {
            Some(word) => word.gap.clone(),
            None => text.chars().skip(words[at - 1].end).collect(),
        };
        if at == words.len() || gap.contains(ENDS) {
            sentences.push(Sentence { words: start..at, end: gap });
            start = at;
        }
    }
    sentences
}
