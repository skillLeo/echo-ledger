//! A line while it is spoken, and its end.

use madad_core::settle::NOT_SURE;
use serde::Serialize;

use super::line::{KINDS, close_ranges, in_order, is_lang, is_speaker, matching, mend};
use super::places::{at, fits, tidy, units, word_places};
use super::row::{MOST_FACTS, MOST_SAID, MOST_UNITS, News, Row};
use super::translate::Trust;
use super::{About, Entry, Keeper, Phase, Work, lang_in, limit, place_of};
use crate::facts::{self, HeardLine};
use crate::input::{End, Gone, GoneReason, HeardWord, Input, OwnTranslation, Relay, Words};
use crate::output::{Job, SecondEar};
use crate::record::{Captions, Checks, Ear, Fact, Heard, Line, Moment, Place, Shown, Side, State, Translation, TranslationState};

/// Words that only turn from grey to white wait so long for new ones to go with, so they take no new word's turn.
const WHITE_MS: u64 = 250;
/// An engine writes a word sooner than this after it was said. One that comes later was kept by an old stream.
const LATE_MS: u64 = 1_500;

pub struct Speaking {
    side: Side,
    /// Ear 1's own number of it.
    ear_line: u64,
    /// Which line of ear 1 it is a part of ([`Entry::whole`]).
    whole: u64,
    start_ms: u64,
    /// Where its last word so far ends, when ear 1 knows it.
    until_ms: Option<u64>,
    /// Where the recording was when its last words came.
    heard_ms: u64,
    /// Its place in `lines`, from its first message on.
    line: Option<usize>,
    words: Row,
    /// Ear 1's own translation of it.
    live: Row,
    /// All words ear 1 has said so far, also one that still waits for its other half.
    said: Vec<String>,
    /// So many of them are final. That never changes.
    firm: usize,
    lang: Option<String>,
    /// What its side spoke when it began.
    side_lang: String,
    dialect: Option<String>,
    speaker: Option<String>,
    /// Whose engine writes it ([`Words::ear1`]).
    ear1: Option<String>,
    /// The first words of ear 1's line, when they stand in lines before this one already ([`Over::said`]).
    before: Vec<String>,
    /// The readers have not seen its newest words.
    is_new: bool,
    /// Since then some of the words they have do not change any more.
    firm_since: Option<u64>,
    ends: Option<Ends>,
}

/// The line has to end here when ear 1 does not do it.
#[derive(Clone, Copy)]
struct Ends {
    at: u64,
    /// The recording's clock when ear 1 broke off.
    end_ms: u64,
    /// Words that still come do not change it: the contract gives a line 2 s after a pause.
    for_sure: bool,
    /// Its words came while the captions come back. When they are on again, ear 1 hears it like any other line.
    comes_back: bool,
}

/// A line of ear 1 that is over.
///
/// Only ear 1 knows where a line ends. When it says nothing more, the record has to end the line of its readers all the same (a pause,
/// a break, the next line begins). That end is only for the time being: it stands here under the number of the line until ear 1 ends the
/// line itself, takes it back or goes on with it, however many other lines came in between.
pub struct Over {
    ear_line: u64,
    whole: u64,
    end_ms: u64,
    /// Where the recording was when its last words came.
    heard_ms: u64,
    /// It ended here, with these words of ear 1's line. `None`: ear 1 ended it, or took it back.
    said: Option<Vec<String>>,
}

/// So many lines of a side are remembered after their end. What comes for an older one is too late.
const MOST_OVER: usize = 32;

/// A word without the marks around it, in small letters. A comma and a capital letter come and go, and everything else is another word:
/// "fif" and "fifteen", "1.5" and "15".
fn plain(word: &str) -> String {
    word.trim_matches(|c| ".,!?;:…\"'«»()،؛؟۔".contains(c)).to_lowercase()
}

/// Whether ear 1's line begins with the words that it was ended with here.
fn begins_with<T: AsRef<str>>(all: &[T], said: &[String]) -> bool {
    said.len() <= all.len() && said.iter().zip(all).all(|(before, now)| plain(before) == plain(now.as_ref()))
}

/// A line that went although a person had chosen a value in it, mostly because ear 1 says it again.
pub struct Chosen {
    from: u64,
    to: u64,
    /// No line has come after it yet. The next one is taken for the same words, because an engine may say no times.
    is_next: bool,
}

impl Chosen {
    fn is_followed_by(&mut self, from: u64, to: u64) -> bool {
        std::mem::take(&mut self.is_next) || (from < self.to && self.from < to)
    }
}

impl Speaking {
    /// `next_at`: the turn of the next message of its side.
    pub fn due(&self, next_at: u64) -> Option<u64> {
        [self.words.due(), self.live.due(), self.shows_at(next_at), self.ends.map(|ends| ends.at)].into_iter().flatten().min()
    }

    fn shows_at(&self, next_at: u64) -> Option<u64> {
        if self.is_new { Some(next_at) } else { self.firm_since.map(|since| next_at.max(since + WHITE_MS)) }
    }
}

/// Words without spaces around them, and none that is empty.
fn clean(words: Vec<String>, skip: usize) -> Vec<String> {
    words.iter().map(|word| tidy(word)).filter(|word| !word.is_empty()).skip(skip).collect()
}

impl Keeper {
    /// More of the line that is being spoken.
    pub(super) fn words(&mut self, words: Words) {
        if self.waiting(place_of(words.side), words.ear_line).is_some() {
            self.counts.late += 1;
            return;
        }
        // Words that come so long after they were said do not run any more.
        let said_to = words.until_ms.filter(|until| self.at_ms >= until.saturating_add(LATE_MS));
        let Some(mut speaking) = self.spoken(words.side, words.ear_line, words.start_ms, said_to) else { return };
        let side = place_of(words.side);
        let now = self.now.steady_ms;
        let all = clean(words.fixed.clone(), 0);
        let count = all.len();
        if count < speaking.firm {
            // An older message than the last one.
            self.counts.late += 1;
            self.speaking[side] = Some(speaking);
            return;
        }
        if !begins_with(&all, &speaking.before[..count.min(speaking.before.len())]) {
            speaking = self.said_anew(speaking, words.start_ms);
        }
        speaking.firm = count;
        let fixed = clean(words.fixed, speaking.before.len());
        let moving = clean(words.moving, speaking.before.len().saturating_sub(count));
        if fixed.is_empty() && moving.is_empty() {
            // Nothing is said yet. A line that is there keeps its words.
            self.speaking[side] = speaking.line.is_some().then_some(speaking);
            return;
        }
        speaking.said = fixed.iter().chain(&moving).cloned().collect();
        speaking.until_ms = words.until_ms.map(|until| until.min(self.at_ms).max(speaking.start_ms + 1));
        speaking.heard_ms = self.at_ms.max(speaking.heard_ms);
        speaking.words.take(&fixed, &moving, now);
        // It is about the whole line, and nobody knows which words of it are about this part.
        if let Some(live) = words.translation.filter(|_| speaking.before.is_empty()) {
            speaking.live.take(&clean(live.fixed, 0), &clean(live.moving, 0), now);
        }
        speaking.lang = words.lang.filter(|lang| is_lang(lang)).or(speaking.lang);
        speaking.dialect = words.dialect.or(speaking.dialect);
        speaking.speaker = words.speaker.filter(|name| is_speaker(name)).or(speaking.speaker);
        speaking.ear1 = words.ear1.or(speaking.ear1);
        // While the captions come back its words may come before the news that they are on.
        speaking.ends = speaking.ends.filter(|ends| ends.for_sure).or_else(|| (!self.is_heard()).then(|| Ends { comes_back: true, ..self.ends(false) }));
        self.speaking[side] = Some(speaking);
    }

    /// Takes out the line ear 1 speaks of. A new one ends the open one first, with the words it has: ear 1 does lose the `end`
    /// of a line when it comes back after a break. `end_ms`: it was said up to there and does not run any more. `None`: that line is over.
    fn spoken(&mut self, side: Side, ear_line: u64, start_ms: u64, end_ms: Option<u64>) -> Option<Speaking> {
        let k = place_of(side);
        // An engine may move the beginning of its guess. While nothing broke, a line is the same as long as its number is.
        if let Some(open) = self.speaking[k].take_if(|open| open.ear_line == ear_line && open.ends.is_none_or(|ends| ends.comes_back)) {
            return Some(open);
        }
        if self.is_new(k, ear_line, start_ms) {
            if let Some(open) = self.speaking[k].take() {
                let over_ms = open.until_ms.unwrap_or(open.heard_ms).min(start_ms);
                self.end_here(open, over_ms);
            }
            self.wholes += 1;
            return Some(self.start(side, ear_line, self.wholes, (start_ms, end_ms), Vec::new()));
        }
        if let Some(open) = self.speaking[k].take_if(|open| open.ear_line == ear_line) {
            return Some(open);
        }
        let goes_on = self.ended_here(k, ear_line).filter(|_| self.speaking[k].is_none());
        if let Some((whole, from, said)) = goes_on.map(|(over, said)| (over.whole, over.end_ms, said.clone())) {
            return Some(self.start(side, ear_line, whole, (from, end_ms), said));
        }
        self.counts.late += 1;
        None
    }

    /// Whether this is a line that ear 1 has not said anything of yet. Its numbers may begin again after a break. So a line behind
    /// everything that was heard is new, whatever its number is.
    fn is_new(&self, k: usize, ear_line: u64, start_ms: u64) -> bool {
        let open = self.speaking[k].iter().map(|open| (open.whole, open.ear_line, open.heard_ms));
        let over = self.over[k].iter().map(|over| (over.whole, over.ear_line, over.heard_ms));
        open.chain(over).max().is_none_or(|(_, number, until)| ear_line > number || start_ms >= until)
    }

    /// The line of ear 1 that ended here and that ear 1 has not ended yet, and the words it had.
    fn ended_here(&self, k: usize, ear_line: u64) -> Option<(&Over, &Vec<String>)> {
        let over = self.over[k].iter().rev().find(|over| over.ear_line == ear_line)?;
        Some((over, over.said.as_ref()?))
    }

    /// Ear 1 says now that the words a line was ended with here were only a guess. Every part of it goes, and it is one line from its
    /// beginning on: no word may stand twice, and none may be lost.
    fn said_anew(&mut self, speaking: Speaking, start_ms: u64) -> Speaking {
        for i in self.parts_of(speaking.whole) {
            if self.lines[i].phase != Phase::Gone {
                self.remove(i, GoneReason::Empty);
            }
        }
        // It is the same line of ear 1, not a newer one.
        let Speaking { side, ear_line, whole, lang, dialect, speaker, ear1, .. } = speaking;
        let side_lang = self.side_lang_at(side, start_ms).to_string();
        Speaking { lang, dialect, speaker, ear1, side_lang, ..self.start(side, ear_line, whole, (start_ms, None), Vec::new()) }
    }

