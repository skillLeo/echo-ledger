//! Listen again: a fact that two ears heard differently gets up to three more listens on the sound of its line.
//!
//! The loop itself is `madad_engines::again`, and its rules are `madad_core::listen_again`: who listens when, how many
//! votes make a fact clear, and that it is over after six seconds. Here is what only the relay knows: which facts of the
//! app's record are open ([`open`], [`Again`]), what each ear wrote at that place ([`Known`]), the sound around the line
//! ([`Cut`]), how much a call may use ([`AgainConfig`]), and how the end of a loop is said to the app's keeper ([`news`]).
//!
//! What is never decided here by one ear alone: a fact becomes clear only when the loop says so. Everything else, also a
//! fault, no engine, no money or no sound, leaves both readings and the question.
//!
//! Nobody here knows what the person's file says, and an engine or a judge is given nothing of it.

use std::collections::{HashMap, VecDeque};
use std::fmt;
use std::pin::Pin;
use std::sync::{Arc, Mutex, OnceLock, PoisonError};
use std::time::Duration;

use futures_util::future::{AbortHandle, Abortable};
use futures_util::stream::{FuturesUnordered, StreamExt};
use madad_core::compare::{Doubt, same, two_ears};
use madad_core::key_facts::{self, Fact as Core, guess_lang};
use madad_core::names::NameList;
use madad_core::text::tokens;
use madad_engines::again::{
    self as engines_again, Checking, Clips, Done, Ear, Highest, InCall, Limit, Place, Why, in_one,
    is_in_pieces,
};
use madad_engines::engine::Pending;
use madad_engines::{ClipEngine, Judge};
use madad_record::facts::{self, HeardLine};
use madad_record::input::{By, FactNews};
use madad_record::output::ListenAgain;
use madad_record::record::{Fact, Line as Record, Reading, Sound, State};
use madad_sound::{Clip, Side};
use serde::Deserialize;
use serde_json::{Value, json};
use tokio::sync::mpsc;
use tokio::time::Instant;

use super::ears::{Names, Speech};
use super::limits::Hold;
use super::lines::{Answer, MAX_ID_BYTES};
use super::money::Money;

/// The sound a longer clip has around the line, on both sides.
pub(super) const AROUND_MS: u64 = 1_800;
/// The clip is held once, and once as the shorter one that some engines get. All facts of a line share them.
pub(super) const COPIES: u64 = 2;
/// A limit for all calls counts from new after this long.
const DAY: Duration = Duration::from_secs(24 * 60 * 60);
/// What the app writes for a reading nobody has words for.
const NO_WORDS: &str = "…";
/// The answers of second engines that are kept for one line: the first one, and a late one that opened a doubt.
const EARS: usize = 2;
/// So many open facts are taken from one line. A line that people say has one or two.
const MAX_OPEN: usize = 8;

/// relay.toml, `[again]`.
#[derive(Debug, Clone, PartialEq, Deserialize)]
#[serde(default, deny_unknown_fields)]
pub struct AgainConfig {
    /// Off, two readings stay a question at once.
    pub enabled: bool,
    /// Ids of judges, the best first.
    pub judges: Vec<String>,
    /// An ordinary word gets its red line at once, like a price. Off, nobody sees it unless the loop fails.
    pub show_words: bool,
    /// Facts of one call that are listened to at the same time, and of all calls.
    pub loops_per_call: usize,
    pub loops_at_once: usize,
    /// The most that one call may cost in all, all calls of one person in 24 hours, and all calls of this relay in 24 hours, in
    /// US dollars.
    pub usd_per_call: f64,
    pub usd_per_person: f64,
    pub usd_per_day: f64,
}

impl Default for AgainConfig {
    fn default() -> Self {
        AgainConfig {
            enabled: false,
            judges: Vec::new(),
            show_words: false,
            loops_per_call: 4,
            loops_at_once: 40,
            usd_per_call: 0.30,
            usd_per_person: 2.0,
            usd_per_day: 20.0,
        }
    }
}

impl AgainConfig {
    /// What is wrong in the file, said before the relay starts.
    pub fn check(&self) -> Result<(), String> {
        for id in &self.judges {
            match madad_engines::registry::info(id) {
                None => return Err(format!("again: no judge {id:?}")),
                Some(info) if info.kind != madad_engines::info::Kind::Judge => {
                    return Err(format!("again: {id} is an engine, no judge"));
                }
                Some(_) => {}
            }
        }
        let money = [self.usd_per_call, self.usd_per_person, self.usd_per_day];
        if self.loops_per_call == 0
            || self.loops_at_once == 0
            || money.iter().any(|usd| !usd.is_finite() || *usd <= 0.0)
        {
            return Err("again: every limit must be above 0".to_owned());
        }
        Ok(())
    }

    fn for_all(&self) -> Highest {
        Highest {
            loops: self.loops_at_once,
            micro_usd: micro(self.usd_per_day),
        }
    }

    /// How many of a person's calls run at once is limited elsewhere, and with it their loops.
    fn for_person(&self) -> Highest {
        Highest {
            loops: self.loops_at_once,
            micro_usd: micro(self.usd_per_person),
        }
    }

    fn for_one(&self) -> Highest {
        Highest {
            loops: self.loops_per_call,
            micro_usd: micro(self.usd_per_call),
        }
    }
}

fn micro(usd: f64) -> u64 {
    (usd * 1e6) as u64
}

/// What all calls of this relay may use together, and in it what each person may use, new each day. Without the second one a
/// single person could use up everybody's.
#[derive(Debug)]
pub(super) struct Purse(Mutex<Today>);

#[derive(Debug)]
struct Today {
    since: Instant,
    all: Limit,
    people: HashMap<String, Limit>,
}

impl Today {
    fn new(config: &AgainConfig) -> Self {
        Today {
            since: Instant::now(),
            all: Limit::new(config.for_all()),
            people: HashMap::new(),
        }
    }
}

impl Purse {
    pub(super) fn new(config: &AgainConfig) -> Self {
        Purse(Mutex::new(Today::new(config)))
    }

    /// What one call of this person may use. It lasts as long as the call is known, so a call that comes back goes on
    /// counting.
    pub(super) fn for_call(&self, person: &str, config: &AgainConfig) -> Limit {
        let mut today = self.0.lock().unwrap_or_else(PoisonError::into_inner);
        if today.since.elapsed() >= DAY {
            *today = Today::new(config);
        }
        let Today { all, people, .. } = &mut *today;
        people
            .entry(person.to_owned())
            .or_insert_with(|| all.inside(config.for_person()))
            .inside(config.for_one())
    }
}

/// Who may listen again now, the best first.
#[derive(Debug, Clone)]
pub struct Listeners {
    pub engines: Vec<Arc<dyn ClipEngine>>,
    pub judges: Vec<Arc<dyn Judge>>,
    pub show_words: bool,
    /// The row their answers count in ([`super::numbers`]).
    pub language: &'static str,
    /// What pays for them.
    pub money: Money,
}

