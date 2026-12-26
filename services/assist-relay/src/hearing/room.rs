//! The switches of the engines, and the room their clips have at each company, as the server has them
//! (`GET /api/internal/madad/engines`, docs/MADAD_API.md).
//!
//! An engine hears a clip only while the server names it: it is switched on, and nothing we have to know about it is missing.
//! The relay asks every 15 seconds. An engine that is not named any more is sent nothing from then on, also for a line that is
//! being heard, and the next one in the row is asked.
//!
//! The transcripts of our customers run in the same accounts, and they come first. The server says which part of a company's
//! limits the clips of this relay may use, and how long they stay away after the company told the server itself "too many"
//! (429). All engines and judges of one company share that room. A question that finds none does not leave and costs nothing:
//! the next engine is asked, or the line stays with one ear. What one engine keeps to by itself, whatever the server says,
//! stands in `madad_engines::quota`.
//!
//! The company of the models has one more reason for no room: it takes no request of our account for now
//! ([`crate::provider::rest`]). One question hears that, and then none leaves until the pause is over, of no call.

use std::collections::{BTreeMap, HashMap, VecDeque};
use std::convert::Infallible;
use std::future::pending;
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex, MutexGuard, PoisonError};
use std::time::Duration;

use madad_engines::engine::{Held, Pending};
use madad_engines::judge::{Bill, NoVerdict};
use madad_engines::{
    Ask, Clip, ClipEngine, EngineError, Heard, Info, Judge, JudgeAsk, Told, Verdict,
};
use serde::Deserialize;
use serde::de::DeserializeOwned;
use serde_json::Value;
use tokio::time::{Instant, sleep, sleep_until, timeout};

use super::calls::Calls;
use crate::checks::used::{Asks, WhyNot};
use crate::internal::InternalApi;
use crate::provider::{ProviderError, Refusal, Rest};

/// How often the server is asked, and how long an answer may take: together the most an engine still gets clips after it was
/// switched off.
const ASK_EVERY: Duration = Duration::from_secs(15);
const ANSWER_WAIT: Duration = Duration::from_secs(4);
/// A server that has not answered for so long: a switch may be off by now, so nothing is open any more.
const ROWS_LAST: Duration = Duration::from_secs(60);
const LOOK_AT_SWITCH: Duration = Duration::from_secs(5);

const MINUTE: Duration = Duration::from_secs(60);
/// Also the longest wait of the server that counts.
const DAY: Duration = Duration::from_secs(24 * 60 * 60);
/// How long all engines of a company stay away after its 429 to one of them, when it names no wait, and at most.
const GIVE_WAY: Duration = Duration::from_secs(30);
const LONGEST_WAIT: Duration = Duration::from_secs(5 * 60);

/// The server's word for "too many".
pub(crate) const BUSY: &str = "rate_limited";

/// Calls that one question makes: a judge is asked twice.
const CLIP: u32 = 1;
const JUDGE: u32 = 2;

/// The server's answer. A row in it that cannot be read is none: its engine stays closed, and the others are as they are.
#[derive(Debug, Clone, Default, PartialEq, Eq, Deserialize)]
#[serde(from = "Answer")]
pub struct Rows {
    /// The open engines and judges, by id.
    pub(super) engines: BTreeMap<String, Open>,
    /// The room at their companies, by the server's names for them.
    pub(super) companies: BTreeMap<String, Share>,
    /// What a model may be asked in a call ([`crate::checks::used`]).
    pub(crate) asks: Asks,
}

#[derive(Deserialize)]
struct Answer {
    engines: BTreeMap<String, Value>,
    companies: BTreeMap<String, Value>,
    /// Missing: a server that does not know them yet, so all of them are off.
    #[serde(default)]
    asks: BTreeMap<String, Value>,
}

impl Rows {
    /// The room at a company. `None`: the server says nothing of it, so nothing goes there.
    pub(crate) fn share(&self, company: &str) -> Option<Share> {
        self.companies.get(company).copied()
    }
}

