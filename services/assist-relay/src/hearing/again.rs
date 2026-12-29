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
//! What no votes decide at all: a number that somebody said with a half or a quarter word (ڈھائی لاکھ, "one and a half thousand") may be confirmed, and
//! never gets another number in its place, nor is one without that word clear beside it. And "subah", morning, directly before a round number sounds as "sawa" does, a quarter more: that one
//! is heard again and asked, also when both ears wrote it ([`or_a_quarter_more`]).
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
use madad_core::listen_again::{or_a_quarter_more, said_with_a_part};
use madad_core::names::NameList;
use madad_core::text::tokens;
use madad_engines::again::{
    self as engines_again, Checking, Clips, Done, Ear, Highest, InCall, Limit, Place, Why,
};
use madad_engines::engine::Pending;
use madad_engines::{ClipEngine, Judge};
use madad_record::facts::{self, HeardLine};
use madad_record::input::{By, FactNews};
use madad_record::output::ListenAgain;
use madad_record::record::{Also, Fact, Line as Record, Reading, Sound, State};
use madad_sound::{Clip, Side};
use serde::Deserialize;
use serde_json::{Value, json};
use tokio::sync::{mpsc, watch};
use tokio::time::Instant;

use super::ears::{Names, Speech};
use super::limits::Hold;
use super::lines::{self, Answer, Lines, MAX_ID_BYTES};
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
    /// Nobody who hears it again can confirm it ([`place`]), or an answer had other words there. Then two ears that agree are not enough
    /// for it ([`Open::stays_open`]).
    pub is_lost: bool,
    /// Both ears agree and the app has no doubt, but a "subah" stands directly before the number: the red line comes from here.
    pub is_morning: bool,
    /// An ear wrote one of its readings with a half or a quarter word ([`Open::looks_at`]).
    pub has_a_part: bool,
    /// What the second engines wrote at its place with such a word, also one that answers while somebody listens ([`Again::hears`]).
    pub small: Vec<Small>,
    /// Whose engine wrote the line live, when the job says it. The relay may never have got the line's first job.
    pub ear1: Option<String>,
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
            is_morning: false,
            has_a_part: false,
            small: Vec::new(),
            ear1: job.ear1,
        }
    }
}

impl Open {
    /// Whether the user sees that it is checked.
    fn is_seen(&self) -> bool {
        self.fact.state == State::Checking
    }

    /// The record has 1,500 for "one and a half thousand", so only what the ears wrote says whether there was a small word.
    pub(super) fn looks_at(&mut self, of: &Of<'_>) {
        if !is_number(&self.fact.kind) {
            return;
        }
        let texts = || [of.heard].into_iter().chain(of.known.ear2.iter().map(|wrote| wrote.text.as_str()));
        let is_ours = |own: &Core| self.fact.readings.iter().any(|reading| reading.value.as_ref().and_then(Value::as_f64) == own.value.num());
        let is_part = |own: &Core| own.value.num().is_some() && is_ours(own) && said_with_a_part(own, of.lang());
        self.has_a_part = texts().any(|text| key_facts::read(text, Some(of.lang())).iter().any(is_part));
    }

    /// An ear wrote a small word there that is quickly lost: "sawa" and its like, or a "subah" that may be one.
    fn has_a_small_word(&self) -> bool {
        self.is_morning || self.has_a_part
    }

    /// Nobody can confirm it. `as_written`: how the ears wrote it, for the question.
    pub(super) fn lost(mut self, as_written: AsWritten) -> Self {
        self.is_lost = true;
        if let [first] = self.fact.readings.as_mut_slice() {
            if let Some(own) = as_written.whole {
                *first = Reading { ears: first.ears, ..*own };
            }
            self.fact.readings.extend(as_written.in_two.map(|reading| *reading));
        }
        self
    }

    /// A listen that nobody sees begins. From now on two ears that agree are not enough for the app: somebody has to confirm it. Of a number behind
    /// a "subah" the red line comes now.
    pub(super) fn begins(&self) -> Option<Answer> {
        if self.is_seen() {
            return None;
        }
        if self.is_morning {
            return self.turns_red();
        }
        self.says(self.fact.clone(), None)
    }

    /// The red line under a number that the app has called clear, with both readings. When nobody listens to it, the app asks as soon as its own time is
    /// over.
    fn turns_red(&self) -> Option<Answer> {
        self.says(
            Fact {
                state: State::Checking,
                ..self.fact.clone()
            },
            None,
        )
    }

    /// What was heard besides, while nobody has seen a doubt: the red line, and at once the question. With one reading there is nothing to
    /// ask, so the red line stays until the app's own time is over, and then it is not checked.
    fn in_doubt(&self) -> State {
        match self.fact.readings.len() {
            0 | 1 => State::Checking,
            _ => State::Unsure,
        }
    }

    /// Both readings stay, with the question; an ordinary word is only marked. The keeper alone decides what that means for
    /// a fact that nobody saw in doubt.
    pub(super) fn stays_open(&self) -> Option<Answer> {
        if self.is_morning && !self.is_seen() {
            return self.turns_red();
        }
        let state = match (self.is_seen(), self.fact.kind.as_str()) {
            (_, "word") => State::Unsure,
            (true, _) => State::Ask,
            (false, kind) if self.is_lost && !is_words(kind) => self.in_doubt(),
            // The keeper would show it as not checked until the other one is clear.
            (false, _) if self.waits => return None,
            // Two ears agree on it, and nobody saw a doubt: that is enough when no third one may be asked. When one was asked, the
            // app knows it ([`Open::begins`]).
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
            vote: false,
        };
        Some(Answer {
            of: "fact",
            data: serde_json::to_value(news).ok()?,
            wrote: None,
        })
    }
}

/// The facts of a settled line that are open: those the user sees in doubt, and those that wait for a check nobody sees,
/// because both ears heard the same and ear 1 was not sure of it, or because an ordinary word differs. And each number that a "subah" stands
/// directly before, whatever the app thinks of it.
pub(super) fn open(line: &Record) -> Vec<Open> {
    let waits = |fact: &&Fact| match fact.state {
        State::Checking => true,
        // The other one has the red line, and it waits for that.
        State::Held if is_beside(fact, line, State::Checking) => false,
        State::Held => fact.ears.unwrap_or(1) >= 2 || fact.readings.len() > 1,
        _ => false,
    };
    let mornings = mornings(line);
    let more = |fact: &Fact| {
        let of_it = |(id, _): &&(String, Reading)| is_plain(fact) && *id == fact.id;
        mornings.iter().find(of_it).map(|(_, more)| more.clone())
    };
    let one = |fact: &Fact| match more(fact) {
        Some(more) => Some(behind_a_morning(line, fact, more)),
        None => waits(&fact).then(|| one_open(line, fact)),
    };
    line.facts
        .iter()
        .filter(|fact| fact.id.len() <= MAX_ID_BYTES)
        .filter_map(one)
        .take(MAX_OPEN)
        .collect()
}

