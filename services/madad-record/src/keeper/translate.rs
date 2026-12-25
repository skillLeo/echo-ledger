//! The translation of a line. Only the text comes from outside. Here every fact is compared with it before it is settled,
//! it is asked for once more when something is missing, and what still does not fit is marked (contract, section 4.2).

use madad_core::names::NameList;

use super::doubts::{Asked, Change};
use super::line::{is_said, put_words, standing, with_reading};
use super::places::{at, ends_word, fits, overlap, put, tidy, units};
use super::{About, Entry, Keeper, Phase, limit};
use crate::facts;
use crate::input::{OwnTranslation, Relay, Translated};
use crate::output::{Job, Translate};
use crate::record::{Fact, Line, Place, Side, State, Translation, TranslationDoubt, TranslationState};

/// No translation is longer than this, so a message stays far below 64 KiB.
const MOST_UNITS: usize = 4000;
/// A model that has not answered after this time will not do it any more.
const ANSWER_MS: u64 = 6000;

/// Asks about a model's answer: the line, ear 1's own translation of it, the answer, from and to which language, the names.
pub type Trusts = fn(&str, Option<&str>, &str, &str, &str, &NameList) -> bool;

#[derive(Clone, Copy, PartialEq, Eq)]
pub enum Translator {
    /// The engine that hears.
    Ear1,
    Model,
}

/// What is known about a settled translation.
#[derive(Clone, Copy, Default, PartialEq, Eq)]
pub enum Trust {
    /// It is whole, and it says every fact.
    #[default]
    Right,
    /// The time was over, or a fact does not fit: a finished translation that comes later is better.
    Replaceable,
    /// A model wrote something nobody can believe, so all of ear 1's own translation carries the mark.
    Doubted,
}

/// What is still open about the translation of one line.
#[derive(Default)]
pub struct Translating {
    /// Ear 1's own live translation, to compare a model's text with.
    live: Option<String>,
    /// A finished translation that waits for `line.settled`.
    ready: Option<(String, Translator)>,
    /// The words a model was asked to translate, and how long its answer is waited for.
    asked: Option<(String, u64)>,
    /// The words that a first try left out or changed: the next request names them, and it is the last one.
    keep: Vec<String>,
    is_last: bool,
    first: Option<First>,
    /// When it has to be settled with what is there.
    until: Option<u64>,
    pub pending: Option<Pending>,
}

/// The first try, with the number of its mistakes. When nobody can say that it is right, it is shown only if there is no
/// second one and it can be believed.
#[derive(Clone)]
struct First {
    text: String,
    mistakes: usize,
    is_certain: bool,
}

/// Facts that are clear and wait for the translation of their new words, so that a reader never sees the one without the
/// other.
pub struct Pending {
    pub changes: Vec<Change>,
    /// The words of the line with all of them.
    pub made_from: String,
    pub until: u64,
}

impl Translating {
    pub fn due(&self, line: &Line) -> Option<u64> {
        let is_moving = line.translation.as_ref().is_some_and(|translation| translation.state == TranslationState::Moving);
        let pending = self.pending.as_ref().map(|pending| pending.until);
        let asked = self.asked.as_ref().map(|(_, until)| *until);
        [pending, asked, self.until.filter(|_| is_moving)].into_iter().flatten().min()
    }

    fn was_asked_for(&self, text: &str) -> bool {
        self.asked.as_ref().is_some_and(|(asked, _)| asked == text)
    }

    /// Another text has to be translated: what was tried for the old one says nothing about it.
    fn start_again(&mut self) {
        (self.first, self.keep, self.is_last) = (None, Vec::new(), false);
    }

    /// One more fact that waits for the translation of these words.
    pub fn wait_for(&mut self, change: Change, made_from: String, until: u64) {
        let pending = self.pending.get_or_insert_with(|| Pending { changes: Vec::new(), made_from: String::new(), until });
        pending.changes.push(change);
        pending.made_from = made_from;
        pending.until = pending.until.min(until);
    }
}

/// A translation against the facts of its line.
struct Fit {
    places: Vec<Option<Place>>,
    doubts: Vec<TranslationDoubt>,
    keep: Vec<String>,
}

/// `ur-Latn` and `ur`, `en-GB` and `en` are one language to somebody who reads it.
fn is_same_language(a: &str, b: &str) -> bool {
    let first = |lang: &str| lang.split('-').next().unwrap_or_default().to_ascii_lowercase();
    first(a) == first(b)
}

