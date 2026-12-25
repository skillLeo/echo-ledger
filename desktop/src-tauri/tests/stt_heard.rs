//! From an engine's words to the record of the call (`stt::heard`): invented calls, played as the engines stream them,
//! through the parser, the hand-over's seam and the echo filter, into the shapes `madad_record` takes. The streams are in
//! `fixtures/heard`: one reply in each row with the moment it came, and beside each stream the messages the caption
//! windows got for it before any of this was there.

use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

use desktop_lib::audio::types::Channel;
use desktop_lib::stt::captions::{CaptionBuffer, CaptionEvent, FinalTurn, Heard};
use desktop_lib::stt::echo::PartialShow;
use desktop_lib::stt::heard::{Became, Ear, Ears, Recording, Told, wanted};
use desktop_lib::stt::protocol::{SonioxLines, SttEvent, TRANSLATION_WAIT, keep_words};
use desktop_lib::stt::seam::{Said, Seams, Words};
use desktop_lib::stt::{caption_event, shown_events};
use desktop_lib::ui_flags::UiFlags;
use madad_record::input::{End, GoneReason, Relay, Words as LineSoFar};
use madad_record::record::Side;
use madad_record::{Input, Keeper, Now, Out, Settings};
use serde_json::{Value, json};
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
fn a_stream_keeps_its_words_only_with_a_flag_on_and_decides_once_as_it_opens() {
    let flags = |on: &[&str]| UiFlags { flags: on.iter().map(|name| (name.to_string(), true)).collect(), ..UiFlags::default() };
    assert!(!wanted(&flags(&[])) && !wanted(&flags(&["gt_doubt", "md_check", "live_assist"])));
    assert!(wanted(&flags(&["gt_captions"])) && wanted(&flags(&["md_window"])));
    let reply = r#"{"tokens": [{"text": "Good", "start_ms": 100, "end_ms": 300, "is_final": true}]}"#;
    let words = |lines: &mut SonioxLines| lines.take(reply).iter().any(|event| matches!(event, SttEvent::Line(_)));
    let mut before = SonioxLines::default();
    keep_words(true);
    let mut on = SonioxLines::default();
    keep_words(false);
    let mut off = SonioxLines::default();
    assert!(!words(&mut before) && words(&mut on) && !words(&mut off));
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
    assert_eq!(call.ears.tick(call.at(2_500)), None);
    assert_eq!(own(&call.told()), ["Fine."]);
    call.hear(&mut socket, 2_700, &reply(&[word(" We'll talk tomorrow.", "translation")]));
    assert_eq!(own(&call.told()), ["Fine. We'll talk tomorrow."], "all of it, not only the new words");
}

// ---- a hand-over, an echo, a break ------------------------------------------------------------------------------------

/// The stream cut in two: the replies up to `ms`, ended there as Soniox ends a stream, and the rest as a stream of its own.
fn cut_at(ms: u64) -> (Vec<(u64, String)>, Vec<(u64, String)>) {
    let mut first = Vec::new();
    let mut second = Vec::new();
    let mut closing: Vec<Value> = Vec::new();
    for (at, reply) in replies(TRANSLATED) {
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