/// Whether the app has only one number for it, and no doubt. Not checked: the line got no second ear at all.
fn is_plain(fact: &Fact) -> bool {
    matches!(fact.state, State::Held | State::Clear | State::NotChecked) && fact.readings.len() <= 1
}

/// The numbers of a line that a "subah" stands directly before: which fact, and what it is when that was a "sawa".
fn mornings(line: &Record) -> Vec<(String, Reading)> {
    let Some(heard) = line.heard.as_ref().map(|heard| heard.text.as_str()) else {
        return Vec::new();
    };
    let lang = line.lang.as_deref().unwrap_or_else(|| guess_lang(heard));
    let of = |(own, more): (Core, f64)| {
        let is_it = |fact: &&Fact| is_number(&fact.kind) && fact.in_heard.is_some_and(|at| stands_at(&own, in_chars(heard, at)));
        let fact = line.facts.iter().find(is_it)?;
        Some((fact.id.clone(), a_quarter_more(fact, &own, more, lang)))
    };
    or_a_quarter_more(heard, lang).into_iter().filter_map(of).collect()
}

/// Whether this fact of the shared rules has words at this place, in characters.
pub(super) fn stands_at(own: &Core, (from, to): (usize, usize)) -> bool {
    own.start < to as i64 && (from as i64) < own.end
}

/// The number as it is with a "sawa" before it, for the question.
pub(super) fn a_quarter_more(fact: &Fact, own: &Core, more: f64, lang: &str) -> Reading {
    let sawa = if key_facts::language(lang) == "ur" { "سوا" } else { "sawa" };
    Reading {
        kind: None,
        // A quarter of a hundred is a whole number already.
        value: Some(json!(more as i64)),
        unit: fact.unit.clone(),
        text: format!("{sawa} {}", own.text),
        ears: 1,
    }
}

fn behind_a_morning(line: &Record, fact: &Fact, more: Reading) -> Open {
    let mut open = one_open(line, fact);
    open.is_morning = true;
    open.fact.readings.push(more);
    open
}

/// A number with a small word that is quickly lost, as a second engine wrote it at the place of a fact.
#[derive(Clone, PartialEq)]
pub(super) struct Small {
    own: Core,
    /// Behind a "subah": what it is when that was a "sawa".
    more: Option<f64>,
}

/// Each number with a half, a quarter or a "subah" that a second engine wrote where this one stands.
pub(super) fn small_words(fact: &Fact, of: &Of<'_>) -> Vec<Small> {
    let lang = of.lang();
    let mut all = Vec::new();
    for wrote in of.known.ear2.iter().filter(|_| is_number(&fact.kind)) {
        let is_part = |own: &Core| own.value.num().is_some() && said_with_a_part(own, lang);
        let parts = key_facts::read(&wrote.text, Some(lang)).into_iter().filter(is_part).map(|own| Small { own, more: None });
        let mornings = or_a_quarter_more(&wrote.text, lang).into_iter().map(|(own, more)| Small { own, more: Some(more) });
        let found: Vec<Small> = parts.chain(mornings).collect();
        if !found.is_empty() {
            let there = place_in(fact, of.heard, &wrote.text, lang);
            all.extend(found.into_iter().filter(|small| there.is_none_or(|at| stands_at(&small.own, at))));
        }
    }
    all
}

/// Where the words of this fact stand in the `text` of a second engine. `heard`: ear 1's. `None`: nobody can say.
pub(super) fn place_in(fact: &Fact, heard: &str, text: &str, lang: &str) -> Option<(usize, usize)> {
    let at = in_chars(heard, fact.in_heard?);
    two_ears(heard, text, lang).places.in_second(at)
}

/// The value of a reading, when it is a number.
fn number_of(reading: &Reading) -> Option<f64> {
    reading.value.as_ref().and_then(Value::as_f64)
}

/// The numbers of a line that only a second ear wrote a "subah" before. The line that the app settles has no word of it, so nobody else would ask. From now
/// on each one is in doubt here too, so it is found one time.
pub(super) fn mornings_of_ear2(line: &mut Record, of: &Of<'_>) -> Vec<Open> {
    let mut found = Vec::new();
    for wrote in &of.known.ear2 {
        let mornings = or_a_quarter_more(&wrote.text, of.lang());
        if mornings.is_empty() {
            continue;
        }
        let beside = two_ears(of.heard, &wrote.text, of.lang());
        for (own, more) in mornings {
            // The same number may stand there once more, without that word.
            let is_there = |fact: &Fact| {
                let there = fact.in_heard.and_then(|at| beside.places.in_second(in_chars(of.heard, at)));
                there.is_none_or(|at| stands_at(&own, at))
            };
            let is_it = |fact: &&Fact| {
                // A check that knew nothing of the "subah" has made it clear, against another ear.
                let is_clear = fact.state == State::Clear && !fact.readings.iter().any(|reading| number_of(reading) == Some(more));
                let is_open_to_it = is_plain(fact) || is_clear;
                is_number(&fact.kind) && is_open_to_it && fact.value.as_ref().and_then(Value::as_f64) == own.value.num() && is_there(fact)
            };
            let Some(at) = line.facts.iter().position(|fact| is_it(&fact)) else {
                continue;
            };
            let fact = &line.facts[at];
            found.push(behind_a_morning(line, fact, a_quarter_more(fact, &own, more, of.lang())));
            line.facts[at].state = State::Checking;
        }
    }
    found.truncate(MAX_OPEN);
    found
}

/// A line that settled before a second engine answered, when facts of it are `held` until one does, and one with a number that such an engine may have
/// written a "subah" before. Only what [`both_heard`] and [`mornings_of_ear2`] need is kept of it.
pub(super) fn waits_for_ear2(line: Record) -> Option<Record> {
    let heard = line.heard.as_ref().map_or("", |heard| heard.text.as_str());
    let is_urdu = key_facts::language(line.lang.as_deref().unwrap_or_else(|| guess_lang(heard))).starts_with("ur");
    let waits = |fact: &Fact| {
        let is_held = fact.state == State::Held && fact.ears.unwrap_or(1) < 2 && fact.readings.len() < 2;
        is_held || is_urdu && is_number(&fact.kind) && is_plain(fact)
    };
    line.facts.iter().any(waits).then(|| Record {
        translation: None,
        heard: None,
        ..line
    })
}

