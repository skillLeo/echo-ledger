//! Munsit, Arabic with English inside: the exact request, what is made of its answer, and that the vendor's copy is
//! deleted after use. Every sentence is invented.
#![allow(clippy::unwrap_used)]

use std::time::Duration;

use madad_engines::testing::{Contract, KEY, PretendVendor, Reply, check_engine, clip, option, terms};
use madad_engines::{Ask, EngineError, Heard, Settings, Word, registry};

const ROUTE: &str = "POST /api/v1/audio/transcribe";
const DELETE: &str = "DELETE /api/v1/history/speech-to-text/3d1c8a52-0b6e-4f27-8a90-5e4b7c21d9f6";
const GOOD: &str = r#"{
    "statusCode": 200,
    "data": {
        "transcriptionId": "3d1c8a52-0b6e-4f27-8a90-5e4b7c21d9f6",
        "transcription": "خلنا نأجل ال meeting ليوم الأحد",
        "duration": 2.4,
        "timestamps": [
            {"word": "خلنا", "start": 0.12, "end": 0.4, "confidence": 0.95},
            {"word": "نأجل", "start": 0.44, "end": 0.81, "confidence": 0.9},
            {"word": "ال", "start": 0.83, "end": 0.95, "confidence": 0.71},
            {"word": "meeting", "start": 0.96, "end": 1.38, "confidence": 0.88},
            {"word": "ليوم", "start": 1.5, "end": 1.8, "confidence": 0.93},
            {"word": "الأحد", "start": 1.82, "end": 2.305, "confidence": 0.64}
        ],
        "summary": "",
        "stats": {"fileName": "clip.wav", "creditsConsumed": 4}
    },
    "message": "Success"
}"#;
/// Longer than all tries of a delete.
const SOON: Duration = Duration::from_secs(60);

async fn vendor() -> PretendVendor {
    let vendor = PretendVendor::start().await;
    vendor.always(ROUTE, Reply::json(GOOD));
    vendor.always(DELETE, Reply::status(200));
    vendor
}

fn deletes(vendor: &PretendVendor) -> Vec<String> {
    vendor.lines().into_iter().filter(|line| line.starts_with("DELETE")).collect()
}

