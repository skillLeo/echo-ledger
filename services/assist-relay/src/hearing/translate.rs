//! A model translates one line of a call when the app asks for it: the live engine gave no translation of the line, or a
//! wrong one, or other words stand there now. In goes the app's job with the lines before it, out comes a text or none.
//!
//! **What the model gets** is what [`Request`] has room for: the line, the four lines before it, the names that are said in
//! them, and for a second try the words that must stay. Not whose call it is, which file is open, or what stands in it.
//!
//! **The time.** 3.0 seconds from [`Translations::ask`], all together: the wait for one of the four places of the call, the
//! connection, the answer. Then the request is dropped. The app asks a second time itself, and says so: that one goes to
//! `again` of relay.toml, `[translate]`. It may be the model of the first try: every answer says which one wrote it, and the app
//! counts two answers of one model as one opinion.
//!
//! **The money.** Before a line leaves, the server's switch (`translation` in `asks`, docs/MADAD_API.md), the room at the
//! company and the money of the call have to say yes. The highest price is set aside, and what it did not cost comes back.
//! Every line that left writes one [`CostLine`], however it ended, and the call pays exactly what stands in it.
//!
//! **What is no translation:** an answer that is late, refused, cut off or empty. A line that is only "yes" or "okay" has
//! its translation at once and asks nobody.
//!
//! **Whether it is right** is not decided here, and never by the model: the app compares the numbers, the names, every
//! "not" and every yes by code before it shows the text (services/madad-record).
//!
//! No word of the call, no name and no key is in a log line, an error or a `Debug` text.

use std::collections::VecDeque;
use std::fmt;
use std::future::poll_fn;
use std::sync::{Arc, Mutex, MutexGuard, PoisonError};
use std::task::{Context, Poll};
use std::time::Duration;

use axum::body::Bytes;
use futures_util::future::BoxFuture;
use madad_core::key_facts::guess_lang;
use madad_core::names::NameIn;
use madad_record::output::Translate;
use madad_translate::{Request, ready, tidy};
use reqwest::header::{CONTENT_TYPE, HeaderValue};
use serde::Deserialize;
use serde_json::json;
use tokio::sync::Semaphore;
use tokio::time::{Instant, timeout_at};

use super::lines::MAX_LINES_BYTES;
use super::money::{Held, Money};
use super::numbers::{Job, Row as CountsIn, row_of};
use super::room::{Pass, Rooms, Rows};
use crate::checks::look::{FAULTS_IN_A_ROW, PAUSE};
use crate::checks::used::{Books, COMPANY, CostLine, Costs, LogCosts, Row, WhyNot};
use crate::config::{RelayConfig, Secret, Shared};
use crate::domain::ProviderKind;
use crate::provider::anthropic::{API_VERSION, BASE_URL};
use crate::provider::http::{self, Retry};
use crate::provider::{ProviderError, Usage};
use crate::text::{estimate_tokens, upper_tokens};

/// Its name in the server's switches, on the line about its money and in the results for the app.
pub const TRANSLATION: &str = "translation";
/// The longest wait for one line. The reader has the live translation until then, and after it nobody waits.
pub const IN_TIME: Duration = Duration::from_millis(3_000);
/// Lines of one call that are with the model at the same moment, and lines that wait or are there.
pub const AT_ONCE: usize = 4;
pub const MOST_OPEN: usize = 20;
/// Translations that are kept for an app that lost its connection and asks again.
const MOST_KEPT: usize = 20;
/// The models whose names and prices the server knows, and whether one of them can answer without thinking first.
const MODELS: [(&str, bool); 2] = [("claude-haiku-5-5", true), ("claude-sonnet-5-6", false)];
const EFFORTS: [&str; 3] = ["low", "medium", "high"];
/// The room for an answer beside twice the line, and for what a model thinks before it.
const SPARE_TOKENS: u32 = 200;
const THINKING_TOKENS: u32 = 1_000;
/// A US cent in millionths of a dollar.
const CENT: u64 = 10_000;
const NO_RETRY: Retry = Retry {
    retries: 0,
    base: Duration::ZERO,
    max_wait: Duration::ZERO,
};

