//! Every way in which a line of a call and its words, its place or its translation came apart, played through the first ear
//! and the call's record together, as an app does it. One rule for all of them: every word stands once, in the order it was
//! said, on the side that said it; and a translation stands under exactly the words it translates, or nowhere. It holds for
//! what a reader sees after each message, and for what is saved at the end.
//!
//! The words are invented: our user says `kolab kolac kolad.`, the others say theirs in Arabic letters. A word is translated by
//! writing it in the letters of the other language, so everybody can see what belongs to what.

use std::collections::{BTreeMap, VecDeque};

use madad_ear::{Channel, Engine, FirstEar};
use madad_record::input::Relay;
use madad_record::{Input, Job, Keeper, Now, Out, Settings};
use serde_json::{Value, json};

const ME: usize = 0;
const THEM: usize = 1;
const NAMES: [&str; 2] = ["me", "them"];
const CHANNELS: [Channel; 2] = [Channel::Mic, Channel::System];
/// The most streams a side has in one call.
const RUNS: u64 = 40;

/// The word `n` (from 1) of a side, in our letters. Three words are a sentence.
fn plain(side: usize, n: usize) -> String {
    let letter = |digit: usize| char::from(b'a' + digit as u8);
    format!("{}{}{}{}", ["kol", "bem"][side], letter(n / 10), letter(n % 10), if n.is_multiple_of(3) { "." } else { "" })
}

fn arabic(text: &str) -> String {
    const LETTERS: [(&str, &str); 2] = [("abcdefghijklmo", "ابجدذرزسشطكلمو"), (".", ".")];
    let of = |c: char| LETTERS.iter().find_map(|(from, to)| to.chars().nth(from.chars().position(|known| known == c)?));
    text.chars().map(|c| of(c).unwrap_or(c)).collect()
}

/// As its side says it.
fn word(side: usize, n: usize) -> String {
    if side == ME { plain(side, n) } else { arabic(&plain(side, n)) }
}

/// Its translation for the other side.
fn translated(side: usize, n: usize) -> String {
    if side == ME { arabic(&plain(side, n)) } else { plain(side, n) }
}

/// The translation of these words of a line, whoever said them.
fn of_line(text: &str) -> String {
    let words = [ME, THEM].into_iter().flat_map(|side| (1..100).map(move |n| (word(side, n), translated(side, n)))).collect::<BTreeMap<_, _>>();
    text.split_whitespace().map(|word| words.get(word).cloned().unwrap_or_else(|| "?".into())).collect::<Vec<_>>().join(" ")
}

/// When it was said: a sentence every 1.6 seconds, the first one after a second.
fn said_at(n: usize) -> u64 {
    1_000 + (n as u64 - 1) / 3 * 1_600 + (n as u64 - 1) % 3 * 300
}

/// What a message of the engine says, its words by their numbers.
#[derive(Clone, Copy)]
enum Say {
    /// Words that may still change.
    Guess(usize, usize),
    /// Words that the engine changes later.
    Wrong(usize, usize),
    /// Settled words.
    Fixed(usize, usize),
    /// The translation of these words, settled.
    Ours(usize, usize),
    /// The same without the full stop at its end.
    OursOpen(usize, usize),
    /// The line is over.
    Stop,
    /// Words of the other side: the loudspeaker is heard.
    Echo(usize, usize),
}
use Say::{Echo, Fixed, Guess, Ours, OursOpen, Stop, Wrong};

#[derive(Clone)]
enum Act {
    Hear(usize, u64, String),
    /// The sound of a side goes to the next stream from here on.
    Move(usize),
    /// A stream is over.
    Over(usize, u64),
    Call(Value),
    /// The recording stands still, or goes on.
    Stands(bool),
    Translated { line_id: String, text: String, again: bool },
}

struct Story {
    name: &'static str,
    acts: Vec<(u64, Act)>,
    /// The words that each side said, by their numbers.
    said: [Vec<usize>; 2],
    /// These sentences (by their first word) must have the translation of their own stream, also when no relay is there.
    own: [Vec<usize>; 2],
    engine: Engine,
    /// Where each stream of a side began.
    bases: [Vec<u64>; 2],
    /// Everything is over by then.
    until: u64,
    /// The engine says which language a word is in.
    is_named: bool,
    /// The language of the first side in the test, up to a word.
    first_lang: Option<(usize, usize, &'static str)>,
}

impl Story {
    fn new(name: &'static str, engine: Engine) -> Self {
        Self { name, acts: vec![], said: [vec![], vec![]], own: [vec![], vec![]], engine, bases: [vec![0], vec![0]], until: 60_000, is_named: true, first_lang: None }
    }

