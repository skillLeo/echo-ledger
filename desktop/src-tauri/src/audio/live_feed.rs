//! What the caption streams of a recording are given: every moment of it, in order, so that a word's time in the stream
//! is its time in the recording.
//!
//! A stream times each word by the sound it was given. A side that is quiet can send nothing at all (Windows, while
//! nothing plays), so its silence is filled in here as time passes. Never in one piece once the side is heard again: a
//! speech engine that gets a long piece at once falls behind, and it closes a sentence only when it hears the silence
//! after it. What is silence, and what is sound that a busy computer holds up, `quiet_side` says. And a stream begins some
//! time after it was asked for: it is told where in the recording ([`LiveSink`]).
//!
//! Sound that comes later than anybody could know stands behind the silence that was given for it, and so does all that follows.
//! The sound is never cut or moved for it: the stream says how far it is ahead ([`Ahead`]), and the times of its words are put
//! right by that (`stt::handover::Timeline`).
//!
//! A stream that breaks is opened again after some seconds. What was said since its last finished line is in no caption
//! then, so each side keeps its newest sound ([`KEPT`], in memory only, and only what a stream was meant to hear): the
//! next stream begins there.

use std::collections::VecDeque;
use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};

use tokio::sync::mpsc::UnboundedSender;

use super::dsp::f32_to_i16;
use super::quiet_side::QuietSides;
use super::timeline::{Ahead, nanos_to_frames};
use super::types::{Channel, TARGET_RATE};

/// The most a side keeps for a stream that goes on where a broken one stopped, in frames (15 s). It holds a long
/// sentence and the usual wait before the next stream; more would leave the captions behind the call for too long.
pub const KEPT: u64 = TARGET_RATE as u64 * 15;

/// What is kept goes to the next stream in pieces of this many frames (0.1 s).
const PIECE: usize = TARGET_RATE as usize / 10;

/// A side's caption stream.
#[derive(Clone)]
pub struct LiveSink {
    pub to: UnboundedSender<Vec<u8>>,
    /// Told once, before the first sound: where in the recording the stream begins, and how far behind the recording
    /// that is (ms).
    pub begins: Option<Arc<dyn Fn(u64, u64) + Send + Sync>>,
    /// It goes on for a stream that broke: from this moment of the recording on (ms), as far back as the sound is kept.
    pub since: Option<u64>,
    /// While this is false nobody listens, and nothing is kept.
    pub listens: Option<Arc<AtomicBool>>,
    /// Told before the sound: how far the stream is ahead of the recording, for the times of its words.
    pub ahead: Option<Arc<Ahead>>,
}

impl From<UnboundedSender<Vec<u8>>> for LiveSink {
    fn from(to: UnboundedSender<Vec<u8>>) -> Self {
        Self { to, begins: None, since: None, listens: None, ahead: None }
    }
}

impl LiveSink {
    /// The same side when its stream broke and another one is on its way: nobody hears it now, its sound is kept.
    pub fn broken(self) -> Self {
        Self { to: tokio::sync::mpsc::unbounded_channel().0, begins: None, since: None, ..self }
    }

    /// The side when no other stream is on its way: none if its own broke.
    pub fn unless_broken(self) -> Option<Self> {
        (!self.to.is_closed()).then_some(self)
    }
}

struct Stream {
    /// None: it broke. What is said is kept for the next one.
    to: Option<UnboundedSender<Vec<u8>>>,
    /// Up to which frame of the recording it was given.
    given: u64,
    listens: Option<Arc<AtomicBool>>,
    /// The newest sound up to `given`, at most [`KEPT`], as it goes to a stream.
    kept: VecDeque<u8>,
    /// How far it is ahead of the recording, at each of its places.
    ahead: Arc<Ahead>,
}

impl Stream {
    /// `bytes` were given: kept for a stream that may have to go on here.
    fn keep(&mut self, bytes: &[u8]) {
        if self.listens.as_ref().is_some_and(|on| !on.load(Ordering::SeqCst)) {
            self.kept.clear();
            return;
        }
        self.kept.extend(bytes);
        let over = self.kept.len().saturating_sub(KEPT as usize * 2);
        self.kept.drain(..over);
    }

    /// The frame where what is kept begins.
    fn kept_from(&self) -> u64 {
        self.given - self.kept.len() as u64 / 2
    }
}

/// The streams of both sides (index [`Channel::index`]). No device, no file and no clock: the recorder tells what it
/// wrote and what time it is.
#[derive(Default)]
pub struct LiveFeed {
    streams: [Option<Stream>; 2],
    /// Where the recording stood (the side that is furthest), and when that was (time awake); no time while it is
    /// paused or has not begun, for then no time passes in it.
    front: u64,
    front_at_ns: Option<u64>,
    quiet: QuietSides,
}

impl LiveFeed {
    /// The frame that is now.
    fn now(&self, awake_ns: u64) -> u64 {
        now(self.front, self.front_at_ns, awake_ns)
    }

    /// Up to which frame a side that sends nothing is silent.
    fn quiet_to(&self, side: usize, awake_ns: u64) -> u64 {
        self.quiet.quiet_to(side, self.now(awake_ns), awake_ns)
    }

    /// The recorder runs at this moment. It says so before anything else, so that a moment in which it stood still is seen.
    pub fn runs(&mut self, awake_ns: u64) {
        let (front, at_ns) = (self.front, self.front_at_ns);
        self.quiet.look(awake_ns, |then| now(front, at_ns, then));
    }

