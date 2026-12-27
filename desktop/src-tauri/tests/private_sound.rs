//! A proof ("Hear it") is private: it plays only into headphones, and the recording of the other side never has it.
//!
//! The tests below open no device and make no sound. One more is ignored: it plays a quiet tone, records this computer's
//! sound meanwhile (never the microphone) and measures it. It is run by hand, with the consent of whoever sits there:
//!
//! `cargo test --test private_sound -- --ignored --nocapture --exact measure::the_other_side_s_track_stays_silent_while_a_proof_plays`

use std::collections::VecDeque;
use std::path::Path;
use std::sync::atomic::{AtomicBool, AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

use desktop_lib::audio::opus::encode_opus;
use desktop_lib::audio::platform::{OutputDevice, OutputForm};
use desktop_lib::audio::play::clip::{Clip, FADE_MS, MAX_MS};
use desktop_lib::audio::play::fill::{Order, Voice, fill};
use desktop_lib::audio::play::gate::{certain, gate};
use desktop_lib::audio::play::{self, Answers, End, Facts, Headphones, Output, Player, Why, answers, run};
use desktop_lib::audio::types::TARGET_RATE;

const RATE: usize = TARGET_RATE as usize;

// ---- The gate ----------------------------------------------------------------------------------------------------

fn device(name: &str, bluetooth: bool, form: OutputForm) -> OutputDevice {
    OutputDevice { name: name.into(), bluetooth, form }
}

fn facts(output: Option<OutputDevice>) -> Facts {
    Facts { output, combined: false, whole_system: false, left_out: true }
}

/// Nobody was asked anything yet.
fn certain_only() -> Headphones {
    Headphones::Certain(Answers::default())
}

fn answered(device: &str, headset: bool) -> Headphones {
    Headphones::Certain(Answers::default().with(device, headset))
}

/// Only the person can say what these are.
fn to_ask() -> [OutputDevice; 6] {
    [
        // A headphone jack, on a Mac and on Windows: desk speakers go into it too.
        device("External Headphones", false, OutputForm::Headphones),
        device("Headphones (Realtek(R) Audio)", false, OutputForm::Headphones),
        // The headphones hint takes these for headphones: any Bluetooth device it doesn't know.
        device("WH-1000XM4", true, OutputForm::Unknown),
        device("Living Room", true, OutputForm::Unknown),
        device("Car Hands-Free", true, OutputForm::Unknown),
        device("USB Audio Device", false, OutputForm::Unknown),
    ]
}

#[test]
fn headphones_are_certain_by_what_the_system_says_or_by_their_own_name() {
    let worn = [
        device("Headphones (WH-1000XM4 Stereo)", true, OutputForm::Headphones),
        device("Sara's AirPods Pro", true, OutputForm::Unknown),
        device("USB Headset", false, OutputForm::Unknown),
        device("Sony Headphones", true, OutputForm::Unknown),
        device("Galaxy Buds2 Pro", true, OutputForm::Unknown),
    ];
    for output in worn {
        assert!(certain(&output), "{output:?}");
        assert_eq!(gate(&facts(Some(output)), &certain_only()), Ok(()));
    }
}

#[test]
fn what_only_the_person_can_say_plays_after_their_answer_and_never_before() {
    for output in to_ask() {
        let (now, name) = (facts(Some(output.clone())), output.name.as_str());
        assert!(!certain(&output), "{output:?}");
        assert_eq!(gate(&now, &certain_only()), Err(Why::Ask), "{output:?}");
        assert_eq!(gate(&now, &answered("another device", true)), Err(Why::Ask), "{output:?}: one answer is for one device");
        assert_eq!(gate(&now, &answered(name, true)), Ok(()), "{output:?}");
        assert_eq!(gate(&now, &answered(name, false)), Err(Why::Speakers), "{output:?}");
        // The answer is about the ears and about nothing else; and nobody is asked for a proof that could not play anyway.
        for headphones in [certain_only(), answered(name, true)] {
            assert_eq!(gate(&Facts { whole_system: true, ..now.clone() }, &headphones), Err(Why::WholeSystem), "{output:?}");
            assert_eq!(gate(&Facts { left_out: false, ..now.clone() }, &headphones), Err(Why::InRecording), "{output:?}");
            assert_eq!(gate(&Facts { combined: true, ..now.clone() }, &headphones), Err(Why::NotCertain), "{output:?}");
        }
    }
    // Said to be speakers, it is none, whatever its name says.
    assert_eq!(gate(&facts(Some(device("Sara's AirPods Pro", true, OutputForm::Unknown))), &answered("Sara's AirPods Pro", false)), Err(Why::Speakers));
}

#[test]
fn whatever_is_not_certain_opens_as_text() {
    let unknown = [
        device("Headset Speaker", false, OutputForm::Unknown),
        // Windows' name for the call side of a Bluetooth speaker.
        device("Headset (JBL Flip 5 Hands-Free AG Audio)", true, OutputForm::Headphones),
        // One output for both: without the plug it plays into the room, and stays the same device.
        device("Speakers/Headphones (Realtek(R) Audio)", false, OutputForm::Headphones),
    ];
    for output in unknown {
        // No answer helps: it would be right for one moment only.
        for headphones in [certain_only(), answered(&output.name, true)] {
            assert_eq!(gate(&facts(Some(output.clone())), &headphones), Err(Why::NotCertain), "{output:?}");
        }
    }
    for speakers in [device("MacBook Pro Speakers", false, OutputForm::Speakers), device("Headphones", false, OutputForm::Speakers)] {
        for headphones in [certain_only(), answered(&speakers.name, true)] {
            assert_eq!(gate(&facts(Some(speakers.clone())), &headphones), Err(Why::Speakers));
        }
    }
    assert_eq!(gate(&facts(None), &certain_only()), Err(Why::NoOutput));
}

#[test]
fn an_answer_is_kept_for_its_device_and_a_broken_file_only_asks_again() {
    let dir = tempfile::tempdir().unwrap();
    assert_eq!(Answers::read(dir.path()), Answers::default());
    answers::keep(dir.path(), "External Headphones", true).unwrap();
    answers::keep(dir.path(), "Living Room", true).unwrap();
    answers::keep(dir.path(), "Living Room", false).unwrap();
    let kept = Answers::read(dir.path());
    assert_eq!(kept.all().collect::<Vec<_>>(), [("External Headphones", true), ("Living Room", false)]);
    assert_eq!((kept.of("Living Room"), kept.of("living room")), (Some(false), None));
    assert_eq!(std::fs::read_dir(dir.path()).unwrap().count(), 1, "nothing beside the file stays");
    for broken in ["", "{", "[]", r#"{"External Headphones": "yes"}"#] {
        std::fs::write(dir.path().join(answers::FILE), broken).unwrap();
        assert_eq!(Answers::read(dir.path()), Answers::default(), "{broken}");
    }
    answers::keep(dir.path(), "External Headphones", true).unwrap();
    assert_eq!(Answers::read(dir.path()).of("External Headphones"), Some(true));
}

#[test]
fn a_recording_that_would_take_the_proof_in_stops_it_whatever_is_on_the_ears() {
    let worn = facts(Some(device("AirPods", true, OutputForm::Unknown)));
    for headphones in &[certain_only(), Headphones::Vouched] {
        assert_eq!(gate(&worn, headphones), Ok(()));
        // Windows 10, or a recording that fell back to everything this computer plays.
        assert_eq!(gate(&Facts { whole_system: true, ..worn.clone() }, headphones), Err(Why::WholeSystem));
        // A Mac's tap made before the system knew our process.
        assert_eq!(gate(&Facts { left_out: false, ..worn.clone() }, headphones), Err(Why::InRecording));
        assert_eq!(gate(&Facts { output: None, ..worn.clone() }, headphones), Err(Why::NoOutput));
    }
    // A multi-output device hands the sound on, whatever it is called.
    assert_eq!(gate(&Facts { combined: true, ..worn.clone() }, &certain_only()), Err(Why::NotCertain));
    // The measuring test may take the person's word for the headphones, and for nothing else.
    let speakers = facts(Some(device("MacBook Pro Speakers", false, OutputForm::Speakers)));
    assert_eq!(gate(&speakers, &Headphones::Vouched), Ok(()));
}

// ---- The piece ---------------------------------------------------------------------------------------------------

/// 16-bit samples whose value says where they stand: 100 for the first second, 200 for the second one and so on.
fn seconds(count: usize) -> Vec<i16> {
    (0..count * RATE).map(|i| ((i / RATE) as i16 + 1) * 100).collect()
}

fn wav(path: &Path, rate: u32, channels: u16, samples: &[i16]) {
    let spec = hound::WavSpec { channels, sample_rate: rate, bits_per_sample: 16, sample_format: hound::SampleFormat::Int };
    let mut writer = hound::WavWriter::create(path, spec).unwrap();
    samples.iter().for_each(|&s| writer.write_sample(s).unwrap());
    writer.finalize().unwrap();
}

#[test]
fn a_piece_of_a_wav_holds_its_own_moment_and_no_other() {
    let dir = tempfile::tempdir().unwrap();
    let path = dir.path().join("mic.wav");
    wav(&path, TARGET_RATE, 1, &seconds(4));
    let clip = Clip::read(&path, 1_000, 3_000).unwrap();
    assert_eq!(clip.duration_ms(), 2_000);
    let fade = FADE_MS as usize * RATE / 1000;
    assert!(clip.samples()[fade..RATE].iter().all(|s| (s - 200.0 / 32_768.0).abs() < 1e-6), "the second second");
    assert!(clip.samples()[RATE..2 * RATE - fade].iter().all(|s| (s - 300.0 / 32_768.0).abs() < 1e-6), "the third one");
    // It runs past the end: what there is.
    assert_eq!(Clip::read(&path, 3_500, 9_000).unwrap().duration_ms(), 500);
}

#[test]
fn a_wav_of_another_rate_and_more_channels_is_mixed_and_brought_to_ours() {
    let dir = tempfile::tempdir().unwrap();
    let path = dir.path().join("stereo.wav");
    // Two seconds at 48 kHz: 1,000 on the left, 3,000 on the right.
    let samples: Vec<i16> = (0..2 * 48_000).flat_map(|_| [1_000, 3_000]).collect();
    wav(&path, 48_000, 2, &samples);
    let clip = Clip::read(&path, 500, 1_500).unwrap();
    assert!((clip.samples().len() as i64 - RATE as i64).abs() <= 1, "{}", clip.samples().len());
    assert!((clip.samples()[RATE / 2] - 2_000.0 / 32_768.0).abs() < 1e-3, "the middle of both sides");
}

#[test]
fn a_piece_of_an_ogg_opus_call_is_found_by_its_time() {
    let dir = tempfile::tempdir().unwrap();
    let path = dir.path().join("recording.ogg");
    // Three seconds: a tone in the second one only.
    let side: Vec<i16> = (0..3 * RATE)
        .map(|i| if (RATE..2 * RATE).contains(&i) { (8_000.0 * (i as f32 * 440.0 * std::f32::consts::TAU / RATE as f32).sin()) as i16 } else { 0 })
        .collect();
    encode_opus(&[&side, &side], None, &path).unwrap();
    let loud = |start, end| level(Clip::read(&path, start, end).unwrap().samples());
    assert!(loud(1_100, 1_900) > -20.0);
    assert!(loud(100, 900) < -50.0 && loud(2_100, 2_900) < -50.0);
    assert_eq!(Clip::read(&path, 1_000, 1_800).unwrap().duration_ms(), 800);
    // Its last sample is the recording's last.
    assert_eq!(Clip::read(&path, 2_000, 60_000).unwrap().duration_ms(), 1_000);
}

#[test]
fn a_bad_range_a_missing_file_and_a_foreign_one_are_errors_that_name_nothing() {
    let dir = tempfile::tempdir().unwrap();
    let path = dir.path().join("call-with-sara.wav");
    wav(&path, TARGET_RATE, 1, &seconds(2));
    let foreign = dir.path().join("call-with-sara.flac");
    std::fs::write(&foreign, b"fLaC and nothing that follows").unwrap();
    let broken = dir.path().join("call-with-sara.ogg");
    encode_opus(&[&seconds(1)], None, &broken).unwrap();
    let mut bytes = std::fs::read(&broken).unwrap();
    bytes[60..].iter_mut().for_each(|b| *b = b.wrapping_mul(31).wrapping_add(7));
    std::fs::write(&broken, bytes).unwrap();
    let cases = [
        (path.clone(), 1_000, 1_000),
        (path.clone(), 1_500, 1_000),
        (path.clone(), 2_000, 3_000),
        (path.clone(), u64::MAX - 1, u64::MAX),
        (dir.path().join("call-with-sara-2.wav"), 0, 1_000),
        (dir.path().to_path_buf(), 0, 1_000),
        (foreign, 0, 1_000),
        (broken, 0, 1_000),
    ];
    for (file, start, end) in cases {
        let error = Clip::read(&file, start, end).expect_err("an error");
        assert!(!error.is_empty() && !error.contains("sara"), "{error}");
    }
    assert!(Clip::new(Vec::new()).is_err());
}

#[test]
fn a_piece_is_at_most_a_minute_and_never_clicks() {
    let clip = Clip::new(vec![1.0; 61 * RATE]).unwrap();
    assert_eq!(clip.duration_ms(), MAX_MS);
    let (samples, last) = (clip.samples(), clip.samples().len() - 1);
    assert_eq!((samples[0], samples[last]), (0.0, 0.0));
    assert!(samples.windows(2).all(|w| (w[1] - w[0]).abs() < 0.02), "no step at either end");
    assert_eq!(samples[FADE_MS as usize * RATE / 1000], 1.0);
    // A driver's or a file's nonsense is silence, and nothing is louder than full scale.
    let odd = Clip::new(vec![f32::NAN, 7.0, f32::INFINITY, -9.0, 0.5, 0.5]).unwrap();
    assert!(odd.samples().iter().all(|s| s.abs() <= 1.0), "{odd:?}");
    // One sample can't fade; it plays.
    assert_eq!(Clip::new(vec![0.5]).unwrap().samples(), [0.5]);
}

#[test]
fn at_a_device_s_rate_the_piece_is_as_long_and_never_louder() {
    let tone: Vec<f32> = (0..RATE).map(|i| 0.4 * (i as f32 * 440.0 * std::f32::consts::TAU / RATE as f32).sin()).collect();
    let clip = Clip::new(tone).unwrap();
    for rate in [8_000, 16_000, 24_000, 44_100, 48_000, 96_000] {
        let samples = clip.at_rate(rate);
        assert!((samples.len() as i64 - i64::from(rate)).abs() <= 6, "{rate}: {}", samples.len());
        assert!(samples.iter().all(|s| s.abs() <= 0.4), "{rate}");
    }
}

// ---- The device's layout -----------------------------------------------------------------------------------------

/// A voice that already plays at full loudness, at the start of `piece`.
fn loud_voice() -> Voice {
    let mut voice = Voice::new(48_000);
    let mut warm = vec![0.0; 480];
    // Beyond an empty piece only the loudness moves.
    fill(&mut voice, &[], Order::Play, std::iter::once((warm.as_mut_slice(), 1)));
    voice
}

#[test]
fn every_layout_gets_the_same_moment_on_two_channels() {
    let piece: Vec<f32> = (1..=8).map(|i| i as f32 / 10.0).collect();
    // One buffer, two channels side by side.
    let mut voice = loud_voice();
    let mut both = vec![9.0; 8];
    fill(&mut voice, &piece, Order::Play, std::iter::once((both.as_mut_slice(), 2)));
    assert_eq!(both, [0.1, 0.1, 0.2, 0.2, 0.3, 0.3, 0.4, 0.4]);
    // The next turn goes on where this one ended, and ends with the piece.
    let mut next = vec![9.0; 12];
    fill(&mut voice, &piece, Order::Play, std::iter::once((next.as_mut_slice(), 2)));
    assert_eq!(next, [0.5, 0.5, 0.6, 0.6, 0.7, 0.7, 0.8, 0.8, 0.0, 0.0, 0.0, 0.0]);
    assert!(voice.over(&piece));

    // A buffer for each channel: the same samples in both.
    let mut voice = loud_voice();
    let (mut left, mut right) = (vec![9.0; 4], vec![9.0; 4]);
    fill(&mut voice, &piece, Order::Play, [(left.as_mut_slice(), 1), (right.as_mut_slice(), 1)].into_iter());
    assert_eq!((left.as_slice(), right.as_slice()), (&piece[..4], &piece[..4]));

    // One channel; eight channels, of which two play; two streams of two channels, of which the first plays.
    let mut mono = vec![9.0; 3];
    fill(&mut loud_voice(), &piece, Order::Play, std::iter::once((mono.as_mut_slice(), 1)));
    assert_eq!(mono, [0.1, 0.2, 0.3]);
    let mut surround = vec![9.0; 16];
    fill(&mut loud_voice(), &piece, Order::Play, std::iter::once((surround.as_mut_slice(), 8)));
    assert_eq!(surround, [0.1, 0.1, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.2, 0.2, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0]);
    let (mut first, mut second) = (vec![9.0; 4], vec![9.0; 4]);
    fill(&mut loud_voice(), &piece, Order::Play, [(first.as_mut_slice(), 2), (second.as_mut_slice(), 2)].into_iter());
    assert_eq!((first.as_slice(), second.as_slice()), (&[0.1, 0.1, 0.2, 0.2][..], &[0.0; 4][..]));

    // A stream without memory, or without channels, takes nothing from the others.
    let mut voice = loud_voice();
    let (mut none, mut odd, mut good) = (Vec::new(), vec![9.0; 2], vec![9.0; 2]);
    fill(&mut voice, &piece, Order::Play, [(none.as_mut_slice(), 1), (odd.as_mut_slice(), 0), (good.as_mut_slice(), 1)].into_iter());
    assert_eq!((odd.as_slice(), good.as_slice()), (&[0.0, 0.0][..], &[0.1, 0.2][..]));
}

#[test]
fn cut_is_silence_from_the_first_sample_and_hush_fades_and_keeps_its_place() {
    let piece = vec![0.5; 4_800];
    let turn = |voice: &mut Voice, order| {
        let mut samples = vec![9.0; 480];
        fill(voice, &piece, order, std::iter::once((samples.as_mut_slice(), 1)));
        samples
    };
    let mut voice = Voice::new(48_000);
    assert!(voice.is_quiet());
    // It comes up from silence over 5 ms (240 samples), never louder than the piece.
    let up = turn(&mut voice, Order::Play);
    assert!(up[0] < 0.01 && up.windows(2).all(|w| w[1] >= w[0]) && up[479] == 0.5, "{} {}", up[0], up[479]);
    let down = turn(&mut voice, Order::Hush);
    assert!(down[0] > 0.45 && down.windows(2).all(|w| w[1] <= w[0]) && down[250..].iter().all(|s| *s == 0.0));
    assert!(voice.is_quiet());
    // Quiet for a while, then on from where it was.
    let place = format!("{voice:?}");
    assert_eq!(turn(&mut voice, Order::Hush), vec![0.0; 480]);
    assert_eq!(format!("{voice:?}"), place, "its place is kept");
    assert_eq!(turn(&mut voice, Order::Play)[479], 0.5);
    assert_eq!(turn(&mut voice, Order::Cut), vec![0.0; 480], "not one sample more");
}

// ---- The player --------------------------------------------------------------------------------------------------

/// What a pretend output does at each look, and what was done to it.
struct Pretend {
    facts: Facts,
    opens: Result<(), String>,
    looks: VecDeque<Result<bool, Why>>,
    log: Arc<Mutex<Vec<&'static str>>>,
}

impl Output for Pretend {
    fn facts(&mut self) -> Facts {
        self.facts.clone()
    }

    fn open(&mut self, _clip: &Clip) -> Result<(), String> {
        self.log.lock().unwrap().push("open");
        self.opens.clone()
    }

    fn turn(&mut self) -> Result<bool, Why> {
        std::thread::sleep(Duration::from_millis(1));
        self.looks.pop_front().unwrap_or(Ok(false))
    }

    fn close(&mut self, softly: bool) {
        self.log.lock().unwrap().push(if softly { "closed softly" } else { "closed" });
    }
}

type Log = Arc<Mutex<Vec<&'static str>>>;

fn pretend(looks: &[Result<bool, Why>]) -> (Pretend, Log) {
    let log = Log::default();
    let output = Pretend { facts: facts(Some(device("AirPods", true, OutputForm::Unknown))), opens: Ok(()), looks: looks.iter().copied().collect(), log: log.clone() };
    (output, log)
}

fn clip() -> Clip {
    Clip::new(vec![0.1; 160]).unwrap()
}

#[test]
fn a_proof_ends_in_one_of_three_ways_and_leaves_the_device_closed() {
    let go = AtomicBool::new(false);
    let (mut output, log) = pretend(&[Ok(false), Ok(false), Ok(true)]);
    assert_eq!(run(&mut output, &clip(), certain_only(), &go), End::Finished);
    assert_eq!(*log.lock().unwrap(), ["open", "closed"]);
    // The headset is pulled out in the middle: silence at once, never a fade into the room.
    let (mut output, log) = pretend(&[Ok(false), Err(Why::Changed)]);
    assert_eq!(run(&mut output, &clip(), certain_only(), &go), End::TextOnly(Why::Changed));
    assert_eq!(*log.lock().unwrap(), ["open", "closed"]);
    // An output that doesn't open.
    let (mut output, log) = pretend(&[]);
    output.opens = Err("busy".into());
    assert_eq!(run(&mut output, &clip(), certain_only(), &go), End::TextOnly(Why::NoSound));
    assert_eq!(*log.lock().unwrap(), ["open", "closed"]);
    // The gate says no, or it was stopped before it began: the device is never touched.
    let (mut output, log) = pretend(&[]);
    output.facts.output = Some(device("MacBook Pro Speakers", false, OutputForm::Speakers));
    assert_eq!(run(&mut output, &clip(), certain_only(), &go), End::TextOnly(Why::Speakers));
    assert_eq!(run(&mut output, &clip(), certain_only(), &AtomicBool::new(true)), End::Stopped);
    assert!(log.lock().unwrap().is_empty());
}

fn told(ends: &Arc<Mutex<Vec<(u8, End)>>>, which: u8) -> impl FnOnce(End) + Send + 'static {
    let ends = ends.clone();
    move |end| ends.lock().unwrap().push((which, end))
}

