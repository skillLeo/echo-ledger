//! From an engine's words to the record of the call (docs/MADAD_CONTRACT.md 4 and 6): each line with its words' times,
//! confidence and language and the engine's own translation, in the shapes `madad_record::input` takes. Behind the
//! flags [`FLAGS`]: with them off no stream keeps its words and nothing here runs. The caption windows never hear of it;
//! they get what they always got.
//!
//! A line here is what the caption path accepts as one: a turn a hand-over cut is one line (`seam`), and an echo is
//! taken back (`echo`), its translation with it. Each line has a number of the ears' own, `ear_line`, which only grows
//! and is never used twice. Every reader of a recording's words gets them in the order they were decided.
//!
//! A line's translation goes with its end when it is all there. One that is late follows on its own as soon as it is
//! whole, after [`TRANSLATION_WAIT`] with what has come, and again when more comes. It keeps its line's number, so it is
//! never the next line's.

use std::collections::{HashMap, VecDeque};
use std::sync::{Arc, LazyLock, Mutex, MutexGuard};
use std::time::{Duration, Instant};

use madad_record::input::{Break, End, Gone, GoneReason, HeardWord as KeptWord, Input, Live, OwnTranslation, Words as LineSoFar};
use madad_record::record::Side;
use tokio::sync::mpsc::{UnboundedReceiver, UnboundedSender, unbounded_channel};

use super::captions::{CaptionEvent, FinalTurn, Heard};
use super::echo::PartialShow;
use super::protocol::{HeardLine, HeardTranslation, HeardWord, SttEvent, TRANSLATION_WAIT, TranslatedWord};
use super::seam::{self, Treat};
use crate::audio::types::Channel;
use crate::error::AppError;
use crate::net::api::EarSide;

/// Either of these flags turns the words on: translated captions, or the new call window.
pub const FLAGS: [&str; 2] = ["gt_captions", "md_window"];

/// Lines kept after their end, for a late translation and for an echo found out later (`captions` looks back 30 s).
const ENDED_KEPT: Duration = Duration::from_secs(60);

/// After a no without a time of its own (a plan without it, a server that doesn't know it) the translated streams are
/// asked for again only this much later.
const ASK_AGAIN: Duration = Duration::from_secs(600);

/// What a reader gets: `input` for the record of the recording `recording` (its client_ref).
#[derive(Clone)]
pub struct Told {
    pub recording: Arc<str>,
    pub input: Input,
}

/// One line of one stream: the start it belongs to, the run in it, and its number in the run's stream.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash)]
pub struct Key {
    start: u64,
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
}

/// What became of a caption on its way to the windows (`on_caption`).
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

/// The line one side is speaking.
struct Open {
    ear_line: u64,
    /// Halves a hand-over cut, closed in their streams, waiting for the rest of the turn.
    front: Vec<Part>,
    now: Option<Part>,
}

impl Open {
    fn has(&self, key: Key) -> bool {
        self.front.iter().chain(&self.now).any(|part| part.key == key)
    }

    fn parts(&self) -> impl Iterator<Item = &Part> {
        self.front.iter().chain(&self.now)
    }
}

/// A line that ended.
struct Ended {
    ear_line: u64,
    recording: Arc<str>,
    channel: Channel,
    side: Side,
    /// Its text as the caption path keeps it, to find it again as an echo.
    text: String,
    at: Instant,
    translations: Vec<(Key, Option<HeardTranslation>)>,
    /// The translation told of it last.
    told: String,
    /// When what has come of its translation goes on its own.
    due: Option<Instant>,
}

impl Ended {
    fn whole(&self) -> bool {
        self.translations.iter().all(|(_, translation)| translation.as_ref().is_none_or(|t| t.whole))
    }

    fn translation(&self) -> String {
        self.translations.iter().filter_map(|(_, t)| t.as_ref()).fold(String::new(), |text, t| seam::join(&text, &t.text))
    }
}

/// What the two sides of the call speak, and what each is translated into: the other people's words into the language
/// our user reads, our user's into the one they read.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Languages {
    pub me: EarSide,
    pub them: EarSide,
}

