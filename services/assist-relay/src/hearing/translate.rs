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
//! **Every line.** When the server names a model for it, the app also asks for each finished line (`every_line` of the job). That
//! goes another way beside this one, with a model, a key, a room, places, faults and money of its own ([`super::every_line`]): when
//! that company is down, the doubtful lines do not wait for it, and the other way round.
//!
//! **The money.** Before a line leaves, the server's switch (`translation` in `asks`, docs/MADAD_API.md), the room at the
//! company and the money have to say yes: that of the call, or the translator's own when the ticket names some ([`super::money`]). The
//! highest price is set aside, and what it did not cost comes back.
//! Every line that left writes one [`CostLine`], however it ended, and the call pays exactly what stands in it.
//!
//! **What is no translation:** an answer that is late, refused, cut off or empty. A line that is only "yes" or "okay" has
//! its translation at once and asks nobody.
//!
//! **Whether it is right** is not decided here, and never by the model: the app compares the numbers, the names, every
//! "not" and every yes by code before it shows the text (services/madad-record).
//!
//! No word of the call, no name and no key is in a log line, an error or a `Debug` text.

use std::collections::{HashMap, VecDeque};
use std::fmt;
use std::future::poll_fn;
use std::sync::{Arc, Mutex, MutexGuard, PoisonError};
use std::task::{Context, Poll};
use std::time::Duration;

use axum::body::Bytes;
use futures_util::future::BoxFuture;
use madad_core::key_facts::guess_lang;
use madad_core::names::NameIn;
use madad_record::input::SpokenAs;
use madad_record::output::Translate;
use madad_sound::Side;
use madad_translate::{Request, Unsure, read_marks, ready_for, tidy};
use reqwest::header::{AUTHORIZATION, CONTENT_TYPE, HeaderValue};
use serde::Deserialize;
use serde_json::json;
use tokio::sync::Semaphore;
use tokio::time::{Instant, timeout_at};

use super::every_line::{self, EVERY_LINE, Named, Team, Way, is};
use super::lines::MAX_LINES_BYTES;
use super::money::{Held, Money, Payer};
use super::numbers::{Job, Row as CountsIn, row_of};
use super::room::{Pass, Rooms, Rows};
use crate::checks::look::{FAULTS_IN_A_ROW, PAUSE};
use crate::checks::used::{Books, CostLine, Costs, LogCosts, Row, WhyNot};
use crate::config::{RelayConfig, Secret, Shared};
use crate::domain::ProviderKind;
use crate::provider::anthropic::{API_VERSION, BASE_URL};
use crate::provider::http::{self, Retry};
use crate::provider::openai_compat::OPENAI_BASE_URL;
use crate::provider::{ProviderError, Usage};
use crate::text::{estimate_tokens, upper_tokens};

/// Its name in the server's switches, on the line about its money and in the results for the app.
pub const TRANSLATION: &str = "translation";
/// The longest wait for one line. The reader has the live translation until then, and after it nobody waits.
pub const IN_TIME: Duration = Duration::from_millis(3_000);
/// So long the answer of a model for every line may still come: the app waits less for it, and later uses it only in the place of a
/// text with a mark, or of the one that stood in for the first model, until 6 s after the last word. The engine that hears calls a line
/// finished about 0.9 s after that word.
pub const LATE: Duration = Duration::from_millis(5_000);
/// Lines of one call that are with the model at the same moment, and lines that wait or are there.
pub const AT_ONCE: usize = 4;
pub const MOST_OPEN: usize = 20;
/// Translations that are kept for an app that lost its connection and asks again.
const MOST_KEPT: usize = 20;
/// The models that may translate a doubtful line. Claude Haiku 5.5 is none of them: it had the most wrong ones of 300 hard lines
/// (27 December 2026).
const MODELS: [&str; 1] = ["claude-sonnet-5-6"];
const EFFORTS: [&str; 3] = ["low", "medium", "high"];
/// The room for an answer beside twice the line, and for what a model thinks before it.
const SPARE_TOKENS: u32 = 200;
/// A line with fewer words ("okay, yes") says nothing about the language, as in the app (`madad_ear::speaks`).
const MIN_WORDS: usize = 3;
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
    /// A model is shown which words of a line an ear is not sure of and where one was not heard, when the app says so with the line
    /// (`unsure`, `missing`). `false`: it is asked as for any other line, and all of the translation of such a line is unsure.
    #[serde(default)]
    pub unsure: bool,
}

