//! The checks during a captioned call: what the rules of `madad-checks` need from outside. The rules themselves stand in
//! that crate and know no network and no clock.
//!
//! - [`look`]: the question to a small model about one line, its answer, and what it cost.
//! - [`used`]: what every kind of question may use, asked before it leaves.
//! - [`pack`]: what is known about the person, from the server.
//! - [`say`]: the sentence that our user can say, from a model or from the table, and never one that was not checked.
//! - [`run`]: one call, from its lines to its cards.

pub mod look;
pub mod pack;
pub mod run;
pub mod say;
pub mod used;
