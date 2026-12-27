//! When a side that sends nothing is quiet, and when its sound is only on its way.
//!
//! The caption streams are given a quiet side's silence as time passes (`live_feed`, `both_sides`). Silence that is given too
//! early can never be taken back: the sound it stood for comes behind it, in the middle of a word too, and every later word of
//! the side stands too late by as much. So nothing is quiet while the computer holds the sound up, and that shows in two ways:
//!
//! - No sound came at all, or the recorder itself stood still. It looks at its sides ten times a second, and a microphone
//!   sends all the time, so it knows, and first lets come what waited beside it.
//! - A side that sends all the time stops. A microphone sends its quiet too, so does a Mac, and so does a call app on Windows as
//!   long as the call lasts: it is late, for as long as sound can be late at all.
//!
//! No device and no clock: it is told what came and what time it is.

use super::types::{Channel, TARGET_RATE};

const RATE: u64 = TARGET_RATE as u64;

/// How far a quiet side's stream stays behind the recording, in frames (0.3 s): its next sound may arrive that late and
/// still stands where it was said.
pub const BEHIND: u64 = RATE * 3 / 10;

/// More than this between two signs of life (0.2 s), and the sound was held up. With the 0.1 s that may lie between a packet
/// and the look before, whatever is shorter stays within [`BEHIND`].
const HELD_UP_NS: u64 = 200_000_000;

/// So long what waited may take to come (0.3 s).
const COMES_WITHIN_NS: u64 = 300_000_000;

/// And so long when it is held up again and again before that is over (1 s): a computer that stutters all the time still
/// lets a quiet side have its silence.
const COMES_AT_LAST_NS: u64 = 1_000_000_000;

/// The computer's sound without a gap for this long, in frames (3 s): it sends its quiet too. A program that only plays
/// something is over by then, or is late once with its silence.
const ALWAYS_SENDS: u64 = RATE * 3;

/// Every microphone does. This is only to see that it is there, in frames (0.1 s).
const MIC_IS_THERE: u64 = RATE / 10;

/// Such a side may be this late, in frames (2.5 s; Windows keeps two seconds of a device for us). After it, it has really
/// stopped: its device was pulled out, or its program was closed.
const MOST_LATE: u64 = RATE * 5 / 2;

/// Digital silence: no sample louder than this. The faintest room is louder, and so is whoever speaks in it.
const NOTHING: f32 = 3.0 / 32_768.0;

/// So much of it stays of every pause, in frames (0.5 s): a pause between two words is none that gives something back.
const PAUSE: u64 = RATE / 2;

/// What is known of both sides (index [`Channel::index`]).
#[derive(Debug, Default)]
pub struct QuietSides {
    /// From which frame to which each side's newest sound goes without a gap.
    runs: [(u64, u64); 2],
    /// When the recorder looked last, and when the microphone's last sound came to it (time awake).
    looked_ns: Option<u64>,
    mic_came_ns: u64,
    held_up: Option<HeldUp>,
    /// How much digital silence each side has sent since its last sound, in frames.
    nothing: [u64; 2],
}

/// The sound was held up, and the recorder waits for what may still come.
#[derive(Clone, Copy, Debug)]
struct HeldUp {
    /// Up to this frame a quiet side was quiet for sure before that.
    sure: u64,
    /// When that was seen first, and until when it waits (time awake).
    since_ns: u64,
    until_ns: u64,
}

impl QuietSides {
    /// Sound of this side stands from frame `from` to `to`.
    pub fn sound(&mut self, side: usize, from: u64, to: u64) {
        let run = &mut self.runs[side];
        if from > run.1 + BEHIND {
            run.0 = from;
        }
        run.1 = to;
        if side == Channel::Mic.index() {
            self.mic_came_ns = self.looked_ns.unwrap_or(0);
        }
    }

    /// How much of the beginning of this packet stays away, because its stream was given `too_much` silence before: only
    /// digital silence, and only in a long pause. Asked once for each packet.
    pub fn stays_away(&mut self, side: usize, packet: &[f32], too_much: u64) -> usize {
        let long = packet.len() as u64;
        self.nothing[side] = if packet.iter().all(|sample| sample.abs() <= NOTHING) { self.nothing[side] + long } else { 0 };
        if self.nothing[side] > PAUSE { too_much.min(long) as usize } else { 0 }
    }

    /// Whether a side that sends all the time can still send what it has not sent yet.
    fn still_comes(&self, side: usize, now: u64) -> bool {
        let (from, to) = self.runs[side];
        let known = if side == Channel::Mic.index() { MIC_IS_THERE } else { ALWAYS_SENDS };
        to - from >= known && now.saturating_sub(to) <= MOST_LATE
    }

    /// The recorder runs at this moment (time awake). `now` is the frame that is now at a moment, by all that came before.
    pub fn look(&mut self, awake_ns: u64, now: impl Fn(u64) -> u64) {
        let looked = self.looked_ns.unwrap_or(awake_ns);
        self.looked_ns = Some(awake_ns.max(looked));
        // The last sign of life: the microphone's sound, and where it does not come any more, the look before.
        let last = if self.still_comes(Channel::Mic.index(), now(awake_ns)) { self.mic_came_ns } else { looked };
        if awake_ns.saturating_sub(last) > HELD_UP_NS {
            // Held up once more before all has come: what was sure the first time still is, and no more.
            let waits = self.held_up.filter(|held| last < held.until_ns && last < held.since_ns + COMES_AT_LAST_NS);
            let held = waits.unwrap_or_else(|| HeldUp { sure: now(last).saturating_sub(BEHIND), since_ns: awake_ns, until_ns: 0 });
            self.held_up = Some(HeldUp { until_ns: awake_ns + COMES_WITHIN_NS, ..held });
        }
    }

    /// Up to which frame this side was quiet for sure if nothing of it has come, when `now` is the frame that is now.
    pub fn quiet_to(&self, side: usize, now: u64, awake_ns: u64) -> u64 {
        if self.still_comes(side, now) {
            return self.runs[side].1;
        }
        match self.held_up {
            Some(held) if awake_ns < held.until_ns => held.sure,
            _ => now.saturating_sub(BEHIND),
        }
    }
}
