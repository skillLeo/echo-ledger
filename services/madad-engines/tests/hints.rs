//! More help for an ear than names: the kind of talk and what it is about, as they were measured, in the vendor's own field. And the
//! fixed rule for everything an ear is told: never a number, a price, a date, a day or a percent. Every sentence is invented.
#![allow(clippy::unwrap_used)]

use madad_engines::testing::{PretendVendor, Reply, clip, terms};
use madad_engines::{Ask, terms as lock};
use serde_json::{Value, json};

const SONIOX: &str = "soniox-async-v6";
const ASSEMBLYAI: &str = "assemblyai-sync";
const OPENAI: &str = "gpt-transcribe";
const ENGINES: [&str; 3] = [SONIOX, ASSEMBLYAI, OPENAI];
/// An engine with no field for a line.
const GROQ: &str = "groq-whisper";
const GROQ_FORM: &str = "POST /openai/v1/audio/transcriptions";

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
async fn without_a_domain_and_a_topic_every_request_is_as_it_was() {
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
        for (domain, topic) in [("", ""), ("  ", "\n"), ("Villa 12", "the rent is nine thousand")] {
            let vendor = self::vendor().await;
            vendor.engine(engine).hear(&clip(1_200), &Ask::new("en", &names).about(domain, topic)).await.unwrap();
            assert_eq!(told(&vendor, engine), want, "{engine}");
        }
    }
}

#[tokio::test]
async fn each_engine_gets_what_was_measured_with_it_in_its_own_field_and_assemblyai_gets_none() {
    let names = terms(&["Khalid", "Harbor Foods"]);
    let ask = Ask::new("ar", &names).with_english(true).about(" software\tproject ", "  The website and the\tmobile app ");

    let vendor = vendor().await;
    vendor.engine(SONIOX).hear(&clip(1_200), &ask).await.unwrap();
    assert_eq!(
        vendor.one(ORDER).json()["context"],
        json!({
            "general": [{"key": "domain", "value": "software project"}, {"key": "topic", "value": "The website and the mobile app"}],
            "terms": ["Khalid", "Harbor Foods"],
        })
    );

    // AssemblyAI heard no better with it: its names, and nothing more.
    vendor.engine(ASSEMBLYAI).hear(&clip(1_200), &ask).await.unwrap();
    let config = vendor.one(SYNC).parts()[0].json();
    assert_eq!(config.get("prompt"), None);
    assert_eq!(config["keyterms_prompt"], json!(["Khalid", "Harbor Foods"]));
    assert_eq!(told(&vendor, ASSEMBLYAI).len(), 2, "the two names");

    // gpt-transcribe was measured with the topic alone.
    vendor.engine(OPENAI).hear(&clip(1_200), &ask).await.unwrap();
    let told = told(&vendor, OPENAI);
    assert_eq!(field(&told, "prompt"), ["The website and the mobile app."]);
    assert_eq!(told.len(), 3, "the prompt and the two names");
    assert_eq!(field(&told, "keywords[]"), ["Khalid", "Harbor Foods"]);
}

