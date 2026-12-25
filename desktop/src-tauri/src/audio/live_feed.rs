//! What the caption streams of a recording are given: every moment of it, in order, so that a word's time in the stream
//! is its time in the recording.
//!
//! A stream times each word by the sound it was given. A side that is quiet can send nothing at all (Windows, while
//! nothing plays), so its silence is filled in here as time passes. Never in one piece once the side is heard again: a
//! speech engine that gets a long piece at once falls behind, and it closes a sentence only when it hears the silence
//! after it. And a stream begins some time after it was asked for: it is told where in the recording ([`LiveSink`]).

use std::sync::Arc;

use tokio::sync::mpsc::UnboundedSender;

use super::dsp::f32_to_i16;
use super::timeline::nanos_to_frames;
use super::types::{Channel, TARGET_RATE};

/// How far a quiet side's stream stays behind the recording, in frames (0.3 s): its next sound may arrive that late and
/// still stands where it was said.
pub const BEHIND: u64 = TARGET_RATE as u64 * 3 / 10;

/// A side's caption stream.
#[derive(Clone)]
pub struct LiveSink {
    pub to: UnboundedSender<Vec<u8>>,
    /// Told once, before the first sound: where in the recording the stream begins (ms).
    pub begins: Option<Arc<dyn Fn(u64) + Send + Sync>>,
}

impl From<UnboundedSender<Vec<u8>>> for LiveSink {
    fn from(to: UnboundedSender<Vec<u8>>) -> Self {
        Self { to, begins: None }
    }
}

struct Stream {
    to: UnboundedSender<Vec<u8>>,
    /// Up to which frame of the recording it was given.
    given: u64,
}

/// The streams of both sides (index [`Channel::index`]). No device, no file and no clock: the recorder tells what it
/// wrote and what time it is.
#[derive(Default)]
pub struct LiveFeed {
    streams: [Option<Stream>; 2],
    /// The sides whose sound goes to nobody: their streams are given silence in its place, so a word's time stays its time.
    quiet: [bool; 2],
    /// Where the recording stood (the side that is furthest), and when that was (time awake); no time while it is
    /// paused or has not begun, for then no time passes in it.
    front: u64,
    front_at_ns: Option<u64>,
}

impl LiveFeed {
    /// The frame that is now.
    fn now(&self, awake_ns: u64) -> u64 {
        self.front + self.front_at_ns.map_or(0, |at| nanos_to_frames(awake_ns.saturating_sub(at), TARGET_RATE))
    }

    /// The side's stream from now on (none: nobody hears it), the side written up to frame `written`. It begins there, or
    /// where a side that has been quiet for longer would stand. The stream the side has already goes on as it was.
    pub fn attach(&mut self, channel: Channel, sink: Option<LiveSink>, written: u64, awake_ns: u64) {
        let from = written.max(self.now(awake_ns).saturating_sub(BEHIND));
        let stream = &mut self.streams[channel.index()];
        let Some(LiveSink { to, begins }) = sink else {
            *stream = None;
            return;
        };
        if stream.as_ref().is_some_and(|s| s.to.same_channel(&to)) {
            return;
        }
        if let Some(begins) = begins {
            begins(from * 1000 / TARGET_RATE as u64);
        }
        *stream = Some(Stream { to, given: from });
    }

    /// `silence` frames, then `sound`.
    fn send(&mut self, side: usize, silence: u64, sound: &[f32]) {
        let Some(stream) = &mut self.streams[side] else { return };
        let mut bytes = Vec::with_capacity((silence as usize + sound.len()) * 2);
        bytes.resize(silence as usize * 2, 0);
        for &sample in sound {
            bytes.extend_from_slice(&f32_to_i16(sample).to_le_bytes());
        }
        stream.given += silence + sound.len() as u64;
        if stream.to.send(bytes).is_err() {
            self.streams[side] = None; // caption stream ended
        }
    }

    fn fill_to(&mut self, frame: u64) {
        for side in 0..2 {
            let missing = self.streams[side].as_ref().map_or(0, |s| frame.saturating_sub(s.given));
            if missing > 0 {
                self.send(side, missing, &[]);
            }
        }
    }

