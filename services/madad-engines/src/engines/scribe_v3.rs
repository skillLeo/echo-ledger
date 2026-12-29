//! ElevenLabs Scribe v3: one request, one answer, with word times and a confidence for each word. The vendor keeps a
//! copy, so every answer is followed by a delete, also one that broke off, is too large or cannot be read.
//!
//! Read on 25 Dec 2026: <https://elevenlabs.io/docs/api-reference/speech-to-text/convert> and `/delete` next to it,
//! <https://api.elevenlabs.io/openapi.json> (the same API; only the JSON names most of the defaults),
//! <https://elevenlabs.io/docs/eleven-api/guides/how-to/speech-to-text/batch/number-and-language-options> and
//! `/keyterm-prompting` next to it, <https://elevenlabs.io/docs/overview/capabilities/speech-to-text> (languages,
//! limits), <https://elevenlabs.io/docs/overview/models> (requests at the same time),
//! <https://elevenlabs.io/docs/eleven-api/resources/zero-retention-mode> and <https://elevenlabs.io/pricing/api>.
//!
//! - `tag_audio_events` is true when it is left out, and then sounds like "(laughter)" stand in the text. Without
//!   `numbers_format` the model chooses between digits and words.
//! - A list is the same field again, once for each value; a JSON list in one field is not accepted. The guide says so
//!   for `secondary_language_codes`. For `keyterms` the vendor's own JavaScript library does the same.
//! - A code in `secondary_language_codes` that the vendor does not know is skipped without an error.
//! - `language_probability` says how sure the vendor is of the language, not of the words: it is no confidence. There
//!   is none for the whole clip.
//! - `transcription_id`, the only name of the copy, stands after all the words. When it does not arrive, the copy cannot be
//!   deleted: the vendor's API lists none. It is then counted as one that may be left.
//! - A delete takes the copy out of the vendor's database at once. Backups keep it for up to 30 days, and logs for
//!   faults and abuse may keep some of it. `enable_logging=false` keeps nothing, but only an enterprise account may
//!   send it: it is left out.
//! - The hosts `eu`, `in` and `sg` need an enterprise account and a key of their own.
//! - The page's table of word mistakes is for Scribe v2: Arabic 10 to 20%, Urdu 25 to 50%. There is none for v3.
//! - Not confirmed on the vendor's pages: when `transcription_id` is null, whether a copy can be there without an answer
//!   that names it, whether the delete of a transcript takes its sound too (the page says it of every product at once),
//!   the content type for raw sound, and how long an answer takes.

use std::sync::Arc;
use std::time::Duration;

use reqwest::multipart::Form;
use serde::Deserialize;

use crate::engine::{Answer, Call, Driver, Pending, Word, confidence, millis};
use crate::error::EngineError;
use crate::http::{Auth, Http, file_part, path_id};
use crate::info::{Build, Info, Kind, Region, Setup};
use crate::price::{Price, Rate};
use crate::privacy::{Deletes, Keeps, Privacy};
use crate::quota::Quota;
use crate::terms::TermRules;

