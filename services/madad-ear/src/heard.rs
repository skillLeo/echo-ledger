//! From an engine's words to the record of the call (docs/MADAD_CONTRACT.md 4 and 6): each line with its words' times,
//! confidence and language and the engine's own translation, in the shapes `madad_record::input` takes.
//!
//! A turn here is what the caption path accepts as one: one a hand-over cut is one turn ([`crate::seam`]), and an echo is
//! taken back ([`crate::echo`]), its translation with it. A turn is one line, or several when it is long: [`crate::cut`]
//! says where it is cut, while it is still being spoken. Each line has a number of the ears' own, `ear_line`, which only
//! grows and is never used twice. What is told waits in [`Ears::told`], in the order it was decided.
//!
//! [`crate::FirstEar`] does the whole way for an app that has nothing of its own in between.
//!
//! A line's translation goes with its end when it is all there. One that is late follows on its own as soon as it is
//! whole, after [`TRANSLATION_WAIT`] with what has come, and again when more comes. It keeps its line's number, so it is
//! never the next line's.
//!
//! Urdu that an engine writes in Hindi letters is written in Urdu letters here, as the caption window does it: whoever
//! reads the record counts places in its text. A translation is never touched.

use std::collections::{BTreeMap, HashMap, VecDeque};
use std::sync::{Arc, Weak};

use madad_core::names::NameList;
use madad_record::input::{Break, End, Gone, GoneReason, HeardWord as KeptWord, Input, Live, OwnTranslation, Words as LineSoFar};
use madad_record::record::Side;

use crate::cut::{self, translation_share};
use crate::echo::{self, PartialShow};
use crate::first_ear::Engine;
use crate::line_sound::LineSounds;
use crate::protocol::{HeardLine, HeardTranslation, HeardWord, SttEvent, TRANSLATION_WAIT};
use crate::seam::{self, Treat};
use crate::turns::{Caption, Channel, FinalTurn, Heard};

/// Turns kept after their end, for a late translation and for an echo found out later ([`crate::turns::Turns`] looks back
/// 30 s), in ms.
const ENDED_KEPT: u64 = 60_000;

/// What the ears tell: `input` for the record of the recording `recording`.
#[derive(Clone)]
pub struct Told {
    pub recording: Arc<str>,
    pub input: Input,
}

/// One line of one stream: the start it belongs to, the side and the run in it, and its number in the run's stream. A run hears
/// both sides, and each one's lines begin at the same number.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash)]
pub struct Key {
    start: u64,
    channel: Channel,
    run: u64,
    line: u64,
}

/// A line as one stream heard it, its times on the recording's clock.
#[derive(Clone, Debug, PartialEq)]
pub struct Part {
    key: Key,
    /// Its text as the caption has it.
    text: String,
    start_ms: u64,
    end_ms: u64,
    line: HeardLine,
    /// Whose stream it is, when the app has said so.
    engine: Option<Engine>,
    /// A half that no other stream's words were joined to: it may have a rest.
    cut: bool,
}

impl Part {
    /// It is a turn of its own now, and maybe only a part of what was said.
    pub(crate) fn cut_off(&mut self) {
        self.cut = true;
    }
}

/// What became of a caption on its way to the screen.
#[derive(Clone, Debug)]
pub struct Became {
    /// A final: kept, an echo, or kept in place of an echo.
    pub heard: Heard,
    /// An in-progress line: shown, or held back as an echo.
    pub partial: Option<PartialShow>,
}

impl Default for Became {
    fn default() -> Self {
        Self { heard: Heard::Kept, partial: None }
    }
}

/// One finished line of a turn.
struct Line {
    ear_line: u64,
    /// Its words, as the record was told them.
    said: String,
    /// Up to this word of its turn.
    to: usize,
    /// How much of its last part's translation lies before that word, once it was answered.
    ours: Option<Ours>,
    /// The translation told of it last, and whether nothing more of it comes.
    told: String,
    whole: bool,
    /// When what has come of its translation goes on its own.
    due: Option<u64>,
}

/// What has come of a line's translation. `whole`: nothing more of it comes. `part`: and some of it never will.
struct Ready {
    text: String,
    whole: bool,
    part: bool,
}

/// So many translated words of this part lie before a place in it. What was answered once stays so: the line before the
/// place was told with it, and the one after it begins there.
type Ours = (Key, usize);

/// One turn of one side: being spoken, or finished and kept a while for a late translation and for an echo found out
/// later.
struct Turn {
    recording: Arc<str>,
    channel: Channel,
    side: Side,
    sounds: Arc<LineSounds>,
    /// The half a hand-over cut, closed in its stream, waiting for the rest; of a finished turn all of it.
    closed: Vec<Part>,
    now: Option<Part>,
    /// Words at its start that a line of the turn before took along (only when a second hand-over comes in one turn).
    skip: usize,
    skip_ours: Option<Ours>,
    /// The translation of the words its last line took along from the turn after it.
    over: String,
    /// Its finished lines, in the order said.
    lines: Vec<Line>,
    /// Where words begin that may be the rest of a sentence whose beginning stands in no line with them.
    rests: Vec<usize>,
    /// The number of the line being spoken, once it was told of.
    ear_line: Option<u64>,
    /// Its text as the caption path keeps it, to find it again as an echo (finished only).
    text: String,
    at: u64,
}

impl Turn {
    fn new(of: &Recording, channel: Channel, at: u64) -> Self {
        let (recording, side, sounds) = (of.name.clone(), of.side(channel), of.sounds.clone());
        Self { recording, channel, side, sounds, closed: vec![], now: None, skip: 0, skip_ours: None, over: String::new(), lines: vec![], rests: vec![], ear_line: None, text: String::new(), at }
    }

    fn parts(&self) -> impl Iterator<Item = &Part> {
        self.closed.iter().chain(&self.now)
    }

    fn part(&mut self, key: Key) -> Option<&mut Part> {
        self.closed.iter_mut().chain(&mut self.now).find(|part| part.key == key)
    }

    fn has(&self, key: Key) -> bool {
        self.parts().any(|part| part.key == key)
    }

    fn words(&self) -> impl Iterator<Item = &HeardWord> {
        self.parts().flat_map(|part| &part.line.words)
    }

    fn closed_words(&self) -> usize {
        self.closed.iter().map(|part| part.line.words.len()).sum()
    }

    /// Where the line being spoken begins.
    fn begins(&self) -> usize {
        self.lines.last().map_or(self.skip, |line| line.to)
    }

    /// `part` with the beginning that its line has here already. An engine that says no times is heard later with every message, and
    /// the line is still the same one.
    fn begun_as(&self, part: Part) -> Part {
        let begins = self.parts().find(|known| known.key == part.key && part.line.words.first().is_none_or(|word| word.start_ms.is_none()));
        Part { start_ms: begins.map_or(part.start_ms, |known| known.start_ms.min(part.start_ms)), ..part }
    }

