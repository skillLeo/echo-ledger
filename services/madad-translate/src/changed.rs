//! Whether a translation has other words than the one of the same line that stood there before. Our user may have said the first one already.
//!
//! Nothing is compared for what it means. Whatever a list takes for the same can hide another number, name or "not", and a change that nobody
//! sees is worse than a mark too many (29 December 2026).

/// The signs that may stand at the end of a line without changing it. A question mark is none of them, and neither are "%" and "$".
const ENDS: [char; 10] = ['.', '…', ',', ';', ':', '!', '،', '؛', '۔', ' '];
const ASKS: [char; 2] = ['?', '؟'];

/// True for any other word, for a sign inside of the line, and for a question mark that comes or goes. Not for more spaces, capital letters
/// and the signs at the end.
pub fn changed(before: &str, now: &str) -> bool {
    before != now && read(before) != read(now)
}

/// The words in small letters, and whether the line ends with a question.
fn read(text: &str) -> (String, bool) {
    let line = text.split_whitespace().collect::<Vec<_>>().join(" ").to_lowercase();
    let words = line.trim_end_matches(|c: char| ENDS.contains(&c) || ASKS.contains(&c));
    (words.to_string(), line[words.len()..].contains(ASKS))
}
