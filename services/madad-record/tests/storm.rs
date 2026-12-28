//! A thousand calls in bad weather. Each seed takes a small made-up call or a piece of a saved one and does to it what
//! happens on a bad day: answers are lost, repeated, late, in the wrong order or about old words; an ear breaks in the
//! middle of a word; a pause; the relay goes and comes back; another file; taps; unreadable text; a computer that sleeps.
//! Whatever comes in, what comes out must keep every rule of the contract, and nothing is open when the call ends.
//!
//! `cargo test --release storm` plays the seeds 0 to 999, and without `--release` 0 to 99. `MADAD_SEED=20261225000` begins
//! at another one, and `MADAD_STORMS=200` plays another number of them. The first line of the output says which. One seed alone
//! (`MADAD_SEED=17 MADAD_STORMS=1`) also prints everything that went in. A seed that fails is made as small as it goes; the
//! list holds times, kinds and ids, never words. With `MADAD_OUT` set, its inputs are written there for
//! `examples/record_call.rs`.

mod support;

use std::collections::{BTreeMap, BTreeSet};
use std::io::Write;
use std::sync::Mutex;
use std::sync::atomic::{AtomicU64, Ordering};
use std::time::{Duration, Instant};

use madad_record::Now;
use madad_record::input::{Break, FileNames, Gone, GoneReason, Input, Name, NotTranslated, OwnTranslation, Relay as Link, Translates, TranslatorIs, TranslatorState, WhyNot};
use madad_record::output::{Job, Message, Out};
use madad_record::record::{Line, Moment, Proof, Side};
use serde::Deserialize;
use serde_json::{Value, json};

use support::judge::Broken;
use support::made_up::{Others, a_calendar, a_week, any, fields, is_over, not_again};
use support::random::{Random, number};
use support::reader::Reader;
use support::run::{AsWritten, Begin, Fed, Played, Record, Relay, What, keeper, play, play_with};
use support::saved::{Envelope, Saved, all, keep, write, write_moves};
use support::unplay::{EAR_LINES, Ids, Script, unplay};

/// Stands before a text that is old on purpose, so that it stays old when the ids are fitted.
const OLD: char = '\u{1}';

/// So long after a break the line of that ear has ended for sure (2 s, section 6).
const ENDED_HERE: u64 = 2_000;

/// A call that weather can happen to.
#[derive(Clone)]
struct Source {
    script: Script,
    translations: BTreeMap<String, String>,
}

fn sources() -> Vec<Source> {
    let mut calls = all();
    for call in [include_str!("support/little-call.jsonl"), include_str!("support/written-call.jsonl")] {
        calls.push(Saved::read(call).expect("a saved call"));
    }
    let translations = |call: &Saved| {
        let lines = call.sent.iter().filter_map(|sent| Line::deserialize(sent.message.as_ref()?.data.get("line")?).ok());
        lines.filter_map(|line| Some((line.shown.text, line.translation?.text))).collect()
    };
    calls.iter().map(|call| Source { script: unplay(call), translations: translations(call) }).collect()
}

struct Storm {
    begin: Begin,
    /// In the order of `at`.
    moves: Vec<Fed>,
    ids: Ids,
    translations: BTreeMap<String, String>,
    random: Random,
    /// The relay sends text, as it does in the app.
    written: bool,
    /// Ear 1 begins to count its lines again after this moment.
    again: Option<(Side, u64)>,
    /// So many of a hundred lines have words without their times or without a confidence.
    less: u64,
    came: Vec<&'static str>,
}

type Weather = fn(&mut Storm);

const WEATHER: &[(&str, Weather)] = &[
    ("lost", Storm::lost),
    ("twice", Storm::twice),
    ("late", Storm::late),
    ("swapped", Storm::swapped),
    ("old words", Storm::old_words),
    ("ear breaks", Storm::ear_breaks),
    ("pause", Storm::pause),
    ("relay away", Storm::relay_away),
    ("another file", Storm::another_file),
    ("taps", Storm::taps),
    ("unreadable", Storm::unreadable),
    ("sleep", Storm::sleep),
    ("late ear 2", Storm::late_ear_2),
    ("hangs up", Storm::hangs_up),
    ("after the end", Storm::after_the_end),
    ("more ticks", Storm::more_ticks),
    ("late reader", Storm::late_reader),
    ("starts later", Storm::starts_later),
    ("own rules", Storm::own_rules),
    ("lost ends", Storm::lost_ends),
    ("counts again", Storm::counts_again),
    ("taken back", Storm::taken_back),
    ("own translation", Storm::own_translation),
    ("knows less", Storm::knows_less),
    ("later version", Storm::later_version),
    ("read back", Storm::read_back),
    ("other days", Storm::other_days),
    ("missed", Storm::missed),
    ("nobody", Storm::nobody),
    ("names of the file", Storm::names_of_the_file),
];

fn from_relay(what: &What) -> bool {
    use Input::*;
    let What::In(input) = what else { return false };
    matches!(
        input,
        Settled(_) | Fact(_) | NotHeardAgain(_) | Translation(_) | NotTranslated(_) | Card(_) | CardGone(_) | Say(_) | SayGone(_) | Agreed(_)
    )
}

/// The line ear 1 is writing with this input.
fn spoken(what: &What) -> Option<(Side, u64)> {
    match what {
        What::In(Input::Words(one)) => Some((one.side, one.start_ms)),
        What::In(Input::End(one)) => Some((one.side, one.start_ms)),
        _ => None,
    }
}

/// The line that is written down under this number of ear 1.
fn id_of(side: Side, ear_line: u64) -> String {
    let name = match side {
        Side::Me => "me",
        Side::Them => "them",
        _ => "both",
    };
    format!("{name}-{}", ear_line / EAR_LINES)
}

fn call(value: Value) -> What {
    What::In(Input::Call(fields(value)))
}

/// How the call of a seed is made.
type Make = fn(u64, &[Source]) -> Storm;

impl Storm {
    /// The call of this seed, and a model translates every line in it, now and then only for a while.
    fn with_a_model(seed: u64, sources: &[Source]) -> Self {
        let mut storm = Storm::new(seed, sources);
        // Its own die: without the model every seed stays the call that it was.
        let mut die = Random::new(seed ^ 0xe7e2_11e5);
        // A slower model gets more time, and most servers say nothing about it.
        let within_ms = *die.one_of(&[None, None, Some(2_000), Some(3_000), Some(800)]);
        storm.put(0, What::In(Input::Translates(Translates { every_line: true, within_ms })));
        if die.chance(30) {
            let end = storm.moves.iter().map(|one| one.at).max().unwrap_or(0);
            let off = die.from(0, end);
            storm.put(off, What::In(Input::Translates(Translates { every_line: false, within_ms: None })));
            storm.put(die.from(off, end), What::In(Input::Translates(Translates { every_line: true, within_ms })));
        }
        storm.sort();
        storm
    }

    /// The call of this seed, and the money of the first translator ends and comes back, in any order and more than once.
    fn with_a_translator_that_comes_back(seed: u64, sources: &[Source]) -> Self {
        let mut storm = Storm::new(seed, sources);
        let mut die = Random::new(seed ^ 0x7a_b4c4);
        let end = storm.moves.iter().map(|one| one.at).max().unwrap_or(0);
        for _ in 0..die.from(1, 12) {
            let state = *die.one_of(&[TranslatorState::UsedUp, TranslatorState::On]);
            storm.put(die.from(0, end), What::In(Input::Translator(TranslatorIs { state })));
        }
        storm.sort();
        storm
    }

