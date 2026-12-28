//! A second engine hears a finished line again: the whole way from the app's keeper to the relay, through a row of engines
//! and back. The engines only pretend, all words and names are invented, and the clock is the test's own.

mod stage;

use std::sync::OnceLock;
use std::time::Duration;

use assist_relay::config::RelayConfig;
use madad_engines::EngineError;
use madad_sound::{Encoder, Format, Side};
use serde_json::{Value, json};
use tokio::time::sleep;

use stage::{
    AGAIN, App, CALL, EAR2, RECORD, Relay, claims, fails, relay, relay_of, relay_with, relay_without_keys,
    says, voice,
};

const FIFTEEN: &str = "I can pay fifteen percent first.";
const FIFTY: &str = "I can pay fifty percent first.";
/// A line for each row of relay.toml that has a language of its own, Urdu with English words beside them.
const OF_EACH_ROW: [(&str, &str); 5] = [
    ("أقدر أدفع سبعة آلاف ريال", "ar"),
    ("أقدر أدفع سبعة آلاف ريال بعد launch", "ar"),
    ("میں سات ہزار ریال دے سکتا ہوں", "ur"),
    ("میں launch کے بعد سات ہزار ریال دے سکتا ہوں", "ur"),
    ("I can pay seven thousand riyals", "en"),
];

// ---- One line ----

#[tokio::test(start_paused = true)]
async fn two_ears_that_heard_the_same_make_the_price_clear() {
    let relay = relay();
    relay.stage.does("mai-2.5", says(600, FIFTEEN));
    let mut app = App::new(&relay, EAR2).await;
    app.line(FIFTEEN, "en", "").await;
    app.pass(8_000).await;
    let states = app.states();
    assert_eq!(states.len(), 2, "{states:?}");
    assert_eq!(
        (states[0].1.as_str(), states[1].1.as_str()),
        ("held", "clear")
    );
    assert!(states[1].0 <= 700, "{states:?}");
    let line = app.now_shown();
    assert_eq!(
        (&line["ears"], &line["ear2"]["agrees"]),
        (&json!(2), &json!(true))
    );
    let asked = relay.stage.asked();
    assert_eq!((asked.len(), asked[0].engine), (1, "mai-2.5"));
    assert_eq!(asked[0].clip_ms, 2_600, "the line with 0.3 s on both sides");
}

#[tokio::test(start_paused = true)]
async fn a_price_that_two_ears_heard_differently_is_a_question_at_once_and_never_clear() {
    let relay = relay();
    relay.stage.does("mai-2.5", says(600, FIFTY));
    let mut app = App::new(&relay, EAR2).await;
    app.line(FIFTEEN, "en", "").await;
    app.pass(10_000).await;
    let states = app.states();
    let names: Vec<&str> = states.iter().map(|(_, state)| state.as_str()).collect();
    assert_eq!(names, ["held", "checking", "ask"]);
    assert!(
        states[2].0 <= 750,
        "nobody waits for a third ear that is not there: {states:?}"
    );
    let fact = &app.now_shown()["facts"][0];
    let readings: Vec<&Value> = fact["readings"]
        .as_array()
        .unwrap()
        .iter()
        .map(|reading| &reading["value"])
        .collect();
    assert_eq!(readings, [&json!(15), &json!(50)]);
}

#[tokio::test(start_paused = true)]
async fn an_ordinary_word_that_stays_open_is_unsure_and_no_question() {
    let relay = relay();
    relay.stage.does(
        "mai-2.5",
        says(600, "We need the payment before the opening."),
    );
    let mut app = App::new(&relay, EAR2).await;
    app.line("We need the permit before the opening.", "en", "permit")
        .await;
    app.pass(10_000).await;
    let states = app.states();
    let last = states.last().map(|(_, state)| state.as_str());
    assert_eq!(last, Some("unsure"), "{states:?}");
    assert!(
        states
            .iter()
            .all(|(_, state)| state != "ask" && state != "clear")
    );
}

#[tokio::test(start_paused = true)]
async fn a_not_that_only_the_second_ear_heard_is_a_question() {
    let relay = relay();
    relay
        .stage
        .does("mai-2.5", says(600, "We will not deliver on Friday."));
    let mut app = App::new(&relay, EAR2).await;
    app.line("We will deliver on Friday.", "en", "").await;
    app.pass(10_000).await;
    let facts = app.now_shown()["facts"].as_array().unwrap().clone();
    let not = facts
        .iter()
        .find(|fact| fact["kind"] == "not")
        .expect("the lost not");
    assert_eq!(not["state"], "ask", "{facts:?}");
    let asked_at = app
        .seen
        .iter()
        .find(|(_, message)| message["type"] == "fact.ask")
        .map(|(after, _)| *after);
    assert!(asked_at.is_some_and(|after| after <= 750), "{asked_at:?}");
}

// ---- The first word of a line ----

