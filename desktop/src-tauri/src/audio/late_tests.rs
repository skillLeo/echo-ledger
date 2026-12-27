//! A computer that does not come back from opening its sound, through the real start, watcher, recorder and stop. The pretend device
//! gives each frame a value of its own moment, the same on both sides: what is moved, lost or doubled is seen in the files.

use super::devices::{CaptureHost, DeviceLog, Route, Supervisor, watch};
use super::health::{SystemProblem, SystemSide, SystemVerdict, SystemWatch};
use super::in_time::{Asked, CLOSES_WITHIN, Came, Door, Openings, WayIn, ends_within};
use super::types::{AudioChunk, BackendKind, CaptureError, NOT_YET};
use super::*;
use std::sync::OnceLock;
use std::sync::atomic::{AtomicBool, AtomicUsize};

/// So long an opening is waited for here.
const LIMIT: Duration = Duration::from_millis(150);
/// A stream that came late has so long for its first sound here.
const SOUND_LIMIT: Duration = Duration::from_millis(900);
/// Nobody who only asks waits longer than this.
const AT_ONCE: Duration = Duration::from_millis(500);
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
    openings: &'static Openings,
}

struct Playing {
    ends: Arc<AtomicBool>,
    recording: Option<Sender<Sender<AudioChunk>>>,
    thread: Option<JoinHandle<()>>,
    packets: Arc<AtomicU64>,
    computer: &'static Computer,
}

fn close(mut playing: Playing) {
    playing.ends.store(true, Ordering::SeqCst);
    playing.recording.take();
    playing.thread.take().unwrap().join().unwrap();
    playing.computer.running.fetch_sub(1, Ordering::SeqCst);
}

