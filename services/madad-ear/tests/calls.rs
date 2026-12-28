//! Whole calls with the call's record behind the first ear, as a phone has them: a break of the network, a hand-over in the
//! middle of a sentence, a loudspeaker, a headset pulled out, one track for everybody. What counts is what the record
//! says in the end: no line lost, none twice, every translation on its own line. The calls are invented.

use std::collections::BTreeMap;

use madad_ear::{Channel, Engine, FirstEar};
use madad_record::Input;
use madad_record::input::Break;
use madad_record::record::Side;
use madad_record::keeper::{Keeper, Now, Settings};
use madad_record::output::Out;
use serde_json::{Value, json};

/// A device's steady clock never begins with the call.
const START: u64 = 5_000_000;

/// The invented call: `ms` into it, and into its recording.
fn at(ms: u64) -> Now {
    Now { steady_ms: START + ms, rec_ms: ms }
}

/// One stream of the engine, whose sound began `base_ms` into the recording.
#[derive(Clone, Copy)]
struct Stream {
    channel: Channel,
    run: u64,
    base_ms: u64,
}

struct Call {
    ear: FirstEar,
    record: Keeper,
    /// The record's lines, by their id: who said it, what, and the engine's own translation.
    lines: BTreeMap<String, (String, String, String)>,
    /// The numbers of the first ear's lines, in the order they began.
    numbers: Vec<u64>,
    /// How loud the microphone and the call are.
    levels: [f32; 2],
    measured: u64,
    /// The finished lines that are marked, with their side: the other side was the loud one.
    marked: Vec<String>,
    /// What the record sent to every reader, and the work it gave the relay, each with the moment.
    clock: u64,
    messages: Vec<(u64, Value)>,
    jobs: Vec<(u64, Value)>,
}

impl Call {
    fn new(everybody: bool) -> Self {
        let state = json!({"contract": "1.3.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-22T11:00:00+03:00", "level": "needed",
            "sides": {"me": {"lang": "ur"}, "them": {"lang": "en"}}});
        let (record, _) = Keeper::new("c_1", at(0), serde_json::from_value(state).unwrap(), Settings { hear_all_of_me: false });
        Self { ear: FirstEar::new(everybody), record, lines: BTreeMap::new(), numbers: Vec::new(), levels: [0.05, 0.05], measured: 0, marked: Vec::new(), clock: 0, messages: Vec::new(), jobs: Vec::new() }
    }

    fn open(&mut self, channel: Channel, run: u64, base_ms: u64) -> Stream {
        self.ear.opened(channel, run, Engine::Soniox);
        Stream { channel, run, base_ms }
    }

    /// Time goes on up to `ms`.
    fn until(&mut self, ms: u64) {
        while self.measured <= ms {
            for channel in [Channel::Mic, Channel::System] {
                self.ear.level(channel, at(self.measured), self.levels[channel.index()]);
            }
            self.measured += 100;
        }
        while let Some(due) = self.ear.due().filter(|due| *due <= START + ms) {
            let told = self.ear.tick(at(due - START));
            self.give(due - START, told);
        }
        self.wait(ms);
    }

    fn wait(&mut self, ms: u64) {
        while let Some(due) = self.record.next_ms().filter(|due| *due <= START + ms) {
            let outs = self.record.tick(at(due - START));
            self.clock = due - START;
            self.sent(outs);
        }
    }

    /// `ms` into the call `stream` says that `words` were said (each with its start and end), and `ours` of their
    /// translation; `last`: the engine closes the line.
    fn hear(&mut self, stream: Stream, ms: u64, words: &[(&str, u64, u64)], ours: &str, last: bool) {
        self.until(ms);
        let mut tokens: Vec<Value> = words
            .iter()
            .map(|(word, from, to)| json!({"text": format!(" {word}"), "start_ms": from - stream.base_ms, "end_ms": to - stream.base_ms, "confidence": 0.97, "is_final": true, "translation_status": "original"}))
            .collect();
        if !ours.is_empty() {
            tokens.push(json!({"text": format!(" {ours}"), "is_final": true, "translation_status": "translation"}));
        }
        if last {
            tokens.push(json!({"text": "<end>", "is_final": true}));
        }
        let told = self.ear.heard(stream.channel, stream.run, stream.base_ms, at(ms), &json!({"tokens": tokens}).to_string());
        self.give(ms, told);
    }