fn wait_until(what: impl Fn() -> bool) {
    let since = Instant::now();
    while !what() {
        assert!(since.elapsed() < Duration::from_secs(10), "it never came");
        std::thread::sleep(Duration::from_millis(2));
    }
}

#[test]
fn a_new_proof_stops_the_one_before_and_each_says_once_how_it_ended() {
    let player = Player::new();
    let ends = Arc::new(Mutex::new(Vec::new()));
    let (first, first_log) = pretend(&[]);
    player.play_on(move || first, clip(), certain_only(), told(&ends, 1));
    wait_until(|| !first_log.lock().unwrap().is_empty());
    let (second, second_log) = pretend(&[]);
    let before = first_log.clone();
    // The second one's output is made only once the first one is closed.
    let make = move || {
        assert_eq!(*before.lock().unwrap(), ["open", "closed softly"]);
        second
    };
    player.play_on(make, clip(), certain_only(), told(&ends, 2));
    wait_until(|| !second_log.lock().unwrap().is_empty());
    assert_eq!(*ends.lock().unwrap(), [(1, End::Stopped)]);
    player.stop();
    player.stop();
    wait_until(|| ends.lock().unwrap().len() == 2);
    assert_eq!(*ends.lock().unwrap(), [(1, End::Stopped), (2, End::Stopped)]);
    // Nothing plays: nothing to stop, and nothing is said again.
    player.stop();
    std::thread::sleep(Duration::from_millis(20));
    assert_eq!(ends.lock().unwrap().len(), 2);
}

