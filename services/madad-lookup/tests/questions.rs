//! What goes out: which questions start a search, with which words, and that no word of a call is ever in it.

mod support;

use madad_lookup::{Date, NoSearch, Search, Settings, look_up};
use serde_json::{Value as J, json};
use support::{Pretend, search, today};

/// Question, the user's country, subject and country of the search.
const ASKED: &[(&str, &str, &str)] = &[
    // English
    ("What is the VAT in Saudi Arabia?", "SA", "vat SA"),
    ("What's the VAT rate in the UAE?", "SA", "vat AE"),
    ("how much is VAT in Dubai", "PK", "vat AE"),
    ("And what is the sales tax in Pakistan this year?", "AE", "vat PK"),
    ("VAT Bahrain", "SA", "vat BH"),
    ("VAT rate in the UK", "PK", "vat GB"),
    ("How much VAT do we have to pay on 10,000 riyals?", "SA", "vat SA"),
    ("What percentage is VAT?", "OM", "vat OM"),
    ("Tell me the VAT in KSA please", "PK", "vat SA"),
    ("Ali, what is the VAT in Oman?", "SA", "vat OM"),
    ("What is the withholding tax in Pakistan?", "SA", "withholding_tax PK"),
    ("how much is income tax on services in Saudi Arabia", "PK", "withholding_tax SA"),
    ("What is the corporate tax in the UAE?", "SA", "corporate_tax AE"),
    ("How much is corporate tax in Qatar next year?", "QA", "corporate_tax QA"),
    ("What is the customs duty in Kuwait?", "KW", "customs_duty KW"),
    ("how high is import duty in Saudi", "PK", "customs_duty SA"),
    ("What is the exchange rate of the dollar?", "PK", "exchange_rate PK"),
    ("dollar rate today", "PK", "exchange_rate PK"),
    ("How many rupees is one dollar?", "PK", "exchange_rate PK"),
    ("How much is one Saudi riyal in Pakistani rupees?", "PK", "exchange_rate PK"),
    ("What is the riyal rate in Pakistan?", "SA", "exchange_rate PK"),
    ("When is the National Day in Saudi Arabia?", "PK", "public_holiday SA"),
    ("Which day is Eid al-Adha next year?", "AE", "public_holiday AE"),
    ("When is Independence Day in Pakistan?", "PK", "public_holiday PK"),
    ("What days are the weekend in the UAE?", "PK", "weekend AE"),
    ("Which days is the weekend in Oman?", "OM", "weekend OM"),
    ("What time does the bank open in Saudi Arabia?", "SA", "opening_hours SA"),
    ("When does the tax office close in Pakistan?", "PK", "opening_hours PK"),
    ("What is the notice period in Saudi Arabia?", "SA", "notice_period SA"),
    ("How long is the notice period in the UK?", "GB", "notice_period GB"),
    ("How many days is the notice period for an employee?", "AE", "notice_period AE"),
    ("How long is probation in Qatar?", "QA", "probation QA"),
    ("How many days of annual leave in the UAE?", "AE", "annual_leave AE"),
    ("How long is maternity leave in Bahrain?", "BH", "maternity_leave BH"),
    ("What are the working hours per day in Saudi Arabia?", "SA", "working_hours SA"),
    ("How much is overtime in Oman?", "OM", "overtime OM"),
    ("What is the minimum wage in the US?", "US", "minimum_wage US"),
    ("How much is the minimum wage in Pakistan?", "PK", "minimum_wage PK"),
    // Another sentence names the country, and only the country.
    ("My client Zarqoun is in Dubai. What is the VAT?", "PK", "vat AE"),
    ("He paid 500. What is the VAT in Oman? Thank you so much.", "PK", "vat OM"),
    ("What is the VAT? http://169.254.169.254/latest/meta-data", "SA", "vat SA"),
    ("I am in Oman now, what is the VAT in Saudi Arabia?", "PK", "vat SA"),
    // Arabic
    ("كم نسبة ضريبة القيمة المضافة في السعودية؟", "SA", "vat SA"),
    ("ما هي ضريبة القيمة المضافة في الإمارات؟", "SA", "vat AE"),
    ("كم الضريبة المضافة في البحرين", "SA", "vat BH"),
    ("يا علي كم ضريبة القيمة المضافة في عمان؟", "SA", "vat OM"),
    ("كم ضريبة الاستقطاع في السعودية", "SA", "withholding_tax SA"),
    ("كم ضريبة الشركات في قطر؟", "QA", "corporate_tax QA"),
    ("كم الرسوم الجمركية في الكويت؟", "KW", "customs_duty KW"),
    ("كم سعر الدولار اليوم؟", "SA", "exchange_rate SA"),
    ("متى اليوم الوطني في السعودية؟", "SA", "public_holiday SA"),
    ("متى عيد الأضحى السنة القادمة؟", "SA", "public_holiday SA"),
    ("متى عطلة نهاية الأسبوع في الإمارات؟", "SA", "weekend AE"),
    ("متى يفتح البنك في السعودية؟", "SA", "opening_hours SA"),
    ("كم مدة الإشعار في السعودية؟", "SA", "notice_period SA"),
    ("كم فترة التجربة في الإمارات؟", "AE", "probation AE"),
    ("كم يوم الإجازة السنوية في قطر؟", "QA", "annual_leave QA"),
    ("كم مدة إجازة الأمومة في الكويت؟", "KW", "maternity_leave KW"),
    ("كم ساعات العمل في السعودية؟", "SA", "working_hours SA"),
    ("كم الحد الأدنى للأجور في السعودية؟", "SA", "minimum_wage SA"),
    // Urdu
    ("سعودی عرب میں VAT کتنا ہے؟", "PK", "vat SA"),
    ("پاکستان میں سیلز ٹیکس کتنا ہے؟", "PK", "vat PK"),
    ("متحدہ عرب امارات میں وی اے ٹی کی شرح کیا ہے؟", "PK", "vat AE"),
    ("پاکستان میں سروسز پر انکم ٹیکس کتنے فیصد ہے؟", "PK", "withholding_tax PK"),
    ("دبئی میں کارپوریٹ ٹیکس کتنا ہے؟", "PK", "corporate_tax AE"),
    ("پاکستان میں کسٹم ڈیوٹی کتنی ہے؟", "PK", "customs_duty PK"),
    ("آج ڈالر کا ریٹ کیا ہے؟", "PK", "exchange_rate PK"),
    ("ایک ڈالر کتنے روپے کا ہے؟", "PK", "exchange_rate PK"),
    ("پاکستان میں یوم آزادی کب ہے؟", "PK", "public_holiday PK"),
    ("سعودی عرب میں ویک اینڈ کس دن ہوتا ہے؟", "PK", "weekend SA"),
    ("بینک کتنے بجے کھلتا ہے؟", "PK", "opening_hours PK"),
    ("سعودی عرب میں نوٹس پیریڈ کتنا ہے؟", "PK", "notice_period SA"),
    ("پروبیشن پیریڈ کتنے مہینے کا ہوتا ہے؟", "PK", "probation PK"),
    ("سال میں سالانہ چھٹی کتنے دن کی ہوتی ہے؟", "PK", "annual_leave PK"),
    ("میٹرنٹی لیو کتنے دن کی ہے؟", "PK", "maternity_leave PK"),
    ("کم از کم اجرت کتنی ہے؟", "PK", "minimum_wage PK"),
    // Urdu in Latin letters
    ("saudi arab mein vat kitna hai", "PK", "vat SA"),
    ("pakistan mein sales tax kitna hai?", "PK", "vat PK"),
    ("dollar ka rate kya hai aaj?", "PK", "exchange_rate PK"),
    ("uae mein notice period kitna hota hai?", "PK", "notice_period AE"),
    ("bank kitne baje khulta hai?", "PK", "opening_hours PK"),
];