    /// The turn is `closed` and `now` from here on. Its lines keep their places: words before a cut never change, or, with
    /// an engine that writes its turn again as it ends, are found by their times.
    fn becomes(&mut self, closed: Vec<Part>, now: Option<Part>) {
        let new: Vec<&Part> = closed.iter().chain(&now).collect();
        let place = |to: usize| {
            let (mut old_at, mut new_at) = (0, 0);
            for old in self.parts() {
                let (before, after) = (&old.line.words, new.iter().find(|part| part.key == old.key).map(|part| part.line.words.as_slice()));
                if to <= old_at + before.len() {
                    return new_at + after.map_or(0, |after| same_place(before, after, to - old_at));
                }
                old_at += before.len();
                new_at += after.map_or(0, <[_]>::len);
            }
            new_at
        };
        let (skip, places) = (place(self.skip), self.lines.iter().map(|line| place(line.to)).collect::<Vec<_>>());
        self.skip = skip;
        for (line, to) in self.lines.iter_mut().zip(places) {
            line.to = to;
        }
        (self.closed, self.now) = (closed, now);
    }

    /// Where its next line ends, if it is long enough to be cut.
    fn cut(&self, closed: bool, names: Option<&NameList>) -> Option<usize> {
        let from = self.begins();
        let settled = self.closed_words() + self.now.as_ref().map_or(0, |now| now.line.fixed);
        let words: Vec<HeardWord> = self.words().skip(from).cloned().collect();
        let at = cut::cut(&words, settled.saturating_sub(from), closed, language(words.iter()).as_deref(), names)?;
        Some(from + at)
    }

    /// The start and the end of the words `from` to `to`. Words without times have their share of the turn's.
    fn times(&self, from: usize, to: usize) -> (u64, u64) {
        let words: Vec<&HeardWord> = self.words().collect();
        let first = self.parts().next().map_or(0, |part| part.start_ms);
        let last = self.parts().last().map_or(first, |part| part.end_ms).max(first);
        let length = |words: &[&HeardWord]| words.iter().map(|word| word.text.chars().count() as u64 + 1).sum::<u64>();
        let share = |at: usize| first + (last - first) * length(&words[..at]) / length(&words).max(1);
        let start = if from == 0 { first } else { words.get(from).and_then(|word| word.start_ms).unwrap_or_else(|| share(from)) };
        let end = if to == words.len() && self.now.is_none() { last } else { words[from..to].iter().rev().find_map(|word| word.end_ms).unwrap_or_else(|| share(to)) };
        (start, end.max(start))
    }

    /// Whose engines wrote its words `from` to `to`: one name, or each of them with a `+` between them when a hand-over went from one
    /// company to another. None: nobody has said it.
    fn written_by(&self, from: usize, to: usize) -> Option<String> {
        let mut place = 0;
        let mut names = Vec::new();
        for part in self.parts() {
            let begins = place;
            place += part.line.words.len();
            if from < place && begins < to {
                names.extend(part.engine.map(Engine::name));
            }
        }
        names.sort_unstable();
        names.dedup();
        (!names.is_empty()).then(|| names.join("+"))
    }

    /// How much of the translation of each part goes to the lines cut out of it: for each place `lines` end in the part (of
    /// its words), how many translated words lie before it (none: that is not known yet, and all so far do).
    fn shares(&self, begins: usize, part: &Part) -> Vec<(usize, Option<usize>)> {
        let (words, Some(ours)) = (&part.line.words, &part.line.translation) else { return vec![] };
        let ours_so_far: Vec<(&str, usize)> = ours.text.split_whitespace().zip(&ours.words).map(|(text, word)| (text, word.after)).collect();
        let whole = ours.whole && part.line.closed;
        let (mut from, mut taken) = (0, Some(0));
        let ends = std::iter::once((self.skip, self.skip_ours)).chain(self.lines.iter().map(|line| (line.to, line.ours)));
        let mut shares: Vec<(usize, Option<usize>)> = Vec::new();
        for (to, answered) in ends.filter(|(to, _)| (begins + 1..begins + words.len()).contains(to)).map(|(to, ours)| (to - begins, ours)) {
            if to > from {
                taken = match answered.filter(|(key, _)| *key == part.key) {
                    Some((_, ours)) => Some(ours.min(ours_so_far.len())),
                    None => taken.and_then(|taken| Some(taken + translation_share(&words[from..to], &words[to..], &ours_so_far[taken..], from, whole)?)),
                };
                from = to;
            }
            shares.push((to, taken));
        }
        shares
    }

    /// Keeps every share that is known now. When its stream closes a line, all of its translation is there and a share by
    /// length comes out a little different: a word between the two answers would be in no line, or in two.
    fn keep_shares(&mut self) {
        let (mut known, mut begins) = (Vec::new(), 0);
        for part in self.parts() {
            known.extend(self.shares(begins, part).into_iter().filter_map(|(to, share)| Some((begins + to, (part.key, share?)))));
            begins += part.line.words.len();
        }
        for (place, ours) in known {
            let at_place = self.lines.iter_mut().filter(|line| line.to == place).map(|line| &mut line.ours);
            for kept in at_place.chain((self.skip == place).then_some(&mut self.skip_ours)) {
                if kept.is_none_or(|(key, _)| key != ours.0) {
                    *kept = Some(ours);
                }
            }
        }
    }

    /// The translation of its finished line `at`: what has come of it.
    fn translation(&self, at: usize) -> Ready {
        let from = if at == 0 { self.skip } else { self.lines[at - 1].to };
        let to = self.lines[at].to;
        let (mut text, mut whole, mut is_part, mut begins) = (String::new(), true, false, 0);
        for part in self.parts() {
            let ends = begins + part.line.words.len();
            if from < ends
                && to > begins
                && let Some(ours) = &part.line.translation
            {
                let shares = self.shares(begins, part);
                let upto = |place: usize| shares.iter().find(|(to, _)| *to == place).and_then(|(_, share)| *share);
                let settled: Vec<&str> = ours.text.split_whitespace().collect();
                let first = if from > begins { upto(from - begins).unwrap_or(settled.len()) } else { 0 };
                let last = if to < ends { upto(to - begins) } else { ours.whole.then_some(settled.len()) };
                whole &= last.is_some();
                is_part |= ours.part;
                text = seam::join(&text, &settled.get(first..last.unwrap_or(settled.len())).unwrap_or_default().join(" "));
            }
            begins = ends;
        }
        if at + 1 == self.lines.len() {
            text = seam::join(&text, &self.over);
        }
        Ready { text, whole, part: is_part }
    }

    /// The translation of the line being spoken, so far (none: its streams translate nothing). What follows a part whose
    /// translation is not whole yet may still move.
    fn live(&self) -> Option<Live> {
        let (from, mut begins, mut steady) = (self.begins(), 0, true);
        let mut live: Option<Live> = None;
        for part in self.parts() {
            let ends = begins + part.line.words.len();
            if from < ends
                && let Some(ours) = &part.line.translation
            {
                let first = match self.shares(begins, part).iter().find(|(to, _)| from > begins && *to == from - begins) {
                    Some((_, share)) => share.unwrap_or(ours.words.len()),
                    None => 0,
                };
                let live = live.get_or_insert(Live { fixed: vec![], moving: vec![] });
                let fixed = if steady { ours.fixed.max(first) } else { first };
                live.fixed.extend(ours.words[first..fixed].iter().map(|word| word.text.clone()));
                live.moving.extend(ours.words[fixed..].iter().map(|word| word.text.clone()));
                steady &= ours.whole && fixed == ours.words.len();
            }
            begins = ends;
        }
        live
    }

