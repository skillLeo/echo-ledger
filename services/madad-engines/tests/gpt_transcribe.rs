//! OpenAI gpt-transcribe: the exact request, and what is made of its answer. Every sentence is invented.
#![allow(clippy::unwrap_used)]

use madad_engines::testing::{Contract, KEY, PretendVendor, Reply, check_engine, clip, option, terms};
use madad_engines::{Ask, EngineError, Heard};

const ENGINE: &str = "gpt-transcribe";
const ROUTE: &str = "POST /v1/audio/transcriptions";
/// The middle piece is half a letter, as pieces may be.
const GOOD: &str = r#"{
    "text": "قیمت سات ہزار روپے ہے۔",
    "languages": [{"code": "ur"}],
    "logprobs": [
        {"token": "قیمت", "logprob": -0.1, "bytes": [217, 130, 219, 140, 217, 133, 216, 170]},
        {"token": " سات", "logprob": -1.3, "bytes": [32, 216, 179, 216, 167, 216, 170]},
        {"token": "\ufffd", "logprob": -0.25, "bytes": [219]},
        {"token": " روپے", "logprob": 0.0, "bytes": [32, 216, 177, 217, 136, 217, 190, 219, 146]},
        {"token": "۔", "logprob": -0.35, "bytes": [219, 148]}
    ],
    "usage": {"type": "tokens", "input_tokens": 14, "input_token_details": {"text_tokens": 0, "audio_tokens": 14}, "output_tokens": 45, "total_tokens": 59}
}"#;

#[tokio::test]
async fn it_keeps_to_the_contract() {
    check_engine(&Contract { engine: ENGINE, language: "ur", not_heard: "fr", before: &[], route: ROUTE, good: GOOD }).await;
}

#[tokio::test]
async fn the_request_is_the_one_the_page_describes() {
    let vendor = PretendVendor::start().await;
    vendor.on(ROUTE, Reply::json(GOOD));
    let (clip, names) = (clip(1_200), terms(&["خالد", "nine thousand", "Al Noor Trading", "<b>Noor", "Noor\nCity"]));
    let ask = Ask::new("ur-PK", &names).with_english(true);
    let heard = vendor.engine(ENGINE).hear(&clip, &ask).await.unwrap();
    assert_eq!(heard.terms_dropped, 3, "the price, and the two the vendor would refuse the whole request for");

    let request = vendor.one(ROUTE);
    assert_eq!(request.header("authorization"), format!("Bearer {KEY}"));
    let mut parts = request.parts();
    let file = parts.pop().unwrap();
    // Every field there is: no `language` next to `languages[]`, and no `prompt`.
    assert_eq!(
        parts.iter().map(|part| (part.name.clone(), part.text())).collect::<Vec<_>>(),
        [
            ("model", "gpt-transcribe"),
            ("response_format", "json"),
            ("include[]", "logprobs"),
            ("languages[]", "ur"),
            ("languages[]", "en"),
            ("keywords[]", "خالد"),
            ("keywords[]", "Al Noor Trading"),
        ]
        .map(|(name, value)| (name.to_owned(), value.to_owned()))
    );
    assert_eq!((file.name.as_str(), file.file_name.as_deref()), ("file", Some("clip.wav")), "the name tells the format");
    assert_eq!(file.mime, "audio/wav");
    assert_eq!(file.body, clip.wav());
    // What the engine's row says of the request.
    for name in ["response_format", "include[]"] {
        assert_eq!(request.part(name).text(), option(ENGINE, name), "{name}");
    }
    assert_eq!(file.mime, option(ENGINE, "file"));
}