    fn hear(&mut self, at: u64, side: usize, run: u64, says: &[Say]) {
        let base = self.bases[side][run as usize];
        if self.engine == Engine::ElevenLabs {
            let words = says.iter().filter_map(|say| match *say {
                Guess(from, to) | Fixed(from, to) => Some((from..=to).map(|n| word(side, n)).collect::<Vec<_>>().join(" ")),
                _ => None,
            });
            let text = words.collect::<Vec<_>>().join(" ");
            let kind = if says.iter().any(|say| matches!(say, Stop)) { "committed_transcript" } else { "partial_transcript" };
            self.acts.push((at, Act::Hear(side, run, json!({"message_type": kind, "text": text}).to_string())));
            return;
        }
        let mut tokens = Vec::new();
        for say in says {
            let original = |n: usize, text: String, is_final: bool| {
                let from = said_at(n).saturating_sub(base);
                let mut token = json!({"text": format!(" {text}"), "start_ms": from, "end_ms": from + 250, "is_final": is_final, "confidence": 0.99, "translation_status": "original"});
                if self.is_named {
                    token["language"] = (["en", "ar"][side]).into();
                }
                token
            };
            let ours = |n: usize, text: String| json!({"text": format!(" {text}"), "is_final": true, "translation_status": "translation", "language": (["ar", "en"][side]), "n": n});
            match *say {
                Guess(from, to) => tokens.extend((from..=to).map(|n| original(n, word(side, n), false))),
                Wrong(from, to) => tokens.extend((from..=to).map(|n| original(n, "hmmm".into(), false))),
                Fixed(from, to) => tokens.extend((from..=to).map(|n| original(n, word(side, n), true))),
                Echo(from, to) => tokens.extend((from..=to).map(|n| original(n, word(1 - side, n), true))),
                Ours(from, to) => tokens.extend((from..=to).map(|n| ours(n, translated(side, n)))),
                OursOpen(from, to) => tokens.extend((from..=to).map(|n| ours(n, translated(side, n).replace('.', "")))),
                Stop => tokens.push(json!({"text": "<end>", "is_final": true})),
            }
        }
        self.acts.push((at, Act::Hear(side, run, json!({"tokens": tokens}).to_string())));
    }

    /// The sound of `side` goes to its next stream; `at`: also where the recording is then.
    fn moves(&mut self, at: u64, side: usize) {
        self.bases[side].push(at);
        self.acts.push((at, Act::Move(side)));
    }

    fn over(&mut self, at: u64, side: usize, run: u64) {
        self.acts.push((at, Act::Over(side, run)));
    }

    /// Our user pauses the recording from `from` to `to`.
    fn pause(&mut self, from: u64, to: u64) {
        self.acts.push((from, Act::Call(json!({"state": "paused"}))));
        self.acts.push((from, Act::Stands(true)));
        self.acts.push((to, Act::Stands(false)));
        self.acts.push((to, Act::Call(json!({"state": "live"}))));
    }

    /// No stream reaches us from `from` to `to`; the recording goes on.
    fn broken(&mut self, from: u64, to: u64) {
        self.acts.push((from, Act::Call(json!({"captions": "reconnecting"}))));
        self.acts.push((to, Act::Call(json!({"captions": "on"}))));
    }
}

/// A line as its readers have it now.
struct Shown {
    line: Value,
}

impl Shown {
    fn text(&self) -> &str {
        self.line["shown"]["text"].as_str().unwrap_or("")
    }

    fn translation(&self) -> &str {
        self.line["translation"]["text"].as_str().unwrap_or("")
    }
}

struct Play {
    ear: FirstEar,
    keeper: Keeper,
    lines: BTreeMap<String, Shown>,
    acts: VecDeque<(u64, Act)>,
    relay: bool,
    ms: u64,
    /// Since when the recording stands, and how long it stood before.
    stands: Option<u64>,
    stood: u64,
    runs: [u64; 2],
    bases: [Vec<u64>; 2],
    wrong: Vec<String>,
}

impl Play {
    fn new(story: &Story, relay: bool) -> Self {
        let state = json!({"contract": "1.11.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-22T11:00:00+03:00", "level": "needed",
            "sides": {"me": {"lang": "en"}, "them": {"lang": "ar"}}});
        let (keeper, _) = Keeper::new("c_1", Now { steady_ms: 0, rec_ms: 0 }, serde_json::from_value(state).unwrap(), Settings { hear_all_of_me: false });
        let mut ear = FirstEar::new(false);
        for channel in CHANNELS {
            for run in 0..RUNS {
                ear.opened(channel, run, story.engine);
            }
        }
        let mut acts = story.acts.clone();
        acts.sort_by_key(|(at, _)| *at);
        let mut play = Self { ear, keeper, lines: BTreeMap::new(), acts: acts.into(), relay, ms: 0, stands: None, stood: 0, runs: [0, 0], bases: story.bases.clone(), wrong: vec![] };
        play.record(Input::Relay(if relay { Relay::On } else { Relay::Away }));
        play
    }

    fn now(&self) -> Now {
        Now { steady_ms: self.ms, rec_ms: self.stands.unwrap_or(self.ms) - self.stood }
    }

