//! Microsoft's MAI-Transcribe in Azure Speech: one request to the fast transcription API, one answer, with word times.
//! MAI-Transcribe-2 is the usual model; 2.5 has to be named in the settings, and gets test sound only.
//!
//! Read on 25 Dec 2026:
//! - <https://learn.microsoft.com/en-us/azure/ai-services/speech-service/mai-transcribe> (updated 16 Dec: the request,
//!   languages, regions) and
//!   <https://learn.microsoft.com/en-us/rest/api/speechtotext/transcriptions/transcribe?view=rest-speechtotext-2025-10-15>
//!   (the address, the answer's fields, 2 hours and 250 MB for one file: the smallest limit on these pages);
//! - <https://microsoft.ai/pdf/MAI-Transcribe-2.5-Model-Card-Memo.pdf> (1 Dec: a real answer, the price);
//! - <https://learn.microsoft.com/en-us/azure/ai-services/speech-service/llm-speech> and
//!   <https://learn.microsoft.com/en-us/azure/ai-services/speech-service/fast-transcription-create> (what else the same
//!   API takes, and its usual values);
//! - <https://learn.microsoft.com/en-us/azure/ai-services/speech-service/speech-services-quotas-and-limits> and
//!   <https://learn.microsoft.com/en-us/azure/foundry/responsible-ai/speech-service/speech-to-text/data-privacy-security>;
//! - <https://azure.microsoft.com/en-us/pricing/details/speech/> and the price list at <https://prices.azure.com>.
//!
//! What they say:
//! - 2.5 is a public preview, and a preview may not get personal data. MAI-Transcribe-2 is released; it does not hear
//!   Welsh, Croatian, Javanese, Burmese and Serbian, which 2.5 does.
//! - 600 requests a minute and 100 hours of sound a day for one resource.
//! - Sound and text are not stored after the answer, so there is nothing to delete.
//! - `modelOptions` stands inside `enhancedMode`.
//! - `locales` takes one language and is "a very strong hint". Two languages in one sentence are heard "automatically",
//!   without a setting, so the request is the same when English is mixed in.
//! - `profanityFilterMode` is `Masked` when it is left out: words would come back as asterisks.
//! - There is no confidence for a word. The one of a phrase is 0 in the model card's answer, four times out of four, and
//!   the page on `enhancedMode` says that it "isn't available and is always `0`". So 0 is none here, never "very unsure".
//! - `combinedPhrases` holds the whole text, with a line end between its phrases.
//! - The names list may have 10,000 words. Ten names are our own limit: long lists make an engine hear names nobody said.
//! - The time is billed in steps of a second.
//!
//! Not confirmed on these pages:
//! - the hosts by region for this model: the REST reference and the regions page name them, but every example with this
//!   model has a host with the resource's own name;
//! - whether English words inside Arabic or Urdu stay English when `locales` names that language: the page's examples of
//!   two languages in one sentence are Hinglish and Spanglish;
//! - `profanityFilterMode` for 2.5: the table that lists it has a column for MAI-Transcribe-2 only;
//! - an answer of this model with word times. The fields are the REST reference's; its words may be written in another way
//!   than the text (small letters, a comma on its own);
//! - how spoken numbers are written: there is no setting for them;
//! - the answer to a clip without speech, a shortest clip, and how Arabic dialects are heard.

use std::sync::Arc;

use reqwest::multipart::Form;
use serde::Deserialize;
use serde_json::json;

use crate::engine::{Answer, Call, Driver, Pending, Word, confidence, millis};
use crate::error::EngineError;
use crate::http::{Auth, Http, file_part};
use crate::info::{Build, Info, Kind, Region, Setup};
use crate::price::{Price, Rate};
use crate::privacy::{Deletes, Keeps, Privacy};
use crate::quota::Quota;
use crate::terms::TermRules;

pub static INFO: Info = Info {
    id: "mai-2.5",
    kind: Kind::Engine,
    vendor: "Microsoft",
    // No sentence on training was found that names Speech.
    privacy: Privacy { keeps: Some(Keeps::Nothing), trains: None, deletes: Some(Deletes::Nothing), on_our_page: true },
    trains_unless_opted_out: false,
    quota: Quota { a_minute: Some(600), ..Quota::UNKNOWN },
    previews: &["MAI-Transcribe-2.5"],
    family: "microsoft",
    models: &["MAI-Transcribe-2", "MAI-Transcribe-2.5"],
    regions: &[
        Region { name: "southeastasia", base: "https://southeastasia.api.cognitive.microsoft.com" },
        Region { name: "centralindia", base: "https://centralindia.api.cognitive.microsoft.com" },
        Region { name: "centralus", base: "https://centralus.api.cognitive.microsoft.com" },
        Region { name: "eastus", base: "https://eastus.api.cognitive.microsoft.com" },
        Region { name: "northeurope", base: "https://northeurope.api.cognitive.microsoft.com" },
        Region { name: "swedencentral", base: "https://swedencentral.api.cognitive.microsoft.com" },
        Region { name: "westeurope", base: "https://westeurope.api.cognitive.microsoft.com" },
        Region { name: "westus", base: "https://westus.api.cognitive.microsoft.com" },
        Region { name: "westus2", base: "https://westus2.api.cognitive.microsoft.com" },
    ],
    // What both models hear: the list of MAI-Transcribe-2.
    languages: &[
        "af", "ar", "as", "az", "bg", "bn", "bs", "ca", "cs", "da", "de", "el", "en", "es", "et", "fa", "fi",
        "fil", "fr", "gl", "gu", "he", "hi", "hu", "hy", "id", "is", "it", "ja", "kk", "kn", "ko", "lt",
        "lv", "mk", "ml", "mr", "ms", "nb", "ne", "nl", "or", "pa", "pl", "pt", "ro", "ru", "sk", "sl",
        "sv", "sw", "ta", "te", "th", "tr", "uk", "ur", "vi", "yue", "zh",
    ],
    options: &[
        ("enhancedMode.modelOptions.transcribeStyle", "verbatim"),
        ("enhancedMode.modelOptions.timestamps", "word"),
        ("profanityFilterMode", "None"),
        ("locales", "the language of the clip alone, also when English is mixed in"),
        ("phrases[].confidence", "the lowest one; none when a phrase has none or 0"),
        ("audio", "audio/wav"),
    ],
    key_env: "AZURE_SPEECH_KEY",
    auth: Auth { header: "ocp-apim-subscription-key", prefix: "" },
    terms: TermRules::up_to(10),
    min_ms: 0,
    max_ms: 2 * 60 * 60 * 1000 - 1,
    keeps_copy: false,
    price: Price {
        rate: Rate::Steps { per_hour: 540_000, step_ms: 1_000 },
        // From the price list at prices.azure.com. The offer: a footnote on this page.
        note: "MAI-Transcribe-2 on the price list, with an offer until 2026-12-31; 2.5 is 0.10 USD an hour in its preview, so \
               its cost is counted too high here",
        page: "https://azure.microsoft.com/en-us/pricing/details/speech/",
        read_on: "2026-12-25",
    },
    build: Build::Engine(|setup| Arc::new(MaiTranscribe::new(setup))),
};

