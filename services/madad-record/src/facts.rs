//! From words to the facts of the contract, and from facts back to words. The app needs it when a line ends and when no
//! ear 2 answers; the relay needs the same after ear 2 has heard the line. Written once, so both always mean the same.
//! The rules of hearing themselves are `madad_core::{key_facts, names, settle}`.
//!
//! Pure functions: the same words always give the same facts. No text, whatever is in it, may make them panic.

use madad_core::names::NameList;

use crate::input::{HeardWord, Settled};
use crate::output::SecondEar;
use crate::record::{Ear, Fact, Place, Question, Reading, Shown};

/// A finished line as ear 1 gave it.
#[derive(Clone, Copy)]
pub struct HeardLine<'a> {
    pub text: &'a str,
    pub lang: &'a str,
    pub start_ms: u64,
    pub end_ms: u64,
    pub words: &'a [HeardWord],
}

/// What ear 2 heard in the sound of one line.
#[derive(Clone)]
pub struct Ear2Words {
    pub text: String,
    pub lang: Option<String>,
    /// Its words with their place in the recording, when the engine gives them.
    pub words: Vec<HeardWord>,
    /// How long it took after the end of the line.
    pub ms: u64,
}

/// The line against its translation.
pub struct InTranslation {
    /// For each fact of the line, in the same order: where the translation says it.
    pub places: Vec<Option<Place>>,
    /// Where it says something else than fact number `k` (`Some(k)`), or something nobody said (`None`).
    pub doubt: Vec<(Option<usize>, Place)>,
    /// The words of the line that a second try must keep: what the first one left out or changed.
    pub keep: Vec<String>,
}

/// Where the facts of a line that is still spoken stand, in the order of the text: kind and place. They are painted grey
/// from their first moment, so a price never goes white, grey and white again.
pub fn moving(text: &str, lang: &str, names: &NameList) -> Vec<(String, Place)> {
    let _ = (text, lang, names);
    Vec::new()
}

/// A line ear 1 has finished: the words to show (a name the way the user writes it) and its facts, all `held`, without
/// ids, in the order of the shown words.
pub fn finished(line: &HeardLine, names: &NameList) -> (Shown, Vec<Fact>) {
    let _ = names;
    (Shown { text: line.text.to_string(), from: Ear::Ear1, names: false, corrected: false, stable: None }, Vec::new())
}

/// The facts of [`finished`] when no second ear answered in time: what one ear is enough for becomes `clear`, everything
/// else stays `held`.
pub fn alone(line: &HeardLine, facts: Vec<Fact>) -> Vec<Fact> {
    let _ = line;
    facts
}

/// What ear 2's words mean for the line (`madad_core::settle`): the words to show, and each fact `clear`, `held` for the
/// quiet check, or `checking` with both readings. Ready to go back as `Input::Settled`.
pub fn with_ear2(job: &SecondEar, ear2: &Ear2Words, names: &NameList) -> Settled {
    let _ = (job, ear2, names);
    todo!()
}

/// Compares every fact of the line with its translation.
pub fn translated(shown: &str, facts: &[Fact], from: &str, translation: &str, to: &str, names: &NameList) -> InTranslation {
    let _ = (shown, from, translation, to, names);
    InTranslation { places: vec![None; facts.len()], doubt: Vec::new(), keep: Vec::new() }
}

/// Which of the readings of an open question the line says: the only one that is in it, otherwise none.
pub fn answers(open: &Fact, line: &str, lang: &str, facts: &[Fact]) -> Option<usize> {
    let _ = (open, line, lang, facts);
    None
}

/// "15% or 50%?" in the language of the text. `None`: this kind cannot be written from its value in that language.
pub fn either(kind: &str, readings: &[Reading], lang: &str) -> Option<String> {
    let _ = (kind, lang);
    let words: Vec<&str> = readings.iter().map(|r| r.text.as_str()).collect();
    (words.len() > 1).then(|| format!("{}?", words.join(" or ")))
}

/// The short question our user can ask, in the language of the one who said it, with its meaning in our user's.
pub fn question(kind: &str, readings: &[Reading], lang: &str, mine: &str) -> Option<Question> {
    let _ = (kind, readings, lang, mine);
    None
}
