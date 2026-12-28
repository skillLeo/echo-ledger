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
//!   clip: exp of the lowest `logprob` among the text's pieces, so that one weak word does not hide behind the sure ones.
//!   A mark or a space does not count: a doubt about a full stop is none about what was said. A mark between two digits
//!   does, because it changes the number (`1.5`, `10:30`), and so does a percent, minus or currency sign directly beside
//!   one (`15%`, `-5`, `$200`). With nothing but marks there is no confidence.
//! - `languages[]` takes the place of `language`; both together are not allowed. A code the vendor does not take makes
//!   it refuse the request.
//! - One name with `<`, `>` or a line end makes the vendor refuse the whole request; [`crate::terms`] drops those.
//! - There is no field for verbatim text or for numbers as words, only a free `prompt`. The guide wants it for what the
//!   sound is about, not for the task, so none is sent: numbers may come as digits, and filler words may be missing.
//! - Urdu speech may come back in Hindi letters, and is called `ur` all the same: 25 of 227 lines of real speakers on 28 Dec 2026, although
//!   only `ur` was asked for. A `prompt` that said "in Urdu letters" changed none of the 25.
//!   Our own code writes it in Urdu letters ([`madad_core::hindi`]), so it is a vote like any other, and no Hindi letter leaves this
//!   file. Where a number, a "not", a day or a name may be another one than the letters say, the answer is empty: no vote, and no
//!   fault of the vendor either.
//! - Nothing to delete: for this path the vendor lists no training, no logs for abuse and no stored state.
//! - The hosts `us` and `eu` need a project that may use them, and cost 10% more.
//! - The file may have 25 MB. Raw sound is not among the formats, so the clip goes with a WAV header.
//! - Not confirmed on the vendor's pages: a list of languages (so Arabic and Urdu are not named), the most names it
//!   takes, the shortest clip and the shortest billed length.

use std::sync::Arc;

use madad_core::hindi::{for_a_vote, has_hindi_letters};
use reqwest::multipart::Form;
use serde::Deserialize;

use crate::engine::{Answer, Call, Driver, Pending, lowest};
use crate::error::EngineError;
use crate::http::{Auth, Http, file_part};
use crate::info::{Build, Info, Kind, Region, Setup};
use crate::language::Language;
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
        ("logprob", "exp(lowest logprob) is the clip's confidence, marks aside; none for a word"),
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
    /// What the vendor heard; empty when it could not tell.
    languages: Option<Vec<Spoken>>,
    logprobs: Option<Vec<Piece>>,
}

#[derive(Deserialize)]
struct Spoken {
    code: Option<String>,
}

/// One piece of the text (a token): a word, a part of one, a mark, or a part of a letter. It has no place in the clip.
#[derive(Deserialize)]
struct Piece {
    token: Option<String>,
    /// The piece as UTF-8. When a letter is cut in two, only this says which one it is.
    bytes: Option<Vec<u8>>,
    /// The natural logarithm of the piece's probability: 0 is sure.
    logprob: Option<f64>,
}

impl Piece {
    fn text(&self) -> &[u8] {
        let bytes = self.bytes.as_deref().filter(|bytes| !bytes.is_empty());
        // A piece that says nothing of itself is an unknown letter.
        bytes.unwrap_or_else(|| self.token.as_deref().unwrap_or("\u{fffd}").as_bytes())
    }
}

/// The signs that change an amount: percent, minus, currency.
fn changes_an_amount(c: char) -> bool {
    matches!(c, '%' | '٪' | '‰' | '-' | '−' | '–' | '$' | '¢' | '£' | '¤' | '¥' | '﷼' | '\u{20A0}'..='\u{20CF}')
}

/// For every byte of the text whether it is part of what was said: a letter, a digit, a mark between two digits, or a sign
/// beside one that changes the amount. What is no whole character may be a letter, so it counts.
fn said(text: &[u8]) -> Vec<bool> {
    let mut chars = Vec::new();
    for chunk in text.utf8_chunks() {
        chars.extend(chunk.valid().chars().map(|c| (c, c.len_utf8())));
        chars.push((char::REPLACEMENT_CHARACTER, chunk.invalid().len()));
    }
    chars.retain(|(_, bytes)| *bytes > 0);
    let digit = |at: Option<usize>| at.and_then(|at| chars.get(at)).is_some_and(|(c, _)| c.is_numeric());
    let mut said = Vec::with_capacity(text.len());
    for (at, (c, bytes)) in chars.iter().enumerate() {
        let (before, after) = (digit(at.checked_sub(1)), digit(Some(at + 1)));
        let in_a_number = (before && after && !c.is_whitespace()) || ((before || after) && changes_an_amount(*c));
        let counts = c.is_alphanumeric() || *c == char::REPLACEMENT_CHARACTER || in_a_number;
        said.extend(std::iter::repeat_n(counts, *bytes));
    }
    said
}

/// How sure the model was of the whole clip: as sure as of its weakest piece. Only pieces with a part of what was [`said`]
/// count. None when there is none, or when one has no probability, or a number that is none.
fn clip_confidence(pieces: &[Piece]) -> Option<f64> {
    let text: Vec<u8> = pieces.iter().flat_map(Piece::text).copied().collect();
    let said = said(&text);
    let (mut sure, mut end) = (Vec::new(), 0);
    for piece in pieces {
        let start = end;
        end += piece.text().len();
        if said[start..end].contains(&true) {
            sure.push(Some(piece.logprob.filter(|logprob| *logprob <= 0.0)?.exp()));
        }
    }
    lowest(sure)
}

impl From<Transcript> for Answer {
    fn from(transcript: Transcript) -> Self {
        let confidence = clip_confidence(&transcript.logprobs.unwrap_or_default());
        Answer { text: transcript.text.trim().to_owned(), words: Vec::new(), confidence }
    }
}

/// The answer without a Hindi letter: Urdu speech is written in Urdu letters, or the answer is empty. In a line of another language such
/// letters are none of its words.
fn in_letters_of_the_line(answer: Answer, language: &str, names: &[String]) -> Answer {
    if !has_hindi_letters(&answer.text) {
        return answer;
    }
    let urdu = if language == "ur" { for_a_vote(&answer.text, names) } else { None };
    urdu.map_or_else(Answer::default, |text| Answer { text, ..answer })
}

impl Driver for GptTranscribe {
    fn send(&self, call: Call) -> Pending<'_, Result<Answer, EngineError>> {
        Box::pin(async move {
            // `include[]` only works with `json`.
            let mut form = Form::new().text("model", self.model).text("response_format", "json").text("include[]", "logprobs");
            for code in call.language.codes() {
                form = form.text("languages[]", code.to_owned());
            }
            for term in &call.terms.0 {
                form = form.text("keywords[]", term.clone());
            }
            // The vendor knows the format by the file's name and its content type.
            let form = form.part("file", file_part(call.clip.wav(), "audio/wav", "clip.wav")?);
            let transcript: Transcript = self.http.json(self.http.post("/v1/audio/transcriptions").multipart(form)).await?;
            // Urdu in Hindi letters may be called Hindi too. That is no other language, only other letters.
            let is_urdu = call.language.code == "ur" && has_hindi_letters(&transcript.text);
            let named = transcript.languages.iter().flatten().filter_map(|spoken| spoken.code.as_deref());
            call.language.agrees(named.filter(|name| !(is_urdu && Language::new(name, false).code == "hi")))?;
            Ok(in_letters_of_the_line(transcript.into(), &call.language.code, &call.terms.0))
        })
    }
}