/// What an engine wrote for a line, as the line was compared with it.
#[derive(Clone, PartialEq, Eq)]
pub struct Wrote {
    /// The engine's family: engines of one family are one vote.
    pub family: String,
    pub text: String,
}

/// How long. Never the words.
impl fmt::Debug for Wrote {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "Wrote({}, {} bytes)", self.family, self.text.len())
    }
}

/// What the relay remembers of a line that was heard again.
#[derive(Debug, Clone, Default, PartialEq, Eq)]
pub(super) struct Known {
    /// Whose model wrote the words live.
    pub ear1: Option<String>,
    /// The second engines, the first one first.
    pub ear2: VecDeque<Wrote>,
}

impl Known {
    pub(super) fn wrote(&mut self, wrote: Wrote) {
        self.ear2.push_back(wrote);
        if self.ear2.len() > EARS {
            self.ear2.pop_front();
        }
    }

    pub(super) fn bytes(&self) -> usize {
        self.ear2.iter().map(|wrote| wrote.text.len()).sum()
    }
}

/// One fact to listen to again, as the app's record has it.
#[derive(Clone, PartialEq)]
pub(super) struct Open {
    pub line_id: String,
    pub fact: Fact,
    /// The words on the screen, which the places of the fact belong to.
    pub shown: String,
    /// 1 when the ears found it themselves, one more each time our user asks for it again.
    pub round: u32,
    /// Another fact of the line belongs to it (the other end of a range, "a month") and is open too. The keeper lets both
    /// wait for each other.
    pub waits: bool,
    /// Nobody can say which words of an ear are this value. Then two ears that agree are not enough for it ([`Open::stays_open`]).
    pub is_lost: bool,
}

/// Which fact. Never what it says.
impl fmt::Debug for Open {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(
            f,
            "Open({}, round {}, {:?})",
            self.fact.id, self.round, self.fact.state
        )
    }
}

impl From<ListenAgain> for Open {
    fn from(job: ListenAgain) -> Self {
        Open {
            line_id: job.line_id,
            fact: Fact {
                id: job.fact_id,
                state: State::Checking,
                ..job.fact
            },
            shown: job.shown,
            round: job.round,
            waits: false,
            is_lost: false,
        }
    }
}

impl Open {
    /// Whether the user sees that it is checked.
    fn is_seen(&self) -> bool {
        self.fact.state == State::Checking
    }

    /// Both readings stay, with the question; an ordinary word is only marked. The keeper alone decides what that means for
    /// a fact that nobody saw in doubt.
    pub(super) fn stays_open(&self) -> Option<Answer> {
        let state = match (self.is_seen(), self.fact.kind.as_str()) {
            (_, "word") => State::Unsure,
            (true, _) => State::Ask,
            // The keeper would show it as not checked until the other one is clear.
            (false, _) if self.waits => return None,
            // One ear was not sure of it, and what was heard besides belongs to no place: the red line, and the keeper ends it as
            // not checked.
            (false, kind) if self.is_lost && !is_words(kind) => State::Checking,
            // Two ears agree on it, and nobody saw a doubt: that is enough when no third one can be asked.
            (false, _) => State::NotChecked,
        };
        self.says(
            Fact {
                state,
                ..self.fact.clone()
            },
            None,
        )
    }

    /// The same, and why nobody could listen.
    pub(super) fn stays_open_for(&self, why: &'static str) -> Option<Answer> {
        let mut answer = self.stays_open()?;
        answer.data["no_clip"] = json!(why);
        Some(answer)
    }

    fn says(&self, fact: Fact, words: Option<String>) -> Option<Answer> {
        let news = FactNews {
            line_id: self.line_id.clone(),
            made_from: self.shown.clone(),
            fact,
            words,
            round: self.round,
            by: By::ListenAgain,
        };
        Some(Answer {
            of: "fact",
            data: serde_json::to_value(news).ok()?,
            wrote: None,
        })
    }
}

/// The facts of a settled line that are open: those the user sees in doubt, and those that wait for a check nobody sees,
/// because both ears heard the same and ear 1 was not sure of it, or because an ordinary word differs.
pub(super) fn open(line: &Record) -> Vec<Open> {
    let waits = |fact: &&Fact| match fact.state {
        State::Checking => true,
        // The other one has the red line, and it waits for that.
        State::Held if is_beside(fact, line, State::Checking) => false,
        State::Held => fact.ears.unwrap_or(1) >= 2 || fact.readings.len() > 1,
        _ => false,
    };
    line.facts
        .iter()
        .filter(waits)
        .filter(|fact| fact.id.len() <= MAX_ID_BYTES)
        .take(MAX_OPEN)
        .map(|fact| one_open(line, fact))
        .collect()
}

/// A line that settled before a second engine answered, when facts of it are `held` until one does. Only what [`both_heard`] needs is
/// kept of it.
pub(super) fn waits_for_ear2(line: Record) -> Option<Record> {
    let waits = |fact: &Fact| {
        fact.state == State::Held && fact.ears.unwrap_or(1) < 2 && fact.readings.len() < 2
    };
    line.facts.iter().any(waits).then(|| Record {
        translation: None,
        heard: None,
        ..line
    })
}

/// How much such a line takes.
pub(super) fn bytes(line: &Record) -> usize {
    line.shown.text.len() + line.facts.len() * size_of::<Fact>()
}

/// The second engine has answered at last, with `data` ([`super::compare`]): the facts of the line that both ears heard in the same way,
/// and that the app keeps `held` for one more check. It makes the others clear itself, and says so when they are in doubt. Without this
/// check two ears would be enough for a price that ear 1 was not sure of, or that nobody could hear well.
pub(super) fn both_heard(line: &mut Record, data: &Value) -> Vec<Open> {
    let mut found: Vec<Fact> = data
        .get("facts")
        .and_then(|facts| Vec::deserialize(facts).ok())
        .unwrap_or_default();
    join_pieces(line, &mut found);
    // The same line is a bad one for the app's keeper: contract, 5.
    let is_bad = matches!(
        line.sound,
        Some(Sound::Quiet | Sound::Clipped | Sound::Gaps)
    );
    let mut both = Vec::new();
    for fact in line
        .facts
        .iter_mut()
        .filter(|fact| fact.state == State::Held)
    {
        let Some(heard) = found.iter().find(|heard| heard.id == fact.id) else {
            continue;
        };
        let is_one = heard.readings.len() == 1 && facts::same(heard, fact);
        match heard.state {
            State::Checking => fact.state = State::Checking,
            State::Clear if is_one && !is_bad => fact.state = State::Clear,
            State::Clear | State::Held if is_one && heard.ears.unwrap_or(1) >= 2 => {
                (fact.ears, fact.readings) = (heard.ears, heard.readings.clone());
                both.push(fact.id.clone());
            }
            _ => {}
        }
    }
    let is_new = |open: &Open| both.contains(&open.fact.id);
    open(line).into_iter().filter(is_new).collect()
}

