//! Whisper large v3 at Groq: one request, one answer, with word times but no confidence for a word.
//!
//! Read on 25 Dec 2026: <https://console.groq.com/docs/speech-to-text>,
//! <https://console.groq.com/docs/api-reference#audio-transcription>,
//! <https://console.groq.com/docs/model/whisper-large-v3>, <https://console.groq.com/docs/rate-limits>,
//! <https://console.groq.com/docs/your-data> and <https://console.groq.com/docs/deprecations>.
//!
//! - Nothing to delete: sound and text are not kept, but for logs of up to 30 days when the vendor looks into a fault or
//!   abuse. An account can turn that off in its Data Controls. Do that before a real call goes there.
//! - It trains on nothing: "Groq is not permitted to use Inputs or Outputs for training or fine-tuning any AI Model Services
//!   or other models" (Services Agreement, 4.2, of 22 June 2026: <https://console.groq.com/docs/legal/services-agreement>).
//!   Neither page makes a difference between the plans.
//! - Every call bills at least 10 s.
//! - The base limits of the Developer plan are 10 calls a minute, 100 calls and 7,200 s of sound a day, for the whole
//!   organization: a clip takes its place from everything else there. Look at the account's own limits before this engine
//!   gets a place in a row.
//! - There is no list for names, only `prompt`, with at most 224 tokens in the language of the sound. So the names alone
//!   go there, and fewer than elsewhere: Arabic and Urdu take about one token for two letters.
//! - Whisper writes text where nobody speaks: a stock phrase, a loop, or its prompt. A part that Whisper's own numbers
//!   mark as that is left out, by the limits of its reference decoder (openai/whisper, `transcribe.py`). An answer that
//!   only says the prompt back is no answer.
//! - It names the language it heard, but mostly the one it was asked for. Asked for Arabic, it can still write what was said
//!   in English words. Such a text is no answer: the letters show it.
//! - `avg_logprob` and `no_speech_prob` belong to a whole part of the text: no word gets its confidence from them.
//! - Not confirmed on the vendor's pages: the fields of `words` (our own calls have `word`, `start`, `end`), what a longer
//!   prompt does, and how Arabic and Urdu are heard. There is no setting for spoken numbers or for filler words.

use std::sync::Arc;

use madad_core::text;
use reqwest::multipart::Form;
use serde::Deserialize;

use crate::engine::{Answer, Call, Driver, Pending, Word, millis};
use crate::error::EngineError;
use crate::http::{Auth, Http, file_part};
use crate::info::{Build, Info, Kind, Region, Setup};
use crate::price::{Price, Rate};
use crate::privacy::{Deletes, Keeps, Privacy};
use crate::quota::Quota;
use crate::terms::TermRules;

pub static INFO: Info = Info {
    id: "groq-whisper",
    kind: Kind::Engine,
    vendor: "Groq",
    // Normally it keeps nothing; the days are for faults and abuse.
    privacy: Privacy { keeps: Some(Keeps::Days(30)), trains: Some(false), deletes: Some(Deletes::Nothing), on_our_page: true },
    trains_unless_opted_out: false,
    // The base plan's; the account's own page says what counts.
    quota: Quota { a_minute: Some(10), a_day: Some(100), ..Quota::UNKNOWN },
    previews: &[],
    family: "whisper",
    models: &["whisper-large-v3", "whisper-large-v3-turbo"],
    regions: &[
        Region { name: "global", base: "https://api.groq.com" },
    ],
    // The vendor names no list of languages; more codes follow when a test bench has heard them.
    languages: &["ar", "en", "ur"],
    options: &[
        ("response_format", "verbose_json"),
        ("timestamp_granularities[]", "word, segment"),
        ("temperature", "0"),
        ("prompt", "the names alone"),
        ("file", "audio/wav"),
    ],
    key_env: "GROQ_API_KEY",
    auth: Auth { header: "authorization", prefix: "Bearer " },
    terms: TermRules { max_chars: 300, ..TermRules::up_to(20) },
    min_ms: 10,
    max_ms: 13 * 60 * 1000,
    keeps_copy: false,
    price: Price {
        rate: Rate::Sound { per_hour: 111_000, min_billed_ms: 10_000, terms_per_hour: 0, per_term: 0 },
        note: "the price of large-v3; turbo costs 40000 an hour",
        page: "https://console.groq.com/docs/model/whisper-large-v3",
        read_on: "2026-12-25",
    },
    build: Build::Engine(|setup| Arc::new(GroqWhisper::new(setup))),
};

struct GroqWhisper {
    http: Http,
    model: &'static str,
}

impl GroqWhisper {
    fn new(Setup { http, model }: Setup) -> Self {
        GroqWhisper { http, model }
    }
}

#[derive(Deserialize)]
struct Transcript {
    language: Option<String>,
    text: String,
    words: Option<Vec<HeardWord>>,
    segments: Option<Vec<Segment>>,
}

