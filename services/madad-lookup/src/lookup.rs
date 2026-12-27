//! One question to the web, from the first request to the answer: 6 seconds in all, and at most two tries.

use std::time::Duration;

use serde_json::Value as J;
use tokio::time::{Instant, timeout_at};

use crate::answer::{Found, Why, read};
use crate::company::{Door, NoConnection};
use crate::question::Search;
use crate::request::{Settings, Sites, body};

/// Both tries together. Later the call has moved on, and an answer would only disturb.
pub const LIMIT: Duration = Duration::from_secs(6);

/// The second try, on any site, starts only with this much left.
const SECOND_TRY: Duration = Duration::from_secs(3);

/// What was used, for the money of the call (tokens, and 10 US dollars for 1,000 searches).
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub struct Spent {
    pub requests: u32,
    pub searches: u64,
    pub input_tokens: u64,
    pub cache_write_tokens: u64,
    pub cache_read_tokens: u64,
    pub output_tokens: u64,
    /// Requests whose use is not known: too slow, broken, not readable. The company may count them, so the caller counts
    /// the most that one can cost.
    pub unknown: u32,
}

impl Spent {
    fn add(&mut self, usage: &J) {
        let number = |key: &str| usage.get(key).and_then(J::as_u64);
        let (Some(input), Some(output)) = (number("input_tokens"), number("output_tokens")) else {
            self.unknown += 1;
            return;
        };
        self.input_tokens += input;
        self.output_tokens += output;
        self.cache_write_tokens += number("cache_creation_input_tokens").unwrap_or(0);
        self.cache_read_tokens += number("cache_read_input_tokens").unwrap_or(0);
        self.searches += usage["server_tool_use"]["web_search_requests"].as_u64().unwrap_or(0);
    }
}

#[derive(Clone, Debug, PartialEq)]
pub struct Outcome {
    pub answer: Result<Found, Why>,
    pub spent: Spent,
}

impl Outcome {
    /// Whether a second try has a point, on any site: the official ones said nothing, and there is time for it before [`end`].
    /// An error is never tried again.
    pub fn goes_on(&self, end: Instant) -> bool {
        matches!(self.answer, Err(Why::Nothing | Why::NoValue)) && end.saturating_duration_since(Instant::now()) >= SECOND_TRY
    }
}

/// One request to the web, and what it used. Whoever pays for each one by itself asks with this, first on
/// [`Sites::Official`], and on [`Sites::Any`] while [`Outcome::goes_on`].
pub async fn look_once(door: &impl Door, search: &Search, settings: &Settings, sites: Sites, end: Instant) -> Outcome {
    let mut spent = Spent::default();
    let answer = ask(door, search, settings, sites, end, &mut spent).await;
    Outcome { answer, spent }
}

/// Asks the web. First only the official sites of the country; when those say nothing and there is time, once more
/// without that limit. An error is never tried again, and nothing goes on after the answer.
pub async fn look_up(door: &impl Door, search: &Search, settings: &Settings) -> Outcome {
    let end = Instant::now() + LIMIT;
    let mut outcome = look_once(door, search, settings, Sites::Official, end).await;
    if outcome.goes_on(end) {
        outcome.answer = ask(door, search, settings, Sites::Any, end, &mut outcome.spent).await;
    }
    outcome
}

async fn ask(door: &impl Door, search: &Search, settings: &Settings, sites: Sites, end: Instant, spent: &mut Spent) -> Result<Found, Why> {
    if search.is_about_a_part {
        return Err(Why::NoValue);
    }
    spent.requests += 1;
    let reply = match timeout_at(end, door.ask(body(search, settings, sites).to_string())).await {
        Ok(Ok(reply)) => reply,
        Ok(Err(NoConnection)) => {
            spent.unknown += 1;
            return Err(if Instant::now() >= end { Why::TooSlow } else { Why::NoConnection });
        }
        Err(_) => {
            spent.unknown += 1;
            return Err(Why::TooSlow);
        }
    };
    match reply.status {
        200 => {}
        // A refused request costs nothing.
        401 | 403 => return Err(Why::Key),
        429 | 529 => return Err(Why::Busy),
        400..=499 => return Err(Why::Request),
        _ => {
            spent.unknown += 1;
            return Err(Why::Server);
        }
    }
    let Ok(answer) = serde_json::from_slice::<J>(&reply.body) else {
        spent.unknown += 1;
        return Err(Why::Unreadable);
    };
    spent.add(&answer["usage"]);
    read(&answer, search)
}
