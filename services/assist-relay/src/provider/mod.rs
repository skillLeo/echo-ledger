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

use futures_util::future::BoxFuture;
use futures_util::stream::BoxStream;
use thiserror::Error;

use crate::config::RelayConfig;
use crate::context::Context;
use crate::domain::ProviderKind;
use crate::internal::{NoReports, ProviderKeys, ReportSink};

pub use anthropic::Anthropic;
pub use gemini::Gemini;
pub use http::Retry;
pub use mock::{MockBehavior, MockProvider, MockStats};
pub use openai_compat::OpenAiCompatible;
pub use rest::{Refusal, Rest};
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
}

impl ProviderError {
    /// What to say when the next model failed too, after this one: that the AI rests, when the next one is only not set
    /// up (nobody can do anything about that during a call); else the next one's own reason.
    pub fn then(self, next: ProviderError) -> ProviderError {
        match (self, next) {
            (ProviderError::Resting(_), ProviderError::NotConfigured(_)) => self,
            _ => next,
        }
    }

    /// The `error.code` the app gets.
    pub fn code(self) -> &'static str {
        match self {
            ProviderError::NotConfigured(_) => "provider_not_configured",
            ProviderError::Unavailable | ProviderError::RateLimited | ProviderError::Protocol | ProviderError::Invalid | ProviderError::ImageRejected => "provider_unavailable",
            ProviderError::Timeout => "provider_timeout",
            ProviderError::Declined => "model_declined",
            ProviderError::Resting(_) => "turned_off",
        }
    }
}

pub type TokenStream = BoxStream<'static, Result<StreamEvent, ProviderError>>;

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
    rest: Rest,
}

impl Providers {
    /// The real providers, reading their keys from `keys` (filled from the server's Admin -> API Credentials) at each
    /// request. A provider without a key answers "not configured".
    pub fn live(keys: Arc<ProviderKeys>, endpoints: &Endpoints, retry: Retry) -> Self {
        Self::live_telling(keys, endpoints, retry, Arc::new(NoReports))
    }

    /// [`Providers::live`], telling `reports` when a provider takes no request of our account.
    pub fn live_telling(keys: Arc<ProviderKeys>, endpoints: &Endpoints, retry: Retry, reports: Arc<dyn ReportSink>) -> Self {
        let (client, rest) = (http::client(), Rest::new(reports));
        let mut by_kind: BTreeMap<ProviderKind, Arc<dyn Provider>> = BTreeMap::new();
        by_kind.insert(ProviderKind::Anthropic, Arc::new(Anthropic::new(&endpoints.anthropic, keys.clone(), client.clone(), retry).sharing(rest.clone())));
        for (kind, base) in [(ProviderKind::Groq, &endpoints.groq), (ProviderKind::Openai, &endpoints.openai)] {
            by_kind.insert(kind, Arc::new(OpenAiCompatible::new(kind, base, keys.clone(), client.clone(), retry)));
        }
        by_kind.insert(ProviderKind::Gemini, Arc::new(Gemini::new(&endpoints.gemini, keys.clone(), client.clone(), retry)));
        Providers { by_kind, rest }
    }

    /// Deterministic mocks for every kind, with each model's latency from the settings; they share `stats`.
    pub fn mock(config: &RelayConfig, stats: Arc<MockStats>) -> (Self, BTreeMap<ProviderKind, Arc<MockProvider>>) {
        let mocks: BTreeMap<ProviderKind, Arc<MockProvider>> =
            ProviderKind::ALL.into_iter().map(|kind| (kind, Arc::new(MockProvider::new(kind, config, stats.clone())))).collect();
        let by_kind = mocks.iter().map(|(kind, mock)| (*kind, mock.clone() as Arc<dyn Provider>)).collect();
        (Providers { by_kind, rest: Rest::default() }, mocks)
    }

    /// The same mocks for a relay that runs on them for as long as it likes (`RELAY_PROVIDERS=mock`): nobody looks at what
    /// they were asked, so they keep none of it.
    pub fn mock_service(config: &RelayConfig) -> Self {
        let stats = Arc::new(MockStats::default());
        let by_kind = ProviderKind::ALL
            .into_iter()
            .map(|kind| (kind, Arc::new(MockProvider::forgetful(kind, config, stats.clone())) as Arc<dyn Provider>))
            .collect();
        Providers { by_kind, rest: Rest::default() }
    }

    /// What is known of our account at Anthropic, for the calls, which ask there too.
    pub fn rest(&self) -> Rest {
        self.rest.clone()
    }

    pub fn get(&self, kind: ProviderKind) -> Arc<dyn Provider> {
        self.by_kind.get(&kind).cloned().unwrap_or_else(|| Arc::new(Unconfigured::new(kind)))
    }
}
