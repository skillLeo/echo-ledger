//! "Listen again" on an older line (`madad::piece`, `madad::link`): what leaves this computer for one press, and what never
//! does. The recording is a file of the test's own, and each of its samples says at which millisecond it stands, so every
//! sample that goes can be asked where it comes from.

use std::sync::{Arc, Mutex, OnceLock};
use std::time::{Duration, Instant};

use desktop_lib::audio::sleep::{Reading, SleepClock};
use desktop_lib::hearing::sender::{Next, Sound, Talk};
use desktop_lib::madad::door::{FromRelay, Next as There, Order, Orders, queue};
use desktop_lib::madad::link::Way;
use desktop_lib::madad::piece::{AROUND_MS, MOST_MS, Own, Span, Times};
use madad_record::input::Relay;
use madad_record::keeper::Now;
use madad_record::output::{Job, Message, Out};
use madad_record::record::{Captions, Checks};
use madad_sound::frame::{is_piece, read, read_piece};
use madad_sound::{Format, Side};
use serde_json::{Value, json};
use tempfile::TempDir;

const MINUTE: u64 = 60_000;
/// The recording so far.
const LONG: u64 = 11 * MINUTE;
const NOW: u64 = 10 * MINUTE + 30_000;
const READY: &str = r#"{"type":"ready","call":"c_1","resumed":true,"rights":["ear2","again"],"sound":true,"piece":true}"#;

/// What the sample at this place of a file says. Never 0: that is the silence behind a line.
fn mark(side: Side, ms: u64) -> i16 {
    let of = (ms % 10_000) as i16 + 1;
    if side == Side::Me { -of } else { of }
}

/// A file as the recorder leaves it in the middle of a call: its head still says the length it had at the last flush.
fn recording(dir: &TempDir, side: Side, ms: u64) {
    static LONG_ONES: OnceLock<[Vec<u8>; 2]> = OnceLock::new();
    let file = dir.path().join(file_of(side));
    if ms == LONG {
        // Made once: 40 MB for each case would take most of the time of these tests.
        let both = LONG_ONES.get_or_init(|| [Side::Me, Side::Them].map(|side| recorded(side, LONG)));
        std::fs::write(file, &both[usize::from(side == Side::Them)]).unwrap();
    } else {
        std::fs::write(file, recorded(side, ms)).unwrap();
    }
}

fn file_of(side: Side) -> &'static str {
    if side == Side::Me { "mic.wav" } else { "system.wav" }
}

fn recorded(side: Side, ms: u64) -> Vec<u8> {
    let mut file = Vec::new();
    file.extend(b"RIFF\x24\0\0\0WAVEfmt \x10\0\0\0\x01\0\x01\0");
    file.extend([16_000u32.to_le_bytes(), 32_000u32.to_le_bytes()].concat());
    file.extend(b"\x02\0\x10\0data\0\0\0\0");
    file.extend((0..ms).flat_map(|ms| [mark(side, ms).to_le_bytes(); 16]).flatten());
    file
}

/// A call with its recording, and a relay that has been there from the start.
struct Stage {
    way: Way,
    orders: Orders,
    dir: TempDir,
    /// What the window was told: whether older lines can be heard again.
    said: Arc<Mutex<Vec<bool>>>,
}

impl Stage {
    fn new(format: Format) -> Self {
        let (dir, said) = (TempDir::new().unwrap(), Arc::<Mutex<Vec<bool>>>::default());
        recording(&dir, Side::Me, LONG);
        recording(&dir, Side::Them, LONG);
        let (door, orders) = queue();
        let can = {
            let said = said.clone();
            Box::new(move |can| said.lock().unwrap().push(can))
        };
        let way = Way::with_older("c_1".into(), door, Some(Own { folder: dir.path().into(), format, can }));
        Self { way, orders, dir, said }
    }

    /// Ready to be asked at [`NOW`]: the relay is there, and `them-1` was said ten minutes ago.
    fn asked_for() -> Self {
        let stage = Self::new(Format::Plain);
        stage.way.ready(READY);
        stage.give(0, state("live", "on", "on"));
        stage.give(34_000, line("them-1", 30_000, 33_000));
        stage.give(NOW, state("live", "on", "on"));
        stage.texts();
        stage.told();
        stage
    }

    fn give(&self, rec_ms: u64, out: Out) -> bool {
        self.way.give(Now { steady_ms: 0, rec_ms }, &out)
    }

    /// What the record was told since the last look.
    fn told(&self) -> Vec<Value> {
        let next = || match self.orders.next(Some(Duration::from_millis(1))) {
            There::Order(Order::Relay { says: FromRelay::Result(text), .. }) => Some(serde_json::from_str(&text).unwrap()),
            There::Order(Order::Relay { says: FromRelay::Is(relay), .. }) => Some(json!(if relay == Relay::Away { "away" } else { "there" })),
            _ => None,
        };
        std::iter::from_fn(next).collect()
    }

