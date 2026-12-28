//! Names in a caption line: the people, companies, places and products of this call. A name is
//! found by its sounds (Khalid, Khaled and خالد all give x-l-d) and its vowels, written the way the list writes it (only
//! on the screen), and compared between the two ears. The list never decides what was said; it only knows how a name is
//! written.
//!
//! - `same`: the same name, perhaps in another spelling. The window may write it the way the list writes it.
//! - `near`: a sound is different (Hamad / Hamdan) or a vowel (Khulood / Khalid), or the name fits two names of the list.
//!   Never changed quietly.
//!
//! Nobody's name is ever written over with the name of another person, whether that person is on the list or not:
//! - The vowels after each consonant are compared one by one. i, y and ee are one vowel, and so are o, u, oo and ou. An e
//!   is weak before the last consonant: Ahmed is Ahmad, Khaled is Khalid.
//! - The second vowel of a word of three consonants tells names apart (Hamad, Hamid, Humaid), so there an e stands for i
//!   only, and a vowel is not left out. Only a helping a may come and go: Fahd, Fahad.
//! - A vowel at the end counts (Karim is not Karima), and so does the only vowel of a name (Ross, Russ).
//! - Arabic letters write the long vowels only: خالد fits Khalid, خلود does not.
//! - What no rule can tell stands in `data/names.json`: names that sound alike and are different people (Salem, Saleem),
//!   and one name whose spellings are far apart (Usman, Othman). It is asked first, word by word. A name that may be two
//!   (Salim) is near to both, unless the list writes it in Arabic letters too.
//! - Ordinary words that sound like a name (valid, کریں) stand there as well.
//!
//! The sounds, the letters and the order of the hits are those of the Python reference:
//! - Python never raises in `names.py` for text input: `p[0]` comes after `not n or`, `max(forms)` after `forms and`,
//!   and a word that folds to nothing (a lone "ء") simply has no sounds. Nothing here panics either.
//! - A sound is one of the table strings; two sounds share a letter (`set(x) & set(y)`) when their letter masks meet.
//!   Equality of sounds stays string equality ("vw" is not "wv").
//! - `_bare` depends on the language only through `fold` (Urdu keeps آ), so every form keeps two bare forms.
//! - A first or last name alone keeps the alphabet flag of its whole form, as in Python's `self.forms` tuples; `write`
//!   reads the alphabet of the chosen spelling itself (`arabic_letters(best)`). Python's fourth tuple field ("whole
//!   name?") is never read, so it is not kept.
//! - `lru_cache` only saves time: `sounds` and `_bare` are pure.

use std::cell::OnceCell;
use std::cmp::Ordering;
use std::collections::{HashMap, HashSet};
use std::ops::Range;
use std::sync::OnceLock;

use serde_json::Value as J;
use unicode_normalization::char::decompose_canonical;

use crate::data::strings;
use crate::difflib::SequenceMatcher;
use crate::key_facts::{Doubt, Fact, language};
use crate::text::{Token, arabic_letters, fold, is_decimal, is_space, is_word_letter, slice, tokens, tokens_of};
use crate::urdu_names;
use crate::value::{Value, py_round};

/// One name of the list, as the person's page gives it.
#[derive(Clone, Debug, PartialEq)]
pub struct NameIn {
    pub id: String,
    /// person, company, place, product. People are also called by one of their names, and with another vowel a person is
    /// somebody else; a company is not.
    pub kind: Option<String>,
    /// The written forms; the first in each alphabet is the right spelling.
    pub forms: Vec<String>,
}

/// A name found in a line (`names.Found`). Positions count characters.
#[derive(Clone, Debug, PartialEq)]
pub struct Found {
    /// More than one: two names of the list are equally close, so nobody may choose quietly.
    pub ids: Vec<String>,
    pub text: String,
    pub start: usize,
    pub end: usize,
    /// "same" or "near".
    pub how: &'static str,
}

/// A line with its names written the way the list writes them, and what moved (`NameList::write_with_map`).
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct Written {
    pub text: String,
    /// The names that are written differently now, in the order of the line. They never overlap.
    pub changes: Vec<Change>,
}

/// One name that is written differently: where it stood in the old text and where it stands in the new one. Positions
/// count characters; the second one is the first character after the name.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Change {
    pub from: (usize, usize),
    pub to: (usize, usize),
}

impl Written {
    /// Where a range of the old text stands in the new text, such as the words of a fact that get a red line. A range
    /// that touches a changed name covers the whole new name; after a change it moves by the difference in length.
    pub fn place(&self, start: usize, end: usize) -> (usize, usize) {
        (self.moved(start).0, self.moved(end.max(start)).1)
    }

    /// Writes `word` where the old text has something else from `start` to `end`, unless a name was written there.
    pub(crate) fn put(&mut self, (start, end): (usize, usize), word: &str) {
        if self.changes.iter().any(|c| c.from.0 < end && c.from.1 > start) {
            return;
        }
        let (from, to) = self.place(start, end);
        let chars: Vec<char> = self.text.chars().collect();
        let new_end = from + word.chars().count();
        self.text = chars[..from].iter().chain(word.chars().collect::<Vec<_>>().iter()).chain(&chars[to..]).collect();
        let at = self.changes.partition_point(|c| c.from.0 < start);
        for c in &mut self.changes[at..] {
            c.to = (c.to.0 + new_end - to, c.to.1 + new_end - to);
        }
        self.changes.insert(at, Change { from: (start, end), to: (from, new_end) });
    }

    /// One position of the old text in the new one. Inside a changed name: both ends of the new name.
    fn moved(&self, at: usize) -> (usize, usize) {
        match self.changes.iter().rev().find(|c| c.from.0 < at || c.from == (at, at)) {
            None => (at, at),
            Some(c) if at < c.from.1 => c.to,
            Some(c) => {
                let at = (at - c.from.1).saturating_add(c.to.1);
                (at, at)
            }
        }
    }
}

// ---------------------------------------------------------------- sounds

/// `_LATIN2`: two letters that make one sound.
fn latin2(one: char, two: char) -> Option<&'static str> {
    Some(match (one, two) {
        ('k', 'h') => "x",
        ('g', 'h') => "gq",
        ('s', 'h') => "S",
        ('c', 'h') => "CS",
        ('t', 'h') => "ts",
        ('d', 'h') => "dz",
        ('p', 'h') => "f",
        ('c', 'k') => "k",
        ('e', 'e') | ('o', 'o') | ('o', 'u') | ('a', 'a') | ('a', 'i') => "",
        _ => return None,
    })
}

/// `_LATIN1.get(one, "")`.
fn latin1(c: char) -> &'static str {
    match c {
        'b' => "b",
        'c' => "ks",
        'd' => "d",
        'f' => "f",
        'g' => "gjq",
        'h' => "h",
        'j' => "j",
        'k' => "k",
        'l' => "l",
        'm' => "m",
        'n' => "n",
        'p' => "p",
        'q' => "qk",
        'r' => "r",
        's' => "s",
        't' => "t",
        'v' => "vw",
        'w' => "wv",
        'x' => "ks",
        'y' => "y",
        'z' => "z",
        _ => "",
    }
}

/// `_ARABIC.get(one, "")`, on folded letters.
fn arabic1(c: char) -> &'static str {
    match c {
        '\u{0628}' => "bp",  // ب
        '\u{067e}' => "p",   // پ
        '\u{062a}' => "t",   // ت
        '\u{0679}' => "t",   // ٹ
        '\u{062b}' => "ts",  // ث
        '\u{062c}' => "jg",  // ج
        '\u{0686}' => "CS",  // چ
        '\u{062d}' => "h",   // ح
        '\u{062e}' => "x",   // خ
        '\u{062f}' => "d",   // د
        '\u{0688}' => "d",   // ڈ
        '\u{0630}' => "dz",  // ذ
        '\u{0631}' => "r",   // ر
        '\u{0691}' => "rd",  // ڑ
        '\u{0632}' => "z",   // ز
        '\u{0698}' => "zj",  // ژ
        '\u{0633}' => "s",   // س
        '\u{0634}' => "S",   // ش
        '\u{0635}' => "s",   // ص
        '\u{0636}' => "dz",  // ض
        '\u{0637}' => "t",   // ط
        '\u{0638}' => "dz",  // ظ
        '\u{063a}' => "gq",  // غ
        '\u{0641}' => "fv",  // ف
        '\u{06a4}' => "vf",  // ڤ
        '\u{0642}' => "qkg", // ق
        '\u{0643}' => "kg",  // ك
        '\u{06af}' => "g",   // گ
        '\u{0644}' => "l",   // ل
        '\u{0645}' => "m",   // م
        '\u{0646}' => "n",   // ن
        '\u{0647}' => "h",   // ه
        _ => "",
    }
}

/// `_WEAK`: vowels, and the letters Arabic writes them with.
fn weak(c: char) -> bool {
    matches!(
        c,
        'a' | 'e'
            | 'i'
            | 'o'
            | 'u'
            | '\u{0621}' // ء
            | '\u{0622}' // آ
            | '\u{0623}' // أ
            | '\u{0624}' // ؤ
            | '\u{0625}' // إ
            | '\u{0626}' // ئ
            | '\u{0627}' // ا
            | '\u{0639}' // ع
            | '\u{0648}' // و
            | '\u{064a}' // ي
            | '\u{06cc}' // ی
    )
}

/// `_SMALL`: words that are never a first or last name alone. Abdul is half a name: Abdul Qadir is not Abdul Rahman.
const SMALL: [&str; 13] = ["al", "el", "bin", "ibn", "abu", "بن", "ابو", "أبو", "abd", "abdul", "abdel", "abdal", "عبد"];

/// Characters outside ASCII that have no case: Arabic letters, marks and presentation forms, general punctuation, the
/// no-break space. Python's `lower()` leaves every one of them as it is (checked for each one, Unicode 17).
fn uncased(c: char) -> bool {
    matches!(c,
        '\u{0600}'..='\u{06ff}' | '\u{0750}'..='\u{077f}' | '\u{08a0}'..='\u{08ff}' | '\u{fb50}'..='\u{fdff}'
        | '\u{fe70}'..='\u{feff}' | '\u{2000}'..='\u{206f}' | '\u{00a0}')
}

/// Python's `str.lower()`, character by character when nothing but ASCII letters can change.
fn lower_chars(s: &str, mut push: impl FnMut(char)) {
    if s.chars().all(|c| c.is_ascii() || uncased(c)) {
        s.chars().for_each(|c| push(c.to_ascii_lowercase()));
    } else {
        s.to_lowercase().chars().for_each(push);
    }
}

/// Python's `str.lower()`.
fn lower(s: &str) -> String {
    let mut out = String::with_capacity(s.len());
    lower_chars(s, |c| out.push(c));
    out
}

fn is_word(word: &[char], s: &str) -> bool {
    word.iter().copied().eq(s.chars())
}

/// `^(al|el)(?=[^aeiou]{1,2}[a-z]{3,})` on a Latin word.
fn drops_al(w: &[char]) -> bool {
    if w.len() < 2 || !matches!(w[0], 'a' | 'e') || w[1] != 'l' {
        return false;
    }
    let not_vowel = |k: usize| w.get(k).is_some_and(|&c| !matches!(c, 'a' | 'e' | 'i' | 'o' | 'u'));
    let three_az = |from: usize| (from..from + 3).all(|k| w.get(k).is_some_and(char::is_ascii_lowercase));
    (not_vowel(2) && not_vowel(3) && three_az(4)) || (not_vowel(2) && three_az(3))
}

/// The letters of one word that make its sounds: (Latin?, letters). A Latin word loses 'al'/'el' before a consonant
/// and three letters; any other word is folded and loses ال before two more characters.
fn word_letters(word: &[char]) -> (bool, Vec<char>) {
    if !word.iter().any(|c| ('\u{0600}'..='\u{06ff}').contains(c)) {
        let from = if drops_al(word) { 2 } else { 0 };
        return (true, word[from..].to_vec());
    }
    let folded: Vec<char> = fold(&word.iter().collect::<String>(), "ar").chars().collect();
    // ^ال(?=..): two more characters, neither a line break
    let from =
        if folded.len() >= 4 && folded[0] == 'ا' && folded[1] == 'ل' && folded[2] != '\n' && folded[3] != '\n' { 2 } else { 0 };
    (false, folded[from..].to_vec())
}

/// One step through a word: a letter or a pair of letters, and the sound it makes ("" for none).
struct Step<'w> {
    sound: &'static str,
    letters: &'w [char],
    /// The letters are vowels.
    vowels: bool,
    /// The letter after them.
    next: Option<char>,
    first: bool,
}