/// A page that waits for the end would show "playing" for ever.
#[test]
fn an_output_that_breaks_is_told_as_no_sound() {
    struct Breaks;
    impl Output for Breaks {
        fn facts(&mut self) -> Facts {
            facts(Some(device("AirPods", true, OutputForm::Unknown)))
        }
        fn open(&mut self, _: &Clip) -> Result<(), String> {
            Ok(())
        }
        fn turn(&mut self) -> Result<bool, Why> {
            panic!("the test breaks the output here")
        }
        fn close(&mut self, _: bool) {}
    }
    let player = Player::new();
    let ends = Arc::new(Mutex::new(Vec::new()));
    let told = ends.clone();
    player.play_on(|| Breaks, clip(), certain_only(), move |end| told.lock().unwrap().push(end));
    wait_until(|| !ends.lock().unwrap().is_empty());
    // The next one plays all the same.
    let told = ends.clone();
    let (second, _) = pretend(&[Ok(true)]);
    player.play_on(move || second, clip(), certain_only(), move |end| told.lock().unwrap().push(end));
    wait_until(|| ends.lock().unwrap().len() == 2);
    assert_eq!(*ends.lock().unwrap(), [End::TextOnly(Why::NoSound), End::Finished]);
}

#[test]
fn the_end_of_one_proof_may_start_the_next() {
    static PLAYER: Player = Player::new();
    static ENDED: AtomicUsize = AtomicUsize::new(0);
    let (first, _) = pretend(&[Ok(true)]);
    PLAYER.play_on(move || first, clip(), certain_only(), |end| {
        assert_eq!(end, End::Finished);
        ENDED.fetch_add(1, Ordering::SeqCst);
        let (second, _) = pretend(&[Ok(true)]);
        PLAYER.play_on(move || second, clip(), certain_only(), |end| {
            assert_eq!(end, End::Finished);
            ENDED.fetch_add(1, Ordering::SeqCst);
        });
    });
    wait_until(|| ENDED.load(Ordering::SeqCst) == 2);
}

