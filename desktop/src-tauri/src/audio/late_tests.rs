//! A computer that does not come back from opening its sound, through the real start, watcher, recorder and stop. The pretend device
//! gives each frame a value of its own moment, the same on both sides: what is moved, lost or doubled is seen in the files.

use super::devices::{CaptureHost, DeviceLog, Route, Supervisor, watch};
use super::health::{SystemProblem, SystemSide, SystemVerdict, SystemWatch};
use super::in_time::tests::AT_LAST;
use super::in_time::{Asked, CLOSES_WITHIN, Came, Door, Kind, Openings, Time, WayIn, ends_within};
use super::types::{AudioChunk, BackendKind, CaptureError, NOT_YET};
use super::*;
use std::sync::OnceLock;
use std::sync::atomic::{AtomicBool, AtomicUsize};

/// So long an opening is waited for here.
const LIMIT: Duration = Duration::from_millis(150);
/// A stream that came late has so long for its first sound here.
const SOUND_LIMIT: Duration = Duration::from_millis(900);
const PIECE: u64 = 160;

/// The frame of the computer's one clock now.
fn frame_now() -> u64 {
    static BEGUN: OnceLock<Instant> = OnceLock::new();
    1_000_000 + BEGUN.get_or_init(Instant::now).elapsed().as_micros() as u64 * 16 / 1_000
}

fn sound(frame: u64) -> f32 {
    ((frame * 7_919) % 1_009) as f32 / 4_036.0 + 0.05
}

#[derive(Clone, Copy, Debug, PartialEq)]
enum Does {
    Opens,
    /// It opens, and its other side carries no data: what a Mac does after a no.
    Empty,
    Refuses,
    Hangs,
}

/// The pretend computer: what an opening of the microphone alone, and one with its sound, does now.
struct Computer {
    does: Mutex<[Does; 2]>,
    began: Mutex<[usize; 2]>,
    running: AtomicUsize,
    output: Mutex<String>,
    /// So long after its opening a stream has its first sound.
    first_sound_ms: AtomicU64,
    /// The services that say which devices there are, and what is allowed, answer nobody.
    says_nothing: [AtomicBool; 2],
    empty_buffers: Arc<AtomicU64>,
    /// So many frames of the other side went to the recording.
    brought: AtomicU64,
    /// So many openings of each kind came back.
    came_back: [AtomicUsize; 2],
    /// What the limits of an opening are measured by: they are over only for what hangs.
    time: Time,
    openings: OnceLock<&'static Openings>,
}

/// A stream that runs and never has a sound.
const NEVER: u64 = 3_600_000;

struct Playing {
    ends: Arc<AtomicBool>,
    recording: Option<Sender<Sender<AudioChunk>>>,
    thread: Option<JoinHandle<()>>,
    /// The frame of its first sound.
    first: u64,
    computer: &'static Computer,
}

impl Playing {
    /// What it has delivered by now, by the clock: a thread that waits for its turn is no stream that stands still.
    fn packets(&self) -> u64 {
        frame_now().saturating_sub(self.first) / PIECE
    }
}

fn close(mut playing: Playing) {
    playing.ends.store(true, Ordering::SeqCst);
    playing.recording.take();
    playing.thread.take().unwrap().join().unwrap();
    playing.computer.running.fetch_sub(1, Ordering::SeqCst);
}

impl Computer {
    fn new(mic: Does, both: Does) -> &'static Self {
        let computer: &'static Self = Box::leak(Box::new(Self {
            does: Mutex::new([mic, both]),
            began: Mutex::default(),
            running: AtomicUsize::new(0),
            output: Mutex::new("speaker".into()),
            first_sound_ms: AtomicU64::new(0),
            says_nothing: Default::default(),
            empty_buffers: Arc::default(),
            brought: AtomicU64::new(0),
            came_back: Default::default(),
            time: Time::default(),
            openings: OnceLock::new(),
        }));
        let _ = computer.openings.set(Openings::by(|under_way| computer.time.now(under_way.iter().any(|kind| computer.comes(*kind)))));
        computer
    }

    fn openings(&self) -> &'static Openings {
        self.openings.get().unwrap()
    }

    /// Whether an answer of this kind is sure to come.
    fn comes(&self, kind: Kind) -> bool {
        let does = |kind: usize| self.does.lock().unwrap()[kind] != Does::Hangs;
        match kind {
            Kind::Microphone => does(0),
            Kind::WithSound => does(1),
            Kind::Devices => !self.says_nothing[0].load(Ordering::SeqCst),
            Kind::Allowed => !self.says_nothing[1].load(Ordering::SeqCst),
        }
    }

    /// Everything that hung is back, and nothing runs any more.
    fn is_free(&self) -> bool {
        self.openings().are_over() && self.running.load(Ordering::SeqCst) == 0
    }

    /// The person says yes: both have opened when this ends.
    fn both_answer(&self) {
        self.now(Does::Opens, Does::Opens);
        soon("both open", || (0..2).all(|kind| self.came_back[kind].load(Ordering::SeqCst) == self.began.lock().unwrap()[kind]));
        wait_ms(10);
    }

    fn now(&self, mic: Does, both: Does) {
        *self.does.lock().unwrap() = [mic, both];
    }

    /// Comes back when that service answers.
    fn asked(&self, service: usize) {
        while self.says_nothing[service].load(Ordering::SeqCst) {
            std::thread::sleep(Duration::from_millis(1));
        }
    }

    fn route(&self) -> Route {
        Route { mic: Some("mic".into()), output: Some(self.output.lock().unwrap().clone()) }
    }

    fn open(&'static self, asked: &Asked, wanted: &dyn Fn() -> bool) -> Result<Playing, CaptureError> {
        let came = self.opened(asked, wanted);
        self.came_back[usize::from(asked.with_tap)].fetch_add(1, Ordering::SeqCst);
        came
    }

    fn opened(&'static self, asked: &Asked, wanted: &dyn Fn() -> bool) -> Result<Playing, CaptureError> {
        let kind = usize::from(asked.with_tap);
        self.began.lock().unwrap()[kind] += 1;
        loop {
            let does = self.does.lock().unwrap()[kind];
            match does {
                Does::Refuses => return Err(CaptureError::Permission("told no".into())),
                Does::Opens | Does::Empty if !wanted() => return Err(CaptureError::Device("nobody wants it any more".into())),
                Does::Opens | Does::Empty => break,
                Does::Hangs => std::thread::sleep(Duration::from_millis(1)),
            }
        }
        self.running.fetch_add(1, Ordering::SeqCst);
        let (recording, waits) = channel::<Sender<AudioChunk>>();
        let no_data = (*self.does.lock().unwrap() == [Does::Opens, Does::Empty] && asked.with_tap).then(|| self.empty_buffers.clone());
        let (ends, with_tap) = (Arc::new(AtomicBool::new(false)), asked.with_tap);
        let (ending, first) = (ends.clone(), (frame_now() + self.first_sound_ms.load(Ordering::SeqCst) * 16).div_ceil(PIECE) * PIECE);
        let thread = std::thread::spawn(move || {
            // As a Mac's stream: it runs from here on, and what it brings waits for its recording.
            let (mut tx, mut kept) = (None, Vec::new());
            let mut next = first;
            let mut goes_on = true;
            while goes_on {
                std::thread::sleep(Duration::from_millis(2));
                // Once more after its end, as there: what was captured until then belongs to the recording.
                goes_on = !ending.load(Ordering::SeqCst);
                while next + PIECE <= frame_now() {
                    let samples: Vec<f32> = (next..next + PIECE).map(sound).collect();
                    if let Some(empty) = &no_data {
                        empty.fetch_add(1, Ordering::SeqCst);
                    }
                    for channel in [Channel::Mic, Channel::System].into_iter().take(1 + usize::from(with_tap && no_data.is_none())) {
                        kept.push(AudioChunk { channel, samples: samples.clone(), ts_ns: Some(next * 62_500), discontinuity: false });
                    }
                    next += PIECE;
                }
                tx = tx.or_else(|| waits.try_recv().ok());
                if let Some(tx) = &tx {
                    self.brought.fetch_add(kept.iter().filter(|chunk| chunk.channel == Channel::System).map(|chunk| chunk.samples.len() as u64).sum(), Ordering::SeqCst);
                    kept.drain(..).for_each(|chunk| drop(tx.send(chunk)));
                }
            }
        });
        Ok(Playing { ends, recording: Some(recording), thread: Some(thread), first, computer: self })
    }

    /// The backend of one recording on this computer, as a Mac's is made.
    fn start(&'static self, streams: Streams, tx: Sender<AudioChunk>, asks: impl Fn() -> bool + Send + Sync + 'static, goes_on: &dyn Fn() -> bool) -> Result<Box<dyn CaptureBackend>, CaptureError> {
        let (stop, again, failure) = (Arc::new(AtomicBool::new(false)), Arc::new(AtomicBool::new(false)), Arc::new(Mutex::new(None)));
        let door = Door::new(|asked, wanted| self.open(asked, wanted), close, |playing| playing.packets() > 0, self.openings(), LIMIT).sounds_within(SOUND_LIMIT);
        let mut host = Host { computer: self, streams, tx, door, stop: stop.clone(), failure: failure.clone() };
        let (route, opened) = host.door.open_first(move || { self.asked(0); self.route() }, streams, move || { self.asked(1); asks() }, goes_on)?;
        let first = host.takes(opened);
        let supervisor = Supervisor::new(first, route, streams.mic, streams.system, Instant::now());
        let (stopping, trying) = (stop.clone(), again.clone());
        let watcher = std::thread::spawn(move || watch(host, supervisor, &stopping, &trying, &DeviceLog::default(), |_| {}, close));
        Ok(Box::new(Backend { stop, again, watcher: Some(watcher), failure, empty_buffers: self.empty_buffers.clone() }))
    }
}