    fn start(&self, side: Side, ear_line: u64, whole: u64, (from, to): (u64, Option<u64>), before: Vec<String>) -> Speaking {
        Speaking {
            side,
            ear_line,
            whole,
            // While the recording stands still, a line begins just before that place: it cannot end after it.
            start_ms: from.min(self.at_ms.saturating_sub(1)),
            until_ms: None,
            heard_ms: self.at_ms.max(from.saturating_add(1)),
            line: None,
            words: Row::default(),
            live: Row::default(),
            said: Vec::new(),
            firm: 0,
            lang: None,
            side_lang: self.side_lang_of(side, from, to).to_string(),
            dialect: None,
            speaker: None,
            ear1: None,
            before,
            is_new: false,
            firm_since: None,
            ends: (!self.is_heard()).then(|| Ends { comes_back: self.comes_back(), ..self.ends(!self.comes_back()) }),
        }
    }

    /// The language of a line that comes now, from `from` to `to`. Our user picks one because of what he hears, so it counts for the words
    /// that still run. A line that was over by then, or said before another one of its side, only comes late.
    fn side_lang_of(&self, side: Side, from: u64, to: Option<u64>) -> &str {
        let is_late = self.lines.iter().rev().any(|entry| entry.line.side == side && entry.line.start_ms > from);
        match to {
            _ if is_late => self.side_lang_at(side, from),
            Some(to) => self.side_lang_at(side, to),
            None => self.side_lang(side),
        }
    }

    /// What the side spoke at this place of the recording. Its words may come later, and it may speak another language by then.
    fn side_lang_at(&self, side: Side, at: u64) -> &str {
        let then = self.spoke.iter().find(|(until, _)| at < *until).map_or(&self.state.sides, |(_, sides)| sides);
        lang_in(then, side)
    }

    /// Whether ear 1 hears the call now.
    pub(super) fn is_heard(&self) -> bool {
        self.state.captions == Captions::On && matches!(self.state.state, Moment::Before | Moment::Live)
    }

    /// Whether ear 1 does not hear the call now, and is being connected again.
    pub(super) fn comes_back(&self) -> bool {
        self.state.captions == Captions::Reconnecting && matches!(self.state.state, Moment::Before | Moment::Live)
    }

    fn ends(&self, for_sure: bool) -> Ends {
        // In a pause the time counts from its beginning, also for words that come a moment later.
        Ends { at: self.passed(self.at_ms) + limit::CUT, end_ms: self.at_ms, for_sure, comes_back: false }
    }

    /// Ear 1 lost its connection on this side.
    pub(super) fn broken(&mut self, side: Side) {
        let ends = self.ends(false);
        if let Some(speaking) = &mut self.speaking[place_of(side)] {
            // Also one whose words came while the captions came back: this stream says no more of it.
            speaking.ends.get_or_insert(ends).comes_back = false;
        }
    }

    /// The call was paused or is over, or the captions stopped: no line may stay open. `for_sure`: also when more words of it come.
    pub(super) fn all_broken(&mut self, for_sure: bool) {
        let ends = self.ends(for_sure);
        for speaking in self.speaking.iter_mut().flatten() {
            speaking.ends = Some(speaking.ends.map_or(ends, |before| Ends { for_sure: for_sure || before.for_sure, ..before }));
        }
    }

    /// The captions are on again: a line whose words came in the meantime ends when ear 1 says so. One that the break cut still ends here.
    pub(super) fn back(&mut self) {
        for speaking in self.speaking.iter_mut().flatten() {
            speaking.ends = speaking.ends.filter(|ends| ends.for_sure || !ends.comes_back);
        }
    }

    /// Ends the line of one side now, with the words that are there.
    pub(super) fn end_speaking(&mut self, side: usize) {
        if let Some(speaking) = self.speaking[side].take() {
            let end_ms = speaking.until_ms.unwrap_or_else(|| speaking.ends.map_or(self.at_ms, |ends| ends.end_ms));
            self.end_here(speaking, end_ms);
        }
    }

    /// Sends what is new in the line of one side, and ends it when its time is over.
    pub(super) fn show(&mut self, side: usize) {
        let now = self.now.steady_ms;
        let Some(mut speaking) = self.speaking[side].take() else { return };
        speaking.words.tick(now);
        speaking.live.tick(now);
        let news = [speaking.words.step(), speaking.live.step()];
        if !speaking.words.text().is_empty() {
            speaking.is_new |= news.contains(&News::Words);
            if news.contains(&News::Firm) {
                speaking.firm_since.get_or_insert(now);
            }
        }
        if speaking.shows_at(self.paces[side].next_at()).is_some_and(|at| at <= now) {
            self.send_words(&mut speaking);
        }
        match speaking.ends {
            Some(ends) if ends.at <= now => {
                let end_ms = speaking.until_ms.unwrap_or(ends.end_ms);
                self.end_here(speaking, end_ms);
            }
            _ => self.speaking[side] = Some(speaking),
        }
    }

    fn send_words(&mut self, speaking: &mut Speaking) {
        let i = self.line_of(speaking);
        let entry = &self.lines[i];
        let mut line = entry.line.clone();
        line.lang.clone_from(&speaking.lang);
        line.dialect.clone_from(&speaking.dialect);
        line.speaker.clone_from(&speaking.speaker);
        line.shown.text = speaking.words.text().to_string();
        line.shown.stable = speaking.words.stable();
        if let Some(translation) = &mut line.translation {
            translation.text = speaking.live.text().to_string();
            translation.stable = self.fixed_of(translation.stable, speaking.live.stable());
        }
        let lang = self.lang_of(&line);
        let found = facts::moving(&line.shown.text, &lang, &self.names);
        let found = found.into_iter().filter(|(kind, place)| KINDS.contains(&kind.as_str()) && fits(&line.shown.text, *place));
        line.facts = self.with_ids(i, in_order(found.map(|(kind, place)| bare(kind, place)).take(MOST_FACTS).collect()));
        (speaking.is_new, speaking.firm_since) = (false, None);
        self.paces[place_of(speaking.side)].sent(self.now.steady_ms);
        self.send_line(i, "line.words", line, About::default());
    }

    /// The place of the line in `lines`. A line that no reader has seen yet gets its number now.
    fn line_of(&mut self, speaking: &mut Speaking) -> usize {
        if let Some(i) = speaking.line {
            return i;
        }
        let side = place_of(speaking.side);
        self.newest[side] += 1;
        let n = self.newest[side];
        let name = ["me", "them", "both"][side];
        let line = Line {
            id: format!("{name}-{n}"),
            side: speaking.side,
            n,
            rev: 0,
            state: State::Moving,
            start_ms: speaking.start_ms,
            end_ms: None,
            lang: None,
            dialect: None,
            speaker: None,
            echo: false,
            cut: false,
            sound: None,
            ears: 1,
            ear2: None,
            heard: None,
            shown: Shown { text: String::new(), from: Ear::Ear1, names: false, corrected: false, stable: None },
            translation: self
                .needs_translation(speaking.side, &speaking.side_lang, speaking.lang.as_deref())
                .map(|lang| Translation { lang, text: String::new(), state: TranslationState::Moving, stable: None, doubt: Vec::new(), was: None }),
            facts: Vec::new(),
        };
        let i = self.lines.len();
        self.by_id.insert(line.id.clone(), i);
        self.lines.push(Entry {
            line,
            side_lang: speaking.side_lang.clone(),
            ear_line: speaking.ear_line,
            whole: speaking.whole,
            ear1: speaking.ear1.clone(),
            phase: Phase::Speaking,
            held_up: 0,
            highest: 0,
            sounds: Vec::new(),
            rounds: Vec::new(),
            wanted: Vec::new(),
            asked: Vec::new(),
            picked: Vec::new(),
            waiting: Vec::new(),
            is_unsure: false,
            was_cut: false,
            plain: None,
            trust: Trust::default(),
            read: None,
            work: None,
        });
        speaking.line = Some(i);
        i
    }

    /// Gives new facts their numbers. One that stands on the words of an older one is that one.
    fn with_ids(&self, i: usize, mut facts: Vec<Fact>) -> Vec<Fact> {
        let entry = &self.lines[i];
        let old: Vec<(String, Place)> = entry.line.facts.iter().map(|fact| (fact.id.clone(), fact.in_shown)).collect();
        let new: Vec<Place> = facts.iter().map(|fact| fact.in_shown).collect();
        let mut next = entry.highest;
        let mut ids = Vec::with_capacity(facts.len());
        for known in matching(&old, &new) {
            ids.push(known.unwrap_or_else(|| {
                next += 1;
                format!("{}/f{next}", entry.line.id)
            }));
        }
        name_facts(&mut facts, &ids);
        facts
    }

    /// Ear 1 ends a line: from now on these are its words, and no others.
    pub(super) fn end(&mut self, end: End) {
        let k = place_of(end.side);
        if self.waiting(k, end.ear_line).is_some() {
            self.counts.late += 1;
            return;
        }
        // Another line can be open, and it goes on: when this one was said before it (the last words of a stream come when the next one is
        // heard already), or ended here before it began.
        let is_known = !self.is_new(k, end.ear_line, end.start_ms) && self.ended_here(k, end.ear_line).is_some();
        let is_before = |open: &Speaking| end.ear_line > open.ear_line && end.start_ms < open.start_ms;
        let is_beside = self.speaking[k].as_ref().is_some_and(|open| open.ear_line != end.ear_line && (is_known || is_before(open)));
        // A line that ended here with the very words of ear 1 starts no new one.
        let is_there = is_known && self.ended_here(k, end.ear_line).is_some_and(|(_, said)| end.text.split_whitespace().eq(said));
        if is_beside && !is_there && self.is_moving(k) {
            self.waits[k].push(Input::End(end));
            return;
        }
        let goes_on = if is_beside { self.speaking[k].take() } else { None };
        self.end_one(end);
        if goes_on.is_some() {
            self.speaking[k] = goes_on;
        }
        self.let_go(k);
    }

    /// Whether a reader has a line of this side that is still being spoken. No other line of the side starts before its `line.final`.
    fn is_moving(&self, k: usize) -> bool {
        self.speaking[k].as_ref().is_some_and(|open| open.line.is_some())
    }

    /// The end of line `ear_line`, when it waits for the line that is being spoken.
    fn waiting(&self, k: usize, ear_line: u64) -> Option<&End> {
        self.waits[k].iter().find_map(|one| if let Input::End(end) = one { Some(end).filter(|end| end.ear_line == ear_line) } else { None })
    }

    /// The line that was being spoken is over: what waited for that comes now, as if ear 1 said it now.
    fn let_go(&mut self, k: usize) {
        if self.waits[k].is_empty() || self.is_moving(k) {
            return;
        }
        for one in std::mem::take(&mut self.waits[k]) {
            match one {
                Input::End(end) => self.end(end),
                Input::Gone(gone) => self.gone(&gone),
                Input::OwnTranslation(own) => self.own_translation(&own),
                _ => {}
            }
        }
    }

    /// Whether this translation is that of a line that waits. Then it waits too.
    pub(super) fn waits_with_its_line(&mut self, own: &OwnTranslation) -> bool {
        let k = place_of(own.side);
        let waits = self.waiting(k, own.ear_line).is_some();
        if waits {
            self.waits[k].push(Input::OwnTranslation(own.clone()));
        }
        waits
    }