/// Ear 1 lost the first word and timed the next one rightly, so for the second ear that word is over before the line begins. The language, what
/// ear 1 wrote, and what the second ear heard: the line begins 300 ms after its clip.
const LOST: [(&str, &str, &str); 12] = [
    ("en", "Boxes are in the store.", "|60 Fifteen |300 boxes are in the store."),
    ("en", "Hundred riyals for the driver.", "|60 Six |300 hundred riyals for the driver."),
    ("en", "Before Friday, please.", "|60 Not |300 before Friday, please."),
    ("en", "We meet at the office.", "|60 Monday |300 we meet at the office."),
    ("en", "First of June we open.", "|60 Twenty |300 first of June we open."),
    ("ar", "آلاف ريال للسائق.", "|60 ثلاثة |300 آلاف ريال للسائق."),
    ("ar", "ترسل البضاعة يوم الجمعة.", "|60 لا |300 ترسل البضاعة يوم الجمعة."),
    ("ar", "نلتقي في المكتب.", "|60 الاثنين |300 نلتقي في المكتب."),
    ("ur", "ہزار روپے ڈرائیور کے۔", "|60 تین |300 ہزار روپے ڈرائیور کے۔"),
    ("ur", "قیمت میں ڈیلیوری شامل ہے۔", "|60 نہیں |300 قیمت میں ڈیلیوری شامل ہے۔"),
    ("ar", "نرسل الـ order.", "|60 الأحد |300 نرسل الـ order."),
    ("ur", "percent پہلے مہینے میں۔", "|60 پندرہ |300 percent پہلے مہینے میں۔"),
];

#[tokio::test(start_paused = true)]
async fn a_first_word_that_only_the_second_ear_has_is_a_question() {
    for (lang, one, two) in LOST {
        // Their first line, and one a while after another one.
        for spoke_before in [false, true] {
            let relay = relay();
            let mut app = App::new(&relay, EAR2).await;
            if spoke_before {
                relay.stage.does("mai-2.5", says(600, "Good morning."));
                app.line("Good morning.", "en", "").await;
                app.pass(3_000).await;
            }
            relay.stage.does("mai-2.5", says(600, two));
            app.line(one, lang, "").await;
            app.pass(10_000).await;
            let line = app.now_shown();
            let facts = line["facts"].as_array().unwrap();
            let asked: Vec<&Value> = facts.iter().filter(|fact| fact["state"] == "ask").collect();
            assert_eq!(asked.len(), 1, "one question: {one} / {two}: {line}");
            let readings = asked[0]["readings"].as_array().unwrap();
            assert_eq!(readings.len(), 2, "both readings, and nobody chose one: {line}");
            assert_eq!(line["shown"]["corrected"], json!(null), "{line}");
        }
    }
}

/// An engine starts at the pause, with a clip from 0.3 s before their voice. Ear 1 begins the line 0.3 s behind that voice, where its first
/// word is: the same clip is good for it, and the word before it is a question.
#[tokio::test(start_paused = true)]
async fn a_lost_first_word_is_a_question_in_a_clip_that_began_earlier_too() {
    for (lang, one, two) in [
        ("en", "Boxes are in the store.", "|350 Fifteen |650 boxes are in the store."),
        ("en", "Before Friday, please.", "|350 Not |650 before Friday, please."),
    ] {
        let relay = relay();
        let mut app = after_a_line(&relay).await;
        relay.stage.does("mai-2.5", says(600, two));
        let start_ms = app.speaks(2_000).await;
        app.is_quiet(700).await;
        app.ends(start_ms + 300, start_ms + 2_000, one, lang).await;
        app.is_quiet(3_000).await;
        let asked = relay.stage.asked();
        assert_eq!((asked.len(), asked[0].clip_ms > 2_500), (1, true), "the early clip: {asked:?}");
        let line = app.now_shown();
        let facts = line["facts"].as_array().unwrap();
        assert_eq!(facts.iter().filter(|fact| fact["state"] == "ask").count(), 1, "{line}");
    }
}

#[tokio::test(start_paused = true)]
async fn the_last_price_of_the_line_before_is_no_question_in_this_one() {
    for (lang, before, one, two) in [
        ("en", "We can pay nine.", "I agree with you.", "|60 nine. |300 I agree with you."),
        ("ar", "نقدر ندفع تسعة.", "أنا موافق معك.", "|60 تسعة. |300 أنا موافق معك."),
        ("ur", "ہم دیں گے نو۔", "میں راضی ہوں۔", "|60 نو۔ |300 میں راضی ہوں۔"),
        ("ar", "نرسل الـ order الأحد.", "أنا موافق معك.", "|60 الأحد. |300 أنا موافق معك."),
    ] {
        // They speak on without a pause, and ear 1 makes two lines of it.
        let relay = relay();
        relay.stage.does("mai-2.5", says(600, before));
        let mut app = App::new(&relay, EAR2).await;
        app.is_quiet(500).await;
        let start_ms = app.speaks(3_000).await;
        app.ends(start_ms, start_ms + 1_500, before, lang).await;
        app.is_quiet(400).await;
        relay.stage.does("mai-2.5", says(600, two));
        app.ends(start_ms + 1_600, start_ms + 3_000, one, lang).await;
        app.is_quiet(3_000).await;
        let line = app.now_shown();
        assert_eq!(line["heard"]["text"], one);
        assert_eq!((&line["ears"], &line["facts"]), (&json!(2), &json!([])), "{line}");
    }
}

// ---- The row ----

#[tokio::test(start_paused = true)]
async fn a_late_engine_gets_help_after_900_ms_and_its_own_answer_can_still_open_a_doubt() {
    let relay = relay();
    relay.stage.does("mai-2.5", says(2_500, FIFTY));
    relay.stage.does("gpt-transcribe", says(250, FIFTEEN));
    let mut app = App::new(&relay, EAR2).await;
    app.line(FIFTEEN, "en", "").await;
    app.pass(2_000).await;
    let states = app.states();
    assert_eq!(states.last().unwrap().1, "clear");
    assert!(
        (1_150..=1_250).contains(&states.last().unwrap().0),
        "{states:?}"
    );
    let words = app.now_shown()["shown"]["text"].clone();
    app.pass(6_000).await;
    assert_eq!(
        app.states().last().unwrap().1,
        "ask",
        "the first engine heard fifty"
    );
    assert!(
        app.now_shown()["shown"]["text"]
            .as_str()
            .unwrap()
            .contains("fifteen")
            || words != app.now_shown()["shown"]["text"]
    );
    assert_eq!(relay.stage.who(), ["mai-2.5", "gpt-transcribe"]);
}