struct Host {
    computer: &'static Computer,
    streams: Streams,
    tx: Sender<AudioChunk>,
    door: Door<Playing>,
    stop: Arc<AtomicBool>,
    failure: Arc<Mutex<Option<String>>>,
}

impl Host {
    fn takes(&mut self, (mut stream, failure): (Playing, Option<String>)) -> Playing {
        stream.recording.take().unwrap().send(self.tx.clone()).unwrap();
        *self.failure.lock().unwrap() = failure;
        stream
    }
}

impl CaptureHost for Host {
    type Stream = Playing;
    fn want(&self) -> Route {
        self.computer.route()
    }
    fn open(&mut self, route: &Route) -> Result<Playing, String> {
        let stop = self.stop.clone();
        let opened = self.door.open(route, self.streams, false, &|| !stop.load(Ordering::SeqCst)).map_err(|e| e.to_string())?;
        Ok(self.takes(opened))
    }
    fn close(&mut self, stream: Playing) {
        close(stream);
    }
    fn packets(&self, stream: &Playing) -> u64 {
        stream.packets()
    }
    fn rate_moved(&self, _: &Playing) -> bool {
        false
    }
    fn device_name(&self, _: &str) -> Option<String> {
        None
    }
    fn opened_at(&self, _: Instant) -> Instant {
        Instant::now()
    }
    fn tries_again(&mut self) -> bool {
        !self.door.owes_the_other_side()
    }
    fn has_come(&mut self) -> bool {
        let route = self.want();
        match self.door.came(|| route) {
            Came::Nothing => false,
            Came::Stream => true,
            Came::Failed(why) => {
                *self.failure.lock().unwrap() = Some(why);
                false
            }
        }
    }
}

struct Backend {
    stop: Arc<AtomicBool>,
    again: Arc<AtomicBool>,
    watcher: Option<JoinHandle<()>>,
    failure: Arc<Mutex<Option<String>>>,
    empty_buffers: Arc<AtomicU64>,
}

impl CaptureBackend for Backend {
    fn kind(&self) -> BackendKind {
        BackendKind::Mock
    }
    fn stop(&mut self) {
        self.stop.store(true, Ordering::SeqCst);
        // It never hangs, whatever hangs around it: what it still has to do belongs to the recording.
        ends_within(self.watcher.take(), AT_LAST);
    }
    fn system_failure(&self) -> Option<String> {
        self.failure.lock().unwrap().clone()
    }
    fn system_empty_buffers(&self) -> u64 {
        self.empty_buffers.load(Ordering::SeqCst)
    }
    fn retry_system(&mut self) -> bool {
        self.again.store(true, Ordering::SeqCst);
        true
    }
}

impl Drop for Backend {
    fn drop(&mut self) {
        self.stop();
    }
}

fn soon(what: &str, is: impl Fn() -> bool) {
    let since = Instant::now();
    while !is() {
        assert!(since.elapsed() < AT_LAST, "never: {what}");
        std::thread::sleep(Duration::from_millis(2));
    }
}

/// For what must not wait for the computer that hangs.
fn quick<T>(what: &str, does: impl FnOnce() -> T) -> T {
    let since = Instant::now();
    let answer = does();
    assert!(since.elapsed() < AT_LAST, "{what} took {:?}", since.elapsed());
    answer
}

/// Everybody who asks the running recording something, as the window, the tray and the detection do all the time.
fn everybody_is_answered(capture: &CaptureController) {
    quick("a question about the recording", || {
        let _ = (capture.is_recording(), capture.is_paused(), capture.info(), capture.elapsed_ms(), capture.levels());
        let _ = (capture.system_side(), capture.take_device_notices(), capture.recorder_stopped(), capture.moment());
    });
}

fn begin(capture: &CaptureController, computer: &'static Computer, root: &Path) -> AppResult<RecordingInfo> {
    let ends = capture.ends.load(Ordering::SeqCst);
    capture.start_on(root, RecordingMode::Call, "test", None, |streams, tx| computer.start(streams, tx, || false, &|| capture.ends.load(Ordering::SeqCst) == ends))
}

fn failure(capture: &CaptureController) -> Option<String> {
    capture.system_side().unwrap().failure
}

/// The same, and the recording does not look at its other side for it.
fn unseen_failure(capture: &CaptureController) -> Option<String> {
    capture.lock().as_ref().unwrap().backend.as_ref().unwrap().system_failure()
}

fn frames_of(path: &Path) -> Vec<i16> {
    hound::WavReader::open(path).unwrap().samples::<i16>().map(Result::unwrap).collect()
}

struct Files {
    mic: Vec<i16>,
    system: Vec<i16>,
    first: u64,
}

/// The two files of a finished recording, which are as long as each other and begin at one frame of the computer's clock.
fn files(done: &FinishedRecording) -> Files {
    let (mic, system) = (frames_of(&done.output.mic_wav), frames_of(&done.output.system_wav));
    assert_eq!(mic.len(), system.len());
    let is_from = |first: u64| (0..400).all(|i| mic[i] == dsp::f32_to_i16(sound(first + i as u64)));
    let first = (0..1_009).find(|first| is_from(*first)).expect("the microphone begins with its sound");
    Files { mic, system, first }
}

impl Files {
    fn right(&self, i: usize) -> i16 {
        dsp::f32_to_i16(sound(self.first + i as u64))
    }

    /// Not one frame of the microphone is lost, doubled or moved, from the first to `until`.
    fn microphone_is_whole(&self) {
        let last = self.mic.iter().rposition(|s| *s != 0).unwrap();
        for i in 0..=last {
            assert_eq!(self.mic[i], self.right(i), "the microphone at {i} of {last}");
        }
        assert!(self.mic.len() - last < 3_200, "it goes on until the stop");
    }

    /// Silence, and from there on each frame at its own moment. Where that is.
    fn other_side_joins(&self) -> usize {
        let from = self.system.iter().position(|s| *s != 0).expect("the other side joins");
        let last = self.system.iter().rposition(|s| *s != 0).unwrap();
        for i in from..=last {
            assert_eq!(self.system[i], self.right(i), "the other side at {i}, from {from} on");
        }
        assert!(self.system.len() - last < 3_200, "it stays until the stop");
        from
    }
}

fn wait_ms(ms: u64) {
    std::thread::sleep(Duration::from_millis(ms));
}

#[test]
fn a_computer_that_never_answers_records_the_microphone_and_every_press_is_answered() {
    let (dir, capture, computer) = (tempfile::tempdir().unwrap(), CaptureController::default(), Computer::new(Does::Opens, Does::Hangs));
    begin(&capture, computer, dir.path()).unwrap();
    let mut told = SystemWatch::default();
    assert_eq!(told.look(&capture.system_side().unwrap()), SystemVerdict::Missing(SystemProblem::NotYet));
    for _ in 0..20 {
        everybody_is_answered(&capture);
        wait_ms(20);
        assert_eq!(told.look(&capture.system_side().unwrap()), SystemVerdict::Same);
        assert_eq!(told.warning(), Some((crate::permissions::OtherSide::NotYet, crate::permissions::SYSTEM_NOT_YET)), "it stays the whole time");
    }
    assert!(capture.retry_system(), "a press that asks for the other side changes nothing");
    wait_ms(250);
    let done = quick("the stop", || capture.stop().unwrap().unwrap());
    assert_eq!(done.joined, Joined::NotYet);
    assert_eq!(*computer.began.lock().unwrap(), [1, 1], "nothing was put on top");
    let found = files(&done);
    found.microphone_is_whole();
    assert!(found.system.iter().all(|s| *s == 0));
    // It answers when the recording is over: closed again, and no file has changed.
    let before = (std::fs::read(&done.output.mic_wav).unwrap(), std::fs::read(&done.output.system_wav).unwrap(), std::fs::read(&done.output.primary).unwrap());
    computer.now(Does::Opens, Does::Opens);
    wait_ms(200);
    soon("it closes", || computer.running.load(Ordering::SeqCst) == 0);
    assert!(before == (std::fs::read(&done.output.mic_wav).unwrap(), std::fs::read(&done.output.system_wav).unwrap(), std::fs::read(&done.output.primary).unwrap()));
    assert!(!capture.is_recording());
}

