//! The shared word lists, compiled in: the relay and the desktop app carry exactly the tables they were tested with.
//! One copy in the repository (`data/`); the Python reference and the PHP reader read the same files.

use std::sync::OnceLock;

use serde_json::Value as J;

/// `data/number_words.json`: number words, units, days, prayer times, "not" words, sound-alike numbers.
pub const NUMBER_WORDS: &str = include_str!("../data/number_words.json");

/// The word lists, read once.
pub fn number_words() -> &'static J {
    static WORDS: OnceLock<J> = OnceLock::new();
    WORDS.get_or_init(|| serde_json::from_str(NUMBER_WORDS).expect("data/number_words.json is valid JSON"))
}

/// The strings of a JSON list (others are skipped).
pub fn strings(v: &J) -> Vec<String> {
    v.as_array().map(|a| a.iter().filter_map(|x| x.as_str().map(str::to_string)).collect()).unwrap_or_default()
}
