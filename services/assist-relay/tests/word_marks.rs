//! The marks of the three ears' vote (rule M1) in a live call, behind the switch `[ears] word_marks`.
//!
//! The engines only pretend, every word and number is invented, and the clock is the test's own. The app on the other side has its real
//! keeper, so what a test sees in a window is what the apps of today show.
//!
//! `fixtures/word_marks_off*.jsonl` is the pretend call of [`CALL`] as the relay answered it BEFORE this switch existed: every message of
//! the relay, every message a window got, and every clip an engine was asked to hear, which is also all the money. It was written once, by
//! [`write_the_call_of_today`], on the commit that brought this file and changed no line of the relay.

mod common;
mod stage;

use madad_engines::EngineError;
use madad_sound::Side;
use serde_json::{Value, json};

use stage::{App, Does, Relay, fails, relay_of, says};

/// Longer than anybody waits for an answer.
const NEVER: u64 = 600_000;
const RIGHTS: &[&str] = &["ear2", "ear2_me", "again"];
const EAR2: &str = "assemblyai-sync";
const EAR3: &str = "gpt-transcribe";

/// One line of the pretend call: who says it, what ear 1 wrote, and what the second and the third engine do with its clip.
struct Said {
    side: Side,
    lang: &'static str,
    ear1: &'static str,
    ear2: Heard,
    ear3: Heard,
}