    fn new(seed: u64, sources: &[Source]) -> Self {
        let mut random = Random::new(seed ^ 0x57_0a11);
        let (script, translations) = match random.from(0, 9) {
            0..=5 => any(seed),
            6 => {
                let little = sources.last().expect("the little call");
                (little.script.clone(), little.translations.clone())
            }
            more => {
                let Source { mut script, translations } = random.one_of(sources).clone();
                // The whole call now and then, mostly a few lines of it.
                if more < 9 || random.chance(70) {
                    a_piece(&mut script, &mut random);
                }
                (script, translations)
            }
        };
        let Script { mut begin, moves, mut ids, .. } = script;
        begin.hear_all_of_me = random.chance(70);
        ids.follows = random.chance(60);
        begin.doubts_models = random.chance(50);
        let written = random.chance(40);
        let mut storm = Storm { begin, moves, ids, translations, random, written, again: None, less: 0, came: Vec::new() };
        let mut left: Vec<&(&str, Weather)> = WEATHER.iter().collect();
        // A rule of our user must stay secret in every other kind of weather, so it comes often.
        if storm.random.chance(30) {
            left.retain(|weather| weather.0 != "own rules");
            storm.own_rules();
            storm.sort();
            storm.came.push("own rules");
        }
        for _ in 0..storm.random.from(1, 6) {
            let k = storm.random.from(0, left.len() as u64 - 1) as usize;
            let (name, weather) = left.remove(k);
            weather(&mut storm);
            storm.sort();
            storm.came.push(name);
        }
        storm.numbers();
        storm.words_without();
        storm.walls();
        storm
    }

    fn play(&self) -> Played {
        self.play_with(keeper)
    }

    fn play_with<R: Record>(&self, new: impl FnOnce(&Begin, Now) -> (R, Vec<Out>)) -> Played {
        // The same taps and answers with and without a model for every line.
        let count = self.moves.iter().filter(|one| !matches!(one.what, What::In(Input::Translates(_)))).count();
        let others = Others::new(self.ids.clone(), self.translations.clone(), count as u64, &self.begin.call);
        play_with(new, &self.begin, &self.moves, &mut BadDay { others, away: false, written: self.written })
    }

    fn sort(&mut self) {
        self.moves.sort_by_key(|one| one.at);
    }

    fn put(&mut self, at: u64, what: What) {
        self.moves.push(Fed { at, what });
    }