/// What is made of this answer, the deletes after it, and how many copies may be left at the vendor.
async fn heard(data: &str) -> (Result<Heard, EngineError>, Vec<String>, u64) {
    let vendor = vendor().await;
    vendor.on(ROUTE, Reply::json(&format!(r#"{{"statusCode": 200, "data": {data}, "message": "Success"}}"#)));
    let engine = vendor.engine("munsit-en-ar");
    let heard = engine.hear(&clip(2_400), &Ask::new("ar-mixed", &[])).await;
    assert_eq!(engine.copies_gone(SOON).await, engine.copies_left() == 0, "all gone, or one may be left");
    (heard, deletes(&vendor), engine.copies_left())
}

#[tokio::test]
async fn it_keeps_to_the_contract() {
    for language in ["ar", "en"] {
        check_engine(&Contract { engine: "munsit-en-ar", language, not_heard: "ur", before: &[], route: ROUTE, good: GOOD }).await;
    }
}

#[tokio::test]
async fn the_request_is_the_one_the_page_describes() {
    let vendor = vendor().await;
    let (clip, names) = (clip(2_400), terms(&["خالد", "15 January", "Al Noor Trading"]));
    let heard = vendor.engine("munsit-en-ar").hear(&clip, &Ask::new("ar-mixed", &names)).await.unwrap();
    assert_eq!(heard.terms_dropped, 1);

    let request = vendor.one(ROUTE);
    assert_eq!(request.header("x-api-key"), KEY, "the key alone");
    let parts = request.parts();
    let names: Vec<_> = parts.iter().map(|part| part.name.as_str()).collect();
    assert_eq!(names, ["file", "model", "return_timestamps", "return_confidence", "language", "hotwords"], "these fields and no other");
    assert_eq!((parts[0].mime.as_str(), parts[0].file_name.as_deref()), ("audio/wav", Some("clip.wav")));
    assert_eq!(parts[0].body, clip.wav(), "a WAV with its header");
    assert_eq!(parts[1].text(), "munsit-en-ar", "left out, it is the model for Arabic alone");
    assert_eq!((parts[2].text().as_str(), parts[3].text().as_str()), ("true", "true"), "left out, both are off with this model");
    assert_eq!(parts[4].text(), "ar");
    assert_eq!(parts[5].text(), "خالد,Al Noor Trading", "one text, parted by commas");
    assert!(parts[1..].iter().all(|part| part.mime.is_empty()), "plain fields");
    // What the engine's row says of the request.
    assert_eq!(parts[2].text(), option("munsit-en-ar", "return_timestamps"));
    assert_eq!(parts[3].text(), option("munsit-en-ar", "return_confidence"));
    assert_eq!(parts[0].mime, option("munsit-en-ar", "file"));
}

#[tokio::test]
async fn the_main_language_is_named_also_with_english_inside() {
    let vendor = vendor().await;
    let engine = vendor.engine("munsit-en-ar");
    for (ask, language) in [
        (Ask::new("ar", &[]), "ar"),
        // `auto` is for an even mix: the page says that mostly Arabic with some English is heard better with `ar`.
        (Ask::new("ar-mixed", &[]), "ar"),
        (Ask::new("ar", &[]).with_english(true), "ar"),
        // A value the vendor does not know (`ar-AE`, `EN`) is no error; it silently takes `auto`.
        (Ask::new("ar-AE", &[]), "ar"),
        (Ask::new("en", &[]), "en"),
        (Ask::new("EN-gb", &[]).with_english(true), "en"),
    ] {
        engine.hear(&clip(500), &ask).await.unwrap();
        let requests = vendor.requests();
        let request = requests.iter().rfind(|request| request.line == ROUTE).unwrap();
        assert_eq!(request.texts("language"), [language], "{ask:?}");
        assert_eq!(request.texts("hotwords"), [""; 0], "no names, no list");
    }
}

#[tokio::test]
async fn twenty_words_of_names_are_sent_and_not_twenty_names() {
    let vendor = vendor().await;
    // Three words each: six names are 18 words, a seventh would be cut in the middle by the vendor.
    let names: Vec<String> = ('a'..='h').map(|letter| format!("Al Noor{letter} Trading")).chain(terms(&["Khalid", "Noor", "Riyadh"])).collect();
    let heard = vendor.engine("munsit-en-ar").hear(&clip(500), &Ask::new("ar", &names)).await.unwrap();
    let sent = vendor.one(ROUTE).part("hotwords").text();
    let expected: Vec<&str> = names[..6].iter().chain(&names[8..10]).map(String::as_str).collect();
    assert_eq!(sent.split(',').collect::<Vec<_>>(), expected, "the likeliest first, then what still fits");
    assert_eq!(sent.split([',', ' ']).count(), 20);
    assert_eq!(heard.terms_dropped, 3);

    let with_comma = terms(&["Noor, Trading", "النور، للتجارة", "Khalid"]);
    vendor.engine("munsit-en-ar").hear(&clip(500), &Ask::new("ar", &with_comma)).await.unwrap();
    let requests = vendor.requests();
    let last = requests.iter().rfind(|request| request.line == ROUTE).unwrap();
    assert_eq!(last.texts("hotwords"), ["Khalid"], "a name with a comma would become two");
}

#[tokio::test]
async fn words_times_confidence_and_cost_come_back() {
    let vendor = vendor().await;
    let heard = vendor.engine("munsit-en-ar").hear(&clip(2_400), &Ask::new("ar-mixed", &[])).await.unwrap();
    let word = |text: &str, start_ms, end_ms, confidence| Word { text: text.into(), start_ms, end_ms, confidence: Some(confidence) };
    let ms = heard.ms;
    assert_eq!(
        heard,
        Heard {
            engine: "munsit-en-ar",
            model: "munsit-en-ar",
            text: "خلنا نأجل ال meeting ليوم الأحد".into(),
            // The vendor's times are seconds.
            words: vec![
                word("خلنا", 120, 400, 0.95),
                word("نأجل", 440, 810, 0.9),
                word("ال", 830, 950, 0.71),
                word("meeting", 960, 1380, 0.88),
                word("ليوم", 1500, 1800, 0.93),
                word("الأحد", 1820, 2305, 0.64),
            ],
            confidence: Some(0.64), // the weakest word; the vendor gives none for the whole clip
            ms,
            billed_ms: 2_400,
            cost_micro_usd: 200, // 4 credits at 50 millionths of a dollar
            terms_dropped: 0,
        }
    );
}

#[tokio::test]
async fn silence_and_what_is_left_out_stay_empty() {
    let (silent, deleted, left) = heard(r#"{"transcriptionId": "3d1c8a52-0b6e-4f27-8a90-5e4b7c21d9f6", "transcription": "", "timestamps": []}"#).await;
    let silent = silent.unwrap();
    assert_eq!((silent.text.as_str(), silent.words.len(), silent.confidence), ("", 0, None));
    assert_eq!((deleted, left), (vec![DELETE.to_owned()], 0));

    // What this model answers when nobody asks for times.
    let no_words = heard(r#"{"transcription": "ال deal تمام", "timestamps": []}"#).await.0.unwrap();
    assert_eq!((no_words.text.as_str(), no_words.words.len()), ("ال deal تمام", 0));

    let no_confidence = r#"{"transcription": "deal تمام", "timestamps": [
        {"word": "deal", "start": 0.1, "end": 0.4}, {"word": "تمام", "start": 0.5, "end": 0.8, "confidence": 0.77}
    ]}"#;
    let no_confidence = heard(no_confidence).await.0.unwrap();
    assert_eq!(no_confidence.words.iter().map(|word| word.confidence).collect::<Vec<_>>(), [None, Some(0.77)]);

    let no_times = r#"{"transcription": "deal تمام", "timestamps": [
        {"word": "deal", "confidence": 0.9}, {"word": "تمام", "start": 0.5, "end": 0.8}
    ]}"#;
    assert_eq!(heard(no_times).await.0.unwrap().words.len(), 0, "no made-up places: the text alone counts");
}

#[tokio::test]
async fn it_has_the_regions_the_price_and_the_key_of_munsit() {
    let (arabic, mixed) = (registry::info("munsit").unwrap(), registry::info("munsit-en-ar").unwrap());
    assert_eq!((mixed.regions, mixed.price, mixed.key_env, mixed.auth), (arabic.regions, arabic.price, arabic.key_env, arabic.auth));
    let vendor = PretendVendor::start().await;
    vendor.always(ROUTE, Reply::status(401).body(r#"{"errorCode": 40101, "errorMessage": "Invalid API key"}"#));
    let refused = vendor.engine("munsit-en-ar").hear(&clip(500), &Ask::new("ar", &[])).await;
    assert_eq!(refused.err(), Some(EngineError::Auth));
    assert_eq!(vendor.lines(), [ROUTE], "a key is good for one region: no other is tried");
}

#[tokio::test]
async fn the_copy_is_deleted_after_an_answer_and_after_an_unreadable_one() {
    let (heard_well, deleted, left) = heard(r#"{"transcriptionId": "3d1c8a52-0b6e-4f27-8a90-5e4b7c21d9f6", "transcription": "تمام"}"#).await;
    assert_eq!((heard_well.unwrap().text.as_str(), deleted, left), ("تمام", vec![DELETE.to_owned()], 0));
    let unreadable = heard(r#"{"transcriptionId": "3d1c8a52-0b6e-4f27-8a90-5e4b7c21d9f6", "transcription": 7}"#).await;
    assert_eq!(unreadable, (Err(EngineError::BadAnswer), vec![DELETE.to_owned()], 0));
    let unsafe_id = heard(r#"{"transcriptionId": "../speech-to-text", "transcription": "تمام"}"#).await;
    assert_eq!(unsafe_id, (Err(EngineError::BadAnswer), vec![], 1), "it may be left");
}

#[tokio::test]
async fn a_copy_that_is_not_found_may_be_left() {
    let vendor = vendor().await;
    vendor.on(DELETE, Reply::status(410));
    vendor.on(DELETE, Reply::status(404));
    let engine = vendor.engine("munsit-en-ar");
    for left in [1, 2, 2] {
        engine.hear(&clip(500), &Ask::new("ar", &[])).await.unwrap();
        assert!(!engine.copies_gone(SOON).await, "never all gone again");
        assert_eq!(engine.copies_left(), left, "only a success counts as deleted");
    }
    assert_eq!(deletes(&vendor).len(), 3);
}

#[tokio::test]
async fn after_the_time_limit_the_late_copy_is_still_deleted() {
    let vendor = vendor().await;
    vendor.always(ROUTE, Reply::json(GOOD).after(Duration::from_millis(600)));
    let engine = vendor.engine_with("munsit-en-ar", &Settings { timeout_ms: Some(100), ..Settings::on() });
    assert_eq!(engine.hear(&clip(500), &Ask::new("en", &[])).await.err(), Some(EngineError::Timeout));
    assert!(deletes(&vendor).is_empty(), "its id is not known yet");
    assert!(engine.copies_gone(SOON).await);
    assert_eq!(deletes(&vendor), [DELETE]);
    assert_eq!(vendor.one(DELETE).header("x-api-key"), KEY);
}
