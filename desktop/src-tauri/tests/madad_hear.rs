//! "Hear it" (`madad::hear`): which sound belongs to a proof. No device is opened here and nothing is heard; that the
//! recording never has the sound is measured in tests/private_sound.rs.

use std::f32::consts::TAU;
use std::path::Path;
use std::thread;
use std::time::{Duration, Instant};

use desktop_lib::audio::opus::encode_opus;
use desktop_lib::audio::play::{Clip, Why};
use desktop_lib::audio::recorder::Recorder;
use desktop_lib::audio::types::{AudioChunk, Channel, TARGET_RATE};
use desktop_lib::audio::writer::{encode_stereo_flac, read_mono_i16};
use desktop_lib::madad::hear::{
    Cannot, Newest, Place, Proof, Shelf, Sound, Turns, copy_name, levels, of_now, of_old,
};
use madad_record::record::Side;
use serde_json::{Value, json};

const RATE: usize = TARGET_RATE as usize;
/// Two voices that can be told apart: how often each swings in a second.
const ME: f32 = 200.0;
const THEM: f32 = 500.0;

fn tone(hz: f32, from_ms: usize, ms: usize) -> Vec<f32> {
    let at = |n: usize| (n as f32 / RATE as f32 * hz * TAU).sin() * 0.5;
    (from_ms * RATE / 1000..(from_ms + ms) * RATE / 1000)
        .map(at)
        .collect()
}

/// How often the sound swings in a second, by where it goes up through zero.
fn hz(clip: &Clip) -> f32 {
    let ups = clip
        .samples()
        .windows(2)
        .filter(|two| two[0] < 0.0 && two[1] >= 0.0)
        .count();
    ups as f32 * 1000.0 / clip.duration_ms() as f32
}

fn near(clip: &Clip, wanted: f32) -> bool {
    (hz(clip) - wanted).abs() < wanted / 10.0
}

fn proof(json: Value) -> Proof {
    serde_json::from_value(json).unwrap()
}

fn place(start_ms: u64, end_ms: u64) -> Place {
    Place { start_ms, end_ms }
}

// ---- Which proofs have a sound -----------------------------------------------------------------------------------

/// D-25: a rule is never in a sound, whatever a page sends along with it.
#[test]
fn a_rule_never_has_a_sound() {
    for rule in [
        json!({"kind": "rule", "rule_id": "r-1", "text": "Not below 4,500"}),
        json!({"kind": "rule", "rule_id": "r-1", "text": "Not below 4,500", "recording_id": "r_1dec", "start_ms": 1_000, "end_ms": 2_000,
               "said_by": "me", "playable": true}),
    ] {
        assert_eq!(proof(rule).sound(), None);
    }
}

#[test]
fn what_nobody_said_aloud_has_no_sound() {
    for silent in [
        json!({"kind": "document", "file_id": "f_q2", "name": "Quotation-v2.pdf", "page": 2, "quote": "Separate price.", "quote_lang": "en"}),
        json!({"kind": "calendar", "country": "SA", "date": "2027-01-15", "source": "s"}),
        json!({"kind": "web", "url": "https://example.com", "title": "t", "quote": "q", "checked_at": "2026-12-01T15:12:00+03:00"}),
        json!({"kind": "user", "text": "You heard the yes", "at": "2026-12-01T15:12:00+03:00", "said_by": "them"}),
        json!({"kind": "something_new", "start_ms": 1, "end_ms": 2}),
    ] {
        assert_eq!(proof(silent).sound(), None);
    }
}

#[test]
fn an_earlier_recording_is_heard_only_where_the_server_says_so() {
    for kind in ["call", "voice_note"] {
        let of = |playable: bool| {
            proof(
                json!({"kind": kind, "recording_id": "r_1dec", "start_ms": 872_000, "end_ms": 875_400, "said_by": "them", "playable": playable}),
            )
        };
        assert_eq!(of(false).sound(), None);
        assert_eq!(
            of(true).sound(),
            Some(Sound::Old {
                recording: "r_1dec".into(),
                place: place(872_000, 875_400)
            })
        );
    }
}

