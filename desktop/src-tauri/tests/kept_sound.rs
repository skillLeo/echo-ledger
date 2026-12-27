//! What a call's kept sound (`stt::kept`) and its checks (`crate::hearing`) are given by the real recorder: every moment
//! that is in the files, each at its own place there. Through a Resume pressed before the recorder has even read of the
//! Pause, for a side that sends nothing while it is quiet, and for a recorder that is behind when the captions begin.

use std::sync::Arc;
use std::sync::mpsc::{Sender, channel};
use std::time::{Duration, Instant};

use desktop_lib::audio::recorder::{Piece, Recorder};
use desktop_lib::audio::types::{AudioChunk, Channel};
use desktop_lib::audio::writer::read_mono_i16;
use desktop_lib::audio::{RecorderLink, pause_marker, recorder_loop, resume_marker};
use desktop_lib::stt::handover::Timeline;
use desktop_lib::stt::captions::CaptionEvent;
use desktop_lib::stt::heard::{Became, Ears};
use desktop_lib::stt::kept::{FOR_ROOM, Kept};
use desktop_lib::stt::seam::Treat;
use madad_record::Input;
use madad_record::record::Sound;
use tokio::sync::mpsc::{Receiver, UnboundedReceiver, unbounded_channel};

const SIDES: [Channel; 2] = [Channel::Mic, Channel::System];
/// A packet of 10 ms.
const PACKET: usize = 160;
const SAMPLES_PER_MS: usize = 16;
/// What is said while the call is paused. It must be nowhere.
const PAUSED: f32 = 0.9;

fn packet(channel: Channel, at_ms: u64, loud: f32) -> AudioChunk {
    // No two samples of a packet are the same, so sound that stands one sample off is seen.
    let samples = (0..PACKET).map(|n| loud - n as f32 / 10_000.0).collect();
    AudioChunk { channel, samples, ts_ns: Some(1_000_000_000 + at_ms * 1_000_000), discontinuity: false }
}

/// From `from_ms` to `to_ms` of the devices' clock; a side without a loudness sends nothing at all.
fn say(to: &Sender<AudioChunk>, from_ms: u64, to_ms: u64, loud: [Option<f32>; 2]) {
    for at_ms in (from_ms..to_ms).step_by(10) {
        for (side, loud) in SIDES.into_iter().zip(loud) {
            if let Some(loud) = loud {
                to.send(packet(side, at_ms, loud)).unwrap();
            }
        }
    }
}

/// All a run got of a side, once at least `least` samples are there (the kept sound goes through a task of its own).
async fn heard(run: &mut UnboundedReceiver<Vec<u8>>, least: usize) -> Vec<i16> {
    let (mut got, until) = (Vec::new(), Instant::now() + Duration::from_secs(20));
    while got.len() < least && Instant::now() < until {
        if let Ok(Some(chunk)) = tokio::time::timeout(Duration::from_secs(1), run.recv()).await {
            got.extend(chunk.as_chunks::<2>().0.iter().map(|b| i16::from_le_bytes(*b)));
        }
    }
    got
}

