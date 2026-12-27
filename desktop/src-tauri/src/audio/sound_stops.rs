//! When a Mac's sound has to be opened anew because the system's sound stood still for a moment.
//!
//! Measured on macOS 26.7 on 27 December 2026 (scripts/madad-real-window/tap-mac.swift): once the system's sound service
//! had stood still, the tap in a running device gave nothing but zeros, or a piece of each block, from then on: 34 of 36
//! times. The microphone in the same device went on whole. Starting the same device again healed none of them, a new
//! device all of them. The shortest jump that broke one was 25 ms. On macOS 15 none of 36 stops broke anything, so nothing
//! is done there.
//!
//! The sign is the device's own count of frames: it jumps over a stop. After such a jump the other side is looked at, and
//! the stream closes and opens anew, as it does when a device changes (`devices::Supervisor::mend`), unless the other side
//! is heard whole. Zeros may also be a person who says nothing: then it is done while the microphone is quiet too.

use std::sync::atomic::{AtomicU64, Ordering};
use std::time::{Duration, Instant};

use super::health::{DIGITAL_SILENCE, HEARD_LEVEL, rms};

/// A jump this long or longer counts as a stop: two blocks of 512 frames at 48 kHz are 21 ms.
const STOP_MS: u64 = 20;
/// One computer that struggles stops several times: the look begins when the last stop is this old …
const SETTLED_AFTER: Duration = Duration::from_millis(100);
/// … but a stop later than this after the first one does not put it off again.
const AT_THE_LATEST: Duration = Duration::from_secs(1);
/// So many blocks with sound tell whether it is whole.
const BLOCKS: u64 = 3;
/// The microphone is quiet when it was for so long, and a person who speaks without a break is waited for no longer than this.
const QUIET_MS: u64 = 300;
const WAITS_FOR_QUIET: Duration = Duration::from_secs(5);
/// A jump so soon after an opening may be the new device's own beginning (none of 80 had one): not a new stop to begin anew for.
const OWN_BEGINNING: Duration = Duration::from_secs(1);
/// How long after the last opening the next one may come: for a new stop, and when the last opening, and the one after it, did
/// not bring the sound back. Then it is left. Each opening costs the microphone a moment, so they never come close together.
const APART: [Duration; 3] = [Duration::from_secs(3), Duration::from_secs(10), Duration::from_secs(30)];

/// Whether a stop breaks a tap on this macOS. There was never a macOS 16: 26 calls itself that before programs built with
/// an older kit of Apple's.
pub fn breaks_taps(major: u32) -> bool {
    major >= 16
}

/// What one stream went through and brought. Only its sound block writes here: no lock, no wait.
#[derive(Debug)]
pub struct Counts {
    rate: u32,
    /// Where the device's count of frames should go on, as the bits of an `f64`; not a number while it is not known.
    next: AtomicU64,
    stops: AtomicU64,
    longest_ms: AtomicU64,
    sounding: AtomicU64,
    in_pieces: AtomicU64,
    quiet_frames: AtomicU64,
    first_ns: AtomicU64,
    last_ns: AtomicU64,
}

/// [`Counts`] at one moment.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub struct Counted {
    pub stops: u64,
    pub longest_ms: u64,
    /// The other side's blocks with sound, and those of them with a silent stretch inside.
    pub sounding: u64,
    pub in_pieces: u64,
    /// For how long the microphone has been quiet now.
    pub mic_quiet_ms: u64,
    /// When the first and the last block came, by the system's clock; 0 before the first one.
    pub first_ns: u64,
    pub last_ns: u64,
}

impl Counts {
    pub fn new(rate: u32) -> Self {
        let zero = || AtomicU64::new(0);
        Self { rate: rate.max(1), next: AtomicU64::new(f64::NAN.to_bits()), stops: zero(), longest_ms: zero(), sounding: zero(), in_pieces: zero(), quiet_frames: zero(), first_ns: zero(), last_ns: zero() }
    }