/// This number is clear now, and the line may have other words than before. In Urdu a second engine may still write a "subah" before it, so the relay keeps
/// the line as it is now. `None`: it is no such number, or two ears have made it clear, and then the words stay.
pub(super) fn clear_now(line: Record, fact_id: &str, by: By) -> Option<Cleared> {
    let is_urdu = key_facts::language(line.lang.as_deref().unwrap_or_else(|| guess_lang(&line.shown.text))).starts_with("ur");
    let is_it = |fact: &Fact| fact.id == fact_id && is_number(&fact.kind);
    // What our user has tapped stays in every language ([`leave_chosen`]).
    let is_kept = (is_urdu && !matches!(by, By::Ears | By::Ear2) || by == By::Tap) && line.facts.iter().any(is_it);
    is_kept.then(|| Cleared {
        line: Record { translation: None, heard: None, ..line },
        fact_id: fact_id.to_owned(),
        by_a_check: by == By::ListenAgain,
    })
}

/// A line with a number that has become clear ([`clear_now`]).
pub(super) struct Cleared {
    pub line: Record,
    fact_id: String,
    /// Not our user, and not the one who said it: they know it, and nobody asks them once more.
    by_a_check: bool,
}

impl Cleared {
    /// The number that our user has chosen, or that the one who said it has said again.
    pub(super) fn chosen(&self) -> Option<Chosen> {
        let fact = self.line.facts.iter().find(|fact| !self.by_a_check && fact.id == self.fact_id)?;
        let (id, kind, unit) = (fact.id.clone(), fact.kind.clone(), fact.unit.clone());
        Some(Chosen { id, kind, value: fact.value.as_ref()?.as_f64()?, unit })
    }

    /// The line for [`mornings_of_ear2`] and [`both_heard`]. `before`: how it was kept until now. What the relay knows of its other facts stays.
    pub(super) fn after(self, before: Option<&Record>) -> Record {
        let Cleared { mut line, fact_id, by_a_check } = self;
        for fact in &mut line.facts {
            let known = || before.and_then(|line| line.facts.iter().find(|old| old.id == fact.id)).map(|old| old.state);
            // Doubted: nobody has to find it here.
            fact.state = match fact.id == fact_id {
                true if by_a_check => State::Clear,
                true => State::Checking,
                false => known().unwrap_or(State::Checking),
            };
        }
        line
    }
}

/// A number that our user has chosen, as it stands on their button.
pub(super) struct Chosen {
    pub id: String,
    kind: String,
    value: f64,
    unit: Option<String>,
}

impl Chosen {
    pub(super) fn bytes(&self) -> usize {
        size_of::<Self>() + self.id.len() + self.kind.len() + self.unit.as_ref().map_or(0, String::len)
    }

    /// Whether ear 1 has this number at the place of the fact, and the other ear `wrote` it there too, so that the only doubt is that it may be another
    /// one as well: صبح تین لاکھ. Another number, another coin, a price for each month and everything else is news.
    fn is_all_that_was_heard(&self, fact: &Fact, wrote: &str, of: &Of<'_>) -> bool {
        let is_mine = |reading: &Reading| reading.kind.as_ref().is_none_or(|kind| *kind == self.kind);
        let ([own, more], Some(at)) = (&*fact.readings, fact.in_heard) else { return false };
        let is_own = fact.kind == self.kind && is_mine(own) && number_of(own) == Some(self.value) && own.unit == self.unit;
        if !is_own || !is_mine(more) || more.unit.is_some() && more.unit != self.unit {
            return false;
        }
        let at = in_chars(of.heard, at);
        // The same number may stand there once more.
        let Some(there) = two_ears(of.heard, wrote, of.lang()).places.in_second(at) else { return false };
        let find = |text: &str, at: (usize, usize)| {
            let is_it = |one: &Core| one.value.num() == Some(self.value) && stands_at(one, at);
            key_facts::read(text, Some(of.lang())).into_iter().find(is_it)
        };
        let (Some(first), Some(second)) = (find(of.heard, at), find(wrote, there)) else { return false };
        let is_same_thing = first.kind == second.kind && first.unit == second.unit || second.kind == "number" && second.unit.is_none();
        let is_bare = |one: &Core| one.per.is_none() && one.range.is_none() && !one.except;
        let other = second.or_else.or(first.or_else);
        is_same_thing && is_bare(&first) && is_bare(&second) && other.is_some() && number_of(more) == other
    }
}

/// Our user has chosen these numbers of the line (`chosen`), and only then another ear answers, with `data` ([`super::compare`]). When it `wrote` the
/// very number that they chose, it says nothing new, also where that may be another one as well ([`Chosen::is_all_that_was_heard`]): nobody is asked
/// again. Everything else that it heard still opens a doubt.
pub(super) fn leave_chosen(data: &mut Value, chosen: &[Chosen], wrote: &str, of: &Of<'_>) {
    for value in data.get_mut("facts").and_then(Value::as_array_mut).into_iter().flatten() {
        let Ok(mut fact) = Fact::deserialize(&*value) else { continue };
        let is_it = |one: &Chosen| one.id == fact.id && fact.state == State::Checking && one.is_all_that_was_heard(&fact, wrote, of);
        if chosen.iter().any(is_it) {
            fact.state = State::Held;
            fact.readings.truncate(1);
            if let Ok(fact) = serde_json::to_value(fact) {
                *value = fact;
            }
        }
    }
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
        is_morning: false,
        has_a_part: false,
        small: Vec::new(),
        ear1: None,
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

impl<'a> Of<'a> {
    pub(super) fn new(line: &'a lines::Line, known: &'a Known) -> Self {
        Of {
            side: line.side,
            start_ms: line.start_ms,
            end_ms: line.end_ms,
            lang: line.lang.as_deref(),
            heard: &line.heard,
            known,
        }
    }

    fn lang(&self) -> &str {
        self.lang.unwrap_or_else(|| guess_lang(self.heard))
    }
}

/// A number that an ear wrote in two pieces, as it stands there: why nobody listens to it, and what the question says. `None`: it does not
/// stand there, or not for certain.
type InTwo = Option<Box<Reading>>;

/// What the question about a number says when nobody listens to it.
#[derive(Default)]
pub(super) struct AsWritten {
    in_two: InTwo,
    /// The whole number of ear 2 with its coin, when the record has none.
    whole: InTwo,
}

impl From<InTwo> for AsWritten {
    fn from(in_two: InTwo) -> Self {
        AsWritten { in_two, whole: None }
    }
}

/// A reading of the record, to be found again in what an ear wrote.
#[derive(Clone, Copy)]
struct Wanted<'a> {
    reading: &'a Reading,
    kind: &'a str,
    /// "At 5" is a number and may be a time.
    also: &'a [Also],
}