impl From<Answer> for Rows {
    fn from(answer: Answer) -> Self {
        fn readable<T: DeserializeOwned>(rows: BTreeMap<String, Value>) -> BTreeMap<String, T> {
            rows.into_iter()
                .filter_map(|(name, row)| Some((name, serde_json::from_value(row).ok()?)))
                .collect()
        }
        Rows {
            engines: readable(answer.engines),
            companies: readable(answer.companies),
            asks: readable(answer.asks),
        }
    }
}

/// An engine that may be used now, with its settings.
#[derive(Debug, Clone, PartialEq, Eq, Deserialize)]
pub(super) struct Open {
    pub(super) enabled: bool,
    pub(super) model: String,
    pub(super) region: Option<String>,
    pub(super) timeout_ms: u64,
    /// Our account there does not teach its models, and somebody has confirmed that.
    #[serde(default)]
    pub(super) opted_out: bool,
    pub(super) relays: u32,
}

/// What this relay may use of one company's limits: its part of less than half of each. `None`: the company names no limit.
#[derive(Debug, Clone, Copy, Default, PartialEq, Eq, Deserialize)]
pub struct Share {
    at_once: Option<u32>,
    a_minute: Option<u32>,
    a_day: Option<u32>,
    /// The server itself was told "too many": nothing goes there for so long.
    #[serde(default)]
    wait_seconds: u64,
}

impl Share {
    /// Checks and translations ask the same company, and each counts in a room of its own. A quarter is for the translations.
    pub(crate) fn for_translations(self) -> Self {
        self.each(|most| most / 4)
    }

    /// And the rest for the checks: together they never take more than there is.
    pub(crate) fn for_checks(self) -> Self {
        self.each(|most| most - most / 4)
    }

    fn each(self, part: impl Fn(u32) -> u32) -> Self {
        Share {
            at_once: self.at_once.map(&part),
            a_minute: self.a_minute.map(&part),
            a_day: self.a_day.map(&part),
            ..self
        }
    }
}

/// The room at every company. One for the relay, for all calls together.
#[derive(Debug, Default)]
pub struct Rooms {
    at: Mutex<HashMap<&'static str, Room>>,
    /// What is known of our account at the company of the models.
    rest: Rest,
}

#[derive(Debug, Default)]
struct Room {
    share: Share,
    /// Calls that wait for their answer.
    open: u32,
    /// When the calls of the last minute, or of the last day, began.
    began: VecDeque<Instant>,
    /// The transcripts of our customers have met the company's limit.
    server_waits: Option<Instant>,
    /// A clip has.
    shut_until: Option<Instant>,
}

impl Room {
    fn enter(&mut self, calls: u32, now: Instant) -> Result<(), EngineError> {
        let busy = |retry_after| Err(EngineError::RateLimited { retry_after });
        let shut = self.server_waits.max(self.shut_until);
        if let Some(until) = shut.filter(|until| *until > now) {
            return busy(Some(until - now));
        }
        let Share {
            at_once,
            a_minute,
            a_day,
            ..
        } = self.share;
        if at_once.is_some_and(|most| self.open.saturating_add(calls) > most) {
            return busy(None);
        }
        let since = |began: &Instant| now.saturating_duration_since(*began);
        let kept = if a_day.is_some() { DAY } else { MINUTE };
        while self.began.front().is_some_and(|began| since(began) >= kept) {
            self.began.pop_front();
        }
        for (time, most) in [(MINUTE, a_minute), (DAY, a_day)] {
            let Some(most) = most else { continue };
            let old = self.began.partition_point(|began| since(began) >= time);
            let inside = self.began.len() - old;
            if inside + calls as usize > most as usize {
                let first = self.began.get(old);
                return busy(first.map(|began| time.saturating_sub(since(began))));
            }
        }
        if a_minute.is_some() || a_day.is_some() {
            self.began.extend((0..calls).map(|_| now));
        }
        self.open = self.open.saturating_add(calls);
        Ok(())
    }
}

impl Rooms {
    /// The same with what everybody else in the relay knows of our account.
    pub fn sharing(rest: Rest) -> Self {
        Rooms { rest, ..Rooms::default() }
    }

