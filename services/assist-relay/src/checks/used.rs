//! What the questions to a model may use in one call, asked before each of them leaves, and what each of them used.
//!
//! **Before.** Three things have to say yes, in this order:
//! 1. **The switch.** The server names every kind of question that may be asked, with its models, its time and its limits
//!    (`asks` in `GET /api/internal/madad/engines`, docs/MADAD_API.md). A kind that is not named is off, in a running call too.
//! 2. **The room** at the company ([`crate::hearing::room`]): the live answers and the work of the server run in the same
//!    account, and they come first.
//! 3. **The money**: that of the kind in this call, and that of the call ([`crate::hearing::money`]), of which each kind leaves a
//!    part for what matters more ([`Kind::leaves`]). In our own trial the first look has money of its own ([`Row::keeps_cents`]).
//!    The highest price the question can have is set aside; what it did not cost comes back with the answer.
//!
//! When one of them says no, nothing leaves, it is no fault of the company, and the line is checked without a model: the rules
//! of `madad-checks` cost nothing and never ask here. Our user hears once that nobody can write a suggestion any more
//! ([`Door::tells_no_money`]).
//!
//! **After.** Every question that left writes one [`CostLine`], however it ended, and the call pays exactly what stands in it.
//! The same amount goes to the server with the numbers of the call ([`crate::hearing::numbers`]), as the job of its [`Kind`]:
//! so it is in the month of our user.
//!
//! How a question is asked:
//! ```text
//! let leave = asker.open(Question { kind, model, .. })?;   // or the word why not
//! let mut sent = leave.sent();                             // right before the first byte goes
//! sent.first();                                            // the first words are here
//! sent.so_far(usage);                                      // what it has used until now, when the company says so
//! sent.answered(usage);                                    // or sent.failed(why, usage)
//! ```
//! A [`Leave`] that is dropped was never asked. A [`Sent`] that is dropped has no bill: it is paid with what is known so far, and at
//! its highest price when nothing is known.

use std::collections::BTreeMap;
use std::fmt;
use std::sync::{Arc, Mutex, MutexGuard, PoisonError};
use std::time::Duration;

use serde::{Deserialize, Serialize};
use tokio::time::Instant;

use crate::budget::cost_micros;
use crate::config::{RelayConfig, Shared};
use crate::hearing::money::{Held, Money};
use crate::hearing::numbers::{Job, Row as CountsIn};
use crate::hearing::room::{Pass, Rooms};
use crate::provider::{ProviderError, Usage};

/// The company of every model that reads the words of a call, by the server's name for it.
pub const COMPANY: &str = "anthropic";
/// A US cent in millionths of a dollar.
const CENT: u64 = 10_000;
/// The word for a question that was stopped: the line changed, the file was closed, the call is over.
const OTHER: &str = "other";
/// What our user reads when no kind that writes a suggestion can be asked any more. The rules go on.
pub const NO_MORE_ANSWERS: &str = "Suggested answers are used up for this call. Captions and checks continue.";

/// What is asked. The server switches each kind for itself.
#[derive(Debug, Clone, Copy, PartialEq, Eq, PartialOrd, Ord)]
pub enum Kind {
    /// What a line is about ([`super::look`]).
    FirstLook,
    /// The tiny question of a quiet call.
    KeepWarm,
    /// What our user could say to a card.
    Sentence,
    /// A few words after every line.
    ShortReply,
    /// The answer to a question of the other side.
    Answer,
    /// "What did I miss?"
    Missed,
}

/// The kinds that write something our user can say, or answer what they are asked.
pub const WRITERS: [Kind; 3] = [Kind::Sentence, Kind::ShortReply, Kind::Answer];

impl Kind {
    /// Its name in the server's switches and on the line about its money.
    pub fn name(self) -> &'static str {
        match self {
            Kind::FirstLook => "first_look",
            Kind::KeepWarm => "keep_warm",
            Kind::Sentence => "sentence",
            Kind::ShortReply => "short_reply",
            Kind::Answer => "answer",
            Kind::Missed => "missed",
        }
    }

    /// Where it counts in the numbers of the call.
    pub fn job(self) -> Job {
        match self {
            Kind::FirstLook | Kind::KeepWarm => Job::Checks,
            Kind::Sentence | Kind::ShortReply | Kind::Answer => Job::Answers,
            Kind::Missed => Job::Missed,
        }
    }

    /// The part of the call's money, in percent, that it leaves for what matters more. So when the money gets short, answers end
    /// first, then the sentences, then the checks; the second ear, the judges and the translation may use all of it. The
    /// recording and the live captions never ask.
    fn leaves(self) -> u64 {
        match self {
            Kind::Answer | Kind::ShortReply | Kind::Missed => 40,
            Kind::Sentence => 25,
            Kind::FirstLook | Kind::KeepWarm => 10,
        }
    }
}

/// Why there is no answer.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum WhyNot {
    Late,
    /// Too many requests.
    Busy,
    /// The company's service is down, or cannot be reached.
    Down,
    /// The model declined, or the company did not take the request.
    Refused,
    Unreadable,
    /// There is no key, or it is not good any more.
    NoKey,
    /// Not asked: too many faults in a row a moment ago.
    Paused,
    /// Not asked: the server has switched these questions off.
    Off,
    /// Not asked: what this call may spend on them is used up.
    NoMoney,
}