/// Where the loop has to listen ([`place_of`]). Behind a "subah" the second reading is nobody's words when both ears wrote the same: then whoever
/// hears it again says whether it was a "sawa".
pub(super) fn place(open: &Open, of: &Of<'_>, names: &NameList) -> Result<Place, AsWritten> {
    let found = place_of(open, of, names);
    match found.is_err().then(|| without_the_quarter(open, of)).flatten() {
        Some(plain) => place_of(&plain, of, names),
        None => found,
    }
}

/// A number behind a "subah" as both ears wrote it, without the reading that is a quarter more. `None`: it is no such number in any ear, or one of
/// them heard something else there.
fn without_the_quarter(open: &Open, of: &Of<'_>) -> Option<Open> {
    let at = in_chars(of.heard, open.fact.in_heard?);
    let [first, second] = open.fact.readings.as_slice() else {
        return None;
    };
    let value = |reading: &Reading| reading.value.as_ref().and_then(Value::as_f64);
    let is_ours = |(own, more): &(Core, f64)| own.value.num() == value(first) && Some(*more) == value(second);
    let of_ear1 = or_a_quarter_more(of.heard, of.lang()).into_iter().filter(|(own, _)| stands_at(own, at));
    let of_ear2 = of.known.ear2.iter().flat_map(|wrote| or_a_quarter_more(&wrote.text, of.lang()));
    of_ear1.chain(of_ear2).any(|own| is_ours(&own)).then(|| Open {
        fact: Fact {
            state: State::Held,
            readings: vec![Reading { ears: 2, ..first.clone() }],
            ..open.fact.clone()
        },
        ..open.clone()
    })
}

/// Where the loop has to listen: the line, and what each ear wrote at the place of the fact. `Err`: nobody who hears it again can say who
/// is right, because the readings of the record do not stand in what the ears wrote, or a number does not stand there one time and in one
/// piece. Then with the number as it stands there in two pieces.
fn place_of(open: &Open, of: &Of<'_>, names: &NameList) -> Result<Place, AsWritten> {
    let lang = of.lang();
    let fact = &open.fact;
    let kind = |reading: &Reading| reading.kind.clone().unwrap_or_else(|| fact.kind.clone());
    let first = fact.readings.first().ok_or(None)?;
    let of_both = fact.readings.len() == 1 && first.ears >= 2;
    if open.round == 1 && !of_both && fact.readings.len() != 2 {
        // Something else stands at the same words, and is one more reading of this fact. No vote can settle both.
        return Err(AsWritten::default());
    }
    // The button of "8 و40,000 ريال" says a plain 40,000, so what the ears wrote has to say that it is only a piece.
    let is_last_piece = |reading: &Reading| {
        let mut heard = std::iter::once(of.heard).chain(of.known.ear2.iter().map(|wrote| wrote.text.as_str()));
        reading.value.as_ref().is_some_and(|value| heard.any(|heard| facts::is_last_piece(heard, lang, value)))
    };
    let in_pieces = |reading: &Reading| facts::in_pieces(&fact.kind, reading) || is_last_piece(reading);
    if fact.readings.iter().any(in_pieces) || facts::or_a_thousandth(fact) {
        // "6 to 7,000 dollars", "750.000 dinars": who writes these words once more has not said which number it was.
        return Err(AsWritten::default());
    }
    let second = if of_both {
        Some(first)
    } else {
        fact.readings.get(1)
    };
    if let Some(second) = second {
        let is_not = |reading: &Reading| kind(reading) == "not";
        if is_said(first) && is_said(second) && is_not(first) != is_not(second) {
            return Err(AsWritten::default());
        }
    }
    let at = fact.in_heard.map(|at| in_chars(of.heard, at)).ok_or(None)?;
    let first_kind = kind(first);
    // They belong to the value that ear 1 heard.
    let of_first = Wanted { reading: first, kind: &first_kind, also: &fact.also };
    let in_ear2 = |text: &str| in_second(of_first, (of.heard, at), text, lang, names);
    // Ear 1 has no certain place for it. Then the question has the words of ear 2, when that one wrote it in two pieces.
    let of_ear2 = || of.known.ear2.iter().rev().find_map(|wrote| in_ear2(&wrote.text).err()?);
    let with_coin = || {
        let own = |text: &str| {
            let there = in_ear2(text).ok()?;
            let is_there = |(_, _, at): &(Fact, Reading, (usize, usize))| (at.0 as i64) < there.end && there.start < at.1 as i64;
            own_facts(text, lang, names).into_iter().find(is_there).map(|(_, own, _)| own).filter(|own| own.unit.is_some())
        };
        of.known.ear2.iter().rev().find_map(|wrote| own(&wrote.text)).filter(|_| first.unit.is_none()).map(Box::new)
    };
    let ear1 = match is_said(first) {
        true => {
            let own = written(of_first, of.heard, lang, names, Near::Place(at));
            Some(own.map_err(|in_two| match in_two {
                Some(_) => AsWritten { in_two, whole: with_coin() },
                None => of_ear2().into(),
            })?)
        }
        false => None,
    };
    let is_elsewhere = |own: &Core| own.end <= at.0 as i64 || at.1 as i64 <= own.start;
    if ear1.as_ref().is_some_and(is_elsewhere) {
        return Err(AsWritten::default());
    }
    // Every "not" has the same value, so another one of the line would be found, and the votes would be about that one.
    let of_not = second.filter(|second| is_said(second) && !of_both && kind(second) == "not");
    if of_not.is_some_and(|not| !is_one_place(not, of.known.ear2.iter().map(|wrote| wrote.text.as_str()))) {
        return Err(AsWritten::default());
    }
    // The last one that opened a doubt first: the record has what it heard.
    let mut ear2 = None;
    let mut as_written = None;
    for wrote in second.into_iter().flat_map(|_| of.known.ear2.iter().rev()) {
        let fact = match second.filter(|second| is_said(second)) {
            Some(second) => {
                let kind = kind(second);
                let also = if of_both { &fact.also[..] } else { &[] };
                match in_second(Wanted { reading: second, kind: &kind, also }, (of.heard, at), &wrote.text, lang, names) {
                    Ok(fact) if of_not.is_some_and(|not| !is_of(&fact, not, &wrote.text)) => continue,
                    Ok(fact) => Some(fact),
                    Err(other) => {
                        as_written = as_written.or(other);
                        continue;
                    }
                }
            }
            None => None,
        };
        ear2 = Some((wrote, fact));
        break;
    }
    if ear2.is_none() && (open.round == 1 || ear1.is_none()) {
        return Err(as_written.into());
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
        start_ms: i64::try_from(of.start_ms).map_err(|_| None)?,
        end_ms: i64::try_from(of.end_ms).map_err(|_| None)?,
        said_ms: said_ms(fact, of),
        language: lang.to_owned(),
        english_inside: super::compare::has_english_inside(of.heard),
        ear1: ear(family(of.known.ear1.as_deref()), of.heard),
        ear2: second,
        sounds_alike: false,
        quiet: of_both && !open.is_seen(),
        round: open.round,
    };
    Ok(place_of.at(&Doubt::new(&fact.kind, ear1, place)))
}

