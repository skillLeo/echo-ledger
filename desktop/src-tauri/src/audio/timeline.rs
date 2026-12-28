//! Timestamp-anchored placement of packets on a per-channel timeline (docs/research/desktop-audio-native.md §6).
//! Fills gaps with silence (endpoint loopback sends nothing while silent, device reopen leaves holes) and drops
//! overlaps, so both channels stay sample-aligned to a shared T0.

use std::sync::{Mutex, MutexGuard, PoisonError};

use super::types::TARGET_RATE;

const FRAMES_PER_MS: u64 = TARGET_RATE as u64 / 1_000;

/// An engine puts the edge of a word this far beside where it is, at most (as `stt::sounds` has it).
const EDGE_MS: u64 = 100;

/// What to do with an incoming packet relative to the channel's write cursor.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Placement {
    /// Zero frames to write before the packet.
    pub pad: usize,
    /// Frames to drop from the head of the packet (already covered).
    pub skip: usize,
    /// Frames of the packet to append after skipping.
    pub take: usize,
}

/// Converts a nanosecond delta to frames at `rate`.
pub fn nanos_to_frames(delta_ns: u64, rate: u32) -> u64 {
    ((delta_ns as u128 * rate as u128 + 500_000_000) / 1_000_000_000) as u64
}

/// Converts a frame count at `rate` to nanoseconds (inverse of [`nanos_to_frames`], rounded to the nearest ns).
pub fn frames_to_nanos(frames: u64, rate: u32) -> u64 {
    ((frames as u128 * 1_000_000_000 + rate as u128 / 2) / rate as u128) as u64
}

/// Places a packet of `len` frames whose first frame belongs at `target`, given the current write `cursor`.
/// Differences within `tolerance` frames are absorbed (jitter) and the packet is appended as-is.
pub fn place_packet(cursor: u64, target: u64, len: usize, tolerance: u64) -> Placement {
    if target > cursor + tolerance {
        Placement { pad: (target - cursor) as usize, skip: 0, take: len }
    } else if target + tolerance < cursor {
        let skip = ((cursor - target) as usize).min(len);
        Placement { pad: 0, skip, take: len - skip }
    } else {
        Placement { pad: 0, skip: 0, take: len }
    }
}

/// Which place of the recording belongs to a moment, by the sound of the last minute that came with the least delay. Sound that
/// comes late, at once or little by little, says nothing of it, so it does not turn the time back.
#[derive(Clone, Debug, Default)]
pub struct Moments {
    /// How far the place is ahead of the time awake, in frames, at its most: in this half minute, and in the one before.
    ahead: [Option<i64>; 2],
    since_ns: u64,
    /// The packet before. One alone with a wrong time counts for nothing.
    last: Option<i64>,
}

impl Moments {
    const HALF_A_MINUTE_NS: u64 = 30_000_000_000;

    fn of(moment_ns: u64, rate: u32) -> i64 {
        i64::try_from(nanos_to_frames(moment_ns, rate)).unwrap_or(i64::MAX)
    }

    /// Sound that ends at `frame` came now (time awake).
    pub fn came(&mut self, frame: u64, awake_ns: u64, rate: u32) {
        if awake_ns.saturating_sub(self.since_ns) >= Self::HALF_A_MINUTE_NS {
            self.ahead = [None, self.ahead[0]];
            self.since_ns = awake_ns;
        }
        let ahead = i64::try_from(frame).unwrap_or(i64::MAX).saturating_sub(Self::of(awake_ns, rate));
        if let Some(last) = self.last.replace(ahead) {
            self.ahead[0] = self.ahead[0].max(Some(ahead.min(last)));
        }
    }

    /// The place of that moment (time awake); none while nothing has come.
    pub fn place(&self, moment_ns: u64, rate: u32) -> Option<u64> {
        let ahead = self.ahead[0].max(self.ahead[1])?;
        Some(u64::try_from(Self::of(moment_ns, rate).saturating_add(ahead)).unwrap_or(0))
    }
}