/// How long after `error` the translated streams are asked for again (pure): when the server says so, at once after no
/// answer at all.
pub fn ask_again_after(error: &AppError) -> Duration {
    match (error.retry_after_secs(), error.status()) {
        (Some(secs), _) => Duration::from_secs(secs),
        (None, Some(_)) => ASK_AGAIN,
        (None, None) => Duration::ZERO,
    }
}

#[derive(Default)]
struct State {
    starts: u64,
    /// The streams that hear now, of each start.
    hearing: HashMap<u64, usize>,
    languages: Option<Languages>,
    /// The translated streams are not asked for before this.
    ask_after: Option<Instant>,
    ear_lines: u64,
    reader: Option<UnboundedSender<Told>>,
    open: HashMap<(u64, Channel), Open>,
    ended: VecDeque<Ended>,
    /// A timer sends the translations that are due.
    watched: bool,
}

/// The ears of this computer: every recording's lines, one reader.
#[derive(Default)]
pub struct Ears {
    state: Mutex<State>,
}

static EARS: LazyLock<Arc<Ears>> = LazyLock::new(Arc::default);

/// The app's ears.
pub fn ears() -> &'static Arc<Ears> {
    &EARS
}

/// Whether the flags ask for the words (pure).
pub fn wanted(flags: &crate::ui_flags::UiFlags) -> bool {
    FLAGS.iter().any(|name| flags.is_on(name))
}

impl Ears {
    fn lock(&self) -> MutexGuard<'_, State> {
        self.state.lock().unwrap_or_else(|p| p.into_inner())
    }

    /// Everything told from here on. One reader: a new one takes the place of the last.
    pub fn listen(&self) -> UnboundedReceiver<Told> {
        let (tx, rx) = unbounded_channel();
        self.lock().reader = Some(tx);
        rx
    }

    /// The streams of `recording` start (or start again after a break). `everybody`: its one microphone hears everybody.
    pub fn start(self: &Arc<Self>, recording: &str, everybody: bool) -> Recording {
        let mut state = self.lock();
        state.starts += 1;
        Recording { ears: self.clone(), start: state.starts, name: recording.into(), everybody }
    }

    /// From here on the streams of a call translate what is said (`None`: they don't, as today). The streams that are
    /// open stay as they are; the next ones are asked for with it.
    pub fn translate(&self, languages: Option<Languages>) {
        let mut state = self.lock();
        (state.languages, state.ask_after) = (languages, None);
    }

    /// At `now`: the translations that have waited long enough go with what has come, and lines nothing more can come
    /// for are forgotten. Returns when to ask again.
    pub fn tick(&self, now: Instant) -> Option<Instant> {
        let mut state = self.lock();
        state.forget(now);
        let due: Vec<usize> = state.ended.iter().enumerate().filter(|(_, line)| line.due.is_some_and(|due| due <= now)).map(|(at, _)| at).collect();
        for at in due {
            state.ended[at].due = None;
            state.own_translation(at);
        }
        state.next()
    }

    /// Lines the ears still know, the ones being spoken too.
    pub fn lines(&self) -> usize {
        let state = self.lock();
        state.open.len() + state.ended.len()
    }

    /// Ticks while anything is kept (in the app; a test without a runtime ticks itself).
    fn watch(self: &Arc<Self>) {
        let Ok(runtime) = tokio::runtime::Handle::try_current() else { return };
        {
            let mut state = self.lock();
            if state.watched || state.next().is_none() {
                return;
            }
            state.watched = true;
        }
        let ears = self.clone();
        runtime.spawn(async move {
            while let Some(due) = ears.tick(Instant::now()) {
                tokio::time::sleep_until(tokio::time::Instant::from_std(due)).await;
            }
            ears.lock().watched = false;
            ears.watch();
        });
    }
}

/// The ears of one start of a recording's streams.
#[derive(Clone)]
pub struct Recording {
    ears: Arc<Ears>,
    start: u64,
    name: Arc<str>,
    everybody: bool,
}

impl Recording {
    /// The ears on the stream of `channel` in run `run`.
    pub fn ear(&self, channel: Channel, run: u64) -> Ear {
        *self.ears.lock().hearing.entry(self.start).or_default() += 1;
        Ear { of: self.clone(), channel, run, behind: Mutex::default() }
    }

