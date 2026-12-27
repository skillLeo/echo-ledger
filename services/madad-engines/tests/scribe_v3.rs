//! ElevenLabs Scribe v3: the exact request, what is made of its answer, and the delete that follows it. Every sentence is
//! invented.
#![allow(clippy::unwrap_used)]

use std::time::Duration;

use madad_engines::http::MAX_ANSWER_BYTES;
use madad_engines::testing::{Contract, KEY, Logged, PretendVendor, Reply, check_engine, clip, option, terms};
use madad_engines::{Ask, EngineError, Heard, Settings, Word};

const ENGINE: &str = "scribe-v3";
const ROUTE: &str = "POST /v1/speech-to-text";
const DELETE: &str = "DELETE /v1/speech-to-text/transcripts/tr_7Kq2";
const GOOD: &str = r#"{
    "language_code": "ara",
    "language_probability": 0.42,
    "text": "السعر سبعة آلاف ريال.",
    "words": [
        {"text": "السعر", "start": 0.12, "end": 0.48, "type": "word", "speaker_id": "speaker_0", "logprob": 0.0, "characters": null},
        {"text": " ", "start": 0.48, "end": 0.5, "type": "spacing", "speaker_id": "speaker_0", "logprob": -3.1, "characters": null},
        {"text": "سبعة", "start": 0.5, "end": 0.7899, "type": "word", "speaker_id": "speaker_0", "logprob": -0.5, "characters": null},
        {"text": " ", "start": 0.79, "end": 0.8, "type": "spacing", "speaker_id": "speaker_0", "logprob": 0.0, "characters": null},
        {"text": "آلاف", "start": 0.8, "end": 1.01, "type": "word", "speaker_id": "speaker_0", "logprob": -0.0625, "characters": null},
        {"text": " ", "start": 1.01, "end": 1.02, "type": "spacing", "speaker_id": "speaker_0", "logprob": 0.0, "characters": null},
        {"text": "ريال.", "start": 1.02, "end": 1.19, "type": "word", "speaker_id": "speaker_0", "logprob": -0.01, "characters": null}
    ],
    "audio_duration_secs": 1.2,
    "transcription_id": "tr_7Kq2"
}"#;

/// The deletes are sent in the background, at the latest when the late answer of the slowest test is there.
const SOON: Duration = Duration::from_secs(40);

async fn vendor() -> PretendVendor {
    let vendor = PretendVendor::start().await;
    vendor.always(ROUTE, Reply::json(GOOD));
    vendor.always(DELETE, Reply::json("{}"));
    vendor
}

fn deletes(vendor: &PretendVendor) -> Vec<String> {
    vendor.lines().into_iter().filter(|line| line.starts_with("DELETE")).collect()
}

#[tokio::test]
async fn it_keeps_to_the_contract() {
    check_engine(&Contract { engine: ENGINE, language: "ar", not_heard: "eo", before: &[], route: ROUTE, good: GOOD }).await;
}

#[tokio::test]
async fn the_request_is_the_one_the_page_describes() {
    let vendor = vendor().await;
    let (clip, names) = (clip(1_200), terms(&["خالد", "nine thousand", "Al Noor Trading"]));
    let heard = vendor.engine(ENGINE).hear(&clip, &Ask::new("ar-AE", &names)).await.unwrap();
    assert_eq!(heard.terms_dropped, 1);

    // `one` wants the path alone: no `enable_logging=false`, which only an enterprise account may send.
    let request = vendor.one(ROUTE);
    assert_eq!(request.header("xi-api-key"), KEY);
    let mut parts = request.parts();
    let file = parts.pop().unwrap();
    assert_eq!(
        parts.iter().map(|part| (part.name.clone(), part.text())).collect::<Vec<_>>(),
        [
            ("model_id", "scribe_v3"),
            ("language_code", "ar"),
            ("no_verbatim", "false"),
            ("numbers_format", "words"),
            ("tag_audio_events", "false"),
            ("diarize", "false"),
            ("timestamps_granularity", "word"),
            ("file_format", "pcm_s16le_16"),
            ("keyterms", "خالد"),
            ("keyterms", "Al Noor Trading"),
        ]
        .map(|(name, value)| (name.to_owned(), value.to_owned()))
    );
    assert_eq!((file.name.as_str(), file.file_name.as_deref()), ("file", Some("clip.pcm")));
    assert_eq!(file.mime, "application/octet-stream");
    assert_eq!(file.body, clip.pcm(), "raw 16-bit samples, no WAV header");
    // What the engine's row says of the request.
    for name in ["no_verbatim", "numbers_format", "tag_audio_events", "diarize", "timestamps_granularity", "file_format"] {
        assert_eq!(request.part(name).text(), option(ENGINE, name), "{name}");
    }
}

