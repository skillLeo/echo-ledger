//! AssemblyAI's Sync API: one request, one answer, with word times and a confidence for each word.
//!
//! Read on 25 Dec 2026: <https://www.assemblyai.com/docs/llms-full/sync-stt-1.txt> (request, answer, languages,
//! limits), <https://www.assemblyai.com/pricing>, and
//! <https://www.assemblyai.com/docs/data-retention-and-model-training.md>.
//!
//! - Nothing to delete: sound and text are not kept, but only for an account that opted out of model training. Opt out
//!   before a real call goes there.
//! - 200 requests a minute for one account. The vendor stops by itself after 30 s.
//! - `prompt` (read on 29 Dec 2026): a description of the sound in plain sentences, at most 6,000 characters, put in front of
//!   the vendor's own prompt; "we strongly recommend testing with no prompt first". It goes with every request, so it is
//!   always the one of this minute. `keyterms_prompt`: 100 terms, 8,000 characters; many or common terms "could lead to
//!   overcorrections and hallucinations".
//! - Word times are "best for English audio".
//! - There is no setting for spoken numbers or for every filler word: the page says the model writes verbatim by
//!   itself.
//! - Not confirmed on the vendor's pages: a shortest billed length, a price for names on this API, and how Arabic
//!   dialects are heard.

use std::sync::Arc;

use reqwest::multipart::Form;
use serde::Deserialize;
use serde_json::json;

use crate::engine::{Answer, Call, Driver, Pending, Word, confidence, millis};
use crate::error::EngineError;
use crate::http::{Auth, Http, file_part, json_part};
use crate::info::{Build, Info, Kind, Region, Setup};
use crate::price::{Price, Rate};
use crate::privacy::{Deletes, Keeps, Privacy};
use crate::quota::Quota;
use crate::terms::TermRules;

pub static INFO: Info = Info {
    id: "assemblyai-sync",
    kind: Kind::Engine,
    vendor: "AssemblyAI",
    // Once the account has opted out. The account must be a paid one for that.
    privacy: Privacy { keeps: Some(Keeps::Nothing), trains: Some(false), deletes: Some(Deletes::Nothing), on_our_page: true },
    trains_unless_opted_out: true,
    quota: Quota { a_minute: Some(200), ..Quota::UNKNOWN },
    previews: &[],
    family: "assemblyai",
    models: &["universal-3-6-pro"],
    regions: &[
        Region { name: "global", base: "https://sync.assemblyai.com" },
        Region { name: "us", base: "https://sync.us.assemblyai.com" },
        Region { name: "eu", base: "https://sync.eu.assemblyai.com" },
    ],
    // The page lists 34 codes: these, and `en_au` and `en_uk`.
    languages: &[
        "af", "ar", "ca", "da", "de", "en", "es", "et", "fa", "fi", "fr", "gl", "he", "hi", "it", "ja", "ko", "mr", "nl", "nn",
        "no", "pt", "ro", "ru", "sv", "tr", "ur", "vi", "xh", "yue", "zh", "zu",
    ],
    options: &[
        ("language_codes", "the language of the clip, and en when English is mixed in"),
        ("timestamps", "true"),
        ("audio", "audio/pcm"),
    ],
    key_env: "ASSEMBLYAI_API_KEY",
    auth: Auth { header: "authorization", prefix: "" },
    terms: TermRules { max_chars: 8_000, ..TermRules::up_to(100) },
    min_ms: 80,
    max_ms: 20 * 60 * 1000,
    keeps_copy: false,
    price: Price {
        rate: Rate::per_hour(300_000),
        note: "a shortest billed length and a price for names are not stated",
        page: "https://www.assemblyai.com/pricing",
        read_on: "2026-12-25",
    },
    build: Build::Engine(|setup| Arc::new(AssemblyAiSync::new(setup))),
};

struct AssemblyAiSync {
    http: Http,
    model: &'static str,
}

impl AssemblyAiSync {
    fn new(Setup { http, model }: Setup) -> Self {
        AssemblyAiSync { http, model }
    }
}

#[derive(Deserialize)]
struct Transcript {
    text: String,
    words: Option<Vec<HeardWord>>,
    confidence: Option<f64>,
}

#[derive(Deserialize)]
struct HeardWord {
    text: String,
    /// Milliseconds from the start of the clip.
    start: Option<f64>,
    end: Option<f64>,
    confidence: Option<f64>,
}

impl From<Transcript> for Answer {
    fn from(transcript: Transcript) -> Self {
        // Without a place in the clip a word cannot be compared, and a made-up place is worse: then the text alone counts.
        let words = transcript.words.unwrap_or_default().into_iter().map(|word| {
            let (start_ms, end_ms) = (millis(word.start?), millis(word.end?));
            Some(Word { text: word.text, start_ms, end_ms, confidence: confidence(word.confidence) })
        });
        let words = words.collect::<Option<Vec<_>>>().unwrap_or_default();
        Answer { text: transcript.text, words, confidence: confidence(transcript.confidence) }
    }
}

impl Driver for AssemblyAiSync {
    fn send(&self, call: Call) -> Pending<'_, Result<Answer, EngineError>> {
        Box::pin(async move {
            let mut config = json!({
                "language_codes": call.language.codes(),
                "timestamps": true,
                "sample_rate": crate::clip::SAMPLE_RATE,
                "channels": 1,
            });
            if !call.terms.0.is_empty() {
                config["keyterms_prompt"] = json!(call.terms.0);
            }
            // "A description of what the audio is about", in plain sentences and with the language named.
            if let Some(prompt) = call.about.described(&call.language) {
                config["prompt"] = json!(prompt);
            }
            // The page asks for the config before the sound.
            let form = Form::new()
                .part("config", json_part(&config)?)
                .part("audio", file_part(call.clip.pcm(), "audio/pcm", "clip.pcm")?);
            let request = self.http.post("/v1/transcribe").header("x-aai-model", self.model).multipart(form);
            let transcript: Transcript = self.http.json(request).await?;
            Ok(transcript.into())
        })
    }
}
