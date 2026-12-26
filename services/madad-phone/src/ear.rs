//! A call's first ear for Kotlin (`mobile/app/src/main/java/com/echoledger/mobile/madad/ear/EarLibrary.kt`): what its
//! speech streams say comes in as it came, the words for the call's record go out. The rules stand in madad-ear, the same
//! ones the computer has.
//!
//! # What comes back
//!
//! Text in lines, in the order in which everything has to go into the call's record.
//!
//! | Line | Meaning |
//! |---|---|
//! | `n<ms>` | always first: when `tick` is due, on the steady clock; `n-1`: nothing is due |
//! | `w<line> <input>` | the words of a line, by the ear's own number of it (`KeptCall.heard`) |
//! | `a<input>` | something else about the call (`KeptCall.app`) |
//! | `s<ms> <language>` | the other people speak that language, not the one that was asked for: since then in the recording |
//! | `o<ms>` | the language that was picked is not the one that is spoken, it seems: to be asked for as a hint only |
//! | `b<place>` | the rules broke there. The streams go on and a new ear hears them: what follows tells the record so |
//!
//! A handle is an [`Ear`] that Kotlin made with `create` and gives back with `close`. Between the two one thread uses it.

use std::fmt::Write;

use jni::JNIEnv;
use jni::objects::{JByteArray, JClass};
use jni::sys::{jboolean, jfloat, jint, jlong};
use madad_core::names::{NameIn, NameList};
use madad_ear::speaks::{Heard, Speaks};
use madad_ear::{Channel, Engine, FirstEar};
use madad_record::Input;
use madad_record::input::Break;
use madad_record::keeper::Now;
use madad_record::record::Side;

use crate::fault::guarded;

/// So often a new ear takes the place of a broken one. Then the call goes on without its words.
const BEGINNINGS: u32 = 3;

struct Stream {
    channel: Channel,
    run: u64,
    engine: Engine,
    /// Its sound goes to the next one already; only its last words still come.
    moved_on: bool,
}

/// The first ear of the call that runs, and what a new one needs when it breaks.
pub struct Ear {
    /// None: it broke too often.
    ear: Option<FirstEar>,
    everybody: bool,
    streams: Vec<Stream>,
    names: Option<Vec<NameIn>>,
    /// Which language each side goes on in. It knows no words, so what breaks the ear does not break it.
    speaks: Speaks,
    loudspeaker: bool,
    /// The highest number a line has: a new ear begins behind it.
    newest: u64,
    broke: u32,
}

impl Ear {
    /// `everybody`: the call has one track with all voices.
    pub fn new(everybody: bool) -> Self {
        let ear = Some(FirstEar::new(everybody));
        Self { ear, everybody, streams: Vec::new(), names: None, speaks: Speaks::default(), loudspeaker: false, newest: 0, broke: 0 }
    }

    /// The names of the call, as the record takes them (`{"in":"names","data":[…]}`). Anything else changes nothing.
    pub fn names(&mut self, now: Now, input: &str) -> String {
        let Ok(Input::Names(names)) = serde_json::from_str(input) else { return self.with(now, |_| Vec::new()) };
        let names: Vec<NameIn> = names.into_iter().map(|name| NameIn { id: name.id, kind: name.kind, forms: name.forms }).collect();
        // A person typed them. When they break the ear, the next one goes on without any.
        self.names = None;
        let broke = self.broke;
        let answer = self.with(now, |ear| {
            ear.names(NameList::new(&names));
            Vec::new()
        });
        if self.broke == broke {
            self.names = Some(names);
        }
        answer
    }

    /// The languages the streams are asked for from here on, ours and theirs; empty: nobody knows it. `picked`: somebody
    /// chose it for this call, so the engine keeps to it.
    pub fn asked(&mut self, now: Now, me: &str, them: &str, picked: bool) -> String {
        for (side, language) in [(Side::Me, me), (Side::Them, them)] {
            self.speaks.asked(side, Some(language).filter(|language| !language.is_empty()), picked);
        }
        self.with(now, |_| Vec::new())
    }

    pub fn loudspeaker(&mut self, now: Now, on: bool) -> String {
        self.loudspeaker = on;
        self.with(now, |ear| {
            ear.loudspeaker(on, now);
            Vec::new()
        })
    }

    pub fn level(&mut self, now: Now, side: Channel, rms: f32) -> String {
        self.with(now, |ear| {
            ear.level(side, now, rms);
            Vec::new()
        })
    }