    /// What the translated streams of `channels` are asked for with, each side by its name in a token request. None: the
    /// call isn't translated, or the server said when to ask again and it isn't yet. One microphone that hears everybody is
    /// translated into what our user reads.
    pub fn translated(&self, channels: &[Channel], now: Instant) -> Option<Vec<(&'static str, EarSide)>> {
        let state = self.ears.lock();
        let languages = state.languages.as_ref().filter(|_| state.ask_after.is_none_or(|at| at <= now))?;
        let side = |channel: &Channel| match channel {
            _ if self.everybody => EarSide { language: None, chosen: false, into: languages.them.into.clone() },
            Channel::Mic => languages.me.clone(),
            Channel::System => languages.them.clone(),
        };
        Some(channels.iter().map(|channel| (channel.grant_name(), side(channel))).collect())
    }

    /// The translated streams were refused with `error`.
    pub fn not_translated(&self, error: &AppError, now: Instant) {
        self.ears.lock().ask_after = Some(now + ask_again_after(error));
    }

    /// `words`, a cut half that waited for the rest of its turn in vain, was kept on its own, and `heard` became of it.
    pub fn kept(&self, channel: Channel, words: &seam::Words, heard: &Heard) {
        self.end(channel, words, heard, Instant::now());
    }

    fn side(&self, channel: Channel) -> Side {
        match channel {
            _ if self.everybody => Side::Both,
            Channel::Mic => Side::Me,
            Channel::System => Side::Them,
        }
    }

    fn end(&self, channel: Channel, words: &seam::Words, heard: &Heard, now: Instant) {
        if words.parts.is_empty() {
            return;
        }
        self.ears.lock().end(self, channel, words, heard, now);
        self.ears.watch();
    }
}

/// The ears on one stream.
pub struct Ear {
    of: Recording,
    channel: Channel,
    run: u64,
    behind: Mutex<Behind>,
}

/// What the stream said between two captions.
#[derive(Default)]
struct Behind {
    /// The words of the caption that comes next.
    line: Option<HeardLine>,
    /// Lines ended by captions that came without words (an engine whose words are not read yet).
    bare: u64,
}

impl Ear {
    fn key(&self, line: u64) -> Key {
        Key { start: self.of.start, run: self.run, line }
    }

    /// The words behind the captions, as the stream tells them: those of the caption that comes next wait for it, and
    /// what changed without one goes to its line now. The stream began `base_ms` into the recording; `moved_on`: another
    /// run hears the side now, and this one only finishes its last line.
    pub fn words(&self, event: SttEvent, base_ms: u64, moved_on: bool, now: Instant) {
        match event {
            SttEvent::Line(line) if line.captioned => {
                self.behind.lock().unwrap_or_else(|p| p.into_inner()).line = Some(on_the_recording(*line, base_ms));
            }
            SttEvent::Line(line) if line.closed => {
                self.of.ears.lock().taken_back(&self.of, self.channel, self.key(line.n), GoneReason::Empty);
            }
            SttEvent::Line(line) if !moved_on => {
                let key = self.key(line.n);
                self.of.ears.lock().more(&self.of, self.channel, key, on_the_recording(*line, base_ms));
            }
            SttEvent::Translated { line, translation } => {
                self.of.ears.lock().translated(&self.of, self.channel, self.key(line), translation, now);
                self.of.ears.watch();
            }
            _ => {}
        }
    }

    /// `caption` (on the recording's clock) with the words behind it; `now_ms` is that clock now. A caption whose words
    /// the engine didn't send has them from its text, with nothing known about them.
    pub fn part(&self, caption: Option<&CaptionEvent>, now_ms: u64) -> Option<Part> {
        let (text, times) = match caption? {
            CaptionEvent::Partial { text, .. } => (text, None),
            CaptionEvent::Final { text, start_ms, end_ms, .. } => (text, Some((*start_ms, *end_ms))),
            _ => return None,
        };
        if text.trim().is_empty() {
            return None;
        }
        let mut behind = self.behind.lock().unwrap_or_else(|p| p.into_inner());
        let line = behind.line.take().unwrap_or_else(|| {
            let words: Vec<_> = text.split_whitespace().map(|word| HeardWord { text: word.to_string(), ..HeardWord::default() }).collect();
            let closed = times.is_some();
            let line = HeardLine { n: behind.bare + 1, fixed: if closed { words.len() } else { 0 }, words, translation: None, closed, captioned: true };
            behind.bare += u64::from(closed);
            line
        });
        let start = line.words.iter().find_map(|word| word.start_ms).unwrap_or(now_ms);
        let (start_ms, end_ms) = times.unwrap_or((start, start));
        Some(Part { key: self.key(line.n), text: text.clone(), start_ms, end_ms, line })
    }