    /// The side's stream from now on (none: nobody hears it), the side written up to frame `written`. It begins there, or
    /// where a side that has been quiet for longer would stand; one that goes on for a broken one begins with what is kept
    /// since then. The stream the side has already goes on as it was, and one that is closed waits for the next.
    pub fn attach(&mut self, channel: Channel, sink: Option<LiveSink>, written: u64, awake_ns: u64) {
        let from = written.max(self.quiet_to(channel.index(), awake_ns));
        let side = &mut self.streams[channel.index()];
        let Some(LiveSink { to, begins, since, listens, ahead }) = sink else {
            *side = None;
            return;
        };
        if to.is_closed() {
            if let Some(stream) = side {
                stream.to = None;
            }
            return;
        }
        if side.as_ref().is_some_and(|s| s.to.as_ref().is_some_and(|old| old.same_channel(&to))) {
            return;
        }
        let mut stream = Stream { to: None, given: from, listens, kept: VecDeque::new(), ahead: ahead.unwrap_or_default() };
        let goes_on = since.zip(side.take());
        stream.ahead.begins(goes_on.as_ref().map(|(_, broken)| &*broken.ahead));
        if let Some((since, broken)) = goes_on {
            // Its last line ended there in the recording, and later in a stream that was ahead of it. Late sound that begins in
            // the last 0.1 s of a word belongs to what comes behind it (`Ahead::said_ms`): that bit is given once more, for else
            // the beginning of the next word could be missing.
            let (_, since) = broken.ahead.heard_ms(since, since);
            let heard = (since * TARGET_RATE as u64 / 1000).saturating_sub(broken.kept_from()) as usize * 2;
            (stream.given, stream.kept) = (broken.given, broken.kept);
            stream.kept.drain(..heard.min(stream.kept.len()));
        }
        if let Some(begins) = begins {
            let ms = |frames: u64| frames * 1000 / TARGET_RATE as u64;
            begins(ms(stream.kept_from()), ms(stream.given - stream.kept_from()));
        }
        let gone = stream.kept.make_contiguous().chunks(PIECE * 2).any(|piece| to.send(piece.to_vec()).is_err());
        stream.to = (!gone).then_some(to);
        *side = Some(stream);
    }

    /// `silence` frames, then `sound`. The stream is `ahead` frames ahead of the recording with it.
    fn send(&mut self, side: usize, silence: u64, sound: &[f32], ahead: u64) {
        let Some(stream) = &mut self.streams[side] else { return };
        if silence > 0 || !sound.is_empty() {
            // Before the sound: no word of it comes back sooner than this is known.
            stream.ahead.is(stream.given, ahead);
        }
        let mut bytes = Vec::with_capacity((silence as usize + sound.len()) * 2);
        bytes.resize(silence as usize * 2, 0);
        for &sample in sound {
            bytes.extend_from_slice(&f32_to_i16(sample).to_le_bytes());
        }
        stream.given += silence + sound.len() as u64;
        stream.keep(&bytes);
        if stream.to.as_ref().is_some_and(|to| to.send(bytes).is_err()) {
            stream.to = None; // it broke: a next one goes on, or the side is taken off
        }
    }

    fn fill_to(&mut self, side: usize, frame: u64) {
        let missing = self.streams[side].as_ref().map_or(0, |s| frame.saturating_sub(s.given));
        if missing > 0 {
            self.send(side, missing, &[], 0);
        }
    }

    /// The recorder wrote `sound` at frame `start` of this side. Sound is never cut: one that comes later than
    /// `quiet_side` waits for goes behind the silence already given. The next long pause of digital silence is shorter by as
    /// much, and so is the next moment in which this side sends nothing; until then the stream is that much [`Ahead`]. A packet
    /// of quiet sound is sound here too. One that came without a time (Windows, now and then) after such a moment is late in
    /// the same way: the file has it at the end of what this side had written, the captions behind the silence, which is
    /// about when it was said.
    pub fn sound(&mut self, channel: Channel, start: u64, sound: &[f32]) {
        let side = channel.index();
        self.quiet.sound(side, start, start + sound.len() as u64);
        let given = self.streams[side].as_ref().map_or(start, |s| s.given);
        let away = self.quiet.stays_away(side, sound, given.saturating_sub(start));
        self.send(side, start.saturating_sub(given), &sound[away..], given.saturating_sub(start + away as u64));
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
        for side in 0..2 {
            self.fill_to(side, self.quiet_to(side, awake_ns));
        }
    }

    /// The recording is paused at frame `at`, both sides evened out there: until it goes on no time passes in it.
    pub fn paused(&mut self, at: u64) {
        for side in 0..2 {
            self.fill_to(side, at);
        }
        self.front = at;
        self.front_at_ns = None;
    }
}

