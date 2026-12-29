//! When a Mac's sound has to be opened anew because the system's sound stood still for a moment.
//!
//! Measured on macOS 26.7 on 27 December 2026 (scripts/madad-real-window/tap-mac.swift): once the system's sound service
//! had stood still, the tap in a running device gave nothing but zeros, or a piece of each block, from then on: 34 of 36
//! times. The microphone in the same device went on whole. Starting the same device again healed none of them, a new
//! tap and device all of them. The shortest jump that broke one was 25 ms. On macOS 15 (36 stops) and on macOS 27 (5 in a real
//! recording) none broke anything, so nothing is done there.
//!
//! The sign is the device's own count of frames: it jumps over a stop. After such a jump, and in a new stream, where a stop is
//! nowhere to be seen, the other side is watched. Zeros may also be a person who says nothing, and a short click is a piece of a
//! block too. But a broken tap leaves the same part of many blocks in a row empty. Hardly a sound does that: a tone that is
//! switched on and off in step with the blocks (about 47, 94 or 188 times a second), and others for a few tenths of a second. So a
//! side in pieces is watched without a jump as well. A block of it comes whole now and then, so it is in pieces until it was whole
//! for a while.
//!
//! A listener opens beside the recording: a second tap in a device of its own, without a microphone, whose sound nobody keeps.
//! Only when it hears what the recording does not, the stream closes and opens anew, as it does when a device changes
//! (`devices::Supervisor::mend`). A listener that does not answer says nothing: then the recording is never touched.
//!
//! A shorter jump is looked at too, and has its line. In three recordings of three hours (real-60 to real-62, 28 and 29 December
//! 2026) six breaks had no stop. One began at a jump of 21 ms that the app had counted, and at one there was none in the app, only one
//! of 15 ms in the recorder beside it, which broke in the same moment. Of the others the app's count is not known. Most short jumps
//! break nothing (14 of 15 in real-62), so each may ask for a listener only when the side is silent after it.
//!
//! So the sound itself is a sign as well, without any jump: too much of it is torn ([`TORN_OVER`]), or only scraps of it come
//! ([`SCRAPS_FOR_MS`]). A listener that finds the side whole goes, and the next one takes its time ([`FOR_NOTHING`]).
//!
//! In the test nearly all breaks that nobody mended ended within a minute, at the moment in which its player begins anew. A call has no
//! such moment. The next stop, which would have been answered, came 4 to 37 minutes later in five of the six.
//!
//! A side that turns to nothing but zeros without any jump looks like a person who stopped speaking, and a listener at each pause
//! would be hundreds of them in a long call. So only a long one asks, in a stream that heard the other side ([`ZEROS_MS`]): one
//! listener from a store of their own, which stays while nothing else comes, and a fresh one in its place now and then. Three
//! hours on macOS 26.7.3 (real-69, 29 December 2026) lost 502 s of the other side like that, from 7 s after a stop that had broken
//! nothing, and 224 s with no jump at all in the seven minutes before.
//!
//! Not seen: such a side in blocks that are long, or of another length than the listener's ([`LONGEST_BLOCK_MS`]).

use std::collections::VecDeque;
use std::sync::atomic::{AtomicU64, Ordering};
use std::time::{Duration, Instant};

use super::health::{DIGITAL_SILENCE, HEARD_LEVEL, rms};

/// A jump this long or longer counts as a stop, when it is more than the one block that a busy computer misses. Two blocks of 512
/// frames at 48 kHz are 21 ms: four of four such jumps broke nothing.
const STOP_MS: u64 = 23;
/// From here on a jump is looked at, although it is no stop. The count of a healthy device goes on without any.
const SMALL_MS: u64 = 3;
/// One computer that struggles stops several times: the watching begins when the last stop is this old.
const SETTLED_AFTER: Duration = Duration::from_millis(100);
/// So much clear sound tells that the recording hears the other side now, and so much in all that it is whole. A side in pieces
/// is whole only after so much of it since its last row in pieces: a seventh of the blocks of a broken tap were whole (real-46).
/// Rows shorter than the first of them do not count: for 36 s a broken tap gave one block of 24, nearly whole (real-61, 143.1 min).
pub(super) const HEARD_MS: u64 = 30;
pub(super) const WHOLE_MS: u64 = 300;
/// So many loud blocks in a row, and so much of them, all with the same part empty, at least a third of each: that is how the sound
/// comes out of a broken tap. Measured on macOS 26.7.3 (real-46): 20 stretches of up to 15 s, and in each of them one part of 178 to
/// 434 frames of 512 stayed empty all the time. A buzzer can look like it for a moment, but its gap wanders from block to block.
const PIECES: u64 = 4;
const PIECES_MS: u64 = 80;
/// So many blocks between two rows may have sound in the part that is empty in the rows: the edges of a whole moment.
const ELSEWHERE: u64 = 2;
/// The other side pauses for so long inside one stretch.
pub(super) const PAUSE_NS: u64 = 2_000_000_000;
/// So much sound without it, and the listener is asked.
const WATCHED_MS: u64 = 200;
/// So much clear sound in one piece in the listener (a shorter one may lie across the recording's blocks and look broken there),
/// and still none in the recording so long after it: the two devices are not in step.
pub(super) const LASTS_MS: u64 = 100;
pub(super) const SURE_FOR: Duration = Duration::from_millis(400);
/// Beside a recording in pieces, which has some clear sound too, the listener has to have so much more of it. Two healthy taps are
/// up to 250 ms out of step, and that is all that one of them can ever be ahead.
pub(super) const AHEAD_MS: u64 = 280;
/// The same for a stream that opened in the usual way, until it is heard once: its device begins with the first sound and may
/// need a while for it, a headset above all.
const SURE_OF_A_NEW_ONE: Duration = Duration::from_secs(2);
/// A jump before a listener answers, or so soon after that, may come from its opening (1 of 80 new devices had one).
const OWN_BEGINNING: Duration = Duration::from_secs(1);
/// A word of [`LASTS_MS`] fills a whole block of the recording for sure when the block is half as long. With longer ones the word
/// may lie across two of them, and a healthy side would look broken. The usual block is 11 ms; 512 frames of an old headset in a call
/// are 64. So the signs in the sound are not looked for there, and only a stop and a new stream are answered ([`Counted::plainly`]).
pub(super) const LONGEST_BLOCK_MS: u64 = LASTS_MS / 2;
/// Beside a recording whose blocks are so many times as long as its own (85 ms and 11), the listener has to hear so much in words of a
/// tenth of a second or more. Without it 25 of 1,056 healthy calls were opened anew, with 400 ms 2, with 700 and more none. With 1,200
/// 4 of 528 broken ones were never healed.
const MANY_TIMES: u64 = 7;
const MANY_WORDS_MS: u64 = 800;
/// A Mac whose sound stops every second writes no more lines than this about its stops.
const STOPS_SAID: u64 = 100;
/// A side that came in pieces may do so again soon, or turn to nothing at all: a good listener stays until there was so much clear
/// sound of theirs after the last ones. It is no time by the clock, because a quiet proves nothing.
const STAYS_MS: u64 = 30_000;
/// The recording has had nothing clear for so long: a bad listener makes room for another one.
const QUIET: Duration = Duration::from_secs(1);
/// A listener is bad when its last block is so much older than the recording's, or when it heard nothing while the recording had so
/// much sound, in pieces or not. When both hear nothing, nobody can know.
const DEAD_NS: u64 = 1_000_000_000;
const DEAF_MS: u64 = 500;
/// Listeners that no stop and no new stream asked for: so many are in store, and one more comes in each such time. Else a system whose
/// taps are all in pieces again and again would get thousands of them. An opening fills the store: openings have their own top.
const IN_STORE: u32 = 4;
const ONE_MORE: Duration = Duration::from_secs(30);
/// The other side comes torn when so many hundredths of its sound are in blocks with a gap, or in rows too short to be heard that end in zeros. On macOS
/// 26.7.3 a tap gave four of ten blocks torn and the others whole for 45 s (real-62, 60.2 min): six tenths of the sound. A healthy word
/// that is cut out of nothing but zeros has a torn block at each end, which counts for more the longer the blocks are: so the limit is
/// this for so many seconds of their sound, and [`TORN_A_MS`] for each millisecond of a block, but never more than [`TORN_AT_MOST`].
/// Eleven voices, also with their silences cut out, had 35 hundredths at most in one second and 17 in three, with blocks of 11 ms. And
/// some of the last second has to come in two blocks or more without a gap: clicks do not. A torn side only asks a listener, from the store, and nothing opens
/// before that one proves it.
const TORN_OVER: [(usize, u64); 2] = [(1, 20), (3, 5)];
const TORN_A_MS: u64 = 2;
const TORN_AT_MOST: u64 = 40;
const WHOLE_OF_IT: u64 = 10;
const TORN_OF_MS: u64 = 1_000;
/// The same when next to nothing comes: for so long no sound of [`HEARD_MS`] in one piece, but shorter ones at moments that are so far
/// apart, and around them nothing but zeros for more than three quarters of the time (real-61, 143.1 min; real-62, 0.1 min, without any
/// jump of ours). One alone is the last sound of somebody who was cut off.
const SCRAPS_FOR_MS: u64 = 2_000;
const SCRAPS_APART_MS: u64 = 300;
/// The end of the last word is no scrap, and neither is the beginning of the next one: it goes on.
const WORDS_EDGE_MS: u64 = 200;
/// The listener of a torn side goes when it had so much of their sound and the recording was not behind, or after [`STAYS_MS`] of the
/// recording's own, whole or torn: they may listen to our user for minutes, and a quiet proves nothing here either. Or when
/// the side has healed: it had [`WHOLE_MS`] without any gap, or enough in rows of a tenth of a second. That is as much where only scraps
/// came, and more where a side with gaps has such a row now and then.
const NOT_TORN_MS: u64 = 3_000;
const WHOLE_AGAIN_MS: u64 = 1_000;
/// The stream heard the other side, and now its blocks are nothing but zeros for so much of its own sound, without any jump: a tap
/// that broke in silence, or a person who says nothing. One listener tells which, from a store of their own that is as large as
/// the one of the signs ([`IN_STORE`], [`ONE_MORE`]). It stays while nothing else comes, as the one after a stop does, and only what
/// it hears and the recording does not opens the stream anew, as ever. A listener may go deaf in silence too (the second tap of
/// real-69 did, twice in three hours), so a fresh one takes its place after each time of [`FOR_NOTHING`]. After [`WHOLE_MS`] of them
/// in the recording all of it begins anew. 15 s and the listener's time make a hole of 16 s where 502 s were lost, and a pause in
/// which our user speaks for a quarter of a minute asks nobody.
const ZEROS_MS: u64 = 15_000;
/// So long after one that came for nothing the next one may come for the same sign, and from the third one on: some sounds always look
/// torn.
const FOR_NOTHING: [Duration; 3] = [Duration::from_secs(30), Duration::from_secs(120), Duration::from_secs(480)];
/// How long after an opening the next one may come: after a new stop, when one did not help, and from then on. Each costs the
/// microphone a moment. The same for one bad listener after the other, and from the second time on when it brings nothing.
const APART: [Duration; 3] = [Duration::from_secs(3), Duration::from_secs(10), Duration::from_secs(30)];
/// A side may also break again and again without a stop, each time soon after it was opened. Openings that follow one another within
/// this time are one row, also when the side was whole in between, and in a row they come ever more seldom.
const ONE_ROW: Duration = Duration::from_secs(60);
/// So many openings an hour without a new stop, each about a tenth of a second of the microphone. Then the holes are only told.
/// Three hours of a real recording had 16, and each of them had a stop before it (real-37). Not fewer: to lose the other side for
/// half an hour is far worse than twelve seconds of the microphone.
const AN_HOUR: usize = 120;

/// Whether a stop breaks a tap on this macOS: only on 26. There was never a macOS 16: 26 calls itself that before programs
/// built with an older kit of Apple's.
pub fn breaks_taps(major: u32) -> bool {
    matches!(major, 16 | 26)
}

/// What one stream went through and brought. Only its sound block writes here: no lock, no wait.
#[derive(Debug)]
pub struct Counts {
    rate: u32,
    /// Where the device's count of frames should go on, as the bits of an `f64`; not a number while it is not known.
    next: AtomicU64,
    stops: AtomicU64,
    stop_ms: AtomicU64,
    /// The jumps that are too short for a stop, how long the last one was, and when it began.
    small: AtomicU64,
    small_ms: AtomicU64,
    small_ns: AtomicU64,
    frames: AtomicU64,
    /// The frames of the last block.
    block: AtomicU64,
    clear: AtomicU64,
    /// The clear blocks in a row up to now, and those of all rows that were long enough.
    row: AtomicU64,
    lasting: AtomicU64,
    /// Those of rows that were shorter than [`HEARD_MS`].
    short: AtomicU64,
    /// And of these the ones that no zeros ended: a voice that is hardly loud enough.
    faded: AtomicU64,
    /// The frames of the blocks that are nothing but zeros.
    nothing: AtomicU64,
    /// All clear blocks but the first of each row, and all since the last row in pieces.
    sure: AtomicU64,
    since_pieces: AtomicU64,
    in_pieces: AtomicU64,
    first_ns: AtomicU64,
    last_ns: AtomicU64,
    /// When the last stop began.
    stop_ns: AtomicU64,
    /// From when to when the last row of clear blocks went.
    clear_from_ns: AtomicU64,
    clear_to_ns: AtomicU64,
    /// The loud blocks in a row up to now that have the same part empty: how many, since when, and that part of the block.
    pieces: AtomicU64,
    pieces_from_ns: AtomicU64,
    empty_from: AtomicU64,
    empty_to: AtomicU64,
    /// The last stretch of such rows, with the pauses and the whole moments between them: from when to when, and the part that is
    /// empty in the loud blocks of it that are not whole. [`WHOLE_MS`] of clear sound ends it, and so do more than [`ELSEWHERE`]
    /// blocks that have sound there.
    broken_from_ns: AtomicU64,
    broken_to_ns: AtomicU64,
    held_from: AtomicU64,
    held_to: AtomicU64,
    /// The blocks in pieces that have sound in that part, since the last row.
    elsewhere: AtomicU64,
}

/// [`Counts`] at one moment.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub struct Counted {
    pub stops: u64,
    /// How long the last stop was.
    pub stop_ms: u64,
    /// The jumps that are too short for a stop, and how long the last one was.
    pub small: u64,
    pub small_ms: u64,
    /// How much sound the stream brought, silent or not.
    pub brought_ms: u64,
    /// How long its last block was.
    pub block_ms: u64,
    /// The other side's blocks that are loud enough to be somebody, without and with a silent stretch inside.
    pub clear_ms: u64,
    pub in_pieces_ms: u64,
    /// The clear ones that came in one piece of a tenth of a second or more, and those that came in pieces shorter than [`HEARD_MS`].
    pub lasting_ms: u64,
    pub short_ms: u64,
    /// The short ones that ended because the voice was too soft, and not in zeros.
    pub faded_ms: u64,
    /// The blocks that were nothing but zeros.
    pub nothing_ms: u64,
    /// The clear ones without the first of each row: so much every healthy tap has of the same sound, wherever its blocks begin.
    pub sure_ms: u64,
    /// The clear ones since the last row in pieces, or since the beginning.
    pub since_pieces_ms: u64,
    /// When the first and the last block came, by the system's clock; 0 before the first one.
    pub first_ns: u64,
    pub last_ns: u64,
    /// When the last stop began, by the same clock, and the last jump that was none.
    pub stop_ns: u64,
    pub small_ns: u64,
    /// The last row of clear blocks, from its beginning to its end so far.
    pub clear_from_ns: u64,
    pub clear_to_ns: u64,
    /// The last stretch in which the same part of every loud block was empty ([`PIECES`]), the same way. 0: there was none.
    pub broken_from_ns: u64,
    pub broken_to_ns: u64,
}

impl Counted {
    /// It came in pieces, and was not whole for long enough since.
    pub fn is_in_pieces(&self) -> bool {
        self.broken_to_ns > 0 && self.since_pieces_ms < WHOLE_MS
    }

    /// All jumps, also those that are too short for a stop: a listener with one of them may be broken itself.
    pub fn jumps(&self) -> u64 {
        self.stops + self.small
    }

    /// How much of its clear sound tells that somebody is heard.
    pub fn heard_ms(&self) -> u64 {
        self.clear_ms.saturating_sub(self.short_ms)
    }

    /// All that it had of the other side, whole or not.
    pub fn sound_ms(&self) -> u64 {
        self.clear_ms + self.in_pieces_ms
    }

    /// How much of its sound is in blocks with a gap, or in rows too short to be heard that ended in zeros.
    pub fn torn_ms(&self) -> u64 {
        self.in_pieces_ms + self.short_ms.saturating_sub(self.faded_ms)
    }

    /// The blocks that were not nothing but zeros, whatever was in them.
    fn not_zeros_ms(&self) -> u64 {
        self.brought_ms.saturating_sub(self.nothing_ms)
    }

    /// Whether the blocks of the two are not of the same length. Short ones have more of each word than long ones, also of a healthy side:
    /// of 1,056 healthy calls in blocks of 32 ms beside a listener with blocks of 11 ms, 88 were opened anew.
    pub fn is_unlike(&self, theirs: &Counted) -> bool {
        let apart = self.block_ms.abs_diff(theirs.block_ms);
        apart > 1 && apart * 5 > self.block_ms.max(theirs.block_ms)
    }

    /// What is looked at where the signs in the sound say nothing: only whether clear sound comes after a stop.
    fn plainly(self) -> Counted {
        Counted { short_ms: 0, faded_ms: 0, broken_from_ns: 0, broken_to_ns: 0, ..self }
    }

    /// How much more of the other side the listener brought than this recording, since what both had counted at one moment. What
    /// the recording has not brought yet, silent or not, is not missing in it.
    pub fn behind_ms(&self, then: &Counted, theirs: &Counted, theirs_then: &Counted) -> u64 {
        let more = |theirs: u64, theirs_then: u64, ours: u64, then: u64| theirs.saturating_sub(theirs_then).saturating_sub(ours.saturating_sub(then));
        let late = more(theirs.brought_ms, theirs_then.brought_ms, self.brought_ms, then.brought_ms);
        more(theirs.sure_ms, theirs_then.sure_ms, self.clear_ms, then.clear_ms).saturating_sub(late)
    }
}

impl Counts {
    pub fn new(rate: u32) -> Self {
        let zero = || AtomicU64::new(0);
        Self {
            rate: rate.max(1),
            next: AtomicU64::new(f64::NAN.to_bits()),
            stops: zero(),
            stop_ms: zero(),
            small: zero(),
            small_ms: zero(),
            small_ns: zero(),
            frames: zero(),
            block: zero(),
            clear: zero(),
            row: zero(),
            lasting: zero(),
            short: zero(),
            faded: zero(),
            nothing: zero(),
            sure: zero(),
            since_pieces: zero(),
            in_pieces: zero(),
            first_ns: zero(),
            last_ns: zero(),
            stop_ns: zero(),
            clear_from_ns: zero(),
            clear_to_ns: zero(),
            pieces: zero(),
            pieces_from_ns: zero(),
            empty_from: zero(),
            empty_to: zero(),
            broken_from_ns: zero(),
            broken_to_ns: zero(),
            held_from: zero(),
            held_to: zero(),
            elsewhere: zero(),
        }
    }

    /// One block: the number of its first frame (`mSampleTime`, `None` when the system gave none), its moment, how many frames it
    /// has, and the other side.
    pub fn block(&self, sample: Option<f64>, ts_ns: u64, frames: usize, other: &[f32]) {
        let expected = f64::from_bits(self.next.load(Ordering::Relaxed));
        let sample = sample.filter(|_| frames > 0).unwrap_or(f64::NAN);
        self.next.store((sample + frames as f64).to_bits(), Ordering::Relaxed);
        // Not a number on either side gives 0 here.
        let jump = (sample - expected).abs();
        let ms = (jump * 1000.0 / f64::from(self.rate)) as u64;
        if ms >= STOP_MS && jump > frames as f64 {
            self.stop_ms.store(ms, Ordering::Relaxed);
            self.stop_ns.store(ts_ns.saturating_sub(ms * 1_000_000), Ordering::Relaxed);
            // Who sees the new count sees the new length too.
            self.stops.fetch_add(1, Ordering::Release);
        } else if ms >= SMALL_MS {
            self.small_ms.store(ms, Ordering::Relaxed);
            self.small_ns.store(ts_ns.saturating_sub(ms * 1_000_000), Ordering::Relaxed);
            self.small.fetch_add(1, Ordering::Release);
        }
        let (mut silent, mut stretch, mut stretch_to) = (0, 0, 0);
        for (n, sample) in other.iter().enumerate() {
            silent = if sample.abs() > DIGITAL_SILENCE { 0 } else { silent + 1 };
            if silent > stretch {
                (stretch, stretch_to) = (silent, n + 1);
            }
        }
        if silent == other.len() {
            self.nothing.fetch_add(other.len() as u64, Ordering::Relaxed);
        }
        let is_loud = rms(other) >= HEARD_LEVEL;
        // A millisecond of nothing but zeros: a wave has one zero at a time.
        let is_clear = is_loud && stretch < self.rate as usize / 1000;
        if is_loud {
            let count = if is_clear { &self.clear } else { &self.in_pieces };
            count.fetch_add(other.len() as u64, Ordering::Relaxed);
        }
        let (before, lasts) = (self.row.load(Ordering::Relaxed), LASTS_MS * u64::from(self.rate) / 1000);
        let row = if is_clear { before + other.len() as u64 } else { 0 };
        let to_ns = ts_ns + other.len() as u64 * 1_000_000_000 / u64::from(self.rate);
        if is_clear {
            if before == 0 {
                self.clear_from_ns.store(ts_ns, Ordering::Relaxed);
            }
            self.clear_to_ns.store(to_ns, Ordering::Relaxed);
            if before > 0 {
                self.sure.fetch_add(other.len() as u64, Ordering::Relaxed);
            }
            let whole = self.since_pieces.load(Ordering::Relaxed) + other.len() as u64;
            self.since_pieces.store(whole, Ordering::Relaxed);
            if whole * 1000 >= WHOLE_MS * u64::from(self.rate) {
                self.held_to.store(0, Ordering::Relaxed);
            }
        }
        self.piece((is_loud && !is_clear).then_some((stretch_to - stretch, stretch_to)), other.len(), ts_ns, to_ns);
        self.row.store(row, Ordering::Relaxed);
        if row >= lasts {
            self.lasting.fetch_add(if before >= lasts { other.len() as u64 } else { row }, Ordering::Relaxed);
        }
        if row == 0 && before * 1000 < HEARD_MS * u64::from(self.rate) {
            self.short.fetch_add(before, Ordering::Relaxed);
            if stretch < self.rate as usize / 1000 {
                self.faded.fetch_add(before, Ordering::Relaxed);
            }
        }
        self.frames.fetch_add(frames as u64, Ordering::Relaxed);
        self.block.store(frames as u64, Ordering::Relaxed);
        let _ = self.first_ns.compare_exchange(0, ts_ns, Ordering::Relaxed, Ordering::Relaxed);
        self.last_ns.store(ts_ns, Ordering::Relaxed);
    }

