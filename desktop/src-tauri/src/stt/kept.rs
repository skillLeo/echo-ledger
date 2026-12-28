//! The sound of a call while nothing hears it (MA-06). A stream that breaks is opened again some seconds later: what was
//! said in between, and the line it was in the middle of, are kept here and go to the new stream first, so no line is
//! lost and none comes twice. In memory only, only while captions listen, never more than [`KEPT_MAX`] of a side, and
//! gone with the recording.
//!
//! The capture gives its sound to [`Kept::push`] for the whole recording. A run gets it with [`Kept::hand`], what is kept
//! first; what its engine has finished is forgotten ([`Kept::finished`]). The words of the run are timed from the first
//! sound it gets.

use std::collections::VecDeque;
use std::sync::atomic::AtomicBool;
use std::sync::{Arc, Mutex, MutexGuard};
use std::time::{Duration, Instant};

use madad_ear::line_sound::LineSounds;
use tokio::sync::mpsc::{UnboundedSender, unbounded_channel};

use super::handover::{BYTES_PER_MS, Timeline};
use super::stream::voiced;
use crate::audio::live_feed::LiveSink;
use crate::audio::timeline::Ahead;
use crate::audio::types::Channel;

/// The most kept of one side: the stream's tries after a drop take this long together (`one_stream::BACKOFF`), and an
/// engine that is sent more takes minutes to catch up. The newest is kept.
pub const KEPT_MAX: Duration = Duration::from_secs(120);

/// The same for captions that wait for an engine with room ([`Kept::at_most`]).
pub const FOR_ROOM: Duration = Duration::from_secs(60);

/// Of a side that is quiet: enough for the first sound of a word.
const BEFORE_A_WORD: Duration = Duration::from_millis(500);

/// After the end an engine gave a line, its last word may sound on: the new stream starts in the pause after it, when there
/// is one so near.
const LAST_WORD_RINGS: Duration = Duration::from_millis(300);

fn bytes_of(length: Duration) -> usize {
    length.as_millis() as usize * BYTES_PER_MS as usize
}

/// The sound of one side. All places are bytes on the recording's clock: a piece of a device's sound is no whole number of
/// milliseconds, and hundreds of thousands of them come in a call. When sound came late, the capture gives more than was
/// recorded, and all places are ahead by that ([`Ahead`]); a time that comes from outside is one of the recording.
#[derive(Default)]
struct Side {
    /// Where the kept sound starts, or the next would.
    from: usize,
    sound: VecDeque<Vec<u8>>,
    bytes: usize,
    /// Kept chunks loud enough to be speech.
    voiced: usize,
    /// The run that hears it.
    to: Option<UnboundedSender<Vec<u8>>>,
    /// What the words of that run are timed by.
    clock: Option<Arc<Timeline>>,
    ahead: Arc<Ahead>,
}

impl Side {
    fn starts_ms(&self) -> u64 {
        self.from as u64 / BYTES_PER_MS
    }

    fn end(&self) -> usize {
        self.from + self.bytes
    }

    fn keep(&mut self, chunk: Vec<u8>, longest: Duration) {
        self.bytes += chunk.len();
        self.voiced += usize::from(voiced(&chunk));
        self.sound.push_back(chunk);
        let most = if self.voiced == 0 { BEFORE_A_WORD } else { longest };
        while self.bytes > bytes_of(most) && self.sound.len() > 1 {
            self.forget_one();
        }
    }

    fn forget_one(&mut self) {
        let Some(chunk) = self.sound.pop_front() else { return };
        self.bytes -= chunk.len();
        self.voiced -= usize::from(voiced(&chunk));
        self.from += chunk.len();
    }

    /// Nothing before `place` is needed any more.
    fn forget_before(&mut self, place: usize) {
        while self.sound.front().is_some_and(|chunk| self.from + chunk.len() <= place) {
            self.forget_one();
        }
        // The rest of the chunk the place lies in: whole samples of it.
        let into = place.saturating_sub(self.from) & !1;
        if into > 0
            && let Some(first) = self.sound.front_mut()
        {
            let was = voiced(first);
            first.drain(..into);
            self.voiced = self.voiced + usize::from(voiced(first)) - usize::from(was);
            self.bytes -= into;
            self.from += into;
        }
    }
}