    /// From now on this side's sound stays here (`quiet`), or goes to its stream again.
    pub fn keep_quiet(&mut self, channel: Channel, quiet: bool) {
        self.quiet[channel.index()] = quiet;
    }

    /// The recorder wrote `sound` at frame `start` of this side. Sound is never cut: one that comes later than
    /// [`BEHIND`] goes behind the silence already given. The next moment in which this side sends nothing is shorter by
    /// as much; until then its words stand that much later. A packet of quiet sound is sound here too. One that came
    /// without a time (Windows, now and then) after such a moment is late in the same way: the file has it at the end of
    /// what this side had written, the captions behind the silence, which is about when it was said.
    pub fn sound(&mut self, channel: Channel, start: u64, sound: &[f32]) {
        let side = channel.index();
        let missing = self.streams[side].as_ref().map_or(0, |s| start.saturating_sub(s.given));
        if self.quiet[side] {
            self.send(side, missing + sound.len() as u64, &[]);
        } else {
            self.send(side, missing, sound);
        }
    }

    /// The recording stands at frame `front` now: a side that sent nothing for a while is given its silence.
    pub fn reached(&mut self, front: u64, awake_ns: u64) {
        if front > self.front || self.front_at_ns.is_none() {
            self.front = front.max(self.front);
            self.front_at_ns = Some(awake_ns);
        }
        self.look(awake_ns);
    }

    /// Time passed and nothing came from either side.
    pub fn look(&mut self, awake_ns: u64) {
        self.fill_to(self.now(awake_ns).saturating_sub(BEHIND));
    }

