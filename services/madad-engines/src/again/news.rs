//! What comes out of the loop: [`News`] in the words of the call's record, and one row of [`Counts`] without any word
//! that was said.

use std::fmt;

use madad_core::key_facts::Fact;
use serde::Serialize;

/// The state of the place, as in the record.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum State {
    /// Different engines heard the same.
    Clear,
    /// Still open: both readings and one question.
    Ask,
    /// An ordinary word that stayed open. No question.
    Unsure,
    /// What was heard is not enough, and no other engine could be asked ([`News::why`]). Never used for anything.
    NotChecked,
}

/// Why a place is not checked.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Why {
    /// The highest number of loops runs already.
    TooMany,
    /// The money for this call, or for all calls, is used up.
    Money,
    /// The call is over, or the feature was switched off.
    Stopped,
    /// No other engine answered: one alone is not enough, and neither are two ears when one of them was not sure.
    NoOtherEar,
    /// Heard, but nobody can read it as a number.
    Unreadable,
    /// The line is longer than a clip may be (30 seconds with the sound around it). Nothing left.
    TooLong,
}

/// One value that was heard at the place.
#[derive(Clone, PartialEq)]
pub struct Reading {
    /// `None`: these engines did not hear it.
    pub fact: Option<Fact>,
    /// How many different engines heard this.
    pub ears: usize,
}

impl fmt::Debug for Reading {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "Reading({}, {} ears)", if self.fact.is_some() { "heard" } else { "not there" }, self.ears)
    }
}

/// The short question our user can ask.
#[derive(Clone, PartialEq, Eq)]
pub struct Question {
    pub language: String,
    /// `15% or 50%?`
    pub text: String,
}

impl fmt::Debug for Question {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "Question({})", self.language)
    }
}

/// The end of one loop.
#[derive(Clone, PartialEq)]
pub struct News {
    pub line_id: String,
    pub state: State,
    /// What was said, when it is clear. `None` with [`State::Clear`]: nobody said it.
    pub fact: Option<Fact>,
    /// The words that stand there from now on, when they are not ear 1's own. Empty: nobody said it.
    pub words: Option<String>,
    /// How many different engines heard what is clear.
    pub ears: usize,
    /// Listens that were started, 0 to 3.
    pub tries: u32,
    /// As in the [`super::Place`]: 1 for the first time, one more each time the user asks again.
    pub round: u32,
    /// Every value that was heard, in the order it came.
    pub readings: Vec<Reading>,
    /// Only with [`State::Ask`].
    pub question: Option<Question>,
    /// Only with [`State::NotChecked`].
    pub why: Option<Why>,
}

impl fmt::Debug for News {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("News")
            .field("state", &self.state)
            .field("changed", &self.words.is_some())
            .field("ears", &self.ears)
            .field("tries", &self.tries)
            .field("round", &self.round)
            .field("readings", &self.readings)
            .field("why", &self.why)
            .finish_non_exhaustive()
    }
}

/// The red line is there, or the next listen began. Said while the loop runs, for a place that the user sees.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct Checking {
    pub tries: u32,
}

/// One row for the statistics: engines, times, money. No words, no names, no line.
#[derive(Debug, Clone, PartialEq, Eq, Serialize)]
pub struct Counts {
    pub state: State,
    pub why: Option<Why>,
    pub tries: u32,
    /// From the start of the loop to its end.
    pub ms: i64,
    /// Everything together; a question without a bill counts at its highest price.
    pub micro_usd: u64,
    pub listens: Vec<Listen>,
}

/// One question to one engine or judge.
#[derive(Debug, Clone, PartialEq, Eq, Serialize)]
pub struct Listen {
    /// The id of the engine or judge.
    pub engine: &'static str,
    /// When it was started, from the start of the loop.
    pub at_ms: i64,
    /// Until its answer, or until the loop ended.
    pub ms: i64,
    pub micro_usd: u64,
    /// `vote`, or one word for why it is none: `other`, `cannot_tell`, `empty`, `elsewhere`, `late`, `no_money`,
    /// `timeout`, ...
    pub answer: &'static str,
    /// Whether it heard what is clear now. `None` without a vote or when nothing is clear.
    pub right: Option<bool>,
}

/// What [`super::Again::listen`] gives back.
#[derive(Debug, Clone, PartialEq)]
pub struct Done {
    pub news: News,
    pub counts: Counts,
}
