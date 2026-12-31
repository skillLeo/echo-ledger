//! Recording lifecycle (A2, A3.3, A3.4, A5.4, v1.5 1.2): pause without gaps, Keep / Discard decisions that survive a
//! restart, "After a call" and its chip, the tray state and the streaming usage read from AssemblyAI.

use std::path::Path;
use std::time::{Duration, Instant};

use chrono::{TimeZone, Utc};
use desktop_lib::audio::clock::RecordingClock;
use desktop_lib::audio::recorder::Recorder;
use desktop_lib::audio::recorder::RecordingOutput;
use desktop_lib::audio::sleep::{Reading, SleepClock};
use desktop_lib::audio::types::{AudioChunk, Channel, TARGET_RATE};
use desktop_lib::audio::writer::read_mono_i16;
use desktop_lib::audio::{FinishedRecording, RecordingInfo, RecordingMode};
use desktop_lib::net::models::{MarkerDto, PauseDto, SegmentDto};
use desktop_lib::net::uploader::{DiscardQueue, UploadQueue};
use desktop_lib::pending::{self, DecisionFiles, DecisionInput, PendingDecision};
use desktop_lib::settings::AfterCall;
use desktop_lib::skipped::{self, SkipReason, SkippedCall, SkippedFiles};
use desktop_lib::stt::protocol::assemblyai_session_seconds;
use desktop_lib::tray::{TrayState, tray_state};

// ---- clock -------------------------------------------------------------------------------------------------------

/// The system's clocks after `seconds` awake, no sleep ever.
fn awake(seconds: u64) -> Reading {
    Reading { awake_ns: seconds * 1_000_000_000, asleep_ns: 0 }
}

#[test]
fn the_clock_leaves_out_paused_time() {
    let mut clock = RecordingClock::new(awake(0));
    clock.pause(awake(5));
    clock.resume(awake(15));
    assert_eq!(clock.elapsed_ms(awake(20)), 10_000);
}

#[test]
fn pausing_twice_or_resuming_twice_changes_nothing() {
    let mut clock = RecordingClock::new(awake(0));
    clock.pause(awake(2));
    clock.pause(awake(4));
    assert!(clock.is_paused());
    assert_eq!(clock.elapsed_ms(awake(9)), 2_000, "time stands still while paused");
    assert_eq!(clock.paused_ms(awake(10)), 8_000);
    clock.resume(awake(10));
    clock.resume(awake(11));
    assert_eq!((clock.elapsed_ms(awake(12)), clock.paused_ms(awake(12))), (4_000, 0));
}

// ---- recorder pause ----------------------------------------------------------------------------------------------

fn tone(channel: Channel, start_s: f64, seconds: f64) -> Vec<AudioChunk> {
    let per_chunk = TARGET_RATE as usize / 10; // 100 ms
    let chunks = (seconds * 10.0).round() as usize;
    (0..chunks)
        .map(|i| {
            let ts = start_s + i as f64 * 0.1;
            let samples = (0..per_chunk)
                .map(|n| ((n as f32) * 0.05).sin() * 0.3)
                .collect();
            AudioChunk {
                channel,
                samples,
                ts_ns: Some((ts * 1e9) as u64),
                discontinuity: false,
            }
        })
        .collect()
}

#[test]
fn a_ten_second_pause_leaves_no_gap_and_keeps_both_channels_equal() {
    let dir = tempfile::tempdir().unwrap();
    let mut recorder = Recorder::create(dir.path(), false).unwrap();
    for (mic, system) in
        tone(Channel::Mic, 1.0, 2.0)
            .into_iter()
            .zip(tone(Channel::System, 1.0, 2.0))
    {
        recorder.push(mic).unwrap();
        recorder.push(system).unwrap();
    }
    recorder.mark_resume().unwrap();
    // Resumed 10 s later on the capture clock.
    for (mic, system) in
        tone(Channel::Mic, 13.0, 2.0)
            .into_iter()
            .zip(tone(Channel::System, 13.0, 2.0))
    {
        recorder.push(mic).unwrap();
        recorder.push(system).unwrap();
    }
    let output = recorder.finish().unwrap();

    let mic = read_mono_i16(&output.mic_wav).unwrap();
    let system = read_mono_i16(&output.system_wav).unwrap();
    assert_eq!(
        mic.len(),
        system.len(),
        "channels stay sample-aligned across the pause"
    );
    assert!(
        (output.duration_ms as i64 - 4_000).abs() < 250,
        "only recorded time counts, got {} ms",
        output.duration_ms
    );
}

// ---- sleep and silence ---------------------------------------------------------------------------------------------

/// The two system clocks, moved by hand: time awake and time asleep.
#[derive(Clone, Default)]
struct HandClock(std::sync::Arc<std::sync::Mutex<Reading>>);

impl SleepClock for HandClock {
    fn read(&self) -> Reading {
        *self.0.lock().unwrap()
    }
}

impl HandClock {
    fn sleep(&self, seconds: f64) {
        self.0.lock().unwrap().asleep_ns += (seconds * 1e9) as u64;
    }
    fn asleep_s(&self) -> f64 {
        self.0.lock().unwrap().asleep_ns as f64 / 1e9
    }
    fn set_awake(&self, seconds: f64) {
        self.0.lock().unwrap().awake_ns = (seconds * 1e9) as u64;
    }
}

/// Which device clock the packets are stamped with.
#[derive(Clone, Copy, PartialEq)]
enum DeviceClock {
    /// Runs on through sleep (what made DC-01).
    RunsInSleep,
    /// Stops in sleep, like the awake clock (a Mac's host time).
    StopsInSleep,
    /// Stops in sleep on a system whose devices are taken to run on in it. No such device is known.
    StopsUnexpected,
}

/// A recorder on a hand-moved clock, fed 100 ms packets in time order: `sides(t)` says which channels speak at device
/// time `t`. Each packet reaches the recorder as it ends.
struct Feed {
    recorder: Recorder,
    clock: HandClock,
    device: DeviceClock,
    /// How late packets reach the recorder (a busy recorder thread works through a backlog).
    lag: f64,
    _dir: tempfile::TempDir,
}

impl Feed {
    fn new(device: DeviceClock) -> Self {
        let dir = tempfile::tempdir().unwrap();
        let clock = HandClock::default();
        let recorder = Recorder::create(dir.path(), false).unwrap().with_sleep_clock(Box::new(clock.clone()));
        let recorder = recorder.with_device_clock(device != DeviceClock::StopsInSleep);
        Self { recorder, clock, device, lag: 0.0, _dir: dir }
    }

    fn run(&mut self, from: f64, to: f64, sides: impl Fn(f64) -> Vec<Channel>) {
        let ticks = ((to - from) * 10.0).round() as usize;
        for i in 0..ticks {
            let t = from + i as f64 * 0.1;
            let asleep = if self.device == DeviceClock::RunsInSleep { self.clock.asleep_s() } else { 0.0 };
            self.clock.set_awake(t + 0.1 + self.lag - asleep);
            for channel in sides(t) {
                self.recorder.push(tone(channel, t, 0.1).remove(0)).unwrap();
            }
        }
    }

    fn finish(self) -> (RecordingOutput, Vec<i16>, Vec<i16>) {
        let output = self.recorder.finish().unwrap();
        let mic = read_mono_i16(&output.mic_wav).unwrap();
        let system = read_mono_i16(&output.system_wav).unwrap();
        assert_eq!(mic.len(), system.len(), "both sides stay aligned");
        (output, mic, system)
    }
}

fn near(got_ms: u64, want_ms: i64, why: &str) {
    assert!((got_ms as i64 - want_ms).abs() < 300, "{why}: want {want_ms} ms, got {got_ms} ms");
}

/// Whether a channel has sound in the 100 ms starting `at_s` seconds into the file.
fn sounds_at(samples: &[i16], at_s: f64) -> bool {
    let from = (at_s * TARGET_RATE as f64) as usize;
    samples[from..from + TARGET_RATE as usize / 10].iter().any(|&s| s.unsigned_abs() > 100)
}

#[test]
fn the_other_side_quiet_for_90_s_while_the_microphone_flows_keeps_the_90_s() {
    let mut feed = Feed::new(DeviceClock::RunsInSleep);
    feed.run(1.0, 101.0, |t| if !(4.0..95.0).contains(&t) { vec![Channel::Mic, Channel::System] } else { vec![Channel::Mic] });
    let (output, _, system) = feed.finish();
    near(output.duration_ms, 100_000, "the whole call");
    assert!(!sounds_at(&system, 50.0), "the other person's silence is silence");
    assert!(sounds_at(&system, 96.0), "and they speak again where they did");
}

#[test]
fn a_system_only_recording_quiet_for_90_s_with_no_sleep_keeps_it() {
    // The microphone denied: only this computer's side, which sends nothing on Windows' loopback while it is quiet.
    let mut feed = Feed::new(DeviceClock::RunsInSleep);
    feed.run(1.0, 97.0, |t| if !(4.0..94.0).contains(&t) { vec![Channel::System] } else { vec![] });
    let (output, _, system) = feed.finish();
    near(output.duration_ms, 96_000, "a long silence is not a sleep");
    assert!(sounds_at(&system, 93.5));
}

#[test]
fn a_late_recorder_before_a_quiet_spell_drops_nothing_without_a_sleep() {
    // The packets before the quiet reached the recorder 5 s late: measured by arrival, the quiet looks 5 s shorter
    // than its gap. Without a sleep on the clocks, nothing goes.
    let mut feed = Feed::new(DeviceClock::RunsInSleep);
    feed.lag = 5.0;
    feed.run(1.0, 4.0, |_| vec![Channel::System]);
    feed.lag = 0.0;
    feed.run(4.0, 97.0, |t| if t >= 94.0 { vec![Channel::System] } else { vec![] });
    let (output, _, _) = feed.finish();
    near(output.duration_ms, 96_000, "missing packets alone are never a sleep");
}

#[test]
fn a_computer_that_slept_mid_recording_adds_no_hours_of_silence() {
    let mut feed = Feed::new(DeviceClock::RunsInSleep);
    let both = |_: f64| vec![Channel::Mic, Channel::System];
    feed.run(1.0, 4.0, both);
    feed.clock.sleep(7_200.0); // the device clock ran on through two hours of sleep
    feed.run(4.0 + 7_200.0, 7.0 + 7_200.0, both);
    // A short gap (a device that went quiet for 2 s) is still kept as silence.
    feed.run(9.0 + 7_200.0, 10.0 + 7_200.0, both);
    let (output, mic, _) = feed.finish();
    near(output.duration_ms, 9_000, "recorded time and the short gap only");
    assert!(sounds_at(&mic, 3.5) && !sounds_at(&mic, 6.5) && sounds_at(&mic, 8.5));
}

#[test]
fn a_quiet_side_then_a_sleep_keeps_the_quiet_and_drops_the_sleep() {
    let mut feed = Feed::new(DeviceClock::RunsInSleep);
    feed.run(1.0, 94.0, |t| if t < 4.0 { vec![Channel::System] } else { vec![] }); // 90 s of quiet, awake
    feed.clock.sleep(3_600.0);
    feed.run(94.0 + 3_600.0, 97.0 + 3_600.0, |_| vec![Channel::System]);
    let (output, _, system) = feed.finish();
    near(output.duration_ms, 96_000, "the quiet stays, the hour asleep goes");
    assert!(!sounds_at(&system, 50.0) && sounds_at(&system, 93.5));
}

#[test]
fn a_quiet_side_then_a_sleep_on_a_clock_that_stops_in_sleep_keeps_the_quiet() {
    // The packets' gap is the quiet only: the time asleep must not be taken out of it.
    let mut feed = Feed::new(DeviceClock::StopsInSleep);
    feed.run(1.0, 94.0, |t| if t < 4.0 { vec![Channel::System] } else { vec![] });
    feed.clock.sleep(3_600.0);
    feed.run(94.0, 97.0, |_| vec![Channel::System]);
    let (output, _, system) = feed.finish();
    near(output.duration_ms, 96_000, "the quiet stays");
    assert!(sounds_at(&system, 93.5));
}

#[test]
fn a_device_clock_that_stops_in_sleep_loses_nothing() {
    let mut feed = Feed::new(DeviceClock::StopsInSleep);
    let both = |_: f64| vec![Channel::Mic, Channel::System];
    feed.run(1.0, 4.0, both);
    feed.clock.sleep(3_600.0); // the packets show no gap: nothing to drop, and no audio skipped
    feed.run(4.0, 7.0, both);
    let (output, mic, system) = feed.finish();
    near(output.duration_ms, 6_000, "all of it");
    assert!((0..59).all(|i| sounds_at(&mic, i as f64 * 0.1) && sounds_at(&system, i as f64 * 0.1)), "no hole anywhere");
}

/// `behind` packets of 100 ms of each side were still on their way when the computer fell asleep: they come after it.
fn slept_with_packets_on_their_way(behind: usize, asleep: f64) -> (f64, usize) {
    let mut feed = Feed::new(DeviceClock::RunsInSleep);
    let both = |_: f64| vec![Channel::Mic, Channel::System];
    let falls = 8.0 - behind as f64 * 0.1;
    feed.run(1.0, falls, both);
    feed.clock.set_awake(8.0);
    feed.clock.sleep(asleep);
    for i in 0..behind {
        for channel in [Channel::Mic, Channel::System] {
            feed.recorder.push(tone(channel, falls + i as f64 * 0.1, 0.1).remove(0)).unwrap();
        }
    }
    feed.run(8.0 + asleep, 11.0 + asleep, both);
    let (output, mic, system) = feed.finish();
    let heard = |side: &[i16]| side.chunks(TARGET_RATE as usize / 10).filter(|piece| piece.iter().any(|&s| s.unsigned_abs() > 100)).count();
    (output.duration_ms as f64 / 1000.0, heard(&mic).min(heard(&system)))
}

#[test]
fn packets_from_before_a_sleep_that_come_after_it_do_not_bring_the_sleep_into_the_file() {
    for behind in [0, 1, 2, 20] {
        let (long, heard) = slept_with_packets_on_their_way(behind, 60.0);
        assert!((long - 10.0).abs() < 0.3 && heard >= 99, "{behind} packets: {long} s, {heard}");
    }
}

// ---- a sleep with sound on its way ---------------------------------------------------------------------------------

/// How late the packets of a side reach the recorder.
#[derive(Clone, Copy, Debug)]
enum Late {
    /// Always by this many milliseconds.
    Always(i64),
    /// In time. But the recorder stood still for this many milliseconds before each sleep, and what was captured then
    /// comes in one go right after it.
    Stood(i64),
    /// By this many milliseconds until the first sleep, in time from then on.
    Until(i64),
    /// In time until the first sleep, by this many milliseconds from then on.
    After(i64),
}

/// One side of a call: when it has sound (milliseconds awake, from and to) and how late it comes.
struct Side {
    channel: Channel,
    sounds: Vec<(i64, i64)>,
    late: Late,
    /// Its packets have a time of the device's clock.
    timed: bool,
}

fn side(channel: Channel, sounds: &[(i64, i64)], late: Late) -> Side {
    Side { channel, sounds: sounds.to_vec(), late, timed: true }
}