    /// The line being spoken, all its words so far (none: it has no words yet).
    fn so_far(&mut self, numbers: &mut u64) -> Option<Input> {
        let from = self.begins();
        let line: Vec<&HeardWord> = self.words().skip(from).collect();
        if line.is_empty() {
            return None;
        }
        let settled = (self.closed_words() + self.now.as_ref().map_or(0, |now| now.line.fixed)).saturating_sub(from).min(line.len());
        let texts = |words: &[&HeardWord]| words.iter().map(|word| word.text.clone()).collect();
        let words = LineSoFar {
            side: self.side,
            ear_line: 0,
            start_ms: self.times(from, from).0,
            until_ms: line.iter().rev().find_map(|word| word.end_ms),
            fixed: texts(&line[..settled]),
            moving: texts(&line[settled..]),
            lang: language(line.iter().copied()),
            dialect: None,
            speaker: speaker(line.iter().copied()),
            translation: self.live(),
            ear1: self.written_by(from, from + line.len()),
        };
        Some(Input::Words(LineSoFar { ear_line: *self.ear_line.get_or_insert_with(|| next(numbers)), ..words }))
    }

    /// The newest stream that words of its finished lines came from.
    fn newest(&self) -> Option<u64> {
        let (to, mut place) = (self.lines.last()?.to, 0);
        let is_in = |part: &&Part| {
            let begins = place;
            place += part.line.words.len();
            begins < to
        };
        self.parts().filter(is_in).map(|part| part.key.run).max()
    }

    /// The line being spoken ends before the turn's word `to`.
    fn ends(&mut self, to: usize, numbers: &mut u64, echo: bool, now: u64) -> Input {
        let from = self.begins();
        let is_end_of_half = self.now.is_none() && to == self.closed_words() && self.closed.last().is_some_and(|part| part.cut);
        let cut = is_end_of_half || self.rests.iter().any(|place| (from..to).contains(place));
        let ear_line = self.ear_line.take().unwrap_or_else(|| next(numbers));
        let (start_ms, end_ms) = self.times(from, to);
        self.lines.push(Line { ear_line, said: String::new(), to, ours: None, told: String::new(), whole: false, due: None });
        self.keep_shares();
        let Ready { text: translation, whole, part } = self.translation(self.lines.len() - 1);
        let line: Vec<&HeardWord> = self.words().skip(from).take(to - from).collect();
        let end = End {
            side: self.side,
            ear_line,
            start_ms,
            end_ms,
            text: line.iter().map(|word| word.text.as_str()).collect::<Vec<_>>().join(" "),
            words: line.iter().map(|w| KeptWord { text: w.text.clone(), start_ms: w.start_ms, end_ms: w.end_ms, conf: w.conf }).collect(),
            conf: sureness(&line),
            lang: language(line.iter().copied()),
            dialect: None,
            speaker: speaker(line.iter().copied()),
            echo: echo && line.len() < 3,
            cut,
            sound: self.sounds.of(self.channel, start_ms, end_ms),
            translation: Some(translation).filter(|text| whole && !part && !text.is_empty()),
            ear1: self.written_by(from, to),
        };
        if let Some(line) = self.lines.last_mut() {
            (line.whole, line.due) = (whole, (!whole).then_some(now + TRANSLATION_WAIT));
            line.told = end.translation.clone().unwrap_or_default();
            line.said.clone_from(&end.text);
        }
        Input::End(end)
    }

    /// The late translations of its finished lines that go now: those that are whole, and those that waited long enough,
    /// with all that has come.
    fn late(&mut self, now: u64) -> Vec<Input> {
        self.keep_shares();
        let mut told = Vec::new();
        for at in 0..self.lines.len() {
            // What goes with a line that was cut is decided once; the end of a turn may get more.
            if self.lines[at].whole && (at + 1 < self.lines.len() || self.now.is_some()) {
                continue;
            }
            let Ready { text, whole, part } = self.translation(at);
            let (side, line) = (self.side, &mut self.lines[at]);
            if !whole && line.due.is_some_and(|due| due > now) {
                continue;
            }
            (line.whole, line.due) = (whole, None);
            if !text.is_empty() && text != line.told {
                line.told.clone_from(&text);
                told.push(Input::OwnTranslation(OwnTranslation { side, ear_line: line.ear_line, made_from: line.said.clone(), text, part: part || !whole }));
            }
        }
        told
    }

    fn due(&self) -> Option<u64> {
        self.lines.iter().filter_map(|line| line.due).min()
    }

    /// Its lines from the `first` on are taken back, the one being spoken too.
    fn gone(&mut self, first: usize, reason: GoneReason) -> Vec<Input> {
        let numbers: Vec<u64> = self.lines.drain(first.min(self.lines.len())..).map(|line| line.ear_line).chain(self.ear_line.take()).collect();
        numbers.into_iter().map(|ear_line| Input::Gone(Gone { side: self.side, ear_line, reason })).collect()
    }
}

/// Where a cut after `to` of the words `before` lies in `after`, the same words as the engine has them now.
fn same_place(before: &[HeardWord], after: &[HeardWord], to: usize) -> usize {
    if after.len() >= to && before[..to].iter().zip(after).all(|(old, new)| old.text == new.text) {
        return to;
    }
    match before[..to].iter().rev().find_map(|word| word.end_ms) {
        Some(end) => after.iter().take_while(|word| word.start_ms.is_none_or(|start| start < end)).count(),
        None => to.min(after.len()),
    }
}

/// The next number of a line.
fn next(numbers: &mut u64) -> u64 {
    *numbers += 1;
    *numbers
}

/// The line `ear_line` of a stream that broke in the middle of it.
struct Again {
    start: u64,
    recording: Arc<str>,
    ear_line: u64,
}

/// What the streams of one side began, each before the next one took over, and what has no end in their words. The first
/// words of the next stream may be the rest of it: "We do not", and then "agree to this price.".
#[derive(Default)]
struct Begun {
    /// The newest stream with a finished line. What the streams before it began has had its rest.
    newest: u64,
    /// Each stream with such words, and where they ended when they went as a half. None: the stream hasn't finished them.
    streams: BTreeMap<u64, Option<u64>>,
}

impl Begun {
    fn add(&mut self, run: u64, to: Option<u64>) {
        if run >= self.newest {
            let known = self.streams.entry(run).or_insert(to);
            *known = known.and(to);
        }
    }

    /// Stream `run` has nothing unfinished now.
    fn finished(&mut self, run: u64) {
        self.streams.retain(|stream, to| *stream != run || to.is_some());
    }

    /// Where in `turn` such a rest begins: at the first word of a later stream. Not behind a half with a pause of
    /// [`seam::QUIET`] after it: both streams heard that nothing was said there.
    fn rests(&self, turn: &Turn) -> Vec<usize> {
        let rest_of = |(run, to): (&u64, &Option<u64>)| {
            let part = turn.parts().find(|part| part.key.run > *run)?;
            let place = turn.parts().take_while(|before| before.key != part.key).map(|before| before.line.words.len()).sum::<usize>();
            let start = part.line.words.first().and_then(|word| word.start_ms);
            let is_later = to.zip(start).is_some_and(|(to, start)| start >= to + seam::QUIET);
            (!is_later).then_some(place)
        };
        self.streams.iter().filter_map(rest_of).collect()
    }