#[tokio::test]
async fn english_inside_is_a_second_language_and_no_names_send_no_list() {
    let vendor = vendor().await;
    let engine = vendor.engine(ENGINE);
    for (ask, first, others) in [
        (Ask::new("ur", &[]).with_english(true), "ur", vec!["en"]),
        (Ask::new("ar-mixed", &[]), "ar", vec!["en"]),
        (Ask::new("ur-Latn", &[]), "ur", vec![]),
        (Ask::new("en", &[]).with_english(true), "en", vec![]),
    ] {
        engine.hear(&clip(500), &ask).await.unwrap();
        let request = vendor.requests().into_iter().rfind(|request| request.line == ROUTE).unwrap();
        assert_eq!(request.part("language_code").text(), first);
        assert_eq!(request.texts("secondary_language_codes"), others);
        assert!(request.parts().iter().all(|part| !part.name.starts_with("keyterms")), "no list at all, not an empty one");
    }
}

#[tokio::test]
async fn words_times_confidence_and_cost_come_back() {
    let vendor = vendor().await;
    let heard = vendor.engine(ENGINE).hear(&clip(1_200), &Ask::new("ar", &[])).await.unwrap();
    // exp(0), exp(-0.5), exp(-0.0625), exp(-0.01)
    let word =
        |text: &str, start_ms, end_ms, confidence| Word { text: text.into(), start_ms, end_ms, confidence: Some(confidence) };
    let sure = |word: &Word| word.confidence.map(|c| (c * 10_000.0).round() / 10_000.0);
    let words: Vec<Word> = heard.words.iter().map(|word| Word { confidence: sure(word), ..word.clone() }).collect();
    assert_eq!(
        words,
        [
            word("السعر", 120, 480, 1.0),
            word("سبعة", 500, 790, 0.6065),
            word("آلاف", 800, 1010, 0.9394),
            word("ريال.", 1020, 1190, 0.99)
        ]
    );
    let ms = heard.ms;
    assert_eq!(
        Heard { words: vec![], confidence: heard.confidence.map(|c| (c * 10_000.0).round() / 10_000.0), ..heard },
        Heard {
            engine: ENGINE,
            model: "scribe_v3",
            text: "السعر سبعة آلاف ريال.".into(),
            words: vec![],
            confidence: Some(0.6065), // the weakest word; 0.42 is about the language
            ms,
            billed_ms: 1_200,
            cost_micro_usd: 67, // 1.2 s at 0.20 USD an hour
            terms_dropped: 0,
        }
    );

    let names = terms(&["خالد", "Al Noor Trading"]);
    let with_names = vendor.engine(ENGINE).hear(&clip(1_200), &Ask::new("ar", &names)).await.unwrap();
    assert_eq!((with_names.billed_ms, with_names.cost_micro_usd), (1_200, 84), "0.25 USD an hour, however many names");
}

async fn heard(answer: &str) -> Result<Heard, EngineError> {
    let vendor = PretendVendor::start().await;
    vendor.on(ROUTE, Reply::json(answer));
    vendor.engine(ENGINE).hear(&clip(1_200), &Ask::new("ur", &[])).await
}

#[tokio::test]
async fn silence_is_an_answer_too() {
    for answer in [
        r#"{"language_code": "urd", "language_probability": 0.0, "text": "", "words": [], "transcription_id": null}"#,
        r#"{"text": " ", "words": [{"text": " ", "type": "spacing", "start": 0.0, "end": 1.2, "logprob": 0.0}]}"#,
        r#"{"text": "", "words": null}"#,
        r#"{"text": ""}"#,
    ] {
        let silent = heard(answer).await.unwrap();
        assert_eq!((silent.text.as_str(), silent.words.len(), silent.confidence), ("", 0, None));
    }
}