#[test]
fn an_answer_that_comes_late_brings_the_other_side_at_its_own_moment() {
    let (dir, capture, computer) = (tempfile::tempdir().unwrap(), CaptureController::default(), Computer::new(Does::Opens, Does::Hangs));
    let begun = Instant::now();
    begin(&capture, computer, dir.path()).unwrap();
    let mut told = SystemWatch::default();
    told.look(&capture.system_side().unwrap());
    wait_ms(900);
    let answered = Instant::now();
    computer.now(Does::Opens, Does::Opens);
    soon("the other side joins", || failure(&capture).is_none() && capture.system_side().unwrap().frames > 0);
    let noticed_ms = answered.elapsed().as_millis() as u64;
    assert_eq!(told.look(&capture.system_side().unwrap()), SystemVerdict::Recording);
    assert_eq!(told.warning(), None, "the line goes when it is true no more");
    let silent_ms = capture.system_side().unwrap().running_ms;
    assert!(silent_ms <= answered.elapsed().as_millis() as u64, "its silence counts from the moment it joined, not from the start");
    let joined_by_ms = begun.elapsed().as_millis() as u64;
    wait_ms(300);
    let done = capture.stop().unwrap().unwrap();
    assert_eq!(*computer.began.lock().unwrap(), [1, 1]);
    let found = files(&done);
    found.microphone_is_whole();
    let from_ms = found.other_side_joins() as u64 / 16;
    assert!((900..=joined_by_ms).contains(&from_ms), "{from_ms}");
    let Joined::From(said) = done.joined else { panic!("{:?}", done.joined) };
    assert!(said.abs_diff(from_ms) < noticed_ms.max(400), "said {said}, in the file {from_ms}");
    assert_eq!(done.capture_notes.iter().filter(|note| note.starts_with("The other side is recorded from 0:")).count(), 1, "{:?}", done.capture_notes);
}

/// The device has started, and its first sound takes a moment more: a headset, or a busy computer.
#[test]
fn the_microphone_goes_on_until_the_late_stream_has_its_first_sound() {
    let (dir, capture, computer) = (tempfile::tempdir().unwrap(), CaptureController::default(), Computer::new(Does::Opens, Does::Hangs));
    begin(&capture, computer, dir.path()).unwrap();
    wait_ms(700);
    computer.first_sound_ms.store(400, Ordering::SeqCst);
    let answered = Instant::now();
    computer.now(Does::Opens, Does::Opens);
    wait_ms(250);
    let is_missing = failure(&capture).is_some();
    // A computer so slow that the sound has begun by now shows nothing here.
    assert!(is_missing || answered.elapsed() >= Duration::from_millis(400), "it is still true that the other side is missing");
    soon("the other side joins", || failure(&capture).is_none() && capture.system_side().unwrap().frames > 0);
    wait_ms(300);
    let found = files(&capture.stop().unwrap().unwrap());
    found.microphone_is_whole();
    assert!(found.other_side_joins() / 16 >= 1_050, "{}", found.other_side_joins() / 16);
}

/// The other side opens late and brings nothing: the microphone, which records, never makes room for it.
#[test]
fn a_late_stream_without_any_sound_takes_nothing_from_the_microphone() {
    let (dir, capture, computer) = (tempfile::tempdir().unwrap(), CaptureController::default(), Computer::new(Does::Opens, Does::Hangs));
    begin(&capture, computer, dir.path()).unwrap();
    wait_ms(300);
    computer.first_sound_ms.store(NEVER, Ordering::SeqCst);
    computer.time.stands(true);
    computer.now(Does::Opens, Does::Opens);
    soon("the silent one runs beside the microphone", || computer.running.load(Ordering::SeqCst) == 2);
    computer.time.forward(SOUND_LIMIT / 2);
    soon("half of its time is over", || computer.time.is_seen());
    wait_ms(250);
    assert_eq!(failure(&capture).as_deref(), Some(NOT_YET), "it may still come");
    computer.time.forward(SOUND_LIMIT / 2);
    soon("it is told", || failure(&capture).as_deref() == Some(super::platform::TAP_GAVE_NOTHING));
    soon("the silent one is closed, the microphone is not", || computer.running.load(Ordering::SeqCst) == 1);
    wait_ms(300);
    let done = capture.stop().unwrap().unwrap();
    assert_eq!((done.joined, *computer.began.lock().unwrap()), (Joined::Refused, [1, 1]), "one microphone from the start to the stop");
    let found = files(&done);
    found.microphone_is_whole();
    assert!(found.system.iter().all(|s| *s == 0));
}

/// The person answers the question for the other side with a no, in a call that goes on with the microphone.
#[test]
fn whoever_said_no_to_the_other_side_is_not_told_to_answer_the_question() {
    for (no, seen) in [(Does::Refuses, true), (Does::Empty, true), (Does::Refuses, false), (Does::Empty, false)] {
        let (dir, capture, computer) = (tempfile::tempdir().unwrap(), CaptureController::default(), Computer::new(Does::Opens, Does::Hangs));
        begin(&capture, computer, dir.path()).unwrap();
        assert_eq!(failure(&capture).as_deref(), Some(NOT_YET));
        wait_ms(200);
        computer.now(Does::Opens, no);
        if seen {
            soon("the no is known", || failure(&capture).as_deref() != Some(NOT_YET));
            wait_ms(200);
            assert_eq!(capture.system_side().unwrap().frames, 0);
        } else {
            // It comes in the last moment: nobody has looked since.
            soon("the no is there", || unseen_failure(&capture).as_deref() != Some(NOT_YET));
            soon("its buffers carry no data", || no != Does::Empty || computer.empty_buffers.load(Ordering::SeqCst) > 0);
        }
        let done = capture.stop().unwrap().unwrap();
        assert_eq!(done.joined, Joined::Refused, "{no:?}");
        assert!(crate::call_guard::joined_late(done.joined, true).is_none(), "the words for a side that was never heard come instead");
        files(&done).microphone_is_whole();
    }
    // Allowed after all, in the same call: it says from when.
    let (dir, capture, computer) = (tempfile::tempdir().unwrap(), CaptureController::default(), Computer::new(Does::Opens, Does::Hangs));
    begin(&capture, computer, dir.path()).unwrap();
    wait_ms(1_200);
    computer.now(Does::Opens, Does::Refuses);
    soon("the no is known", || failure(&capture).as_deref() != Some(NOT_YET));
    computer.now(Does::Opens, Does::Opens);
    assert!(capture.retry_system());
    soon("the other side is there", || capture.system_side().unwrap().frames > 0);
    let done = capture.stop().unwrap().unwrap();
    assert!(matches!(done.joined, Joined::From(ms) if ms >= 1_000), "{:?}", done.joined);
}

/// Both sides are recorded, then the devices change and the computer does not answer for a while, or never again.
#[test]
fn a_call_that_had_both_sides_is_never_told_as_one_of_only_your_voice() {
    for comes_back in [true, false] {
        let (dir, capture, computer) = (tempfile::tempdir().unwrap(), CaptureController::default(), Computer::new(Does::Opens, Does::Opens));
        begin(&capture, computer, dir.path()).unwrap();
        soon("both sides", || failure(&capture).is_none() && capture.system_side().unwrap().frames > 0);
        wait_ms(1_200);
        assert_eq!(failure(&capture), None);
        let mut told = SystemWatch::default();
        assert_eq!((told.look(&capture.system_side().unwrap()), told.warning()), (SystemVerdict::Recording, None), "the other person was heard");
        computer.now(Does::Opens, Does::Hangs);
        *computer.output.lock().unwrap() = "headset".into();
        soon("the other side is said to be missing", || failure(&capture).as_deref() == Some(NOT_YET));
        assert_eq!(told.look(&capture.system_side().unwrap()), SystemVerdict::Missing(SystemProblem::NotYet), "at once, though it was heard before");
        for _ in 0..11 {
            wait_ms(100);
            assert_eq!(told.look(&capture.system_side().unwrap()), SystemVerdict::Same);
            assert_eq!(told.warning(), Some((crate::permissions::OtherSide::NotYet, crate::permissions::SYSTEM_NOT_YET)), "it stays the whole time");
        }
        if comes_back {
            computer.now(Does::Opens, Does::Opens);
            soon("the other side is back", || failure(&capture).is_none() && capture.system_side().unwrap().frames > 0);
            assert_eq!((told.look(&capture.system_side().unwrap()), told.warning()), (SystemVerdict::Recording, None));
        }
        let done = capture.stop().unwrap().unwrap();
        assert_eq!(done.joined, Joined::InTime, "never \"Only your voice was recorded\", nor \"from here on\"");
        assert_eq!(crate::call_guard::joined_late(done.joined, true), None);
        let missing: Vec<_> = done.capture_notes.iter().filter(|note| note.starts_with("The other side is missing from 0:")).collect();
        assert_eq!(missing.len(), 1, "{:?}", done.capture_notes);
        assert_eq!(missing[0].contains(" to the end: "), !comes_back, "{missing:?}");
        assert!(!done.capture_notes.iter().any(|note| note.contains("before that only the microphone")), "{:?}", done.capture_notes);
    }
}

