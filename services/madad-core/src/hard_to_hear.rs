//! Whether a line is hard to hear, and why. Such a line is for all three ears, also without a price, a date or a name in it.
//!
//! Pure: no clock, no sound, no network. It only looks at how sure ear 1 was of each word. It changes no word and says nothing
//! about which reading is right. Who asks the third ear has a switch of its own; until it is on, nobody asks this either.
//!
//! What else was measured on 863 lines of people who talk freely in English, Urdu and Arabic, and left out: how fast somebody
//! speaks and how quiet the last word is. Each found 1 to 2 of 100 wrong words more, and none of the wrong numbers, dates and names.

use crate::settle::NOT_SURE;
use crate::text::is_mark;

/// Why a line is hard to hear.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Why {
    /// The engine was not sure of a word.
    NotSure,
    /// The engine does not say of every word how sure it was. Then nobody knows, and that is not the same as sure.
    NotKnown,
}

/// The words of a finished line as ear 1 wrote them, each with how sure it was (0 to 1). None: as far as anybody knows the line was
/// easy to hear, or nothing was said in it.
pub fn hard_to_hear<'a>(words: impl IntoIterator<Item = (&'a str, Option<f64>)>) -> Option<Why> {
    let mut why = None;
    for (_, conf) in words.into_iter().filter(|(text, _)| text.chars().any(is_said)) {
        match conf {
            Some(conf) if (0.0..NOT_SURE).contains(&conf) => return Some(Why::NotSure),
            Some(conf) if (NOT_SURE..=1.0).contains(&conf) => {}
            _ => why = Some(Why::NotKnown),
        }
    }
    why
}

/// A letter, a digit or a sign that is spoken ("percent"). A comma or a vowel mark on its own is nothing that somebody said.
fn is_said(c: char) -> bool {
    (c.is_alphanumeric() && !is_mark(c)) || matches!(c, '%' | '٪' | '&' | '+' | '$' | '€' | '£' | '₹')
}