#[tokio::test]
async fn a_sound_is_no_word() {
    let laughing = heard(
        r#"{"text": "جی ہاں", "words": [
            {"text": "جی", "type": "word", "start": 0.0, "end": 0.09, "logprob": -0.1},
            {"text": "(laughter)", "type": "audio_event", "start": 0.09, "end": 0.095, "logprob": -0.1},
            {"text": "ہاں", "type": "word", "start": 0.095, "end": 0.2, "logprob": -0.1}
        ]}"#,
    );
    let laughing = laughing.await.unwrap();
    assert_eq!(laughing.words.iter().map(|word| word.text.as_str()).collect::<Vec<_>>(), ["جی", "ہاں"]);
}

#[tokio::test]
async fn nothing_is_made_up_when_the_vendor_leaves_it_out() {
    let no_confidence = heard(
        r#"{"text": "جی ہاں جناب", "language_probability": 0.99, "words": [
            {"text": "جی", "type": "word", "start": 0.0, "end": 0.09},
            {"text": "ہاں", "type": "word", "start": 0.095, "end": 0.2, "logprob": null},
            {"text": "جناب", "type": "word", "start": 0.2, "end": 0.4, "logprob": 0.7}
        ]}"#,
    );
    let no_confidence = no_confidence.await.unwrap();
    assert_eq!(no_confidence.confidence, None);
    assert_eq!(
        no_confidence.words.iter().map(|word| word.confidence).collect::<Vec<_>>(),
        [None, None, None],
        "0.7 is no logprob"
    );

    let no_times = heard(
        r#"{"text": "جی ہاں", "words": [
            {"text": "جی", "type": "word", "start": 0.0, "end": 0.09, "logprob": -0.1},
            {"text": "ہاں", "type": "word", "start": null, "end": null, "logprob": -0.1}
        ]}"#,
    );
    let no_times = no_times.await.unwrap();
    assert_eq!((no_times.text.as_str(), no_times.words.len()), ("جی ہاں", 0), "no made-up places: the text alone counts");
}

#[tokio::test]
async fn after_an_answer_its_copy_is_deleted_and_nobody_waits() {
    let vendor = vendor().await;
    vendor.always(DELETE, Reply::json("{}").after(Duration::from_secs(2)));
    let engine = vendor.engine(ENGINE);
    engine.hear(&clip(500), &Ask::new("ar", &[])).await.unwrap();
    assert!(!engine.copies_gone(Duration::from_millis(50)).await, "the answer is there before the delete is done");
    assert!(engine.copies_gone(SOON).await);
    assert_eq!(deletes(&vendor), [DELETE]);
    assert_eq!(vendor.one(DELETE).header("xi-api-key"), KEY);
}

#[tokio::test]
async fn after_the_time_limit_the_late_answer_is_still_deleted() {
    let vendor = vendor().await;
    vendor.always(ROUTE, Reply::json(GOOD).after(Duration::from_millis(600)));
    let engine = vendor.engine_with(ENGINE, &Settings { timeout_ms: Some(100), ..Settings::on() });
    assert_eq!(engine.hear(&clip(500), &Ask::new("ar", &[])).await.err(), Some(EngineError::Timeout));
    assert!(deletes(&vendor).is_empty(), "its id is not known yet");
    assert!(engine.copies_gone(SOON).await);
    assert_eq!(deletes(&vendor), [DELETE]);
}

#[tokio::test]
async fn a_caller_that_goes_away_leaves_no_copy() {
    let vendor = vendor().await;
    vendor.always(ROUTE, Reply::json(GOOD).after(Duration::from_millis(600)));
    let engine = vendor.engine(ENGINE);
    let (clip, ask) = (clip(500), Ask::new("ar", &[]));
    assert!(tokio::time::timeout(Duration::from_millis(200), engine.hear(&clip, &ask)).await.is_err());
    assert!(engine.copies_gone(SOON).await);
    assert_eq!(deletes(&vendor), [DELETE]);
}