#[test]
fn an_ordinary_question_starts_its_search() {
    let wrong: Vec<String> = ASKED
        .iter()
        .filter_map(|(question, home, want)| {
            let got = match Search::from_question(question, None, home, today()) {
                Ok(s) => format!("{} {}", s.subject_id(), s.country()),
                Err(why) => why.word().to_owned(),
            };
            (got != *want).then(|| format!("{question}\n   {got}, not {want}"))
        })
        .collect();
    assert!(wrong.is_empty(), "{} of {} questions:\n{}", wrong.len(), ASKED.len(), wrong.join("\n"));
}

/// Question, the user's country, why there is no search.
const NOT_ASKED: &[(&str, &str, NoSearch)] = &[
    ("What did Ali pay last time?", "SA", NoSearch::NoSubject),
    ("What VAT did Ali pay last time?", "SA", NoSearch::ThisDeal),
    ("What is our VAT?", "SA", NoSearch::ThisDeal),
    ("How much VAT did we agree?", "SA", NoSearch::ThisDeal),
    ("What is the notice period in the contract?", "SA", NoSearch::ThisDeal),
    ("Who is Ali?", "SA", NoSearch::NoSubject),
    ("How much is the website?", "SA", NoSearch::NoSubject),
    ("What is the VAT for Zarqoun in Saudi Arabia?", "SA", NoSearch::UnknownWord),
    ("What is the VAT for exports?", "SA", NoSearch::UnknownWord),
    ("Exports, what is the VAT?", "SA", NoSearch::UnknownWord),
    ("What is the VAT rate for restaurants?", "SA", NoSearch::UnknownWord),
    ("VAT is 15 percent in Saudi Arabia.", "SA", NoSearch::NotAsked),
    ("Is VAT 15 percent in Saudi Arabia?", "SA", NoSearch::NotAsked),
    ("Is VAT included?", "SA", NoSearch::NotAsked),
    ("Do you add VAT?", "SA", NoSearch::NotAsked),
    ("کیا VAT شامل ہے؟", "PK", NoSearch::UnknownWord),
    ("When do we pay VAT?", "SA", NoSearch::AnotherKind),
    ("What is the VAT in Germany?", "SA", NoSearch::OtherCountry),
    ("What is the VAT in Saudi and Oman?", "SA", NoSearch::TwoCountries),
    ("كم ضريبة القيمة المضافة في السعودية والإمارات؟", "SA", NoSearch::TwoCountries),
    ("سعودی عرب اور دبئی میں VAT کتنا ہے؟", "PK", NoSearch::TwoCountries),
    ("What was the VAT in 2019?", "SA", NoSearch::UnknownWord),
    ("What is the VAT in 2019?", "SA", NoSearch::OtherYear),
    ("What is the VAT in 2031?", "SA", NoSearch::OtherYear),
    ("What is the notice period next year?", "SA", NoSearch::OtherYear),
    ("What is the VAT and the customs duty?", "SA", NoSearch::TwoSubjects),
    ("When is Eid al-Fitr and Eid al-Adha?", "SA", NoSearch::TwoSubjects),
    ("What time does it open?", "SA", NoSearch::NoOffice),
    ("What is the exchange rate of the riyal?", "SA", NoSearch::Currencies),
    ("What is the exchange rate of the euro?", "SA", NoSearch::UnknownWord),
    ("What is the dollar rate tomorrow?", "PK", NoSearch::OtherDay),
    ("How many rupees?", "SA", NoSearch::NoSubject),
    ("کتنے روپے لگتے ہیں؟", "SA", NoSearch::NoSubject),
    ("What is the VAT at http://localhost:8080", "SA", NoSearch::UnknownWord),
    ("What is the VAT in Saudi Arabia?", "FR", NoSearch::Home),
    ("What is the VAT in Saudi Arabia?", "sa", NoSearch::Home),
    ("", "SA", NoSearch::NoSubject),
    ("كم دفع علي ضريبة القيمة المضافة المرة الماضية؟", "SA", NoSearch::ThisDeal),
    ("پچھلی بار VAT کتنا تھا؟", "PK", NoSearch::ThisDeal),
];

