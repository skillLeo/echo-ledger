//! The way to the relay, for one call. Whatever joins the two later (MA-04c) stands behind [`Link`]; the worker and the
//! record do not change with it.

use std::sync::Arc;

use madad_record::keeper::Now;
use madad_record::output::{Message, Out};

/// The one line to the relay for one call.
pub trait Link: Send {
    /// Takes what the record gives out, each thing once and in the order it must arrive: every message of the stream,
    /// and between them the jobs (services/madad-record/README.md, "What the relay gets"). It never waits; what it can't
    /// send at once it keeps or drops. `now` is the moment it was given out (`rec_ms` is a job's `at_ms`).
    /// It works on the record's thread: a lock it holds when something breaks there is never open again ([`super::apart`]).
    ///
    /// `false`: the relay can't be reached. The record is told so at once and does what the contract says for that:
    /// checks are paused, lines settle by themselves, doubts end in time. When the relay is there again, the link says
    /// so through the worker's door (`FromRelay::Is`), and the results come that way too. A loss that no `false` told yet
    /// is said there first: only what changes for the record brings the `call.state` that a connection begins with.
    ///
    /// One message comes more than once. The relay takes part while the checks are on and there are captions to check, and
    /// after the recording for what still comes; each time that begins again, the last `agreed.changed` follows right
    /// behind that `call.state`, as it was, with its old `seq`. A relay that is new, or that was away while our user said
    /// by hand that the other side agrees, would go on from an older version of the deal, and the record drops those.
    fn give(&mut self, now: Now, out: &Out) -> bool;

    /// The whole call as it is now, in its parts, for a web page that follows it. Only when the relay asked for it
    /// (`FromRelay::Whole`).
    fn whole(&mut self, parts: Vec<Message>);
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

    fn whole(&mut self, _parts: Vec<Message>) {}
}