    /// One more block, and the part of it that is empty when it is loud and has such a part.
    fn piece(&self, empty: Option<(usize, usize)>, frames: usize, ts_ns: u64, to_ns: u64) {
        let Some((from, to)) = empty.map(|(from, to)| (from as u64, to as u64)) else {
            return self.pieces.store(0, Ordering::Relaxed);
        };
        // The part that both have empty, if it is large enough.
        let shared = |a: (u64, u64), b: (u64, u64)| Some((a.0.max(b.0), a.1.min(b.1))).filter(|(from, to)| to.saturating_sub(*from) * 3 >= frames as u64);
        let of = |from: &AtomicU64, to: &AtomicU64| (from.load(Ordering::Relaxed), to.load(Ordering::Relaxed));
        let keep = |(from, to): (u64, u64), in_from: &AtomicU64, in_to: &AtomicU64| (in_from.store(from, Ordering::Relaxed), in_to.store(to, Ordering::Relaxed));
        let held = of(&self.held_from, &self.held_to);
        let here = shared(held, (from, to));
        let elsewhere = self.elsewhere.load(Ordering::Relaxed) + u64::from(here.is_none());
        self.elsewhere.store(elsewhere, Ordering::Relaxed);
        let held = if elsewhere > ELSEWHERE { (0, 0) } else { here.unwrap_or(held) };
        keep(held, &self.held_from, &self.held_to);
        let before = self.pieces.load(Ordering::Relaxed);
        let goes_on = shared(of(&self.empty_from, &self.empty_to), (from, to)).filter(|_| before > 0);
        let (row, empty) = goes_on.map_or((1, (from, to)), |empty| (before + 1, empty));
        self.pieces.store(row, Ordering::Relaxed);
        keep(empty, &self.empty_from, &self.empty_to);
        if row == 1 {
            self.pieces_from_ns.store(ts_ns, Ordering::Relaxed);
        }
        if row >= PIECES && row * frames as u64 * 1000 >= PIECES_MS * u64::from(self.rate) {
            let began = self.pieces_from_ns.load(Ordering::Relaxed);
            let held = shared(held, empty).filter(|_| began.saturating_sub(self.broken_to_ns.load(Ordering::Relaxed)) <= PAUSE_NS);
            if held.is_none() {
                self.broken_from_ns.store(began, Ordering::Relaxed);
            }
            self.elsewhere.store(0, Ordering::Relaxed);
            keep(held.unwrap_or(empty), &self.held_from, &self.held_to);
            self.since_pieces.store(0, Ordering::Relaxed);
            // Who sees the new end sees where it began too.
            self.broken_to_ns.store(to_ns, Ordering::Release);
        }
    }

    pub fn so_far(&self) -> Counted {
        let of = |count: &AtomicU64| count.load(Ordering::Relaxed);
        let ms = |frames: &AtomicU64| of(frames) * 1000 / u64::from(self.rate);
        let (stops, small, broken_to_ns) = (self.stops.load(Ordering::Acquire), self.small.load(Ordering::Acquire), self.broken_to_ns.load(Ordering::Acquire));
        Counted {
            stops,
            stop_ms: of(&self.stop_ms),
            small,
            small_ms: of(&self.small_ms),
            brought_ms: ms(&self.frames),
            block_ms: ms(&self.block),
            clear_ms: ms(&self.clear),
            in_pieces_ms: ms(&self.in_pieces),
            lasting_ms: ms(&self.lasting),
            short_ms: ms(&self.short),
            faded_ms: ms(&self.faded),
            nothing_ms: ms(&self.nothing),
            sure_ms: ms(&self.sure),
            since_pieces_ms: ms(&self.since_pieces),
            first_ns: of(&self.first_ns),
            last_ns: of(&self.last_ns),
            stop_ns: of(&self.stop_ns),
            small_ns: of(&self.small_ns),
            clear_from_ns: of(&self.clear_from_ns),
            clear_to_ns: of(&self.clear_to_ns),
            broken_from_ns: of(&self.broken_from_ns),
            broken_to_ns,
        }
    }
}

/// The listener hears the other side and the recording does not: how it came there.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Broken {
    pub in_pieces: bool,
}

#[derive(Clone, Copy, Debug, Default)]
#[expect(clippy::large_enum_variant, reason = "there is one for each recording, and the sound block never touches it")]
enum State {
    /// Nothing stood still, or the other side was heard whole since.
    #[default]
    Whole,
    /// The recording's own sound from `begins` on. After a stop and in a new stream there is always a listener for it, else only one
    /// that is in store.
    Watching { begins: Instant, from: Option<Counted>, always: bool },
    Listening(Listening),
}

/// The recording and the listener, compared.
#[derive(Clone, Copy, Debug)]
struct Listening {
    /// When this listener was asked for, and when it answered.
    opened: Instant,
    answered: Option<Instant>,
    /// The recording has brought nothing clear from here on.
    silent_from: Instant,
    /// What both had counted when the comparing began; the listener's once it hears.
    ours: Counted,
    theirs: Option<Counted>,
    /// Since when it hears what the recording does not, and how much the recording had brought by then.
    heard_at: Option<(Instant, u64)>,
    /// How much sound, whole or in pieces, the recording and the listener had brought when the listener last brought some, and its
    /// jumps by then.
    sound: Option<(u64, u64, u64)>,
    /// It stood still or came in pieces since it was asked for, brings no more blocks, or hears nothing: it may be broken itself.
    doubtful: bool,
    /// The recording's sound was torn ([`TORN_OVER`]), so its whole moments say nothing.
    torn: Option<Torn>,
    /// It came because nothing but zeros came ([`ZEROS_MS`]), or took the place of one that did.
    for_zeros: bool,
}

/// Why the recording's sound is taken for torn: since when this is looked at, and how much of it was in rows of a tenth of a second by
/// then. And how much was torn at the last gap that was seen, and how much had come clear by then.
#[derive(Clone, Copy, Debug)]
struct Torn {
    sign: Sign,
    since_ms: u64,
    lasting_ms: u64,
    torn_ms: u64,
    clear_ms: u64,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
enum Sign {
    /// Too much of it has gaps ([`TORN_OVER`]).
    Gaps,
    /// Next to nothing of it comes ([`SCRAPS_FOR_MS`]).
    Scraps,
}

impl Listening {
    /// What the listener itself is worth. This is looked at every time, also while the recording is heard: it has to be good when the
    /// recording breaks.
    fn examine(&mut self, counted: &Counted, theirs: &Counted, now: Instant) {
        self.answered.get_or_insert(now);
        let sound = |counted: &Counted| counted.clear_ms + counted.in_pieces_ms;
        let is = (sound(counted), sound(theirs), theirs.jumps());
        let (ours_then, theirs_then, jumps) = *self.sound.get_or_insert(is);
        let is_deaf = is.1 == theirs_then;
        if !is_deaf {
            self.sound = Some(is);
        }
        self.doubtful |= theirs.jumps() != jumps
            || theirs.broken_to_ns > 0
            || counted.last_ns.saturating_sub(theirs.last_ns) >= DEAD_NS
            || is_deaf && is.0.saturating_sub(ours_then) >= DEAF_MS;
    }
}

/// Sounds of the other side that are too short to be heard.
#[derive(Clone, Copy, Debug)]
struct Scraps {
    /// What was counted when they were last heard.
    heard: Counted,
    /// How much was torn at the last look, and how much the stream had brought at the first scrap, and when there were enough.
    torn_ms: u64,
    first: Option<u64>,
    enough: Option<u64>,
}

/// Decides when the stream is opened anew.
#[derive(Debug, Default)]
pub struct Mending {
    /// The open stream's stops that were seen, and how long the last one was that no opening has answered.
    stops: u64,
    stop_ms: u64,
    /// The same of the jumps that were too short for a stop.
    small: u64,
    small_ms: u64,
    state: State,
    /// Which listener is wanted: each new one has the next number.
    listener: u64,
    /// Listeners that made room for another one since the last stop or opening, or since the side was whole.
    listeners: usize,
    /// When the store of listeners is full again ([`IN_STORE`]).
    full_at: Option<Instant>,
    opened_at: Option<Instant>,
    /// The open stream opened in the usual way and was not heard yet.
    is_new: bool,
    /// The open stream was heard whole once.
    was_heard: bool,
    /// The signs in the sound do not count now ([`Self::looks_plainly`]), and what was counted when the listener's blocks were of another
    /// length.
    is_plain: bool,
    unlike: Option<Counted>,
    /// The clear sound that was counted at the last stop, or none in a new stream, until the other side was heard whole.
    stood_at_ms: Option<u64>,
    /// How much of this stream was not nothing but zeros by its last stop.
    not_zeros_ms: u64,
    /// How much of the other side was heard since the last stop or opening, or since it came in pieces.
    heard_ms: u64,
    /// The end of the open stream's last row in pieces that was seen ([`Counted::broken_to_ns`]).
    broken_to_ns: u64,
    /// The scraps since they were last heard, and what was counted when each of the last seconds of their sound began.
    scraps: Option<Scraps>,
    torn_from: VecDeque<Counted>,
    /// How many listeners in a row came for a side that was whole, for each [`Sign`], and when the last one went.
    for_nothing: [Option<(usize, Instant)>; 2],
    /// What the stream had counted when it last brought something else than zeros. And the listeners that were asked in a row because
    /// nothing else came ([`ZEROS_MS`]): how many, when the last one, and how much of the other side the stream had heard at the first.
    /// They come from a store of their own, and this is when it is full again.
    sounded: Option<Counted>,
    for_zeros: Option<(usize, Instant, u64)>,
    zeros_full_at: Option<Instant>,
    /// Openings that did not help, since the last stop that begins anew.
    in_vain: usize,
    /// The last [`AN_HOUR`] openings that had no new stop before them.
    by_itself: VecDeque<Instant>,
    /// The other side was not heard whole since the last opening, and a stop came in between already.
    unheard: bool,
    stopped_again: bool,
    /// For the log, until the new stream brings its first block: why it opened, and the old one's last block.
    why: Option<(String, u64)>,
    /// A stop that is not said yet, and how many were.
    stood: Option<String>,
    said: u64,
    /// And how far the two devices were out of step, when both heard the other side.
    step: Option<String>,
}

impl Mending {
    /// The number of the listener that has to be open now; none: there must be none.
    pub fn listener(&self) -> Option<u64> {
        matches!(self.state, State::Listening(_)).then_some(self.listener)
    }

    /// One look at the open stream and at what the listener counted (none: it does not answer), about ten times a second. An
    /// answer: the stream has to be opened anew now.
    pub fn look(&mut self, counted: Counted, beside: Option<Counted>, now: Instant) -> Option<Broken> {
        if counted.stops != self.stops {
            self.stood_still(counted, now);
        }
        self.looks_plainly(&counted, beside, now);
        let counted = if self.is_plain { counted.plainly() } else { counted };
        // A jump and a row in pieces of that time are seen when the signs count again.
        if !self.is_plain {
            if counted.small != self.small {
                self.jumped(counted, now);
            }
            if counted.broken_to_ns != self.broken_to_ns {
                self.comes_in_pieces(counted, now);
            }
            if let Some(why) = self.is_torn(&counted).filter(|_| !counted.is_in_pieces()) {
                self.comes_torn(why, counted, beside, now);
            }
            if self.brings_zeros(&counted, now) {
                // What stands beside it in this look is the listener before, if there was one: nothing of that counts for the new one.
                return None;
            }
        }
        match self.state {
            State::Whole => {}
            State::Watching { .. } => self.watch(counted, now),
            State::Listening(mut listening) => {
                if let Some(theirs) = beside.filter(|theirs| theirs.first_ns > 0) {
                    listening.examine(&counted, &theirs, now);
                }
                return self.compare(listening, counted, beside, now);
            }
        }
        None
    }

    /// The signs in the sound count only in blocks that are short, and as long as the listener's. Else only a stop and a new stream are
    /// answered, and so it stays until the side is whole: lengths that change to and fro never compare one with the other.
    fn looks_plainly(&mut self, counted: &Counted, beside: Option<Counted>, now: Instant) {
        // A stream that has not brought a block yet has no length to compare.
        if let Some(theirs) = beside.filter(|theirs| theirs.first_ns > 0 && counted.first_ns > 0) {
            self.unlike = counted.is_unlike(&theirs).then_some(*counted);
        }
        // With another length of its own nobody knows, until the next listener answers.
        self.unlike = self.unlike.filter(|then| !counted.is_unlike(then));
        let is_plain = counted.block_ms > LONGEST_BLOCK_MS || self.unlike.is_some();
        let is_whole = matches!(self.state, State::Whole);
        if is_plain == self.is_plain || !is_plain && !is_whole {
            return;
        }
        (self.is_plain, self.scraps, self.torn_from) = (is_plain, None, VecDeque::new());
        if is_whole {
            return;
        }
        // Here all clear sound was heard, also what is too short for the signs.
        self.is_new &= counted.clear_ms < WHOLE_MS;
        self.state = match self.state {
            // Nothing but a sign asked for this one, or as much clear sound came since the stop as is asked for here. Beside nothing but zeros
            // there was no sign.
            _ if !self.brought_only_zeros(counted) && self.stood_at_ms.is_none_or(|then| counted.clear_ms.saturating_sub(then) >= WHOLE_MS) => State::Whole,
            // One that came for a torn side goes as well, and a stop since then is answered as every stop.
            State::Listening(listening) if listening.torn.is_none() => {
                let silent_from = if listening.theirs.is_some() { now } else { listening.silent_from };
                State::Listening(Listening { ours: counted.plainly(), theirs: None, silent_from, heard_at: None, ..listening })
            }
            _ => State::Watching { begins: now, from: None, always: true },
        };
    }

    /// Whether the recording brought nothing but zeros since the last stop or opening. The lengths are rounded, and no block that counts is as
    /// short as [`HEARD_MS`] where this is asked.
    fn brought_only_zeros(&self, counted: &Counted) -> bool {
        counted.not_zeros_ms().saturating_sub(self.not_zeros_ms) < HEARD_MS
    }

    /// Looked at only when the recording has just proved again that it lives. Beside a side that is whole there is only a listener that
    /// came for pieces, and only for a while. A bad one goes at once: the next pieces get a new one in the same moment.
    fn close(&mut self, listening: Listening, counted: Counted) {
        let is_over = listening.doubtful || counted.broken_to_ns == 0 || counted.since_pieces_ms >= STAYS_MS;
        if self.heard_ms >= WHOLE_MS && is_over {
            self.state = State::Whole;
        }
    }

    /// Whether one more listener is in store. It is taken then.
    fn has_one_more(&mut self, now: Instant) -> bool {
        let full_at = self.full_at.map_or(now, |at| at.max(now));
        let has = full_at.saturating_duration_since(now) <= ONE_MORE * (IN_STORE - 1);
        if has {
            self.full_at = Some(full_at + ONE_MORE);
        }
        has
    }

    /// The same for a listener that nothing but zeros ask for. Their store is as large and fills as slowly, and it is another one: a
    /// talk with a long pause in every turn would else leave no listener for a small jump, for pieces or for a torn side.
    fn has_one_more_for_zeros(&mut self, now: Instant) -> bool {
        let full_at = self.zeros_full_at.map_or(now, |at| at.max(now));
        let has = full_at.saturating_duration_since(now) <= ONE_MORE * (IN_STORE - 1);
        if has {
            self.zeros_full_at = Some(full_at + ONE_MORE);
        }
        has
    }

    fn stood_still(&mut self, counted: Counted, now: Instant) {
        (self.stops, self.stop_ms, self.not_zeros_ms) = (counted.stops, counted.stop_ms, counted.not_zeros_ms());
        if self.said < STOPS_SAID {
            self.said += 1;
            let left = if counted.block_ms > LONGEST_BLOCK_MS { format!("; in blocks of {} ms only a stop is answered", counted.block_ms) } else { String::new() };
            self.stood = Some(format!("the system's sound stood still for {} ms{left}", counted.stop_ms));
        }
        // A stop begins anew. But when the next one always comes before the other side is heard, openings only cost our user.
        if !(self.unheard && self.stopped_again) {
            self.in_vain = 0;
        }
        (self.stopped_again, self.heard_ms, self.listeners, self.stood_at_ms) = (self.unheard, 0, 0, Some(counted.clear_ms));
        match &mut self.state {
            // The same for the listener: it stays, and what was counted before the jump is forgotten.
            State::Listening(listening) if listening.answered.is_none_or(|at| now.saturating_duration_since(at) < OWN_BEGINNING) => {
                *listening = Listening { ours: counted, theirs: None, heard_at: None, doubtful: true, ..*listening };
            }
            state => {
                *state = State::Watching { begins: now + SETTLED_AFTER, from: None, always: true };
            }
        }
    }

    /// A jump that is too short for a stop. Most of them break nothing, so nothing that was learnt before is forgotten, and only a
    /// listener that is in store comes when the side is silent now.
    fn jumped(&mut self, counted: Counted, now: Instant) {
        (self.small, self.small_ms) = (counted.small, counted.small_ms);
        if self.stood.is_none() && self.said < STOPS_SAID {
            self.said += 1;
            self.stood = Some(format!("the system's sound stood still for {} ms, too short for a stop", counted.small_ms));
        }
        if matches!(self.state, State::Whole) {
            self.heard_ms = 0;
            self.state = State::Watching { begins: now + SETTLED_AFTER, from: None, always: false };
        }
    }

    /// The recording's own blocks say that its tap is broken, with or without a stop that was seen. Such a side is never whole.
    fn comes_in_pieces(&mut self, counted: Counted, now: Instant) {
        (self.broken_to_ns, self.heard_ms) = (counted.broken_to_ns, 0);
        let always = match self.state {
            State::Whole => false,
            State::Watching { begins, always, .. } if now >= begins => always,
            _ => return,
        };
        if always || self.has_one_more(now) {
            self.listen(counted, now.checked_sub(Duration::from_millis(PIECES_MS)).unwrap_or(now), now);
        } else if matches!(self.state, State::Whole) {
            self.state = State::Watching { begins: now, from: Some(counted), always };
        }
    }

    /// How it is torn, for the log. Looked at all the time, so that a sign is never made of the sound of an older moment.
    fn is_torn(&mut self, counted: &Counted) -> Option<(Sign, String)> {
        let scraps = self.scraps.get_or_insert(Scraps { heard: *counted, torn_ms: counted.torn_ms(), first: None, enough: None });
        let (now, brought) = (counted.brought_ms, counted.brought_ms.saturating_sub(scraps.heard.brought_ms));
        if counted.torn_ms() > scraps.torn_ms && brought > WORDS_EDGE_MS && now >= *scraps.first.get_or_insert(now) + SCRAPS_APART_MS {
            scraps.enough.get_or_insert(now);
        }
        scraps.torn_ms = counted.torn_ms();
        let mut why = None;
        if counted.heard_ms().saturating_sub(scraps.heard.heard_ms()) >= HEARD_MS {
            self.scraps = None;
        } else if brought >= SCRAPS_FOR_MS && scraps.enough.is_some_and(|at| now >= at + WORDS_EDGE_MS) {
            why = (counted.nothing_ms.saturating_sub(scraps.heard.nothing_ms) * 4 > brought * 3).then(|| (Sign::Scraps, format!("for {brought} ms only scraps of the other side came")));
            self.scraps = None;
        }
        let sound = |then: &Counted| counted.sound_ms().saturating_sub(then.sound_ms());
        let last = self.torn_from.back().copied();
        if last.is_some_and(|then| sound(&then) < TORN_OF_MS) {
            return why;
        }
        let comes_whole = last.is_some_and(|then| counted.sure_ms.saturating_sub(then.sure_ms) * 100 >= sound(&then) * WHOLE_OF_IT);
        // Blocks of less than a millisecond tell nothing about the ends of the words.
        let ends = if counted.block_ms == 0 { TORN_AT_MOST } else { TORN_A_MS * counted.block_ms };
        for (seconds, limit) in TORN_OVER {
            // Rows in pieces have their own rule, and the longer time would only find them again.
            let Some(then) = self.torn_from.iter().rev().nth(seconds - 1).filter(|then| seconds == 1 || then.broken_to_ns == counted.broken_to_ns) else { continue };
            let (sound, torn) = (sound(then), counted.torn_ms().saturating_sub(then.torn_ms()));
            if comes_whole && torn * 100 >= sound * (limit + ends).min(TORN_AT_MOST) {
                why = Some((Sign::Gaps, format!("{torn} of {sound} ms of the other side's sound came torn")));
            }
        }
        self.torn_from.push_back(*counted);
        self.torn_from.drain(..self.torn_from.len().saturating_sub(TORN_OVER[1].0));
        why
    }

    fn comes_torn(&mut self, (sign, why): (Sign, String), counted: Counted, beside: Option<Counted>, now: Instant) {
        let torn = Some(Torn { sign, since_ms: counted.sound_ms(), lasting_ms: counted.lasting_ms, torn_ms: counted.torn_ms(), clear_ms: counted.clear_ms });
        let always = match &mut self.state {
            State::Whole => false,
            State::Watching { begins, always, .. } if now >= *begins => *always,
            State::Watching { .. } => return,
            // One that came for pieces and stays a while proves this as well, from here on. After a stop the usual comparing goes on.
            State::Listening(listening) => {
                if counted.broken_to_ns > 0 && listening.torn.is_none() && !listening.doubtful && beside.is_some() {
                    *listening = Listening { ours: counted, theirs: beside, heard_at: None, torn, ..*listening };
                    self.heard_ms = 0;
                }
                return;
            }
        };
        if self.for_nothing[sign as usize].is_some_and(|(row, at)| now.saturating_duration_since(at) < FOR_NOTHING[row.min(FOR_NOTHING.len()) - 1]) {
            return;
        }
        if always || self.has_one_more(now) {
            self.heard_ms = 0;
            self.step = Some(format!("a listener is asked: {why}"));
            self.listen(counted, now, now);
            if let State::Listening(listening) = &mut self.state {
                listening.torn = torn;
            }
        }
    }

    /// Nothing but zeros for [`ZEROS_MS`] in a stream that heard the other side: one listener, and a fresh one in its place after a while.
    /// The lengths are rounded, as for [`Self::brought_only_zeros`]. Looked at all the time, so that the zeros are counted from their
    /// beginning. Whether a listener was asked.
    fn brings_zeros(&mut self, counted: &Counted, now: Instant) -> bool {
        let then = self.sounded.get_or_insert(*counted);
        if counted.not_zeros_ms().saturating_sub(then.not_zeros_ms()) >= HEARD_MS {
            *then = *counted;
        }
        let zeros_ms = counted.brought_ms.saturating_sub(then.brought_ms);
        // They were heard again: what was asked before is forgotten.
        self.for_zeros = self.for_zeros.filter(|(.., heard_ms)| counted.heard_ms().saturating_sub(*heard_ms) < WHOLE_MS);
        let waits = match self.state {
            State::Whole => true,
            // One that hears them now is left to prove it, and one that came for another sign stays as it is.
            State::Listening(listening) => listening.for_zeros && listening.heard_at.is_none() && listening.torn.is_none(),
            State::Watching { .. } => false,
        };
        let (row, heard_ms) = self.for_zeros.map_or((0, counted.heard_ms()), |(row, _, heard_ms)| (row, heard_ms));
        let is_due = self.for_zeros.is_none_or(|(row, at, _)| now.saturating_duration_since(at) >= FOR_NOTHING[row.min(FOR_NOTHING.len()) - 1]);
        if !waits || !is_due || zeros_ms < ZEROS_MS || counted.heard_ms() < WHOLE_MS || !self.has_one_more_for_zeros(now) {
            return false;
        }
        (self.for_zeros, self.heard_ms, self.was_heard) = (Some((row + 1, now, heard_ms)), 0, true);
        self.step = Some(format!("a listener is asked: nothing but zeros of the other side for {} s", zeros_ms / 1_000));
        self.listen(*counted, now.checked_sub(Duration::from_millis(zeros_ms)).unwrap_or(now), now);
        if let State::Listening(listening) = &mut self.state {
            listening.for_zeros = true;
        }
        true
    }

    fn watch(&mut self, counted: Counted, now: Instant) {
        let State::Watching { begins, from, always } = &mut self.state else { return };
        if now < *begins {
            return;
        }
        let (then, always) = (*from.get_or_insert(counted), *always);
        let watched = counted.brought_ms.saturating_sub(then.brought_ms) >= WATCHED_MS;
        let clear = counted.heard_ms().saturating_sub(then.heard_ms());
        if clear >= HEARD_MS {
            *from = Some(counted);
            self.is_heard(clear);
        } else if (watched || counted.in_pieces_ms.saturating_sub(then.in_pieces_ms) >= HEARD_MS) && (always || self.has_one_more(now)) {
            self.listen(counted, now.checked_sub(Duration::from_millis(WATCHED_MS)).unwrap_or(now), now);
        }
    }