/// Reads one word, a letter or a pair of letters at a time.
fn read_word<'w>(latin: bool, w: &'w [char], mut each: impl FnMut(Step<'w>)) {
    let (mut first, mut i) = (true, 0);
    while i < w.len() {
        let (one, last) = (w[i], i == w.len() - 1);
        let pair = if latin && i + 1 < w.len() { latin2(one, w[i + 1]) } else { None };
        let (mut sound, step) = match pair {
            Some(s) => (s, 2),
            None => (if latin { latin1(one) } else { arabic1(one) }, 1),
        };
        if first && weak(one) {
            sound = if one == '\u{064a}' || one == '\u{06cc}' {
                "y"
            } else if one == '\u{0648}' {
                "wv"
            } else {
                "a"
            };
        } else if (matches!(one, 'h' | '\u{0647}') && last) || (latin && matches!(one, 'y' | 'w') && !first) {
            sound = ""; // the silent h at the end (Noura = نورة), and y, w as vowels
        }
        let vowels = match one {
            'u' if i > 0 && w[i - 1] == 'q' && matches!(w.get(i + 1), Some('e' | 'i')) => false, // Siddiqui
            'a' | 'e' | 'i' | 'o' | 'u' => latin,
            'y' | 'w' => latin && !first,
            'ا' | 'و' | 'ي' => !first,
            'ه' => last, // ة and ه at the end are an a
            _ => false,
        };
        each(Step { sound, letters: &w[i..i + step], vowels, next: w.get(i + step).copied(), first });
        first = false;
        i += step;
    }
}

/// The sounds of one word of a name, added to `out` (shared by the words of the name).
fn word_sounds(latin: bool, w: &[char], out: &mut Vec<&'static str>) {
    read_word(latin, w, |step| {
        if !step.sound.is_empty() && (step.first || out.last() != Some(&step.sound)) {
            out.push(step.sound); // Muhammad = Muhamad
        }
    });
}

/// The words of a name in small letters, without vowel marks and without al, el, bin, ibn and بن. `each` also learns
/// whether al or el stands right before the word.
fn each_word(name: &str, mut each: impl FnMut(&[char], bool)) {
    // re.sub(r"[\u064b-\u0652\u0640\u0670'’]", "", name.lower()).replace("-", " ")
    let mut chars: Vec<char> = Vec::with_capacity(name.len());
    lower_chars(name, |c| match c {
        '\u{064b}'..='\u{0652}' | '\u{0640}' | '\u{0670}' | '\'' | '\u{2019}' => {}
        '-' => chars.push(' '),
        _ => chars.push(c),
    });
    let (mut i, mut article) = (0, false);
    while i < chars.len() {
        if !is_word_letter(chars[i]) {
            i += 1;
            continue;
        }
        // re.findall(r"[^\W\d_]+")
        let from = i;
        while i < chars.len() && is_word_letter(chars[i]) {
            i += 1;
        }
        // Abdur Rahman, Abdussalam: the l of Abdul is said like the letter behind it
        if let ['a', 'b', 'd', 'u', l @ ('r' | 's' | 'z' | 't' | 'd' | 'n'), rest @ ..] = &mut chars[from..i]
            && (rest.is_empty() || rest[0] == *l)
        {
            *l = 'l';
        }
        let word = &chars[from..i];
        let small = ["al", "el", "bin", "ibn", "بن"].iter().position(|s| is_word(word, s));
        if small.is_none() {
            each(word, article);
        }
        article = matches!(small, Some(0 | 1));
    }
}

/// The words of a name as `word_letters` gives them.
fn words_of(name: &str) -> Vec<(bool, Vec<char>)> {
    let mut out = Vec::new();
    each_word(name, |word, _| out.push(word_letters(word)));
    out
}

/// `names.sounds` as table strings.
fn sound_list(name: &str) -> Vec<&'static str> {
    let mut out = Vec::new();
    for (latin, w) in words_of(name) {
        word_sounds(latin, &w, &mut out);
    }
    out
}

/// `names.sounds`: the sounds of a name without its vowels. Khalid, Khaled and خالد all give x-l-d, and so does Khulood:
/// the list compares the vowels as well. Here a vowel counts only at the start of a word (Ahmad is not Hamad). 'Al', 'El'
/// and ال are left out.
pub fn sounds(name: &str) -> Vec<String> {
    sound_list(name).into_iter().map(str::to_string).collect()
}

/// The letters of a sound as a bit mask: two sounds share a letter when their masks meet.
fn letters(sound: &str) -> u64 {
    sound.bytes().fold(0, |m, c| {
        m | match c {
            b'a'..=b'z' => 1u64 << (c - b'a'),
            b'A'..=b'Z' => 1u64 << (26 + c - b'A'),
            _ => 0,
        }
    })
}