    /// Lines of `turn` have ended.
    fn had(&mut self, turn: &Turn) {
        if let Some(run) = turn.newest() {
            self.newest = self.newest.max(run);
            self.streams.retain(|stream, _| *stream >= run);
        }
    }
}

/// The ears of an app: every recording's lines. Whoever feeds them reads [`Self::told`] after each step.
#[derive(Default)]
pub struct Ears {
    starts: u64,
    /// The streams that hear now, of each start.
    hearing: HashMap<u64, usize>,
    /// The highest number a line has.
    ear_lines: u64,
    told: Vec<Told>,
    /// The names of the call: a line is never cut inside one.
    names: Option<NameList>,
    open: HashMap<(u64, Channel), Turn>,
    /// Also turns that the next words of their side overtook before their stream closed them ([`Ears::overtaken`]).
    ended: VecDeque<Turn>,
    /// The line a side was in the middle of when its stream broke, until its words come again.
    again: HashMap<Channel, Again>,
    /// Of each side: what its streams began to say and did not finish.
    begun: HashMap<(u64, Channel), Begun>,
    /// How the recording sounded lately, for as long as somebody uses it.
    sounds: Weak<LineSounds>,
    /// The recording that was left last ([`Self::leave`]): its last words may still come.
    left: Option<Arc<str>>,
}

/// One start of a recording's streams.
#[derive(Clone)]
pub struct Recording {
    start: u64,
    name: Arc<str>,
    everybody: bool,
    sounds: Arc<LineSounds>,
}

impl Recording {
    /// Where the sound of the recording is measured, for its lines.
    pub fn sounds(&self) -> &Arc<LineSounds> {
        &self.sounds
    }

    fn side(&self, channel: Channel) -> Side {
        match channel {
            _ if self.everybody => Side::Both,
            Channel::Mic => Side::Me,
            Channel::System => Side::Them,
        }
    }

    /// From when to when `words` were said, when their end asks for [`OtherSide`]: a turn of one or two words. A device that has to wait
    /// for its levels asks them before it holds the ears, and only then.
    pub fn asks_for(&self, words: &seam::Words) -> Option<(u64, u64)> {
        self.asks(&words.parts, words.start_ms, words.end_ms)
    }

    /// The same of the turn that ends with `part`, as [`Ear::became`] ends it.
    pub fn asks_for_end(&self, part: &Part, treat: &Treat) -> Option<(u64, u64)> {
        match treat {
            _ if !part.line.closed => None,
            Treat::ShownOnly => None,
            Treat::Joined { kept, .. } => self.asks_for(kept),
            _ => self.asks(std::slice::from_ref(part), part.start_ms, part.end_ms),
        }
    }

    fn asks(&self, parts: &[Part], start_ms: u64, end_ms: u64) -> Option<(u64, u64)> {
        let words = parts.iter().map(|part| part.line.words.len()).sum::<usize>();
        (!self.everybody && !parts.is_empty() && words < 3).then_some((start_ms, end_ms))
    }
}

/// Whether the side that is not `channel`'s was the loud one over a line that ended just now, said from the one to the other
/// ms of the recording. A line of one or two words is too short to be found out as an echo, so it is only marked.
pub type OtherSide<'a> = &'a dyn Fn(Channel, u64, u64) -> bool;

impl Ears {
    /// What was told since the last time, in its order.
    pub fn told(&mut self) -> Vec<Told> {
        std::mem::take(&mut self.told)
    }

    /// A new one for a call whose lines have numbers up to `line` already.
    pub fn after(line: u64) -> Self {
        Self { ear_lines: line, ..Self::default() }
    }

    /// The highest number a line has.
    pub fn newest(&self) -> u64 {
        self.ear_lines
    }

    /// The names of the call from here on: people, companies, places, products.
    pub fn names(&mut self, names: NameList) {
        self.names = Some(names);
    }

    /// Every word of `recording` goes now, and those that still come are nobody's: a call that keeps nothing is over.
    pub fn leave(&mut self, recording: &str) {
        self.open.retain(|_, turn| *turn.recording != *recording);
        self.ended.retain(|turn| *turn.recording != *recording);
        self.again.retain(|_, line| *line.recording != *recording);
        self.told.retain(|told| *told.recording != *recording);
        self.left = Some(recording.into());
    }

    fn has_left(&self, of: &Recording) -> bool {
        self.left.as_ref() == Some(&of.name)
    }

    /// The streams of `recording` start (or start again after a break). `everybody`: its one microphone hears everybody.
    pub fn start(&mut self, recording: &str, everybody: bool) -> Recording {
        self.starts += 1;
        // What the streams before left unfinished stays so; its finished lines may still get their translation.
        let left: Vec<Turn> = self.open.drain().map(|(_, turn)| turn).filter(|turn| !turn.lines.is_empty()).collect();
        self.ended.extend(left);
        self.begun.clear();
        // Streams that start again in the same recording go on with what was measured before.
        let sounds = self.sounds.upgrade().filter(|sounds| sounds.recording() == recording).unwrap_or_else(|| Arc::new(LineSounds::new(recording)));
        self.sounds = Arc::downgrade(&sounds);
        Recording { start: self.starts, name: recording.into(), everybody, sounds }
    }

    /// The ear on the stream of `channel` in run `run` of `of`.
    pub fn ear(&mut self, of: &Recording, channel: Channel, run: u64) -> Ear {
        *self.hearing.entry(of.start).or_default() += 1;
        Ear { of: of.clone(), channel, run, engine: None, line: None, bare: 0 }
    }

    /// At `now`: the translations that have waited long enough go with what has come, and lines nothing more can come
    /// for are forgotten. Returns when to ask again.
    pub fn tick(&mut self, now: u64) -> Option<u64> {
        self.forget(now);
        let due = |turn: &&mut Turn| turn.due().is_some_and(|due| due <= now);
        let late: Vec<_> = self.open.values_mut().chain(self.ended.iter_mut()).filter(due).map(|turn| (turn.recording.clone(), turn.late(now))).collect();
        for (recording, told) in late {
            self.tell(&recording, told);
        }
        self.next()
    }

    /// When something happens next by itself: a translation goes with what has come, a turn is forgotten.
    pub fn next(&self) -> Option<u64> {
        let forgotten = self.ended.iter().filter(|turn| turn.due().is_none()).map(|turn| turn.at + ENDED_KEPT);
        self.open.values().chain(&self.ended).filter_map(Turn::due).chain(forgotten).min()
    }

    /// Lines the ears still know, the ones being spoken too.
    pub fn lines(&self) -> usize {
        self.open.values().chain(&self.ended).map(|turn| turn.lines.len() + usize::from(turn.ear_line.is_some())).sum()
    }

    /// `words`, a cut half that waited for the rest of its turn in vain, was kept on its own, and `heard` became of it.
    pub fn kept(&mut self, of: &Recording, channel: Channel, words: &seam::Words, heard: &Heard, other_side: OtherSide, now: u64) {
        self.end(of, channel, words, heard, other_side, now);
    }
}

