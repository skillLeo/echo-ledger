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

use std::borrow::Cow;
use std::cell::{Cell, OnceCell, RefCell};
use std::collections::{BTreeMap, BTreeSet, HashMap, HashSet};
use std::sync::OnceLock;

use serde_json::Value as J;
use unicode_general_category::{GeneralCategory as G, get_general_category};
use unicode_normalization::UnicodeNormalization;

use crate::data::strings;
use crate::key_facts::{read, wrong_script};
use crate::text::{digit_value, is_alpha, is_mark, is_space, tokens};
use crate::value::{Value, num_str};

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
    /// The words of today's line under the mark, `from..to`. Today's line: ear 1's words with the changed ones put in,
    /// split at white space; an empty word is none.
    pub on: (usize, usize),
    /// The columns of the line-up that it stands for, `from..behind`. Only for comparing with the table of cases.
    pub columns: (usize, usize),
    /// What a tap shows. Ear 1's reading is the first one.
    pub readings: Vec<Reading>,
    /// An ear that wrote Hindi letters here and stands behind no reading: show "another ear heard something else", never
    /// its words. No reading ever holds a Hindi letter.
    pub hidden: Vec<Ear>,
    /// Sorted, and empty for ordinary words.
    pub hard: Vec<Hard>,
    /// How likely the words are that stand there, 0 to 1. None: no place of the vote inside.
    pub chance: Option<f64>,
}

/// The new marks of a line, sorted by their place. They never overlap, and none touches a word of `line.marked`.
///
/// Ears that do not hear the same talk give no new mark in a long line: where an ear has more than about 500 words and
/// stands much further from the others than ears that differ in every third word, the line-up stops early. A shorter
/// line is always lined up to the end.
pub fn marks(line: &Line) -> Vec<Mark> {
    run(line, false).marks
}

/// Whether ear 3 has to be asked (section 2).
///
/// - No, when ear 1 has no word, only sounds of thinking, or wrote in the wrong letters: no new mark is possible then.
/// - Yes, when ear 2 gave no answer, an empty one, only a sound of thinking, or wrote in the wrong letters and is left
///   out: ear 3 is the only other ear then.
/// - Else: the line-up of ears 1 and 2 has a place where they differ. (No, when it is a long line and they are too far
///   apart: see [`marks`].)
///
/// Urdu talk that ear 2 wrote in Hindi letters is not left out (section 2): its words stand behind the words of other
/// ears and never against them, so where it heard another word than ear 1, nothing differs. Such a line can get the
/// answer no, and no mark from [`marks`], although ear 3 heard another word than ear 1. Handed in without that ear, the
/// line is voted by ears 1 and 3.
pub fn needs_ear3(lang: Lang, ear1: &[Word], ear2: &[Word]) -> bool {
    let vote = Vote::new(lang, [ear1, ear2, &[]]);
    if vote.of[0].is_empty() || wrong_script(&said(ear1), vote.tag()) {
        return false;
    }
    vote.of[1].is_empty() || vote.line_up().is_some_and(|up| up.two_differ)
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
    pub clues: Vec<(String, f64)>,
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

/// What ears 1, 2 and 3 have in one column: `from..to` of their own words, None for an ear without a word there.
#[doc(hidden)]
pub type InColumn = [Option<(usize, usize)>; 3];

/// Everything between the words and the marks, for the table test: a difference is found at its first step.
#[doc(hidden)]
#[derive(Clone, Debug, Default, PartialEq)]
pub struct Steps {
    /// The units of ears 1, 2 and 3; None for an ear that gave no words.
    pub units: [Option<Vec<UnitStep>>; 3],
    /// The ears that vote, and what each has in each column as `from..to` of its own words. None: no vote.
    pub voted: Option<(Vec<Ear>, Vec<InColumn>)>,
    pub places: Vec<PlaceStep>,
    pub marks: Vec<Mark>,
}

/// [`marks`] with every step.
#[doc(hidden)]
pub fn steps(line: &Line) -> Steps {
    run(line, true)
}

// TABLES: begin (written by a script from the tables of the measurement; no number and no word is typed by hand)
/// A hard place is in doubt under this chance, any place under [`HALF`]; [`GAP`] is the price of a word that one ear has alone.
const LIMIT: f64 = 0.9;
const HALF: f64 = 0.5;
const GAP: f64 = 0.7;
/// The weight of each clue: English, Urdu, Arabic (section 12).
const WEIGHTS: [(&str, [f64; 3]); 38] = [
    ("alike:ao", [0.2001, 0.1366, 0.1446]),
    ("alike:other", [0.1591, 0.1118, -0.016]),
    ("alike:s", [0.0804, 0.2229, 0.3032]),
    ("beside:a", [0.3229, 0.5645, 0.4705]),
    ("beside:o", [0.4963, 0.4587, 0.5416]),
    ("beside:s", [0.7038, 0.5033, 0.4801]),
    ("ears:a", [-0.6737, -1.3265, -1.6696]),
    ("ears:ao", [0.2519, 0.283, 0.3113]),
    ("ears:o", [-0.8455, -0.8013, -0.5923]),
    ("ears:s", [-0.2676, 0.0318, 0.2006]),
    ("ears:sa", [0.63, 0.4512, 0.2194]),
    ("ears:so", [0.905, 1.3618, 1.5306]),
    ("edge:ao", [-0.6952, -0.7801, -0.6858]),
    ("edge:s", [-0.0631, 0.1063, 0.1339]),
    ("filler:ao", [0.6155, 0.5432, 0.5083]),
    ("filler:s", [-0.1038, -0.2317, -0.1961]),
    ("hindi:ao", [-0.4508, -0.4807, -0.4508]),
    ("hindi:o", [-0.0785, -0.1194, -0.0785]),
    ("hindi:so", [-0.1178, -0.2852, -0.1178]),
    ("hole:a", [-0.0296, 0.1953, 0.1417]),
    ("hole:ao", [-0.551, -0.4793, -0.5096]),
    ("hole:o", [-0.3074, -0.1635, -0.2075]),
    ("hole:s", [-0.1277, -0.0072, -0.0973]),
    ("hole:sa", [-0.2026, -0.0481, -0.0826]),
    ("hole:so", [0.3481, 0.3432, 0.4294]),
    ("repeat:ao", [0.1199, 0.0877, 0.0935]),
    ("repeat:s", [0.7407, 0.0718, 0.3651]),
    ("short:ao", [-0.2121, -0.2097, -0.3588]),
    ("short:s", [-0.1702, -0.1002, -0.1567]),
    ("sure:a", [0.5285, 0.4911, 0.5461]),
    ("sure:s", [0.5967, 0.7216, 0.7417]),
    ("sure:s beside its hole", [0.5754, 0.7287, 0.6255]),
    ("time:hole a", [-0.1016, -0.0453, -0.0277]),
    ("time:hole s", [-0.5694, -0.6481, -0.5456]),
    ("time:long a", [0.5847, 0.6408, 0.6077]),
    ("time:long s", [0.0221, 0.0287, -0.0191]),
    ("time:short a", [1.0332, 0.7206, 0.8224]),
    ("time:short s", [-0.2806, -0.2878, -0.0164]),
];
/// Letters that count as one (3.1).
const SAME_LETTERS: [(char, &str); 19] = [
    ('أ', "ا"), ('إ', "ا"), ('ٱ', "ا"), ('آ', "ا"), ('ى', "ي"), ('ی', "ي"), ('ئ', "ي"), ('ۓ', "يے"), ('ؤ', "و"),
    ('ة', "ه"), ('ۃ', "ه"), ('ہ', "ه"), ('ە', "ه"), ('ۀ', "ه"), ('ۂ', "ه"), ('ء', ""), ('ک', "ك"), ('\u{2019}', "\'"),
    ('`', "\'"),
];
/// Words that are written out as other words (3.2).
const WHOLE: [(&str, &str); 15] = [
    ("can\'t", "can not"), ("cannot", "can not"), ("won\'t", "will not"), ("let\'s", "let us"), ("okay", "ok"),
    ("colour", "color"), ("colours", "colors"), ("favour", "favor"), ("centre", "center"), ("cheque", "check"),
    ("programme", "program"), ("grey", "gray"), ("metre", "meter"), ("metres", "meters"), ("o\'clock", "oclock"),
];
/// Ends that are words of their own, the first that fits (3.2).
const TAILS: [(&str, &str); 7] = [
    ("n\'t", "not"), ("\'re", "are"), ("\'ve", "have"), ("\'ll", "will"), ("\'m", "am"), ("\'d", "would"),
    ("\'s", "is"),
];
/// One spelling for words that are written in several ways, in every language (3.4).
const SPELL: [(&str, &str); 148] = [
    ("gonna", "going to"), ("wanna", "want to"), ("gotta", "got to"), ("cause", "because"), ("cos", "because"),
    ("coz", "because"), ("cuz", "because"), ("kinda", "kind of"), ("sorta", "sort of"), ("lemme", "let me"),
    ("gimme", "give me"), ("dunno", "do not know"), ("alright", "all right"), ("yeah", "yes"), ("yep", "yes"),
    ("yea", "yes"), ("yup", "yes"), ("mom", "mum"), ("dialogue", "dialog"), ("catalogue", "catalog"),
    ("analogue", "analog"), ("licence", "license"), ("practise", "practice"), ("defence", "defense"),
    ("offence", "offense"), ("learnt", "learned"), ("spelt", "spelled"), ("burnt", "burned"),
    ("shoulda", "should have"), ("coulda", "could have"), ("woulda", "would have"), ("outta", "out of"),
    ("lotsa", "lots of"), ("lotta", "lot of"), ("y\'all", "you all"), ("dr", "doctor"), ("mr", "mister"),
    ("vs", "versus"), ("etc", "et cetera"), ("km", "kilometers"), ("kms", "kilometers"), ("kilometer", "kilometers"),
    ("kilometre", "kilometers"), ("kilometres", "kilometers"), ("cm", "centimeters"), ("centimeter", "centimeters"),
    ("centimetre", "centimeters"), ("centimetres", "centimeters"), ("kg", "kilograms"), ("kgs", "kilograms"),
    ("kilo", "kilograms"), ("kilos", "kilograms"), ("kilogram", "kilograms"), ("favourite", "favorite"),
    ("theatre", "theater"), ("litre", "liter"), ("litres", "liters"), ("centres", "centers"), ("nought", "zero"),
    ("travelling", "traveling"), ("travelled", "traveled"), ("cancelled", "canceled"), ("1st", "first"),
    ("2nd", "second"), ("3rd", "third"), ("4th", "fourth"), ("5th", "fifth"), ("6th", "sixth"), ("7th", "seventh"),
    ("8th", "eighth"), ("9th", "ninth"), ("10th", "tenth"), ("11th", "eleventh"), ("12th", "twelfth"),
    ("13th", "thirteenth"), ("14th", "fourteenth"), ("15th", "fifteenth"), ("16th", "sixteenth"),
    ("17th", "seventeenth"), ("18th", "eighteenth"), ("19th", "nineteenth"), ("20th", "twentieth"),
    ("21st", "twenty first"), ("22nd", "twenty second"), ("23rd", "twenty third"), ("24th", "twenty fourth"),
    ("25th", "twenty fifth"), ("26th", "twenty sixth"), ("27th", "twenty seventh"), ("28th", "twenty eighth"),
    ("29th", "twenty ninth"), ("30th", "thirtieth"), ("31st", "thirty first"), ("20s", "twenties"),
    ("1920s", "nineteen twenties"), ("30s", "thirties"), ("1930s", "nineteen thirties"), ("40s", "forties"),
    ("1940s", "nineteen forties"), ("50s", "fifties"), ("1950s", "nineteen fifties"), ("60s", "sixties"),
    ("1960s", "nineteen sixties"), ("70s", "seventies"), ("1970s", "nineteen seventies"), ("80s", "eighties"),
    ("1980s", "nineteen eighties"), ("90s", "nineties"), ("1990s", "nineteen nineties"), ("نهي", "نهيں"),
    ("نييں", "نهيں"), ("ني", "نهيں"), ("نهين", "نهيں"), ("بلكل", "بالكل"), ("پته", "پتا"), ("اسپتال", "هسپتال"),
    ("كيليے", "كے ليے"), ("اوكے", "ok"), ("دونگا", "دوں گا"), ("دونگي", "دوں گي"), ("كرونگا", "كروں گا"),
    ("كرونگي", "كروں گي"), ("هونگے", "هوں گے"), ("هونگي", "هوں گي"), ("هونگا", "هوں گا"), ("جاونگا", "جاوں گا"),
    ("كرينگے", "كريں گے"), ("جايينگے", "جاييں گے"), ("هوگا", "هو گا"), ("هوگي", "هو گي"), ("جاييگا", "جايے گا"),
    ("جاييگي", "جايے گي"), ("الي", "اللي"), ("يللي", "اللي"), ("هاذا", "هذا"), ("هاذي", "هذي"), ("هاذه", "هذه"),
    ("لاش", "ليش"), ("شوو", "شو"), ("هالحين", "الحين"), ("هلحين", "الحين"), ("مهو", "مو"), ("موب", "مو"),
    ("مب", "مو"), ("مايه", "ميه"), ("عاما", "عام"), ("يوما", "يوم"), ("شهرا", "شهر"),
];
/// What may stand between a word and the same word again (3.5).
const BETWEEN: [char; 11] = [
    '\t', '\n', ' ', ',', '-', '.', '\u{00A0}', '\u{060C}', '\u{2013}', '\u{2014}', '\u{2026}',
];
/// Said twice, these are two words (3.5).
const NEVER_ONCE: [&str; 29] = [
    "eight", "five", "four", "nine", "one", "seven", "six", "three", "two", "اثنين", "اربعه", "ايك", "اٹھ", "تسعه",
    "تين", "ثلاثه", "ثمانيه", "خمسه", "دس", "دو", "سات", "سبعه", "سته", "عشره", "نو", "واحد", "پانچ", "چار", "چھ",
];
/// Every "not".
const NOT: [&str; 72] = [
    "ain\'t", "aren\'t", "bagair", "baghair", "bghair", "cant", "couldn\'t", "didn\'t", "didnt", "doesn\'t", "doesnt",
    "don\'t", "dont", "hadn\'t", "hasn\'t", "haven\'t", "isn\'t", "isnt", "mat", "na", "nahee", "nahein", "nahi",
    "nahin", "nai", "neither", "never", "nhi", "no", "none", "nor", "not", "shouldn\'t", "wasn\'t", "weren\'t",
    "without", "wont", "wouldn\'t", "بدون", "بغير", "لا", "لم", "لن", "ليس", "ليست", "ما", "ماابغي", "ماابي",
    "مااقدر", "مابغي", "مابي", "ماراح", "مارح", "ماعندنا", "ماعندي", "ماقدر", "مانقدر", "ماني", "ماهو", "مايصير",
    "مب", "مت", "مش", "منيب", "مهب", "مهو", "مو", "موب", "ناں", "نه", "نهي", "نهيں",
];
/// Number words that the reader of facts leaves alone when they stand alone.
const SMALL_NUMBER: [(&str, f64); 36] = [
    ("one", 1.0), ("two", 2.0), ("three", 3.0), ("four", 4.0), ("five", 5.0), ("six", 6.0), ("seven", 7.0),
    ("eight", 8.0), ("nine", 9.0), ("ايك", 1.0), ("دو", 2.0), ("تين", 3.0), ("چار", 4.0), ("پانچ", 5.0), ("چھ", 6.0),
    ("سات", 7.0), ("اٹھ", 8.0), ("نو", 9.0), ("واحد", 1.0), ("اثنين", 2.0), ("ثلاثه", 3.0), ("اربعه", 4.0),
    ("خمسه", 5.0), ("سته", 6.0), ("سبعه", 7.0), ("ثمانيه", 8.0), ("تسعه", 9.0), ("واحده", 1.0), ("ثنين", 2.0),
    ("ثلاث", 3.0), ("اربع", 4.0), ("خمس", 5.0), ("ست", 6.0), ("سبع", 7.0), ("ثمان", 8.0), ("تسع", 9.0),
];
/// The kinds of facts that bind their words into one unit (3.6).
const COUNTED_KINDS: [&str; 7] = [
    "amount", "code", "date", "duration", "number", "percent", "time",
];
/// Two ways to name one coin (section 4, point 6).
const SAME_MONEY: [(&str, &str); 10] = [
    ("AED", "dirham"), ("BHD", "dinar"), ("EGP", "pound"), ("GBP", "pound"), ("KWD", "dinar"), ("OMR", "riyal"),
    ("PKR", "rupee"), ("QAR", "riyal"), ("SAR", "riyal"), ("USD", "dollar"),
];
/// With one of these a number from 1900 to 2100 is no year (section 9).
const THOUSAND: [&str; 4] = [
    "thousand", "الاف", "الف", "هزار",
];
/// Small words that carry the meaning (section 9): English.
const MEANING_EN: [&str; 6] = [
    "after", "before", "can", "could", "only", "who",
];
/// Small words that carry the meaning (section 9): Urdu.
const MEANING_UR: [&str; 8] = [
    "بعد", "سكتا", "سكتي", "سكتيں", "سكتے", "صرف", "كون", "پهلے",
];
/// Small words that carry the meaning (section 9): Arabic.
const MEANING_AR: [&str; 17] = [
    "استطيع", "اقدر", "بس", "بعد", "تستطيع", "تقدر", "فقط", "قبل", "ممكن", "من", "مين", "نستطيع", "نقدر", "يستطيع",
    "يقدر", "يقدرون", "يمكن",
];
/// Words that people add without saying anything (section 7): English.
const FILLER_EN: [&str; 23] = [
    "actually", "and", "basically", "but", "i", "just", "kindof", "know", "like", "mean", "no", "oh", "ok", "okay",
    "right", "so", "sortof", "then", "well", "yeah", "yep", "yes", "you",
];
/// Words that people add without saying anything (section 7): Urdu.
const FILLER_UR: [&str; 37] = [
    "acha", "achha", "aur", "bas", "haan", "hai", "ji", "matlab", "na", "ok", "okay", "phir", "so", "theek", "to",
    "toh", "wo", "woh", "yani", "ye", "yeah", "yeh", "yes", "اور", "اچھا", "بس", "تو", "جی", "مطلب", "نا", "وہ",
    "ٹھیک", "پھر", "ہاں", "ہے", "یعنی", "یہ",
];
/// Words that people add without saying anything (section 7): Arabic.
const FILLER_AR: [&str; 22] = [
    "ok", "okay", "so", "yeah", "yes", "آه", "أيوه", "إي", "اه", "اوكي", "اي", "ايوه", "بس", "تمام", "خلص", "شو",
    "طيب", "لا", "نعم", "هيك", "و", "يعني",
];
/// The consonant of an Arabic or Urdu letter in Latin letters (section 4, point 5).
const CONSONANT_LETTERS: [(char, &str); 34] = [
    ('ب', "b"), ('پ', "b"), ('ت', "t"), ('ٹ', "t"), ('ط', "t"), ('ث', "t"), ('ج', "j"), ('چ', "c"), ('ح', "h"),
    ('خ', "h"), ('د', "d"), ('ڈ', "d"), ('ض', "d"), ('ذ', "d"), ('ر', "r"), ('ڑ', "r"), ('ز', "s"), ('ظ', "s"),
    ('ژ', "s"), ('س', "s"), ('ص', "s"), ('ش', "x"), ('غ', "g"), ('گ', "g"), ('ف', "f"), ('ڤ', "f"), ('ق', "k"),
    ('ك', "k"), ('ل', "l"), ('م', "m"), ('ن', "n"), ('ں', "n"), ('ه', "h"), ('ھ', ""),
];
/// English spellings of one consonant, done in this order (section 4, point 5).
const CONSONANT_SPELLING: [(&str, &str); 19] = [
    ("tion", "xn"), ("dge", "j"), ("dg", "j"), ("ch", "c"), ("sh", "x"), ("ph", "f"), ("th", "t"), ("ck", "k"),
    ("qu", "k"), ("x", "ks"), ("ce", "s"), ("ci", "s"), ("cy", "s"), ("c", "k"), ("ge", "j"), ("gi", "j"), ("z", "s"),
    ("p", "b"), ("q", "k"),
];
/// A Hindi letter with the point below it (4.1).
const NUKTA: [(char, char); 7] = [
    ('\u{0915}', '\u{0958}'), ('\u{0916}', '\u{0959}'), ('\u{0917}', '\u{095A}'), ('\u{091C}', '\u{095B}'),
    ('\u{0921}', '\u{095C}'), ('\u{0922}', '\u{095D}'), ('\u{092B}', '\u{095E}'),
];
/// The sounds of a Hindi letter (4.1).
const HINDI_SOUND: [(char, &str); 71] = [
    ('\u{0915}', "k"), ('\u{0916}', "kH"), ('\u{0917}', "g"), ('\u{0918}', "gH"), ('\u{0919}', "n"),
    ('\u{091A}', "c"), ('\u{091B}', "cH"), ('\u{091C}', "j"), ('\u{091D}', "jH"), ('\u{091E}', "n"),
    ('\u{091F}', "T"), ('\u{0920}', "TH"), ('\u{0921}', "D"), ('\u{0922}', "DH"), ('\u{0923}', "n"),
    ('\u{0924}', "t"), ('\u{0925}', "tH"), ('\u{0926}', "d"), ('\u{0927}', "dH"), ('\u{0928}', "n"),
    ('\u{092A}', "p"), ('\u{092B}', "f"), ('\u{092C}', "b"), ('\u{092D}', "bH"), ('\u{092E}', "m"), ('\u{092F}', "y"),
    ('\u{0930}', "r"), ('\u{0932}', "l"), ('\u{0935}', "w"), ('\u{0936}', "S"), ('\u{0937}', "S"), ('\u{0938}', "s"),
    ('\u{0939}', "h"), ('\u{0902}', "n"), ('\u{0901}', "n"), ('\u{0905}', "a"), ('\u{0906}', "A"), ('\u{093E}', "A"),
    ('\u{0907}', "i"), ('\u{093F}', "i"), ('\u{0908}', "I"), ('\u{0940}', "I"), ('\u{0909}', "u"), ('\u{0941}', "u"),
    ('\u{090A}', "U"), ('\u{0942}', "U"), ('\u{090F}', "e"), ('\u{0947}', "e"), ('\u{0910}', "e"), ('\u{0948}', "e"),
    ('\u{0913}', "o"), ('\u{094B}', "o"), ('\u{0914}', "o"), ('\u{094C}', "o"), ('\u{0911}', "A"), ('\u{0949}', "A"),
    ('\u{090B}', "r"), ('\u{0943}', "r"), ('\u{090D}', "e"), ('\u{0945}', "e"), ('\u{0903}', "h"), ('\u{094D}', ""),
    ('\u{093C}', ""), ('\u{093D}', ""), ('\u{0958}', "k"), ('\u{0959}', "x"), ('\u{095A}', "g"), ('\u{095B}', "z"),
    ('\u{095C}', "R"), ('\u{095D}', "RH"), ('\u{095E}', "f"),
];
/// The sounds of an Urdu letter (4.1).
const URDU_SOUND: [(char, &str); 50] = [
    ('ب', "b"), ('پ', "p"), ('ت', "t"), ('ٹ', "T"), ('ث', "s"), ('ج', "j"), ('چ', "c"), ('ح', "h"), ('خ', "x"),
    ('د', "d"), ('ڈ', "D"), ('ذ', "z"), ('ر', "r"), ('ڑ', "R"), ('ز', "z"), ('ژ', "z"), ('س', "s"), ('ش', "S"),
    ('ص', "s"), ('ض', "z"), ('ط', "t"), ('ظ', "z"), ('ع', "e\'"), ('غ', "g"), ('ف', "f"), ('ق', "k"), ('ک', "k"),
    ('ك', "k"), ('گ', "g"), ('ل', "l"), ('م', "m"), ('ن', "n"), ('ں', "n"), ('و', "W"), ('ہ', "h"), ('ه', "h"),
    ('ھ', "H"), ('ۃ', "h"), ('ة', "h"), ('ی', "Y"), ('ي', "Y"), ('ى', "Y"), ('ے', "e"), ('ۓ', "e"), ('ئ', "\'"),
    ('ء', "\'"), ('ؤ', "W"), ('أ', "a"), ('إ', "a"), ('آ', "A"),
];
/// Whole words with sounds of their own (4.1).
const WHOLE_SOUND: [(&str, &str); 10] = [
    ("وہ", "wo"), ("یہ", "ye"), ("نہ", "nA"), ("کہ", "ki"), ("پہ", "pe"), ("\u{092A}\u{0930}", "pr"),
    ("\u{0935}\u{0939}", "wo"), ("\u{092F}\u{0939}", "ye"), ("\u{0928}\u{093E}", "nA"), ("\u{0928}", "nA"),
];
// TABLES: end

/// One way to say a sound of thinking: pieces in a row, each of them from `.1` to `.2` times (3.3).
type Sound = &'static [(&'static [char], usize, usize)];
const MANY: usize = usize::MAX;