fn masks(sounds: &[&'static str]) -> Vec<u64> {
    sounds.iter().map(|s| letters(s)).collect()
}

/// How many sounds are different: 0, 1, or 2 for all that is more (`names.distance` counts on; no name may differ in two).
/// A sound replaces another for free when they share a letter.
fn differences(a: &[u64], b: &[u64]) -> usize {
    let (short, long) = if a.len() <= b.len() { (a, b) } else { (b, a) };
    let fit = |a: &[u64], b: &[u64]| a.iter().zip(b).all(|(x, y)| x & y != 0);
    let same = short.iter().zip(long).take_while(|(x, y)| *x & *y != 0).count(); // from the start
    match long.len() - short.len() {
        0 if same == short.len() => 0,
        0 if fit(&short[same + 1..], &long[same + 1..]) => 1, // another sound
        1 if fit(&short[same..], &long[same + 1..]) => 1,     // one more
        _ => 2,
    }
}

// ---------------------------------------------------------------- vowels

/// More vowels than any name writes after one consonant; the rest of a longer row is left out.
const MOST: usize = 6;

/// One consonant of a name with the vowels written after it, and where that is. The vowel that starts a word stands in a
/// slot of its own, with the sound "a". A consonant that comes back after a vowel (Leila, Khalil) has its own slot,
/// although `sounds` counts it once.
#[derive(Clone, Copy, Debug)]
struct Slot {
    sound: &'static str,
    /// The consonant as it is spoken, one letter for each: see [`spoken`].
    spoken: char,
    /// a, e, i (i, y), I (ee: a long i), o, u, U (oo, ou, ow), * (any). From Arabic letters: a (ا), i (ي), u (و).
    vowels: [u8; MOST],
    len: usize,
    place: u16,
    /// The consonant is written twice: Ammar.
    double: bool,
    /// The word it stands in, counted as `name_keys` counts them.
    word: usize,
}

/// Where a slot stands (`Slot::place`).
mod place {
    /// The same consonant again after a vowel: the second l of Leila.
    pub const AGAIN: u16 = 1;
    /// The vowel that starts the word.
    pub const FIRST: u16 = 1 << 1;
    /// After the last consonant.
    pub const END: u16 = 1 << 2;
    /// Before the last consonant, when no vowel follows it.
    pub const LAST: u16 = 1 << 3;
    /// In a word of one or two consonants.
    pub const SHORT: u16 = 1 << 4;
    /// The second vowel of a word of three consonants, after a or e. It tells Hamad, Hamid and Humaid apart.
    pub const MIDDLE: u16 = 1 << 5;
    /// A helping a may stand here: Fahd, Fahad; Zahra, Zahara. Never after a double consonant: Nassar is not Nasr.
    pub const HELP: u16 = 1 << 6;
    /// After a consonant with u or o: Yousef, Yusuf.
    pub const AFTER_U: u16 = 1 << 7;
    /// Before an h: Rahman, Rehman.
    pub const BEFORE_H: u16 = 1 << 8;
    /// The only vowel of the word. An e at the end is silent and does not count: Rose.
    pub const ONLY: u16 = 1 << 9;
    /// The word lost an al or an el that was written with it. It may be a part of the name: Alfred is not Fred.
    pub const LOST_AL: u16 = 1 << 10;
    pub const LOST_EL: u16 = 1 << 11;
    /// Al or el stands before the word: Al Futtaim is Alfuttaim.
    pub const ARTICLE: u16 = 1 << 12;
}
use place::{AFTER_U, AGAIN, ARTICLE, BEFORE_H, END, FIRST, HELP, LAST, LOST_AL, LOST_EL, MIDDLE, ONLY, SHORT};

impl Slot {
    fn vowels(&self) -> &[u8] {
        &self.vowels[..self.len]
    }

    fn push(&mut self, vowel: u8) {
        if self.len < MOST {
            self.vowels[self.len] = vowel;
            self.len += 1;
        }
    }

    /// One more vowel letter. `before`: the vowel letter right before it, if there is one.
    fn add(&mut self, letter: char, before: Option<char>) {
        let vowel = match letter {
            'e' => b'e',
            'i' | 'y' | 'ي' => b'i',
            'o' => b'o',
            'u' | 'w' | 'و' => b'u',
            _ => b'a',
        };
        let last = if before.is_some() { self.vowels().last().copied() } else { None };
        match (last, vowel) {
            (Some(_), b'e') if before == Some('e') => {
                self.len -= 1; // ee; yee is the same: Nayeem, Naeem
                if self.vowels().last() == Some(&b'i') {
                    self.len -= 1;
                }
                self.push(b'I');
            }
            (Some(b'o' | b'u' | b'U'), b'o' | b'u') if letter.is_ascii() => {
                self.len -= 1; // oo, ou, ow
                self.push(b'U');
            }
            (Some(last), vowel) if last == vowel => {} // aa
            _ => self.push(vowel),
        }
    }
}

/// A vowel without its accent (é is e); every other letter as it is.
fn plain(c: char) -> char {
    if c.is_ascii() || uncased(c) {
        return c;
    }
    let mut base = None;
    decompose_canonical(c, |part| base = base.or(Some(part)));
    base.filter(|b| matches!(b, 'a' | 'e' | 'i' | 'o' | 'u')).unwrap_or(c)
}

/// The consonant of a step as it is spoken: k for c, k, q and ck, but s for the c of Cyril; x for kh, S for sh, C for ch,
/// T for th, D for dh, G for gh, f for ph; J for a g before e, i or y. An Arabic letter is itself.
fn spoken(step: &Step) -> char {
    let soft = matches!(step.next, Some('e' | 'i' | 'y'));
    match *step.letters {
        ['c', 'k'] | ['q'] => 'k',
        ['k', 'h'] => 'x',
        ['p', 'h'] => 'f',
        [one, 'h'] => one.to_ascii_uppercase(),
        ['c'] if soft => 's',
        ['c'] => 'k',
        ['g'] if soft => 'J',
        ['x'] if step.first => 's',
        ['x'] => 'X',
        [one] => one,
        _ => ' ',
    }
}

/// Two consonants that people write for one: th and t, dh and d, gh and g, a soft g and j, v and w.
fn one_consonant(a: char, b: char) -> bool {
    let pair = (a.min(b), a.max(b));
    a == b || matches!(pair, ('T', 't') | ('D', 'd') | ('G', 'g') | ('J', 'g') | ('J', 'j') | ('G', 'J') | ('v', 'w'))
}

/// The consonants of a name with their vowels, one slot for each that is written.
fn slots(name: &str) -> Vec<Slot> {
    let (mut out, mut words): (Vec<Slot>, usize) = (Vec::new(), 0);
    each_word(name, |word, article| {
        let mut word: Vec<char> = word.iter().map(|&c| plain(c)).collect();
        if word.len() > 1 && word.last() == Some(&'ى') {
            word.pop(); // a long a at the end (ليلى), before `fold` makes it a ي
            word.push('ا');
        }
        let (latin, w) = word_letters(&word);
        let from = out.len();
        let mut before = None;
        read_word(latin, &w, |step| {
            if !step.sound.is_empty() {
                let again = !step.first && out.last().is_some_and(|s| s.sound == step.sound);
                match out[from..].last_mut() {
                    Some(slot) if again && before.is_none() => slot.double = true,
                    _ => out.push(Slot {
                        sound: step.sound,
                        spoken: if step.sound == "a" { 'a' } else { spoken(&step) },
                        vowels: [0; MOST],
                        len: 0,
                        place: if again { AGAIN } else { 0 },
                        double: false,
                        word: words,
                    }),
                }
            }
            if !step.sound.is_empty() || !step.vowels {
                before = None;
            }
            if let Some(slot) = out[from..].last_mut()
                && step.vowels
            {
                for &c in step.letters {
                    slot.add(c, before);
                    before = Some(c);
                }
            }
        });
        if let Some(first) = out[from..].first_mut() {
            // a family name with an i at the end has a real article: Almansouri is Mansouri
            if latin && w.len() < word.len() && !(w.len() >= 5 && w.ends_with(&['i'])) {
                first.place |= if word[0] == 'a' { LOST_AL } else { LOST_EL };
            }
            if article {
                first.place |= ARTICLE;
            }
        }
        finish_word(&mut out[from..]);
        words += usize::from(!is_servant(&word_key(&word)));
    });
    out
}

/// What only the whole word can tell: where every slot stands.
fn finish_word(word: &mut [Slot]) {
    let mut from = 0;
    if word.len() >= 4 && word.iter().zip("abdl".chars()).all(|(s, c)| s.sound.contains(c)) {
        (word[2].vowels[0], word[2].len) = (b'*', 1); // Abdullah, Abdallah, Abdelaziz
        if word.len() > 4 {
            from = 4; // Abdulqadir: Qadir is a name of its own
        }
    }
    let n = word.len() - from;
    let after_a = n > 0 && matches!(word[from].vowels(), b"a" | b"e");
    let last = word.len().saturating_sub(1);
    let closed = word.last().is_some_and(|s| s.len == 0);
    let has_vowel = |k: usize, s: &Slot| s.len > 0 && (k == 0 || k < last || s.vowels() != b"e");
    let only = word.iter().enumerate().filter(|(k, s)| has_vowel(*k, s)).count() == 1;
    for k in 0..word.len() {
        let before: &[u8] = if k > 0 { word[k - 1].vowels() } else { b"" };
        let (after_ae, after_u) = (matches!(before, b"a" | b"e"), matches!(before, b"u" | b"o" | b"U"));
        let slot = &word[k];
        let last_vowel = k >= from && k + 1 == last && closed;
        let middle = n == 3 && k == from + 1 && after_a;
        let help =
            (middle && last_vowel && word[from].sound != "a" && !slot.double) || (slot.sound == "h" && after_ae && k < last);
        let mut place = slot.place;
        for (here, flag) in [
            (k == 0 && slot.sound == "a", FIRST),
            (k >= from && k == last, END),
            (last_vowel, LAST),
            (k >= from && n < 3, SHORT),
            (middle, MIDDLE),
            (help, HELP),
            (after_u, AFTER_U),
            (word.get(k + 1).is_some_and(|s| s.sound == "h"), BEFORE_H),
            (only && has_vowel(k, slot), ONLY),
        ] {
            if here {
                place |= flag;
            }
        }
        word[k].place = place;
    }
}

/// One letter for the vowels that sound alike: i for i, ee; u for o, u, oo.
fn kind(vowel: u8) -> u8 {
    match vowel {
        b'I' => b'i',
        b'o' | b'U' => b'u',
        v => v,
    }
}

/// What an e may stand for.
#[derive(Clone, Copy, PartialEq)]
enum Weak {
    /// What it stands for in one name with two spellings.
    Strict,
    /// Any vowel: Hamed is perhaps Hamid and perhaps Hamad.
    Any,
}

/// Are two slots of names in Latin letters the same, consonant and vowels? `seam`: after this consonant another word of a
/// company, place or product follows.
fn fits(x: &Slot, y: &Slot, weak: Weak, seam: bool) -> bool {
    let at = |place: u16| (x.place | y.place) & place != 0;
    let both_at = |place: u16| x.place & y.place & place != 0;
    if (x.place ^ y.place) & AGAIN != 0 || !one_consonant(x.spoken, y.spoken) {
        return false;
    }
    if at(LOST_AL | LOST_EL) && !at(ARTICLE) && !both_at(LOST_AL | LOST_EL) {
        return false; // Alfred is not Fred, and Almira is not Elmira
    }
    let (mut v, mut w) = (x.vowels(), y.vowels());
    if v == w || v == b"*" || w == b"*" {
        return true;
    }
    if v.len() > w.len() || (v.len() == w.len() && w == b"e") {
        (v, w) = (w, v); // v is the shorter one, or the e
    }
    let kinds = |v: &[u8]| {
        let mut out = [0; MOST];
        out.iter_mut().zip(v).for_each(|(k, &c)| *k = kind(c));
        out
    };
    let (a, b) = (kinds(v), kinds(w));
    let (a, b) = (&a[..v.len()], &b[..w.len()]);
    let ai = |v: &[u8]| matches!(v, b"ai" | b"ei" | b"ae");
    match (v, w) {
        // a vowel in one of the names only: Fahd, Fahad; Noor Trading, Nora Trading
        (b"", _) => (w == b"a" && both_at(HELP)) || (seam && at(END) && matches!(w, b"a" | b"e")),
        (_, &[_]) if a == b => !both_at(ONLY), // Ross, Russ; Quinn, Queen
        (b"e", &[vowel]) => match kind(vowel) {
            _ if at(END) => false, // Marie, Maria
            _ if weak == Weak::Any => true,
            b'a' if both_at(BEFORE_H) && !at(FIRST) => true, // Rehman, Rahman; not Ehsan, Ahsan
            _ if !at(LAST) || at(SHORT) || vowel == b'I' => false, // Kelvin, Calvin; Ben, Bin; Colleen, Cullen
            b'u' => both_at(AFTER_U),                        // Yousef, Yusuf
            k => k == b'i' || !at(MIDDLE),                   // Hamed is not Hamad
        },
        (_, &[_]) => false,
        _ if a.len() == b.len() => {
            let e = |p: u8, q: u8| p == b'e' && q != b'u';
            let mut other = a.iter().zip(b).filter(|(p, q)| p != q);
            match (other.next(), other.next()) {
                (None, _) => true,
                _ if ai(a) && ai(b) => !at(FIRST) || a[0] == b[0], // Leila, Layla; Aiman is not Eiman
                (Some((&p, &q)), None) => at(LAST) && !at(SHORT) && (e(p, q) || e(q, p)), // Daniel, Danial
                _ => false,
            }
        }
        _ => match b {
            b"au" => matches!(v, b"o" | b"U") && !(at(SHORT) && at(LAST)), // Tawfiq, Tofiq; not Saud, Sood
            b"ei" => a == b"i" && at(FIRST | END),                         // Eisa, Isa; Tracey, Tracy
            b"ai" => a == b"e" && both_at(BEFORE_H),                       // Raihan, Rehan
            b"aie" => matches!(a, b"ai" | b"ae") && (at(FIRST) || !at(LAST | END)), // Ayesha, Aisha; not Zayed, Zaid
            b"eia" => a == b"ia" && !at(END),                              // Zeyad, Ziyad
            _ => false,
        },
    }
}

/// Two names in Latin letters whose sounds are the same: are they one name? `one`: the words that the table has as one.
fn vowels_fit(x: &[Slot], y: &[Slot], weak: Weak, person: bool, one: Words) -> bool {
    let fit = |k: usize, p: &Slot, q: &Slot| one.both(p, q) || fits(p, q, weak, !person && k + 1 < x.len());
    x.len() == y.len() && x.iter().zip(y).enumerate().all(|(k, (p, q))| fit(k, p, q))
}

/// The same for a name in Latin letters and one in Arabic letters, which write the long vowels only. With one or two
/// consonants a long vowel must prove it: ليلى is Leila, and هنا (here) is not Hana.
fn vowels_fit_arabic(latin: &[Slot], arabic: &[Slot], one: Words) -> bool {
    let n = latin.len();
    if n != arabic.len() {
        return false;
    }
    let mut proof = n >= 3;
    for (k, (x, y)) in latin.iter().zip(arabic).enumerate() {
        let (v, w) = (x.vowels(), y.vowels());
        let at = |place: u16| x.place & place != 0;
        if one.both(x, y) {
            proof = true;
            continue;
        }
        if (x.place ^ y.place) & AGAIN != 0 || matches!((x.spoken, y.spoken), ('w', 'ف') | ('T', 'ٹ')) {
            return false; // Wael is not فائل (file), Layth is not لائٹ (light)
        }
        if v == b"*" || w == b"*" {
            continue;
        }
        // from the end: of two vowels the last one is long
        let (mut left, mut found) = (w.len(), false);
        for &c in v.iter().rev() {
            let written = left > 0
                && match (c, w[left - 1]) {
                    (b'e', b'i') => v.len() > 1 || !at(LAST), // Seif; not Salem (سليم)
                    (c, long) => c == long || kind(c) == long,
                };
            if written {
                (left, found) = (left - 1, true);
            } else if matches!(c, b'I' | b'U')
                || (v.len() > 1 && !found && (matches!(c, b'i' | b'o' | b'u') || (at(SHORT) && at(LAST))))
                || (at(END) && c != b'e')
            {
                return false; // Arabic letters would write this vowel. Not the last e of Lahore: nobody says it.
            }
        }
        if left > 0 || (n < 3 && at(FIRST) && v == b"a" && !w.is_empty()) {
            return false; // Ali is not عالي
        }
        proof |= !w.is_empty() && k + 1 < n;
        if w.is_empty() && k > 0 {
            let after_long_a = arabic[k - 1].vowels() == b"a";
            if at(MIDDLE) && matches!(v, b"i" | b"e") != after_long_a {
                return false; // Hamid is not حمد, Rashad is not راشد
            }
            if n == 3 && k == 1 && v == b"a" && (latin[2].len > 0 || x.double) {
                return false; // Salama and Ammar write their long a
            }
        }
    }
    proof
}

// ---------------------------------------------------------------- known names

/// `data/names.json`: what the sounds and vowels of a name cannot tell, and the lines that prove it.
pub(crate) const NAMES: &str = include_str!("../data/names.json");

/// Where a word stands in the table: the row, and which name of the row.
type Entry = (usize, usize);

/// The part of the table that is asked at work.
struct Known {
    /// `never_the_same` and `one_name`: every spelling, as `name_keys` writes it.
    names: HashMap<String, Vec<Entry>>,
    /// Their Arabic spellings, letter by letter ([`as_written`]).
    written: HashSet<String>,
    /// `ordinary_words`, in the same form: words that sound like a name of the list and are none (will, valid, کریں). The
    /// second ones have a letter that only Urdu has, and count in Urdu alone: میرا is "my", and ميرا is Mira.
    ordinary: [HashSet<String>; 2],
    /// `common_names` and `not_a_not`, folded: for a "not" that is written into a name ([`crate::glued`]).
    common: HashSet<String>,
    not_a_not: HashSet<String>,
    with_heh: HashSet<String>,
    perhaps_a_not: HashSet<String>,
    glued_to: HashSet<String>,
    a_not_behind: HashSet<String>,
    a_name_before_ma: HashSet<String>,
    ends_like_a_not: HashSet<String>,
    ends_in_m: HashSet<String>,
    /// For a short word that is written into a name ([`heads`]), and for two names that nobody put on a list ([`two_people`]).
    whole_words: HashSet<String>,
    names_and_words: HashSet<String>,
    /// `as_heard`, folded: how an engine writes a city as it hears it, and how everybody does. [Arabic, Urdu].
    as_heard: [HashMap<String, String>; 2],
    /// `common_names` as they are written.
    common_list: Vec<String>,
}

fn known() -> &'static Known {
    static KNOWN: OnceLock<Known> = OnceLock::new();
    KNOWN.get_or_init(|| {
        let table: J = serde_json::from_str(NAMES).expect("data/names.json is valid JSON");
        let several = table["never_the_same"].as_array().into_iter().flatten().map(strings);
        let rows = |lang: &str| strings(&table["as_heard"][lang]);
        let single = strings(&table["one_name"]).into_iter().chain(rows("ar")).chain(rows("ur")).map(|name| vec![name]);
        let as_heard = ["ar", "ur"].map(|lang| {
            let row = |row: String| {
                let mut words = row.split_whitespace().map(str::to_string);
                let usual = words.next().unwrap_or_default();
                words.map(|word| (fold(&word, "ar"), usual.clone())).collect::<Vec<_>>()
            };
            rows(lang).into_iter().flat_map(row).collect()
        });
        let mut names: HashMap<String, Vec<Entry>> = HashMap::new();
        let mut written = HashSet::new();
        for (row, people) in several.chain(single).enumerate() {
            for (who, spellings) in people.iter().enumerate() {
                written.extend(spellings.split_whitespace().filter(|word| arabic_letters(word)).map(as_written));
                for (key, _) in name_keys(spellings) {
                    names.entry(key).or_default().push((row, who));
                }
            }
        }
        let (urdu, both): (Vec<_>, Vec<_>) = strings(&table["ordinary_words"]).into_iter().partition(|w| w.contains(only_in_urdu));
        let ordinary = [both, urdu].map(|words| words.iter().map(|w| word_key(&w.chars().collect::<Vec<_>>())).collect());
        let folded = |key: &str| strings(&table[key]).iter().map(|w| fold(w, "ar")).collect();
        let with_heh = strings(&table["not_a_not"]).iter().filter(|w| w.ends_with('ه')).map(|w| fold(w, "ar")).collect();
        Known {
            names,
            written,
            ordinary,
            common: folded("common_names"),
            not_a_not: folded("not_a_not"),
            with_heh,
            perhaps_a_not: folded("perhaps_a_not"),
            glued_to: folded("glued_to"),
            a_not_behind: folded("a_not_behind"),
            a_name_before_ma: folded("a_name_before_ma"),
            ends_like_a_not: folded("ends_like_a_not"),
            ends_in_m: folded("ends_in_m"),
            whole_words: folded("whole_words"),
            names_and_words: folded("names_and_words"),
            as_heard,
            common_list: strings(&table["common_names"]),
        }
    })
}