#[tokio::test]
async fn english_inside_names_both_languages_and_no_names_send_no_list() {
    let vendor = PretendVendor::start().await;
    vendor.always(ROUTE, Reply::json(GOOD));
    let engine = vendor.engine(ENGINE);
    for (ask, codes) in [
        (Ask::new("ur", &[]).with_english(true), vec!["ur", "en"]),
        (Ask::new("ar-mixed", &[]), vec!["ar", "en"]),
        (Ask::new("ar", &[]), vec!["ar"]),
        (Ask::new("ur-Latn", &[]), vec!["ur"]),
        (Ask::new("en", &[]).with_english(true), vec!["en"]),
    ] {
        engine.hear(&clip(500), &ask).await.unwrap();
        let request = vendor.requests().pop().unwrap();
        assert_eq!(request.texts("languages[]"), codes);
        let names: Vec<String> = request.parts().into_iter().map(|part| part.name).collect();
        assert!(!names.iter().any(|name| name == "language" || name.starts_with("keywords")), "{names:?}");
    }
}

#[tokio::test]
async fn the_text_its_confidence_and_the_cost_come_back() {
    let vendor = PretendVendor::start().await;
    vendor.on(ROUTE, Reply::json(GOOD));
    let heard = vendor.engine(ENGINE).hear(&clip(1_200), &Ask::new("ur", &[])).await.unwrap();
    let sure = heard.confidence.unwrap();
    assert!((sure - 0.670_320).abs() < 0.000_001, "exp(-2.0 / 5), not {sure}");
    let ms = heard.ms;
    assert_eq!(
        heard,
        Heard {
            engine: ENGINE,
            model: "gpt-transcribe",
            text: "قیمت سات ہزار روپے ہے۔".into(),
            words: vec![], // no word times, so no words
            confidence: Some(sure),
            ms,
            billed_ms: 1_200,
            cost_micro_usd: 90, // 1.2 s at 0.0045 USD a minute
            terms_dropped: 0,
        }
    );
}

async fn heard(answer: &str) -> Heard {
    let vendor = PretendVendor::start().await;
    vendor.on(ROUTE, Reply::json(answer));
    vendor.engine(ENGINE).hear(&clip(1_200), &Ask::new("ar", &[])).await.unwrap()
}

#[tokio::test]
async fn silence_is_an_answer_too() {
    for answer in [r#"{"text": "", "languages": [], "logprobs": []}"#, r#"{"text": "\n", "logprobs": null}"#, r#"{"text": ""}"#] {
        let silent = heard(answer).await;
        assert_eq!((silent.text.as_str(), silent.words.len(), silent.confidence), ("", 0, None));
    }
}

#[tokio::test]
async fn nothing_is_made_up_when_the_vendor_leaves_it_out() {
    for logprobs in [
        "",
        r#", "logprobs": null"#,
        r#", "logprobs": []"#,
        // One piece without a probability: the mean of the others would say too much.
        r#", "logprobs": [{"token": "نعم", "logprob": -0.1}, {"token": "."}]"#,
        r#", "logprobs": [{"token": "نعم", "logprob": -2.0}, {"token": ".", "logprob": 0.5}]"#,
    ] {
        let answer = heard(&format!(r#"{{"text": " نعم."{logprobs}}}"#)).await;
        assert_eq!((answer.text.as_str(), answer.words.len(), answer.confidence), ("نعم.", 0, None), "{logprobs}");
    }
    let hopeless = heard(r#"{"text": "نعم", "logprobs": [{"token": "نعم", "logprob": -9999.0}]}"#).await;
    assert_eq!(hopeless.confidence, Some(0.0), "very unsure is an answer, not a missing one");
}

#[tokio::test]
async fn a_clip_over_the_vendors_file_limit_is_not_sent() {
    const LONGEST_MS: u64 = 13 * 60 * 1000;
    assert!(clip(LONGEST_MS).wav().len() <= 25_000_000);
    let vendor = PretendVendor::start().await;
    let error = vendor.engine(ENGINE).hear(&clip(LONGEST_MS + 1), &Ask::new("en", &[])).await.err();
    assert_eq!(error, Some(EngineError::TooLarge));
    assert!(vendor.requests().is_empty());
}
