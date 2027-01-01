//! Anthropic's Messages API, streamed (`POST /v1/messages`, `stream: true`).
//!
//! API facts this client relies on (Anthropic's API reference, checked 2026-11; section names in brackets):
//! - [Versioning] `anthropic-version: 2026-10-21` is current. From that version `temperature`, `top_p` and `top_k`
//!   are a 400 on every model, so no request carries them, whatever the settings say.
//! - [Effort] `output_config: {"effort": …}` is generally available, with no beta header. The default differs by
//!   model (Haiku 5.5 and Opus 5.5: medium; Sonnet 5.5: high), so every model in the settings sets it explicitly.
//! - [Extended thinking] Haiku 5.5 accepts `thinking: {"type": "disabled"}` at effort high or below. Sonnet 5.5 refuses
//!   `disabled` (400); `{"type": "between_tools"}` turns its thinking off, only at effort high or below and with no
//!   other field in the object. Opus 5.5 can't turn thinking off at any effort (400): it gets no `thinking` and is
//!   controlled by effort alone.
//! - [Prompt caching] `cache_control: {"type": "ephemeral"}` on a block caches the prefix up to it; at most 4
//!   breakpoints; the prefix must be byte-identical to hit. The relay places explicit breakpoints only, never the
//!   top-level automatic one.
//! - [Prompt caching, pre-warming] `max_tokens: 0` writes the cache and returns at once with no output; it is an
//!   invalid request together with `stream: true`, so the warm-up does not stream. It sends the same `thinking` and
//!   effort as real requests, or it warms an entry they never read.
//! - [Streaming messages] text arrives in `content_block_delta` / `text_delta`; thinking blocks are never shown; an
//!   `error` event can arrive mid-stream.
//! - [Vision] Images go in a user message as `{"type": "image", "source": {"type": "base64", "media_type": …, "data":
//!   …}}` blocks (JPEG, PNG, GIF or WebP; at most 5 MB each and 8,000 px a side); one placed before the text about it
//!   works best. An image costs about width × height / 750 input tokens after the API scales it down.
//! - [Mid-conversation system messages] A `{"role": "system"}` message in `messages` right after the user turn (and
//!   ending the array) is applied as a system instruction without touching the cached prefix before it; available on
//!   Haiku 5.5, Sonnet 5.5 and Opus 5.5. The per-request Now block (settings and task) goes there. It must not be
//!   the first message, and must carry no untrusted text (the Now block is the relay's own lines).
//! - [Prompt caching, TTL] `cache_control: {"type": "ephemeral", "ttl": "1h"}` caches for an hour (writes cost 2x
//!   input instead of 1.25x); Go deeper's prefix uses it (route option `cache_ttl`, never sent as a field).
//! - [Refusals and fallback, server-side fallback] `fallbacks: "default"` with the `anthropic-beta:
//!   server-side-fallback-2026-07-01` header retries a declined request on the recommended model, on the same stream:
//!   a mid-output decline closes the open block, a `fallback` content block (no deltas) marks the handoff, and the
//!   fallback model continues from the partial text. `usage.iterations` in the last `message_delta` lists every
//!   attempt (each billed); only a decline with no fallback left ends in `stop_reason: "refusal"`. Haiku 5.5 has no
//!   server-side fallback.
//! - [Thinking configuration, output limit] `max_tokens` covers thinking and text together. [Turn off thinking] promises
//!   no thinking with `disabled`, but on 1 January 2027 Haiku 5.5 thought all the same for some questions (measured,
//!   `usage.output_tokens_details.thinking_tokens`): every limit leaves room for it (relay.toml `[answers] room`).
//! - [Handling stop reasons] `stop_reason: "max_tokens"` (or `model_context_window_exceeded`): the output may break off in
//!   the middle, or hold no text at all.
//! - [Handling stop reasons] `stop_reason: "refusal"` (Sonnet 5.5 and Opus 5.5 run safety classifiers) arrives in
//!   `message_delta` at the end of the stream. It is a failed attempt: the session falls back, and a refused answer is
//!   never kept, reported or rewritten.
//!
//! The context's system segments go in `system`, the rest in one user message, block by block, with `cache_control`
//! after each segment the context marks (rules, memory, the last full transcript block: at most 3 breakpoints).

use std::sync::Arc;

use futures_util::future::BoxFuture;
use futures_util::{FutureExt, StreamExt};
use serde::Deserialize;
use serde_json::{Map, Value, json};

use super::http::{self, Decoded, Decoder, Retry, SseEvent};
use super::rest::Rest;
use super::{CompletionRequest, Provider, ProviderError, Refusal, StreamEvent, TokenStream, Usage};
use crate::config::caches_an_hour;
use crate::context::{Context, Role, SegmentKind};
use crate::domain::ProviderKind;
use crate::internal::{NoReports, ProviderKeys, ReportSink};

pub const BASE_URL: &str = "https://api.anthropic.com";
pub const API_VERSION: &str = "2026-10-21";
/// The beta header for server-side fallback (`fallbacks` in the body).
pub const FALLBACK_BETA: &str = "server-side-fallback-2026-07-01";
/// The user turn of a warm-up after the cached prefix (nothing is generated).
const WARM_PLACEHOLDER: &str = "(warm-up: no answer needed)";