impl Computer {
    fn new(mic: Does, both: Does) -> &'static Self {
        Box::leak(Box::new(Self { does: Mutex::new([mic, both]), began: Mutex::default(), running: AtomicUsize::new(0), output: Mutex::new("speaker".into()), first_sound_ms: AtomicU64::new(0), openings: Box::leak(Box::default()) }))
    }

    fn now(&self, mic: Does, both: Does) {
        *self.does.lock().unwrap() = [mic, both];
    }

    fn route(&self) -> Route {
        Route { mic: Some("mic".into()), output: Some(self.output.lock().unwrap().clone()) }
    }

    fn open(&'static self, asked: &Asked, wanted: &dyn Fn() -> bool) -> Result<Playing, CaptureError> {
        let kind = usize::from(asked.with_tap);
        self.began.lock().unwrap()[kind] += 1;
        loop {
            let does = self.does.lock().unwrap()[kind];
            match does {
                Does::Refuses => return Err(CaptureError::Permission("told no".into())),
                Does::Opens if !wanted() => return Err(CaptureError::Device("nobody wants it any more".into())),
                Does::Opens => break,
                Does::Hangs => std::thread::sleep(Duration::from_millis(1)),
            }
        }
        self.running.fetch_add(1, Ordering::SeqCst);
        let (recording, waits) = channel::<Sender<AudioChunk>>();
        let (ends, packets, with_tap) = (Arc::new(AtomicBool::new(false)), Arc::new(AtomicU64::new(0)), asked.with_tap);
        let (ending, counts, first) = (ends.clone(), packets.clone(), frame_now() + self.first_sound_ms.load(Ordering::SeqCst) * 16);
        let thread = std::thread::spawn(move || {
            // As a Mac's stream: it runs from here on, and what it brings waits for its recording.
            let (mut tx, mut kept) = (None, Vec::new());
            let mut next = first.div_ceil(PIECE) * PIECE;
            let mut goes_on = true;
            while goes_on {
                std::thread::sleep(Duration::from_millis(2));
                // Once more after its end, as there: what was captured until then belongs to the recording.
                goes_on = !ending.load(Ordering::SeqCst);
                while next + PIECE <= frame_now() {
                    let samples: Vec<f32> = (next..next + PIECE).map(sound).collect();
                    for channel in [Channel::Mic, Channel::System].into_iter().take(1 + usize::from(with_tap)) {
                        kept.push(AudioChunk { channel, samples: samples.clone(), ts_ns: Some(next * 62_500), discontinuity: false });
                    }
                    counts.fetch_add(1, Ordering::SeqCst);
                    next += PIECE;
                }
                tx = tx.or_else(|| waits.try_recv().ok());
                if let Some(tx) = &tx {
                    kept.drain(..).for_each(|chunk| drop(tx.send(chunk)));
                }
            }
        });
        Ok(Playing { ends, recording: Some(recording), thread: Some(thread), packets, computer: self })
    }

    /// The backend of one recording on this computer, as a Mac's is made.
    fn start(&'static self, streams: Streams, tx: Sender<AudioChunk>, asks: &dyn Fn() -> bool, goes_on: &dyn Fn() -> bool) -> Result<Box<dyn CaptureBackend>, CaptureError> {
        let (stop, again, failure) = (Arc::new(AtomicBool::new(false)), Arc::new(AtomicBool::new(false)), Arc::new(Mutex::new(None)));
        // The time after an answer is the matter of the tests in `in_time`: here it stands still, so a slow computer changes nothing.
        let begun = Instant::now();
        let door = Door::new(|asked, wanted| self.open(asked, wanted), close, |playing| playing.packets.load(Ordering::SeqCst) > 0, self.openings, LIMIT).sounds_within(SOUND_LIMIT).clock(move || begun);
        let mut host = Host { computer: self, streams, tx, door, stop: stop.clone(), failure: failure.clone() };
        let (route, opened) = host.door.open_first(&|| self.route(), streams, asks, goes_on)?;
        let first = host.takes(opened);
        let supervisor = Supervisor::new(first, route, streams.mic, streams.system, Instant::now());
        let (stopping, trying) = (stop.clone(), again.clone());
        let watcher = std::thread::spawn(move || watch(host, supervisor, &stopping, &trying, &DeviceLog::default(), close));
        Ok(Box::new(Backend { stop, again, watcher: Some(watcher), failure }))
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
        stream.packets.load(Ordering::SeqCst)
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
}

impl CaptureBackend for Backend {
    fn kind(&self) -> BackendKind {
        BackendKind::Mock
    }
    fn stop(&mut self) {
        self.stop.store(true, Ordering::SeqCst);
        ends_within(self.watcher.take(), CLOSES_WITHIN);
    }
    fn system_failure(&self) -> Option<String> {
        self.failure.lock().unwrap().clone()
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
        assert!(since.elapsed() < Duration::from_secs(10), "never: {what}");
        std::thread::sleep(Duration::from_millis(2));
    }
}

fn quick<T>(what: &str, within: Duration, does: impl FnOnce() -> T) -> T {
    let since = Instant::now();
    let answer = does();
    assert!(since.elapsed() < within, "{what} took {:?}", since.elapsed());
    answer
}

/// Everybody who asks the running recording something, as the window, the tray and the detection do all the time.
fn everybody_is_answered(capture: &CaptureController) {
    quick("a question about the recording", AT_ONCE, || {
        let _ = (capture.is_recording(), capture.is_paused(), capture.info(), capture.elapsed_ms(), capture.levels());
        let _ = (capture.system_side(), capture.take_device_notices(), capture.recorder_stopped(), capture.moment());
    });
}

fn begin(capture: &CaptureController, computer: &'static Computer, root: &Path) -> AppResult<RecordingInfo> {
    let ends = capture.ends.load(Ordering::SeqCst);
    capture.start_on(root, RecordingMode::Call, "test", None, |streams, tx| computer.start(streams, tx, &|| false, &|| capture.ends.load(Ordering::SeqCst) == ends))
}

