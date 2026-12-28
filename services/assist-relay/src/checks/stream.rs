//! One question to the company, whose answer comes in pieces. Its first piece says what the company has read, so also a question that nobody
//! needs any more is paid with the company's own counts, and not with the most that it could have cost.

use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};

use axum::body::Bytes;
use reqwest::header::{CONTENT_TYPE, HeaderValue};
use serde_json::Value;

use super::used::{Sent, WhyNot};
use crate::domain::ProviderKind;
use crate::provider::anthropic::API_VERSION;
use crate::provider::http::{self, SseParser};
use crate::provider::{ProviderError, Usage};

/// The company never shows what the model thinks, and it is paid like everything else that it writes. With this word it says about how
/// much that is (its page "Thinking blocks", read on 2026-12-25).
const TELLS_THOUGHTS: &str = "thinking-token-count-2026-05-13";
/// When a question is stopped, so much more may have been written than what came here.
const ON_ITS_WAY: u32 = 100;
/// No answer that anybody can use is longer, and none has more bytes.
const MOST_TEXT: usize = 4_000;
const MOST_BYTES: usize = 512 * 1024;

/// Whether [`Sent`] knows what the question has cost until now, also when nobody sees its end: the company has said what it read, and when it
/// thinks, about how much. Closed at another moment, a question is paid with the most that it can cost.
#[derive(Debug, Clone, Default)]
pub(super) struct Priced(Arc<AtomicBool>);

impl Priced {
    pub fn is_true(&self) -> bool {
        self.0.load(Ordering::Relaxed)
    }
}

/// How a question ended.
pub(super) struct Came {
    /// All of the answer.
    pub text: Result<String, WhyNot>,
    /// The company's own counts. `None`: nobody knows how far it came.
    pub used: Option<Usage>,
}

/// Sends a question that asks for a stream, and reads its answer to the end. `sent` learns on the way what it has cost so far.
pub(super) async fn ask(http: &reqwest::Client, url: &str, key: HeaderValue, body: Bytes, most_tokens: u32, sent: &mut Sent, priced: &Priced) -> Came {
    let mut stream = Stream { most_tokens, ..Stream::default() };
    let read = read(http, url, key, body, &mut stream, sent, priced).await;
    let used = stream.used();
    match read {
        Ok(()) => Came { text: stream.end(), used },
        Err((why, true)) => Came { text: Err(why), used: Some(Usage::default()) },
        Err((why, false)) => Came { text: Err(why), used },
    }
}

/// An error says whether the company has done nothing at all.
async fn read(http: &reqwest::Client, url: &str, key: HeaderValue, body: Bytes, stream: &mut Stream, sent: &mut Sent, priced: &Priced) -> Result<(), (WhyNot, bool)> {
    let post = http.post(url).header("x-api-key", key).header("anthropic-version", API_VERSION);
    let post = post.header("anthropic-beta", TELLS_THOUGHTS).header(CONTENT_TYPE, "application/json");
    let mut response = post.body(body).send().await.map_err(|error| {
        // Without a connection nothing left. When the line broke later, nobody knows how far the company came.
        (WhyNot::Down, error.is_connect())
    })?;
    if !response.status().is_success() {
        let error = http::status_error(ProviderKind::Anthropic, response.status());
        // It did not take the request, so it did nothing. One that is down does not say how far it came.
        return Err((WhyNot::from(error), error != ProviderError::Unavailable));
    }
    let (mut parser, mut bytes) = (SseParser::default(), 0);
    while !stream.is_over {
        let part = response.chunk().await.ok().flatten().ok_or((WhyNot::Down, false))?;
        bytes += part.len();
        if bytes > MOST_BYTES {
            return Err((WhyNot::Unreadable, false));
        }
        for event in parser.push(&part).iter().filter(|event| !event.data.is_empty()) {
            let read = stream.event(&event.data);
            if let Some(used) = stream.so_far() {
                sent.so_far(used);
                let is_priced = stream.is_priced();
                if !priced.0.swap(is_priced, Ordering::Relaxed) && is_priced {
                    // Whoever waited only for this lets it go here, before the next event of the same piece says that it thinks and not yet how much.
                    tokio::task::yield_now().await;
                }
            }
            read.map_err(|why| (why, false))?;
            if !stream.text.is_empty() {
                sent.first();
            }
        }
    }
    Ok(())
}

