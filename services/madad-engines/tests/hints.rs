//! More help for an ear than names: what the call is about and the open project, each in the vendor's own field. And the
//! fixed rule for everything an ear is told: never a number, a price, a date, a day or a percent. Every sentence is invented.
#![allow(clippy::unwrap_used)]

use madad_engines::testing::{PretendVendor, Reply, clip, terms};
use madad_engines::{Ask, terms as lock};
use serde_json::{Value, json};

const SONIOX: &str = "soniox-async-v6";
const ASSEMBLYAI: &str = "assemblyai-sync";
const OPENAI: &str = "gpt-transcribe";
const ENGINES: [&str; 3] = [SONIOX, ASSEMBLYAI, OPENAI];

const ORDER: &str = "POST /v1/transcriptions";
const SYNC: &str = "POST /v1/transcribe";
const FORM: &str = "POST /v1/audio/transcriptions";
const JOB: &str = "/v1/transcriptions/73d4357d-cad2-4338-a60d-ec6f2044f721";
const FILE: &str = "/v1/files/84c32fc6-4fb5-4e7a-b656-b5ec70493753";

const WORDS: &str = r#"{"text": "we look at the website", "words": [
    {"text": "we", "start": 100, "end": 200, "confidence": 0.9}, {"text": "look", "start": 210, "end": 400, "confidence": 0.9},
    {"text": "at", "start": 410, "end": 480, "confidence": 0.9}, {"text": "the", "start": 490, "end": 560, "confidence": 0.9},
    {"text": "website", "start": 570, "end": 1000, "confidence": 0.9}], "confidence": 0.9}"#;
const TOKENS: &str = r#"{"id": "73d4357d-cad2-4338-a60d-ec6f2044f721", "text": "we look at the website", "tokens": [
    {"text": "we", "start_ms": 100, "end_ms": 200, "confidence": 0.9}, {"text": " look", "start_ms": 210, "end_ms": 400, "confidence": 0.9},
    {"text": " at", "start_ms": 410, "end_ms": 480, "confidence": 0.9}, {"text": " the", "start_ms": 490, "end_ms": 560, "confidence": 0.9},
    {"text": " website", "start_ms": 570, "end_ms": 1000, "confidence": 0.9}]}"#;
const PIECES: &str = r#"{"text": "we look at the website", "languages": [{"code": "en"}],
    "logprobs": [{"token": "we look at the website", "logprob": -0.1, "bytes": [119, 101]}]}"#;

