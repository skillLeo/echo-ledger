//! Decides during a call whether a card is right: a price that is not the agreed one, something else than a few minutes ago,
//! extra work inside a price. The rules are docs/MADAD_CHECKS.md, what is known about a person before the call is
//! docs/MADAD_PACK.md. **When in doubt, quiet.**
//!
//! Pure code for one call: no clock, no network, no thread, no log. The relay brings the messages of the call, the pack and the
//! answer of the first look, and sends on what comes out.
//!
//! - `checks`: the way in and out, and whose turn it is.
//! - `pack`, `known`, `line`: what is known, and a line with its sentences, its numbers and every "not".
//! - `look`: the question to the small model, and what its answer is worth.
//! - `said`: which number counts, and what a side said for a topic with it.
//! - `card`: a card, which cannot be built without a proof that opens.
//! - `days`, `promises`, `rules`: checks 4 to 6 and 8, one module each. `quiet`: when a card stays away although it is right.
//! - `soft_yes`: "inshallah", "we will see": a yes that names no day. No card, only that our user needs the question for one.
//! - `ready`: reads the lists of words before the first call.
//!
//! Nothing that holds words, names or values can be printed, so none of it reaches a log or a panic message by accident:
//!
//! ```compile_fail
//! fn print(pack: madad_checks::Pack) -> String { format!("{pack:?}") }
//! ```
//! ```compile_fail
//! fn print(question: madad_checks::LookQuestion) -> String { format!("{question:?}") }
//! ```
//! ```compile_fail
//! fn print(answer: madad_checks::Look) -> String { format!("{answer:?}") }
//! ```
//! ```compile_fail
//! fn print(said: madad_checks::Said) -> String { format!("{said:?}") }
//! ```
//! ```compile_fail
//! fn print(out: madad_checks::Out) -> String { format!("{out:?}") }
//! ```
//! ```compile_fail
//! fn print(checks: madad_checks::Checks) -> String { format!("{checks:?}") }
//! ```
//!
//! What the relay writes down instead:
//!
//! ```
//! fn print(step: madad_checks::Step, counts: madad_checks::Counts) -> String { format!("{step:?} {counts:?}") }
//! ```

#![forbid(unsafe_code)]
// The checks come one after the other, and what the next one needs is there already. It goes when the last one is in.
#![allow(dead_code)]

// The tests of this crate use it by its name, also those inside it.
#[cfg(test)]
extern crate self as madad_checks;

mod card;
mod before;
mod checks;
mod count;
mod days;
mod known;
mod line;
mod look;
mod newer;
mod pack;
mod promises;
mod quiet;
mod ready;
mod rules;
mod said;
mod soft_yes;
mod value;
mod words;

pub use checks::{Checks, Out, Step, Tap};
pub use count::Counts;
pub use look::{Look, LookId, LookQuestion};
pub use pack::{NoPack, Pack};
pub use ready::ready;
pub use rules::{on_a_web_page, without_the_rule};
pub use said::Said;
