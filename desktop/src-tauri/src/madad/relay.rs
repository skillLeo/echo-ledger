//! The way to the relay, for one call. Whatever joins the two later (MA-04c) stands behind [`Link`]; the worker and the
//! record do not change with it.

use std::sync::Arc;

use madad_record::keeper::Now;
use madad_record::output::Out;

/// The one line to the relay for one call.
pub trait Link: Send {
    /// Takes what the record gives out, each thing once and in the order it must arrive: every message of the stream,
    /// and between them the jobs (services/madad-record/README.md, "What the relay gets"). It never waits; what it can't
    /// send at once it keeps or drops. `now` is the moment it was given out (`rec_ms` is a job's `at_ms`).
    /// It works on the record's thread: a lock it holds when something breaks there is never open again ([`super::apart`]).
    ///
    /// `false`: the relay can't be reached. The record is told so at once and does what the contract says for that:
    /// checks are paused, lines settle by themselves, doubts end in time. When the relay is there again, the link says
    /// so through the worker's door (`FromRelay::Is`), and the results come that way too.
    fn give(&mut self, now: Now, out: &Out) -> bool;
}

/// Makes the link of a new call from the call's id. It is called on the thread of the call's record.
pub type Links = Arc<dyn Fn(&Arc<str>) -> Box<dyn Link> + Send + Sync>;

/// There is no connection yet, or the call has none (it keeps nothing): nothing leaves this computer.
pub struct Unreachable;

/// Calls without a relay.
pub fn none() -> Links {
    Arc::new(|_| Box::new(Unreachable))
}

impl Link for Unreachable {
    fn give(&mut self, _now: Now, _out: &Out) -> bool {
        false
    }
}