/// When ear 1 heard this fact. Where it gave no times the record has a guess by the letters of the line, or the whole line, and that one says
/// nothing. A guess that is wrong takes a yes away or asks; it makes nothing clear.
fn said_ms(fact: &Fact, of: &Of<'_>) -> Option<(i64, i64)> {
    let [from, to] = fact.sound.filter(|sound| *sound != [of.start_ms, of.end_ms])?;
    let is_in_line = of.start_ms <= from && from < to && to <= of.end_ms;
    is_in_line.then_some((i64::try_from(from).ok()?, i64::try_from(to).ok()?))
}

/// Where the words that the record wrote for this reading stand in a text, in its characters. The record may have parted a word (مو كراتشي for
/// موكراتشي), so only the letters count.
fn places_of(reading: &Reading, text: &str) -> Vec<(usize, usize)> {
    let letters: Vec<(usize, char)> = text.chars().enumerate().filter(|(_, c)| !c.is_whitespace()).collect();
    let wanted: Vec<char> = reading.text.chars().filter(|c| !c.is_whitespace()).collect();
    if wanted.is_empty() {
        return Vec::new();
    }
    let is_there = |row: &&[(usize, char)]| row.iter().zip(&wanted).all(|((_, c), wanted)| c == wanted);
    letters.windows(wanted.len()).filter(is_there).map(|row| (row[0].0, row[row.len() - 1].0 + 1)).collect()
}

/// Whether the texts of ear 2 leave no doubt which words the record meant: they stand once in each text that has them, and have the same
/// letters before them or behind them in all of these.
fn is_one_place<'a>(reading: &Reading, texts: impl Iterator<Item = &'a str>) -> bool {
    let around = |text: &str, (from, to): (usize, usize)| {
        let letters = |part: &mut dyn Iterator<Item = char>| part.filter(|c| c.is_alphanumeric()).flat_map(char::to_lowercase).collect::<String>();
        (letters(&mut text.chars().take(from)), letters(&mut text.chars().skip(to)))
    };
    let mut first: Option<(String, String)> = None;
    for text in texts {
        let places = places_of(reading, text);
        let [place] = places[..] else {
            if places.is_empty() {
                continue;
            }
            return false;
        };
        let here = around(text, place);
        match &first {
            Some(first) if first.0 != here.0 && first.1 != here.1 => return false,
            Some(_) => {}
            None => first = Some(here),
        }
    }
    true
}

/// Whether this fact stands inside the words that the record wrote for this reading. See [`is_one_place`].
fn is_of(fact: &Core, reading: &Reading, text: &str) -> bool {
    places_of(reading, text).iter().any(|(from, to)| fact.start < *to as i64 && (*from as i64) < fact.end)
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

/// The reading of ear 2 in its own text, beside the words `at` of ear 1.
fn in_second(
    wanted: Wanted<'_>,
    (heard, at): (&str, (usize, usize)),
    text: &str,
    lang: &str,
    names: &NameList,
) -> Result<Core, InTwo> {
    let beside = two_ears(heard, text, lang);
    let there = beside.places.in_second(at);
    let share = at.0 as f64 / heard.chars().count().max(1) as f64;
    let found = written(wanted, text, lang, names, there.map_or(Near::Share(share), Near::Place));
    if !matches!(found, Err(None)) {
        return found;
    }
    // "1 thing" and "one thing" are the same words, and in the second one no fact stands.
    let is_here = |own: &&Core| own.start < at.1 as i64 && (at.0 as i64) < own.end;
    let own = beside.first.iter().find(is_here).ok_or(None)?;
    let (start, end) = there.filter(|_| beside.pairs.contains(&(own.uid, own.uid))).ok_or(None)?;
    let words = text.chars().skip(start).take(end - start).collect();
    Ok(Core { text: words, start: start as i64, end: end as i64, ..own.clone() })
}

/// What the reading `wanted` is in this ear's own text: the fact of the shared rules, with its place there. The record is read by
/// the same rules, so the same words give the same value again. `near`: which one, when the same word stands there more than once. That
/// is not good enough for a number ([`number_in`]).
fn written(wanted: Wanted<'_>, text: &str, lang: &str, names: &NameList, near: Near) -> Result<Core, InTwo> {
    if is_number(wanted.kind) {
        return number_in(wanted, text, lang, names, near);
    }
    let Wanted { reading: wanted, kind, .. } = wanted;
    let own = own_facts(text, lang, names);
    let own = own.iter().filter(|(fact, own, _)| fact.kind == kind && is_same(own, wanted, kind));
    let nearest = own.map(|(.., at)| *at).min_by_key(|at| near.far(*at, text.chars().count()));
    // A name that is on no list and an ordinary word are no facts for the reader: they stand there as they are.
    let words = || words_in(text, &wanted.text, lang, near).filter(|_| is_words(kind));
    let at = nearest.or_else(words).ok_or(None)?;
    core_at(text, at, lang, wanted, kind).ok_or(None)
}

/// The number `wanted` where it stands in this ear's own text, one time and in one piece. Of "20 for 20 riyals" nobody knows which one an
/// answer means. "200 and 50 thousand" may be one number or two: then `Err` has it as it stands there. Not always of the same kind: "4000"
/// is a number and "4000 riyals" an amount, and for two ears they are one value.
fn number_in(wanted: Wanted<'_>, text: &str, lang: &str, names: &NameList, near: Near) -> Result<Core, InTwo> {
    let Wanted { reading: wanted, kind, also } = wanted;
    let is_wanted = |own: &Reading, own_kind: &str, own_also: &[Also]| match own_kind == kind {
        true => is_same(own, wanted, kind),
        false => {
            let with = |reading: &Reading, kind: &str, also: &[Also]| Fact { also: also.to_vec(), ..as_fact(reading, kind) };
            facts::same(&with(own, own_kind, own_also), &with(wanted, kind, also))
        }
    };
    let mut pieces = Vec::new();
    for last in key_facts::read(text, Some(lang)) {
        let Some(of_two) = &last.pieces else { continue };
        let words = (of_two.at.0 as usize, last.end as usize);
        let reading = |value: Option<f64>| Reading {
            kind: Some(last.kind.clone()).filter(|own| own != kind),
            value: value.map(|value| json!(value)),
            unit: last.unit.clone(),
            text: text.chars().skip(words.0).take(words.1.saturating_sub(words.0)).collect(),
            ears: 1,
        };
        if is_wanted(&reading(Some(of_two.value)), &last.kind, &[]) {
            // "The old price was 5,600, now it is 5000 and 600": these are not the words of the old one.
            let is_here = matches!(near, Near::Share(_)) || near.far(words, 0) == 0;
            return Err(is_here.then(|| Box::new(reading(last.value.num()))));
        }
        if !engines_again::is_apart(&last, text, lang) {
            pieces.push(words);
        }
    }
    let own = own_facts(text, lang, names);
    let mut own = own.iter().filter(|(fact, own, _)| is_wanted(own, &fact.kind, &fact.also));
    let (Some((fact, own, at)), None) = (own.next(), own.next()) else {
        return Err(None);
    };
    if pieces.iter().any(|(start, end)| *start < at.1 && at.0 < *end) {
        return Err(None);
    }
    core_at(text, *at, lang, own, &fact.kind).ok_or(None)
}

/// The facts of a text as the record reads them: the fact, its reading, and where it stands.
fn own_facts(text: &str, lang: &str, names: &NameList) -> Vec<(Fact, Reading, (usize, usize))> {
    let line = HeardLine {
        text,
        lang,
        start_ms: 0,
        end_ms: 1,
        words: &[],
    };
    let of = |fact: Fact| {
        let at = in_chars(text, fact.in_heard?);
        let reading = fact.readings.first()?.clone();
        Some((fact, reading, at))
    };
    facts::finished(&line, names).1.into_iter().filter_map(of).collect()
}

/// The fact of the shared rules at this place.
fn core_at(text: &str, (start, end): (usize, usize), lang: &str, own: &Reading, kind: &str) -> Option<Core> {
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
        Core::new(kind, own.value.as_ref()?.as_f64()?, own.unit.as_deref())
    };
    (fact.text, fact.start, fact.end) = (words, start as i64, end as i64);
    Some(fact)
}