/// "5000 and 600 dirhams" were two facts of the line until the second engine wrote 5,600. From now on they are one, with the id and on the
/// words that the app's keeper gives it.
fn join_pieces(line: &mut Record, found: &mut [Fact]) {
    let ids: Vec<String> = found.iter().map(|fact| fact.id.clone()).collect();
    for whole in found.iter_mut().filter(|fact| fact.readings.len() == 1) {
        let is_of_it =
            |old: &Fact| old.id == whole.id || (is_piece(old, whole) && !ids.contains(&old.id));
        let pieces: Vec<&Fact> = line.facts.iter().filter(|old| is_of_it(old)).collect();
        let is_free = |old: &&Fact| old.state == State::Held && old.range.is_none();
        let (2.., Some(first)) = (pieces.len(), pieces.first()) else {
            continue;
        };
        if !pieces.iter().all(is_free) {
            continue;
        }
        let of_it = pieces.iter().find(|old| old.id == whole.id);
        let id = of_it.unwrap_or(first).id.clone();
        let place = |[from, to]: [usize; 2], old: &&Fact| {
            [from.min(old.in_shown[0]), to.max(old.in_shown[1])]
        };
        let one = Fact {
            id: id.clone(),
            state: State::Held,
            in_shown: pieces.iter().fold(first.in_shown, place),
            ..whole.clone()
        };
        let at = line.facts.iter().position(is_of_it);
        line.facts.retain(|old| !is_of_it(old));
        line.facts.insert(at.unwrap_or(0), one);
        whole.id = id;
    }
}

/// Whether `old` is a piece of the number `whole`: its words are some of the words of this one.
fn is_piece(old: &Fact, whole: &Fact) -> bool {
    let is_number = |fact: &Fact| matches!(fact.kind.as_str(), "amount" | "number");
    let is_within = |([from, to], [start, end]): ([usize; 2], [usize; 2])| {
        start <= from && to <= end && [from, to] != [start, end]
    };
    let places = old.in_heard.zip(whole.in_heard);
    is_number(old) && is_number(whole) && places.is_some_and(is_within)
}

/// Whether a fact that belongs to this one is in this state: the other end of its range, or the "a month" of an amount.
fn is_beside(fact: &Fact, line: &Record, state: State) -> bool {
    line.facts.iter().any(|other| {
        let is_other_end = fact
            .range
            .as_ref()
            .is_some_and(|range| range.with == other.id);
        let is_per = other.kind == "per"
            && fact.per.is_some()
            && fact.per.as_deref() == other.value.as_ref().and_then(Value::as_str);
        (is_other_end || is_per) && other.state == state
    })
}

/// The fact `fact_id` of a line, when it is there and open.
pub(super) fn open_one(line: &Record, fact_id: &str) -> Option<Open> {
    if fact_id.len() > MAX_ID_BYTES {
        return None;
    }
    let is_it = |fact: &&Fact| fact.id == fact_id && fact.state == State::Checking;
    line.facts
        .iter()
        .find(is_it)
        .map(|fact| one_open(line, fact))
}

fn one_open(line: &Record, fact: &Fact) -> Open {
    Open {
        line_id: line.id.clone(),
        fact: fact.clone(),
        shown: line.shown.text.clone(),
        round: 1,
        waits: is_beside(fact, line, State::Held),
        is_lost: false,
    }
}

// ---- from the record to the place in the sound ----

/// The line a fact stands in, as the live engine finished it.
#[derive(Clone, Copy)]
pub(super) struct Of<'a> {
    pub side: Side,
    pub start_ms: u64,
    pub end_ms: u64,
    pub lang: Option<&'a str>,
    /// Its exact words.
    pub heard: &'a str,
    pub known: &'a Known,
}

impl Of<'_> {
    fn lang(&self) -> &str {
        self.lang.unwrap_or_else(|| guess_lang(self.heard))
    }
}

/// Where the loop has to listen: the line, and what each ear wrote at the place of the fact. `None`: the readings of the
/// record cannot be found in what the ears wrote, so nobody could say who is right.
pub(super) fn place(open: &Open, of: &Of<'_>, names: &NameList) -> Option<Place> {
    let lang = of.lang();
    let fact = &open.fact;
    let kind = |reading: &Reading| reading.kind.clone().unwrap_or_else(|| fact.kind.clone());
    let first = fact.readings.first()?;
    let of_both = fact.readings.len() == 1 && first.ears >= 2;
    if open.round == 1 && !of_both && fact.readings.len() != 2 {
        // Something else stands at the same words, and is one more reading of this fact. No vote can settle both.
        return None;
    }
    if fact.readings.iter().any(|reading| facts::in_pieces(&fact.kind, reading)) || facts::or_a_thousandth(fact) {
        // "6 to 7,000 dollars", "750.000 dinars": who writes these words once more has not said which number it was.
        return None;
    }
    let second = if of_both {
        Some(first)
    } else {
        fact.readings.get(1)
    };
    if let Some(second) = second {
        let is_not = |reading: &Reading| kind(reading) == "not";
        if is_said(first) && is_said(second) && is_not(first) != is_not(second) {
            return None;
        }
    }
    let at = fact.in_heard.map(|at| in_chars(of.heard, at))?;
    let ear1 = match is_said(first) {
        true => Some(written(
            first,
            &kind(first),
            of.heard,
            lang,
            names,
            Near::Place(at),
        )?),
        false => None,
    };
    // The last one that opened a doubt first: the record has what it heard.
    let ear2 = second.and_then(|second| {
        let share = at.0 as f64 / of.heard.chars().count().max(1) as f64;
        // The words of both ears beside each other: what stands before and after the value says where it is.
        let near = |text: &str| {
            let there = two_ears(of.heard, text, lang).places.in_second(at);
            there.map_or(Near::Share(share), Near::Place)
        };
        of.known.ear2.iter().rev().find_map(|wrote| {
            let fact = match is_said(second) {
                true => Some(written(
                    second,
                    &kind(second),
                    &wrote.text,
                    lang,
                    names,
                    near(&wrote.text),
                )?),
                false => None,
            };
            Some((wrote, fact))
        })
    });
    if ear2.is_none() && (open.round == 1 || ear1.is_none()) {
        return None;
    }
    let family = |name: Option<&str>| super::compare::family(name);
    let ear = |family: String, text: &str| Ear {
        family,
        text: text.to_owned(),
        fact: None,
    };
    let (second, place) = match ear2 {
        Some((wrote, fact)) => (Some(ear(wrote.family.clone(), &wrote.text)), fact),
        None => (None, None),
    };
    let place_of = Place {
        line_id: open.line_id.clone(),
        side: match of.side {
            Side::Me => engines_again::Side::Me,
            Side::Them => engines_again::Side::Them,
        },
        start_ms: i64::try_from(of.start_ms).ok()?,
        end_ms: i64::try_from(of.end_ms).ok()?,
        language: lang.to_owned(),
        english_inside: super::compare::has_english_inside(of.heard),
        ear1: ear(family(of.known.ear1.as_deref()), of.heard),
        ear2: second,
        sounds_alike: false,
        quiet: of_both && !open.is_seen(),
        round: open.round,
    };
    let found = place_of.at(&Doubt::new(&fact.kind, ear1, place));
    Some(found)
}