/// `u+m+|u+h+m*|e+r+m*|a+h+|e+h+|h+m+|m+h+m+|m{2,}|huh|o+h+|(ha){2,}h?|(he){2,}h?`
const SOUNDS_EN: [Sound; 12] = [
    &[(&['u'], 1, MANY), (&['m'], 1, MANY)],
    &[(&['u'], 1, MANY), (&['h'], 1, MANY), (&['m'], 0, MANY)],
    &[(&['e'], 1, MANY), (&['r'], 1, MANY), (&['m'], 0, MANY)],
    &[(&['a'], 1, MANY), (&['h'], 1, MANY)],
    &[(&['e'], 1, MANY), (&['h'], 1, MANY)],
    &[(&['h'], 1, MANY), (&['m'], 1, MANY)],
    &[(&['m'], 1, MANY), (&['h'], 1, MANY), (&['m'], 1, MANY)],
    &[(&['m'], 2, MANY)],
    &[(&['h', 'u', 'h'], 1, 1)],
    &[(&['o'], 1, MANY), (&['h'], 1, MANY)],
    &[(&['h', 'a'], 2, MANY), (&['h'], 0, 1)],
    &[(&['h', 'e'], 2, MANY), (&['h'], 0, 1)],
];

/// `ا+م{2,}|ه+م{2,}|ا+ه+|ا+ں|اوه+|ه{3,}|(ها){2,}`
const SOUNDS_UR: [Sound; 7] = [
    &[(&['ا'], 1, MANY), (&['م'], 2, MANY)],
    &[(&['ه'], 1, MANY), (&['م'], 2, MANY)],
    &[(&['ا'], 1, MANY), (&['ه'], 1, MANY)],
    &[(&['ا'], 1, MANY), (&['ں'], 1, 1)],
    &[(&['ا', 'و'], 1, 1), (&['ه'], 1, MANY)],
    &[(&['ه'], 3, MANY)],
    &[(&['ه', 'ا'], 2, MANY)],
];

/// `ا+م{2,}|ه+م{2,}|ا+ه+|ا{2,}|اوه+|ه{3,}|(ها){2,}`
const SOUNDS_AR: [Sound; 7] = [
    &[(&['ا'], 1, MANY), (&['م'], 2, MANY)],
    &[(&['ه'], 1, MANY), (&['م'], 2, MANY)],
    &[(&['ا'], 1, MANY), (&['ه'], 1, MANY)],
    &[(&['ا'], 2, MANY)],
    &[(&['ا', 'و'], 1, 1), (&['ه'], 1, MANY)],
    &[(&['ه'], 3, MANY)],
    &[(&['ه', 'ا'], 2, MANY)],
];

const TAGS: [&str; 3] = ["en", "ur", "ar"];
const LETTER: [&str; 3] = ["s", "a", "o"];
const EARS: [Ear; 3] = [Ear::One, Ear::Two, Ear::Three];

/// The tables above, ready to be asked.
struct Tables {
    weights: HashMap<&'static str, [f64; 3]>,
    same_letters: HashMap<char, &'static str>,
    whole: HashMap<&'static str, &'static str>,
    spell: HashMap<&'static str, &'static str>,
    never_once: HashSet<&'static str>,
    not: HashSet<&'static str>,
    small_number: HashMap<&'static str, f64>,
    meaning: [HashSet<&'static str>; 3],
    filler: [HashSet<&'static str>; 3],
    consonant_letters: HashMap<char, &'static str>,
    nukta: HashMap<char, char>,
    hindi_sound: HashMap<char, &'static str>,
    urdu_sound: HashMap<char, &'static str>,
    /// The same two tables, and the consonants, by the place of the letter in its block (from U+0900 and from U+0600), to
    /// look up fast.
    hindi_at: [Option<&'static str>; 128],
    urdu_at: [Option<&'static str>; 256],
    consonant_at: [Option<&'static str>; 256],
    /// The product's names (`data/names.json`), after [`letters`].
    names: HashSet<String>,
}

fn tables() -> &'static Tables {
    static TABLES: OnceLock<Tables> = OnceLock::new();
    TABLES.get_or_init(|| {
        let same_letters: HashMap<char, &'static str> = SAME_LETTERS.into_iter().collect();
        let names: J = serde_json::from_str(crate::names::NAMES).unwrap_or(J::Null);
        let list = |key: &str| strings(&names[key]);
        let people = names["never_the_same"].as_array().into_iter().flatten().flat_map(strings);
        let all = list("common_names").into_iter().chain(list("urdu_names")).chain(people).chain(list("one_name"));
        let mut known: HashSet<String> = all.flat_map(|row| row.split(is_space).filter(|w| !w.is_empty()).map(|w| letters_with(&same_letters, w)).collect::<Vec<_>>()).collect();
        for word in ["ordinary_words", "urdu_words", "rare_words"].into_iter().flat_map(list) {
            known.remove(&letters_with(&same_letters, &word));
        }
        Tables {
            weights: WEIGHTS.into_iter().collect(),
            same_letters,
            whole: WHOLE.into_iter().collect(),
            spell: SPELL.into_iter().collect(),
            never_once: NEVER_ONCE.into_iter().collect(),
            not: NOT.into_iter().collect(),
            small_number: SMALL_NUMBER.into_iter().collect(),
            meaning: [MEANING_EN.as_slice(), &MEANING_UR, &MEANING_AR].map(|words| words.iter().copied().collect()),
            filler: [FILLER_EN.as_slice(), &FILLER_UR, &FILLER_AR].map(|words| words.iter().copied().collect()),
            consonant_letters: CONSONANT_LETTERS.into_iter().collect(),
            nukta: NUKTA.into_iter().collect(),
            hindi_sound: HINDI_SOUND.into_iter().collect(),
            urdu_sound: URDU_SOUND.into_iter().collect(),
            hindi_at: by_place(&HINDI_SOUND, 0x0900),
            urdu_at: by_place(&URDU_SOUND, 0x0600),
            consonant_at: by_place(&CONSONANT_LETTERS, 0x0600),
            names: known,
        }
    })
}

/// A table of sounds by the place of the letter behind `first`. Letters outside stay in the table by letter.
fn by_place<const N: usize>(sounds: &[(char, &'static str)], first: usize) -> [Option<&'static str>; N] {
    let mut at = [None; N];
    for (letter, sound) in sounds {
        if let Some(place) = (*letter as usize).checked_sub(first).filter(|place| *place < N) {
            at[place] = Some(*sound);
        }
    }
    at
}

impl Tables {
    fn hindi_sound(&self, letter: char) -> Option<&'static str> {
        match (letter as usize).checked_sub(0x0900) {
            Some(place) if place < self.hindi_at.len() => self.hindi_at[place],
            _ => self.hindi_sound.get(&letter).copied(),
        }
    }

    fn urdu_sound(&self, letter: char) -> Option<&'static str> {
        match (letter as usize).checked_sub(0x0600) {
            Some(place) if place < self.urdu_at.len() => self.urdu_at[place],
            _ => self.urdu_sound.get(&letter).copied(),
        }
    }

    fn consonant(&self, letter: char) -> Option<&'static str> {
        match (letter as usize).checked_sub(0x0600) {
            Some(place) if place < self.consonant_at.len() => self.consonant_at[place],
            _ => self.consonant_letters.get(&letter).copied(),
        }
    }
}

fn is_hindi(c: char) -> bool {
    ('\u{0900}'..='\u{097f}').contains(&c)
}

fn has_hindi(text: &str) -> bool {
    text.chars().any(is_hindi)
}

/// Python's `str.isalnum` for one character.
fn is_alnum(c: char) -> bool {
    if c.is_ascii() {
        return c.is_ascii_alphanumeric();
    }
    is_alpha(c) || matches!(get_general_category(c), G::DecimalNumber | G::LetterNumber | G::OtherNumber)
}

/// Python's `str.isupper`: a letter with a small form is there, and none of them is small.
fn is_upper(text: &str) -> bool {
    let small = |c: char| c.is_lowercase() || get_general_category(c) == G::TitlecaseLetter;
    text.chars().any(char::is_uppercase) && !text.chars().any(small)
}

/// 3.1: the letters of a word. NFKC, no marks, one letter for those that count as one, digits 0-9, small letters.
/// Not `text::fold`: ں, ے and ھ stay what they are here.
fn letters(word: &str) -> String {
    letters_with(&tables().same_letters, word)
}

fn letters_with(same: &HashMap<char, &'static str>, word: &str) -> String {
    let mut out = String::with_capacity(word.len());
    for c in word.nfkc().filter(|c| !is_mark(*c)) {
        match same.get(&c) {
            Some(other) => out.push_str(other),
            None => out.push(c),
        }
    }
    let digits: String = out.chars().map(|c| digit_value(c).and_then(|d| char::from_digit(d, 10)).unwrap_or(c)).collect();
    digits.to_lowercase()
}

/// Whether the whole word is said by one of the patterns.
fn says(patterns: &[Sound], word: &[char]) -> bool {
    patterns.iter().any(|pattern| {
        let mut at = 0;
        for (piece, least, most) in pattern.iter() {
            let mut times = 0;
            while times < *most && word[at..].starts_with(piece) {
                at += piece.len();
                times += 1;
            }
            if times < *least {
                return false;
            }
        }
        at == word.len()
    })
}

/// 3.3: a sound of thinking (um, uh, hmm, mm-hmm, ہمم) belongs to no unit.
fn is_sound(word: &str, lang: Lang) -> bool {
    let own: &[Sound] = match lang {
        Lang::En => &SOUNDS_EN,
        Lang::Ur => &SOUNDS_UR,
        Lang::Ar => &SOUNDS_AR,
    };
    let (mut any, mut all) = (false, true);
    for part in word.trim_matches(|c| !is_alnum(c)).split(['-', '–', '—']).filter(|p| !p.is_empty()) {
        let part: Vec<char> = letters(part).chars().collect();
        let one = says(&SOUNDS_EN, &part) || says(own, &part);
        any |= one;
        all &= one || part == ['m'];
    }
    any && all
}

/// 3.2: the words of a text with their places in characters: cut where Latin and Arabic letters meet, written out
/// ("can't" = can not), ends cut off ("we'll" = we will).
fn cut(text: &str, lang: Lang) -> Vec<(String, usize, usize)> {
    let (t, mut out) = (tables(), Vec::new());
    let kind = |c: char| match c {
        _ if c.is_ascii_alphabetic() => 1,
        '\u{0600}'..='\u{06ff}' => 2,
        _ => 0,
    };
    for token in tokens(&text.replace('\u{200c}', " "), TAGS[lang as usize]) {
        let chars: Vec<char> = token.text.chars().collect();
        let mut from = 0;
        for to in 1..=chars.len() {
            if to < chars.len() && kind(chars[to - 1]) + kind(chars[to]) != 3 {
                continue;
            }
            let word = letters(&chars[from..to].iter().collect::<String>());
            let place = (token.start + from, token.start + to);
            if let Some(whole) = t.whole.get(word.as_str()) {
                out.extend(whole.split(' ').filter(|p| !p.is_empty()).map(|p| (p.to_string(), place.0, place.1)));
            } else if let Some((tail, said)) = TAILS.iter().find(|(tail, _)| word.ends_with(tail) && word.len() > tail.len()) {
                out.push((word[..word.len() - tail.len()].to_string(), place.0, place.1));
                out.push((said.to_string(), place.0, place.1));
            } else if !word.is_empty() {
                out.push((word, place.0, place.1));
            }
            from = to;
        }
    }
    out
}

/// What a unit says as a fact.
#[derive(Clone, Debug)]
struct Stake {
    kind: String,
    value: Value,
    unit: Option<String>,
}

/// What is compared: one word, or all words of one number, price, date or time.
#[derive(Debug)]
struct Unit {
    words: Vec<String>,
    /// Its letters, and the same as characters.
    key: String,
    chars: Vec<char>,
    /// `from..to` in the ear's own words.
    raw: (usize, usize),
    fact: Option<Stake>,
    start: Option<i64>,
    end: Option<i64>,
    sure: Option<f64>,
    hindi: bool,
    latin: bool,
    arabic: bool,
    digit: bool,
    /// Nothing but digits.
    digits: bool,
    /// Its letters as bits (each letter has one of 64): two units without a bit in common have no letter in common.
    mask: u64,
    /// Units with the same letters and the same fact have the same number here: they are compared once.
    like: u32,
    /// What the reader of facts says about the key alone, and the sounds of the key: asked once.
    number: OnceCell<Option<f64>>,
    sounds: OnceCell<Vec<char>>,
}

impl Unit {
    fn new(words: Vec<String>, raw: (usize, usize), fact: Option<Stake>, own: &[Word]) -> Unit {
        let key = words.concat();
        let chars: Vec<char> = key.chars().collect();
        let (start, end) = (own.first().and_then(|w| w.start_ms), own.last().and_then(|w| w.end_ms));
        let sure = own.iter().filter_map(|w| w.sure).filter(|s| s.is_finite()).fold(None, |least: Option<f64>, s| Some(least.map_or(s, |l| l.min(s))));
        Unit {
            hindi: chars.iter().any(|c| is_hindi(*c)),
            latin: chars.iter().any(char::is_ascii_lowercase),
            arabic: chars.iter().any(|c| ('\u{0600}'..='\u{06ff}').contains(c)),
            digit: chars.iter().any(char::is_ascii_digit),
            digits: chars.iter().all(char::is_ascii_digit),
            mask: chars.iter().fold(0, |all, c| all | 1 << (*c as u32 % 64)),
            like: u32::MAX,
            start,
            end,
            number: OnceCell::new(),
            sounds: OnceCell::new(),
            words,
            key,
            chars,
            raw,
            fact,
            sure,
        }
    }
}

/// The middle between a start and an end, if both are known.
fn middle(start: Option<i64>, end: Option<i64>) -> Option<f64> {
    Some((start? as f64 + end? as f64) / 2.0)
}

/// The letters of several units together.
fn key(units: &[Unit]) -> Cow<'_, str> {
    match units {
        [one] => Cow::Borrowed(one.key.as_str()),
        _ => Cow::Owned(units.iter().map(|u| u.key.as_str()).collect()),
    }
}

fn key_chars(units: &[Unit]) -> Cow<'_, [char]> {
    match units {
        [one] => Cow::Borrowed(one.chars.as_slice()),
        _ => Cow::Owned(units.iter().flat_map(|u| u.chars.iter().copied()).collect()),
    }
}

fn key_len(units: &[Unit]) -> usize {
    units.iter().map(|u| u.chars.len()).sum()
}

fn same_key(a: &[Unit], b: &[Unit]) -> bool {
    key_len(a) == key_len(b) && a.iter().flat_map(|u| u.key.bytes()).eq(b.iter().flat_map(|u| u.key.bytes()))
}

/// 4.1: the sounds of a word in Hindi or Urdu letters.
fn sounds(word: &str) -> Vec<char> {
    let (t, raw) = (tables(), word.chars().collect::<Vec<char>>());
    let (mut letters, mut i) = (Vec::with_capacity(raw.len()), 0);
    while i < raw.len() {
        if raw.get(i + 1) == Some(&'\u{093c}') {
            letters.push(*t.nukta.get(&raw[i]).unwrap_or(&raw[i]));
            i += 2;
        } else {
            letters.push(raw[i]);
            i += 1;
        }
    }
    if let Some((_, whole)) = WHOLE_SOUND.iter().find(|(word, _)| word.chars().eq(letters.iter().copied())) {
        return whole.chars().collect();
    }
    let mut out: Vec<char> = Vec::new();
    for (i, &c) in letters.iter().enumerate() {
        let (lower, digit);
        let said: &str = if c == 'ا' {
            if i == 0 { "a" } else { "A" }
        } else if matches!(c, 'ی' | 'ي' | 'ى') && i != 0 && i == letters.len() - 1 {
            "I"
        } else if let Some(sound) = t.urdu_sound(c) {
            if c == 'ع' { "'" } else { sound }
        } else if let Some(sound) = t.hindi_sound(c) {
            sound
        } else if c.is_ascii_alphanumeric() {
            lower = c.to_ascii_lowercase().to_string();
            &lower
        } else if let Some(d) = digit_value(c) {
            digit = d.to_string();
            &digit
        } else {
            ""
        };
        for sound in said.chars() {
            if out.last() != Some(&sound) || "aeiouAIUWY'".contains(sound) {
                out.push(sound);
            }
        }
    }
    out
}

/// What it costs to leave a sound out.
fn leave(c: char) -> f64 {
    match c {
        'a' | 'i' | 'u' | '\'' => 0.0,
        'H' => 0.3,
        'h' | 'A' | 'e' | 'I' | 'o' | 'U' | 'Y' | 'W' | 'n' | 'y' => 0.4,
        _ => 0.9,
    }
}

/// What it costs to change sound `x` of the first word into sound `y` of the second. The order counts.
fn change(x: char, y: char, last: bool) -> f64 {
    let free = |c: char| matches!(c, 'a' | 'i' | 'u' | '\'');
    let long = |c: char| "AeIoUYW".contains(c);
    if x == y {
        return 0.0;
    }
    if last && ((x == 'I' && y == 'e') || (x == 'e' && y == 'I')) {
        return 0.7;
    }
    if free(x) && free(y) {
        return 0.0;
    }
    for (p, q) in [(x, y), (y, x)] {
        if (p == 'W' && "wuUo".contains(q)) || (p == 'Y' && "yiIe".contains(q)) {
            return 0.0;
        }
        if (p == 'a' && "eIUoiu".contains(q)) || (p == '\'' && "AeIYyi".contains(q)) {
            return 0.1;
        }
        if (last && p == 'h' && q == 'A') || (p == 'A' && q == 'a') {
            return 0.05;
        }
        if matches!((p, q), ('j', 'z') | ('k', 'x') | ('p', 'f') | ('t', 'T') | ('d', 'D') | ('r', 'R') | ('D', 'R') | ('o', 'U') | ('e', 'I') | ('w', 'o')) {
            return 0.15;
        }
        if p == 's' && q == 'S' {
            return 0.4;
        }
        if long(p) && long(q) {
            return 0.6;
        }
    }
    1.0
}

/// [`change`] for every two sounds that are ASCII characters and not the last ones of their words, worked out once: for
/// `x`, then `y`.
fn changes() -> &'static [f64] {
    static ALL: OnceLock<Vec<f64>> = OnceLock::new();
    ALL.get_or_init(|| {
        let sound = |at: usize| char::from((at % 128) as u8);
        (0..128 * 128).map(|at| change(sound(at / 128), sound(at), false)).collect()
    })
}

