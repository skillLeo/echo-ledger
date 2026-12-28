//! How the two people of a call are spoken to: a translation into Arabic or Urdu has to know it ("I will do it" is another word for a
//! man and for a woman). Only our user says it, and it goes along with a line of this call and with nothing else. All words are invented.

mod one_line;

use madad_record::output::Translate;
use one_line::Call;
use serde_json::{Value, json};

const ENGLISH: &str = "I will send you the papers on Monday.";
const ARABIC: &str = "سأرسل لك الأوراق يوم الاثنين.";
const URDU: &str = "میں آپ کو پیر کو کاغذات بھیج دوں گا۔";

/// A call in which our user reads `mine` and the other side speaks `theirs`; every line is translated.
fn call(mine: &str, theirs: &str) -> Call {
    let mut call = Call::new(theirs, mine, &[]);
    call.put(0, "translates", json!({"every_line": true}));
    call
}

fn people(rows: &[(&str, Option<&str>)]) -> Value {
    rows.iter().map(|(name, form)| json!({"name": name, "spoken_to_as": form})).collect()
}

fn said_in(lang: &str) -> &'static str {
    match lang {
        "ar" => ARABIC,
        "ur" => URDU,
        _ => ENGLISH,
    }
}

/// One of the two says a line in their language, and nobody has translated it yet.
fn says(call: &mut Call, side: &str, n: u32, lang: &str) -> Translate {
    let at = u64::from(n) * 10_000;
    call.put(at, "end", json!({"side": side, "ear_line": n, "start_ms": at - 2_000, "end_ms": at - 100, "text": said_in(lang), "lang": lang}));
    call.until(at + 100);
    call.asked.last().cloned().unwrap_or_else(|| panic!("nobody was asked: {side}, {lang}"))
}

/// Who speaks and who is spoken to, as they stand in the job.
fn forms(job: &Translate) -> (Value, Value) {
    let job = serde_json::to_value(job).unwrap();
    (job["said_by"].clone(), job["said_to"].clone())
}

#[test]
fn a_line_goes_with_what_our_user_said_of_the_two_in_all_six_directions() {
    let known = json!({"file_id": "p_1", "me": "her", "people": people(&[("James", Some("him"))])});
    for (mine, theirs) in [("en", "ar"), ("en", "ur"), ("ar", "en"), ("ar", "ur"), ("ur", "en"), ("ur", "ar")] {
        let mut call = call(mine, theirs);
        call.put(0, "spoken_to", known.clone());
        // Into English nothing goes along: it has no such forms.
        let wanted = |by: &str, to: &str, into: &str| if into == "en" { (Value::Null, Value::Null) } else { (json!(by), json!(to)) };
        assert_eq!(forms(&says(&mut call, "them", 1, theirs)), wanted("him", "her", mine), "{theirs} to {mine}");
        assert_eq!(forms(&says(&mut call, "me", 1, mine)), wanted("her", "him", theirs), "{mine} to {theirs}");
    }
}

