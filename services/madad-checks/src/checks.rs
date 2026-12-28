//! One call. Messages, the pack and the answers of the first look go in; cards and what was said come out.
//!
//! A line is checked when it is its turn: its words are settled, the first look has answered, and what was said before it is
//! known. "Fifty." means something only after "How much is the first payment?", and "four thousand" is bargaining only when our
//! side spoke in between.

mod deals;
#[cfg(test)]
mod left_out;

use madad_record::input::{Away, FromChecks, Reason};
use madad_record::keeper::rank_of_check;
use madad_record::record::{Agreed, CallState, Card, Fact, Line, Side, State};
use serde::Serialize;

use crate::card::{Finding, Proofs, What, together};
use crate::count::Counts;
use crate::days::Days;
use crate::known::{Known, ROOM};
use crate::line::Seen;
use crate::look::{Act, Look, LookId, LookQuestion, Looked, OurYes, Wish, self};
use crate::newer;
use crate::pack::{Deal, Pack};
use crate::promises::Promises;
use crate::quiet::{self, Quiet, quiet_when};
use crate::rules::Rules;
use crate::said::{self, Counted, Said};
use crate::soft_yes::{self, NoDay, SoftYes};

/// The checks of one call.
#[derive(Default)]
pub struct Checks {
    pick: u32,
    known: Known,
    days: Days,
    promises: Promises,
    rules: Rules,
    soft_yes: SoftYes,
    quiet: Quiet,
    /// Given out and not taken back.
    cards: Vec<Open>,
    /// Those of them that another card speaks for: its id, and the id of the other one.
    under: Vec<(String, String)>,
    /// The ids that the recording app has a card for.
    outside: Vec<String>,
    /// How many topics came up in this call. It goes on when another file is open, so an id never means two things.
    topics: u32,
    counts: Counts,
    /// The checks that are switched off, by the numbers of their cards.
    off: Vec<u8>,
    /// A test or a count wants the cards of [`SHOWS_EXTRA_WORK`], whatever that says.
    wants_extra_work: bool,
}

/// What a line needs next.
#[derive(Clone, PartialEq, Eq, Debug)]
pub enum Step {
    Quiet,
    /// A small model has to look at it: `Checks::question` holds what it is asked, `look` or `no_look` takes the answer.
    Look(LookId),
}

#[derive(Clone, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Out {
    /// A new card, or a changed one with the same id.
    Card(FromChecks<Card>),
    Gone(Away),
    /// What a side said for a topic.
    Said(Said),
    /// They said a soft yes ("inshallah", "we will see") and no day: our user needs the question for one, whoever they are. It has
    /// no card. `topic` is the id of what it is for, when that is known.
    NoDay {
        line_id: String,
        #[serde(skip_serializing_if = "Option::is_none")]
        topic: Option<String>,
    },
    /// The soft yes of the line with this id asks for no day any more. What the line said for its topics stays as it is, and is
    /// not said again: an old price must never come back as the newest one.
    NoDayGone(String),
    /// Nothing of the line with this id counts any more: what it said, and its soft yes.
    Unsaid(String),
}

/// What our user does with a card.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Tap {
    NotImportant,
    Wrong,
    Close,
}

/// A line whose turn it is, as every check gets it.
pub(crate) struct Case<'a> {
    pub known: &'a Known,
    /// Its place in `known.lines`.
    pub at: usize,
    /// `seen.look` says whether the first look was asked and what it answered. It is never still on its way.
    pub seen: &'a Seen,
    /// The numbers of it that count, each for one topic. Without an answer of the first look there are none.
    pub numbers: &'a [Counted<'a>],
    /// The cards that were given out and not taken back.
    pub cards: &'a [Open],
}

/// What a check finds in a line.
///
/// The same line comes again when something it stands on has changed. Then the check says again all that is still right, and a
/// card that is missing goes. So what a check wants to say only once in a call it remembers together with the line.
#[derive(Default)]
pub(crate) struct Found {
    pub cards: Vec<Finding>,
    /// The ids of open cards that have their answer now: they said the agreed price again, somebody named a day that is good.
    pub answered: Vec<String>,
    /// The rules that kept it quiet, for the counts.
    pub kept_quiet: Vec<&'static str>,
}

impl Found {
    /// Whether this rule keeps a check quiet. Then it is counted.
    pub fn stays_quiet(&mut self, rule: &'static str, holds: bool) -> bool {
        let is_quiet = quiet_when(rule, holds);
        if is_quiet {
            self.kept_quiet.push(rule);
        }
        is_quiet
    }
}

/// A card that was given out.
pub(crate) struct Open {
    pub id: String,
    pub line_id: String,
    pub finding: Finding,
    /// Every line of this call it stands on, and every fact.
    stands_on: Vec<String>,
    facts: Vec<String>,
}

/// So long after its end a line may still wait for the second ear (1.5 s) and for the first look (1.2 s, then [`Checks::not_yet`]
/// lets it go on). The lines behind it wait with it, no longer.
const ON_ITS_WAY_MS: u64 = 3_000;

/// The rule that keeps a card back while its value is only asked for.
const ONLY_ASKED: &str = "only_asked";

/// The two rules for a card that only came with a late answer: something newer was said about its topic, or our user has closed
/// the card about this number.
const NEWER_WAS_SAID: &str = "newer_was_said";
const CLOSED_BEFORE: &str = "closed_before";

/// When the pack of the file comes late, the lines before it have their turn again: those of so long, and no more than so many
/// questions to the first look.
const BEFORE_THE_PACK_MS: u64 = 120_000;
const MOST_ASKED_AGAIN: usize = 10;

/// A yes to what they wished for in one of the last lines may be read once more. What changes farther back was said minutes ago.
const LISTENED_BACK: usize = 24;

/// Whether check 3 shows its cards. In 168 talks that were never seen before, three of six wrong cards were its own (27 December 2026). It
/// is still looked for, and what they said about the parts of a price still counts. [`Checks::with_extra_work`] has the cards whatever
/// this says. Only a build with MADAD_ALL_ON shows them: the owner's own trial.
const SHOWS_EXTRA_WORK: bool = matches!(option_env!("MADAD_ALL_ON"), Some(on) if !on.is_empty());

impl Checks {
    pub fn new() -> Self {
        Self::default()
    }

    /// The same with the cards that nobody else sees today, those of check 4 and of check 3: for their tests and their counts.
    pub fn with_days_off() -> Self {
        let mut checks = Self::default();
        checks.days.shows_days_off = true;
        checks.with_extra_work()
    }

    /// The same with the cards of check 3 alone.
    pub fn with_extra_work(mut self) -> Self {
        self.wants_extra_work = true;
        self
    }