    /// The caption of `part` went its way: `treat` is what the hand-over made of it, `became` what the echo filter did.
    pub fn became(&self, part: Part, treat: &Treat, became: &Became, moved_on: bool, now: Instant) {
        match (part.line.closed, treat) {
            // An unfinished line, or a first line of the next run, that waits for the last run's words.
            (false, Treat::ShownOnly) => {}
            (true, Treat::ShownOnly) if !moved_on => {}
            (true, Treat::ShownOnly) => self.of.ears.lock().half(&self.of, self.channel, part),
            (true, Treat::Joined { kept, .. }) => self.of.end(self.channel, kept, &became.heard, now),
            (true, _) => {
                let words = seam::Words { text: part.text.clone(), start_ms: part.start_ms, end_ms: part.end_ms, parts: vec![part] };
                self.of.end(self.channel, &words, &became.heard, now);
            }
            (false, treat) => self.of.ears.lock().so_far(&self.of, self.channel, part, matches!(treat, Treat::Partial { .. }), became.partial.as_ref()),
        }
    }

    /// The stream ended. `lost`: its run was the one that hears, and nothing hears this side until the next start.
    pub fn ended(&self, lost: bool) {
        let mut state = self.of.ears.lock();
        let unfinished = state.open.get(&(self.of.start, self.channel)).and_then(|open| open.now.as_ref()).is_some_and(|part| part.key.run == self.run);
        if lost || unfinished {
            state.tell(&self.of.name, Input::Break(Break { side: self.of.side(self.channel) }));
        }
        let hearing = state.hearing.entry(self.of.start).or_default();
        *hearing = hearing.saturating_sub(1);
        if *hearing == 0 {
            // Nothing hears for this start any more: what was being said is never finished.
            state.hearing.remove(&self.of.start);
            state.open.retain(|(start, _), _| *start != self.of.start);
        }
    }
}

/// A line's times from the start of its stream, on the recording's clock.
fn on_the_recording(mut line: HeardLine, base_ms: u64) -> HeardLine {
    for word in &mut line.words {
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

fn languages<'a>(parts: impl Iterator<Item = &'a Part>) -> Option<String> {
    most(parts.flat_map(|part| &part.line.words).filter_map(|word| word.lang.as_deref()))
}

fn speakers<'a>(parts: impl Iterator<Item = &'a Part>) -> Option<String> {
    most(parts.flat_map(|part| &part.line.words).filter_map(|word| word.speaker.as_deref())).and_then(|name| voice(&name))
}

/// The translation of `parts` so far, in the order said (none: their streams translate nothing). What follows a part
/// whose translation is not whole yet may still move.
fn live<'a>(parts: impl Iterator<Item = &'a Part>) -> Option<Live> {
    let mut live: Option<Live> = None;
    let mut steady = true;
    let text = |words: &[TranslatedWord]| words.iter().map(|word| word.text.clone()).collect::<Vec<_>>();
    for translation in parts.filter_map(|part| part.line.translation.as_ref()) {
        let live = live.get_or_insert(Live { fixed: vec![], moving: vec![] });
        let (fixed, moving) = translation.words.split_at(if steady { translation.fixed } else { 0 });
        live.fixed.extend(text(fixed));
        live.moving.extend(text(moving));
        steady &= translation.whole && moving.is_empty();
    }
    live
}

impl State {
    /// When something happens next by itself: a translation goes with what has come, a line is forgotten.
    fn next(&self) -> Option<Instant> {
        self.ended.iter().map(|line| line.due.unwrap_or(line.at + ENDED_KEPT)).min()
    }

    fn forget(&mut self, now: Instant) {
        self.ended.retain(|line| line.due.is_some() || now.saturating_duration_since(line.at) < ENDED_KEPT);
    }