#[test]
fn the_end_is_told_to_a_page_in_plain_words() {
    let says = |end: End| serde_json::to_string(&end).unwrap();
    assert_eq!(says(End::Finished), r#"{"end":"finished"}"#);
    assert_eq!(says(End::TextOnly(Why::NotCertain)), r#"{"end":"text_only","why":"not_certain"}"#);
}

// ---- Off until it is measured --------------------------------------------------------------------------------------

/// The body of a function in a source file, from its first line to its closing brace at `indent`.
fn body<'a>(code: &'a str, head: &str, indent: &str) -> &'a str {
    let from = code.find(head).unwrap_or_else(|| panic!("{head} is gone"));
    let body = &code[from..];
    &body[..body.find(&format!("\n{indent}}}\n")).unwrap()]
}

#[test]
fn while_proofs_are_off_nothing_plays_and_a_recording_opens_as_it_always_did() {
    let module = include_str!("../src/audio/play/mod.rs");
    assert!(module.contains("\npub const ON: bool = false;\n"), "on only once both computers are measured");
    let guard = |code: &str, head: &str, first: &str| {
        let body = body(code, head, "");
        let body = body[body.find("{\n").unwrap() + 2..].trim_start();
        assert!(body.starts_with(first), "{head} asks first: {body}");
    };
    guard(module, "pub fn play(", "if !ON {\n        return done(End::TextOnly(Why::Off));\n    }");
    guard(module, "pub fn could_play(", "if !ON {\n        return Err(Why::Off);\n    }");
    // Settings ask nothing about a device either.
    guard(include_str!("../src/madad/hear.rs"), "pub async fn madad_headsets(", "if !play::ON {\n        return None;\n    }");

    // The warm-up stands behind one question, and a stream's opening goes through it.
    let mac = include_str!("../src/audio/platform/macos.rs");
    let mac = &mac[..mac.find("\nmod tests {").unwrap()];
    guard(mac, "fn before_tap(", "if !crate::audio::play::ON {\n        return None;\n    }");
    assert_eq!(mac.matches("warm_up(WARM_UP_WAIT)").count(), 1);
    assert!(body(mac, "fn before_tap(", "").contains("warm_up(WARM_UP_WAIT)"));
    assert_eq!(mac.matches("before_tap(").count(), 2, "its definition and the one place that opens streams");
    // Every stream of a recording comes through its door, the first one and each later one, and the door asks before it opens.
    let door = body(mac, "fn door(", "");
    assert!(door.find("let _warm = before_tap(asked.streams);").unwrap() < door.find("open_stream(").unwrap());
    assert_eq!(mac.matches("open_stream(").count(), 3, "its definition, the door, and the second tap that listens, which records nothing");
    assert!(body(mac, "    fn open_on(", "    ").contains("self.door.open(route, self.wanted(), quickly,"));
    // The ways around the switch and the gate are the measuring test's alone.
    for (name, code) in [("platform/macos.rs", mac), ("mod.rs", include_str!("../src/audio/mod.rs")), ("commands.rs", include_str!("../src/commands.rs"))] {
        assert!(!code.contains("Vouched") && !code.contains("play_even_off"), "{name}");
    }

    let said = Arc::new(Mutex::new(Vec::new()));
    let hears = said.clone();
    play::play(clip(), Answers::default(), move |end| hears.lock().unwrap().push(end));
    assert_eq!(*said.lock().unwrap(), [End::TextOnly(Why::Off)], "answered at once, without a thread or a device");
    assert_eq!(play::could_play(Answers::default()), Err(Why::Off));
}

