//! Names in a caption line: the people, companies, places and products of this call. A name is
//! found by its sounds (Khalid, Khaled and خالد all give x-l-d) and its vowels, written the way the list writes it (only
//! on the screen), and compared between the two ears. The list never decides what was said; it only knows how a name is
//! written.
//!
//! - `same`: the same sounds, and vowels that fit. The window may write it the way the list writes it.
//! - `near`: a sound is different (Hamad / Hamdan) or a vowel (Khulood / Khalid), or the name fits two names of the list.
//!   Never changed quietly.
//!
//! Vowels: one name is written with many vowels (Mohammed, Muhammad), and other vowels make another name (Hamid, Hamad).
//! The vowels after each consonant are compared one by one:
//! - i, y and ee are one vowel, and so are o, u, oo and ou. An e is a weak vowel: Ahmed is Ahmad, Khaled is Khalid.
//! - The second vowel of a word of three consonants tells names apart (Hamad, Hamid, Humaid; Rashid, Rasheed, Rashad), so
//!   there an e stands for i only, and a vowel is not left out. Only a helping a may come and go: Fahd, Fahad.
//! - A vowel at the end counts: Karim is not Karima.
//! - Arabic letters write the long vowels only: خالد fits Khalid, خلود does not.
//! - What a name sounds like an ordinary word may be too (Walid, valid): see [`ORDINARY`].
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
use std::collections::HashSet;

use unicode_normalization::char::decompose_canonical;

use crate::difflib::SequenceMatcher;
use crate::key_facts::{Doubt, Fact, language};
use crate::text::{Token, arabic_letters, fold, is_decimal, is_space, is_word_letter, slice, tokens_of};
use crate::value::{Value, py_round};

/// One name of the list, as the person's page gives it.
#[derive(Clone, Debug, PartialEq)]
pub struct NameIn {
    pub id: String,
    /// person, company, place, product. Only "person" changes anything: people are also called by one of their names.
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
#[derive(Clone, Debug, PartialEq, Eq)]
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