/// How far a caption stream is ahead of the recording, from each of its places on. The stream counts the sound it was given,
/// and sound that came late stands behind silence that was given for it already (`live_feed`), so all that follows is that much
/// later in the stream than it was said. The recorder tells it here before that sound goes out; whoever has a time of the
/// stream asks for the time in the recording, and the other way round.
///
/// Its lock is held for a few sums only, for the recorder writes here.
#[derive(Debug, Default)]
pub struct Ahead(Mutex<Vec<Mark>>);

/// From the stream's frame `from` on it is `by` frames ahead: what stands there was said at `from - by`.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
struct Mark {
    from: u64,
    by: u64,
}

impl Mark {
    fn said(self) -> u64 {
        self.from.saturating_sub(self.by)
    }
}

impl Ahead {
    fn marks(&self) -> MutexGuard<'_, Vec<Mark>> {
        self.0.lock().unwrap_or_else(PoisonError::into_inner)
    }

    /// A stream begins. `goes_on`: with the sound that another one was given, so with its places too.
    pub fn begins(&self, goes_on: Option<&Self>) {
        let marks = goes_on.map(|before| before.marks().clone()).unwrap_or_default();
        *self.marks() = marks;
    }

    /// What the stream is given at its frame `from`, and all behind it, was said `by` frames before.
    pub fn is(&self, from: u64, by: u64) {
        let (mut marks, next) = (self.marks(), Mark { from, by });
        // Silence was given since that mark, and all of it for the time in which this was said: it is no place of its own.
        while marks.last().is_some_and(|last| last.said() > next.said()) {
            marks.pop();
        }
        if marks.last().map_or(0, |last| last.by) != by {
            marks.push(next);
        }
    }

    /// When a word was said (ms of the recording) that has these times in the stream. Never later than the sound behind it: the
    /// silence that late sound stands behind was given for the time in which that sound was said. A word that begins or ends
    /// right beside such a place is on the side where most of it is: an engine's times are not that exact.
    pub fn said_ms(&self, start: Option<u64>, end: Option<u64>) -> (Option<u64>, Option<u64>) {
        let marks = self.marks();
        let said = |heard_ms: u64, most_of_it_ms: u64| {
            let behind = marks.partition_point(|mark| mark.from <= most_of_it_ms.saturating_mul(FRAMES_PER_MS));
            let by = behind.checked_sub(1).map_or(0, |at| marks[at].by);
            let said = heard_ms.saturating_mul(FRAMES_PER_MS).saturating_sub(by);
            marks.get(behind).map_or(said, |next| said.min(next.said())) / FRAMES_PER_MS
        };
        let half = start.zip(end).map_or(EDGE_MS, |(start, end)| end.saturating_sub(start) / 2);
        let edge = half.min(EDGE_MS);
        let from = start.map(|ms| said(ms, ms.saturating_add(edge)));
        (from, end.map(|ms| said(ms, ms.saturating_sub(edge)).max(from.unwrap_or(0))))
    }

    /// The time in the stream (ms) of what was said from `from_ms` to `to_ms` of the recording: without the silence that was
    /// given in vain before it and behind it.
    pub fn heard_ms(&self, from_ms: u64, to_ms: u64) -> (u64, u64) {
        let marks = self.marks();
        // `behind`: so many marks stand before the place.
        let heard = |said_ms: u64, behind: usize| {
            let by = behind.checked_sub(1).map_or(0, |at| marks[at].by);
            let heard = said_ms.saturating_mul(FRAMES_PER_MS).saturating_add(by);
            marks.get(behind).map_or(heard, |next| heard.min(next.from)) / FRAMES_PER_MS
        };
        let before = |ms: u64, is: fn(u64, u64) -> bool| marks.partition_point(|mark| is(mark.said(), ms.saturating_mul(FRAMES_PER_MS)));
        (heard(from_ms, before(from_ms, |mark, at| mark <= at)), heard(to_ms, before(to_ms, |mark, at| mark < at)))
    }
}

/// One channel's timeline: shared T0 (set by whichever channel speaks first) and a write cursor in frames.
#[derive(Clone, Debug)]
pub struct Timeline {
    rate: u32,
    tolerance: u64,
    cursor: u64,
}