/// A first name or a place that everybody knows, in Arabic letters.
pub(crate) fn is_common_name(word: &str) -> bool {
    known().common.contains(&fold(word, "ar"))
}

/// An everyday word that only looks like a "not" in front of a name: موهبة, "talent", is no مو هبة.
/// With a ه it is one only with a ه: مساره is "his path", and مسارة nothing at all.
pub(crate) fn is_not_a_not(word: &str) -> bool {
    let known = known();
    known.not_a_not.contains(&fold(word, "ar")) && !(word.ends_with('ة') && known.with_heh.contains(&fold(word, "ar")))
}

/// The same, but it may be one beside the names of a call: منورة, "bright", or مو نورة.
pub(crate) fn is_perhaps_a_not(word: &str) -> bool {
    known().perhaps_a_not.contains(&fold(word, "ar"))
}

/// A short word that a "not" is written into as well: موألف, "not a thousand".
pub(crate) fn takes_a_not(word: &str) -> bool {
    known().glued_to.contains(&fold(word, "ar"))
}

/// A word that a "not" is written behind: للكار and السعر with their article, السيارة with its last letter, and اللي.
pub(crate) fn has_a_not_behind(word: &str) -> bool {
    let folded = fold(word, "ar");
    known().a_not_behind.contains(&folded) || is_long(word) && (word.ends_with('ة') || behind_article(&folded).is_some())
}

/// Three letters or more, without the article: with less النمو, "growth", would be a word and a "not".
pub(crate) fn is_long(word: &str) -> bool {
    let word = fold(word, "ar");
    behind_article(&word).unwrap_or(&word).chars().count() >= 3
}

/// برومو and الدينمو end like a "not", and are none.
pub(crate) fn ends_like_a_not(word: &str) -> bool {
    let word = fold(word, "ar");
    let known = &known().ends_like_a_not;
    known.contains(&word) || behind_article(&word).is_some_and(|w| known.contains(w))
}

/// A verb or a noun whose last letter is a م: with the و of a plural it ends like a "not" too. كلمو is "they called", and
/// مقدمو "the providers of".
pub(crate) fn ends_in_m(word: &str) -> bool {
    let word = fold(word, "ar");
    let word = behind_article(&word).unwrap_or(&word);
    known().ends_in_m.iter().filter_map(|stem| word.strip_suffix(stem.as_str())).any(|before| before.chars().all(|c| "وفسبيتناحهمل".contains(c)))
}

/// هنا is "here" and a name: only a ما that is written into it tells.
pub(crate) fn is_name_before_ma(word: &str) -> bool {
    known().a_name_before_ma.contains(&fold(word, "ar"))
}

/// What stands in front of a name in one Arabic word with it.
#[derive(Clone, Copy, PartialEq)]
enum Head {
    /// و, ف, ل, ب and ك: "and", "so", "to", "with" and "like" are always a part of the next word.
    Letters,
    /// The same with the article: للمنصوري is ل and المنصوري.
    Article,
    /// مع and حق ("with", "of"): words of their own that an engine writes into the next one.
    Word,
}

/// Where a name may start inside an Arabic word, in characters. Nowhere in a name (وليد, بلال) and in a word that only looks like
/// it: لدينا is "we have" and not "to Dina".
fn heads(word: &str) -> Vec<(usize, Head)> {
    let mut out = Vec::new();
    if !word.starts_with(['و', 'ف', 'ل', 'ب', 'ك', 'م', 'ح']) {
        return out;
    }
    let c: Vec<char> = word.chars().collect();
    let is_whole = |from: usize| {
        let rest = fold(&c[from..].iter().collect::<String>(), "ar");
        known().common.contains(&rest) || known().whole_words.contains(&rest)
    };
    if is_whole(0) {
        return out;
    }
    let mut add = |at: usize, head: Head, letters: usize| {
        if c.len() >= at + letters {
            out.push((at, head));
        }
    };
    let from = usize::from(matches!(c[0], 'و' | 'ف'));
    if from > 0 {
        add(1, Head::Letters, 3);
        if is_whole(1) {
            return out;
        }
    }
    match c[from..] {
        ['ل', 'ل', ..] => {
            add(from + 1, Head::Letters, 3); // لليلى
            add(from + 2, Head::Article, 3);
        }
        ['ل' | 'ب' | 'ك', ..] => add(from + 1, Head::Letters, 3),
        ['م', 'ع', ..] | ['ح', 'ق', ..] => add(from + 2, Head::Word, 4),
        _ => {}
    }
    out
}

/// A name that everybody knows in this word of a line, and where it starts: حمد of لحمد, and عبد الرحمن from its first word on.
fn known_name(toks: &[Token], i: usize, lang: &str) -> Option<(String, usize)> {
    let t = &toks[i];
    if t.latin {
        let listed = || !is_ordinary(&t.text, lang) && known_words(&t.text).iter().any(|w| !w.entries.is_empty());
        return (starts_with_capital(&t.text) && listed()).then(|| (t.text.clone(), t.start));
    }
    if lang == "ur" {
        return urdu_names::is_own(&t.text).then(|| (t.text.clone(), t.start));
    }
    if let Some(servant) = i.checked_sub(1).map(|last| &toks[last]).filter(|last| is_servant(&fold(&last.text, "ar"))) {
        return is_common_name(&format!("{}{}", servant.text, t.text)).then(|| (format!("{} {}", servant.text, t.text), servant.start));
    }
    if is_common_name(&t.text) {
        return Some((t.text.clone(), t.start));
    }
    let behind = |(at, _): (usize, Head)| Some((t.text.chars().skip(at).collect::<String>(), t.start + at)).filter(|(rest, _)| is_common_name(rest));
    heads(&t.text).into_iter().find_map(behind)
}

/// A word of a text that everybody knows as a name, with or without a list of the call.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct KnownName {
    /// Where the word starts, in characters: the "و" of "وطارق" too.
    pub start: usize,
    /// The name without the small word that is written into it.
    pub name: String,
    /// It is an everyday word too, as زين ("good") and صالح are.
    pub is_word: bool,
}

pub fn known_names(text: &str, lang: &str) -> Vec<KnownName> {
    let toks = tokens(text, lang);
    let is_word = |name: &str| known().names_and_words.contains(&fold(name, "ar"));
    let name = |(i, tok): (usize, &Token)| known_name(&toks, i, lang).map(|(name, _)| KnownName { start: tok.start, is_word: is_word(&name), name });
    toks.iter().enumerate().filter_map(name).collect()
}

/// Whether two names that sound alike are two people for sure: Khalid and Khalida, Hamad and Hamid.
pub fn are_two_people(one: &str, two: &str, lang: &str) -> bool {
    two_people(one, two, lang)
}

/// Whether two words are one name in two spellings: Khaled and Khalid, Tom and توم. Never for two words in Arabic letters.
pub fn are_one_name(one: &str, two: &str) -> bool {
    spelled_alike(one, two)
}

/// How everybody writes a name that an engine wrote as it heard it, and where it starts in the word: لاهور for لهور, also in فلهور.
/// For a call without a list too. None for a name as it is and for any other word.
pub(crate) fn usual(word: &str, lang: &str) -> Option<(usize, &'static str)> {
    let as_heard = &known().as_heard[usize::from(lang == "ur")];
    let whole = |word: &str| as_heard.get(&fold(word, "ar")).map(String::as_str);
    match lang {
        "ur" => whole(word).or_else(|| urdu_names::usual(word)).map(|name| (0, name)),
        "ar" => whole(word).map(|name| (0, name)).or_else(|| {
            let letters = heads(word).into_iter().filter(|(_, head)| *head == Head::Letters);
            letters.into_iter().find_map(|(at, _)| Some((at, whole(&word.chars().skip(at).collect::<String>())?)))
        }),
        _ => None,
    }
}

/// Whether a word is a name of its own, or a word that everybody uses: never the name of the list written wrongly.
fn is_another(word: &str, lang: &str) -> bool {
    if known_words(word).iter().any(|w| !w.entries.is_empty()) || is_ordinary(word, lang) {
        return true;
    }
    match (arabic_letters(word), lang) {
        (true, "ur") => urdu_names::is_own(word) || urdu_names::is_everyday(word),
        (true, _) => is_common_name(word) || is_common_name(without_article(word)),
        // Samira is سميرة
        (false, _) => common_by_sound().get(&sound_list(word)).is_some_and(|names| names.iter().any(|name| spelled_alike(word, name))),
    }
}

/// `common_names` by their sounds, for a name in Latin letters.
fn common_by_sound() -> &'static HashMap<Vec<&'static str>, Vec<&'static str>> {
    static NAMES: OnceLock<HashMap<Vec<&'static str>, Vec<&'static str>>> = OnceLock::new();
    NAMES.get_or_init(|| {
        let mut names: HashMap<_, Vec<_>> = HashMap::new();
        for name in &known().common_list {
            names.entry(sound_list(name)).or_default().push(name.as_str());
        }
        names
    })
}

/// Whether two names that everybody knows are two people (or two places). Not when they are one name in two spellings, and not
/// when both are everyday words too: جميل and جميلة are "nice".
fn two_people(one: &str, two: &str, lang: &str) -> bool {
    let is_word = |name: &str| known().names_and_words.contains(&fold(name, "ar"));
    if is_word(one) && is_word(two) {
        return false;
    }
    let (x, y) = (known_words(one), known_words(two));
    match one_name(&x, &y) {
        None => true,
        Some(same) if same.all(&y) => false,
        _ => match (arabic_letters(one), arabic_letters(two)) {
            (false, false) => sound_list(one) != sound_list(two),
            (true, true) if lang == "ur" => !urdu_names::sound_alike(one, two),
            (true, true) => fold(one, "ar") != fold(two, "ar") && fold(&last_a(one), "ar") != fold(&last_a(two), "ar"),
            _ => false, // two alphabets, and the table does not know them
        },
    }
}

/// The long a at the end of a name has three letters: ليلى and ليلا, سارة and سارا.
fn last_a(name: &str) -> String {
    match name.strip_suffix(['ى', 'ة', 'ه']) {
        Some(rest) => format!("{rest}ا"),
        None => name.to_string(),
    }
}

/// A word without its article, as it was written.
pub(crate) fn without_article(word: &str) -> &str {
    word.strip_prefix("ال").unwrap_or(word)
}

/// What stands behind the article of a folded word: كار of للكار.
fn behind_article(word: &str) -> Option<&str> {
    let after = |w: &'_ str| ["ال", "لل", "بال", "كال", "هال", "عال"].iter().find_map(|article| w.strip_prefix(article).map(str::len));
    let joined = word.strip_prefix(['و', 'ف']).and_then(after);
    after(word).or(joined).map(|rest| &word[word.len() - rest..])
}

/// An Arabic word letter by letter, only أ, إ, آ and ة without their marks: [`fold`] makes مني, "from me", and منى one word.
fn as_written(word: &str) -> String {
    let letter = |c| match c {
        'أ' | 'إ' | 'آ' | 'ٱ' => 'ا',
        'ة' => 'ه',
        _ => c,
    };
    word.chars().map(letter).collect()
}

fn only_in_urdu(c: char) -> bool {
    "ٹڈڑںےکگپچژہھی".contains(c)
}

/// An everyday word that sounds like a name (will, valid, کریں). هنا is "here", and هناء with its last letter a name.
fn is_ordinary(word: &str, lang: &str) -> bool {
    let key = || word_key(&lower(word).chars().collect::<Vec<_>>());
    let [both, urdu] = &known().ordinary;
    !word.ends_with('ء') && (both.contains(&key()) || lang == "ur" && urdu.contains(&key()))
}

/// A word of a name in the form the table is asked with: folded, small letters, no accents on vowels.
fn word_key(word: &[char]) -> String {
    let text: String = word.iter().collect();
    if text.is_ascii() { text } else { fold(&text, "ar").chars().map(plain).collect() }
}

/// Abdul in its spellings: half a name. It belongs to the word after it.
fn is_servant(key: &str) -> bool {
    matches!(key, "abd" | "abdul" | "abdel" | "abdal" | "عبد" | "عبدال")
}

/// Every word of a name as the table is asked for it: with Abdul before it, and alone. "Abdul Qadir", "Abdelqadir" and
/// "Abdulqadir" are one word: ("abdulqadir", "qadir").
fn name_keys(name: &str) -> Vec<(String, String)> {
    let (mut out, mut servant) = (Vec::new(), false);
    each_word(name, |word, _| {
        let mut key = word_key(word);
        if is_servant(&key) {
            servant = true;
            return;
        }
        // what follows a prefix, when enough of the word is left to be a name
        let after = |head: &str| key.strip_prefix(head).filter(|rest| rest.chars().count() >= 3).map(str::to_string);
        if let Some(rest) = ["abdul", "abdel", "abdal", "عبدال"].iter().find_map(|head| after(head)) {
            (key, servant) = (rest, true);
        } else if let Some(rest) = after("ال") {
            key = rest;
        }
        out.push((if servant { format!("abdul{key}") } else { key.clone() }, key));
        servant = false;
    });
    out
}