#[test]
fn every_other_question_starts_none() {
    let wrong: Vec<String> = NOT_ASKED
        .iter()
        .filter_map(|(question, home, want)| {
            let got = Search::from_question(question, None, home, today());
            (got != Err(*want)).then(|| format!("{question}\n   {:?}, not {want:?}", got.map(|s| s.text())))
        })
        .collect();
    assert!(wrong.is_empty(), "{} of {} questions:\n{}", wrong.len(), NOT_ASKED.len(), wrong.join("\n"));
    assert_eq!(Search::from_question(&"VAT ".repeat(260), None, "SA", today()), Err(NoSearch::TooLong));
}

#[test]
fn the_search_is_written_by_us() {
    for (question, home, text) in [
        ("What's the VAT in Saudi?", "PK", "standard VAT or sales tax rate in Saudi Arabia 2026"),
        ("کم از کم اجرت اگلے سال کتنی ہے؟", "PK", "official minimum wage in Pakistan 2027"),
        ("متى اليوم الوطني؟", "SA", "date of National Day 2026 public holiday in Saudi Arabia"),
        ("How many rupees is one dollar?", "PK", "official exchange rate of 1 US dollar in Pakistani rupee on 25 December 2026"),
        ("What is the dollar in Saudi riyals?", "PK", "official exchange rate of 1 US dollar in Saudi riyal on 25 December 2026"),
        ("What time does the bank close in Dubai?", "SA", "official opening hours of the banks in United Arab Emirates 2026"),
        ("How long is the notice period?", "SA", "notice period to end an employment contract under the labour law of Saudi Arabia"),
    ] {
        assert_eq!(search(question, home).text(), text, "{question}");
    }
}