#[tokio::test]
async fn one_of_the_two_lines_alone_goes_alone() {
    for (domain, topic, soniox) in [
        ("", "The website", json!([{"key": "topic", "value": "The website"}])),
        ("software project", "", json!([{"key": "domain", "value": "software project"}])),
        // The one with a number is dropped whole, and the other one stays.
        ("Villa 12", "ویب سائٹ", json!([{"key": "topic", "value": "ویب سائٹ"}])),
    ] {
        let ask = Ask::new("ur", &[]).about(domain, topic);
        let vendor = vendor_that_hears("ہم ویب سائٹ دیکھتے ہیں").await;
        vendor.engine(SONIOX).hear(&clip(1_200), &ask).await.unwrap();
        assert_eq!(vendor.one(ORDER).json()["context"], json!({"general": soniox}), "no empty list of names beside it");
        vendor.engine(ASSEMBLYAI).hear(&clip(1_200), &ask).await.unwrap();
        assert!(told(&vendor, ASSEMBLYAI).is_empty(), "AssemblyAI is told nothing");
    }
    // OpenAI calls Urdu by another answer here, so it is asked in English.
    for (domain, topic) in [("", "The website"), ("software project", "The website"), ("Villa 12", "The website")] {
        let vendor = vendor().await;
        vendor.engine(OPENAI).hear(&clip(1_200), &Ask::new("en", &[]).about(domain, topic)).await.unwrap();
        assert_eq!(told(&vendor, OPENAI), [("prompt".to_owned(), "The website.".to_owned())]);
    }
    // A domain without a topic is nothing gpt-transcribe was measured with.
    for (domain, topic) in [("software project", ""), ("software project", "the rent is nine thousand")] {
        let vendor = vendor().await;
        vendor.engine(OPENAI).hear(&clip(1_200), &Ask::new("en", &[]).about(domain, topic)).await.unwrap();
        assert!(told(&vendor, OPENAI).is_empty());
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
    // places in a row
    ("the tenth shipment", false),
    ("sixth floor office", false),
    ("الدفعة الثالثة", false),
    ("الدفعة الرابعة", false),
    ("المرحلة الخامسة", false),
    ("تیسری قسط", false),
    ("پانچویں قسط", false),
    ("بیسواں آرڈر", false),
    ("teesri qist", false),
    ("tisri qist", false),
    ("doosra phase", false),
    ("the sixth payment", false),
    ("thousands of units", false),
    ("ہزاروں روپے", false),
    ("آلاف القطع", false),
    ("hazaron rupay", false),
    // shares and parts
    ("نصف المبلغ", false),
    ("ربع الكمية", false),
    ("آدھی قیمت", false),
    ("aadhi qeemat", false),
    ("double the order", false),
    ("triple pack", false),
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
    ("Jan invoice", false),
    ("the Sept report", false),
    ("فاتورة آذار", false),
    ("تقرير شباط", false),
    ("حملة رمضان", false),
    ("Ramadan campaign", false),
    ("march ka bill", false),
    ("Jan invoice for Harbor Foods", false),
    ("التسليم في شباط", false),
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
    ("Tues meeting", false),
    ("Fridays only", false),
    ("اجتماع الغد", false),
    ("الأحد والخميس", false),
    ("آج کی کال", false),
    ("\u{6a9}\u{644} کی کال", false),
    ("aaj ki call", false),
    ("parson ka kaam", false),
    ("Delivery of the logo on Mon", false),
    ("Site visit Sat", false),
    ("موعد التسليم خميس", false),
    ("jumayraat ki meeting", false),
    ("jumairat ko call", false),
    ("peer ko meeting", false),
    // percents
    ("fifteen percent discount", true),
    ("15% off", true),
    ("the discount percent", false),
    ("خصم عشرين بالمية", true),
    ("دس فیصد رعایت", true),
    ("das fisad", true),
    ("pct discount", false),
    ("خصم بالمئه", false),
    ("رعایت فی صد میں", false),
    ("feesad ki riayat", false),
    // lengths of time and times
    ("a three month contract", false),
    ("the annual plan", false),
    ("quarterly review", false),
    ("اشتراك شهري", false),
    ("عقد سنوي", false),
    ("خطة أسبوعين", false),
    ("ماہانہ رپورٹ", false),
    ("سالانہ معاہدہ", false),
    ("mahana report", false),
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
        "تین", "tenth", "sixth", "الثالثة", "الرابعة", "الخامسة", "تیسری", "پانچویں", "بیسواں", "teesri", "doosra", "نصف", "ربع",
        "آدھی", "aadhi", "double", "triple", "jan", "sept", "آذار", "شباط", "رمضان", "ramadan", "tues", "fridays", "الغد",
        "الأحد", "والخميس", "آج", "\u{6a9}\u{644}", "aaj", "parson", "annual", "quarterly", "شهري", "سنوي", "أسبوعين", "ماہانہ",
        "سالانہ", "mahana", "tisri", "thousands", "ہزاروں", "hazaron", "شباط", "mon", "sat", "خميس", "jumayraat", "jumairat", "peer", "pct",
        "بالمئه", "صد", "feesad",
    ];
    let low = text.to_lowercase();
    let words: Vec<&str> = low.split(|c: char| !c.is_alphanumeric()).collect();
    text.chars().any(|c| c.is_numeric() || c == '%' || c == '٪') || WORDS.iter().any(|word| words.contains(word))
}

