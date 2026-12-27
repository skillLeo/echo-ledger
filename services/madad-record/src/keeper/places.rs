//! Places in a text: `[from, to)` in UTF-16 units, whole words, never empty (contract, section 2, rule 3).

use madad_core::text::is_space;

use crate::edges::{is_blank, is_inside, is_part};
use crate::record::Place;

pub fn units(text: &str) -> usize {
    text.chars().map(char::len_utf16).sum()
}

/// The byte where this unit begins. `None`: behind the text, or inside a letter of two units.
fn byte(text: &str, unit: usize) -> Option<usize> {
    let mut at = 0;
    for (byte, c) in text.char_indices() {
        if at >= unit {
            return (at == unit).then_some(byte);
        }
        at += c.len_utf16();
    }
    (at == unit).then_some(text.len())
}

/// The words at a place.
pub fn at(text: &str, place: Place) -> Option<&str> {
    text.get(byte(text, place[0])?..byte(text, place[1])?)
}

pub fn overlap(a: Place, b: Place) -> bool {
    a[0] < b[1] && b[0] < a[1]
}

/// Whether the place lies in the text and covers whole words with nothing but their own signs around them.
pub fn fits(text: &str, place: Place) -> bool {
    let (Some(from), Some(to)) = (byte(text, place[0]), byte(text, place[1])) else { return false };
    let Some(words) = text.get(from..to) else { return false };
    !words.is_empty() && !words.starts_with(is_blank) && !words.ends_with(is_blank) && !inside_word(text, from) && !inside_word(text, to)
}

/// Whether the text may be called stable up to here.
pub fn ends_word(text: &str, unit: usize) -> bool {
    byte(text, unit).is_some_and(|byte| !inside_word(text, byte))
}

fn inside_word(text: &str, byte: usize) -> bool {
    let (before, after) = text.split_at(byte);
    is_inside(before.chars().rev(), after.chars())
}

/// One change of a text: `cut` was taken out and `len` units came in. It says where every other place is now.
#[derive(Clone, Copy)]
pub struct Edit {
    cut: Place,
    len: usize,
}

impl Edit {
    /// `None`: the place held some of the words that changed.
    pub fn moved(&self, place: Place) -> Option<Place> {
        if place[1] <= self.cut[0] {
            Some(place)
        } else if place[0] >= self.cut[1] {
            let back = |unit: usize| unit - self.cut[1] + self.cut[0] + self.len;
            Some([back(place[0]), back(place[1])])
        } else {
            None
        }
    }

    /// The same for a place that may hold all the words that changed: it grows or shrinks with them. `None`: it held some of them.
    pub fn around(&self, place: Place) -> Option<Place> {
        let holds = place[0] <= self.cut[0] && self.cut[1] <= place[1];
        if holds { Some([place[0], place[1] - self.cut[1] + self.cut[0] + self.len]) } else { self.moved(place) }
    }
}

/// Puts other words at a place: the new text, the place of these words in it, and what happened to all other places.
/// Without words the old ones go together with one space, and the place is then the word beside them. `None`: the place
/// is not in the text, or nothing would be left of it.
pub fn put(text: &str, place: Place, words: &str) -> Option<(String, Place, Edit)> {
    let (from, to) = (byte(text, place[0])?, byte(text, place[1])?);
    let (before, after) = (text.get(..from)?, text.get(to..)?);
    if from > to {
        return None;
    }
    let words = words.trim_matches(is_space);
    if !words.is_empty() {
        let len = units(words);
        return Some((format!("{before}{words}{after}"), [place[0], place[0] + len], Edit { cut: place, len }));
    }
    let (kept_before, kept_after) = (before.trim_end_matches(is_space), after.trim_start_matches(is_space));
    let space = if kept_before.is_empty() || kept_after.is_empty() { "" } else { " " };
    let start = units(kept_before);
    let cut = [start, units(text) - units(kept_after)];
    let text = format!("{kept_before}{space}{kept_after}");
    let beside = if kept_after.is_empty() {
        let word = kept_before.rsplit(is_space).next()?;
        [start - units(word), start]
    } else {
        let word = kept_after.split(is_space).next()?;
        [start + units(space), start + units(space) + units(word)]
    };
    (beside[0] < beside[1]).then(|| (text, beside, Edit { cut, len: units(space) }))
}