/// What became of the sound of a call.
#[derive(Debug)]
struct Kept {
    /// Samples of each side ([microphone, this computer]) that are not in its file.
    lost: [i64; 2],
    /// How far from its moment a side's sound stands in its file, in milliseconds: the earliest and the latest.
    off_ms: [(i64, i64); 2],
    long_ms: i64,
}

impl Kept {
    /// Nothing was cut away, every sound stands at its moment, and the file is as long as the call was awake and not paused.
    fn whole(&self, long_ms: i64, why: &str) {
        assert_eq!(self.lost, [0, 0], "{why}: sound was cut away, {self:?}");
        assert!(self.off_ms.iter().all(|&(early, late)| early >= -20 && late <= 20), "{why}: sound at the wrong place, {self:?}");
        assert!((self.long_ms - long_ms).abs() <= 120, "{why}: {long_ms} ms were recorded, {self:?}");
    }
}

const PACKET_MS: i64 = 100;

/// When something reaches the recorder, when it was captured, and which packet of which side it is. No side: a pause begins.
type Comes = (i64, i64, Option<(usize, usize)>);

/// A call on a hand-moved clock. Every side's 100 ms packets are captured at their moment (on the clock that stands still
/// in a sleep), stamped by the device's clock and handed to the recorder as late as the side is, in that order. `sleeps`
/// are (at which moment, how long). `pauses` are (from, to) with no sound in between: the pause is pressed 50 ms after the
/// last sound, and as in the app nothing may reach the recorder from then until it goes on. Each packet has a level of its
/// own, so the files show where every one of them went. `encoded` ends the recording as the app does; without it only the
/// two files of the sides are read.
fn kept(device: DeviceClock, sleeps: &[(i64, i64)], pauses: &[(i64, i64)], sides: &[Side], encoded: bool) -> Kept {
    let asleep_at = |at: i64, with: bool| sleeps.iter().filter(|(when, _)| *when < at || with && *when == at).map(|(_, long)| long).sum::<i64>();
    let paused_at = |at: i64| pauses.iter().filter(|(_, to)| *to <= at).map(|(from, to)| to - from).sum::<i64>();
    let mut events: Vec<Comes> = pauses.iter().map(|&(from, _)| (from + 50, i64::MIN, None)).collect();
    let mut captured: [Vec<i64>; 2] = [Vec::new(), Vec::new()];
    let mut timed = [true; 2];
    for side in sides {
        let index = if side.channel == Channel::Mic { 0 } else { 1 };
        timed[index] = side.timed;
        let mut last = i64::MIN;
        for &(from, to) in &side.sounds {
            for at in (from..to).step_by(PACKET_MS as usize) {
                let end = at + PACKET_MS;
                let reaches = match side.late {
                    Late::Always(late) => end + late,
                    Late::Stood(stood) => sleeps.iter().find(|(when, _)| end > when - stood && end <= *when).map_or(end, |(when, _)| when + 1),
                    Late::Until(late) => end + if sleeps.first().is_some_and(|(when, _)| at < *when) { late } else { 0 },
                    Late::After(late) => end + if sleeps.first().is_some_and(|(when, _)| at >= *when) { late } else { 0 },
                };
                last = last.max(reaches); // a side's packets keep their order
                events.push((last, at, Some((index, captured[index].len()))));
                captured[index].push(at);
            }
        }
    }
    events.sort();
    let start = events.iter().find_map(|&(_, at, what)| what.map(|_| at)).unwrap();

    let mut feed = Feed::new(device);
    let per_ms = TARGET_RATE as i64 / 1000;
    let mut asleep = 0;
    for &(reaches, at, what) in &events {
        let now = asleep_at(reaches, false);
        feed.clock.sleep((now - asleep) as f64 / 1000.0);
        asleep = now;
        feed.clock.set_awake(reaches as f64 / 1000.0);
        let Some((index, number)) = what else {
            feed.recorder.mark_resume().unwrap();
            continue;
        };
        assert!(!pauses.iter().any(|&(from, to)| reaches >= from + 50 && reaches < to), "the app records nothing in a pause");
        let stamp = at + if device == DeviceClock::RunsInSleep { asleep_at(at, true) } else { 0 };
        feed.recorder
            .push(AudioChunk {
                channel: if index == 0 { Channel::Mic } else { Channel::System },
                samples: vec![0.02 + (number % 97) as f32 * 0.004; (PACKET_MS * per_ms) as usize],
                ts_ns: timed[index].then_some(stamp as u64 * 1_000_000),
                discontinuity: false,
            })
            .unwrap();
    }

    let (long_ms, files) = if encoded {
        let (output, mic, system) = feed.finish();
        (output.duration_ms as i64, [mic, system])
    } else {
        let (mic, system) = feed.recorder.frames();
        let dir = feed._dir.path().to_path_buf();
        drop(feed.recorder); // the files are closed
        (mic.max(system) as i64 / per_ms, [read_mono_i16(&dir.join("mic.wav")).unwrap(), read_mono_i16(&dir.join("system.wav")).unwrap()])
    };
    let mut kept = Kept { lost: [0; 2], off_ms: [(0, 0); 2], long_ms };
    for (index, file) in files.iter().enumerate() {
        // Each stretch of one level: (which level, where it ends, how long it is).
        let mut stretches = Vec::new();
        let mut from = 0;
        while from < file.len() {
            let to = from + file[from..].iter().take_while(|&&sample| sample == file[from]).count();
            if file[from] != 0 {
                let level = ((file[from] as f32 / i16::MAX as f32 - 0.02) / 0.004).round() as usize;
                stretches.push((level, to as i64, (to - from) as i64));
            }
            from = to;
        }
        let (mut next, mut heard, mut early, mut late) = (0, 0, i64::MAX, i64::MIN);
        for (number, &at) in captured[index].iter().enumerate() {
            if let Some(&(level, ends, long)) = stretches.get(next)
                && level == number % 97
            {
                let off = ends / per_ms - (at + PACKET_MS - start - paused_at(at));
                (next, heard, early, late) = (next + 1, heard + long, early.min(off), late.max(off));
            }
        }
        kept.lost[index] = captured[index].len() as i64 * PACKET_MS * per_ms - heard;
        kept.off_ms[index] = if early > late { (0, 0) } else { (early, late) };
    }
    kept
}

/// Both sides speak from second 2 to a sleep at second 8, and again for 3 s from `gap_ms` after it.
fn over_a_sleep(device: DeviceClock, asleep_ms: i64, gap_ms: i64, late: [Late; 2], encoded: bool) -> Kept {
    let sounds = [(2_000, 8_000), (8_000 + gap_ms, 11_000 + gap_ms)];
    kept(device, &[(8_000, asleep_ms)], &[], &[side(Channel::Mic, &sounds, late[0]), side(Channel::System, &sounds, late[1])], encoded)
}

const IN_TIME: Late = Late::Always(0);

#[test]
fn a_call_without_a_sleep_stands_in_the_file_as_it_was_said() {
    // The measure itself: a late side and a gap, then a pause, and nothing asleep.
    let sounds = [(1_000, 4_000), (5_500, 7_000), (9_000, 10_000)];
    let sides = [side(Channel::Mic, &sounds, IN_TIME), side(Channel::System, &sounds, Late::Always(650))];
    kept(DeviceClock::RunsInSleep, &[], &[], &sides, true).whole(9_000, "a late side");
    let sides = [side(Channel::Mic, &sounds, Late::Always(30)), side(Channel::System, &sounds, IN_TIME)];
    kept(DeviceClock::StopsInSleep, &[], &[(7_000, 9_000)], &sides, true).whole(7_000, "a pause");
}

#[test]
fn one_microphone_packet_on_its_way_over_a_sleep_brings_no_sleep_into_the_file() {
    // MX-41, first case: 50 ms on its way, 60 s asleep, 16 s of call. The file was 75.95 s long.
    let sounds = [(1_000, 17_000)];
    let sides = [side(Channel::Mic, &sounds, Late::Always(50)), side(Channel::System, &sounds, IN_TIME)];
    kept(DeviceClock::RunsInSleep, &[(8_000, 60_000)], &[], &sides, true).whole(16_000, "one packet on its way");
}

#[test]
fn the_other_side_late_over_a_sleep_keeps_its_last_word_from_before_it() {
    // MX-41, second case: only the other side is 0.6 s late. The microphone shows the sleep first, and the other side's
    // word from just before it comes behind that. 380 of its 480 ms were not in the file.
    let word = [(2_000, 7_300), (7_500, 8_000), (8_000, 11_000)];
    let sides = [side(Channel::Mic, &[(2_000, 11_000)], IN_TIME), side(Channel::System, &word, Late::Always(600))];
    kept(DeviceClock::RunsInSleep, &[(8_000, 60_000)], &[], &sides, true).whole(9_000, "a word behind the sleep");
    // The word comes after a silence that is as long as the sleep or longer: it is still from before the sleep.
    for (asleep_ms, silent_from) in [(3_000, 5_500), (3_000, 4_000), (1_200, 6_900), (60_000, 2_500)] {
        let word = [(2_000, silent_from), (7_500, 8_000), (8_000, 11_000)];
        let sides = [side(Channel::Mic, &[(2_000, 11_000)], IN_TIME), side(Channel::System, &word, Late::Always(600))];
        kept(DeviceClock::RunsInSleep, &[(8_000, asleep_ms)], &[], &sides, false).whole(9_000, &format!("silent from {silent_from}, {asleep_ms} ms asleep"));
    }
    // The same when the other side spoke all the time, and when the late side is the microphone.
    for late in [[IN_TIME, Late::Always(650)], [Late::Always(650), IN_TIME], [Late::Always(1_550), IN_TIME]] {
        over_a_sleep(DeviceClock::RunsInSleep, 60_000, 0, late, true).whole(9_000, &format!("{late:?}"));
    }
}

#[test]
fn sound_on_its_way_over_a_sleep_is_kept_whole_and_at_its_place() {
    // 0, 1, 5 and 50 packets on their way, on one side and on both, over a short and a long sleep.
    for asleep_ms in [1_200, 3_000, 60_000] {
        for stood in [0, 100, 500, 5_000] {
            for late in [[Late::Stood(stood), IN_TIME], [IN_TIME, Late::Stood(stood)], [Late::Stood(stood); 2]] {
                over_a_sleep(DeviceClock::RunsInSleep, asleep_ms, 0, late, false).whole(9_000, &format!("{asleep_ms} ms asleep, {late:?}"));
            }
        }
    }
    // Late for good: one side, and both by less than the recorder waits for sound on its way.
    for late in [[Late::Always(2_500), IN_TIME], [IN_TIME, Late::Always(2_500)], [Late::Always(50), Late::Always(1_550)], [Late::Always(2_050); 2]] {
        over_a_sleep(DeviceClock::RunsInSleep, 60_000, 0, late, false).whole(9_000, &format!("{late:?}"));
    }
}

#[test]
fn a_real_gap_right_after_a_sleep_stays_in_the_file_as_silence() {
    for device in [DeviceClock::RunsInSleep, DeviceClock::StopsInSleep] {
        for gap_ms in [1_000, 2_000, 3_000, 5_000] {
            for late in [[IN_TIME; 2], [Late::Stood(100); 2], [IN_TIME, Late::Stood(500)], [Late::Stood(5_000); 2], [IN_TIME, Late::Always(650)]] {
                over_a_sleep(device, 60_000, gap_ms, late, false).whole(9_000 + gap_ms, &format!("a gap of {gap_ms} ms, {late:?}"));
            }
        }
    }
}

#[test]
fn a_device_clock_that_stands_still_in_a_sleep_keeps_a_gap_behind_late_sound() {
    // A Mac: no packet ever shows a sleep. A recorder that was late before the sleep and is in time after it must not
    // take its being late for the sleep, neither with a gap on both sides nor with one on the other side alone.
    for asleep_ms in [2_000, 60_000] {
        for gap_ms in [2_000, 5_000] {
            for late in [[Late::Until(1_500); 2], [IN_TIME, Late::Until(1_500)], [Late::Until(1_500), IN_TIME]] {
                let why = format!("{asleep_ms} ms asleep, a gap of {gap_ms} ms, {late:?}");
                over_a_sleep(DeviceClock::StopsInSleep, asleep_ms, gap_ms, late, false).whole(9_000 + gap_ms, &why);
            }
            // Only the other side has the gap, the microphone goes on at once.
            let sides = [
                side(Channel::Mic, &[(2_000, 11_000 + gap_ms)], IN_TIME),
                side(Channel::System, &[(2_000, 8_000), (8_000 + gap_ms, 11_000 + gap_ms)], Late::Until(1_500)),
            ];
            kept(DeviceClock::StopsInSleep, &[(8_000, asleep_ms)], &[], &sides, false).whole(9_000 + gap_ms, "the microphone goes on");
        }
    }
}

#[test]
fn two_sleeps_in_one_minute_both_stay_out_of_the_file() {
    let sounds = [(2_000, 26_000)];
    for late in [[IN_TIME; 2], [Late::Stood(200); 2], [IN_TIME, Late::Always(650)], [Late::Always(50), Late::Stood(500)]] {
        let sides = [side(Channel::Mic, &sounds, late[0]), side(Channel::System, &sounds, late[1])];
        kept(DeviceClock::RunsInSleep, &[(8_000, 20_000), (14_000, 15_000)], &[], &sides, false).whole(24_000, &format!("{late:?}"));
        // The second one right behind the first, before all sound of before the first is through.
        let sides = [side(Channel::Mic, &sounds, late[0]), side(Channel::System, &sounds, late[1])];
        kept(DeviceClock::RunsInSleep, &[(8_000, 20_000), (8_300, 15_000)], &[], &sides, false).whole(24_000, &format!("close, {late:?}"));
        let sides = [side(Channel::Mic, &sounds, late[0]), side(Channel::System, &sounds, late[1])];
        kept(DeviceClock::RunsInSleep, &[(8_000, 3_000), (8_300, 40_000)], &[], &sides, false).whole(24_000, &format!("a short one first, {late:?}"));
    }
}

#[test]
fn a_pause_in_sound_that_is_on_its_way_is_not_taken_for_the_sleep() {
    // The recorder stood still for the last 1.6 s before the sleep, and the other side paused for a second inside that
    // sound. All of it comes in one go behind the sleep: the pause shows a gap too, and it is not the sleep.
    let paused = [(2_000, 6_500), (7_500, 8_000), (8_000, 11_000)];
    for asleep_ms in [3_000, 60_000] {
        for late in [[Late::Stood(1_600); 2], [IN_TIME, Late::Stood(1_600)]] {
            let sides = [side(Channel::Mic, &[(2_000, 11_000)], late[0]), side(Channel::System, &paused, late[1])];
            kept(DeviceClock::RunsInSleep, &[(8_000, asleep_ms)], &[], &sides, false).whole(9_000, &format!("{asleep_ms} ms asleep, {late:?}"));
        }
    }
}

