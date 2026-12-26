//! The open question: "15% or 50%?", the words our user can ask with, and the line that answers.

mod facts_help;

use facts_help::{ear2, heard, job, names, words};
use madad_record::facts::{answers, either, finished, question, same, with_ear2};
use madad_record::record::{Fact, Reading, State};
use serde_json::{Value, json};

fn reading(value: Value, unit: Option<&str>, text: &str) -> Reading {
    Reading { kind: None, value: Some(value), unit: unit.map(String::from), text: text.into(), ears: 1 }
}

/// `value | unit | text`, two of them.
fn pair(a: (Value, &str, &str), b: (Value, &str, &str)) -> Vec<Reading> {
    let one = |(v, unit, text): (Value, &str, &str)| reading(v, Some(unit).filter(|u| !u.is_empty()), text);
    vec![one(a), one(b)]
}

fn fact(kind: &str, value: Value, unit: Option<&str>) -> Fact {
    serde_json::from_value(json!({"kind": kind, "value": value, "unit": unit, "state": "clear", "in_shown": [0, 1]})).unwrap()
}

/// The readings two ears leave open for these two versions of a line, with their kind.
fn doubt(lang: &str, one: &str, other: &str) -> (String, Vec<Reading>) {
    let names = names();
    let settled = with_ear2(&job(one, lang, words(one, &[]), &names), &ear2(other), &names);
    let open = settled.facts.into_iter().find(|f| f.state == State::Checking).unwrap_or_else(|| panic!("no doubt: {one} / {other}"));
    (open.kind, open.readings)
}

// ---- same

#[test]
fn what_counts_as_the_same() {
    let riyals = |unit| fact("amount", json!(9000), unit);
    assert!(same(&riyals(Some("riyal")), &riyals(Some("SAR"))));
    assert!(same(&riyals(Some("riyal")), &fact("number", json!(9000), None)));
    assert!(!same(&riyals(Some("riyal")), &riyals(Some("dollar"))));
    assert!(!same(&riyals(Some("riyal")), &fact("amount", json!(7000), Some("riyal"))));
    assert!(!same(&fact("percent", json!(15), None), &fact("percent", json!(50), None)));
    assert!(same(&fact("not", Value::Null, None), &fact("not", Value::Null, None)));
    assert!(!same(&fact("not", Value::Null, None), &fact("not", json!("not"), None)));
    assert!(!same(&fact("yesno", json!("yes"), None), &fact("yesno", json!("not yet"), None)));
    // as the shared rules have it: a unit that only one of them has is no other value, two units are
    assert!(same(&fact("number", json!(3), None), &fact("duration", json!(3), Some("day"))));
    assert!(!same(&fact("duration", json!(3), Some("week")), &fact("duration", json!(3), Some("day"))));
    assert!(!same(&fact("number", json!(3), None), &fact("percent", json!(3), None)));
    let named = |value: &str, id: &str| Fact { name_id: Some(id.into()), ..fact("name", json!(value), None) };
    assert!(same(&named("Walid", "walid"), &named("وليد", "walid")));
    assert!(!same(&named("Walid", "walid"), &named("Khalid Al Mansoori", "khalid")));
}

// ---- either