#[tokio::test(start_paused = true)]
async fn an_engine_that_is_down_busy_or_has_a_refused_key_is_passed_over() {
    for error in [
        EngineError::Network,
        EngineError::RateLimited { retry_after: None },
        EngineError::Auth,
    ] {
        let relay = relay();
        relay.stage.does("mai-2.5", fails(50, error));
        relay.stage.does("gpt-transcribe", says(500, FIFTEEN));
        let mut app = App::new(&relay, EAR2).await;
        app.line(FIFTEEN, "en", "").await;
        app.pass(7_000).await;
        let states = app.states();
        assert_eq!(states.last().unwrap().1, "clear", "{error:?}");
        assert!(states.last().unwrap().0 <= 700, "{error:?}: {states:?}");
    }
}

#[tokio::test(start_paused = true)]
async fn a_refused_key_is_not_tried_again_until_the_server_gives_another() {
    let relay = relay();
    relay.stage.does("mai-2.5", fails(50, EngineError::Auth));
    relay.stage.does("gpt-transcribe", says(300, FIFTEEN));
    let mut app = App::new(&relay, EAR2).await;
    app.line(FIFTEEN, "en", "").await;
    app.pass(2_000).await;
    assert_eq!(relay.stage.who(), ["mai-2.5", "gpt-transcribe"]);
    app.line(FIFTEEN, "en", "").await;
    app.pass(2_000).await;
    assert_eq!(relay.stage.who(), ["gpt-transcribe"]);
    relay.stage.does("mai-2.5", says(300, FIFTEEN));
    relay.new_keys(&["azure_mai", "openai"], "b");
    app.line(FIFTEEN, "en", "").await;
    app.pass(2_000).await;
    assert_eq!(relay.stage.who(), ["mai-2.5"]);
}

#[tokio::test(start_paused = true)]
async fn when_nobody_can_hear_a_line_the_app_is_told_at_once() {
    let relay = relay_without_keys();
    let mut app = App::new(&relay, EAR2).await;
    app.line(FIFTEEN, "en", "").await;
    app.pass(100).await;
    assert_eq!(app.no_clip, ["no_ear"], "no company has a key");

    relay.keys(&["azure_mai", "openai"]);
    app.line(FIFTEEN, "en", "").await;
    app.pass(300).await;
    assert_eq!(app.no_clip, ["no_ear", "no_ear"], "both are down");
    assert_eq!(relay.stage.who(), ["mai-2.5", "gpt-transcribe"]);
    app.pass(8_000).await;
    assert_eq!(
        app.states().last().unwrap().1,
        "not_checked",
        "one ear is not enough for a price"
    );
}

#[tokio::test(start_paused = true)]
async fn words_in_the_wrong_letters_are_no_answer() {
    let relay = relay();
    relay
        .stage
        .does("mai-2.5", says(300, "मैं पहले पंद्रह फीसद दे सकता हूँ"));
    relay
        .stage
        .does("gpt-transcribe", says(300, "میں پہلے پندرہ فیصد دے سکتا ہوں"));
    let mut app = App::new(&relay, EAR2).await;
    app.line("میں پہلے پندرہ فیصد دے سکتا ہوں", "ur", "").await;
    app.pass(7_000).await;
    assert_eq!(relay.stage.who(), ["mai-2.5", "gpt-transcribe"]);
    assert_eq!(app.states().last().unwrap().1, "clear");
    assert_eq!(app.now_shown()["ear2"]["agrees"], true);
}

#[tokio::test(start_paused = true)]
async fn each_language_has_its_own_row() {
    for (text, lang, row) in [
        ("أقدر أدفع سبعة آلاف ريال", "ar", ["mai-2.5", "gpt-transcribe"]),
        (
            "أقدر أدفع سبعة آلاف ريال بعد launch",
            "ar",
            ["mai-2.5", "gpt-transcribe"],
        ),
        (
            "میں سات ہزار ریال دے سکتا ہوں",
            "ur",
            ["mai-2.5", "gpt-transcribe"],
        ),
    ] {
        let relay = relay();
        let mut app = App::new(&relay, EAR2).await;
        app.line(text, lang, "").await;
        app.pass(1_000).await;
        let asked = relay.stage.asked();
        let who: Vec<&str> = asked.iter().take(2).map(|asked| asked.engine).collect();
        assert_eq!(who, row, "{text}");
        assert!(
            asked.iter().all(|asked| asked.language == lang),
            "{asked:?}"
        );
    }
}

/// The third place is OpenAI's in every language, and Groq is in no row: its account hears 100 clips a day for all customers together, on the
/// paid plan too.
#[test]
fn every_row_has_openai_third_and_groq_nowhere() {
    let row = RelayConfig::built_in().ears.row;
    let mut languages: Vec<&str> = row.keys().map(String::as_str).collect();
    languages.sort_unstable();
    assert_eq!(languages, ["ar", "ar+en", "en", "other", "ur"]);
    for (language, engines) in &row {
        let hears_auto = language == "other";
        let wanted: &[&str] = if hears_auto { &["mai-2.5", "gpt-transcribe"] } else { &["mai-2.5", "assemblyai-sync", "gpt-transcribe"] };
        assert_eq!(engines[..wanted.len()], *wanted, "{language}");
        assert!(!engines.iter().any(|id| id.contains("groq")), "{language}: {engines:?}");
    }
}

