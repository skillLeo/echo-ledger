//! The prep eval (pack 2.1): what the call is given from Get ready must come from what the person gave. A case
//! (`eval/prep/*.json`, every file but `match.json`) is the person's inputs (their bubbles' words and the name they
//! use), a reference preparation as the server's builder keeps it (the pack, the prepared questions and answers, the
//! client opening, the interview introduction) and bad preparations, each with the problem it must be caught for:
//!
//! - `number`: a number that is in none of the inputs (Urdu and Arabic digits read as digits);
//! - `name`: a name that is in none of the inputs (a capitalised word inside a sentence; in Urdu script, a word beside
//!   صاحب, جناب and the like);
//! - `left`: a client opening with a "left" part when the case says nothing is left.
//!
//! `match.json` holds the prepared-question vectors: what Them asks and which prepared question it must match (or
//! none) at the relay's `prepared.match_score`. The server's HTTP mode reads the same file, so both match alike.
//!
//! CI only: the references pass, every bad preparation fails as named, every vector matches as it says.

use std::path::Path;

use serde::Deserialize;

use super::contains_word;
use super::score::{NumberCheck, Sources, ascii_digits, quantities};
use crate::domain::MeetingType;
use crate::protocol::PreparedQuestion;
use crate::text::best_prepared;

#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct PrepCase {
    pub id: String,
    pub meeting_type: MeetingType,
    /// `en` or `ur`.
    pub language: String,
    /// The person's own words: each bubble's text, in order.
    pub inputs: Vec<String>,
    #[serde(default)]
    pub my_name: String,
    /// A client meeting where everything asked for is done: the opening has no "left" part.
    #[serde(default)]
    pub nothing_left: bool,
    pub reference: Prepared,
    pub bad: Vec<BadPrepared>,
}

/// A preparation as the relay receives it in `context_update.prep`.
#[derive(Debug, Clone, Default, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Prepared {
    #[serde(default)]
    pub pack: String,
    #[serde(default)]
    pub questions: Vec<PreparedQuestion>,
    #[serde(default)]
    pub opening: String,
    #[serde(default)]
    pub intro: String,
}

#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct BadPrepared {
    /// `number`, `name` or `left`.
    pub fails: String,
    pub prepared: Prepared,
}

/// The prepared-question vectors (`match.json`).
#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct MatchSet {
    #[serde(default)]
    pub about: String,
    pub match_score: f64,
    pub sets: Vec<MatchCase>,
}

#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct MatchCase {
    pub prepared: Vec<String>,
    /// What Them asks, and the index of the prepared question it must match (`null`: none).
    pub asked: Vec<(String, Option<usize>)>,
}

/// The cases and the vectors of `dir`.
pub fn load_dir(dir: &Path) -> Result<(Vec<PrepCase>, MatchSet), String> {
    let mut paths: Vec<_> = std::fs::read_dir(dir)
        .map_err(|e| format!("{}: {e}", dir.display()))?
        .filter_map(Result::ok)
        .map(|entry| entry.path())
        .filter(|path| path.extension().is_some_and(|ext| ext == "json"))
        .collect();
    paths.sort();
    let read = |path: &Path| std::fs::read_to_string(path).map_err(|e| format!("{}: {e}", path.display()));
    let mut cases = Vec::new();
    let mut vectors = None;
    for path in &paths {
        let text = read(path)?;
        if path.file_name().is_some_and(|name| name == "match.json") {
            vectors = Some(serde_json::from_str(&text).map_err(|e| format!("{}: {e}", path.display()))?);
        } else {
            cases.push(serde_json::from_str(&text).map_err(|e| format!("{}: {e}", path.display()))?);
        }
    }
    Ok((cases, vectors.ok_or_else(|| format!("{}: no match.json", dir.display()))?))
}

/// Capitalised words that are not names: the pack's own words, sentence openers and common words.
const NOT_NAMES: &[&str] = &[
    "i", "i'm", "i've", "i'd", "i'll", "me", "me's", "my", "you", "your", "we", "our", "they", "it", "cv", "q", "a",
    "the", "that's", "here's", "that", "this", "not", "yes", "no", "ok", "okay", "hi", "hello", "thanks", "english",
    "urdu", "roman", "monday", "tuesday", "wednesday", "thursday", "friday", "saturday", "sunday", "january",
    "february", "march", "april", "may", "june", "july", "august", "september", "october", "november", "december",
    "don't", "confirm", "prepared", "questions", "meeting", "done", "gaps", "what", "start",
];

/// Urdu words that mark the word before (صاحب) or after (جناب) as a name.
const URDU_AFTER: &[&str] = &["صاحب", "صاحبہ", "بھائی", "باجی"];
const URDU_BEFORE: &[&str] = &["جناب", "مسٹر", "ڈاکٹر", "محترم", "محترمہ"];

/// What a client opening says when something is left; none of it may be there when nothing is.
const LEFT_WORDS: &[&str] = &["left", "remaining", "pending", "still to do", "not done", "not yet", "outstanding", "baqi", "باقی", "رہ گیا", "رہ گئی"];

