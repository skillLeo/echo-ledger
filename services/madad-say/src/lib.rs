//! What our user can say while a warning card is open, and the check that every sentence passes before it is shown.
//!
//! - [`ready`] gives finished sentences for a card, best first, in English, Arabic and Urdu, with the meaning in the language our
//!   user reads. They are shown when no better sentence came in time or when it failed the check. [`soft_yes`] does the same for
//!   "inshallah" and "we will see" without a day.
//! - [`read_back`] writes what our user reads aloud before both sides say yes: every point of the deal in a short sentence, and one
//!   question at the end.
//! - [`check`] says whether a sentence may be shown: only values, days and names it was allowed, each at its right place, nothing of
//!   the person's own rules, no yes, no promise and no discount that nobody decided. A [`Checked`] can only come from there.
//! - [`tells_a_rule`] says whether what our user typed has to stay here, before anybody hands it to a model.
//! - [`write::worth`] and [`write::names`] write a value and a name as these sentences do, for a sentence that is put together
//!   elsewhere.
//!
//! What goes in has the shapes of `docs/MADAD_CONTRACT.md` and `docs/MADAD_PACK.md`. Pure code: no network, no clock and no log. A
//! refusal is a fixed word ([`Reason`]), never a piece of the sentence, and no type here prints words, names or values.

mod allowed;
mod check;
mod date;
mod input;
mod read_back;
#[cfg(test)]
mod read_back_tests;
mod ready;
mod rule;
mod table;
#[cfg(test)]
mod tests;
mod typed_day;
mod value;
mod view;
pub mod write;

pub use allowed::{Allowed, Part};
pub use check::{Checked, Reason, check, tells_a_rule};
pub use date::Day;
pub use input::{Card, Lang, Names, Proof, Rule, Topic, Why, Worth};
pub use read_back::{LeftOut, MAX_POINTS, NotSaid, Point, ReadBack, read_back};
pub use ready::{MAX_WORDS, Ready, Sentence, ready, soft_yes};
