//! The checks during a captioned call: what the rules of `madad-checks` need from outside. The rules themselves stand in
//! that crate and know no network and no clock.
//!
//! - [`look`]: the question to a small model about one line, its answer, and what it cost.
//! - [`used`]: what every request used, for the bill.
//! - [`run`]: one call, from its lines to its cards.
//! - [`missed`]: "What did I miss?", the last minute in at most three points.

pub mod look;
pub mod missed;
pub mod run;
pub mod used;
