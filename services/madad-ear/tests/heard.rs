//! From an engine's words to the record of the call: invented calls, played as the engines stream them, through the
//! whole of [`FirstEar`], into the shapes `madad_record` takes. The streams are in `streams`: one reply in each row with
//! the moment it came.

mod speech;

use madad_ear::heard::{Became, Ears, Recording, in_urdu_letters, is_the_other_side};
use madad_ear::protocol::{HeardWord, TRANSLATION_WAIT, translated_letters};
use madad_ear::seam::Treat;
use madad_ear::turns::Caption;
use madad_ear::{Channel, Engine, FirstEar};
use madad_record::input::{End, GoneReason, Relay, Words as LineSoFar};
use madad_record::record::{Side, Sound};
use madad_record::{Input, Keeper, Now, Out, Settings};
use serde_json::{Value, json};
use speech::{ARABIC, Dice, ENGLISH, URDU, names, speech, text};

const TRANSLATED: &str = include_str!("streams/soniox_translated.jsonl");
const TRANSLATED_LATE: &str = include_str!("streams/soniox_translated_late.jsonl");
const WORDS_ONLY: &str = include_str!("streams/soniox_words_only.jsonl");

/// The four lines of the streams, and the translations of those that have one.
const SAID: [&str; 4] = ["نقدر ندفع خمسة عشر بالمئة أولاً.", "متى يكون الموقع جاهز؟", "Okay, perfect.", "کل تک بھیج دیں گے۔"];
const IN_ENGLISH: [&str; 4] = ["We can pay fifteen percent first.", "When will the website be ready?", "", "We will send it by tomorrow."];

/// The replies of a stream, each with the moment it came (ms).
fn replies(stream: &str) -> Vec<(u64, String)> {
    let row = |row: &str| {
        let row: Value = serde_json::from_str(row).unwrap();
        (row["at_ms"].as_u64().unwrap(), row["reply"].to_string())
    };
    stream.lines().map(row).collect()
}

/// One call as an app feeds it, `ms` from the start of the test on the steady clock.
struct Call {
    ear: FirstEar,
    told: Vec<Input>,
    /// Each side's level all the time (the microphone, the other side).
    levels: Option<[f32; 2]>,
    measured: u64,
}

/// One stream of a call.
struct Socket {
    channel: Channel,
    run: u64,
    base_ms: u64,
}

fn at(ms: u64) -> Now {
    Now { steady_ms: ms, rec_ms: ms }
}

impl Call {
    fn new() -> Self {
        Self { ear: FirstEar::new(false), told: Vec::new(), levels: None, measured: 0 }
    }

    fn open(&mut self, engine: Engine, channel: Channel, run: u64, base_ms: u64) -> Socket {
        self.ear.opened(channel, run, engine);
        Socket { channel, run, base_ms }
    }

    fn socket(&mut self, channel: Channel, run: u64, base_ms: u64) -> Socket {
        self.open(Engine::Soniox, channel, run, base_ms)
    }

    /// `socket`'s message comes `ms` into the test.
    fn hear(&mut self, socket: &Socket, ms: u64, message: &str) {
        while let Some(levels) = self.levels.filter(|_| self.measured <= ms) {
            self.ear.level(Channel::Mic, at(self.measured), levels[0]);
            self.ear.level(Channel::System, at(self.measured), levels[1]);
            self.measured += 100;
        }
        let now = Now { steady_ms: ms, rec_ms: socket.base_ms + ms };
        self.told.extend(self.ear.heard(socket.channel, socket.run, socket.base_ms, now, message));
    }

    fn moved(&mut self, from: &Socket, to: &Socket, ms: u64) {
        self.told.extend(self.ear.moved(from.channel, from.run, to.run, at(ms)));
    }

    fn ended(&mut self, socket: &Socket, ms: u64, lost: bool) {
        self.told.extend(self.ear.ended(socket.channel, socket.run, lost, at(ms)));
    }

    fn tick(&mut self, ms: u64) {
        self.told.extend(self.ear.tick(at(ms)));
    }

    fn play(&mut self, socket: &Socket, stream: &str) {
        for (ms, reply) in replies(stream) {
            self.hear(socket, ms, &reply);
        }
        self.tick(3_600_000);
    }

    fn told(&mut self) -> Vec<Input> {
        std::mem::take(&mut self.told)
    }
}

/// A finished call as its reader has it: every line's end, its translation wherever it came, and what was taken back.
#[derive(Default)]
struct Record {
    ends: Vec<End>,
    translations: std::collections::HashMap<u64, String>,
    gone: Vec<(u64, GoneReason)>,
    /// How many of them had ended.
    ended_gone: usize,
}

impl Record {
    fn of(told: &[Input]) -> Self {
        let mut record = Self::default();
        for input in told {
            match input {
                Input::End(end) => {
                    assert!(record.ends.iter().all(|e| e.ear_line != end.ear_line), "a line ends once");
                    if let Some(text) = &end.translation {
                        record.translations.insert(end.ear_line, text.clone());
                    }
                    record.ends.push(end.clone());
                }
                Input::OwnTranslation(own) => {
                    assert!(record.ends.iter().any(|e| e.ear_line == own.ear_line), "only after its line's end");
                    record.translations.insert(own.ear_line, own.text.clone());
                }
                Input::Gone(gone) => {
                    record.ended_gone += usize::from(record.ends.iter().any(|e| e.ear_line == gone.ear_line));
                    record.ends.retain(|e| e.ear_line != gone.ear_line);
                    record.translations.remove(&gone.ear_line);
                    record.gone.push((gone.ear_line, gone.reason));
                }
                Input::Words(words) => assert!(record.ends.iter().all(|e| e.ear_line != words.ear_line), "no words after its end"),
                _ => {}
            }
        }
        record
    }

    fn lines(&self) -> Vec<(&str, &str)> {
        self.ends.iter().map(|end| (end.text.as_str(), self.translations.get(&end.ear_line).map_or("", String::as_str))).collect()
    }
}

fn so_far(told: &[Input]) -> Vec<&LineSoFar> {
    told.iter().filter_map(|input| if let Input::Words(words) = input { Some(words) } else { None }).collect()
}

fn said_with_english() -> Vec<(&'static str, &'static str)> {
    SAID.into_iter().zip(IN_ENGLISH).collect()
}

// ---- words, times, confidence, language ---------------------------------------------------------------------------

#[test]
fn every_word_of_a_line_keeps_its_time_and_confidence_and_the_line_its_language() {
    let mut call = Call::new();
    let socket = call.socket(Channel::System, 0, 60_000);
    call.play(&socket, TRANSLATED);
    let record = Record::of(&call.told());
    assert_eq!(record.ends.len(), 4);
    for end in &record.ends {
        assert_eq!(end.side, Side::Them);
        assert_eq!(end.words.iter().map(|w| w.text.as_str()).collect::<Vec<_>>().join(" "), end.text, "its words are its text");
        let times: Vec<(u64, u64)> = end.words.iter().map(|w| (w.start_ms.expect("a start"), w.end_ms.expect("an end"))).collect();
        assert!(times.iter().all(|(start, end)| start < end) && times.windows(2).all(|two| two[0].1 <= two[1].0), "in order: {times:?}");
        assert_eq!((times[0].0, times.last().unwrap().1), (end.start_ms, end.end_ms), "from its first word to its last");
        assert!(end.start_ms >= 60_400, "on the recording's clock");
        assert!(end.words.iter().all(|w| w.conf.is_some()) && end.conf.is_some());
        assert_eq!((end.speaker.as_deref(), end.echo), (Some("s1"), false));
    }
    assert_eq!(record.ends.iter().map(|end| end.lang.as_deref().unwrap()).collect::<Vec<_>>(), ["ar", "ar", "en", "ur"]);
    // "fifteen" in Arabic is two words, and the engine was not sure of the second. The full stop it was even less sure of
    // says nothing about the word before it.
    let unsure: Vec<_> = record.ends[0].words.iter().filter(|w| w.conf < Some(0.9)).map(|w| (w.text.as_str(), w.conf)).collect();
    assert_eq!(unsure, [("عشر", Some(0.52))]);
}

