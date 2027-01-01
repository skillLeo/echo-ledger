//! Model providers behind one trait: a streaming completion that is cancelled by dropping its stream, and a warm-up
//! that opens the connection and writes the cache for a session's fixed prefix.
//!
//! Real providers: Anthropic (Messages API), Groq and OpenAI (Chat Completions), Gemini (streamGenerateContent). Keys come from the server (Admin -> API Credentials) and live in memory only. The
//! deterministic mocks (`RELAY_PROVIDERS=mock`) stand in for all of them in tests and the load test.

pub mod anthropic;
pub mod gemini;
pub mod http;
pub mod mock;
pub mod openai_compat;
pub mod rest;
pub mod unconfigured;

use std::collections::BTreeMap;
use std::fmt;
use std::sync::Arc;

use futures_util::StreamExt;
use futures_util::future::BoxFuture;
use futures_util::stream::BoxStream;
use thiserror::Error;

use crate::budget::{cost_micros, micros_to_usd};
use crate::config::RelayConfig;
use crate::context::Context;
use crate::domain::ProviderKind;
use crate::internal::{NoReports, ProviderKeys, ReportSink};

pub use anthropic::Anthropic;
pub use gemini::Gemini;
pub use http::Retry;
pub use mock::{MockBehavior, MockProvider, MockStats};
pub use openai_compat::OpenAiCompatible;
pub use rest::Refusal;
pub use unconfigured::Unconfigured;

/// The user part of a request as one text, with the Now block (the per-request settings and task) last: providers
/// without mid-conversation system messages get it as the last text of the user turn.
pub fn user_text_now_last(context: &Context) -> String {
    use crate::context::{Role, SegmentKind};
    let user = context.segments.iter().filter(|s| s.role == Role::User);
    let rest: String = user.clone().filter(|s| s.kind != SegmentKind::Now).map(|s| s.text.as_str()).collect();
    let now: String = user.filter(|s| s.kind == SegmentKind::Now).map(|s| s.text.as_str()).collect();
    format!("{rest}{now}")
}

/// Token counts as providers report them. `input_tokens` is the uncached rest only.
#[derive(Debug, Clone, Copy, Default, PartialEq, Eq)]
pub struct Usage {
    pub input_tokens: u32,
    pub cached_input_tokens: u32,
    pub cache_write_tokens: u32,
    /// Those of `cache_write_tokens` the provider keeps for an hour (dearer to write than for five minutes).
    pub cache_write_hour_tokens: u32,
    pub output_tokens: u32,
}

impl Usage {
    /// Every input token of the request, cached or not.
    pub fn prompt_tokens(&self) -> u32 {
        self.input_tokens.saturating_add(self.cached_input_tokens).saturating_add(self.cache_write_tokens)
    }
}

/// What a request is for. The mocks answer from it; real providers read only the context.
#[derive(Clone, Copy, PartialEq, Eq)]
pub enum Purpose {
    Answer,
    HelpNow,
    Regenerate,
    Shorter,
    Formal,
    Detailed,
    Humanize,
    Deeper,
    Simpler,
    Translate,
    Warm,
    /// The relay's own calls: a practice question, practice feedback and "Say it in English", new facts, the running
    /// summary.
    PracticeQuestion,
    PracticeFeedback,
    PracticeEnglish,
    Facts,
    Summary,
    /// Screen help: a picture of one window and a question (src/vision).
    ScreenHelp,
}

impl fmt::Debug for Purpose {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        let name = match self {
            Purpose::Answer => "Answer",
            Purpose::HelpNow => "HelpNow",
            Purpose::Regenerate => "Regenerate",
            Purpose::Shorter => "Shorter",
            Purpose::Formal => "Formal",
            Purpose::Detailed => "Detailed",
            Purpose::Humanize => "Humanize",
            Purpose::Deeper => "Deeper",
            Purpose::Simpler => "Simpler",
            Purpose::Translate => "Translate",
            Purpose::Warm => "Warm",
            Purpose::PracticeQuestion => "PracticeQuestion",
            Purpose::PracticeFeedback => "PracticeFeedback",
            Purpose::PracticeEnglish => "PracticeEnglish",
            Purpose::Facts => "Facts",
            Purpose::Summary => "Summary",
            Purpose::ScreenHelp => "ScreenHelp",
        };
        f.write_str(name)
    }
}