    fn run(&mut self, until: u64) {
        loop {
            let act = self.acts.front().map(|(at, _)| *at);
            let next = [act, self.ear.due(), self.keeper.next_ms()].into_iter().flatten().min().filter(|at| *at <= until);
            let Some(next) = next else { return };
            self.ms = next.max(self.ms);
            let told = self.ear.tick(self.now());
            self.records(told);
            let out = self.keeper.tick(self.now());
            self.read(out);
            if act.is_some_and(|at| at <= self.ms) && let Some((_, act)) = self.acts.pop_front() {
                self.does(act);
            } else if self.ear.due().into_iter().chain(self.keeper.next_ms()).any(|due| due <= self.ms) {
                self.ms += 1;
            }
        }
    }

    fn does(&mut self, act: Act) {
        let now = self.now();
        let told = match act {
            Act::Hear(side, run, raw) => self.ear.heard(CHANNELS[side], run, self.bases[side][run as usize], now, &raw),
            Act::Move(side) => {
                self.runs[side] += 1;
                self.ear.moved(CHANNELS[side], self.runs[side] - 1, self.runs[side], now)
            }
            Act::Over(side, run) => self.ear.ended(CHANNELS[side], run, false, now),
            Act::Call(news) => vec![serde_json::from_value(json!({"in": "call", "data": news})).unwrap()],
            Act::Stands(true) => {
                self.stands = Some(self.ms);
                vec![]
            }
            Act::Stands(false) => {
                self.stood += self.ms - self.stands.take().unwrap();
                vec![]
            }
            Act::Translated { line_id, text, again } => {
                let data = json!({"line_id": line_id, "made_from": text, "text": of_line(&text), "again": again});
                vec![serde_json::from_value(json!({"in": "translation", "data": data})).unwrap()]
            }
        };
        self.records(told);
    }

    fn records(&mut self, told: Vec<Input>) {
        for input in told {
            self.record(input);
        }
    }

    fn record(&mut self, input: Input) {
        let out = self.keeper.take(self.now(), input);
        self.read(out);
    }

    fn read(&mut self, outs: Vec<Out>) {
        for out in outs {
            match out {
                Out::Send(message) => {
                    let message: Value = serde_json::from_str(&message.json).unwrap();
                    if message["type"] == "line.gone" {
                        self.lines.remove(message["data"]["line_id"].as_str().unwrap());
                    }
                    let line = &message["data"]["line"];
                    if let Some(id) = line["id"].as_str() {
                        let shown = Shown { line: line.clone() };
                        self.look(&shown);
                        self.lines.insert(id.to_string(), shown);
                    }
                }
                Out::Do(Job::Translate(job)) if self.relay => {
                    let at = self.ms + 700;
                    let place = self.acts.iter().position(|(due, _)| *due > at).unwrap_or(self.acts.len());
                    self.acts.insert(place, (at, Act::Translated { line_id: job.line_id, text: job.text, again: job.again }));
                }
                Out::Do(_) => {}
            }
        }
    }

    /// What a reader sees now: each translated word is the translation of a word that stands in this line, in its order.
    fn look(&mut self, shown: &Shown) {
        let bare = |word: &str| word.trim_end_matches('.').to_string();
        let whole = of_line(shown.text());
        let mut said = whole.split(' ').map(bare);
        let mut last = None;
        let is_its = shown.translation().split_whitespace().all(|ours| {
            last = said.by_ref().find(|word| *word == bare(ours));
            last.is_some()
        });
        if !is_its {
            self.wrong.push(format!("at {}: '{}' stands under '{}'", self.ms, shown.translation(), shown.text()));
        }
    }

