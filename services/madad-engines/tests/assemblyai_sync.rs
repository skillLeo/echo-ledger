//! AssemblyAI's Sync API: the exact request, and what is made of its answer. Every sentence is invented.
#![allow(clippy::unwrap_used)]

use madad_engines::testing::{Contract, PretendVendor, Reply, check_engine, clip, option, terms};
use madad_engines::{Ask, EngineError, Heard, Settings, Word};
use serde_json::json;

const ROUTE: &str = "POST /v1/transcribe";
const GOOD: &str = r#"{
    "text": "السعر سبعة آلاف ريال",
    "words": [
        {"text": "السعر", "start": 120, "end": 480, "confidence": 0.97},
        {"text": "سبعة", "start": 500, "end": 790, "confidence": 0.61},
        {"text": "آلاف", "start": 800, "end": 1010, "confidence": 0.94},
        {"text": "ريال", "start": 1020, "end": 1190, "confidence": 0.99}
    ],
    "confidence": 0.88,
    "audio_duration_ms": 1200,
    "session_id": "0b0f7a52-6f0c-4a57-9c39-4f0c5f3d2a11",
    "request_time_ms": 214.5
}"#;

#[tokio::test]
async fn it_keeps_to_the_contract() {
    check_engine(&Contract { engine: "assemblyai-sync", language: "ar", not_heard: "sw", before: &[], route: ROUTE, good: GOOD }).await;
}

#[tokio::test]
async fn the_request_is_the_one_the_page_describes() {
    let vendor = PretendVendor::start().await;
    vendor.on(ROUTE, Reply::json(GOOD));
    let (clip, names) = (clip(1_200), terms(&["خالد", "nine thousand", "Al Noor Trading"]));
    let heard = vendor.engine("assemblyai-sync").hear(&clip, &Ask::new("ar", &names)).await.unwrap();
    assert_eq!(heard.terms_dropped, 1);

    let request = vendor.one(ROUTE);
    assert_eq!(request.header("authorization"), madad_engines::testing::KEY, "the key alone, without Bearer");
    assert_eq!(request.header("x-aai-model"), "universal-3-6-pro");
    let parts = request.parts();
    assert_eq!(parts.iter().map(|part| part.name.as_str()).collect::<Vec<_>>(), ["config", "audio"], "the config comes first");
    assert_eq!((parts[0].mime.as_str(), parts[1].mime.as_str()), ("application/json", "audio/pcm"));
    assert_eq!(
        parts[0].json(),
        json!({
            "language_codes": ["ar"],
            "timestamps": true,
            "sample_rate": 16000,
            "channels": 1,
            "keyterms_prompt": ["خالد", "Al Noor Trading"],
        })
    );
    assert_eq!(parts[1].body, clip.pcm(), "raw 16-bit samples, no WAV header");
    // What the engine's row says of the request.
    assert_eq!(parts[0].json()["timestamps"].to_string(), option("assemblyai-sync", "timestamps"));
    assert_eq!(parts[1].mime, option("assemblyai-sync", "audio"));
}

#[tokio::test]
async fn english_inside_names_both_languages_and_no_names_send_no_list() {
    let vendor = PretendVendor::start().await;
    vendor.always(ROUTE, Reply::json(GOOD));
    let engine = vendor.engine("assemblyai-sync");
    for (ask, codes) in [
        (Ask::new("ur", &[]).with_english(true), json!(["ur", "en"])),
        (Ask::new("ar-mixed", &[]), json!(["ar", "en"])),
        (Ask::new("ur-Latn", &[]), json!(["ur"])),
        (Ask::new("en", &[]), json!(["en"])),
    ] {
        engine.hear(&clip(500), &ask).await.unwrap();
        let config = vendor.requests().pop().unwrap().part("config").json();
        assert_eq!(config["language_codes"], codes);
        assert_eq!(config.get("keyterms_prompt"), None);
    }
}

#[tokio::test]
async fn words_times_confidence_and_cost_come_back() {
    let vendor = PretendVendor::start().await;
    vendor.on(ROUTE, Reply::json(GOOD));
    let heard = vendor.engine("assemblyai-sync").hear(&clip(1_200), &Ask::new("ar", &[])).await.unwrap();
    let word = |text: &str, start_ms, end_ms, confidence| Word { text: text.into(), start_ms, end_ms, confidence: Some(confidence) };
    let ms = heard.ms;
    assert_eq!(
        heard,
        Heard {
            engine: "assemblyai-sync",
            model: "universal-3-6-pro",
            text: "السعر سبعة آلاف ريال".into(),
            words: vec![word("السعر", 120, 480, 0.97), word("سبعة", 500, 790, 0.61), word("آلاف", 800, 1010, 0.94), word("ريال", 1020, 1190, 0.99)],
            confidence: Some(0.61), // the weakest word, not the vendor's 0.88 for the whole clip
            ms,
            billed_ms: 1_200,
            cost_micro_usd: 100, // 1.2 s at 0.30 USD an hour
            terms_dropped: 0,
        }
    );
}

async fn heard(answer: &str) -> Result<Heard, EngineError> {
    let vendor = PretendVendor::start().await;
    vendor.on(ROUTE, Reply::json(answer));
    vendor.engine("assemblyai-sync").hear(&clip(1_200), &Ask::new("ur", &[])).await
}

#[tokio::test]
async fn silence_is_an_answer_too() {
    for answer in [r#"{"text": "", "words": [], "confidence": null}"#, r#"{"text": "", "words": null, "confidence": null}"#, r#"{"text": ""}"#] {
        let silent = heard(answer).await.unwrap();
        assert_eq!((silent.text.as_str(), silent.words.len(), silent.confidence), ("", 0, None));
    }
}

#[tokio::test]
async fn nothing_is_made_up_when_the_vendor_leaves_it_out() {
    let no_confidence = heard(r#"{"text": "جی ہاں", "words": [{"text": "جی", "start": 0, "end": 90}, {"text": "ہاں", "start": 95, "end": 200, "confidence": 7}]}"#).await.unwrap();
    assert_eq!(no_confidence.confidence, None);
    assert_eq!(no_confidence.words.iter().map(|word| word.confidence).collect::<Vec<_>>(), [None, None], "7 is no confidence");

    let no_times = heard(r#"{"text": "جی ہاں", "words": [{"text": "جی", "start": 0, "end": 90}, {"text": "ہاں", "confidence": 0.9}], "confidence": 0.9}"#).await.unwrap();
    assert_eq!((no_times.text.as_str(), no_times.words.len()), ("جی ہاں", 0), "no made-up places: the text alone counts");
}

#[tokio::test]
async fn a_clip_over_twenty_minutes_is_not_sent() {
    let vendor = PretendVendor::start().await;
    let engine = vendor.engine_with("assemblyai-sync", &Settings::on());
    let long = clip(20 * 60 * 1000 + 1);
    assert_eq!(engine.hear(&long, &Ask::new("en", &[])).await.err(), Some(EngineError::TooLarge));
    assert!(vendor.requests().is_empty());
}