#[derive(Debug, Clone)]
pub struct Anthropic {
    base: String,
    keys: Arc<ProviderKeys>,
    http: reqwest::Client,
    retry: Retry,
    tap: Option<http::Tap>,
    /// Our account gets no answers for now: shared by every session.
    rest: Rest,
}

impl Anthropic {
    pub fn new(base: &str, keys: Arc<ProviderKeys>, http: reqwest::Client, retry: Retry) -> Self {
        Anthropic { base: base.trim_end_matches('/').to_owned(), keys, http, retry, tap: None, rest: Rest::new(Arc::new(NoReports)) }
    }

    /// Tells `reports` when no request of our account is taken for now.
    pub fn telling(mut self, reports: Arc<dyn ReportSink>) -> Self {
        self.rest = Rest::new(reports);
        self
    }

    /// Copies every response body into `tap` (the smoke binary's `--record`).
    pub fn with_tap(mut self, tap: http::Tap) -> Self {
        self.tap = Some(tap);
        self
    }

    fn post(&self, key: &crate::config::Secret, body: &Value) -> reqwest::RequestBuilder {
        let request = self
            .http
            .post(format!("{}/v1/messages", self.base))
            .header("x-api-key", String::from_utf8_lossy(key.expose()).into_owned())
            .header("anthropic-version", API_VERSION)
            .header(reqwest::header::CONTENT_TYPE, "application/json");
        let request = if body.get("fallbacks").is_some() { request.header("anthropic-beta", FALLBACK_BETA) } else { request };
        request.body(body.to_string())
    }
}

fn cache_control(ttl: Option<&str>) -> Value {
    match ttl {
        Some(ttl) => json!({"type": "ephemeral", "ttl": ttl}),
        None => json!({"type": "ephemeral"}),
    }
}

fn text_block(text: &str, cache: Option<Option<&str>>) -> Value {
    let mut block = json!({"type": "text", "text": text});
    if let Some(ttl) = cache {
        block["cache_control"] = cache_control(ttl);
    }
    block
}

/// `system`, the user message's blocks and the Now block's, from `segments`. Empty segments are left out (the API
/// refuses an empty text block); a breakpoint on one moves to the block before it.
fn blocks(context: &Context, upto: usize, ttl: Option<&str>) -> (Vec<Value>, Vec<Value>, Vec<Value>) {
    let (mut system, mut user, mut now): (Vec<Value>, Vec<Value>, Vec<Value>) = (Vec::new(), Vec::new(), Vec::new());
    for segment in context.segments.iter().take(upto) {
        let list = match (segment.role, segment.kind) {
            (Role::System, _) => &mut system,
            (Role::User, SegmentKind::Now) => &mut now,
            (Role::User, _) => &mut user,
        };
        if segment.text.is_empty() {
            if segment.cache_after
                && let Some(last) = list.last_mut()
            {
                last["cache_control"] = cache_control(ttl);
            }
            continue;
        }
        list.push(text_block(&segment.text, segment.cache_after.then_some(ttl)));
    }
    (system, user, now)
}

/// The request body. `stream: false` and `max_tokens: 0` make the warm-up.
pub fn body(request: &CompletionRequest, warm: bool) -> Value {
    let upto = if warm {
        request.context.segments.iter().rposition(|s| s.cache_after).map_or(0, |i| i + 1)
    } else {
        request.context.segments.len()
    };
    let ttl = request.options.get("cache_ttl").and_then(|v| v.as_str());
    let (system, mut user, now) = blocks(&request.context, upto, ttl);
    if user.is_empty() || warm {
        user.push(text_block(WARM_PLACEHOLDER, None));
    }
    // [Vision] A picture goes in the user turn as a base64 image block, before the text that asks about it. Never in
    // a warm-up: it is not part of the cached prefix.
    if !warm && let Some(image) = &request.image {
        user.insert(0, json!({"type": "image", "source": {"type": "base64", "media_type": image.media_type, "data": image.base64}}));
    }
    let mut body = Map::new();
    body.insert("model".into(), json!(request.model));
    // [Prompt caching, pre-warming] max_tokens 0 only without stream.
    body.insert("max_tokens".into(), json!(if warm { 0 } else { request.max_output_tokens }));
    if !warm {
        body.insert("stream".into(), json!(true));
    }
    if !system.is_empty() {
        body.insert("system".into(), Value::Array(system));
    }
    // [Mid-conversation system messages] The Now block after the user turn, ending the array: never in a warm-up.
    let mut messages = vec![json!({"role": "user", "content": user})];
    if !warm && !now.is_empty() {
        messages.push(json!({"role": "system", "content": now}));
    }
    body.insert("messages".into(), Value::Array(messages));
    // The same options for the warm-up and the real request, so both hit one cache entry.
    for (name, value) in &request.options {
        match (name.as_str(), value) {
            // [Versioning] 2026-10-21: sampling parameters are a 400 on every model.
            ("temperature" | "top_p" | "top_k", _) => {}
            // [Prompt caching, TTL] A route setting read above, never a field of the request.
            ("cache_ttl", _) => {}
            // A warm-up answers nothing, so nothing can be refused: no fallback (and no beta header) for it.
            ("fallbacks", _) if warm => {}
            // [Effort] GA, no beta header; inside output_config, not top-level.
            ("effort", value) => {
                body.insert("output_config".into(), json!({"effort": http::json_of(value)}));
            }
            // [Extended thinking] "disabled" (Haiku 5.5, effort <= high) or "between_tools" (Sonnet 5.5, effort <= high,
            // no other field); Opus 5.5 has no thinking option in the settings.
            ("thinking", toml::Value::String(kind)) => {
                body.insert("thinking".into(), json!({"type": kind}));
            }
            (name, value) => {
                body.insert(name.to_owned(), http::json_of(value));
            }
        }
    }
    Value::Object(body)
}