    /// What is saved: the lines of a side in the order of their beginnings.
    fn saved(&self, side: usize) -> Vec<&Shown> {
        let mut lines: Vec<&Shown> = self.lines.values().filter(|shown| shown.line["side"] == NAMES[side]).collect();
        lines.sort_by_key(|shown| (shown.line["start_ms"].as_u64(), shown.line["n"].as_u64()));
        lines
    }
}

/// Everything that is wrong when `story` is played.
fn faults(story: &Story, relay: bool) -> Vec<String> {
    let mut play = Play::new(story, relay);
    play.run(story.until);
    let mut wrong = std::mem::take(&mut play.wrong);
    wrong.dedup();
    for side in [ME, THEM] {
        let lines = play.saved(side);
        let words: Vec<&str> = lines.iter().flat_map(|shown| shown.text().split(' ')).collect();
        let wanted: Vec<String> = story.said[side].iter().map(|n| word(side, *n)).collect();
        if words != wanted {
            wrong.push(format!("{} said '{}', and the call has {:?}", NAMES[side], wanted.join(" "), lines.iter().map(|shown| shown.text()).collect::<Vec<_>>()));
        }
        for shown in &lines {
            let whole = of_line(shown.text());
            // A full stop may be missing in a translation.
            let bare = |text: &str| text.replace('.', "");
            if relay && bare(shown.translation()) != bare(&whole) {
                wrong.push(format!("the relay is there, and '{}' has '{}'", shown.text(), shown.translation()));
            }
        }
        for first in &story.own[side] {
            let sentence = |say: fn(usize, usize) -> String| (*first..first + 3).map(|n| say(side, n)).collect::<Vec<_>>().join(" ");
            if !lines.iter().any(|shown| shown.text().contains(&sentence(word)) && shown.translation().contains(&sentence(translated))) {
                wrong.push(format!("'{}' has no translation of its own stream", sentence(word)));
            }
        }
        if let Some((of, to, lang)) = story.first_lang.filter(|(of, ..)| *of == side) {
            for shown in &lines {
                let is_first = (1..=to).any(|n| shown.text().contains(word(of, n).trim_end_matches('.')));
                // What its own words say comes first.
                let has = shown.line["lang"].as_str().or(shown.line["side_lang"].as_str());
                if (has == Some(lang)) != (is_first || story.is_named) {
                    wrong.push(format!("'{}' was said while the side spoke {lang}: {is_first}, and it has {has:?}", shown.text()));
                }
            }
        }
    }
    wrong
}

/// `s`: the side it happens on, `o`: the other one.
fn stories(s: usize) -> Vec<Story> {
    let o = 1 - s;
    let mut all = Vec::new();
    let mut story = |name: &'static str, engine: Engine, tells: &dyn Fn(&mut Story)| {
        let mut story = Story::new(name, engine);
        tells(&mut story);
        all.push(story);
    };
    let soniox = Engine::Soniox;