#[test]
fn an_engine_that_sends_no_times_or_confidence_leaves_them_out() {
    let mut call = Call::new();
    let socket = call.socket(Channel::Mic, 0, 1_000);
    call.hear(&socket, 500, r#"{"tokens": [{"text": "All", "is_final": true}, {"text": " good.", "is_final": true}, {"text": "<end>", "is_final": true}]}"#);
    let end = &Record::of(&call.told()).ends[0];
    assert_eq!((end.text.as_str(), end.side, end.start_ms, end.end_ms), ("All good.", Side::Me, 1_500, 1_500), "it stands where it came");
    assert_eq!(serde_json::to_value(&end.words[0]).unwrap(), json!({"text": "All"}), "not known is left out, never a 0");
    assert!(end.conf.is_none() && end.lang.is_none());

    // A caption whose engine's words nobody reads: its text is there, and nothing is known about the words.
    let mut ears = Ears::default();
    let recording = ears.start("rec", false);
    let mut ear = ears.ear(&recording, Channel::Mic, 0);
    for caption in [Caption::Partial { text: "See you".into() }, Caption::Final { text: "See you then.".into(), start_ms: 1_800, end_ms: 2_300 }] {
        let part = ear.part(&caption, 1_900).unwrap();
        ear.became(&mut ears, part, &Treat::Whole, &Became::default(), false, &|_, _, _| false, 1_900);
    }
    let told: Vec<Input> = ears.told().into_iter().map(|told| told.input).collect();
    let [Input::Words(words), Input::End(end)] = told.as_slice() else { panic!("{} messages", told.len()) };
    assert_eq!((words.fixed.len(), words.moving.join(" "), words.ear_line, words.until_ms), (0, "See you".to_string(), end.ear_line, None));
    assert!(end.words.len() == 3 && end.words.iter().all(|w| (w.start_ms, w.end_ms, w.conf) == (None, None, None)));
    assert_eq!((end.start_ms, end.end_ms), (1_800, 2_300), "the line itself has its times");
}

#[test]
fn a_line_is_told_from_its_first_word_its_settled_words_apart_and_its_number_never_twice() {
    let mut call = Call::new();
    let socket = call.socket(Channel::System, 0, 0);
    call.play(&socket, TRANSLATED);
    let told = call.told();
    let record = Record::of(&told);
    let numbers: Vec<u64> = record.ends.iter().map(|end| end.ear_line).collect();
    assert!(numbers.windows(2).all(|two| two[0] < two[1]), "{numbers:?}");
    for end in &record.ends {
        let line: Vec<_> = so_far(&told).into_iter().filter(|words| words.ear_line == end.ear_line).collect();
        assert!(line.len() > 2 && line.iter().all(|words| words.start_ms == end.start_ms));
        assert_eq!(line[0].fixed.len() + line[0].moving.len(), 1, "from its first word on");
        let finished: Vec<String> = end.words.iter().map(|w| w.text.clone()).collect();
        for two in line.windows(2) {
            assert!(two[1].fixed.starts_with(&two[0].fixed), "a settled word stays");
        }
        assert!(line.iter().all(|words| finished.starts_with(&words.fixed)));
        // Where its last word so far ends: kept sound is heard long after it was said, so "now" says nothing.
        let ends = |words: &LineSoFar| words.until_ms.expect("the end of its last word");
        assert!(line.windows(2).all(|two| ends(two[0]) <= ends(two[1])) && line.iter().all(|words| (end.start_ms + 1..=end.end_ms).contains(&ends(words))));
        assert!(line.iter().filter(|words| words.moving.is_empty()).all(|words| Some(ends(words)) == end.words[words.fixed.len() - 1].end_ms));
        // Room for the second row from the first word on, also for a line that needs no translation.
        assert!(line.iter().all(|words| words.translation.is_some()));
    }
    // A stream that translates nothing says so by leaving it out.
    let mut call = Call::new();
    let socket = call.socket(Channel::System, 0, 0);
    call.play(&socket, WORDS_ONLY);
    let told = call.told();
    assert!(so_far(&told).iter().all(|words| words.translation.is_none()));
    assert_eq!(Record::of(&told).lines(), SAID.map(|text| (text, "")));
}

// ---- how a line sounded ----------------------------------------------------------------------------------------------

/// 440 Hz that comes and goes softly, `loud` at its loudest (1.0 is the end of the scale, and more is cut off there).
fn tone(ms: u64, loud: f32) -> Vec<i16> {
    let len = ms as usize * 16;
    let at = |n: usize| (n as f32 * 440.0 / 16_000.0 * std::f32::consts::TAU).sin() * loud * (n.min(len - n) as f32 / 480.0).min(1.0);
    (0..len).map(|n| (at(n) * 32_767.0) as i16).collect()
}

/// The first line is hard to hear, the second is clipped, a piece of the third never came, and the last one is good.
fn hard_to_hear(line: usize, ms: u64) -> Vec<i16> {
    let mut said = tone(ms, [0.005, 1.5, 0.3, 0.3][line]);
    if line == 2 {
        let from = (said.len() / 3..).find(|&n| said[n - 1].unsigned_abs() > 5_000).unwrap();
        said[from..from + 640].fill(0);
    }
    said
}

/// The lines of a stream whose sound was heard on `side`. `breaks`: the streams start again in the middle of the sound.
fn sounded(side: Channel, breaks: bool) -> Vec<Option<Sound>> {
    let mut call = Call::new();
    let socket = call.socket(Channel::System, 0, 60_000);
    call.play(&socket, TRANSLATED);
    let lines = Record::of(&call.told()).ends;
    assert!(lines.iter().all(|end| end.sound.is_none()), "nobody measured it");

    let mut call = Call::new();
    let mut to = 60_000;
    for (n, end) in lines.iter().enumerate() {
        call.ear.sound(side, to * 16, &vec![0; (end.start_ms - to) as usize * 16]);
        call.ear.sound(side, end.start_ms * 16, &hard_to_hear(n, end.end_ms - end.start_ms));
        to = end.end_ms;
        if breaks && n == 1 {
            call.ear.start(at(0));
        }
    }
    let socket = call.socket(Channel::System, 0, 60_000);
    call.play(&socket, TRANSLATED);
    let ends = Record::of(&call.told()).ends;
    let times = |ends: &[End]| ends.iter().map(|end| (end.start_ms, end.end_ms)).collect::<Vec<_>>();
    assert_eq!(times(&ends), times(&lines));
    ends.into_iter().map(|end| end.sound).collect()
}

#[test]
fn a_finished_line_says_how_its_own_sound_was() {
    let sounds = [Sound::Quiet, Sound::Clipped, Sound::Gaps, Sound::Normal].map(Some);
    assert_eq!(sounded(Channel::System, false), sounds);
    assert_eq!(sounded(Channel::System, true), sounds, "streams that start again go on with what was measured before");
    assert_eq!(sounded(Channel::Mic, false), [None; 4], "the other side's sound says nothing of it");
}

#[test]
fn what_was_measured_lives_as_long_as_the_streams_of_its_recording() {
    let mut ears = Ears::default();
    let hear = |recording: &Recording| recording.sounds().push(Channel::Mic, 0, tone(1_000, 0.3));
    let known = |recording: &Recording| recording.sounds().of(Channel::Mic, 200, 800);
    let first = ears.start("rec", false);
    hear(&first);
    assert_eq!(known(&ears.start("rec", false)), Some(Sound::Normal));
    assert_eq!(known(&ears.start("other", false)), None, "another recording has its own");
    drop(first);
    let again = ears.start("rec", false);
    hear(&again);
    drop(again);
    assert_eq!(known(&ears.start("rec", false)), None, "nothing stays when nobody uses it");
}

#[test]
fn sound_that_is_not_handed_over_at_the_times_of_the_recording_is_looked_up_where_it_stands() {
    let mut ears = Ears::default();
    let recording = ears.start("rec", false);
    let sounds = recording.sounds();
    // One second of a voice, two of silence that nobody said, and the rest of the voice.
    sounds.push(Channel::Mic, 0, tone(1_000, 0.3).into_iter().chain(vec![0; 32_000]).chain(tone(3_000, 0.3)));
    assert_eq!(sounds.of(Channel::Mic, 1_500, 2_500), Some(Sound::Gaps));
    sounds.places(Channel::Mic, |from, to| (from + 2_000, to + 2_000));
    assert_eq!(sounds.of(Channel::Mic, 1_500, 2_500), Some(Sound::Normal));
    assert_eq!(sounds.of(Channel::System, 1_500, 2_500), None, "the other side has its own");
}

// ---- the translation stays with its line ----------------------------------------------------------------------------

#[test]
fn a_translation_comes_with_its_line_and_is_seen_growing_before_it() {
    let mut call = Call::new();
    let socket = call.socket(Channel::System, 0, 0);
    call.play(&socket, TRANSLATED);
    let told = call.told();
    assert_eq!(Record::of(&told).lines(), said_with_english());
    assert!(!told.iter().any(|input| matches!(input, Input::OwnTranslation(_))), "all of it was there at the end of its line");
    let first: Vec<_> = so_far(&told).into_iter().filter(|words| words.ear_line == 1).filter_map(|words| words.translation.as_ref()).collect();
    let text = |live: &madad_record::input::Live| live.fixed.iter().chain(&live.moving).cloned().collect::<Vec<_>>().join(" ");
    assert!(first.iter().any(|live| text(live) == "We can pay") && first.iter().all(|live| IN_ENGLISH[0].starts_with(&text(live))));
}

#[test]
fn a_translation_that_is_a_second_late_goes_to_its_own_line_never_to_the_next_one() {
    let mut call = Call::new();
    let socket = call.socket(Channel::System, 0, 0);
    for (ms, reply) in replies(TRANSLATED_LATE) {
        call.hear(&socket, ms, &reply);
    }
    let told = call.told();
    let record = Record::of(&told);
    assert_eq!(record.lines(), said_with_english());
    assert!(record.ends.iter().all(|end| end.translation.is_none()), "no line's end waits for it");
    // The next line was being spoken meanwhile, and never showed a word of it.
    let next: Vec<_> = so_far(&told).into_iter().filter(|words| words.ear_line == record.ends[1].ear_line).collect();
    assert!(next.len() > 5 && next.iter().all(|words| words.translation.as_ref().unwrap().fixed.is_empty() && words.translation.as_ref().unwrap().moving.is_empty()));
}

#[test]
fn a_late_translation_goes_after_a_second_and_a_half_with_what_has_come_and_again_when_more_comes() {
    let mut call = Call::new();
    let socket = call.socket(Channel::System, 0, 0);
    let word = |text: &str, status: &str| format!(r#"{{"text": "{text}", "start_ms": 0, "end_ms": 900, "is_final": true, "translation_status": "{status}"}}"#);
    let reply = |tokens: &[String]| format!(r#"{{"tokens": [{}]}}"#, tokens.join(","));
    let end = r#"{"text": "<end>", "is_final": true}"#.to_string();
    call.hear(&socket, 1_000, &reply(&[word("تمام.", "original"), word(" نتكلم غداً.", "original"), end]));
    call.hear(&socket, 1_600, &reply(&[word("Fine.", "translation")]));
    let own = |told: &[Input]| told.iter().filter_map(|i| if let Input::OwnTranslation(own) = i { Some(own.text.clone()) } else { None }).collect::<Vec<_>>();
    let is_part = |told: &[Input]| told.iter().any(|i| matches!(i, Input::OwnTranslation(own) if own.part && own.made_from == "تمام. نتكلم غداً."));
    let told = call.told();
    assert_eq!(told.iter().filter(|input| matches!(input, Input::End(_))).count(), 1);
    assert!(own(&told).is_empty(), "one sentence of two: the rest may still come");
    call.tick(2_499);
    assert_eq!(call.ear.due(), Some(1_000 + TRANSLATION_WAIT));
    assert!(own(&call.told()).is_empty());
    call.tick(2_500);
    assert_eq!(call.ear.due(), Some(61_000), "then nothing until the line is forgotten");
    let told = call.told();
    assert_eq!((own(&told), is_part(&told)), (vec!["Fine.".to_string()], true), "and it says that it is only a part");
    call.hear(&socket, 2_700, &reply(&[word(" We'll talk tomorrow.", "translation")]));
    let told = call.told();
    assert_eq!((own(&told), is_part(&told)), (vec!["Fine. We'll talk tomorrow.".to_string()], false), "all of it, not only the new words");
}

// ---- a hand-over, an echo, a break ------------------------------------------------------------------------------------

/// What an engine sends, each with when it comes.
type Replies = Vec<(u64, String)>;

/// The stream cut in two: the replies up to `ms`, ended there as Soniox ends a stream, and the rest as a stream of its own.
fn cut_at(ms: u64) -> (Replies, Replies) {
    cut_stream(&replies(TRANSLATED), ms)
}

fn cut_stream(replies: &[(u64, String)], ms: u64) -> (Replies, Replies) {
    let mut first = Vec::new();
    let mut second = Vec::new();
    let mut closing: Vec<Value> = Vec::new();
    for (at, reply) in replies.iter().cloned() {
        let mut reply: Value = serde_json::from_str(&reply).unwrap();
        if at <= ms {
            first.push((at, reply.to_string()));
            closing = reply["tokens"].as_array().unwrap().iter().filter(|t| t["is_final"] == false).cloned().collect();
            continue;
        }
        // The words the first stream settles as it ends are not the second's.
        for token in reply["tokens"].as_array_mut().unwrap() {
            for key in ["start_ms", "end_ms"] {
                if let Some(time) = token[key].as_u64() {
                    token[key] = json!(time.saturating_sub(ms));
                }
            }
        }
        let heard = |token: &Value| closing.iter().any(|c| c["text"] == token["text"] && c["translation_status"] == token["translation_status"] && c["start_ms"].as_u64().unwrap_or(0).saturating_sub(ms) == token["start_ms"].as_u64().unwrap_or(0));
        let rest: Vec<Value> = reply["tokens"].as_array().unwrap().iter().filter(|t| !heard(t)).cloned().collect();
        reply["tokens"] = json!(rest);
        second.push((at, reply.to_string()));
    }
    for token in &mut closing {
        token["is_final"] = json!(true);
    }
    first.push((ms + 150, json!({"tokens": closing, "finished": true}).to_string()));
    (first, second)
}

#[test]
fn a_line_that_a_hand_over_cuts_stays_one_line_with_all_its_words_and_one_translation() {
    // The first line is cut in its middle, between two words, inside one and before its full stop; the third while nobody
    // speaks. A word that is cut in two stays in two pieces, as in today's transcript: only the letters are compared.
    let letters = |text: &str| text.split_whitespace().collect::<String>();
    for ms in [1_800, 2_600, 3_200, 9_000, 10_300] {
        let mut call = Call::new();
        let (old, new) = (call.socket(Channel::System, 0, 0), call.socket(Channel::System, 1, ms));
        let (first, second) = cut_at(ms);
        for (at, reply) in &first[..first.len() - 1] {
            call.hear(&old, *at, reply);
        }
        call.moved(&old, &new, ms);
        let (at, last) = first.last().unwrap();
        call.hear(&old, *at, last);
        call.ended(&old, *at, false);
        for (at, reply) in &second {
            call.hear(&new, *at, reply);
        }
        call.tick(3_600_000);
        let told = call.told();
        let record = Record::of(&told);
        let lines = record.lines();
        assert_eq!(lines.iter().map(|(text, _)| letters(text)).collect::<Vec<_>>(), SAID.map(letters), "cut at {ms}");
        assert_eq!(lines.iter().map(|(_, translation)| letters(translation)).collect::<Vec<_>>(), IN_ENGLISH.map(letters), "cut at {ms}");
        for end in &record.ends {
            assert!(end.words.iter().all(|w| w.start_ms.is_some() && w.conf.is_some()));
            assert!(end.words.windows(2).all(|two| two[0].start_ms <= two[1].start_ms), "both halves on the recording's clock");
        }
        assert!(record.gone.is_empty());
        let numbers: std::collections::BTreeSet<u64> = so_far(&told).iter().map(|words| words.ear_line).collect();
        assert_eq!(numbers.len(), 4, "cut at {ms}: the half and the rest have one number");
    }
}

#[test]
fn a_half_whose_translation_comes_while_it_waits_for_its_rest_keeps_it() {
    let mut call = Call::new();
    let (old, new) = (call.socket(Channel::System, 0, 0), call.socket(Channel::System, 1, 1_000));
    let said = |text: &str, start: u64| json!({"text": text, "start_ms": start, "end_ms": start + 300, "is_final": true, "translation_status": "original"});
    let english = |text: &str| json!({"text": text, "is_final": true, "translation_status": "translation"});
    let end = json!({"text": "<end>", "is_final": true});
    let reply = |tokens: &[Value]| json!({"tokens": tokens}).to_string();
    call.hear(&old, 700, &reply(&[said("نقدر", 0), said(" ندفع", 300)]));
    call.moved(&old, &new, 1_000);
    call.hear(&old, 1_050, &reply(std::slice::from_ref(&end)));
    call.hear(&old, 1_200, &reply(&[english("We can pay")]));
    call.hear(&new, 1_500, &reply(&[said("بكرة.", 200)]));
    let told = call.told();
    let shown: Vec<_> = so_far(&told).last().unwrap().translation.iter().flat_map(|live| live.fixed.iter().chain(&live.moving)).cloned().collect();
    assert_eq!(shown.join(" "), "We can pay", "seen while the line goes on");
    call.hear(&new, 1_700, &reply(&[english("tomorrow."), end]));
    call.tick(3_600_000);
    let mut told = told;
    told.extend(call.told());
    assert_eq!(Record::of(&told).lines(), [("نقدر ندفع بكرة.", "We can pay tomorrow.")]);
}

#[test]
fn an_echo_is_taken_back_with_its_translation() {
    // The microphone hears the other side again, half a second later and quieter.
    let mut call = Call::new();
    call.levels = Some([0.02, 0.09]);
    let (theirs, mine) = (call.socket(Channel::System, 0, 0), call.socket(Channel::Mic, 0, 300));
    for ((at, reply), (_, again)) in replies(TRANSLATED).into_iter().zip(replies(TRANSLATED)) {
        // The echo's stream is first now and then: its line is there before the one it echoes.
        call.hear(&mine, at, &again);
        call.hear(&theirs, at, &reply);
    }
    let told = call.told();
    let record = Record::of(&told);
    let theirs: Vec<_> = record.ends.iter().filter(|end| end.side == Side::Them).map(|end| end.text.as_str()).collect();
    assert_eq!(theirs, SAID);
    // Two words ("Okay, perfect.") are too few to judge: both people say them.
    let mine: Vec<_> = record.ends.iter().filter(|end| end.side == Side::Me).map(|end| end.text.as_str()).collect();
    assert_eq!(mine, [SAID[2]]);
    assert_eq!(record.ended_gone, 3, "each was there before the line it echoes");
    assert!(record.gone.iter().all(|(_, reason)| *reason == GoneReason::Echo));
    let after_it_went = |line: u64| told.iter().skip_while(|i| !matches!(i, Input::Gone(gone) if gone.ear_line == line)).skip(1).any(|i| match i {
        Input::Words(words) => words.ear_line == line,
        Input::End(end) => end.ear_line == line,
        Input::OwnTranslation(own) => own.ear_line == line,
        _ => false,
    });
    assert!(record.gone.iter().all(|(line, _)| !after_it_went(*line)), "nothing comes for a line that is gone, no translation either");
}

#[test]
fn an_echo_that_comes_after_the_line_it_echoes_is_taken_back_while_it_is_open() {
    let mut call = Call::new();
    call.levels = Some([0.02, 0.09]);
    let (theirs, mine) = (call.open(Engine::AssemblyAi, Channel::System, 0, 0), call.open(Engine::AssemblyAi, Channel::Mic, 0, 0));
    let said = spoken("We start on Monday morning with the first page.", 280);
    let later = |ms: u64| -> Vec<HeardWord> { said.iter().map(|w| HeardWord { start_ms: w.start_ms.map(|at| at + ms), end_ms: w.end_ms.map(|at| at + ms), ..w.clone() }).collect() };
    call.hear(&theirs, 3_000, &turn_message(&later(100), 9, true, &text(&said)));
    // Its first word is no echo yet: too few to tell.
    call.hear(&mine, 3_100, &turn_message(&later(200)[..1], 1, false, "We"));
    call.hear(&mine, 3_400, &turn_message(&later(200), 9, true, &text(&said)));
    let told = call.told();
    let [Input::End(theirs), Input::Words(mine), Input::Gone(gone)] = told.as_slice() else { panic!("{} messages", told.len()) };
    assert_eq!((theirs.side, mine.side, gone.ear_line, gone.reason), (Side::Them, Side::Me, mine.ear_line, GoneReason::Echo));
}

/// An answer of Soniox with words that may all still change.
fn moving(text: &str) -> String {
    let token = |(n, word): (usize, &str)| json!({"text": format!(" {word}"), "start_ms": n * 200, "end_ms": n * 200 + 190, "confidence": 0.9, "is_final": false});
    json!({"tokens": text.split(' ').enumerate().map(token).collect::<Vec<_>>()}).to_string()
}

#[test]
fn an_answer_that_says_the_same_again_tells_the_same_words_once_more() {
    let mut call = Call::new();
    let (mine, theirs) = (call.socket(Channel::Mic, 0, 0), call.socket(Channel::System, 0, 0));
    // Two people in the same second: each side's words are its own.
    for (ms, socket) in [(1_000, &mine), (1_010, &theirs), (1_095, &mine), (1_105, &theirs), (1_190, &mine), (1_200, &theirs)] {
        call.hear(socket, ms, &moving(if socket.channel == Channel::Mic { "it is fifteen thou" } else { "that is too much" }));
    }
    let told = call.told();
    let words = so_far(&told);
    assert_eq!((told.len(), words.len()), (4, 4), "each once more, and not a third time");
    for (first, again) in [(words[0], words[2]), (words[1], words[3])] {
        assert_eq!(serde_json::to_value(first).unwrap(), serde_json::to_value(again).unwrap(), "the same words of the same line");
    }
    assert_ne!(words[0].ear_line, words[1].ear_line);
}

#[test]
fn an_echo_that_is_held_back_does_not_come_in_when_it_is_said_again() {
    let mut call = Call::new();
    let (theirs, mine) = (call.socket(Channel::System, 0, 0), call.socket(Channel::Mic, 0, 0));
    // The first words of the microphone stand there before anybody can tell that they are an echo.
    call.hear(&mine, 900, &moving("Can you"));
    call.hear(&theirs, 1_000, &moving("could you send me the report before Friday"));
    assert_eq!(so_far(&call.told()).len(), 2);
    // Now the engine writes them in another way, and they are found out: nothing more of them is told, however often they come.
    for ms in [1_100, 1_195, 1_290] {
        call.hear(&mine, ms, &moving("could you send me the report before Friday"));
    }
    assert!(call.told().is_empty(), "their words never stand as ours");
    // One that was held back from its first word on says nothing either.
    let late = call.socket(Channel::Mic, 1, 0);
    for ms in [1_400, 1_495] {
        call.hear(&late, ms, &moving("send me the report before Friday"));
    }
    assert!(call.told().is_empty());
}

#[test]
fn a_stream_whose_sound_went_to_the_next_one_says_nothing_again() {
    let mut call = Call::new();
    let old = call.socket(Channel::System, 0, 0);
    call.hear(&old, 1_000, &moving("we can start"));
    let new = call.socket(Channel::System, 1, 900);
    call.moved(&old, &new, 1_050);
    assert_eq!(so_far(&call.told()).len(), 1);
    call.hear(&old, 1_095, &moving("we can start"));
    assert!(call.told().is_empty(), "the next stream has the side now");
    // And after its end nothing of it can come again.
    call.hear(&old, 1_200, r#"{"tokens": [{"text": " we can start", "start_ms": 0, "end_ms": 600, "is_final": true}, {"text": "<end>", "is_final": true}]}"#);
    let told = call.told().len();
    call.hear(&old, 1_300, r#"{"tokens": []}"#);
    assert!(told <= 1 && call.told().is_empty());
}

#[test]
fn a_late_translation_of_an_echo_goes_nowhere() {
    let mut call = Call::new();
    call.levels = Some([0.02, 0.09]);
    let (theirs, mine) = (call.socket(Channel::System, 0, 0), call.socket(Channel::Mic, 0, 300));
    for (at, reply) in replies(TRANSLATED_LATE) {
        call.hear(&mine, at, &reply);
        call.hear(&theirs, at, &reply);
    }
    let told = call.told();
    let record = Record::of(&told);
    let own = told.iter().filter(|input| matches!(input, Input::OwnTranslation(_))).count();
    assert_eq!((own, record.ended_gone), (3, 3), "only the other side's three");
    assert_eq!(record.translations.len(), 3);
}

#[test]
fn a_line_the_engine_closes_without_a_word_is_gone_and_a_lost_stream_says_so() {
    let mut call = Call::new();
    let socket = call.socket(Channel::Mic, 0, 0);
    call.hear(&socket, 300, r#"{"tokens": [{"text": "Uh", "is_final": false}]}"#);
    call.hear(&socket, 900, r#"{"tokens": [{"text": "<end>", "is_final": true}]}"#);
    let told = call.told();
    let [Input::Words(words), Input::Gone(gone)] = told.as_slice() else { panic!("{} messages", told.len()) };
    assert_eq!((words.ear_line, gone.reason), (gone.ear_line, GoneReason::Empty));
    // The stream ends in the middle of a line: the keeper ends it when no words follow.
    call.hear(&socket, 1_500, r#"{"tokens": [{"text": "But", "is_final": false}]}"#);
    call.ended(&socket, 1_600, false);
    assert!(matches!(call.told().as_slice(), [Input::Words(_), Input::Break(broken)] if broken.side == Side::Me));
    // One that has nothing open ends quietly; a lost one always says so.
    let quiet = call.socket(Channel::System, 0, 0);
    call.ended(&quiet, 1_700, false);
    assert!(call.told().is_empty());
    let lost = call.socket(Channel::System, 1, 0);
    call.ended(&lost, 1_800, true);
    assert!(matches!(call.told().as_slice(), [Input::Break(broken)] if broken.side == Side::Them));
}

#[test]
fn one_microphone_that_hears_everybody_speaks_for_both_and_a_new_start_never_uses_a_number_again() {
    let mut call = Call { ear: FirstEar::new(true), ..Call::new() };
    // As loud as one side can be over the other: with one track nobody knows who spoke, and nothing is an echo.
    call.levels = Some([0.02, 0.09]);
    let mut numbers = Vec::new();
    for run in 0..2 {
        call.told.extend(call.ear.start(at(run * 10_000)));
        let socket = call.socket(Channel::Mic, run, run * 10_000);
        call.hear(&socket, run * 10_000 + 900, r#"{"tokens": [{"text": "Yes", "start_ms": 10, "end_ms": 300, "is_final": true}, {"text": "<end>", "is_final": true}]}"#);
        call.ended(&socket, run * 10_000 + 1_000, true);
        let told = call.told();
        let [Input::End(end), Input::Break(broken)] = told.as_slice() else { panic!("{} messages", told.len()) };
        assert_eq!((end.side, end.echo, broken.side), (Side::Both, false, Side::Both));
        numbers.push(end.ear_line);
    }
    assert!(numbers[0] < numbers[1], "{numbers:?}");
}

// ---- AssemblyAI and ElevenLabs -----------------------------------------------------------------------------------------

#[test]
fn every_word_assemblyai_sends_keeps_its_time_and_confidence_also_when_the_text_is_written_anew() {
    let stream = include_str!("streams/assemblyai_words.jsonl");
    let mut call = Call::new();
    let socket = call.open(Engine::AssemblyAi, Channel::System, 0, 10_000);
    call.play(&socket, stream);
    let told = call.told();
    let record = Record::of(&told);
    assert_eq!(record.lines(), [("We can pay 15,000 riyals first.", ""), ("Is Friday fine?", "")]);
    assert!(record.ends.iter().flat_map(|end| &end.words).all(|w| w.start_ms.is_some() && w.end_ms.is_some() && w.conf.is_some()));
    let price = &record.ends[0].words[3];
    assert_eq!((price.start_ms, price.end_ms, price.conf), (Some(11_140), Some(12_080), Some(0.58)), "both words that were one number, as sure as the less sure one");
    assert_eq!((record.ends[0].start_ms, record.ends[0].end_ms, record.ends[0].lang.as_deref()), (10_400, 13_050, Some("en")));
    // While it is spoken the words it has settled are told apart from its guess.
    let growing: Vec<_> = so_far(&told).into_iter().filter(|words| words.ear_line == 1).map(|words| (words.fixed.len(), words.moving.len())).collect();
    assert_eq!(growing[..3], [(0, 1), (1, 1), (2, 1)]);
}

/// The relay has to know it, so that the same company never hears a line a second time.
#[test]
fn everything_that_is_told_of_a_line_says_whose_engine_wrote_it() {
    let streams = [
        (Engine::Soniox, "soniox", TRANSLATED),
        (Engine::Soniox, "soniox", WORDS_ONLY),
        (Engine::AssemblyAi, "assemblyai", include_str!("streams/assemblyai_words.jsonl")),
        (Engine::ElevenLabs, "elevenlabs", include_str!("streams/elevenlabs_words.jsonl")),
    ];
    for (engine, name, stream) in streams {
        let mut call = Call::new();
        let socket = call.open(engine, Channel::System, 0, 0);
        call.play(&socket, stream);
        let told: Vec<Value> = call.told().iter().map(|input| serde_json::to_value(input).unwrap()).collect();
        let of = |kind: &str| told.iter().filter(|input| input["in"] == kind).map(|input| &input["data"]["ear1"]).collect::<Vec<_>>();
        for kind in ["words", "end"] {
            assert!(!of(kind).is_empty() && of(kind).iter().all(|ear1| *ear1 == name), "{name}, {kind}: {:?}", of(kind));
        }
    }
}

#[test]
fn every_word_elevenlabs_sends_keeps_its_time_and_what_it_does_not_send_stays_out() {
    let stream = include_str!("streams/elevenlabs_words.jsonl");
    let mut call = Call::new();
    let socket = call.open(Engine::ElevenLabs, Channel::Mic, 0, 0);
    call.play(&socket, stream);
    let told = call.told();
    let record = Record::of(&told);
    assert_eq!(record.lines(), [("غداً نرسل العقد.", ""), ("کل تک بھیج دیں گے۔", "")]);
    assert_eq!(record.ends.iter().map(|end| end.lang.as_deref()).collect::<Vec<_>>(), [Some("ar"), Some("ur")], "two letters, also when it says three");
    let words = &record.ends[0].words;
    assert_eq!(words.iter().map(|w| (w.start_ms, w.end_ms)).collect::<Vec<_>>(), [(Some(400), Some(900)), (Some(1_000), Some(1_400)), (Some(1_450), Some(2_100))]);
    assert!((words[2].conf.unwrap() - 0.4966).abs() < 0.001, "its logarithm as a share of 1");
    // Before a text is committed it has no words of its own, and all of it may still change.
    assert!(so_far(&told).iter().all(|words| words.fixed.is_empty() && !words.moving.is_empty()));
    // Committed without times: the text alone.
    let mut plain = Call::new();
    let bare = r#"{"at_ms": 900, "reply": {"message_type": "committed_transcript", "text": "All good."}}"#;
    let socket = plain.open(Engine::ElevenLabs, Channel::Mic, 0, 0);
    plain.play(&socket, bare);
    let record = Record::of(&plain.told());
    assert!(record.ends[0].words.len() == 2 && record.ends[0].words.iter().all(|w| (w.start_ms, w.end_ms, w.conf) == (None, None, None)));
}

#[test]
fn a_name_that_says_nothing_about_the_speaker_is_left_out() {
    let speaker = |label: &str| {
        let mut call = Call::new();
        let message = json!({"type": "Turn", "turn_order": 0, "turn_is_formatted": true, "end_of_turn": true, "transcript": "Good.", "speaker_label": label,
            "words": [{"text": "Good.", "start": 100, "end": 400, "confidence": 0.9, "word_is_final": true}]});
        let stream = json!({"at_ms": 500, "reply": message}).to_string();
        let socket = call.open(Engine::AssemblyAi, Channel::System, 0, 0);
        call.play(&socket, &stream);
        Record::of(&call.told()).ends[0].speaker.clone()
    };
    assert_eq!((speaker("B").as_deref(), speaker("UNKNOWN"), speaker("")), (Some("s2"), None, None));
}

// ---- a long line is cut ---------------------------------------------------------------------------------------------

/// What a long turn is made of: its words, the runs of them that belong together, and its translation.
struct Speech {
    words: Vec<HeardWord>,
    together: Vec<(usize, usize)>,
    /// Each word of the translation with the sentence (from 0) it is in.
    ours: Vec<(String, usize)>,
    /// The sentence each word is in.
    sentence: Vec<usize>,
    replies: Vec<(u64, String)>,
}

/// `ms` of speech without a pause as Soniox streams it: a reply every 300 ms, the newest two to five words still
/// changing, words in pieces of a few letters, and each sentence's translation in two chunks a moment after its words.
/// `letters`: how long the translation of a sentence is.
fn long_speech(sentences: &[&str], ms: u64, seed: u64, marks: bool, letters: fn(&str) -> f64) -> Speech {
    let (words, together) = speech(sentences, ms, seed, |dice| dice.roll(40), marks);
    let mut dice = Dice(seed + 7);
    let starts: std::collections::HashSet<String> = sentences.iter().map(|s| s.split(' ').next().unwrap().trim_matches(['[', ']']).to_string()).collect();
    let mut sentence = Vec::new();
    let mut at = 0;
    // A sentence begins behind a full stop, or (without marks) where `speech` began one.
    let mut left = 0;
    for word in &words {
        if left == 0 {
            let same = |s: &&&str| s.split(' ').next().unwrap().trim_matches(['[', ']']) == word.text.trim_end_matches('.');
            assert!(starts.contains(word.text.trim_end_matches('.')));
            let from = sentence.len();
            let whole = sentences.iter().filter(same).find(|s| s.split(' ').enumerate().all(|(i, w)| words.get(from + i).is_some_and(|said| said.text.trim_end_matches('.') == w.trim_matches(['[', ']'])))).unwrap();
            left = whole.split(' ').count();
            at += 1;
        }
        left -= 1;
        sentence.push(at - 1);
    }
    let mut ours = Vec::new();
    for n in 0..at {
        let said: Vec<&HeardWord> = words.iter().zip(&sentence).filter(|(_, s)| **s == n).map(|(word, _)| word).collect();
        let said: Vec<&str> = said.iter().map(|word| word.text.as_str()).collect();
        let count = (letters(&said.join(" ")) / 5.0).ceil().max(2.0) as usize;
        for i in 0..count {
            let stop = if marks && i + 1 == count { "." } else { "" };
            ours.push((format!("{}{n:03}{stop}", ["to", "of", "in", "at"][i % 4]), n));
        }
    }
    let (mut settled, mut sent, mut replies) = (0, 0, Vec::new());
    let mut waiting: std::collections::VecDeque<(u64, usize)> = std::collections::VecDeque::new();
    let end = words.last().unwrap().end_ms.unwrap();
    let mut now = 1_200;
    while now < end + 300 {
        let heard = words.iter().take_while(|word| word.start_ms.unwrap() < now).count();
        let next = settled.max(heard.saturating_sub(2 + dice.roll(4) as usize));
        let mut tokens = Vec::new();
        for (at, word) in words[settled..heard].iter().enumerate() {
            tokens.extend(pieces(word, settled + at < next, settled + at > 0));
        }
        // The first half of a sentence's translation comes once half of it is settled, the rest with its last word.
        for n in 0..=sentence[heard.max(1) - 1] {
            let from = sentence.iter().position(|s| *s == n).unwrap();
            let to = sentence.iter().rposition(|s| *s == n).unwrap() + 1;
            let mine = ours.iter().filter(|(_, s)| *s == n).count();
            let first = ours.iter().position(|(_, s)| *s == n).unwrap();
            for (after, upto) in [((from + to) / 2, first + mine / 2), (to, first + mine)] {
                if settled < after && after <= next {
                    waiting.push_back((now + 200 + dice.roll(500), upto));
                }
            }
        }
        while waiting.front().is_some_and(|(at, _)| *at <= now) {
            let (_, upto) = waiting.pop_front().unwrap();
            tokens.extend(translated(&ours[sent..upto], sent > 0));
            sent = upto;
        }
        settled = next;
        replies.push((now, json!({"tokens": tokens}).to_string()));
        now += 300;
    }
    let mut tokens: Vec<Value> = words[settled..].iter().enumerate().flat_map(|(at, word)| pieces(word, true, settled + at > 0)).collect();
    tokens.extend(translated(&ours[sent..], sent > 0));
    tokens.push(json!({"text": "<end>", "is_final": true}));
    replies.push((now, json!({"tokens": tokens}).to_string()));
    Speech { words, together, ours, sentence, replies }
}

/// A translation as long as what was said. From Arabic or Urdu into English that is shorter than the rule expects.
fn as_long(said: &str) -> f64 {
    said.chars().filter(|c| *c != ' ').count() as f64
}

/// One as long as the rule expects: into English longer than the Arabic or Urdu it comes from.
fn as_expected(said: &str) -> f64 {
    translated_letters(said, "to")
}

fn pieces(word: &HeardWord, settled: bool, space: bool) -> Vec<Value> {
    let letters: Vec<char> = word.text.chars().collect();
    let (start, end) = (word.start_ms.unwrap(), word.end_ms.unwrap());
    let count = letters.len().div_ceil(4) as u64;
    let piece = |(at, piece): (usize, &[char])| {
        let text = format!("{}{}", if at == 0 && space { " " } else { "" }, piece.iter().collect::<String>());
        let part = (end - start) / count;
        let (from, to) = (start + part * at as u64, if at as u64 + 1 == count { end } else { start + part * (at as u64 + 1) });
        json!({"text": text, "start_ms": from, "end_ms": to, "confidence": 0.95, "is_final": settled, "translation_status": "original"})
    };
    letters.chunks(4).enumerate().map(piece).collect()
}

fn translated(words: &[(String, usize)], space: bool) -> Vec<Value> {
    let token = |(at, (word, _)): (usize, &(String, usize))| json!({"text": format!("{}{word}", if at > 0 || space { " " } else { "" }), "is_final": true, "translation_status": "translation"});
    words.iter().enumerate().map(token).collect()
}

/// The lines of a record as places in the speech: the words from .. to of each.
fn places(record: &Record, said: &Speech) -> Vec<(usize, usize)> {
    let mut at = 0;
    let mut places = Vec::new();
    for end in &record.ends {
        let to = at + end.words.len();
        assert_eq!(end.words.iter().map(|w| w.text.as_str()).collect::<Vec<_>>(), said.words[at..to].iter().map(|w| w.text.as_str()).collect::<Vec<_>>());
        assert_eq!((end.start_ms, end.end_ms), (said.words[at].start_ms.unwrap(), said.words[to - 1].end_ms.unwrap()));
        places.push((at, to));
        at = to;
    }
    assert_eq!(at, said.words.len(), "none lost, none twice");
    places
}

/// Every line at most 18 s long and no fact cut in two, and the translation shared out whole.
fn check_long(name: &str, record: &Record, said: &Speech) {
    let places = places(record, said);
    for (&(from, to), end) in places.iter().zip(&record.ends) {
        assert!(end.end_ms - end.start_ms <= 18_000, "{name}: {} ms", end.end_ms - end.start_ms);
        for &(first, last) in &said.together {
            assert!(last < from || first >= to || (first >= from && last < to), "{name}: {} is cut in two", text(&said.words[first..=last]));
        }
    }
    let ours: Vec<&str> = record.ends.iter().flat_map(|end| record.translations.get(&end.ear_line).map_or("", String::as_str).split_whitespace()).collect();
    assert_eq!(ours, said.ours.iter().map(|(word, _)| word.as_str()).collect::<Vec<_>>(), "{name}: every translated word is there once");
}

#[test]
fn five_minutes_of_speech_are_cut_into_lines_and_every_word_and_translated_word_is_in_one_of_them() {
    five_minutes(as_long);
}

#[test]
fn five_minutes_with_a_translation_as_long_as_expected_are_shared_out_as_well() {
    five_minutes(as_expected);
}

fn five_minutes(letters: fn(&str) -> f64) {
    for (name, sentences) in [("English", &ENGLISH[..]), ("Arabic", &ARABIC[..]), ("Urdu", &URDU[..])] {
        // The hard case for five minutes: nothing says where a sentence ends.
        for (marks, ms) in [(true, 120_000), (false, 300_000)] {
            let said = long_speech(sentences, ms, 3, marks, letters);
            let mut call = Call::new();
            call.ear.names(names());
            let socket = call.socket(Channel::System, 0, 0);
            for (ms, reply) in &said.replies {
                call.hear(&socket, *ms, reply);
            }
            call.tick(3_600_000);
            let told = call.told();
            let record = Record::of(&told);
            check_long(name, &record, &said);
            assert!(record.ends.len() as u64 >= ms.div_ceil(18_000), "{name}: {} lines", record.ends.len());
            // While it is spoken no line grows beyond its limit either, and a line keeps its beginning.
            let mut begins = std::collections::HashMap::new();
            for words in so_far(&told) {
                assert_eq!(*begins.entry(words.ear_line).or_insert(words.start_ms), words.start_ms);
            }
            // With full stops every line ends with its sentence and has just the translation of its sentences.
            let mut right = 0;
            for (&(from, to), end) in places(&record, &said).iter().zip(&record.ends) {
                let ours = record.translations.get(&end.ear_line).map_or("", String::as_str);
                let numbers: Vec<usize> = ours.split_whitespace().map(|word| word[2..5].parse().unwrap()).collect();
                let (first, last) = (said.sentence[from], said.sentence[to - 1]);
                assert!(numbers.iter().all(|n| *n + 1 >= first && *n <= last + 1), "{name}: sentences {first} to {last} have {numbers:?}");
                right += usize::from(numbers.first() == Some(&first) && numbers.last() == Some(&last));
            }
            if marks {
                assert_eq!(right, record.ends.len(), "{name}");
            }
        }
    }
}

#[test]
fn a_long_line_that_was_an_echo_goes_with_all_it_was_cut_into() {
    // No sentence twice: the echo filter looks for words that were said once.
    let once = |said: &Speech| {
        let sentences: Vec<String> = (0..=*said.sentence.last().unwrap()).map(|n| said.words.iter().zip(&said.sentence).filter(|(_, s)| **s == n).map(|(w, _)| w.text.as_str()).collect::<Vec<_>>().join(" ")).collect();
        sentences.iter().enumerate().all(|(at, sentence)| !sentences[..at].contains(sentence))
    };
    let said = (1..).map(|seed| long_speech(&ENGLISH, 30_000, seed, true, as_long)).find(once).unwrap();
    let mut call = Call::new();
    call.levels = Some([0.02, 0.09]);
    let (theirs, mine) = (call.socket(Channel::System, 0, 0), call.socket(Channel::Mic, 0, 300));
    for (ms, reply) in &said.replies {
        call.hear(&mine, *ms, reply);
        call.hear(&theirs, *ms, reply);
    }
    call.tick(3_600_000);
    let told = call.told();
    let record = Record::of(&told);
    assert!(record.ends.iter().all(|end| end.side == Side::Them), "nothing of the echo is left");
    assert!(record.ends.len() >= 2 && record.ended_gone >= 2, "both were cut");
    check_long("the other side", &record, &said);
}

#[test]
fn a_hand_over_in_the_middle_of_a_long_line_loses_nothing() {
    let said = long_speech(&ENGLISH, 60_000, 9, true, as_long);
    for ms in [9_000, 21_000, 33_300] {
        let mut call = Call::new();
        let (old, new) = (call.socket(Channel::System, 0, 0), call.socket(Channel::System, 1, ms));
        let (first, second) = cut_stream(&said.replies, ms);
        let (last, before) = first.split_last().unwrap();
        for (at, reply) in before {
            call.hear(&old, *at, reply);
        }
        call.moved(&old, &new, ms);
        call.hear(&old, last.0, &last.1);
        call.ended(&old, last.0, false);
        for (at, reply) in &second {
            call.hear(&new, *at, reply);
        }
        call.tick(3_600_000);
        let record = Record::of(&call.told());
        let words: Vec<&str> = record.ends.iter().flat_map(|end| end.text.split(' ')).collect();
        assert_eq!(words, said.words.iter().map(|w| w.text.as_str()).collect::<Vec<_>>(), "at {ms}");
        assert!(record.ends.iter().all(|end| end.end_ms - end.start_ms <= 18_000));
        let ours: Vec<&str> = record.ends.iter().flat_map(|end| record.translations.get(&end.ear_line).map_or("", String::as_str).split_whitespace()).collect();
        assert_eq!(ours, said.ours.iter().map(|(word, _)| word.as_str()).collect::<Vec<_>>(), "at {ms}");
    }
}

#[test]
fn a_second_hand_over_in_one_long_line_says_no_word_twice() {
    second_hand_over(|at| vec![format!("ours{at:02}")]);
}

#[test]
fn a_second_hand_over_shares_out_a_translation_of_another_length_only_once() {
    // How much of it goes with the words before the hand-over comes out differently once all of it is there.
    second_hand_over(|at| if at % 2 == 0 { vec![format!("ours{at:02}")] } else { vec![] });
    second_hand_over(|at| vec![format!("ours{at:02}"), format!("more{at:02}")]);
}

/// 40 words in three runs, each with the words that `translate` gives for its number.
fn second_hand_over(translate: fn(u64) -> Vec<String>) {
    // The half of the first run waits, the second run speaks on past a cut, and then its audio moves on as well.
    let mut call = Call::new();
    let runs: Vec<Socket> = [0, 6_000, 21_600].into_iter().zip(0..).map(|(base_ms, run)| call.socket(Channel::System, run, base_ms)).collect();
    let word = |at: u64, base: u64, is_final: bool| json!({"text": format!(" word{at:02}"), "start_ms": at * 600 - base, "end_ms": at * 600 + 560 - base, "is_final": is_final, "translation_status": "original"});
    // Each word comes with its translation.
    let reply = |tokens: &[Value]| {
        let said = tokens.iter().filter_map(|token| token["text"].as_str()?.strip_prefix(" word")?.parse().ok());
        let ours = said.flat_map(translate).map(|text| json!({"text": format!(" {text}"), "is_final": true, "translation_status": "translation"}));
        json!({"tokens": tokens.iter().cloned().chain(ours).collect::<Vec<_>>()}).to_string()
    };
    let end = json!({"text": "<end>", "is_final": true});
    for at in 0..10 {
        call.hear(&runs[0], at * 600 + 600, &reply(&[word(at, 0, true)]));
    }
    call.moved(&runs[0], &runs[1], 6_000);
    call.hear(&runs[0], 6_050, &reply(std::slice::from_ref(&end)));
    for at in 10..36 {
        call.hear(&runs[1], at * 600 + 600, &reply(&[word(at, 6_000, true)]));
    }
    call.moved(&runs[1], &runs[2], 21_600);
    call.hear(&runs[1], 21_650, &reply(std::slice::from_ref(&end)));
    for at in 36..40 {
        call.hear(&runs[2], at * 600 + 600, &reply(&[word(at, 21_600, true)]));
    }
    call.hear(&runs[2], 24_700, &reply(&[end]));
    call.tick(3_600_000);
    let record = Record::of(&call.told());
    let words: Vec<&str> = record.ends.iter().flat_map(|end| end.text.split(' ')).collect();
    assert_eq!(words, (0..40).map(|at| format!("word{at:02}")).collect::<Vec<_>>());
    assert!(record.ends.len() >= 2 && record.ends.iter().all(|end| end.end_ms - end.start_ms <= 18_000));
    let ours: Vec<&str> = record.ends.iter().flat_map(|end| record.translations.get(&end.ear_line).map_or("", String::as_str).split_whitespace()).collect();
    assert_eq!(ours, (0..40).flat_map(translate).collect::<Vec<_>>(), "and no translated word is lost");
}

// ---- Hindi letters -----------------------------------------------------------------------------------------------------

#[test]
fn urdu_in_hindi_letters_is_written_in_urdu_letters_and_the_translation_is_not_touched() {
    let mut call = Call::new();
    let socket = call.socket(Channel::System, 0, 0);
    let said = |text: &str, start: u64| json!({"text": text, "start_ms": start, "end_ms": start + 200, "confidence": 0.8, "language": "hi", "is_final": true, "translation_status": "original"});
    let ours = json!({"text": "वह is Hindi.", "language": "en", "is_final": true, "translation_status": "translation"});
    let tokens = [said("मैं", 0), said(" ठी", 300), said("क", 400), said(" हूँ।", 600), ours, json!({"text": "<end>", "is_final": true})];
    call.hear(&socket, 900, &json!({"tokens": tokens}).to_string());
    let record = Record::of(&call.told());
    assert_eq!(record.lines(), [("میں ٹھیک ہوں۔", "वह is Hindi.")]);
    assert_eq!((record.ends[0].lang.as_deref(), record.ends[0].words[1].end_ms), (Some("ur"), Some(600)));
}

#[test]
fn the_urdu_letters_are_the_caption_window_s() {
    // Every pair of the window's tables, and its own tests.
    let window = include_str!("../../../desktop/src/lib/devanagari.ts");
    let quoted = |text: &str| text.split('"').skip(1).step_by(2).map(str::to_string).collect::<Vec<_>>();
    let table = |name: &str| {
        let from = window.find(name).unwrap_or_else(|| panic!("{name}"));
        quoted(&window[from..from + window[from..].find("};").unwrap()])
    };
    let mut seen = 0;
    for (name, before) in [("const CONSONANTS", ""), ("const VOWEL_START", ""), ("const VOWEL_INSIDE", "क")] {
        for two in table(name).chunks(2) {
            assert_eq!(in_urdu_letters(&format!("{before}{}", two[0])), format!("{}{}", if before.is_empty() { "" } else { "ک" }, two[1]), "{}", two[0]);
            seen += 1;
        }
    }
    assert!(seen > 60, "{seen}");
    let tests = include_str!("../../../desktop/src/lib/devanagari.test.ts");
    let cases: Vec<_> = tests.lines().filter(|line| line.contains("expect(devanagariToUrdu(")).map(quoted).collect();
    assert!(cases.len() >= 8);
    for case in cases {
        assert_eq!(in_urdu_letters(&case[0]), case[1]);
    }
    // No letter of Hindi is left, whichever it is.
    for c in ('\u{0904}'..='\u{0939}').chain('\u{093e}'..='\u{094d}').chain('\u{0958}'..='\u{096f}') {
        let written = in_urdu_letters(&format!("क{c}"));
        assert!(!written.chars().any(|c| ('\u{0900}'..='\u{097f}').contains(&c)), "{c} in {written}");
    }
}

/// The words of `text` one after the other, each `ms` long.
fn spoken(text: &str, ms: u64) -> Vec<HeardWord> {
    text.split(' ').zip(0..).map(|(text, at)| HeardWord { text: text.into(), start_ms: Some(at * ms), end_ms: Some((at + 1) * ms), ..HeardWord::default() }).collect()
}

/// AssemblyAI's message of a turn: `words` with the first `settled` of them settled, `end`: its written end.
fn turn_message(words: &[HeardWord], settled: usize, end: bool, text: &str) -> String {
    let list: Vec<Value> = words.iter().enumerate().map(|(at, word)| json!({"text": word.text, "start": word.start_ms, "end": word.end_ms, "confidence": 0.9, "word_is_final": at < settled})).collect();
    json!({"type": "Turn", "turn_order": 0, "turn_is_formatted": end, "end_of_turn": end, "transcript": text, "words": list, "language_code": "en"}).to_string()
}

#[test]
fn a_long_turn_of_assemblyai_is_cut_and_its_end_written_anew_says_no_word_twice() {
    let (words, together) = (1..).map(|seed| speech(&ENGLISH, 60_000, seed, |dice| dice.roll(40), false)).find(|(words, _)| text(words).contains("fifteen thousand")).unwrap();
    let mut call = Call::new();
    call.ear.names(names());
    let socket = call.open(Engine::AssemblyAi, Channel::System, 0, 0);
    let mut say = |ms: u64, message: &str| call.hear(&socket, ms, message);
    for heard in 1..=words.len() {
        let now = words[heard - 1].end_ms.unwrap() + 250;
        say(now, &turn_message(&words[..heard], heard.saturating_sub(3), false, &text(&words[..heard])));
    }
    // At its end the turn is written anew: numbers in digits, so there are fewer words than before.
    let mut written: Vec<HeardWord> = Vec::new();
    let mut at = 0;
    while at < words.len() {
        if text(&words[at..(at + 2).min(words.len())]) == "fifteen thousand" {
            written.push(HeardWord { text: "15,000".into(), end_ms: words[at + 1].end_ms, ..words[at].clone() });
            at += 2;
        } else {
            written.push(words[at].clone());
            at += 1;
        }
    }
    assert!(written.len() < words.len());
    say(words.last().unwrap().end_ms.unwrap() + 900, &turn_message(&written, written.len(), true, &text(&written)));
    let record = Record::of(&call.told());
    assert!(record.ends.len() >= 4 && record.ends.iter().all(|end| end.end_ms - end.start_ms <= 18_000));
    // The words' times tell each word apart, however it is written: every moment that was spoken is there once.
    let times: Vec<u64> = record.ends.iter().flat_map(|end| &end.words).map(|w| w.start_ms.unwrap()).collect();
    assert!(times.windows(2).all(|two| two[0] < two[1]), "in order, none twice");
    let digits = |line: &str| line.replace("fifteen thousand", "15,000");
    let said = record.ends.iter().map(|end| end.text.as_str()).collect::<Vec<_>>().join(" ");
    assert_eq!(digits(&said), digits(&text(&words)), "none lost");
    for (first, last) in together {
        let whole = [words[first].start_ms.unwrap(), words[last].end_ms.unwrap()];
        assert!(record.ends.iter().any(|end| end.start_ms <= whole[0] && whole[1] <= end.end_ms), "{} is cut in two", text(&words[first..=last]));
    }
}

#[test]
fn a_short_line_said_while_the_other_side_was_louder_is_marked() {
    let marked = |levels: Option<[f32; 2]>, channel: Channel, said: &str| {
        let mut call = Call::new();
        call.levels = levels;
        let socket = call.open(Engine::AssemblyAi, channel, 0, 0);
        call.hear(&socket, 5_000, &turn_message(&spoken(said, 250), 9, true, said));
        Record::of(&call.told()).ends[0].echo
    };
    let (theirs, ours) = (Some([0.02, 0.09]), Some([0.09, 0.02]));
    assert!(marked(theirs, Channel::Mic, "Yes, okay.") && marked(ours, Channel::System, "Yes."));
    assert!(!marked(theirs, Channel::Mic, "Yes, okay then."), "three words are enough to find an echo out");
    assert!(!marked(ours, Channel::Mic, "Yes.") && !marked(theirs, Channel::System, "Yes."));
    assert!(!marked(None, Channel::Mic, "Yes."), "no level, no answer");
    assert!(!is_the_other_side(Channel::Mic, [None, Some(0.09)]) && !is_the_other_side(Channel::Mic, [Some(0.02), None]));
}

// ---- a stream that breaks, and its sound heard again -------------------------------------------------------------------

/// One final word of a stream without a translation.
fn final_word(text: &str, start_ms: u64) -> Value {
    json!({"text": format!(" {text}"), "start_ms": start_ms, "end_ms": start_ms + 200, "confidence": 0.95, "is_final": true})
}

/// The stream of the other side broke; its sound is kept, and the next stream starts at `from` in the recording.
fn broke(call: &mut Call, socket: &Socket, ms: u64, from: u64) -> (Vec<Input>, Socket) {
    call.told.extend(call.ear.heard_again(socket.channel, socket.run, at(ms)));
    call.ended(socket, ms, true);
    let told = call.told();
    call.told.extend(call.ear.start(at(ms)));
    (told, call.socket(Channel::System, socket.run + 1, from))
}

#[test]
fn a_line_its_stream_broke_in_stays_until_its_words_come_again() {
    let mut call = Call::new();
    let socket = call.socket(Channel::System, 0, 0);
    call.hear(&socket, 1_000, &json!({"tokens": [final_word("Agreed.", 100), {"text": "<end>", "is_final": true}]}).to_string());
    call.hear(&socket, 2_000, &json!({"tokens": [final_word("We", 1_100), final_word("can", 1_400), final_word("pay", 1_700)]}).to_string());
    assert_eq!(call.ear.finished_to(Channel::System, 0), None, "nothing of this turn is finished");
    // The next stream starts where the last finished line ended, and hears the line from its beginning.
    let (told, next) = broke(&mut call, &socket, 2_100, 300);
    assert!(matches!(told.last(), Some(Input::Break(_))) && Record::of(&told).gone.is_empty(), "what was heard stays on the screen");
    let broken = so_far(&told).last().unwrap().ear_line;

    call.hear(&next, 8_000, &json!({"tokens": [final_word("We", 800), final_word("can", 1_100)]}).to_string());
    let told = call.told();
    let [Input::Gone(gone), Input::Words(words)] = told.as_slice() else { panic!("{} messages", told.len()) };
    assert_eq!((gone.ear_line, gone.reason, gone.side), (broken, GoneReason::Empty, Side::Them));
    assert!(words.ear_line > broken && words.start_ms == 1_100, "a line of its own, at its time in the recording");
    call.hear(&next, 9_000, &json!({"tokens": [final_word("pay", 1_400), final_word("ninety.", 1_700), {"text": "<end>", "is_final": true}]}).to_string());
    let told = call.told();
    assert_eq!(Record::of(&told).lines(), [("We can pay ninety.", "")]);
    assert!(Record::of(&told).gone.is_empty(), "taken back once");
}

#[test]
fn the_finished_lines_of_a_long_turn_stay_when_its_stream_breaks() {
    let mut call = Call::new();
    let socket = call.socket(Channel::System, 0, 10_000);
    let sentence = "The first part of the work is ready and the second part needs another week because the drawings came late and the office was closed on Thursday and Friday so nobody could answer us.";
    let words: Vec<&str> = sentence.split_whitespace().collect();
    let starts = |n: usize| 100 + n as u64 * 250;
    let tokens: Vec<Value> = words.iter().enumerate().map(|(n, text)| final_word(text, starts(n))).collect();
    call.hear(&socket, 9_000, &json!({"tokens": tokens}).to_string());
    call.hear(&socket, 10_000, &json!({"tokens": [final_word("And", starts(words.len())), final_word("then", starts(words.len() + 1)), final_word("we", starts(words.len() + 2))]}).to_string());
    let to = call.ear.finished_to(Channel::System, 0).expect("a long turn is cut while it is being said");
    assert_eq!(to, 10_000 + starts(words.len() - 1) + 200, "at the end of its sentence");
    let (told, next) = broke(&mut call, &socket, 10_100, to);
    assert_eq!(Record::of(&told).lines().iter().map(|(text, _)| *text).collect::<Vec<_>>().join(" "), sentence);

    call.hear(&next, 20_000, &json!({"tokens": [final_word("And", 50), final_word("then", 300), final_word("we", 550), final_word("start.", 800), {"text": "<end>", "is_final": true}]}).to_string());
    let after = Record::of(&call.told());
    assert_eq!(after.lines(), [("And then we start.", "")], "the rest is another turn, whole");
    assert_eq!(after.gone.len(), 1, "only the line it broke in is taken back");
}

#[test]
fn a_stream_that_breaks_with_nothing_kept_takes_no_line_back() {
    let mut call = Call::new();
    let socket = call.socket(Channel::System, 0, 0);
    call.hear(&socket, 1_000, &json!({"tokens": [final_word("We", 100), final_word("can", 400)]}).to_string());
    call.ended(&socket, 1_100, true);
    call.told.extend(call.ear.start(at(1_100)));
    let next = call.socket(Channel::System, 1, 1_100);
    call.hear(&next, 3_000, &json!({"tokens": [final_word("Good.", 800), {"text": "<end>", "is_final": true}]}).to_string());
    assert!(Record::of(&call.told()).gone.is_empty(), "its words never come again, so they stay");
}

/// "Yes we agree" is said when the sound moves to the next stream. Only when its next words are joined to it is that all of it:
/// a stream that sends nothing may be slow.
#[test]
fn a_half_that_nobody_heard_the_rest_of_says_that_it_was_cut() {
    type Then = fn(&mut Call, &Socket);
    let ways: [(&str, Then, &str, bool); 6] = [
        ("the next stream hears its rest", |call, new| call.hear(new, 2_900, &json!({"tokens": [final_word("to", 200), final_word("that.", 500), {"text": "<end>", "is_final": true}]}).to_string()), "Yes we agree to that.", false),
        ("the next stream sends nothing", |_, _| (), "Yes we agree", true),
        ("the next stream ends as well", |call, new| call.ended(new, 2_900, true), "Yes we agree", true),
        ("the streams start again", |call, _| { let told = call.ear.start(at(2_900)); call.told.extend(told) }, "Yes we agree", true),
        ("the sound moves once more", |call, new| { let third = call.socket(Channel::System, 2, 2_900); call.moved(new, &third, 2_900) }, "Yes we agree", true),
        ("the next stream never finishes its rest", |call, new| call.hear(new, 2_900, r#"{"tokens": [{"text": "but", "is_final": false}]}"#), "Yes we agree", true),
    ];
    let mut wrong = Vec::new();
    for (name, then, text, cut) in ways {
        let mut call = Call::new();
        let (old, new) = (call.socket(Channel::System, 0, 0), call.socket(Channel::System, 1, 2_000));
        call.moved(&old, &new, 2_000);
        call.hear(&old, 2_100, &json!({"tokens": [final_word("Yes", 500), final_word("we", 800), final_word("agree", 1_100)], "finished": true}).to_string());
        call.ended(&old, 2_150, false);
        then(&mut call, &new);
        call.tick(60_000);
        let ends: Vec<_> = Record::of(&call.told()).ends.iter().map(|end| (end.text.clone(), end.cut)).collect();
        if ends != [(text.to_string(), cut)] {
            wrong.push(format!("{name}: {ends:?}"));
        }
    }
    assert!(wrong.is_empty(), "{wrong:#?}");
}

/// What `call` ended, with whether it was cut.
fn ended_lines(call: &mut Call) -> Vec<(String, bool)> {
    Record::of(&call.told()).ends.iter().map(|end| (end.text.clone(), end.cut)).collect()
}

/// These words from `start_ms` of their stream on, closed when `is_closed`.
fn says(words: &str, start_ms: u64, is_closed: bool) -> String {
    let tokens = words.split(' ').zip(0..).map(|(word, n)| final_word(word, start_ms + n * 250));
    json!({"tokens": tokens.chain(is_closed.then(|| json!({"text": "<end>", "is_final": true}))).collect::<Vec<_>>()}).to_string()
}

const REST: &str = "agree to this price.";
const NEXT: &str = "That is all.";

/// "We do not agree to this price." is said while the sound moves to the next stream, 2 s into the recording. Whichever way the
/// two parts of it come apart, "agree to this price." is no whole sentence, and what is said after it is.
#[test]
fn the_rest_of_words_that_no_stream_finished_is_cut_too() {
    type Way = fn(&mut Call, [&Socket; 2]);
    // What happens, how, and the lines it leaves: their words, and whether they are cut.
    type Row<'a> = (&'a str, Way, &'a [(&'a str, bool)]);
    let ways: [Row; 9] = [
        ("the old stream ends without a last word", |call, [old, new]| {
            call.hear(new, 2_900, &says(REST, 100, true));
            call.ended(old, 3_000, false);
            call.hear(new, 5_000, &says(NEXT, 2_000, true));
        }, &[(REST, true), (NEXT, false)]),
        ("the next stream has two sentences before that", |call, [old, new]| {
            call.hear(new, 2_900, &says(REST, 100, true));
            call.hear(new, 3_100, &says(NEXT, 1_100, true));
            // The old one still writes, and finishes nothing.
            call.hear(old, 3_150, &says("yet", 1_990, false));
            call.hear(new, 6_000, &says("Goodbye.", 3_000, true));
        }, &[(REST, true), (NEXT, false), ("Goodbye.", false)]),
        ("the old stream says nothing for too long", |call, [_, new]| {
            call.hear(new, 2_900, &says(REST, 100, true));
            call.tick(10_000);
            call.hear(new, 12_000, &says(NEXT, 9_000, true));
        }, &[(REST, true), (NEXT, false)]),
        ("the old stream ended before", |call, [old, new]| {
            call.ended(old, 2_100, false);
            call.hear(new, 2_500, &says("agree to", 100, false));
            call.hear(new, 2_900, &says("this price.", 600, true));
            call.hear(new, 5_000, &says(NEXT, 2_000, true));
        }, &[(REST, true), (NEXT, false)]),
        ("the next stream is slow", |call, [old, new]| {
            call.hear(new, 4_000, &says("agree to", 100, false));
            call.hear(new, 4_400, &says("this price.", 600, true));
            call.ended(old, 4_500, false);
        }, &[(REST, true)]),
        ("the streams start again", |call, [_, new]| {
            call.hear(new, 2_900, &says(REST, 100, true));
            let told = call.ear.start(at(3_000));
            call.told.extend(told);
        }, &[(REST, true)]),
        ("the old stream comes with its last words when they can't be joined any more", |call, [old, new]| {
            call.hear(new, 2_900, &says(REST, 100, true));
            call.tick(4_500);
            call.hear(old, 4_600, r#"{"tokens": [], "finished": true}"#);
            call.hear(new, 6_000, &says(NEXT, 2_000, true));
        }, &[(REST, true), ("We do not", true), (NEXT, false)]),
        ("the old stream closes them in time", |call, [old, new]| {
            call.hear(new, 2_900, &says(REST, 100, true));
            call.hear(old, 3_000, r#"{"tokens": [], "finished": true}"#);
            call.ended(old, 3_050, false);
            call.hear(new, 5_000, &says(NEXT, 2_000, true));
        }, &[("We do not agree to this price.", false), (NEXT, false)]),
        ("the old stream closes them, and begins another line", |call, [old, new]| {
            call.hear(old, 2_100, r#"{"tokens": [{"text": "<end>", "is_final": true}]}"#);
            call.hear(old, 2_150, &says("Or", 1_950, false));
            call.hear(new, 2_900, &says(REST, 100, true));
            call.ended(old, 3_000, false);
        }, &[("We do not agree to this price.", true)]),
    ];
    let mut wrong = Vec::new();
    for (name, way, lines) in ways {
        let mut call = Call::new();
        let (old, new) = (call.socket(Channel::System, 0, 0), call.socket(Channel::System, 1, 2_000));
        call.hear(&old, 1_900, &says("We do not", 1_100, false));
        call.moved(&old, &new, 2_000);
        way(&mut call, [&old, &new]);
        call.tick(60_000);
        let ends = ended_lines(&mut call);
        if ends != lines.iter().map(|(text, cut)| (text.to_string(), *cut)).collect::<Vec<_>>() {
            wrong.push(format!("{name}: {ends:?}"));
        }
    }
    assert!(wrong.is_empty(), "{wrong:#?}");
}

/// What the old stream had said when the sound moved, and what it sent after that. The next stream says "agree to this price.".
#[test]
fn the_next_stream_s_first_words_are_whole_when_nothing_was_open_before_them() {
    let closed = |words: &str, ms: u64| says(words, ms, true);
    // Before the switch, after it, from when on the next stream's words are said, and whether they are cut.
    type Row<'a> = (&'a str, Vec<String>, Vec<String>, u64, bool);
    let rows: [Row; 8] = [
        ("silence", vec![], vec![], 100, false),
        ("a sentence that it finished", vec![says("Good morning.", 500, false), closed("Everybody.", 1_100)], vec![], 100, false),
        ("words that it took back", vec![json!({"tokens": [{"text": "We", "is_final": false}]}).to_string()], vec![r#"{"tokens": [{"text": "<end>", "is_final": true}]}"#.to_string()], 100, false),
        ("words that it wrote after the switch", vec![], vec![says("We do not", 1_100, false)], 100, true),
        ("words that it wrote and finished after the switch, said right before", vec![], vec![closed("We do not", 1_300)], 200, true),
        ("the same, said long before", vec![], vec![closed("We do not", 100)], 400, false),
        ("the same, said right before, with a pause behind it", vec![], vec![closed("We do not", 1_300)], 1_600, false),
        ("the same, with a pause that is too short", vec![], vec![closed("We do not", 1_300)], 1_400, true),
    ];
    let mut wrong = Vec::new();
    for (name, before, after, from, cut) in rows {
        let mut call = Call::new();
        let (old, new) = (call.socket(Channel::System, 0, 0), call.socket(Channel::System, 1, 2_000));
        for (message, ms) in before.iter().zip([1_500, 1_900]) {
            call.hear(&old, ms, message);
        }
        call.moved(&old, &new, 2_000);
        for message in &after {
            call.hear(&old, 2_100, message);
        }
        // What the old stream finished has gone alone by then.
        call.ended(&old, 3_600, false);
        call.tick(3_700);
        call.hear(&new, 6_000, &says(REST, from, true));
        call.tick(60_000);
        let last = ended_lines(&mut call).pop();
        if last != Some((REST.to_string(), cut)) {
            wrong.push(format!("{name}: {last:?}"));
        }
    }
    assert!(wrong.is_empty(), "{wrong:#?}");
}

/// An engine that gives its words no times doesn't say whether they follow at once.
#[test]
fn words_without_times_behind_a_half_that_went_alone_are_cut() {
    let mut call = Call::new();
    let (old, new) = (call.socket(Channel::System, 0, 0), call.socket(Channel::System, 1, 2_000));
    call.moved(&old, &new, 2_000);
    call.hear(&old, 2_100, &says("We do not", 100, true));
    call.tick(4_000);
    call.hear(&new, 9_000, r#"{"tokens": [{"text": "agree to this price.", "is_final": true}, {"text": "<end>", "is_final": true}]}"#);
    call.tick(60_000);
    assert_eq!(ended_lines(&mut call), [("We do not".to_string(), true), (REST.to_string(), true)]);
}

/// A long turn is cut into lines while it is said. Only the first of them holds the rest of what the stream before began.
#[test]
fn only_the_first_line_of_a_long_turn_is_the_rest_of_the_one_before() {
    let said = long_speech(&ENGLISH, 40_000, 9, true, as_long);
    let mut call = Call::new();
    let (old, new) = (call.socket(Channel::System, 0, 0), call.socket(Channel::System, 1, 2_000));
    call.hear(&old, 1_900, &says("We do not", 1_100, false));
    call.moved(&old, &new, 2_000);
    call.ended(&old, 2_100, false);
    for (ms, reply) in &said.replies {
        call.hear(&new, 2_000 + ms, reply);
    }
    call.tick(3_600_000);
    let cut: Vec<bool> = ended_lines(&mut call).into_iter().map(|(_, cut)| cut).collect();
    assert!(cut.len() >= 2 && cut[0] && !cut[1..].contains(&true), "{cut:?}");
}

// ---- what stays in memory ---------------------------------------------------------------------------------------------

#[test]
fn nothing_of_a_call_stays_in_memory_a_minute_after_its_last_stream_ended() {
    let mut call = Call::new();
    let (me, them) = (call.socket(Channel::Mic, 0, 0), call.socket(Channel::System, 0, 0));
    call.hear(&them, 1_000, r#"{"tokens": [{"text": "Good", "start_ms": 100, "end_ms": 300, "is_final": true}, {"text": "<end>", "is_final": true}]}"#);
    call.hear(&them, 2_000, r#"{"tokens": [{"text": "But", "start_ms": 1100, "end_ms": 1300, "is_final": false}]}"#);
    call.hear(&me, 2_000, r#"{"tokens": [{"text": "Yes", "start_ms": 1100, "end_ms": 1300, "is_final": false}]}"#);
    assert_eq!(call.ear.lines(), 3);
    // One side still hears: its line goes on.
    call.ended(&them, 2_100, false);
    assert_eq!(call.ear.lines(), 3);
    call.ended(&me, 2_100, false);
    assert_eq!(call.ear.lines(), 1, "what nobody finished is gone at once");
    // A finished line may still turn out to be an echo of a call that comes back at once; then it goes too.
    call.tick(60_999);
    assert_eq!(call.ear.due(), Some(61_000));
    call.tick(61_000);
    assert_eq!((call.ear.due(), call.ear.lines()), (None, 0));
}

// ---- into the record itself -------------------------------------------------------------------------------------------

/// A live call's record that takes what the ears tell, each at its moment.
struct RecordOfCall {
    keeper: Keeper,
    /// Every line as the newest message has it, in the order they began.
    lines: Vec<Value>,
}

impl RecordOfCall {
    fn new() -> Self {
        let state = json!({"contract": "1.2.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-22T11:00:00+03:00",
            "level": "needed", "sides": {"me": {"lang": "en"}, "them": {"lang": "ar"}}});
        let (keeper, _) = Keeper::new("c_1", Now { steady_ms: 0, rec_ms: 0 }, serde_json::from_value(state).unwrap(), Settings { hear_all_of_me: true });
        let mut record = Self { keeper, lines: Vec::new() };
        // Nobody else hears or translates: what stands in the record is this ear's.
        record.take(0, Input::Relay(Relay::Away));
        record
    }

    fn take(&mut self, ms: u64, input: Input) {
        self.until(ms);
        let outs = self.keeper.take(Now { steady_ms: ms, rec_ms: ms }, input);
        self.read(outs);
    }

    fn until(&mut self, ms: u64) {
        while let Some(due) = self.keeper.next_ms().filter(|due| *due <= ms) {
            let outs = self.keeper.tick(Now { steady_ms: due, rec_ms: due });
            self.read(outs);
        }
    }

    fn read(&mut self, outs: Vec<Out>) {
        for out in outs {
            let Out::Send(message) = out else { continue };
            let message: Value = serde_json::from_str(&message.json).unwrap();
            if message["type"] == "line.gone" {
                self.lines.retain(|line| line["id"] != message["data"]["line_id"]);
            }
            let line = &message["data"]["line"];
            match self.lines.iter_mut().find(|known| known["id"] == line["id"]) {
                _ if line["id"].is_null() => {}
                Some(known) => *known = line.clone(),
                None => self.lines.push(line.clone()),
            }
        }
    }
}

/// What the record holds in the end, in the order it was said: the words of each line, where it begins, and whether it was cut.
fn as_said(call: &mut Call, moves: impl FnOnce(&mut Call) -> Vec<(u64, Vec<Input>)>) -> Vec<(String, u64, bool)> {
    let mut record = RecordOfCall::new();
    for (ms, told) in moves(call) {
        for input in told {
            record.take(ms, input);
        }
    }
    record.until(3_600_000);
    record.lines.sort_by_key(|line| line["start_ms"].as_u64());
    record.lines.iter().map(|line| (line["heard"]["text"].as_str().unwrap().to_string(), line["start_ms"].as_u64().unwrap(), line["cut"] == true)).collect()
}

/// Words from 1.1 s of their stream on that the engine still changes.
fn guess(words: &str) -> String {
    let tokens = words.split(' ').zip(0..).map(|(word, n)| json!({"text": format!(" {word}"), "start_ms": 1_100 + n * 250, "end_ms": 1_300 + n * 250, "is_final": false}));
    json!({"tokens": tokens.collect::<Vec<_>>()}).to_string()
}

/// The sound moves to the next stream 2 s into the recording, in the middle of "We pay fifteen today.". The old stream ends that
/// sentence when the words of the next one are in the record already. While these are spoken, it is one turn with them, as in the
/// transcript of the call.
#[test]
fn the_last_words_of_a_stream_that_come_late_stand_once_and_cut_no_other_line() {
    const LATE: &str = "We pay fifteen today.";
    const SECOND: &str = "The second price is fixed.";
    const BOTH: &str = "We pay fifteen today. The second price is fixed.";
    const THIRD: &str = "That is all.";
    // What each stream sends and when (0: the old one), and what stands in the end.
    type Row<'a> = (&'a str, Vec<(u64, usize, String)>, Vec<(&'a str, u64, bool)>);
    let second = || vec![(3_600, 1, says("The second", 1_000, false)), (4_600, 1, says("price is fixed.", 1_500, true))];
    let third = || (8_000, 1, says(THIRD, 5_000, true));
    let with = |mut all: Vec<(u64, usize, String)>, more: Vec<(u64, usize, String)>| {
        all.extend(more);
        all.sort_by_key(|(ms, _, _)| *ms);
        all
    };
    let rows: [Row; 8] = [
        ("while the next line is spoken", with(second(), vec![(1_900, 0, guess("We pay fifty")), (4_000, 0, says(LATE, 1_100, true)), third()]), vec![(BOTH, 1_100, false), (THIRD, 7_000, false)]),
        ("between two lines", with(second(), vec![(1_900, 0, guess("We pay fifty")), (6_000, 0, says(LATE, 1_100, true)), third()]), vec![(LATE, 1_100, true), (SECOND, 3_000, true), (THIRD, 7_000, false)]),
        ("before the next words after a line that went alone", vec![(1_900, 0, guess("We pay fifty")), (2_900, 1, says(SECOND, 100, true)), (4_600, 0, says(LATE, 1_100, true)), third()], vec![(LATE, 1_100, true), (SECOND, 2_100, true), (THIRD, 7_000, false)]),
        ("with a guess that has all its words", with(second(), vec![(1_900, 0, guess(LATE)), (4_000, 0, says(LATE, 1_100, true)), third()]), vec![(BOTH, 1_100, false), (THIRD, 7_000, false)]),
        ("with nothing written before", with(second(), vec![(4_000, 0, says(LATE, 1_100, true)), third()]), vec![(BOTH, 1_100, false), (THIRD, 7_000, false)]),
        ("two sentences", with(second(), vec![(1_900, 0, guess("We pay fifty")), (4_000, 0, says("We pay fifteen.", 1_100, true)), (4_050, 0, says("Today.", 1_850, true)), third()]), vec![("We pay fifteen.", 1_100, false), ("Today. The second price is fixed.", 1_850, false), (THIRD, 7_000, false)]),
        ("never", with(second(), vec![(1_900, 0, guess("We pay fifty")), third()]), vec![("We pay fifty", 1_100, true), (SECOND, 3_000, true), (THIRD, 7_000, false)]),
        ("as nothing", with(second(), vec![(1_900, 0, guess("We")), (4_000, 0, json!({"tokens": [{"text": "<end>", "is_final": true}]}).to_string()), third()]), vec![(SECOND, 3_000, false), (THIRD, 7_000, false)]),
    ];
    let mut wrong = Vec::new();
    for (name, sent, expected) in rows {
        let lines = as_said(&mut Call::new(), |call| {
            let streams = [call.socket(Channel::System, 0, 0), call.socket(Channel::System, 1, 2_000)];
            let mut told = Vec::new();
            let mut has_moved = false;
            for (ms, from, message) in sent.iter().map(|(ms, from, message)| (*ms, *from, message)).chain([(60_000, 1, &says("Goodbye.", 57_000, true))]) {
                if ms > 2_000 && !has_moved {
                    call.moved(&streams[0], &streams[1], 2_000);
                    told.push((2_000, call.told()));
                    has_moved = true;
                }
                for due in (2_000..ms).step_by(100) {
                    call.tick(due);
                    told.push((due, call.told()));
                }
                call.hear(&streams[from], ms, message);
                told.push((ms, call.told()));
            }
            told
        });
        let expected: Vec<(String, u64, bool)> = expected.into_iter().chain([("Goodbye.", 59_000, false)]).map(|(text, start, cut)| (text.to_string(), start, cut)).collect();
        if lines != expected {
            wrong.push(format!("{name}: {lines:?}"));
        }
    }
    assert!(wrong.is_empty(), "{wrong:#?}");
}

/// Both sides count their streams and their lines alike: what comes late on the one side never touches the other person's line.
#[test]
fn late_words_and_translations_go_to_the_line_of_their_own_side() {
    for (late, other) in [(Channel::System, Channel::Mic), (Channel::Mic, Channel::System)] {
        let mut call = Call::new();
        let side = |channel: Channel| if channel == Channel::Mic { Side::Me } else { Side::Them };
        let olds = [late, other].map(|channel| call.socket(channel, 0, 0));
        let news = [late, other].map(|channel| call.socket(channel, 1, 2_000));
        call.hear(&olds[0], 1_800, &guess("We pay"));
        call.hear(&olds[1], 1_900, &guess("I ask"));
        for (old, new) in olds.iter().zip(&news) {
            call.moved(old, new, 2_000);
        }
        call.tick(3_600);
        // Both are overtaken, and only the one side's last words come.
        call.hear(&news[0], 3_700, &says("The second price is fixed.", 1_000, true));
        call.hear(&news[1], 3_800, &says("The third one is not.", 1_000, true));
        call.hear(&olds[0], 5_000, &says("We pay fifteen today.", 1_100, true));
        call.tick(60_000);
        let told = call.told();
        let numbers = |of: Channel| so_far(&told).iter().filter(|words| words.side == side(of)).map(|words| words.ear_line).collect::<Vec<_>>();
        let gone: Vec<(Side, u64)> = told.iter().filter_map(|input| if let Input::Gone(gone) = input { Some((gone.side, gone.ear_line)) } else { None }).collect();
        assert_eq!(gone, [(side(late), numbers(late)[0])], "{late:?}: the other person's words stay");
        let ends: Vec<(Side, String)> = Record::of(&told).ends.iter().filter(|end| end.start_ms == 1_100).map(|end| (end.side, end.text.clone())).collect();
        assert_eq!(ends, [(side(late), "We pay fifteen today.".to_string())]);

        // The same with a translation: the other person's line ended last.
        let mut call = Call::new();
        let [first, second] = [late, other].map(|channel| call.socket(channel, 0, 0));
        let ours = |text: &str, is_last: bool| json!({"tokens": [{"text": text, "is_final": true, "translation_status": "translation"}], "finished": is_last}).to_string();
        let original = |words: &str| {
            let tokens = words.split(' ').zip(0..).map(|(word, n)| json!({"text": format!(" {word}"), "start_ms": 1_100 + n * 250, "end_ms": 1_300 + n * 250, "is_final": true, "translation_status": "original"}));
            json!({"tokens": tokens.chain([json!({"text": "<end>", "is_final": true})]).collect::<Vec<_>>()}).to_string()
        };
        call.hear(&first, 2_000, &original("Wir zahlen heute."));
        call.hear(&second, 2_100, &original("Ich frage nach."));
        call.hear(&first, 2_300, &ours(" We pay today.", true));
        call.tick(60_000);
        let record = Record::of(&call.told());
        let translated: Vec<(Side, &str)> = record.ends.iter().filter_map(|end| Some((end.side, record.translations.get(&end.ear_line)?.as_str()))).collect();
        assert_eq!(translated, [(side(late), "We pay today.")], "{late:?}: never under the other person's words");
    }
}

/// A long turn is cut into lines while it is said, and the sound moves in the middle of it. Its last words come late.
#[test]
fn a_long_turn_whose_last_words_come_late_keeps_every_word_once() {
    let said = long_speech(&ENGLISH, 60_000, 9, true, as_long);
    for ms in [21_000, 33_300] {
        for late in [3_000, 4_500, 9_000] {
            let lines = as_said(&mut Call::new(), |call| {
                let (old, new) = (call.socket(Channel::System, 0, 0), call.socket(Channel::System, 1, ms));
                let (mut first, second) = cut_stream(&said.replies, ms);
                first.last_mut().unwrap().0 = ms + late;
                let mut all: Vec<_> = first.into_iter().map(|(at, reply)| (at, &old, reply)).chain(second.into_iter().map(|(at, reply)| (at, &new, reply))).collect();
                all.sort_by_key(|(at, _, _)| *at);
                let (mut told, mut has_moved, mut clock) = (Vec::new(), false, 0);
                for (at, stream, reply) in all {
                    if at > ms && !has_moved {
                        call.moved(&old, &new, ms);
                        has_moved = true;
                    }
                    while clock < at {
                        call.tick(clock);
                        told.push((clock, call.told()));
                        clock += 100;
                    }
                    call.hear(stream, at, &reply);
                    told.push((at, call.told()));
                }
                told
            });
            let words: Vec<&str> = lines.iter().flat_map(|(text, _, _)| text.split(' ')).collect();
            assert_eq!(words, said.words.iter().map(|w| w.text.as_str()).collect::<Vec<_>>(), "moved at {ms}, {late} ms late");
        }
    }
}

#[test]
fn the_record_of_the_call_has_every_line_with_its_own_translation() {
    for stream in [TRANSLATED, TRANSLATED_LATE] {
        let mut call = Call::new();
        let socket = call.socket(Channel::System, 0, 0);
        let mut record = RecordOfCall::new();
        for (ms, reply) in replies(stream) {
            call.hear(&socket, ms, &reply);
            for input in call.told() {
                record.take(ms, input);
            }
        }
        record.until(3_600_000);
        let lines: Vec<_> = record.lines.iter().map(|line| (line["heard"]["text"].as_str().unwrap(), line["translation"]["text"].as_str().unwrap_or(""))).collect();
        assert_eq!(lines, said_with_english());
        let counts = record.keeper.counts();
        assert_eq!((counts.unreadable, counts.late, counts.not_stable), (0, 0, 0));
    }
}