    /// Only these checks are switched off from now on, by the numbers of their cards. They give no card, and what they have shown
    /// is taken back, so its sentence goes too. All that the lines say for the deal goes on. A number that is no check changes nothing.
    pub fn switch_off(&mut self, off: &[u8]) -> Vec<Out> {
        self.off = off.to_vec();
        let mut out = Vec::new();
        self.close(Reason::FactChanged, None, |open| off.contains(&open.finding.what.check()), &mut out);
        self.one_for_a_number(out)
    }

    // ---- the call and its file

    /// Every `call.state`, with its `at_ms`: `wall` is the time of day at that moment.
    pub fn state(&mut self, call: &CallState, at_ms: u64) -> Vec<Out> {
        let mut out = Vec::new();
        if self.known.take_state(call, at_ms) {
            // Another file: nothing of the old one is left, and no answer for it counts any more.
            self.pick += 1;
            self.days.forget();
            self.promises.forget();
            self.rules.forget();
            self.soft_yes.forget();
            self.quiet.forget();
            self.close(Reason::FileChanged, None, |_| true, &mut out);
        }
        self.one_for_a_number(out)
    }

    /// The file before this one was open until then. The last `call.state` can be older than that, and a line that ended before was
    /// not said about the new file.
    pub fn left_the_old_file(&mut self, at_ms: u64) {
        self.known.not_before(at_ms);
    }

    /// The number of the file choice. The pack is asked for with it: open one file, another, and the first one again are three.
    pub fn pick(&self) -> u32 {
        self.pick
    }

    /// The pack of the open file. One of another choice, or not newer than the one that is there, is dropped.
    ///
    /// What was said while the first one was on its way was compared with nothing, and the first look knew no topic of the file.
    /// So the newest of those lines have their turn again. The answer begins with the ones that the first look has to see for it,
    /// as in [`Self::line`]: they wait for it.
    pub fn pack(&mut self, pick: u32, pack: Pack) -> (Vec<LookId>, Vec<Out>) {
        let (mut looks, mut out) = (Vec::new(), Vec::new());
        let is_first = self.known.pack.is_none();
        let is_newer = self.known.pack.as_ref().is_none_or(|old| old.version() < pack.version());
        if pick == self.pick && self.known.file_id() == Some(pack.file_id()) && is_newer {
            let has_same_rules = self.known.pack.as_ref().is_some_and(|old| old.rules == pack.rules);
            self.known.take_pack(pack);
            // An open card stands on a deal and its proof. They may be other ones now. A private one stands on its rule alone, and
            // a line that is checked again because of it would tell of it.
            let (of_rules, others): (Vec<&Open>, Vec<&Open>) = self.cards.iter().partition(|open| has_same_rules && open.finding.is_private());
            for open in others {
                self.known.check_again(&open.line_id);
            }
            let of_rules: Vec<String> = of_rules.into_iter().map(|open| open.line_id.clone()).collect();
            if is_first {
                looks = self.ask_with_the_file();
            }
            self.go_on(&mut out);
            for line_id in of_rules {
                self.add_to_the_rule(&line_id, &mut out);
            }
        }
        (looks, self.one_for_a_number(out))
    }

    /// A newer file may know what was agreed for the number of an open private card, and that card says it too. Nothing else of its
    /// line is looked at once more: without the rule nobody would do it, so whatever came of it would tell that there is one.
    fn add_to_the_rule(&mut self, line_id: &str, out: &mut Vec<Out>) {
        let known = &self.known;
        let Some(at) = known.position(line_id).filter(|_| known.may_speak()) else { return };
        let (numbers, _) = said::counted(known, at);
        let mut values = deals::check(&Case { known, at, seen: &known.lines[at], numbers: &numbers, cards: &self.cards }).cards;
        let is_of_a_rule = |value: &Finding| self.cards.iter().any(|open| open.is_of_a_rule() && value.fact_id.is_some() && open.is_about_the_number(line_id, value));
        values.retain(|value| value.what.is_a_value_before() && is_of_a_rule(value) && !quiet::is_only_asked(known, at, value));
        for value in values {
            self.give(at, value, true, out);
        }
    }

    /// The first pack of the file is there: the newest lines are checked again, and the first look sees them with its topics.
    fn ask_with_the_file(&mut self) -> Vec<LookId> {
        let mut looks = Vec::new();
        let now = self.known.lines.last().map_or(0, Seen::end_ms);
        for at in (0..self.known.lines.len()).rev() {
            let seen = &mut self.known.lines[at];
            if seen.end_ms() + BEFORE_THE_PACK_MS < now || looks.len() >= MOST_ASKED_AGAIN {
                break;
            }
            (seen.is_checked, seen.look, seen.again, seen.is_late) = (false, Looked::NotAsked, true, false);
            seen.yes = OurYes::default();
            if let Step::Look(id) = self.ask(at) {
                looks.push(id);
            }
        }
        looks.reverse();
        looks
    }

    /// The deal of this call, whenever it changed. What both sides said yes to wins over the pack.
    pub fn deal(&mut self, agreed: &Agreed) -> Vec<Out> {
        let mut out = Vec::new();
        if agreed.file_id.as_deref() == self.known.file_id() {
            let deals = agreed.items.iter().filter_map(|item| {
                let deal = item.deal.as_ref()?;
                Some((item.topic.id.clone(), Deal { value: deal.value.clone(), proof: Proofs::new(deal.proof.iter().cloned())? }))
            });
            // Both said yes to another value: a card about it has its answer.
            let closed = self.known.take_deals(deals.collect());
            let now = self.known.lines.len().checked_sub(1);
            // But for the card that our own yes has raised a moment ago: that yes is the new deal, and our user has to see what it changed.
            let by_our_yes: Vec<String> = self.cards.iter().filter(|open| self.came_by_our_yes(open)).map(|open| open.id.clone()).collect();
            let is_closed = |open: &Open| !by_our_yes.contains(&open.id) && closed.iter().any(|topic| open.finding.is_about(topic));
            self.close(Reason::Answered, now, is_closed, &mut out);
            // What was only asked for may be the deal now, also when nobody here has heard our yes.
            for seen in self.known.lines.iter_mut().filter(|seen| seen.kept_quiet.contains(&ONLY_ASKED)) {
                seen.is_checked = false;
            }
            self.go_on(&mut out);
        }
        self.one_for_a_number(out)
    }

    // ---- the lines