#[derive(Debug, Deserialize, Default, Clone, Copy)]
struct ApiUsage {
    #[serde(default)]
    input_tokens: Option<u32>,
    #[serde(default)]
    cache_creation_input_tokens: Option<u32>,
    /// Of the cache writes, how many are kept for how long (`message_start` and each attempt have it).
    #[serde(default)]
    cache_creation: Option<ApiCacheCreation>,
    #[serde(default)]
    cache_read_input_tokens: Option<u32>,
    #[serde(default)]
    output_tokens: Option<u32>,
}

#[derive(Debug, Deserialize, Default, Clone, Copy)]
struct ApiCacheCreation {
    #[serde(default)]
    ephemeral_5m_input_tokens: u32,
}

impl ApiUsage {
    /// Fields a later event sends replace the earlier ones (`message_delta` carries the final output count).
    fn merge(&mut self, later: ApiUsage) {
        self.input_tokens = later.input_tokens.or(self.input_tokens);
        self.cache_creation_input_tokens = later.cache_creation_input_tokens.or(self.cache_creation_input_tokens);
        self.cache_creation = later.cache_creation.or(self.cache_creation);
        self.cache_read_input_tokens = later.cache_read_input_tokens.or(self.cache_read_input_tokens);
        self.output_tokens = later.output_tokens.or(self.output_tokens);
    }

    /// The counts to bill. When the request asked for an hour's cache (`hour`), everything written counts as kept for an
    /// hour, except what the provider says it keeps for five minutes.
    fn usage(self, hour: bool) -> Usage {
        let written = self.cache_creation_input_tokens.unwrap_or(0);
        let minutes = self.cache_creation.map_or(0, |c| c.ephemeral_5m_input_tokens);
        Usage {
            input_tokens: self.input_tokens.unwrap_or(0),
            cached_input_tokens: self.cache_read_input_tokens.unwrap_or(0),
            cache_write_tokens: written,
            cache_write_hour_tokens: if hour { written.saturating_sub(minutes) } else { 0 },
            output_tokens: self.output_tokens.unwrap_or(0),
        }
    }
}

#[derive(Deserialize)]
#[serde(tag = "type", rename_all = "snake_case")]
enum ApiEvent {
    MessageStart { message: MessageStart },
    ContentBlockStart { content_block: ContentBlock },
    ContentBlockDelta { delta: Delta },
    MessageDelta {
        #[serde(default)]
        delta: MessageDeltaBody,
        #[serde(default)]
        usage: Option<DeltaUsage>,
    },
    MessageStop,
    ContentBlockStop,
    Ping,
    Error { error: ApiError },
    #[serde(other)]
    Other,
}

/// The last `message_delta`'s usage: with server-side fallback, `iterations` lists every attempt (all billed), while the
/// top-level counts are only the attempt that answered.
#[derive(Deserialize, Default)]
struct DeltaUsage {
    #[serde(flatten)]
    counts: ApiUsage,
    #[serde(default)]
    iterations: Vec<ApiIteration>,
}

/// One attempt in `usage.iterations`: its model and its counts.
#[derive(Deserialize)]
struct ApiIteration {
    #[serde(default)]
    model: Option<String>,
    #[serde(flatten)]
    counts: ApiUsage,
}

impl DeltaUsage {
    /// Each attempt's model and counts, when there were several (each is billed at its own model's price).
    fn attempts(&self, hour: bool) -> Option<Vec<(String, Usage)>> {
        (self.iterations.len() >= 2).then(|| self.iterations.iter().map(|i| (i.model.clone().unwrap_or_default(), i.counts.usage(hour))).collect())
    }

    /// Every attempt's counts added up when there were several, otherwise the counts as sent.
    fn billed(self) -> ApiUsage {
        if self.iterations.len() < 2 {
            return self.counts;
        }
        let sum = |field: fn(&ApiUsage) -> Option<u32>| Some(self.iterations.iter().map(|i| &i.counts).filter_map(field).fold(0u32, u32::saturating_add));
        ApiUsage {
            input_tokens: sum(|u| u.input_tokens),
            cache_creation_input_tokens: sum(|u| u.cache_creation_input_tokens),
            cache_creation: sum(|u| u.cache_creation.map(|c| c.ephemeral_5m_input_tokens)).map(|n| ApiCacheCreation { ephemeral_5m_input_tokens: n }),
            cache_read_input_tokens: sum(|u| u.cache_read_input_tokens),
            output_tokens: sum(|u| u.output_tokens),
        }
    }
}