// ---- the settings

/// `[translate]` in relay.toml.
#[derive(Debug, Clone, PartialEq, Eq, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct TranslateConfig {
    /// Who translates a line.
    pub first: Choice,
    /// Who translates it when the app says that the first translation was not right.
    pub again: Choice,
    /// The longest wait for the whole answer, at most [`IN_TIME`].
    pub in_time_ms: u64,
}

/// A model and how it is asked.
#[derive(Debug, Clone, PartialEq, Eq, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Choice {
    pub model: String,
    pub effort: String,
    /// `false`: it answers at once. Not every model can.
    #[serde(default = "thinks")]
    pub thinking: bool,
}

fn thinks() -> bool {
    true
}

impl Default for TranslateConfig {
    fn default() -> Self {
        let choice = |(model, can_be_quick): (&str, bool)| Choice {
            model: model.to_owned(),
            effort: "low".to_owned(),
            thinking: !can_be_quick,
        };
        // The quick one was the weakest on hard lines (300 lines, 27 December 2026).
        TranslateConfig {
            first: choice(MODELS[1]),
            again: choice(MODELS[1]),
            in_time_ms: 3_000,
        }
    }
}

impl TranslateConfig {
    pub fn check(&self) -> Result<(), String> {
        for (name, choice) in [("first", &self.first), ("again", &self.again)] {
            let Some((model, can_be_quick)) = choice.known() else {
                return Err(format!(
                    "translate.{name} names a model that the server does not know for translations"
                ));
            };
            if !EFFORTS.contains(&choice.effort.as_str()) {
                return Err(format!(
                    "translate.{name}.effort must be low, medium or high"
                ));
            }
            if !choice.thinking && !can_be_quick {
                return Err(format!(
                    "translate.{name}: {model} cannot answer without thinking"
                ));
            }
        }
        if !(1..=IN_TIME.as_millis()).contains(&u128::from(self.in_time_ms)) {
            return Err(format!(
                "translate.in_time_ms must be between 1 and {}",
                IN_TIME.as_millis()
            ));
        }
        Ok(())
    }
}

impl Choice {
    fn known(&self) -> Option<(&'static str, bool)> {
        MODELS.into_iter().find(|(model, _)| *model == self.model)
    }

    fn body(&self, request: &Request, most_tokens: u32) -> String {
        let mut body = json!({
            "model": self.model,
            "output_config": {"effort": self.effort},
            "system": [{"type": "text", "text": request.instruction()}],
            "messages": [{"role": "user", "content": [{"type": "text", "text": request.text()}]}],
            "max_tokens": most_tokens,
        });
        if !self.thinking {
            body["thinking"] = json!({"type": "disabled"});
        }
        body.to_string()
    }
}

// ---- what comes back

#[derive(Deserialize)]
struct Reply {
    #[serde(default)]
    content: Vec<Block>,
    stop_reason: Option<String>,
    usage: Option<Tokens>,
}

#[derive(Deserialize)]
struct Block {
    #[serde(rename = "type")]
    kind: String,
    #[serde(default)]
    text: String,
}

/// A question asks for no cache, so nothing of it is written to one or read from one.
#[derive(Deserialize)]
struct Tokens {
    input_tokens: u32,
    output_tokens: u32,
}

impl Reply {
    fn used(&self) -> Option<Usage> {
        self.usage.as_ref().map(|tokens| Usage {
            input_tokens: tokens.input_tokens,
            output_tokens: tokens.output_tokens,
            ..Usage::default()
        })
    }