#[derive(Clone)]
pub struct CompletionRequest {
    pub model: String,
    pub context: Arc<Context>,
    pub max_output_tokens: u32,
    /// The model's `options` from the settings (effort, thinking), passed on unchanged.
    pub options: toml::Table,
    pub purpose: Purpose,
    /// The words being answered (empty for help now).
    pub question: String,
    /// Screen help's picture of one window, sent before the text (Anthropic only; other providers never get one).
    pub image: Option<Arc<ImageInput>>,
}

/// A picture for the model: its media type and its bytes in base64, as the app sent them. Held in memory for the one
/// request only; `Debug` shows its size, never its bytes.
#[derive(Clone, PartialEq, Eq)]
pub struct ImageInput {
    /// `image/jpeg` or `image/png`.
    pub media_type: &'static str,
    pub base64: String,
}

impl fmt::Debug for ImageInput {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("ImageInput").field("media_type", &self.media_type).field("base64_bytes", &self.base64.len()).finish()
    }
}

impl fmt::Debug for CompletionRequest {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("CompletionRequest")
            .field("model", &self.model)
            .field("tokens", &self.context.tokens())
            .field("purpose", &self.purpose)
            .field("image", &self.image)
            .finish()
    }
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub enum StreamEvent {
    /// The next piece of the answer.
    Text(String),
    /// Token counts: the input side at the start (Anthropic's `message_start`), all of them at the end.
    Usage(Usage),
    /// The model is thinking (adaptive thinking on Go deeper): never shown, but it keeps the wait for the first words
    /// alive.
    Thinking,
    /// With the provider's server-side fallback, each attempt's model and counts, after the final `Usage` (which adds
    /// them up): each is billed at its own model's price.
    Attempts(Vec<(String, Usage)>),
    /// The model refused and the provider's server-side fallback took over; the refusal's category, for the counts.
    Refusal(String),
    /// The provider's server-side fallback handed the answer over to another model (its id; empty when the provider
    /// doesn't name it), which goes on from the words so far: a second attempt, billed at its own model's price even
    /// when the answer is cancelled before the final counts.
    Handoff(String),
    /// The model stopped at its output limit, not because it was done: its words may break off in the middle.
    Cut,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Error)]
pub enum ProviderError {
    #[error("{} is not configured on this relay", .0.label())]
    NotConfigured(ProviderKind),
    #[error("the model provider is unavailable")]
    Unavailable,
    #[error("the model provider is busy")]
    RateLimited,
    #[error("the model did not answer in time")]
    Timeout,
    #[error("the model declined this request")]
    Declined,
    #[error("the model provider sent something unexpected")]
    Protocol,
    /// The provider refused the request itself (400, 404, 413, 422): not processed, so not billed, and the same request
    /// to another model of that provider would be refused too.
    #[error("the model provider refused the request as invalid")]
    Invalid,
    /// The provider refused the request's picture (413, or a 400 about the image): no other model would take it.
    #[error("the model provider refused the picture")]
    ImageRejected,
    /// The provider takes no request of our account for now (`rest`): not processed, so not billed.
    #[error("the model provider takes no request of our account for now")]
    Resting(Refusal),
    /// The answer came to its end without one word ([`worded`]). Billed to us, never to the person.
    #[error("the model ended without a word")]
    Empty,
}

impl ProviderError {
    /// What to say when the next model failed too, after this one: that the AI rests or had no word, when the next one is
    /// only not set up (nobody can do anything about that during a call); else the next one's own reason.
    pub fn then(self, next: ProviderError) -> ProviderError {
        match (self, next) {
            (ProviderError::Resting(_) | ProviderError::Empty, ProviderError::NotConfigured(_)) => self,
            _ => next,
        }
    }

    /// The person pays nothing for a request that failed so: the provider turned it away unprocessed, or it gave no word.
    pub fn costs_nothing(self) -> bool {
        match self {
            ProviderError::NotConfigured(_)
            | ProviderError::RateLimited
            | ProviderError::Invalid
            | ProviderError::ImageRejected
            | ProviderError::Resting(_)
            | ProviderError::Empty => true,
            ProviderError::Unavailable | ProviderError::Timeout | ProviderError::Declined | ProviderError::Protocol => false,
        }
    }