#[derive(Deserialize)]
struct MessageStart {
    #[serde(default)]
    usage: Option<ApiUsage>,
}

#[derive(Deserialize)]
#[serde(tag = "type", rename_all = "snake_case")]
enum ContentBlock {
    Thinking,
    RedactedThinking,
    /// Server-side fallback: the model handed over to another (`to`), and why (`trigger`).
    Fallback {
        #[serde(default)]
        trigger: Option<FallbackTrigger>,
        #[serde(default)]
        to: Option<FallbackModel>,
    },
    #[serde(other)]
    Other,
}

#[derive(Deserialize)]
struct FallbackModel {
    #[serde(default)]
    model: Option<String>,
}

#[derive(Deserialize)]
struct FallbackTrigger {
    #[serde(rename = "type")]
    kind: String,
    #[serde(default)]
    category: Option<String>,
}

/// A refusal's category for the counts: lower-case letters, digits and underscores, at most 32 characters, as the
/// provider names them (`cyber`); anything else is `unspecified`.
pub fn refusal_category(category: Option<&str>) -> String {
    match category {
        Some(c) if !c.is_empty() && c.len() <= 32 && c.bytes().all(|b| b.is_ascii_lowercase() || b.is_ascii_digit() || b == b'_') => c.to_owned(),
        _ => "unspecified".to_owned(),
    }
}

#[derive(Deserialize)]
#[serde(tag = "type", rename_all = "snake_case")]
enum Delta {
    #[serde(rename = "text_delta")]
    Text { text: String },
    #[serde(rename = "thinking_delta")]
    Thinking,
    #[serde(rename = "signature_delta")]
    Signature,
    #[serde(other)]
    Other,
}

#[derive(Deserialize, Default)]
struct MessageDeltaBody {
    #[serde(default)]
    stop_reason: Option<String>,
}

#[derive(Deserialize)]
struct ApiError {
    #[serde(rename = "type", default)]
    kind: String,
}

fn error_of(kind: &str) -> ProviderError {
    match kind {
        "rate_limit_error" => ProviderError::RateLimited,
        "billing_error" => ProviderError::Resting(Refusal::NoCredit),
        "overloaded_error" | "api_error" => ProviderError::Unavailable,
        "authentication_error" | "permission_error" => ProviderError::NotConfigured(ProviderKind::Anthropic),
        "invalid_request_error" | "not_found_error" | "request_too_large" => ProviderError::Invalid,
        _ => ProviderError::Protocol,
    }
}

#[derive(Debug, Default)]
pub struct AnthropicDecoder {
    usage: ApiUsage,
    /// The request asked for an hour's cache: its writes are billed as such.
    hour: bool,
    refused: bool,
    /// A thinking block is open: a `ping` then means the model is still thinking.
    thinking: bool,
    /// With server-side fallback, each attempt's model and counts (sent at the end, so each is priced by its model).
    attempts: Option<Vec<(String, Usage)>>,
}

impl AnthropicDecoder {
    fn for_request(request: &CompletionRequest) -> Self {
        AnthropicDecoder { hour: caches_an_hour(&request.options), ..AnthropicDecoder::default() }
    }
}

impl Decoder for AnthropicDecoder {
    fn decode(&mut self, event: SseEvent) -> Decoded {
        let mut out = Decoded::default();
        let Ok(parsed) = serde_json::from_str::<ApiEvent>(&event.data) else {
            // `ping` and anything new without a body we know: skip it.
            return out;
        };
        match parsed {
            ApiEvent::MessageStart { message } => {
                self.usage.merge(message.usage.unwrap_or_default());
                // The input side is known now (cache read, cache write, the rest): an answer cancelled before its end
                // is charged with these numbers, its output estimated.
                out.items.push(Ok(StreamEvent::Usage(self.usage.usage(self.hour))));
            }
            ApiEvent::ContentBlockDelta { delta: Delta::Text { text } } => out.text(&text),
            // [Adaptive thinking] Thinking is never shown; it only tells the relay the model is working. With the
            // thinking display omitted there are no thinking deltas, only the block's start and its signature.
            ApiEvent::ContentBlockStart { content_block: ContentBlock::Thinking | ContentBlock::RedactedThinking } => {
                self.thinking = true;
                out.items.push(Ok(StreamEvent::Thinking));
            }
            ApiEvent::ContentBlockDelta { delta: Delta::Thinking | Delta::Signature } => out.items.push(Ok(StreamEvent::Thinking)),
            // A ping while a thinking block is open: the model is still thinking (other pings are no progress).
            ApiEvent::Ping if self.thinking => out.items.push(Ok(StreamEvent::Thinking)),
            ApiEvent::ContentBlockStop => self.thinking = false,
            ApiEvent::Ping => {}
            // The handoff to the fallback model: a second attempt, billed at its own model even when the answer is
            // cancelled before the final counts; a refusal's category is counted (numbers only).
            ApiEvent::ContentBlockStart { content_block: ContentBlock::Fallback { trigger, to } } => {
                if let Some(trigger) = trigger.filter(|t| t.kind == "refusal") {
                    out.items.push(Ok(StreamEvent::Refusal(refusal_category(trigger.category.as_deref()))));
                }
                out.items.push(Ok(StreamEvent::Handoff(to.and_then(|t| t.model).unwrap_or_default())));
            }
            ApiEvent::ContentBlockStart { content_block: ContentBlock::Other } | ApiEvent::ContentBlockDelta { delta: Delta::Other } | ApiEvent::Other => {}
            ApiEvent::MessageDelta { delta, usage } => {
                if let Some(attempts) = usage.as_ref().and_then(|u| u.attempts(self.hour)) {
                    self.attempts = Some(attempts);
                }
                self.usage.merge(usage.map(DeltaUsage::billed).unwrap_or_default());
                // [Handling stop reasons] The refusal is known here, one event before message_stop: fail the attempt
                // now, so a suggestion that already showed words is ended at once (contract 1.9.0-f).
                if delta.stop_reason.as_deref() == Some("refusal") {
                    self.refused = true;
                    out.fail(ProviderError::Declined);
                    out.finished = true;
                }
                if matches!(delta.stop_reason.as_deref(), Some("max_tokens" | "model_context_window_exceeded")) {
                    out.items.push(Ok(StreamEvent::Cut));
                }
            }
            ApiEvent::MessageStop => {
                if !self.refused {
                    out.items.push(Ok(StreamEvent::Usage(self.usage.usage(self.hour))));
                    if let Some(attempts) = self.attempts.take() {
                        out.items.push(Ok(StreamEvent::Attempts(attempts)));
                    }
                }
                out.finished = true;
            }
            ApiEvent::Error { error } => out.fail(error_of(&error.kind)),
        }
        out
    }
}