impl WhyNot {
    /// The word of the server's numbers for it.
    fn word(self) -> &'static str {
        match self {
            WhyNot::Late => "timeout",
            WhyNot::Busy => "rate_limited",
            WhyNot::Down => "network",
            WhyNot::Refused => "refused",
            WhyNot::Unreadable => "bad_answer",
            WhyNot::NoKey => "auth",
            // These never left.
            WhyNot::Paused | WhyNot::Off | WhyNot::NoMoney => OTHER,
        }
    }
}

impl From<ProviderError> for WhyNot {
    fn from(error: ProviderError) -> Self {
        match error {
            ProviderError::NotConfigured(_) => WhyNot::NoKey,
            ProviderError::RateLimited => WhyNot::Busy,
            ProviderError::Unavailable => WhyNot::Down,
            ProviderError::Timeout => WhyNot::Late,
            // Also a 402: there is no money left behind the key (Resting, where the answer was read).
            ProviderError::Declined | ProviderError::Invalid | ProviderError::ImageRejected | ProviderError::Protocol | ProviderError::Resting(_) => WhyNot::Refused,
        }
    }
}

// ---- the switches

/// The server's row for one kind of question.
#[derive(Debug, Clone, PartialEq, Eq, Deserialize)]
pub struct Row {
    /// Which models may be asked, the first one first.
    pub models: Vec<String>,
    /// The longest wait for the whole answer. 0: such a question is off, for nobody could answer it.
    pub timeout_ms: u64,
    /// For one call. A question that was sent counts, also without an answer.
    pub most_asks: u32,
    pub most_cents: u64,
    /// Only for the first look, and only on a server for our own trial: its `most_cents` are money of its own beside that of the
    /// call, and so many cents of the call are for everything else. Missing means one purse for all ([`Kind::leaves`]).
    #[serde(default)]
    pub keeps_cents: Option<u64>,
    /// Asks a model that has one for its fast way: sooner, for twice the price. Missing means no.
    #[serde(default)]
    pub fast: bool,
    /// Only for the first look: the lines before the new one stand in front of what is new and behind a mark of their own, so the
    /// company keeps them too and reads them for a twentieth of the price. Missing means no: every question pays for them anew.
    #[serde(default)]
    pub keeps_lines: bool,
    /// Another question than ours, for the model that translates every line. Missing means ours.
    #[serde(default)]
    pub question: Option<serde_json::Value>,
}

impl Row {
    /// What this kind has to leave for everything else, in millionths of a US dollar, when it has money of its own.
    fn keeps(&self, kind: Kind) -> Option<u64> {
        self.keeps_cents.filter(|_| kind == Kind::FirstLook).map(|cents| cents.saturating_mul(CENT))
    }
}

/// By the name of the kind. One that is not there is off.
pub type Asks = BTreeMap<String, Row>;

// ---- what a call has used

/// What one call has used of each kind. A clone is the same count: it goes on when the call ends and comes back.
#[derive(Debug, Clone, Default)]
pub struct Kinds(Arc<Mutex<All>>);

#[derive(Debug, Default)]
struct All {
    of: BTreeMap<Kind, Used>,
    /// Our user knows that there are no more suggestions.
    is_told: bool,
}

#[derive(Debug, Clone, Copy, Default)]
struct Used {
    asks: u32,
    /// Spent or set aside, in millionths of a US dollar.
    micros: u64,
    /// Of that: set aside for questions that have no answer yet.
    aside: u64,
    /// The last question found no money for this price, although everything that is set aside would come back.
    short_of: Option<u64>,
    /// A look with money of its own ([`Row::keeps_cents`]) found none when nearly all of it was spent: it is over for this call. The next
    /// ticket may bring back a few cents that the server had booked just before the last one, and they do not begin it again. Kept
    /// is its limit in cents, for only another one does.
    over_with: Option<u64>,
}

impl Used {
    fn fits(&self, row: &Row, price: u64) -> bool {
        self.asks < row.most_asks && self.micros.saturating_add(price) <= row.most_cents.saturating_mul(CENT)
    }

    /// Nearly all of the money of its own is spent: nine tenths.
    fn has_spent_its_own(&self, row: &Row) -> bool {
        self.micros.saturating_sub(self.aside).saturating_mul(10) >= row.most_cents.saturating_mul(CENT).saturating_mul(9)
    }

    fn is_over(&self, row: &Row) -> bool {
        self.over_with == Some(row.most_cents)
    }

    /// The same when every answer had come and cost nothing.
    fn could_fit(&self, row: &Row, price: u64) -> bool {
        let paid = self.micros.saturating_sub(self.aside);
        self.asks < row.most_asks && paid.saturating_add(price) <= row.most_cents.saturating_mul(CENT)
    }
}

impl Kinds {
    fn all(&self) -> MutexGuard<'_, All> {
        // A panic while holding the lock leaves plain numbers behind; carry on with them.
        self.0.lock().unwrap_or_else(PoisonError::into_inner)
    }

    /// How many questions of this kind were sent, and what they cost or may still cost.
    pub fn used(&self, kind: Kind) -> (u32, u64) {
        self.all().of.get(&kind).map_or((0, 0), |used| (used.asks, used.micros))
    }

    fn change(&self, kind: Kind, change: impl FnOnce(&mut Used)) {
        change(self.all().of.entry(kind).or_default());
    }
}