#[tokio::test]
async fn no_line_that_says_a_number_a_price_a_date_a_day_or_a_percent_goes_out_and_no_name_that_the_names_rule_forbids() {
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
            // As the domain, as the topic, and as a name, with a good one beside it each time.
            for (domain, topic) in [(bad, "The website"), ("software project", bad), (bad, bad)] {
                let vendor = vendor().await;
                vendor.engine(engine).hear(&clip(1_200), &Ask::new("en", &names).about(domain, topic)).await.unwrap();
                let told = told(&vendor, engine);
                for (field, text) in &told {
                    assert!(!says_a_number(text), "{engine}, {field}: {text}");
                }
                let all: String = told.iter().map(|(_, text)| text.as_str()).collect::<Vec<_>>().join(" | ");
                assert!(all.contains("Khalid"), "{engine}: the good name stays");
                // Soniox is told both lines, gpt-transcribe the topic, AssemblyAI none.
                let (takes_domain, takes_topic) = (engine == SONIOX, engine != ASSEMBLYAI);
                assert_eq!(all.contains("software project"), takes_domain && domain == "software project", "{engine}: the good line stays, {all}");
                assert_eq!(all.contains("The website"), takes_topic && topic == "The website", "{engine}: the good line stays, {all}");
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

#[test]
fn a_word_of_the_list_is_found_however_it_is_typed() {
    for typed in [
        // more than one, and capitals
        "Fridays", "TUESDAYS only", "Weeks", "Mondays", "Halves",
        // what Arabic writes inside the word: and, with, for, the
        "والخميس", "بالغد", "للأسبوع", "هالأسبوع", "وبالشهر", "فالثالث",
        // with the marks above and below the letters, and with a stretched word
        "غَدًا", "الأُسْبُوع", "شـهـر", "اليَوْم",
        // an alef with and without its hamza
        "اسبوع", "إسبوع", "الاحد", "اذار",
        // a sign nobody sees in the middle of a word
        "ہف\u{200c}تہ", "to\u{200b}morrow", "Fri\u{ad}day",
        // Urdu typed with the ya and the he of Arabic
        "\u{67e}\u{647}\u{644}\u{64a}", "\u{647}\u{641}\u{62a}\u{647}",
        // every Urdu place in a row, by its ending
        "ساتویں منزل", "پچیسواں", "سولہویں",
    ] {
        assert_eq!(lock::line(typed), None, "{typed}");
        assert_eq!(lock::line(&format!("موقع {typed} website")), None, "inside a line: {typed}");
    }
}

/// More lines that never go, of every kind and in every language: what two checkers and the builder tried against the lock.
const MORE: &[&str] = &[
    "next year's budget", "the seventh floor", "twelfth batch", "hundreds of orders", "mid March launch", "Wednesday standup", "weds sync",
    "Thurs demo", "end of Dec", "Sept release", "fortnightly sync", "biweekly call", "ninety days", "a dozen boxes", "twice a week",
    "once a month", "the 2nd phase", "second opinion", "tonight's call", "noon meeting", "midnight release", "five star hotel",
    "one stop shop", "zero waste", "half day", "year end closing", "monthly retainer", "daily standup", "weekend support", "annual report",
    "Eid offer", "Ramzan sale", "Christmas campaign", "New Year sale", "Black Friday", "seven units", "a hundred users", "couple of days",
    "three months plan", "two day workshop", "next Tuesday", "last quarter", "forty percent", "ten thousand", "price list of fifty",
    "Delivery of the logo on Mon", "Site visit Sat", "Jan invoice for Harbor Foods", "the sixth payment", "thousands of units", "pct discount",
    "اجتماع يوم الاثنين", "الأسبوع القادم", "الشهر الماضي", "السنة الجديدة", "العام المقبل", "بعد غد", "مرتين في الأسبوع", "المرحلة الثانية",
    "الطابق السابع", "العاشر من الشهر", "مئات الطلبات", "آلاف العملاء", "ثلث المبلغ", "عرض رمضان", "عيد الفطر", "تموز", "كانون الثاني",
    "حزيران", "ربع ساعة", "الخميس الجاي", "بكرا", "امبارح", "النهاردة", "يومياً", "ثلاثة أيام", "خمسين قطعة", "سبعة", "عشرة أيام", "أربع مراحل",
    "موعد التسليم خميس", "التسليم في شباط", "الدفعة الرابعة", "خصم بالمئه",
    "اگلے ہفتے کی میٹنگ", "پچھلے مہینے", "اگلے سال", "دوسرا مرحلہ", "سینکڑوں آرڈر", "لاکھوں صارفین", "تہائی حصہ", "رمضان آفر", "عید کی سیل",
    "بدھ کی میٹنگ", "ہر ماہ", "روزانہ رپورٹ", "آدھا کام", "دو گنا", "پرسوں", "سہ ماہی رپورٹ", "دسویں سالگرہ", "تین دن", "سات یونٹ", "دو ہفتے", "پانچ",
    "ہزاروں روپے", "تیسری قسط", "رعایت فی صد میں",
    "agle hafte meeting", "pichle mahine", "agle saal", "dusra marhala", "satwin manzil", "sainkron order", "lakhon users", "ramzan offer",
    "eid ki sale", "budh ko meeting", "har maah", "rozana report", "aadha kaam", "do guna", "parso", "teen mahine", "pehli qist",
    "daswin saalgirah", "itwaar", "aglay haftay", "saalana fees", "kal subah", "aj shaam", "jumma mubarak", "teen din", "saat unit",
    "do hafte", "paanch", "ek hazar", "das din", "char mahine", "bees log", "jumayraat ki meeting", "teesri qist",
];

#[test]
fn many_more_lines_with_a_number_a_date_a_day_or_a_share_never_go() {
    let through: Vec<&str> = MORE.iter().copied().filter(|bad| lock::line(bad).is_some() || lock::line(&format!("website {bad} app")).is_some()).collect();
    assert_eq!(through, [""; 0]);
    assert!(MORE.len() > 140);
}

#[test]
fn a_line_without_any_of_it_still_goes() {
    // The lock errs to the careful side, but it does not take everything.
    for good in [
        "Support for the mobile app",
        "New brand and packaging design",
        "تصميم الشعار والهوية",
        "تطبيق التوصيل للمطاعم",
        "نئی ویب سائٹ کا ڈیزائن",
        "موبائل ایپ اور ادائیگی کا نظام",
        "naya website design",
        "Karachi office ki website",
        // The sentences the engines were measured with.
        "software project",
        "research group",
        "Students plan a program that shows recorded meetings: the display, colours, segments, summaries and information density",
        "A research group talks about an eye tracking experiment: data formats, post-processing of the files and the schedule",
        // And words that only look or sound like one of the list.
        "Contact person and address",
        "Hair salon booking app",
        "Website redesign for the shop",
        "Delivery app for restaurants",
        "Payment gateway integration",
        "Online store with a cart",
        "Customer support chat",
        "Logo and brand colours",
        "تصميم موقع الشركة",
        "تطبيق حجز المواعيد",
        "خدمة العملاء والدعم الفني",
        "متجر إلكتروني للملابس",
        "بوابة الدفع الإلكتروني",
        "کمپنی کی ویب سائٹ",
        "آن لائن اسٹور",
        "کسٹمر سپورٹ",
        "ڈیلیوری ایپ",
        "ادائیگی کا طریقہ",
        "company ki website",
        "online store ka kaam",
        "delivery app banana hai",
        "naya logo design",
    ] {
        assert_eq!(lock::line(good).as_deref(), Some(good));
    }
}

#[tokio::test]
async fn an_answer_that_only_says_our_own_lines_back_is_no_answer() {
    // Where nobody speaks an engine may write what it was told. That is no word of the speaker.
    let ask = Ask::new("en", &[]).about("Harbor Foods shop", "The website and the mobile app");
    for (engine, said, is_ours) in [
        (SONIOX, "The website and the mobile app.", true),
        (SONIOX, "Harbor Foods shop", true),
        (SONIOX, "harbor foods shop the website and the mobile app", true),
        (OPENAI, "The website and the mobile app.", true),
        // gpt-transcribe is not told the domain: a person who says these words said them.
        (OPENAI, "Harbor Foods shop", false),
    ] {
        let vendor = vendor_that_hears(said).await;
        let heard = vendor.engine(engine).hear(&clip(1_200), &ask).await.unwrap();
        assert_eq!(heard.text.is_empty() && heard.words.is_empty(), is_ours, "{engine}: {said}");
        // The same words from an ear that was told nothing are its own.
        let vendor = vendor_that_hears(said).await;
        let heard = vendor.engine(engine).hear(&clip(1_200), &Ask::new("en", &[])).await.unwrap();
        assert!(!heard.text.is_empty(), "{engine}: {said}");
    }
    // More than our lines is an answer.
    let vendor = vendor_that_hears("we open the website and the mobile app today").await;
    let ask = Ask::new("en", &[]).about("The website and the mobile app", "");
    assert_eq!(vendor.engine(SONIOX).hear(&clip(1_200), &ask).await.unwrap().text, "we open the website and the mobile app today");
}

#[tokio::test]
async fn an_ear_that_is_not_told_the_lines_hears_such_a_sentence_as_said_and_pays_nothing_for_them() {
    // AssemblyAI's driver sends no line, and Groq's Whisper stands for the engines with no field for one. A person who says
    // these words said them: nobody told this ear.
    let whisper = r#"{"task": "transcribe", "language": "English", "duration": 1.2, "text": " Harbor Foods shop", "words": [
        {"word": "Harbor", "start": 0.12, "end": 0.48}, {"word": " Foods", "start": 0.5, "end": 0.79}, {"word": " shop", "start": 0.8, "end": 1.01}],
        "segments": [{"id": 0, "seek": 0, "start": 0, "end": 1.2, "text": " Harbor Foods shop", "tokens": [50365, 2407], "temperature": 0,
        "avg_logprob": -0.21, "compression_ratio": 0.93, "no_speech_prob": 0.012}], "x_groq": {"id": "req_01"}}"#;
    let sync = r#"{"text": "Harbor Foods shop", "words": [
        {"text": "Harbor", "start": 100, "end": 400, "confidence": 0.9}, {"text": "Foods", "start": 410, "end": 700, "confidence": 0.9},
        {"text": "shop", "start": 710, "end": 1000, "confidence": 0.9}], "confidence": 0.9}"#;
    let hear = async |engine: &'static str, ask: Ask<'static>| {
        let vendor = PretendVendor::start().await;
        vendor.always(SYNC, Reply::json(sync));
        vendor.always(GROQ_FORM, Reply::json(whisper));
        let heard = vendor.engine(engine).hear(&clip(1_200), &ask).await.unwrap();
        (vendor, heard)
    };
    for engine in [ASSEMBLYAI, GROQ] {
        let (_, plain) = hear(engine, Ask::new("en", &[])).await;
        let (vendor, helped) = hear(engine, Ask::new("en", &[]).about("The website and the mobile app", "Harbor Foods shop")).await;
        assert_eq!((helped.text.as_str(), helped.words.len()), ("Harbor Foods shop", 3), "{engine}");
        assert_eq!((plain.text.as_str(), plain.words.len()), ("Harbor Foods shop", 3), "{engine}");
        assert_eq!(helped.cost_micro_usd, plain.cost_micro_usd, "{engine}: nothing was sent, so nothing is paid for it");
        let sent: Vec<String> = match engine {
            ASSEMBLYAI => told(&vendor, ASSEMBLYAI).into_iter().map(|(_, text)| text).collect(),
            _ => vendor.one(GROQ_FORM).parts().into_iter().filter(|part| part.name != "file").map(|part| part.text()).collect(),
        };
        assert!(!sent.iter().any(|text| text.contains("Harbor") || text.contains("website")), "{engine}: {sent:?}");
    }
}

#[tokio::test]
async fn the_lines_cost_what_the_vendor_takes_for_them_and_stand_in_no_debug_text() {
    let ask = Ask::new("en", &[]).about("The website and the mobile app", "Harbor Foods shop");
    let shown = format!("{ask:?}");
    assert!(!shown.contains("website") && !shown.contains("Harbor"), "{shown}");
    assert!(shown.contains("domain") && shown.contains("topic"), "it says that they are there: {shown}");
    assert!(!format!("{:?}", Ask::new("en", &[])).contains("topic"));

    let vendor = vendor().await;
    let (plain, helped) = (
        vendor.engine(SONIOX).hear(&clip(1_200), &Ask::new("en", &[])).await.unwrap(),
        vendor.engine(SONIOX).hear(&clip(1_200), &ask).await.unwrap(),
    );
    assert!(helped.cost_micro_usd > plain.cost_micro_usd, "Soniox takes money for every token of the context");
    assert_eq!(format!("{helped:?}").contains("website"), format!("{plain:?}").contains("website"), "no line in what is printed of an answer");
}
