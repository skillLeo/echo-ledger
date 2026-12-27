//! How the last minutes of one side sounded, so that a finished line can say it without its sound: a few numbers for each
//! 100 ms, never a sample.

use std::collections::VecDeque;
use std::ops::Range;

use crate::clip::{Heard, LOUDEST_OVER, is_full, judge, power};
use crate::line::CLOCK_STEP;
use crate::{RATE, SAMPLES_PER_MS};

/// So long are the numbers kept. A line ends within seconds; after a stream that broke, up to two minutes of sound go to
/// the next one first.
const KEEP: u64 = 180 * RATE as u64 / TENTH;
/// The samples of one entry.
const TENTH: u64 = LOUDEST_OVER as u64;
/// A voice does not start or end within half a millisecond, a hole does: so many samples beside the silence are looked at.
const EDGE: usize = 8;
/// From this loudness on (0.03 of the scale) they are a voice that is cut off. Between words an app sends plain zeros
/// too, but the voice has faded by then. A start value.
const CUT_OFF: u16 = 983;
/// A hole this near to a line belongs to it: "nine thousand" may have been cut right after "nine". Clips have the same margin.
const NEAR_MS: u64 = 300;

/// 100 ms of the recording clock.
struct Tenth {
    at: u64,
    power: f32,
    samples: usize,
    full: usize,
    hole: bool,
}

/// Follows one side.
#[derive(Default)]
pub struct Measured {
    tenths: VecDeque<Tenth>,
    /// The place after the newest sample.
    next: u64,
    /// The last samples before `next`, for the edge of a hole.
    last: [u16; EDGE],
    /// So many samples before `next` are digital silence.
    silent: u64,
    /// That silence began in this entry, in the middle of a voice.
    cut_off_in: Option<u64>,
    /// So many samples after a silence are still looked at.
    edge: usize,
}

impl Measured {
    pub fn new() -> Self {
        Self::default()
    }

    /// The next `samples` of the side, the first of them `at` samples after the start of the recording clock.
    pub fn push(&mut self, at: u64, samples: impl IntoIterator<Item = i16>) {
        if at != self.next {
            // What lies between is not known, so nothing here is the edge of a hole.
            (self.last, self.silent, self.cut_off_in, self.edge) = ([0; EDGE], 0, None, 0);
            while self.tenths.back().is_some_and(|tenth| tenth.at > at / TENTH) {
                self.tenths.pop_back();
            }
            self.next = at;
        }
        for sample in samples {
            self.add(sample);
        }
    }

    fn add(&mut self, sample: i16) {
        let at = self.next / TENTH;
        if self.tenths.back().is_none_or(|tenth| tenth.at != at) {
            self.tenths.push_back(Tenth { at, power: 0.0, samples: 0, full: 0, hole: false });
            while self.tenths.front().is_some_and(|tenth| tenth.at + KEEP <= at) {
                self.tenths.pop_front();
            }
        }
        if let Some(tenth) = self.tenths.back_mut() {
            tenth.power += power(sample);
            tenth.samples += 1;
            tenth.full += usize::from(is_full(sample));
        }
        if sample == 0 {
            if self.silent == 0 {
                self.cut_off_in = self.last.iter().any(|&loud| loud >= CUT_OFF).then_some(at);
            }
            self.silent += 1;
            if self.silent == CLOCK_STEP
                && let Some(at) = self.cut_off_in
            {
                self.hole_in(at);
            }
        } else {
            if self.silent >= CLOCK_STEP {
                self.edge = EDGE;
            }
            self.silent = 0;
        }
        if self.edge > 0 {
            self.edge -= 1;
            if sample.unsigned_abs() >= CUT_OFF {
                self.hole_in(at);
            }
        }
        self.last[(self.next % EDGE as u64) as usize] = sample.unsigned_abs();
        self.next += 1;
    }

    fn hole_in(&mut self, at: u64) {
        if let Some(tenth) = self.tenths.iter_mut().rev().find(|tenth| tenth.at == at) {
            tenth.hole = true;
        }
    }

    /// How the line from `from_ms` to `to_ms` sounded, by the rule of a clip. `None`: that is not known, or not of all of it.
    pub fn heard(&self, from_ms: u64, to_ms: u64) -> Option<Heard> {
        let line = tenths_of(from_ms, to_ms)?;
        let wanted = usize::try_from(line.end - line.start).ok()?;
        let (mut known, mut loudest, mut full, mut samples) = (0, 0.0f32, 0, 0);
        for tenth in self.of(&line) {
            known += 1;
            loudest = loudest.max((tenth.power / tenth.samples as f32).sqrt());
            full += tenth.full;
            samples += tenth.samples;
        }
        if known == wanted {
            return Some(judge(loudest, full, samples));
        }
        // What is not known may have been loud. But when so much is cut off already, the rest cannot make up for it.
        Some(judge(loudest, full, wanted.saturating_mul(LOUDEST_OVER))).filter(|heard| *heard == Heard::Clipped)
    }

    /// Whether a piece of the voice is missing in the line, or right beside it, or the side was muted all the time.
    pub fn has_gap(&self, from_ms: u64, to_ms: u64) -> bool {
        let Some(line) = tenths_of(from_ms, to_ms) else { return false };
        let near = from_ms.saturating_sub(NEAR_MS) / TENTH_MS..to_ms.saturating_add(NEAR_MS) / TENTH_MS + 1;
        let mut inside = self.of(&line).peekable();
        self.of(&near).any(|tenth| tenth.hole) || (inside.peek().is_some() && inside.all(|tenth| tenth.power == 0.0))
    }

    fn of(&self, range: &Range<u64>) -> impl Iterator<Item = &Tenth> {
        let from = self.tenths.partition_point(|tenth| tenth.at < range.start);
        let end = range.end;
        self.tenths.range(from..).take_while(move |tenth| tenth.at < end)
    }
}

const TENTH_MS: u64 = TENTH / SAMPLES_PER_MS as u64;

/// The entries that lie in the line, so that a loud word beside it does not count. A line too short for one has those it touches.
fn tenths_of(from_ms: u64, to_ms: u64) -> Option<Range<u64>> {
    if from_ms >= to_ms {
        return None;
    }
    let inside = from_ms.div_ceil(TENTH_MS)..to_ms / TENTH_MS;
    Some(if inside.is_empty() { from_ms / TENTH_MS..to_ms.div_ceil(TENTH_MS) } else { inside })
}