    fn text(&self) -> Result<String, WhyNot> {
        match self.stop_reason.as_deref() {
            Some("end_turn") => {}
            Some("refusal") => return Err(WhyNot::Refused),
            // Cut off: half a translation says something else than the line. Or a reason that we do not know.
            _ => return Err(WhyNot::Unreadable),
        }
        let blocks = self.content.iter().filter(|block| block.kind == "text");
        let text = tidy(&blocks.map(|block| block.text.as_str()).collect::<String>());
        Some(text)
            .filter(|text| !text.is_empty())
            .ok_or(WhyNot::Unreadable)
    }
}

/// How a line that was to be asked for ended.
enum End {
    Text(String),
    /// The model answered, and it is no translation. That is about this line and not about the company.
    NoText(WhyNot),
    Fault(WhyNot),
    /// It never left.
    NotAsked(WhyNot),
}

/// The word of the server's numbers for it.
fn word(why: WhyNot) -> &'static str {
    match why {
        WhyNot::Late => "timeout",
        WhyNot::Busy => "rate_limited",
        WhyNot::Down => "network",
        WhyNot::Refused => "refused",
        WhyNot::Unreadable => "bad_answer",
        WhyNot::NoKey => "auth",
        WhyNot::Paused | WhyNot::Off | WhyNot::NoMoney => "other",
    }
}

// ---- what all calls share

/// The way to the models. The key is Madad's own, never the one of the live answers, and so are the connections.
#[derive(Debug)]
pub struct Translator {
    url: String,
    config: Arc<Shared<RelayConfig>>,
    key: Shared<Option<Secret>>,
    /// The server's switch with its limits. `None`: off.
    row: Shared<Option<Row>>,
    rooms: Arc<Rooms>,
    books: Arc<Books>,
    costs: Arc<dyn Costs>,
    http: reqwest::Client,
}

impl Translator {
    /// Without a key and a switch, which come later, nobody translates.
    pub fn new(config: Arc<Shared<RelayConfig>>) -> Self {
        Self::at(BASE_URL, config, Arc::new(LogCosts))
    }

    /// The same with the models at another address.
    pub fn at(base: &str, config: Arc<Shared<RelayConfig>>, costs: Arc<dyn Costs>) -> Self {
        Translator {
            url: format!("{}/v1/messages", base.trim_end_matches('/')),
            key: Shared::new(None),
            row: Shared::new(None),
            rooms: Arc::default(),
            books: Books::new(config.clone(), costs.clone()),
            config,
            costs,
            http: http::client(),
        }
    }

    /// The key as the server has it now. `None`: it gives none.
    pub fn take_key(&self, key: Option<Secret>) {
        self.key.set(key);
    }

    /// The switch and the room as the server has them now. Without a word on the room at the company nothing is asked: the
    /// transcripts of our customers run in the same account.
    pub fn take_rows(&self, rows: &Rows) {
        let share = rows.share(COMPANY);
        if let Some(share) = share {
            self.rooms.told(COMPANY, share.for_translations());
        }
        self.row
            .set(share.and_then(|_| rows.asks.get(TRANSLATION).cloned()));
    }

    fn row(&self, model: &str) -> Option<Row> {
        let row = self.row.get();
        (*row)
            .clone()
            .filter(|row| row.models.iter().any(|name| name == model))
    }

    fn key(&self) -> Option<HeaderValue> {
        let key = self.key.get();
        let value = HeaderValue::from_bytes((*key).as_ref()?.expose()).ok();
        let mut value = value.filter(|value| !value.is_empty())?;
        value.set_sensitive(true);
        Some(value)
    }