fn all_pieces(checks: &mut Receiver<Piece>) -> Vec<Piece> {
    std::iter::from_fn(|| checks.try_recv().ok()).collect()
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn a_resume_right_after_a_pause_loses_no_moment_of_the_kept_sound_or_the_checks() {
    let dir = tempfile::tempdir().unwrap();
    let recorder = Recorder::create(dir.path(), false).unwrap();
    let (to, chunks) = channel();
    let link = RecorderLink::default();
    let kept = Arc::new(Kept::new("call", 0));
    let mut runs = Vec::new();
    let mut checks = Vec::new();
    for side in SIDES {
        link.live.lock().unwrap()[side.index()] = Some(kept.sink(side, kept.feed(side, || true)));
        let (sink, pieces) = tokio::sync::mpsc::channel(10_000);
        link.checks.lock().unwrap()[side.index()] = Some(sink);
        checks.push(pieces);
        let (run, words) = unbounded_channel();
        let clock = Timeline::new(77_777, Instant::now());
        kept.hand(side, run);
        kept.timed_by(side, clock.clone());
        runs.push((clock, words));
    }
    // All of it is there before the recorder reads its first packet: as far behind as can be. The other side sends
    // nothing while it is quiet.
    say(&to, 0, 1_000, [Some(0.2), None]);
    say(&to, 1_000, 2_000, [Some(0.2), Some(0.4)]);
    to.send(pause_marker()).unwrap();
    say(&to, 2_000, 2_500, [Some(PAUSED), Some(PAUSED)]);
    to.send(resume_marker()).unwrap();
    say(&to, 9_000, 10_000, [Some(0.3), Some(0.5)]);
    to.send(pause_marker()).unwrap();
    to.send(resume_marker()).unwrap();
    say(&to, 20_000, 21_000, [Some(0.3), None]);
    say(&to, 21_000, 22_000, [Some(0.3), Some(0.5)]);
    drop(to);
    let output = std::thread::spawn(move || recorder_loop(recorder, chunks, &link).unwrap()).join().unwrap();

    let files = [&output.mic_wav, &output.system_wav].map(|wav| read_mono_i16(wav).unwrap());
    // 1 s + 1 s, then 1 s, then 2 s.
    assert_eq!(files.each_ref().map(Vec::len), [80_000; 2]);
    assert!(files.iter().flatten().all(|&sample| sample < 20_000), "nothing of the pause");
    for (side, file) in files.iter().enumerate() {
        let (clock, words) = &mut runs[side];
        let sound = heard(words, file.len()).await;
        assert_eq!(clock.get().0, 0, "from the first moment on");
        assert!(sound == *file, "side {side}: {} of {} samples", sound.len(), file.len());

        let mut end = 0;
        for piece in all_pieces(&mut checks[side]) {
            let from = piece.start as usize;
            assert_eq!(from, end + piece.silence as usize, "side {side}: a hole is said");
            assert!(file[end..from].iter().all(|&sample| sample == 0), "side {side}: and only silence is left out");
            assert!(piece.samples == file[from..from + piece.samples.len()], "side {side} at {from}");
            end = from + piece.samples.len();
        }
        assert_eq!(end, file.len(), "side {side}: to the end");
    }
}

/// Captions are asked for 0.5 s into the call; the recorder gets there when it has written 2 s of the microphone and
/// nothing of the other side. Before the first run has the sound, or after it: the words stand where they were said.
#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn the_words_stand_right_when_the_recorder_begins_later_than_it_was_asked() {
    for run_is_first in [true, false] {
        let dir = tempfile::tempdir().unwrap();
        let mut recorder = Recorder::create(dir.path(), false).unwrap();
        for at_ms in (0..2_000).step_by(10) {
            recorder.push(packet(Channel::Mic, at_ms, 0.2)).unwrap();
        }
        let kept = Arc::new(Kept::new("call", 500));
        for side in SIDES {
            let sink = kept.sink(side, kept.feed(side, || true));
            let clock = Timeline::new(77_777, Instant::now());
            let (run, mut words) = unbounded_channel();
            if run_is_first {
                kept.hand(side, run);
                kept.timed_by(side, clock.clone());
                recorder.attach_live(side, Some(sink));
            } else {
                recorder.attach_live(side, Some(sink));
                kept.hand(side, run);
                kept.timed_by(side, clock.clone());
            }
            // Something loud 1 s later, which both sides hear.
            let said_at_ms = if side == Channel::Mic { 3_000 } else { 3_500 };
            recorder.push(packet(side, said_at_ms, 0.5)).unwrap();
            let from_ms = clock.get().0;
            let sound = heard(&mut words, (said_at_ms - from_ms) as usize * SAMPLES_PER_MS + PACKET).await;
            let first = sound.iter().position(|&sample| sample > 10_000).expect("it is heard");
            let stands_at = from_ms + (first / SAMPLES_PER_MS) as u64;
            assert!(stands_at.abs_diff(said_at_ms) <= 1, "{side:?}, run first: {run_is_first}: at {stands_at} ms, from {from_ms} ms on");
        }
    }
}