    pub fn start(&mut self, now: Now) -> String {
        self.with(now, |ear| ear.start(now))
    }

    /// `protocol`: how the grant of the stream names its engine. A stream of another engine is heard by nobody.
    pub fn opened(&mut self, now: Now, side: Channel, run: u64, protocol: &str) -> String {
        let engine = match protocol {
            "soniox_rt_header" | "soniox_rt" => Engine::Soniox,
            "assemblyai_v3" => Engine::AssemblyAi,
            "elevenlabs_realtime" => Engine::ElevenLabs,
            _ => return self.with(now, |_| Vec::new()),
        };
        self.streams.push(Stream { channel: side, run, engine, moved_on: false });
        self.with(now, |ear| {
            ear.opened(side, run, engine);
            Vec::new()
        })
    }

    pub fn heard(&mut self, now: Now, side: Channel, run: u64, base_ms: u64, message: &str) -> String {
        self.with(now, |ear| ear.heard(side, run, base_ms, now, message))
    }

    pub fn moved(&mut self, now: Now, side: Channel, from: u64, to: u64) -> String {
        for stream in self.streams.iter_mut().filter(|stream| stream.channel == side && stream.run == from) {
            stream.moved_on = true;
        }
        self.with(now, |ear| ear.moved(side, from, to, now))
    }

    pub fn ended(&mut self, now: Now, side: Channel, run: u64, lost: bool) -> String {
        self.streams.retain(|stream| stream.channel != side || stream.run != run);
        self.with(now, |ear| ear.ended(side, run, lost, now))
    }

    pub fn tick(&mut self, now: Now) -> String {
        self.with(now, |ear| ear.tick(now))
    }

    fn with(&mut self, now: Now, work: impl FnOnce(&mut FirstEar) -> Vec<Input>) -> String {
        let Some(mut ear) = self.ear.take() else { return "n-1\n".to_string() };
        let done = guarded(move || {
            let told = work(&mut ear);
            let text = answer(ear.due(), &told);
            (ear, text, told)
        });
        match done {
            Ok((ear, text, told)) => {
                self.newest = ear.newest();
                self.ear = Some(ear);
                text + &guarded(|| self.languages(&told)).unwrap_or_default()
            }
            Err(place) => self.begin_again(&place, |old| old.another(now)),
        }
    }

    /// What the lines that ended just now say about the language of the call. Our user is heard in any language, and what
    /// they read is theirs to say: of their side it only counts that the picked one is wrong.
    fn languages(&mut self, told: &[Input]) -> String {
        let mut text = String::new();
        for input in told {
            let Input::End(end) = input else { continue };
            let _ = match self.speaks.line(end) {
                Some(Heard::Speaks { lang, since_ms }) if end.side == Side::Them => writeln!(text, "s{since_ms} {lang}"),
                Some(Heard::Open) => writeln!(text, "o{}", end.start_ms),
                _ => Ok(()),
            };
        }
        text
    }

    /// The broken ear is gone, and what it knew of the lines being spoken. The record ends those by itself; the streams
    /// that are open are heard on from where they are. When `make` breaks too, the call goes on without its words.
    fn begin_again(&mut self, place: &str, make: impl FnOnce(&Self) -> FirstEar) -> String {
        self.broke += 1;
        let told: Vec<Input> = if self.everybody { vec![Side::Both] } else { vec![Side::Me, Side::Them] }.into_iter().map(|side| Input::Break(Break { side })).collect();
        if self.broke <= BEGINNINGS
            && let Ok(ear) = guarded(|| make(self))
        {
            self.newest = ear.newest();
            self.ear = Some(ear);
        }
        answer(None, &told) + "b" + place + "\n"
    }

    /// An ear that knows what the last one was told, but not what it had heard.
    fn another(&self, now: Now) -> FirstEar {
        // The step that broke may have given numbers away that it never told: so many it never gives.
        let mut ear = FirstEar::after(self.newest + 1_000, self.everybody);
        if let Some(names) = &self.names {
            ear.names(NameList::new(names));
        }
        ear.loudspeaker(self.loudspeaker, now);
        for stream in &self.streams {
            ear.opened(stream.channel, stream.run, stream.engine);
            if stream.moved_on {
                ear.had_moved(stream.channel, stream.run);
            }
        }
        ear
    }
}