    /// One block: the number of its first frame (`mSampleTime`, `None` when the system gave none), its moment, both sides.
    pub fn block(&self, sample: Option<f64>, ts_ns: u64, mic: &[f32], other: &[f32]) {
        let frames = mic.len().max(other.len());
        let expected = f64::from_bits(self.next.load(Ordering::Relaxed));
        let sample = sample.filter(|_| frames > 0).unwrap_or(f64::NAN);
        self.next.store((sample + frames as f64).to_bits(), Ordering::Relaxed);
        // Not a number on either side gives 0 here.
        let ms = ((sample - expected).abs() * 1000.0 / f64::from(self.rate)) as u64;
        if ms >= STOP_MS {
            self.longest_ms.fetch_max(ms, Ordering::Relaxed);
            self.stops.fetch_add(1, Ordering::Relaxed);
        }
        let (mut silent, mut stretch) = (0, 0);
        for sample in other {
            silent = if sample.abs() > DIGITAL_SILENCE { 0 } else { silent + 1 };
            stretch = stretch.max(silent);
        }
        if stretch < other.len() {
            self.sounding.fetch_add(1, Ordering::Relaxed);
            // A millisecond of nothing but zeros: a wave has one zero at a time.
            self.in_pieces.fetch_add(u64::from(stretch >= self.rate as usize / 1000), Ordering::Relaxed);
        }
        let quiet = if rms(mic) < HEARD_LEVEL { self.quiet_frames.load(Ordering::Relaxed) + frames as u64 } else { 0 };
        self.quiet_frames.store(quiet, Ordering::Relaxed);
        let _ = self.first_ns.compare_exchange(0, ts_ns, Ordering::Relaxed, Ordering::Relaxed);
        self.last_ns.store(ts_ns, Ordering::Relaxed);
    }

    pub fn so_far(&self) -> Counted {
        let of = |count: &AtomicU64| count.load(Ordering::Relaxed);
        // The pieces first: a block that comes in between is one with sound, never one in pieces too many.
        let in_pieces = of(&self.in_pieces);
        Counted {
            stops: of(&self.stops),
            longest_ms: of(&self.longest_ms),
            sounding: of(&self.sounding),
            in_pieces,
            mic_quiet_ms: of(&self.quiet_frames) * 1000 / u64::from(self.rate),
            first_ns: of(&self.first_ns),
            last_ns: of(&self.last_ns),
        }
    }
}

/// How the other side came back after a stop, when it did not come back whole.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Case {
    Pieces,
    Silence,
}

/// The look at the other side after a stop, or after an opening that is to end one.
#[derive(Clone, Copy, Debug)]
struct Look {
    asked_at: Instant,
    begins: Instant,
    /// What was counted when it began.
    from: Option<(Counted, Instant)>,
}

/// Decides when the stream is opened anew.
#[derive(Debug, Default)]
pub struct Mending {
    /// The open stream's stops that were seen.
    stops: u64,
    look: Option<Look>,
    /// Openings since the last stop.
    tries: usize,
    /// The stream was opened by us and not looked at yet.
    new: bool,
    opened_at: Option<Instant>,
    /// For the log, until the new stream brings its first block: why, how long the sound had stood still, the old one's last block.
    why: Option<(Case, u64, u64)>,
}

impl Mending {
    /// One look at the open stream, about ten times a second. An answer: it has to be opened anew now.
    pub fn look(&mut self, counted: Counted, now: Instant) -> Option<Case> {
        if std::mem::take(&mut self.new) {
            self.opened_at = Some(now);
            self.look = Some(Look { asked_at: now, begins: now, from: None });
        }
        if counted.stops != self.stops {
            self.stops = counted.stops;
            if self.opened_at.is_none_or(|at| now.saturating_duration_since(at) >= OWN_BEGINNING) {
                self.tries = 0;
            }
            let asked_at = self.look.map_or(now, |look| look.asked_at);
            if now.saturating_duration_since(asked_at) < AT_THE_LATEST {
                self.look = Some(Look { asked_at, begins: now + SETTLED_AFTER, from: None });
            }
        }
        let look = self.look.as_mut().filter(|look| now >= look.begins)?;
        let (then, since) = *look.from.get_or_insert((counted, now));
        let sounding = counted.sounding.saturating_sub(then.sounding);
        let case = if sounding < BLOCKS {
            Case::Silence
        } else if counted.in_pieces.saturating_sub(then.in_pieces) * 2 >= sounding {
            Case::Pieces
        } else {
            self.look = None;
            return None;
        };
        // None: it did not help often enough, and it is left.
        let apart = *APART.get(self.tries)?;
        let due = self.opened_at.map_or(since, |at| since.max(at + apart));
        let quiet = case == Case::Pieces || counted.mic_quiet_ms >= QUIET_MS || now.saturating_duration_since(due) >= WAITS_FOR_QUIET;
        (now >= due && quiet).then_some(case)
    }