/// Both sides of one recording.
pub struct Kept {
    recording: String,
    sides: Mutex<[Side; 2]>,
    sounds: Option<Arc<LineSounds>>,
    /// The most kept of a side.
    longest: Duration,
}

impl Kept {
    /// For `recording`, `at_ms` into it.
    pub fn new(recording: &str, at_ms: u64) -> Self {
        let side = || Side { from: bytes_of(Duration::from_millis(at_ms)), ..Side::default() };
        Self { recording: recording.to_string(), sides: Mutex::new([side(), side()]), sounds: None, longest: KEPT_MAX }
    }

    /// The same, and all sound that passes is measured for the lines of the recording.
    pub fn measured_by(self, sounds: Arc<LineSounds>) -> Self {
        for channel in [Channel::Mic, Channel::System] {
            let ahead = self.sides()[channel.index()].ahead.clone();
            sounds.places(channel, move |from_ms, to_ms| ahead.heard_ms(from_ms, to_ms));
        }
        Self { sounds: Some(sounds), ..self }
    }

    /// The same, keeping no more than `longest` of a side.
    pub fn at_most(self, longest: Duration) -> Self {
        Self { longest, ..self }
    }

    pub fn recording(&self) -> &str {
        &self.recording
    }

    /// The sender the capture gives `channel`'s sound to, for as long as the recording runs. `listening`: captions (or a
    /// Call Assistant) hear the call now.
    pub fn feed(self: &Arc<Self>, channel: Channel, listening: impl Fn() -> bool + Send + 'static) -> UnboundedSender<Vec<u8>> {
        let (input, mut from) = unbounded_channel();
        let kept = self.clone();
        tokio::spawn(async move {
            while let Some(chunk) = from.recv().await {
                kept.push(channel, chunk, listening());
            }
        });
        input
    }

    /// `input` ([`Self::feed`]) as the capture takes it. A side that has been quiet, or a recorder that is behind, begins
    /// later than it was asked for: the recorder says where, before the first sound.
    pub fn sink(self: &Arc<Self>, channel: Channel, input: UnboundedSender<Vec<u8>>) -> LiveSink {
        let kept = self.clone();
        LiveSink {
            to: input,
            begins: Some(Arc::new(move |ms, behind| kept.begins_at(channel, ms, behind))),
            since: None,
            // What a next stream needs is kept here: the capture keeps nothing beside it.
            listens: Some(Arc::new(AtomicBool::new(false))),
            ahead: Some(self.sides()[channel.index()].ahead.clone()),
        }
    }

    fn begins_at(&self, channel: Channel, ms: u64, behind_ms: u64) {
        let side = &mut self.sides()[channel.index()];
        side.from = bytes_of(Duration::from_millis(ms));
        if let Some(clock) = &side.clock {
            clock.begins_at(ms, behind_ms);
        }
    }

