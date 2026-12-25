//! Whisper at Groq: the exact request, what is made of its answer, and what Whisper writes when nobody speaks. Every
//! sentence is invented.
#![allow(clippy::unwrap_used)]

use madad_engines::testing::{Contract, PretendVendor, Reply, check_engine, clip, option, patient, terms};
use madad_engines::{Ask, EngineError, Heard, Settings, Word};
use serde_json::{Value, json};

const ENGINE: &str = "groq-whisper";
const ROUTE: &str = "POST /openai/v1/audio/transcriptions";
const GOOD: &str = r#"{
    "task": "transcribe",
    "language": "Arabic",
    "duration": 1.2,
    "text": " السعر سبعة آلاف ريال",
    "words": [
        {"word": "السعر", "start": 0.12, "end": 0.48},
        {"word": " سبعة", "start": 0.5, "end": 0.79},
        {"word": "آلاف", "start": 0.8, "end": 1.01},
        {"word": "ريال", "start": 1.02, "end": 1.19}
    ],
    "segments": [
        {"id": 0, "seek": 0, "start": 0, "end": 1.2, "text": " السعر سبعة آلاف ريال", "tokens": [50365, 2407], "temperature": 0,
         "avg_logprob": -0.21, "compression_ratio": 0.93, "no_speech_prob": 0.012}
    ],
    "x_groq": {"id": "req_01"}
}"#;

#[tokio::test]
async fn it_keeps_to_the_contract() {
    check_engine(&Contract { engine: ENGINE, language: "ar", not_heard: "sw", before: &[], route: ROUTE, good: GOOD }).await;
}

#[tokio::test]
async fn the_request_is_the_one_the_page_describes() {
    let vendor = PretendVendor::start().await;
    vendor.on(ROUTE, Reply::json(GOOD));
    let (clip, names) = (clip(1_200), terms(&["خالد", "nine thousand", "Al Noor Trading"]));
    let heard = vendor.engine(ENGINE).hear(&clip, &Ask::new("ar", &names)).await.unwrap();
    assert_eq!(heard.terms_dropped, 1);

    let request = vendor.one(ROUTE);
    assert_eq!(request.header("authorization"), format!("Bearer {}", madad_engines::testing::KEY));
    let parts = request.parts();
    let fields: Vec<(&str, String)> = parts.iter().filter(|part| part.name != "file").map(|part| (part.name.as_str(), part.text())).collect();
    let field = |name, value: &str| (name, value.to_owned());
    assert_eq!(
        fields,
        [
            field("model", "whisper-large-v3"),
            field("language", "ar"),
            field("response_format", "verbose_json"),
            field("timestamp_granularities[]", "word"),
            field("timestamp_granularities[]", "segment"),
            field("temperature", "0"),
            field("prompt", "خالد, Al Noor Trading."),
        ]
    );
    let file = request.part("file");
    assert_eq!((file.mime.as_str(), file.file_name.as_deref()), ("audio/wav", Some("clip.wav")));
    assert_eq!(file.body, clip.wav());
    // What the engine's row says of the request.
    for name in ["response_format", "timestamp_granularities[]", "temperature"] {
        assert_eq!(request.texts(name).join(", "), option(ENGINE, name), "{name}");
    }
    assert_eq!(file.mime, option(ENGINE, "file"));
}

/// An answer that fits every language, for a test that looks at the request only.
const SILENCE: &str = r#"{"text": ""}"#;

#[tokio::test]
async fn it_gets_one_language_and_no_prompt_without_names() {
    let vendor = PretendVendor::start().await;
    vendor.always(ROUTE, Reply::json(SILENCE));
    let engine = vendor.engine(ENGINE);
    for (ask, code) in [
        (Ask::new("ur", &[]).with_english(true), "ur"),
        (Ask::new("ar-mixed", &[]), "ar"),
        (Ask::new("ur-Latn", &[]), "ur"),
        (Ask::new("en-GB", &[]), "en"),
    ] {
        engine.hear(&clip(500), &ask).await.unwrap();
        let request = vendor.requests().pop().unwrap();
        assert_eq!(request.texts("language"), [code]);
        assert!(request.texts("prompt").is_empty());
    }
}