    /// Every message with a finished line in it, also when only its state changed.
    pub fn line(&mut self, line: &Line) -> (Step, Vec<Out>) {
        let mut out = Vec::new();
        let at = self.take_line(line, &mut out);
        let mut step = Step::Quiet;
        if let Some(at) = at {
            self.check_the_question_before(at);
            self.check_the_soft_yes(at);
            step = self.ask(at);
        }
        self.go_on(&mut out);
        // Farther back than this nobody asks about a line again, and a call has thousands of them.
        if let Some(old) = self.known.lines.len().checked_sub(LISTENED_BACK + 1).map(|at| &mut self.known.lines[at]).filter(|old| !old.is_asked_about()) {
            old.yes.forget_the_others();
        }
        (step, self.one_for_a_number(out))
    }

    pub fn line_gone(&mut self, line_id: &str) -> Vec<Out> {
        let mut out = Vec::new();
        if let Some(at) = self.known.position(line_id) {
            self.take_back(at, None, Reason::LineGone, &mut out);
            self.check_the_question_before(at);
            self.known.lines.remove(at);
            self.go_on(&mut out);
        }
        self.one_for_a_number(out)
    }

    /// What our side says next decides whether their question before it was only one (`quiet::is_only_asked`). A line of theirs
    /// decides it too when it comes late and ours stands behind it already.
    fn check_the_question_before(&mut self, at: usize) {
        if self.known.lines[at].line.side != Side::Me && at + 1 == self.known.lines.len() {
            return;
        }
        let spoken = self.known.lines[..at].iter().filter(|seen| seen.is_spoken());
        let is_open = |seen: &Seen| self.cards.iter().any(|open| open.line_id == seen.line.id && self.came_by_our_yes(open));
        let questions: Vec<String> = spoken.filter(|seen| seen.kept_quiet.contains(&ONLY_ASKED) || is_open(seen)).map(|seen| seen.line.id.clone()).collect();
        questions.iter().for_each(|id| self.known.check_again(id));
    }

    /// Line `at` names a day: a soft yes that was still without one may have it now.
    fn check_the_soft_yes(&mut self, at: usize) {
        if soft_yes::names_a_day(&self.known.lines[at]) {
            self.known.lines.iter_mut().filter(|seen| seen.no_day.is_some()).for_each(|seen| seen.is_checked = false);
        }
    }

    /// They only asked for the value of this card, and our user said yes to it.
    fn came_by_our_yes(&self, open: &Open) -> bool {
        self.known.line(&open.line_id).is_some_and(|seen| quiet::is_asked_for(&self.known, seen, &open.finding))
    }

    /// Its place among the lines. `None`: there is nothing new in it.
    fn take_line(&mut self, line: &Line, out: &mut Vec<Out>) -> Option<usize> {
        if line.state == State::Moving {
            return None;
        }
        let at = self.known.position(&line.id);
        if at.is_some_and(|at| line.rev <= self.known.lines[at].line.rev) {
            return None;
        }
        let mut seen = Seen::new(line);
        let Some(at) = at else {
            if self.known.is_too_old(&seen) {
                return None;
            }
            self.counts.lines += u32::from(seen.is_spoken());
            let at = self.known.add(seen);
            return self.make_room(at, out);
        };
        let old = &self.known.lines[at];
        let is_same = old.hash == seen.hash;
        // The same words have the same facts.
        let is_clear = |fact: &Fact| fact.state == State::Clear;
        let changes = || old.line.facts.iter().zip(&seen.line.facts).filter(|(old, new)| is_clear(old) != is_clear(new));
        let doubted: Vec<String> = changes().filter(|(old, _)| is_clear(old)).map(|(old, _)| old.id.clone()).collect();
        let is_changed = changes().next().is_some();
        // What stood on it goes before anything new comes.
        if !is_same || !seen.counts() {
            self.take_back(at, None, Reason::FactChanged, out);
        } else if !doubted.is_empty() {
            self.take_back(at, Some(&doubted), Reason::FactChanged, out);
        }
        let old = &mut self.known.lines[at];
        // An answer belongs to words. It is still good when only a state changed, a translation came, or somebody found a name in them.
        if old.asks == seen.asks {
            seen.look = std::mem::replace(&mut old.look, Looked::NotAsked);
            if !is_same {
                seen.look.move_facts(|fact| seen.line.facts.iter().position(|new| new.id == old.line.facts[fact].id));
            }
            seen.yes = std::mem::take(&mut old.yes);
            seen.again = old.again;
            seen.is_late = old.is_late;
            seen.closed = std::mem::take(&mut old.closed);
        }
        if is_same {
            seen.waits = old.waits;
            seen.is_checked = old.is_checked && !is_changed;
            seen.said = std::mem::take(&mut old.said);
            seen.no_day = old.no_day.take();
            seen.kept_quiet = std::mem::take(&mut old.kept_quiet);
            seen.held_back = std::mem::take(&mut old.held_back);
        }
        (seen.cards, seen.private_cards) = (old.cards, old.private_cards);
        *old = seen;
        self.make_room(at, out)
    }

    /// A call has room for so many lines, then the oldest are forgotten. The answer: where line `at` stands now.
    fn make_room(&mut self, at: usize, out: &mut Vec<Out>) -> Option<usize> {
        at.checked_sub(self.forget(ROOM, out))
    }

    /// How many lines went.
    fn forget(&mut self, room: usize, out: &mut Vec<Out>) -> usize {
        let gone = self.known.forget_oldest(room);
        if !gone.is_empty() {
            // Nothing that happens to such a line could take its card back any more.
            self.close(Reason::LineGone, None, |open| open.stands_on.iter().any(|id| gone.contains(id)), out);
        }
        gone.len()
    }

    /// A line that ended before this moment of the recording is of no use any more: it is forgotten, or it was said about another
    /// file. Whoever keeps lines beside the checks can let it go too.
    pub fn begins_ms(&self) -> u64 {
        self.known.begins_ms()
    }

    /// About the memory of the lines that are kept: all of the call but those that are forgotten.
    pub fn kept_bytes(&self) -> usize {
        self.known.bytes()
    }

    /// Whoever has many calls has less room for one of them than its [`ROOM`]: the oldest lines go until the others take at
    /// most `room`, and a tenth more.
    pub fn keep_within(&mut self, room: usize) -> Vec<Out> {
        let mut out = Vec::new();
        self.forget(room, &mut out);
        out
    }