    /// One position of the old text in the new one. Inside a changed name: both ends of the new name.
    fn moved(&self, at: usize) -> (usize, usize) {
        match self.changes.iter().rev().find(|c| c.from.0 < at) {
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

/// The letters of the words already seen in one call: folding is the slow part of `sounds`, and the pieces of a line
/// share their words. A word's letters depend on the word alone, so this changes nothing.
type Memo = std::collections::HashMap<Vec<char>, (bool, Vec<char>)>;

/// One step through a word: the sound it makes ("" for none) and the vowel letters it writes.
struct Step<'w> {
    sound: &'static str,
    vowels: &'w [char],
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
        let vowel = match one {
            'u' if i > 0 && w[i - 1] == 'q' && matches!(w.get(i + 1), Some('e' | 'i')) => false, // Siddiqui
            'a' | 'e' | 'i' | 'o' | 'u' => latin,
            'y' | 'w' => latin && !first,
            'ا' | 'و' | 'ي' => !first,
            'ه' => last, // ة and ه at the end are an a
            _ => false,
        };
        each(Step { sound, vowels: if vowel { &w[i..i + step] } else { &[] }, first });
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

/// The words of a name in small letters, without vowel marks and without al, el, bin, ibn and بن.
fn each_word(name: &str, mut each: impl FnMut(&[char])) {
    // re.sub(r"[\u064b-\u0652\u0640\u0670'’]", "", name.lower()).replace("-", " ")
    let mut chars: Vec<char> = Vec::with_capacity(name.len());
    lower_chars(name, |c| match c {
        '\u{064b}'..='\u{0652}' | '\u{0640}' | '\u{0670}' | '\'' | '\u{2019}' => {}
        '-' => chars.push(' '),
        _ => chars.push(c),
    });
    let mut i = 0;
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
        let word = &chars[from..i];
        if !["al", "el", "bin", "ibn", "بن"].iter().any(|s| is_word(word, s)) {
            each(word);
        }
    }
}

/// `names.sounds` as table strings, with the letters of words already seen taken from `memo`.
fn sounds_with(name: &str, mut memo: Option<&mut Memo>) -> Vec<&'static str> {
    let mut out = Vec::new();
    each_word(name, |word| match memo.as_deref_mut() {
        Some(memo) => match memo.get(word) {
            Some((latin, w)) => word_sounds(*latin, w, &mut out),
            None => {
                let (latin, w) = word_letters(word);
                word_sounds(latin, &w, &mut out);
                memo.insert(word.to_vec(), (latin, w));
            }
        },
        None => {
            let (latin, w) = word_letters(word);
            word_sounds(latin, &w, &mut out);
        }
    });
    out
}

fn sound_list(name: &str) -> Vec<&'static str> {
    sounds_with(name, None)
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

/// `names.distance`: how many sounds are different. A sound replaces another for free when they share a letter.
fn distance(a: &[u64], b: &[u64]) -> usize {
    let mut small = [0usize; 48];
    let mut big;
    let row: &mut [usize] = if b.len() < small.len() {
        &mut small[..=b.len()]
    } else {
        big = vec![0usize; b.len() + 1];
        &mut big
    };
    for (j, r) in row.iter_mut().enumerate() {
        *r = j;
    }
    for (i, &x) in a.iter().enumerate() {
        let mut prev = row[0];
        row[0] = i + 1;
        for (j, &y) in b.iter().enumerate() {
            let v = (row[j + 1] + 1).min(row[j] + 1).min(prev + usize::from(x & y == 0));
            prev = row[j + 1];
            row[j + 1] = v;
        }
    }
    row[b.len()]
}

// ---------------------------------------------------------------- vowels

/// More vowels than any name writes after one consonant; the rest of a longer row is left out.
const MOST: usize = 6;

/// The vowels a name writes after one consonant, and where that is. The vowel that starts a word stands in a slot of its
/// own, with the sound "a". A consonant that comes back after a vowel (Leila, Khalil) has its own slot, although `sounds`
/// counts it once.
#[derive(Clone, Copy, Debug)]
struct Slot {
    sound: &'static str,
    /// a, e, i (i, y), I (ee: a long i), j (an i that is always short), o, u, U (oo, ou, ow), A (a long a), * (any).
    /// From Arabic letters: a (ا), i (ي), u (و).
    vowels: [u8; MOST],
    len: usize,
    place: u8,
    /// The consonant is written twice: Hammad.
    double: bool,
}

/// Where a slot stands (`Slot::place`).
mod place {
    /// The same consonant again after a vowel: the second l of Leila.
    pub const AGAIN: u8 = 1;
    /// The vowel that starts the word.
    pub const FIRST: u8 = 2;
    /// After the last consonant.
    pub const END: u8 = 4;
    /// Before the last consonant, when no vowel follows it.
    pub const LAST: u8 = 8;
    /// In a word of one or two consonants.
    pub const SHORT: u8 = 16;
    /// The second vowel of a word of three consonants, after a or e. It tells Hamad, Hamid and Humaid apart.
    pub const MIDDLE: u8 = 32;
    /// A helping a may stand here: Fahd, Fahad; Zahra, Zahara. Never after a double consonant: Nassar is not Nasr.
    pub const HELP: u8 = 64;
    /// After a consonant with u or o: Yousef, Yusuf.
    pub const AFTER_U: u8 = 128;
}
use place::{AFTER_U, AGAIN, END, FIRST, HELP, LAST, MIDDLE, SHORT};

/// Names whose second vowel is a long i, however it is written: Amir (Ameer), Salim, Samir. Amer, Salem and Samer are
/// other people.
const LONG_I: [&str; 3] = ["amr", "slm", "smr"];
/// Names whose i is short: Adil, Hafiz, Hamid, Majid, Nasir, Qadir, Rashid, Shahid, Zahir. With ee they are other people:
/// Adeel, Hafeez, Hameed.
const SHORT_I: [&str; 9] = ["adl", "hfz", "hmd", "mjd", "nsr", "qdr", "rSd", "Shd", "zhr"];

impl Slot {
    fn new(sound: &'static str, place: u8) -> Self {
        Slot { sound, vowels: [0; MOST], len: 0, place, double: false }
    }

    fn vowels(&self) -> &[u8] {
        &self.vowels[..self.len]
    }

    fn set(&mut self, vowel: u8) {
        (self.vowels[0], self.len) = (vowel, 1);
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

/// The vowels of a name, one slot for each consonant that is written.
fn slots(name: &str) -> Vec<Slot> {
    let mut out: Vec<Slot> = Vec::new();
    each_word(name, |word| {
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
                    _ => out.push(Slot::new(step.sound, if again { AGAIN } else { 0 })),
                }
            }
            if !step.sound.is_empty() || step.vowels.is_empty() {
                before = None;
            }
            if let Some(slot) = out[from..].last_mut() {
                for &c in step.vowels {
                    slot.add(c, before);
                    before = Some(c);
                }
            }
        });
        finish_word(&mut out[from..], latin);
    });
    out
}