impl Entry {
    /// The line as it would be without its open questions: this is what a translation is made from. A fact that is not clear
    /// has the value of the words that stand there, not a better one that is not sure yet.
    pub(super) fn plain_line(line: &Line, asked: &[Asked]) -> Line {
        let mut line = line.clone();
        for question in asked {
            // The words stood there before, so they always fit again.
            let _ = put_words(&mut line, &question.id, &question.words);
        }
        for k in 0..line.facts.len() {
            let fact = &line.facts[k];
            if fact.state != State::Clear {
                let state = if fact.state == State::Ask { State::Checking } else { fact.state };
                let as_written = standing(&line, fact).and_then(|k| with_reading(fact, k)).unwrap_or_else(|| fact.clone());
                line.facts[k] = Fact { state, question: None, ..as_written };
            }
        }
        line
    }

    fn plain_translation(&self) -> &str {
        match (&self.plain, &self.line.translation) {
            (Some(plain), _) => plain,
            (None, Some(translation)) => &translation.text,
            (None, None) => "",
        }
    }
}

impl Keeper {
    /// The language a line of this side is translated into. `None`: both sides speak the same one, so it has one row.
    pub(super) fn needs_translation(&self, side: Side, lang: Option<&str>) -> Option<String> {
        let target = match side {
            Side::Me => &self.state.sides.them.lang,
            Side::Them | Side::Both | Side::Unknown => &self.state.sides.me.lang,
        };
        let differs = !is_same_language(self.side_lang(side), target) || lang.is_some_and(|lang| !is_same_language(lang, target));
        differs.then(|| target.clone())
    }