// ---- before a question leaves

/// The way out for the questions of one call.
#[derive(Debug, Clone)]
pub struct Door {
    asks: Arc<Shared<Asks>>,
    rooms: Arc<Rooms>,
    /// Only for the prices.
    config: Arc<Shared<RelayConfig>>,
    money: Money,
    kinds: Kinds,
}

impl Door {
    pub fn new(asks: Arc<Shared<Asks>>, rooms: Arc<Rooms>, prices: &Books, money: Money, kinds: Kinds) -> Self {
        Door { asks, rooms, config: prices.config.clone(), money, kinds }
    }

    /// The row that lets this model be asked. `None`: the kind is off, or nobody knows what the model costs.
    fn row(&self, kind: Kind, model: &str) -> Option<Row> {
        let row = self.asks.get().get(kind.name()).filter(|row| row.timeout_ms > 0).cloned()?;
        // Money for so many tokens: every price that somebody knows is above 0 then.
        let much = Usage { input_tokens: 1_000_000, output_tokens: 1_000_000, ..Usage::default() };
        (row.models.iter().any(|name| name == model) && price_of(&self.config, model, &much) > 0).then_some(row)
    }

    /// Whether the server wants the fast way for this kind.
    pub fn is_fast(&self, kind: Kind) -> bool {
        self.asks.get().get(kind.name()).is_some_and(|row| row.fast)
    }

    /// Whether the server wants the lines of the call where the company keeps them.
    pub fn keeps_lines(&self, kind: Kind) -> bool {
        self.asks.get().get(kind.name()).is_some_and(|row| row.keeps_lines)
    }

    /// Whether a question for this price could still leave, when everything that is set aside comes back.
    fn could_pay(&self, kind: Kind, row: &Row, price: u64) -> bool {
        let used = self.kinds.all().of.get(&kind).copied().unwrap_or_default();
        self.fits_at_last(kind, row, price, &used)
    }

    fn fits_at_last(&self, kind: Kind, row: &Row, price: u64, used: &Used) -> bool {
        used.could_fit(row, price)
            && !(row.keeps(kind).is_some() && used.is_over(row))
            && match row.keeps(kind) {
                Some(keeps) => self.money.could_pay_of_its_own(price, used.micros.saturating_sub(used.aside), keeps),
                None => self.money.could_pay_and_keep(price, kind.leaves()),
            }
    }

    /// How long this model may take for this kind of question. `None`: it is not asked at all.
    pub fn time(&self, kind: Kind, model: &str) -> Option<Duration> {
        self.row(kind, model).map(|row| Duration::from_millis(row.timeout_ms))
    }

    /// Why no question of this kind leaves any more, for as long as nothing changes: it is off, or its questions or its money
    /// are used up. A company that is busy, or money that comes back with the next answer, is no such reason.
    pub fn closed(&self, kind: Kind, model: &str) -> Option<WhyNot> {
        let Some(row) = self.row(kind, model) else { return Some(WhyNot::Off) };
        // No question found that its price is too high yet: then the cheapest one there can be.
        let price = self.kinds.all().of.get(&kind).and_then(|used| used.short_of).unwrap_or(1);
        // A newer ticket may have brought more, or the server a higher limit.
        (!self.could_pay(kind, &row, price)).then_some(WhyNot::NoMoney)
    }

    /// The same for all models of a kind.
    fn closed_to_all(&self, kind: Kind) -> Option<WhyNot> {
        let models = self.asks.get().get(kind.name()).map(|row| row.models.clone()).unwrap_or_default();
        let mut why = WhyNot::Off;
        for model in models {
            if self.closed(kind, &model)? == WhyNot::NoMoney {
                why = WhyNot::NoMoney;
            }
        }
        Some(why)
    }

    /// `true` once in a call: suggestions were asked for, and now no kind that writes one can be asked any more, so our user
    /// hears [`NO_MORE_ANSWERS`]. The other kinds do not count: nobody waits for them, and who asks "What did I miss?" is told
    /// there. A call whose clips find no money either has heard more than that already.
    pub fn tells_no_money(&self) -> bool {
        let closed = WRITERS.map(|kind| self.closed_to_all(kind));
        if closed.contains(&None) || !closed.contains(&Some(WhyNot::NoMoney)) || self.money.is_used_up() {
            return false;
        }
        let mut all = self.kinds.all();
        let writers = || WRITERS.iter().filter_map(|kind| all.of.get(kind));
        let was_asked = writers().any(|used| used.asks > 0 || used.short_of.is_some());
        // One that is on its way may still bring an answer.
        let tells = was_asked && writers().all(|used| used.aside == 0) && !all.is_told;
        all.is_told |= tells;
        tells
    }