fn is_said(reading: &Reading) -> bool {
    reading.value != Some(Value::Null)
}

/// Which of several places with the same words is meant.
#[derive(Clone, Copy)]
enum Near {
    /// These characters.
    Place((usize, usize)),
    /// So far into the text, 0.0 to 1.0.
    Share(f64),
}

impl Near {
    fn far(self, (from, to): (usize, usize), len: usize) -> usize {
        match self {
            Near::Place((start, end)) if from < end && start < to => 0,
            Near::Place((start, _)) => 1 + from.abs_diff(start),
            Near::Share(share) => from.abs_diff((share * len as f64) as usize),
        }
    }
}

/// What the reading `wanted` is in this ear's own text: the fact of the shared rules, with its place there. The record is read by
/// the same rules, so the same words give the same value again. Not always of the same kind: "4000" is a number and "4000 riyals" an
/// amount, and for two ears they are one value.
fn written(
    wanted: &Reading,
    kind: &str,
    text: &str,
    lang: &str,
    names: &NameList,
    near: Near,
) -> Option<Core> {
    let len = text.chars().count();
    let line = HeardLine {
        text,
        lang,
        start_ms: 0,
        end_ms: 1,
        words: &[],
    };
    let is_wanted = |own: &Reading, own_kind: &str| {
        let is_other_kind = || {
            !is_words(kind)
                && !is_words(own_kind)
                && facts::same(&as_fact(own, own_kind), &as_fact(wanted, kind))
        };
        match own_kind == kind {
            true => is_same(own, wanted, kind),
            false => is_other_kind(),
        }
    };
    let all = facts::finished(&line, names).1;
    let in_pieces = match is_words(kind) {
        true => Vec::new(),
        false => in_two(&all, is_wanted, text, lang),
    };
    let own = all
        .iter()
        .filter_map(|fact| Some((fact, fact.readings.first()?, in_chars(text, fact.in_heard?))))
        .filter(|(fact, own, _)| is_wanted(own, &fact.kind));
    // A name that is on no list and an ordinary word are no facts for the reader: they stand there as they are.
    let (kind, wanted, (start, end)) = if is_words(kind) {
        let nearest = own.map(|(_, _, at)| at).min_by_key(|at| near.far(*at, len));
        let at = nearest.or_else(|| words_in(text, &wanted.text, lang, near))?;
        (kind, wanted, at)
    } else {
        let own = own.map(|(fact, own, at)| Stands {
            at,
            unit: own.unit.as_deref().filter(|_| fact.kind == kind),
            as_one: None,
            of: Some((fact.kind.as_str(), own)),
        });
        let pieces = in_pieces.iter().map(|one| Stands {
            at: (one.start as usize, one.end as usize),
            unit: one.unit.as_deref().filter(|_| one.kind == kind),
            as_one: Some(one),
            of: None,
        });
        let found = the_one(own.chain(pieces).collect(), wanted.unit.as_deref(), near, len)?;
        if let Some(one) = found.as_one {
            return Some(one.clone());
        }
        let (kind, own) = found.of?;
        (kind, own, found.at)
    };
    let words: String = text.chars().skip(start).take(end - start).collect();
    let mut fact = if is_words(kind) {
        // A yes and a no are compared by their words, like a name: the shared rules have no value for them.
        Core::new(
            if kind == "word" { "word" } else { "name" },
            words.as_str(),
            None,
        )
    } else {
        let is_there =
            |fact: &Core| fact.kind == kind && fact.start < end as i64 && fact.end > start as i64;
        if let Some(fact) = key_facts::read(text, Some(lang)).into_iter().find(is_there) {
            return Some(fact);
        }
        // The record reads some numbers from more words than the shared rules do ("five zero").
        Core::new(
            kind,
            wanted.value.as_ref()?.as_f64()?,
            wanted.unit.as_deref(),
        )
    };
    (fact.text, fact.start, fact.end) = (words, start as i64, end as i64);
    Some(fact)
}

/// A place where the value stands in the text of an ear.
struct Stands<'a> {
    at: (usize, usize),
    /// Only when it is of the kind that the reading has.
    unit: Option<&'a str>,
    /// A number in two pieces, put together.
    as_one: Option<&'a Core>,
    /// Else its kind and how the record reads it.
    of: Option<(&'a str, &'a Reading)>,
}

/// Which of these places is the one that is meant: the one at the words `near`. "4000 pieces, 4000 riyals" has the same value two times, and
/// of two that are both possible only the coin can tell which. `None`: nobody can say it.
fn the_one<'a>(all: Vec<Stands<'a>>, unit: Option<&str>, near: Near, len: usize) -> Option<Stands<'a>> {
    let is_here = |one: &Stands<'_>| matches!(near, Near::Place(_)) && near.far(one.at, len) == 0;
    let (here, others): (Vec<_>, Vec<_>) = all.into_iter().partition(is_here);
    let mut possible = if here.is_empty() { others } else { here };
    if possible.len() > 1 && unit.is_some() {
        possible.retain(|one| one.unit == unit);
    }
    let one = possible.pop()?;
    possible.is_empty().then_some(one)
}

/// The numbers that this ear wrote in two pieces, "5000 and 600 dirhams", and that `is_wanted` says are this one: each is one fact on the
/// words of both. `all`: the facts of the text, where each piece is one.
fn in_two(
    all: &[Fact],
    is_wanted: impl Fn(&Reading, &str) -> bool,
    text: &str,
    lang: &str,
) -> Vec<Core> {
    let is_it = |last: &Core, one: &Core| {
        let of_record = all.iter().find(|fact| {
            let at = fact.in_heard.map(|at| in_chars(text, at));
            fact.kind == last.kind
                && at.is_some_and(|(from, to)| (from as i64) < last.end && last.start < to as i64)
        });
        let reading = of_record.and_then(|fact| fact.readings.first());
        reading.is_some_and(|reading| {
            let whole = Reading {
                value: one.value.num().map(|value| json!(value)),
                ..reading.clone()
            };
            is_wanted(&whole, &last.kind)
        })
    };
    let read = key_facts::read(text, Some(lang)).into_iter();
    read.filter_map(|last| in_one(&last, text).filter(|one| is_it(&last, one)))
        .collect()
}

fn is_words(kind: &str) -> bool {
    matches!(kind, "word" | "name" | "yesno")
}

fn is_same(one: &Reading, two: &Reading, kind: &str) -> bool {
    match (&one.value, &two.value) {
        (Some(_), Some(_)) => facts::same(&as_fact(one, kind), &as_fact(two, kind)),
        // Heard, but nobody can read it as a number: only the same words are the same.
        (None, None) => one.text == two.text,
        _ => false,
    }
}