/// One clip that is answered like this: the error, the deletes, and how many copies may be left at the vendor.
async fn after(reply: Reply) -> (Option<EngineError>, Vec<String>, u64) {
    let vendor = vendor().await;
    vendor.on(ROUTE, reply);
    let engine = vendor.engine(ENGINE);
    let error = engine.hear(&clip(1_200), &Ask::new("ur", &[])).await.err();
    assert_eq!(engine.copies_gone(SOON).await, engine.copies_left() == 0, "all gone, or one may be left");
    (error, deletes(&vendor), engine.copies_left())
}

fn deleted(error: EngineError) -> (Option<EngineError>, Vec<String>, u64) {
    (Some(error), vec![DELETE.to_owned()], 0)
}

fn may_be_left(error: EngineError) -> (Option<EngineError>, Vec<String>, u64) {
    (Some(error), vec![], 1)
}

#[tokio::test]
async fn an_answer_that_cannot_be_read_is_deleted_too() {
    for answer in [
        // Another shape than the page's: no text.
        r#"{"message": "Request accepted", "request_id": "r1", "transcription_id": "tr_7Kq2"}"#,
        // A number JSON does not have; the page lets a logprob go down to minus infinity.
        r#"{"text": "ہاں", "words": [{"text": "ہاں", "type": "word", "start": 0.0, "end": 0.2, "logprob": -Infinity}], "transcription_id": "tr_7Kq2"}"#,
        // It stops in the middle.
        r#"{"transcription_id" : "tr_7Kq2", "text": "ہا"#,
    ] {
        assert_eq!(after(Reply::json(answer)).await, deleted(EngineError::BadAnswer), "{answer}");
    }
}

#[tokio::test]
async fn garbage_with_a_good_status_may_leave_a_copy() {
    for answer in ["", "<html>busy</html>", "null", r#"{"text": "ہا"#, r#"{"status": "ok"}"#, r#"{"transcription_id": 7}"#] {
        assert_eq!(after(Reply::json(answer)).await, may_be_left(EngineError::BadAnswer), "{answer}");
    }
}