    fn listen(&mut self, ours: Counted, silent_from: Instant, now: Instant) {
        // One that takes the place of a listener for zeros is one too.
        let for_zeros = matches!(self.state, State::Listening(Listening { for_zeros: true, .. }));
        self.listener += 1;
        self.state = State::Listening(Listening { opened: now, answered: None, silent_from, ours, theirs: None, heard_at: None, sound: None, doubtful: false, torn: None, for_zeros });
    }

    /// The recording brought so much clear sound since the last look at it. It is whole when that went on for a while.
    fn is_heard(&mut self, clear: u64) {
        self.heard_ms += clear;
        if self.heard_ms < WHOLE_MS {
            return;
        }
        // Whether a listener goes now is looked at on its own ([`Self::close`]).
        if !matches!(self.state, State::Listening(_)) {
            self.state = State::Whole;
        }
        (self.in_vain, self.listeners) = (0, 0);
        (self.unheard, self.stopped_again, self.is_new, self.stop_ms, self.small_ms, self.was_heard) = (false, false, false, 0, 0, true);
        self.stood_at_ms = None;
    }

    /// Whether the next opening has to wait.
    fn is_too_early(&self, now: Instant) -> bool {
        let (mut row, mut next) = (0_usize, now);
        // Each new stop is answered: it broke what was whole.
        if self.stop_ms == 0 {
            if self.by_itself.len() == AN_HOUR && now.saturating_duration_since(self.by_itself[0]) < Duration::from_secs(3_600) {
                return true;
            }
            for &at in self.by_itself.iter().rev() {
                if next.saturating_duration_since(at) >= ONE_ROW {
                    break;
                }
                (row, next) = (row + 1, at);
            }
        }
        // The first one of a row may have been bad luck.
        self.opened_at.is_some_and(|at| now.saturating_duration_since(at) < APART[self.in_vain.max(row.saturating_sub(1)).min(2)])
    }

    fn compare(&mut self, mut listening: Listening, counted: Counted, beside: Option<Counted>, now: Instant) -> Option<Broken> {
        let since = |at: Instant| now.saturating_duration_since(at);
        let hears = beside.filter(|theirs| theirs.first_ns > 0);
        if let Some(torn) = listening.torn.as_mut().filter(|torn| counted.torn_ms() > torn.torn_ms) {
            (torn.torn_ms, torn.clear_ms) = (counted.torn_ms(), counted.clear_ms);
        }
        let ours = counted.heard_ms().saturating_sub(listening.ours.heard_ms());
        // A side in pieces has whole moments as well, and they say nothing.
        let is_broken = counted.is_in_pieces() || listening.torn.is_some();
        if ours >= HEARD_MS && !is_broken {
            if let Some((theirs, then)) = hears.zip(listening.theirs).filter(|_| self.heard_ms == 0) {
                self.step = Some(format!("listener {}: the recording hears the other side too, {ours} ms of it, and the listener {} ms", self.listener, theirs.clear_ms.saturating_sub(then.clear_ms)));
            }
            // From here on anew, on both.
            self.state = State::Listening(Listening { ours: counted, theirs: hears, silent_from: now, heard_at: None, ..listening });
            self.is_heard(ours);
            self.close(listening, counted);
            return None;
        }
        let in_pieces = counted.in_pieces_ms > listening.ours.in_pieces_ms;
        let both = hears.zip(listening.theirs);
        let stopped = both.is_some_and(|(theirs, then)| theirs.stops != then.stops);
        // A stream that has not brought one block yet is not broken: the devices' own watch looks after it.
        let too_early = counted.first_ns == 0 || self.is_too_early(now);
        // Beside pieces all counts that the listener has, and for the recording the time before it as well.
        if is_broken && !stopped && !too_early {
            listening.theirs = listening.theirs.or(hears.map(|_| Counted::default()));
        }
        let both = hears.zip(listening.theirs);
        // The listener may be the later one: what it hears now may be what the recording had a moment ago.
        if stopped || too_early || both.is_none() || (!is_broken && since(listening.silent_from) < SURE_FOR) {
            // Both from the same moment on: again when the sound stood still under the listener alone, and while the next opening
            // has to wait, because a side may come back by itself (1 of 37 did).
            listening = Listening { ours: counted, theirs: hears, heard_at: None, ..listening };
        } else if both.is_some_and(|(theirs, then)| theirs.lasting_ms > then.lasting_ms) {
            listening.heard_at.get_or_insert((now, counted.brought_ms));
        }
        self.state = State::Listening(listening);
        if let Some(torn) = listening.torn.filter(|_| !counted.is_in_pieces()) {
            // Whole words again, or the listener has no more than it.
            let theirs = hears.zip(listening.theirs).filter(|_| !listening.doubtful).map(|(theirs, then)| (counted.behind_ms(&listening.ours, &theirs, &then), theirs.sure_ms.saturating_sub(then.sure_ms)));
            let has_healed = counted.clear_ms.saturating_sub(torn.clear_ms) >= WHOLE_MS || counted.lasting_ms.saturating_sub(torn.lasting_ms) >= if torn.sign == Sign::Scraps { WHOLE_MS } else { WHOLE_AGAIN_MS };
            let is_whole = has_healed || theirs.is_some_and(|(behind, heard)| behind < AHEAD_MS && heard >= NOT_TORN_MS);
            if is_whole || counted.sound_ms().saturating_sub(torn.since_ms) >= STAYS_MS {
                // When it came in pieces meanwhile, the listener stays as it does for those.
                self.state = if counted.broken_to_ns == 0 { State::Whole } else { State::Listening(Listening { ours: counted, theirs: hears, silent_from: now, heard_at: None, torn: None, ..listening }) };
                if is_whole {
                    self.is_heard(WHOLE_MS);
                }
                let before = &mut self.for_nothing[torn.sign as usize];
                *before = Some((before.map_or(0, |(row, _)| row) + 1, now));
                return None;
            }
        }
        if let Some((at, brought_ms)) = listening.heard_at {
            // Beside pieces it is the amount that proves it, and nothing has to be waited for.
            let is_behind = !is_broken || both.is_some_and(|(theirs, then)| counted.behind_ms(&listening.ours, &theirs, &then) >= AHEAD_MS);
            let sure_after = if self.is_new { SURE_OF_A_NEW_ONE } else if is_broken { Duration::ZERO } else { SURE_FOR };
            // Only the recording's own sound tells that they are missing in it. Beside pieces the amount has that in it already.
            // A stream that runs and never brought a millisecond has nothing to wait for.
            let has_own = is_broken || counted.brought_ms == 0 || counted.brought_ms.saturating_sub(brought_ms) >= WATCHED_MS;
            // A healthy side in blocks that are so much longer has words that lie across two of them and are clear in none. But something of
            // them comes, and beside nothing but zeros the first word is proof enough.
            let is_enough = is_broken || self.brought_only_zeros(&counted) || both.is_none_or(|(theirs, then)| counted.block_ms < MANY_TIMES * theirs.block_ms.max(1) || theirs.lasting_ms.saturating_sub(then.lasting_ms) >= MANY_WORDS_MS);
            if is_behind && is_enough && has_own && since(at) >= sure_after {
                if self.stop_ms == 0 {
                    self.by_itself.drain(..(self.by_itself.len() + 1).saturating_sub(AN_HOUR));
                    self.by_itself.push_back(now);
                }
                (self.full_at, self.listeners, self.for_nothing) = (None, 0, [None; 2]);
                self.zeros_full_at = None;
                return Some(Broken { in_pieces });
            }
            if !is_broken {
                return None;
            }
        }
        // One that brings nothing, or is bad itself, makes room for another one while the recording is silent. That goes on as it is.
        let has_had = match listening.answered {
            None => since(listening.opened) >= APART[(self.listeners + 1).min(2)],
            Some(at) => listening.doubtful && since(at) >= APART[self.listeners.min(2)],
        };
        let is_silent = self.heard_ms < WHOLE_MS || since(listening.silent_from) >= QUIET;
        // In the place of one that came for zeros: from their store.
        if is_silent && has_had && if listening.for_zeros { self.has_one_more_for_zeros(now) } else { self.has_one_more(now) } {
            self.listeners += 1;
            self.listen(counted, listening.silent_from, now);
        }
        None
    }

    /// The stream closes now to open anew; `old` is what it had counted.
    pub fn opens_anew(&mut self, broken: Broken, old: Counted) {
        let stood = match (std::mem::take(&mut self.stop_ms).max(self.small_ms), self.in_vain) {
            (0, 0) if self.was_heard => "without a stop of the system's sound".into(),
            (0, 0) => "in a new stream".into(),
            (0, _) => "the last opening had not helped".into(),
            (ms, _) => format!("the system's sound had stood still for {ms} ms"),
        };
        let came = if broken.in_pieces { "in pieces" } else { "as nothing but silence" };
        self.why = Some((format!("{stood}, the other side came {came}, and a second tap heard it: opened anew"), old.last_ns));
        self.in_vain += 1;
        self.unheard = true;
    }

    /// A new stream is open since `now`, whatever for; `quickly`: it does not wait for the first sound. What was learnt about the
    /// openings before it stays.
    pub fn new_stream(&mut self, quickly: bool, now: Instant) {
        (self.stops, self.stop_ms, self.small, self.small_ms, self.not_zeros_ms) = (0, 0, 0, 0, 0);
        (self.heard_ms, self.broken_to_ns, self.is_new, self.was_heard) = (0, 0, !quickly, false);
        (self.scraps, self.torn_from, self.is_plain, self.unlike, self.stood_at_ms) = (None, VecDeque::new(), false, None, Some(0));
        (self.sounded, self.for_zeros) = (None, None);
        self.opened_at = Some(now);
        self.state = State::Watching { begins: now, from: None, always: true };
    }

    /// One line for the log for each stop, for each opening of ours, once the new stream brings something, and for each listener
    /// that heard the same as the recording.
    pub fn log_line(&mut self, counted: Counted) -> Option<String> {
        if let Some(stood) = self.stood.take() {
            return Some(stood);
        }
        if let Some(step) = self.step.take() {
            return Some(step);
        }
        let (why, last_ns) = self.why.take_if(|_| counted.first_ns > 0)?;
        let gap = if last_ns > 0 { format!(", nothing was recorded for {} ms", counted.first_ns.saturating_sub(last_ns) / 1_000_000) } else { String::new() };
        Some(format!("{why}{gap}"))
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
            counts.block(Some(sample), 1, BLOCK, &[0.0; BLOCK]);
            sample += BLOCK as f64 + jump;
        }
        counts.so_far()
    }

    #[test]
    fn a_jump_of_23_ms_that_is_more_than_one_block_is_a_stop() {
        assert_eq!(after_jumps(&[0.0, 0.0, 0.0]).stops, 0, "one block after the other");
        assert_eq!(after_jumps(&[0.0, 512.0, 1_024.0, 1_100.0]).stops, 0, "one block late, two blocks, and 22 ms");
        let counted = after_jumps(&[0.0, 1_104.0, 0.0, 1_204.0, 0.0, 3_292.0, 0.0]);
        assert_eq!((counted.stops, counted.stop_ms), (3, 68), "23 ms; the shortest and the first that broke a tap");
        assert_eq!(after_jumps(&[3_292.0, 0.0, 1_204.0]).stop_ms, 25, "the last one, not the longest");
        assert_eq!(after_jumps(&[-48_000.0]).stops, 1, "a count that begins again is one too");
        // A headset in a call: one missed block is 21 ms at 24 kHz and 32 ms at 16 kHz.
        for (rate, jump, stops) in [(24_000, 512.0, 0), (24_000, 1_024.0, 1), (16_000, 512.0, 0), (16_000, 1_024.0, 1)] {
            let counts = Counts::new(rate);
            [0.0, 512.0 + jump].iter().for_each(|&sample| counts.block(Some(sample), 1, BLOCK, &[0.0; BLOCK]));
            assert_eq!(counts.so_far().stops, stops, "{jump} frames at {rate}");
        }
    }

    #[test]
    fn a_shorter_jump_is_counted_on_its_own_and_is_no_stop() {
        let of = |jumps: &[f64]| {
            let counted = after_jumps(jumps);
            [counted.stops, counted.small, counted.small_ms]
        };
        assert_eq!(of(&[0.0, 0.0, 100.0, -100.0]), [0, 0, 0], "2 ms are nothing");
        assert_eq!(of(&[0.0, 144.0, 0.0]), [0, 1, 3]);
        assert_eq!(of(&[512.0, 0.0, 1_024.0, 1_100.0]), [0, 3, 22], "the last one, not the first");
        assert_eq!(of(&[1_104.0, 0.0, 3_292.0]), [2, 0, 0], "a stop is not counted twice");
        // One block that a headset at 16 kHz missed is 32 ms, and no stop.
        let counts = Counts::new(16_000);
        [0.0, 1_024.0].iter().for_each(|&sample| counts.block(Some(sample), 1_000_000_000, BLOCK, &[0.0; BLOCK]));
        let counted = counts.so_far();
        assert_eq!((counted.stops, counted.small, counted.small_ms, counted.small_ns), (0, 1, 32, 968_000_000));
    }

    #[test]
    fn sound_in_rows_shorter_than_30_ms_is_clear_and_tells_nothing() {
        // So many clear blocks in a row, and then a silent one.
        for (row, heard) in [(1, false), (2, false), (3, true), (30, true)] {
            let counts = Counts::new(RATE);
            for n in 0..10 * (row + 1) {
                counts.block(None, 1, BLOCK, &if n % (row + 1) < row { tone(0, BLOCK) } else { vec![0.0; BLOCK] });
            }
            let (counted, clear) = (counts.so_far(), (10 * row * BLOCK * 1_000 / RATE as usize) as u64);
            assert_eq!((counted.clear_ms, counted.heard_ms()), (clear, if heard { clear } else { 0 }), "{row} in a row");
        }
    }

    #[test]
    fn a_side_of_which_one_block_of_24_comes_is_opened_anew_after_a_stop_and_after_a_small_jump() {
        let mac = small_jumps(600, 1_000, OneOf24, |_| Speak);
        assert!(matches!(mac.at()[..], [at] if (605..=618).contains(&at)), "{:?}", mac.at());
        let mut mac = Mac::new();
        mac.steps(600, Speak).step(Some(OneOf24), Speak);
        mac.steps(400, Speak);
        assert!(matches!(mac.at()[..], [at] if (605..=618).contains(&at)), "{:?}", mac.at());
    }

    /// A pretend call in which the count jumps a little every so many tenths, and what that does to the open taps.
    fn small_jumps(every: u64, tenths: u64, tap: Tap, they: impl Fn(u64) -> They) -> Mac {
        let mut mac = Mac::new();
        for tenth in 1..=tenths {
            if tenth % every == 0 {
                (mac.counted.small, mac.counted.small_ms) = (mac.counted.small + 1, 12);
                if mac.opening == 0 {
                    mac.tap = tap;
                }
            }
            mac.step(None, they(tenth));
        }
        mac
    }

    #[test]
    fn small_jumps_ask_for_few_listeners_and_never_cut_a_healthy_side() {
        let turns = |tenth: u64| if tenth % 90 < 40 { Speak } else { AreQuiet };
        for every in [1, 7, 53, 600, 9_000] {
            for they in [&(|_| Speak) as &dyn Fn(u64) -> They, &|_| AreQuiet, &|_| Click, &turns] {
                let mac = small_jumps(every, 3 * 36_000, Whole, they);
                assert_eq!(mac.opened, [], "every {every} tenths");
                assert!(mac.listeners <= 4 + 3 * 120, "every {every} tenths: {} listeners in three hours", mac.listeners);
            }
        }
        assert_eq!(small_jumps(7, 36_000, Whole, |_| Speak).listeners, 0, "who is heard needs none");
    }

    #[test]
    fn a_small_jump_that_breaks_the_side_is_answered_as_quickly_as_a_stop() {
        let mac = small_jumps(600, 1_000, Zeros, |_| Speak);
        assert!(matches!(mac.at()[..], [at] if (605..=618).contains(&at)), "{:?}", mac.at());
        // In a pause of theirs it costs only the first moment of their next words.
        let mac = small_jumps(600, 1_000, Zeros, |tenth| if (550..800).contains(&tenth) { AreQuiet } else { Speak });
        assert!(matches!(mac.at()[..], [at] if (801..=812).contains(&at)), "{:?}", mac.at());
        assert!(mac.lost[1] <= 13, "{:?}", mac.lost);
    }

    #[test]
    fn a_small_jump_has_its_own_line_and_the_opening_says_it() {
        let (mut mending, t0) = (Mending::default(), Instant::now());
        let of = |small| Counted { small, small_ms: 12, first_ns: 1, last_ns: 1_000_000_000, block_ms: 10, ..Counted::default() };
        mending.look(of(1), None, t0);
        assert_eq!(mending.log_line(of(1)).unwrap(), "the system's sound stood still for 12 ms, too short for a stop");
        assert_eq!(mending.log_line(of(1)), None, "once");
        mending.opens_anew(Broken { in_pieces: false }, of(1));
        mending.new_stream(true, t0);
        assert!(mending.log_line(of(0)).unwrap().starts_with("the system's sound had stood still for 12 ms, the other side came as nothing but silence"));
        // Heard whole once, and no jump at all (real-60, 92.0 min: it said "in a new stream" after an hour and a half).
        let mut mending = Mending::default();
        mending.new_stream(true, t0);
        for ms in [100, 200, 500] {
            mending.look(Counted { clear_ms: ms, brought_ms: ms, first_ns: 1, ..Counted::default() }, None, after(t0, ms));
        }
        mending.opens_anew(Broken { in_pieces: true }, of(0));
        assert!(mending.log_line(of(0)).unwrap().starts_with("without a stop of the system's sound, the other side came in pieces"));
    }

    #[test]
    fn a_torn_side_says_in_the_log_why_a_listener_is_asked() {
        let look = |of: &dyn Fn(u64) -> Counted| {
            let (mut mending, t0) = (Mending::default(), Instant::now());
            mending.new_stream(true, t0);
            (1..=60).find_map(|tenth| {
                let whole = Counted { first_ns: 1, block_ms: 10, brought_ms: tenth * 100, clear_ms: tenth.min(10) * 100, sure_ms: tenth.min(10) * 100, ..Counted::default() };
                let more = of(tenth.saturating_sub(10));
                let counted = Counted { clear_ms: whole.clear_ms + more.clear_ms, sure_ms: whole.sure_ms + more.sure_ms, in_pieces_ms: more.in_pieces_ms, short_ms: more.short_ms, nothing_ms: more.nothing_ms, ..whole };
                mending.look(counted, None, after(t0, tenth * 100));
                mending.log_line(counted).map(|line| (tenth, line, mending.listener()))
            })
        };
        let torn = look(&|tenth| Counted { clear_ms: tenth * 60, sure_ms: tenth * 30, in_pieces_ms: tenth * 40, short_ms: tenth * 20, ..Counted::default() });
        assert_eq!(torn, Some((21, "a listener is asked: 600 of 1000 ms of the other side's sound came torn".into(), Some(1))));
        let scraps = look(&|tenth| Counted { clear_ms: tenth / 3 * 10, short_ms: tenth / 3 * 10, nothing_ms: tenth * 97, ..Counted::default() });
        assert_eq!(scraps, Some((31, "a listener is asked: for 2000 ms only scraps of the other side came".into(), Some(1))));
        assert_eq!(look(&|tenth| Counted { clear_ms: tenth * 100, ..Counted::default() }), None);
    }

    #[test]
    fn a_block_without_a_number_or_without_sound_is_no_stop() {
        let counts = Counts::new(RATE);
        for (sample, frames) in [(Some(0.0), BLOCK), (None, BLOCK), (Some(90_000.0), BLOCK), (Some(90_512.0), 0), (Some(200_000.0), BLOCK), (Some(200_512.0), BLOCK)] {
            counts.block(sample, 1, frames, &[]);
        }
        assert_eq!(counts.so_far().stops, 0, "nothing is known about the block before");
        Counts::new(0).block(Some(0.0), 1, 4, &[0.1; 4]); // a device that goes away may answer with a rate of 0
    }

    #[test]
    fn only_macos_26_breaks_a_tap_by_either_of_its_numbers() {
        assert_eq!([0, 14, 15, 16, 17, 26, 27, 28].map(breaks_taps), [false, false, false, true, false, true, false, false]);
    }

    /// A tone in the frames `from..to` of a block, zeros in the rest.
    fn tone(from: usize, to: usize) -> Vec<f32> {
        (0..BLOCK).map(|n| if (from..to).contains(&n) { 0.3 * (n as f32 * 0.0576).sin() } else { 0.0 }).collect()
    }

    /// 300 such blocks of the other side at 16 kHz, where each is 32 ms: how many are clear, and how many in pieces.
    fn blocks(other: &[f32]) -> (u64, u64) {
        let counts = Counts::new(16_000);
        (0..300).for_each(|_| counts.block(None, 1, other.len(), other));
        (counts.so_far().clear_ms / 32, counts.so_far().in_pieces_ms / 32)
    }

    #[test]
    fn a_silent_stretch_inside_a_loud_block_is_what_tells() {
        assert_eq!(blocks(&tone(0, BLOCK)), (300, 0), "its zeros come one at a time");
        assert_eq!([blocks(&tone(0, 299)), blocks(&tone(12, 112))], [(0, 300); 2], "the two shapes that were measured");
        assert_eq!([blocks(&tone(0, BLOCK - 15)), blocks(&tone(0, BLOCK - 16))], [(300, 0), (0, 300)], "a millisecond at this rate");
        assert_eq!([blocks(&[0.0; BLOCK]), blocks(&[f32::NAN; BLOCK]), blocks(&[])], [(0, 0); 3]);
        // The last steps of 16 bits have many milliseconds of zeros, and are no sign of anything.
        let quiet: Vec<f32> = (0..BLOCK).map(|n| if n % 40 == 0 { 3.0 / 32_768.0 } else { 0.0 }).collect();
        assert_eq!(blocks(&quiet), (0, 0));
        assert_eq!(blocks(&tone(0, BLOCK).iter().map(|s| s * 0.012).collect::<Vec<_>>()), (300, 0), "a quiet voice, -52 dB");
    }

    #[test]
    fn a_stream_says_how_much_it_brought_with_or_without_the_other_side() {
        for other in [BLOCK, 0] {
            let counts = Counts::new(RATE);
            (0..75).for_each(|_| counts.block(None, 1, BLOCK, &vec![0.0; other]));
            assert_eq!(counts.so_far().brought_ms, 800);
        }
    }

    #[test]
    fn the_first_and_the_last_block_are_known_by_their_moment() {
        let counts = Counts::new(RATE);
        assert_eq!((counts.so_far().first_ns, counts.so_far().last_ns), (0, 0));
        (5..9).for_each(|ts| counts.block(None, ts, 0, &[]));
        assert_eq!((counts.so_far().first_ns, counts.so_far().last_ns), (5, 8));
    }

    /// What a tap does with the sound: it gives it whole, zeros, a piece of each block, or one block of 24 (real-61).
    #[derive(Clone, Copy, Debug, PartialEq)]
    enum Tap {
        Whole,
        Zeros,
        Pieces,
        OneOf24,
        /// Four of ten blocks in pieces between whole ones. Only in the made-up calls.
        Torn,
    }

    /// What the other person's side plays.
    #[derive(Clone, Copy, Debug, PartialEq)]
    enum They {
        Speak,
        AreQuiet,
        /// Sounds of a few milliseconds: a piece of a block each, in a healthy tap too.
        Click,
    }
    use {Tap::*, They::*};

    #[derive(Clone, Copy, Debug, PartialEq)]
    enum Listens {
        Well,
        /// It answers after so many steps.
        After(u64),
        /// It cannot open, or its opening hangs.
        NeverAnswers,
        /// It is open and never brings a block.
        IsMute,
    }

