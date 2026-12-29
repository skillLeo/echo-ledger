//! Listen again: what happens at a red line. One doubtful place goes in, and at most six seconds later it is clear, or
//! both readings and one question are there. Never one confident number that only one engine heard.
//!
//! The rules (how many votes, how much of a lead, when the judge comes, when it ends) are
//! [`madad_core::listen_again`]'s; nothing here decides them a second time. This is the machinery around them: the
//! clips, the engines and the judge at the same time, the clock, the money, the stop, and what an answer says about the
//! place.
//!
//! ```no_run
//! # use std::sync::Arc;
//! # use madad_engines::again::{Again, Clips, Highest, InCall, Limit, Place};
//! # async fn example(place: Place, clips: &dyn Clips, names: &[String], engines: Vec<Arc<dyn madad_engines::ClipEngine>>,
//! #     judges: Vec<Arc<dyn madad_engines::Judge>>) {
//! let again = Again::new(engines, judges);
//! let all_calls = Limit::new(Highest { loops: 40, micro_usd: 20_000_000 });
//! let this_call = all_calls.inside(Highest { loops: 4, micro_usd: 300_000 });
//! let done = again.listen(&place, &InCall { clips, names, limit: &this_call }, &mut |_| {}).await;
//! # let _ = done;
//! # }
//! ```
//!
//! - One loop is one future and starts no task of its own: drop it, or stop its [`Limit`], and it is over. What a vendor
//!   keeps is still deleted, by its driver.
//! - The user's own "Listen again" is the same loop with a higher [`Place::round`].
//! - An engine that wrote the ears' number and one more of the same sort says yes only when ear 1 has that one too, in this line or in the next
//!   one of the same person ([`Clips::next_line`]). When that line is not there yet, it is awaited within the same six seconds.
//! - The file of the other person has no way in: neither [`Place`] nor [`JudgeAsk`] has a field for it.

mod ballot;
mod clock;
mod limit;
mod news;
mod place;
#[cfg(all(test, feature = "testing"))]
mod whole_way;

use std::fmt;
use std::future::poll_fn;
use std::sync::{Arc, OnceLock};
use std::task::{Context, Poll, Waker};

use madad_core::compare::{is_part_in_one, year_of};
use madad_core::key_facts::Fact;
use madad_core::listen_again::{Action, Data, Doubt, LIMIT_MS, Options, Step};
use madad_core::value::Value;

use self::ballot::{Ballot, Group, JUDGE};
pub use self::clock::{Clock, Steady};
pub use self::limit::{Highest, Limit};
pub use self::news::{Checking, Counts, Done, Listen, News, Question, Reading, State, Why};
use self::place::Sameness;
pub use self::place::{Clips, Ear, Place, Side, is_apart, sound_alike};
use crate::clip::Clip;
use crate::engine::{Ask, ClipEngine, Pending, Told};
use crate::error::EngineError;
use crate::info::Info;
use crate::judge::{Bill, Choice, Judge, JudgeAsk, MAX_OUTPUT_TOKENS};
use crate::language::Language;
use crate::price::Rate;

/// At most this many names go with a clip.
const NAMES: usize = 100;

/// More tokens than the judge's instruction has without the sentence and the two readings.
const JUDGE_INPUT: u64 = 1_000;

/// The engines that may listen again. One for the whole program.
#[derive(Debug)]
pub struct Again {
    engines: Vec<Arc<dyn ClipEngine>>,
    judges: Vec<Arc<dyn Judge>>,
    clock: Arc<dyn Clock>,
    show_words: bool,
}

/// What belongs to the call.
#[derive(Clone, Copy)]
pub struct InCall<'a> {
    pub clips: &'a dyn Clips,
    /// The names of this call, the likeliest first. They go to the engines, never to the judge.
    pub names: &'a [String],
    pub limit: &'a Limit,
}

impl fmt::Debug for InCall<'_> {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "InCall({} names, {:?})", self.names.len(), self.limit)
    }
}

impl Again {
    /// Both in the order they are asked. The engine of ear 2 is among the engines: it listens again too.
    pub fn new(engines: Vec<Arc<dyn ClipEngine>>, judges: Vec<Arc<dyn Judge>>) -> Self {
        Again { engines, judges, clock: Arc::new(Steady::new()), show_words: false }
    }