    /// The company of the models takes no request of our account: so it was when somebody asked last.
    pub fn is_resting(&self) -> bool {
        self.rest.is_on()
    }

    fn all(&self) -> MutexGuard<'_, HashMap<&'static str, Room>> {
        // A panic while holding the lock leaves plain numbers behind; carry on with them.
        self.at.lock().unwrap_or_else(PoisonError::into_inner)
    }

    /// What the server says of a company now.
    pub fn told(&self, vendor: &'static str, share: Share) {
        let mut all = self.all();
        let room = all.entry(vendor).or_default();
        let wait = Duration::from_secs(share.wait_seconds).min(DAY);
        room.server_waits = (!wait.is_zero()).then(|| Instant::now() + wait);
        room.share = share;
    }

    fn enter(self: &Arc<Self>, vendor: &'static str, calls: u32) -> Result<Pass, EngineError> {
        let began = Instant::now();
        self.all().entry(vendor).or_default().enter(calls, began)?;
        Ok(Pass {
            rooms: Arc::clone(self),
            vendor,
            calls,
            began,
            asked: None,
        })
    }

    /// Room for one question to a model. Without a word of the server on the room at its company there is none: nobody knows
    /// what a question may take from our customers. And there is none while the company takes nothing of our account.
    pub(crate) fn one(self: &Arc<Self>, vendor: &'static str) -> Result<Pass, WhyNot> {
        if !self.all().contains_key(vendor) {
            return Err(WhyNot::Busy);
        }
        let mut pass = self.enter(vendor, 1).map_err(|_| WhyNot::Busy)?;
        match self.rest.begin() {
            Ok(asked) => {
                pass.asked = Some(asked);
                Ok(pass)
            }
            Err(why) => {
                pass.unused();
                Err(WhyNot::from(why))
            }
        }
    }

    /// Nothing goes to this company for so long.
    fn give_way(&self, vendor: &'static str, wait: Duration) {
        let until = Instant::now() + wait.min(LONGEST_WAIT);
        let mut all = self.all();
        let room = all.entry(vendor).or_default();
        room.shut_until = room.shut_until.max(Some(until));
    }
}

/// A question's place at a company. It is free again when this is dropped. A company that keeps a copy may go on with a clip
/// long after its time limit: the engine holds this until then, too.
#[derive(Debug)]
pub(crate) struct Pass {
    rooms: Arc<Rooms>,
    vendor: &'static str,
    calls: u32,
    began: Instant,
    /// Of a question to a model: when it asked whether our account gets answers.
    asked: Option<Instant>,
}

impl Pass {
    /// The question did not leave.
    pub(crate) fn unused(self) {
        // It may have been the one that tries again: then the next one does.
        self.heard(Some(ProviderError::Unavailable));
        self.over(false, None);
    }

    /// The company took it not, because of our account.
    pub(crate) fn refused(&self, why: Refusal) {
        self.heard(Some(ProviderError::Resting(why)));
    }

    /// It left. `failed`: the server's word for why there is no answer.
    pub(crate) fn answered(self, failed: Option<&'static str>) {
        self.heard(failed.map(|_| ProviderError::Unavailable));
        self.over(
            true,
            (failed == Some(BUSY)).then_some(EngineError::RateLimited { retry_after: None }),
        );
    }

    fn heard(&self, error: Option<ProviderError>) {
        if let Some(asked) = self.asked {
            self.rooms.rest.heard(asked, error);
        }
    }

    /// There is an answer. When the question never left, the company knows nothing of it; and one that is busy is left alone
    /// by all its engines.
    fn over(&self, sent: bool, error: Option<EngineError>) {
        if !sent {
            if let Some(room) = self.rooms.all().get_mut(self.vendor) {
                let first = room.began.partition_point(|began| *began < self.began);
                let next = room.began.partition_point(|began| *began <= self.began);
                let mine = first..next.min(first + self.calls as usize);
                room.began.drain(mine);
            }
        } else if let Some(EngineError::RateLimited { retry_after }) = error {
            let wait = retry_after.unwrap_or(GIVE_WAY);
            self.rooms.give_way(self.vendor, wait);
        }
    }
}