    /// A whole sentence whose first word begins `from` into the call; the engine says so half a second after its end.
    fn said(&mut self, stream: Stream, from: u64, text: &str, ours: &str) {
        let words = spoken(text, from);
        self.hear(stream, words.last().unwrap().2 + 500, &words, ours, true);
    }

    fn ended(&mut self, stream: Stream, ms: u64, lost: bool) {
        self.until(ms);
        let told = self.ear.ended(stream.channel, stream.run, lost, at(ms));
        self.give(ms, told);
    }

    fn give(&mut self, ms: u64, told: Vec<Input>) {
        for input in told {
            let number = match &input {
                Input::Words(line) => Some(line.ear_line),
                // A sentence that came whole was never unfinished.
                Input::End(line) => Some(line.ear_line),
                _ => None,
            };
            if let Some(number) = number.filter(|number| !self.numbers.contains(number)) {
                self.numbers.push(number);
            }
            if let Input::End(line) = &input
                && line.echo
            {
                self.marked.push(format!("{:?}: {}", line.side, line.text));
            }
            self.wait(ms);
            let outs = self.record.take(at(ms), input);
            self.clock = ms;
            self.sent(outs);
        }
    }

    fn sent(&mut self, outs: Vec<Out>) {
        for out in outs {
            let message = match out {
                Out::Send(message) => message,
                Out::Do(job) => {
                    self.jobs.push((self.clock, serde_json::to_value(job).unwrap()));
                    continue;
                }
            };
            let message: Value = serde_json::from_str(&message.json).unwrap();
            self.messages.push((self.clock, message.clone()));
            let line = &message["data"]["line"];
            if message["type"] == "line.gone" {
                self.lines.remove(message["data"]["line_id"].as_str().unwrap());
            } else if let Some(id) = line["id"].as_str() {
                let text = |value: &Value| value.as_str().unwrap_or_default().to_string();
                self.lines.insert(id.to_string(), (text(&line["side"]), text(&line["shown"]["text"]), text(&line["translation"]["text"])));
            }
        }
    }

    /// What the record says in the end, each side in the order it was said.
    fn end(mut self, ms: u64) -> Vec<(String, String, String)> {
        self.until(ms);
        assert!(self.numbers.windows(2).all(|two| two[0] < two[1]), "the numbers only grow: {:?}", self.numbers);
        self.lines.into_values().collect()
    }
}

/// `text` from `from` on, each word 250 ms long.
fn spoken(text: &str, from: u64) -> Vec<(&str, u64, u64)> {
    text.split(' ').zip(0..).map(|(word, at)| (word, from + at * 250, from + at * 250 + 240)).collect()
}

fn lines<const N: usize>(expected: [(&str, &str, &str); N]) -> Vec<(String, String, String)> {
    expected.into_iter().map(|(side, text, ours)| (side.into(), text.into(), ours.into())).collect()
}

const OFFER: &str = "We can give you the whole office for ninety thousand a year.";
const OURS: &str = "Pura daftar nabbe hazar salana.";

#[test]
fn a_call_as_the_record_has_it() {
    let mut call = Call::new(false);
    let (me, them) = (call.open(Channel::Mic, 0, 0), call.open(Channel::System, 0, 0));
    call.said(them, 1_000, OFFER, OURS);
    call.said(me, 6_000, "I have to ask my brother first.", "Mujhe bhai se puchna hai.");
    assert_eq!(call.end(20_000), lines([("me", "I have to ask my brother first.", "Mujhe bhai se puchna hai."), ("them", OFFER, OURS)]));
}