/// The frame that is now, when the recording stood at `front` at that moment.
fn now(front: u64, front_at_ns: Option<u64>, awake_ns: u64) -> u64 {
    front + front_at_ns.map_or(0, |at| nanos_to_frames(awake_ns.saturating_sub(at), TARGET_RATE))
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::audio::quiet_side::BEHIND;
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
            self.recorder.attach_live(channel, Some(LiveSink { begins: Some(Arc::new(move |ms, _| told.lock().unwrap().push(ms))), ..to.into() }));
            Listener { from, begins }
        }
    }

    struct Listener {
        from: UnboundedReceiver<Vec<u8>>,
        begins: Arc<Mutex<Vec<u64>>>,
    }

    impl Listener {
        /// How much came since the last look, in frames.
        fn length(&mut self) -> u64 {
            std::iter::from_fn(|| self.from.try_recv().ok()).map(|bytes| bytes.len() as u64 / 2).sum()
        }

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

    /// The stream of the call's other side broke: nobody hears it, a next one is on its way.
    fn breaks(call: &mut Call, stream: Listener) {
        drop(stream);
        let (to, _) = unbounded_channel();
        call.recorder.attach_live(Channel::System, Some(LiveSink::from(to).broken()));
    }

    /// A stream that goes on from `since` on: the sound it gets first, as levels of 10 ms, where it begins and how far behind.
    fn goes_on(call: &mut Call, since: Option<u64>, listens: Option<Arc<AtomicBool>>) -> (Vec<i16>, (u64, u64), UnboundedReceiver<Vec<u8>>) {
        let (to, mut from) = unbounded_channel();
        let begins = Arc::new(Mutex::new((0, 0)));
        let told = begins.clone();
        call.recorder.attach_live(Channel::System, Some(LiveSink { to, begins: Some(Arc::new(move |ms, behind| *told.lock().unwrap() = (ms, behind))), since, listens, ahead: None }));
        let bytes: Vec<u8> = std::iter::from_fn(|| from.try_recv().ok()).flatten().collect();
        let levels = bytes.chunks(PACKET as usize * 2).map(|packet| i16::from_le_bytes([packet[0], packet[1]])).collect();
        let begins = *begins.lock().unwrap();
        (levels, begins, from)
    }

    #[test]
    fn a_stream_that_goes_on_for_a_broken_one_begins_behind_the_last_line() {
        let mut call = Call::new();
        let stream = call.listen(Channel::System);
        call.seconds(2, Some(0.0), Some(0.1));
        call.seconds(1, Some(0.0), Some(0.2));
        breaks(&mut call, stream);
        call.seconds(3, Some(0.0), Some(0.3));
        call.seconds(2, Some(0.0), None); // the side sends nothing: silence
        call.seconds(1, Some(0.0), Some(0.4));
        let (levels, begins, mut next) = goes_on(&mut call, Some(2_500), None);
        assert_eq!(begins, (2_500, 6_500));
        let run = |level: f32| levels.iter().filter(|got| **got == f32_to_i16(level)).count();
        assert_eq!([0.1, 0.2, 0.3, 0.0, 0.4].map(run), [0, 50, 300, 200, 100], "each moment since then, once");
        assert!(levels.is_sorted_by_key(|level| if *level == 0 { f32_to_i16(0.35) } else { *level }), "in its order");
        // And it goes on from there without a gap.
        call.seconds(1, Some(0.0), Some(0.5));
        assert_eq!(std::iter::from_fn(|| next.try_recv().ok()).map(|bytes| bytes.len()).sum::<usize>(), 32_000);
    }

    #[test]
    fn a_long_break_keeps_the_newest_sound_and_a_second_break_keeps_what_has_no_line_yet() {
        let mut call = Call::new();
        let stream = call.listen(Channel::System);
        call.seconds(1, Some(0.0), Some(0.1));
        breaks(&mut call, stream);
        call.seconds(40, Some(0.0), Some(0.2));
        let (levels, begins, next) = goes_on(&mut call, Some(0), None);
        assert_eq!((levels.len(), begins), (1_500, (26_000, 15_000)));
        // It breaks at once, before one line is finished: the next one gets all of it again.
        breaks(&mut call, Listener { from: next, begins: Arc::default() });
        call.seconds(1, Some(0.0), Some(0.3));
        assert_eq!(goes_on(&mut call, Some(30_000), None).1, (30_000, 12_000));
    }

    #[test]
    fn a_try_that_never_heard_leaves_the_sound_to_the_next_and_an_open_stream_is_never_forgotten() {
        let mut call = Call::new();
        let stream = call.listen(Channel::System);
        call.seconds(3, Some(0.0), Some(0.1));
        breaks(&mut call, stream);
        call.seconds(5, Some(0.0), Some(0.2));
        let (levels, _, tried) = goes_on(&mut call, Some(2_000), None);
        assert_eq!(levels.len(), 600);
        // The engine was busy: this one had the sound, and heard nothing of it.
        breaks(&mut call, Listener { from: tried, begins: Arc::default() });
        call.seconds(2, Some(0.0), Some(0.3));
        let (levels, begins, _open) = goes_on(&mut call, Some(2_000), None);
        assert_eq!((levels.len(), begins), (800, (2_000, 8_000)));

        let (to, open) = unbounded_channel();
        assert!(LiveSink::from(to.clone()).unless_broken().is_some());
        assert!(LiveSink::from(to.clone()).broken().unless_broken().is_none());
        drop(open);
        assert!(LiveSink::from(to).unless_broken().is_none());
    }

    #[test]
    fn what_nobody_listens_to_is_not_kept() {
        let mut call = Call::new();
        let listens = Arc::new(AtomicBool::new(true));
        let (_, _, stream) = goes_on(&mut call, None, Some(listens.clone()));
        call.seconds(2, Some(0.0), Some(0.1));
        listens.store(false, Ordering::SeqCst); // captions off
        call.seconds(2, Some(0.0), Some(0.2));
        listens.store(true, Ordering::SeqCst);
        call.seconds(1, Some(0.0), Some(0.3));
        breaks(&mut call, Listener { from: stream, begins: Arc::default() });
        let (levels, begins, stream) = goes_on(&mut call, Some(500), Some(listens));
        assert_eq!((levels, begins), (vec![f32_to_i16(0.3); 100], (4_000, 1_000)));
        // A stream that was taken off leaves nothing, nor does one that begins anew.
        call.recorder.attach_live(Channel::System, None);
        call.seconds(1, Some(0.0), Some(0.4));
        assert!(goes_on(&mut call, Some(500), None).0.is_empty());
        drop(stream);
        call.seconds(1, Some(0.0), Some(0.5));
        assert!(goes_on(&mut call, None, None).0.is_empty());
    }

    #[test]
    fn the_same_stream_again_goes_on_and_another_begins_anew() {
        let mut call = Call::new();
        let (to, mut from) = unbounded_channel();
        let told = Arc::new(AtomicU64::new(0));
        let count = told.clone();
        let begins = move |_, _| {
            count.fetch_add(1, Ordering::SeqCst);
        };
        let sink = LiveSink { begins: Some(Arc::new(begins)), ..to.into() };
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

    /// The computer is held up from step `from` on for so many steps of 10 ms: nothing of these sides comes, then all of it at
    /// once, one side after the other. `all_of_it`: the recorder stands still too, and nobody looks at the time meanwhile.
    #[derive(Clone, Copy, Debug)]
    struct Hold {
        from: u64,
        steps: u64,
        sides: [bool; 2],
        all_of_it: bool,
    }

    impl Hold {
        fn new(at_ms: u64, ms: u64, all_of_it: bool) -> Self {
            Self { from: at_ms / 10, steps: ms / 10, sides: [true; 2], all_of_it }
        }

        fn is_at(&self, step: u64) -> bool {
            (self.from..self.from + self.steps).contains(&step)
        }
    }

    impl Call {
        /// Both sides send all the time up to second `until`, what `says` says for the time (ms), with these holds.
        fn play(&mut self, until: u64, says: impl Fn(Channel, u64) -> Option<f32>, holds: &[Hold]) {
            self.play_steps(until * 100, says, holds);
        }

        fn play_steps(&mut self, until: u64, says: impl Fn(Channel, u64) -> Option<f32>, holds: &[Hold]) {
            let mut waiting: [Vec<AudioChunk>; 2] = Default::default();
            while self.step < until {
                let step = self.step;
                for channel in [Channel::Mic, Channel::System] {
                    if let Some(loud) = says(channel, step * 10) {
                        let ts_ns = Some(7_000_000_000 + step * PACKET_NS);
                        waiting[channel.index()].push(AudioChunk { channel, samples: vec![loud; PACKET as usize], ts_ns, discontinuity: false });
                    }
                }
                self.step += 1;
                self.clock.0.store(self.step * PACKET_NS, Ordering::SeqCst);
                let held = |side: usize| holds.iter().any(|hold| hold.is_at(step) && hold.sides[side]);
                if holds.iter().any(|hold| hold.is_at(step) && hold.all_of_it) {
                    continue;
                }
                // Awake again it sees first that time has passed, and then what waited beside it.
                self.recorder.look();
                for side in (0..2).filter(|side| !held(*side)) {
                    waiting[side].drain(..).for_each(|chunk| self.recorder.push(chunk).unwrap());
                }
                self.recorder.look();
            }
        }
    }

    /// Each side says a word of 0.4 s every 2 s, the other side one second after ours, and sends its quiet too.
    fn word(channel: Channel, at_ms: u64) -> Option<f32> {
        let first = if channel == Channel::Mic { 0 } else { 1_000 };
        Some(if at_ms >= first && (at_ms - first) % 2_000 < 400 { 0.5 } else { 0.0 })
    }

    /// When the words of [`word`] are said up to second `until`.
    fn words(channel: Channel, until: u64) -> Vec<u64> {
        (0..until * 1_000).step_by(10).filter(|at| word(channel, *at) == Some(0.5) && (*at == 0 || word(channel, at - 10) == Some(0.0))).collect()
    }

    const BOTH: [Channel; 2] = [Channel::Mic, Channel::System];

    #[test]
    fn sound_that_was_held_up_stands_where_it_was_said() {
        // From second 8.2 on: in the middle of a word of ours. From 8.7 on: a word of the other side is all in it.
        for (at_ms, ms) in [8_200, 8_700].into_iter().flat_map(|at| [400, 500, 1_000, 2_000].map(|ms| (at, ms))) {
            for (sides, all_of_it) in [([true, true], true), ([true, true], false), ([true, false], false), ([false, true], false)] {
                let hold = Hold { sides, ..Hold::new(at_ms, ms, all_of_it) };
                let mut call = Call::new();
                let mut streams = BOTH.map(|channel| call.listen(channel));
                call.play(30, word, &[hold]);
                for (stream, channel) in streams.iter_mut().zip(BOTH) {
                    all_right(&stream.heard().0, &words(channel, 30), &format!("{channel:?}, {hold:?}"));
                }
            }
        }
    }

    #[test]
    fn many_holds_do_not_add_up() {
        for all_of_it in [true, false] {
            let holds: Vec<Hold> = (0..20).map(|n| Hold::new(5_300 + n * 2_600, 1_000 + n % 3 * 500, all_of_it)).collect();
            let mut call = Call::new();
            let mut streams = BOTH.map(|channel| call.listen(channel));
            call.play(60, word, &holds);
            for (stream, channel) in streams.iter_mut().zip(BOTH) {
                all_right(&stream.heard().0, &words(channel, 60), &format!("{channel:?}, twenty holds, all of it: {all_of_it}"));
            }
        }
    }

    #[test]
    fn a_computer_that_stood_still_gives_no_silence_for_a_side_that_can_stop_or_has_just_begun() {
        // Windows: while the other side is quiet nothing comes of it at all. And the very first seconds of a call.
        let on_windows = |channel, at_ms| word(channel, at_ms).filter(|loud| channel == Channel::Mic || *loud > 0.0);
        let mut holds: Vec<Vec<Hold>> = [(1_200, 1_000), (9_100, 500), (9_100, 1_000), (9_100, 2_000), (9_100, 6_000), (9_700, 1_000)].map(|(at, ms)| vec![Hold::new(at, ms, true)]).into();
        // Held up once more before anything of the first time has come.
        holds.push(vec![Hold::new(8_900, 1_000, true), Hold::new(9_900, 100, false), Hold::new(10_000, 1_000, true)]);
        for holds in holds {
            let mut call = Call::new();
            let mut streams = BOTH.map(|channel| call.listen(channel));
            call.play(30, on_windows, &holds);
            for (stream, channel) in streams.iter_mut().zip(BOTH) {
                all_right(&stream.heard().0, &words(channel, 30), &format!("{channel:?}, {holds:?}"));
            }
        }
    }

    #[test]
    fn sound_that_is_late_in_the_first_seconds_of_a_side_does_not_move_the_rest_of_the_call() {
        // The recorder runs and only the sound is late. A side that has just begun is not known yet.
        for (at_ms, ms) in [200, 700, 1_200, 1_700, 2_200, 2_700].into_iter().flat_map(|at| [500, 1_000, 2_000].map(|ms| (at, ms))) {
            for sides in [[true, true], [true, false], [false, true]] {
                let hold = Hold { sides, ..Hold::new(at_ms, ms, false) };
                let mut call = Call::new();
                let mut streams = BOTH.map(|channel| call.listen(channel));
                call.play(20, word, &[hold]);
                for (stream, channel) in streams.iter_mut().zip(BOTH) {
                    // The computer's sound alone may as well be a program that has stopped: it is right again after the next pauses.
                    let from = if sides == [false, true] && channel == Channel::System { at_ms + ms + 4_000 } else { 0 };
                    let after = |all: Vec<u64>| all.into_iter().filter(|at| *at + 100 >= from).collect::<Vec<_>>();
                    all_right(&after(stream.heard().0), &after(words(channel, 20)), &format!("{channel:?}, {hold:?}"));
                }
            }
        }
    }

    #[test]
    fn sound_that_is_late_soon_after_a_gap_does_not_move_the_rest_of_the_call() {
        for gap_in in BOTH {
            let says = |channel, at_ms: u64| word(channel, at_ms).filter(|_| channel != gap_in || !(8_500..8_900).contains(&at_ms));
            let hold = Hold { sides: BOTH.map(|channel| channel == gap_in), ..Hold::new(9_700, 1_000, false) };
            let mut call = Call::new();
            let mut streams = BOTH.map(|channel| call.listen(channel));
            call.play(30, says, &[hold]);
            for (stream, channel) in streams.iter_mut().zip(BOTH) {
                let after = |all: Vec<u64>| all.into_iter().filter(|at| *at >= 14_500).collect::<Vec<_>>();
                all_right(&after(stream.heard().0), &after(words(channel, 30)), &format!("{channel:?}, a gap in {gap_in:?}"));
            }
        }
    }

    /// The faintest room, between the words of [`word`].
    fn in_a_room(channel: Channel, at_ms: u64) -> Option<f32> {
        word(channel, at_ms).map(|loud| if loud > 0.0 { loud } else { 0.001 })
    }

    /// A stream that says how far it is ahead: its sound, that, and where it begins (ms).
    type Right = (UnboundedReceiver<Vec<u8>>, Arc<Ahead>, u64);

    /// A stream of `channel` from now on. `since`: it goes on for one that broke.
    fn listen_right(call: &mut Call, channel: Channel, since: Option<u64>) -> Right {
        let (to, from) = unbounded_channel();
        let (ahead, begins) = (Arc::new(Ahead::default()), Arc::new(AtomicU64::new(0)));
        let told = begins.clone();
        let begins_at = Arc::new(move |ms, _| told.store(ms, Ordering::SeqCst));
        call.recorder.attach_live(channel, Some(LiveSink { to, begins: Some(begins_at), since, listens: None, ahead: Some(ahead.clone()) }));
        (from, ahead, begins.load(Ordering::SeqCst))
    }

    /// When the words of a stream were said, as a caption's time is worked out (ms), each from its first loud sample to its last.
    /// A pause in it shorter than 0.1 s, or one that is digital silence, is none.
    fn lines((from, ahead, begins): &mut Right) -> Vec<(u64, u64)> {
        let (mut words, mut at, mut quiet): (Vec<(u64, u64)>, u64, u64) = (Vec::new(), *begins * RATE / 1_000, RATE);
        while let Ok(bytes) = from.try_recv() {
            for sample in bytes.as_chunks::<2>().0 {
                match i16::from_le_bytes(*sample) {
                    loud if loud > 1_000 => {
                        if quiet > RATE / 10 {
                            words.push((at, at));
                        }
                        words.last_mut().unwrap().1 = at + 1;
                        quiet = 0;
                    }
                    0 => {}
                    _ => quiet += 1,
                }
                at += 1;
            }
        }
        let ms = |frame: u64| Some(frame * 1_000 / RATE);
        words.into_iter().map(|(from, to)| ahead.said_ms(ms(from), ms(to))).map(|(from, to)| (from.unwrap(), to.unwrap())).collect()
    }

    /// Both ends of each word where it was said.
    fn lines_right(heard: &[(u64, u64)], said: &[u64], what: &str) {
        assert_eq!(heard.len(), said.len(), "{what}: {heard:?}");
        for ((from, to), said) in heard.iter().zip(said) {
            assert!(from.abs_diff(*said) <= 100 && to.abs_diff(said + 400) <= 100, "{what}: a word said from {said} to {} ms stands from {from} to {to} ms", said + 400);
        }
    }

    #[test]
    fn a_room_that_is_never_silent_does_not_keep_the_words_too_late() {
        // Only the sound is late, in the first seconds of a side: nobody can know that it still comes.
        for (at_ms, ms) in [200, 700, 1_200, 1_700, 2_200, 2_700].into_iter().flat_map(|at| [500, 1_000, 2_000].map(|ms| (at, ms))) {
            for sides in [[true, true], [true, false], [false, true]] {
                let hold = Hold { sides, ..Hold::new(at_ms, ms, false) };
                let mut call = Call::new();
                let mut streams = BOTH.map(|channel| listen_right(&mut call, channel, None));
                call.play(30, in_a_room, &[hold]);
                for (stream, channel) in streams.iter_mut().zip(BOTH) {
                    lines_right(&lines(stream), &words(channel, 30), &format!("{channel:?}, {hold:?}"));
                }
            }
        }
    }

    #[test]
    fn the_words_stand_right_in_a_room_without_a_microphone_too() {
        for (at_ms, ms) in [200, 700, 1_200, 2_200, 9_100].into_iter().flat_map(|at| [500, 1_000, 2_000].map(|ms| (at, ms))) {
            let mut call = Call::new();
            let mut stream = listen_right(&mut call, Channel::System, None);
            call.play(30, |channel, at_ms| in_a_room(channel, at_ms).filter(|_| channel == Channel::System), &[Hold::new(at_ms, ms, false)]);
            lines_right(&lines(&mut stream), &words(Channel::System, 30), &format!("{ms} ms late at {at_ms}"));
        }
    }

    #[test]
    fn the_words_stand_right_in_a_room_soon_after_a_gap() {
        for gap_in in BOTH {
            for ms in [800, 1_000] {
                let says = |channel, at_ms: u64| in_a_room(channel, at_ms).filter(|_| channel != gap_in || !(8_500..8_900).contains(&at_ms));
                let hold = Hold { sides: BOTH.map(|channel| channel == gap_in), ..Hold::new(9_700, ms, false) };
                let mut call = Call::new();
                let mut streams = BOTH.map(|channel| listen_right(&mut call, channel, None));
                call.play(30, says, &[hold]);
                for (stream, channel) in streams.iter_mut().zip(BOTH) {
                    let heard: Vec<_> = lines(stream).into_iter().filter(|(from, _)| *from >= 9_500).collect();
                    let said: Vec<_> = words(channel, 30).into_iter().filter(|at| *at >= 9_500).collect();
                    lines_right(&heard, &said, &format!("{channel:?}, a gap in {gap_in:?}, then {ms} ms late"));
                }
            }
        }
    }

    /// The far side is late by a second at the beginning, and its room is never silent: it stays ahead.
    fn late_at_first() -> Hold {
        Hold { sides: [false, true], ..Hold::new(1_200, 1_000, false) }
    }

    #[test]
    fn a_stream_that_breaks_while_it_is_ahead_goes_on_with_every_word_once_at_its_time() {
        let mut call = Call::new();
        let mut first = listen_right(&mut call, Channel::System, None);
        call.play(12, in_a_room, &[late_at_first()]);
        let mut heard = lines(&mut first);
        // Its last finished line ends with the word before the last one, in the time of the recording.
        heard.pop();
        let last_line = heard.last().unwrap().1;
        drop(first);
        let (to, _) = unbounded_channel();
        call.recorder.attach_live(Channel::System, Some(LiveSink::from(to).broken()));
        call.play(16, in_a_room, &[]);
        let mut next = listen_right(&mut call, Channel::System, Some(last_line));
        call.play(24, in_a_room, &[]);
        heard.extend(lines(&mut next));
        lines_right(&heard, &words(Channel::System, 24), "one stream after the other");
        // And once more: what the second one knew of the first, the third one knows too.
        call.recorder.attach_live(Channel::System, Some(LiveSink::from(unbounded_channel().0).broken()));
        let mut third = listen_right(&mut call, Channel::System, Some(21_400));
        call.play(30, in_a_room, &[]);
        let said: Vec<_> = words(Channel::System, 30).into_iter().filter(|at| *at > 21_400).collect();
        lines_right(&lines(&mut third), &said, "a third one");
    }

    #[test]
    fn a_break_behind_a_word_that_came_in_two_parts_gives_a_bit_of_it_again_at_most_and_all_that_follows() {
        for at_ms in [1_050, 1_200, 1_290, 1_310, 1_350, 1_390] {
            let mut call = Call::new();
            let mut first = listen_right(&mut call, Channel::System, None);
            call.play(4, in_a_room, &[Hold { sides: [false, true], ..Hold::new(at_ms, 1_000, false) }]);
            // Its last finished line ends with the word that was held up in its middle.
            let last_line = lines(&mut first)[0].1;
            drop(first);
            call.recorder.attach_live(Channel::System, Some(LiveSink::from(unbounded_channel().0).broken()));
            call.play(6, in_a_room, &[]);
            let mut next = listen_right(&mut call, Channel::System, Some(last_line));
            call.play(12, in_a_room, &[]);
            let (again, new): (Vec<_>, Vec<_>) = lines(&mut next).into_iter().partition(|(from, _)| *from < 2_000);
            let again: u64 = again.into_iter().map(|(from, to)| to - from).sum();
            assert!(again <= 100, "held up at {at_ms}: {again} ms of the word once more");
            lines_right(&new, &words(Channel::System, 12)[1..], &format!("behind a word that was held up at {at_ms}"));
        }
    }

    #[test]
    fn a_stream_that_begins_in_the_middle_of_late_sound_or_after_it_has_the_right_times() {
        for begins_at in [1_500, 1_900, 2_100, 2_300, 9_000] {
            let mut call = Call::new();
            let _first = BOTH.map(|channel| listen_right(&mut call, channel, None));
            call.play_steps(begins_at / 10, in_a_room, &[late_at_first()]);
            // What waits comes when the hold is over, as in a call without a change.
            let still_late = Hold { from: begins_at / 10, steps: 220_u64.saturating_sub(begins_at / 10), ..late_at_first() };
            let mut next = listen_right(&mut call, Channel::System, None);
            call.play(20, in_a_room, &[still_late]);
            let said: Vec<_> = words(Channel::System, 20).into_iter().filter(|at| *at > begins_at + 500).collect();
            let heard: Vec<_> = lines(&mut next).into_iter().filter(|(from, _)| *from > begins_at + 500).collect();
            lines_right(&heard, &said, &format!("begun at {begins_at}"));
        }
    }

    #[test]
    fn a_pause_does_not_change_how_far_a_stream_is_ahead() {
        let mut call = Call::new();
        let mut streams = BOTH.map(|channel| listen_right(&mut call, channel, None));
        call.play(10, in_a_room, &[late_at_first()]);
        call.recorder.mark_resume().unwrap();
        call.step += 600;
        call.clock.0.store(call.step * PACKET_NS, Ordering::SeqCst);
        call.recorder.look();
        call.play(36, |channel, at_ms| in_a_room(channel, at_ms - if at_ms >= 10_000 { 6_000 } else { 0 }), &[]);
        for (stream, channel) in streams.iter_mut().zip(BOTH) {
            lines_right(&lines(stream), &words(channel, 30), &format!("{channel:?} over a pause"));
        }
    }

    #[test]
    fn holds_one_after_the_other_in_a_room_do_not_add_up() {
        // The far side has a short gap again and again, and is late soon after each: every time it can be a program that stopped.
        let gap = |at_ms: u64| at_ms > 3_000 && (1_500..1_900).contains(&(at_ms % 6_000));
        let says = |channel, at_ms: u64| in_a_room(channel, at_ms).filter(|loud| channel == Channel::Mic || *loud > 0.01 || !gap(at_ms));
        let holds: Vec<Hold> = (1..10).map(|n| Hold { sides: [false, true], ..Hold::new(n * 6_000 + 2_300, 700 + n % 3 * 500, false) }).collect();
        let mut call = Call::new();
        let mut streams = BOTH.map(|channel| listen_right(&mut call, channel, None));
        call.play(66, says, &holds);
        for (stream, channel) in streams.iter_mut().zip(BOTH) {
            lines_right(&lines(stream), &words(channel, 66), &format!("{channel:?}, nine holds"));
        }
    }

    #[test]
    fn whatever_is_held_up_and_whenever_no_sound_is_lost_and_the_words_stand_right_again() {
        // Forty calls by chance, always the same ones: holds of every kind at any time, on a Mac and on Windows.
        let mut seed = 7_u64;
        let mut any = |below: u64| {
            seed = seed.wrapping_mul(6_364_136_223_846_793_005).wrapping_add(1_442_695_040_888_963_407);
            (seed >> 33) % below
        };
        for n in 0..40 {
            let on_windows = n % 2 == 1;
            let says = |channel, at_ms| word(channel, at_ms).filter(|loud| !on_windows || channel == Channel::Mic || *loud > 0.0);
            let holds: Vec<Hold> = (0..1 + any(4)).map(|_| Hold { sides: [[true, true], [true, false], [false, true]][any(3) as usize], ..Hold::new(100 + any(14_000), 100 + any(2_000), any(2) == 0) }).collect();
            let mut call = Call::new();
            let mut streams = BOTH.map(|channel| call.listen(channel));
            call.play(26, says, &holds);
            for (stream, channel) in streams.iter_mut().zip(BOTH) {
                let sound: Vec<bool> = std::iter::from_fn(|| stream.from.try_recv().ok()).flatten().collect::<Vec<u8>>().as_chunks::<2>().0.iter().map(|sample| *sample != [0, 0]).collect();
                let what = format!("call {n}, {channel:?}, {holds:?}");
                let said = words(channel, 26);
                assert_eq!(sound.iter().filter(|loud| **loud).count() as u64, said.len() as u64 * RATE * 4 / 10, "nothing is lost, {what}");
                let starts: Vec<u64> = (1..sound.len()).filter(|at| sound[*at] && !sound[at - 1]).map(|at| at as u64 * 1_000 / RATE).collect();
                all_right(&starts[starts.len() - 3..], &said[said.len() - 3..], &what);
            }
        }
    }

    #[test]
    fn only_digital_silence_is_given_back_and_only_in_a_long_pause() {
        // How much of `sound` comes through, in frames, when the stream was given 0.7 s of silence too much.
        let comes = |level: f32, ms: u64| {
            let (to, mut from) = unbounded_channel();
            let mut feed = LiveFeed::default();
            feed.attach(Channel::System, Some(to.into()), 0, 0);
            feed.reached(RATE, 1_000_000_000);
            while from.try_recv().is_ok() {}
            for at in (0..ms * 16).step_by(PACKET as usize) {
                feed.sound(Channel::System, at, &vec![level; PACKET as usize]);
            }
            std::iter::from_fn(|| from.try_recv().ok()).map(|bytes| bytes.len() as u64 / 2).sum::<u64>()
        };
        // The faintest sound is a room, or somebody who speaks far away.
        for level in [0.5, 0.002, 0.0003] {
            assert_eq!(comes(level, 3_000), RATE * 3, "all of a sound of {level}");
        }
        assert_eq!(comes(0.0, 500), RATE / 2, "a pause between two words stays as it is");
        assert_eq!(comes(0.0, 3_000), RATE * 3 - RATE * 7 / 10, "as much as was too much, and no more");
    }

    #[test]
    fn a_stream_that_changes_while_the_computer_is_held_up_stands_right() {
        for all_of_it in [true, false] {
            let hold = Hold::new(9_100, 1_000, all_of_it);
            // In the middle of it, and right after it, before anything that waited has come.
            for change_at in [9_600, 10_100].into_iter().filter(|at| !all_of_it || *at == 10_100) {
                let mut call = Call::new();
                let mut first = BOTH.map(|channel| call.listen(channel));
                // The clock goes on in a hold, and what is said then comes after it.
                let steps = change_at / 10;
                let mut waiting = Vec::new();
                while call.step < steps {
                    let step = call.step;
                    for channel in BOTH {
                        let chunk = AudioChunk { channel, samples: vec![word(channel, step * 10).unwrap(); PACKET as usize], ts_ns: Some(7_000_000_000 + step * PACKET_NS), discontinuity: false };
                        if hold.is_at(step) { waiting.push(chunk) } else { call.recorder.push(chunk).unwrap() }
                    }
                    call.step += 1;
                    call.clock.0.store(call.step * PACKET_NS, Ordering::SeqCst);
                    if !(hold.is_at(step) && all_of_it) {
                        call.recorder.look();
                    }
                }
                let mut next = BOTH.map(|channel| call.listen(channel));
                call.recorder.look();
                let rest = Hold { from: steps, steps: (hold.from + hold.steps).saturating_sub(steps), ..hold };
                // What waited comes first of all when the hold is over.
                while rest.is_at(call.step) {
                    let step = call.step;
                    for channel in BOTH {
                        waiting.push(AudioChunk { channel, samples: vec![word(channel, step * 10).unwrap(); PACKET as usize], ts_ns: Some(7_000_000_000 + step * PACKET_NS), discontinuity: false });
                    }
                    call.step += 1;
                    call.clock.0.store(call.step * PACKET_NS, Ordering::SeqCst);
                    call.recorder.look();
                }
                waiting.drain(..).for_each(|chunk| call.recorder.push(chunk).unwrap());
                call.play(20, word, &[]);
                for ((first, next), channel) in first.iter_mut().zip(&mut next).zip(BOTH) {
                    let heard = [first.heard().0, next.heard().0].concat();
                    // A word that the change cut in two stands in both streams.
                    let mut once = heard.clone();
                    once.dedup_by(|b, a| b.abs_diff(*a) < 400);
                    all_right(&once, &words(channel, 20), &format!("{channel:?}, all of it: {all_of_it}, changed at {change_at}: {heard:?}"));
                }
            }
        }
    }

    #[test]
    fn a_hold_beside_a_pause_moves_nothing() {
        for all_of_it in [true, false] {
            let mut call = Call::new();
            let mut streams = BOTH.map(|channel| call.listen(channel));
            // Held up until the moment of the pause, and again a second after it goes on.
            call.play(10, word, &[Hold::new(8_900, 1_090, all_of_it)]);
            call.recorder.mark_resume().unwrap();
            let paused_at = call.step;
            for _ in 0..60 {
                call.step += 10;
                call.clock.0.store(call.step * PACKET_NS, Ordering::SeqCst);
                call.recorder.look();
            }
            let pause_ms = (call.step - paused_at) * 10;
            let hold = Hold::new(10_000 + pause_ms + 1_100, 1_000, all_of_it);
            call.play(30 + pause_ms / 1_000, |channel, at_ms| word(channel, at_ms - if at_ms >= 10_000 { pause_ms } else { 0 }), &[hold]);
            for (stream, channel) in streams.iter_mut().zip(BOTH) {
                all_right(&stream.heard().0, &words(channel, 30), &format!("{channel:?}, all of it: {all_of_it}"));
            }
        }
    }

    #[test]
    fn a_side_that_really_stops_is_given_its_silence() {
        // A device that is pulled out, or a program on Windows that is closed: it sent all the time, and comes back after 10 s.
        for gone in BOTH {
            let says = |channel, at_ms: u64| word(channel, at_ms).filter(|_| channel != gone || !(8_200..18_200).contains(&at_ms));
            let mut call = Call::new();
            let mut stream = call.listen(gone);
            call.play(8, says, &[]);
            let mut given = stream.length();
            // Its sound could still come for 2.5 s, and has 0.3 s to do so. Then it is as close as any quiet side.
            for tenth in 81..180 {
                call.play_steps(tenth * 10, says, &[]);
                given += stream.length();
                let behind = tenth * RATE / 10 - given;
                assert!(behind <= if tenth <= 110 { RATE * 29 / 10 } else { RATE * 32 / 100 }, "{gone:?} at {tenth} tenths: {behind} frames behind");
            }
        }
        // And its words stand right when it is there again.
        let says = |channel, at_ms: u64| word(channel, at_ms).filter(|_| channel == Channel::Mic || !(8_200..18_200).contains(&at_ms));
        let mut call = Call::new();
        let mut stream = call.listen(Channel::System);
        call.play(30, says, &[]);
        let said: Vec<u64> = words(Channel::System, 30).into_iter().filter(|at| !(8_200..18_200).contains(at)).collect();
        all_right(&stream.heard().0, &said, "there again");
    }

    #[test]
    fn a_computer_that_stutters_all_the_time_still_gives_a_quiet_side_its_silence() {
        // Windows: the other side has said its word and sends nothing. The recorder stands still for 0.25 s in every 0.3 s.
        let on_windows = |channel, at_ms: u64| (channel == Channel::Mic || at_ms < 1_000).then_some(0.5);
        let holds: Vec<Hold> = (0..60).map(|n| Hold::new(3_000 + n * 300, 250, true)).collect();
        let mut call = Call::new();
        let mut stream = call.listen(Channel::System);
        let mut given = 0;
        for tenth in (33..210).step_by(3) {
            call.play_steps(tenth * 10, on_windows, &holds);
            given += stream.length();
            let behind = tenth * RATE / 10 - given;
            assert!(behind <= RATE * 2, "at {tenth} tenths: {behind} frames behind");
        }
    }

    #[test]
    fn a_hold_changes_no_byte_of_the_recording() {
        let files = |holds: &[Hold], heard: bool| {
            let mut call = Call::new();
            let _streams = heard.then(|| BOTH.map(|channel| call.listen(channel)));
            call.play(15, word, holds);
            let recorded = call.recorder.finish().unwrap();
            [recorded.mic_wav, recorded.system_wav].map(|file| std::fs::read(file).unwrap())
        };
        let all_off = files(&[], false);
        for all_of_it in [true, false] {
            assert!(files(&[Hold::new(4_200, 2_000, all_of_it), Hold::new(9_100, 1_000, all_of_it)], true) == all_off, "all of it: {all_of_it}");
        }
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
