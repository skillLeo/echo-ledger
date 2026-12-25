//! What becomes of a line whose ears do not agree: played through the keeper, with `facts::with_ear2` as the second ear and with news
//! from somebody who listens again.

mod one_line;

use madad_record::facts::{self, Ear2Words};
use madad_record::{Input, input::HeardWord};
use one_line::Call;
use serde_json::{Value, json};

/// The line ends 2 s after the start. Ear 1 heard `one`, and ear 2 answers after 900 ms with `two`.
fn heard(lang: &str, one: &str, two: &str) -> Call {
    let mut call = Call::new(lang, if lang == "en" { "ar" } else { "en" }, &[]);
    call.end(one, lang);
    call.heard(2_900, two);
    call
}

/// The fact of this kind (the first one) as the readers have it.
fn fact<'a>(call: &'a Call, kind: &str) -> &'a Value {
    let facts = call.now()["facts"].as_array().expect("facts");
    facts.iter().find(|fact| fact["kind"] == kind).unwrap_or_else(|| panic!("no {kind} in {}", call.now()))
}

fn shown(call: &Call) -> &str {
    call.now()["shown"]["text"].as_str().expect("the words")
}

/// The value, the state, and how many ears each reading has.
fn seen(call: &Call, kind: &str) -> (Value, String, Vec<u64>) {
    let fact = fact(call, kind);
    let ears = fact["readings"].as_array().into_iter().flatten().map(|reading| reading["ears"].as_u64().unwrap()).collect();
    (fact["value"].clone(), fact["state"].as_str().unwrap().to_string(), ears)
}

/// Somebody listened again: this reading of the fact is the right one now, two ears heard it. When nobody said it, its words are
/// empty.
fn found(call: &mut Call, at: u64, kind: &str, reading: usize) {
    let mut now = fact(call, kind).clone();
    now["readings"][reading]["ears"] = json!(2);
    let right = now["readings"][reading].clone();
    (now["value"], now["ears"], now["state"]) = (right["value"].clone(), json!(2), json!("clear"));
    let words = if reading == 0 { Value::Null } else if right["value"].is_null() { json!("") } else { right["text"].clone() };
    let data = json!({"line_id": "them-1", "made_from": shown(call), "round": 1, "by": "listen_again", "words": words, "fact": now});
    call.put(at, "fact", data);
}

/// Nobody found out more about it.
fn stays_open(call: &mut Call, at: u64, kind: &str) {
    let mut now = fact(call, kind).clone();
    now["state"] = json!("ask");
    let data = json!({"line_id": "them-1", "made_from": shown(call), "round": 1, "by": "listen_again", "fact": now});
    call.put(at, "fact", data);
}

const A_MONTH: &str = "We can pay 5,000 riyals a month first";

/// The amount is found and waits for its "a month". That one turns out to be "a year", or nobody said it, or it stays.
#[test]
fn an_amount_that_was_found_is_never_lost_with_the_month_it_waited_for() {
    let ends = [
        ("We can pay 9,000 riyals a year first", 1, json!("year"), "We can pay 9,000 riyals a year first"),
        ("We can pay 9,000 riyals first", 1, Value::Null, "We can pay 9,000 riyals first"),
        ("We can pay 9,000 riyals", 1, Value::Null, "We can pay 9,000 riyals first"),
        ("We can pay 9,000 riyals a year first", 0, json!("month"), "We can pay 9,000 riyals a month first"),
    ];
    for (two, reading, per, words) in ends {
        for amount in [1, 0] {
            let mut call = heard("en", A_MONTH, two);
            assert_eq!((seen(&call, "amount").1, seen(&call, "per").1), ("checking".into(), "checking".into()));
            found(&mut call, 3_500, "amount", amount);
            assert_eq!(seen(&call, "amount").1, "checking", "it waits for the other one");
            found(&mut call, 4_500, "per", reading);
            call.until(6_500);
            let right = if amount == 1 { (json!(9_000), vec![1, 2]) } else { (json!(5_000), vec![2, 1]) };
            assert_eq!(seen(&call, "amount"), (right.0, "clear".into(), right.1), "{two}: {per}");
            assert_eq!((fact(&call, "amount")["ears"].as_u64(), &fact(&call, "amount")["per"]), (Some(2), &per), "{two}");
            assert_eq!(shown(&call), if amount == 1 { words.to_string() } else { words.replace("9,000", "5,000") });
        }
    }
}