/// A server whose only key for calls is Groq's: nobody gets the sound, and the app hears at once that there is no second ear.
#[tokio::test(start_paused = true)]
async fn groq_hears_no_line_even_when_it_is_the_only_company_with_a_key() {
    for (text, lang) in OF_EACH_ROW {
        let relay = relay_without_keys();
        relay.keys(&["groq"]);
        relay.stage.does("groq-whisper", says(100, text));
        let mut app = App::new(&relay, AGAIN).await;
        app.line(text, lang, "").await;
        app.pass(9_000).await;
        assert_eq!(relay.stage.who(), [] as [&str; 0], "{text}");
        assert_eq!(app.no_clip, ["no_ear"], "{text}");
    }
}

/// While neither Microsoft nor AssemblyAI has a key: OpenAI hears every line of Arabic, Urdu and English, also with English words in it.
#[tokio::test(start_paused = true)]
async fn openai_is_the_second_ear_of_all_three_languages_while_the_first_two_have_no_key() {
    for (text, lang) in OF_EACH_ROW {
        let relay = relay_without_keys();
        relay.keys(&["openai", "groq", "elevenlabs", "echonova", "munsit"]);
        relay.stage.does("gpt-transcribe", says(400, text));
        let mut app = App::new(&relay, EAR2).await;
        app.line(text, lang, "").await;
        app.pass(5_000).await;
        assert_eq!(relay.stage.who(), ["gpt-transcribe"], "{text}");
        let shown = app.now_shown();
        assert_eq!(shown["ears"], 2, "{text}");
        assert_eq!(shown["ear2"]["agrees"], true, "{text}");
    }
}

/// No strong ear, no red line: what one engine heard alone is "not checked".
#[tokio::test(start_paused = true)]
async fn without_a_second_ear_no_line_is_ever_red() {
    for (text, lang) in [
        ("أقدر أدفع سبعة آلاف ريال", "ar"),
        ("میں سات ہزار ریال دے سکتا ہوں", "ur"),
        ("I can pay fifteen percent first.", "en"),
    ] {
        let relay = relay_without_keys();
        let mut app = App::new(&relay, AGAIN).await;
        app.line(text, lang, "").await;
        app.pass(10_000).await;
        assert_eq!(relay.stage.who(), Vec::<&str>::new(), "{text}");
        let states: Vec<String> = app.states().into_iter().map(|(_, state)| state).collect();
        let is_red = |state: &String| matches!(state.as_str(), "checking" | "ask");
        assert!(!states.iter().any(is_red), "{text}: {states:?}");
    }
}

/// Whisper is the only one with a key, and Groq is full or slow. Nothing waits for it: the line stands at its usual time, no
/// price turns red, and what nobody else heard is "not checked". An answer that comes after all still counts.
#[tokio::test(start_paused = true)]
async fn a_call_waits_for_no_whisper_that_is_full_or_slow() {
    let full = |retry_after| fails(50, EngineError::RateLimited { retry_after });
    let (seven, late) = ("I can pay seven thousand riyals.", 5_000);
    for (does, ends_as) in [
        (full(None), "not_checked"),
        (full(Some(Duration::from_secs(20))), "not_checked"),
        (says(late, seven), "clear"),
        (says(late, "I can pay eleven thousand riyals."), "ask"),
    ] {
        let relay = relay_without_keys();
        relay.keys(&["openai"]);
        relay.stage.does("gpt-transcribe", does);
        let mut app = App::new(&relay, AGAIN).await;
        for n in 1..=3 {
            app.line(seven, "en", "").await;
            let id = app.now_shown()["id"].clone();
            app.pass(late - 500).await;
            // What an earlier line still gets is not about this one.
            let news = app
                .seen
                .iter()
                .filter(|(_, message)| message.pointer("/data/line/id") == Some(&id));
            let settled = news
                .clone()
                .find(|(_, message)| message["type"] == "line.settled");
            let (after, _) = settled.unwrap_or_else(|| panic!("line {n} never stood, {does:?}"));
            assert!(*after <= 1_500, "line {n} stood after {after} ms, {does:?}");
            let states: Vec<&str> = news
                .filter_map(|(_, message)| message.pointer("/data/line/facts/0/state")?.as_str())
                .collect();
            let is_red = |state: &&str| matches!(*state, "checking" | "ask" | "clear");
            assert!(!states.iter().any(is_red), "line {n}, {does:?}: {states:?}");
        }
        app.pass(20_000).await;
        assert_eq!(app.now_shown()["facts"][0]["state"], ends_as, "{does:?}");
    }
}

// ---- The call ----