#[tokio::test]
async fn an_answer_that_breaks_off_after_the_id_is_deleted() {
    let (before, _) = GOOD.split_once(r#"tr_7Kq2""#).unwrap();
    for answer in [GOOD.to_owned(), format!(r#"{before}tr_7Kq2""#)] {
        assert_eq!(after(Reply::json(&answer).cut()).await, deleted(EngineError::Network), "{answer}");
    }
}

#[tokio::test]
async fn an_answer_that_breaks_off_before_the_id_is_said_and_counted() {
    let (before, _) = GOOD.split_once(r#""transcription_id""#).unwrap();
    // In the middle of the id it would be another one's.
    for answer in [before.to_owned(), format!(r#"{before}"transcription_id": "tr_7K"#)] {
        let logged = Logged::start();
        assert_eq!(after(Reply::json(&answer).cut()).await, may_be_left(EngineError::Network), "{answer}");
        let lines = logged.lines();
        let said: Vec<_> = lines.iter().filter(|line| line.contains("vendor_copy_left")).collect();
        assert!(matches!(said[..], [line] if line.contains(ENGINE) && line.contains("id_known=false")), "{said:?}");
        assert!(lines.iter().all(|line| !line.contains("tr_7K") && !line.contains("سبعة")), "no id and no word: {lines:?}");
    }
}

/// `GOOD` with so many bytes between its words and its id.
fn large(more: usize) -> String {
    GOOD.replace(r#""transcription_id""#, &format!(r#""more": "{}", "transcription_id""#, "x".repeat(more)))
}

#[tokio::test]
async fn the_id_at_the_end_of_an_answer_that_is_too_large_is_found() {
    let id_at = |answer: &str| answer.find(r#""transcription_id""#).unwrap();
    let to_the_limit = MAX_ANSWER_BYTES - id_at(&large(0));
    // Far over the limit; then the limit before the field, in its name, before its value and in the id.
    for more in [3 * MAX_ANSWER_BYTES, to_the_limit, to_the_limit - 9, to_the_limit - 20, to_the_limit - 24] {
        let answer = large(more);
        assert!(answer.len() > MAX_ANSWER_BYTES);
        assert_eq!(after(Reply::json(&answer)).await, deleted(EngineError::TooLarge), "the id at {}", id_at(&answer));
    }
    // It breaks off too: asked again, it would be as large again.
    assert_eq!(after(Reply::json(&large(MAX_ANSWER_BYTES)).cut()).await, deleted(EngineError::TooLarge));

    let without = large(MAX_ANSWER_BYTES).replace("tr_7Kq2", "");
    assert_eq!(after(Reply::json(&without)).await, may_be_left(EngineError::TooLarge));
}

#[tokio::test]
async fn the_answer_to_the_longest_clip_is_not_too_large() {
    let vendor = vendor().await;
    let engine = vendor.engine(ENGINE);
    let longest = engine.info().max_ms;
    // Seven words a second, the letters written as \u0633, every row spread over its lines.
    let words = longest * 7 / 1000;
    let spoken = "السعر";
    let written: String = spoken.encode_utf16().map(|unit| format!("\\u{unit:04x}")).collect();
    let row = |text: &str, kind: &str, start: u64, end: u64| {
        let (start, end) = (start as f64 / 1000.0, end as f64 / 1000.0);
        format!(
            r#"
    {{
      "text": "{text}",
      "start": {start:.3},
      "end": {end:.3},
      "type": "{kind}",
      "speaker_id": "speaker_0",
      "logprob": -0.012345678901234567,
      "characters": null
    }}"#
        )
    };
    let rows = (0..words).map(|i| {
        let start = i * 1000 / 7;
        [row(&written, "word", start, start + 120), row(" ", "spacing", start + 120, start + 142)].join(",")
    });
    let (rows, text) = (rows.collect::<Vec<_>>().join(","), vec![written.as_str(); words as usize].join(" "));
    let answer = format!(r#"{{"text": "{text}", "words": [{rows}], "transcription_id": "tr_7Kq2"}}"#);

    vendor.on(ROUTE, Reply::json(&answer));
    let heard = engine.hear(&clip(longest), &Ask::new("ar", &[])).await.unwrap();
    assert_eq!((heard.words.len() as u64, heard.words[0].text.as_str()), (words, spoken), "{} bytes", answer.len());

    // A longer one is not sent at all.
    assert_eq!(engine.hear(&clip(longest + 1), &Ask::new("ar", &[])).await.err(), Some(EngineError::TooLarge));
    assert!(engine.copies_gone(SOON).await);
    assert_eq!((vendor.lines(), engine.copies_left()), (vec![ROUTE.to_owned(), DELETE.to_owned()], 0));
}

#[tokio::test]
async fn without_an_id_a_copy_may_be_left_and_a_heard_text_is_no_id() {
    for id in ["", r#", "transcription_id": null"#, r#", "transcription_id": """#] {
        let vendor = vendor().await;
        let text = r#""the field \"transcription_id\": \"tr_9\" and transcription_id""#;
        vendor.on(ROUTE, Reply::json(&format!(r#"{{"text": {text}, "words": []{id}}}"#)));
        let engine = vendor.engine(ENGINE);
        let heard = engine.hear(&clip(500), &Ask::new("en", &[])).await.unwrap();
        assert_eq!(heard.text, r#"the field "transcription_id": "tr_9" and transcription_id"#);
        assert!(!engine.copies_gone(SOON).await, "never all gone when no id came");
        assert_eq!((vendor.lines(), engine.copies_left()), (vec![ROUTE.to_owned()], 1), "{id}");
    }

    // An id that would change the path is not used, and the engine says that something is wrong.
    let answer = Reply::json(r#"{"text": "hello", "words": [], "transcription_id": "../voices/v1"}"#);
    assert_eq!(after(answer).await, may_be_left(EngineError::BadAnswer));
}

#[tokio::test]
async fn a_refused_clip_may_leave_a_copy_unless_the_vendor_never_took_it() {
    let refused = Reply::status(422).body(r#"{"detail": [{"loc": ["body", "keyterms"], "msg": "bad", "type": "value_error"}]}"#);
    assert_eq!(after(refused).await, may_be_left(EngineError::Refused(422)));
    assert_eq!(after(Reply::status(500)).await, may_be_left(EngineError::Refused(500)));
    assert_eq!(after(Reply::status(401)).await, (Some(EngineError::Auth), vec![], 0));
    assert_eq!(after(Reply::status(429)).await, (Some(EngineError::RateLimited { retry_after: None }), vec![], 0));
}