/// What an engine does: its answer after so many milliseconds, with or without a time for each word; a fault; or nothing at all.
#[derive(Clone, Copy)]
enum Heard {
    Timed(u64, &'static str),
    Plain(u64, &'static str),
    Fails,
    Silent,
}

use Heard::{Fails, Plain, Silent, Timed};

const fn them(lang: &'static str, ear1: &'static str, ear2: Heard, ear3: Heard) -> Said {
    Said { side: Side::Them, lang, ear1, ear2, ear3 }
}

const fn me(lang: &'static str, ear1: &'static str, ear2: Heard, ear3: Heard) -> Said {
    Said { side: Side::Me, lang, ear1, ear2, ear3 }
}

/// English, Urdu, Arabic and mixed; an ear that is late, silent, wrong, or that fails; our user's own lines; and a last line that the end of
/// the call cuts off. With 1,300 ms the second engine is slower than anybody's patience, so the third one is asked too and answers first.
const CALL: &[Said] = &[
    them(
        "en",
        "We can deliver the blue chairs on Monday morning.",
        Timed(400, "We can deliver the new chairs on Monday morning."),
        Plain(300, "We can deliver the blue chairs on Monday morning."),
    ),
    them(
        "en",
        "The price is fifty riyals for each box.",
        Timed(1_300, "The price is fifty riyals for each box."),
        Plain(200, "The price is fifteen riyals for each box."),
    ),
    me(
        "en",
        "Please send me the list of the parts tomorrow.",
        Timed(400, "Please send me the list of the cards tomorrow."),
        Plain(300, "Please send me the list of the parts tomorrow."),
    ),
    them(
        "ur",
        "ہم کل صبح سامان بھیج دیں گے اور رسید بھی",
        Timed(1_300, "ہم کل صبح سامان بھیج دیں گے اور رسیدیں بھی"),
        Plain(200, "ہم کل شام سامان بھیج دیں گے اور رسید بھی"),
    ),
    them(
        "ar",
        "نرسل البضاعة يوم الخميس القادم مع الفاتورة",
        Timed(1_300, "نرسل البضاعة يوم الخميس القادم مع الفواتير"),
        Plain(200, "نرسل البضاعة يوم الخميس القادم مع الفاتورة"),
    ),
    them(
        "ur",
        "invoice کل بھیج دیں گے اور payment اگلے ہفتے",
        Timed(400, "invoice کل بھیج دیں گے اور payment اگلے مہینے"),
        Plain(300, "invoice کل بھیج دیں گے اور payment اگلے ہفتے"),
    ),
    them(
        "en",
        "They will not open the shop before nine.",
        Fails,
        Plain(300, "They will open the shop before nine."),
    ),
    them("en", "Nobody answered the second question yet.", Fails, Fails),
    them(
        "en",
        "The green door at the end of the long hall stays closed all week.",
        Timed(1_300, "The green floor at the end of the long wall stays closed all week."),
        Plain(200, "The grey door at the end of the long hall stays closed all week."),
    ),
    me(
        "ar",
        "أرسل لي القائمة غدا من فضلك",
        Timed(400, "أرسل لي القائمة غدا من فضلك"),
        Plain(300, "أرسل لي القائمة غدا من فضلك"),
    ),
    them("en", "Call me again after lunch.", Silent, Silent),
    them(
        "en",
        "Then we speak about the rest of the order.",
        Timed(1_300, "Then we speak about the best of the order."),
        Plain(3_000, "Then we speak about the rest of the border."),
    ),
];

/// "|300 We |500 can": each word with the moment it begins in the clip, which has 300 ms before the line. A line lasts two seconds.
fn timed(text: &str) -> String {
    let words: Vec<&str> = text.split_whitespace().collect();
    let step = 1_800 / words.len().max(1);
    let with_times = words.iter().enumerate().map(|(n, word)| format!("|{} {word}", 300 + n * step));
    with_times.collect::<Vec<_>>().join(" ")
}

fn does(heard: Heard) -> Does {
    match heard {
        Timed(after_ms, text) => says(after_ms, timed(text).leak()),
        Plain(after_ms, text) => says(after_ms, text),
        Fails => fails(100, EngineError::Network),
        Silent => says(NEVER, ""),
    }
}

/// AssemblyAI and OpenAI have keys and may hear. `early`: whether a clip may start before its line is finished.
fn relay(early: bool, change: impl FnOnce(&mut assist_relay::config::RelayConfig)) -> Relay {
    let relay = relay_of(|config| {
        config.ears.engines.get_mut(EAR2).expect("its settings").opted_out = true;
        config.ears.early = early;
        change(config);
    });
    relay.keys(&["assemblyai", "openai"]);
    relay
}

/// When ear 1 heard each word of a line of two seconds.
fn word_times(text: &str) -> Vec<[u64; 2]> {
    let words = text.split_whitespace().count().max(1) as u64;
    let step = 1_800 / words;
    (0..words).map(|n| [n * step, n * step + step - 20]).collect()
}

/// The whole call: each line, and seven seconds for everything that follows from it. The last line has a second and a half, then the call
/// is over.
async fn call(relay: &Relay) -> App {
    let mut app = App::new(relay, RIGHTS).await;
    for (n, said) in CALL.iter().enumerate() {
        relay.stage.does(EAR2, does(said.ear2));
        relay.stage.does(EAR3, does(said.ear3));
        app.said = word_times(said.ear1);
        app.line_of(said.side, said.ear1, said.lang, "").await;
        let is_last = n + 1 == CALL.len();
        app.pass(if is_last { 1_500 } else { 7_000 }).await;
    }
    app
}

/// Everything that left the relay and everything a window got, one JSON text in a line.
fn written(relay: &Relay, app: &App) -> String {
    let mut lines = Vec::new();
    for result in &app.results {
        lines.push(json!({"relay": result}).to_string());
    }
    for (after_ms, message) in &app.seen {
        lines.push(json!({"window": message, "after_ms": after_ms}).to_string());
    }
    for asked in relay.stage.asked() {
        let clip = json!({"engine": asked.engine, "language": asked.language, "names": asked.names, "clip_ms": asked.clip_ms});
        lines.push(json!({"clip": clip}).to_string());
    }
    for judged in relay.stage.judged() {
        lines.push(json!({"judge": judged.judge, "clip_ms": judged.clip_ms, "a": judged.a, "b": judged.b}).to_string());
    }
    lines.push(json!({"jobs": app.jobs, "no_clip": app.no_clip}).to_string());
    lines.join("\n") + "\n"
}

fn fixture(early: bool) -> String {
    let name = if early { "word_marks_off_early.jsonl" } else { "word_marks_off.jsonl" };
    format!("{}/tests/fixtures/{name}", env!("CARGO_MANIFEST_DIR"))
}

/// Where two texts differ first, without a word of them: the test's own words are invented, but a log is a log.
fn first_difference(was: &str, now: &str) -> Option<String> {
    let (was, now): (Vec<&str>, Vec<&str>) = (was.lines().collect(), now.lines().collect());
    let at = (0..was.len().max(now.len())).find(|n| was.get(*n) != now.get(*n))?;
    let kind = |line: Option<&&str>| {
        let line: Option<Value> = line.and_then(|line| serde_json::from_str(line).ok());
        let line = line.as_ref();
        let of = |name: &str| line.and_then(|line| line.pointer(name)).and_then(Value::as_str).map(str::to_owned);
        of("/relay/of").or_else(|| of("/window/type")).or_else(|| of("/clip/engine")).unwrap_or_else(|| "nothing".to_owned())
    };
    Some(format!("line {} of {} and {}: it was {}, it is {}", at + 1, was.len(), now.len(), kind(was.get(at)), kind(now.get(at))))
}

/// Point 1 of the card. Without a word in relay.toml the switch is off, and then the call is byte for byte the call of before: the same
/// messages, the same requests, the same money.
#[tokio::test(start_paused = true)]
async fn with_the_switch_off_a_whole_call_is_byte_for_byte_the_call_of_before() {
    for early in [false, true] {
        let relay = relay(early, |_| {});
        let app = call(&relay).await;
        let was = std::fs::read_to_string(fixture(early)).expect("the call as it was before");
        let now = written(&relay, &app);
        assert!(was.lines().count() > 80, "a whole call");
        assert_eq!(first_difference(&was, &now), None, "early {early}");
        assert!(was == now, "early {early}: not the same bytes");
    }
}

/// The same call twice gives the same bytes: nothing in it depends on this machine or on the day.
#[tokio::test(start_paused = true)]
async fn the_pretend_call_is_the_same_every_time() {
    let one = relay(false, |_| {});
    let first = written(&one, &call(&one).await);
    let two = relay(false, |_| {});
    let second = written(&two, &call(&two).await);
    assert_eq!(first_difference(&first, &second), None);
    assert!(first == second);
}

/// Writes the fixtures. Only on the code before the switch: `cargo test --test word_marks -- --ignored write_the_call_of_today`.
#[tokio::test(start_paused = true)]
#[ignore = "it writes the fixtures of the call as it was before the switch"]
async fn write_the_call_of_today() {
    for early in [false, true] {
        let relay = relay(early, |_| {});
        let app = call(&relay).await;
        std::fs::write(fixture(early), written(&relay, &app)).expect("written");
    }
}