#[test]
fn a_break_in_the_middle_of_a_sentence_loses_no_word_and_says_none_twice() {
    let mut call = Call::new(false);
    let (me, them) = (call.open(Channel::Mic, 0, 0), call.open(Channel::System, 0, 0));
    call.said(me, 1_000, "What would the whole place cost me?", "Puri jagah kitne ki hogi?");
    // The network goes while they speak: five words had come, and the start of their translation.
    let words = spoken(OFFER, 4_000);
    call.hear(them, 5_400, &words[..5], "Pura daftar", false);
    call.ended(them, 5_600, true);
    call.ended(me, 5_600, true);
    // It is back after eight seconds, and the sound that waited goes to the new streams first.
    call.until(13_600);
    let told = call.ear.start(at(13_600));
    call.give(13_600, told);
    let (me, them) = (call.open(Channel::Mic, 1, 5_250), call.open(Channel::System, 1, 5_250));
    call.hear(them, 14_000, &words[5..], "nabbe hazar salana.", true);
    call.said(me, 15_000, "That is more than I planned.", "Ye mere andaze se zyada hai.");
    assert_eq!(
        call.end(30_000),
        lines([
            ("me", "What would the whole place cost me?", "Puri jagah kitne ki hogi?"),
            ("me", "That is more than I planned.", "Ye mere andaze se zyada hai."),
            ("them", "We can give you the", "Pura daftar"),
            ("them", "whole office for ninety thousand a year.", "nabbe hazar salana."),
        ])
    );
}

#[test]
fn a_hand_over_in_the_middle_of_a_sentence_leaves_it_one_line() {
    let mut call = Call::new(false);
    let old = call.open(Channel::System, 0, 0);
    let words = spoken(OFFER, 4_000);
    call.hear(old, 5_300, &words[..5], "Pura", false);
    let new = call.open(Channel::System, 1, 5_250);
    let told = call.ear.moved(Channel::System, 0, 1, at(5_400));
    call.give(5_400, told);
    call.hear(old, 5_700, &[], "daftar", true);
    call.ended(old, 5_800, false);
    call.hear(new, 6_300, &words[5..8], "", false);
    call.hear(new, 7_400, &words[8..], "nabbe hazar salana.", true);
    assert_eq!(call.end(20_000), lines([("them", OFFER, OURS)]));
}

#[test]
fn with_one_track_nobody_knows_who_spoke() {
    let mut call = Call::new(true);
    call.levels = [0.09, 0.0];
    let all = call.open(Channel::Mic, 0, 0);
    call.said(all, 1_000, OFFER, OURS);
    call.said(all, 6_000, "I have to ask my brother first.", "Mujhe bhai se puchna hai.");
    call.ended(all, 9_000, true);
    let told = call.ear.start(at(12_000));
    call.give(12_000, told);
    let all = call.open(Channel::Mic, 1, 12_000);
    call.said(all, 13_000, "Take your time.", "Aram se.");
    let end = call.end(30_000);
    assert_eq!(end.iter().map(|(_, text, _)| text.as_str()).collect::<Vec<_>>(), [OFFER, "I have to ask my brother first.", "Take your time."]);
    assert!(end.iter().all(|(side, ..)| side == "both"), "{end:?}");
}

/// A call on the loudspeaker: the microphone hears their sentence 120 ms later, and the engine writes it a little worse.
fn on_the_loudspeaker(levels: [f32; 2], microphone_first: bool, tell: bool) -> Vec<(String, String, String)> {
    let mut call = Call::new(false);
    call.levels = levels;
    if tell {
        call.ear.loudspeaker(true, at(0));
    }
    let (me, them) = (call.open(Channel::Mic, 0, 0), call.open(Channel::System, 0, 0));
    let (theirs, heard) = (spoken(OFFER, 1_000), spoken("We can give you the whole office for ninety thousand a year", 1_120));
    let both = [(them, 4_600, &theirs, OURS), (me, 4_800, &heard, "Pura daftar nabbe hazar mein.")];
    if microphone_first {
        call.hear(me, 4_500, &heard, "Pura daftar nabbe hazar mein.", true);
        call.hear(them, 4_900, &theirs, OURS, true);
    } else {
        for (stream, ms, words, ours) in both {
            call.hear(stream, ms, words, ours, true);
        }
    }
    // Our own answer stays ours, also when it takes up their words.
    call.said(me, 6_000, "Ninety thousand is too much for the whole office.", "Nabbe hazar bohat zyada hai.");
    call.end(20_000)
}

