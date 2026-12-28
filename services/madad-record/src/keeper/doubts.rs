//! The facts of a line after `line.final`: what ear 2 heard, in time or late, listening again, open questions, and their
//! answers (contract, section 5).

mod far;

use super::line::{
    add_votes, as_it_stands, close_ranges, follow_per, has_bad_sound, is_changed, is_line_open, is_said, is_used, may_be_clear, may_stay_clear, may_turn, mend, note_missing, partners, put_words, reading_of, standing, waits_for,
    with_partners, with_reading,
};
use super::places::{at, fits, overlap, tidy, units, word_places};
use super::row::{MOST_FACTS, MOST_OPEN, MOST_UNITS};
use super::speaking::{name_facts, named};
use super::translate::Translator;
use super::{About, Entry, Keeper, Phase, Work, limit};
use crate::edges::is_part;
use crate::facts::{self, HeardLine};
use crate::input::{By, FactNews, GoneReason, NotHeardAgain, Relay, Settled};
use crate::output::{Job, ListenAgain};
use crate::record::{Checks, Ear, Ear2, Fact, Line, Place, Question, Reading, Shown, State};

/// An answer is one of the next lines of the same side, and it comes within a minute.
const ANSWER_LINES: u32 = 3;
const ANSWER_MS: u64 = 60_000;

/// A doubt that is open.
pub struct Open {
    id: String,
    pub until: u64,
    /// What the fact was before, and how many readings it had: when our user asked for it and nobody heard anything else, it
    /// is that again. `held` as soon as somebody did.
    before: State,
    readings: usize,
}

/// An open question, with the words that stood in its place.
#[derive(Clone)]
pub struct Asked {
    pub id: String,
    pub words: String,
    until: u64,
}

/// A fact that is clear by itself. Its record says so when the other end of its range, or its "every month", is clear too.
#[derive(Clone)]
pub struct Waiting {
    id: String,
    /// What is not in the record yet.
    change: Option<Change>,
}

/// News about one fact, ready for the record.
#[derive(Clone)]
pub struct Change {
    /// The fact as it will be. `state` is what it is by itself.
    fact: Fact,
    /// Other words at its place. Empty: nobody said it.
    words: Option<String>,
    by: By,
    /// Ear 2 heard the whole line, but late.
    heard_by: Option<(u32, Option<Ear2>)>,
    /// The command with which our user began a round.
    command_id: Option<String>,
}

impl Change {
    fn new(fact: Fact, state: State, by: By) -> Self {
        Change { fact: Fact { state, ..fact }, words: None, by, heard_by: None, command_id: None }
    }

    /// Whoever heard the fact late has heard its line.
    fn count_ears(&self, line: &mut Line) {
        if let Some((ears, ear2)) = &self.heard_by {
            line.ears = line.ears.max(*ears);
            line.ear2 = ear2.clone().or(line.ear2.take());
        }
    }
}

/// A line with what belongs to it and is not in its record.
#[derive(Clone)]
struct Shape {
    line: Line,
    asked: Vec<Asked>,
    waiting: Vec<Waiting>,
}

impl Entry {
    fn shape(&self) -> Shape {
        Shape { line: self.line.clone(), asked: self.asked.clone(), waiting: self.waiting.clone() }
    }

    /// Whether news about this fact waits for the translation of its words.
    fn is_pending(&self, id: &str) -> bool {
        let pending = self.work.as_ref().and_then(|work| work.translating.pending.as_ref());
        pending.is_some_and(|pending| pending.changes.iter().any(|change| change.fact.id == id))
    }

    /// The open things of the line, also of one in which everything was closed.
    pub(super) fn work_from(&mut self, ended_at: u64) -> &mut Work {
        self.work.get_or_insert_with(|| Box::new(Work { ended_at, held_since: Vec::new(), ear2: false, words: Vec::new(), agreed: Vec::new(), asked: Vec::new(), doubts: Vec::new(), translating: Default::default() }))
    }
}

impl Shape {
    fn is_waiting(&self, id: &str) -> bool {
        self.waiting.iter().any(|one| one.id == id)
    }

    /// The line with this change in it, and with everything that waited only for it. `None`: it cannot be done, for example because
    /// nothing would be left of the text. `Err`: the fact is clear by itself now, but has to wait for another one.
    fn with(&self, change: &Change, lang: &str, until: u64) -> Option<Result<Shape, Shape>> {
        let id = &change.fact.id;
        let mut all = vec![change];
        // What waited for this one and has no room in the line any more waits for nothing now, and ends by itself. What waits for
        // that one goes on waiting.
        let (mut no_room, mut waits): (Vec<&str>, Vec<&str>) = (Vec::new(), Vec::new());
        loop {
            let Some(next) = self.with_all(&all, &no_room, lang, until) else {
                let last = all.pop().filter(|last| last.fact.id != *id)?;
                no_room.push(&last.fact.id);
                continue;
            };
            if change.fact.state == State::Clear && next.is_waiting(id) {
                // Nothing of it is in the record yet.
                let mut waiting: Vec<Waiting> = self.waiting.iter().filter(|one| one.id != *id).cloned().collect();
                waiting.push(Waiting { id: id.clone(), change: Some(change.clone()) });
                return Some(Err(Shape { waiting, ..self.clone() }));
            }
            if let Some(k) = all.iter().position(|one| next.is_waiting(&one.fact.id)) {
                waits.push(&all.remove(k).fact.id);
                continue;
            }
            let was_looked_at = |id: &str| all.iter().any(|one| one.fact.id == id) || no_room.contains(&id) || waits.contains(&id);
            let mut free = self.waiting.iter().filter(|one| !next.is_waiting(&one.id) && !was_looked_at(&one.id)).filter_map(|one| one.change.as_ref());
            match free.next() {
                Some(one) => all.push(one),
                None => return Some(Ok(next)),
            }
        }
    }

    /// The line with all of these in it. `no_room`: these are clear by themselves and cannot come in, so they stay what they are.
    fn with_all(&self, all: &[&Change], no_room: &[&str], lang: &str, until: u64) -> Option<Shape> {
        let Shape { mut line, mut asked, .. } = self.clone();
        let before = line.facts.clone();
        let is_clear = |fact: &Fact| self.is_waiting(&fact.id) && !no_room.contains(&fact.id.as_str());
        let mut own: Vec<State> = line.facts.iter().map(|fact| if is_clear(fact) { State::Clear } else { fact.state }).collect();
        for one in all {
            let id = &one.fact.id;
            let k = line.facts.iter().position(|fact| fact.id == *id)?;
            if let Some(q) = asked.iter().position(|question| question.id == *id) {
                let question = asked.remove(q);
                put_words(&mut line, id, &question.words)?;
            }
            let stood = at(&line.shown.text, line.facts[k].in_shown)?.to_string();
            if one.fact.state == State::Ask {
                // A line that is as long as it may be keeps its words. It is a question all the same.
                let _ = facts::both(&one.fact.kind, &one.fact.readings, lang).and_then(|words| put_words(&mut line, id, &words));
                asked.push(Asked { id: id.clone(), words: stood, until });
            } else if let Some(words) = one.words.as_ref().filter(|words| **words != stood) {
                put_words(&mut line, id, words)?;
            }
            let old = &line.facts[k];
            line.facts[k] = Fact { in_shown: old.in_shown, in_translation: old.in_translation, state: old.state, ..one.fact.clone() };
            own[k] = one.fact.state;
            line.shown.corrected |= one.fact.state == State::Clear && is_changed(&one.fact);
            // Our user has read the words and says what they are.
            line.cut &= one.by != By::Tap;
            one.count_ears(&mut line);
        }
        let is_in = |id: &str| all.iter().any(|one| one.fact.id == id);
        for one in self.waiting.iter().filter(|one| !is_in(&one.id)) {
            // What was found for it is no secret: only its value waits.
            if let (Some(change), Some(fact)) = (&one.change, line.facts.iter_mut().find(|fact| fact.id == one.id)) {
                add_votes(fact, &change.fact);
                change.count_ears(&mut line);
            }
        }
        follow_per(&before, &mut line.facts);
        close_ranges(&mut line.facts);
        let kept = |id: &str| self.waiting.iter().find(|one| one.id == id && !is_in(id)).and_then(|one| one.change.clone());
        let waiting = with_partners(&mut line.facts, &own).into_iter().map(|id| Waiting { change: kept(&id), id }).collect();
        Some(Shape { line, asked, waiting })
    }

    /// The words a translation is made from: those of the line without its open questions.
    fn plain_text(&self) -> String {
        Entry::plain_line(&self.line, &self.asked).shown.text
    }
}

impl Keeper {
    // ---- at the end of a line

    /// No second ear is needed, or it did not answer in time: what one ear is enough for is clear.
    pub(super) fn settle_alone(&mut self, i: usize) {
        let entry = &self.lines[i];
        let (Some(work), Some(heard)) = (&entry.work, &entry.line.heard) else { return };
        let line = entry.line.clone();
        let lang = self.lang_of(&line);
        let of_line = HeardLine { text: &heard.text, lang: &lang, start_ms: line.start_ms, end_ms: line.end_ms.unwrap_or(line.start_ms), words: &work.words };
        let alone = facts::alone(&of_line, line.facts.clone());
        let may_still_come = work.ear2 && self.relay == Relay::On;
        let is_enough = |fact: &Fact| !entry.was_cut && alone.iter().any(|one| one.id == fact.id && one.state == State::Clear) && may_be_clear(fact, &line, &lang);
        let own: Vec<State> = line
            .facts
            .iter()
            .map(|fact| match is_enough(fact) {
                true => State::Clear,
                false if may_still_come => State::Held,
                false => State::NotChecked,
            })
            .collect();
        self.settle(i, line, &own);
    }

    fn settle(&mut self, i: usize, mut line: Line, own: &[State]) {
        let changed = line.shown.text != self.lines[i].line.shown.text;
        for fact in &mut line.facts {
            fact.state = State::Held;
        }
        let mut own = own.to_vec();
        let far = self.find_far(i, &line, &mut own);
        // The ears look first at what may turn the whole line. The others keep what was heard, so nothing looks surer than it is.
        let mut open: Vec<usize> = (0..own.len()).filter(|k| matches!(own[*k], State::Held | State::Checking)).collect();
        open.sort_by_key(|k| !is_line_open(&line.facts[*k]));
        for k in open.into_iter().skip(MOST_OPEN) {
            own[k] = State::NotChecked;
        }
        let waiting = with_partners(&mut line.facts, &own);
        note_missing(&mut line);
        self.translate_settled(i, &mut line, changed);
        let until = self.now.steady_ms + limit::CHECKING;
        let entry = &mut self.lines[i];
        entry.phase = Phase::Settled;
        entry.waiting = waiting.into_iter().map(|id| Waiting { id, change: None }).collect();
        let doubts: Vec<String> = line.facts.iter().filter(|fact| fact.state == State::Checking).map(|fact| fact.id.clone()).collect();
        if let Some(work) = &mut entry.work {
            work.words = Vec::new();
            work.doubts = doubts.iter().map(|id| Open { id: id.clone(), until, before: State::Held, readings: 0 }).collect();
        }
        self.send_line(i, "line.settled", line, About { changed: Some(changed), ..About::default() });
        // The relay listens again at once: this is its first try.
        for id in doubts {
            if let Some(fact) = self.lines[i].fact(&id).cloned() {
                self.put(i, &Change::new(Fact { tries: Some(1), ..fact }, State::Checking, By::Ears), None);
            }
        }
        self.ask_far(i, far);
        self.look_again_after(i);
        self.ask_after_settled(i, changed);
        self.answered(i);
        self.look_again_at(i);
    }

    /// Ear 2 has answered for a finished line.
    pub(super) fn ear2(&mut self, settled: Settled) {
        let Some(&i) = self.by_id.get(&settled.line_id) else {
            self.counts.late += 1;
            return;
        };
        let entry = &self.lines[i];
        if matches!(entry.phase, Phase::Speaking | Phase::Gone) {
            self.counts.late += 1;
            return;
        }
        if entry.line.heard.as_ref().is_none_or(|heard| heard.text != settled.made_from) {
            self.counts.old_text += 1;
            return;
        }
        if entry.phase == Phase::Final {
            if let Some((line, own, is_unsure)) = self.heard_twice(i, &settled) {
                self.lines[i].is_unsure |= is_unsure;
                self.settle(i, line, &own);
            } else {
                self.counts.unreadable += 1;
                self.settle_alone(i);
                self.late_ear2(i, settled);
            }
        } else {
            self.late_ear2(i, settled);
        }
        if let Some(work) = &mut self.lines[i].work {
            work.ear2 = false;
        }
    }