    /// Asks for the first look when the line needs it: once for the same words, and already before the second ear has answered.
    fn ask(&mut self, at: usize) -> Step {
        let seen = &self.known.lines[at];
        let is_new = matches!(seen.look, Looked::NotAsked) && seen.may_be_asked() && !self.known.is_off();
        if !is_new {
            return Step::Quiet;
        }
        // Our line may be the yes to something that they only asked for.
        let wishes = quiet::wishes(&self.known, at, ONLY_ASKED);
        if !(said::matters(&self.known, seen) || self.days.asks(&self.known, seen) || self.promises.asks(&self.known, seen) || quiet::may_answer(&self.known, at, &wishes)) {
            return Step::Quiet;
        }
        self.counts.looks += 1;
        let seen = &mut self.known.lines[at];
        (seen.look, seen.yes) = (Looked::Waiting, OurYes::default());
        seen.yes.ask(wishes, false);
        Step::Look(self.look_id(at))
    }

    /// Our lines that the first look has to read once more, or now after all. An answer is one to what it has seen, and more may be known since:
    /// they were still talking when our user said "okay", and that line is finished only now · it is heard as something else · only the first
    /// look could tell that they wished for it, and its answer came after our "okay". Until the new answer is there, the old one is no yes to
    /// that wish ([`quiet::our_yes`]). Whoever asks takes these after everything that he has told the checks.
    pub fn ask_again(&mut self) -> Vec<LookId> {
        let waits_for_a_yes = |at: &usize| self.known.lines[*at].kept_quiet.contains(&ONLY_ASKED);
        let last = self.known.lines.len().saturating_sub(LISTENED_BACK)..self.known.lines.len();
        let mut ours: Vec<usize> = last.filter(waits_for_a_yes).flat_map(|at| quiet::ours_behind(&self.known, at)).collect();
        ours.sort_unstable();
        ours.dedup();
        ours.into_iter().filter_map(|at| self.ask_once_more(at)).collect()
    }

    fn ask_once_more(&mut self, at: usize) -> Option<LookId> {
        let seen = &self.known.lines[at];
        if !seen.may_be_asked() || self.known.is_off() {
            return None;
        }
        let wishes = quiet::wishes(&self.known, at, ONLY_ASKED);
        let is_new = |wish: &Wish| !seen.yes.wishes.iter().any(|asked| asked.is_same(wish));
        if !wishes.iter().any(is_new) || !quiet::may_answer(&self.known, at, &wishes) {
            return None;
        }
        let seen = &mut self.known.lines[at];
        let is_open = seen.is_asked_about();
        match seen.look {
            // The new question stands in the place of the old one.
            Looked::Waiting | Looked::Slow => {}
            Looked::NotAsked => (seen.look, seen.is_checked) = (Looked::Waiting, false),
            // The line has gone the way without the model. It may still have its answer.
            Looked::Late => seen.look = Looked::Slow,
            Looked::Fits(_) | Looked::Answer(_) => seen.yes.is_asked_again = true,
            // Nothing in such a line is believed.
            Looked::Lies => return None,
        }
        seen.yes.ask(wishes, is_open);
        self.counts.looks += 1;
        Some(self.look_id(at))
    }

    fn look_id(&self, at: usize) -> LookId {
        let seen = &self.known.lines[at];
        LookId { line_id: seen.line.id.clone(), words: seen.asks, pick: self.pick, again: seen.again, wishes: seen.yes.hash() }
    }

    // ---- the first look

    #[cfg(test)]
    pub(crate) fn known(&self) -> &Known {
        &self.known
    }

    /// The data part of the question to the model. Nothing else writes one.
    pub fn question(&self, id: &LookId) -> Option<LookQuestion> {
        look::question(&self.known, self.waiting(id)?)
    }

    /// Somebody still needs the answer.
    pub fn needs(&self, id: &LookId) -> bool {
        self.waiting(id).is_some()
    }

    /// What every question about the open file begins with. A model that has read it once answers the first real one sooner.
    /// `None`: no file, or nothing is known of it yet.
    pub fn file_part(&self) -> Option<String> {
        self.known.pack.as_ref().map(|_| look::file_part(&self.known))
    }

    /// The answer. For other words, another file or a question that is over, it is dropped.
    pub fn look(&mut self, id: &LookId, answer: Look) -> Vec<Out> {
        let mut out = Vec::new();
        if let Some(at) = self.waiting(id) {
            let fitting = look::read(&answer, &self.known, &self.known.lines[at]);
            *(if fitting.is_some() { &mut self.counts.answers } else { &mut self.counts.lies }) += 1;
            let seen = &mut self.known.lines[at];
            seen.yes.answered(fitting.as_ref().map_or(&[], |fitting| &fitting.yes_to));
            // The line itself was read before.
            if !std::mem::take(&mut seen.yes.is_asked_again) {
                let is_late = matches!(seen.look, Looked::Slow);
                seen.look = match fitting {
                    Some(fitting) => {
                        seen.bytes += fitting.bytes();
                        Looked::Fits(Box::new(fitting))
                    }
                    // What the line said without a model does not hang on the answer.
                    None if is_late => Looked::Late,
                    None => Looked::Lies,
                };
                seen.is_compared = false;
                seen.explains_now();
                if is_late && matches!(seen.look, Looked::Fits(_)) {
                    (seen.is_late, seen.is_checked) = (true, false);
                    self.known.check_all_after(at);
                }
            }
            // It may be our yes to what they asked for.
            if !self.known.lines[at].yes.in_question().is_empty() {
                self.check_the_question_before(at);
            }
            self.go_on(&mut out);
        }
        self.one_for_a_number(out)
    }

    /// No answer yet. The line and those behind it wait no longer and go the way without the model, but [`Self::look`] still takes
    /// the answer: it may add what only a model sees, and take back what it knows better.
    pub fn not_yet(&mut self, id: &LookId) -> Vec<Out> {
        let mut out = Vec::new();
        if let Some(at) = self.waiting(id).filter(|at| matches!(self.known.lines[*at].look, Looked::Waiting)) {
            (self.known.lines[at].look, self.known.lines[at].is_compared) = (Looked::Slow, false);
            self.go_on(&mut out);
        }
        self.one_for_a_number(out)
    }

    /// No answer: too late, down, refused, or no JSON. What comes later for it is dropped.
    pub fn no_look(&mut self, id: &LookId) -> Vec<Out> {
        let mut out = Vec::new();
        // Only the yes was asked about once more: nobody has read it, and the line stays as it is.
        if let Some(at) = self.waiting(id).filter(|at| !std::mem::take(&mut self.known.lines[*at].yes.is_asked_again)) {
            (self.known.lines[at].look, self.known.lines[at].is_compared) = (Looked::Late, false);
            self.known.lines[at].explains_now();
            self.go_on(&mut out);
        }
        self.one_for_a_number(out)
    }

    fn waiting(&self, id: &LookId) -> Option<usize> {
        let at = self.known.position(&id.line_id).filter(|_| id.pick == self.pick)?;
        let seen = &self.known.lines[at];
        (seen.is_asked_about() && seen.asks == id.words && seen.again == id.again && seen.yes.hash() == id.wishes).then_some(at)
    }