/// The same, and the computer first says no: the moment in the note is the one at which the other side is really back.
#[test]
fn an_other_side_that_comes_back_after_a_no_is_noted_with_its_own_moments() {
    let (dir, capture, computer) = (tempfile::tempdir().unwrap(), CaptureController::default(), Computer::new(Does::Opens, Does::Opens));
    begin(&capture, computer, dir.path()).unwrap();
    // A moment is known as well as the recording was looked at: on a slow computer the longest time between two looks, and never later
    // than the look that found it.
    let (looked, longest) = (std::cell::Cell::new(Instant::now()), std::cell::Cell::new(Duration::ZERO));
    let failure = |capture: &CaptureController| {
        let failure = failure(capture);
        longest.set(longest.get().max(looked.replace(Instant::now()).elapsed()));
        failure
    };
    for _ in 0..12 {
        wait_ms(100);
        failure(&capture);
    }
    computer.now(Does::Opens, Does::Hangs);
    *computer.output.lock().unwrap() = "headset".into();
    soon("it is missing", || failure(&capture).as_deref() == Some(NOT_YET));
    let known_ms = capture.elapsed_ms();
    computer.now(Does::Opens, Does::Refuses);
    soon("the no is told", || failure(&capture).as_deref() == Some("permission denied for told no"));
    let notes = || capture.lock().as_ref().unwrap().capture_notes.clone();
    let written = capture.lock().as_ref().unwrap().link.system_frames.clone();
    // The recorder still writes what was captured before the no: that is no other side that is back.
    let late = 320;
    written.fetch_add(late, Ordering::SeqCst);
    for _ in 0..12 {
        wait_ms(100);
        failure(&capture);
        assert!(notes().is_empty(), "it is not back: {:?}", notes());
    }
    soon("all of before is written", || written.load(Ordering::SeqCst) == computer.brought.load(Ordering::SeqCst) + late);
    failure(&capture);
    computer.now(Does::Opens, Does::Opens);
    *computer.output.lock().unwrap() = "speaker".into();
    soon("it is back", || failure(&capture).is_none() && !notes().is_empty());
    let back_ms = capture.elapsed_ms();
    let done = capture.stop().unwrap().unwrap();
    let system = frames_of(&done.output.system_wav);
    // The longest silence of the file, in ms: where the note has to stand.
    let mut hole = (0, 0);
    let mut from = None;
    for (i, sample) in system.iter().enumerate() {
        match (*sample == 0, from) {
            (true, None) => from = Some(i),
            (false, Some(began)) => {
                if i - began > hole.1 - hole.0 {
                    hole = (began, i);
                }
                from = None;
            }
            _ => {}
        }
    }
    let at = |note: &str, before: &str| {
        let (minutes, seconds) = note.split_once(before).unwrap().1.split_once(':').unwrap();
        minutes.parse::<u64>().unwrap() * 60 + seconds[..2].parse::<u64>().unwrap()
    };
    let most = 1 + longest.get().as_secs();
    let [note] = &done.capture_notes[..] else { panic!("{:?}", done.capture_notes) };
    for (said, in_file, found_ms) in [(at(note, "missing from "), hole.0 as u64 / 16_000, known_ms), (at(note, " to "), hole.1 as u64 / 16_000, back_ms)] {
        let latest = (in_file + most).max(found_ms.div_ceil(1_000));
        assert!((in_file.saturating_sub(most)..=latest).contains(&said), "{note}, in the file at {in_file} s, found at {found_ms} ms");
    }
    assert!(hole.1 / 16 > 2_000 && at(note, "missing from ") < at(note, " to "), "{note}");
    assert_eq!(done.joined, Joined::InTime);
}

/// The watchdog's start, or a second press, while the first one still waits for the computer.
#[test]
fn of_two_starts_one_begins_the_recording_and_the_other_one_knows_that_it_did_not() {
    let (dir, capture, computer) = (tempfile::tempdir().unwrap(), CaptureController::default(), Computer::new(Does::Opens, Does::Hangs));
    let start = || loop {
        match capture.begin_on(dir.path(), RecordingMode::Call, "test", None, &|| true, |streams, tx, goes_on| computer.start(streams, tx, || false, goes_on)) {
            // On a slow computer the first one may open longer than the second one waits: it tries again, as the watchdog does.
            Err(told) if told.to_string() == crate::permissions::STILL_OPENS => {}
            began => break began.unwrap().unwrap(),
        }
    };
    assert!(!capture.is_opening());
    computer.time.stands(true);
    let (first, second) = std::thread::scope(|scope| {
        let first = scope.spawn(start);
        soon("the first one opens", || capture.is_opening());
        assert!(!capture.is_recording(), "the watchdog sees both");
        let second = scope.spawn(start);
        wait_ms(50);
        computer.time.stands(false);
        (first.join().unwrap(), second.join().unwrap())
    });
    assert_eq!((first.1, second.1), (true, false));
    assert_eq!(first.0.client_ref, second.0.client_ref, "one recording");
    assert!(!capture.is_opening() && capture.is_recording());
    assert_eq!(computer.began.lock().unwrap()[1], 1);
    capture.stop().unwrap().unwrap();
}

/// A question of the computer stands, and the person presses Record again: the first press records by itself after the answer.
#[test]
fn a_second_press_is_told_that_the_recording_begins_by_itself() {
    let (dir, capture) = (tempfile::tempdir().unwrap(), CaptureController::default());
    let opens = capture.turn(Some(RecordingMode::Call), &|| true).unwrap();
    let told = capture.begin_on(dir.path(), RecordingMode::Call, "test", None, &|| true, |_, _, _| panic!("nothing opens beside it")).unwrap_err();
    assert_eq!(told.to_string(), crate::permissions::STILL_OPENS);
    assert!(!told.to_string().contains("again") && told.to_string().contains("begins by itself"));
    drop(opens);
    assert!(!capture.is_opening());
}

/// A voice note, or Record now in the room, still opens the microphone, and a call begins. The note has recorded nothing yet, so it
/// makes room: the call is the one that records, from its beginning, and it is told that it does.
#[test]
fn a_call_that_begins_while_a_note_still_opens_records_in_its_place() {
    for note in [RecordingMode::MicNote, RecordingMode::VoiceNote] {
        let (dir, capture, computer) = (tempfile::tempdir().unwrap(), CaptureController::default(), Computer::new(Does::Hangs, Does::Hangs));
        // The question of the computer stands: without a call the note would wait for its answer.
        // Nobody waits for ever, so that a mistake here is seen as one.
        let begun = Instant::now();
        let start = |mode| capture.begin_on(dir.path(), mode, "test", None, &|| begun.elapsed() < AT_LAST * 3, |streams, tx, goes_on| computer.start(streams, tx, || true, goes_on));
        let (noted, called) = std::thread::scope(|scope| {
            let noted = scope.spawn(|| (start(note), Instant::now()));
            soon("the note opens", || capture.is_opening());
            wait_ms(50);
            let since = Instant::now();
            let called = scope.spawn(|| start(RecordingMode::Call));
            let (noted, left) = noted.join().unwrap();
            assert!(left - since < AT_LAST, "{note:?} makes room at once: {:?}", left - since);
            soon("the call opens", || capture.is_opening());
            computer.now(Does::Opens, Does::Opens);
            (noted.unwrap(), called.join().unwrap().unwrap().unwrap())
        });
        assert!(noted.is_none(), "{note:?} did not begin, and that is no mistake to tell");
        assert!(called.1 && called.0.mode == RecordingMode::Call, "{note:?}: the call's own start began it");
        assert_eq!(capture.info().unwrap().client_ref, called.0.client_ref);
        // The recorder makes its folder on a thread of its own.
        wait_ms(300);
        soon("the call has its folder", || std::fs::read_dir(dir.path()).unwrap().count() > 0);
        assert_eq!(std::fs::read_dir(dir.path()).unwrap().count(), 1, "nothing is left of the note");
        capture.stop().unwrap().unwrap();
        soon("all are closed", || computer.running.load(Ordering::SeqCst) == 0);
    }
}

/// The note was a moment faster, or another one is pressed meanwhile: the call's start finds the note and is told so, never "it
/// begins by itself" of a recording that is not the call's.
#[test]
fn a_call_is_told_of_a_note_that_was_faster_and_never_waits_behind_a_second_one() {
    let (dir, capture, computer) = (tempfile::tempdir().unwrap(), CaptureController::default(), Computer::new(Does::Opens, Does::Opens));
    let begun = Instant::now();
    let start = |mode| capture.begin_on(dir.path(), mode, "test", None, &|| begun.elapsed() < AT_LAST * 3, |streams, tx, goes_on| computer.start(streams, tx, || true, goes_on));
    let note = start(RecordingMode::MicNote).unwrap().unwrap();
    let (runs, is_new) = start(RecordingMode::Call).unwrap().unwrap();
    assert!(note.1 && !is_new && runs.mode == RecordingMode::MicNote);
    capture.stop().unwrap().unwrap();

    // One opens, a second one waits behind it, and the call comes last: it is the one that records.
    computer.now(Does::Hangs, Does::Hangs);
    let called = std::thread::scope(|scope| {
        let first = scope.spawn(|| start(RecordingMode::MicNote));
        soon("the note opens", || capture.is_opening());
        let since = Instant::now();
        let second = scope.spawn(|| start(RecordingMode::MicNote));
        wait_ms(100);
        let called = scope.spawn(|| start(RecordingMode::Call));
        assert!(first.join().unwrap().unwrap().is_none());
        // The second one made room as well, or the call was before it: then it waits, and is told of the call.
        wait_ms(200);
        computer.now(Does::Opens, Does::Opens);
        match second.join().unwrap() {
            Ok(second) => assert!(second.is_none_or(|(runs, is_new)| !is_new && runs.mode == RecordingMode::Call)),
            // On a computer so slow that the call opened longer than anybody waits.
            Err(told) => assert!(since.elapsed() >= super::in_time::OPENS_WITHIN && told.to_string() == crate::permissions::STILL_OPENS, "{told}"),
        }
        called.join().unwrap().unwrap().unwrap()
    });
    assert!(called.1 && called.0.mode == RecordingMode::Call);
    capture.stop().unwrap().unwrap();
}