#[test]
fn sound_of_half_a_second_awake_between_two_sleeps_brings_neither_of_them_into_the_file() {
    // What was said between the sleeps reaches the recorder only behind the second one. It shows the first sleep, and the
    // second one is still to come. The file may be too long by the half second that sound waited, and by no more.
    for (first, second) in [(20_000, 15_000), (60_000, 60_000), (3_000, 120_000)] {
        for late in [[Late::Stood(500); 2], [IN_TIME, Late::Stood(500)], [Late::Always(450); 2]] {
            let sides = [side(Channel::Mic, &[(2_000, 14_000)], late[0]), side(Channel::System, &[(2_000, 14_000)], late[1])];
            let got = kept(DeviceClock::RunsInSleep, &[(8_000, first), (8_500, second)], &[], &sides, false);
            let at_its_place = got.off_ms.iter().all(|&(early, late)| early >= -20 && late <= 520);
            assert!(got.lost == [0, 0] && at_its_place && (11_880..=12_520).contains(&got.long_ms), "{first} and {second} ms asleep, {late:?}: {got:?}");
        }
    }
}

#[test]
fn a_side_whose_packets_have_no_time_holds_no_sleep_back() {
    // The other side's packets have no time, so they stand one behind the other and say nothing of when they were captured.
    // The microphone, 650 ms late, shows the sleep after the other side has gone on behind it.
    for late in [[Late::Always(650), IN_TIME], [IN_TIME; 2], [Late::Stood(500), IN_TIME]] {
        let sounds = [(2_000, 11_000)];
        let far = Side { timed: false, ..side(Channel::System, &sounds, late[1]) };
        let got = kept(DeviceClock::RunsInSleep, &[(8_000, 60_000)], &[], &[side(Channel::Mic, &sounds, late[0]), far], false);
        got.whole(9_000, &format!("{late:?}"));
    }
}

#[test]
fn a_short_sleep_behind_a_first_packet_that_comes_late_does_not_part_the_two_sides() {
    // The microphone's first packet behind the sleep comes later than its packets did before, so less than a second of
    // the sleep can be told from that delay, and the other side is silent when the computer wakes. Such a sleep may stay
    // in the file as silence, as it always did, but then in both sides: they stand together.
    for (asleep_ms, later) in [(3_000, 2_100), (3_000, 1_100), (1_500, 600), (1_200, 300)] {
        for back in [2_500, 4_000] {
            let far = [(2_000, 7_000), (8_000 + back, 14_000)];
            let sides = [side(Channel::Mic, &[(2_000, 14_000)], Late::After(later)), side(Channel::System, &far, IN_TIME)];
            let got = kept(DeviceClock::RunsInSleep, &[(8_000, asleep_ms)], &[], &sides, false);
            let apart = (got.off_ms[0].1 - got.off_ms[1].1).abs();
            let at_its_place = got.off_ms.iter().all(|&(early, late)| early >= -20 && late <= asleep_ms + 20);
            assert!(got.lost == [0, 0] && apart <= 20 && at_its_place, "{asleep_ms} ms asleep, {later} ms later, back after {back} ms: {got:?}");
        }
    }
}

#[test]
fn a_sleep_in_a_silence_takes_only_the_sleep_out() {
    // Nobody speaks from second 6 to second 10, and the computer sleeps at second 8.
    let sounds = [(2_000, 6_000), (10_000, 13_000)];
    for device in [DeviceClock::RunsInSleep, DeviceClock::StopsInSleep] {
        for late in [[IN_TIME; 2], [IN_TIME, Late::Always(650)], [Late::Always(1_550); 2]] {
            let sides = [side(Channel::Mic, &sounds, late[0]), side(Channel::System, &sounds, late[1])];
            kept(device, &[(8_000, 60_000)], &[], &sides, false).whole(11_000, &format!("{late:?}"));
        }
        // Only the other side is silent, the microphone goes on.
        let sides = [side(Channel::Mic, &[(2_000, 13_000)], Late::Stood(100)), side(Channel::System, &sounds, IN_TIME)];
        kept(device, &[(8_000, 60_000)], &[], &sides, false).whole(11_000, "the microphone goes on");
    }
}

#[test]
fn a_late_recorder_that_is_taken_for_a_sleep_cuts_no_sound_of_the_other_side() {
    // A Mac's clock, a silence with a sleep in it, and the other side reached the recorder 3 s late before the silence and
    // in time after it: the recorder takes that for 3 s of sleep (it measures a gap by when packets reach it). The
    // microphone was silent for 2.3 s only. Its silence may come out shorter, its sound may not.
    let sides = [
        side(Channel::Mic, &[(2_000, 7_900), (10_200, 13_000)], IN_TIME),
        side(Channel::System, &[(2_000, 5_000), (10_000, 13_000)], Late::Until(3_000)),
    ];
    let got = kept(DeviceClock::StopsInSleep, &[(8_000, 60_000)], &[], &sides, false);
    assert_eq!(got.lost, [0, 0], "{got:?}");
}

#[test]
fn two_hundred_calls_made_by_chance_lose_no_sound_to_a_sleep() {
    // Always the same 200, from a fixed row of numbers: one to three sleeps of 1.2 s to a minute, each side with its own
    // words and silences, on its own beat of packets, and late in its own way. Whatever the recorder makes of the sleeps,
    // no sample of any packet may be missing.
    let mut row = 0x2545_f491_4f6c_dd1d_u64;
    let mut below = |limit: i64| {
        row ^= row << 13;
        row ^= row >> 7;
        row ^= row << 17;
        (row % limit as u64) as i64
    };
    for call in 0..200 {
        let device = [DeviceClock::RunsInSleep, DeviceClock::RunsInSleep, DeviceClock::StopsInSleep, DeviceClock::StopsUnexpected][below(4) as usize];
        let long = 6_000 + 100 * below(60);
        let mut sleeps: Vec<(i64, i64)> = (0..1 + below(3)).map(|_| (1_500 + below(long - 2_000), [1_200, 2_000, 5_000, 20_000, 60_000][below(5) as usize])).collect();
        sleeps.sort();
        sleeps.dedup_by_key(|(when, _)| *when);
        let mut sides = Vec::new();
        for channel in [Channel::Mic, Channel::System] {
            let late = match below(4) {
                0 => Late::Always([30, 50, 650, 1_550, 2_400, 5_000][below(6) as usize]),
                1 => Late::Stood(100 * below(30)),
                2 => Late::Until(100 * below(30)),
                _ => IN_TIME,
            };
            // Both begin in the same moment, so the first packet of the file is the first one that was said.
            let (mut sounds, mut at) = (vec![(1_000, 1_300)], 1_300 + below(100));
            while at < long {
                let until = at + 100 * (3 + below(30));
                sounds.push((at, until));
                at = until + if below(3) == 0 { 100 * below(40) + below(100) } else { 0 };
            }
            sides.push(side(channel, &sounds, late));
        }
        let got = kept(device, &sleeps, &[], &sides, false);
        let lates = [sides[0].late, sides[1].late];
        assert_eq!(got.lost, [0, 0], "call {call}: {sleeps:?}, {lates:?}, {:?} and {:?}: {got:?}", sides[0].sounds, sides[1].sounds);
    }
}

#[test]
fn what_stays_as_it_was_loses_no_sound_either() {
    // Both sides later for good than the recorder waits for sound on its way (3 s): the sleep stays in the file as silence.
    let got = over_a_sleep(DeviceClock::RunsInSleep, 60_000, 0, [Late::Always(5_000); 2], false);
    assert!(got.lost == [0, 0] && (9_000..=69_120).contains(&got.long_ms), "{got:?}");
    // A device clock that stands still where the recorder waits for one that runs on, and a recorder that was late before
    // the sleep: a real gap behind the sleep can come out shorter by that lateness, on one side or on both.
    for asleep_ms in [2_000, 60_000] {
        for gap_ms in [2_000, 5_000] {
            for late in [[Late::Until(1_500); 2], [IN_TIME, Late::Until(1_500)], [Late::Until(1_500), IN_TIME]] {
                let got = over_a_sleep(DeviceClock::StopsUnexpected, asleep_ms, gap_ms, late, false);
                assert!(got.lost == [0, 0] && got.off_ms.iter().all(|&(early, late)| early >= -1_520 && late <= 20), "{late:?}: {got:?}");
            }
            let sides = [
                side(Channel::Mic, &[(2_000, 11_000 + gap_ms)], IN_TIME),
                side(Channel::System, &[(2_000, 8_000), (8_000 + gap_ms, 11_000 + gap_ms)], Late::Until(1_500)),
            ];
            let got = kept(DeviceClock::StopsUnexpected, &[(8_000, asleep_ms)], &[], &sides, false);
            assert_eq!(got.lost, [0, 0], "the microphone goes on: {got:?}");
        }
    }
    // A first packet behind a short sleep that comes later than the sleep was long cannot be told from a silence. When the
    // other side is silent at waking, the two sides can stand apart by that sleep until the first side's next silence.
    let far = [(2_000, 7_000), (12_000, 14_000)];
    let sides = [side(Channel::Mic, &[(2_000, 14_000)], Late::After(1_300)), side(Channel::System, &far, IN_TIME)];
    let got = kept(DeviceClock::RunsInSleep, &[(8_000, 1_200)], &[], &sides, false);
    assert!(got.lost == [0, 0] && got.off_ms.iter().all(|&(early, late)| early >= -20 && late <= 1_220), "{got:?}");
}

#[test]
fn a_sleep_in_the_first_and_in_the_last_second_loses_nothing() {
    for late in [[IN_TIME; 2], [Late::Stood(100); 2], [IN_TIME, Late::Always(650)], [Late::Always(50), IN_TIME]] {
        let sides = |sounds: &[(i64, i64)]| [side(Channel::Mic, sounds, late[0]), side(Channel::System, sounds, late[1])];
        // 0.3 s after the first sound.
        kept(DeviceClock::RunsInSleep, &[(1_300, 60_000)], &[], &sides(&[(1_000, 5_000)]), false).whole(4_000, &format!("first, {late:?}"));
        // 0.2 s before the last sound, and behind the very last one.
        kept(DeviceClock::RunsInSleep, &[(4_800, 60_000)], &[], &sides(&[(1_000, 5_000)]), false).whole(4_000, &format!("last, {late:?}"));
        kept(DeviceClock::RunsInSleep, &[(5_000, 60_000)], &[], &sides(&[(1_000, 5_000)]), false).whole(4_000, &format!("end, {late:?}"));
    }
}

#[test]
fn a_pause_behind_a_sleep_does_not_spoil_the_next_sleep() {
    // Sound on its way over the first sleep, then a pause before anything else came. The second sleep, much later, has a
    // packet on its way too.
    let sounds = [(2_000, 8_000), (9_000, 17_000)];
    for late in [[Late::Stood(200); 2], [Late::Always(30), IN_TIME], [Late::Stood(100), Late::Always(30)]] {
        let sides = [side(Channel::Mic, &sounds, late[0]), side(Channel::System, &sounds, late[1])];
        kept(DeviceClock::RunsInSleep, &[(8_000, 60_000), (14_000, 60_000)], &[(8_000, 9_000)], &sides, false).whole(14_000, &format!("{late:?}"));
        // And a sleep inside the pause itself.
        let sides = [side(Channel::Mic, &sounds, late[0]), side(Channel::System, &sounds, late[1])];
        kept(DeviceClock::RunsInSleep, &[(8_500, 60_000), (14_000, 60_000)], &[(8_000, 9_000)], &sides, false).whole(14_000, &format!("in the pause, {late:?}"));
    }
}

#[test]
fn a_night_asleep_and_a_computer_that_ran_for_a_month_change_nothing() {
    // Eight hours asleep, and device times of 30 days since the computer started.
    let month = 30 * 24 * 3_600_000;
    let sounds = [(month, month + 6_000)];
    for late in [[Late::Stood(100); 2], [IN_TIME, Late::Always(650)]] {
        let sides = [side(Channel::Mic, &sounds, late[0]), side(Channel::System, &sounds, late[1])];
        kept(DeviceClock::RunsInSleep, &[(month + 3_000, 8 * 3_600_000)], &[], &sides, false).whole(6_000, &format!("{late:?}"));
    }
}

// ---- the same bytes without a sleep --------------------------------------------------------------------------------

/// Sound made of whole numbers only, so that every computer makes the same samples: `ms` long, stamped in microseconds.
fn made(channel: Channel, stamp_us: Option<i64>, ms: i64, kind: u64) -> AudioChunk {
    let samples = (0..ms as u64 * 16).map(|n| ((n * (kind * 7 + 3) + kind * 11) % 2001) as f32 / 4000.0 - 0.25).collect();
    AudioChunk { channel, samples, ts_ns: stamp_us.map(|us| us as u64 * 1_000), discontinuity: false }
}

/// The sum of a file's bytes (FNV-1a).
fn sum(path: &Path) -> u64 {
    std::fs::read(path).unwrap().iter().fold(0xcbf2_9ce4_8422_2325, |sum, &byte| (sum ^ byte as u64).wrapping_mul(0x0100_0000_01b3))
}

/// Ten calls without a sleep, each of another kind: the sums of the two files of each.
fn calls_without_a_sleep() -> Vec<(u64, u64)> {
    const BOTH: [Channel; 2] = [Channel::Mic, Channel::System];
    fn push(feed: &mut Feed, reaches_ms: i64, chunk: AudioChunk) {
        feed.clock.set_awake(reaches_ms as f64 / 1000.0);
        feed.recorder.push(chunk).unwrap();
    }
    let calls: [&dyn Fn(&mut Feed); 10] = [
        // Both sides, in time.
        &|feed| {
            for i in 0..60 {
                for channel in BOTH {
                    push(feed, 1_100 + i * 100, made(channel, Some(1_000_000 + i * 100_000), 100, i as u64));
                }
            }
        },
        // Packets of 10 ms as the capture sends them, the other side's clock 50 parts in a million fast, the microphone unsteady.
        &|feed| {
            for i in 0..300 {
                let us = 1_000_000 + i * 10_000;
                push(feed, 1_010 + i * 10, made(Channel::Mic, Some(us + (i * 7919 % 7) * 500), 10, i as u64));
                push(feed, 1_010 + i * 10, made(Channel::System, Some(us + us / 20_000), 10, i as u64 + 1));
            }
        },
        // The other side quiet for 2.5 s, where it sends nothing.
        &|feed| {
            for i in 0..60 {
                push(feed, 1_100 + i * 100, made(Channel::Mic, Some(1_000_000 + i * 100_000), 100, 2));
                if !(10..35).contains(&i) {
                    push(feed, 1_100 + i * 100, made(Channel::System, Some(1_000_000 + i * 100_000), 100, 3));
                }
            }
        },
        // Only the microphone.
        &|feed| {
            for i in 0..40 {
                push(feed, 1_100 + i * 100, made(Channel::Mic, Some(1_000_000 + i * 100_000), 100, 4 + i as u64 % 3));
            }
        },
        // Only this computer's side, silent for 12 s.
        &|feed| {
            for i in (0..10).chain(130..140) {
                push(feed, 1_100 + i * 100, made(Channel::System, Some(1_000_000 + i * 100_000), 100, 5));
            }
        },
        // A recorder that is 5 s late, then a silence, then in time.
        &|feed| {
            for i in (0..30).chain(80..110) {
                let late = if i < 30 { 5_000 } else { 0 };
                for channel in BOTH {
                    push(feed, 1_100 + i * 100 + late, made(channel, Some(1_000_000 + i * 100_000), 100, 6));
                }
            }
        },
        // The other side without a time for its first second.
        &|feed| {
            for i in 0..40 {
                push(feed, 1_100 + i * 100, made(Channel::Mic, Some(1_000_000 + i * 100_000), 100, 7));
                push(feed, 1_100 + i * 100, made(Channel::System, (i >= 10).then_some(1_000_000 + i * 100_000), 100, 8));
            }
        },
        // A pause of 10 s.
        &|feed| {
            for i in (0..20).chain(120..140) {
                if i == 120 {
                    feed.recorder.mark_resume().unwrap();
                }
                for channel in BOTH {
                    push(feed, 1_100 + i * 100, made(channel, Some(1_000_000 + i * 100_000), 100, 9));
                }
            }
        },
        // Times that are unsteady, with steps of 8 ms forward and back.
        &|feed| {
            for i in 0..40 {
                let step = [0, 8_000, 0, -8_000, 3_000, -4_000, 0][i as usize % 7];
                for channel in BOTH {
                    push(feed, 1_100 + i * 100, made(channel, Some(1_000_000 + i * 100_000 + step), 100, 10 + i as u64));
                }
            }
        },
        // The other side 650 ms late for good, one of its packets 70 ms too early, one after a break of the device, its voice
        // off for a while.
        &|feed| {
            let mut packets = Vec::new();
            for i in 0..50 {
                packets.push((1_100 + i * 100, made(Channel::Mic, Some(1_000_000 + i * 100_000), 100, 20)));
                let mut other = made(Channel::System, Some(1_000_000 + i * 100_000 - if i == 20 { 70_000 } else { 0 }), 100, 21 + i as u64 % 2);
                other.discontinuity = i == 30;
                packets.push((1_750 + i * 100, other));
            }
            packets.sort_by_key(|(reaches, _)| *reaches);
            for (reaches, chunk) in packets {
                if reaches == 3_000 || reaches == 4_000 {
                    feed.recorder.set_quiet(Channel::System, reaches == 3_000);
                }
                push(feed, reaches, chunk);
            }
        },
    ];
    calls
        .iter()
        .map(|call| {
            let mut feed = Feed::new(DeviceClock::RunsInSleep);
            call(&mut feed);
            let output = feed.recorder.finish().unwrap();
            (sum(&output.mic_wav), sum(&output.system_wav))
        })
        .collect()
}

