//! Whether a line is hard to hear, and why. Such a line is for all three ears, also without a price, a date or a name in it.
//!
//! Pure: no clock, no sound, no network. It only looks at how sure ear 1 was of each word. It changes no word and says nothing
//! about which reading is right. Who asks the third ear has a switch of its own; until it is on, nobody asks this either.
//!
//! What else was measured on people who talk freely (English and Urdu, about 400 lines) and left out, because it found nothing
//! that this does not find: how fast somebody speaks, against the others or against themselves, and how quiet the last word is.

use crate::settle::NOT_SURE;

/// Why a line is hard to hear.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Why {
    /// The engine was not sure of a word.
    NotSure,
    /// The engine says of no word how sure it was. Then nobody knows, and that is not the same as sure.
    NotKnown,
}

/// The words of a finished line as ear 1 wrote them, each with how sure it was (0 to 1). None: as far as anybody knows the line was
/// easy to hear, or nothing was said in it.
pub fn hard_to_hear<'a>(words: impl IntoIterator<Item = (&'a str, Option<f64>)>) -> Option<Why> {
    // A comma or a full stop on its own is nothing that somebody said.
    let mut said = words.into_iter().filter(|(text, _)| text.chars().any(char::is_alphanumeric)).peekable();
    said.peek()?;
    let sure: Vec<f64> = said.filter_map(|(_, conf)| conf.filter(|conf| (0.0..=1.0).contains(conf))).collect();
    if sure.is_empty() {
        return Some(Why::NotKnown);
    }
    sure.iter().any(|conf| *conf < NOT_SURE).then_some(Why::NotSure)
}