    pub fn with_clock(self, clock: Arc<dyn Clock>) -> Self {
        Again { clock, ..self }
    }

    /// The setting `doubt.words` = show: an ordinary word gets its red line at once, like a price.
    pub fn show_words(self, show_words: bool) -> Self {
        Again { show_words, ..self }
    }

    /// Listens again until the place is clear, or both readings stay. `tell` hears when the red line comes and when the
    /// next listen starts; it is not called for a check that the user does not see, and never after the end.
    pub async fn listen(&self, place: &Place, call: &InCall<'_>, tell: &mut (dyn FnMut(Checking) + Send)) -> Done {
        let mut round = Round::new(self, place, call);
        let done = match call.limit.enter() {
            Ok(_pass) if place.is_too_long() => round.not_checked(Why::TooLong),
            Ok(_pass) => round.run(tell).await,
            Err(why) => round.not_checked(why),
        };
        let Counts { state, why, tries, ms, micro_usd, .. } = &done.counts;
        tracing::debug!(event = "listened_again", state = ?state, why = ?why, tries, ms, micro_usd);
        done
    }
}

/// One listen that runs.
struct Try<'a> {
    voter: String,
    /// Its row in the counts; none when there was nobody to ask.
    row: Option<usize>,
    longer: bool,
    /// What the rules want a judge to choose from; none for an engine.
    choices: Option<Vec<Option<Value>>>,
    /// The same as the two readings it was given.
    readings: [Option<Fact>; 2],
    /// What was set aside for it, from the moment its clip left.
    price: Arc<OnceLock<u64>>,
    reply: Pending<'a, Reply>,
}

/// How a listen ended.
struct Reply {
    said: Said,
    micro_usd: u64,
}

enum Said {
    Words(place::Written),
    Chose(Choice),
    /// No vote, in one word.
    Nothing(&'static str),
    /// It is off, not ready or busy, and nothing was sent: that was no listen.
    NotSent(&'static str),
}

impl Reply {
    fn nothing(why: &'static str) -> Self {
        Reply { said: Said::Nothing(why), micro_usd: 0 }
    }
}

/// What the loop waits for.
enum Event {
    Reply(usize, Reply),
    /// What ear 1 wrote in the next line.
    NextLine(String),
    TimeIsUp,
    Stopped,
}

/// An answer that is a yes only when ear 1's next line has the other number in it ([`place::NoVote::NextLine`]).
struct Waits {
    voter: String,
    row: Option<usize>,
    written: place::Written,
}

/// One loop.
struct Round<'a> {
    again: &'a Again,
    place: &'a Place,
    call: InCall<'a>,
    born: i64,
    doubt: Doubt,
    ballot: Ballot<'a>,
    /// Which engine each step of the plan is, by its voter.
    engines: Vec<(String, Arc<dyn ClipEngine>)>,
    running: Vec<Try<'a>>,
    listens: Vec<Listen>,
    /// A clip has left.
    sent: bool,
    /// A clip has not left, because its price did not fit.
    refused: bool,
    /// The engines and judges that sent nothing ([`Said::NotSent`]). They are not asked again, and are no tries.
    closed: Vec<&'static str>,
    /// Whose vote is a "no" to the others and no yes for its own number ([`place::Heard::is_only_a_no`]).
    only_no: Vec<String>,
    /// An engine wrote other numbers, and nobody can say which one is meant ([`place::NoVote::OtherNumbers`]): nothing is clear any more.
    others: bool,
    waits: Vec<Waits>,
}

impl<'a> Round<'a> {
    fn new(again: &'a Again, place: &'a Place, call: &InCall<'a>) -> Self {
        let born = again.clock.now_ms();
        let mut ballot = Ballot::new(Sameness::of(place), place.facts().any(|(_, fact)| year_of(fact).is_some()));
        let ears = [Some(&place.ear1), place.ear2.as_ref()];
        for ear in ears.into_iter().flatten() {
            ballot.put(&ear.family, ear.fact.clone());
        }
        let shown = ballot.value_of(&place.ear1.fact);
        let ear2 = place.ear2.as_ref().unwrap_or(&place.ear1);
        let options = Options {
            sounds_alike: place.sounds_alike,
            not_sure: place.ear2.is_some() && (place.quiet || place.round > 1),
            ordinary: place.is_ordinary(),
            show_words: again.show_words,
            ..Options::default()
        };
        let there = ballot.value_of(&ear2.fact);
        let mut doubt = Doubt::new(&place.line_id, &place.language, (&place.ear1.family, shown), (&ear2.family, there), born, options);
        // A quiet place with one ear only: nobody sees its first listens either ([`Round::run`]).
        doubt.silent |= place.quiet;
        let mut round = Round {
            again,
            place,
            call: *call,
            born,
            doubt,
            ballot,
            engines: Vec::new(),
            running: Vec::new(),
            listens: Vec::new(),
            sent: false,
            refused: false,
            closed: Vec::new(),
            only_no: Vec::new(),
            others: false,
            waits: Vec::new(),
        };
        round.plan();
        round
    }