    fn end_one(&mut self, mut end: End) {
        let Some(mut speaking) = self.spoken(end.side, end.ear_line, end.start_ms, Some(end.end_ms)) else { return };
        let all: Vec<String> = end.text.split_whitespace().map(str::to_string).collect();
        if !begins_with(&all, &speaking.before) {
            speaking = self.said_anew(speaking, end.start_ms);
        }
        let own = end.translation.take();
        let before = speaking.before.len().min(all.len());
        if speaking.before.is_empty() {
            end.translation = own;
            self.close(&speaking, end.end_ms, None);
            return self.finish(speaking, end);
        }
        // Its first words stand in another line, so this is only a part of it: no whole sentence, and its translation is not that of the
        // line.
        let own = own.filter(|_| before == all.len()).map(|text| OwnTranslation { side: end.side, ear_line: end.ear_line, made_from: end.text.clone(), text, part: false });
        if end.words.len() == all.len() {
            end.words.drain(..before);
        } else {
            end.words.clear();
        }
        end.text = all[before..].join(" ");
        end.cut = true;
        self.close(&speaking, end.end_ms, None);
        self.finish(speaking, end);
        if let Some(own) = own {
            // Ear 1 had nothing to add: the line that ended here was all of it.
            self.own_translation(&own);
        }
    }

    /// Remembers that this line is over.
    fn close(&mut self, speaking: &Speaking, end_ms: u64, said: Option<Vec<String>>) {
        let heard_ms = end_ms.min(self.at_ms).max(speaking.heard_ms);
        let over = &mut self.over[place_of(speaking.side)];
        over.retain(|over| over.ear_line != speaking.ear_line);
        over.push(Over { ear_line: speaking.ear_line, whole: speaking.whole, end_ms: speaking.until_ms.unwrap_or(heard_ms), heard_ms, said });
        if over.len() > MOST_OVER {
            over.remove(0);
        }
    }

    /// Ear 1 did not end the line in time. It ends here for the time being ([`Over`]).
    fn end_here(&mut self, speaking: Speaking, end_ms: u64) {
        let said = [&speaking.before[..], &speaking.said].concat();
        let end = End {
            side: speaking.side,
            ear_line: speaking.ear_line,
            start_ms: speaking.start_ms,
            end_ms,
            text: speaking.said.join(" "),
            words: Vec::new(),
            conf: None,
            lang: None,
            dialect: None,
            speaker: None,
            echo: false,
            cut: true,
            sound: None,
            translation: None,
            ear1: None,
        };
        let k = place_of(speaking.side);
        self.close(&speaking, end_ms, Some(said));
        self.finish(speaking, end);
        self.let_go(k);
    }

    /// "Why not": a yes when the other side has just asked for one. A line that is still being spoken has not asked yet.
    fn is_yes_to_the_line_before(&self, i: usize, line: &Line, text: &str) -> bool {
        let before = self.lines[..i].iter().rev().find(|entry| !matches!(entry.phase, Phase::Gone));
        before.filter(|entry| entry.line.side != line.side && !matches!(entry.phase, Phase::Speaking)).is_some_and(|entry| {
            let (own, asked) = (self.lang_of(line), self.lang_of(&entry.line));
            facts::is_yes_to((text, &own), (&entry.line.shown.text, &asked))
        })
    }

    fn finish(&mut self, mut speaking: Speaking, end: End) {
        let (words, behind) = speaking.words.counts();
        self.counts.words += words;
        self.counts.changed_behind += behind;
        let mut text = shorten(&end.text);
        if text.is_empty() {
            if let Some(i) = speaking.line {
                self.remove(i, GoneReason::Empty);
            }
            return;
        }
        let i = self.line_of(&mut speaking);
        let mut line = self.lines[i].line.clone();
        let stable = line.shown.stable.unwrap_or(0);
        if !text.encode_utf16().take(stable).eq(line.shown.text.encode_utf16().take(stable)) {
            self.counts.not_stable += 1;
        }
        let end_ms = end.end_ms.min(self.at_ms).max(line.start_ms + 1);
        // Somebody had chosen a value there, and has not read these words yet: nothing in them is sure without a new tap.
        // Each of them has to hear of this line.
        let chosen = self.chosen[place_of(speaking.side)].iter_mut().map(|one| one.is_followed_by(line.start_ms, end_ms));
        let takes_the_place_of_a_choice = chosen.filter(|is| *is).count() > 0;
        line.end_ms = Some(end_ms);
        line.lang = end.lang.filter(|lang| is_lang(lang)).or(speaking.lang);
        line.dialect = end.dialect.or(speaking.dialect);
        line.speaker = end.speaker.filter(|name| is_speaker(name)).or(speaking.speaker);
        line.echo = end.echo && text.split(' ').count() < 3;
        line.sound = end.sound;

        let words = in_line(end.words, line.start_ms, end_ms);
        let lang = self.lang_of(&line);
        let finished = |text: &str| facts::finished_and_read(&HeardLine { text, lang: &lang, start_ms: line.start_ms, end_ms, words: &words }, &self.names);
        let (mut shown, mut found, mut read) = finished(&text);
        if let Some(place) = found.get(MOST_FACTS).and_then(|fact| fact.in_heard) {
            text = tidy(at(&text, [0, place[0]]).unwrap_or_default());
            (shown, found, read) = finished(&text);
            found.truncate(MOST_FACTS);
        }
        // Words that have no room in the line were said, and may turn it round.
        line.cut = end.cut || text != tidy(&end.text) || takes_the_place_of_a_choice;
        self.compared.get_mut().was_read(read);
        line.heard = Some(Heard { text: text.clone(), conf: end.conf.map(short) });
        // Only what the shared rules write in another way than ear 1 may differ from it (`names` in section 4.2).
        let is_written = shown.names && tidy(&shown.text) == shown.text && units(&shown.text) <= MOST_UNITS;
        let shown_text = if is_written { shown.text } else { text.clone() };
        let mut found: Vec<Fact> = named(found).into_iter().filter_map(|fact| mend(fact, None, &line, &shown_text, &lang)).collect();
        for fact in &mut found {
            fact.state = State::Held;
            fact.tries = Some(0);
            fact.readings.truncate(1);
        }
        if self.is_yes_to_the_line_before(i, &line, &text) {
            for fact in found.iter_mut().filter(|fact| fact.kind == "yesno" && fact.value == Some("no".into())) {
                fact.value = Some("yes".into());
                fact.readings.iter_mut().for_each(|reading| reading.value = Some("yes".into()));
            }
        }
        line.shown = Shown { text: shown_text, from: Ear::Ear1, names: is_written, corrected: false, stable: None };
        line.facts = self.with_ids(i, in_order(found));

        let sounds = sounds_of(&text, &words, line.start_ms, end_ms);
        let now = self.now.steady_ms;
        let held_up = if now >= self.passed(end_ms) + limit::SETTLED { now } else { 0 };
        let ended_at = self.passed(end_ms).max(held_up);
        // It is about all the words.
        let own = end.translation.filter(|_| text == tidy(&end.text));
        let translating = self.translate_final(&mut line, ended_at, speaking.live.text(), own.as_deref());
        let work = Work { ended_at, held_since: Vec::new(), ear2: false, words, agreed: Vec::new(), asked: Vec::new(), doubts: Vec::new(), translating };
        let entry = &mut self.lines[i];
        entry.ear1 = end.ear1.or(speaking.ear1);
        entry.phase = Phase::Final;
        entry.held_up = held_up;
        entry.was_cut = line.cut;
        entry.sounds = sounds;
        entry.work = Some(Box::new(work));
        self.open.push(i);
        self.counts.lines += 1;
        self.send_line(i, "line.final", line, About::default());
        self.ask_for_translation(i);
        self.ask_ear2(i);
        if self.lines[i].work.as_ref().is_some_and(|work| !work.ear2) {
            self.settle_alone(i);
        }
    }

    /// Every line of the others goes to ear 2. One of our user only when something in it can hurt.
    pub(super) fn ask_ear2(&mut self, i: usize) {
        let entry = &self.lines[i];
        let line = &entry.line;
        let (Some(work), Some(heard), Some(end_ms)) = (&entry.work, &line.heard, line.end_ms) else { return };
        let can_hurt = !line.facts.is_empty() || work.words.iter().any(|word| word.conf.is_some_and(|conf| conf < NOT_SURE));
        let is_useful = !line.echo && (line.side != Side::Me || self.settings.hear_all_of_me || can_hurt);
        if self.relay != Relay::On || self.state.checks != Checks::On || !is_useful {
            return;
        }
        let job = SecondEar {
            line_id: line.id.clone(),
            side: line.side,
            start_ms: line.start_ms,
            end_ms,
            lang: line.lang.clone(),
            heard: heard.text.clone(),
            words: work.words.clone(),
            facts: line.facts.clone(),
            ear1: entry.ear1.clone(),
        };
        if let Some(work) = &mut self.lines[i].work {
            work.ear2 = true;
        }
        self.hand_out(Job::SecondEar(job));
    }

    /// The line is taken back, with every part of it when it was cut here.
    pub(super) fn gone(&mut self, gone: &Gone) {
        let k = place_of(gone.side);
        self.waits[k].retain(|one| match one {
            Input::End(end) => end.ear_line != gone.ear_line,
            Input::OwnTranslation(own) => own.ear_line != gone.ear_line,
            _ => true,
        });
        // Ear 1 takes back what it never ended, mostly to say all of it at once in another line. That one waits, so this waits with it, or
        // the words would be nowhere for so long.
        let is_beside = self.speaking[k].as_ref().is_some_and(|open| open.ear_line != gone.ear_line) && self.is_moving(k);
        if is_beside && gone.reason == GoneReason::Empty && self.ended_here(k, gone.ear_line).is_some() {
            self.waits[k].push(Input::Gone(gone.clone()));
            return;
        }
        if let Some(open) = self.speaking[k].take_if(|open| open.ear_line == gone.ear_line) {
            self.close(&open, 0, None);
        }
        for over in self.over[k].iter_mut().filter(|over| over.ear_line == gone.ear_line) {
            over.said = None;
        }
        for i in self.parts(gone.side, gone.ear_line) {
            if self.lines[i].phase == Phase::Gone {
                self.counts.late += 1;
            } else {
                self.remove(i, gone.reason);
            }
        }
        self.let_go(k);
    }

    /// The places in `lines` of one line of ear 1, the newest first: more than one when it was cut here, none when nothing of it
    /// was ever shown.
    fn parts(&self, side: Side, ear_line: u64) -> Vec<usize> {
        // Its numbers may have begun again: the newest line with this one.
        let newest = self.lines.iter().rev().find(|entry| entry.line.side == side && entry.ear_line == ear_line);
        newest.map_or_else(Vec::new, |entry| self.parts_of(entry.whole))
    }

    fn parts_of(&self, whole: u64) -> Vec<usize> {
        (0..self.lines.len()).rev().filter(|i| self.lines[*i].whole == whole).collect()
    }

    /// The place in `lines` of the line that has these words of ear 1's line `ear_line`, all of them and no others, and its own text of
    /// them: a full stop may have come since. None: nobody has them, or another part of it has some of them.
    pub(super) fn with_words(&self, side: Side, ear_line: u64, words: &str) -> Option<(usize, String)> {
        let words: Vec<&str> = words.split_whitespace().collect();
        let texts = |i: usize| self.lines[i].line.heard.as_ref().map(|heard| (i, heard.text.clone()));
        let has_them = |(_, text): &(usize, String)| {
            let said: Vec<String> = text.split_whitespace().map(str::to_string).collect();
            said.len() == words.len() && begins_with(&words, &said)
        };
        self.parts(side, ear_line).into_iter().filter_map(texts).find(has_them)
    }