    /// The translation of a line that is nothing but "yes", "thank you" or a greeting: nobody has to be asked for it.
    fn ready(&self, line: &Line, to: &str) -> Option<&'static str> {
        madad_translate::ready(&line.shown.text, &self.lang_of(line), to)
    }

    fn compare(&self, line: &Line, text: &str, to: &str) -> Fit {
        let from = self.lang_of(line);
        let mut found = facts::translated(&line.shown.text, &line.facts, &from, text, to, &self.names);
        if self.ready(line, to) == Some(text) {
            // It is the translation of the whole line, also of a "yes" that is no fact here ("jee haan").
            (found.doubt, found.keep) = (Vec::new(), Vec::new());
        }
        let places = (0..line.facts.len()).map(|k| found.places.get(k).copied().flatten().filter(|place| fits(text, *place))).collect();
        let whole = [0, units(text)];
        let doubts = found.doubt.into_iter().map(|(k, place)| TranslationDoubt {
            at: if fits(text, place) { place } else { whole },
            fact_id: k.and_then(|k| line.facts.get(k)).map(|fact| fact.id.clone()),
        });
        Fit { places, doubts: doubts.collect(), keep: found.keep }
    }

    /// Writes the translation into the record of a line: where each fact stands in it, both readings of an open question,
    /// and, when it is settled, a mark at everything that does not fit. `is_whole`: it is a finished one, so of a moving one
    /// everything up to the first mistake may be called stable. Returns the text without the questions when there are any.
    fn write_translation(line: &mut Line, asked: &[Asked], text: &str, fit: Fit, state: TranslationState, is_whole: bool) -> Option<String> {
        let before = line.translation.as_ref()?;
        let lang = before.lang.clone();
        let most = if is_whole || before.state == TranslationState::Settled { usize::MAX } else { before.stable.unwrap_or(0) };
        let Fit { mut places, mut doubts, .. } = fit;
        let mut now = text.to_string();
        for (k, fact) in line.facts.iter().enumerate().filter(|(_, fact)| fact.state == State::Ask) {
            let both = facts::either(&fact.kind, &fact.readings, &lang).zip(places[k]).and_then(|(words, place)| put(&now, place, &words));
            if let Some((with_both, place, edit)) = both {
                doubts.retain(|doubt| doubt.fact_id.as_deref() != Some(fact.id.as_str()));
                for doubt in &mut doubts {
                    doubt.at = edit.moved(doubt.at).unwrap_or(place);
                }
                for (other, at) in places.iter_mut().enumerate() {
                    *at = if other == k { Some(place) } else { at.and_then(|at| edit.moved(at)) };
                }
                now = with_both;
            } else if !doubts.iter().any(|doubt| doubt.fact_id.as_deref() == Some(fact.id.as_str())) {
                doubts.push(TranslationDoubt { at: places[k].unwrap_or([0, units(&now)]), fact_id: Some(fact.id.clone()) });
            }
        }
        doubts.retain(|doubt| fits(&now, doubt.at));
        let is_settled = state == TranslationState::Settled;
        // What is not right yet, and all that comes after it, is painted as still being made.
        let first_doubt = doubts.iter().map(|doubt| doubt.at[0]).min();
        let stable = first_doubt.map_or(units(&now), |from| at(&now, [0, from]).map_or(0, |before| units(before.trim_end()))).min(most);
        for (fact, place) in line.facts.iter_mut().zip(places) {
            fact.in_translation = place;
            fact.missing.retain(|text| text != "translation");
            let is_marked = doubts.iter().any(|doubt| doubt.fact_id.as_deref() == Some(fact.id.as_str()) || place.is_some_and(|place| overlap(doubt.at, place)));
            if is_settled && place.is_none() && !is_marked && is_said(fact) && !now.is_empty() {
                fact.missing.push("translation".to_string());
            }
        }
        line.translation = Some(Translation {
            lang,
            state,
            stable: (!is_settled && stable > 0 && ends_word(&now, stable)).then_some(stable),
            doubt: if is_settled { doubts } else { Vec::new() },
            text: now,
        });
        (!asked.is_empty()).then(|| text.to_string())
    }

    /// The translation at `line.final`: ear 1's live one, or its finished one when that is there already.
    pub(super) fn translate_final(&self, line: &mut Line, live: &str, whole: Option<&str>) -> Translating {
        let Some(before) = line.translation.clone() else { return Translating::default() };
        let whole = whole.map(tidy).filter(|text| !text.is_empty() && units(text) <= MOST_UNITS);
        let settled = |text: String| Translation { lang: before.lang.clone(), text, state: TranslationState::Settled, stable: None, doubt: Vec::new() };
        if live.is_empty() && whole.is_none() && is_same_language(&self.lang_of(line), &before.lang) {
            line.translation = Some(settled(String::new()));
            return Translating::default();
        }
        let ended_at = self.passed(line.end_ms.unwrap_or(self.at_ms));
        let mut translating = Translating { live: (!live.is_empty()).then(|| live.to_string()), until: Some(ended_at + limit::TRANSLATED), ..Translating::default() };
        // The readers were told that this much of it does not change any more.
        let stable = at(&before.text, [0, before.stable.unwrap_or(0)]).unwrap_or_default();
        let ready = self.ready(line, &before.lang).map(|text| {
            // Ear 1 may have written the same "yes" in another word. What was read of it stays then.
            let is_right = || {
                let is_certain = facts::certain(&line.shown.text, None, live, &self.lang_of(line), &before.lang, &self.names);
                is_certain && self.compare(line, live, &before.lang).doubts.is_empty()
            };
            if !text.starts_with(stable) && is_right() { live } else { text }.to_string()
        });
        let text = match ready.or(whole) {
            Some(text) if text.starts_with(stable) => {
                let fit = self.compare(line, &text, &before.lang);
                let is_right = fit.doubts.is_empty();
                if !is_right {
                    translating.miss(&text, &fit);
                }
                let state = if is_right { TranslationState::Settled } else { TranslationState::Moving };
                Self::write_translation(line, &[], &text, fit, state, true);
                return translating;
            }
            Some(text) => {
                translating.ready = Some((text, Translator::Ear1));
                live
            }
            None => live,
        };
        let fit = self.compare(line, text, &before.lang);
        Self::write_translation(line, &[], text, fit, TranslationState::Moving, false);
        translating
    }

    /// After `line.final`: a model is asked when ear 1 has no translation, or one with a mistake in it.
    pub(super) fn ask_for_translation(&mut self, i: usize) {
        let entry = &self.lines[i];
        let (Some(work), Some(translation)) = (&entry.work, &entry.line.translation) else { return };
        let is_there = translation.state == TranslationState::Settled || work.translating.ready.is_some();
        let is_wrong = work.translating.first.is_some();
        if !is_there && (is_wrong || translation.text.is_empty()) {
            let text = entry.line.shown.text.clone();
            self.ask_model(i, text);
        }
    }

    /// Asks a model for a translation of these words. `false`: nobody is there to ask, or it was the last try already.
    fn ask_model(&mut self, i: usize, text: String) -> bool {
        let entry = &self.lines[i];
        let from = entry.line.lang.clone();
        let line_id = entry.line.id.clone();
        let (Some(to), true) = (entry.line.translation.as_ref().map(|translation| translation.lang.clone()), self.relay == Relay::On) else { return false };
        let until = self.now.steady_ms + ANSWER_MS;
        let Some(translating) = self.lines[i].work.as_mut().map(|work| &mut work.translating) else { return false };
        if translating.was_asked_for(&text) || translating.is_last {
            return translating.was_asked_for(&text);
        }
        let keep = std::mem::take(&mut translating.keep);
        translating.is_last = !keep.is_empty() || translating.first.is_some();
        translating.asked = Some((text.clone(), until));
        self.hand_out(Job::Translate(Translate { line_id, text, from, to, keep }));
        true
    }

    /// The relay is back: what it was asked for may be lost.
    pub(super) fn ask_model_again(&mut self, i: usize) {
        let entry = &self.lines[i];
        let (Some(work), Some(translation)) = (&entry.work, &entry.line.translation) else { return };
        let Some((text, _)) = work.translating.asked.clone() else { return };
        let job = Translate { line_id: entry.line.id.clone(), text, from: entry.line.lang.clone(), to: translation.lang.clone(), keep: Vec::new() };
        self.hand_out(Job::Translate(job));
    }

    /// The translation inside `line.settled`. `changed`: ear 2's words were taken, so the old one is about other words.
    pub(super) fn translate_settled(&mut self, i: usize, line: &mut Line, changed: bool) {
        let Some(before) = line.translation.clone() else { return };
        let Some(work) = &mut self.lines[i].work else { return };
        let ready = work.translating.ready.take();
        if changed {
            work.translating.start_again();
            work.translating.until = Some(work.ended_at + limit::TRANSLATED_AGAIN);
            if before.text.is_empty() && before.state == TranslationState::Settled {
                return;
            }
            if let Some(text) = self.ready(line, &before.lang)
                && self.offer(i, line, &[], text, Translator::Ear1)
            {
                return;
            }
            let fit = self.compare(line, &before.text, &before.lang);
            Self::write_translation(line, &[], &before.text, fit, TranslationState::Moving, false);
            return;
        }
        if let Some((text, by)) = ready {
            self.offer(i, line, &[], &text, by);
        } else if before.state == TranslationState::Settled && !before.text.is_empty() {
            // The facts may be others now.
            self.offer(i, line, &[], &before.text, Translator::Ear1);
        } else {
            let fit = self.compare(line, &before.text, &before.lang);
            Self::write_translation(line, &[], &before.text, fit, before.state, false);
        }
    }

    /// After `line.settled`: a line with other words needs another translation.
    pub(super) fn ask_after_settled(&mut self, i: usize, changed: bool) {
        let entry = &self.lines[i];
        let Some(translation) = &entry.line.translation else { return };
        let is_moving = translation.state == TranslationState::Moving;
        let is_wrong = entry.work.as_ref().is_some_and(|work| work.translating.first.is_some());
        if is_moving && (changed || is_wrong) {
            let text = entry.line.shown.text.clone();
            self.ask_model(i, text);
        }
    }

    /// Takes a finished translation into the record: settled when everything fits, and otherwise only when there is nothing
    /// more to wait for. `false`: it has a mistake, and it is worth another try.
    fn offer(&mut self, i: usize, line: &mut Line, asked: &[Asked], text: &str, by: Translator) -> bool {
        let Some(before) = line.translation.clone() else { return true };
        let plain = Entry::plain_line(line, asked);
        let from = self.lang_of(line);
        let Some(translating) = self.lines[i].work.as_mut().map(|work| &mut work.translating) else { return true };
        let live = translating.live.clone();
        let is_last = translating.is_last;
        let is_worth_another = self.relay == Relay::On && !is_last;
        // The first answer has to be sure, or a second engine is asked. The last one only has to be possible.
        let trusts = |k: usize| self.trusts[k](&plain.shown.text, live.as_deref(), text, &from, &before.lang, &self.names);
        let is_certain = by == Translator::Ear1 || (!is_last && trusts(0));
        let is_believed = is_certain || (!is_worth_another && trusts(1));
        let fit = self.compare(&plain, text, &before.lang);
        let Some(translating) = self.lines[i].work.as_mut().map(|work| &mut work.translating) else { return true };
        let mut trust = if is_believed { Trust::Replaceable } else { Trust::Doubted };
        let (text, fit) = if is_believed && fit.doubts.is_empty() {
            trust = Trust::Right;
            (text.to_string(), fit)
        } else if is_worth_another {
            if is_believed {
                translating.miss(text, &fit);
            } else {
                translating.first.get_or_insert(First { text: text.to_string(), mistakes: usize::MAX, is_certain: false });
            }
            return false;
        } else if !is_believed {
            self.doubted(&plain, live, &before)
        } else {
            match translating.first.take() {
                Some(first) if first.mistakes < fit.doubts.len() => {
                    let fit = self.compare(&plain, &first.text, &before.lang);
                    (first.text, fit)
                }
                _ => (text.to_string(), fit),
            }
        };
        let entry = &mut self.lines[i];
        entry.plain = Self::write_translation(line, asked, &text, fit, TranslationState::Settled, true);
        entry.trust = trust;
        true
    }

    /// Nobody knows whether the model says the truth, so ear 1's own translation stays, marked as a whole.
    fn doubted(&self, plain: &Line, live: Option<String>, before: &Translation) -> (String, Fit) {
        let text = live.unwrap_or_else(|| before.text.clone());
        let mut fit = self.compare(plain, &text, &before.lang);
        fit.doubts.push(TranslationDoubt { at: [0, units(&text)], fact_id: None });
        (text, fit)
    }

    /// Ear 1's own translation came after the end of its line. When the line was cut here, it is about all the parts together, so
    /// it fits none of them.
    pub(super) fn own_translation(&mut self, own: &OwnTranslation) {
        let heard = match self.parts(own.side, own.ear_line)[..] {
            [i] => self.lines[i].line.heard.as_ref().map(|heard| (i, heard.text.clone())),
            _ => None,
        };
        match heard {
            Some((i, heard)) => self.finished_translation(i, &own.text, &heard, Translator::Ear1),
            None => self.counts.late += 1,
        }
    }

    /// The answer of a model came.
    pub(super) fn translation(&mut self, translated: &Translated) {
        match self.by_id.get(&translated.line_id) {
            Some(&i) => self.finished_translation(i, &translated.text, &translated.made_from, Translator::Model),
            None => self.counts.late += 1,
        }
    }

    /// Nobody translates this line: what waits for it ends now, and not at its limit.
    pub(super) fn not_translated(&mut self, line_id: &str) {
        let now = self.now.steady_ms;
        let work = self.by_id.get(line_id).copied().and_then(|i| self.lines[i].work.as_mut());
        let Some(translating) = work.map(|work| &mut work.translating).filter(|translating| translating.asked.is_some()) else {
            self.counts.late += 1;
            return;
        };
        translating.asked = None;
        translating.until = translating.until.map(|until| until.min(now));
        if let Some(pending) = &mut translating.pending {
            pending.until = now;
        }
    }

    fn finished_translation(&mut self, i: usize, text: &str, made_from: &str, by: Translator) {
        let text = tidy(text);
        let entry = &self.lines[i];
        if matches!(entry.phase, Phase::Speaking | Phase::Gone) || entry.line.translation.is_none() {
            self.counts.late += 1;
            return;
        }
        if text.is_empty() || units(&text) > MOST_UNITS {
            self.counts.unreadable += 1;
            return;
        }
        let made_from = tidy(made_from);
        // A settled translation that is right stays: nobody wants words to change that he has read.
        let is_done = entry.trust == Trust::Right && entry.line.translation.as_ref().is_some_and(|now| now.state == TranslationState::Settled && !now.text.is_empty());
        let pending = entry.work.as_ref().and_then(|work| work.translating.pending.as_ref());
        if pending.is_some_and(|pending| pending.made_from == made_from) {
            self.release(i, Some((text, by)));
            return;
        }
        if is_done && pending.is_none() {
            return;
        }
        let plain = Entry::plain_line(&entry.line, &entry.asked);
        let heard = entry.line.heard.as_ref().map_or("", |heard| heard.text.as_str());
        let are_ear1s = plain.shown.from == crate::record::Ear::Ear1 && !plain.shown.corrected;
        if made_from != plain.shown.text && !(are_ear1s && made_from == heard) {
            self.counts.old_text += 1;
            return;
        }
        let ended_at = self.passed(entry.line.end_ms.unwrap_or(self.at_ms));
        let work = self.lines[i].work_from(ended_at);
        if work.translating.was_asked_for(&made_from) {
            work.translating.asked = None;
        }
        if self.lines[i].phase == Phase::Final {
            self.lines[i].work_from(ended_at).translating.ready = Some((text, by));
            return;
        }
        self.take_translation(i, &text, by, plain.shown.text);
    }

    fn take_translation(&mut self, i: usize, text: &str, by: Translator, made_from: String) {
        let mut line = self.lines[i].line.clone();
        let asked = self.lines[i].asked.clone();
        if !self.offer(i, &mut line, &asked, text, by) {
            self.ask_model(i, made_from);
            return;
        }
        self.track(i);
        if line != self.lines[i].line {
            self.send_line(i, "line.translation", line, About::default());
        }
    }

    /// The time for the translation is over.
    pub(super) fn end_translation(&mut self, i: usize) {
        let now = self.now.steady_ms;
        let entry = &self.lines[i];
        let Some(work) = entry.work.as_deref() else { return };
        if work.translating.pending.as_ref().is_some_and(|pending| pending.until <= now) {
            self.release(i, None);
            return;
        }
        let is_over = work.translating.until.is_some_and(|until| until <= now);
        if let Some(work) = &mut self.lines[i].work {
            work.translating.asked.take_if(|(_, until)| *until <= now);
        }
        if is_over {
            self.settle_translation(i, false);
        }
    }

    /// Settles a translation that is still moving, with what is there. `for_good`: the call is over.
    pub(super) fn settle_translation(&mut self, i: usize, for_good: bool) {
        let entry = &self.lines[i];
        let Some(translation) = entry.line.translation.as_ref().filter(|translation| translation.state == TranslationState::Moving) else { return };
        let Some(work) = entry.work.as_deref().filter(|_| entry.phase == Phase::Settled) else { return };
        let before = translation.clone();
        let (first, live) = (work.translating.first.clone(), work.translating.live.clone());
        let plain = Entry::plain_line(&entry.line, &entry.asked);
        // No second engine answered, so the first answer has to do, if anybody can believe it.
        let is_believed = |first: &First| {
            first.is_certain || self.trusts[1](&plain.shown.text, live.as_deref(), &first.text, &self.lang_of(&plain), &before.lang, &self.names)
        };
        let is_doubted = first.as_ref().is_some_and(|first| !is_believed(first));
        let (text, fit) = if is_doubted {
            self.doubted(&plain, live, &before)
        } else {
            let text = first.map_or_else(|| entry.plain_translation().to_string(), |first| first.text);
            let fit = self.compare(&plain, &text, &before.lang);
            (text, fit)
        };
        let latest = work.ended_at + limit::HELD;
        if text.is_empty() && !for_good && latest > self.now.steady_ms {
            // There is nothing to show yet. A late translation is better than none, so this one may still come.
            if let Some(work) = &mut self.lines[i].work {
                work.translating.until = Some(latest);
            }
            return;
        }
        let mut line = entry.line.clone();
        let asked = entry.asked.clone();
        let entry = &mut self.lines[i];
        entry.plain = Self::write_translation(&mut line, &asked, &text, fit, TranslationState::Settled, false);
        entry.trust = if is_doubted { Trust::Doubted } else { Trust::Replaceable };
        self.send_line(i, "line.translation", line, About::default());
    }

    /// The translation of a line in which only the state of its facts changes: the same words, with other marks.
    pub(super) fn translate_same(&mut self, i: usize, line: &mut Line, asked: &[Asked]) {
        let Some(before) = line.translation.clone() else { return };
        let entry = &self.lines[i];
        let (text, trust) = (entry.plain_translation().to_string(), entry.trust);
        if text.is_empty() {
            return;
        }
        let mut fit = self.compare(&Entry::plain_line(line, asked), &text, &before.lang);
        if trust == Trust::Doubted {
            fit.doubts.push(TranslationDoubt { at: [0, units(&text)], fact_id: None });
        }
        self.lines[i].plain = Self::write_translation(line, asked, &text, fit, before.state, false);
    }

    /// The translation of a line in which one fact has other words now. `text`: a new one, when it is there.
    pub(super) fn translate_changed(&mut self, i: usize, line: &mut Line, asked: &[Asked], text: Option<(String, Translator)>) {
        let Some(before) = line.translation.clone() else { return };
        if before.text.is_empty() && before.state == TranslationState::Settled {
            return;
        }
        let now = self.now.steady_ms;
        let ended_at = self.passed(line.end_ms.unwrap_or(self.at_ms));
        let old = self.lines[i].plain_translation().to_string();
        let can_ask = self.relay == Relay::On;
        let ready = || self.ready(&Entry::plain_line(line, asked), &before.lang).map(|text| (text.to_string(), Translator::Ear1));
        let text = text.or_else(ready);
        let translating = &mut self.lines[i].work_from(ended_at).translating;
        if text.is_none() {
            translating.start_again();
        }
        translating.until = Some(now + limit::TRANSLATED_AGAIN);
        if let Some((text, by)) = text
            && self.offer(i, line, asked, &text, by)
        {
            return;
        }
        let fit = self.compare(&Entry::plain_line(line, asked), &old, &before.lang);
        let is_right = fit.doubts.is_empty() && before.state == TranslationState::Settled;
        let state = if is_right || !can_ask { TranslationState::Settled } else { TranslationState::Moving };
        let entry = &mut self.lines[i];
        entry.plain = Self::write_translation(line, asked, &old, fit, state, false);
        entry.trust = if is_right { entry.trust } else { Trust::Replaceable };
    }

    /// Asks for the translation of the words that a line will have.
    pub(super) fn ask_for_words(&mut self, i: usize, words: String) {
        if let Some(work) = &mut self.lines[i].work {
            work.translating.start_again();
        }
        self.ask_model(i, words);
    }

    /// Asks for the translation of the line as it is now.
    pub(super) fn ask_after_change(&mut self, i: usize) {
        let entry = &self.lines[i];
        if entry.line.translation.as_ref().is_some_and(|translation| translation.state == TranslationState::Moving) {
            let text = Entry::plain_line(&entry.line, &entry.asked).shown.text;
            self.ask_model(i, text);
        }
    }

    /// The translation of a line when these changes are in it, if it is certain without anybody: only a number changes in it, or
    /// nothing is left of it but a "yes".
    pub(super) fn swap(&self, i: usize, line: &Line, asked: &[Asked], fact_id: &str) -> Option<String> {
        let entry = &self.lines[i];
        let translation = entry.line.translation.as_ref()?;
        let plain = Entry::plain_line(line, asked);
        if let Some(text) = self.ready(&plain, &translation.lang) {
            return Some(text.to_string());
        }
        let old_line = Entry::plain_line(&entry.line, &entry.asked);
        let old = entry.plain_translation();
        let k = old_line.facts.iter().position(|fact| fact.id == fact_id)?;
        let place = self.compare(&old_line, old, &translation.lang).places.get(k).copied().flatten()?;
        let before = old_line.facts.get(k)?;
        let now = plain.facts.iter().find(|fact| fact.id == fact_id)?;
        let text = tidy(&facts::swapped(old, place, before, now, &translation.lang)?);
        self.compare(&plain, &text, &translation.lang).doubts.is_empty().then_some(text)
    }

    /// Whether a new translation can be asked for when words change.
    pub(super) fn is_translated(&self, i: usize) -> bool {
        self.relay == Relay::On && self.lines[i].line.translation.as_ref().is_some_and(|translation| !translation.text.is_empty())
    }
}