    /// The rules know the order of the listens; which engines they are is the caller's choice. An engine that cannot
    /// hear this language is left out, and so is another one of a family that has listened already.
    fn plan(&mut self) {
        let mut steps: Vec<Step> = Vec::new();
        let first = if self.doubt.quiet { 1 } else { 2 };
        if !self.doubt.quiet
            && let Some(ear2) = &self.place.ear2
            && let Some(engine) = self.again.engines.iter().find(|engine| engine.info().family == ear2.family && self.hears(engine.info()))
        {
            steps.push(Step { engine: ear2.family.clone(), clip: LONGER });
            self.engines.push((ear2.family.clone(), Arc::clone(engine)));
        }
        for clip in [NORMAL, LONGER] {
            if steps.len() < first
                && let Some(engine) = self.other_engine()
            {
                let voter = engine.info().family.to_owned();
                steps.push(Step { engine: voter.clone(), clip });
                self.engines.push((voter, engine));
            }
        }
        // Also without a judge: the rules count on this step, and then nobody is asked.
        steps.push(Step { engine: JUDGE.to_owned(), clip: LONGER });
        self.doubt.plan = steps;
    }

    fn hears(&self, info: &Info) -> bool {
        info.is_built() && info.languages.contains(&Language::new(&self.place.language, false).code.as_str())
    }

    /// Whether this family has listened already, or is about to.
    fn listened(&self, family: &str) -> bool {
        let ears = [Some(&self.place.ear1), self.place.ear2.as_ref()];
        ears.into_iter().flatten().any(|ear| ear.family == family) || self.engines.iter().any(|(voter, _)| voter == family)
    }

    /// The next engine in the caller's order whose family has not listened yet.
    fn other_engine(&self) -> Option<Arc<dyn ClipEngine>> {
        self.again.engines.iter().find(|engine| self.hears(engine.info()) && !self.listened(engine.info().family)).cloned()
    }

    async fn run(&mut self, tell: &mut (dyn FnMut(Checking) + Send)) -> Done {
        let clock = Arc::clone(&self.again.clock);
        let limit = self.call.limit;
        let end = self.born.saturating_add(LIMIT_MS);
        let mut time_is_up = clock.sleep_until(end);
        let mut stopped = limit.when_stopped();
        let first = self.doubt.start(self.born);
        // From here on the red line comes as soon as an engine hears something else, except under an ordinary word.
        self.doubt.silent = self.place.is_ordinary() && !self.again.show_words;
        self.act(first, tell);
        loop {
            if self.doubt.state == "checking" && self.running.is_empty() {
                // Nobody is left who could be asked.
                self.doubt.give_up(clock.now_ms());
            }
            let is_over = self.doubt.state != "checking";
            if is_over {
                if self.waits.is_empty() || self.others || self.is_clear() {
                    break;
                }
                // Only the next line can still make it clear. Until it is there our user sees that it is not.
                if !self.doubt.red {
                    self.doubt.red = true;
                    tell(Checking { tries: self.tries() });
                }
            }
            let mut next_line = (!self.waits.is_empty()).then(|| self.call.clips.next_line(self.place.side));
            let running = if is_over { &mut [][..] } else { &mut self.running[..] };
            let event = next(running, next_line.as_mut(), &mut time_is_up, &mut stopped).await;
            let now = clock.now_ms();
            let actions = match event {
                Event::Stopped => return self.not_checked(Why::Stopped),
                // Ready together with the end, or after it: a machine that was asleep. Too late is too late.
                Event::Reply(at, reply) if now <= end => self.hear(at, reply, now),
                Event::Reply(at, reply) => {
                    let late = self.running.remove(at);
                    self.count(late.row, now, reply.micro_usd, "late");
                    self.doubt.tick(now)
                }
                Event::NextLine(text) if now <= end => self.goes_on(&text, now),
                Event::NextLine(_) | Event::TimeIsUp => {
                    time_is_up = clock.sleep_until(end);
                    self.doubt.tick(now)
                }
            };
            if now >= end {
                self.waits.clear();
            }
            self.act(actions, tell);
        }
        self.finish()
    }