    /// The line as both ears heard it, what each fact is by itself, and whether a "not" or a yes that only ear 2 heard has no place in
    /// it. `None`: the answer does not fit this line.
    fn heard_twice(&self, i: usize, settled: &Settled) -> Option<(Line, Vec<State>, bool)> {
        let entry = &self.lines[i];
        let mut line = entry.line.clone();
        let text = &settled.shown.text;
        let is_ear2s = settled.shown.from == Ear::Ear2;
        let lang = self.lang_of(&line);
        if settled.facts.len() > MOST_FACTS || text.is_empty() || tidy(text) != *text || units(text) > MOST_UNITS || (!is_ear2s && !settled.shown.names && *text != line.heard.as_ref()?.text) {
            return None;
        }
        let mut found = Vec::with_capacity(settled.facts.len());
        let mut is_unsure = false;
        let is_gone = |old: &Fact| settled.facts.iter().all(|fact| fact.id != old.id);
        for fact in named(settled.facts.clone()) {
            let old = entry.fact(&fact.id);
            if old.is_none() && !fact.id.starts_with('#') {
                return None;
            }
            // "200 and 50 dirhams", and ear 2 heard 250: these two were the pieces of one number. It has both places, and what the
            // pieces said is no reading of it.
            let old = old.filter(|_| !entry.line.facts.iter().any(|piece| is_gone(piece) && is_piece(piece, &fact)));
            // A new fact that cannot be used is left out. One the readers know already has to stay.
            let turns = may_turn(&fact, old);
            match mend(fact, old, &line, text, &lang) {
                Some(fact) => found.push(fact),
                None if old.is_some() => return None,
                None => is_unsure |= turns,
            }
        }
        found.sort_by_key(|fact| fact.in_shown);
        let is_apart = found.windows(2).all(|two| two[0].in_shown[1] <= two[1].in_shown[0]);
        let is_whole = entry.line.facts.iter().all(|old| found.iter().any(|fact| fact.id == old.id || is_piece(old, fact)));
        if !is_apart || !is_whole || (is_ear2s && found.iter().any(|fact| fact.state == State::Checking)) {
            return None;
        }
        let mut next = entry.highest;
        let ids: Vec<String> = found
            .iter()
            .map(|fact| {
                if fact.id.starts_with('#') {
                    next += 1;
                    format!("{}/f{next}", line.id)
                } else {
                    fact.id.clone()
                }
            })
            .collect();
        name_facts(&mut found, &ids);
        let own: Vec<State> = found
            .iter()
            .map(|fact| match fact.state {
                State::Clear if fact.readings.len() == 1 && entry.was_cut => State::NotChecked,
                State::Clear if fact.readings.len() == 1 && !has_bad_sound(&line) => State::Clear,
                State::Checking if fact.readings.len() > 1 => State::Checking,
                _ => State::Held,
            })
            .collect();
        line.shown = Shown { stable: None, corrected: false, ..settled.shown.clone() };
        for (fact, own) in found.iter_mut().zip(&own) {
            fact.tries = Some(0);
            if *own != State::Clear {
                *fact = as_it_stands(fact.clone(), standing(&line, fact));
            }
        }
        line.ears = settled.ears.max(if settled.ear2.is_some() { 2 } else { 1 });
        line.ear2.clone_from(&settled.ear2);
        line.facts = found;
        Some((line, own, is_unsure))
    }

    /// The line is settled already: its words stay, but another value still opens a doubt, until 6 s after its end.
    fn late_ear2(&mut self, i: usize, settled: Settled) {
        let ended_at = self.ended(i);
        let is_over = self.now.steady_ms > ended_at + limit::HELD;
        self.counts.late += u64::from(is_over);
        let heard_by = Some((settled.ears.max(2), settled.ear2));
        let facts = named(settled.facts);
        let ids: Vec<String> = facts.iter().map(|fact| fact.id.clone()).collect();
        for fact in facts {
            if !is_over && self.heard_as_one(i, &fact, &ids, &heard_by) {
                continue;
            }
            let old = self.lines[i].fact(&fact.id);
            // A new one that is clear stands in the words of the line: ear 1 heard it too.
            let turns = (old.is_some() || fact.state != State::Clear) && may_turn(&fact, old);
            if !is_over {
                self.take_or_doubt(i, turns, |keeper| keeper.late_fact(i, fact, heard_by.clone()));
            } else if turns {
                self.doubt_line(i);
            }
        }
    }

    /// "5000 and 600 dirhams" were two numbers of this line until the late ear heard 5,600: now they are one, on the words of both. Only
    /// while the pieces are `held`, so nobody has used one. A price with a word that ear 1 was not sure of, and one on a line with bad
    /// sound, waits for its quiet check as one number too. When ear 2 wrote pieces as well, or when they may be a range, the two become one
    /// question. `ids`: the facts that ear 2's answer still has. True when it is done.
    fn heard_as_one(&mut self, i: usize, fact: &Fact, ids: &[String], heard_by: &Option<(u32, Option<Ear2>)>) -> bool {
        let line = &self.lines[i].line;
        let is_of_it = |old: &&Fact| old.id == fact.id || (is_piece(old, fact) && !ids.contains(&old.id));
        let pieces: Vec<&Fact> = line.facts.iter().filter(is_of_it).collect();
        let is_free = |old: &Fact| old.state == State::Held && old.range.as_ref().is_none_or(|range| pieces.iter().any(|one| one.id == range.with));
        let is_question = fact.state == State::Checking && fact.readings.len() == 2;
        if pieces.len() < 2 || !(is_question || fact.readings.len() == 1) || !pieces.iter().all(|old| is_free(old)) {
            return false;
        }
        // What stands in the line has the value of its last piece.
        let stands = pieces.iter().max_by_key(|old| old.in_shown).and_then(|last| last.value.clone());
        let place = fact.in_heard.and_then(|place| in_shown(line, place));
        let whole = place.and_then(|in_shown| mend(Fact { in_shown, ..fact.clone() }, None, line, &line.shown.text, &self.lang_of(line)));
        let by_two = |whole: &Fact| whole.ears.unwrap_or(1) >= 2 && matches!(whole.state, State::Clear | State::Held);
        let Some(mut whole) = whole.filter(|whole| is_question || by_two(whole)) else { return false };
        if is_question {
            // The words of a settled line stay, so the reading that stands there is the first one. Its button has these words, but never those of
            // another number: "40,000 ريال", where "8 و40,000 ريال" stands.
            let k = whole.readings.iter().position(|reading| reading.value == stands);
            if let Some((k, words)) = k.zip(at(&line.shown.text, whole.in_shown)) {
                if !self.is_last_piece(i, &whole.readings[k]) {
                    words.clone_into(&mut whole.readings[k].text);
                }
                whole.readings.swap(0, k);
            }
            whole = with_reading(&whole, 0).unwrap_or(whole);
        }
        let is_bad = has_bad_sound(line) && !is_question;
        if is_bad {
            // Nobody could hear this line well, and only one ear wrote the number whole. Without another one nobody uses it.
            whole.ears = Some(1);
            whole.readings[0].ears = 1;
        }
        let of_it: Vec<String> = pieces.iter().map(|old| old.id.clone()).collect();
        let id = of_it.iter().find(|id| **id == fact.id).unwrap_or(&of_it[0]).clone();
        let waits = is_bad || whole.state == State::Held;
        let whole = Fact { id, tries: Some(0), ..whole };
        let facts = &mut self.lines[i].line.facts;
        let first = facts.iter().position(|old| of_it.contains(&old.id)).unwrap_or(0);
        facts.retain(|old| !of_it.contains(&old.id));
        let held = Fact { state: State::Held, ..whole.clone() };
        facts.insert(first, held.clone());
        if is_question {
            self.doubt(i, &held, Change { heard_by: heard_by.clone(), ..Change::new(whole, State::Checking, By::Ears) });
            return true;
        }
        let change = Change { heard_by: heard_by.clone(), ..Change::new(whole, State::Clear, By::Ear2) };
        if !waits {
            self.change(i, change);
        } else if let Some(work) = &mut self.lines[i].work {
            // When its quiet check does not come, two ears are enough.
            work.agreed.push(change);
        }
        true
    }

    /// One fact as ear 2 heard it, when the line is settled already.
    fn late_fact(&mut self, i: usize, fact: Fact, heard_by: Option<(u32, Option<Ear2>)>) {
        let entry = &self.lines[i];
        let (wanted, line) = (fact.state, &entry.line);
        let Some(old) = entry.fact(&fact.id).cloned() else {
            match wanted {
                State::Checking if fact.id.starts_with('#') => match self.known_since(i, &fact) {
                    Some(id) => self.late_fact(i, Fact { id, ..fact }, heard_by),
                    None => self.new_doubt(i, fact, heard_by),
                },
                State::Clear => {}
                _ => self.counts.unreadable += 1,
            }
            return;
        };
        let Some(fact) = mend(Fact { in_shown: old.in_shown, ..fact }, Some(&old), line, &line.shown.text, &self.lang_of(line)) else {
            self.counts.unreadable += 1;
            return;
        };
        let is_new = fact.readings.len() > old.readings.len();
        let is_bad = has_bad_sound(line);
        match (old.state, wanted) {
            (State::Held, State::Clear) if fact.state == State::Clear && !is_new && !is_bad => {
                self.change(i, Change { heard_by, ..Change::new(fact, State::Clear, By::Ear2) });
            }
            (State::Held | State::Clear | State::Checking, State::Checking) if is_new => {
                self.doubt(i, &old, Change { heard_by, ..Change::new(fact, State::Checking, By::Ears) });
            }
            // Both ears agree, but the word waits for its quiet check, or all of a line with bad sound does. When that does not come, two
            // ears are enough.
            (State::Held, State::Held | State::Clear) if !is_new && (wanted == State::Held || is_bad) => {
                if let Some(work) = &mut self.lines[i].work {
                    work.agreed.push(Change { heard_by, ..Change::new(fact, State::Clear, By::Ear2) });
                }
            }
            _ if is_new || may_turn(&fact, Some(&old)) => self.counts.late += 1,
            _ => {}
        }
    }

    /// Ear 1 wrote no number there, and an ear that came earlier has put one into the line since: what the next one hears at the same words is news about
    /// that one, not a new fact.
    fn known_since(&self, i: usize, fact: &Fact) -> Option<String> {
        let counts = |fact: &Fact| fact.readings.iter().any(|reading| reading.value.as_ref().is_some_and(serde_json::Value::is_number));
        let nobody_said = |fact: &Fact| fact.readings.first().is_some_and(|reading| reading.value.as_ref().is_some_and(serde_json::Value::is_null));
        let is_it = |other: &&Fact| other.in_heard.zip(fact.in_heard).is_some_and(|(known, new)| overlap(known, new));
        let mut there = self.lines[i].line.facts.iter().filter(is_it);
        let (one, more) = (there.next()?, there.next());
        (more.is_none() && [one, fact].into_iter().all(|fact| counts(fact) && nobody_said(fact))).then(|| one.id.clone())
    }

    /// Takes news into the line. When it cannot be used and may turn the line, the line is not as sure any more as it looks.
    fn take_or_doubt(&mut self, i: usize, turns: bool, take: impl FnOnce(&mut Self)) {
        let lost = self.counts.lost();
        take(self);
        if turns && self.counts.lost() > lost {
            self.doubt_line(i);
        }
    }

    /// Nobody could hear this line, or one fact of it, again. So nobody waits for it, and nothing gets a red line because of it.
    pub(super) fn not_heard_again(&mut self, said: &NotHeardAgain) {
        let Some(&i) = self.by_id.get(&said.line_id) else {
            self.counts.late += 1;
            return;
        };
        let entry = &mut self.lines[i];
        if let Some(id) = &said.fact_id {
            let is_open = entry.phase == Phase::Settled && entry.fact(id).is_some_and(|fact| fact.state == State::Checking);
            if !is_open || said.round.is_some_and(|round| round < entry.round(id)) {
                self.counts.late += 1;
                return;
            }
            self.counts.not_heard_again += 1;
            self.end_try(i, id, false);
            return;
        }
        let is_awaited = entry.work.as_mut().is_some_and(|work| std::mem::take(&mut work.ear2));
        let is_open = entry.phase == Phase::Settled && entry.line.facts.iter().any(|fact| matches!(fact.state, State::Held | State::Checking));
        if !is_awaited && !is_open {
            self.counts.late += 1;
            return;
        }
        self.counts.not_heard_again += 1;
        if self.lines[i].phase == Phase::Final {
            self.settle_alone(i);
        } else {
            self.end_line(i);
        }
    }

    // ---- doubts

    /// News from the relay about one fact.
    pub(super) fn news(&mut self, news: FactNews) {
        let Some(&i) = self.by_id.get(&news.line_id).filter(|i| matches!(self.lines[**i].phase, Phase::Final | Phase::Settled)) else {
            self.counts.late += 1;
            return;
        };
        let (entry, id) = (&self.lines[i], &news.fact.id);
        // What an older round found says nothing about a fact that our user has chosen since.
        let is_over = news.round < entry.round(id) && entry.picked.contains(id);
        let turns = !is_over && may_turn(&news.fact, entry.fact(id));
        self.take_or_doubt(i, turns, |keeper| keeper.news_of(i, news, turns));
    }

