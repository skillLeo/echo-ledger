//! Which person's file a call has open. In the middle of a call our user can pick another person. From that moment nothing
//! of the old file may reach a screen, also when it was asked for before and comes late (docs/MADAD_CONTRACT.md, 6.4).
//!
//! **The number decides, never the id of the file.** Each choice gets a number that no other choice has, in this call or in
//! another one. Open one file, another, and the first one again: these are three choices, and an answer made for the first
//! one does not count for the third.
//!
//! What is started for a file goes out and comes back as a [`For`]. Only the call's [`OpenFile`] can open it, and it does so
//! only while the choice is still the same:
//!
//! ```
//! use madad_file::OpenFile;
//!
//! let mut file = OpenFile::new();
//! let _ = file.ticket(1, Some(("one", 1)));
//! let _ = file.picked(Some("one"));
//! let choice = file.choice();
//!
//! // Our user picks another person while the answer is on its way.
//! assert!(file.picked(Some("two")));
//! let answer = choice.with("a sentence about the first person");
//! assert_eq!(file.open(answer), None);
//! ```
//!
//! What the relay does:
//!
//! 1. It takes [`OpenFile::choice`] in the same step in which it reads the pack, the facts or the names that a request is made
//!    of, and wraps the answer with it ([`Choice::with`]).
//! 2. It tells [`OpenFile`] every `call.state`, every ticket, and when the server answers `404` for the pack. When one of these says
//!    `true`, the file is another one now. Then, before it works on anything else: it tells the checks, the deals and the
//!    record of the call [`OpenFile::file_id`], throws away what waits ([`OpenFile::keep`]), and asks for the pack of the new
//!    file, if there is one.
//! 3. It opens everything that comes back, right before it is used or sent. That holds for a pack, a first look, a sentence,
//!    an answer, what somebody missed, and the names that help an ear.
//!
//! The checks and the deals count the choices for themselves, each from its own first number. Those numbers stay inside them:
//! once a [`For`] is open, its content belongs to the file that is open now, so it is handed on with their own `pick()`.
//!
//! What was only said in the call is not made from a file. Captions, translations and red marks are never wrapped, and a
//! change of the file does not touch them.
//!
//! A [`For`] shows nothing without its [`OpenFile`]:
//!
//! ```compile_fail
//! fn read(made: madad_file::For<String>) -> String { made.what }
//! ```
//! ```compile_fail
//! fn forge(old: madad_file::For<String>, now: madad_file::Choice) -> madad_file::For<String> {
//!     madad_file::For { choice: now, ..old }
//! }
//! ```
//! ```compile_fail
//! fn invent() -> madad_file::Choice { madad_file::Choice(7) }
//! ```

#![forbid(unsafe_code)]

mod file;

pub use file::{Choice, Counts, For, OpenFile};
