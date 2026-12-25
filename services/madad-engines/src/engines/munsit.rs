//! Munsit (CNTXT, Abu Dhabi), Arabic: one request, one answer, with word times and a confidence for each word. The
//! driver here is also the one of [`super::munsit_en_ar`].
//!
//! Read on 25 Dec 2026: <https://docs.munsit.com/speech-to-text/transcribe> and
//! <https://docs.munsit.com/openapi.json> (request, answer, price, what is kept),
//! <https://docs.munsit.com/speech-to-text/get-started> (forms of sound), <https://docs.munsit.com/errors>,
//! <https://docs.munsit.com/rate-limits>, <https://docs.munsit.com/reference/endpoints> (regions),
//! <https://docs.munsit.com/deployment/compliance>, and <https://www.munsit.com/terms-and-conditions-munsit>.
//!
//! - Arabic only. The model takes the field `language` and ignores it, so it is not sent.
//! - `hotwords` is one text, its entries parted by commas or new lines. "Short lists of 5-30 genuinely rare terms work
//!   best; very long lists dilute the effect." When they would leave the text empty, the vendor hears the clip again
//!   without them.
//! - `return_confidence` is false when it is left out.
//! - No page names the unit of `start` and `end`. It can only be seconds: the examples count from 0.24 to 0.31 in a clip
//!   whose `duration`, "in seconds", is 53.66. Were it another one, the words would lie outside the clip and be left out
//!   (src/answer.rs).
//! - Each region has its own dashboard and its own keys: a key of one is refused in the others. `ae` keeps the data in
//!   the UAE, `sa` in Saudi Arabia, `global` is in the EU.
//! - The vendor keeps sound and text, with no end named. "Delete a transcription and its stored audio through the
//!   history endpoints", says the page, and it names `GET /history/speech-to-text/:id`.
//! - **Not confirmed: the delete call itself.** No page and no line of the API's description shows it. The driver sends
//!   `DELETE` to the address of that `GET`. If this is not the call, the vendor may answer 404 for every clip. So only a
//!   success counts as deleted; anything else is a copy that may be left ([`crate::copies`]). Before a real call goes
//!   there: ask the vendor, or delete one invented clip and see that the `GET` no longer finds it.
//! - An account can turn on "HIPAA Mode": no stored recordings, sound in memory only. Whether a transcription over the
//!   API then leaves its text behind is not said.
//! - Sound and text train no model without the customer's written yes (terms, 5.4 of the part for customers).
//! - The plan limits the calls at the same time (1 without a plan, up to 20 with one), and one more gets a 429. The
//!   page says this of streamed speech; whether a transcription counts too is not said.
//! - Not confirmed on the vendor's pages: whether filler words are written, how numbers are written (there is no field
//!   for either), and how fast it answers.

use std::sync::Arc;

use reqwest::multipart::Form;
use serde::Deserialize;

use crate::engine::{Answer, Call, Driver, Pending, Word, confidence, millis};
use crate::error::EngineError;
use crate::http::{Auth, Http, file_part, path_id};
use crate::info::{Build, Info, Kind, Region, Setup};
use crate::price::{Price, Rate};
use crate::privacy::Privacy;
use crate::quota::Quota;
use crate::terms::TermRules;

pub(super) const REGIONS: &[Region] = &[
    Region { name: "ae", base: "https://ae.api.munsit.com" },
    Region { name: "sa", base: "https://sa.api.munsit.com" },
    Region { name: "global", base: "https://api.munsit.com" },
];
pub(super) const AUTH: Auth = Auth { header: "x-api-key", prefix: "" };
/// The commas that part the list; whether the Arabic one does too is not stated.
pub(super) const COMMAS: &str = ",،";
/// The same for both models.
pub(super) const PRICE: Price = Price {
    rate: Rate::per_hour(300_000),
    note: "100 credits a minute at 1 USD for 20000, rounded down to whole credits",
    page: "https://docs.munsit.com/speech-to-text/transcribe",
    read_on: "2026-12-25",
};

pub static INFO: Info = Info {
    id: "munsit",
    kind: Kind::Engine,
    vendor: "Munsit",
    // It names no time, and no page shows the call that deletes a clip.
    privacy: Privacy { trains: Some(false), ..Privacy::UNKNOWN },
    trains_unless_opted_out: false,
    quota: Quota::UNKNOWN,
    previews: &[],
    family: "munsit",
    models: &["munsit"],
    regions: REGIONS,
    languages: &["ar"],
    options: &[("return_timestamps", "true"), ("return_confidence", "true"), ("file", "audio/wav")],
    key_env: "MUNSIT_API_KEY",
    auth: AUTH,
    terms: TermRules { forbidden: COMMAS, ..TermRules::up_to(30) },
    min_ms: 0,
    max_ms: 3 * 60 * 60 * 1000,
    keeps_copy: true,
    price: PRICE,
    build: Build::Engine(|setup| Arc::new(Munsit::new(setup, false))),
};

/// The driver of both Munsit engines.
pub(super) struct Munsit {
    http: Http,
    model: &'static str,
    /// The model reads the field `language`.
    takes_language: bool,
}

impl Munsit {
    pub(super) fn new(Setup { http, model }: Setup, takes_language: bool) -> Self {
        Munsit { http, model, takes_language }
    }
}

/// What stands around every good answer.
#[derive(Deserialize)]
struct Envelope<T> {
    data: T,
}

#[derive(Deserialize)]
struct Transcript {
    transcription: String,
    timestamps: Option<Vec<HeardWord>>,
}

#[derive(Deserialize)]
struct HeardWord {
    word: String,
    /// Seconds from the start of the clip, as in the page's examples.
    start: Option<f64>,
    end: Option<f64>,
    confidence: Option<f64>,
}

impl From<Transcript> for Answer {
    fn from(transcript: Transcript) -> Self {
        // Without a place in the clip a word cannot be compared, and a made-up place is worse: then the text alone
        // counts.
        let words = transcript.timestamps.unwrap_or_default().into_iter().map(|word| {
            let (start_ms, end_ms) = (millis(word.start? * 1000.0), millis(word.end? * 1000.0));
            Some(Word { text: word.word, start_ms, end_ms, confidence: confidence(word.confidence) })
        });
        let words = words.collect::<Option<Vec<_>>>().unwrap_or_default();
        Answer { text: transcript.transcription, words, confidence: None }
    }
}

impl Driver for Munsit {
    /// The address of the delete is a guess.
    fn missing_is_gone(&self) -> bool {
        false
    }

    fn send(&self, mut call: Call) -> Pending<'_, Result<Answer, EngineError>> {
        Box::pin(async move {
            let mut form = Form::new()
                .part("file", file_part(call.clip.wav(), "audio/wav", "clip.wav")?)
                .text("model", self.model)
                .text("return_timestamps", "true")
                .text("return_confidence", "true");
            if self.takes_language {
                form = form.text("language", call.language.code);
            }
            if !call.terms.0.is_empty() {
                form = form.text("hotwords", call.terms.0.join(","));
            }
            let reply = self.http.send(self.http.post("/api/v1/audio/transcribe").multipart(form)).await?;
            // The id first: whatever the rest of the answer is, the copy is deleted.
            if let Some(id) = reply.id("transcriptionId") {
                call.copies.delete_later(self.http.delete(&format!("/api/v1/history/speech-to-text/{}", path_id(&id)?)));
            }
            let answer: Envelope<Transcript> = reply.json()?;
            Ok(answer.data.into())
        })
    }
}
