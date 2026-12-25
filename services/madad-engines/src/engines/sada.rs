//! EchoNova speech to text (Sada-ASR): one request, one answer, text only.
//!
//! Read on 25 Dec 2026: <https://echonova.ai/docs/reference/stt-transcribe-sync> and
//! <https://api.echonova.ai/openapi.json> (request, answers, errors),
//! <https://echonova.ai/docs/developers/stt-formats-and-output> (checks, languages, numbers, charge),
//! <https://echonova.ai/docs/developers/stt-terminology>, <https://echonova.ai/docs/reference/stt-delete-job>,
//! <https://echonova.ai/docs/developers/errors>, <https://echonova.ai/docs/developers/rate-limits>,
//! <https://echonova.ai/pricing>, and
//! <https://echonova.ai/trust/data-processing> and <https://echonova.ai/trust/privacy> (places, how long it is kept).
//!
//! - It takes no names. `terminology` "does not change what the model hears": it only corrects a copy of the text
//!   afterwards, and a corrected text is no second opinion. So it is never sent.
//! - `numbers_as_digits` is true when it is left out. False keeps the numbers as they were said.
//! - `ar` is for Arabic, also with English inside. `en` is for wholly English speech; Arabic comes back garbled with
//!   it.
//! - The same sound and options within 24 hours give the same old job, which may be deleted by then, unless an
//!   `Idempotency-Key` is sent. So every call has a new one.
//! - The vendor keeps the job with its sound until it is deleted. A deleted one leaves the live systems within 30 days
//!   and the backups within 35 more. A job that still runs answers 400 to a delete. 404 stands for a job that is not
//!   there and for one of another workspace alike, so only a success counts as deleted.
//! - The sound and text of a request that failed are kept for 30 days, and its answer names no job to delete.
//! - The vendor trains its models on a copy of what it is sent, kept for up to 3 years, unless this is turned off in
//!   the account's settings. Deleting the job does not take that copy away, and turning it off only stops new ones. So
//!   the engine does not start until the settings say that it is done (`opted_out`).
//! - Speech is processed in Stockholm ("temporary, moving to the UAE"); platform, database and files are in the UAE.
//! - It waits up to 220 s and then answers 202, with the id of a job that still runs. Nobody here waits so long for the
//!   text ([`crate::engine`]), but the call goes on in the background until that answer: without the id the job would
//!   stay at the vendor. One page shows the 202 inside the envelope of every answer, another without it.
//! - No word times and no confidence.
//! - 100 requests a minute for one key, and 100 for one IP address; one more, and the key is refused for 60 s.
//! - Not confirmed on the vendor's pages: that this API runs Sada-ASR (the name stands only in the vendor's benchmark,
//!   and there is no field for a model), whether filler words are written, and how fast it answers.

use std::hash::{BuildHasher, RandomState};
use std::sync::Arc;
use std::time::Duration;

use reqwest::multipart::Form;
use serde::Deserialize;

use crate::engine::{Answer, Call, Driver, Pending};
use crate::error::EngineError;
use crate::http::{Auth, Http, file_part, path_id};
use crate::info::{Build, Info, Kind, Region, Setup};
use crate::price::{Price, Rate};
use crate::privacy::{Deletes, Keeps, Privacy};
use crate::quota::Quota;
use crate::terms::TermRules;

pub static INFO: Info = Info {
    id: "sada",
    kind: Kind::Engine,
    vendor: "EchoNova",
    // It trains on what it gets until that is switched off in the account.
    privacy: Privacy {
        keeps: Some(Keeps::UntilDeleted { then_days: 65 }),
        trains: Some(false),
        deletes: Some(Deletes::AfterUse),
        on_our_page: false,
    },
    trains_unless_opted_out: true,
    quota: Quota { a_minute: Some(100), ..Quota::UNKNOWN },
    previews: &[],
    family: "echonova",
    models: &["sada-asr"],
    regions: &[
        Region { name: "global", base: "https://api.echonova.ai" },
    ],
    languages: &["ar", "en"],
    options: &[
        ("language", "the language of the clip, ar also when English is mixed in"),
        ("numbers_as_digits", "false"),
        ("file", "audio/wav"),
    ],
    key_env: "ECHONOVA_API_KEY",
    auth: Auth { header: "authorization", prefix: "Bearer " },
    terms: TermRules::NONE,
    min_ms: 50,
    max_ms: 10 * 60 * 1000,
    keeps_copy: true,
    price: Price {
        rate: Rate::Steps { per_hour: 210_000, step_ms: 600 },
        note: "100 credits a minute at 3.50 USD for 100000, rounded to a whole credit, at least 1; whether up or down is not \
               said, so up is counted",
        page: "https://echonova.ai/pricing",
        read_on: "2026-12-25",
    },
    build: Build::Engine(|setup| Arc::new(Sada::new(setup))),
};

/// Longer than the 220 s after which the vendor answers in any case.
const LAST_ANSWER: Duration = Duration::from_secs(280);

struct Sada {
    http: Http,
}

impl Sada {
    /// The API has no field for the model.
    fn new(Setup { http, .. }: Setup) -> Self {
        Sada { http }
    }
}

/// What stands around every answer.
#[derive(Deserialize)]
struct Envelope<T> {
    success: bool,
    /// Null when `success` is false.
    data: Option<T>,
}

#[derive(Deserialize)]
struct Transcript {
    status: String,
    /// Not there until the job is completed.
    transcription: Option<String>,
}

/// A new `Idempotency-Key`: 32 hexadecimal characters, from the random numbers the standard library starts its hash
/// tables with.
fn new_request_key() -> String {
    let random = || RandomState::new().hash_one(());
    format!("{:016x}{:016x}", random(), random())
}

impl Driver for Sada {
    fn linger(&self) -> Duration {
        LAST_ANSWER
    }

    fn missing_is_gone(&self) -> bool {
        false
    }

    fn send(&self, mut call: Call) -> Pending<'_, Result<Answer, EngineError>> {
        Box::pin(async move {
            let form = Form::new()
                .part("file", file_part(call.clip.wav(), "audio/wav", "clip.wav")?)
                .text("language", call.language.code)
                .text("numbers_as_digits", "false");
            let request = self.http.post("/v1/speech-to-text/sync").header("idempotency-key", new_request_key()).multipart(form);
            let reply = self.http.send(request).await?;
            // The id first: whatever the rest of the answer is, the job is deleted.
            if let Some(id) = reply.id("jobId") {
                call.copies.delete_later(self.http.delete(&format!("/v1/speech-to-text/jobs/{}", path_id(&id)?)));
            }
            let answer: Envelope<Transcript> = reply.json()?;
            let transcript = answer.data.filter(|_| answer.success).ok_or(EngineError::BadAnswer)?;
            match transcript.status.as_str() {
                "completed" => {
                    let text = transcript.transcription.ok_or(EngineError::BadAnswer)?;
                    Ok(Answer { text, words: Vec::new(), confidence: None })
                }
                // The 202 after 220 s.
                "pending" | "processing" => Err(EngineError::Timeout),
                _ => Err(EngineError::BadAnswer),
            }
        })
    }
}