    /// Asks for one question that costs `price` at most, in millionths of a US dollar. It counts in this row of the call.
    fn open(&self, kind: Kind, model: &'static str, language: &'static str, price: u64) -> Result<Paid, WhyNot> {
        let row = self.row(kind, model).ok_or(WhyNot::Off)?;
        let pass = self.rooms.one(COMPANY).map_err(|_| WhyNot::Busy)?;
        let mut all = self.kinds.all();
        let used = all.of.entry(kind).or_default();
        let counts_in = CountsIn { language, engine: model, job: kind.job() };
        let keeps = row.keeps(kind);
        if kind == Kind::FirstLook {
            self.money.keeps(keeps);
        }
        // Its own money is over once and not by turns: a cheaper question does not begin it again, as long as the one that found no
        // money would find none now.
        if keeps.is_some() && used.short_of.is_some_and(|price| !self.fits_at_last(kind, &row, price, used)) {
            pass.unused();
            return Err(WhyNot::NoMoney);
        }
        let hold = || match keeps {
            Some(keeps) => self.money.hold_of_its_own(counts_in, price, used.micros, keeps),
            None => self.money.hold_and_keep(counts_in, price, kind.leaves()),
        };
        let Some(held) = used.fits(&row, price).then(hold).flatten() else {
            used.short_of = (!self.fits_at_last(kind, &row, price, used)).then_some(price);
            used.over_with = (keeps.is_some() && used.short_of.is_some() && used.has_spent_its_own(&row)).then_some(row.most_cents);
            pass.unused();
            return Err(WhyNot::NoMoney);
        };
        used.asks += 1;
        used.micros += price;
        used.aside += price;
        used.short_of = None;
        Ok(Paid { kinds: self.kinds.clone(), kind, price, held, pass })
    }
}

/// The money and the place of one question.
#[derive(Debug)]
struct Paid {
    kinds: Kinds,
    kind: Kind,
    price: u64,
    held: Held,
    pass: Pass,
}

impl Paid {
    fn unused(self) {
        self.held.unused();
        self.kinds.change(self.kind, |used| {
            used.asks = used.asks.saturating_sub(1);
            used.micros = used.micros.saturating_sub(self.price);
            used.aside = used.aside.saturating_sub(self.price);
        });
        self.pass.unused();
    }

    /// `failed`: the word for why there is no answer.
    fn settle(self, cost: u64, failed: Option<&'static str>) {
        match failed {
            None => self.held.answered(cost),
            Some(word) => self.held.failed(word, cost),
        }
        self.kinds.change(self.kind, |used| {
            used.micros = used.micros.saturating_sub(self.price).saturating_add(cost);
            used.aside = used.aside.saturating_sub(self.price);
        });
        // After "too many" all calls leave the company alone for a while.
        self.pass.answered(failed == Some(WhyNot::Busy.word()));
    }
}

// ---- the line about it

/// One request and its money, in the form that `echoledger:call-costs` reads. Numbers and fixed words only.
#[derive(Debug, Clone, PartialEq, Eq, Serialize)]
pub struct CostLine {
    pub call: String,
    /// [`Kind::name`].
    pub kind: &'static str,
    pub model: &'static str,
    /// When it was sent, on the clock of the call.
    pub at_ms: u64,
    pub input: u32,
    pub cached: u32,
    pub written: u32,
    pub output: u32,
    /// Searches of the web that the company made for it.
    pub searches: u32,
    pub first_ms: Option<u64>,
    pub total_ms: u64,
    pub micro_usd: u64,
    /// `measured`: the company's own counts. `estimated`: nobody saw how it ended, so what is known of it, or the most that it can
    /// have cost.
    pub how: &'static str,
}

/// Where the lines about the money go.
pub trait Costs: Send + Sync + fmt::Debug {
    fn wrote(&self, line: &CostLine);
}

/// Writes them into the log of the relay.
#[derive(Debug, Default)]
pub struct LogCosts;

impl Costs for LogCosts {
    fn wrote(&self, line: &CostLine) {
        tracing::info!(
            target: "assist_relay::telemetry",
            event = "checks_cost",
            call = %line.call,
            kind = line.kind,
            model = line.model,
            at_ms = line.at_ms,
            input = line.input,
            cached = line.cached,
            written = line.written,
            output = line.output,
            searches = line.searches,
            first_ms = line.first_ms,
            total_ms = line.total_ms,
            micro_usd = line.micro_usd,
            how = line.how,
        );
    }
}

/// The prices, and where the lines go. All calls of a relay share them.
#[derive(Debug)]
pub struct Books {
    /// Only for the prices.
    config: Arc<Shared<RelayConfig>>,
    costs: Arc<dyn Costs>,
}

impl Books {
    pub fn new(config: Arc<Shared<RelayConfig>>, costs: Arc<dyn Costs>) -> Arc<Self> {
        Arc::new(Books { config, costs })
    }

    pub fn price(&self, model: &str, usage: &Usage) -> u64 {
        price_of(&self.config, model, usage)
    }
}

/// In millionths of a US dollar. 0: nobody knows the price of this model, so it is never asked.
fn price_of(config: &Shared<RelayConfig>, model: &str, usage: &Usage) -> u64 {
    match config.get().model(model) {
        Some(spec) => cost_micros(spec, usage),
        // The server's list of models may leave it out.
        None => RelayConfig::built_in().model(model).map_or(0, |spec| cost_micros(spec, usage)),
    }
}

/// What the company takes for searches of the web, beside the tokens: 10 US dollars for 1,000 (its page, read on 2026-12-25).
fn price_of_searches(searches: u32) -> u64 {
    u64::from(searches).saturating_mul(10_000)
}

// ---- one question

