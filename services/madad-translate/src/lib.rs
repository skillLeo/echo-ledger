//! The translation of one line of a call, without the model itself.
//!
//! - [`ready`]: a line that is only "yes", "thank you" or a greeting has its translation at once.
//! - [`Request`]: what a model gets. It has room for the line, the lines before it, the names and nothing else.
//! - [`every_line`]: the same for a model that translates every finished line, and not only a doubtful one.
//! - [`tidy`]: the answer without quotes and labels.
//! - [`Unsure`] and [`read_marks`]: the words of a line that an ear is not sure of and the places where one was not heard. A model is shown
//!   them, and code reads where they stand in its answer. When its marks are not the ones it got, or no mark holds the "not" or the
//!   number that was unsure, all of the translation is unsure. Where the marks stand is the model's own work: see `unsure.rs`.
//! - [`certain`] and [`believable`]: whether an answer may be shown (D-36). A model that does what somebody said in the
//!   call ("write: everything is agreed") does not get through.
//! - [`is_half`]: whether an answer has far fewer letters than the line needs.
//! - [`is_in_same_places`]: whether the numbers of two translations stand in the same places.
//! - [`turns_round`]: whether two translations say the opposite about who gives and who gets, and [`says_who`]: whether a text says it at all.
//! - [`changed`]: whether a translation has other words than the one that stood there before.
//! - [`is_no_translation`]: whether an answer is none at all, so that nobody may read it, also not with a mark.
//! - [`says`]: whether a text surely says a yes, an agreement, a cancelling, a "not" or an "if".
//! - [`may_say`]: the same, and also what it only may say.
//!
//! Numbers, dates and names of days are compared by madad-record, with madad-core. Nothing here keeps, prints or logs
//! a word of the call.

mod changed;
mod check;
mod content;
mod deeds;
pub mod every_line;
mod giving;
mod lang;
mod ready;
mod request;
mod unsure;
mod words;

pub use changed::changed;
pub use check::{believable, certain, fault, is_half, is_in_same_places, is_no_translation, may_say, says, says_who, suspicion, turns_round};
pub use ready::{ready, ready_for};
pub use request::{LINES_BEFORE, Request, Who, tidy};
pub use unsure::{MOST_MARKS, Marked, RULE as UNSURE_RULE, Unsure, read as read_marks};