    /// The `error.code` the app gets.
    pub fn code(self) -> &'static str {
        match self {
            ProviderError::NotConfigured(_) => "provider_not_configured",
            ProviderError::Unavailable
            | ProviderError::RateLimited
            | ProviderError::Protocol
            | ProviderError::Invalid
            | ProviderError::ImageRejected
            | ProviderError::Empty => "provider_unavailable",
            ProviderError::Timeout => "provider_timeout",
            ProviderError::Declined => "model_declined",
            ProviderError::Resting(_) => "turned_off",
        }
    }
}

pub type TokenStream = BoxStream<'static, Result<StreamEvent, ProviderError>>;

/// Whether `text` says anything: a letter or a digit of any script.
pub fn has_word(text: &str) -> bool {
    text.chars().any(char::is_alphanumeric)
}

/// `stream` of `model`, whose end without one word is the failure it is for the person who waits ([`ProviderError::Empty`]),
/// so that whoever reads it goes on as after any other failure. Claude Haiku 5.5 thinks now and then although thinking is
/// off, and `max_tokens` counts that too; gpt-oss always reasons a little. The person doesn't pay for it, so no usage record
/// has it: what it cost us stands in the log.
pub fn worded(config: &RelayConfig, model: &str, stream: TokenStream) -> TokenStream {
    struct State {
        stream: TokenStream,
        worded: bool,
        over: bool,
        usage: Usage,
    }
    let spec = config.model(model).cloned();
    let model = model.to_owned();
    let state = State { stream, worded: false, over: false, usage: Usage::default() };
    futures_util::stream::unfold(state, move |mut state| {
        let (spec, model) = (spec.clone(), model.clone());
        async move {
            if state.over {
                return None;
            }
            loop {
                let item = match state.stream.next().await {
                    Some(item) => item,
                    None if state.worded => return None,
                    None => {
                        let cost = spec.as_ref().map_or(0, |spec| cost_micros(spec, &state.usage));
                        tracing::info!(event = "empty_answer", model = %model, output_tokens = state.usage.output_tokens, cost_usd = micros_to_usd(cost));
                        Err(ProviderError::Empty)
                    }
                };
                match &item {
                    Ok(StreamEvent::Text(text)) => state.worded |= has_word(text),
                    Ok(StreamEvent::Usage(usage)) => state.usage = *usage,
                    // The limit came before the first word: the end, next, says that there is none.
                    Ok(StreamEvent::Cut) if !state.worded => continue,
                    Ok(_) => {}
                    Err(_) => state.over = true,
                }
                return Some((item, state));
            }
        }
    })
    .boxed()
}

pub trait Provider: Send + Sync + fmt::Debug {
    fn kind(&self) -> ProviderKind;

    /// Starts a streaming completion. Dropping the stream cancels the request at the provider (the HTTP stream is
    /// closed, so generation and billing stop).
    fn stream(&self, request: CompletionRequest) -> TokenStream;

    /// Opens the connection and writes the cache for the request's cached prefix (no output tokens), so the first
    /// suggestion of a session starts warm.
    fn warm(&self, request: CompletionRequest) -> BoxFuture<'static, Result<Usage, ProviderError>>;
}

/// Where each real provider is: the official addresses, or a local server in the tests.
#[derive(Debug, Clone)]
pub struct Endpoints {
    pub anthropic: String,
    pub groq: String,
    pub openai: String,
    pub gemini: String,
}

impl Default for Endpoints {
    fn default() -> Self {
        Endpoints {
            anthropic: anthropic::BASE_URL.to_owned(),
            groq: openai_compat::GROQ_BASE_URL.to_owned(),
            openai: openai_compat::OPENAI_BASE_URL.to_owned(),
            gemini: gemini::BASE_URL.to_owned(),
        }
    }
}

/// One provider per kind.
#[derive(Debug, Clone)]
pub struct Providers {
    by_kind: BTreeMap<ProviderKind, Arc<dyn Provider>>,
}

impl Providers {
    /// The real providers, reading their keys from `keys` (filled from the server's Admin -> API Credentials) at each
    /// request. A provider without a key answers "not configured".
    pub fn live(keys: Arc<ProviderKeys>, endpoints: &Endpoints, retry: Retry) -> Self {
        Self::live_telling(keys, endpoints, retry, Arc::new(NoReports))
    }