    async fn ask(self: Arc<Self>, asker: Asker, question: Question) -> End {
        let Some(key) = self.key() else {
            return End::NotAsked(WhyNot::NoKey);
        };
        let body = question.body.clone();
        let mut sent = match self.clone().open(asker, question) {
            Ok(sent) => sent,
            Err(why) => return End::NotAsked(why),
        };
        let build = || {
            let post = self.http.post(&self.url).header("x-api-key", key.clone());
            let post = post.header("anthropic-version", API_VERSION);
            post.header(CONTENT_TYPE, "application/json")
                .body(body.clone())
        };
        let response = match http::send(ProviderKind::Anthropic, NO_RETRY, build).await {
            Ok(response) => response,
            Err(error) => {
                // It said no, so it did nothing. When it is down or the line broke, nobody knows how far it came.
                let did_nothing =
                    !matches!(error, ProviderError::Unavailable | ProviderError::Timeout);
                let why = WhyNot::from(error);
                sent.ended(did_nothing.then(Usage::default), Some(why));
                return End::Fault(why);
            }
        };
        sent.first = Some(sent.at.elapsed());
        let Ok(answer) = response.bytes().await else {
            sent.ended(None, Some(WhyNot::Down));
            return End::Fault(WhyNot::Down);
        };
        let Ok(reply) = serde_json::from_slice::<Reply>(&answer) else {
            sent.ended(None, Some(WhyNot::Unreadable));
            return End::Fault(WhyNot::Unreadable);
        };
        let text = reply.text();
        sent.ended(reply.used(), text.as_ref().err().copied());
        text.map_or_else(End::NoText, End::Text)
    }

    /// Whether this line may leave now. If not, it has cost nothing.
    fn open(self: Arc<Self>, asker: Asker, question: Question) -> Result<Sent, WhyNot> {
        if Instant::now() >= question.until {
            return Err(WhyNot::Late);
        }
        // Somebody may have switched it off while the line waited for its place.
        let row = self.row(question.model).ok_or(WhyNot::Off)?;
        let price = self.books.price(question.model, &question.most);
        if price == 0 {
            return Err(WhyNot::Off);
        }
        let pass = self.rooms.one(COMPANY).map_err(|_| WhyNot::Busy)?;
        let counts_in = CountsIn {
            language: question.language,
            engine: question.model,
            job: Job::Translation,
        };
        let Some(held) = asker
            .used
            .hold(&row, price, || asker.money.hold(counts_in, price))
        else {
            pass.unused();
            return Err(WhyNot::NoMoney);
        };
        Ok(Sent {
            translator: self,
            asker,
            question,
            price,
            paid: Some((held.sent(), pass)),
            at: Instant::now(),
            first: None,
            end: None,
        })
    }
}

// ---- one line on its way

/// What the translations of one call have used: how many lines left, and what they cost or may still cost. A clone is the
/// same count: it goes on when the call ends and comes back.
#[derive(Debug, Clone, Default)]
pub struct Used(Arc<Mutex<(u32, u64)>>);

impl Used {
    fn all(&self) -> MutexGuard<'_, (u32, u64)> {
        // A panic while holding the lock leaves plain numbers behind; carry on with them.
        self.0.lock().unwrap_or_else(PoisonError::into_inner)
    }

    /// In millionths of a US dollar.
    pub fn so_far(&self) -> (u32, u64) {
        *self.all()
    }

    fn hold(&self, row: &Row, price: u64, money: impl FnOnce() -> Option<Held>) -> Option<Held> {
        let mut all = self.all();
        let (lines, micros) = *all;
        let after = micros.saturating_add(price);
        if lines >= row.most_asks || after > row.most_cents.saturating_mul(CENT) {
            return None;
        }
        let held = money()?;
        *all = (lines + 1, after);
        Some(held)
    }

    fn settle(&self, price: u64, cost: u64) {
        let mut all = self.all();
        all.1 = all.1.saturating_sub(price).saturating_add(cost);
    }
}

/// Which call asks, and what pays for it.
#[derive(Debug, Clone)]
struct Asker {
    call: Arc<str>,
    /// The moment when the clock of the call stood at 0.
    clock: Instant,
    money: Money,
    used: Used,
}

