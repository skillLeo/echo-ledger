//! "How do I tell them that we need two more days?" Our user does not ask what is known. They want a sentence for the other side.

use crate::table::{Word, table, words_of};

const LANGS: [&str; 4] = ["en", "ar", "ur", "ur-Latn"];

/// Does our user want something to say? Ask [`crate::answer`] first: a question that it understood is never a wish.
///
/// "Tell them no" is one only as the first words: "when did I tell them the price?" asks for something that was said.
pub fn is_wish(text: &str) -> bool {
    let words = words_of(text);
    let found = table().find(&LANGS, &words);
    let first = |list: &str| found.get(list).is_some_and(|hits| hits.iter().any(|hit| is_first(hit, &words, found.get("before_a_wish"))));
    found.contains_key("wish") || (first("wish_first") && !first("not_to_them"))
}

/// Only "please", "can you" and the like stand before it.
fn is_first(hit: &[usize], words: &[Word], before: Option<&Vec<Vec<usize>>>) -> bool {
    let start = hit.iter().copied().min().unwrap_or(words.len());
    let is_polite = |i: usize| before.is_some_and(|hits| hits.iter().any(|hit| hit.contains(&i)));
    (0..start).all(is_polite)
}