/// What the readers saw of each fact, message after message: its state, and when.
fn story(call: &Call, id: &str) -> Vec<(String, u64)> {
    let mut story: Vec<(String, u64)> = Vec::new();
    for message in &call.sent {
        let mut facts = message["data"]["line"]["facts"].as_array().into_iter().flatten();
        if let Some(fact) = facts.rfind(|fact| fact["id"] == id) {
            let state = fact["state"].as_str().unwrap().to_string();
            if story.last().is_none_or(|(last, _)| *last != state) {
                story.push((state, message["at_ms"].as_u64().unwrap()));
            }
        }
    }
    story
}

fn id(call: &Call, kind: &str) -> String {
    fact(call, kind)["id"].as_str().unwrap().to_string()
}

/// What stands beside it stays a question. A doubt with two readings is one too then, and never grey as if nobody had listened.
#[test]
fn a_doubt_that_was_found_and_waits_for_a_question_ends_as_a_question() {
    let mut call = heard("en", A_MONTH, "We can pay 9,000 riyals a year first");
    let amount = id(&call, "amount");
    found(&mut call, 3_500, "amount", 1);
    stays_open(&mut call, 4_500, "per");
    assert_eq!((seen(&call, "amount").1, seen(&call, "per").1), ("checking".into(), "ask".into()), "{}", call.now());
    call.until(20_000);
    // 6 s after its red line came, with what was heard so far.
    assert_eq!(story(&call, &amount), [("held".into(), 2_100), ("checking".into(), 2_900), ("ask".into(), 8_850)]);
    assert_eq!(seen(&call, "amount"), (json!(5_000), "ask".into(), vec![1, 2]));
    assert_eq!(shown(&call), "We can pay 5,000 or 9,000 riyals? a month or a year? first");

    // Our user answers the question before that: what was found comes in with it.
    let mut call = heard("en", A_MONTH, "We can pay 9,000 riyals a year first");
    found(&mut call, 3_500, "amount", 1);
    stays_open(&mut call, 4_500, "per");
    let pick = json!({"line_id": "them-1", "fact_id": id(&call, "per"), "reading": 1});
    call.put(5_500, "command", json!({"command": "fact.pick", "command_id": "k-1", "call": "c_1", "data": pick}));
    call.until(20_000);
    assert_eq!(seen(&call, "amount"), (json!(9_000), "clear".into(), vec![1, 2]));
    assert_eq!((shown(&call), &fact(&call, "amount")["per"]), ("We can pay 9,000 riyals a year first", &json!("year")));

    // The same with the two ends of a range, of which one is found.
    let mut call = heard("en", "We can pay 4,000 to 5,000 riyals first", "We can pay 4,000 to 9,000 dollars first");
    let ends: Vec<Value> = call.now()["facts"].as_array().unwrap().clone();
    assert!(ends.len() == 2 && ends.iter().all(|end| end["state"] == "checking" && end["readings"].as_array().unwrap().len() == 2), "{ends:?}");
    found(&mut call, 3_500, "amount", 0);
    let mut other = call.now()["facts"][1].clone();
    other["state"] = json!("ask");
    let data = json!({"line_id": "them-1", "made_from": shown(&call), "round": 1, "by": "listen_again", "fact": other});
    call.put(4_500, "fact", data);
    call.until(20_000);
    let states: Vec<&Value> = call.now()["facts"].as_array().unwrap().iter().map(|fact| &fact["state"]).collect();
    assert_eq!(states, ["ask", "ask"], "{}", call.now());
    for end in &ends {
        assert!(!story(&call, end["id"].as_str().unwrap()).iter().any(|(state, _)| state == "not_checked"));
    }
}

