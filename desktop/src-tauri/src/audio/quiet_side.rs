//! When a side that sends nothing is quiet, and when its sound is only on its way.
//!
//! The caption streams are given a quiet side's silence as time passes (`live_feed`, `both_sides`). Silence that is given too
//! early can never be taken back: the sound it stood for comes behind it, in the middle of a word too, and every later word of
//! the side stands too late by as much. So nothing is quiet while the computer holds the sound up, and that shows in two ways:
//!
//! - The recorder itself stood still. It looks at its sides ten times a second, so it knows, and first lets come what
//!   waited beside it.
//! - A side that sends all the time stops. A microphone sends its quiet too, so does a Mac, and so does a call app on Windows as
//!   long as the call lasts: it is late, for as long as sound can be late at all.
//!
//! No device and no clock: it is told what came and what time it is.

use super::types::TARGET_RATE;

const RATE: u64 = TARGET_RATE as u64;

/// How far a quiet side's stream stays behind the recording, in frames (0.3 s): its next sound may arrive that late and
/// still stands where it was said.
pub const BEHIND: u64 = RATE * 3 / 10;

/// More than this between two looks (0.2 s), and the recorder was held up. With the 0.1 s that may lie between a packet and
/// the look before, whatever is shorter stays within [`BEHIND`].
const HELD_UP_NS: u64 = 200_000_000;

/// So long what waited beside the recorder may take to come (0.3 s).
const COMES_WITHIN_NS: u64 = 300_000_000;

/// A side whose sound had no gap for this long, in frames (3 s), sends its quiet too.
const ALWAYS_SENDS: u64 = RATE * 3;

/// Such a side may be this late, in frames (2.5 s; Windows keeps two seconds of a device for us). After it, it has really
/// stopped: its device was pulled out, or its program was closed.
const MOST_LATE: u64 = RATE * 5 / 2;

/// What is known of both sides (index [`super::types::Channel::index`]).
#[derive(Debug, Default)]
pub struct QuietSides {
    /// From which frame to which each side's newest sound goes without a gap.
    runs: [(u64, u64); 2],
    /// When the recorder looked last (time awake).
    looked_ns: Option<u64>,
    /// It was held up: the frame up to which a quiet side was quiet for sure before that, and until when it waits.
    held_up: Option<(u64, u64)>,
}

impl QuietSides {
    /// Sound of this side stands from frame `from` to `to`.
    pub fn sound(&mut self, side: usize, from: u64, to: u64) {
        let run = &mut self.runs[side];
        if from > run.1 + BEHIND {
            run.0 = from;
        }
        run.1 = to;
    }

    /// The recorder runs at this moment (time awake). `now` is the frame that is now at a moment, by all that came before.
    pub fn look(&mut self, awake_ns: u64, now: impl Fn(u64) -> u64) {
        let last = self.looked_ns.unwrap_or(awake_ns);
        self.looked_ns = Some(awake_ns.max(last));
        if awake_ns.saturating_sub(last) > HELD_UP_NS {
            // Held up once more before all has come: what was sure the first time still is, and no more.
            let sure = self.held_up.filter(|(_, until)| last < *until).map_or_else(|| now(last).saturating_sub(BEHIND), |(sure, _)| sure);
            self.held_up = Some((sure, awake_ns + COMES_WITHIN_NS));
        }
    }

    /// Up to which frame this side was quiet for sure if nothing of it has come, when `now` is the frame that is now.
    pub fn quiet_to(&self, side: usize, now: u64, awake_ns: u64) -> u64 {
        let (from, to) = self.runs[side];
        if to - from >= ALWAYS_SENDS && now.saturating_sub(to) <= MOST_LATE {
            return to;
        }
        match self.held_up {
            Some((sure, until)) if awake_ns < until => sure,
            _ => now.saturating_sub(BEHIND),
        }
    }

    /// The recording is paused at frame `at`. The devices are opened anew after it: how they send is seen again.
    pub fn paused(&mut self, at: u64) {
        self.runs = [(at, at); 2];
    }
}
