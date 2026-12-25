//! One call: gives the numbers, holds the lines, keeps the limits.

use crate::input::Input;
use crate::output::{Message, Out};
use crate::record::CallState;

/// The two clocks at this moment.
#[derive(Clone, Copy, Debug)]
pub struct Now {
    /// The computer's steady clock in ms. It never stands still: every limit uses it.
    pub steady_ms: u64,
    /// The recording's clock in ms: 0 is its first sample, and it stands still in a pause. It becomes `at_ms`.
    pub rec_ms: u64,
}

/// What the server's settings decide.
#[derive(Clone, Copy, Debug)]
pub struct Settings {
    /// `ears.mode = all`: every line of our user goes to ear 2. Otherwise only one with a fact, a name or an unsure word.
    pub hear_all_of_me: bool,
}

/// Holds one call from its first message to its last. Never panics on anything it is given: what it cannot use it drops
/// and counts.
pub struct Keeper {}

impl Keeper {
    /// A new call. `state` is the whole `call.state` (section 6.4) and leaves as message 1.
    pub fn new(call: &str, now: Now, state: CallState, settings: Settings) -> (Self, Vec<Out>) {
        let _ = (call, now, state, settings);
        todo!()
    }

    /// Something came in. Returns what leaves now, in this order.
    pub fn take(&mut self, now: Now, input: Input) -> Vec<Out> {
        let _ = (now, input);
        todo!()
    }

    /// The same for a text from the relay. An unknown or unreadable one is dropped and counted.
    pub fn take_json(&mut self, now: Now, text: &str) -> Vec<Out> {
        let _ = (now, text);
        todo!()
    }

    /// Time has passed. Call it at `next_ms`, and first of all when the computer wakes up.
    pub fn tick(&mut self, now: Now) -> Vec<Out> {
        let _ = now;
        todo!()
    }

    /// When `tick` is due next, on the steady clock. `None`: nothing is open.
    pub fn next_ms(&self) -> Option<u64> {
        todo!()
    }

    /// A late reader (section 8): every message from number `from` on when they are still here (about 2 minutes), otherwise
    /// a snapshot in parts of at most 64 KiB with at most the newest `lines` lines.
    pub fn catch_up(&self, from: Option<u64>, lines: Option<usize>) -> Vec<Message> {
        let _ = (from, lines);
        todo!()
    }

    /// Counts for the log and the measurements: never a word, a name or a value.
    pub fn counts(&self) -> Counts {
        todo!()
    }
}

#[derive(Clone, Default, Debug)]
pub struct Counts {
    pub messages: u64,
    pub lines: u64,
    /// Words shown, and how many of them changed behind the last two (the goal is fewer than 1 in 100).
    pub words: u64,
    pub changed_behind: u64,
    /// Results that were made from an old text, came too late, belonged to another file, or could not be read.
    pub old_text: u64,
    pub late: u64,
    pub other_file: u64,
    pub unreadable: u64,
}