#[test]
fn on_the_loudspeaker_no_sentence_of_theirs_stands_as_ours() {
    let right = lines([("me", "Ninety thousand is too much for the whole office.", "Nabbe hazar bohat zyada hai."), ("them", OFFER, OURS)]);
    for microphone_first in [false, true] {
        // The microphone hears it more quietly, or about as loud.
        assert_eq!(on_the_loudspeaker([0.02, 0.09], microphone_first, false), right);
        assert_eq!(on_the_loudspeaker([0.08, 0.05], microphone_first, false), right);
        // Right beside the loudspeaker it hears it far louder than the call is.
        assert_eq!(on_the_loudspeaker([0.30, 0.05], microphone_first, true), right);
    }
}

/// They say two words from 3 s on, and the microphone, right beside the loudspeaker, hears them louder than the call has
/// them. What of it is marked as not ours.
fn two_words_of_theirs(loudspeaker: bool) -> Vec<String> {
    let mut call = Call::new(false);
    call.ear.loudspeaker(loudspeaker, at(0));
    let (me, them) = (call.open(Channel::Mic, 0, 0), call.open(Channel::System, 0, 0));
    call.levels = [0.004, 0.0];
    call.until(2_900);
    call.levels = [0.30, 0.05];
    call.until(3_600);
    call.levels = [0.004, 0.0];
    call.hear(them, 4_100, &spoken("Fifty percent.", 3_000), "", true);
    call.hear(me, 4_200, &spoken("Fifty percent.", 3_110), "", true);
    call.marked
}

#[test]
fn on_the_loudspeaker_a_price_of_two_words_is_theirs_however_loud_the_microphone_is() {
    assert_eq!(two_words_of_theirs(true), ["Me: Fifty percent."]);
    // Nobody said that the loudspeaker is on: then the louder side has said it.
    assert_eq!(two_words_of_theirs(false), ["Them: Fifty percent."]);
}

#[test]
fn on_the_loudspeaker_our_own_yes_is_ours() {
    for (they_end, engine_has_times) in [(0, true), (0, false), (2_850, true)] {
        let mut call = Call::new(false);
        call.ear.loudspeaker(true, at(0));
        let me = call.open(Channel::Mic, 0, 0);
        call.levels = [0.10, 0.05];
        if they_end > 0 {
            call.until(they_end);
        }
        // They are silent. Right after their last word we say ours.
        call.levels = [0.10, 0.0];
        if engine_has_times {
            call.hear(me, 3_700, &[("Yes.", 3_000, 3_300)], "", true);
        } else {
            call.until(3_700);
            let raw = json!({"tokens": [{"text": "Yes.", "is_final": true}, {"text": "<end>", "is_final": true}]}).to_string();
            let told = call.ear.heard(Channel::Mic, 0, 0, at(3_700), &raw);
            call.give(3_700, told);
        }
        assert_eq!(call.numbers, [1], "it was heard");
        assert_eq!(call.marked, [""; 0], "they were silent from {they_end} on");
    }
}

#[test]
fn a_headset_pulled_out_in_the_middle_of_their_sentence_changes_no_line() {
    let mut call = Call::new(false);
    call.levels = [0.004, 0.05];
    let (me, them) = (call.open(Channel::Mic, 0, 0), call.open(Channel::System, 0, 0));
    call.said(me, 1_000, "What would the whole place cost me?", "Puri jagah kitne ki hogi?");
    let words = spoken(OFFER, 4_000);
    call.hear(them, 5_600, &words[..5], "Pura", false);
    // From here on the microphone hears them too, louder than the call is.
    call.until(5_700);
    call.ear.loudspeaker(true, at(5_700));
    call.levels = [0.30, 0.05];
    let end = spoken("office for ninety thousand a year.", 5_620);
    call.hear(them, 7_500, &words[5..], "daftar nabbe hazar salana.", true);
    call.hear(me, 7_700, &end, "Daftar nabbe hazar salana.", true);
    call.said(me, 9_000, "That is more than I planned.", "Ye mere andaze se zyada hai.");
    assert_eq!(
        call.end(20_000),
        lines([
            ("me", "What would the whole place cost me?", "Puri jagah kitne ki hogi?"),
            ("me", "That is more than I planned.", "Ye mere andaze se zyada hai."),
            ("them", OFFER, OURS),
        ])
    );
}

