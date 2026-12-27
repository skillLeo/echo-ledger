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
/// One computer that struggles stops several times: the new device waits until the last stop is this old …
const SETTLED_AFTER: Duration = Duration::from_millis(100);
/// … but no longer than this from the first one on.
const AT_THE_LATEST: Duration = Duration::from_secs(1);
/// How long after a try the next one may come: at once after 2 s when the last one helped, and after the first, second,
/// third … one in a row that did not. The last stop always gets its try, and nobody waits longer than the last of these.
const WAIT: Duration = Duration::from_secs(2);
const WAITS: [Duration; 3] = [WAIT, Duration::from_secs(5), Duration::from_secs(10)];
/// After this many tries in a row whose device opened and brought nothing beside the running one, the old way is left.
const NEVER_BESIDE: u32 = 3;
/// The person is told that the other side is lost when it was, for so much longer than it was heard.
const TOLD_AFTER: Duration = Duration::from_secs(10);
/// How long the second device may take to open: it took 58 to 105 ms (37 of them), and a Core Audio that hangs never answers.
const OPENS_WITHIN: Duration = Duration::from_secs(15);
/// How long it may take from its opening to its first sound.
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
    Failed(Why),
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Why {
    NotOpen,
    NoAnswer,
    BroughtNothing,
    StoodStill,
    MicrophoneLess,
    NoOtherSide,
    OtherSideLess,
}

impl Why {
    pub fn says(self) -> &'static str {
        match self {
            Why::NotOpen => "it could not be opened",
            Why::NoAnswer => "it did not open in time",
            Why::BroughtNothing => "it brought nothing",
            Why::StoodStill => "it stood still",
            Why::MicrophoneLess => "its microphone heard less",
            Why::NoOtherSide => "it had no other side",
            Why::OtherSideLess => "its other side heard less",
        }
    }
}

/// The time in which a second stream runs beside the running one.
#[derive(Debug)]
pub struct Trial {
    /// The running one when the second one began to open.
    start: Look,
    /// The first look at it.
    begun: Option<Instant>,
    opened_at: Option<Instant>,
    /// The second one's first sound.
    began: Option<Instant>,
    /// Both after the second one's warm-up.
    first: Option<(Look, Look, Instant)>,
}

impl Trial {
    pub fn new(running: Look) -> Self {
        Self { start: running, begun: None, opened_at: None, began: None, first: None }
    }

    /// The second one is no good. A running one that was heard whole all this time needs none.
    pub fn without(&self, running: Look, why: Why) -> Step {
        let heard = running.other.since(self.start.other);
        if heard.sounding > 0 && heard.whole() { Step::Stay } else { Step::Failed(why) }
    }

    /// `new` is `None` while it is not open yet.
    pub fn look(&mut self, running: Look, new: Option<Look>, now: Instant) -> Step {
        let begun = *self.begun.get_or_insert(now);
        let Some(new) = new else {
            return if now.saturating_duration_since(begun) >= OPENS_WITHIN { self.without(running, Why::NoAnswer) } else { Step::Wait };
        };
        let late = |since: Instant| now.saturating_duration_since(since) >= FIRST_SOUND_WITHIN;
        let opened_at = *self.opened_at.get_or_insert(now);
        if new.blocks == 0 {
            return if late(opened_at) { self.without(running, Why::BroughtNothing) } else { Step::Wait };
        }
        let began = *self.began.get_or_insert(now);
        if now.saturating_duration_since(began) < WARM_UP {
            return Step::Wait;
        }
        let (running_then, new_then, at) = *self.first.get_or_insert((running, new, now));
        if new.blocks == new_then.blocks {
            return if late(at) { self.without(running, Why::StoodStill) } else { Step::Wait };
        }
        if now.saturating_duration_since(at) < COMPARED_FOR {
            return Step::Wait;
        }
        // The microphone first: it is whole in the running one, and nothing may be lost of it.
        if running.mic.since(running_then.mic).more_than(new.mic.since(new_then.mic)) {
            return Step::Failed(Why::MicrophoneLess);
        }
        let (old, fresh) = (running.other.since(running_then.other), new.other.since(new_then.other));
        if fresh.frames == 0 && old.frames > 0 {
            return self.without(running, Why::NoOtherSide);
        }
        if old.more_than(fresh) {
            return if old.whole() { Step::Stay } else { Step::Failed(Why::OtherSideLess) };
        }
        // A stop that only one of them has counted by now is one too, and so is a running one that brings nothing more.
        // What the new one counted while it warmed up is its own beginning: the running one would know of a stop.
        let again = running.stops != self.start.stops || new.stops != new_then.stops || running.blocks == running_then.blocks;
        Step::TakeOver { stops: new.stops, again }
    }
}

