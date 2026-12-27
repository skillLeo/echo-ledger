//! When a Mac's sound has to be opened anew because the system's sound stood still for a moment.
//!
//! Measured on macOS 26.7 on 27 December 2026 (scripts/madad-real-window/tap-mac.swift): once the system's sound service
//! had stood still, the tap in a running device gave nothing but zeros, or pieces, from then on: 34 of 36 times, and 46
//! of 48 with other settings of the device. The microphone in the same device went on whole. Starting the same device
//! again healed none of them, a new device all of them. The shortest jump that broke one was 25 ms. On macOS 15 none of
//! 36 stops broke anything, so nothing is done there.
//!
//! A tap that gives zeros looks like a person who says nothing, so nobody waits for zeros here. The sign is the
//! device's own count of frames: it jumps over a stop. After such a jump a second tap and device run beside the first
//! ones for a moment, and take over unless they hear less (`devices::Supervisor::renew`).

use std::collections::VecDeque;
use std::sync::atomic::{AtomicU64, Ordering};
use std::time::{Duration, Instant};

/// A jump this long or longer counts as a stop: two blocks of 512 frames at 48 kHz are 21 ms.
pub const STOP_MS: u64 = 20;
/// One computer that struggles stops several times: the new device waits until the last stop is this old.
const SETTLED_AFTER: Duration = Duration::from_millis(100);
/// How long after the first, second, third … try in a row the next one may come: a computer that stops all the time is
/// not made busier, and nobody is silent for longer than the last one. The last stop always gets its try.
const WAITS: [Duration; 4] = [Duration::from_secs(2), Duration::from_secs(2), Duration::from_secs(5), Duration::from_secs(10)];
/// After this long without a try the next one is the first of a new row.
const CALM_AFTER: Duration = Duration::from_secs(60);
/// How long the second device may take from its opening to its first sound.
const FIRST_SOUND_WITHIN: Duration = Duration::from_secs(2);
/// A new device is silent at its beginning: its microphone for up to 77 ms, its tap for up to 230 ms (37 of them).
const WARM_UP: Duration = Duration::from_millis(250);
/// How long both are compared after that.
const COMPARED_FOR: Duration = Duration::from_millis(100);

/// Whether a stop breaks a tap on this macOS.
pub fn breaks_taps(major: u32) -> bool {
    major >= 26
}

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

/// What one side of a stream brought, written by its sound block alone.
#[derive(Debug, Default)]
pub struct Brought {
    frames: AtomicU64,
    sounding: AtomicU64,
    /// The bits of an `f64`.
    energy: AtomicU64,
}

impl Brought {
    pub fn block(&self, samples: &[f32]) {
        let (mut sounding, mut energy) = (0, f64::from_bits(self.energy.load(Ordering::Relaxed)));
        for &sample in samples.iter().filter(|sample| **sample != 0.0 && sample.is_finite()) {
            sounding += 1;
            energy += f64::from(sample) * f64::from(sample);
        }
        self.energy.store(energy.to_bits(), Ordering::Relaxed);
        self.sounding.fetch_add(sounding, Ordering::Relaxed);
        self.frames.fetch_add(samples.len() as u64, Ordering::Relaxed);
    }

    pub fn so_far(&self) -> Heard {
        Heard { frames: self.frames.load(Ordering::Relaxed), sounding: self.sounding.load(Ordering::Relaxed), energy: f64::from_bits(self.energy.load(Ordering::Relaxed)) }
    }
}

/// Frames of one side, how many of them were more than plain silence, and the sum of their squares.
#[derive(Clone, Copy, Debug, Default, PartialEq)]
pub struct Heard {
    pub frames: u64,
    pub sounding: u64,
    pub energy: f64,
}

impl Heard {
    pub fn since(self, before: Heard) -> Heard {
        Heard { frames: self.frames.saturating_sub(before.frames), sounding: self.sounding.saturating_sub(before.sounding), energy: (self.energy - before.energy).max(0.0) }
    }

    /// There was something to hear, for a quarter of the time at least, and `new` has not even half of it.
    fn more_than(self, new: Heard) -> bool {
        self.sounding * 4 >= self.frames.max(1) && new.sounding * 2 < self.sounding
    }

    fn whole(self) -> bool {
        self.sounding * 10 >= self.frames * 9
    }