/// The ear on one stream: what it said between two captions.
pub struct Ear {
    of: Recording,
    channel: Channel,
    run: u64,
    /// Whose stream it is, when the app has said so ([`Self::written_by`]).
    engine: Option<Engine>,
    /// The words of the caption that comes next.
    line: Option<HeardLine>,
    /// Lines ended by captions that came without words (an engine whose words are not read yet).
    bare: u64,
}

impl Ear {
    fn key(&self, line: u64) -> Key {
        Key { start: self.of.start, channel: self.channel, run: self.run, line }
    }

    pub fn recording(&self) -> &Recording {
        &self.of
    }

    /// The same on a stream of `engine`: every line says whose words it has.
    pub fn written_by(self, engine: Engine) -> Self {
        Self { engine: Some(engine), ..self }
    }

    /// The words behind the captions, as the stream tells them: those of the caption that comes next wait for it, and
    /// what changed without one goes to its line now. The stream began `base_ms` into the recording; `moved_on`: another
    /// run hears the side now, and this one only finishes its last line.
    pub fn words(&mut self, ears: &mut Ears, event: SttEvent, base_ms: u64, moved_on: bool, now: u64) {
        if let SttEvent::Line(line) = &event
            && moved_on
            && !line.closed
            && !line.words.is_empty()
        {
            // Nobody is shown them any more, and they were said.
            ears.begun.entry((self.of.start, self.channel)).or_default().add(self.run, None);
        }
        match event {
            SttEvent::Line(line) if line.captioned => self.line = Some(on_the_recording(*line, base_ms)),
            SttEvent::Line(line) if line.closed => ears.taken_back(self.channel, self.key(line.n), GoneReason::Empty),
            SttEvent::Line(line) if line.again => {
                if !moved_on {
                    ears.said_again(self.channel, self.key(line.n), &on_the_recording(*line, base_ms));
                }
            }
            SttEvent::Line(line) if !moved_on => {
                let key = self.key(line.n);
                ears.more(self.channel, key, on_the_recording(*line, base_ms), now);
            }
            SttEvent::Translated { line, translation } => ears.translated(self.channel, self.key(line), translation, now),
            _ => {}
        }
    }

    /// `caption` (on the recording's clock) with the words behind it; `rec_ms` is that clock now. A caption whose words the
    /// engine didn't send has them from its text, with nothing known about them.
    pub fn part(&mut self, caption: &Caption, rec_ms: u64) -> Option<Part> {
        let (text, times) = match caption {
            Caption::Partial { text } => (text, None),
            Caption::Final { text, start_ms, end_ms } => (text, Some((*start_ms, *end_ms))),
        };
        if text.trim().is_empty() {
            return None;
        }
        let line = self.line.take().unwrap_or_else(|| {
            let words: Vec<_> = text.split_whitespace().map(|word| HeardWord { text: in_urdu_letters(word), ..HeardWord::default() }).collect();
            let closed = times.is_some();
            let line = HeardLine { n: self.bare + 1, fixed: if closed { words.len() } else { 0 }, words, translation: None, closed, captioned: true, again: false };
            self.bare += u64::from(closed);
            line
        });
        let start = line.words.iter().find_map(|word| word.start_ms).unwrap_or(rec_ms);
        let (start_ms, end_ms) = times.unwrap_or((start, start));
        Some(Part { key: self.key(line.n), text: text.clone(), start_ms, end_ms, line, engine: self.engine, cut: false })
    }

    /// The caption of `part` went its way: `treat` is what the hand-over made of it, `became` what the echo filter did.
    #[allow(clippy::too_many_arguments)]
    pub fn became(&self, ears: &mut Ears, mut part: Part, treat: &Treat, became: &Became, moved_on: bool, other_side: OtherSide, now: u64) {
        if part.line.closed {
            ears.begun.entry((self.of.start, self.channel)).or_default().finished(self.run);
        }
        match (part.line.closed, treat) {
            // An unfinished line, or a first line of the next run, that waits for the last run's words.
            (false, Treat::ShownOnly) => {}
            (true, Treat::ShownOnly) if !moved_on => {}
            (true, Treat::ShownOnly) => ears.half(&self.of, self.channel, part, now),
            (true, Treat::Joined { kept, .. }) => ears.end(&self.of, self.channel, kept, &became.heard, other_side, now),
            (true, _) => {
                // The last words of a stream whose sound went on in the next one, too late to be joined to anything.
                part.cut |= moved_on;
                let words = seam::Words { text: part.text.clone(), start_ms: part.start_ms, end_ms: part.end_ms, parts: vec![part] };
                ears.end(&self.of, self.channel, &words, &became.heard, other_side, now);
            }
            (false, treat) => ears.so_far(&self.of, self.channel, part, matches!(treat, Treat::Partial { .. }), became.partial.as_ref(), now),
        }
    }

    /// Where the last finished line of the turn being spoken ends on the recording's clock: a long turn is cut while it is
    /// still being said. None: nothing of it is finished.
    pub fn finished_to(&self, ears: &Ears) -> Option<u64> {
        let turn = ears.open.get(&(self.of.start, self.channel))?;
        let to = turn.lines.last()?.to;
        Some(turn.times(turn.lines.len().checked_sub(2).map_or(turn.skip, |before| turn.lines[before].to), to).1)
    }

    /// The stream broke, and the sound of what it had not finished is heard again: the line it was in the middle of stays as
    /// it is until its words come again, and is taken back then. Told before [`Self::ended`]. Returns the finished lines of
    /// the turn it was in, as the turn they are now: the rest of it comes as another.
    pub fn heard_again(&self, ears: &mut Ears) -> Option<seam::Words> {
        let Ears { open, again, .. } = ears;
        let turn = open.get_mut(&(self.of.start, self.channel))?;
        if let Some(ear_line) = turn.ear_line {
            again.insert(self.channel, Again { start: self.of.start, recording: self.of.name.clone(), ear_line });
        }
        let to = turn.lines.last()?.to;
        let text = turn.words().skip(turn.skip).take(to - turn.skip).map(|word| word.text.as_str()).collect::<Vec<_>>().join(" ");
        let (start_ms, end_ms) = turn.times(turn.skip, to);
        turn.text.clone_from(&text);
        Some(seam::Words { text, start_ms, end_ms, parts: vec![] })
    }

    /// The stream ended. `lost`: its run was the one that hears, and nothing hears this side until the next start.
    pub fn ended(&self, ears: &mut Ears, lost: bool) {
        let of = &self.of;
        let unfinished = ears.open.get(&(of.start, self.channel)).and_then(|open| open.now.as_ref()).is_some_and(|part| part.key.run == self.run);
        if lost || unfinished {
            ears.tell(&of.name, [Input::Break(Break { side: of.side(self.channel) })]);
        }
        let hearing = ears.hearing.entry(of.start).or_default();
        *hearing = hearing.saturating_sub(1);
        if *hearing == 0 {
            // Nothing hears for this start any more: what was being said is never finished. Its finished lines may still
            // get their translation.
            ears.hearing.remove(&of.start);
            ears.begun.retain(|(start, _), _| *start != of.start);
            let left: Vec<Turn> = ears.open.extract_if(|(start, _), _| *start == of.start).map(|(_, turn)| turn).filter(|turn| !turn.lines.is_empty()).collect();
            ears.ended.extend(left);
        }
    }
}