/// What only the whole word can tell: the vowels of a few names, and where every slot stands.
fn finish_word(word: &mut [Slot], latin: bool) {
    let reads = |slots: &[Slot], sounds: &str| {
        slots.len() >= sounds.len() && slots.iter().zip(sounds.chars()).all(|(s, c)| s.sound.contains(c))
    };
    let mut from = 0;
    if reads(word, "abdl") {
        word[2].set(b'*'); // Abdullah, Abdallah, Abdelaziz
        if word.len() > 4 {
            from = 4; // Abdulqadir: Qadir is a name of its own
        }
    }
    let n = word.len() - from;
    let after_a = n > 0 && matches!(word[from].vowels(), b"a" | b"e");
    if let [one, two, three] = &word[from..] {
        let name = &word[from..];
        let vowel = match (one.vowels(), two.vowels()) {
            (b"a", _) if three.vowels() == b"a" && reads(name, "ftm") => Some(b'*'), // Fatima, Fatma
            (_, b"i") if latin && after_a && LONG_I.iter().any(|s| reads(name, s)) => Some(b'I'),
            (_, b"i") if latin && after_a && SHORT_I.iter().any(|s| reads(name, s)) => Some(b'j'),
            (b"" | b"a", b"a") if (two.double || !latin) && reads(name, "hmd") => Some(b'A'), // Hammad, حماد
            _ => None,
        };
        if let Some(vowel) = vowel {
            word[from + 1].set(vowel);
        }
    }
    let last = word.len().saturating_sub(1);
    let closed = word.last().is_some_and(|s| s.len == 0);
    for k in 0..word.len() {
        let before: &[u8] = if k > 0 { word[k - 1].vowels() } else { b"" };
        let (after_ae, after_u) = (matches!(before, b"a" | b"e"), matches!(before, b"u" | b"o" | b"U"));
        let slot = &word[k];
        let last_vowel = k >= from && k + 1 == last && closed;
        let middle = n == 3 && k == from + 1 && after_a;
        let help = (middle && last_vowel && word[from].sound != "a" && !slot.double) || (slot.sound == "h" && after_ae && k < last);
        let mut place = slot.place;
        for (here, flag) in [
            (k == 0 && slot.sound == "a", FIRST),
            (k >= from && k == last, END),
            (last_vowel, LAST),
            (k >= from && n < 3, SHORT),
            (middle, MIDDLE),
            (help, HELP),
            (after_u, AFTER_U),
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
        b'I' | b'j' => b'i',
        b'o' | b'U' => b'u',
        v => v,
    }
}

/// What an e may stand for.
#[derive(Clone, Copy, PartialEq)]
enum Weak {
    /// What it stands for in one name with two spellings.
    Strict,
    /// Also ee, as the second vowel: Salem, Saleem.
    Long,
    /// Any vowel: Hamed is perhaps Hamid and perhaps Hamad.
    Any,
}

/// Do the vowels after one consonant fit, in two names in Latin letters? `seam`: after this consonant another word of a
/// company, place or product follows.
fn fits(x: &Slot, y: &Slot, weak: Weak, seam: bool) -> bool {
    if (x.place ^ y.place) & AGAIN != 0 {
        return false;
    }
    let (mut v, mut w) = (x.vowels(), y.vowels());
    if v == w || v == b"*" || w == b"*" {
        return true;
    }
    if v.len() > w.len() || (v.len() == w.len() && w == b"e") {
        (v, w) = (w, v); // v is the shorter one, or the e
    }
    let at = |place: u8| (x.place | y.place) & place != 0;
    let both_at = |place: u8| x.place & y.place & place != 0;
    let kinds = |v: &[u8]| {
        let mut out = [0; MOST];
        out.iter_mut().zip(v).for_each(|(k, &c)| *k = kind(c));
        out
    };
    let (a, b) = (kinds(v), kinds(w));
    let (a, b) = (&a[..v.len()], &b[..w.len()]);
    let short_i = matches!(a, b"i" | b"e");
    let ai = |v: &[u8]| matches!(v, b"ai" | b"ei" | b"ae");
    match (v, w) {
        // a vowel in one of the names only
        (b"", _) => (w == b"a" && both_at(HELP)) || (seam && at(END) && matches!(w, b"a" | b"e")), // Nora Trading
        (b"j", b"I") | (b"I", b"j") => false,                                                   // Rashid, Rasheed
        (b"o", b"u" | b"U") | (b"u" | b"U", b"o") if both_at(SHORT) && both_at(LAST) => false,  // Ross, Russ
        (b"e", &[vowel]) => match kind(vowel) {
            _ if at(END) => false, // Marie, Maria
            _ if weak == Weak::Any => true,
            k if at(FIRST) => k == b'i', // Ehsan, Ihsan, and not Ahsan
            k if at(MIDDLE) => k == b'i' && (vowel != b'I' || weak == Weak::Long),
            k if at(SHORT) => k == b'i' && !at(LAST),
            b'u' => both_at(AFTER_U),
            _ => true,
        },
        (_, &[_]) => a == b,
        _ if a.len() == b.len() => {
            let e = |p: u8, q: u8| p == b'e' && matches!(q, b'a' | b'i');
            if at(FIRST) {
                a == b || (ai(a) && ai(b) && a[0] == b[0]) // Aiman is not Eiman
            } else if at(END | SHORT) {
                a == b || (ai(a) && ai(b)) // Leila, Layla
            } else {
                a.iter().zip(b).all(|(&p, &q)| p == q || e(p, q) || e(q, p))
            }
        }
        _ => match b {
            b"au" => a == b"u" && v != b"u" && !(at(SHORT) && at(LAST)), // Tawfiq, Tofiq; not Saud, Sood
            b"ei" if short_i => at(FIRST) || if at(END) { a == b"i" } else { !at(LAST | SHORT) }, // Eisa, Isa
            b"ai" if short_i => !at(FIRST | END | LAST | SHORT), // Sulaiman, Suliman; not Umair, Umar
            b"aie" => matches!(a, b"ai" | b"ae") && (at(FIRST) || !at(LAST | END)), // Ayesha, Aisha; not Zayed, Zaid
            b"eia" => a == b"ia", // Zeyad, Ziad
            _ => false,
        },
    }
}

/// Two names in Latin letters whose sounds are the same: do all their vowels fit?
fn vowels_fit(x: &[Slot], y: &[Slot], weak: Weak, person: bool) -> bool {
    x.len() == y.len() && x.iter().zip(y).enumerate().all(|(k, (p, q))| fits(p, q, weak, !person && k + 1 < x.len()))
}

/// The same for a name in Latin letters and one in Arabic letters, which write the long vowels only. With one or two
/// consonants a long vowel must prove it: ليلى is Leila, and هنا (here) is not Hana.
fn vowels_fit_arabic(latin: &[Slot], arabic: &[Slot]) -> bool {
    let n = latin.len();
    if n != arabic.len() {
        return false;
    }
    let mut proof = n >= 3;
    for (k, (x, y)) in latin.iter().zip(arabic).enumerate() {
        let (v, w) = (x.vowels(), y.vowels());
        let at = |place: u8| x.place & place != 0;
        if (x.place ^ y.place) & AGAIN != 0 {
            return false;
        }
        if v == b"*" || w == b"*" {
            continue;
        }
        // from the end: of two vowels the last one is long
        let (mut left, mut found) = (w.len(), false);
        for &c in v.iter().rev() {
            let written = left > 0
                && match (c, w[left - 1]) {
                    (b'j', _) => false,
                    (b'e', b'i') => v.len() > 1 || !at(LAST), // Seif; not Salem (سليم)
                    (c, long) => c == long || kind(c) == long,
                };
            if written {
                (left, found) = (left - 1, true);
            } else if matches!(c, b'I' | b'U' | b'A')
                || (v.len() > 1 && !found && (kind(c) == b'i' || kind(c) == b'u' || (at(SHORT) && at(LAST))))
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
            if at(MIDDLE) && matches!(v, b"i" | b"e" | b"j") != after_long_a {
                return false; // Hamid is not حمد, Rashad is not راشد
            }
            // Salama and Ammar write their long a, Hassan has none
            let hassan = x.sound == "s" && latin[k - 1].sound == "h";
            if n == 3 && k == 1 && v == b"a" && (latin[2].len > 0 || (x.double && !hassan)) {
                return false;
            }
        }
    }
    proof
}

/// One name in two spellings: Khaled and Khalid. Never true for two Arabic words: their letters tell names apart.
fn spelled_alike(one: &str, two: &str, weak: Weak) -> bool {
    let (one_ar, two_ar) = (arabic_letters(one), arabic_letters(two));
    if one.is_empty() || two.is_empty() || (one_ar && two_ar) {
        return false;
    }
    let sounds = sound_list(one);
    if sounds.is_empty() || sounds != sound_list(two) {
        return false;
    }
    let (x, y) = (slots(one), slots(two));
    if one_ar {
        vowels_fit_arabic(&y, &x)
    } else if two_ar {
        vowels_fit_arabic(&x, &y)
    } else {
        vowels_fit(&x, &y, weak, true)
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

// ---------------------------------------------------------------- ordinary words

/// Ordinary English words that sound exactly like a first or a family name: valid (Walid), thing (Singh), an (Ann), but
/// (Butt), same (Sameh). In small letters or at the start of a sentence they are no name in another spelling. Sorted.
/// Found by reading the words of everyday calls against a long list of names.
#[rustfmt::skip]
const ORDINARY: [&str; 169] = [
    "about", "alike", "always", "an", "any", "areas", "auto", "back", "bags", "bar", "bare", "bars", "being", "below",
    "bite", "blank", "body", "book", "boot", "boys", "broke", "brown", "buddy", "but", "buyer", "caller", "calm",
    "car", "care", "carry", "cart", "ceiling", "cent", "channel", "check", "close", "cloud", "colon", "data", "deny",
    "done", "down", "edit", "else", "fail", "feel", "fill", "fires", "flow", "for", "four", "free", "fun", "games",
    "graph", "gray", "grey", "growth", "hand", "has", "heater", "hence", "her", "hero", "hidden", "holes", "home",
    "hook", "hope", "hour", "in", "inner", "july", "just", "keep", "kilo", "lack", "lean", "less", "letter", "line",
    "lock", "long", "look", "loop", "make", "man", "manual", "many", "march", "mark", "merge", "meter", "miles",
    "min", "mode", "money", "more", "mother", "mouse", "nine", "non", "nor", "offer", "okay", "on", "open", "ours",
    "out", "own", "pack", "paying", "pen", "pick", "polish", "price", "relay", "rely", "roof", "root", "rows", "sad",
    "said", "sale", "same", "saying", "seed", "seek", "seem", "seen", "sender", "sent", "shell", "shown", "sick",
    "sink", "slide", "son", "soon", "sooner", "sorry", "star", "storm", "stuck", "summer", "sun", "sunny", "tall",
    "thank", "thing", "tone", "took", "town", "tray", "tree", "try", "tune", "valid", "vector", "waiting", "wallet",
    "ways", "web", "why", "will", "winter", "won", "wood", "young",
];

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
    /// The list writes this name in both alphabets (`id_ in self.both`).
    both: bool,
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
}

/// A piece of the line (1 to 4 tokens), prepared once for all the forms. Its bare letters and its vowels are read only when
/// a form needs them.
struct Piece<'a> {
    text: &'a str,
    ar: bool,
    masks: Vec<u64>,
    spaces: usize,
    lang: &'a str,
    /// The line has words with a capital first letter, so its names have one too.
    capitals: bool,
    /// It stands inside a sentence, where only a name has a capital.
    inside: bool,
    bare: OnceCell<Vec<char>>,
    slots: OnceCell<Vec<Slot>>,
    may_be_name: OnceCell<bool>,
}

impl Piece<'_> {
    fn bare(&self) -> &[char] {
        self.bare.get_or_init(|| bare(self.text, self.lang))
    }

    fn slots(&self) -> &[Slot] {
        self.slots.get_or_init(|| slots(self.text))
    }

    /// Whether Latin letters that are not the list's own may be a name: not a word in small letters among words with
    /// capitals, and not an ordinary word.
    fn may_be_name(&self) -> bool {
        *self.may_be_name.get_or_init(|| {
            let capital = self.text.chars().any(char::is_uppercase);
            if !capital && self.capitals {
                return false;
            }
            (capital && self.inside) || ORDINARY.binary_search(&lower(self.text).as_str()).is_err()
        })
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
}

/// `[\d.,،؛:!?؟]`: a piece of a name never holds these.
fn stops_name(c: char) -> bool {
    is_decimal(c) || matches!(c, '.' | ',' | '\u{060c}' | '\u{061b}' | ':' | '!' | '?' | '\u{061f}')
}

/// One of the words has a single letter: "a bid" is not Abid.
fn has_initial(text: &str) -> bool {
    text.split(is_space).any(|w| w.chars().count() == 1)
}

/// Khalid, and not khalid, I or SAR.
fn starts_with_capital(word: &str) -> bool {
    let mut c = word.chars();
    c.next().is_some_and(char::is_uppercase) && c.next().is_some_and(char::is_lowercase)
}

/// The words that differ, and the listed name they belong to (`names._part`).
struct Part<'f> {
    text: String,
    name: Option<&'f Found>,
    start: usize,
}

