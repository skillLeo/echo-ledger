//! The call's sound on its way to the relay: one door for both sides (card MA-15c). Kotlin brings 20 ms of a call at a
//! time and takes messages out; `madad-sound` cuts and packs them. One thread owns a [`Door`].
//!
//! # A hole is never sound
//!
//! When the phone gives nothing for one side, its capture helper fills the recording with exact zeros and says where
//! ([`CallSound::hole`]). Sent as silence, both ears would hear the same damaged number and agree on it. So a piece that a
//! hole touches is left out, and the relay sees a gap there. The helper's word travels on another road and can come after
//! the sound: a piece that can be part of a hole waits for it, at most [`WORD_MS`]. Everything else goes at once.
//!
//! All sound here is overwritten with zeros once it was used or thrown away.

use std::collections::VecDeque;

use madad_sound::frame::MAX_MESSAGE;
use madad_sound::line::{KEEP_PACKETS, Piece, Ready};
use madad_sound::{Format, Line, PACKET_MS, PACKET_SAMPLES, SAMPLES_PER_MS, Side, Sound};

use crate::fault::guarded;

const SIDE_BYTES: usize = PACKET_SAMPLES * 2;
/// 20 ms of both sides, mine first, as plain samples in the phone's own order of bytes.
pub const PIECE_BYTES: usize = SIDE_BYTES * 2;

/// How long the helper's word may be behind the sound it is about.
pub const WORD_MS: u64 = 200;
/// A side from which nothing came for so long: what waits goes as a shorter message, the end of a sentence too.
pub const QUIET_MS: u64 = 200;
/// Exact zeros at an end of a piece, 1 ms and more, can be the edge of a hole. A microphone hardly ever gives them.
const EDGE: usize = SAMPLES_PER_MS;

/// Where a piece stands.
#[derive(Clone, Copy)]
pub struct Place {
    /// In the recording's file.
    pub start_ms: u64,
    /// In what the helper sent, in its own frames: from here to there. A hole is told in the same numbers.
    pub piped: (u64, u64),
}

/// A hole of one side; `to` is the first frame that is sound again, `None` while the side is still away.
struct Hole {
    from: u64,
    to: Option<u64>,
}

/// One side of a piece that waits for the helper's word, or behind one that does.
struct Held {
    came_ms: u64,
    place: Place,
    /// Exact zeros only.
    zeros: bool,
    /// Zeros at its beginning or end: a hole can touch it.
    edge: bool,
    sound: Sound,
}

enum Verdict {
    Sound,
    Hole,
    Wait,
}

struct OneSide {
    line: Line,
    held: VecDeque<Held>,
    /// The oldest first.
    holes: VecDeque<Hole>,
    /// When its last sound went into the line.
    last_ms: u64,
    thrown_ms: u64,
    /// Where samples stand while they are handed on. Its last use is always overwritten.
    samples: Box<[i16; PACKET_SAMPLES]>,
}

impl OneSide {
    fn new(side: Side, format: Format) -> Self {
        let samples = Box::new([0; PACKET_SAMPLES]);
        Self { line: Line::new(side, format), held: VecDeque::new(), holes: VecDeque::new(), last_ms: 0, thrown_ms: 0, samples }
    }

    fn push(&mut self, now_ms: u64, place: Place, bytes: &[u8]) {
        let is_zero = |sample: &[u8]| sample.iter().all(|byte| *byte == 0);
        let zeros = is_zero(bytes);
        let edge = is_zero(&bytes[..EDGE * 2]) || is_zero(&bytes[SIDE_BYTES - EDGE * 2..]);
        self.held.push_back(Held { came_ms: now_ms, place, zeros, edge, sound: bytes.into() });
        if self.held.len() > KEEP_PACKETS {
            self.held.pop_front();
            self.thrown_ms += PACKET_MS;
        }
        self.settle(now_ms, false);
    }

    fn hole(&mut self, from: u64, to: Option<u64>) {
        // The same beginning is the same hole, and its newest end counts.
        self.holes.retain(|hole| hole.from != from && (hole.to.is_some() || hole.from > from));
        self.holes.push_back(Hole { from, to });
        if self.holes.len() > MOST_HOLES {
            self.holes.pop_front();
        }
    }