fn failure(capture: &CaptureController) -> Option<String> {
    capture.system_side().unwrap().failure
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
    let done = quick("the stop", Duration::from_secs(2), || capture.stop().unwrap().unwrap());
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
    begin(&capture, computer, dir.path()).unwrap();
    let mut told = SystemWatch::default();
    told.look(&capture.system_side().unwrap());
    wait_ms(900);
    computer.now(Does::Opens, Does::Opens);
    soon("the other side joins", || failure(&capture).is_none() && capture.system_side().unwrap().frames > 0);
    assert_eq!(told.look(&capture.system_side().unwrap()), SystemVerdict::Recording);
    assert_eq!(told.warning(), None, "the line goes when it is true no more");
    assert!(capture.system_side().unwrap().running_ms < 800, "its silence counts from the moment it joined, not from the start");
    wait_ms(300);
    let done = capture.stop().unwrap().unwrap();
    assert_eq!(*computer.began.lock().unwrap(), [1, 1]);
    let found = files(&done);
    found.microphone_is_whole();
    let from_ms = found.other_side_joins() as u64 / 16;
    assert!((900..3_000).contains(&from_ms), "{from_ms}");
    let Joined::From(said) = done.joined else { panic!("{:?}", done.joined) };
    assert!(said.abs_diff(from_ms) < 400, "said {said}, in the file {from_ms}");
    assert_eq!(done.capture_notes.iter().filter(|note| note.starts_with("The other side is recorded from 0:0")).count(), 1, "{:?}", done.capture_notes);
}

/// The device has started, and its first sound takes a moment more: a headset, or a busy computer.
#[test]
fn the_microphone_goes_on_until_the_late_stream_has_its_first_sound() {
    let (dir, capture, computer) = (tempfile::tempdir().unwrap(), CaptureController::default(), Computer::new(Does::Opens, Does::Hangs));
    begin(&capture, computer, dir.path()).unwrap();
    wait_ms(700);
    computer.first_sound_ms.store(400, Ordering::SeqCst);
    computer.now(Does::Opens, Does::Opens);
    wait_ms(250);
    assert!(failure(&capture).is_some(), "it is still true that the other side is missing");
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
    computer.first_sound_ms.store(3_600_000, Ordering::SeqCst);
    computer.now(Does::Opens, Does::Opens);
    soon("the silent one runs beside the microphone", || computer.running.load(Ordering::SeqCst) == 2);
    wait_ms(SOUND_LIMIT.as_millis() as u64 / 2);
    assert_eq!(failure(&capture).as_deref(), Some(NOT_YET), "it may still come");
    soon("it is told", || failure(&capture).as_deref() == Some(super::platform::TAP_GAVE_NOTHING));
    soon("the silent one is closed, the microphone is not", || computer.running.load(Ordering::SeqCst) == 1);
    wait_ms(300);
    let done = capture.stop().unwrap().unwrap();
    assert_eq!((done.joined, *computer.began.lock().unwrap()), (Joined::NotYet, [1, 1]), "one microphone from the start to the stop");
    let found = files(&done);
    found.microphone_is_whole();
    assert!(found.system.iter().all(|s| *s == 0));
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
        let missing: Vec<_> = done.capture_notes.iter().filter(|note| note.starts_with("The other side is missing from 0:0")).collect();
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
    for _ in 0..12 {
        wait_ms(100);
        capture.system_side().unwrap();
    }
    computer.now(Does::Opens, Does::Hangs);
    *computer.output.lock().unwrap() = "headset".into();
    soon("it is missing", || failure(&capture).as_deref() == Some(NOT_YET));
    computer.now(Does::Opens, Does::Refuses);
    soon("the no is told", || failure(&capture).as_deref() == Some("permission denied for told no"));
    let notes = || capture.lock().as_ref().unwrap().capture_notes.clone();
    for _ in 0..12 {
        wait_ms(100);
        capture.system_side().unwrap();
        assert!(notes().is_empty(), "it is not back: {:?}", notes());
    }
    computer.now(Does::Opens, Does::Opens);
    *computer.output.lock().unwrap() = "speaker".into();
    soon("it is back", || failure(&capture).is_none() && !notes().is_empty());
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
    let [note] = &done.capture_notes[..] else { panic!("{:?}", done.capture_notes) };
    assert!(at(note, "missing from ").abs_diff(hole.0 as u64 / 16_000) <= 1, "{note}, in the file from {} ms", hole.0 / 16);
    assert!(at(note, " to ").abs_diff(hole.1 as u64 / 16_000) <= 1 && hole.1 / 16 > 2_000, "{note}, in the file to {} ms", hole.1 / 16);
    assert_eq!(done.joined, Joined::InTime);
}