    fn tell(&mut self, recording: &Arc<str>, input: Input) {
        if let Some(reader) = &self.reader
            && reader.send(Told { recording: recording.clone(), input }).is_err()
        {
            self.reader = None;
        }
    }

    fn next_line(&mut self) -> u64 {
        self.ear_lines += 1;
        self.ear_lines
    }

    /// The open line as it is now.
    fn tell_open(&mut self, of: &Recording, channel: Channel) {
        let Some(open) = self.open.get(&(of.start, channel)) else { return };
        let (mut fixed, mut moving) = (Vec::new(), Vec::new());
        for part in open.parts() {
            let (settled, rest) = part.line.words.split_at(part.line.fixed);
            fixed.extend(settled.iter().map(|word| word.text.clone()));
            moving.extend(rest.iter().map(|word| word.text.clone()));
        }
        let Some(first) = open.parts().next() else { return };
        let words = LineSoFar {
            side: of.side(channel),
            ear_line: open.ear_line,
            start_ms: first.start_ms,
            fixed,
            moving,
            lang: languages(open.parts()),
            dialect: None,
            speaker: speakers(open.parts()),
            translation: live(open.parts()),
        };
        self.tell(&of.name, Input::Words(words));
    }

    /// The line `part` is on now: the one it was on, the one the cut half before it began (`joins`), or a new one.
    fn on_line(&mut self, of: &Recording, channel: Channel, part: Part, joins: bool) {
        match self.open.get_mut(&(of.start, channel)) {
            Some(open) if open.has(part.key) || (joins && !open.front.is_empty()) => open.now = Some(part),
            _ => {
                let ear_line = self.next_line();
                self.open.insert((of.start, channel), Open { ear_line, front: vec![], now: Some(part) });
            }
        }
    }

    /// More of the line being spoken. One held back as an echo is told nothing of; one that was told of before goes.
    fn so_far(&mut self, of: &Recording, channel: Channel, part: Part, joins: bool, shown: Option<&PartialShow>) {
        match shown {
            Some(PartialShow::Nothing) => {}
            Some(PartialShow::Clear) => self.taken_back(of, channel, part.key, GoneReason::Echo),
            Some(PartialShow::Show(_)) | None => {
                self.on_line(of, channel, part, joins);
                self.tell_open(of, channel);
            }
        }
    }

    /// Words of the line being spoken settled, or its translation went on, with no new caption.
    fn more(&mut self, of: &Recording, channel: Channel, key: Key, line: HeardLine) {
        let Some(now) = self.open.get_mut(&(of.start, channel)).and_then(|open| open.now.as_mut()).filter(|now| now.key == key) else { return };
        now.line = line;
        self.tell_open(of, channel);
    }

    /// A half a hand-over cut: its line goes on in the next run.
    fn half(&mut self, of: &Recording, channel: Channel, part: Part) {
        self.on_line(of, channel, part, false);
        if let Some(open) = self.open.get_mut(&(of.start, channel)) {
            open.front = open.now.take().into_iter().collect();
        }
        self.tell_open(of, channel);
    }

    /// The unfinished words `key` are taken back, when they were told of: an echo, or nothing after all (their stream
    /// closed the line without a word). Their line goes, or, when it began with a cut half, goes on without them.
    fn taken_back(&mut self, of: &Recording, channel: Channel, key: Key, reason: GoneReason) {
        let at = (of.start, channel);
        let Some(open) = self.open.get_mut(&at).filter(|open| open.now.as_ref().is_some_and(|now| now.key == key)) else { return };
        open.now = None;
        if !open.front.is_empty() {
            self.tell_open(of, channel);
        } else if let Some(open) = self.open.remove(&at) {
            self.tell(&of.name, Input::Gone(Gone { side: of.side(channel), ear_line: open.ear_line, reason }));
        }
    }