/// Captions were live, their stream broke, and no engine has room for the next: what the capture still had since the last
/// finished line goes first, then what was said while they waited. Each moment once, and each at its place.
#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn sound_that_waits_for_an_engine_with_room_begins_where_the_last_line_ended() {
    let dir = tempfile::tempdir().unwrap();
    let mut recorder = Recorder::create(dir.path(), false).unwrap();
    let say = |recorder: &mut Recorder, from_ms: u64, to_ms: u64| {
        for at_ms in (from_ms..to_ms).step_by(10) {
            // Each second has its own loudness.
            recorder.push(packet(Channel::Mic, at_ms, 0.1 + (at_ms / 1_000) as f32 / 100.0)).unwrap();
        }
    };
    let (first, mut heard_first) = unbounded_channel();
    recorder.attach_live(Channel::Mic, Some(first.into()));
    say(&mut recorder, 0, 5_000);
    assert_eq!(heard(&mut heard_first, 5_000 * SAMPLES_PER_MS).await.len(), 5_000 * SAMPLES_PER_MS);

    // The last line ended at 3 s; the engine is full.
    let kept = Arc::new(Kept::new("call", 5_000).at_most(FOR_ROOM));
    recorder.attach_live(Channel::Mic, Some(kept.sink_since(Channel::Mic, kept.feed(Channel::Mic, || true), 3_000)));
    say(&mut recorder, 5_000, 9_000);
    let until = Instant::now() + Duration::from_secs(20);
    while kept.kept(Channel::Mic) < Duration::from_secs(6) && Instant::now() < until {
        tokio::time::sleep(Duration::from_millis(10)).await;
    }

    // Another one has room.
    let (next, mut words) = unbounded_channel();
    let clock = Timeline::new(77_777, Instant::now());
    assert_eq!(kept.hand(Channel::Mic, next), 3_000);
    kept.timed_by(Channel::Mic, clock.clone());
    say(&mut recorder, 9_000, 10_000);
    let sound = heard(&mut words, 7_000 * SAMPLES_PER_MS).await;
    assert_eq!(clock.get().0, 3_000);
    let output = recorder.finish().unwrap();
    let file = read_mono_i16(&output.mic_wav).unwrap();
    assert!(sound[..] == file[3_000 * SAMPLES_PER_MS..], "{} of {} samples", sound.len(), file.len() - 3_000 * SAMPLES_PER_MS);
}

/// The recording never notices the captions: the same call without any, with captions that wait longer for an engine than
/// their sound is kept, and with captions whose engine went away without a word. Byte for byte the same files.
#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn a_full_engine_changes_no_byte_of_the_recording() {
    #[derive(Clone, Copy, Debug, PartialEq)]
    enum Captions {
        None,
        WaitForRoom,
        Gone,
    }
    let record = |captions: Captions| {
        let dir = tempfile::tempdir().unwrap();
        let recorder = Recorder::create(dir.path(), false).unwrap();
        let (to, chunks) = channel();
        let link = RecorderLink::default();
        let kept = Arc::new(Kept::new("call", 0).at_most(FOR_ROOM));
        for side in SIDES {
            let sink = match captions {
                Captions::None => None,
                Captions::WaitForRoom => Some(kept.sink_since(side, kept.feed(side, || true), 0)),
                Captions::Gone => Some(unbounded_channel().0.into()),
            };
            link.live.lock().unwrap()[side.index()] = sink;
        }
        // Over a minute, with a pause in it and a side that is quiet for a while.
        say(&to, 0, 40_000, [Some(0.2), None]);
        to.send(pause_marker()).unwrap();
        to.send(resume_marker()).unwrap();
        say(&to, 50_000, 90_000, [Some(0.3), Some(0.5)]);
        drop(to);
        let output = std::thread::spawn(move || recorder_loop(recorder, chunks, &link).unwrap()).join().unwrap();
        [&output.mic_wav, &output.system_wav].map(|wav| std::fs::read(wav).unwrap())
    };
    let plain = record(Captions::None);
    assert!(plain.iter().all(|file| file.len() > 80_000 * SAMPLES_PER_MS), "both sides are there");
    for captions in [Captions::WaitForRoom, Captions::Gone] {
        assert!(record(captions) == plain, "{captions:?}");
    }
}