/// The lines for what goes into the record now.
fn answer(due: Option<u64>, told: &[Input]) -> String {
    let mut text = match due {
        Some(due) => format!("n{due}\n"),
        None => "n-1\n".to_string(),
    };
    for input in told {
        let line = match input {
            Input::Words(words) => Some(words.ear_line),
            Input::End(end) => Some(end.ear_line),
            Input::Gone(gone) => Some(gone.ear_line),
            Input::OwnTranslation(own) => Some(own.ear_line),
            _ => None,
        };
        // An input always has its JSON, and writing into a text can't fail.
        let json = serde_json::to_string(input).unwrap_or_default();
        let _ = match line {
            Some(line) => writeln!(text, "w{line} {json}"),
            None => writeln!(text, "a{json}"),
        };
    }
    text
}

// ---- the names Kotlin calls. Text crosses as UTF-8 bytes. `side`: 0 our user, 1 the other people.

fn now(steady_ms: jlong, rec_ms: jlong) -> Now {
    Now { steady_ms: steady_ms.max(0) as u64, rec_ms: rec_ms.max(0) as u64 }
}

fn number(of: jlong) -> u64 {
    of.max(0) as u64
}

fn channel(side: jint) -> Channel {
    if side == 0 { Channel::Mic } else { Channel::System }
}

fn text(env: &JNIEnv, bytes: &JByteArray) -> String {
    env.convert_byte_array(bytes).ok().and_then(|bytes| String::from_utf8(bytes).ok()).unwrap_or_default()
}

/// Empty (null in Kotlin) when the handle is 0 or the phone has no memory for the answer.
fn with<'a>(env: &JNIEnv<'a>, handle: jlong, work: impl FnOnce(&mut Ear) -> String) -> JByteArray<'a> {
    // SAFETY: made by `create`, not closed yet, and used by one thread at a time (above).
    let ear = unsafe { (handle as *mut Ear).as_mut() };
    ear.and_then(|ear| env.byte_array_from_slice(work(ear).as_bytes()).ok()).unwrap_or_default()
}

#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_ear_EarLibrary_create(_: JNIEnv, _: JClass, everybody: jboolean) -> jlong {
    crate::fault::listen();
    Box::into_raw(Box::new(Ear::new(everybody != 0))) as jlong
}

#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_ear_EarLibrary_names<'a>(
    env: JNIEnv<'a>,
    _: JClass<'a>,
    handle: jlong,
    steady_ms: jlong,
    rec_ms: jlong,
    input: JByteArray<'a>,
) -> JByteArray<'a> {
    let input = text(&env, &input);
    with(&env, handle, |ear| ear.names(now(steady_ms, rec_ms), &input))
}

#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_ear_EarLibrary_asked<'a>(
    env: JNIEnv<'a>,
    _: JClass<'a>,
    handle: jlong,
    steady_ms: jlong,
    rec_ms: jlong,
    me: JByteArray<'a>,
    them: JByteArray<'a>,
    picked: jboolean,
) -> JByteArray<'a> {
    let (me, them) = (text(&env, &me), text(&env, &them));
    with(&env, handle, |ear| ear.asked(now(steady_ms, rec_ms), &me, &them, picked != 0))
}

#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_ear_EarLibrary_loudspeaker<'a>(
    env: JNIEnv<'a>,
    _: JClass<'a>,
    handle: jlong,
    steady_ms: jlong,
    rec_ms: jlong,
    on: jboolean,
) -> JByteArray<'a> {
    with(&env, handle, |ear| ear.loudspeaker(now(steady_ms, rec_ms), on != 0))
}

#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_ear_EarLibrary_level<'a>(
    env: JNIEnv<'a>,
    _: JClass<'a>,
    handle: jlong,
    steady_ms: jlong,
    rec_ms: jlong,
    side: jint,
    rms: jfloat,
) -> JByteArray<'a> {
    with(&env, handle, |ear| ear.level(now(steady_ms, rec_ms), channel(side), rms))
}

#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_ear_EarLibrary_start<'a>(
    env: JNIEnv<'a>,
    _: JClass<'a>,
    handle: jlong,
    steady_ms: jlong,
    rec_ms: jlong,
) -> JByteArray<'a> {
    with(&env, handle, |ear| ear.start(now(steady_ms, rec_ms)))
}