    fn judge(&self, held: &Held, late: bool) -> Verdict {
        let (from, to) = held.place.piped;
        if self.holes.iter().any(|hole| hole.from < to && hole.to.is_some_and(|end| end > from)) {
            return Verdict::Hole;
        }
        let away = self.holes.iter().any(|hole| hole.to.is_none() && hole.from < to);
        match away {
            true if held.zeros => Verdict::Hole,
            // Sound again, but the word that says from where is still on its way.
            true if !late => Verdict::Wait,
            true if held.edge => Verdict::Hole,
            false if held.edge && !late => Verdict::Wait,
            _ => Verdict::Sound,
        }
    }

    /// Hands on what is decided, in its order; with `all` nothing waits any longer.
    fn settle(&mut self, now_ms: u64, all: bool) {
        while let Some(held) = self.held.front() {
            let late = all || now_ms.saturating_sub(held.came_ms) >= WORD_MS;
            let verdict = self.judge(held, late);
            if matches!(verdict, Verdict::Wait) {
                break;
            }
            let Some(held) = self.held.pop_front() else { break };
            let (from, _) = held.place.piped;
            if matches!(verdict, Verdict::Sound) {
                self.send(now_ms, &held);
                // The side is back, whether or not its word ever comes.
                self.holes.iter_mut().filter(|hole| hole.to.is_none() && hole.from < from).for_each(|hole| hole.to = Some(from));
            }
            self.holes.retain(|hole| hole.to.is_none_or(|end| end > from));
        }
        self.thrown_ms += self.line.trim();
    }

    fn send(&mut self, now_ms: u64, held: &Held) {
        for (sample, two) in self.samples.iter_mut().zip(held.sound.as_ref().as_chunks().0) {
            *sample = i16::from_ne_bytes(*two);
        }
        let start = held.place.start_ms * SAMPLES_PER_MS as u64;
        self.line.push(Piece { start, silence: 0, broken: false, samples: &self.samples[..] });
        self.samples.fill(0);
        self.last_ms = now_ms;
    }

    /// Whether a short message may go: nothing more of this side is on its way.
    fn is_quiet(&self, now_ms: u64) -> bool {
        self.held.is_empty() && now_ms.saturating_sub(self.last_ms) >= QUIET_MS
    }

    fn waiting_ms(&self) -> u64 {
        self.line.waiting_ms() + self.held.len() as u64 * PACKET_MS
    }

    fn forget(&mut self) {
        self.held.clear();
        self.line.forget();
    }
}

/// More holes than a phone has in the seconds that can wait here.
const MOST_HOLES: usize = 64;

/// Both sides of one call. The times are the phone's steady clock.
pub struct CallSound {
    sides: [OneSide; 2],
}

impl Default for CallSound {
    fn default() -> Self {
        Self::new(Format::Opus)
    }
}

impl CallSound {
    fn new(format: Format) -> Self {
        Self { sides: [OneSide::new(Side::Me, format), OneSide::new(Side::Them, format)] }
    }

    /// Takes [`PIECE_BYTES`]; `there` says which side is in them. One that is not (I am muted) is missing, not silent.
    pub fn push(&mut self, now_ms: u64, place: Place, there: [bool; 2], bytes: &[u8]) {
        let sides = self.sides.iter_mut().zip(bytes.as_chunks::<SIDE_BYTES>().0).zip(there);
        for ((side, bytes), there) in sides {
            if there {
                side.push(now_ms, place, bytes);
            }
        }
    }

    /// The helper's word: nothing came for this side `from` here on, `to` there or still.
    pub fn hole(&mut self, side: usize, from: u64, to: Option<u64>) {
        if let Some(side) = self.sides.get_mut(side) {
            side.hole(from, to);
        }
    }

    /// The next message, the oldest sound of the two sides first. `flush`: nothing more comes, so nothing waits.
    pub fn take(&mut self, now_ms: u64, flush: bool) -> Option<Ready> {
        self.sides.iter_mut().for_each(|side| side.settle(now_ms, flush));
        loop {
            let ready = self.sides.iter_mut().filter(|side| side.line.has_message(flush || side.is_quiet(now_ms)));
            let next = ready.min_by_key(|side| side.line.oldest_ms())?;
            let short = flush || next.is_quiet(now_ms);
            // A message the packer refused is gone, and stays a gap: then the one after it.
            if let Some(message) = next.line.take(short) {
                return Some(message);
            }
        }
    }

    /// Of the side that has more.
    pub fn waiting_ms(&self) -> u64 {
        self.sides.iter().map(OneSide::waiting_ms).max().unwrap_or_default()
    }

    /// Thrown away since the call began because it waited for too long; of the side that lost more.
    pub fn thrown_ms(&self) -> u64 {
        self.sides.iter().map(|side| side.thrown_ms).max().unwrap_or_default()
    }