impl Drop for Pass {
    fn drop(&mut self) {
        if let Some(room) = self.rooms.all().get_mut(self.vendor) {
            room.open = room.open.saturating_sub(self.calls);
        }
    }
}

/// An engine or a judge with its switch, which asks for room at its company first.
#[derive(Debug)]
pub(super) struct InRoom<T: ?Sized> {
    asks: Arc<T>,
    on: AtomicBool,
    rooms: Arc<Rooms>,
}

impl<T: ?Sized> InRoom<T> {
    pub(super) fn new(asks: Arc<T>, rooms: &Arc<Rooms>) -> Self {
        InRoom {
            asks,
            on: AtomicBool::new(true),
            rooms: Arc::clone(rooms),
        }
    }

    fn enter(&self, info: &Info, calls: u32) -> Result<Pass, EngineError> {
        if self.on.load(Ordering::Relaxed) {
            self.rooms.enter(info.vendor, calls)
        } else {
            Err(EngineError::Off)
        }
    }
}

impl ClipEngine for InRoom<dyn ClipEngine> {
    fn info(&self) -> &'static Info {
        self.asks.info()
    }

    fn hear<'a>(
        &'a self,
        clip: &'a Clip,
        ask: &'a Ask<'a>,
    ) -> Pending<'a, Result<Heard, EngineError>> {
        Box::pin(async move { self.hear_and_tell(clip, ask).await.answer })
    }

    fn hear_and_tell<'a>(&'a self, clip: &'a Clip, ask: &'a Ask<'a>) -> Pending<'a, Told> {
        Box::pin(async move {
            let pass = match self.enter(self.info(), CLIP) {
                Ok(pass) => Arc::new(pass),
                Err(error) => {
                    return Told {
                        sent: false,
                        answer: Err(error),
                    };
                }
            };
            let held: Held = pass.clone();
            let told = self.asks.hear_and_tell(clip, &ask.held_by(&held)).await;
            pass.over(told.sent, told.answer.as_ref().err().copied());
            told
        })
    }

    /// What the company has already may still be answered; nothing more goes there.
    fn set_enabled(&self, enabled: bool) {
        self.on.store(enabled, Ordering::Relaxed);
        self.asks.set_enabled(enabled);
    }

    fn copies_gone(&self, limit: Duration) -> Pending<'_, bool> {
        self.asks.copies_gone(limit)
    }

    fn copies_left(&self) -> u64 {
        self.asks.copies_left()
    }

    fn give_way(&self, wait: Duration) {
        self.rooms.give_way(self.info().vendor, wait);
        self.asks.give_way(wait);
    }
}

impl Judge for InRoom<dyn Judge> {
    fn info(&self) -> &'static Info {
        self.asks.info()
    }

    fn decide<'a>(
        &'a self,
        clip: &'a Clip,
        ask: &'a JudgeAsk<'a>,
    ) -> Pending<'a, Result<Verdict, EngineError>> {
        Box::pin(async move {
            let verdict = self.decide_with_bill(clip, ask).await;
            verdict.map_err(|none| none.error)
        })
    }

    fn decide_with_bill<'a>(
        &'a self,
        clip: &'a Clip,
        ask: &'a JudgeAsk<'a>,
    ) -> Pending<'a, Result<Verdict, NoVerdict>> {
        Box::pin(async move {
            let pass = self.enter(self.info(), JUDGE).map_err(|error| NoVerdict {
                error,
                bill: Bill::Nothing,
            })?;
            let verdict = self.asks.decide_with_bill(clip, ask).await;
            let none = verdict.as_ref().err();
            let sent = none.is_none_or(|none| none.bill != Bill::Nothing);
            pass.over(sent, none.map(|none| none.error));
            verdict
        })
    }

    fn set_enabled(&self, enabled: bool) {
        self.on.store(enabled, Ordering::Relaxed);
        self.asks.set_enabled(enabled);
    }

    fn give_way(&self, wait: Duration) {
        self.rooms.give_way(self.info().vendor, wait);
        self.asks.give_way(wait);
    }
}