/// What the two files of each of these calls summed to before the recorder waited for sound on its way over a sleep
/// (a37228b8a). Whoever changes on purpose where a recording without a sleep puts its sound takes these sums anew.
const AS_BEFORE: [(u64, u64); 10] = [
    (0xec29_d7c1_f8ff_9e1e, 0xec29_d7c1_f8ff_9e1e),
    (0xebee_04af_9e44_c9da, 0x8d39_ecfd_8083_fe63),
    (0x36b1_e797_096b_1997, 0xcc21_8670_eee4_1bdf),
    (0xb13f_e5d2_eb31_741c, 0x34d9_b1cc_1844_266f),
    (0x9521_c875_8321_6b17, 0xa60d_a4df_79cf_9257),
    (0x728e_2041_1274_acbf, 0x728e_2041_1274_acbf),
    (0xf7fe_a2ed_2575_b01f, 0xb91a_bdff_5d41_cd1f),
    (0x2a75_f261_b9c9_172f, 0x2a75_f261_b9c9_172f),
    (0x3a4e_13a2_41c8_a728, 0x3a4e_13a2_41c8_a728),
    (0xbbbb_52cf_7eac_f98b, 0xb2d6_c9ef_1395_99d4),
];

#[test]
fn a_recording_without_a_sleep_has_the_same_bytes_as_before() {
    let sums = calls_without_a_sleep();
    assert!(sums.iter().collect::<std::collections::HashSet<_>>().len() == 10, "ten different calls");
    assert_eq!(sums, AS_BEFORE, "{sums:#x?}");
}

// ---- the clock beside the file -------------------------------------------------------------------------------------

/// A call on Windows, whose device clock runs through a sleep, with the recording's clock beside its recorder.
struct Call {
    feed: Feed,
    clock: RecordingClock,
    /// The device's clock, in seconds.
    at: f64,
}

impl Call {
    fn begins() -> Self {
        let feed = Feed::new(DeviceClock::RunsInSleep);
        feed.clock.set_awake(1.0);
        Self { clock: RecordingClock::new(feed.clock.read()), feed, at: 1.0 }
    }

    fn now_ms(&self) -> u64 {
        self.clock.elapsed_ms(self.feed.clock.read())
    }

    fn records(&mut self, seconds: f64) {
        self.feed.run(self.at, self.at + seconds, |_| vec![Channel::Mic, Channel::System]);
        self.at += seconds;
    }

    /// Awake with nothing to record.
    fn waits(&mut self, seconds: f64) {
        self.at += seconds;
        self.feed.clock.set_awake(self.at - self.feed.clock.asleep_s());
    }

    fn sleeps(&mut self, seconds: f64) {
        self.at += seconds;
        self.feed.clock.sleep(seconds);
    }

    fn pauses(&mut self) {
        self.feed.recorder.mark_resume().unwrap();
        self.clock.pause(self.feed.clock.read());
    }

    /// It goes on: how long the pause was.
    fn resumes(&mut self) -> u64 {
        let now = self.feed.clock.read();
        let paused_ms = self.clock.paused_ms(now);
        self.clock.resume(now);
        paused_ms
    }

    /// The clock and the file say the same.
    fn ends(self, want_ms: i64, why: &str) {
        near(self.now_ms(), want_ms, &format!("{why}, the clock"));
        near(self.feed.finish().0.duration_ms, want_ms, &format!("{why}, the file"));
    }
}

#[test]
fn the_clock_and_the_file_agree_without_a_sleep() {
    let mut call = Call::begins();
    call.records(3.0);
    call.pauses();
    call.waits(5.0);
    near(call.resumes(), 5_000, "the pause");
    call.records(3.0);
    call.ends(6_000, "no sleep at all");
}

#[test]
fn the_clock_stands_still_while_the_computer_sleeps_as_the_file_does() {
    let mut call = Call::begins();
    call.records(3.0);
    call.sleeps(60.0);
    near(call.now_ms(), 3_000, "right after the sleep");
    call.records(3.0);
    near(call.now_ms(), 6_000, "one sleep");
    call.sleeps(7_200.0);
    call.records(2.0);
    call.ends(8_000, "two sleeps");
}

#[test]
fn a_sleep_inside_a_pause_is_part_of_the_pause() {
    let mut call = Call::begins();
    call.records(3.0);
    call.pauses();
    call.waits(2.0);
    call.sleeps(60.0);
    call.waits(1.0);
    near(call.now_ms(), 3_000, "paused");
    near(call.resumes(), 63_000, "the pause, with the sleep in it");
    call.records(3.0);
    call.ends(6_000, "a sleep in a pause");
}

#[test]
fn a_pause_right_after_a_sleep_begins_where_the_recording_stood() {
    let mut call = Call::begins();
    call.records(3.0);
    call.sleeps(60.0);
    call.pauses();
    near(call.now_ms(), 3_000, "paused");
    call.waits(2.0);
    near(call.resumes(), 2_000, "the pause, without the sleep before it");
    call.records(3.0);
    call.ends(6_000, "a pause after a sleep");
}

/// The 60-minute soak (Day 5 bug bash): an hour of both channels with a slowly drifting system clock, jitter and a
/// pause, on the real writer and encoder. Ignored by default (a few hundred MB on disk while it runs):
/// `cargo test --test recording_lifecycle soak -- --ignored`.
#[test]
#[ignore]
fn soak_an_hour_long_recording_stays_aligned_and_whole() {
    let dir = tempfile::tempdir().unwrap();
    let mut recorder = Recorder::create(dir.path(), false).unwrap();
    let per_chunk = TARGET_RATE as usize / 100; // 10 ms packets, as the capture sends them
    let packet = |channel: Channel, ts: f64, i: usize| AudioChunk {
        channel,
        samples: (0..per_chunk).map(|n| (((i * per_chunk + n) as f32) * 0.05).sin() * 0.2).collect(),
        ts_ns: Some((ts * 1e9) as u64),
        discontinuity: false,
    };
    let started = std::time::Instant::now();
    let packets = 360_000; // one hour
    for i in 0..packets {
        let t = 1.0 + i as f64 * 0.01;
        // The system device's clock runs 50 ppm fast, and packets arrive with up to 3 ms of jitter.
        let jitter = ((i * 7919) % 7) as f64 * 0.0005;
        recorder.push(packet(Channel::Mic, t + jitter, i)).unwrap();
        recorder.push(packet(Channel::System, t * 1.000_05, i)).unwrap();
        if i == 180_000 {
            recorder.mark_resume().unwrap(); // a pause halfway
        }
    }
    let output = recorder.finish().unwrap();
    let mic = read_mono_i16(&output.mic_wav).unwrap();
    let system = read_mono_i16(&output.system_wav).unwrap();
    assert_eq!(mic.len(), system.len(), "aligned after an hour");
    assert!((output.duration_ms as i64 - 3_600_000).abs() < 2_000, "an hour, got {} ms", output.duration_ms);
    assert!(std::fs::metadata(&output.primary).unwrap().len() > 0, "the upload file is written");
    eprintln!("soak: {} ms of audio written and encoded in {:?}", output.duration_ms, started.elapsed());
}

#[test]
fn the_recorder_measures_how_long_each_side_was_heard() {
    let dir = tempfile::tempdir().unwrap();
    let mut recorder = Recorder::create(dir.path(), false).unwrap();
    // 3 s of speech into the microphone; the other side sends only comfort noise (about -70 dBFS).
    let comfort_noise = tone(Channel::System, 1.0, 3.0).into_iter().map(|mut chunk| {
        chunk.samples.iter_mut().for_each(|s| *s *= 0.001);
        chunk
    });
    for (mic, system) in tone(Channel::Mic, 1.0, 3.0).into_iter().zip(comfort_noise) {
        recorder.push(mic).unwrap();
        recorder.push(system).unwrap();
    }
    let output = recorder.finish().unwrap();
    assert!((output.speech_ms[0] as i64 - 3_000).abs() <= 100, "the microphone was heard: {:?}", output.speech_ms);
    assert_eq!(output.speech_ms[1], 0, "comfort noise is not speech");
}

// ---- decision rules ----------------------------------------------------------------------------------------------

#[test]
fn after_a_call_applies_to_calls_and_voice_notes_are_always_kept() {
    for setting in [AfterCall::Ask, AfterCall::AlwaysTranscribe, AfterCall::AlwaysAudio] {
        assert_eq!(pending::after_call(setting, RecordingMode::Call), setting);
    }
    for note in [RecordingMode::VoiceNote, RecordingMode::MicNote] {
        for setting in [AfterCall::Ask, AfterCall::AlwaysAudio] {
            assert_eq!(pending::after_call(setting, note), AfterCall::AlwaysTranscribe, "a voice note was stopped on purpose");
        }
    }
    assert_eq!(AfterCall::Ask.keeps_at_once(), None, "the card asks");
    assert_eq!(AfterCall::AlwaysTranscribe.keeps_at_once(), Some(true));
    assert_eq!(AfterCall::AlwaysAudio.keeps_at_once(), Some(false), "kept at once, not transcribed");
    assert_eq!(pending::CHIP_SECONDS, 8, "the call choice: no answer within 8 s saves the audio only (it was 12 s)");
}

// ---- the end of a call (contract 2.0.0-z) --------------------------------------------------------------------------

#[test]
fn a_kept_recording_with_an_open_session_has_an_end_to_send_and_one_without_has_none() {
    let root = tempfile::tempdir().unwrap();
    let finished = finished_recording(root.path(), "z");
    let end = desktop_lib::after_call::call_end(&finished, Some("01JSESSION")).unwrap();
    assert_eq!(end.session_id, "01JSESSION");
    assert_eq!(end.ended_at, "2026-10-25T08:01:30.000Z", "UTC, ISO 8601");
    assert_eq!(end.duration_ms, 90_000);
    assert!(desktop_lib::after_call::call_end(&finished, None).is_none(), "no open session: nothing is sent");
    assert!(desktop_lib::after_call::call_end(&finished, Some("")).is_none());
}

// ---- pending store -----------------------------------------------------------------------------------------------

fn finished_recording(root: &Path, name: &str) -> FinishedRecording {
    let dir = root.join("recordings").join(name);
    std::fs::create_dir_all(&dir).unwrap();
    for file in ["recording.flac", "mic.wav", "system.wav"] {
        std::fs::write(dir.join(file), vec![1u8; 4096]).unwrap();
    }
    let started_at = Utc.with_ymd_and_hms(2026, 10, 25, 8, 0, 0).unwrap();
    FinishedRecording {
        capture_notes: Vec::new(),
        joined: desktop_lib::audio::Joined::InTime,
        markers: vec![MarkerDto { at_ms: 5_000, tag: Some("Budget".into()), note: None }],
        pauses: vec![PauseDto { at_ms: 7_000, paused_ms: 3_000 }],
        info: RecordingInfo {
            client_ref: format!("ref-{name}"),
            mode: RecordingMode::Call,
            source_app: "whatsapp".into(),
            client_id: Some("01ARZ3NDEKTSV4RRFFQ69G5FAV".into()),
            started_at,
            backend: desktop_lib::audio::types::BackendKind::Mock,
        },
        ended_at: started_at + chrono::Duration::seconds(90),
        output: RecordingOutput {
            dir: dir.clone(),
            mic_wav: dir.join("mic.wav"),
            system_wav: dir.join("system.wav"),
            primary: dir.join("recording.flac"),
            channels: 2,
            duration_ms: 90_000,
            speech_ms: [30_000, 42_000],
        },
    }
}

fn decision(
    root: &Path,
    name: &str,
    session: Option<&str>,
    created_at: chrono::DateTime<Utc>,
) -> PendingDecision {
    let finished = finished_recording(root, name);
    let segments = vec![SegmentDto {
        channel: 2,
        speaker: "Client".into(),
        start_ms: 400,
        end_ms: 1200,
        text: "Hello there".into(),
        words: vec![],
        uncertain: false,
        check: None,
    }];
    PendingDecision::from_recording(
        &finished,
        DecisionInput {
            auto: true,
            client_name: Some("Acme".into()),
            live_segments: segments,
            live_provider: Some("assemblyai".into()),
            server_session_id: session.map(str::to_string),
            created_at,
            language: Some("ur".into()),
            language_marks: vec![],
            caller: None,
        },
    )
}

/// REC-02: Keep's upload creates Record now's recording in the room with `recording_mode` "in_person" (the server then
/// separates its speakers), and the upload queue's row says so (the waiting list's and Activity's "Recording"); a voice
/// note or a call is created with none.
#[test]
fn keep_creates_only_the_recording_in_the_room_in_person() {
    let root = tempfile::tempdir().unwrap();
    let upload = |name: &str, mode: RecordingMode, source_app: &str| {
        let mut finished = finished_recording(root.path(), name);
        finished.info.mode = mode;
        finished.info.source_app = source_app.into();
        let input = DecisionInput {
            auto: false,
            client_name: None,
            live_segments: vec![],
            live_provider: None,
            server_session_id: None,
            created_at: Utc::now(),
            language: None,
            language_marks: vec![],
            caller: None,
        };
        PendingDecision::from_recording(&finished, input).to_upload()
    };
    let room = upload("room", RecordingMode::MicNote, "other");
    assert_eq!(room.recording_mode.as_deref(), Some("in_person"));
    assert_eq!(desktop_lib::net::uploader::UploadItem::from(&room).recording_mode.as_deref(), Some("in_person"));
    for (name, mode, source_app) in [("note", RecordingMode::MicNote, "voice_note"), ("sound", RecordingMode::VoiceNote, "voice_note"), ("call", RecordingMode::Call, "other"), ("zoom", RecordingMode::Call, "zoom")] {
        let kept = upload(name, mode, source_app);
        assert_eq!(kept.recording_mode, None, "{name}");
        assert_eq!(desktop_lib::net::uploader::UploadItem::from(&kept).recording_mode, None, "{name}");
    }
}