pub static INFO: Info = Info {
    id: "scribe-v3",
    kind: Kind::Engine,
    vendor: "ElevenLabs",
    // It trains on what it gets until that is switched off in the account.
    privacy: Privacy {
        keeps: Some(Keeps::UntilDeleted { then_days: 30 }),
        trains: Some(false),
        deletes: Some(Deletes::AfterUse),
        on_our_page: true,
    },
    trains_unless_opted_out: true,
    // Without a paid plan, for speech to text; more with one: https://elevenlabs.io/docs/overview/models
    quota: Quota { at_once: Some(8), ..Quota::UNKNOWN },
    previews: &[],
    family: "elevenlabs",
    models: &["scribe_v3"],
    regions: &[
        Region { name: "global", base: "https://api.elevenlabs.io" },
        Region { name: "us", base: "https://api.us.elevenlabs.io" },
        Region { name: "eu", base: "https://api.eu.residency.elevenlabs.io" },
        Region { name: "in", base: "https://api.in.residency.elevenlabs.io" },
        Region { name: "sg", base: "https://api.sg.residency.elevenlabs.io" },
    ],
    languages: &[
        "af", "am", "ar", "as", "ast", "az", "be", "bg", "bn", "bs", "ca", "ceb", "cs", "cy", "da", "de", "el",
        "en", "es", "et", "fa", "ff", "fi", "fil", "fr", "ga", "gl", "gu", "ha", "he", "hi", "hr", "hu", "hy", "id",
        "ig", "is", "it", "ja", "jv", "ka", "kea", "kk", "km", "kn", "ko", "ku", "ky", "lb", "lg", "ln", "lo", "lt",
        "luo", "lv", "mi", "mk", "ml", "mn", "mr", "ms", "mt", "my", "ne", "nl", "no", "nso", "ny", "oc", "or",
        "pa", "pl", "ps", "pt", "ro", "ru", "sd", "si", "sk", "sl", "sn", "so", "sr", "sv", "sw", "ta", "te", "tg",
        "th", "tr", "uk", "umb", "ur", "uz", "vi", "wo", "xh", "yue", "zh", "zu",
    ],
    options: &[
        ("language_code", "the language of the clip"),
        ("secondary_language_codes", "en when English is mixed in"),
        ("no_verbatim", "false"),
        ("numbers_format", "words"),
        ("tag_audio_events", "false"),
        ("diarize", "false"),
        ("timestamps_granularity", "word"),
        ("file_format", "pcm_s16le_16"),
        ("logprob", "exp(logprob) is the word's confidence"),
    ],
    key_env: "ELEVENLABS_API_KEY",
    auth: Auth { header: "xi-api-key", prefix: "" },
    terms: TermRules::up_to(100),
    min_ms: 100,
    // The vendor takes 15 hours, but the answer must fit into `MAX_ANSWER_BYTES` or its words are lost: a spoken word is two
    // rows, up to 550 bytes. Five minutes of the fastest speech, 7 words a second, are a little over half of it.
    max_ms: 5 * 60 * 1000,
    keeps_copy: true,
    price: Price {
        rate: Rate::Sound { per_hour: 200_000, min_billed_ms: 0, terms_per_hour: 50_000, per_term: 0 },
        note: "names cost 0.05 USD an hour on the price page and 20% on the API page, the higher one counts here; with \
               more than 100 names 20 s are billed at least, but no more are ever sent",
        page: "https://elevenlabs.io/pricing/api",
        read_on: "2026-12-25",
    },
    build: Build::Engine(|setup| Arc::new(ScribeV3::new(setup))),
};

struct ScribeV3 {
    http: Http,
    model: &'static str,
}

impl ScribeV3 {
    fn new(Setup { http, model }: Setup) -> Self {
        ScribeV3 { http, model }
    }
}

#[derive(Deserialize)]
struct Transcript {
    text: String,
    words: Option<Vec<Row>>,
}

/// One row of `words`.
#[derive(Deserialize)]
struct Row {
    /// `word`, `spacing` (what stands between two words) or `audio_event`.
    #[serde(rename = "type")]
    kind: String,
    text: String,
    /// Seconds from the start of the clip.
    start: Option<f64>,
    end: Option<f64>,
    /// The natural logarithm of the word's probability: 0 is sure.
    logprob: Option<f64>,
}

impl From<Transcript> for Answer {
    fn from(transcript: Transcript) -> Self {
        let spoken = transcript.words.unwrap_or_default().into_iter().filter(|row| row.kind == "word");
        // Without a place in the clip a word cannot be compared, and a made-up place is worse: then the text alone counts.
        let words = spoken.map(|row| {
            let (start_ms, end_ms) = (millis(row.start? * 1000.0), millis(row.end? * 1000.0));
            Some(Word { text: row.text, start_ms, end_ms, confidence: confidence(row.logprob.map(f64::exp)) })
        });
        let words = words.collect::<Option<Vec<_>>>().unwrap_or_default();
        Answer { text: transcript.text.trim().to_owned(), words, confidence: None }
    }
}

impl Driver for ScribeV3 {
    /// The vendor does not say how long an answer may take. Its own libraries wait this long.
    fn linger(&self) -> Duration {
        Duration::from_secs(240)
    }

    fn send(&self, call: Call) -> Pending<'_, Result<Answer, EngineError>> {
        Box::pin(async move {
            let Call { clip, language, terms, mut copies, .. } = call;
            let mut form = Form::new().text("model_id", self.model).text("language_code", language.code.clone());
            // The language of the clip first, then the others.
            for other in language.codes().into_iter().skip(1) {
                form = form.text("secondary_language_codes", other.to_owned());
            }
            form = form
                .text("no_verbatim", "false")
                .text("numbers_format", "words")
                .text("tag_audio_events", "false")
                .text("diarize", "false")
                .text("timestamps_granularity", "word")
                .text("file_format", "pcm_s16le_16");
            for term in terms.0 {
                form = form.text("keyterms", term);
            }
            let form = form.part("file", file_part(clip.pcm(), "application/octet-stream", "clip.pcm")?);

            let reply = self.http.send(self.http.post("/v1/speech-to-text").multipart(form)).await?;
            if let Some(id) = reply.id("transcription_id") {
                copies.delete_later(self.http.delete(&format!("/v1/speech-to-text/transcripts/{}", path_id(&id)?)));
            }
            Ok(reply.json::<Transcript>()?.into())
        })
    }
}