/// One word of a name and its places in the table.
#[derive(Clone, Debug)]
struct Word {
    key: String,
    entries: Vec<Entry>,
}

fn known_words(name: &str) -> Vec<Word> {
    let names = &known().names;
    let entries = |key: &str, alone: &str| names.get(key).or_else(|| names.get(alone)).cloned().unwrap_or_default();
    name_keys(name).into_iter().map(|(key, alone)| Word { entries: entries(&key, &alone), key }).collect()
}

/// Words of two names, a bit for each: the ones that are the same word, or one name in the table.
#[derive(Clone, Copy, PartialEq)]
struct Words(u64);

impl Words {
    const NONE: Words = Words(0);

    fn has(self, word: usize) -> bool {
        word < 64 && (self.0 >> word) & 1 == 1
    }

    /// The slots stand in the same word, and that word is one name.
    fn both(self, x: &Slot, y: &Slot) -> bool {
        x.word == y.word && self.has(x.word)
    }

    /// Every word of the name.
    fn all(self, words: &[Word]) -> bool {
        !words.is_empty() && (0..words.len()).all(|k| self.has(k))
    }
}

/// What the table says of two names, word by word. None: two people.
fn one_name(x: &[Word], y: &[Word]) -> Option<Words> {
    if x.len() != y.len() {
        return Some(Words::NONE);
    }
    let mut one = 0;
    for (k, (p, q)) in x.iter().zip(y).enumerate() {
        if p.key == q.key || p.entries.iter().any(|e| q.entries.contains(e)) {
            one |= 1u64.checked_shl(k as u32).unwrap_or(0);
        } else if p.entries.iter().any(|(row, _)| q.entries.iter().any(|(other, _)| row == other)) {
            return None;
        }
    }
    Some(Words(one))
}

/// One name in two spellings: Khaled and Khalid. Never true for two Arabic words: their letters tell names apart.
fn spelled_alike(one: &str, two: &str) -> bool {
    let (one_ar, two_ar) = (arabic_letters(one), arabic_letters(two));
    if one_ar && two_ar {
        return false;
    }
    let (words, sounds) = (known_words(one), sound_list(one));
    let Some(same) = one_name(&words, &known_words(two)).filter(|_| !sounds.is_empty()) else {
        return false;
    };
    if same.all(&words) {
        return true;
    }
    if sounds != sound_list(two) {
        return false;
    }
    let (x, y) = (slots(one), slots(two));
    if one_ar {
        vowels_fit_arabic(&y, &x, same)
    } else if two_ar {
        vowels_fit_arabic(&x, &y, same)
    } else {
        vowels_fit(&x, &y, Weak::Strict, true, same)
    }
}

// ---------------------------------------------------------------- letters

/// `names._bare`: the folded text without ال at the start of a word (when two more letters follow), without spaces.
fn bare(text: &str, lang: &str) -> Vec<char> {
    let f: Vec<char> = fold(text, lang).chars().collect();
    let mut out = Vec::with_capacity(f.len());
    let mut p = 0;
    while p < f.len() {
        // (^|(?<=\s))ال(?=\S\S), on the folded text
        if f[p] == 'ا'
            && f.get(p + 1) == Some(&'ل')
            && (p == 0 || is_space(f[p - 1]))
            && f.get(p + 2).is_some_and(|&c| !is_space(c))
            && f.get(p + 3).is_some_and(|&c| !is_space(c))
        {
            p += 2;
            continue;
        }
        if f[p] != ' ' {
            out.push(f[p]); // .replace(" ", ""): plain spaces only
        }
        p += 1;
    }
    out
}

/// `names._alike` on two bare forms: difflib's ratio on characters (`a` first, as in Python).
fn alike(a: &[char], b: &[char]) -> f64 {
    SequenceMatcher::new(a, b).ratio()
}

// ---------------------------------------------------------------- the list

/// One written form of the list (`NameList.forms`), prepared once.
#[derive(Clone, Debug)]
struct Row {
    id: String,
    form: String,
    /// In Arabic letters? A first or last name alone keeps the flag of its whole form.
    ar: bool,
    /// `arabic_letters(form)` of this form itself.
    has_ar: bool,
    masks: Vec<u64>,
    /// `_bare(form, lang)`: [every language but Urdu, Urdu].
    bare: [Vec<char>; 2],
    /// `len(form)`, `form.count(" ")`, `len(form.split())`.
    len: usize,
    spaces: usize,
    words: usize,
    /// One of its words has one letter.
    initial: bool,
    slots: Vec<Slot>,
    person: bool,
    /// A company, a product or a place, and not only a word that nobody knows.
    thing: bool,
    /// Its sound in Urdu letters ([`urdu_names::key`]).
    key: urdu_names::Keys,
    /// Its words in the table of known names, read with the forms of the name in other letters.
    known: Vec<Word>,
}

impl Row {
    /// A company or a place of several words, one of them heard as another name: "nora trading" is Noor Trading.
    fn one_thing(&self, heard: &[Word]) -> Option<Words> {
        let same = |k: usize| heard[k].key == self.known[k].key;
        let words = (0..self.known.len()).filter(|&k| self.thing && heard.len() == self.known.len() && same(k));
        let bits = words.fold(0, |bits, k| bits | 1u64.checked_shl(k as u32).unwrap_or(0));
        (bits != 0).then_some(Words(bits))
    }

    fn new(id: &str, form: &str, ar: bool, kind: Option<&str>) -> Self {
        let has_ar = arabic_letters(form);
        Row {
            id: id.to_string(),
            form: form.to_string(),
            ar,
            has_ar,
            masks: masks(&sound_list(form)),
            bare: [bare(form, "ar"), bare(form, "ur")],
            len: form.chars().count(),
            spaces: form.chars().filter(|&c| c == ' ').count(),
            words: form.split(is_space).filter(|w| !w.is_empty()).count(),
            initial: has_initial(form),
            slots: slots(form),
            person: kind == Some("person"),
            thing: kind.is_some_and(|kind| kind != "person"),
            key: if has_ar { urdu_names::Keys::of(form) } else { urdu_names::Keys::default() },
            known: known_words(form),
        }
    }
}

/// The forms of one name in two alphabets tell more than each alone: Salim may be Salem and Saleem, and with سالم he is
/// Salem. Word by word; a first or last name alone is read with the same word of the other form (`places`).
fn read_together(rows: &mut [Row], places: &[Option<(usize, usize)>]) {
    let alone: Vec<Vec<Word>> = rows.iter().map(|r| r.known.clone()).collect();
    for k in 0..rows.len() {
        for other in 0..rows.len() {
            let (one, two) = (&rows[k], &rows[other]);
            let pair = one.ar != two.ar && one.has_ar != two.has_ar && places[k] == places[other];
            if pair && one.known.len() == alone[other].len() {
                for (word, more) in rows[k].known.iter_mut().zip(&alone[other]) {
                    word.entries.extend(&more.entries);
                }
            }
        }
    }
}

/// Whether a form in Arabic letters is written as this language writes: آمنة in Arabic, آمنہ in Urdu.
pub fn letters_of(form: &str, lang: &str) -> bool {
    let other = match lang {
        "ar" => "ہیکےںٹڈڑھۃۂ",
        "ur" => "ةيكىهأإ",
        _ => return true,
    };
    !form.contains(|c: char| other.contains(c))
}

/// A letter of an Arabic form as Urdu writes it, for a list that has no Urdu one.
fn urdu_letter(c: char) -> char {
    match c {
        'ي' | 'ى' => 'ی',
        'ك' => 'ک',
        'ه' | 'ة' => 'ہ',
        _ => c,
    }
}

/// A piece of the line (1 to 4 tokens), prepared once for all the forms. Its bare letters and its vowels are read only when
/// a form needs them.
struct Piece<'a> {
    text: &'a str,
    ar: bool,
    /// The letters of every sound.
    sounds: &'a [u64],
    spaces: usize,
    lang: &'a str,
    /// The line has words with a capital first letter, so its names have one too.
    capitals: bool,
    /// It stands inside a sentence, where only a name has a capital.
    inside: bool,
    bare: OnceCell<Vec<char>>,
    slots: OnceCell<Vec<Slot>>,
    known: OnceCell<Vec<Word>>,
    ordinary: OnceCell<bool>,
    key: OnceCell<urdu_names::Keys>,
}

impl Piece<'_> {
    fn bare(&self) -> &[char] {
        self.bare.get_or_init(|| bare(self.text, self.lang))
    }

    fn slots(&self) -> &[Slot] {
        self.slots.get_or_init(|| slots(self.text))
    }

    fn known(&self) -> &[Word] {
        self.known.get_or_init(|| known_words(self.text))
    }

    fn key(&self) -> &urdu_names::Keys {
        self.key.get_or_init(|| urdu_names::Keys::of(self.text))
    }

    fn has_capital(&self) -> bool {
        self.text.chars().any(char::is_uppercase)
    }

    /// An ordinary word (will, valid, کریں). Not when it has a capital inside a sentence, where only a name has one.
    fn ordinary(&self) -> bool {
        *self.ordinary.get_or_init(|| self.spaces == 0 && !(self.inside && self.has_capital()) && is_ordinary(self.text, self.lang))
    }

    /// The tables write it just so. A short name needs that, its sounds are too few to tell it by: صفاء is صفا, but على, "on",
    /// is not علي, and مني, "from me", is not منى.
    fn is_written_so(&self) -> bool {
        let is_there = |word: &str| known().written.contains(word) || known().written.contains(without_article(word));
        self.text.split_whitespace().all(|word| is_there(&as_written(word)))
    }

    /// A short word with the letters of a name in the tables that is written in another way.
    fn is_another_word(&self) -> bool {
        self.ar && self.sounds.len() <= 2 && self.known().iter().any(|w| !w.entries.is_empty()) && !self.is_written_so()
    }

    /// Whether it may be a name in another spelling: no ordinary word, and not in small letters among words with capitals.
    fn may_be_name(&self) -> bool {
        (self.ar || !self.capitals || self.has_capital()) && !self.ordinary()
    }

    /// Layla, and not layla or LAYLA.
    fn written_as_name(&self) -> bool {
        self.text.chars().next().is_some_and(char::is_uppercase) && self.text.chars().any(char::is_lowercase)
    }
}

/// How well a piece fits a form of the list.
#[derive(Clone, Copy, Debug, PartialEq, Eq, PartialOrd, Ord)]
enum Fit {
    /// A sound or a vowel is different: Hamad, Hamdan; Khulood, Khalid.
    Near,
    /// The same sounds, but an e leaves it open: Hamed is perhaps Hamad.
    Maybe,
    /// The same name in another spelling.
    Same,
    /// The same letters.
    Exact,
}

/// `(0 for the same name and 1 for a near one, -word count, -round(alike, 2))`: lower is better.
type Rank = (i64, i64, f64);

fn rank_order(a: &Rank, b: &Rank) -> Ordering {
    a.0.cmp(&b.0).then(a.1.cmp(&b.1)).then(a.2.partial_cmp(&b.2).unwrap_or(Ordering::Equal))
}

struct Hit {
    rank: Rank,
    fit: Fit,
    start: usize,
    end: usize,
    row: usize,
    head: Option<Head>,
}

/// `[\d.,،؛:!?؟]`: a piece of a name never holds these.
fn stops_name(c: char) -> bool {
    is_decimal(c) || matches!(c, '.' | ',' | '\u{060c}' | '\u{061b}' | ':' | '!' | '?' | '\u{061f}')
}

/// One of the words has a single letter: "a bid" is not Abid.
fn has_initial(text: &str) -> bool {
    text.split(is_space).any(|w| w.chars().count() == 1)
}

/// In "Khalid's office" the name ends before the 's. How many characters of this word are no part of a name.
fn possessive(word: &str) -> usize {
    let mut from_the_end = word.chars().rev();
    if matches!((from_the_end.next(), from_the_end.next()), (Some('s' | 'S'), Some('\'' | '\u{2019}'))) { 2 } else { 0 }
}

/// Khalid, and not khalid, I or SAR.
fn starts_with_capital(word: &str) -> bool {
    let mut c = word.chars();
    c.next().is_some_and(char::is_uppercase) && c.next().is_some_and(char::is_lowercase)
}

/// The names that touch these words.
fn inside<'f>(toks: &[Token], found: &'f [Found]) -> Vec<&'f Found> {
    let (Some(first), Some(last)) = (toks.first(), toks.last()) else {
        return Vec::new();
    };
    found.iter().filter(|f| f.start < last.end && f.end > first.start).collect()
}

