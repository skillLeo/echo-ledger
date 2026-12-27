//! The relay has the names of the person whose file is open. They come to the record the way every result comes, and from then on a
//! name that a translation changed has its mark: also when the list comes after the line. The names of one person are never looked for
//! in the call of another one. All names are invented.

mod one_line;

use madad_core::names::{NameIn, NameList};
use madad_record::facts::{Ear2Words, with_ear2};
use madad_record::input::Input;
use madad_record::keeper::Now;
use madad_record::way::{Says, Way};
use one_line::{Call, START, is_marked};
use serde_json::{Value, json};

const LINE: &str = "Ask Rafid about the paper.";
const RIGHT: &str = "اسأل رافد عن الورقة.";
const WRONG: &str = "اسأل سامي عن الورقة.";

fn rafid() -> Value {
    json!([{"id": "n-c1", "kind": "person", "forms": ["Rafid", "رافد"]}])
}

/// What the relay says goes through the rules of its way, as in both apps.
fn relay_says(call: &mut Call, at: u64, file_id: Option<&str>, names: &Value) {
    call.until(at);
    let mut way = Way::new("c_1".into(), START);
    way.ready(START, r#"{"type":"ready","call":"c_1","resumed":false,"rights":["ear2"],"sound":true}"#);
    let mut message = json!({"type": "names", "call": "c_1", "names": names});
    if let Some(file_id) = file_id {
        message["file_id"] = json!(file_id);
    }
    let says = way.heard(&message.to_string());
    assert_eq!(says.len(), 1);
    for says in says {
        let Says::Result(text) = says else { panic!("a result") };
        let out = call.keeper.take_json(Now { steady_ms: START + at, rec_ms: at }, &text);
        call.give(out);
    }
    assert_eq!(call.keeper.counts().unreadable, 0);
}

/// A call with one line, that ends 2 s after the start, and ear 1's own translation of it.
fn line(call: &mut Call, line: &str, from: &str, answer: &str) {
    call.end_with(line, from, Some(answer));
    if call.ear2.is_some() {
        call.heard(2_600, line);
    }
}

fn is_settled(call: &Call) -> bool {
    call.now()["translation"]["state"] == "settled"
}

#[test]
fn a_name_of_the_file_that_a_translation_changed_has_a_mark() {
    let play = |names: Option<Value>, answer: &str| {
        let mut call = Call::new("en", "ar", &[]);
        if let Some(names) = names {
            relay_says(&mut call, 100, Some("p_1"), &names);
        }
        line(&mut call, LINE, "en", answer);
        call.until(20_000);
        assert!(is_settled(&call));
        is_marked(call.now())
    };
    assert!(play(Some(rafid()), WRONG), "another name");
    assert!(play(Some(rafid()), "اسأل عن الورقة."), "no name");
    assert!(!play(Some(rafid()), RIGHT));
    // Without the list nobody knows that it is a name: this is why it has to come. A file without names is as before.
    assert!(!play(None, WRONG) && !play(Some(json!([])), WRONG));
}

/// The lines of a whole hour with the real ear 1 in which a name of the list came out as another word, and nobody was told.
#[test]
fn the_seven_changed_names_of_the_hour_have_a_mark() {
    let names = json!([
        {"id": "amna", "kind": "person", "forms": ["Amna", "آمنة", "آمنہ"]}, {"id": "junaid", "kind": "person", "forms": ["Junaid", "جنيد", "جنید"]},
        {"id": "rashid", "kind": "person", "forms": ["Rashid", "راشد"]}, {"id": "usman", "kind": "person", "forms": ["Usman", "عثمان"]},
        {"id": "yousef", "kind": "person", "forms": ["Yousef", "يوسف", "یوسف"]}]);
    let rows = [
        ("en", "Ask Rashid, not Yousef.", "اسأل رشيد، لا يوسف."),
        ("en", "We agreed on 76,000 riyals with Junaid, so why is the invoice 91,000 riyals?", "اتفقنا مع جنايد على 76,000 ريال، فلماذا تبلغ قيمة الفاتورة 91,000 ريال؟"),
        ("en", "Ask Amna, not Usman.", "اسألوا عمّنا، لا عثمان."),
        ("en", "Amna is free at quarter to 5. Shall I book it for you?", "أمنا متفرغة الساعة 5 إلا ربعًا. هل أحجز لك الموعد؟"),
        ("en", "That is the size of Junaid, not of Sara. Please check the paper.", "هذا حجم جنان، وليس حجم سارة. أرجو أن تتحقق من الورقة."),
        ("en", "The meeting with Junaid is at quarter past 3.", "الاجتماع مع جنان الساعة 3 والربع."),
        ("ar", "So we call مع آمنة محسين.", "So we call Amina Mohsen for it."),
    ];
    for (from, said, answer) in rows {
        // In time, and after the line stood there.
        for at in [100, 9_000] {
            let mut call = Call::new(from, if from == "en" { "ar" } else { "en" }, &[]);
            if at < 2_000 {
                relay_says(&mut call, at, Some("p_1"), &names);
            }
            line(&mut call, said, from, answer);
            if at > 2_000 {
                relay_says(&mut call, at, Some("p_1"), &names);
            }
            call.until(30_000);
            assert!(is_settled(&call) && is_marked(call.now()), "{at} {said}: {}", call.now()["translation"]);
        }
    }
}

#[test]
fn a_list_that_comes_after_the_line_marks_it_and_asks_for_a_better_translation() {
    let mut call = Call::new("en", "ar", &[]);
    line(&mut call, LINE, "en", WRONG);
    call.until(9_000);
    assert!(is_settled(&call) && !is_marked(call.now()) && call.asked.is_empty(), "nobody knows a name yet");
    relay_says(&mut call, 9_000, Some("p_1"), &rafid());
    assert!(is_settled(&call) && is_marked(call.now()), "at once");
    assert_eq!(call.asked.len(), 1);
    // The same list again, as after every break: nobody is told or asked anything.
    let sent = call.sent.len();
    relay_says(&mut call, 9_200, Some("p_1"), &rafid());
    assert_eq!((call.sent.len(), call.asked.len()), (sent, 1));
    call.answer(9_800, LINE, RIGHT);
    assert_eq!(call.now()["translation"], json!({"lang": "ar", "text": RIGHT, "state": "settled"}));
    call.until(60_000);
    assert_eq!(call.now()["translation"]["text"], RIGHT);
}

/// A wrong number has its mark already. That says nothing about the name beside it.
#[test]
fn a_late_list_marks_the_name_also_beside_a_marked_number() {
    let (said, answer) = ("Rafid pays 500 riyals on Monday.", "سامي يدفع 300 ريال يوم الاثنين.");
    let marks = |names_at: u64, names: &Value, answer: &str| {
        let mut call = Call::new("en", "ar", &[]);
        if names_at < 2_000 {
            relay_says(&mut call, names_at, Some("p_1"), names);
        }
        line(&mut call, said, "en", answer);
        if names_at > 2_000 {
            call.until(names_at);
            assert!(is_settled(&call) && is_marked(call.now()), "the number");
            relay_says(&mut call, names_at, Some("p_1"), names);
        }
        call.until(30_000);
        assert!(is_settled(&call));
        call.now()["translation"]["doubt"].as_array().cloned().unwrap_or_default()
    };
    let is_whole = |doubts: &[Value], text: &str| doubts.iter().any(|doubt| doubt["at"] == json!([0, text.encode_utf16().count()]));
    let is_number = |doubts: &[Value]| doubts.iter().any(|doubt| doubt["fact_id"] == "me-1/f1" || doubt["fact_id"] == "them-1/f1");
    for at in [100, 9_000] {
        let doubts = marks(at, &rafid(), answer);
        assert!(is_whole(&doubts, answer) && is_number(&doubts), "{at}: {doubts:?}");
    }
    // The name is right: the late list adds nothing to the mark of the number.
    let right = answer.replace("سامي", "رافد");
    let doubts = marks(9_000, &rafid(), &right);
    assert!(!is_whole(&doubts, &right) && is_number(&doubts), "{doubts:?}");
}

#[test]
fn the_mark_of_a_late_list_stays_when_nobody_translates_it_better() {
    for (is_there, answers) in [(false, 0), (true, 0), (true, 2)] {
        let mut call = Call::new("en", "ar", &[]);
        line(&mut call, LINE, "en", WRONG);
        call.until(9_000);
        if !is_there {
            call.put(9_000, "relay", json!("away"));
        }
        relay_says(&mut call, 9_100, Some("p_1"), &rafid());
        for n in 0..answers {
            call.answer(9_500 + 500 * n, LINE, WRONG);
        }
        call.until(60_000);
        assert!(is_settled(&call) && is_marked(call.now()), "{is_there} {answers}: {}", call.now()["translation"]);
    }
    // A list that finds nothing wrong changes nothing.
    let mut call = Call::new("en", "ar", &[]);
    line(&mut call, LINE, "en", RIGHT);
    call.until(9_000);
    let sent = call.sent.len();
    relay_says(&mut call, 9_000, Some("p_1"), &rafid());
    assert_eq!((call.sent.len(), call.asked.len()), (sent, 0));
}

#[test]
fn the_names_of_another_person_are_never_looked_for() {
    let pick = |call: &mut Call, at: u64, file_id: Value| call.put(at, "call", json!({"file_id": file_id}));
    let play = |steps: &dyn Fn(&mut Call)| {
        let mut call = Call::new("en", "ar", &[]);
        relay_says(&mut call, 100, Some("p_1"), &rafid());
        steps(&mut call);
        line(&mut call, LINE, "en", WRONG);
        call.until(20_000);
        is_marked(call.now())
    };
    assert!(play(&|_| {}));
    assert!(!play(&|call| pick(call, 200, json!("p_2"))), "at once, before the relay says anything");
    assert!(!play(&|call| pick(call, 200, Value::Null)), "nobody's file");
    assert!(!play(&|call| relay_says(call, 200, None, &json!([]))), "the relay has none any more");
    let late = |call: &mut Call| {
        pick(call, 200, json!("p_2"));
        relay_says(call, 300, Some("p_1"), &rafid());
    };
    assert!(!play(&late), "a list of the old file that was on its way");
    let new = |call: &mut Call| {
        pick(call, 200, json!("p_2"));
        relay_says(call, 300, Some("p_2"), &rafid());
    };
    assert!(play(&new), "the new person has this name too");
}

/// What the app knows by itself stays when the file goes, and a name that both know counts once.
#[test]
fn the_apps_own_names_stay_when_the_file_goes() {
    let mut call = Call::new("en", "ar", &[vec!["Rafid", "رافد"]]);
    relay_says(&mut call, 100, Some("p_1"), &rafid());
    call.put(200, "call", json!({"file_id": "p_2"}));
    line(&mut call, LINE, "en", WRONG);
    call.until(20_000);
    assert!(is_marked(call.now()));

    let mut call = Call::new("en", "ar", &[vec!["Rafid", "رافد"]]);
    relay_says(&mut call, 100, Some("p_1"), &rafid());
    line(&mut call, LINE, "en", RIGHT);
    call.until(20_000);
    assert!(is_settled(&call) && !is_marked(call.now()), "{}", call.now());
}

/// The app does not know the names yet, the relay does. Ear 2 heard another name of the list: both stand there with a mark, whether its
/// answer comes in time or behind the settled line. The same name, also in the letters of the other language, needs none.
#[test]
fn another_name_of_the_list_is_a_second_reading() {
    let name = |id: &str, forms: [&str; 2]| NameIn { id: id.into(), kind: Some("person".into()), forms: forms.map(String::from).to_vec() };
    let list = NameList::new(&[name("n-1", ["Rafid", "رافد"]), name("n-2", ["Sami", "سامي"]), name("n-3", ["David", "ديفيد"])]);
    let play = |lang: &str, first: &str, second: &str, at: u64| {
        let mut call = Call::new(lang, if lang == "en" { "ar" } else { "en" }, &[]);
        call.end(first, lang);
        call.until(at);
        let job = call.ear2.take().expect("the other side's lines go to ear 2");
        let heard = Ear2Words { text: second.into(), lang: job.lang.clone(), words: Vec::new(), ms: at - 2_000 };
        call.take(at, Input::Settled(with_ear2(&job, &heard, &list)));
        call.until(20_000);
        let is_name = |fact: &&Value| fact["kind"] == "name";
        let fact = call.now()["facts"].as_array().unwrap().iter().find(is_name).cloned();
        let was_red = call.lines("fact.checking").flat_map(|line| line["facts"].as_array().unwrap()).any(|fact| fact["kind"] == "name" && fact["state"] == "checking");
        (fact, was_red)
    };
    for at in [2_600, 3_600, 5_100, 7_000] {
        for (lang, first, second) in [
            ("en", "Ask Rafid about the paper.", "Ask Sami about the paper."),
            ("ar", "اسأل رافد عن الورقة.", "اسأل سامي عن الورقة."),
            ("ar", "سوي كول مع موديفيد.", "سوي كول مع مو سامي."),
        ] {
            // In one word with its "not", and late: the answer does not say where the name stands now. That one is still missed.
            if first.contains("مودي") && at > 3_000 {
                continue;
            }
            let (fact, was_red) = play(lang, first, second, at);
            let fact = fact.unwrap_or_else(|| panic!("{first} / {second} at {at}: no fact, so no mark"));
            assert!(was_red && fact["state"] != "clear", "{first} / {second} at {at}: {fact}");
            assert_eq!(fact["readings"].as_array().unwrap().iter().filter(|one| one["kind"].is_null()).count(), 2, "{first} / {second} at {at}: {fact}");
        }
        for (lang, first, second) in [("en", "Ask Rafid about the paper.", "Ask Rafid about the paper."), ("ar", "اسأل رافد عن الورقة.", "اسأل Rafid عن الورقة.")] {
            let (fact, was_red) = play(lang, first, second, at);
            assert!(!was_red && fact.as_ref().is_none_or(|fact| fact["state"] == "clear"), "{first} / {second} at {at}: {fact:?}");
        }
    }
}