    // ---- our user

    /// The card came back in the stream: our user can see it.
    pub fn shown(&mut self, card_id: &str) {
        for id in self.behind(card_id) {
            self.quiet.shown(&self.known, &id);
        }
    }

    /// The recording app has taken the card away already.
    pub fn tap(&mut self, card_id: &str, tap: Tap) -> Vec<Out> {
        let ids = self.behind(card_id);
        for id in &ids {
            self.quiet.tapped(&self.known, id, tap);
            if let Some(open) = self.cards.iter().find(|open| open.id == *id) {
                self.known.has_left(&open.line_id, open.finding.fact_id.as_ref());
            }
        }
        self.cards.retain(|open| !ids.contains(&open.id));
        self.under.retain(|(id, _)| !ids.contains(id));
        self.outside.retain(|id| id != card_id);
        Vec::new()
    }

    /// This card and all that it speaks for.
    fn behind(&self, card_id: &str) -> Vec<String> {
        let under = self.under.iter().filter(|(_, by)| by == card_id).map(|(id, _)| id.clone());
        std::iter::once(card_id.to_string()).chain(under).collect()
    }

    /// `card.day`: our user takes another day of the week on the card. The same card with this day, or nothing.
    pub fn day(&mut self, card_id: &str, date: &str) -> Vec<Out> {
        let card = self.cards.iter().find(|open| open.id == card_id).and_then(|open| {
            let What::DayOff(card, proofs) = &open.finding.what else { return None };
            let what = What::DayOff(self.days.day(&self.known, card, date)?, proofs.clone());
            Finding { what, ..open.finding.clone() }.card(card_id, self.known.line(&open.line_id)?, &self.known)
        });
        card.map(Out::Card).into_iter().collect()
    }

    /// How often it spoke, and which rule kept it quiet. Never a word, a name or a value.
    pub fn counts(&self) -> Counts {
        self.counts.clone()
    }

    // ---- one line after the other

    /// Checks every line whose turn has come, in the order of speech. A card that waits for what a later line means has its turn once
    /// more when that line had its own.
    fn go_on(&mut self, out: &mut Vec<Out>) {
        self.in_turn(out);
        let waiting = self.known.lines.iter_mut().filter(|seen| seen.waits);
        if waiting.map(|seen| seen.is_checked = false).count() > 0 {
            self.in_turn(out);
        }
        self.make_way(out);
    }

    /// A card goes when its side has said a later number that may be about the same thing, and that line brought nothing better. It
    /// comes back when the number was about something else.
    fn make_way(&mut self, out: &mut Vec<Out>) {
        // Only the lines with something new in them: a call has thousands.
        let new: Vec<usize> = (0..self.known.lines.len()).filter(|at| !self.known.lines[*at].is_compared).collect();
        let is_old = |open: &&Open| quiet_when(NEWER_WAS_SAID, self.has_newer(open, |at| new.iter().copied().filter(|n| *n > at).collect()).is_some());
        let old: Vec<String> = self.cards.iter().filter(is_old).map(|open| open.id.clone()).collect();
        old.iter().for_each(|id| self.quiet.makes_way(id));
        self.close(Reason::FactChanged, None, |open| old.contains(&open.id), out);
        for at in new {
            // Before its turn it may still answer a card, and what stands then has to look at it once more.
            let seen = &mut self.known.lines[at];
            seen.is_compared = !matches!(seen.look, Looked::Waiting) && (seen.is_checked || !seen.counts());
        }
    }

    /// The same for the card of a rule and the card about the value, when both are about one number: "5,000 is too much" leaves both.
    fn has_newer(&self, open: &Open, later: impl Fn(usize) -> Vec<usize>) -> Option<bool> {
        let of_the_value = |other: &&Open| other.finding.what.is_a_value_before() && other.is_about_the_number(&open.line_id, &open.finding);
        let finding = self.cards.iter().find(of_the_value).map_or(&open.finding, |other| &other.finding);
        let at = self.known.position(&open.line_id)?;
        newer::number(&self.known, at, later(at).into_iter(), finding, newer::Card::Open)
    }

    fn in_turn(&mut self, out: &mut Vec<Out>) {
        // The lines from before their file came are old already, so all of them have their turn together: a price that was put
        // right a moment later has no card.
        if self.known.lines.iter().any(|seen| seen.again && matches!(seen.look, Looked::Waiting)) {
            return;
        }
        let now = self.known.lines.last().map_or(0, Seen::end_ms);
        for at in 0..self.known.lines.len() {
            let seen = &self.known.lines[at];
            if seen.is_on_its_way() && now < seen.end_ms() + ON_ITS_WAY_MS {
                return;
            }
            if !seen.is_checked && seen.counts() && !matches!(seen.look, Looked::Waiting) {
                self.check(at, out);
            }
        }
    }

    fn check(&mut self, at: usize, out: &mut Vec<Out>) {
        self.known.take_topics(at, &mut self.topics);
        self.known.lines[at].is_checked = true;
        let known = &self.known;
        let (numbers, mut kept_quiet) = said::counted(known, at);
        let said = said::said(known, at, &numbers);
        let (mut findings, mut answered) = (Vec::new(), Vec::new());
        let mut no_day = None;
        // An answer that does not fit its question: the whole line stays quiet.
        if known.may_speak() && !matches!(known.lines[at].look, Looked::Lies) {
            let case = Case { known, at, seen: &known.lines[at], numbers: &numbers, cards: &self.cards };
            for found in [deals::check(&case), self.days.check(&case), self.promises.check(&case), self.rules.check(&case)] {
                findings.extend(found.cards);
                answered.extend(found.answered);
                kept_quiet.extend(found.kept_quiet);
            }
            no_day = self.soft_yes.check(&case, &mut kept_quiet);
        }
        // Right, but nobody has said it.
        findings.retain(|finding| {
            let is_asked = quiet_when(ONLY_ASKED, quiet::is_only_asked(&self.known, at, finding));
            kept_quiet.extend(is_asked.then_some(ONLY_ASKED));
            !is_asked
        });
        let mut waits = false;
        let is_late = self.known.lines[at].is_late;
        findings.retain(|finding| {
            let late = is_late.then(|| self.comes_too_late(at, finding, &mut waits)).flatten();
            // The very card that is on the screen stays as it is. As soon as anything of it changes, it would come again.
            let open = self.cards.iter().find(|open| open.line_id == self.known.lines[at].line.id && open.finding == *finding);
            let later = || at + 1..self.known.lines.len();
            let card = if self.quiet.is_away(&self.known.lines[at], finding) { newer::Card::Away } else { newer::Card::New };
            let newer = open.map_or_else(|| newer::number(&self.known, at, later(), finding, card), |open| self.has_newer(open, |_| later().collect()));
            // A later line that had a card about it keeps this one back by itself (`said_before_that`).
            let newer = newer.filter(|_| late.is_none() && !self.quiet.is_said_before(&self.known.lines[at], finding));
            waits |= newer == Some(true);
            let newer = quiet_when(NEWER_WAS_SAID, newer.is_some()).then_some(NEWER_WAS_SAID);
            let Some(rule) = late.or(newer) else { return true };
            // The counts tell of no private rule.
            kept_quiet.extend((!finding.is_private()).then_some(rule));
            false
        });
        let seen = &mut self.known.lines[at];
        seen.waits = waits;
        if seen.kept_quiet != kept_quiet {
            kept_quiet.iter().for_each(|rule| self.counts.kept_quiet(rule));
            seen.kept_quiet = kept_quiet;
        }
        if !self.known.is_off() {
            self.tell(at, said, no_day, out);
        }
        self.close(Reason::Answered, Some(at), |open| answered.contains(&open.id), out);
        // The app shows the first one and lets the others wait: a word that is only explained never keeps a broken rule back.
        findings.sort_by_key(|finding| rank_of_check(finding.what.check()));
        self.show(at, findings, out);
    }

