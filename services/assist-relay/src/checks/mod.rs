//! The checks during a captioned call: what the rules of `madad-checks` need from outside. The rules themselves stand in
//! that crate and know no network and no clock.
//!
//! - [`look`]: the question to a small model about one line, its answer, and what it cost.
//! - [`used`]: what every kind of question may use, asked before it leaves.
//! - [`pack`]: what is known about the person, from the server.
//! - [`say`]: the sentence that our user can say, from a model or from the table, and never one that was not checked.
//! - `stream`: one question whose answer comes in pieces, for the first look and for the sentences.
//! - [`web`]: a question about a public fact, on its way to the web.
//! - [`run`]: one call, from its lines to its cards.
//! - [`try_it`]: one sentence that our user typed, on the same way, without a call.
//! - [`missed`]: "What did I miss?", the last minute in at most three points.

pub mod look;
pub mod missed;
pub mod pack;
pub mod run;
pub mod say;
mod stream;
pub mod try_it;
pub mod used;
pub mod web;