    fn news_of(&mut self, i: usize, news: FactNews, turns: bool) {
        let entry = &self.lines[i];
        if entry.phase != Phase::Settled {
            self.counts.late += 1;
            return;
        }
        let line = &entry.line;
        if news.fact.id.is_empty() {
            let Some(fact) = self.in_present_text(i, &news.made_from, news.fact) else {
                self.counts.old_text += 1;
                return;
            };
            self.new_doubt(i, Fact { id: "#0".to_string(), ..fact }, None);
            return;
        }
        let Some(old) = entry.fact(&news.fact.id).cloned() else {
            self.counts.unreadable += 1;
            return;
        };
        // An older round ends nothing that began after it, but a "not" that it heard was heard.
        let is_older = news.round < entry.round(&old.id);
        if is_older && !(turns && old.state == State::Checking) {
            self.counts.late += 1;
            return;
        }
        if at(&news.made_from, news.fact.in_shown) != at(&line.shown.text, old.in_shown) {
            self.counts.old_text += 1;
            return;
        }
        let wanted = if is_older { State::Checking } else { news.fact.state };
        // "4000" is the same as "4000 riyals" and as "4000 dollars". When a question has the coin, its own words are the readings.
        let plain = |one: &Reading| Fact { kind: one.kind.clone().unwrap_or_else(|| old.kind.clone()), value: one.value.clone(), unit: one.unit.clone(), also: Vec::new(), ..old.clone() };
        let is_with_coin = |bare: &Reading, own: &Reading| bare.unit.is_none() && own.unit.is_some() && facts::same(&plain(bare), &plain(own));
        let has_coin = matches!((&old.readings[..], &news.fact.readings[..]), ([bare], [one, two]) if is_with_coin(bare, one) && !(one.unit == two.unit && is_with_coin(bare, two)));
        let known = Fact { readings: if has_coin { Vec::new() } else { old.readings.clone() }, ..old.clone() };
        let Some(mut fact) = mend(Fact { in_shown: old.in_shown, ..news.fact }, Some(&known), line, &line.shown.text, &self.lang_of(line)) else {
            self.counts.unreadable += 1;
            return;
        };
        if is_older {
            fact.tries = old.tries;
        }
        let mine = reading_of(&fact);
        let is_odd = fact.state == State::Clear
            && (mine == self.standing(i, &old.id) && self.is_odd(i, &old.id) || mine.is_some_and(|k| facts::in_pieces(&fact.kind, &fact.readings[k]) || self.is_last_piece(i, &fact.readings[k])) || facts::or_a_thousandth(&fact));
        if is_odd {
            fact.state = State::Held;
        }
        match (old.state, wanted) {
            // The quiet check is over, and it has heard the same words.
            (State::Held, State::Clear) if is_odd => self.end_held(i, &old.id),
            // Not checked: the line got no second ear, and only the relay knows that the number may be another one all the same.
            (State::Held | State::Clear | State::Checking | State::NotChecked, State::Checking) => {
                let by = if news.by == By::User { By::User } else { By::Ears };
                self.doubt(i, &old, Change::new(fact, State::Checking, by));
            }
            (State::Checking, State::Clear) if entry.picked.contains(&old.id) && reading_of(&fact) != self.standing(i, &old.id) => {
                // Somebody has chosen already, so another value is a question again and never changes it silently.
                self.record_readings(i, &old, fact);
                self.give_up(i, &old.id);
            }
            (State::Held | State::Checking, State::Clear) if fact.state == State::Clear => {
                fact.tries = old.tries;
                // Only our user and the one who said it can close a question, so nobody else can say that they did.
                let by = if news.by == By::ListenAgain || old.state == State::Checking { By::ListenAgain } else { By::Ear2 };
                let words = self.words_for(i, &fact, news.words);
                // Who listened again is one engine a try, and one for a quiet check. Whoever else heard the value has heard the whole
                // line, also when that never came here. The tries start again when our user asks, so then they say nothing.
                let known = self.lines[i].work.as_ref().and_then(|work| work.agreed.iter().find(|one| one.fact.id == old.id)?.heard_by.clone());
                let again = fact.tries.unwrap_or(0).max(u32::from(by == By::ListenAgain));
                let others = fact.ears.unwrap_or(1).saturating_sub(again);
                let heard_by = (news.round == 1).then(|| known.map_or((others, None), |(ears, ear2)| (ears.max(others), ear2)));
                self.change(i, Change { words, heard_by, ..Change::new(fact, State::Clear, by) });
            }
            // Also when it is called clear and too few ears have heard it: then only our user knows.
            (State::Checking, State::Clear | State::Ask | State::Unsure) => {
                self.record_readings(i, &old, fact);
                self.give_up(i, &old.id);
            }
            // Nobody has to look at a grey word before its end, so what was found comes with the end.
            (State::Held, State::Unsure) if fact.kind == "word" && fact.readings.len() > 1 => {
                self.forget_pending(i, &old.id);
                let fact = self.in_doubt(i, fact);
                self.leave(i, Fact { state: State::Held, tries: old.tries, ..fact });
            }
            (State::Held, State::Unsure) if fact.readings.len() > 1 => {
                self.doubt(i, &old, Change::new(fact, State::Checking, By::Ears));
                self.give_up(i, &old.id);
            }
            (State::Held, State::Unsure) => self.end_held(i, &old.id),
            (State::Held, State::Clear) if fact.readings.len() > 1 => {
                self.doubt(i, &old, Change::new(fact, State::Checking, By::Ears));
                self.give_up(i, &old.id);
            }
            (State::Held, State::NotChecked) => self.end_held(i, &old.id),
            // The quiet check has begun. Only what it hears can make the fact clear now, also when its answer never comes.
            (State::Held, State::Held) if news.by == By::ListenAgain => {
                if let Some(work) = self.lines[i].work.as_mut().filter(|work| !work.asked.contains(&old.id)) {
                    work.asked.push(old.id);
                }
            }
            _ => self.counts.late += 1,
        }
    }

    /// The words that belong to a value. `None`: they stand there already.
    fn words_for(&self, i: usize, fact: &Fact, given: Option<String>) -> Option<String> {
        let k = reading_of(fact)?;
        if given.is_none() && self.standing(i, &fact.id) == Some(k) {
            return None;
        }
        let own = &fact.readings.get(k)?.text;
        if is_said(fact) || given.as_deref().is_some_and(|words| !words.trim().is_empty()) {
            // An ear that listened again writes a coin and a "not" in its own way too. Of words that do not say the whole value ("715
            // reels") the screen takes none.
            let lang = self.lang_of(&self.lines[i].line);
            let given = given.map(|words| facts::as_shown(&words, own, &lang, &self.names)).filter(|words| !is_said(fact) || facts::says_all(words, &lang, fact));
            return Some(given.unwrap_or_else(|| own.clone()));
        }
        // Nobody said it, so its words go. The word beside them may stand in its place too: "a month first" becomes "first".
        let entry = &self.lines[i];
        let plain = Entry::plain_line(&entry.line, &entry.asked);
        let stands = plain.facts.iter().find(|one| one.id == fact.id).and_then(|one| at(&plain.shown.text, one.in_shown)).unwrap_or_default();
        let is_beside = !fact.readings.iter().enumerate().any(|(other, reading)| other != k && reading.text == *own)
            && [stands.strip_prefix(own.as_str()), stands.strip_suffix(own.as_str())].iter().flatten().any(|rest| rest.starts_with(' ') || rest.ends_with(' '));
        Some(if is_beside { own.clone() } else { String::new() })
    }

    /// Whether the words of a fact are no value that anybody says ("8-1000 riyals"). Hearing alone never makes it clear, however
    /// many ears write it so.
    fn is_odd(&self, i: usize, fact_id: &str) -> bool {
        let entry = &self.lines[i];
        let plain = Entry::plain_line(&entry.line, &entry.asked);
        let lang = self.lang_of(&plain);
        plain.facts.iter().any(|fact| fact.id == fact_id && facts::nobody_says(&plain.shown.text, &lang, fact.in_shown))
    }

    /// Whether ear 1 wrote this reading only as the last piece of a larger number.
    fn is_last_piece(&self, i: usize, reading: &Reading) -> bool {
        let line = &self.lines[i].line;
        let heard = line.heard.as_ref().map_or("", |heard| heard.text.as_str());
        reading.value.as_ref().is_some_and(|value| facts::is_last_piece(heard, &self.lang_of(line), value))
    }

    /// Which reading of a fact stands in the text of the line now (without its question).
    fn standing(&self, i: usize, fact_id: &str) -> Option<usize> {
        let entry = &self.lines[i];
        let plain = Entry::plain_line(&entry.line, &entry.asked);
        plain.facts.iter().find(|fact| fact.id == fact_id).and_then(|fact| standing(&plain, fact))
    }

    /// A fact is in doubt, or its next try starts.
    fn doubt(&mut self, i: usize, old: &Fact, mut change: Change) {
        let line = &self.lines[i].line;
        let is_late = self.now.steady_ms > self.ended(i) + limit::HELD;
        let is_open = matches!(old.state, State::Held | State::Checking);
        // What may turn the line always finds a place.
        let is_full = room_for_doubts(line) == 0 && !may_turn(&change.fact, Some(old));
        if !is_open && (is_full || (change.by == By::Ears && is_late)) {
            self.counts.late += 1;
            return;
        }
        change.fact = self.in_doubt(i, change.fact);
        let (tried, now) = (old.tries.unwrap_or(0), change.fact.tries.unwrap_or(0));
        change.fact.tries = Some(match old.state {
            State::Checking => now.clamp(tried, tried + 1),
            _ if change.by == By::User => 1,
            _ => tried + 1,
        });
        change.fact.tries = change.fact.tries.map(|tries| tries.min(3));
        let is_same = Fact { state: State::Checking, ..change.fact.clone() } == *old;
        if old.state == State::Checking && is_same {
            return;
        }
        self.forget_pending(i, &old.id);
        self.put(i, &change, None);
    }

    /// News about a fact in doubt as its record may hold them, with the value that stands in the text. The doubt remembers
    /// when somebody heard another one.
    fn in_doubt(&mut self, i: usize, fact: Fact) -> Fact {
        let stands = self.standing(i, &fact.id);
        if reading_of(&fact) != stands
            && let Some(doubt) = self.lines[i].work.as_mut().and_then(|work| work.doubts.iter_mut().find(|doubt| doubt.id == fact.id))
        {
            doubt.before = State::Held;
        }
        as_it_stands(fact, stands)
    }

    /// Something only a later ear heard, for example a "not". It comes into the record as a doubt.
    fn new_doubt(&mut self, i: usize, fact: Fact, heard_by: Option<(u32, Option<Ear2>)>) {
        let entry = &self.lines[i];
        let line = &entry.line;
        let is_late = self.now.steady_ms > self.ended(i) + limit::HELD;
        let has_room = has_room_for_a_fact(line) || (line.facts.len() < MOST_FACTS && may_turn(&fact, None));
        if is_late || !has_room {
            self.counts.late += 1;
            return;
        }
        // A fact of the line is about these words already. Repaired, it has other words now, and the same ones may stand further on.
        if line.facts.iter().any(|other| other.in_heard.zip(fact.in_heard).is_some_and(|(known, new)| overlap(known, new))) {
            self.counts.unreadable += 1;
            return;
        }
        let wanted = fact.state;
        let place = fact.in_heard.and_then(|place| in_shown(line, place));
        let Some(mut fact) = place.and_then(|in_shown| mend(Fact { in_shown, ..fact }, None, line, &line.shown.text, &self.lang_of(line))) else {
            self.counts.unreadable += 1;
            return;
        };
        if line.facts.iter().any(|other| overlap(other.in_shown, fact.in_shown)) || (fact.readings.len() < 2 && fact.kind != "word") {
            self.counts.unreadable += 1;
            return;
        }
        let stands = standing(line, &Fact { state: State::Checking, ..fact.clone() });
        fact = as_it_stands(fact, stands);
        fact.range = None;
        fact.id = format!("{}/f{}", line.id, entry.highest + 1);
        fact.tries = Some(fact.tries.unwrap_or(0).max(1));
        let id = fact.id.clone();
        self.put_new(i, Change { heard_by, ..Change::new(fact, State::Checking, By::Ears) });
        if wanted == State::Unsure {
            self.give_up(i, &id);
        }
    }

    /// The relay names a place in the text it worked with. Another fact may have changed since, the words of this one not.
    fn in_present_text(&self, i: usize, made_from: &str, fact: Fact) -> Option<Fact> {
        let line = &self.lines[i].line;
        let place = in_shown(line, fact.in_heard?)?;
        (at(made_from, fact.in_shown)? == at(&line.shown.text, place)?).then_some(Fact { in_shown: place, ..fact })
    }

    /// Readings that came with the end of a doubt.
    fn record_readings(&mut self, i: usize, old: &Fact, fact: Fact) {
        self.forget_pending(i, &old.id);
        let fact = self.in_doubt(i, fact);
        if fact.readings != old.readings {
            self.put(i, &Change::new(Fact { tries: old.tries, ..fact }, State::Checking, By::Ears), None);
        }
    }

    /// Somebody heard a value of a line that was cut. It was the same half, so one value stays "not checked" and two are a question.
    fn heard_half(&mut self, i: usize, change: Change) {
        let Change { fact, heard_by, .. } = change;
        let Some(old) = self.lines[i].fact(&fact.id).cloned() else { return };
        if fact.readings.len() < 2 {
            self.forget_pending(i, &old.id);
            self.put(i, &Change { heard_by, ..Change::new(Fact { tries: old.tries, ..fact }, State::NotChecked, By::Ears) }, None);
            return;
        }
        if old.state == State::Checking {
            self.record_readings(i, &old, fact);
        } else {
            self.doubt(i, &old, Change { heard_by, ..Change::new(fact, State::Checking, By::Ears) });
        }
        self.give_up(i, &old.id);
    }

    /// A fact is clear. When its words change, their translation comes with them, or at most a little later.
    fn change(&mut self, i: usize, change: Change) {
        let entry = &self.lines[i];
        if entry.was_cut && change.by != By::Tap && !entry.picked.contains(&change.fact.id) {
            return self.heard_half(i, change);
        }
        self.forget_pending(i, &change.fact.id);
        let lang = self.lang_of(&self.lines[i].line);
        let shape = self.with_pending(i, &lang);
        let id = change.fact.id.clone();
        let next = match shape.with(&change, &lang, 0) {
            Some(Ok(next)) => next,
            Some(Err(waits)) => {
                self.lines[i].waiting = waits.waiting;
                return;
            }
            None => {
                self.cannot(i, &change);
                return;
            }
        };
        let words = next.plain_text();
        let is_new = words != shape.plain_text();
        if !is_new || !self.is_translated(i) {
            self.put(i, &change, None);
            self.ask_after_change(i);
            return;
        }
        let is_first = self.lines[i].work.as_ref().is_none_or(|work| work.translating.pending.is_none());
        let swapped = if is_first { self.swap(i, &next.line, &next.asked, &id) } else { None };
        if swapped.is_some() || change.by == By::Tap {
            self.put(i, &change, swapped.map(|text| (text, Translator::Ear1)));
            self.ask_after_change(i);
            return;
        }
        let now = self.now.steady_ms;
        let ended_at = self.ended(i);
        let work = self.lines[i].work_from(ended_at);
        let doubt = work.doubts.iter().find(|doubt| doubt.id == id).map(|doubt| doubt.until);
        let until = doubt.unwrap_or(u64::MAX).min(now + limit::TOGETHER);
        work.translating.wait_for(change, words.clone(), until);
        self.track(i);
        self.ask_for_words(i, words);
    }

    /// The line as it will be when everything that waits for its translation is in it.
    fn with_pending(&self, i: usize, lang: &str) -> Shape {
        let entry = &self.lines[i];
        let pending = entry.work.as_ref().and_then(|work| work.translating.pending.as_ref());
        pending.into_iter().flat_map(|pending| &pending.changes).fold(entry.shape(), |shape, change| match shape.with(change, lang, 0) {
            Some(Ok(next)) => next,
            _ => shape,
        })
    }