#[test]
fn words_of_this_call_have_the_sound_of_their_side() {
    for (said_by, side) in [("me", Side::Me), ("them", Side::Them), ("both", Side::Both)] {
        let of = proof(
            json!({"kind": "this_call", "call": "c_7f3k", "line_id": "them-188", "said_by": said_by, "start_ms": 3_000, "end_ms": 4_500}),
        );
        assert_eq!(
            of.sound(),
            Some(Sound::Now {
                call: "c_7f3k".into(),
                side,
                place: place(3_000, 4_500)
            })
        );
    }
}

/// The window still shows the first call while the next one is recorded: "Hear it again" must not play the second one.
#[test]
fn words_of_the_call_before_are_never_looked_for_in_the_next_one() {
    let mut newest = Newest::default();
    assert_eq!(newest.recording("c_first"), None);
    newest.is("c_first", Some("rec-1".into()));
    assert_eq!(newest.recording("c_first"), Some("rec-1"));
    newest.is("c_second", Some("rec-2".into()));
    assert_eq!(newest.recording("c_first"), None);
    assert_eq!(newest.recording("c_second"), Some("rec-2"));
    assert_eq!(newest.recording(""), None);
    // The record broke and began again in the same recording.
    newest.is("c_second-again", Some("rec-2".into()));
    assert_eq!(newest.recording("c_second-again"), Some("rec-2"));
    // The recording was over before its record opened: nothing of the one before is taken for it.
    newest.is("c_third", None);
    assert_eq!(newest.recording("c_third"), None);
    newest.is("c_fourth", Some("rec-4".into()));
    newest.forget();
    assert_eq!(newest.recording("c_fourth"), None, "signed out");
}

/// A proof that does not say which call it belongs to is refused before anything is looked for.
#[test]
fn words_of_this_call_name_their_call() {
    let nameless = json!({"kind": "this_call", "line_id": "them-188", "said_by": "them", "start_ms": 1, "end_ms": 2});
    assert!(serde_json::from_value::<Proof>(nameless).is_err());
}

#[test]
fn a_place_without_length_and_an_id_that_is_a_path_have_no_sound() {
    let of = |id: &str, start: u64, end: u64| {
        proof(json!({"kind": "call", "recording_id": id, "start_ms": start, "end_ms": end, "said_by": "me", "playable": true})).sound()
    };
    assert_eq!(of("r_1", 5_000, 5_000), None);
    assert_eq!(of("r_1", 5_000, 4_000), None);
    for id in [
        "",
        "..",
        "../settings",
        "a/b",
        "a\\b",
        "a.b",
        &"x".repeat(65),
    ] {
        assert_eq!(of(id, 1, 2), None, "{id}");
        assert_eq!(copy_name(id), None, "{id}");
    }
    assert!(of("01JF3Q", 1, 2).is_some());
}

// ---- "Hear it again": the files of the recording that runs -------------------------------------------------------

fn say(recorder: &mut Recorder, channel: Channel, hz: f32, from_ms: usize, ms: usize) {
    for at in (from_ms..from_ms + ms).step_by(100) {
        recorder
            .push(AudioChunk {
                channel,
                samples: tone(hz, at, 100),
                ts_ns: None,
                discontinuity: false,
            })
            .unwrap();
    }
}