    /// The line `words` is finished. An echo is taken back; the echo it takes the place of goes first.
    fn end(&mut self, of: &Recording, channel: Channel, words: &seam::Words, heard: &Heard, now: Instant) {
        let at = (of.start, channel);
        let open = match self.open.get(&at) {
            Some(open) if words.parts.iter().any(|part| open.has(part.key)) => self.open.remove(&at),
            _ => None,
        };
        // A half that waited for the rest of its turn may have got more of its translation meanwhile.
        let parts: Vec<Part> = words.parts.iter().map(|part| open.iter().flat_map(|open| &open.front).find(|half| half.key == part.key).unwrap_or(part).clone()).collect();
        let open = open.map(|open| open.ear_line);
        match heard {
            Heard::Echo { .. } => {
                if let Some(ear_line) = open {
                    self.tell(&of.name, Input::Gone(Gone { side: of.side(channel), ear_line, reason: GoneReason::Echo }));
                }
                return;
            }
            Heard::Replaced { echo } => self.ended_was_an_echo(of, echo),
            Heard::Kept => {}
        }
        let ear_line = open.unwrap_or_else(|| self.next_line());
        let line = Ended {
            ear_line,
            recording: of.name.clone(),
            channel,
            side: of.side(channel),
            text: words.text.clone(),
            at: now,
            translations: parts.iter().map(|part| (part.key, part.line.translation.clone())).collect(),
            told: String::new(),
            due: None,
        };
        let translation = Some(line.translation()).filter(|text| line.whole() && !text.is_empty());
        let heard_words = parts.iter().flat_map(|part| &part.line.words);
        let kept = heard_words.map(|w| KeptWord { text: w.text.clone(), start_ms: w.start_ms, end_ms: w.end_ms, conf: w.conf }).collect();
        let end = End {
            side: of.side(channel),
            ear_line,
            start_ms: words.start_ms,
            end_ms: words.end_ms,
            text: words.text.clone(),
            words: kept,
            conf: sureness(&parts),
            lang: languages(parts.iter()),
            dialect: None,
            speaker: speakers(parts.iter()),
            echo: false,
            sound: None,
            translation: translation.clone(),
        };
        self.tell(&of.name, Input::End(end));
        let due = (!line.whole()).then_some(now + TRANSLATION_WAIT);
        self.ended.push_back(Ended { told: translation.unwrap_or_default(), due, ..line });
        self.forget(now);
    }

    /// A line kept before turned out to be the echo of the one that ends now.
    fn ended_was_an_echo(&mut self, of: &Recording, echo: &FinalTurn) {
        let found = self.ended.iter().rposition(|line| line.recording == of.name && line.channel == echo.channel && line.text == echo.text);
        if let Some(line) = found.and_then(|at| self.ended.remove(at)) {
            self.tell(&of.name, Input::Gone(Gone { side: line.side, ear_line: line.ear_line, reason: GoneReason::Echo }));
        }
    }

    /// More of the translation of a line its stream has closed: a half that still waits for its rest, or an ended line.
    fn translated(&mut self, of: &Recording, channel: Channel, key: Key, translation: HeardTranslation, now: Instant) {
        if let Some(half) = self.open.get_mut(&(of.start, channel)).and_then(|open| open.front.iter_mut().find(|part| part.key == key)) {
            half.line.translation = Some(translation);
            self.tell_open(of, channel);
            return;
        }
        let Some(at) = self.ended.iter().rposition(|line| line.translations.iter().any(|(part, _)| *part == key)) else { return };
        let line = &mut self.ended[at];
        for (part, known) in &mut line.translations {
            if *part == key {
                *known = Some(translation.clone());
            }
        }
        // Not whole yet: it goes when it is due; one that is past due goes as it grows.
        if line.whole() || line.due.is_none_or(|due| due <= now) {
            line.due = None;
            self.own_translation(at);
        }
    }

    /// The translation of the ended line at `at`, all that has come of it, unless that is what was told last.
    fn own_translation(&mut self, at: usize) {
        let line = &mut self.ended[at];
        let text = line.translation();
        if text.is_empty() || text == line.told {
            return;
        }
        line.told.clone_from(&text);
        let (recording, side, ear_line) = (line.recording.clone(), line.side, line.ear_line);
        self.tell(&recording, Input::OwnTranslation(OwnTranslation { side, ear_line, text }));
    }
}

/// How sure the engine was of a line: the mean of its words (none when it says so of none of them).
fn sureness(parts: &[Part]) -> Option<f64> {
    let known: Vec<f64> = parts.iter().flat_map(|part| &part.line.words).filter_map(|word| word.conf).collect();
    (!known.is_empty()).then(|| (known.iter().sum::<f64>() / known.len() as f64 * 1000.0).round() / 1000.0)
}
