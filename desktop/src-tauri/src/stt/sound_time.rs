//! What a socket was given and what the engine heard of it. An engine times each word by the sound it got. The socket
//! leaves some out (nobody listens for a moment, a start that takes long) and may add silence that keeps its session
//! open. So the engine's time of a word is turned back here into its time in the sound the socket was given, which is
//! every moment of the recording from the stream's start on ([`super::handover::Timeline`]).

use super::handover::BYTES_PER_MS;
use super::protocol::SttEvent;

/// An engine may time the first word after a gap this much before the gap's place in its sound (ms).
const EARLY_MS: u64 = 100;

/// One socket's sound, in bytes. No clock and no sound in it.
#[derive(Debug, Default)]
pub struct SoundTime {
    /// What the engine was sent.
    sent: u64,
    /// From this place in the engine's sound on, how far the given sound is ahead of it.
    ahead: Vec<(u64, i64)>,
}

impl SoundTime {
    /// A piece of the given sound went to the engine.
    pub fn sent(&mut self, bytes: usize) {
        self.sent += bytes as u64;
    }

    /// A piece of the given sound goes to nobody. It comes after `waiting` bytes that are still to be sent.
    pub fn left_out(&mut self, waiting: usize, bytes: usize) {
        let at = self.sent + waiting as u64;
        // Cut from the front of what waits, it brings every place behind it that much nearer.
        let behind = self.ahead.partition_point(|(place, _)| *place <= at);
        for (place, ahead) in &mut self.ahead[behind..] {
            *place = place.saturating_sub(bytes as u64).max(at);
            *ahead += bytes as i64;
        }
        self.moves(behind, at, bytes as i64);
    }

    /// Silence that nobody gave went to the engine.
    pub fn added(&mut self, bytes: usize) {
        self.sent += bytes as u64;
        self.moves(self.ahead.len(), self.sent, -(bytes as i64));
    }

    /// From `at` on the given sound is `by` further ahead; `before`: how many places stand before or at it.
    fn moves(&mut self, before: usize, at: u64, by: i64) {
        match self.ahead[..before].last_mut() {
            Some((last, ahead)) if *last == at => *ahead += by,
            last => {
                let ahead = last.map_or(0, |(_, ahead)| *ahead) + by;
                self.ahead.insert(before, (at, ahead));
            }
        }
    }

    /// The event with its words' times in the sound that was given.
    pub fn timed(&self, event: SttEvent) -> SttEvent {
        let SttEvent::Final { text, start_ms: Some(start), end_ms } = event else { return event };
        let end = end_ms.unwrap_or(start).max(start);
        let started = self.given(start, |at| at <= start || at < (start + EARLY_MS).min(end));
        let ended = self.given(end, |at| at < end || at <= start).max(started);
        SttEvent::Final { text, start_ms: Some(started), end_ms: end_ms.map(|_| ended) }
    }

