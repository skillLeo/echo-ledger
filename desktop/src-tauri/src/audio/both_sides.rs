//! Both sides of a call for its captions alone ("Read only, keep nothing"): the microphone and the computer's sound go
//! to two caption streams and nowhere else. No recording is created, no file is written, and no sound waits here: what
//! comes while no stream is there is gone.
//!
//! A caption's time is worked out from the sound its stream was given, so both streams must run as long as the call
//! does. A side that is quiet can send nothing at all (Windows, while nothing plays). Its silence is filled in as time
//! passes, never in one piece at the end of a pause: a speech engine that gets a long piece at once falls behind for
//! minutes, and it closes a sentence only when it hears the silence after it. Sound that a busy computer holds up is no
//! silence (`quiet_side`). What comes for a moment that was filled in already goes behind the silence, as in a recording's
//! captions (`live_feed`); only when the captions connect again meanwhile, what is older than the new streams is gone. What
//! was said while its side was switched off goes to nobody, however late it comes.

use std::borrow::Cow;
use std::sync::atomic::{AtomicBool, AtomicU32, AtomicU64, Ordering};
use std::sync::mpsc::{Receiver, RecvTimeoutError, Sender, channel};
use std::sync::{Arc, Mutex, MutexGuard};
use std::thread::JoinHandle;
use std::time::{Duration, Instant};

use tokio::sync::mpsc::UnboundedSender;

use super::levels::LevelHistory;
use super::platform::{self, CaptureBackend, Streams};
use super::quiet_side::QuietSides;
use super::sleep::{SleepClock, SystemClock};
use super::timeline::{frames_to_nanos, nanos_to_frames, place_packet};
use super::types::{AudioChunk, CaptureError, Channel, TARGET_RATE};
use super::{dsp, health};
use crate::error::{AppError, AppResult};

const RATE: u64 = TARGET_RATE as u64;

/// How often the time is looked at while neither side sends anything.
pub const LOOK_EVERY: Duration = Duration::from_millis(100);

/// Jitter of a packet's time that changes nothing, in frames (5 ms, as in a recording).
const TOLERANCE: u64 = RATE / 200;

/// A packet this much later than the time that passed, in frames (1 s): the device's clock ran on while the computer
/// slept. The sleep is no part of the call.
const JUMP: u64 = RATE;

type Sinks = [Option<UnboundedSender<Vec<u8>>>; 2];

/// What the sound's thread shares with the app: the caption streams (they change when the captions connect again) and
/// how loud each side is now.
#[derive(Default)]
pub struct Link {
    sinks: Mutex<Sinks>,
    /// Counts the changes of the streams.
    version: AtomicU64,
    /// Each side's level (RMS 0-1, as `f32` bits), index [`Channel::index`].
    levels: [AtomicU32; 2],
    /// How loud each side was a moment ago: it tells on which side a sentence was said that both heard (`stt::echo`).
    were: Mutex<LevelHistory>,
    /// The sides the person switched off, index [`Channel::index`]: their streams get silence in place of their sound.
    quiet: [AtomicBool; 2],
    /// When a side that was off was switched on again. What was said before that goes to nobody, however late it comes.
    again: Mutex<[Option<Instant>; 2]>,
}

