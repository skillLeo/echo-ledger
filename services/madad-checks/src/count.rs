//! How often the checks spoke, and which rule kept them quiet. Names of rules and numbers: never a word, a name or a value.

use std::collections::BTreeMap;

use serde::Serialize;

#[derive(Clone, Default, Debug, PartialEq, Serialize)]
pub struct Counts {
    /// Finished lines of both sides.
    pub lines: u32,
    /// First looks that were asked for, that came in time, and that did not fit the question.
    pub looks: u32,
    pub answers: u32,
    pub lies: u32,
    /// Cards that were given out, each once.
    pub cards: u32,
    /// The rule that kept a number or a card back, and how often.
    pub quiet: BTreeMap<&'static str, u32>,
}

impl Counts {
    pub(crate) fn kept_quiet(&mut self, rule: &'static str) {
        *self.quiet.entry(rule).or_default() += 1;
    }
}