    /// Something newer is known about a fact that waited for its translation.
    fn forget_pending(&mut self, i: usize, fact_id: &str) {
        let Some(work) = &mut self.lines[i].work else { return };
        let Some(pending) = &mut work.translating.pending else { return };
        let count = pending.changes.len();
        pending.changes.retain(|change| change.fact.id != fact_id);
        if pending.changes.is_empty() {
            work.translating.pending = None;
        } else if pending.changes.len() < count {
            // The others still wait, now for a translation without it.
            let lang = self.lang_of(&self.lines[i].line);
            let words = self.with_pending(i, &lang).plain_text();
            if let Some(pending) = self.lines[i].work.as_mut().and_then(|work| work.translating.pending.as_mut()) {
                pending.made_from.clone_from(&words);
            }
            self.ask_for_words(i, words);
        }
    }

    /// The translation of the changed words is there, or it has taken too long.
    pub(super) fn release(&mut self, i: usize, mut text: Option<(String, Translator)>) {
        let Some(changes) = self.lines[i].work.as_mut().and_then(|work| work.translating.pending.take()).map(|pending| pending.changes) else { return };
        let last = changes.len();
        for (k, change) in changes.iter().enumerate() {
            let text = if k + 1 == last { text.take() } else { None };
            self.put(i, change, text);
        }
        self.ask_after_change(i);
    }

    /// The words of a fact that is clear cannot be put into the line, so it ends without them. Everything else always can.
    fn cannot(&mut self, i: usize, change: &Change) {
        if change.fact.state != State::Clear {
            self.counts.unreadable += 1;
            return;
        }
        let is_nothing_left = change.words.as_deref().is_some_and(|words| words.trim().is_empty());
        let has_one_place = self.lines[i].fact(&change.fact.id).is_some_and(|fact| fact.in_shown == [0, units(&self.lines[i].line.shown.text)]);
        if is_nothing_left && has_one_place {
            // Nobody said the only word of this line.
            self.remove(i, GoneReason::Empty);
            return;
        }
        let id = &change.fact.id;
        self.lines[i].waiting.retain(|one| one.id != *id);
        match self.lines[i].fact(id).map(|fact| fact.state) {
            Some(State::Held) => self.leave_as_it_is(i, id),
            Some(State::Checking) => self.give_up(i, id),
            _ => self.counts.unreadable += 1,
        }
    }

    fn put_new(&mut self, i: usize, change: Change) {
        // The fact comes into the line and into its first message at once.
        let entry = &self.lines[i];
        let mut shape = entry.shape();
        let k = shape.line.facts.iter().take_while(|fact| fact.in_shown < change.fact.in_shown).count();
        shape.line.facts.insert(k, Fact { state: State::Held, ..change.fact.clone() });
        self.put_into(i, &shape, &change, None);
    }

    /// Puts news about one fact into its line and sends it, with everything that changes along with it.
    fn put(&mut self, i: usize, change: &Change, text: Option<(String, Translator)>) {
        let shape = self.lines[i].shape();
        self.put_into(i, &shape, change, text);
    }

    fn put_into(&mut self, i: usize, shape: &Shape, change: &Change, text: Option<(String, Translator)>) {
        let now = self.now.steady_ms;
        let lang = self.lang_of(&self.lines[i].line);
        let Shape { mut line, asked, waiting } = match shape.with(change, &lang, now + ANSWER_MS) {
            Some(Ok(next)) => next,
            Some(Err(waits)) => {
                self.lines[i].waiting = waits.waiting;
                return;
            }
            None => {
                self.cannot(i, change);
                return;
            }
        };
        let id = change.fact.id.clone();
        if let Some(far) = self.far_later(i, &line, &asked, change) {
            self.is_asked_now(i, &id);
            if change.by == By::Answer {
                // The question that stands there goes on, and only a tap ends it now.
                self.lines[i].picked.retain(|one| *one != id);
                return;
            }
            self.put_into(i, shape, &far, text);
            return self.end_as_question(i, &id);
        }
        // What waited for this one would be clear with it, and may be far away too. Then that is asked first, and this one waits for it.
        let later = self.far_beside(i, shape, &line, &asked, change);
        if !later.is_empty() {
            return self.ask_beside(i, later, change, text);
        }
        let Some(k) = line.facts.iter().position(|fact| fact.id == id) else { return };
        if change.fact.state == State::Ask {
            line.facts[k].question = Some(self.question(&line, &change.fact, &lang));
        }
        note_missing(&mut line);
        let ended_at = self.ended(i);
        self.lines[i].work_from(ended_at);
        self.track(i);
        if Entry::plain_line(&line, &asked).shown.text != shape.plain_text() {
            self.translate_changed(i, &mut line, &asked, &id, text);
        } else {
            self.translate_same(i, &mut line, &asked);
        }

        let (kind, about) = match change.fact.state {
            State::Checking => ("fact.checking", About { by: Some(change.by), ..About::default() }),
            State::Clear => ("fact.clear", About { by: Some(change.by), changed: Some(is_changed(&change.fact)), ..About::default() }),
            State::Ask => ("fact.ask", About::default()),
            State::Unsure => ("fact.unsure", About::default()),
            _ => ("fact.not_checked", About::default()),
        };
        self.watch(i, &line);
        let entry = &mut self.lines[i];
        (entry.asked, entry.waiting) = (asked, waiting);
        // Every message of the round that our user began names his command, the one that ends it too (section 7).
        let before = entry.wanted.iter().position(|(fact, _)| *fact == id).map(|k| entry.wanted.remove(k).1);
        let command_id = change.command_id.clone().or(before);
        if let Some(command) = command_id.clone().filter(|_| change.fact.state == State::Checking) {
            entry.wanted.push((id.clone(), command));
        }
        self.send_line(i, kind, line, About { fact_id: Some(id.clone()), command_id, ..about });
        match change.fact.state {
            State::Ask => self.question_card(i, &id),
            // An ear heard another number here now.
            State::Checking => self.look_again_after(i),
            State::Clear => {
                self.look_again_after(i);
                self.answered(i);
            }
            _ => {}
        }
    }

    /// Starts and ends the time limits of the facts for the line as it will be.
    fn watch(&mut self, i: usize, line: &Line) {
        let now = self.now.steady_ms;
        let entry = &mut self.lines[i];
        let before: Vec<(String, State, usize)> = entry.line.facts.iter().map(|fact| (fact.id.clone(), fact.state, fact.readings.len())).collect();
        let was = |id: &str| before.iter().find(|(old, ..)| old == id);
        let Some(work) = &mut entry.work else { return };
        work.doubts.retain(|doubt| line.facts.iter().any(|fact| fact.id == doubt.id && fact.state == State::Checking));
        for fact in &line.facts {
            let old = was(&fact.id).map(|(_, state, _)| *state);
            if fact.state == State::Checking && !work.doubts.iter().any(|doubt| doubt.id == fact.id) {
                let readings = was(&fact.id).map_or(0, |(.., readings)| *readings);
                work.doubts.push(Open { id: fact.id.clone(), until: now + limit::CHECKING, before: old.unwrap_or(State::Held), readings });
            }
            if fact.state != State::Held || old != Some(State::Held) {
                work.held_since.retain(|(id, _)| *id != fact.id);
            }
            if fact.state == State::Held && old != Some(State::Held) {
                work.held_since.push((fact.id.clone(), now));
            }
        }
    }

    fn question(&self, line: &Line, fact: &Fact, lang: &str) -> Question {
        let mine = &self.state.sides.me.lang;
        facts::question(&fact.kind, &fact.readings, lang, mine).unwrap_or_else(|| {
            let words = facts::either(&fact.kind, &fact.readings, lang).unwrap_or_else(|| at(&line.shown.text, fact.in_shown).unwrap_or("?").to_string());
            Question { lang: lang.to_string(), text: words, meaning: None }
        })
    }

    /// Ends what is over its time.
    pub(super) fn end_doubts(&mut self, i: usize) {
        let now = self.now.steady_ms;
        if self.lines[i].phase != Phase::Settled {
            return;
        }
        let Some(work) = self.lines[i].work.as_ref() else { return };
        let over: Vec<String> = work.doubts.iter().filter(|doubt| doubt.until <= now).map(|doubt| doubt.id.clone()).collect();
        for id in over {
            self.end_doubt(i, &id);
        }
        self.end_held_until(i, now);
    }

    /// Ends every fact that is held no longer than until then.
    fn end_held_until(&mut self, i: usize, then: u64) {
        let entry = &self.lines[i];
        let Some(work) = &entry.work else { return };
        let held = entry.line.facts.iter().filter(|fact| fact.state == State::Held && work.held_until(&fact.id) <= then);
        let held: Vec<String> = held.map(|fact| fact.id.clone()).collect();
        for id in held {
            self.end_held(i, &id);
        }
    }

    fn end_doubt(&mut self, i: usize, id: &str) {
        let entry = &self.lines[i];
        let is_open = |entry: &Entry, id: &str| entry.fact(id).is_some_and(|fact| matches!(fact.state, State::Checking | State::Held));
        if entry.fact(id).is_none_or(|fact| fact.state != State::Checking) {
            return;
        }
        if entry.is_pending(id) {
            self.release(i, None);
        } else if entry.waiting.iter().any(|one| one.id == *id) {
            // It is clear and waits for another one, so that one has to end.
            let with = entry.fact(id).map(|fact| partners(fact, &entry.line.facts)).unwrap_or_default();
            for other in with {
                if is_open(&self.lines[i], &other) && !self.lines[i].waiting.iter().any(|one| one.id == other) {
                    self.give_up(i, &other);
                }
            }
        }
        if self.lines[i].fact(id).is_some_and(|fact| fact.state == State::Checking) {
            self.give_up(i, id);
        }
    }

    /// Nobody found out more about a fact in doubt.
    fn give_up(&mut self, i: usize, id: &str) {
        self.end_try(i, id, true);
    }

    /// The same, or nobody listened at all: `was_heard`.
    fn end_try(&mut self, i: usize, id: &str, was_heard: bool) {
        let entry = &mut self.lines[i];
        let Some(mut fact) = entry.fact(id).cloned() else { return };
        if fact.state == State::Held {
            return self.end_held(i, id);
        }
        let round = entry.round(id);
        entry.next_round(id);
        // It may be clear by itself, and what it waited for never was.
        let found = entry.waiting.iter().position(|one| one.id == *id).and_then(|k| entry.waiting.remove(k).change);
        if let Some(found) = &found {
            add_votes(&mut fact, &found.fact);
        }
        let before = entry.work.as_ref().and_then(|work| work.doubts.iter().find(|doubt| doubt.id == *id)).map(|doubt| (doubt.before, doubt.readings));
        if self.relay == Relay::On && was_heard {
            let line_id = self.lines[i].line.id.clone();
            self.hand_out(Job::StopListening { line_id, fact_id: id.to_string(), round });
        }
        let is_as_before = before.is_some_and(|(state, readings)| state == State::Clear && readings == fact.readings.len());
        let was_unsure = before.is_some_and(|(state, _)| state == State::Unsure);
        let state = match fact.kind.as_str() {
            _ if is_as_before && may_stay_clear(&fact) => State::Clear,
            // A word that only our user doubted gets no red line for good because its sound is gone.
            "word" if !was_heard && !was_unsure && fact.readings.len() == 1 => State::NotChecked,
            "word" => State::Unsure,
            _ if fact.readings.len() > 1 => State::Ask,
            // Our user asked, and nobody heard more than the first time.
            _ => State::NotChecked,
        };
        let heard_by = found.and_then(|found| found.heard_by);
        let with = partners(&fact, &self.lines[i].line.facts);
        self.put(i, &Change { heard_by, ..Change::new(fact, state, By::ListenAgain) }, None);
        // It is clear again by itself, and only our user can answer what it waits for.
        let entry = &self.lines[i];
        let is_in = |id: &str, states: &[State]| entry.fact(id).is_some_and(|fact| states.contains(&fact.state));
        if is_in(id, &[State::Checking]) && !with.iter().any(|id| is_in(id, &[State::Held, State::Checking])) {
            self.leave_as_it_is(i, id);
        }
    }

    fn leave_as_it_is(&mut self, i: usize, id: &str) {
        if let Some(fact) = self.lines[i].fact(id).cloned() {
            self.leave(i, fact);
        }
    }

    /// A fact ends without being clear: it cannot wait any longer, for an ear or for the one beside it.
    fn leave(&mut self, i: usize, fact: Fact) {
        let (entry, id) = (&mut self.lines[i], fact.id.clone());
        let state = match (fact.readings.len() > 1, fact.kind.as_str(), fact.state) {
            (true, "word", _) => State::Unsure,
            (true, _, State::Checking) => State::Ask,
            _ => State::NotChecked,
        };
        // What waits goes on waiting: when our user answers the one beside it, both are clear. Only a question needs its own answer.
        let waiting = std::mem::take(&mut entry.waiting);
        self.put(i, &Change::new(fact, state, By::Ears), None);
        let entry = &mut self.lines[i];
        for one in waiting.into_iter().filter(|one| one.id != id || state != State::Ask) {
            if !entry.waiting.iter().any(|other| other.id == one.id) && entry.fact(&one.id).is_some_and(|fact| fact.state != State::Clear) {
                entry.waiting.push(one);
            }
        }
    }