    /// The listens that were started.
    fn tries(&self) -> u32 {
        u32::try_from(self.listens.len().saturating_sub(self.closed.len())).unwrap_or(u32::MAX)
    }

    /// Does what the rules ask for.
    fn act(&mut self, actions: Vec<Action>, tell: &mut (dyn FnMut(Checking) + Send)) {
        let mut news = false;
        for action in actions {
            match action.data {
                Data::StartTry { engine, clip, choices, .. } => {
                    news = true;
                    self.start(engine, clip == LONGER, choices);
                }
                Data::ShowRed { .. } => news = true,
                // What has changed at the end is read from the doubt itself.
                _ => {}
            }
        }
        // The user who asked to listen again sees it from the first moment.
        if news && self.doubt.state == "checking" && (self.doubt.red || self.place.round > 1) {
            tell(Checking { tries: self.tries() });
        }
    }

    /// A judge chooses between two readings. When a quiet check has only one (the third engine was down), another engine
    /// listens in the judge's place, and the judge stays the next one for the case that it hears something else.
    fn instead_of_the_judge(&mut self) -> Option<String> {
        let other = self.other_engine()?;
        let voter = other.info().family.to_owned();
        self.engines.push((voter.clone(), other));
        self.doubt.waiting.remove(JUDGE);
        self.doubt.waiting.insert(voter.clone());
        self.doubt.plan.push(Step { engine: JUDGE.to_owned(), clip: LONGER });
        Some(voter)
    }

    fn start(&mut self, voter: String, longer: bool, choices: Option<Vec<Option<Value>>>) {
        let (voter, choices) = match choices {
            Some(values) if values.len() < 2 => match self.instead_of_the_judge() {
                Some(other) => (other, None),
                None => (voter, Some(values)),
            },
            choices => (voter, choices),
        };
        self.ask(voter, longer, choices);
    }

