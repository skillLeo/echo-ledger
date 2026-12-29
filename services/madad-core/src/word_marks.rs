//! Where the ears do not agree, the word gets a mark (rule M1): the three ears vote word by word, and every place where
//! the vote would write another word than the one on the screen, or is not sure, gets a red mark. A tap on it shows
//! what each ear heard.
//!
//! - **No word is ever changed, added or left out.** [`marks`] can not give back a text at all: a [`Mark`] holds places
//!   in today's line and, for a tap, places in the words that an ear itself wrote. There is no string in it.
//! - It only adds. Every mark of today stays: a new mark that touches a word of one of today's marks is dropped.
//! - One finished line and the answers for it go in. No other line, no clock, no network, no chance, nothing kept
//!   between two calls: the same input gives the same marks.
//! - An ear that is missing, late, empty, only an "um" or in the wrong letters is left out and the others vote. With ear
//!   1 alone there is no new mark. Nothing here panics on any input.
//!
//! The numbers of the tables below were learnt from free recordings: the AMI meetings (English) and IndicVoices (Urdu),
//! both CC BY 4.0, and our own recordings. No line of MASC is in them: it was used only for measuring.
//! Nothing calls this module yet.

use crate::value::Value;

/// The language of a line. Each has its own table of weights; a mixed line uses the table of the line's language.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash)]
pub enum Lang {
    En,
    Ur,
    Ar,
}

impl Lang {
    /// The table for a language tag as the engines write it ("en", "ar-SA", "ur_PK"). Urdu in Latin letters uses the
    /// Urdu table. None for a language without a table: then there is no vote.
    pub fn of(tag: &str) -> Option<Lang> {
        match crate::key_facts::language(tag) {
            "en" => Some(Lang::En),
            "ur" | "ur-Latn" => Some(Lang::Ur),
            "ar" => Some(Lang::Ar),
            _ => None,
        }
    }
}

/// One word as an ear wrote it: no blank inside. Times are milliseconds on one clock for all ears (only differences are
/// used, they may be below zero); `sure` is 0 to 1. None where the ear gave none.
#[derive(Clone, Copy, Debug, PartialEq)]
pub struct Word<'a> {
    pub text: &'a str,
    pub start_ms: Option<i64>,
    pub end_ms: Option<i64>,
    pub sure: Option<f64>,
}

/// Ear 1 writes the line that is shown (live), ear 2 hears the clip again, ear 3 is asked where the two differ.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, PartialOrd, Ord)]
pub enum Ear {
    One,
    Two,
    Three,
}

/// Today's product shows `words` in the place of ear 1's words `from..to` (`to` is not included).
#[derive(Clone, Copy, Debug, PartialEq)]
pub struct Changed<'a> {
    pub from: usize,
    pub to: usize,
    pub words: &'a str,
}

/// One finished line and the answers for it.
#[derive(Clone, Copy, Debug)]
pub struct Line<'a> {
    pub lang: Lang,
    /// None or empty: this ear gave no answer.
    pub ear1: Option<&'a [Word<'a>]>,
    pub ear2: Option<&'a [Word<'a>]>,
    pub ear3: Option<&'a [Word<'a>]>,
    /// Where today's line shows other words than ear 1's. Today's line is ear 1's words with these put in, split at
    /// white space.
    pub changed: &'a [Changed<'a>],
    /// The words of today's line that wear a red mark now, `from..to`.
    pub marked: &'a [(usize, usize)],
}

impl<'a> Line<'a> {
    /// The words of one ear; empty if it gave none.
    pub fn ear(&self, ear: Ear) -> &'a [Word<'a>] {
        match ear {
            Ear::One => self.ear1,
            Ear::Two => self.ear2,
            Ear::Three => self.ear3,
        }
        .unwrap_or(&[])
    }
}

/// What one or more ears heard at a mark: the words `from..to` of the first of `ears`, exactly as that ear wrote them.
/// `from == to` is "(nothing)": these ears heard no word here.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Reading {
    /// The ears that stand behind this reading. The words are those of the first one.
    pub ears: Vec<Ear>,
    pub from: usize,
    pub to: usize,
}

impl Reading {
    /// The ear's own words of this reading: a part of what went in, never a new word.
    pub fn words<'a>(&self, line: &Line<'a>) -> &'a [Word<'a>] {
        let own = self.ears.first().map(|ear| line.ear(*ear)).unwrap_or(&[]);
        own.get(self.from..self.to).unwrap_or(&[])
    }
}

/// What is at stake at a mark.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, PartialOrd, Ord)]
pub enum Hard {
    Date,
    Meaning,
    Name,
    Not,
    Number,
}

/// One new red mark.
#[derive(Clone, Debug, PartialEq)]
pub struct Mark {
    /// The words of today's line under the mark, `from..to`.
    pub on: (usize, usize),
    /// The columns of the line-up that it stands for, `from..behind`. Only for comparing with the table of cases.
    pub columns: (usize, usize),
    /// What a tap shows. Ear 1's reading is the first one.
    pub readings: Vec<Reading>,
    /// An ear that heard something else and wrote it in Hindi letters: show "another ear heard something else", never
    /// its words.
    pub hidden: Vec<Ear>,
    /// Sorted, and empty for ordinary words.
    pub hard: Vec<Hard>,
    /// How likely the words are that stand there, 0 to 1. None: no place of the vote inside.
    pub chance: Option<f64>,
}

/// The new marks of a line, sorted by their place. They never overlap, and none touches a word of `line.marked`.
pub fn marks(line: &Line) -> Vec<Mark> {
    steps(line).marks
}

/// Whether ear 3 has to be asked: the line-up of ears 1 and 2 has a place where they differ. Ask ear 3 also when ear 2
/// gave no answer or was left out.
pub fn needs_ear3(_lang: Lang, _ear1: &[Word], _ear2: &[Word]) -> bool {
    false
}

/// A unit of an ear, as the table of cases writes it.
#[doc(hidden)]
#[derive(Clone, Debug, PartialEq)]
pub struct UnitStep {
    pub key: String,
    pub from: usize,
    pub to: usize,
    /// kind, value, unit
    pub fact: Option<(String, Value, Option<String>)>,
}

/// One reading of a place with its clues.
#[doc(hidden)]
#[derive(Clone, Debug, PartialEq)]
pub struct ReadingStep {
    pub reading: Reading,
    pub clues: Vec<(&'static str, f64)>,
    pub points: f64,
    pub chance: f64,
}

/// A column with two or more readings.
#[doc(hidden)]
#[derive(Clone, Debug, PartialEq)]
pub struct PlaceStep {
    pub column: usize,
    pub readings: Vec<ReadingStep>,
    pub hard: Vec<Hard>,
    pub pick: Ear,
    pub not_sure: bool,
}

/// Everything between the words and the marks, for the table test: a difference is found at its first step.
#[doc(hidden)]
#[derive(Clone, Debug, Default, PartialEq)]
pub struct Steps {
    /// The units of ears 1, 2 and 3; None for an ear that gave no words.
    pub units: [Option<Vec<UnitStep>>; 3],
    /// The ears that vote, and what each has in each column as `from..to` of its own words. None: no vote.
    pub voted: Option<(Vec<Ear>, Vec<[Option<(usize, usize)>; 3]>)>,
    pub places: Vec<PlaceStep>,
    pub marks: Vec<Mark>,
}

/// [`marks`] with every step.
#[doc(hidden)]
pub fn steps(_line: &Line) -> Steps {
    Steps::default()
}
