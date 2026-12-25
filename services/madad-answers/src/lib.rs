//! Answers a question from what was said in this call and from the person's file.
//!
//! [`answer`] takes the question, the call pack (`docs/MADAD_PACK.md`) and what this call holds so far, and gives one sentence with
//! its proof, or "I am not sure". A question is answered only when all of its words are one of the forms in `data/forms.json`. Every
//! word of an answer comes from `data/answers.json`, every value from a fact that has a proof, and every sentence went through [`madad_say::check`]. A yes, "included" and "agreed" are never repeated from a question or a model: they
//! are written only from the state of a fact.
//!
//! [`is_wish`] tells a wish for a sentence ("how do I tell them …") from a question. The sentence is written elsewhere.
//!
//! Pure code: no model, no network, no clock and no log. No type here prints words, names or values.

mod about;
mod answer;
mod forms;
mod input;
mod table;
mod wish;

pub use answer::{Answer, From, Reply, answer, not_sure};
pub use input::{By, Call, Item, Known, Look, Pack, Question};
pub use wish::is_wish;