    /// [`Providers::live`], telling `reports` when a provider takes no request of our account.
    pub fn live_telling(keys: Arc<ProviderKeys>, endpoints: &Endpoints, retry: Retry, reports: Arc<dyn ReportSink>) -> Self {
        let client = http::client();
        let mut by_kind: BTreeMap<ProviderKind, Arc<dyn Provider>> = BTreeMap::new();
        by_kind.insert(ProviderKind::Anthropic, Arc::new(Anthropic::new(&endpoints.anthropic, keys.clone(), client.clone(), retry).telling(reports)));
        for (kind, base) in [(ProviderKind::Groq, &endpoints.groq), (ProviderKind::Openai, &endpoints.openai)] {
            by_kind.insert(kind, Arc::new(OpenAiCompatible::new(kind, base, keys.clone(), client.clone(), retry)));
        }
        by_kind.insert(ProviderKind::Gemini, Arc::new(Gemini::new(&endpoints.gemini, keys.clone(), client.clone(), retry)));
        Providers { by_kind }
    }

    /// Deterministic mocks for every kind, with each model's latency from the settings; they share `stats`.
    pub fn mock(config: &RelayConfig, stats: Arc<MockStats>) -> (Self, BTreeMap<ProviderKind, Arc<MockProvider>>) {
        let mocks: BTreeMap<ProviderKind, Arc<MockProvider>> =
            ProviderKind::ALL.into_iter().map(|kind| (kind, Arc::new(MockProvider::new(kind, config, stats.clone())))).collect();
        let by_kind = mocks.iter().map(|(kind, mock)| (*kind, mock.clone() as Arc<dyn Provider>)).collect();
        (Providers { by_kind }, mocks)
    }

    /// The same mocks for a relay that runs on them for as long as it likes (`RELAY_PROVIDERS=mock`): nobody looks at what
    /// they were asked, so they keep none of it.
    pub fn mock_service(config: &RelayConfig) -> Self {
        let stats = Arc::new(MockStats::default());
        let by_kind = ProviderKind::ALL
            .into_iter()
            .map(|kind| (kind, Arc::new(MockProvider::forgetful(kind, config, stats.clone())) as Arc<dyn Provider>))
            .collect();
        Providers { by_kind }
    }

    pub fn get(&self, kind: ProviderKind) -> Arc<dyn Provider> {
        self.by_kind.get(&kind).cloned().unwrap_or_else(|| Arc::new(Unconfigured::new(kind)))
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    async fn read(items: Vec<Result<StreamEvent, ProviderError>>) -> Vec<Result<StreamEvent, ProviderError>> {
        worded(&RelayConfig::built_in(), "claude-haiku-5-5", futures_util::stream::iter(items).boxed()).collect().await
    }

    #[tokio::test]
    async fn an_end_without_a_word_is_a_failure_and_everything_else_goes_through_as_it_is() {
        let text = |t: &str| Ok(StreamEvent::Text(t.into()));
        let usage = || Ok(StreamEvent::Usage(Usage { output_tokens: 120, ..Usage::default() }));
        for answer in [
            vec![Ok(StreamEvent::Thinking), text("Yes"), text("."), usage()],
            vec![text("٣٠ يوم"), Ok(StreamEvent::Cut), usage()],
            vec![text("SKIP"), usage()],
            vec![text("One"), Err(ProviderError::Unavailable)],
            vec![Err(ProviderError::RateLimited)],
        ] {
            assert_eq!(read(answer.clone()).await, answer);
        }
        // Only thinking, nothing at all, and signs that are no word. That it stopped at the limit is then no news.
        assert_eq!(read(vec![Ok(StreamEvent::Thinking), Ok(StreamEvent::Cut), usage()]).await, [Ok(StreamEvent::Thinking), usage(), Err(ProviderError::Empty)]);
        assert_eq!(read(vec![]).await, [Err(ProviderError::Empty)]);
        assert_eq!(read(vec![text(" \n…")]).await, [text(" \n…"), Err(ProviderError::Empty)]);
    }

    #[test]
    fn a_model_without_a_word_is_told_as_one_that_is_not_there_for_now() {
        let missing = ProviderError::NotConfigured(ProviderKind::Groq);
        assert_eq!(ProviderError::Empty.code(), "provider_unavailable");
        assert_eq!(ProviderError::Empty.then(missing), ProviderError::Empty, "nobody in a call can set up the second one");
        assert_eq!(ProviderError::Empty.then(ProviderError::Timeout), ProviderError::Timeout);
        assert_eq!(ProviderError::Unavailable.then(ProviderError::Empty), ProviderError::Empty);
    }
}
