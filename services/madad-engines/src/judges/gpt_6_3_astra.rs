//! OpenAI GPT-6.3 Astra as a judge: one call to the Responses API for one question, with the clip inside it.
//!
//! Read on 25 Dec 2026: <https://developers.openai.com/api/docs/guides/audio-understanding.md>,
//! <https://developers.openai.com/api/docs/models/gpt-6.3-astra.md>,
//! <https://developers.openai.com/api/reference/resources/responses/methods/create.md> (every field used here),
//! <https://developers.openai.com/api/docs/guides/structured-outputs.md>,
//! <https://developers.openai.com/api/docs/guides/reasoning.md>,
//! <https://developers.openai.com/api/docs/guides/your-data.md>,
//! <https://developers.openai.com/api/docs/guides/data-residency.md> and
//! <https://developers.openai.com/api/docs/pricing.md>.
//!
//! - `store: false` in every request: left out, it means true, and the answer is kept for at least 30 days. The logs
//!   that look for abuse are kept for up to 30 days either way, unless OpenAI has approved the account for less.
//! - The only model of this API that hears. `low` is the least reasoning it takes; without a level it is `medium`.
//!   Reasoning is billed as output and counts toward `max_output_tokens`. For a start the guide would leave 25,000 for it;
//!   a test bench has to show how often our limit cuts an answer off.
//! - The hosts `us` and `eu` are for a project that was made for that region, and cost 10% more.
//! - The pages do not show the answer's schema together with sound: not confirmed, and neither is how well it hears
//!   Arabic and Urdu (no list of languages), how long an answer takes, or a shortest clip.
//! - Not confirmed: whether `usage` counts the sound as it is billed (20 tokens a second) or as it fills the context
//!   (10 a second). If it is the second, a question costs 80 millionths of a dollar more for each second of the clip.

use std::sync::Arc;

use serde::Deserialize;
use serde_json::json;

use crate::engine::Pending;
use crate::error::EngineError;
use crate::http::{Auth, Http};
use crate::info::{Build, Info, Kind, Region, Setup};
use crate::judge::{JudgeDriver, JudgeReply, MAX_OUTPUT_TOKENS, Question, answer_schema};
use crate::price::{Price, Rate};
use crate::privacy::{Deletes, Keeps, Privacy};
use crate::quota::Quota;
use crate::terms::TermRules;

pub static INFO: Info = Info {
    id: "gpt-6.3-astra",
    kind: Kind::Judge,
    vendor: "OpenAI",
    privacy: Privacy { keeps: Some(Keeps::Days(30)), trains: Some(false), deletes: Some(Deletes::Nothing), on_our_page: false },
    trains_unless_opted_out: false,
    quota: Quota { a_minute: Some(5_000), ..Quota::UNKNOWN },
    previews: &[],
    family: "openai",
    models: &["gpt-6.3-astra"],
    regions: &[
        Region { name: "global", base: "https://api.openai.com" },
        Region { name: "us", base: "https://us.api.openai.com" },
        Region { name: "eu", base: "https://eu.api.openai.com" },
    ],
    // The vendor names no list of languages; more codes follow when a test bench has heard them.
    languages: &["ar", "en", "ur"],
    options: &[
        ("store", "false"),
        ("reasoning.effort", "low"),
        ("max_output_tokens", "2048"),
        ("text.format", "json_schema"),
        ("input_audio", "data:audio/wav;base64"),
    ],
    key_env: "OPENAI_API_KEY",
    auth: Auth { header: "authorization", prefix: "Bearer " },
    terms: TermRules::NONE,
    min_ms: 0,
    max_ms: 20 * 60 * 1000,
    keeps_copy: false,
    price: Price {
        rate: Rate::Tokens { input_per_million: 8_000_000, output_per_million: 40_000_000, sound_per_second: 20 },
        note: "10% more in the regions us and eu, which the cost leaves out",
        page: "https://developers.openai.com/api/docs/pricing.md",
        read_on: "2026-12-25",
    },
    build: Build::Judge(|setup| Arc::new(Gpt63Astra::new(setup))),
};

struct Gpt63Astra {
    http: Http,
    model: &'static str,
}

impl Gpt63Astra {
    fn new(Setup { http, model }: Setup) -> Self {
        Gpt63Astra { http, model }
    }
}

#[derive(Deserialize)]
struct Response {
    status: String,
    output: Vec<Item>,
    usage: Option<Usage>,
}

/// A message, or the reasoning before it.
#[derive(Deserialize)]
struct Item {
    #[serde(rename = "type")]
    kind: String,
    status: Option<String>,
    /// `commentary` is what the model says on the way to its answer.
    phase: Option<String>,
    content: Option<Vec<Part>>,
}

#[derive(Deserialize)]
struct Part {
    #[serde(rename = "type")]
    kind: String,
    text: Option<String>,
}

#[derive(Deserialize)]
struct Usage {
    input_tokens: Option<u64>,
    /// With the reasoning.
    output_tokens: Option<u64>,
}

/// What the model wrote as its answer. An empty text, which is no vote, when a message is cut off or holds a refusal.
fn written(output: &[Item]) -> String {
    let mut text = String::new();
    for message in output.iter().filter(|item| item.kind == "message") {
        if message.status.as_deref().is_some_and(|status| status != "completed") {
            return String::new();
        }
        let commentary = message.phase.as_deref() == Some("commentary");
        for part in message.content.iter().flatten() {
            match &part.text {
                Some(_) if part.kind == "output_text" && commentary => {}
                Some(words) if part.kind == "output_text" => text.push_str(words),
                _ => return String::new(),
            }
        }
    }
    text
}

impl JudgeDriver for Gpt63Astra {
    fn answer(&self, question: Question) -> Pending<'_, Result<JudgeReply, EngineError>> {
        Box::pin(async move {
            let body = json!({
                "model": self.model,
                "store": false,
                "input": [{"role": "user", "content": [
                    {"type": "input_audio", "audio_url": format!("data:audio/wav;base64,{}", question.clip.wav_base64())},
                    {"type": "input_text", "text": question.instruction},
                ]}],
                "reasoning": {"effort": "low"},
                "max_output_tokens": MAX_OUTPUT_TOKENS,
                "text": {"format": {"type": "json_schema", "name": "heard", "strict": true, "schema": answer_schema()}},
            });
            let response: Response = self.http.json(self.http.post_json("/v1/responses", &body)).await?;
            let text = match response.status.as_str() {
                "completed" => written(&response.output),
                // Cut off, or stopped by a filter: what is there may look like an answer and is none.
                "incomplete" => String::new(),
                // It failed at the vendor, or is not done.
                _ => return Err(EngineError::BadAnswer),
            };
            let (input_tokens, output_tokens) = response.usage.map_or((None, None), |usage| (usage.input_tokens, usage.output_tokens));
            Ok(JudgeReply { text, input_tokens, output_tokens })
        })
    }
}
