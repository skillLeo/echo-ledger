//! Names in a caption line: the people, companies, places and products of this call. A name is
//! found by its sounds (Khalid, Khaled and خالد all give x-l-d), written the way the list writes it (only on the
//! screen), and compared between the two ears. The list never decides what was said; it only knows how a name is
//! written.
//!
//! - `same`: the same sounds. The window may write it the way the list writes it.
//! - `near`: one sound is different (Hamad / Hamdan). Never changed quietly.
//!
//! Exactly like Python:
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

use crate::difflib::SequenceMatcher;
use crate::key_facts::{Doubt, Fact};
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

/// `_SMALL`: words that are never a first or last name alone.
const SMALL: [&str; 8] = ["al", "el", "bin", "ibn", "abu", "بن", "ابو", "أبو"];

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

/// The sounds of one word of a name, added to `out` (shared by the words of the name).
fn word_sounds(latin: bool, w: &[char], out: &mut Vec<&'static str>) {
    let (mut first, mut i) = (true, 0);
    while i < w.len() {
        let (one, last) = (w[i], i == w.len() - 1);
        let pair = if latin && i + 1 < w.len() { latin2(one, w[i + 1]) } else { None };
        let (mut s, step) = match pair {
            Some(s) => (s, 2),
            None => (if latin { latin1(one) } else { arabic1(one) }, 1),
        };
        if first && weak(one) {
            s = if one == '\u{064a}' || one == '\u{06cc}' {
                "y"
            } else if one == '\u{0648}' {
                "wv"
            } else {
                "a"
            };
        } else if (matches!(one, 'h' | '\u{0647}') && last) || (latin && matches!(one, 'y' | 'w') && !first) {
            s = ""; // the silent h at the end (Noura = نورة), and y, w as vowels
        }
        if !s.is_empty() && !(!out.is_empty() && !first && out.last() == Some(&s)) {
            out.push(s); // Muhammad = Muhamad
        }
        first = false;
        i += step;
    }
}

/// `names.sounds` as table strings, with the letters of words already seen taken from `memo`.
fn sounds_with(name: &str, mut memo: Option<&mut Memo>) -> Vec<&'static str> {
    // re.sub(r"[\u064b-\u0652\u0640\u0670'’]", "", name.lower()).replace("-", " ")
    let mut chars: Vec<char> = Vec::with_capacity(name.len());
    lower_chars(name, |c| match c {
        '\u{064b}'..='\u{0652}' | '\u{0640}' | '\u{0670}' | '\'' | '\u{2019}' => {}
        '-' => chars.push(' '),
        _ => chars.push(c),
    });
    let (mut out, mut i) = (Vec::new(), 0);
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
        if ["al", "el", "bin", "ibn", "بن"].iter().any(|s| is_word(word, s)) {
            continue;
        }
        match memo.as_deref_mut() {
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
        }
    }
    out
}

fn sound_list(name: &str) -> Vec<&'static str> {
    sounds_with(name, None)
}

/// `names.sounds`: the sounds of a name without its vowels. Khalid, Khaled and خالد all give x-l-d. A vowel counts only
/// at the start of a word (Ahmad is not Hamad). 'Al', 'El' and ال are left out.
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
    /// The list writes this name in both alphabets (`id_ in self.both`).
    both: bool,
    masks: Vec<u64>,
    /// `_bare(form, lang)`: [every language but Urdu, Urdu].
    bare: [Vec<char>; 2],
    /// `len(form)`, `form.count(" ")`, `len(form.split())`.
    len: usize,
    spaces: usize,
    words: usize,
}

/// A piece of the line (1 to 4 tokens), prepared once for all the forms. Its bare letters are made only when a form
/// needs them (`_bare` is pure, so leaving it out changes nothing).
struct Piece<'a> {
    text: &'a str,
    ar: bool,
    masks: Vec<u64>,
    spaces: usize,
    lang: &'a str,
    bare: OnceCell<Vec<char>>,
}

impl Piece<'_> {
    fn bare(&self) -> &[char] {
        self.bare.get_or_init(|| bare(self.text, self.lang))
    }
}

/// `(m[0], -word count, -round(alike, 2))`: lower is better.
type Rank = (i64, i64, f64);