impl Link {
    fn again(&self) -> MutexGuard<'_, [Option<Instant>; 2]> {
        self.again.lock().unwrap_or_else(|p| p.into_inner())
    }

    fn sinks(&self) -> MutexGuard<'_, Sinks> {
        self.sinks.lock().unwrap_or_else(|p| p.into_inner())
    }

    /// The caption streams from now on; a side without one is heard by nobody.
    pub fn attach(&self, streams: Vec<(Channel, UnboundedSender<Vec<u8>>)>) {
        let mut sinks = self.sinks();
        *sinks = [None, None];
        for (channel, stream) in streams {
            sinks[channel.index()] = Some(stream);
        }
        self.version.fetch_add(1, Ordering::SeqCst);
    }

    /// No stream any more: what is said until the next one is heard by nobody and kept nowhere.
    pub fn detach(&self) {
        self.attach(Vec::new());
    }

    /// From now on this side is heard by nobody, or heard again. It holds for every stream until [`Link::hear_both`], also
    /// after a pause and when the captions connect again. When this is back, nothing more of a side that is off goes out.
    pub fn keep_quiet(&self, channel: Channel, quiet: bool) {
        let _sending = self.sinks();
        if self.quiet[channel.index()].swap(quiet, Ordering::SeqCst) && !quiet {
            self.again()[channel.index()] = Some(Instant::now());
        }
    }

    /// Another call begins: it has both sides.
    pub fn hear_both(&self) {
        for channel in [Channel::Mic, Channel::System] {
            self.keep_quiet(channel, false);
        }
    }

    /// Which sides are switched off ([the microphone, the computer]).
    pub fn quiet(&self) -> [bool; 2] {
        [0, 1].map(|side: usize| self.quiet[side].load(Ordering::SeqCst))
    }

    /// How loud each side is now ([the microphone, the computer]), for a meter.
    pub fn levels(&self) -> [f32; 2] {
        [0, 1].map(|side: usize| f32::from_bits(self.levels[side].load(Ordering::Relaxed)))
    }

    /// How loud each side was from `from_ms` to `to_ms` (Unix time in ms); none where a side sent nothing.
    pub fn levels_between(&self, from_ms: u64, to_ms: u64) -> [Option<f32>; 2] {
        self.were().levels(from_ms, to_ms)
    }

    fn were(&self) -> MutexGuard<'_, LevelHistory> {
        self.were.lock().unwrap_or_else(|p| p.into_inner())
    }

    fn set_level(&self, side: usize, level: f32) {
        self.levels[side].store(level.to_bits(), Ordering::Relaxed);
    }

    /// `silence` frames, then `sound`, to the side's stream.
    fn send(&self, side: usize, silence: u64, sound: &[f32]) {
        let mut sinks = self.sinks();
        let Some(stream) = &sinks[side] else { return };
        // Silence as long as the sound: a word's time stays its time.
        let (silence, sound) = if self.quiet[side].load(Ordering::SeqCst) { (silence + sound.len() as u64, &[][..]) } else { (silence, sound) };
        let mut bytes = Vec::with_capacity((silence as usize + sound.len()) * 2);
        bytes.resize(silence as usize * 2, 0);
        for &sample in sound {
            bytes.extend_from_slice(&dsp::f32_to_i16(sample).to_le_bytes());
        }
        if stream.send(bytes).is_err() {
            sinks[side] = None; // that stream has ended
        }
    }
}

/// Puts both sides' packets on one time (the clock passed in, nothing opened): how much of each side its stream was
/// given, in frames since the sound was opened.
#[derive(Debug, Default)]
pub struct BothSides {
    given: [u64; 2],
    /// Where each side's newest sound ended in the call's time. The next one begins there or later.
    said: [u64; 2],
    /// How far its stream is ahead of the call's time, because sound had to go behind silence.
    ahead: [u64; 2],
    /// The devices' time at frame 0, from the first packet that has a time.
    t0_ns: Option<u64>,
    /// Where the side that is furthest stood, and when (time awake).
    front: u64,
    front_at_ns: u64,
    /// The same for the packet that was the least late: by it the time never runs back when others come late.
    latest: (u64, u64),
    quiet: QuietSides,
    /// When each side was switched on again ([`Link::again`]), and the frame that was then: it is heard from there.
    again: [Option<Instant>; 2],
    heard_from: [u64; 2],
    /// The streams it gives to ([`Link::version`]).
    version: u64,
}

impl BothSides {
    /// The sound opens now (time awake).
    pub fn new(awake_ns: u64) -> Self {
        Self { front_at_ns: awake_ns, latest: (0, awake_ns), ..Self::default() }
    }

    /// The frame that is now.
    fn now(&self, awake_ns: u64) -> u64 {
        now(self.front, self.front_at_ns, awake_ns)
    }

    /// Its thread runs at this moment: said before anything else, so that a moment in which it stood still is seen.
    fn runs(&mut self, awake_ns: u64, link: &Link) {
        let (front, at_ns) = (self.front, self.front_at_ns);
        self.quiet.look(awake_ns, |then| now(front, at_ns, then));
        let again = *link.again();
        for (side, again) in again.into_iter().enumerate() {
            if again == self.again[side] {
                continue;
            }
            self.again[side] = again;
            let ago = again.map_or(0, |at| u64::try_from(at.elapsed().as_nanos()).unwrap_or(u64::MAX));
            self.heard_from[side] = now(self.latest.0, self.latest.1, awake_ns).saturating_sub(nanos_to_frames(ago, TARGET_RATE));
        }
    }

    /// Silence for the sides that send nothing, as far as they are silent.
    fn fill_quiet(&mut self, awake_ns: u64, link: &Link) {
        for side in 0..2 {
            self.fill(side, self.quiet.quiet_to(side, self.now(awake_ns), awake_ns), link);
        }
    }

    /// New streams begin at one moment on both sides, so neither starts with the other's lead.
    fn same_start(&mut self, link: &Link) {
        let version = link.version.load(Ordering::SeqCst);
        if version != self.version {
            self.version = version;
            self.given = [(self.given[0] - self.ahead[0]).max(self.given[1] - self.ahead[1]); 2];
            self.said = self.given;
            self.ahead = [0; 2];
        }
    }