/// Times in seconds from the start of the clip.
#[derive(Deserialize)]
struct HeardWord {
    word: String,
    start: Option<f64>,
    end: Option<f64>,
}

/// A part of the text, with Whisper's numbers for it.
#[derive(Deserialize)]
struct Segment {
    text: String,
    start: Option<f64>,
    end: Option<f64>,
    avg_logprob: Option<f64>,
    no_speech_prob: Option<f64>,
    compression_ratio: Option<f64>,
}

impl Segment {
    /// Text for silence, or a loop.
    fn is_made_up(&self) -> bool {
        let silence = self.no_speech_prob.is_some_and(|p| p > 0.6) && self.avg_logprob.is_some_and(|p| p < -1.0);
        silence || self.compression_ratio.is_some_and(|ratio| ratio > 2.4)
    }

    fn holds(&self, word: &Word) -> bool {
        let middle = word.start_ms.midpoint(word.end_ms);
        self.start.zip(self.end).is_some_and(|(start, end)| (ms(start)..=ms(end)).contains(&middle))
    }
}

fn ms(seconds: f64) -> u64 {
    millis(seconds * 1000.0)
}

impl From<Transcript> for Answer {
    fn from(transcript: Transcript) -> Self {
        let words = transcript.words.unwrap_or_default().into_iter().map(|word| {
            let (start_ms, end_ms) = (ms(word.start?), ms(word.end?));
            Some(Word { text: word.word.trim().to_owned(), start_ms, end_ms, confidence: None })
        });
        // Without a place in the clip a word cannot be compared: then the text alone counts.
        let mut words = words.collect::<Option<Vec<_>>>().unwrap_or_default();
        let mut text = transcript.text.trim().to_owned();
        let (made_up, heard): (Vec<_>, Vec<_>) = transcript.segments.unwrap_or_default().into_iter().partition(Segment::is_made_up);
        if !made_up.is_empty() {
            text = heard.iter().map(|segment| segment.text.trim()).collect::<Vec<_>>().join(" ");
            words.retain(|word| heard.iter().any(|segment| segment.holds(word)));
        }
        Answer { text, words, confidence: None }
    }
}

/// Whether a text in Arabic or Urdu has more Latin letters than its own. English words inside a sentence are usual.
fn is_in_latin_letters(text: &str, language: &str) -> bool {
    let count = |is: fn(&char) -> bool| text.chars().filter(|c| c.is_alphabetic()).filter(is).count();
    let latin = count(|c| *c <= '\u{024F}');
    let own = count(|c| matches!(*c, '\u{0600}'..='\u{077F}' | '\u{FB50}'..='\u{FDFF}' | '\u{FE70}'..='\u{FEFF}'));
    matches!(language, "ar" | "ur") && latin > own
}

/// Whether `said` is the prompt said back: the words of the names in the order they were sent, from any of them on and
/// round again, and nothing else. One name out of several is not: somebody may have said just that.
fn is_the_prompt(said: &str, names: &[String], language: &str) -> bool {
    let said = text::tokens(said, language);
    let sent: Vec<(usize, String)> =
        names.iter().enumerate().flat_map(|(at, name)| text::tokens(name, language).into_iter().map(move |token| (at, token.word))).collect();
    if said.is_empty() {
        return false;
    }
    (0..sent.len()).any(|from| {
        let mut round = sent.iter().cycle().skip(from).take(said.len());
        let several = said.len() >= sent.len() || sent[from].0 != sent[(from + said.len() - 1) % sent.len()].0;
        several && said.iter().all(|token| round.next().is_some_and(|(_, word)| *word == token.word))
    })
}

impl Driver for GroqWhisper {
    fn send(&self, call: Call) -> Pending<'_, Result<Answer, EngineError>> {
        Box::pin(async move {
            let (language, names) = (&call.language.code, &call.terms.0);
            let mut form = Form::new()
                .text("model", self.model)
                .text("language", language.clone())
                .text("response_format", "verbose_json")
                .text("timestamp_granularities[]", "word")
                .text("timestamp_granularities[]", "segment")
                .text("temperature", "0");
            if !names.is_empty() {
                form = form.text("prompt", format!("{}.", names.join(", ")));
            }
            let form = form.part("file", file_part(call.clip.wav(), "audio/wav", "clip.wav")?);
            let transcript: Transcript = self.http.json(self.http.post("/openai/v1/audio/transcriptions").multipart(form)).await?;
            call.language.agrees(transcript.language.as_deref())?;
            let answer = Answer::from(transcript);
            if is_the_prompt(&answer.text, names, language) {
                return Ok(Answer { text: String::new(), words: Vec::new(), confidence: None });
            }
            if is_in_latin_letters(&answer.text, language) {
                return Err(EngineError::BadAnswer);
            }
            Ok(answer)
        })
    }
}
