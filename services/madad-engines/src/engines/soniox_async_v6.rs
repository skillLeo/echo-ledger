//! Soniox, clips as files: send the file, start a transcription, ask until it is ready, fetch the words.
//!
//! Read on 25 Dec 2026: <https://docs.soniox.com/api-reference/stt/files/upload_file>,
//! <https://docs.soniox.com/api-reference/stt/transcriptions/create_transcription>, `/get_transcription`,
//! `/get_transcription_transcript` and `/delete_transcription` beside it,
//! <https://docs.soniox.com/api-reference/stt/files/delete_file>, `/get_files` beside it and `/get_transcriptions` beside the
//! others, <https://docs.soniox.com/api-reference/errors>,
//! <https://docs.soniox.com/stt/async/limits-and-quotas>, <https://docs.soniox.com/stt/concepts/context>,
//! <https://docs.soniox.com/stt/concepts/language-restrictions>, <https://docs.soniox.com/data-residency> and
//! <https://soniox.com/pricing>.
//!
//! - The vendor keeps the file and the transcription for 30 days until both are deleted. A transcription cannot be
//!   deleted while it runs (409), and its file must stay until it is done: so the transcription goes first. Both lists
//!   show our mark (`client_reference_id`), so a copy that a restart forgot is found.
//! - A failed transcription is `error` in the reference and `failed` on the errors page: both end the call. A status that
//!   is in neither list counts as still running.
//! - At most 100 transcriptions may wait at one time, and 2,000 may be kept: a limit that is shared with everything else in
//!   the same account. A key is good for one region.
//! - The strict language hint is "best-effort", and works best with one language.
//! - The context may have 8,000 tokens, about 10,000 characters; more is refused. It has `general` (pairs of a key and a
//!   short value: the domain, the topic), `text` and `terms` (the names); it is given once, when a transcription or a
//!   stream starts (read again on 29 Dec 2026). The page asks to leave numbers, dates and prices out of `terms`.
//! - Times and a confidence come with every token. A token is a word or a part of one.
//! - Not confirmed on the vendor's pages: that a token which starts with a space starts a word (the joined tokens of our
//!   own calls do), how long a short clip takes, how often the status may be asked for, and a shortest billed length.
//!   There is no setting for spoken numbers or for filler words.

use std::sync::Arc;
use std::time::{Duration, Instant};

use reqwest::RequestBuilder;
use reqwest::multipart::Form;
use serde::Deserialize;
use serde::de::IgnoredAny;
use serde_json::json;

use crate::copies::{Copies, OURS};
use crate::engine::{About, Answer, Call, Driver, Pending, Word, confidence, millis};
use crate::error::EngineError;
use crate::http::{Auth, Http, file_part, path_id};
use crate::info::{Build, Info, Kind, Region, Setup};
use crate::price::{Price, Rate};
use crate::privacy::{Deletes, Keeps, Privacy};
use crate::quota::Quota;
use crate::terms::TermRules;

pub static INFO: Info = Info {
    id: "soniox-async-v6",
    kind: Kind::Engine,
    vendor: "Soniox",
    privacy: Privacy {
        keeps: Some(Keeps::UntilDeleted { then_days: 0 }),
        trains: Some(false),
        deletes: Some(Deletes::AfterUseAndForgotten),
        on_our_page: true,
    },
    trains_unless_opted_out: false,
    quota: Quota { at_once: Some(100), ..Quota::UNKNOWN },
    previews: &[],
    family: "soniox",
    models: &["stt-async-v6"],
    regions: &[
        Region { name: "us", base: "https://api.soniox.com" },
        Region { name: "eu", base: "https://api.eu.soniox.com" },
        Region { name: "jp", base: "https://api.jp.soniox.com" },
        Region { name: "in", base: "https://api.in.soniox.com" },
    ],
    languages: &[
        "af", "ar", "az", "be", "bg", "bn", "bs", "ca", "cs", "cy", "da", "de", "el", "en", "es", "et", "eu", "fa",
        "fi", "fr", "gl", "gu", "he", "hi", "hr", "hu", "id", "is", "it", "ja", "kk", "kn", "ko", "lt", "lv", "mk",
        "ml", "mr", "ms", "nl", "no", "pa", "pl", "pt", "ro", "ru", "sk", "sl", "sq", "sr", "su", "sv", "sw", "ta",
        "te", "th", "tl", "tr", "uk", "ur", "uz", "vi", "zh",
    ],
    options: &[
        ("language_hints", "the language of the clip, and en when English is mixed in"),
        ("language_hints_strict", "true"),
        ("enable_speaker_diarization", "false"),
        ("enable_language_identification", "false"),
        ("file", "audio/wav"),
        ("client_reference_id", "madad-clip"),
        ("confidence", "the lowest of a word's tokens"),
    ],
    key_env: "SONIOX_API_KEY",
    auth: Auth { header: "authorization", prefix: "Bearer " },
    terms: TermRules { max_chars: 8_000, ..TermRules::up_to(100) },
    min_ms: 0,
    max_ms: 300 * 60 * 1000,
    keeps_copy: true,
    price: Price {
        rate: Rate::Sound { per_hour: 100_000, min_billed_ms: 0, terms_per_hour: 0, per_term: 14 },
        note: "about 4 tokens for each name, at the price of text input; a shortest billed length is not stated",
        page: "https://soniox.com/pricing",
        read_on: "2026-12-25",
    },
    build: Build::Engine(|setup| Arc::new(SonioxAsync::new(setup))),
};