fn rank_order(a: &Rank, b: &Rank) -> Ordering {
    a.0.cmp(&b.0).then(a.1.cmp(&b.1)).then(a.2.partial_cmp(&b.2).unwrap_or(Ordering::Equal))
}

struct Hit {
    rank: Rank,
    start: usize,
    end: usize,
    row: usize,
}

/// `[\d.,،؛:!?؟]`: a piece of a name never holds these.
fn stops_name(c: char) -> bool {
    is_decimal(c) || matches!(c, '.' | ',' | '\u{060c}' | '\u{061b}' | ':' | '!' | '?' | '\u{061f}')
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
        let mut forms: Vec<(String, String, bool)> = Vec::new(); // id, written form, in Arabic letters?
        for n in names {
            for form in &n.forms {
                // re.split(r"[\s\-]+", form), empty words dropped
                let words: Vec<&str> = form.split(|c: char| is_space(c) || c == '-').filter(|w| !w.is_empty()).collect();
                let ar = arabic_letters(form);
                forms.push((n.id.clone(), form.clone(), ar));
                if n.kind.as_deref() == Some("person") && words.len() > 1 {
                    // people say the first or the last name alone
                    for (k, w) in words.iter().enumerate() {
                        if !SMALL.contains(&lower(w).as_str()) && sound_list(w).len() >= 3 {
                            let alone = if k > 0 && matches!(lower(words[k - 1]).as_str(), "al" | "el") {
                                format!("{} {}", words[k - 1], w)
                            } else {
                                w.to_string()
                            };
                            forms.push((n.id.clone(), alone, ar));
                        }
                    }
                }
            }
        }
        let arabic: HashSet<&str> = forms.iter().filter(|f| f.2).map(|f| f.0.as_str()).collect();
        let other: HashSet<&str> = forms.iter().filter(|f| !f.2).map(|f| f.0.as_str()).collect();
        let rows: Vec<Row> = forms
            .iter()
            .map(|(id, form, ar)| Row {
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

    /// `NameList._match`: `(0, x)` the same name, `(1, x)` one sound is different, None another word. x = how alike
    /// the letters are.
    fn matches(&self, piece: &Piece, row: &Row, ur: usize) -> Option<(i64, f64)> {
        let (p, f) = (&piece.masks, &row.masks);
        let n = p.len().min(f.len());
        if n == 0 || p.len().abs_diff(f.len()) > 1 || p[0] & f[0] == 0 {
            return None; // a misheard name nearly always keeps its first sound
        }
        if piece.ar != row.ar && row.both {
            return None; // compare like with like when the list has both alphabets
        }
        if piece.ar != row.ar {
            let d = distance(p, f);
            return ((d == 0 && n >= 3) || (d == 1 && n >= 5)).then_some((d as i64, 0.5));
        }
        // one, two = _bare(piece, lang), _bare(form, lang): read below only where a branch needs them
        let two = row.bare[ur].as_slice();
        if n <= 2 {
            // short names: علي (Ali) is not على (on)
            let ok = if piece.ar {
                piece.text == row.form
            } else {
                let one = piece.bare();
                one == two || (row.len >= 5 && alike(one, two) >= 0.9)
            };
            return ok.then_some((0, 1.0));
        }
        if piece.ar {
            // Arabic letters write the long vowels: سليم is not سلام
            let one = piece.bare();
            if one == two {
                return Some((0, 1.0));
            }
            return (n >= 4 && distance(p, f) <= 1 && alike(one, two) >= 0.85).then(|| (1, alike(one, two)));
        }
        let d = distance(p, f);
        if d > 1 {
            return None;
        }
        let x = alike(piece.bare(), two);
        if d == 0 && x >= 0.6 {
            return Some((0, x));
        }
        (d == 1 && x >= 0.7 && piece.spaces == row.spaces).then_some((1, x))
    }

    /// The listed names in a line, in the order of the line.
    pub fn find(&self, text: &str, lang: &str) -> Vec<Found> {
        let chars: Vec<char> = text.chars().collect();
        let mut at: Vec<usize> = text.char_indices().map(|(b, _)| b).collect(); // byte offset of each character
        at.push(text.len());
        let toks = tokens_of(&chars, lang);
        let ur = usize::from(lang == "ur");
        let mut memo = Memo::new();
        let (mut hits, mut near_rows): (Vec<Hit>, Vec<usize>) = (Vec::new(), Vec::new());
        for k in 0..toks.len() {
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
                near_rows.sort_unstable();
                let (ar, spaces) = (arabic_letters(text), text.matches(' ').count());
                let piece = Piece { text, ar, masks, spaces, lang, bare: OnceCell::new() };
                for &r in &near_rows {
                    let row = &self.rows[r];
                    if let Some((d, x)) = self.matches(&piece, row, ur) {
                        hits.push(Hit { rank: (d, -(row.words as i64), -py_round(x, 2)), start, end, row: r });
                    }
                }
            }
        }
        let mut order: Vec<&Hit> = hits.iter().collect();
        order.sort_by(|x, y| rank_order(&x.rank, &y.rank)); // stable, like sorted()
        let mut out: Vec<Found> = Vec::new();
        for h in order {
            if out.iter().any(|f| h.start < f.end && h.end > f.start) {
                continue;
            }
            // dict.fromkeys([id_] + ids of the hits with the same place and rank, in the order they were found)
            let mut ids = vec![self.rows[h.row].id.clone()];
            for o in hits.iter().filter(|o| o.start == h.start && o.end == h.end && o.rank == h.rank) {
                let id = &self.rows[o.row].id;
                if !ids.contains(id) {
                    ids.push(id.clone());
                }
            }
            let how = if h.rank.0 == 0 && ids.len() == 1 { "same" } else { "near" };
            let found = text[at[h.start]..at[h.end]].to_string();
            out.push(Found { ids, text: found, start: h.start, end: h.end, how });
        }
        out.sort_by_key(|f| f.start);
        out
    }

    /// Only for the line on the screen: a name with the same sound gets the spelling of the list, in the same alphabet.
    pub fn write(&self, text: &str, lang: &str) -> String {
        let mut chars: Vec<char> = text.chars().collect();
        let ur = usize::from(lang == "ur");
        let found = self.find(text, lang);
        for f in found.iter().rev() {
            let (f_ar, f_masks) = (arabic_letters(&f.text), masks(&sound_list(&f.text)));
            let forms: Vec<&Row> =
                self.rows.iter().filter(|r| r.id == f.ids[0] && r.ar == f_ar && distance(&r.masks, &f_masks) == 0).collect();
            if f.how == "same" && !forms.is_empty() && !forms.iter().any(|r| r.form == f.text) {
                let f_bare = bare(&f.text, lang);
                // max(forms, key=_alike(o, f.text)): the first of the best
                let mut best = forms[0];
                let mut best_alike = alike(&best.bare[ur], &f_bare);
                for &r in &forms[1..] {
                    let x = alike(&r.bare[ur], &f_bare);
                    if x > best_alike {
                        (best, best_alike) = (r, x);
                    }
                }
                if !best.has_ar || best.bare[ur] != f_bare {
                    chars.splice(f.start..f.end, best.form.chars());
                }
            }
        }
        chars.into_iter().collect()
    }

    /// Doubts about names: the two ears differ, and at least one of them heard something from the list.
    pub fn compare(&self, ear1: &str, ear2: &str, lang: &str) -> Vec<Doubt> {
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
            let same_name = match (one.name, two.name) {
                (Some(x), Some(y)) => x.ids.iter().any(|i| y.ids.contains(i)) && x.how == y.how && y.how == "same",
                _ => false,
            };
            if (one.name.is_none() && two.name.is_none()) || same_name {
                continue;
            }
            if !one.text.is_empty() && !two.text.is_empty() {
                let s = sound_list(&one.text);
                if !s.is_empty() && s == sound_list(&two.text) && !(arabic_letters(&one.text) && arabic_letters(&two.text)) {
                    continue; // the same name in two spellings
                }
            }
            let reason = match (one.text.is_empty(), two.text.is_empty()) {
                (false, false) => "differs",
                (false, true) => "only first",
                _ => "only second",
            };
            out.push(Doubt { kind: "name".to_string(), first: one.fact(), second: two.fact(), reason });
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
}