/// When the next new tap and device are due.
#[derive(Debug, Default)]
pub struct Renewal {
    /// The open stream's stops that were seen.
    seen: u64,
    /// The first and the last stop that have no answer yet.
    stopped: Option<(Instant, Instant)>,
    tried_at: Option<Instant>,
    /// Tries in a row that did not help.
    in_vain: usize,
    /// Those whose device opened and brought nothing.
    never_beside: u32,
}

impl Renewal {
    /// `count`: the open stream's stops so far ([`Stops::count`]; a new stream begins at 0).
    pub fn due(&mut self, count: u64, now: Instant) -> bool {
        if count != self.seen {
            // None: a stream that was opened for another reason, and what the last one went through is over with it.
            self.stopped = (count > 0).then(|| (self.stopped.map_or(now, |(first, _)| first), now));
            self.seen = count;
        }
        let since = |at| now.saturating_duration_since(at);
        let settled = self.stopped.is_some_and(|(first, last)| since(last) >= SETTLED_AFTER || since(first) >= AT_THE_LATEST);
        let wait = WAITS[self.in_vain.clamp(1, WAITS.len()) - 1];
        settled && self.tried_at.is_none_or(|at| since(at) >= wait)
    }

    /// A try is over at `now`, however it ended ([`Step`], not `Wait`).
    pub fn tried(&mut self, how: Step, now: Instant) {
        self.tried_at = Some(now);
        let nothing = matches!(how, Step::Failed(Why::BroughtNothing | Why::StoodStill));
        self.never_beside = if nothing { self.never_beside + 1 } else { 0 };
        let helped = matches!(how, Step::Stay | Step::TakeOver { again: false, .. });
        self.in_vain = if helped { 0 } else { self.in_vain + 1 };
        match how {
            Step::TakeOver { stops, again } => (self.seen, self.stopped) = (stops, again.then_some((now, now))),
            Step::Stay => self.stopped = None,
            // The stop still waits for its answer.
            Step::Failed(_) | Step::Wait => {}
        }
    }

    /// The running stream went through a stop, and no new one has taken over since.
    pub fn unanswered(&self) -> bool {
        self.stopped.is_some()
    }

    /// This computer lets no second device run beside the first one: only closing and opening is left. Once.
    pub fn never_beside(&mut self) -> bool {
        let never = self.never_beside >= NEVER_BESIDE;
        if never {
            (self.seen, self.stopped, self.never_beside) = (0, None, 0);
        }
        never
    }
}

/// Whether the other side is lost for so much of the time that the person has to know. A short loss that a new stream ends is not
/// told; one that goes on, or comes back again and again, is told once.
#[derive(Debug, Default)]
pub struct Loss {
    /// Grows while the other side is lost and shrinks while it is heard, from nothing to [`TOLD_AFTER`].
    lost_for: Duration,
    looked: Option<(Instant, Heard)>,
    told: bool,
}

impl Loss {
    /// A look at the running stream, about ten times a second. `unanswered`: [`Renewal::unanswered`]. Without such a stop a
    /// silent other side is a person who says nothing.
    pub fn look(&mut self, unanswered: bool, other: Heard, now: Instant) {
        let Some((then, before)) = self.looked.replace((now, other)) else { return };
        let brought = other.since(before);
        if brought.frames == 0 {
            return; // nothing came at all: another matter, and told as such
        }
        let past = now.saturating_duration_since(then).min(Duration::from_secs(1));
        if unanswered && !brought.whole() {
            self.lost_for = (self.lost_for + past).min(TOLD_AFTER);
        } else {
            self.lost_for = self.lost_for.saturating_sub(past);
        }
        self.told = if self.told { !self.lost_for.is_zero() } else { self.lost_for == TOLD_AFTER };
    }

    pub fn is_told(&self) -> bool {
        self.told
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
        renewal.tried(Step::Failed(Why::OtherSideLess), after(t0, 3_000));
        assert!(!renewal.due(1, after(t0, 4_900)), "two seconds from its end, however long it took");
        assert!(renewal.due(1, after(t0, 5_000)), "the stop still has no answer");
        renewal.tried(Step::Stay, after(t0, 5_500));
        assert!((0..600).all(|tenth| !renewal.due(1, after(t0, 5_600 + tenth * 100))));
        assert!(!renewal.due(2, after(t0, 70_000)) && renewal.due(2, after(t0, 70_100)), "until the next stop");
    }

