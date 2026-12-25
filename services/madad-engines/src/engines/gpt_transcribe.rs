//! OpenAI gpt-transcribe: one request, one answer: the text, and how sure the model was of its pieces.
//!
//! Read on 25 Dec 2026: <https://developers.openai.com/api/docs/guides/speech-to-text>,
//! <https://developers.openai.com/api/docs/guides/transcription>,
//! <https://developers.openai.com/api/reference/resources/audio/subresources/transcriptions/methods/create>,
//! <https://developers.openai.com/api/docs/models/gpt-transcribe>, <https://developers.openai.com/api/docs/pricing>,
//! <https://developers.openai.com/api/docs/guides/your-data> and
//! <https://developers.openai.com/api/docs/guides/data-residency>.
//!
//! - No word times: `verbose_json` is not for this model. So there are no words, and a confidence only for the whole
//!   clip: exp of the mean `logprob` of the text's pieces. One weak number in a long sentence hardly shows in it.
//! - `languages[]` takes the place of `language`; both together are not allowed. A code the vendor does not take makes
//!   it refuse the request.
//! - One name with `<`, `>` or a line end makes the vendor refuse the whole request; [`crate::terms`] drops those.
//! - There is no field for verbatim text or for numbers as words, only a free `prompt`. The guide wants it for what the
//!   sound is about, not for the task, so none is sent: numbers may come as digits, and filler words may be missing.
//! - Nothing to delete: for this path the vendor lists no training, no logs for abuse and no stored state.
//! - The hosts `us` and `eu` need a project that may use them, and cost 10% more.
//! - The file may have 25 MB. Raw sound is not among the formats, so the clip goes with a WAV header.
//! - Not confirmed on the vendor's pages: a list of languages (so Arabic and Urdu are not named), the most names it
//!   takes, the shortest clip and the shortest billed length.

use std::sync::Arc;

use reqwest::multipart::Form;
use serde::Deserialize;

use crate::engine::{Answer, Call, Driver, Pending, confidence};
use crate::error::EngineError;
use crate::http::{Auth, Http, file_part};
use crate::info::{Build, Info, Kind, Region, Setup};
use crate::price::{Price, Rate};
use crate::privacy::{Deletes, Keeps, Privacy};
use crate::quota::Quota;
use crate::terms::TermRules;

pub static INFO: Info = Info {
    id: "gpt-transcribe",
    kind: Kind::Engine,
    vendor: "OpenAI",
    privacy: Privacy { keeps: Some(Keeps::Nothing), trains: Some(false), deletes: Some(Deletes::Nothing), on_our_page: false },
    trains_unless_opted_out: false,
    quota: Quota { a_minute: Some(5_000), ..Quota::UNKNOWN },
    previews: &[],
    family: "openai",
    models: &["gpt-transcribe"],
    regions: &[
        Region { name: "global", base: "https://api.openai.com" },
        Region { name: "us", base: "https://us.api.openai.com" },
        Region { name: "eu", base: "https://eu.api.openai.com" },
    ],
    // The vendor names no list of languages; more codes follow when a test bench has heard them.
    languages: &["ar", "en", "ur"],
    options: &[
        ("languages[]", "the language of the clip, and en when English is mixed in"),
        ("response_format", "json"),
        ("include[]", "logprobs"),
        ("file", "audio/wav"),
        ("logprob", "exp(mean logprob) is the clip's confidence; none for a word"),
    ],
    key_env: "OPENAI_API_KEY",
    auth: Auth { header: "authorization", prefix: "Bearer " },
    terms: TermRules::up_to(50),
    // Not stated. What is shorter holds no word, and a refused request costs time.
    min_ms: 100,
    max_ms: 13 * 60 * 1000,
    keeps_copy: false,
    price: Price {
        rate: Rate::per_hour(270_000),
        note: "the regions us and eu cost 10% more, which is not counted here; a shortest billed length is not stated",
        page: "https://developers.openai.com/api/docs/models/gpt-transcribe",
        read_on: "2026-12-25",
    },
    build: Build::Engine(|setup| Arc::new(GptTranscribe::new(setup))),
};

struct GptTranscribe {
    http: Http,
    model: &'static str,
}

impl GptTranscribe {
    fn new(Setup { http, model }: Setup) -> Self {
        GptTranscribe { http, model }
    }
}

#[derive(Deserialize)]
struct Transcript {
    text: String,
    logprobs: Option<Vec<Piece>>,
}

/// One piece of the text (a token). Only its probability is read: a piece has no place in the clip.
#[derive(Deserialize)]
struct Piece {
    /// The natural logarithm of the piece's probability: 0 is sure.
    logprob: Option<f64>,
}

/// How sure the model was of the whole clip: exp of the mean. None when a piece has no probability, or one that is none.
fn clip_confidence(pieces: &[Piece]) -> Option<f64> {
    if pieces.is_empty() {
        return None;
    }
    let logprobs = pieces.iter().map(|piece| piece.logprob.filter(|logprob| *logprob <= 0.0));
    let sum = logprobs.sum::<Option<f64>>()?;
    confidence(Some((sum / pieces.len() as f64).exp()))
}

impl From<Transcript> for Answer {
    fn from(transcript: Transcript) -> Self {
        let confidence = clip_confidence(&transcript.logprobs.unwrap_or_default());
        Answer { text: transcript.text.trim().to_owned(), words: Vec::new(), confidence }
    }
}

impl Driver for GptTranscribe {
    fn send(&self, call: Call) -> Pending<'_, Result<Answer, EngineError>> {
        Box::pin(async move {
            // `include[]` only works with `json`.
            let mut form = Form::new().text("model", self.model).text("response_format", "json").text("include[]", "logprobs");
            for code in call.language.codes() {
                form = form.text("languages[]", code.to_owned());
            }
            for term in call.terms.0 {
                form = form.text("keywords[]", term);
            }
            // The vendor knows the format by the file's name and its content type.
            let form = form.part("file", file_part(call.clip.wav(), "audio/wav", "clip.wav")?);
            let transcript: Transcript = self.http.json(self.http.post("/v1/audio/transcriptions").multipart(form)).await?;
            Ok(transcript.into())
        })
    }
}