    fn states(&self) -> impl Iterator<Item = (u64, Moment)> + '_ {
        self.moves.iter().filter_map(|one| {
            let What::In(Input::Call(fields)) = &one.what else { return None };
            Some((one.at, Moment::deserialize(fields.get("state")?).ok()?))
        })
    }

    fn live(&self, at: u64) -> bool {
        self.states().take_while(|state| state.0 <= at).last().is_none_or(|state| state.1 == Moment::Live)
    }

    /// From when to when the recording stands still.
    fn stands(&self) -> Vec<(u64, u64)> {
        let mut found: Vec<(u64, u64)> = Vec::new();
        for (at, state) in self.states() {
            let open = found.last_mut().filter(|last| last.1 == u64::MAX);
            match (state, open) {
                (Moment::Live | Moment::Before, Some(last)) => last.1 = at,
                (Moment::Paused | Moment::After | Moment::Ended, None) => found.push((at, u64::MAX)),
                _ => {}
            }
        }
        found
    }

    /// The place of the recording at this time, and the time when it was at a place.
    fn place(&self, at: u64) -> u64 {
        at - self.stands().iter().filter(|stop| stop.0 < at).map(|stop| stop.1.min(at) - stop.0).sum::<u64>()
    }

    fn when(&self, place: u64) -> u64 {
        self.stands().iter().fold(place, |at, stop| if stop.0 < at && stop.1 < u64::MAX { at + stop.1 - stop.0 } else { at })
    }

    /// Some time in the call while the sound goes on, near something that happens.
    fn moment(&mut self) -> Option<u64> {
        let near: Vec<u64> = self.moves.iter().filter(|one| one.at > 0 && self.live(one.at)).map(|one| one.at).collect();
        if near.is_empty() {
            return None;
        }
        let at = *self.random.one_of(&near) + self.random.from(0, 700);
        self.live(at).then_some(at)
    }

    /// The lines an input is about.
    fn about(&self, what: &What) -> Vec<String> {
        let of = |id: &str| vec![id.to_string()];
        match what {
            What::In(Input::Settled(one)) => of(&one.line_id),
            What::In(Input::Fact(one)) => of(&one.line_id),
            What::In(Input::NotHeardAgain(one)) => of(&one.line_id),
            What::In(Input::Translation(one)) => of(&one.line_id),
            What::In(Input::NotTranslated(one)) => of(&one.line_id),
            What::In(Input::Card(one)) => one.made_from.iter().map(|from| from.line_id.clone()).collect(),
            What::In(Input::Say(one)) => one.made_from.iter().map(|from| from.line_id.clone()).collect(),
            What::In(Input::Agreed(one)) => one.made_from.iter().map(|from| from.line_id.clone()).collect(),
            What::In(Input::Gone(one)) => vec![id_of(one.side, one.ear_line)],
            What::In(Input::OwnTranslation(one)) => vec![id_of(one.side, one.ear_line)],
            What::Strange(input, _) => self.about(&What::In(input.clone())),
            What::In(Input::Command(one)) => one.data.get("line_id").and_then(Value::as_str).map(of).unwrap_or_default(),
            _ => {
                let Some(line) = spoken(what) else { return Vec::new() };
                self.ids.lines.iter().filter(|(_, known)| **known == line).map(|(id, _)| id.clone()).collect()
            }
        }
    }

    /// The end of a line: when it comes in, and its place.
    fn end_of(&self, id: &str) -> Option<(u64, u64)> {
        let line = self.ids.lines.get(id)?;
        self.moves.iter().find_map(|one| match &one.what {
            What::In(Input::End(end)) if (end.side, end.start_ms) == *line => Some((one.at, end.end_ms)),
            _ => None,
        })
    }

    /// The time of day follows the steady clock, whatever was moved.
    fn walls(&mut self) {
        let wall = self.begin.state.wall.clone();
        let number = |from: usize| wall[from..from + 2].parse::<u64>().expect("a time of day");
        let begin = number(11) * 3600 + number(14) * 60 + number(17);
        let mut slept = 0;
        for one in &mut self.moves {
            match &mut one.what {
                What::Sleep(ms) => slept += *ms,
                What::In(Input::Call(fields)) if fields.contains_key("wall") => {
                    let s = begin + (one.at + slept) / 1000;
                    let now = format!("{}{:02}:{:02}:{:02}{}", &wall[..11], s / 3600 % 24, s / 60 % 60, s % 60, &wall[19..]);
                    fields.insert("wall".into(), now.into());
                }
                _ => {}
            }
        }
    }

    /// The sound of a side stops. Ear 1 finishes the line with the words it has, or never does, or goes on later as if
    /// nothing had happened. Gives the lines it finished.
    fn cut(&mut self, at: u64, side: Option<Side>) -> Vec<(Side, u64)> {
        let place = self.place(at);
        let begun: BTreeSet<(u8, u64)> =
            self.moves.iter().filter(|one| one.at <= at).filter_map(|one| spoken(&one.what)).map(|(side, start)| (side as u8, start)).collect();
        let mut finished = Vec::new();
        for k in 0..self.moves.len() {
            let What::In(Input::End(end)) = &self.moves[k].what else { continue };
            let line = (end.side, end.start_ms);
            if self.moves[k].at <= at || !begun.contains(&(line.0 as u8, line.1)) || side.is_some_and(|side| side != line.0) {
                continue;
            }
            let how = self.random.from(0, 9);
            if how > 6 {
                continue;
            }
            let soon = at + self.random.from(50, 1_900);
            let What::In(Input::End(end)) = &mut self.moves[k].what else { continue };
            end.words.retain(|word| word.start_ms.is_none_or(|start| start < place));
            if how < 4
                && let Some(last) = end.words.last_mut()
            {
                last.end_ms = last.end_ms.map(|end| end.min(place));
                end.end_ms = place;
                end.text = end.words.iter().map(|word| word.text.as_str()).collect::<Vec<_>>().join(" ");
                end.translation = None;
                self.moves[k].at = soon;
                finished.push(line);
            } else {
                self.moves[k].what = What::Tick;
            }
            for one in &mut self.moves {
                if one.at > at && matches!(one.what, What::In(Input::Words(_))) && spoken(&one.what) == Some(line) {
                    one.what = What::Tick;
                }
            }
        }
        self.sort();
        finished
    }

    // ---- the weather

    fn lost(&mut self) {
        let (percent, all) = (self.random.from(5, 50), self.random.chance(30));
        let random = &mut self.random;
        self.moves.retain(|one| match &one.what {
            What::In(Input::Call(_)) => true,
            what => !(all || from_relay(what)) || !random.chance(percent),
        });
    }

    fn twice(&mut self) {
        let percent = self.random.from(5, 50);
        for k in 0..self.moves.len() {
            if self.random.chance(percent) {
                let again = if self.random.chance(40) { 0 } else { self.random.from(1, 3_000) };
                let one = self.moves[k].clone();
                self.put(one.at + again, one.what);
            }
        }
    }

    fn late(&mut self) {
        let (percent, most) = (self.random.from(10, 80), *self.random.one_of(&[300, 1_500, 6_000, 12_000]));
        for one in self.moves.iter_mut().filter(|one| from_relay(&one.what)) {
            if self.random.chance(percent) {
                one.at += self.random.from(50, most);
            }
        }
    }

    fn swapped(&mut self) {
        let results: Vec<usize> = (0..self.moves.len()).filter(|k| from_relay(&self.moves[*k].what)).collect();
        for pair in results.windows(2) {
            if self.random.chance(40) {
                let at = self.moves[pair[0]].at;
                self.moves[pair[0]].at = self.moves[pair[1]].at;
                self.moves[pair[1]].at = at;
            }
        }
    }

    fn old_words(&mut self) {
        let percent = self.random.from(20, 70);
        let others: Vec<String> = self.translations.keys().cloned().collect();
        let random = &mut self.random;
        let mut old = |text: &mut String| {
            if random.chance(percent) {
                let other = match random.from(0, 3) {
                    0 => String::new(),
                    1 if !others.is_empty() => random.one_of(&others).clone(),
                    _ => text.rsplit_once(' ').map_or_else(|| format!("{text} so"), |(before, _)| before.to_string()),
                };
                *text = format!("{OLD}{other}");
            }
        };
        for one in &mut self.moves {
            let What::In(input) = &mut one.what else { continue };
            match input {
                Input::Settled(one) => old(&mut one.made_from),
                Input::Fact(one) => old(&mut one.made_from),
                Input::Translation(one) => old(&mut one.made_from),
                Input::Card(one) => one.made_from.iter_mut().for_each(|from| old(&mut from.text)),
                Input::Say(one) => one.made_from.iter_mut().for_each(|from| old(&mut from.text)),
                Input::Agreed(one) => one.made_from.iter_mut().for_each(|from| old(&mut from.text)),
                _ => {}
            }
        }
    }

    fn ear_breaks(&mut self) {
        for _ in 0..self.random.from(1, 2) {
            let words: Vec<(u64, Side)> = self
                .moves
                .iter()
                .filter_map(|one| if let What::In(Input::Words(words)) = &one.what { Some((one.at, words.side)) } else { None })
                .collect();
            if words.is_empty() {
                return;
            }
            let (at, side) = *self.random.one_of(&words);
            let at = at + self.random.from(1, 120);
            if !self.live(at) {
                continue;
            }
            let back = at + self.random.from(100, 6_000);
            let finished = self.cut(at, Some(side));
            // What it would have heard until it is there again is lost.
            self.moves
                .retain(|one| spoken(&one.what).is_none_or(|line| line.0 != side || one.at <= at || one.at >= back || finished.contains(&line)));
            self.put(at, What::In(Input::Break(Break { side })));
            self.sort();
            // Until its line has ended here, an ear goes on with all the words of the line.
            if back >= at + ENDED_HERE && self.random.chance(60) {
                self.goes_on(side, at, back);
            }
        }
    }

    /// An ear that is there again begins a new line with the rest of the words.
    fn goes_on(&mut self, side: Side, at: u64, back: u64) {
        let start = self.place(back);
        let before = self.moves.iter().rev().find_map(|one| match &one.what {
            What::In(Input::Words(words)) if one.at <= at && words.side == side => Some((words.start_ms, words.fixed.len() + words.moving.len())),
            _ => None,
        });
        let Some((line, said)) = before else { return };
        for one in self.moves.iter_mut().filter(|one| one.at >= back && spoken(&one.what) == Some((side, line))) {
            let left = match &mut one.what {
                What::In(Input::Words(words)) => {
                    let firm = words.fixed.len();
                    words.fixed.drain(..said.min(firm));
                    words.moving.drain(..said.saturating_sub(firm).min(words.moving.len()));
                    (words.ear_line, words.start_ms, words.translation) = (words.ear_line + 1, start, None);
                    words.fixed.len() + words.moving.len()
                }
                What::In(Input::End(end)) => {
                    end.words.drain(..said.min(end.words.len()));
                    // It says the same words as before the end, also those that were spoken while it was away.
                    for word in &mut end.words {
                        (word.start_ms, word.end_ms) = (word.start_ms.map(|ms| ms.max(start)), word.end_ms.map(|ms| ms.max(start)));
                    }
                    end.text = end.words.iter().map(|word| word.text.as_str()).collect::<Vec<_>>().join(" ");
                    (end.ear_line, end.start_ms, end.translation) = (end.ear_line + 1, start, None);
                    end.words.len()
                }
                _ => 1,
            };
            if left == 0 {
                one.what = What::Tick;
            }
        }
    }

    fn pause(&mut self) {
        for _ in 0..self.random.from(1, 2) {
            let Some(at) = self.moment() else { return };
            let ms = *self.random.one_of(&[80, 700, 3_000, 20_000, 400_000]);
            let ms = ms + self.random.from(0, ms);
            // An answer about a line that is over comes in the pause; everything else happens after it.
            let over: Vec<bool> = self
                .moves
                .iter()
                .map(|one| from_relay(&one.what) && self.about(&one.what).iter().all(|id| self.end_of(id).is_some_and(|end| end.0 <= at)))
                .collect();
            for (one, over) in self.moves.iter_mut().zip(over) {
                if one.at > at && !over {
                    one.at += ms;
                }
            }
            self.put(at, call(json!({"state": "paused", "captions": "off", "wall": ""})));
            self.put(at + ms, call(json!({"state": "live", "captions": "on", "wall": ""})));
            self.sort();
            self.cut(at, None);
        }
    }

    fn relay_away(&mut self) {
        let Some(at) = self.moment() else { return };
        let (back, new) = (at + self.random.from(50, 15_000), self.random.chance(50));
        let returns = self.random.chance(85);
        let random = &mut self.random;
        self.moves.retain(|one| !from_relay(&one.what) || one.at <= at || (returns && one.at > back) || random.chance(10));
        if new && returns {
            // It knows nothing of the lines before.
            let old: Vec<String> = self.ids.lines.keys().filter(|id| self.end_of(id).is_some_and(|end| end.0 <= back)).cloned().collect();
            let about: Vec<bool> =
                self.moves.iter().map(|one| from_relay(&one.what) && self.about(&one.what).iter().any(|id| old.contains(id))).collect();
            let mut about = about.into_iter();
            let random = &mut self.random;
            self.moves.retain(|one| !about.next().unwrap_or(false) || one.at <= back || random.chance(15));
        }
        self.put(at, What::In(Input::Relay(Link::Away)));
        if returns {
            self.put(back, What::In(Input::Relay(if new { Link::New } else { Link::On })));
        }
    }

    /// The names that the relay has from the file: early, late, more than once, fewer than before, or of a person who is not picked
    /// any more.
    fn names_of_the_file(&mut self) {
        let all = [["Khalid", "خالد"], ["Walid", "وليد"], ["Sara", "سارة"], ["Omar", "عمر"]];
        for _ in 0..self.random.from(1, 4) {
            let Some(at) = self.moment() else { return };
            let from = usize::try_from(self.random.from(0, 4)).expect("small");
            let file_id = self.random.one_of(&[Some("p_1"), Some("p_1"), Some("p_2"), None]).map(String::from);
            let name = |(k, forms): (usize, &[&str; 2])| Name { id: format!("p{k}"), kind: Some("person".into()), forms: forms.map(String::from).to_vec() };
            let names = all.iter().enumerate().skip(from).map(name).collect();
            self.put(at, What::In(Input::FileNames(FileNames { file_id, names })));
        }
    }

    fn another_file(&mut self) {
        let Some(at) = self.moment() else { return };
        let none = self.random.chance(10);
        self.put(at, call(json!({"file_id": if none { Value::Null } else { "p_2".into() }})));
        if self.random.chance(20) {
            let back = at + self.random.from(500, 20_000);
            self.put(back, call(json!({"file_id": "p_1"})));
        }
        for one in self.moves.iter_mut().filter(|one| one.at > at) {
            let file = match &mut one.what {
                What::In(Input::Card(one)) => &mut one.item.file_id,
                What::In(Input::Say(one)) => &mut one.item.file_id,
                What::In(Input::Agreed(one)) => &mut one.item.file_id,
                _ => continue,
            };
            // Made for the new file, still made for the old one, or not made at all.
            match self.random.from(0, 2) {
                0 => *file = Some("p_2".into()),
                1 => {}
                _ => one.what = What::Tick,
            }
        }
    }

    fn taps(&mut self) {
        let last = self.moves.last().map_or(0, |one| one.at) + 500;
        let first = self.moves.iter().find(|one| matches!(one.what, What::In(Input::End(_)))).map_or(0, |one| one.at).min(last);
        for _ in 0..self.random.from(1, 12) {
            // The last two bits only make another command of the same tap.
            let (at, which) = (self.random.from(first, last), self.random.next() & !3);
            self.put(at, What::Tap(which));
            if self.random.chance(40) {
                // Two taps for one: the same command again, or a second one that wants the same.
                let (after, more) = (self.random.from(0, 400), self.random.from(0, 1));
                self.put(at + after, What::Tap(which + more));
            }
        }
    }

    fn unreadable(&mut self) {
        let inputs: Vec<String> =
            self.moves.iter().filter_map(|one| if let What::In(input) = &one.what { serde_json::to_string(input).ok() } else { None }).collect();
        for _ in 0..self.random.from(1, 8) {
            let Some(at) = self.moment() else { return };
            let real = self.random.one_of(&inputs).clone();
            let mut cut = self.random.from(0, real.len() as u64) as usize;
            while !real.is_char_boundary(cut) {
                cut -= 1;
            }
            let text = match self.random.from(0, 9) {
                0 => String::new(),
                1 => (*self.random.one_of(&["null", "[]", "{}", "7", "\"settled\"", "{\"in\":7}", "\u{0}", "{\"in\":\"settled\"}"])).to_string(),
                2 => "[".repeat(3_000),
                3 => real.replacen("\"in\"", "\"on\"", 1),
                4 => real.replacen("{\"in\":\"", "{\"in\":\"un", 1),
                5 => real.replace("_ms\":", "_ms\":-"),
                6 => real.replace("\":\"", "\":7,\"x\":\""),
                7 => format!("{real}{real}"),
                _ => real[..cut].to_string(),
            };
            self.put(at, What::Text(text));
        }
    }

    fn sleep(&mut self) {
        let Some(at) = self.moment() else { return };
        let ms = if self.random.chance(60) { 30_000 } else { self.random.from(1_000, 200_000) };
        // What the relay sent in this time lies there when the computer wakes up.
        for one in self.moves.iter_mut().filter(|one| one.at > at && one.at < at + ms && from_relay(&one.what)) {
            if self.random.chance(70) {
                one.at = at + self.random.from(0, 60);
            }
        }
        self.put(at, What::Sleep(ms));
        if self.random.chance(60) {
            self.cut(at, None);
            for side in [Side::Me, Side::Them] {
                let soon = at + self.random.from(0, 50);
                self.put(soon, What::In(Input::Break(Break { side })));
            }
            self.sort();
        }
        // The sleep is the first of what happens at this time.
        self.moves.sort_by_key(|one| (one.at, !matches!(one.what, What::Sleep(_))));
    }

    fn late_ear_2(&mut self) {
        let answers: Vec<(u64, String)> = self
            .moves
            .iter()
            .filter_map(|one| if let What::In(Input::Settled(settled)) = &one.what { Some((one.at, settled.line_id.clone())) } else { None })
            .collect();
        for (at, id) in answers {
            let Some((_, place)) = self.end_of(&id).filter(|_| self.random.chance(60)) else { continue };
            let end = self.when(place);
            let wait = match self.random.from(0, 9) {
                0..=3 => 5_900,
                4..=7 => 6_100,
                _ => self.random.from(1_300, 9_000),
            };
            // The rest of what the relay says about the line comes as much later.
            for k in 0..self.moves.len() {
                if self.moves[k].at >= at && from_relay(&self.moves[k].what) && self.about(&self.moves[k].what).contains(&id) {
                    self.moves[k].at = (self.moves[k].at + end + wait).saturating_sub(at);
                }
            }
            self.sort();
        }
    }

    fn hangs_up(&mut self) {
        let Some(at) = self.moment() else { return };
        self.moves.retain(|one| one.at <= at || !matches!(&one.what, What::In(Input::Call(fields)) if fields.contains_key("state")));
        let after = self.random.from(0, 8_000);
        if self.random.chance(75) {
            self.put(at, call(json!({"state": "after", "captions": "off", "wall": ""})));
        }
        self.put(at + after, call(json!({"state": "ended", "wall": ""})));
        self.sort();
        self.cut(at, None);
        let random = &mut self.random;
        self.moves.retain(|one| one.at <= at + after || random.chance(20));
    }

    fn after_the_end(&mut self) {
        let Some(last) = self.moves.last().map(|one| one.at) else { return };
        for _ in 0..self.random.from(1, 10) {
            let one = self.random.one_of(&self.moves).clone();
            let at = last + self.random.from(0, 10_000);
            self.put(at, one.what);
        }
    }

    fn more_ticks(&mut self) {
        for _ in 0..self.random.from(3, 30) {
            let Some(at) = self.moment() else { return };
            self.put(at, What::Tick);
        }
    }

    fn late_reader(&mut self) {
        let last = self.moves.last().map_or(0, |one| one.at) + 2_000;
        for _ in 0..self.random.from(1, 3) {
            let (at, lines) = (self.random.from(0, last), *self.random.one_of(&[None, None, Some(200), Some(3), Some(1)]));
            self.put(at, What::Late(lines));
        }
    }

    /// Nobody can hear a line or a word again, or nobody translates it: instead of an answer, beside one, or when nobody asked.
    fn nobody(&mut self) {
        let percent = *self.random.one_of(&[15, 50, 100]);
        for k in 0..self.moves.len() {
            if !self.random.chance(percent) {
                continue;
            }
            let round = *self.random.one_of(&[1, 1, 2, 3]);
            let one = &self.moves[k];
            let what = match &one.what {
                What::In(Input::Settled(settled)) => not_again(&settled.line_id, None, WhyNot::Empty),
                What::In(Input::Fact(news)) => not_again(&news.line_id, Some((&news.fact.id, round)), WhyNot::TooOld),
                What::In(Input::Translation(text)) => Input::NotTranslated(NotTranslated { line_id: text.line_id.clone(), every_line: false, made_from: None }),
                What::In(Input::End(_)) => {
                    let Some(id) = self.about(&one.what).pop() else { continue };
                    not_again(&id, None, WhyNot::NotYet)
                }
                _ => continue,
            };
            let (at, is_end) = (one.at, matches!(one.what, What::In(Input::End(_))));
            let (sooner, later) = (at.saturating_sub(self.random.from(0, 900)), at + self.random.from(0, 7_000));
            match self.random.from(0, 3) {
                0..=1 if !is_end => self.moves[k].what = What::In(what),
                2 => self.put(sooner, What::In(what)),
                _ => self.put(later, What::In(what)),
            }
        }
    }

    fn starts_later(&mut self) {
        self.begin.state.state = Moment::Before;
        self.moves.insert(0, Fed { at: 0, what: call(json!({"state": "live", "wall": ""})) });
    }
}