const PATH: &str = "/speechtotext/transcriptions:transcribe?api-version=2025-10-15";

/// The API's own examples have a comma as a word of its own. `%` or `$` is no such mark: it is spoken.
const MARKS: &str = ".,;:!?…،؛؟۔";

struct MaiTranscribe {
    http: Http,
    model: &'static str,
}

impl MaiTranscribe {
    fn new(Setup { http, model }: Setup) -> Self {
        MaiTranscribe { http, model }
    }
}

#[derive(Deserialize)]
#[serde(rename_all = "camelCase")]
struct Transcript {
    /// The whole text, once for each channel. A clip has one.
    combined_phrases: Vec<WholeText>,
    phrases: Option<Vec<Phrase>>,
}

#[derive(Deserialize)]
struct WholeText {
    text: String,
}

#[derive(Deserialize)]
struct Phrase {
    text: String,
    locale: Option<String>,
    words: Option<Vec<HeardWord>>,
    confidence: Option<f64>,
}

#[derive(Deserialize)]
#[serde(rename_all = "camelCase")]
struct HeardWord {
    text: String,
    /// From the start of the clip, not of the phrase.
    offset_milliseconds: Option<f64>,
    duration_milliseconds: Option<f64>,
}

impl From<Transcript> for Answer {
    fn from(transcript: Transcript) -> Self {
        let phrases = transcript.phrases.unwrap_or_default();
        let mut text = one_line(transcript.combined_phrases.iter().map(|whole| whole.text.as_str()));
        if text.is_empty() {
            // Never "no words" while there are some.
            text = one_line(phrases.iter().map(|phrase| phrase.text.as_str()));
        }
        // One phrase without a confidence leaves the whole clip without one.
        let sure = phrases.iter().map(|phrase| confidence(phrase.confidence).filter(|sure| *sure > 0.0));
        let confidence = sure.collect::<Option<Vec<_>>>().and_then(|all| all.into_iter().reduce(f64::min));
        // Words of one phrase only would look as if nothing was said in the others: then the text alone counts.
        let words = phrases.into_iter().map(words_of).collect::<Option<Vec<_>>>().unwrap_or_default().concat();
        Answer { text, words, confidence }
    }
}

fn one_line<'a>(texts: impl Iterator<Item = &'a str>) -> String {
    texts.flat_map(str::split_whitespace).collect::<Vec<_>>().join(" ")
}

/// A phrase's words with their places in the clip; `None` when a place is missing.
fn words_of(phrase: Phrase) -> Option<Vec<Word>> {
    let heard = phrase.words.unwrap_or_default();
    if heard.is_empty() && !phrase.text.trim().is_empty() {
        return None;
    }
    let mut words: Vec<Word> = Vec::with_capacity(heard.len());
    for word in heard {
        let start_ms = millis(word.offset_milliseconds?);
        let end_ms = start_ms.saturating_add(millis(word.duration_milliseconds?));
        match words.last_mut() {
            // A mark has no sound, so the word before keeps its times.
            Some(before) if word.text.chars().all(|c| MARKS.contains(c)) => before.text.push_str(&word.text),
            _ => words.push(Word { text: word.text, start_ms, end_ms, confidence: None }),
        }
    }
    Some(words)
}

impl Driver for MaiTranscribe {
    fn send(&self, call: Call) -> Pending<'_, Result<Answer, EngineError>> {
        Box::pin(async move {
            let mut definition = json!({
                "enhancedMode": {
                    "enabled": true,
                    "model": self.model,
                    "modelOptions": {"timestamps": "word", "transcribeStyle": "verbatim"},
                },
                "locales": [call.language.code],
                "profanityFilterMode": "None",
            });
            if !call.terms.0.is_empty() {
                definition["phraseList"] = json!({"phrases": call.terms.0});
            }
            let form = Form::new()
                .part("audio", file_part(call.clip.wav(), "audio/wav", "clip.wav")?)
                .text("definition", definition.to_string());
            let transcript: Transcript = self.http.json(self.http.post(PATH).multipart(form)).await?;
            // A second one would write the text twice.
            if transcript.combined_phrases.len() > 1 {
                return Err(EngineError::BadAnswer);
            }
            call.language.agrees(transcript.phrases.iter().flatten().filter_map(|phrase| phrase.locale.as_deref()))?;
            Ok(transcript.into())
        })
    }
}