/// What is counted. The same value may stand in a line two times, for two things.
fn is_number(kind: &str) -> bool {
    matches!(kind, "amount" | "number" | "percent" | "duration" | "time" | "date" | "code")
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
    // "4000" of ear 1 is the same as the riyals of ear 2 and as the dollars of this one. The question has both coins.
    if let [bare, other] = fact.readings.as_mut_slice()
        && bare.unit.is_none()
        && other.unit.is_some()
        && facts::same(&as_fact(bare, &fact.kind), &as_fact(other, &fact.kind))
        && let Some(coin) = place.ear2.as_ref().and_then(|ear2| ear2.fact.as_ref())
        && let Some(coin) = as_read(open, place, coin, names).filter(|coin| coin.unit.is_some())
    {
        *bare = Reading {
            ears: bare.ears,
            ..coin
        };
    }
    let left = |mut fact: Fact| {
        // An ear wrote "subah" before one of these numbers: the question knows the other one too, whoever has the most votes.
        for Small { own, more } in &open.small {
            let has = |number: Option<f64>| fact.readings.iter().any(|one| number_of(one) == number);
            if let Some(more) = more.filter(|more| has(own.value.num()) && !has(Some(*more))) {
                fact.readings.push(a_quarter_more(&open.fact, own, more, &place.language));
            }
        }
        let is_open = news.readings.len() > 1;
        let heard_other_words = |listen: &engines_again::Listen| listen.answer == "elsewhere";
        let left = Open {
            fact,
            is_lost: news.state == engines_again::State::NotChecked
                && done.counts.listens.iter().any(heard_other_words),
            ..open.clone()
        };
        if is_open && !open.is_seen() && open.fact.kind != "word" {
            // Somebody heard something else, and the red line is not there yet: the keeper puts it first. That "5" may be a time as well
            // belongs to its own words. For the record it would be a part of the "9 pm" too, and then both are one.
            return left.says(
                Fact {
                    state: left.in_doubt(),
                    also: Vec::new(),
                    ..left.fact.clone()
                },
                None,
            );
        }
        left.stays_open()
    };
    let nobody_can_read = |clear: &Core| is_unreadable(clear, place);
    if news.state != engines_again::State::Clear || news.fact.as_ref().is_some_and(nobody_can_read) {
        return left(fact);
    }
    if is_for_our_user(place, news, &open.small) {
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
                // The "pm" of a time is no unit of the number 5.
                now.unit = as_read(open, place, news.fact.as_ref()?, names)
                    .filter(|reading| reading.kind.as_ref().unwrap_or(&open.fact.kind) == &now.kind)
                    .and_then(|reading| reading.unit);
            }
            open.says(now, words)
        }
        None => left(fact),
    }
}