    #[test]
    fn tries_that_do_not_help_come_less_often_and_one_that_helps_begins_anew() {
        let (mut renewal, t0) = (Renewal::default(), Instant::now());
        let mut waited = |how, at: u64| {
            renewal.tried(how, after(t0, at));
            (1..200).find(|tenth| renewal.due(1, after(t0, at + tenth * 100))).unwrap() * 100
        };
        let failed = Step::Failed(Why::MicrophoneLess);
        assert_eq!([(failed, 0), (failed, 10_000), (failed, 30_000), (failed, 50_000)].map(|(how, at)| waited(how, at)), [2_000, 5_000, 10_000, 10_000]);
        assert_eq!(waited(Step::TakeOver { stops: 0, again: true }, 70_000), 10_000, "hurt by the next stop: no help either");
        // This one had no other stop, so it takes 100 ms more for the next one to settle.
        assert_eq!(waited(TAKEN, 90_000), 2_000);
        assert_eq!(waited(failed, 100_000), 2_000, "the first of a new row");
    }

    #[test]
    fn a_device_that_never_brings_anything_beside_the_first_one_leaves_the_old_way() {
        let (mut renewal, t0) = (Renewal::default(), Instant::now());
        let mut left = |hows: &[Step]| hows.iter().map(|&how| { renewal.tried(how, t0); renewal.never_beside() }).collect::<Vec<_>>();
        let (nothing, still) = (Step::Failed(Why::BroughtNothing), Step::Failed(Why::StoodStill));
        assert_eq!(left(&[nothing, still, nothing, nothing]), [false, false, true, false], "after three, once");
        assert_eq!(left(&[Step::Stay, nothing, nothing, Step::Failed(Why::NotOpen), nothing]), [false; 5], "not when it cannot even be opened: then the first one might not open again either");
        assert_eq!(left(&[Step::Failed(Why::MicrophoneLess); 5]), [false; 5], "and never for a device without the microphone");
    }

    /// A Mac whose sound stops every `every_ms` for `minutes`: for how much of the time the other side is lost, in percent, and the
    /// longest time in seconds; and what the person was told, in order (lost: true). Each stop breaks the tap; a try takes 600 ms,
    /// and a stop within it breaks the new tap too. The last `calm` minutes have no stop.
    fn lost(every_ms: u64, minutes: u64, calm: u64) -> (f64, f64, Vec<bool>) {
        let (mut renewal, t0, all) = (Renewal::default(), Instant::now(), minutes * 600);
        let (mut count, mut broken, mut trying, mut lost, mut longest, mut row) = (0, false, None, 0, 0, 0);
        let (mut loss, mut other, mut told) = (Loss::default(), Heard::default(), Vec::new());
        for tenth in 1..=all + calm * 600 {
            let (now, stopped) = (after(t0, tenth * 100), tenth <= all && tenth % (every_ms / 100) == 0);
            count += u64::from(stopped);
            broken |= stopped;
            match trying {
                Some((begun, before)) if tenth >= begun + 6 => {
                    let again = count != before;
                    renewal.tried(Step::TakeOver { stops: 0, again }, now);
                    (count, broken, trying) = (0, again, None);
                }
                None if renewal.due(count, now) => trying = Some((tenth, count)),
                _ => {}
            }
            row = if broken { row + 1 } else { 0 };
            (lost, longest) = (lost + u64::from(broken), longest.max(row));
            other.frames += 4_800;
            other.sounding += if broken { 0 } else { 4_800 };
            loss.look(renewal.unanswered(), other, now);
            if loss.is_told() != told.last().copied().unwrap_or(false) {
                told.push(loss.is_told());
            }
        }
        (lost as f64 * 100.0 / all as f64, longest as f64 / 10.0, told)
    }

    #[test]
    fn a_mac_that_stops_often_has_its_other_side_back_after_each_stop() {
        // Before, with 2, 2, 10 and 30 s between two tries: 81 % and 25 s for a stop every 5 s, 45 % and 20 s for one every 20 s.
        for (every, percent, seconds) in [(60_000, 2.0, 1.0), (20_000, 4.0, 1.0), (5_000, 15.0, 1.0), (3_000, 30.0, 1.0)] {
            let (share, longest, told) = lost(every, 30, 1);
            println!("a stop every {every} ms: the other side is lost for {share:.1} % of the time, at most for {longest} s");
            assert!(share <= percent && longest <= seconds, "every {every} ms: {share} %, {longest} s");
            assert!(told.is_empty(), "every {every} ms: a second that comes back by itself is not told");
        }
        for every in [2_000, 1_000, 500, 100] {
            let (share, longest, told) = lost(every, 30, 1);
            println!("a stop every {every} ms: the other side is lost for {share:.1} % of the time, at most for {longest} s");
            assert_eq!(told, [true, false], "every {every} ms: told once, and once that it is over");
        }
    }