/// The answer while it comes in. Events and fields that nobody knows are passed over: the company adds new ones.
#[derive(Default)]
struct Stream {
    /// The answer may have so many.
    most_tokens: u32,
    text: String,
    stop_reason: Option<String>,
    usage: Usage,
    /// The company has said what it read.
    is_begun: bool,
    /// It thinks before it writes, or has done so.
    thinks: bool,
    /// So many tokens long, by its own estimate.
    thought: u32,
    /// The counts of the answer came too, so the bill is known.
    is_counted: bool,
    is_over: bool,
}

impl Stream {
    fn event(&mut self, data: &str) -> Result<(), WhyNot> {
        let event: Value = serde_json::from_str(data).map_err(|_| WhyNot::Unreadable)?;
        match event["type"].as_str().unwrap_or_default() {
            "message_start" => {
                self.count(&event["message"]["usage"]);
                self.is_begun = event["message"]["usage"]["input_tokens"].is_u64();
            }
            "content_block_start" if event["content_block"]["type"] == "text" => self.push(&event["content_block"]["text"])?,
            // What it thinks. Its text stays empty.
            "content_block_start" => self.thinks = true,
            "content_block_delta" if event["delta"]["type"] == "text_delta" => self.push(&event["delta"]["text"])?,
            "content_block_delta" => {
                // Each one says what came on top of the one before, or nothing.
                let more = event["delta"]["estimated_tokens"].as_u64().unwrap_or_default();
                self.thought = self.thought.saturating_add(u32::try_from(more).unwrap_or(u32::MAX));
            }
            "message_delta" => {
                self.stop_reason = event["delta"]["stop_reason"].as_str().map(str::to_owned);
                self.count(&event["usage"]);
                self.is_counted = event["usage"]["output_tokens"].is_u64();
            }
            "message_stop" => self.is_over = true,
            "error" => return Err(if event["error"]["type"] == "rate_limit_error" { WhyNot::Busy } else { WhyNot::Down }),
            _ => {}
        }
        Ok(())
    }

    fn push(&mut self, text: &Value) -> Result<(), WhyNot> {
        self.text.push_str(text.as_str().unwrap_or_default());
        if self.text.len() > MOST_TEXT { Err(WhyNot::Unreadable) } else { Ok(()) }
    }

    /// Every count is the sum so far, never what came on top.
    fn count(&mut self, usage: &Value) {
        let read = |name: &str, old: u32| usage[name].as_u64().map_or(old, |new| u32::try_from(new).unwrap_or(u32::MAX));
        self.usage = Usage {
            input_tokens: read("input_tokens", self.usage.input_tokens),
            cached_input_tokens: read("cache_read_input_tokens", self.usage.cached_input_tokens),
            cache_write_tokens: read("cache_creation_input_tokens", self.usage.cache_write_tokens),
            // The question asks for a cache of five minutes, so nothing is kept for an hour.
            cache_write_hour_tokens: 0,
            output_tokens: read("output_tokens", self.usage.output_tokens),
        };
    }

    /// The company's own bill. `None`: the answer is not counted yet.
    fn used(&self) -> Option<Usage> {
        self.is_counted.then_some(self.usage)
    }

    fn is_priced(&self) -> bool {
        self.is_begun && (!self.thinks || self.thought > 0)
    }

    /// What is known when nobody sees its end: what the company said that it read, what came of the answer, one token for every two
    /// letters, and a little that was on its way. `None`: it has not begun.
    fn so_far(&self) -> Option<Usage> {
        let written = u32::try_from(self.text.chars().count().div_ceil(2)).unwrap_or(u32::MAX);
        let output = match (self.thinks, self.thought) {
            // Nobody has said how much it thought: it can be everything.
            (true, 0) => self.most_tokens,
            (_, thought) => thought.saturating_add(written).saturating_add(ON_ITS_WAY).min(self.most_tokens),
        };
        self.is_begun.then(|| Usage { output_tokens: output.max(self.usage.output_tokens), ..self.usage })
    }

