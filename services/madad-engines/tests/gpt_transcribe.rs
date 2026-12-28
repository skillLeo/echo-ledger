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
    let engine = vendor.engine(ENGINE);
    for (ask, codes) in [
        (Ask::new("ur", &[]).with_english(true), vec!["ur", "en"]),
        (Ask::new("ar-mixed", &[]), vec!["ar", "en"]),
        (Ask::new("ar", &[]), vec!["ar"]),
        (Ask::new("ur-Latn", &[]), vec!["ur"]),
        (Ask::new("en", &[]).with_english(true), vec!["en"]),
    ] {
        vendor.on(ROUTE, Reply::json(&GOOD.replace(r#""code": "ur""#, &format!(r#""code": "{}""#, codes[0]))));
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
    assert!((sure - 0.272_532).abs() < 0.000_001, "exp(-1.3), not {sure}");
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

const SURE: f64 = -0.01; // 0.99
const WEAK: f64 = -1.204; // 0.30

/// How sure the clip is with these pieces, in hundredths.
async fn sure(pieces: &[(&[u8], f64)]) -> Option<f64> {
    let piece = |(bytes, logprob): &(&[u8], f64)| {
        format!(r#"{{"token": "{}", "bytes": {bytes:?}, "logprob": {logprob}}}"#, String::from_utf8_lossy(bytes))
    };
    let pieces: Vec<_> = pieces.iter().map(piece).collect();
    let heard = heard(&format!(r#"{{"text": "نعم", "logprobs": [{}]}}"#, pieces.join(","))).await;
    heard.confidence.map(|sure| (sure * 100.0).round() / 100.0)
}

#[tokio::test]
async fn one_weak_piece_does_not_hide_behind_nine_sure_ones() {
    // The mean would be 0.88.
    for weak in 0..10 {
        let mut pieces = [(" نعم".as_bytes(), SURE); 10];
        pieces[weak].1 = WEAK;
        assert_eq!(sure(&pieces).await, Some(0.3), "the weak one at {weak}");
    }
}

#[tokio::test]
async fn a_weak_mark_changes_nothing() {
    for mark in [".", ",", "?", "!", " ", "...", " -", "،", "؛", "؟", "۔"] {
        let (word, mark) = ((" ہاں".as_bytes(), SURE), (mark.as_bytes(), WEAK));
        assert_eq!(sure(&[word, mark]).await, Some(0.99), "{mark:?} at the end");
        assert_eq!(sure(&[word, mark, word]).await, Some(0.99), "{mark:?} in the middle");
    }
    // Behind a number, and with a space between two of them.
    for (before, mark, after) in [("15", ".", ""), ("15", ".", " 7"), ("15", ". ", "7"), ("7", " ", "8"), ("۱۵", "۔", " ۷")] {
        let pieces = [(before.as_bytes(), SURE), (mark.as_bytes(), WEAK), (after.as_bytes(), SURE)];
        assert_eq!(sure(&pieces).await, Some(0.99), "{before}{mark}{after}");
    }
}

#[tokio::test]
async fn a_weak_mark_inside_a_number_counts() {
    for (before, mark, after) in [
        ("1", ".", "5"),
        (" 1", ",", "200"),
        ("10", ":", "30"),
        ("٣", "٫", "٥"),
        ("١", "٬", "٢٠٠"),
        ("۱۰", ":", "۳۰"),
        ("15", "/", "1"),
    ] {
        let pieces = [(before.as_bytes(), SURE), (mark.as_bytes(), WEAK), (after.as_bytes(), SURE)];
        assert_eq!(sure(&pieces).await, Some(0.3), "{before}{mark}{after}");
    }
    assert_eq!(sure(&[("1.5".as_bytes(), WEAK), (" ریال".as_bytes(), SURE)]).await, Some(0.3), "the whole number in one piece");
}

#[tokio::test]
async fn a_weak_sign_beside_a_number_counts() {
    for (before, sign, after) in [
        ("15", "%", ""),
        ("۱۵", "٪", " رعایت"),
        ("", "-", "5"),
        ("نعم", " -", "5"),
        ("", "−", "٥"),
        ("", " $", "200"),
        ("200", "€", "."),
        ("", "₨", "500"),
        ("٥٠٠", "﷼", ""),
    ] {
        let pieces = [(before.as_bytes(), SURE), (sign.as_bytes(), WEAK), (after.as_bytes(), SURE)];
        assert_eq!(sure(&pieces).await, Some(0.3), "{before}{sign}{after}");
    }
    // Beside no digit it changes no amount.
    for (before, sign, after) in [("نعم", "-", "نعم"), ("نعم", " -", " 5"), ("نعم", "%", ""), ("15", ".", "")] {
        let pieces = [(before.as_bytes(), SURE), (sign.as_bytes(), WEAK), (after.as_bytes(), SURE)];
        assert_eq!(sure(&pieces).await, Some(0.99), "{before}{sign}{after}");
    }
}

#[tokio::test]
async fn with_nothing_but_marks_there_is_no_confidence() {
    for marks in [&["۔"][..], &[" ", "؟"], &["...", "!"]] {
        let marks: Vec<_> = marks.iter().map(|mark| (mark.as_bytes(), SURE)).collect();
        assert_eq!(sure(&marks).await, None, "{marks:?}");
    }
}

#[tokio::test]
async fn a_character_that_is_cut_in_two_is_what_it_is_as_a_whole() {
    let halves = |c: &'static str| c.as_bytes().split_at(1);
    let word = ("ہاں".as_bytes(), SURE);
    let (one, two) = halves("۔");
    assert_eq!(sure(&[word, (one, WEAK), (two, WEAK)]).await, Some(0.99), "a full stop");
    let (one, two) = halves("ہ");
    assert_eq!(sure(&[word, (one, SURE), (two, WEAK)]).await, Some(0.3), "a letter");
    let (one, two) = halves("٫");
    assert_eq!(
        sure(&[("٣".as_bytes(), SURE), (one, WEAK), (two, SURE), ("٥".as_bytes(), SURE)]).await,
        Some(0.3),
        "a point in a number"
    );
    assert_eq!(sure(&[word, (one, WEAK)]).await, Some(0.3), "nobody knows what it is");
}

#[tokio::test]
async fn a_text_in_another_language_is_no_answer() {
    let vendor = PretendVendor::start().await;
    let engine = vendor.engine(ENGINE);
    for (languages, mixed, error) in [
        (r#"[{"code": "hi"}]"#, false, Some(EngineError::BadAnswer)),
        (r#"[{"code": "en"}]"#, false, Some(EngineError::BadAnswer)),
        (r#"[{"code": "en"}]"#, true, None),
        (r#"[{"code": "hi"}, {"code": "ur"}]"#, false, None),
        ("[]", false, None),
        ("null", false, None),
    ] {
        vendor.on(ROUTE, Reply::json(&GOOD.replace(r#"[{"code": "ur"}]"#, languages)));
        let heard = engine.hear(&clip(500), &Ask::new("ur", &[]).with_english(mixed)).await;
        assert_eq!(heard.err(), error, "{languages}, English inside: {mixed}");
    }
}

/// What comes back for this answer in a line of `language`, with these names in the call.
async fn heard_in(language: &str, names: &[&str], text: &str, languages: &str) -> Result<Heard, EngineError> {
    let vendor = PretendVendor::start().await;
    let answer = format!(r#"{{"text": "{text}", "languages": {languages}, "logprobs": [{{"token": "x", "logprob": -0.2}}]}}"#);
    vendor.on(ROUTE, Reply::json(&answer));
    vendor.engine(ENGINE).hear(&clip(4_000), &Ask::new(language, &terms(names))).await
}

#[tokio::test]
async fn urdu_in_hindi_letters_comes_back_in_urdu_letters() {
    // Whatever the vendor calls the language of its Hindi letters.
    for languages in [r#"[{"code": "ur"}]"#, r#"[{"code": "hi"}]"#, r#"[{"code": "hi-IN"}]"#, "[]", "null"] {
        let heard = heard_in("ur-PK", &[], "कीमत सत्तर हज़ार रुपये है।", languages).await.unwrap();
        assert_eq!(heard.text, "قیمت ستر ہزار روپے ہے۔", "{languages}: 70, not 77");
        assert_eq!((heard.words.len(), heard.confidence.is_some(), heard.cost_micro_usd), (0, true, 300), "{languages}");
    }
    let both = heard_in("ur", &[], "SAR سات हज़ार", "null").await.unwrap();
    assert_eq!(both.text, "SAR سات ہزار");
}

#[tokio::test]
async fn an_answer_that_may_be_another_number_or_name_is_empty_and_no_fault() {
    // Two faults in a row would make the vendor rest for all calls.
    let answers: [(&str, &[&str], &str); 7] = [
        ("ur", &[], "वो सो हज़ार है"),
        ("ur", &[], "है ना"),
        ("ur", &[], "कीमत चार रुपये बारा पैसे है"),
        ("ur", &[], "launch के बाद سات हज़ार"),
        ("ur", &["کاظم"], "काजिम ने कहा"),
        ("ar", &[], "सात हज़ार"),
        ("en", &[], "seven हज़ार"),
    ];
    for (language, names, text) in answers {
        let heard = heard_in(language, names, text, "null").await.unwrap();
        assert_eq!((heard.text.as_str(), heard.words.len(), heard.confidence), ("", 0, None), "{text}");
        assert!(heard.cost_micro_usd > 0, "it is paid all the same");
    }
    // Another language stays a fault, as before.
    assert_eq!(heard_in("ur", &[], "सत्तर", r#"[{"code": "mr"}]"#).await.err(), Some(EngineError::BadAnswer));
    assert_eq!(heard_in("ar", &[], "सत्तर", r#"[{"code": "hi"}]"#).await.err(), Some(EngineError::BadAnswer));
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
        // One piece without a probability: the others alone would say too much.
        r#", "logprobs": [{"token": "نعم", "logprob": -0.1}, {"token": " حاضر"}]"#,
        r#", "logprobs": [{"token": "نعم", "logprob": -2.0}, {"token": " حاضر", "logprob": 0.5}]"#,
        r#", "logprobs": [{"token": "نعم", "logprob": -0.1}, {}]"#,
    ] {
        let answer = heard(&format!(r#"{{"text": " نعم حاضر"{logprobs}}}"#)).await;
        assert_eq!((answer.text.as_str(), answer.words.len(), answer.confidence), ("نعم حاضر", 0, None), "{logprobs}");
    }
    // Without the bytes the token says what it is.
    let mark = heard(
        r#"{"text": "نعم.", "logprobs": [{"token": "نعم", "logprob": 0.0}, {"token": ".", "bytes": null, "logprob": -2.0}]}"#,
    )
    .await;
    assert_eq!(mark.confidence, Some(1.0));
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