// ---- Levels --------------------------------------------------------------------------------------------------------

/// The level of silence without one bit set, so it can be printed and compared.
const NOTHING: f32 = -120.0;

fn decibels(rms: f32) -> f32 {
    (20.0 * rms.max(1e-6).log10()).max(NOTHING)
}

/// The level (RMS) in dBFS.
fn level(samples: &[f32]) -> f32 {
    decibels(desktop_lib::audio::dsp::rms(samples))
}

/// The level of one tone alone in `samples` (Goertzel), in dBFS as [`level`] counts it.
fn tone_level(samples: &[f32], hertz: f32) -> f32 {
    if samples.is_empty() {
        return NOTHING;
    }
    let step = f64::from(hertz) * std::f64::consts::TAU / RATE as f64;
    let (sine, cosine) = samples.iter().enumerate().fold((0.0f64, 0.0f64), |(sine, cosine), (i, &s)| {
        let (at_sine, at_cosine) = (step * i as f64).sin_cos();
        (sine + f64::from(s) * at_sine, cosine + f64::from(s) * at_cosine)
    });
    let amplitude = 2.0 * (sine * sine + cosine * cosine).sqrt() / samples.len() as f64;
    decibels((amplitude / std::f64::consts::SQRT_2) as f32)
}

/// The loudest half second of one tone.
fn loudest(samples: &[f32], hertz: f32) -> f32 {
    let (window, hop) = (RATE / 2, RATE / 10);
    if samples.len() < window {
        return tone_level(samples, hertz);
    }
    (0..=(samples.len() - window) / hop).map(|i| tone_level(&samples[i * hop..i * hop + window], hertz)).fold(NOTHING, f32::max)
}

/// A tone at `level` dBFS (RMS) that comes and goes over a fifth of a second.
fn tone(hertz: f32, level: f32, length: Duration) -> Vec<f32> {
    let count = (length.as_secs_f32() * RATE as f32) as usize;
    let (peak, ramp) = (10f32.powf(level / 20.0) * std::f32::consts::SQRT_2, RATE / 5);
    (0..count)
        .map(|i| {
            let gain = (i.min(count - 1 - i) as f32 / ramp as f32).min(1.0);
            peak * gain * (i as f32 * hertz * std::f32::consts::TAU / RATE as f32).sin()
        })
        .collect()
}