/// The word at a place without the signs around it. `None`: there are only signs.
pub fn bare(text: &str, place: Place) -> Option<Place> {
    let word = at(text, place)?;
    let (from, to) = (word.find(is_part)?, word.rfind(is_part)?);
    let to = to + word[to..].chars().next()?.len_utf8();
    let place = [place[0] + units(&word[..from]), place[0] + units(&word[..to])];
    fits(text, place).then_some(place)
}

/// All words with one space between them. Every text the record shows is written like this.
pub fn tidy(text: &str) -> String {
    text.split(is_space).filter(|word| !word.is_empty()).collect::<Vec<_>>().join(" ")
}

/// The place of each word of a tidy text, without the signs at its ends that nobody sees.
pub fn word_places(text: &str) -> Vec<Place> {
    let mut at = 0;
    text.split(' ')
        .map(|word| {
            let begins = at;
            at += units(word) + 1;
            let seen = word.trim_matches(is_blank);
            let from = begins + units(&word[..word.len() - word.trim_start_matches(is_blank).len()]);
            if seen.is_empty() { [begins, at - 1] } else { [from, from + units(seen)] }
        })
        .collect()
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_place_covers_whole_words() {
        let text = "Is it 5,000 or can't you, بِكم؟ 👍🏽 end";
        let words = ["Is", "5,000", "can't", "it 5,000 or", "بِكم", "👍🏽", "end"];
        for words in words {
            let from = units(&text[..text.find(words).unwrap()]);
            let place = [from, from + units(words)];
            assert!(fits(text, place), "{words}");
            assert_eq!(at(text, place), Some(words));
        }
        // A cut word, a space at the edge, a number cut at its comma, a letter without its mark, an empty one, one behind the text.
        for place in [[0, 1], [0, 3], [6, 7], [8, 11], [14, 17], [26, 27], [3, 3], [5, 2], [36, 99]] {
            assert!(!fits(text, place), "{place:?}");
        }
        assert!(!fits("👍", [0, 1]));
    }

    #[test]
    fn a_sign_that_nobody_sees_counts_as_space() {
        for (text, words) in [("pay 15%\u{200f} now", "15%"), ("ندفع \u{2067}7000 ريال\u{2069} الحين", "7000 ريال"), ("ہم \u{202b}کل\u{202c} دیں", "کل"), ("ہم 15%ـ دے", "15%")] {
            let from = units(&text[..text.find(words).unwrap()]);
            let place = [from, from + units(words)];
            assert!(fits(text, place), "{}", text.escape_debug());
            // Neither at its start nor at its end.
            if !text.contains('ـ') {
                assert!(!fits(text, [place[0], place[1] + 1]) && !fits(text, [place[0] - 1, place[1]]), "{}", text.escape_debug());
            }
            assert!(words.contains(' ') || word_places(text).contains(&place) || text.contains('ـ'));
        }
    }

    #[test]
    fn other_words_move_the_places_behind_them() {
        let (text, place, edit) = put("So 15% is 😀 fine", [3, 6], "15% or 50%?").unwrap();
        assert_eq!((text.as_str(), at(&text, place)), ("So 15% or 50%? is 😀 fine", Some("15% or 50%?")));
        assert_eq!(at(&text, edit.moved([13, 17]).unwrap()), Some("fine"));
        assert_eq!(edit.moved([0, 2]), Some([0, 2]));
        assert_eq!(edit.moved([3, 9]), None);
    }

    #[test]
    fn words_that_nobody_said_go_with_their_space() {
        for (text, place, left, beside) in [("we do not agree", [6, 9], "we do agree", "agree"), ("yes we do", [0, 3], "we do", "we"), ("we do not", [6, 9], "we do", "do")] {
            let (now, place, _) = put(text, place, "").unwrap();
            assert_eq!((now.as_str(), at(&now, place)), (left, Some(beside)));
        }
        assert!(put("no", [0, 2], "").is_none());
        let (now, _, edit) = put("we do not agree now", [6, 9], "").unwrap();
        assert_eq!(at(&now, edit.moved([16, 19]).unwrap()), Some("now"));
    }
}