    /// Nobody may have what waits here.
    pub fn forget(&mut self) {
        self.sides.iter_mut().for_each(OneSide::forget);
    }
}

/// What Kotlin holds: the sound of one call, and what happens when the packer breaks. Then this sound is gone (a gap at
/// the relay) and the next piece begins anew; the recording knows nothing of it.
#[derive(Default)]
pub struct Door {
    sound: CallSound,
    /// Thrown away before the last fault, so that the number never goes back.
    thrown_before: u64,
    fault: Option<String>,
}

impl Door {
    fn guard<T: Default>(&mut self, work: impl FnOnce(&mut CallSound) -> T) -> T {
        guarded(|| work(&mut self.sound)).unwrap_or_else(|place| {
            self.thrown_before += self.sound.thrown_ms();
            self.sound = CallSound::default();
            self.fault = Some(place);
            T::default()
        })
    }

    /// A buffer of another length than [`PIECE_BYTES`] is not a piece.
    pub fn push(&mut self, now_ms: u64, place: Place, there: [bool; 2], bytes: &[u8]) {
        if bytes.len() == PIECE_BYTES {
            self.guard(|sound| sound.push(now_ms, place, there, bytes));
        }
    }

    pub fn hole(&mut self, side: usize, from: u64, to: Option<u64>) {
        self.guard(|sound| sound.hole(side, from, to));
    }

    /// Writes the next message into `into`, which has room for the longest one ([`MAX_MESSAGE`]); how long it is, 0 for
    /// none.
    pub fn take(&mut self, now_ms: u64, flush: bool, into: &mut [u8]) -> usize {
        if into.len() < MAX_MESSAGE {
            return 0;
        }
        self.guard(|sound| {
            let Some(ready) = sound.take(now_ms, flush) else { return 0 };
            let bytes = ready.bytes.as_ref();
            into[..bytes.len()].copy_from_slice(bytes);
            bytes.len()
        })
    }

    pub fn waiting_ms(&self) -> u64 {
        self.sound.waiting_ms()
    }

    pub fn thrown_ms(&self) -> u64 {
        self.thrown_before + self.sound.thrown_ms()
    }

    pub fn forget(&mut self) {
        self.guard(CallSound::forget);
    }

    /// Where it broke since the last question.
    pub fn fault(&mut self) -> Option<String> {
        self.fault.take()
    }
}

#[cfg(test)]
mod tests {
    use madad_sound::frame;

    use super::*;

    const FRAMES: u64 = 960;
    const ME: usize = 0;
    const THEM: usize = 1;

    /// A call whose pieces come one after the other, 20 ms of the clock apart; the helper's frames begin at 5,000.
    struct Story {
        sound: CallSound,
        now: u64,
        pieces: u64,
        got: Vec<(Side, u64, Vec<i16>)>,
    }

    fn piped(piece: u64) -> (u64, u64) {
        (5_000 + piece * FRAMES, 5_000 + (piece + 1) * FRAMES)
    }

    impl Story {
        fn new() -> Self {
            Self { sound: CallSound::new(Format::Plain), now: 1_000, pieces: 0, got: Vec::new() }
        }

        /// Samples that name their place: never zero, and another number on each side.
        fn sample(side: usize, piece: u64, at: usize) -> i16 {
            let value = ((piece as usize * PACKET_SAMPLES + at) % 9_000 + 1) as i16;
            if side == ME { value } else { -value }
        }

        /// The next 20 ms. `zeros`: samples of a side that are exact zeros.
        fn piece(&mut self, there: [bool; 2], zeros: &[(usize, std::ops::Range<usize>)]) {
            let mut bytes = Vec::with_capacity(PIECE_BYTES);
            for side in [ME, THEM] {
                for at in 0..PACKET_SAMPLES {
                    let zero = zeros.iter().any(|(of, range)| *of == side && range.contains(&at));
                    bytes.extend(if zero { 0i16 } else { Self::sample(side, self.pieces, at) }.to_ne_bytes());
                }
            }
            let place = Place { start_ms: self.pieces * PACKET_MS, piped: piped(self.pieces) };
            self.sound.push(self.now, place, there, &bytes);
            self.pieces += 1;
            self.pass(PACKET_MS, false);
        }

        fn talk(&mut self, pieces: usize) {
            (0..pieces).for_each(|_| self.piece([true; 2], &[]));
        }