/// Whisper takes 20 names. With every spelling of each of them it knew 13 people of 29.
#[tokio::test(start_paused = true)]
async fn an_engine_is_told_every_name_once_as_the_language_of_the_line_writes_it() {
    let relay = relay();
    let mut app = App::new(&relay, EAR2).await;
    let names = json!({"names": [
        {"id": "p1", "kind": "person", "forms": ["Yusuf", "یوسف", "يوسف"]},
        {"id": "c1", "kind": "company", "forms": ["Noor Trading"]},
        {"id": "p2", "kind": "person", "forms": ["Robert Miller", "Bob", "بوب"]},
        {"id": "p3", "kind": "person", "forms": ["فاطمة", "Fatima", "Fatma", "فاطمہ"]},
    ]});
    app.send(&json!({"type": "names", "call": RECORD, "at_ms": 1, "data": names})).await;
    let rows: [(&str, &str, &[&str]); 6] = [
        ("وين كانوا أمس", "ar", &["يوسف", "بوب", "فاطمة", "Noor Trading", "Robert Miller"]),
        ("وہ کل کہاں تھے", "ur", &["یوسف", "بوب", "فاطمہ", "Noor Trading", "Robert Miller"]),
        // English words inside: Whisper may write a name in English letters too.
        ("وہ meeting میں تھے", "ur", &["یوسف", "بوب", "فاطمہ", "Noor Trading", "Robert Miller", "Yusuf", "Bob", "Fatima"]),
        ("Where were they yesterday", "en", &["Yusuf", "Noor Trading", "Robert Miller", "Fatima", "Bob"]),
        ("woh kal kahan thay", "ur-Latn", &["Yusuf", "Noor Trading", "Robert Miller", "Fatima", "Bob"]),
        // A line without a letter says nothing about the letters.
        ("5000", "ar", &["يوسف", "بوب", "فاطمة", "Noor Trading", "Robert Miller"]),
    ];
    for (text, lang, told) in rows {
        relay.stage.does("mai-2.5", says(300, "5000"));
        app.line(text, lang, "").await;
        app.pass(2_000).await;
        assert_eq!(relay.stage.asked().last().expect("an engine").names, told, "{lang}: {text}");
    }
}

#[tokio::test(start_paused = true)]
async fn the_names_of_the_call_reach_the_engine() {
    let relay = relay();
    relay
        .stage
        .does("mai-2.5", says(300, "Has Faisal seen it?"));
    let mut app = App::new(&relay, EAR2).await;
    app.line("Has Faisal seen it?", "en", "").await;
    app.pass(2_000).await;
    assert_eq!(
        relay.stage.asked()[0].names,
        Vec::<String>::new(),
        "most calls have none"
    );
    let names = json!({"names": [
        {"id": "p1", "kind": "person", "forms": ["فيصل", "Faisal"]},
        {"id": "c1", "kind": "company", "forms": ["Noor Trading"]},
    ]});
    let message = json!({"type": "names", "call": RECORD, "at_ms": 1, "data": names});
    app.send(&message).await;
    app.line("Has Faisal seen it?", "en", "").await;
    app.pass(2_000).await;
    assert_eq!(relay.stage.asked()[1].names, ["Faisal", "Noor Trading"]);

    // The person's file is taken away, and the names may be from it: what an engine makes with them now is not wanted any
    // more, and the next line is heard without them.
    relay
        .stage
        .does("mai-2.5", says(3_000, "Has Faisal seen it?"));
    app.line("Has Faisal seen it?", "en", "").await;
    // The next engine is asked after 900 ms.
    app.pass(800).await;
    assert_eq!(relay.stage.asked().len(), 3);
    relay.calls.take_file(CALL, 1);
    app.pass(8_000).await;
    assert_eq!(app.now_shown()["ears"], 1, "one ear, and no answer");
    relay
        .stage
        .does("mai-2.5", says(300, "Has Faisal seen it?"));
    app.line("Has Faisal seen it?", "en", "").await;
    app.pass(2_000).await;
    assert_eq!(relay.stage.asked()[3].names, Vec::<String>::new());
    assert_eq!(app.now_shown()["ears"], 2);

    // The app sends them again and then begins a new record: they were for the one before.
    app.send(&message).await;
    let say = |kind: &str, data: Value| json!({"type": kind, "call": "c_2", "at_ms": 0, "do": "second_ear", "data": data});
    app.send(&say("call.state", json!({"state": "live", "checks": "on"})))
        .await;
    for n in 0..30 {
        app.piece(Side::Them, n * 100, voice()).await;
        sleep(Duration::from_millis(100)).await;
    }
    let line = json!({"line_id": "them-1", "side": "them", "start_ms": 500, "end_ms": 2_500, "lang": "en", "heard": "Has Faisal seen it?"});
    app.send(&say("job", line)).await;
    sleep(Duration::from_secs(1)).await;
    assert_eq!(relay.stage.asked()[4].names, Vec::<String>::new());
}

#[tokio::test(start_paused = true)]
async fn without_the_right_no_engine_hears_anything_and_the_captions_are_the_same() {
    let relay = relay();
    relay.stage.does("mai-2.5", says(300, FIFTY));
    let mut without = App::new(&relay, &["checks"]).await;
    without.line(FIFTEEN, "en", "").await;
    without.pass(8_000).await;
    assert_eq!(relay.stage.who(), Vec::<&str>::new());

    // An app that sends sound all the same hears once that it may not, and not with every piece.
    assert_eq!(without.sound_all_the_same(20_000).await, ["not_allowed"]);
    assert_eq!(relay.stage.who(), Vec::<&str>::new());

    // The same call with a relay that has no engine: every message to the windows is the same.
    let nobody = relay_without_keys();
    let mut beside = App::new(&nobody, EAR2).await;
    beside.line(FIFTEEN, "en", "").await;
    beside.pass(8_000).await;
    let messages = |app: &App| -> Vec<Value> {
        app.seen
            .iter()
            .map(|(_, message)| message.clone())
            .collect()
    };
    assert_eq!(messages(&without), messages(&beside));
}