impl Storm {
    /// Ear 1 does not say that a line is over.
    fn lost_ends(&mut self) {
        let percent = *self.random.one_of(&[15, 40, 100]);
        let random = &mut self.random;
        self.moves.retain(|one| !matches!(one.what, What::In(Input::End(_))) || !random.chance(percent));
    }

    /// The connection of ear 1 breaks, and its new one counts the lines from the beginning.
    fn counts_again(&mut self) {
        let Some(at) = self.moment() else { return };
        let side = *self.random.one_of(&[Side::Them, Side::Them, Side::Me, Side::Both]);
        self.put(at, What::In(Input::Break(Break { side })));
        self.again = Some((side, at));
    }

    fn numbers(&mut self) {
        // An ear that says something twice does not count again in between.
        let Some((side, at)) = self.again.filter(|_| !self.came.contains(&"twice") && !self.came.contains(&"after the end")) else { return };
        let place = self.place(at);
        let new = |what: &What| match what {
            What::In(Input::Words(one)) if one.side == side && one.start_ms >= place => Some(one.ear_line),
            What::In(Input::End(one)) if one.side == side && one.start_ms >= place => Some(one.ear_line),
            _ => None,
        };
        let lines: BTreeSet<u64> = self.moves.iter().filter_map(|one| new(&one.what)).collect();
        let Some(first) = lines.first().map(|first| first / EAR_LINES * EAR_LINES) else { return };
        // It knows nothing of the lines before.
        self.moves.retain(|one| match &one.what {
            What::In(Input::Gone(one_line)) if one_line.side == side && one.at > at => lines.contains(&one_line.ear_line),
            What::In(Input::OwnTranslation(one_line)) if one_line.side == side && one.at > at => lines.contains(&one_line.ear_line),
            _ => true,
        });
        for one in &mut self.moves {
            let number = match &mut one.what {
                What::In(Input::Words(one)) if one.side == side => &mut one.ear_line,
                What::In(Input::End(one)) if one.side == side => &mut one.ear_line,
                What::In(Input::Gone(one)) if one.side == side => &mut one.ear_line,
                What::In(Input::OwnTranslation(one)) if one.side == side => &mut one.ear_line,
                _ => continue,
            };
            if lines.contains(number) {
                *number = *number - first + EAR_LINES;
            }
        }
    }