        fn pass(&mut self, ms: u64, flush: bool) {
            self.now += ms;
            while let Some(ready) = self.sound.take(self.now, flush) {
                let message = frame::read(ready.bytes.as_ref()).unwrap();
                for (n, packet) in message.packets().enumerate() {
                    let samples = packet.as_chunks().0.iter().map(|two| i16::from_le_bytes(*two)).collect();
                    self.got.push((message.side(), message.start_ms() + n as u64 * PACKET_MS, samples));
                }
            }
        }

        /// Which pieces of a side came out, and that each is whole and at its own place.
        fn came(&self, side: usize) -> Vec<u64> {
            let of = [Side::Me, Side::Them][side];
            let mine = self.got.iter().filter(|(side, ..)| *side == of);
            mine.map(|(_, start_ms, samples)| {
                let piece = start_ms / PACKET_MS;
                for (at, sample) in samples.iter().enumerate() {
                    assert!(*sample == 0 || *sample == Self::sample(side, piece, at), "piece {piece}, sample {at}");
                }
                piece
            })
            .collect()
        }
    }

    fn all_but(pieces: u64, out: &[u64]) -> Vec<u64> {
        (0..pieces).filter(|piece| !out.contains(piece)).collect()
    }

    const ALL: std::ops::Range<usize> = 0..PACKET_SAMPLES;

    #[test]
    fn both_sides_leave_in_messages_of_100_ms_the_oldest_first() {
        let mut story = Story::new();
        story.talk(5);
        assert_eq!(story.got.len(), 10, "at once: nothing here waits for a word");
        assert_eq!(story.got.iter().map(|(side, ..)| *side).collect::<Vec<_>>(), [[Side::Me; 5], [Side::Them; 5]].concat());
        story.talk(3);
        assert_eq!(story.came(ME), all_but(5, &[]));
        story.pass(QUIET_MS - PACKET_MS - 1, false);
        assert_eq!(story.came(ME).len(), 5, "more may come");
        story.pass(1, false);
        assert_eq!((story.came(ME), story.came(THEM)), (all_but(8, &[]), all_but(8, &[])), "the end of a sentence");
    }

    /// Two hundred milliseconds in the middle of "fifteen", on each side. The helper knows both ends before it lets the
    /// first zeros go: its word comes before them, one piece later, and 150 ms later.
    #[test]
    fn a_hole_is_never_sent_and_only_its_side_has_a_gap() {
        // The hole begins and ends in the middle of a piece: 5 ms into piece 10, 5 ms into piece 20.
        let hole = (piped(10).0 + 240, piped(20).0 + 240);
        for side in [ME, THEM] {
            for behind in [0, 1, 8] {
                let mut story = Story::new();
                story.talk(10);
                for piece in 10..40 {
                    if piece == 10 + behind {
                        story.sound.hole(side, hole.0, Some(hole.1));
                    }
                    let zeros = match piece {
                        10 => 80..PACKET_SAMPLES,
                        11..20 => ALL,
                        20 => 0..80,
                        _ => 0..0,
                    };
                    story.piece([true; 2], &[(side, zeros)]);
                }
                story.pass(QUIET_MS, false);
                assert_eq!(story.came(side), all_but(40, &(10..=20).collect::<Vec<_>>()), "side {side}, {behind} behind");
                assert_eq!(story.came(1 - side), all_but(40, &[]));
            }
        }
    }

    /// How a longer hole is told: that it began, and later once more with its end.
    #[test]
    fn a_side_that_is_away_is_a_gap_until_its_word_says_from_where_it_is_back() {
        for behind in [0, 7] {
            let mut story = Story::new();
            story.talk(10);
            for piece in 10..140 {
                if piece == 12 {
                    story.sound.hole(ME, piped(10).0, None);
                }
                if piece == 100 + behind {
                    // The end is before the first whole piece of sound; the newest end counts.
                    story.sound.hole(ME, piped(10).0, Some(piped(100).0 + 300));
                    story.sound.hole(ME, piped(10).0, Some(piped(100).0 + 240));
                }
                let zeros = match piece {
                    10..100 => ALL,
                    100 => 0..80,
                    _ => 0..0,
                };
                story.piece([true; 2], &[(ME, zeros)]);
            }
            story.pass(QUIET_MS, false);
            assert_eq!(story.came(ME), all_but(140, &(10..=100).collect::<Vec<_>>()), "{behind} behind");
            assert_eq!(story.came(THEM), all_but(140, &[]));
        }
    }