impl Translating {
    /// Remembers a try that does not fit everywhere.
    fn miss(&mut self, text: &str, fit: &Fit) {
        self.keep.clone_from(&fit.keep);
        if self.first.as_ref().is_none_or(|first| fit.doubts.len() < first.mistakes) {
            self.first = Some(First { text: text.to_string(), mistakes: fit.doubts.len(), is_certain: true });
        }
    }
}

#[cfg(test)]
mod tests {
    use madad_core::names::NameList;
    use serde_json::json;

    use crate::keeper::testing::Call;
    use crate::output::Job;

    const TEXT: &str = "Good morning, let us begin.";
    const LIVE: &str = "صباح الخير";
    const FIRST: &str = "صباح الخير، لنبدأ.";
    const SECOND: &str = "صباح النور، هيا نبدأ.";

    fn yes(_: &str, _: Option<&str>, _: &str, _: &str, _: &str, _: &NameList) -> bool {
        true
    }

    fn no(_: &str, _: Option<&str>, _: &str, _: &str, _: &str, _: &NameList) -> bool {
        false
    }

    /// A settled line with ear 1's own live translation, and the first answer of a model. `is_away`: before it comes, the
    /// relay goes.
    fn first_answer(certain: bool, believable: bool, is_away: bool) -> Call {
        let mut call = Call::new();
        let of = |answer: bool| if answer { yes } else { no };
        call.keeper.trust_with(of(certain), of(believable));
        let live = json!({"fixed": LIVE.split(' ').collect::<Vec<_>>()});
        call.put(1_500, "words", json!({"side": "them", "ear_line": 1_000, "start_ms": 1_000, "fixed": ["Good"], "lang": "en", "translation": live}));
        call.line(1_000, TEXT, json!([]));
        assert_eq!(call.newest("line.settled")["line"]["translation"]["state"], "moving");
        if is_away {
            call.put(2_950, "relay", json!("away"));
        }
        answer(&mut call, 3_000, FIRST);
        call
    }