    fn sides(&self) -> MutexGuard<'_, [Side; 2]> {
        self.sides.lock().unwrap_or_else(|p| p.into_inner())
    }

    /// The next sound of `channel`. Not `listening` (captions are off): it goes to the run, which keeps it from its engine
    /// (its gate), and nothing of it or before it is kept.
    pub fn push(&self, channel: Channel, chunk: Vec<u8>, listening: bool) {
        if let Some(sounds) = &self.sounds {
            // Before the engine has it, so that a line never ends first. Without the lock, which the recorder may wait for.
            let at = self.sides()[channel.index()].end();
            sounds.push(channel, at as u64 / 2, chunk.as_chunks().0.iter().map(|sample| i16::from_le_bytes(*sample)));
        }
        let side = &mut self.sides()[channel.index()];
        if let Some(to) = &side.to
            && to.send(chunk.clone()).is_err()
        {
            // Its stream is over: what comes now waits for the next one.
            side.to = None;
        }
        side.keep(chunk, self.longest);
        if !listening {
            let end = side.end();
            side.forget_before(end);
        }
    }

    /// `channel`'s sound goes to `to` from now on, all that is kept first. Returns where that starts on the recording's
    /// clock.
    pub fn hand(&self, channel: Channel, to: UnboundedSender<Vec<u8>>) -> u64 {
        let side = &mut self.sides()[channel.index()];
        for chunk in &side.sound {
            let _ = to.send(chunk.clone());
        }
        side.to = Some(to);
        side.starts_ms()
    }

    /// The words of the run that has `channel` since [`Self::hand`] are timed by `clock`.
    pub fn timed_by(&self, channel: Channel, clock: Arc<Timeline>) {
        let side = &mut self.sides()[channel.index()];
        let (now, kept) = (Instant::now(), Duration::from_millis(side.bytes as u64 / BYTES_PER_MS));
        clock.is_ahead_by(side.ahead.clone());
        clock.set(side.starts_ms(), now.checked_sub(kept).unwrap_or(now));
        side.clock = Some(clock);
    }

    /// The runs end: their sound ends here, and what comes waits for the next.
    pub fn park(&self) {
        for side in self.sides().iter_mut() {
            side.to = None;
            side.clock = None;
        }
    }

    /// The line that ended at `ms` is finished: the new stream never hears it again.
    pub fn finished(&self, channel: Channel, ms: u64) {
        let side = &mut self.sides()[channel.index()];
        let (_, heard_ms) = side.ahead.heard_ms(ms, ms);
        let place = bytes_of(Duration::from_millis(heard_ms)).min(side.end());
        side.forget_before(place);
        // Its last word may still sound a moment.
        let mut at = side.from;
        for chunk in &side.sound {
            if at > place + bytes_of(LAST_WORD_RINGS) {
                break;
            }
            if !voiced(chunk) {
                side.forget_before(at);
                break;
            }
            at += chunk.len();
        }
    }

    /// A line of an engine that says no times is finished: nothing before the last pause is needed any more.
    pub fn finished_before_the_pause(&self, channel: Channel) {
        let side = &mut self.sides()[channel.index()];
        let (mut at, mut pause) = (side.from, None);
        for chunk in &side.sound {
            if !voiced(chunk) {
                pause = Some(at);
            }
            at += chunk.len();
        }
        if let Some(pause) = pause {
            side.forget_before(pause);
        }
    }

    /// [`Self::sink`] for a side the capture kept some sound of itself, since `ms` of the recording: that comes first.
    pub fn sink_since(self: &Arc<Self>, channel: Channel, input: UnboundedSender<Vec<u8>>, ms: u64) -> LiveSink {
        LiveSink { since: Some(ms), ..self.sink(channel, input) }
    }

    /// How much of `channel` is kept now.
    pub fn kept(&self, channel: Channel) -> Duration {
        Duration::from_millis(self.sides()[channel.index()].bytes as u64 / BYTES_PER_MS)
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::stt::protocol::SttEvent;

    /// 100 ms of a voice, or of quiet; `n` tells one from another.
    fn voice(n: u8) -> Vec<u8> {
        [n, 0x10].repeat(1_600)
    }

    fn quiet() -> Vec<u8> {
        vec![0; 3_200]
    }

    fn all(from: &mut tokio::sync::mpsc::UnboundedReceiver<Vec<u8>>) -> Vec<Vec<u8>> {
        std::iter::from_fn(|| from.try_recv().ok()).collect()
    }

    #[test]
    fn the_line_a_stream_broke_in_and_the_gap_go_to_the_next_stream_first() {
        let kept = Kept::new("call", 5_000);
        let (first, mut heard) = unbounded_channel();
        assert_eq!(kept.hand(Channel::System, first), 5_000);
        for n in 1..=4 {
            kept.push(Channel::System, voice(n), true);
        }
        kept.push(Channel::System, quiet(), true);
        assert_eq!(all(&mut heard), [voice(1), voice(2), voice(3), voice(4), quiet()], "it hears everything as it comes");
        // A line ended after the fourth word; the next begins, and the stream breaks.
        kept.finished(Channel::System, 5_400);
        kept.push(Channel::System, voice(5), true);
        kept.park();
        kept.push(Channel::System, voice(6), true);
        assert_eq!(all(&mut heard), [voice(5)]);
        assert!(heard.is_closed(), "the old run hears that its sound ends here");
        let (next, mut heard) = unbounded_channel();
        assert_eq!(kept.hand(Channel::System, next), 5_400, "its words are timed from the first sound it gets");
        kept.push(Channel::System, voice(7), true);
        assert_eq!(all(&mut heard), [quiet(), voice(5), voice(6), voice(7)]);
        assert_eq!(kept.hand(Channel::Mic, unbounded_channel().0), 5_000, "the other side is its own");
    }

    #[test]
    fn a_side_that_is_ahead_forgets_what_a_line_of_the_recording_ended_and_no_more() {
        let sounds = Arc::new(LineSounds::new("call"));
        let kept = Arc::new(Kept::new("call", 0).measured_by(sounds.clone()));
        let ahead = kept.sink(Channel::System, unbounded_channel().0).ahead.unwrap();
        // Two words, 0.5 s of silence given too much, and what was said from 0.2 s on behind it.
        kept.push(Channel::System, voice(1), true);
        kept.push(Channel::System, voice(2), true);
        (0..5).for_each(|_| kept.push(Channel::System, quiet(), true));
        ahead.is(700 * 16, 500 * 16);
        (3..=16).for_each(|n| kept.push(Channel::System, voice(n), true));
        // The run that hears it times its words by the recording.
        let clock = Timeline::new(0, Instant::now());
        kept.timed_by(Channel::System, clock.clone());
        let mut event = SttEvent::Final { text: String::new(), start_ms: Some(700), end_ms: Some(900) };
        clock.place(&mut event);
        assert_eq!(event, SttEvent::Final { text: String::new(), start_ms: Some(200), end_ms: Some(400) });
        // A line sounded as its own words did, not as the silence that stands at its time.
        assert_eq!(sounds.of(Channel::System, 600, 1_000), Some(madad_record::record::Sound::Normal));
        assert_eq!(sounds.of(Channel::System, 100, 500), Some(madad_record::record::Sound::Gaps), "one that was cut in two by it says so");
        // A line ended with the fourth word, at 0.4 s of the recording. What follows waits for the next stream.
        kept.finished(Channel::System, 400);
        kept.park();
        let (next, mut heard) = unbounded_channel();
        assert_eq!(kept.hand(Channel::System, next), 900);
        assert_eq!(all(&mut heard), (5..=16).map(voice).collect::<Vec<_>>());
        let clock = Timeline::new(0, Instant::now());
        kept.timed_by(Channel::System, clock.clone());
        assert_eq!(clock.get().0, 400, "the next run begins at the fifth word");
    }

    #[test]
    fn the_new_stream_starts_in_the_pause_after_the_last_word() {
        let kept = Kept::new("call", 0);
        for chunk in [voice(1), voice(2), quiet(), voice(3)] {
            kept.push(Channel::Mic, chunk, true);
        }
        // The engine ended the word 60 ms before its sound did.
        kept.finished(Channel::Mic, 140);
        let (to, mut heard) = unbounded_channel();
        assert_eq!(kept.hand(Channel::Mic, to), 200);
        assert_eq!(all(&mut heard), [quiet(), voice(3)]);
        // No pause near: from the end the engine said, in the middle of a chunk.
        let kept = Kept::new("call", 0);
        (1..=6).for_each(|n| kept.push(Channel::Mic, voice(n), true));
        kept.finished(Channel::Mic, 140);
        let (to, mut heard) = unbounded_channel();
        assert_eq!(kept.hand(Channel::Mic, to), 140);
        assert_eq!(all(&mut heard)[0], voice(2)[40 * 32..]);
        // A time before what is kept, and one after all there is, change nothing they should not.
        kept.finished(Channel::Mic, 10);
        assert_eq!(kept.kept(Channel::Mic), Duration::from_millis(460));
        kept.finished(Channel::Mic, 99_000);
        assert_eq!((kept.kept(Channel::Mic), kept.hand(Channel::Mic, unbounded_channel().0)), (Duration::ZERO, 600));
    }

    #[test]
    fn a_quiet_side_keeps_a_moment_and_a_side_that_speaks_two_minutes_at_most() {
        let kept = Kept::new("call", 0);
        (0..100).for_each(|_| kept.push(Channel::Mic, quiet(), true));
        assert_eq!(kept.kept(Channel::Mic), BEFORE_A_WORD);
        assert_eq!(kept.hand(Channel::Mic, unbounded_channel().0), 9_500);
        kept.park();
        (0..3_000).for_each(|_| kept.push(Channel::Mic, voice(1), true));
        assert_eq!(kept.kept(Channel::Mic), KEPT_MAX);
        assert_eq!(kept.hand(Channel::Mic, unbounded_channel().0), 10_000 + 300_000 - 120_000);
    }

    /// 512 frames of a device at 48 kHz are 170 or 171 samples here: 10.67 ms.
    #[test]
    fn ten_minutes_of_a_device_s_own_pieces_stand_where_they_were_said() {
        for loud in [0, 0x10] {
            let kept = Kept::new("call", 5_000);
            let (mut said, mut finished) = (0, 0);
            for n in 0.. {
                let samples = (n + 1) * 512 / 3 - n * 512 / 3;
                said += samples as u64 * 2;
                kept.push(Channel::Mic, vec![loud; samples * 2], true);
                let now = said / BYTES_PER_MS;
                // A line every 7 seconds; the engine says a second later that it is finished.
                if loud > 0 && now >= finished + 8_000 {
                    finished += 7_000;
                    kept.finished(Channel::Mic, 5_000 + finished);
                }
                if now >= 600_000 {
                    break;
                }
            }
            let there = kept.kept(Channel::Mic).as_millis() as u64;
            let starts = kept.hand(Channel::Mic, unbounded_channel().0);
            assert!((starts + there).abs_diff(5_000 + said / BYTES_PER_MS) <= 1, "{starts} + {there}");
            if loud > 0 {
                assert!(starts.abs_diff(5_000 + finished) <= 1, "{starts}: all of the line that is not finished");
            }
        }
    }

    #[test]
    fn nothing_said_while_captions_are_off_is_kept() {
        let kept = Kept::new("call", 0);
        kept.push(Channel::Mic, voice(1), true);
        kept.push(Channel::Mic, voice(2), false);
        assert_eq!(kept.kept(Channel::Mic), Duration::ZERO);
        kept.push(Channel::Mic, voice(3), true);
        let (to, mut heard) = unbounded_channel();
        assert_eq!(kept.hand(Channel::Mic, to), 200, "the clock goes on");
        assert_eq!(all(&mut heard), [voice(3)]);
    }

    #[test]
    fn a_line_without_times_is_finished_up_to_the_last_pause() {
        let kept = Kept::new("call", 0);
        for chunk in [voice(1), quiet(), voice(2), quiet(), voice(3)] {
            kept.push(Channel::Mic, chunk, true);
        }
        kept.finished_before_the_pause(Channel::Mic);
        let (to, mut heard) = unbounded_channel();
        assert_eq!(kept.hand(Channel::Mic, to), 300);
        assert_eq!(all(&mut heard), [quiet(), voice(3)]);
    }

    #[tokio::test]
    async fn the_capture_keeps_one_sender_over_every_break() {
        let kept = Arc::new(Kept::new("call", 0));
        let input = kept.feed(Channel::Mic, || true);
        let (to, mut heard) = unbounded_channel();
        kept.hand(Channel::Mic, to);
        input.send(voice(1)).unwrap();
        assert_eq!(heard.recv().await, Some(voice(1)));
        // The stream ended by itself: nobody parked it.
        drop(heard);
        input.send(voice(2)).unwrap();
        input.send(voice(3)).unwrap();
        while kept.kept(Channel::Mic) < Duration::from_millis(300) {
            tokio::task::yield_now().await;
        }
        let (to, mut heard) = unbounded_channel();
        kept.hand(Channel::Mic, to);
        assert_eq!(all(&mut heard), [voice(1), voice(2), voice(3)]);
    }

    #[test]
    fn captions_that_wait_for_room_keep_the_newest_minute() {
        let kept = Kept::new("call", 0).at_most(FOR_ROOM);
        for n in 0..700 {
            kept.push(Channel::System, voice((n % 200) as u8), true);
        }
        assert_eq!(kept.kept(Channel::System), Duration::from_secs(60));
        let (to, mut from) = unbounded_channel();
        assert_eq!(kept.hand(Channel::System, to), 10_000, "the oldest ten seconds gave way, and the times know it");
        assert_eq!(all(&mut from).first(), Some(&voice(100)));
    }
}
