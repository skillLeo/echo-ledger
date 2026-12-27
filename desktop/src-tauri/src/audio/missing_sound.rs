//! Where a recording has no sound of the other side although there was some: a hole of a second or more is told with its place and
//! its length, so nobody takes it for a silence (macOS 26 loses the computer's sound now and then, `sound_stops`).
//!
//! That nothing was recorded proves nothing: the other person may have said nothing. Two things do:
//!
//! - The recording's own blocks. A broken tap leaves the same part of every block empty ([`Counted::broken_to_ns`]). For a moment
//!   other sounds do that too, so it has to go on for a second.
//! - The listener, a second tap beside the recording. It hears somebody, and the recording has nothing for longer than the two can
//!   be out of step.
//!
//! So a hole that nobody can prove is not told: one in which the second tap was broken as well, and the first moments after the
//! recording broke while the other side was quiet. All times are nanoseconds awake (`mach_absolute_time`), as the blocks have them.
//! This only counts. It opens nothing, closes nothing and changes nothing in a recording.

use std::sync::{Mutex, MutexGuard};

use super::notes::{MAX_MARKERS, MAX_NOTE_CHARS, MAX_TAG_CHARS, clean};
use super::sound_stops::{Counted, HEARD_MS, LASTS_MS, PAUSE_NS, SURE_FOR};
use crate::net::models::MarkerDto;

const MS: u64 = 1_000_000;
/// A shorter hole is not told.
pub const TOLD_FROM_MS: u64 = 1_000;
/// The recording's stream closed inside a hole and opened anew within this time: one hole. After longer nobody knows.
const OPENING_NS: u64 = 5_000 * MS;
/// They spoke when the sound stood still: heard at most so long before.
const RIGHT_BEFORE_NS: u64 = 500 * MS;

/// From when to when there is no sound of the other side.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Hole {
    pub from_ns: u64,
    pub to_ns: u64,
    /// Some of it is there, a piece of each block; else nothing at all.
    pub in_pieces: bool,
}

impl Hole {
    pub fn ms(&self) -> u64 {
        self.to_ns.saturating_sub(self.from_ns) / MS
    }
}

/// Watches the open stream beside `sound_stops::Mending`, with the same looks.
#[derive(Debug, Default)]
pub struct MissingSound {
    /// The hole that goes on. Its end is where somebody was last known to speak in it, and `sure_ns` where that began.
    hole: Option<Hole>,
    sure_ns: u64,
    /// A new stream opened since then, and when its first block came: there the hole is over if nothing says else.
    opened: bool,
    anew_ns: Option<u64>,
    /// Until when the recording had clear sound, and when the first stop after that began.
    clear_ns: u64,
    stop_ns: u64,
    /// Up to where the two signs were seen.
    broken_ns: u64,
    beside_ns: u64,
    found: Vec<Hole>,
}

impl MissingSound {
    /// One look, with what [`super::sound_stops::Mending::look`] gets.
    pub fn look(&mut self, ours: Counted, beside: Option<Counted>) {
        if ours.first_ns == 0 {
            return;
        }
        if std::mem::take(&mut self.opened)
            && let Some(hole) = self.hole
        {
            self.anew_ns = Some(ours.first_ns).filter(|first| *first <= hole.to_ns + OPENING_NS);
            if self.anew_ns.is_none() {
                self.ends();
            }
        }
        self.is_in_pieces(&ours);
        self.is_heard(&ours);
        if self.stop_ns == 0 && ours.stop_ns > self.clear_ns {
            self.stop_ns = ours.stop_ns;
        }
        if let Some(theirs) = beside {
            self.is_heard_beside(&theirs);
        }
        // They have said nothing for a while, or the new stream is whole and they are quiet.
        if self.last_ns().is_some_and(|last| ours.last_ns > last + PAUSE_NS) {
            self.ends();
        }
    }

    fn is_heard(&mut self, ours: &Counted) {
        if ours.clear_to_ns > self.clear_ns && ours.clear_to_ns.saturating_sub(ours.clear_from_ns) >= HEARD_MS * MS {
            self.is_over(self.anew_ns.unwrap_or(ours.clear_from_ns));
            (self.clear_ns, self.stop_ns) = (ours.clear_to_ns, 0);
        }
    }