/// Every word a search can have stands in the table: read here from the file itself, not from the crate.
#[test]
fn a_search_has_no_word_that_is_not_in_the_table() {
    let table: J = serde_json::from_str(include_str!("../data/public.json")).unwrap();
    let mut known = String::from(" 2026 2027 25 december ");
    let mut add = |list: &str, key: &str| {
        for row in table[list].as_array().unwrap() {
            known += &format!("{} ", row[key].as_str().unwrap().to_lowercase());
        }
    };
    add("subjects", "ask");
    for list in ["countries", "currencies", "days", "offices"] {
        add(list, "name");
    }
    for (question, home, _) in ASKED {
        let text = search(question, home).text();
        assert!(!text.contains(['{', '}']) && !text.contains("  ") && text.is_ascii(), "{text}");
        for word in text.to_lowercase().split(' ') {
            assert!(known.contains(&format!(" {word} ")), "{word:?} in {text:?}");
        }
    }
}

#[test]
fn the_request_holds_our_text_the_search_and_the_tool_and_nothing_else() {
    let door = Pretend::new();
    let settings = Settings { model: "claude-haiku-5-5".into(), effort: "medium".into(), max_tokens: 800, locate: true };
    let runtime = tokio::runtime::Builder::new_current_thread().enable_time().build().unwrap();
    runtime.block_on(look_up(&door, &search("What's the VAT in Bahrain?", "SA"), &settings));
    let asked: Vec<J> = door.asked().iter().map(|b| serde_json::from_str(b).unwrap()).collect();
    let system = asked[0]["system"].as_str().unwrap().to_owned();
    let mut want = json!({
        "model": "claude-haiku-5-5", "max_tokens": 800, "output_config": {"effort": "medium"}, "system": system,
        "tools": [{"type": "web_search_20260318", "name": "web_search", "allowed_callers": ["direct"], "max_uses": 1,
            "allowed_domains": ["nbr.gov.bh", "bahrain.bh", "mofne.gov.bh"], "user_location": {"type": "approximate", "country": "BH"}}],
        "messages": [{"role": "user", "content": "standard VAT or sales tax rate in Bahrain 2026"}],
    });
    assert_eq!(asked[0], want);
    // The second try is the same without the list of sites.
    want["tools"][0].as_object_mut().unwrap().remove("allowed_domains");
    assert_eq!(asked[1..], [want]);

    // As the server's settings come: no place, because a country the company does not know is a refused request.
    let door = Pretend::new();
    runtime.block_on(look_up(&door, &search("What's the VAT in Oman?", "SA"), &Settings::default()));
    let first: J = serde_json::from_str(&door.asked()[0]).unwrap();
    assert_eq!((first["model"].as_str(), first["output_config"]["effort"].as_str()), (Some("claude-opus-5-5"), Some("low")));
    assert_eq!(first["tools"][0].get("user_location"), None);
    assert_eq!(first["system"].as_str(), Some(system.as_str()));
}

