//! When a Mac's sound has to be opened anew because the system's sound stood still for a moment.
//!
//! Measured on macOS 26.7 on 27 December 2026 (scripts/madad-real-window/tap-mac.swift, 54 stops): once the system's
//! sound service had stood still for 69 ms or more, the tap in a running device gave nothing but zeros from then on, 34
//! of 34 times. The microphone in the same device went on whole. Starting the same device again healed none of them, a
//! new device all of them. Stops of 31 and 39 ms broke nothing.
//!
//! A tap that gives zeros looks like a person who says nothing, so nobody waits for zeros here. The sign is the
//! device's own count of frames: it jumps over a stop. After every such jump a second tap and device start beside the
//! running ones and take over with their first block (`devices::Supervisor::renew`), so a needless one costs nothing.

use std::sync::atomic::{AtomicU64, Ordering};
use std::time::{Duration, Instant};

/// A jump this long or longer counts as a stop.
pub const STOP_MS: u64 = 30;
/// One computer that struggles stops several times: the new device waits until the last stop is this old.
const SETTLED_AFTER: Duration = Duration::from_millis(100);
/// How long after the first, second, third … try in a row the next one may come: a computer that stops all the time is
/// not made busier. The last stop always gets its try.
const WAITS: [Duration; 4] = [Duration::from_secs(2), Duration::from_secs(2), Duration::from_secs(10), Duration::from_secs(30)];
/// After this long without a try the next one is the first of a new row.
const CALM_AFTER: Duration = Duration::from_secs(60);

/// The stops one stream went through, written by its sound block.
#[derive(Debug, Default)]
pub struct Stops {
    count: AtomicU64,
    longest_ms: AtomicU64,
}

impl Stops {
    pub fn count(&self) -> u64 {
        self.count.load(Ordering::Relaxed)
    }

    pub fn longest_ms(&self) -> u64 {
        self.longest_ms.load(Ordering::Relaxed)
    }
}

/// Follows the count of frames from block to block (`mSampleTime`). Only the sound block writes here: no lock, no wait.
#[derive(Debug)]
pub struct BlockClock {
    /// Where the next block should begin, as the bits of an `f64`; not a number while it is not known.
    next: AtomicU64,
}

impl Default for BlockClock {
    fn default() -> Self {
        Self { next: AtomicU64::new(f64::NAN.to_bits()) }
    }
}

impl BlockClock {
    /// One block of `frames` frames at `rate`, whose first one has the number `sample` (`None` when the system gave none).
    pub fn block(&self, sample: Option<f64>, frames: usize, rate: u32, stops: &Stops) {
        let expected = f64::from_bits(self.next.load(Ordering::Relaxed));
        let sample = sample.filter(|_| frames > 0).unwrap_or(f64::NAN);
        self.next.store((sample + frames as f64).to_bits(), Ordering::Relaxed);
        // Not a number on either side gives 0 here.
        let ms = ((sample - expected).abs() * 1000.0 / f64::from(rate.max(1))) as u64;
        if ms >= STOP_MS {
            stops.longest_ms.fetch_max(ms, Ordering::Relaxed);
            stops.count.fetch_add(1, Ordering::Relaxed);
        }
    }
}

/// When the next new tap and device are due.
#[derive(Debug, Default)]
pub struct Renewal {
    /// The open stream's stops that were seen.
    seen: u64,
    /// The last stop that no new device came after.
    stopped_at: Option<Instant>,
    tried_at: Option<Instant>,
    /// Tries in a row.
    row: usize,
}

impl Renewal {
    /// `count`: the open stream's stops so far ([`Stops::count`]; a new stream begins at 0).
    pub fn due(&mut self, count: u64, now: Instant) -> bool {
        if count != self.seen {
            self.seen = count;
            // None yet on a stream that was opened for another reason: what the last one went through is over with it.
            self.stopped_at = (count > 0).then_some(now);
        }
        let settled = self.stopped_at.is_some_and(|at| now.saturating_duration_since(at) >= SETTLED_AFTER);
        let wait = WAITS[self.row.clamp(1, WAITS.len()) - 1];
        settled && self.tried_at.is_none_or(|at| now.saturating_duration_since(at) >= wait)
    }