    fn answer(call: &mut Call, at: u64, text: &str) {
        call.put(at, "translation", json!({"line_id": "them-1", "made_from": TEXT, "text": text}));
    }

    /// The settled translation: its text, and whether all of it is marked.
    fn shown(call: &Call) -> (String, bool) {
        let translation = &call.newest("line.translation")["line"]["translation"];
        assert_eq!(translation["state"], "settled");
        let text = translation["text"].as_str().expect("a text").to_string();
        let whole = json!([{"at": [0, text.encode_utf16().count()]}]);
        (text, translation.get("doubt") == Some(&whole))
    }

    fn asked(call: &Call) -> usize {
        call.jobs.iter().filter(|job| matches!(job, Job::Translate(_))).count()
    }

    #[test]
    fn a_first_answer_that_is_certain_is_shown_at_once() {
        let call = first_answer(true, false, false);
        assert_eq!((shown(&call), asked(&call)), ((FIRST.to_string(), false), 0));
    }

    #[test]
    fn otherwise_a_second_engine_is_asked_and_its_answer_only_has_to_be_possible() {
        for (believable, wanted) in [(true, (SECOND, false)), (false, (LIVE, true))] {
            let mut call = first_answer(false, believable, false);
            assert_eq!(asked(&call), 1);
            assert!(!call.kinds(0).contains(&"line.translation"), "nothing is shown yet");
            answer(&mut call, 3_100, SECOND);
            assert_eq!(shown(&call), (wanted.0.to_string(), wanted.1));
        }
    }