    fn ask(&mut self, voter: String, longer: bool, choices: Option<Vec<Option<Value>>>) {
        let price = Arc::new(OnceLock::new());
        let mut readings = [None, None];
        let asked = match &choices {
            None => self.engines.iter().find(|(name, _)| *name == voter).map(|(_, engine)| {
                (engine.info().id, ask_engine(Arc::clone(engine), self.place, self.call, longer, Arc::clone(&price)))
            }),
            Some(values) => {
                let fact = |at: usize| values.get(at).and_then(|value| self.ballot.group(value)).and_then(|group| self.ballot.fact(&group));
                readings = [fact(0), fact(1)];
                let choices = if values.len() == 2 { place::choices(self.place, readings[0].as_ref(), readings[1].as_ref()) } else { None };
                self.judge().zip(choices).map(|(judge, choices)| {
                    (judge.info().id, ask_judge(judge, self.place, self.call, longer, choices, Arc::clone(&price)))
                })
            }
        };
        let (row, reply) = match asked {
            Some((engine, reply)) => {
                let at_ms = self.again.clock.now_ms().saturating_sub(self.born);
                self.listens.push(Listen { engine, at_ms, ms: 0, micro_usd: 0, answer: "late", right: None });
                (Some(self.listens.len() - 1), reply)
            }
            None => (None, Box::pin(std::future::ready(Reply::nothing("nobody"))) as Pending<'a, Reply>),
        };
        self.running.push(Try { voter, row, longer, choices, readings, price, reply });
    }

    /// The next one takes the place of an engine or a judge that sent nothing. False when there is no other.
    fn ask_another(&mut self, closed: &str, longer: bool, choices: Option<Vec<Option<Value>>>) -> bool {
        let voter = if choices.is_some() {
            if self.judge().is_none() {
                return false;
            }
            JUDGE.to_owned()
        } else {
            let Some(other) = self.other_engine() else {
                return false;
            };
            let voter = other.info().family.to_owned();
            self.engines.push((voter.clone(), other));
            self.doubt.waiting.remove(closed);
            self.doubt.waiting.insert(voter.clone());
            voter
        };
        self.ask(voter, longer, choices);
        true
    }

    /// The first judge in the order whose family has not listened yet; else one whose family was asked and has not voted. A
    /// judge of a family that has a vote, or that may still get one with the next line ([`Waits`]), would be the same voice once more, so it is not
    /// asked.
    fn judge(&self) -> Option<Arc<dyn Judge>> {
        let able = || self.again.judges.iter().filter(|judge| self.hears(judge.info()) && !self.closed.contains(&judge.info().id));
        let has_a_voice = |family: &str| self.ballot.has(family) || self.waits.iter().any(|one| one.voter == family);
        able().find(|judge| !self.listened(judge.info().family)).or_else(|| able().find(|judge| !has_a_voice(judge.info().family))).cloned()
    }

    /// An answer is there: a vote or none, then the rules say what comes next.
    fn hear(&mut self, at: usize, reply: Reply, now: i64) -> Vec<Action> {
        let Try { voter, row, longer, choices, readings, price, .. } = self.running.remove(at);
        if let (Said::NotSent(why), Some(id)) = (&reply.said, row.and_then(|row| self.listens.get(row)).map(|listen| listen.engine)) {
            self.count(row, now, 0, why);
            self.closed.push(id);
            if self.ask_another(&voter, longer, choices) {
                return Vec::new();
            }
            return self.doubt.heard(&voter, None, now, false);
        }
        self.sent |= price.get().is_some();
        self.refused |= matches!(reply.said, Said::Nothing("no_money" | "no_price"));
        let [one, two] = readings;
        let vote = match reply.said {
            Said::Words(written) => {
                let next_line = self.next_line();
                self.read(&voter, row, written, next_line.as_deref())
            }
            Said::Chose(Choice::A) => Ok((one, false)),
            Said::Chose(Choice::B) => Ok((two, false)),
            // Counted, so that we see how often it was right, but never a vote.
            Said::Chose(Choice::Other(_)) => Err("other"),
            Said::Chose(Choice::CannotTell) => Err("cannot_tell"),
            Said::Nothing(why) | Said::NotSent(why) => Err(why),
        };
        let (answer, value) = self.take(&voter, vote);
        self.count(row, now, reply.micro_usd, answer);
        let ok = value.is_some();
        self.doubt.heard(&voter, value.flatten(), now, ok)
    }

    /// What an engine's words say about the place, and whether that is only a "no" to the others. One that needs ear 1's next line is kept
    /// until that is there.
    fn read(&mut self, voter: &str, row: Option<usize>, written: place::Written, next_line: Option<&str>) -> Result<(Option<Fact>, bool), &'static str> {
        let heard = place::heard_at(self.place, &written, next_line);
        // It listened once more: what it said before counts no more.
        self.waits.retain(|other| other.voter != voter);
        heard.map(|heard| (heard.vote, heard.is_only_a_no)).map_err(|why| {
            self.others |= why == place::NoVote::OtherNumbers;
            if why == place::NoVote::NextLine {
                self.waits.push(Waits { voter: voter.to_owned(), row, written });
            }
            why.name()
        })
    }

    /// Ear 1's next line, when it is there at this moment. Asked for anew each time: a line may be taken back.
    fn next_line(&self) -> Option<String> {
        let mut next_line = self.call.clips.next_line(self.place.side);
        match next_line.as_mut().poll(&mut Context::from_waker(Waker::noop())) {
            Poll::Ready(text) => Some(text),
            Poll::Pending => None,
        }
    }