    story("an ordinary change of stream", soniox, &|t| {
        (t.said[s], t.own[s]) = ((1..=6).collect(), vec![1, 4]);
        t.hear(1_500, s, 0, &[Guess(1, 1)]);
        t.moves(2_000, s);
        t.hear(2_300, s, 0, &[Fixed(1, 3), Ours(1, 3), Stop]);
        t.over(2_400, s, 0);
        t.hear(3_200, s, 1, &[Guess(4, 5)]);
        t.hear(3_700, s, 1, &[Fixed(4, 6), Ours(4, 6), Stop]);
    });
    story("a change of stream in the middle of a sentence", soniox, &|t| {
        (t.said[s], t.own[s]) = ((1..=6).collect(), vec![1, 4]);
        t.hear(1_500, s, 0, &[Guess(1, 2)]);
        t.moves(1_580, s);
        t.hear(2_100, s, 0, &[Fixed(1, 2), Ours(1, 2), Stop]);
        t.over(2_200, s, 0);
        t.hear(2_300, s, 1, &[Fixed(3, 3), Ours(3, 3), Stop]);
        t.hear(3_700, s, 1, &[Fixed(4, 6), Ours(4, 6), Stop]);
    });
    for first in [3_200, 3_700] {
        story("the last sentence comes late, the next one is being said", soniox, &|t| {
            (t.said[s], t.own[s]) = ((1..=6).collect(), vec![1, 4]);
            t.hear(1_500, s, 0, &[Wrong(1, 2)]);
            t.moves(2_000, s);
            t.hear(first, s, 1, &[Guess(4, 5)]);
            t.hear(6_500, s, 0, &[Fixed(1, 3), Ours(1, 3), Stop]);
            t.over(6_600, s, 0);
            t.hear(7_000, s, 1, &[Fixed(4, 6), Ours(4, 6), Stop]);
        });
    }
    story("the last two sentences come late", soniox, &|t| {
        (t.said[s], t.own[s]) = ((1..=9).collect(), vec![1, 4, 7]);
        t.hear(1_500, s, 0, &[Wrong(1, 2)]);
        t.moves(3_600, s);
        t.hear(4_800, s, 1, &[Guess(7, 8)]);
        t.hear(8_000, s, 0, &[Fixed(1, 3), Ours(1, 3), Stop, Fixed(4, 6), Ours(4, 6), Stop]);
        t.over(8_100, s, 0);
        t.hear(8_500, s, 1, &[Fixed(7, 9), Ours(7, 9), Stop]);
    });
    for first in [3_200, 3_700] {
        story("the last sentence comes late in a pause, and the next one goes on after it", soniox, &|t| {
            (t.said[s], t.own[s]) = ((1..=6).collect(), vec![1]);
            t.hear(1_500, s, 0, &[Wrong(1, 2)]);
            t.moves(2_000, s);
            t.hear(first, s, 1, &[Guess(4, 5)]);
            t.pause(3_900, 7_900);
            t.hear(6_500, s, 0, &[Fixed(1, 3), Ours(1, 3), Stop]);
            t.over(6_600, s, 0);
            t.hear(8_500, s, 1, &[Guess(4, 6)]);
            t.hear(9_000, s, 1, &[Fixed(4, 6), Ours(4, 6), Stop]);
        });
    }
    for first in [3_200, 3_700] {
        story("the last sentence comes late in a break of the captions", soniox, &|t| {
            (t.said[s], t.own[s]) = ((1..=6).collect(), vec![1]);
            t.hear(1_500, s, 0, &[Wrong(1, 2)]);
            t.moves(2_000, s);
            t.hear(first, s, 1, &[Guess(4, 5)]);
            t.broken(3_900, 7_900);
            t.hear(6_500, s, 0, &[Fixed(1, 3), Ours(1, 3), Stop]);
            t.over(6_600, s, 0);
            t.hear(8_500, s, 1, &[Guess(4, 6)]);
            t.hear(9_000, s, 1, &[Fixed(4, 6), Ours(4, 6), Stop]);
        });
    }
    for is_whole in [true, false] {
        story("the last sentence comes late between the two halves that a pause made of the next one", soniox, &|t| {
            (t.said[s], t.own[s]) = ((1..=6).collect(), vec![1]);
            t.hear(1_500, s, 0, &[Wrong(1, 2)]);
            t.moves(2_000, s);
            t.hear(3_700, s, 1, &[Guess(4, 5)]);
            t.pause(6_700, 11_000);
            t.hear(9_000, s, 0, &[Fixed(1, 3), Ours(1, 3), Stop]);
            t.over(9_100, s, 0);
            if is_whole {
                t.hear(11_600, s, 1, &[Fixed(4, 6), Ours(4, 6), Stop]);
            } else {
                t.hear(11_300, s, 1, &[Guess(4, 6)]);
                t.hear(11_600, s, 1, &[Fixed(4, 6), Stop]);
                t.hear(12_100, s, 1, &[Ours(4, 6)]);
            }
        });
    }
    story("the same with two late sentences", soniox, &|t| {
        (t.said[s], t.own[s]) = ((1..=9).collect(), vec![1, 4]);
        t.hear(1_500, s, 0, &[Wrong(1, 2)]);
        t.moves(3_600, s);
        t.hear(5_300, s, 1, &[Guess(7, 8)]);
        t.pause(8_300, 13_000);
        t.hear(11_000, s, 0, &[Fixed(1, 3), Ours(1, 3), Stop]);
        t.hear(11_200, s, 0, &[Fixed(4, 6), Ours(4, 6), Stop]);
        t.over(11_300, s, 0);
        t.hear(13_600, s, 1, &[Fixed(7, 9), Stop]);
        t.hear(14_100, s, 1, &[Ours(7, 9)]);
    });
    story("the words that a pause cut were heard wrong", soniox, &|t| {
        (t.said[s], t.own[s]) = ((1..=3).collect(), vec![1]);
        t.hear(1_700, s, 0, &[Wrong(1, 2)]);
        t.pause(1_860, 6_000);
        t.hear(6_500, s, 0, &[Fixed(1, 3), Ours(1, 3), Stop]);
    });
    story("the first half of a sentence comes late", soniox, &|t| {
        t.said[s] = (1..=6).collect();
        t.hear(1_500, s, 0, &[Guess(1, 1)]);
        t.moves(1_580, s);
        t.hear(2_300, s, 1, &[Guess(3, 3)]);
        t.hear(3_200, s, 1, &[Guess(3, 5)]);
        t.hear(6_500, s, 0, &[Fixed(1, 2), Ours(1, 2), Stop]);
        t.over(6_600, s, 0);
        t.hear(9_000, s, 1, &[Fixed(3, 6), Ours(3, 6), Stop]);
    });
    story("the first half of a sentence comes late in a pause", soniox, &|t| {
        t.said[s] = (1..=6).collect();
        t.hear(1_500, s, 0, &[Guess(1, 1)]);
        t.moves(1_580, s);
        t.hear(2_300, s, 1, &[Guess(3, 3)]);
        t.hear(3_200, s, 1, &[Guess(3, 5)]);
        t.pause(3_300, 7_900);
        t.hear(6_500, s, 0, &[Fixed(1, 2), Ours(1, 2), Stop]);
        t.over(6_600, s, 0);
        t.hear(8_500, s, 1, &[Guess(3, 6)]);
        t.hear(9_000, s, 1, &[Fixed(3, 6), Ours(3, 6), Stop]);
    });
    story("a translation comes after the change of stream, and the other side has a line with the same number", soniox, &|t| {
        (t.said[s], t.own[s]) = ((1..=6).collect(), vec![1, 4]);
        (t.said[o], t.own[o]) = (vec![1, 2, 3], vec![1]);
        t.hear(1_950, s, 0, &[Fixed(1, 3), Stop]);
        t.moves(2_000, s);
        t.hear(2_200, o, 0, &[Fixed(1, 3), Stop]);
        t.hear(4_600, s, 0, &[Ours(1, 3)]);
        t.hear(4_700, o, 0, &[Ours(1, 3)]);
        t.hear(4_900, s, 1, &[Fixed(4, 6), Ours(4, 6), Stop]);
        t.over(5_000, s, 0);
    });
    story("the translation of a whole line, and its second half was said after a pause", soniox, &|t| {
        t.said[s] = vec![1, 2, 3];
        t.hear(1_700, s, 0, &[Guess(1, 2)]);
        t.pause(1_860, 6_000);
        t.hear(6_500, s, 0, &[Fixed(1, 3), Stop]);
        t.hear(7_000, s, 0, &[Ours(1, 3)]);
    });
    story("the same, and a late sentence came between the halves", soniox, &|t| {
        t.said[s] = (1..=6).collect();
        t.hear(1_500, s, 0, &[Wrong(1, 2)]);
        t.moves(2_000, s);
        t.hear(3_200, s, 1, &[Guess(4, 5)]);
        t.hear(3_250, s, 0, &[Fixed(1, 3), Ours(1, 3), Stop]);
        t.pause(3_460, 7_900);
        t.hear(8_500, s, 1, &[Fixed(4, 6), Stop]);
        t.hear(9_000, s, 1, &[Ours(4, 6)]);
    });
    story("the engine leaves out a line and the next one comes at once", soniox, &|t| {
        t.said[s] = (1..=6).collect();
        t.hear(2_000, s, 0, &[Fixed(1, 3), Stop]);
        t.hear(2_900, s, 0, &[Fixed(4, 4), Ours(4, 4)]);
        t.hear(3_700, s, 0, &[Fixed(5, 6), Ours(5, 6), Stop]);
    });
    story("a translation without its full stop, and the next one comes at once", soniox, &|t| {
        t.said[s] = (1..=6).collect();
        t.hear(2_000, s, 0, &[Fixed(1, 3), OursOpen(1, 3), Stop]);
        t.hear(2_900, s, 0, &[Fixed(4, 4), Ours(4, 4)]);
        t.hear(3_700, s, 0, &[Fixed(5, 6), Ours(5, 6), Stop]);
    });
    story("a translation more than three seconds late", soniox, &|t| {
        t.said[s] = vec![1, 2, 3, 7, 8, 9];
        t.hear(1_300, s, 0, &[Guess(1, 1)]);
        t.hear(1_900, s, 0, &[Fixed(1, 3), Stop]);
        t.hear(5_000, s, 0, &[Fixed(7, 8), Ours(1, 3)]);
        t.hear(5_400, s, 0, &[Fixed(9, 9), Ours(7, 9), Stop]);
    });
    story("two quick changes, and both old streams end late", soniox, &|t| {
        t.said[s] = (1..=9).collect();
        t.hear(1_500, s, 0, &[Wrong(1, 2)]);
        t.moves(2_000, s);
        t.hear(3_200, s, 1, &[Wrong(4, 5)]);
        t.moves(3_600, s);
        t.hear(5_300, s, 2, &[Guess(7, 8)]);
        t.hear(6_400, s, 0, &[Fixed(1, 3), Ours(1, 3), Stop]);
        t.over(6_450, s, 0);
        t.hear(7_500, s, 1, &[Fixed(4, 6), Ours(4, 6), Stop]);
        t.over(7_550, s, 1);
        t.hear(8_000, s, 2, &[Fixed(7, 9), Ours(7, 9), Stop]);
    });
    story("two quick changes, and the second old stream ends first", soniox, &|t| {
        t.said[s] = (1..=9).collect();
        t.hear(1_500, s, 0, &[Wrong(1, 2)]);
        t.moves(2_000, s);
        t.hear(3_200, s, 1, &[Wrong(4, 5)]);
        t.moves(3_600, s);
        t.hear(5_300, s, 2, &[Guess(7, 8)]);
        t.hear(6_400, s, 1, &[Fixed(4, 6), Ours(4, 6), Stop]);
        t.over(6_450, s, 1);
        t.hear(7_500, s, 0, &[Fixed(1, 3), Ours(1, 3), Stop]);
        t.over(7_550, s, 0);
        t.hear(8_000, s, 2, &[Fixed(7, 9), Ours(7, 9), Stop]);
    });
    if s == ME {
        story("a late sentence is only the loudspeaker", soniox, &|t| {
            (t.said[s], t.said[o]) = (vec![4, 5, 6], vec![1, 2, 3]);
            t.hear(2_100, o, 0, &[Fixed(1, 3), Ours(1, 3), Stop]);
            t.moves(2_000, s);
            t.hear(3_700, s, 1, &[Fixed(4, 6), Ours(4, 6), Stop]);
            t.hear(6_500, s, 0, &[Echo(1, 3), Stop]);
            t.over(6_600, s, 0);
        });
        story("a line that a pause cut is only the loudspeaker, and a late sentence came between its halves", soniox, &|t| {
            (t.said[s], t.said[o]) = (vec![1, 2, 3], vec![4, 5, 6]);
            t.hear(1_500, s, 0, &[Wrong(1, 2)]);
            t.moves(2_000, s);
            t.hear(3_700, s, 1, &[Echo(4, 5)]);
            t.pause(6_700, 11_000);
            t.hear(9_000, s, 0, &[Fixed(1, 3), Ours(1, 3), Stop]);
            t.over(9_100, s, 0);
            t.hear(11_300, o, 0, &[Fixed(4, 6), Ours(4, 6), Stop]);
            t.hear(11_600, s, 1, &[Echo(6, 6), Stop]);
        });
    }
    story("an engine without times, the last sentence comes late", Engine::ElevenLabs, &|t| {
        t.said[s] = (1..=6).collect();
        t.hear(1_500, s, 0, &[Guess(1, 2)]);
        t.moves(2_000, s);
        t.hear(3_200, s, 1, &[Guess(4, 5)]);
        t.hear(6_500, s, 0, &[Fixed(1, 3), Stop]);
        t.over(6_600, s, 0);
        t.hear(6_800, s, 1, &[Guess(4, 6)]);
        t.hear(7_000, s, 1, &[Fixed(4, 6), Stop]);
    });
    story("an engine without times that had said nothing yet", Engine::ElevenLabs, &|t| {
        t.said[s] = (1..=6).collect();
        t.moves(2_000, s);
        t.hear(3_200, s, 1, &[Guess(4, 5)]);
        t.hear(6_500, s, 0, &[Fixed(1, 3), Stop]);
        t.over(6_600, s, 0);
        t.hear(7_000, s, 1, &[Fixed(4, 6), Stop]);
    });
    for is_named in [true, false] {
        story("the call is in a third language by then, and three sentences come late", soniox, &|t| {
            t.is_named = is_named;
            t.said[s] = (1..=12).collect();
            t.first_lang = Some((s, 9, ["en", "ar"][s]));
            t.hear(1_500, s, 0, &[Wrong(1, 2)]);
            t.acts.push((5_250, Act::Call(if s == ME { json!({"sides": {"me": {"lang": "ur"}, "them": {"lang": "ar"}}}) } else { json!({"sides": {"me": {"lang": "en"}, "them": {"lang": "ur"}}}) })));
            t.moves(5_300, s);
            t.hear(6_400, s, 1, &[Guess(10, 11)]);
            t.hear(9_000, s, 0, &[Fixed(1, 3), Ours(1, 3), Stop, Fixed(4, 6), Ours(4, 6), Stop, Fixed(7, 9), Ours(7, 9), Stop]);
            t.over(9_100, s, 0);
            t.hear(9_500, s, 1, &[Fixed(10, 12), Ours(10, 12), Stop]);
        });
    }
    all
}