/// Who asks: a call with its clock, its door and the books of the relay.
#[derive(Debug, Clone)]
pub struct Asker {
    door: Door,
    books: Arc<Books>,
    call: Arc<str>,
    /// The moment when the clock of the call stood at 0.
    clock: Instant,
}

/// A question that wants to leave.
#[derive(Debug, Clone, Copy)]
pub struct Question {
    pub kind: Kind,
    pub model: &'static str,
    /// Of the line it is about, or of the words that come back ([`crate::hearing::numbers::row_of`]).
    pub language: &'static str,
    /// The most it can use. So much is set aside, and so much is paid when nobody knows anything of it: the company may have read
    /// everything, with nothing of it in its cache any more, and it may have written the whole answer.
    pub most: Usage,
    /// Nobody waits for an answer after this.
    pub until: Instant,
}

impl Asker {
    pub fn new(door: Door, books: Arc<Books>, call: &str, clock: Instant) -> Self {
        Asker { door, books, call: call.into(), clock }
    }

    pub fn door(&self) -> &Door {
        &self.door
    }

    /// Whether such a question could be asked in this call: its kind is on, and there is money for it.
    pub fn could_ask(&self, kind: Kind, model: &str, most: &Usage) -> bool {
        let price = self.books.price(model, most);
        self.door.closed(kind, model).is_none() && self.door.row(kind, model).is_some_and(|row| self.door.could_pay(kind, &row, price))
    }

    /// Whether this question may leave now. An error is no fault of the company, and has cost nothing.
    pub fn open(&self, question: Question) -> Result<Leave, WhyNot> {
        self.open_with(question, 0)
    }

    /// The same for a question whose answer may come from the web, after so many searches at most. Their price is set aside too.
    pub fn open_with(&self, question: Question, searches: u32) -> Result<Leave, WhyNot> {
        let Question { kind, model, language, most, .. } = question;
        let tokens = Some(self.books.price(model, &most)).filter(|price| *price > 0).ok_or(WhyNot::Off)?;
        let paid = self.door.open(kind, model, language, tokens.saturating_add(price_of_searches(searches)))?;
        Ok(Leave { asker: self.clone(), question, searches, paid: Some(paid) })
    }
}

/// The question may leave. Dropped, it was never asked, and everything that was set aside for it is back.
#[derive(Debug)]
#[must_use = "it is only asked after `sent`"]
pub struct Leave {
    asker: Asker,
    question: Question,
    /// The most.
    searches: u32,
    paid: Option<Paid>,
}

impl Leave {
    pub fn kind(&self) -> Kind {
        self.question.kind
    }

    /// Nobody waits for an answer after this.
    pub fn until(&self) -> Instant {
        self.question.until
    }

    /// It leaves now.
    pub fn sent(mut self) -> Sent {
        let paid = self.paid.take().map(|paid| Paid { held: paid.held.sent(), ..paid });
        Sent { asker: self.asker.clone(), question: self.question, searches: self.searches, paid, at: Instant::now(), first: None, so_far: None, end: None }
    }
}

impl Drop for Leave {
    fn drop(&mut self) {
        if let Some(paid) = self.paid.take() {
            paid.unused();
        }
    }
}

/// A question that was sent. Its line is written when it is dropped, so none is missing: not that of an answer that came too
/// late, of a question that was stopped, or of one that was on its way when the call ended.
#[derive(Debug)]
#[must_use = "without an end it is paid with what is known so far"]
pub struct Sent {
    asker: Asker,
    question: Question,
    /// The most, until the company says how many there were.
    searches: u32,
    paid: Option<Paid>,
    at: Instant,
    first: Option<Duration>,
    /// For a question whose end nobody sees.
    so_far: Option<Usage>,
    end: Option<End>,
}

#[derive(Debug, Clone, Copy)]
struct End {
    used: Option<Usage>,
    /// The word for why there is no answer.
    failed: Option<&'static str>,
}

impl Sent {
    /// Something of the answer is here. Only the first time counts.
    pub fn first(&mut self) {
        self.first.get_or_insert(self.at.elapsed());
    }

    /// So many searches the company made and takes money for. A search that failed is not one of them.
    pub fn searched(&mut self, searches: u32) {
        self.searches = searches;
    }

    /// What it has used until now, and never less than that: this is paid when nobody sees its end. The last word counts.
    pub fn so_far(&mut self, used: Usage) {
        self.so_far = Some(used);
    }

    /// There is an answer, and these are the company's own counts. `None`: it says none.
    pub fn answered(mut self, used: Option<Usage>) {
        self.end = Some(End { used, failed: None });
    }

    /// There is none, or one that nobody can use. What it used, when the company said so: a request that it did not take used
    /// nothing. `None`: nobody knows how far it came.
    pub fn failed(mut self, why: WhyNot, used: Option<Usage>) {
        self.end = Some(End { used, failed: Some(why.word()) });
    }
}