    /// The stream was opened anew for `case`; `old` is what the one before it had counted.
    pub fn opened(&mut self, case: Case, old: Counted) {
        (self.new, self.stops, self.look, self.tries) = (true, 0, None, self.tries + 1);
        self.why = Some((case, old.longest_ms, old.last_ns));
    }

    /// One line for the log for each opening, once the new stream brings something.
    pub fn log_line(&mut self, counted: Counted) -> Option<String> {
        let (case, ms, last_ns) = self.why.filter(|_| counted.first_ns > 0)?;
        self.why = None;
        let stood = if ms > 0 { format!("the system's sound had stood still for {ms} ms") } else { "the last opening had not helped".into() };
        let came = if case == Case::Pieces { "in pieces" } else { "as nothing but silence" };
        Some(format!("{stood}, and the other side came {came}: opened anew, nothing was recorded for {} ms", counted.first_ns.saturating_sub(last_ns) / 1_000_000))
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    const BLOCK: usize = 512;
    const RATE: u32 = 48_000;

    fn after(t0: Instant, ms: u64) -> Instant {
        t0 + Duration::from_millis(ms)
    }

    /// Blocks with these jumps between them; both sides are silent.
    fn after_jumps(jumps: &[f64]) -> Counted {
        let (counts, mut sample) = (Counts::new(RATE), 1_000.0);
        for jump in jumps.iter().chain([&0.0]) {
            counts.block(Some(sample), 1, &[0.0; BLOCK], &[0.0; BLOCK]);
            sample += BLOCK as f64 + jump;
        }
        counts.so_far()
    }

    #[test]
    fn only_a_jump_of_20_ms_or_more_is_a_stop() {
        assert_eq!(after_jumps(&[0.0, 0.0, 0.0]).stops, 0, "one block after the other");
        assert_eq!(after_jumps(&[0.0, 512.0, 900.0]).stops, 0, "one block late, and 18 ms");
        let counted = after_jumps(&[0.0, 1_024.0, 0.0, 1_204.0, 0.0, 3_292.0, 0.0]);
        assert_eq!((counted.stops, counted.longest_ms), (3, 68), "two blocks; the shortest and the first that broke a tap");
        assert_eq!(after_jumps(&[-48_000.0]).stops, 1, "a count that begins again is one too");
    }

    #[test]
    fn a_block_without_a_number_or_without_sound_is_no_stop() {
        let counts = Counts::new(RATE);
        for (sample, frames) in [(Some(0.0), BLOCK), (None, BLOCK), (Some(90_000.0), BLOCK), (Some(90_512.0), 0), (Some(200_000.0), BLOCK), (Some(200_512.0), BLOCK)] {
            counts.block(sample, 1, &vec![0.0; frames], &[]);
        }
        assert_eq!(counts.so_far().stops, 0, "nothing is known about the block before");
        Counts::new(0).block(Some(0.0), 1, &[0.1; 4], &[0.1; 4]); // a device that goes away may answer with a rate of 0
    }

    #[test]
    fn only_macos_26_and_later_break_a_tap() {
        assert_eq!([14, 15, 16, 26, 27].map(breaks_taps), [false, false, true, true, true]);
    }

    /// A tone in the frames `from..to` of a block, zeros in the rest.
    fn tone(from: usize, to: usize) -> Vec<f32> {
        (0..BLOCK).map(|n| if (from..to).contains(&n) { 0.3 * (n as f32 * 0.0576).sin() } else { 0.0 }).collect()
    }

    #[test]
    fn a_silent_stretch_inside_a_block_with_sound_is_what_tells() {
        let of = |other: Vec<f32>| {
            let counts = Counts::new(RATE);
            counts.block(None, 1, &[], &other);
            (counts.so_far().sounding, counts.so_far().in_pieces)
        };
        assert_eq!(of(tone(0, BLOCK)), (1, 0), "its zeros come one at a time");
        assert_eq!([of(tone(0, 299)), of(tone(12, 112))], [(1, 1); 2], "the two shapes that were measured");
        assert_eq!([of(vec![0.0; BLOCK]), of(vec![1.0 / 65_536.0; BLOCK]), of(vec![f32::NAN; BLOCK]), of(Vec::new())], [(0, 0); 4]);
        assert_eq!(of((0..BLOCK).map(|n| [0.0, 0.0, 1.0, 0.0, -1.0][n * n % 5] / 32_768.0).collect()), (1, 0), "a very quiet room has many zeros, never a millisecond of them");
    }

    #[test]
    fn the_microphone_is_quiet_from_its_last_loud_block_on() {
        let counts = Counts::new(RATE);
        let quiet = |mic: &[f32], blocks: usize| {
            (0..blocks).for_each(|_| counts.block(None, 1, mic, &[0.0; BLOCK]));
            counts.so_far().mic_quiet_ms
        };
        assert_eq!(quiet(&[0.001; BLOCK], 30), 320, "a room");
        assert_eq!(quiet(&[0.1; BLOCK], 1), 0, "a voice");
        assert_eq!(quiet(&[0.0; BLOCK], 15), 160, "muted");
        assert_eq!(quiet(&[], 15), 320, "a recording without one");
    }

    #[test]
    fn the_first_and_the_last_block_are_known_by_their_moment() {
        let counts = Counts::new(RATE);
        assert_eq!((counts.so_far().first_ns, counts.so_far().last_ns), (0, 0));
        (5..9).for_each(|ts| counts.block(None, ts, &[], &[]));
        assert_eq!((counts.so_far().first_ns, counts.so_far().last_ns), (5, 8));
    }

    /// What a pretend stream's other side brings in a tenth of a second.
    #[derive(Clone, Copy, Debug, PartialEq)]
    enum Other {
        Whole,
        Pieces,
        Silence,
    }

    /// A pretend Mac in steps of a tenth of a second. An opening takes two of them, and the new device's tap is silent for
    /// two more.
    struct Mac {
        mending: Mending,
        t0: Instant,
        tenth: u64,
        counted: Counted,
        opened: Vec<(u64, Case)>,
        lost: [u64; 2],
        /// Tenths in which the new device is not open or silent.
        opening: u64,
        broken: bool,
    }

    impl Mac {
        fn new() -> Self {
            Self { mending: Mending::default(), t0: Instant::now(), tenth: 0, counted: Counted::default(), opened: Vec::new(), lost: [0, 0], opening: 0, broken: false }
        }

        /// `other`: what the other side brings now, `speaks`: the microphone is not quiet. When it was opened anew is kept, in
        /// tenths, and how many tenths each side (microphone, other) lost.
        fn step(&mut self, stop: bool, other: Other, speaks: bool) {
            self.tenth += 1;
            if self.opening > 0 {
                self.opening -= 1;
                self.lost[1] += 1;
                if self.opening >= 2 {
                    self.lost[0] += 1;
                    return;
                }
            }
            self.counted.stops += u64::from(stop);
            self.counted.mic_quiet_ms = if speaks { 0 } else { self.counted.mic_quiet_ms + 100 };
            if self.opening == 0 && other != Other::Silence {
                self.counted.sounding += 9;
                self.counted.in_pieces += if other == Other::Pieces { 9 } else { 0 };
            }
            if let Some(case) = self.mending.look(self.counted, after(self.t0, self.tenth * 100)) {
                self.opened.push((self.tenth, case));
                self.mending.opened(case, self.counted);
                (self.counted, self.opening, self.broken) = (Counted::default(), 4, false);
            }
        }

        fn steps(&mut self, tenths: u64, other: Other, speaks: bool) -> &mut Self {
            (0..tenths).for_each(|_| self.step(false, other, speaks));
            self
        }
    }

    #[test]
    fn without_a_stop_nothing_is_done() {
        let mut mac = Mac::new();
        mac.steps(600, Other::Whole, true).steps(36_000, Other::Silence, false).steps(600, Other::Pieces, false);
        assert_eq!(mac.opened, [], "an hour in which nobody says anything");
    }

    /// A stop in the first tenth, and what the other side brings from then on, until it was opened anew.
    fn after_a_stop(other: Other, speaks: impl Fn(u64) -> bool) -> Vec<(u64, Case)> {
        let mut mac = Mac::new();
        mac.step(true, other, speaks(1));
        while mac.tenth < 2_000 {
            let now = if mac.opened.is_empty() { other } else { Other::Whole };
            mac.step(false, now, speaks(mac.tenth + 1));
        }
        mac.opened
    }

    #[test]
    fn an_other_side_that_is_heard_whole_stays_as_it_is() {
        assert_eq!(after_a_stop(Other::Whole, |_| false), []);
        // A word begins and ends inside a block; the blocks between are full.
        let (mut mending, t0) = (Mending::default(), Instant::now());
        let mut look = |tenth: u64, sounding, in_pieces| mending.look(Counted { stops: 1, sounding, in_pieces, ..Counted::default() }, after(t0, tenth * 100));
        assert_eq!([look(0, 0, 0), look(1, 0, 0), look(2, 5, 2), look(3, 5, 2), look(90, 5, 2)], [None; 5]);
    }

    #[test]
    fn an_other_side_in_pieces_is_opened_anew_at_once_and_only_once() {
        assert_eq!(after_a_stop(Other::Pieces, |_| true), [(3, Case::Pieces)], "though our user speaks");
    }

    #[test]
    fn silence_is_opened_anew_when_the_microphone_is_quiet_too() {
        assert_eq!(after_a_stop(Other::Silence, |_| false), [(3, Case::Silence)], "nobody speaks, or the microphone is muted");
        assert_eq!(after_a_stop(Other::Silence, |tenth| tenth <= 20), [(23, Case::Silence)], "300 ms after our user's last word");
        assert_eq!(after_a_stop(Other::Silence, |_| true), [(52, Case::Silence)], "no word of a pause: after five seconds");
    }

    #[test]
    fn a_person_who_was_only_quiet_ends_it_with_their_next_word() {
        let mut mac = Mac::new();
        mac.step(true, Other::Silence, true);
        mac.steps(20, Other::Silence, true).steps(10, Other::Whole, true).steps(3_000, Other::Silence, false);
        assert_eq!(mac.opened, [], "heard before our user made a pause: nothing was broken");
    }

    #[test]
    fn what_stays_silent_is_tried_again_after_10_and_30_seconds_and_then_left() {
        let mut mac = Mac::new();
        mac.step(true, Other::Silence, false);
        mac.steps(36_000, Other::Silence, false);
        let at: Vec<u64> = mac.opened.iter().map(|(tenth, _)| *tenth).collect();
        assert_eq!(at, [3, 106, 409], "tenths of a second, in an hour");
        // The next stop begins anew.
        mac.step(true, Other::Silence, false);
        mac.steps(100, Other::Silence, false);
        assert_eq!(mac.opened.len(), 4);
        // And what was heard whole once is finished.
        let mut mac = Mac::new();
        mac.step(true, Other::Silence, false);
        mac.steps(50, Other::Silence, false).steps(10, Other::Whole, false).steps(36_000, Other::Silence, false);
        assert_eq!(mac.opened.len(), 1);
    }

    #[test]
    fn a_device_that_always_jumps_at_its_beginning_is_not_opened_for_ever() {
        let mut mac = Mac::new();
        mac.step(true, Other::Silence, false);
        for _ in 0..36_000 {
            // The first look at each new device: it jumped already.
            let jumped = mac.opening == 2;
            mac.step(jumped, Other::Silence, false);
        }
        assert_eq!(mac.opened.len(), 3);
    }

    #[test]
    fn a_row_of_stops_is_one_and_is_answered_after_its_last_one() {
        let mut mac = Mac::new();
        (0..5).for_each(|_| mac.step(true, Other::Pieces, true));
        mac.steps(100, Other::Whole, true);
        assert_eq!(mac.opened, [], "whole after the last one");
        let mut mac = Mac::new();
        (0..100).for_each(|_| mac.step(true, Other::Pieces, true));
        assert_eq!(mac.opened.first(), Some(&(12, Case::Pieces)), "a row without an end is not waited for");
    }

    /// Half an hour with a stop every so many tenths, each of which breaks the tap: for how much of the time each side is lost,
    /// in percent (microphone, other). Our user speaks for three seconds of four, or without a break.
    fn lost(every: u64, broken: Other, without_a_break: bool) -> (f64, f64) {
        let mut mac = Mac::new();
        let all = 18_000;
        for tenth in 1..=all {
            let stop = tenth % every == 0;
            mac.broken |= stop && mac.opening < 2;
            mac.lost[1] += u64::from(mac.broken);
            let other = if mac.broken { broken } else { Other::Whole };
            mac.step(stop, other, without_a_break || tenth % 40 < 30);
        }
        (mac.lost[0] as f64 * 100.0 / all as f64, mac.lost[1] as f64 * 100.0 / all as f64)
    }

    #[test]
    fn a_mac_that_stops_often_loses_little_of_the_microphone_for_the_other_side() {
        // Without an opening the other side is lost from the first stop on, and the microphone never. The other side at most:
        // in pieces while our user speaks without a break; silent while they make pauses; silent while they make none.
        for (every, at_most) in [(600, [2, 7, 10]), (200, [4, 19, 28]), (50, [15, 45, 57]), (20, [75, 93, 91]), (10, [90, 93, 96])] {
            for ((broken, without_a_break), at_most) in [(Other::Pieces, true), (Other::Silence, false), (Other::Silence, true)].into_iter().zip(at_most) {
                let (mic, other) = lost(every, broken, without_a_break);
                println!("a stop every {:>2} s, {broken:?}, our user {}: lost {mic:.1} % of the microphone, {other:.1} % of the other side", every / 10, if without_a_break { "speaks without a break" } else { "makes pauses" });
                assert!(mic <= if every >= 50 { 4.0 } else { 6.5 }, "every {every}: {mic} % of the microphone");
                assert!(other <= f64::from(at_most), "every {every}, {broken:?}: {other} %");
            }
        }
    }

    #[test]
    fn each_opening_has_one_line_in_the_log() {
        let (mut mending, second) = (Mending::default(), 1_000_000_000);
        assert_eq!(mending.log_line(Counted { first_ns: second, ..Counted::default() }), None);
        mending.opened(Case::Pieces, Counted { longest_ms: 400, last_ns: 5 * second, ..Counted::default() });
        assert_eq!(mending.log_line(Counted::default()), None, "the new one has brought nothing yet");
        let new = Counted { first_ns: 5 * second + 123_456_789, ..Counted::default() };
        assert_eq!(mending.log_line(new).unwrap(), "the system's sound had stood still for 400 ms, and the other side came in pieces: opened anew, nothing was recorded for 123 ms");
        assert_eq!(mending.log_line(new), None);
        mending.opened(Case::Silence, Counted { last_ns: 9 * second, ..Counted::default() });
        assert!(mending.log_line(Counted { first_ns: 10 * second, ..Counted::default() }).unwrap().starts_with("the last opening had not helped, and the other side came as nothing but silence"));
    }
}