#[test]
fn an_ear_in_place_of_one_that_was_lost_never_uses_a_number_again() {
    let mut call = Call::new(false);
    let them = call.open(Channel::System, 0, 0);
    call.said(them, 1_000, OFFER, OURS);
    call.hear(them, 5_000, &spoken("Shall we", 4_500), "", false);
    let newest = call.ear.newest();
    assert_eq!(newest, 2);
    // Its stream goes on, in the middle of the sentence.
    call.ear = FirstEar::after(newest, false);
    let them = call.open(Channel::System, 0, 0);
    call.give(5_100, vec![Input::Break(Break { side: Side::Them })]);
    call.hear(them, 6_000, &spoken("meet on Sunday?", 5_000), "Itwar ko milen?", true);
    assert_eq!(call.numbers, [1, 2, 3]);
    assert_eq!(call.end(20_000), lines([("them", OFFER, OURS), ("them", "Shall we", ""), ("them", "meet on Sunday?", "Itwar ko milen?")]));
}

// ---- an engine that says the same again --------------------------------------------------------------------------

/// How long after an answer the engine's next one comes.
const AGAIN_MS: u64 = 40;

/// The answers of `stream` while `text` is said from `from` on: each word 150 ms after its end, the last two may still change,
/// and with the last one all of them are settled, `ours` is there and the line is closed (`ends`). `again`: so often each
/// answer comes once more.
fn answers(stream: Stream, from: u64, text: &str, ours: &str, ends: bool, again: u64) -> Vec<(u64, Stream, Vec<Value>)> {
    let words = spoken(text, from);
    let token = |(word, from, to): &(&str, u64, u64), settled: bool| json!({"text": format!(" {word}"), "start_ms": from - stream.base_ms, "end_ms": to - stream.base_ms, "confidence": 0.97, "is_final": settled, "translation_status": "original"});
    let mut all = Vec::new();
    for at in 0..words.len() {
        let came = words[at].2 + 150;
        let moving: Vec<Value> = words[at.saturating_sub(1)..=at].iter().map(|word| token(word, false)).collect();
        if ends && at + 1 == words.len() {
            let mut last: Vec<Value> = words[at.saturating_sub(2)..].iter().map(|word| token(word, true)).collect();
            last.push(json!({"text": format!(" {ours}"), "is_final": true, "translation_status": "translation"}));
            last.push(json!({"text": "<end>", "is_final": true}));
            all.push((came, stream, last));
        } else {
            let settles = at.checked_sub(2).map(|before| token(&words[before], true));
            all.push((came, stream, settles.into_iter().chain(moving.clone()).collect()));
            all.extend((1..=again).map(|n| (came + n * AGAIN_MS, stream, moving.clone())));
        }
    }
    all
}

/// Everything somebody has of a call in the end: its finished lines, the relay's work, the words while they were spoken.
struct Heard {
    finished: Vec<Value>,
    jobs: Vec<(u64, Value)>,
    spoken: Vec<(u64, Value)>,
    numbers: Vec<u64>,
    lines: Vec<(String, String, String)>,
}

impl Call {
    fn play(&mut self, mut all: Vec<(u64, Stream, Vec<Value>)>) {
        all.sort_by_key(|(ms, ..)| *ms);
        for (ms, stream, tokens) in all {
            self.until(ms);
            let told = self.ear.heard(stream.channel, stream.run, stream.base_ms, at(ms), &json!({"tokens": tokens}).to_string());
            self.give(ms, told);
        }
    }

    fn heard(mut self, ms: u64) -> Heard {
        self.until(ms);
        let of = |kind: &str| self.messages.iter().filter(|(_, message)| message["type"] == kind).map(|(at, message)| (*at, message["data"]["line"].clone())).collect::<Vec<_>>();
        Heard { finished: of("line.final").into_iter().map(|(_, line)| line).collect(), spoken: of("line.words"), jobs: std::mem::take(&mut self.jobs), numbers: self.numbers.clone(), lines: self.end(ms) }
    }
}