/// The watchdog's start, or a second press, while the first one still waits for the computer.
#[test]
fn of_two_starts_one_begins_the_recording_and_the_other_one_knows_that_it_did_not() {
    let (dir, capture, computer) = (tempfile::tempdir().unwrap(), CaptureController::default(), Computer::new(Does::Opens, Does::Hangs));
    let start = || capture.begin_on(dir.path(), RecordingMode::Call, "test", None, &|| true, |streams, tx, goes_on| computer.start(streams, tx, &|| false, goes_on)).unwrap().unwrap();
    assert!(!capture.is_opening());
    let (first, second) = std::thread::scope(|scope| {
        let first = scope.spawn(start);
        soon("the first one opens", || capture.is_opening());
        assert!(!capture.is_recording(), "the watchdog sees both");
        let second = scope.spawn(start);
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
        let start = |mode| capture.begin_on(dir.path(), mode, "test", None, &|| begun.elapsed() < Duration::from_secs(20), |streams, tx, goes_on| computer.start(streams, tx, &|| true, goes_on));
        let (noted, called) = std::thread::scope(|scope| {
            let noted = scope.spawn(|| (start(note), Instant::now()));
            soon("the note opens", || capture.is_opening());
            wait_ms(50);
            let since = Instant::now();
            let called = scope.spawn(|| start(RecordingMode::Call));
            let (noted, left) = noted.join().unwrap();
            assert!(left - since < AT_ONCE * 2, "{note:?} makes room at once: {:?}", left - since);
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
    let start = |mode| capture.begin_on(dir.path(), mode, "test", None, &|| begun.elapsed() < Duration::from_secs(20), |streams, tx, goes_on| computer.start(streams, tx, &|| true, goes_on));
    let note = start(RecordingMode::MicNote).unwrap().unwrap();
    let (runs, is_new) = start(RecordingMode::Call).unwrap().unwrap();
    assert!(note.1 && !is_new && runs.mode == RecordingMode::MicNote);
    capture.stop().unwrap().unwrap();

    // One opens, a second one waits behind it, and the call comes last: it is the one that records.
    computer.now(Does::Hangs, Does::Hangs);
    let called = std::thread::scope(|scope| {
        let first = scope.spawn(|| start(RecordingMode::MicNote));
        soon("the note opens", || capture.is_opening());
        let second = scope.spawn(|| start(RecordingMode::MicNote));
        wait_ms(100);
        let called = scope.spawn(|| start(RecordingMode::Call));
        assert!(first.join().unwrap().unwrap().is_none());
        // The second one made room as well, or the call was before it: then it waits, and is told of the call.
        wait_ms(200);
        computer.now(Does::Opens, Does::Opens);
        let second = second.join().unwrap().unwrap();
        assert!(second.is_none_or(|(runs, is_new)| !is_new && runs.mode == RecordingMode::Call));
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
        let opened = computer.start(streams, tx, &|| false, &|| true);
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
    let told = capture.begin_on(dir.path(), RecordingMode::Call, "test", None, &goes_on, |streams, tx, goes_on| computer.start(streams, tx, &|| true, goes_on)).unwrap_err();
    assert!(told.to_string().starts_with("Nothing is recorded: "), "{told}");
    assert!((LIMIT * 8..Duration::from_secs(20)).contains(&since.elapsed()), "neither earlier nor much later: {:?}", since.elapsed());
    computer.now(Does::Opens, Does::Opens);
    wait_ms(200);
    soon("all are closed", || computer.running.load(Ordering::SeqCst) == 0);
    assert!(!capture.is_recording() && std::fs::read_dir(dir.path()).unwrap().count() == 0);
    // One without a time goes on until somebody ends it.
    let goes_on = capture.goes_on(None);
    wait_ms(20);
    assert!(goes_on());
    capture.end_opening();
    assert!(!goes_on());
}

#[test]
fn a_slow_answer_within_the_limit_is_as_before() {
    let (dir, capture, computer) = (tempfile::tempdir().unwrap(), CaptureController::default(), Computer::new(Does::Opens, Does::Hangs));
    let answers = std::thread::spawn(move || {
        std::thread::sleep(LIMIT * 3 / 5);
        computer.now(Does::Opens, Does::Opens);
    });
    begin(&capture, computer, dir.path()).unwrap();
    answers.join().unwrap();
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
    soon("all are closed", || computer.running.load(Ordering::SeqCst) == 0);
    wait_ms(50);
    begin(&capture, computer, dir.path()).unwrap();
    wait_ms(200);
    assert_eq!(files(&capture.stop().unwrap().unwrap()).other_side_joins(), 0);
}

#[test]
fn a_stop_while_the_first_question_stands_ends_the_start_and_a_yes_later_records_nothing() {
    let (dir, capture, computer) = (tempfile::tempdir().unwrap(), CaptureController::default(), Computer::new(Does::Hangs, Does::Hangs));
    let ends = capture.ends.load(Ordering::SeqCst);
    std::thread::scope(|scope| {
        let start = scope.spawn(|| capture.start_on(dir.path(), RecordingMode::Call, "test", None, |streams, tx| computer.start(streams, tx, &|| true, &|| capture.ends.load(Ordering::SeqCst) == ends)));
        wait_ms(LIMIT.as_millis() as u64 * 6);
        assert!(!start.is_finished(), "the person reads the question");
        everybody_is_answered(&capture);
        assert!(quick("the stop", Duration::from_secs(2), || capture.stop().unwrap()).is_none());
        assert!(quick("the end of the start", Duration::from_secs(2), || start.join().unwrap()).is_err());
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
        let is_open = AtomicBool::new(true);
        std::thread::scope(|scope| {
            scope.spawn(|| {
                wait_ms(LIMIT.as_millis() as u64 * 6);
                is_open.store(false, Ordering::SeqCst);
                computer.now(Does::Opens, Does::Opens);
            });
            capture.start_on(dir.path(), RecordingMode::Call, "test", None, |streams, tx| computer.start(streams, tx, &|| is_open.load(Ordering::SeqCst), &|| true)).unwrap();
        });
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
        let done = quick("the stop", Duration::from_secs(2), || capture.stop().unwrap().unwrap());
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
        begin(&capture, computer, dir.path()).unwrap();
        wait_ms(200);
        capture.pause().unwrap();
        computer.now(Does::Hangs, Does::Hangs);
        std::thread::scope(|scope| {
            let resume = scope.spawn(|| {
                let ends = capture.ends.load(Ordering::SeqCst);
                capture.resume_on(|streams, tx| computer.start(streams, tx, &|| true, &|| capture.ends.load(Ordering::SeqCst) == ends))
            });
            wait_ms(100);
            everybody_is_answered(&capture);
            assert!(capture.is_paused() && !resume.is_finished());
            if pauses {
                quick("the pause", AT_ONCE, || capture.pause().unwrap());
                let said = resume.join().unwrap().unwrap_err().to_string();
                assert_eq!(said, "Nothing is paused.", "they pressed it themselves: no word of a computer that does not answer");
                assert!(capture.is_paused());
                computer.now(Does::Opens, Does::Opens);
                soon("all are closed", || computer.running.load(Ordering::SeqCst) == 0);
                wait_ms(50);
                capture.resume_on(|streams, tx| computer.start(streams, tx, &|| false, &|| true)).unwrap();
                wait_ms(200);
                assert!(capture.elapsed_ms() < 900, "the time of the pause is not recorded time");
                assert!(capture.stop().unwrap().unwrap().output.duration_ms >= 300);
            } else {
                let done = quick("the stop", Duration::from_secs(2), || capture.stop().unwrap().unwrap());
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
    struct TwoThreads(Arc<AtomicBool>, Vec<JoinHandle<()>>);
    impl CaptureBackend for TwoThreads {
        fn kind(&self) -> BackendKind {
            BackendKind::ProcessLoopback
        }
        fn stop(&mut self) {
            self.0.store(true, Ordering::SeqCst);
            ends_within(self.1.drain(..), CLOSES_WITHIN);
        }
    }
    let (dir, capture) = (tempfile::tempdir().unwrap(), CaptureController::default());
    let (go, hangs) = channel::<()>();
    capture.start_on(dir.path(), RecordingMode::Call, "test", None, |_, tx| {
        let (stop, theirs) = (Arc::new(AtomicBool::new(false)), tx.clone());
        let stopping = stop.clone();
        let speaks = std::thread::spawn(move || {
            let mut next = frame_now().div_ceil(PIECE) * PIECE;
            while !stopping.load(Ordering::SeqCst) {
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
        Ok(Box::new(TwoThreads(stop, vec![speaks, driver])))
    }).unwrap();
    wait_ms(300);
    everybody_is_answered(&capture);
    let done = quick("the stop", Duration::from_secs(2), || capture.stop().unwrap().unwrap());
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
    let output = quick("the end", Duration::from_secs(5), || writer.join().unwrap().unwrap());
    assert_eq!(output.duration_ms, 500);
    assert!(tx.send(end_marker()).is_err(), "and nobody writes to it any more");
    assert!(!is_end_marker(&pause_marker()) && !is_end_marker(&resume_marker()) && !is_end_marker(&quiet_marker(Channel::Mic, false)));
    assert!(!is_pause_marker(&end_marker()) && !is_resume_marker(&end_marker()) && quiet_from(&end_marker()).is_none());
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
    let opens = |tx: Sender<AudioChunk>, level: f32, lets_go: Arc<AtomicBool>| {
        let (way, stop) = (WayIn::new(tx), Arc::new(AtomicBool::new(false)));
        let sound = move |at: Instant| AudioChunk { channel: Channel::Mic, samples: vec![level; 160], ts_ns: Some((at - begun).as_nanos() as u64), discontinuity: false };
        let thread = std::thread::spawn({
            let (way, stop, lets_go) = (way.clone(), stop.clone(), lets_go.clone());
            move || {
                while !stop.load(Ordering::SeqCst) {
                    way.send(sound(Instant::now()));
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
    capture.start_on(dir.path(), RecordingMode::MicNote, "test", None, |_, tx| opens(tx, 0.5, lets_go.clone())).unwrap();
    wait_ms(200);
    capture.pause().unwrap();
    wait_ms(1_500);
    capture
        .resume_on(|_, tx| {
            // The old one comes back in the very moment in which the recording goes on.
            lets_go.store(true, Ordering::SeqCst);
            wait_ms(50);
            opens(tx, 0.25, Arc::new(AtomicBool::new(true)))
        })
        .unwrap();
    wait_ms(200);
    let done = capture.stop().unwrap().unwrap();
    assert!((300..900).contains(&done.output.duration_ms), "{} ms: its old clock would have put 1.5 s of silence into the file", done.output.duration_ms);
}