    #[test]
    fn a_silent_other_side_is_only_lost_after_a_stop_and_never_while_it_is_heard() {
        let t0 = Instant::now();
        // For each second: whether a stop has no answer, and how many of its 48,000 frames sounded.
        let told = |seconds: &[(u64, bool, u64)]| {
            let (mut loss, mut other, mut now) = (Loss::default(), Heard::default(), 0);
            for &(long, unanswered, sounding) in seconds {
                for _ in 0..long {
                    now += 1;
                    (other.frames, other.sounding) = (other.frames + 48_000, other.sounding + sounding);
                    loss.look(unanswered, other, after(t0, now * 1_000));
                }
            }
            loss.is_told()
        };
        assert!(!told(&[(3_600, false, 0)]), "an hour in which nobody says anything");
        assert!(!told(&[(3_600, true, 48_000)]), "the stop broke nothing");
        assert!(!told(&[(10, true, 0)]) && told(&[(11, true, 0)]), "from the second look on");
        assert!(told(&[(11, true, 24_000)]), "in pieces");
        assert!(told(&[(11, true, 0), (9, false, 48_000)]) && !told(&[(11, true, 0), (10, false, 48_000)]), "until it was heard as long");
        // A stream that brings nothing at all says neither: that is told as such.
        let (mut loss, still) = (Loss::default(), Heard { frames: 48_000, ..Heard::default() });
        (0..60).for_each(|second| loss.look(true, still, after(t0, second * 1_000)));
        assert!(!loss.is_told(), "not lost");
        (1..12).for_each(|second| loss.look(true, Heard { frames: 48_000 + second * 48_000, ..still }, after(t0, 60_000 + second * 1_000)));
        (0..60).for_each(|second| loss.look(true, Heard { frames: 12 * 48_000, ..still }, after(t0, 72_000 + second * 1_000)));
        assert!(loss.is_told(), "and not heard again");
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
        let (mut trial, t0) = (Trial::new(running(0)), Instant::now());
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
        assert_eq!(trial(|n| look(n, 1, 100, 0), |n| look(n, 0, 0, 100)).0, Step::Failed(Why::MicrophoneLess), "nothing of the microphone may be lost");
        assert_eq!(trial(|n| look(n, 1, 100, 100), |n| look(n, 0, 100, 0)).0, Step::Stay, "the stop broke nothing");
        assert_eq!(trial(|n| look(n, 1, 100, 60), |n| look(n, 0, 100, 0)).0, Step::Failed(Why::OtherSideLess), "words with rests between them");
        let no_tap = |n| Look { other: Heard::default(), ..look(n, 0, 100, 0) };
        assert_eq!(trial(|n| look(n, 1, 100, 0), no_tap).0, Step::Failed(Why::NoOtherSide));
    }

    #[test]
    fn a_new_stream_without_sound_is_given_up_after_two_seconds_from_its_opening() {
        assert_eq!(trial(|n| look(n, 1, 100, 0), |_| look(0, 0, 0, 0)), (Step::Failed(Why::BroughtNothing), 2_200));
        assert_eq!(trial(|n| look(n, 1, 100, 100), |_| look(0, 0, 0, 0)).0, Step::Stay, "nothing is broken, so nothing more is tried");
        let (how, ms) = trial(|n| look(n, 1, 100, 0), |n| look(n.min(20), 0, 100, 100));
        assert_eq!(how, Step::Failed(Why::StoodStill));
        assert!(ms < 3_000, "{ms}");
        let (mut slow, t0) = (Trial::new(look(0, 1, 100, 0)), Instant::now());
        assert!((0..100).all(|tenth| slow.look(look(tenth, 1, 100, 0), None, after(t0, tenth * 100)) == Step::Wait), "a slow Core Audio costs nothing");
        let mut never = Trial::new(look(0, 1, 100, 0));
        let ended = (0..300).find_map(|tenth| Some((tenth, never.look(look(tenth, 1, 100, 0), None, after(t0, tenth * 100)))).filter(|(_, step)| *step != Step::Wait));
        assert_eq!(ended, Some((150, Step::Failed(Why::NoAnswer))), "one that never answers does not end the healing");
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