struct Question {
    model: &'static str,
    /// The row of the line's language in the server's numbers.
    language: &'static str,
    body: Bytes,
    /// The most it can use: so much is set aside.
    most: Usage,
    /// What it pays when nobody sees how it ends.
    guess: Usage,
    until: Instant,
}

/// A line that left. Its bill is written when it is dropped, so none is missing: not that of an answer that came too late,
/// of a line that changed meanwhile, or of one that was on its way when the call ended.
struct Sent {
    translator: Arc<Translator>,
    asker: Asker,
    question: Question,
    price: u64,
    paid: Option<(Held, Pass)>,
    at: Instant,
    first: Option<Duration>,
    /// What it used, when the company said so, and the word for why there is no translation.
    end: Option<(Option<Usage>, Option<&'static str>)>,
}

impl Sent {
    fn ended(mut self, used: Option<Usage>, why: Option<WhyNot>) {
        self.end = Some((used, why.map(word)));
    }
}

impl Drop for Sent {
    fn drop(&mut self) {
        let ms = |time: Duration| u64::try_from(time.as_millis()).unwrap_or(u64::MAX);
        let Question {
            model,
            guess,
            until,
            ..
        } = self.question;
        let stopped = if Instant::now() >= until {
            word(WhyNot::Late)
        } else {
            "other"
        };
        let (used, failed) = self.end.take().unwrap_or((None, Some(stopped)));
        let usage = used.unwrap_or(guess);
        let cost = self.translator.books.price(model, &usage);
        if let Some((held, pass)) = self.paid.take() {
            match failed {
                None => held.answered(cost),
                Some(word) => held.failed(word, cost),
            }
            self.asker.used.settle(self.price, cost);
            // After "too many" all calls leave the company alone for a while.
            pass.answered(failed == Some(word(WhyNot::Busy)));
        }
        self.translator.costs.wrote(&CostLine {
            call: self.asker.call.to_string(),
            kind: TRANSLATION,
            model,
            at_ms: ms(self.at.saturating_duration_since(self.asker.clock)),
            input: usage.input_tokens,
            cached: usage.cached_input_tokens,
            written: usage.cache_write_tokens,
            output: usage.output_tokens,
            searches: 0,
            first_ms: self.first.map(ms),
            total_ms: ms(self.at.elapsed()),
            micro_usd: cost,
            how: if used.is_some() {
                "measured"
            } else {
                "estimated"
            },
        });
    }
}

// ---- the lines of one call

/// How a job ended.
pub struct Done {
    pub job: Translate,
    pub answer: Result<String, WhyNot>,
    /// Which model wrote it. `None`: none did, a line that is only a "yes" has its translation here.
    pub by: Option<&'static str>,
}

/// Which line, and why not. Never a word of it.
impl fmt::Debug for Done {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("Done")
            .field("line_id", &self.job.line_id)
            .field("why_not", &self.answer.as_ref().err())
            .finish_non_exhaustive()
    }
}

struct Open {
    job: Translate,
    by: &'static str,
    bytes: usize,
    asking: BoxFuture<'static, End>,
}

/// The job, its translation, and who wrote it.
type Kept = (Translate, String, Option<&'static str>);

/// The translations of one call. They live in its task, which waits for [`Translations::next`] beside its messages.
pub struct Translations {
    translator: Arc<Translator>,
    asker: Asker,
    places: Arc<Semaphore>,
    /// In the order in which they were asked.
    open: Vec<Open>,
    ended: VecDeque<Done>,
    /// The newest ones that came: an app that lost its connection asks again for what it did not get.
    kept: VecDeque<Kept>,
    faults: u32,
    closed_until: Option<Instant>,
}

/// Numbers only.
impl fmt::Debug for Translations {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("Translations")
            .field("open", &self.open.len())
            .field("used", &self.asker.used.so_far())
            .field("faults", &self.faults)
            .finish_non_exhaustive()
    }
}