/// From the recorder to the finished line: good, too quiet and clipped sound, a piece the device never sent, a pause of the
/// recording in the middle of a word, and a side that is muted.
#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn a_line_says_how_the_recorder_heard_it() {
    let dir = tempfile::tempdir().unwrap();
    let recorder = Recorder::create(dir.path(), false).unwrap();
    let (to, chunks) = channel();
    let link = RecorderLink::default();
    let ears = Arc::new(Ears::default());
    let (mut told, recording) = (ears.listen(), ears.start("call", false));
    let kept = Arc::new(Kept::new("call", 0).measured_by(recording.sounds().clone()));
    let mut runs = Vec::new();
    for side in SIDES {
        // The other side is measured too while captions do not listen: a line may have begun before.
        link.live.lock().unwrap()[side.index()] = Some(kept.sink(side, kept.feed(side, move || side == Channel::Mic)));
        let (run, words) = unbounded_channel();
        kept.hand(side, run);
        runs.push(words);
    }
    say(&to, 0, 2_000, [Some(0.2), None]);
    say(&to, 2_000, 4_000, [Some(0.008), Some(0.2)]);
    say(&to, 4_000, 6_000, [Some(1.0), Some(0.2)]);
    // 300 ms of the microphone never come.
    say(&to, 6_000, 7_000, [Some(0.2), Some(0.2)]);
    say(&to, 7_000, 7_300, [None, Some(0.2)]);
    say(&to, 7_300, 9_000, [Some(0.2), Some(0.2)]);
    to.send(pause_marker()).unwrap();
    say(&to, 9_000, 12_000, [Some(PAUSED), Some(PAUSED)]);
    to.send(resume_marker()).unwrap();
    say(&to, 30_000, 31_000, [Some(0.2), Some(0.2)]);
    drop(to);
    std::thread::spawn(move || recorder_loop(recorder, chunks, &link).unwrap()).join().unwrap();
    for words in &mut runs {
        assert_eq!(heard(words, 160_000).await.len(), 160_000, "10 s");
    }

    let lines = [
        (Channel::Mic, 200, 1_900, Some(Sound::Normal)),
        (Channel::Mic, 2_100, 3_900, Some(Sound::Quiet)),
        (Channel::Mic, 4_100, 5_900, Some(Sound::Clipped)),
        (Channel::Mic, 6_200, 8_000, Some(Sound::Gaps)),
        (Channel::Mic, 8_200, 9_800, Some(Sound::Normal)), // the pause was at 9,000
        (Channel::Mic, 10_500, 11_500, None),
        (Channel::System, 200, 1_500, Some(Sound::Gaps)), // muted
        (Channel::System, 6_200, 8_000, Some(Sound::Normal)),
    ];
    for (n, (side, start_ms, end_ms, sound)) in lines.into_iter().enumerate() {
        let ear = recording.ear(side, n as u64);
        let line = CaptionEvent::Final { speaker: side.speaker().into(), channel: side.index() as u8 + 1, text: "We can pay".into(), start_ms, end_ms };
        let part = ear.part(Some(&line), end_ms).unwrap();
        ear.became(part, &Treat::Whole, &Became::default(), false, Instant::now());
        let Some(Input::End(end)) = std::iter::from_fn(|| told.try_recv().ok()).map(|told| told.input).find(|input| matches!(input, Input::End(_))) else { panic!("no line") };
        assert_eq!((end.start_ms, end.end_ms, end.sound), (start_ms, end_ms, sound), "{side:?}");
    }
}