/// A model and how it is asked.
#[derive(Debug, Clone, PartialEq, Eq, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Choice {
    pub model: String,
    pub effort: String,
    /// `false`: it answers at once, which none of [`MODELS`] can.
    #[serde(default = "thinks")]
    pub thinking: bool,
}

fn thinks() -> bool {
    true
}

impl Default for TranslateConfig {
    fn default() -> Self {
        let choice = Choice {
            model: MODELS[0].to_owned(),
            effort: "low".to_owned(),
            thinking: true,
        };
        TranslateConfig {
            first: choice.clone(),
            again: choice,
            in_time_ms: 3_000,
            unsure: false,
        }
    }
}

impl TranslateConfig {
    pub fn check(&self) -> Result<(), String> {
        for (name, choice) in [("first", &self.first), ("again", &self.again)] {
            let Some(model) = choice.known() else {
                return Err(format!(
                    "translate.{name} names a model that the server does not know for translations"
                ));
            };
            if !EFFORTS.contains(&choice.effort.as_str()) {
                return Err(format!(
                    "translate.{name}.effort must be low, medium or high"
                ));
            }
            if !choice.thinking {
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
    fn known(&self) -> Option<&'static str> {
        MODELS.into_iter().find(|model| *model == self.model)
    }
}

/// The question for Anthropic: what the model is told, and what it is asked.
fn body(model: &str, effort: &str, (told, asked): &(String, String), most_tokens: u32, is_kept: bool) -> String {
    let mut told = json!({"type": "text", "text": told});
    if is_kept {
        told["cache_control"] = json!({"type": "ephemeral"});
    }
    json!({
        "model": model,
        "output_config": {"effort": effort},
        "system": [told],
        "messages": [{"role": "user", "content": [{"type": "text", "text": asked}]}],
        "max_tokens": most_tokens,
    })
    .to_string()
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

/// `input_tokens` counts neither what was written to the cache nor what was read from it. Only the question about every line asks for one.
#[derive(Deserialize)]
struct Tokens {
    input_tokens: u32,
    output_tokens: u32,
    cache_creation_input_tokens: Option<u32>,
    cache_read_input_tokens: Option<u32>,
}

impl Reply {
    fn used(&self) -> Option<Usage> {
        self.usage.as_ref().map(|tokens| Usage {
            input_tokens: tokens.input_tokens,
            output_tokens: tokens.output_tokens,
            cache_write_tokens: tokens.cache_creation_input_tokens.unwrap_or(0),
            cached_input_tokens: tokens.cache_read_input_tokens.unwrap_or(0),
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

/// Which model a line goes to. The doubtful lines and every line have a switch and money each, and each model has places and faults of its
/// own there. Two of the same company share its key and its room.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(super) enum To {
    /// The one for a doubtful line: `first` or `again` of relay.toml.
    Doubtful,
    /// The one that the server names for every line.
    EveryLine,
    /// The second one that it names there: it gets the same lines at the same moment.
    StandIn,
}

impl To {
    /// Its name on the line about its money.
    fn kind(self) -> &'static str {
        match self {
            To::Doubtful => TRANSLATION,
            To::EveryLine | To::StandIn => EVERY_LINE,
        }
    }

    /// The longest wait for an answer.
    fn longest(self) -> Duration {
        match self {
            To::Doubtful => IN_TIME,
            To::EveryLine | To::StandIn => LATE,
        }
    }
}

/// What the company used, and its translation. `None`: nobody can read this answer.
fn read(way: Way, answer: &[u8]) -> Option<(Option<Usage>, Result<String, WhyNot>)> {
    match way {
        Way::Anthropic => {
            let reply: Reply = serde_json::from_slice(answer).ok()?;
            Some((reply.used(), reply.text()))
        }
        Way::Openai => {
            let reply: every_line::Response = serde_json::from_slice(answer).ok()?;
            Some((reply.used(), reply.text()))
        }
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
    base: String,
    config: Arc<Shared<RelayConfig>>,
    key: Shared<Option<Secret>>,
    /// The server's switch with its limits. `None`: off.
    row: Shared<Option<Row>>,
    rooms: Arc<Rooms>,
    books: Arc<Books>,
    costs: Arc<dyn Costs>,
    http: reqwest::Client,
    every_line: EveryLine,
}

/// The same for the models of every line.
#[derive(Debug)]
struct EveryLine {
    /// OpenAI's address and key, for a model of theirs.
    base: String,
    key: Shared<Option<Secret>>,
    /// Who translates which line.
    team: Shared<Team>,
    http: reqwest::Client,
    /// When the connection for each model was opened before a call needed it.
    opened: Mutex<Vec<(&'static str, Instant)>>,
}

/// So long nobody opens the connection again: the relay keeps it a little longer when nobody uses it ([`http::STAYS`]).
const OPENED_FOR: Duration = Duration::from_secs(240);

impl Translator {
    /// Without a key and a switch, which come later, nobody translates.
    pub fn new(config: Arc<Shared<RelayConfig>>) -> Self {
        Self::at(BASE_URL, config, Arc::new(LogCosts))
    }

    /// The same with the models at another address.
    pub fn at(base: &str, config: Arc<Shared<RelayConfig>>, costs: Arc<dyn Costs>) -> Self {
        Translator {
            base: base.trim_end_matches('/').to_owned(),
            key: Shared::new(None),
            row: Shared::new(None),
            rooms: Arc::default(),
            books: Books::new(config.clone(), costs.clone()),
            config,
            costs,
            http: http::client(),
            every_line: EveryLine {
                base: OPENAI_BASE_URL.to_owned(),
                key: Shared::new(None),
                team: Shared::new(Team::default()),
                http: http::client_that_stays(),
                opened: Mutex::new(Vec::new()),
            },
        }
    }

    /// The same with the company of the models for every line (OpenAI) at another address.
    pub fn with_every_line(mut self, base: &str) -> Self {
        base.trim_end_matches('/').clone_into(&mut self.every_line.base);
        self
    }

    /// The key as the server has it now. `None`: it gives none.
    pub fn take_key(&self, key: Option<Secret>) {
        self.key.set(key);
    }

    /// The same for the company of the model for every line.
    pub fn take_key_of_openai(&self, key: Option<Secret>) {
        self.every_line.key.set(key);
    }

    /// The switch and the room as the server has them now. Without a word on the room at the company nothing is asked: the
    /// transcripts of our customers run in the same account.
    pub fn take_rows(&self, rows: &Rows) {
        for company in [Way::Anthropic, Way::Openai].map(Way::company) {
            if let Some(share) = rows.share(company) {
                self.rooms.told(company, share.for_translations());
            }
        }
        let has_room = |way: Way| rows.share(way.company()).is_some();
        let row = rows.asks.get(TRANSLATION).cloned();
        self.row.set(row.filter(|_| has_room(Way::Anthropic)));
        let team = rows.asks.get(EVERY_LINE).map(|row| Team::of(row, |model| self.provider(model), has_room));
        self.every_line.team.set(team.unwrap_or_default());
    }

    /// Whose model this is. The server's list of models may leave it out.
    fn provider(&self, model: &str) -> Option<ProviderKind> {
        let known = self.config.get().model(model).map(|spec| spec.provider);
        known.or_else(|| Some(RelayConfig::built_in().model(model)?.provider))
    }

    /// How long a line may wait for the model that the server names, in ms. The app waits as long. `None`: it names none.
    pub(super) fn every_line_ms(&self) -> Option<u64> {
        let most = u64::try_from(IN_TIME.as_millis()).unwrap_or(u64::MAX);
        self.team().all().next().map(|named| named.row.timeout_ms.min(most))
    }

    fn team(&self) -> Arc<Team> {
        self.every_line.team.get()
    }

    /// Opens the connections to the companies of the models for every line, when a call begins that may use them: the first question on
    /// a new one took 2 to 4 seconds (27 December 2026), and by then the line has its translation. Nothing of the call goes along, it
    /// costs nothing, and whether it works nobody waits to hear.
    fn open_every_line(&self) {
        for named in self.team().all() {
            self.open_way(named.way, named.model);
        }
    }

    fn open_way(&self, way: Way, model: &'static str) {
        let Some(key) = self.key(way) else { return };
        {
            let opened = self.every_line.opened.lock();
            let mut opened = opened.unwrap_or_else(PoisonError::into_inner);
            opened.retain(|(_, at)| at.elapsed() < OPENED_FOR);
            if opened.iter().any(|(of, _)| *of == model) {
                return;
            }
            opened.push((model, Instant::now()));
        }
        let get = self.every_line.http.get(format!("{}/v1/models/{model}", self.base(way)));
        let get = signed(way, get, key).timeout(IN_TIME * 2);
        tokio::spawn(async move {
            // To its end: only then the connection is free for the first line.
            if let Ok(answer) = get.send().await {
                let _ = answer.bytes().await;
            }
        });
    }

    fn row(&self, to: To, model: &str) -> Option<Row> {
        let row = match to {
            To::Doubtful => (*self.row.get()).clone(),
            To::EveryLine | To::StandIn => self.team().all().find(|named| named.model == model).map(|named| named.row.clone()),
        };
        row.filter(|row| to != To::Doubtful || row.models.iter().any(|name| name == model))
    }

    fn base(&self, way: Way) -> &str {
        match way {
            Way::Anthropic => &self.base,
            Way::Openai => &self.every_line.base,
        }
    }

    fn key(&self, way: Way) -> Option<HeaderValue> {
        let key = match way {
            Way::Anthropic => self.key.get(),
            Way::Openai => self.every_line.key.get(),
        };
        let key = (*key).as_ref()?.expose();
        let value = match way {
            _ if key.is_empty() => return None,
            Way::Anthropic => HeaderValue::from_bytes(key),
            Way::Openai => HeaderValue::from_bytes(&[b"Bearer ".as_slice(), key].concat()),
        };
        let mut value = value.ok()?;
        value.set_sensitive(true);
        Some(value)
    }

    fn post(&self, to: To, way: Way, key: HeaderValue) -> reqwest::RequestBuilder {
        let http = match to {
            To::Doubtful => &self.http,
            To::EveryLine | To::StandIn => &self.every_line.http,
        };
        let path = match way {
            Way::Anthropic => "/v1/messages",
            Way::Openai => "/v1/responses",
        };
        let post = http.post(format!("{}{path}", self.base(way)));
        signed(way, post, key).header(CONTENT_TYPE, "application/json")
    }

    async fn ask(self: Arc<Self>, asker: Asker, question: Question) -> End {
        let (to, way) = (question.to, question.way);
        let Some(key) = self.key(way) else {
            return End::NotAsked(WhyNot::NoKey);
        };
        let body = question.body.clone();
        let mut sent = match self.clone().open(asker, question) {
            Ok(sent) => sent,
            Err(why) => return End::NotAsked(why),
        };
        let build = || self.post(to, way, key.clone()).body(body.clone());
        let response = match http::send(way.provider(), NO_RETRY, build).await {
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
        let Some((used, text)) = read(way, &answer) else {
            sent.ended(None, Some(WhyNot::Unreadable));
            return End::Fault(WhyNot::Unreadable);
        };
        sent.ended(used, text.as_ref().err().copied());
        text.map_or_else(End::NoText, End::Text)
    }

    /// Whether this line may leave now. If not, it has cost nothing.
    fn open(self: Arc<Self>, asker: Asker, question: Question) -> Result<Sent, WhyNot> {
        if Instant::now() >= question.until {
            return Err(WhyNot::Late);
        }
        // Somebody may have switched it off while the line waited for its place.
        let row = self.row(question.to, question.model).ok_or(WhyNot::Off)?;
        let price = self.books.price(question.model, &question.most);
        if price == 0 {
            return Err(WhyNot::Off);
        }
        let pass = self.rooms.one(question.way.company()).map_err(|_| WhyNot::Busy)?;
        let counts_in = CountsIn {
            language: question.language,
            engine: question.model,
            job: Job::Translation,
        };
        let Some(held) = asker
            .used
            .hold(question.to, &row, price, || asker.money.hold_translation(counts_in, price, question.payer))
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

/// The key where the company looks for it.
fn signed(way: Way, request: reqwest::RequestBuilder, key: HeaderValue) -> reqwest::RequestBuilder {
    match way {
        Way::Anthropic => request.header("x-api-key", key).header("anthropic-version", API_VERSION),
        Way::Openai => request.header(AUTHORIZATION, key),
    }
}

// ---- one line on its way

/// What the translations of one call have used: how many lines left, and what they cost or may still cost. A clone is the
/// same count: it goes on when the call ends and comes back. The questions about every line have a count of their own, one for both
/// models.
#[derive(Debug, Clone, Default)]
pub struct Used(Arc<[Mutex<(u32, u64)>; 2]>);

impl Used {
    fn all(&self, to: To) -> MutexGuard<'_, (u32, u64)> {
        let [doubtful, every_line] = &*self.0;
        let all = match to {
            To::Doubtful => doubtful,
            To::EveryLine | To::StandIn => every_line,
        };
        // A panic while holding the lock leaves plain numbers behind; carry on with them.
        all.lock().unwrap_or_else(PoisonError::into_inner)
    }

    /// In millionths of a US dollar.
    pub fn so_far(&self) -> (u32, u64) {
        *self.all(To::Doubtful)
    }

    /// The same for the questions about every line.
    pub fn every_line_so_far(&self) -> (u32, u64) {
        *self.all(To::EveryLine)
    }

    fn hold(&self, to: To, row: &Row, price: u64, money: impl FnOnce() -> Option<Held>) -> Option<Held> {
        let mut all = self.all(to);
        let (lines, micros) = *all;
        let after = micros.saturating_add(price);
        if lines >= row.most_asks || row.most_cents == 0 {
            return None;
        }
        // The money first: when the translator has its own and it is over, that is what our user is told.
        let held = money()?;
        if after > row.most_cents.saturating_mul(CENT) {
            held.unused();
            return None;
        }
        *all = (lines + 1, after);
        Some(held)
    }

    fn settle(&self, to: To, price: u64, cost: u64) {
        let mut all = self.all(to);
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
    to: To,
    way: Way,
    model: &'static str,
    /// The row of the line's language in the server's numbers.
    language: &'static str,
    body: Bytes,
    /// The most it can use: so much is set aside.
    most: Usage,
    /// What it pays when nobody sees how it ends.
    guess: Usage,
    /// Whether another model stands in when this one has no money.
    payer: Payer,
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
            to,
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
            self.asker.used.settle(to, self.price, cost);
            // After "too many" all calls leave the company alone for a while.
            pass.answered(failed == Some(word(WhyNot::Busy)));
        }
        self.translator.costs.wrote(&CostLine {
            call: self.asker.call.to_string(),
            kind: to.kind(),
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
    /// Never with a mark of ours in it.
    pub answer: Result<String, WhyNot>,
    /// What of the translation stands for the unsure words of the line and for a word nobody heard, as places in `answer`. Only a
    /// job that names such words has any.
    pub unsure: Unsure,
    /// The line had such words and nobody knows where they stand in the translation: all of it is unsure.
    pub all_unsure: bool,
    /// Which model wrote it. `None`: none did, a line that is only a "yes" has its translation here.
    pub by: Option<&'static str>,
    /// It is the one of the model that stands in for the other.
    pub stands_in: bool,
    /// The other model may still answer this job. Without it nothing more comes.
    pub more: bool,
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
    to: To,
    by: &'static str,
    /// Marks were set in the line of this question.
    marked: bool,
    bytes: usize,
    asking: BoxFuture<'static, End>,
}

/// The model of a question, how long the question is, and its way to an answer.
type Started = (&'static str, usize, BoxFuture<'static, End>);

/// The most tokens of an answer. Urdu and Arabic often take one for each letter, and the line may be in either.
fn room_for(text: &str) -> u32 {
    upper_tokens(text).saturating_mul(2).saturating_add(SPARE_TOKENS)
}

/// The same for a line that is shown with its marks: the answer has to say them again.
fn room_with(marks: &Unsure, text: &str) -> u32 {
    marks.mark(text).map_or_else(|| room_for(text), |marked| room_for(&marked))
}

/// The job, its translation, who wrote it, as which of the two, and whether marks were set in the line it was asked with.
type Kept = (Translate, String, Option<&'static str>, To, bool);

/// The translations of one call. They live in its task, which waits for [`Translations::next`] beside its messages.
pub struct Translations {
    translator: Arc<Translator>,
    asker: Asker,
    doubtful: Gate,
    /// By the model: the same one may be the first for one direction, and stand in for another.
    every_line: HashMap<&'static str, Gate>,
    /// In the order in which they were asked.
    open: Vec<Open>,
    ended: VecDeque<Done>,
    /// The newest ones that came: an app that lost its connection asks again for what it did not get.
    kept: VecDeque<Kept>,
}

/// The places of one call at one model, and whether the call leaves it alone for a while.
struct Gate {
    places: Arc<Semaphore>,
    faults: u32,
    closed_until: Option<Instant>,
}

impl Default for Gate {
    fn default() -> Self {
        Gate {
            places: Arc::new(Semaphore::new(AT_ONCE)),
            faults: 0,
            closed_until: None,
        }
    }
}

/// Numbers only.
impl fmt::Debug for Translations {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("Translations")
            .field("open", &self.open.len())
            .field("used", &self.asker.used.so_far())
            .field("faults", &(self.doubtful.faults, self.every_line.values().map(|gate| gate.faults).sum::<u32>()))
            .finish_non_exhaustive()
    }
}

/// The same question, word for word.
fn is_same(a: &Translate, b: &Translate) -> bool {
    fn parts(job: &Translate) -> (&str, &str, Option<&str>, &str, &[String], bool, bool) {
        (
            &job.line_id,
            &job.text,
            job.from.as_deref(),
            &job.to,
            &job.keep,
            job.again,
            job.every_line,
        )
    }
    parts(a) == parts(b) && (&a.unsure, &a.missing) == (&b.unsure, &b.missing)
}

/// The words of its line that an ear is not sure of, and where one was not heard.
fn marks_of(job: &Translate) -> Unsure {
    Unsure { words: job.unsure.clone(), holes: job.missing.clone() }
}

/// What a person reads of a model's answer, and what of it is unsure because the line was. Code reads that from the marks, a model
/// never says that a word is sure: when the marks are not the ones of the line, or none were set in the question (`marked` is false:
/// the switch is off, a place does not fit, the translation was here), all of it is unsure, whatever signs the answer has. The answer
/// to a line without such words is given as it came.
fn shown(job: &Translate, marked: bool, answer: Result<String, WhyNot>) -> (Result<String, WhyNot>, Unsure, bool) {
    let sent = marks_of(job);
    match answer {
        Ok(text) if !sent.is_empty() => {
            let read = read_marks(&text, &sent, &job.text, job.from.as_deref(), &job.to);
            if read.text.is_empty() {
                return (Err(WhyNot::Unreadable), Unsure::default(), false);
            }
            if marked && !read.all {
                (Ok(read.text), Unsure { words: read.words, holes: read.holes }, false)
            } else {
                (Ok(read.text), Unsure::default(), true)
            }
        }
        answer => (answer, Unsure::default(), false),
    }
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
            doubtful: Gate::default(),
            every_line: HashMap::new(),
            open: Vec::new(),
            ended: VecDeque::new(),
            kept: VecDeque::new(),
        }
    }

    /// This call may ask for every line: the connection for it is there before the first one.
    pub fn open_every_line(&self) {
        self.translator.open_every_line();
    }

    /// Asks for a line. `before`: the lines before it, the oldest first. `names`: those that are said in any of them. What
    /// comes of it, also when nobody can be asked, [`Translations::next`] gives.
    pub fn ask(&mut self, job: Translate, before: &[&str], names: &[NameIn]) {
        self.put(job, None, |all, job, from| vec![(To::Doubtful, all.start(job, from, before, names))]);
    }

    /// The same for a job with `every_line`, which goes to the model that the server names for its direction, and at the same moment to the
    /// one that stands in for it, when it names two. `side`: who said the line, and `before`
    /// also says it of each line before it.
    pub fn ask_every_line(&mut self, job: Translate, side: Option<Side>, before: &[(Side, &str)], names: &[NameIn]) {
        self.put(job, side, |all, job, from| all.start_every_line(job, from, side, before, names));
    }

    /// `side`: who said the line, when that says something about the money of the call.
    fn put(&mut self, job: Translate, side: Option<Side>, start: impl FnOnce(&mut Self, &Translate, &str) -> Vec<(To, Result<Started, WhyNot>)>) {
        let kept = self.kept.iter().filter(|(kept, ..)| is_same(kept, &job));
        let kept: Vec<Kept> = kept.cloned().collect();
        let is_open = self.open.iter().any(|open| is_same(&open.job, &job));
        if !is_open {
            // Nobody waits any more for what the line was before.
            self.gone(&job.line_id);
        }
        if is_open || !kept.is_empty() {
            // One of the two may have answered while the app was away.
            self.ended.retain(|done| !is_same(&done.job, &job));
            for (job, text, by, to, marked) in kept {
                self.end((job, to), Ok(text), by, marked);
            }
            return;
        }
        let from = job
            .from
            .clone()
            .unwrap_or_else(|| guess_lang(&job.text).to_owned());
        // Also for a line that no model is asked for.
        if let Some(side) = side {
            self.asker.money.line_goes_into(side, &job.to);
            if job.text.split_whitespace().count() < MIN_WORDS {
                self.asker.money.heard_a_word(side);
            } else {
                self.asker.money.heard_speak(side, &from);
            }
        }
        let is_her = [job.said_by, job.said_to].map(|form| form == Some(SpokenAs::Her));
        if let Some(text) = ready_for(&job.text, &from, &job.to, is_her) {
            let to = if job.every_line { To::EveryLine } else { To::Doubtful };
            return self.end((job, to), Ok(text.to_owned()), None, false);
        }
        let marked = self.marks_to_show(&job).mark(&job.text).is_some();
        for (to, started) in start(self, &job, &from) {
            match started {
                Ok((by, bytes, asking)) => self.open.push(Open {
                    job: job.clone(),
                    to,
                    by,
                    marked,
                    bytes,
                    asking,
                }),
                Err(why) => self.end((job.clone(), to), Err(why), None, false),
            }
        }
    }

    fn start(
        &mut self,
        job: &Translate,
        from: &str,
        before: &[&str],
        names: &[NameIn],
    ) -> Result<Started, WhyNot> {
        let config = self.translator.config.get();
        let settings = &config.translate;
        let choice = if job.again {
            &settings.again
        } else {
            &settings.first
        };
        let model = choice.known().ok_or(WhyNot::Off)?;
        let row = self.translator.row(To::Doubtful, model).ok_or(WhyNot::Off)?;
        let keep: Vec<&str> = job.keep.iter().map(String::as_str).collect();
        let marks = self.marks_to_show(job);
        let request = Request::new(&job.text, from, &job.to)
            .before(before)
            .names(names)
            .keep(&keep)
            .spoken(job.said_by.map(is), job.said_to.map(is))
            .unsure(&marks);
        let output_tokens = room_with(&marks, &job.text).saturating_add(THINKING_TOKENS);
        let body = body(model, &choice.effort, &(request.instruction(), request.text()), output_tokens, false);
        let in_time = settings.in_time_ms.min(row.timeout_ms);
        let payer = self.payer(model);
        self.leave((To::Doubtful, Way::Anthropic, payer), model, from, body, output_tokens, in_time)
    }

    fn start_every_line(
        &mut self,
        job: &Translate,
        from: &str,
        side: Option<Side>,
        before: &[(Side, &str)],
        names: &[NameIn],
    ) -> Vec<(To, Result<Started, WhyNot>)> {
        let team = self.translator.team();
        let named = team.for_line(from, &job.to);
        if named.is_empty() {
            return vec![(To::EveryLine, Err(WhyNot::Off))];
        }
        let has_second = named.len() > 1;
        let marks = self.marks_to_show(job);
        named.iter().map(|named| (named.to(), self.start_named(named, has_second, (job, &marks), named.asks(job, &marks, from, side, before, names), from))).collect()
    }

    /// The marks that a model is shown for this line: none without the switch, and then all of its translation is unsure.
    fn marks_to_show(&self, job: &Translate) -> Unsure {
        if self.translator.config.get().translate.unsure { marks_of(job) } else { Unsure::default() }
    }

    fn start_named(&mut self, named: &Named, has_second: bool, (job, marks): (&Translate, &Unsure), question: (String, String), from: &str) -> Result<Started, WhyNot> {
        let Named { way, model, .. } = *named;
        let (body, output_tokens) = match way {
            Way::Anthropic => {
                let output_tokens = room_with(marks, &job.text).saturating_add(THINKING_TOKENS);
                (body(model, EFFORTS[0], &question, output_tokens, true), output_tokens)
            }
            Way::Openai => {
                let output_tokens = room_with(marks, &job.text);
                (every_line::body(model, &question, output_tokens), output_tokens)
            }
        };
        let payer = match named.to() {
            To::EveryLine if has_second => Payer::First,
            To::EveryLine => self.payer(model),
            _ => Payer::Second,
        };
        self.leave((named.to(), way, payer), model, from, body, output_tokens, u64::MAX)
    }

    /// The dear model leaves something for a cheaper one in every direction, also where it is named alone. When the server names no other
    /// model there is nobody to leave it for.
    fn payer(&self, model: &str) -> Payer {
        let a_line = Usage { input_tokens: 1_000, output_tokens: 50, ..Usage::default() };
        let price = |model: &str| self.translator.books.price(model, &a_line);
        match self.translator.team().all().filter(|named| named.model != model).map(|named| price(named.model)).min() {
            None => Payer::Alone,
            Some(other) if other < price(model) => Payer::First,
            Some(_) => Payer::Second,
        }
    }

    /// Puts a question in the row of those that go to this model.
    fn leave(
        &mut self,
        (to, way, payer): (To, Way, Payer),
        model: &'static str,
        from: &str,
        body: String,
        output_tokens: u32,
        in_time_ms: u64,
    ) -> Result<Started, WhyNot> {
        let gate = self.gate(to, model);
        let places = gate.places.clone();
        if gate.closed_until.is_some_and(|until| Instant::now() < until) {
            return Err(WhyNot::Paused);
        }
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
        let until = Instant::now() + Duration::from_millis(in_time_ms).min(to.longest());
        let question = Question {
            to,
            way,
            model,
            language: row_of(from, false),
            most: match (to, way) {
                // All of it may be written to the cache, and that costs more than reading it.
                (To::EveryLine | To::StandIn, Way::Anthropic) => Usage { cache_write_tokens: upper_tokens(&body), ..used(0) },
                _ => used(upper_tokens(&body)),
            },
            guess: used(estimate_tokens(&body)),
            payer,
            body: body.into(),
            until,
        };
        let (translator, asker) = (self.translator.clone(), self.asker.clone());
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
                let Open { job, to, by, marked, .. } = self.open.remove(at);
                let answer = self.learn(to, by, end);
                let by = answer.is_ok().then_some(by);
                self.end((job, to), answer, by, marked);
            } else {
                at += 1;
            }
        }
        let Some(mut done) = self.ended.pop_front() else { return Poll::Pending };
        let others = self.open.iter().map(|open| &open.job).chain(self.ended.iter().map(|done| &done.job));
        done.more = others.into_iter().any(|job| is_same(job, &done.job));
        Poll::Ready(done)
    }

    fn gate(&mut self, to: To, model: &'static str) -> &mut Gate {
        match to {
            To::Doubtful => &mut self.doubtful,
            To::EveryLine | To::StandIn => self.every_line.entry(model).or_default(),
        }
    }

    /// After five faults in a row the call asks nothing for a while, and then one more is enough for the next pause.
    fn learn(&mut self, to: To, model: &'static str, end: End) -> Result<String, WhyNot> {
        let gate = self.gate(to, model);
        let (faults, answer) = match end {
            End::Text(text) => (0, Ok(text)),
            End::NoText(why) => (0, Err(why)),
            End::Fault(why) => (gate.faults + 1, Err(why)),
            End::NotAsked(why) => return Err(why),
        };
        gate.faults = faults;
        gate.closed_until = (faults >= FAULTS_IN_A_ROW).then(|| Instant::now() + PAUSE);
        answer
    }

    fn end(&mut self, (job, to): (Translate, To), answer: Result<String, WhyNot>, by: Option<&'static str>, marked: bool) {
        if let Ok(text) = &answer {
            self.kept.retain(|(kept, _, _, of, _)| *of != to || !is_same(kept, &job));
            self.kept.push_back((job.clone(), text.clone(), by, to, marked));
            let bytes = |kept: &VecDeque<Kept>| -> usize {
                kept.iter()
                    .map(|(job, text, ..)| job.text.len() + text.len())
                    .sum()
            };
            while self.kept.len() > MOST_KEPT || bytes(&self.kept) > MAX_LINES_BYTES {
                self.kept.pop_front();
            }
        }
        // Here for an answer that just came and for one that was kept: what is kept is what the model wrote.
        let (answer, unsure, all_unsure) = shown(&job, marked, answer);
        let by = answer.is_ok().then_some(by).flatten();
        self.ended.push_back(Done { job, answer, unsure, all_unsure, by, stands_in: to == To::StandIn, more: false });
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
            (done.unsure, done.all_unsure) = (Unsure::default(), false);
        }
        let stopped = self.open.drain(..).map(|open| Done {
            job: open.job,
            answer: Err(WhyNot::Off),
            unsure: Unsure::default(),
            all_unsure: false,
            by: None,
            stands_in: open.to == To::StandIn,
            more: false,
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