/// Prices of both sides in the same second, a hand-over in the middle of a sentence, a loudspeaker, and a break of the network
/// right behind an answer.
fn a_busy_call(again: u64) -> Heard {
    let mut call = Call::new(false);
    call.levels = [0.02, 0.09];
    let (me, them) = (call.open(Channel::Mic, 0, 0), call.open(Channel::System, 0, 0));
    let offer = answers(them, 1_000, OFFER, OURS, true, again);
    // The microphone hears them too, a little later.
    let echo = answers(me, 1_120, "We can give you the whole office for ninety thousand a year", "Pura daftar.", true, again);
    call.play([offer, echo].concat());
    let both = [answers(me, 6_000, "I can pay eighty thousand a year.", "Assi hazar de sakta hun.", true, again), answers(them, 6_050, "Then we need 15% first.", "Pehle 15% chahiye.", true, again)];
    call.play(both.concat());
    // Their sound goes to the next stream while they speak: the old one says its last words, and then only the same again.
    let (first, rest) = (answers(them, 10_000, "The price of the second floor", "", false, again), 11_750);
    call.play(first);
    let new = call.open(Channel::System, 1, 11_600);
    let told = call.ear.moved(Channel::System, 0, 1, at(11_800));
    call.give(11_800, told);
    let still = answers(them, 10_000, "The price of the second floor", "", false, 1).pop().unwrap().2;
    call.play((1..=again).map(|n| (11_800 + n * AGAIN_MS, them, still.clone())).collect());
    call.play([(12_100, them, vec![json!({"text": " second", "is_final": true}), json!({"text": " floor", "is_final": true}), json!({"text": "<end>", "is_final": true})])].to_vec());
    call.ended(them, 12_150, false);
    call.play(answers(new, rest, "is forty thousand riyals.", "Dusri manzil ki qeemat.", true, again));
    // The network goes 60 ms after an answer: with `again` its words had come a second time.
    call.play(answers(new, 16_000, "We could also lower the", "", false, again));
    call.ended(new, 17_500, true);
    call.ended(me, 17_500, true);
    let told = call.ear.start(at(24_000));
    call.give(24_000, told);
    let them = call.open(Channel::System, 2, 17_200);
    call.play(answers(them, 24_100, "rent to seventy thousand.", "Kiraya sattar hazar.", true, again));
    call.heard(60_000)
}

#[test]
fn an_engine_that_says_everything_again_changes_no_line_no_number_and_no_work_of_the_relay() {
    let once = a_busy_call(0);
    assert!(once.finished.len() >= 6 && once.finished.iter().filter(|line| line["facts"].as_array().is_some_and(|facts| !facts.is_empty())).count() >= 5, "{:?}", once.lines);
    assert!(once.jobs.iter().any(|(_, job)| job["do"] == "second_ear") && once.jobs.iter().any(|(_, job)| job["do"] == "translate"), "the relay has paid work here");
    for again in [1, 2, 4] {
        let often = a_busy_call(again);
        assert_eq!(often.lines, once.lines);
        assert_eq!(often.finished, once.finished, "again {again} times");
        assert_eq!(often.numbers, once.numbers);
        // The same work at the same moment, and none of it a second time.
        assert_eq!(often.jobs, once.jobs, "again {again} times");
        // What was said again goes to nobody again: every message about a line says something new.
        let mut last = BTreeMap::new();
        for (ms, line) in &often.spoken {
            let before = last.insert(line["id"].to_string(), line);
            assert_ne!(before, Some(line), "{ms} ms: the same message a second time");
        }
    }
}

#[test]
fn a_word_that_is_said_again_is_there_at_once_and_waits_for_nothing() {
    let text = "we sign the contract on Monday and pay later";
    let waits = |again: u64| {
        let mut call = Call::new(false);
        let them = call.open(Channel::System, 0, 0);
        call.play(answers(them, 1_000, text, "", false, again));
        let heard = call.heard(3_900);
        let answered = spoken(text, 1_000).into_iter().map(|(.., to)| to + 150);
        let shown = |words: usize| heard.spoken.iter().find(|(_, line)| line["shown"]["text"].as_str().unwrap().split(' ').count() >= words).map(|(ms, _)| *ms).unwrap();
        answered.zip(1..).map(|(answered, words)| shown(words) - answered).collect::<Vec<_>>()
    };
    assert_eq!(waits(0), [200; 9], "nothing more is known of the word: its other half may come");
    assert_eq!(waits(1), [AGAIN_MS; 9], "the engine has said it again");
    assert_eq!(waits(4), [AGAIN_MS; 9]);
}

// ---- Whose engine wrote a line live -------------------------------------------------------------------------------------

impl Call {
    fn open_at(&mut self, engine: Engine, channel: Channel, run: u64, base_ms: u64) -> Stream {
        self.ear.opened(channel, run, engine);
        Stream { channel, run, base_ms }
    }