/// Our user wants a fact heard again. Another one that waits for its quiet check does not wait longer because of it.
#[test]
fn a_grey_fact_has_its_own_time() {
    let line = "We can pay 4,000 to 5,000 riyals, or 15% on Friday";
    let mut call = Call::new("en", "ar", &[]);
    call.end(line, "en");
    let mut job = call.ear2.take().expect("a job for ear 2");
    let words = line.split(' ').map(|word| HeardWord { text: word.into(), start_ms: None, end_ms: None, conf: Some(if word == "15%" { 0.5 } else { 0.97 }) });
    job.words = words.collect();
    let same = Ear2Words { text: line.into(), lang: Some("en".into()), words: Vec::new(), ms: 900 };
    call.take(2_900, Input::Settled(facts::with_ear2(&job, &same, &call.names)));
    let (percent, ends) = (id(&call, "percent"), [call.now()["facts"][0]["id"].clone(), call.now()["facts"][1]["id"].clone()]);
    assert_eq!(seen(&call, "percent").1, "held", "ear 1 was not sure of it");
    for (n, at) in [5_000, 7_500].into_iter().enumerate() {
        let data = json!({"line_id": "them-1", "at": [11, 16]});
        call.put(at, "command", json!({"command": "line.listen_again", "command_id": format!("k-{n}"), "call": "c_1", "data": data}));
    }
    call.until(30_000);
    // The line ended at 2,000.
    assert_eq!(story(&call, &percent), [("held".into(), 2_100), ("clear".into(), 7_950)]);
    // The other end of the range is grey as long as the one that is heard again is red.
    assert_eq!(story(&call, ends[0].as_str().unwrap())[2..], [("checking".into(), 5_000), ("clear".into(), 10_950)]);
    assert_eq!(story(&call, ends[1].as_str().unwrap())[2..], [("held".into(), 5_000), ("clear".into(), 10_950)]);
}

fn units(text: &str) -> usize {
    text.encode_utf16().count()
}

/// "15% or 50%?" is longer than "15%", and a line has at most 2,000 units.
#[test]
fn a_question_has_room_in_the_longest_line_and_ends_when_it_has_none() {
    for length in [1_500, 1_590, 1_600, 1_800, 1_992, 1_993, 2_000, 2_400] {
        let line = |value: &str| {
            let mut line = format!("We can pay {value} first");
            while units(&line) + 5 <= length {
                line.push_str(" fine");
            }
            let room = length - units(&line);
            line + &"e".repeat(room)
        };
        let mut call = heard("en", &line("15%"), &line("50%"));
        call.until(20_000);
        assert_eq!(seen(&call, "percent"), (json!(15), "ask".into(), vec![1, 1]), "{length}");
        assert!(shown(&call).starts_with("We can pay 15% or 50%? first fine") && units(shown(&call)) <= 2_000, "{length}");
    }
    // So many questions that not all of them can have it.
    let mut call = heard("en", &"15% okay ".repeat(160), &"50% okay ".repeat(160));
    call.until(20_000);
    let facts = call.now()["facts"].as_array().unwrap();
    assert!(facts.len() >= 100 && facts.iter().all(|fact| fact["state"] != "checking" && fact["state"] != "held" && fact["state"] != "clear"));
    assert!(units(shown(&call)) <= 2_000);
}