    fn texts(&self) -> Vec<Value> {
        std::iter::from_fn(|| self.way.take()).map(|text| serde_json::from_str(&text).unwrap()).collect()
    }

    /// Everything that goes until nothing came for a while, as the sender takes it: in its order.
    fn goes(&self) -> Vec<Gone> {
        self.goes_until(|_| false)
    }

    fn goes_until(&self, enough: impl Fn(&[Gone]) -> bool) -> Vec<Gone> {
        let (mut gone, mut since) = (Vec::new(), Instant::now());
        while since.elapsed() < Duration::from_millis(700) && !enough(&gone) {
            if self.way.next() == Next::Nothing {
                std::thread::sleep(Duration::from_millis(5));
                continue;
            }
            since = Instant::now();
            // The sender asks in this order.
            gone.push(match self.way.piece() {
                Some(sound) => Gone::Sound(sound.as_ref().to_vec()),
                None => Gone::Text(serde_json::from_str(&self.way.take().expect("something waits")).unwrap()),
            });
        }
        gone
    }
}

#[derive(Debug)]
enum Gone {
    Text(Value),
    Sound(Vec<u8>),
}

fn jobs(gone: &[Gone]) -> Vec<&Value> {
    gone.iter().filter_map(|gone| if let Gone::Text(text) = gone { Some(text).filter(|text| text["do"] == "listen_again") } else { None }).collect()
}

fn frames(gone: &[Gone]) -> Vec<&[u8]> {
    gone.iter().filter_map(|gone| if let Gone::Sound(bytes) = gone { Some(bytes.as_slice()) } else { None }).collect()
}

/// The samples of plain messages, which must follow each other from `start_ms` on.
fn samples(gone: &[Gone], side: Side, start_ms: u64) -> Vec<i16> {
    let mut at = start_ms;
    let mut all = Vec::new();
    for bytes in frames(gone) {
        let message = read_piece(bytes).unwrap();
        assert_eq!((message.side(), message.start_ms(), message.end_ms()), (side, at, at + 100));
        at += 100;
        all.extend(message.packets().flat_map(|packet| packet.as_chunks().0.iter().map(|two| i16::from_le_bytes(*two))));
    }
    all
}

/// Only sound of `side` from `from` to `to` is in there, all of it, and silence behind it.
fn assert_is(samples: &[i16], side: Side, from: u64, to: u64) {
    let long = ((to - from) * 16) as usize;
    assert!(samples.len() >= long + 320 && samples.len() < long + 320 + 1_600, "{} samples for {long}", samples.len());
    let wrong = samples[..long].iter().enumerate().find(|(n, sample)| **sample != mark(side, from + *n as u64 / 16));
    assert_eq!(wrong, None);
    assert!(samples[long..].iter().all(|sample| *sample == 0), "nothing of the recording stands behind {to}");
}

fn said(kind: &'static str, data: Value) -> Out {
    Out::Send(Message { seq: 1, kind, json: json!({"v": 1, "seq": 1, "type": kind, "call": "c_1", "at_ms": 0, "data": data}).to_string().into() })
}

fn state(moment: &str, captions: &str, checks: &str) -> Out {
    said("call.state", json!({"state": moment, "captions": captions, "checks": checks}))
}

const HEARD: &str = "I can pay fifty percent first.";

fn line(id: &str, start_ms: u64, end_ms: u64) -> Out {
    let side = id.split('-').next().unwrap();
    let words = json!({"text": HEARD, "from": "ear1"});
    said("line.final", json!({"line": {"id": id, "side": side, "n": 1, "rev": 3, "state": "clear", "start_ms": start_ms, "end_ms": end_ms, "lang": "en", "ears": 1,
        "heard": {"text": HEARD}, "shown": words, "facts": []}}))
}

fn again(line_id: &str, fact: u32, round: u32) -> Out {
    let side = line_id.split('-').next().unwrap();
    let id = format!("{line_id}/f{fact}");
    let fact = json!({"id": id, "kind": "percent", "value": 50, "state": "checking", "ears": 1, "tries": 0, "in_heard": [10, 23], "in_shown": [10, 23]});
    let data = json!({"line_id": line_id, "fact_id": id, "round": round, "side": side, "lang": "en", "sound": [31_000, 32_000], "shown": HEARD, "fact": fact});
    Out::Do(serde_json::from_value::<Job>(json!({"do": "listen_again", "data": data})).unwrap())
}

fn not_heard(line_id: &str, fact: u32, round: u32, why: &str) -> Value {
    json!({"in": "not_heard_again", "data": {"line_id": line_id, "fact_id": format!("{line_id}/f{fact}"), "round": round, "why": why}})
}