#[test]
fn a_tone_is_told_from_silence_and_from_another_tone() {
    let quiet = tone(440.0, -40.0, Duration::from_secs(2));
    let middle = &quiet[RATE / 2..3 * RATE / 2];
    assert!((level(middle) + 40.0).abs() < 0.2, "{}", level(middle));
    assert!((tone_level(middle, 440.0) + 40.0).abs() < 0.2);
    assert!(tone_level(middle, 1_000.0) < -90.0, "{}", tone_level(middle, 1_000.0));
    assert!((loudest(&quiet, 440.0) + 40.0).abs() < 0.2);
    assert_eq!(level(&[0.0; 100]), NOTHING);
    assert_eq!(level(&[]), NOTHING);
    assert!(quiet[0] == 0.0 && quiet.windows(2).all(|w| (w[1] - w[0]).abs() < 0.01), "no sudden start");
}

// ---- Measured on this computer (by hand) ---------------------------------------------------------------------------

#[cfg(any(target_os = "macos", windows))]
mod measure {
    use super::*;
    use std::process::Command;
    use std::sync::mpsc::{Receiver, channel};

    use desktop_lib::audio::platform::{self, CaptureBackend, Streams};
    use desktop_lib::audio::recorder::Recorder;
    use desktop_lib::audio::types::{AudioChunk, Channel};
    use desktop_lib::audio::writer::read_mono_i16;

    /// `1`: play although the headphones are not certain, on the word of the person who runs this.
    const ANY_OUTPUT_ENV: &str = "ECHOLEDGER_MEASURE_ANY_OUTPUT";
    /// `1`: also wait for the headset to be changed, and measure again.
    const CHANGE_ENV: &str = "ECHOLEDGER_MEASURE_CHANGE";
    /// Set for the process that measures on Windows, by the one that started it.
    const INNER_ENV: &str = "ECHOLEDGER_MEASURE_INNER";

    /// The other side's track is silent below this (dBFS).
    const SILENT: f32 = -60.0;
    /// How loud the tones are: easily heard in the recording, quiet in the ears.
    const QUIET: f32 = -40.0;
    /// A tone counts as heard from here on: QUIET less what a device's own rate and mix may take.
    const HEARD: f32 = -55.0;
    /// The proof's tone and the other app's, told apart by their height.
    const OURS: f32 = 440.0;
    const THEIRS: f32 = 1_000.0;

    fn say(line: &str) {
        println!("private sound: {line}");
    }

    fn asked(name: &str) -> bool {
        std::env::var(name).is_ok_and(|v| v == "1")
    }

    /// Whether the app runs: it may be recording a real call.
    fn app_runs() -> bool {
        #[cfg(windows)]
        let list = Command::new("tasklist").args(["/NH", "/FO", "CSV"]).output();
        #[cfg(not(windows))]
        let list = Command::new("/bin/ps").args(["-axo", "comm="]).output();
        let list = list.expect("the list of running programs");
        String::from_utf8_lossy(&list.stdout).lines().any(is_the_app)
    }

    /// A line of the system's list of programs: a path on a Mac, `"name.exe","pid",…` on Windows.
    fn is_the_app(line: &str) -> bool {
        let program = line.trim_start_matches('"').split('"').next().unwrap_or_default().trim();
        let name = program.rsplit(['/', '\\']).next().unwrap_or_default();
        // EchoLedger, and a test build beside it.
        ["echoledger-desktop", "echoledger-test"].iter().any(|own| name.strip_suffix(".exe").unwrap_or(name).eq_ignore_ascii_case(own))
    }