    pub(super) fn remove(&mut self, i: usize, reason: GoneReason) {
        #[derive(Serialize)]
        struct LineGone<'a> {
            line_id: &'a str,
            reason: GoneReason,
        }
        self.take_back_line(i);
        self.stop_doubts(i);
        let entry = &mut self.lines[i];
        if reason == GoneReason::Empty && !entry.picked.is_empty() {
            let line = &entry.line;
            self.chosen[place_of(line.side)].push(Chosen { from: line.start_ms, to: line.end_ms.unwrap_or(line.start_ms), is_next: true });
        }
        let line_id = entry.line.id.clone();
        entry.phase = Phase::Gone;
        entry.work = None;
        entry.sounds = Vec::new();
        (entry.asked, entry.picked, entry.waiting, entry.rounds, entry.plain) = (Vec::new(), Vec::new(), Vec::new(), Vec::new(), None);
        entry.read = None;
        entry.line.facts = Vec::new();
        entry.line.shown.text = String::new();
        entry.line.heard = None;
        entry.line.translation = None;
        self.send("line.gone", &LineGone { line_id: &line_id, reason });
    }
}

/// A fact of a line that is still spoken: only where it stands (section 4.1).
fn bare(kind: String, in_shown: Place) -> Fact {
    Fact {
        id: String::new(),
        kind,
        value: None,
        unit: None,
        per: None,
        range: None,
        soft: false,
        two_meanings: Vec::new(),
        also: Vec::new(),
        name_id: None,
        state: State::Held,
        ears: None,
        tries: None,
        in_heard: None,
        in_shown,
        in_translation: None,
        missing: Vec::new(),
        sound: None,
        readings: Vec::new(),
        question: None,
    }
}

/// New facts name each other by their place in the list (`#0`, `#1`) until they have ids. Here each one gets that name
/// itself, so the names stay right when one of them is dropped.
pub fn named(facts: Vec<Fact>) -> Vec<Fact> {
    let name = |(k, fact): (usize, Fact)| if fact.id.is_empty() { Fact { id: format!("#{k}"), ..fact } } else { fact };
    facts.into_iter().enumerate().map(name).collect()
}

/// Puts the ids into the facts and into the ranges that name them.
pub fn name_facts(facts: &mut [Fact], ids: &[String]) {
    let before: Vec<String> = facts.iter().map(|fact| fact.id.clone()).collect();
    for (fact, id) in facts.iter_mut().zip(ids) {
        fact.id.clone_from(id);
        if let Some(range) = &mut fact.range
            && let Some(k) = before.iter().position(|name| *name == range.with)
        {
            range.with.clone_from(&ids[k]);
        }
    }
    close_ranges(facts);
}

/// The words of a line that is too long, up to the limit (section 6).
fn shorten(text: &str) -> String {
    let text = tidy(text);
    match word_places(&text).iter().rposition(|place| place[1] <= MOST_SAID) {
        Some(last) => text.split(' ').take(last + 1).collect::<Vec<_>>().join(" "),
        None => String::new(),
    }
}

/// The times of the words, inside the line and in order. Words without times share what is free between their neighbours.
fn in_line(mut words: Vec<HeardWord>, start: u64, end: u64) -> Vec<HeardWord> {
    let (mut from, mut free) = (start, start);
    let mut k = 0;
    while k < words.len() {
        let next = words[k..].iter().position(|word| word.start_ms.is_some() && word.end_ms.is_some()).map_or(words.len(), |n| k + n);
        let known = words.get(next).and_then(|word| word.start_ms.zip(word.end_ms));
        let to = known.map_or(end, |(start_ms, _)| start_ms.clamp(from, end));
        share(&mut words[k..next], free.min(to), to);
        if let Some((_, end_ms)) = known {
            (from, free) = (to, end_ms.clamp(to, end));
            (words[next].start_ms, words[next].end_ms) = (Some(from), Some(free));
        }
        k = next + 1;
    }
    words
}

/// Gives each word a part of this time, as long as its letters are many.
fn share(words: &mut [HeardWord], from: u64, to: u64) {
    let all = words.iter().map(|word| units(&word.text) as u64 + 1).sum::<u64>().max(1);
    let mut before = 0;
    for word in words {
        word.start_ms = Some(from + (to - from) * before / all);
        before += units(&word.text) as u64 + 1;
        word.end_ms = Some(from + (to - from) * before / all);
    }
}

/// Where each word of the text is in the recording and how sure ear 1 was of it, for a word our user wants to hear again.
fn sounds_of(text: &str, words: &[HeardWord], start: u64, end: u64) -> Vec<(u32, u32, f32)> {
    let small = |ms: Option<u64>| ms.and_then(|ms| u32::try_from(ms).ok()).unwrap_or(u32::MAX);
    let all: Vec<HeardWord>;
    let words = if words.len() == word_places(text).len() {
        words
    } else {
        let bare = |word: &str| HeardWord { text: word.to_string(), start_ms: None, end_ms: None, conf: None };
        all = in_line(text.split(' ').map(bare).collect(), start, end);
        &all
    };
    words.iter().map(|word| (small(word.start_ms), small(word.end_ms), word.conf.unwrap_or(1.0) as f32)).collect()
}

/// A share between 0 and 1 with three digits behind the point.
fn short(conf: f64) -> f64 {
    if conf.is_finite() { (conf.clamp(0.0, 1.0) * 1000.0).round() / 1000.0 } else { 0.0 }
}

#[cfg(test)]
mod tests {
    use serde_json::{Value, json};

    use super::in_line;
    use crate::input::HeardWord;
    use crate::keeper::testing::Call;
    use crate::output::Job;

    /// All words of line number `n` so far.
    fn words(call: &mut Call, at: u64, n: u64, start: u64, fixed: &str) {
        let fixed: Vec<&str> = fixed.split(' ').collect();
        call.put(at, "words", json!({"side": "them", "ear_line": n, "start_ms": start, "fixed": fixed, "lang": "en"}));
    }

    fn end(call: &mut Call, at: u64, n: u64, [start, end]: [u64; 2], text: &str) {
        call.put(at, "end", json!({"side": "them", "ear_line": n, "start_ms": start, "end_ms": end, "text": text, "lang": "en"}));
    }

    fn stop(call: &mut Call, at: u64, state: &str) {
        call.put(at, "call", json!({"state": state}));
        call.stands = Some(at);
    }

    /// The finished lines: their words, start and end.
    fn finished(call: &Call) -> Vec<(String, u64, u64)> {
        let number = |value: &Value| value.as_u64().expect("a number");
        let row = |message: &Value| {
            let line = &message["data"]["line"];
            (line["shown"]["text"].as_str().expect("a text").to_string(), number(&line["start_ms"]), number(&line["end_ms"]))
        };
        call.sent.iter().filter(|message| message["type"] == "line.final").map(row).collect()
    }

    fn rows(rows: &[(&str, u64, u64)]) -> Vec<(String, u64, u64)> {
        rows.iter().map(|(text, start, end)| (text.to_string(), *start, *end)).collect()
    }

    #[test]
    fn a_line_that_comes_while_the_recording_stands_ends_where_it_stands() {
        for state in ["paused", "after"] {
            let mut call = Call::new();
            words(&mut call, 1_800, 1, 1_000, "One");
            stop(&mut call, 2_000, state);
            // The line has ended here, and ear 1 still brings the rest of it.
            words(&mut call, 3_500, 1, 1_000, "One two");
            call.until(6_000);
            assert_eq!(finished(&call), rows(&[("One", 1_000, 2_000), ("two", 1_999, 2_000)]), "{state}");
            assert!(call.sent.iter().all(|message| message["at_ms"].as_u64() <= Some(2_000)), "{state}: no message is later than the recording");
        }
    }

    #[test]
    fn a_new_line_ends_the_open_one_first() {
        let mut call = Call::new();
        words(&mut call, 1_800, 1, 1_000, "The first line");
        end(&mut call, 3_000, 2, [2_200, 2_900], "The second one");
        words(&mut call, 4_000, 3, 3_500, "And a third");
        // Something of a line that ear 1 has ended.
        words(&mut call, 4_100, 2, 2_200, "The second one again");
        // It ends the first one only now, with the words that it ended with here. Once more is too late.
        end(&mut call, 4_200, 1, [1_000, 2_000], "The first line");
        assert_eq!(call.keeper.counts().late, 1);
        end(&mut call, 4_300, 1, [1_000, 2_000], "The first line again");
        words(&mut call, 5_000, 4, 4_800, "And a fourth");
        assert_eq!(finished(&call), rows(&[("The first line", 1_000, 1_800), ("The second one", 2_200, 2_900), ("And a third", 3_500, 4_000)]));
        assert_eq!(call.keeper.counts().late, 2);
    }

    /// The last sentence of a stream comes when the next stream's words are a line already.
    #[test]
    fn a_line_said_before_the_open_one_ends_at_its_own_place_and_the_open_one_goes_on() {
        let mut call = Call::new();
        end(&mut call, 1_000, 1, [100, 900], "Good morning");
        words(&mut call, 1_800, 2, 1_200, "We pay fifty");
        words(&mut call, 3_000, 3, 2_600, "The second");
        // Two of them, and the line that the record had ended by itself goes.
        call.put(4_000, "gone", json!({"side": "them", "ear_line": 2, "reason": "empty"}));
        end(&mut call, 4_000, 4, [1_200, 1_900], "We pay fifteen");
        end(&mut call, 4_000, 5, [1_950, 2_300], "and not later");
        words(&mut call, 4_300, 3, 2_600, "The second price");
        end(&mut call, 5_000, 3, [2_600, 4_800], "The second price is fixed");
        words(&mut call, 6_000, 6, 5_500, "That is");
        end(&mut call, 6_500, 6, [5_500, 6_400], "That is all");
        let all = [("Good morning", 100, 900), ("We pay fifty", 1_200, 1_800), ("The second price is fixed", 2_600, 4_800), ("We pay fifteen", 1_200, 1_900), ("and not later", 1_950, 2_300), ("That is all", 5_500, 6_400)];
        assert_eq!(finished(&call), rows(&all));
        assert!(lines(&call).iter().all(|(text, is_cut, _)| *is_cut == (text == "We pay fifty")), "nothing else was cut: {:?}", lines(&call));
        assert_eq!((call.newest("line.gone")["line_id"].as_str(), call.keeper.counts().late), (Some("them-2"), 0));
        // Its place is behind the line before it, as every reader puts them: by when they began.
        assert_eq!(call.newest_line()["id"], "them-6", "and no number is used twice");
    }

    /// The lines of them as a reader has them: when each came to its end, or went, in the order of the messages.
    fn told(call: &Call) -> Vec<(String, String)> {
        let of = |message: &Value| match message["type"].as_str()? {
            "line.final" => Some(("final".to_string(), message["data"]["line"]["shown"]["text"].as_str()?.to_string())),
            "line.gone" => Some(("gone".to_string(), message["data"]["line_id"].as_str()?.to_string())),
            _ => None,
        };
        call.sent.iter().filter_map(of).collect()
    }

    fn pairs(rows: &[(&str, &str)]) -> Vec<(String, String)> {
        rows.iter().map(|(what, text)| (what.to_string(), text.to_string())).collect()
    }

