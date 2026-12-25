//! From words to the facts of the contract. The app needs it when a line ends and when no ear 2 answers; the relay needs the
//! same after ear 2 has heard the line. Written once, so both always mean the same. The rules themselves are
//! `madad_core::{key_facts, names, settle}`.

use madad_core::names::NameList;

use crate::input::{HeardWord, Settled};
use crate::output::SecondEar;
use crate::record::Fact;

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

/// The facts of a line ear 1 has finished, all `held` and still without ids: value, places in the text, the sound of each.
pub fn of_line(heard: &str, lang: Option<&str>, words: &[HeardWord], names: &NameList) -> Vec<Fact> {
    let _ = (heard, lang, words, names);
    todo!()
}

/// What ear 2's words mean for the line (`madad_core::settle`): the words to show, and each fact `clear`, `held` for the
/// quiet check, or `checking` with both readings. Ready to go back as `Input::Settled`.
pub fn with_ear2(job: &SecondEar, ear2: &Ear2Words, names: &NameList) -> Settled {
    let _ = (job, ear2, names);
    todo!()
}