/// A fact that says only what this reading says.
fn as_fact(reading: &Reading, kind: &str) -> Fact {
    Fact {
        id: String::new(),
        kind: reading.kind.clone().unwrap_or_else(|| kind.to_owned()),
        value: reading.value.clone(),
        unit: reading.unit.clone(),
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
        in_shown: [0, 0],
        in_translation: None,
        missing: Vec::new(),
        sound: None,
        readings: Vec::new(),
        question: None,
    }
}

/// Where these words stand in the text, in characters: whole words, whatever marks are between them.
fn words_in(text: &str, words: &str, lang: &str, near: Near) -> Option<(usize, usize)> {
    let (all, wanted) = (tokens(text, lang), tokens(words, lang));
    if wanted.is_empty() {
        return None;
    }
    all.windows(wanted.len())
        .filter(|there| there.iter().zip(&wanted).all(|(a, b)| a.word == b.word))
        .filter_map(|there| Some((there.first()?.start, there.last()?.end)))
        .min_by_key(|at| near.far(*at, text.chars().count()))
}

/// The record counts UTF-16 units, the shared rules count characters.
fn in_chars(text: &str, [from, to]: [usize; 2]) -> (usize, usize) {
    let chars = |units: usize| {
        let mut at = 0;
        text.chars()
            .take_while(|c| {
                let is_before = at < units;
                at += c.len_utf16();
                is_before
            })
            .count()
    };
    (chars(from), chars(to))
}

// ---- from the end of the loop to the record ----

/// The next listen has begun: news for the red line.
fn next_try(open: &Open, tries: u32) -> Option<Answer> {
    open.says(
        Fact {
            state: State::Checking,
            tries: Some(tries),
            ..open.fact.clone()
        },
        None,
    )
}

/// What the end of a loop is in the words of the app's record. Clear only when the loop says so and its value can be written;
/// everything else leaves the readings that were heard.
fn news(open: &Open, place: &Place, done: &Done, names: &NameList) -> Option<Answer> {
    let news = &done.news;
    let mut fact = Fact {
        tries: Some(news.tries),
        ..open.fact.clone()
    };
    // Each value that was heard is one of the record's readings, or a new one behind them.
    let mut which: Vec<Option<usize>> = Vec::with_capacity(news.readings.len());
    for heard in &news.readings {
        let ears = u32::try_from(heard.ears).unwrap_or(u32::MAX);
        let own = own_reading(&fact, place, heard.fact.as_ref());
        let k = match own {
            Some(k) => Some(k),
            None => {
                let reading = match &heard.fact {
                    Some(heard) => as_read(open, place, heard, names),
                    None => Some(nothing()),
                };
                reading.map(|reading| {
                    // Two engines write the same number with other words beside it.
                    let known = fact.readings.iter().position(|own| {
                        let kind = own.kind.as_deref().unwrap_or(&fact.kind);
                        reading.kind.as_deref().unwrap_or(&fact.kind) == kind
                            && is_same(own, &reading, kind)
                    });
                    known.unwrap_or_else(|| {
                        fact.readings.push(reading);
                        fact.readings.len() - 1
                    })
                })
            }
        };
        if let Some(reading) = k.and_then(|k| fact.readings.get_mut(k)) {
            reading.ears = reading.ears.max(ears);
        }
        which.push(k);
    }
    let left = |fact: Fact| {
        let is_open = news.readings.len() > 1;
        let heard_other_words = |listen: &engines_again::Listen| listen.answer == "elsewhere";
        let left = Open {
            fact,
            is_lost: news.state == engines_again::State::NotChecked
                && done.counts.listens.iter().any(heard_other_words),
            ..open.clone()
        };
        if is_open && !open.is_seen() && open.fact.kind != "word" {
            // Somebody heard something else, and the red line is not there yet: it comes first. A keeper that hears no more
            // of it ends it as a question itself.
            return left.says(
                Fact {
                    state: State::Checking,
                    ..left.fact.clone()
                },
                None,
            );
        }
        left.stays_open()
    };
    let nobody_can_read = |clear: &Core| is_unreadable(clear, place);
    if news.state != engines_again::State::Clear || news.fact.as_ref().is_some_and(nobody_can_read)
    {
        return left(fact);
    }
    // The clear value is the one most of them heard; ear 1's own when the words stay.
    let is_shown = |heard: &engines_again::Reading| heard.fact == place.ear1.fact;
    let most = news.readings.iter().map(|heard| heard.ears).max()?;
    let clear = news.readings.iter().position(|heard| match news.words {
        None => is_shown(heard),
        Some(_) => heard.ears == most && !is_shown(heard),
    });
    let clear = clear.and_then(|n| Some((news.readings.get(n)?, *which.get(n)?)));
    let settled = clear
        .filter(|(heard, _)| heard.fact.is_some() == news.fact.is_some())
        .and_then(|(_, k)| settled(&fact, k?, news));
    match settled {
        Some((mut now, words)) => {
            // A "riyals" that ear 1 left out and two others heard.
            if now.unit.is_none() && news.fact.as_ref().is_some_and(|fact| fact.unit.is_some()) {
                now.unit = as_read(open, place, news.fact.as_ref()?, names)
                    .and_then(|reading| reading.unit);
            }
            open.says(now, words)
        }
        None => left(fact),
    }
}

/// The reading of the record that says the same as what an engine heard.
fn own_reading(fact: &Fact, place: &Place, heard: Option<&Core>) -> Option<usize> {
    let ear2 = place.ear2.as_ref();
    let Some(heard) = heard else {
        return fact.readings.iter().position(|reading| !is_said(reading));
    };
    // The first of a group is the ear's own fact itself.
    if place.ear1.fact.as_ref() == Some(heard) {
        return Some(0);
    }
    if ear2.and_then(|ear2| ear2.fact.as_ref()) == Some(heard) {
        return Some(usize::from(fact.readings.len() > 1));
    }
    None
}

/// Nobody said it.
fn nothing() -> Reading {
    Reading {
        kind: None,
        value: Some(Value::Null),
        unit: None,
        text: NO_WORDS.to_owned(),
        ears: 1,
    }
}