/// The same question, word for word.
fn is_same(a: &Translate, b: &Translate) -> bool {
    fn parts(job: &Translate) -> (&str, &str, Option<&str>, &str, &[String], bool) {
        (
            &job.line_id,
            &job.text,
            job.from.as_deref(),
            &job.to,
            &job.keep,
            job.again,
        )
    }
    parts(a) == parts(b)
}

impl Translations {
    /// `clock`: the moment when the clock of the call stood at 0.
    pub fn new(
        translator: Arc<Translator>,
        call: &str,
        clock: Instant,
        money: Money,
        used: Used,
    ) -> Self {
        let call = call.into();
        Translations {
            translator,
            asker: Asker {
                call,
                clock,
                money,
                used,
            },
            places: Arc::new(Semaphore::new(AT_ONCE)),
            open: Vec::new(),
            ended: VecDeque::new(),
            kept: VecDeque::new(),
            faults: 0,
            closed_until: None,
        }
    }

    /// Asks for a line. `before`: the lines before it, the oldest first. `names`: those that are said in any of them. What
    /// comes of it, also when nobody can be asked, [`Translations::next`] gives.
    pub fn ask(&mut self, job: Translate, before: &[&str], names: &[NameIn]) {
        if self.open.iter().any(|open| is_same(&open.job, &job)) {
            return;
        }
        let known = self.kept.iter().find(|(kept, ..)| is_same(kept, &job));
        let known = known.map(|(_, text, by)| (text.clone(), *by));
        // Nobody waits any more for what the line was before.
        self.gone(&job.line_id);
        let from = job
            .from
            .clone()
            .unwrap_or_else(|| guess_lang(&job.text).to_owned());
        let at_once = known.or_else(|| Some((ready(&job.text, &from, &job.to)?.to_owned(), None)));
        if let Some((text, by)) = at_once {
            return self.end(job, Ok(text), by);
        }
        match self.start(&job, &from, before, names) {
            Ok((by, bytes, asking)) => self.open.push(Open {
                job,
                by,
                bytes,
                asking,
            }),
            Err(why) => self.end(job, Err(why), None),
        }
    }

    fn start(
        &self,
        job: &Translate,
        from: &str,
        before: &[&str],
        names: &[NameIn],
    ) -> Result<(&'static str, usize, BoxFuture<'static, End>), WhyNot> {
        if self
            .closed_until
            .is_some_and(|until| Instant::now() < until)
        {
            return Err(WhyNot::Paused);
        }
        let config = self.translator.config.get();
        let settings = &config.translate;
        let choice = if job.again {
            &settings.again
        } else {
            &settings.first
        };
        let (model, _) = choice.known().ok_or(WhyNot::Off)?;
        let row = self.translator.row(model).ok_or(WhyNot::Off)?;
        let keep: Vec<&str> = job.keep.iter().map(String::as_str).collect();
        let request = Request::new(&job.text, from, &job.to)
            .before(before)
            .names(names)
            .keep(&keep);
        let thinking = if choice.thinking { THINKING_TOKENS } else { 0 };
        // Urdu and Arabic often take a token for each letter, and the line may be in either.
        let output_tokens = upper_tokens(&job.text)
            .saturating_mul(2)
            .saturating_add(SPARE_TOKENS + thinking);
        let body = choice.body(&request, output_tokens);
        let bytes = body.len();
        let held: usize = self.open.iter().map(|open| open.bytes).sum();
        if self.open.len() >= MOST_OPEN || held + bytes > MAX_LINES_BYTES {
            return Err(WhyNot::Busy);
        }
        let used = |input_tokens| Usage {
            input_tokens,
            output_tokens,
            ..Usage::default()
        };
        let in_time = Duration::from_millis(settings.in_time_ms.min(row.timeout_ms));
        let until = Instant::now() + in_time;
        let question = Question {
            model,
            language: row_of(from, false),
            most: used(upper_tokens(&body)),
            guess: used(estimate_tokens(&body)),
            body: body.into(),
            until,
        };
        let (translator, asker, places) = (
            self.translator.clone(),
            self.asker.clone(),
            self.places.clone(),
        );
        let asking = Box::pin(async move {
            // Its time may be over before it has a place. Then it never left, and that is no fault of the company.
            let Ok(_place) = timeout_at(until, places.acquire_owned()).await else {
                return End::NotAsked(WhyNot::Late);
            };
            match timeout_at(until, translator.ask(asker, question)).await {
                Ok(end @ End::NotAsked(_)) => end,
                Ok(end) if Instant::now() < until => end,
                // An answer that lay here while the call was busy is late as well.
                _ => End::Fault(WhyNot::Late),
            }
        });
        Ok((model, bytes, asking))
    }