    const CHOSEN: &str = "We pay fifteen percent first";

    /// 15 or 50 percent, as both ears heard it in `text`.
    fn percent(id: &str, text: &str, value: u64, state: &str, ears: [u64; 2]) -> Value {
        let word = |value: u64| if value == 15 { "fifteen percent" } else { "fifty percent" };
        let at = text.find(word(value)).expect("it is there");
        let at = [at, at + word(value).len()];
        let mut readings = vec![json!({"value": value, "text": word(value), "ears": ears[0]})];
        if ears[1] > 0 {
            readings.push(json!({"value": 65 - value, "text": word(65 - value), "ears": ears[1]}));
        }
        json!({"id": format!("{id}/f1"), "kind": "percent", "value": value, "state": state, "ears": ears[0], "tries": 1, "in_heard": at, "in_shown": at, "sound": [1_300, 1_600], "readings": readings})
    }

    fn settle(call: &mut Call, at: u64, id: &str, text: &str, fact: Value) {
        call.put(at, "settled", json!({"line_id": id, "made_from": text, "shown": {"text": text, "from": "ear1"}, "ears": 2, "facts": [fact]}));
    }

    /// Our user taps the percent of this line.
    fn choose(call: &mut Call, at: u64, id: &str) {
        let line = standing(call).into_iter().find(|line| line["id"] == id).expect("it stands");
        call.put(at, "command", json!({"command": "fact.pick", "command_id": format!("k-{at}"), "call": "c_1", "data": {"line_id": id, "fact_id": the_percent(&line)["id"], "reading": 0}}));
        assert_eq!(call.newest("fact.clear")["by"], "tap");
    }

    /// A break has cut a line, and our user has tapped 15 in it.
    fn chosen() -> Call {
        let mut call = Call::new();
        words(&mut call, 1_800, 1, 1_000, CHOSEN);
        call.put(2_000, "break", json!({"side": "them"}));
        call.until(3_600);
        settle(&mut call, 3_700, "them-1", CHOSEN, percent("them-1", CHOSEN, 15, "checking", [1, 1]));
        choose(&mut call, 4_000, "them-1");
        call
    }

    fn the_percent(line: &Value) -> &Value {
        line["facts"].as_array().and_then(|facts| facts.iter().find(|fact| fact["kind"] == "percent")).expect("the percent")
    }

    /// The lines that stand, each as it is now.
    fn standing(call: &Call) -> Vec<Value> {
        let mut lines: Vec<Value> = Vec::new();
        for message in &call.sent {
            let data = &message["data"];
            if message["type"] == "line.gone" {
                lines.retain(|line| line["id"] != data["line_id"]);
            } else if data["line"].is_object() {
                match lines.iter_mut().find(|line| line["id"] == data["line"]["id"]) {
                    Some(line) => *line = data["line"].clone(),
                    None => lines.push(data["line"].clone()),
                }
            }
        }
        lines
    }

    fn texts(lines: &[Value]) -> Vec<&str> {
        lines.iter().filter_map(|line| line["shown"]["text"].as_str()).collect()
    }