/// A line's times from the start of its stream, on the recording's clock, and its Urdu in Urdu letters.
fn on_the_recording(mut line: HeardLine, base_ms: u64) -> HeardLine {
    for word in &mut line.words {
        if has_hindi_letters(&word.text) {
            word.text = in_urdu_letters(&word.text);
        }
        if word.lang.as_deref() == Some("hi") {
            word.lang = Some("ur".into());
        }
        word.start_ms = word.start_ms.map(|at| base_ms + at);
        word.end_ms = word.end_ms.map(|at| base_ms + at);
    }
    line
}

/// The name most of the words have (the first of two that are as common).
fn most<'a>(names: impl Iterator<Item = &'a str>) -> Option<String> {
    let mut counts: Vec<(&str, usize)> = Vec::new();
    for name in names {
        match counts.iter_mut().find(|(known, _)| *known == name) {
            Some((_, count)) => *count += 1,
            None => counts.push((name, 1)),
        }
    }
    let highest = counts.iter().map(|(_, count)| *count).max()?;
    counts.into_iter().find(|(_, count)| *count == highest).map(|(name, _)| name.to_string())
}

/// An engine's name for a voice as the record writes it: `s1`, `s2`.
/// None: it names nobody ("UNKNOWN").
fn voice(name: &str) -> Option<String> {
    let number = match name.as_bytes() {
        [letter @ (b'A'..=b'Z' | b'a'..=b'z')] => (letter.to_ascii_uppercase() - b'A' + 1).to_string(),
        _ => name.trim_start_matches(|c: char| !c.is_ascii_digit()).to_string(),
    };
    (!number.is_empty()).then(|| format!("s{number}"))
}

fn language<'a>(words: impl Iterator<Item = &'a HeardWord>) -> Option<String> {
    most(words.filter_map(|word| word.lang.as_deref()))
}

fn speaker<'a>(words: impl Iterator<Item = &'a HeardWord>) -> Option<String> {
    most(words.filter_map(|word| word.speaker.as_deref())).and_then(|name| voice(&name))
}

/// How sure the engine was of a line: the mean of its words (none when it says so of none of them).
fn sureness(words: &[&HeardWord]) -> Option<f64> {
    let known: Vec<f64> = words.iter().filter_map(|word| word.conf).collect();
    (!known.is_empty()).then(|| (known.iter().sum::<f64>() / known.len() as f64 * 1000.0).round() / 1000.0)
}

impl Ears {
    fn tell(&mut self, recording: &Arc<str>, told: impl IntoIterator<Item = Input>) {
        self.told.extend(told.into_iter().map(|input| Told { recording: recording.clone(), input }));
    }

    fn forget(&mut self, now: u64) {
        self.ended.retain(|turn| turn.due().is_some() || now.saturating_sub(turn.at) < ENDED_KEPT);
    }

    /// The turn being spoken went on: the lines it is long enough for end, then the rest as it is now.
    fn went_on(&mut self, at: (u64, Channel), now: u64) {
        let Self { open, ear_lines, names, begun, .. } = self;
        let Some(turn) = open.get_mut(&at) else { return };
        let begun = begun.entry(at).or_default();
        turn.rests = begun.rests(turn);
        let mut told = Vec::new();
        while let Some(to) = turn.cut(false, names.as_ref()) {
            told.push(turn.ends(to, ear_lines, false, now));
        }
        begun.had(turn);
        told.extend(turn.late(now));
        told.extend(turn.so_far(ear_lines));
        let recording = turn.recording.clone();
        self.tell(&recording, told);
    }

    /// Late words of an engine that says no times stand before the words of the streams after theirs: those were said later.
    fn in_its_place(&self, part: Part) -> Part {
        // The record moves a line that begins this very moment back by a little.
        const BEFORE: u64 = 10;
        if part.line.words.first().is_some_and(|word| word.start_ms.is_some()) {
            return part;
        }
        let is_after = |other: &&Part| (other.key.start, other.key.channel) == (part.key.start, part.key.channel) && other.key.run > part.key.run;
        let after = self.open.values().chain(&self.ended).flat_map(Turn::parts).filter(is_after).map(|other| other.start_ms).min();
        Part { start_ms: after.map_or(part.start_ms, |after| part.start_ms.min(after.saturating_sub(BEFORE))), ..part }
    }

    /// The words of a line its stream broke in come again with the next stream: the old ones go.
    fn comes_again(&mut self, of: &Recording, channel: Channel) {
        if let Some(line) = self.again.remove(&channel).filter(|line| line.recording == of.name) {
            if line.start == of.start {
                self.again.insert(channel, line);
                return;
            }
            self.tell(&of.name, [Input::Gone(Gone { side: of.side(channel), ear_line: line.ear_line, reason: GoneReason::Empty })]);
        }
    }

    /// Other words of this side go to the record now, and its stream never closed the turn being spoken. The record ends that
    /// line with the words it has. The stream may still bring its last words, and what was cut from it its translation.
    fn overtake(&mut self, at: (u64, Channel), now: u64) {
        let was_told = |turn: &Turn| turn.ear_line.is_some() || !turn.lines.is_empty();
        self.ended.extend(self.open.remove(&at).filter(was_told).map(|turn| Turn { at: now, ..turn }));
    }

    /// The turn being spoken, taken out, when it is such a one.
    fn take_open(&mut self, at: (u64, Channel), is_it: impl FnOnce(&Turn) -> bool) -> Option<Turn> {
        if self.open.get(&at).is_some_and(is_it) { self.open.remove(&at) } else { None }
    }

    /// The turn that the line `key` is in, when others overtook it: its last words are here now.
    fn overtaken(&mut self, key: Key) -> Option<Turn> {
        let at = self.ended.iter().rposition(|turn| turn.now.as_ref().is_some_and(|part| part.key == key))?;
        self.ended.remove(at)
    }

    /// The turn `part` is in now: the one it was in, the one the cut half before it began (`joins`), or a new one.
    fn hears(&mut self, of: &Recording, channel: Channel, part: Part, joins: bool, now: u64) {
        self.comes_again(of, channel);
        let at = (of.start, channel);
        if !self.open.get(&at).is_some_and(|turn| turn.has(part.key) || (joins && !turn.closed.is_empty())) {
            self.overtake(at, now);
            self.open.insert(at, Turn::new(of, channel, now));
        }
        if let Some(turn) = self.open.get_mut(&at) {
            let part = turn.begun_as(part);
            let closed = turn.closed.iter().filter(|half| half.key != part.key).cloned().collect();
            turn.becomes(closed, Some(part));
        }
    }

    /// More of the turn being spoken. One held back as an echo is told nothing of; one that was told of before goes.
    #[allow(clippy::too_many_arguments)]
    fn so_far(&mut self, of: &Recording, channel: Channel, part: Part, joins: bool, shown: Option<&PartialShow>, now: u64) {
        if self.has_left(of) {
            return;
        }
        match shown {
            Some(PartialShow::Nothing) => {}
            Some(PartialShow::Clear) => self.taken_back(channel, part.key, GoneReason::Echo),
            Some(PartialShow::Show(_)) | None => {
                self.begun.entry((of.start, channel)).or_default().add(part.key.run, None);
                self.hears(of, channel, part, joins, now);
                self.went_on((of.start, channel), now);
            }
        }
    }