#[test]
fn two_readings_in_one_short_question() {
    let percent = || pair((json!(15), "", "15%"), (json!(50), "", "50%"));
    let riyals = |a: &str, b: &str| pair((json!(7000), "riyal", a), (json!(9000), "riyal", b));
    let rows: Vec<(&str, Vec<Reading>, &str, &str)> = vec![
        ("percent", percent(), "en", "15% or 50%?"),
        ("percent", percent(), "ar", "15% أو 50%؟"),
        ("percent", percent(), "ur", "15% یا 50%؟"),
        ("percent", percent(), "ur-Latn", "15% ya 50%?"),
        ("percent", percent(), "tr", "15% / 50%?"),
        ("amount", riyals("7,000 ريال", "9,000 ريال"), "ar", "7,000 أو 9,000 ريال؟"),
        ("amount", riyals("7,000 ريال", "9,000 ريال"), "en", "7,000 or 9,000 riyals?"),
        ("amount", riyals("7,000 riyals", "9,000 riyals"), "ar", "7,000 أو 9,000 ريال؟"),
        ("amount", pair((json!(7000), "rupee", "7,000 روپے"), (json!(60000), "rupee", "60,000 روپے")), "ur", "7,000 یا 60,000 روپے؟"),
        (
            "amount",
            pair((json!(9000), "riyal", "9,000 riyals"), (json!(9000), "dollar", "9,000 dollars")),
            "en",
            "9,000 riyals or 9,000 dollars?",
        ),
        ("amount", pair((json!(7000), "SAR", "SAR 7,000"), (json!(9000), "SAR", "SAR 9,000")), "en", "SAR 7,000 or 9,000?"),
        ("duration", pair((json!(3), "day", "3 days"), (json!(3), "week", "3 weeks")), "ar", "3 أيام أو 3 أسابيع؟"),
        ("duration", pair((json!(5), "week", "5 weeks"), (json!(9), "week", "9 weeks")), "ur", "5 یا 9 ہفتے؟"),
        ("number", pair((json!(15), "", "15"), (json!(50), "", "50")), "en", "15 or 50?"),
        ("weekday", pair((json!("thursday"), "", "Thursday"), (json!("tuesday"), "", "Tuesday")), "ar", "الخميس أو الثلاثاء؟"),
        (
            "date",
            pair((json!({"day": 13, "month": 1}), "", "13 January"), (json!({"day": 30, "month": 1}), "", "30 January")),
            "ur",
            "13 جنوری یا 30 جنوری؟",
        ),
        ("time", pair((json!({"min": 195}), "", "3:15"), (json!({"min": 230}), "", "3:50")), "ar", "3:15 أو 3:50؟"),
        ("event", pair((json!("q3"), "", "third quarter"), (json!("q4"), "", "fourth quarter")), "ar", "الربع الثالث أو الربع الرابع؟"),
        (
            "event",
            pair((json!("q1"), "", "الربع الأول"), (json!("q2"), "", "الربع الثاني")),
            "en",
            "the first quarter or the second quarter?",
        ),
        ("not", pair((json!("not"), "", "can't"), (Value::Null, "", "can")), "en", "can't or can?"),
        ("not", pair((json!("not"), "", "ما نقدر"), (Value::Null, "", "نقدر")), "ar", "ما نقدر أو نقدر؟"),
    ];
    for (kind, readings, lang, wanted) in rows {
        assert_eq!(either(kind, &readings, lang).as_deref(), Some(wanted), "{kind} in {lang}");
    }
}

/// "1,200 reels" may be 1,200 riyals, and nobody heard riyals: in every language the word stands there that was heard, and not its coin.
#[test]
fn a_word_that_may_be_a_coin_stays_the_word_that_was_heard() {
    let reels = |v: u64, words: &'static str| (json!(v), "riyal", words);
    let rows: Vec<(Vec<Reading>, &str, &str, &str)> = vec![
        (pair((json!(12), "", "12"), reels(1200, "1,200 reels")), "en", "12 or 1,200 reels?", "12 or 1,200 reels?"),
        (pair((json!(12), "", "12"), reels(1200, "1,200 reels")), "ar", "12 أو 1,200 reels؟", "12 أو 1,200 reels؟"),
        (pair((json!(12), "", "12"), reels(1200, "1,200 reels")), "ur", "12 یا 1,200 reels؟", "12 یا 1,200 reels؟"),
        (pair((json!(82), "", "82"), reels(8200, "8,200 real")), "ur", "82 یا 8,200 real؟", "82 یا 8,200 real؟"),
        (pair((json!(24), "", "24"), (json!(2400), "dirham", "2,400 درام")), "en", "24 or 2,400 درام?", "24 or 2,400 درام?"),
        (pair(reels(1200, "1,200 reels"), reels(1350, "1,350 reels")), "ar", "1,200 أو 1,350 reels؟", "1,200 أو 1,350 reels؟"),
        (pair(reels(1200, "1,200 reels"), reels(1350, "1,350 riyals")), "ar", "1,200 reels أو 1,350 ريال؟", "1,200 reels أو 1,350 ريال؟"),
        (pair(reels(1200, "1,200 reels"), (json!(1200), "dollar", "1,200 dollars")), "en", "1,200 reels or 1,200 dollars?", "Reels or dollars?"),
        (pair(reels(1200, "1,200 reels"), (json!(1200), "dollar", "1,200 dollars")), "ar", "1,200 reels أو 1,200 دولار؟", "Reels أو دولار؟"),
        (pair(reels(1200, "300 1,200 reels"), (json!(1300), "riyal", "1,300 riyals")), "ar", "300، 1,200 reels أو 1,300 ريال؟", "300، 1,200 reels أو 1,300 ريال؟"),
        // Heard with its coin, it is the coin.
        (pair((json!(12), "", "12"), reels(1200, "1,200 riyals")), "ar", "12 أو 1,200 ريال؟", "12 أو 1,200 ريال؟"),
    ];
    for (readings, lang, words, asked) in rows {
        assert_eq!(either("amount", &readings, lang).as_deref(), Some(words), "{lang}");
        assert_eq!(question("amount", &readings, lang, lang).map(|q| q.text).as_deref(), Some(asked), "{lang}");
    }
    let days = pair((json!(3), "day", "3 real days"), (json!(3), "week", "3 weeks"));
    assert_eq!(either("duration", &days, "ar").as_deref(), Some("3 أيام أو 3 أسابيع؟"), "a word that is no coin here");
    let alone = pair((Value::Null, "", ""), reels(1200, "1,200 reels"));
    assert_eq!(question("amount", &alone, "ar", "ar").map(|q| q.text).as_deref(), Some("هل قلت 1,200 reels؟"));
}