#[derive(Deserialize)]
struct WarmAnswer {
    #[serde(default)]
    usage: ApiUsage,
}

impl Provider for Anthropic {
    fn kind(&self) -> ProviderKind {
        ProviderKind::Anthropic
    }

    fn stream(&self, request: CompletionRequest) -> TokenStream {
        let Some(key) = self.keys.get(ProviderKind::Anthropic) else {
            return futures_util::stream::once(async { Err(ProviderError::NotConfigured(ProviderKind::Anthropic)) }).boxed();
        };
        let asked = match self.rest.begin() {
            Ok(asked) => asked,
            Err(error) => return futures_util::stream::once(async move { Err(error) }).boxed(),
        };
        let body = body(&request, false);
        let decoder = AnthropicDecoder::for_request(&request);
        let this = self.clone();
        let tap = self.tap.clone();
        let rest = self.rest.clone();
        let mut first = true;
        http::sse_stream(ProviderKind::Anthropic, self.retry, move || this.post(&key, &body), decoder, tap)
            .inspect(move |item| {
                if std::mem::take(&mut first) || matches!(item, Err(ProviderError::Resting(_))) {
                    rest.heard(asked, item.as_ref().err().copied());
                }
            })
            .boxed()
    }

    fn warm(&self, request: CompletionRequest) -> BoxFuture<'static, Result<Usage, ProviderError>> {
        let Some(key) = self.keys.get(ProviderKind::Anthropic) else {
            return async { Err(ProviderError::NotConfigured(ProviderKind::Anthropic)) }.boxed();
        };
        let asked = match self.rest.begin() {
            Ok(asked) => asked,
            Err(error) => return async move { Err(error) }.boxed(),
        };
        let body = body(&request, true);
        let hour = caches_an_hour(&request.options);
        let this = self.clone();
        async move {
            let sent = http::send(ProviderKind::Anthropic, this.retry, || this.post(&key, &body)).await;
            this.rest.heard(asked, sent.as_ref().err().copied());
            let response = sent?;
            let bytes = response.bytes().await.map_err(|_| ProviderError::Unavailable)?;
            let answer: WarmAnswer = serde_json::from_slice(&bytes).map_err(|_| ProviderError::Protocol)?;
            Ok(answer.usage.usage(hour))
        }
        .boxed()
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::config::RelayConfig;
    use crate::context::{CallContext, ContextBuilder, Task, Transcript};
    use crate::pack::Pack;
    use crate::provider::Purpose;

    fn request(model: &str) -> CompletionRequest {
        let config = RelayConfig::built_in();
        let pack = Pack::built_in();
        let transcript = Transcript::new(&config.context);
        let context = ContextBuilder { pack: &pack, config: &config.context }.build(
            &CallContext::default(),
            &transcript,
            Task::Answer { turn_id: Some("o-1"), text: "What is your notice period?", partial: false },
            crate::config::TranscriptScope::Full,
        );
        CompletionRequest {
            model: model.into(),
            context: Arc::new(context),
            max_output_tokens: 300,
            options: config.model(model).unwrap().options.clone(),
            purpose: Purpose::Answer,
            question: "What is your notice period?".into(),
            image: None,
        }
    }