/// A device that cannot be interrupted (Windows) opens longer than anybody waits: the call goes on waiting for the note that makes
/// room, until the call itself is over. A resume never makes room: its recording is there.
#[test]
fn a_call_waits_for_the_note_that_makes_room_as_long_as_the_call_goes_on() {
    let capture = CaptureController::default();
    let note = capture.turn(Some(RecordingMode::MicNote), &|| true).unwrap();
    assert!(!capture.gives_way());
    std::thread::scope(|scope| {
        let call = scope.spawn(|| capture.turn(Some(RecordingMode::Call), &|| true).is_some());
        soon("the note makes room", || capture.gives_way());
        std::thread::sleep(super::in_time::OPENS_WITHIN + Duration::from_millis(500));
        assert!(!call.is_finished(), "longer than one opening may take");
        drop(note);
        assert!(call.join().unwrap());
    });
    let note = capture.turn(Some(RecordingMode::VoiceNote), &|| true).unwrap();
    assert!(capture.turn(Some(RecordingMode::Call), &|| false).is_none(), "the call is over");
    drop(note);
    let resume = capture.turn(None, &|| true).unwrap();
    assert!(capture.turn(Some(RecordingMode::Call), &|| true).is_none() && !capture.gives_way());
    drop(resume);
    assert!(!capture.is_opening());
}

/// The call ends while its device opens, and that cannot be interrupted (Windows): what came is closed, and nothing is recorded.
#[test]
fn a_device_that_came_after_the_end_of_its_call_records_nothing() {
    let (dir, capture, computer) = (tempfile::tempdir().unwrap(), CaptureController::default(), Computer::new(Does::Opens, Does::Opens));
    let is_over = AtomicBool::new(false);
    let told = capture.begin_on(dir.path(), RecordingMode::Call, "test", None, &|| !is_over.load(Ordering::SeqCst), |streams, tx, _| {
        let opened = computer.start(streams, tx, || false, &|| true);
        is_over.store(true, Ordering::SeqCst);
        opened
    });
    assert!(told.unwrap_err().to_string().starts_with("Stopped before it began"));
    assert!(!capture.is_recording() && !capture.is_opening() && std::fs::read_dir(dir.path()).unwrap().count() == 0);
    soon("all are closed", || computer.running.load(Ordering::SeqCst) == 0);
}

/// Record was pressed by hand, the question stays open, and somebody allows it when the call is over long ago.
#[test]
fn a_start_by_hand_gives_up_after_its_time_and_a_yes_later_records_nothing() {
    let (dir, capture, computer) = (tempfile::tempdir().unwrap(), CaptureController::default(), Computer::new(Does::Hangs, Does::Hangs));
    let since = Instant::now();
    let goes_on = capture.goes_on(Some(LIMIT * 8));
    let told = capture.begin_on(dir.path(), RecordingMode::Call, "test", None, &goes_on, |streams, tx, goes_on| computer.start(streams, tx, || true, goes_on)).unwrap_err();
    assert!(told.to_string().starts_with("Nothing is recorded: "), "{told}");
    assert!((LIMIT * 8..AT_LAST).contains(&since.elapsed()), "neither earlier nor much later: {:?}", since.elapsed());
    computer.now(Does::Opens, Does::Opens);
    wait_ms(200);
    soon("all are closed", || computer.running.load(Ordering::SeqCst) == 0);
    assert!(!capture.is_recording() && std::fs::read_dir(dir.path()).unwrap().count() == 0);
    // Exactly its time, however slow the computer is: a yes is never given after it, and a no never before it.
    let since = Instant::now();
    let goes_on = capture.goes_on(Some(LIMIT));
    let made = Instant::now();
    loop {
        let asked = made.elapsed();
        if !goes_on() {
            break;
        }
        assert!(asked < LIMIT, "still wanted after {asked:?}");
        wait_ms(1);
    }
    assert!(since.elapsed() >= LIMIT);
    // One without a time goes on until somebody ends it.
    let goes_on = capture.goes_on(None);
    wait_ms(20);
    assert!(goes_on());
    capture.end_opening();
    assert!(!goes_on());
}

/// The service behind a small question hangs: which devices there are, or what is allowed. The start has its end all the same, the
/// watchdog may try again, and the next start records.
#[test]
fn a_start_ends_in_time_also_when_the_computer_does_not_say_its_devices_or_what_is_allowed() {
    for service in [0, 1] {
        let (dir, capture, computer) = (&*Box::leak(Box::new(tempfile::tempdir().unwrap())), &*Box::leak(Box::<CaptureController>::default()), Computer::new(Does::Hangs, Does::Hangs));
        computer.says_nothing[service].store(true, Ordering::SeqCst);
        let start = std::thread::spawn(|| capture.begin_on(dir.path(), RecordingMode::Call, "test", None, &|| true, |streams, tx, goes_on| computer.start(streams, tx, || true, goes_on)).unwrap_err());
        soon("the start opens", || capture.is_opening() || start.is_finished());
        soon("the start ends by itself", || start.is_finished());
        let told = start.join().unwrap().to_string();
        assert!(told.starts_with("Nothing is recorded: "), "{told}");
        assert!(!capture.is_opening() && !capture.is_recording(), "nothing holds the watchdog back");
        assert_eq!(std::fs::read_dir(dir.path()).unwrap().count(), 0);
        computer.says_nothing[service].store(false, Ordering::SeqCst);
        computer.now(Does::Opens, Does::Opens);
        soon("everything that hung is over", || computer.is_free());
        begin(capture, computer, dir.path()).unwrap();
        assert_eq!(failure(capture), None);
        capture.stop().unwrap().unwrap();
    }
}

/// A quit was called off or a call follows the next: the files of the first one are still being finished while the second one waits for
/// the computer. The person presses Stop (`actions::stop_recording`): the second one is over, and the first one is kept whole.
#[test]
fn a_stop_beside_files_that_are_being_finished_ends_the_start_that_waits() {
    let (dir, capture, computer) = (tempfile::tempdir().unwrap(), CaptureController::default(), Computer::new(Does::Opens, Does::Opens));
    let first = begin(&capture, computer, dir.path()).unwrap().client_ref;
    soon("the first one is heard", || capture.elapsed_ms() > 100);
    let files = capture.detach().unwrap();
    computer.now(Does::Hangs, Does::Hangs);
    let begun = || computer.began.lock().unwrap().iter().sum::<usize>();
    let before = begun();
    std::thread::scope(|scope| {
        let second = scope.spawn(|| {
            let goes_on = capture.goes_on(None);
            capture.begin_on(dir.path(), RecordingMode::Call, "test", None, &goes_on, |streams, tx, goes_on| computer.start(streams, tx, || true, goes_on))
        });
        soon("the second one waits", || begun() > before && capture.is_opening());
        wait_ms(LIMIT.as_millis() as u64 * 6);
        assert!(!second.is_finished(), "the person reads the question");
        capture.stop_pressed();
        assert!(quick("the end of the start", || second.join().unwrap()).is_err());
    });
    // Somebody allows it afterwards.
    computer.now(Does::Opens, Does::Opens);
    soon("all are closed", || computer.running.load(Ordering::SeqCst) == 0);
    assert!(!capture.is_recording() && !capture.is_opening());
    let kept = files.finish().unwrap();
    assert!(kept.info.client_ref == first && kept.output.duration_ms > 0);
    assert_eq!(std::fs::read_dir(dir.path()).unwrap().count(), 1, "the second one left nothing");
}

impl CaptureController {
    /// The start of a call while a question of the computer stands on the screen that nobody answers: it waits for the person's Stop.
    pub(crate) fn call_nobody_answers(&self, root: &Path) -> AppResult<()> {
        let (computer, is_stopped, in_time) = (Computer::new(Does::Hangs, Does::Hangs), self.is_stopped(), self.goes_on(None));
        let goes_on = || in_time() && !is_stopped();
        let told = self.begin_on(root, RecordingMode::Call, "test", None, &goes_on, |streams, tx, goes_on| computer.start(streams, tx, || true, goes_on));
        *computer.does.lock().unwrap() = [Does::Opens; 2];
        told.map(drop)
    }
}

/// A call by hand takes the place of a note, and Stop is pressed before the call has come to its devices. What the call does itself
/// with the note is no Stop.
#[test]
fn a_stop_counts_for_a_start_from_its_first_step_on() {
    for stops in [false, true] {
        let (dir, capture, computer) = (tempfile::tempdir().unwrap(), CaptureController::default(), Computer::new(Does::Opens, Does::Opens));
        let note = begin(&capture, computer, dir.path()).unwrap().client_ref;
        let is_stopped = capture.is_stopped();
        let files = capture.detach().unwrap();
        assert!(!is_stopped());
        if stops {
            capture.stop_pressed();
        }
        // As `CaptureController::start` does it.
        let in_time = capture.goes_on(None);
        let goes_on = || in_time() && !is_stopped();
        let call = capture.begin_on(dir.path(), RecordingMode::Call, "test", None, &goes_on, |streams, tx, goes_on| computer.start(streams, tx, || false, goes_on));
        assert_eq!((call.is_err(), capture.is_recording()), (stops, !stops));
        assert_eq!(files.finish().unwrap().info.client_ref, note);
        if stops {
            soon("all are closed", || computer.running.load(Ordering::SeqCst) == 0);
        } else {
            capture.stop().unwrap().unwrap();
        }
    }
}