    /// A pretend Mac in steps of a tenth of a second. Closing and opening takes two of them, a listener is there after two.
    struct Mac {
        mending: Mending,
        t0: Instant,
        tenth: u64,
        tap: Tap,
        counted: Counted,
        /// Steps until the new stream brings something.
        opening: u64,
        listens: Listens,
        /// The listener that is open: its number, its age, its own tap.
        beside: Option<(u64, u64, Tap, Counted)>,
        listeners: u64,
        opened: Vec<(u64, Broken)>,
        /// Tenths in which the microphone was not recorded, and in which they spoke and were not.
        lost: [u64; 2],
    }

    impl Mac {
        fn new() -> Self {
            Self { mending: Mending::default(), t0: Instant::now(), tenth: 0, tap: Whole, counted: Counted::default(), opening: 0, listens: Listens::Well, beside: None, listeners: 0, opened: Vec::new(), lost: [0, 0] }
        }

        fn brings(counted: &mut Counted, tap: Tap, they: They) {
            counted.brought_ms += 100;
            counted.first_ns = counted.first_ns.max(1);
            match (tap, they) {
                (Zeros, _) | (_, AreQuiet) => {}
                (Whole, Speak) => [&mut counted.clear_ms, &mut counted.lasting_ms, &mut counted.sure_ms, &mut counted.since_pieces_ms].into_iter().for_each(|ms| *ms += 100),
                (Pieces, Speak) => counted.in_pieces_ms += 100,
                (OneOf24, Speak) => [&mut counted.clear_ms, &mut counted.short_ms].into_iter().for_each(|ms| *ms += 4),
                (Whole | Pieces, Click) => counted.in_pieces_ms += 20,
                (OneOf24, Click) | (Torn, _) => {}
            }
        }

        /// One tenth. `stop`: the sound stands still, and this is what it does to the taps that are open.
        fn step(&mut self, stop: Option<Tap>, they: They) {
            self.tenth += 1;
            let now = after(self.t0, self.tenth * 100);
            if self.opening > 0 {
                self.opening -= 1;
                self.lost = [self.lost[0] + 1, self.lost[1] + u64::from(they == Speak)];
                self.tap = stop.unwrap_or(self.tap);
                return;
            }
            if let Some(tap) = stop {
                self.tap = tap;
                (self.counted.stops, self.counted.stop_ms) = (self.counted.stops + 1, 400);
                if let Some((.., own, counted)) = &mut self.beside {
                    (*own, counted.stops) = (tap, counted.stops + 1);
                }
            }
            Self::brings(&mut self.counted, self.tap, they);
            self.lost[1] += u64::from(they == Speak && self.tap != Whole);
            let wanted = self.mending.listener();
            if self.beside.map(|(number, ..)| number) != wanted {
                self.beside = wanted.map(|number| (number, 0, Whole, Counted::default()));
                self.listeners += u64::from(wanted.is_some());
            }
            let needs = match self.listens {
                Listens::Well => 2,
                Listens::After(steps) => steps,
                Listens::NeverAnswers | Listens::IsMute => u64::MAX,
            };
            let beside = self.beside.as_mut().and_then(|(_, age, tap, counted)| {
                if *age >= needs {
                    Self::brings(counted, *tap, they);
                }
                *age += 1;
                (*age > needs || self.listens == Listens::IsMute).then_some(*counted)
            });
            if let Some(broken) = self.mending.look(self.counted, beside, now) {
                self.opened.push((self.tenth, broken));
                self.mending.opens_anew(broken, self.counted);
                self.mending.new_stream(true, now);
                (self.counted, self.tap, self.opening) = (Counted::default(), Whole, 2);
            }
        }

        fn steps(&mut self, tenths: u64, they: They) -> &mut Self {
            (0..tenths).for_each(|_| self.step(None, they));
            self
        }

        /// The tenths in which it was opened anew.
        fn at(&self) -> Vec<u64> {
            self.opened.iter().map(|(tenth, _)| *tenth).collect()
        }
    }

    #[test]
    fn without_a_stop_nobody_listens_and_nothing_is_done() {
        let mut mac = Mac::new();
        mac.steps(600, Speak).steps(36_000, AreQuiet).steps(600, Click);
        assert_eq!((mac.opened, mac.listeners), (vec![], 0));
    }

    #[test]
    fn a_healthy_recording_is_never_cut_whatever_the_other_side_does() {
        for they in [Speak, AreQuiet, Click] {
            for every in [600, 50, 20, 7, 3] {
                let mut mac = Mac::new();
                for tenth in 0..6_000 {
                    // They speak in the end.
                    mac.step((tenth % every == 0).then_some(Whole), if tenth > 5_000 { Speak } else { they });
                }
                assert_eq!((mac.opened, mac.lost), (vec![], [0, 0]), "{they:?}, a stop every {every} tenths");
            }
        }
    }

    #[test]
    fn who_is_heard_whole_after_a_stop_needs_no_listener() {
        let mut mac = Mac::new();
        mac.step(Some(Whole), Speak);
        mac.steps(3_000, Speak).steps(3_000, AreQuiet);
        assert_eq!(mac.listeners, 0);
    }

    #[test]
    fn a_broken_side_is_opened_anew_as_soon_as_the_listener_hears_what_it_does_not() {
        for (tap, in_pieces) in [(Zeros, false), (Pieces, true)] {
            let mut mac = Mac::new();
            mac.step(Some(tap), Speak);
            mac.steps(3_000, Speak);
            let tenth = if in_pieces { 11 } else { 12 };
            assert_eq!(mac.opened, [(tenth, Broken { in_pieces })]);
            assert_eq!((mac.lost, mac.listeners, mac.mending.listener()), ([2, tenth + 2], 1, None), "1.4 s of theirs, and the listener is gone");
        }
    }

    #[test]
    fn a_broken_side_costs_a_person_who_was_quiet_for_an_hour_seven_tenths_of_a_second() {
        let mut mac = Mac::new();
        mac.step(Some(Zeros), AreQuiet);
        mac.steps(36_000, AreQuiet);
        assert_eq!((mac.at(), mac.listeners), (vec![], 1), "one listener for all of it");
        let quiet = mac.tenth;
        mac.steps(3_000, Speak);
        assert_eq!((mac.at(), mac.lost), (vec![quiet + 5], [2, 7]));
    }

    #[test]
    fn a_quiet_person_ends_the_listening_with_their_next_words_when_nothing_was_broken() {
        let mut mac = Mac::new();
        mac.step(Some(Whole), AreQuiet);
        mac.steps(50, AreQuiet);
        assert!(mac.mending.listener().is_some());
        mac.steps(2, Speak).steps(100, AreQuiet);
        assert!(mac.mending.listener().is_some(), "a side that was heard for a moment only is listened to a little longer");
        mac.steps(1, Speak).steps(3_000, AreQuiet);
        assert_eq!((mac.opened, mac.listeners, mac.mending.listener()), (vec![], 1, None));
    }

    #[test]
    fn the_two_devices_are_never_in_step_and_that_is_no_sign() {
        // Both are quiet, then the recording's sound comes so many tenths after the listener's.
        for (later, opened) in [(0, 0), (2, 0), (4, 0), (6, 1)] {
            let (mut mending, t0, mut opens) = (Mending::default(), Instant::now(), 0);
            for tenth in 0..40_u64 {
                let of = |from: u64| {
                    let clear_ms = tenth.saturating_sub(from) * 100;
                    Counted { stops: 1, brought_ms: tenth * 100, clear_ms, lasting_ms: clear_ms, first_ns: 1, ..Counted::default() }
                };
                opens += u64::from(opens == 0 && mending.look(of(20 + later), Some(of(20)), after(t0, tenth * 100)).is_some());
            }
            assert_eq!(opens, opened, "{later} tenths");
            if opened == 0 {
                assert_eq!(mending.listener(), None, "heard on both");
                assert_eq!(mending.log_line(Counted::default()).unwrap(), "the system's sound stood still for 0 ms");
                let step = mending.log_line(Counted::default()).unwrap();
                assert_eq!(step, format!("listener 1: the recording hears the other side too, 100 ms of it, and the listener {} ms", 100 + later * 100));
            }
        }
    }

    /// Twelve seconds of sound at this rate, the same each time, in the shapes that a healthy recording could be taken for broken by.
    fn sound(shape: &str, rate: usize, seed: u64) -> Vec<f32> {
        let mut seed = seed;
        let mut dice = |sides: u64| {
            seed = seed.wrapping_mul(6_364_136_223_846_793_005).wrapping_add(1_442_695_040_888_963_407);
            (seed >> 33) % sides
        };
        let ms = rate / 1000;
        let mut all = Vec::with_capacity(rate * 15);
        while all.len() < rate * 12 {
            // So long a sound, so long nothing at all, and how loud.
            let (long, pause, level) = match shape {
                "short sounds" => (8 + dice(8), 20 + dice(200), 0.3),
                // Whole in one block of the one, and always across two of the other.
                "one every 128 ms" => (12, 116, 0.3),
                "clicks" => (1 + dice(3), 50 + dice(300), 0.5),
                "words" => (80 + dice(500), 10 + dice(400), 0.1),
                "one short word now and then" => (100 + dice(60), 1_500 + dice(2_000), 0.1),
                "noise at the level of nothing" => (1_000, 0, 0.0027),
                other => panic!("{other}"),
            };
            for n in 0..long as usize * ms {
                all.push(if shape.starts_with("noise") { level * (dice(2_001) as f32 / 1_000.0 - 1.0) * 1.2 } else { level * (n as f32 * 1_380.0 / rate as f32).sin().max(-0.9) + level * 0.01 });
            }
            all.resize(all.len() + pause as usize * ms, 0.0);
        }
        all
    }

    /// These frames of a sound in whole blocks, so many frames late; before and after it there is nothing.
    fn bring(counts: &Counts, sound: &[f32], block: usize, frames: std::ops::Range<i64>, behind: i64) {
        let long = block as i64;
        for n in frames.start.div_euclid(long)..frames.end.div_euclid(long) {
            let one: Vec<f32> = (0..long).map(|at| usize::try_from(n * long + at - behind).ok().and_then(|at| sound.get(at)).copied().unwrap_or(0.0)).collect();
            counts.block(None, 1, block, &one);
        }
    }

    #[test]
    fn no_sound_that_both_devices_bring_is_taken_for_a_broken_recording() {
        let shapes = ["short sounds", "one every 128 ms", "clicks", "words", "one short word now and then", "noise at the level of nothing"];
        for (shape, rate) in shapes.iter().flat_map(|shape| [(shape, 48_000), (shape, 16_000)]) {
            for seed in 1..=2 {
                let sound = sound(shape, rate, seed);
                // Their blocks never begin at the same frame, and the recording is ahead or behind by so many ms.
                for step in [-250, -50, 50, 128, 250] {
                    let (ours, theirs) = (Counts::new(rate as u32), Counts::new(rate as u32));
                    let bring = |counts: &Counts, from: i64, to: i64, behind: i64| {
                        for n in from.div_euclid(BLOCK as i64)..to.div_euclid(BLOCK as i64) {
                            let block: Vec<f32> = (0..BLOCK as i64).map(|at| usize::try_from(n * BLOCK as i64 + at - behind).ok().and_then(|at| sound.get(at)).copied().unwrap_or(0.0)).collect();
                            counts.block(None, 1, BLOCK, &block);
                        }
                    };
                    let (mut mending, t0, tenth) = (Mending::default(), Instant::now(), rate as i64 / 10);
                    // A stop at the beginning, so that a listener is asked for.
                    ours.stops.store(1, Ordering::Relaxed);
                    let behind = step * rate as i64 / 1000 + 217;
                    for look in 0..120_i64 {
                        bring(&ours, look * tenth, (look + 1) * tenth, behind);
                        bring(&theirs, look * tenth, (look + 1) * tenth, 0);
                        // It listens all the time: a recording that was heard is asked again.
                        if matches!(mending.state, State::Whole) {
                            let now = after(t0, look as u64 * 100);
                            mending.listen(ours.so_far(), now, now);
                        }
                        let broken = mending.look(ours.so_far(), Some(theirs.so_far()), after(t0, look as u64 * 100));
                        assert_eq!(broken, None, "{shape} at {rate}, {step} ms, number {seed}, look {look}");
                    }
                    // The same words are proof enough beside a recording that brings nothing.
                    let (mut mending, silent, theirs) = (Mending::default(), Counts::new(rate as u32), Counts::new(rate as u32));
                    mending.listen(silent.so_far(), t0, t0);
                    let proven = (0..120_i64).any(|look| {
                        silent.block(None, 1, tenth as usize, &vec![0.0; tenth as usize]);
                        bring(&theirs, look * tenth, (look + 1) * tenth, 0);
                        mending.look(silent.so_far(), Some(theirs.so_far()), after(t0, look as u64 * 100)).is_some()
                    });
                    assert!(proven || !shape.contains("word"), "{shape} at {rate}, number {seed}");
                }
            }
        }
    }

    #[test]
    fn no_sound_that_both_devices_bring_in_blocks_as_they_come_is_taken_for_a_broken_recording() {
        let shapes = ["short sounds", "one every 128 ms", "clicks", "words", "one short word now and then", "noise at the level of nothing"];
        for (shape, rate) in shapes.iter().flat_map(|shape| [(shape, 48_000), (shape, 16_000)]) {
            for seed in 1..=2 {
                let sound = sound(shape, rate, seed);
                // Their blocks never begin at the same frame, and the recording is ahead or behind by so many ms.
                for step in [-250, -50, 50, 128, 250] {
                    let (ours, theirs) = (Counts::new(rate as u32), Counts::new(rate as u32));
                    let (mut mending, t0, tenth) = (Mending::default(), Instant::now(), rate as i64 / 10);
                    // A stop at the beginning, so that a listener is asked for.
                    ours.stops.store(1, Ordering::Relaxed);
                    let behind = step * rate as i64 / 1000 + 217;
                    for look in 0..120_i64 {
                        bring(&ours, &sound, BLOCK, look * tenth..(look + 1) * tenth, behind);
                        bring(&theirs, &sound, BLOCK, look * tenth..(look + 1) * tenth, 0);
                        // It listens all the time: a recording that was heard is asked again.
                        if matches!(mending.state, State::Whole) {
                            let now = after(t0, look as u64 * 100);
                            mending.listen(ours.so_far(), now, now);
                        }
                        let broken = mending.look(ours.so_far(), Some(theirs.so_far()), after(t0, look as u64 * 100));
                        assert_eq!(broken, None, "{shape} at {rate}, {step} ms, number {seed}, look {look}");
                    }
                    // The same words are proof enough beside a recording that brings nothing.
                    let (mut mending, silent, theirs) = (Mending::default(), Counts::new(rate as u32), Counts::new(rate as u32));
                    mending.listen(silent.so_far(), t0, t0);
                    let proven = (0..120_i64).any(|look| {
                        bring(&silent, &[], BLOCK, look * tenth..(look + 1) * tenth, 0);
                        bring(&theirs, &sound, BLOCK, look * tenth..(look + 1) * tenth, 0);
                        mending.look(silent.so_far(), Some(theirs.so_far()), after(t0, look as u64 * 100)).is_some()
                    });
                    assert!(proven || !shape.contains("word"), "{shape} at {rate}, number {seed}");
                }
            }
        }
    }

    #[test]
    fn sound_lasts_from_a_tenth_of_a_second_in_one_piece_on() {
        let lasts = |rows: &[usize]| {
            let counts = Counts::new(48_000);
            for row in rows {
                (0..*row).for_each(|_| counts.block(None, 1, BLOCK, &tone(0, BLOCK)));
                counts.block(None, 1, BLOCK, &[0.0; BLOCK]);
            }
            counts.so_far().lasting_ms
        };
        assert_eq!([lasts(&[9; 50]), lasts(&[10]), lasts(&[4, 30, 9])], [0, 106, 320], "a block is 10.7 ms");
    }

    #[test]
    fn a_stream_that_has_not_brought_a_block_yet_is_not_broken() {
        let (mut mending, t0) = (Mending::default(), Instant::now());
        mending.listen(Counted::default(), t0, t0);
        let mut look = |tenth: u64, first_ns| {
            let theirs = Counted { first_ns: 1, brought_ms: tenth * 100, clear_ms: tenth * 100, lasting_ms: tenth * 100, ..Counted::default() };
            mending.look(Counted { first_ns, ..Counted::default() }, Some(theirs), after(t0, tenth * 100)).is_some()
        };
        assert!((1..=100).all(|tenth| !look(tenth, 0)), "ten seconds");
        assert!((101..=110).any(|tenth| look(tenth, 1)), "it runs, and is silent");
    }

    #[test]
    fn a_recording_whose_blocks_do_not_come_is_not_judged_until_they_do() {
        // They speak from the first second on. The recording's blocks stay away for so long, and then bring all of it.
        for away in [2, 4, 6, 9, 30] {
            let (mut mending, t0) = (Mending::default(), Instant::now());
            mending.listen(Counted { first_ns: 1, ..Counted::default() }, t0, t0);
            for tenth in 1..80_u64 {
                let of = |tenth: u64| Counted { first_ns: 1, brought_ms: tenth * 100, clear_ms: tenth.saturating_sub(10) * 100, lasting_ms: tenth.saturating_sub(10) * 100, ..Counted::default() };
                let ours = of(if (10..10 + away).contains(&tenth) { 10 } else { tenth });
                assert_eq!(mending.look(ours, Some(of(tenth)), after(t0, tenth * 100)), None, "away for {away} tenths, look {tenth}");
            }
        }
    }

    #[test]
    fn a_recording_in_blocks_too_long_to_compare_is_left_alone() {
        // A healthy one is tried for 36 s.
        let sound = sound("one short word now and then", RATE as usize, 1).repeat(3);
        for block in [BLOCK, 2_048, 3_072, 4_096] {
            for whole in [true, false] {
                let (mut mending, t0) = (Mending::default(), Instant::now());
                let (ours, theirs) = (Counts::new(RATE), Counts::new(RATE));
                ours.stops.store(1, Ordering::Relaxed);
                let mut opened = false;
                for look in 0..360_i64 {
                    let from = look * 4_800;
                    bring(&ours, if whole { &sound } else { &[] }, block, from..from + 4_800, 217);
                    bring(&theirs, &sound, BLOCK, from..from + 4_800, 0);
                    let now = after(t0, look as u64 * 100);
                    if matches!(mending.state, State::Whole) {
                        mending.listen(ours.so_far(), now, now);
                    }
                    opened |= mending.look(ours.so_far(), Some(theirs.so_far()), now).is_some();
                    // The 12 seconds are long enough for a broken one, in blocks of each length.
                    assert!(whole || opened || look < 119, "blocks of {block}");
                }
                assert_eq!(opened, !whole, "blocks of {block}, whole: {whole}");
            }
        }
        // The blocks grow while somebody listens, and get short again: the stop before that is not forgotten, and the listener stays.
        let (mut mending, t0) = (Mending::default(), Instant::now());
        let of = |tenth: u64, block_ms| Counted { stops: 1, first_ns: 1, brought_ms: tenth * 100, block_ms, ..Counted::default() };
        (0..10).for_each(|tenth| assert_eq!(mending.look(of(tenth, 10), None, after(t0, tenth * 100)), None));
        assert!(mending.listener().is_some());
        (10..20).for_each(|tenth| assert_eq!(mending.look(of(tenth, 85), None, after(t0, tenth * 100)), None));
        assert!(mending.listener().is_some());
        (20..30).for_each(|tenth| assert_eq!(mending.look(of(tenth, 10), None, after(t0, tenth * 100)), None));
        assert!(mending.listener().is_some());
    }

    #[test]
    fn long_blocks_in_pieces_use_up_no_listener_and_the_first_short_ones_have_one_at_once() {
        // Pieces are judged by comparing too, and blocks this long cannot be compared: a listener would be asked for in vain.
        let (mut mending, t0) = (Mending::default(), Instant::now());
        let of = |tenth: u64, block_ms| Counted { first_ns: 1, brought_ms: tenth * 100, block_ms, broken_to_ns: tenth * 100_000_000, ..Counted::default() };
        for tenth in 1..50 {
            assert_eq!(mending.look(of(tenth, 85), None, after(t0, tenth * 100)), None);
            assert!(matches!(mending.state, State::Whole) && mending.listener == 0 && mending.full_at.is_none(), "look {tenth}");
        }
        mending.look(of(50, 10), None, after(t0, 5_000));
        assert_eq!(mending.listener(), Some(1));
    }

    #[test]
    fn a_stop_has_its_listener_in_long_blocks_and_after_them_also_when_none_is_in_store() {
        let (mut mending, t0) = (Mending::default(), Instant::now());
        while mending.has_one_more(t0) {}
        let of = |tenth: u64, block_ms| Counted { stops: 1, first_ns: 1, brought_ms: tenth * 100, block_ms, ..Counted::default() };
        (0..10).for_each(|tenth| assert_eq!(mending.look(of(tenth, 85), None, after(t0, tenth * 100)), None));
        assert!(mending.listener().is_some());
        (10..20).for_each(|tenth| assert_eq!(mending.look(of(tenth, 10), None, after(t0, tenth * 100)), None));
        assert!(mending.listener().is_some() && !mending.has_one_more(after(t0, 2_000)), "a stop always has one");
    }

    #[test]
    fn each_stop_has_a_line_in_the_log_and_a_mac_that_always_stops_does_not_fill_it() {
        let (mut mending, now) = (Mending::default(), Instant::now());
        let of = |stops, block_ms| Counted { stops, stop_ms: 124, first_ns: 1, block_ms, ..Counted::default() };
        mending.look(of(0, 10), None, now);
        assert_eq!(mending.log_line(of(0, 10)), None);
        mending.look(of(1, 10), None, now);
        assert_eq!(mending.log_line(of(1, 10)).unwrap(), "the system's sound stood still for 124 ms");
        assert_eq!(mending.log_line(of(1, 10)), None, "once");
        mending.look(of(2, 85), None, now);
        assert_eq!(mending.log_line(of(2, 85)).unwrap(), "the system's sound stood still for 124 ms; in blocks of 85 ms only a stop is answered");
        let lines = (3..10_000).filter(|&stops| {
            mending.look(of(stops, 10), None, now);
            mending.log_line(of(stops, 10)).is_some()
        });
        assert_eq!(lines.count(), 98);
    }

    #[test]
    fn what_was_heard_before_a_stop_or_in_the_stream_before_makes_no_side_whole() {
        for opens in [false, true] {
            let mut mac = Mac::new();
            mac.step(Some(Whole), Speak);
            while mac.mending.heard_ms < 200 {
                mac.step(None, Speak);
            }
            if opens {
                mac.mending.new_stream(true, after(mac.t0, mac.tenth * 100));
                (mac.counted, mac.opening) = (Counted::default(), 2);
            } else {
                mac.step(Some(Whole), Speak);
            }
            // Heard for one more moment, and then no more.
            let before = mac.mending.heard_ms;
            while mac.mending.heard_ms == before {
                mac.step(None, Speak);
            }
            mac.tap = Zeros;
            mac.steps(60, Speak);
            assert_eq!(mac.at().len(), 1, "opens: {opens}");
        }
    }

    #[test]
    fn a_stop_while_listening_asks_for_a_new_listener() {
        let mut mac = Mac::new();
        mac.step(Some(Zeros), AreQuiet);
        mac.steps(100, AreQuiet).step(Some(Zeros), AreQuiet);
        mac.steps(100, AreQuiet);
        assert_eq!((mac.listeners, mac.at()), (2, vec![]));
        let quiet = mac.tenth;
        mac.steps(10, Speak);
        assert_eq!(mac.at(), [quiet + 5], "the new one is whole");
        // A stop just while the listener opened may have broken it too: another one comes after three seconds, if nothing was heard.
        let mut mac = Mac::new();
        mac.step(Some(Zeros), Speak);
        mac.steps(6, Speak).step(Some(Zeros), Speak);
        mac.steps(100, Speak);
        assert_eq!((mac.listeners, mac.at().len(), mac.at()[0] < 48), (2, 1, true), "{:?}", mac.at());
    }