#[test]
fn what_cannot_be_written_from_its_value_stays_out() {
    let not = pair((json!("not"), "", "can't"), (Value::Null, "", "can"));
    let word = pair((json!("partner"), "", "partner"), (json!("part"), "", "part"));
    let code = pair((json!("a12"), "", "A12"), (json!("a20"), "", "A20"));
    for lang in ["ar", "ur"] {
        for (kind, readings) in [("not", &not), ("word", &word), ("code", &code)] {
            assert_eq!(either(kind, readings, lang), None, "{kind} in {lang}");
        }
    }
    assert_eq!(either("word", &word, "en").as_deref(), Some("partner or part?"));
    assert_eq!(either("percent", &[], "en"), None);
    assert_eq!(either("percent", &[reading(json!(15), None, "15%")], "en"), None, "one reading is no question");
}

// ---- question

#[test]
fn a_question_nobody_can_mix_up_again() {
    let numbers = |a: u64, b: u64| pair((json!(a), "", ""), (json!(b), "", ""));
    let riyals = |a: u64, b: u64| pair((json!(a), "riyal", ""), (json!(b), "riyal", ""));
    let rows: Vec<(&str, Vec<Reading>, &str, &str)> = vec![
        ("percent", numbers(15, 50), "en", "One-five or five-zero?"),
        ("percent", numbers(50, 15), "en", "Five-zero or one-five?"),
        ("percent", numbers(15, 50), "ar", "خمسة عشر أم خمسون؟"),
        ("percent", numbers(15, 50), "ur", "پندرہ یا پچاس؟"),
        ("amount", riyals(15, 50), "en", "One-five or five-zero?"),
        ("amount", riyals(15000, 50000), "en", "One-five or five-zero thousand?"),
        ("amount", riyals(7000, 9000), "ar", "سبعة أو تسعة؟"),
        ("amount", riyals(7000, 9000), "en", "Seven or nine thousand?"),
        ("amount", pair((json!(7000), "rupee", ""), (json!(60000), "rupee", "")), "ur", "سات یا ساٹھ ہزار؟"),
        ("amount", pair((json!(7000), "rupee", ""), (json!(60000), "rupee", "")), "ur-Latn", "saat ya saath hazar?"),
        ("amount", pair((json!(9000), "riyal", ""), (json!(9000), "dollar", "")), "en", "Riyals or dollars?"),
        ("time", pair((json!({"min": 195}), "", "3:15"), (json!({"min": 230}), "", "3:50")), "en", "One-five or five-zero?"),
        ("time", pair((json!({"min": 240}), "", "4"), (json!({"min": 300}), "", "5")), "en", "Four or five?"),
        (
            "date",
            pair((json!({"day": 13, "month": 1}), "", ""), (json!({"day": 30, "month": 1}), "", "")),
            "en",
            "One-three or three-zero?",
        ),
        ("weekday", pair((json!("thursday"), "", "Thursday"), (json!("tuesday"), "", "Tuesday")), "en", "Thursday or Tuesday?"),
        ("yesno", pair((json!("yes"), "", "Yes"), (json!("no"), "", "No")), "ar", "نعم أو لا؟"),
        ("not", pair((json!("not"), "", "can't"), (Value::Null, "", "can")), "en", "Can't or can?"),
        ("name", pair((json!("Walid"), "", "Walid"), (json!("Khaled"), "", "Khaled")), "en", "Walid or Khaled?"),
        ("number", pair((Value::Null, "", "pages"), (json!(3), "", "3")), "en", "Did you say 3?"),
        ("number", pair((json!(15), "", "15"), (Value::Null, "", "pages")), "en", "Did you say one-five?"),
    ];
    for (kind, readings, lang, wanted) in rows {
        let got = question(kind, &readings, lang, lang).map(|q| q.text);
        let small = |s: &str| s.to_lowercase();
        assert_eq!(got.as_deref().map(small), Some(small(wanted)), "{kind} in {lang}");
    }
}