// ---- An early start ----

impl App {
    /// The other side speaks for `voice_ms`. 0.7 s after that, without going on, the live engine ends the line.
    async fn says(&mut self, voice_ms: u64, text: &str, lang: &str) {
        let start_ms = self.speaks(voice_ms).await;
        self.is_quiet(700).await;
        self.ends(start_ms, start_ms + voice_ms, text, lang).await;
    }

    async fn speaks(&mut self, ms: u64) -> u64 {
        self.plays(ms, voice()).await
    }

    async fn is_quiet(&mut self, ms: u64) -> u64 {
        self.plays(ms, silence()).await
    }

    /// `ms` of this sound, a piece each 100 ms, each sent when it is over. Where it began.
    async fn plays(&mut self, ms: u64, packets: &[Vec<u8>]) -> u64 {
        let start_ms = self.at_ms().next_multiple_of(100);
        for n in 0..ms / 100 {
            let from_ms = start_ms + n * 100;
            let wait = (from_ms + 100).saturating_sub(self.at_ms());
            self.pass(wait).await;
            self.piece(Side::Them, from_ms, packets).await;
        }
        start_ms
    }

    async fn ends(&mut self, start_ms: u64, end_ms: u64, text: &str, lang: &str) {
        let words: Vec<Value> = text
            .split_whitespace()
            .map(|word| json!({"text": word, "conf": 0.97}))
            .collect();
        self.line_ended = self.started + Duration::from_millis(end_ms);
        self.put(
            "end",
            json!({"side": "them", "ear_line": start_ms, "start_ms": start_ms, "end_ms": end_ms, "text": text, "words": words, "conf": 0.9, "lang": lang}),
        )
        .await;
    }
}

fn silence() -> &'static [Vec<u8>] {
    static SILENCE: OnceLock<Vec<Vec<u8>>> = OnceLock::new();
    SILENCE.get_or_init(|| {
        let mut encoder = Encoder::new(Format::Opus).unwrap();
        let mut packet = |_| encoder.encode(&[0; 320]).unwrap().as_ref().to_vec();
        (0..5).map(&mut packet).collect()
    })
}

/// A call whose language is known, and its engines have heard one line.
async fn after_a_line(relay: &Relay) -> App {
    relay.stage.does("mai-2.5", says(600, "Good morning."));
    let mut app = App::new(relay, EAR2).await;
    app.says(1_000, "Good morning.", "en").await;
    app.is_quiet(2_000).await;
    assert_eq!(
        relay.stage.who(),
        ["mai-2.5"],
        "the first line has no early start"
    );
    app.seen.clear();
    app
}

#[tokio::test(start_paused = true)]
async fn an_engine_that_starts_at_the_pause_has_the_answer_when_the_line_is_finished() {
    for (early, after) in [(true, 1_000), (false, 1_400)] {
        let relay = relay_with(|config| config.ears.early = early);
        let mut app = after_a_line(&relay).await;
        relay.stage.does("mai-2.5", says(600, FIFTEEN));
        app.says(2_000, FIFTEEN, "en").await;
        app.is_quiet(2_000).await;
        let states = app.states();
        assert_eq!(states.last().unwrap().1, "clear");
        assert!(
            (after - 200..=after).contains(&states.last().unwrap().0),
            "early: {early}, {states:?}"
        );
        let asked = relay.stage.asked();
        assert_eq!(asked.len(), 1, "one clip in both cases: {asked:?}");
        assert!((2_550..=2_700).contains(&asked[0].clip_ms), "{asked:?}");
    }
}

/// An early start is the first thing that ends: the line is heard all the same, when it is finished.
#[tokio::test(start_paused = true)]
async fn nothing_starts_early_when_little_is_left_of_what_one_call_may_have_heard_again() {
    for (most, after) in [(100, 1_000), (22, 1_400)] {
        let relay = relay_with(|config| config.calls.clip_secs_per_call = most);
        let mut app = after_a_line(&relay).await;
        relay.stage.does("mai-2.5", says(600, FIFTEEN));
        // With this one 18 seconds are used.
        app.says(16_000, FIFTEEN, "en").await;
        app.is_quiet(2_000).await;
        app.seen.clear();
        relay.stage.asked();
        app.says(2_000, FIFTEEN, "en").await;
        app.is_quiet(2_000).await;
        let states = app.states();
        assert_eq!(states.last().unwrap().1, "clear", "{most}");
        assert!(
            (after - 200..=after).contains(&states.last().unwrap().0),
            "{most}: {states:?}"
        );
    }
}

#[tokio::test(start_paused = true)]
async fn who_goes_on_is_heard_again_as_a_whole_and_the_early_words_count_for_nothing() {
    let relay = relay();
    let mut app = after_a_line(&relay).await;
    relay.stage.does("mai-2.5", says(600, "I can pay fifty."));
    let start_ms = app.speaks(1_000).await;
    app.is_quiet(400).await;
    relay.stage.does("mai-2.5", says(600, FIFTEEN));
    app.speaks(1_000).await;
    app.is_quiet(700).await;
    app.ends(start_ms, start_ms + 2_400, FIFTEEN, "en").await;
    app.is_quiet(2_000).await;
    assert_eq!(app.states().last().unwrap().1, "clear");
    assert!(
        app.now_shown()["facts"][0]["readings"]
            .as_array()
            .unwrap()
            .len()
            == 1
    );
    let clips: Vec<u64> = relay
        .stage
        .asked()
        .iter()
        .map(|asked| asked.clip_ms)
        .collect();
    assert_eq!(clips.len(), 2, "{clips:?}");
    assert!(clips[0] < 1_700 && clips[1] > 2_900, "{clips:?}");
}