    /// Line `at` was understood late. A card of it that is open already goes on. A new one comes only when nobody has said anything
    /// newer about its topic, and no card about this number has left already. `waits`: a newer number is still being looked at. When
    /// it was about something else, the card comes.
    fn comes_too_late(&self, at: usize, finding: &Finding, waits: &mut bool) -> Option<&'static str> {
        let seen = &self.known.lines[at];
        let is_it = |open: &Open| open.line_id == seen.line.id && (quiet::is_about_the_same(&open.finding, finding) || finding.fact_id.is_some() && open.finding.fact_id == finding.fact_id);
        if quiet_when(CLOSED_BEFORE, finding.fact_id.as_ref().is_some_and(|fact| seen.closed.contains(fact))) {
            return Some(CLOSED_BEFORE);
        }
        // One that had to go for a moment is no new one either.
        if self.cards.iter().any(is_it) || self.quiet.is_away(seen, finding) {
            return None;
        }
        // Our yes to it stands behind what was said before it: "With ten? No." and then "ten it is, because it's you". A mere "okay" that nobody has
        // read does not: it is one to the newest thing.
        let is_sure = |yes: &usize| quiet::is_a_sure_yes_to(&self.known, &self.known.lines[*yes], finding);
        let since = quiet::our_yes(&self.known, at, finding).filter(is_sure).unwrap_or(at) + 1;
        // Our "okay, so 4,000" once more says nothing newer.
        let is_it_again = |later: &Seen| later.line.side == Side::Me && quiet::is_our_yes(&self.known, later, finding);
        let mut later = self.known.lines.iter().enumerate().skip(since).filter(|(_, later)| later.is_spoken() && !is_it_again(later));
        let names_it = |later: &Seen| later.numbers().next().is_some() && self.known.named(later).iter().any(|named| finding.is_about(&named.topic.id));
        let is_newer = |later: &Seen| later.said.iter().any(|said| finding.is_about(&said.topic.id)) || names_it(later);
        let goes_back = |n: usize, later: &Seen| quiet::goes_back(later, quiet::answers_another_question(&self.known, n));
        let is_newer = later.any(|(n, later)| is_newer(later) || goes_back(n, later));
        let number = newer::number(&self.known, at, since..self.known.lines.len(), finding, newer::Card::Late).filter(|_| !is_newer);
        *waits |= number == Some(true);
        quiet_when(NEWER_WAS_SAID, is_newer || number.is_some()).then_some(NEWER_WAS_SAID)
    }

    /// Gives out what the line says for its topics. The lines behind it are checked again: a bare number of theirs may mean
    /// something else now. Its soft yes goes the same way, and means nothing to any other line.
    fn tell(&mut self, at: usize, said: Vec<Said>, no_day: Option<NoDay>, out: &mut Vec<Out>) {
        let seen = &mut self.known.lines[at];
        let is_other = seen.said != said;
        if seen.said.iter().any(|old| !said.contains(old)) {
            seen.said.clear();
            seen.no_day = None;
            out.push(Out::Unsaid(seen.line.id.clone()));
        } else if seen.no_day.is_some() && seen.no_day != no_day {
            seen.no_day = None;
            out.push(Out::NoDayGone(seen.line.id.clone()));
        }
        out.extend(said.iter().filter(|new| !seen.said.contains(new)).cloned().map(Out::Said));
        if let Some(NoDay { topic }) = no_day.as_ref().filter(|_| seen.no_day.is_none()) {
            out.push(Out::NoDay { line_id: seen.line.id.clone(), topic: topic.clone() });
        }
        (seen.said, seen.no_day) = (said, no_day);
        if is_other {
            self.known.check_again_after(at);
        }
    }

    /// Gives out the cards of the line, and takes back those of it that are not right any more.
    fn show(&mut self, at: usize, findings: Vec<Finding>, out: &mut Vec<Out>) {
        let line_id = self.known.lines[at].line.id.clone();
        self.close(Reason::FactChanged, None, |open| open.line_id == line_id && !findings.contains(&open.finding), out);
        for finding in findings {
            let is_private = finding.is_private();
            self.give(at, finding, is_private, out);
        }
    }

    /// Gives out one card of the line. `by_a_rule`: without a rule of our user it would not come, so its id has a number of its own,
    /// and it is in no count.
    fn give(&mut self, at: usize, finding: Finding, by_a_rule: bool, out: &mut Vec<Out>) {
        let is_hidden = self.is_hidden(&finding);
        let seen = &self.known.lines[at];
        let line_id = seen.line.id.clone();
        if self.cards.iter().any(|open| open.line_id == line_id && open.finding == finding) {
            return;
        }
        let (is_new, id) = match self.quiet.speaks(&self.known, seen, &finding) {
            Ok(Some(instead_of)) => (false, instead_of),
            Ok(None) if by_a_rule => (true, format!("card-{line_id}-own-{}", seen.private_cards + 1)),
            Ok(None) => (true, format!("card-{line_id}-{}", seen.cards + 1)),
            Err(rule) => {
                // The counts go into the log of the server: nothing of a rule is in them.
                let held_back = &mut self.known.lines[at].held_back;
                if !by_a_rule && !is_hidden && !held_back.contains(&rule) {
                    held_back.push(rule);
                    self.counts.kept_quiet(rule);
                }
                return;
            }
        };
        let Some(card) = finding.card(&id, seen, &self.known) else { return };
        if is_hidden {
            // It was said, so the card about the value before it speaks of nothing any more. "Can the app be included?" says nothing yet.
            if !matches!(seen.act(), Some((Act::Question, _))) {
                self.close(Reason::Answered, Some(at), |open| quiet::is_about_the_same(&open.finding, &finding), out);
            }
            return;
        }
        self.cards.retain(|open| open.id != id);
        // One thing, one card: what our own yes raised goes when the next value comes.
        self.close(Reason::Answered, Some(at), |open| quiet::is_about_the_same(&open.finding, &finding), out);
        self.quiet.given(&id, &self.known.lines[at], &finding);
        if by_a_rule {
            self.known.lines[at].private_cards += u32::from(is_new);
        } else {
            self.counts.cards += u32::from(is_new);
            self.known.lines[at].cards += u32::from(is_new);
        }
        let stands_on = card.made_from.iter().map(|from| from.line_id.clone()).collect();
        let facts = finding.facts();
        self.cards.push(Open { id, line_id, finding, stands_on, facts });
        out.push(Out::Card(card));
    }

    /// Nobody is shown such a card: its check is switched off for this person, or for everybody, or it is a gift.
    fn is_hidden(&self, finding: &Finding) -> bool {
        let is_kept_back = matches!(finding.what, What::Extra { is_a_gift, .. } if is_a_gift || !SHOWS_EXTRA_WORK && !self.wants_extra_work);
        self.off.contains(&finding.what.check()) || is_kept_back
    }

    // ---- taking back

    /// What the line said counts no more, and every card that stands on it goes: on the line, or only on these facts of it.
    fn take_back(&mut self, at: usize, facts: Option<&[String]>, reason: Reason, out: &mut Vec<Out>) {
        let id = self.known.lines[at].line.id.clone();
        let is_on = |open: &Open| facts.is_none_or(|facts| open.facts.iter().any(|fact| facts.contains(fact)));
        self.close(reason, None, |open| open.stands_on.contains(&id) && is_on(open), out);
        self.quiet.is_not_away(&self.known.lines[at]);
        let seen = &mut self.known.lines[at];
        seen.is_checked = false;
        let had_no_day = seen.no_day.take().is_some();
        if !seen.said.is_empty() {
            seen.said.clear();
            out.push(Out::Unsaid(id));
            self.known.check_again_after(at);
        } else if had_no_day {
            out.push(Out::NoDayGone(id));
        }
    }

    /// Its line is checked again, because a card may still be right on other ground. Not when it has its answer, `by` a line.
    fn close(&mut self, reason: Reason, by: Option<usize>, goes: impl Fn(&Open) -> bool, out: &mut Vec<Out>) {
        for open in self.cards.extract_if(.., |open| goes(open)) {
            if reason != Reason::Answered {
                self.known.check_again(&open.line_id);
            }
            // It had its answer: a late first look brings nothing about this number again, no card of a rule either.
            if reason == Reason::Answered {
                self.known.has_left(&open.line_id, open.finding.fact_id.as_ref());
            }
            self.quiet.gone(&open.id, reason, by.and_then(|at| self.known.lines.get(at)));
            out.push(Out::Gone(Away { id: open.id, reason }));
        }
    }

    // ---- one number, one card

    /// A number that is another one than before and breaks a rule of our user as well gives one card, not two: that of the rule,
    /// with the earlier value as its second line. In here they stay two, because each has an answer of its own: when only the rule
    /// is kept again, the card about the value stays, under the same id. Everything that leaves the checks comes through here.
    fn one_for_a_number(&mut self, out: Vec<Out>) -> Vec<Out> {
        let old = std::mem::take(&mut self.under);
        let had = std::mem::take(&mut self.outside);
        for rule in self.cards.iter().filter(|open| open.is_of_a_rule() && open.finding.fact_id.is_some()) {
            let same = self.cards.iter().filter(|open| open.is_of_the_number(rule));
            // The one that our user sees already goes on. A new one takes the id of the value, whose card stays longer.
            let Some(first) = same.clone().min_by_key(|open| (!had.contains(&open.id), open.is_of_a_rule())) else { continue };
            for open in same.filter(|open| open.id != first.id) {
                if self.under.iter().all(|(id, _)| *id != open.id) {
                    self.under.push((open.id.clone(), first.id.clone()));
                }
            }
        }
        let by = |pairs: &[(String, String)], id: &str| pairs.iter().find(|(under, _)| under == id).map(|(_, by)| by.clone());
        self.outside = self.cards.iter().map(|open| open.id.clone()).filter(|id| by(&self.under, id).is_none()).collect();
        // Two cards that our user sees have become one.
        let replaced = had.iter().filter(|id| by(&self.under, id).is_some()).map(|id| Out::Gone(Away { id: id.clone(), reason: Reason::Replaced }));
        let mut sent: Vec<Out> = replaced.collect();
        let mut told: Vec<String> = Vec::new();
        for out in out {
            let id = match &out {
                Out::Card(card) => Some(card.item.id.clone()),
                // Nobody has seen it. The card that spoke for it says less now.
                Out::Gone(away) => by(&old, &away.id),
                _ => None,
            };
            let Some(id) = id else {
                // What comes after its end is another card with this id.
                told.retain(|id| !matches!(&out, Out::Gone(away) if away.id == *id));
                sent.push(out);
                continue;
            };
            let id = by(&self.under, &id).unwrap_or(id);
            if !told.contains(&id)
                && let Some(card) = self.as_seen(&id)
            {
                sent.push(Out::Card(card));
                told.push(id);
            }
        }
        // Another card spoke for these, and it is gone.
        for (id, _) in old.iter().filter(|(id, _)| self.outside.contains(id)) {
            if !told.contains(id) {
                sent.extend(self.as_seen(id).map(Out::Card));
            }
        }
        // One that came and went in the same step was on no screen: of a price that was put right a moment later nobody hears.
        let mut at = 0;
        while at < sent.len() {
            let Out::Gone(away) = &sent[at] else {
                at += 1;
                continue;
            };
            if had.contains(&away.id) {
                at += 1;
                continue;
            }
            let came = sent[..at].iter().rposition(|out| matches!(out, Out::Card(card) if card.item.id == away.id));
            sent.remove(at);
            if let Some(came) = came {
                sent.remove(came);
                at -= 1;
            }
        }
        sent
    }

    /// The card as our user sees it, with everything it speaks for.
    fn as_seen(&self, id: &str) -> Option<FromChecks<Card>> {
        let ids = self.behind(id);
        let of = |open: &Open| open.finding.card(id, self.known.line(&open.line_id)?, &self.known);
        let one = |is_of_a_rule: bool| self.cards.iter().find(|open| ids.contains(&open.id) && open.is_of_a_rule() == is_of_a_rule).and_then(of);
        match (one(true), one(false)) {
            (Some(rule), Some(price)) => Some(together(rule, price)),
            (rule, price) => rule.or(price),
        }
    }
}