    /// The recording is paused at frame `at`, both sides evened out there: until it goes on no time passes in it.
    pub fn paused(&mut self, at: u64) {
        self.fill_to(at);
        self.front = at;
        self.front_at_ns = None;
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::audio::recorder::Recorder;
    use crate::audio::sleep::{Reading, SleepClock};
    use crate::audio::types::AudioChunk;
    use std::sync::Mutex;
    use std::sync::atomic::{AtomicU64, Ordering};
    use tokio::sync::mpsc::{UnboundedReceiver, unbounded_channel};

    const RATE: u64 = TARGET_RATE as u64;
    /// A packet of 10 ms.
    const PACKET: u64 = RATE / 100;
    const PACKET_NS: u64 = 10_000_000;

    /// A clock the test moves by hand (time awake, ns).
    #[derive(Clone, Default)]
    struct Hand(Arc<AtomicU64>);

    impl SleepClock for Hand {
        fn read(&self) -> Reading {
            Reading { awake_ns: self.0.load(Ordering::SeqCst), asleep_ns: 0 }
        }
    }

    /// A recording in 10 ms steps: what each side sends in each step (its loudness; none: no packet at all).
    struct Call {
        recorder: Recorder,
        clock: Hand,
        step: u64,
        _dir: tempfile::TempDir,
    }

    impl Call {
        fn new() -> Self {
            let dir = tempfile::tempdir().unwrap();
            let clock = Hand::default();
            let recorder = Recorder::create(dir.path(), false).unwrap().with_sleep_clock(Box::new(clock.clone()));
            Self { recorder, clock, step: 0, _dir: dir }
        }

        fn step(&mut self, mic: Option<f32>, system: Option<f32>) {
            for (channel, loud) in [(Channel::Mic, mic), (Channel::System, system)] {
                if let Some(loud) = loud {
                    let ts_ns = Some(7_000_000_000 + self.step * PACKET_NS);
                    self.recorder.push(AudioChunk { channel, samples: vec![loud; PACKET as usize], ts_ns, discontinuity: false }).unwrap();
                }
            }
            self.step += 1;
            self.clock.0.store(self.step * PACKET_NS, Ordering::SeqCst);
            self.recorder.look();
        }

        fn seconds(&mut self, seconds: u64, mic: Option<f32>, system: Option<f32>) {
            for _ in 0..seconds * 100 {
                self.step(mic, system);
            }
        }

        /// The side's stream from now on, and where it was told that it begins.
        fn listen(&mut self, channel: Channel) -> Listener {
            let (to, from) = unbounded_channel();
            let begins = Arc::new(Mutex::new(Vec::new()));
            let told = begins.clone();
            self.recorder.attach_live(channel, Some(LiveSink { to, begins: Some(Arc::new(move |ms| told.lock().unwrap().push(ms))) }));
            Listener { from, begins }
        }
    }

    struct Listener {
        from: UnboundedReceiver<Vec<u8>>,
        begins: Arc<Mutex<Vec<u64>>>,
    }

    impl Listener {
        /// When each sound of the stream begins, as a caption's time is worked out (ms), and the longest piece (ms).
        fn heard(&mut self) -> (Vec<u64>, u64) {
            let begins = self.begins.lock().unwrap().clone();
            assert_eq!(begins.len(), 1, "told once where it begins");
            let (mut starts, mut at, mut longest, mut quiet) = (Vec::new(), begins[0] * RATE / 1000, 0, true);
            while let Ok(bytes) = self.from.try_recv() {
                longest = longest.max(bytes.len() as u64 / 32);
                for sample in bytes.as_chunks::<2>().0 {
                    let loud = i16::from_le_bytes(*sample) != 0;
                    if loud && quiet {
                        starts.push(at * 1000 / RATE);
                    }
                    quiet = !loud;
                    at += 1;
                }
            }
            (starts, longest)
        }
    }

    /// Ten times one second of sound and three of nothing, first after `lead` seconds: when each is said (ms).
    fn said(lead: u64) -> Vec<u64> {
        (0..10).map(|n| (lead + n * 4) * 1000).collect()
    }

    fn all_right(heard: &[u64], said: &[u64], what: &str) {
        assert_eq!(heard.len(), said.len(), "{what}: {heard:?}");
        for (heard, said) in heard.iter().zip(said) {
            assert!(heard.abs_diff(*said) <= 100, "{what}: a line said at {said} ms stands at {heard} ms");
        }
    }

    #[test]
    fn a_line_after_a_quiet_time_stands_where_it_was_said_on_windows_and_on_a_mac() {
        // Windows sends nothing while the other side is quiet, a Mac sends silence.
        for (quiet, what) in [(None, "Windows"), (Some(0.0), "Mac")] {
            let mut call = Call::new();
            let mut stream = call.listen(Channel::System);
            for _ in 0..10 {
                call.seconds(1, Some(0.0), Some(0.5));
                call.seconds(3, Some(0.0), quiet);
            }
            let (heard, longest) = stream.heard();
            all_right(&heard, &said(0), what);
            assert!(longest <= 310, "{what}: no long piece at once ({longest} ms)");
        }
    }

    #[test]
    fn it_holds_with_no_microphone_beside_it() {
        // A voice note of this computer's sound: while it is quiet no packet comes at all.
        let mut call = Call::new();
        let mut stream = call.listen(Channel::System);
        for _ in 0..10 {
            call.seconds(1, None, Some(0.5));
            call.seconds(3, None, None);
        }
        let (heard, longest) = stream.heard();
        all_right(&heard, &said(0), "no microphone");
        assert!(longest <= 310, "{longest} ms at once");
    }

    #[test]
    fn a_stream_that_begins_late_knows_where_it_begins() {
        // The other side has said nothing yet, or was quiet for the last 20 seconds.
        for before in [None, Some(0.5)] {
            let mut call = Call::new();
            call.seconds(5, Some(0.0), before);
            call.seconds(20, Some(0.0), None);
            let (mut mic, mut system) = (call.listen(Channel::Mic), call.listen(Channel::System));
            call.seconds(5, Some(0.0), None);
            for _ in 0..10 {
                call.seconds(1, Some(0.5), Some(0.5));
                call.seconds(3, Some(0.0), None);
            }
            all_right(&mic.heard().0, &said(30), "the microphone");
            let (heard, longest) = system.heard();
            all_right(&heard, &said(30), "the other side");
            assert!(longest <= 310, "{longest} ms at once: nothing from before it began");
        }
    }

    #[test]
    fn the_same_stream_again_goes_on_and_another_begins_anew() {
        let mut call = Call::new();
        let (to, mut from) = unbounded_channel();
        let told = Arc::new(AtomicU64::new(0));
        let count = told.clone();
        let begins = move |_| {
            count.fetch_add(1, Ordering::SeqCst);
        };
        let sink = LiveSink { to, begins: Some(Arc::new(begins)) };
        call.recorder.attach_live(Channel::System, Some(sink.clone()));
        call.seconds(1, Some(0.0), Some(0.5));
        call.seconds(2, Some(0.0), None);
        // The recorder reads both streams again when one of them changes.
        call.recorder.attach_live(Channel::System, Some(sink));
        call.seconds(1, Some(0.0), Some(0.5));
        let bytes: usize = std::iter::from_fn(|| from.try_recv().ok()).map(|b| b.len()).sum();
        assert_eq!(bytes as u64 / 32, 4_000, "every moment once");
        assert_eq!(told.load(Ordering::SeqCst), 1, "a second beginning would move the words that are still on their way");
        let mut next = call.listen(Channel::System);
        call.seconds(1, Some(0.0), None);
        call.seconds(1, Some(0.0), Some(0.5));
        all_right(&next.heard().0, &[5_000], "the next stream");
        call.recorder.set_live_sink(Channel::System, None);
        call.seconds(1, Some(0.0), None);
    }

    #[test]
    fn a_muted_side_gives_silence_as_long_as_its_sound_and_is_heard_again_in_its_place() {
        let mut call = Call::new();
        let (to, mut from) = unbounded_channel::<Vec<u8>>();
        call.recorder.set_live_sink(Channel::Mic, Some(to));
        let (other, mut theirs) = unbounded_channel::<Vec<u8>>();
        call.recorder.set_live_sink(Channel::System, Some(other));
        for (quiet, steps) in [(false, 10), (true, 20), (false, 10)] {
            call.recorder.set_quiet(Channel::Mic, quiet);
            for _ in 0..steps {
                call.step(Some(0.5), Some(0.5));
            }
        }
        let heard = |from: &mut UnboundedReceiver<Vec<u8>>| {
            let mut samples = Vec::new();
            while let Ok(piece) = from.try_recv() {
                samples.extend(piece.as_chunks::<2>().0.iter().map(|b| i16::from_le_bytes(*b) != 0));
            }
            samples
        };
        let (mine, theirs) = (heard(&mut from), heard(&mut theirs));
        let packet = PACKET as usize;
        assert_eq!(mine.len(), 40 * packet, "no moment is missing");
        for (what, part, sound) in [("before", 0..10, true), ("muted", 10..30, false), ("after", 30..40, true)] {
            assert!(mine[part.start * packet..part.end * packet].iter().all(|heard| *heard == sound), "{what}");
        }
        assert!(theirs.len() == 40 * packet && theirs.iter().all(|heard| *heard), "the other side is heard all the time");
    }

    #[test]
    fn a_pause_is_no_time() {
        let mut call = Call::new();
        let mut stream = call.listen(Channel::System);
        call.seconds(1, Some(0.0), Some(0.5));
        call.seconds(1, Some(0.0), None);
        call.recorder.mark_resume().unwrap();
        // Ten minutes, in which the recorder is asked again and again.
        for _ in 0..600 {
            call.step += 100;
            call.clock.0.store(call.step * PACKET_NS, Ordering::SeqCst);
            call.recorder.look();
        }
        call.seconds(1, Some(0.0), None);
        call.seconds(1, Some(0.0), Some(0.5));
        let (heard, longest) = stream.heard();
        all_right(&heard, &[0, 3_000], "after a pause");
        assert!(longest <= 310, "{longest} ms at once");
    }

    #[test]
    fn sound_that_comes_very_late_is_never_cut() {
        let (to, mut from) = unbounded_channel();
        let mut feed = LiveFeed::default();
        feed.attach(Channel::System, Some(to.into()), 0, 0);
        feed.reached(RATE, 1_000_000_000);
        // Said at 0.5 s, and only here now: 0.2 s of silence stand in its place already.
        feed.sound(Channel::System, RATE / 2, &vec![0.5; RATE as usize / 2]);
        feed.reached(RATE * 3, 3_000_000_000);
        let bytes: Vec<u8> = std::iter::from_fn(|| from.try_recv().ok()).flatten().collect();
        let loud = bytes.as_chunks::<2>().0.iter().filter(|s| i16::from_le_bytes(**s) != 0).count();
        assert_eq!(loud as u64, RATE / 2, "all of it");
        assert_eq!(bytes.len() as u64 / 2, RATE * 3 - BEHIND, "and later the stream stands right again");
    }
}