#[tokio::test(start_paused = true)]
async fn a_line_in_another_language_or_place_gets_a_clip_of_its_own() {
    // They change to Arabic; or the live engine makes two lines of what was said without a pause.
    // What is left of it is the beginning of the next one, for which an engine starts again.
    for (cut_ms, text, lang, clips) in [
        (0, "أقدر أدفع سبعة آلاف ريال", "ar", 2),
        (900, FIFTEEN, "en", 3),
    ] {
        let relay = relay();
        let mut app = after_a_line(&relay).await;
        relay.stage.does("mai-2.5", says(600, text));
        let start_ms = app.speaks(2_000).await;
        app.is_quiet(700).await;
        app.ends(start_ms, start_ms + 2_000 - cut_ms, text, lang)
            .await;
        app.is_quiet(2_000).await;
        let asked = relay.stage.asked();
        assert_eq!(asked.len(), clips, "{asked:?}");
        assert_eq!(asked[1].language, lang);
        assert_eq!(asked[1].clip_ms, 2_600 - cut_ms);
        assert_eq!(app.states().last().unwrap().1, "clear", "{text}");
    }
}

#[tokio::test(start_paused = true)]
async fn nothing_starts_early_without_the_right_or_for_our_own_user() {
    let relay = relay();
    relay.stage.does("mai-2.5", says(600, FIFTEEN));
    let mut app = App::new(&relay, &["checks"]).await;
    app.says(1_000, "Good morning.", "en").await;
    app.says(2_000, FIFTEEN, "en").await;
    app.is_quiet(1_000).await;
    assert_eq!(relay.stage.who(), Vec::<&str>::new());

    let relay = self::relay();
    let mut app = after_a_line(&relay).await;
    let start_ms = app.at_ms().next_multiple_of(100);
    for n in 0..30 {
        let packets = if n < 20 { voice() } else { silence() };
        app.piece(Side::Me, start_ms + n * 100, packets).await;
        app.pass(100).await;
    }
    assert_eq!(relay.stage.who(), Vec::<&str>::new());
}

#[tokio::test(start_paused = true)]
async fn a_new_record_starts_early_in_its_own_language_and_from_its_own_beginning() {
    let relay = relay();
    let mut app = after_a_line(&relay).await;
    app.says(3_000, FIFTEEN, "en").await;
    app.is_quiet(1_000).await;
    relay.stage.who();
    relay.stage.does("mai-2.5", says(600, "صباح الخير"));

    let say = |kind: &str, data: Value| json!({"type": kind, "call": "c_2", "at_ms": 0, "do": "second_ear", "data": data});
    let state = json!({"state": "live", "checks": "on"});
    app.send(&say("call.state", state)).await;
    let pieces = [(1_000, voice()), (1_000, silence()), (1_500, voice())];
    let mut at_ms = 0;
    for (ms, packets) in pieces {
        if at_ms == 2_000 {
            // Its first line is over before the last one of the other record was.
            let line = json!({"line_id": "them-1", "side": "them", "start_ms": 0, "end_ms": 1_000, "lang": "ar", "heard": "صباح الخير"});
            app.send(&say("job", line)).await;
            sleep(Duration::from_secs(1)).await;
            assert_eq!(relay.stage.who().len(), 1);
        }
        for _ in 0..ms / 100 {
            app.piece(Side::Them, at_ms, packets).await;
            sleep(Duration::from_millis(100)).await;
            at_ms += 100;
        }
    }
    for n in 0..8 {
        app.piece(Side::Them, at_ms + n * 100, silence()).await;
        sleep(Duration::from_millis(100)).await;
    }
    let asked = relay.stage.asked();
    assert_eq!(asked.len(), 1, "it starts before the line is over");
    assert_eq!(asked[0].language, "ar");
}

// ---- Every line of our user ----

const ALL_OF_ME: &[&str] = &["ear2", "ear2_me"];

/// An app asks for a line that its ticket does not allow any more, after a lost connection for example. The relay looks at the ticket and not at
/// the app: no engine gets the sound, and the app hears it, so that nothing waits.
#[tokio::test(start_paused = true)]
async fn a_line_of_our_user_in_which_nothing_can_hurt_needs_its_own_right() {
    // Without and with a number.
    for (lang, plain, number) in [
        ("en", "That sounds good to me.", FIFTEEN),
        ("ar", "هذا يناسبني تماما.", "ندفع 15 بالمئة أولا."),
        ("ur", "یہ مجھے ٹھیک لگتا ہے۔", "ہم پہلے 15 فیصد دیں گے۔"),
        ("ar", "الـ design يناسبني.", "الـ design يكلف 15 بالمئة."),
    ] {
        for (rights, side, line, unsure, is_heard) in [
            (EAR2, Side::Me, plain, "", false),
            (ALL_OF_ME, Side::Me, plain, "", true),
            // As ever: what can hurt, and the other side.
            (EAR2, Side::Me, plain, plain.split(' ').next().unwrap(), true),
            (EAR2, Side::Me, number, "", true),
            (EAR2, Side::Them, plain, "", true),
        ] {
            let relay = relay();
            relay.stage.does("mai-2.5", says(600, line));
            let mut app = App::new(&relay, rights).await;
            app.line_of(side, line, lang, unsure).await;
            app.pass(10_000).await;
            let wanted: &[&str] = if is_heard { &["mai-2.5"] } else { &[] };
            assert_eq!(relay.stage.who(), wanted, "{rights:?} {side:?} {line} {unsure}");
            // The app is told, and does not find out by waiting.
            let told: &[&str] = if is_heard { &[] } else { &["no_ear"] };
            assert_eq!(app.no_clip, told, "{rights:?} {side:?} {line} {unsure}");
            let shown = app.now_shown();
            assert_eq!(shown["ears"], if is_heard { 2 } else { 1 }, "{rights:?} {side:?} {line} {unsure}: {shown}");
            assert_eq!(shown["shown"]["text"], line);
        }
    }
}