/// What an engine heard, written as the record writes it: the reader reads the ear's line with these words
/// in the place of its own. `None`: it makes no fact of the same sort there.
fn as_read(open: &Open, place: &Place, heard: &Core, names: &NameList) -> Option<Reading> {
    let ears = [(0, Some(&place.ear1)), (1, place.ear2.as_ref())];
    // Not between two pieces of a number: there another number would have no place.
    let whole = |ear: &Ear| ear.fact.clone().filter(|fact| !is_in_pieces(fact));
    let (k, ear, own) = ears
        .into_iter()
        .find_map(|(k, ear)| Some((k, ear?, whole(ear?)?)))?;
    let beside = open
        .fact
        .readings
        .get(k)
        .or_else(|| open.fact.readings.first())?;
    let kind = beside.kind.as_deref().unwrap_or(&open.fact.kind);
    if is_words(kind) {
        return Some(Reading {
            kind: beside.kind.clone(),
            value: Some(json!(heard.text)),
            unit: None,
            text: heard.text.clone(),
            ears: 1,
        });
    }
    let lang = place.language.as_str();
    let start = usize::try_from(own.start).ok()?;
    let end = usize::try_from(own.end).ok()?;
    let read_at = |text: &str, to: usize| {
        let line = HeardLine {
            text,
            lang,
            start_ms: 0,
            end_ms: 1,
            words: &[],
        };
        let is_there = |fact: &Fact| {
            fact.in_heard.is_some_and(|at| {
                let (from, until) = in_chars(text, at);
                from < to && start < until
            })
        };
        let fact = facts::finished(&line, names).1.into_iter().find(is_there)?;
        let reading = fact.readings.into_iter().next()?;
        Some((fact.kind, reading))
    };
    let before: String = ear.text.chars().take(start).collect();
    let behind: String = ear.text.chars().skip(end).collect();
    let (_, was) = read_at(&ear.text, end)?;
    let there = format!("{before}{}{behind}", heard.text);
    let (new_kind, mut reading) = read_at(&there, start + heard.text.chars().count())?;
    // The words of a reading may have a neighbour with them ("not deliver"): the new one takes the same. A coin that only one ear wrote is
    // none: this engine has written its own, or has heard none.
    if beside.text != was.text && beside.unit == was.unit {
        let at = beside.text.find(&was.text)?;
        let (before, behind) = (&beside.text[..at], &beside.text[at + was.text.len()..]);
        reading.text = format!("{before}{}{behind}", reading.text);
    }
    reading.kind = Some(new_kind).filter(|new| *new != open.fact.kind);
    Some(reading)
}

/// Whether the clear value is written as nobody says it, "8-1000 riyals": eight thousand, or 8 to 1,000? To hear the same once
/// more does not say which, however many engines write it. Another value, which can be read, may still be the right one.
fn is_unreadable(clear: &Core, place: &Place) -> bool {
    let ears = std::iter::once(&place.ear1).chain(&place.ear2);
    let own: Vec<&Core> = ears
        .filter_map(|ear| ear.fact.as_ref())
        .filter(|own| same(own, clear))
        .collect();
    match own.is_empty() {
        true => clear.odd,
        false => own.iter().any(|own| own.odd),
    }
}

/// The fact with the value of its reading `k`, clear, and the words that go in its place when the keeper cannot take those of the
/// reading.
fn settled(fact: &Fact, k: usize, news: &engines_again::News) -> Option<(Fact, Option<String>)> {
    let reading = fact.readings.get(k)?.clone();
    reading.value.as_ref()?;
    let mut now = fact.clone();
    if let Some(kind) = reading.kind {
        for other in &mut now.readings {
            let own = other.kind.take().unwrap_or_else(|| fact.kind.clone());
            other.kind = (own != kind).then_some(own);
        }
        now.kind = kind;
        (now.per, now.range) = (None, None);
    }
    if k > 0 {
        // They belong to the value that ear 1 heard.
        now.name_id = None;
        (now.also, now.two_meanings) = (Vec::new(), Vec::new());
    }
    // A "riyals" that only one of them heard is not said.
    let has_unit = news.fact.as_ref().is_some_and(|fact| fact.unit.is_some());
    now.unit = reading.unit.filter(|_| has_unit);
    now.value = reading.value;
    now.ears = Some(reading.ears);
    now.state = State::Clear;
    let words = (reading.text == NO_WORDS).then(String::new);
    Some((now, words))
}

// ---- the sound ----

/// The sound around one line, cut once: every listen to a fact in it gets its part. It is gone from memory with the last of
/// their loops.
pub(super) struct Cut {
    clip: madad_engines::Clip,
    /// The shorter one, from here to there.
    short: OnceLock<((i64, i64), madad_engines::Clip)>,
    from_ms: i64,
    #[allow(dead_code, reason = "it gives the bytes back when it is dropped")]
    held: Hold,
}

impl fmt::Debug for Cut {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "Cut({} ms)", self.clip.ms())
    }
}

impl Cut {
    pub(super) fn new(clip: &Clip, held: Hold) -> Self {
        Cut {
            clip: madad_engines::Clip::new(clip.samples()),
            short: OnceLock::new(),
            from_ms: i64::try_from(clip.from_ms()).unwrap_or(i64::MAX),
            held,
        }
    }

    fn part(&self, from_ms: i64, to_ms: i64) -> Option<madad_engines::Clip> {
        let samples = self.clip.samples();
        let at = |ms: i64| {
            let ms = usize::try_from(ms.saturating_sub(self.from_ms).max(0)).unwrap_or(usize::MAX);
            ms.saturating_mul(madad_engines::clip::SAMPLE_RATE as usize / 1_000)
                .min(samples.len())
        };
        let part = samples
            .get(at(from_ms)..at(to_ms))
            .filter(|part| !part.is_empty())?;
        if part.len() == samples.len() {
            return Some(self.clip.clone());
        }
        let (at, short) = self
            .short
            .get_or_init(|| ((from_ms, to_ms), madad_engines::Clip::new(part)));
        if *at == (from_ms, to_ms) {
            return Some(short.clone());
        }
        Some(madad_engines::Clip::new(part))
    }
}

impl Clips for Cut {
    // It is the sound of the line's own side: there is no other in it.
    fn clip(
        &self,
        _: engines_again::Side,
        from_ms: i64,
        to_ms: i64,
    ) -> Pending<'_, Option<madad_engines::Clip>> {
        Box::pin(std::future::ready(self.part(from_ms, to_ms)))
    }
}

// ---- the loops of one call ----

/// Something the loops of a call have to say.
enum Says {
    /// The next listen of the loop with this number began.
    Try(u64, Checking),
    /// It is over.
    End(u64, Box<(Place, Done)>),
    Stopped,
}

type Loop = Pin<Box<dyn Future<Output = Says> + Send>>;

struct Running {
    number: u64,
    open: Open,
    stop: AbortHandle,
    names: Arc<Names>,
}

/// What a call has to say after a loop spoke.
pub(super) struct Said {
    pub line_id: String,
    pub answer: Option<Answer>,
    /// The money of this call, or of all calls, is used up.
    pub no_money: bool,
}

/// The facts of one call that are listened to again.
#[allow(
    missing_debug_implementations,
    reason = "sound and words are never printed"
)]
pub(super) struct Again {
    limit: Limit,
    /// Loops at the same time.
    most: usize,
    running: Vec<Running>,
    loops: FuturesUnordered<Abortable<Loop>>,
    tell: mpsc::UnboundedSender<(u64, Checking)>,
    told: mpsc::UnboundedReceiver<(u64, Checking)>,
    number: u64,
    /// The facts of the last lines that had a loop: which one, which round, and how many readings it had when that ended.
    done: VecDeque<(String, u32, usize)>,
}

/// So many facts are remembered: more than a call can have open within the six seconds a doubt may last.
const REMEMBERED: usize = 64;