/// "Not said" is how it begins. The message is then, byte for byte, the one from before.
#[test]
fn not_said_is_the_message_of_yesterday() {
    let nothing: [Option<Value>; 4] = [
        None,
        Some(json!({})),
        Some(json!({"file_id": "p_1", "me": null, "people": people(&[("James", None)])})),
        // A word that a newer server may say, and this app does not know.
        Some(json!({"file_id": "p_1", "me": "both", "people": people(&[("James", Some("both"))])})),
    ];
    for said in nothing {
        let mut call = call("ar", "en");
        if let Some(said) = said {
            call.put(0, "spoken_to", said);
        }
        let job = serde_json::to_string(&says(&mut call, "them", 1, "en")).unwrap();
        assert_eq!(job, format!(r#"{{"line_id":"them-1","text":"{ENGLISH}","from":"en","to":"ar","keep":[],"every_line":true}}"#));
    }
}

/// What is known of one person never goes along in the call of another one, also when it comes late.
#[test]
fn another_person_takes_the_form_of_the_first_one_away_at_once() {
    let mut call = call("ar", "ar");
    let sara = json!({"file_id": "p_1", "me": "him", "people": people(&[("Sara", Some("her"))])});
    let job = |call: &mut Call, n| {
        call.put(u64::from(n) * 10_000 - 3_000, "call", json!({"sides": {"me": {"lang": "ar"}, "them": {"lang": "en"}}}));
        forms(&says(call, "them", n, "en"))
    };
    let pick = |call: &mut Call, at, file: Value| call.put(at, "command", json!({"command": "file.pick", "command_id": format!("k-{at}"), "call": "c_1", "data": {"file_id": file}}));
    call.put(0, "spoken_to", sara.clone());
    assert_eq!(job(&mut call, 1), (json!("her"), json!("him")));
    pick(&mut call, 11_000, json!("p_2"));
    assert_eq!(job(&mut call, 2), (Value::Null, json!("him")), "our user is the same one");
    // The answer for the first one comes only now.
    call.put(21_000, "spoken_to", sara);
    assert_eq!(job(&mut call, 3), (Value::Null, json!("him")));
    call.put(31_000, "spoken_to", json!({"file_id": "p_2", "me": "him", "people": people(&[("Omar", Some("him"))])}));
    assert_eq!(job(&mut call, 4), (json!("him"), json!("him")));
    pick(&mut call, 41_000, Value::Null);
    assert_eq!(job(&mut call, 5), (Value::Null, json!("him")));
}

/// A company has more people: the call says who of them speaks, and nobody is taken for another one.
#[test]
fn of_more_people_the_one_whose_name_the_call_has() {
    let both = people(&[("Sara", Some("her")), ("Omar", Some("him")), ("Noor", None)]);
    for (name, wanted) in [(json!("sara "), json!("her")), (json!("OMAR"), json!("him")), (json!("Noor"), Value::Null), (json!("Zoom meeting"), Value::Null), (Value::Null, Value::Null)] {
        let mut call = call("ar", "en");
        call.put(0, "call", json!({"sides": {"me": {"lang": "ar"}, "them": {"lang": "en", "name": name}}}));
        call.put(0, "spoken_to", json!({"file_id": "p_1", "people": both}));
        assert_eq!(forms(&says(&mut call, "them", 1, "en")), (wanted, Value::Null), "{name}");
    }
}

/// The only person of a file is not everybody who calls. The name that the call has for the other side must be theirs, and a family, a title
/// or a company in common is not that. Without a name it is the one whom our user picked, and the title of a meeting is no name.
#[test]
fn another_caller_does_not_get_the_form_of_the_only_person_of_the_file() {
    let rows = [
        ("WhatsApp", Value::Null, "Sara", true),
        ("WhatsApp", json!("Sara"), "Sara", true),
        ("WhatsApp", json!("sara khan (work)"), "Sara", true),
        ("WhatsApp", json!("Sara"), "Dr. Sara Khan", true),
        ("WhatsApp", json!("Dr. Sara Khan"), "Sara Khan", true),
        ("WhatsApp", json!("Khan, Sara"), "Sara Khan", true),
        ("WhatsApp", json!("James"), "James · Harbor Foods", true),
        ("WhatsApp", json!("سارة"), "سارة خان", true),
        ("WhatsApp", json!("Omar Aziz"), "Sara", false),
        ("WhatsApp", json!("Saranya"), "Sara", false),
        ("WhatsApp", json!("O. S."), "Sara S.", false),
        ("WhatsApp", json!("Omar Khan"), "Sara Khan", false),
        ("WhatsApp", json!("Khan"), "Sara Khan", false),
        ("WhatsApp", json!("Dr. Omar Aziz"), "Dr. Sara Khan", false),
        ("WhatsApp", json!("Dr."), "Dr. Sara", false),
        ("WhatsApp", json!("Omar Al Hassan"), "Sara Al Maktoum", false),
        ("WhatsApp", json!("Muhammad Omar"), "Muhammad Ali", false),
        ("WhatsApp", json!("Omar · Harbor Foods"), "James · Harbor Foods", false),
        ("WhatsApp", json!("Harbor Foods"), "James · Harbor Foods", false),
        ("Microsoft Teams", json!("Weekly sync"), "Sara", false),
        ("Google Meet", json!("Weekly sync"), "Sara", true),
        ("Zoom", json!("Weekly sync"), "Sara", true),
    ];
    for (app, name, person, is_theirs) in rows {
        let mut call = call("ar", "en");
        call.put(0, "call", json!({"app": app, "sides": {"me": {"lang": "ar"}, "them": {"lang": "en", "name": name}}}));
        call.put(0, "spoken_to", json!({"file_id": "p_1", "me": "him", "people": people(&[(person, Some("her"))])}));
        let wanted = if is_theirs { json!("her") } else { Value::Null };
        assert_eq!(forms(&says(&mut call, "them", 1, "en")), (wanted, json!("him")), "{app}: {name}, {person}");
    }
}

/// A line that waits for nobody has the form too, and as soon as it is said.
#[test]
fn a_greeting_has_the_form_as_well() {
    for (theirs, line, me, wanted) in [("en", "How are you?", Some("her"), "آپ کیسی ہیں؟"), ("en", "How are you?", None, "آپ کیسے ہیں؟"), ("en", "How are you?", Some("him"), "آپ کیسے ہیں؟")] {
        let mut call = call("ur", theirs);
        call.put(0, "spoken_to", json!({"file_id": "p_1", "me": me, "people": people(&[("James", Some("him"))])}));
        call.put(10_000, "end", json!({"side": "them", "ear_line": 1, "start_ms": 8_000, "end_ms": 9_900, "text": line, "lang": theirs}));
        call.until(16_000);
        assert_eq!(call.now()["translation"]["text"], wanted, "{me:?}");
        assert!(!one_line::is_marked(call.now()) && call.asked.is_empty(), "{me:?}");
    }
}

/// It is the app's own word. What comes from outside may only bring results.
#[test]
fn nobody_outside_the_app_may_say_it() {
    let mut call = call("ar", "en");
    let text = r#"{"in":"spoken_to","data":{"file_id":"p_1","me":"her"}}"#;
    call.keeper.take_json(madad_record::Now { steady_ms: one_line::START, rec_ms: 0 }, text);
    assert_eq!(forms(&says(&mut call, "them", 1, "en")), (Value::Null, Value::Null));
}