/// A word that one ear wrote where the other one has a name of the list, and that sounds like it: "duby" for Dubai, جونید for جنید.
/// Not when it is a name or a word of its own.
fn sounds_like(word: &str, name: &str, lang: &str) -> bool {
    let (one, two) = (masks(&sound_list(word)), masks(&sound_list(name)));
    if one.len().min(two.len()) < 2 || arabic_letters(word) != arabic_letters(name) || is_another(word, lang) {
        return false;
    }
    let far = differences(&one, &two);
    far == 0 || far == 1 && alike(&bare(word, lang), &bare(name, lang)) >= 0.6
}

/// Two names that were found, one by each ear: are they one name of the list?
fn same_name(x: &Found, y: &Found) -> bool {
    share_id(x, y) && ((x.how == "same" && y.how == "same") || spelled_alike(&x.text, &y.text))
}

/// One ear has the name of the list, and the other one nearly: Junaid and "junate". Not when the second is a name or a word of its
/// own (Amna and Anna, احمد and حمد), nor when it may be another name of the list.
fn nearly_agree(x: &Found, y: &Found, lang: &str) -> bool {
    let (sure, near) = if x.how == "same" { (x, y) } else { (y, x) };
    let (one, two): (Vec<&str>, Vec<&str>) = (sure.text.split(is_space).collect(), near.text.split(is_space).collect());
    // word by word, as only one of them may be another name: خالد المنصوري and خالد المنصور
    let other = |word: &&str| !one.iter().any(|own| fold(own, lang) == fold(word, lang)) && is_another(word, lang);
    sure.how == "same" && near.how != "same" && near.ids == sure.ids && arabic_letters(&sure.text) == arabic_letters(&near.text) && !two.iter().any(other)
}

fn share_id(x: &Found, y: &Found) -> bool {
    x.ids.iter().any(|id| y.ids.contains(id))
}

/// The next name that both ears have: how many names stand before it on each side. All of them when there is none.
fn next_same(one: &[&Found], two: &[&Found]) -> (usize, usize) {
    let pairs = (0..one.len()).flat_map(|p| (0..two.len()).map(move |q| (p, q)));
    pairs.filter(|&(p, q)| same_name(one[p], two[q])).min_by_key(|&(p, q)| (p + q, p)).unwrap_or((one.len(), two.len()))
}

/// One side of a doubt: a listed name, or the words that were heard instead of one.
#[derive(Default)]
struct Part<'f> {
    text: String,
    name: Option<&'f Found>,
    start: usize,
}

impl<'f> Part<'f> {
    fn name(f: &'f Found) -> Self {
        Part { text: f.text.clone(), name: Some(f), start: f.start }
    }

    fn word(text: String, start: usize) -> Self {
        Part { text, name: None, start }
    }

    /// The same without what `other` has in front of its name: beside حمد of لحمد stands حمدان, and not لحمدان.
    fn without_head(mut self, other: &Part, toks: &[Token], chars: &[char]) -> Self {
        let Some((f, t)) = other.name.and_then(|f| Some((f, toks.iter().find(|t| t.start < f.start && f.start < t.end)?))) else {
            return self;
        };
        let head: String = chars[t.start..f.start].iter().collect();
        if let Some(rest) = self.text.strip_prefix(&head).filter(|rest| self.name.is_none() && rest.chars().count() >= 3) {
            (self.text, self.start) = (rest.to_string(), self.start + head.chars().count());
        }
        self
    }

    /// Of these words the one that sounds like the name of the other ear, when that is surely the one of the list.
    fn like(&self, other: &Part, toks: &[Token], lang: &str) -> Option<Self> {
        let name = other.name.filter(|f| f.how == "same" && self.name.is_none())?;
        if sounds_like(&self.text, &name.text, lang) {
            return Some(Part::word(self.text.clone(), self.start));
        }
        let fits = |i: &usize| toks.len() > 1 && known_name(toks, *i, lang).is_none() && sounds_like(&toks[*i].text, &name.text, lang);
        (0..toks.len()).find(fits).map(|i| Part::word(toks[i].text.clone(), toks[i].start))
    }

    /// The first of these names, or else all these words.
    fn first_of(names: &[&'f Found], toks: &[Token], chars: &[char]) -> Self {
        match (names.first(), toks.first(), toks.last()) {
            (Some(f), ..) => Part::name(f),
            (None, Some(first), Some(last)) => {
                Part { text: slice(chars, first.start, last.end - possessive(&last.text)), name: None, start: first.start }
            }
            _ => Part::default(),
        }
    }

    /// `names._fact`.
    fn fact(&self) -> Option<Fact> {
        if self.text.is_empty() {
            return None;
        }
        let mut f = Fact::new("name", Value::Str(self.text.clone()), None);
        f.text = self.text.clone();
        f.start = self.start as i64;
        f.end = (self.start + self.text.chars().count()) as i64;
        Some(f)
    }
}

/// The names of a call (`names.NameList`). Every form is prepared once: sounds, bare letters, alphabet.
#[derive(Clone, Debug)]
pub struct NameList {
    rows: Vec<Row>,
    /// `by_len[in Arabic letters?][k]`: (row, letters of its first sound) of the forms with k sounds that a piece in these
    /// letters is compared with. When the list writes a name in both alphabets, only the form in the same letters counts.
    by_len: [Vec<Vec<(usize, u64)>>; 2],
}

impl NameList {
    pub fn new(names: &[NameIn]) -> Self {
        let mut rows: Vec<Row> = Vec::new();
        for n in names {
            let first = rows.len();
            // of a first or last name alone: which word of the whole form it is, and of how many
            let mut places: Vec<Option<(usize, usize)>> = Vec::new();
            for form in &n.forms {
                // re.split(r"[\s\-]+", form), empty words dropped
                let words: Vec<&str> = form.split(|c: char| is_space(c) || c == '-').filter(|w| !w.is_empty()).collect();
                let (ar, person) = (arabic_letters(form), n.kind.as_deref() == Some("person"));
                rows.push(Row::new(&n.id, form, ar, n.kind.as_deref()));
                places.push(None);
                if person && words.len() > 1 {
                    // people say the first or the last name alone
                    for (k, w) in words.iter().enumerate() {
                        if !SMALL.contains(&lower(w).as_str()) && sound_list(w).len() >= 3 {
                            let alone = if k > 0 && matches!(lower(words[k - 1]).as_str(), "al" | "el") {
                                format!("{} {}", words[k - 1], w)
                            } else {
                                w.to_string()
                            };
                            rows.push(Row::new(&n.id, &alone, ar, n.kind.as_deref()));
                            places.push(Some((name_keys(&words[..k].join(" ")).len(), name_keys(form).len())));
                        }
                    }
                }
            }
            read_together(&mut rows[first..], &places);
        }
        let arabic: HashSet<&str> = rows.iter().filter(|r| r.ar).map(|r| r.id.as_str()).collect();
        let other: HashSet<&str> = rows.iter().filter(|r| !r.ar).map(|r| r.id.as_str()).collect();
        let longest = rows.iter().map(|r| r.masks.len()).max().unwrap_or(0);
        let mut by_len = [vec![Vec::new(); longest + 1], vec![Vec::new(); longest + 1]];
        for (r, row) in rows.iter().enumerate() {
            let Some(&first) = row.masks.first() else {
                continue; // a form with no sounds never matches
            };
            let both = arabic.contains(row.id.as_str()) && other.contains(row.id.as_str());
            for (ar, forms) in [false, true].into_iter().zip(&mut by_len) {
                if row.ar == ar || !both {
                    forms[row.masks.len()].push((r, first));
                }
            }
        }
        NameList { rows, by_len }
    }

    /// For a call without a list.
    pub(crate) fn none() -> &'static NameList {
        static NONE: OnceLock<NameList> = OnceLock::new();
        NONE.get_or_init(|| NameList::new(&[]))
    }

    /// Has the list this name in the letters of a language? Without one, a translation keeps the name as it was heard.
    pub fn has_form(&self, id: &str, lang: &str) -> bool {
        let arabic = match language(lang).split('-').next().unwrap_or_default() {
            "ar" | "ur" if !lang.to_ascii_lowercase().contains("latn") => true,
            "fa" | "ps" | "sd" | "ug" | "ckb" => true,
            "hi" | "bn" | "pa" | "gu" | "mr" | "ne" | "ta" | "te" | "kn" | "ml" | "si" | "th" | "zh" | "ja" | "ko" | "ru" | "uk" | "bg" | "el" | "he" | "am" => return false,
            _ => false,
        };
        self.rows.iter().any(|r| r.id == id && r.ar == arabic)
    }

    /// The forms a piece may be: they start with the same sound, as a misheard name nearly always does, and have one sound
    /// more or less, or as many. The first tests of `NameList._match`.
    fn forms_like(&self, sounds: &[u64], ar: bool, ur: bool) -> impl Iterator<Item = (usize, &Row)> {
        let mut first = sounds.first().copied().unwrap_or(0); // no sounds: no form
        let jz = letters("jz");
        if ur && first & jz != 0 {
            first |= jz; // جینب for زینب
        }
        let forms = &self.by_len[usize::from(ar)];
        let counts = sounds.len().saturating_sub(1)..forms.len().min(sounds.len() + 2);
        counts.flat_map(move |k| &forms[k]).filter(move |(_, sound)| sound & first != 0).map(move |&(r, _)| (r, &self.rows[r]))
    }

    /// `NameList._match`: how well a piece of the line fits a form, and how alike the letters are. None: another word.
    fn matches(piece: &Piece, row: &Row, ur: usize) -> Option<(Fit, f64)> {
        let (n, d) = (piece.sounds.len().min(row.masks.len()), differences(piece.sounds, &row.masks));
        if d > 1 {
            return None;
        }
        // the table is asked only when the sounds are the same
        let asked = || if d == 0 { one_name(piece.known(), &row.known).or_else(|| row.one_thing(piece.known())) } else { None };
        // every word is the same name in the table, whatever its letters sound like: the ح of صالح is no sound of Saleh
        let listed = || one_name(piece.known(), &row.known).is_some_and(|same| same.all(&row.known));
        let as_many_words = || if d == 0 { piece.known().len() == row.known.len() } else { piece.spaces == row.spaces };
        if piece.ar != row.ar {
            if !piece.may_be_name() || piece.is_another_word() {
                return None;
            }
            let same = |one: Words| {
                let (latin, arabic) = if piece.ar { (&row.slots[..], piece.slots()) } else { (piece.slots(), &row.slots[..]) };
                vowels_fit_arabic(latin, arabic, one)
            };
            // a vowel at the end is written in every alphabet: خالدة is not near Khalid
            let ends_with_vowel = |slots: &[Slot]| slots.last().is_some_and(|s| s.len > 0);
            let fit = match d {
                0 if asked().is_some_and(same) => Fit::Same,
                _ if listed() => Fit::Same,
                0 if n >= 3 && as_many_words() && ends_with_vowel(piece.slots()) == ends_with_vowel(&row.slots) => Fit::Near,
                1 if n >= 5 && as_many_words() => Fit::Near,
                _ => return None,
            };
            return Some((fit, 0.5));
        }
        // one, two = _bare(piece, lang), _bare(form, lang)
        let two = row.bare[ur].as_slice();
        if piece.ar {
            let one = piece.bare();
            if one == two && (n > 2 || piece.text == row.form || listed() && piece.is_written_so()) {
                return Some((Fit::Exact, 1.0));
            }
            if let Some(fit) = Self::in_other_letters(piece, row, d, ur) {
                return Some((fit, alike(one, two)));
            }
            // Arabic letters write the long vowels: سليم is not سلام
            let x = if n >= 4 { alike(one, two) } else { 0.0 };
            return (x >= 0.85).then_some((Fit::Near, x));
        }
        if piece.spaces > 0 && !row.initial && has_initial(piece.text) {
            return None;
        }
        let one = piece.bare();
        if d == 0 && one == two {
            return (piece.text == row.form || !piece.ordinary()).then_some((Fit::Exact, 1.0)); // will is not Will
        }
        if !piece.may_be_name() || (n <= 2 && d > 0) {
            return None;
        }
        let x = alike(one, two);
        if d > 0 {
            return (x >= 0.7 && as_many_words()).then_some((Fit::Near, x));
        }
        let same = asked();
        let known = same.is_some_and(|same| same.all(&row.known)); // the table has every word: Usman, Othman
        if n > 2 && x < 0.6 && !known {
            return None;
        }
        let fit = if same.is_some_and(|same| vowels_fit(piece.slots(), &row.slots, Weak::Strict, row.person, same)) {
            Fit::Same
        } else if vowels_fit(piece.slots(), &row.slots, Weak::Any, row.person, Words::NONE) {
            Fit::Maybe
        } else {
            Fit::Near
        };
        if n > 2 {
            return (fit > Fit::Near || as_many_words()).then_some((fit, x));
        }
        // short names have little to go by: nearly the same letters, or, in a word that is written as a name, the table
        // or the same sounds and vowels of two consonants (Leila, Layla)
        let as_name = fit == Fit::Same && piece.written_as_name() && piece.spaces == row.spaces;
        let same_sounds = || row.slots.len() > 1 && piece.slots().iter().map(|s| s.sound).eq(row.slots.iter().map(|s| s.sound));
        ((row.len >= 5 && x >= 0.9) || (as_name && (known || same_sounds()))).then_some((fit, x))
    }

