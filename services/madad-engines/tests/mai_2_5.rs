//! Microsoft's MAI-Transcribe: the exact request, and what is made of its answer. Every sentence is invented.
#![allow(clippy::unwrap_used)]

use madad_engines::testing::{Contract, KEY, PretendVendor, Reply, check_engine, clip, option, patient, terms};
use madad_engines::{Ask, EngineError, Heard, Settings, Word, registry};
use serde_json::{Value, json};

const ROUTE: &str = "POST /speechtotext/transcriptions:transcribe";
const LINE: &str = "POST /speechtotext/transcriptions:transcribe?api-version=2025-10-15";
/// Two phrases, as the vendor gives them: a line end between them in the whole text, places from the start of the clip,
/// and 0 for a confidence it does not have.
const GOOD: &str = r#"{
    "durationMilliseconds": 2400,
    "combinedPhrases": [{"text": "السعر سبعة آلاف ريال.\nنلتقي يوم الخميس."}],
    "phrases": [
        {
            "offsetMilliseconds": 120, "durationMilliseconds": 1070, "text": "السعر سبعة آلاف ريال.", "locale": "ar", "confidence": 0,
            "words": [
                {"text": "السعر", "offsetMilliseconds": 120, "durationMilliseconds": 360},
                {"text": "سبعة", "offsetMilliseconds": 500, "durationMilliseconds": 290},
                {"text": "آلاف", "offsetMilliseconds": 800, "durationMilliseconds": 210},
                {"text": "ريال.", "offsetMilliseconds": 1020, "durationMilliseconds": 170}
            ]
        },
        {
            "offsetMilliseconds": 1500, "durationMilliseconds": 800, "text": "نلتقي يوم الخميس.", "locale": "ar", "confidence": 0,
            "words": [
                {"text": "نلتقي", "offsetMilliseconds": 1500, "durationMilliseconds": 300},
                {"text": "يوم", "offsetMilliseconds": 1810, "durationMilliseconds": 140},
                {"text": "الخميس.", "offsetMilliseconds": 1960, "durationMilliseconds": 340}
            ]
        }
    ]
}"#;