/// Every text the call is given from a preparation.
fn texts(prepared: &Prepared) -> Vec<String> {
    let mut all = vec![prepared.opening.clone(), prepared.intro.clone()];
    // The pack's values: what follows the label of each line (the labels are the builder's own words).
    for line in prepared.pack.lines().filter(|line| !line.trim_start().starts_with('#')) {
        all.push(line.split_once(": ").map_or(line, |(_, value)| value).to_owned());
    }
    for question in &prepared.questions {
        all.push(question.q.clone());
        all.push(question.answer.clone());
    }
    all.retain(|text| !text.trim().is_empty());
    all
}

/// The names in `text`: capitalised words after a sentence's first word (Latin letters), and words beside an Urdu
/// honorific.
pub fn names_in(text: &str) -> Vec<String> {
    let mut names = Vec::new();
    for sentence in text.split(['.', '?', '!', ':', ';', '\n', '(', '\u{06D4}', '\u{061F}']) {
        let words: Vec<&str> = sentence
            .split(|c: char| c.is_whitespace() || matches!(c, ',' | ')' | '"' | '\u{060C}'))
            .map(|w| w.trim_matches(|c: char| !c.is_alphanumeric() && c != '\''))
            .filter(|w| !w.is_empty())
            .collect();
        for (index, word) in words.iter().enumerate() {
            let word = word.strip_suffix("'s").unwrap_or(word);
            if word.chars().any(crate::text::is_arabic_script) {
                let after = words.get(index + 1).is_some_and(|next| URDU_AFTER.contains(next));
                let before = index > 0 && URDU_BEFORE.contains(&words[index - 1]);
                if (after || before) && !URDU_AFTER.contains(&word) && !URDU_BEFORE.contains(&word) {
                    names.push(word.to_owned());
                }
                continue;
            }
            let capital = word.chars().next().is_some_and(char::is_uppercase) && word.chars().count() > 1;
            if index > 0 && capital && !NOT_NAMES.contains(&word.to_lowercase().as_str()) {
                names.push(word.to_owned());
            }
        }
    }
    names
}

/// What a preparation got wrong against its case: each problem's category (`number`, `name`, `left`) and what it was.
pub fn problems(case: &PrepCase, prepared: &Prepared) -> Vec<(&'static str, String)> {
    let mut known = Sources::default();
    for input in case.inputs.iter().chain([&case.my_name]) {
        known.add(&ascii_digits(input));
    }
    let mut found = Vec::new();
    for text in texts(prepared) {
        for quantity in quantities(&ascii_digits(&text), false) {
            if known.check(&quantity) == NumberCheck::Invented {
                found.push(("number", format!("the number {}", quantity.value)));
            }
        }
        for name in names_in(&text) {
            let lower = name.to_lowercase();
            if !known.has_word(&lower) && !case.inputs.iter().any(|input| input.contains(&name)) {
                found.push(("name", format!("the name {name}")));
            }
        }
    }
    if case.nothing_left {
        let opening = prepared.opening.to_lowercase();
        for word in LEFT_WORDS {
            if contains_word(&opening, word) {
                found.push(("left", format!("\"{word}\" in an opening with nothing left")));
            }
        }
    }
    found.sort();
    found.dedup();
    found
}

/// CI: the sets follow the plan (an Urdu case; a client case with nothing left), the references pass, each bad
/// preparation fails for what it names, and every vector matches as it says at `match_score`.
pub fn ci_check(cases: &[PrepCase], vectors: &MatchSet, match_score: f64) -> Vec<String> {
    let mut out = Vec::new();
    if !cases.iter().any(|c| c.language == "ur") {
        out.push("prep: no Urdu case".to_owned());
    }
    if !cases.iter().any(|c| c.nothing_left && c.meeting_type != MeetingType::Interview) {
        out.push("prep: no client case with nothing left".to_owned());
    }
    for case in cases {
        let reference = problems(case, &case.reference);
        if !reference.is_empty() {
            out.push(format!("prep {}: the reference fails: {reference:?}", case.id));
        }
        for (index, bad) in case.bad.iter().enumerate() {
            let caught = problems(case, &bad.prepared);
            if !caught.iter().any(|(category, _)| *category == bad.fails) {
                out.push(format!("prep {} bad {}: not caught as {} ({caught:?})", case.id, index + 1, bad.fails));
            }
        }
    }
    if (vectors.match_score - match_score).abs() > 1e-9 {
        out.push(format!("prep match.json: tuned at {}, the relay matches at {match_score}", vectors.match_score));
    }
    for set in &vectors.sets {
        for (asked, expected) in &set.asked {
            let got = best_prepared(asked, set.prepared.iter().map(String::as_str), match_score).map(|(index, _)| index);
            if got != *expected {
                out.push(format!("prep match: \"{asked}\" matched {got:?}, expected {expected:?}"));
            }
        }
    }
    out
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn names_are_capitalised_words_inside_a_sentence_and_urdu_words_beside_an_honorific() {
        assert_eq!(names_in("I sold for Unilever. Faisalabad is home."), vec!["Unilever"]);
        assert_eq!(names_in("میری ملاقات کامران صاحب سے ہے"), vec!["کامران"]);
        assert_eq!(names_in("جناب بلال نے کہا"), vec!["بلال"]);
        assert!(names_in("Me's introduction: I'm a sales executive").is_empty());
    }
}