/// Everybody said yes, the computer asks its own question, and then somebody says no in the call window. Whoever allows it in the
/// computer's question after that lets no moment of sound in.
#[test]
fn a_no_while_the_computer_opens_its_sound_is_the_end_of_that_start() {
    // The person reads the question; or the answer comes only when the opening is through already.
    for came_first in [false, true] {
        let (dir, capture, computer) = (tempfile::tempdir().unwrap(), CaptureController::default(), Computer::new(Does::Hangs, Does::Hangs));
        let begun = Instant::now();
        let told = std::thread::scope(|scope| {
            let start = scope.spawn(|| {
                crate::said_yes::gate::with_a_yes(|| {
                    let goes_on = || crate::said_yes::gate::still_agreed() && begun.elapsed() < AT_LAST * 2;
                    capture.begin_on(dir.path(), RecordingMode::Call, "test", None, &goes_on, |streams, tx, goes_on| {
                        let opened = computer.start(streams, tx, || true, goes_on);
                        if came_first {
                            crate::said_yes::gate::says_no();
                        }
                        opened
                    })
                })
            });
            soon("the start opens", || capture.is_opening());
            wait_ms(LIMIT.as_millis() as u64 * 2);
            assert!(!start.is_finished(), "the question stands");
            if !came_first {
                crate::said_yes::gate::says_no();
                soon("the no ends it, whatever the computer does", || start.is_finished());
            }
            computer.now(Does::Opens, Does::Opens);
            start.join().unwrap()
        });
        assert!(told.is_err(), "came first: {came_first}");
        wait_ms(200);
        soon("whatever opened is closed", || computer.running.load(Ordering::SeqCst) == 0);
        assert!(!capture.is_recording() && !capture.is_opening());
        assert_eq!(std::fs::read_dir(dir.path()).unwrap().count(), 0, "not one moment is written");
    }
}

#[test]
fn a_slow_answer_within_the_limit_is_as_before() {
    let (dir, capture, computer) = (tempfile::tempdir().unwrap(), CaptureController::default(), Computer::new(Does::Opens, Does::Hangs));
    computer.time.stands(true);
    std::thread::scope(|scope| {
        let start = scope.spawn(|| begin(&capture, computer, dir.path()).unwrap());
        soon("it opens", || computer.began.lock().unwrap()[1] == 1);
        computer.time.forward(LIMIT * 3 / 5);
        soon("more than half of its time is over", || computer.time.is_seen());
        wait_ms(100);
        assert!(!start.is_finished(), "it waits");
        computer.now(Does::Opens, Does::Opens);
        start.join().unwrap();
    });
    assert_eq!(failure(&capture), None);
    wait_ms(300);
    let done = capture.stop().unwrap().unwrap();
    assert_eq!((done.joined, *computer.began.lock().unwrap()), (Joined::InTime, [0, 1]));
    let found = files(&done);
    found.microphone_is_whole();
    assert_eq!(found.other_side_joins(), 0, "both sides from the first frame");
}

#[test]
fn an_answer_that_is_a_no_is_said_and_the_microphone_is_not_touched() {
    let (dir, capture, computer) = (tempfile::tempdir().unwrap(), CaptureController::default(), Computer::new(Does::Opens, Does::Hangs));
    begin(&capture, computer, dir.path()).unwrap();
    wait_ms(200);
    computer.now(Does::Opens, Does::Refuses);
    soon("the no is told", || failure(&capture).as_deref() == Some("permission denied for told no"));
    wait_ms(300);
    let done = capture.stop().unwrap().unwrap();
    assert_eq!(*computer.began.lock().unwrap(), [1, 1]);
    files(&done).microphone_is_whole();
}

#[test]
fn nothing_opens_the_start_says_so_and_the_app_goes_on_meanwhile() {
    let (dir, capture, computer) = (tempfile::tempdir().unwrap(), CaptureController::default(), Computer::new(Does::Hangs, Does::Hangs));
    std::thread::scope(|scope| {
        let start = scope.spawn(|| begin(&capture, computer, dir.path()));
        while !start.is_finished() {
            everybody_is_answered(&capture);
            assert!(!capture.is_recording());
            wait_ms(5);
        }
        let error = start.join().unwrap().unwrap_err();
        assert!(matches!(&error, AppError::Message(_)) && error.to_string().starts_with("Nothing is recorded: "), "{error}");
    });
    // Pressed again it is no worse, and when the computer is back it records.
    assert!(begin(&capture, computer, dir.path()).is_err());
    assert_eq!(*computer.began.lock().unwrap(), [1, 1], "nothing was put on top");
    assert_eq!(std::fs::read_dir(dir.path()).unwrap().count(), 0, "no recording without sound is left behind");
    computer.now(Does::Opens, Does::Opens);
    soon("all are closed", || computer.is_free());
    begin(&capture, computer, dir.path()).unwrap();
    wait_ms(200);
    assert_eq!(files(&capture.stop().unwrap().unwrap()).other_side_joins(), 0);
}

#[test]
fn a_stop_while_the_first_question_stands_ends_the_start_and_a_yes_later_records_nothing() {
    let (dir, capture, computer) = (tempfile::tempdir().unwrap(), CaptureController::default(), Computer::new(Does::Hangs, Does::Hangs));
    let ends = capture.ends.load(Ordering::SeqCst);
    std::thread::scope(|scope| {
        let start = scope.spawn(|| capture.start_on(dir.path(), RecordingMode::Call, "test", None, |streams, tx| computer.start(streams, tx, || true, &|| capture.ends.load(Ordering::SeqCst) == ends)));
        wait_ms(LIMIT.as_millis() as u64 * 6);
        assert!(!start.is_finished(), "the person reads the question");
        everybody_is_answered(&capture);
        assert!(quick("the stop", || capture.stop().unwrap()).is_none());
        assert!(quick("the end of the start", || start.join().unwrap()).is_err());
    });
    computer.now(Does::Opens, Does::Opens);
    wait_ms(200);
    soon("all are closed", || computer.running.load(Ordering::SeqCst) == 0);
    assert!(!capture.is_recording() && std::fs::read_dir(dir.path()).unwrap().count() == 0);
}

#[test]
fn a_yes_to_the_first_question_records_both_sides_without_another_press() {
    for (mic, joins_late) in [(Does::Hangs, false), (Does::Opens, true)] {
        let (dir, capture, computer) = (tempfile::tempdir().unwrap(), CaptureController::default(), Computer::new(mic, Does::Hangs));
        // Each look comes later than the whole limit. The microphone alone does not wait for the answer.
        let looks = AtomicUsize::new(0);
        let asks = move || {
            computer.time.forward(LIMIT * 2);
            let stands = joins_late || looks.fetch_add(1, Ordering::SeqCst) < 6;
            if !stands {
                computer.both_answer();
            }
            stands
        };
        capture.start_on(dir.path(), RecordingMode::Call, "test", None, |streams, tx| computer.start(streams, tx, asks, &|| true)).unwrap();
        if joins_late {
            assert_eq!(failure(&capture).as_deref(), Some(NOT_YET));
            wait_ms(LIMIT.as_millis() as u64 * 6);
            computer.now(Does::Opens, Does::Opens);
        }
        soon("both sides", || failure(&capture).is_none() && capture.system_side().unwrap().frames > 0);
        wait_ms(200);
        let found = files(&capture.stop().unwrap().unwrap());
        found.microphone_is_whole();
        assert_eq!(found.other_side_joins() > 0, joins_late, "the microphone does not wait for it if it can open");
    }
}

#[test]
fn an_answer_to_the_recording_before_never_comes_into_the_next_one() {
    let (dir, capture, computer) = (tempfile::tempdir().unwrap(), CaptureController::default(), Computer::new(Does::Opens, Does::Hangs));
    begin(&capture, computer, dir.path()).unwrap();
    wait_ms(200);
    let first = capture.stop().unwrap().unwrap();
    let before = std::fs::read(&first.output.system_wav).unwrap();
    begin(&capture, computer, dir.path()).unwrap();
    assert_eq!(failure(&capture).as_deref(), Some(NOT_YET));
    assert_eq!(computer.began.lock().unwrap()[1], 1, "nothing is put on top of the one that hangs");
    wait_ms(200);
    computer.now(Does::Opens, Does::Opens);
    soon("the other side of the second one", || failure(&capture).is_none() && capture.system_side().unwrap().frames > 0);
    assert_eq!(computer.began.lock().unwrap()[1], 2, "it has an opening of its own");
    wait_ms(200);
    let second = capture.stop().unwrap().unwrap();
    let found = files(&second);
    found.microphone_is_whole();
    assert!(found.other_side_joins() > 0);
    assert!(before == std::fs::read(&first.output.system_wav).unwrap());
    soon("all are closed", || computer.running.load(Ordering::SeqCst) == 0);
}