#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_ear_EarLibrary_opened<'a>(
    env: JNIEnv<'a>,
    _: JClass<'a>,
    handle: jlong,
    steady_ms: jlong,
    rec_ms: jlong,
    side: jint,
    run: jlong,
    protocol: JByteArray<'a>,
) -> JByteArray<'a> {
    let protocol = text(&env, &protocol);
    with(&env, handle, |ear| ear.opened(now(steady_ms, rec_ms), channel(side), number(run), &protocol))
}

#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_ear_EarLibrary_heard<'a>(
    env: JNIEnv<'a>,
    _: JClass<'a>,
    handle: jlong,
    steady_ms: jlong,
    rec_ms: jlong,
    side: jint,
    run: jlong,
    base_ms: jlong,
    message: JByteArray<'a>,
) -> JByteArray<'a> {
    let message = text(&env, &message);
    with(&env, handle, |ear| ear.heard(now(steady_ms, rec_ms), channel(side), number(run), number(base_ms), &message))
}

#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_ear_EarLibrary_moved<'a>(
    env: JNIEnv<'a>,
    _: JClass<'a>,
    handle: jlong,
    steady_ms: jlong,
    rec_ms: jlong,
    side: jint,
    from: jlong,
    to: jlong,
) -> JByteArray<'a> {
    with(&env, handle, |ear| ear.moved(now(steady_ms, rec_ms), channel(side), number(from), number(to)))
}

#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_ear_EarLibrary_ended<'a>(
    env: JNIEnv<'a>,
    _: JClass<'a>,
    handle: jlong,
    steady_ms: jlong,
    rec_ms: jlong,
    side: jint,
    run: jlong,
    lost: jboolean,
) -> JByteArray<'a> {
    with(&env, handle, |ear| ear.ended(now(steady_ms, rec_ms), channel(side), number(run), lost != 0))
}

#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_ear_EarLibrary_tick<'a>(
    env: JNIEnv<'a>,
    _: JClass<'a>,
    handle: jlong,
    steady_ms: jlong,
    rec_ms: jlong,
) -> JByteArray<'a> {
    with(&env, handle, |ear| ear.tick(now(steady_ms, rec_ms)))
}

#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_ear_EarLibrary_close(_: JNIEnv, _: JClass, handle: jlong) {
    if handle != 0 {
        // SAFETY: made by `create`, and Kotlin forgets the number.
        drop(unsafe { Box::from_raw(handle as *mut Ear) });
    }
}

#[cfg(test)]
mod tests {
    use serde_json::Value;

    use super::*;

    /// The computer's own calls (services/madad-ear/tests/same.rs), step by step, and what its code told the record.
    macro_rules! call {
        ($name:literal) => {
            (
                include_str!(concat!("../../madad-ear/tests/streams/", $name, ".play.jsonl")),
                include_str!(concat!("../../madad-ear/tests/streams/", $name, ".inputs.jsonl")),
            )
        };
    }

    fn step(ear: &mut Ear, step: &Value) -> String {
        let number = |key: &str| step[key].as_u64().unwrap_or_default();
        let now = Now { steady_ms: number("at"), rec_ms: number("rec") };
        let side = if step["side"] == "me" { Channel::Mic } else { Channel::System };
        match step["do"].as_str().unwrap() {
            "names" => ear.names(now, &serde_json::json!({"in": "names", "data": step["names"]}).to_string()),
            "opened" => {
                let protocol = match step["engine"].as_str().unwrap() {
                    "soniox" => "soniox_rt_header",
                    "assemblyai" => "assemblyai_v3",
                    _ => "elevenlabs_realtime",
                };
                ear.opened(now, side, number("run"), protocol)
            }
            "level" => ear.level(now, side, step["rms"].as_f64().unwrap() as f32),
            "heard" => ear.heard(now, side, number("run"), number("base_ms"), &step["raw"].to_string()),
            "moved" => ear.moved(now, side, number("from"), number("to")),
            "ended" => ear.ended(now, side, number("run"), step["lost"] == true),
            _ => ear.tick(now),
        }
    }

    /// The inputs of `answers`, each in a row, as the keeper's door gets them.
    fn told(answers: &str) -> String {
        let mut inputs = String::new();
        for line in answers.lines() {
            match line.split_at(1) {
                ("w", rest) => {
                    let (number, json) = rest.split_once(' ').unwrap();
                    let read: Value = serde_json::from_str(json).unwrap();
                    assert_eq!(read["data"]["ear_line"].to_string(), number);
                    inputs += &format!("{json}\n");
                }
                ("a", json) => inputs += &format!("{json}\n"),
                ("n", due) => assert!(due.parse::<i64>().is_ok()),
                _ => panic!("{line}"),
            }
        }
        inputs
    }