fn part<'f>(chars: &[char], toks: &[Token], found: &'f [Found]) -> Part<'f> {
    let (Some(first), Some(last)) = (toks.first(), toks.last()) else {
        return Part { text: String::new(), name: None, start: 0 };
    };
    let (start, end) = (first.start, last.end);
    match found.iter().find(|f| f.start < end && f.end > start) {
        Some(name) => Part { text: name.text.clone(), name: Some(name), start: name.start },
        None => Part { text: slice(chars, start, end), name: None, start },
    }
}

impl Part<'_> {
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
    /// `by_len[k]`: (row, letters of its first sound) of the forms with k sounds, in list order. A piece is only
    /// compared with the forms that have one sound more or less, or as many (`_match` drops all others at once).
    by_len: Vec<Vec<(usize, u64)>>,
}

impl NameList {
    pub fn new(names: &[NameIn]) -> Self {
        let mut forms: Vec<(String, String, bool, bool)> = Vec::new(); // id, written form, in Arabic letters?, a person?
        for n in names {
            for form in &n.forms {
                // re.split(r"[\s\-]+", form), empty words dropped
                let words: Vec<&str> = form.split(|c: char| is_space(c) || c == '-').filter(|w| !w.is_empty()).collect();
                let (ar, person) = (arabic_letters(form), n.kind.as_deref() == Some("person"));
                forms.push((n.id.clone(), form.clone(), ar, person));
                if person && words.len() > 1 {
                    // people say the first or the last name alone
                    for (k, w) in words.iter().enumerate() {
                        if !SMALL.contains(&lower(w).as_str()) && sound_list(w).len() >= 3 {
                            let alone = if k > 0 && matches!(lower(words[k - 1]).as_str(), "al" | "el") {
                                format!("{} {}", words[k - 1], w)
                            } else {
                                w.to_string()
                            };
                            forms.push((n.id.clone(), alone, ar, person));
                        }
                    }
                }
            }
        }
        let arabic: HashSet<&str> = forms.iter().filter(|f| f.2).map(|f| f.0.as_str()).collect();
        let other: HashSet<&str> = forms.iter().filter(|f| !f.2).map(|f| f.0.as_str()).collect();
        let rows: Vec<Row> = forms
            .iter()
            .map(|(id, form, ar, person)| Row {
                id: id.clone(),
                form: form.clone(),
                ar: *ar,
                has_ar: arabic_letters(form),
                both: arabic.contains(id.as_str()) && other.contains(id.as_str()),
                masks: masks(&sound_list(form)),
                bare: [bare(form, "ar"), bare(form, "ur")],
                len: form.chars().count(),
                spaces: form.chars().filter(|&c| c == ' ').count(),
                words: form.split(is_space).filter(|w| !w.is_empty()).count(),
                initial: has_initial(form),
                slots: slots(form),
                person: *person,
            })
            .collect();
        let mut by_len: Vec<Vec<(usize, u64)>> = Vec::new();
        for (r, row) in rows.iter().enumerate() {
            if let Some(&first) = row.masks.first() {
                let k = row.masks.len();
                if by_len.len() <= k {
                    by_len.resize(k + 1, Vec::new());
                }
                by_len[k].push((r, first)); // a form with no sounds never matches (n == 0)
            }
        }
        NameList { rows, by_len }
    }

