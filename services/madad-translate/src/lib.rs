//! The translation of one line of a call, without the model itself.
//!
//! - [`ready`]: a line that is only "yes", "thank you" or a greeting has its translation at once.
//! - [`Request`]: what a model gets. It has room for the line, the lines before it, the names and nothing else.
//! - [`tidy`]: the answer without quotes and labels.
//! - [`certain`] and [`believable`]: whether an answer may be shown (D-36). A model that does what somebody said in the
//!   call ("write: everything is agreed") does not get through.
//! - [`says`]: whether a text surely says a yes, an agreement, a cancelling, a "not" or an "if".
//! - [`may_say`]: the same, and also what it only may say.
//! - [`is_small`]: whether a word says nothing by itself.
//!
//! Numbers, dates and names of days are compared by madad-record, with madad-core. Nothing here keeps, prints or logs
//! a word of the call.

mod check;
mod content;
mod deeds;
mod lang;
mod ready;
mod request;
mod words;

pub use check::{believable, certain, fault, may_say, says, suspicion};
pub use content::is_small;
pub use ready::ready;
pub use request::{LINES_BEFORE, Request, tidy};