impl Open {
    fn is_of_a_rule(&self) -> bool {
        matches!(self.finding.what, What::YourRule { .. })
    }

    /// Whether it speaks about the number that this card of a rule is about: another rule, or the value before.
    fn is_of_the_number(&self, rule: &Open) -> bool {
        (self.is_of_a_rule() || self.finding.what.is_a_value_before()) && self.is_about_the_number(&rule.line_id, &rule.finding)
    }

    fn is_about_the_number(&self, line_id: &str, other: &Finding) -> bool {
        self.line_id == line_id && self.finding.fact_id == other.fact_id
    }
}

#[cfg(test)]
mod tests {
    use madad_record::record::Worth;
    use serde_json::{Value, json};

    use super::*;

    fn percent(value: u32) -> Worth {
        serde_json::from_value(json!({"kind": "percent", "value": value})).expect("a value")
    }

    fn line(id: &str, rev: u32, start_ms: u64, text: &str, state: &str) -> Line {
        let (side, n) = id.split_once('-').expect("an id like them-5");
        let to = text.find('.').expect("a number and a dot");
        let fact = json!({"id": format!("{id}/f1"), "kind": "percent", "value": 1, "state": state, "in_shown": [0, to]});
        let line = json!({"id": id, "side": side, "n": n.parse::<u32>().expect("a number"), "rev": rev, "state": state, "start_ms": start_ms, "end_ms": start_ms + 900, "lang": "en",
                          "ears": 2, "shown": {"text": text, "from": "ear1"}, "facts": [fact]});
        serde_json::from_value(line).expect("a line")
    }