const FILES: &str = "/v1/files";
const JOBS: &str = "/v1/transcriptions";

/// How often the status is asked for: often while somebody waits for the line, seldom once only the delete waits.
const ASK_EVERY: Duration = Duration::from_millis(150);
const ASK_LATER_EVERY: Duration = Duration::from_secs(1);
/// Longer than the usual time limit of a clip.
const SOON: Duration = Duration::from_secs(5);

/// What one page of a list may hold, and the most pages: more than an account can keep.
const PAGE: usize = 100;
const PAGES: usize = 200;

struct SonioxAsync {
    http: Http,
    model: &'static str,
}

impl SonioxAsync {
    fn new(Setup { http, model }: Setup) -> Self {
        SonioxAsync { http, model }
    }

    /// Makes a file or a transcription at `path` and gives its id. Its delete is remembered whatever else is in the answer,
    /// also when that broke off.
    async fn make(&self, path: &str, request: RequestBuilder, copies: &mut Copies) -> Result<String, EngineError> {
        let reply = self.http.send(request).await?;
        let id = reply.id("id");
        if let Some(id) = &id {
            copies.delete_later(self.http.delete(&format!("{path}/{}", path_id(id)?)));
        }
        reply.json::<IgnoredAny>()?;
        id.ok_or(EngineError::BadAnswer)
    }

    /// Everything with our mark in the list at `path`, as the paths that delete it.
    async fn ours(&self, path: &str) -> Result<Vec<String>, EngineError> {
        let (mut ours, mut next) = (Vec::new(), String::new());
        for _ in 0..PAGES {
            let page: Page = self.http.json(self.http.get(&format!("{path}?limit={PAGE}{next}"))).await?;
            for kept in page.kept.iter().filter(|kept| kept.client_reference_id.as_deref() == Some(OURS)) {
                ours.push(format!("{path}/{}", path_id(&kept.id)?));
            }
            match page.next_page_cursor.filter(|cursor| !cursor.is_empty()) {
                Some(cursor) => next = format!("&cursor={}", in_a_query(&cursor)),
                None => break,
            }
        }
        Ok(ours)
    }

    /// Waits until the transcription at `path` is ready to be fetched.
    async fn ready(&self, path: &str) -> Result<(), EngineError> {
        let started = Instant::now();
        loop {
            tokio::time::sleep(if started.elapsed() < SOON { ASK_EVERY } else { ASK_LATER_EVERY }).await;
            let job: Job = self.http.json(self.http.get(path)).await?;
            match job.status.as_str() {
                "completed" => return Ok(()),
                "error" | "failed" => return Err(job_error(job.error_type.as_deref().unwrap_or_default())),
                _ => {}
            }
        }
    }
}

/// A part of the list of files or of transcriptions.
#[derive(Deserialize)]
struct Page {
    #[serde(alias = "files", alias = "transcriptions")]
    kept: Vec<Kept>,
    next_page_cursor: Option<String>,
}

#[derive(Deserialize)]
struct Kept {
    id: String,
    client_reference_id: Option<String>,
}

/// A vendor's word as a value in an address: it cannot end the value or the query.
fn in_a_query(value: &str) -> String {
    let plain = |b: u8| b.is_ascii_alphanumeric() || b"-_.~".contains(&b);
    value.bytes().map(|b| if plain(b) { char::from(b).to_string() } else { format!("%{b:02X}") }).collect()
}

