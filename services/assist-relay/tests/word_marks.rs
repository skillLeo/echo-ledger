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

use std::collections::BTreeMap;

use assist_relay::config::RelayConfig;
use assist_relay::hearing::marks::{Rule, WordMarks};
use madad_core::difflib::SequenceMatcher;
use madad_core::word_marks::{Ear, Lang, Line, Mark, Reading, Word};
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
fn relay(early: bool, change: impl FnOnce(&mut RelayConfig)) -> Relay {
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

/// Point 7 of the card. The switch is off in relay.toml and in a file that does not name it. It has two other positions and no fourth.
#[test]
fn the_switch_is_off_until_somebody_turns_it() {
    let position = |file: &str| RelayConfig::parse(file).ok().map(|config| config.ears.word_marks);
    assert_eq!(RelayConfig::built_in().ears.word_marks, WordMarks::Off);
    let file = include_str!("../config/relay.toml");
    assert_eq!(file.matches("\nword_marks = \"off\"\n").count(), 1);
    assert_eq!(position(&file.replace("\nword_marks = \"off\"\n", "\n")), Some(WordMarks::Off));
    for (word, turned) in [("as_today", WordMarks::AsToday), ("every_line", WordMarks::EveryLine)] {
        assert_eq!(position(&file.replace("word_marks = \"off\"", &format!("word_marks = \"{word}\""))), Some(turned));
    }
    assert_eq!(position(&file.replace("word_marks = \"off\"", "word_marks = \"on\"")), None, "a word that is no position is refused");
}

// ---- The switch is on ----
//
// The rule itself is one function of the shared crate, and it has its own tests. Here a small rule stands in for it: it marks every word
// that the second or the third ear wrote in another way than ear 1. So each test below says exactly which marks the relay was handed, and
// what it did with them.

/// A word as the stand-in compares it: without signs and capitals.
fn key(word: &Word<'_>) -> String {
    word.text.trim_matches(|c: char| !c.is_alphanumeric()).to_lowercase()
}

/// Where ear 1's words `from..to` stand in the line of the screen, which has the words of `line.changed` in their place.
fn on_the_screen(line: &Line<'_>, (from, to): (usize, usize)) -> (usize, usize) {
    let words = line.ear1.map_or(0, <[Word<'_>]>::len);
    let (mut places, mut ear1, mut screen) = (Vec::new(), 0, 0);
    while ear1 < words {
        let added = line.changed.iter().find(|change| change.from == ear1 && change.to == ear1);
        screen += added.map_or(0, |change| change.words.split_whitespace().count());
        match line.changed.iter().find(|change| change.from == ear1 && change.to > ear1) {
            Some(change) => {
                let now = change.words.split_whitespace().count();
                places.extend((change.from..change.to).map(|_| (screen, screen + now)));
                (ear1, screen) = (change.to, screen + now);
            }
            None => {
                places.push((screen, screen + 1));
                (ear1, screen) = (ear1 + 1, screen + 1);
            }
        }
    }
    (places[from].0, places[to - 1].1)
}

fn stand_in(line: &Line<'_>) -> Vec<Mark> {
    let own: Vec<String> = line.ear1.unwrap_or(&[]).iter().map(key).collect();
    let mut found: BTreeMap<(usize, usize), Vec<Reading>> = BTreeMap::new();
    for (ear, words) in [(Ear::Two, line.ear2), (Ear::Three, line.ear3)] {
        let Some(words) = words.filter(|words| !words.is_empty()) else { continue };
        let other: Vec<String> = words.iter().map(key).collect();
        for (tag, i1, i2, j1, j2) in SequenceMatcher::new(&own, &other).get_opcodes() {
            if tag == "equal" || own.is_empty() {
                continue;
            }
            // Words that only the other ear has stand for the word before them, with that word.
            let (on, theirs) = match (i1 < i2, i1 > 0) {
                (true, _) => ((i1, i2), (j1, j2)),
                (false, true) => ((i1 - 1, i1), (j1 - 1, j2)),
                (false, false) => ((0, 1), (j1, (j2 + 1).min(other.len()))),
            };
            let readings = found.entry(on).or_insert_with(|| vec![Reading { ears: vec![Ear::One], from: on.0, to: on.1 }]);
            let same = |known: &&mut Reading| known.ears[0] != Ear::One && line.ear(known.ears[0])[known.from..known.to].iter().map(key).eq(other[theirs.0..theirs.1].iter().cloned());
            match readings.iter_mut().find(same) {
                Some(known) => known.ears.push(ear),
                None => readings.push(Reading { ears: vec![ear], from: theirs.0, to: theirs.1 }),
            }
        }
    }
    let mut marks = Vec::new();
    for (on, readings) in found {
        let (from, to) = on_the_screen(line, on);
        let touches = |(a, b): &(usize, usize)| *a < to && from < *b;
        let overlaps = |mark: &Mark| mark.on.0 < to && from < mark.on.1;
        if from < to && !line.marked.iter().any(touches) && !marks.iter().any(overlaps) {
            marks.push(Mark { on: (from, to), columns: on, readings, hidden: Vec::new(), hard: Vec::new(), chance: None });
        }
    }
    marks
}

/// The third ear is wanted when the first two wrote another word anywhere.
fn two_differ(_: Lang, ear1: &[Word<'_>], ear2: &[Word<'_>]) -> bool {
    !ear1.iter().map(key).eq(ear2.iter().map(key))
}

const STAND_IN: Rule = Rule { marks: stand_in, needs_ear3: two_differ };

/// The relay with the switch in one of its positions, and the stand-in for the rule.
fn relay_on(position: WordMarks, early: bool) -> Relay {
    let relay = relay(early, |config| config.ears.word_marks = position);
    relay.ears.vote_by(STAND_IN);
    relay
}

/// One line of a call, and seven seconds for all that follows from it.
async fn one(relay: &Relay, said: &Said) -> App {
    let mut app = App::new(relay, RIGHTS).await;
    relay.stage.does(EAR2, does(said.ear2));
    relay.stage.does(EAR3, does(said.ear3));
    app.said = word_times(said.ear1);
    app.line_of(said.side, said.ear1, said.lang, "").await;
    app.pass(7_000).await;
    app
}

/// Every clip that an engine was asked to hear, which is all the money.
fn clips(relay: &Relay) -> Vec<(&'static str, u64)> {
    relay.stage.asked().iter().map(|asked| (asked.engine, asked.clip_ms)).collect()
}

/// The messages of one kind that a window got, each with the milliseconds after the end of its line.
fn seen<'a>(app: &'a App, kind: &str) -> Vec<(u64, &'a Value)> {
    app.seen.iter().filter(|(_, message)| message["type"] == kind).map(|(after_ms, message)| (*after_ms, message)).collect()
}

/// The words of the line that the screen shows at a place.
fn at(line: &Value, place: &Value) -> String {
    let text: Vec<u16> = line["shown"]["text"].as_str().expect("words").encode_utf16().collect();
    let (from, to) = (place[0].as_u64().expect("from") as usize, place[1].as_u64().expect("to") as usize);
    String::from_utf16(&text[from..to]).expect("whole letters")
}

/// The facts of a line that are no marks of a word.
fn others(line: &Value) -> Vec<&Value> {
    line["facts"].as_array().expect("facts").iter().filter(|fact| fact["kind"] != "word").collect()
}

fn texts(readings: &Value) -> Vec<&str> {
    readings.as_array().expect("readings").iter().map(|reading| reading["text"].as_str().expect("its words")).collect()
}

/// Points 2, 3, 4 and 8 of the card for the simplest case. Today nobody marks an ordinary word that the second ear wrote in another way.
/// With the switch on it gets a mark: a fact of the kind "word" that is unsure, with what each ear heard. Everything that the relay and
/// the windows got today is there as before and no later, no word of the line has changed, and nobody was asked to hear anything more.
#[tokio::test(start_paused = true)]
async fn an_ordinary_word_that_two_ears_wrote_in_two_ways_gets_a_quiet_mark() {
    let said = them("en", "We can deliver the blue chairs on Monday morning.", Timed(400, "We can deliver the new chairs on Monday morning."), Silent);
    let (off, on) = (relay(false, |_| {}), relay_on(WordMarks::AsToday, false));
    let (before, after) = (one(&off, &said).await, one(&on, &said).await);

    // What the relay said today comes first, the same bytes. The mark is behind it.
    assert_eq!(after.results[..before.results.len()], before.results[..]);
    let more = &after.results[before.results.len()..];
    assert!(!more.is_empty() && more.iter().all(|result| result["of"] == "fact"), "{}", more.len());
    let fact = &more[0]["data"]["fact"];
    assert_eq!((&fact["kind"], &fact["state"]), (&json!("word"), &json!("unsure")));
    assert_eq!(texts(&fact["readings"]), ["blue", "new"]);
    assert!(more.iter().all(|result| result["text"] == said.ear1), "ear 1's words go with every message as they were");

    // The windows: the line is settled at the same moment with the same bytes, and then the word is unsure.
    for kind in ["line.final", "line.settled"] {
        assert_eq!(seen(&after, kind), seen(&before, kind), "{kind}");
    }
    let unsure = seen(&after, "fact.unsure");
    assert_eq!(unsure.len(), 1);
    let line = &unsure[0].1["data"]["line"];
    let marks: Vec<&Value> = line["facts"].as_array().expect("facts").iter().filter(|fact| fact["kind"] == "word").collect();
    assert_eq!(marks.len(), 1);
    assert_eq!((&marks[0]["state"], at(line, &marks[0]["in_shown"]).as_str()), (&json!("unsure"), "blue"));
    assert_eq!(texts(&marks[0]["readings"]), ["blue", "new"]);
    assert_eq!(line["state"], "unsure");
    // No word of the line is another one, in no message that a window got.
    for (_, message) in &after.seen {
        if let Some(text) = message.pointer("/data/line/shown/text") {
            assert_eq!(text, said.ear1, "{}", message["type"]);
        }
        if let Some(text) = message.pointer("/data/line/heard/text") {
            assert_eq!(text, said.ear1, "{}", message["type"]);
        }
    }
    // The weekday of the line is as clear as it was.
    assert_eq!(others(after.now_shown()), others(before.now_shown()));
    // All the money: the same clips for the same engines.
    assert_eq!(clips(&on), clips(&off));
    // The app's keeper ends the doubt at once and says so: nobody has to listen for it.
    assert_eq!(after.jobs, [&before.jobs[..], &["stop_listening"]].concat());
    assert_eq!(after.no_clip, before.no_clip);
}