    fn end(self) -> Result<String, WhyNot> {
        match self.stop_reason.as_deref() {
            Some("end_turn") => Ok(self.text),
            Some("refusal") => Err(WhyNot::Refused),
            // Cut off, or a reason that we do not know.
            _ => Err(WhyNot::Unreadable),
        }
    }
}

#[cfg(test)]
mod tests {
    use serde_json::json;

    use super::*;

    const MOST_TOKENS: u32 = 1_000;

    /// The company counts the answer at its end only, and every count is the sum so far.
    #[test]
    fn what_it_used_is_known_when_the_answer_is_counted() {
        let mut stream = Stream { most_tokens: MOST_TOKENS, ..Stream::default() };
        let usage = json!({"input_tokens": 100, "cache_read_input_tokens": 1_000, "output_tokens": 1, "speed": "fast"});
        stream.event(&json!({"type": "message_start", "message": {"usage": usage}}).to_string()).expect("it goes on");
        assert_eq!(stream.used(), None, "the answer is not there yet");
        stream.event(&json!({"type": "message_delta", "delta": {"stop_reason": "end_turn"}, "usage": {"output_tokens": 50}}).to_string()).expect("it goes on");
        assert!(!stream.is_over);
        assert_eq!(stream.used(), Some(Usage { input_tokens: 100, cached_input_tokens: 1_000, cache_write_tokens: 0, cache_write_hour_tokens: 0, output_tokens: 50 }));
    }

    /// Nobody sees the end of a question that is stopped. What the company said until then is known, and the rest is never counted too low.
    #[test]
    fn what_is_known_of_a_stopped_question() {
        let tells = |stream: &mut Stream, event: Value| {
            stream.event(&event.to_string()).expect("it goes on");
            stream.so_far().map(|used| used.output_tokens)
        };
        let thinks = |tokens: Value| json!({"type": "content_block_delta", "index": 0, "delta": {"type": "thinking_delta", "thinking": "", "estimated_tokens": tokens}});
        let mut stream = Stream { most_tokens: MOST_TOKENS, ..Stream::default() };
        assert_eq!(tells(&mut stream, json!({"type": "ping"})), None, "it has not begun");
        let usage = json!({"input_tokens": 100, "cache_read_input_tokens": 1_000, "output_tokens": 1});
        assert_eq!(tells(&mut stream, json!({"type": "message_start", "message": {"usage": usage}})), Some(ON_ITS_WAY));
        assert_eq!(tells(&mut stream, json!({"type": "content_block_start", "index": 0, "content_block": {"type": "thinking", "thinking": ""}})), Some(MOST_TOKENS));
        assert_eq!(tells(&mut stream, thinks(Value::Null)), Some(MOST_TOKENS), "nobody knows how much it has thought");
        assert_eq!(tells(&mut stream, thinks(json!(150))), Some(150 + ON_ITS_WAY));
        assert_eq!(tells(&mut stream, thinks(json!(60))), Some(210 + ON_ITS_WAY), "each one comes on top");
        assert_eq!(tells(&mut stream, json!({"type": "content_block_start", "index": 1, "content_block": {"type": "text", "text": ""}})), Some(210 + ON_ITS_WAY));
        assert_eq!(tells(&mut stream, json!({"type": "content_block_delta", "index": 1, "delta": {"type": "text_delta", "text": "Fünf."}})), Some(213 + ON_ITS_WAY));
        assert_eq!(tells(&mut stream, thinks(json!(5_000))), Some(MOST_TOKENS), "it may not write more");
        assert_eq!(stream.so_far().map(|used| (used.input_tokens, used.cached_input_tokens, used.cache_write_tokens)), Some((100, 1_000, 0)), "what it read is no guess");
        assert_eq!(stream.used(), None, "and all of it is no bill");
    }
}