impl Again {
    pub(super) fn new(limit: Limit, config: &AgainConfig) -> Self {
        let (tell, told) = mpsc::unbounded_channel();
        Again {
            limit,
            most: config.loops_per_call,
            running: Vec::new(),
            loops: FuturesUnordered::new(),
            tell,
            told,
            number: 0,
            done: VecDeque::new(),
        }
    }

    /// Whether this fact needs a loop now. The app says the state of a fact again with every step of its loop: that is no new
    /// doubt. One that another engine opened later is.
    pub(super) fn wants(&mut self, open: &Open) -> bool {
        if let Some(running) = self
            .running
            .iter_mut()
            .find(|running| running.open.fact.id == open.fact.id)
        {
            if running.open.round >= open.round {
                if open.is_seen() {
                    running.open.fact.state = State::Checking;
                }
                return false;
            }
            running.stop.abort();
        }
        let is_old = |(id, round, readings): &(String, u32, usize)| {
            *id == open.fact.id
                && (*round > open.round
                    || (*round == open.round && *readings >= open.fact.readings.len()))
        };
        !self.done.iter().any(is_old)
    }

    /// Whether one more fact can be listened to at the same time. The limit itself says so again when the loop begins.
    pub(super) fn has_room(&self) -> bool {
        self.running.len() < self.most
    }

    /// Nothing listens to this fact, so nobody has to ask again.
    pub(super) fn left(&mut self, open: &Open) {
        self.remember(&open.fact.id, open.round, open.fact.readings.len());
    }

    fn remember(&mut self, fact_id: &str, round: u32, readings: usize) {
        self.done.retain(|(id, ..)| id != fact_id);
        self.done.push_back((fact_id.to_owned(), round, readings));
        if self.done.len() > REMEMBERED {
            self.done.pop_front();
        }
    }

    pub(super) fn start(
        &mut self,
        open: Open,
        place: Place,
        cut: Arc<Cut>,
        names: Arc<Names>,
        listeners: Listeners,
    ) {
        self.number += 1;
        let number = self.number;
        let (limit, tell) = (self.limit.clone(), self.tell.clone());
        let listen_for = names.to_listen_for(&Speech::of(Some(&place.language), &place.ear1.text, None));
        let listening: Loop = Box::pin(async move {
            let again = engines_again::Again::new(listeners.engines, listeners.judges)
                .show_words(listeners.show_words);
            let call = InCall {
                clips: &*cut,
                names: &listen_for,
                limit: &limit,
            };
            let done = again
                .listen(&place, &call, &mut |checking| {
                    let _ = tell.send((number, checking));
                })
                .await;
            listeners.money.looped(&place, &done);
            Says::End(number, Box::new((place, done)))
        });
        let (stop, stopped) = AbortHandle::new_pair();
        self.loops.push(Abortable::new(listening, stopped));
        self.running.push(Running {
            number,
            open,
            stop,
            names,
        });
    }

    /// The next thing a loop has to say; never, while none runs.
    pub(super) async fn next(&mut self) -> Said {
        loop {
            let says = tokio::select! {
                biased;
                // First that a listen began, then that the loop is over.
                Some((number, checking)) = self.told.recv() => Says::Try(number, checking),
                Some(ended) = self.loops.next() => ended.unwrap_or(Says::Stopped),
                else => std::future::pending().await,
            };
            if let Some(said) = self.said(says) {
                return said;
            }
        }
    }

    fn said(&mut self, says: Says) -> Option<Said> {
        match says {
            Says::Stopped => None,
            Says::Try(number, Checking { tries }) => {
                let running = self
                    .running
                    .iter_mut()
                    .find(|running| running.number == number)?;
                running.open.fact.state = State::Checking;
                Some(Said {
                    line_id: running.open.line_id.clone(),
                    answer: next_try(&running.open, tries),
                    no_money: false,
                })
            }
            Says::End(number, ended) => {
                let at = self
                    .running
                    .iter()
                    .position(|running| running.number == number)?;
                let running = self.running.swap_remove(at);
                let (place, done) = *ended;
                log(&done);
                let answer = news(&running.open, &place, &done, running.names.list());
                let readings = running
                    .open
                    .fact
                    .readings
                    .len()
                    .max(done.news.readings.len());
                self.remember(&running.open.fact.id, running.open.round, readings);
                Some(Said {
                    line_id: running.open.line_id,
                    answer,
                    no_money: done.news.why == Some(Why::Money),
                })
            }
        }
    }

    /// The app has closed this doubt: a tap, an answer, its own time limit.
    pub(super) fn stop(&mut self, fact_id: &str, round: u32) {
        self.stop_where(|open| open.fact.id == fact_id && open.round <= round);
    }

    /// The line was taken back.
    pub(super) fn gone(&mut self, line_id: &str) {
        self.stop_where(|open| open.line_id == line_id);
    }

    /// Whether a fact of this line is listened to.
    pub(super) fn listens_to(&self, line_id: &str) -> bool {
        let is_of = |running: &Running| running.open.line_id == line_id;
        self.running.iter().any(is_of)
    }

    /// The sound of this line goes now: nobody listens to it any more. Gives its facts, which are as open as before.
    pub(super) fn end(&mut self, line_id: &str) -> Vec<Open> {
        let is_of = |running: &&Running| running.open.line_id == line_id;
        let left = self.running.iter().filter(is_of);
        let left: Vec<Open> = left.map(|running| running.open.clone()).collect();
        self.gone(line_id);
        left
    }

    /// Another record begins: the ids of its facts may be the same ones again.
    pub(super) fn begin(&mut self) {
        self.stop_all();
        self.done.clear();
    }

    /// No right, no sound, no call any more.
    pub(super) fn stop_all(&mut self) {
        self.stop_where(|_| true);
        // Their sound goes now, not when the call is next asked.
        self.loops.clear();
    }

    fn stop_where(&mut self, which: impl Fn(&Open) -> bool) {
        self.running.retain(|running| {
            let stops = which(&running.open);
            if stops {
                running.stop.abort();
            }
            !stops
        });
    }
}

/// One row: which engines, how long, how much, how it ended. No word, no name, no line.
fn log(done: &Done) {
    let counts = &done.counts;
    tracing::info!(
        target: "assist_relay::telemetry",
        event = "listened_again",
        state = ?counts.state,
        why = ?counts.why,
        tries = counts.tries,
        ms = counts.ms,
        micro_usd = counts.micro_usd,
        listens = %serde_json::to_string(&counts.listens).unwrap_or_default(),
    );
}

#[cfg(test)]
#[allow(clippy::unwrap_used, clippy::expect_used)]
mod tests {
    use super::super::limits::Meter;
    use super::*;

    fn config() -> AgainConfig {
        AgainConfig {
            enabled: true,
            judges: vec!["gemini-3.8-flash".to_owned()],
            ..AgainConfig::default()
        }
    }