    fn is_in_pieces(&mut self, ours: &Counted) {
        // Read while the block writes: the beginning may be newer than the end. The next look has both.
        if ours.broken_to_ns > self.broken_ns && ours.broken_from_ns < ours.broken_to_ns {
            self.broken_ns = ours.broken_to_ns;
            if self.hole.is_some() || ours.broken_to_ns - ours.broken_from_ns >= TOLD_FROM_MS * MS {
                self.is_lost(ours.broken_from_ns, ours.broken_to_ns, true);
            }
        }
    }

    fn is_heard_beside(&mut self, theirs: &Counted) {
        let (from, to) = (theirs.clear_from_ns, theirs.clear_to_ns);
        // The listener may be a moment behind: what it hears so soon after the recording's own sound may be that same sound. When it
        // is ahead, the recording's own sound comes at once and ends a hole that is too short to tell.
        if to > self.beside_ns && to > self.clear_ns + SURE_FOR.as_nanos() as u64 && to.saturating_sub(from) >= LASTS_MS * MS {
            self.beside_ns = to;
            self.is_lost(from, to, false);
        }
    }

    /// Somebody was there from `from` to `to`, and the recording does not have it.
    fn is_lost(&mut self, from: u64, to: u64, in_pieces: bool) {
        // They spoke until the sound stood still, and soon after it: the hole began there, before anybody listened.
        let spoke = self.clear_ns > 0 && self.stop_ns > 0 && self.stop_ns.saturating_sub(self.clear_ns) <= RIGHT_BEFORE_NS;
        let begins = if spoke && from.saturating_sub(self.stop_ns) <= PAUSE_NS { from.min(self.stop_ns) } else { from };
        if self.hole.is_none() {
            self.sure_ns = from.max(self.clear_ns);
        }
        let hole = self.hole.get_or_insert(Hole { from_ns: begins.max(self.clear_ns), to_ns: to, in_pieces });
        (hole.to_ns, hole.in_pieces) = (hole.to_ns.max(to), hole.in_pieces || in_pieces);
        // An opening in between has not helped.
        self.anew_ns = None;
    }

    fn last_ns(&self) -> Option<u64> {
        self.hole.map(|hole| hole.to_ns.max(self.anew_ns.unwrap_or(0)))
    }

    fn is_over(&mut self, at_ns: u64) {
        self.anew_ns = None;
        if let Some(hole) = self.hole.take() {
            // A listener that is only ahead of the recording says nothing about the time before.
            let is_sure = at_ns.saturating_sub(self.sure_ns) >= SURE_FOR.as_nanos() as u64;
            let hole = Hole { from_ns: if is_sure { hole.from_ns } else { self.sure_ns }, to_ns: at_ns, ..hole };
            if hole.ms() >= TOLD_FROM_MS {
                self.found.push(hole);
            }
        }
    }

    /// Another stream is open, whatever for.
    pub fn new_stream(&mut self) {
        (self.opened, self.anew_ns, self.broken_ns) = (true, None, 0);
    }

    /// The hole that goes on ends where it is known to be: the recording stops or pauses, or nobody has spoken for a while.
    pub fn ends(&mut self) {
        if let Some(last) = self.last_ns() {
            self.is_over(last);
        }
    }

    /// The holes that are over and were not told yet, the oldest first.
    pub fn take(&mut self) -> Vec<Hole> {
        std::mem::take(&mut self.found)
    }
}

/// A hole in recorded time.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Missing {
    pub from_ms: u64,
    pub to_ms: u64,
}

impl Missing {
    /// Its length as it is told.
    pub fn seconds(&self) -> u64 {
        (self.to_ms.saturating_sub(self.from_ms) + 500) / 1_000
    }
}

/// A recording keeps so many. Of more the shortest go.
pub const MOST: usize = 200;
/// The last recordings whose holes can still be asked for: the call that is over keeps its record for a while.
const RECORDINGS: usize = 8;

/// The holes of the last recordings, by client_ref. Only recordings that have one stand here.
static KEPT: Mutex<Vec<(String, Vec<Missing>)>> = Mutex::new(Vec::new());

fn kept() -> MutexGuard<'static, Vec<(String, Vec<Missing>)>> {
    KEPT.lock().unwrap_or_else(|p| p.into_inner())
}