/// Whether only our user can say which number it is, however many voted for one. A half or a quarter word is quickly lost, and who did not hear
/// it proves nothing: the number with it may be confirmed where it stands, and that is all. It gets no other number in its place, takes no other
/// one's, and beside it a number without such a word is not clear. And a "subah" that an ear wrote directly before the number may always have been
/// a "sawa". `small`: what the second engines wrote there, also those that this check did not know when it began.
fn is_for_our_user(place: &Place, news: &engines_again::News, small: &[Small]) -> bool {
    let lang = place.language.as_str();
    // A reading has the words of the first one who heard it, and "2.5 million" may stand behind a 2,500,000.
    let ears = [Some(&place.ear1), place.ear2.as_ref()].into_iter().flatten().map(|ear| &ear.fact);
    let heard = news.readings.iter().map(|heard| &heard.fact).chain(ears).flatten();
    let of_others = small.iter().filter(|small| small.more.is_none()).map(|small| &small.own);
    let parts: Vec<&Core> = heard.filter(|fact| said_with_a_part(fact, lang)).chain(of_others).collect();
    let is_confirmed = news.words.is_none() && news.fact.as_ref().is_some_and(|clear| parts.iter().any(|part| same(part, clear)));
    // What an ear wrote behind a "subah" at this place.
    let behind_a_morning = |ear: &Ear| {
        let own = ear.fact.clone()?;
        let is_it = |(number, _): &(Core, f64)| number.start < own.end && own.start < number.end;
        or_a_quarter_more(&ear.text, lang).iter().any(is_it).then_some(own)
    };
    // Ear 1's stands there. Another one's is only in question when it would be clear.
    let is_morning = || {
        let of_ear2 = place.ear2.as_ref().and_then(behind_a_morning);
        let of_others = small.iter().filter(|small| small.more.is_some()).map(|small| &small.own);
        let is_clear = |own: &Core| news.fact.as_ref().is_some_and(|clear| same(own, clear));
        behind_a_morning(&place.ear1).is_some() || of_ear2.iter().chain(of_others).any(is_clear)
    };
    !parts.is_empty() && !is_confirmed || is_morning()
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
    let (k, ear, own) = ears
        .into_iter()
        .find_map(|(k, ear)| Some((k, ear?, ear?.fact.as_ref()?)))?;
    let beside = open
        .fact
        .readings
        .get(k)
        .or_else(|| open.fact.readings.first())?;
    let kind = beside.kind.as_deref().unwrap_or(&open.fact.kind);
    if is_words(kind) {
        let value = match kind {
            "yesno" => answer_there(&ear.text, own, &heard.text, place.language.as_str()),
            _ => Some(json!(heard.text)),
        };
        return Some(Reading {
            kind: beside.kind.clone(),
            value,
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
    let is_heard = |value: f64| {
        let as_heard = Reading {
            value: Some(json!(value)),
            ..reading.clone()
        };
        is_same(&reading, &as_heard, &new_kind)
    };
    // The record and the shared rules write a date and a time in two ways, and neither has another one inside.
    let is_plain = matches!(new_kind.as_str(), "amount" | "number" | "percent" | "duration");
    if is_plain && heard.value.num().is_some_and(|value| !is_heard(value)) {
        // Beside the words of the line it would be another number. Nobody has heard that one.
        return None;
    }
    // The words of a reading may have a neighbour with them ("not deliver"): the new one takes the same. "dirhams" beside a "dirham" is none.
    let neighbours = || {
        let (before, behind) = beside.text.split_once(was.text.as_str())?;
        let is_apart = |edge: Option<char>| edge.is_none_or(|edge| !edge.is_alphanumeric());
        (is_apart(before.chars().next_back()) && is_apart(behind.chars().next())).then_some((before, behind))
    };
    if beside.unit == was.unit && let Some((before, behind)) = neighbours() {
        reading.text = format!("{before}{}{behind}", reading.text);
    }
    reading.kind = Some(new_kind).filter(|new| *new != open.fact.kind);
    Some(reading)
}

/// Which answer these words are in the ear's line, in the place of its own ones (`own`): yes, no or not yet, in no language. "Okay, but you deliver
/// it tomorrow?" is not yet a yes, and with an "OK" there it is not one either. `None`: nobody can read them as an answer.
fn answer_there(line: &str, own: &Core, words: &str, lang: &str) -> Option<Value> {
    let start = usize::try_from(own.start).ok()?;
    let end = usize::try_from(own.end).ok()?;
    let before: String = line.chars().take(start).collect();
    let behind: String = line.chars().skip(end).collect();
    let there = format!("{before}{words}{behind}");
    let until = start + words.chars().count();
    let is_there = |fact: &Fact| {
        let at = fact.in_heard.map(|at| in_chars(&there, at));
        fact.kind == "yesno" && at.is_some_and(|(from, to)| from < until && start < to)
    };
    let line = HeardLine {
        text: &there,
        lang,
        start_ms: 0,
        end_ms: 1,
        words: &[],
    };
    let facts = facts::finished(&line, &NameList::new(&[])).1;
    facts.into_iter().find(is_there)?.value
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

/// What a loop gets of the call: the sound around its line, and what ear 1 writes in the next line of the same person.
struct Around {
    cut: Arc<Cut>,
    next_line: watch::Receiver<Option<String>>,
}

impl Clips for Around {
    // It is the sound of the line's own side: there is no other in it.
    fn clip(
        &self,
        _: engines_again::Side,
        from_ms: i64,
        to_ms: i64,
    ) -> Pending<'_, Option<madad_engines::Clip>> {
        Box::pin(std::future::ready(self.cut.part(from_ms, to_ms)))
    }

    fn begins_ms(&self, _: engines_again::Side, from_ms: i64) -> i64 {
        from_ms.max(self.cut.from_ms)
    }

    fn next_line(&self, _: engines_again::Side) -> Pending<'_, String> {
        let mut next_line = self.next_line.clone();
        Box::pin(async move {
            let there = next_line.wait_for(Option::is_some).await;
            there.map_or_else(|_| String::new(), |text| text.clone().unwrap_or_default())
        })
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
    next_line: watch::Sender<Option<String>>,
}

/// A fact that had a loop: which one, which round, how many readings it had when that ended, and whether it knew of a small word there
/// ([`Open::has_a_small_word`]).
struct Looked {
    fact_id: String,
    round: u32,
    readings: usize,
    small_word: bool,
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
    /// Listening again is switched on in relay.toml.
    is_on: bool,
    limit: Limit,
    /// Loops at the same time.
    most: usize,
    running: Vec<Running>,
    loops: FuturesUnordered<Abortable<Loop>>,
    tell: mpsc::UnboundedSender<(u64, Checking)>,
    told: mpsc::UnboundedReceiver<(u64, Checking)>,
    number: u64,
    /// The facts of the last lines that had a loop.
    done: VecDeque<Looked>,
}

/// So many facts are remembered: more than a call can have open within the six seconds a doubt may last.
const REMEMBERED: usize = 64;

impl Again {
    pub(super) fn new(limit: Limit, config: &AgainConfig) -> Self {
        let (tell, told) = mpsc::unbounded_channel();
        Again {
            is_on: config.enabled,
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
    /// doubt. One that another engine opened later is. And when that engine heard a small word of which the loop knew nothing, the loop has asked about
    /// another thing: its yes would be no yes to this.
    pub(super) fn wants(&mut self, open: &Open) -> bool {
        if open.is_morning && !self.is_on {
            return false;
        }
        let is_known = |small_word: bool| small_word || !open.has_a_small_word();
        let of_it = |running: &Running| running.open.fact.id == open.fact.id;
        if let Some(at) = self.running.iter().position(of_it) {
            let own = &mut self.running[at].open;
            if own.round > open.round || (own.round == open.round && is_known(own.has_a_small_word())) {
                if open.is_seen() {
                    own.fact.state = State::Checking;
                }
                return false;
            }
            self.running.swap_remove(at).stop.abort();
        }
        let is_old = |old: &Looked| {
            old.fact_id == open.fact.id
                && (old.round > open.round
                    || (old.round == open.round && old.readings >= open.fact.readings.len() && is_known(old.small_word)))
        };
        !self.done.iter().any(is_old)
    }

    /// Whether one more fact can be listened to at the same time. The limit itself says so again when the loop begins.
    pub(super) fn has_room(&self) -> bool {
        self.running.len() < self.most
    }

    /// One more engine has written this line. Whoever listens to a number of it now has begun without that, so its end has to know of a small word there.
    pub(super) fn hears(&mut self, line_id: &str, of: &Of<'_>) {
        for running in self.running.iter_mut().filter(|running| running.open.line_id == line_id) {
            running.open.small = small_words(&running.open.fact, of);
        }
    }

    /// Nothing listens to this fact, so nobody has to ask again.
    pub(super) fn left(&mut self, open: &Open) {
        self.remember(open, open.fact.readings.len());
    }

    fn remember(&mut self, open: &Open, readings: usize) {
        self.done.retain(|old| old.fact_id != open.fact.id);
        self.done.push_back(Looked { fact_id: open.fact.id.clone(), round: open.round, readings, small_word: open.has_a_small_word() });
        if self.done.len() > REMEMBERED {
            self.done.pop_front();
        }
    }

    pub(super) fn start(
        &mut self,
        mut open: Open,
        place: Place,
        cut: Arc<Cut>,
        next_line: Option<String>,
        names: Arc<Names>,
        listeners: Listeners,
    ) {
        self.number += 1;
        let number = self.number;
        if open.is_morning {
            // Our user sees it from its beginning ([`Open::begins`]).
            open.fact.state = State::Checking;
        }
        let (limit, tell) = (self.limit.clone(), self.tell.clone());
        let listen_for = names.to_listen_for(&Speech::of(Some(&place.language), &place.ear1.text, None));
        let (next_line, known) = watch::channel(next_line);
        let around = Around { cut, next_line: known };
        let listening: Loop = Box::pin(async move {
            let again = engines_again::Again::new(listeners.engines, listeners.judges)
                .show_words(listeners.show_words);
            let call = InCall {
                clips: &around,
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
            next_line,
        });
    }

    /// The lines of the call have changed: each loop gets the one that comes after its own now ([`Lines::after`]).
    pub(super) fn go_on(&self, lines: &Lines, now: Instant) {
        for running in &self.running {
            running.next_line.send_replace(lines.after(&running.open.line_id, now));
        }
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
                self.remember(&running.open, readings);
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

    /// A number is found by its value, however this ear wrote it, and only when it stands there one time and in one piece.
    #[test]
    fn a_number_is_found_only_where_it_stands_one_time_and_in_one_piece() {
        let reading = |value: u32, unit: Option<&str>| Reading {
            kind: None,
            value: Some(json!(value)),
            unit: unit.map(str::to_owned),
            text: value.to_string(),
            ears: 2,
        };
        let names = NameList::new(&[]);
        let find_near = |wanted: &Reading, kind: &str, text: &str, near: Near| match number_in(Wanted { reading: wanted, kind, also: &[] }, text, "en", &names, near) {
            Ok(found) => (found.kind, found.start, found.text),
            Err(None) => ("nowhere".to_owned(), 0, String::new()),
            Err(Some(other)) => ("in pieces".to_owned(), other.value.unwrap().as_i64().unwrap_or(0), other.text),
        };
        let find = |wanted: &Reading, kind: &str, text: &str| find_near(wanted, kind, text, Near::Share(0.0));
        let is = |kind: &str, at: i64, words: &str| (kind.to_owned(), at, words.to_owned());
        let nowhere = || is("nowhere", 0, "");

        let (bare, coin) = (reading(4_000, None), reading(4_000, Some("riyal")));
        assert_eq!(find(&bare, "number", "The rent is 4000 riyals now."), is("amount", 12, "4000 riyals"));
        assert_eq!(find(&coin, "amount", "The rent is 4000 now."), is("number", 12, "4000"));
        assert_eq!(find(&coin, "amount", "The rent is 4000 dollars now."), nowhere());
        for line in ["We make 4000 pieces and the rent is 4000 riyals now.", "20 for 4000, okay 4000."] {
            assert_eq!(find(&coin, "amount", line), nowhere(), "{line}");
            assert_eq!(find(&bare, "number", line), nowhere(), "{line}");
        }

        let line = "The price is 5000 and 600 dirhams.";
        assert_eq!(find(&reading(5_600, Some("dirham")), "amount", line).0, "in pieces");
        assert_eq!(find(&reading(5_600, Some("dirham")), "amount", line).2, "5000 and 600 dirhams");
        for piece in [reading(5_000, None), reading(600, Some("dirham")), reading(5_900, None)] {
            assert_eq!(find(&piece, "amount", line), nowhere());
        }

        let line = "The old price was 5,600, now it is 5000 and 600 dirhams.";
        let old = find_near(&reading(5_600, None), "number", line, Near::Place((18, 23)));
        assert_eq!(old, nowhere(), "the old price does not get the words of the new one");
        let new = find_near(&reading(5_600, None), "number", line, Near::Place((35, 55)));
        assert_eq!(new.2, "5000 and 600 dirhams");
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

    /// The app writes the whole line where it does not know when a fact was said, and a place outside of the line is none.
    #[test]
    fn the_moment_of_a_fact_is_known_only_inside_of_its_line() {
        let known = Known::default();
        let of = Of { side: Side::Them, start_ms: 2_000, end_ms: 4_000, lang: Some("en"), heard: "It is 5000 now.", known: &known };
        let fact = |sound: Option<[u64; 2]>| Fact { sound, ..serde_json::from_value(json!({"id": "them-1/f1", "kind": "number", "value": 5000, "state": "held", "in_shown": [6, 9]})).unwrap() };
        for (sound, want) in [
            (Some([2_500, 3_000]), Some((2_500, 3_000))),
            (Some([2_000, 3_000]), Some((2_000, 3_000))),
            (Some([2_000, 4_000]), None),
            (Some([500, 1_000]), None),
            (Some([3_500, 4_001]), None),
            (Some([3_000, 3_000]), None),
            (None, None),
        ] {
            assert_eq!(said_ms(&fact(sound), &of), want, "{sound:?}");
        }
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