#[tokio::test]
async fn the_other_model_is_asked_when_the_settings_name_it() {
    let vendor = PretendVendor::start().await;
    vendor.on(ROUTE, Reply::json(SILENCE));
    let turbo = Settings { model: Some("whisper-large-v3-turbo".into()), ..patient() };
    let heard = vendor.engine_with(ENGINE, &turbo).hear(&clip(500), &Ask::new("en", &[])).await.unwrap();
    assert_eq!(heard.model, "whisper-large-v3-turbo");
    assert_eq!(vendor.one(ROUTE).texts("model"), ["whisper-large-v3-turbo"]);
}

/// The prompt has room for 224 tokens, and nothing says what happens to a longer one.
#[tokio::test]
async fn a_long_list_of_names_is_cut_at_its_end() {
    let vendor = PretendVendor::start().await;
    vendor.always(ROUTE, Reply::json(SILENCE));
    let engine = vendor.engine(ENGINE);
    let letters: Vec<char> = ('a'..='z').collect();
    let name = |at: usize, long: usize| letters.iter().cycle().skip(at).take(long).collect::<String>();

    let many: Vec<String> = (0..26).map(|at| name(at, 5)).collect();
    let heard = engine.hear(&clip(500), &Ask::new("en", &many)).await.unwrap();
    assert_eq!(heard.terms_dropped, 6);
    assert_eq!(vendor.requests()[0].texts("prompt"), [format!("{}.", many[..20].join(", "))], "the likeliest stay");

    let long: Vec<String> = (0..10).map(|at| name(at, 40)).collect();
    let heard = engine.hear(&clip(500), &Ask::new("en", &long)).await.unwrap();
    assert_eq!(heard.terms_dropped, 3, "seven names of 40 letters are 280");
}

fn word(text: &str, start_ms: u64, end_ms: u64) -> Word {
    Word { text: text.into(), start_ms, end_ms, confidence: None }
}

#[tokio::test]
async fn words_times_and_cost_come_back_and_no_confidence() {
    let vendor = PretendVendor::start().await;
    vendor.on(ROUTE, Reply::json(GOOD));
    let heard = vendor.engine(ENGINE).hear(&clip(2_000), &Ask::new("ar", &[])).await.unwrap();
    let ms = heard.ms;
    assert_eq!(
        heard,
        Heard {
            engine: "groq-whisper",
            model: "whisper-large-v3",
            text: "السعر سبعة آلاف ريال".into(),
            words: vec![word("السعر", 120, 480), word("سبعة", 500, 790), word("آلاف", 800, 1010), word("ريال", 1020, 1190)],
            confidence: None,
            ms,
            billed_ms: 10_000, // the shortest it bills
            cost_micro_usd: 309, // 10 s at 0.111 USD an hour
            terms_dropped: 0,
        }
    );
}

async fn heard(answer: &str, names: &[&str]) -> Heard {
    let vendor = PretendVendor::start().await;
    vendor.on(ROUTE, Reply::json(answer));
    vendor.engine(ENGINE).hear(&clip(1_200), &Ask::new("en", &terms(names))).await.unwrap()
}

#[tokio::test]
async fn silence_is_an_answer_too() {
    for answer in [r#"{"text": "", "words": [], "segments": []}"#, r#"{"text": " ", "words": null, "segments": null}"#, r#"{"text": ""}"#] {
        let silent = heard(answer, &["Khalid"]).await;
        assert_eq!((silent.text.as_str(), silent.words.len(), silent.confidence), ("", 0, None));
    }
}