#[derive(Deserialize)]
struct Job {
    status: String,
    error_type: Option<String>,
}

#[derive(Deserialize)]
struct Transcript {
    text: String,
    tokens: Option<Vec<Token>>,
}

#[derive(Deserialize)]
struct Token {
    text: String,
    start_ms: Option<f64>,
    end_ms: Option<f64>,
    confidence: Option<f64>,
}

/// A failed transcription as the status the errors page gives for its kind. The vendor's message is not read: it may
/// quote the request.
fn job_error(kind: &str) -> EngineError {
    match kind {
        "organization_balance_exhausted" | "organization_monthly_budget_exhausted" | "project_monthly_budget_exhausted" => {
            EngineError::Refused(402)
        }
        "invalid_audio_file" | "model_not_available" => EngineError::Refused(400),
        "file_not_found" => EngineError::Refused(404),
        _ => EngineError::Refused(500),
    }
}

/// The tokens joined into words: a space starts the next word, and anything else (a comma too) belongs to the word
/// before it. None when a token has no place in the clip: a made-up one is worse, and then the text alone counts.
fn words(tokens: Vec<Token>) -> Option<Vec<Word>> {
    let mut words: Vec<Word> = Vec::new();
    let mut next_word = true;
    for token in tokens {
        let (start_ms, end_ms) = (millis(token.start_ms?), millis(token.end_ms?));
        let confidence = confidence(token.confidence);
        next_word |= token.text.starts_with(char::is_whitespace);
        for piece in token.text.split_whitespace() {
            match words.last_mut() {
                Some(word) if !next_word => {
                    word.text.push_str(piece);
                    word.end_ms = word.end_ms.max(end_ms);
                    word.confidence = word.confidence.zip(confidence).map(|(a, b)| a.min(b));
                }
                _ => words.push(Word { text: piece.to_owned(), start_ms, end_ms, confidence }),
            }
            next_word = true;
        }
        if !token.text.is_empty() {
            next_word = token.text.ends_with(char::is_whitespace);
        }
    }
    Some(words)
}

impl Driver for SonioxAsync {
    /// Both lines, as measured: the pairs `domain` and `topic`.
    fn told(&self, about: About) -> About {
        about
    }

    fn kept_copies(&self) -> Option<Pending<'_, Result<Vec<String>, EngineError>>> {
        // A transcription before the file it was made from.
        Some(Box::pin(async move { Ok([self.ours(JOBS).await?, self.ours(FILES).await?].concat()) }))
    }

    fn send(&self, mut call: Call) -> Pending<'_, Result<Answer, EngineError>> {
        Box::pin(async move {
            let form = Form::new().text("client_reference_id", OURS).part("file", file_part(call.clip.wav(), "audio/wav", "clip.wav")?);
            let file = self.make(FILES, self.http.post(FILES).multipart(form), &mut call.copies).await?;

            let mut order = json!({
                "model": self.model,
                "file_id": file,
                "language_hints": call.language.codes(),
                "language_hints_strict": true,
                "enable_speaker_diarization": false,
                "enable_language_identification": false,
                "client_reference_id": OURS,
            });
            // The page wants what the talk is about in `general`, as short pairs, and the names in `terms`.
            let about = [("domain", &call.about.domain), ("topic", &call.about.topic)];
            let general: Vec<_> = about.into_iter().filter_map(|(key, line)| Some(json!({"key": key, "value": line.as_ref()?}))).collect();
            let mut context = serde_json::Map::new();
            if !general.is_empty() {
                context.insert("general".to_owned(), json!(general));
            }
            if !call.terms.0.is_empty() {
                context.insert("terms".to_owned(), json!(call.terms.0));
            }
            if !context.is_empty() {
                order["context"] = context.into();
            }
            let job = self.make(JOBS, self.http.post_json(JOBS, &order), &mut call.copies).await?;
            let path = format!("{JOBS}/{job}");

            self.ready(&path).await?;
            let heard: Transcript = self.http.json(self.http.get(&format!("{path}/transcript"))).await?;
            let words = words(heard.tokens.unwrap_or_default()).unwrap_or_default();
            Ok(Answer { text: heard.text.trim().to_owned(), words, confidence: None })
        })
    }
}