impl Drop for Sent {
    fn drop(&mut self) {
        let ms = |time: Duration| u64::try_from(time.as_millis()).unwrap_or(u64::MAX);
        let is_late = Instant::now() >= self.question.until;
        let stopped = End { used: None, failed: Some(if is_late { WhyNot::Late.word() } else { OTHER }) };
        let End { used, failed } = self.end.take().unwrap_or(stopped);
        let usage = used.or(self.so_far).unwrap_or(self.question.most);
        let micro_usd = self.asker.books.price(self.question.model, &usage).saturating_add(price_of_searches(self.searches));
        // The call pays what the line says.
        if let Some(paid) = self.paid.take() {
            paid.settle(micro_usd, failed);
        }
        self.asker.books.costs.wrote(&CostLine {
            call: self.asker.call.to_string(),
            kind: self.question.kind.name(),
            model: self.question.model,
            at_ms: ms(self.at.saturating_duration_since(self.asker.clock)),
            input: usage.input_tokens,
            cached: usage.cached_input_tokens,
            written: usage.cache_write_tokens,
            output: usage.output_tokens,
            searches: self.searches,
            first_ms: self.first.map(ms),
            total_ms: ms(self.at.elapsed()),
            micro_usd,
            how: if used.is_some() { "measured" } else { "estimated" },
        });
    }
}

#[cfg(test)]
mod tests {
    use serde_json::json;

    use super::*;
    use crate::hearing::room::Share;

    const MODEL: &str = "claude-haiku-5-5";

    struct World {
        asks: Arc<Shared<Asks>>,
        rooms: Arc<Rooms>,
        money: Money,
        door: Door,
    }

    fn world(cents: u64, most_asks: u32, most_cents: u64) -> World {
        let row = json!({"first_look": {"models": [MODEL], "timeout_ms": 1_200, "most_asks": most_asks, "most_cents": most_cents}});
        let asks = Arc::new(Shared::new(serde_json::from_value(row).expect("a row")));
        let (rooms, money) = (Arc::<Rooms>::default(), Money::of(cents));
        rooms.told(COMPANY, Share::default());
        let door = Door::new(asks.clone(), rooms.clone(), &prices(), money.clone(), Kinds::default());
        World { asks, rooms, money, door }
    }

    fn prices() -> Arc<Books> {
        Books::new(Arc::new(Shared::new(RelayConfig::built_in())), Arc::new(LogCosts))
    }

    fn open(door: &Door, price: u64) -> Result<Paid, WhyNot> {
        door.open(Kind::FirstLook, MODEL, "en", price)
    }

    fn used(door: &Door) -> (u32, u64) {
        door.kinds.used(Kind::FirstLook)
    }

    #[test]
    fn what_a_question_did_not_cost_comes_back_and_what_never_left_costs_nothing() {
        let World { money, door, .. } = world(1, 9, 1);
        let first = open(&door, 6_000).expect("money");
        assert_eq!(open(&door, 6_000).err(), Some(WhyNot::NoMoney), "both together would be more than there is");
        assert_eq!(door.closed(Kind::FirstLook, MODEL), None, "most of the first one comes back");
        first.settle(500, None);
        assert_eq!((money.used(), used(&door)), (500, (1, 500)));
        open(&door, 6_000).expect("money").unused();
        assert_eq!((money.used(), used(&door)), (500, (1, 500)));
    }

    #[test]
    fn the_limits_of_a_kind_hold_although_the_call_has_more_money() {
        let World { money, door, .. } = world(50, 2, 50);
        for _ in 0..2 {
            open(&door, 10).expect("one of two").settle(1, None);
        }
        assert_eq!(open(&door, 10).err(), Some(WhyNot::NoMoney), "a question that was sent counts");
        assert_eq!((money.used(), door.closed(Kind::FirstLook, MODEL)), (2, Some(WhyNot::NoMoney)));
        let World { money, door, .. } = world(50, 9, 1);
        open(&door, 9_999).expect("a cent").settle(9_999, None);
        assert_eq!((open(&door, 2).err(), money.used()), (Some(WhyNot::NoMoney), 9_999));
    }

    /// Every kind is on, each with more than the call has. The door, and the call's money.
    fn all_on(cents: u64) -> (Door, Money) {
        let row = |kind: Kind| (kind.name().to_owned(), Row { models: vec![MODEL.to_owned()], timeout_ms: 1_200, most_asks: 5_000, most_cents: 1_000, keeps_cents: None, fast: false, keeps_lines: false, question: None });
        let asks = Asks::from(ALL_KINDS.map(row));
        let (rooms, money) = (Arc::<Rooms>::default(), Money::of(cents));
        rooms.told(COMPANY, Share::default());
        (Door::new(Arc::new(Shared::new(asks)), rooms, &prices(), money.clone(), Kinds::default()), money)
    }

    const ALL_KINDS: [Kind; 6] = [Kind::Answer, Kind::ShortReply, Kind::Missed, Kind::Sentence, Kind::FirstLook, Kind::KeepWarm];

