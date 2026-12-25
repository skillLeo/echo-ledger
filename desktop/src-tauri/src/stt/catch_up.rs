//! A caption stream that goes on where a broken one stopped begins behind the call: what was said meanwhile waits
//! (`audio::live_feed`). It leaves here a little faster than it was said, as the engines ask (AssemblyAI hears at about
//! 1.25x, Soniox may drop a stream that is given much more at once), and long silences are left out, so the captions
//! are soon with the call again.

use std::time::Duration;

use tokio::time::Instant;

use super::handover::BYTES_PER_MS;
use super::stream::loudness;

/// How much faster than it was said waiting sound leaves.
const SPEED: f64 = 1.25;

/// This much may leave at once, so a stream that is with the call never waits.
const AT_ONCE: Duration = Duration::from_secs(2);

/// Of a silence this much is sent: an engine ends a line only when it hears the silence after it.
const SILENCE_SENT: Duration = Duration::from_millis(1500);

/// A frame of silence is left out only when this much behind it waits and is silent too: a word's soft beginning stays.
const BEFORE_A_WORD: Duration = Duration::from_millis(500);

/// Below this level (RMS of 16-bit samples, about -50 dBFS) a frame is silence: far below a soft voice.
const SILENT_RMS: f64 = 100.0;

/// What happens to the first frame that waits.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Next {
    Send,
    /// Silence nobody misses: it goes to nobody.
    LeaveOut,
    /// Too early: again then.
    Wait(Instant),
}

/// The pace of one socket.
#[derive(Debug)]
pub struct CatchUp {
    /// What may leave now, and when that was so.
    may: Duration,
    at: Instant,
    /// How long the sound that left has been silent.
    silent: Duration,
}

impl CatchUp {
    pub fn new(now: Instant) -> Self {
        Self { may: AT_ONCE, at: now, silent: Duration::ZERO }
    }

    /// For the first `frame_bytes` of `waiting`, which holds at least as much.
    pub fn next(&mut self, waiting: &[u8], frame_bytes: usize, now: Instant) -> Next {
        let ahead = (BEFORE_A_WORD.as_millis() as usize * BYTES_PER_MS as usize).max(frame_bytes);
        let silent = |sound: &[u8]| sound.chunks(frame_bytes).all(|frame| loudness(frame) < SILENT_RMS);
        let is_silent = silent(&waiting[..frame_bytes]);
        if is_silent && self.silent >= SILENCE_SENT && waiting.len() >= ahead && silent(&waiting[..ahead]) {
            return Next::LeaveOut;
        }
        self.may = (self.may + now.saturating_duration_since(self.at).mul_f64(SPEED)).min(AT_ONCE);
        self.at = now;
        let length = Duration::from_millis(frame_bytes as u64 / BYTES_PER_MS);
        if self.may < length {
            return Next::Wait(now + (length - self.may).div_f64(SPEED));
        }
        self.may -= length;
        self.silent = if is_silent { self.silent + length } else { Duration::ZERO };
        Next::Send
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    const FRAME: usize = 50 * BYTES_PER_MS as usize;

    fn sound(ms: usize, level: i16) -> Vec<u8> {
        level.to_le_bytes().repeat(ms * BYTES_PER_MS as usize / 2)
    }

    /// Everything of `waiting` through the pace: which milliseconds of it were sent, and how long that took.
    fn all(mut waiting: Vec<u8>) -> (Vec<usize>, Duration) {
        let start = Instant::now();
        let (mut now, mut pace) = (start, CatchUp::new(start));
        let (mut sent, mut at) = (Vec::new(), 0);
        while waiting.len() >= FRAME {
            match pace.next(&waiting, FRAME, now) {
                Next::Wait(until) => {
                    assert!(until > now, "a wait always ends later");
                    now = until;
                    continue;
                }
                Next::Send => sent.push(at),
                Next::LeaveOut => {}
            }
            waiting.drain(..FRAME);
            at += 50;
        }
        (sent, now - start)
    }

    #[test]
    fn what_waits_leaves_a_little_faster_than_it_was_said() {
        let (sent, took) = all(sound(12_000, 3_000));
        assert_eq!(sent.len(), 240, "not a word is left out");
        // Two seconds at once, ten at 1.25x.
        assert!((7_900..=8_100).contains(&took.as_millis()), "{took:?}");
    }

    #[test]
    fn a_stream_that_is_with_the_call_never_waits() {
        let start = Instant::now();
        let mut pace = CatchUp::new(start);
        for n in 0..2_000 {
            let now = start + Duration::from_millis(50 * n);
            let frame = sound(50, if n % 100 < 40 { 3_000 } else { 0 });
            assert_eq!(pace.next(&frame, FRAME, now), Next::Send, "frame {n}, a silent one too");
        }
    }

    #[test]
    fn a_long_silence_is_cut_short_and_the_word_after_it_keeps_its_soft_beginning() {
        let mut waiting = sound(1_000, 3_000);
        waiting.extend(sound(6_000, 20)); // the room
        waiting.extend(sound(100, 60)); // a breath
        waiting.extend(sound(1_000, 3_000));
        let (sent, _) = all(waiting);
        let silence: Vec<usize> = sent.iter().copied().filter(|at| (1_000..7_100).contains(at)).collect();
        assert_eq!(silence.iter().filter(|at| **at < 2_500).count(), 30, "the silence after the first words is heard");
        assert_eq!(silence.iter().find(|at| **at >= 2_500), Some(&6_650), "then nothing until half a second before the next word");
        assert_eq!(sent.iter().filter(|at| **at < 1_000 || **at >= 7_100).count(), 40, "and every word");
    }

    #[test]
    fn a_soft_voice_is_no_silence() {
        let (sent, _) = all(sound(8_000, 150));
        assert_eq!(sent.len(), 160);
    }
}