#[test]
fn a_device_that_changes_into_a_hanging_one_holds_up_neither_the_app_nor_the_stop() {
    for mic in [Does::Opens, Does::Hangs] {
        let (dir, capture, computer) = (tempfile::tempdir().unwrap(), CaptureController::default(), Computer::new(Does::Opens, Does::Opens));
        begin(&capture, computer, dir.path()).unwrap();
        wait_ms(200);
        computer.now(mic, Does::Hangs);
        *computer.output.lock().unwrap() = "headset".into();
        soon("it opens on the headset", || computer.began.lock().unwrap()[1] == 2);
        everybody_is_answered(&capture);
        if mic == Does::Opens {
            soon("the microphone goes on, and the other side is said to be missing", || failure(&capture).as_deref() == Some(NOT_YET));
            wait_ms(100);
        }
        let done = quick("the stop", || capture.stop().unwrap().unwrap());
        let found = files(&done);
        assert!(found.mic.len() >= 3_000 && (0..3_000).all(|i| found.mic[i] == found.right(i) && found.system[i] == found.right(i)), "what was recorded before is whole");
        computer.now(Does::Opens, Does::Opens);
        wait_ms(100);
        soon("all are closed", || computer.running.load(Ordering::SeqCst) == 0);
    }
}

#[test]
fn a_resume_that_hangs_can_be_paused_again_or_stopped() {
    for pauses in [true, false] {
        let (dir, capture, computer) = (tempfile::tempdir().unwrap(), CaptureController::default(), Computer::new(Does::Opens, Does::Opens));
        let begun = Instant::now();
        begin(&capture, computer, dir.path()).unwrap();
        wait_ms(200);
        capture.pause().unwrap();
        let paused = Instant::now();
        computer.now(Does::Hangs, Does::Hangs);
        std::thread::scope(|scope| {
            let resume = scope.spawn(|| {
                let ends = capture.ends.load(Ordering::SeqCst);
                capture.resume_on(|streams, tx| computer.start(streams, tx, || true, &|| capture.ends.load(Ordering::SeqCst) == ends))
            });
            wait_ms(100);
            everybody_is_answered(&capture);
            assert!(capture.is_paused() && !resume.is_finished());
            if pauses {
                quick("the pause", || capture.pause().unwrap());
                let said = resume.join().unwrap().unwrap_err().to_string();
                assert_eq!(said, "Nothing is paused.", "they pressed it themselves: no word of a computer that does not answer");
                assert!(capture.is_paused());
                computer.now(Does::Opens, Does::Opens);
                soon("all are closed", || computer.is_free());
                let paused = paused.elapsed();
                capture.resume_on(|streams, tx| computer.start(streams, tx, || false, &|| true)).unwrap();
                wait_ms(200);
                let recorded = Duration::from_millis(capture.elapsed_ms());
                assert!(recorded <= begun.elapsed() - paused, "the time of the pause is not recorded time");
                assert!(capture.stop().unwrap().unwrap().output.duration_ms >= 300);
            } else {
                let done = quick("the stop", || capture.stop().unwrap().unwrap());
                assert!(resume.join().unwrap().is_err());
                files(&done).microphone_is_whole();
                assert!(!capture.is_recording());
            }
        });
    }
}

/// Windows opens each side in a thread of its own and comes back at once (`platform/windows.rs`): a driver that hangs there keeps its
/// thread, and its way to the recorder, for as long as it likes.
#[test]
fn a_driver_that_never_comes_back_on_windows_does_not_hold_up_the_stop_or_the_file() {
    struct TwoThreads(Arc<AtomicBool>, Option<JoinHandle<()>>, Option<JoinHandle<()>>);
    impl CaptureBackend for TwoThreads {
        fn kind(&self) -> BackendKind {
            BackendKind::ProcessLoopback
        }
        fn stop(&mut self) {
            self.0.store(true, Ordering::SeqCst);
            ends_within(self.1.take(), AT_LAST);
            ends_within(self.2.take(), CLOSES_WITHIN);
        }
    }
    let (dir, capture) = (tempfile::tempdir().unwrap(), CaptureController::default());
    let (go, hangs) = channel::<()>();
    capture.start_on(dir.path(), RecordingMode::Call, "test", None, |_, tx| {
        let (stop, theirs) = (Arc::new(AtomicBool::new(false)), tx.clone());
        let stopping = stop.clone();
        let mut next = frame_now().div_ceil(PIECE) * PIECE;
        let speaks = std::thread::spawn(move || {
            let mut goes_on = true;
            while goes_on {
                // Once more after its end: what was captured until then belongs to the recording.
                goes_on = !stopping.load(Ordering::SeqCst);
                while next + PIECE <= frame_now() {
                    let _ = tx.send(AudioChunk { channel: Channel::Mic, samples: (next..next + PIECE).map(sound).collect(), ts_ns: Some(next * 62_500), discontinuity: false });
                    next += PIECE;
                }
                std::thread::sleep(Duration::from_millis(2));
            }
        });
        let driver = std::thread::spawn(move || {
            let _ = hangs.recv();
            let _ = theirs.send(AudioChunk { channel: Channel::System, samples: vec![0.5; 160], ts_ns: None, discontinuity: false });
        });
        Ok(Box::new(TwoThreads(stop, Some(speaks), Some(driver))))
    }).unwrap();
    wait_ms(300);
    everybody_is_answered(&capture);
    let done = quick("the stop", || capture.stop().unwrap().unwrap());
    let found = files(&done);
    found.microphone_is_whole();
    drop(go);
    wait_ms(50);
    assert!(frames_of(&done.output.system_wav).iter().all(|s| *s == 0), "what the driver brings then is in no file");
}

/// The end marker stands last: what was captured before it is written, whoever still has a sender.
#[test]
fn a_recording_ends_with_its_marker_and_loses_nothing_that_was_captured() {
    let dir = tempfile::tempdir().unwrap();
    let (tx, rx) = channel();
    let writer = spawn_recorder(dir.path().join("one"), None, rx, RecorderLink::default());
    for piece in 0..50 {
        tx.send(AudioChunk { channel: Channel::Mic, samples: vec![0.25; 160], ts_ns: Some(1 + piece * 10_000_000), discontinuity: false }).unwrap();
    }
    tx.send(end_marker()).unwrap();
    let output = quick("the end", || writer.join().unwrap().unwrap());
    assert_eq!(output.duration_ms, 500);
    assert!(tx.send(end_marker()).is_err(), "and nobody writes to it any more");
    assert!(!is_end_marker(&pause_marker()) && !is_end_marker(&resume_marker()) && !is_end_marker(&quiet_marker(Channel::Mic, false)));
    assert!(!is_pause_marker(&end_marker()) && !is_resume_marker(&end_marker()) && quiet_from(&end_marker()).is_none());
}

/// A device that says itself which frames it gave at each opening: from the first one to the last one it had when it was closed.
struct Counted {
    stop: Arc<AtomicBool>,
    thread: Option<JoinHandle<()>>,
}

impl Counted {
    /// Packets of `frames` frames, the same on every side that is wanted, each about 30 ms late, as on a busy computer: what it still
    /// holds comes when it is closed. What it gave is in `given`: from the first frame of each opening up to the one after the last yet.
    fn opens(streams: Streams, tx: Sender<AudioChunk>, frames: u64, given: &Arc<Mutex<Vec<(u64, u64)>>>) -> Result<Box<dyn CaptureBackend>, CaptureError> {
        let (stop, given) = (Arc::new(AtomicBool::new(false)), given.clone());
        let stopping = stop.clone();
        let sides: Vec<Channel> = [(streams.mic, Channel::Mic), (streams.system, Channel::System)].into_iter().filter_map(|(is_on, side)| is_on.then_some(side)).collect();
        let thread = std::thread::spawn(move || {
            let mut next = frame_now();
            let mut goes_on = true;
            given.lock().unwrap().push((next, next));
            while goes_on {
                // Once more after the end, as Windows and the Mac do: what was captured until then belongs to the recording.
                goes_on = !stopping.load(Ordering::SeqCst);
                let holds = if goes_on { 480 } else { 0 };
                while next + frames + holds <= frame_now() {
                    for side in &sides {
                        let _ = tx.send(AudioChunk { channel: *side, samples: (next..next + frames).map(sound).collect(), ts_ns: Some(next * 62_500), discontinuity: false });
                    }
                    next += frames;
                    given.lock().unwrap().last_mut().unwrap().1 = next;
                }
                std::thread::sleep(Duration::from_millis(1));
            }
        });
        Ok(Box::new(Counted { stop, thread: Some(thread) }))
    }
}

impl CaptureBackend for Counted {
    fn kind(&self) -> BackendKind {
        BackendKind::ProcessLoopback
    }
    fn stop(&mut self) {
        self.stop.store(true, Ordering::SeqCst);
        ends_within(self.thread.take(), AT_LAST);
    }
}

/// Each stretch stands in the file whole, from the device's first frame to its last, and nothing but silence beside it.
fn holds(file: &[i16], given: &[(u64, u64)], side: &str) {
    let is = |at: usize, frame: u64| file.get(at) == Some(&dsp::f32_to_i16(sound(frame)));
    let mut at = 0;
    for (n, &(first, end)) in given.iter().enumerate() {
        let begins = (at..at + 3_200).find(|&i| (0..400).all(|k| is(i + k as usize, first + k))).unwrap_or_else(|| panic!("{side}: the first frame of stretch {n} is in the file"));
        assert!(n > 0 || begins == 0, "{side}: the recording begins with the first frame, not {begins} later");
        assert!(file[at..begins].iter().all(|s| *s == 0), "{side}: only silence before stretch {n}");
        for frame in first..end {
            let i = begins + (frame - first) as usize;
            assert!(is(i, frame), "{side}: frame {} of {} in stretch {n} ({} ms before its end)", frame - first, end - first, (end - frame) / 16);
        }
        at = begins + (end - first) as usize;
    }
    assert!(file[at..].iter().all(|s| *s == 0), "{side}: nothing comes after the last frame");
}