    /// The lines ear 1 has said something of: when it did so last, its number of the line, and its words.
    fn heard(&self) -> Vec<(u64, Side, u64, String)> {
        let mut lines: BTreeMap<(u8, u64), (u64, Side, u64, String)> = BTreeMap::new();
        for one in &self.moves {
            let (side, ear_line, text) = match &one.what {
                What::In(Input::Words(words)) => (words.side, words.ear_line, [&words.fixed[..], &words.moving[..]].concat().join(" ")),
                What::In(Input::End(end)) => (end.side, end.ear_line, end.text.clone()),
                _ => continue,
            };
            lines.insert((side as u8, ear_line), (one.at, side, ear_line, text));
        }
        lines.into_values().collect()
    }

    /// Ear 1 takes lines back: while they are spoken, at their end, and later.
    fn taken_back(&mut self) {
        let percent = *self.random.one_of(&[10, 30, 60]);
        for (last, side, ear_line, _) in self.heard() {
            if self.random.chance(percent) {
                let at = (last + self.random.from(0, 8_000)).saturating_sub(self.random.from(0, 1_500));
                let reason = *self.random.one_of(&[GoneReason::Echo, GoneReason::Empty]);
                self.put(at, What::In(Input::Gone(Gone { side, ear_line, reason })));
            }
        }
    }

    /// Ear 1's own translation comes after the end of its line, of lines that were cut too, and now and then of other words.
    fn own_translation(&mut self) {
        let all: Vec<String> = self.translations.values().cloned().collect();
        let percent = self.random.from(30, 100);
        for (last, side, ear_line, made_from) in self.heard() {
            if !self.random.chance(percent) {
                continue;
            }
            let mut own = self.translations.get(&made_from).cloned();
            for one in &mut self.moves {
                if let What::In(Input::End(end)) = &mut one.what
                    && (end.side, end.ear_line) == (side, ear_line)
                {
                    own = end.translation.take().or(own);
                }
            }
            if own.is_none() || self.random.chance(8) {
                own = (!all.is_empty()).then(|| self.random.one_of(&all).clone());
            }
            let Some(text) = own else { continue };
            let part = self.random.chance(8);
            let at =
                (last + *self.random.one_of(&[1, 100, 700, 1_800, 4_000, 9_000]) + self.random.from(0, 300)).saturating_sub(self.random.from(0, 250));
            self.put(at, What::In(Input::OwnTranslation(OwnTranslation { side, ear_line, made_from, text, part })));
        }
    }

    fn knows_less(&mut self) {
        self.less = *self.random.one_of(&[20, 60, 100]);
    }

    fn words_without(&mut self) {
        let Storm { moves, random, less, .. } = self;
        for one in moves {
            let What::In(Input::End(end)) = &mut one.what else { continue };
            if !random.chance(*less) {
                continue;
            }
            match random.from(0, 4) {
                0 => end.words.clear(),
                1 => end.words.iter_mut().for_each(|word| word.conf = None),
                2 => end.words.iter_mut().for_each(|word| (word.start_ms, word.end_ms) = (None, None)),
                3 => end.words.iter_mut().for_each(|word| (word.start_ms, word.end_ms, word.conf) = (None, None, None)),
                _ => {
                    for word in &mut end.words {
                        word.start_ms = word.start_ms.filter(|_| random.chance(60));
                        word.end_ms = word.end_ms.filter(|_| random.chance(60));
                        word.conf = word.conf.filter(|_| random.chance(60));
                    }
                }
            }
        }
    }

    /// The relay is newer than the app: some results have a word in them that nobody knows here.
    fn later_version(&mut self) {
        let percent = *self.random.one_of(&[10, 40, 100]);
        for one in &mut self.moves {
            if from_relay(&one.what)
                && self.random.chance(percent)
                && let What::In(input) = &one.what
            {
                one.what = What::Strange(input.clone(), self.random.from(0, 40));
            }
        }
    }
}

impl Storm {
    fn command(&mut self, at: u64, name: &str, data: Value) {
        // Now and then the same command comes twice, or another one that wants the same.
        let id = format!("s-{}", self.random.next());
        for (k, chance) in [(0, 100), (0, 15), (1, 15)] {
            if self.random.chance(chance) {
                let later = if chance == 100 { 0 } else { self.random.from(0, 900) };
                let input =
                    json!({"in": "command", "data": {"command": name, "command_id": format!("{id}-{k}"), "call": self.begin.call, "data": data}});
                self.put(at + later, What::In(serde_json::from_value(input).expect("a command")));
            }
        }
    }

    /// Some time in the call, also when the recording stands or the call is over.
    fn any_time(&mut self) -> u64 {
        let last = self.moves.last().map_or(0, |one| one.at);
        if self.random.chance(12) { last + self.random.from(0, 5_000) } else { self.random.from(0, last) }
    }

    /// The deal is read back. The yes of the other side is heard, told by our user, or not waited for any more.
    fn read_back(&mut self) {
        let deals: Vec<u64> = self.moves.iter().filter(|one| matches!(one.what, What::In(Input::Agreed(_)))).map(|one| one.at).collect();
        for _ in 0..self.random.from(1, 3) {
            let begins =
                if deals.is_empty() || self.random.chance(20) { self.any_time() } else { *self.random.one_of(&deals) + self.random.from(1, 2_500) };
            let said = begins + self.random.from(500, 5_000);
            self.command(begins, "agreed.read_back", json!({}));
            if self.random.chance(85) {
                self.command(said, "agreed.i_said_it", json!({}));
            }
            // Ear 2 is off: our user switched it off, or the relay is away. It is there again sooner or later.
            let off = (said + self.random.from(0, 3_500)).saturating_sub(1_000);
            let back = off + self.random.from(500, 12_000);
            match self.random.from(0, 3) {
                0 => {
                    self.put(off, call(json!({"checks": "off"})));
                    self.put(back, call(json!({"checks": "on"})));
                }
                1 | 2 => {
                    self.put(off, What::In(Input::Relay(Link::Away)));
                    let link = if self.random.chance(50) { Link::On } else { Link::New };
                    self.put(back, What::In(Input::Relay(link)));
                }
                _ => {}
            }
            for _ in 0..self.random.from(1, 3) {
                let at = if self.random.chance(15) { self.any_time() } else { off + self.random.from(0, 6_000) };
                let name = *self.random.one_of(&["agreed.they_said_yes", "agreed.they_said_yes", "agreed.stop"]);
                self.command(at, name, json!({}));
            }
        }
    }