/// The relay gets the job as today, without a word of sound.
fn assert_as_it_is(stage: &Stage, why: &str) {
    let gone = stage.goes();
    let jobs = jobs(&gone);
    assert_eq!((jobs.len(), frames(&gone).len()), (1, 0), "{why}: {gone:?}");
    let data = jobs[0]["data"].as_object().unwrap();
    assert!(["piece", "heard", "start_ms", "end_ms"].iter().all(|field| !data.contains_key(*field)), "{why}");
}

// ---- what goes

#[test]
fn a_line_of_ten_minutes_ago_goes_with_its_margin_and_nothing_else_of_the_call() {
    let stage = Stage::asked_for();
    assert!(stage.give(NOW, again("them-1", 1, 2)));
    let gone = stage.goes();
    let jobs = jobs(&gone);
    assert!(matches!(gone[0], Gone::Text(_)) && jobs.len() == 1, "the job opens the door, so it goes first");
    let data = &jobs[0]["data"];
    assert_eq!((&jobs[0]["type"], &jobs[0]["call"], &jobs[0]["at_ms"]), (&json!("job"), &json!("c_1"), &json!(NOW)));
    let (from, to) = (30_000 - AROUND_MS, 33_000 + AROUND_MS);
    let count = (to - from + 20).div_ceil(100);
    assert_eq!(data["piece"], json!({"start_ms": from, "frames": count}));
    assert_eq!((&data["start_ms"], &data["end_ms"], &data["heard"], &data["lang"]), (&json!(30_000), &json!(33_000), &json!(HEARD), &json!("en")));
    // Everything a younger line's job has is there too.
    assert_eq!((&data["line_id"], &data["fact_id"], &data["round"], &data["shown"], &data["sound"]), (&json!("them-1"), &json!("them-1/f1"), &json!(2), &json!(HEARD), &json!([31_000, 32_000])));
    assert_eq!(frames(&gone).len() as u64, count);
    assert_is(&samples(&gone, Side::Them, from), Side::Them, from, to);
    assert_eq!((stage.told(), stage.way.next()), (vec![], Next::Nothing));
}

#[test]
fn our_users_own_line_comes_from_the_microphone() {
    let stage = Stage::asked_for();
    stage.give(NOW, line("me-1", 100_000, 101_000));
    stage.texts();
    stage.give(NOW, again("me-1", 1, 1));
    assert_is(&samples(&stage.goes(), Side::Me, 100_000 - AROUND_MS), Side::Me, 100_000 - AROUND_MS, 101_000 + AROUND_MS);
}

#[test]
fn one_microphone_that_hears_everybody_gives_nothing() {
    // Whose words these are nobody knows, so there is no side to send them for.
    let stage = Stage::asked_for();
    let press = |id: &str| {
        stage.give(NOW, line(id, 100_000, 101_000));
        stage.texts();
        stage.give(NOW, again(id, 1, 1));
    };
    press("both-1");
    assert_as_it_is(&stage, "both");
    // A side of a later version cannot even be said to the relay.
    press("crowd-1");
    assert_eq!(stage.goes().len(), 0);
}

#[test]
fn it_is_packed_like_the_sound_of_the_call_and_cannot_be_taken_for_it() {
    let stage = Stage::new(Format::Opus);
    stage.way.ready(READY);
    stage.give(0, state("live", "on", "on"));
    stage.give(34_000, line("them-1", 30_000, 33_000));
    stage.texts();
    stage.give(NOW, again("them-1", 1, 1));
    let gone = stage.goes();
    let frames = frames(&gone);
    assert_eq!(frames.len(), 67);
    for (n, bytes) in frames.iter().enumerate() {
        let message = read_piece(bytes).unwrap();
        assert_eq!((message.format(), message.start_ms(), message.packets().count()), (Format::Opus, 28_200 + n as u64 * 100, 5));
        assert!(bytes[0] == 0x11 && is_piece(bytes) && read(bytes).is_err(), "an older relay takes nothing of it");
    }
}

#[test]
fn a_line_that_is_still_in_the_relay_goes_without_sound() {
    let stage = Stage::asked_for();
    stage.give(NOW, line("them-2", NOW - 80_000, NOW - 78_000));
    stage.give(NOW, line("them-3", NOW - 80_001, NOW - 78_000));
    stage.texts();
    stage.give(NOW, again("them-2", 1, 1));
    assert_as_it_is(&stage, "80 seconds");
    stage.give(NOW, again("them-3", 1, 1));
    assert_eq!(jobs(&stage.goes())[0]["data"]["piece"]["start_ms"], NOW - 80_001 - AROUND_MS);
    // A line the record never finished is not known here.
    stage.give(NOW, again("them-9", 1, 1));
    assert_as_it_is(&stage, "no such line");
}