    /// Words of the turn being spoken settled, or its translation went on, with no new caption.
    fn more(&mut self, channel: Channel, key: Key, line: HeardLine, now: u64) {
        let at = (key.start, channel);
        let Some(turn) = self.open.get_mut(&at) else { return };
        let Some(part) = turn.now.as_ref().filter(|part| part.key == key) else { return };
        let part = Part { line, ..part.clone() };
        turn.becomes(turn.closed.clone(), Some(part));
        self.went_on(at, now);
    }

    /// The engine's next answer says `line` as it was. The record gets the line being spoken once more, and nothing else
    /// happens: no line ends by it. Words that never went to it (an echo held back, a line that waits at a hand-over) do not
    /// go now either.
    fn said_again(&mut self, channel: Channel, key: Key, line: &HeardLine) {
        let Self { open, ear_lines, .. } = self;
        let Some(turn) = open.get_mut(&(key.start, channel)) else { return };
        let went = |part: &Part| part.key == key && part.line.words.iter().map(|word| &word.text).eq(line.words.iter().map(|word| &word.text));
        if !turn.now.as_ref().is_some_and(went) {
            return;
        }
        let (recording, told) = (turn.recording.clone(), turn.so_far(ear_lines));
        self.tell(&recording, told);
    }

    /// A half a hand-over cut: its turn goes on in the next run.
    fn half(&mut self, of: &Recording, channel: Channel, part: Part, now: u64) {
        if self.has_left(of) {
            return;
        }
        let part = self.in_its_place(part);
        let at = (of.start, channel);
        let rest = self.take_open(at, |turn| turn.now.as_ref().is_some_and(|now| now.key.run > part.key.run));
        if let Some(mut rest) = rest {
            // It comes so late that the record has the first words of the rest as a line already. All of it is one turn: what
            // was told of both goes, and the turn is told from its beginning.
            let mut turn = self.overtaken(part.key).unwrap_or_else(|| Turn::new(of, channel, now));
            let mut told = turn.gone(usize::MAX, GoneReason::Empty);
            told.extend(rest.gone(0, GoneReason::Empty));
            turn.becomes(vec![part], rest.now);
            self.open.insert(at, turn);
            self.tell(&of.name, told);
            self.went_on(at, now);
            return;
        }
        self.hears(of, channel, part, false, now);
        if let Some(turn) = self.open.get_mut(&(of.start, channel)) {
            let half = turn.now.take();
            turn.closed.extend(half);
        }
        self.went_on((of.start, channel), now);
    }

    /// The unfinished words `key` are taken back, when they were told of: an echo, or nothing after all (their stream
    /// closed the line without a word). The lines they are in go, and what a cut half before them said goes on without
    /// them.
    fn taken_back(&mut self, channel: Channel, key: Key, reason: GoneReason) {
        let at = (key.start, channel);
        self.begun.entry(at).or_default().finished(key.run);
        if let Some(mut turn) = self.overtaken(key) {
            let told = turn.gone(if turn.closed.is_empty() { 0 } else { usize::MAX }, reason);
            self.tell(&turn.recording, told);
            return;
        }
        let Self { open, ear_lines, .. } = self;
        let Some(turn) = open.get_mut(&at).filter(|turn| turn.now.as_ref().is_some_and(|now| now.key == key)) else { return };
        let half = turn.closed_words();
        let first = turn.lines.iter().position(|line| line.to > half);
        let recording = turn.recording.clone();
        let mut told = Vec::new();
        if first.is_some() || turn.begins() >= half {
            told = turn.gone(first.unwrap_or(usize::MAX), reason);
        }
        turn.now = None;
        if turn.closed.is_empty() {
            open.remove(&at);
        } else {
            told.extend(turn.so_far(ear_lines));
        }
        self.tell(&recording, told);
    }

    /// The turn `words` is finished. An echo is taken back; the echo it takes the place of goes first.
    fn end(&mut self, of: &Recording, channel: Channel, words: &seam::Words, heard: &Heard, other_side: OtherSide, now: u64) {
        if self.has_left(of) {
            return;
        }
        if words.parts.is_empty() {
            return;
        }
        self.comes_again(of, channel);
        // Few words, and the other side was the loud one.
        let echo = of.asks_for(words).is_some_and(|(from, to)| other_side(channel, from, to));
        let at = (of.start, channel);
        let open = self.take_open(at, |turn| words.parts.iter().any(|part| turn.has(part.key)));
        // The last words of a stream, when the record has words of the next one already.
        let late = if open.is_none() { words.parts.iter().find_map(|part| self.overtaken(part.key)) } else { None };
        let is_late = late.is_some();
        let mut turn = open.or(late).unwrap_or_else(|| Turn::new(of, channel, now));
        if let Heard::Echo { .. } = heard {
            let told = turn.gone(0, GoneReason::Echo);
            self.tell(&of.name, told);
            return;
        }
        if let Heard::Replaced { echo } = heard {
            self.ended_was_an_echo(of, echo);
        }
        // The words of an older stream wait no longer: these ones overtake them.
        if self.open.get(&at).and_then(|open| open.now.as_ref()).is_some_and(|now| words.parts.iter().all(|part| part.key.run > now.key.run)) {
            self.overtake(at, now);
        }
        let mut told = Vec::new();
        if is_late {
            // The record ended the line with what it had by then. All of its words come in one line now.
            told = turn.gone(usize::MAX, GoneReason::Empty);
        }
        // A half that waited for the rest of its turn may have got more of its translation meanwhile.
        let known = |part: &Part| Part { cut: part.cut, ..turn.closed.iter().find(|half| half.key == part.key).unwrap_or(part).clone() };
        let parts: Vec<Part> = words.parts.iter().map(|part| self.in_its_place(turn.begun_as(known(part)))).collect();
        // The words after them are another turn's: a second hand-over came, and this half is kept on its own.
        turn.keep_shares();
        let rest = turn.now.take_if(|now| parts.iter().all(|part| part.key != now.key));
        if let Some(rest) = rest {
            let skip = turn.begins().saturating_sub(turn.closed_words());
            // The last line took words of theirs along, and keeps their translation: its share, or all there is so far when
            // that is not known yet.
            let settled: Vec<&str> = rest.line.translation.iter().flat_map(|ours| ours.text.split_whitespace()).collect();
            let share = turn.lines.last().and_then(|line| line.ours).filter(|(key, _)| *key == rest.key).map_or(settled.len(), |(_, share)| share.min(settled.len()));
            let skip_ours = (skip > 0).then_some((rest.key, share));
            turn.over = settled[..skip_ours.map_or(0, |(_, share)| share)].join(" ");
            let goes_on = turn.begins() >= turn.closed_words();
            let ear_line = if goes_on { turn.ear_line.take() } else { None };
            turn.lines.iter_mut().for_each(|line| line.to = line.to.min(turn.closed.iter().map(|part| part.line.words.len()).sum()));
            self.open.insert(at, Turn { now: Some(rest), skip, skip_ours, ear_line, ..Turn::new(of, channel, now) });
        }
        turn.becomes(parts, None);
        (turn.text, turn.at) = (words.text.clone(), now);
        let Self { ear_lines, names, begun, .. } = self;
        let begun = begun.entry(at).or_default();
        turn.rests = begun.rests(&turn);
        while let Some(to) = turn.cut(true, names.as_ref()) {
            told.push(turn.ends(to, ear_lines, false, now));
        }
        let all = turn.closed_words();
        if turn.begins() < all {
            told.push(turn.ends(all, ear_lines, echo, now));
            if let Some(half) = turn.closed.last().filter(|part| part.cut) {
                begun.add(half.key.run, Some(half.end_ms));
            }
        } else {
            told.extend(turn.gone(usize::MAX, GoneReason::Empty));
        }
        begun.had(&turn);
        told.extend(turn.late(now));
        self.tell(&of.name, told);
        self.ended.push_back(turn);
        self.forget(now);
    }