    #[test]
    fn the_request_caches_the_fixed_prefix_and_turns_thinking_off_where_the_model_allows() {
        let haiku = body(&request("claude-haiku-5-5"), false);
        assert_eq!(haiku["stream"], true);
        assert_eq!(haiku["max_tokens"], 300);
        assert_eq!(haiku["thinking"], json!({"type": "disabled"}));
        assert_eq!(haiku["output_config"], json!({"effort": "low"}));
        assert!(haiku.get("temperature").is_none());
        let system = haiku["system"].as_array().unwrap();
        assert_eq!(system[0]["cache_control"], json!({"type": "ephemeral"}), "the rules are cached");
        let user = haiku["messages"][0]["content"].as_array().unwrap();
        assert!(user.last().unwrap()["text"].as_str().unwrap().contains("notice period"));
        let breakpoints = system.iter().chain(user).filter(|b| b.get("cache_control").is_some()).count();
        assert!((1..=4).contains(&breakpoints), "{breakpoints} breakpoints");

        assert_eq!(body(&request("claude-sonnet-5-5"), false)["thinking"], json!({"type": "between_tools"}));
        let opus = body(&request("claude-opus-5-5"), false);
        assert!(opus.get("thinking").is_none(), "Opus 5.5 can't turn thinking off");
        assert_eq!(opus["output_config"], json!({"effort": "low"}));
    }

    #[test]
    fn the_warm_up_sends_only_the_cached_prefix_and_asks_for_nothing() {
        let request = request("claude-haiku-5-5");
        let warm = body(&request, true);
        let full = body(&request, false);
        assert_eq!(warm["max_tokens"], 0);
        assert!(warm.get("stream").is_none());
        assert_eq!(warm["system"], full["system"], "the same bytes up to the breakpoint");
        let user = warm["messages"][0]["content"].as_array().unwrap();
        assert_eq!(user.last().unwrap()["text"], WARM_PLACEHOLDER);
    }

    #[test]
    fn no_request_carries_sampling_parameters_and_the_warm_up_matches_real_traffic() {
        for model in ["claude-haiku-5-5", "claude-sonnet-5-5", "claude-opus-5-5"] {
            let mut request = request(model);
            // Even settings that ask for them.
            request.options.insert("temperature".into(), toml::Value::Float(0.2));
            request.options.insert("top_p".into(), toml::Value::Float(0.9));
            request.options.insert("top_k".into(), toml::Value::Integer(40));
            let full = body(&request, false);
            let warm = body(&request, true);
            for (name, sent) in [("request", &full), ("warm-up", &warm)] {
                for key in ["temperature", "top_p", "top_k"] {
                    assert!(sent.get(key).is_none(), "{model} {name} sends {key}");
                }
                assert!(sent.get("cache_control").is_none(), "{model} {name}: explicit breakpoints only");
                assert_eq!(sent["output_config"], json!({"effort": "low"}), "{model} {name}: effort set explicitly");
            }
            assert!(warm.get("stream").is_none(), "{model}: max_tokens 0 is invalid with stream");
            assert_eq!(warm["max_tokens"], 0);
            assert_eq!(warm.get("thinking"), full.get("thinking"), "{model}: the warm-up sends the same thinking");
            // The cached prefix is byte-identical: the system blocks, and the last block of the warm-up's shared part
            // carries the breakpoint.
            assert_eq!(warm["system"], full["system"]);
            let marked: Vec<&Value> = warm["system"].as_array().unwrap().iter().filter(|b| b.get("cache_control").is_some()).collect();
            assert!(!marked.is_empty());
            assert_eq!(warm["system"].as_array().unwrap().last().unwrap()["cache_control"], json!({"type": "ephemeral"}));
        }
        let sonnet = body(&request("claude-sonnet-5-5"), false);
        assert_eq!(sonnet["thinking"], json!({"type": "between_tools"}), "no other field with between_tools");
    }

    #[test]
    fn a_picture_goes_first_in_the_user_turn_and_never_in_the_warm_up() {
        let mut request = request("claude-sonnet-5-5");
        request.purpose = Purpose::ScreenHelp;
        request.image = Some(Arc::new(crate::provider::ImageInput { media_type: "image/png", base64: "iVBORw0KGgo=".into() }));
        let full = body(&request, false);
        let user = full["messages"][0]["content"].as_array().unwrap();
        assert_eq!(user[0], json!({"type": "image", "source": {"type": "base64", "media_type": "image/png", "data": "iVBORw0KGgo="}}));
        assert!(user.last().unwrap()["text"].as_str().unwrap().contains("notice period"), "the question follows the picture");
        assert_eq!(user.iter().filter(|b| b["type"] == "image").count(), 1);
        let warm = body(&request, true);
        let warm_user = warm["messages"][0]["content"].as_array().unwrap();
        assert!(warm_user.iter().all(|b| b["type"] == "text"), "no picture in a warm-up");
        assert!(!format!("{request:?}").contains("iVBORw0KGgo"), "Debug shows the size only");
    }