/// From the device to the file that is uploaded: the first frame it gave and the last one are there, in a call and in a voice note,
/// with the packets of Windows (10 ms) and of a Mac (512 frames at 48 kHz), and at each pause. A phone lost a third of a second here.
#[test]
fn the_first_and_the_last_frame_of_the_device_are_in_the_recording() {
    for (mode, frames, pauses) in [(RecordingMode::Call, PIECE, 0), (RecordingMode::MicNote, PIECE, 0), (RecordingMode::Call, 171, 2), (RecordingMode::MicNote, 171, 2), (RecordingMode::Call, 1_365, 1)] {
        let (dir, capture, given) = (tempfile::tempdir().unwrap(), CaptureController::default(), Arc::new(Mutex::new(Vec::new())));
        let what = format!("{mode:?}, packets of {frames}, {pauses} pauses");
        // A computer that is busy is waited for: a stretch has at least 150 ms of sound.
        let goes_on = |opening: usize| soon("the device gives its sound", || given.lock().unwrap().get(opening).is_some_and(|(first, end)| end - first >= 2_400));
        capture.start_on(dir.path(), mode, "test", None, |streams, tx| Counted::opens(streams, tx, frames, &given)).unwrap();
        for opening in 0..pauses {
            goes_on(opening);
            capture.pause().unwrap();
            wait_ms(60);
            capture.resume_on(|streams, tx| Counted::opens(streams, tx, frames, &given)).unwrap();
        }
        goes_on(pauses);
        let done = capture.stop().unwrap().unwrap();
        let given = given.lock().unwrap().clone();
        assert_eq!(given.len(), pauses + 1, "{what}");
        let mic = frames_of(&done.output.mic_wav);
        holds(&mic, &given, &format!("{what}, microphone"));
        if mode == RecordingMode::Call {
            holds(&frames_of(&done.output.system_wav), &given, &format!("{what}, other side"));
        }
        // The file that goes up is made of these: as long as they are, and loud up to its last 5 ms.
        let sent = crate::audio::opus::decode_ogg_opus_mono(&std::fs::read(&done.output.primary).unwrap()).unwrap();
        assert_eq!(sent.len(), mic.len(), "{what}: the uploaded file");
        let loud = |part: &[i16]| dsp::rms(&part.iter().map(|s| f32::from(*s) / 32_768.0).collect::<Vec<_>>());
        let last = mic.iter().rposition(|s| *s != 0).unwrap() + 1;
        let all = loud(&sent[..last]);
        assert!(loud(&sent[..80]) > all / 2.0 && loud(&sent[last - 80..last]) > all / 2.0, "{what}: its first and its last 5 ms");
    }
}

/// A Mac gives its own rate and ours makes 16 kHz of it: what the conversion holds back at the end is one frame at most, of the
/// slower of the two rates.
#[test]
fn the_conversion_to_16_khz_keeps_back_one_frame_at_most() {
    for rate in [8_000_u32, 22_050, 24_000, 44_100, 48_000, 88_200, 96_000] {
        for frames in [1_usize, 441, 512, 4_096] {
            let mut resampler = dsp::Resampler::new(rate, 16_000);
            let packets = (rate as usize / 2).div_ceil(frames);
            let out = (0..packets).map(|_| resampler.process(&vec![0.25; frames]).len()).sum::<usize>() + resampler.finish().len();
            let given = (packets * frames) as f64 * 16_000.0 / f64::from(rate);
            let held = given - out as f64;
            assert!(held <= 16_000.0 / f64::from(rate.min(16_000)) && held > -1.0, "{rate} Hz in packets of {frames}: {out} of {given:.1} frames");
        }
    }
}

#[test]
fn a_computer_that_has_not_answered_is_no_missing_permission_and_the_line_goes_with_the_first_frames() {
    assert!(!SystemProblem::NotYet.names_permission());
    let waits = SystemSide { running_ms: 500, failure: Some(crate::audio::types::NOT_YET.into()), mic_heard: true, ..SystemSide::default() };
    let mut watch = SystemWatch::default();
    assert_eq!(watch.look(&waits), SystemVerdict::Missing(SystemProblem::NotYet), "at once");
    watch.retry();
    assert_eq!(watch.look(&SystemSide { running_ms: 90_000, ..waits.clone() }), SystemVerdict::Same, "never 'quit and reopen'");
    // Opened, and nothing has come from it yet: the line is still true.
    assert_eq!(watch.look(&SystemSide { failure: None, ..waits.clone() }), SystemVerdict::Same);
    assert!(watch.warning().is_some());
    // It delivers, though nobody speaks there.
    assert_eq!(watch.look(&SystemSide { failure: None, frames: 160, ..waits.clone() }), SystemVerdict::Recording);
    assert_eq!(watch.warning(), None);
    // One that was heard before is missing all the same, and a no after that never reads as "recorded".
    let mut watch = SystemWatch::default();
    let heard = SystemSide { running_ms: 60_000, frames: 960_000, signal: true, heard_before: true, mic_heard: true, ..SystemSide::default() };
    assert_eq!(watch.look(&heard), SystemVerdict::Recording);
    assert_eq!(watch.look(&SystemSide { failure: waits.failure.clone(), ..heard.clone() }), SystemVerdict::Missing(SystemProblem::NotYet));
    assert!(matches!(watch.look(&SystemSide { failure: Some("told no".into()), ..heard.clone() }), SystemVerdict::Missing(SystemProblem::Failed(_))));
    assert!(watch.warning().is_some());
    assert_eq!((watch.look(&heard), watch.warning()), (SystemVerdict::Recording, None));
    // A no is said as one.
    let mut watch = SystemWatch::default();
    watch.look(&waits);
    assert!(matches!(watch.look(&SystemSide { failure: Some("told no".into()), ..waits }), SystemVerdict::Missing(SystemProblem::Failed(_))));
    assert_eq!(watch.warning().unwrap().0, crate::permissions::OtherSide::Permission);
}

#[test]
fn a_driver_that_comes_back_after_the_pause_brings_nothing_of_the_pause_into_the_recording() {
    /// It delivers until it is stopped. Then it hangs, and what it had kept comes when it is let go.
    struct Hangs {
        way: WayIn,
        stop: Arc<AtomicBool>,
        thread: Vec<JoinHandle<()>>,
    }
    impl CaptureBackend for Hangs {
        fn kind(&self) -> BackendKind {
            BackendKind::ProcessLoopback
        }
        fn stop(&mut self) {
            self.stop.store(true, Ordering::SeqCst);
            ends_within(self.thread.drain(..), Duration::from_millis(100));
            self.way.close();
        }
    }
    let begun = Instant::now();
    let sent = Arc::new(AtomicUsize::new(0));
    let opens = |tx: Sender<AudioChunk>, level: f32, lets_go: Arc<AtomicBool>| {
        let (way, stop) = (WayIn::new(tx), Arc::new(AtomicBool::new(false)));
        let sound = move |at: Instant| AudioChunk { channel: Channel::Mic, samples: vec![level; 160], ts_ns: Some((at - begun).as_nanos() as u64), discontinuity: false };
        let thread = std::thread::spawn({
            let (way, stop, lets_go, sent) = (way.clone(), stop.clone(), lets_go.clone(), sent.clone());
            move || {
                while !stop.load(Ordering::SeqCst) {
                    way.send(sound(Instant::now()));
                    sent.fetch_add(1, Ordering::SeqCst);
                    wait_ms(10);
                }
                let kept = Instant::now();
                while !lets_go.load(Ordering::SeqCst) {
                    wait_ms(1);
                }
                for packet in 0..5 {
                    way.send(sound(kept + Duration::from_millis(packet * 10)));
                }
            }
        });
        Ok(Box::new(Hangs { way, stop, thread: vec![thread] }) as Box<dyn CaptureBackend>)
    };
    let (dir, capture, lets_go) = (tempfile::tempdir().unwrap(), CaptureController::default(), Arc::new(AtomicBool::new(false)));
    let started = Instant::now();
    capture.start_on(dir.path(), RecordingMode::MicNote, "test", None, |_, tx| opens(tx, 0.5, lets_go.clone())).unwrap();
    // One each 10 ms, or later.
    soon("it records", || sent.load(Ordering::SeqCst) >= 20);
    capture.pause().unwrap();
    let paused = Instant::now();
    wait_ms(1_500);
    let paused = paused.elapsed();
    capture
        .resume_on(|_, tx| {
            // The old one comes back in the very moment in which the recording goes on.
            lets_go.store(true, Ordering::SeqCst);
            wait_ms(50);
            opens(tx, 0.25, Arc::new(AtomicBool::new(true)))
        })
        .unwrap();
    let before = sent.load(Ordering::SeqCst);
    soon("it records again", || sent.load(Ordering::SeqCst) >= before + 20);
    let done = capture.stop().unwrap().unwrap();
    // Half a second more than it can have recorded, at most.
    let most_ms = (started.elapsed() - paused).as_millis() as u64 + 500;
    assert!((300..most_ms).contains(&done.output.duration_ms), "{} ms: its old clock would have put 1.5 s of silence into the file", done.output.duration_ms);
}
