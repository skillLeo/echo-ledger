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
}

impl Call {
    fn new(everybody: bool) -> Self {
        let state = json!({"contract": "1.3.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-22T11:00:00+03:00", "level": "needed",
            "sides": {"me": {"lang": "ur"}, "them": {"lang": "en"}}});
        let (record, _) = Keeper::new("c_1", at(0), serde_json::from_value(state).unwrap(), Settings { hear_all_of_me: false });
        Self { ear: FirstEar::new(everybody), record, lines: BTreeMap::new(), numbers: Vec::new(), levels: [0.05, 0.05], measured: 0, marked: Vec::new() }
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
            self.sent(outs);
        }
    }

    fn sent(&mut self, outs: Vec<Out>) {
        for out in outs {
            let Out::Send(message) = out else { continue };
            let message: Value = serde_json::from_str(&message.json).unwrap();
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