    /// The same name in letters that sound alike: تارک for طارق in Urdu. And a company or a place with other long vowels, گرین
    /// باٹل for گرین بوتل, when it has enough other sounds; a person with other vowels is another one.
    fn in_other_letters(piece: &Piece, row: &Row, d: usize, ur: usize) -> Option<Fit> {
        if ur == 1 && urdu_names::is_everyday(piece.text) {
            return None;
        }
        let sounds = ur == 1 && piece.key().is(&row.key);
        // دوبائی for دبئی, عبدالرحمان for عبدالرحمن. With the same letters it is too short to say: على, "on", is not علي
        let listed = || piece.bare() != row.bare[ur] && one_name(piece.known(), &row.known).is_some_and(|same| same.all(&row.known));
        if !(sounds || row.thing && d == 0 && row.masks.len() >= 5 || listed()) || piece.ordinary() {
            return None;
        }
        // زہیر is a name of its own and not ظہیر; نورا is نورہ
        let own = ur == 1 && piece.spaces == 0 && urdu_names::is_own(piece.text) && !urdu_names::same_letters(piece.text, &row.form) && !listed();
        Some(if own { Fit::Near } else { Fit::Same })
    }

    /// Is this one word, in Arabic letters, surely a name of the list?
    pub(crate) fn is_name(&self, word: &str) -> bool {
        self.find(word, "ar").first().is_some_and(|f| f.how == "same" && f.start == 0 && f.end == word.chars().count())
    }

    /// The listed names in a line, in the order of the line.
    pub fn find(&self, text: &str, lang: &str) -> Vec<Found> {
        self.search(text, lang).found
    }

    /// The same for a line that is compared and written too: its names are looked for only once.
    pub fn search<'t>(&'t self, text: &'t str, lang: &'t str) -> Searched<'t> {
        let (lang, chars): (&str, Vec<char>) = (language(lang), text.chars().collect());
        let toks = tokens_of(&chars, lang);
        let (found, apart) = self.find_in(text, &chars, &toks, lang);
        Searched { list: self, text, lang, chars, toks, found, apart }
    }

    /// The names, and the places where a space is missing in front of one.
    fn find_in(&self, text: &str, chars: &[char], toks: &[Token], lang: &str) -> (Vec<Found>, Vec<usize>) {
        if self.rows.is_empty() {
            return (Vec::new(), Vec::new());
        }
        let mut at: Vec<usize> = text.char_indices().map(|(b, _)| b).collect(); // byte offset of each character
        at.push(text.len());
        let ur = usize::from(lang == "ur");
        // Roman Urdu is often written without capitals, its names too
        let capitals = lang != "ur-Latn" && toks.iter().any(|t| starts_with_capital(&t.text));
        // the letters of every word, read once: the pieces of a line share their words
        let words: Vec<_> = toks.iter().map(|t| words_of(&t.text)).collect();
        let (mut hits, mut sounds, mut masks): (Vec<Hit>, Vec<&str>, Vec<u64>) = (Vec::new(), Vec::new(), Vec::new());
        // one piece of the line, from one character up to another, against the list
        let mut look = |start: usize, end: usize, sounds: &[&'static str], inside: bool, head: Option<Head>| {
            let text = &text[at[start]..at[end]];
            masks.clear();
            masks.extend(sounds.iter().map(|s| letters(s)));
            let piece = Piece {
                text,
                ar: arabic_letters(text),
                sounds: &masks,
                spaces: text.matches(' ').count(),
                lang,
                capitals,
                inside,
                bare: OnceCell::new(),
                slots: OnceCell::new(),
                known: OnceCell::new(),
                ordinary: OnceCell::new(),
                key: OnceCell::new(),
            };
            for (r, row) in self.forms_like(&masks, piece.ar, ur == 1) {
                // behind a short word only a name that is surely the one of the list, and "to the" only before one with an article
                let counts = |fit: Fit| head.is_none_or(|head| fit >= Fit::Same && (head != Head::Article || row.form.starts_with("ال")));
                if let Some((fit, x)) = Self::matches(&piece, row, ur).filter(|(fit, _)| counts(*fit)) {
                    let rank = (i64::from(fit < Fit::Same), -(row.words as i64), -py_round(x, 2));
                    hits.push(Hit { rank, fit, start, end, row: r, head });
                }
            }
        };
        for k in 0..toks.len() {
            let inside = k > 0 && !toks[k].gap.contains(['.', '!', '?', ':', '\u{061f}', '\u{06d4}', '\n']);
            let in_it = if lang == "ar" { heads(&toks[k].text) } else { Vec::new() };
            for (at_letter, head) in std::iter::once((0, None)).chain(in_it.into_iter().map(|(at, head)| (at, Some(head)))) {
                let first = if head.is_some() { words_of(&text[at[toks[k].start + at_letter]..at[toks[k].end]]) } else { Vec::new() };
                sounds.clear();
                for last in k..toks.len().min(k + 4) {
                    let (start, end) = (toks[k].start + at_letter, toks[last].end);
                    let new = if last > k { toks[last - 1].end } else { start };
                    if chars[new..end].iter().any(|&c| stops_name(c)) {
                        break;
                    }
                    // Khalid's: the name alone, and the whole word, for a name that is written with it (Barlow's)
                    let own = possessive(&toks[last].text);
                    if own > 0 {
                        look(start, end - own, &sound_list(&text[at[start]..at[end - own]]), inside, head);
                    }
                    if last == k || toks[last].gap.contains(|c: char| c != '\'' && c != '\u{2019}') {
                        let heard = if last == k && head.is_some() { &first } else { &words[last] };
                        heard.iter().for_each(|(latin, w)| word_sounds(*latin, w, &mut sounds));
                    } else {
                        sounds = sound_list(&text[at[start]..at[end]]); // an apostrophe alone makes two words one
                    }
                    look(start, end, &sounds, inside, head);
                }
            }
        }
        // the best first; of equals the first in the line, the shorter one, the first of the list (Python's sort is stable)
        hits.sort_by(|x, y| rank_order(&x.rank, &y.rank).then((x.start, x.end, x.row).cmp(&(y.start, y.end, y.row))));
        let (mut out, mut apart): (Vec<Found>, Vec<usize>) = (Vec::new(), Vec::new());
        for h in &hits {
            if out.iter().any(|f| h.start < f.end && h.end > f.start) {
                continue;
            }
            // every name this piece may be: the one with these letters, or else all whose sounds and vowels fit; when
            // none does, those that are as near as the best one
            let here = |o: &&Hit| o.start == h.start && o.end == h.end;
            let best = hits.iter().filter(here).map(|o| o.fit).max().unwrap_or(h.fit);
            let counts = |o: &&Hit| match best {
                Fit::Exact => o.fit == Fit::Exact,
                Fit::Same | Fit::Maybe => o.fit >= Fit::Maybe,
                Fit::Near => o.rank == h.rank,
            };
            let mut ids: Vec<String> = Vec::new();
            for o in hits.iter().filter(here).filter(counts) {
                let id = &self.rows[o.row].id;
                if !ids.contains(id) {
                    ids.push(id.clone());
                }
            }
            let how = if best >= Fit::Same && ids.len() == 1 { "same" } else { "near" };
            let found = text[at[h.start]..at[h.end]].to_string();
            out.push(Found { ids, text: found, start: h.start, end: h.end, how });
            apart.extend((h.head == Some(Head::Word)).then_some(h.start));
        }
        out.sort_by_key(|f| f.start);
        (out, apart)
    }

    /// Only for the line on the screen: a name with the same sounds and vowels gets the spelling of the list, in the same
    /// alphabet. A near name, or one that fits two names of the list, stays as it was heard.
    pub fn write(&self, text: &str, lang: &str) -> String {
        self.write_with_map(text, lang).text
    }

    /// The same line, and where everything went: the positions of facts and doubts point into the text before it.
    pub fn write_with_map(&self, text: &str, lang: &str) -> Written {
        self.search(text, lang).write()
    }

    /// How the list writes a name that was found, when the line writes it in another way.
    fn other_spelling(&self, f: &Found, lang: &str) -> Option<&Row> {
        if f.how != "same" {
            return None;
        }
        let ur = usize::from(lang == "ur");
        let (f_ar, f_masks, f_slots) = (arabic_letters(&f.text), masks(&sound_list(&f.text)), slots(&f.text));
        let (f_bare, f_known) = (bare(&f.text, lang), known_words(&f.text));
        let f_key = (f_ar && ur == 1).then(|| urdu_names::Keys::of(&f.text));
        let mut best: Option<(&Row, (bool, f64))> = None;
        let sounds = |r: &Row| differences(&r.masks, &f_masks) == 0 || r.bare[ur] == f_bare || f_key.as_ref().is_some_and(|key| key.is(&r.key)) || (f_ar && one_name(&f_known, &r.known).is_some_and(|same| same.all(&r.known)));
        for r in self.rows.iter().filter(|r| r.id == f.ids[0] && r.ar == f_ar && sounds(r)) {
            if r.form == f.text {
                return None;
            }
            let same = one_name(&f_known, &r.known);
            if f_ar || same.is_some_and(|same| vowels_fit(&f_slots, &r.slots, Weak::Strict, r.person, same)) {
                // max(forms, key=_alike(o, f.text)): the first of the best. The letters of the line's language come first
                let x = (letters_of(&r.form, lang), alike(&r.bare[ur], &f_bare));
                if best.is_none_or(|(_, y)| x > y) {
                    best = Some((r, x));
                }
            }
        }
        // the same letters: only a hamza (امنة) or a space (بلولانترن) was left out, and the list writes the letters of this language
        let joined = |text: &str| fold(text, lang).replace(' ', "");
        let hamzas = |text: &str| text.chars().filter(|c| "أإآؤئء".contains(*c)).count();
        let left_out = |r: &Row| letters_of(&r.form, lang) && joined(&r.form) == joined(&f.text) && hamzas(&r.form) >= hamzas(&f.text);
        best.map(|(r, _)| r).filter(|r| !r.has_ar || r.bare[ur] != f_bare || left_out(r))
    }

    /// Doubts about names: the two ears differ, and at least one of them heard something from the list. Two names of the list
    /// always give one.
    pub fn compare(&self, ear1: &str, ear2: &str, lang: &str) -> Vec<Doubt> {
        self.search(ear1, lang).compare(&self.search(ear2, lang))
    }
}

/// A line and the names of the list in it, from one search ([`NameList::search`]).
#[derive(Clone, Debug)]
pub struct Searched<'t> {
    list: &'t NameList,
    text: &'t str,
    lang: &'t str,
    chars: Vec<char>,
    toks: Vec<Token>,
    found: Vec<Found>,
    /// Where a name starts that an engine wrote into the word before it: معديفيد is مع ديفيد.
    apart: Vec<usize>,
}