    /// `NameList._match`: how well a piece of the line fits a form, and how alike the letters are. None: another word.
    fn matches(&self, piece: &Piece, row: &Row, ur: usize) -> Option<(Fit, f64)> {
        let (p, f) = (&piece.masks, &row.masks);
        let n = p.len().min(f.len());
        if n == 0 || p.len().abs_diff(f.len()) > 1 || p[0] & f[0] == 0 {
            return None; // a misheard name nearly always keeps its first sound
        }
        if piece.ar != row.ar && row.both {
            return None; // compare like with like when the list has both alphabets
        }
        if piece.ar != row.ar {
            let fit = match distance(p, f) {
                0 if piece.ar && vowels_fit_arabic(&row.slots, piece.slots()) => Fit::Same,
                0 if !piece.ar && vowels_fit_arabic(piece.slots(), &row.slots) => Fit::Same,
                0 if n >= 3 => Fit::Near,
                1 if n >= 5 => Fit::Near,
                _ => return None,
            };
            return Some((fit, 0.5));
        }
        // one, two = _bare(piece, lang), _bare(form, lang)
        let two = row.bare[ur].as_slice();
        if piece.ar {
            if n <= 2 {
                return (piece.text == row.form).then_some((Fit::Exact, 1.0)); // short names: علي (Ali) is not على (on)
            }
            // Arabic letters write the long vowels: سليم is not سلام
            let one = piece.bare();
            if one == two {
                return Some((Fit::Exact, 1.0));
            }
            return (n >= 4 && distance(p, f) <= 1 && alike(one, two) >= 0.85).then(|| (Fit::Near, alike(one, two)));
        }
        let d = distance(p, f);
        if d > 1 || (piece.spaces > 0 && !row.initial && has_initial(piece.text)) {
            return None;
        }
        let one = piece.bare();
        if d == 0 && one == two {
            return Some((Fit::Exact, 1.0));
        }
        if !piece.may_be_name() || (n <= 2 && d > 0) {
            return None;
        }
        let x = alike(one, two);
        if d > 0 {
            return (x >= 0.7 && piece.spaces == row.spaces).then_some((Fit::Near, x));
        }
        if n > 2 && x < 0.6 {
            return None;
        }
        let fit = if vowels_fit(piece.slots(), &row.slots, Weak::Strict, row.person) {
            Fit::Same
        } else if vowels_fit(piece.slots(), &row.slots, Weak::Any, row.person) {
            Fit::Maybe
        } else {
            Fit::Near
        };
        if n > 2 {
            return Some((fit, x));
        }
        // short names have little to go by: nearly the same letters, or the same sounds and vowels in a word that is
        // written as a name and has two consonants (Leila, Layla)
        let as_name = fit == Fit::Same && row.slots.len() > 1 && piece.written_as_name() && piece.spaces == row.spaces;
        let same_sounds = || piece.slots().iter().map(|s| s.sound).eq(row.slots.iter().map(|s| s.sound));
        ((row.len >= 5 && x >= 0.9) || (as_name && same_sounds())).then_some((fit, x))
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

    /// The listed names in a line, in the order of the line.
    pub fn find(&self, text: &str, lang: &str) -> Vec<Found> {
        let lang = language(lang);
        let chars: Vec<char> = text.chars().collect();
        let mut at: Vec<usize> = text.char_indices().map(|(b, _)| b).collect(); // byte offset of each character
        at.push(text.len());
        let toks = tokens_of(&chars, lang);
        let ur = usize::from(lang == "ur");
        // Roman Urdu is often written without capitals, its names too
        let capitals = lang != "ur-Latn" && toks.iter().any(|t| starts_with_capital(&t.text));
        let mut memo = Memo::new();
        let (mut hits, mut near_rows): (Vec<Hit>, Vec<usize>) = (Vec::new(), Vec::new());
        for k in 0..toks.len() {
            let inside = k > 0 && !toks[k].gap.contains(['.', '!', '?', ':', '\u{061f}', '\u{06d4}', '\n']);
            for size in 1..=4.min(toks.len() - k) {
                let (start, end) = (toks[k].start, toks[k + size - 1].end);
                if chars[start..end].iter().any(|&c| stops_name(c)) {
                    break;
                }
                let text = &text[at[start]..at[end]];
                let masks = masks(&sounds_with(text, Some(&mut memo)));
                let Some(&first) = masks.first() else {
                    continue; // no sounds: no form matches (n == 0)
                };
                // the forms that pass _match's first test (sound counts, first sound), in list order
                near_rows.clear();
                for count in masks.len() - 1..=masks.len() + 1 {
                    if let Some(rows) = self.by_len.get(count) {
                        near_rows.extend(rows.iter().filter(|(_, m)| m & first != 0).map(|&(r, _)| r));
                    }
                }
                if near_rows.is_empty() {
                    continue;
                }
                near_rows.sort_unstable();
                let piece = Piece {
                    text,
                    ar: arabic_letters(text),
                    masks,
                    spaces: text.matches(' ').count(),
                    lang,
                    capitals,
                    inside,
                    bare: OnceCell::new(),
                    slots: OnceCell::new(),
                    may_be_name: OnceCell::new(),
                };
                for &r in &near_rows {
                    let row = &self.rows[r];
                    if let Some((fit, x)) = self.matches(&piece, row, ur) {
                        let rank = (i64::from(fit < Fit::Same), -(row.words as i64), -py_round(x, 2));
                        hits.push(Hit { rank, fit, start, end, row: r });
                    }
                }
            }
        }
        let mut order: Vec<&Hit> = hits.iter().collect();
        order.sort_by(|x, y| rank_order(&x.rank, &y.rank)); // stable, like sorted()
        let mut out: Vec<Found> = Vec::new();
        for h in &order {
            if out.iter().any(|f| h.start < f.end && h.end > f.start) {
                continue;
            }
            // every name this piece may be: the one with these letters, or else all whose sounds and vowels fit; when
            // none does, those that are as near as the best one
            let here = |o: &&&Hit| o.start == h.start && o.end == h.end;
            let best = order.iter().filter(here).map(|o| o.fit).max().unwrap_or(h.fit);
            let counts = |o: &&&Hit| match best {
                Fit::Exact => o.fit == Fit::Exact,
                Fit::Same | Fit::Maybe => o.fit >= Fit::Maybe,
                Fit::Near => o.rank == h.rank,
            };
            let mut ids: Vec<String> = Vec::new();
            for o in order.iter().filter(here).filter(counts) {
                let id = &self.rows[o.row].id;
                if !ids.contains(id) {
                    ids.push(id.clone());
                }
            }
            let how = if best >= Fit::Same && ids.len() == 1 { "same" } else { "near" };
            let found = text[at[h.start]..at[h.end]].to_string();
            out.push(Found { ids, text: found, start: h.start, end: h.end, how });
        }
        out.sort_by_key(|f| f.start);
        out
    }

    /// Only for the line on the screen: a name with the same sounds and vowels gets the spelling of the list, in the same
    /// alphabet. A near name, or one that fits two names of the list, stays as it was heard.
    pub fn write(&self, text: &str, lang: &str) -> String {
        self.write_with_map(text, lang).text
    }

    /// The same line, and where everything went: the positions of facts and doubts point into the text before it.
    pub fn write_with_map(&self, text: &str, lang: &str) -> Written {
        let chars: Vec<char> = text.chars().collect();
        let mut out = Written { text: String::with_capacity(text.len()), changes: Vec::new() };
        let (mut from, mut len) = (0, 0); // the old text is copied up to `from`; the new one has `len` characters
        for f in self.find(text, lang) {
            let Some(row) = self.other_spelling(&f, lang) else {
                continue;
            };
            out.text.extend(&chars[from..f.start]);
            out.text.push_str(&row.form);
            let start = len + f.start - from;
            (from, len) = (f.end, start + row.len);
            out.changes.push(Change { from: (f.start, f.end), to: (start, len) });
        }
        out.text.extend(&chars[from..]);
        out
    }

    /// How the list writes a name that was found, when the line writes it in another way.
    fn other_spelling(&self, f: &Found, lang: &str) -> Option<&Row> {
        if f.how != "same" {
            return None;
        }
        let ur = usize::from(language(lang) == "ur");
        let (f_ar, f_masks, f_slots) = (arabic_letters(&f.text), masks(&sound_list(&f.text)), slots(&f.text));
        let mut best: Option<(&Row, f64)> = None;
        let f_bare = bare(&f.text, language(lang));
        for r in self.rows.iter().filter(|r| r.id == f.ids[0] && r.ar == f_ar && distance(&r.masks, &f_masks) == 0) {
            if r.form == f.text {
                return None;
            }
            if f_ar || vowels_fit(&f_slots, &r.slots, Weak::Strict, r.person) {
                // max(forms, key=_alike(o, f.text)): the first of the best
                let x = alike(&r.bare[ur], &f_bare);
                if best.is_none_or(|(_, y)| x > y) {
                    best = Some((r, x));
                }
            }
        }
        best.map(|(r, _)| r).filter(|r| !r.has_ar || r.bare[ur] != f_bare)
    }

    /// Doubts about names: the two ears differ, and at least one of them heard something from the list.
    pub fn compare(&self, ear1: &str, ear2: &str, lang: &str) -> Vec<Doubt> {
        let lang = language(lang);
        let (c1, c2): (Vec<char>, Vec<char>) = (ear1.chars().collect(), ear2.chars().collect());
        let (a, b) = (tokens_of(&c1, lang), tokens_of(&c2, lang));
        let (f, g) = (self.find(ear1, lang), self.find(ear2, lang));
        let words_a: Vec<&str> = a.iter().map(|t| t.word.as_str()).collect();
        let words_b: Vec<&str> = b.iter().map(|t| t.word.as_str()).collect();
        let mut out = Vec::new();
        for (tag, i1, i2, j1, j2) in SequenceMatcher::new(&words_a, &words_b).get_opcodes() {
            if tag == "equal" {
                continue;
            }
            let (one, two) = (part(&c1, &a[i1..i2], &f), part(&c2, &b[j1..j2], &g));
            let (same_name, both_listed) = match (one.name, two.name) {
                (None, None) => continue,
                (Some(x), Some(y)) if x.how == "same" && y.how == "same" => (x.ids.iter().any(|i| y.ids.contains(i)), true),
                _ => (false, false),
            };
            // the same name in two spellings; two names of the list may also be e and ee: Salem, Saleem
            if same_name || spelled_alike(&one.text, &two.text, if both_listed { Weak::Long } else { Weak::Strict }) {
                continue;
            }
            let reason = match (one.text.is_empty(), two.text.is_empty()) {
                (false, false) => "differs",
                (false, true) => "only first",
                _ => "only second",
            };
            out.push(Doubt { reason, ..Doubt::new("name", one.fact(), two.fact()) });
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

    #[test]
    fn a_form_in_the_letters_of_a_language() {
        let one = |id: &str, forms: &[&str]| NameIn { id: id.into(), kind: Some("person".into()), forms: forms.iter().map(|f| f.to_string()).collect() };
        let list = NameList::new(&[one("both", &["Khalid", "خالد"]), one("latin", &["Khalid"]), one("arabic", &["خالد"])]);
        let has = |id: &str| ["ar-AE", "ur", "ur-Latn", "en", "fr", "hi"].map(|lang| list.has_form(id, lang));
        assert_eq!(has("both"), [true, true, true, true, true, false]);
        assert_eq!(has("latin"), [false, false, true, true, true, false]);
        assert_eq!(has("arabic"), [true, true, false, false, false, false]);
        assert!(!list.has_form("nobody", "en"));
    }

    #[test]
    fn distance_counts_sounds() {
        let m = |s: &str| masks(&sound_list(s));
        assert_eq!(distance(&m("Hamad"), &m("Hamdan")), 1);
        assert_eq!(distance(&m("Khalid"), &m("خالد")), 0);
        assert_eq!(distance(&m(""), &m("Hamdan")), 4);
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
    fn ordinary_words_are_sorted() {
        assert!(ORDINARY.is_sorted_by(|a, b| a < b));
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