impl Calls {
    fn take_rows(&self, rows: Rows) {
        self.checks.take_rows(&rows);
        self.translator.take_rows(&rows);
        self.ears.take_rows(rows);
    }

    /// Asks the server which engines are open and what room they have, now and every 15 seconds, for as long as calls are
    /// switched on. From here on only the server opens one: before its first answer, and while calls are off, none is.
    pub fn fetch_engine_rows(self: &Arc<Self>, server: Arc<InternalApi>) {
        let calls = Arc::clone(self);
        calls.take_rows(Rows::default());
        tokio::spawn(async move {
            let mut known = Instant::now();
            let mut answers = true;
            loop {
                if !calls.enabled() {
                    calls.take_rows(Rows::default());
                    sleep(LOOK_AT_SWITCH).await;
                    continue;
                }
                let asked = Instant::now();
                let answer = tokio::select! {
                    answer = timeout(ANSWER_WAIT, server.engine_rows()) => answer,
                    never = calls.shuts_at(known + ROWS_LAST) => match never {},
                };
                let reason = match answer {
                    Ok(Ok(rows)) => {
                        // As old as the question: nobody knows when the server looked.
                        known = asked;
                        calls.take_rows(rows);
                        None
                    }
                    Ok(Err(error)) => Some(error.to_string()),
                    Err(_) => Some("no answer in time".to_owned()),
                };
                // Once, and not four times a minute.
                if let Some(reason) = reason.as_deref().filter(|_| answers) {
                    tracing::warn!(event = "engine_rows_not_fetched", reason);
                }
                answers = reason.is_none();
                tokio::select! {
                    () = sleep_until(asked + ASK_EVERY) => {}
                    never = calls.shuts_at(known + ROWS_LAST) => match never {},
                }
            }
        });
    }

    /// Opens nothing any more from `at` on, whatever the relay is waiting for then. For the side of a `select!`: it never ends.
    async fn shuts_at(&self, at: Instant) -> Infallible {
        sleep_until(at).await;
        self.take_rows(Rows::default());
        pending().await
    }
}

#[cfg(test)]
#[allow(clippy::unwrap_used, reason = "tests")]
mod tests {
    use serde_json::json;

    use super::*;

    const HERE: &str = "OpenAI";

    fn rooms(share: Value) -> Arc<Rooms> {
        let rooms = Arc::<Rooms>::default();
        rooms.told(HERE, serde_json::from_value(share).unwrap());
        rooms
    }

    fn busy(seconds: u64) -> Option<EngineError> {
        Some(EngineError::RateLimited {
            retry_after: Some(Duration::from_secs(seconds)),
        })
    }

    async fn seconds(seconds: u64) {
        tokio::time::advance(Duration::from_secs(seconds)).await;
    }

    #[test]
    fn checks_and_translations_together_take_the_whole_share_and_no_more() {
        for most in (0..=9).chain([1_990]) {
            let named = json!({"at_once": most, "a_minute": most * 10, "a_day": null, "wait_seconds": 7});
            let share: Share = serde_json::from_value(named).unwrap();
            let (checks, translations) = (share.for_checks(), share.for_translations());
            let sum = |of: fn(&Share) -> Option<u32>| Some(of(&checks)? + of(&translations)?);
            assert_eq!(sum(|share| share.at_once), share.at_once);
            assert_eq!(sum(|share| share.a_minute), share.a_minute);
            assert!(checks.at_once >= translations.at_once);
            // A company that names no limit has none for either, and both keep away for as long as it says.
            for part in [checks, translations] {
                assert_eq!((part.a_day, part.wait_seconds), (None, 7));
            }
        }
    }