    #[test]
    fn a_listener_whose_own_opening_makes_the_sound_jump_still_hears() {
        let mut mac = Mac::new();
        mac.step(Some(Zeros), Speak);
        let mut listeners = 0;
        for _ in 0..100 {
            let new = std::mem::replace(&mut listeners, mac.listeners) != mac.listeners;
            // It breaks nothing more: the recording is broken, the listener is new.
            let own = mac.beside.map(|(.., tap, _)| tap);
            mac.step(new.then_some(mac.tap), Speak);
            if let (true, Some(own), Some((.., tap, _))) = (new, own, &mut mac.beside) {
                *tap = own;
            }
        }
        assert_eq!((mac.at().len(), mac.at()[0] < 15), (1, true), "{:?}", mac.at());
    }

    #[test]
    fn a_slow_listener_whose_own_opening_makes_the_sound_jump_still_hears() {
        for (tenths, later) in [(2, 0), (9, 0), (50, 0), (2, 2), (50, 2)] {
            let mut mac = Mac::new();
            mac.listens = Listens::After(tenths);
            mac.step(Some(Zeros), Speak);
            for _ in 0..200 {
                // The jump comes as each listener opens or a moment later, and breaks nothing more.
                let opens = mac.beside.is_some_and(|(_, age, ..)| age + 1 == tenths + later);
                mac.step(opens.then_some(mac.tap), Speak);
                if let (true, Some((.., tap, _))) = (opens, &mut mac.beside) {
                    *tap = Whole;
                }
            }
            assert_eq!((mac.at().len(), mac.listeners), (1, 1), "{tenths} and {later} tenths: {:?}", mac.at());
            assert!(mac.at()[0] < tenths + 14, "{tenths} and {later} tenths: {:?}", mac.at());
        }
    }

    #[test]
    fn a_stop_while_the_new_stream_opens_is_found_too() {
        let mut mac = Mac::new();
        mac.step(Some(Zeros), Speak);
        while mac.opened.is_empty() {
            mac.step(None, Speak);
        }
        mac.step(Some(Zeros), Speak);
        let first = mac.at()[0];
        mac.steps(600, Speak);
        assert_eq!(mac.at().len(), 2);
        assert!(mac.at()[1] <= first + 105, "nothing told of it, so it is one that did not help: {:?}", mac.at());
        // A stop in the new stream's first tenth does tell.
        let mut mac = Mac::new();
        mac.step(Some(Zeros), Speak);
        while mac.opened.is_empty() || mac.opening > 0 {
            mac.step(None, Speak);
        }
        mac.step(Some(Zeros), Speak);
        let first = mac.at()[0];
        mac.steps(600, Speak);
        assert!(mac.at().len() == 2 && mac.at()[1] <= first + 35, "{:?}", mac.at());
    }

    #[test]
    fn an_opening_that_does_not_help_is_tried_again_after_10_and_then_every_30_seconds_while_somebody_is_heard() {
        let mut mac = Mac::new();
        mac.step(Some(Zeros), Speak);
        for _ in 0..1_800 {
            mac.step(None, Speak);
            mac.tap = Zeros;
        }
        let apart: Vec<u64> = mac.at().windows(2).map(|two| (two[1] - two[0]) / 10).collect();
        assert!(apart.len() > 4 && apart[0] == 10 && apart[1..].iter().all(|apart| *apart == 30), "{apart:?}");
        let opened = mac.opened.len();
        for _ in 0..36_000 {
            mac.step(None, AreQuiet);
            mac.tap = Zeros;
        }
        assert_eq!(mac.opened.len(), opened, "nobody is heard: nothing opens");
    }

    #[test]
    fn without_a_new_stop_it_is_opened_a_hundred_and_twenty_times_an_hour_at_most() {
        // It breaks by itself half a second after two openings, and a minute after the third: so the row ends again and again, and
        // without a limit it would be 150 an hour.
        let breaks = |mac: &mut Mac, tenths: u64| {
            for _ in 0..tenths {
                let since = mac.tenth - mac.at().last().unwrap_or(&0);
                if since > if mac.opened.len().is_multiple_of(3) { 600 } else { 7 } {
                    mac.tap = Pieces;
                    // As the sound block counts it: a row of pieces up to now.
                    (mac.counted.broken_from_ns, mac.counted.broken_to_ns, mac.counted.since_pieces_ms) = (1, mac.tenth, 0);
                }
                mac.step(None, Speak);
            }
        };
        let mut mac = Mac::new();
        breaks(&mut mac, 3 * 36_000);
        let at = mac.at();
        assert!(at.windows(121).all(|some| some[120] - some[0] >= 36_000), "{at:?}");
        assert!(at.len() > 350, "and each hour has its own: {}", at.len());
        // Whoever has had all of them has one more for the next stop.
        let mut mac = Mac::new();
        breaks(&mut mac, 35_000);
        assert_eq!(mac.opened.len(), 120);
        mac.step(Some(Pieces), Speak);
        breaks(&mut mac, 20);
        assert_eq!(mac.opened.len(), 121);
        // And those for stops do not count: three quarters of an hour with one every twenty seconds.
        let mut mac = Mac::new();
        (1..=27_100).for_each(|tenth| mac.step((tenth % 200 == 0).then_some(Pieces), Speak));
        let opened = mac.opened.len();
        breaks(&mut mac, 700);
        assert!(opened > 120 && mac.opened.len() > opened, "{opened} and then {}", mac.opened.len());
    }

    #[test]
    fn a_device_that_always_jumps_at_its_beginning_is_not_opened_every_3_seconds() {
        let mut mac = Mac::new();
        mac.step(Some(Zeros), Speak);
        let mut opened = 0;
        for _ in 0..6_000 {
            let new = mac.opening == 0 && std::mem::replace(&mut opened, mac.opened.len()) != mac.opened.len();
            mac.step(new.then_some(Zeros), Speak);
        }
        assert!(mac.opened.len() <= 24, "{} in ten minutes", mac.opened.len());
    }

    #[test]
    fn openings_for_another_reason_count_for_the_time_between_two() {
        // A headset whose rate moves after each opening, and a stop a moment later: closed and opened by the devices' own watch.
        let mut mac = Mac::new();
        for tenth in 0..6_000 {
            if tenth % 5 == 0 {
                mac.mending.new_stream(false, after(mac.t0, mac.tenth * 100));
                mac.counted = Counted::default();
            }
            mac.step((tenth % 5 == 3).then_some(Zeros), Speak);
        }
        assert!(mac.opened.is_empty(), "never three seconds of rest: {:?}", mac.opened);
    }

    #[test]
    fn a_stop_under_the_listener_alone_asks_for_another_one() {
        let (mut mending, t0) = (Mending::default(), Instant::now());
        let mut numbers = Vec::new();
        for tenth in 0..100 {
            let of = |stops| Counted { stops, brought_ms: tenth * 100, first_ns: 1, ..Counted::default() };
            mending.look(of(1), Some(of(u64::from(tenth >= 50))), after(t0, tenth * 100));
            numbers.extend(mending.listener());
        }
        numbers.dedup();
        assert_eq!(numbers, [1, 2]);
    }