/// The recorder writes the length into the file's header every two seconds; what came since is in the file all the same.
#[test]
fn the_last_words_are_heard_while_the_recording_still_writes() {
    let dir = tempfile::tempdir().unwrap();
    let mut recorder = Recorder::create(dir.path(), false).unwrap();
    say(&mut recorder, Channel::Mic, ME, 0, 3_900);
    say(&mut recorder, Channel::System, THEM, 0, 3_900);
    let known = read_mono_i16(&dir.path().join("system.wav")).unwrap().len();
    assert!(
        known <= 2 * RATE,
        "the header says the length of the last time it was written: {known}"
    );

    let words = place(2_400, 3_400);
    let them = of_now(dir.path(), Side::Them, words, Duration::ZERO).unwrap();
    assert_eq!(them.duration_ms(), 1_000);
    assert!(near(&them, THEM), "{} Hz", hz(&them));
    let me = of_now(dir.path(), Side::Me, words, Duration::ZERO).unwrap();
    assert!(near(&me, ME), "{} Hz", hz(&me));
    // One microphone for everybody: its own file.
    let both = of_now(dir.path(), Side::Both, words, Duration::ZERO).unwrap();
    assert!(near(&both, ME));

    // The recording has every sample that came, and goes on.
    say(&mut recorder, Channel::Mic, ME, 3_900, 1_100);
    say(&mut recorder, Channel::System, THEM, 3_900, 1_100);
    let output = recorder.finish().unwrap();
    for wav in [&output.mic_wav, &output.system_wav] {
        assert_eq!(read_mono_i16(wav).unwrap().len(), 5 * RATE);
    }
    // After its end the files are still there for a while, and say their length.
    let after = of_now(dir.path(), Side::Them, place(4_000, 5_000), Duration::ZERO).unwrap();
    assert_eq!(after.duration_ms(), 1_000);
}

#[test]
fn words_that_are_not_written_yet_are_waited_for() {
    let dir = tempfile::tempdir().unwrap();
    let mut recorder = Recorder::create(dir.path(), false).unwrap();
    say(&mut recorder, Channel::System, THEM, 0, 1_000);
    let writes = thread::spawn(move || {
        thread::sleep(Duration::from_millis(150));
        say(&mut recorder, Channel::System, THEM, 1_000, 2_000);
        recorder
    });
    let clip = of_now(
        dir.path(),
        Side::Them,
        place(900, 2_000),
        Duration::from_secs(20),
    )
    .unwrap();
    assert_eq!(clip.duration_ms(), 1_100);
    drop(writes.join().unwrap());
}

#[test]
fn a_place_the_recording_never_reached_is_not_waited_for_long() {
    let dir = tempfile::tempdir().unwrap();
    let mut recorder = Recorder::create(dir.path(), false).unwrap();
    say(&mut recorder, Channel::System, THEM, 0, 3_000);
    let asked = Instant::now();
    let late = place(60_000, 61_000);
    assert!(of_now(dir.path(), Side::Them, late, Duration::from_millis(80)).is_err());
    assert!(asked.elapsed() >= Duration::from_millis(80));
    // Deleted: there is nothing to wait for.
    let gone = dir.path().join("gone");
    let asked = Instant::now();
    assert!(of_now(&gone, Side::Them, late, Duration::from_secs(60)).is_err());
    assert!(asked.elapsed() < Duration::from_secs(30));
}

#[test]
fn a_file_that_is_not_the_recorder_s_is_never_played() {
    let dir = tempfile::tempdir().unwrap();
    std::fs::write(dir.path().join("system.wav"), [0x55; 4_000]).unwrap();
    assert!(of_now(dir.path(), Side::Them, place(0, 20), Duration::ZERO).is_err());
    let spec = hound::WavSpec {
        channels: 2,
        sample_rate: 48_000,
        bits_per_sample: 16,
        sample_format: hound::SampleFormat::Int,
    };
    let mut other = hound::WavWriter::create(dir.path().join("system.wav"), spec).unwrap();
    (0..9_600).for_each(|n| other.write_sample(n as i16).unwrap());
    other.finalize().unwrap();
    assert!(of_now(dir.path(), Side::Them, place(0, 20), Duration::ZERO).is_err());
}

// ---- An earlier recording ----------------------------------------------------------------------------------------

fn as_i16(samples: &[f32]) -> Vec<i16> {
    samples.iter().map(|s| (s * 32_767.0) as i16).collect()
}

/// Three seconds of one voice, then three of the other.
fn two_voices() -> Vec<i16> {
    as_i16(&[tone(ME, 0, 3_000), tone(THEM, 3_000, 3_000)].concat())
}

