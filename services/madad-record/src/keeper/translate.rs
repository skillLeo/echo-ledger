//! The translation of a line. Only the text comes from outside. Here every fact and every "not" is compared with it before it is
//! settled, whoever wrote it. It is asked for once more when something is missing, and what still does not fit is marked
//! (contract, section 4.2).

use std::collections::VecDeque;
use std::sync::Arc;

use madad_core::names::NameList;

use super::doubts::{Asked, Change};
use super::line::{is_said, put_words, standing, with_reading};
use super::places::{at, bare, ends_word, fits, overlap, put, tidy, units, word_places};
use super::{About, Entry, Keeper, Phase, limit};
use crate::facts::{self, InTranslation, OpenPlaces};
use crate::input::{OwnTranslation, Relay, Translated};
use crate::output::{Job, Translate};
use crate::record::{Fact, Line, Place, Side, State, Translation, TranslationDoubt, TranslationState};

/// No translation is longer than this, so a message stays far below 64 KiB.
const MOST_UNITS: usize = 4000;
/// A model that has not answered after this time will not do it any more.
const ANSWER_MS: u64 = 6000;

/// Asks about a translation: the line, what ear 1 wrote when this one is a model's, the translation, from and to which language,
/// the names.
pub type Trusts = fn(&str, Option<&str>, &str, &str, &str, &NameList) -> bool;

#[derive(Clone, Copy, PartialEq, Eq)]
pub enum Translator {
    /// The engine that hears.
    Ear1,
    /// The one that was asked first.
    Model,
    /// The one that was asked because an answer before it did not look right.
    Second,
}

/// What is known about a settled translation.
#[derive(Clone, Copy, Default, PartialEq, Eq)]
pub enum Trust {
    /// It is whole, and it says what the line says.
    #[default]
    Right,
    /// The time was over, or something does not fit: a finished translation that comes later is better.
    Replaceable,
    /// The same, but a second engine wrote it: only what is marked in it does not fit.
    Seconded,
    /// A model wrote something nobody can believe, so all of the translation that stays carries the mark.
    Doubted,
}

/// What is still open about the translation of one line.
#[derive(Default)]
pub struct Translating {
    /// Ear 1's own live translation, to compare a model's text with.
    live: Option<String>,
    /// The same when it is whole, and about the words the line has now.
    own: Option<String>,
    /// A finished translation that waits for `line.settled`.
    ready: Option<(String, Translator)>,
    /// What a model was asked for, and how long its answer is waited for.
    asked: Option<(Translate, u64)>,
    /// The words that a first try left out or changed: the next request names them, and it is the last one.
    keep: Vec<String>,
    is_last: bool,
    first: Option<First>,
    /// What the engine that was asked first has answered.
    answered: Option<String>,
    /// When it has to be settled with what is there.
    until: Option<u64>,
    pub pending: Option<Pending>,
    /// The facts that have other words since the translation was made, and nobody can see in it whether it still fits: an ordinary
    /// word, or a name that is not in the list.
    changed: Vec<String>,
}

/// The first try. It is shown when there is no better one.
#[derive(Clone)]
struct First {
    text: String,
    by: Translator,
    mistakes: usize,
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
        self.asked.as_ref().is_some_and(|(asked, _)| asked.text == text)
    }

    /// What ear 1 wrote, to hold the text of a model against.
    fn live_for(&self, by: Translator) -> Option<&str> {
        self.own.as_deref().or(self.live.as_deref()).filter(|_| by != Translator::Ear1)
    }

    /// Another text has to be translated: what was tried for the old one says nothing about it.
    fn start_again(&mut self) {
        (self.first, self.answered, self.own, self.keep, self.is_last) = (None, None, None, Vec::new(), false);
    }

    /// Whose answer this is. The relay says it; one that does not yet gives the same words twice only when the same engine wrote
    /// them. `None`: the first one says it once more (after a break its job went out twice), and a second one is asked already.
    /// Nothing waits for that.
    fn whose(&self, said: &Translated) -> Option<Translator> {
        let (text, made_from) = (tidy(&said.text), tidy(&said.made_from));
        let asked = self.asked.as_ref().map(|(job, _)| job).filter(|job| job.text == made_from);
        let answered = self.answered.as_deref();
        let is_second = said.again.unwrap_or_else(|| match asked {
            Some(job) => job.again && answered != Some(text.as_str()),
            None => self.is_last && answered.is_some_and(|first| first != text.as_str()),
        });
        let is_too_late = asked.map_or(self.is_last && answered.is_some(), |job| job.again);
        match (is_second, is_too_late) {
            (true, _) => Some(Translator::Second),
            (false, false) => Some(Translator::Model),
            (false, true) => None,
        }
    }

    /// Remembers a try that does not fit everywhere.
    fn miss(&mut self, text: &str, by: Translator, fit: &Fit) {
        self.keep.clone_from(&fit.keep);
        let mistakes = fit.mistakes();
        if self.first.as_ref().is_none_or(|first| mistakes < first.mistakes) {
            self.first = Some(First { text: text.to_string(), by, mistakes });
        }
    }

    /// One more fact that waits for the translation of these words.
    pub fn wait_for(&mut self, change: Change, made_from: String, until: u64) {
        let pending = self.pending.get_or_insert_with(|| Pending { changes: Vec::new(), made_from: String::new(), until });
        pending.changes.push(change);
        pending.made_from = made_from;
        pending.until = pending.until.min(until);
    }
}

/// What services/madad-translate says about a translation: its "not", its yes, its agreement, its names.
#[derive(Clone, Copy, PartialEq, Eq)]
enum Words {
    Certain,
    /// Nothing in the words looks wrong, but nobody is sure: only what ear 1 wrote while they were spoken says something else, and
    /// that was never finished. Or the line is in a language that nobody can read here; each value of its translation has a mark.
    Unproven,
    /// Something looks different: one "not" of two may be lost. It can be right, but one engine alone is not enough for it.
    Possible,
    /// Something was lost or made up.
    Wrong,
}

/// A translation against its line.
struct Fit {
    places: Vec<Option<Place>>,
    /// Whether the words it was made from say the fact: a "not" that only one ear heard may be in none of them.
    is_said: Vec<bool>,
    doubts: Vec<TranslationDoubt>,
    keep: Vec<String>,
    words: Words,
    /// All of it carries the mark, whatever its words say.
    is_doubted: bool,
    /// Its words are only possible, and no second engine wrote it. When nobody else does, all of it carries the mark.
    is_alone: bool,
    /// Two things may have changed places: a second engine has to say the same about them.
    open: OpenPlaces,
    /// Whether only that is open.
    is_right_but_for_places: bool,
}

impl Fit {
    /// Nobody else has to be asked.
    fn is_right(&self) -> bool {
        self.words == Words::Certain && self.doubts.is_empty() && !self.is_doubted
    }

    /// Whether a mistake about this fact would be seen here.
    fn sees(&self, plain: &Line, fact_id: &str) -> bool {
        let Some((k, fact)) = plain.facts.iter().enumerate().find(|(_, fact)| fact.id == fact_id) else { return true };
        let is_nothing = !is_said(fact) && !matches!(fact.kind.as_str(), "word" | "name" | "code");
        let is_marked = || self.doubts.iter().any(|doubt| doubt.fact_id.as_deref() == Some(fact_id));
        fact.kind == "not" || is_nothing || self.places[k].is_some() || is_marked()
    }

    /// The better one of two tries has fewer.
    fn mistakes(&self) -> usize {
        if self.words == Words::Wrong { usize::MAX } else { self.doubts.len() }
    }
}

/// The last lines and translations that were held against each other, and what was found. While a line settles and its facts change their
/// state, the same words are compared again and again: that would be most of the work of the whole record.
#[derive(Default)]
pub struct Compared {
    seen: VecDeque<Seen>,
    /// The line that was finished last, as it was heard.
    last: Option<Arc<facts::Spoken>>,
}

