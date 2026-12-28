//! From an engine's words to the record of the call (`stt::heard`): invented calls, played as the engines stream them,
//! through the parser, the hand-over's seam and the echo filter, into the shapes `madad_record` takes. The streams are in
//! `fixtures/heard`: one reply in each row with the moment it came, and beside each stream the messages the caption
//! windows got for it before any of this was there.

mod speech;

use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

use desktop_lib::audio::types::Channel;
use desktop_lib::stt::captions::{CaptionBuffer, CaptionEvent, FinalTurn, Heard};
use desktop_lib::stt::echo::PartialShow;
use desktop_lib::error::AppError;
use desktop_lib::net::api::EarSide;
use desktop_lib::net::models::Grant;
use desktop_lib::stt::heard::{Became, Ear, Ears, Languages, Recording, Told, ask_again_after, in_urdu_letters, is_the_other_side, wanted};
use desktop_lib::stt::protocol::{HeardWord, SonioxLines, SttEvent, TRANSLATION_WAIT, TurnWords, parse_assemblyai, parse_elevenlabs};
use desktop_lib::stt::seam::{Said, Seams, Treat, Words};
use desktop_lib::stt::stream::Protocol;
use desktop_lib::stt::{caption_event, shown_events};
use desktop_lib::ui_flags::UiFlags;
use madad_record::input::{End, GoneReason, Relay, Words as LineSoFar};
use madad_record::record::Side;
use madad_record::{Input, Job, Keeper, Now, Out, Settings};
use serde_json::{Value, json};
use speech::{ARABIC, Dice, ENGLISH, URDU, names, speech, text};
use tokio::sync::mpsc::UnboundedReceiver;

const TRANSLATED: &str = include_str!("fixtures/heard/soniox_translated.jsonl");
const TRANSLATED_LATE: &str = include_str!("fixtures/heard/soniox_translated_late.jsonl");
const WORDS_ONLY: &str = include_str!("fixtures/heard/soniox_words_only.jsonl");

/// Each stream and what the caption windows got for it before (60 s into a recording, the other side).
const STREAMS: [(&str, &str); 3] = [
    (TRANSLATED, include_str!("fixtures/heard/soniox_translated.captions.jsonl")),
    (TRANSLATED_LATE, include_str!("fixtures/heard/soniox_translated_late.captions.jsonl")),
    (WORDS_ONLY, include_str!("fixtures/heard/soniox_words_only.captions.jsonl")),
];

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

/// A recording's caption path as the app wires it (`spawn_run`, `on_caption`, `keep_cut_half`), without its windows.
struct Call {
    t0: Instant,
    ears: Arc<Ears>,
    told: UnboundedReceiver<Told>,
    recording: Option<Recording>,
    seams: Arc<Seams>,
    kept: Arc<Mutex<Kept>>,
}

/// What the caption path keeps, and what the windows are sent.
#[derive(Default)]
struct Kept {
    captions: CaptionBuffer,
    windows: Vec<CaptionEvent>,
    /// Each channel's level over any line (the microphone, system audio).
    levels: [Option<f32>; 2],
}

impl Kept {
    fn push(&mut self, channel: Channel, words: &Words) -> Heard {
        let turn = FinalTurn { wall_ms: words.end_ms, channel, text: words.text.clone(), start_ms: words.start_ms, end_ms: words.end_ms };
        let levels = self.levels;
        self.captions.push_heard("rec", turn, move |_| levels)
    }

    fn caption(&mut self, channel: Channel, caption: CaptionEvent, kept: Option<Said>) -> Became {
        let (mut heard, mut partial) = (Heard::Kept, None);
        match &caption {
            CaptionEvent::Partial { text, .. } => partial = Some(self.captions.gate.partial(channel, text)),
            CaptionEvent::Final { text, .. } => {
                if let Some(Said::Final(words)) = &kept {
                    heard = self.push(channel, words);
                }
                partial = Some(match &heard {
                    Heard::Echo { .. } => self.captions.gate.echo(channel, text),
                    _ => {
                        self.captions.gate.kept(channel);
                        PartialShow::Nothing
                    }
                });
            }
            _ => {}
        }
        self.windows.extend(shown_events(caption, &heard, partial.as_ref()));
        Became { heard, partial }
    }
}

/// One socket of a call: its parser and the ears on it.
struct Socket {
    channel: Channel,
    run: u64,
    base_ms: u64,
    moved_on: bool,
    lines: SonioxLines,
    ear: Option<Ear>,
}

impl Call {
    fn new(record: bool) -> Self {
        let ears = Arc::new(Ears::default());
        let told = ears.listen();
        let recording = record.then(|| ears.start("rec", false));
        let (seams, kept) = (Arc::new(Seams::default()), Arc::new(Mutex::new(Kept::default())));
        let (keeping, heard) = (kept.clone(), recording.clone());
        seams.keep_with(Arc::new(move |channel, words: Words| {
            let became = keeping.lock().unwrap().push(channel, &words);
            if let Some(heard) = &heard {
                heard.kept(channel, &words, &became);
            }
        }));
        Self { t0: Instant::now(), ears, told, recording, seams, kept }
    }

    fn socket(&self, channel: Channel, run: u64, base_ms: u64) -> Socket {
        let ear = self.recording.as_ref().map(|recording| recording.ear(channel, run));
        Socket { channel, run, base_ms, moved_on: false, lines: SonioxLines::new(self.recording.is_some()), ear }
    }

    fn at(&self, ms: u64) -> Instant {
        self.t0 + Duration::from_millis(ms)
    }

    /// `socket`'s reply comes `ms` into the test.
    fn hear(&self, socket: &mut Socket, ms: u64, reply: &str) {
        let now = self.at(ms);
        self.ears.tick(now);
        for event in socket.lines.take_at(reply, now) {
            self.event(socket, ms, event);
        }
    }

    fn event(&self, socket: &Socket, ms: u64, event: SttEvent) {
        let now = self.at(ms);
        if matches!(event, SttEvent::Line(_) | SttEvent::Translated { .. }) {
            socket.ear.as_ref().expect("no words without a record").words(event, socket.base_ms, socket.moved_on, now);
            return;
        }
        if matches!(event, SttEvent::Partial { .. }) && socket.moved_on {
            return;
        }
        let caption = caption_event(socket.channel, (socket.base_ms, now), &event);
        let part = socket.ear.as_ref().and_then(|ear| ear.part(caption.as_ref(), socket.base_ms + ms));
        let said = caption.as_ref().and_then(Said::of).map(|said| said.with(part.as_ref()));
        self.seams.hear(socket.channel, socket.run, said, now, |treat| {
            let Some(caption) = caption else { return };
            let kept = treat.kept(&caption);
            let became = self.kept.lock().unwrap().caption(socket.channel, caption, kept);
            if let (Some(ear), Some(part)) = (&socket.ear, part) {
                ear.became(part, &treat, &became, socket.moved_on, now);
            }
        });
    }