/// A vendor that answers all three engines, and says `text` as what it heard.
async fn vendor_that_hears(text: &str) -> PretendVendor {
    let said = |answer: &str| Reply::json(&answer.replace("we look at the website", text));
    let vendor = PretendVendor::start().await;
    vendor.always("POST /v1/files", Reply::json(&format!(r#"{{"id": "{}"}}"#, FILE.rsplit('/').next().unwrap())));
    vendor.always(ORDER, Reply::json(&format!(r#"{{"id": "{}", "status": "queued"}}"#, JOB.rsplit('/').next().unwrap())));
    vendor.always(&format!("GET {JOB}"), Reply::json(r#"{"status": "completed"}"#));
    vendor.always(&format!("GET {JOB}/transcript"), said(TOKENS));
    vendor.always(&format!("DELETE {JOB}"), Reply::status(204));
    vendor.always(&format!("DELETE {FILE}"), Reply::status(204));
    vendor.always(SYNC, said(WORDS));
    vendor.always(FORM, said(PIECES));
    vendor
}

async fn vendor() -> PretendVendor {
    vendor_that_hears("we look at the website").await
}

/// Everything of a request that tells the engine what it may hear, as (field, text). The sound is not among it.
fn told(vendor: &PretendVendor, engine: &str) -> Vec<(String, String)> {
    let texts = |field: &str, value: &Value| -> Vec<(String, String)> {
        let mut all = Vec::new();
        let mut open = vec![value.clone()];
        while let Some(value) = open.pop() {
            match value {
                Value::String(text) => all.push((field.to_owned(), text)),
                Value::Array(items) => open.extend(items.into_iter().rev()),
                Value::Object(fields) => open.extend(fields.into_iter().rev().flat_map(|(key, value)| [value, Value::String(key)])),
                _ => {}
            }
        }
        all
    };
    match engine {
        SONIOX => vendor.one(ORDER).json().get("context").map(|context| texts("context", context)).unwrap_or_default(),
        ASSEMBLYAI => {
            let config = vendor.one(SYNC).parts()[0].json();
            let fields = config.as_object().unwrap().iter();
            let known = ["language_codes", "timestamps", "sample_rate", "channels"];
            fields.filter(|(key, _)| !known.contains(&key.as_str())).flat_map(|(key, value)| texts(key, value)).collect()
        }
        _ => {
            let known = ["model", "response_format", "include[]", "languages[]", "file"];
            let parts = vendor.one(FORM).parts().into_iter().filter(|part| !known.contains(&part.name.as_str()));
            parts.map(|part| (part.name.clone(), part.text())).collect()
        }
    }
}

fn field(told: &[(String, String)], name: &str) -> Vec<String> {
    told.iter().filter(|(field, _)| field == name).map(|(_, text)| text.clone()).collect()
}

#[tokio::test]
async fn without_a_topic_and_a_project_every_request_is_as_it_was() {
    let names = terms(&["Khalid", "Harbor Foods"]);
    for engine in ENGINES {
        let vendor = vendor().await;
        vendor.engine(engine).hear(&clip(1_200), &Ask::new("en", &names)).await.unwrap();
        let want: Vec<(String, String)> = match engine {
            SONIOX => vec![("context", "terms"), ("context", "Khalid"), ("context", "Harbor Foods")],
            ASSEMBLYAI => vec![("keyterms_prompt", "Khalid"), ("keyterms_prompt", "Harbor Foods")],
            _ => vec![("keywords[]", "Khalid"), ("keywords[]", "Harbor Foods")],
        }
        .into_iter()
        .map(|(field, text)| (field.to_owned(), text.to_owned()))
        .collect();
        assert_eq!(told(&vendor, engine), want, "{engine}");

        // And with lines that are empty, blank or all dropped, nothing new stands in it either.
        for (topic, project) in [("", ""), ("  ", "\n"), ("the rent is nine thousand", "Villa 12")] {
            let vendor = self::vendor().await;
            vendor.engine(engine).hear(&clip(1_200), &Ask::new("en", &names).about(topic, project)).await.unwrap();
            assert_eq!(told(&vendor, engine), want, "{engine}");
        }
    }
}

#[tokio::test]
async fn each_engine_gets_the_topic_and_the_project_in_its_own_field() {
    let names = terms(&["Khalid", "Harbor Foods"]);
    let ask = Ask::new("ar", &names).with_english(true).about("  The website and the\tmobile app ", "Harbor Foods shop");

    let vendor = vendor().await;
    vendor.engine(SONIOX).hear(&clip(1_200), &ask).await.unwrap();
    assert_eq!(
        vendor.one(ORDER).json()["context"],
        json!({
            "general": [{"key": "topic", "value": "The website and the mobile app"}, {"key": "project", "value": "Harbor Foods shop"}],
            "terms": ["Khalid", "Harbor Foods"],
        })
    );

    vendor.engine(ASSEMBLYAI).hear(&clip(1_200), &ask).await.unwrap();
    let config = vendor.one(SYNC).parts()[0].json();
    assert_eq!(config["prompt"], "Conversation in Arabic and English. The website and the mobile app. Harbor Foods shop.");
    assert_eq!(config["keyterms_prompt"], json!(["Khalid", "Harbor Foods"]));

    vendor.engine(OPENAI).hear(&clip(1_200), &ask).await.unwrap();
    let told = told(&vendor, OPENAI);
    assert_eq!(field(&told, "prompt"), ["The website and the mobile app. Harbor Foods shop."]);
    assert_eq!(field(&told, "keywords[]"), ["Khalid", "Harbor Foods"]);
}

#[tokio::test]
async fn one_of_the_two_lines_alone_goes_alone() {
    for (topic, project, soniox, assemblyai) in [
        ("The website", "", json!([{"key": "topic", "value": "The website"}]), "Conversation in Urdu. The website."),
        ("", "Harbor Foods", json!([{"key": "project", "value": "Harbor Foods"}]), "Conversation in Urdu. Harbor Foods."),
        // The one with a number is dropped whole, and the other one stays.
        ("ویب سائٹ", "Villa 12", json!([{"key": "topic", "value": "ویب سائٹ"}]), "Conversation in Urdu. ویب سائٹ."),
    ] {
        let ask = Ask::new("ur", &[]).about(topic, project);
        let vendor = vendor_that_hears("ہم ویب سائٹ دیکھتے ہیں").await;
        vendor.engine(SONIOX).hear(&clip(1_200), &ask).await.unwrap();
        assert_eq!(vendor.one(ORDER).json()["context"], json!({"general": soniox}), "no empty list of names beside it");
        vendor.engine(ASSEMBLYAI).hear(&clip(1_200), &ask).await.unwrap();
        assert_eq!(told(&vendor, ASSEMBLYAI), [("prompt".to_owned(), assemblyai.to_owned())]);
    }
    // OpenAI calls Urdu by another answer here, so it is asked in English.
    for (topic, project, openai) in [("The website", "", "The website."), ("", "Harbor Foods", "Harbor Foods."), ("The website", "Villa 12", "The website.")] {
        let vendor = vendor().await;
        vendor.engine(OPENAI).hear(&clip(1_200), &Ask::new("en", &[]).about(topic, project)).await.unwrap();
        assert_eq!(told(&vendor, OPENAI), [("prompt".to_owned(), openai.to_owned())]);
    }
}

/// THE FIXED RULE. Lines that must never reach an engine, in the three languages and in Roman Urdu. Each holds a number, a
/// price, a date, a day or a percent, in digits or in words. `true`: it never goes as a name either. The others are for the
/// names' own rule, which both locks share (`hint_terms.json` of madad-core): there a name may keep one number word up to ten
/// or the word of a day ("Khalid Three", "Friday Market").
const NEVER: &[(&str, bool)] = &[
    // numbers
    ("Villa 12", true),
    ("the nine thousand order", true),
    ("طلب خمسة آلاف قطعة", true),
    ("پانچ ہزار کا آرڈر", true),
    ("pandrah hazar ka order", true),
    ("٩٠٠٠", true),
    ("۹۰۰۰ کا بل", true),
    ("Phase two of the tower", false),
    ("the first payment", false),
    ("الدفعة الأولى", false),
    ("پہلی ادائیگی", false),
    ("half of the work", false),
    ("ڈیڑھ لاکھ", true),
    ("dhai lakh", true),
    // prices
    ("rent of SAR 9,000", true),
    ("nine thousand riyals for the logo", true),
    ("تسعة آلاف ريال", true),
    ("پندرہ ہزار روپے", true),
    ("fifty dollars a month", false),
    // dates
    ("delivery on 3 March", true),
    ("15 January 2027", true),
    ("۱۵ جنوری", true),
    ("التسليم في مارس", false),
    ("the March invoice", false),
    ("جنوری کا بل", false),
    // days
    ("the meeting on Friday", false),
    ("we deliver tomorrow", false),
    ("next week's visit", false),
    ("اجتماع يوم الخميس", false),
    ("التسليم غدا", false),
    ("بكرة نكمل", false),
    ("جمعرات کی میٹنگ", false),
    ("kal ki meeting", false),
    ("juma ko delivery", false),
    // percents
    ("fifteen percent discount", true),
    ("15% off", true),
    ("the discount percent", false),
    ("خصم عشرين بالمية", true),
    ("دس فیصد رعایت", true),
    ("das fisad", true),
    // lengths of time and times
    ("a three month contract", false),
    ("half past three", true),
    ("الساعة ثلاث", true),
    ("تین بجے", true),
];

/// A second, plain look at what left, by another way than the lock itself: digits of any script, a percent sign, and the
/// plain words of the three languages.
fn says_a_number(text: &str) -> bool {
    const WORDS: &[&str] = &[
        "thousand", "nine", "fifteen", "fifty", "two", "three", "first", "half", "percent", "riyals", "dollars", "march", "january", "friday",
        "tomorrow", "week", "month", "hazar", "pandrah", "lakh", "dhai", "fisad", "kal", "juma", "آلاف", "خمسة", "تسعة", "الأولى", "مارس",
        "الخميس", "غدا", "بكرة", "بالمية", "عشرين", "ثلاث", "ہزار", "پانچ", "پندرہ", "پہلی", "ڈیڑھ", "لاکھ", "جنوری", "جمعرات", "فیصد", "دس",
        "تین",
    ];
    let low = text.to_lowercase();
    let words: Vec<&str> = low.split(|c: char| !c.is_alphanumeric()).collect();
    text.chars().any(|c| c.is_numeric() || c == '%' || c == '٪') || WORDS.iter().any(|word| words.contains(word))
}

#[tokio::test]
async fn no_number_price_date_day_or_percent_goes_out_in_any_hint() {
    let never = || NEVER.iter().map(|(bad, _)| *bad);
    let inside = |bad: &str| format!("The website and {bad} for Harbor Foods");
    let unseen: Vec<&str> = never().filter(|bad| !says_a_number(bad)).collect();
    assert_eq!(unseen, [""; 0], "the test itself must see each of them");
    let got_through: Vec<&str> = never().filter(|bad| lock::line(bad).is_some() || lock::line(&inside(bad)).is_some()).collect();
    assert_eq!(got_through, [""; 0], "alone or inside a longer line");
    let names: Vec<String> = NEVER.iter().filter(|(_, as_a_name)| *as_a_name).map(|(bad, _)| (*bad).to_owned()).chain(terms(&["Khalid"])).collect();
    assert!(names.len() > 20);
    for engine in ENGINES {
        for bad in never() {
            // As the topic, as the project, and as a name, with a good one beside it each time.
            for (topic, project) in [(bad, "Harbor Foods"), ("The website", bad), (bad, bad)] {
                let vendor = vendor().await;
                vendor.engine(engine).hear(&clip(1_200), &Ask::new("en", &names).about(topic, project)).await.unwrap();
                let told = told(&vendor, engine);
                for (field, text) in &told {
                    assert!(!says_a_number(text), "{engine}, {field}: {text}");
                }
                let all: String = told.iter().map(|(_, text)| text.as_str()).collect::<Vec<_>>().join(" | ");
                assert!(all.contains("Khalid"), "{engine}: the good name stays");
                assert_eq!(all.contains("Harbor Foods"), project == "Harbor Foods", "{engine}: the good line stays, {all}");
                assert_eq!(all.contains("The website"), topic == "The website", "{engine}: the good line stays, {all}");
            }
        }
    }
}

#[test]
fn a_line_is_plain_words_and_stays_under_its_limit() {
    for good in ["Website and mobile app", "الموقع والتطبيق", "ویب سائٹ اور موبائل ایپ", "Harbor Foods shop in Riyadh", "Logo payment", "Discount", "Noor Trading"] {
        assert_eq!(lock::line(good).as_deref(), Some(good));
    }
    assert_eq!(lock::line("  The   website\n and\tthe app  ").as_deref(), Some("The website and the app"), "one line, single spaces");
    // What a vendor refuses a whole request for never goes.
    for refused in ["<b>Website</b>", "Website {app}", "a\\b", "web\u{0}site", "[Website]"] {
        assert_eq!(lock::line(refused), None, "{refused}");
    }
    for empty in ["", "   ", "\n\t"] {
        assert_eq!(lock::line(empty), None);
    }
    // A page of text is cut at a word, never in one.
    let long = "website ".repeat(100);
    let cut = lock::line(&long).unwrap();
    assert!(cut.chars().count() <= lock::MAX_LINE_CHARS && cut.ends_with("website") && cut.len() > lock::MAX_LINE_CHARS - 10, "{}", cut.len());
    let one_word = "k".repeat(lock::MAX_LINE_CHARS + 1);
    assert_eq!(lock::line(&one_word), None, "no word border to cut at");
    // A number behind the cut is a number all the same: the whole line is looked at.
    assert_eq!(lock::line(&format!("{long} nine thousand")), None);
}

#[tokio::test]
async fn an_answer_that_only_says_our_own_lines_back_is_no_answer() {
    // Where nobody speaks an engine may write what it was told. That is no word of the speaker.
    for said in ["The website and the mobile app.", "Harbor Foods shop", "the website and the mobile app harbor foods shop"] {
        for engine in ENGINES {
            let vendor = vendor_that_hears(said).await;
            let ask = Ask::new("en", &[]).about("The website and the mobile app", "Harbor Foods shop");
            let heard = vendor.engine(engine).hear(&clip(1_200), &ask).await.unwrap();
            assert_eq!((heard.text.as_str(), heard.words.len()), ("", 0), "{engine}: {said}");
            // The same words from an ear that was told nothing are its own.
            let vendor = vendor_that_hears(said).await;
            let heard = vendor.engine(engine).hear(&clip(1_200), &Ask::new("en", &[])).await.unwrap();
            assert!(!heard.text.is_empty(), "{engine}: {said}");
        }
    }
    // More than our lines is an answer.
    let vendor = vendor_that_hears("we open the website and the mobile app today").await;
    let ask = Ask::new("en", &[]).about("The website and the mobile app", "");
    assert_eq!(vendor.engine(ASSEMBLYAI).hear(&clip(1_200), &ask).await.unwrap().text, "we open the website and the mobile app today");
}

#[tokio::test]
async fn the_lines_cost_what_the_vendor_takes_for_them_and_stand_in_no_debug_text() {
    let ask = Ask::new("en", &[]).about("The website and the mobile app", "Harbor Foods shop");
    let shown = format!("{ask:?}");
    assert!(!shown.contains("website") && !shown.contains("Harbor"), "{shown}");
    assert!(shown.contains("topic") && shown.contains("project"), "it says that they are there: {shown}");
    assert!(!format!("{:?}", Ask::new("en", &[])).contains("topic"));

    let vendor = vendor().await;
    let (plain, helped) = (
        vendor.engine(SONIOX).hear(&clip(1_200), &Ask::new("en", &[])).await.unwrap(),
        vendor.engine(SONIOX).hear(&clip(1_200), &ask).await.unwrap(),
    );
    assert!(helped.cost_micro_usd > plain.cost_micro_usd, "Soniox takes money for every token of the context");
    assert_eq!(format!("{helped:?}").contains("website"), format!("{plain:?}").contains("website"), "no line in what is printed of an answer");
}