    #[test]
    fn when_the_money_gets_short_answers_end_first_then_sentences_then_checks_and_the_ears_last() {
        let (door, money) = all_on(150);
        let mut last_paid: Vec<(Kind, u64)> = Vec::new();
        // One question of every kind after the other, a cent each, until none of them may leave any more.
        loop {
            let mut left = 0;
            for kind in ALL_KINDS {
                match door.open(kind, MODEL, "en", CENT) {
                    Ok(paid) => {
                        paid.settle(CENT, None);
                        last_paid.retain(|(one, _)| *one != kind);
                        last_paid.push((kind, money.used() / CENT));
                        left += 1;
                    }
                    Err(why) => assert_eq!((why, door.closed(kind, MODEL)), (WhyNot::NoMoney, Some(WhyNot::NoMoney))),
                }
            }
            if left == 0 {
                break;
            }
        }
        let until = |kind: Kind| last_paid.iter().find(|(one, _)| *one == kind).map(|(_, cents)| *cents);
        // 60, 75 and 90 of 100 parts of 150 cents, less than one round of questions before it.
        for (kinds, end) in [(&ALL_KINDS[..3], 90), (&ALL_KINDS[3..4], 112), (&ALL_KINDS[4..], 135)] {
            for kind in kinds {
                assert!(until(*kind).is_some_and(|cents| cents <= end && cents + 6 > end), "{kind:?}: {:?} of {end}", until(*kind));
            }
        }
        assert_eq!(money.used(), 135 * CENT);
        // What is left is for the second ear, the judges and the translation: they may use all of it, and nothing more.
        assert!(!money.is_used_up());
        let row = CountsIn { language: "en", engine: MODEL, job: Job::Checks };
        for _ in 135..150 {
            money.hold(row, CENT).expect("the last tenth").answered(CENT);
        }
        assert!(money.hold(row, 1).is_none());
        assert_eq!(money.used(), 150 * CENT);
    }

    #[test]
    fn two_questions_at_once_never_take_what_is_kept_for_others() {
        let (door, money) = all_on(100);
        let first = door.open(Kind::Answer, MODEL, "en", 40 * CENT).expect("60 of 100 may go into answers");
        assert_eq!(door.open(Kind::Answer, MODEL, "en", 30 * CENT).err(), Some(WhyNot::NoMoney));
        assert_eq!(door.closed(Kind::Answer, MODEL), None, "most of the first one comes back");
        assert!(!door.tells_no_money(), "so nobody is told that it is over");
        door.open(Kind::FirstLook, MODEL, "en", 30 * CENT).expect("a check may").settle(CENT, None);
        first.settle(CENT, None);
        door.open(Kind::Answer, MODEL, "en", 30 * CENT).expect("now it fits").settle(CENT, None);
        assert_eq!(money.used(), 3 * CENT);
    }

    #[test]
    fn our_user_hears_once_that_suggestions_are_over_while_the_checks_go_on() {
        let (door, _) = all_on(100);
        door.open(Kind::Sentence, MODEL, "en", 74 * CENT).expect("money").settle(74 * CENT, None);
        assert!(!door.tells_no_money(), "a sentence for a cent still fits");
        door.open(Kind::Sentence, MODEL, "en", CENT).expect("the last one").settle(CENT, None);
        assert!(door.tells_no_money());
        assert!(!door.tells_no_money(), "once in a call");
        door.open(Kind::FirstLook, MODEL, "en", CENT).expect("the checks go on").settle(CENT, None);
    }

    /// The questions of one call do not all cost the same. When one of them finds no money any more, the look is over: a cheaper one
    /// behind it would tell the app "on" again, and the next one "off".
    #[test]
    fn a_look_with_money_of_its_own_ends_once_and_a_cheaper_question_does_not_begin_it_again() {
        let row = |cents: u64| json!({"first_look": {"models": [MODEL], "timeout_ms": 1_200, "most_asks": 99, "most_cents": cents, "keeps_cents": 10}});
        let World { asks, money, door, .. } = world(1_000, 99, 6);
        asks.set(serde_json::from_value(row(6)).expect("a row"));
        let first = open(&door, 4 * CENT).expect("4 of 6 cents");
        // Most of the first one can come back, so this is no end.
        assert_eq!((open(&door, 3 * CENT).err(), door.closed(Kind::FirstLook, MODEL)), (Some(WhyNot::NoMoney), None));
        open(&door, CENT).expect("a cheaper one may").settle(CENT, None);
        first.settle(4 * CENT, None);
        assert_eq!((open(&door, 2 * CENT).err(), door.closed(Kind::FirstLook, MODEL)), (Some(WhyNot::NoMoney), Some(WhyNot::NoMoney)));
        assert_eq!(open(&door, CENT / 2).err(), Some(WhyNot::NoMoney), "the app has heard that it is over");
        assert_eq!((door.closed(Kind::FirstLook, MODEL), money.used()), (Some(WhyNot::NoMoney), 5 * CENT));
        // The server gives it more: it goes on.
        asks.set(serde_json::from_value(row(8)).expect("a row"));
        assert_eq!(door.closed(Kind::FirstLook, MODEL), None);
        open(&door, 2 * CENT).expect("5 of 8 are gone").settle(CENT, None);
    }