#[test]
fn the_meaning_is_in_the_language_of_our_user() {
    let readings = pair((json!(15), "", "15%"), (json!(50), "", "50%"));
    let asked = question("percent", &readings, "ar", "en").unwrap();
    let meaning = asked.meaning.unwrap();
    assert_eq!((asked.lang.as_str(), asked.text.as_str()), ("ar", "خمسة عشر أم خمسون؟"));
    assert_eq!((meaning.lang.as_str(), meaning.text.as_str()), ("en", "One-five or five-zero?"));
    for (lang, mine) in [("en", "en"), ("en-US", "en"), ("ar-SA", "ar")] {
        assert!(question("percent", &readings, lang, mine).unwrap().meaning.is_none(), "{lang} and {mine}");
    }
}

#[test]
fn an_unclear_word_is_never_asked_about() {
    let word = pair((json!("partner"), "", "partner"), (json!("part"), "", "part"));
    assert!(question("word", &word, "en", "en").is_none());
    assert!(question("percent", &[], "en", "ar").is_none());
}

// ---- answers

/// The two versions that left the question open, the language and the words of the next line, and which reading it says.
const NEXT_LINES: &[(&str, &str, &str, &str, Option<usize>)] = &[
    ("en", "We can do 15% today.", "We can do 50% today.", "Fifty.", Some(1)),
    ("en", "We can do 15% today.", "We can do 50% today.", "Fifteen percent.", Some(0)),
    ("en", "We can do 15% today.", "We can do 50% today.", "Five-zero.", Some(1)),
    ("en", "We can do 15% today.", "We can do 50% today.", "One-five.", Some(0)),
    ("en", "We can do 15% today.", "We can do 50% today.", "Fifty is fine.", Some(1)),
    ("en", "We can do 15% today.", "We can do 50% today.", "Yes, fifty.", Some(1)),
    ("en", "We can do 15% today.", "We can do 50% today.", "Not fifteen, fifty.", Some(1)),
    ("en", "We can do 15% today.", "We can do 50% today.", "Fifteen or fifty?", None),
    ("en", "We can do 15% today.", "We can do 50% today.", "Fifty?", None),
    ("en", "We can do 15% today.", "We can do 50% today.", "Not fifty.", None),
    ("en", "We can do 15% today.", "We can do 50% today.", "Fifteen, no, fifty.", None),
    ("en", "We can do 15% today.", "We can do 50% today.", "Yes.", None),
    ("en", "We can do 15% today.", "We can do 50% today.", "I need fifty pages.", None),
    ("en", "We can do 15% today.", "We can do 50% today.", "It takes 50 days.", None),
    ("en", "We can do 15% today.", "We can do 50% today.", "Twenty.", None),
    ("en", "We can do 15% today.", "We can do 50% today.", "Fifty riyals.", None),
    ("en", "We can do 15% today.", "We can do 50% today.", "", None),
    ("en", "We can deliver on Friday.", "We can't deliver on Friday.", "We can't deliver.", Some(1)),
    ("en", "We can deliver on Friday.", "We can't deliver on Friday.", "We can deliver.", None),
    ("en", "We can deliver on Friday.", "We can't deliver on Friday.", "Yes.", None),
    ("en", "Yes, send it.", "No, send it.", "Yes.", Some(0)),
    ("en", "Yes, send it.", "No, send it.", "No.", Some(1)),
    ("en", "Yes, send it.", "No, send it.", "Fifty.", None),
    ("en", "At 3:15 on Friday.", "At 3:50 on Friday.", "3:50.", Some(1)),
    ("en", "At 3:15 on Friday.", "At 3:50 on Friday.", "Fifteen.", Some(0)),
    ("en", "At 3:15 on Friday.", "At 3:50 on Friday.", "Three.", None),
    ("en", "Walid will pay 5,000 riyals.", "Khalid Al Mansoori will pay 5,000 riyals.", "Walid.", Some(0)),
    ("en", "Walid will pay 5,000 riyals.", "Khalid Al Mansoori will pay 5,000 riyals.", "Khalid Al Mansoori.", Some(1)),
    ("en", "We pay 9,000 riyals.", "We pay 9,000 dollars.", "9,000 dollars.", Some(1)),
    ("en", "We pay 9,000 riyals.", "We pay 9,000 dollars.", "9,000.", None),
    ("ar", "السعر تسعة آلاف ريال.", "السعر سبعة آلاف ريال.", "سبعة.", Some(1)),
    ("ar", "السعر تسعة آلاف ريال.", "السعر سبعة آلاف ريال.", "تسعة آلاف ريال.", Some(0)),
    ("ar", "السعر تسعة آلاف ريال.", "السعر سبعة آلاف ريال.", "٩٠٠٠", Some(0)),
    ("ar", "السعر تسعة آلاف ريال.", "السعر سبعة آلاف ريال.", "سبعة أو تسعة؟", None),
    ("ar", "السعر تسعة آلاف ريال.", "السعر سبعة آلاف ريال.", "نعم.", None),
    ("ar", "السعر تسعة آلاف ريال.", "السعر سبعة آلاف ريال.", "سبعة أيام.", None),
    ("ur", "قیمت سات ہزار روپے ہے۔", "قیمت ساٹھ ہزار روپے ہے۔", "ساٹھ۔", Some(1)),
    ("ur", "قیمت سات ہزار روپے ہے۔", "قیمت ساٹھ ہزار روپے ہے۔", "سات ہزار۔", Some(0)),
    ("ur", "قیمت سات ہزار روپے ہے۔", "قیمت ساٹھ ہزار روپے ہے۔", "سات یا ساٹھ؟", None),
    ("ur-Latn", "saat hazar rupay", "saath hazar rupay", "saath hazar", Some(1)),
    // Was there a number at all? The one in the next line does not say that it was in this one too.
    ("en", "Good morning to all of you.", "Good morning to 15% you.", "I can pay fifteen percent first.", None),
    ("en", "Good morning to all of you.", "Good morning to 15% you.", "Fifteen percent.", None),
    ("en", "We can start in June.", "We can start in fifteen June.", "Fifteen.", None),
    ("en", "Will he pay 5,000 riyals?", "Walid pay 5,000 riyals?", "Walid.", None),
    ("ar", "السعر ثابت.", "السعر تسعة آلاف ريال.", "تسعة آلاف ريال.", None),
    ("ur", "قیمت سات ہے۔", "قیمت ساتھ ہے۔", "سات۔", None),
];