    /// A card about a day off, and our user takes another day of its week: a good one, one that is off, one of another week, on a
    /// card that is not there, or too late.
    fn other_days(&mut self) {
        let lines: Vec<(u64, String, String)> = self.settled();
        if lines.is_empty() {
            return;
        }
        for n in 0..self.random.from(1, 3) {
            let (settled, line_id, text) = self.random.one_of(&lines).clone();
            let at = settled + self.random.from(20, 2_000);
            let id = format!("day-{n}");
            let card = json!({"id": id, "check": 4, "level": "amber", "title_key": "check.day_off", "file_id": self.begin.state.file_id,
                "vars": a_week(), "proof": [a_calendar()], "why": {"line_id": line_id}});
            let input = json!({"in": "card", "data": {"made_from": [{"line_id": line_id, "text": text}], "item": card}});
            self.put(at, What::In(serde_json::from_value(input).expect("a card")));
            for _ in 0..self.random.from(1, 4) {
                let when = if self.random.chance(12) { self.any_time() } else { at + self.random.from(0, 9_000) };
                let day = *self.random.one_of(&["11", "12", "13", "13", "14", "15", "17", "21", ""]);
                let card = if self.random.chance(90) { id.as_str() } else { "card-0" };
                self.command(when, "card.day", json!({"card_id": card, "date": format!("2027-01-{day}")}));
            }
        }
    }

    /// "What did I miss?", or another question about the call, at any time. A window opens late while the answer is there, or our
    /// user wants a line of it heard again.
    fn missed(&mut self) {
        for _ in 0..self.random.from(1, 5) {
            let at = self.any_time();
            let name = *self.random.one_of(&["say.missed", "say.missed", "say.ask"]);
            self.command(at, name, json!({"text": "What did they say?"}));
            let later = at + self.random.from(500, 6_000);
            if self.random.chance(40) {
                let lines = *self.random.one_of(&[0, 1, 3]);
                self.put(later, What::Late(Some(lines)));
            }
            if self.random.chance(40) {
                let lines: Vec<String> = self.ids.lines.keys().cloned().collect();
                let line = self.random.one_of(&lines).clone();
                self.command(later + 100, "line.listen_again", json!({"line_id": line}));
            }
        }
    }

    /// The lines ear 2 has answered: when, their id and their words.
    fn settled(&self) -> Vec<(u64, String, String)> {
        let of = |one: &Fed| {
            let What::In(Input::Settled(settled)) = &one.what else { return None };
            Some((one.at, settled.line_id.clone(), settled.shown.text.clone()))
        };
        self.moves.iter().filter_map(of).collect()
    }
}

/// The number in our user's own rule. Nobody says it in any of the calls.
const LOWEST: u64 = 4_317;

impl Storm {
    /// Cards that stand on a rule of our user, while they wait and while they are open, and sentences and deals that tell it.
    fn own_rules(&mut self) {
        let lines = self.settled();
        if lines.is_empty() {
            return;
        }
        for n in 0..self.random.from(1, 3) {
            let (settled, line_id, text) = self.random.one_of(&lines).clone();
            let Some((_, end_ms)) = self.end_of(&line_id) else { continue };
            let (side, start_ms) = self.ids.lines[&line_id];
            let lang = match side {
                Side::Me => self.begin.state.sides.me.lang.clone(),
                _ => self.begin.state.sides.them.lang.clone(),
            };
            let file = self.begin.state.file_id.clone();
            let made_from = json!([{"line_id": line_id, "text": text}]);
            let quote = json!({"kind": "this_call", "line_id": line_id, "start_ms": start_ms, "end_ms": end_ms, "said_by": side, "quote": text, "quote_lang": lang});
            let rule = json!({"kind": "rule", "rule_id": "u-1", "text": format!("Never below {LOWEST} riyals for this.")});
            let note = json!({"kind": "user", "text": format!("Never below {LOWEST} riyals for this."), "at": "2026-12-01T15:12:00+03:00"});
            let why = json!({"line_id": line_id});
            let said = json!({"kind": "amount", "value": 4_000, "unit": "SAR"});
            let lowest = json!({"kind": "amount", "value": LOWEST, "unit": "SAR"});
            let put = |storm: &mut Storm, at: u64, name: &str, mut item: Value| {
                item["file_id"] = json!(file);
                let input = json!({"in": name, "data": {"made_from": made_from, "item": item}});
                storm.put(at, What::In(serde_json::from_value(input).expect("an input")));
            };
            let at = settled + self.random.from(20, 3_000);
            // Another card first, so that the private one has to wait. Now and then its maker forgets that it tells the limit.
            if self.random.chance(60) {
                let mut vars = json!({"part": {"id": "t-1", "names": {"en": "Part", "ar": "جزء", "ur": "حصہ"}}});
                if self.random.chance(20) {
                    vars["limit"] = lowest.clone();
                }
                let card = json!({"id": format!("own-{n}-a"), "check": 3, "level": "amber", "title_key": "check.extra_work", "vars": vars,
                    "proof": [quote], "why": why});
                let when = at + if self.random.chance(30) { self.random.from(400, 3_000) } else { 0 };
                put(self, when, "card", card);
            }
            // The limit is a number on the card, or it stands only in the text of the rule.
            let id = format!("own-{n}-b");
            let mut vars = json!({"op": "at_least", "now": said});
            if self.random.chance(50) {
                vars["limit"] = lowest.clone();
            }
            let card = json!({"id": id, "check": 6, "level": "amber", "title_key": "check.your_rule", "vars": vars, "proof": [rule], "why": why});
            let comes = at + self.random.from(0, 400);
            put(self, comes, "card", card);
            for k in 0..self.random.from(1, 4) {
                let mut say = json!({"id": format!("own-{n}-{k}"), "purpose": "reply", "why": why});
                let (tells, plain) = (format!("I cannot go below {LOWEST} riyals."), "Let us keep what we said.");
                match self.random.from(0, 8) {
                    // What was missed must not tell it either, in a point or beside the points.
                    6 | 7 => {
                        (say["purpose"], say["points"]) = ("missed".into(), json!([{"line_id": line_id, "text": tells}]));
                        if self.random.chance(40) {
                            (say["points"][0]["text"], say["sources"]) = (plain.into(), json!([rule]));
                        }
                    }
                    0 => say["text"] = tells.into(),
                    1 => (say["text"], say["meaning"]) = (plain.into(), json!({"lang": "en", "text": tells})),
                    2 => (say["text"], say["note"]) = (plain.into(), json!({"lang": "en", "text": tells})),
                    3 => say["text"] = format!("You know it: Never below {LOWEST} riyals for this.").into(),
                    4 => (say["text"], say["sources"]) = (plain.into(), json!([rule])),
                    5 => (say["text"], say["sources"]) = (plain.into(), json!([note])),
                    _ => say["text"] = plain.into(),
                }
                say["lang"] = "en".into();
                if self.random.chance(65) && say.get("points").is_none() {
                    say["card_id"] = id.as_str().into();
                }
                // Mostly after its card, sometimes just before it.
                let when = if self.random.chance(75) { comes + self.random.from(1, 3_000) } else { comes.saturating_sub(self.random.from(1, 300)) };
                put(self, when, "say", say);
            }
            // The deal comes before the rule is known, or after it.
            for d in 0..self.random.from(0, 2) {
                let paper =
                    |text: String| json!({"kind": "document", "file_id": "d-1", "name": "Offer", "page": 1, "quote": text, "quote_lang": "en"});
                let ways = [
                    ("Point", &said, json!([rule, quote])),
                    ("Point", &said, json!([rule])),
                    ("Point", &said, json!([quote])),
                    ("Point", &said, json!([])),
                    ("Point", &said, json!([note])),
                    ("Point", &lowest, json!([quote])),
                    ("Point", &lowest, json!([paper("Here is what we talked about.".into())])),
                    ("Point", &lowest, json!([paper(format!("The whole for {LOWEST} riyals."))])),
                    ("4317 riyals", &said, json!([quote])),
                ];
                let mut items = Vec::new();
                for k in 0..self.random.from(1, 3) {
                    let (name, value, proof) = self.random.one_of(&ways).clone();
                    let mut item = json!({"id": format!("ag-{n}{d}{k}-own"), "version": 0, "topic": {"id": format!("t-{n}{d}{k}-own"), "names": {"en": name, "ar": "نقطة", "ur": "نکتہ"}}});
                    if self.random.chance(70) {
                        item["offer"] = json!({"value": value, "by": side, "state": "proposed", "proof": proof});
                    } else {
                        (item["version"], item["deal"]) = (json!(1), json!({"value": value, "proof": proof}));
                    }
                    items.push(item);
                }
                let when = (comes + self.random.from(0, 4_000)).saturating_sub(2_000).max(settled);
                put(self, when, "agreed", json!({"state": "draft", "items": items}));
            }
        }
    }
}