    /// Every ten minutes a new ticket comes. What the server has booked just before it counts as not booked, so for one ticket the look
    /// has a few cents less, and with the next one it has them again.
    #[test]
    fn a_look_that_has_spent_its_own_money_does_not_begin_again_with_a_new_ticket() {
        let row = |cents: u64| serde_json::from_value(json!({"first_look": {"models": [MODEL], "timeout_ms": 1_200, "most_asks": 999, "most_cents": cents, "keeps_cents": 1_000}})).expect("a row");
        let spends = |door: &Door, cents: u64| (0..cents / 5).for_each(|_| open(door, 5 * CENT).expect("it has money").settle(5 * CENT, None));
        let state = |door: &Door| door.closed(Kind::FirstLook, MODEL);
        let World { asks, money, door, .. } = world(1_600, 999, 600);
        asks.set(row(600));
        spends(&door, 595);
        money.ticket(Some(1_590), 600);
        assert_eq!((open(&door, 2 * CENT).err(), state(&door)), (Some(WhyNot::NoMoney), Some(WhyNot::NoMoney)), "595 of 590 are gone");
        for (cents, at) in [(1_600, 1_200), (1_591, 1_800), (1_600, 2_400)] {
            money.ticket(Some(cents), at);
            assert_eq!((state(&door), open(&door, CENT).err()), (Some(WhyNot::NoMoney), Some(WhyNot::NoMoney)), "it is over, once: {cents}");
        }
        assert_eq!(money.used(), 595 * CENT);
        assert!(money.could_pay(1_000 * CENT), "everything else has all of its own");
        // Another limit from the server is news.
        asks.set(row(700));
        money.ticket(Some(1_700), 3_000);
        assert_eq!(state(&door), None);
        open(&door, 2 * CENT).expect("105 more").settle(CENT, None);

        // A ticket with very little, while most of its money is not spent, is no end: with the next one it goes on.
        let World { asks, money, door, .. } = world(1_600, 999, 600);
        asks.set(row(600));
        spends(&door, 100);
        money.ticket(Some(1_050), 600);
        assert_eq!((open(&door, 2 * CENT).err(), state(&door)), (Some(WhyNot::NoMoney), Some(WhyNot::NoMoney)));
        money.ticket(Some(1_600), 1_200);
        assert_eq!(state(&door), None);
        open(&door, 2 * CENT).expect("500 are left").settle(CENT, None);
    }

    #[test]
    fn a_kind_or_a_model_that_is_not_named_is_off_from_the_next_question_on() {
        let World { asks, money, door, .. } = world(50, 9, 9);
        assert_eq!(door.open(Kind::KeepWarm, MODEL, "en", 1).err(), Some(WhyNot::Off));
        assert_eq!(door.open(Kind::FirstLook, "another-model", "en", 1).err(), Some(WhyNot::Off));
        assert_eq!(door.closed(Kind::Sentence, MODEL), Some(WhyNot::Off));
        let on_its_way = open(&door, 1).expect("it is on");
        asks.set(Asks::new());
        assert_eq!((open(&door, 1).err(), door.time(Kind::FirstLook, MODEL)), (Some(WhyNot::Off), None));
        on_its_way.settle(1, None);
        assert_eq!(money.used(), 1, "what was off has cost nothing");
        assert!(!door.tells_no_money(), "it is not the money");
    }

    #[test]
    fn nothing_leaves_before_the_server_has_named_the_room_at_the_company() {
        let rooms = Arc::new(Rooms::default());
        let row = Row { models: vec![MODEL.to_owned()], timeout_ms: 1_200, most_asks: 9, most_cents: 9, keeps_cents: None, fast: false, keeps_lines: false, question: None };
        let asks = Arc::new(Shared::new(Asks::from([(Kind::FirstLook.name().to_owned(), row)])));
        let door = Door::new(asks, Arc::clone(&rooms), &prices(), Money::of(50), Kinds::default());
        let asked = || door.open(Kind::FirstLook, MODEL, "en", 1_000).map(Paid::unused);
        assert_eq!(asked(), Err(WhyNot::Busy));
        assert_eq!(door.kinds.used(Kind::FirstLook), (0, 0), "it did not leave, so it costs nothing");
        rooms.told(COMPANY, Share::default());
        assert_eq!(asked(), Ok(()));
    }

    #[tokio::test(start_paused = true)]
    async fn a_busy_company_is_left_alone_by_every_call_and_that_costs_nothing() {
        let World { asks, rooms, door, .. } = world(50, 9, 9);
        let other = Door::new(asks, rooms.clone(), &prices(), Money::of(50), Kinds::default());
        open(&door, 5).expect("room").settle(0, Some("rate_limited"));
        assert_eq!(open(&other, 5).err(), Some(WhyNot::Busy));
        assert_eq!((other.money.used(), used(&other), other.closed(Kind::FirstLook, MODEL)), (0, (0, 0), None));
        tokio::time::advance(Duration::from_secs(31)).await;
        // Two a minute, and the one that found no money took no place.
        rooms.told(COMPANY, serde_json::from_value(json!({"a_minute": 2})).expect("a share"));
        assert_eq!(open(&other, 999_999_999).err(), Some(WhyNot::NoMoney));
        open(&other, 5).expect("the first").settle(5, None);
        open(&other, 5).expect("the second").settle(5, None);
        assert_eq!(open(&other, 5).err(), Some(WhyNot::Busy));
    }

    #[test]
    fn a_row_with_something_missing_is_no_row() {
        let whole = json!({"models": [MODEL], "timeout_ms": 1_200, "most_asks": 9, "most_cents": 9});
        assert!(serde_json::from_value::<Row>(whole.clone()).is_ok());
        for field in ["models", "timeout_ms", "most_asks", "most_cents"] {
            let mut row = whole.clone();
            row.as_object_mut().expect("a row").remove(field);
            assert!(serde_json::from_value::<Row>(row).is_err(), "without {field}");
        }
    }
}