fn hears_the_second_voice(file: &Path) {
    let clip = of_old(file, place(3_500, 4_500)).unwrap();
    assert_eq!(clip.duration_ms(), 1_000);
    assert!(near(&clip, THEM), "{} Hz", hz(&clip));
    assert!(near(&of_old(file, place(1_000, 2_000)).unwrap(), ME));
    // One that runs past the end stops there; one behind the end is none.
    assert!((900..=1_100).contains(&of_old(file, place(5_000, 9_000)).unwrap().duration_ms()));
    assert!(of_old(file, place(60_000, 61_000)).is_err());
}

#[test]
fn a_recording_is_heard_at_its_place_whatever_the_server_keeps_it_as() {
    let dir = tempfile::tempdir().unwrap();
    let samples = two_voices();
    // Both sides of a call say the same here, so its two channels are heard as one voice.
    let flac = dir.path().join("a.flac");
    encode_stereo_flac(&samples, &samples, &flac).unwrap();
    hears_the_second_voice(&flac);
    let ogg = dir.path().join("a.ogg");
    encode_opus(&[&samples, &samples], None, &ogg).unwrap();
    hears_the_second_voice(&ogg);
}

#[test]
fn a_file_nobody_here_can_read_is_an_error_without_its_name() {
    let dir = tempfile::tempdir().unwrap();
    let file = dir.path().join("secret-name.proof");
    for bytes in [&b"ID3 something else"[..], b"fLaC but not really", b""] {
        std::fs::write(&file, bytes).unwrap();
        let error = of_old(&file, place(0, 1_000)).unwrap_err();
        assert!(!error.contains("secret-name"), "{error}");
    }
}

/// The app of a release ends with the first panic, and the recording with it: a file that broke off or was damaged is an
/// error or a piece, never more.
#[test]
fn a_broken_flac_never_ends_the_app() {
    let dir = tempfile::tempdir().unwrap();
    let (good, broken) = (dir.path().join("good.flac"), dir.path().join("broken.flac"));
    let samples = as_i16(&tone(ME, 0, 600));
    encode_stereo_flac(&samples, &samples, &good).unwrap();
    let bytes = std::fs::read(&good).unwrap();
    let read = |bytes: &[u8]| {
        std::fs::write(&broken, bytes).unwrap();
        of_old(&broken, place(100, 500))
    };
    assert_eq!(read(&bytes).unwrap().duration_ms(), 400);
    for part in 0..40 {
        // Broken off before the piece ends: nothing of it is played.
        assert!(read(&bytes[..bytes.len() * part / 80]).is_err(), "{part}");
    }
    // Every byte of the head, and many of the sound, once wrong in three ways.
    let mut seed = 1u32;
    let body = (0..600).map(|_| {
        seed = seed.wrapping_mul(1_103_515_245).wrapping_add(12_345);
        (seed >> 8) as usize % bytes.len()
    });
    for at in (0..64.min(bytes.len())).chain(body.collect::<Vec<_>>()) {
        for wrong in [0x00, 0xff, bytes[at] ^ 0x10] {
            let mut damaged = bytes.clone();
            damaged[at] = wrong;
            let _ = read(&damaged);
        }
    }
}

// ---- What waits, and whose turn it is ----------------------------------------------------------------------------

fn clip(ms: usize) -> Clip {
    Clip::new(tone(ME, 0, ms)).unwrap()
}

#[test]
fn a_piece_waits_for_its_owner_only() {
    let mut shelf = Shelf::default();
    let never = |_: &str, _: Instant| false;
    shelf.put("anna", "r_1", place(0, 100), clip(100));
    assert!(shelf.get("anna", "r_1", place(0, 100), never).is_some());
    assert!(shelf.get("anna", "r_1", place(0, 200), never).is_none());
    assert!(shelf.get("anna", "r_2", place(0, 100), never).is_none());
    assert!(shelf.get("ben", "r_1", place(0, 100), never).is_none());
    // Another account's piece makes the first one's go.
    shelf.put("ben", "r_9", place(0, 100), clip(100));
    assert!(shelf.get("anna", "r_1", place(0, 100), never).is_none());
}