/// How many sounds count when two words are compared.
fn counted(sounds: &[char]) -> usize {
    sounds.iter().filter(|c| !matches!(**c, 'a' | 'i' | 'u' | '\'' | 'H')).count()
}

/// 4.1: how unlike two rows of sounds are, 0 = the same, 1 = nothing alike. The first is the earlier ear's.
fn unlike(a: &[char], b: &[char]) -> f64 {
    if a.is_empty() || b.is_empty() {
        return 1.0;
    }
    let (n, m, known) = (a.len(), b.len(), changes());
    // One row of the table at a time: the row above is overwritten from left to right.
    let (mut short, mut long) = ([0.0f64; 48], Vec::new());
    let row: &mut [f64] = if m < short.len() {
        &mut short[..=m]
    } else {
        long.resize(m + 1, 0.0);
        &mut long
    };
    for j in 1..=m {
        row[j] = row[j - 1] + leave(b[j - 1]);
    }
    for i in 1..=n {
        let (x, mut across) = (a[i - 1], row[0]);
        let (left_out, of_x) = (leave(x), if x.is_ascii() { known.get(x as usize * 128..x as usize * 128 + 128) } else { None });
        row[0] = across + left_out;
        for j in 1..=m {
            let (y, up, last) = (b[j - 1], row[j], i == n && j == m);
            let changed = match of_x {
                Some(of_x) if y.is_ascii() && !last => of_x[y as usize],
                _ => change(x, y, last),
            };
            row[j] = (up + left_out).min(row[j - 1] + leave(y)).min(across + changed);
            across = up;
        }
    }
    (row[m] / counted(a).max(counted(b)).max(1) as f64).min(1.0)
}

/// The kind of a sound that is firm: it cannot be left out for less than 0.9 ([`leave`]), and it cannot be changed for
/// less than 1 ([`change`]) into anything but a sound of its own kind. None: the sound is not firm.
fn firm(sound: char) -> Option<char> {
    match sound {
        'a' | 'i' | 'u' | '\'' | 'H' | 'h' | 'A' | 'e' | 'I' | 'o' | 'U' | 'Y' | 'W' | 'n' | 'y' | 'w' => None,
        'z' => Some('j'),
        'x' => Some('k'),
        'f' => Some('p'),
        'T' => Some('t'),
        'D' | 'r' | 'R' => Some('d'),
        'S' => Some('s'),
        _ => Some(sound),
    }
}

/// What a run of units sounds like, worked out once for the line-up of a line with Hindi letters.
#[derive(Debug)]
struct Heard {
    sounds: Vec<char>,
    /// The kinds of its firm sounds, in their order.
    firm: Vec<char>,
    counted: usize,
}

impl Heard {
    fn of(sounds: Vec<char>) -> Heard {
        Heard { firm: sounds.iter().filter_map(|c| firm(*c)).collect(), counted: counted(&sounds), sounds }
    }

    /// True only if the two are more unlike than 0.12 for sure, so that [`unlike`] need not be worked out.
    ///
    /// Every way to make one row of sounds from the other leaves out or changes at least as many firm sounds as there
    /// are letters to change, add or take away between the two rows of firm kinds, and each of them costs at least 0.9.
    /// Two rows that are at most 0.12 unlike cost at most 0.12 for each sound that counts in the longer one.
    fn far_apart(&self, other: &Heard) -> bool {
        let counted = self.counted.max(other.counted);
        too_many(self.firm.len().abs_diff(other.firm.len()), counted) || (self.firm != other.firm && (too_many(1, counted) || too_many(edits(&self.firm, &other.firm), counted)))
    }
}

/// Whether so many firm sounds left out or changed, at 0.9 each, cost more than two rows of sounds may cost that are at
/// most 0.12 unlike: 0.12 for each sound that counts in the longer one.
fn too_many(firm: usize, counted: usize) -> bool {
    0.9 * firm as f64 > 0.12 * counted.max(1) as f64 + 1e-9
}

/// How many letters must be changed, added or taken away to make one row from the other.
fn edits(a: &[char], b: &[char]) -> usize {
    let (mut short, mut long) = ([0usize; 48], Vec::new());
    let row: &mut [usize] = if b.len() < short.len() {
        &mut short[..=b.len()]
    } else {
        long.resize(b.len() + 1, 0);
        &mut long
    };
    for (j, cell) in row.iter_mut().enumerate() {
        *cell = j;
    }
    for (i, x) in a.iter().enumerate() {
        let (mut across, mut left) = (row[0], i + 1);
        row[0] = left;
        for (j, y) in b.iter().enumerate() {
            let up = row[j + 1];
            left = (up + 1).min(left + 1).min(across + usize::from(x != y));
            across = up;
            row[j + 1] = left;
        }
    }
    row[b.len()]
}

/// Section 5: letters to change, add or take away, divided by the length of the longer key.
fn far(a: &[char], b: &[char]) -> f64 {
    edits(a, b) as f64 / a.len().max(b.len()).max(1) as f64
}

/// A run of the same letter counts once.
fn once(text: &str) -> String {
    let mut out = String::with_capacity(text.len());
    for c in text.chars() {
        if !out.ends_with(c) {
            out.push(c);
        }
    }
    out
}

/// Section 4, point 5: the consonants of a word in Latin or in Arabic letters. A Latin word has two: v as nothing, v as f.
fn consonants(word: &str) -> Vec<String> {
    if word.chars().any(|c| c.is_ascii_lowercase()) {
        let mut spelled = word.to_string();
        for (from, to) in CONSONANT_SPELLING {
            if spelled.contains(from) {
                spelled = spelled.replace(from, to);
            }
        }
        let kept: String = spelled.chars().filter(|c| c.is_ascii_lowercase() && !"aeiouyw".contains(*c)).collect();
        return ["", "f"].iter().map(|v| once(&kept.replace('v', v))).collect();
    }
    let t = tables();
    vec![once(&word.chars().filter_map(|c| t.consonant(c)).collect::<String>())]
}

/// One place in the line-up: which of each ear's units stand in it, `from..to`. An ear that wrote nothing here has an
/// empty run at the place where its next unit begins.
#[derive(Clone, Copy, Debug, Default, PartialEq)]
struct Col {
    at: [(usize, usize); 3],
}

/// What the line-up needs to know of a run of units, in a few bytes.
#[derive(Clone, Copy, Debug)]
struct Glance {
    /// How many units; 0: this ear wrote nothing here.
    units: u32,
    /// Its letters, as one number ([`mixed`]): two runs with the same letters have the same number.
    key: u64,
    /// [`HINDI`], [`COUNTS`], [`DIGITS`].
    kinds: u8,
    /// Of a run that [`COUNTS`]: the number that the reader of facts reads in its letters, and the small number that its
    /// letters are the word for. Not a number: none.
    number: f64,
    small: f64,
    /// Its consonants, to see at once whether a run in Latin letters and one in Arabic letters have the same consonants
    /// ([`Vote::across`]): read as a Latin word (v as nothing, v as f), and read as a word in Arabic letters. Each is the
    /// number under which the line keeps that row of consonants ([`Vote::consonants`]): the same row has the same number,
    /// another row another one. 0: it cannot be that side of such a pair, or nobody asks (an English line, a line without
    /// a Latin letter).
    latin: [u64; 2],
    arabic: u64,
    /// Of one unit alone: [`Unit::like`].
    like: u32,
    /// The middle of its time; not a number if it has no time.
    middle: f64,
    /// Where [`Looks::heard`] has its sounds, in a line with Hindi letters. Else no place there.
    heard: u32,
    /// Of these sounds: how many are firm, their kinds as one number ([`mixed`]), and how many sounds count ([`Heard`]).
    firm: u32,
    firm_kinds: u64,
    counted: u32,
}

/// Many numbers as one (FNV-1a). The same numbers in the same order give the same one; nothing else is used of it.
fn mixed(numbers: impl Iterator<Item = u32>) -> u64 {
    numbers.fold(0xcbf2_9ce4_8422_2325, |all, number| (all ^ u64::from(number)).wrapping_mul(0x0000_0100_0000_01b3))
}

/// A Hindi letter is in the run.
const HINDI: u8 = 1;
/// One unit, or each unit is a fact or a number: only such runs can be the same number.
const COUNTS: u8 = 2;
/// Nothing but digits.
const DIGITS: u8 = 4;

/// The numbers of the consonants of some runs ([`Glance::latin`], [`Glance::arabic`]): those of Latin words, and those of
/// words in Arabic letters.
fn crossing<'g>(looks: impl Iterator<Item = &'g Glance>) -> (Vec<u64>, Vec<u64>) {
    let (mut latin, mut arabic) = (Vec::new(), Vec::new());
    for look in looks {
        latin.extend(look.latin.iter().filter(|number| **number != 0));
        arabic.extend((look.arabic != 0).then_some(look.arabic));
    }
    (latin, arabic)
}

/// Whether a run can have the same consonants as one of some others, it in Latin letters and the other in Arabic ones or
/// the other way round.
fn crosses(look: &Glance, (latin, arabic): &(Vec<u64>, Vec<u64>)) -> bool {
    (look.arabic != 0 && latin.contains(&look.arabic)) || look.latin.iter().any(|number| *number != 0 && arabic.contains(number))
}

/// A quick look at every run that the line-up asks about: 1, 2 and 3 columns of each ear that is laid already, 1, 2 and 3
/// units of the new ear, and what it costs to leave each column out.
struct Looks {
    columns: [[Vec<Glance>; 3]; 3],
    units: [Vec<Glance>; 3],
    left_out: Vec<f64>,
    /// In a line with Hindi letters: the sounds of the runs, each different row of sounds once ([`Glance::heard`]), and
    /// for two of them whether they sound the same ([`Vote::same`]), once it was asked.
    heard: Vec<Heard>,
    alike: RefCell<HashMap<(u32, u32), bool>>,
    /// In a line with Hindi letters: a sieve for the units of the new ear, for its runs of two and for its runs of three.
    sieves: Option<[Sieve; 3]>,
    /// The units of the new ear, its runs of two and its runs of three: what [`Known::may_say`] asks of them.
    known: [Known; 3],
    /// A bit for each unit of the new ear: the two or the three units from there on count as a number.
    counts: Vec<u64>,
    /// How many columns too many the joined steps from column `i` on can take up at the most (`.0[i]`), and how many
    /// units too many those from unit `j` on (`.1[j]`): see [`Self::still`].
    free: (Vec<u32>, Vec<u32>),
    /// The least that leaving a column out costs.
    least_left: f64,
}

/// In a line with Hindi letters words are the same if they sound the same, so each run of a row would have to be held
/// against each run of the new ear. The sieve finds for one run all runs of the new ear that can sound like it at all,
/// by what [`Heard::far_apart`] asks before sounds are compared: the rows of firm sounds of the two are the same; or
/// one of the two has so many sounds that count that one firm sound may differ ([`too_many`]), and the rows are the same
/// but for one sound changed, added or left out; or one of them has so many that two may differ, and the rows are near
/// enough in length. No run that is the same is lost. Runs with the same firm sounds share one answer. The runs are kept
/// as bits, one for each place in the new ear.
struct Sieve {
    /// The runs by their firm sounds, each row of sounds as one number ([`mixed`]), and by their firm sounds with any one
    /// left out: two rows that differ in one sound at most have one of these numbers in common.
    same: HashMap<u64, Vec<u64>>,
    but_one: HashMap<u64, Vec<u32>>,
    /// The runs with a Hindi letter, those with so many sounds that count that one firm sound may differ, and those with
    /// so many that two may.
    hindi: Vec<u64>,
    one_may: Vec<u64>,
    two_may: Vec<u64>,
    /// What was found already: for the firm sounds of a run, and for its number of firm sounds and of sounds that count.
    alike: RefCell<HashMap<u64, Vec<u64>>>,
    near: RefCell<HashMap<(u32, u32), Vec<u64>>>,
}

/// A row of firm sounds as one number, and the same with each one of them left out.
fn but_one(firm: &[char]) -> impl Iterator<Item = u64> + '_ {
    let without = |left_out: usize| mixed(firm.iter().enumerate().filter(move |(at, _)| *at != left_out).map(|(_, kind)| u32::from(*kind)));
    (0..=firm.len()).map(without)
}