#[tokio::test]
async fn nothing_is_made_up_when_the_vendor_leaves_it_out() {
    let bare = heard(r#"{"text": "Yes, sir.", "words": [{"word": "Yes,", "start": 0.0, "end": 0.09}, {"word": "sir."}]}"#, &[]).await;
    assert_eq!((bare.text.as_str(), bare.words.len(), bare.confidence), ("Yes, sir.", 0, None), "no made-up places: the text alone counts");
}

#[tokio::test]
async fn a_time_that_cannot_be_breaks_nothing() {
    let strange = r#"{"text": "Yes. Yes.", "words": [{"word": "Yes.", "start": 1e300, "end": 1e300}],
        "segments": [{"start": 0, "end": 1, "text": " Yes."}, {"start": 1, "end": 2, "text": " Yes.", "compression_ratio": 9}]}"#;
    let kept = heard(strange, &[]).await;
    assert_eq!((kept.text.as_str(), kept.words.len()), ("Yes.", 0));
}

/// Two parts, each 0.6 s long, with the numbers given for the second one.
fn two_parts(second: &Value) -> String {
    let mut part = json!({"start": 0.6, "end": 1.2, "text": " Thank you.", "avg_logprob": -0.2, "no_speech_prob": 0.01, "compression_ratio": 0.8});
    part.as_object_mut().unwrap().extend(second.as_object().unwrap().clone());
    json!({
        "text": " We meet there. Thank you.",
        "words": [
            {"word": "We", "start": 0.0, "end": 0.2}, {"word": "meet", "start": 0.2, "end": 0.4}, {"word": "there.", "start": 0.4, "end": 0.6},
            {"word": "Thank", "start": 0.6, "end": 0.9}, {"word": "you.", "start": 0.9, "end": 1.2},
        ],
        "segments": [{"start": 0.0, "end": 0.6, "text": " We meet there.", "avg_logprob": -0.2, "no_speech_prob": 0.01, "compression_ratio": 0.8}, part],
    })
    .to_string()
}

#[tokio::test]
async fn what_whisper_marks_as_silence_or_a_loop_is_left_out() {
    for made_up in [json!({"no_speech_prob": 0.7, "avg_logprob": -1.1}), json!({"compression_ratio": 2.5})] {
        let kept = heard(&two_parts(&made_up), &[]).await;
        assert_eq!((kept.text.as_str(), kept.words.len()), ("We meet there.", 3), "{made_up}");
    }
    // One number alone is not enough, and at the limit nothing is left out.
    for said in [
        json!({"no_speech_prob": 0.7}), json!({"avg_logprob": -1.1}), json!({"no_speech_prob": 0.6, "avg_logprob": -1.1}), json!({"compression_ratio": 2.4}),
        json!({"no_speech_prob": null, "avg_logprob": null, "compression_ratio": null}),
    ] {
        let kept = heard(&two_parts(&said), &[]).await;
        assert_eq!((kept.text.as_str(), kept.words.len()), ("We meet there. Thank you.", 5), "{said}");
    }
    let only_silence = r#"{"text": " Thank you.", "words": [{"word": "Thank", "start": 0, "end": 1}, {"word": "you.", "start": 1, "end": 1.2}],
        "segments": [{"start": 0, "end": 1.2, "text": " Thank you.", "avg_logprob": -1.4, "no_speech_prob": 0.93}]}"#;
    let nothing = heard(only_silence, &[]).await;
    assert_eq!((nothing.text.as_str(), nothing.words.len()), ("", 0));
}