#[test]
fn bookmarks_and_pauses_survive_a_restart_and_go_with_the_upload() {
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    files.add(decision(root.path(), "m", None, Utc::now())).unwrap();

    let upload = DecisionFiles::in_dir(root.path()).load().find("m").unwrap().to_upload();

    assert_eq!(upload.markers, vec![MarkerDto { at_ms: 5_000, tag: Some("Budget".into()), note: None }]);
    assert_eq!(upload.pauses, vec![PauseDto { at_ms: 7_000, paused_ms: 3_000 }]);
    assert_eq!(upload.language.as_deref(), Some("ur"), "the language chosen when the recording ended");
}

#[test]
fn changing_the_language_chip_before_keep_changes_the_final_transcript_language() {
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    files.add(decision(root.path(), "m", None, Utc::now())).unwrap();
    assert_eq!(files.load().find("m").unwrap().item().language.as_deref(), Some("ur"));

    let item = files.set_language("m", Some("ar".into())).unwrap().item();
    assert_eq!(item.language.as_deref(), Some("ar"), "the card shows the new chip");

    let upload = DecisionFiles::in_dir(root.path()).load().find("m").unwrap().to_upload();
    assert_eq!(upload.language.as_deref(), Some("ar"), "Keep uploads with the chip's value");
    files.set_language("m", None).unwrap();
    assert_eq!(files.load().find("m").unwrap().to_upload().language, None, "Auto: the server decides");
}

/// The status's count of waiting calls (`waiting()`: the tray, the sidebar's Waiting, the Library header) and the
/// queue's list (`ui_items` without a `deadline_at`: what the Library's waiting line lists) agree in every state an
/// after-call card's call goes through, so the header never says "1 waiting" for a call its view does not list.
#[test]
fn the_waiting_count_and_the_waiting_list_agree_through_a_card() {
    use desktop_lib::after_call::CallChoice;
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    let listed = |files: &DecisionFiles| files.load().ui_items().iter().filter(|i| i.deadline_at.is_none()).count();
    let agree = |files: &DecisionFiles, waiting: usize, what: &str| {
        let store = files.load();
        assert_eq!(store.waiting(), waiting, "{what}: the count");
        assert_eq!(listed(files), waiting, "{what}: the list");
    };
    let now = Utc::now();
    let card = now + chrono::Duration::seconds(pending::CHIP_SECONDS);

    // The card counts down (8 s): neither counts it.
    files.add(decision(root.path(), "c", None, now).keeping_at(card)).unwrap();
    agree(&files, 0, "while the card counts down");
    // Its time is over with no choice: saved as audio only after the confirmation; still not waiting.
    assert!(files.time_out_card("c", card, card + chrono::Duration::seconds(5)).unwrap());
    agree(&files, 0, "saved as audio after the card");
    // Undo on that confirmation: the card asks again, counting down; not waiting.
    files.ask_again("c", card + chrono::Duration::seconds(8)).unwrap();
    agree(&files, 0, "the card asking again");
    // Opened in the main window: no card keeps it now, it waits; both count it.
    files.stop_countdown("c").unwrap();
    agree(&files, 1, "opened: it waits for the person");
    // Chosen on the waiting list (Transcribe, applied after its Undo time): neither counts it.
    files.choose("c", CallChoice::Transcribe, now + chrono::Duration::seconds(5)).unwrap();
    agree(&files, 0, "chosen");
    // A call with no card at all (Ask me in quiet hours, or no window): both count it.
    files.add(decision(root.path(), "q", None, now)).unwrap();
    agree(&files, 1, "a call with no card");
}

#[test]
fn waiting_recordings_survive_a_restart() {
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    files
        .add(decision(root.path(), "a", None, Utc::now()))
        .unwrap();
    let keep_at = Utc::now() + chrono::Duration::seconds(pending::CHIP_SECONDS);
    files
        .add(decision(
            root.path(),
            "b",
            Some("01SESSIONAAAAAAAAAAAAAAAAA"),
            Utc::now(),
        ).keeping_at(keep_at))
        .unwrap();

    let reloaded = DecisionFiles::in_dir(root.path()).load();
    assert_eq!(reloaded.items.len(), 2);
    let item = reloaded.find("a").unwrap().item();
    assert_eq!(item.first_line.as_deref(), Some("Client: Hello there"));
    assert_eq!(item.client_name.as_deref(), Some("Acme"));
    assert!(item.deadline_at.is_none(), "no chip counts down: it waits for the person");
    let chip = reloaded.find("b").unwrap().item();
    assert_eq!(chip.deadline_at, Some(keep_at.to_rfc3339()), "the chip's time survives a restart");
    assert_eq!(reloaded.waiting(), 1, "only the one without a chip waits for the person");
    assert_eq!(reloaded.next_keep_at(), Some(keep_at));
}

#[test]
fn a_waiting_call_the_server_has_a_session_for_is_counted_by_the_server_not_again_here() {
    // UX-08: the server's badge counts a waiting call it has a session for (captions opened one); the rail and the Dock
    // add only the ones it doesn't know.
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    files.add(decision(root.path(), "a", None, Utc::now())).unwrap();
    files.add(decision(root.path(), "b", Some("01SESSIONAAAAAAAAAAAAAAAAA"), Utc::now())).unwrap();
    let store = files.load();
    assert_eq!(store.waiting(), 2, "both wait for the person");
    assert_eq!(store.waiting_here(), 1, "only the one without a server session is this computer's own to count");
}

#[test]
fn a_pending_file_from_before_v1_5_loads_with_every_recording_waiting() {
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    files.add(decision(root.path(), "old", None, Utc::now() - chrono::Duration::days(3))).unwrap();
    // A v1.4 entry has no `keep_at`: written without it, it must load and wait (never be kept by itself).
    let mut file: serde_json::Value = serde_json::from_slice(&std::fs::read(&files.pending).unwrap()).unwrap();
    file["items"][0].as_object_mut().unwrap().remove("keep_at");
    std::fs::write(&files.pending, serde_json::to_vec(&file).unwrap()).unwrap();

    let store = files.load();
    assert_eq!(store.items.len(), 1);
    assert!(store.items[0].waits());
    assert!(files.keep_due(Utc::now() + chrono::Duration::days(30)).unwrap().is_empty(), "nothing keeps a waiting recording");
    assert!(UploadQueue::load(&files.uploads).items.is_empty());
}

#[test]
fn a_damaged_pending_file_loads_as_empty_instead_of_failing() {
    let root = tempfile::tempdir().unwrap();
    std::fs::write(root.path().join("pending.json"), b"{ not json").unwrap();
    assert!(DecisionFiles::in_dir(root.path()).load().items.is_empty());
}

#[test]
fn keep_moves_the_recording_to_the_upload_queue_with_its_server_session() {
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    files
        .add(decision(
            root.path(),
            "a",
            Some("01SESSIONAAAAAAAAAAAAAAAAA"),
            Utc::now(),
        ))
        .unwrap();

    files.keep("a").unwrap();

    let queue = UploadQueue::load(&files.uploads);
    assert_eq!(queue.items.len(), 1);
    assert_eq!(
        queue.items[0].server_session_id.as_deref(),
        Some("01SESSIONAAAAAAAAAAAAAAAAA")
    );
    assert_eq!(
        queue.items[0].live_segments.len(),
        1,
        "the live transcript goes with a kept recording"
    );
    assert!(files.load().items.is_empty());
    assert!(
        root.path().join("recordings/a/recording.flac").exists(),
        "kept audio stays until the server has it"
    );
    assert_eq!(
        files.keep("a").unwrap_err().to_string(),
        pending::NOT_WAITING
    );
}

#[test]
fn discard_deletes_the_files_uploads_nothing_and_deletes_the_server_session() {
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    files
        .add(decision(
            root.path(),
            "a",
            Some("01SESSIONAAAAAAAAAAAAAAAAA"),
            Utc::now(),
        ))
        .unwrap();

    files.discard("a").unwrap();

    assert!(!root.path().join("recordings/a").exists());
    assert!(
        UploadQueue::load(&files.uploads).items.is_empty(),
        "nothing is uploaded, so no transcript is requested"
    );
    assert!(
        DiscardQueue::load(&files.discards)
            .items
            .contains(&"01SESSIONAAAAAAAAAAAAAAAAA".to_string())
    );
    assert!(files.load().items.is_empty());
}

#[test]
fn the_chips_discard_deletes_nothing_until_its_undo_time_is_over() {
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    let now = Utc::now();
    files.add(decision(root.path(), "a", Some("01SESSIONAAAAAAAAAAAAAAAAA"), now).keeping_at(now + chrono::Duration::seconds(8))).unwrap();
    let folder = root.path().join("recordings/a");
    let at = now + chrono::Duration::seconds(8);

    files.discard_later("a", at).unwrap();

    // Gone from every list and count, its chip no longer counting, but every file and the server session still there.
    let store = files.load();
    assert!(store.ui_items().is_empty() && store.waiting() == 0, "no list or count shows it");
    assert!(!store.find("a").unwrap().counting(), "the chip no longer keeps it");
    assert!(folder.join("recording.flac").exists() && folder.join("mic.wav").exists() && folder.join("system.wav").exists());
    assert!(DiscardQueue::load(&files.discards).items.is_empty(), "the server session is not deleted yet");
    assert_eq!(store.next_discard(now), Some(at));
    // Before its time: nothing happens, also when the app starts again meanwhile.
    assert!(files.discard_due(now + chrono::Duration::seconds(7)).0.is_empty());
    assert!(DecisionFiles::in_dir(root.path()).discard_due(now).0.is_empty(), "a restart within the time");
    assert!(folder.exists());
    // Once over: the files and the server session go, as with any discard.
    let (done, failed) = files.discard_due(at);
    assert!(failed.is_empty());
    assert_eq!(done.iter().map(|d| d.id.as_str()).collect::<Vec<_>>(), ["a"]);
    assert!(!folder.exists());
    assert!(DiscardQueue::load(&files.discards).items.contains(&"01SESSIONAAAAAAAAAAAAAAAAA".to_string()));
    assert!(files.load().items.is_empty());
    assert!(UploadQueue::load(&files.uploads).items.is_empty(), "nothing is uploaded");
}

#[test]
fn due_discards_go_one_by_one_and_one_that_fails_never_stops_the_others() {
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    let now = Utc::now();
    // "b" (first in the file) has a server session to queue, and the queue cannot be written; "a" has none.
    files.add(decision(root.path(), "b", Some("01SESSIONBBBBBBBBBBBBBBBBB"), now)).unwrap();
    files.add(decision(root.path(), "a", None, now)).unwrap();
    for id in ["b", "a"] {
        files.discard_later(id, now).unwrap();
    }
    std::fs::create_dir_all(&files.discards).unwrap();

    let (done, failed) = files.discard_due(now);

    assert_eq!(done.iter().map(|d| d.id.as_str()).collect::<Vec<_>>(), ["a"], "the one that could go went");
    assert_eq!(failed.iter().map(|(id, _)| id.as_str()).collect::<Vec<_>>(), ["b"]);
    assert!(!root.path().join("recordings/a").exists());
    assert!(root.path().join("recordings/b/recording.flac").exists(), "nothing of the failed one is deleted");
    assert!(files.load().find("b").is_some_and(|d| d.discarding()), "it stays for the next try");
    assert!(!root.path().join("recordings/b.leaving").exists(), "and is never marked on its way out");
}

#[test]
fn a_discard_that_cannot_finish_takes_its_server_delete_back() {
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    files.add(decision(root.path(), "a", Some("01SESSIONAAAAAAAAAAAAAAAAA"), Utc::now())).unwrap();
    // Another session already waiting to be deleted stays queued whatever happens.
    let mut queue = DiscardQueue::load(&files.discards);
    queue.push("01SESSIONOTHERXXXXXXXXXXXXX".into());
    queue.save(&files.discards).unwrap();
    // The folder's mark can't be written (a folder sits where it goes): the discard stops.
    std::fs::create_dir_all(root.path().join("recordings/a.leaving")).unwrap();

    assert!(files.discard("a").is_err());

    assert_eq!(DiscardQueue::load(&files.discards).items, vec!["01SESSIONOTHERXXXXXXXXXXXXX".to_string()], "its own delete taken back, the other kept");
    assert!(files.load().find("a").is_some(), "the recording still waits");
    assert!(root.path().join("recordings/a/recording.flac").exists());
}

#[test]
fn a_discarded_folder_is_marked_before_its_entry_leaves_pending_json() {
    // A crash between the two would otherwise leave a folder no queue knows, offered back as "Recovered recording".
    let source = std::fs::read_to_string(std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("src/pending.rs")).unwrap();
    let discard = &source[source.find("    pub fn discard(&self, id: &str)").unwrap()..];
    let discard = &discard[..discard.find("\n    }\n").unwrap()];
    let mark = discard.find("crate::recovery::mark_leaving(&decision.dir)").expect("marked");
    let save = discard.find("store.save(&self.pending)").expect("saved");
    assert!(mark < save, "the mark comes first");
    // And a marked folder no queue knows is deleted at start, not recovered.
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    files.add(decision(root.path(), "gone", None, Utc::now())).unwrap();
    let folder = root.path().join("recordings/gone");
    desktop_lib::recovery::mark_leaving(&folder).unwrap();
    // The crash: its entry left pending.json, its folder is still there.
    let mut store = files.load();
    store.items.clear();
    store.save(&files.pending).unwrap();
    let recovery = desktop_lib::recovery::recover(root.path(), Utc::now(), &std::sync::Mutex::new(()));
    assert!(recovery.recovered.is_empty(), "never offered back");
    assert!(!folder.exists());
}

#[test]
fn undo_after_the_chips_discard_brings_the_recording_back_whole() {
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    let now = Utc::now();
    files.add(decision(root.path(), "a", Some("01SESSIONAAAAAAAAAAAAAAAAA"), now).keeping_at(now + chrono::Duration::seconds(4))).unwrap();
    files.discard_later("a", now + chrono::Duration::seconds(8)).unwrap();

    let again = now + chrono::Duration::seconds(10);
    let back = files.undo_discard("a", again).unwrap();

    assert!(!back.discarding() && back.counting(), "on its chip again, counting");
    assert_eq!(back.keep_at(), Some(again));
    let store = files.load();
    assert_eq!(store.ui_items().len(), 1, "in the lists again");
    assert!(store.next_discard(now).is_none(), "nothing left to delete");
    // Its time passing deletes nothing now; every file and the live transcript are there for Keep.
    assert!(files.discard_due(now + chrono::Duration::hours(1)).0.is_empty());
    assert!(root.path().join("recordings/a/recording.flac").exists());
    let upload = files.keep("a").unwrap();
    assert_eq!(upload.server_session_id.as_deref(), Some("01SESSIONAAAAAAAAAAAAAAAAA"));
    assert!(DiscardQueue::load(&files.discards).items.is_empty());
    // Undo again, or after the time: too late, said as an error.
    assert_eq!(files.undo_discard("a", again).unwrap_err().to_string(), pending::NOT_WAITING);
}