impl Sieve {
    fn new(runs: &[Glance], heard: &[Heard]) -> Sieve {
        let none = || vec![0; runs.len().div_ceil(64)];
        let mut sieve = Sieve { same: HashMap::new(), but_one: HashMap::new(), hindi: none(), one_may: none(), two_may: none(), alike: RefCell::default(), near: RefCell::default() };
        for (j, run) in runs.iter().enumerate() {
            let Some(sounds) = heard.get(run.heard as usize) else { continue };
            let bit = |bits: &mut Vec<u64>, set: bool| bits[j / 64] |= u64::from(set) << (j % 64);
            bit(sieve.same.entry(run.firm_kinds).or_insert_with(none), true);
            but_one(&sounds.firm).for_each(|number| sieve.but_one.entry(number).or_default().push(j as u32));
            bit(&mut sieve.hindi, run.kinds & HINDI != 0);
            bit(&mut sieve.one_may, !too_many(1, run.counted as usize));
            bit(&mut sieve.two_may, !too_many(2, run.counted as usize));
        }
        sieve
    }

    /// Adds to `to` every run of `runs` (those of [`Self::new`]) that can sound like `run`, whose sounds are `sounds`.
    /// Without a Hindi letter in `run` only runs with one count: two runs without Hindi letters are not compared by their
    /// sounds.
    fn add(&self, run: &Glance, sounds: &Heard, runs: &[Glance], to: &mut [u64]) {
        let words = to.len();
        // Near enough in length: for runs with many sounds.
        let mut near = self.near.borrow_mut();
        let near = near.entry((run.firm, run.counted)).or_insert_with(|| {
            let mut bits = vec![0; words];
            for (j, other) in runs.iter().enumerate() {
                if !too_many(run.firm.abs_diff(other.firm).max(1) as usize, run.counted.max(other.counted) as usize) {
                    bits[j / 64] |= 1 << (j % 64);
                }
            }
            bits
        });
        // The same firm sounds but for one.
        let mut alike = self.alike.borrow_mut();
        let alike = alike.entry(run.firm_kinds).or_insert_with(|| {
            let mut bits = vec![0; words];
            for j in but_one(&sounds.firm).filter_map(|number| self.but_one.get(&number)).flatten() {
                bits[*j as usize / 64] |= 1 << (*j % 64);
            }
            bits
        });
        let same = self.same.get(&run.firm_kinds);
        let (one, two, hindi) = (!too_many(1, run.counted as usize), !too_many(2, run.counted as usize), run.kinds & HINDI != 0);
        for (w, to) in to.iter_mut().enumerate() {
            let may = if two {
                near[w]
            } else {
                same.map_or(0, |same| same[w]) | (alike[w] & if one { !0 } else { self.one_may[w] }) | (near[w] & self.two_may[w])
            };
            *to |= if hindi { may } else { may & self.hindi[w] };
        }
    }
}

impl Looks {
    /// What two runs sound like, if that was worked out for both.
    fn heard(&self, a: &Glance, b: &Glance) -> Option<(&Heard, &Heard)> {
        self.heard.get(a.heard as usize).zip(self.heard.get(b.heard as usize))
    }

    /// At least so much is still to pay on every way from the cell of column `i` and unit `j` to the end.
    ///
    /// A way ends with no column and no unit left. If more columns than units are left, each column too many is left out,
    /// which costs at least [`Self::least_left`], or taken up by a step of two or three columns with one unit, which is
    /// free but takes up one or two only, and only where the columns can say the same as some unit at all. The same for
    /// units too many: a column of its own for [`GAP`], or a step of one column with two or three units.
    fn still(&self, i: usize, j: usize) -> f64 {
        let (columns, units) = (self.free.0.len() - 1 - i, self.free.1.len() - 1 - j);
        if columns > units {
            (columns - units).saturating_sub(self.free.0[i] as usize) as f64 * self.least_left
        } else {
            (units - columns).saturating_sub(self.free.1[j] as usize) as f64 * GAP
        }
    }
}

/// The numbers of the keys of some runs, and of their consonants in Latin and in Arabic letters ([`crossing`]).
#[derive(Default)]
struct Known {
    keys: HashSet<u64>,
    latin: HashSet<u64>,
    arabic: HashSet<u64>,
}

impl Known {
    fn of<'g>(looks: impl Iterator<Item = &'g Glance> + Clone) -> Known {
        let (latin, arabic) = crossing(looks.clone());
        Known { keys: looks.map(|look| look.key).collect(), latin: latin.into_iter().collect(), arabic: arabic.into_iter().collect() }
    }

    /// Whether a run of more than one unit can say the same as one of these runs, as far as [`Vote::same`] goes by
    /// letters, numbers and consonants: it is a number, it has the letters of one of them, or the consonants of one of
    /// them in the other writing.
    fn may_say(&self, look: &Glance) -> bool {
        !look.number.is_nan()
            || !look.small.is_nan()
            || self.keys.contains(&look.key)
            || (look.arabic != 0 && self.latin.contains(&look.arabic))
            || look.latin.iter().any(|number| *number != 0 && self.arabic.contains(number))
    }
}

/// One row of the table of ways: the cheapest way to each cell `lo..`, and the step that led there.
#[derive(Default)]
struct Row {
    lo: usize,
    cost: Vec<f64>,
    step: Vec<u8>,
}

impl Row {
    fn cost(&self, j: usize) -> f64 {
        j.checked_sub(self.lo).and_then(|k| self.cost.get(k)).copied().unwrap_or(f64::INFINITY)
    }

    /// A new way to cell `j` wins only if it is cheaper by more than 0.000000001. A way over the limit is not kept.
    fn way(&mut self, j: usize, cost: f64, step: u8, limit: f64) {
        if cost > limit {
            return;
        }
        if self.step.is_empty() {
            self.lo = j;
        }
        if j < self.lo {
            let more = self.lo - j;
            self.cost.splice(0..0, std::iter::repeat_n(f64::INFINITY, more));
            self.step.splice(0..0, std::iter::repeat_n(0, more));
            self.lo = j;
        }
        let k = j - self.lo;
        if k >= self.cost.len() {
            self.cost.resize(k + 1, f64::INFINITY);
            self.step.resize(k + 1, 0);
        }
        if cost < self.cost[k] - 1e-9 {
            self.cost[k] = cost;
            self.step[k] = step;
        }
    }
}

/// Which ways through the table are looked at: those that cost at most `limit` and, with `band`, stay that near to the
/// straight line through the table. The end must be reached at least `room` below the limit.
#[derive(Clone, Copy)]
struct Within {
    limit: f64,
    room: f64,
    band: Option<usize>,
}

/// Ears that do not hear the same talk are not lined up to the end, so that a line of 4,000 words never takes much
/// longer than a second (a decision of 29 December 2026, not a number of the measurement): where the table of ways has
/// more than [`LONG`] cells (500 columns and 500 units, say), the cheapest way may cost at most [`FAR`] for each column
/// and each unit. Ears that differ in 30 words of 100 cost about 0.13; a line in which no word comes twice and 15 of 100
/// differ, or with one ear all in Latin letters, 0.2 to 0.29; ears that hear two different talks 0.45 and more. A line
/// beyond that gets no new mark; a shorter line is always lined up.
const LONG: usize = 250_000;
const FAR: f64 = 0.3;

/// The steps of a way: how many columns and how many units of the new ear each takes.
const STEPS: [(usize, usize); 8] = [(0, 0), (1, 1), (2, 1), (1, 2), (3, 1), (1, 3), (1, 0), (0, 1)];

/// The line-up of the ears that vote.
struct LineUp {
    /// The ears that are there, in the order 1, 2, 3 (as 0, 1, 2).
    there: Vec<usize>,
    cols: Vec<Col>,
    /// The readings of each column: the ears behind each, the first one first.
    readings: Vec<Vec<Vec<usize>>>,
    /// The line-up of ears 1 and 2 alone has a place with two readings.
    two_differ: bool,
}

/// What a place has at stake, per reading.
type Carried = BTreeSet<(Hard, String, String)>;

/// One line: the words of the ears and their units.
struct Vote<'a> {
    lang: Lang,
    ears: [&'a [Word<'a>]; 3],
    /// The units of each ear that votes; empty for an ear that is missing, empty, only an "um" or left out.
    of: [Vec<Unit>; 3],
    /// What the reader of facts says about one word alone: each different word is read once.
    numbers: RefCell<HashMap<String, Option<f64>>>,
    /// How many different units there are ([`Unit::like`]), and how far each two of them are apart, once it was worked out.
    /// Empty for a line with more than 1,024 different units.
    likes: usize,
    apart: Vec<Cell<f64>>,
    /// Every row of consonants that was worked out for a run ([`Glance::latin`], [`Glance::arabic`]), and its number;
    /// and these numbers for each run of up to three units ([`Unit::like`]) that was asked.
    consonants: RefCell<HashMap<String, u64>>,
    crossed: RefCell<HashMap<[u32; 3], Crossed>>,
}

/// [`Glance::latin`] and [`Glance::arabic`] of a run.
type Crossed = ([u64; 2], u64);