    #[test]
    fn the_computer_s_calls_give_the_same_inputs_byte_for_byte() {
        for (play, computer) in [call!("hand_over"), call!("loudspeaker"), call!("engines"), call!("long")] {
            let mut ear = Ear::new(false);
            let answers: String = play.lines().map(|row| step(&mut ear, &serde_json::from_str(row).unwrap())).collect();
            assert!(told(&answers) == computer, "not what the computer told");
        }
    }

    #[test]
    fn a_fault_costs_the_line_being_spoken_and_its_number_never_comes_again() {
        let at = |ms: u64| Now { steady_ms: ms, rec_ms: ms };
        let said = |text: &str, from: u64| format!(r#"{{"tokens": [{{"text": "{text}", "start_ms": {from}, "end_ms": {}, "is_final": true}}, {{"text": "<end>", "is_final": true}}]}}"#, from + 200);
        let mut ear = Ear::new(false);
        ear.opened(at(0), Channel::System, 0, "soniox_rt_header");
        let first = ear.heard(at(900), Channel::System, 0, 0, &said("Hello.", 100));
        assert!(first.contains("\nw1 {\"in\":\"end\""), "{first}");
        for n in 1..=u64::from(BEGINNINGS) {
            let broke = ear.with(at(1_000 * n), |_| panic!("what was said"));
            let lines: Vec<&str> = broke.lines().collect();
            assert_eq!(lines[..3], ["n-1", r#"a{"in":"break","data":{"side":"me"}}"#, r#"a{"in":"break","data":{"side":"them"}}"#]);
            assert!(lines[3].starts_with("bsrc/ear.rs:") && lines.len() == 4 && !broke.contains("said"), "{broke}");
            // The same stream is heard on.
            let next = ear.heard(at(1_000 * n + 900), Channel::System, 0, 0, &said("Good.", 1_000 * n));
            let number: u64 = next.lines().nth(1).unwrap()[1..].split(' ').next().unwrap().parse().unwrap();
            assert!(number > 1_000 * n && next.contains(r#""text":"Good.""#), "{next}");
        }
        assert!(ear.with(at(9_000), |_| panic!()).contains("\nb"));
        assert_eq!(ear.heard(at(9_900), Channel::System, 0, 0, &said("Good.", 9_000)), "n-1\n", "after so many it stays quiet");
    }

    #[test]
    fn a_fault_while_the_new_ear_is_made_ends_the_words_and_not_the_app() {
        let at = |ms: u64| Now { steady_ms: ms, rec_ms: ms };
        let mut ear = Ear::new(false);
        ear.opened(at(0), Channel::System, 0, "soniox_rt_header");
        ear.ear = None;
        let broke = ear.begin_again("src/x.rs:1", |_| panic!("a name"));
        assert!(broke.ends_with("bsrc/x.rs:1\n") && broke.contains(r#"{"in":"break","data":{"side":"them"}}"#), "{broke}");
        assert_eq!(ear.heard(at(900), Channel::System, 0, 0, r#"{"tokens": [{"text": "Hi", "is_final": true}]}"#), "n-1\n");
        assert_eq!(ear.names(at(1_000), r#"{"in":"names","data":[]}"#), "n-1\n");
    }

    #[test]
    fn a_new_ear_knows_which_stream_had_moved_on() {
        let at = |ms: u64| Now { steady_ms: 7_000 + ms, rec_ms: ms };
        let words = |text: &str, from: u64| {
            serde_json::json!({"tokens": [{"text": text, "start_ms": from, "end_ms": from + 300, "is_final": true, "translation_status": "original"}]}).to_string()
        };
        let mut ear = Ear::new(false);
        ear.opened(at(0), Channel::System, 0, "soniox_rt_header");
        ear.opened(at(1_000), Channel::System, 1, "soniox_rt_header");
        ear.moved(at(1_100), Channel::System, 0, 1);
        assert!(ear.with(at(1_200), |_| panic!()).contains("\nb"));
        assert_eq!(ear.heard(at(1_500), Channel::System, 0, 0, &words("Shall", 900)), "n-1\n", "its unfinished words fight nobody's");
        assert!(ear.heard(at(1_600), Channel::System, 1, 1_000, &words("we", 200)).contains(r#""in":"words""#));
    }

    /// A line of the engine in `lang`, said at `ms`, and what the ear says about the language of the call.
    fn language_after(ear: &mut Ear, side: Channel, ms: u64, lang: &str, conf: f64) -> Option<String> {
        let words = ["one ", "two ", "three ", "four."];
        let mut tokens: Vec<Value> = words
            .iter()
            .enumerate()
            .map(|(at, word)| {
                let from = 100 + 100 * at as u64;
                serde_json::json!({"text": word, "start_ms": from, "end_ms": from + 90, "is_final": true, "language": lang, "confidence": conf})
            })
            .collect();
        tokens.push(serde_json::json!({"text": "<end>", "is_final": true}));
        let at = Now { steady_ms: ms + 900, rec_ms: ms + 900 };
        let answer = ear.heard(at, side, 0, ms, &serde_json::json!({ "tokens": tokens }).to_string());
        assert!(answer.contains(r#""in":"end""#), "{answer}");
        answer.lines().find(|line| line.starts_with(['s', 'o'])).map(str::to_string)
    }

    fn both_sides() -> Ear {
        let mut ear = Ear::new(false);
        for side in [Channel::Mic, Channel::System] {
            ear.opened(Now { steady_ms: 0, rec_ms: 0 }, side, 0, "soniox_rt_header");
        }
        ear
    }

    #[test]
    fn they_go_on_in_another_language_and_it_is_told_once_since_its_first_line() {
        let start = Now { steady_ms: 0, rec_ms: 0 };
        let mut ear = both_sides();
        assert_eq!(ear.asked(start, "en", "en", false), "n-1\n");
        let said: Vec<_> = [("en", 1_000), ("ar", 3_000), ("ar", 5_000), ("ar", 7_000), ("ar", 9_000)]
            .into_iter()
            .map(|(lang, ms)| language_after(&mut ear, Channel::System, ms, lang, 0.98))
            .collect();
        assert_eq!(said, [None, None, None, Some("s3100 ar".to_string()), None]);
        // Our user may speak what they like.
        for ms in [11_000, 13_000, 15_000, 17_000] {
            assert_eq!(language_after(&mut ear, Channel::Mic, ms, "ur", 0.98), None);
        }
    }

    #[test]
    fn a_picked_language_that_is_heard_badly_is_only_a_hint_from_then_on() {
        let start = Now { steady_ms: 0, rec_ms: 0 };
        let mut ear = both_sides();
        ear.asked(start, "", "en", true);
        let badly: Vec<_> = [1_000, 3_000, 5_000].into_iter().map(|ms| language_after(&mut ear, Channel::System, ms, "en", 0.4)).collect();
        assert_eq!(badly, [None, None, Some("o5100".to_string())]);
        ear.asked(start, "", "en", false);
        let next: Vec<_> = [7_000, 9_000, 11_000].into_iter().map(|ms| language_after(&mut ear, Channel::System, ms, "ur", 0.98)).collect();
        assert_eq!(next, [None, None, Some("s7100 ur".to_string())]);
    }

    #[test]
    fn a_new_ear_still_knows_which_language_was_asked_for() {
        let start = Now { steady_ms: 0, rec_ms: 0 };
        let mut ear = both_sides();
        ear.asked(start, "", "ar", false);
        language_after(&mut ear, Channel::System, 1_000, "ur", 0.98);
        assert!(ear.with(Now { steady_ms: 2_500, rec_ms: 2_500 }, |_| panic!()).contains("\nb"));
        assert_eq!(language_after(&mut ear, Channel::System, 3_000, "ur", 0.98), None);
        assert_eq!(language_after(&mut ear, Channel::System, 5_000, "ur", 0.98), Some("s1100 ur".to_string()));
    }

    #[test]
    fn what_can_t_be_read_and_an_engine_nobody_knows_change_nothing() {
        let at = |ms: u64| Now { steady_ms: ms, rec_ms: ms };
        let mut ear = Ear::new(true);
        assert_eq!(ear.names(at(0), "{"), "n-1\n");
        assert_eq!(ear.names(at(0), r#"{"in":"break","data":{"side":"me"}}"#), "n-1\n");
        assert_eq!(ear.opened(at(0), Channel::Mic, 0, "another_engine"), "n-1\n");
        assert_eq!(ear.heard(at(1), Channel::Mic, 0, 0, r#"{"tokens": [{"text": "Hi", "is_final": true}]}"#), "n-1\n");
        assert_eq!(ear.ended(at(2), Channel::Mic, 0, true), "n-1\n");
    }
}