    #[test]
    fn without_a_second_engine_the_first_answer_only_has_to_be_possible() {
        for (believable, wanted) in [(true, (FIRST, false)), (false, (LIVE, true))] {
            // Nobody is there to ask.
            let call = first_answer(false, believable, true);
            assert_eq!((shown(&call), asked(&call)), ((wanted.0.to_string(), wanted.1), 0));
            // Or the second one says nothing until the time is over, or the call.
            let mut call = first_answer(false, believable, false);
            call.until(4_100);
            assert_eq!(shown(&call), (wanted.0.to_string(), wanted.1));
            let mut call = first_answer(false, believable, false);
            call.put(3_050, "call", json!({"state": "ended"}));
            assert_eq!(shown(&call), (wanted.0.to_string(), wanted.1));
        }
    }

    fn own(call: &mut Call, at: u64) {
        call.put(at, "own_translation", json!({"side": "them", "ear_line": 1_000, "text": SECOND}));
    }

    #[test]
    fn what_the_engine_that_hears_wrote_is_not_asked_about() {
        let mut call = first_answer(false, false, false);
        own(&mut call, 3_100);
        assert_eq!(shown(&call), (SECOND.to_string(), false));
    }

    #[test]
    fn its_translation_goes_when_ear_2_heard_other_words() {
        let mut call = Call::new();
        call.put(2_100, "end", json!({"side": "them", "ear_line": 1_000, "start_ms": 1_000, "end_ms": 2_000, "text": "Good morning, let us bargain.", "lang": "en"}));
        let shown = json!({"text": TEXT, "from": "ear2"});
        let ear2 = json!({"ms": 900, "agrees": false});
        call.put(2_900, "settled", json!({"line_id": "them-1", "made_from": "Good morning, let us bargain.", "shown": shown, "ears": 1, "ear2": ear2, "facts": []}));
        own(&mut call, 3_000);
        assert_eq!((call.keeper.counts().old_text, call.kinds(0).contains(&"line.translation")), (1, false));
    }
}
