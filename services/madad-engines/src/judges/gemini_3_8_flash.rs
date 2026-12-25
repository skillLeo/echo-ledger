//! Google Gemini 3.8 Flash as a judge: one `generateContent` call for one question, with the clip inside it.
//!
//! Read on 25 Dec 2026: <https://aistudio.google.com/docs/models/gemini-3.8-flash>,
//! <https://aistudio.google.com/docs/whats-new-gemini-3.8?generate-content=true>,
//! <https://aistudio.google.com/api-reference/generate-content/generate-content> (every field used here),
//! <https://aistudio.google.com/api-reference/generate-content> (the answer and its finish reasons),
//! <https://aistudio.google.com/docs/structured-output?generate-content=true>,
//! <https://aistudio.google.com/docs/thinking?generate-content=true>,
//! <https://aistudio.google.com/docs/audio?generate-content=true>,
//! <https://aistudio.google.com/docs/logs-datasets?generate-content=true> (`store`),
//! <https://aistudio.google.com/docs/usage-policies> and <https://aistudio.google.com/docs/pricing>.
//!
//! - `store: false` in every request. Without it, a project made on or after 26 Oct 2026 stores each request and answer
//!   in its own logs, for 55 days as a rule. The request counts more than the project's setting.
//! - Google still keeps questions and answers for 55 days to look for abuse, whatever the request says. Paid projects
//!   only: it may use what a free one sends.
//! - `low` is the least thinking it takes: `minimal` is an error, and without a level it is `medium`, which is slower.
//!   Thinking is billed as output and counts toward `maxOutputTokens`.
//! - `temperature` is no longer read by this model, so it is not sent.
//! - The page allows 20 MB for a whole request (the page on files says 100 MB): 7 minutes of sound as base64 fit.
//! - Not confirmed on the vendor's pages: how well it hears Arabic and Urdu (no list of languages), how long an answer
//!   takes, and a shortest clip. A REST example with the sound inside the request is not shown, only the field.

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
    id: "gemini-3.8-flash",
    kind: Kind::Judge,
    vendor: "Google",
    // It trains on what it gets until billing is on. Our privacy page does not name the 55 days yet.
    privacy: Privacy { keeps: Some(Keeps::Days(55)), trains: Some(false), deletes: Some(Deletes::Nothing), on_our_page: false },
    trains_unless_opted_out: true,
    quota: Quota::UNKNOWN,
    previews: &[],
    family: "google",
    models: &["gemini-3.8-flash"],
    regions: &[
        Region { name: "global", base: "https://generativelanguage.googleapis.com" },
    ],
    // The vendor names no list of languages; more codes follow when a test bench has heard them.
    languages: &["ar", "en", "ur"],
    options: &[
        ("store", "false"),
        ("thinkingLevel", "low"),
        ("maxOutputTokens", "2048"),
        ("responseFormat", "APPLICATION_JSON"),
        ("inlineData", "audio/wav"),
    ],
    key_env: "GEMINI_API_KEY",
    auth: Auth { header: "x-goog-api-key", prefix: "" },
    terms: TermRules::NONE,
    min_ms: 0,
    max_ms: 7 * 60 * 1000,
    keeps_copy: false,
    price: Price {
        rate: Rate::Tokens { input_per_million: 1_500_000, output_per_million: 7_500_000, sound_per_second: 32 },
        note: "the price from 1 Jan 2027; half of it until then",
        page: "https://aistudio.google.com/docs/pricing",
        read_on: "2026-12-25",
    },
    build: Build::Judge(|setup| Arc::new(Gemini38Flash::new(setup))),
};

struct Gemini38Flash {
    http: Http,
    model: &'static str,
}

impl Gemini38Flash {
    fn new(Setup { http, model }: Setup) -> Self {
        Gemini38Flash { http, model }
    }
}

#[derive(Deserialize)]
#[serde(rename_all = "camelCase")]
struct Generated {
    candidates: Option<Vec<Candidate>>,
    prompt_feedback: Option<PromptFeedback>,
    usage_metadata: Option<Usage>,
}

#[derive(Deserialize)]
#[serde(rename_all = "camelCase")]
struct Candidate {
    content: Option<Content>,
    finish_reason: Option<String>,
}

#[derive(Deserialize)]
struct Content {
    parts: Option<Vec<Part>>,
}

#[derive(Deserialize)]
struct Part {
    text: Option<String>,
    /// A summary of the model's thinking, not its answer.
    thought: Option<bool>,
}

#[derive(Deserialize)]
#[serde(rename_all = "camelCase")]
struct PromptFeedback {
    /// The question itself was refused.
    block_reason: Option<String>,
}

#[derive(Deserialize)]
#[serde(rename_all = "camelCase")]
struct Usage {
    prompt_token_count: Option<u64>,
    /// Without the thinking.
    candidates_token_count: Option<u64>,
    thoughts_token_count: Option<u64>,
}

impl Generated {
    /// What the model wrote. An empty text, which is no vote, unless it wrote one answer and came to its end by itself.
    fn text(&self) -> String {
        let blocked = self.prompt_feedback.as_ref().is_some_and(|feedback| feedback.block_reason.is_some());
        let Some([candidate]) = self.candidates.as_deref().filter(|_| !blocked) else {
            return String::new();
        };
        // Cut off, stopped by a filter, or no reason at all: "the model has not stopped", says the page.
        if candidate.finish_reason.as_deref() != Some("STOP") {
            return String::new();
        }
        let parts = candidate.content.iter().flat_map(|content| content.parts.iter().flatten());
        parts.filter(|part| part.thought != Some(true)).filter_map(|part| part.text.as_deref()).collect()
    }

    /// The tokens in and out, out with the thinking.
    fn tokens(&self) -> (Option<u64>, Option<u64>) {
        let Some(usage) = &self.usage_metadata else {
            return (None, None);
        };
        let output = match (usage.candidates_token_count, usage.thoughts_token_count) {
            (None, None) => None,
            (answer, thinking) => Some(answer.unwrap_or(0).saturating_add(thinking.unwrap_or(0))),
        };
        (usage.prompt_token_count, output)
    }
}

impl JudgeDriver for Gemini38Flash {
    fn answer(&self, question: Question) -> Pending<'_, Result<JudgeReply, EngineError>> {
        Box::pin(async move {
            let body = json!({
                "contents": [{"parts": [
                    {"text": question.instruction},
                    {"inlineData": {"mimeType": "audio/wav", "data": question.clip.wav_base64()}},
                ]}],
                "generationConfig": {
                    "responseFormat": {"text": {"mimeType": "APPLICATION_JSON", "schema": answer_schema()}},
                    "thinkingConfig": {"thinkingLevel": "low"},
                    "maxOutputTokens": MAX_OUTPUT_TOKENS,
                },
                "store": false,
            });
            let path = format!("/v1beta/models/{}:generateContent", self.model);
            let generated: Generated = self.http.json(self.http.post_json(&path, &body)).await?;
            // A refused question has no candidates but says why. Neither of the two is not this vendor's answer.
            if generated.candidates.is_none() && generated.prompt_feedback.is_none() {
                return Err(EngineError::BadAnswer);
            }
            let (input_tokens, output_tokens) = generated.tokens();
            Ok(JudgeReply { text: generated.text(), input_tokens, output_tokens })
        })
    }
}