    /// Nobody said more about a fact in time: it ends by what was heard so far.
    fn end_held(&mut self, i: usize, id: &str) {
        if self.lines[i].is_pending(id) {
            // An ear has said it, and only the translation of its words is not there yet.
            self.release(i, None);
        }
        let entry = &mut self.lines[i];
        let Some(fact) = entry.fact(id).filter(|fact| fact.state == State::Held).cloned() else { return };
        // What waits for the one beside it comes in now, or never does by itself.
        let waits = entry.waiting.iter().position(|one| one.id == *id).map(|k| entry.waiting.remove(k));
        let agreed = entry.work.as_ref().and_then(|work| work.agreed.iter().find(|one| one.fact.id == *id)).cloned();
        let heard_by = agreed.as_ref().and_then(|one| one.heard_by.clone());
        let best = Fact { in_shown: fact.in_shown, ..agreed.map_or(fact, |one| one.fact) };
        let is_asked = entry.work.as_ref().is_some_and(|work| work.asked.iter().any(|one| one == id));
        let is_clear = waits.is_some() || (!is_asked && !entry.was_cut && best.ears.unwrap_or(1) >= 2 && may_stay_clear(&best) && best.readings.len() == 1);
        let by_two = || (is_clear && !self.is_odd(i, id)).then(|| Change { heard_by, ..Change::new(best, State::Clear, By::Ear2) });
        if let Some(change) = waits.and_then(|one| one.change).or_else(by_two) {
            self.put(i, &change, None);
        }
        if self.lines[i].fact(id).is_some_and(|fact| fact.state == State::Held) {
            self.leave_as_it_is(i, id);
        }
    }

    /// Nobody listens to this line any more.
    pub(super) fn stop_doubts(&mut self, i: usize) {
        let entry = &self.lines[i];
        let open: Vec<String> = entry.work.iter().flat_map(|work| &work.doubts).map(|doubt| doubt.id.clone()).collect();
        for fact_id in open {
            let round = self.lines[i].round(&fact_id);
            let line_id = self.lines[i].line.id.clone();
            self.hand_out(Job::StopListening { line_id, fact_id, round });
        }
    }

    /// Ends everything that is in doubt in a settled line, by what was heard so far.
    fn end_line(&mut self, i: usize) {
        let open: Vec<String> = self.lines[i].work.iter().flat_map(|work| &work.doubts).map(|doubt| doubt.id.clone()).collect();
        for id in open {
            self.end_doubt(i, &id);
        }
        self.end_held_until(i, u64::MAX);
    }

    /// Ends everything that is open in every line. `for_good`: the call is over, also for the translations.
    pub(super) fn end_open(&mut self, for_good: bool) {
        for i in self.open.clone() {
            if self.lines[i].phase == Phase::Final && for_good {
                self.settle_alone(i);
            }
            if self.lines[i].phase != Phase::Settled {
                continue;
            }
            self.release(i, None);
            self.end_line(i);
            if for_good {
                // Nobody is asked any more.
                let relay = std::mem::replace(&mut self.relay, crate::input::Relay::Away);
                self.leave_every(i);
                self.relay = relay;
                self.settle_translation(i, true);
            }
        }
    }

    // ---- questions

    /// A line of this side is settled, or something in it is clear: does it answer an open question?
    fn answered(&mut self, i: usize) {
        // "Fifty" may be "not fifty" as long as something may turn the line.
        if self.may_be_turned(i) {
            return;
        }
        for (k, id) in self.open_before(i, &self.lines[i].line) {
            let answer = &self.lines[i].line;
            let clear: Vec<Fact> = answer.facts.iter().filter(|fact| fact.state == State::Clear).cloned().collect();
            if let Some(reading) = self.answer_to(k, &id, i, answer, clear) {
                self.pick(k, &id, reading, By::Answer);
            }
        }
    }

    /// The open questions that line `i` may answer, and their lines. `answer`: the line as it is, or as it will settle.
    fn open_before(&self, i: usize, answer: &Line) -> Vec<(usize, String)> {
        let now = self.now.steady_ms;
        if answer.echo || !is_used(answer) || answer.ears < 2 {
            return Vec::new();
        }
        let (side, n) = (answer.side, answer.n);
        let first = self.lines[..i].iter().rposition(|entry| entry.line.side == side && entry.line.n + ANSWER_LINES < n).map_or(0, |i| i + 1);
        // What was cut off is not said again by one of its words.
        (first..i)
            .filter(|k| self.lines[*k].line.side == side && !self.lines[*k].was_cut)
            .flat_map(|k| self.lines[k].asked.iter().filter(|question| question.until > now).map(move |question| (k, question.id.clone())))
            .collect()
    }

    /// Which reading of question `id` in line `k` line `i` says again. `clear`: its clear facts.
    fn answer_to(&self, k: usize, id: &str, i: usize, answer: &Line, mut clear: Vec<Fact>) -> Option<usize> {
        let fact = self.lines[k].fact(id).filter(|fact| fact.state == State::Ask)?;
        clear.retain(|fact| is_said(fact) && fact.ears.unwrap_or(1) >= 2);
        let reading = facts::answers(fact, &answer.shown.text, &self.lang_of(answer), &clear, &self.names)?;
        (!self.is_no_answer(k, i) && !facts::is_ten_times_question(fact)).then_some(reading)
    }

    /// One of the readings is the right one: our user tapped it, or the one who said it said it again.
    pub(super) fn pick(&mut self, i: usize, id: &str, k: usize, by: By) {
        let entry = &self.lines[i];
        // In a line that was cut nobody else can say that a value is right, so a tap counts there on every one that is open.
        let can_be_picked = |fact: &&Fact| matches!(fact.state, State::Ask | State::Checking | State::Held) || (entry.was_cut && fact.state == State::NotChecked);
        let Some(fact) = entry.fact(id).filter(can_be_picked) else {
            self.counts.late += 1;
            return;
        };
        let was_checked = fact.state == State::Checking;
        let Some(picked) = with_reading(fact, k) else {
            self.counts.unreadable += 1;
            return;
        };
        // Whoever taps reads the other end of "4 to 5 thousand" and "a month" with it. Waiting for them would be waiting for nobody.
        let is_beside = |fact: &&&Fact| entry.was_cut && matches!(fact.state, State::Held | State::NotChecked) && fact.readings.len() == 1 && is_said(fact);
        let beside: Vec<Fact> = waits_for(fact, &entry.line.facts).iter().filter(is_beside).map(|fact| (*fact).clone()).collect();
        // Its own words come back when nothing changed: "fifteen percent", not "15%".
        let words = self.words_for(i, &picked, None);
        if was_checked {
            let line_id = entry.line.id.clone();
            let round = entry.round(id);
            self.lines[i].next_round(id);
            self.hand_out(Job::StopListening { line_id, fact_id: id.to_string(), round });
        }
        if !self.lines[i].picked.iter().any(|one| one == id) {
            self.lines[i].picked.push(id.to_string());
        }
        for fact in beside {
            self.lines[i].picked.push(fact.id.clone());
            self.change(i, Change::new(fact, State::Clear, by));
        }
        self.change(i, Change { words, ..Change::new(Fact { question: None, ..picked }, State::Clear, by) });
    }

    /// Our user wants a word, a fact or a whole line heard again.
    pub(super) fn listen_again(&mut self, line_id: &str, place: Option<Place>, command_id: &str) {
        let i = self.by_id.get(line_id).copied().filter(|i| self.lines[*i].phase == Phase::Settled);
        let Some(i) = i.filter(|_| self.relay == Relay::On && self.state.checks == Checks::On) else {
            self.counts.late += 1;
            return;
        };
        let entry = &self.lines[i];
        let facts = &entry.line.facts;
        let can_be_asked = |fact: &&Fact| matches!(fact.state, State::Clear | State::NotChecked | State::Unsure);
        let chosen: Vec<Fact> = match place {
            Some(place) => facts.iter().filter(|fact| overlap(fact.in_shown, place)).cloned().collect(),
            None => facts.iter().filter(|fact| matches!(fact.state, State::NotChecked | State::Unsure)).cloned().collect(),
        };
        if chosen.is_empty() {
            let word = place.or_else(|| self.least_sure_word(i)).filter(|_| has_room_for_a_fact(&self.lines[i].line));
            match word.and_then(|place| self.word_at(i, place)) {
                Some(fact) => {
                    self.put_new(i, Change { command_id: Some(command_id.to_string()), ..Change::new(fact.clone(), State::Checking, By::User) });
                    self.lines[i].next_round(&fact.id);
                    self.hear_again(i, &fact.id);
                }
                None => self.counts.unreadable += 1,
            }
            return;
        }
        let room = room_for_doubts(&self.lines[i].line);
        for fact in chosen.iter().filter(can_be_asked).take(room) {
            self.lines[i].next_round(&fact.id);
            self.doubt(i, fact, Change { command_id: Some(command_id.to_string()), ..Change::new(fact.clone(), State::Checking, By::User) });
            self.hear_again(i, &fact.id);
        }
    }

    fn hear_again(&mut self, i: usize, id: &str) {
        let entry = &self.lines[i];
        let Some(fact) = entry.fact(id).filter(|fact| fact.state == State::Checking).cloned() else { return };
        let line = &entry.line;
        let whole = [line.start_ms, line.end_ms.unwrap_or(line.start_ms + 1)];
        let job = ListenAgain {
            line_id: line.id.clone(),
            fact_id: fact.id.clone(),
            round: entry.round(id),
            side: line.side,
            lang: line.lang.clone(),
            sound: fact.sound.unwrap_or(whole),
            shown: line.shown.text.clone(),
            fact,
        };
        self.hand_out(Job::ListenAgain(job));
    }

    /// The word ear 1 was least sure of, outside of every fact.
    fn least_sure_word(&self, i: usize) -> Option<Place> {
        let entry = &self.lines[i];
        let heard = &entry.line.heard.as_ref()?.text;
        let places = word_places(heard);
        let is_free = |place: &Place| in_shown(&entry.line, *place).is_some_and(|place| !entry.line.facts.iter().any(|fact| overlap(fact.in_shown, place)));
        let words = places.iter().zip(&entry.sounds).filter(|(place, _)| is_free(place));
        let (place, _) = words.min_by(|(_, a), (_, b)| a.2.total_cmp(&b.2))?;
        in_shown(&entry.line, *place)
    }

    /// A new fact for an ordinary word.
    fn word_at(&self, i: usize, place: Place) -> Option<Fact> {
        let entry = &self.lines[i];
        let line = &entry.line;
        let shown = &line.shown.text;
        let words: Vec<Place> = word_places(shown).into_iter().filter(|word| overlap(*word, place)).collect();
        let in_shown_now = without_signs(shown, [words.first()?[0], words.last()?[1]])?;
        let heard = &line.heard.as_ref()?.text;
        let in_heard = in_heard(line, in_shown_now)?;
        let spoken = |text: &str, place: Place| at(text, place).map(str::to_string);
        let (now, before) = (spoken(shown, in_shown_now)?, spoken(heard, in_heard)?);
        let reading = |text: &str, ears: u32| Reading { kind: None, value: Some(text.into()), unit: None, text: text.to_string(), ears };
        let mut readings = vec![reading(&before, 1)];
        if now != before {
            readings.push(reading(&now, 1));
        }
        let of_word = |unit: usize| word_places(heard).iter().position(|word| word[0] <= unit && unit <= word[1]);
        let sound = of_word(in_heard[0]).zip(of_word(in_heard[1])).and_then(|(first, last)| Some([u64::from(entry.sounds.get(first)?.0), u64::from(entry.sounds.get(last)?.1)]));
        let fact = Fact {
            id: format!("{}/f{}", line.id, entry.highest + 1),
            kind: "word".to_string(),
            value: Some(now.as_str().into()),
            unit: None,
            per: None,
            range: None,
            soft: false,
            two_meanings: Vec::new(),
            also: Vec::new(),
            name_id: None,
            state: State::Checking,
            ears: Some(1),
            tries: Some(1),
            in_heard: Some(in_heard),
            in_shown: in_shown_now,
            in_translation: None,
            missing: Vec::new(),
            sound,
            readings,
            question: None,
        };
        let fact = Fact { state: State::Checking, ..mend(fact, None, line, shown, &self.lang_of(line))? };
        (!line.facts.iter().any(|other| overlap(other.in_shown, fact.in_shown))).then_some(fact)
    }

    /// Looks at this line again when its next limit comes.
    pub(super) fn track(&mut self, i: usize) {
        if !self.open.contains(&i) {
            self.open.push(i);
        }
    }
}

/// The same words in the shown text. The texts differ only where a name or a coin is written in another way, where a "not" stands
/// apart, or where a fact has other words now, so a place is counted from the last fact before it.
fn in_shown(line: &Line, place: Place) -> Option<Place> {
    let heard = &line.heard.as_ref()?.text;
    let words = at(heard, place)?;
    let before = line.facts.iter().filter_map(|fact| Some((fact.in_heard?, fact.in_shown))).filter(|(heard, _)| heard[1] <= place[0]).max_by_key(|(heard, _)| heard[1]);
    let (from_heard, from_shown) = before.map_or((0, 0), |(heard, shown)| (heard[1], shown[1]));
    let now = [place[0] - from_heard + from_shown, place[1] - from_heard + from_shown];
    if at(&line.shown.text, now) == Some(words) {
        return Some(now);
    }
    // Words of ear 2 may stand there: then the nearest ones that are the same.
    nearest(&line.shown.text, words, now[0])
}

/// Whether `old` is a piece of the number `whole`, which an ear wrote in two: its words are some of the words of this one.
fn is_piece(old: &Fact, whole: &Fact) -> bool {
    let is_within = |[from, to]: Place, [start, end]: Place| start <= from && to <= end;
    old.id != whole.id
        && ["amount", "number"].contains(&old.kind.as_str())
        && ["amount", "number"].contains(&whole.kind.as_str())
        && old.in_heard.zip(whole.in_heard).is_some_and(|(piece, all)| is_within(piece, all))
}

/// How many more facts of this line may wait for an ear.
fn room_for_doubts(line: &Line) -> usize {
    MOST_OPEN.saturating_sub(line.facts.iter().filter(|fact| matches!(fact.state, State::Held | State::Checking)).count())
}

fn has_room_for_a_fact(line: &Line) -> bool {
    line.facts.len() < MOST_FACTS && room_for_doubts(line) > 0
}