impl<'a> Vote<'a> {
    fn new(lang: Lang, ears: [&'a [Word<'a>]; 3]) -> Vote<'a> {
        let mut vote = Vote { lang, ears, of: Default::default(), numbers: RefCell::default(), likes: 0, apart: Vec::new(), consonants: RefCell::default(), crossed: RefCell::default() };
        for (e, words) in ears.iter().enumerate() {
            if !words.is_empty() && (e == 0 || !vote.left_out(words)) {
                vote.of[e] = vote.units(words);
            }
        }
        // What a unit says: its letters, and its fact as kind, value and unit.
        type Said = (String, Option<(String, String, Option<String>)>);
        let mut seen: HashMap<Said, u32> = HashMap::new();
        for unit in vote.of.iter_mut().flatten() {
            let (fact, next) = (unit.fact.as_ref().map(|f| (f.kind.clone(), f.value.py_str(), f.unit.clone())), seen.len() as u32);
            unit.like = *seen.entry((unit.key.clone(), fact)).or_insert(next);
        }
        vote.likes = seen.len();
        if vote.likes <= 1024 {
            vote.apart = vec![Cell::new(f64::NAN); vote.likes * vote.likes];
        }
        vote
    }

    fn tag(&self) -> &'static str {
        TAGS[self.lang as usize]
    }

    /// Section 2: an answer of ear 2 or 3 in the wrong letters is left out. Hindi letters in Urdu talk may support a reading.
    fn left_out(&self, words: &[Word]) -> bool {
        wrong_script(&said(words), self.tag()) && !(self.lang == Lang::Ur && words.iter().any(|w| has_hindi(w.text)))
    }

    /// The value, if the reader of facts reads the word alone as exactly one number.
    fn number_of(&self, word: &str) -> Option<f64> {
        if let Some(known) = self.numbers.borrow().get(word) {
            return *known;
        }
        let facts = read(word, Some(self.tag()));
        let value = match facts.as_slice() {
            [one] if one.kind == "number" => one.value.num(),
            _ => None,
        };
        self.numbers.borrow_mut().insert(word.to_string(), value);
        value
    }

    fn number(&self, units: &[Unit]) -> Option<f64> {
        match units {
            [one] => *one.number.get_or_init(|| self.number_of(&one.key)),
            _ => self.number_of(&key(units)),
        }
    }

    fn sounds<'u>(&self, units: &'u [Unit]) -> Cow<'u, [char]> {
        match units {
            [one] => Cow::Borrowed(one.sounds.get_or_init(|| sounds(&one.key)).as_slice()),
            _ => Cow::Owned(sounds(&key(units))),
        }
    }

    fn unlike(&self, a: &[Unit], b: &[Unit]) -> f64 {
        unlike(&self.sounds(a), &self.sounds(b))
    }

    /// Section 3: the units of an ear's words.
    fn units(&self, words: &[Word]) -> Vec<Unit> {
        if self.lang != Lang::Ur || !words.iter().any(|w| has_hindi(w.text)) {
            return self.plain_units(words);
        }
        // 3.7: a word with a Hindi letter is a unit by itself; the words between two such words run by run.
        let (mut out, mut i) = (Vec::new(), 0);
        while i < words.len() {
            let mut j = i + 1;
            if has_hindi(words[i].text) {
                let key: String = words[i].text.chars().filter(|c| is_alnum(*c) || ('\u{0900}'..='\u{0963}').contains(c)).collect();
                if !key.is_empty() {
                    out.push(Unit::new(vec![key], (i, j), None, &words[i..j]));
                }
            } else {
                while j < words.len() && !has_hindi(words[j].text) {
                    j += 1;
                }
                out.extend(self.plain_units(&words[i..j]).into_iter().map(|mut unit| {
                    unit.raw = (unit.raw.0 + i, unit.raw.1 + i);
                    unit
                }));
            }
            i = j;
        }
        out
    }

    fn plain_units(&self, words: &[Word]) -> Vec<Unit> {
        let t = tables();
        // The words without the sounds of thinking, one blank between them, and where each stands (in characters).
        let (mut text, mut length, mut own) = (String::new(), 0, Vec::new());
        for (i, word) in words.iter().enumerate() {
            if is_sound(word.text, self.lang) {
                continue;
            }
            if !text.is_empty() {
                text.push(' ');
                length += 1;
            }
            let end = length + word.text.chars().count();
            own.push((length, end, i));
            text.push_str(word.text);
            length = end;
        }
        let chars: Vec<char> = text.chars().collect();
        // 3.4: digits and what stands right behind them are one word if the table of spellings knows them ("3" "rd").
        let mut tokens: Vec<(String, usize, usize)> = Vec::new();
        for (word, from, to) in cut(&text, self.lang) {
            match tokens.last_mut() {
                Some(last) if last.2 == from && !last.0.is_empty() && last.0.chars().all(|c| c.is_ascii_digit()) && t.spell.contains_key(format!("{}{word}", last.0).as_str()) => {
                    last.0.push_str(&word);
                    last.2 = to;
                }
                _ => tokens.push((word, from, to)),
            }
        }
        // Each word after 3.4 and 3.5: its place in the text, and the first and behind the last of the ear's own words.
        struct Part {
            word: String,
            from: usize,
            to: usize,
            first: usize,
            behind: usize,
        }
        let mut parts: Vec<Part> = Vec::new();
        for (word, from, to) in tokens {
            let (lo, hi) = (own.partition_point(|o| o.1 <= from), own.partition_point(|o| o.0 < to));
            if lo >= hi {
                continue;
            }
            let (first, behind) = (own[lo].2, own[hi - 1].2 + 1);
            let written: String = chars[from..to].iter().collect();
            let spelled = t.spell.get(word.as_str()).copied().unwrap_or(word.as_str());
            for part in spelled.split(is_space).filter(|p| !p.is_empty()) {
                // 3.5: the same word twice counts once.
                let lone = part.chars().count() == 1 && is_upper(&written) && written != "I" && written != "A";
                let again = parts.last().is_some_and(|last| last.word == part && last.to < from && chars[last.to..from].iter().all(|c| BETWEEN.contains(c)))
                    && !(t.not.contains(part) || t.never_once.contains(part) || self.number_of(part).is_some() || part.chars().any(|c| digit_value(c).is_some()) || lone);
                match parts.last_mut() {
                    Some(last) if again => (last.to, last.behind) = (to, behind),
                    _ => parts.push(Part { word: part.to_string(), from, to, first, behind }),
                }
            }
        }
        // 3.6: a fact binds all words that it touches, and so do words that came out of one word of the ear.
        let mut group: Vec<usize> = (0..parts.len()).collect();
        fn head(group: &mut [usize], mut i: usize) -> usize {
            while group[i] != i {
                group[i] = group[group[i]];
                i = group[i];
            }
            i
        }
        let one = |group: &mut [usize], i: usize, j: usize| {
            let (a, b) = (head(group, i), head(group, j));
            group[a.max(b)] = a.min(b);
        };
        let mut facts: HashMap<usize, Stake> = HashMap::new();
        for fact in read(&text, Some(self.tag())) {
            if !COUNTED_KINDS.contains(&fact.kind.as_str()) || fact.soft {
                continue;
            }
            let touched: Vec<usize> = (0..parts.len()).filter(|i| (parts[*i].from as i64) < fact.end && fact.start < parts[*i].to as i64).collect();
            for i in touched.iter().skip(1) {
                one(&mut group, touched[0], *i);
            }
            if let Some(first) = touched.first() {
                facts.insert(*first, Stake { kind: fact.kind, value: fact.value, unit: fact.unit });
            }
        }
        for i in 1..parts.len() {
            if parts[i].first < parts[i - 1].behind {
                one(&mut group, i - 1, i);
            }
        }
        let mut members: BTreeMap<usize, Vec<usize>> = BTreeMap::new();
        for i in 0..parts.len() {
            members.entry(head(&mut group, i)).or_default().push(i);
        }
        let mut out = Vec::with_capacity(members.len());
        for of in members.values() {
            let from = of.iter().map(|i| parts[*i].first).min().unwrap_or(0);
            let to = of.iter().map(|i| parts[*i].behind).max().unwrap_or(0);
            let mut said: Vec<Stake> = of.iter().filter_map(|i| facts.remove(i)).collect();
            let fact = if said.len() == 1 { said.pop() } else { None };
            out.push(Unit::new(of.iter().map(|i| parts[*i].word.clone()).collect(), (from, to), fact, words.get(from..to).unwrap_or(&[])));
        }
        out
    }

    /// Section 4, point 5: the same consonants in Latin (`a`) and in Arabic letters (`b`).
    fn across(&self, a: &[Unit], b: &[Unit]) -> bool {
        if !a.iter().any(|u| u.latin) || b.iter().any(|u| u.latin || u.digit) || !b.iter().any(|u| u.arabic) {
            return false;
        }
        let (latin, arabic) = (consonants(&key(a)), consonants(&key(b)));
        latin.iter().any(|x| x.chars().count() > 1 && arabic.contains(x))
    }

    /// Section 4: whether two runs of units say the same. `a` is the earlier ear's.
    fn eq(&self, a: &[Unit], b: &[Unit]) -> bool {
        self.eq_known(a, b, None)
    }

    /// [`Self::eq`]. `across`: whether the two have the same consonants in Latin and in Arabic letters, one way or the other
    /// ([`Self::across`]), if that is known already.
    fn eq_known(&self, a: &[Unit], b: &[Unit], across: Option<bool>) -> bool {
        if a.is_empty() || b.is_empty() {
            return a.is_empty() && b.is_empty();
        }
        if a.iter().chain(b).any(|u| u.hindi) {
            return same_key(a, b) || self.unlike(a, b) <= 0.12;
        }
        if same_key(a, b) {
            return true;
        }
        let counts = |x: &[Unit]| x.len() == 1 || x.iter().all(|u| u.fact.is_some() || self.number(std::slice::from_ref(u)).is_some());
        if counts(a) && counts(b) {
            let (x, y) = (self.number(a), self.number(b));
            if x.is_some() && x == y {
                return true;
            }
            let digits = |u: &[Unit]| u.iter().all(|u| u.digits);
            let small = |u: &[Unit]| tables().small_number.get(&*key(u)).copied();
            if (digits(a) && x.is_some() && small(b) == x) || (digits(b) && y.is_some() && small(a) == y) {
                return true;
            }
        }
        if self.lang != Lang::En && across.unwrap_or_else(|| self.across(a, b) || self.across(b, a)) {
            return true;
        }
        if let ([Unit { fact: Some(f), .. }], [Unit { fact: Some(g), .. }]) = (a, b) {
            let one_coin = |x: &Option<String>, y: &Option<String>| match (x, y) {
                (Some(x), Some(y)) => SAME_MONEY.iter().any(|(p, q)| (p == x && q == y) || (p == y && q == x)),
                _ => false,
            };
            return f.kind == g.kind && f.value.py_str() == g.value.py_str() && (f.unit == g.unit || one_coin(&f.unit, &g.unit));
        }
        false
    }

    /// Where it is kept how far a unit ([`Unit::like`]) is apart from each other unit. None: not kept for this one.
    fn kept(&self, like: u32) -> Option<&[Cell<f64>]> {
        let from = (like as usize).checked_mul(self.likes)?;
        if self.apart.is_empty() || like as usize >= self.likes {
            return None;
        }
        self.apart.get(from..from + self.likes)
    }

    /// Section 5, the times left aside: how far two runs of units are apart. `a` is the earlier ear's; none of the two is empty.
    /// `heard`: what the two sound like, and `across`: whether they have the same consonants in Latin and in Arabic letters,
    /// if that is known already.
    fn far(&self, a: &[Unit], b: &[Unit], heard: Option<(&Heard, &Heard)>, across: Option<bool>) -> f64 {
        if a.iter().chain(b).any(|u| u.hindi) {
            let unlike = match heard {
                Some((a, b)) => unlike(&a.sounds, &b.sounds),
                None => self.unlike(a, b),
            };
            if same_key(a, b) || unlike <= 0.12 { 0.0 } else { 0.4 + 0.8 * unlike }
        } else if self.eq_known(a, b, across) {
            0.0
        } else if a[0].fact.is_some() != b[0].fact.is_some() {
            0.95
        } else {
            // Without a letter in common every letter of the longer key is changed or added: 1, as [`far`] counts it.
            let (x, y) = (a.iter().fold(0, |all, u| all | u.mask), b.iter().fold(0, |all, u| all | u.mask));
            let letters = if x & y == 0 && x | y != 0 { 1.0 } else { far(&key_chars(a), &key_chars(b)) };
            0.4 + 0.8 * letters
        }
    }

    /// What the line-up needs to know of a run of units. `cross`: a Latin word and a word in Arabic letters can be the same
    /// in this line, so the consonants of the run are worked out.
    fn glance(&self, run: &[Unit], cross: bool) -> Glance {
        let counts = run.len() == 1 || run.iter().all(|u| u.fact.is_some() || self.number(std::slice::from_ref(u)).is_some());
        // What [`Self::across`] compares: the very same conditions and the very same consonants, once for the run.
        // Runs of the same one, two or three units are asked once in a line.
        let mut likes = [u32::MAX; 3];
        likes.iter_mut().zip(run).for_each(|(like, unit)| *like = unit.like);
        let known = if cross && run.len() <= 3 { self.crossed.borrow().get(&likes).copied() } else { None };
        let (latin, arabic) = known.unwrap_or_else(|| {
            let (mut latin, mut arabic) = ([0; 2], 0);
            let kept = |word: String| {
                let mut all = self.consonants.borrow_mut();
                let next = all.len() as u64 + 1;
                *all.entry(word).or_insert(next)
            };
            if cross && run.iter().any(|u| u.latin) {
                for (number, word) in latin.iter_mut().zip(consonants(&key(run))) {
                    if word.chars().count() > 1 {
                        *number = kept(word);
                    }
                }
            } else if cross && run.iter().any(|u| u.arabic) && !run.iter().any(|u| u.digit) {
                arabic = consonants(&key(run)).into_iter().next().map_or(0, kept);
            }
            if cross && run.len() <= 3 {
                self.crossed.borrow_mut().insert(likes, (latin, arabic));
            }
            (latin, arabic)
        });
        let hindi = run.iter().any(|u| u.hindi);
        // What [`Self::eq`] asks of two runs that count: asked once for the run. Hindi letters are compared by their sounds.
        let asked = counts && !hindi && !run.is_empty();
        let small = if asked { tables().small_number.get(&*key(run)).copied() } else { None };
        Glance {
            units: run.len() as u32,
            key: mixed(run.iter().flat_map(|u| u.key.bytes()).map(u32::from)),
            kinds: if hindi { HINDI } else { 0 } | if counts { COUNTS } else { 0 } | if run.iter().all(|u| u.digits) { DIGITS } else { 0 },
            number: if asked { self.number(run) } else { None }.unwrap_or(f64::NAN),
            small: small.unwrap_or(f64::NAN),
            latin,
            arabic,
            like: if let [one] = run { one.like } else { u32::MAX },
            middle: middle(run.first().and_then(|u| u.start), run.last().and_then(|u| u.end)).unwrap_or(f64::NAN),
            heard: u32::MAX,
            firm: 0,
            firm_kinds: 0,
            counted: 0,
        }
    }

    /// Section 4, the numbers: both runs count, and they are the same number, or one is that number in digits and the other
    /// the word for it. The very questions of [`Self::eq`], answered from what was asked once for each run.
    fn one_number(a: &Glance, b: &Glance) -> bool {
        let digits = |look: &Glance| look.kinds & DIGITS != 0;
        a.kinds & b.kinds & COUNTS != 0 && (a.number == b.number || (digits(a) && b.small == a.number) || (digits(b) && a.small == b.number))
    }

    /// The answer of [`Self::across`] for two runs, one way or the other, from the looks at them (both of this line, and
    /// made for a line in which it can say yes at all): the consonants of the one as a Latin word are the consonants of
    /// the other in Arabic letters. So the consonants of a run are worked out once, and never again for each pair.
    fn can_cross(a: &Glance, b: &Glance) -> bool {
        (b.arabic != 0 && a.latin.contains(&b.arabic)) || (a.arabic != 0 && b.latin.contains(&a.arabic))
    }

    /// [`Self::can_cross`], as [`Self::eq_known`] takes it.
    fn across_known(a: &Glance, b: &Glance) -> Option<bool> {
        Some(Self::can_cross(a, b))
    }

    /// [`Self::eq`] of two runs that the line-up looked at (`a` and `b` are the looks, `x` and `y` the runs), none of them
    /// empty and at least one of them longer than one unit. Without Hindi letters such runs say the same in three ways only
    /// (two facts are compared only as one unit each): the same letters, which have the same number for their letters; the
    /// same number, which the looks know ([`Self::one_number`]); the same consonants in Latin and in Arabic letters, which
    /// the looks know too ([`Self::can_cross`]; not in English talk). So [`Self::eq`] is asked only for runs with the same
    /// number for their letters. With Hindi letters the sounds decide, and they are worked out already.
    fn same(&self, looks: &Looks, a: &Glance, b: &Glance, x: &[Unit], y: &[Unit]) -> bool {
        if (a.kinds | b.kinds) & HINDI == 0 {
            let across = self.lang != Lang::En && Self::can_cross(a, b);
            return across || Self::one_number(a, b) || (a.key == b.key && self.eq_known(x, y, Some(false)));
        }
        // The same letters sound the same, so two runs that are far apart do not have the same letters either.
        // Firm sounds to change, add or take away: as many as one row has more than the other, and one if their kinds differ.
        let edits = a.firm.abs_diff(b.firm).max(u32::from(a.firm_kinds != b.firm_kinds));
        if a.heard != u32::MAX && b.heard != u32::MAX && too_many(edits as usize, a.counted.max(b.counted) as usize) {
            return false;
        }
        let Some((first, second)) = looks.heard(a, b) else { return self.eq(x, y) };
        let alike = || !first.far_apart(second) && (same_key(x, y) || unlike(&first.sounds, &second.sounds) <= 0.12);
        if a.heard == b.heard {
            return alike();
        }
        // Two runs with different sounds do not have the same letters: the answer is that of their sounds, and it is kept.
        *looks.alike.borrow_mut().entry((a.heard, b.heard)).or_insert_with(alike)
    }

    fn looks(&self, cols: &[Col], there: &[usize], ear: usize) -> Looks {
        let (new, n) = (&self.of[ear], cols.len());
        let at = |e: usize, i: usize| if i < n { cols[i].at[e].0 } else { self.of[e].len() };
        // In a line with Hindi letters words are compared by their sounds: the sounds of every run, once.
        let hindi = there.iter().chain([&ear]).any(|e| self.of[*e].iter().any(|u| u.hindi));
        let heard: RefCell<Vec<Heard>> = RefCell::default();
        let places: RefCell<HashMap<Vec<char>, u32>> = RefCell::default();
        // Section 4, point 5: only in Urdu and Arabic talk, and only if an ear wrote a Latin letter at all.
        let cross = self.lang != Lang::En && there.iter().chain([&ear]).any(|e| self.of[*e].iter().any(|u| u.latin));
        let glance = |run: &[Unit]| {
            let mut look = self.glance(run, cross);
            if hindi && !run.is_empty() {
                // Runs with the same sounds share one place.
                let (sounds, mut heard) = (self.sounds(run), heard.borrow_mut());
                let at = match places.borrow().get(&*sounds) {
                    Some(at) => *at,
                    None => heard.len() as u32,
                };
                if at as usize == heard.len() {
                    places.borrow_mut().insert(sounds.to_vec(), at);
                    heard.push(Heard::of(sounds.into_owned()));
                }
                let sounds = &heard[at as usize];
                (look.heard, look.firm, look.counted) = (at, sounds.firm.len() as u32, sounds.counted as u32);
                look.firm_kinds = mixed(sounds.firm.iter().map(|kind| u32::from(*kind)));
            }
            look
        };
        let columns = [1, 2, 3].map(|k| {
            let mut of: [Vec<Glance>; 3] = Default::default();
            there.iter().for_each(|e| of[*e] = (0..(n + 1).saturating_sub(k)).map(|i| glance(self.of[*e].get(at(*e, i)..at(*e, i + k)).unwrap_or(&[]))).collect());
            of
        });
        let wrote = |i: usize| there.iter().filter(|e| columns[0][**e][i].units > 0).count();
        let units = [1, 2, 3].map(|k| (0..(new.len() + 1).saturating_sub(k)).map(|j| glance(&new[j..j + k])).collect::<Vec<Glance>>());
        let mut looks = Looks {
            left_out: (0..n).map(|i| GAP * (0.4 + 0.6 * wrote(i) as f64 / there.len() as f64)).collect(),
            heard: heard.into_inner(),
            alike: RefCell::default(),
            units,
            columns,
            sieves: None,
            known: Default::default(),
            counts: vec![0; new.len().div_ceil(64)],
            free: Default::default(),
            least_left: GAP,
        };
        looks.known = [0, 1, 2].map(|k| Known::of(looks.units[k].iter()));
        for j in 0..new.len() {
            let longer = looks.units[1].get(j).map_or(0, |look| look.kinds) | looks.units[2].get(j).map_or(0, |look| look.kinds);
            looks.counts[j / 64] |= u64::from(longer & COUNTS != 0) << (j % 64);
        }
        if hindi {
            looks.sieves = Some([0, 1, 2].map(|k| Sieve::new(&looks.units[k], &looks.heard)));
        }
        looks.least_left = looks.left_out.iter().copied().fold(GAP, f64::min);
        looks.free = Self::free(&looks, there, n, new.len());
        looks
    }

    /// [`Looks::free`]: for each column whether it can begin a step of two or three columns with one unit of the new ear,
    /// and for each unit whether it can begin a step of one column with two or three units; counted from the end. A step
    /// is counted wherever [`Self::same`] can say yes for some unit or some column: by the letters, numbers and
    /// consonants of the runs ([`Known::may_say`]), and in a line with Hindi letters by their sounds ([`Sieve`]).
    fn free(looks: &Looks, there: &[usize], n: usize, m: usize) -> (Vec<u32>, Vec<u32>) {
        let (columns, units) = (&looks.columns, &looks.units);
        let wrote = |i: usize| there.iter().map(move |e| &columns[0][*e][i]).filter(|look| look.units > 0);
        let (of_units, of_columns) = (&looks.known[0], Known::of((0..n).flat_map(wrote)));
        let heard = |look: &Glance| looks.heard.get(look.heard as usize);
        // By their sounds: the runs of two and of three units that can sound like what some ear wrote in some column.
        let mut sound = [1, 2].map(|k| vec![0u64; units[k].len().div_ceil(64)]);
        let mut one = vec![0u64; units[0].len().div_ceil(64)];
        if let Some(sieves) = &looks.sieves {
            for (look, sounds) in (0..n).flat_map(wrote).filter_map(|look| Some((look, heard(look)?))) {
                sieves[1].add(look, sounds, &units[1], &mut sound[0]);
                sieves[2].add(look, sounds, &units[2], &mut sound[1]);
            }
        }
        let (mut free_columns, mut free_units) = (vec![0u32; n + 1], vec![0u32; m + 1]);
        for i in (0..n).rev() {
            let mut most = 0;
            for k in [2, 3] {
                let several = there.iter().filter_map(|e| columns[k - 1][*e].get(i)).filter(|look| look.units > 1);
                let may = i + k <= n && several.into_iter().any(|look| {
                    of_units.may_say(look) || looks.sieves.as_ref().zip(heard(look)).is_some_and(|(sieves, sounds)| {
                        one.fill(0);
                        sieves[0].add(look, sounds, &units[0], &mut one);
                        one.iter().any(|bits| *bits != 0)
                    })
                });
                if may {
                    most = k as u32 - 1;
                }
            }
            free_columns[i] = free_columns[i + 1] + most;
        }
        for j in (0..m).rev() {
            let mut most = 0;
            for k in [2, 3] {
                let sounds = sound[k - 2].get(j / 64).is_some_and(|bits| bits >> (j % 64) & 1 != 0);
                if units[k - 1].get(j).is_some_and(|look| sounds || of_columns.may_say(look)) {
                    most = k as u32 - 1;
                }
            }
            free_units[j] = free_units[j + 1] + most;
        }
        (free_columns, free_units)
    }

    fn col(&self, col: &Col, e: usize) -> &[Unit] {
        self.of[e].get(col.at[e].0..col.at[e].1).unwrap_or(&[])
    }

    /// `from..to` in the ear's own words of what it has in a column.
    fn raw(&self, col: &Col, e: usize) -> Option<(usize, usize)> {
        let units = self.col(col, e);
        Some((units.first()?.raw.0, units.last()?.raw.1))
    }

    /// Section 5: the next ear is laid along the columns by the cheapest way.
    ///
    /// The table of ways is walked only as far as a limit on the cost. That gives the very same way as the whole table as
    /// long as the cheapest way lies well below the limit: a way over the limit can only win in a cell whose own cost is over
    /// the limit (within 0.000000014 for each step, because a cell is reached from at most seven others), and the way that
    /// is taken back from the end only passes cells that are cheaper than the end. A cell is also left out if its cost and
    /// what is still to pay from it at the least ([`Looks::still`]) are over the limit together: every way through it ends
    /// over the limit, and the cells of the way that is taken back all lead to the end for the cost of the end.
    ///
    /// The first limit is small, for ears that agree nearly everywhere. The next one is the cost of a way near the straight
    /// line through the table: the cheapest way cannot cost more than any way.
    ///
    /// None: a long line, and this ear is too far from the others ([`FAR`]). Then there is no line-up and no new mark.
    fn lay(&self, cols: &[Col], there: &[usize], ear: usize) -> Option<Vec<Col>> {
        let steps = cols.len() + self.of[ear].len();
        let room = 0.05 + steps as f64 * 1e-7;
        let looks = self.looks(cols, there, ear);
        // Ears that agree nearly everywhere: a small limit finds the way at once.
        if let Some((way, _)) = self.lay_within(cols, there, ear, &looks, Within { limit: 4.0, room, band: None }) {
            return Some(way);
        }
        let long = (cols.len() + 1) * (self.of[ear].len() + 1) > LONG;
        let most = if long { FAR * steps as f64 + room } else { f64::INFINITY };
        let near = Within { limit: f64::INFINITY, room: 0.0, band: Some(16) };
        let mut limit = self.lay_within(cols, there, ear, &looks, near).map_or(12.0, |(_, cost)| cost + 2.0 * room).min(most);
        loop {
            if let Some((way, _)) = self.lay_within(cols, there, ear, &looks, Within { limit, room, band: None }) {
                return Some(way);
            }
            if limit == f64::INFINITY {
                // Not reached: without a limit the end is always found. Every unit in a column of its own.
                let behind = |e: usize| self.of[e].len();
                return Some(cols.iter().copied().chain((0..self.of[ear].len()).map(|u| {
                    let mut col = Col::default();
                    there.iter().for_each(|e| col.at[*e] = (behind(*e), behind(*e)));
                    col.at[ear] = (u, u + 1);
                    col
                })).collect());
            }
            if limit >= most {
                return None;
            }
            limit = if limit > GAP * steps as f64 { f64::INFINITY } else { limit * 3.0 }.min(most);
        }
    }

    /// The cheapest way among those that are looked at ([`Within`]), and its cost. None if the end is not reached at least
    /// `room` below the limit.
    fn lay_within(&self, cols: &[Col], there: &[usize], ear: usize, looks: &Looks, within: Within) -> Option<(Vec<Col>, f64)> {
        let Within { limit, room, band } = within;
        let new = &self.of[ear];
        let (n, m) = (cols.len(), new.len());
        let at = |e: usize, i: usize| if i < n { cols[i].at[e].0 } else { self.of[e].len() };
        let run = |e: usize, i: usize, k: usize| self.of[e].get(at(e, i)..at(e, i + k)).unwrap_or(&[]);
        let (columns, units) = (&looks.columns, &looks.units);
        // With a band: the first and the last unit of each row that are looked at.
        let ends: Vec<(usize, usize)> = band.map_or(Vec::new(), |wide| {
            let (m, n) = (m as u64, n.max(1) as u64);
            (0..=n as usize).map(|i| ((i as u64 * m / n) as usize, ((i as u64 + 1) * m).div_ceil(n) as usize + wide)).map(|(lo, hi)| (lo.saturating_sub(wide), hi)).collect()
        });
        let inside = |i: usize, j: usize| ends.get(i).is_none_or(|(lo, hi)| *lo <= j && j <= *hi);
        let mut rows: Vec<Row> = (0..=n).map(|_| Row::default()).collect();
        rows[0].way(0, 0.0, 0, limit);
        let mut end = f64::INFINITY;
        // In a line with Hindi letters: the units, the runs of two and the runs of three of the new ear that can sound like
        // something in the row ([`Sieve`]).
        let mut sounds_like = [0, 1, 2].map(|k| vec![0u64; if looks.sieves.is_some() { units[k].len().div_ceil(64) } else { 0 }]);
        for i in 0..=n {
            if i < n && rows[i].cost.is_empty() {
                // No way leads into this row.
                continue;
            }
            // What is the same for every unit in this row: what each ear wrote in this column, and in this and the next one
            // or two together (only runs of more than one unit can be several columns for one unit).
            // An ear, what it wrote in this column, and where it is kept how far that is apart from each unit.
            type Wrote<'a> = (usize, &'a Glance, Option<&'a [Cell<f64>]>);
            let wrote: Vec<Wrote> = if i < n {
                there.iter().map(|e| (*e, &columns[0][*e][i])).filter(|(_, look)| look.units > 0).map(|(e, look)| (e, look, self.kept(look.like))).collect()
            } else {
                Vec::new()
            };
            let several: [Vec<(usize, &Glance)>; 2] = [2, 3].map(|k| {
                let looks = |e: &usize| columns[k - 1][*e].get(i).filter(|look| look.units > 1).map(|look| (*e, look));
                if i + k <= n { there.iter().filter_map(looks).collect() } else { Vec::new() }
            });
            let numbers = several.iter().flatten().any(|(_, look)| look.kinds & COUNTS != 0);
            let one_keys: Vec<u64> = wrote.iter().map(|(_, look, _)| look.key).collect();
            let several_keys: Vec<u64> = several.iter().flatten().map(|(_, look)| look.key).collect();
            let one_cross = crossing(wrote.iter().map(|(_, look, _)| *look));
            let several_cross = crossing(several.iter().flatten().map(|(_, look)| *look));
            // Whether anything in this row can say the same as a unit of the new ear, or as two or three of them, by its
            // letters, as a number or by its consonants: if not, no unit is asked.
            let row_may = numbers
                || several.iter().flatten().any(|(_, look)| looks.known[0].may_say(look))
                || wrote.iter().any(|(_, look, _)| looks.known[1].may_say(look) || looks.known[2].may_say(look));
            if let Some(sieves) = &looks.sieves {
                sounds_like.iter_mut().for_each(|bits| bits.fill(0));
                let heard = |look: &Glance| looks.heard.get(look.heard as usize);
                for (look, sounds) in several.iter().flatten().filter_map(|(_, look)| Some((*look, heard(look)?))) {
                    sieves[0].add(look, sounds, &units[0], &mut sounds_like[0]);
                }
                for (look, sounds) in wrote.iter().filter_map(|(_, look, _)| Some((*look, heard(look)?))) {
                    sieves[1].add(look, sounds, &units[1], &mut sounds_like[1]);
                    sieves[2].add(look, sounds, &units[2], &mut sounds_like[2]);
                }
            }
            let (lo, mut j) = (rows[i].lo, rows[i].lo);
            while j - lo < rows[i].cost.len() {
                let cost = rows[i].cost[j - lo];
                if cost.is_finite() {
                    // A way that cannot reach the end within the limit is not kept ([`Looks::still`]).
                    let mut go = |columns: usize, units: usize, cost: f64, step: u8| {
                        let (i, j) = (i + columns, j + units);
                        if inside(i, j) && cost + looks.still(i, j) <= limit {
                            rows[i].way(j, cost, step, limit);
                        }
                    };
                    if i < n && j < m {
                        // This column with this unit: how far it is from what each ear wrote here.
                        let (unit, mut least, mut sum) = (&units[0][j], f64::INFINITY, 0.0);
                        for (e, look, kept) in &wrote {
                            let kept = kept.and_then(|kept| kept.get(unit.like as usize));
                            let mut d = match kept {
                                Some(kept) if !kept.get().is_nan() => kept.get(),
                                _ => {
                                    let d = self.far(run(*e, i, 1), &new[j..j + 1], looks.heard(look, unit), Self::across_known(look, unit));
                                    kept.into_iter().for_each(|kept| kept.set(d));
                                    d
                                }
                            };
                            if (look.middle - unit.middle).abs() > 900.0 {
                                d += 0.5;
                            }
                            (least, sum) = (least.min(d), sum + d);
                        }
                        go(1, 1, cost + least + 0.15 * (sum / wrote.len() as f64 - least), 1);
                        // Two or three columns with one unit, one column with two or three units: only if they say the same.
                        // A quick look first: if none of them can say the same ([`Self::same`]), nothing is asked.
                        let counts = looks.counts[j / 64] >> (j % 64) & 1 != 0;
                        // By their sounds (a line with Hindi letters): this unit, the two and the three from here on.
                        let sounds = |k: usize| sounds_like[k].get(j / 64).is_some_and(|bits| bits >> (j % 64) & 1 != 0);
                        let sounds = [sounds(0), sounds(1), sounds(2)];
                        // By their letters, as numbers, or by their consonants in two writings.
                        let other = counts
                            || (row_may && {
                                let (two, three) = (units[1].get(j), units[2].get(j));
                                numbers
                                    || several_keys.contains(&unit.key)
                                    || two.is_some_and(|look| one_keys.contains(&look.key) || crosses(look, &one_cross))
                                    || three.is_some_and(|look| one_keys.contains(&look.key) || crosses(look, &one_cross))
                                    || crosses(unit, &several_cross)
                            });
                        for k in if other || sounds.contains(&true) { &[2, 3][..] } else { &[][..] } {
                            let k = *k;
                            if (other || sounds[0]) && several[k - 2].iter().any(|(e, look)| self.same(looks, look, unit, run(*e, i, k), &new[j..j + 1])) {
                                go(k, 1, cost, 2 * k as u8 - 2);
                            }
                            let longer = units[k - 1].get(j).filter(|_| other || sounds[k - 1]);
                            if longer.is_some_and(|longer| wrote.iter().any(|(e, look, _)| self.same(looks, look, longer, run(*e, i, 1), &new[j..j + k]))) {
                                go(1, k, cost, 2 * k as u8 - 1);
                            }
                        }
                    }
                    if i < n {
                        // This ear wrote nothing in this column.
                        go(1, 0, cost + looks.left_out[i], 6);
                    }
                    if j < m {
                        // A new column for this unit.
                        go(0, 1, cost + GAP, 7);
                    }
                }
                j += 1;
            }
            if i == n {
                end = rows[n].cost(m);
            }
            rows[i].cost = Vec::new();
        }
        if !end.is_finite() || end > limit - room {
            return None;
        }
        let (mut out, mut here) = (Vec::new(), (n, m));
        while here != (0, 0) {
            let row = &rows[here.0];
            let (columns, units) = STEPS[*row.step.get(here.1.checked_sub(row.lo)?)? as usize];
            let from = (here.0.checked_sub(columns)?, here.1.checked_sub(units)?);
            if from == here {
                return None;
            }
            let mut col = Col::default();
            there.iter().for_each(|e| col.at[*e] = (at(*e, from.0), at(*e, here.0)));
            col.at[ear] = (from.1, here.1);
            out.push(col);
            here = from;
        }
        out.reverse();
        Some((out, end))
    }

    /// Section 6: the readings of a column. An ear joins the first reading whose first ear says the same.
    fn readings(&self, col: &Col, there: &[usize]) -> Vec<Vec<usize>> {
        let late = |e: usize| self.lang == Lang::Ur && e != there[0] && self.col(col, e).iter().any(|u| u.hindi);
        let mut out: Vec<Vec<usize>> = Vec::new();
        for e in there.iter().copied().filter(|e| !late(*e)) {
            match out.iter_mut().find(|reading| self.eq(self.col(col, reading[0]), self.col(col, e))) {
                Some(reading) => reading.push(e),
                None => out.push(vec![e]),
            }
        }
        // An answer in Hindi letters never makes a reading: it goes behind the one that it is least unlike, or behind nothing.
        for e in there.iter().copied().filter(|e| late(*e)) {
            let mut near: Vec<(f64, usize)> = out
                .iter()
                .enumerate()
                .map(|(i, reading)| (if self.col(col, reading[0]).is_empty() { 1.0 } else { self.unlike(self.col(col, reading[0]), self.col(col, e)) }, i))
                .collect();
            near.sort_by(|a, b| a.0.total_cmp(&b.0).then(a.1.cmp(&b.1)));
            if let Some(best) = near.first()
                && best.0 <= 0.25
                && near.get(1).is_none_or(|next| next.0 - best.0 >= 0.1 || (best.0 == 0.0 && next.0 > 0.0))
            {
                out[best.1].push(e);
            }
        }
        out
    }

    /// The columns of the line. None: a long line whose ears are too far apart ([`FAR`]).
    fn line_up(&self) -> Option<LineUp> {
        let (mut there, mut cols, mut two_differ): (Vec<usize>, Vec<Col>, bool) = (Vec::new(), Vec::new(), false);
        for e in 0..3 {
            if self.of[e].is_empty() {
                continue;
            }
            cols = if there.is_empty() {
                (0..self.of[e].len()).map(|u| {
                    let mut col = Col::default();
                    col.at[e] = (u, u + 1);
                    col
                }).collect()
            } else {
                self.lay(&cols, &there, e)?
            };
            there.push(e);
            if there == [0, 1] {
                two_differ = cols.iter().any(|col| self.readings(col, &there).len() > 1);
            }
        }
        let readings = cols.iter().map(|col| self.readings(col, &there)).collect();
        Some(LineUp { there, cols, readings, two_differ })
    }

    /// Section 7: the clues of each reading of place `i`, in the order in which they are added up.
    fn clues(&self, i: usize, up: &LineUp, hindi_line: bool) -> Vec<Vec<(String, f64)>> {
        let (cols, there, n) = (&up.cols, &up.there, up.cols.len());
        let col = &cols[i];
        let span = |j: usize, e: usize| {
            let units = self.col(&cols[j], e);
            match (units.first()?.start, units.last()?.end) {
                (Some(start), Some(end)) => Some((start as f64, end as f64)),
                _ => None,
            }
        };
        let beside = || [i.checked_sub(1), Some(i + 1).filter(|j| *j < n)].into_iter().flatten();
        // How long one letter takes around here by the clock of ear 1 and of ear 2.
        let mut ms = [None; 3];
        for e in [0, 1] {
            if there.contains(&e) {
                let timed: Vec<((f64, f64), usize)> = (i.saturating_sub(5)..(i + 6).min(n)).filter_map(|j| Some((span(j, e)?, key_len(self.col(&cols[j], e))))).collect();
                let letters: usize = timed.iter().map(|t| t.1).sum();
                if letters >= 8 {
                    let (first, last) = timed.iter().fold((f64::INFINITY, f64::NEG_INFINITY), |(first, last), t| (first.min(t.0.0), last.max(t.0.1)));
                    ms[e] = Some(((last - first) / letters as f64).max(20.0));
                }
            }
        }
        let agree = |j: usize, e: usize| {
            let behind = up.readings[j].iter().find(|reading| reading.contains(&e)).map_or(0, Vec::len);
            let all: usize = up.readings[j].iter().map(Vec::len).sum();
            behind.saturating_sub(1) as f64 / all.saturating_sub(1).max(1) as f64
        };
        let clip = |x: f64| x.clamp(-1.5, 1.5);
        let odds = |p: f64| (-(1.0005 - p.clamp(0.0, 1.0)).log10()).min(3.0);
        let mut out = Vec::new();
        for reading in &up.readings[i] {
            let first = self.col(col, reading[0]);
            let k = key_chars(first);
            let side = if reading.contains(&0) { "s" } else { "ao" };
            let rest: Vec<usize> = there.iter().copied().filter(|e| !reading.contains(e)).collect();
            let behind: String = (0..3).filter(|e| reading.contains(e)).map(|e| LETTER[e]).collect();
            let mut clues: Vec<(String, f64)> = vec![(format!("ears:{behind}"), 1.0)];
            if reading.contains(&2) && hindi_line {
                clues.push((format!("hindi:{behind}"), 1.0));
            }
            for e in reading {
                let near: Vec<f64> = beside().map(|j| agree(j, *e)).collect();
                let near = if near.is_empty() { 1.0 } else { near.iter().sum::<f64>() / near.len() as f64 };
                clues.push((format!("beside:{}", LETTER[*e]), near - 0.8));
            }
            if k.is_empty() {
                clues.push((format!("hole:{behind}"), 1.0));
                for e in reading {
                    let Some(ms) = ms[*e] else { continue };
                    let before = (0..i).rev().find(|j| !self.col(&cols[*j], *e).is_empty()).and_then(|j| span(j, *e));
                    let after = (i + 1..n).find(|j| !self.col(&cols[*j], *e).is_empty()).and_then(|j| span(j, *e));
                    if let (Some(before), Some(after)) = (before, after) {
                        let want = rest.iter().map(|r| key_len(self.col(col, *r))).max().unwrap_or(0) as f64 * ms;
                        clues.push((format!("time:hole {}", LETTER[*e]), clip((after.0 - before.1 - 0.6 * want) / want.max(120.0))));
                    }
                }
                if reading.contains(&0) {
                    let sure = beside().flat_map(|j| self.col(&cols[j], 0)).filter_map(|u| u.sure).map(odds).fold(None, |least: Option<f64>, x| Some(least.map_or(x, |l| l.min(x))));
                    if let Some(sure) = sure {
                        clues.push(("sure:s beside its hole".to_string(), sure - 1.5));
                    }
                }
                if i == 0 || i == n - 1 {
                    clues.push((format!("edge:{side}"), 1.0));
                }
            } else {
                for e in reading.iter().filter(|e| **e != 2) {
                    let sure = self.col(col, *e).iter().filter_map(|u| u.sure).fold(None, |least: Option<f64>, x| Some(least.map_or(x, |l| l.min(x))));
                    if let Some(sure) = sure {
                        clues.push((format!("sure:{}", LETTER[*e]), odds(sure) - 1.5));
                    }
                    if let (Some(time), Some(ms)) = (span(i, *e), ms[*e]) {
                        let x = ((time.1 - time.0).max(30.0) / (k.len() as f64 * ms)).ln();
                        clues.push((format!("time:long {}", LETTER[*e]), clip(x.max(0.0))));
                        clues.push((format!("time:short {}", LETTER[*e]), clip((-x).max(0.0))));
                    }
                }
                if rest.iter().all(|e| self.col(col, *e).is_empty()) {
                    let fillers = &tables().filler[self.lang as usize];
                    let own = self.raw(col, reading[0]).map(|(from, to)| said(&self.ears[reading[0]][from..to])).unwrap_or_default().to_lowercase();
                    if fillers.contains(key(first).to_lowercase().as_str()) || fillers.contains(own.trim_matches(['.', ',', '!', '?', '،', '؟', '۔'])) {
                        clues.push((format!("filler:{side}"), 1.0));
                    }
                    if (i.saturating_sub(3)..(i + 4).min(n)).any(|j| j != i && same_key(self.col(&cols[j], reading[0]), first)) {
                        clues.push((format!("repeat:{side}"), 1.0));
                    }
                }
                if k.len() <= 3 {
                    clues.push((format!("short:{side}"), 1.0));
                }
                let alike = rest.iter().map(|e| self.col(col, *e)).filter(|other| !other.is_empty()).map(|other| 1.0 - far(&k, &key_chars(other))).fold(None, |most: Option<f64>, x| Some(most.map_or(x, |m| m.max(x))));
                if let Some(alike) = alike {
                    clues.push((format!("alike:{}", if behind == "s" || behind == "ao" { behind.as_str() } else { "other" }), alike - 0.4));
                }
            }
            out.push(clues);
        }
        out
    }

    /// Section 9: what stands in the words of ear `e` in this column: numbers, dates, every "not", small words that carry
    /// the meaning, names.
    fn carries(&self, col: &Col, e: usize) -> Carried {
        let (t, mut out) = (tables(), Carried::new());
        let own = self.ears[e];
        for unit in self.col(col, e) {
            if let Some(fact) = &unit.fact {
                let year = fact.kind == "number" && fact.value.num().is_some_and(|v| v.fract() == 0.0 && (1900.0..=2100.0).contains(&v)) && !unit.words.iter().any(|w| THOUSAND.contains(&w.as_str()));
                let kind = if fact.kind == "date" || year { Hard::Date } else { Hard::Number };
                out.insert((kind, fact.value.py_str(), fact.unit.clone().unwrap_or_default()));
            }
            for word in &unit.words {
                let number = self.number_of(word).or_else(|| t.small_number.get(word.as_str()).copied());
                if let Some(number) = number.filter(|_| unit.fact.is_none()) {
                    out.insert((Hard::Number, num_str(number), String::new()));
                }
                if t.not.contains(word.as_str()) {
                    out.insert((Hard::Not, String::new(), String::new()));
                }
                if t.meaning[self.lang as usize].contains(word.as_str()) {
                    out.insert((Hard::Meaning, word.clone(), String::new()));
                }
            }
            for i in unit.raw.0..unit.raw.1.min(own.len()) {
                let word = own[i].text.trim_matches(['.', ',', '!', '?', ';', ':', '"', '\'', '(', ')', '[', ']', '،', '؟', '۔', '…', '-']);
                let k = letters(word);
                if k.is_empty() {
                    continue;
                }
                // In English also a word with a capital that is not the first of the line, not behind a full stop, and not "I".
                let capital = || {
                    let mut chars = word.chars();
                    let first = chars.next().is_some_and(|c| is_upper(c.encode_utf8(&mut [0; 4])));
                    let i_am = matches!(word.chars().next(), Some('i' | 'I')) && (chars.as_str().is_empty() || (chars.next().is_some_and(|c| c == '\'' || c == '’') && !chars.as_str().is_empty() && chars.all(|c| is_alnum(c) || c == '_')));
                    let behind_a_stop = i == 0 || own[i - 1].text.chars().next_back().is_some_and(|c| ".?!:…".contains(c));
                    first && !behind_a_stop && !i_am
                };
                if (t.names.contains(&k) && !t.not.contains(k.as_str())) || (self.lang == Lang::En && capital()) {
                    out.insert((Hard::Name, k, String::new()));
                }
            }
        }
        out
    }

    /// The kinds of what stands in one reading of a column and not in another.
    fn hard(&self, col: &Col, readings: &[Vec<usize>]) -> Vec<Hard> {
        let carried: Vec<Carried> = readings.iter().map(|reading| self.carries(col, reading[0])).collect();
        let kinds: BTreeSet<Hard> = carried.iter().flat_map(|a| carried.iter().flat_map(move |b| a.difference(b).map(|x| x.0))).collect();
        kinds.into_iter().collect()
    }
}