struct Seen {
    beside: facts::Beside,
    /// It is the ready translation of the whole line.
    is_ready: bool,
    /// What was found for these facts.
    found: Vec<(Vec<Fact>, InTranslation)>,
    /// What its words are worth beside those of ear 1.
    words: Vec<(Option<String>, Words)>,
}

impl Compared {
    /// The last lines of two sides, each with a translation or two.
    const MOST: usize = 12;
    /// The facts of a line, before and after a change.
    const FACTS: usize = 4;

    /// This line was read just now, and its translations are held against it next.
    pub(super) fn was_read(&mut self, line: facts::Spoken) {
        self.last = Some(Arc::new(line));
    }

    fn of(&mut self, [line, from, text, to]: [&str; 4], names: &NameList, is_ready: impl FnOnce() -> bool) -> &mut Seen {
        let known = self.seen.iter().position(|seen| seen.beside.is(line, from, text, to));
        let seen = known.and_then(|k| self.seen.remove(k)).unwrap_or_else(|| Seen {
            beside: facts::Beside::new(line, from, text, to, names, self.last.iter().chain(self.seen.iter().map(|seen| seen.beside.line()))),
            is_ready: is_ready(),
            found: Vec::new(),
            words: Vec::new(),
        });
        self.seen.truncate(Self::MOST - 1);
        self.seen.push_front(seen);
        &mut self.seen[0]
    }
}

impl Seen {
    fn facts(&mut self, facts: &[Fact], names: &NameList) -> InTranslation {
        let is_same = |old: &[Fact]| old.len() == facts.len() && old.iter().zip(facts).all(|(a, b)| facts::is_same_to_translate(a, b));
        if let Some((_, found)) = self.found.iter().find(|(old, _)| is_same(old)) {
            debug_assert!(*found == self.beside.translated(facts, names), "the comparison looks at more than `is_same_to_translate` does");
            return found.clone();
        }
        let found = self.beside.translated(facts, names);
        self.found.truncate(Compared::FACTS - 1);
        self.found.insert(0, (facts.to_vec(), found.clone()));
        found
    }

    fn words(&mut self, live: Option<&str>, find: impl FnOnce() -> Words) -> Words {
        if let Some((_, words)) = self.words.iter().find(|(old, _)| old.as_deref() == live) {
            return *words;
        }
        let words = find();
        self.words.truncate(Compared::FACTS - 1);
        self.words.insert(0, (live.map(str::to_string), words));
        words
    }
}