#[test]
fn every_word_stands_once_at_its_place_and_every_translation_under_its_own_words() {
    let mut wrong = Vec::new();
    let mut played = 0;
    for side in [THEM, ME] {
        for story in stories(side) {
            for relay in [false, true] {
                played += 1;
                for fault in faults(&story, relay) {
                    wrong.push(format!("{} ({}, relay {relay}): {fault}", story.name, NAMES[side]));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{} things are wrong in {played} calls:\n{}", wrong.len(), wrong.join("\n"));
}

/// Known, and not right: the hand-over joins a late half to the words after it before anybody asks whether it is an echo, and as one turn
/// they are none. To tell them apart the ear has to know how loud both sides were when the half was said, and it only knows how loud they
/// are now. When this fails because our user has only their own words, it belongs into the stories above.
#[test]
fn a_late_echo_that_is_joined_to_our_own_words_still_stands_with_them() {
    for first in [3_200, 3_700] {
        let mut story = Story::new("a late sentence is only the loudspeaker, and our own words are being said", Engine::Soniox);
        (story.said[ME], story.said[THEM]) = (vec![4, 5, 6], vec![1, 2, 3]);
        story.hear(2_100, THEM, 0, &[Fixed(1, 3), Ours(1, 3), Stop]);
        story.moves(2_000, ME);
        story.hear(first, ME, 1, &[Guess(4, 5)]);
        story.hear(6_500, ME, 0, &[Echo(1, 3), Stop]);
        story.over(6_600, ME, 0);
        story.hear(7_000, ME, 1, &[Fixed(4, 6), Ours(4, 6), Stop]);
        let theirs = (1..=3).map(|n| word(THEM, n)).collect::<Vec<_>>().join(" ");
        assert!(matches!(&faults(&story, false)[..], [only] if only.contains(&theirs)), "{first}: {:?}", faults(&story, false));
    }
}

struct Dice(u64);

impl Dice {
    /// From 0 up to `below`, without it.
    fn to(&mut self, below: u64) -> u64 {
        self.0 ^= self.0 << 13;
        self.0 ^= self.0 >> 7;
        self.0 ^= self.0 << 17;
        self.0 % below
    }

    fn one_in(&mut self, many: u64) -> bool {
        self.to(many) == 0
    }
}

/// A whole call in which everything happens at any moment: both sides speak, their streams change, last sentences and translations come
/// late or not at all, our user pauses, the captions break off.
fn invented(seed: u64, engine: Engine) -> Story {
    let mut dice = Dice(seed.wrapping_mul(0x9E37_79B9_7F4A_7C15) | 1);
    let mut story = Story::new("an invented call", engine);
    story.is_named = dice.one_in(2);
    let sentences = 8 + dice.to(20) as usize;
    let last = said_at(sentences * 3) + 250;
    // Where the recording stands, and for how long.
    let pauses: BTreeMap<u64, u64> = (0..dice.to(4)).map(|_| (1_500 + dice.to(last), 500 + dice.to(9_000))).collect();
    let real = |place: u64| place + pauses.iter().filter(|(at, _)| **at < place).map(|(_, long)| long).sum::<u64>();
    for (at, long) in &pauses {
        story.pause(real(*at), real(*at) + long);
    }
    let from = 2_000 + dice.to(last);
    if dice.one_in(3) && pauses.keys().all(|at| at.abs_diff(from) > 12_000) {
        story.broken(real(from), real(from) + 300 + dice.to(8_000));
    }
    for side in [ME, THEM] {
        story.said[side] = (1..=sentences * 3).collect();
        let is_quick = dice.one_in(3);
        let mut from = 0;
        for run in 0..RUNS - 1 {
            let long = if is_quick && dice.one_in(2) { 400 + dice.to(2_500) } else { 4_000 + dice.to(14_000) };
            let to = Some(from + long).filter(|to| to + 3_000 <= last);
            hears(&mut story, &mut dice, (side, run), (from, to), sentences, real);
            let Some(to) = to else { break };
            story.bases[side].push(to);
            story.acts.push((real(to), Act::Move(side)));
            from = to;
        }
    }
    story.until = real(last) + 60_000;
    story
}

/// What the stream `run` of a side says of its part of the call. `real`: when a place of the recording is.
fn hears(story: &mut Story, dice: &mut Dice, (side, run): (usize, u64), (from, to): (u64, Option<u64>), sentences: usize, real: impl Fn(u64) -> u64) {
    let is_mine = |n: &usize| said_at(*n) >= from && to.is_none_or(|to| said_at(*n) < to);
    // When its sound is over. What was not finished by then comes so much later.
    let over = to.map(&real);
    let mut late = over.map_or(0, |over| over + 100 + dice.to(6_000));
    let mut newest = 0;
    for first in (1..=sentences * 3).step_by(3) {
        let mine: Vec<usize> = (first..first + 3).filter(is_mine).collect();
        let (Some(a), Some(b)) = (mine.first().copied(), mine.last().copied()) else { continue };
        for n in a..=b {
            let at = newest.max(real(said_at(n) + 250) + 100 + dice.to(200));
            if over.is_none_or(|over| at < over) && !dice.one_in(3) {
                story.hear(at, side, run, &[if dice.one_in(3) { Wrong(a, n) } else { Guess(a, n) }]);
                newest = at;
            }
        }
        let at = newest.max(real(said_at(b) + 250) + 350 + dice.to(300));
        let is_in_time = over.is_none_or(|over| at < over);
        let at = if is_in_time { at } else { late };
        // Its translation comes with it, a moment later, without its full stop, or never.
        let ours = if dice.one_in(6) { OursOpen(a, b) } else { Ours(a, b) };
        match dice.to(8) {
            0 => story.hear(at, side, run, &[Fixed(a, b), Stop]),
            1 => {
                story.hear(at, side, run, &[Fixed(a, b), Stop]);
                story.hear(at + 60, side, run, &[ours]);
            }
            _ => story.hear(at, side, run, &[Fixed(a, b), ours, Stop]),
        }
        newest = at + 70;
        late = late.max(at + 80);
    }
    if to.is_some() {
        story.over(late.max(newest) + 50, side, run);
    }
}

/// The calls that are wrong, and in what.
fn wrong_calls((from, to): (u64, u64), engine: Engine) -> Vec<String> {
    let calls = (from..=to).flat_map(|seed| [(seed, false), (seed, true)]);
    let play = |(seed, relay)| Some((seed, relay, faults(&invented(seed, engine), relay))).filter(|(.., faults)| !faults.is_empty());
    calls.filter_map(play).map(|(seed, relay, faults)| format!("call {seed}, relay {relay}: {}", faults.join("\n    "))).collect()
}

#[test]
fn whole_invented_calls_have_every_word_once_and_no_translation_under_other_words() {
    // `CALLS=100-400` plays others.
    let calls = std::env::var("CALLS").ok().and_then(|calls| calls.split_once('-').and_then(|(from, to)| Some((from.parse().ok()?, to.parse().ok()?))));
    for (engine, few) in [(Engine::Soniox, (1, 25)), (Engine::ElevenLabs, (1, 15))] {
        let wrong = wrong_calls(calls.unwrap_or(few), engine);
        assert!(wrong.is_empty(), "{engine:?}: {} calls are wrong:\n{}", wrong.len(), wrong.join("\n"));
    }
}