    #[test]
    fn a_word_that_never_comes_costs_a_fifth_of_a_second_once_and_no_sound() {
        let mut story = Story::new();
        story.talk(10);
        story.sound.hole(THEM, piped(10).0, None);
        (10..30).for_each(|_| story.piece([true; 2], &[(THEM, ALL)]));
        story.talk(9);
        assert_eq!(story.came(THEM), all_but(10, &[]), "sound again, and its word can still come");
        story.talk(31);
        assert_eq!(story.came(THEM), all_but(70, &(10..30).collect::<Vec<_>>()), "then it goes, and nothing waits any more");
        // The next hole has nothing to do with the one that never ended.
        story.sound.hole(THEM, piped(70).0, Some(piped(72).0));
        (70..72).for_each(|_| story.piece([true; 2], &[(THEM, ALL)]));
        story.talk(8);
        assert_eq!(story.came(THEM).len(), 50 + 8 - 3, "three pieces wait for the rest of their message");
    }

    /// A call app that plays exact zeros has no hole: its silence is sound, and only waits.
    #[test]
    fn silence_that_is_really_played_is_sent() {
        let mut story = Story::new();
        story.talk(10);
        (10..30).for_each(|_| story.piece([true; 2], &[(THEM, ALL)]));
        assert_eq!(story.came(THEM), all_but(20, &[]), "each piece waits for a word for 200 ms");
        assert_eq!(story.came(ME), all_but(30, &[]), "the other side waits for nothing");
        story.talk(20);
        assert_eq!(story.came(THEM), all_but(50, &[]));
    }

    #[test]
    fn a_side_that_is_not_there_is_missing_and_not_silent() {
        let mut story = Story::new();
        story.talk(7);
        (7..20).for_each(|_| story.piece([false, true], &[]));
        story.talk(10);
        assert_eq!(story.came(ME), all_but(30, &(7..20).collect::<Vec<_>>()));
        assert_eq!(story.came(THEM), all_but(30, &[]));
    }

    #[test]
    fn five_seconds_wait_and_the_oldest_go_also_behind_a_piece_that_waits_for_its_word() {
        for zeros in [0..0, ALL] {
            let mut sound = CallSound::new(Format::Plain);
            for piece in 0..400 {
                let bytes: Vec<u8> = (0..PIECE_BYTES).map(|at| u8::from(!zeros.contains(&(at / 2 % PACKET_SAMPLES)))).collect();
                // All of them at one moment: a phone that wakes up.
                sound.push(1_000, Place { start_ms: piece * PACKET_MS, piped: piped(piece) }, [true; 2], &bytes);
            }
            assert_eq!((sound.waiting_ms(), sound.thrown_ms()), (5_000, 3_000));
            assert_eq!(sound.take(1_000 + WORD_MS, false).unwrap().start_ms, 3_000);
            sound.forget();
            assert_eq!((sound.waiting_ms(), sound.thrown_ms()), (0, 3_000));
            assert!(sound.take(9_000, true).is_none());
        }
    }

    /// The recording stands still or is over: what is there goes, and a word that has not come yet is not waited for.
    #[test]
    fn with_flush_nothing_waits() {
        let mut story = Story::new();
        story.talk(6);
        story.piece([true; 2], &[(ME, ALL)]);
        story.pass(0, true);
        assert_eq!((story.came(ME), story.came(THEM)), (all_but(7, &[]), all_but(7, &[])));
        assert_eq!(story.sound.waiting_ms(), 0);
    }

    #[test]
    fn a_packer_that_breaks_costs_the_sound_that_waited_and_nothing_else() {
        let mut door = Door::default();
        let mut into = [0; MAX_MESSAGE];
        let piece = |door: &mut Door, n: u64| door.push(1_000, Place { start_ms: n * PACKET_MS, piped: piped(n) }, [true; 2], &[1; PIECE_BYTES]);
        (0..300).for_each(|n| piece(&mut door, n));
        assert_eq!((door.waiting_ms(), door.thrown_ms()), (5_000, 1_000));
        door.guard::<()>(|_| panic!("what somebody said"));
        let place = door.fault().unwrap();
        assert!(place.starts_with("src/sound.rs:"), "{place}");
        assert_eq!((door.fault(), door.waiting_ms(), door.thrown_ms()), (None, 0, 1_000));

        (300..305).for_each(|n| piece(&mut door, n));
        let length = door.take(1_000, false, &mut into);
        assert_eq!(frame::read(&into[..length]).unwrap().start_ms(), 6_000, "and it goes on at its own place");
        // Kotlin never gives these: a wrong buffer is no fault.
        door.push(1_000, Place { start_ms: 0, piped: (0, 1) }, [true; 2], &[1; 7]);
        assert_eq!((door.take(1_000, true, &mut []), door.fault()), (0, None));
    }
}