    /// For the log: how loud, and for how much of the time. Nothing of what was said.
    pub fn says(self) -> String {
        if self.sounding == 0 {
            return "silence".into();
        }
        let loud = 10.0 * (self.energy / self.frames as f64).log10();
        format!("{loud:.0} dB in {}% of it", self.sounding * 100 / self.frames)
    }
}

/// How a stream stands at one moment.
#[derive(Clone, Copy, Debug, Default, PartialEq)]
pub struct Look {
    pub blocks: u64,
    pub stops: u64,
    pub mic: Heard,
    pub other: Heard,
}

/// How loud the other side was before a stop, for the log.
#[derive(Debug, Default)]
pub struct Meter {
    /// The looks of the last second at the stream that runs now.
    past: VecDeque<(Instant, Look)>,
    /// The second before the first stop that has no answer yet.
    before: Option<Heard>,
}

impl Meter {
    const SECOND: Duration = Duration::from_secs(1);

    pub fn look(&mut self, look: Look, now: Instant) {
        if let Some((_, last)) = self.past.back() {
            if look.blocks < last.blocks {
                *self = Self::default(); // another stream
            } else if look.stops != last.stops {
                let first = self.past.front().map_or(last.other, |(_, first)| first.other);
                self.before.get_or_insert(last.other.since(first));
                self.past.clear();
            }
        }
        self.past.push_back((now, look));
        while self.past.len() > 2 && now.saturating_duration_since(self.past[1].0) >= Self::SECOND {
            self.past.pop_front();
        }
    }

    /// The second before the stop, once.
    pub fn before(&mut self) -> Heard {
        self.before.take().unwrap_or_default()
    }
}

/// What to do with the second stream.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Step {
    Wait,
    /// The new one takes over. `stops`: what it counted so far. `again`: the sound stood still once more meanwhile, so
    /// the new one may be broken too.
    TakeOver { stops: u64, again: bool },
    /// The running one hears all there is, and the new one does not: the stop broke nothing.
    Stay,
    /// The new one is no good; another one is tried later.
    Failed(&'static str),
}

/// The time in which a second stream runs beside the running one.
#[derive(Debug)]
pub struct Trial {
    /// The running one's stops when the second one began to open.
    stops: u64,
    opened_at: Option<Instant>,
    /// The second one's first sound.
    began: Option<Instant>,
    /// Both after the second one's warm-up.
    first: Option<(Look, Look, Instant)>,
}

impl Trial {
    pub fn new(stops: u64) -> Self {
        Self { stops, opened_at: None, began: None, first: None }
    }

    /// `new` is `None` while it is not open yet.
    pub fn look(&mut self, running: Look, new: Option<Look>, now: Instant) -> Step {
        let Some(new) = new else { return Step::Wait };
        let late = |since: Instant| now.saturating_duration_since(since) >= FIRST_SOUND_WITHIN;
        let opened_at = *self.opened_at.get_or_insert(now);
        if new.blocks == 0 {
            return if late(opened_at) { Step::Failed("it brought nothing") } else { Step::Wait };
        }
        let began = *self.began.get_or_insert(now);
        if now.saturating_duration_since(began) < WARM_UP {
            return Step::Wait;
        }
        let (running_then, new_then, at) = *self.first.get_or_insert((running, new, now));
        if new.blocks == new_then.blocks {
            return if late(at) { Step::Failed("it stood still") } else { Step::Wait };
        }
        if now.saturating_duration_since(at) < COMPARED_FOR {
            return Step::Wait;
        }
        // The microphone first: it is whole in the running one, and nothing may be lost of it.
        if running.mic.since(running_then.mic).more_than(new.mic.since(new_then.mic)) {
            return Step::Failed("its microphone heard less");
        }
        let (old, fresh) = (running.other.since(running_then.other), new.other.since(new_then.other));
        if fresh.frames == 0 && old.frames > 0 {
            return Step::Failed("it had no other side");
        }
        if old.more_than(fresh) {
            return if old.whole() { Step::Stay } else { Step::Failed("its other side heard less") };
        }
        // A stop that only one of them has counted by now is one too, and so is a running one that brings nothing more.
        // What the new one counted while it warmed up is its own beginning: the running one would know of a stop.
        let again = running.stops != self.stops || new.stops != new_then.stops || running.blocks == running_then.blocks;
        Step::TakeOver { stops: new.stops, again }
    }
}

/// When the next new tap and device are due.
#[derive(Debug, Default)]
pub struct Renewal {
    /// The open stream's stops that were seen.
    seen: u64,
    /// The last stop that has no answer yet.
    stopped_at: Option<Instant>,
    tried_at: Option<Instant>,
    /// Tries in a row.
    row: usize,
}