    /// A turn kept before turned out to be the echo of the one that ends now.
    fn ended_was_an_echo(&mut self, of: &Recording, echo: &FinalTurn) {
        let found = self.ended.iter().rposition(|turn| turn.recording == of.name && turn.channel == echo.channel && turn.text == echo.text);
        if let Some(mut turn) = found.and_then(|at| self.ended.remove(at)) {
            let told = turn.gone(0, GoneReason::Echo);
            self.tell(&of.name, told);
        }
    }

    /// More of the translation of a line its stream has closed: of a half that still waits for its rest, or of a turn that
    /// is finished.
    fn translated(&mut self, channel: Channel, key: Key, translation: HeardTranslation, now: u64) {
        let at = (key.start, channel);
        if let Some(half) = self.open.get_mut(&at).and_then(|turn| turn.closed.iter_mut().find(|half| half.key == key)) {
            half.line.translation = Some(translation);
            self.went_on(at, now);
            return;
        }
        let Some(turn) = self.ended.iter_mut().rev().find(|turn| turn.has(key)) else { return };
        if let Some(part) = turn.part(key) {
            part.line.translation = Some(translation);
        }
        let (recording, told) = (turn.recording.clone(), turn.late(now));
        self.tell(&recording, told);
    }
}

/// Whether the side that is not `channel`'s was the louder one, from both sides' levels over a line (pure): no level, no
/// answer.
pub fn is_the_other_side(channel: Channel, levels: [Option<f32>; 2]) -> bool {
    levels.iter().all(Option::is_some) && echo::said_on(levels) != channel
}

/// Urdu speech that an engine took for Hindi.
fn has_hindi_letters(text: &str) -> bool {
    text.chars().any(|c| ('\u{0900}'..='\u{097f}').contains(&c))
}

/// `text` with Urdu that an engine wrote in Hindi letters in Urdu letters, letter by letter, as the caption window writes
/// it (`desktop/src/lib/devanagari.ts`, whose own tests stand in `tests/heard.rs`). Anything else stays as it is.
pub fn in_urdu_letters(text: &str) -> String {
    if !has_hindi_letters(text) {
        return text.to_string();
    }
    const DOT: char = '\u{093c}';
    let is_letter = |c: Option<&char>| c.is_some_and(|c| ('\u{0900}'..='\u{0963}').contains(c) || ('\u{0971}'..='\u{097f}').contains(c));
    let chars: Vec<char> = text.chars().collect();
    let mut urdu = String::with_capacity(text.len());
    let mut at = 0;
    while at < chars.len() {
        let c = chars[at];
        let starts = !is_letter(at.checked_sub(1).and_then(|before| chars.get(before)));
        let dotted = chars.get(at + 1) == Some(&DOT);
        let ends = !is_letter(chars.get(at + 1 + usize::from(dotted)));
        at += 1;
        // A consonant with a dot under it is another letter, written as one sign or as two.
        if let Some(letter) = with_dot(c, dotted) {
            urdu.push_str(letter);
            at += usize::from(dotted);
            continue;
        }
        let letter = match c {
            'क' => "ک", 'ख' => "کھ", 'ग' => "گ", 'घ' => "گھ", 'ङ' | 'ञ' | 'ण' | 'न' => "ن",
            'च' => "چ", 'छ' => "چھ", 'ज' => "ج", 'झ' => "جھ", 'ट' => "ٹ", 'ठ' => "ٹھ", 'ड' => "ڈ", 'ढ' => "ڈھ",
            'त' => "ت", 'थ' => "تھ", 'द' => "د", 'ध' => "دھ", 'प' => "پ", 'फ' => "پھ", 'ब' => "ب", 'भ' => "بھ",
            'म' => "م", 'य' => "ی", 'र' | 'ऋ' | 'ॠ' | '\u{0943}' | '\u{0944}' => "ر", 'ल' | 'ऌ' | 'ॡ' | '\u{0962}' | '\u{0963}' => "ل", 'व' => "و", 'श' | 'ष' => "ش", 'स' => "س",
            'ह' | '\u{0903}' => "ہ", 'आ' | 'ऑ' | 'ऒ' => "آ", 'अ' | 'ऄ' | 'ॲ' | '\u{093e}' => "ا", '\u{0940}' => "ی",
            'इ' => if starts { "ا" } else { "ئ" },
            'ई' => if starts { "ای" } else { "ئی" },
            'उ' => if starts { "ا" } else { "ؤ" },
            'ऊ' | 'ओ' | 'औ' => if starts { "او" } else { "ؤ" },
            'ए' | 'ऐ' | 'ऍ' | 'ऎ' => if starts { "اے" } else { "ئے" },
            '\u{0942}' | '\u{0949}'..='\u{094c}' => "و",
            '\u{0945}'..='\u{0948}' => if ends { "ے" } else { "ی" },
            '\u{0902}' => if ends { "ں" } else { "ن" },
            '\u{0901}' => "ں",
            // Short vowels and the sign for no vowel are not written.
            '\u{093f}' | '\u{0941}' | '\u{094d}' | DOT => "",
            '।' | '॥' => "۔",
            _ => {
                urdu.push(match c {
                    '\u{0966}'..='\u{096f}' => char::from(b'0' + (c as u32 - 0x0966) as u8),
                    c => c,
                });
                continue;
            }
        };
        urdu.push_str(letter);
    }
    urdu
}

/// The Urdu letter of a consonant with a dot under it.
fn with_dot(c: char, dotted: bool) -> Option<&'static str> {
    Some(match (c, dotted) {
        ('क', true) | ('\u{0958}', _) => "ق",
        ('ख', true) | ('\u{0959}', _) => "خ",
        ('ग', true) | ('\u{095a}', _) => "غ",
        ('ज', true) | ('\u{095b}', _) => "ز",
        ('ड', true) | ('\u{095c}', _) => "ڑ",
        ('ढ', true) | ('\u{095d}', _) => "ڑھ",
        ('फ', true) | ('\u{095e}', _) => "ف",
        ('य', true) | ('\u{095f}', _) => "ی",
        ('न', true) | ('\u{0929}', _) => "ن",
        ('र', true) | ('\u{0931}', _) => "ر",
        ('ळ', true) | ('\u{0934}' | '\u{0933}', _) => "ل",
        _ => return None,
    })
}