    /// The next line is there: who waited for it has a vote now, or none.
    fn goes_on(&mut self, next_line: &str, now: i64) -> Vec<Action> {
        let mut actions = Vec::new();
        for Waits { voter, row, written } in std::mem::take(&mut self.waits) {
            if self.is_clear() {
                break; // a later vote moves nothing any more
            }
            let vote = self.read(&voter, row, written, Some(next_line));
            let (answer, value) = self.take(&voter, vote);
            let Some(value) = value else { continue };
            if let Some(listen) = row.and_then(|row| self.listens.get_mut(row)) {
                listen.answer = answer;
            }
            self.doubt.state = "checking";
            actions.extend(self.doubt.heard(&voter, value, now, true));
        }
        actions
    }

    /// Puts a vote among the others. Gives the word for the counts, and the value that the rules hear: none when it is no vote.
    fn take(&mut self, voter: &str, vote: Result<(Option<Fact>, bool), &'static str>) -> (&'static str, Option<Option<Value>>) {
        let mut answer = "vote";
        let mut value = None;
        match vote {
            Ok((vote, is_only_a_no)) => {
                if !self.ballot.put(voter, vote) {
                    return ("fits_both", None);
                }
                // One engine, one vote: what it said before counts no more.
                self.only_no.retain(|name| name != voter);
                if is_only_a_no {
                    self.only_no.push(voter.to_owned());
                }
                self.doubt.votes = self.ballot.values();
                self.doubt.shown = self.ballot.value_of(&self.place.ear1.fact);
                match self.doubt.votes.iter().find(|(name, _)| name == voter) {
                    Some((_, own)) => value = Some(own.clone()),
                    None => answer = "fits_both",
                }
            }
            Err(why) => answer = why,
        }
        (answer, value)
    }

    fn count(&mut self, row: Option<usize>, now: i64, micro_usd: u64, answer: &'static str) {
        if let Some(listen) = row.and_then(|row| self.listens.get_mut(row)) {
            listen.ms = now.saturating_sub(self.born).saturating_sub(listen.at_ms);
            listen.micro_usd = micro_usd;
            listen.answer = answer;
        }
    }

    /// The reading that has won by the rules.
    fn winner(&self) -> Option<Group<'_>> {
        (self.doubt.state == "clear").then(|| self.ballot.group(&self.doubt.shown)).flatten()
    }

    /// Whether the place is clear. The rules end a check as clear when nobody disagrees, also when nobody else has answered. Here that is "not
    /// checked": the votes that the place needs must be there, and never the judge's alone.
    fn is_clear(&self) -> bool {
        let groups = self.ballot.groups();
        // Who wrote a number with another one beside it has said no to the ears, and does not count for its own number.
        let sure = |group: &Group<'_>| group.voters.iter().filter(|voter| !self.only_no.iter().any(|name| name == *voter)).count();
        let rival = |group: &Group<'_>| groups.iter().filter(|other| other.voters != group.voters).map(|other| other.voters.len()).max();
        let leads = |group: &Group<'_>| rival(group).is_none_or(|rival| sure(group) >= rival + self.doubt.need_lead);
        let enough = |group: &Group<'_>| sure(group) >= self.doubt.need_votes && leads(group) && group.voters.iter().any(|voter| *voter != JUDGE);
        let ears: Vec<&Fact> = self.place.facts().map(|(_, fact)| fact).collect();
        let is_open = |group: &Group<'_>| self.ballot.fact(group).as_ref().is_some_and(is_unreadable) || self.ballot.is_open(group, &ears);
        !self.others && self.winner().is_some_and(|group| enough(&group) && !group.is_guess() && !is_open(&group))
    }

