//! The way of a question to the web. What may leave and what of the answer may be shown is decided in `madad-lookup`; here it
//! gets the key, the money and its line in the books. A question whose switch, room or money is gone never leaves.
//!
//! No word of a question, a page or the call is in a log line or an error.

use std::fmt;
use std::future::{Future, ready};
use std::pin::Pin;
use std::sync::{Arc, Mutex, PoisonError};

use madad_lookup::{Company, Door, LIMIT, NoConnection, Outcome, Reply, Search, Settings, Sites, Spent, Why, look_once};
use tokio::time::Instant;

use super::used::{Asker, Kind, Leave, Question, Sent, WhyNot};
use crate::config::{Secret, Shared};
use crate::provider::{Refusal, Usage};

/// One of the models of the server's row for [`Kind::Answer`].
pub const MODEL: &str = "claude-opus-5-5";
/// Each request searches once.
const SEARCHES: u32 = 1;
/// For one request: the pages that a search brings are read by the model, and paid like every word of a question. Not measured yet;
/// a real try with a key says it.
const MOST_READ: u32 = 25_000;

/// A question on its way. `Err`: it never left.
pub type Looks = Pin<Box<dyn Future<Output = Result<Outcome, WhyNot>> + Send>>;

/// The connection to the company, and the key it was made with.
type Made = (Arc<Option<Secret>>, Arc<Company>);

/// What the calls of a relay share for it. The key is Madad's own, never the one of the live answers.
pub struct Web {
    /// `None`: the company's own address, and no other one.
    address: Option<String>,
    key: Arc<Shared<Option<Secret>>>,
    made: Mutex<Option<Made>>,
}

impl fmt::Debug for Web {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str("Web")
    }
}

impl Web {
    pub fn new(key: Arc<Shared<Option<Secret>>>) -> Self {
        Web { address: None, key, made: Mutex::default() }
    }

    /// The same with the company at another address: for tests.
    pub fn at(base: &str, key: Arc<Shared<Option<Secret>>>) -> Self {
        Web { address: Some(format!("{}/v1/messages", base.trim_end_matches('/'))), ..Web::new(key) }
    }

    /// `None`: there is no key.
    fn company(&self) -> Option<Arc<Company>> {
        let key = self.key.get();
        let mut made = self.made.lock().unwrap_or_else(PoisonError::into_inner);
        // The server says the key again and again. One that is still the same keeps its connection.
        let is_it = |old: &Option<Secret>| old.as_ref().map(Secret::expose) == (*key).as_ref().map(Secret::expose);
        if let Some((_, company)) = made.as_ref().filter(|(old, _)| is_it(old)) {
            return Some(company.clone());
        }
        let text = std::str::from_utf8((*key).as_ref()?.expose()).ok()?;
        let company = Arc::new(match &self.address {
            None => Company::new(text)?,
            Some(address) => Company::at(text, address.clone(), false)?,
        });
        *made = Some((key.clone(), company.clone()));
        Some(company)
    }

    /// Sends the search: to the official sites, and once more to all of them when those say nothing. Each request has its own
    /// money, so of one that nobody saw the end of only that one is paid at its highest price. Dropped, it is stopped.
    pub fn ask(&self, asker: &Asker, search: Search) -> Looks {
        let never = |why| -> Looks { Box::pin(ready(Err(why))) };
        let Some(company) = self.company() else { return never(WhyNot::NoKey) };
        let settings = Settings { model: MODEL.to_owned(), ..Settings::default() };
        // The server may want it faster than we do, and never slower.
        let limit = asker.door().time(Kind::Answer, MODEL).map_or(LIMIT, |time| time.min(LIMIT));
        let question = Question {
            kind: Kind::Answer,
            model: MODEL,
            // The search is written in English, whoever asks.
            language: "en",
            most: Usage { input_tokens: MOST_READ, output_tokens: settings.max_tokens, ..Usage::default() },
            until: Instant::now() + limit,
        };
        let leave = match asker.open_with(question, SEARCHES) {
            Ok(leave) => leave,
            Err(why) => return never(why),
        };
        let asker = asker.clone();
        Box::pin(async move {
            let first = once(leave, &company, &search, &settings, Sites::Official).await;
            if !first.goes_on(question.until) {
                return Ok(first);
            }
            // Without money for it the first answer stands: the official sites say nothing.
            match asker.open_with(question, SEARCHES) {
                Ok(leave) => Ok(once(leave, &company, &search, &settings, Sites::Any).await),
                Err(_) => Ok(first),
            }
        })
    }
}

/// One request, paid as soon as it has ended.
async fn once(leave: Leave, company: &Company, search: &Search, settings: &Settings, sites: Sites) -> Outcome {
    let until = leave.until();
    let sent = leave.sent();
    let door = Hears { company, refusal: Mutex::default() };
    let outcome = look_once(&door, search, settings, sites, until).await;
    pay(sent, &outcome, door.refusal.into_inner().unwrap_or_else(PoisonError::into_inner));
    outcome
}

/// The door to the company. It also hears when our account is refused: `madad-lookup` knows a request that was not taken, and
/// not why.
struct Hears<'a> {
    company: &'a Company,
    refusal: Mutex<Option<Refusal>>,
}

impl Door for Hears<'_> {
    async fn ask(&self, body: String) -> Result<Reply, NoConnection> {
        let reply = self.company.ask(body).await?;
        if reply.status != 200 {
            *self.refusal.lock().unwrap_or_else(PoisonError::into_inner) = Refusal::of(reply.status, &reply.body);
        }
        Ok(reply)
    }
}

fn pay(mut sent: Sent, outcome: &Outcome, refusal: Option<Refusal>) {
    let Spent { searches, input_tokens, cache_write_tokens, cache_read_tokens, output_tokens, unknown, .. } = outcome.spent;
    let why = match outcome.answer {
        _ if refusal.is_some() => refusal.map(WhyNot::Resting),
        Err(Why::TooSlow) => Some(WhyNot::Late),
        Err(Why::Busy) => Some(WhyNot::Busy),
        Err(Why::NoConnection | Why::Server) => Some(WhyNot::Down),
        Err(Why::Request | Why::Refused) => Some(WhyNot::Refused),
        Err(Why::Unreadable) => Some(WhyNot::Unreadable),
        Err(Why::Key) => Some(WhyNot::NoKey),
        // It was asked and it answered. That nothing of it may be shown is no fault of the company.
        Ok(_) | Err(Why::Search(_) | Why::Nothing | Why::NoValue | Why::TwoValues | Why::NotFinished) => None,
    };
    // Nobody knows what it has used: then it is paid at its highest price, with its search.
    let used = (unknown == 0).then(|| {
        let count = |tokens: u64| u32::try_from(tokens).unwrap_or(u32::MAX);
        sent.searched(count(searches));
        Usage {
            input_tokens: count(input_tokens),
            cached_input_tokens: count(cache_read_tokens),
            cache_write_tokens: count(cache_write_tokens),
            output_tokens: count(output_tokens),
            // Nothing of it is kept for an hour.
            ..Usage::default()
        }
    });
    match why {
        Some(why) => sent.failed(why, used),
        None => sent.answered(used),
    }
}