    /// The engine's time `ms` in the given sound; `past`: whether it lies behind a place in the engine's sound (ms).
    fn given(&self, ms: u64, past: impl Fn(u64) -> bool) -> u64 {
        let ahead = self.ahead.iter().rev().find(|(at, _)| past(at / BYTES_PER_MS)).map_or(0, |(_, ahead)| *ahead);
        ms.saturating_add_signed(ahead / BYTES_PER_MS as i64)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    const PACKET: usize = 320; // 10 ms
    const SECOND: usize = 100 * PACKET;

    fn times(sound: &SoundTime, start: u64, end: u64) -> (u64, u64) {
        match sound.timed(SttEvent::Final { text: "five thousand".into(), start_ms: Some(start), end_ms: Some(end) }) {
            SttEvent::Final { start_ms: Some(start), end_ms: Some(end), .. } => (start, end),
            other => panic!("{other:?}"),
        }
    }

    #[test]
    fn a_word_after_captions_were_off_stands_where_it_was_said() {
        let mut sound = SoundTime::default();
        sound.sent(2 * SECOND);
        for _ in 0..3_000 {
            sound.left_out(0, PACKET); // thirty seconds, packet by packet
        }
        sound.sent(5 * SECOND);
        assert_eq!(times(&sound, 2_000, 2_400), (32_000, 32_400));
        assert_eq!(times(&sound, 4_000, 4_500), (34_000, 34_500));
        assert_eq!(times(&sound, 1_500, 1_900), (1_500, 1_900), "said before, though its text may come after");
        assert_eq!(times(&sound, 1_500, 2_000), (1_500, 2_000), "it ends where the gap begins");
        assert_eq!(times(&sound, 1_000, 3_000), (1_000, 33_000), "a turn with the gap in it");
        assert_eq!(times(&sound, 1_960, 2_600), (31_960, 32_600), "the engine puts its beginning a little early");

        for _ in 0..1_000 {
            sound.left_out(0, PACKET); // off a second time
        }
        sound.sent(SECOND);
        assert_eq!((times(&sound, 6_000, 6_500), times(&sound, 7_100, 7_300)), ((36_000, 36_500), (47_100, 47_300)));
    }

    #[test]
    fn what_waits_to_be_sent_stands_before_the_gap() {
        let mut sound = SoundTime::default();
        sound.sent(SECOND);
        sound.left_out(4 * PACKET, 10 * SECOND);
        sound.sent(5 * PACKET);
        assert_eq!(times(&sound, 1_000, 1_030), (1_000, 1_030));
        assert_eq!(times(&sound, 1_040, 1_050), (11_040, 11_050));
    }

    #[test]
    fn a_start_that_took_three_seconds_moves_every_word() {
        let mut sound = SoundTime::default();
        for _ in 0..200 {
            sound.left_out(0, PACKET); // of three seconds the last one is kept
        }
        sound.sent(SECOND);
        assert_eq!((times(&sound, 0, 200), times(&sound, 700, 900)), ((2_000, 2_200), (2_700, 2_900)));
    }

    #[test]
    fn a_cut_from_the_front_brings_the_gap_behind_it_nearer() {
        // Captions off for ten seconds while the start takes long, and on again: only the last second is kept.
        let mut sound = SoundTime::default();
        sound.left_out(SECOND, 10 * SECOND);
        for _ in 0..50 {
            sound.left_out(0, PACKET);
        }
        sound.sent(2 * SECOND);
        assert_eq!(times(&sound, 100, 300), (600, 800), "said before the gap");
        assert_eq!(times(&sound, 700, 900), (11_200, 11_400), "said after it");

        // The cut goes past the gap's place: everything kept was said after it.
        let mut sound = SoundTime::default();
        sound.left_out(SECOND, 10 * SECOND);
        for _ in 0..150 {
            sound.left_out(0, PACKET);
        }
        sound.sent(SECOND);
        assert_eq!((times(&sound, 0, 200), times(&sound, 700, 900)), ((11_500, 11_700), (12_200, 12_400)));
    }

    #[test]
    fn silence_that_keeps_the_session_open_is_no_time() {
        let mut sound = SoundTime::default();
        for _ in 0..12 {
            sound.sent(5 * SECOND);
            sound.added(10 * PACKET);
        }
        sound.sent(SECOND);
        assert_eq!(times(&sound, 61_300, 61_500), (60_100, 60_300), "a minute, and twelve times a tenth of a second");
        assert_eq!(times(&sound, 1_000, 1_200), (1_000, 1_200));
    }

    #[test]
    fn words_without_times_and_other_events_stay_as_they_are() {
        let mut sound = SoundTime::default();
        sound.left_out(0, SECOND);
        for event in [SttEvent::Final { text: "yes".into(), start_ms: None, end_ms: None }, SttEvent::Partial { text: "ye".into() }, SttEvent::Started] {
            assert_eq!(sound.timed(event.clone()), event);
        }
        let only_start = SttEvent::Final { text: "yes".into(), start_ms: Some(10), end_ms: None };
        assert_eq!(sound.timed(only_start), SttEvent::Final { text: "yes".into(), start_ms: Some(1_010), end_ms: None });
    }
}