    /// The loop is over: what is true now, in the words of the record.
    fn finish(&mut self) -> Done {
        self.sent |= self.running.iter().any(|late| late.price.get().is_some());
        if self.refused && !self.sent {
            return self.not_checked(Why::Money);
        }
        let groups = self.ballot.groups();
        let clear = self.winner();
        let fact = clear.as_ref().and_then(|group| self.ballot.fact(group));
        let state = match &clear {
            Some(_) if self.is_clear() => State::Clear,
            _ if groups.len() > 1 && self.place.is_ordinary() => State::Unsure,
            _ if groups.len() > 1 => State::Ask,
            _ if fact.as_ref().is_some_and(is_unreadable) || clear.as_ref().is_some_and(Group::is_guess) => return self.not_checked(Why::Unreadable),
            _ => return self.not_checked(Why::NoOtherEar),
        };
        let mut news = self.news(state);
        if state == State::Ask {
            let mut asked = self.doubt.readings().into_iter().map(|value| self.ballot.group(&value).and_then(|group| self.ballot.fact(&group)));
            let (one, two) = (asked.next().flatten(), asked.next().flatten());
            let text = place::question(self.place, one.as_ref(), two.as_ref());
            news.question = Some(Question { language: self.place.language.clone(), text });
        }
        if state == State::Clear {
            let changed = self.doubt.shown != self.ballot.value_of(&self.place.ear1.fact);
            news.words = changed.then(|| fact.as_ref().map_or_else(String::new, |fact| fact.text.clone()));
            news.ears = clear.as_ref().map_or(0, |group| group.voters.len());
            // The first who heard the day may have left out the month or the year that two others wrote. The record takes the reading, so that is the
            // whole date.
            let won = clear.as_ref().filter(|_| changed).and_then(|clear| groups.iter().position(|group| group.voters == clear.voters));
            if let Some(reading) = won.and_then(|k| news.readings.get_mut(k))
                && reading.fact.as_ref().zip(fact.as_ref()).is_some_and(|(first, whole)| is_part_in_one(first, whole))
            {
                reading.fact.clone_from(&fact);
            }
            news.fact = fact;
        }
        self.done(news)
    }

    fn not_checked(&mut self, why: Why) -> Done {
        let news = News { why: Some(why), ..self.news(State::NotChecked) };
        self.done(news)
    }

    fn news(&self, state: State) -> News {
        News {
            line_id: self.place.line_id.clone(),
            state,
            fact: None,
            words: None,
            ears: 0,
            tries: self.tries(),
            round: self.place.round,
            readings: self.ballot.groups().iter().map(Group::reading).collect(),
            question: None,
            why: None,
        }
    }

    /// Drops the listens that still run, and writes the row of counts.
    fn done(&mut self, news: News) -> Done {
        let now = self.again.clock.now_ms();
        for late in std::mem::take(&mut self.running) {
            self.count(late.row, now, late.price.get().copied().unwrap_or(0), "late");
        }
        let ms = now.saturating_sub(self.born);
        let mut listens = std::mem::take(&mut self.listens);
        if news.state == State::Clear
            && let Some(clear) = self.ballot.group(&self.doubt.shown)
        {
            let family = |id: &str| self.engines.iter().find(|(_, engine)| engine.info().id == id).map_or(JUDGE, |(voter, _)| voter.as_str());
            for listen in listens.iter_mut().filter(|listen| listen.answer == "vote") {
                listen.right = Some(clear.voters.contains(&family(listen.engine)));
            }
        }
        let micro_usd = listens.iter().fold(0u64, |sum, listen| sum.saturating_add(listen.micro_usd));
        Done { counts: Counts { state: news.state, why: news.why, tries: news.tries, ms, micro_usd, listens }, news }
    }
}

fn is_unreadable(fact: &Fact) -> bool {
    matches!(fact.kind.as_str(), "amount" | "number") && fact.value.num().is_none()
}

const NORMAL: &str = "normal";
const LONGER: &str = "longer";