    #[tokio::test(start_paused = true)]
    async fn all_engines_of_a_company_share_its_places_and_another_company_has_its_own() {
        let rooms = rooms(json!({"at_once": 3}));
        let clip = rooms.enter(HERE, CLIP).unwrap();
        let judge = rooms.enter(HERE, JUDGE).unwrap();
        let full = Some(EngineError::RateLimited { retry_after: None });
        assert_eq!(rooms.enter(HERE, CLIP).err(), full);
        assert!(rooms.enter("Groq", CLIP).is_ok());
        drop(clip);
        assert_eq!(rooms.enter(HERE, JUDGE).err(), full, "it needs two");
        drop(judge);
        assert!(rooms.enter(HERE, JUDGE).is_ok());
    }

    #[tokio::test(start_paused = true)]
    async fn so_many_a_minute_and_a_day_and_a_share_of_none_lets_nothing_through() {
        let rooms = rooms(json!({"a_minute": 2, "a_day": 3}));
        assert!(rooms.enter(HERE, CLIP).is_ok());
        seconds(20).await;
        assert!(rooms.enter(HERE, CLIP).is_ok());
        assert_eq!(rooms.enter(HERE, CLIP).err(), busy(40));
        seconds(40).await;
        assert!(rooms.enter(HERE, CLIP).is_ok());
        seconds(3_600).await;
        assert_eq!(rooms.enter(HERE, CLIP).err(), busy(24 * 3_600 - 3_660));
        for none in ["at_once", "a_minute", "a_day"] {
            rooms.told(HERE, serde_json::from_value(json!({none: 0})).unwrap());
            assert!(rooms.enter(HERE, CLIP).is_err(), "{none}");
        }
    }

    #[tokio::test(start_paused = true)]
    async fn a_question_that_never_left_is_not_counted() {
        let rooms = rooms(json!({"a_minute": 2}));
        let first = rooms.enter(HERE, CLIP).unwrap();
        let never = rooms.enter(HERE, CLIP).unwrap();
        never.over(false, busy(9));
        first.over(true, None);
        assert!(rooms.enter(HERE, CLIP).is_ok(), "one of two is used");
        assert!(rooms.enter(HERE, CLIP).is_err());
    }

    #[tokio::test(start_paused = true)]
    async fn the_longer_wait_counts_that_of_the_server_or_our_own() {
        let rooms = rooms(json!({"wait_seconds": 90}));
        assert_eq!(rooms.enter(HERE, CLIP).err(), busy(90));
        // The next answer of the server: its wait is nearly over.
        rooms.told(
            HERE,
            serde_json::from_value(json!({"wait_seconds": 10})).unwrap(),
        );
        seconds(10).await;
        rooms.enter(HERE, CLIP).unwrap().over(true, busy(20));
        rooms.told(HERE, Share::default());
        assert_eq!(rooms.enter(HERE, CLIP).err(), busy(20), "our own goes on");
        seconds(20).await;
        rooms.enter(HERE, CLIP).unwrap().over(true, busy(9_999));
        assert_eq!(rooms.enter(HERE, CLIP).err(), busy(300));
    }

    #[test]
    fn a_row_that_cannot_be_read_closes_its_engine_and_no_other() {
        let whole = json!({"enabled": true, "model": "a", "timeout_ms": 4_000, "relays": 1});
        let mut answer = json!({"engines": {"good": whole}, "models": {"m": {"timeout_ms": 1}}, "companies": {"openai": {"at_once": null, "wait_seconds": 0}, "groq": "none"}});
        for part in ["enabled", "model", "timeout_ms", "relays"] {
            let mut row = whole.clone();
            row.as_object_mut().unwrap().remove(part);
            answer["engines"][format!("no {part}")] = row;
        }
        let rows: Rows = serde_json::from_value(answer).unwrap();
        assert_eq!(rows.engines.keys().collect::<Vec<_>>(), ["good"]);
        assert_eq!(rows.companies.keys().collect::<Vec<_>>(), ["openai"]);
        for not_an_answer in [json!({}), json!({"engines": {}}), json!([])] {
            assert!(serde_json::from_value::<Rows>(not_an_answer).is_err());
        }
    }
}