/// Some lines one after the other out of a saved call. The clock stays as it is: silence costs nothing.
fn a_piece(script: &mut Script, random: &mut Random) {
    let mut lines: Vec<(u64, String)> = script.ids.lines.iter().map(|(id, line)| (line.1, id.clone())).collect();
    lines.sort();
    let many = random.from(2, 10).min(lines.len() as u64);
    let first = random.from(0, lines.len() as u64 - many) as usize;
    let wanted: BTreeSet<String> = lines[first..first + many as usize].iter().map(|line| line.1.clone()).collect();
    let storm = Storm {
        begin: script.begin.clone(),
        moves: Vec::new(),
        ids: script.ids.clone(),
        translations: BTreeMap::new(),
        random: Random::new(0),
        written: false,
        again: None,
        less: 0,
        came: Vec::new(),
    };
    script.moves.retain(|one| storm.about(&one.what).iter().all(|id| wanted.contains(id)) || (from_relay(&one.what) && random.chance(2)));
}

/// The other side on a bad day: old words stay old, and nobody answers while the relay is away.
struct BadDay {
    others: Others,
    away: bool,
    written: bool,
}

/// The texts an input was made from.
fn made_from(input: &mut Input) -> Vec<&mut String> {
    match input {
        Input::Settled(one) => vec![&mut one.made_from],
        Input::Fact(one) => vec![&mut one.made_from],
        Input::Translation(one) => vec![&mut one.made_from],
        Input::Card(one) => one.made_from.iter_mut().map(|from| &mut from.text).collect(),
        Input::Say(one) => one.made_from.iter_mut().map(|from| &mut from.text).collect(),
        Input::Agreed(one) => one.made_from.iter_mut().map(|from| &mut from.text).collect(),
        _ => Vec::new(),
    }
}

/// Whoever makes a card from the words of now also quotes them.
fn quotes(input: &mut Input, seen: &Reader) {
    let mut proofs: Vec<&mut Proof> = match input {
        Input::Card(one) => one.item.proof.iter_mut().flatten().collect(),
        Input::Say(one) => one.item.sources.iter_mut().collect(),
        Input::Agreed(one) => one
            .item
            .items
            .iter_mut()
            .flat_map(|item| {
                let deal = item.deal.iter_mut().flat_map(|deal| deal.proof.iter_mut());
                deal.chain(item.offer.iter_mut().flat_map(|offer| offer.proof.iter_mut())).collect::<Vec<_>>()
            })
            .collect(),
        _ => Vec::new(),
    };
    for proof in &mut proofs {
        if let Proof::ThisCall { line_id, quote, .. } = proof
            && let Some(line) = seen.lines.get(line_id)
            && !line.shown.text.contains(quote.as_str())
        {
            quote.clone_from(&line.shown.text);
        }
    }
}

impl Relay for BadDay {
    fn see(&mut self, message: &Envelope) {
        self.others.see(message);
    }

    fn fit(&mut self, mut input: Input, seen: &Reader) -> Input {
        if let Input::Relay(link) = &input {
            self.away = *link == Link::Away;
        }
        let old: Vec<Option<String>> = made_from(&mut input).into_iter().map(|text| text.strip_prefix(OLD).map(String::from)).collect();
        let mut input = self.others.fit(input, seen);
        let fresh = old.iter().all(Option::is_none);
        for (text, old) in made_from(&mut input).into_iter().zip(old) {
            if let Some(old) = old {
                *text = old;
            }
        }
        if fresh && self.others.ids.follows {
            quotes(&mut input, seen);
        }
        input
    }

    fn answer(&mut self, job: &Job, seen: &Reader) -> Vec<(u64, Input)> {
        let answers = self.others.answer(job, seen);
        if self.away { Vec::new() } else { answers }
    }

    fn tap(&mut self, which: u64, seen: &Reader) -> Option<Input> {
        self.others.tap(which, seen)
    }

    fn written(&self) -> bool {
        self.written
    }
}

/// Everything that is wrong with a call in a storm.
fn judged(mut played: Played) -> (Played, Vec<Broken>) {
    // Nobody cuts the made-up lines, so their length is not looked at.
    played.setting.clean = false;
    let ended = played.fed.iter().any(|one| matches!(&one.what, What::In(Input::Call(fields)) if fields.get("state") == Some(&json!("ended"))));
    let dead = played.broken.iter().any(|one| ["panic", "restless"].contains(&one.rule));
    let (mut played, _) = played.judged();
    if ended && !dead && !is_over(&played.reader) {
        let seq = played.sent.len() as u64;
        played.broken.push(Broken { seq, rule: "left-open", id: "call.state".into(), what: "the call has ended, and nobody was told".into() });
    }
    // A call that never ends has nothing to be open at its end.
    if !ended {
        played.broken.retain(|one| !["left-open", "first-last"].contains(&one.rule));
    }
    let broken = std::mem::take(&mut played.broken);
    (played, broken)
}

/// The smallest list that still breaks the rule: first without the end, then without halves, quarters and so on.
fn smallest(fed: &[Fed], until: Instant, breaks: impl Fn(&[Fed]) -> bool) -> Vec<Fed> {
    let mut list = fed.to_vec();
    let mut part = list.len().div_ceil(2);
    while part > 0 && Instant::now() < until {
        let (mut from, mut smaller) = (0, false);
        while from < list.len() && Instant::now() < until {
            // From the end: what comes later hangs on what came before.
            let to = list.len() - from;
            let mut without = list.clone();
            without.drain(to.saturating_sub(part)..to);
            if breaks(&without) {
                list = without;
                smaller = true;
            } else {
                from += part;
            }
        }
        if part == 1 && !smaller {
            break;
        }
        part = if part == 1 { 1 } else { part.div_ceil(2) };
    }
    list
}

struct Failure {
    seed: u64,
    broken: Broken,
    begin: Begin,
    fed: Vec<Fed>,
    seeds: BTreeSet<u64>,
}

/// The same mistake in two calls: the rule and what is wrong, without the numbers and the ids.
fn kind_of(broken: &Broken) -> String {
    let words = broken.what.split_whitespace().filter(|word| !word.contains(|c: char| c.is_ascii_digit()));
    format!("{} · {}", broken.rule, words.collect::<Vec<_>>().join(" "))
}

#[test]
fn a_thousand_calls_in_bad_weather_keep_every_rule() {
    keep_every_rule(Storm::new);
}

#[test]
fn a_thousand_calls_in_which_a_model_translates_every_line_keep_every_rule() {
    keep_every_rule(Storm::with_a_model);
}

#[test]
fn a_thousand_calls_in_which_the_first_translator_comes_and_goes_keep_every_rule() {
    keep_every_rule(Storm::with_a_translator_that_comes_back);
}