    #[test]
    fn a_mistake_in_the_file_is_said_before_the_relay_starts() {
        assert_eq!(config().check(), Ok(()));
        let with = |change: &dyn Fn(&mut AgainConfig)| {
            let mut config = config();
            change(&mut config);
            config.check()
        };
        let wrong: [&dyn Fn(&mut AgainConfig); 7] = [
            &|config| config.judges = vec!["gemini".to_owned()],
            &|config| config.judges = vec!["mai-2.5".to_owned()],
            &|config| config.loops_per_call = 0,
            &|config| config.loops_at_once = 0,
            &|config| config.usd_per_call = 0.0,
            &|config| config.usd_per_person = -1.0,
            &|config| config.usd_per_day = f64::NAN,
        ];
        for (n, wrong) in wrong.into_iter().enumerate() {
            assert!(with(wrong).is_err(), "{n}");
        }
        assert!(toml::from_str::<AgainConfig>("usd_per_cal = 0.3").is_err());
    }

    /// The value stands in the line two times. Its place counts, and where the place says nothing only the coin does.
    #[test]
    fn a_reading_is_found_at_its_own_place_however_this_ear_wrote_it() {
        let reading = |value: u32, unit: Option<&str>| Reading {
            kind: None,
            value: Some(json!(value)),
            unit: unit.map(str::to_owned),
            text: value.to_string(),
            ears: 2,
        };
        let names = NameList::new(&[]);
        let find = |wanted: &Reading, kind: &str, text: &str, near: Near| {
            let found = written(wanted, kind, text, "en", &names, near)?;
            Some((found.kind, found.start, found.text))
        };
        let line = "We make 4000 pieces and the rent is 4000 riyals now.";
        let (bare, coin) = (reading(4_000, None), reading(4_000, Some("riyal")));
        let rent = Some(("amount".to_owned(), 36, "4000 riyals".to_owned()));
        let pieces = Some(("number".to_owned(), 8, "4000".to_owned()));
        assert_eq!(find(&bare, "number", line, Near::Place((36, 40))), rent);
        assert_eq!(find(&coin, "amount", line, Near::Place((36, 40))), rent);
        assert_eq!(find(&bare, "number", line, Near::Place((8, 12))), pieces);
        for near in [Near::Share(0.16), Near::Place((0, 2))] {
            assert_eq!(find(&coin, "amount", line, near), rent);
            assert_eq!(find(&bare, "number", line, near), None);
        }

        let line = "The price is 5000 and 600 dirhams.";
        let (whole, last) = (reading(5_600, Some("dirham")), reading(600, Some("dirham")));
        let near = Near::Share(0.4);
        let both = Some(("amount".to_owned(), 13, "5000 and 600 dirhams".to_owned()));
        assert_eq!(find(&whole, "amount", line, near), both);
        let one = Some(("amount".to_owned(), 22, "600 dirhams".to_owned()));
        assert_eq!(find(&last, "amount", line, near), one);
        assert_eq!(find(&reading(5_900, None), "amount", line, near), None);

        let line = "It was 5,600 dirhams, now it is 5000 and 600 dirhams.";
        let old = Some(("amount".to_owned(), 7, "5,600 dirhams".to_owned()));
        let new = Some(("amount".to_owned(), 32, "5000 and 600 dirhams".to_owned()));
        assert_eq!(find(&whole, "amount", line, Near::Place((7, 12))), old);
        assert_eq!(find(&whole, "amount", line, Near::Place((32, 44))), new);
        assert_eq!(find(&whole, "amount", line, Near::Share(0.6)), None);
    }

    #[tokio::test(start_paused = true)]
    async fn a_new_day_has_new_money_and_a_call_keeps_its_own() {
        let config = config();
        let purse = Purse::new(&config);
        let first = purse.for_call("a", &config);
        first.stop();
        // A limit that is stopped stops nobody else's.
        let same_day = purse.for_call("a", &config);
        assert_eq!(purse.0.lock().unwrap().people.len(), 1);
        purse.for_call("b", &config);
        assert_eq!(purse.0.lock().unwrap().people.len(), 2);
        tokio::time::advance(DAY).await;
        purse.for_call("a", &config);
        assert_eq!(
            purse.0.lock().unwrap().people.len(),
            1,
            "nobody is remembered for longer than a day"
        );
        assert_eq!(same_day.micro_usd(), 0);
    }

    #[test]
    fn places_are_counted_in_letters_whatever_they_are_made_of() {
        // Each of these is one letter for the rules and two units for the record.
        let text = "👍👍 سبعة آلاف";
        assert_eq!(in_chars(text, [0, 4]), (0, 2));
        assert_eq!(in_chars(text, [5, 9]), (3, 7));
        assert_eq!(in_chars(text, [5, 900]), (3, text.chars().count()));
    }

    #[test]
    fn the_nearest_of_the_same_words_is_meant() {
        let text = "Noor said that Noor pays, not Nora.";
        let at = |near| words_in(text, "noor", "en", near);
        assert_eq!(at(Near::Place((0, 4))), Some((0, 4)));
        assert_eq!(at(Near::Place((15, 19))), Some((15, 19)));
        assert_eq!(at(Near::Share(0.5)), Some((15, 19)));
        assert_eq!(words_in(text, "Omar", "en", Near::Share(0.0)), None);
        assert_eq!(words_in(text, "", "en", Near::Share(0.0)), None);
    }

    #[test]
    fn every_listen_gets_its_part_of_one_clip() {
        let samples: Vec<i16> = (0..16_000_i32).map(|n| (n / 16) as i16).collect();
        let cut = Cut {
            clip: madad_engines::Clip::new(samples),
            short: OnceLock::new(),
            from_ms: 5_000,
            held: Hold::none(&Meter::for_all(1_000_000)),
        };
        let first = |from, to| {
            cut.part(from, to)
                .map(|clip| (clip.samples()[0], clip.ms()))
        };
        assert_eq!(first(5_000, 6_000), Some((0, 1_000)));
        assert_eq!(first(5_200, 5_700), Some((200, 500)));
        assert_eq!(first(5_200, 5_700), Some((200, 500)), "the same again");
        assert_eq!(first(5_300, 5_700), Some((300, 400)), "and another one");
        assert_eq!(
            first(4_000, 5_100),
            Some((0, 100)),
            "less where there is less"
        );
        assert_eq!(first(6_000, 7_000), None);
        assert_eq!(first(5_700, 5_200), None);
        assert_eq!(first(-1, i64::MIN), None);
        assert!(!format!("{cut:?}").contains("200"));
    }

    #[test]
    fn what_a_line_is_remembered_with_never_grows() {
        let mut known = Known::default();
        for n in 0..5 {
            known.wrote(Wrote {
                family: format!("f{n}"),
                text: "seven thousand".to_owned(),
            });
        }
        let families: Vec<&str> = known
            .ear2
            .iter()
            .map(|wrote| wrote.family.as_str())
            .collect();
        assert_eq!(families, ["f3", "f4"]);
        assert_eq!(known.bytes(), 28);
        assert!(!format!("{known:?}").contains("seven"));
    }
}
