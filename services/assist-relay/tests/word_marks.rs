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

use std::collections::{BTreeMap, BTreeSet};

use assist_relay::config::RelayConfig;
use assist_relay::hearing::marks::{Rule, WordMarks};
use assist_relay::hearing::ticket::CallClaims;
use madad_core::difflib::SequenceMatcher;
use madad_core::word_marks::{Ear, Lang, Line, Mark, Reading, Word};
use madad_engines::EngineError;
use madad_sound::Side;
use serde_json::{Value, json};

use stage::{App, CALL as THE_CALL, Does, Relay, claims, fails, relay_of, says};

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
    for (on, mut readings) in found {
        // An ear that is there and has no other reading heard what ear 1 heard.
        for ear in [Ear::Two, Ear::Three] {
            if !line.ear(ear).is_empty() && !readings.iter().any(|reading| reading.ears.contains(&ear)) {
                readings[0].ears.push(ear);
            }
        }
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

/// Some lines of a call, one after the other, each with seven seconds for all that follows from it.
async fn several(relay: &Relay, lines: &[Said]) -> App {
    let mut app = App::new(relay, RIGHTS).await;
    for said in lines {
        relay.stage.does(EAR2, does(said.ear2));
        relay.stage.does(EAR3, does(said.ear3));
        app.said = word_times(said.ear1);
        app.line_of(said.side, said.ear1, said.lang, "").await;
        app.pass(7_000).await;
    }
    app
}

/// One line of a call.
async fn one(relay: &Relay, said: &Said) -> App {
    several(relay, std::slice::from_ref(said)).await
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

/// The marks of the vote that a line wears: the words on the screen under each, its state and what the ears heard there, by place.
fn marks_of(line: &Value) -> Vec<(String, String, Vec<String>)> {
    let words = line["facts"].as_array().expect("facts").iter().filter(|fact| fact["kind"] == "word");
    let mark = |fact: &Value| (at(line, &fact["in_shown"]), fact["state"].as_str().expect("a state").to_owned(), texts(&fact["readings"]).into_iter().map(str::to_owned).collect());
    words.map(mark).collect()
}

fn mark(word: &str, readings: &[&str]) -> (String, String, Vec<String>) {
    (word.to_owned(), "unsure".to_owned(), readings.iter().map(|reading| (*reading).to_owned()).collect())
}

/// The results of the relay that are news of one fact.
fn news(app: &App) -> Vec<&Value> {
    app.results.iter().filter(|result| result["of"] == "fact").collect()
}

/// No word of the line is another one than ear 1 wrote, in no message of the relay and in no message that a window got.
fn no_word_changed(app: &App, ear1: &str, line_id: &str) {
    heard_as_ever(app, ear1, line_id);
    for (_, message) in app.seen.iter().filter(|(_, message)| message.pointer("/data/line/id") == Some(&json!(line_id))) {
        assert_eq!(message.pointer("/data/line/shown/text"), Some(&json!(ear1)), "{}", message["type"]);
    }
}

/// What ear 1 heard is in every message as ear 1 wrote it. (The screen can show today's question about a fact in its place.)
fn heard_as_ever(app: &App, ear1: &str, line_id: &str) {
    for result in app.results.iter().filter(|result| result["line_id"] == line_id) {
        assert_eq!(result["text"], ear1);
        if let Some(made_from) = result["data"].get("made_from") {
            assert_eq!(made_from, ear1);
        }
    }
    for (_, message) in app.seen.iter().filter(|(_, message)| message.pointer("/data/line/id") == Some(&json!(line_id))) {
        assert_eq!(message.pointer("/data/line/heard/text"), Some(&json!(ear1)), "{}", message["type"]);
    }
}

/// The same in Urdu, in Arabic, and in a line of two languages. The place of a mark is counted in the letters of its own script.
#[tokio::test(start_paused = true)]
async fn a_mark_stands_on_its_word_in_urdu_in_arabic_and_in_a_mixed_line() {
    let cases = [
        ("ur", "ہم کل صبح سامان بھیج دیں گے اور رسید بھی", "ہم کل صبح سامان بھیج دیں گے اور رسیدیں بھی", "رسید", "رسیدیں"),
        ("ar", "نرسل البضاعة يوم الخميس القادم مع الفاتورة", "نرسل البضاعة يوم الخميس القادم مع الفواتير", "الفاتورة", "الفواتير"),
        ("ur", "invoice کل بھیج دیں گے اور payment اگلے ہفتے", "invoice کل بھیج دیں گے اور shipment اگلے ہفتے", "payment", "shipment"),
        ("ur", "invoice کل بھیج دیں گے، اور payment اگلے ہفتے۔", "invoice کل بھجوا دیں گے، اور payment اگلے ہفتے۔", "بھیج", "بھجوا"),
    ];
    for (lang, ear1, ear2, word, other) in cases {
        let said = them(lang, ear1, Timed(400, ear2), Silent);
        let (off, on) = (relay(false, |_| {}), relay_on(WordMarks::AsToday, false));
        let (before, after) = (one(&off, &said).await, one(&on, &said).await);
        assert_eq!(marks_of(after.now_shown()), [mark(word, &[word, other])], "{lang}");
        assert_eq!(others(after.now_shown()), others(before.now_shown()), "{lang}: today's facts are as they were");
        assert_eq!(seen(&after, "line.settled"), seen(&before, "line.settled"), "{lang}");
        no_word_changed(&after, ear1, "them-1");
        assert_eq!(clips(&on), clips(&off), "{lang}");
    }
}

/// Point 3 of the card. Where today's rules have a red mark, the vote adds nothing: the number that two ears heard in two ways is today's
/// doubt with today's way to its end, and the call is the call of before, byte for byte.
#[tokio::test(start_paused = true)]
async fn a_mark_of_today_stays_as_it_is() {
    let lines = [
        them("en", "The price is fifty riyals for each box.", Timed(400, "The price is fifteen riyals for each box."), Silent),
        them("en", "They will not open the shop before nine.", Timed(400, "They will open the shop before nine."), Silent),
        them("en", "We send it on Monday at the latest.", Timed(400, "We send it on Sunday at the latest."), Silent),
    ];
    for said in &lines {
        let (off, on) = (relay(false, |_| {}), relay_on(WordMarks::AsToday, false));
        let (before, after) = (one(&off, said).await, one(&on, said).await);
        assert!(before.now_shown()["state"] != "clear", "today has a mark there: {}", said.ear1);
        assert_eq!(after.results, before.results, "{}", said.ear1);
        assert_eq!(after.seen, before.seen, "{}", said.ear1);
        assert_eq!(clips(&on), clips(&off), "{}", said.ear1);
    }
}

/// Two ears that wrote the same words leave nothing behind, and so does a line that nobody heard a second time.
#[tokio::test(start_paused = true)]
async fn without_a_difference_or_without_a_second_ear_the_call_is_the_call_of_before() {
    let lines = [
        them("en", "We can deliver the blue chairs on Monday morning.", Timed(400, "We can deliver the blue chairs on Monday morning."), Silent),
        them("en", "We can deliver the blue chairs on Monday morning.", Timed(400, "we can deliver, the blue chairs on Monday morning"), Silent),
        them("en", "Nobody answered the second question yet.", Fails, Fails),
        them("en", "Call me again after lunch.", Silent, Silent),
    ];
    for said in &lines {
        let (off, on) = (relay(false, |_| {}), relay_on(WordMarks::AsToday, false));
        let (before, after) = (one(&off, said).await, one(&on, said).await);
        assert_eq!(after.results, before.results, "{}", said.ear1);
        assert_eq!(after.seen, before.seen, "{}", said.ear1);
        assert_eq!(clips(&on), clips(&off), "{}", said.ear1);
    }
}

/// Point 4 of the card, the late third ear. The second engine is slower than anybody's patience, so the third one is asked too and answers
/// first: the line is settled with it at the moment of today, and the marks of ear 1 and ear 3 come. Then the second one answers: the vote
/// of all three only adds. The mark that is there stays as it is and is not sent again, and the three marks are one state of the line.
#[tokio::test(start_paused = true)]
async fn the_marks_of_a_line_come_when_its_last_ear_has_answered_and_none_before() {
    let ear1 = "The green door at the end of the long hall stays closed all week.";
    let slow = Timed(1_300, "The green floor at the end of the long wall stays closed all week.");
    let said = them("en", ear1, slow, Plain(200, "The grey door at the end of the long hall stays closed all week."));
    let (off, on) = (relay(false, |_| {}), relay_on(WordMarks::AsToday, false));
    let (before, after) = (one(&off, &said).await, one(&on, &said).await);

    for kind in ["line.final", "line.settled"] {
        assert_eq!(seen(&after, kind), seen(&before, kind), "{kind}: no later than today");
    }
    // While the second ear may still answer, nothing is marked: what it brings to today's rules must find no mark in its way. With
    // its answer no engine hears the line any more, and the marks of all three ears come, one after the other.
    let unsure = seen(&after, "fact.unsure");
    let came: Vec<_> = unsure.iter().map(|(after_ms, message)| (*after_ms, marks_of(&message["data"]["line"]).len())).collect();
    assert_eq!(came, [(1_300, 1), (1_300, 2), (1_300, 3)]);
    assert_eq!(marks_of(&unsure[0].1["data"]["line"]), [mark("green", &["green", "grey"])]);
    let all = [mark("green", &["green", "grey"]), mark("door", &["door", "floor"]), mark("hall", &["hall", "wall"])];
    assert_eq!(marks_of(after.now_shown()), all);
    // The first mark is the same fact as before, with the same name.
    let first = |line: &Value| line["facts"].as_array().expect("facts").iter().find(|fact| fact["kind"] == "word").cloned();
    assert_eq!(first(after.now_shown()), first(&unsure[0].1["data"]["line"]));
    // Nothing was sent twice: one piece of news for each mark, and the relay's answer to what the app said back.
    let new: Vec<&Value> = news(&after).into_iter().filter(|result| result["data"]["fact"].get("id").is_none()).collect();
    assert_eq!(new.iter().map(|result| at(&json!({"shown": {"text": ear1}}), &result["data"]["fact"]["in_shown"])).collect::<Vec<_>>(), ["green", "door", "hall"]);
    assert_eq!(after.now_shown()["state"], "unsure", "one state for the line, however many marks");
    assert_eq!(others(after.now_shown()), others(before.now_shown()));
    no_word_changed(&after, ear1, "them-1");
    assert_eq!(clips(&on), clips(&off));
}

/// The third ear heard what ear 1 heard, and the late second one did not: the mark comes with the late answer, and it says that two ears
/// stand behind the word on the screen.
#[tokio::test(start_paused = true)]
async fn a_mark_says_how_many_ears_stand_behind_each_reading() {
    let ear1 = "Then we speak about the rest of the order.";
    let said = them("en", ear1, Timed(1_300, "Then we speak about the best of the order."), Plain(200, ear1));
    let on = relay_on(WordMarks::AsToday, false);
    let after = one(&on, &said).await;
    assert_eq!(marks_of(after.now_shown()), [mark("rest", &["rest", "best"])]);
    let fact = after.now_shown()["facts"].as_array().expect("facts").iter().find(|fact| fact["kind"] == "word").cloned().expect("the mark");
    let ears: Vec<u64> = fact["readings"].as_array().expect("readings").iter().map(|reading| reading["ears"].as_u64().expect("ears")).collect();
    assert_eq!(ears, [2, 1]);
    assert_eq!(seen(&after, "fact.unsure").iter().map(|(after_ms, _)| *after_ms).collect::<Vec<_>>(), [1_300]);
}

/// An ear that fails is left out, and the two that are there vote. With ear 1 alone there is no mark. And while an engine says nothing
/// at all, it may still answer: the line waits for it, and when it has not answered in the time in which today's keeper takes a mark,
/// the line is the line of the switch "off", to the last message.
#[tokio::test(start_paused = true)]
async fn an_ear_that_fails_is_left_out_and_one_that_says_nothing_is_waited_for() {
    let ear1 = "We can deliver the blue chairs on Monday morning.";
    let other = "We can deliver the new chairs on Monday morning.";
    for (ear2, ear3, heard) in [(Fails, Plain(300, other), true), (Timed(400, other), Fails, true), (Silent, Plain(300, other), false), (Fails, Silent, false), (Silent, Fails, false)] {
        let said = them("en", ear1, ear2, ear3);
        let (off, on) = (relay(false, |_| {}), relay_on(WordMarks::AsToday, false));
        let (before, after) = (one(&off, &said).await, one(&on, &said).await);
        let marks = if heard { vec![mark("blue", &["blue", "new"])] } else { Vec::new() };
        assert_eq!(marks_of(after.now_shown()), marks);
        assert_eq!(seen(&after, "line.settled"), seen(&before, "line.settled"));
        assert_eq!(clips(&on), clips(&off));
        if !heard {
            assert_eq!((&after.results, &after.seen), (&before.results, &before.seen));
        }
    }
}

/// The relay's news of a mark comes a second time, as it does when an app was away for a moment and gets the results of its lines
/// again: the line has one mark, as before.
#[tokio::test(start_paused = true)]
async fn news_of_a_mark_that_comes_twice_is_one_mark() {
    let said = them("en", "We can deliver the blue chairs on Monday morning.", Timed(400, "We can deliver the new chairs on Monday morning."), Silent);
    let on = relay_on(WordMarks::AsToday, false);
    let mut app = one(&on, &said).await;
    let (line, asked) = (app.now_shown().clone(), clips(&on));
    for result in app.results.clone().iter().filter(|result| result["type"] == "result") {
        app.on_result(result).await;
    }
    app.pass(7_000).await;
    assert_eq!(marks_of(app.now_shown()), [mark("blue", &["blue", "new"])]);
    assert_eq!(app.now_shown()["facts"], line["facts"]);
    assert_eq!(clips(&on), asked, "and nobody listens again because of it");
}

/// Two people speak in the same second. Each line has its own vote and gets its own marks.
#[tokio::test(start_paused = true)]
async fn two_lines_of_the_same_second_get_each_their_own_marks() {
    let theirs = "We can deliver the blue chairs on Monday morning.";
    let mine = "Please send me the list of the parts tomorrow.";
    let on = relay_on(WordMarks::AsToday, false);
    let mut app = App::new(&on, RIGHTS).await;
    on.stage.does_first(EAR2, &[does(Timed(400, "We can deliver the new chairs on Monday morning.")), does(Timed(400, "Please send me the list of the cards tomorrow."))]);
    on.stage.does(EAR3, does(Silent));
    app.said = word_times(theirs);
    app.line_of(Side::Them, theirs, "en", "").await;
    app.said = word_times(mine);
    app.line_of(Side::Me, mine, "en", "").await;
    app.pass(7_000).await;
    let last = |id: &str| app.seen.iter().rev().find_map(|(_, message)| message.pointer("/data/line").filter(|line| line["id"] == id)).expect("the line");
    assert_eq!(marks_of(last("them-1")), [mark("blue", &["blue", "new"])]);
    assert_eq!(marks_of(last("me-1")), [mark("parts", &["parts", "cards"])]);
    no_word_changed(&app, theirs, "them-1");
    no_word_changed(&app, mine, "me-1");
}

/// A line in a language that the rule has no table for gets no vote, and an engine that is neither the second nor the third ear of the
/// rule does not vote: the call is the call of before.
#[tokio::test(start_paused = true)]
async fn a_language_without_a_table_and_an_engine_that_is_no_ear_of_the_rule_do_not_vote() {
    let french = them("fr", "Nous livrons les chaises bleues lundi matin.", Timed(400, "Nous livrons les chaises neuves lundi matin."), Silent);
    let (off, on) = (relay(false, |_| {}), relay_on(WordMarks::AsToday, false));
    let (before, after) = (one(&off, &french).await, one(&on, &french).await);
    assert_eq!((&after.results, &after.seen, clips(&on)), (&before.results, &before.seen, clips(&off)));

    // Only ElevenLabs has a key: its engine is the one that hears the line.
    let english = "We can deliver the blue chairs on Monday morning.";
    let with_another = |position: WordMarks| {
        let relay = relay_of(|config| config.ears.word_marks = position);
        relay.ears.vote_by(STAND_IN);
        relay.keys(&["elevenlabs"]);
        relay.stage.does("scribe-v3", says(400, "We can deliver the new chairs on Monday morning."));
        relay
    };
    let (off, on) = (with_another(WordMarks::Off), with_another(WordMarks::AsToday));
    let line = |relay: Relay| async move {
        let mut app = App::new(&relay, RIGHTS).await;
        app.said = word_times(english);
        app.line_of(Side::Them, english, "en", "").await;
        app.pass(7_000).await;
        (app.results, app.seen, clips(&relay))
    };
    let (before, after) = (line(off).await, line(on).await);
    assert_eq!(before.2.iter().map(|clip| clip.0).collect::<Vec<_>>(), ["scribe-v3"]);
    assert_eq!(after, before);
}

/// The rule breaks. The line has what it has today, the call goes on, and the next line is heard as ever.
#[tokio::test(start_paused = true)]
async fn a_vote_that_breaks_leaves_the_line_as_it_is_today() {
    fn breaks(_: &Line<'_>) -> Vec<Mark> {
        panic!("the stand-in for a rule that breaks")
    }
    let lines = [
        them("en", "We can deliver the blue chairs on Monday morning.", Timed(400, "We can deliver the new chairs on Monday morning."), Silent),
        them("en", "The price is fifty riyals for each box.", Timed(400, "The price is fifteen riyals for each box."), Silent),
    ];
    let (off, on) = (relay(false, |_| {}), relay_on(WordMarks::AsToday, false));
    on.ears.vote_by(Rule { marks: breaks, needs_ear3: two_differ });
    let (before, after) = (several(&off, &lines).await, several(&on, &lines).await);
    assert_eq!((&after.results, &after.seen, clips(&on)), (&before.results, &before.seen, clips(&off)));
}

// ---- A number, a day, a name and a "not" under a mark ----
//
// The real rule can put a mark on a word that both other ears wrote like ear 1, when it is not sure of them, and on one that an ear wrote in
// letters that may not be shown. These stand-ins do that for one word of the line.

/// The words that the stand-ins below aim at: an amount, a weekday, a name and a "not".
const AIMS: [&str; 4] = ["fifty", "monday", "karim", "not"];

#[derive(Clone, Copy)]
enum Way {
    /// The second ear heard something else, in letters that may not be shown.
    Hidden,
    /// The second ear heard no word there.
    Nothing,
    /// The second ear heard the word that comes next in its line.
    Next,
    /// The second ear heard the end of its line there, which is another value of the same kind in the lines below.
    End,
}

fn aimed(line: &Line<'_>, way: Way) -> Vec<Mark> {
    let (ear1, ear2) = (line.ear(Ear::One), line.ear(Ear::Two));
    let Some(k) = ear1.iter().position(|word| AIMS.contains(&key(word).as_str())).filter(|_| !ear2.is_empty()) else { return Vec::new() };
    let (from, to) = on_the_screen(line, (k, k + 1));
    if line.marked.iter().any(|(a, b)| *a < to && from < *b) {
        return Vec::new();
    }
    let own = Reading { ears: vec![Ear::One], from: k, to: k + 1 };
    let theirs = |from: usize, to: usize| Reading { ears: vec![Ear::Two], from: from.min(ear2.len()), to: to.min(ear2.len()) };
    let (readings, hidden) = match way {
        Way::Hidden => (vec![own], vec![Ear::Two]),
        Way::Nothing => (vec![own, theirs(k, k)], Vec::new()),
        Way::Next => (vec![own, theirs(k + 1, k + 2)], Vec::new()),
        Way::End => (vec![own, theirs(ear2.len() - if key(&ear1[k]) == "fifty" { 2 } else { 1 }, ear2.len())], Vec::new()),
    };
    vec![Mark { on: (from, to), columns: (k, k + 1), readings, hidden, hard: Vec::new(), chance: None }]
}

fn hides(line: &Line<'_>) -> Vec<Mark> {
    aimed(line, Way::Hidden)
}

fn hears_nothing(line: &Line<'_>) -> Vec<Mark> {
    aimed(line, Way::Nothing)
}

fn hears_the_next_word(line: &Line<'_>) -> Vec<Mark> {
    aimed(line, Way::Next)
}

fn hears_the_end(line: &Line<'_>) -> Vec<Mark> {
    aimed(line, Way::End)
}

type Votes = fn(&Line<'_>) -> Vec<Mark>;
const WAYS: [(&str, Votes); 4] = [("hidden", hides), ("nothing", hears_nothing), ("the next word", hears_the_next_word), ("the end", hears_the_end)];

/// An amount, a weekday, a name and a "not", each in a line that both ears wrote in the same way, so that today nothing is in doubt.
const FACTS: [(&str, &str); 4] = [
    ("amount", "The price is fifty riyals and the deposit is ninety riyals."),
    ("weekday", "We deliver on Monday and they pay on Friday."),
    ("name", "Please ask Karim and then call Salma."),
    ("not", "They will not open the shop before nine."),
];

async fn with_names(relay: &Relay, said: &Said, of_today: bool) -> App {
    let mut app = App::new(relay, RIGHTS).await;
    app.of_today = of_today;
    app.put("names", json!([{"id": "n1", "kind": "person", "forms": ["Karim"]}, {"id": "n2", "kind": "person", "forms": ["Salma"]}])).await;
    relay.stage.does(EAR2, does(said.ear2));
    relay.stage.does(EAR3, does(said.ear3));
    app.said = word_times(said.ear1);
    app.line_of(said.side, said.ear1, said.lang, "").await;
    app.pass(7_000).await;
    app
}

/// A number, a day, a name and a "not" are today's alone. Whatever a rule says about such a fact (another ear heard something that may
/// not be shown, no word, the next word, another value of the same kind), the vote never touches it, in an app of today and in one that
/// knows the marks: the call is the call of the switch "off", to the last message and the last clip, also a minute later. So every
/// check that today's rules make of it, and every answer they get, is what it is today.
#[tokio::test(start_paused = true)]
async fn a_number_a_day_a_name_and_a_not_are_todays_alone_whatever_the_rule_says() {
    for (kind, ear1) in FACTS {
        let said = them("en", ear1, Timed(400, ear1), Silent);
        for of_today in [true, false] {
            let off = relay(false, |_| {});
            let mut before = with_names(&off, &said, of_today).await;
            assert_eq!(before.now_shown()["facts"][0]["kind"], kind);
            before.pass(60_000).await;
            for (way, rule) in WAYS {
                let on = relay(false, |config| config.ears.word_marks = WordMarks::AsToday);
                on.ears.vote_by(Rule { marks: rule, needs_ear3: two_differ });
                let mut after = with_names(&on, &said, of_today).await;
                after.pass(60_000).await;
                let what = format!("{kind}, {way}, an app of today: {of_today}");
                assert_eq!((&after.results, &after.seen, clips(&on)), (&before.results, &before.seen, clips(&off)), "{what}");
            }
        }
    }
}

/// What a later ear brings is today's, as with the switch "off". The first answer differs from ear 1 in an ordinary word beside a fact
/// or where a fact will be; then another engine answers with another number, a new number or a "not". The ears vote only when no
/// engine hears the line any more, and never on a fact of today: today's question with both readings comes as it comes with the switch
/// off, with today's checks and today's clips. Both ways round, with a rule that marks every word that differs and with the rule of
/// the product.
#[tokio::test(start_paused = true)]
async fn what_a_later_ear_brings_is_todays_as_with_the_switch_off() {
    // ear 1, the answer that comes first, the answer that comes later, and a word that the question of today must show.
    let cases = [
        ("It costs fifty riyals for each box.", "It costs fifty royals for each box.", "It costs fifteen riyals for each box.", "15"),
        ("It costs a lot for each box.", "It costs a lots for each box.", "It costs a 100 riyals for each box.", "100"),
        ("We meet at nine in the morning.", "We meet at nine in the mornings.", "We meet at five in the morning.", "five"),
        ("They will open the shop before noon.", "They will reopen the shop before noon.", "They will not open the shop before noon.", "not"),
    ];
    for (ear1, first, later, must_show) in cases {
        // The third ear at 200 ms and a late second one, and the second ear at 1,000 ms with the third one 2.5 s behind it.
        for said in [them("en", ear1, Timed(1_300, later), Plain(200, first)), them("en", ear1, Timed(1_000, first), Plain(3_500, later))] {
            let off = relay(false, |_| {});
            let mut before = one(&off, &said).await;
            before.pass(20_000).await;
            let shown = before.now_shown()["shown"]["text"].as_str().expect("words").to_owned();
            assert!(shown.contains(must_show), "today: {shown}");
            for own in [false, true] {
                let on = if own { relay(false, |config| config.ears.word_marks = WordMarks::AsToday) } else { relay_on(WordMarks::AsToday, false) };
                let mut after = one(&on, &said).await;
                after.pass(20_000).await;
                let what = format!("{ear1}, the rule of the product: {own}");
                assert_eq!(after.now_shown()["shown"]["text"], shown.as_str(), "{what}");
                assert_eq!(others(after.now_shown()), others(before.now_shown()), "{what}");
                assert_eq!(clips(&on), clips(&off), "{what}");
                heard_as_ever(&after, ear1, "them-1");
            }
            // In the position "every line" the third ear is asked by the relay itself: the same question, and never fewer checks.
            let all = relay_on(WordMarks::EveryLine, false);
            let mut after = one(&all, &said).await;
            after.pass(20_000).await;
            assert_eq!(after.now_shown()["shown"]["text"], shown.as_str(), "{ear1}, every line");
            assert_eq!(others(after.now_shown()), others(before.now_shown()), "{ear1}, every line");
            assert!(clips(&all).len() >= clips(&off).len(), "{ear1}, every line");
        }
    }
}

/// Only a person ends a mark. Our user taps "Listen again" on the marked word: that is heard again as on every other day (his tap, and the
/// price of a tap), and when the ears hear the word of the screen, it is clear and the mark is gone.
#[tokio::test(start_paused = true)]
async fn when_our_user_asks_for_it_a_marked_word_is_heard_again() {
    let ear1 = "We can deliver the blue chairs on Monday morning.";
    let said = them("en", ear1, Timed(400, "We can deliver the new chairs on Monday morning."), Silent);
    let on = relay_on(WordMarks::AsToday, false);
    let mut app = one(&on, &said).await;
    assert_eq!(marks_of(app.now_shown()), [mark("blue", &["blue", "new"])]);
    let (asked, at) = (clips(&on).len(), app.now_shown()["facts"][0]["in_shown"].clone());

    on.stage.does(EAR2, says(300, ear1));
    on.stage.does(EAR3, says(300, ear1));
    app.command("line.listen_again", json!({"line_id": "them-1", "at": at})).await;
    app.pass(8_000).await;
    assert!(clips(&on).len() > asked, "the relay listened");
    let word = app.now_shown()["facts"].as_array().expect("facts").iter().find(|fact| fact["kind"] == "word").cloned().expect("the word");
    assert_eq!((&word["state"], &word["value"]), (&json!("clear"), &json!("blue")), "{}", app.now_shown());
    assert_eq!(app.now_shown()["shown"]["text"], ear1);
}

/// The same whatever became of the mark: the app shows it, it came a moment too late for the app's keeper, or the relay has sent none any
/// more. In the second case nobody has seen a mark, and only the relay knows that it has sent one for this place. When our user asks for the
/// word, the ears listen. Two ears wrote the other word at first. Where the app shows that, two stand against two, and the word stays unsure.
#[tokio::test(start_paused = true)]
async fn a_word_is_heard_again_when_our_user_asks_for_it_also_when_its_mark_came_too_late() {
    let ear1 = "We can deliver the blue chairs on Monday morning.";
    let other = "We can deliver the new chairs on Monday morning.";
    let mut became = BTreeSet::new();
    for last_ear_ms in (4_500..=6_100).step_by(50) {
        let on = relay_on(WordMarks::AsToday, false);
        let mut app = one(&on, &them("en", ear1, Timed(1_300, other), Plain(last_ear_ms, other))).await;
        let is_sent = news(&app).iter().any(|result| result["data"]["vote"] == true);
        let is_shown = !marks_of(app.now_shown()).is_empty();
        became.insert((is_sent, is_shown));

        let asked = clips(&on).len();
        on.stage.does(EAR2, says(300, ear1));
        on.stage.does(EAR3, says(300, ear1));
        app.command("line.listen_again", json!({"line_id": "them-1", "at": [19, 23]})).await;
        app.pass(8_000).await;
        assert!(clips(&on).len() > asked, "{last_ear_ms} ms: nobody listened");
        let word = app.now_shown()["facts"].as_array().expect("facts").iter().find(|fact| fact["kind"] == "word").cloned().expect("the word");
        let ends = if is_shown { "unsure" } else { "clear" };
        assert_eq!((&word["state"], &word["value"]), (&json!(ends), &json!("blue")), "{last_ear_ms} ms: {}", app.now_shown());
    }
    assert_eq!(became, BTreeSet::from([(true, true), (true, false), (false, false)]), "a mark that was sent, and whether the app shows it");
}

// ---- The whole pretend call with the switch on ----

/// What the rule gave back, each time it was asked: the letters of ear 1's line, and how many marks. Only the test of the whole call
/// uses it, one call after the other.
static RETURNED: std::sync::Mutex<Vec<(String, usize)>> = std::sync::Mutex::new(Vec::new());

fn letters(text: &str) -> String {
    text.chars().filter(|c| c.is_alphanumeric()).flat_map(char::to_lowercase).collect()
}

fn counted(line: &Line<'_>) -> Vec<Mark> {
    count(line, stand_in(line))
}

/// The rule of the product itself, as this version of the code has it.
fn own_counted(line: &Line<'_>) -> Vec<Mark> {
    count(line, madad_core::word_marks::marks(line))
}

fn count(line: &Line<'_>, marks: Vec<Mark>) -> Vec<Mark> {
    let ear1: String = line.ear(Ear::One).iter().map(|word| letters(word.text)).collect();
    RETURNED.lock().expect("the list").push((ear1, marks.len()));
    marks
}

/// The id that the app gives each line of the pretend call.
fn ids() -> Vec<String> {
    let (mut me, mut them) = (0, 0);
    let id = |said: &Said| match said.side {
        Side::Me => {
            me += 1;
            format!("me-{me}")
        }
        Side::Them => {
            them += 1;
            format!("them-{them}")
        }
    };
    CALL.iter().map(id).collect()
}

/// The marks of the vote that the relay sent for a line: the new words, and the facts of the line that went red by one.
fn sent_for(app: &App, id: &str) -> (Vec<Value>, Vec<String>) {
    let of_it: Vec<&Value> = news(app).into_iter().filter(|result| result["line_id"] == id && result["data"]["vote"] == true).collect();
    let words = of_it.iter().filter(|result| result["data"]["fact"].get("id").is_none()).map(|result| result["data"]["fact"]["in_heard"].clone()).collect();
    // A fact of the line goes red first, and then it is a question. (The relay's answer to what the app says back about a mark is no mark.)
    let red = of_it.iter().filter(|result| result["data"]["fact"]["state"] == "checking");
    let facts: Vec<String> = red.filter_map(|result| result["data"]["fact"]["id"].as_str()).map(str::to_owned).collect();
    (words, facts)
}

/// The marks of each line: as many as the rule gave back for it, each one in the line that the windows show. And what ear 1 heard is
/// what it wrote, in every message. Gives back how many marks there are.
fn marks_are_those_of_the_rule(app: &App, lines: &[Said], ids: &[String], returned: &[(String, usize)], what: &str) -> usize {
    let mut all = 0;
    for (said, id) in lines.iter().zip(ids) {
        heard_as_ever(app, said.ear1, id);
        let found: usize = returned.iter().filter(|(ear1, _)| *ear1 == letters(said.ear1)).map(|(_, marks)| marks).sum();
        let (words, facts) = sent_for(app, id);
        assert_eq!(words.len() + facts.len(), found, "{what}, {id}");
        let line = app.seen.iter().rev().find_map(|(_, message)| message.pointer("/data/line").filter(|line| line["id"] == id.as_str())).expect("the line");
        let shown = line["facts"].as_array().expect("facts");
        for place in &words {
            assert!(shown.iter().any(|fact| fact["kind"] == "word" && fact["state"] == "unsure" && fact["in_heard"] == *place), "{what}, {id}: {place}");
        }
        for fact in &facts {
            assert!(shown.iter().any(|shown| shown["id"] == fact.as_str() && shown["state"] == "ask"), "{what}, {id}: {fact}");
        }
        all += found;
    }
    all
}

/// Lines on which the two other ears stand together against the first one, in English, Urdu, Arabic and mixed. There the rule of
/// the product has something to say, whatever it thinks of one ear against one.
const TWO_AGAINST_ONE: &[Said] = &[
    them(
        "en",
        "The green door at the end of the long hall stays closed all week.",
        Timed(1_300, "The grey door at the end of the long hall stays closed all week."),
        Plain(200, "The grey door at the end of the long hall stays closed all week."),
    ),
    them(
        "en",
        "We can deliver the blue chairs on Monday morning.",
        Timed(400, "We can deliver the new chairs on Monday morning."),
        Plain(300, "We can deliver the new chairs on Monday morning."),
    ),
    them(
        "ur",
        "ہم کل صبح سامان بھیج دیں گے اور رسید بھی",
        Timed(400, "ہم کل صبح سامان بھیج دیں گے اور رسیدیں بھی"),
        Plain(300, "ہم کل صبح سامان بھیج دیں گے اور رسیدیں بھی"),
    ),
    them(
        "ar",
        "نرسل البضاعة يوم الخميس القادم مع الفاتورة",
        Timed(1_300, "نرسل البضاعة يوم الخميس القادم مع الفواتير"),
        Plain(200, "نرسل البضاعة يوم الخميس القادم مع الفواتير"),
    ),
    them(
        "ur",
        "invoice کل بھیج دیں گے اور payment اگلے ہفتے",
        Timed(400, "invoice کل بھیج دیں گے اور shipment اگلے ہفتے"),
        Plain(300, "invoice کل بھیج دیں گے اور shipment اگلے ہفتے"),
    ),
];

/// The last point of the proof. One whole pretend call with the switch on, in both positions, with and without early clips: English,
/// Urdu, Arabic and mixed lines, our user's lines, an ear that is late, one that fails, both silent, and the end of the call in the
/// middle of a line. Everything of the call of before is there, at its time. No word that ear 1 heard is another one in any message.
/// The marks are those that the rule found, counted line by line. And the money is the money of before; in the position "every line"
/// there is the third ear's clip for the other side's lines on which the first two differ, and nothing else.
#[tokio::test(start_paused = true)]
async fn a_whole_call_with_the_switch_on_has_all_of_before_and_the_marks_that_the_rule_found() {
    let stand_in = Rule { marks: counted, needs_ear3: two_differ };
    let own = Rule { marks: own_counted, needs_ear3: madad_core::word_marks::needs_ear3 };
    let positions = [(WordMarks::AsToday, false), (WordMarks::AsToday, true), (WordMarks::EveryLine, false), (WordMarks::EveryLine, true)];
    for ((position, early), (rule, is_own)) in positions.into_iter().flat_map(|position| [(position, (stand_in, false)), (position, (own, true))]) {
        let what = format!("{position:?}, early clips: {early}, the rule of the product: {is_own}");
        let off = relay(early, |_| {});
        let before = call(&off).await;
        RETURNED.lock().expect("the list").clear();
        let on = relay(early, |config| config.ears.word_marks = position);
        on.ears.vote_by(rule);
        let after = call(&on).await;
        let returned = RETURNED.lock().expect("the list").clone();

        // Everything that a window got in the call of before, it gets now, at the same moment and in the same order.
        let kinds = |app: &App| app.seen.iter().map(|(after_ms, message)| (*after_ms, message["type"].as_str().expect("a type").to_owned(), message.pointer("/data/line/id").cloned())).collect::<Vec<_>>();
        let (was, is) = (kinds(&before), kinds(&after));
        let mut rest = is.iter();
        for message in &was {
            assert!(rest.any(|now| now == message), "{what}: {message:?} is missing or late");
        }
        // And a line is final and settled with the words and the facts of before (the number of a message counts the marks before it).
        for kind in ["line.final", "line.settled"] {
            let data = |app: &App| seen(app, kind).into_iter().map(|(after_ms, message)| (after_ms, message["data"].clone())).collect::<Vec<_>>();
            assert_eq!(data(&after), data(&before), "{what}: {kind}");
        }

        let all = marks_are_those_of_the_rule(&after, CALL, &ids(), &returned, &what);
        if !is_own {
            assert_eq!(all, 5, "{what}");
        }

        // The money.
        let (was, mut is) = (clips(&off), clips(&on));
        if position == WordMarks::AsToday {
            assert_eq!(is, was, "{what}");
        } else {
            for clip in &was {
                let at = is.iter().position(|now| now == clip).unwrap_or_else(|| panic!("{what}: a clip of before is missing"));
                is.remove(at);
            }
            assert!(is.iter().all(|(engine, _)| *engine == EAR3), "{what}: {is:?}");
            assert!(is_own || is.len() == 2, "{what}: the blue chairs and the mixed line, {is:?}");
        }
        // The keeper ends each mark as a doubt that nobody solved, and says so: the jobs of before, and that one.
        let others = |app: &App| app.jobs.iter().copied().filter(|job| *job != "stop_listening").collect::<Vec<_>>();
        assert_eq!(others(&after), others(&before), "{what}");
    }

    // The rule of the product on lines where two ears stand against one: whatever it gives back is what the windows show, mark for
    // mark, and no word of a line is another one.
    for position in [WordMarks::AsToday, WordMarks::EveryLine] {
        RETURNED.lock().expect("the list").clear();
        let on = relay(false, |config| config.ears.word_marks = position);
        on.ears.vote_by(own);
        let after = several(&on, TWO_AGAINST_ONE).await;
        let returned = RETURNED.lock().expect("the list").clone();
        let ids: Vec<String> = (1..=TWO_AGAINST_ONE.len()).map(|n| format!("them-{n}")).collect();
        marks_are_those_of_the_rule(&after, TWO_AGAINST_ONE, &ids, &returned, &format!("{position:?}, two against one"));
        for (said, id) in TWO_AGAINST_ONE.iter().zip(&ids) {
            no_word_changed(&after, said.ear1, id);
        }
    }
}

/// Today's rules hold some words for a quiet check of their own, "morning" against "evening" in Urdu: grey, and clear when the check
/// hears the word of the screen. Such a word is a fact of today, and its check is today's: the vote does not touch it, and the call is
/// the call of the switch "off", to the last message and the last clip.
#[tokio::test(start_paused = true)]
async fn a_word_that_today_holds_for_a_quiet_check_is_todays_alone() {
    let ear1 = "ہم کل صبح سامان بھیج دیں گے";
    let said = them("ur", ear1, Timed(400, "ہم کل شام سامان بھیج دیں گے"), Plain(300, ear1));
    let word = |message: &Value| message.pointer("/data/line/facts")?.as_array()?.iter().find(|fact| fact["kind"] == "word").cloned();
    let states = |app: &App| app.seen.iter().filter_map(|(_, message)| word(message)).map(|fact| fact["state"].as_str().expect("a state").to_owned()).collect::<Vec<_>>();
    for of_today in [true, false] {
        let play = |relay: Relay| async move {
            let mut app = App::new(&relay, RIGHTS).await;
            app.of_today = of_today;
            relay.stage.does(EAR2, does(said.ear2));
            relay.stage.does(EAR3, does(said.ear3));
            app.said = word_times(ear1);
            app.line_of(Side::Them, ear1, "ur", "").await;
            app.pass(60_000).await;
            let clips = clips(&relay);
            (app, clips)
        };
        let ((before, was), (after, is)) = (play(relay(false, |_| {})).await, play(relay_on(WordMarks::AsToday, false)).await);
        assert_eq!(states(&before).last().map(String::as_str), Some("clear"), "today: {:?}", states(&before));
        assert_eq!((&after.results, &after.seen, is), (&before.results, &before.seen, was), "an app of today: {of_today}");
    }
}

/// Point 7 of the card, the second position of the switch. The third ear hears a line of the other side too when the second one has
/// answered and the rule says that the two differ: one clip more, the same clip, and then the vote of three. Not when the two agree,
/// not for a line of our user, and a line is settled when it is settled today.
#[tokio::test(start_paused = true)]
async fn in_the_position_every_line_the_third_ear_hears_what_two_do_not_agree_on() {
    let ear1 = "We can deliver the blue chairs on Monday morning.";
    let (ear2, ear3) = ("We can deliver the new chairs on Monday morning.", "We can deliver the blue shares on Monday morning.");
    let engines = |relay: &Relay| clips(relay).iter().map(|clip| clip.0).collect::<Vec<_>>();

    let differ = them("en", ear1, Timed(400, ear2), Plain(300, ear3));
    let (today, all) = (relay_on(WordMarks::AsToday, false), relay_on(WordMarks::EveryLine, false));
    let (before, after) = (one(&today, &differ).await, one(&all, &differ).await);
    assert_eq!((engines(&today), engines(&all)), (vec![EAR2], vec![EAR2, EAR3]));
    assert_eq!(clips(&all)[1].1, clips(&all)[0].1, "the same clip");
    assert_eq!(marks_of(before.now_shown()), [mark("blue", &["blue", "new"])]);
    assert_eq!(marks_of(after.now_shown()), [mark("blue", &["blue", "new"]), mark("chairs", &["chairs", "shares"])]);
    let settled = |app: &App| seen(app, "line.settled").into_iter().map(|(after_ms, message)| (after_ms, message["data"].clone())).collect::<Vec<_>>();
    assert_eq!(settled(&after), settled(&before));
    no_word_changed(&after, ear1, "them-1");

    // The two agree, or it is a line of our user: the call of the first position, to the last clip.
    for said in [them("en", ear1, Timed(400, ear1), Plain(300, ear3)), me("en", ear1, Timed(400, ear2), Plain(300, ear3))] {
        let (today, all) = (relay_on(WordMarks::AsToday, false), relay_on(WordMarks::EveryLine, false));
        let (before, after) = (one(&today, &said).await, one(&all, &said).await);
        assert_eq!((&after.results, &after.seen, clips(&all)), (&before.results, &before.seen, clips(&today)));
    }
}

/// The app is away for a moment while the second ear still listens, and comes back on a new connection; later it comes back once
/// more. It gets the answer and the mark, the line has one mark, and no engine was asked a second time.
#[tokio::test(start_paused = true)]
async fn an_app_that_comes_back_has_the_mark_once() {
    let ear1 = "We can deliver the blue chairs on Monday morning.";
    let on = relay_on(WordMarks::AsToday, false);
    let mut app = App::new(&on, RIGHTS).await;
    on.stage.does(EAR2, does(Timed(400, "We can deliver the new chairs on Monday morning.")));
    on.stage.does(EAR3, does(Silent));
    app.said = word_times(ear1);
    app.line_of(Side::Them, ear1, "en", "").await;
    app.pass(200).await;
    for n in [2, 3] {
        app.moves_without_a_deal(&on, &CallClaims { n, ..claims(RIGHTS, THE_CALL, "user-1") }).await;
        app.pass(7_000).await;
        assert_eq!(marks_of(app.now_shown()), [mark("blue", &["blue", "new"])], "ticket {n}");
        assert_eq!(clips(&on).len(), 1, "ticket {n}");
        no_word_changed(&app, ear1, "them-1");
    }
}

/// Urdu talk that the second ear wrote wholly in Hindi letters, and the third ear heard another sum than the first one. The rule lays
/// an ear in Hindi letters behind the others and never against them, so as a voter it would keep the line without a mark. It never
/// votes: today's relay takes such an answer for none and asks the next engine, which is the third ear, and the vote gets it as an ear
/// that is missing. So the third ear is asked, the sum is a question with both sums, a word that only the third ear wrote in another
/// way has its mark, and no Hindi letter is in any message. With the rule of the product, a customer has the call of the switch "off".
#[tokio::test(start_paused = true)]
async fn urdu_talk_that_an_ear_wrote_in_hindi_letters_is_voted_by_the_other_ears() {
    // Invented.
    let ear1 = "میں نے پانچ سو روپے دیے تھے اور رسید بھی";
    let (hindi, other) = ("मैं ने नौ सौ रुपये दिए थे और रसीद भी", "میں نے نو سو روپے دیے تھے اور رسیدیں بھی");
    let (second, third) = (them("ur", ear1, Timed(400, hindi), Plain(300, other)), them("ur", ear1, Timed(400, other), Plain(300, hindi)));
    let has_hindi = |app: &App| format!("{:?}{:?}", app.results, app.seen).chars().any(|c| ('\u{0900}'..='\u{097f}').contains(&c));
    let sum = |app: &App| {
        let facts = others(app.now_shown());
        let values: Vec<Value> = facts[0]["readings"].as_array().expect("readings").iter().map(|reading| reading["value"].clone()).collect();
        (facts.len(), facts[0]["kind"].clone(), facts[0]["state"].clone(), values)
    };
    let a_question = (1, json!("amount"), json!("ask"), vec![json!(500), json!(900)]);

    // The rule of the product. Off, and both positions of the switch.
    let off = relay(false, |_| {});
    let before = one(&off, &second).await;
    assert_eq!(&clips(&off)[..2], [(EAR2, 2_600), (EAR3, 2_600)], "today the third ear is asked when the second one wrote in Hindi letters");
    assert_eq!(sum(&before), a_question);
    assert!(!has_hindi(&before));
    for position in [WordMarks::AsToday, WordMarks::EveryLine] {
        let on = relay(false, |config| config.ears.word_marks = position);
        let after = one(&on, &second).await;
        assert_eq!((&after.results, &after.seen, clips(&on)), (&before.results, &before.seen, clips(&off)), "{position:?}");
        heard_as_ever(&after, ear1, "them-1");

        // The Hindi letters as the third ear beside a second one: the sum is a question, and nothing of the third ear is shown.
        let on = relay(false, |config| config.ears.word_marks = position);
        let after = one(&on, &third).await;
        assert_eq!(sum(&after), a_question, "{position:?}");
        assert!(!has_hindi(&after), "{position:?}");
        heard_as_ever(&after, ear1, "them-1");
    }

    // A rule that marks every word that another ear wrote in another way. An ear in Hindi letters would mark every word of the line:
    // it marks none. The one word that the other ear wrote in another way has its mark, with the two readings, each of one ear.
    for position in [WordMarks::AsToday, WordMarks::EveryLine] {
        for said in [&second, &third] {
            let on = relay_on(position, false);
            let after = one(&on, said).await;
            assert_eq!(marks_of(after.now_shown()), [mark("رسید", &["رسید", "رسیدیں"])], "{position:?}");
            let word = after.now_shown()["facts"].as_array().expect("facts").iter().find(|fact| fact["kind"] == "word").expect("the mark");
            let ears: Vec<&Value> = word["readings"].as_array().expect("readings").iter().map(|reading| &reading["ears"]).collect();
            assert_eq!(ears, [&json!(1), &json!(1)], "{position:?}");
            assert_eq!(sum(&after), a_question, "{position:?}");
            assert!(!has_hindi(&after), "{position:?}");
            assert!(clips(&on).iter().any(|clip| clip.0 == EAR3), "{position:?}");
            heard_as_ever(&after, ear1, "them-1");
        }
    }
}