/// This recording has one more hole.
pub fn keep(recording: &str, hole: Missing) {
    let mut kept = kept();
    let at = kept.iter().position(|(of, _)| of == recording).unwrap_or_else(|| {
        if kept.len() == RECORDINGS {
            kept.remove(0);
        }
        kept.push((recording.into(), Vec::new()));
        kept.len() - 1
    });
    let holes = &mut kept[at].1;
    holes.push(hole);
    if holes.len() > MOST
        && let Some((shortest, _)) = holes.iter().enumerate().min_by_key(|(_, hole)| hole.to_ms.saturating_sub(hole.from_ms))
    {
        holes.remove(shortest);
    }
}

/// `missing.mark`, `missing.soundOne` and `missing.sound` of tokens/words/call.json, in the languages of the call window.
const SAID: [(&str, [&str; 3]); 3] = [
    ("en", ["Sound missing", "The computer’s sound was missing for 1 second", "The computer’s sound was missing for {n} seconds"]),
    ("ar", ["صوت مفقود", "غاب صوت الكمبيوتر لمدة ثانية واحدة", "غاب صوت الكمبيوتر. عدد الثواني: {n}"]),
    ("ur", ["آواز غائب", "کمپیوٹر کی آواز 1 سیکنڈ تک غائب رہی", "کمپیوٹر کی آواز {n} سیکنڈ تک غائب رہی"]),
];

/// The bookmarks of a recording with one more at each of its holes, in time order: what it is, and its length. The person's own
/// go first when there are too many.
pub fn bookmarked(mut markers: Vec<MarkerDto>, holes: &[Missing], language: &str) -> Vec<MarkerDto> {
    let (_, [tag, one, many]) = SAID.iter().find(|(of, _)| *of == language).unwrap_or(&SAID[0]);
    let room = MAX_MARKERS.saturating_sub(markers.len());
    markers.extend(holes.iter().take(room).map(|hole| {
        let note = if hole.seconds() == 1 { one.to_string() } else { many.replace("{n}", &hole.seconds().to_string()) };
        MarkerDto { at_ms: hole.from_ms, tag: clean(Some(tag), MAX_TAG_CHARS), note: clean(Some(&note), MAX_NOTE_CHARS) }
    }));
    markers.sort_by_key(|marker| marker.at_ms);
    markers
}

/// The holes of a recording so far, the oldest first.
pub fn of(recording: &str) -> Vec<Missing> {
    kept().iter().find(|(of, _)| of == recording).map(|(_, holes)| holes.clone()).unwrap_or_default()
}

#[cfg(test)]
mod tests {
    use std::time::{Duration, Instant};

    use super::super::sound_stops::{Counts, Mending};
    use super::*;

    const RATE: u32 = 48_000;
    const BLOCK: u64 = 512;

    #[derive(Clone, Copy, Debug, PartialEq)]
    enum Tap {
        Whole,
        Zeros,
        /// These frames of each block, the rest is zeros.
        Piece(usize, usize),
    }
    use Tap::*;

    /// The shape that was measured on macOS 26.7.3 on 27 December 2026 (real-46): 19 s of it in one piece.
    const MEASURED: Tap = Piece(13, 87);