impl Searched<'_> {
    /// As [`NameList::find`] gives them.
    pub fn found(&self) -> &[Found] {
        &self.found
    }

    /// As [`NameList::write_with_map`].
    pub fn write(&self) -> Written {
        let mut out = Written { text: String::with_capacity(self.text.len()), changes: Vec::new() };
        let (mut from, mut len) = (0, 0); // the old text is copied up to `from`; the new one has `len` characters
        for f in &self.found {
            let (row, apart) = (self.list.other_spelling(f, self.lang), self.apart.contains(&f.start));
            if row.is_none() && !apart {
                continue;
            }
            out.text.extend(&self.chars[from..f.start]);
            let mut start = len + f.start - from;
            if apart {
                out.text.push(' ');
                out.changes.push(Change { from: (f.start, f.start), to: (start, start + 1) });
                start += 1;
            }
            (from, len) = (f.start, start);
            if let Some(row) = row {
                if self.lang == "ur" && row.has_ar {
                    out.text.extend(row.form.chars().map(urdu_letter));
                } else {
                    out.text.push_str(&row.form);
                }
                (from, len) = (f.end, start + row.len);
                out.changes.push(Change { from: (f.start, f.end), to: (start, len) });
            }
        }
        out.text.extend(&self.chars[from..]);
        out
    }

    /// As [`NameList::compare`]; this line is ear 1's.
    pub fn compare(&self, ear2: &Searched) -> Vec<Doubt> {
        self.differences(ear2).into_iter().map(|(doubt, _)| doubt).collect()
    }

    /// The doubts, each with whether a quiet check is enough: one ear has the name of the list and the other one nearly, and
    /// nothing says that it is another name.
    pub(crate) fn differences(&self, ear2: &Searched) -> Vec<(Doubt, bool)> {
        let (a, b) = (&self.toks, &ear2.toks);
        let words_a: Vec<&str> = a.iter().map(|t| t.word.as_str()).collect();
        let words_b: Vec<&str> = b.iter().map(|t| t.word.as_str()).collect();
        let (mut out, mut told) = (Vec::new(), Vec::new());
        let mut doubt = |one: Part, two: Part, quiet: bool| {
            let names = (one.name.map(|f| f.start), two.name.map(|f| f.start));
            if names != (None, None) {
                if told.contains(&names) {
                    return; // a name of several words that differs in two of them
                }
                told.push(names);
            }
            let quiet = quiet || one.name.zip(two.name).is_some_and(|(x, y)| nearly_agree(x, y, self.lang));
            out.push((Doubt::new("name", one.fact(), two.fact()), quiet));
        };
        for (tag, i1, i2, j1, j2) in SequenceMatcher::new(&words_a, &words_b).get_opcodes() {
            if tag == "equal" {
                continue;
            }
            let (one, two) = (inside(&a[i1..i2], &self.found), inside(&b[j1..j2], &ear2.found));
            if one.is_empty() && two.is_empty() {
                // no name of the list: two names that everybody knows are two people all the same
                let known = |toks: &[Token], r: Range<usize>| r.filter_map(|i| known_name(toks, i, self.lang)).collect::<Vec<_>>();
                let (one, two) = (known(a, i1..i2), known(b, j1..j2));
                let pairs = one.into_iter().zip(two.iter().cloned()).filter(|_| i2 - i1 == j2 - j1 || two.len() == 1);
                for ((x, at_x), (y, at_y)) in pairs.filter(|((x, _), (y, _))| two_people(x, y, self.lang)) {
                    doubt(Part::word(x, at_x), Part::word(y, at_y), false);
                }
                continue;
            }
            if one.is_empty() || two.is_empty() {
                // at most one ear has a name here, and the other one other words
                let (x, y) = (Part::first_of(&one, &a[i1..i2], &self.chars), Part::first_of(&two, &b[j1..j2], &ear2.chars));
                let (x, y) = (x.without_head(&y, b, &ear2.chars), y);
                let y = y.without_head(&x, a, &self.chars);
                if x.name.or(y.name).is_some() && !spelled_alike(&x.text, &y.text) {
                    match (x.like(&y, &a[i1..i2], self.lang), y.like(&x, &b[j1..j2], self.lang)) {
                        (Some(like), _) => doubt(like, y, true),
                        (_, Some(like)) => doubt(x, like, true),
                        _ => doubt(x, y, false),
                    }
                }
                continue;
            }
            // the names of both in their order; those before one that is the same are different names
            let (mut p, mut q) = (0, 0);
            while p < one.len() || q < two.len() {
                let (to_p, to_q) = next_same(&one[p.min(one.len())..], &two[q.min(two.len())..]);
                for k in 0..to_p.max(to_q) {
                    let x = one.get(p + k).filter(|_| k < to_p);
                    let y = two.get(q + k).filter(|_| k < to_q);
                    match (x, y) {
                        (Some(x), Some(y)) => doubt(Part::name(x), Part::name(y), false),
                        // the first name and the last name of one person are no other name
                        (Some(x), None) if !two.iter().any(|y| share_id(x, y)) => doubt(Part::name(x), Part::default(), false),
                        (None, Some(y)) if !one.iter().any(|x| share_id(x, y)) => doubt(Part::default(), Part::name(y), false),
                        _ => {}
                    }
                }
                (p, q) = (p + to_p + 1, q + to_q + 1);
            }
        }
        out
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn sounds_like_the_reference() {
        assert_eq!(sounds("Khalid"), ["x", "l", "d"]);
        assert_eq!(sounds("Khaled"), sounds("خالد"));
        assert_eq!(sounds("Muhammad"), ["m", "h", "m", "d"]);
        assert_eq!(sounds("Ahmad"), ["a", "h", "m", "d"]);
        assert_eq!(sounds("Almansouri"), ["m", "n", "s", "r"]);
        assert_eq!(sounds("ء"), Vec::<String>::new());
        assert_eq!(sounds("Al Mansoori"), sounds("المنصوري"));
    }

    /// `names.distance`, the whole number.
    fn distance(a: &[u64], b: &[u64]) -> usize {
        let mut row: Vec<usize> = (0..=b.len()).collect();
        for (i, &x) in a.iter().enumerate() {
            let mut prev = row[0];
            row[0] = i + 1;
            for (j, &y) in b.iter().enumerate() {
                let v = (row[j + 1] + 1).min(row[j] + 1).min(prev + usize::from(x & y == 0));
                (prev, row[j + 1]) = (row[j + 1], v);
            }
        }
        row[b.len()]
    }

    #[test]
    fn differences_count_sounds_up_to_two() {
        let m = |s: &str| masks(&sound_list(s));
        assert_eq!(differences(&m("Hamad"), &m("Hamdan")), 1);
        assert_eq!(differences(&m("Khalid"), &m("خالد")), 0);
        assert_eq!(differences(&m(""), &m("Hamdan")), 2);
        #[rustfmt::skip]
        let names = [
            "", "a", "Hamad", "Hamdan", "Hamadan", "Ahmad", "Mahmoud", "Khalid", "Khaldoun", "خالد", "Ali", "علي", "Sasha", "Tasha", "Qasim",
            "Kasim", "Ghassan", "Hassan", "Gibran", "Jibran", "Abdul Aziz", "عبد العزيز", "Abdul Aziza", "Mansour", "Mansoori", "Almas",
        ];
        for a in names {
            for b in names {
                assert_eq!(differences(&m(a), &m(b)), distance(&m(a), &m(b)).min(2), "{a} {b}");
            }
        }
    }

    #[test]
    fn a_form_in_the_letters_of_a_language() {
        let one = |id: &str, forms: &[&str]| NameIn {
            id: id.into(),
            kind: Some("person".into()),
            forms: forms.iter().map(|f| f.to_string()).collect(),
        };
        let list = NameList::new(&[one("both", &["Khalid", "خالد"]), one("latin", &["Khalid"]), one("arabic", &["خالد"])]);
        let has = |id: &str| ["ar-AE", "ur", "ur-Latn", "en", "fr", "hi"].map(|lang| list.has_form(id, lang));
        assert_eq!(has("both"), [true, true, true, true, true, false]);
        assert_eq!(has("latin"), [false, false, true, true, true, false]);
        assert_eq!(has("arabic"), [true, true, false, false, false, false]);
        assert!(!list.has_form("nobody", "en"));
    }

    #[test]
    fn bare_drops_al_before_two_letters() {
        let s = |v: Vec<char>| v.into_iter().collect::<String>();
        assert_eq!(s(bare("خالد المنصوري", "ar")), "خالدمنصوري");
        assert_eq!(s(bare("ال ab", "ar")), "الab");
        assert_eq!(s(bare("الب", "ar")), "الب");
        assert_eq!(s(bare("الشارقة", "ar")), "شارقه");
    }

    /// Every slot of a name as "sound:vowels".
    fn read(name: &str) -> String {
        let one = |s: &Slot| format!("{}:{}", s.sound, String::from_utf8_lossy(s.vowels()));
        slots(name).iter().map(one).collect::<Vec<_>>().join(" ")
    }

    #[test]
    fn vowels_stand_in_the_slot_of_their_consonant() {
        assert_eq!(read("Khulood"), "x:u l:U d:");
        assert_eq!(read("Leila"), "l:ei l:a"); // `sounds` counts the l once
        assert_eq!(read("Aisha"), "a:ai S:a");
        assert_eq!(read("Dawood"), read("Daoud"));
        assert_eq!(read("Nayeem"), read("Naeem"));
        assert_eq!(read("Siddiqui"), "s:i d:i qk:i");
        assert_eq!(read("André"), read("Andre"));
        assert_eq!(read("Al Mansoori"), "m:a n: s:U r:i");
        assert_eq!(read("ليلى"), "l:i l:a");
        assert_eq!(read("خالد"), "x:a l: d:");
        assert_eq!(read("نورة"), "n:u r:a");
        assert_eq!(read(""), "");
        assert_eq!(read("ء 7 -"), "");
    }

    /// The slots and the sounds are read by the same steps: a slot more only where a consonant comes back after a vowel.
    #[test]
    fn slots_and_sounds_agree() {
        for name in ["Khalil", "Muhammad Usman", "Abdul Aziz Al Lulu", "عبد العزيز", "Bilal", "Sasse", "Yahya", "x"] {
            let written: Vec<&str> = slots(name).iter().filter(|s| s.place & AGAIN == 0).map(|s| s.sound).collect();
            assert_eq!(written, sound_list(name), "{name}");
        }
    }

    #[test]
    fn a_long_row_of_vowels_is_cut() {
        assert!(slots("Kaeiouaeiouaeioum").iter().all(|s| s.len <= MOST));
        assert_eq!(read("Noooooora"), "n:U r:a");
        assert_eq!(read("Neeeeema"), "n:I m:a");
    }

    #[test]
    fn a_possessive_is_no_part_of_the_name() {
        let ends = ["Khalid's", "Khalid’s", "KHALID'S", "Khalids", "Barlow", "'s", "s", "", "James'", "خالد's"].map(possessive);
        assert_eq!(ends, [2, 2, 2, 0, 0, 2, 0, 0, 0, 2]);
    }

    #[test]
    fn a_name_is_asked_for_word_by_word() {
        let keys =
            |name: &str| name_keys(name).into_iter().map(|(key, alone)| format!("{key}/{alone}")).collect::<Vec<_>>().join(" ");
        assert_eq!(keys("Khalid Al Mansoori"), "khalid/khalid mansoori/mansoori");
        assert_eq!(keys("Abdul Qadir Khan"), "abdulqadir/qadir khan/khan");
        assert_eq!(keys("Abdelqadir"), "abdulqadir/qadir");
        assert_eq!(keys("Abdullah"), keys("Abdallah"));
        assert_eq!(keys("عبد القادر"), keys("عبدالقادر"));
        assert_eq!(keys("خالد المنصوري"), "خالد/خالد منصوري/منصوري");
        assert_eq!(keys("Abdul"), "");
        assert_eq!(keys("7 -"), "");
    }

    #[test]
    fn the_table_tells_one_name_from_two() {
        let ask = |a: &str, b: &str| one_name(&known_words(a), &known_words(b)).map(|w| w.0);
        assert_eq!(ask("Salem", "Saleem"), None);
        assert_eq!(ask("Khalid Haddad", "Khaled Hadad"), Some(1)); // the first word; it does not say of the second
        assert_eq!(ask("Usman", "عثمان"), Some(1));
        assert_eq!(ask("Khalid", "Khalid Haddad"), Some(0));
        let many = "Khalid ".repeat(70);
        assert_eq!(ask(&many, &many), Some(u64::MAX));
    }

    type Range = (usize, usize);

    fn written(changes: &[(Range, Range)]) -> Written {
        Written { text: String::new(), changes: changes.iter().map(|&(from, to)| Change { from, to }).collect() }
    }

    #[test]
    fn a_place_moves_with_the_names_before_it() {
        // "call Khaled Mansouri at 5": 5..20 became "Khalid Al Mansoori", 5..23
        let w = written(&[((5, 20), (5, 23))]);
        assert_eq!(w.place(0, 4), (0, 4)); // before
        assert_eq!(w.place(0, 5), (0, 5)); // up to the name
        assert_eq!(w.place(21, 23), (24, 26)); // after
        assert_eq!(w.place(20, 21), (23, 24)); // from the end of the name
        assert_eq!(w.place(5, 20), (5, 23)); // the name
        assert_eq!(w.place(12, 14), (5, 23)); // inside
        assert_eq!(w.place(3, 6), (3, 23)); // across the start
        assert_eq!(w.place(19, 23), (5, 26)); // across the end
        assert_eq!(w.place(0, 25), (0, 28)); // around
        // empty ranges, and ranges no line has
        assert_eq!(w.place(5, 5), (5, 5));
        assert_eq!(w.place(20, 20), (23, 23));
        assert_eq!(w.place(23, 4), (26, 26));
        assert_eq!(w.place(100, usize::MAX), (103, usize::MAX));
    }

    #[test]
    fn a_place_between_two_names() {
        // the first name grows by one, the second shrinks by two
        let w = written(&[((0, 5), (0, 6)), ((9, 15), (10, 14))]);
        assert_eq!(w.place(0, 5), (0, 6));
        assert_eq!(w.place(6, 8), (7, 9)); // between
        assert_eq!(w.place(5, 9), (6, 10)); // from one to the other
        assert_eq!(w.place(4, 10), (0, 14)); // touches both
        assert_eq!(w.place(15, 18), (14, 17)); // after both
        assert_eq!(written(&[]).place(3, 7), (3, 7));
    }
}