    /// Silence for a side up to `frame`.
    fn fill(&mut self, side: usize, frame: u64, link: &Link) {
        if self.given[side] < frame {
            link.send(side, frame - self.given[side], &[]);
            link.set_level(side, 0.0);
            self.given[side] = frame;
            self.ahead[side] = 0;
        }
    }

    /// A packet from a device: to its side's stream, at its time; and silence for a side that has fallen behind.
    pub fn push(&mut self, chunk: &AudioChunk, awake_ns: u64, link: &Link) {
        self.same_start(link);
        self.runs(awake_ns, link);
        let len = chunk.samples.len();
        if len == 0 {
            return;
        }
        let side = chunk.channel.index();
        let given = self.given[side];
        // Where this side stands in the call's time.
        let stands = given - self.ahead[side];
        // It was captured just now: it ends about now.
        let arrived = now(self.latest.0, self.latest.1, awake_ns).saturating_sub(len as u64);
        let target = match chunk.ts_ns {
            None => stands,
            Some(ts) => {
                let t0 = *self.t0_ns.get_or_insert_with(|| ts.saturating_sub(frames_to_nanos(arrived.max(stands), TARGET_RATE)));
                let target = nanos_to_frames(ts.saturating_sub(t0), TARGET_RATE);
                if target > arrived.max(stands) + JUMP {
                    self.t0_ns = Some(t0 + frames_to_nanos(target - arrived.max(stands), TARGET_RATE));
                    arrived.max(stands)
                } else {
                    target
                }
            }
        };
        // Only what this side has sent already is cut, never what comes for a moment that was filled in.
        let place = place_packet(self.said[side], target, len, TOLERANCE);
        let start = self.said[side] + place.pad as u64;
        let mut sound = Cow::from(&chunk.samples[place.skip..place.skip + place.take]);
        if self.heard_from[side] > start {
            let off = (self.heard_from[side] - start).min(place.take as u64) as usize;
            sound.to_mut()[..off].fill(0.0);
        }
        let away = self.quiet.stays_away(side, &sound, given.saturating_sub(start));
        link.send(side, start.saturating_sub(given), &sound[away..]);
        let level = health::rms(&sound);
        link.set_level(side, level);
        link.were().push(chunk.channel, crate::stt::now_ms(), level);
        self.given[side] = given.max(start) + (place.take - away) as u64;
        self.said[side] = start + place.take as u64;
        self.ahead[side] = self.given[side] - self.said[side];
        self.quiet.sound(side, start, self.said[side]);
        if self.said[side] >= self.front {
            self.front = self.said[side];
            self.front_at_ns = awake_ns;
        }
        if self.said[side] >= now(self.latest.0, self.latest.1, awake_ns) {
            self.latest = (self.said[side], awake_ns);
        }
        self.fill_quiet(awake_ns, link);
    }

    /// Neither side sent anything for a moment: the call goes on, in silence.
    pub fn look(&mut self, awake_ns: u64, link: &Link) {
        self.same_start(link);
        self.runs(awake_ns, link);
        self.fill_quiet(awake_ns, link);
    }

    /// The sound closes (the end, or a pause): both streams stop at one moment, so they still fit when it opens again.
    pub fn close(&mut self, link: &Link) {
        self.same_start(link);
        let last = self.given[0].max(self.given[1]);
        for side in 0..2 {
            self.fill(side, last, link);
            link.set_level(side, 0.0);
        }
    }
}

/// The frame that is now, when the call stood at `front` at that moment.
fn now(front: u64, front_at_ns: u64, awake_ns: u64) -> u64 {
    front + nanos_to_frames(awake_ns.saturating_sub(front_at_ns), TARGET_RATE)
}

/// The sound's thread: until the devices have closed.
fn forward(chunks: &Receiver<AudioChunk>, link: &Link, clock: &dyn SleepClock) {
    let mut sides = BothSides::new(clock.read().awake_ns);
    loop {
        match chunks.recv_timeout(LOOK_EVERY) {
            Ok(chunk) if super::is_end_marker(&chunk) => break,
            Ok(chunk) => sides.push(&chunk, clock.read().awake_ns, link),
            Err(RecvTimeoutError::Timeout) => sides.look(clock.read().awake_ns, link),
            Err(RecvTimeoutError::Disconnected) => break,
        }
    }
    sides.close(link);
}

/// The microphone and the computer's sound, open for the captions of a call nobody records. They close when it is
/// dropped, whatever ended the call.
pub struct CallSound {
    backend: Box<dyn CaptureBackend>,
    /// Ends the thread, also when a device that hangs keeps its own sender.
    end: Sender<AudioChunk>,
    thread: Option<JoinHandle<()>>,
}

impl CallSound {
    /// Opens both; their sound goes to `link`'s streams.
    pub fn open(link: Arc<Link>) -> AppResult<Self> {
        Self::open_with(link, platform::start, Box::new(SystemClock))
    }