/// The same words in ear 1's text, or the word at the same place in it.
fn in_heard(line: &Line, place: Place) -> Option<Place> {
    let heard = &line.heard.as_ref()?.text;
    let words = at(&line.shown.text, place)?;
    let before = line.facts.iter().filter_map(|fact| Some((fact.in_heard?, fact.in_shown))).filter(|(_, shown)| shown[1] <= place[0]).max_by_key(|(_, shown)| shown[1]);
    let (from_heard, from_shown) = before.map_or((0, 0), |(heard, shown)| (heard[1], shown[1]));
    let then = [place[0] - from_shown + from_heard, place[1] - from_shown + from_heard];
    if at(heard, then) == Some(words) {
        return Some(then);
    }
    // A name that ear 1 wrote as one word with its "not" is a part of that word.
    let joined = || line.facts.iter().filter(|fact| fact.kind == "not").filter_map(|fact| fact.in_heard).find(|place| at(heard, *place).is_some_and(|word| word.contains(words)));
    let near = || word_places(heard).into_iter().min_by_key(|word| word[0].abs_diff(then[0])).and_then(|word| without_signs(heard, word));
    nearest(heard, words, then[0]).or_else(joined).or_else(near)
}

fn nearest(text: &str, words: &str, to: usize) -> Option<Place> {
    let length = units(words);
    let starts = text.match_indices(words).map(|(byte, _)| units(&text[..byte]));
    starts.map(|from| [from, from + length]).filter(|place| fits(text, *place)).min_by_key(|place| place[0].abs_diff(to))
}

/// The place without the full stop, comma or question mark around its words.
fn without_signs(text: &str, place: Place) -> Option<Place> {
    let words = at(text, place)?;
    let is_sign = |c: char| !is_part(c) && !matches!(c, '%' | '٪' | '$' | '£' | '€');
    let inner = words.trim_matches(is_sign);
    if inner.is_empty() {
        return None;
    }
    let from = place[0] + units(&words[..words.len() - words.trim_start_matches(is_sign).len()]);
    let place = [from, from + units(inner)];
    fits(text, place).then_some(place)
}

#[cfg(test)]
mod tests {
    use madad_core::names::NameList;
    use serde_json::{Value, json};

    use crate::facts;
    use crate::keeper::testing::Call;
    use crate::output::Job;

    const TEXT: &str = "I can pay fifteen percent first.";

    /// 15 or 50 percent, with the number of ears for each.
    fn percent(value: u64, state: &str, ears: [u64; 2]) -> Value {
        json!({"id": "them-1/f1", "kind": "percent", "value": value, "state": state, "ears": ears[usize::from(value == 50)], "tries": 1,
            "in_heard": [10, 25], "in_shown": [10, 25], "sound": [1_300, 1_600], "readings": [{"value": 15, "text": "fifteen percent", "ears": ears[0]},
            {"value": 50, "text": "fifty percent", "ears": ears[1]}]})
    }

    fn news(call: &mut Call, at: u64, round: u64, fact: Value) {
        call.put(at, "fact", json!({"line_id": "them-1", "made_from": TEXT, "round": round, "by": "listen_again", "fact": fact}));
    }

    fn command(call: &mut Call, at: u64, command: &str, data: Value) {
        call.put(at, "command", json!({"command": command, "command_id": format!("k-{at}"), "call": "c_1", "data": data}));
    }

    /// The two ears heard 15 and 50. `by_tap`: our user taps 15, otherwise a third ear says it. Then he asks to hear it again.
    fn asked_again(by_tap: bool) -> Call {
        let mut call = Call::new();
        call.line(1_000, TEXT, json!([percent(15, "checking", [1, 1])]));
        if by_tap {
            command(&mut call, 4_000, "fact.pick", json!({"line_id": "them-1", "fact_id": "them-1/f1", "reading": 0}));
        } else {
            news(&mut call, 4_000, 1, percent(15, "clear", [2, 1]));
        }
        assert_eq!(call.newest("fact.clear")["line"]["facts"][0]["value"], 15);
        command(&mut call, 5_000, "line.listen_again", json!({"line_id": "them-1", "at": [10, 25]}));
        assert_eq!(call.newest("fact.checking")["by"], "user");
        call
    }

    fn round(call: &Call) -> u64 {
        let mut rounds = call.jobs.iter().filter_map(|job| if let Job::ListenAgain(job) = job { Some(u64::from(job.round)) } else { None });
        rounds.next_back().expect("a job to listen again")
    }

    /// The words, the value and the state of the fact now.
    fn now(call: &Call) -> (String, u64, String) {
        let line = &call.sent.last().expect("a message")["data"]["line"];
        let fact = &line["facts"][0];
        (line["shown"]["text"].as_str().unwrap().into(), fact["value"].as_u64().unwrap(), fact["state"].as_str().unwrap().into())
    }

    #[test]
    fn a_quiet_check_that_waits_for_its_translation_is_clear_when_the_time_is_over_or_nobody_translates() {
        for (nobody, clear) in [(None, 7_950), (Some(7_400), 7_400)] {
            let mut call = Call::new();
            let mut held = percent(15, "held", [1, 1]);
            (held["tries"], held["readings"]) = (json!(0), json!([{"value": 15, "text": "fifteen percent", "ears": 1}]));
            call.line(1_000, TEXT, json!([held]));
            call.put(3_000, "own_translation", json!({"side": "them", "ear_line": 1_000, "made_from": TEXT, "text": "أستطيع الدفع أولًا."}));
            call.until(5_000);
            assert_eq!(call.newest("line.translation")["line"]["translation"]["text"], "أستطيع الدفع أولًا.");
            // The line ended at 2,000, and nobody translates the new words.
            call.put(7_300, "fact", json!({"line_id": "them-1", "made_from": TEXT, "round": 1, "by": "listen_again", "words": "fifty percent", "fact": percent(50, "clear", [1, 3])}));
            if let Some(at) = nobody {
                call.put(at, "not_translated", json!({"line_id": "them-1"}));
            }
            call.until(20_000);
            let news: Vec<(&str, u64)> =
                call.sent.iter().filter_map(|message| Some((message["type"].as_str()?, message["at_ms"].as_u64()?))).filter(|(kind, _)| kind.starts_with("fact.")).collect();
            assert_eq!(news, [("fact.clear", clear)]);
        }
    }

    /// Sentences with a price that nobody says, though both ears write it so.
    const ODD: [(&str, &str); 6] = [
        ("It is 8-1000 riyals.", "en"),
        ("It costs 6-6,000 dollars.", "en"),
        ("The rent is 3hirtwo thousand riyals.", "en"),
        ("السعر 8-1000 ريال.", "ar"),
        ("السعر ٦-٦٠٠٠ ريال.", "ar"),
        ("قیمت 8-1000 ریال ہے۔", "ur"),
    ];

    /// The same words as a relay from before 27 December gives them: one fact that is held, with the value of its last piece.
    fn from_an_older_relay(mut settled: Value, text: &str) -> Value {
        settled["shown"]["text"] = json!(text);
        for fact in settled["facts"].as_array_mut().expect("facts").iter_mut().filter(|fact| fact["state"] == "checking") {
            let mut written = fact["readings"].as_array().expect("readings").iter().find(|one| one["value"].as_f64() < Some(10_000.0)).expect("as it was written").clone();
            written["ears"] = json!(2);
            (fact["state"], fact["value"], fact["ears"], fact["in_shown"]) = (json!("held"), written["value"].clone(), json!(2), fact["in_heard"].clone());
            fact["readings"] = json!([written]);
        }
        settled
    }

    /// Both ears wrote such a price: a question at once, with the words that were heard. Nobody who hears the same words once more makes
    /// them a price, and our user can choose either one.
    #[test]
    fn a_price_in_two_pieces_is_a_question_that_only_our_user_closes() {
        for (text, lang) in [("It is 8-1000 riyals.", "en"), ("It costs 6-6,000 dollars.", "en"), ("The rent is 9 to 7,000 rupees.", "en"), ("السعر 8، و60,000 درهم.", "ar"), ("الإيجار 750.000 دينار.", "ar")] {
            for heard_again in [false, true] {
                let mut call = heard_by_both(text, lang, None, false);
                let [doubt] = facts_of(&call).try_into().expect("one price");
                assert_eq!((&doubt["state"], doubt["readings"].as_array().map(Vec::len)), (&json!("checking"), Some(2)), "{text}");
                let k = usize::from(doubt["readings"][0]["value"].as_f64() > doubt["readings"][1]["value"].as_f64());
                if heard_again {
                    let mut fact = doubt.clone();
                    (fact["state"], fact["value"], fact["ears"], fact["readings"][k]["ears"]) = (json!("clear"), doubt["readings"][k]["value"].clone(), json!(3), json!(3));
                    let shown = call.newest_line()["shown"]["text"].clone();
                    call.put(3_600, "fact", json!({"line_id": "them-1", "made_from": shown, "round": 1, "by": "listen_again", "fact": fact}));
                    assert_eq!(facts_of(&call)[0]["state"], "ask", "{text}: nobody waits any longer");
                }
                call.until(20_000);
                assert_eq!(facts_of(&call)[0]["state"], "ask", "{text}");
                let all = call.sent.iter().filter_map(|message| message["data"]["line"]["facts"].as_array()).flatten();
                assert!(all.into_iter().all(|fact| fact["state"] != "clear"), "{text}");
            }
        }
    }

    /// A line that ear 2 wrote with the same words, and what the relay makes of it. `ears`: so many it counts for each value.
    fn heard_by_both(text: &str, lang: &str, ears: Option<u64>, is_older: bool) -> Call {
        let mut call = Call::new();
        call.put(2_100, "end", json!({"side": "them", "ear_line": 1, "start_ms": 1_000, "end_ms": 2_000, "text": text, "lang": lang}));
        let job = call.jobs.iter().rev().find_map(|job| if let Job::SecondEar(job) = job { Some(job.clone()) } else { None }).expect("the second ear is asked");
        let ear2 = facts::Ear2Words { text: text.into(), lang: None, words: Vec::new(), ms: 700 };
        let mut settled = serde_json::to_value(facts::with_ear2(&job, &ear2, &NameList::new(&[]))).expect("the line");
        if is_older {
            settled = from_an_older_relay(settled, text);
        }
        for fact in settled["facts"].as_array_mut().into_iter().flatten() {
            if let Some(ears) = ears {
                (fact["ears"], fact["readings"][0]["ears"]) = (json!(ears), json!(ears));
            }
        }
        call.put(2_900, "settled", settled);
        call
    }

    fn facts_of(call: &Call) -> Vec<Value> {
        call.newest_line()["facts"].as_array().cloned().unwrap_or_default()
    }

    #[test]
    fn a_price_that_nobody_says_is_never_clear_because_it_is_heard_again() {
        for (text, lang) in ODD {
            // Also from a relay that counts both ears, and when its quiet check says "clear" for the same words.
            for (ears, check) in [(None, None), (Some(2), None), (None, Some(2)), (Some(2), Some(3))] {
                let mut call = heard_by_both(text, lang, ears, true);
                let held = facts_of(&call);
                assert!(!held.is_empty() && held.iter().all(|fact| fact["state"] == "held"), "{text}");
                for mut fact in held.into_iter().filter(|_| check.is_some()) {
                    (fact["state"], fact["ears"], fact["readings"][0]["ears"]) = (json!("clear"), json!(check), json!(check));
                    call.put(3_600, "fact", json!({"line_id": "them-1", "made_from": text, "round": 1, "by": "listen_again", "fact": fact}));
                }
                if check.is_some() {
                    assert!(facts_of(&call).iter().all(|fact| fact["state"] == "not_checked"), "{text}: the check is over, so nobody waits");
                }
                call.until(20_000);
                let ends: Vec<Value> = facts_of(&call).iter().map(|fact| fact["state"].clone()).collect();
                assert!(ends.iter().all(|state| state == "not_checked"), "{text}, {ears:?}, {check:?}: {ends:?}");
                let all = call.sent.iter().filter_map(|message| message["data"]["line"]["facts"].as_array()).flatten();
                assert!(all.into_iter().all(|fact| fact["state"] != "clear"), "{text}, {ears:?}, {check:?}");
            }
        }
        // What both ears wrote and can be read is clear, and so is a value that a later ear could read.
        assert_eq!(facts_of(&heard_by_both("The price is 9,000 riyals.", "en", None, false))[0]["state"], "clear");
        let text = "The rent is 3hirtwo thousand riyals.";
        let mut call = heard_by_both(text, "en", None, false);
        let mut fact = facts_of(&call)[0].clone();
        (fact["state"], fact["value"], fact["ears"]) = (json!("clear"), json!(32), json!(2));
        fact["readings"].as_array_mut().expect("readings").push(json!({"value": 32, "text": "thirty two", "ears": 2}));
        call.put(3_600, "fact", json!({"line_id": "them-1", "made_from": text, "round": 1, "by": "listen_again", "words": "thirty two", "fact": fact}));
        assert_eq!((&facts_of(&call)[0]["state"], &call.newest_line()["shown"]["text"]), (&json!("clear"), &json!("The rent is thirty two thousand riyals.")));
    }

    /// Both ears heard the price. The words behind it that have no room in the line may turn it round.
    #[test]
    fn a_price_before_words_that_have_no_room_is_not_clear() {
        for (more, state) in [(310, "clear"), (320, "not_checked")] {
            let mut call = heard_by_both(&format!("The price is 9,000 riyals{}.", " fine".repeat(more)), "en", None, false);
            call.until(20_000);
            assert_eq!(facts_of(&call)[0]["state"], state, "{more}: {}", call.newest_line()["cut"]);
        }
    }