/// The words of an ear with one blank between them.
fn said(words: &[Word]) -> String {
    let mut out = String::new();
    for (i, word) in words.iter().enumerate() {
        if i > 0 {
            out.push(' ');
        }
        out.push_str(word.text);
    }
    out
}

/// A place of the vote: its clues, points and chances for each reading, and what is at stake.
struct Place {
    clues: Vec<Vec<(String, f64)>>,
    points: Vec<f64>,
    chance: Vec<f64>,
    hard: Vec<Hard>,
}

fn run<'a>(line: &Line<'a>, with_steps: bool) -> Steps {
    let ears = [line.ear(Ear::One), line.ear(Ear::Two), line.ear(Ear::Three)];
    let vote = Vote::new(line.lang, ears);
    let mut steps = Steps::default();
    if with_steps {
        for (e, words) in ears.iter().enumerate() {
            let left_out = if vote.of[e].is_empty() && !words.is_empty() { vote.units(words) } else { Vec::new() };
            let units = if vote.of[e].is_empty() { &left_out } else { &vote.of[e] };
            let shown = |u: &Unit| UnitStep { key: u.key.clone(), from: u.raw.0, to: u.raw.1, fact: u.fact.as_ref().map(|f| (f.kind.clone(), f.value.clone(), f.unit.clone())) };
            steps.units[e] = (!words.is_empty()).then(|| units.iter().map(shown).collect());
        }
    }
    // Section 2: no vote without ear 1, with ear 1 in the wrong letters, with ear 1 alone, or when ears 1 and 2 agree.
    if vote.of[0].is_empty() || wrong_script(&said(ears[0]), vote.tag()) {
        return steps;
    }
    let Some(up) = vote.line_up() else { return steps };
    if up.there.len() < 2 || (up.there.contains(&1) && !up.two_differ) {
        return steps;
    }
    let (t, cols, there, n) = (tables(), &up.cols, &up.there, up.cols.len());
    let lang = line.lang as usize;

    // Sections 7 to 9: the clues, points and chances of every place, and what is at stake there.
    let hindi_line = line.lang == Lang::Ur && there.contains(&2) && ears[2].iter().any(|w| has_hindi(w.text));
    let mut places: Vec<Option<Place>> = (0..n).map(|_| None).collect();
    let at: Vec<usize> = (0..n).filter(|i| up.readings[*i].len() > 1).collect();
    for i in &at {
        let clues = vote.clues(*i, &up, hindi_line);
        let points: Vec<f64> = clues.iter().map(|of| of.iter().filter_map(|(name, x)| t.weights.get(name.as_str()).map(|w| w[lang] * x)).fold(0.0, |sum, x| sum + x)).collect();
        let most = points.iter().copied().fold(f64::NEG_INFINITY, f64::max);
        let e: Vec<f64> = points.iter().map(|x| (x - most).exp()).collect();
        let all = e.iter().fold(0.0, |sum, x| sum + x);
        places[*i] = Some(Place { chance: e.iter().map(|x| x / all).collect(), hard: vote.hard(&cols[*i], &up.readings[*i]), clues, points });
    }

    // Section 8: places side by side are one stretch and are taken from one ear. A column that is no place: ear 1.
    let (mut pick, mut doubt) = (vec![0usize; n], vec![false; n]);
    let behind = |c: usize, e: usize| up.readings[c].iter().position(|reading| reading.contains(&e));
    let mut i = 0;
    while i < at.len() {
        let mut j = i + 1;
        while j < at.len() && at[j] == at[j - 1] + 1 {
            j += 1;
        }
        let stretch = &at[i..j];
        i = j;
        let mut top: Option<(usize, f64)> = None;
        for e in there.iter().copied().filter(|e| stretch.iter().all(|c| behind(*c, *e).is_some())) {
            let sum = stretch.iter().fold(0.0, |sum, c| sum + places[*c].as_ref().zip(behind(*c, e)).map_or(0.0, |(place, k)| place.points[k]));
            if top.is_none_or(|(_, best)| sum > best) {
                top = Some((e, sum));
            }
        }
        for c in stretch {
            let (Some(place), Some(k)) = (&places[*c], behind(*c, top.map_or(0, |t| t.0))) else { continue };
            pick[*c] = up.readings[*c][k][0];
            doubt[*c] = place.chance[k] < HALF || (!place.hard.is_empty() && place.chance[k] < LIMIT);
        }
    }
    let reading_of = |ears: &[usize], col: &Col| {
        let (from, to) = ears.first().and_then(|e| vote.raw(col, *e)).unwrap_or((0, 0));
        Reading { ears: ears.iter().map(|e| EARS[*e]).collect(), from, to }
    };
    if with_steps {
        steps.voted = Some((there.iter().map(|e| EARS[*e]).collect(), cols.iter().map(|col| [0, 1, 2].map(|e| vote.raw(col, e))).collect()));
        for c in &at {
            let Some(place) = &places[*c] else { continue };
            let readings = up.readings[*c].iter().enumerate().map(|(k, ears)| ReadingStep { reading: reading_of(ears, &cols[*c]), clues: place.clues[k].clone(), points: place.points[k], chance: place.chance[k] }).collect();
            steps.places.push(PlaceStep { column: *c, readings, hard: place.hard.clone(), pick: EARS[pick[*c]], not_sure: doubt[*c] });
        }
    }

    // Section 10: today's line is laid on the columns, cell by cell.
    let own = ears[0];
    let mut column_of: Vec<Option<usize>> = vec![None; own.len()];
    for (i, col) in cols.iter().enumerate() {
        if let Some((from, to)) = vote.raw(col, 0) {
            (from..to.min(own.len())).for_each(|r| column_of[r] = Some(i));
        }
    }
    // A change that reaches beyond the line ends with the line; one that ends before it begins takes no word away.
    let mut changed: Vec<(usize, usize, &str)> = line.changed.iter().map(|c| (c.from.min(own.len()), c.to.min(own.len()).max(c.from.min(own.len())), c.words)).collect();
    changed.sort();
    // Today's words, the column of each (none for a changed word), and the changed places with the columns they stood in.
    let (mut today, mut lc, mut j): (Vec<&str>, Vec<Option<usize>>, usize) = (Vec::new(), Vec::new(), 0);
    let mut blocks: Vec<(usize, usize, BTreeSet<usize>)> = Vec::new();
    // Today's line is split at white space: a word of ear 1 that is empty is no word of it, and one with a blank inside
    // is two (the caller hands in clean words; if not, the marks still stand on the right words).
    let stands = |r: usize, today: &mut Vec<&'a str>, lc: &mut Vec<Option<usize>>| {
        for word in own[r].text.split(is_space).filter(|w| !w.is_empty()) {
            today.push(word);
            lc.push(column_of[r]);
        }
    };
    for (from, to, words) in changed {
        (j..from).for_each(|r| stands(r, &mut today, &mut lc));
        let words: Vec<&str> = words.split(is_space).filter(|w| !w.is_empty()).collect();
        blocks.push((today.len(), today.len() + words.len(), (from..to).filter_map(|r| column_of[r]).collect()));
        lc.extend(words.iter().map(|_| None));
        today.extend(words);
        // Never back: no word of ear 1 stands in today's line twice, also when two changes overlap.
        j = j.max(to);
    }
    (j..own.len()).for_each(|r| stands(r, &mut today, &mut lc));
    let bare = |text: &str| {
        let words: Vec<Word> = text.split(is_space).filter(|w| !w.is_empty()).map(|text| Word { text, start_ms: None, end_ms: None, sure: None }).collect();
        vote.units(&words)
    };
    // A cell: words from..to of today's line, its columns, and whether it gets a mark.
    type Cells = Vec<(usize, usize, Vec<usize>, bool)>;
    let (mut cells, mut used): (Cells, Vec<bool>) = (Vec::new(), vec![false; today.len()]);
    for (mut x, mut y, stood) in blocks {
        while x > 0 && lc[x - 1].is_some_and(|c| stood.contains(&c)) {
            x -= 1;
        }
        while y < today.len() && lc[y].is_some_and(|c| stood.contains(&c)) {
            y += 1;
        }
        let lo = lc[..x].iter().flatten().max().map_or(0, |c| c + 1);
        let hi = lc[y..].iter().flatten().min().copied().unwrap_or(n);
        let columns: Vec<usize> = (lo..hi).filter(|c| stood.contains(c) || vote.col(&cols[*c], 0).is_empty()).collect();
        used[x..y].iter_mut().for_each(|u| *u = true);
        let differs = || {
            let would: Vec<String> = columns.iter().filter_map(|c| vote.raw(&cols[*c], pick[*c]).map(|(from, to)| said(&ears[pick[*c]][from..to]))).filter(|words| !words.is_empty()).collect();
            !vote.eq(&bare(&today[x..y].join(" ")), &bare(&would.join(" ")))
        };
        let mark = !columns.is_empty() && (columns.iter().any(|c| doubt[*c]) || differs());
        cells.push((x, y, columns, mark));
    }
    let mut x = 0;
    while x < today.len() {
        let mut y = x + 1;
        if !used[x] {
            while y < today.len() && !used[y] && lc[y].is_some() && lc[y] == lc[x] {
                y += 1;
            }
            cells.push((x, y, lc[x].into_iter().collect(), lc[x].is_some_and(|c| pick[c] != 0 || doubt[c])));
        }
        x = y;
    }
    cells.sort_by_key(|cell| (cell.0, cell.1));
    let full: Vec<&(usize, usize, Vec<usize>, bool)> = cells.iter().filter(|cell| !cell.2.is_empty() && cell.0 < cell.1).collect();
    let mut inside = vec![false; n];
    cells.iter().flat_map(|cell| &cell.2).for_each(|c| inside[*c] = true);
    let mut new: Vec<(usize, usize, Vec<usize>)> = cells.iter().filter(|cell| cell.3 && cell.0 < cell.1).map(|cell| (cell.0, cell.1, cell.2.clone())).collect();
    // A hole: the mark goes on the last word of the last cell before it, else on the whole first cell behind it.
    let emptied = cells.iter().filter(|cell| cell.3 && cell.0 == cell.1).filter_map(|cell| cell.2.first().copied());
    let holes: Vec<usize> = emptied.chain((0..n).filter(|c| !inside[*c] && (pick[*c] != 0 || doubt[*c]))).collect();
    for hole in holes {
        let before = full.iter().rev().find(|cell| cell.2.iter().all(|c| *c < hole));
        let after = full.iter().find(|cell| cell.2.iter().all(|c| *c > hole));
        if let Some(cell) = before {
            new.push((cell.1 - 1, cell.1, cell.2.iter().copied().chain([hole]).collect()));
        } else if let Some(cell) = after {
            new.push((cell.0, cell.1, [hole].into_iter().chain(cell.2.iter().copied()).collect()));
        } else if !today.is_empty() {
            new.push((0, 1, vec![hole]));
        }
    }
    // A new mark that touches a word of a mark of today is dropped. New marks that overlap or stand side by side are one.
    new.sort_by_key(|mark| (mark.0, mark.1));
    let mut joined: Vec<(usize, usize, Vec<usize>)> = Vec::new();
    for (x, y, columns) in new {
        // (A mark of today that ends before it begins holds no word.)
        if line.marked.iter().any(|(from, to)| from < to && *from < y && x < *to) {
            continue;
        }
        match joined.last_mut() {
            Some(last) if x <= last.1 => {
                last.1 = last.1.max(y);
                last.2.extend(columns);
            }
            _ => joined.push((x, y, columns)),
        }
    }

    // Section 11: what a tap shows.
    for (x, y, columns) in joined {
        let (Some(lo), Some(hi)) = (columns.iter().min().copied(), columns.iter().max().map(|c| c + 1)) else { continue };
        let mut all = Col::default();
        let begin = |e: usize, c: usize| if c < n { cols[c].at[e].0 } else { vote.of[e].len() };
        there.iter().for_each(|e| all.at[*e] = (begin(*e, lo), begin(*e, hi)));
        let mut groups = vote.readings(&all, there);
        if let [only] = groups.as_slice() {
            // All ears wrote the same letters: each way of cutting them into words is one reading. An ear behind the first
            // one whose words here hold a Hindi letter makes none: it is hidden, its words are never shown.
            let mut ways: Vec<(Vec<&str>, Vec<usize>)> = Vec::new();
            for e in only {
                if *e != only[0] && vote.col(&all, *e).iter().any(|u| u.hindi) {
                    continue;
                }
                let words: Vec<&str> = vote.col(&all, *e).iter().flat_map(|u| u.words.iter().map(String::as_str)).collect();
                match ways.iter_mut().find(|way| way.0 == words) {
                    Some(way) => way.1.push(*e),
                    None => ways.push((words, vec![*e])),
                }
            }
            groups = ways.into_iter().map(|way| way.1).collect();
        }
        let hidden = there.iter().filter(|e| !groups.iter().any(|g| g.contains(e))).map(|e| EARS[*e]).collect();
        let inside = || (lo..hi).filter_map(|c| places[c].as_ref().map(|place| (c, place)));
        let chance = inside().filter_map(|(c, place)| behind(c, 0).map(|k| place.chance[k])).fold(None, |least: Option<f64>, x| Some(least.map_or(x, |l| l.min(x))));
        let hard: BTreeSet<Hard> = inside().flat_map(|(_, place)| place.hard.iter().copied()).collect();
        steps.marks.push(Mark { on: (x, y), columns: (lo, hi), readings: groups.iter().map(|g| reading_of(g, &all)).collect(), hidden, hard: hard.into_iter().collect(), chance });
    }
    steps
}

