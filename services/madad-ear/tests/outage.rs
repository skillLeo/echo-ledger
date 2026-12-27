//! The internet is away for two minutes, and the ear and the call's record work together again afterwards, with the times
//! that were measured on 27 December 2026 in the built app on macOS 15: the streams broke at 192.4 s, the kept sound began at
//! 72.4 s, and the new streams heard its first second and a half at once and the rest a little faster than people speak. The
//! line that came first stood from 72.6 to 192.6 s on both sides, cut in the middle of its sentence, over 25 later lines.
//!
//! The calls are invented. What counts is what the record's readers have in the end.

use madad_ear::{Channel, Engine, FirstEar};
use madad_record::{Keeper, Now, Out, Settings};
use serde_json::{Value, json};

const START: u64 = 5_000_000;
const AWAY: u64 = 72_300;
const BROKE: u64 = 192_350;
/// The kept sound: two minutes at most (`stt/kept.rs`).
const KEPT_FROM: u64 = 72_400;
/// More than this behind its last word is not where a line ends.
const NEAR_MS: u64 = 2_000;

/// One turn: its words begin `from` into the call, each `word_ms` after the one before it.
type Turn = (u64, u64, &'static str);

/// The first turn is the one that came first after the outage, five words of it in the first second and a half.
const ME: [Turn; 4] = [
    (72_620, 330, "We pay 4,500 dollars for the first machines in March and nothing at all before you have shown us the workshop yourself."),
    (81_640, 400, "The second part of the money comes later."),
    (91_270, 300, "Tell me when the boat leaves."),
    (95_770, 300, "Then I write it down."),
];
const THEM: [Turn; 4] = [
    (72_650, 330, "Our driver brings 38 boxes every Tuesday unless it rains so hard that nobody can cross the old bridge behind his village."),
    (81_670, 400, "Another lorry stands ready since last week."),
    (91_300, 300, "Nobody has told him yet."),
    (95_800, 300, "Good, he will call."),
];

/// When the new stream answers for the sound up to `said`.
fn answered(said: u64) -> u64 {
    BROKE + 140 + said.saturating_sub(KEPT_FROM + 1_500) * 4 / 5
}

enum What {
    Hears(Channel, u64, u64, Value),
    Breaks(Channel, u64),
    Opens(Channel, u64),
    State(Value),
}

/// What Soniox answers over a turn: each word is a guess first and settled two words later, and the end closes the line.
fn answers((from, word_ms, text): Turn, base_ms: u64, upto: u64) -> Vec<(u64, Value)> {
    let words: Vec<&str> = text.split(' ').collect();
    let token = |k: usize, is_final: bool| {
        let begins = from + k as u64 * word_ms - base_ms;
        json!({"text": format!(" {}", words[k]), "start_ms": begins, "end_ms": begins + word_ms - 40, "confidence": 0.97, "is_final": is_final, "language": "en"})
    };
    let mut all = Vec::new();
    let mut settled = 0;
    for said in 1..=words.len() {
        let until = from + said as u64 * word_ms;
        if until > upto {
            return all;
        }
        let now = said.saturating_sub(2).max(settled);
        let tokens: Vec<Value> = (settled..now).map(|k| token(k, true)).chain((now..said).map(|k| token(k, false))).collect();
        settled = now;
        all.push((until, json!({"tokens": tokens})));
    }
    let mut last: Vec<Value> = (settled..words.len()).map(|k| token(k, true)).collect();
    last.push(json!({"text": "<end>", "is_final": true}));
    all.push((from + words.len() as u64 * word_ms + 500, json!({"tokens": last})));
    all
}

struct Call {
    ear: FirstEar,
    record: Keeper,
    levels_to: u64,
    sent: Vec<Value>,
}

impl Call {
    fn now(at: u64) -> Now {
        Now { steady_ms: START + at, rec_ms: at }
    }

    fn give(&mut self, outs: Vec<Out>) {
        let sent = outs.into_iter().filter_map(|out| if let Out::Send(message) = out { Some(serde_json::from_str(&message.json).unwrap()) } else { None });
        self.sent.extend(sent);
    }

    fn told(&mut self, at: u64, told: Vec<madad_record::Input>) {
        for input in told {
            let outs = self.record.take(Self::now(at), input);
            self.give(outs);
        }
    }

    fn until(&mut self, at: u64) {
        while self.levels_to <= at {
            for channel in [Channel::Mic, Channel::System] {
                self.ear.level(channel, Self::now(self.levels_to), 0.05);
            }
            self.levels_to += 100;
        }
        loop {
            let (ear, record) = (self.ear.due(), self.record.next_ms());
            let Some(due) = ear.into_iter().chain(record).min().filter(|due| *due <= START + at) else { return };
            if ear == Some(due) {
                let told = self.ear.tick(Self::now(due - START));
                self.told(due - START, told);
            }
            let outs = self.record.tick(Self::now(due - START));
            self.give(outs);
        }
    }

    fn does(&mut self, at: u64, what: What) {
        self.until(at);
        match what {
            What::Hears(channel, run, base_ms, raw) => {
                let told = self.ear.heard(channel, run, base_ms, Self::now(at), &raw.to_string());
                self.told(at, told);
            }
            What::Breaks(channel, run) => {
                let told = self.ear.heard_again(channel, run, Self::now(at));
                self.told(at, told);
                let told = self.ear.ended(channel, run, true, Self::now(at));
                self.told(at, told);
            }
            What::Opens(channel, run) => {
                if channel == Channel::System {
                    let told = self.ear.start(Self::now(at));
                    self.told(at, told);
                }
                self.ear.opened(channel, run, Engine::Soniox);
            }
            What::State(data) => {
                let outs = self.record.take(Self::now(at), serde_json::from_value(json!({"in": "call", "data": data})).unwrap());
                self.give(outs);
            }
        }
    }

    /// The lines of one side as the readers have them at the end, by their place in the call.
    fn lines(&self, side: &str) -> Vec<Value> {
        let mut all: Vec<Value> = Vec::new();
        for data in self.sent.iter().map(|message| &message["data"]) {
            if data["line_id"].is_string() && data["reason"].is_string() {
                all.retain(|line| line["id"] != data["line_id"]);
            }
            let line = &data["line"];
            if line["side"] == side {
                all.retain(|old| old["id"] != line["id"]);
                all.push(line.clone());
            }
        }
        all.sort_by_key(|line| (line["start_ms"].as_u64(), line["n"].as_u64()));
        all
    }
}

/// The call. `begun`: the old streams had heard the beginning of the sentence already. `on`: when the captions are said to be on
/// again, in ms after the first words of the new streams.
fn call(begun: bool, on: i64) -> Call {
    let mut all: Vec<(u64, What)> = Vec::new();
    for (channel, old, new, turns) in [(Channel::System, 1, 3, THEM), (Channel::Mic, 2, 4, ME)] {
        all.push((0, What::Opens(channel, old)));
        if begun {
            // The outage came a moment later here.
            let upto = AWAY + 1_300;
            all.extend(answers(turns[0], 0, upto).into_iter().map(|(until, raw)| (until + 300, What::Hears(channel, old, 0, raw))));
        }
        all.push((BROKE, What::Breaks(channel, old)));
        all.push((BROKE + 130, What::Opens(channel, new)));
        for turn in turns {
            all.extend(answers(turn, KEPT_FROM, u64::MAX).into_iter().map(|(until, raw)| (answered(until), What::Hears(channel, new, KEPT_FROM, raw))));
        }
    }
    all.push((BROKE + 1, What::State(json!({"captions": "reconnecting"}))));
    all.push((answered(KEPT_FROM).saturating_add_signed(on), What::State(json!({"captions": "on"}))));
    all.sort_by_key(|(at, _)| *at);

    let state = json!({"contract": "1.3.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-22T11:00:00+03:00", "level": "needed",
        "sides": {"me": {"lang": "en"}, "them": {"lang": "en"}}});
    let (record, first) = Keeper::new("c_1", Call::now(0), serde_json::from_value(state).unwrap(), Settings { hear_all_of_me: true });
    let mut call = Call { ear: FirstEar::new(false), record, levels_to: 0, sent: Vec::new() };
    call.give(first);
    let last = all.last().unwrap().0;
    for (at, what) in all {
        call.does(at, what);
    }
    call.until(last + 10_000);
    call
}

fn holds(begun: bool) {
    let mut wrong = Vec::new();
    for on in [-2, 40, 400] {
        let call = call(begun, on);
        for (side, turns) in [("me", ME), ("them", THEM)] {
            let lines = call.lines(side);
            let text = |line: &Value| line["shown"]["text"].as_str().unwrap().to_string();
            let ms = |line: &Value, key: &str| line[key].as_u64().unwrap_or_else(|| panic!("a line without {key}: {line}"));
            let place = |line: &Value| format!("{:?} from {} to {}", text(line), ms(line, "start_ms"), ms(line, "end_ms"));
            let mut is = |what: String| wrong.push(format!("on {on} ms after the first words, {side}: {what}"));
            for line in &lines {
                // The last word of this line, where it was said.
                let words = text(line).split(' ').count() as u64;
                if ms(line, "end_ms") > ms(line, "start_ms") + words * 400 + NEAR_MS {
                    is(format!("{} is too long", place(line)));
                }
            }
            for pair in lines.windows(2).filter(|pair| ms(&pair[1], "start_ms") + 500 < ms(&pair[0], "end_ms")) {
                is(format!("{} stands inside {}", place(&pair[1]), place(&pair[0])));
            }
            let (read, said) = (lines.iter().map(text).collect::<Vec<_>>().join(" "), turns.map(|(_, _, text)| text).join(" "));
            if read != said {
                is(format!("the call reads {read:?}"));
            }
        }
    }
    assert!(wrong.is_empty(), "{wrong:#?}");
}

#[test]
fn what_was_said_while_the_internet_was_away_stands_where_it_was_said() {
    holds(false);
}

#[test]
fn a_sentence_the_outage_came_into_stands_where_it_was_said() {
    holds(true);
}