/// The next line after both ears heard it the same way.
fn both_heard(line: &str, lang: &str) -> Vec<Fact> {
    let names = names();
    with_ear2(&job(line, lang, words(line, &[]), &names), &ear2(line), &names).facts
}

fn open(lang: &str, one: &str, other: &str) -> Fact {
    let (kind, readings) = doubt(lang, one, other);
    Fact { readings, state: State::Ask, ..fact(&kind, Value::Null, None) }
}

#[test]
fn the_next_line_closes_a_question_or_leaves_it() {
    let mut wrong = Vec::new();
    for (lang, one, other, next, wanted) in NEXT_LINES {
        let got = answers(&open(lang, one, other), next, lang, &both_heard(next, lang), &names());
        if got != *wanted {
            wrong.push(format!("{one} / {other} -> {next}: wanted {wanted:?}, got {got:?}"));
        }
    }
    assert!(wrong.is_empty(), "{} of {}:\n{}", wrong.len(), NEXT_LINES.len(), wrong.join("\n"));
}

#[test]
fn one_ear_alone_never_answers() {
    let open = open("en", "We can do 15% today.", "We can do 50% today.");
    let (_, facts) = finished(&heard("Fifty.", "en"), &names());
    assert_eq!(answers(&open, "Fifty.", "en", &facts, &names()), None);
    assert_eq!(answers(&open, "Fifty.", "en", &[], &names()), None);
    let sure = both_heard("Fifty.", "en");
    assert_eq!(answers(&open, "Fifty.", "xx", &sure, &names()), Some(1), "digits and marks are enough in an unknown language");
}