#[tokio::test]
async fn numbers_said_again_and_again_stay() {
    let digits = heard(r#"{"text": "Five five five five."}"#, &["Khalid"]).await;
    assert_eq!(digits.text, "Five five five five.");
}

#[tokio::test]
async fn the_prompt_said_back_is_no_answer() {
    let names = ["Khalid", "Al Noor Trading", "Riyadh"];
    for echo in [
        "Khalid, Al Noor Trading, Riyadh.", "khalid al noor trading riyadh", "Al Noor Trading, Riyadh.", "Noor Trading, Riyadh",
        "Khalid, Al Noor Trading, Riyadh. Khalid, Al Noor Trading, Riyadh.", "Riyadh. Khalid",
    ] {
        let answer = json!({"text": echo, "words": [{"word": "Khalid,", "start": 0, "end": 0.4}]}).to_string();
        let nothing = heard(&answer, &names).await;
        assert_eq!((nothing.text.as_str(), nothing.words.len()), ("", 0), "{echo}");
    }
    // Names alone, also one and in any order, are none for every engine.
    for echo in ["Khalid?", "Al Noor Trading.", "Riyadh, Al Noor Trading"] {
        assert_eq!(heard(&json!({"text": echo}).to_string(), &names).await.text, "", "{echo}");
    }
    for said in ["Noor Trading", "Khalid from Al Noor Trading", "Khalid, Al Noor Trading, Riyadh, tomorrow"] {
        assert_eq!(heard(&json!({"text": said}).to_string(), &names).await.text, said, "somebody can have said this");
    }
    assert_eq!(heard(r#"{"text": " Khalid."}"#, &["Khalid"]).await.text, "");
    assert_eq!(heard(r#"{"text": " Khalid."}"#, &[]).await.text, "Khalid.");
    // The same name in other letters: Whisper writes a Persian ye where the list has an Arabic one.
    assert_eq!(heard(r#"{"text": "علی، نور"}"#, &["علي", "نور"]).await.text, "");
}

/// What comes of a clip asked for in `language`, when Whisper says that it heard `named`.
async fn asked_for(language: &str, english_inside: bool, named: Value, text: &str) -> Result<String, EngineError> {
    let vendor = PretendVendor::start().await;
    vendor.on(ROUTE, Reply::json(&json!({"language": named, "text": text}).to_string()));
    let ask = Ask { english_inside, ..Ask::new(language, &[]) };
    vendor.engine(ENGINE).hear(&clip(1_200), &ask).await.map(|heard| heard.text)
}

#[tokio::test]
async fn another_language_is_no_answer() {
    let (arabic, urdu) = ("السعر سبعة آلاف ريال", "قیمت سات ہزار ریال ہے");
    for (language, inside, named, text) in [
        ("ar", false, json!("Arabic"), arabic), ("ar", false, json!("ar"), arabic), ("ar", false, Value::Null, arabic), ("ur", false, json!("urdu"), urdu),
        ("ar", true, json!("english"), arabic),
    ] {
        assert_eq!(asked_for(language, inside, named.clone(), text).await.as_deref(), Ok(text), "{language}: {named}");
    }
    for (language, named, text) in [("ar", "english", arabic), ("ur", "hindi", urdu), ("en", "Arabic", "Yes.")] {
        assert_eq!(asked_for(language, false, json!(named), text).await, Err(EngineError::BadAnswer), "{language}: {named}");
    }
}

#[tokio::test]
async fn arabic_or_urdu_in_latin_letters_is_no_answer() {
    for (language, text) in [
        ("ar", "The price is seven thousand riyals"), ("ar", "As-sir saba'at alaf riyal"), ("ur", "Qeemat saat hazaar riyal hai"),
        ("ar", "Send me the invoice today, طيب"),
    ] {
        for inside in [false, true] {
            assert_eq!(asked_for(language, inside, json!(language), text).await, Err(EngineError::BadAnswer), "{text}");
        }
    }
    for (language, text) in [
        ("ar", "أرسل لي invoice اليوم قبل الساعة خمسة"), ("ur", "کل launch سے پہلے payment کر دیں گے"), ("ar", "7,000"), ("ar", ""), ("en", "Seven thousand riyals"),
    ] {
        assert_eq!(asked_for(language, false, json!(language), text).await.as_deref(), Ok(text), "{text}");
    }
}

#[tokio::test]
async fn a_clip_too_long_for_one_file_is_not_sent() {
    let vendor = PretendVendor::start().await;
    let long = clip(13 * 60 * 1000 + 1);
    assert_eq!(vendor.engine(ENGINE).hear(&long, &Ask::new("en", &[])).await.err(), Some(EngineError::TooLarge));
    assert!(vendor.requests().is_empty());
}