#[test]
fn a_piece_of_a_deleted_recording_is_never_heard_again() {
    let mut shelf = Shelf::default();
    shelf.put("anna", "r_1", place(0, 100), clip(100));
    shelf.put("anna", "r_2", place(0, 100), clip(100));
    let deleted = |id: &str, _: Instant| id == "r_1";
    assert!(shelf.get("anna", "r_1", place(0, 100), deleted).is_none());
    assert!(shelf.get("anna", "r_2", place(0, 100), deleted).is_some());
    shelf.clear();
    assert!(
        shelf
            .get("anna", "r_2", place(0, 100), |_, _| false)
            .is_none()
    );
}

#[test]
fn the_oldest_piece_makes_room() {
    let mut shelf = Shelf::default();
    let id = |n: usize| format!("r_{n}");
    for n in 0..=Shelf::MOST {
        shelf.put("anna", &id(n), place(0, 100), clip(100));
        // The same once more takes no second place.
        shelf.put("anna", &id(n), place(0, 100), clip(100));
    }
    let there = |n: usize| {
        shelf
            .get("anna", &id(n), place(0, 100), |_, _| false)
            .is_some()
    };
    assert!(!there(0));
    assert!((1..=Shelf::MOST).all(there));
}

#[test]
fn what_was_stopped_while_it_was_fetched_never_starts() {
    let turns = Turns::default();
    let first = turns.next(|| {});
    turns.next(|| {});
    assert!(!turns.start(first, || panic!("it was stopped before it came")));
    let second = turns.next(|| {});
    let mut plays = false;
    assert!(turns.start(second, || plays = true));
    assert!(plays);
}

/// The end of one that is over never stops the next one.
#[test]
fn only_the_one_that_plays_is_ended() {
    let turns = Turns::default();
    let first = turns.next(|| {});
    let second = turns.next(|| {});
    turns.end(first, || panic!("the next one plays already"));
    let mut stops = 0;
    turns.end(second, || stops += 1);
    turns.end(second, || panic!("once is enough"));
    assert_eq!(stops, 1);
}

// ---- What the page is told ---------------------------------------------------------------------------------------

#[test]
fn the_page_learns_why_a_proof_is_only_read() {
    let said = |why: Why| serde_json::to_value(Cannot::from(why)).unwrap();
    assert_eq!(said(Why::Off), "off");
    for why in [Why::NoOutput, Why::Speakers, Why::NotCertain, Why::Changed] {
        assert_eq!(said(why), "headphones");
    }
    // Windows 10 takes all sound of the computer.
    for why in [Why::WholeSystem, Why::InRecording] {
        assert_eq!(said(why), "computer");
    }
    assert_eq!(said(Why::NoSound), "no_sound");
    assert_eq!(serde_json::to_value(Cannot::Later).unwrap(), "later");
}

#[test]
fn the_bars_show_how_loud_each_part_is() {
    let quiet: Vec<f32> = tone(ME, 0, 1_000).iter().map(|s| s * 0.25).collect();
    let bars = levels(&Clip::new([quiet, tone(ME, 0, 1_000)].concat()).unwrap());
    assert_eq!(bars.len(), 48);
    assert!(bars.iter().all(|bar| (0.0..=1.0).contains(bar)));
    assert!((bars[12] - 0.25).abs() < 0.03, "{}", bars[12]);
    assert!((bars[36] - 1.0).abs() < 0.03, "{}", bars[36]);
    assert!(
        levels(&Clip::new(vec![0.0; 1_600]).unwrap())
            .iter()
            .all(|bar| *bar == 0.0)
    );
    // Shorter than its bars: none is made up.
    assert_eq!(levels(&Clip::new(vec![0.5; 10]).unwrap()).len(), 10);
}