/// The first company is slow with such a line, and the next one gets it after a while. When the right goes before that, nobody gets it any
/// more, and the app is told at once.
#[tokio::test(start_paused = true)]
async fn no_other_company_gets_a_plain_line_of_our_user_when_the_right_is_gone() {
    const PLAIN: &str = "That sounds good to me.";
    for goes in [false, true] {
        let relay = relay();
        relay.stage.does("mai-2.5", says(60_000, PLAIN));
        relay.stage.does("gpt-transcribe", says(300, PLAIN));
        let mut app = App::new(&relay, ALL_OF_ME).await;
        app.line_of(Side::Me, PLAIN, "en", "").await;
        app.pass(100).await;
        assert_eq!(relay.stage.who(), ["mai-2.5"]);
        if goes {
            let mut next = claims(EAR2, CALL, "user-1");
            next.n = 2;
            app.renew(&next).await;
            app.pass(100).await;
            assert_eq!(app.no_clip, ["no_ear"]);
            assert_eq!(app.now_shown()["ears"], 1);
        }
        app.pass(20_000).await;
        let later: &[&str] = if goes { &[] } else { &["gpt-transcribe"] };
        assert_eq!(relay.stage.who(), later, "the right goes: {goes}");
    }
}

/// Ear 1 wrote "and" for the "not" of our user, so no fact stands in its line and nobody would ask. With `ears.mode` = `all` the app asks for
/// it, and the "not" that only the second ear heard is red.
#[tokio::test(start_paused = true)]
async fn a_not_of_our_user_that_ear_1_lost_is_red() {
    for (lang, one, two) in [
        ("en", "We will and send the papers.", "We will not send the papers."),
        ("ar", "إحنا نرسل الأوراق.", "إحنا ما نرسل الأوراق."),
        ("ur", "ہم کاغذات بھیجیں گے۔", "ہم کاغذات نہیں بھیجیں گے۔"),
        ("ar", "إحنا نرسل الـ papers.", "إحنا ما نرسل الـ papers."),
    ] {
        let relay = relay();
        relay.stage.does("mai-2.5", says(600, two));
        let mut app = App::new(&relay, ALL_OF_ME).await;
        app.line_of(Side::Me, one, lang, "").await;
        app.pass(10_000).await;
        let line = app.now_shown();
        let facts = line["facts"].as_array().unwrap();
        assert!(
            facts.iter().any(|fact| fact["kind"] == "not" && fact["state"] == "ask"),
            "{one} / {two}: {line}"
        );
    }
}

/// Groq hears ten lines a minute, and a relay whose own settings still name it keeps to that. While the company before it is away, it hears our
/// user's lines with a number, a name or an unsure word, and all of the other side, as ever. The rest of our user's lines go to the next
/// company that has room, and without one they stay as ear 1 wrote them.
#[tokio::test(start_paused = true)]
async fn a_company_with_little_room_gets_no_line_of_our_user_in_which_nothing_can_hurt() {
    const PLAIN: &str = "That sounds good to me.";
    for (side, line, unsure, small) in [
        (Side::Me, PLAIN, "", false),
        (Side::Me, PLAIN, "good", true),
        (Side::Me, FIFTEEN, "", true),
        (Side::Them, PLAIN, "", true),
    ] {
        for (keys, next) in [
            (&["azure_mai", "groq"] as &[&str], None),
            (&["azure_mai", "groq", "openai"], Some("gpt-transcribe")),
        ] {
            let relay = relay_of(|config| {
                config.ears.row.insert("en".to_owned(), ["mai-2.5", "groq-whisper", "gpt-transcribe"].map(str::to_owned).to_vec());
            });
            relay.keys(keys);
            relay.stage.does("mai-2.5", fails(100, EngineError::Network));
            relay.stage.does("groq-whisper", says(600, line));
            relay.stage.does("gpt-transcribe", says(600, line));
            let mut app = App::new(&relay, ALL_OF_ME).await;
            app.line_of(side, line, "en", unsure).await;
            app.pass(10_000).await;
            let asked: Vec<&str> = relay.stage.asked().iter().map(|asked| asked.engine).collect();
            let then = if small { Some("groq-whisper") } else { next };
            let wanted: Vec<&str> = std::iter::once("mai-2.5").chain(then).collect();
            assert_eq!(asked, wanted, "{side:?} {line} {unsure}");
            let shown = app.now_shown();
            let is_open = |fact: &Value| matches!(fact["state"].as_str(), Some("held" | "checking"));
            assert!(!shown["facts"].as_array().unwrap().iter().any(is_open), "nothing waits for it: {shown}");
            assert_eq!(shown["ears"], if then.is_some() { 2 } else { 1 }, "{side:?} {line} {unsure}");
        }
    }
}