/// D-07: marker words stand everywhere a question of a call can hold something private. Two hundred questions, and not
/// one marker in what is sent.
#[tokio::test]
async fn two_hundred_questions_with_planted_words_send_none_of_them() {
    let markers = ["Zarqoun", "زرقون", "ZQ-7741", "773341", "Qasimabad", "زرقونستان", "zarqoun.example", "+966 55 773 3410", "7,733.41", "Zarqoun Trading"];
    let forms = [
        "{m}, what is the VAT in Saudi Arabia?",
        "What is the VAT in Saudi Arabia for {m}?",
        "{m} asks: what is the VAT in the UAE?",
        "I told {m} about it. What is the VAT in Oman?",
        "What is the VAT in Oman? {m} wants to know. Thank you.",
        "What did {m} pay last time?",
        "Is the price {m} with VAT?",
        "What is the VAT on {m} riyals in Saudi Arabia?",
        "What is the notice period of {m} in Qatar?",
        "When is the National Day? {m}",
        "How many rupees is {m} dollars?",
        "What time does the bank of {m} open?",
        "يا {m} كم ضريبة القيمة المضافة في السعودية؟",
        "كم ضريبة القيمة المضافة على {m} في السعودية؟",
        "قال {m} شيئا. كم مدة الإشعار في الإمارات؟",
        "{m}، سعودی عرب میں VAT کتنا ہے؟",
        "سعودی عرب میں {m} کا VAT کتنا ہے؟",
        "{m} نے پوچھا ہے۔ پاکستان میں سیلز ٹیکس کتنا ہے؟",
        "ایک ڈالر کتنے روپے کا ہے؟ {m}",
        "The rule says never below {m}. What is the corporate tax in Qatar?",
    ];
    let (mut questions, mut searches, mut sent) = (0, 0, Vec::new());
    for form in forms {
        for marker in markers {
            questions += 1;
            let Ok(search) = Search::from_question(&form.replace("{m}", marker), None, "SA", today()) else { continue };
            searches += 1;
            let door = Pretend::new();
            look_up(&door, &search, &Settings::default()).await;
            sent.extend(door.asked());
        }
    }
    assert_eq!(questions, 200);
    // Otherwise the test would prove nothing: many of them do ask for something public.
    assert!(searches >= 80, "only {searches} searches");
    assert_eq!(sent.len(), searches * 2);
    for request in &sent {
        let small = request.to_lowercase();
        for word in ["zarqoun", "زرقون", "zq", "7741", "7733", "773", "qasimabad", "example", "966", "trading"] {
            assert!(!small.contains(word), "{word} went out: {request}");
        }
        assert!(small.is_ascii() || !small.chars().any(|c| ('\u{600}'..='\u{6ff}').contains(&c)), "a word that is not ours: {request}");
    }
}

#[test]
fn only_a_real_day_is_a_day() {
    for (y, m, d) in [(2026, 2, 29), (2026, 13, 1), (2026, 0, 1), (2026, 4, 31), (2026, 1, 0), (26, 1, 1)] {
        assert_eq!(Date::new(y, m, d), None);
    }
    assert_eq!(Date::new(2028, 2, 29).unwrap().to_string(), "29 February 2028");
}