    fn open_call() -> Checks {
        let mut checks = Checks::new();
        checks.state(&state("p_test"), 0);
        for line in [line("them-1", 1, 0, "Fifty percent. That is good.", "clear"), line("them-2", 1, 60_000, "Thirty percent. Now.", "clear")] {
            checks.line(&line);
        }
        checks
    }

    fn state(file_id: &str) -> CallState {
        let side = json!({"lang": "en"});
        serde_json::from_value(json!({"contract": "1.3.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-22T11:00:00+03:00", "level": "needed",
                                      "sides": {"me": side, "them": side}, "file_id": file_id}))
        .expect("a state of the call")
    }

    /// As check 2 will find it: them-2 says 30 percent, them-1 said 50.
    fn finding(checks: &Checks) -> Finding {
        let proof = Proofs::new(checks.known.lines[0].quote(Some(0))).expect("a proof that opens");
        Finding { topic: None, fact_id: Some("them-2/f1".into()), what: What::SameCall { before: percent(50), now: percent(30), proof } }
    }

    fn show(checks: &mut Checks, findings: Vec<Finding>) -> Vec<Value> {
        let mut out = Vec::new();
        checks.show(1, findings, &mut out);
        // As everything that leaves the checks.
        sent(checks.one_for_a_number(out))
    }

    fn sent(out: Vec<Out>) -> Vec<Value> {
        out.iter().map(|out| serde_json::to_value(out).expect("it can be sent")).collect()
    }

    fn gone(id: &str, reason: &str) -> Value {
        json!({"gone": {"id": id, "reason": reason}})
    }

    #[test]
    fn a_card_says_where_it_comes_from() {
        let mut checks = open_call();
        let one = finding(&checks);
        let card = json!({"card": {
            "made_from": [{"line_id": "them-2", "text": "Thirty percent. Now."}, {"line_id": "them-1", "text": "Fifty percent. That is good."}],
            "item": {
                "id": "card-them-2-1", "check": 2, "level": "amber", "title_key": "check.changed_in_call", "file_id": "p_test",
                "vars": {"before": {"kind": "percent", "value": 50}, "now": {"kind": "percent", "value": 30}},
                "proof": [{"kind": "this_call", "line_id": "them-1", "fact_id": "them-1/f1", "start_ms": 0, "end_ms": 900, "said_by": "them", "quote": "Fifty percent.", "quote_lang": "en"}],
                "why": {"line_id": "them-2", "fact_id": "them-2/f1"},
            },
        }});
        assert_eq!(show(&mut checks, vec![one.clone()]), [card]);
        assert!(show(&mut checks, vec![one]).is_empty(), "the same line again: the card is there");
        assert_eq!(show(&mut checks, vec![]), [gone("card-them-2-1", "fact_changed")], "it is not right any more");
        assert_eq!(checks.counts().cards, 1);
    }

    #[test]
    fn a_card_goes_before_what_it_stands_on() {
        // The line it comes from, and the line of its proof.
        for id in ["them-1", "them-2"] {
            let mut checks = open_call();
            let one = finding(&checks);
            show(&mut checks, vec![one.clone()]);
            let start_ms = if id == "them-1" { 0 } else { 60_000 };
            let (_, out) = checks.line(&line(id, 2, start_ms, "Fifteen percent.", "checking"));
            assert_eq!(sent(out), [gone("card-them-2-1", "fact_changed")], "{id}");
            assert!(checks.cards.is_empty());

            let mut checks = open_call();
            show(&mut checks, vec![one]);
            assert_eq!(sent(checks.line_gone(id)), [gone("card-them-2-1", "line_gone")], "{id}");
        }
    }

    #[test]
    fn a_card_of_another_file_goes_and_a_new_one_has_a_new_id() {
        let mut checks = open_call();
        let one = finding(&checks);
        show(&mut checks, vec![one.clone()]);
        assert_eq!(sent(checks.state(&state("p_other"), 70_000)), [gone("card-them-2-1", "file_changed")]);
        assert!(checks.known.lines.is_empty());

        let mut checks = open_call();
        show(&mut checks, vec![one.clone()]);
        show(&mut checks, vec![]);
        assert_eq!(show(&mut checks, vec![one.clone()])[0]["card"]["item"]["id"], "card-them-2-1", "nobody has seen it");
        checks.shown("card-them-2-1");
        show(&mut checks, vec![]);
        assert_eq!(show(&mut checks, vec![one])[0]["card"]["item"]["id"], "card-them-2-2");
        // Our user closed it: the recording app has taken it away, so nothing goes a second time.
        assert!(checks.tap("card-them-2-2", Tap::NotImportant).is_empty());
        assert!(checks.line_gone("them-2").is_empty());
    }
}