/// The next thing that happens. Answers that came at the same moment are heard in the order they were asked for.
/// `next_line`: only when an answer waits for it.
async fn next(running: &mut [Try<'_>], mut next_line: Option<&mut Pending<'_, String>>, time_is_up: &mut Pending<'_, ()>, stopped: &mut Pending<'_, ()>) -> Event {
    poll_fn(|cx| {
        if stopped.as_mut().poll(cx).is_ready() {
            return Poll::Ready(Event::Stopped);
        }
        if let Some(line) = &mut next_line
            && let Poll::Ready(text) = line.as_mut().poll(cx)
        {
            return Poll::Ready(Event::NextLine(text));
        }
        for (at, listen) in running.iter_mut().enumerate() {
            if let Poll::Ready(reply) = listen.reply.as_mut().poll(cx) {
                return Poll::Ready(Event::Reply(at, reply));
            }
        }
        time_is_up.as_mut().poll(cx).map(|()| Event::TimeIsUp)
    })
    .await
}

async fn sound(place: &Place, call: InCall<'_>, longer: bool) -> Option<Clip> {
    let (from, to) = place.sound(longer);
    call.clips.clip(place.side, from, to).await.filter(|clip| clip.ms() > 0)
}

/// One engine hears the clip. Its highest price is set aside before the clip leaves.
fn ask_engine<'a>(engine: Arc<dyn ClipEngine>, place: &'a Place, call: InCall<'a>, longer: bool, price: Arc<OnceLock<u64>>) -> Pending<'a, Reply> {
    Box::pin(async move {
        let Some(clip) = sound(place, call, longer).await else {
            return Reply::nothing("gone");
        };
        let names = call.names.get(..NAMES).unwrap_or(call.names);
        let highest = engine.info().price.sound_cost(clip.ms(), names.len());
        let ask = Ask::new(&place.language, names).with_english(place.english_inside);
        let asked = async {
            let Told { sent, answer } = engine.hear_and_tell(&clip, &ask).await;
            let heard = answer.map_err(|error| (error, if sent { Bill::AtLeast(0) } else { Bill::Nothing }))?;
            let begins_ms = call.clips.begins_ms(place.side, place.sound(longer).0);
            Ok((Said::Words(place::Written::new(heard.text, &heard.words, begins_ms, clip.ms())), heard.cost_micro_usd))
        };
        paid(call.limit, highest, &price, asked).await
    })
}

/// A judge hears the clip and chooses. It gets the two readings and the ear's sentence, nothing else.
fn ask_judge<'a>(
    judge: Arc<dyn Judge>,
    place: &'a Place,
    call: InCall<'a>,
    longer: bool,
    choices: place::Choices,
    price: Arc<OnceLock<u64>>,
) -> Pending<'a, Reply> {
    Box::pin(async move {
        let Some(clip) = sound(place, call, longer).await else {
            return Reply::nothing("gone");
        };
        let place::Choices { sentence, a, b } = choices;
        let highest = judge_price(judge.info(), &clip, sentence.len() + a.len() + b.len());
        let ask = JudgeAsk { language: &place.language, sentence: &sentence, a: &a, b: &b };
        let asked = async {
            let verdict = judge.decide_with_bill(&clip, &ask).await.map_err(|none| (none.error, none.bill))?;
            Ok((Said::Chose(verdict.choice), verdict.cost_micro_usd))
        };
        paid(call.limit, highest, &price, asked).await
    })
}

/// The highest price of both questions to a judge. A word has no more tokens than bytes.
fn judge_price(info: &Info, clip: &Clip, bytes: usize) -> u64 {
    let Rate::Tokens { sound_per_second, .. } = info.price.rate else {
        return 0;
    };
    let sound = clip.ms().saturating_mul(sound_per_second).div_ceil(1000);
    let input = sound.saturating_add(JUDGE_INPUT).saturating_add(bytes as u64);
    info.price.token_cost(input, u64::from(MAX_OUTPUT_TOKENS)).saturating_mul(2)
}

/// Asks only when the highest price fits, and counts what it really was. An engine without a price is never asked.
async fn paid(
    limit: &Limit,
    highest: u64,
    price: &OnceLock<u64>,
    asked: impl Future<Output = Result<(Said, u64), (EngineError, Bill)>>,
) -> Reply {
    if highest == 0 {
        return Reply::nothing("no_price");
    }
    let Some(held) = limit.hold(highest) else {
        return Reply::nothing("no_money");
    };
    // Set once: each listen is asked once.
    let _ = price.set(highest);
    let (said, micro_usd) = match asked.await {
        Ok(answer) => answer,
        Err((error, Bill::Nothing)) => (Said::NotSent(error.name()), 0),
        // Something has left. No bill came, so the highest price stays, whatever the vendor said.
        Err((error, Bill::AtLeast(known))) => (Said::Nothing(error.name()), highest.max(known)),
    };
    held.settle(micro_usd);
    Reply { said, micro_usd }
}