#[cfg(test)]
mod tests {
    use super::*;

    /// How many words the reference's patterns say: English up to 6 letters out of u m h e r a o, Urdu and Arabic up to 7
    /// out of ا م ه ں و.
    const PATTERN_COUNTS: [usize; 3] = [177, 69, 69];

    /// Every word of up to `longest` letters that the patterns say, counted.
    fn count(patterns: &[Sound], letters: &[char], longest: usize) -> usize {
        let mut words: Vec<Vec<char>> = vec![Vec::new()];
        let mut said = 0;
        for _ in 0..longest {
            words = words.iter().flat_map(|w| letters.iter().map(move |c| w.iter().copied().chain([*c]).collect())).collect();
            said += words.iter().filter(|w| says(patterns, w)).count();
        }
        said
    }

    /// The patterns written by hand say exactly the words that the reference's patterns say: all words of up to 6 or 7
    /// letters out of the letters of the patterns were counted there.
    #[test]
    fn the_sounds_of_thinking_are_those_of_the_reference() {
        assert_eq!(count(&SOUNDS_EN, &['u', 'm', 'h', 'e', 'r', 'a', 'o'], 6), PATTERN_COUNTS[0]);
        assert_eq!(count(&SOUNDS_UR, &['ا', 'م', 'ه', 'ں', 'و'], 7), PATTERN_COUNTS[1]);
        assert_eq!(count(&SOUNDS_AR, &['ا', 'م', 'ه', 'ں', 'و'], 7), PATTERN_COUNTS[2]);
        for (word, lang, sound) in [("um", Lang::En, true), ("Mm-hmm.", Lang::En, true), ("uh-m", Lang::En, true), ("m", Lang::En, false), ("hum", Lang::En, false), ("ہمم", Lang::Ur, true), ("اااا", Lang::Ar, true), ("اااا", Lang::Ur, false), ("no", Lang::En, false)] {
            assert_eq!(is_sound(word, lang), sound, "{word}");
        }
    }

    #[test]
    fn the_names_are_those_of_the_product() {
        assert_eq!(tables().names.len(), 1963);
    }

    #[test]
    fn letters_keep_what_fold_makes_one() {
        assert_eq!(letters("Café’s"), "café's");
        assert_eq!(letters("کہا"), "كها");
        assert_ne!(letters("کہا"), letters("کھا"));
        assert_eq!(letters("١٢٣"), "123");
        assert_eq!(letters("ۓ"), "يے");
    }

    #[test]
    fn far_counts_letters() {
        let c = |s: &str| s.chars().collect::<Vec<char>>();
        assert_eq!(far(&c("kitten"), &c("sitting")), 3.0 / 7.0);
        assert_eq!(far(&c(""), &c("abc")), 1.0);
        assert_eq!(far(&c(""), &c("")), 0.0);
        assert_eq!(far(&c("same"), &c("same")), 0.0);
    }

    /// Two keys without a letter in common are as far apart as can be, exactly 1: what the line-up takes for granted when
    /// the letters of two units have no bit in common ([`Unit::mask`]). 20,000 pairs of invented keys in four writings.
    #[test]
    fn keys_without_a_common_letter_are_1_apart() {
        let letters: Vec<char> = "abcdefghij0123456789بتدرسکلمنہاویकखगनमरसह".chars().collect();
        let mask = |key: &[char]| key.iter().fold(0u64, |all, c| all | 1 << (*c as u32 % 64));
        let (mut dice, mut apart) = (Dice(5), 0);
        for round in 0..20_000 {
            // Each key from a piece of the letters, so that many pairs have nothing in common.
            let key = |dice: &mut Dice| -> Vec<char> {
                let from = dice.below(letters.len() - 6);
                (0..dice.below(9)).map(|_| letters[from + dice.below(6)]).collect()
            };
            let (a, b) = (key(&mut dice), key(&mut dice));
            if mask(&a) & mask(&b) == 0 && mask(&a) | mask(&b) != 0 {
                assert_eq!(far(&a, &b).to_bits(), 1.0f64.to_bits(), "round {round}: {a:?} and {b:?}");
                apart += 1;
            }
        }
        assert!(apart > 5_000, "{apart} pairs without a common letter");
    }

    /// Section 4, point 5 as it was written first.
    fn consonants_plain(word: &str) -> Vec<String> {
        if word.chars().any(|c| c.is_ascii_lowercase()) {
            let mut spelled = word.to_string();
            for (from, to) in CONSONANT_SPELLING {
                spelled = spelled.replace(from, to);
            }
            let kept: String = spelled.chars().filter(|c| c.is_ascii_lowercase() && !"aeiouyw".contains(*c)).collect();
            return ["", "f"].iter().map(|v| once(&kept.replace('v', v))).collect();
        }
        let t = tables();
        vec![once(&word.chars().filter_map(|c| t.consonant_letters.get(&c).copied()).collect::<String>())]
    }