    #[test]
    fn the_now_block_is_a_system_message_after_the_question_and_go_deeper_asks_for_server_side_fallback() {
        let mut request = request("claude-haiku-5-5");
        let plain = body(&request, false);
        let messages = plain["messages"].as_array().unwrap();
        assert_eq!(messages.len(), 2);
        assert_eq!(messages[0]["role"], "user");
        assert!(messages[0]["content"].as_array().unwrap().last().unwrap()["text"].as_str().unwrap().contains("notice period"), "the question ends the user turn");
        assert_eq!(messages[1]["role"], "system");
        assert!(messages[1]["content"][0]["text"].as_str().unwrap().contains("<now>"));
        assert!(!messages[0].to_string().contains("<now>"), "the now block only once");
        let warm = body(&request, true);
        assert_eq!(warm["messages"].as_array().unwrap().len(), 1, "no Now block in a warm-up");

        request.options.insert("fallbacks".into(), toml::Value::String("default".into()));
        request.options.insert("cache_ttl".into(), toml::Value::String("1h".into()));
        request.options.insert("thinking".into(), toml::Value::String("adaptive".into()));
        let deeper = body(&request, false);
        assert_eq!(deeper["fallbacks"], "default");
        assert_eq!(deeper["thinking"], json!({"type": "adaptive"}));
        assert!(deeper.get("cache_ttl").is_none(), "a route setting, not a field");
        assert_eq!(deeper["system"][0]["cache_control"], json!({"type": "ephemeral", "ttl": "1h"}));
        let anthropic = Anthropic::new("http://localhost", Arc::default(), super::super::http::client(), Retry::default());
        let built = anthropic.post(&crate::config::Secret::new("k"), &deeper).build().unwrap();
        assert_eq!(built.headers()["anthropic-beta"], FALLBACK_BETA);
        let built = anthropic.post(&crate::config::Secret::new("k"), &plain).build().unwrap();
        assert!(built.headers().get("anthropic-beta").is_none());
    }