    /// The next job that ends. It may be dropped and called again at any time; without a job it waits for ever.
    pub async fn next(&mut self) -> Done {
        poll_fn(|cx| self.poll_next(cx)).await
    }

    fn poll_next(&mut self, cx: &mut Context<'_>) -> Poll<Done> {
        // Those that never left are here already.
        let mut at = 0;
        while self.ended.is_empty() && at < self.open.len() {
            if let Poll::Ready(end) = self.open[at].asking.as_mut().poll(cx) {
                let Open { job, by, .. } = self.open.remove(at);
                let answer = self.learn(end);
                let by = answer.is_ok().then_some(by);
                self.end(job, answer, by);
            } else {
                at += 1;
            }
        }
        self.ended.pop_front().map_or(Poll::Pending, Poll::Ready)
    }

    /// After five faults in a row the call asks nothing for a while, and then one more is enough for the next pause.
    fn learn(&mut self, end: End) -> Result<String, WhyNot> {
        let (faults, answer) = match end {
            End::Text(text) => (0, Ok(text)),
            End::NoText(why) => (0, Err(why)),
            End::Fault(why) => (self.faults + 1, Err(why)),
            End::NotAsked(why) => return Err(why),
        };
        self.faults = faults;
        self.closed_until = (faults >= FAULTS_IN_A_ROW).then(|| Instant::now() + PAUSE);
        answer
    }

    fn end(&mut self, job: Translate, answer: Result<String, WhyNot>, by: Option<&'static str>) {
        if let Ok(text) = &answer {
            self.kept.push_back((job.clone(), text.clone(), by));
            let bytes = |kept: &VecDeque<Kept>| -> usize {
                kept.iter()
                    .map(|(job, text, _)| job.text.len() + text.len())
                    .sum()
            };
            while self.kept.len() > MOST_KEPT || bytes(&self.kept) > MAX_LINES_BYTES {
                self.kept.pop_front();
            }
        }
        self.ended.push_back(Done { job, answer, by });
    }

    /// The line is gone, or says something else: nothing of it is wanted any more.
    pub fn gone(&mut self, line_id: &str) {
        self.open.retain(|open| open.job.line_id != line_id);
        self.ended.retain(|done| done.job.line_id != line_id);
        self.kept.retain(|(job, ..)| job.line_id != line_id);
    }

    /// Nobody may translate any more, or the names that went along are not ours any more. Whoever waits is told.
    pub fn stop(&mut self) {
        self.kept.clear();
        for done in &mut self.ended {
            (done.answer, done.by) = (Err(WhyNot::Off), None);
        }
        let stopped = self.open.drain(..).map(|open| Done {
            job: open.job,
            answer: Err(WhyNot::Off),
            by: None,
        });
        self.ended.extend(stopped);
    }

    /// Another record begins, or the call is over: nothing that was asked is wanted any more, and nobody is told.
    pub fn forget(&mut self) {
        self.open.clear();
        self.ended.clear();
        self.kept.clear();
    }

    /// Jobs that have not ended yet.
    pub fn open(&self) -> usize {
        self.open.len()
    }
}