    /// The consonants are found faster now, and they are the same: every letter of the table, the invented words of the
    /// tests whole and glued together, and 20,000 rows of letters at random.
    #[test]
    fn the_short_cuts_for_consonants_change_nothing() {
        for (letter, _) in CONSONANT_LETTERS {
            assert_eq!(consonants(&letter.to_string()), consonants_plain(&letter.to_string()), "{letter}");
        }
        let words: Vec<&str> = TALK.iter().chain(&IN_LATIN).flatten().copied().collect();
        let mut dice = Dice(3);
        for round in 0..20_000 {
            let word: String = if round % 2 == 0 {
                (0..1 + dice.below(3)).map(|_| words[dice.below(words.len())]).collect()
            } else {
                let letters: Vec<char> = "acdeghiknopqstuvxyzCK15 'بپتثجچحخدذرزسشصضطظعغفقكکگلمنںهھہویےअक".chars().collect();
                (0..dice.below(12)).map(|_| letters[dice.below(letters.len())]).collect()
            };
            assert_eq!(consonants(&word), consonants_plain(&word), "round {round}: {word:?}");
        }
    }

    /// A small generator of numbers, the same on every run.
    struct Dice(u64);

    impl Dice {
        fn below(&mut self, n: usize) -> usize {
            self.0 = self.0.wrapping_mul(6364136223846793005).wrapping_add(1442695040888963407);
            ((self.0 >> 33) as usize) % n
        }
    }

    /// 4.1 as it was written first: the whole table of sounds, every change asked from [`change`].
    fn unlike_plain(a: &[char], b: &[char]) -> f64 {
        if a.is_empty() || b.is_empty() {
            return 1.0;
        }
        let (n, m) = (a.len(), b.len());
        let mut cost = vec![0.0f64; (n + 1) * (m + 1)];
        for i in 0..=n {
            for j in 0..=m {
                if i == 0 && j == 0 {
                    continue;
                }
                let mut best = f64::INFINITY;
                if i > 0 {
                    best = best.min(cost[(i - 1) * (m + 1) + j] + leave(a[i - 1]));
                }
                if j > 0 {
                    best = best.min(cost[i * (m + 1) + j - 1] + leave(b[j - 1]));
                }
                if i > 0 && j > 0 {
                    best = best.min(cost[(i - 1) * (m + 1) + j - 1] + change(a[i - 1], b[j - 1], i == n && j == m));
                }
                cost[i * (m + 1) + j] = best;
            }
        }
        let counted = |x: &[char]| x.iter().filter(|c| !"aiu'H".contains(**c)).count();
        (cost[n * (m + 1) + m] / counted(a).max(counted(b)).max(1) as f64).min(1.0)
    }

    /// Sounds are compared as the rule says, to the last bit, and what is called far apart without comparing is more
    /// unlike than 0.12: 60,000 pairs of rows of sounds, most of them one row with a few sounds changed.
    #[test]
    fn the_short_cuts_for_sounds_change_nothing() {
        let all: Vec<char> = "'ADHIRSTUWYabcdefghijklmnoprstuwxyz5क".chars().collect();
        let (mut dice, mut near, mut far_apart, mut not_called) = (Dice(31), 0, 0, 0);
        for round in 0..60_000 {
            let a: Vec<char> = (0..1 + dice.below(if round % 50 == 0 { 60 } else { 10 })).map(|_| all[dice.below(all.len())]).collect();
            let mut b = a.clone();
            for _ in 0..[0, 1, 1, 2, 3, 12][dice.below(6)] {
                let at = dice.below(b.len() + 1);
                match dice.below(3) {
                    0 if at < b.len() => b[at] = all[dice.below(all.len())],
                    1 if at < b.len() => drop(b.remove(at)),
                    _ => b.insert(at, all[dice.below(all.len())]),
                }
            }
            let (fast, plain) = (unlike(&a, &b), unlike_plain(&a, &b));
            assert_eq!(fast.to_bits(), plain.to_bits(), "round {round}: {a:?} and {b:?}");
            let called = Heard::of(a.clone()).far_apart(&Heard::of(b.clone()));
            assert!(!called || plain > 0.12, "round {round}: {a:?} and {b:?} are only {plain} unlike");
            assert_eq!(called, Heard::of(b.clone()).far_apart(&Heard::of(a.clone())), "round {round}: one way only");
            match (called, plain > 0.12) {
                (true, _) => far_apart += 1,
                (false, true) => not_called += 1,
                (false, false) => near += 1,
            }
        }
        // The test bites: both kinds of pairs are there in thousands.
        assert!(near > 5_000 && far_apart > 5_000, "{near} near, {far_apart} far apart, {not_called} unlike but not called so");
    }

    /// The sieve for sounds loses no run: whatever is not called far apart ([`Heard::far_apart`]) comes through it, for
    /// 300 times 60 rows of sounds, most of them one row with a few sounds changed, each held against each.
    #[test]
    fn the_sieve_for_sounds_loses_no_run() {
        let all: Vec<char> = "'ADHIRSTUWYabcdefghijklmnoprstuwxyz5क".chars().collect();
        let (mut dice, mut same, mut one_differs, mut more_differ, mut kept_out) = (Dice(53), 0, 0, 0, 0);
        for round in 0..300 {
            // Twelve rows of sounds, each five times with none to three sounds changed, added or left out.
            let mut rows: Vec<Vec<char>> = Vec::new();
            for _ in 0..12 {
                let row: Vec<char> = (0..1 + dice.below(if round % 5 == 0 { 40 } else { 14 })).map(|_| all[dice.below(all.len())]).collect();
                for _ in 0..5 {
                    let mut other = row.clone();
                    for _ in 0..dice.below(4) {
                        let at = dice.below(other.len() + 1);
                        match dice.below(3) {
                            0 if at < other.len() => other[at] = all[dice.below(all.len())],
                            1 if at < other.len() && other.len() > 1 => drop(other.remove(at)),
                            _ => other.insert(at, all[dice.below(all.len())]),
                        }
                    }
                    rows.push(other);
                }
            }
            let heard: Vec<Heard> = rows.into_iter().map(Heard::of).collect();
            // The look at each row as [`Vote::looks`] fills it in; every second one has a Hindi letter.
            let looks: Vec<Glance> = (0..heard.len()).map(|at| Glance {
                units: 1,
                key: at as u64,
                kinds: if dice.below(2) == 0 { HINDI } else { 0 },
                number: f64::NAN,
                small: f64::NAN,
                latin: [0; 2],
                arabic: 0,
                like: u32::MAX,
                middle: f64::NAN,
                heard: at as u32,
                firm: heard[at].firm.len() as u32,
                firm_kinds: mixed(heard[at].firm.iter().map(|kind| u32::from(*kind))),
                counted: heard[at].counted as u32,
            }).collect();
            let sieve = Sieve::new(&looks, &heard);
            for (run, sounds) in looks.iter().zip(&heard) {
                let mut through = vec![0u64; looks.len().div_ceil(64)];
                sieve.add(run, sounds, &looks, &mut through);
                for (j, (other, others)) in looks.iter().zip(&heard).enumerate() {
                    let came = through[j / 64] >> (j % 64) & 1 != 0;
                    // Two runs without a Hindi letter are not compared by their sounds.
                    if (run.kinds | other.kinds) & HINDI == 0 || sounds.far_apart(others) {
                        kept_out += usize::from(!came);
                        continue;
                    }
                    assert!(came, "round {round}: {:?} and {:?} are not far apart, but the sieve keeps the second one out", sounds.sounds, others.sounds);
                    match edits(&sounds.firm, &others.firm) {
                        0 => same += 1,
                        1 => one_differs += 1,
                        _ => more_differ += 1,
                    }
                }
            }
        }
        // The test bites: runs with the same firm sounds, with one that differs and with more, and the sieve keeps runs out.
        assert!(same > 10_000 && one_differs > 2_000 && more_differ > 200 && kept_out > 100_000, "{same} with the same firm sounds, {one_differs} with one other, {more_differ} with more, {kept_out} kept out");
    }

    /// Section 5 cell by cell over the whole table, as it was written first: no limit, no quick look, nothing kept.
    fn lay_plain(vote: &Vote, cols: &[Col], there: &[usize], ear: usize) -> Vec<Col> {
        let new = &vote.of[ear];
        let (n, m) = (cols.len(), new.len());
        let at = |e: usize, i: usize| if i < n { cols[i].at[e].0 } else { vote.of[e].len() };
        let run = |e: usize, i: usize, k: usize| &vote.of[e][at(e, i)..at(e, i + k)];
        let dist = |a: &[Unit], b: &[Unit]| {
            let d = vote.far(a, b, None, None);
            let time = |x: &[Unit]| middle(x[0].start, x[x.len() - 1].end);
            match (time(a), time(b)) {
                (Some(p), Some(q)) if (p - q).abs() > 900.0 => d + 0.5,
                _ => d,
            }
        };
        let mut table = vec![vec![(f64::INFINITY, 0u8); m + 1]; n + 1];
        table[0][0].0 = 0.0;
        for i in 0..=n {
            for j in 0..=m {
                let cost = table[i][j].0;
                if !cost.is_finite() {
                    continue;
                }
                let mut ways: Vec<(usize, usize, f64, u8)> = Vec::new();
                if i < n && j < m {
                    let (mut least, mut sum, mut ears) = (f64::INFINITY, 0.0, 0);
                    for e in there {
                        if !run(*e, i, 1).is_empty() {
                            let d = dist(run(*e, i, 1), &new[j..j + 1]);
                            (least, sum, ears) = (least.min(d), sum + d, ears + 1);
                        }
                    }
                    ways.push((1, 1, cost + least + 0.15 * (sum / ears as f64 - least), 1));
                    for k in [2, 3] {
                        if i + k <= n && there.iter().any(|e| run(*e, i, k).len() > 1 && vote.eq(run(*e, i, k), &new[j..j + 1])) {
                            ways.push((k, 1, cost, 2 * k as u8 - 2));
                        }
                        if j + k <= m && there.iter().any(|e| !run(*e, i, 1).is_empty() && vote.eq(run(*e, i, 1), &new[j..j + k])) {
                            ways.push((1, k, cost, 2 * k as u8 - 1));
                        }
                    }
                }
                if i < n {
                    let wrote = there.iter().filter(|e| !run(**e, i, 1).is_empty()).count();
                    ways.push((1, 0, cost + GAP * (0.4 + 0.6 * wrote as f64 / there.len() as f64), 6));
                }
                if j < m {
                    ways.push((0, 1, cost + GAP, 7));
                }
                for (columns, units, cost, step) in ways {
                    let cell = &mut table[i + columns][j + units];
                    if cost < cell.0 - 1e-9 {
                        *cell = (cost, step);
                    }
                }
            }
        }
        let (mut out, mut here) = (Vec::new(), (n, m));
        while here != (0, 0) {
            let (columns, units) = STEPS[table[here.0][here.1].1 as usize];
            let from = (here.0 - columns, here.1 - units);
            let mut col = Col::default();
            there.iter().for_each(|e| col.at[*e] = (at(*e, from.0), at(*e, here.0)));
            col.at[ear] = (from.1, here.1);
            out.push(col);
            here = from;
        }
        out.reverse();
        out
    }

    /// Invented words for the test below: the same talk in English, in Urdu letters, in Hindi letters and in Arabic, with
    /// numbers in digits and in words, words that say no, words in the other writing and laughing.
    const TALK: [[&str; 24]; 4] = [
        ["we", "sold", "seven", "boxes", "to", "the", "blue", "shop", "in", "town", "ha", "haha", "can", "can't", "not", "15", "fifteen", "fifty", "gonna", "going", "a", "b", "lorry", "gate"],
        ["ہم", "نے", "سات", "ڈبے", "شہر", "کی", "نیلی", "دکان", "کو", "بیچے", "ہا", "ہاہا", "سکتی", "نہیں", "نہ", "15", "پندرہ", "پچاس", "shop", "dukaan", "آ", "بل", "گاڑی", "دروازہ"],
        ["हम", "ने", "सात", "डिब्बे", "शहर", "की", "नीली", "दुकान", "को", "बेचे", "हा", "हाहा", "सकती", "नहीं", "न", "15", "पंद्रह", "पचास", "शॉप", "दूकान", "आ", "बिल", "गाड़ी", "दरवाज़ा"],
        ["بعنا", "سبعة", "صناديق", "للمحل", "الأزرق", "في", "المدينة", "يوم", "لا", "مو", "ها", "هاها", "تقدر", "ما", "لم", "15", "خمسة", "عشر", "shop", "madina", "و", "فاتورة", "الشاحنة", "البوابة"],
    ];

    /// The Urdu and the Arabic words of [`TALK`] as people write them in Latin letters: many have the consonants of the
    /// word they stand for, some do not.
    const IN_LATIN: [[&str; 24]; 2] = [
        ["hum", "ne", "saat", "dibbe", "shehr", "ki", "neeli", "dukaan", "ko", "beche", "ha", "haha", "sakti", "nahin", "na", "15", "pandrah", "pachaas", "shop", "dukan", "aa", "bill", "gaari", "darwaza"],
        ["bina", "sabaa", "sanadeeq", "lilmahal", "alazraq", "fi", "almadina", "yom", "la", "mu", "ha", "haha", "taqdar", "ma", "lam", "15", "khamsa", "ashar", "shop", "madina", "wa", "fatoora", "alshahina", "albawaba"],
    ];

    /// The way that the line-up finds, with its limit, its quick looks and what it keeps, is the way of the plain table:
    /// 6,000 pairs of invented lines in three languages, alike, half alike and not alike at all, with and without times,
    /// in Urdu with ears in Hindi letters, and in Urdu and Arabic with words in Latin letters, whole and cut in two.
    #[test]
    fn the_short_cuts_of_the_line_up_change_nothing() {
        let mut dice = Dice(7);
        let (mut joined, mut hindi, mut crossed, mut crossed_joined, mut looked) = (0, 0, 0, 0, 0);
        // One word as an ear writes it: in Urdu and Arabic talk one word in five in Latin letters, and one in three of
        // these cut into two words.
        let said = |dice: &mut Dice, letters: usize, word: usize, out: &mut Vec<&'static str>| {
            let latin = [None, Some(0), None, Some(1)][letters].filter(|_| dice.below(5) == 0);
            match latin.map(|row| IN_LATIN[row][word]) {
                Some(twin) if twin.len() >= 4 && dice.below(3) == 0 => out.extend([&twin[..twin.len() / 2], &twin[twin.len() / 2..]]),
                Some(twin) => out.push(twin),
                None => out.push(TALK[letters][word]),
            }
        };
        for round in 0..6000 {
            let (lang, own) = [(Lang::En, 0), (Lang::Ur, 1), (Lang::Ar, 3)][round % 3];
            // Each ear writes in its own letters: in Urdu one ear in three writes Hindi letters.
            let letters = |dice: &mut Dice| if lang == Lang::Ur && dice.below(3) == 0 { 2 } else { own };
            let of = [own, letters(&mut dice), letters(&mut dice)];
            let length = 1 + dice.below(if round % 10 == 0 { 60 } else { 14 });
            let first: Vec<usize> = (0..length).map(|_| dice.below(24)).collect();
            let unlike = [0, 1, 3, 9][dice.below(4)];
            let heard = |dice: &mut Dice, letters: usize| -> Vec<&'static str> {
                let mut out = Vec::new();
                for word in &first {
                    match dice.below(10) {
                        x if x < unlike && x % 3 == 0 => {}
                        x if x < unlike && x % 3 == 1 => {
                            let other = dice.below(24);
                            said(dice, letters, other, &mut out);
                        }
                        x if x < unlike => {
                            let other = dice.below(24);
                            said(dice, letters, *word, &mut out);
                            said(dice, letters, other, &mut out);
                        }
                        _ => said(dice, letters, *word, &mut out),
                    }
                }
                out
            };
            let (second, third) = (heard(&mut dice, of[1]), heard(&mut dice, of[2]));
            let mut own_words = Vec::new();
            first.iter().for_each(|word| said(&mut dice, own, *word, &mut own_words));
            let first = own_words;
            let timed = round % 2 == 0;
            let words = |texts: &[&'static str]| -> Vec<Word<'static>> {
                texts.iter().enumerate().map(|(i, text)| Word { text, start_ms: timed.then_some(i as i64 * 300), end_ms: timed.then_some(i as i64 * 300 + 200), sure: None }).collect()
            };
            let (a, b, c) = (words(&first), words(&second), words(&third));
            let vote = Vote::new(lang, [&a, &b, &c]);
            if vote.of.iter().any(Vec::is_empty) {
                continue;
            }
            hindi += usize::from(vote.of.iter().flatten().any(|u| u.hindi));
            let mut cols: Vec<Col> = (0..vote.of[0].len()).map(|u| Col { at: [(u, u + 1), (0, 0), (0, 0)] }).collect();
            for (there, ear) in [(vec![0], 1), (vec![0, 1], 2)] {
                let plain = lay_plain(&vote, &cols, &there, ear);
                assert_eq!(vote.lay(&cols, &there, ear).as_ref(), Some(&plain), "round {round}, ear {ear}");
                joined += plain.iter().filter(|col| col.at.iter().any(|at| at.1 - at.0 > 1)).count();
                // A Latin word beside the same consonants in Arabic letters: how often the way has such a column.
                let across = |x: &[Unit], y: &[Unit]| !x.is_empty() && !y.is_empty() && (vote.across(x, y) || vote.across(y, x));
                for col in &plain {
                    let pairs = there.iter().filter(|e| across(vote.col(col, **e), vote.col(col, ear)));
                    let (some, long) = pairs.fold((0, 0), |(some, long), e| (some + 1, long + usize::from(vote.col(col, *e).len().max(vote.col(col, ear).len()) > 1)));
                    (crossed, crossed_joined) = (crossed + usize::from(some > 0), crossed_joined + usize::from(long > 0));
                }
                // The quick look says "the same consonants" where they are the same and nowhere else: any two runs of the two ears.
                for _ in 0..12 {
                    let piece = |dice: &mut Dice, e: usize| {
                        let from = dice.below(vote.of[e].len());
                        &vote.of[e][from..(from + 1 + dice.below(3)).min(vote.of[e].len())]
                    };
                    let (x, y) = (piece(&mut dice, there[0]), piece(&mut dice, ear));
                    let seen = Vote::can_cross(&vote.glance(x, true), &vote.glance(y, true));
                    assert_eq!(seen, across(x, y), "round {round}: the quick look at the consonants of two runs is wrong");
                    looked += usize::from(seen);
                }
                cols = plain;
            }
        }
        // The test bites: lines with Hindi letters are there, columns in which an ear has more than one unit, and columns
        // with a Latin word beside its word in Arabic letters, also cut in two.
        assert!(hindi > 500 && joined > 500, "{hindi} lines with Hindi letters, {joined} columns with joined units");
        assert!(crossed > 300 && crossed_joined > 30 && looked > 30, "{crossed} columns with the same consonants in two writings, {crossed_joined} of them joined, {looked} seen by the quick look");
    }
}