/// People who speak Urdu or Arabic say "discount" and "payment", and an ear may write "hmm". What was heard in a line may always stand
/// in its question.
#[test]
fn a_question_holds_both_readings_whatever_letters_they_have() {
    let lines = [
        ("ur", "ہم 15% discount دے سکتے ہیں", "ہم discount دے سکتے ہیں", ["15%", "discount"]),
        ("ur", "ہم 30 دن دے سکتے ہیں", "mm hmm", ["30 دن", "mm hmm"]),
        ("ar", "ندفع 15% الحين", "ندفع discount الحين", ["15%", "discount"]),
        ("ar", "مو discount الحين", "discount الحين", ["مو", "discount"]),
    ];
    for (lang, one, two, both) in lines {
        let mut call = heard(lang, one, two);
        call.until(20_000);
        let facts = call.now()["facts"].as_array().unwrap();
        let question = facts.iter().find(|fact| fact["state"] == "ask").unwrap_or_else(|| panic!("a question in {}", call.now()));
        let place: Vec<usize> = question["in_shown"].as_array().unwrap().iter().map(|at| at.as_u64().unwrap() as usize).collect();
        let shown: Vec<u16> = shown(&call).encode_utf16().collect();
        let words = String::from_utf16(&shown[place[0]..place[1]]).unwrap();
        assert!(both.iter().all(|reading| words.contains(reading)) && words.ends_with(['?', '؟']), "{one} | {two}: {words}");
        // Whatever stands there can be taken back: our user taps the first reading.
        let id = question["id"].clone();
        call.put(21_000, "command", json!({"command": "fact.pick", "command_id": "k-1", "call": "c_1", "data": {"line_id": "them-1", "fact_id": id, "reading": 0}}));
        assert_eq!(self::shown(&call), one);
    }
}

/// Signs that nobody sees turn the direction of a text. Engines write them around numbers in Arabic and Urdu.
#[test]
fn a_value_beside_a_sign_nobody_sees_is_a_fact_like_any_other() {
    let signs = [("", "\u{200f}"), ("", "\u{200e}"), ("\u{200f}", "\u{200f}"), ("\u{2067}", "\u{2069}"), ("\u{202b}", "\u{202c}"), ("", "\u{200b}"), ("\u{61c}", ""), ("\u{feff}", "")];
    let lines = [
        ("ar", "نقدر ندفع {15%} الحين", "نقدر ندفع {50%} الحين"),
        ("ar", "ندفع {7000 ريال} الحين", "ندفع {9000 ريال} الحين"),
        ("ar", "نسلم {يوم الأحد} القادم", "نسلم {يوم الأحد} القادم"),
        ("ur", "ہم {کل} دے سکتے ہیں", "ہم {کل} دے سکتے ہیں"),
        ("ur", "ہم {15%} دے سکتے ہیں", "ہم {50%} دے سکتے ہیں"),
        ("en", "We can pay {15%} first", "We can pay {50%} first"),
    ];
    let seen = |lang: &str, one: &str, two: &str| {
        let mut call = heard(lang, one, two);
        assert_eq!(call.keeper.counts().unreadable, 0, "{}", one.escape_debug());
        call.until(20_000);
        let facts: Vec<Value> = call.now()["facts"].as_array().unwrap().iter().map(|fact| json!([fact["kind"], fact["value"], fact["state"], fact["readings"]])).collect();
        (facts, shown(&call).to_string(), call.sent.iter().map(|message| message["type"].clone()).collect::<Vec<_>>())
    };
    for (lang, one, two) in lines {
        let bare = |text: &str| text.replace(['{', '}'], "");
        let wanted = seen(lang, &bare(one), &bare(two));
        assert!(!wanted.0.is_empty(), "{one}");
        for (before, behind) in signs {
            let with = |text: &str| text.replace('{', before).replace('}', behind);
            let (facts, text, kinds) = seen(lang, &with(one), &with(two));
            assert_eq!((facts, kinds), (wanted.0.clone(), wanted.2.clone()), "{}", with(one).escape_debug());
            assert_eq!(text.replace(|c: char| format!("{before}{behind}").contains(c), ""), wanted.1);
        }
        // Between its parts the letters of a word may be drawn longer.
        if one.contains('%') {
            assert_eq!(seen(lang, &one.replace('{', "").replace('}', "ـ"), &two.replace('{', "").replace('}', "ـ")).0, wanted.0);
        }
    }
}