    #[test]
    fn whoever_heard_a_value_late_is_counted_in_its_line_too() {
        // Both ears agree, but only after the line was settled without ear 2. Then the quiet check: it never comes, or it comes and
        // knows of both ears, or it comes and ear 2's own answer was lost on the way.
        for (answer, check, ears, clear_at) in [(true, None, [2, 2], 7_950), (true, Some(3), [2, 3], 5_000), (false, Some(3), [2, 3], 5_000), (false, Some(2), [1, 2], 5_000)] {
            let mut call = Call::new();
            call.put(2_100, "end", json!({"side": "them", "ear_line": 1, "start_ms": 1_000, "end_ms": 2_000, "text": TEXT, "lang": "en"}));
            call.until(3_900);
            assert_eq!(call.newest("line.settled")["line"]["ears"], 1);
            let fact = |state: &str, ears: u64| {
                let mut fact = percent(15, state, [ears, 1]);
                (fact["tries"], fact["readings"]) = (json!(0), json!([{"value": 15, "text": "fifteen percent", "ears": ears}]));
                fact
            };
            if answer {
                let ear2 = json!({"ms": 2_000, "agrees": true});
                call.put(4_000, "settled", json!({"line_id": "them-1", "made_from": TEXT, "shown": {"text": TEXT, "from": "ear1"}, "ears": 2, "ear2": ear2, "facts": [fact("held", 2)]}));
            }
            if let Some(ears) = check {
                news(&mut call, 5_000, 1, fact("clear", ears));
            }
            call.until(20_000);
            let clear = call.sent.iter().find(|message| message["type"] == "fact.clear").expect("the end of the waiting");
            let line = &clear["data"]["line"];
            assert_eq!((&clear["at_ms"], &line["ears"], &line["facts"][0]["ears"]), (&json!(clear_at), &json!(ears[0]), &json!(ears[1])));
            assert_eq!(line["ear2"]["agrees"].as_bool(), answer.then_some(true));
        }
        // The same when they do not agree: the relay says that it listens again and what came of it, and ear 2's own answer is lost.
        let mut call = Call::new();
        call.put(2_100, "end", json!({"side": "them", "ear_line": 1, "start_ms": 1_000, "end_ms": 2_000, "text": TEXT, "lang": "en"}));
        call.until(3_900);
        news(&mut call, 4_000, 1, percent(15, "checking", [1, 1]));
        news(&mut call, 5_000, 1, percent(50, "clear", [1, 3]));
        let line = &call.newest("fact.clear")["line"];
        assert_eq!((&line["ears"], &line["facts"][0]["ears"], &line["facts"][0]["tries"]), (&json!(2), &json!(3), &json!(1)));
    }

    #[test]
    fn a_word_that_the_ears_heard_in_two_ways_ends_unsure_and_one_that_only_one_ear_heard_is_not_checked() {
        let heard = [json!({"value": "glass", "text": "glass", "ears": 1}), json!({"value": "brass", "text": "brass", "ears": 1})];
        // Its time is over (the line ended at 2,000), nobody can hear the line again, and the call ends.
        let ends = [(7_950, None), (3_000, Some(("not_heard_again", json!({"line_id": "them-1", "why": "no_ear"})))), (3_000, Some(("call", json!({"state": "ended"}))))];
        for (at, end) in ends {
            for (readings, wanted) in [(&heard[..], "fact.unsure"), (&heard[..1], "fact.not_checked")] {
                let mut call = Call::new();
                let word = json!({"id": "#1", "kind": "word", "value": "glass", "state": "held", "ears": 1, "tries": 0, "in_heard": [4, 9], "in_shown": [4, 9],
                    "sound": [1_300, 1_500], "readings": readings});
                call.line(1_000, "The glass comes first.", json!([word]));
                assert_eq!(call.newest("line.settled")["line"]["facts"][0]["state"], "held");
                if let Some((name, data)) = &end {
                    call.put(at, name, data.clone());
                }
                call.until(20_000);
                let news: Vec<(&str, u64)> =
                    call.sent.iter().filter_map(|message| Some((message["type"].as_str()?, message["at_ms"].as_u64()?))).filter(|(kind, _)| kind.starts_with("fact.")).collect();
                assert_eq!(news, [(wanted, at)], "{end:?}");
            }
        }
    }

    /// "I said fifty percent." answers "fifteen or fifty?", but not as long as somebody may have heard "I never said" in it.
    #[test]
    fn a_line_that_may_be_a_not_answers_no_question() {
        const ANSWER: &str = "I said fifty percent.";
        // Ear 2 heard nothing but these words, or a "not" in them. Then somebody listens again: nobody said it, or they did.
        for (is_open, was_said) in [(false, false), (true, false), (true, true)] {
            let mut call = Call::new();
            call.line(1_000, TEXT, json!([percent(15, "checking", [1, 1])]));
            news(&mut call, 2_950, 1, percent(15, "ask", [1, 1]));
            let fifty = json!({"id": "them-2/f1", "kind": "percent", "value": 50, "state": "clear", "ears": 2, "tries": 0, "in_heard": [7, 20], "in_shown": [7, 20],
                "sound": [3_300, 3_900], "readings": [{"value": 50, "text": "fifty percent", "ears": 2}]});
            let not = |id: &str, state: &str, ears: [u64; 2]| json!({"id": id, "kind": "not", "value": if ears[0] > ears[1] { Value::Null } else { json!("not") }, "state": state,
                "ears": ears[0].max(ears[1]), "tries": 1, "in_heard": [2, 6], "in_shown": [2, 6], "sound": [3_100, 3_300],
                "readings": [{"value": null, "text": "said", "ears": ears[0]}, {"value": "not", "text": "never said", "ears": ears[1]}]});
            call.line(3_000, ANSWER, if is_open { json!([not("#2", "checking", [1, 1]), fifty]) } else { json!([fifty]) });
            let state = |call: &Call| call.sent.iter().rev().map(|message| &message["data"]["line"]).find(|line| line["id"] == "them-1").expect("the line")["facts"][0]["state"].clone();
            assert_eq!(state(&call), if is_open { "ask" } else { "clear" }, "{is_open}");
            if is_open {
                let id = call.newest("line.settled")["line"]["facts"][0]["id"].clone();
                let fact = not(id.as_str().unwrap(), "clear", if was_said { [1, 2] } else { [2, 1] });
                let data = json!({"line_id": "them-2", "made_from": ANSWER, "round": 1, "by": "listen_again", "words": was_said.then_some("never said"), "fact": fact});
                call.put(6_000, "fact", data);
                call.until(9_000);
                assert_eq!(state(&call), if was_said { "ask" } else { "clear" }, "{was_said}");
            }
        }
    }

    /// Our user asks for a value again, and what was heard before that comes a little later. Its "not" was heard all the same. When our user
    /// has chosen the value himself since, it says nothing any more.
    #[test]
    fn a_not_of_an_older_round_is_not_lost() {
        let not = |state: &str| {
            let mut fact = percent(15, state, [2, 1]);
            fact["readings"][1] = json!({"kind": "not", "value": "not", "text": "not fifteen percent", "ears": 1});
            fact
        };
        for older in ["clear", "ask", "checking"] {
            let mut call = Call::new();
            let mut clear = percent(15, "clear", [2, 1]);
            clear["readings"].as_array_mut().unwrap().truncate(1);
            call.line(1_000, TEXT, json!([clear]));
            command(&mut call, 4_000, "line.listen_again", json!({"line_id": "them-1", "at": [10, 25]}));
            assert_eq!(round(&call), 2);
            news(&mut call, 4_100, 1, not(older));
            let line = &call.newest("fact.checking")["line"];
            assert_eq!((&line["facts"][0]["state"], line["facts"][0]["readings"].as_array().unwrap().len()), (&json!("checking"), 2), "{older}");
            // It goes on, and ends when its own round does.
            call.until(9_900);
            assert_eq!(now(&call).2, "checking");
            call.until(20_000);
            assert_eq!(call.newest("fact.ask")["line"]["shown"]["text"], "I can pay 15% or not fifteen percent? first.");
        }
        let mut call = asked_again(true);
        command(&mut call, 5_500, "fact.pick", json!({"line_id": "them-1", "fact_id": "them-1/f1", "reading": 0}));
        let sent = call.sent.len();
        news(&mut call, 5_600, 1, not("clear"));
        assert_eq!((call.sent.len(), call.keeper.counts().late), (sent, 1));
        crate::keeper::cards::tests::say(&mut call, 6_000, "say-1", json!({"text": "Fifteen is fine.", "why": {"line_id": "them-1", "fact_id": "them-1/f1"}}));
        assert_eq!(call.newest("say.text")["id"], "say-1");
    }

    #[test]
    fn what_two_ears_heard_in_two_ways_is_asked_at_once_when_nobody_can_hear_the_line_again() {
        let mut call = Call::new();
        call.line(1_000, TEXT, json!([percent(15, "checking", [1, 1])]));
        let before = call.sent.len();
        call.put(3_000, "not_heard_again", json!({"line_id": "them-1", "why": "gap"}));
        assert_eq!(call.kinds(before), ["fact.ask", "check.card"]);
        assert_eq!((call.keeper.counts().not_heard_again, call.keeper.counts().late), (1, 0));
    }

    #[test]
    fn a_line_that_nobody_can_hear_again_waits_for_nothing_and_is_never_red_or_clear() {
        // In time, and later, while its percentage is still grey.
        for (at, kind) in [(2_200, "line.settled"), (4_000, "fact.not_checked")] {
            let mut call = Call::new();
            call.put(2_100, "end", json!({"side": "them", "ear_line": 1, "start_ms": 1_000, "end_ms": 2_000, "text": TEXT, "lang": "en"}));
            assert!(call.jobs.iter().any(|job| matches!(job, Job::SecondEar(_))));
            call.put(at, "not_heard_again", json!({"line_id": "them-1", "why": "no_ear"}));
            let said = call.sent.iter().rev().find(|message| message["type"] == kind).expect("the end of the waiting");
            assert_eq!((&said["at_ms"], &said["data"]["line"]["facts"][0]["state"]), (&json!(at), &json!("not_checked")));
            // Whatever comes now is too late, also when both ears heard the same.
            let mut fact = percent(15, "clear", [2, 1]);
            fact["readings"] = json!([{"value": 15, "text": "fifteen percent", "ears": 2}]);
            call.put(at + 100, "settled", json!({"line_id": "them-1", "made_from": TEXT, "shown": {"text": TEXT, "from": "ear1"}, "ears": 2, "facts": [fact]}));
            call.put(at + 200, "not_heard_again", json!({"line_id": "them-1", "why": "a new word"}));
            call.until(20_000);
            assert_eq!(now(&call).2, "not_checked");
            assert!(!call.kinds(0).iter().any(|kind| matches!(*kind, "fact.checking" | "fact.ask" | "fact.unsure" | "fact.clear")));
            assert_eq!((call.keeper.counts().not_heard_again, call.keeper.counts().late), (1, 1));
        }
    }

    #[test]
    fn a_fact_that_nobody_can_hear_again_is_again_what_it_was() {
        let not_again = |call: &mut Call, at: u64, round: Option<u64>| {
            call.put(at, "not_heard_again", json!({"line_id": "them-1", "fact_id": "them-1/f1", "round": round, "why": "too_old"}));
            call.sent.last().expect("a message")["data"]["line"]["facts"][0]["state"].clone()
        };
        let mut call = asked_again(true);
        let asked = round(&call);
        let jobs = call.jobs.len();
        // An older round says nothing about this one.
        assert_eq!(not_again(&mut call, 5_100, Some(asked - 1)), "checking");
        assert_eq!(not_again(&mut call, 5_200, Some(asked)), "clear");
        assert_eq!((now(&call).1, call.jobs.len()), (15, jobs));

        // A word that only our user doubted is not red for good. One that was red before still is.
        let mut call = Call::new();
        call.line(1_000, "Let us begin now.", json!([]));
        let again = |call: &mut Call, at: u64| command(call, at, "line.listen_again", json!({"line_id": "them-1", "at": [7, 12]}));
        again(&mut call, 3_000);
        assert_eq!(call.newest("fact.checking")["line"]["facts"][0]["kind"], "word");
        assert_eq!(not_again(&mut call, 3_100, None), "not_checked");
        again(&mut call, 4_000);
        call.until(12_000);
        assert_eq!(call.newest("fact.unsure")["fact_id"], "them-1/f1");
        again(&mut call, 13_000);
        assert_eq!(not_again(&mut call, 13_100, None), "unsure");
    }

    /// A window that asked shows when its own question is answered (section 7). A round that the ears began names nobody.
    #[test]
    fn every_message_of_a_round_names_the_command_that_began_it() {
        let named = |call: &Call| -> Vec<(String, Option<String>)> {
            let facts = call.sent.iter().filter(|message| message["type"].as_str().is_some_and(|kind| kind.starts_with("fact.")));
            facts.map(|message| (message["type"].as_str().unwrap_or_default().to_string(), message["data"]["command_id"].as_str().map(str::to_string))).collect()
        };
        let of = |kind: &str, command: Option<&str>| (kind.to_string(), command.map(str::to_string));

        let mut call = asked_again(false);
        let asked = round(&call);
        news(&mut call, 5_500, asked, percent(15, "checking", [2, 2]));
        news(&mut call, 6_000, asked, percent(15, "clear", [3, 2]));
        command(&mut call, 7_000, "line.listen_again", json!({"line_id": "them-1", "at": [10, 25]}));
        call.until(30_000);
        let all = named(&call);
        let first = Some("k-5000");
        // What the ears doubted by themselves before our user asked names nobody.
        assert_eq!(all[..5], [of("fact.checking", None), of("fact.clear", None), of("fact.checking", first), of("fact.checking", first), of("fact.clear", first)]);
        assert_eq!(all.get(5), Some(&of("fact.checking", Some("k-7000"))));
        assert!(all.len() > 6 && all[6..].iter().all(|(_, command)| command.as_deref() == Some("k-7000")), "{all:?}");

        // A word that was no fact before, and what the ears doubt themselves in the same line.
        let mut call = Call::new();
        call.line(1_000, TEXT, json!([percent(15, "checking", [1, 1])]));
        command(&mut call, 3_000, "line.listen_again", json!({"line_id": "them-1", "at": [2, 5]}));
        call.until(30_000);
        for message in call.sent.iter().filter(|message| message["type"].as_str().is_some_and(|kind| kind.starts_with("fact."))) {
            let wanted = (message["data"]["fact_id"] == "them-1/f2").then_some("k-3000");
            assert_eq!(message["data"]["command_id"].as_str(), wanted, "{message}");
        }
        assert_eq!(call.sent.iter().filter(|message| message["data"]["command_id"] == "k-3000").count(), 2, "its begin and its end");
    }