    /// Ear 1 says other words than those in which our user tapped the right number. All of its words stand there, also a "not" that came
    /// only now. And nothing in them is sure before he taps again, though both ears say the same.
    #[test]
    fn a_choice_of_our_user_is_never_passed_over_silently() {
        type Says = (&'static str, fn(&mut Call, &str));
        let ways: [Says; 5] = [
            ("the same line ends", |call, text| end(call, 6_000, 1, [1_000, 5_900], text)),
            ("it goes on first", |call, text| {
                words(call, 5_000, 1, 1_000, &format!("{text} and"));
                end(call, 6_000, 1, [1_000, 5_900], text);
            }),
            ("the next stream says it again", |call, text| {
                call.put(5_000, "gone", json!({"side": "them", "ear_line": 1, "reason": "empty"}));
                words(call, 5_000, 2, 1_100, "We");
                end(call, 6_000, 2, [1_100, 5_900], text);
            }),
            ("and without times", |call, text| {
                call.put(5_000, "gone", json!({"side": "them", "ear_line": 1, "reason": "empty"}));
                end(call, 6_000, 2, [5_000, 5_900], text);
            }),
            ("while a later line is being spoken", |call, text| {
                words(call, 5_000, 3, 4_800, "The second");
                call.put(5_200, "gone", json!({"side": "them", "ear_line": 1, "reason": "empty"}));
                end(call, 5_200, 4, [1_000, 4_500], text);
                end(call, 6_000, 3, [4_800, 5_900], "The second price");
            }),
        ];
        let rows = [
            ("We cannot pay fifteen percent first", 15),
            ("We pay fifteen percent never", 15),
            ("We pay fifteen percent Monday not Sunday", 15),
            ("We pay fifty percent first", 50),
            ("We pay fifty percent first today", 50),
            ("We pay fifty percent", 50),
        ];
        for (way, says) in ways {
            for (text, value) in rows {
                let mut call = chosen();
                says(&mut call, text);
                call.until(6_300);
                let lines = standing(&call);
                assert_eq!(texts(&lines).into_iter().filter(|text| !text.starts_with("The second")).collect::<Vec<_>>(), [text], "{way}");
                let line = lines.iter().find(|line| line["shown"]["text"] == text).expect("it stands");
                assert_eq!(line["cut"], true, "{way}: {text}");
                let id = line["id"].as_str().expect("an id").to_string();
                settle(&mut call, 6_400, &id, text, percent(&id, text, value, "clear", [2, 0]));
                call.until(14_000);
                let now = |call: &Call| standing(call).into_iter().find(|line| line["id"] == id.as_str()).expect("it stands");
                assert!(now(&call)["facts"].as_array().expect("facts").iter().all(|fact| fact["state"] == "not_checked"), "{way}: {text}: {}", now(&call));
                choose(&mut call, 15_000, &id);
                let line = now(&call);
                assert_eq!((&the_percent(&line)["value"], &the_percent(&line)["state"], line.get("cut")), (&json!(value), &json!("clear"), None), "{way}: {text}");
            }
        }
        // What only goes on leaves his line and his choice alone, and a line that is said later has nothing to do with them.
        let mut call = chosen();
        end(&mut call, 6_000, 1, [1_000, 5_900], "We pay fifteen percent first, today");
        end(&mut call, 8_000, 2, [7_000, 7_900], "That is all");
        let lines = standing(&call);
        assert_eq!(texts(&lines), [CHOSEN, "today", "That is all"]);
        assert_eq!((&lines[0]["facts"][0]["value"], &lines[0]["facts"][0]["state"]), (&json!(15), &json!("clear")));
        assert!(lines[2].get("cut").is_none());
    }

    /// Whatever ear 1 says of such a line, and however many words: they stand there once, nothing stays open, and nothing breaks.
    #[test]
    fn a_line_on_which_our_user_chose_takes_every_number_of_words() {
        // Every row of up to `most` of these two words.
        let rows = |most: u32| (0..=most).flat_map(|len| (0..1_u32 << len).map(move |bits| (0..len).map(|k| ["first", "today"][(bits >> k & 1) as usize]).collect::<Vec<_>>().join(" ")));
        let more = || [format!("{CHOSEN} today"), CHOSEN.to_string(), "We pay fifty percent first today and".to_string(), "We pay".to_string()];
        for text in rows(6).chain(more()) {
            for guess in rows(3).chain(more()) {
                let mut call = chosen();
                words(&mut call, 5_000, 1, 1_000, &guess);
                call.until(5_500);
                end(&mut call, 6_000, 1, [1_000, 5_900], &text);
                call.until(9_000);
                let lines = standing(&call);
                assert_eq!(texts(&lines).join(" "), text, "{guess} -> {text}");
                assert!(lines.iter().all(|line| line["state"] != "moving"), "{guess} -> {text}: a line stays open");
            }
        }
    }

    /// Two lines of a side were ended here. Ear 1 ends the first one with other words, and then the second one.
    #[test]
    fn a_line_that_is_said_anew_is_no_newer_one() {
        let mut call = Call::new();
        words(&mut call, 1_800, 1, 1_000, "We pay fifteen");
        words(&mut call, 3_000, 2, 2_600, "The second price");
        call.put(3_100, "break", json!({"side": "them"}));
        call.until(5_000);
        end(&mut call, 5_100, 1, [1_000, 2_000], "We pay fifty");
        end(&mut call, 5_200, 2, [2_600, 3_050], "The second price is fixed");
        assert_eq!(texts(&standing(&call)), ["The second price", "We pay fifty", "is fixed"]);
    }

    /// Our user picks the language while the sentence is being said, and the ear names none. Nothing of it was there before, so it is in the
    /// language he hears.
    #[test]
    fn a_sentence_that_runs_while_the_language_is_picked_is_in_that_language() {
        for has_words in [0, 1, 2] {
            let mut call = Call::new();
            call.put(1_000, "end", json!({"side": "them", "ear_line": 1, "start_ms": 200, "end_ms": 900, "text": "Good morning"}));
            call.put(2_900, "call", json!({"sides": {"me": {"lang": "en"}, "them": {"lang": "ar"}}}));
            if has_words > 0 {
                let until = (has_words == 2).then_some(2_700);
                call.put(3_000, "words", json!({"side": "them", "ear_line": 2, "start_ms": 1_500, "until_ms": until, "fixed": ["نريد", "خصم"]}));
            }
            call.put(4_000, "end", json!({"side": "them", "ear_line": 2, "start_ms": 1_500, "end_ms": 3_900, "text": "نريد خصم خمسة عشر بالمئة"}));
            let line = &call.newest("line.final")["line"];
            assert_eq!((line["side_lang"].as_str(), line["translation"]["lang"].as_str()), (Some("ar"), Some("en")), "words {has_words}");
            assert_eq!(line["facts"].as_array().map(Vec::len), Some(1), "the percent is found");
        }
        // It was over when he picked, and nothing was said after it.
        let mut call = Call::new();
        call.put(2_900, "call", json!({"sides": {"me": {"lang": "en"}, "them": {"lang": "ar"}}}));
        call.put(3_000, "end", json!({"side": "them", "ear_line": 1, "start_ms": 1_500, "end_ms": 2_600, "text": "We want fifteen percent"}));
        assert_eq!(call.newest("line.final")["line"]["side_lang"].as_str(), Some("en"));
    }

    /// A pause cuts a line behind its last word, and ear 1 ends it with a full stop more. It is the same line.
    #[test]
    fn a_full_stop_more_keeps_the_translation_of_a_line_that_was_cut() {
        for is_late in [false, true] {
            let mut call = Call::new();
            call.put(10, "relay", json!("away"));
            words(&mut call, 1_800, 1, 1_000, "Good morning my friend");
            call.put(2_000, "break", json!({"side": "them"}));
            call.until(3_600);
            let own = "صباح الخير يا صديقي.";
            let mut whole = json!({"side": "them", "ear_line": 1, "start_ms": 1_000, "end_ms": 1_900, "text": "Good morning my friend.", "lang": "en"});
            if is_late {
                call.put(3_700, "end", whole);
                call.put(3_900, "own_translation", json!({"side": "them", "ear_line": 1, "made_from": "Good morning my friend.", "text": own}));
            } else {
                whole["translation"] = json!(own);
                call.put(3_700, "end", whole);
            }
            assert_eq!(told(&call).len(), 1, "one line");
            assert_eq!(call.newest("line.translation")["line"]["translation"]["text"], own, "late {is_late}");
        }
    }

    /// "Its `line.final` comes before the next line of that side starts" (section 6). So what an old stream says late waits until the
    /// line that is being spoken is over, however that one ends. Then it comes at once, in the order it was said.
    #[test]
    fn what_comes_late_waits_for_the_line_being_spoken_and_is_never_lost() {
        type Ends = (&'static str, fn(&mut Call));
        let ways: [Ends; 7] = [
            ("ear 1 ends it", |call| end(call, 5_000, 3, [2_600, 4_800], "The second price")),
            ("the next line begins, and its end was lost", |call| words(call, 5_000, 6, 4_900, "That is")),
            ("it was nothing", |call| call.put(5_000, "gone", json!({"side": "them", "ear_line": 3, "reason": "empty"}))),
            ("it was our own voice", |call| call.put(5_000, "gone", json!({"side": "them", "ear_line": 3, "reason": "echo"}))),
            ("a break", |call| {
                call.put(5_000, "break", json!({"side": "them"}));
                call.until(6_500);
            }),
            ("a pause", |call| {
                call.put(5_000, "call", json!({"state": "paused"}));
                call.stands = Some(5_000);
                call.until(6_500);
            }),
            ("the call is over", |call| call.put(5_000, "call", json!({"state": "ended"}))),
        ];
        for (way, over) in ways {
            let mut call = Call::new();
            end(&mut call, 1_000, 1, [100, 900], "Good morning");
            words(&mut call, 1_800, 2, 1_200, "We pay fifty");
            words(&mut call, 3_000, 3, 2_600, "The second price");
            let before = pairs(&[("final", "Good morning"), ("final", "We pay fifty")]);
            assert_eq!(told(&call), before, "{way}");
            // The half that the record ended goes, and all of it comes as one line. The half stands until then: nothing disappears.
            call.put(4_000, "gone", json!({"side": "them", "ear_line": 2, "reason": "empty"}));
            end(&mut call, 4_000, 4, [1_200, 1_900], "We pay fifteen");
            end(&mut call, 4_000, 5, [1_950, 2_300], "and not later");
            assert_eq!(told(&call), before, "{way}: it waits");
            over(&mut call);
            let mut rows = told(&call).split_off(before.len());
            let running = rows.iter().position(|(what, text)| (what == "final" && text == "The second price") || text == "them-3");
            assert_eq!(running, Some(0), "{way}: the running line is over first: {rows:?}");
            rows.remove(0);
            assert_eq!(rows, pairs(&[("gone", "them-2"), ("final", "We pay fifteen"), ("final", "and not later")]), "{way}");
        }
    }

    /// Its translation comes while it waits, and goes with it. One that is only a part never stands there as the whole one.
    #[test]
    fn the_translation_of_a_line_that_waits_goes_with_it() {
        for (part, relay, own_stands) in [(false, "on", true), (true, "on", false), (true, "away", true)] {
            let mut call = Call::new();
            call.put(10, "relay", json!(relay));
            words(&mut call, 1_800, 2, 1_200, "We pay");
            words(&mut call, 3_000, 3, 2_600, "The second price");
            call.put(4_000, "end", json!({"side": "them", "ear_line": 4, "start_ms": 1_950, "end_ms": 2_300, "text": "Good morning, my friend.", "lang": "en"}));
            // Another one's, and its own.
            call.put(4_300, "own_translation", json!({"side": "them", "ear_line": 4, "made_from": "Good morning.", "text": "كلام آخر."}));
            call.put(4_500, "own_translation", json!({"side": "them", "ear_line": 4, "made_from": "Good morning, my friend.", "text": "صباح الخير يا صديقي.", "part": part}));
            end(&mut call, 5_000, 3, [2_600, 4_800], "The second price");
            call.until(6_600);
            let line = call.sent.iter().rev().map(|message| &message["data"]["line"]).find(|line| line["shown"]["text"] == "Good morning, my friend.").expect("it came");
            assert_eq!(line["translation"]["text"] == "صباح الخير يا صديقي.", own_stands, "part {part}, relay {relay}: {line}");
        }
    }

    /// What waits is said again or taken back: it comes once, or not at all.
    #[test]
    fn a_line_that_waits_comes_once_or_not_at_all() {
        for is_gone in [false, true] {
            let mut call = Call::new();
            words(&mut call, 1_800, 2, 1_200, "We pay");
            words(&mut call, 3_000, 3, 2_600, "The second price");
            end(&mut call, 4_000, 4, [1_950, 2_300], "and not later");
            if is_gone {
                call.put(4_100, "gone", json!({"side": "them", "ear_line": 4, "reason": "echo"}));
            } else {
                end(&mut call, 4_100, 4, [1_950, 2_300], "and not later");
                assert_eq!(call.keeper.counts().late, 1);
            }
            end(&mut call, 5_000, 3, [2_600, 4_800], "The second price");
            let mut rows = vec![("final", "We pay"), ("final", "The second price")];
            rows.extend((!is_gone).then_some(("final", "and not later")));
            assert_eq!(told(&call), pairs(&rows), "gone {is_gone}");
        }
    }

    /// Our user pauses in the middle of a line, and the record ends it there. Then the last sentence of the old stream comes, and
    /// after the pause the line goes on.
    #[test]
    fn a_line_that_a_pause_cut_goes_on_after_a_line_that_was_said_before_it() {
        for late in [0, 1, 2] {
            let mut call = Call::new();
            call.put(10, "call", json!({"sides": {"me": {"lang": "en"}, "them": {"lang": "ur"}}}));
            words(&mut call, 3_000, 2, 2_600, "یہ کرسی بہت");
            call.put(3_100, "call", json!({"state": "paused"}));
            call.stands = Some(3_100);
            call.until(5_500);
            for n in 0..late {
                end(&mut call, 5_600 + n, 3 + n, [1_200 + 500 * n, 1_600 + 500 * n], "پیر کو");
            }
            call.put(8_000, "call", json!({"state": "live"}));
            call.stands = Some(3_500);
            words(&mut call, 8_500, 2, 2_600, "یہ کرسی بہت آرام");
            end(&mut call, 9_000, 2, [2_600, 3_400], "یہ کرسی بہت آرام دہ ہے");
            let is_rest = |text: &str| !text.starts_with("پیر");
            let rest: Vec<_> = lines(&call).into_iter().map(|(text, ..)| text).filter(|text| is_rest(text)).collect();
            assert_eq!(rest, ["یہ کرسی بہت", "آرام دہ ہے"], "{late} late lines: every word once");
            assert_eq!(call.keeper.counts().late, 0, "{late} late lines");
            // The translation of the whole line fits neither part of it.
            call.put(9_200, "own_translation", json!({"side": "them", "ear_line": 2, "made_from": "یہ کرسی بہت آرام دہ ہے", "text": "This chair is very comfortable"}));
            call.until(20_000);
            assert!(!call.sent.iter().any(|message| message["data"]["line"]["translation"]["text"].as_str().is_some_and(|text| text.contains("comfortable"))), "{late} late lines");
            // An echo is taken back with both.
            call.put(20_100, "gone", json!({"side": "them", "ear_line": 2, "reason": "echo"}));
            let gone = call.sent.iter().filter(|message| message["type"] == "line.gone").count();
            assert_eq!(gone, 2, "{late} late lines");
        }
    }

    /// Only ear 1 knows where its line ends. What was ended here in a pause is a guess until then.
    #[test]
    fn the_end_that_ear_1_says_is_right_whatever_was_ended_here() {
        let rows: [(&str, &str, &str, &str, &[&str]); 7] = [
            ("the same words", "We pay fifty", "We pay fifty", "ندفع خمسين", &["We pay fifty"]),
            ("more words", "We pay fifty", "We pay fifty now.", "ندفع خمسين الآن.", &["We pay fifty", "now."]),
            ("a comma and a small letter", "Well We pay", "Well, we pay fifty.", "حسنًا، ندفع خمسين.", &["Well We pay", "fifty."]),
            ("half a number", "We pay fif", "We pay fifteen today.", "ندفع خمسة عشر اليوم.", &["We pay fifteen today."]),
            ("another number", "We pay 1.5", "We pay 15 now.", "ندفع 15 الآن.", &["We pay 15 now."]),
            ("fewer words", "We pay fifty That is", "We pay fifty", "ندفع خمسين", &["We pay fifty"]),
            ("other words", "We may fly", "Women fly.", "النساء يطرن.", &["Women fly."]),
        ];
        let mut wrong = Vec::new();
        for (name, first, last, own, wanted) in rows {
            for (says_more, next) in [(false, false), (true, false), (false, true)] {
                let mut call = Call::new();
                words(&mut call, 1_800, 1, 1_000, first);
                stop(&mut call, 2_000, "paused");
                call.put(8_000, "call", json!({"state": "live"}));
                call.stands = Some(3_500);
                if says_more {
                    words(&mut call, 8_100, 1, 1_000, last);
                }
                if next {
                    // The next line is being spoken already, and it goes on.
                    words(&mut call, 8_100, 2, 3_000, "The next");
                }
                call.put(8_600, "end", json!({"side": "them", "ear_line": 1, "start_ms": 1_000, "end_ms": 2_900, "text": last, "lang": "en", "translation": own}));
                if next {
                    end(&mut call, 9_000, 2, [3_000, 3_400], "The next one.");
                }
                call.until(20_000);
                let is_there = |line: &&Value| !call.sent.iter().any(|message| message["type"] == "line.gone" && message["data"]["line_id"] == line["id"]);
                let mut all: Vec<&Value> = Vec::new();
                for line in call.sent.iter().map(|message| &message["data"]["line"]).filter(|line| line.is_object()).filter(is_there) {
                    all.retain(|old| old["id"] != line["id"]);
                    all.push(line);
                }
                all.sort_by_key(|line| line["start_ms"].as_u64());
                let now: Vec<_> = all.iter().filter_map(|line| line["shown"]["text"].as_str()).collect();
                let mut wanted = wanted.to_vec();
                // A translation of the whole line stands under the whole line, or nowhere.
                let has_own: Vec<_> = all.iter().filter(|line| line["translation"]["text"] == own).filter_map(|line| line["shown"]["text"].as_str()).collect();
                let whole: Vec<_> = wanted.iter().copied().filter(|_| wanted.len() == 1).collect();
                if next {
                    wanted.push("The next one.");
                }
                if now != wanted || has_own != whole || call.keeper.counts().late != 0 {
                    wrong.push(format!("{name}, {says_more}, {next}: {now:?}, translated {has_own:?}, late {}", call.keeper.counts().late));
                }
            }
        }
        assert!(wrong.is_empty(), "{wrong:#?}");
    }

    /// The live translation of a line that was cut here is about all of it.
    #[test]
    fn the_rest_of_a_line_that_was_cut_has_no_live_translation() {
        let mut call = Call::new();
        let live = |at: u64, fixed: &str, ours: &str, call: &mut Call| {
            let of = |text: &str| text.split(' ').map(str::to_string).collect::<Vec<_>>();
            call.put(at, "words", json!({"side": "them", "ear_line": 1, "start_ms": 1_000, "fixed": of(fixed), "lang": "en", "translation": {"fixed": of(ours)}}));
        };
        live(1_800, "We do not", "لا", &mut call);
        call.put(2_000, "break", json!({"side": "them"}));
        // "لا نوافق" is "we do not agree".
        live(5_000, "We do not agree to this", "لا نوافق على", &mut call);
        call.until(6_000);
        let line = call.newest_line();
        assert_eq!((&line["shown"]["text"], &line["translation"]["text"]), (&json!("agree to this"), &json!("")));
    }

    /// The side speaks Arabic by then, and the ear names no language: "خمسة" and "five" are read in another way.
    #[test]
    fn a_line_that_comes_late_is_in_the_language_its_side_spoke_when_it_was_said() {
        let unnamed = |n: u64, start: u64, text: &str| json!({"side": "them", "ear_line": n, "start_ms": start, "end_ms": start + 700, "text": text});
        for is_open in [false, true] {
            let mut call = Call::new();
            call.put(1_000, "end", unnamed(1, 200, "Good morning"));
            call.put(2_000, "call", json!({"sides": {"me": {"lang": "en"}, "them": {"lang": "ar"}}}));
            call.put(3_500, "end", unnamed(2, 2_500, "صباح الخير"));
            if is_open {
                call.put(4_000, "words", json!({"side": "them", "ear_line": 3, "start_ms": 3_600, "fixed": ["نبدأ"]}));
            }
            call.put(4_200, "end", unnamed(4, 1_100, "We start on Monday"));
            call.put(4_300, "end", unnamed(5, 1_900, "The price is fifteen"));
            call.put(4_400, "end", unnamed(6, 1_950, "And that is all"));
            if is_open {
                call.put(4_500, "end", unnamed(3, 3_600, "نبدأ"));
            }
            for text in ["We start on Monday", "The price is fifteen", "And that is all"] {
                let is_it = |message: &&Value| message["type"] == "line.final" && message["data"]["line"]["shown"]["text"] == text;
                let late = &call.sent.iter().find(is_it).unwrap()["data"]["line"];
                assert_eq!(late["side_lang"].as_str(), Some("en"), "{text}");
                assert!(late["translation"].is_null(), "our user reads English: {text}");
            }
            call.put(6_000, "end", unnamed(7, 5_000, "شكرا لك"));
            let next = &call.newest("line.final")["line"];
            assert_eq!((next["side_lang"].as_str(), next["translation"]["lang"].as_str()), (Some("ar"), Some("en")), "the next one is not");
        }
    }

    #[test]
    fn an_older_message_takes_no_final_word_back() {
        let mut call = Call::new();
        words(&mut call, 1_500, 1, 1_000, "The first");
        words(&mut call, 1_800, 1, 1_000, "The first line");
        words(&mut call, 1_900, 1, 1_000, "The first");
        // Ear 1 never ends it.
        call.put(2_000, "break", json!({"side": "them"}));
        call.until(6_000);
        assert_eq!(finished(&call), rows(&[("The first line", 1_000, 2_000)]));
        assert_eq!(call.keeper.counts().late, 1);
    }

    /// The lines as the readers have them now: their words, whether they were cut off, and their state.
    fn lines(call: &Call) -> Vec<(String, bool, String)> {
        let mut all: Vec<&Value> = Vec::new();
        for line in call.sent.iter().map(|message| &message["data"]["line"]).filter(|line| line.is_object()) {
            match all.iter_mut().find(|old| old["id"] == line["id"]) {
                Some(old) => *old = line,
                None => all.push(line),
            }
        }
        let text = |value: &Value| value.as_str().expect("a text").to_string();
        all.into_iter().map(|line| (text(&line["shown"]["text"]), line["cut"] == true, text(&line["state"]))).collect()
    }

    fn row(text: &str, is_cut: bool, state: &str) -> (String, bool, String) {
        (text.to_string(), is_cut, state.to_string())
    }

    #[test]
    fn a_line_that_its_ear_never_finished_is_cut_and_nobody_is_sure_of_it() {
        let causes = [
            ("break", json!({"side": "them"})),
            ("call", json!({"state": "paused"})),
            ("call", json!({"captions": "off"})),
            ("call", json!({"state": "after"})),
            ("call", json!({"state": "ended"})),
            ("words", json!({"side": "them", "ear_line": 2, "start_ms": 1_950, "fixed": ["The", "next"], "lang": "en"})),
        ];
        let mut wrong = Vec::new();
        for (name, data) in causes {
            let mut call = Call::new();
            words(&mut call, 1_800, 1, 1_000, "Let us begin");
            call.put(2_000, name, data.clone());
            if data["state"].is_string() {
                call.stands = Some(2_000);
            }
            call.until(8_000);
            let first = lines(&call).swap_remove(0);
            if first != row("Let us begin", true, "not_checked") {
                wrong.push(format!("{data}: {first:?}"));
            }
            // It comes with the end of the line, not before it.
            let of = |kind: &str| call.sent.iter().find(|message| message["type"] == kind).map(|message| message["data"]["line"].clone()).expect("the line");
            let (moving, last) = (of("line.words"), of("line.final"));
            if moving.get("cut").is_some() || (&last["cut"], &last["state"]) != (&json!(true), &json!("held")) {
                wrong.push(format!("{data}: {} and then {}", moving["cut"], last["cut"]));
            }
        }
        assert!(wrong.is_empty(), "{wrong:#?}");
    }

    #[test]
    fn a_line_that_its_ear_finished_in_time_is_not_cut() {
        for cause in [None, Some(("break", json!({"side": "them"}))), Some(("call", json!({"state": "paused"})))] {
            let mut call = Call::new();
            words(&mut call, 1_800, 1, 1_000, "Let us");
            if let Some((name, data)) = &cause {
                call.put(2_000, name, data.clone());
                call.stands = data["state"].is_string().then_some(2_000);
            }
            end(&mut call, 3_000, 1, [1_000, 1_900], "Let us begin now.");
            call.until(8_000);
            assert_eq!(lines(&call), [row("Let us begin now.", false, "clear")], "{cause:?}");
            // Only a line that was cut has the field.
            assert!(call.sent.iter().all(|message| message["data"]["line"].get("cut").is_none()), "{cause:?}");
        }
    }

    /// After an outage ear 1 hears up to two minutes of kept sound at once: what it says now was said long ago.
    #[test]
    fn a_line_of_kept_sound_ends_with_its_last_word_and_not_where_the_recording_is() {
        let spoken = |call: &mut Call, at: u64, n: u64, [start, until]: [u64; 2], fixed: &str| {
            let fixed: Vec<&str> = fixed.split(' ').collect();
            call.put(at, "words", json!({"side": "them", "ear_line": n, "start_ms": start, "until_ms": until, "fixed": fixed, "lang": "en"}));
        };
        let causes = [
            ("break", json!({"side": "them"})),
            ("call", json!({"captions": "reconnecting"})),
            ("call", json!({"captions": "off"})),
            ("call", json!({"state": "paused"})),
            ("call", json!({"state": "after"})),
            ("call", json!({"state": "ended"})),
            ("words", json!({"side": "them", "ear_line": 2, "start_ms": 6_000, "until_ms": 6_400, "fixed": ["Next"], "lang": "en"})),
        ];
        for (name, data) in causes {
            let mut call = Call::new();
            spoken(&mut call, 122_000, 1, [2_000, 3_400], "We pay 4000 dirhams");
            call.put(122_100, name, data.clone());
            if data["state"].is_string() {
                call.stands = Some(122_100);
            }
            call.until(123_600);
            assert_eq!(finished(&call)[0], rows(&[("We pay 4000 dirhams", 2_000, 3_400)])[0], "{data}");
            if name == "break" {
                // The other ear gets the sound of its words, and not two minutes.
                let asked = call.jobs.iter().filter_map(|job| if let Job::SecondEar(job) = job { Some([job.start_ms, job.end_ms]) } else { None });
                assert_eq!(asked.collect::<Vec<_>>(), [[2_000, 3_400]]);
                spoken(&mut call, 124_000, 1, [2_000, 5_000], "We pay 4000 dirhams on Monday");
                end(&mut call, 124_500, 1, [2_000, 5_200], "We pay 4000 dirhams on Monday.");
                assert_eq!(finished(&call)[1], rows(&[("on Monday.", 3_400, 5_200)])[0], "the rest begins where it was cut");
            }
        }
        // A time that cannot be: before its line, or later than the recording.
        for (until, end_ms) in [(500, 2_001), (900_000, 122_000)] {
            let mut call = Call::new();
            spoken(&mut call, 122_000, 1, [2_000, until], "We pay");
            call.put(122_000, "break", json!({"side": "them"}));
            call.until(124_000);
            assert_eq!(finished(&call), rows(&[("We pay", 2_000, end_ms)]), "{until}");
        }
    }

    /// The new stream's first words and "the captions are on again" come in the same moment, in any order.
    #[test]
    fn a_line_whose_words_still_come_is_not_cut_because_the_captions_come_back_a_moment_later() {
        for back in [Some(2_050), Some(4_500), None] {
            let mut call = Call::new();
            call.put(1_000, "call", json!({"captions": "reconnecting"}));
            let said = ["We", "pay", "4000", "dirhams", "on", "Monday"];
            for n in 1..=said.len() {
                let at = 2_000 + n as u64 * 600;
                if let Some(back) = back.filter(|back| (at - 600..at).contains(back)) {
                    call.put(back, "call", json!({"captions": "on"}));
                }
                words(&mut call, at, 1, 1_500, &said[..n].join(" "));
            }
            assert_eq!(finished(&call), rows(&[]), "{back:?}: its words still come");
            call.until(9_000);
            // Nothing hears the call and nothing more comes: then it may not stay open.
            let left = if back.is_none() { rows(&[("We pay 4000 dirhams on Monday", 1_500, 5_600)]) } else { vec![] };
            assert_eq!(finished(&call), left, "{back:?}");
        }
    }

    /// What ear 1 guesses first may move: "Fifty" from 1.0 to 1.2 s was "If we" from 1.3 s on. An engine that gives a guess no time says that
    /// it begins now. It is the same line as long as its number is the same.
    #[test]
    fn an_open_line_stays_one_line_wherever_its_ear_says_that_it_begins() {
        for with_until in [true, false] {
            let mut call = Call::new();
            for (at, start, until, moving) in [(1_400, 1_000, 1_200, "Fifty"), (1_700, 1_300, 1_600, "If we"), (2_300, 2_250, 2_290, "If we pay")] {
                let moving: Vec<&str> = moving.split(' ').collect();
                call.put(at, "words", json!({"side": "them", "ear_line": 1, "start_ms": start, "until_ms": with_until.then_some(until), "fixed": [], "moving": moving, "lang": "en"}));
            }
            end(&mut call, 2_900, 1, [1_300, 2_400], "If we pay.");
            call.until(8_000);
            assert_eq!(lines(&call), [row("If we pay.", false, "clear")], "{with_until}");
        }
    }

    /// The captions are on again, and then somebody thinks for a moment in the middle of the sentence.
    #[test]
    fn a_pause_in_a_sentence_after_the_captions_came_back_cuts_nothing() {
        for on in [2_050, 2_900] {
            let mut call = Call::new();
            words(&mut call, 900, 1, 500, "Good morning");
            call.put(1_000, "call", json!({"captions": "reconnecting"}));
            call.put(2_000, "gone", json!({"side": "them", "ear_line": 1, "reason": "empty"}));
            words(&mut call, 2_000, 2, 1_500, "We pay");
            call.put(on, "call", json!({"captions": "on"}));
            words(&mut call, 5_000, 2, 1_500, "We pay 5,000 riyals");
            end(&mut call, 5_600, 2, [1_500, 5_000], "We pay 5,000 riyals.");
            assert_eq!(finished(&call), rows(&[("We pay 5,000 riyals.", 1_500, 5_000)]), "{on}");
        }
        // So does one whose stream broke too, before the captions were on.
        let mut call = Call::new();
        call.put(1_000, "call", json!({"captions": "reconnecting"}));
        words(&mut call, 2_000, 2, 1_500, "We pay");
        call.put(2_500, "break", json!({"side": "them"}));
        call.put(3_000, "call", json!({"captions": "on"}));
        call.until(8_000);
        assert_eq!(finished(&call).len(), 1, "{:?}", finished(&call));
        // A line that the break itself cut still ends, also when the captions are on again and nobody speaks.
        let mut call = Call::new();
        words(&mut call, 900, 1, 500, "Good morning");
        call.put(1_000, "break", json!({"side": "them"}));
        call.put(1_010, "call", json!({"captions": "reconnecting"}));
        call.put(1_500, "call", json!({"captions": "on"}));
        call.until(6_000);
        assert_eq!(finished(&call), rows(&[("Good morning", 500, 1_000)]));
    }

    /// "We do not agree to this price.", cut behind "not": the second part alone would be a yes.
    #[test]
    fn the_rest_of_a_line_that_was_cut_is_no_whole_sentence_either() {
        for by_ear in [true, false] {
            let mut call = Call::new();
            words(&mut call, 1_800, 1, 1_000, "We do not");
            call.put(2_000, "break", json!({"side": "them"}));
            // It was ended here in the meantime, and ear 1 goes on with it.
            words(&mut call, 5_000, 1, 1_000, "We do not agree to this price");
            if by_ear {
                end(&mut call, 5_500, 1, [1_000, 5_400], "We do not agree to this price.");
            }
            end(&mut call, 7_000, 2, [6_000, 6_900], "That is all.");
            call.until(20_000);
            let rest = if by_ear { "agree to this price." } else { "agree to this price" };
            assert_eq!(lines(&call), [row("We do not", true, "not_checked"), row(rest, true, "not_checked"), row("That is all.", false, "clear")], "{by_ear}");
        }
    }

    /// What has no room goes at the end of the line, and so may a "but not".
    #[test]
    fn a_line_whose_last_words_have_no_room_is_cut() {
        let long = |units: usize| format!("Let us begin{}", " fine".repeat((units - 12) / 5));
        let many = |facts: usize| format!("Let us begin with {}", vec!["15%"; facts].join(" and "));
        let rows = [
            ("as long as a line gets", long(1_600), 1_597, false),
            ("one word more", long(1_605), 1_597, true),
            ("as many facts as a line gets", many(50), many(50).len(), false),
            ("one more", many(51), many(50).len() + 4, true),
        ];
        let mut wrong = Vec::new();
        for (name, said, units, is_cut) in rows {
            let mut call = Call::new();
            end(&mut call, 19_000, 1, [1_000, 18_900], &said);
            call.until(40_000);
            let of = |kind: &str| call.sent.iter().find(|message| message["type"] == kind).map(|message| message["data"]["line"].clone()).expect("the line");
            let (last, now) = (of("line.final"), lines(&call).swap_remove(0));
            let kept = last["heard"]["text"].as_str().expect("a text").len();
            // Without a fact in it, nobody is in doubt about a whole line.
            let state = if is_cut || said.contains('%') { "not_checked" } else { "clear" };
            if (kept, last["cut"] == true, now.1, now.2.as_str()) != (units, is_cut, is_cut, state) {
                wrong.push(format!("{name}: {kept} of {} units, {}, {}, {}", said.len(), last["cut"], now.1, now.2));
            }
        }
        assert!(wrong.is_empty(), "{wrong:#?}");
    }

    /// "Why not" is a yes when the other side has just asked for one. Behind anything else it is asked, and never a yes.
    #[test]
    fn why_not_is_read_with_the_line_before() {
        let table: Value = serde_json::from_str(madad_core::short_answers::SHORT_ANSWERS).expect("the table");
        for case in table["after"]["cases"].as_array().expect("cases") {
            let mut call = Call::new();
            if case["before"].is_string() {
                call.put(2_100, "end", json!({"side": "me", "ear_line": 1, "start_ms": 1_000, "end_ms": 2_000, "text": case["before"], "lang": case["lang"]}));
            }
            call.put(4_100, "end", json!({"side": "them", "ear_line": 1, "start_ms": 3_000, "end_ms": 4_000, "text": case["text"], "lang": case["lang"]}));
            let line = &call.newest("line.final")["line"];
            let answer = line["facts"].as_array().expect("facts").iter().find(|fact| fact["kind"] == "yesno").map(|fact| (&fact["value"], &fact["readings"][0]["value"]));
            let (yes, no) = (json!("yes"), json!("no"));
            let want = match case["answer"].as_str() {
                Some("yes") => Some((&yes, &yes)),
                Some(_) => Some((&no, &no)),
                None => None,
            };
            assert_eq!(answer, want, "{case}");
        }
    }

    #[test]
    fn a_half_that_its_ear_ended_as_one_is_cut() {
        for is_cut in [false, true] {
            let mut call = Call::new();
            words(&mut call, 1_800, 1, 1_000, "Let us begin");
            call.put(2_000, "end", json!({"side": "them", "ear_line": 1, "start_ms": 1_000, "end_ms": 1_900, "text": "Let us begin", "lang": "en", "cut": is_cut}));
            call.until(8_000);
            assert_eq!(lines(&call), [row("Let us begin", is_cut, if is_cut { "not_checked" } else { "clear" })]);
        }
    }

    #[test]
    fn a_start_that_moves_a_little_is_no_new_line() {
        let mut call = Call::new();
        words(&mut call, 1_500, 1, 1_000, "The");
        words(&mut call, 1_800, 1, 940, "The first");
        end(&mut call, 2_300, 1, [1_080, 2_200], "The first line");
        assert_eq!(finished(&call), rows(&[("The first line", 1_000, 2_200)]));
        assert_eq!(call.keeper.counts().late, 0);
    }

    #[test]
    fn numbers_that_begin_again_are_new_lines() {
        let mut call = Call::new();
        end(&mut call, 2_100, 7, [1_000, 2_000], "Before the break");
        words(&mut call, 5_000, 1, 4_000, "After it");
        end(&mut call, 5_400, 1, [4_000, 5_300], "After it");
        words(&mut call, 7_000, 2, 6_000, "And on");
        end(&mut call, 7_400, 2, [6_000, 7_300], "And on");
        assert_eq!(finished(&call), rows(&[("Before the break", 1_000, 2_000), ("After it", 4_000, 5_300), ("And on", 6_000, 7_300)]));
    }

    #[test]
    fn a_line_is_taken_back_after_its_end_and_with_all_its_parts() {
        let mut call = Call::new();
        end(&mut call, 2_100, 1, [1_000, 2_000], "Mhm");
        words(&mut call, 3_000, 2, 2_500, "One");
        call.put(3_100, "break", json!({"side": "them"}));
        // It was ended here in the meantime, and ear 1 goes on with it.
        words(&mut call, 6_000, 2, 2_500, "One two");
        for (at, n) in [(6_100, 1), (6_200, 2)] {
            call.put(at, "gone", json!({"side": "them", "ear_line": n, "reason": "echo"}));
        }
        words(&mut call, 6_500, 2, 2_500, "One two three");
        let gone: Vec<&Value> = call.sent.iter().filter(|message| message["type"] == "line.gone").map(|message| &message["data"]["line_id"]).collect();
        assert_eq!(gone, ["them-1", "them-3", "them-2"]);
        assert_eq!(call.keeper.counts().late, 1);
    }

    /// The words of the rest come from the ear itself, with how sure it was of each.
    #[test]
    fn a_price_in_the_rest_of_a_cut_line_is_never_clear_by_one_ear() {
        for is_cut in [false, true] {
            let mut call = Call::new();
            call.put(1_000, "relay", json!("away"));
            if is_cut {
                words(&mut call, 1_800, 1, 1_000, "It is not");
                call.put(2_000, "break", json!({"side": "them"}));
                call.until(4_500);
            }
            let words: Vec<Value> = ["It", "is", "not", "4,000", "riyals."].iter().map(|text| json!({"text": text, "conf": 0.99})).collect();
            call.put(5_000, "end", json!({"side": "them", "ear_line": 1, "start_ms": 1_000, "end_ms": 4_900, "text": "It is not 4,000 riyals.", "lang": "en", "words": words}));
            let line = &call.newest("line.settled")["line"];
            let price = line["facts"].as_array().expect("facts").iter().find(|fact| fact["kind"] == "amount").expect("the price");
            assert_eq!((&line["cut"] == true, &price["state"]), (is_cut, &json!("not_checked")), "{}", line["shown"]["text"]);
        }
    }

    #[test]
    fn words_without_times_share_what_is_free_between_their_neighbours() {
        let word = |text: &str, time: Option<[u64; 2]>| HeardWord { text: text.into(), start_ms: time.map(|t| t[0]), end_ms: time.map(|t| t[1]), conf: None };
        let times = |words: Vec<HeardWord>| -> Vec<[u64; 2]> {
            in_line(words, 1_000, 2_000).iter().map(|word| [word.start_ms.expect("a start"), word.end_ms.expect("an end")]).collect()
        };
        assert_eq!(times(vec![word("a", None), word("abc", None), word("a", None)]), [[1_000, 1_250], [1_250, 1_750], [1_750, 2_000]]);
        assert_eq!(times(vec![word("a", Some([900, 1_200])), word("a", None), word("a", None), word("a", Some([1_600, 2_400]))]), [[1_000, 1_200], [1_200, 1_400], [1_400, 1_600], [1_600, 2_000]]);
        // Times that go back, and a word with no room.
        assert_eq!(times(vec![word("a", Some([1_500, 1_700])), word("a", None), word("a", Some([1_200, 1_100]))]), [[1_500, 1_700], [1_500, 1_500], [1_500, 1_500]]);
    }

    #[test]
    fn a_price_is_never_clear_by_one_ear_however_sure_that_ear_was() {
        for (price, conf) in [("4,000", Some(0.99)), ("4,000", Some(0.4)), ("4,000", None), ("7,000", Some(0.99))] {
            let mut call = Call::new();
            call.put(1_000, "relay", json!("away"));
            let words: Vec<Value> = ["It", "is", price, "riyals."].iter().map(|text| json!({"text": text, "conf": conf})).collect();
            let text = format!("It is {price} riyals.");
            call.put(3_000, "end", json!({"side": "them", "ear_line": 1, "start_ms": 2_000, "end_ms": 2_900, "text": text, "lang": "en", "words": words}));
            let facts = &call.newest("line.settled")["line"]["facts"];
            assert_eq!((&facts[0]["kind"], &facts[0]["state"]), (&json!("amount"), &json!("not_checked")), "{price} {conf:?}");
        }
    }
}