    fn play(&self, socket: &mut Socket, stream: &str) {
        for (ms, reply) in replies(stream) {
            self.hear(socket, ms, &reply);
        }
        self.ears.tick(self.at(3_600_000));
    }

    fn told(&mut self) -> Vec<Input> {
        std::iter::from_fn(|| self.told.try_recv().ok()).map(|told| told.input).collect()
    }

    /// What the caption windows were sent, one message in each row.
    fn windows(&self) -> String {
        self.kept.lock().unwrap().windows.iter().map(|event| serde_json::to_string(event).unwrap() + "\n").collect()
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

// ---- the caption windows of today -------------------------------------------------------------------------------

#[test]
fn the_caption_windows_get_the_same_bytes_with_the_record_on_and_off() {
    for (stream, before) in STREAMS {
        for record in [false, true] {
            let mut call = Call::new(record);
            let mut socket = call.socket(Channel::System, 0, 60_000);
            call.play(&mut socket, stream);
            assert_eq!(call.windows(), before, "record on: {record}");
            assert_eq!(call.told().is_empty(), !record, "with it off nothing is told");
        }
    }
}

#[test]
fn the_words_are_wanted_only_with_one_of_the_two_flags_on() {
    let flags = |on: &[&str]| UiFlags { flags: on.iter().map(|name| (name.to_string(), true)).collect(), ..UiFlags::default() };
    assert!(!wanted(&flags(&[])) && !wanted(&flags(&["gt_doubt", "md_check", "live_assist"])));
    assert!(wanted(&flags(&["gt_captions"])) && wanted(&flags(&["md_window"])));
}

#[test]
fn a_recording_that_is_forgotten_says_nothing_more_and_the_next_one_is_heard() {
    let mut call = Call::new(true);
    let mut socket = call.socket(Channel::System, 0, 0);
    let all = replies(TRANSLATED);
    // In the middle of a line, with a translation on its way.
    let (before, after) = all.split_at(all.len() / 2);
    for (ms, reply) in before {
        call.hear(&mut socket, *ms, reply);
    }
    assert!(!call.told().is_empty());
    call.ears.forget("rec");
    for (ms, reply) in after {
        call.hear(&mut socket, *ms, reply);
    }
    call.ears.tick(call.at(3_600_000));
    assert!(call.told().is_empty(), "not a word, and no translation that was late");

    call.recording = Some(call.ears.start("next", false));
    call.seams = Arc::new(Seams::default());
    let mut socket = call.socket(Channel::System, 0, 0);
    call.play(&mut socket, TRANSLATED);
    assert_eq!(Record::of(&call.told()).ends.len(), 4);
}

// ---- words, times, confidence, language ---------------------------------------------------------------------------

#[test]
fn every_word_of_a_line_keeps_its_time_and_confidence_and_the_line_its_language() {
    let mut call = Call::new(true);
    let mut socket = call.socket(Channel::System, 0, 60_000);
    call.play(&mut socket, TRANSLATED);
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
    let mut call = Call::new(true);
    let mut socket = call.socket(Channel::Mic, 0, 1_000);
    call.hear(&mut socket, 500, r#"{"tokens": [{"text": "All", "is_final": true}, {"text": " good.", "is_final": true}, {"text": "<end>", "is_final": true}]}"#);
    // A caption whose engine's words are not read at all: its text is there, and nothing is known about the words.
    call.event(&socket, 900, SttEvent::Partial { text: "See you".into() });
    call.event(&socket, 1_400, SttEvent::Final { text: "See you then.".into(), start_ms: Some(800), end_ms: Some(1_300) });
    let told = call.told();
    let record = Record::of(&told);
    for (end, text) in record.ends.iter().zip(["All good.", "See you then."]) {
        assert_eq!((end.text.as_str(), end.side), (text, Side::Me));
        assert!(end.words.iter().all(|w| (w.start_ms, w.end_ms, w.conf) == (None, None, None)) && end.conf.is_none() && end.lang.is_none());
    }
    assert_eq!((record.ends[1].start_ms, record.ends[1].end_ms), (1_800, 2_300), "the line itself has its times");
    let sent = serde_json::to_value(&record.ends[0].words[0]).unwrap();
    assert_eq!(sent, json!({"text": "All"}), "not known is left out, never a 0");
    let words = so_far(&told);
    assert_eq!((words[0].fixed.len(), words[0].moving.join(" ")), (0, "See you".to_string()));
}

#[test]
fn a_line_is_told_from_its_first_word_its_settled_words_apart_and_its_number_never_twice() {
    let mut call = Call::new(true);
    let mut socket = call.socket(Channel::System, 0, 0);
    call.play(&mut socket, TRANSLATED);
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
        // Room for the second row from the first word on, also for a line that needs no translation.
        assert!(line.iter().all(|words| words.translation.is_some()));
    }
    // A stream that translates nothing says so by leaving it out.
    let mut call = Call::new(true);
    let mut socket = call.socket(Channel::System, 0, 0);
    call.play(&mut socket, WORDS_ONLY);
    let told = call.told();
    assert!(so_far(&told).iter().all(|words| words.translation.is_none()));
    assert_eq!(Record::of(&told).lines(), SAID.map(|text| (text, "")));
}

// ---- the translation stays with its line ----------------------------------------------------------------------------

#[test]
fn a_translation_comes_with_its_line_and_is_seen_growing_before_it() {
    let mut call = Call::new(true);
    let mut socket = call.socket(Channel::System, 0, 0);
    call.play(&mut socket, TRANSLATED);
    let told = call.told();
    assert_eq!(Record::of(&told).lines(), said_with_english());
    assert!(!told.iter().any(|input| matches!(input, Input::OwnTranslation(_))), "all of it was there at the end of its line");
    let first: Vec<_> = so_far(&told).into_iter().filter(|words| words.ear_line == 1).filter_map(|words| words.translation.as_ref()).collect();
    let text = |live: &madad_record::input::Live| live.fixed.iter().chain(&live.moving).cloned().collect::<Vec<_>>().join(" ");
    assert!(first.iter().any(|live| text(live) == "We can pay") && first.iter().all(|live| IN_ENGLISH[0].starts_with(&text(live))));
}

#[test]
fn a_translation_that_is_a_second_late_goes_to_its_own_line_never_to_the_next_one() {
    let mut call = Call::new(true);
    let mut socket = call.socket(Channel::System, 0, 0);
    for (ms, reply) in replies(TRANSLATED_LATE) {
        call.hear(&mut socket, ms, &reply);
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
    let mut call = Call::new(true);
    let mut socket = call.socket(Channel::System, 0, 0);
    let word = |text: &str, status: &str| format!(r#"{{"text": "{text}", "start_ms": 0, "end_ms": 900, "is_final": true, "translation_status": "{status}"}}"#);
    let reply = |tokens: &[String]| format!(r#"{{"tokens": [{}]}}"#, tokens.join(","));
    let end = r#"{"text": "<end>", "is_final": true}"#.to_string();
    call.hear(&mut socket, 1_000, &reply(&[word("تمام.", "original"), word(" نتكلم غداً.", "original"), end]));
    call.hear(&mut socket, 1_600, &reply(&[word("Fine.", "translation")]));
    let own = |told: &[Input]| told.iter().filter_map(|i| if let Input::OwnTranslation(own) = i { Some(own.text.clone()) } else { None }).collect::<Vec<_>>();
    let told = call.told();
    assert_eq!(told.iter().filter(|input| matches!(input, Input::End(_))).count(), 1);
    assert!(own(&told).is_empty(), "one sentence of two: the rest may still come");
    assert_eq!(call.ears.tick(call.at(2_499)), Some(call.at(1_000) + TRANSLATION_WAIT));
    assert!(own(&call.told()).is_empty());
    assert_eq!(call.ears.tick(call.at(2_500)), Some(call.at(61_000)), "then nothing until the line is forgotten");
    assert_eq!(own(&call.told()), ["Fine."]);
    call.hear(&mut socket, 2_700, &reply(&[word(" We'll talk tomorrow.", "translation")]));
    assert_eq!(own(&call.told()), ["Fine. We'll talk tomorrow."], "all of it, not only the new words");
}

// ---- a hand-over, an echo, a break ------------------------------------------------------------------------------------

/// The replies of a stream, each with the moment it came (ms).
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

#[tokio::test]
async fn a_line_that_a_hand_over_cuts_stays_one_line_with_all_its_words_and_one_translation() {
    // The first line is cut in its middle, between two words, inside one and before its full stop; the third while nobody
    // speaks. A word that is cut in two stays in two pieces, as in today's transcript: only the letters are compared.
    let letters = |text: &str| text.split_whitespace().collect::<String>();
    for ms in [1_800, 2_600, 3_200, 9_000, 10_300] {
        let mut call = Call::new(true);
        let (mut old, mut new) = (call.socket(Channel::System, 0, 0), call.socket(Channel::System, 1, ms));
        let (first, second) = cut_at(ms);
        for (at, reply) in &first[..first.len() - 1] {
            call.hear(&mut old, *at, reply);
        }
        old.moved_on = true;
        call.seams.moved(Channel::System, 0, 1, call.at(ms));
        let (at, last) = first.last().unwrap();
        call.hear(&mut old, *at, last);
        call.seams.ended(Channel::System, 0);
        for (at, reply) in &second {
            call.hear(&mut new, *at, reply);
        }
        call.ears.tick(call.at(3_600_000));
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

#[tokio::test]
async fn a_half_whose_translation_comes_while_it_waits_for_its_rest_keeps_it() {
    let mut call = Call::new(true);
    let (mut old, mut new) = (call.socket(Channel::System, 0, 0), call.socket(Channel::System, 1, 1_000));
    let said = |text: &str, start: u64| json!({"text": text, "start_ms": start, "end_ms": start + 300, "is_final": true, "translation_status": "original"});
    let english = |text: &str| json!({"text": text, "is_final": true, "translation_status": "translation"});
    let end = json!({"text": "<end>", "is_final": true});
    let reply = |tokens: &[Value]| json!({"tokens": tokens}).to_string();
    call.hear(&mut old, 700, &reply(&[said("نقدر", 0), said(" ندفع", 300)]));
    old.moved_on = true;
    call.seams.moved(Channel::System, 0, 1, call.at(1_000));
    call.hear(&mut old, 1_050, &reply(std::slice::from_ref(&end)));
    call.hear(&mut old, 1_200, &reply(&[english("We can pay")]));
    call.hear(&mut new, 1_500, &reply(&[said("بكرة.", 200)]));
    let told = call.told();
    let shown: Vec<_> = so_far(&told).last().unwrap().translation.iter().flat_map(|live| live.fixed.iter().chain(&live.moving)).cloned().collect();
    assert_eq!(shown.join(" "), "We can pay", "seen while the line goes on");
    call.hear(&mut new, 1_700, &reply(&[english("tomorrow."), end]));
    call.ears.tick(call.at(3_600_000));
    let mut told = told;
    told.extend(call.told());
    assert_eq!(Record::of(&told).lines(), [("نقدر ندفع بكرة.", "We can pay tomorrow.")]);
}

#[test]
fn an_echo_is_taken_back_with_its_translation() {
    // The microphone hears the other side again, half a second later and quieter.
    let mut call = Call::new(true);
    call.kept.lock().unwrap().levels = [Some(0.02), Some(0.09)];
    let (mut theirs, mut mine) = (call.socket(Channel::System, 0, 0), call.socket(Channel::Mic, 0, 300));
    for ((at, reply), (_, again)) in replies(TRANSLATED).into_iter().zip(replies(TRANSLATED)) {
        // The echo's stream is first now and then: its line is there before the one it echoes.
        call.hear(&mut mine, at, &again);
        call.hear(&mut theirs, at, &reply);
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
    let mut call = Call::new(true);
    call.kept.lock().unwrap().levels = [Some(0.02), Some(0.09)];
    let (theirs, mine) = (call.socket(Channel::System, 0, 0), call.socket(Channel::Mic, 0, 0));
    let said = |start: u64| SttEvent::Final { text: "We start on Monday morning with the first page.".into(), start_ms: Some(start), end_ms: Some(start + 2_500) };
    call.event(&theirs, 3_000, said(100));
    call.event(&mine, 3_100, SttEvent::Partial { text: "We start on Monday".into() });
    call.event(&mine, 3_400, said(200));
    let told = call.told();
    let [Input::End(theirs), Input::Words(mine), Input::Gone(gone)] = told.as_slice() else { panic!("{} messages", told.len()) };
    assert_eq!((theirs.side, mine.side, gone.ear_line, gone.reason), (Side::Them, Side::Me, mine.ear_line, GoneReason::Echo));
}

#[test]
fn a_late_translation_of_an_echo_goes_nowhere() {
    let mut call = Call::new(true);
    call.kept.lock().unwrap().levels = [Some(0.02), Some(0.09)];
    let (mut theirs, mut mine) = (call.socket(Channel::System, 0, 0), call.socket(Channel::Mic, 0, 300));
    for (at, reply) in replies(TRANSLATED_LATE) {
        call.hear(&mut mine, at, &reply);
        call.hear(&mut theirs, at, &reply);
    }
    let told = call.told();
    let record = Record::of(&told);
    let own = told.iter().filter(|input| matches!(input, Input::OwnTranslation(_))).count();
    assert_eq!((own, record.ended_gone), (3, 3), "only the other side's three");
    assert_eq!(record.translations.len(), 3);
}

#[test]
fn a_line_the_engine_closes_without_a_word_is_gone_and_a_lost_stream_says_so() {
    let mut call = Call::new(true);
    let mut socket = call.socket(Channel::Mic, 0, 0);
    call.hear(&mut socket, 300, r#"{"tokens": [{"text": "Uh", "is_final": false}]}"#);
    call.hear(&mut socket, 900, r#"{"tokens": [{"text": "<end>", "is_final": true}]}"#);
    let told = call.told();
    let [Input::Words(words), Input::Gone(gone)] = told.as_slice() else { panic!("{} messages", told.len()) };
    assert_eq!((words.ear_line, gone.reason), (gone.ear_line, GoneReason::Empty));
    // The stream ends in the middle of a line: the keeper ends it when no words follow.
    call.hear(&mut socket, 1_500, r#"{"tokens": [{"text": "But", "is_final": false}]}"#);
    socket.ear.as_ref().unwrap().ended(false);
    assert!(matches!(call.told().as_slice(), [Input::Words(_), Input::Break(broken)] if broken.side == Side::Me));
    // A run that has nothing open ends quietly; a lost one always says so.
    let quiet = call.recording.as_ref().unwrap().ear(Channel::System, 0);
    quiet.ended(false);
    assert!(call.told().is_empty());
    quiet.ended(true);
    assert!(matches!(call.told().as_slice(), [Input::Break(broken)] if broken.side == Side::Them));
}

#[test]
fn one_microphone_that_hears_everybody_speaks_for_both_and_a_new_start_never_uses_a_number_again() {
    let ears = Arc::new(Ears::default());
    let mut told = ears.listen();
    let now = Instant::now();
    let mut numbers = Vec::new();
    for _ in 0..2 {
        let recording = ears.start("note", true);
        let ear = recording.ear(Channel::Mic, 0);
        let caption = CaptionEvent::Final { speaker: "Me".into(), channel: 1, text: "Hello there everybody.".into(), start_ms: 10, end_ms: 900 };
        let part = ear.part(Some(&caption), 900).unwrap();
        ear.became(part, &desktop_lib::stt::seam::Treat::Whole, &Became::default(), false, now);
        let Told { recording, input: Input::End(end) } = told.try_recv().unwrap() else { panic!("an end") };
        assert_eq!((&*recording, end.side), ("note", Side::Both));
        numbers.push(end.ear_line);
    }
    assert!(numbers[0] < numbers[1], "{numbers:?}");
}

// ---- AssemblyAI and ElevenLabs -----------------------------------------------------------------------------------------

/// A stream of AssemblyAI or ElevenLabs through its parser, its words before each caption as `stream` tells them.
fn play_turns(call: &Call, socket: &Socket, stream: &str, parse: fn(&str) -> Option<SttEvent>) {
    let mut words = TurnWords::new(call.recording.is_some());
    for (ms, reply) in replies(stream) {
        call.ears.tick(call.at(ms));
        let Some(caption) = parse(&reply) else { continue };
        if let Some(line) = words.of(&reply, &caption) {
            call.event(socket, ms, line);
        }
        call.event(socket, ms, caption);
    }
}

#[test]
fn every_word_assemblyai_sends_keeps_its_time_and_confidence_also_when_the_text_is_written_anew() {
    let stream = include_str!("fixtures/heard/assemblyai_words.jsonl");
    let (mut call, off) = (Call::new(true), Call::new(false));
    play_turns(&call, &call.socket(Channel::System, 0, 10_000), stream, parse_assemblyai);
    play_turns(&off, &off.socket(Channel::System, 0, 10_000), stream, parse_assemblyai);
    assert_eq!(call.windows(), off.windows(), "the caption windows get the same");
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

#[test]
fn every_word_elevenlabs_sends_keeps_its_time_and_what_it_does_not_send_stays_out() {
    let stream = include_str!("fixtures/heard/elevenlabs_words.jsonl");
    let (mut call, off) = (Call::new(true), Call::new(false));
    play_turns(&call, &call.socket(Channel::Mic, 0, 0), stream, parse_elevenlabs);
    play_turns(&off, &off.socket(Channel::Mic, 0, 0), stream, parse_elevenlabs);
    assert_eq!(call.windows(), off.windows());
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
    let mut plain = Call::new(true);
    let bare = r#"{"at_ms": 900, "reply": {"message_type": "committed_transcript", "text": "All good."}}"#;
    play_turns(&plain, &plain.socket(Channel::Mic, 0, 0), bare, parse_elevenlabs);
    let record = Record::of(&plain.told());
    assert!(record.ends[0].words.len() == 2 && record.ends[0].words.iter().all(|w| (w.start_ms, w.end_ms, w.conf) == (None, None, None)));
}

#[test]
fn a_name_that_says_nothing_about_the_speaker_is_left_out() {
    let speaker = |label: &str| {
        let mut call = Call::new(true);
        let message = json!({"type": "Turn", "turn_order": 0, "turn_is_formatted": true, "end_of_turn": true, "transcript": "Good.", "speaker_label": label,
            "words": [{"text": "Good.", "start": 100, "end": 400, "confidence": 0.9, "word_is_final": true}]});
        let stream = json!({"at_ms": 500, "reply": message}).to_string();
        play_turns(&call, &call.socket(Channel::System, 0, 0), &stream, parse_assemblyai);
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
fn long_speech(sentences: &[&str], ms: u64, seed: u64, marks: bool) -> Speech {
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
        let letters: usize = said.iter().map(|word| word.text.chars().count()).sum();
        let count = letters.div_ceil(5).max(2);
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
    for (name, sentences) in [("English", &ENGLISH[..]), ("Arabic", &ARABIC[..]), ("Urdu", &URDU[..])] {
        // The hard case for five minutes: nothing says where a sentence ends.
        for (marks, ms) in [(true, 120_000), (false, 300_000)] {
            let said = long_speech(sentences, ms, 3, marks);
            let mut call = Call::new(true);
            call.ears.names(names());
            let mut socket = call.socket(Channel::System, 0, 0);
            for (ms, reply) in &said.replies {
                call.hear(&mut socket, *ms, reply);
            }
            call.ears.tick(call.at(3_600_000));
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
    let said = (1..).map(|seed| long_speech(&ENGLISH, 30_000, seed, true)).find(once).unwrap();
    let mut call = Call::new(true);
    call.kept.lock().unwrap().levels = [Some(0.02), Some(0.09)];
    let (mut theirs, mut mine) = (call.socket(Channel::System, 0, 0), call.socket(Channel::Mic, 0, 300));
    for (ms, reply) in &said.replies {
        call.hear(&mut mine, *ms, reply);
        call.hear(&mut theirs, *ms, reply);
    }
    call.ears.tick(call.at(3_600_000));
    let told = call.told();
    let record = Record::of(&told);
    assert!(record.ends.iter().all(|end| end.side == Side::Them), "nothing of the echo is left");
    assert!(record.ends.len() >= 2 && record.ended_gone >= 2, "both were cut");
    check_long("the other side", &record, &said);
}

#[tokio::test]
async fn a_hand_over_in_the_middle_of_a_long_line_loses_nothing() {
    let said = long_speech(&ENGLISH, 60_000, 9, true);
    for ms in [9_000, 21_000, 33_300] {
        let mut call = Call::new(true);
        let (mut old, mut new) = (call.socket(Channel::System, 0, 0), call.socket(Channel::System, 1, ms));
        let (first, second) = cut_stream(&said.replies, ms);
        let (last, before) = first.split_last().unwrap();
        for (at, reply) in before {
            call.hear(&mut old, *at, reply);
        }
        old.moved_on = true;
        call.seams.moved(Channel::System, 0, 1, call.at(ms));
        call.hear(&mut old, last.0, &last.1);
        call.seams.ended(Channel::System, 0);
        for (at, reply) in &second {
            call.hear(&mut new, *at, reply);
        }
        call.ears.tick(call.at(3_600_000));
        let record = Record::of(&call.told());
        let words: Vec<&str> = record.ends.iter().flat_map(|end| end.text.split(' ')).collect();
        assert_eq!(words, said.words.iter().map(|w| w.text.as_str()).collect::<Vec<_>>(), "at {ms}");
        assert!(record.ends.iter().all(|end| end.end_ms - end.start_ms <= 18_000));
        let ours: Vec<&str> = record.ends.iter().flat_map(|end| record.translations.get(&end.ear_line).map_or("", String::as_str).split_whitespace()).collect();
        assert_eq!(ours, said.ours.iter().map(|(word, _)| word.as_str()).collect::<Vec<_>>(), "at {ms}");
    }
}

#[tokio::test]
async fn a_second_hand_over_in_one_long_line_says_no_word_twice() {
    // The half of the first run waits, the second run speaks on past a cut, and then its audio moves on as well.
    let mut call = Call::new(true);
    let mut runs: Vec<Socket> = (0..3).map(|run| call.socket(Channel::System, run, run * 6_000)).collect();
    let word = |at: u64, base: u64, is_final: bool| json!({"text": format!(" word{at:02}"), "start_ms": at * 600 - base, "end_ms": at * 600 + 560 - base, "is_final": is_final, "translation_status": "original"});
    // Each word comes with its translation.
    let reply = |tokens: &[Value]| {
        let ours = tokens.iter().filter(|token| token["text"] != "<end>").map(|token| json!({"text": token["text"].as_str().unwrap().replace("word", "ours"), "is_final": true, "translation_status": "translation"}));
        json!({"tokens": tokens.iter().cloned().chain(ours).collect::<Vec<_>>()}).to_string()
    };
    let end = json!({"text": "<end>", "is_final": true});
    for at in 0..10 {
        call.hear(&mut runs[0], at * 600 + 600, &reply(&[word(at, 0, true)]));
    }
    runs[0].moved_on = true;
    call.seams.moved(Channel::System, 0, 1, call.at(6_000));
    call.hear(&mut runs[0], 6_050, &reply(std::slice::from_ref(&end)));
    for at in 10..36 {
        call.hear(&mut runs[1], at * 600 + 600, &reply(&[word(at, 6_000, true)]));
    }
    runs[2].base_ms = 21_600;
    runs[1].moved_on = true;
    call.seams.moved(Channel::System, 1, 2, call.at(21_600));
    call.hear(&mut runs[1], 21_650, &reply(std::slice::from_ref(&end)));
    for at in 36..40 {
        call.hear(&mut runs[2], at * 600 + 600, &reply(&[word(at, 21_600, true)]));
    }
    call.hear(&mut runs[2], 24_700, &reply(&[end]));
    call.ears.tick(call.at(3_600_000));
    let record = Record::of(&call.told());
    let words: Vec<&str> = record.ends.iter().flat_map(|end| end.text.split(' ')).collect();
    assert_eq!(words, (0..40).map(|at| format!("word{at:02}")).collect::<Vec<_>>());
    assert!(record.ends.len() >= 2 && record.ends.iter().all(|end| end.end_ms - end.start_ms <= 18_000));
    let ours: Vec<&str> = record.ends.iter().flat_map(|end| record.translations.get(&end.ear_line).map_or("", String::as_str).split_whitespace()).collect();
    assert_eq!(ours, (0..40).map(|at| format!("ours{at:02}")).collect::<Vec<_>>(), "and no translated word is lost");
}

// ---- Hindi letters -----------------------------------------------------------------------------------------------------

#[test]
fn urdu_in_hindi_letters_is_written_in_urdu_letters_and_the_translation_is_not_touched() {
    let mut call = Call::new(true);
    let mut socket = call.socket(Channel::System, 0, 0);
    let said = |text: &str, start: u64| json!({"text": text, "start_ms": start, "end_ms": start + 200, "confidence": 0.8, "language": "hi", "is_final": true, "translation_status": "original"});
    let ours = json!({"text": "वह is Hindi.", "language": "en", "is_final": true, "translation_status": "translation"});
    let tokens = [said("मैं", 0), said(" ठी", 300), said("क", 400), said(" हूँ।", 600), ours, json!({"text": "<end>", "is_final": true})];
    call.hear(&mut socket, 900, &json!({"tokens": tokens}).to_string());
    let record = Record::of(&call.told());
    assert_eq!(record.lines(), [("میں ٹھیک ہوں۔", "वह is Hindi.")]);
    assert_eq!((record.ends[0].lang.as_deref(), record.ends[0].words[1].end_ms), (Some("ur"), Some(600)));
    assert!(call.windows().contains("मैं ठीक हूँ।"), "today's window gets what it always got, and writes it itself");
}

#[test]
fn the_urdu_letters_are_the_caption_window_s() {
    // Every pair of the window's tables, and its own tests.
    let window = include_str!("../../src/lib/devanagari.ts");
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
    let tests = include_str!("../../src/lib/devanagari.test.ts");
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

/// AssemblyAI's message of a turn: `words` with the first `settled` of them settled, `end`: its written end.
fn turn_message(words: &[HeardWord], settled: usize, end: bool, text: &str) -> String {
    let list: Vec<Value> = words.iter().enumerate().map(|(at, word)| json!({"text": word.text, "start": word.start_ms, "end": word.end_ms, "confidence": 0.9, "word_is_final": at < settled})).collect();
    json!({"type": "Turn", "turn_order": 0, "turn_is_formatted": end, "end_of_turn": end, "transcript": text, "words": list, "language_code": "en"}).to_string()
}

#[test]
fn a_long_turn_of_assemblyai_is_cut_and_its_end_written_anew_says_no_word_twice() {
    let (words, together) = (1..).map(|seed| speech(&ENGLISH, 60_000, seed, |dice| dice.roll(40), false)).find(|(words, _)| text(words).contains("fifteen thousand")).unwrap();
    let mut call = Call::new(true);
    call.ears.names(names());
    let socket = call.socket(Channel::System, 0, 0);
    let mut turn = TurnWords::new(true);
    let mut say = |ms: u64, message: &str| {
        let caption = parse_assemblyai(message).unwrap();
        call.event(&socket, ms, turn.of(message, &caption).unwrap());
        call.event(&socket, ms, caption);
    };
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

/// When Soniox is full, the server's grant is one of AssemblyAI, and AssemblyAI is an engine of the second ear too. The relay knows from the
/// job whose words a line has, and lets nobody hear their own words again.
#[test]
fn the_job_for_the_second_ear_says_whose_stream_wrote_the_line() {
    let said = |protocol: Option<&str>| {
        let grant = Grant { protocol: protocol.map(str::to_string), ..Grant::default() };
        let ears = Arc::new(Ears::default());
        let mut told = ears.listen();
        let ear = ears.start("rec", false).ear_of(Channel::System, 0, Protocol::from_grant(&grant).map(Protocol::engine));
        let caption = CaptionEvent::Final { speaker: String::new(), channel: 1, text: "We can pay fifteen percent first.".into(), start_ms: 10, end_ms: 1_900 };
        let part = ear.part(Some(&caption), 1_900).unwrap();
        ear.became(part, &Treat::Whole, &Became::default(), false, Instant::now());
        let state = json!({"contract": "1.3.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-22T11:00:00+03:00", "level": "needed",
            "sides": {"me": {"lang": "ar"}, "them": {"lang": "en"}}});
        let (mut keeper, _) = Keeper::new("c_1", Now { steady_ms: 0, rec_ms: 0 }, serde_json::from_value(state).unwrap(), Settings { hear_all_of_me: false });
        let outs = keeper.take(Now { steady_ms: 2_000, rec_ms: 2_000 }, told.try_recv().unwrap().input);
        outs.into_iter().find_map(|out| if let Out::Do(Job::SecondEar(job)) = out { Some(job.ear1) } else { None }).expect("a job for the second ear")
    };
    for (protocol, name) in [("soniox_rt_header", "soniox"), ("soniox_rt", "soniox"), ("assemblyai_v3", "assemblyai"), ("elevenlabs_realtime", "elevenlabs")] {
        assert_eq!(said(Some(protocol)).as_deref(), Some(name), "{protocol}");
    }
    assert_eq!((said(Some("somebody_new")), said(None)), (None, None), "nobody guesses it");
}

#[test]
fn a_short_line_said_while_the_other_side_was_louder_is_marked() {
    let ears = Arc::new(Ears::default());
    let mut told = ears.listen();
    let louder = Arc::new(Mutex::new(true));
    let is_louder = louder.clone();
    let recording = ears.start("rec", false).with_other_side(Arc::new(move |_, _| *is_louder.lock().unwrap()));
    let mut say = |channel: Channel, text: &str| {
        let ear = recording.ear(channel, 0);
        let caption = CaptionEvent::Final { speaker: String::new(), channel: 1, text: text.into(), start_ms: 10, end_ms: 900 };
        let part = ear.part(Some(&caption), 900).unwrap();
        ear.became(part, &desktop_lib::stt::seam::Treat::Whole, &Became::default(), false, Instant::now());
        let Input::End(end) = told.try_recv().unwrap().input else { panic!("an end") };
        end.echo
    };
    assert!(say(Channel::Mic, "Yes, okay."));
    assert!(!say(Channel::Mic, "Yes, okay then."), "three words are enough to find an echo out");
    *louder.lock().unwrap() = false;
    assert!(!say(Channel::Mic, "Yes."));
    // The levels decide: known on both sides, and the other one's higher.
    assert!(is_the_other_side(Channel::Mic, [Some(0.02), Some(0.09)]) && is_the_other_side(Channel::System, [Some(0.09), Some(0.02)]));
    assert!(!is_the_other_side(Channel::Mic, [Some(0.09), Some(0.02)]) && !is_the_other_side(Channel::Mic, [None, Some(0.09)]) && !is_the_other_side(Channel::Mic, [Some(0.02), None]));
}

/// The levels wait for the capture, so they are asked for only when the answer counts.
#[test]
fn the_levels_are_asked_for_only_at_the_end_of_a_line_of_one_or_two_words() {
    for (everybody, times) in [(false, 1), (true, 0)] {
        let ears = Arc::new(Ears::default());
        let _told = ears.listen();
        let asked = Arc::new(Mutex::new(Vec::new()));
        let asks = asked.clone();
        let recording = ears.start("rec", everybody).with_other_side(Arc::new(move |channel, ms| {
            asks.lock().unwrap().push((channel, ms));
            false
        }));
        for (run, text) in ["Yes, okay.", "Yes, okay then.", "We can pay half of it now and the rest in March."].into_iter().enumerate() {
            let ear = recording.ear(Channel::Mic, run as u64);
            let caption = CaptionEvent::Final { speaker: String::new(), channel: 1, text: text.into(), start_ms: 10, end_ms: 900 };
            let part = ear.part(Some(&caption), 900).unwrap();
            ear.became(part, &desktop_lib::stt::seam::Treat::Whole, &Became::default(), false, Instant::now());
        }
        assert_eq!(*asked.lock().unwrap(), vec![(Channel::Mic, 890); times], "everybody: {everybody}");
    }
}

// ---- a stream that breaks, and its sound heard again -------------------------------------------------------------------

/// One final word of a stream without a translation.
fn word(text: &str, start_ms: u64) -> Value {
    json!({"text": format!(" {text}"), "start_ms": start_ms, "end_ms": start_ms + 200, "confidence": 0.95, "is_final": true})
}

#[test]
fn a_line_its_stream_broke_in_stays_until_its_words_come_again() {
    let mut call = Call::new(true);
    let mut socket = call.socket(Channel::System, 0, 0);
    call.hear(&mut socket, 1_000, &json!({"tokens": [word("Agreed.", 100), {"text": "<end>", "is_final": true}]}).to_string());
    call.hear(&mut socket, 2_000, &json!({"tokens": [word("We", 1_100), word("can", 1_400), word("pay", 1_700)]}).to_string());
    let ear = socket.ear.as_ref().unwrap();
    assert_eq!(ear.finished_to(), None, "nothing of this turn is finished");
    assert!(ear.heard_again().is_none());
    ear.ended(true);
    let told = call.told();
    assert!(matches!(told.last(), Some(Input::Break(_))) && Record::of(&told).gone.is_empty(), "what was heard stays on the screen");
    let broken = so_far(&told).last().unwrap().ear_line;

    // The next stream starts where the last finished line ended, and hears the line from its beginning.
    call.recording = Some(call.ears.start("rec", false));
    let mut next = call.socket(Channel::System, 0, 300);
    call.hear(&mut next, 8_000, &json!({"tokens": [word("We", 800), word("can", 1_100)]}).to_string());
    let told = call.told();
    let [Input::Gone(gone), Input::Words(words)] = told.as_slice() else { panic!("{} messages", told.len()) };
    assert_eq!((gone.ear_line, gone.reason, gone.side), (broken, GoneReason::Empty, Side::Them));
    assert!(words.ear_line > broken && words.start_ms == 1_100, "a line of its own, at its time in the recording");
    call.hear(&mut next, 9_000, &json!({"tokens": [word("pay", 1_400), word("ninety.", 1_700), {"text": "<end>", "is_final": true}]}).to_string());
    let told = call.told();
    assert_eq!(Record::of(&told).lines(), [("We can pay ninety.", "")]);
    assert!(Record::of(&told).gone.is_empty(), "taken back once");
}

#[test]
fn the_finished_lines_of_a_long_turn_stay_when_its_stream_breaks() {
    let mut call = Call::new(true);
    let mut socket = call.socket(Channel::System, 0, 10_000);
    let sentence = "The first part of the work is ready and the second part needs another week because the drawings came late and the office was closed on Thursday and Friday so nobody could answer us.";
    let words: Vec<&str> = sentence.split_whitespace().collect();
    let at = |n: usize| 100 + n as u64 * 250;
    let tokens: Vec<Value> = words.iter().enumerate().map(|(n, text)| word(text, at(n))).collect();
    call.hear(&mut socket, 9_000, &json!({"tokens": tokens}).to_string());
    call.hear(&mut socket, 10_000, &json!({"tokens": [word("And", at(words.len())), word("then", at(words.len() + 1)), word("we", at(words.len() + 2))]}).to_string());
    let ear = socket.ear.as_ref().unwrap();
    let to = ear.finished_to().expect("a long turn is cut while it is being said");
    assert_eq!(to, 10_000 + at(words.len() - 1) + 200, "at the end of its sentence");
    let half = ear.heard_again().expect("what is finished is a turn of its own");
    assert_eq!((half.text.as_str(), half.start_ms, half.end_ms), (sentence, 10_100, to));
    ear.ended(true);
    let told = call.told();
    assert_eq!(Record::of(&told).lines().iter().map(|(text, _)| *text).collect::<Vec<_>>().join(" "), sentence);

    call.recording = Some(call.ears.start("rec", false));
    let mut next = call.socket(Channel::System, 0, to);
    call.hear(&mut next, 20_000, &json!({"tokens": [word("And", 50), word("then", 300), word("we", 550), word("start.", 800), {"text": "<end>", "is_final": true}]}).to_string());
    let after = Record::of(&call.told());
    assert_eq!(after.lines(), [("And then we start.", "")], "the rest is another turn, whole");
    assert_eq!(after.gone.len(), 1, "only the line it broke in is taken back");
}

// ---- what stays in memory, and what the streams are asked for with ------------------------------------------------------

#[test]
fn nothing_of_a_call_stays_in_memory_a_minute_after_its_last_stream_ended() {
    let call = Call::new(true);
    let (mut me, mut them) = (call.socket(Channel::Mic, 0, 0), call.socket(Channel::System, 0, 0));
    call.hear(&mut them, 1_000, r#"{"tokens": [{"text": "Good", "start_ms": 100, "end_ms": 300, "is_final": true}, {"text": "<end>", "is_final": true}]}"#);
    call.hear(&mut them, 2_000, r#"{"tokens": [{"text": "But", "start_ms": 1100, "end_ms": 1300, "is_final": false}]}"#);
    call.hear(&mut me, 2_000, r#"{"tokens": [{"text": "Yes", "start_ms": 1100, "end_ms": 1300, "is_final": false}]}"#);
    assert_eq!(call.ears.lines(), 3);
    // One side still hears: its line goes on.
    them.ear.as_ref().unwrap().ended(false);
    assert_eq!(call.ears.lines(), 3);
    me.ear.as_ref().unwrap().ended(false);
    assert_eq!(call.ears.lines(), 1, "what nobody finished is gone at once");
    // A finished line may still turn out to be an echo of a call that comes back at once; then it goes too.
    assert_eq!(call.ears.tick(call.at(60_999)), Some(call.at(61_000)));
    assert_eq!((call.ears.tick(call.at(61_000)), call.ears.lines()), (None, 0));
}

#[tokio::test]
async fn the_app_forgets_a_line_by_itself() {
    let ears = Arc::new(Ears::default());
    let recording = ears.start("rec", false);
    let ear = recording.ear(Channel::Mic, 0);
    let caption = CaptionEvent::Final { speaker: "Me".into(), channel: 1, text: "Hello there.".into(), start_ms: 10, end_ms: 900 };
    let part = ear.part(Some(&caption), 900).unwrap();
    // It ended almost a minute ago.
    ear.became(part, &desktop_lib::stt::seam::Treat::Whole, &Became::default(), false, Instant::now() - Duration::from_millis(59_900));
    ear.ended(false);
    assert_eq!(ears.lines(), 1);
    for _ in 0..500 {
        tokio::time::sleep(Duration::from_millis(10)).await;
        if ears.lines() == 0 {
            return;
        }
    }
    panic!("it is still there");
}

/// "Read only" has no relay, and the call before it may end after it began: that one says "none any more" for its own streams.
#[test]
fn a_call_with_languages_of_its_own_keeps_them_whatever_the_call_before_or_after_it_says() {
    let side = |language: Option<&str>, into: &str| EarSide { language: language.map(str::to_string), chosen: false, into: into.into(), speaks: None };
    let (ears, now, both) = (Arc::new(Ears::default()), Instant::now(), [Channel::Mic, Channel::System]);
    let recorded = ears.start("rec", false);
    ears.translate(Some(Languages { me: side(None, "ur"), them: side(Some("ur"), "ar") }));

    let own = Languages { me: side(None, "ar"), them: side(Some("ar"), "en") };
    let read = ears.start("read-only:1", false).with_languages(Some(own));
    let asked = Some(vec![("me", side(None, "ar")), ("client", side(Some("ar"), "en"))]);
    assert_eq!(read.translated(&both, now), asked);
    ears.translate(None);
    assert_eq!(read.translated(&both, now), asked, "the call before it ended late");
    assert_eq!(read.clone().translated(&both, now), asked, "every run after the first one asks as it did");
    assert_eq!(recorded.translated(&both, now), None);

    // The engine cannot write one of the two languages: never those of another call.
    let plain = ears.start("read-only:2", false).with_languages(None);
    ears.translate(Some(Languages { me: side(None, "ur"), them: side(Some("ur"), "ar") }));
    assert_eq!(plain.translated(&both, now), None);
    // What the server said about asking again holds for it too.
    read.not_translated(&AppError::Server { status: 503, message: String::new(), code: None, retry_after_secs: Some(30) }, now);
    assert_eq!(read.translated(&both, now + Duration::from_secs(29)), None);
    assert_eq!(read.translated(&both, now + Duration::from_secs(30)), asked);
}

#[test]
fn the_translated_streams_are_asked_for_with_each_side_s_languages_and_not_before_the_server_said() {
    let side = |language: Option<&str>, chosen: bool, into: &str| EarSide { language: language.map(str::to_string), chosen, into: into.into(), speaks: None };
    let (ears, now) = (Arc::new(Ears::default()), Instant::now());
    let both = [Channel::Mic, Channel::System];
    let call = ears.start("rec", false);
    assert_eq!(call.translated(&both, now), None, "nobody said what the call is translated into");
    ears.translate(Some(Languages { me: side(Some("ur"), true, "ar"), them: side(None, false, "ur") }));
    assert_eq!(call.translated(&both, now), Some(vec![("me", side(Some("ur"), true, "ar")), ("client", side(None, false, "ur"))]));
    assert_eq!(call.translated(&[Channel::System], now), Some(vec![("client", side(None, false, "ur"))]));
    // One microphone hears everybody: into what our user reads, and nobody knows who speaks.
    assert_eq!(ears.start("note", true).translated(&[Channel::Mic], now), Some(vec![("me", side(None, false, "ur"))]));

    let no = |status: u16, retry_after_secs: Option<u64>| AppError::Server { status, message: String::new(), code: None, retry_after_secs };
    call.not_translated(&no(503, Some(30)), now);
    assert_eq!(call.translated(&both, now + Duration::from_secs(29)), None);
    assert!(call.translated(&both, now + Duration::from_secs(30)).is_some());
    call.not_translated(&no(404, None), now);
    assert_eq!(call.translated(&both, now + Duration::from_secs(599)), None, "a server that doesn't know it is not asked at every turn");
    assert_eq!(ask_again_after(&AppError::msg("no answer")), Duration::ZERO, "nobody said no");
    // Other languages are asked for at once; none turns it off.
    ears.translate(Some(Languages { me: side(None, false, "en"), them: side(Some("ar"), true, "en") }));
    assert!(call.translated(&both, now).is_some());
    ears.translate(None);
    assert_eq!(call.translated(&both, now), None);
}

#[tokio::test]
async fn captions_wait_only_so_long_for_the_translated_streams_and_a_late_answer_is_settled() {
    use desktop_lib::stt::in_time;
    let limit = Duration::from_millis(100);
    let (late, mut came) = tokio::sync::mpsc::unbounded_channel();
    let told = late.clone();
    assert_eq!(in_time(async { Ok(1) }, limit, move |n| told.send(n).unwrap()).await.unwrap().unwrap(), 1);
    let told = late.clone();
    let refused = in_time(async { Err::<i32, _>(AppError::msg("no")) }, limit, move |n| told.send(n).unwrap()).await;
    assert!(refused.unwrap().is_err());
    let begun = Instant::now();
    let slow = async {
        tokio::time::sleep(Duration::from_millis(400)).await;
        Ok(3)
    };
    assert!(in_time(slow, limit, move |n| late.send(n).unwrap()).await.is_none());
    assert!(begun.elapsed() < Duration::from_millis(350), "captions start without it");
    let settled = tokio::time::timeout(Duration::from_secs(5), came.recv()).await.unwrap();
    assert_eq!((settled, came.recv().await), (Some(3), None), "only what came late");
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
            let line = &message["data"]["line"];
            match self.lines.iter_mut().find(|known| known["id"] == line["id"]) {
                _ if line["id"].is_null() => {}
                Some(known) => *known = line.clone(),
                None => self.lines.push(line.clone()),
            }
        }
    }
}

#[test]
fn the_record_of_the_call_has_every_line_with_its_own_translation() {
    for stream in [TRANSLATED, TRANSLATED_LATE] {
        let mut call = Call::new(true);
        let mut socket = call.socket(Channel::System, 0, 0);
        let mut record = RecordOfCall::new();
        for (ms, reply) in replies(stream) {
            call.hear(&mut socket, ms, &reply);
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