    #[test]
    fn the_app_is_known_in_the_system_s_list_of_programs() {
        assert!(is_the_app("/Applications/EchoLedger.app/Contents/MacOS/echoledger-desktop"));
        assert!(is_the_app(r#""echoledger-desktop.exe","4711","Console","1","90,000 K""#));
        assert!(is_the_app("/Applications/EchoLedger Test.app/Contents/MacOS/echoledger-test"));
        assert!(is_the_app(r#""echoledger-test.exe","4712","Console","1","90,000 K""#));
        assert!(!is_the_app("/tmp/target/debug/deps/private_sound-0a1b2c3d"));
        assert!(!is_the_app("/usr/bin/ssh") && !is_the_app(""));
    }

    /// The recording under test: the app's own recorder on this computer's sound alone, in a folder that goes with it.
    struct Recording {
        recorder: Recorder,
        backend: Option<Box<dyn CaptureBackend>>,
        chunks: Receiver<AudioChunk>,
        dir: tempfile::TempDir,
    }

    impl Recording {
        fn start() -> Self {
            let dir = tempfile::tempdir().unwrap();
            let recorder = Recorder::create_mono(dir.path(), Channel::System).unwrap();
            let (tx, chunks) = channel();
            let backend = platform::start(Streams { mic: false, system: true }, tx).unwrap_or_else(|e| panic!("NOT MEASURED: the recording did not start ({e})"));
            Self { recorder, backend: Some(backend), chunks, dir }
        }

        /// Records on until `over` says so; the track's length then.
        fn until(&mut self, mut over: impl FnMut() -> bool) -> usize {
            while !over() {
                if let Ok(chunk) = self.chunks.recv_timeout(Duration::from_millis(10)) {
                    self.recorder.push(chunk).unwrap();
                }
            }
            self.recorder.frames().1 as usize
        }

        fn wait(&mut self, length: Duration) -> usize {
            let since = Instant::now();
            self.until(|| since.elapsed() >= length)
        }

        /// The other side's track, and nothing of it left on the disk.
        fn finish(mut self) -> Vec<f32> {
            drop(self.backend.take());
            while let Ok(chunk) = self.chunks.try_recv() {
                self.recorder.push(chunk).unwrap();
            }
            let output = self.recorder.finish().unwrap();
            let track = read_mono_i16(&output.system_wav).unwrap().into_iter().map(|s| f32::from(s) / 32_768.0).collect();
            self.dir.close().unwrap();
            track
        }
    }

    /// Plays our own quiet tone while `recording` runs: how it ended, and where it stands in the track.
    fn proof(recording: &mut Recording, length: Duration, headphones: Headphones) -> (End, std::ops::Range<usize>) {
        let from = recording.wait(Duration::ZERO);
        let end = Arc::new(Mutex::new(None));
        let ended = end.clone();
        play::play_even_off(Clip::new(tone(OURS, QUIET, length)).unwrap(), headphones, move |how| *ended.lock().unwrap() = Some(how));
        recording.until(|| end.lock().unwrap().is_some());
        // What was played last is on its way into the track still.
        let to = recording.wait(Duration::from_millis(300));
        let how = end.lock().unwrap().take().unwrap();
        (how, from..to)
    }

    /// Another app plays a quiet tone for two seconds, or the recording is not worth a word.
    #[cfg(target_os = "macos")]
    fn another_app_plays(recording: &mut Recording) -> std::ops::Range<usize> {
        let from = recording.wait(Duration::ZERO);
        let file = recording.dir.path().join("control.wav");
        // Louder in the file and turned down by the player.
        write_tone(&file, QUIET + 20.0);
        let mut player = Command::new("/usr/bin/afplay").args(["-v", "0.1"]).arg(&file).spawn().expect("afplay");
        let since = Instant::now();
        recording.until(|| player.try_wait().is_ok_and(|status| status.is_some()) || since.elapsed() > Duration::from_secs(6));
        let _ = player.kill();
        let _ = player.wait();
        from..recording.wait(Duration::from_millis(300))
    }

    /// On Windows a recording leaves our child processes out with us, so the other app is started by the process that
    /// started this one ([`beside`]): the line asks for it.
    #[cfg(windows)]
    fn another_app_plays(recording: &mut Recording) -> std::ops::Range<usize> {
        let from = recording.wait(Duration::ZERO);
        println!("{PLEASE_PLAY}");
        from..recording.wait(Duration::from_secs(5))
    }

    fn write_tone(file: &Path, loud: f32) {
        let samples: Vec<i16> = tone(THEIRS, loud, Duration::from_secs(2)).into_iter().map(|s| (s * 32_767.0) as i16).collect();
        wav(file, TARGET_RATE, 1, &samples);
    }

    #[cfg(target_os = "macos")]
    fn tap_on_us(stop: &AtomicBool, take: impl FnMut(Vec<f32>)) -> Result<(), String> {
        platform::macos::app_tap(&[std::process::id()], stop, take)
    }

    #[cfg(windows)]
    fn tap_on_us(stop: &AtomicBool, take: impl FnMut(Vec<f32>)) -> Result<(), String> {
        platform::windows::app_loopback(std::process::id(), stop, take)
    }

    /// What a tap on our own process alone hears of our tone: without this, a player that plays nothing would pass.
    fn heard_from_us(headphones: Headphones) -> f32 {
        let ended = Arc::new(AtomicBool::new(false));
        let over = ended.clone();
        play::play_even_off(Clip::new(tone(OURS, QUIET, Duration::from_secs(3))).unwrap(), headphones, move |_| over.store(true, Ordering::SeqCst));
        // The tap needs a process the system knows, and it may know ours again only once this plays.
        #[cfg(target_os = "macos")]
        {
            let since = Instant::now();
            while platform::macos::own_process_object().is_none() && since.elapsed() < Duration::from_secs(2) {
                std::thread::sleep(Duration::from_millis(10));
            }
        }
        std::thread::sleep(Duration::from_millis(300));
        let samples = Mutex::new(Vec::new());
        let heard = std::thread::scope(|scope| {
            scope.spawn(|| {
                let since = Instant::now();
                while !ended.load(Ordering::SeqCst) && since.elapsed() < Duration::from_secs(5) {
                    std::thread::sleep(Duration::from_millis(10));
                }
                ended.store(true, Ordering::SeqCst);
            });
            tap_on_us(&ended, |more| samples.lock().unwrap().extend(more))
        });
        if let Err(why) = heard {
            say(&format!("the tap on our own process did not open ({why})"));
        }
        loudest(&samples.into_inner().unwrap(), OURS)
    }

    /// A stretch of the track, as far as the track goes.
    fn part<'a>(track: &'a [f32], stretch: &std::ops::Range<usize>) -> &'a [f32] {
        &track[stretch.start.min(track.len())..stretch.end.min(track.len())]
    }

    /// Its middle: without a second at each end, where the tone comes and goes.
    fn middle(stretch: &[f32]) -> &[f32] {
        let edge = RATE.min(stretch.len() / 3);
        &stretch[edge..stretch.len() - edge]
    }

    /// One proof's line for the card, and whether the other side's track stayed silent; none when nothing was played.
    fn judge(name: &str, end: End, stretch: &[f32]) -> Option<bool> {
        if end != End::Finished {
            say(&format!("{name}: {end:?}; the tone was not played to its end"));
            return None;
        }
        let (all, ours) = (level(middle(stretch)), loudest(stretch, OURS));
        let silent = all < SILENT && ours < SILENT;
        let verdict = if silent { "silent" } else { "NOT SILENT" };
        say(&format!("{name}: a tone of {QUIET} dBFS played to its end; the other side's track {all:.1} dBFS, that tone in it at most {ours:.1} dBFS: {verdict}"));
        Some(silent)
    }

    /// The system tells a program without a window about its devices on a thread of its own only when asked to; the app
    /// has its main thread for that. Without this, a changed headset might go unseen here.
    #[cfg(target_os = "macos")]
    fn hear_of_device_changes() {
        use objc2_core_audio::*;
        use std::ptr::NonNull;
        let address = AudioObjectPropertyAddress { mSelector: kAudioHardwarePropertyRunLoop, mScope: kAudioObjectPropertyScopeGlobal, mElement: kAudioObjectPropertyElementMain };
        let none: *const std::ffi::c_void = std::ptr::null();
        // SAFETY: the property holds one run loop reference; null asks for a thread of the system's own.
        unsafe { AudioObjectSetPropertyData(kAudioObjectSystemObject as AudioObjectID, NonNull::from(&address), 0, std::ptr::null(), size_of_val(&none) as u32, NonNull::from(&none).cast()) };
    }

    /// Whether the system knows our process: only then can a Mac's tap leave it out.
    #[cfg(target_os = "macos")]
    fn known() -> String {
        platform::macos::own_process_object().map_or("none".into(), |id| format!("yes ({id})"))
    }

    fn left_out() -> &'static str {
        if play::facts().left_out { "yes" } else { "NO" }
    }

    #[cfg(windows)]
    const PLEASE_PLAY: &str = "private sound: please play the other app's tone";
    #[cfg(windows)]
    const NAME: &str = "measure::the_other_side_s_track_stays_silent_while_a_proof_plays";

    /// Runs the measuring in a process of its own and plays the other app's tone from here when it asks: a process beside
    /// it, not one of its children, which a recording on Windows leaves out too.
    #[cfg(windows)]
    fn beside() {
        use std::io::BufRead;
        let dir = tempfile::tempdir().unwrap();
        let file = dir.path().join("control.wav");
        write_tone(&file, QUIET);
        let play = format!("(New-Object System.Media.SoundPlayer '{}').PlaySync()", file.display());
        let mut inner = Command::new(std::env::current_exe().unwrap())
            .args(["--ignored", "--nocapture", "--exact", NAME])
            .env(INNER_ENV, "1")
            .stdout(std::process::Stdio::piped())
            .spawn()
            .unwrap();
        for line in std::io::BufReader::new(inner.stdout.take().unwrap()).lines().map_while(Result::ok) {
            if line == PLEASE_PLAY {
                let _ = Command::new("powershell").args(["-NoProfile", "-Command", &play]).status();
            } else {
                println!("{line}");
            }
        }
        assert!(inner.wait().unwrap().success(), "see the lines above");
    }

    #[test]
    #[ignore = "plays a quiet tone and records this computer's sound: by hand, with the person's consent"]
    fn the_other_side_s_track_stays_silent_while_a_proof_plays() {
        if !asked(INNER_ENV) {
            let (tones, length) = if asked(CHANGE_ENV) { ("4 quiet tones, 11 s", "45 s") } else { ("3 quiet tones, 8 s", "15 s") };
            say(&format!("about to play {tones} in all at {QUIET} dBFS, and to record this computer's sound, never the microphone, for about {length}; nothing is kept"));
        }
        // Refused before anything opens.
        assert!(!app_runs(), "NOT MEASURED: EchoLedger is running and may be recording a call. Quit it first.");
        assert!(!platform::others_playing(), "NOT MEASURED: another app is playing sound. Stop it first.");
        let headphones = if asked(ANY_OUTPUT_ENV) { Headphones::Vouched } else { certain_only() };
        let now = Facts { left_out: true, ..play::facts() };
        if let Err(why) = gate(&now, &headphones) {
            panic!("NOT MEASURED: the output is not certainly headphones, so nothing plays ({why:?}). {ANY_OUTPUT_ENV}=1 plays all the same, except on Windows 10.");
        }
        #[cfg(windows)]
        if !asked(INNER_ENV) {
            return beside();
        }
        let form = now.output.as_ref().map(|output| (output.form, output.bluetooth));
        say(&format!("output (form, Bluetooth): {form:?}; headphones {headphones:?}"));

        // (a) The system must know our process before the tap is made.
        #[cfg(target_os = "macos")]
        let warm = {
            hear_of_device_changes();
            say(&format!("our process object before the warm-up: {}", known()));
            let since = Instant::now();
            let warm = platform::macos::warm_up(platform::macos::WARM_UP_WAIT);
            say(&format!("our process object after {} ms of warm-up: {}", since.elapsed().as_millis(), known()));
            warm
        };
        let since = Instant::now();
        let mut recording = Recording::start();
        say(&format!("the recording opened in {} ms; our own sound is left out: {}", since.elapsed().as_millis(), left_out()));
        #[cfg(target_os = "macos")]
        {
            drop(warm);
            recording.wait(Duration::from_millis(500));
            say(&format!("our process object once the warm-up closed: {}", known()));
        }

        // (b) The first proof of a call, after a second of whatever this computer plays by itself.
        let from = recording.wait(Duration::from_secs(1));
        let before = from..recording.wait(Duration::from_secs(1));
        let (first, first_at) = proof(&mut recording, Duration::from_secs(3), headphones.clone());
        // (c) Another app's tone must be found, or the silence above says nothing.
        let theirs = another_app_plays(&mut recording);

        // (d) After a change of the headset.
        let mut again = None;
        if asked(CHANGE_ENV) {
            let was = platform::output_device();
            say("change the headset now: pull it out, put it in or choose another output (20 s)");
            let since = Instant::now();
            let mut looked = Instant::now();
            let mut changed = false;
            recording.until(|| {
                if looked.elapsed() >= Duration::from_millis(250) {
                    looked = Instant::now();
                    changed = platform::output_device() != was;
                }
                changed || since.elapsed() >= Duration::from_secs(20)
            });
            if changed {
                // The recording opens again on the new device.
                recording.wait(Duration::from_secs(5));
                say(&format!("the output changed; our own sound is left out: {}", left_out()));
                again = Some(proof(&mut recording, Duration::from_secs(3), headphones.clone()));
            } else {
                say("after a change of the headset: NOT MEASURED, nothing changed in 20 s");
            }
        }
        let track = recording.finish();
        let ours = heard_from_us(headphones);

        // The judgement.
        let nothing = level(part(&track, &before));
        say(&format!("the other side's track before the proof: {nothing:.1} dBFS"));
        let silent = judge("first proof of a call", first, part(&track, &first_at));
        let control = loudest(part(&track, &theirs), THEIRS);
        say(&format!("another app's tone in the same track: {control:.1} dBFS"));
        say(&format!("our tone on a tap of our own process: {ours:.1} dBFS"));
        let after = again.map(|(end, at)| (end, judge("after the change of the headset", end, part(&track, &at))));

        assert!(control >= HEARD, "NOT MEASURED: System Audio Recording is not allowed for this terminal (System Settings, Privacy & Security, Screen & System Audio Recording)");
        assert!(ours >= HEARD, "NOT MEASURED: our own tone was not heard on our own process either, so its absence proves nothing");
        assert!(nothing < SILENT, "NOT MEASURED: another app was playing sound");
        assert!(silent == Some(true), "FAILED: see the first proof above");
        match after {
            None | Some((_, Some(true))) => {}
            Some((End::TextOnly(Why::Speakers | Why::NotCertain | Why::NoOutput), None)) => say("after the change no headphones are certain: text only is right"),
            Some(_) => panic!("FAILED: see the proof after the change above"),
        }
        say(&format!("PASSED: under {SILENT} dBFS"));
    }
}
