//! The way to the worker: one queue, in the order things came. Nobody who puts something in ever waits, however busy the
//! worker is. Only ear 1's words are many, so only they are dropped when too much waits, and counted; what the app
//! records, what a window asks for and what the relay says is little and always goes in. When the worker is gone,
//! everything is dropped and nothing else happens.

use std::sync::Arc;
use std::sync::atomic::{AtomicBool, AtomicU64, AtomicUsize, Ordering};
use std::sync::mpsc::{Receiver, RecvTimeoutError, Sender, channel};
use std::time::Duration;

use madad_record::input::{Command, Relay, SpokenTo};
use madad_record::output::Message;

use super::recorded::{Recorded, Time};

/// So many things wait before words are dropped: more than a minute of two people who talk at the same time.
pub const MOST_WAITING: usize = 2_000;

/// What ear 1 heard, for the record of the recording it is of.
pub use crate::stt::heard::Told;

/// A window that follows the call.
pub trait Reader: Send {
    fn is_there(&self) -> bool;
    /// `false`: it is gone, and gets nothing more.
    fn give(&self, message: &Message) -> bool;
}

/// What the relay says about one call.
pub enum FromRelay {
    /// It can be reached again, or not any more, or it is there again and does not know the call.
    Is(Relay),
    /// A result, as `madad_record::input` has it: `{"in": "settled", "data": {...}}`.
    Result(String),
    /// A web page that follows the call wants all of it as it is now ([`super::relay::Link::whole`]).
    Whole,
}

// Words are the largest and by far the most: a box for each would only be more work.
#[allow(clippy::large_enum_variant)]
pub enum Order {
    Heard(Told),
    /// The call the app records at this moment; `None`: it records no call.
    Recorded(Option<Recorded>, Time),
    Command(Command),
    /// How the people of the call that is recorded as `recording` are spoken to.
    SpokenTo {
        recording: Arc<str>,
        said: SpokenTo,
    },
    /// The window `label` follows from message `from` on, or from a snapshot with the newest `lines` lines.
    Follow {
        label: String,
        from: Option<u64>,
        lines: Option<usize>,
        reader: Box<dyn Reader>,
    },
    Relay {
        call: Arc<str>,
        says: FromRelay,
    },
    /// The switch went off.
    Stop,
}

#[derive(Default)]
struct Counts {
    waiting: AtomicUsize,
    dropped: AtomicU64,
    is_shut: AtomicBool,
}

/// Puts things into the queue. Every copy leads to the same worker.
#[derive(Clone)]
pub struct Door {
    orders: Sender<Order>,
    counts: Arc<Counts>,
}

/// The worker's side of the queue.
pub struct Orders {
    orders: Receiver<Order>,
    counts: Arc<Counts>,
}

/// What the worker finds when it looks for the next thing.
#[allow(clippy::large_enum_variant)]
pub enum Next {
    Order(Order),
    /// The time is up.
    Nothing,
    /// Nobody can put anything in any more.
    Closed,
}

pub fn queue() -> (Door, Orders) {
    let (sender, receiver) = channel();
    let counts = Arc::<Counts>::default();
    (
        Door {
            orders: sender,
            counts: counts.clone(),
        },
        Orders {
            orders: receiver,
            counts,
        },
    )
}

impl Door {
    /// `false`: the worker is gone.
    pub fn put(&self, order: Order) -> bool {
        if self.counts.is_shut.load(Ordering::Relaxed) {
            return false;
        }
        let many = matches!(order, Order::Heard(_))
            && self.counts.waiting.load(Ordering::Relaxed) >= MOST_WAITING;
        if many {
            self.counts.dropped.fetch_add(1, Ordering::Relaxed);
            return true;
        }
        self.counts.waiting.fetch_add(1, Ordering::Relaxed);
        let is_there = self.orders.send(order).is_ok();
        if !is_there {
            self.counts.waiting.fetch_sub(1, Ordering::Relaxed);
        }
        is_there
    }
}

impl Orders {
    /// What shuts the door when the worker can't take anything any more. In a release build a thread that broke still
    /// holds its end of the queue, and everything would wait there for ever.
    pub fn shutter(&self) -> impl FnOnce() + Send + 'static {
        let counts = self.counts.clone();
        move || counts.is_shut.store(true, Ordering::Relaxed)
    }

    /// The next thing, waited for as long as `wait` says; without it, until something comes.
    pub fn next(&self, wait: Option<Duration>) -> Next {
        let next = match wait {
            Some(wait) => self.orders.recv_timeout(wait),
            None => self
                .orders
                .recv()
                .map_err(|_| RecvTimeoutError::Disconnected),
        };
        match next {
            Ok(order) => {
                self.counts.waiting.fetch_sub(1, Ordering::Relaxed);
                Next::Order(order)
            }
            Err(RecvTimeoutError::Timeout) => Next::Nothing,
            Err(RecvTimeoutError::Disconnected) => Next::Closed,
        }
    }

    /// How many words were dropped since this was last asked.
    pub fn dropped(&self) -> u64 {
        self.counts.dropped.swap(0, Ordering::Relaxed)
    }
}