fn keep_every_rule(make: Make) {
    let sources = sources();
    let usual = if cfg!(debug_assertions) { 100 } else { 1_000 };
    let (first, count) = (number("MADAD_SEED").unwrap_or(0), number("MADAD_STORMS").unwrap_or(usual));
    // Straight to the log, also when the test passes: whoever reads it can play the same calls again.
    let _ = writeln!(std::io::stderr(), "storm: MADAD_SEED={first} MADAD_STORMS={count}");
    if count == 1 {
        return one_seed(make, first, &sources);
    }
    let next = AtomicU64::new(first);
    let failures: Mutex<BTreeMap<String, Failure>> = Mutex::default();
    let seen: Mutex<BTreeMap<&str, u64>> = Mutex::default();
    let begun = Instant::now();
    std::thread::scope(|scope| {
        for _ in 0..std::thread::available_parallelism().map_or(1, |cores| cores.get().min(4)) {
            scope.spawn(|| {
                while let seed = next.fetch_add(1, Ordering::Relaxed)
                    && seed < first + count
                {
                    let storm = make(seed, &sources);
                    let (played, broken) = judged(storm.play());
                    {
                        let mut seen = seen.lock().expect("no panic before");
                        for message in played.sent.iter().filter_map(|sent| sent.message.as_ref()) {
                            let kind = KINDS.iter().find(|kind| **kind == message.kind).unwrap_or(&"another kind");
                            *seen.entry(kind).or_insert(0) += 1;
                        }
                    }
                    let mut told = BTreeSet::new();
                    for one in broken {
                        let kind = kind_of(&one);
                        if !told.insert(kind.clone()) {
                            continue;
                        }
                        let mut failures = failures.lock().expect("no panic before");
                        let mut seeds = failures.get_mut(&kind).map(|known| std::mem::take(&mut known.seeds)).unwrap_or_default();
                        seeds.insert(seed);
                        if failures.get(&kind).is_none_or(|known| known.fed.len() > played.fed.len()) {
                            let (begin, fed) = (storm.begin.clone(), played.fed.clone());
                            failures.insert(kind, Failure { seed, broken: one, begin, fed, seeds });
                        } else if let Some(known) = failures.get_mut(&kind) {
                            known.seeds = seeds;
                        }
                    }
                }
            });
        }
    });
    let (failures, seen) = (failures.into_inner().expect("no panic"), seen.into_inner().expect("no panic"));
    println!("{count} calls in {} ms: {seen:?}", begun.elapsed().as_millis());
    for (n, (kind, Failure { seed, broken, begin, fed, seeds })) in failures.iter().enumerate() {
        println!("\n{kind}: in {} calls. Seed {seed}: {broken}", seeds.len());
        println!("  seeds: {:?}", seeds.iter().take(12).collect::<Vec<_>>());
        let breaks = |list: &[Fed]| judged(play(begin, list, &mut AsWritten)).1.iter().any(|one| kind_of(one) == *kind);
        if !breaks(fed) {
            println!("  the same inputs do not break it again");
            continue;
        }
        let list = smallest(fed, Instant::now() + Duration::from_secs(3), breaks);
        let (played, broken) = judged(play(begin, &list, &mut AsWritten));
        println!("  {} of {} inputs are enough:", list.len(), fed.len());
        list.iter().for_each(|one| println!("  {}", one.name()));
        broken.iter().filter(|one| kind_of(one) == *kind).take(3).for_each(|one| println!("  -> {one}"));
        keep(&format!("storm-{n}-{seed}.inputs.jsonl"), || write_moves(begin, &list));
        keep(&format!("storm-{n}-{seed}.jsonl"), || write(&format!("storm {seed}"), &played.sent));
    }
    assert!(failures.is_empty(), "{} kinds of mistakes in bad weather", failures.len());
    let never: Vec<&&str> = KINDS.iter().filter(|kind| !seen.contains_key(**kind)).collect();
    assert!(count < 1_000 || never.is_empty(), "a thousand calls and never {never:?}");
}

const KINDS: &[&str] = &[
    "call.state",
    "line.words",
    "line.final",
    "line.settled",
    "line.translation",
    "line.gone",
    "fact.checking",
    "fact.clear",
    "fact.ask",
    "fact.unsure",
    "fact.not_checked",
    "check.card",
    "check.gone",
    "say.text",
    "say.gone",
    "agreed.changed",
];

fn one_seed(make: Make, seed: u64, sources: &[Source]) {
    let storm = make(seed, sources);
    let (played, broken) = judged(storm.play());
    println!("seed {seed}: {}; {} inputs, {} messages", storm.came.join(", "), played.fed.len(), played.sent.len());
    played.fed.iter().for_each(|one| println!("  {}", one.name()));
    broken.iter().for_each(|one| println!("  -> {one}"));
    keep(&format!("storm-{seed}.inputs.jsonl"), || write_moves(&storm.begin, &played.fed));
    keep(&format!("storm-{seed}.jsonl"), || write(&format!("storm {seed}"), &played.sent));
    assert!(broken.is_empty(), "seed {seed} breaks {} rules", broken.len());
}

// ---- The storm itself: does it do what it says?

/// Says nothing and falls over when ear 2 answers after an ear broke.
struct Glass {
    broke: bool,
}

impl Record for Glass {
    fn take(&mut self, _: Now, input: Input) -> Vec<Out> {
        match input {
            Input::Break(_) => self.broke = true,
            Input::Settled(_) => assert!(!self.broke, "words that must not be seen"),
            _ => {}
        }
        Vec::new()
    }
    fn take_json(&mut self, now: Now, text: &str) -> Vec<Out> {
        serde_json::from_str(text).map_or(Vec::new(), |input| self.take(now, input))
    }
    fn tick(&mut self, _: Now) -> Vec<Out> {
        Vec::new()
    }
    fn next_ms(&self) -> Option<u64> {
        None
    }
    fn catch_up(&self, _: Option<u64>, _: Option<usize>) -> Vec<Message> {
        Vec::new()
    }
}

#[test]
fn every_kind_of_weather_comes_and_a_seed_is_always_the_same_call() {
    let sources = sources();
    let mut came: BTreeMap<&str, u32> = BTreeMap::new();
    let (mut inputs, mut ear_2) = (0, BTreeMap::from([(5_900, 0), (6_100, 0)]));
    for seed in 0..400 {
        let storm = Storm::new(seed, &sources);
        assert!(storm.moves.is_sorted_by_key(|one| one.at), "seed {seed}");
        if seed % 10 == 0 {
            let again = Storm::new(seed, &sources);
            assert_eq!(write_moves(&storm.begin, &storm.moves), write_moves(&again.begin, &again.moves), "seed {seed}");
        }
        inputs += storm.moves.len();
        storm.came.iter().for_each(|name| *came.entry(name).or_insert(0) += 1);
        for one in &storm.moves {
            if let What::In(Input::Settled(settled)) = &one.what
                && let Some((_, place)) = storm.end_of(&settled.line_id)
                && let Some(count) = ear_2.get_mut(&one.at.saturating_sub(storm.when(place)))
            {
                *count += 1;
            }
        }
    }
    println!("400 calls with {inputs} inputs: {came:?}; ear 2 after {ear_2:?}");
    assert!(WEATHER.iter().all(|(name, _)| came.get(name).is_some_and(|count| *count > 20)), "{came:?}");
    assert!(ear_2.values().all(|count| *count > 20), "{ear_2:?}");
}

#[test]
fn a_call_that_fails_is_made_as_small_as_it_goes() {
    let sources = sources();
    let glass = |_: &Begin, _: Now| (Glass { broke: false }, Vec::new());
    let mut failed = 0;
    for seed in 0..200 {
        let storm = Storm::new(seed, &sources);
        let played = storm.play_with(glass);
        if !played.broken.iter().any(|one| one.rule == "panic") {
            continue;
        }
        failed += 1;
        let breaks = |list: &[Fed]| play_with(glass, &storm.begin, list, &mut AsWritten).broken.iter().any(|one| one.rule == "panic");
        let list = smallest(&played.fed, Instant::now() + Duration::from_secs(20), breaks);
        let names: Vec<String> = list.iter().map(Fed::name).collect();
        assert!(list.len() == 2 && names[0].contains("break") && names[1].contains("settled"), "seed {seed}: {names:?}");
        if failed == 12 {
            return;
        }
    }
    panic!("only {failed} of 200 calls have an ear that breaks and an answer after it");
}