#[test]
fn a_relay_that_came_back_without_its_memory_gets_the_sound_of_a_young_line_too() {
    let stage = Stage::asked_for();
    stage.give(NOW, line("them-2", NOW - 20_000, NOW - 19_000));
    stage.way.lost();
    stage.way.ready(&READY.replace(r#""resumed":true"#, r#""resumed":false"#));
    stage.give(NOW, state("live", "on", "on"));
    stage.texts();
    stage.give(NOW, again("them-2", 1, 1));
    assert_is(&samples(&stage.goes(), Side::Them, NOW - 20_000 - AROUND_MS), Side::Them, NOW - 20_000 - AROUND_MS, NOW - 19_000 + AROUND_MS);
}

#[test]
fn a_relay_that_let_go_in_a_break_gets_the_sound_of_a_young_line_too() {
    // It keeps its sound for 8 seconds of a pause, and not at all when the checks go off.
    for (what, still, rests, with_sound) in [
        ("a short pause", state("paused", "on", "paused"), Duration::ZERO, false),
        ("a long pause", state("paused", "on", "paused"), Duration::from_millis(5_100), true),
        ("the checks were off", state("live", "on", "off"), Duration::ZERO, true),
    ] {
        let stage = Stage::asked_for();
        let young = (NOW - 20_000, NOW - 19_000);
        stage.give(NOW, line("them-2", young.0, young.1));
        stage.give(NOW, still);
        std::thread::sleep(rests);
        stage.give(NOW, state("live", "on", "on"));
        stage.texts();
        stage.give(NOW, again("them-2", 1, 1));
        if with_sound {
            let gone = stage.goes();
            assert_eq!(jobs(&gone).len(), 1, "{what}");
            assert!(!frames(&gone).is_empty(), "{what}");
            let from = young.0 - AROUND_MS;
            assert_is(&samples(&gone, Side::Them, from), Side::Them, from, young.1 + AROUND_MS);
        } else {
            assert_as_it_is(&stage, what);
        }
        // What is said from then on is there.
        stage.give(NOW + 5_000, line("them-3", NOW + 1_000, NOW + 2_000));
        stage.texts();
        stage.give(NOW + 5_000, again("them-3", 1, 1));
        assert_as_it_is(&stage, what);
    }
}

// ---- a relay that cannot, a call that may not

#[test]
fn nothing_goes_unless_the_relay_says_that_it_can_and_the_call_may() {
    let without = |from: &str, to: &str| {
        assert!(READY.contains(from));
        READY.replace(from, to)
    };
    for ready in [
        without(r#","piece":true"#, ""),
        without(r#""piece":true"#, r#""piece":false"#),
        without(r#","again""#, ""),
        without(r#","rights":["ear2","again"]"#, ""),
    ] {
        let stage = Stage::asked_for();
        stage.way.lost();
        stage.way.ready(&ready);
        stage.give(NOW, state("live", "on", "on"));
        stage.texts();
        stage.give(NOW, again("them-1", 1, 1));
        assert_as_it_is(&stage, &ready);
        assert_eq!(*stage.said.lock().unwrap(), [true, false], "{ready}");
    }
    // The server took the right away in the middle of the call, and gave it back.
    let stage = Stage::asked_for();
    stage.way.heard(r#"{"type":"ticket","call":"c_1","rights":["ear2"],"sound":true}"#);
    stage.give(NOW, again("them-1", 1, 1));
    assert_as_it_is(&stage, "no right");
    stage.way.heard(r#"{"type":"ticket","call":"c_1","rights":["ear2","again"],"sound":true}"#);
    stage.give(NOW, again("them-1", 1, 2));
    assert_eq!(frames(&stage.goes()).len(), 67);
    stage.way.lost();
    assert_eq!(*stage.said.lock().unwrap(), [true, false, true, false]);
}

#[test]
fn a_call_without_a_recording_of_its_own_gives_nothing() {
    let (door, orders) = queue();
    let way = Way::new("c_1".into(), door);
    way.ready(READY);
    for (at, out) in [(0, state("live", "on", "on")), (34_000, line("them-1", 30_000, 33_000)), (NOW, again("them-1", 1, 1))] {
        way.give(Now { steady_ms: 0, rec_ms: at }, &out);
    }
    std::thread::sleep(Duration::from_millis(100));
    assert!(way.piece().is_none());
    let texts: Vec<String> = std::iter::from_fn(|| way.take()).collect();
    assert!(texts.len() == 3 && !texts[2].contains("piece") && way.piece().is_none() && way.next() == Next::Nothing);
    drop(orders);
}

#[test]
fn a_file_that_is_gone_or_too_short_leaves_the_job_as_it_is() {
    let stage = Stage::asked_for();
    recording(&stage.dir, Side::Them, 32_000);
    stage.give(NOW, again("them-1", 1, 1));
    assert_as_it_is(&stage, "too short");
    std::fs::write(stage.dir.path().join("system.wav"), b"RIFF of something else").unwrap();
    stage.give(NOW, again("them-1", 1, 2));
    assert_as_it_is(&stage, "no WAV");
    std::fs::remove_file(stage.dir.path().join("system.wav")).unwrap();
    stage.give(NOW, again("them-1", 1, 3));
    assert_as_it_is(&stage, "gone");
    // Its end is written, the margin behind it is not.
    recording(&stage.dir, Side::Them, 33_500);
    stage.give(NOW, again("them-1", 1, 4));
    assert_is(&samples(&stage.goes(), Side::Them, 28_200), Side::Them, 28_200, 33_500);
}

#[test]
fn the_recording_is_only_read_and_nothing_is_written_beside_it() {
    let stage = Stage::asked_for();
    let look = || {
        let mut files: Vec<_> = std::fs::read_dir(stage.dir.path()).unwrap().map(|file| file.unwrap()).map(|file| (file.file_name(), file.metadata().unwrap().modified().unwrap(), file.metadata().unwrap().len())).collect();
        files.sort();
        files
    };
    let before = look();
    // A file nobody may write to is enough.
    let file = stage.dir.path().join("system.wav");
    let mut only_read = std::fs::metadata(&file).unwrap().permissions();
    only_read.set_readonly(true);
    std::fs::set_permissions(&file, only_read).unwrap();
    stage.give(NOW, again("them-1", 1, 1));
    let gone = stage.goes_until(|gone| gone.len() == 9);
    assert_eq!((gone.len(), look() == before), (9, true), "in the middle of it");
    assert_eq!((frames(&stage.goes()).len(), look() == before), (59, true), "and after it");
}

// ---- times in which nobody was to hear

fn span(start_ms: u64, end_ms: u64) -> Span {
    Span { start_ms, end_ms }
}

/// Open from the start on.
fn open() -> Times {
    let mut times = Times::default();
    times.are(0, Captions::On, Checks::On);
    times
}

#[test]
fn the_margin_stops_where_nobody_was_to_hear() {
    let line = span(20_000, 22_000);
    let full = span(18_200, 23_800);
    assert_eq!(open().around(Side::Them, line), Some(full));
    assert_eq!(open().around(Side::Them, span(500, 900)), Some(span(0, 2_700)));
    let mut late = Times::default();
    late.are(300, Captions::On, Checks::On);
    assert_eq!(late.around(Side::Them, span(1_000, 1_500)), Some(span(400, 3_300)), "before the record began nobody knows");
    // From, to, and what goes. A closed time counts 100 ms further on both sides.
    for (from, to, goes) in [
        (10_000, 18_000, span(18_200, 23_800)),
        (10_000, 19_000, span(19_100, 23_800)),
        (10_000, 19_950, span(20_000, 23_800)),
        (10_000, 20_500, span(20_000, 23_800)),
        (19_000, 19_200, span(19_300, 23_800)),
        (22_500, 30_000, span(18_200, 22_400)),
        (22_050, 30_000, span(18_200, 22_000)),
        (21_000, 30_000, span(18_200, 22_000)),
        (10_000, 30_000, span(20_000, 22_000)),
        (24_000, 30_000, span(18_200, 23_800)),
    ] {
        for (captions, checks) in [(Captions::Off, Checks::On), (Captions::On, Checks::Off), (Captions::On, Checks::Paused)] {
            let mut times = open();
            times.are(from, captions, checks);
            times.are(to, Captions::On, Checks::On);
            // Said while it was switched off: that sound was promised to stay. While the checks only stood still, the line may go.
            let stays = checks != Checks::Paused && from < line.end_ms && to > line.start_ms;
            assert_eq!(times.around(Side::Them, line), (!stays).then_some(goes), "{from} to {to}, {captions:?}, {checks:?}");
        }
        let mut muted = open();
        muted.mute(from, Side::Them, true);
        muted.mute(to, Side::Them, false);
        let stays = from < line.end_ms && to > line.start_ms;
        assert_eq!(muted.around(Side::Them, line), (!stays).then_some(goes), "muted {from} to {to}");
        // The microphone may have heard them, and the room keeps it for half a second.
        let mut longer = open();
        longer.mute(from, Side::Them, true);
        longer.mute(to + 500, Side::Them, false);
        assert_eq!(muted.around(Side::Me, line), longer.around(Side::Them, line), "ours, theirs off {from} to {to}");
        let mut mine = open();
        mine.mute(from, Side::Me, true);
        mine.mute(to, Side::Me, false);
        assert_eq!(mine.around(Side::Me, line), (!stays).then_some(goes), "mine off {from} to {to}");
        assert_eq!(mine.around(Side::Them, line), Some(full), "their sound has nothing of ours");
    }
    // Two of them, and captions that only came back.
    let mut times = open();
    times.mute(18_500, Side::Them, true);
    times.mute(18_700, Side::Them, false);
    times.are(19_000, Captions::Reconnecting, Checks::On);
    times.are(23_000, Captions::On, Checks::Paused);
    assert_eq!(times.around(Side::Them, line), Some(span(18_800, 22_900)));
}

#[test]
fn never_more_than_twenty_seconds_go() {
    let long = |ms: u64| open().around(Side::Me, span(30_000, 30_000 + ms));
    assert_eq!(long(MOST_MS - 20 - 2 * AROUND_MS), Some(span(28_200, 48_180)));
    for ms in [16_381, 17_000, 18_500, 19_979, 19_980] {
        let goes = long(ms).unwrap();
        assert!(goes.start_ms <= 30_000 && goes.end_ms >= 30_000 + ms && goes.frames() <= 200, "{ms}: {goes:?}");
        assert_eq!(goes.end_ms - goes.start_ms, MOST_MS - 20, "as much around it as there is room for");
    }
    assert_eq!((long(19_981), long(MOST_MS), long(0)), (None, None, None));
    assert_eq!(open().around(Side::Me, span(5, 4)), None);
    // No room is lost when one side has nothing to give.
    let mut times = open();
    times.are(29_990, Captions::On, Checks::Paused);
    times.are(30_000, Captions::On, Checks::On);
    assert_eq!(times.around(Side::Me, span(30_000, 48_000)), Some(span(30_000, 49_800)));
}

#[test]
fn a_line_near_a_muted_moment_goes_without_that_moment() {
    let stage = Stage::new(Format::Plain);
    stage.way.ready(READY);
    stage.give(0, state("live", "on", "on"));
    stage.give(29_000, state("live", "on", "paused"));
    stage.give(29_500, state("live", "on", "on"));
    stage.give(34_000, line("them-1", 30_000, 33_000));
    // Muted right behind the line, and heard again.
    stage.give(33_400, state("live", "on", "on"));
    stage.way.mute(Side::Them, true);
    stage.give(60_000, state("live", "on", "on"));
    stage.give(61_000, line("them-2", 50_000, 52_000));
    stage.way.mute(Side::Them, false);
    stage.give(NOW, state("live", "on", "on"));
    stage.texts();
    stage.give(NOW, again("them-1", 1, 1));
    let gone = stage.goes();
    let to = 29_600 + frames(&gone).len() as u64 * 100;
    let samples = samples(&gone, Side::Them, 29_600);
    let last = samples.iter().rposition(|sample| *sample != 0).unwrap() as u64 / 16 + 29_600;
    // The clock of the recording runs on between its last word and the press.
    assert!((33_290..=33_400).contains(&last) && to > last, "{last}");
    // What was said while it was muted stays here for good.
    stage.give(NOW, again("them-2", 1, 1));
    assert_as_it_is(&stage, "a muted moment");
}

/// The microphone's file has them in it, out of the loudspeakers: while their voice is off no line of ours goes from there.
/// What was said before that goes as ever.
#[test]
fn a_line_of_ours_from_a_time_when_their_voice_was_off_stays_here() {
    // Theirs is on again at 20 s: what they said last is in our file until 20.5 s, also when ours was off too until then.
    for ours_too in [false, true] {
        let mut soon = open();
        soon.mute(10_000, Side::Them, true);
        soon.mute(10_000, Side::Me, ours_too);
        soon.mute(20_000, Side::Them, false);
        soon.mute(20_100, Side::Me, false);
        assert_eq!(soon.around(Side::Me, span(20_300, 21_000)), None, "{ours_too}");
        assert_eq!(soon.around(Side::Me, span(20_600, 21_000)), Some(span(20_600, 22_800)), "{ours_too}");
    }
    let stage = Stage::new(Format::Plain);
    stage.way.ready(READY);
    stage.give(0, state("live", "on", "on"));
    stage.give(34_000, line("me-1", 30_000, 33_000));
    stage.give(45_000, state("live", "on", "on"));
    stage.way.mute(Side::Them, true);
    stage.give(61_000, line("me-2", 50_000, 52_000));
    stage.give(NOW, state("live", "on", "on"));
    stage.texts();
    stage.give(NOW, again("me-1", 1, 1));
    assert!(!frames(&stage.goes()).is_empty(), "said while both were on");
    stage.give(NOW, again("me-2", 1, 1));
    assert_as_it_is(&stage, "their voice was off");
}

// ---- when the computer sleeps

/// The computer's clocks, moved by hand.
#[derive(Clone, Default)]
struct Hand(Arc<Mutex<Reading>>);

impl SleepClock for Hand {
    fn read(&self) -> Reading {
        *self.0.lock().unwrap()
    }
}

impl Hand {
    fn sleep(&self, seconds: u64) {
        self.0.lock().unwrap().asleep_ns += seconds * 1_000_000_000;
    }
}

/// A call that runs, on a computer that can sleep.
fn that_can_sleep() -> (Stage, Hand) {
    let (mut stage, clocks) = (Stage::new(Format::Plain), Hand::default());
    stage.way = stage.way.with_sleep_clock(Box::new(clocks.clone()));
    stage.way.ready(READY);
    stage.give(0, state("live", "on", "on"));
    (stage, clocks)
}

#[test]
fn a_side_muted_right_after_a_sleep_is_muted_from_there_on() {
    let (stage, clocks) = that_can_sleep();
    stage.give(100_000, state("live", "on", "on"));
    clocks.sleep(60);
    stage.way.mute(Side::Them, true);
    stage.give(105_000, state("live", "on", "on"));
    stage.way.mute(Side::Them, false);
    stage.give(106_000, line("them-1", 101_000, 103_000));
    stage.give(NOW, state("live", "on", "on"));
    stage.texts();
    stage.give(NOW, again("them-1", 1, 1));
    assert_as_it_is(&stage, "said while it was muted");
}

#[test]
fn a_relay_that_came_back_after_a_sleep_has_what_is_said_from_then_on() {
    let (stage, clocks) = that_can_sleep();
    stage.give(NOW, state("live", "on", "on"));
    clocks.sleep(60);
    stage.way.lost();
    stage.way.ready(&READY.replace(r#""resumed":true"#, r#""resumed":false"#));
    // The record says first that the call is live: before that no job goes to a new relay.
    stage.give(NOW, state("live", "on", "on"));
    stage.give(NOW + 5_000, line("them-1", NOW + 1_000, NOW + 2_000));
    stage.texts();
    stage.give(NOW + 5_000, again("them-1", 1, 1));
    assert_as_it_is(&stage, "a line after the sleep");
}

#[test]
fn a_relay_lets_go_in_a_pause_with_a_sleep_in_it_too() {
    let (stage, clocks) = that_can_sleep();
    stage.give(NOW, line("them-1", NOW - 20_000, NOW - 19_000));
    stage.give(NOW, state("paused", "on", "paused"));
    clocks.sleep(60);
    stage.give(NOW, state("live", "on", "on"));
    stage.texts();
    stage.give(NOW, again("them-1", 1, 1));
    let from = NOW - 20_000 - AROUND_MS;
    assert_is(&samples(&stage.goes(), Side::Them, from), Side::Them, from, NOW - 19_000 + AROUND_MS);
}

// ---- what ends it

/// Nothing of the hand-over goes any more, also when it was still being read.
fn assert_is_over(stage: &Stage, why: &str) {
    let gone = stage.goes();
    assert_eq!((jobs(&gone).len(), frames(&gone).len()), (0, 0), "{why}");
}

#[test]
fn a_side_that_is_muted_gives_no_more_of_it_and_the_record_does_not_wait() {
    let stage = Stage::asked_for();
    stage.give(NOW, again("them-1", 1, 1));
    stage.give(NOW, again("them-1", 2, 1));
    let gone = stage.goes_until(|gone| gone.len() == 5);
    assert_eq!(frames(&gone).len(), 3);
    stage.way.mute(Side::Me, true);
    assert_eq!((stage.told(), frames(&stage.goes_until(|gone| gone.len() == 2)).len()), (vec![], 2), "the other side");
    stage.way.mute(Side::Them, true);
    assert_eq!(stage.told(), [not_heard("them-1", 1, 1, "gap"), not_heard("them-1", 2, 1, "gap")]);
    assert_is_over(&stage, "muted");
    // As long as it is muted nothing of this side leaves, also nothing from before.
    stage.give(NOW, again("them-1", 1, 2));
    assert_as_it_is(&stage, "still muted");
    stage.way.mute(Side::Them, false);
    stage.give(NOW, again("them-1", 1, 3));
    assert_eq!(frames(&stage.goes()).len(), 67);
}

#[test]
fn it_ends_with_the_checks_the_captions_the_call_and_the_connection() {
    for (why, off) in [("checks off", state("live", "on", "off")), ("checks paused", state("live", "on", "paused")), ("no captions", state("live", "off", "on")), ("over", state("ended", "on", "on"))] {
        let stage = Stage::asked_for();
        stage.give(NOW, again("them-1", 1, 1));
        assert_eq!(frames(&stage.goes_until(|gone| gone.len() == 4)).len(), 3);
        stage.give(NOW, off);
        assert_is_over(&stage, why);
        stage.give(NOW, again("them-1", 1, 2));
        let gone = stage.goes();
        assert_eq!(frames(&gone).len(), 0, "{why}, and asked once more");
    }
    let stage = Stage::asked_for();
    stage.give(NOW, again("them-1", 1, 1));
    stage.goes_until(|gone| gone.len() == 4);
    stage.way.lost();
    assert_is_over(&stage, "lost");
    stage.way.ready(READY);
    stage.give(NOW, state("live", "on", "on"));
    assert_eq!((stage.texts().len(), stage.goes().len()), (1, 0), "nothing of it on the next connection");
    // Every `ready` also says that sentences can be written, that a model looks at the lines, and which file the checks have.
    let is = |what: &str, state: &str| json!({"in": what, "data": {"state": state}});
    assert_eq!(stage.told(), [json!("away"), json!("there"), is("sentences", "on"), is("looks", "on"), is("pack", "none")]);
}

#[test]
fn a_line_that_is_gone_is_forgotten_and_with_the_call_all_of_them() {
    let gone = |id: &str| said("line.gone", json!({"line_id": id, "reason": "echo"}));
    let stage = Stage::asked_for();
    stage.give(NOW, line("them-2", 100_000, 101_000));
    stage.texts();
    stage.give(NOW, again("them-1", 1, 1));
    stage.goes_until(|gone| gone.len() == 4);
    stage.give(NOW, gone("them-2"));
    assert_eq!(frames(&stage.goes_until(|gone| frames(gone).len() == 2)).len(), 2, "another line is gone: this one goes on");
    stage.give(NOW, gone("them-1"));
    assert_is_over(&stage, "its line is gone");
    for id in ["them-1", "them-2"] {
        stage.give(NOW, again(id, 1, 2));
        assert_as_it_is(&stage, id);
    }

    let stage = Stage::asked_for();
    stage.give(NOW, state("ended", "on", "on"));
    stage.give(NOW, state("live", "on", "on"));
    stage.texts();
    stage.give(NOW, again("them-1", 1, 1));
    assert_as_it_is(&stage, "the call was over");
}

#[test]
fn one_line_at_a_time_and_a_second_fact_of_it_takes_the_same_sound() {
    let stage = Stage::asked_for();
    stage.give(NOW, line("them-2", 100_000, 101_000));
    stage.texts();
    // Before the first job is on its way, and after it.
    stage.give(NOW, again("them-1", 1, 1));
    stage.give(NOW, again("them-1", 2, 1));
    let mut gone = stage.goes_until(|gone| gone.len() == 4);
    stage.give(NOW, again("them-1", 3, 1));
    assert!(stage.give(NOW, again("them-2", 1, 1)), "the relay is there all the same");
    assert_eq!(stage.told(), [not_heard("them-2", 1, 1, "busy")]);
    gone.extend(stage.goes());
    let facts: Vec<(&str, bool)> = jobs(&gone).iter().map(|job| (job["data"]["fact_id"].as_str().unwrap(), job["data"]["piece"].is_object())).collect();
    assert_eq!(facts, [("them-1/f1", true), ("them-1/f2", false), ("them-1/f3", false)], "only the first one opens the door");
    assert!(matches!(gone[4], Gone::Text(_)), "a job does not wait behind the sound");
    assert_is(&samples(&gone, Side::Them, 28_200), Side::Them, 28_200, 34_800);
    // It is over: the next line has its turn.
    stage.give(NOW, again("them-2", 1, 2));
    assert_is(&samples(&stage.goes(), Side::Them, 98_200), Side::Them, 98_200, 102_800);
}

#[test]
fn the_call_goes_first_and_the_connection_is_never_filled() {
    let stage = Stage::asked_for();
    let since = Instant::now();
    stage.give(NOW, again("them-1", 1, 1));
    let mut gone = stage.goes_until(|gone| gone.len() == 3);
    stage.give(NOW, line("them-5", NOW - 2_000, NOW - 1_000));
    gone.extend(stage.goes_until(|gone| gone.len() == 1));
    assert!(matches!(&gone[3], Gone::Text(text) if text["type"] == "line.final"), "a finished line does not wait for an older one");
    while frames(&gone).len() < 67 {
        gone.extend(stage.goes_until(|gone| !gone.is_empty()));
    }
    // 67 messages, eight for each tenth of a second.
    assert!(since.elapsed() >= Duration::from_millis(800), "{:?}", since.elapsed());
    assert_eq!(stage.way.sound(), Sound::Goes);
}

#[test]
fn a_hundred_presses_in_a_row_are_a_hundred_answers_and_one_line_at_a_time() {
    let stage = Stage::asked_for();
    for n in 2..=20 {
        stage.give(NOW, line(&format!("them-{n}"), n * 10_000, n * 10_000 + 1_000));
    }
    stage.texts();
    for round in 1..=100 {
        assert!(stage.give(NOW, again(&format!("them-{}", 2 + round % 19), 1, round)));
    }
    let gone = stage.goes();
    let busy = stage.told().len();
    // Those of the first line that came again wait for the sound it has already.
    let with_sound = jobs(&gone).iter().filter(|job| job["data"]["piece"].is_object()).count();
    assert_eq!((jobs(&gone).len() + busy, with_sound, frames(&gone).len()), (100, 1, 47));
}