    #[test]
    fn while_a_fact_is_in_doubt_its_value_is_the_one_that_stands_in_the_text() {
        let mut call = Call::new();
        call.line(1_000, TEXT, json!([percent(50, "checking", [1, 2])]));
        news(&mut call, 3_000, 1, percent(50, "checking", [1, 3]));
        assert_eq!(now(&call), (TEXT.into(), 15, "checking".into()));
        for message in &call.sent {
            for fact in message["data"]["line"]["facts"].as_array().into_iter().flatten().filter(|fact| fact["state"] == "checking") {
                assert_eq!((&fact["value"], &fact["ears"]), (&json!(15), &json!(1)), "seq {}", message["seq"]);
            }
        }
        news(&mut call, 3_500, 1, percent(50, "clear", [1, 3]));
        call.until(5_100);
        assert_eq!(now(&call), ("I can pay fifty percent first.".into(), 50, "clear".into()));
    }

    #[test]
    fn what_our_user_tapped_never_changes_silently() {
        for state in ["ask", "clear"] {
            let mut call = asked_again(true);
            let round = round(&call);
            news(&mut call, 7_000, round, percent(50, state, [1, 3]));
            call.until(20_000);
            assert_eq!(call.newest("fact.ask")["line"]["shown"]["text"], "I can pay 15% or 50%? first.", "{state}");
            let clear = call.kinds(0).iter().filter(|kind| **kind == "fact.clear").count();
            assert_eq!((clear, call.newest("fact.clear")["line"]["facts"][0]["value"].as_u64()), (1, Some(15)), "{state}");
        }
    }

    #[test]
    fn what_the_ears_said_before_may_change_and_stays_when_nobody_hears_more() {
        let mut call = asked_again(false);
        let round = round(&call);
        news(&mut call, 7_000, round, percent(50, "clear", [2, 3]));
        call.until(8_600);
        assert_eq!(now(&call), ("I can pay fifty percent first.".into(), 50, "clear".into()));
        for by_tap in [true, false] {
            let mut call = asked_again(by_tap);
            call.until(20_000);
            assert_eq!(now(&call), (TEXT.into(), 15, "clear".into()));
        }
    }

    // ---- a line that was cut off

    /// The first line, and the first word of the next one. `is_cut`: nobody ended the first, so it ends when the next one begins.
    fn sentence(text: &str, is_cut: bool) -> Call {
        let mut call = Call::new();
        call.put(1_900, "words", json!({"side": "them", "ear_line": 1, "start_ms": 1_000, "fixed": text.split(' ').collect::<Vec<_>>(), "lang": "en"}));
        if !is_cut {
            call.put(2_000, "end", json!({"side": "them", "ear_line": 1, "start_ms": 1_000, "end_ms": 1_900, "text": text, "lang": "en"}));
        }
        call.put(2_100, "words", json!({"side": "them", "ear_line": 2, "start_ms": 2_050, "fixed": ["So"], "lang": "en"}));
        assert_eq!(call.newest("line.final")["line"]["id"], "them-1");
        call
    }

    /// Every record of the first line that is finished.
    fn records(call: &Call) -> Vec<&Value> {
        call.sent.iter().map(|message| &message["data"]["line"]).filter(|line| line["id"] == "them-1" && line["state"] != "moving").collect()
    }

    fn first(call: &Call) -> &Value {
        records(call).pop().expect("the first line")
    }

    /// The states of its facts, one behind the other, and its own.
    fn states(call: &Call) -> (String, String) {
        let state = |value: &Value| value["state"].as_str().expect("a state").to_string();
        (first(call)["facts"].as_array().expect("facts").iter().map(state).collect::<Vec<_>>().join(" "), state(first(call)))
    }

    /// Its facts, each with the first value that was heard, as so many engines heard it.
    fn heard(call: &Call, state: &str, ears: u64) -> Vec<Value> {
        let facts = first(call)["facts"].as_array().expect("facts");
        assert!(!facts.is_empty(), "there is a fact in {}", first(call)["shown"]["text"]);
        let heard = |fact: &Value| {
            let mut fact = fact.clone();
            (fact["state"], fact["ears"], fact["readings"][0]["ears"]) = (json!(state), json!(ears), json!(ears));
            fact
        };
        facts.iter().map(heard).collect()
    }

    /// Ear 2 heard the same words.
    fn both(call: &mut Call, at: u64, state: &str) {
        call.until(at);
        let (text, facts) = (first(call)["heard"]["text"].clone(), heard(call, state, 2));
        call.put(at, "settled", json!({"line_id": "them-1", "made_from": text, "shown": {"text": text, "from": "ear1"}, "ears": 2, "ear2": {"ms": 900, "agrees": true}, "facts": facts}));
    }

    /// Somebody listened again to every fact and heard the same.
    fn again(call: &mut Call, at: u64, round: u64) {
        call.until(at);
        for fact in heard(call, "clear", 3) {
            let text = first(call)["shown"]["text"].clone();
            call.put(at, "fact", json!({"line_id": "them-1", "made_from": text, "round": round, "by": "listen_again", "fact": fact}));
        }
    }

    fn ask(call: &mut Call, at: u64, k: usize) {
        call.until(at);
        let place = first(call)["facts"][k]["in_shown"].clone();
        call.put(at, "command", json!({"command": "line.listen_again", "command_id": format!("k-{at}-{k}"), "call": "c_1", "data": {"line_id": "them-1", "at": place}}));
    }

    fn tap(call: &mut Call, at: u64, k: usize, reading: u64) {
        let data = json!({"line_id": "them-1", "fact_id": format!("them-1/f{}", k + 1), "reading": reading});
        command(call, at, "fact.pick", data);
    }

    /// "Yes, we agree on that" may go on with "but not now". Each of these ways makes the same words sure when the line is whole.
    #[test]
    fn hearing_half_a_sentence_again_never_makes_it_sure() {
        type Way = fn(&mut Call);
        let ways: [(&str, Way); 6] = [
            ("both ears in time", |call| both(call, 2_800, "clear")),
            ("both ears late", |call| both(call, 4_500, "clear")),
            ("both ears in time, and nobody listens again", |call| both(call, 2_800, "held")),
            ("both ears late, and nobody listens again", |call| both(call, 4_500, "held")),
            ("both ears, and a quiet check", |call| {
                both(call, 2_800, "held");
                again(call, 3_600, 1);
            }),
            ("our user wants to hear it again", |call| {
                both(call, 2_800, "clear");
                for k in 0..first(call)["facts"].as_array().map_or(0, Vec::len) {
                    ask(call, 9_000, k);
                }
                again(call, 10_000, 2);
            }),
        ];
        let mut wrong = Vec::new();
        for (name, way) in ways {
            for text in ["The price is 9,000 riyals", "Yes we agree on that"] {
                for (is_cut, wanted) in [(false, "clear"), (true, "not_checked")] {
                    let mut call = sentence(text, is_cut);
                    way(&mut call);
                    call.until(30_000);
                    let (facts, line) = states(&call);
                    let was_clear = is_cut && records(&call).into_iter().any(|line| line["cut"] != true || line["state"] == "clear" || line["facts"].as_array().into_iter().flatten().any(|fact| fact["state"] == "clear"));
                    if line != wanted || facts.split(' ').any(|state| state != wanted) || was_clear {
                        wrong.push(format!("{name}, {text}, cut {is_cut}: {facts} in a line that is {line}, clear before {was_clear}"));
                    }
                }
            }
        }
        assert!(wrong.is_empty(), "{wrong:#?}");
    }

    /// Two values in a cut line are a question like everywhere. A third ear cannot answer it, for it heard the same half, and what the
    /// other side says next stands in a line of its own.
    #[test]
    fn a_question_in_a_cut_line_is_answered_only_by_our_user() {
        for (is_cut, wanted) in [(false, "clear"), (true, "ask")] {
            let asked = |fact: &str| {
                let mut call = sentence(TEXT, is_cut);
                let settled = json!({"line_id": "them-1", "made_from": TEXT, "shown": {"text": TEXT, "from": "ear1"}, "ears": 2, "ear2": {"ms": 900, "agrees": false}, "facts": [percent(15, "checking", [1, 1])]});
                call.put(2_800, "settled", settled);
                news(&mut call, 2_950, 1, percent(15, fact, if fact == "clear" { [2, 1] } else { [1, 1] }));
                call
            };
            assert_eq!(states(&asked("clear")).0, wanted, "a third ear, cut {is_cut}");

            let mut call = asked("ask");
            let fifty = json!({"id": "them-3/f1", "kind": "percent", "value": 50, "state": "clear", "ears": 2, "tries": 0, "in_heard": [7, 20], "in_shown": [7, 20],
                "sound": [5_300, 5_900], "readings": [{"value": 50, "text": "fifty percent", "ears": 2}]});
            call.line(5_000, "I said fifty percent.", json!([fifty]));
            assert_eq!(call.newest("line.settled")["line"]["facts"][0]["state"], "clear");
            assert_eq!(states(&call).0, wanted, "the next line, cut {is_cut}");
        }

        // The words that were chosen stand there, and the line is a line like every other one.
        let mut call = sentence(TEXT, true);
        call.put(2_800, "settled", json!({"line_id": "them-1", "made_from": TEXT, "shown": {"text": TEXT, "from": "ear1"}, "ears": 2, "facts": [percent(15, "checking", [1, 1])]}));
        news(&mut call, 2_950, 1, percent(15, "ask", [1, 1]));
        tap(&mut call, 6_000, 0, 1);
        assert_eq!((call.newest("fact.clear")["by"].as_str(), first(&call)["shown"]["text"].as_str()), (Some("tap"), Some("I can pay fifty percent first.")));
        assert_eq!((states(&call), first(&call).get("cut")), (("clear".into(), "clear".into()), None));
    }

    /// Our user has read the half and says that it is right as it stands.
    #[test]
    fn a_tap_on_a_value_takes_the_cut_away() {
        let mut call = sentence("The price is 9,000 riyals", true);
        both(&mut call, 2_800, "clear");
        assert_eq!(states(&call), ("not_checked".into(), "not_checked".into()));
        tap(&mut call, 5_000, 0, 0);
        let clear = call.newest("fact.clear");
        assert_eq!((&clear["by"], &clear["changed"], &clear["line"]["state"], clear["line"].get("cut")), (&json!("tap"), &json!(false), &json!("clear"), None));

        // "Not checked" in a whole line is nothing to tap on, as before.
        let mut call = sentence("The price is 9,000 riyals", false);
        call.put(2_500, "not_heard_again", json!({"line_id": "them-1", "why": "no_ear"}));
        assert_eq!(states(&call).0, "not_checked");
        tap(&mut call, 5_000, 0, 0);
        assert_eq!((states(&call).0.as_str(), call.keeper.counts().late), ("not_checked", 1));
    }

    /// One tap says nothing about the other values: whoever listens to them, now or when our user asks, hears only the half. They can be
    /// tapped too.
    #[test]
    fn a_tap_makes_no_other_value_sure() {
        let (one, open) = (("clear not_checked".to_string(), "not_checked".to_string()), ("clear checking".to_string(), "checking".to_string()));
        for state in ["held", "clear"] {
            let mut call = sentence("The price is 9,000 riyals in June", true);
            both(&mut call, 2_800, state);
            assert_eq!(first(&call)["facts"].as_array().map(Vec::len), Some(2));
            tap(&mut call, 3_000, 0, 0);
            assert_eq!((states(&call).0.split(' ').next(), first(&call).get("cut")), (Some("clear"), None), "{state}");
            again(&mut call, 3_600, 1);
            assert_eq!(states(&call), one, "{state}, after a quiet check");
            ask(&mut call, 9_000, 1);
            assert_eq!(states(&call), open, "{state}");
            again(&mut call, 10_000, 2);
            assert_eq!(states(&call), one, "{state}, when our user wanted it");
            // What our user has tapped is as sure as before when it is heard again.
            ask(&mut call, 12_000, 0);
            again(&mut call, 13_000, 2);
            assert_eq!(states(&call), one, "{state}, the tapped one again");
            tap(&mut call, 14_000, 1, 0);
            assert_eq!(states(&call), ("clear clear".into(), "clear".into()), "{state}, both tapped");
        }
    }

    /// Our user taps the price that stands in "5,000 riyals a month" and "4 to 5 thousand riyals", and reads all of it.
    #[test]
    fn a_tap_takes_what_belongs_to_the_value_with_it() {
        for (text, state, before) in [
            ("It is 5,000 riyals a month", "clear", "not_checked not_checked"),
            ("It is 5,000 riyals a month", "held", "held held"),
            ("It is 4 to 5 thousand riyals", "clear", "not_checked not_checked"),
        ] {
            for k in [0, 1] {
                let mut call = sentence(text, true);
                both(&mut call, 2_800, state);
                assert_eq!(states(&call).0, before, "{text}");
                let has_price = first(&call)["facts"][k]["kind"] == "amount";
                tap(&mut call, 5_000, k, 0);
                call.until(30_000);
                // How often it is paid may be said without the price.
                let wanted = if has_price { ("clear clear", "clear") } else { ("not_checked clear", "not_checked") };
                let (facts, line) = states(&call);
                assert_eq!((facts.as_str(), line.as_str()), wanted, "{text}, {k}");
                assert_eq!(first(&call).get("cut"), None, "{text}, {k}");
            }
        }
    }

    #[test]
    fn every_round_our_user_asks_for_has_a_higher_number() {
        assert_eq!(round(&asked_again(false)), 2);
        // A word that was no fact before.
        let mut call = Call::new();
        call.line(1_000, TEXT, json!([]));
        command(&mut call, 4_000, "line.listen_again", json!({"line_id": "them-1", "at": [2, 5]}));
        assert_eq!(round(&call), 2);
    }
}
