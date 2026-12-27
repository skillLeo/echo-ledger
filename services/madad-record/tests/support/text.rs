//! Places in a text, counted in UTF-16 units, and what stands there.

use madad_core::text::{is_alpha, is_decimal, is_mark};

/// A text whose places can be cut out.
pub struct Units {
    units: Vec<u16>,
    /// Each character with the place where it starts.
    chars: Vec<(usize, char)>,
}

pub fn len(text: &str) -> usize {
    text.encode_utf16().count()
}

/// The end of `text` without the spaces, points and commas behind its last word.
fn is_sign(c: char) -> bool {
    !is_alpha(c) && !is_mark(c) && !is_decimal(c)
}

fn joins(c: char) -> bool {
    // Marks of every script that a letter carries, and what an emoji is built from.
    is_mark(c) || matches!(c as u32, 0x0300..=0x036F | 0x0900..=0x0903 | 0x093A..=0x094F | 0xFE00..=0xFE0F | 0x1F3FB..=0x1F3FF)
}

fn in_word(c: char) -> bool {
    is_alpha(c) || is_mark(c) || is_decimal(c)
}

impl Units {
    pub fn new(text: &str) -> Self {
        let mut at = 0;
        let chars = text
            .chars()
            .map(|c| {
                let start = at;
                at += c.len_utf16();
                (start, c)
            })
            .collect();
        Units { units: text.encode_utf16().collect(), chars }
    }

    pub fn len(&self) -> usize {
        self.units.len()
    }

    pub fn is_empty(&self) -> bool {
        self.units.is_empty()
    }

    /// The words at a place. `None`: it is empty, goes behind the text or cuts a character.
    pub fn at(&self, [from, to]: [usize; 2]) -> Option<String> {
        (from < to && to <= self.units.len()).then(|| String::from_utf16(&self.units[from..to]).ok()).flatten()
    }

    pub fn before(&self, to: usize) -> Option<String> {
        String::from_utf16(self.units.get(..to)?).ok()
    }

    pub fn after(&self, from: usize) -> Option<String> {
        String::from_utf16(self.units.get(from..)?).ok()
    }

    /// Whether a place may start or end here: never inside a word, a number or a sign.
    pub fn edge(&self, position: usize) -> bool {
        if position == 0 || position == self.units.len() {
            return true;
        }
        let Ok(i) = self.chars.binary_search_by_key(&position, |c| c.0) else { return false };
        let at = |k: usize| self.chars.get(k).map(|c| c.1);
        let (before, after) = (self.chars[i - 1].1, self.chars[i].1);
        if joins(after) || before == '\u{200d}' || (in_word(before) && in_word(after)) {
            return false;
        }
        // The letter before `k`, over its marks.
        let letter_before = |k: usize| self.chars[..k].iter().rev().map(|c| c.1).find(|c| !is_mark(*c)).is_some_and(is_alpha);
        let holds_letters = |sign: char| matches!(sign, '\'' | '’' | '-');
        let holds_digits = |sign: char| matches!(sign, '.' | ',' | ':' | '/' | '٫' | '٬');
        let next_is = |k: usize, what: fn(char) -> bool| at(k).is_some_and(what);
        let sign_after = (holds_letters(after) && letter_before(i) && next_is(i + 1, is_alpha))
            || (holds_digits(after) && is_decimal(before) && next_is(i + 1, is_decimal));
        let sign_before = i >= 2
            && ((holds_letters(before) && letter_before(i - 1) && is_alpha(after))
                || (holds_digits(before) && is_decimal(self.chars[i - 2].1) && is_decimal(after)));
        !sign_after && !sign_before
    }

    /// What is wrong with a place in this text.
    pub fn wrong(&self, place: [usize; 2]) -> Option<&'static str> {
        let [from, to] = place;
        if from >= to {
            return Some("is empty");
        }
        if to > self.units.len() {
            return Some("ends behind its text");
        }
        if !self.edge(from) || !self.edge(to) {
            return Some("cuts a word");
        }
        let words = self.at(place)?;
        (words.trim() != words).then_some("has a space at its edge")
    }

    /// The text without the words at these places.
    pub fn around(&self, places: &[[usize; 2]]) -> String {
        let mut places = places.to_vec();
        places.sort_unstable();
        let (mut rest, mut last) = (String::new(), 0);
        for [from, to] in places {
            rest.push_str(&self.at([last, from]).unwrap_or_default());
            rest.push('\u{0}');
            last = to;
        }
        rest + &self.after(last).unwrap_or_default()
    }

    /// The words outside of these places, and one mark where places stand beside each other.
    pub fn outside(&self, places: &[[usize; 2]]) -> Vec<String> {
        const MARK: &str = "\u{0}";
        let mut words: Vec<String> = Vec::new();
        let mut goes_on = false;
        for (at, c) in &self.chars {
            if places.iter().any(|[from, to]| (*from..*to).contains(at)) {
                if words.last().is_none_or(|word| word != MARK) {
                    words.push(MARK.to_string());
                }
                goes_on = false;
            } else if c.is_whitespace() {
                goes_on = false;
            } else if goes_on {
                words.last_mut().expect("a word that goes on").push(*c);
            } else {
                words.push(c.to_string());
                goes_on = true;
            }
        }
        words
    }
}

/// The words of a text, each with its place.
pub fn words(text: &str) -> Vec<(String, [usize; 2])> {
    let mut found: Vec<(String, [usize; 2])> = Vec::new();
    let (mut at, mut open) = (0, false);
    for c in text.chars() {
        let end = at + c.len_utf16();
        if c.is_whitespace() {
            open = false;
        } else if open {
            let word = found.last_mut().expect("a word is open");
            word.0.push(c);
            word.1[1] = end;
        } else {
            found.push((c.to_string(), [at, end]));
            open = true;
        }
        at = end;
    }
    found
}

/// The words of a text that is still spoken: those that end inside `stable` will not change any more. A word whose letters
/// are all stable is one of them with the comma behind it, when another word follows.
pub fn split(text: &str, stable: usize) -> (Vec<String>, Vec<String>) {
    let all = words(text);
    let count = all.len();
    let firm = |k: usize, word: &str, [from, to]: [usize; 2]| {
        to <= stable || (from < stable && k + 1 < count && Units::new(word).after(stable - from).is_some_and(|rest| rest.chars().all(is_sign)))
    };
    let fixed = all.iter().enumerate().take_while(|(k, (word, place))| firm(*k, word, *place)).count();
    let mut list: Vec<String> = all.into_iter().map(|word| word.0).collect();
    let moving = list.split_off(fixed);
    (list, moving)
}

/// Where `words` stand in `text` as whole words, for the first time from `from` on.
pub fn find(text: &str, words: &str, from: usize) -> Option<[usize; 2]> {
    let units = Units::new(text);
    let mut starts = text.match_indices(words).map(|(byte, _)| len(&text[..byte]));
    let size = len(words);
    starts.find(|at| *at >= from && units.edge(*at) && units.edge(at + size)).map(|at| [at, at + size])
}