#[test]
fn discarding_a_recording_without_a_server_session_queues_no_server_delete() {
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    files
        .add(decision(root.path(), "a", None, Utc::now()))
        .unwrap();

    files.discard("a").unwrap();

    assert!(DiscardQueue::load(&files.discards).items.is_empty());
}

#[test]
fn the_chip_keeps_only_recordings_whose_time_is_up_and_never_one_that_waits() {
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    let now = Utc::now();
    files.add(decision(root.path(), "due", None, now - chrono::Duration::seconds(11)).keeping_at(now - chrono::Duration::seconds(1))).unwrap();
    files.add(decision(root.path(), "counting", None, now).keeping_at(now + chrono::Duration::seconds(10))).unwrap();
    files.add(decision(root.path(), "waiting", None, now - chrono::Duration::hours(2))).unwrap();

    assert_eq!(files.keep_due(now).unwrap(), vec!["due".to_string()], "only the chip whose time is over");
    assert_eq!(UploadQueue::load(&files.uploads).items.len(), 1);
    assert!(!UploadQueue::load(&files.uploads).items[0].transcribe, "no answer is \"Save audio\": uploaded, not transcribed");
    assert!(root.path().join("recordings/due/recording.flac").exists(), "kept audio stays until the server has it");

    let later = now + chrono::Duration::minutes(5);
    assert_eq!(files.keep_due(later).unwrap(), vec!["counting".to_string()]);
    assert_eq!(files.load().items.iter().map(|d| d.id.as_str()).collect::<Vec<_>>(), vec!["waiting"], "a waiting recording is never kept by itself");
    assert!(files.keep_due(later).unwrap().is_empty());
}

#[test]
fn a_declined_live_assist_start_s_recording_is_discarded_never_saved_or_uploaded() {
    use desktop_lib::screens::store::{ScreenKey, ScreenStore};
    let root = tempfile::tempdir().unwrap();
    let finished = finished_recording(root.path(), "declined");
    let store = ScreenStore::in_dir(root.path());
    store.add("ref-declined", &ScreenKey::from_bytes(&[7; 32]), b"webp", 1_000, 1920, 1080, "change", Utc::now()).unwrap();
    pending::discard_recording_files(root.path(), &finished.output.dir, "ref-declined");
    assert!(!finished.output.dir.exists(), "its audio is gone");
    assert_eq!(store.count("ref-declined"), 0, "its screens are gone");
    let files = DecisionFiles::in_dir(root.path());
    assert!(files.load().items.is_empty(), "nothing waits to be kept");
    assert!(UploadQueue::load(&files.uploads).items.is_empty(), "nothing is queued for upload");
}

#[test]
fn keep_transcribes_and_save_audio_uploads_without_a_transcript() {
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    let now = Utc::now();
    files.add(decision(root.path(), "kept", None, now)).unwrap();
    files.add(decision(root.path(), "audio", None, now).keeping_at(now + chrono::Duration::seconds(12))).unwrap();

    assert!(files.keep("kept").unwrap().transcribe);
    let audio = files.keep_audio("audio").unwrap();
    assert!(!audio.transcribe);
    assert!(files.load().items.is_empty(), "both left the waiting list");
    let queued: Vec<(String, bool)> = UploadQueue::load(&files.uploads).items.iter().map(|i| (i.client_ref.clone(), i.transcribe)).collect();
    assert_eq!(queued, vec![("ref-kept".to_string(), true), ("ref-audio".to_string(), false)], "the choice survives a restart");
    assert!(files.keep_audio("audio").is_err(), "a recording that no longer waits");
}

#[test]
fn a_chip_shown_before_the_upgrade_keeps_its_promise_and_is_transcribed() {
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    let now = Utc::now();
    let due = now - chrono::Duration::seconds(1);
    files.add(decision(root.path(), "old", None, now).keeping_at(due)).unwrap();
    files.add(decision(root.path(), "new", None, now).keeping_at(due)).unwrap();
    // pending.json as an older version wrote it: its chip had no Save audio mark and promised Keep.
    let path = root.path().join("pending.json");
    let mut file: serde_json::Value = serde_json::from_str(&std::fs::read_to_string(&path).unwrap()).unwrap();
    for item in file["items"].as_array_mut().unwrap() {
        if item["id"] == "old" {
            item.as_object_mut().unwrap().remove("saves_audio_when_due").expect("the mark is written");
        }
    }
    std::fs::write(&path, file.to_string()).unwrap();

    let mut kept = files.keep_due(now).unwrap();
    kept.sort();
    assert_eq!(kept, ["new", "old"]);
    let queued: Vec<(String, bool)> = UploadQueue::load(&files.uploads).items.iter().map(|i| (i.client_ref.clone(), i.transcribe)).collect();
    assert!(queued.contains(&("ref-old".to_string(), true)), "kept and transcribed, as its chip said: {queued:?}");
    assert!(queued.contains(&("ref-new".to_string(), false)), "this version's chip saves the audio only: {queued:?}");
}

#[test]
fn a_chip_back_from_undo_saves_the_audio_when_due() {
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    let now = Utc::now();
    files.add(decision(root.path(), "a", None, now)).unwrap();
    files.discard_later("a", now + chrono::Duration::seconds(6)).unwrap();
    files.undo_discard("a", now - chrono::Duration::seconds(1)).unwrap();
    assert_eq!(files.keep_due(now).unwrap(), ["a"]);
    assert!(!UploadQueue::load(&files.uploads).items[0].transcribe);
}

#[test]
fn an_upload_queued_before_save_audio_existed_is_still_transcribed() {
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    files.add(decision(root.path(), "old", None, Utc::now())).unwrap();
    files.keep("old").unwrap();
    let mut file: serde_json::Value = serde_json::from_str(&std::fs::read_to_string(&files.uploads).unwrap()).unwrap();
    file["items"][0].as_object_mut().unwrap().remove("transcribe").expect("the field is written");
    std::fs::write(&files.uploads, file.to_string()).unwrap();
    assert!(UploadQueue::load(&files.uploads).items[0].transcribe);
}

#[test]
fn every_chip_still_counting_after_a_restart_gets_its_wake_up_in_turn() {
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    let now = Utc::now();
    let secs = chrono::Duration::seconds;
    files.add(decision(root.path(), "first", None, now).keeping_at(now + secs(3))).unwrap();
    files.add(decision(root.path(), "second", None, now).keeping_at(now + secs(8))).unwrap();
    files.add(decision(root.path(), "waiting", None, now)).unwrap();
    assert_eq!(files.load().next_wake(now), Some(now + secs(3)), "the start sets one timer, for the earliest chip");

    assert_eq!(files.keep_due(now + secs(3)).unwrap(), vec!["first".to_string()]);
    assert_eq!(files.load().next_wake(now + secs(3)), Some(now + secs(8)), "the next chip gets its wake-up from the one that kept");
    assert!(files.keep_due(now + secs(5)).unwrap().is_empty(), "a timer that woke early (the clock set back) keeps nothing");
    assert_eq!(files.load().next_wake(now + secs(5)), Some(now + secs(8)), "and it sets the same time again");

    assert_eq!(files.keep_due(now + secs(8)).unwrap(), vec!["second".to_string()]);
    assert_eq!(files.load().next_wake(now + secs(8)), None, "a recording that waits for the person needs no timer");
}

#[test]
fn a_chip_time_that_has_passed_is_tried_again_in_a_minute_not_straight_away() {
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    let now = Utc::now();
    // Kept would have removed it: still here at its time means keeping it failed just now (a full disk, say).
    files.add(decision(root.path(), "stuck", None, now).keeping_at(now - chrono::Duration::seconds(1))).unwrap();
    assert_eq!(files.load().next_wake(now), Some(now + chrono::Duration::minutes(1)));
}

#[test]
fn opening_a_recording_from_its_chip_stops_the_countdown() {
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    let now = Utc::now();
    files.add(decision(root.path(), "a", None, now).keeping_at(now + chrono::Duration::seconds(10))).unwrap();

    let opened = files.stop_countdown("a").unwrap();
    assert!(opened.waits());
    assert_eq!(opened.item().deadline_at, None);
    assert!(files.keep_due(now + chrono::Duration::minutes(1)).unwrap().is_empty(), "renaming it in the main window takes as long as it takes");
    assert_eq!(files.load().waiting(), 1);
    assert_eq!(files.stop_countdown("gone").unwrap_err().to_string(), pending::NOT_WAITING);
}

#[test]
fn a_waiting_recording_carries_the_callers_name_for_its_title() {
    let root = tempfile::tempdir().unwrap();
    let finished = finished_recording(root.path(), "c");
    let input = |name: Option<&str>| DecisionInput {
        auto: true,
        client_name: None,
        live_segments: vec![],
        live_provider: None,
        server_session_id: None,
        created_at: Utc::now(),
        language: None,
        language_marks: vec![],
        caller: Some(desktop_lib::net::models::CallerDto { name: name.map(str::to_string), number: None, source: Some("window_title".into()) }),
    };
    assert_eq!(PendingDecision::from_recording(&finished, input(Some(" Omar Khan "))).item().caller_name.as_deref(), Some("Omar Khan"));
    assert_eq!(PendingDecision::from_recording(&finished, input(Some("  "))).item().caller_name, None);
    assert_eq!(PendingDecision::from_recording(&finished, input(None)).item().caller_name, None);
}

#[test]
fn the_pill_names_the_caller_of_the_running_recording_only() {
    use desktop_lib::net::models::CallerDto;
    let callers = desktop_lib::of_each::OfEach::default();
    let noted = |name: &str| callers.set("ref-now", CallerDto { name: Some(name.into()), number: None, source: Some("window_title".into()) });
    assert_eq!(pending::running_caller_name(callers.of("ref-now")), None, "not known yet");
    noted(" Omar ");
    assert_eq!(pending::running_caller_name(callers.of("ref-now")).as_deref(), Some("Omar"));
    assert_eq!(pending::running_caller_name(callers.of("ref-next")), None, "noted for another recording");
    noted(" ");
    assert_eq!(pending::running_caller_name(callers.of("ref-now")), None);
}

#[test]
fn a_waiting_call_counts_its_own_screens() {
    use desktop_lib::screens::store::{ScreenKey, ScreenStore};
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    files.add(decision(root.path(), "a", None, Utc::now())).unwrap();
    files.add(decision(root.path(), "b", None, Utc::now() - chrono::Duration::minutes(1))).unwrap();
    let store = ScreenStore::in_dir(root.path());
    let key = ScreenKey::from_bytes(&[7; 32]);
    for at in [1_000, 2_000, 3_000] {
        store.add("ref-a", &key, format!("webp {at}").as_bytes(), at, 1920, 1080, "change", Utc::now()).unwrap();
    }
    let loaded = files.load();
    assert_eq!(loaded.find("a").unwrap().item_with_screens(&store).screens, 3, "\"3 screens\" on the after-call card");
    let listed: Vec<(String, usize)> = loaded.ui_items_with_screens(&store).into_iter().map(|i| (i.id, i.screens)).collect();
    assert_eq!(listed, vec![("a".to_string(), 3), ("b".to_string(), 0)]);
    let json = serde_json::to_value(loaded.find("a").unwrap().item_with_screens(&store)).unwrap();
    assert_eq!(json["screens"], 3);
}

#[test]
fn rename_trims_and_limits_the_title() {
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    files
        .add(decision(root.path(), "a", None, Utc::now()))
        .unwrap();

    assert_eq!(
        files
            .rename("a", "  Budget call  ")
            .unwrap()
            .title
            .as_deref(),
        Some("Budget call")
    );
    assert_eq!(files.rename("a", "   ").unwrap().title, None);
    assert_eq!(
        files.rename("a", &"x".repeat(201)).unwrap_err().to_string(),
        pending::TITLE_TOO_LONG
    );
}

// ---- tray --------------------------------------------------------------------------------------------------------

#[test]
fn a_recording_always_wins_the_tray_then_attention_then_uploading() {
    assert_eq!(
        tray_state(true, false, 3, 2, true, true),
        TrayState::Recording
    );
    assert_eq!(tray_state(true, true, 3, 2, true, true), TrayState::Paused);
    assert_eq!(
        tray_state(false, false, 1, 0, false, true),
        TrayState::Attention
    );
    assert_eq!(
        tray_state(false, false, 0, 1, false, true),
        TrayState::Attention
    );
    assert_eq!(
        tray_state(false, false, 0, 0, true, true),
        TrayState::Attention
    );
    assert_eq!(
        tray_state(false, false, 0, 0, false, true),
        TrayState::Uploading
    );
    assert_eq!(
        tray_state(false, false, 0, 0, false, false),
        TrayState::Idle
    );
}

// ---- streaming usage ---------------------------------------------------------------------------------------------