    #[test]
    fn a_fallback_on_the_same_stream_continues_and_every_attempt_is_billed() {
        let mut decoder = AnthropicDecoder::default();
        let event = |data: &str| SseEvent { event: None, data: data.into() };
        decoder.decode(event(r#"{"type":"message_start","message":{"usage":{"input_tokens":100,"output_tokens":1}}}"#));
        let first = decoder.decode(event(r#"{"type":"content_block_delta","index":0,"delta":{"type":"text_delta","text":"Partial "}}"#));
        assert_eq!(first.items, vec![Ok(StreamEvent::Text("Partial ".into()))]);
        let marker = decoder.decode(event(
            r#"{"type":"content_block_start","index":1,"content_block":{"type":"fallback","from":{"model":"claude-sonnet-5-5"},"to":{"model":"claude-opus-4-8"},"trigger":{"type":"refusal","category":"cyber"}}}"#,
        ));
        assert_eq!(
            marker.items,
            vec![Ok(StreamEvent::Refusal("cyber".into())), Ok(StreamEvent::Handoff("claude-opus-4-8".into()))],
            "the handoff is no error: counted, and the next attempt's model named for its bill"
        );
        assert!(!marker.finished);
        assert_eq!(refusal_category(Some("Self Harm!")), "unspecified", "only the provider's plain codes");
        let more = decoder.decode(event(r#"{"type":"content_block_delta","index":2,"delta":{"type":"text_delta","text":"and the rest."}}"#));
        assert_eq!(more.items, vec![Ok(StreamEvent::Text("and the rest.".into()))]);
        decoder.decode(event(
            r#"{"type":"message_delta","delta":{"stop_reason":"end_turn"},"usage":{"input_tokens":90,"output_tokens":20,"iterations":[{"type":"message","model":"claude-sonnet-5-5","input_tokens":100,"output_tokens":5},{"type":"fallback_message","model":"claude-opus-4-8","input_tokens":90,"output_tokens":20}]}}"#,
        ));
        let stop = decoder.decode(event(r#"{"type":"message_stop"}"#));
        let usage = |input_tokens, output_tokens| Usage { input_tokens, output_tokens, ..Usage::default() };
        assert_eq!(
            stop.items,
            vec![
                Ok(StreamEvent::Usage(usage(190, 25))),
                Ok(StreamEvent::Attempts(vec![("claude-sonnet-5-5".into(), usage(100, 5)), ("claude-opus-4-8".into(), usage(90, 20))])),
            ],
            "the total, then each attempt with its model, to be priced by it"
        );
    }

    #[test]
    fn what_is_written_for_an_hour_is_counted_apart() {
        let event = |data: &str| SseEvent { event: None, data: data.into() };
        let counted = |hour: bool, data: &[&str]| {
            let mut request = request("claude-sonnet-5-5");
            if hour {
                request.options.insert("cache_ttl".into(), toml::Value::String("1h".into()));
            }
            let mut decoder = AnthropicDecoder::for_request(&request);
            data.iter().flat_map(|d| decoder.decode(event(d)).items).map(Result::unwrap).collect::<Vec<_>>()
        };
        let usage = |written, hour| Usage { input_tokens: 40, cache_write_tokens: written, cache_write_hour_tokens: hour, ..Usage::default() };
        // The provider tells the two apart at the start of the stream; the last event repeats only the sum.
        let split = r#"{"type":"message_start","message":{"usage":{"input_tokens":40,"cache_creation_input_tokens":5000,"cache_creation":{"ephemeral_5m_input_tokens":1000,"ephemeral_1h_input_tokens":4000},"output_tokens":0}}}"#;
        let end = r#"{"type":"message_delta","delta":{"stop_reason":"end_turn"},"usage":{"cache_creation_input_tokens":5000,"output_tokens":0}}"#;
        let stop = r#"{"type":"message_stop"}"#;
        assert_eq!(counted(true, &[split, end, stop]), vec![StreamEvent::Usage(usage(5000, 4000)); 2]);
        // It says nothing: all of it counts as asked for.
        let plain = r#"{"type":"message_start","message":{"usage":{"input_tokens":40,"cache_creation_input_tokens":5000,"output_tokens":0}}}"#;
        assert_eq!(counted(true, &[plain]), vec![StreamEvent::Usage(usage(5000, 5000))]);
        assert_eq!(counted(false, &[plain]), vec![StreamEvent::Usage(usage(5000, 0))], "five minutes were asked for");
        // With the server-side fallback each attempt has its own counts, and the sum is theirs.
        let two = r#"{"type":"message_delta","delta":{"stop_reason":"end_turn"},"usage":{"output_tokens":0,"iterations":[{"type":"message","model":"claude-sonnet-5-5","input_tokens":40,"cache_creation_input_tokens":5000,"cache_creation":{"ephemeral_5m_input_tokens":1000,"ephemeral_1h_input_tokens":4000}},{"type":"fallback_message","model":"claude-opus-4-8","input_tokens":40,"cache_creation_input_tokens":5000}]}}"#;
        assert_eq!(
            counted(true, &[split, two, stop])[1..],
            [
                StreamEvent::Usage(Usage { input_tokens: 80, ..usage(10_000, 9000) }),
                StreamEvent::Attempts(vec![("claude-sonnet-5-5".into(), usage(5000, 4000)), ("claude-opus-4-8".into(), usage(5000, 5000))]),
            ]
        );
    }

    #[test]
    fn events_become_text_usage_and_errors() {
        let mut decoder = AnthropicDecoder::default();
        let event = |data: &str| SseEvent { event: None, data: data.into() };
        let start = decoder.decode(event(
            r#"{"type":"message_start","message":{"usage":{"input_tokens":40,"cache_read_input_tokens":2000,"cache_creation_input_tokens":0,"output_tokens":1}}}"#,
        ));
        assert_eq!(
            start.items,
            vec![Ok(StreamEvent::Usage(Usage { input_tokens: 40, cached_input_tokens: 2000, output_tokens: 1, ..Usage::default() }))],
            "the input side at once, for an answer cancelled before its end"
        );
        let text = decoder.decode(event(r#"{"type":"content_block_delta","index":0,"delta":{"type":"text_delta","text":"Yes"}}"#));
        assert_eq!(text.items, vec![Ok(StreamEvent::Text("Yes".into()))]);
        let thinking = decoder.decode(event(r#"{"type":"content_block_delta","index":0,"delta":{"type":"thinking_delta","thinking":"…"}}"#));
        assert_eq!(thinking.items, vec![Ok(StreamEvent::Thinking)], "a keep-alive, never words");
        // With the thinking display omitted, only the block's start and its signature come.
        for omitted in [
            r#"{"type":"content_block_start","index":0,"content_block":{"type":"thinking","thinking":"","signature":""}}"#,
            r#"{"type":"content_block_start","index":0,"content_block":{"type":"redacted_thinking","data":"x"}}"#,
            r#"{"type":"content_block_delta","index":0,"delta":{"type":"signature_delta","signature":"c2ln"}}"#,
        ] {
            assert_eq!(decoder.decode(event(omitted)).items, vec![Ok(StreamEvent::Thinking)], "{omitted}");
        }
        // A ping while the thinking block is open keeps the wait alive; once it closed, a ping is nothing.
        assert_eq!(decoder.decode(event(r#"{"type":"ping"}"#)).items, vec![Ok(StreamEvent::Thinking)]);
        assert!(decoder.decode(event(r#"{"type":"content_block_stop","index":0}"#)).items.is_empty());
        assert!(decoder.decode(event(r#"{"type":"ping"}"#)).items.is_empty(), "a ping outside thinking is no progress");
        let text_start = decoder.decode(event(r#"{"type":"content_block_start","index":1,"content_block":{"type":"text","text":""}}"#));
        assert!(text_start.items.is_empty());
        decoder.decode(event(r#"{"type":"message_delta","delta":{"stop_reason":"end_turn"},"usage":{"output_tokens":12}}"#));
        let stop = decoder.decode(event(r#"{"type":"message_stop"}"#));
        assert!(stop.finished);
        assert_eq!(
            stop.items,
            vec![Ok(StreamEvent::Usage(Usage { input_tokens: 40, cached_input_tokens: 2000, output_tokens: 12, ..Usage::default() }))]
        );

        let mut refused = AnthropicDecoder::default();
        let at_delta = refused.decode(event(r#"{"type":"message_delta","delta":{"stop_reason":"refusal"},"usage":{"output_tokens":0}}"#));
        assert_eq!(at_delta.items, vec![Err(ProviderError::Declined)], "the refusal fails the attempt at once");
        assert!(refused.decode(event(r#"{"type":"message_stop"}"#)).items.is_empty());
        let overloaded = AnthropicDecoder::default().decode(event(r#"{"type":"error","error":{"type":"overloaded_error","message":"Overloaded"}}"#));
        assert_eq!(overloaded.items, vec![Err(ProviderError::Unavailable)]);
    }
}