    /// A new tap and device were tried at `now`. When they did not take over, the stop still waits for the next ones.
    pub fn tried(&mut self, took_over: bool, now: Instant) {
        let goes_on = self.tried_at.is_some_and(|at| now.saturating_duration_since(at) < CALM_AFTER);
        self.row = if goes_on { self.row + 1 } else { 1 };
        self.tried_at = Some(now);
        if took_over {
            (self.seen, self.stopped_at) = (0, None);
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    const BLOCK: usize = 512;

    fn stops_after(jumps: &[f64]) -> Stops {
        let (clock, stops, mut sample) = (BlockClock::default(), Stops::default(), 1_000.0);
        for jump in jumps {
            clock.block(Some(sample), BLOCK, 48_000, &stops);
            sample += BLOCK as f64 + jump;
        }
        clock.block(Some(sample), BLOCK, 48_000, &stops);
        stops
    }

    fn after(t0: Instant, ms: u64) -> Instant {
        t0 + Duration::from_millis(ms)
    }

    #[test]
    fn only_a_jump_of_30_ms_or_more_is_a_stop() {
        assert_eq!(stops_after(&[0.0, 0.0, 0.0]).count(), 0, "one block after the other");
        assert_eq!(stops_after(&[0.0, 512.0, 1_024.0]).count(), 0, "one or two blocks late: 10 and 21 ms");
        let stops = stops_after(&[0.0, 1_440.0, 0.0, 3_292.0, 0.0]);
        assert_eq!((stops.count(), stops.longest_ms()), (2, 68));
        assert_eq!(stops_after(&[-48_000.0]).count(), 1, "a count that begins again is one too");
    }

    #[test]
    fn a_block_without_a_number_or_without_sound_is_no_stop() {
        let (clock, stops) = (BlockClock::default(), Stops::default());
        for (sample, frames) in [(Some(0.0), BLOCK), (None, BLOCK), (Some(90_000.0), BLOCK), (Some(90_512.0), 0), (Some(200_000.0), BLOCK), (Some(200_512.0), BLOCK)] {
            clock.block(sample, frames, 48_000, &stops);
        }
        assert_eq!(stops.count(), 0, "nothing is known about the block before");
        clock.block(Some(300_000.0), BLOCK, 0, &stops);
        assert_eq!(stops.count(), 1, "a rate of nothing does not divide by it");
    }

    #[test]
    fn nothing_is_due_without_a_stop() {
        let (mut renewal, t0) = (Renewal::default(), Instant::now());
        assert!((0..7_200).all(|second| !renewal.due(0, after(t0, second * 1_000))), "two quiet hours");
    }

    #[test]
    fn a_stop_is_answered_once_and_after_the_last_of_a_row() {
        let (mut renewal, t0) = (Renewal::default(), Instant::now());
        assert!(!renewal.due(1, t0), "it may not be the last one");
        assert!(!renewal.due(2, after(t0, 90)));
        assert!(!renewal.due(2, after(t0, 180)), "90 ms after the second");
        assert!(renewal.due(2, after(t0, 190)));
        renewal.tried(true, after(t0, 190));
        assert!((2..600).all(|tenth| !renewal.due(0, after(t0, 200 + tenth * 100))), "the new stream had none");
    }

    #[test]
    fn a_computer_that_stops_all_the_time_is_answered_less_and_less_often() {
        let (mut renewal, t0, mut tries, mut count) = (Renewal::default(), Instant::now(), Vec::new(), 0);
        for tenth in 0..1_800_u64 {
            // Two stops every second, for two minutes of the three.
            count += u64::from(tenth % 5 == 0 && tenth < 1_200);
            let now = after(t0, tenth * 100);
            if renewal.due(count, now) {
                renewal.tried(true, now);
                (tries, count) = ([tries, vec![tenth * 100]].concat(), 0);
            }
        }
        let waits: Vec<u64> = tries.windows(2).map(|two| two[1] - two[0]).collect();
        assert!(waits[0] < 3_000 && waits[1] < 3_000 && waits[2] >= 10_000 && waits[3..].iter().all(|&wait| wait >= 30_000), "{tries:?}");
        assert!(*tries.last().unwrap() >= 119_500, "the last stop had its answer: {tries:?}");
        assert!(tries.len() <= 8, "{tries:?}");
    }

    #[test]
    fn after_a_calm_minute_the_next_stop_is_a_first_one_again() {
        let (mut renewal, t0) = (Renewal::default(), Instant::now());
        for ms in [0, 2_000, 12_000, 42_000] {
            renewal.tried(true, after(t0, ms));
        }
        assert!(!renewal.due(1, after(t0, 50_000)) && !renewal.due(1, after(t0, 60_000)), "30 s have not gone by");
        assert!(renewal.due(1, after(t0, 72_000)));
        renewal.tried(true, after(t0, 110_000));
        assert!(!renewal.due(1, after(t0, 110_100)));
        assert!(renewal.due(1, after(t0, 112_000)), "a new row: two seconds are enough");
    }

    #[test]
    fn a_new_device_that_did_not_take_over_is_tried_again() {
        let (mut renewal, t0) = (Renewal::default(), Instant::now());
        assert!(!renewal.due(1, t0));
        assert!(renewal.due(1, after(t0, 100)));
        renewal.tried(false, after(t0, 100));
        assert!(!renewal.due(1, after(t0, 2_000)));
        assert!(renewal.due(1, after(t0, 2_100)), "the stop still has no answer");
    }

    #[test]
    fn a_stream_opened_for_another_reason_forgets_the_stop() {
        let (mut renewal, t0) = (Renewal::default(), Instant::now());
        assert!(!renewal.due(3, t0));
        assert!(!renewal.due(0, after(t0, 5_000)), "another microphone: all is new anyway");
    }
}