    /// A call in tenths of a second in which they speak without a pause, or not at all.
    struct Table<'a> {
        speaks: &'a dyn Fn(u64) -> bool,
        /// The recording's tap at this tenth, and the one of the listener with this number.
        ours: &'a dyn Fn(u64) -> Tap,
        theirs: &'a dyn Fn(u64, u64) -> Tap,
        /// When the sound stands still for all, when for the first listener alone, from when on that one brings no more blocks, and when
        /// another device is there.
        stop: u64,
        alone: u64,
        dies: u64,
        device: u64,
    }

    const NEVER: u64 = u64::MAX;
    const ALL_WHOLE: Table = Table { speaks: &|_| true, ours: &|_| Whole, theirs: &|_, _| Whole, stop: NEVER, alone: NEVER, dies: NEVER, device: NEVER };

    impl Table<'_> {
        /// From when to when each listener was there, and when the stream was opened anew.
        fn plays(&self, tenths: u64) -> (Vec<(u64, u64)>, Vec<u64>) {
            let (mut mending, t0) = (Mending::default(), Instant::now());
            mending.new_stream(false, t0);
            let (mut ours, mut beside) = (Counted::default(), None::<(u64, Counted)>);
            let (mut there, mut opened) = (Vec::<(u64, u64)>::new(), Vec::new());
            let brings = |counted: &mut Counted, tap: Tap, tenth: u64, stops: bool| {
                (counted.first_ns, counted.last_ns) = (counted.first_ns.max(1), tenth * 100_000_000);
                counted.brought_ms += 100;
                if stops {
                    (counted.stops, counted.stop_ms) = (counted.stops + 1, 40);
                }
                match tap {
                    _ if !(self.speaks)(tenth) => {}
                    Whole => [&mut counted.clear_ms, &mut counted.lasting_ms, &mut counted.sure_ms, &mut counted.since_pieces_ms].into_iter().for_each(|ms| *ms += 100),
                    Pieces => (counted.in_pieces_ms, counted.since_pieces_ms, counted.broken_to_ns) = (counted.in_pieces_ms + 100, 0, counted.last_ns),
                    OneOf24 => (counted.clear_ms, counted.short_ms) = (counted.clear_ms + 4, counted.short_ms + 4),
                    Torn => {}
                    Zeros => {}
                }
            };
            for tenth in 1..=tenths {
                let now = after(t0, tenth * 100);
                if tenth == self.device {
                    mending.new_stream(false, now);
                    ours = Counted::default();
                }
                brings(&mut ours, (self.ours)(tenth), tenth, tenth == self.stop);
                if let Some((number, theirs)) = beside.as_mut().filter(|(number, _)| *number > 1 || tenth < self.dies) {
                    brings(theirs, (self.theirs)(*number, tenth), tenth, tenth == self.stop || tenth == self.alone && *number == 1);
                }
                if let Some(broken) = mending.look(ours, beside.map(|(_, theirs)| theirs), now) {
                    opened.push(tenth);
                    mending.opens_anew(broken, ours);
                    mending.new_stream(true, now);
                    ours = Counted::default();
                }
                if beside.map(|(number, _)| number) != mending.listener() {
                    beside = mending.listener().map(|number| (number, Counted::default()));
                    there.extend(beside.map(|_| (tenth, tenth)));
                }
                if let Some((_, to)) = there.last_mut().filter(|_| beside.is_some()) {
                    *to = tenth;
                }
            }
            (there, opened)
        }
    }

    #[test]
    fn a_bad_listener_goes_at_once_while_they_are_heard_and_makes_room_for_a_good_one_in_a_quiet() {
        // Three tenths in pieces, too few for an opening. The listener goes bad two seconds later, or in the middle of a quiet minute.
        let ours = |tenth: u64| if (200..203).contains(&tenth) { Pieces } else { Whole };
        let bad = |table| [Table { alone: 225, ..table }, Table { dies: 225, ..table }, Table { theirs: &|number, tenth| if number == 1 && tenth >= 225 { Pieces } else { Whole }, ..table }];
        for speaks in [&|_| true, &|tenth: u64| tenth % 8 < 5] as [&dyn Fn(u64) -> bool; 2] {
            for table in bad(Table { speaks, ours: &ours, ..ALL_WHOLE }) {
                let (there, opened) = table.plays(950);
                assert!(there.len() == 1 && opened.is_empty() && (224..=244).contains(&there[0].1), "{there:?}, {opened:?}");
            }
        }
        // Also one that was good for twenty seconds: a moment between two words is no quiet.
        let words = Table { speaks: &|tenth| tenth % 8 < 5, ours: &ours, ..ALL_WHOLE };
        for table in (400..408).flat_map(|at| [Table { alone: at, ..words }, Table { dies: at, ..words }]) {
            let (there, opened) = table.plays(950);
            assert!(there.len() == 1 && opened.is_empty() && (399..=420).contains(&there[0].1), "{there:?}, {opened:?}");
        }
        // In a quiet nothing says that the recording still lives. One in pieces shows it only when they speak.
        for table in &bad(Table { speaks: &|tenth| !(210..800).contains(&tenth), ours: &ours, ..ALL_WHOLE })[..2] {
            let (there, opened) = table.plays(1_200);
            assert!(there.len() == 2 && opened.is_empty() && there[1].0 <= 236 && (1_050..1_100).contains(&there[1].1), "{there:?}, {opened:?}");
        }
        // The next pieces get another one in the same moment.
        let (there, _) = Table { ours: &|tenth| if (200..203).contains(&tenth) || tenth == 228 { Pieces } else { Whole }, alone: 225, ..ALL_WHOLE }.plays(300);
        assert_eq!((there.len(), there[0].0, there[1].0), (2, 200, 228), "{there:?}");
    }

    #[test]
    fn bad_listeners_come_ever_more_seldom_until_something_new_happens() {
        let apart = |there: &[(u64, u64)]| there.windows(2).map(|two| two[1].0 - two[0].0).collect::<Vec<_>>();
        // Everything is in pieces.
        let all = Table { ours: &|tenth| if tenth >= 200 { Pieces } else { Whole }, theirs: &|_, _| Pieces, ..ALL_WHOLE };
        let (there, opened) = all.plays(1_600);
        assert!(opened.is_empty() && matches!(apart(&there)[..], [30..=32, 100..=102, 300..=302, 300..=302, ..]), "{there:?}");
        // The side was whole for a minute; a stop.
        let from = |there: &[(u64, u64)], tenth: u64| apart(&there.iter().filter(|(from, _)| *from >= tenth).copied().collect::<Vec<_>>());
        let (there, _) = Table { ours: &|tenth| if tenth >= 200 && !(1_000..1_600).contains(&tenth) { Pieces } else { Whole }, ..all }.plays(1_800);
        assert!(matches!(from(&there, 1_600)[..], [30..=32, 100..=102, ..]), "{there:?}");
        let (there, _) = Table { stop: 1_500, ..all }.plays(1_700);
        assert!(matches!(from(&there, 1_501)[..], [30..=32, 100..=102, ..]), "{there:?}");
        // An opening that a good one brought, and that did not help.
        let (there, opened) = Table { theirs: &|number, _| if number == 4 { Whole } else { Pieces }, ..all }.plays(900);
        assert!(opened.len() == 1 && matches!(from(&there, opened[0])[..], [30..=32, 100..=102, ..]), "{there:?}, {opened:?}");
    }

    #[test]
    fn when_no_listener_is_left_a_side_that_turns_to_nothing_waits_for_the_next_one_and_another_device_does_not() {
        // Each listener goes bad, and the next pieces want another one: after the new stream's own one and four more none is left.
        let pieces = |tenth: u64| if tenth < 400 && tenth % 20 < 5 { Pieces } else { Whole };
        let bad = |_: u64, tenth: u64| if tenth < 402 { Pieces } else { Whole };
        let (there, _) = Table { ours: &pieces, theirs: &bad, ..ALL_WHOLE }.plays(400);
        assert_eq!(there.iter().map(|(from, _)| *from).collect::<Vec<_>>(), [1, 20, 40, 60, 80, 320]);
        // Three tenths in pieces that turn to nothing. One comes back each half a minute.
        for turns in [130, 200, 280] {
            let ours = |tenth: u64| if tenth < turns { pieces(tenth) } else if tenth < turns + 3 { Pieces } else { Zeros };
            let (there, opened) = Table { ours: &ours, theirs: &|_, tenth| if tenth < 130 { Pieces } else { Whole }, ..ALL_WHOLE }.plays(700);
            assert!((turns..turns + 320).contains(&opened[0]), "{turns}: {there:?}, {opened:?}");
        }
        // The other device's first tap is broken, and its listener is there as soon as ever.
        let ours = |tenth: u64| if tenth < 150 { pieces(tenth) } else { Zeros };
        let (there, opened) = Table { ours: &ours, theirs: &|_, tenth| if tenth < 150 { Pieces } else { Whole }, device: 150, ..ALL_WHOLE }.plays(300);
        // Openings have three seconds between them, and a new device's first sound has two.
        assert!(there.iter().any(|(from, _)| (150..155).contains(from)) && opened[0] == 200, "{there:?}, {opened:?}");
    }

    #[test]
    fn a_listener_that_came_for_a_new_stream_goes_when_the_side_is_heard() {
        // Pieces, and a second later another device that is silent at first, because nobody speaks.
        let table = Table { speaks: &|tenth| !(210..250).contains(&tenth), ours: &|tenth| if (200..203).contains(&tenth) { Pieces } else { Whole }, device: 210, ..ALL_WHOLE };
        let (there, opened) = table.plays(400);
        assert!(opened.is_empty() && there.len() == 2 && there[1].1 < 256, "{there:?}, {opened:?}");
    }

    #[test]
    fn a_good_listener_stays_through_an_hour_of_quiet_and_goes_when_they_were_heard_for_half_a_minute() {
        let hour = Table { speaks: &|tenth| !(240..36_240).contains(&tenth), ours: &|tenth| if (200..203).contains(&tenth) { Pieces } else { Whole }, ..ALL_WHOLE };
        let (there, opened) = hour.plays(37_000);
        assert!(there.len() == 1 && opened.is_empty() && (36_490..36_510).contains(&there[0].1), "{there:?}, {opened:?}");
        // The recording dies in it, and nothing but their next words can show that.
        let (_, opened) = Table { ours: &|tenth| if (200..203).contains(&tenth) { Pieces } else if tenth < 9_000 { Whole } else { Zeros }, ..hour }.plays(36_300);
        assert!((36_240..36_250).contains(&opened[0]), "{opened:?}");
    }

    #[test]
    fn what_did_not_help_once_is_forgotten_when_the_other_side_was_heard() {
        let mut mac = Mac::new();
        mac.step(Some(Zeros), Speak);
        for _ in 0..300 {
            mac.step(None, Speak);
            mac.tap = Zeros;
        }
        assert!(mac.opened.len() >= 2);
        mac.tap = Whole;
        mac.steps(600, Speak);
        // Another device, and a stop just while it opens.
        let opened = mac.opened.len();
        mac.mending.new_stream(false, after(mac.t0, mac.tenth * 100));
        (mac.counted, mac.tap) = (Counted::default(), Zeros);
        mac.steps(60, Speak);
        assert_eq!(mac.opened.len(), opened + 1, "after three seconds, and two for the first sound of the usual way");
    }

    #[test]
    fn a_side_that_comes_back_by_itself_while_the_next_opening_waits_stays_as_it_is() {
        let mut mac = Mac::new();
        mac.step(Some(Zeros), Speak);
        for _ in 0..60 {
            mac.step(None, Speak);
            mac.tap = Zeros;
        }
        mac.tap = Whole;
        mac.steps(3_000, Speak);
        assert_eq!((mac.opened.len(), mac.mending.listener()), (1, None));
    }

    #[test]
    fn a_new_stream_is_watched_too_and_a_healthy_one_costs_nothing() {
        for (tap, opened) in [(Whole, 0), (Zeros, 1), (Pieces, 1)] {
            let mut mac = Mac::new();
            mac.mending.new_stream(false, mac.t0);
            mac.tap = tap;
            mac.steps(600, Speak);
            assert_eq!((mac.opened.len(), mac.listeners), (opened, opened as u64), "{tap:?}");
        }
    }

    #[test]
    fn a_recording_without_a_listener_is_never_touched() {
        for listens in [Listens::NeverAnswers, Listens::IsMute] {
            for tap in [Whole, Zeros, Pieces] {
                for they in [Speak, AreQuiet, Click] {
                    for every in [u64::MAX, 600, 50, 3] {
                        let mut mac = Mac::new();
                        mac.listens = listens;
                        (0..6_000).for_each(|tenth| mac.step((tenth % every == 0).then_some(tap), they));
                        assert_eq!((mac.opened, mac.lost[0]), (vec![], 0), "{listens:?}, {tap:?}, {they:?}, a stop every {every} tenths");
                    }
                }
            }
        }
    }

    #[test]
    fn another_listener_is_tried_after_10_and_then_every_30_seconds_and_heals_it() {
        for listens in [Listens::NeverAnswers, Listens::IsMute] {
            let mut mac = Mac::new();
            mac.listens = listens;
            mac.step(Some(Zeros), Speak);
            let mut asked = Vec::new();
            while mac.tenth < 1_200 {
                let before = mac.listeners;
                mac.step(None, Speak);
                asked.extend((mac.listeners != before).then_some(mac.tenth));
            }
            let apart: Vec<u64> = asked.windows(2).map(|two| two[1] - two[0]).collect();
            assert_eq!(apart, [100, 300, 300, 300], "{listens:?}");
            mac.listens = Listens::Well;
            mac.steps(600, Speak);
            assert_eq!((mac.opened.len(), mac.mending.listener()), (1, None), "{listens:?}");
        }
    }

    #[test]
    fn a_listener_that_needs_long_is_waited_for() {
        for tenths in [30, 50, 90] {
            for (tap, opened) in [(Whole, 0), (Zeros, 1)] {
                let mut mac = Mac::new();
                mac.listens = Listens::After(tenths);
                mac.step(Some(tap), AreQuiet);
                mac.steps(3, AreQuiet).steps(600, Speak);
                assert_eq!((mac.opened.len(), mac.lost[0]), (opened, 2 * opened as u64), "{tenths} tenths, {tap:?}");
                assert!(mac.at().iter().all(|at| *at <= tenths + 10), "{:?}", mac.at());
            }
        }
    }

    #[test]
    fn a_stream_in_the_usual_way_has_two_seconds_for_its_first_sound_and_a_quick_one_does_not() {
        // The other side speaks from the fifth second on. The recording's own sound comes so many tenths after the listener's.
        let opened = |quickly, later: u64, first_block: u64| {
            let (mut mending, t0) = (Mending::default(), Instant::now());
            mending.new_stream(quickly, t0);
            (1..300).any(|tenth: u64| {
                let of = |from: u64, first: u64| Counted { brought_ms: tenth.saturating_sub(first) * 100, clear_ms: tenth.saturating_sub(from) * 100, lasting_ms: tenth.saturating_sub(from) * 100, first_ns: u64::from(tenth > first), ..Counted::default() };
                mending.look(of(50 + later, first_block), Some(of(50, 0)), after(t0, tenth * 100)).is_some()
            })
        };
        assert_eq!([3, 10, 19, 25, 1_000].map(|later| opened(false, later, 0)), [false, false, false, true, true]);
        assert_eq!([1, 4, 6].map(|later| opened(true, later, 0)), [false, false, true]);
        // A headset whose device needs long for its first block.
        assert_eq!([100, 1_000].map(|first| opened(false, first - 50, first)), [false, false], "nothing is judged before that");
        assert!(opened(false, 1_000, 100), "and then it is");
    }

    #[test]
    fn once_heard_a_new_stream_is_like_any_other() {
        let mut mac = Mac::new();
        mac.mending.new_stream(false, mac.t0);
        mac.steps(100, Speak).step(Some(Zeros), Speak);
        let stopped = mac.tenth;
        mac.steps(100, Speak);
        assert_eq!(mac.at(), [stopped + 11]);
    }

    #[test]
    fn no_stop_is_swallowed() {
        // Whole blocks, and a second stop before the next look, long after the first one of the row.
        let mut mac = Mac::new();
        (0..15).for_each(|_| mac.step(Some(Whole), Speak));
        mac.counted.clear_ms += 90;
        mac.step(Some(Zeros), Speak);
        mac.steps(100, Speak);
        assert_eq!(mac.opened.len(), 1);
        // Two stops a second break each listener too: our user is not cut for nothing, and it is healed when they end.
        let mut mac = Mac::new();
        (0..600).for_each(|tenth| mac.step((tenth % 5 == 0).then_some(Zeros), Speak));
        assert!(mac.opened.is_empty(), "{:?}", mac.at());
        mac.steps(600, Speak);
        assert!(mac.at().len() == 1 && mac.at()[0] < 640, "{:?}", mac.at());
    }

    /// Half an hour with a stop every so many tenths, each of which breaks the tap: for how much of the time our user, and of the
    /// time they speak the other side, is lost, in percent.
    fn lost(every: u64, tap: Tap, they: impl Fn(u64) -> They) -> [f64; 2] {
        let mut mac = Mac::new();
        let (all, mut spoken) = (18_000, 0);
        for tenth in 1..=all {
            spoken += u64::from(they(tenth) == Speak);
            mac.step((tenth % every == 0).then_some(tap), they(tenth));
        }
        [mac.lost[0] as f64 * 100.0 / all as f64, mac.lost[1] as f64 * 100.0 / spoken as f64]
    }

    #[test]
    fn a_mac_that_stops_often_loses_little_of_the_microphone_for_the_other_side() {
        // Without an opening the other side is lost from the first stop on, and the microphone never.
        let turns = |tenth: u64| if tenth % 80 < 40 { Speak } else { AreQuiet };
        for (every, at_most) in [(600, [0.4, 2.3]), (200, [1.1, 7.0]), (50, [4.1, 28.0]), (20, [6.5, 87.0]), (10, [0.8, 100.0])] {
            let (zeros, pieces, in_turns) = (lost(every, Zeros, |_| Speak), lost(every, Pieces, |_| Speak), lost(every, Zeros, turns));
            println!("a stop every {:>2} s: microphone {:.1} %; other side {:.1} % (zeros), {:.1} % (pieces), {:.1} % (zeros, both speak in turns)", every / 10, zeros[0], zeros[1], pieces[1], in_turns[1]);
            assert!([zeros, pieces, in_turns].iter().all(|lost| lost[0] <= at_most[0]), "every {every}: microphone");
            assert!(zeros[1] <= at_most[1] && pieces[1] <= at_most[1], "every {every}: {zeros:?} {pieces:?}");
        }
    }

    /// Somebody who speaks 300 ms of every 400, as whole blocks at 48 kHz from this block on.
    fn speech(block: usize) -> Vec<f32> {
        (0..BLOCK).map(|n| block * BLOCK + n).map(|n| if n % 19_200 < 14_400 { 0.3 * (n as f32 * 0.0576).sin() } else { 0.0 }).collect()
    }

    /// What a broken tap makes of a block: these frames of it, the rest is zeros.
    fn piece(block: Vec<f32>, from: usize, to: usize) -> Vec<f32> {
        block.into_iter().enumerate().map(|(n, sample)| if (from..to).contains(&n) { sample } else { 0.0 }).collect()
    }

    /// Looks ten times a second at a recording of real blocks, with a healthy listener beside it as soon as one is wanted.
    /// `tap`: what the recording's tap makes of block n. The look at which it opens anew.
    fn opens(mending: &mut Mending, seconds: usize, tap: impl Fn(usize) -> Vec<f32>) -> Option<usize> {
        let (ours, t0) = (Counts::new(RATE), Instant::now());
        let mut beside: Option<(u64, Counts)> = None;
        let mut block = 0;
        for look in 1..=seconds * 10 {
            while block * BLOCK < look * 4_800 {
                let ts_ns = 1 + (block * BLOCK) as u64 * 1_000_000_000 / u64::from(RATE);
                ours.block(Some((block * BLOCK) as f64), ts_ns, BLOCK, &tap(block));
                if let Some((_, theirs)) = &beside {
                    theirs.block(Some((block * BLOCK) as f64), ts_ns, BLOCK, &speech(block));
                }
                block += 1;
            }
            let theirs = beside.as_ref().map(|(_, counts)| counts.so_far());
            if mending.look(ours.so_far(), theirs, after(t0, look as u64 * 100)).is_some() {
                return Some(look);
            }
            if beside.as_ref().map(|(number, _)| *number) != mending.listener() {
                beside = mending.listener().map(|number| (number, Counts::new(RATE)));
            }
        }
        None
    }

    #[test]
    fn a_side_that_comes_in_pieces_is_found_without_a_stop_too() {
        // Measured on macOS 26.7.3 (real-46, 149.4 min): 19 seconds of 70 frames from the middle of each block's beginning.
        let look = opens(&mut Mending::default(), 30, |n| if n < 940 { speech(n) } else { piece(speech(n), 13, 87) });
        // It breaks at 10.03 s, and from 10.3 to 10.4 s they pause. Without the pieces it would be 0.4 s later.
        assert!(look.is_some_and(|look| (101..=107).contains(&look)), "{look:?}");
        assert_eq!(opens(&mut Mending::default(), 60, speech), None, "a healthy one is left alone");
    }

    #[test]
    fn a_new_stream_that_begins_in_pieces_has_the_time_that_every_new_one_has() {
        let begins = |blocks: usize, from: usize, to: usize| {
            let mut mending = Mending::default();
            mending.new_stream(false, Instant::now());
            opens(&mut mending, 20, move |n| if n < blocks { piece(speech(n), from, to) } else { speech(n) })
        };
        assert_eq!(begins(140, 13, 87), None, "whole after a second and a half");
        let (pieces, zeros) = (begins(usize::MAX, 13, 87), begins(usize::MAX, 0, 0));
        assert!(pieces.is_some_and(|look| look > 20) && pieces == zeros, "as one that brings nothing: {pieces:?}, {zeros:?}");
    }

    #[test]
    fn a_side_is_not_whole_as_long_as_it_comes_in_pieces() {
        // A stop, and then again and again a quarter of a second whole and a tenth in pieces.
        let (ours, mut mending, t0) = (Counts::new(RATE), Mending::default(), Instant::now());
        ours.stops.store(1, Ordering::Relaxed);
        let tone = |_| tone(0, BLOCK);
        for look in 0..100 {
            (0..9).for_each(|n| ours.block(None, 1 + look * 100_000_000 + n, BLOCK, &if look % 4 == 3 { piece(tone(0), 13, 87) } else { tone(0) }));
            mending.look(ours.so_far(), None, after(t0, look * 100));
            assert!(look < 4 || mending.listener().is_some(), "look {look}");
        }
    }

    /// The longest stretch, in ms, that this sound has the same part of its blocks empty. 0: never for long enough.
    fn broken_ms(rate: u32, blocks: usize, block: impl Fn(usize) -> Vec<f32>) -> u64 {
        let (counts, ns) = (Counts::new(rate), |n: usize| 1 + (n * BLOCK) as u64 * 1_000_000_000 / u64::from(rate));
        (0..blocks).map(|n| {
            counts.block(None, ns(n), BLOCK, &block(n));
            let so_far = counts.so_far();
            so_far.broken_to_ns.saturating_sub(so_far.broken_from_ns) / 1_000_000
        }).max().unwrap_or(0)
    }

    #[test]
    fn the_same_part_of_many_blocks_is_empty_only_behind_a_broken_tap() {
        // As measured: the place moves by a few frames.
        let measured = [(13, 87), (14, 85), (23, 76), (21, 79), (16, 85), (22, 78), (35, 70), (12, 88)];
        let pieces = |n: usize| piece(tone(0, BLOCK), measured[n % 8].0, measured[n % 8].1);
        assert_eq!((broken_ms(RATE, 7, pieces), broken_ms(RATE, 8, pieces), broken_ms(RATE, 1_870, pieces)), (0, 85, 19_946));
        assert!([(0, 299), (12, 112), (200, 300), (440, 512)].iter().all(|(from, to)| broken_ms(RATE, 8, |_| tone(*from, *to)) == 85));
        // A headset in a call has blocks of 32 ms: a short word that is cut on both sides is no row.
        assert_eq!((broken_ms(16_000, 3, |_| tone(13, 87)), broken_ms(16_000, 4, |_| tone(13, 87))), (0, 128));
        // Each other block whole, or each fifth silent.
        assert_eq!(broken_ms(RATE, 400, |n| if n % 2 == 0 { tone(13, 87) } else { tone(0, BLOCK) }), 0);
        assert_eq!(broken_ms(RATE, 400, |n| if n % 5 < 4 { tone(13, 87) } else { tone(0, 0) }), 0);
    }

    #[test]
    fn a_stretch_in_pieces_goes_on_over_a_pause_at_the_same_place_only() {
        // 20 blocks, a pause of so many, 20 blocks at this place.
        let two = |pause: usize, from: usize, to: usize, between: usize| broken_ms(RATE, 40 + pause, |n| if n < 20 { tone(13, 87) } else if n < 20 + pause { tone(0, between) } else { tone(from, to) });
        let one = broken_ms(RATE, 20, |_| tone(13, 87));
        assert_eq!((one, two(30, 21, 79, 0)), (213, 746), "over a pause");
        assert_eq!(two(200, 21, 79, 0), one, "not over a long one");
        assert_eq!(two(30, 200, 512, 0), one, "not at another place");
        assert_eq!(two(30, 21, 79, BLOCK), one, "not when it was whole in between");
        assert_eq!(two(27, 21, 79, BLOCK), 714, "but over a whole moment");
    }

    #[test]
    fn a_sound_that_begins_or_ends_in_a_whole_moment_does_not_end_a_stretch() {
        // 20 blocks in pieces, so many that have sound in the empty part, some whole ones, and 20 in pieces again.
        let stretch = |edges: usize, whole: usize| broken_ms(RATE, 40 + edges + whole, |n| if n < 20 || n >= 20 + edges + whole { tone(13, 87) } else if n < 20 + edges { tone(200, BLOCK) } else { tone(0, BLOCK) });
        assert_eq!([(1, 0), (1, 8), (2, 8)].map(|(edges, whole)| stretch(edges, whole)), [437, 522, 533]);
        assert_eq!([stretch(3, 0), stretch(3, 8)], [213; 2], "a sound whose gaps wander");
        // A word that begins at the end of a piece leaves more of the block empty before it than after it: from the 7th to the 35th.
        assert_eq!(broken_ms(RATE, 40, |n| if n % 10 == 5 { tone(280, 300) } else { tone(200, 300) }), 309);
    }

    #[test]
    fn a_side_in_pieces_is_whole_after_300_ms_of_clear_sound() {
        let counts = Counts::new(RATE);
        let bring = |blocks: usize, block: &[f32]| {
            (0..blocks).for_each(|_| counts.block(None, 1, BLOCK, block));
            (counts.so_far().is_in_pieces(), counts.so_far().since_pieces_ms)
        };
        assert_eq!(bring(3, &tone(0, BLOCK)), (false, 32), "it never was in pieces");
        assert_eq!(bring(7, &tone(13, 87)), (false, 32), "not yet");
        assert_eq!(bring(1, &tone(13, 87)), (true, 0));
        assert_eq!(bring(20, &tone(0, BLOCK)), (true, 213));
        assert_eq!(bring(500, &tone(0, 0)), (true, 213), "a pause makes nothing whole");
        assert_eq!(bring(8, &tone(13, 87)), (true, 0), "from the beginning again");
        assert_eq!([bring(28, &tone(0, BLOCK)), bring(1, &tone(0, BLOCK))], [(true, 298), (false, 309)]);
    }

    #[test]
    fn what_one_healthy_tap_counts_for_sure_another_one_has_too() {
        // The same sounds in blocks that begin elsewhere: never more than a rounding ahead, however long it goes on.
        for (shape, rate) in ["short sounds", "one every 128 ms", "clicks", "words", "one short word now and then"].iter().flat_map(|shape| [(shape, 48_000), (shape, 16_000)]) {
            for seed in 1..=4 {
                let sound = sound(shape, rate, seed);
                let from = |begins: usize| {
                    let counts = Counts::new(rate as u32);
                    sound[begins..].as_chunks::<BLOCK>().0.iter().for_each(|block| counts.block(None, 1, BLOCK, block));
                    counts.so_far()
                };
                let (one, none) = (from(0), Counted::default());
                for begins in [1, 97, 256, 300, 511] {
                    let other = from(begins);
                    assert!(one.behind_ms(&none, &other, &none).max(other.behind_ms(&none, &one, &none)) <= 1, "{shape} at {rate}, {seed}, {begins}");
                }
            }
        }
    }

    #[test]
    fn a_healthy_side_that_looks_like_pieces_is_never_opened_anew_however_far_the_two_taps_are_out_of_step() {
        // A tone that is switched on and off in step with the blocks or nearly so, then the same tone whole, and so on.
        // Beside it is one listener that stays, or a new one after each whole moment.
        let (mut asked, mut beside_it) = (0, 0);
        let tone: Vec<f32> = (0..21 * RATE as usize).map(|at| 0.3 * (at as f32 * 0.0576).sin()).collect();
        for (on, off) in [(256, 256), (100, 400), (100, 420), (240, 260), (32, 480), (300, 724)] {
            for (pulsed, whole) in [(1_000, 2_000), (3_000, 3_000), (1_000, 250), (200, 200)] {
                // The sound of a tap that is as late as can be, and one that is less late begins further on in it.
                let mut sound = vec![0.0; 21 * RATE as usize];
                for (at, sample) in sound[250 * 48 + 217..].iter_mut().enumerate() {
                    if at % (on + off) < on || at / 48 % (pulsed + whole) >= pulsed {
                        *sample = tone[at];
                    }
                }
                let sound = [0, 100, 200, 250].map(|late| {
                    let blocks = sound[(250 - late) * 48..].as_chunks::<BLOCK>().0;
                    // The recording is never opened anew, so what it counts is the same beside every listener.
                    let counts = Counts::new(RATE);
                    let mut block = 0;
                    let counted: Vec<Counted> = (1..=200).map(|look| {
                        while block * BLOCK < look * 4_800 {
                            counts.block(None, 1 + (block * BLOCK) as u64 * 1_000_000_000 / u64::from(RATE), BLOCK, &blocks[block]);
                            block += 1;
                        }
                        counts.so_far()
                    }).collect();
                    (late, blocks, counted)
                });
                for (ours_late, theirs_late, stays) in [(0, 0), (100, 0), (200, 0), (250, 0), (0, 250)].into_iter().flat_map(|(ours, theirs)| [(ours, theirs, false), (ours, theirs, true)]) {
                    let of = |late: usize| sound.iter().find(|(of, ..)| *of == late).unwrap();
                    let ((_, _, ours), (_, blocks, _)) = (of(ours_late), of(theirs_late));
                    let (mut mending, t0) = (Mending::default(), Instant::now());
                    mending.new_stream(false, t0);
                    let (mut beside, mut block): (Option<(u64, Counts)>, usize) = (None, 0);
                    for look in 1..=200 {
                        while block * BLOCK < look * 4_800 {
                            beside.iter().for_each(|(_, theirs)| theirs.block(None, 1 + (block * BLOCK) as u64 * 1_000_000_000 / u64::from(RATE), BLOCK, &blocks[block]));
                            block += 1;
                        }
                        if !stays && mending.heard_ms >= WHOLE_MS {
                            (mending.state, mending.full_at) = (State::Whole, None);
                        }
                        let broken = mending.look(ours[look - 1], beside.as_ref().map(|(_, theirs)| theirs.so_far()), after(t0, look as u64 * 100));
                        assert_eq!(broken, None, "{on} and {off}, {pulsed} ms and then {whole} ms whole, {ours_late} and {theirs_late} ms late, it stays: {stays}, look {look}");
                        beside_it += u64::from(stays && beside.is_some());
                        if beside.as_ref().map(|(number, _)| *number) != mending.listener() {
                            asked += u64::from(!stays && mending.listener().is_some());
                            beside = mending.listener().map(|number| (number, Counts::new(RATE)));
                        }
                    }
                }
            }
        }
        assert!(asked > 500 && beside_it > 15_000, "a listener was there: {asked} of them, and {beside_it} looks of 24,000 with one that stays");
    }

    #[test]
    fn a_recording_whose_blocks_do_not_come_is_behind_and_misses_nothing() {
        // In step with the blocks for a second, then whole. The recording's blocks stay away for so long, and then all of them come.
        for away in [0, 3, 10, 40] {
            let (mut mending, t0) = (Mending::default(), Instant::now());
            let of = |tenth: u64| {
                let whole = tenth.saturating_sub(20) * 100;
                let (from, to) = if tenth > 10 { (1_000_000_000, tenth.min(20) * 100_000_000) } else { (0, 0) };
                Counted { first_ns: 1, brought_ms: tenth * 100, clear_ms: whole, sure_ms: whole, lasting_ms: whole, since_pieces_ms: whole, broken_from_ns: from, broken_to_ns: to, ..Counted::default() }
            };
            for tenth in 1..100_u64 {
                let ours = of(if (21..21 + away).contains(&tenth) { 21 } else { tenth });
                let beside = mending.listener().map(|_| of(tenth));
                assert_eq!(mending.look(ours, beside, after(t0, tenth * 100)), None, "away for {away} tenths, look {tenth}");
            }
        }
    }

    #[test]
    fn pieces_right_after_a_stop_wait_until_the_mac_has_settled() {
        // A listener that opens while the sound stands still again and again would be broken itself.
        let (mut mending, t0) = (Mending::default(), Instant::now());
        for look in 0..8_u64 {
            let counted = Counted { stops: 1 + look.min(3), stop_ms: 40, first_ns: 1, brought_ms: look * 50, in_pieces_ms: look * 50, broken_from_ns: 1, broken_to_ns: 100 + look, ..Counted::default() };
            mending.look(counted, None, after(t0, look * 50));
            assert_eq!(mending.listener().is_some(), look >= 5, "look {look}, the last stop was at 3");
        }
    }

    #[test]
    fn whole_blocks_among_the_pieces_do_not_keep_a_side_from_being_opened_anew() {
        // From 10.03 s on, so many blocks of ten are whole. The listener is whole.
        let opened = |whole: usize| opens(&mut Mending::default(), 20, |n| if n >= 940 && n % 10 >= whole { piece(tone(0, BLOCK), 13, 87) } else { tone(0, BLOCK) });
        assert!([0, 1, 2].iter().all(|whole| opened(*whole).is_some_and(|look| look < 110)), "{:?}", [0, 1, 2].map(opened));
    }

    #[test]
    fn no_healthy_sound_has_the_same_part_empty_for_a_second() {
        // Buzzers: so many frames of sound, so many without, on and on.
        for (on, off) in [(480, 480), (240, 240), (100, 400), (100, 300), (100, 420), (60, 440), (60, 700), (960, 960), (300, 200), (20, 230)] {
            let buzz = |n: usize| tone(0, BLOCK).iter().enumerate().map(|(at, sample)| if (n * BLOCK + at) % (on + off) < on { *sample } else { 0.0 }).collect();
            let ms = broken_ms(RATE, 4_000, buzz);
            assert!(ms < 500, "{on} and {off}: {ms} ms");
        }
        for (shape, rate) in ["short sounds", "one every 128 ms", "clicks", "words", "one short word now and then", "noise at the level of nothing"].iter().flat_map(|shape| [(shape, 48_000), (shape, 16_000)]) {
            for seed in 1..=10 {
                let sound = sound(shape, rate, seed);
                let ms = broken_ms(rate as u32, sound.len() / BLOCK, |n| sound[n * BLOCK..][..BLOCK].to_vec());
                assert!(ms < 500, "{shape} at {rate}, {seed}: {ms} ms");
            }
        }
    }

    #[test]
    fn each_opening_has_one_line_in_the_log() {
        let (mut mending, second) = (Mending::default(), 1_000_000_000);
        assert_eq!(mending.log_line(Counted { first_ns: second, ..Counted::default() }), None);
        mending.look(Counted { stops: 1, stop_ms: 400, ..Counted::default() }, None, Instant::now());
        assert_eq!(mending.log_line(Counted::default()).unwrap(), "the system's sound stood still for 400 ms");
        mending.opens_anew(Broken { in_pieces: true }, Counted { last_ns: 5 * second, ..Counted::default() });
        mending.new_stream(true, Instant::now());
        assert_eq!(mending.log_line(Counted::default()), None, "the new one has brought nothing yet");
        let new = Counted { first_ns: 5 * second + 123_456_789, ..Counted::default() };
        assert_eq!(mending.log_line(new).unwrap(), "the system's sound had stood still for 400 ms, the other side came in pieces, and a second tap heard it: opened anew, nothing was recorded for 123 ms");
        assert_eq!(mending.log_line(new), None);
        mending.opens_anew(Broken { in_pieces: false }, Counted::default());
        assert_eq!(mending.log_line(new).unwrap(), "the last opening had not helped, the other side came as nothing but silence, and a second tap heard it: opened anew", "the old stream brought nothing");
        // Another device, and the stop before it is no reason any more.
        let mut mending = Mending::default();
        mending.look(Counted { stops: 1, stop_ms: 400, ..Counted::default() }, None, Instant::now());
        mending.log_line(Counted::default());
        mending.new_stream(false, Instant::now());
        mending.opens_anew(Broken { in_pieces: false }, Counted::default());
        assert_eq!(mending.log_line(new).unwrap(), "in a new stream, the other side came as nothing but silence, and a second tap heard it: opened anew");
    }

    const MADE_UP_CALLS: u64 = 40;
    /// And these with a torn side: it healed while the listener still proved it, a listener was there for something else, and two
    /// had a pause inside the hole.
    const FOUND_TORN: [u64; 4] = [1_164, 1_090, 1_601, 1_610];
    /// And these: in each of them something was wrong once.
    const FOUND: [u64; 76] = [
        22, 43, 46, 61, 81, 82, 123, 128, 130, 141, 142, 150, 179, 195, 226, 227, 231, 268, 273, 274, 284, 308, 370, 402, 406, 414, 418,
        462, 547, 627, 753, 755, 772, 825, 897, 934, 950, 1009, 1106, 1115, 1172, 1423, 1435, 1438, 1509, 1559, 1640, 1981, 1992, 2053,
        2088, 2204, 2281, 2584, 2632, 2693, 2903, 3012, 3142, 3422, 3656, 3703, 3713, 3922, 4124, 4286, 4372, 4578, 5010, 5279, 5527, 6779,
        7048, 7758, 9461, 9551,
    ];

    use super::super::missing_sound::{Hole, MissingSound};

    /// Dice that fall the same way each time.
    struct Dice(u64);

    impl Dice {
        fn below(&mut self, sides: u64) -> u64 {
            self.0 = self.0.wrapping_mul(6_364_136_223_846_793_005).wrapping_add(1_442_695_040_888_963_407);
            (self.0 >> 33) % sides
        }

        fn between(&mut self, from: u64, to: u64) -> u64 {
            from + self.below(to - from)
        }

        fn one_in(&mut self, sides: u64) -> bool {
            self.below(sides) == 0
        }

        fn breaks(&mut self) -> Tap {
            if self.one_in(2) { Zeros } else { Pieces }
        }
    }

    /// The frames of a block in a made-up call, at 3 kHz: as long as a real block, and much cheaper to count.
    const FEW: usize = 32;

    /// One tap of a made-up call.
    struct Side {
        counts: Counts,
        tap: Tap,
        /// Its first block comes at this ms, and so does the next one after a stop; the sound in it is so many ms old.
        begins: u64,
        late: u64,
    }

    impl Side {
        fn new(tap: Tap, begins: u64, late: u64) -> Self {
            Self { counts: Counts::new(3_000), tap, begins, late }
        }

        /// The block from this frame on: in so many frames of it somebody spoke.
        fn brings(&mut self, frame: usize, voice: &[bool], tap: Tap) -> u64 {
            let (mut block, mut spoken) = ([0.0; FEW], 0);
            for (n, sample) in block.iter_mut().enumerate() {
                let speaks = ((frame + n) as u64 / 3).checked_sub(self.late).is_some_and(|ms| voice[ms as usize]);
                spoken += u64::from(speaks);
                if speaks && (tap == Whole || tap == Pieces && (1..6).contains(&n)) {
                    *sample = 0.3;
                }
            }
            self.counts.block(Some(frame as f64), 1 + frame as u64 * 1_000_000 / 3, FEW, &block);
            spoken
        }
    }

    /// Words that the recording does not have, one loss after the other. It knows when the app can know of them too: since when there
    /// was a sign, or a good listener.
    #[derive(Default)]
    struct Losses {
        /// When, and how many ms.
        words: Vec<(u64, u64)>,
        known: Option<u64>,
        /// The last stretch in pieces that the app can see, the blocks of its last word, and the first stretch that was long enough.
        pieces: Option<(u64, u64)>,
        row: u64,
        proven: Option<u64>,
        /// These have to be marked.
        all: Vec<Vec<(u64, u64)>>,
    }

    impl Losses {
        fn has(&mut self, at: u64, ms: u64, is_known: Option<u64>, in_pieces: bool) {
            self.words.push((at, ms));
            self.known = self.known.or(is_known);
            self.row = if in_pieces && ms >= FEW as u64 / 3 { self.row + 1 } else { 0 };
            // Whole moments in a word may hide them.
            if self.row >= 12 {
                let from = self.pieces.filter(|(_, last)| at <= last + 1_500).map_or(at - 120, |(from, _)| from);
                self.pieces = Some((from, at));
                self.proven = self.proven.or((at - from >= 1_500).then_some(from));
            }
        }

        /// A sign came.
        fn is_known(&mut self, at: u64) {
            self.known = self.known.or((!self.words.is_empty()).then_some(at));
        }

        /// It is over. It is proven by an opening, or by a second and a half in pieces.
        fn ends(&mut self, is_opened: bool) {
            let words = std::mem::take(&mut self.words);
            let from = if is_opened { self.known } else { self.proven };
            if let Some(from) = from {
                self.all.push(words.into_iter().filter(|(at, _)| *at >= from).collect());
            }
            (self.known, self.pieces, self.row, self.proven) = (None, None, 0, None);
        }

        /// The first place where more than a second of words has no mark. Less than that is not told, and so is what stands between two
        /// pauses of two seconds.
        fn unmarked(&self, marks: &[(u64, u64)]) -> Option<String> {
            self.all.iter().find_map(|words| {
                let (mut bare, mut last, mut next) = (0, 0, 0);
                let mut from = 0;
                for &(at, ms) in words {
                    while marks.get(next).is_some_and(|(_, ends)| *ends < at) {
                        next += 1;
                    }
                    if marks.get(next).is_some_and(|(begins, _)| *begins <= at + 11) {
                        bare = 0;
                        continue;
                    }
                    if bare == 0 || at > last + 2_000 {
                        (bare, from) = (0, at);
                    }
                    (bare, last) = (bare + ms, at);
                    if bare > 1_000 {
                        let near = marks.iter().filter(|(begins, ends)| *ends + 9_000 > at && *begins < at + 60_000).collect::<Vec<_>>();
                        return Some(format!("the words from {from} on have no mark, lost from {} to {}: {near:?}", words[0].0, words[words.len() - 1].0));
                    }
                }
                None
            })
        }
    }

    /// A made-up call of so many minutes, where all that can go wrong does. What has to hold in it stands on the way. It gives back
    /// how often it was opened anew, and how many listeners there were. `small`: half of its stops are too short for one.
    /// `small`: also short jumps. `torn`: also taps that go wrong without a jump and never come in rows of pieces.
    fn made_up_call(seed: u64, minutes: u64, small: bool, torn: bool) -> Result<[usize; 2], String> {
        let (mut dice, all) = (Dice(seed.wrapping_mul(0x9e37_79b9_7f4a_7c15)), minutes * 60_000);
        // How long a stop lasts has its own: the rest of the call stays as it is.
        let mut stood = Dice(seed.wrapping_mul(0x2545_f491_4f6c_dd1d));
        let mut shape = Dice(seed.wrapping_mul(0xd6e8_feb8_6659_fd93));
        // Until then no device brings a block, also one that opens meanwhile.
        let mut still = 0;
        let mut voice = Vec::new();
        while (voice.len() as u64) < all {
            let (until, word, pause) = (voice.len() as u64 + dice.between(1_000, 20_000), dice.between(80, 500), dice.between(30, 400));
            while (voice.len() as u64) < until {
                voice.resize(voice.len() + dice.between(word / 2 + 20, word * 3 / 2 + 21) as usize, true);
                voice.resize(voice.len() + dice.between(pause / 2, pause * 3 / 2) as usize, false);
            }
            let quiet = match dice.below(40) {
                0 => dice.between(60_000, 900_000),
                1..=4 => dice.between(10_000, 90_000),
                _ => dice.between(200, 5_000),
            };
            voice.resize(voice.len() + quiet as usize, false);
        }
        let (step, first) = (dice.below(250), dice.one_in(2));
        let (ours_late, theirs_late) = if first { (step, 0) } else { (0, step) };
        let (t0, whole_moments) = (Instant::now(), dice.below(12));
        let mut mending = Mending::default();
        mending.new_stream(false, t0);
        let mut ours = Side::new(Whole, 0, ours_late);
        // The listener: its number, when it goes wrong and how, and whether it is dead.
        let mut beside: Option<(u64, Side, u64, u64, bool)> = None;
        // What happens to the recording's tap next, and when the next fault begins.
        let (mut script, mut stops, mut fault) = (VecDeque::<(u64, Tap)>::new(), VecDeque::<(u64, Option<Tap>)>::new(), dice.between(1_000, 60_000));
        // Of the time since the side was heard whole: what they said and the recording has not, all of it and while an opening was
        // possible and the app could know; and what the listeners that went wrong in it cost.
        let (mut heard, mut lost, mut late, mut excuse, mut known) = (0, 0, 0, 0, true);
        // Something else than the listener told of it. And whether only the shape of their sound did.
        let (mut has_sign, mut by_shape) = (true, false);
        let (mut frame, mut broken_to, mut stopped) = (0, 0, false);
        // How much of them was heard since the last pieces, in frames. For half a minute of that a good listener is owed when there was
        // one, whatever happens to it: until it goes wrong itself.
        let (mut spoke, mut had_pieces, mut is_owed) = (0, false, false);
        // The same since the last sign or since this listener was asked for: it may stay for so long at most.
        let mut stays = 0;
        let (mut missing, mut losses, mut holes) = (MissingSound::default(), Losses::default(), Vec::<Hole>::new());
        // Every moment that the recording does not have, and from when to when it had more than half a second in a row.
        let (mut gone, mut whole) = (Vec::<u64>::new(), Vec::<(u64, u64)>::new());
        // From when to when a listener that nothing has happened to was there and nobody made a sound. Nothing is missing there.
        let (mut quiet, mut was_hit) = (Vec::<(u64, u64)>::new(), false);
        missing.new_stream();
        // A sound shorter than a tenth of a second is nobody, for the recording and for the listener.
        let mut is_word = vec![false; voice.len()];
        for word in voice.chunk_by(|a, b| a == b).scan(0, |from, word| Some((std::mem::replace(from, *from + word.len()), word))) {
            is_word[word.0..word.0 + word.1.len()].fill(word.1[0] && word.1.len() as u64 >= LASTS_MS + 25);
        }
        // The listener went silent without a sign; it does not count as good, because it does not answer in time or a stop hit it.
        let (mut is_hidden, mut is_spoilt) = (false, false);
        // How many went wrong in a row, and what each of them may cost at most.
        let mut bad = 0;
        const COSTS: [u64; 3] = [4_000, 11_000, 31_000];
        let (mut opened, mut listeners, mut story) = (Vec::<(u64, bool)>::new(), 0, VecDeque::<String>::new());
        let mut tell = |ms: u64, what: String| {
            story.push_back(format!("{}.{:03} {what}", ms / 1_000, ms % 1_000));
            if story.len() > 2_400 {
                story.pop_front();
            }
            story.iter().cloned().collect::<Vec<_>>().join("\n")
        };
        for look in 1..=all / 100 {
            let (ms, now) = (look * 100, after(t0, look * 100));
            if ms >= fault && script.is_empty() && stops.is_empty() {
                let heals = dice.one_in(3).then(|| dice.between(200, 20_000));
                match dice.below(9) {
                    0 => stops.push_back((ms, None)),
                    1 | 2 => stops.push_back((ms, Some(dice.breaks()))),
                    3 => {
                        let mut at = ms;
                        for _ in 0..dice.between(2, 6) {
                            stops.push_back((at, dice.one_in(2).then(|| dice.breaks())));
                            at += dice.between(100, 3_000);
                        }
                    }
                    4 | 5 if torn && shape.one_in(2) => script.push_back((ms, if shape.one_in(2) { OneOf24 } else { Torn })),
                    4 | 5 => script.push_back((ms, Pieces)),
                    6 if dice.one_in(2) => script.extend([(ms, Pieces), (ms + dice.between(200, 3_000), Zeros)]),
                    6 => {
                        // Whole for a while before it turns to nothing.
                        let whole = ms + dice.between(200, 3_000);
                        let long = if dice.one_in(2) { 4_000 } else { 60_000 };
                        script.extend([(ms, Pieces), (whole, Whole), (whole + dice.between(400, long), Zeros)]);
                    }
                    7 => {
                        // Another device, and its first tap may be broken. It has two seconds more for its first sound.
                        ours = Side::new(if dice.one_in(2) { dice.breaks() } else { Whole }, (ms + dice.between(60, 900)).max(still), ours_late);
                        tell(ms, format!("another device: {:?}", ours.tap));
                        mending.new_stream(false, now);
                        missing.new_stream();
                        losses.ends(false);
                        (heard, known, has_sign, bad, broken_to, excuse) = (0, true, true, 0, 0, excuse + 3_000);
                        (had_pieces, is_owed) = (false, false);
                    }
                    _ => {
                        let (mut at, pieces, whole) = (ms, dice.between(200, 1_500), dice.between(100, 6_000));
                        for _ in 0..dice.between(2, 30) {
                            script.extend([(at, Pieces), (at + pieces, Whole)]);
                            at += pieces + whole;
                        }
                        script.push_back((at, dice.breaks()));
                    }
                }
                if let Some(after) = heals {
                    let from = script.back().map_or(ms, |(at, _)| *at).max(stops.back().map_or(ms, |(at, _)| *at));
                    script.push_back((from + after, Whole));
                }
                fault = ms + if dice.one_in(3) { dice.between(500, 10_000) } else { dice.between(10_000, 300_000) };
            }
            while let Some((_, tap)) = script.pop_front_if(|(at, _)| *at <= ms) {
                tell(ms, format!("the recording: {tap:?}"));
                // What has healed before the app could know of it tells nothing later.
                known &= !std::mem::take(&mut by_shape);
                ours.tap = tap;
            }
            while let Some((_, tap)) = stops.pop_front_if(|(at, _)| *at <= ms) {
                // No block comes meanwhile, on any device. One of more than four seconds was measured.
                let is_small = small && stood.one_in(2);
                let stands = if is_small { stood.between(1, 21) } else if stood.one_in(4) { stood.between(200, 5_000) } else { 64 };
                // The shape came after a short jump. It has its own dice too.
                let tap = if small && tap.is_some() && stood.one_in(3) { Some(OneOf24) } else { tap };
                tell(ms, format!("a stop of {stands} ms, {tap:?}"));
                still = still.max(ms + stands);
                ours.begins = ours.begins.max(still);
                ours.tap = tap.unwrap_or(ours.tap);
                (heard, stopped, known, has_sign, bad, excuse, is_owed, is_spoilt, stays) = (0, stopped || !is_small, true, true, 0, excuse + 500, false, true, 0);
                was_hit = true;
                losses.is_known(ms);
                if let Some((_, side, ..)) = beside.as_mut() {
                    let was_there = side.begins <= ms;
                    side.begins = side.begins.max(still);
                    if was_there && tap.is_some() && dice.one_in(2) {
                        tell(ms, "and the listener with it".into());
                        side.tap = dice.breaks();
                        (bad, excuse) = (1, excuse + COSTS[0]);
                        // Before its first block nothing says that it stood still too.
                        is_hidden |= side.counts.so_far().first_ns == 0;
                    }
                }
            }
            if let Some((_, side, wrong, how, dead)) = beside.as_mut().filter(|(_, _, wrong, ..)| *wrong <= ms) {
                tell(ms, format!("the listener: {}", ["stops and is silent", "is silent", "comes in pieces", "dies", "stops"][*how as usize]));
                (*wrong, side.begins) = (u64::MAX, if matches!(how, 0 | 4) { still.max(ms + 64) } else { side.begins });
                side.tap = [Zeros, Zeros, Pieces, side.tap, side.tap][*how as usize];
                *dead = *how == 3;
                (is_hidden, is_owed, is_spoilt, was_hit) = (is_hidden || *how == 1, false, true, true);
                excuse += COSTS[bad.min(2)];
                bad += 1;
            }
            // When no listener is left, the next one may not be there yet. That excuses a late repair, and no missing mark.
            let none_left = mending.full_at.is_some_and(|at| at.saturating_duration_since(now) > ONE_MORE * (IN_STORE - 1));
            let sign = if ours.tap == OneOf24 { Sign::Scraps } else { Sign::Gaps };
            let is_patient = mending.for_nothing[sign as usize].is_some_and(|(row, at)| now.saturating_duration_since(at) < FOR_NOTHING[row.min(FOR_NOTHING.len()) - 1]);
            let too_early = mending.is_too_early(now) || none_left || is_patient;
            // A good listener that is there or on its way.
            let good = beside.as_ref().filter(|(_, side, _, _, dead)| side.tap == Whole && !dead && !is_spoilt).map(|(_, side, ..)| side.begins);
            is_owed |= had_pieces && good.is_some();
            while (frame * 1_000) as u64 / 3_000 < ms {
                let at = frame as u64 / 3;
                if (at < ours.begins || ours.tap != Whole) && at >= ours.late && voice[(at - ours.late) as usize] {
                    gone.push(at);
                }
                if at >= ours.begins {
                    let tap = match ours.tap {
                        Pieces if dice.below(100) < whole_moments => Whole,
                        OneOf24 => if (frame / FEW).is_multiple_of(24) { Whole } else { Zeros },
                        Torn => if ((frame / FEW) as u64).wrapping_mul(0x9e37_79b9_7f4a_7c15) .rotate_left(24) % 10 < 4 { Pieces } else { Whole },
                        tap => tap,
                    };
                    let spoken = ours.brings(frame, &voice, tap);
                    // A block that somebody speaks in from its beginning to its end is a clear one.
                    if tap == Whole && spoken == FEW as u64 {
                        heard += 1;
                        if heard == 1 {
                            whole.push((at, u64::MAX));
                        } else if heard * FEW as u64 >= 600 * 3 && let Some((_, ends)) = whole.last_mut() {
                            *ends = at.min(*ends);
                        }
                        (spoke, stays) = (spoke + FEW, stays + FEW);
                        // After nothing at all one moment is enough for the app, beside pieces it is not.
                        if heard * FEW as u64 >= if losses.pieces.is_none() { 30 * 3 } else { 60 * 3 } && (ours.tap == Whole || losses.pieces.is_none()) {
                            losses.ends(false);
                        }
                        if heard * FEW as u64 >= 300 * 3 {
                            if lost > 0 {
                                tell(at, format!("heard again after {lost} ms without them"));
                            }
                            // One that has not answered yet goes on costing time.
                            let answers = beside.as_ref().map_or(0, |(_, side, ..)| side.begins.saturating_sub(at));
                            (lost, late, excuse, known, has_sign, bad) = (0, 0, answers.min(31_000), false, false, 0);
                        }
                        if spoke >= 29_000 * 3 {
                            (had_pieces, is_owed) = (false, false);
                        }
                    } else if tap != Whole && spoken > 0 {
                        if lost == 0 && !known && (is_owed || good.is_some()) {
                            // Nothing but the listener tells of it.
                            (known, excuse) = (true, excuse + 1_000);
                        }
                        if !known && matches!(ours.tap, OneOf24 | Torn) {
                            // Their own sound tells of it, after two seconds without them or one second of them.
                            (known, by_shape, excuse) = (true, true, excuse + 3_000);
                        }
                        (heard, lost) = (0, lost + spoken / 3);
                        // When the listener went silent without a sign and the recording is silent too, nobody can know.
                        let is_hidden = is_hidden && tap == Zeros;
                        // Of a torn side a part comes. It is opened anew before a second is missing, so there may be no mark.
                        if !is_hidden && ours.tap != Torn && is_word[at.saturating_sub(ours.late) as usize] {
                            // One that is only on its way hears nothing yet: then it takes another sign.
                            let is_there = good.map_or(is_owed, |begins| begins <= at);
                            losses.has(at, spoken / 3, (known && (is_there || has_sign)).then_some(at), tap == Pieces);
                        }
                        late += if known && !too_early && !is_hidden { spoken / 3 } else { 0 };
                    }
                }
                if let Some((_, side, _, _, false)) = beside.as_mut().filter(|(_, side, ..)| at >= side.begins) {
                    side.brings(frame, &voice, side.tap);
                    if !was_hit && !voice[at.saturating_sub(500) as usize..=at as usize].contains(&true) {
                        match quiet.last_mut().filter(|(_, to)| at <= to + 20) {
                            Some((_, to)) => *to = at,
                            None => quiet.push((at, at)),
                        }
                    }
                }
                frame += FEW;
            }
            let counted = ours.counts.so_far();
            if counted.broken_to_ns != broken_to {
                (broken_to, known, had_pieces, spoke, stays) = (counted.broken_to_ns, known || lost > 0, true, 0, 0);
                has_sign |= lost > 0;
                losses.is_known(ms);
            }
            if late > 5_000 + excuse {
                return Err(format!("call {seed}: {late} ms of them are lost, and nothing was opened ({excuse} ms are excused)\n{}", tell(ms, format!("{:?}", mending.state))));
            }
            if beside.is_some() && stays > 31_000 * 3 {
                return Err(format!("call {seed}: a listener beside a whole side\n{}", tell(ms, format!("{:?}", mending.state))));
            }
            let theirs = beside.as_ref().map(|(_, side, ..)| side.counts.so_far()).filter(|theirs| theirs.first_ns > 0);
            missing.look(counted, theirs);
            holes.extend(missing.take());
            if let Some(broken) = mending.look(counted, theirs, now) {
                let told = tell(ms, format!("opened anew, {lost} ms of them were lost"));
                if lost == 0 {
                    return Err(format!("call {seed}: opened anew for nothing\n{told}"));
                }
                opened.push((ms, stopped));
                mending.opens_anew(broken, counted);
                missing.opens_anew();
                mending.new_stream(true, now);
                missing.new_stream();
                losses.ends(true);
                ours = Side::new(if dice.one_in(15) { dice.breaks() } else { Whole }, (ms + dice.between(60, 300)).max(still), ours_late);
                script.clear();
                stops.clear();
                fault = ms + if dice.one_in(4) { dice.between(300, 5_000) } else { dice.between(5_000, 300_000) };
                (heard, lost, late, excuse, known, broken_to, stopped, bad) = (0, 0, 0, 0, true, 0, false, 0);
                (had_pieces, is_owed, has_sign) = (false, false, true);
            }
            if beside.as_ref().map(|(number, ..)| *number) != mending.listener() {
                beside = mending.listener().map(|number| {
                    let answers = match dice.below(20) {
                        0 => u64::MAX / 2,
                        1 | 2 => dice.between(700, 2_800),
                        3 => dice.between(2_800, 9_500),
                        4 => dice.between(9_500, 60_000),
                        _ => dice.between(60, 700),
                    };
                    excuse += answers.min(31_000);
                    (listeners, is_hidden, is_spoilt, was_hit, stays) = (listeners + 1, false, answers >= 9_500, false, 0);
                    let soon = if dice.one_in(2) { 5_000 } else { 60_000 };
                    let wrong = if dice.one_in(3) { ms + answers + dice.between(200, soon) } else { u64::MAX };
                    tell(ms, format!("listener {number} is asked, and answers after {} ms", answers.min(99_999)));
                    (number, Side::new(Whole, (ms + answers).max(still), theirs_late), wrong, dice.below(5), false)
                });
            }
        }
        missing.ends();
        holes.extend(missing.take());
        for hole in &holes {
            let (from, to) = (hole.from_ns / 1_000_000, hole.to_ns / 1_000_000);
            if whole.iter().any(|(begins, ends)| *begins >= from && *ends <= to) {
                return Err(format!("call {seed}: they were heard inside a mark, words from {from} on, {hole:?}\n{}", tell(all, "the end".into())));
            }
            // Also one that only may be missing is no longer than what was lost and what nobody listened to, and a pause of theirs.
            if let Some(heard) = quiet.iter().find(|(begins, ends)| (*ends).min(to).saturating_sub(*begins.max(&from)) > 3_000) {
                return Err(format!("call {seed}: a mark over a quiet that the listener heard, words from {from} on, {hole:?}, quiet {heard:?}\n{}", tell(all, "the end".into())));
            }
            // Somebody spoke soon after its beginning and shortly before its end, or it says that nobody knows. The listener may be the
            // later one, and a stream that closes inside a hole has five seconds to open.
            let inside = &gone[gone.partition_point(|at| *at + 270 < from)..gone.partition_point(|at| *at <= to)];
            if !hole.maybe && !inside.first().zip(inside.last()).is_some_and(|(first, last)| *first <= from + 2_400 && *last + 5_300 >= to) {
                return Err(format!("call {seed}: a mark is too long, words from {from} on, {hole:?}\n{}", tell(all, "the end".into())));
            }
        }
        let mut marks: Vec<(u64, u64)> = holes.iter().map(|hole| (hole.from_ns / 1_000_000, hole.to_ns / 1_000_000)).collect();
        marks.sort_unstable();
        marks.dedup_by(|next, last| next.0 <= last.1 && {
            last.1 = last.1.max(next.1);
            true
        });
        if let Some(what) = losses.unmarked(&marks) {
            return Err(format!("call {seed}: {what}\n{}", tell(all, "the end".into())));
        }
        // Without a stop since the one before.
        let by_itself: Vec<u64> = opened.iter().filter(|(_, stopped)| !stopped).map(|(ms, _)| *ms).collect();
        if by_itself.windows(121).any(|some| some[120] - some[0] < 3_600_000) {
            return Err(format!("call {seed}: too many openings, {}", by_itself.len()));
        }
        Ok([opened.len(), listeners])
    }

    #[test]
    fn in_made_up_hours_the_other_side_is_never_lost_for_long_and_nothing_opens_for_nothing() {
        let (mut all, mut wrong) = ([0, 0], Vec::new());
        let calls = (1..=MADE_UP_CALLS).chain(FOUND).map(|seed| (seed, false, false)).chain((1..=MADE_UP_CALLS).flat_map(|seed| [(seed, true, false), (seed, true, true)])).chain(FOUND_TORN.map(|seed| (seed, true, true))).collect::<Vec<_>>();
        for &(seed, small, torn) in &calls {
            match made_up_call(seed, 30, small, torn) {
                Ok(some) => all = [all[0] + some[0], all[1] + some[1]],
                Err(what) => wrong.push(what),
            }
        }
        let calls = calls.len() as u64;
        println!("{calls} calls of half an hour: opened {} times, {} listeners", all[0], all[1]);
        assert!(wrong.is_empty(), "{} of {calls} calls went wrong, the first ones:\n{}", wrong.len(), wrong[..wrong.len().min(3)].join("\n\n"));
        assert!(all[0] as u64 > calls * 3, "something happened in them: {all:?}");
    }

    /// A call at 3 kHz, as the made-up calls have it, for a side that turns to nothing but zeros without any jump. It is looked at ten
    /// times a second. The listeners have blocks of [`FEW`] frames.
    struct Quiet<'a> {
        seconds: u64,
        /// How loud the other side is at this ms: 0.3 is a voice, 0.0 nothing at all.
        they: &'a dyn Fn(u64) -> f32,
        /// Whether the recording's tap gives nothing but zeros at this ms, in its stream with this number: 0 is the first one, and each
        /// opening makes the next.
        zeros: &'a dyn Fn(u64, usize) -> bool,
        /// The system's sound stands still for 41 ms at these ms, under every device. It breaks no tap. Or for another time: 3 frames
        /// are a millisecond.
        stops: &'a [u64],
        jump: u64,
        listens: Listens,
        /// The listeners' taps give nothing but zeros as well.
        deaf: bool,
        /// The recording has the sound so many ms later than a listener, and its blocks have so many frames.
        late: u64,
        block: usize,
    }

    /// When it was opened anew, in ms, how many listeners were asked, the log, and the rule as it stands in the end. And what
    /// `missing_sound` would tell the person, where the app has it: from when to when, in ms, and whether it only may be missing.
    struct Ran {
        opened: Vec<u64>,
        listeners: u64,
        lines: Vec<String>,
        mending: Mending,
        told: Vec<(u64, u64, bool)>,
    }

    /// Somebody who speaks 300 ms of every 400.
    fn voice(ms: u64) -> f32 {
        if ms % 400 < 300 { 0.3 } else { 0.0 }
    }

    fn whole(_: u64, _: usize) -> bool {
        false
    }

    impl<'a> Quiet<'a> {
        /// A healthy call of so many seconds in which they are this loud.
        fn of(seconds: u64, they: &'a dyn Fn(u64) -> f32) -> Self {
            Self { seconds, they, zeros: &whole, stops: &[], jump: 123, listens: Listens::Well, deaf: false, late: 0, block: FEW }
        }

        fn runs(&self, mut mending: Mending) -> Ran {
            let (t0, answers) = (Instant::now(), match self.listens {
                Listens::Well => 2,
                Listens::After(looks) => looks,
                Listens::NeverAnswers | Listens::IsMute => u64::MAX,
            });
            // The frames by which the devices' counts have jumped at this ms.
            let jumped = |ms: u64| self.stops.iter().filter(|at| **at <= ms).count() as u64 * self.jump;
            let (mut ours, mut stream, mut frame, mut beside_frame) = (Counts::new(3_000), 0, 0, 0);
            // The listener: its number, the look at which it was asked, and what it counted.
            let mut beside: Option<(u64, u64, Counts)> = None;
            let mut ran = Ran { opened: Vec::new(), listeners: 0, lines: Vec::new(), mending: Mending::default(), told: Vec::new() };
            let mut missing = MissingSound::default();
            missing.new_stream();
            for look in 1..=self.seconds * 10 {
                while frame < look * 300 {
                    let block: Vec<f32> = (frame..frame + self.block as u64).map(|n| n / 3).map(|ms| if (self.zeros)(ms, stream) { 0.0 } else { ms.checked_sub(self.late).map_or(0.0, self.they) }).collect();
                    ours.block(Some((frame + jumped(frame / 3)) as f64), 1 + frame * 1_000_000 / 3, self.block, &block);
                    frame += self.block as u64;
                }
                while beside_frame < look * 300 {
                    if let Some((.., counts)) = beside.as_ref().filter(|(_, asked, _)| look >= asked.saturating_add(answers)) {
                        let block: Vec<f32> = (beside_frame..beside_frame + FEW as u64).map(|n| if self.deaf { 0.0 } else { (self.they)(n / 3) }).collect();
                        counts.block(Some((beside_frame + jumped(beside_frame / 3)) as f64), 1 + beside_frame * 1_000_000 / 3, FEW, &block);
                    }
                    beside_frame += FEW as u64;
                }
                let is_there = |asked: u64| self.listens == Listens::IsMute || look >= asked.saturating_add(answers);
                let theirs = beside.as_ref().filter(|(_, asked, _)| is_there(*asked)).map(|(.., counts)| counts.so_far());
                let (counted, now) = (ours.so_far(), after(t0, look * 100));
                ran.lines.extend(mending.log_line(counted));
                missing.look(counted, theirs);
                if let Some(broken) = mending.look(counted, theirs, now) {
                    ran.opened.push(look * 100);
                    mending.opens_anew(broken, counted);
                    missing.opens_anew();
                    mending.new_stream(true, now);
                    missing.new_stream();
                    (ours, stream) = (Counts::new(3_000), stream + 1);
                }
                if beside.as_ref().map(|(number, ..)| *number) != mending.listener() {
                    beside = mending.listener().map(|number| (number, look, Counts::new(3_000)));
                    ran.listeners += u64::from(beside.is_some());
                }
            }
            missing.ends();
            ran.told = missing.take().iter().map(|hole: &Hole| (hole.from_ns / 1_000_000, hole.to_ns / 1_000_000, hole.maybe)).collect();
            ran.mending = mending;
            ran
        }
    }

    /// A stream that opened as after a repair.
    fn opened_anew() -> Mending {
        let mut mending = Mending::default();
        mending.new_stream(true, Instant::now());
        mending
    }

    #[test]
    fn a_side_that_turns_to_nothing_but_zeros_seven_seconds_after_a_stop_is_opened_anew_within_17_seconds() {
        // macOS 26.7.3 on 29 December 2026 (real-69, minute 75.1): the stream had been opened anew 252.5 s before. The sound stood still
        // for 41 ms, which broke nothing. 7.3 s later the tap gave nothing but zeros, without any jump, while they went on speaking, until
        // the next stop 500.5 s after that: 502.1 s were lost, and the app wrote no line about them.
        let (stop, zeros, next) = (252_500, 259_800, 760_300);
        let ran = Quiet { stops: &[stop], zeros: &|ms, stream| stream == 0 && ms >= zeros, ..Quiet::of(next / 1_000, &voice) }.runs(opened_anew());
        println!("SAY the course of A: opened anew at {:?}, {} listeners, lines {:?}", ran.opened, ran.listeners, ran.lines);
        assert!(ran.opened.len() == 1 && (zeros..=zeros + 17_000).contains(&ran.opened[0]), "{:?} {:?}", ran.opened, ran.lines);
        assert!(ran.lines.iter().any(|line| line.starts_with("without a stop of the system's sound, the other side came as nothing but silence, and a second tap heard it: opened anew")), "{:?}", ran.lines);
        assert!(ran.listeners <= 2 && ran.mending.listener().is_none(), "one for the zeros, and one for the new stream at most: {}", ran.listeners);
        // Where the app tells of missing sound (`missing_sound`, not in version 2.3.3), it tells this hole by itself, as every hole that a
        // listener proves: from the recording's last sound to the opening, as one that may be missing, because nobody listened in it.
        println!("SAY the course of A is told as {:?}", ran.told);
        let [(from, to, true)] = ran.told[..] else { panic!("{:?}", ran.told) };
        assert!(from.abs_diff(zeros) <= 300 && to.abs_diff(ran.opened[0]) <= 300, "{:?}", ran.told);
    }

    #[test]
    fn nothing_but_zeros_is_found_as_fast_whenever_it_begins() {
        // 1 s, 6 s, 60 s and 20 minutes after a stop.
        for after_it in [1_000, 6_000, 60_000, 1_200_000] {
            let (stop, zeros) = (20_000, 20_000 + after_it);
            let ran = Quiet { stops: &[stop], zeros: &|ms, stream| stream == 0 && ms >= zeros, ..Quiet::of(zeros / 1_000 + 120, &voice) }.runs(opened_anew());
            println!("SAY zeros {after_it} ms after a stop: opened anew {:?} ms after they began, {} listeners", ran.opened.iter().map(|at| at - zeros).collect::<Vec<_>>(), ran.listeners);
            assert!(ran.opened.len() == 1 && (zeros..=zeros + 17_000).contains(&ran.opened[0]), "{after_it} ms after a stop: {:?} {:?}", ran.opened, ran.lines);
        }
        // And without any stop before, in the first stream of a recording and in one that opened later.
        for mending in [Mending::default(), opened_anew()] {
            let ran = Quiet { zeros: &|ms, stream| stream == 0 && ms >= 120_000, ..Quiet::of(240, &voice) }.runs(mending);
            println!("SAY zeros without a stop: opened anew at {:?}, {} listeners, lines {:?}", ran.opened, ran.listeners, ran.lines);
            assert!(ran.opened.len() == 1 && (120_000..=137_000).contains(&ran.opened[0]), "{:?} {:?}", ran.opened, ran.lines);
            assert!(ran.lines.iter().any(|line| line.starts_with("without a stop of the system's sound, the other side came as nothing but silence")), "{:?}", ran.lines);
        }
    }

    #[test]
    fn the_longest_hole_is_15_seconds_and_what_the_listener_needs() {
        // They speak without a pause of note: the hole is the 15 s and the listener's time, whenever in a word it begins.
        let mut longest = 0;
        for zeros in (60_000..61_200).step_by(50) {
            let ran = Quiet { zeros: &|ms, stream| stream == 0 && ms >= zeros, ..Quiet::of(120, &voice) }.runs(Mending::default());
            assert_eq!(ran.opened.len(), 1, "from {zeros} on: {:?}", ran.lines);
            longest = longest.max(ran.opened[0] - zeros);
        }
        println!("SAY the longest hole of 24 beginnings, with a listener that answers after 0.2 s: {longest} ms");
        assert!((15_000..=16_500).contains(&longest), "{longest}");
        // A listener that needs three seconds for its opening.
        let ran = Quiet { zeros: &|ms, stream| stream == 0 && ms >= 60_000, listens: Listens::After(30), ..Quiet::of(120, &voice) }.runs(Mending::default());
        assert!(ran.opened.len() == 1 && ran.opened[0] <= 60_000 + 19_500, "{:?}", ran.opened);
        // They were silent long before the tap broke, and it broke in that silence: the listener that waits hears their first word.
        let speaks = |ms: u64| if (60_000..1_260_000).contains(&ms) { 0.0 } else { voice(ms) };
        let ran = Quiet { zeros: &|ms, stream| stream == 0 && ms >= 600_000, ..Quiet::of(1_320, &speaks) }.runs(Mending::default());
        println!("SAY silent for 20 minutes, the tap broke after 9 of them: opened anew {:?} ms after their first word, {} listeners, told {:?}", ran.opened.iter().map(|at| at - 1_260_000).collect::<Vec<_>>(), ran.listeners, ran.told);
        assert!(ran.opened.len() == 1 && (1_260_000..=1_261_500).contains(&ran.opened[0]), "{:?} {:?}", ran.opened, ran.lines);
    }

    /// An hour in which nothing is broken: how many listeners it cost. Nothing may be opened in it.
    fn listeners_in(seconds: u64, they: &dyn Fn(u64) -> f32, mending: Mending) -> u64 {
        let ran = Quiet::of(seconds, they).runs(mending);
        assert_eq!((&ran.opened[..], &ran.told[..]), (&[][..], &[][..]), "nothing is opened, and nothing is told as missing: {:?}", ran.lines);
        ran.listeners
    }

    #[test]
    fn a_person_who_says_nothing_costs_a_few_listeners_and_never_an_opening() {
        // A minute of talk, and then nothing at all for an hour: silent, or muted.
        let silent = |ms: u64| if ms < 60_000 { voice(ms) } else { 0.0 };
        // Muted for an hour, and then they speak again: the listener goes.
        let muted = |ms: u64| if (60_000..3_660_000).contains(&ms) { 0.0 } else { voice(ms) };
        let ran = Quiet::of(3_720, &muted).runs(Mending::default());
        assert_eq!((ran.opened.len(), ran.told.len(), ran.mending.listener()), (0, 0, None), "{:?}", ran.lines);
        // On hold: half a minute of talk, five minutes of music, twenty of nothing, and they are back.
        let hold = |ms: u64| match ms {
            30_000..330_000 => 0.2,
            330_000..1_530_000 => 0.0,
            _ => voice(ms),
        };
        // A quiet that is not nothing but zeros: a little noise that nobody hears.
        let noise = |ms: u64| if ms < 60_000 { voice(ms) } else { 0.0005 };
        let counted = [listeners_in(3_660, &silent, Mending::default()), ran.listeners, listeners_in(1_590, &hold, Mending::default()), listeners_in(3_660, &noise, Mending::default()), listeners_in(10_860, &silent, Mending::default())];
        println!("SAY listeners: silent for an hour {}, muted for an hour and back {}, on hold for 20 minutes {}, noise below hearing {}, silent for three hours {}", counted[0], counted[1], counted[2], counted[3], counted[4]);
        assert_eq!(counted, [10, 10, 5, 0, 25]);
        // Nobody plays anything from the beginning: nothing was heard in this stream, so nobody is asked. A stream that opened later
        // has the one listener that every new stream has until it is heard.
        let nothing = |_: u64| 0.0_f32;
        assert_eq!((listeners_in(3_600, &nothing, Mending::default()), listeners_in(3_600, &nothing, opened_anew())), (0, 1));
    }

    #[test]
    fn in_a_talk_each_pause_of_a_quarter_of_a_minute_costs_one_listener_and_never_an_opening() {
        // They speak for 40 s and listen for 20 s, for an hour: our user speaks in each of their pauses.
        let talk = |ms: u64| if ms % 60_000 < 40_000 { voice(ms) } else { 0.0 };
        // Pauses of 14 s are under the time: nobody is asked.
        let short = |ms: u64| if ms % 60_000 < 46_000 { voice(ms) } else { 0.0 };
        // Pauses that follow one another faster than the store fills: no more listeners than it gives.
        let fast = |ms: u64| if ms % 20_000 < 4_000 { voice(ms) } else { 0.0 };
        let counted = [listeners_in(3_600, &talk, Mending::default()), listeners_in(3_600, &short, Mending::default()), listeners_in(3_600, &fast, Mending::default())];
        println!("SAY listeners in an hour of talk: a pause of 20 s every minute {}, a pause of 14 s every minute {}, a pause of 16 s every 20 s {}", counted[0], counted[1], counted[2]);
        assert_eq!((counted[0], counted[1]), (60, 0));
        assert!(counted[2] <= u64::from(IN_STORE) + 120, "{}", counted[2]);
    }

    #[test]
    fn a_healthy_side_that_comes_back_with_a_sound_at_the_edge_of_hearing_is_not_told_as_missing() {
        // After each pause of 16 to 40 s something comes that is now just over and now just under what counts as somebody. The
        // listener may count a moment more of it than the recording, which is up to 250 ms later: that is no proof of anything, and
        // the pause before the listener came is not told with it.
        for (kind, late, step) in [(0_u64, 5_u64, 8_u64), (0, 90, 3), (0, 90, 5), (0, 90, 8), (0, 250, 1), (0, 250, 11), (4, 90, 8)] {
            let mut dice = Dice(kind * 1_000 + late * 50 + step);
            let mut level: Vec<f32> = (0..60_000_u64).map(voice).collect();
            while level.len() < 1_800_000 {
                level.resize(level.len() + dice.between(16_000, 40_000) as usize, 0.0);
                let (long, mut n) = (dice.between(300, 9_000), 0);
                while n < long {
                    let now = if kind == 0 { [0.0015_f32, 0.0025][dice.below(2) as usize] } else { [0.0005_f32, 0.0019, 0.0021, 0.004, 0.0][dice.below(5) as usize] };
                    level.resize(level.len() + step as usize, now);
                    n += step;
                }
            }
            let they = |ms: u64| level.get(ms as usize).copied().unwrap_or(0.0);
            let ran = Quiet { late, ..Quiet::of(1_800, &they) }.runs(Mending::default());
            assert_eq!((&ran.opened[..], &ran.told[..]), (&[][..], &[][..]), "{late} ms late, in steps of {step} ms: {} listeners", ran.listeners);
        }
    }

    #[test]
    fn the_end_of_a_pause_opens_nothing_however_the_two_devices_are_out_of_step() {
        // They pause for 16 to 40 s, and then say one short word, or go on speaking. A healthy tap has it up to 250 ms later than the listener.
        let mut dice = Dice(119);
        for late in [0, 40, 90, 130, 170, 210, 250] {
            for short in [false, true] {
                let mut speaks = vec![false; 60_000];
                while speaks.len() < 1_800_000 {
                    speaks.resize(speaks.len() + dice.between(16_000, 40_000) as usize, false);
                    let word = if short { dice.between(100, 160) } else { dice.between(2_000, 9_000) };
                    speaks.resize(speaks.len() + word as usize, true);
                }
                let they = |ms: u64| if ms < 60_000 { voice(ms) } else if speaks.get(ms as usize) == Some(&true) && (short || ms % 400 < 300) { 0.3 } else { 0.0 };
                let ran = Quiet { late, ..Quiet::of(1_800, &they) }.runs(Mending::default());
                assert_eq!((&ran.opened[..], &ran.told[..]), (&[][..], &[][..]), "{late} ms late, short words {short}: {:?}", ran.lines);
                assert!(ran.listeners > 20, "they were listened to: {}", ran.listeners);
            }
        }
        // A click of 20 ms now and then in a quiet of an hour.
        let clicks = |ms: u64| if ms < 60_000 { voice(ms) } else if ms % 47_000 < 20 { 0.3 } else { 0.0 };
        let ran = Quiet::of(3_660, &clicks).runs(Mending::default());
        println!("SAY a click every 47 s for an hour: {} listeners", ran.listeners);
        assert_eq!((&ran.opened[..], &ran.told[..]), (&[][..], &[][..]), "{:?}", ran.lines);
    }

    #[test]
    fn listeners_that_do_not_help_beside_nothing_but_zeros_never_open_anything() {
        let silent = |ms: u64| if ms < 60_000 { voice(ms) } else { 0.0 };
        // They cannot open, or are open and bring nothing: tried again as after a stop, and no more often than one is in store.
        for listens in [Listens::NeverAnswers, Listens::IsMute] {
            let ran = Quiet { listens, ..Quiet::of(3_660, &silent) }.runs(Mending::default());
            println!("SAY an hour of nothing beside listeners of which each {listens:?}: {} of them", ran.listeners);
            assert!(ran.opened.is_empty() && ran.told.is_empty() && ran.listeners <= u64::from(IN_STORE) + 120, "{:?} {}", ran.opened, ran.listeners);
        }
        // The tap is broken and they speak, but no second tap has them either (what the 224 s of real-69 may have been): a listener after
        // 15, 45 and 165 s, and nothing is opened.
        let ran = Quiet { zeros: &|ms, stream| stream == 0 && ms >= 60_000, deaf: true, ..Quiet::of(284, &voice) }.runs(Mending::default());
        assert_eq!((ran.opened.len(), ran.told.len(), ran.listeners), (0, 0, 3), "{:?}", ran.lines);
        // The pause is over before a slow listener answers: it goes, and nothing is opened.
        let pause = |ms: u64| if (60_000..76_000).contains(&ms) { 0.0 } else { voice(ms) };
        let ran = Quiet { listens: Listens::After(30), ..Quiet::of(120, &pause) }.runs(Mending::default());
        assert_eq!((ran.opened.len(), ran.told.len(), ran.listeners, ran.mending.listener()), (0, 0, 1, None), "{:?}", ran.lines);
    }

    #[test]
    fn an_opening_that_does_not_help_beside_nothing_but_zeros_is_not_tried_in_a_row() {
        // Every new tap gives nothing but zeros too, and a second one always hears them: as after any opening that did not help.
        let ran = Quiet { zeros: &|ms, _| ms >= 60_000, ..Quiet::of(660, &voice) }.runs(Mending::default());
        let apart: Vec<u64> = ran.opened.windows(2).map(|two| two[1] - two[0]).collect();
        println!("SAY no opening helps for ten minutes: opened anew at {:?}", ran.opened);
        assert!(ran.opened[0] <= 77_000 && apart[0] >= 10_000 && apart[1..].iter().all(|ms| *ms >= 30_000), "{:?}", ran.opened);
    }

    #[test]
    fn a_stop_beside_the_listener_for_zeros_is_answered_as_every_stop() {
        // They are silent, a listener waits, and the sound stands still: the stop's own listener comes, and it stays as it does today.
        let silent = |ms: u64| if (60_000..600_000).contains(&ms) { 0.0 } else { voice(ms) };
        let ran = Quiet { stops: &[100_000], ..Quiet::of(660, &silent) }.runs(Mending::default());
        assert_eq!((ran.opened.len(), ran.listeners, ran.mending.listener()), (0, 2, None), "{:?}", ran.lines);
        // The same stop breaks the tap: opened anew with their first words, as today.
        let ran = Quiet { stops: &[100_000], zeros: &|ms, stream| stream == 0 && ms >= 100_000, ..Quiet::of(660, &silent) }.runs(Mending::default());
        assert!(ran.opened.len() == 1 && (600_000..=601_500).contains(&ran.opened[0]), "{:?} {:?}", ran.opened, ran.lines);
    }

    #[test]
    fn a_listener_for_zeros_waits_until_one_is_in_store() {
        let (mut mending, t0) = (Mending::default(), Instant::now());
        (0..IN_STORE).for_each(|_| assert!(mending.has_one_more_for_zeros(t0)));
        assert!(!mending.has_one_more_for_zeros(t0) && mending.has_one_more(t0), "the listeners for the signs are another store");
        // The store was emptied in the moment in which the call began: one is back after 30 s, although the zeros were 15 s old at 25 s.
        let ran = Quiet { zeros: &|ms, stream| stream == 0 && ms >= 10_000, ..Quiet::of(60, &voice) }.runs(mending);
        assert!(ran.opened.len() == 1 && (30_000..=32_000).contains(&ran.opened[0]), "{:?} {:?}", ran.opened, ran.lines);
    }

    #[test]
    fn after_many_pauses_a_small_jump_that_breaks_the_tap_finds_its_listener_as_fast_as_before() {
        // They pause for 16 s in every 20 s, for ten minutes: each pause had its listener. Then a jump of 5 ms, too short for a stop,
        // breaks the tap. Before there were listeners for zeros it was opened anew within a second of their next word, at each of
        // these moments.
        let they = |ms: u64| if ms % 20_000 < 4_000 { voice(ms) } else { 0.0 };
        for after in [500_u64, 4_500, 5_000, 6_000, 8_000, 10_000, 12_000, 14_000, 17_000, 19_000, 25_000, 33_000, 41_000, 47_000, 55_000] {
            let at = 600_000 + after;
            let word = (at + 300..).find(|ms| they(*ms) > 0.0).unwrap();
            let ran = Quiet { stops: &[at], jump: 15, zeros: &|ms, stream| stream == 0 && ms >= at, ..Quiet::of(at / 1_000 + 90, &they) }.runs(Mending::default());
            let opened = ran.opened.iter().find(|opened| **opened >= at).map(|opened| opened.saturating_sub(word));
            assert!(opened.is_some_and(|ms| ms <= 1_000), "a jump {after} ms after the tenth minute: opened {opened:?} ms after their word");
        }
    }

    #[test]
    fn where_the_blocks_are_long_or_unlike_the_listeners_zeros_ask_nobody_as_before() {
        // Blocks of 53 ms: only a stop and a new stream are answered there, also when the tap is really broken.
        let ran = Quiet { zeros: &|ms, stream| stream == 0 && ms >= 60_000, block: 160, ..Quiet::of(300, &voice) }.runs(Mending::default());
        assert_eq!((ran.opened.len(), ran.listeners), (0, 0), "{:?}", ran.lines);
        // Blocks of 32 ms beside a listener with 11: the first one shows it, goes, and no other one comes.
        let ran = Quiet { zeros: &|ms, stream| stream == 0 && ms >= 60_000, block: 96, ..Quiet::of(3_660, &voice) }.runs(Mending::default());
        assert_eq!((ran.opened.len(), ran.listeners, ran.mending.listener()), (0, 1, None), "{:?}", ran.lines);
    }

    #[test]
    fn nothing_but_zeros_is_counted_by_the_streams_own_sound_at_any_rate() {
        // At 44.1 kHz the rounded lengths wobble by a millisecond. The listener is asked when the stream has brought 15 s of zeros, not
        // by the clock: a stream whose blocks do not come is not judged.
        for (rate, block) in [(44_100_u32, 512_usize), (48_000, 512), (16_000, 512), (96_000, 1_024)] {
            let (ours, mut mending, t0) = (Counts::new(rate), Mending::default(), Instant::now());
            let (speaks, nothing) = (vec![0.3_f32; block], vec![0.0_f32; block]);
            let (mut frame, mut due, mut asked) = (0, 0, None);
            // One second of sound, then zeros. From the 8th second to the 14th every third look finds no new block.
            for look in 1..=400_u64 {
                if !(80..140).contains(&look) || look % 3 > 0 {
                    due += u64::from(rate) / 10;
                }
                while frame < due {
                    ours.block(Some(frame as f64), 1 + frame * 1_000_000_000 / u64::from(rate), block, if frame < u64::from(rate) { &speaks } else { &nothing });
                    frame += block as u64;
                }
                assert_eq!(mending.look(ours.so_far(), None, after(t0, look * 100)), None);
                if asked.is_none() && mending.listener().is_some() {
                    asked = Some(ours.so_far().brought_ms);
                }
            }
            assert!(asked.is_some_and(|ms| (16_000..=16_200).contains(&ms)), "{rate} Hz: asked when {asked:?} ms had come");
        }
    }
}