impl Renewal {
    /// `count`: the open stream's stops so far ([`Stops::count`]; a new stream begins at 0).
    pub fn due(&mut self, count: u64, now: Instant) -> bool {
        if count != self.seen {
            // Fewer: a stream that was opened for another reason, and what the last one went through is over with it.
            self.stopped_at = (count > 0).then_some(now);
            self.seen = count;
        }
        let settled = self.stopped_at.is_some_and(|at| now.saturating_duration_since(at) >= SETTLED_AFTER);
        let wait = WAITS[self.row.clamp(1, WAITS.len()) - 1];
        settled && self.tried_at.is_none_or(|at| now.saturating_duration_since(at) >= wait)
    }

    /// A try is over at `now`, however it ended ([`Step`], not `Wait`).
    pub fn tried(&mut self, how: Step, now: Instant) {
        let goes_on = self.tried_at.is_some_and(|at| now.saturating_duration_since(at) < CALM_AFTER);
        self.row = if goes_on { self.row + 1 } else { 1 };
        self.tried_at = Some(now);
        match how {
            Step::TakeOver { stops, again } => (self.seen, self.stopped_at) = (stops, again.then_some(now)),
            Step::Stay => self.stopped_at = None,
            // The stop still waits for its answer.
            Step::Failed(_) | Step::Wait => {}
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
    fn only_a_jump_of_20_ms_or_more_is_a_stop() {
        assert_eq!(stops_after(&[0.0, 0.0, 0.0]).count(), 0, "one block after the other");
        assert_eq!(stops_after(&[0.0, 512.0, 900.0]).count(), 0, "one block late, and 18 ms");
        let stops = stops_after(&[0.0, 1_024.0, 0.0, 1_204.0, 0.0, 3_292.0, 0.0]);
        assert_eq!((stops.count(), stops.longest_ms()), (3, 68), "two blocks; the shortest and the first that broke a tap");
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
    fn only_macos_26_and_later_break_a_tap() {
        assert_eq!([14, 15, 26, 27].map(breaks_taps), [false, false, true, true]);
    }

    #[test]
    fn nothing_is_due_without_a_stop() {
        let (mut renewal, t0) = (Renewal::default(), Instant::now());
        assert!((0..7_200).all(|second| !renewal.due(0, after(t0, second * 1_000))), "two quiet hours");
    }

    const TAKEN: Step = Step::TakeOver { stops: 0, again: false };

    #[test]
    fn a_stop_is_answered_once_and_after_the_last_of_a_row() {
        let (mut renewal, t0) = (Renewal::default(), Instant::now());
        assert!(!renewal.due(1, t0), "it may not be the last one");
        assert!(!renewal.due(2, after(t0, 90)));
        assert!(!renewal.due(2, after(t0, 180)), "90 ms after the second");
        assert!(renewal.due(2, after(t0, 190)));
        renewal.tried(TAKEN, after(t0, 190));
        assert!((2..600).all(|tenth| !renewal.due(0, after(t0, 200 + tenth * 100))), "the new stream had none");
    }

    #[test]
    fn a_stop_while_the_new_device_opens_gets_its_own_answer() {
        let (mut renewal, t0) = (Renewal::default(), Instant::now());
        assert!(!renewal.due(1, t0));
        assert!(renewal.due(1, after(t0, 100)));
        // It counted three jumps of its own beginning, and the running one saw another stop meanwhile.
        renewal.tried(Step::TakeOver { stops: 3, again: true }, after(t0, 600));
        assert!(!renewal.due(3, after(t0, 2_500)));
        assert!(renewal.due(3, after(t0, 2_600)), "the new one may be broken as well");
        renewal.tried(Step::TakeOver { stops: 2, again: false }, after(t0, 3_100));
        assert!((0..600).all(|tenth| !renewal.due(2, after(t0, 3_200 + tenth * 100))), "its own beginning is no stop");
        assert!(!renewal.due(3, after(t0, 70_000)));
        assert!(renewal.due(3, after(t0, 70_100)), "the next one is");
    }

    #[test]
    fn a_running_stream_that_is_whole_stays_and_a_try_that_failed_is_repeated() {
        let (mut renewal, t0) = (Renewal::default(), Instant::now());
        assert!(!renewal.due(1, t0));
        assert!(renewal.due(1, after(t0, 100)));
        renewal.tried(Step::Failed("no"), after(t0, 3_000));
        assert!(!renewal.due(1, after(t0, 4_900)), "two seconds from its end, however long it took");
        assert!(renewal.due(1, after(t0, 5_000)), "the stop still has no answer");
        renewal.tried(Step::Stay, after(t0, 5_500));
        assert!((0..600).all(|tenth| !renewal.due(1, after(t0, 5_600 + tenth * 100))));
        assert!(!renewal.due(2, after(t0, 70_000)) && renewal.due(2, after(t0, 70_100)), "until the next stop");
    }

    #[test]
    fn a_computer_that_stops_all_the_time_is_answered_less_often_and_never_later_than_10_s() {
        let (mut renewal, t0, mut tries, mut count) = (Renewal::default(), Instant::now(), Vec::new(), 0);
        for tenth in 0..1_800_u64 {
            // Two stops every second, for two minutes of the three.
            count += u64::from(tenth % 5 == 0 && tenth < 1_200);
            let now = after(t0, tenth * 100);
            if renewal.due(count, now) {
                renewal.tried(TAKEN, now);
                (tries, count) = ([tries, vec![tenth * 100]].concat(), 0);
            }
        }
        let waits: Vec<u64> = tries.windows(2).map(|two| two[1] - two[0]).collect();
        assert!(waits[0] < 3_000 && waits[1] < 3_000 && (5_000..6_000).contains(&waits[2]), "{tries:?}");
        assert!(waits[3..].iter().all(|wait| (10_000..11_000).contains(wait)), "{tries:?}");
        assert!(*tries.last().unwrap() >= 119_500, "the last stop had its answer: {tries:?}");
        assert!(tries.len() <= 16, "{tries:?}");
    }

    #[test]
    fn after_a_calm_minute_the_next_stop_is_a_first_one_again() {
        let (mut renewal, t0) = (Renewal::default(), Instant::now());
        for ms in [0, 2_000, 7_000, 17_000] {
            renewal.tried(TAKEN, after(t0, ms));
        }
        assert!(!renewal.due(1, after(t0, 20_000)) && !renewal.due(1, after(t0, 26_900)), "10 s have not gone by");
        assert!(renewal.due(1, after(t0, 27_000)));
        renewal.tried(TAKEN, after(t0, 90_000));
        assert!(!renewal.due(1, after(t0, 90_100)));
        assert!(renewal.due(1, after(t0, 92_000)), "a new row: two seconds are enough");
    }

    #[test]
    fn a_stream_opened_for_another_reason_forgets_the_stop() {
        let (mut renewal, t0) = (Renewal::default(), Instant::now());
        assert!(!renewal.due(3, t0));
        assert!(!renewal.due(0, after(t0, 5_000)), "another microphone: all is new anyway");
    }

    /// `blocks` blocks of 10 ms; of each side so many percent had sound.
    fn look(blocks: u64, stops: u64, mic: u64, other: u64) -> Look {
        let heard = |percent: u64| Heard { frames: blocks * 480, sounding: blocks * 480 * percent / 100, energy: (blocks * percent) as f64 };
        Look { blocks, stops, mic: heard(mic), other: heard(other) }
    }

    /// Both streams for as long as it takes, looked at every 100 ms. Each has what it is given from block 0 on; the second one opens
    /// after 200 ms. What came out, and when.
    fn trial(running: impl Fn(u64) -> Look, new: impl Fn(u64) -> Look) -> (Step, u64) {
        let (mut trial, t0) = (Trial::new(running(0).stops), Instant::now());
        for tenth in 0..100 {
            let how = trial.look(running(tenth * 10), (tenth >= 2).then(|| new((tenth - 2) * 10)), after(t0, tenth * 100));
            if how != Step::Wait {
                return (how, tenth * 100);
            }
        }
        (Step::Wait, 0)
    }

    #[test]
    fn a_new_stream_takes_over_after_its_silent_beginning_when_it_hears_as_much() {
        // As measured: zeros, or a tenth of each block, in the running one's other side.
        for broken in [0, 10] {
            let (how, ms) = trial(|n| look(n, 1, 100, broken), |n| look(n, 0, 100, 100));
            assert_eq!(how, TAKEN);
            assert!((550..=800).contains(&ms), "{ms} ms: it warms up for 250 ms and is compared for 100");
        }
        assert_eq!(trial(|n| look(n, 1, 100, 0), |n| look(n, 0, 100, 0)).0, TAKEN, "nobody speaks: a new one costs nothing");
        assert_eq!(trial(|n| look(n, 1, 0, 0), |n| look(n, 0, 0, 0)).0, TAKEN, "a microphone that is off");
        assert_eq!(trial(|n| look(n, 1, 100, 0), |n| look(n, 2, 100, 100)).0, Step::TakeOver { stops: 2, again: false }, "jumps of its own beginning");
    }

    #[test]
    fn a_new_stream_that_hears_less_never_takes_over() {
        assert_eq!(trial(|n| look(n, 1, 100, 0), |n| look(n, 0, 0, 100)).0, Step::Failed("its microphone heard less"), "nothing of the microphone may be lost");
        assert_eq!(trial(|n| look(n, 1, 100, 100), |n| look(n, 0, 100, 0)).0, Step::Stay, "the stop broke nothing");
        assert_eq!(trial(|n| look(n, 1, 100, 60), |n| look(n, 0, 100, 0)).0, Step::Failed("its other side heard less"), "words with rests between them");
        let no_tap = |n| Look { other: Heard::default(), ..look(n, 0, 100, 0) };
        assert_eq!(trial(|n| look(n, 1, 100, 0), no_tap).0, Step::Failed("it had no other side"));
    }

    #[test]
    fn a_new_stream_without_sound_is_given_up_after_two_seconds_from_its_opening() {
        assert_eq!(trial(|n| look(n, 1, 100, 0), |_| look(0, 0, 0, 0)), (Step::Failed("it brought nothing"), 2_200));
        let (how, ms) = trial(|n| look(n, 1, 100, 0), |n| look(n.min(20), 0, 100, 100));
        assert_eq!(how, Step::Failed("it stood still"));
        assert!(ms < 3_000, "{ms}");
        let (mut slow, t0) = (Trial::new(1), Instant::now());
        assert!((0..100).all(|tenth| slow.look(look(tenth, 1, 100, 0), None, after(t0, tenth * 100)) == Step::Wait), "a slow Core Audio costs nothing");
        assert_eq!(slow.look(look(100, 1, 100, 0), Some(look(0, 0, 0, 0)), after(t0, 10_000)), Step::Wait, "its time begins now");
    }

    #[test]
    fn a_stop_that_either_of_them_saw_meanwhile_is_told() {
        let again = |stops| Step::TakeOver { stops, again: true };
        assert_eq!(trial(|n| look(n, 1 + u64::from(n >= 10), 100, 0), |n| look(n, 0, 100, 100)).0, again(0), "while it opened: only the running one saw it");
        assert_eq!(trial(|n| look(n, 1, 100, 0), |n| look(n, u64::from(n >= 45), 100, 100)).0, again(1), "while they are compared: the new one saw it first");
        assert_eq!(trial(|n| look(n.min(40), 1, 100, 0), |n| look(n, 0, 100, 100)).0, again(0), "the running one brings nothing more");
    }

    #[test]
    fn what_a_side_brought_is_counted_without_its_words() {
        let brought = Brought::default();
        assert_eq!(brought.so_far().says(), "silence");
        brought.block(&[0.0, 0.1, -0.1, f32::NAN]);
        let first = brought.so_far();
        assert_eq!((first.frames, first.sounding), (4, 2));
        assert_eq!(first.says(), "-23 dB in 50% of it");
        brought.block(&[0.0; 4]);
        assert_eq!(brought.so_far().since(first).says(), "silence");
    }

    #[test]
    fn the_second_before_a_stop_is_kept_until_it_is_told() {
        let (mut meter, t0) = (Meter::default(), Instant::now());
        // Three loud seconds, a stop, then zeros; another stop before anybody asks.
        for tenth in 0..60_u64 {
            let loud = tenth.min(30) * 10;
            let other = Heard { frames: tenth * 4_800, sounding: loud * 480, energy: loud as f64 * 4.8 };
            meter.look(Look { blocks: tenth * 10, stops: u64::from(tenth > 30) + u64::from(tenth > 50), mic: Heard::default(), other }, after(t0, tenth * 100));
        }
        assert_eq!(meter.before().says(), "-20 dB in 100% of it");
        assert_eq!(meter.before().says(), "silence", "once");
        meter.look(look(1, 9, 100, 100), after(t0, 6_100));
        assert_eq!(meter.before().says(), "silence", "another stream: its count of stops is no stop");
    }
}