/// About where a translation says a fact in its own way: the word that is as far into it as the fact is into the line. One that no
/// other fact has, when there is one.
fn near(line: &str, place: Place, text: &str, taken: &[Option<Place>]) -> Option<Place> {
    let (line, words) = (word_places(line), word_places(text));
    let before = line.iter().filter(|word| word[1] <= place[0]).count() * words.len() / line.len().max(1);
    let is_taken = |word: Place| taken.iter().flatten().any(|other| overlap(*other, word));
    let words = words.into_iter().enumerate().filter_map(|(n, word)| Some((n, bare(text, word)?)));
    words.min_by_key(|(n, word)| (is_taken(*word), n.abs_diff(before))).map(|(_, word)| word)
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

    /// The translation of a line that is nothing but "yes", "thank you" or a greeting: nobody has to be asked for it. It ends as
    /// the line does, like every other translation: "Okay." is "تمام." and "ٹھیک ہے۔".
    fn ready(&self, line: &Line, to: &str) -> Option<String> {
        let text = madad_translate::ready(&line.shown.text, &self.lang_of(line), to)?;
        let end = match line.shown.text.trim_end().chars().next_back() {
            _ if !text.ends_with(char::is_alphanumeric) => "", // "How are you?" has its own
            Some('.' | '۔') if is_same_language(to, "ur") => "۔",
            Some('.' | '۔') => ".",
            Some('!') => "!",
            _ => "",
        };
        Some(format!("{text}{end}"))
    }

    /// Every fact and every "not" of a line without questions against its translation. `live`: what ear 1 wrote, for the text of a
    /// model.
    fn compare(&self, plain: &Line, text: &str, to: &str, live: Option<&str>) -> Fit {
        let from = self.lang_of(plain);
        let line = &plain.shown.text;
        let mut compared = self.compared.borrow_mut();
        let seen = compared.of([line, &from, text, to], &self.names, || self.ready(plain, to).as_deref() == Some(text));
        let mut found = seen.facts(&plain.facts, &self.names);
        if seen.is_ready {
            // It is the translation of the whole line, also of a "yes" that is no fact here ("jee haan").
            (found.doubt, found.keep) = (Vec::new(), Vec::new());
        }
        let trusts = |k: usize, live| self.trusts[k](line, live, text, &from, to, &self.names);
        let is_ready = seen.is_ready;
        let words = seen.words(live, || match is_ready || trusts(0, live) {
            true => Words::Certain,
            false if !trusts(1, live) => Words::Wrong,
            false if madad_translate::says("", &from).is_none() || (live.is_some() && trusts(0, None)) => Words::Unproven,
            false => Words::Possible,
        });
        let open = if is_ready { OpenPlaces::default() } else { found.open };
        let is_right_but_for_places = words == Words::Certain && found.doubt.is_empty();
        let words = if open.is_any() && matches!(words, Words::Certain | Words::Unproven) { Words::Possible } else { words };
        let places: Vec<_> = (0..plain.facts.len()).map(|k| found.places.get(k).copied().flatten().filter(|place| fits(text, *place))).collect();
        let whole = [0, units(text)];
        let doubts = found.doubt.into_iter().map(|(k, place)| TranslationDoubt {
            at: if fits(text, place) { place } else { whole },
            fact_id: k.and_then(|k| plain.facts.get(k)).map(|fact| fact.id.clone()),
        });
        let doubts = doubts.collect();
        if words != Words::Certain {
            // Whoever is asked next has to keep these too.
            let nots = plain.facts.iter().zip(&places).filter(|(fact, place)| fact.kind == "not" && is_said(fact) && place.is_none());
            found.keep.extend(nots.filter_map(|(fact, _)| at(&plain.shown.text, fact.in_shown)).map(str::to_string));
        }
        Fit { places, is_said: plain.facts.iter().map(is_said).collect(), doubts, keep: found.keep, words, is_doubted: false, is_alone: false, open, is_right_but_for_places }
    }

    /// What this engine wrote about the words of the line.
    fn compare_new(&self, i: usize, plain: &Line, text: &str, to: &str, by: Translator) -> Fit {
        let translating = self.lines[i].work.as_ref().map(|work| &work.translating);
        let live = translating.and_then(|translating| translating.live_for(by));
        let fit = self.compare(plain, text, to, live);
        let before = || live.or_else(|| translating.and_then(|translating| Some(translating.first.as_ref()?.text.as_str())));
        let is_other = || fit.open.is_any() && !before().is_some_and(|before| facts::things_agree(before, text, to, &self.names, fit.open));
        Fit { is_alone: fit.words == Words::Possible && (by != Translator::Second || is_other()), ..fit }
    }

    /// The translation that stands there against the line as it is now: also what was found out about it since it was made.
    fn compare_old(&self, i: usize, plain: &Line, to: &str) -> (String, Fit) {
        let entry = &self.lines[i];
        let text = entry.plain_translation().to_string();
        let mut fit = self.compare(plain, &text, to, None);
        fit.is_doubted = entry.trust == Trust::Doubted;
        // What a second engine wrote is believed, but only about the words it was made from.
        let is_settled = entry.line.translation.as_ref().is_some_and(|now| now.state == TranslationState::Settled);
        let is_believed = is_settled && matches!(entry.trust, Trust::Right | Trust::Seconded);
        let is_same = || Entry::plain_line(&entry.line, &entry.asked).shown.text == plain.shown.text;
        fit.is_alone = fit.words == Words::Possible && !(is_believed && is_same());
        for id in entry.work.iter().flat_map(|work| &work.translating.changed) {
            fit.doubts.push(TranslationDoubt { at: [0, units(&text)], fact_id: Some(id.clone()) });
        }
        (text, fit)
    }

    /// Writes the translation into the record of a line: where each fact stands in it, both readings of an open question,
    /// and, when it is settled, a mark at everything that does not fit. `is_whole`: it is a finished one, so of a moving one
    /// everything up to the first mistake may be called stable. Returns the text without the questions when there are any.
    fn write_translation(line: &mut Line, asked: &[Asked], text: &str, fit: Fit, state: TranslationState, is_whole: bool) -> Option<String> {
        let before = line.translation.as_ref()?;
        let lang = before.lang.clone();
        let most = match before.state {
            TranslationState::Moving if !is_whole => before.stable.unwrap_or(0),
            // Somebody else is asked, and nobody knows how much of this one stays.
            _ if fit.words != Words::Certain => 0,
            _ => usize::MAX,
        };
        let Fit { mut places, mut doubts, .. } = fit;
        let mut now = text.to_string();
        for (k, fact) in line.facts.iter().enumerate().filter(|(_, fact)| fact.state == State::Ask) {
            let both = facts::either(&fact.kind, &fact.readings, &lang).zip(places[k]).and_then(|(words, place)| put(&now, place, &words));
            if let Some((with_both, place, edit)) = both {
                doubts.retain(|doubt| doubt.fact_id.as_deref() != Some(fact.id.as_str()));
                for doubt in &mut doubts {
                    doubt.at = edit.around(doubt.at).unwrap_or(place);
                }
                for (other, at) in places.iter_mut().enumerate() {
                    *at = if other == k { Some(place) } else { at.and_then(|at| edit.moved(at)) };
                }
                now = with_both;
            } else if fact.kind != "not" && !doubts.iter().any(|doubt| doubt.fact_id.as_deref() == Some(fact.id.as_str())) {
                doubts.push(TranslationDoubt { at: places[k].unwrap_or([0, units(&now)]), fact_id: Some(fact.id.clone()) });
            }
        }
        let is_settled = state == TranslationState::Settled;
        if fit.is_doubted || (is_settled && (fit.words == Words::Wrong || fit.is_alone)) {
            // Its only "not" is lost, or something else in it is wrong and no fact says what, or one engine alone says so.
            let mut nots = line.facts.iter().enumerate().filter(|(k, fact)| fact.kind == "not" && fit.is_said[*k]);
            let lost = nots.next().filter(|(k, _)| fit.words == Words::Wrong && places[*k].is_none() && nots.next().is_none());
            doubts.push(TranslationDoubt { at: [0, units(&now)], fact_id: lost.map(|(_, fact)| fact.id.clone()) });
        }
        doubts.retain(|doubt| fits(&now, doubt.at));
        // What is not right yet, and all that comes after it, is painted as still being made.
        let first_doubt = doubts.iter().map(|doubt| doubt.at[0]).min();
        let stable = first_doubt.map_or(units(&now), |from| at(&now, [0, from]).map_or(0, |before| units(before.trim_end()))).min(most);
        for k in 0..line.facts.len() {
            let fact = &line.facts[k];
            let is_marked = doubts.iter().any(|doubt| doubt.fact_id.as_deref() == Some(fact.id.as_str()));
            let is_somewhere = is_settled && places[k].is_none() && !is_marked && is_said(fact) && !now.is_empty();
            // The translation says it in its own way, or it is a word nobody looks for. While it is open that is said, except for a
            // "not": the whole text was looked at because of it.
            let is_there = fact.state == State::Clear || (fact.kind == "not" && fit.is_said[k]);
            if is_somewhere && is_there {
                places[k] = near(&line.shown.text, fact.in_shown, &now, &places);
            }
            let fact = &mut line.facts[k];
            fact.in_translation = places[k];
            fact.missing.retain(|text| text != "translation");
            if is_somewhere && !is_there {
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
        let live_one = (!live.is_empty()).then(|| live.to_string());
        let mut translating = Translating { live: live_one, own: whole.clone(), until: Some(ended_at + limit::TRANSLATED), ..Translating::default() };
        // The readers were told that this much of it does not change any more.
        let stable = at(&before.text, [0, before.stable.unwrap_or(0)]).unwrap_or_default();
        let ready = self.ready(line, &before.lang).map(|text| {
            // Ear 1 may have written the same "yes" in another word. What was read of it stays then.
            let is_right = || self.compare(line, live, &before.lang, None).is_right();
            if !text.starts_with(stable) && is_right() { live.to_string() } else { text }
        });
        if let Some(text) = ready.or(whole) {
            let fit = self.compare(line, &text, &before.lang, None);
            let is_right = fit.is_right();
            if !is_right {
                translating.miss(&text, Translator::Ear1, &fit);
            }
            if text.starts_with(stable) {
                let state = if is_right { TranslationState::Settled } else { TranslationState::Moving };
                Self::write_translation(line, &[], &text, fit, state, true);
                return translating;
            }
            translating.ready = Some((text, Translator::Ear1));
        }
        let fit = self.compare(line, live, &before.lang, None);
        Self::write_translation(line, &[], live, fit, TranslationState::Moving, false);
        translating
    }

    /// After `line.final`: a model is asked when ear 1 has no translation, or one with a mistake in it.
    pub(super) fn ask_for_translation(&mut self, i: usize) {
        let entry = &self.lines[i];
        let (Some(work), Some(translation)) = (&entry.work, &entry.line.translation) else { return };
        let is_wrong = work.translating.first.is_some();
        let is_nothing_there = translation.text.is_empty() && work.translating.ready.is_none();
        if translation.state == TranslationState::Moving && (is_wrong || is_nothing_there) {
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
        let job = Translate { line_id, text, from, to, keep, again: translating.is_last };
        translating.asked = Some((job.clone(), until));
        self.hand_out(Job::Translate(job));
        true
    }

    /// The relay is back: what it was asked for may be lost, so the same job goes out once more.
    pub(super) fn ask_model_again(&mut self, i: usize) {
        let asked = self.lines[i].work.as_ref().and_then(|work| work.translating.asked.as_ref());
        let Some((job, _)) = asked.cloned() else { return };
        self.hand_out(Job::Translate(job));
    }

    /// The translation inside `line.settled`. `changed`: ear 2's words were taken, so the old one is about other words.
    pub(super) fn translate_settled(&mut self, i: usize, line: &mut Line, changed: bool) {
        let Some(before) = line.translation.clone() else { return };
        let plain = Entry::plain_line(line, &[]);
        let Some(translating) = self.lines[i].work.as_mut().map(|work| &mut work.translating) else { return };
        let ready = translating.ready.take();
        if changed {
            let ended_at = self.passed(line.end_ms.unwrap_or(self.at_ms));
            let translating = &mut self.lines[i].work_from(ended_at).translating;
            translating.start_again();
            translating.until = Some(ended_at + limit::TRANSLATED_AGAIN);
            if before.text.is_empty() && before.state == TranslationState::Settled {
                return;
            }
            let ready = self.ready(&plain, &before.lang);
            if ready.is_some_and(|text| self.offer(i, line, &[], &text, Translator::Ear1)) {
                return;
            }
        } else {
            let first = translating.first.clone().map(|first| (first.text, first.by));
            // One that was settled at the end of the line is looked at once more: the facts may be others now.
            let settled = (before.state == TranslationState::Settled && !before.text.is_empty()).then(|| (before.text.clone(), Translator::Ear1));
            let finished = ready.or(first).or(settled);
            if finished.is_some_and(|(text, by)| self.offer(i, line, &[], &text, by)) {
                return;
            }
        }
        // It is not whole yet, or it has a mistake and somebody else is asked.
        let fit = self.compare(&plain, &before.text, &before.lang, None);
        let state = if before.text.is_empty() { before.state } else { TranslationState::Moving };
        Self::write_translation(line, &[], &before.text, fit, state, false);
    }

    /// After `line.settled`: a line with other words needs another translation, and so does one whose translation does not fit so
    /// far.
    pub(super) fn ask_after_settled(&mut self, i: usize, changed: bool) {
        let entry = &self.lines[i];
        let Some(translation) = entry.line.translation.as_ref().filter(|translation| translation.state == TranslationState::Moving) else { return };
        let plain = Entry::plain_line(&entry.line, &entry.asked);
        let is_wrong = entry.work.as_ref().is_some_and(|work| work.translating.first.is_some());
        if changed || is_wrong || !self.compare(&plain, &translation.text, &translation.lang, None).is_right() {
            self.ask_model(i, plain.shown.text);
        }
    }

    /// Takes a finished translation into the record: settled when everything fits, and otherwise only when there is nothing
    /// more to wait for. `false`: it has a mistake, and it is worth another try.
    fn offer(&mut self, i: usize, line: &mut Line, asked: &[Asked], text: &str, by: Translator) -> bool {
        let Some(before) = line.translation.clone() else { return true };
        let Some(translating) = self.lines[i].work.as_ref().map(|work| &work.translating) else { return true };
        let plain = Entry::plain_line(line, asked);
        let fit = self.compare_new(i, &plain, text, &before.lang, by);
        // The answer of a model that is still at work may be better than what ear 1 wrote.
        let is_waited_for = by == Translator::Ear1 && translating.asked.is_some();
        let is_worth_another = self.relay == Relay::On && by != Translator::Second && (!translating.is_last || is_waited_for);
        // The first one has to be sure, or somebody else is asked. What only may be right has to come from a second engine.
        let is_believed = match fit.words {
            Words::Certain => true,
            Words::Unproven => !is_worth_another,
            Words::Possible => !is_worth_another && !fit.is_alone,
            Words::Wrong => false,
        };
        let is_right = is_believed && fit.doubts.is_empty();
        if !is_right && is_worth_another {
            if let Some(work) = &mut self.lines[i].work {
                work.translating.miss(text, by, &fit);
            }
            return false;
        }
        let (text, fit, trust) = if is_right {
            (text.to_string(), fit, Trust::Right)
        } else if by != Translator::Ear1 && fit.words == Words::Wrong {
            let (text, fit) = self.doubted(i, &plain, &before.lang);
            (text, fit, Trust::Doubted)
        } else {
            let first = translating.first.as_ref().filter(|first| first.mistakes < fit.mistakes());
            let (text, fit, by) = match first {
                Some(first) => (first.text.clone(), self.compare_new(i, &plain, &first.text, &before.lang, first.by), first.by),
                None => (text.to_string(), fit, by),
            };
            let trust = if by == Translator::Second && !fit.is_alone { Trust::Seconded } else { Trust::Replaceable };
            (text, fit, trust)
        };
        let entry = &mut self.lines[i];
        entry.plain = Self::write_translation(line, asked, &text, fit, TranslationState::Settled, true);
        entry.trust = trust;
        if let Some(translating) = entry.work.as_mut().map(|work| &mut work.translating) {
            if trust == Trust::Right {
                translating.asked.take_if(|(asked, _)| asked.text == plain.shown.text);
            }
            if trust != Trust::Doubted || translating.own.is_some() {
                translating.changed.clear();
            }
        }
        true
    }

    /// Nobody can believe what a model wrote. So what ear 1 wrote about these words stays, or what stands there, marked as a whole.
    fn doubted(&self, i: usize, plain: &Line, to: &str) -> (String, Fit) {
        let own = self.lines[i].work.as_ref().and_then(|work| work.translating.own.clone());
        let (text, fit) = match own {
            Some(own) => {
                let fit = self.compare(plain, &own, to, None);
                (own, fit)
            }
            None => self.compare_old(i, plain, to),
        };
        (text, Fit { is_doubted: true, ..fit })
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
        let whose = self.by_id.get(&translated.line_id).and_then(|&i| {
            let by = match &self.lines[i].work {
                Some(work) => work.translating.whose(translated),
                None => Translating::default().whose(translated),
            };
            Some((i, by?))
        });
        match whose {
            Some((i, by)) => self.finished_translation(i, &translated.text, &translated.made_from, by),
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
        translating.is_last = true;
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
            self.job_done(i, &text, &made_from, by);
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
        self.lines[i].work_from(ended_at);
        self.job_done(i, &text, &made_from, by);
        if self.lines[i].phase == Phase::Final {
            self.wait_for_settled(i, &plain, text, by);
        } else {
            self.take_translation(i, &text, by, plain.shown.text);
        }
    }

    /// The job of a model is done, so another one can be asked.
    fn job_done(&mut self, i: usize, text: &str, made_from: &str, by: Translator) {
        let Some(translating) = self.lines[i].work.as_mut().map(|work| &mut work.translating) else { return };
        match by {
            Translator::Ear1 => translating.own = Some(text.to_string()),
            Translator::Model => translating.answered = Some(text.to_string()),
            Translator::Second => {}
        }
        if by != Translator::Ear1 {
            translating.asked.take_if(|(asked, _)| asked.text == made_from);
        }
    }

    /// It is shown with `line.settled`. When ear 1's own one does not fit, a model is asked now and not only then.
    fn wait_for_settled(&mut self, i: usize, plain: &Line, text: String, by: Translator) {
        let Some(to) = self.lines[i].line.translation.as_ref().map(|translation| translation.lang.clone()) else { return };
        let fit = (by == Translator::Ear1).then(|| self.compare(plain, &text, &to, None)).filter(|fit| !fit.is_right());
        let Some(translating) = self.lines[i].work.as_mut().map(|work| &mut work.translating) else { return };
        let Some(fit) = fit else {
            translating.ready = Some((text, by));
            return;
        };
        translating.miss(&text, by, &fit);
        if translating.ready.is_none() {
            self.ask_model(i, plain.shown.text.clone());
        }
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
            self.ask_for_whole(i);
        }
    }

    /// The time is over and nobody has said that the translation is whole: a model writes one, and it takes its place.
    fn ask_for_whole(&mut self, i: usize) {
        let entry = &self.lines[i];
        let is_whole = entry.work.as_ref().is_none_or(|work| work.translating.first.is_some() || work.translating.own.is_some());
        let is_there = entry.line.translation.as_ref().is_some_and(|now| now.state == TranslationState::Settled && !now.text.is_empty());
        if !is_whole && is_there && entry.trust == Trust::Replaceable {
            self.ask_model(i, Entry::plain_line(&entry.line, &entry.asked).shown.text);
        }
    }

    /// Settles a translation that is still moving, with what is there. `for_good`: the call is over.
    pub(super) fn settle_translation(&mut self, i: usize, for_good: bool) {
        let entry = &self.lines[i];
        let Some(translation) = entry.line.translation.as_ref().filter(|translation| translation.state == TranslationState::Moving) else { return };
        let Some(work) = entry.work.as_deref().filter(|_| entry.phase == Phase::Settled) else { return };
        let to = &translation.lang;
        let plain = Entry::plain_line(&entry.line, &entry.asked);
        // Nobody else has answered, so the first one has to do, if anybody can believe it. What only may be right gets the mark.
        let first = work.translating.first.as_ref().map(|first| {
            let fit = self.compare_new(i, &plain, &first.text, to, first.by);
            match first.by != Translator::Ear1 && fit.words == Words::Wrong {
                true => self.doubted(i, &plain, to),
                false => (first.text.clone(), fit),
            }
        });
        let is_another = first.is_some();
        let (text, fit) = first.unwrap_or_else(|| self.compare_old(i, &plain, to));
        let latest = work.ended_at + limit::HELD;
        if text.is_empty() && !for_good && latest > self.now.steady_ms {
            // There is nothing to show yet. A late translation is better than none, so this one may still come.
            if let Some(work) = &mut self.lines[i].work {
                work.translating.until = Some(latest);
            }
            return;
        }
        let trust = if fit.is_doubted { Trust::Doubted } else { Trust::Replaceable };
        let mut line = entry.line.clone();
        let asked = entry.asked.clone();
        let entry = &mut self.lines[i];
        entry.plain = Self::write_translation(&mut line, &asked, &text, fit, TranslationState::Settled, false);
        entry.trust = trust;
        if let Some(work) = entry.work.as_mut().filter(|_| is_another && trust != Trust::Doubted) {
            work.translating.changed.clear();
        }
        self.send_line(i, "line.translation", line, About::default());
    }

    /// The translation of a line in which only the state of its facts changes: the same words, with other marks.
    pub(super) fn translate_same(&mut self, i: usize, line: &mut Line, asked: &[Asked]) {
        let Some(before) = line.translation.clone().filter(|_| !self.lines[i].plain_translation().is_empty()) else { return };
        let (text, fit) = self.compare_old(i, &Entry::plain_line(line, asked), &before.lang);
        self.lines[i].plain = Self::write_translation(line, asked, &text, fit, before.state, false);
    }

    /// The names came after these lines. A settled translation that has another name in it gets its mark now, and somebody else
    /// is asked for a better one. Marks are only added here, also beside those of a number, and only in the newest lines: the list
    /// comes soon after the file.
    pub(super) fn hold_against_new_names(&mut self) {
        const MOST: usize = 60;
        for i in self.lines.len().saturating_sub(MOST)..self.lines.len() {
            let entry = &self.lines[i];
            // A name that is wrong marks the whole text.
            let is_marked = |now: &Translation| now.doubt.iter().any(|doubt| doubt.at == [0, units(&now.text)]);
            let is_open = |now: &&Translation| now.state == TranslationState::Settled && !now.text.is_empty() && !is_marked(now);
            let Some(before) = entry.line.translation.as_ref().filter(is_open).filter(|_| entry.phase == Phase::Settled) else { continue };
            let marks = before.doubt.clone();
            let (mut line, asked, plain) = (entry.line.clone(), entry.asked.clone(), entry.plain.clone());
            self.translate_same(i, &mut line, &asked);
            let Some(now) = line.translation.as_mut().filter(|now| is_marked(now)) else {
                self.lines[i].plain = plain;
                continue;
            };
            let gone: Vec<_> = marks.into_iter().filter(|mark| !now.doubt.contains(mark)).collect();
            now.doubt.extend(gone);
            let ended_at = self.passed(line.end_ms.unwrap_or(self.at_ms));
            let words = Entry::plain_line(&line, &asked).shown.text;
            self.lines[i].trust = Trust::Replaceable;
            self.lines[i].work_from(ended_at).translating.start_again();
            self.send_line(i, "line.translation", line, About::default());
            self.ask_model(i, words);
            self.track(i);
        }
    }

    /// The translation of a line in which this fact has other words now. `text`: a new one, when it is there.
    pub(super) fn translate_changed(&mut self, i: usize, line: &mut Line, asked: &[Asked], fact_id: &str, text: Option<(String, Translator)>) {
        let Some(before) = line.translation.clone() else { return };
        if before.text.is_empty() && before.state == TranslationState::Settled {
            return;
        }
        let until = self.now.steady_ms + limit::TRANSLATED_AGAIN;
        let ended_at = self.passed(line.end_ms.unwrap_or(self.at_ms));
        let can_ask = self.relay == Relay::On;
        let plain = Entry::plain_line(line, asked);
        let ready = || self.ready(&plain, &before.lang).map(|text| (text, Translator::Ear1));
        let text = text.or_else(ready);
        let translating = &mut self.lines[i].work_from(ended_at).translating;
        translating.own = None;
        if text.is_none() {
            translating.start_again();
        }
        translating.until = Some(until);
        if text.as_ref().is_some_and(|(text, by)| self.offer(i, line, asked, text, *by)) {
            return;
        }
        let (old, mut fit) = self.compare_old(i, &plain, &before.lang);
        let is_seen = fit.sees(&plain, fact_id);
        if !is_seen {
            // The old words may still stand there, and nobody can find them.
            fit.doubts.push(TranslationDoubt { at: [0, units(&old)], fact_id: Some(fact_id.to_string()) });
        }
        // Somebody else is asked because no check is certain about the new one. Until then it stands here all the same when it has
        // fewer mistakes than the old one, which is about other words: nobody reads the old number beside the new one.
        let new = text.and_then(|(text, by)| {
            let new = self.compare_new(i, &plain, &text, &before.lang, by);
            (new.words != Words::Wrong && (fit.is_doubted || new.mistakes() < fit.mistakes())).then_some((text, new))
        });
        let is_new = new.is_some();
        let (text, fit) = new.unwrap_or((old, fit));
        let is_right = fit.is_right() && before.state == TranslationState::Settled;
        let state = if is_right || !can_ask { TranslationState::Settled } else { TranslationState::Moving };
        let entry = &mut self.lines[i];
        entry.plain = Self::write_translation(line, asked, &text, fit, state, is_new);
        if is_new || (!is_right && matches!(entry.trust, Trust::Right | Trust::Seconded)) {
            entry.trust = Trust::Replaceable;
        }
        let changed = &mut entry.work_from(ended_at).translating.changed;
        if is_new {
            changed.clear();
        } else if !is_seen {
            changed.push(fact_id.to_string());
        }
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
        let to = &entry.line.translation.as_ref()?.lang;
        let plain = Entry::plain_line(line, asked);
        if let Some(text) = self.ready(&plain, to) {
            return Some(text);
        }
        let old_line = Entry::plain_line(&entry.line, &entry.asked);
        let k = old_line.facts.iter().position(|fact| fact.id == fact_id)?;
        let (old, fit) = self.compare_old(i, &old_line, to);
        let before = old_line.facts.get(k)?;
        let now = plain.facts.iter().find(|fact| fact.id == fact_id)?;
        let text = tidy(&facts::swapped(&old, fit.places[k]?, before, now, to)?);
        let is_alone = fit.is_alone;
        let is_as_good = !fit.is_doubted && entry.work.as_ref().is_none_or(|work| work.translating.changed.is_empty());
        // Only the number is another one now: what stands beside it stays where it was. When only one engine said where that is, the new
        // number is no second opinion about it.
        let fit = self.compare(&plain, &text, to, None);
        (is_as_good && (fit.is_right() || (fit.is_right_but_for_places && !is_alone))).then_some(text)
    }

    /// Whether a new translation can be asked for when words change.
    pub(super) fn is_translated(&self, i: usize) -> bool {
        self.relay == Relay::On && self.lines[i].line.translation.as_ref().is_some_and(|translation| !translation.text.is_empty())
    }
}

#[cfg(test)]
mod tests {
    use madad_core::names::NameList;
    use serde_json::{Value, json};

    use super::Trusts;
    use crate::keeper::testing::Call;
    use crate::output::{Job, Translate};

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

    /// Only what a model wrote is held against ear 1's text.
    fn of_a_model(_: &str, live: Option<&str>, _: &str, _: &str, _: &str, _: &NameList) -> bool {
        live.is_some()
    }

    fn answer_of(says: bool) -> Trusts {
        if says { yes } else { no }
    }

    /// A settled line with ear 1's own live translation. The checks say this about every text.
    fn settled(certain: Trusts, believable: Trusts) -> Call {
        let mut call = Call::new();
        call.keeper.trust_with(certain, believable);
        let live = json!({"fixed": LIVE.split(' ').collect::<Vec<_>>()});
        call.put(1_500, "words", json!({"side": "them", "ear_line": 1_000, "start_ms": 1_000, "fixed": ["Good"], "lang": "en", "translation": live}));
        call.line(1_000, TEXT, json!([]));
        assert_eq!(call.newest("line.settled")["line"]["translation"]["state"], "moving");
        call
    }

    /// The same with the first answer of a model. `is_away`: before it comes, the relay goes.
    fn first_answer(certain: bool, believable: bool, is_away: bool) -> Call {
        let mut call = settled(answer_of(certain), answer_of(believable));
        if is_away {
            call.put(2_950, "relay", json!("away"));
        }
        answer(&mut call, 3_000, FIRST);
        call
    }

    fn answer(call: &mut Call, at: u64, text: &str) {
        call.put(at, "translation", json!({"line_id": "them-1", "made_from": TEXT, "text": text}));
    }

    /// The same from a relay that says whether it is the answer of the second job.
    fn answer_of_try(call: &mut Call, at: u64, text: &str, again: bool) {
        call.put(at, "translation", json!({"line_id": "them-1", "made_from": TEXT, "text": text, "again": again}));
    }

    fn own(call: &mut Call, at: u64) {
        call.put(at, "own_translation", json!({"side": "them", "ear_line": 1_000, "text": SECOND}));
    }

    /// The settled translation: its text, and whether all of it is marked.
    fn shown(call: &Call) -> (String, bool) {
        let translation = &call.newest("line.translation")["line"]["translation"];
        assert_eq!(translation["state"], "settled");
        let text = translation["text"].as_str().expect("a text").to_string();
        let whole = json!([{"at": all_of(&text)}]);
        (text, translation.get("doubt") == Some(&whole))
    }

    fn all_of(text: &str) -> Value {
        json!([0, text.encode_utf16().count()])
    }

    fn asked(call: &Call) -> Vec<&Translate> {
        call.jobs.iter().filter_map(|job| if let Job::Translate(job) = job { Some(job) } else { None }).collect()
    }

    /// Whether each request said that somebody has tried already.
    fn again(call: &Call) -> Vec<bool> {
        asked(call).iter().map(|job| job.again).collect()
    }

    #[test]
    fn a_first_answer_that_is_certain_is_shown_at_once() {
        let call = first_answer(true, false, false);
        assert_eq!((shown(&call), again(&call)), ((FIRST.to_string(), false), vec![]));
    }

    #[test]
    fn otherwise_a_second_engine_is_asked_and_its_answer_only_has_to_be_possible() {
        for (believable, wanted) in [(true, (SECOND, false)), (false, (LIVE, true))] {
            let mut call = first_answer(false, believable, false);
            // What ear 1 wrote while the line was spoken was not certain either.
            assert_eq!(again(&call), [false, true]);
            assert!(!call.kinds(0).contains(&"line.translation"), "nothing is shown yet");
            answer(&mut call, 3_100, SECOND);
            assert_eq!(shown(&call), (wanted.0.to_string(), wanted.1));
        }
    }

    #[test]
    fn without_a_second_engine_an_answer_that_is_only_possible_is_shown_with_a_mark() {
        for (believable, wanted) in [(true, (FIRST, true)), (false, (LIVE, true))] {
            // Nobody is there to ask.
            let call = first_answer(false, believable, true);
            assert_eq!((shown(&call), again(&call)), ((wanted.0.to_string(), wanted.1), vec![false]));
            // Or the second one says nothing until the time is over, or the call.
            let mut call = first_answer(false, believable, false);
            call.until(4_100);
            assert_eq!(shown(&call), (wanted.0.to_string(), wanted.1));
            let mut call = first_answer(false, believable, false);
            call.put(3_050, "call", json!({"state": "ended"}));
            assert_eq!(shown(&call), (wanted.0.to_string(), wanted.1));
        }
    }

    #[test]
    fn what_the_engine_that_hears_wrote_is_held_to_the_same_rules() {
        // Certain: it is shown at once.
        let mut call = settled(yes, no);
        own(&mut call, 2_950);
        assert_eq!((shown(&call), again(&call)), ((SECOND.to_string(), false), vec![]));
        // Not certain: a model that is asked may do better, and when nobody answers it stands there with a mark.
        for believable in [true, false] {
            for nobody in [None, Some("not_translated"), Some("relay"), Some("call")] {
                let mut call = settled(no, answer_of(believable));
                own(&mut call, 2_950);
                assert!(!call.kinds(0).contains(&"line.translation") && again(&call) == [false], "it waits for the model");
                let data = match nobody {
                    Some("relay") => json!("away"),
                    Some("call") => json!({"state": "ended"}),
                    _ => json!({"line_id": "them-1"}),
                };
                if let Some(name) = nobody {
                    call.put(3_000, name, data);
                }
                call.until(4_100);
                assert_eq!(shown(&call), (SECOND.to_string(), true), "{believable} {nobody:?}");
            }
        }
        let mut call = settled(of_a_model, no);
        own(&mut call, 2_950);
        answer(&mut call, 3_000, FIRST);
        assert_eq!((shown(&call), again(&call)), ((FIRST.to_string(), false), vec![false]));
    }

    /// The words are right as far as anybody can see, and only what ear 1 wrote while they were spoken is far from them.
    #[test]
    fn a_live_text_that_says_something_else_is_no_reason_for_a_mark() {
        fn but_for_live(_: &str, live: Option<&str>, _: &str, _: &str, _: &str, _: &NameList) -> bool {
            live.is_none()
        }
        for is_away in [true, false] {
            let mut call = settled(but_for_live, yes);
            if is_away {
                call.put(2_950, "relay", json!("away"));
            }
            answer_of_try(&mut call, 3_000, FIRST, false);
            call.until(4_100);
            assert_eq!(shown(&call), (FIRST.to_string(), false), "{is_away}");
        }
    }

    /// After a break the first job goes out twice. Its two answers are one opinion, whatever the relay says about them.
    #[test]
    fn the_first_engine_twice_is_no_second_engine() {
        for says_again in [true, false] {
            let first = |call: &mut Call, at: u64| match says_again {
                true => answer_of_try(call, at, FIRST, false),
                false => answer(call, at, FIRST),
            };
            let twice = || {
                let mut call = settled(no, yes);
                first(&mut call, 3_000);
                assert_eq!(again(&call), [false, true]);
                let (sent, due) = (call.sent.len(), call.keeper.next_ms());
                first(&mut call, 3_050);
                assert_eq!((call.sent.len(), call.keeper.next_ms(), call.keeper.counts().late), (sent, due, 1), "nothing changes, and the second one is waited for");
                call
            };
            // The second engine comes in time.
            let mut call = twice();
            answer_of_try(&mut call, 3_500, SECOND, true);
            assert_eq!((shown(&call), again(&call).len()), ((SECOND.to_string(), false), 2));
            // Or later: until then the first one stands there with a mark.
            let mut call = twice();
            call.until(4_100);
            assert_eq!(shown(&call), (FIRST.to_string(), true));
            first(&mut call, 4_200);
            assert_eq!((shown(&call), call.keeper.counts().late), ((FIRST.to_string(), true), 2));
            answer_of_try(&mut call, 5_000, SECOND, true);
            assert_eq!(shown(&call), (SECOND.to_string(), false));
            // Two engines that write the same.
            let mut call = twice();
            answer_of_try(&mut call, 3_500, FIRST, true);
            assert_eq!(shown(&call), (FIRST.to_string(), false));
        }
    }

    /// Our user wants a word heard again, and the line keeps its words: what was found out about the translation stays true.
    #[test]
    fn what_two_engines_wrote_stays_without_a_mark_and_what_one_wrote_keeps_it() {
        for engines in ["a model", "two models", "ear 1"] {
            let mut call = settled(no, yes);
            if engines == "ear 1" {
                // Nobody can be asked while it comes, and later the line is finished.
                call.put(2_950, "relay", json!("away"));
                own(&mut call, 3_000);
                call.until(9_000);
                call.put(9_000, "relay", json!("on"));
            } else {
                answer_of_try(&mut call, 3_000, FIRST, false);
            }
            if engines == "two models" {
                answer_of_try(&mut call, 3_100, FIRST, true);
            }
            call.until(9_500);
            let (text, is_marked) = (if engines == "ear 1" { SECOND } else { FIRST }, engines != "two models");
            assert_eq!(shown(&call), (text.to_string(), is_marked), "{engines}");
            let data = json!({"line_id": "them-1", "at": [0, 4]});
            call.put(10_000, "command", json!({"command": "line.listen_again", "command_id": "k-1", "call": "c_1", "data": data}));
            let translation = &call.newest("fact.checking")["line"]["translation"];
            let mark = json!([{"at": all_of(text)}]);
            assert_eq!((&translation["text"], &translation["state"], translation.get("doubt")), (&json!(text), &json!("settled"), is_marked.then_some(&mark)), "{engines}");
        }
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

    // ---- after a change

    /// A settled line of the other side with its own translation, that fits.
    fn translated(text: &str, facts: Value, own: &str) -> Call {
        let mut call = Call::new();
        call.line(1_000, text, facts);
        call.put(2_950, "own_translation", json!({"side": "them", "ear_line": 1_000, "text": own}));
        let line = &call.sent.last().expect("a message")["data"]["line"];
        assert_eq!((&line["translation"]["text"], &line["translation"]["state"], line["translation"].get("doubt")), (&json!(own), &json!("settled"), None));
        call
    }

    /// News about one fact of the line, made from the words it has now.
    fn news(call: &mut Call, at: u64, made_from: &str, words: Option<&str>, fact: &Value) {
        let by = if fact["state"] == "checking" { "ears" } else { "listen_again" };
        call.put(at, "fact", json!({"line_id": "them-1", "made_from": made_from, "round": 1, "by": by, "words": words, "fact": fact}));
    }

    fn now(call: &Call) -> &Value {
        call.sent.iter().rev().map(|message| &message["data"]["line"]).find(|line| line.is_object()).expect("a line")
    }

    const WE_CAN: &str = "We can send the goods.";
    const WE_CANNOT: &str = "We can't send the goods.";
    const NOT_IN_IT: &str = "نستطيع إرسال البضاعة.";

    /// Listening again finds the "not" that both ears had lost.
    fn a_not_comes_in() -> Call {
        let mut call = translated(WE_CAN, json!([]), NOT_IN_IT);
        let readings = json!([{"value": null, "text": "can", "ears": 1}, {"value": "can't", "text": "can't", "ears": 1}]);
        let mut not = json!({"id": "", "kind": "not", "value": "can't", "state": "checking", "ears": 1, "in_heard": [3, 6], "in_shown": [3, 6], "readings": readings});
        news(&mut call, 3_000, WE_CAN, None, &not);
        assert_eq!(call.newest("fact.checking")["line"]["facts"][0]["kind"], "not");
        (not["id"], not["state"], not["ears"]) = (json!("them-1/f1"), json!("clear"), json!(2));
        not["readings"][1]["ears"] = json!(2);
        news(&mut call, 3_500, WE_CAN, Some("can't"), &not);
        call
    }

    #[test]
    fn a_not_that_is_found_later_marks_the_old_translation_until_a_new_one_comes() {
        let mut call = a_not_comes_in();
        assert_eq!(asked(&call).last().map(|job| job.text.as_str()), Some(WE_CANNOT));
        // The model has it in time: the words and their translation change together.
        let mut answered = a_not_comes_in();
        let right = "لا نستطيع إرسال البضاعة.";
        answered.put(4_000, "translation", json!({"line_id": "them-1", "made_from": WE_CANNOT, "text": right}));
        let line = now(&answered);
        assert_eq!((&line["shown"]["text"], &line["translation"]["text"], line["translation"].get("doubt")), (&json!(WE_CANNOT), &json!(right), None));
        // Nobody translates it: the old one says the opposite, and the mark names the "not".
        call.until(20_000);
        let line = now(&call);
        assert_eq!((&line["shown"]["text"], &line["translation"]["text"]), (&json!(WE_CANNOT), &json!(NOT_IN_IT)));
        assert_eq!((&line["translation"]["state"], &line["translation"]["doubt"]), (&json!("settled"), &json!([{"at": all_of(NOT_IN_IT), "fact_id": "them-1/f1"}])));
    }

    const TWO_NOTS: &str = "We have no plan and we can send the goods.";
    const ONE_OF_THEM: &str = "ليس لدينا خطة ونستطيع إرسال البضاعة.";

    /// The same with another "not" in the line: the old translation has one, and the line has two now.
    fn a_second_not_comes_in(relay: &str) -> (Call, &'static str) {
        let mut call = translated(TWO_NOTS, json!([]), ONE_OF_THEM);
        call.put(2_970, "relay", json!(relay));
        let readings = json!([{"value": null, "text": "can", "ears": 1}, {"value": "can't", "text": "can't", "ears": 1}]);
        let mut not = json!({"id": "", "kind": "not", "value": "can't", "state": "checking", "ears": 1, "in_heard": [23, 26], "in_shown": [23, 26], "readings": readings});
        news(&mut call, 3_000, TWO_NOTS, None, &not);
        not = call.newest("fact.checking")["line"]["facts"].as_array().unwrap().iter().find(|fact| fact["in_shown"] == json!([23, 26])).expect("the new one").clone();
        (not["state"], not["ears"]) = (json!("clear"), json!(2));
        not["readings"][1]["ears"] = json!(2);
        news(&mut call, 3_500, TWO_NOTS, Some("can't"), &not);
        (call, "We have no plan and we can't send the goods.")
    }

    #[test]
    fn an_old_translation_that_may_have_lost_a_not_is_marked_when_nobody_can_be_asked() {
        let (call, words) = a_second_not_comes_in("away");
        let line = now(&call);
        assert_eq!((&line["shown"]["text"], &line["translation"]["text"]), (&json!(words), &json!(ONE_OF_THEM)));
        assert_eq!((&line["translation"]["state"], line["translation"].get("doubt")), (&json!("settled"), Some(&json!([{"at": all_of(ONE_OF_THEM)}]))));
    }

    #[test]
    fn a_second_engine_is_asked_about_changed_words_too() {
        let (mut call, words) = a_second_not_comes_in("on");
        let right = "ليس لدينا خطة ولا نستطيع إرسال البضاعة.";
        assert_eq!(asked(&call).last().map(|job| (job.text.as_str(), job.again)), Some((words, false)));
        let mut say = |at: u64, text: &str, again: bool| {
            call.put(at, "translation", json!({"line_id": "them-1", "made_from": words, "text": text, "again": again}));
            let job = asked(&call).last().map(|job| (job.text.clone(), job.again));
            (now(&call)["translation"].clone(), job)
        };
        let (translation, job) = say(3_800, ONE_OF_THEM, false);
        assert_eq!((&translation["state"], job), (&json!("moving"), Some((words.to_string(), true))));
        let (translation, _) = say(4_300, right, true);
        assert_eq!((&translation["text"], &translation["state"], translation.get("doubt")), (&json!(right), &json!("settled"), None));
    }

    const GLASS: &str = "The glass costs 5,000 riyals.";
    const OF_GLASS: &str = "الزجاج يكلف 5,000 ريال.";

    fn amount(value: u64, state: &str) -> Value {
        let reading = |value: u64, text: &str, ears: u64| json!({"value": value, "unit": "riyal", "text": text, "ears": ears});
        let mut readings = vec![reading(5_000, "5,000 riyals", if value == 5_000 { 2 } else { 1 })];
        if value != 5_000 {
            // Both ears had heard the 5,000, so three have to hear another one.
            readings.push(reading(value, "9,000 riyals", if state == "clear" { 3 } else { 1 }));
        }
        json!({"id": "them-1/f1", "kind": "amount", "value": value, "unit": "riyal", "state": state, "ears": readings.last().unwrap()["ears"],
            "tries": 1, "in_heard": [16, 28], "in_shown": [16, 28], "readings": readings})
    }

    /// The line has an amount and an ordinary word that our user wants to hear again, and it is another one.
    fn another_word() -> Call {
        let mut call = translated(GLASS, json!([amount(5_000, "clear")]), OF_GLASS);
        let data = json!({"line_id": "them-1", "at": [4, 9]});
        call.put(3_000, "command", json!({"command": "line.listen_again", "command_id": "k-1", "call": "c_1", "data": data}));
        let mut word = call.newest("fact.checking")["line"]["facts"][0].clone();
        assert_eq!(word["kind"], "word");
        word["readings"] = json!([{"value": "glass", "text": "glass", "ears": 1}, {"value": "brass", "text": "brass", "ears": 2}]);
        (word["value"], word["state"], word["ears"]) = (json!("brass"), json!("clear"), json!(2));
        call.put(3_500, "fact", json!({"line_id": "them-1", "made_from": GLASS, "round": 2, "by": "listen_again", "words": "brass", "fact": word}));
        call
    }

    #[test]
    fn the_translation_of_corrected_words_comes_with_them_also_when_a_second_engine_is_asked() {
        let mut call = translated(GLASS, json!([amount(5_000, "clear")]), OF_GLASS);
        // No check is certain about a translation of this line, so nobody can write the number into the old one either.
        call.keeper.trust_with(no, yes);
        news(&mut call, 3_000, GLASS, None, &amount(9_000, "checking"));
        news(&mut call, 3_200, GLASS, Some("9,000 riyals"), &amount(9_000, "clear"));
        let (words, right) = ("The glass costs 9,000 riyals.", "الزجاج يكلف 9,000 ريال.");
        let last = |call: &Call| asked(call).last().map(|job| (job.text.clone(), job.again));
        assert_eq!((last(&call), &now(&call)["shown"]["text"]), (Some((words.to_string(), false)), &json!(GLASS)), "the words wait for their translation");
        let answer = |call: &mut Call, at: u64, again: bool| call.put(at, "translation", json!({"line_id": "them-1", "made_from": words, "text": right, "again": again}));

        answer(&mut call, 3_900, false);
        let line = now(&call);
        assert_eq!((&line["shown"]["text"], &line["translation"]["text"]), (&json!(words), &json!(right)), "never the old number beside the new one");
        assert_eq!((&line["translation"]["state"], last(&call)), (&json!("moving"), Some((words.to_string(), true))), "somebody else is asked at once");

        answer(&mut call, 4_600, true);
        let line = now(&call);
        assert_eq!((&line["translation"]["text"], &line["translation"]["state"], line["translation"].get("doubt")), (&json!(right), &json!("settled"), None));
    }

    #[test]
    fn another_ordinary_word_is_marked_until_a_new_translation_comes() {
        let word = json!([{"at": all_of(OF_GLASS), "fact_id": "them-1/f2"}]);
        let mut call = another_word();
        call.until(5_100);
        let line = now(&call);
        assert_eq!((&line["shown"]["text"], &line["translation"]["state"]), (&json!("The brass costs 5,000 riyals."), &json!("moving")), "a new one is asked for: {line}");
        call.until(20_000);
        assert_eq!((&now(&call)["translation"]["state"], &now(&call)["translation"]["doubt"]), (&json!("settled"), &word));

        // Another number is written into a translation that nobody has to be asked for, but not into this one: it says "glass".
        let news_of_the_price = |call: &mut Call, at: u64| {
            let text = now(call)["shown"]["text"].as_str().unwrap().to_string();
            news(call, at, &text, None, &amount(9_000, "checking"));
            news(call, at + 200, &text, Some("9,000 riyals"), &amount(9_000, "clear"));
        };
        let mut clean = translated(GLASS, json!([amount(5_000, "clear")]), OF_GLASS);
        news_of_the_price(&mut clean, 5_000);
        assert_eq!((&now(&clean)["translation"]["text"], now(&clean)["translation"].get("doubt")), (&json!("الزجاج يكلف 9,000 ريال."), None));
        let mut call = another_word();
        call.until(5_100);
        news_of_the_price(&mut call, 5_200);
        call.until(20_000);
        let line = now(&call);
        assert_eq!(line["shown"]["text"], "The brass costs 9,000 riyals.");
        let marked: Vec<&Value> = line["translation"]["doubt"].as_array().unwrap().iter().map(|doubt| &doubt["fact_id"]).collect();
        assert!(marked.contains(&&json!("them-1/f2")), "{line}");
    }

    const TWO_PRICES: &str = "We pay 500 riyals for the door and 900 riyals for the gate.";
    const DOOR_FIRST: &str = "ندفع 500 ريال للباب و900 ريال للبوابة.";
    const GATE_FIRST: &str = "ندفع 500 ريال للبوابة و900 ريال للباب.";

    /// The first of the two prices, as it is heard now, or the second one.
    fn price(n: usize, value: i64, state: &str) -> Value {
        let at = if n == 1 { [7, 17] } else { [35, 45] };
        let readings = match value {
            600 => json!([{"value": 500, "text": "500 riyals", "ears": 1}, {"value": 600, "text": "600 riyals", "ears": 3}]),
            _ => json!([{"value": value, "text": format!("{value} riyals"), "ears": 2}]),
        };
        json!({"id": format!("them-1/f{n}"), "kind": "amount", "value": value, "unit": "riyal", "state": state, "ears": if value == 600 { 3 } else { 2 }, "tries": 3, "in_heard": at,
            "in_shown": at, "readings": readings})
    }

    /// Ear 1, the first model and the second one say this about the line with two prices.
    fn two_prices(own: &str, model: &str, second: &str) -> Call {
        let mut call = Call::new();
        call.line(1_000, TWO_PRICES, json!([price(1, 500, "clear"), price(2, 900, "clear")]));
        call.put(2_950, "own_translation", json!({"side": "them", "ear_line": 1_000, "text": own}));
        answer_all(&mut call, 0, 3_100, model, second);
        call
    }

    /// Answers every question from number `done` on, one after the other.
    fn answer_all(call: &mut Call, mut done: usize, mut at: u64, model: &str, second: &str) {
        while let Some((words, is_again)) = asked(call).get(done).map(|job| (job.text.clone(), job.again)) {
            let text = if is_again { second } else { model };
            let text = if words.contains("600") { text.replace("500", "600") } else { text.to_string() };
            call.put(at, "translation", json!({"line_id": "them-1", "made_from": words, "text": text, "again": is_again}));
            (done, at) = (done + 1, at + 200);
        }
    }

    /// The first price was 600 and not 500.
    fn it_was_600(call: &mut Call) {
        news(call, 5_000, TWO_PRICES, None, &price(1, 500, "checking"));
        news(call, 5_500, TWO_PRICES, Some("600 riyals"), &price(1, 600, "clear"));
    }

    /// Two engines agreed about the door and the gate. When the price of the door is heard better, the right number stands there at once; one more
    /// engine is asked about the places.
    #[test]
    fn a_price_that_is_corrected_later_goes_in_at_once_although_a_line_has_two() {
        let mut call = two_prices(DOOR_FIRST, DOOR_FIRST, DOOR_FIRST);
        let new = DOOR_FIRST.replace("500", "600");
        assert_eq!((&now(&call)["translation"]["text"], now(&call)["translation"].get("doubt")), (&json!(DOOR_FIRST), None));
        let before = asked(&call).len();
        it_was_600(&mut call);
        let line = now(&call);
        assert_eq!((&line["shown"]["text"], &line["translation"]["text"]), (&json!(TWO_PRICES.replace("500", "600")), &json!(new)));
        assert_eq!((line["translation"].get("doubt"), asked(&call).len()), (None, before + 1));
        answer_all(&mut call, before, 6_000, DOOR_FIRST, DOOR_FIRST);
        call.until(20_000);
        let translation = &now(&call)["translation"];
        assert_eq!((&translation["text"], &translation["state"], translation.get("doubt")), (&json!(new), &json!("settled"), None));
    }

    /// One engine changed the door and the gate and the others did not: marked. A price that is corrected then is no second opinion about them.
    /// (When two engines write the same swap, nobody sees it, before a correction and after it.)
    #[test]
    fn a_price_that_is_corrected_later_takes_no_mark_off_a_swap_of_one_engine() {
        for [own, model, second] in [[DOOR_FIRST, DOOR_FIRST, GATE_FIRST], [GATE_FIRST, "", ""], [DOOR_FIRST, "", GATE_FIRST]] {
            let mut call = two_prices(own, model, second);
            call.until(4_900);
            assert!(now(&call)["translation"].get("doubt").is_some(), "{own} {model} {second}: {}", now(&call)["translation"]);
            let done = asked(&call).len();
            it_was_600(&mut call);
            answer_all(&mut call, done, 6_000, model, second);
            call.until(30_000);
            let translation = &now(&call)["translation"];
            let is_right = translation["text"] == DOOR_FIRST.replace("500", "600");
            assert!(is_right || translation.get("doubt").is_some(), "{own} {model} {second}: {translation}");
        }
    }
}