    /// A pretend Mac that gives real blocks. Every time in ms from the beginning of the recording.
    struct Mac<'a> {
        /// How loud the other side is at this moment; 0 is digital silence.
        speaks: &'a dyn Fn(u64) -> f32,
        /// What the recording's stream with this number (the first is 0) gives at this moment, and the listener with its number.
        ours: &'a dyn Fn(u64, usize) -> Tap,
        theirs: &'a dyn Fn(u64, u64) -> Tap,
        /// When the sound stands still for 40 ms, for every device.
        stops: &'a [u64],
        /// The listener answers so long after it was asked for; `None`: never.
        answers: Option<u64>,
        /// The recording has everything so much later than the listener, or so much sooner.
        later: i64,
        /// Nothing of ours opens: only the holes are looked at.
        mends: bool,
    }

    const HEALTHY: Mac = Mac { speaks: &|_| 0.3, ours: &|_, _| Whole, theirs: &|_, _| Whole, stops: &[], answers: Some(300), later: 0, mends: true };

    /// Words of 300 ms and pauses of 100.
    fn talks(ms: u64) -> f32 {
        if ms % 400 < 300 { 0.3 } else { 0.0 }
    }

    #[derive(Debug, PartialEq)]
    struct Came {
        /// From when to when, in ms, and whether in pieces.
        holes: Vec<(u64, u64, bool)>,
        opened: usize,
        listeners: u64,
    }

    impl Mac<'_> {
        fn block(&self, tap: Tap, from_frame: u64) -> Vec<f32> {
            let there = match tap {
                Whole => 0..BLOCK as usize,
                Zeros => 0..0,
                Piece(from, to) => from..to,
            };
            let (mut block, mut level) = (vec![0.0; BLOCK as usize], (u64::MAX, 0.0));
            for n in there {
                let frame = from_frame + n as u64;
                if level.0 != frame / 48 {
                    level = (frame / 48, (self.speaks)(frame / 48));
                }
                block[n] = level.1 * ((frame % 97) as f32 / 48.0 - 1.0);
            }
            block
        }

        /// The recording of so many seconds, and what was told of it, also at its end.
        fn records(&self, seconds: u64) -> Came {
            const BEGAN: u64 = 7_000_000_000_000;
            let (t0, frames_ns) = (Instant::now(), |frames: u64| BEGAN + frames * 1_000_000_000 / u64::from(RATE));
            let (mut mending, mut missing) = (Mending::default(), MissingSound::default());
            mending.new_stream(false, t0);
            missing.new_stream();
            let mut stream = (0, Counts::new(RATE), 0);
            let mut beside: Option<(u64, Counts, u64)> = None;
            let (mut frame, mut jumped, mut listeners, mut found) = (0, 0, 0, Vec::new());
            for look in 1..=seconds * 10 {
                while frame < look * 4_800 {
                    let ms = frame / 48;
                    if self.stops.iter().any(|stop| (ms.saturating_sub(10)..=ms).contains(stop)) && jumped + 100 < ms.max(100) {
                        (jumped, frame) = (ms, frame + 1_920);
                    }
                    let ms = frame / 48;
                    let (number, counts, from) = &stream;
                    if ms >= *from {
                        let late = frame.saturating_sub(self.later.max(0) as u64 * 48);
                        counts.block(Some(frame as f64), frames_ns(frame), BLOCK as usize, &self.block((self.ours)(ms, *number), late));
                    }
                    if let Some((number, counts, _)) = beside.as_ref().filter(|(.., from)| ms >= *from) {
                        let late = frame.saturating_sub(self.later.min(0).unsigned_abs() * 48);
                        counts.block(Some(frame as f64), frames_ns(frame), BLOCK as usize, &self.block((self.theirs)(ms, *number), late));
                    }
                    frame += BLOCK;
                }
                let now = t0 + Duration::from_millis(look * 100);
                let (ours, theirs) = (stream.1.so_far(), beside.as_ref().map(|(_, counts, _)| counts.so_far()).filter(|theirs| theirs.first_ns > 0));
                missing.look(ours, theirs);
                if let Some(broken) = mending.look(ours, theirs, now).filter(|_| self.mends) {
                    mending.opens_anew(broken, ours);
                    mending.new_stream(true, now);
                    missing.new_stream();
                    stream = (stream.0 + 1, Counts::new(RATE), look * 100 + 100);
                }
                if beside.as_ref().map(|(number, ..)| *number) != mending.listener() {
                    listeners += u64::from(mending.listener().is_some());
                    beside = mending.listener().map(|number| (number, Counts::new(RATE), self.answers.map_or(u64::MAX, |after| look * 100 + after)));
                }
                found.extend(missing.take());
            }
            missing.ends();
            found.extend(missing.take());
            let ms = |ns: u64| (ns - BEGAN) / MS;
            Came { holes: found.iter().map(|hole| (ms(hole.from_ns), ms(hole.to_ns), hole.in_pieces)).collect(), opened: stream.0, listeners }
        }
    }

    /// One hole, from and to about these ms.
    #[track_caller]
    fn one_hole(came: &Came, from: u64, to: u64, within: u64) {
        let [(is_from, is_to, _)] = came.holes[..] else { panic!("one hole: {came:?}") };
        assert!(is_from.abs_diff(from) <= within && is_to.abs_diff(to) <= within, "from {from} to {to}: {came:?}");
    }

    #[test]
    fn a_side_that_breaks_and_is_opened_anew_has_one_hole_from_the_stop_to_the_opening() {
        for tap in [Zeros, MEASURED, Piece(0, 299), Piece(200, 300)] {
            let came = Mac { ours: &|ms, stream| if ms >= 20_000 && stream == 0 { tap } else { Whole }, stops: &[20_000], answers: Some(600), ..HEALTHY }.records(60);
            let [(from, to, in_pieces)] = came.holes[..] else { panic!("{tap:?}: {came:?}") };
            assert!((19_980..=20_050).contains(&from) && (21_000..=21_900).contains(&to), "{tap:?}: {came:?}");
            assert_eq!((in_pieces, came.opened), (tap != Zeros, 1), "{tap:?}");
        }
    }

    #[test]
    fn a_side_in_pieces_is_whole_again_within_a_second_when_a_second_tap_is_quick() {
        // Music, so that no pause of theirs costs time. The listener is there after 0.3 s, and the new stream after 0.1 s.
        let ms = |tap: Tap| {
            let came = Mac { ours: &|ms, stream| if ms >= 20_000 && stream == 0 { tap } else { Whole }, stops: &[20_000], ..HEALTHY }.records(30);
            assert_eq!(came.opened, 1, "{tap:?}");
            came.holes.first().map_or(0, |(from, to, _)| to - from)
        };
        assert_eq!(ms(MEASURED), 0, "too short to be told");
        assert!((1_000..=1_450).contains(&ms(Zeros)), "silence has to last before it is called broken: {} ms", ms(Zeros));
    }

    #[test]
    fn nineteen_seconds_in_pieces_that_no_second_tap_hears_whole_are_one_hole_with_their_length() {
        // As in real-46: a stop, then both taps bring a piece of each block, and both are whole again in the same moment.
        let broken = |ms: u64| if (30_000..49_300).contains(&ms) { MEASURED } else { Whole };
        for answers in [Some(300), None] {
            let came = Mac { speaks: &talks, ours: &|ms, _| broken(ms), theirs: &|ms, _| broken(ms), stops: &[30_000], answers, ..HEALTHY }.records(90);
            one_hole(&came, 30_000, 49_300, 450);
            assert_eq!(came.opened, 0, "nobody heard more than the recording");
        }
        // Without a stop that is seen, too.
        one_hole(&Mac { speaks: &talks, ours: &|ms, _| broken(ms), theirs: &|ms, _| broken(ms), ..HEALTHY }.records(90), 30_000, 49_300, 450);
    }

    #[test]
    fn another_second_tap_that_is_whole_ends_a_stretch_in_pieces() {
        // The first listener opens into the same trouble. The next one is whole.
        let came = Mac { speaks: &talks, ours: &|ms, stream| if ms >= 30_000 && stream == 0 { MEASURED } else { Whole }, theirs: &|_, number| if number == 1 { MEASURED } else { Whole }, stops: &[30_000], ..HEALTHY }.records(90);
        assert_eq!(came.opened, 1, "{came:?}");
        let [(from, to, true)] = came.holes[..] else { panic!("{came:?}") };
        assert!(from.abs_diff(30_000) < 100 && to < 36_000, "{came:?}");
    }

    #[test]
    fn a_quiet_side_is_never_a_hole() {
        // Quiet for minutes, on a broken tap as well: nothing was lost.
        for tap in [Whole, Zeros, MEASURED] {
            let came = Mac { speaks: &|ms| if ms < 10_000 { 0.3 } else { 0.0 }, ours: &|ms, _| if ms >= 15_000 { tap } else { Whole }, stops: &[15_000], ..HEALTHY }.records(200);
            assert_eq!((came.holes.len(), came.opened), (0, 0), "{tap:?}");
        }
        // They speak again after ten minutes: what is missing counts from then on, and is too short to tell.
        let came = Mac { speaks: &|ms| if (10_000..600_000).contains(&ms) { 0.0 } else { 0.3 }, ours: &|ms, stream| if ms >= 15_000 && stream == 0 { Zeros } else { Whole }, stops: &[15_000], ..HEALTHY }.records(630);
        assert_eq!((came.holes.len(), came.opened), (0, 1), "{came:?}");
    }

    #[test]
    fn a_healthy_recording_has_no_hole_whatever_is_played_and_however_often_the_sound_stops() {
        let ring = |ms: u64| if ms % 6_000 < 2_000 && ms % 40 < 20 { 0.2 } else { 0.0 };
        let clicks = |ms: u64| if ms % 128 < 4 { 0.5 } else { 0.0 };
        let yes = |ms: u64| if ms % 7_300 < 280 { 0.1 } else { 0.0 };
        let sentences = |ms: u64| if ms % 9_000 < 5_000 { talks(ms) } else { 0.0 };
        // Its gaps are at the same place of a block for a fifth of a second, and then they wander on.
        let buzzer = |ms: u64| if ms * 48 % 500 < 100 { 0.3 } else { 0.0 };
        let answers = |ms: u64| if ms % 1_800 < 280 { 0.3 } else { 0.0 };
        let shapes: [(&str, &dyn Fn(u64) -> f32); 9] = [("short answers", &answers), ("music", &|_| 0.3), ("noise at the level of nothing", &|_| 0.003_47), ("words", &talks), ("a ringing tone", &ring), ("clicks", &clicks), ("a buzzer", &buzzer), ("yes", &yes), ("sentences", &sentences)];
        let often: Vec<u64> = (1..15).map(|n| n * 3_000 + 700).collect();
        for (name, speaks) in shapes {
            for later in [-250, -100, 0, 128, 250] {
                for stops in [&[][..], &often[..]] {
                    for answers in [Some(100), Some(2_000)] {
                        let came = Mac { speaks, stops, later, answers, ..HEALTHY }.records(40);
                        assert_eq!((came.holes.len(), came.opened), (0, 0), "{name}, {later} ms, {} stops, {answers:?}: {came:?}", stops.len());
                    }
                }
            }
        }
    }

    #[test]
    fn a_hole_that_ends_by_itself_is_told_once_with_its_length() {
        for tap in [Zeros, MEASURED] {
            let came = Mac { ours: &|ms, _| if (20_000..28_500).contains(&ms) { tap } else { Whole }, stops: &[20_000], mends: false, ..HEALTHY }.records(60);
            one_hole(&came, 20_000, 28_500, 60);
        }
        // Less than a second is not told.
        let came = Mac { ours: &|ms, _| if (20_000..20_900).contains(&ms) { MEASURED } else { Whole }, stops: &[20_000], mends: false, ..HEALTHY }.records(60);
        assert_eq!(came.holes, []);
    }

    #[test]
    fn a_hole_is_told_once_wherever_it_ends_between_two_looks() {
        for later in (0..100).step_by(10) {
            let to = 28_500 + later;
            for speaks in [&(|_: u64| 0.3_f32) as &dyn Fn(u64) -> f32, &talks] {
                let came = Mac { speaks, ours: &|ms, _| if (20_000..to).contains(&ms) { MEASURED } else { Whole }, stops: &[20_000], mends: false, ..HEALTHY }.records(32);
                one_hole(&came, 20_000, to, 350);
            }
        }
    }

    #[test]
    fn a_pause_after_a_hole_is_no_hole() {
        // In pieces for five seconds, whole again wherever that is between two looks, and after 0.3 s they pause.
        for later in (0..100).step_by(10) {
            let to = 25_000 + later;
            let speaks = |ms: u64| if (to + 300..to + 1_900).contains(&ms) { 0.0 } else { 0.3 };
            let came = Mac { speaks: &speaks, ours: &|ms, _| if (20_000..to).contains(&ms) { MEASURED } else { Whole }, stops: &[20_000], answers: None, ..HEALTHY }.records(32);
            one_hole(&came, 20_000, to, 60);
        }
    }

    #[test]
    fn a_hole_ends_where_the_new_stream_begins_also_when_they_pause_just_then() {
        let one = |speaks: &dyn Fn(u64) -> f32| Mac { speaks, ours: &|ms, stream| if ms >= 20_000 && stream == 0 { Zeros } else { Whole }, stops: &[20_000], answers: Some(600), ..HEALTHY }.records(40);
        let whole = one(&|_| 0.3).holes[0].1;
        for again in [whole + 1_500, whole + 9_000] {
            let came = one(&|ms| if (whole..again).contains(&ms) { 0.0 } else { 0.3 });
            one_hole(&came, 20_000, whole, 20);
        }
    }

    #[test]
    fn a_side_that_comes_back_by_itself_after_an_opening_that_did_not_help_ends_its_hole_there() {
        let came = Mac { ours: &|ms, _| if (20_000..27_000).contains(&ms) { Zeros } else { Whole }, stops: &[20_000], ..HEALTHY }.records(60);
        assert_eq!(came.opened, 1, "the next opening waits longer: {came:?}");
        one_hole(&came, 20_000, 27_000, 60);
    }

    #[test]
    fn what_they_did_not_say_before_or_after_the_stop_is_not_counted() {
        // Quiet from the 17th second on, a stop at 20 s, and they speak again at 21.5 s.
        let speaks = |ms: u64| if (17_000..21_500).contains(&ms) { 0.0 } else { 0.3 };
        let came = Mac { speaks: &speaks, ours: &|ms, _| if (20_000..26_000).contains(&ms) { Zeros } else { Whole }, stops: &[20_000], mends: false, ..HEALTHY }.records(40);
        one_hole(&came, 21_500, 26_000, 60);
        // They begin to speak at 22 s and are heard for 0.2 s. Then the side breaks, and no stop is seen.
        let speaks = |ms: u64| if (17_000..22_000).contains(&ms) { 0.0 } else { 0.3 };
        let came = Mac { speaks: &speaks, ours: &|ms, _| if (22_200..26_000).contains(&ms) { Zeros } else { Whole }, stops: &[20_000], mends: false, ..HEALTHY }.records(40);
        one_hole(&came, 22_200, 26_000, 30);
    }

    #[test]
    fn an_opening_that_does_not_help_makes_no_second_hole() {
        let came = Mac { ours: &|ms, stream| if ms >= 20_000 && stream < 3 { Zeros } else { Whole }, stops: &[20_000], ..HEALTHY }.records(120);
        assert_eq!(came.opened, 3, "{came:?}");
        let [(from, to, false)] = came.holes[..] else { panic!("one hole over all openings: {came:?}") };
        assert!(from.abs_diff(20_000) < 60 && (55_000..70_000).contains(&to), "after 10 and 30 seconds: {came:?}");
    }

    #[test]
    fn a_person_who_stops_speaking_inside_a_hole_ends_it() {
        // Nothing opens anew. They speak until the 26th second, and again from the 50th on.
        let came = Mac { speaks: &|ms| if (26_000..50_000).contains(&ms) { 0.0 } else { 0.3 }, ours: &|ms, _| if ms >= 20_000 { Zeros } else { Whole }, stops: &[20_000], mends: false, ..HEALTHY }.records(56);
        assert_eq!(came.holes.len(), 2, "{came:?}");
        assert!(came.holes[0].0.abs_diff(20_000) < 60 && came.holes[0].1.abs_diff(26_000) < 60, "{came:?}");
        assert!(came.holes[1].0.abs_diff(50_000) < 60 && came.holes[1].1.abs_diff(56_000) < 60, "the end of the recording ends it: {came:?}");
    }

    #[test]
    fn a_device_that_was_away_for_long_is_not_part_of_a_hole() {
        // The stream closes at 24 s inside a hole and the next one opens so much later.
        for (away, to) in [(3_000, 27_000), (60_000, 24_000)] {
            let ms = |ms: u64| 1 + ms * MS;
            let ours = |from: u64, to: u64| Counted { first_ns: ms(from), last_ns: ms(to), clear_from_ns: ms(from), clear_to_ns: ms(to), ..Counted::default() };
            let broken = Counted { last_ns: ms(24_000), stop_ns: ms(20_000), broken_from_ns: ms(20_000), broken_to_ns: ms(24_000), ..ours(10_000, 20_000) };
            let mut missing = MissingSound::default();
            missing.look(ours(10_000, 20_000), None);
            missing.look(broken, None);
            missing.new_stream();
            missing.look(ours(24_000 + away, 24_100 + away), None);
            assert_eq!(missing.take(), [Hole { from_ns: ms(20_000), to_ns: ms(to), in_pieces: true }], "{away}");
        }
    }

    #[test]
    fn a_recording_keeps_its_own_holes_and_of_very_many_the_longest() {
        let hole = |from_ms: u64, ms: u64| Missing { from_ms, to_ms: from_ms + ms };
        keep("missing-a", hole(5_000, 1_000));
        keep("missing-b", hole(9_000, 8_000));
        (1..=MOST as u64).for_each(|n| keep("missing-a", hole(n * 10_000, 2_000)));
        assert_eq!((of("missing-a").len(), of("missing-a")[0], of("missing-b"), of("missing-c")), (MOST, hole(10_000, 2_000), vec![hole(9_000, 8_000)], Vec::new()));
    }

    #[test]
    fn a_hole_is_a_bookmark_with_its_length_and_never_takes_the_place_of_one_of_the_person() {
        let mark = |at_ms: u64| MarkerDto { at_ms, tag: Some("Budget".into()), note: None };
        let holes = [Missing { from_ms: 5_000, to_ms: 13_400 }, Missing { from_ms: 90_000, to_ms: 91_499 }];
        let all = bookmarked(vec![mark(1_000), mark(20_000)], &holes, "en");
        let (eight, one) = ("The computer’s sound was missing for 8 seconds", "The computer’s sound was missing for 1 second");
        assert_eq!(all.iter().map(|m| (m.at_ms, m.note.as_deref())).collect::<Vec<_>>(), [(1_000, None), (5_000, Some(eight)), (20_000, None), (90_000, Some(one))]);
        assert_eq!(all[1].tag.as_deref(), Some("Sound missing"));
        assert_eq!(bookmarked(vec![mark(1_000)], &[], "en"), [mark(1_000)]);
        let many: Vec<_> = (0..MAX_MARKERS as u64 - 1).map(mark).collect();
        let all = bookmarked(many.clone(), &holes, "en");
        assert_eq!((all.len(), all.iter().filter(|m| m.note.is_none()).count()), (MAX_MARKERS, many.len()));
    }

    #[test]
    fn a_bookmark_says_what_the_call_window_says_in_its_three_languages() {
        let words: serde_json::Value = serde_json::from_str(include_str!("../../../../tokens/words/call.json")).unwrap();
        for (language, texts) in SAID {
            assert_eq!(["missing.mark", "missing.soundOne", "missing.sound"].map(|key| words["words"][key][language].as_str().unwrap()), texts, "{language}");
            assert!(texts[0].chars().count() <= MAX_TAG_CHARS && texts[2].chars().count() + 8 <= MAX_NOTE_CHARS);
            let hole = Missing { from_ms: 0, to_ms: 12_000 };
            let said = bookmarked(Vec::new(), &[hole], language)[0].note.clone().unwrap();
            assert!(said.contains("12") && !said.contains('{'), "{said}");
        }
        let hole = [Missing { from_ms: 0, to_ms: 2_000 }];
        assert_eq!(bookmarked(Vec::new(), &hole, "fr"), bookmarked(Vec::new(), &hole, "en"));
    }

    #[test]
    fn two_holes_one_after_the_other_are_two() {
        let tap = |ms: u64, _| if (20_000..22_000).contains(&ms) || (24_000..27_000).contains(&ms) { MEASURED } else { Whole };
        let came = Mac { ours: &tap, stops: &[20_000, 24_000], mends: false, ..HEALTHY }.records(40);
        assert_eq!(came.holes.len(), 2, "{came:?}");
        assert!(came.holes[0].1.abs_diff(22_000) < 60 && came.holes[1].0.abs_diff(24_000) < 60, "{came:?}");
    }

    #[test]
    fn without_an_answer_only_pieces_are_known() {
        let broken = |tap| Mac { ours: Box::leak(Box::new(move |ms: u64, _| if ms >= 20_000 { tap } else { Whole })), stops: &[20_000], answers: None, ..HEALTHY }.records(40);
        assert_eq!(broken(Zeros).holes, [], "nobody can say that somebody spoke");
        one_hole(&broken(MEASURED), 20_000, 40_000, 60);
    }

    #[test]
    fn a_hole_every_fifteen_seconds_has_one_mark_each_time() {
        let tap = |ms: u64, stream: usize| if ms >= 15_000 && ms % 15_000 < 10_000 && stream < (ms / 15_000) as usize { Zeros } else { Whole };
        let stops: Vec<u64> = (1..80).map(|n| n * 15_000).collect();
        let came = Mac { speaks: &talks, ours: &tap, stops: &stops, answers: Some(500), ..HEALTHY }.records(1_200);
        assert_eq!((came.holes.len(), came.opened), (79, 79));
        assert!(came.holes.iter().all(|(from, to, _)| from % 15_000 < 100 && to - from < 2_500), "{:?}", &came.holes[..5]);
    }
}