    /// [`Self::open`] with the devices and the clock passed in.
    pub fn open_with(link: Arc<Link>, start: impl FnOnce(Streams, Sender<AudioChunk>) -> Result<Box<dyn CaptureBackend>, CaptureError>, clock: Box<dyn SleepClock>) -> AppResult<Self> {
        let (tx, rx) = channel();
        // The thread first: were it not to start, no device was opened.
        let thread = std::thread::Builder::new().name("el-read-only".into()).spawn(move || forward(&rx, &link, clock.as_ref())).map_err(AppError::Io)?;
        // Refused, its sender goes and the thread ends by itself.
        let backend = start(Streams { mic: true, system: true }, tx.clone()).map_err(super::refused)?;
        Ok(Self { backend, end: tx, thread: Some(thread) })
    }

    /// Why the other side can't be heard while the microphone can; none while it is.
    pub fn other_side_failure(&self) -> Option<String> {
        self.backend.system_failure()
    }

    /// Opens the other side again; false when only a restart of the app would.
    pub fn retry_other_side(&mut self) -> bool {
        self.backend.retry_system()
    }
}

impl Drop for CallSound {
    fn drop(&mut self) {
        self.backend.stop();
        let _ = self.end.send(super::end_marker());
        if let Some(thread) = self.thread.take() {
            let _ = thread.join();
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::audio::quiet_side::BEHIND;
    use crate::audio::sleep::Reading;
    use crate::audio::types::BackendKind;
    use std::sync::atomic::AtomicBool;
    use tokio::sync::mpsc::{UnboundedReceiver, unbounded_channel};

    const MIC: usize = 0;
    const COMPUTER: usize = 1;
    const MS: u64 = 1_000_000;
    /// The devices' clock when the sound opens: anything, never 0.
    const DEVICE: u64 = 7_000_000_000;

    /// One side's stream as the engine gets it: read as it comes, never collected.
    struct Heard {
        stream: UnboundedReceiver<Vec<u8>>,
        frames: u64,
        /// Where each burst of sound began and ended, in frames of this stream.
        sound: Vec<(u64, u64)>,
        longest: usize,
    }

    impl Heard {
        fn read(&mut self) -> u64 {
            while let Ok(bytes) = self.stream.try_recv() {
                self.longest = self.longest.max(bytes.len() / 2);
                for sample in bytes.as_chunks::<2>().0 {
                    if *sample != [0, 0] {
                        match self.sound.last_mut() {
                            Some((_, end)) if *end == self.frames => *end += 1,
                            _ => self.sound.push((self.frames, self.frames + 1)),
                        }
                    }
                    self.frames += 1;
                }
            }
            self.frames
        }
    }

    fn streams(link: &Link) -> [Heard; 2] {
        let ((me, heard_me), (other, heard_other)) = (unbounded_channel(), unbounded_channel());
        link.attach(vec![(Channel::Mic, me), (Channel::System, other)]);
        [heard_me, heard_other].map(|stream| Heard { stream, frames: 0, sound: Vec::new(), longest: 0 })
    }

    fn chunk(channel: Channel, at_ms: u64, ms: u64, sample: f32) -> AudioChunk {
        AudioChunk { channel, samples: vec![sample; (ms * RATE / 1000) as usize], ts_ns: Some(DEVICE + at_ms * MS), discontinuity: false }
    }

    fn off_ms(frame: u64, ms: u64) -> u64 {
        frame.abs_diff(ms * RATE / 1000) * 1000 / RATE
    }

    #[test]
    fn half_an_hour_with_long_silences_on_one_side_keeps_both_on_time() {
        let link = Link::default();
        let [mut me, mut other] = streams(&link);
        let mut sides = BothSides::new(0);
        // The computer sends sound only while the other side speaks: 2 s at each of these minutes, from a clock that
        // runs 100 parts in a million fast. The microphone sends all the time.
        let speaks = [1_u64, 2, 9, 10, 21, 29].map(|minute| minute * 60_000 + 137);
        for at in (0..30 * 60_000).step_by(20) {
            let now = (at + 20) * MS;
            sides.push(&chunk(Channel::Mic, at, 20, 0.0), now, &link);
            if speaks.iter().any(|s| (*s..s + 2_000).contains(&at)) {
                sides.push(&chunk(Channel::System, at + at / 10_000, 20, 0.2), now, &link);
            }
            let (mine, theirs) = (me.read(), other.read());
            // As time passes: never further behind than it may be, so a sentence's silence comes right after it.
            assert!(mine.abs_diff(theirs) <= BEHIND + RATE / 50, "at {at} ms: {mine} and {theirs}");
        }
        assert_eq!(other.sound.len(), speaks.len(), "each time the other side spoke, in one piece: {:?}", other.sound);
        for (began, said) in other.sound.iter().zip(speaks) {
            assert!(off_ms(began.0, said) < 300, "said at {said} ms, in the stream {} ms off", off_ms(began.0, said));
        }
        assert!(me.sound.is_empty());
        assert!(me.longest.max(other.longest) <= TARGET_RATE as usize, "no piece longer than a second");
    }

    #[test]
    fn with_no_sound_from_either_side_the_time_still_passes() {
        let link = Link::default();
        let [mut me, mut other] = streams(&link);
        let mut sides = BothSides::new(0);
        sides.push(&chunk(Channel::Mic, 0, 20, 0.1), 20 * MS, &link);
        // No packet at all for ten minutes (the microphone is gone, nothing plays).
        for at in (100..600_000).step_by(100) {
            sides.look((20 + at) * MS, &link);
            assert!(off_ms(me.read(), at).max(off_ms(other.read(), at)) <= 420, "at {at} ms");
        }
        sides.push(&chunk(Channel::System, 600_000, 20, 0.2), 600_020 * MS, &link);
        other.read();
        assert!(off_ms(other.sound[0].0, 600_000) < 30, "{:?}", other.sound);
        assert!(me.longest.max(other.longest) <= TARGET_RATE as usize);
    }

    #[test]
    fn a_sleep_is_no_part_of_the_call() {
        let link = Link::default();
        let [mut me, mut other] = streams(&link);
        let mut sides = BothSides::new(0);
        for at in (0..2_000).step_by(20) {
            sides.push(&chunk(Channel::Mic, at, 20, 0.1), (at + 20) * MS, &link);
            sides.push(&chunk(Channel::System, at, 20, 0.2), (at + 20) * MS, &link);
        }
        // An hour asleep on a device clock that runs on; the time awake does not.
        for at in (2_000..3_000).step_by(20) {
            sides.push(&chunk(Channel::Mic, at + 3_600_000, 20, 0.1), (at + 20) * MS, &link);
            sides.push(&chunk(Channel::System, at + 3_600_000, 20, 0.2), (at + 20) * MS, &link);
        }
        assert!(off_ms(me.read(), 3_000) < 30 && off_ms(other.read(), 3_000) < 30, "{} and {}", me.frames, other.frames);
    }

    #[test]
    fn sound_that_arrives_late_is_whole() {
        let link = Link::default();
        let [_me, mut other] = streams(&link);
        let mut sides = BothSides::new(0);
        for at in (0..5_000).step_by(20) {
            sides.push(&chunk(Channel::Mic, at, 20, 0.1), (at + 20) * MS, &link);
            // The other side speaks from 2 s on; each packet comes 250 ms after it was said.
            if at >= 2_250 {
                sides.push(&chunk(Channel::System, at - 250, 20, 0.2), (at + 20) * MS, &link);
            }
        }
        other.read();
        assert_eq!(other.sound.len(), 1, "nothing cut out of it: {:?}", other.sound);
        assert!(off_ms(other.sound[0].0, 2_000) < 30, "{:?}", other.sound);
    }

    #[test]
    fn a_computer_that_is_held_up_loses_no_word_and_moves_none() {
        // Both sides send all the time, each a word of 0.4 s every 2 s. Then nothing comes for a while, and then all of it at
        // once, one side after the other; `looks`: the time was looked at meanwhile.
        let says = |side: usize, at: u64| if (at + 1_000 * side as u64) % 2_000 < 400 { 0.2 } else { 0.0 };
        for (held_ms, looks) in [500, 1_000, 2_000].into_iter().flat_map(|ms| [true, false].map(|looks| (ms, looks))) {
            let link = Link::default();
            let mut heard = streams(&link);
            let mut sides = BothSides::new(0);
            let mut waiting: [Vec<AudioChunk>; 2] = Default::default();
            for at in (0..20_000).step_by(20) {
                for (side, channel) in [Channel::Mic, Channel::System].into_iter().enumerate() {
                    waiting[side].push(chunk(channel, at, 20, says(side, at)));
                }
                let now = (at + 20) * MS;
                if (8_200..8_200 + held_ms).contains(&at) {
                    if looks && at % 100 == 0 {
                        sides.look(now, &link);
                    }
                    continue;
                }
                if at == 8_200 + held_ms {
                    sides.look(now, &link);
                }
                waiting.iter_mut().flat_map(|side| side.drain(..)).for_each(|chunk| sides.push(&chunk, now, &link));
            }
            for (side, heard) in heard.iter_mut().enumerate() {
                heard.read();
                let what = format!("side {side}, held up for {held_ms} ms, looked at: {looks}: {:?}", heard.sound);
                assert_eq!(heard.sound.len(), 10, "{what}");
                for (n, (from, to)) in heard.sound.iter().enumerate() {
                    let said = n as u64 * 2_000 + 1_000 * side as u64;
                    assert!(off_ms(*from, said) <= 30 && off_ms(*to, said + 400) <= 30, "the word said at {said} ms, {what}");
                }
            }
        }
    }

    #[test]
    fn a_side_whose_sound_alone_is_late_loses_no_word_and_stands_right_again() {
        // A word of 0.4 s every 2 s on both sides. The computer sends its quiet too (a Mac), or only its words (Windows).
        let says = |side: usize, at: u64| if (at + 1_000 * side as u64) % 2_000 < 400 { 0.2 } else { 0.0 };
        for (from, ms, on_windows) in [700, 1_200, 2_200, 9_100].into_iter().flat_map(|from| [500, 1_000, 2_000].map(|ms| (from, ms))).flat_map(|(from, ms)| [false, true].map(|w| (from, ms, w))) {
            let link = Link::default();
            let mut heard = streams(&link);
            let mut sides = BothSides::new(0);
            let mut waiting = Vec::new();
            for at in (0..20_000).step_by(20) {
                let now = (at + 20) * MS;
                sides.push(&chunk(Channel::Mic, at, 20, says(MIC, at)), now, &link);
                if !on_windows || says(COMPUTER, at) > 0.0 {
                    waiting.push(chunk(Channel::System, at, 20, says(COMPUTER, at)));
                }
                if !(from..from + ms).contains(&at) {
                    waiting.drain(..).for_each(|chunk| sides.push(&chunk, now, &link));
                }
            }
            for (side, heard) in heard.iter_mut().enumerate() {
                heard.read();
                let what = format!("side {side}, late by {ms} ms at {from} ms, on Windows: {on_windows}: {:?}", heard.sound);
                let sound: u64 = heard.sound.iter().map(|(from, to)| to - from).sum();
                assert_eq!(sound, 10 * RATE * 4 / 10, "no sound is missing, {what}");
                for (n, (began, _)) in heard.sound.iter().rev().take(3).enumerate() {
                    let said = 18_000 + 1_000 * side as u64 - n as u64 * 2_000;
                    assert!(off_ms(*began, said) <= 100, "the word said at {said} ms, {what}");
                }
            }
        }
    }

    #[test]
    fn what_was_said_while_a_side_was_off_goes_to_nobody_however_late_it_comes() {
        // The side is off from 10 s to 12.5 s. It says a word at 12.0 s, and one at 14.0 s when it is on again. Its sound is
        // late over the moment in which it is switched on, alone or together with the other side's.
        let says = |at: u64| if (12_000..12_400).contains(&at) || (14_000..14_400).contains(&at) { 0.2 } else { 0.0 };
        for (side, together, ms, on_windows) in [MIC, COMPUTER].into_iter().flat_map(|side| [false, true].map(|t| (side, t))).flat_map(|(side, t)| [700, 1_000, 2_000].map(|ms| (side, t, ms))).flat_map(|(side, t, ms)| [false, true].map(|w| (side, t, ms, w))) {
            let channels = [Channel::Mic, Channel::System];
            let link = Link::default();
            let mut heard = streams(&link);
            let mut sides = BothSides::new(0);
            let mut waiting: [Vec<AudioChunk>; 2] = Default::default();
            for at in (0..16_000).step_by(20) {
                if at == 10_000 || at == 12_500 {
                    link.keep_quiet(channels[side], at == 10_000);
                }
                let now = (at + 20) * MS;
                sides.look(now, &link);
                for one in [MIC, COMPUTER] {
                    let sound = if one == side { says(at) } else { 0.0 };
                    if !on_windows || one == MIC || sound > 0.0 {
                        waiting[one].push(chunk(channels[one], at, 20, sound));
                    }
                    if !((one == side || together) && (11_900..11_900 + ms).contains(&at)) {
                        waiting[one].drain(..).for_each(|chunk| sides.push(&chunk, now, &link));
                    }
                }
            }
            heard[side].read();
            let what = format!("side {side}, late by {ms} ms, both: {together}, on Windows: {on_windows}: {:?}", heard[side].sound);
            assert_eq!(heard[side].sound.len(), 1, "only what was said when it was on again, {what}");
            let (from, to) = heard[side].sound[0];
            assert_eq!(to - from, RATE * 4 / 10, "and all of it, {what}");
        }
    }

    #[test]
    fn a_side_that_was_switched_on_while_the_app_stood_still_is_heard_from_that_moment() {
        let link = Link::default();
        let [mut me, _other] = streams(&link);
        let mut sides = BothSides::new(0);
        link.keep_quiet(Channel::Mic, true);
        for at in (0..4_000).step_by(20) {
            sides.push(&chunk(Channel::Mic, at, 20, 0.2), (at + 20) * MS, &link);
        }
        // The app stands still from 4 s to 6 s, and the person switched it on at 5 s: a second ago when it runs again.
        link.keep_quiet(Channel::Mic, false);
        link.again()[MIC] = Instant::now().checked_sub(Duration::from_secs(1));
        for at in (4_000..6_000).step_by(20) {
            sides.push(&chunk(Channel::Mic, at, 20, 0.2), 6_000 * MS, &link);
        }
        me.read();
        assert_eq!(me.sound.len(), 1, "{:?}", me.sound);
        assert!(off_ms(me.sound[0].0, 5_000) <= 40 && off_ms(me.sound[0].1, 6_000) <= 40, "{:?}", me.sound);
    }

    #[test]
    fn late_sound_does_not_turn_the_time_back_so_the_next_word_is_no_sleep() {
        // Both sides are late from 9.1 s, the computer comes first, the microphone after it. On Windows the computer sends only
        // its words.
        let says = |side: usize, at: u64| if (at + 1_000 * side as u64) % 2_000 < 400 { 0.2 } else { 0.0 };
        for (ms, more) in [1_000, 1_500, 2_000].into_iter().flat_map(|ms| [0, 500].map(|more| (ms, more))) {
            let link = Link::default();
            let mut heard = streams(&link);
            let mut sides = BothSides::new(0);
            let mut waiting: [Vec<AudioChunk>; 2] = Default::default();
            for at in (0..20_000).step_by(20) {
                let now = (at + 20) * MS;
                sides.look(now, &link);
                for (side, channel, late) in [(COMPUTER, Channel::System, ms), (MIC, Channel::Mic, ms + more)] {
                    if side == MIC || says(side, at) > 0.0 {
                        waiting[side].push(chunk(channel, at, 20, says(side, at)));
                    }
                    if !(9_100..9_100 + late).contains(&at) {
                        waiting[side].drain(..).for_each(|chunk| sides.push(&chunk, now, &link));
                    }
                }
            }
            for (side, heard) in heard.iter_mut().enumerate() {
                heard.read();
                let what = format!("side {side}, late by {ms} ms, the microphone {more} ms more: {:?}", heard.sound);
                let sound: u64 = heard.sound.iter().map(|(from, to)| to - from).sum();
                assert_eq!(sound, 10 * RATE * 4 / 10, "no sound is missing, {what}");
                let said = 18_000 + 1_000 * side as u64;
                assert!(off_ms(heard.sound.last().unwrap().0, said) <= 100, "the last word was said at {said} ms, {what}");
            }
        }
    }

    #[test]
    fn new_streams_after_late_sound_begin_at_the_time_that_is_now() {
        let link = Link::default();
        let _first = streams(&link);
        let mut sides = BothSides::new(0);
        // The computer hums all the time, so nothing of it can be given back; its first second comes late.
        let mut both = |from: u64, to: u64, link: &Link| {
            for at in (from..to).step_by(20) {
                sides.push(&chunk(Channel::Mic, at, 20, 0.1), (at + 20) * MS, link);
                if at >= 1_200 {
                    let first = if at == 1_200 { 200 } else { at };
                    (first..=at).step_by(20).for_each(|late| sides.push(&chunk(Channel::System, late, 20, 0.2), (at + 20) * MS, link));
                }
            }
        };
        both(0, 4_000, &link);
        let [mut me, mut other] = streams(&link);
        both(4_000, 6_000, &link);
        assert_eq!((me.read(), other.read()), (RATE * 2, RATE * 2), "both have what was said since");
        assert_eq!((me.sound.len(), other.sound.len()), (1, 1), "in one piece");
    }

    #[test]
    fn new_streams_begin_at_one_moment_and_nothing_waits_for_them() {
        let link = Link::default();
        let [mut me, _other] = streams(&link);
        let mut sides = BothSides::new(0);
        for at in (0..1_000).step_by(20) {
            sides.push(&chunk(Channel::Mic, at, 20, 0.1), (at + 20) * MS, &link);
        }
        assert_eq!(me.read(), RATE);
        // The captions connect again: a second with nobody listening.
        link.detach();
        for at in (1_000..2_000).step_by(20) {
            sides.push(&chunk(Channel::Mic, at, 20, 0.1), (at + 20) * MS, &link);
        }
        let [mut me, mut other] = streams(&link);
        for at in (2_000..3_000).step_by(20) {
            sides.push(&chunk(Channel::Mic, at, 20, 0.1), (at + 20) * MS, &link);
            sides.push(&chunk(Channel::System, at, 20, 0.2), (at + 20) * MS, &link);
        }
        assert_eq!(me.read(), RATE, "only what was said since");
        assert_eq!(other.read(), RATE);
        assert!(other.sound[0].0 <= TOLERANCE, "the other side's words are at their time: {:?}", other.sound);
    }

    #[test]
    fn a_side_that_is_switched_off_gives_silence_as_long_as_its_sound() {
        let link = Link::default();
        let [mut me, mut other] = streams(&link);
        let mut sides = BothSides::new(0);
        let mut both_speak = |from: u64, to: u64, link: &Link| {
            for at in (from..to).step_by(20) {
                sides.push(&chunk(Channel::Mic, at, 20, 0.2), (at + 20) * MS, link);
                sides.push(&chunk(Channel::System, at, 20, 0.2), (at + 20) * MS, link);
            }
        };
        both_speak(0, 1_000, &link);
        link.keep_quiet(Channel::Mic, true);
        assert_eq!(link.quiet(), [true, false]);
        both_speak(1_000, 3_000, &link);
        link.keep_quiet(Channel::Mic, false);
        both_speak(3_000, 4_000, &link);
        assert_eq!(me.read(), other.read(), "no moment is missing");
        assert_eq!((me.sound.len(), other.sound.len()), (2, 1), "{:?} and {:?}", me.sound, other.sound);
        assert!(off_ms(me.sound[0].1, 1_000) <= 20 && off_ms(me.sound[1].0, 3_000) <= 20, "in its place again: {:?}", me.sound);

        // The captions connect again: who is off stays off. Only another call has both sides.
        link.keep_quiet(Channel::System, true);
        let [mut me, mut other] = streams(&link);
        both_speak(4_000, 5_000, &link);
        me.read();
        other.read();
        assert!(!me.sound.is_empty() && other.sound.is_empty() && other.frames > 0);
        link.hear_both();
        both_speak(5_000, 6_000, &link);
        other.read();
        assert!(!other.sound.is_empty());
    }

    #[test]
    fn both_streams_stop_together_and_the_levels_fall() {
        let link = Link::default();
        let [mut me, mut other] = streams(&link);
        let mut sides = BothSides::new(0);
        sides.push(&chunk(Channel::Mic, 0, 100, 0.5), 100 * MS, &link);
        assert!(link.levels()[MIC] > 0.4 && link.levels()[COMPUTER] == 0.0, "{:?}", link.levels());
        sides.close(&link);
        assert_eq!((me.read(), other.read()), (RATE / 10, RATE / 10));
        assert_eq!(link.levels(), [0.0, 0.0]);
    }

    /// The devices of a test: counts how often they were opened, and says whether they are open.
    struct Pretend {
        open: Arc<AtomicBool>,
        chunks: Option<Sender<AudioChunk>>,
    }

    impl CaptureBackend for Pretend {
        fn kind(&self) -> BackendKind {
            BackendKind::Mock
        }
        fn stop(&mut self) {
            self.chunks = None;
            self.open.store(false, Ordering::SeqCst);
        }
    }

    struct Still;

    impl SleepClock for Still {
        fn read(&self) -> Reading {
            Reading::default()
        }
    }

    #[test]
    fn the_devices_close_when_the_call_s_sound_goes() {
        let link = Arc::new(Link::default());
        let [mut me, mut other] = streams(&link);
        let open = Arc::new(AtomicBool::new(false));
        let asked = open.clone();
        let sound = CallSound::open_with(
            link.clone(),
            |streams, chunks| {
                assert_eq!(streams, Streams { mic: true, system: true });
                asked.store(true, Ordering::SeqCst);
                chunks.send(chunk(Channel::Mic, 0, 100, 0.5)).unwrap();
                chunks.send(chunk(Channel::System, 0, 50, 0.5)).unwrap();
                Ok(Box::new(Pretend { open: asked, chunks: Some(chunks) }))
            },
            Box::new(Still),
        )
        .unwrap();
        assert!(open.load(Ordering::SeqCst));
        drop(sound);
        assert!(!open.load(Ordering::SeqCst), "the microphone's light is off");
        assert_eq!((me.read(), other.read()), (RATE / 10, RATE / 10), "all that was heard went on, and both end together");
        assert_eq!(link.levels(), [0.0, 0.0]);
    }

    #[test]
    fn devices_that_refuse_open_nothing() {
        let link = Arc::new(Link::default());
        let refused = CallSound::open_with(link.clone(), |_, _| Err(CaptureError::Permission("the microphone".into())), Box::new(Still));
        assert!(refused.is_err());
        // The thread has let go of everything: only this test holds the link.
        for _ in 0..200 {
            if Arc::strong_count(&link) == 1 {
                return;
            }
            std::thread::sleep(Duration::from_millis(10));
        }
        panic!("its thread runs on");
    }

    #[test]
    fn this_file_knows_no_file_and_no_recording() {
        let source = include_str!("both_sides.rs");
        let code = &source[..source.find("#[cfg(test)]").expect("the tests")];
        for writer in ["std::fs", "std::path", "Path", "File", "Recorder", "MonoWav", "storage", "eprintln", "println", "log::"] {
            assert!(!code.contains(writer), "{writer}");
        }
    }
}