/// [`GOOD`], as if it was heard in this language.
fn heard_in(locale: &str) -> Reply {
    Reply::json(&GOOD.replace(r#""locale": "ar""#, &format!(r#""locale": "{locale}""#)))
}

fn with_model(model: &str) -> Settings {
    Settings { model: Some(model.into()), ..patient() }
}

#[tokio::test]
async fn it_keeps_to_the_contract() {
    check_engine(&Contract { engine: "mai-2.5", language: "ar", not_heard: "zu", before: &[], route: ROUTE, good: GOOD }).await;
}

#[tokio::test]
async fn the_request_is_the_one_the_pages_describe() {
    let vendor = PretendVendor::start().await;
    vendor.on(ROUTE, Reply::json(GOOD));
    let (clip, names) = (clip(2_400), terms(&["خالد", "nine thousand", "Al Noor Trading"]));
    let heard = vendor.engine("mai-2.5").hear(&clip, &Ask::new("ar-AE", &names)).await.unwrap();
    assert_eq!(heard.terms_dropped, 1);

    let request = vendor.one(LINE);
    assert_eq!(request.header("ocp-apim-subscription-key"), KEY, "the key alone, without Bearer");
    let parts = request.parts();
    assert_eq!(parts.iter().map(|part| part.name.as_str()).collect::<Vec<_>>(), ["audio", "definition"]);
    assert_eq!((parts[0].mime.as_str(), parts[0].file_name.as_deref()), ("audio/wav", Some("clip.wav")));
    assert_eq!(parts[0].body, clip.wav(), "a WAV file with its header: raw samples are on no list of the vendor");
    assert_eq!((parts[1].mime.as_str(), parts[1].file_name.as_deref()), ("", None), "a plain field, no file");
    let definition = parts[1].json();
    assert_eq!(
        definition,
        json!({
            "enhancedMode": {
                "enabled": true,
                "model": "MAI-Transcribe-2",
                "modelOptions": {"timestamps": "word", "transcribeStyle": "verbatim"},
            },
            "locales": ["ar"],
            "profanityFilterMode": "None",
            "phraseList": {"phrases": ["خالد", "Al Noor Trading"]},
        })
    );
    // What the engine's row says of the request.
    for name in ["enhancedMode.modelOptions.transcribeStyle", "enhancedMode.modelOptions.timestamps", "profanityFilterMode"] {
        let sent = definition.pointer(&format!("/{}", name.replace('.', "/"))).and_then(Value::as_str);
        assert_eq!(sent, Some(option("mai-2.5", name)), "{name}");
    }
    assert_eq!(parts[0].mime, option("mai-2.5", "audio"));
}

#[tokio::test]
async fn one_bare_language_goes_out_also_with_english_inside_and_no_names_send_no_list() {
    let vendor = PretendVendor::start().await;
    let engine = vendor.engine("mai-2.5");
    for (ask, locale) in [
        (Ask::new("ar", &[]), "ar"),
        (Ask::new("ar-mixed", &[]), "ar"),
        (Ask::new("ur", &[]).with_english(true), "ur"),
        (Ask::new("ur-Latn", &[]), "ur"),
        (Ask::new("en-GB", &[]), "en"),
    ] {
        vendor.on(ROUTE, heard_in(locale));
        engine.hear(&clip(500), &ask).await.unwrap();
        assert_eq!(
            vendor.requests().pop().unwrap().part("definition").json(),
            json!({
                "enhancedMode": {
                    "enabled": true,
                    "model": "MAI-Transcribe-2",
                    "modelOptions": {"timestamps": "word", "transcribeStyle": "verbatim"},
                },
                "locales": [locale],
                "profanityFilterMode": "None",
            }),
            "{ask:?}"
        );
    }
}

#[tokio::test]
async fn at_most_ten_names_go_out_the_likeliest_first() {
    let vendor = PretendVendor::start().await;
    vendor.on(ROUTE, heard_in("en"));
    let names = terms(&[
        "Zarnak", "Belmira", "Tovash", "Quenly", "Orvind", "Lushka", "Pembry", "Dralto", "Yolvane", "Kestrin", "Murvane",
        "Fandrel",
    ]);
    let heard = vendor.engine("mai-2.5").hear(&clip(500), &Ask::new("en", &names)).await.unwrap();
    assert_eq!(vendor.one(LINE).part("definition").json()["phraseList"]["phrases"], json!(names[..10]));
    assert_eq!(heard.terms_dropped, 2);
}

#[tokio::test]
async fn the_released_model_is_the_usual_one_and_the_preview_has_to_be_named() {
    let vendor = PretendVendor::start().await;
    vendor.always(ROUTE, heard_in("ur"));
    for (engine, model) in [
        (vendor.engine("mai-2.5"), "MAI-Transcribe-2"),
        (vendor.engine_with("mai-2.5", &with_model("MAI-Transcribe-2.5")), "MAI-Transcribe-2.5"),
    ] {
        assert_eq!(engine.hear(&clip(500), &Ask::new("ur", &[])).await.unwrap().model, model);
        let sent = vendor.requests().pop().unwrap();
        assert_eq!(sent.part("definition").json()["enhancedMode"]["model"], model);
    }
    assert_eq!(registry::info("mai-2.5").unwrap().previews, ["MAI-Transcribe-2.5"]);
}

#[tokio::test]
async fn nothing_goes_out_in_a_language_only_the_preview_hears() {
    let vendor = PretendVendor::start().await;
    for language in ["cy", "hr", "jv", "my", "sr"] {
        let heard = vendor.engine("mai-2.5").hear(&clip(500), &Ask::new(language, &[])).await;
        assert_eq!(heard.err(), Some(EngineError::Unsupported), "{language}");
    }
    assert!(vendor.requests().is_empty());
}

#[tokio::test]
async fn the_phrases_become_one_text_and_one_list_of_words() {
    let vendor = PretendVendor::start().await;
    vendor.on(ROUTE, Reply::json(GOOD));
    let heard = vendor.engine("mai-2.5").hear(&clip(2_400), &Ask::new("ar", &[])).await.unwrap();
    let word = |text: &str, start_ms, end_ms| Word { text: text.into(), start_ms, end_ms, confidence: None };
    let ms = heard.ms;
    assert_eq!(heard.text, "السعر سبعة آلاف ريال. نلتقي يوم الخميس.", "one line");
    assert_eq!(
        heard,
        Heard {
            engine: "mai-2.5",
            model: "MAI-Transcribe-2",
            text: heard.text.clone(),
            words: vec![
                word("السعر", 120, 480),
                word("سبعة", 500, 790),
                word("آلاف", 800, 1010),
                word("ريال.", 1020, 1190),
                word("نلتقي", 1500, 1800),
                word("يوم", 1810, 1950),
                word("الخميس.", 1960, 2300),
            ],
            confidence: None, // the vendor's 0 is no confidence
            ms,
            billed_ms: 3_000, // whole seconds
            cost_micro_usd: 450, // at 0.54 USD an hour
            terms_dropped: 0,
        }
    );
}

async fn heard(answer: &Value) -> Heard {
    let vendor = PretendVendor::start().await;
    vendor.on(ROUTE, Reply::json(&answer.to_string()));
    vendor.engine("mai-2.5").hear(&clip(400), &Ask::new("ur", &[])).await.unwrap()
}

/// An answer of one-word phrases, each with what the vendor says of its confidence.
fn sure(confidences: &[Value]) -> Value {
    let phrases = confidences.iter().map(|confidence| {
        json!({"text": "جی", "words": [{"text": "جی", "offsetMilliseconds": 0, "durationMilliseconds": 90}], "confidence": confidence})
    });
    json!({"combinedPhrases": [{"text": "جی ".repeat(confidences.len())}], "phrases": phrases.collect::<Vec<_>>()})
}

#[tokio::test]
async fn a_confidence_of_zero_is_none_and_a_word_never_gets_its_phrases_one() {
    for (confidences, clip) in [
        (vec![json!(0)], None),
        (vec![json!(0.0)], None),
        (vec![Value::Null], None),
        (vec![json!(7)], None),
        (vec![json!(0.91)], Some(0.91)),
        (vec![json!(0.91), json!(0.62), json!(0.88)], Some(0.62)),
        (vec![json!(0.91), json!(0)], None),
        (vec![Value::Null, json!(0.91)], None),
    ] {
        let heard = heard(&sure(&confidences)).await;
        assert_eq!(heard.confidence, clip, "{confidences:?}");
        assert_eq!(heard.words.len(), confidences.len());
        assert!(heard.words.iter().all(|word| word.confidence.is_none()), "{confidences:?}: the vendor gives none for a word");
    }
}

#[tokio::test]
async fn an_answer_for_two_channels_or_in_another_language_is_none() {
    let phrases = |locales: [&str; 2]| locales.map(|locale| json!({"text": "جی", "locale": locale}));
    for (answer, error) in [
        (json!({"combinedPhrases": [{"text": "جی"}, {"text": "جی"}]}), Some(EngineError::BadAnswer)),
        (json!({"combinedPhrases": [{"text": "جی جی"}], "phrases": phrases(["hi-IN", "en-US"])}), Some(EngineError::BadAnswer)),
        (json!({"combinedPhrases": [{"text": "جی جی"}], "phrases": phrases(["ur-PK", "en-US"])}), None),
    ] {
        let vendor = PretendVendor::start().await;
        vendor.on(ROUTE, Reply::json(&answer.to_string()));
        assert_eq!(vendor.engine("mai-2.5").hear(&clip(400), &Ask::new("ur", &[])).await.err(), error, "{answer}");
    }
}

#[tokio::test]
async fn silence_is_an_answer_too() {
    for answer in [
        json!({"durationMilliseconds": 400, "combinedPhrases": [], "phrases": []}),
        json!({"durationMilliseconds": 400, "combinedPhrases": [{"text": ""}], "phrases": []}),
        json!({"combinedPhrases": [{"text": " \n"}], "phrases": [{"text": "", "confidence": 0}]}),
        json!({"combinedPhrases": []}),
    ] {
        let silent = heard(&answer).await;
        assert_eq!((silent.text.as_str(), silent.words.len(), silent.confidence), ("", 0, None), "{answer}");
        assert_eq!((silent.billed_ms, silent.cost_micro_usd), (1_000, 150), "a clip under a second is billed as one");
    }
}

#[tokio::test]
async fn without_every_place_the_text_alone_counts() {
    let placed = json!([{"text": "جی", "offsetMilliseconds": 0, "durationMilliseconds": 90}]);
    for words in [
        Value::Null,
        json!([]),
        json!([{"text": "کل", "durationMilliseconds": 90}]),
        json!([{"text": "کل", "offsetMilliseconds": 200}]),
        json!([{"text": "کل", "offsetMilliseconds": 200, "durationMilliseconds": 90}, {"text": "ملیں"}]),
    ] {
        let heard = heard(&json!({
            "combinedPhrases": [{"text": "جی کل ملیں"}],
            "phrases": [{"text": "جی", "words": placed}, {"text": "کل ملیں", "words": words}],
        }))
        .await;
        assert_eq!((heard.text.as_str(), heard.words.len()), ("جی کل ملیں", 0), "{words}: no hole that looks like silence");
    }
}

#[tokio::test]
async fn a_text_that_stands_in_the_phrases_only_is_not_lost() {
    let heard = heard(&json!({"combinedPhrases": [], "phrases": [{"text": "جی ہاں۔"}, {"text": "کل ملیں۔"}]})).await;
    assert_eq!(heard.text, "جی ہاں۔ کل ملیں۔");
}

#[tokio::test]
async fn a_mark_on_its_own_goes_to_the_word_before_and_strange_times_break_nothing() {
    let word = |text: &str, offset: f64, duration: f64| json!({"text": text, "offsetMilliseconds": offset, "durationMilliseconds": duration});
    let with_last = |offset, duration| {
        json!({
            "combinedPhrases": [{"text": "جی، 15 % ملے گا۔"}],
            "phrases": [{"text": "جی، 15 % ملے گا۔", "words": [
                word("جی", -20.0, 110.0),
                word("،", 110.0, 10.0),
                word("15", 130.0, 200.0),
                word("%", 330.0, 40.0),
                word("ملے", 370.0, -5.0),
                word("گا", offset, duration),
                word("۔", 0.0, 0.0),
            ]}],
        })
    };
    let heard_words = heard(&with_last(380.0, 50.0)).await.words;
    let words: Vec<_> = heard_words.iter().map(|word| (word.text.as_str(), word.start_ms, word.end_ms)).collect();
    assert_eq!(words, [("جی،", 0, 110), ("15", 130, 330), ("%", 330, 370), ("ملے", 370, 370), ("گا۔", 380, 400)]);

    let outside = heard(&with_last(1e300, 1e300)).await;
    assert_eq!((outside.text.as_str(), outside.words.len()), ("جی، 15 % ملے گا۔", 0), "no place in the clip: the text alone counts");
}

#[test]
fn the_key_goes_to_microsofts_own_hosts_and_singapore_is_the_usual_one() {
    let info = registry::info("mai-2.5").unwrap();
    assert_eq!(info.regions[0].name, "southeastasia");
    for region in info.regions {
        assert_eq!(region.base, format!("https://{}.api.cognitive.microsoft.com", region.name));
    }
}