impl Timeline {
    pub fn new(rate: u32) -> Self {
        // ~5 ms tolerance absorbs scheduling jitter without audible artifacts.
        Self { rate, tolerance: (rate / 200) as u64, cursor: 0 }
    }

    pub fn cursor(&self) -> u64 {
        self.cursor
    }

    /// Returns where to put `len` frames stamped `ts_ns` (relative to the shared `t0_ns`).
    /// Packets without timestamps are appended at the cursor.
    pub fn place(&mut self, t0_ns: u64, ts_ns: Option<u64>, len: usize) -> Placement {
        let placement = match ts_ns {
            Some(ts) if ts >= t0_ns => place_packet(self.cursor, nanos_to_frames(ts - t0_ns, self.rate), len, self.tolerance),
            Some(_) => place_packet(self.cursor, 0, len, self.tolerance),
            None => Placement { pad: 0, skip: 0, take: len },
        };
        self.cursor += (placement.pad + placement.take) as u64;
        placement
    }

    /// Advances the cursor by explicitly written frames (e.g. trailing padding at stop).
    pub fn advance(&mut self, frames: u64) {
        self.cursor += frames;
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    const MS: u64 = FRAMES_PER_MS;

    fn said(ahead: &Ahead, start: u64, end: u64) -> (u64, u64) {
        let (start, end) = ahead.said_ms(Some(start), Some(end));
        (start.unwrap(), end.unwrap())
    }

    #[test]
    fn a_stream_that_was_never_ahead_has_the_times_of_the_recording() {
        let ahead = Ahead::default();
        ahead.is(5_000 * MS, 0);
        assert_eq!(said(&ahead, 9_000, 9_400), (9_000, 9_400));
        assert_eq!(ahead.heard_ms(9_000, 9_400), (9_000, 9_400));
        assert_eq!(ahead.said_ms(None, None), (None, None));
    }

    #[test]
    fn late_sound_behind_silence_was_said_where_the_silence_began() {
        // Silence was given up to 10.7 s, and then came what was said from 10.0 s on.
        let ahead = Ahead::default();
        ahead.is(10_700 * MS, 700 * MS);
        assert_eq!(said(&ahead, 9_000, 9_400), (9_000, 9_400), "said before it, told after it");
        assert_eq!(said(&ahead, 10_700, 11_100), (10_000, 10_400));
        assert_eq!(said(&ahead, 10_670, 11_100), (9_970, 10_400), "the engine has its beginning in the silence");
        assert_eq!(said(&ahead, 9_600, 10_300), (9_600, 10_000), "a word that an engine ends too late still ends before the next");
        assert_eq!(said(&ahead, 9_800, 10_900), (9_800, 10_200), "a word with the silence in its middle");
        assert_eq!(said(&ahead, 20_000, 20_400), (19_300, 19_700), "to the end of the call");
        assert_eq!(ahead.said_ms(Some(20_000), None), (Some(19_300), None));
        assert_eq!(ahead.said_ms(None, Some(20_000)), (None, Some(19_300)));
        assert_eq!(ahead.heard_ms(10_000, 10_400), (10_700, 11_100), "the silence before it is none of it");
        assert_eq!(ahead.heard_ms(9_600, 10_000), (9_600, 10_000), "nor the silence behind it");
        assert_eq!(ahead.heard_ms(9_800, 10_200), (9_800, 10_900));
    }

    #[test]
    fn what_a_pause_gives_back_moves_only_what_comes_behind_it() {
        // 0.7 s ahead from 10.7 s on; a long pause stays shorter by 0.5 s, and a word begins right behind it at 15.0 s.
        let ahead = Ahead::default();
        ahead.is(10_700 * MS, 700 * MS);
        ahead.is(15_000 * MS, 200 * MS);
        assert_eq!(said(&ahead, 12_000, 12_400), (11_300, 11_700));
        assert_eq!(said(&ahead, 15_000, 15_400), (14_800, 15_200));
        assert_eq!(said(&ahead, 14_970, 15_400), (14_770, 15_200), "an engine that hears it a little too soon does not have it half a second too soon");
        assert_eq!(said(&ahead, 14_000, 15_030), (13_300, 14_330), "nor the end before it half a second too late");
        assert_eq!(ahead.heard_ms(14_800, 15_200), (15_000, 15_400));
    }

    #[test]
    fn silence_that_late_sound_overtakes_is_no_place_of_its_own() {
        // Ahead by 0.7 s, then right again in a quiet time from 20 s on, and what was said from 19.5 s on comes after 21 s.
        let ahead = Ahead::default();
        ahead.is(10_700 * MS, 700 * MS);
        ahead.is(20_000 * MS, 0);
        ahead.is(21_000 * MS, 1_500 * MS);
        assert_eq!(said(&ahead, 19_000, 19_400), (18_300, 18_700));
        assert_eq!(said(&ahead, 21_000, 21_400), (19_500, 19_900));
        assert_eq!(ahead.heard_ms(19_500, 19_900), (21_000, 21_400));
        let (_, end) = said(&ahead, 20_100, 20_900);
        assert_eq!(end, 19_500, "no time in the silence is later than the sound behind it");
    }

    #[test]
    fn a_stream_that_goes_on_for_another_has_its_places_and_any_other_begins_anew() {
        let (first, next) = (Ahead::default(), Ahead::default());
        first.is(10_700 * MS, 700 * MS);
        next.is(3_000 * MS, 100 * MS);
        next.begins(Some(&first));
        assert_eq!(said(&next, 12_000, 12_400), (11_300, 11_700));
        next.begins(None);
        assert_eq!(said(&next, 12_000, 12_400), (12_000, 12_400));
    }

    /// Hours of calls by chance, always the same ones: what a side sends is late, stops, is given back in pauses. Every moment of
    /// its sound has its own time, no time runs back, and the way back leads to the same place.
    #[test]
    fn every_moment_of_the_sound_has_its_time_whatever_came_late() {
        let mut seed = 11_u64;
        let mut any = |below: u64| {
            seed = seed.wrapping_mul(6_364_136_223_846_793_005).wrapping_add(1_442_695_040_888_963_407);
            (seed >> 33) % below
        };
        for call in 0..60 {
            // The first one goes on for hours, held up all the time.
            let steps = if call == 0 { 40_000 } else { 400 };
            let ahead = Ahead::default();
            // Up to where the stream was given, and up to where the side was written (ms); where each piece of sound stands in both.
            let (mut given, mut written, mut pieces) = (0, 0, Vec::new());
            for _ in 0..steps {
                match any(4) {
                    // Time passes, and the side is given its silence.
                    0 => {
                        let to = written + any(3_000);
                        if to > given {
                            ahead.is(given * MS, 0);
                            given = to;
                        }
                    }
                    // Sound, at once or late; the beginning of a quiet piece may stay away.
                    _ => {
                        let (start, long) = (written + any(3) * any(400), 10 + any(900));
                        let away = if any(3) == 0 { given.saturating_sub(start).min(long) } else { 0 };
                        written = start + long;
                        if away < long {
                            ahead.is(given * MS, given.saturating_sub(start + away) * MS);
                            given = given.max(start + away);
                            pieces.push((given, start + away, long - away));
                            given += long - away;
                        }
                    }
                }
            }
            let mut last = 0;
            for (heard, was_said, long) in pieces {
                // A word of 2 ms at its beginning, in its middle and at its end; a shorter piece has no room for one.
                for at in [1, long / 2, long.saturating_sub(3)].into_iter().filter(|_| long >= 4) {
                    let (from, to) = said(&ahead, heard + at, heard + at + 2);
                    assert_eq!((from, to), (was_said + at, was_said + at + 2), "call {call}, at {heard} + {at}");
                    assert_eq!(ahead.heard_ms(from, to), (heard + at, heard + at + 2), "call {call}, back from {from}");
                }
                assert!(was_said >= last, "the call's time runs on");
                last = was_said + long;
            }
        }
    }
}