#[test]
fn the_billed_streaming_seconds_come_from_assemblyai_termination() {
    assert_eq!(
        assemblyai_session_seconds(
            r#"{"type":"Termination","audio_duration_seconds":40,"session_duration_seconds":42}"#
        ),
        Some(42)
    );
    assert_eq!(
        assemblyai_session_seconds(r#"{"type":"Termination","session_duration_seconds":41.2}"#),
        Some(42)
    );
    assert_eq!(
        assemblyai_session_seconds(r#"{"type":"Turn","session_duration_seconds":42}"#),
        None
    );
    assert_eq!(assemblyai_session_seconds("not json"), None);
}

// ---- skipped calls (v1.5) ----------------------------------------------------------------------------------------

#[test]
fn a_skipped_call_waits_a_day_and_is_restored_once_into_the_upload_queue() {
    let root = tempfile::tempdir().unwrap();
    let files = SkippedFiles::in_dir(root.path());
    let now = Utc::now();
    let mut short = decision(root.path(), "short", Some("01SESSIONAAAAAAAAAAAAAAAAA"), now);
    assert_eq!(short.take_server_session().as_deref(), Some("01SESSIONAAAAAAAAAAAAAAAAA"), "its captions session is deleted at once");
    files.add(SkippedCall { decision: short, reason: SkipReason::TooShort, skipped_at: now }).unwrap();
    let an_hour_ago = now - chrono::Duration::hours(1);
    files.add(SkippedCall { decision: decision(root.path(), "silent", None, an_hour_ago), reason: SkipReason::NoSpeech, skipped_at: an_hour_ago }).unwrap();

    let items = files.load().ui_items(now);
    assert_eq!(items.iter().map(|i| i.id.as_str()).collect::<Vec<_>>(), ["short", "silent"], "newest first");
    assert_eq!(items[0].reason, SkipReason::TooShort);
    assert_eq!(items[0].expires_at, (now + chrono::Duration::hours(24)).to_rfc3339());
    assert_eq!((items[0].source_app.as_str(), items[0].duration_ms), ("whatsapp", 90_000));
    assert!(UploadQueue::load(&files.uploads).items.is_empty(), "nothing is uploaded");
    assert!(DecisionFiles::in_dir(root.path()).load().items.is_empty(), "nothing waits for a decision");

    let upload = files.restore("short", now).unwrap();
    assert_eq!(upload.server_session(), None, "a restored call opens a new session");
    assert_eq!(UploadQueue::load(&files.uploads).items.len(), 1);
    assert!(root.path().join("recordings/short/recording.flac").exists(), "its audio stays for the upload");
    assert_eq!(files.restore("short", now).unwrap_err().to_string(), skipped::NOT_SKIPPED);
    assert_eq!(UploadQueue::load(&files.uploads).items.len(), 1, "restored once");
    assert_eq!(files.load().items.iter().map(|c| c.decision.id.as_str()).collect::<Vec<_>>(), ["silent"]);
}

#[test]
fn skipped_calls_are_deleted_with_their_files_after_24_hours() {
    let root = tempfile::tempdir().unwrap();
    let files = SkippedFiles::in_dir(root.path());
    let now = Utc::now();
    let yesterday = now - chrono::Duration::hours(25);
    files.add(SkippedCall { decision: decision(root.path(), "old", None, yesterday), reason: SkipReason::TooShort, skipped_at: yesterday }).unwrap();
    files.add(SkippedCall { decision: decision(root.path(), "new", None, now), reason: SkipReason::NoSpeech, skipped_at: now }).unwrap();

    assert_eq!(files.load().ui_items(now).iter().map(|i| i.id.as_str()).collect::<Vec<_>>(), ["new"], "an expired call is no longer offered");
    assert_eq!(files.restore("old", now).unwrap_err().to_string(), skipped::NOT_SKIPPED, "nor restored");
    assert_eq!(files.purge(now).unwrap(), vec!["old".to_string()]);
    assert!(!root.path().join("recordings/old").exists(), "its files are gone");
    assert!(root.path().join("recordings/new/recording.flac").exists());
    assert!(files.purge(now).unwrap().is_empty());
    assert_eq!(files.purge(now + chrono::Duration::hours(24)).unwrap(), vec!["new".to_string()]);
    assert!(files.load().items.is_empty());
    assert!(UploadQueue::load(&files.uploads).items.is_empty(), "nothing was ever uploaded");
}

// ---- the call choice: chosen now, applied after its Undo time --------------------------------------------------------

#[test]
fn a_choice_waits_for_its_undo_time_and_undo_brings_the_card_back_for_all_three() {
    use desktop_lib::after_call::CallChoice;
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    let now = Utc::now();
    let card = now + chrono::Duration::seconds(pending::CHIP_SECONDS);
    let applied = now + chrono::Duration::seconds(5);
    for choice in [CallChoice::Transcribe, CallChoice::Audio, CallChoice::Delete] {
        files.add(decision(root.path(), "a", Some("01SESSIONAAAAAAAAAAAAAAAAA"), now).keeping_at(card)).unwrap();
        let chosen = files.choose("a", choice, applied).unwrap();
        assert_eq!(chosen.chosen(), Some(choice));
        // Within the 5 s nothing is uploaded or deleted.
        assert!(files.keep_due(now + chrono::Duration::seconds(4)).unwrap().is_empty(), "{choice:?}: not kept yet");
        assert!(files.discard_due(now + chrono::Duration::seconds(4)).0.is_empty(), "{choice:?}: not deleted yet");
        assert!(UploadQueue::load(&files.uploads).items.is_empty());
        assert!(root.path().join("recordings/a/recording.flac").exists());
        // Undo: back on its card, counting again, every file and the server session there.
        let again = now + chrono::Duration::seconds(12);
        let back = files.ask_again("a", again).unwrap();
        assert_eq!((back.chosen(), back.keep_at(), back.discarding()), (None, Some(again), false), "{choice:?}");
        assert!(DiscardQueue::load(&files.discards).items.is_empty(), "{choice:?}: no server delete queued");
        // The next choice starts from a fresh call.
        files.discard("a").unwrap();
        let _ = std::fs::remove_file(&files.discards);
    }
}

#[test]
fn each_choice_is_applied_when_its_time_is_over() {
    use desktop_lib::after_call::CallChoice;
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    let now = Utc::now();
    let card = now + chrono::Duration::seconds(pending::CHIP_SECONDS);
    let applied = now + chrono::Duration::seconds(5);
    for id in ["t", "a", "d"] {
        files.add(decision(root.path(), id, None, now).keeping_at(card)).unwrap();
    }
    files.choose("t", CallChoice::Transcribe, applied).unwrap();
    files.choose("a", CallChoice::Audio, applied).unwrap();
    files.discard_later("d", applied).unwrap();
    let mut kept = files.keep_due(applied).unwrap();
    kept.sort();
    assert_eq!(kept, ["a", "t"]);
    let queued: Vec<(String, bool)> = UploadQueue::load(&files.uploads).items.iter().map(|i| (i.client_ref.clone(), i.transcribe)).collect();
    assert!(queued.contains(&("ref-t".to_string(), true)) && queued.contains(&("ref-a".to_string(), false)), "Transcribe is transcribed, Save audio only is not: {queued:?}");
    let (gone, failed) = files.discard_due(applied);
    assert!(failed.is_empty());
    assert_eq!(gone.iter().map(|d| d.id.as_str()).collect::<Vec<_>>(), ["d"]);
    assert!(!root.path().join("recordings/d").exists(), "Delete: its files are gone");
    assert_eq!(files.ask_again("t", card).unwrap_err().to_string(), pending::NOT_WAITING, "too late to undo once applied");
}

#[test]
fn eight_seconds_with_no_choice_save_the_audio_only_after_its_confirmation() {
    use desktop_lib::after_call::CallChoice;
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    let now = Utc::now();
    let card = now + chrono::Duration::seconds(pending::CHIP_SECONDS);
    files.add(decision(root.path(), "a", None, now).keeping_at(card)).unwrap();
    let confirm = card + chrono::Duration::seconds(5);
    assert!(!files.time_out_card("a", now + chrono::Duration::seconds(7), confirm).unwrap(), "still counting");
    assert!(files.time_out_card("a", card, confirm).unwrap(), "8 s: Saved as audio, with Transcribe and Undo");
    assert_eq!(files.load().find("a").unwrap().chosen(), Some(CallChoice::Audio));
    assert!(!files.time_out_card("a", confirm, confirm).unwrap(), "once only");
    assert!(files.keep_due(card).unwrap().is_empty(), "not saved while its Undo shows");
    assert_eq!(files.keep_due(confirm).unwrap(), ["a"]);
    assert!(!UploadQueue::load(&files.uploads).items[0].transcribe, "audio only");
    // Transcribe on "Saved as audio" in time: transcribed instead.
    files.add(decision(root.path(), "b", None, now).keeping_at(card)).unwrap();
    files.time_out_card("b", card, confirm).unwrap();
    files.choose("b", CallChoice::Transcribe, confirm).unwrap();
    assert_eq!(files.keep_due(confirm).unwrap(), ["b"]);
    assert!(UploadQueue::load(&files.uploads).items.iter().any(|i| i.client_ref == "ref-b" && i.transcribe));
}

#[test]
fn the_waiting_lists_delete_waits_for_its_undo_and_undo_puts_it_back_in_the_list() {
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    let now = Utc::now();
    for id in ["a", "b"] {
        files.add(decision(root.path(), id, None, now)).unwrap();
    }
    let at = now + chrono::Duration::seconds(7);
    files.discard_later("a", at).unwrap();
    files.discard_later("b", at).unwrap();
    assert!(files.load().ui_items().is_empty(), "both leave the list at once");
    assert!(files.discard_due(now + chrono::Duration::seconds(6)).0.is_empty(), "nothing goes while Undo shows");
    let back = files.restore_waiting("a").unwrap();
    assert!(back.waits(), "a waits in the list again");
    assert_eq!(files.load().ui_items().iter().map(|i| i.id.as_str()).collect::<Vec<_>>(), ["a"]);
    let (gone, _) = files.discard_due(at);
    assert_eq!(gone.iter().map(|d| d.id.as_str()).collect::<Vec<_>>(), ["b"], "only b, once its time is over");
    assert_eq!(files.restore_waiting("b").unwrap_err().to_string(), pending::NOT_WAITING, "too late for b");
    assert!(root.path().join("recordings/a/recording.flac").exists());
}

#[test]
fn a_grouped_delete_paused_under_a_reopened_card_is_not_applied_at_the_groups_time() {
    use desktop_lib::after_call::CallChoice;
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    let now = Utc::now();
    let group_time = now + chrono::Duration::seconds(10);
    files.add(decision(root.path(), "del", None, now)).unwrap();
    files.add(decision(root.path(), "aud", None, now)).unwrap();
    files.discard_later("del", group_time).unwrap();
    files.choose("aud", CallChoice::Audio, group_time).unwrap();
    // Undo on the Audio row: its card is back for 8 s, and the Delete under it waits past the card and its group.
    let card = now + chrono::Duration::seconds(pending::CHIP_SECONDS);
    files.ask_again("aud", card).unwrap();
    let paused = card + chrono::Duration::seconds(9);
    files.discard_later("del", paused).unwrap();
    assert!(files.discard_due(group_time).0.is_empty(), "not at the group's old time: its row is still on screen");
    assert!(root.path().join("recordings/del/recording.flac").exists());
    // Its Undo still finds it, until its paused time.
    assert!(files.restore_waiting("del").is_ok());
}

#[test]
fn a_delete_pending_at_quit_is_back_in_the_waiting_list_at_start_not_deleted() {
    use desktop_lib::after_call::CallChoice;
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    let now = Utc::now();
    // Before the quit: Delete chosen on the card (pending its Undo), Transcribe and Save audio only chosen on others.
    files.add(decision(root.path(), "del", Some("01SESSIONAAAAAAAAAAAAAAAAA"), now).chosen_at(CallChoice::Delete, now + chrono::Duration::seconds(7))).unwrap();
    files.add(decision(root.path(), "tr", None, now).chosen_at(CallChoice::Transcribe, now + chrono::Duration::seconds(5))).unwrap();
    files.add(decision(root.path(), "au", None, now).chosen_at(CallChoice::Audio, now + chrono::Duration::seconds(5))).unwrap();
    // The app quits; it starts again a minute later.
    let start = now + chrono::Duration::minutes(1);
    let kept = files.keep_due(start).unwrap();
    assert_eq!(kept.len(), 2, "Transcribe and Save audio only are applied as before: {kept:?}");
    assert_eq!(files.restore_unapplied_deletes().unwrap(), ["del"]);
    let back = files.load();
    let del = back.find("del").expect("still here");
    assert!(del.waits() && del.chosen().is_none(), "in the waiting list, for Transcribe, Save audio only or Delete");
    assert!(del.item().restored_delete, "its row says it was deleted just before EchoLedger closed");
    assert!(!back.find("tr").is_some_and(|d| d.item().restored_delete), "only that one");
    assert_eq!(back.ui_items().iter().map(|i| i.id.as_str()).collect::<Vec<_>>(), ["del"]);
    assert!(files.discard_due(start + chrono::Duration::days(1)).0.is_empty(), "nothing deletes it by itself");
    assert!(root.path().join("recordings/del/recording.flac").exists(), "its audio is whole");
    assert!(DiscardQueue::load(&files.discards).items.is_empty(), "and its server session is not queued for deletion");
    let queued: Vec<(String, bool)> = UploadQueue::load(&files.uploads).items.iter().map(|i| (i.client_ref.clone(), i.transcribe)).collect();
    assert!(queued.contains(&("ref-tr".to_string(), true)) && queued.contains(&("ref-au".to_string(), false)));
    assert!(files.restore_unapplied_deletes().unwrap().is_empty(), "once");
}

// ---- the other side's frames, for the 3-second check (2.0.6) ---------------------------------------------------------

#[test]
fn the_recorder_counts_what_the_other_side_delivered_and_whether_it_was_more_than_digital_silence() {
    use desktop_lib::audio::{RecorderLink, recorder_loop};
    let dir = tempfile::tempdir().unwrap();
    let recorder = Recorder::create(dir.path(), false).unwrap();
    let link = RecorderLink::default();
    let (tx, rx) = std::sync::mpsc::channel();
    // The microphone hears sound; the tap delivers nothing for a while (macOS holding it back).
    for chunk in tone(Channel::Mic, 0.0, 1.0) {
        tx.send(chunk).unwrap();
    }
    let silent = AudioChunk { channel: Channel::System, samples: vec![0.0; 1_600], ts_ns: Some(1_000_000_000), discontinuity: false };
    tx.send(silent).unwrap();
    let watched = link.clone();
    let worker = std::thread::spawn(move || recorder_loop(recorder, rx, &watched));
    let until = Instant::now() + Duration::from_secs(5);
    while link.system_frames.load(std::sync::atomic::Ordering::Relaxed) < 1_600 && Instant::now() < until {
        std::thread::sleep(Duration::from_millis(10));
    }
    assert_eq!(link.system_frames.load(std::sync::atomic::Ordering::Relaxed), 1_600, "digital silence is frames");
    assert!(link.system_signal.lock().unwrap().is_none(), "but no signal");
    assert!(link.mic_heard.lock().unwrap().is_some());
    for chunk in tone(Channel::System, 1.1, 0.5) {
        tx.send(chunk).unwrap();
    }
    drop(tx);
    let output = worker.join().unwrap().unwrap();
    assert!(link.system_signal.lock().unwrap().is_some(), "the other side heard");
    assert_eq!(link.system_frames.load(std::sync::atomic::Ordering::Relaxed), 1_600 + 5 * 1_600);
    assert!(output.duration_ms >= 1_000);
}

#[test]
fn a_contact_s_dont_record_stops_and_deletes_with_nothing_queued_but_its_deletion() {
    // Contract 2.0.0-w, decisions 25 and 29: on the desktop a contact is known only once the call's window names
    // it, so the recording stops then and what was written goes: its folder, and its server sessions, deleted and erased
    // from the Trash. No decision, upload or end of the call is written.
    use desktop_lib::call_rules;
    use desktop_lib::net::sync::paths;
    use desktop_lib::net::uploader::{EndQueue, PurgeSet, with_purges};
    let data = tempfile::tempdir().unwrap();
    let recording = |name: &str| {
        let dir = paths::recordings(data.path()).join(name);
        std::fs::create_dir_all(&dir).unwrap();
        for file in ["mic.wav", "system.wav", "recording.flac"] {
            std::fs::write(dir.join(file), vec![1u8; 4096]).unwrap();
        }
        dir
    };
    let lock = std::sync::Mutex::new(());
    let dir = recording("rec-ahmed");
    // The account signed in here is the recording's (a switch during it: tests/uploader_flow.rs).
    let here = || desktop_lib::owner::DeleteFor::Here;
    call_rules::drop_recording(data.path(), &dir, &["s-1".to_string(), "s-late".to_string()], &lock, here).unwrap();
    assert!(!dir.exists());
    assert!(std::fs::read_dir(paths::recordings(data.path())).unwrap().next().is_none(), "no marker is left either");
    assert_eq!(DiscardQueue::load(&paths::discards(data.path())).items, ["s-1", "s-late"]);
    let purges = PurgeSet::load(&paths::purges(data.path()));
    assert!(purges.contains("s-1") && purges.contains("s-late"), "erased from the Trash too, never only deleted");
    assert!(DecisionFiles::in_dir(data.path()).load().items.is_empty(), "nothing asks");
    assert!(UploadQueue::load(&paths::uploads(data.path())).items.is_empty(), "nothing is uploaded");
    let ends: EndQueue = std::fs::read(paths::ends(data.path())).ok().and_then(|b| serde_json::from_slice(&b).ok()).unwrap_or_default();
    assert!(ends.items.is_empty(), "no end of the call");

    // Safe across a crash: the first step (marked, queued) comes before the recording stops, so a crash after it
    // deletes the folder at the next start instead of offering it back.
    let crashed = recording("rec-crashed");
    call_rules::mark_dropped(data.path(), &crashed, &["s-2".to_string()], &lock, here).unwrap();
    assert!(crashed.exists());
    let start = desktop_lib::recovery::recover(data.path(), Utc::now() + chrono::Duration::minutes(5), &std::sync::Mutex::new(()));
    assert_eq!(start.removed, ["rec-crashed"]);
    assert!(start.recovered.is_empty() && !crashed.exists());
    assert!(DiscardQueue::load(&paths::discards(data.path())).items.contains(&"s-2".to_string()));
    // A purge whose discard a crash kept out of the queue is deleted all the same.
    let only_purge = PurgeSet::load(&paths::purges(data.path()));
    assert_eq!(with_purges(vec!["s-1".into()], &only_purge, &Default::default()), ["s-1", "s-late", "s-2"]);

    // One neutral notice, the contact's name never in it (a system notification can show in a screen share); never
    // "not recorded", as it was, for a moment.
    assert!(call_rules::STOPPED_TEXT.starts_with("Stopped and deleted"));
    assert!(!call_rules::STOPPED_TEXT.to_lowercase().contains("not recorded") && !call_rules::STOPPED_TEXT.contains(":name"));

    // The steps that need the running app, in their order: marked and queued first; then Live Assist's session is taken
    // (nothing more of the call goes to it, never its unsent turns); then Live Translate and the capture with its
    // captions stop; what was written goes, with the one notice.
    let actions = include_str!("../src/actions.rs");
    let body = |start: &str| {
        let from = &actions[actions.find(start).unwrap_or_else(|| panic!("{start}"))..];
        from[..from.find("\n}\n").unwrap()].to_string()
    };
    let stop = body("async fn stop_for_contact_rule(");
    let order = ["call_rules::mark_dropped(", "crate::assist::live::end_without_last_turns(app, Some(client_ref.as_str()));", "crate::translate::stop(app);", "end_capture(app).await", "drop_for_rule(app,"];
    let at: Vec<usize> = order.iter().map(|step| stop.find(step).unwrap_or_else(|| panic!("{step}"))).collect();
    assert!(at.windows(2).all(|w| w[0] < w[1]), "{stop}");
    for never in ["decide_finished(", "enqueue_upload", "queue_call_end", "note_call_end", "refusal::say", "assist::live::end(app)"] {
        assert!(!stop.contains(never), "{never}: nothing is kept or sent, and the notice is said once");
    }
    let live = include_str!("../src/assist/live.rs");
    // Not async: nothing waits on the server before the recording stops.
    let part = |start: &str| {
        let from = &live[live.find(start).unwrap_or_else(|| panic!("{start}"))..];
        from[..from.find("\n}\n").unwrap()].to_string()
    };
    // It takes the session, then ends what it took (end_taken_without_last_turns, shared with Stop and delete).
    let quiet = part("pub fn end_without_last_turns(app: &AppHandle, recording: Option<&str>) {") + &part("fn end_taken_without_last_turns(");
    let quiet = quiet.as_str();
    assert!(quiet.contains("assist_end(") && !quiet.contains("send_last_turns") && !quiet.contains("stop_recording"), "{quiet}");
    // Taken at once, the card closed before anything can fail (no server), and only the end sent, in the background.
    let at = |step: &str| quiet.find(step).unwrap_or_else(|| panic!("{step}"));
    // Only a call's session: a practice open beside the call goes on.
    assert!(at(".assist.take_call(recording)") < at("lifecycle::hide(app, WINDOW, \"assist\")"));
    // The server is told in the background (once more if it could not be at first: live::end_on_server).
    assert!(at("lifecycle::hide(app, WINDOW, \"assist\")") < at("tauri::async_runtime::spawn("));
    assert!(at("tauri::async_runtime::spawn(") < at("assist_end(") && at("assist_end(") < at("end_on_server("));
    let drop = body("fn drop_for_rule(");
    assert_eq!(drop.matches("refusal::say(").count(), 1);
    assert!(drop.contains("call_rules::drop_recording(") && drop.contains("STOPPED_TEXT"));
}

/// The small after-call card (UX-12): the mouse over it moves the card's own deadline, and only a card still counting
/// with no choice made.
#[test]
fn a_card_under_the_mouse_keeps_itself_at_a_later_time_only_while_it_still_asks() {
    let root = tempfile::tempdir().unwrap();
    let files = DecisionFiles::in_dir(root.path());
    let now = Utc::now();
    let card = now + chrono::Duration::seconds(pending::CHIP_SECONDS);
    files.add(decision(root.path(), "a", None, now).keeping_at(card)).unwrap();
    let held = now + chrono::Duration::seconds(60);
    assert!(files.hold_card("a", held).unwrap(), "a card counting with no choice is held");
    assert_eq!(files.load().find("a").and_then(PendingDecision::keep_at), Some(held));
    let back = now + chrono::Duration::seconds(5);
    assert!(files.hold_card("a", back).unwrap(), "and let go: it counts on from what it had");
    assert_eq!(files.load().find("a").and_then(PendingDecision::keep_at), Some(back));
    // Answered (Transcribe), or on its way out (Delete): never held, never moved.
    files.add(decision(root.path(), "b", None, now).keeping_at(card)).unwrap();
    files.choose("b", desktop_lib::after_call::CallChoice::Transcribe, now + chrono::Duration::seconds(5)).unwrap();
    assert!(!files.hold_card("b", held).unwrap(), "answered");
    files.add(decision(root.path(), "c", None, now).keeping_at(card)).unwrap();
    files.discard_later("c", now + chrono::Duration::seconds(10)).unwrap();
    assert!(!files.hold_card("c", held).unwrap(), "deleted, its Undo showing");
    // No card at all (a call waiting in the list), or none by that id.
    files.add(decision(root.path(), "d", None, now)).unwrap();
    assert!(!files.hold_card("d", held).unwrap(), "no card counts for it");
    assert!(!files.hold_card("gone", held).unwrap());
    assert_eq!(files.load().find("d").and_then(PendingDecision::keep_at), None);
}

/// A grouped card with a Delete, a Transcribe and an audio call, and Undo pressed on the audio one at `now` (as
/// `actions::call_undo` does): its card asks again for 8 s with the other two under it. Returns the card's time.
fn reopened_over_rows(root: &Path, now: chrono::DateTime<Utc>) -> (DecisionFiles, desktop_lib::after_call::Surfaces, chrono::DateTime<Utc>) {
    use desktop_lib::after_call::{CallChoice, CallDone, Surfaces, rows_after};
    let files = DecisionFiles::in_dir(root);
    let group = now + chrono::Duration::seconds(5);
    let mut calls = Vec::new();
    for (id, choice) in [("del", CallChoice::Delete), ("tr", CallChoice::Transcribe), ("aud", CallChoice::Audio)] {
        let call = decision(root, id, None, now);
        calls.push(CallDone::of(&call, choice, now));
        files.add(call.chosen_at(choice, group)).unwrap();
    }
    let mut surfaces = Surfaces::default();
    surfaces.group_with(calls, Instant::now());
    let card = now + chrono::Duration::seconds(pending::CHIP_SECONDS);
    files.ask_again("aud", card).unwrap();
    surfaces.ask_again("aud", |_| None, Instant::now());
    let paused = card + rows_after();
    files.discard_later("del", paused + chrono::Duration::seconds(2)).unwrap();
    files.choose("tr", CallChoice::Transcribe, paused).unwrap();
    (files, surfaces, card)
}

/// The mouse or the menu on the card (`over`) or off it at `now`, as `actions::card_hover` does; the card's new time.
fn hold(files: &DecisionFiles, surfaces: &mut desktop_lib::after_call::Surfaces, hover: &mut desktop_lib::after_call_card::Hover, over: bool, now: chrono::DateTime<Utc>) -> chrono::DateTime<Utc> {
    let id = surfaces.card().unwrap().to_string();
    let keep_at = files.load().find(&id).and_then(PendingDecision::keep_at);
    let at = hover.deadline(&id, over, keep_at, now).unwrap();
    let rows: Vec<String> = surfaces.held().iter().map(|row| row.id.clone()).collect();
    let held = files.hold_card_and_rows(&id, at, &rows, over).unwrap().unwrap();
    surfaces.move_held(&id, &held);
    at
}

#[test]
fn a_delete_under_a_held_card_keeps_its_files_and_its_undo_and_goes_at_its_new_time_once_let_go() {
    let root = tempfile::tempdir().unwrap();
    let recording = root.path().join("recordings/del/recording.flac");
    let now = Utc::now();
    let after = |seconds: i64| now + chrono::Duration::seconds(seconds);
    let (files, mut surfaces, card) = reopened_over_rows(root.path(), now);
    assert_eq!(card, after(8));
    let mut hover = desktop_lib::after_call_card::Hover::default();
    // 3 s in, 5 s left: the menu opens. The rows were to go at 17 s, the Delete's files at 19 s.
    assert_eq!(hold(&files, &mut surfaces, &mut hover, true, after(3)), after(63));
    for seconds in [17, 19, 20, 40] {
        assert!(files.keep_due(after(seconds)).unwrap().is_empty(), "{seconds} s: no row is applied under the held card");
        let (gone, failed) = files.discard_due(after(seconds));
        assert!(gone.is_empty() && failed.is_empty() && recording.exists(), "{seconds} s: its Undo is on screen, its files are there");
    }
    assert_eq!(surfaces.held().iter().map(|row| (row.id.as_str(), row.until.clone())).collect::<Vec<_>>(), [("del", after(72).to_rfc3339()), ("tr", after(72).to_rfc3339())]);
    // Let go at 40 s: the card counts its 5 s again, and the rows go 9 s after it, later than they were to before the hold.
    assert_eq!(hold(&files, &mut surfaces, &mut hover, false, after(40)), after(45));
    assert!(surfaces.held().iter().all(|row| row.until == after(54).to_rfc3339()));
    assert_eq!(files.keep_due(after(53)).unwrap(), ["aud"], "the card's own call only");
    assert!(files.discard_due(after(55)).0.is_empty() && recording.exists());
    assert_eq!(files.keep_due(after(54)).unwrap(), ["tr"]);
    let (gone, failed) = files.discard_due(after(56));
    assert_eq!(gone.iter().map(|d| d.id.as_str()).collect::<Vec<_>>(), ["del"], "applied at the new time");
    assert!(failed.is_empty() && !recording.exists());

    // The same held card, and Undo on the Delete long past its old time: it works, and the recording stays.
    let root = tempfile::tempdir().unwrap();
    let (files, mut surfaces, _) = reopened_over_rows(root.path(), now);
    hold(&files, &mut surfaces, &mut Default::default(), true, after(3));
    assert!(files.discard_due(after(30)).0.is_empty());
    assert!(surfaces.listed("del", Instant::now()).is_some());
    files.ask_again("del", after(38)).unwrap();
    assert!(files.discard_due(after(600)).0.is_empty());
    assert!(root.path().join("recordings/del/recording.flac").exists());
}

#[test]
fn the_rows_under_a_card_held_to_its_60_seconds_outlast_it() {
    let root = tempfile::tempdir().unwrap();
    let recording = root.path().join("recordings/del/recording.flac");
    let now = Utc::now();
    let after = |seconds: i64| now + chrono::Duration::seconds(seconds);
    let (files, mut surfaces, _) = reopened_over_rows(root.path(), now);
    let mut hover = desktop_lib::after_call_card::Hover::default();
    assert_eq!(hold(&files, &mut surfaces, &mut hover, true, now), after(60));
    assert_eq!(hover.deadline("aud", true, Some(after(60)), after(50)), None, "still held: never longer than its 60 s");
    assert!(!files.time_out_card("aud", after(59), after(67)).unwrap());
    // Its time is over with the menu still open: saved as audio, and its rows come back as the grouped card.
    assert!(files.time_out_card("aud", after(60), after(68)).unwrap());
    let rows = surfaces.clear_card("aud").unwrap();
    assert_eq!(rows.iter().map(|row| row.id.as_str()).collect::<Vec<_>>(), ["del", "tr"]);
    // Until the grouped card has given them their time (8 s) and past it, nothing was applied.
    assert!(files.keep_due(after(67)).unwrap().is_empty());
    for seconds in [60, 68, 70] {
        assert!(files.discard_due(after(seconds)).0.is_empty() && recording.exists(), "{seconds} s");
    }
    assert_eq!(files.discard_due(after(71)).0.len(), 1, "and then it is, never kept for ever");
}

#[test]
fn a_hold_moves_only_the_rows_under_that_card_that_still_wait_and_never_to_a_sooner_time() {
    use desktop_lib::after_call::CallChoice;
    let root = tempfile::tempdir().unwrap();
    let now = Utc::now();
    let after = |seconds: i64| now + chrono::Duration::seconds(seconds);
    let (files, _, card) = reopened_over_rows(root.path(), now);
    // Not under the card: another Delete. Under it: one applied already, one that waits longer, one opened meanwhile.
    files.add(decision(root.path(), "other", None, now).chosen_at(CallChoice::Delete, after(19))).unwrap();
    files.add(decision(root.path(), "long", None, now).chosen_at(CallChoice::Delete, after(300))).unwrap();
    files.add(decision(root.path(), "open", None, now)).unwrap();
    let rows = ["del", "applied", "long", "open", "aud"].map(String::from);
    let held = files.hold_card_and_rows("aud", after(60), &rows, true).unwrap().unwrap();
    assert_eq!(held.moved, [("del".to_string(), after(69)), ("long".to_string(), after(298))], "later only");
    assert_eq!(held.gone, ["applied"]);
    let store = files.load();
    assert_eq!(store.find("aud").map(|d| (d.keep_at(), d.chosen())), Some((Some(after(60)), None)), "the card still asks");
    assert_eq!(store.find("open").map(|d| (d.keep_at(), d.chosen(), d.discarding())), Some((None, None, false)), "no choice waits: left alone");
    assert_eq!(files.discard_due(after(70)).0.iter().map(|d| d.id.as_str()).collect::<Vec<_>>(), ["other"], "not under this card: at its own time");
    // The card answered meanwhile: neither it nor its rows move.
    files.choose("aud", CallChoice::Audio, card).unwrap();
    assert_eq!(files.hold_card_and_rows("aud", after(500), &rows, true).unwrap(), None);
    assert_eq!(files.discard_due(after(71)).0.iter().map(|d| d.id.as_str()).collect::<Vec<_>>(), ["del"]);
}