    /// AssemblyAI ends a turn whose first word begins `from` into the call, and says so 0.3 s after its end.
    fn turn(&mut self, stream: Stream, from: u64, text: &str) {
        let words = spoken(text, from);
        let ms = words.last().unwrap().2 + 300;
        self.until(ms);
        let list: Vec<Value> = words.iter().map(|(word, from, to)| json!({"text": word, "start": from - stream.base_ms, "end": to - stream.base_ms, "confidence": 0.97, "word_is_final": true})).collect();
        let turn = json!({"type": "Turn", "turn_order": 0, "turn_is_formatted": true, "end_of_turn": true, "transcript": text, "words": list, "language_code": "en"});
        let told = self.ear.heard(stream.channel, stream.run, stream.base_ms, at(ms), &turn.to_string());
        self.give(ms, told);
    }

    fn moved(&mut self, from: Stream, to: Stream, ms: u64) {
        self.until(ms);
        let told = self.ear.moved(from.channel, from.run, to.run, at(ms));
        self.give(ms, told);
    }

    /// Each line that goes to a second ear, and who wrote it live, as the relay reads it.
    fn who(&mut self) -> Vec<(String, String)> {
        self.until(30_000);
        let text = |value: &Value| value.as_str().unwrap_or("nobody").to_string();
        self.jobs.iter().filter(|(_, job)| job["do"] == "second_ear").map(|(_, job)| (text(&job["data"]["heard"]), text(&job["data"]["ear1"]))).collect()
    }
}

fn who<const N: usize>(expected: [(&str, &str); N]) -> Vec<(String, String)> {
    expected.into_iter().map(|(text, name)| (text.into(), name.into())).collect()
}

/// Soniox is full when the network comes back, so the captions go on with AssemblyAI.
#[test]
fn after_a_break_each_line_goes_to_the_second_ear_with_its_own_engine() {
    let mut call = Call::new(false);
    let first = call.open(Channel::System, 0, 0);
    call.said(first, 1_000, "We can pay fifteen percent.", "");
    call.ended(first, 4_000, true);
    let told = call.ear.start(at(5_000));
    call.give(5_000, told);
    let second = call.open_at(Engine::AssemblyAi, Channel::System, 1, 5_000);
    call.turn(second, 6_000, "The rest comes on Friday.");
    assert_eq!(call.who(), who([("We can pay fifteen percent.", "soniox"), ("The rest comes on Friday.", "assemblyai")]));
}

/// A stream may not live as long as a call does. The next one takes over in the middle of a sentence, and it is one of another company.
#[test]
fn a_line_that_two_engines_wrote_goes_to_the_second_ear_with_both() {
    let mut call = Call::new(false);
    let old = call.open(Channel::System, 0, 0);
    call.said(old, 1_000, "Good morning to all of you.", "");
    call.hear(old, 4_600, &[("We", 4_000, 4_240), ("can", 4_250, 4_490)], "", false);
    let new = call.open_at(Engine::AssemblyAi, Channel::System, 1, 4_700);
    call.moved(old, new, 4_700);
    call.hear(old, 4_800, &[], "", true);
    call.ended(old, 4_900, false);
    call.turn(new, 4_750, "pay fifteen percent.");
    call.turn(new, 8_000, "The rest comes on Friday.");
    let wanted = who([("Good morning to all of you.", "soniox"), ("We can pay fifteen percent.", "assemblyai+soniox"), ("The rest comes on Friday.", "assemblyai")]);
    assert_eq!(call.who(), wanted);
}

/// The sides have streams of their own: the microphone's may stand at another company than the call's.
#[test]
fn each_side_says_its_own_engine() {
    let mut call = Call::new(false);
    let mine = call.open_at(Engine::AssemblyAi, Channel::Mic, 0, 0);
    let theirs = call.open(Channel::System, 0, 0);
    call.said(theirs, 1_000, "We can pay fifteen percent.", "");
    call.turn(mine, 4_000, "Then we need the other 85 percent on Friday.");
    assert_eq!(call.who(), who([("We can pay fifteen percent.", "soniox"), ("Then we need the other 85 percent on Friday.", "assemblyai")]));
}
