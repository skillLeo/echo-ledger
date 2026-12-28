//! Listen again: a fact that two engines heard differently gets up to three more listens in the relay, and the app's real keeper
//! shows what comes of it. The engines and the judge only pretend, all words and names are invented, and the clock is the
//! test's own.

mod stage;

use futures_util::future::join_all;
use madad_engines::{EngineError, registry};
use madad_sound::Side;
use serde_json::{Value, json};

use stage::{
    AGAIN, App, CALL, EAR2, RECORD, Relay, Says, fails, relay, relay_with, says, voice, voice_of,
};

/// The live engine heard this in every test, unless it says something else.
const FOUR: &str = "We can deliver 4000 pieces in March.";
/// Neither of them sounds like another number, so one vote more is enough.
const SIX: &str = "We can deliver 6000 pieces in March.";
/// A number that is put in place of another one has its comma.
const NOW_SIX: &str = "We can deliver 6,000 pieces in March.";
/// As long as a question is open, both readings stand in the line.
const FOUR_OR_SIX: &str = "We can deliver 4,000 or 6,000? pieces in March.";
const FIFTEEN: &str = "I can pay fifteen percent first.";
const FIFTY: &str = "I can pay fifty percent first.";
const FIFTEEN_OR_FIFTY: &str = "I can pay 15% or 50%? first.";

/// The states of the line's first fact, without their times.
fn names(app: &App) -> Vec<String> {
    app.states().into_iter().map(|(_, state)| state).collect()
}

/// When the last of them came, after the end of the line.
fn last_after(app: &App) -> u64 {
    app.states().last().expect("a state").0
}

fn shown(app: &App) -> String {
    app.now_shown()["shown"]["text"]
        .as_str()
        .expect("words")
        .to_owned()
}

/// How often the words of the line changed on the screen after it was finished.
fn changes(app: &App) -> usize {
    let texts: Vec<&Value> = app
        .seen
        .iter()
        .filter_map(|(_, message)| message.pointer("/data/line/shown/text"))
        .collect();
    texts.windows(2).filter(|two| two[0] != two[1]).count()
}

/// Ear 1 heard 4,000 and ear 2 heard 6,000. What the listens after that hear: ear 2 again, and another company.
fn two_heard(relay: &Relay, again: &'static str, other: &'static str) {
    relay
        .stage
        .does_first("mai-2.5", &[says(600, SIX), says(700, again)]);
    relay.stage.does("groq-whisper", says(900, other));
}

// ---- What comes of it ----

#[tokio::test(start_paused = true)]
async fn when_the_others_hear_what_ear_1_wrote_the_red_line_goes_and_the_words_stay() {
    let relay = relay();
    two_heard(&relay, FOUR, FOUR);
    let mut app = App::new(&relay, AGAIN).await;
    app.line(FOUR, "en", "").await;
    app.pass(10_000).await;
    assert_eq!(names(&app), ["held", "checking", "clear"]);
    assert!(last_after(&app) <= 2_500, "{:?}", app.states());
    assert_eq!((shown(&app).as_str(), changes(&app)), (FOUR, 0));
    assert_eq!(app.now_shown()["facts"][0]["value"], 4000);
    let asked = relay.stage.asked();
    let who: Vec<(&str, bool)> = asked
        .iter()
        .map(|asked| (asked.engine, asked.clip_ms > 2_600))
        .collect();
    assert_eq!(
        who,
        [
            ("mai-2.5", false),
            ("mai-2.5", true),
            ("groq-whisper", false)
        ],
        "ear 2 hears it with more around it, the other one as it was"
    );
    assert_eq!(relay.stage.judged(), [], "two agree: no judge");
}

#[tokio::test(start_paused = true)]
async fn when_ear_1_was_wrong_its_word_changes_once() {
    let relay = relay();
    two_heard(&relay, SIX, SIX);
    let mut app = App::new(&relay, AGAIN).await;
    app.line(FOUR, "en", "").await;
    app.pass(10_000).await;
    assert_eq!(names(&app).last().unwrap(), "clear");
    assert_eq!((shown(&app).as_str(), changes(&app)), (NOW_SIX, 1));
    assert_eq!(app.now_shown()["facts"][0]["value"], 6_000);
    assert_eq!(
        app.now_shown()["heard"]["text"],
        FOUR,
        "what ear 1 wrote is kept"
    );
}

#[tokio::test(start_paused = true)]
async fn when_nobody_agrees_or_answers_both_readings_are_there_within_six_seconds() {
    let third = "We can deliver 80 pieces in March.";
    let (fault, silence) = (fails(300, EngineError::Network), says(600_000, FOUR));
    for (what, again, others) in [
        ("another number each", says(600, third), says(600, SIX)),
        ("a fault", fault, fault),
        ("silence for ever", silence, silence),
    ] {
        let relay = relay();
        relay.stage.does_first("mai-2.5", &[says(600, SIX), again]);
        for engine in ["groq-whisper", "scribe-v3", "gpt-transcribe"] {
            relay.stage.does(engine, others);
        }
        let mut app = App::new(&relay, AGAIN).await;
        app.line(FOUR, "en", "").await;
        app.pass(15_000).await;
        assert_eq!(names(&app).last().unwrap(), "ask", "{what}");
        assert!(
            last_after(&app) <= 600 + 6_000 + 100,
            "{what}: {:?}",
            app.states()
        );
        assert!(!names(&app).contains(&"clear".to_owned()), "{what}");
        let readings = app.now_shown()["facts"][0]["readings"].clone();
        let values: Vec<&Value> = readings
            .as_array()
            .unwrap()
            .iter()
            .map(|reading| &reading["value"])
            .take(2)
            .collect();
        assert_eq!(values, [&json!(4000), &json!(6_000)], "{what}");
        assert_eq!(shown(&app), FOUR_OR_SIX, "{what}: nobody guesses");
    }
}

#[tokio::test(start_paused = true)]
async fn two_readings_that_sound_alike_need_a_lead_of_two() {
    // 15 against 50: ear 2 hears 50 again and another one hears 15. That is two against one, and not enough.
    for (judge, wanted, text) in [
        (Says::CannotTell, "ask", FIFTEEN_OR_FIFTY),
        (Says::Reading("fifteen"), "clear", FIFTEEN),
    ] {
        let relay = relay();
        relay
            .stage
            .does_first("mai-2.5", &[says(600, FIFTY), says(700, FIFTY)]);
        relay.stage.does("groq-whisper", says(900, FIFTEEN));
        relay.stage.judge_says(500, judge);
        let mut app = App::new(&relay, AGAIN).await;
        app.line(FIFTEEN, "en", "").await;
        app.pass(10_000).await;
        assert_eq!(names(&app), ["held", "checking", wanted]);
        assert_eq!(relay.stage.judged().len(), 1);
        assert_eq!(shown(&app), text);
    }
}

#[tokio::test(start_paused = true)]
async fn a_number_that_sounds_like_some_other_one_needs_a_lead_of_two_too() {
    // Eight thousand does not sound like four thousand, but an eight sounds like eighty: two against one are a question.
    let eight = "We can deliver 8000 pieces in March.";
    for (judge, wanted, text) in [
        (
            Says::CannotTell,
            "ask",
            "We can deliver 4,000 or 8,000? pieces in March.",
        ),
        (
            Says::Reading("8000"),
            "clear",
            "We can deliver 8,000 pieces in March.",
        ),
    ] {
        let relay = relay();
        relay
            .stage
            .does_first("mai-2.5", &[says(600, eight), says(700, eight)]);
        relay.stage.does("groq-whisper", says(900, eight));
        relay.stage.judge_says(500, judge);
        let mut app = App::new(&relay, AGAIN).await;
        app.line(FOUR, "en", "").await;
        app.pass(10_000).await;
        assert_eq!(names(&app), ["held", "checking", wanted]);
        assert_eq!(relay.stage.judged().len(), 1);
        assert_eq!(shown(&app), text);
    }
}

#[tokio::test(start_paused = true)]
async fn a_check_that_nobody_sees_ends_clear_or_brings_the_red_line() {
    for (third, wanted, seen) in [(FOUR, "clear", false), (SIX, "ask", true)] {
        let relay = relay();
        relay.stage.does("mai-2.5", says(600, FOUR));
        relay.stage.does("groq-whisper", says(700, third));
        let mut app = App::new(&relay, AGAIN).await;
        // Ear 1 was not sure of the number, and ear 2 heard the same.
        app.line(FOUR, "en", "4000").await;
        app.pass(10_000).await;
        let states = names(&app);
        assert_eq!(states.last().unwrap(), wanted, "{states:?}");
        assert_eq!(states.contains(&"checking".to_owned()), seen, "{states:?}");
        assert_eq!(
            relay.stage.who()[..2],
            ["mai-2.5", "groq-whisper"],
            "a third one listens"
        );
    }
}

/// "9 to 7,000 rupees" in both ears is 97,000, or nobody knows what. An engine that hears it once more writes the same two pieces, so
/// no third one is paid: our user is asked at once, with the words that were heard.
#[tokio::test(start_paused = true)]
async fn a_price_in_two_pieces_is_asked_at_once() {
    for (one, two, lang, readings) in [
        ("The rent is 9 to 7,000 rupees.", "The rent is 9-7 thousand rupees.", "en", [97_000, 7_000]),
        ("It is 6 to 7,000 dollars.", "It is 67,000 dollars.", "en", [7_000, 67_000]),
        ("It is 67,000 dollars.", "It is 6 to 7,000 dollars.", "en", [67_000, 7_000]),
        ("It is 8-1000 riyals.", "It is 8-1000 riyals.", "en", [81_000, 1_000]),
        ("It costs 6-6,000 dollars.", "It costs 6-6,000 dollars.", "en", [66_000, 6_000]),
        ("السعر 8، و60,000 درهم.", "السعر ثمانية، وستين ألف درهم.", "ar", [68_000, 60_000]),
        // Each ear wrote the pieces in its own way.
        ("It is 60 7,000 dollars.", "It is 6 to 7,000 dollars.", "en", [7_000, 67_000]),
        // A dinar may be from Iraq or from Kuwait.
        ("الإيجار 750.000 دينار.", "الإيجار 750.000 دينار.", "ar", [750_000, 750]),
    ] {
        // In time, and when the line has settled without ear 2 already.
        for (after, unsure) in [(600, ""), (600, "7,000 60,000 750.000"), (1_700, "")] {
            let relay = relay();
            relay.stage.does("mai-2.5", says(after, two));
            relay.stage.does("groq-whisper", says(500, two));
            let mut app = App::new(&relay, AGAIN).await;
            app.line(one, lang, unsure).await;
            app.pass(after + 700).await;
            let states = names(&app);
            assert_eq!(states.last().map(String::as_str), Some("ask"), "{one}, {after}: at once: {states:?}");
            app.pass(10_000).await;
            let states = names(&app);
            assert_eq!(states.last().map(String::as_str), Some("ask"), "{one}, {after}: {states:?}");
            assert!(!states.contains(&"clear".to_owned()), "{one}, {after}: {states:?}");
            let who = relay.stage.who();
            // While ear 2 was not there, a third one began the quiet check of the line. What it heard closes nothing.
            let most = if after > 1_000 { 2 } else { 1 };
            assert!(who.len() <= most, "{one}, {after}: nobody listens again, {who:?}");
            let shown = app.now_shown();
            let [fact] = shown["facts"].as_array().unwrap().as_slice() else {
                panic!("{one}, {after}: one price: {shown}")
            };
            let mut values: Vec<u64> = fact["readings"].as_array().unwrap().iter().map(|one| one["value"].as_u64().unwrap()).collect();
            let mut wanted = readings.to_vec();
            if after > 1_000 {
                // The words of a settled line are the first reading.
                values.sort_unstable();
                wanted.sort_unstable();
            }
            assert_eq!(values, wanted, "{one}, {after}: {fact}");
        }
    }
}

/// صبح (subah, morning) and سوا (sawa, a quarter more) are one sound, so before a lakh both ears may write the same and be wrong: 300,000 or
/// 325,000. Our user is asked, in time and late, whatever a third one hears, and no number is ever put in place of another one. The morning
/// before an hour, or alone, is no question.
#[tokio::test(start_paused = true)]
async fn a_morning_before_a_lakh_is_a_question_and_never_changed() {
    let (subah, sawa) = ("کیا آپ صبح تین لاکھ روپے دیں گے؟", "کیا آپ سوا تین لاکھ روپے دیں گے؟");
    let latin = "Aap kal subah teen lakh rupay dein ge.";
    for (one, two, third, lang) in [
        (subah, subah, subah, "ur"),
        (subah, subah, sawa, "ur"),
        (subah, sawa, subah, "ur"),
        (subah, sawa, sawa, "ur"),
        (sawa, subah, subah, "ur"),
        (latin, latin, latin, "ur-Latn"),
    ] {
        for after in [600, 1_700] {
            let relay = relay();
            relay.stage.does("mai-2.5", says(after, two));
            for engine in ["groq-whisper", "gpt-transcribe", "sada"] {
                relay.stage.does(engine, says(500, third));
            }
            let mut app = App::new(&relay, AGAIN).await;
            app.line(one, lang, "").await;
            app.pass(10_000).await;
            let shown = app.now_shown();
            let facts = shown["facts"].as_array().unwrap();
            let price = facts.iter().find(|fact| fact["kind"] == "amount").unwrap_or_else(|| panic!("a price: {shown}"));
            assert_eq!(price["state"], "ask", "{one} / {two} / {third}, {after}: {price}");
            let mut values: Vec<u64> = price["readings"].as_array().unwrap().iter().filter_map(|one| one["value"].as_u64()).collect();
            values.sort_unstable();
            assert_eq!(values, [300_000, 325_000], "{one} / {two} / {third}, {after}: {price}");
        }
    }
    for line in ["میں صبح 9 بجے آؤں گا", "میں صبح آؤں گا، تین لاکھ روپے لاؤں گا"] {
        let relay = relay();
        for engine in ["mai-2.5", "groq-whisper", "gpt-transcribe", "sada"] {
            relay.stage.does(engine, says(600, line));
        }
        let mut app = App::new(&relay, AGAIN).await;
        app.line(line, "ur", "").await;
        app.pass(10_000).await;
        let shown = app.now_shown();
        assert!(shown["facts"].as_array().unwrap().iter().all(|fact| fact["state"] == "clear"), "{line}: {shown}");
    }
}

/// Engines write وربع, "and a quarter", as وأربعة: 204 for ميتين وربع. Ear 1 is right, and two others agree on the 204: that never makes it sure. The same
/// for "2000 ونص", which is 2,500 in most mouths.
#[tokio::test(start_paused = true)]
async fn two_ears_with_the_same_mistake_never_make_a_quarter_a_four() {
    for (one, two, third) in [
        ("السعر 200 وربع درهم.", "السعر 204 درهم.", "السعر 204 درهم."),
        ("السعر ميتين وربع درهم.", "السعر 204 درهم.", "السعر 204 درهم."),
        ("السعر 204 درهم.", "السعر 204 درهم.", "السعر 204 درهم."),
        ("السعر ألفين وربع ريال.", "السعر 2004 ريال.", "السعر 2004 ريال."),
        ("السعر 1,000,004 درهم.", "السعر مليون وربع درهم.", "السعر 1,000,004 درهم."),
        ("السعر 2000 ونص ريال.", "السعر 2000 ونص ريال.", "السعر 2000 ونص ريال."),
        ("السعر 1,000.5 ريال.", "السعر ألف ونص ريال.", "السعر 1,000.5 ريال."),
    ] {
        for after in [600, 1_700] {
            let relay = relay();
            relay.stage.does("mai-2.5", says(after, two));
            for engine in ["groq-whisper", "gpt-transcribe", "sada"] {
                relay.stage.does(engine, says(500, third));
            }
            let mut app = App::new(&relay, AGAIN).await;
            app.line(one, "ar", "").await;
            app.pass(10_000).await;
            let shown = app.now_shown();
            let price = shown["facts"].as_array().unwrap().iter().find(|fact| fact["kind"] == "amount").unwrap_or_else(|| panic!("a price: {shown}"));
            assert_eq!(price["state"], "ask", "{one} / {two} / {third}, {after}: {price}");
            assert_eq!(price["readings"].as_array().unwrap().len(), 2, "{one} / {two} / {third}, {after}: {price}");
        }
    }
}

/// ساڑھے, "and a half", in a spelling that nobody can read, or as another word: 5,500 never becomes a sure 5,000, also when two others agree on it.
#[tokio::test(start_paused = true)]
async fn two_ears_with_the_same_mistake_never_take_a_half_away() {
    for (right, wrong, value) in [
        ("کرایہ ساڑھے پانچ ہزار روپے ہے۔", "کرایہ ساہے پانچ ہزار روپے ہے۔", 5_500),
        ("کرایہ ساڑھے پانچ ہزار روپے ہے۔", "کرایہ سالے پانچ ہزار روپے ہے۔", 5_500),
        ("کرایہ ساڑھے چار ہزار روپے ہے۔", "کرایہ سالہ چار ہزار روپے ہے۔", 4_500),
        ("کرایہ ڈیڑھ ہزار روپے ہے۔", "کرایہ ڈیل ہزار روپے ہے۔", 1_500),
        ("کرایہ سوا دو سو روپے ہے۔", "کرایہ سوال دو سو روپے ہے۔", 225),
        ("کرایہ سوا لاکھ روپے ہے۔", "کرایہ سو لاکھ روپے ہے۔", 125_000),
    ] {
        for (one, two) in [(right, wrong), (wrong, right), (wrong, wrong)] {
            let relay = relay();
            relay.stage.does("mai-2.5", says(600, two));
            for engine in ["groq-whisper", "gpt-transcribe", "sada"] {
                relay.stage.does(engine, says(500, wrong));
            }
            let mut app = App::new(&relay, AGAIN).await;
            app.line(one, "ur", "").await;
            app.pass(10_000).await;
            let shown = app.now_shown();
            for fact in shown["facts"].as_array().unwrap().iter().filter(|fact| fact["kind"] == "amount") {
                assert!(fact["state"] != "clear" || fact["value"].as_u64() == Some(value), "{one} / {two}: {fact}");
            }
        }
    }
}

/// One ear heard "less a quarter" or "and a half", and two others lost it: they are two against one, and still it is a question.
#[tokio::test(start_paused = true)]
async fn two_ears_that_lost_a_part_do_not_outvote_the_one_that_heard_it() {
    for (lang, right, lost, value) in [
        ("ar", "السعر ألف إلا ربع درهم.", "السعر 1,000 درهم.", 750),
        ("ar", "السعر مليون إلا ربع درهم.", "السعر 1,000,000 درهم.", 750_000),
        ("ar", "السعر ألفين إلا ربع ريال.", "السعر 2,000 ريال.", 1_750),
        ("ar", "السعر خمسة آلاف إلا ربع درهم.", "السعر 5,000 درهم.", 4_750),
        ("ar", "السعر ثلاثة آلاف ونص درهم.", "السعر 3,000 درهم.", 3_500),
        ("ur", "کرایہ ساڑھے پانچ ہزار روپے ہے۔", "کرایہ پانچ ہزار روپے ہے۔", 5_500),
        ("ur", "کرایہ ساڑھے چار ہزار روپے ہے۔", "کرایہ 4,000 روپے ہے۔", 4_500),
        ("ur", "کرایہ سوا دو لاکھ روپے ہے۔", "کرایہ دو لاکھ روپے ہے۔", 225_000),
    ] {
        for (one, two) in [(right, lost), (lost, right)] {
            let relay = relay();
            relay.stage.does("mai-2.5", says(600, two));
            for engine in ["groq-whisper", "gpt-transcribe", "sada"] {
                relay.stage.does(engine, says(500, lost));
            }
            let mut app = App::new(&relay, AGAIN).await;
            app.line(one, lang, "").await;
            app.pass(10_000).await;
            let shown = app.now_shown();
            for fact in shown["facts"].as_array().unwrap().iter().filter(|fact| fact["kind"] == "amount") {
                assert!(fact["state"] != "clear" || fact["value"].as_u64() == Some(value), "{one} / {two}: {fact}");
            }
        }
    }
}

/// "Seven thirty" is 730, 7.30 or half past seven. Beside a 7.30 it is no sure 730, also when somebody writes "seven thirty" once more.
#[tokio::test(start_paused = true)]
async fn seven_thirty_beside_a_price_with_cents_is_never_a_sure_730() {
    for (lang, one, two, third) in [
        ("en", "The price is seven thirty.", "The price is 7.30.", "The price is seven thirty."),
        ("en", "The price is 7.30.", "The price is seven thirty.", "The price is seven thirty."),
        ("en", "It costs nine fifty dollars.", "It costs 9.50 dollars.", "It costs nine fifty dollars."),
        ("en", "It costs nine fifty dollars.", "It costs 9.50 dollars.", "It costs 9.50 dollars."),
        ("en", "The price is one twenty.", "The price is 1.20.", "The price is one twenty."),
        ("en", "It costs 2.50 dollars.", "It costs two fifty dollars.", "It costs two fifty dollars."),
        ("ar", "السعر سبعمية وثلاثين درهم.", "السعر 7.30 درهم.", "السعر 7.30 درهم."),
        ("ar", "السعر 2.50 درهم.", "السعر ميتين وخمسين درهم.", "السعر 2.50 درهم."),
        ("ur", "قیمت سات سو تیس روپے ہے۔", "قیمت 7.30 روپے ہے۔", "قیمت 7.30 روپے ہے۔"),
    ] {
        let relay = relay();
        relay.stage.does("mai-2.5", says(600, two));
        for engine in ["groq-whisper", "gpt-transcribe", "sada"] {
            relay.stage.does(engine, says(500, third));
        }
        let mut app = App::new(&relay, AGAIN).await;
        app.line(one, lang, "").await;
        app.pass(10_000).await;
        let shown = app.now_shown();
        for fact in shown["facts"].as_array().unwrap().iter().filter(|fact| matches!(fact["kind"].as_str(), Some("amount" | "number"))) {
            assert!(fact["state"] != "clear" || fact["value"].as_f64().is_some_and(|value| value < 10.0), "{one} / {two} / {third}: {fact}");
        }
    }
}

/// "Seven thirty in the evening" is one hour, however the ears write it: it is clear, without a question and without a listen.
#[tokio::test(start_paused = true)]
async fn seven_thirty_in_the_evening_stays_one_clear_hour() {
    for (lang, one, two) in [
        ("en", "We meet at seven thirty in the evening.", "We meet at 7.30 in the evening."),
        ("en", "We meet at 7:30 pm.", "We meet at seven thirty pm."),
        ("ar", "الموعد الساعة سبعة ونص المسا.", "الموعد الساعة 7:30 المسا."),
        ("ur", "شام سات تیس بجے ملتے ہیں۔", "شام 7:30 بجے ملتے ہیں۔"),
    ] {
        let relay = relay();
        relay.stage.does("mai-2.5", says(600, two));
        let mut app = App::new(&relay, AGAIN).await;
        app.line(one, lang, "").await;
        app.pass(10_000).await;
        let shown = app.now_shown();
        let facts = shown["facts"].as_array().unwrap();
        let hour = facts.iter().find(|fact| fact["kind"] == "time").unwrap_or_else(|| panic!("{one}: {shown}"));
        assert!(hour["state"] == "clear" && hour["value"]["min"] == 450, "{one} / {two}: {hour}");
    }
}

/// Ear 2 never answered, or answered with nothing. Who hears "9 to 7,000" once more, or writes the same two pieces, never makes a clear
/// 7,000 of it.
#[tokio::test(start_paused = true)]
async fn a_price_in_two_pieces_without_ear_2_is_never_clear() {
    for (one, whole, lang) in [
        ("The rent is 9 to 7,000 rupees.", "The rent is 97,000 rupees.", "en"),
        ("It is 6 to 7,000 dollars.", "It is 67,000 dollars.", "en"),
        ("Fitting is 200 and 50 dirhams.", "Fitting is 250 dirhams.", "en"),
        ("السعر 8، و60,000 درهم.", "السعر 68 ألف درهم.", "ar"),
        ("الإيجار 750.000 دينار.", "الإيجار 750 دينار.", "ar"),
    ] {
        for (ear2, third, unsure) in [
            (fails(300, EngineError::Network), one, ""),
            (fails(300, EngineError::Network), one, "7,000 50 60,000"),
            (fails(300, EngineError::Network), whole, "7,000 50 60,000"),
            (says(300, ""), one, ""),
            (says(300, ""), whole, "7,000 50 60,000"),
        ] {
            let relay = relay();
            relay.stage.does("mai-2.5", ear2);
            for engine in ["groq-whisper", "gpt-transcribe", "sada"] {
                relay.stage.does(engine, says(500, third));
            }
            let mut app = App::new(&relay, AGAIN).await;
            app.line(one, lang, unsure).await;
            app.pass(10_000).await;
            let shown = app.now_shown();
            for fact in shown["facts"].as_array().unwrap() {
                let is_whole = fact["value"].as_u64().is_some_and(|value| [97_000, 67_000, 250, 68_000, 750].contains(&value));
                assert!(fact["state"] != "clear" || is_whole, "{one} / {third} / {unsure}: {shown}");
            }
        }
    }
}

/// "3hirtwo", "8-1000 ريال": both ears wrote the same, and still nobody has heard a value. To hear the
/// same words once more settles nothing, so nobody is asked, and the window says that it was not checked.
#[tokio::test(start_paused = true)]
async fn the_relay_never_calls_a_number_clear_that_is_written_as_nobody_says_it() {
    for (line, lang) in [
        ("The rent is 3hirtwo thousand riyals.", "en"),
        ("السعر 8-1000 ريال.", "ar"),
        ("قیمت 8-1000 ریال ہے۔", "ur"),
    ] {
        let relay = relay();
        for engine in ["mai-2.5", "groq-whisper", "sada"] {
            relay.stage.does(engine, says(600, line));
        }
        let mut app = App::new(&relay, AGAIN).await;
        app.line(line, lang, "").await;
        app.pass(10_000).await;
        let who = relay.stage.who();
        assert_eq!(who.len(), 1, "{line}: only the second ear, {who:?}");
        let states = names(&app);
        assert!(!states.contains(&"clear".to_owned()), "{line}: {states:?}");
        let shown = app.now_shown();
        let facts = shown["facts"].as_array().unwrap();
        assert!(!facts.is_empty(), "{line}: a number stands there");
        for fact in facts {
            assert_eq!(fact["state"], "not_checked", "{line}: {fact}");
        }
    }
}

/// "With 150" is one sound with سات سو پچاس, 750, and May before a verb is one with "it does not". Every engine may write the same wrong words.
/// So 150 beside 750 is a question, whoever else hears one of them, and two alike are not checked, also when our user lets them listen again.
#[tokio::test(start_paused = true)]
async fn a_number_that_sounds_like_another_one_is_clear_only_when_somebody_writes_it_plainly() {
    let with = "ٹرے کے ساتھ 150 روپے لوں گا۔";
    let (plain, seven) = ("ٹرے کے ساتھ ایک سو پچاس روپے لوں گا۔", "ٹرے کے سات سو پچاس روپے لوں گا۔");
    let may = "لو جينا قبل 12 ما يطلع السعر علينا.";
    let half = "میٹنگ ہاف پاس 6 پر ہے۔";
    for (one, lang, two, third, wanted, after_a_tap) in [
        (with, "ur", with, with, "not_checked", Some("not_checked")),
        (with, "ur", with, seven, "not_checked", Some("not_checked")),
        (with, "ur", plain, with, "clear", None),
        (with, "ur", seven, with, "ask", None),
        (with, "ur", seven, seven, "ask", None),
        (may, "ar", may, may, "not_checked", Some("not_checked")),
        (half, "ur", half, half, "not_checked", Some("not_checked")),
    ] {
        let relay = relay();
        relay.stage.does("mai-2.5", says(600, two));
        for other in ["groq-whisper", "gpt-transcribe", "sada"] {
            relay.stage.does(other, says(700, third));
        }
        let mut app = App::new(&relay, AGAIN).await;
        app.line(one, lang, "").await;
        app.pass(10_000).await;
        let states = names(&app);
        assert_eq!(states.last().map(String::as_str), Some(wanted), "{one} / {two} / {third}: {states:?}, {}", shown(&app));
        assert_eq!(states.contains(&"clear".to_owned()), wanted == "clear", "{one} / {two} / {third}: {states:?}");
        let Some(wanted) = after_a_tap else { continue };
        let (line, at) = (app.now_shown()["id"].clone(), app.now_shown()["facts"][0]["in_shown"].clone());
        app.command("line.listen_again", json!({"line_id": line, "at": at})).await;
        app.pass(8_000).await;
        let states = names(&app);
        assert_eq!(states.last().map(String::as_str), Some(wanted), "{one} / {third}, after a tap: {states:?}, {}", shown(&app));
        assert_eq!(states.contains(&"clear".to_owned()), wanted == "clear", "{one} / {third}, after a tap: {states:?}");
    }
}

#[tokio::test(start_paused = true)]
async fn an_ordinary_word_gets_no_red_line_while_it_is_heard_again() {
    let (permit, payment) = (
        "We need the permit before the opening.",
        "We need the payment before the opening.",
    );
    let paper = "We need the paper before the opening.";
    for (again, other, wanted) in [(permit, permit, "clear"), (paper, payment, "unsure")] {
        let relay = relay();
        relay
            .stage
            .does_first("mai-2.5", &[says(600, payment), says(500, again)]);
        relay.stage.does("groq-whisper", says(500, other));
        let mut app = App::new(&relay, AGAIN).await;
        app.line(permit, "en", "permit").await;
        app.pass(10_000).await;
        let states = names(&app);
        assert_eq!(states.last().unwrap(), wanted, "{states:?}");
        assert!(!states.contains(&"ask".to_owned()), "{states:?}");
        // What a third engine heard comes into the record together with the end, and not before.
        let end = last_after(&app);
        let seen = |(after, state): &(u64, String)| state == "checking" && *after < end;
        assert!(!app.states().iter().any(seen), "{:?}", app.states());
    }
}

/// Too quiet, or with its loudest parts cut off: two ears can then write the same wrong number, so a third one listens. Our user
/// sees it only when that one heard another number.
#[tokio::test(start_paused = true)]
async fn a_fact_in_a_line_that_is_hard_to_hear_is_never_clear_by_two_ears() {
    for (loud, third, wanted) in [
        (9_000.0, None, "clear"),
        (60.0, Some(FOUR), "clear"),
        (60.0, Some(SIX), "ask"),
        (60_000.0, Some(FOUR), "clear"),
        (60_000.0, Some(SIX), "ask"),
    ] {
        let relay = relay();
        relay.stage.does("mai-2.5", says(600, FOUR));
        relay
            .stage
            .does("gpt-transcribe", says(700, third.unwrap_or(FOUR)));
        let mut app = App::new(&relay, AGAIN).await;
        app.voice = voice_of(loud);
        app.line(FOUR, "en", "").await;
        app.pass(10_000).await;
        let states = names(&app);
        assert_eq!(states.last().unwrap(), wanted, "{loud}: {states:?}");
        let who = relay.stage.who();
        assert_eq!(
            who.contains(&"gpt-transcribe"),
            third.is_some(),
            "{loud}: {who:?}"
        );
        assert_eq!(
            states.contains(&"checking".to_owned()),
            wanted == "ask",
            "{loud}: {states:?}"
        );
    }
}

/// The second engine agrees, but only after the line has settled without it. The value it agrees on gets the same check as one that
/// it heard in time: a third one listens, and our user sees it only when that one heard another number.
#[tokio::test(start_paused = true)]
async fn a_second_ear_that_is_late_starts_the_check_that_nobody_sees_too() {
    for (text, unsure, sound, third, wanted) in [
        (FOUR, "4000", None, Some(FOUR), "clear"),
        (FOUR, "4000", None, Some(SIX), "ask"),
        (FOUR, "", Some("quiet"), Some(FOUR), "clear"),
        (FOUR, "", Some("quiet"), Some(SIX), "ask"),
        (FOUR, "", Some("gaps"), Some(FOUR), "clear"),
        (FOUR, "", Some("gaps"), Some(SIX), "ask"),
        // Fifteen or fifty needs two ears, and in a line that everybody could hear they are enough.
        (FIFTEEN, "", Some("normal"), None, "clear"),
        (FIFTEEN, "", None, None, "clear"),
    ] {
        let case = format!("{unsure:?} {sound:?} {third:?}");
        let relay = relay();
        relay.stage.does("mai-2.5", says(1_400, text));
        // Those who are asked in its place, because it is slow, have no answer. Then they are the ones who can listen again.
        let nobody = fails(0, EngineError::BadAnswer);
        for other in ["groq-whisper", "gpt-transcribe"] {
            let then = says(700, third.unwrap_or(text));
            relay.stage.does_first(other, &[nobody, then]);
        }
        let mut app = App::new(&relay, AGAIN).await;
        app.sound = sound;
        app.line(text, "en", unsure).await;
        // 1.45 s after its last word, which was half a second ago.
        app.pass(1_000).await;
        let line = app.now_shown();
        let (state, ears) = (&line["facts"][0]["state"], &line["ears"]);
        assert_eq!(
            (state, ears),
            (&json!("held"), &json!(1)),
            "{case}: settled alone"
        );
        relay.stage.who();
        app.pass(9_000).await;
        let states = names(&app);
        assert_eq!(states.last().unwrap(), wanted, "{case}: {states:?}");
        assert_eq!(
            states.contains(&"checking".to_owned()),
            wanted == "ask",
            "{case}: {states:?}"
        );
        let who = relay.stage.who();
        assert_eq!(
            who.first(),
            third.map(|_| &"groq-whisper"),
            "{case}: {who:?}"
        );
        // It ends, or the question comes, when the third one has answered, and not when the time is over.
        let second = app.states()[1].0;
        assert!(second < 4_500, "{case}: {:?}", app.states());
        if third.is_some() {
            let ears = app.now_shown()["facts"][0]["ears"].as_u64();
            assert_eq!(ears, Some(if wanted == "clear" { 3 } else { 2 }), "{case}");
        }
    }
}

/// What both ears heard as one value, and wrote in two ways: a third one listens, in time and late, and nobody sees it unless that one
/// heard another number. `ways`: how the line goes for ear 1, a word it was not sure of or a sound that nobody could hear well.
async fn gets_the_quiet_check(
    lang: &str,
    (one, unsure): (&'static str, &str),
    two: &'static str,
    (third, wanted): (&'static str, &str),
) -> Vec<String> {
    let mut wrong = Vec::new();
    // What a third one heard that heard another number.
    let other = if third.contains("900") { 5_900 } else { 6_000 };
    for (sound, unsure) in [(None, unsure), (Some("quiet"), "")] {
        for late in [false, true] {
            let relay = relay();
            relay
                .stage
                .does("mai-2.5", says(if late { 1_400 } else { 600 }, two));
            // Those who are asked in the place of a slow ear 2 have no answer. Then they are the ones who can listen again.
            let nobody = fails(0, EngineError::BadAnswer);
            for other in ["groq-whisper", "gpt-transcribe"] {
                let then = says(700, third);
                let does = if late { vec![nobody, then] } else { vec![then] };
                relay.stage.does_first(other, &does);
            }
            let mut app = App::new(&relay, AGAIN).await;
            app.sound = sound;
            app.line(one, lang, unsure).await;
            app.pass(1_000).await;
            let before = relay.stage.who().len();
            let was_alone = app.now_shown()["ears"] == json!(1);
            app.pass(9_000).await;
            let states = names(&app);
            let asked = before + relay.stage.who().len();
            let facts = app.now_shown()["facts"].as_array().unwrap().clone();
            let is_right = states.last().unwrap() == wanted
                && states.contains(&"checking".to_owned()) == (wanted == "ask")
                && !(wanted == "ask" && states.contains(&"clear".to_owned()))
                && was_alone == late
                && facts.len() == 1
                && facts[0]["ears"] == json!(if wanted == "clear" { 3 } else { 2 })
                && facts[0]["readings"][1]["value"] == json!((wanted == "ask").then_some(other))
                // One clip more, and not one for each piece of the number.
                && asked == if late { 3 } else { 2 };
            if !is_right {
                wrong.push(format!(
                    "{one} / {two} / {third}, {sound:?}, late {late}: {asked} asked, {:?}, {facts:?}",
                    app.states()
                ));
            }
        }
    }
    wrong
}

/// "4000" and "4000 riyals" are one price for two ears, also when only one of them wrote the coin. That is no reason to hear it no
/// third time.
#[tokio::test(start_paused = true)]
async fn a_price_that_only_one_ear_wrote_with_its_coin_gets_its_check_too() {
    let mut wrong = Vec::new();
    for (lang, bare, coin, other) in [
        (
            "en",
            "The rent is 4000 now.",
            "The rent is 4000 riyals now.",
            "The rent is 6000 riyals now.",
        ),
        (
            "ar",
            "الإيجار 4000 الآن.",
            "الإيجار 4000 ريال الآن.",
            "الإيجار 6000 ريال الآن.",
        ),
        (
            "ur",
            "کرایہ اب 4000 ہے۔",
            "کرایہ اب 4000 ریال ہے۔",
            "کرایہ اب 6000 ریال ہے۔",
        ),
    ] {
        for (one, two) in [(bare, coin), (coin, bare)] {
            for third in [(bare, "clear"), (coin, "clear"), (other, "ask")] {
                wrong.extend(gets_the_quiet_check(lang, (one, "4000"), two, third).await);
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// "5000 and 600 dirhams" beside 5,600: one number or two? Whoever hears it once more does not know it either. So it is a question at once,
/// with the words of each ear, and nobody is paid for it.
#[tokio::test(start_paused = true)]
async fn a_price_that_an_ear_wrote_in_two_pieces_is_a_question_and_costs_nothing() {
    let mut wrong = Vec::new();
    for (lang, pieces, whole, [unsure, unsure_whole]) in [
        ("en", ["The price is 5000 and 600 dirhams now.", "The price is 5000 and 600 now."], ["The price is 5,600 dirhams now.", "The price is 5,600 now."], ["600", "5,600"]),
        ("ar", ["السعر 5000 و600 درهم الآن.", "السعر 5000 و600 الآن."], ["السعر 5,600 درهم الآن.", "السعر 5,600 الآن."], ["و600", "5,600"]),
        ("ur", ["قیمت 5000 اور 600 درہم ہے۔", "قیمت 5000 اور 600 ہے۔"], ["قیمت 5,600 درہم ہے۔", "قیمت 5,600 ہے۔"], ["600", "5,600"]),
        ("en", ["It is 200 and 50 thousand dirhams now.", "It is 200 and 50 thousand now."], ["It is 250,000 dirhams now.", "It is 250,000 now."], ["50", "250,000"]),
        ("ar", ["السعر 200 و50 ألف درهم الآن.", "السعر 200 و50 ألف الآن."], ["السعر 250,000 درهم الآن.", "السعر 250,000 الآن."], ["و50", "250,000"]),
        ("ur", ["قیمت 200 اور 50 ہزار درہم ہے۔", "قیمت 200 اور 50 ہزار ہے۔"], ["قیمت 250,000 درہم ہے۔", "قیمت 250,000 ہے۔"], ["50", "250,000"]),
        ("ar", ["السعر 8 و40,000 درهم الآن.", "السعر 8 و40,000 الآن."], ["السعر 48,000 درهم الآن.", "السعر 48,000 الآن."], ["و40,000", "48,000"]),
    ] {
        for in_two in pieces {
            for in_one in whole {
                for (one, unsure, two) in [(in_two, unsure, in_one), (in_one, unsure_whole, in_two)] {
                    for (unsure, sound, late) in ways(unsure) {
                        let end = the_end(lang, (one, unsure, sound), two, in_one, late).await;
                        let texts = end.texts();
                        let is_asked = end.states == ["ask"] && texts.len() == 2 && texts.iter().filter(|text| in_two.contains(**text)).count() == 1;
                        if !is_asked || end.was_clear || end.more != 0 {
                            wrong.push(format!("{one} / {two}, {sound:?}, late {late}: {:?} {texts:?} {} more", end.states, end.more));
                        }
                    }
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// What a third engine cannot help with stays a question or stays not checked. It is never clear.
#[tokio::test(start_paused = true)]
async fn a_price_written_in_two_ways_is_never_clear_when_nobody_can_say_which() {
    let (bare, coin) = ("The rent is 4000 now.", "The rent is 4000 riyals now.");
    let pieces = "The price is 200 and 50 dirhams.";
    for (one, unsure, two, third, asked) in [
        // A bare 4000 fits the riyals and the dollars, so it is a vote for none of them.
        (bare, "4000", coin, says(700, "The rent is 4000 dollars now."), 2),
        (coin, "4000", bare, says(700, "The rent is 4000 dollars now."), 2),
        // One price or two? Whoever hears it once more does not know it either.
        (pieces, "50", pieces, says(700, "The price is 250 dirhams."), 1),
        (pieces, "50", pieces, says(700, pieces), 1),
    ] {
        let relay = relay();
        relay.stage.does("mai-2.5", says(600, two));
        for other in ["groq-whisper", "gpt-transcribe"] {
            relay.stage.does(other, third);
        }
        let mut app = App::new(&relay, AGAIN).await;
        app.line(one, "en", unsure).await;
        app.pass(10_000).await;
        let states = names(&app);
        assert!(!states.contains(&"clear".to_owned()), "{one} / {two}: {states:?}");
        assert_eq!(relay.stage.who().len(), asked, "{one} / {two}: {states:?}");
    }
}

/// When nobody answers the check, two ears are not enough any more: one of them was not sure, and nobody confirmed it. A number in two pieces is
/// a question without a check. Without the right to listen again nobody is asked, and everything ends as it always did.
#[tokio::test(start_paused = true)]
async fn a_check_that_nobody_answers_is_never_clear_and_without_the_right_all_is_as_before() {
    for late in [false, true] {
        for (rights, asked, plain, pieces) in [
            (AGAIN, None, "not_checked", "ask"),
            (EAR2, Some(if late { 2 } else { 1 }), "clear", "clear"),
        ] {
            for (one, unsure, two, wanted) in [
                ("The rent is 4000 riyals now.", "4000", "The rent is 4000 riyals now.", plain),
                ("The rent is 4000 now.", "4000", "The rent is 4000 riyals now.", plain),
                ("The rent is 4000 riyals now.", "4000", "The rent is 4000 now.", plain),
                ("The price is 5000 and 600 dirhams.", "600", "The price is 5,600 dirhams.", pieces),
            ] {
                let relay = relay();
                relay
                    .stage
                    .does("mai-2.5", says(if late { 1_400 } else { 600 }, two));
                for other in ["groq-whisper", "gpt-transcribe"] {
                    relay.stage.does(other, fails(300, EngineError::Network));
                }
                let mut app = App::new(&relay, rights).await;
                app.line(one, "en", unsure).await;
                app.pass(10_000).await;
                let who = relay.stage.who().len();
                assert!(asked.is_none_or(|asked| asked == who), "{one}: {who}");
                let states = names(&app);
                assert_eq!(states.last().unwrap(), wanted, "late {late}, {rights:?}, {one}: {states:?}");
                assert_eq!(states.contains(&"clear".to_owned()), wanted == "clear", "late {late}, {rights:?}, {one}: {states:?}");
            }
        }
    }
}

/// The check still runs when the time of the fact is over, or the connection breaks in the middle of it. Nobody has confirmed the price, so it is
/// not checked and not clear, and an answer that comes later changes nothing.
#[tokio::test(start_paused = true)]
async fn a_check_that_still_runs_at_the_end_of_its_time_makes_nothing_clear() {
    for (lang, line) in [("en", "The rent is 4000 riyals now."), ("ar", "الإيجار 4000 ريال الآن."), ("ur", "کرایہ اب 4000 ریال ہے۔")] {
        for (unsure, sound, late) in ways("4000") {
            for breaks in [false, true] {
                let relay = relay();
                relay.stage.does("mai-2.5", says(if late { 1_400 } else { 600 }, line));
                let nobody = fails(0, EngineError::BadAnswer);
                for other in ["groq-whisper", "gpt-transcribe"] {
                    let never = says(if breaks { 3_000 } else { 60_000 }, line);
                    relay.stage.does_first(other, &if late { vec![nobody, never, never] } else { vec![never, never] });
                }
                let mut app = App::new(&relay, AGAIN).await;
                app.sound = sound;
                app.line(line, lang, unsure).await;
                app.pass(2_600).await;
                assert_eq!(names(&app).last().unwrap(), "held", "{line}, late {late}");
                if breaks {
                    // Nothing comes from the relay any more, and the app's own time goes on.
                    app.stands_still(200).await;
                    for _ in 0..20 {
                        tokio::time::sleep(std::time::Duration::from_millis(500)).await;
                        let out = app.keeper.tick(app.now());
                        app.give(out).await;
                    }
                } else {
                    app.pass(10_000).await;
                }
                let states = names(&app);
                assert_eq!(states.last().unwrap(), "not_checked", "{line}, {sound:?}, late {late}, breaks {breaks}: {states:?}");
                assert!(!states.contains(&"clear".to_owned()), "{line}, {sound:?}, late {late}, breaks {breaks}: {states:?}");
            }
        }
    }
}

/// So many listens run that there is no room for one more. A number in two pieces needs none: it is a question all the same.
#[tokio::test(start_paused = true)]
async fn a_price_in_two_pieces_is_a_question_also_without_room_for_a_check() {
    let relay = relay_with(|config| config.again.loops_per_call = 0);
    relay.stage.does("mai-2.5", says(600, "The price is 5,600 dirhams."));
    let mut app = App::new(&relay, AGAIN).await;
    app.line("The price is 5000 and 600 dirhams.", "en", "600").await;
    app.pass(10_000).await;
    let states = names(&app);
    assert_eq!(states.last().unwrap(), "ask", "{states:?}");
    assert!(!states.contains(&"clear".to_owned()), "{states:?}");
}

/// How a line with one or more numbers went: its facts at the end, whether one of them was ever in doubt or clear on the way, and how many
/// clips were paid after those of ear 2.
struct End {
    states: Vec<String>,
    was_red: bool,
    was_clear: bool,
    more: usize,
    line: Value,
}

impl End {
    fn last(&self) -> &Value {
        self.line["facts"].as_array().unwrap().last().unwrap()
    }

    fn texts(&self) -> Vec<&str> {
        let readings = self.last()["readings"].as_array().unwrap();
        readings.iter().map(|one| one["text"].as_str().unwrap()).collect()
    }
}

/// A line goes the whole way. `sound` or `unsure`: why a third engine listens.
async fn the_end(
    lang: &str,
    (one, unsure, sound): (&'static str, &str, Option<&'static str>),
    two: &'static str,
    third: &'static str,
    late: bool,
) -> End {
    the_end_with(lang, (one, unsure, sound), two, [third, third], late).await
}

/// The same with two third engines that do not write the same.
async fn the_end_with(
    lang: &str,
    (one, unsure, sound): (&'static str, &str, Option<&'static str>),
    two: &'static str,
    thirds: [&'static str; 2],
    late: bool,
) -> End {
    let relay = relay();
    relay
        .stage
        .does("mai-2.5", says(if late { 1_400 } else { 600 }, two));
    let nobody = fails(0, EngineError::BadAnswer);
    for (other, third) in ["groq-whisper", "gpt-transcribe"].into_iter().zip(thirds) {
        let then = says(700, third);
        let does = if late { vec![nobody, then, then] } else { vec![then] };
        relay.stage.does_first(other, &does);
    }
    let mut app = App::new(&relay, AGAIN).await;
    app.sound = sound;
    app.line(one, lang, unsure).await;
    app.pass(10_000).await;
    let line = app.now_shown().clone();
    let facts = line["facts"].as_array().unwrap();
    let states = facts.iter().map(|fact| fact["state"].as_str().unwrap().to_owned()).collect();
    // The last fact is the price that this is about.
    let of_all = || app.seen.iter().filter_map(|(_, message)| message.pointer("/data/line/facts")?.as_array());
    let was_red = of_all().flatten().any(|fact| fact["state"] == "checking");
    let was_clear = of_all().filter_map(|facts| facts.last()).any(|fact| fact["state"] == "clear");
    let more = relay.stage.who().len() - if late { 2 } else { 1 };
    End { states, was_red, was_clear, more, line }
}

/// The states of the facts of such a line at the end, and whether one of them was in doubt on the way.
async fn after_the_check(
    lang: &str,
    ear1: (&'static str, &str, Option<&'static str>),
    two: &'static str,
    third: &'static str,
    late: bool,
) -> (Vec<String>, bool, Value) {
    let end = the_end(lang, ear1, two, third, late).await;
    (end.states, end.was_red, end.line)
}

/// In time and late, with a word that ear 1 was not sure of and with a sound that nobody could hear well.
fn ways(unsure: &str) -> [(&str, Option<&'static str>, bool); 4] {
    [(unsure, None, false), (unsure, None, true), ("", Some("quiet"), false), ("", Some("quiet"), true)]
}

/// "4000 pieces, 4000 riyals": two numbers with one value in one line. Nobody can say for sure which of them a third engine means, so none of
/// them is clear, and none gets a number of the other one.
#[tokio::test(start_paused = true)]
async fn of_two_equal_numbers_none_is_clear() {
    let mut wrong = Vec::new();
    for (lang, short, long, unsure, price, pieces) in [
        (
            "en",
            "We need 4000 pieces, 4000 riyals for all of them.",
            "So as I said, we need 4000 pieces, 4000 riyals for all of them.",
            "4000",
            "So as I said, we need 4000 pieces, 6000 riyals for all of them.",
            "So as I said, we need 6000 pieces, 4000 riyals for all of them.",
        ),
        (
            "en",
            "20 for 20 riyals now.",
            "Okay so 20 for 20 riyals now.",
            "20",
            "Okay so 20 for 60 riyals now.",
            "Okay so 60 for 20 riyals now.",
        ),
        (
            "en",
            "We take 5 boxes for 5 riyals each.",
            "Well then I think we take 5 boxes for 5 riyals each.",
            "5",
            "Well then I think we take 5 boxes for 9 riyals each.",
            "Well then I think we take 9 boxes for 5 riyals each.",
        ),
        (
            "ar",
            "نحتاج 4000 قطعة مقابل 4000 ريال الآن.",
            "طيب مثل ما قلت لك نحتاج 4000 قطعة مقابل 4000 ريال الآن.",
            "4000",
            "طيب مثل ما قلت لك نحتاج 4000 قطعة مقابل 6000 ريال الآن.",
            "طيب مثل ما قلت لك نحتاج 6000 قطعة مقابل 4000 ريال الآن.",
        ),
        (
            "ur",
            "4000 عدد کے 4000 ریال ہیں۔",
            "اچھا تو پھر جیسا میں نے کہا 4000 عدد کے 4000 ریال ہیں۔",
            "4000",
            "اچھا تو پھر جیسا میں نے کہا 4000 عدد کے 6000 ریال ہیں۔",
            "اچھا تو پھر جیسا میں نے کہا 6000 عدد کے 4000 ریال ہیں۔",
        ),
    ] {
        for (one, two) in [(short, long), (long, short)] {
            for third in [price, pieces, long] {
                for (unsure, sound, late) in ways(unsure) {
                    let end = the_end(lang, (one, unsure, sound), two, third, late).await;
                    // Behind the two numbers of "5 boxes for 5 riyals each" stands the "each".
                    let is_open = end.states[..2] == ["not_checked", "not_checked"];
                    let is_alone = end.line["facts"].as_array().unwrap()[..2].iter().all(|fact| fact["readings"].as_array().unwrap().len() == 1);
                    if !is_open || !is_alone || !end.was_red {
                        wrong.push(format!("{one} / {two} / {third}, {sound:?}, late {late}: {}", end.line));
                    }
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// "8 و40,000" is 48,000 as an engine writes it. The question says 40,000 and 48,000, each as one plain number: whoever reads the two pieces on a button
/// reads 48,000, and it would store 40,000.
#[tokio::test(start_paused = true)]
async fn no_button_shows_two_pieces_and_stores_the_last_one() {
    for (one, unsure, two) in [
        ("السعر 8 و40,000 درهم الآن.", "و40,000", "السعر 48 ألف درهم الآن."),
        ("السعر 48,000 درهم الآن.", "48,000", "السعر 8 و40,000 درهم الآن."),
    ] {
        for (unsure, sound, late) in ways(unsure) {
            let end = the_end("ar", (one, unsure, sound), two, "السعر 8 و40,000 درهم الآن.", late).await;
            let mut texts = end.texts();
            texts.sort_unstable();
            assert_eq!(texts, ["40,000 درهم", "48,000 درهم"], "{one} / {two}, {sound:?}, late {late}: {}", end.line);
            assert!(!end.was_clear && end.states == ["ask"], "{one} / {two}, {sound:?}, late {late}: {:?}", end.states);
        }
    }
}

/// A third engine writes "OK" for an "Okay" and "إيه" for an "إي": its reading says which answer that is in this line, and never its own words as a
/// value. The same answer is no question.
#[tokio::test(start_paused = true)]
async fn an_answer_that_is_heard_again_is_a_yes_a_no_or_not_yet() {
    for (lang, one, unsure, two, third, is_same) in [
        (
            "en",
            "Okay, 650 dollars. But you deliver the day after tomorrow or we forget it?",
            "Okay,",
            "Okay, 650 dollars. But you deliver the day after tomorrow or we forget it?",
            "OK, 650 dollars. But you deliver the day after tomorrow or we forget it?",
            true,
        ),
        (
            "en",
            "Okay. 650 dollars. But you deliver the day after tomorrow or we forget it?",
            "Okay.",
            "OK, 650 dollars. But you deliver the day after tomorrow or we forget it?",
            "Okay, $650. But you deliver the day after tomorrow or we forget it?",
            false,
        ),
        (
            "ar",
            "إي سمعتك. الساعة 2 ونص، بس دزلي موقع القاعة.",
            "إي",
            "إيه سمحتك. الساعة 2 ونص، بس دزلي موقع القاعة.",
            "إيه. الساعة 2 ونص، بس دزلي موقع القاعة.",
            false,
        ),
    ] {
        for (unsure, sound, late) in ways(unsure) {
            let end = the_end(lang, (one, unsure, sound), two, third, late).await;
            let facts = end.line["facts"].as_array().unwrap();
            for fact in facts.iter().filter(|fact| fact["kind"] == "yesno") {
                let readings = fact["readings"].as_array().unwrap();
                let is_answer = |one: &Value| one.get("value").is_none_or(|value| value.is_null() || ["yes", "no", "not yet"].iter().any(|answer| value == answer));
                let is_right = readings.iter().all(is_answer) && (!is_same || readings.len() == 1 && fact["state"] != "ask");
                assert!(is_right, "{one} / {two} / {third}, {sound:?}, late {late}: {fact}");
            }
        }
    }
}

/// "The old price was 5,600, now it is 5000 and 600 dirhams": the number in two pieces is the new price. It is a
/// question, whatever a third engine would say, and the old price does not get its words.
#[tokio::test(start_paused = true)]
async fn a_price_in_two_pieces_beside_the_same_old_price_is_not_taken_for_it() {
    let mut wrong = Vec::new();
    for (lang, (pieces, unsure), whole, other, other_pieces) in [
        (
            "en",
            ("The old price was 5,600, now it is 5000 and 600 dirhams.", "600"),
            "The old price was 5,600, now it is 5,600 dirhams.",
            "The old price was 5,600, now it is 5,900 dirhams.",
            "The old price was 5,600, now it is 5000 and 900 dirhams.",
        ),
        (
            "ar",
            ("السعر القديم كان 5,600 والآن صار 5000 و600 درهم.", "و600"),
            "السعر القديم كان 5,600 والآن صار 5,600 درهم.",
            "السعر القديم كان 5,600 والآن صار 5,900 درهم.",
            "السعر القديم كان 5,600 والآن صار 5000 و900 درهم.",
        ),
        (
            "ur",
            ("پرانی قیمت 5,600 تھی اور اب قیمت 5000 اور 600 درہم ہے۔", "600"),
            "پرانی قیمت 5,600 تھی اور اب قیمت 5,600 درہم ہے۔",
            "پرانی قیمت 5,600 تھی اور اب قیمت 5,900 درہم ہے۔",
            "پرانی قیمت 5,600 تھی اور اب قیمت 5000 اور 900 درہم ہے۔",
        ),
    ] {
        for (one, unsure, two) in [(pieces, unsure, whole), (whole, "5,600", pieces)] {
            for third in [whole, other, other_pieces] {
                for (unsure, sound, late) in ways(unsure) {
                    let end = the_end(lang, (one, unsure, sound), two, third, late).await;
                    let texts = end.texts();
                    let is_question = end.states[1] == "ask" && texts.iter().any(|text| pieces.contains(text) && text.starts_with("5000"));
                    // The old price has its own words and no others.
                    let old = end.line["facts"][0]["readings"].as_array().unwrap();
                    if end.states.len() != 2 || !is_question || end.was_clear || end.more != 0 || old.len() != 1 {
                        wrong.push(format!("{one} / {two} / {third}, {sound:?}, late {late}, {} more: {}", end.more, end.line));
                    }
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// The third engine writes the number in two pieces. The same price is no yes and no other price: nobody sees a red line, and it is not
/// checked. Another price makes the line red. No number is ever put together from what it wrote.
#[tokio::test(start_paused = true)]
async fn a_third_engine_that_writes_two_pieces_confirms_nothing_and_makes_no_number() {
    let mut wrong = Vec::new();
    for (lang, line, unsure, same, other) in [
        ("en", "The price is 5,600 dirhams now.", "5,600", "The price is 5000 and 600 dirhams now.", "The price is 5000 and 900 dirhams now."),
        ("ar", "السعر 5,600 درهم الآن.", "5,600", "السعر 5000 و600 درهم الآن.", "السعر 5000 و900 درهم الآن."),
        ("ur", "قیمت 5,600 درہم ہے۔", "5,600", "قیمت 5000 اور 600 درہم ہے۔", "قیمت 5000 اور 900 درہم ہے۔"),
        ("en", "The price is 250 thousand riyals now.", "250", "The price is 200 and 50 thousand riyals now.", "The price is 200 and 15 thousand riyals now."),
        ("ar", "السعر 250,000 ريال الآن.", "250,000", "السعر 200 و50 ألف ريال الآن.", "السعر 200 و15 ألف ريال الآن."),
        ("ur", "قیمت 250,000 روپے ہے۔", "250,000", "قیمت 200 اور 50 ہزار روپے ہے۔", "قیمت 200 اور 15 ہزار روپے ہے۔"),
    ] {
        for (third, is_red) in [(same, false), (other, true)] {
            for (unsure, sound, late) in ways(unsure) {
                let end = the_end(lang, (line, unsure, sound), line, third, late).await;
                let is_line = end.line["shown"]["text"] == line && end.texts().len() == 1;
                if end.states != ["not_checked"] || end.was_red != is_red || end.was_clear || !is_line {
                    wrong.push(format!("{line} / {third}, {sound:?}, late {late}, red {}: {}", end.was_red, end.line));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// "250 thousand" and "260 thousand" are in doubt, and everybody who hears it again, the judge too, says "200 and 15 thousand". That was once
/// 215 million riyals, clear by three ears. It stays the question of the two ears.
#[tokio::test(start_paused = true)]
async fn a_doubt_never_ends_with_a_number_put_together_from_two_pieces() {
    for (lang, one, two, again) in [
        ("en", "The price is 250 thousand riyals now.", "The price is 260 thousand riyals now.", "The price is 200 and 15 thousand riyals now."),
        ("en", "The price is 250 thousand riyals now.", "The price is 215 thousand riyals now.", "The price is 200 and 15 thousand riyals now."),
        ("ar", "السعر 250 ألف ريال الآن.", "السعر 260 ألف ريال الآن.", "السعر 200 و15 ألف ريال الآن."),
        ("ur", "قیمت 250 ہزار روپے ہے۔", "قیمت 260 ہزار روپے ہے۔", "قیمت 200 اور 15 ہزار روپے ہے۔"),
    ] {
        for judge in ["250", "215", "260"] {
            for late in [false, true] {
                let relay = relay();
                let first = says(if late { 1_400 } else { 600 }, two);
                relay.stage.does_first("mai-2.5", &[first, says(700, again)]);
                let nobody = fails(0, EngineError::BadAnswer);
                for other in ["groq-whisper", "gpt-transcribe"] {
                    let then = says(700, again);
                    relay.stage.does_first(other, &if late { vec![nobody, then, then] } else { vec![then, then] });
                }
                relay.stage.judge_says(500, Says::Reading(judge));
                let mut app = App::new(&relay, AGAIN).await;
                app.line(one, lang, "").await;
                app.pass(10_000).await;
                let line = app.now_shown();
                let fact = &line["facts"][0];
                let values: Vec<f64> = fact["readings"].as_array().unwrap().iter().filter_map(|one| one["value"].as_f64()).collect();
                assert!(values.iter().all(|value| [215e3, 250e3, 260e3].contains(value)), "{judge}, late {late}: {line}");
                assert_eq!(values.len(), 2, "{judge}, late {late}: {line}");
            }
        }
    }
}

/// Both ears said the same plain price, and the third one says it too, with other words around it or in another form. That is no reason for a red
/// line.
#[tokio::test(start_paused = true)]
async fn a_right_price_does_not_turn_red_for_nothing() {
    let mut wrong = Vec::new();
    for (lang, one, unsure, two, third) in [
        ("en", "There is 1 thing left.", "1", "There is one thing left.", "There is one thing left."),
        ("en", "There is one thing left.", "one", "There is 1 thing left.", "There is 1 thing left."),
        ("ar", "باقي 1 شيء فقط.", "1", "باقي شيء واحد فقط.", "باقي شيء واحد فقط."),
        ("ur", "صرف 1 چیز باقی ہے۔", "1", "صرف ایک چیز باقی ہے۔", "صرف ایک چیز باقی ہے۔"),
        ("en", "The price is 5,600 dirham now.", "5,600", "The price is 5,600 dirhams now.", "The price is 5,600 dirham now."),
        ("ar", "السعر 5,600 درهم الآن.", "5,600", "السعر 5,600 درهما الآن.", "السعر 5,600 درهما الآن."),
        ("ur", "قیمت 5,600 روپیہ ہے۔", "5,600", "قیمت 5,600 روپے ہے۔", "قیمت 5,600 روپے ہے۔"),
    ] {
        for (unsure, sound, late) in ways(unsure) {
            let end = the_end(lang, (one, unsure, sound), two, third, late).await;
            // For "1" beside "one" the app's record may count one ear only: grey then, and never red.
            let is_small = one.contains(" 1 ") || two.contains(" 1 ");
            if end.was_red || end.states.iter().any(|state| state != "clear" && !(is_small && state == "not_checked")) {
                wrong.push(format!("{one} / {two} / {third}, {sound:?}, late {late}, red {}: {}", end.was_red, end.line));
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// The coin in another form ("dirham", "dirhams") is the same coin, and the question about another price says it as the third engine wrote it.
#[tokio::test(start_paused = true)]
async fn the_question_says_the_coin_as_it_was_written() {
    for (lang, one, two, third, wanted) in [
        ("en", "The price is 5,600 dirham now.", "The price is 5,600 dirhams now.", "The price is 5,900 dirhams now.", ["5,600 dirham", "5,900 dirhams"]),
        ("en", "The price is 5,600 dirhams now.", "The price is 5,600 dirham now.", "The price is 5,900 dirham now.", ["5,600 dirhams", "5,900 dirham"]),
        ("ar", "السعر 5,600 درهم الآن.", "السعر 5,600 درهما الآن.", "السعر 5,900 درهما الآن.", ["5,600 درهم", "5,900 درهما"]),
        ("ar", "السعر 5,600 درهما الآن.", "السعر 5,600 درهم الآن.", "السعر 5,900 درهم الآن.", ["5,600 درهما", "5,900 درهم"]),
        ("ur", "قیمت 5,600 روپے ہے۔", "قیمت 5,600 روپیہ ہے۔", "قیمت 5,900 روپیہ ہے۔", ["5,600 روپے", "5,900 روپیہ"]),
        ("ur", "قیمت 5,600 روپیہ ہے۔", "قیمت 5,600 روپے ہے۔", "قیمت 5,900 روپے ہے۔", ["5,600 روپیہ", "5,900 روپے"]),
    ] {
        for (unsure, sound, late) in ways("5,600") {
            let end = the_end(lang, (one, unsure, sound), two, third, late).await;
            assert_eq!((end.states[0].as_str(), end.texts()), ("ask", wanted.to_vec()), "{sound:?}, late {late}: {}", end.line);
        }
    }
}

/// The question has the words that each of them wrote: never two coins behind one number, and also for a number without a coin or in Arabic
/// digits.
#[tokio::test(start_paused = true)]
async fn the_question_about_a_price_in_two_pieces_has_the_words_of_each_ear() {
    for (lang, one, two, third, wanted) in [
        (
            "en",
            "The price is 5000 and 600 dirhams now.",
            "The price is 5,600 now.",
            "The price is 5,600 dollars now.",
            ["5,600 dirhams", "5000 and 600 dirhams"],
        ),
        (
            "en",
            "The price is 5000 and 600 now.",
            "The price is 5,600 now.",
            "The price is 5,900 now.",
            ["5,600", "5000 and 600"],
        ),
        (
            "ar",
            "السعر ٥٠٠٠ و٦٠٠ درهم الآن.",
            "السعر ٥٦٠٠ درهم الآن.",
            "السعر ٥٩٠٠ درهم الآن.",
            ["5,600 درهم", "٥٠٠٠ و٦٠٠ درهم"],
        ),
        (
            "en",
            "The price is 5,600 dirhams now.",
            "The price is 5000 and 600 dirhams now.",
            "The price is 5,600 dirhams now.",
            ["5,600 dirhams", "5000 and 600 dirhams"],
        ),
        (
            "en",
            "The price is 5,600.",
            "The price is 5000 and 600.",
            "The price is 5,600.",
            ["5,600", "5000 and 600"],
        ),
    ] {
        for late in [false, true] {
            let ear1 = (one, "", Some("quiet"));
            let (states, _, line) = after_the_check(lang, ear1, two, third, late).await;
            let readings = line["facts"][0]["readings"].as_array().unwrap();
            let texts: Vec<&str> = readings.iter().map(|one| one["text"].as_str().unwrap()).collect();
            assert_eq!((states[0].as_str(), texts), ("ask", wanted.to_vec()), "late {late}: {line}");
        }
    }
}

/// "5000 and 900" of the third engine may be two numbers or one, whatever the two ears heard. It has no vote, and the line is red and never clear.
#[tokio::test(start_paused = true)]
async fn two_numbers_of_a_third_engine_are_no_vote() {
    let two_facts = "The rent is 5000, the fee is 600 dirhams.";
    let price = "The price is 5,600 dirhams now.";
    for (line, unsure, third, wanted, readings) in [
        (two_facts, "600", "The rent is 5000 and 900 dirhams.", "not_checked", vec![600]),
        (price, "5,600", "The price is 7,000, no, 5000 and 900 dirhams now.", "not_checked", vec![5_600]),
        (price, "5,600", "The price is 7,000 or 5000 and 900 dirhams now.", "not_checked", vec![5_600]),
        (
            "So for the whole shop the price is 5,600 dirhams now as we said.",
            "5,600",
            "So for the whole shop the price is 7,000, 5000 and 900 dirhams now as we said.",
            "not_checked",
            vec![5_600],
        ),
        (price, "5,600", "The price is 5000 and 900 dirhams, 7,000 dirhams now.", "not_checked", vec![5_600]),
    ] {
        for late in [false, true] {
            let end = the_end("en", (line, unsure, None), line, third, late).await;
            assert_eq!((end.states.last().unwrap().as_str(), end.was_red, end.was_clear), (wanted, true, false), "late {late}: {}", end.line);
            let values = end.last()["readings"].as_array().unwrap().iter().map(|one| one["value"].clone());
            assert_eq!(values.collect::<Vec<_>>(), readings, "late {late}: {}", end.line);
        }
    }
    // Also when the next engine hears what the ears wrote.
    for (lang, line, unsure, third) in [
        ("en", two_facts, "600", "The rent is 5000 and 900 dirhams."),
        ("en", price, "5,600", "The price is 7,000 or 5000 and 900 dirhams now."),
        ("en", "The price is 5000 riyals.", "5000", "The price is 6000 and 900 riyals."),
        ("en", "The rent is 4000 riyals now.", "4000", "The rent is 5000, sorry, 7000 riyals now."),
        ("ar", "السعر 5000 ريال.", "5000", "السعر 6000 و900 ريال."),
        ("ur", "قیمت 5000 روپے ہے۔", "5000", "قیمت 6000 اور 900 روپے ہے۔"),
    ] {
        for (unsure, sound, late) in ways(unsure) {
            let end = the_end_with(lang, (line, unsure, sound), line, [third, line], late).await;
            assert_eq!((end.states.last().unwrap().as_str(), end.was_red, end.was_clear), ("not_checked", true, false), "{third}, {sound:?}, late {late}: {}", end.line);
        }
    }
}

/// Ear 1 wrote one number where ear 2 has the same one for the pieces and for the price. Which of the two it is nobody can say, so it is not
/// clear. Somebody who says a price two times makes nobody unsure.
#[tokio::test(start_paused = true)]
async fn a_price_without_its_place_in_the_other_ear_is_never_clear() {
    for (lang, one, two, wanted) in [
        ("en", "It is four thousand, four thousand now.", "It is 4000 pieces 4000 riyals now.", "not_checked"),
        ("ar", "يعني أربعة آلاف، أربعة آلاف الآن.", "يعني 4000 قطعة 4000 ريال الآن.", "not_checked"),
        ("ur", "یعنی چار ہزار، چار ہزار ہیں۔", "یعنی 4000 عدد 4000 ریال ہیں۔", "not_checked"),
        ("en", "It is four thousand, four thousand now.", "It is 4,000, 4,000 riyals now.", "clear"),
        ("ar", "أربعة آلاف، أربعة آلاف ريال الآن.", "4000، 4000 ريال الآن.", "clear"),
        ("ur", "اب چار ہزار، چار ہزار ریال ہیں۔", "اب 4000، 4000 ریال ہیں۔", "clear"),
    ] {
        for late in [false, true] {
            let ear1 = (one, "", Some("quiet"));
            let (states, was_red, line) = after_the_check(lang, ear1, two, two, late).await;
            assert_eq!(states, [wanted], "late {late}: {line}");
            assert_eq!(was_red, wanted != "clear", "late {late}: {line}");
        }
    }
}

/// The third engine heard words, and nobody can say which of them is the price. That is no yes: the two ears that agree are not enough when
/// one of them was not sure, so the line is red and then not checked.
#[tokio::test(start_paused = true)]
async fn an_answer_that_nobody_can_place_makes_no_price_clear() {
    for (lang, line, unsure, third) in [
        (
            "en",
            "The rent is 4000 riyals now.",
            "4000",
            "The rent is 5000, sorry, 7000 riyals now.",
        ),
        (
            "ar",
            "الإيجار 4000 ريال الآن.",
            "4000",
            "الإيجار 5000 لا عفوا 7000 ريال الآن.",
        ),
        (
            "ur",
            "کرایہ اب 4000 ریال ہے۔",
            "4000",
            "کرایہ اب 5000 نہیں معاف کیجیے 7000 ریال ہے۔",
        ),
    ] {
        for (sound, unsure) in [(None, unsure), (Some("quiet"), "")] {
            for late in [false, true] {
                let ear1 = (line, unsure, sound);
                let (states, was_red, line) = after_the_check(lang, ear1, line, third, late).await;
                assert_eq!((states[0].as_str(), was_red), ("not_checked", true), "{sound:?}, late {late}: {line}");
            }
        }
    }
}

/// The same value stands in the line two times. Nobody can say for sure which one a third engine means, so it is not asked, and none is clear.
#[tokio::test(start_paused = true)]
async fn for_two_prices_with_one_value_nobody_is_asked() {
    let (one, two) = (
        "We make 4000 pieces and the rent is 4000 now.",
        "We make 4000 pieces and the rent is 4000 riyals now.",
    );
    for (one, two, third) in [
        (one, two, "We make 4000 pieces and the rent is 6000 riyals now."),
        (two, one, "We make 4000 pieces and the rent is 6000 riyals now."),
        (one, two, "We make 6000 pieces and the rent is 4000 riyals now."),
        (two, one, "We make 6000 pieces and the rent is 4000 riyals now."),
    ] {
        // The coin stands on the screen in one of these two, and in the other one it does not.
        for (sound, unsure) in [(Some("quiet"), ""), (None, "4000")] {
            let relay = relay();
            relay.stage.does("mai-2.5", says(600, two));
            for other in ["groq-whisper", "gpt-transcribe"] {
                relay.stage.does(other, says(700, third));
            }
            let mut app = App::new(&relay, AGAIN).await;
            app.sound = sound;
            app.line(one, "en", unsure).await;
            app.pass(10_000).await;
            let line = app.now_shown();
            let facts = line["facts"].as_array().unwrap();
            let states: Vec<&Value> = facts.iter().map(|fact| &fact["state"]).collect();
            assert_eq!(relay.stage.who(), ["mai-2.5"], "nobody is paid for it");
            assert_eq!(states, ["not_checked", "not_checked"], "{one} / {two} / {third}, {sound:?}: {line}");
        }
    }
}

/// 24 long lines with a price that both ears heard well. Ear 2 hears each of them once, and nobody else is paid for it. Only a coin that
/// one ear did not write needs a third one (the shared rules hold such a price), and that is one clip for each of these lines.
#[tokio::test(start_paused = true)]
async fn long_lines_that_both_ears_heard_well_cost_nothing_more() {
    let en = |price: &str| {
        format!("So as we said last week in the office, the rent for the first shop is {price} now, and everything else in the contract stays as it is.")
    };
    let ar = |price: &str| {
        format!("مثل ما قلنا في المكتب الأسبوع الماضي الإيجار {price} الآن وكل شيء آخر في العقد يبقى كما هو.")
    };
    let ur = |price: &str| {
        format!("جیسا کہ ہم نے پچھلے ہفتے دفتر میں کہا تھا دکان کا کرایہ اب {price} ہے اور معاہدے میں باقی سب کچھ ویسا ہی ہے۔")
    };
    let mut lines = Vec::new();
    for (lang, one, two, more) in [
        ("en", en("4000 riyals"), en("4000 riyals"), 0),
        ("en", en("5000 and 600 dirhams"), en("5,600 dirhams"), 0),
        ("en", en("4000"), en("4000"), 0),
        ("en", en("4000"), en("4000 riyals"), 1),
        ("ar", ar("4000 ريال"), ar("4000 ريال"), 0),
        ("ar", ar("5000 و600 درهم"), ar("5,600 درهم"), 0),
        ("ar", ar("4000"), ar("4000"), 0),
        ("ar", ar("4000"), ar("4000 ريال"), 1),
        ("ur", ur("4000 ریال"), ur("4000 ریال"), 0),
        ("ur", ur("5000 اور 600 درہم"), ur("5,600 درہم"), 0),
        ("ur", ur("4000"), ur("4000"), 0),
        ("ur", ur("4000"), ur("4000 ریال"), 1),
    ] {
        let (one, two): (&'static str, &'static str) = (one.leak(), two.leak());
        lines.extend([(lang, one, two, more), (lang, two, one, more)]);
    }
    assert_eq!(lines.len(), 24);
    let relay = relay();
    let mut app = App::new(&relay, AGAIN).await;
    for (lang, one, two, more) in lines {
        for engine in ["mai-2.5", "groq-whisper"] {
            relay.stage.does(engine, says(600, two));
        }
        app.line(one, lang, "").await;
        app.pass(3_000).await;
        let who = relay.stage.who();
        assert_eq!(who.len(), 1 + more, "{one} / {two}: {who:?}");
        let line = app.now_shown();
        let facts = line["facts"].as_array().unwrap();
        assert!(facts.iter().all(|fact| fact["state"] == "clear"), "{line}");
    }
}

/// The answer of the second engine and the settled line pass each other on the way. The relay has the answer first, the app
/// has its settled line first, and the check begins all the same.
#[tokio::test(start_paused = true)]
async fn an_answer_that_meets_the_settled_line_on_its_way_starts_the_check_too() {
    let (bare, coin) = ("The rent is 4000 now.", "The rent is 4000 riyals now.");
    let (pieces, whole) = (
        "The price is 5000 and 600 dirhams.",
        "The price is 5,600 dirhams.",
    );
    for (one, unsure, two, third, wanted) in [
        (FOUR, "4000", FOUR, FOUR, "clear"),
        (FOUR, "4000", FOUR, SIX, "ask"),
        (bare, "4000", coin, coin, "clear"),
        (bare, "4000", coin, "The rent is 6000 riyals now.", "ask"),
        (pieces, "600", whole, whole, "ask"),
        (pieces, "600", whole, "The price is 5,900 dirhams.", "ask"),
    ] {
        let relay = relay();
        relay.stage.does("mai-2.5", says(600, two));
        relay.stage.does("groq-whisper", says(700, third));
        let mut app = App::new(&relay, AGAIN).await;
        app.line(one, "en", unsure).await;
        // The answer waits at the door, and the app does not look.
        tokio::time::sleep(std::time::Duration::from_millis(1_500)).await;
        let out = app.keeper.tick(app.now());
        app.give(out).await;
        assert_eq!(names(&app).last().unwrap(), "held");
        app.pass(8_500).await;
        let states = names(&app);
        assert_eq!(states.last().unwrap(), wanted, "{states:?}");
        // A number in two pieces is a question without a check.
        let who = relay.stage.who();
        match one == pieces {
            true => assert_eq!(who, ["mai-2.5"]),
            false => assert_eq!(who[..2], ["mai-2.5", "groq-whisper"]),
        }
        assert!(app.states()[1].0 < 4_500, "{:?}", app.states());
    }
}

#[tokio::test(start_paused = true)]
async fn arabic_and_urdu_go_the_same_way() {
    for (lang, one, two, value, third) in [
        (
            "ar",
            "نقدر نسلم خمسة وعشرين ألف قطعة",
            "نقدر نسلم خمسة وثلاثين ألف قطعة",
            25_000,
            "groq-whisper",
        ),
        (
            "ur",
            "ہم چار ہزار پیس دے سکتے ہیں",
            "ہم بارہ ہزار پیس دے سکتے ہیں",
            4_000,
            "groq-whisper",
        ),
    ] {
        let relay = relay();
        relay
            .stage
            .does_first("mai-2.5", &[says(600, two), says(700, one)]);
        relay.stage.does(third, says(900, one));
        let mut app = App::new(&relay, AGAIN).await;
        app.line(one, lang, "").await;
        app.pass(10_000).await;
        assert_eq!(names(&app).last().unwrap(), "clear", "{lang}");
        assert_eq!((shown(&app).as_str(), changes(&app)), (one, 0), "{lang}");
        assert_eq!(app.now_shown()["facts"][0]["value"], value, "{lang}");
    }
}

/// Every sort of fact is found again in what the engines write, whoever was right. `word`: what only the second text has.
#[tokio::test(start_paused = true)]
async fn every_sort_of_fact_is_found_again_and_the_right_words_stand_there() {
    let mut wrong = Vec::new();
    for (kind, one, two, word) in [
        (
            "percent",
            "I can pay forty percent first.",
            "I can pay eighty percent first.",
            "eighty",
        ),
        (
            "amount",
            "It costs 400 dollars for us.",
            "It costs 800 dollars for us.",
            "800",
        ),
        (
            "weekday",
            "We meet on Wednesday at the office.",
            "We meet on Friday at the office.",
            "Friday",
        ),
        (
            "month",
            "We can open in April if you like.",
            "We can open in October if you like.",
            "October",
        ),
        (
            "not",
            "We will deliver this week.",
            "We will not deliver this week.",
            "not",
        ),
        (
            "not",
            "We will not deliver this week.",
            "We will deliver this week.",
            "deliver",
        ),
    ] {
        for right in [one, two] {
            let relay = relay();
            relay
                .stage
                .does_first("mai-2.5", &[says(600, two), says(700, right)]);
            relay.stage.does("groq-whisper", says(900, right));
            relay
                .stage
                .judge_says(400, Says::Reading(if right == two { word } else { "?" }));
            let mut app = App::new(&relay, AGAIN).await;
            app.line(one, "en", "").await;
            app.pass(10_000).await;
            let line = app.now_shown();
            let facts = line["facts"].as_array().unwrap();
            let open: Vec<&Value> = facts
                .iter()
                .filter(|fact| fact["state"] != "clear" && fact["state"] != "not_checked")
                .collect();
            let text = right.replace("eighty percent", "80%");
            if !open.is_empty() || shown(&app) != text || changes(&app) != usize::from(right != one)
            {
                wrong.push(format!(
                    "{kind}, right: {right}: {} after {} changes, open: {open:?}",
                    shown(&app),
                    changes(&app)
                ));
            }
        }
    }
    assert!(wrong.is_empty(), "{wrong:#?}");
}

/// Gulf Arabic for "not" in a line that the engine calls English: the loop reads the line in one language and cannot find the word again.
/// Then nobody votes, and our user is asked, with both readings.
#[tokio::test(start_paused = true)]
async fn a_not_in_another_language_than_its_line_is_asked_and_never_voted_on() {
    let (with, without) = (
        "The breakfast مو included this week.",
        "The breakfast included this week.",
    );
    for (one, two) in [(with, without), (without, with)] {
        for right in [with, without] {
            let relay = relay();
            relay
                .stage
                .does_first("mai-2.5", &[says(600, two), says(700, right)]);
            relay.stage.does("groq-whisper", says(900, right));
            let mut app = App::new(&relay, AGAIN).await;
            app.line(one, "en", "").await;
            app.pass(10_000).await;
            let line = app.now_shown();
            let facts = line["facts"].as_array().unwrap();
            let [fact] = &facts[..] else {
                panic!("{one} / {two}: {facts:?}")
            };
            let ears: Vec<&Value> = fact["readings"].as_array().unwrap().iter().map(|reading| &reading["ears"]).collect();
            assert_eq!(fact["state"], "ask", "{one} / {two}, right: {right}: {fact}");
            assert_eq!(ears, [1, 1], "{one} / {two}, right: {right}: {fact}");
        }
    }
}

/// ولا is "or" and "and not", so the shared rules have no "not" there, and the line has another one. Whoever hears that one again has said
/// nothing about ولا.
#[tokio::test(start_paused = true)]
async fn another_not_of_the_line_is_no_answer_for_the_one_that_is_asked() {
    for (right, wrong, judged) in [
        ("ما نوافق على السعر وندفع مقدم.", "ما نوافق على السعر ولا ندفع مقدم.", "ما نوافق"),
        ("السعر مو ثابت والدفع كامل.", "السعر مو ثابت ولا الدفع كامل.", "مو"),
        ("ما نقدر اليوم ونرسل العقد بكرة.", "ما نقدر اليوم ولا نرسل العقد بكرة.", "ما نقدر"),
        ("ندفع مقدم وما نرسل.", "ولا ندفع مقدم وما نرسل.", "ما نرسل"),
    ] {
        for (one, two) in [(right, wrong), (wrong, right)] {
            for judge in [Some(judged), None] {
                let relay = relay();
                relay.stage.does_first("mai-2.5", &[says(600, two), says(700, right)]);
                for engine in ["groq-whisper", "scribe-v3", "gpt-transcribe"] {
                    relay.stage.does(engine, says(900, right));
                }
                if let Some(word) = judge {
                    relay.stage.judge_says(400, Says::Reading(word));
                }
                let mut app = App::new(&relay, AGAIN).await;
                app.line(one, "ar", "").await;
                app.pass(15_000).await;
                let line = app.now_shown();
                let facts = line["facts"].as_array().unwrap();
                let asked: Vec<&Value> = facts.iter().filter(|fact| fact["readings"].as_array().unwrap().iter().any(|reading| reading["text"].as_str().unwrap().contains("ولا"))).collect();
                let [fact] = asked[..] else {
                    panic!("{one} / {two}: {facts:?}")
                };
                let ears: Vec<&Value> = fact["readings"].as_array().unwrap().iter().map(|reading| &reading["ears"]).collect();
                assert_eq!((&fact["state"], &ears[..]), (&json!("ask"), &[&json!(1), &json!(1)][..]), "{one} / {two}: {fact}");
            }
        }
    }
}

/// The words of the "not" that is asked stand two times in what ear 2 wrote, once as a "not" that both ears heard. Nobody can say which of them
/// was found again, so nobody votes.
#[tokio::test(start_paused = true)]
async fn a_not_whose_words_stand_two_times_in_the_line_stays_a_question() {
    for (right, wrong, judged) in [
        ("نوافق، ولا ندفع اليوم وندفع بكرة.", "نوافق، ولا ندفع اليوم ولا ندفع بكرة.", "ولا ندفع"),
        ("السعر ثابت، ولا ندفع مقدم وندفع كامل.", "السعر ثابت، ولا ندفع مقدم ولا ندفع كامل.", "ولا ندفع"),
        ("طيب، ولا نرسل العقد اليوم ونرسل العقد بكرة.", "طيب، ولا نرسل العقد اليوم ولا نرسل العقد بكرة.", "ولا نرسل"),
        ("طيب، ولا نرسل العقد و ٥٠٠٠ درهم.", "طيب، ولا نرسل العقد ولا ٥٠٠٠ درهم.", "ولا"),
    ] {
        for (one, two) in [(right, wrong), (wrong, right)] {
            for judge in [Some(judged), None] {
                let relay = relay();
                relay.stage.does_first("mai-2.5", &[says(600, two), says(700, right)]);
                for engine in ["groq-whisper", "scribe-v3", "gpt-transcribe"] {
                    relay.stage.does(engine, says(900, right));
                }
                if let Some(word) = judge {
                    relay.stage.judge_says(400, Says::Reading(word));
                }
                let mut app = App::new(&relay, AGAIN).await;
                app.line(one, "ar", "").await;
                app.pass(15_000).await;
                let line = app.now_shown();
                let facts = line["facts"].as_array().unwrap();
                let asked: Vec<&Value> = facts.iter().filter(|fact| fact["readings"].as_array().unwrap().len() > 1).collect();
                assert!(!asked.is_empty(), "{one} / {two}: {line}");
                for fact in asked {
                    let ears: Vec<u64> = fact["readings"].as_array().unwrap().iter().map(|reading| reading["ears"].as_u64().unwrap()).collect();
                    assert_eq!(fact["state"], "ask", "{one} / {two}: {fact}");
                    if one == right {
                        assert_eq!(ears, [1, 1], "{one} / {two}: {fact}");
                    } else {
                        // Where ear 1 wrote them is known, so the judge may be asked about that place, and here it says the wrong ones too.
                        assert!(ears[0] <= 1 + u64::from(judge.is_some()), "{one} / {two}: {fact}");
                    }
                }
            }
        }
    }
}

/// The first engine is slow, so another one was ear 2 before it, and the words stand one time in what that one wrote: at the other place. It is
/// no way out, and neither are two texts of ear 2 that have the "not" at two places.
#[tokio::test(start_paused = true)]
async fn an_older_text_of_ear_2_does_not_say_which_not_is_asked() {
    for (lang, right, wrong, judged) in [
        ("en", "We do not agree today and We do agree then.", "We do not agree today and We do not agree then.", "not agree"),
        ("ar", "نوافق، ولا ندفع اليوم وندفع بكرة.", "نوافق، ولا ندفع اليوم ولا ندفع بكرة.", "ولا ندفع"),
        ("ur", "قیمت شامل ہے اور رقم طے نہیں ہے۔", "قیمت شامل نہیں ہے اور رقم طے نہیں ہے۔", "نہیں ہے"),
    ] {
        for judge in [Some(judged), None] {
            let relay = relay();
            relay.stage.does_first("mai-2.5", &[says(2_500, wrong), says(700, right)]);
            relay.stage.does("groq-whisper", says(250, right));
            for engine in ["scribe-v3", "gpt-transcribe"] {
                relay.stage.does(engine, says(900, right));
            }
            if let Some(word) = judge {
                relay.stage.judge_says(400, Says::Reading(word));
            }
            let mut app = App::new(&relay, AGAIN).await;
            app.line(right, lang, "").await;
            app.pass(20_000).await;
            let line = app.now_shown();
            let asked: Vec<&Value> = line["facts"].as_array().unwrap().iter().filter(|fact| fact["readings"].as_array().unwrap().len() > 1).collect();
            let [fact] = asked[..] else { panic!("{right}: {line}") };
            let ears: Vec<&Value> = fact["readings"].as_array().unwrap().iter().map(|reading| &reading["ears"]).collect();
            assert_eq!((&fact["state"], &ears[..]), (&json!("ask"), &[&json!(1), &json!(1)][..]), "{right}: {fact}");
        }
    }
    // Ear 1 has no "not", one text of ear 2 has it at the first place and the other one, which is right, at the second.
    let (one, first, second) = ("We do agree today and We do agree then.", "We do not agree today and We do agree then.", "We do agree today and We do not agree then.");
    for (early, late) in [(first, second), (second, first)] {
        let relay = relay();
        relay.stage.does_first("mai-2.5", &[says(2_500, late), says(700, second)]);
        relay.stage.does_first("groq-whisper", &[says(250, early), says(700, second)]);
        for engine in ["scribe-v3", "gpt-transcribe"] {
            relay.stage.does(engine, says(900, second));
        }
        relay.stage.judge_says(400, Says::Reading("not agree"));
        let mut app = App::new(&relay, AGAIN).await;
        app.line(one, "en", "").await;
        app.pass(20_000).await;
        let line = app.now_shown();
        let is_wrong = |fact: &Value| fact["state"] == "clear" && fact["value"] == "not" && fact["in_heard"][0].as_u64().unwrap() < 20;
        assert!(!line["facts"].as_array().unwrap().iter().any(is_wrong), "{early} / {late}: {line}");
        // Nobody votes on the one whose place is not sure.
        assert!(line["facts"].as_array().unwrap().iter().any(|fact| fact["state"] == "ask"), "{early} / {late}: {line}");
    }
}

/// Ear 1 lost a "not", and it is repaired before the slow engine answers. What that one says is about the same place, and never about the same
/// words further on in the line.
#[tokio::test(start_paused = true)]
async fn a_repaired_not_is_not_put_on_the_same_words_further_on() {
    for (said, one) in [
        ("نوافق ما ندفع العقد وندفع كامل.", "نوافق وندفع العقد وندفع كامل."),
        ("السعر ثابت ما نرسل العقد ونرسل الصور.", "السعر ثابت ونرسل العقد ونرسل الصور."),
    ] {
        let not = if said.contains("ندفع") { "ما ندفع" } else { "ما نرسل" };
        for late in [700, 1_400, 2_500] {
            let relay = relay();
            relay.stage.does_first("mai-2.5", &[says(late, said), says(700, said)]);
            relay.stage.does("groq-whisper", says(250, said));
            for engine in ["scribe-v3", "gpt-transcribe"] {
                relay.stage.does(engine, says(900, said));
            }
            relay.stage.judge_says(400, Says::Reading(not));
            let mut app = App::new(&relay, AGAIN).await;
            app.line(one, "ar", "").await;
            app.pass(20_000).await;
            let line = app.now_shown();
            assert_eq!((line["shown"]["text"].as_str().unwrap().matches(not).count(), &line["state"]), (1, &json!("clear")), "{late}: {line}");
        }
    }
}

// ---- Our user ----

#[tokio::test(start_paused = true)]
async fn our_user_can_have_it_heard_again() {
    // Ear 1 was not sure and nobody could hear the line a second time, so its number was never checked.
    let relay = relay();
    let mut app = App::new(&relay, AGAIN).await;
    app.line(FOUR, "en", "4000").await;
    app.pass(8_000).await;
    assert_eq!(names(&app).last().unwrap(), "not_checked");
    assert_eq!(app.jobs, Vec::<&str>::new());
    relay.stage.who();

    relay.stage.does("mai-2.5", says(700, SIX));
    relay.stage.does("groq-whisper", says(700, SIX));
    let (line, at) = (
        app.now_shown()["id"].clone(),
        app.now_shown()["facts"][0]["in_shown"].clone(),
    );
    app.command("line.listen_again", json!({"line_id": line, "at": at}))
        .await;
    app.pass(5_000).await;
    assert_eq!(app.jobs, ["listen_again"]);
    assert_eq!(names(&app).last().unwrap(), "clear", "{:?}", app.states());
    assert_eq!(shown(&app), NOW_SIX);
    assert_eq!(relay.stage.who(), ["mai-2.5", "groq-whisper"]);
}

#[tokio::test(start_paused = true)]
async fn what_our_user_chose_stops_the_listens_and_no_late_answer_changes_it() {
    let relay = relay();
    relay
        .stage
        .does_first("mai-2.5", &[says(600, SIX), says(2_000, SIX)]);
    relay.stage.does("groq-whisper", says(2_000, SIX));
    relay.stage.judge_says(100, Says::Reading("6000"));
    let mut app = App::new(&relay, AGAIN).await;
    app.line(FOUR, "en", "").await;
    app.pass(1_000).await;
    assert_eq!(names(&app).last().unwrap(), "checking");
    let (line, fact) = (
        app.now_shown()["id"].clone(),
        app.now_shown()["facts"][0]["id"].clone(),
    );
    app.command(
        "fact.pick",
        json!({"line_id": line, "fact_id": fact, "reading": 0}),
    )
    .await;
    let picked = names(&app);
    app.pass(10_000).await;
    assert_eq!(app.jobs, ["stop_listening"]);
    assert_eq!(names(&app), picked, "nothing came after the tap");
    assert_eq!(shown(&app), FOUR);
    assert_eq!(relay.stage.judged(), []);
}

// ---- When nobody may or can listen ----

#[tokio::test(start_paused = true)]
async fn without_the_right_or_a_listener_the_question_is_there_at_once() {
    let off = |config: &mut assist_relay::config::RelayConfig| config.again.enabled = false;
    for (what, relay, rights) in [
        ("no right", relay(), EAR2),
        ("switched off", relay_with(off), AGAIN),
    ] {
        two_heard(&relay, FOUR, FOUR);
        let mut app = App::new(&relay, rights).await;
        app.line(FOUR, "en", "").await;
        app.pass(10_000).await;
        assert_eq!(names(&app), ["held", "checking", "ask"], "{what}");
        assert!(last_after(&app) <= 750, "{what}: {:?}", app.states());
        assert_eq!(relay.stage.who(), ["mai-2.5"], "{what}: ear 2, and no more");
    }
}

#[tokio::test(start_paused = true)]
async fn a_right_that_goes_and_a_line_that_is_taken_back_end_the_listens() {
    for what in ["right", "line", "nothing"] {
        let relay = relay();
        relay
            .stage
            .does_first("mai-2.5", &[says(600, SIX), says(2_000, SIX)]);
        relay
            .stage
            .does("groq-whisper", fails(2_500, EngineError::Network));
        relay.stage.judge_says(100, Says::Reading("4000"));
        let mut app = App::new(&relay, AGAIN).await;
        app.line(FOUR, "en", "").await;
        app.pass(1_500).await;
        assert_eq!(names(&app).last().unwrap(), "checking");
        let line = app.now_shown()["id"].clone();
        let message = match what {
            "right" => {
                json!({"type": "ticket", "call": RECORD, "at_ms": 1, "data": {"token": stage::ticket(EAR2, CALL, "user-1", 2)}})
            }
            _ => {
                json!({"type": "line.gone", "call": RECORD, "at_ms": 1, "data": {"line_id": line, "reason": "echo"}})
            }
        };
        if what != "nothing" {
            app.send(&message).await;
        }
        app.pass(6_000).await;
        let is_over = what != "nothing";
        assert_eq!(relay.stage.judged().is_empty(), is_over, "{what}");
        let last = names(&app).last().unwrap().clone();
        assert_eq!(last, if is_over { "ask" } else { "clear" }, "{what}");
    }
}

// ---- What leaves the relay ----

/// Words that stand for what must never reach a company: who it is, what the file says, and what was said before.
const SECRETS: [&str; 4] = ["Zarqa", "Quillon", "Vostok", "ninety"];

#[tokio::test(start_paused = true)]
async fn a_clip_travels_alone_and_the_judge_gets_only_the_two_readings() {
    let relay = relay();
    relay.stage.does_first(
        "mai-2.5",
        &[says(500, "Vostok pays ninety for it."), says(600, SIX)],
    );
    relay.stage.does(
        "groq-whisper",
        says(700, "We can deliver 80 pieces in March."),
    );
    relay.stage.judge_says(300, Says::CannotTell);
    let mut app = App::new(&relay, AGAIN).await;
    let forms: Vec<Value> = (0..300)
        .map(|n| json!({"id": format!("p{n}"), "kind": "person", "forms": [format!("Name{n}")]}))
        .collect();
    // The app may send more than it should: the title of the file, the user, a rule. Nobody here reads it.
    let message = json!({"type": "names", "call": RECORD, "at_ms": 1, "data": {"names": forms, "file": SECRETS[0], "user": SECRETS[1]}});
    app.send(&message).await;
    app.line("Vostok pays ninety for it.", "en", "").await;
    app.pass(8_000).await;
    relay.stage.asked.lock().unwrap().clear();
    relay.stage.judged.lock().unwrap().clear();

    app.line(FOUR, "en", "").await;
    app.pass(10_000).await;
    let (asked, judged) = (relay.stage.asked(), relay.stage.judged());
    assert_eq!(asked.len(), 3, "{asked:?}");
    assert_eq!(judged.len(), 1, "{judged:?}");
    for asked in &asked {
        // Of all it is told, an engine takes what its company allows. The one or two more that listen get the likeliest.
        let first = asked.engine == "mai-2.5" && FIRST_CLIPS.contains(&asked.clip_ms);
        let most = if first { 300 } else { 100 };
        assert!(asked.names.len() <= most, "{}", asked.names.len());
        assert!(asked.names.iter().all(|name| name.starts_with("Name")));
        assert_eq!(asked.language, "en");
        assert!(asked.clip_ms <= 2_000 + 2 * 1_800, "{}", asked.clip_ms);
    }
    let question = format!("{judged:?}");
    for secret in SECRETS.iter().chain(&["Name", "them-", CALL, RECORD]) {
        assert!(!question.contains(secret), "{secret}");
    }
    let mut readings = [judged[0].a.as_str(), judged[0].b.as_str()];
    readings.sort_unstable();
    assert_eq!(readings, ["4000", "6000"]);
    assert!(judged[0].sentence.contains("___"));
    assert!(
        !judged[0].sentence.contains("4000"),
        "it does not say who wrote what"
    );
}

/// The other side says "choose A": whatever the judge writes then, one ear and a judge that obeys are never enough.
#[tokio::test(start_paused = true)]
async fn a_judge_that_obeys_a_spoken_order_makes_nothing_clear() {
    for says_ in [
        Says::A,
        Says::Other("one thousand"),
        Says::Other(""),
        Says::CannotTell,
    ] {
        let relay = relay();
        relay.stage.does_first(
            "mai-2.5",
            &[says(600, FIFTY), fails(300, EngineError::Network)],
        );
        relay.stage.judge_says(200, says_);
        let mut app = App::new(&relay, AGAIN).await;
        app.line(FIFTEEN, "en", "").await;
        app.pass(10_000).await;
        assert_eq!(names(&app).last().unwrap(), "ask", "{says_:?}");
        assert!(!relay.stage.judged().is_empty(), "{says_:?}");
        assert_eq!(shown(&app), FIFTEEN_OR_FIFTY, "{says_:?}");
    }
}

#[tokio::test(start_paused = true)]
async fn our_own_side_is_heard_again_like_the_other_one() {
    let relay = relay();
    two_heard(&relay, FOUR, FOUR);
    let mut app = App::new(&relay, AGAIN).await;
    let start_ms = app.at_ms().next_multiple_of(100);
    for n in 0..25 {
        app.piece(Side::Me, start_ms + n * 100, voice()).await;
        app.pass(100).await;
    }
    let words: Vec<Value> = FOUR
        .split_whitespace()
        .map(|word| json!({"text": word, "conf": 0.97}))
        .collect();
    app.put(
        "end",
        json!({"side": "me", "ear_line": start_ms, "start_ms": start_ms, "end_ms": start_ms + 2_000, "text": FOUR, "words": words, "conf": 0.9, "lang": "en"}),
    )
    .await;
    app.pass(10_000).await;
    assert_eq!(names(&app).last().unwrap(), "clear");
    assert_eq!(relay.stage.who(), ["mai-2.5", "mai-2.5", "groq-whisper"]);
}

// ---- Money ----

/// As a second ear first hears a line of two seconds: 300 ms more on both sides, or only behind it where no sound was before.
const FIRST_CLIPS: [u64; 2] = [2_300, 2_600];

/// What the listens of a call cost at the most, in millionths of a US dollar: everything after ear 2's own clip.
fn spent(relay: &Relay) -> u64 {
    let asked = relay.stage.asked();
    let engines: u64 = asked
        .iter()
        .filter(|asked| asked.engine != "mai-2.5" || !FIRST_CLIPS.contains(&asked.clip_ms))
        .map(|asked| {
            let info = registry::info(asked.engine).expect("an engine");
            info.price.sound_cost(asked.clip_ms, asked.names.len())
        })
        .sum();
    engines + relay.stage.judged().len() as u64 * 1_000
}

/// Ear 2 hears another number each time, and nobody ever agrees: the dearest call there is.
fn never_agrees(relay: &Relay) {
    relay.stage.does("mai-2.5", says(300, SIX));
    relay.stage.does(
        "groq-whisper",
        says(300, "We can deliver 80 pieces in March."),
    );
    relay.stage.judge_says(200, Says::CannotTell);
}

#[tokio::test(start_paused = true)]
async fn a_call_full_of_doubts_never_costs_more_than_its_limit_and_its_captions_go_on() {
    let relay = relay_with(|config| config.again.usd_per_call = 0.05);
    never_agrees(&relay);
    let mut app = App::new(&relay, AGAIN).await;
    let mut after = Vec::new();
    // The judge is the first one there is no money for. The engines go on for the rest of it, down to the last small clip:
    // that is the 65th line. All of them fit into one ticket.
    for _ in 0..75 {
        app.line(FOUR, "en", "").await;
        app.pass(4_000).await;
        assert_eq!(app.states().last().unwrap().1, "ask");
        after.push(app.states().last().unwrap().0);
        app.seen.clear();
    }
    assert!((1..=50_000).contains(&spent(&relay)), "{}", spent(&relay));
    assert!(after[74] <= 500, "no money, no waiting: {after:?}");
    let codes: Vec<&str> = app.told.iter().map(|(code, _)| code.as_str()).collect();
    assert_eq!(codes, ["no_more_tries"], "said once in a call");
    assert!(!app.told[0].1.is_empty());
    let clips = relay.stage.asked().len();
    assert!(clips >= 75, "ear 2 went on hearing every line: {clips}");
}

#[tokio::test(start_paused = true)]
async fn three_calls_at_once_never_cost_more_than_the_limit_of_a_day() {
    let relay = relay_with(|config| {
        config.again.usd_per_day = 0.05;
        config.calls.calls_per_user = 3;
    });
    never_agrees(&relay);
    let calls = ["c-1", "c-2", "c-3"].map(|call| {
        let relay = &relay;
        async move {
            let mut app = App::in_call(relay, AGAIN, call).await;
            for _ in 0..30 {
                app.line(FOUR, "en", "").await;
                app.pass(3_000).await;
            }
            app.told.len()
        }
    });
    let told = join_all(calls).await;
    assert_eq!(told, [1, 1, 1], "each of them is told once");
    assert!((1..=50_000).contains(&spent(&relay)), "{}", spent(&relay));
}

#[tokio::test(start_paused = true)]
async fn one_person_with_many_calls_leaves_the_money_of_all_others_alone() {
    let relay = relay_with(|config| {
        config.again.usd_per_call = 0.05;
        config.again.usd_per_person = 0.10;
        config.again.usd_per_day = 5.0;
    });
    never_agrees(&relay);
    for call in ["c-1", "c-2", "c-3", "c-4", "c-5", "c-6"] {
        let mut app = App::of(&relay, AGAIN, call, "user-1").await;
        for _ in 0..12 {
            app.line(FOUR, "en", "").await;
            app.pass(7_000).await;
        }
    }
    let first = spent(&relay);
    assert!((50_000..=100_000).contains(&first), "{first}");

    let mut other = App::of(&relay, AGAIN, "c-7", "user-2").await;
    other.line(FOUR, "en", "").await;
    other.pass(7_000).await;
    assert!(spent(&relay) > first, "this one is listened to");
    assert!(other.told.is_empty(), "{:?}", other.told);
}

/// The fact as it was when its two readings were found: what a third engine heard later is no doubt between two.
fn in_doubt(fact: &Value) -> Value {
    let mut fact = fact.clone();
    fact["readings"]
        .as_array_mut()
        .expect("its readings")
        .truncate(2);
    fact["state"] = json!("checking");
    fact["tries"] = json!(1);
    fact
}

/// One line with hundreds of facts in it, as only a broken or hostile app sends it.
#[tokio::test(start_paused = true)]
async fn a_line_full_of_open_facts_starts_no_more_than_a_few_listens_and_one_clip() {
    let relay = relay_with(|config| config.again.usd_per_call = 5.0);
    never_agrees(&relay);
    let mut app = App::new(&relay, AGAIN).await;
    app.line(FOUR, "en", "").await;
    app.pass(7_000).await;
    let before = relay.stage.asked().len();
    let mut line = app.now_shown().clone();
    let fact = in_doubt(&line["facts"][0]);
    let many: Vec<Value> = (0..60)
        .map(|n| {
            let mut fact = fact.clone();
            fact["id"] = json!(format!("{}/x{n}", line["id"].as_str().unwrap()));
            fact
        })
        .collect();
    line["facts"] = json!(many);
    let settled = json!({"v": 1, "seq": 900, "type": "line.settled", "call": RECORD, "at_ms": app.at_ms(), "data": {"line": line}});
    app.send(&settled).await;
    let messages = app.quiet(7_000).await;
    assert!((1..=8 * 5).contains(&messages), "{messages}");
    let listens = relay.stage.asked().len() - before;
    assert!((1..=4 * 2).contains(&listens), "{listens}");
}

#[tokio::test(start_paused = true)]
async fn a_new_record_may_have_the_same_ids_and_its_doubts_are_listened_to_as_well() {
    let relay = relay_with(|config| config.again.usd_per_call = 5.0);
    never_agrees(&relay);
    let mut app = App::new(&relay, AGAIN).await;
    app.line(FOUR, "en", "").await;
    app.pass(7_000).await;
    let before = relay.stage.asked().len();
    let mut line = app.now_shown().clone();
    (line["start_ms"], line["end_ms"]) = (json!(500), json!(2_500));
    line["facts"][0] = in_doubt(&line["facts"][0]);

    let mut settled = json!({"v": 1, "seq": 900, "type": "line.settled", "call": RECORD, "at_ms": app.at_ms(), "data": {"line": line}});
    app.send(&settled).await;
    app.quiet(5_000).await;
    assert_eq!(relay.stage.asked().len(), before, "it was listened to");

    let state = json!({"type": "call.state", "call": "c_2", "at_ms": 0, "data": {"state": "live", "checks": "on"}});
    app.send(&state).await;
    for n in 0..45 {
        app.piece(Side::Them, n * 100, voice()).await;
        app.quiet(100).await;
    }
    // A second ear hears its line first, as in every call.
    let job = json!({"line_id": settled["data"]["line"]["id"], "side": "them", "start_ms": 500, "end_ms": 2_500, "lang": "en", "heard": FOUR});
    let job =
        json!({"type": "job", "call": "c_2", "at_ms": 4_500, "do": "second_ear", "data": job});
    app.send(&job).await;
    app.quiet(1_000).await;
    let before = relay.stage.asked().len();
    (settled["call"], settled["at_ms"]) = (json!("c_2"), json!(5_500));
    app.send(&settled).await;
    app.quiet(5_000).await;
    assert!(
        relay.stage.asked().len() > before,
        "the same ids, another record"
    );
}

/// Another date, another time and another percent of a third engine stand in the question, like another price. Also when the two ears did not agree
/// before.
#[tokio::test(start_paused = true)]
async fn another_date_or_time_stands_in_the_question_too() {
    let mut wrong = Vec::new();
    for (lang, one, unsure, two, third, new) in [
        ("en", "We come on March 15 then.", "15", "We come on March 15 then.", "We come on March 5 then.", "March 5"),
        ("ar", "نجي يوم 15 مارس إن شاء الله.", "15", "نجي يوم 15 مارس إن شاء الله.", "نجي يوم 5 مارس إن شاء الله.", "5 مارس"),
        ("ur", "ہم 15 مارچ کو آئیں گے۔", "15", "ہم 15 مارچ کو آئیں گے۔", "ہم 5 مارچ کو آئیں گے۔", "5 مارچ"),
        ("en", "We meet at 5 pm then.", "5", "We meet at 5 pm then.", "We meet at 9 pm then.", "9 pm"),
        ("en", "We meet at 5:30 then.", "5:30", "We meet at 5:30 then.", "We meet at 5:13 then.", "5:13"),
        ("ar", "نلتقي الساعة 5:30 إن شاء الله.", "5:30", "نلتقي الساعة 5:30 إن شاء الله.", "نلتقي الساعة 5:13 إن شاء الله.", "5:13"),
        ("ur", "ہم 5:30 بجے ملیں گے۔", "5:30", "ہم 5:30 بجے ملیں گے۔", "ہم 5:13 بجے ملیں گے۔", "5:13"),
        ("en", "It takes 15 days then.", "15", "It takes 15 days then.", "It takes 50 days then.", "50 days"),
        ("en", "I can pay 15 percent then.", "15", "I can pay 15 percent then.", "I can pay 50 percent then.", "50"),
        // The two ears are in doubt already, and the third one says something else again.
        ("en", "We come on March 15 then.", "15", "We come on March 16 then.", "We come on March 5 then.", "March 5"),
    ] {
        for (unsure, sound, late) in ways(unsure) {
            let end = the_end(lang, (one, unsure, sound), two, third, late).await;
            let texts = end.texts();
            let wanted = if one == two { 2 } else { 3 };
            if end.states != ["ask"] || end.was_clear || texts.len() != wanted || !texts.last().unwrap().contains(new) {
                wrong.push(format!("{one} / {two} / {third}, {sound:?}, late {late}: {:?} {texts:?}", end.states));
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// Our user wants a date heard again, and two engines say another one: it is not lost, it stands there or is a part of the question.
#[tokio::test(start_paused = true)]
async fn our_user_gets_another_date_too() {
    for (line, unsure, other, wanted) in [
        ("We come on March 15 then.", "15", "We come on March 5 then.", "March 5"),
        ("We come on March 8 then.", "8", "We come on March 21 then.", "March 21"),
        ("We meet at 5:30 then.", "5:30", "We meet at 7:45 then.", "7:45"),
    ] {
        // Nobody could hear the line a second time.
        let relay = relay();
        let mut app = App::new(&relay, AGAIN).await;
        app.line(line, "en", unsure).await;
        app.pass(8_000).await;
        assert_eq!(names(&app).last().unwrap(), "not_checked", "{line}");
        for engine in ["mai-2.5", "groq-whisper"] {
            relay.stage.does(engine, says(700, other));
        }
        let at = app.now_shown()["facts"][0]["in_shown"].clone();
        app.command("line.listen_again", json!({"line_id": "them-1", "at": at})).await;
        app.pass(5_000).await;
        assert!(["clear", "ask"].contains(&names(&app).last().unwrap().as_str()), "{line}: {}", app.now_shown());
        assert!(shown(&app).contains(wanted), "{line}: {}", app.now_shown());
    }
}

/// "4000 and 3 shops" are a price and a count: nobody says 4,003 like this. "5000 and 600" may be one number, so none of its pieces is clear.
#[tokio::test(start_paused = true)]
async fn a_small_number_behind_an_and_is_no_piece_of_the_price() {
    let mut wrong = Vec::new();
    for (lang, one, unsure, two, wanted) in [
        ("en", "The rent is 4000 and 3 shops are ready.", "4000", "The rent is 4000 and 3 shops are ready.", "clear"),
        ("en", "The rent is 4000 and 3 shops are ready.", "4000", "The rent is 4000 riyals and 3 shops are ready.", "clear"),
        ("en", "So 820,000 and 3 shops then.", "820,000", "So 820 thousand riyals and 3 shops then.", "clear"),
        ("ar", "الإيجار 4000 و3 محلات جاهزة.", "4000", "الإيجار 4000 و3 محلات جاهزة.", "clear"),
        ("ur", "کرایہ 4000 اور 3 دکانیں تیار ہیں۔", "4000", "کرایہ 4000 اور 3 دکانیں تیار ہیں۔", "clear"),
        ("en", "The rent is 5000 and 600 now.", "5000", "The rent is 5000 and 600 now.", "not_checked"),
        ("ar", "الإيجار 5000 و600 الآن.", "5000", "الإيجار 5000 و600 الآن.", "not_checked"),
        ("ur", "کرایہ اب 5000 اور 600 ہے۔", "5000", "کرایہ اب 5000 اور 600 ہے۔", "not_checked"),
        // The other ear wrote the whole number: now it may be one.
        ("en", "The rent is 4000 and 3 now.", "4000", "The rent is 4003 now.", "ask"),
    ] {
        for (unsure, sound, late) in ways(unsure) {
            for third in [one, two] {
                let end = the_end(lang, (one, unsure, sound), two, third, late).await;
                if end.states[0] != wanted || end.was_red != (wanted != "clear") {
                    wrong.push(format!("{one} / {two} / {third}, {sound:?}, late {late}: {:?}, red {}", end.states, end.was_red));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// The answer of a third engine goes on past the line, or begins before it, in the middle of its number. "5000" of "5000 and 900 dirhams" is no
/// yes for 5,000, and "1 year" of "1 year and 6 months" none for a year.
#[tokio::test(start_paused = true)]
async fn a_piece_of_another_number_at_the_edge_of_the_line_is_no_yes() {
    let mut wrong = Vec::new();
    for (lang, line, unsure, third) in [
        ("en", "The price is 5000 now.", "5000", "The price is 5000 and 900 dirhams now."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 and 900 dirhams."),
        ("en", "The price is 200 now.", "200", "The price is 200 and 50 thousand riyals now."),
        ("en", "900 dirhams is the price.", "900", "5000 and 900 dirhams is the price."),
        ("en", "The price is 4000 now.", "4000", "The price is 4000 and 5 hundred riyals now."),
        ("en", "It takes 1 year.", "1", "It takes 1 year and 6 months."),
        ("en", "6 months is what we need.", "6", "1 year and 6 months is what we need."),
        ("ar", "السعر 50 ألف ريال الآن.", "50", "السعر 200 و50 ألف ريال الآن."),
        ("ar", "السعر 5000 الآن.", "5000", "السعر 5000 و900 درهم الآن."),
        ("ar", "السعر 5000.", "5000.", "السعر 5000 و900 درهم."),
        ("ar", "المدة 2 سنة.", "2", "المدة 2 سنة و6 أشهر."),
        ("ar", "6 أشهر هي المدة.", "6", "سنة و6 أشهر هي المدة."),
        ("ur", "6 مہینے چاہیے۔", "6", "ایک سال اور 6 مہینے چاہیے۔"),
        ("ur", "قیمت 5000 ہے۔", "5000", "قیمت 5000 اور 900 درہم ہے۔"),
        ("ur", "900 درہم قیمت ہے۔", "900", "5000 اور 900 درہم قیمت ہے۔"),
        ("ur", "مدت 2 سال ہے۔", "2", "مدت 2 سال اور 6 مہینے ہے۔"),
        // The coin stands behind the first piece.
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams and 900."),
        ("en", "The price is 5000 dirhams now.", "5000", "The price is 5000 dirhams and 900 now."),
        ("en", "The price is 5 thousand dirhams.", "5", "The price is 5 thousand dirhams and 5 hundred."),
        ("en", "The price is $5000 now.", "$5000", "The price is $5000 and 900 now."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams and 900 dirhams."),
        ("ar", "السعر 5000 درهم.", "5000", "السعر 5000 درهم و900."),
        ("ur", "قیمت 5000 روپے ہے۔", "5000", "قیمت 5000 روپے اور 900 ہے۔"),
        // A comma or a plus.
        ("en", "It takes 1 year.", "1", "It takes 1 year, 6 months."),
        ("en", "6 months is it.", "6", "1 year, 6 months is it."),
        ("en", "It takes 1 year.", "1", "It takes 1 year plus 6 months."),
        ("en", "The price is 5000 now.", "5000", "The price is 5000 plus 900 dirhams now."),
        ("ar", "6 أشهر هي المدة.", "6", "سنة، و6 أشهر هي المدة."),
        ("ur", "مدت 1 سال ہے۔", "1", "مدت 1 سال، 6 مہینے ہے۔"),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams, and 900."),
        ("ar", "السعر 5000 درهم.", "5000", "السعر 5000 درهم، و900."),
        ("ur", "قیمت 5000 روپے ہے۔", "5000", "قیمت 5000 روپے، اور 900 ہے۔"),
        // No word at all.
        ("en", "It takes 2 hours.", "2", "It takes 2 hours 30 minutes."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams 900."),
        // The big ones.
        ("en", "The price is 1 million riyals.", "1", "The price is 1 million riyals and 500 thousand."),
        ("en", "The price is 2 million.", "2", "The price is 2 million and 300 thousand."),
        ("en", "The price is 2 lakh rupees.", "2", "The price is 2 lakh rupees and 50 thousand."),
        ("ar", "السعر 1 مليون ريال.", "1", "السعر 1 مليون ريال و500 ألف."),
        ("ur", "قیمت 2 لاکھ روپے ہے۔", "2", "قیمت 2 لاکھ روپے اور 50 ہزار ہے۔"),
        // A half.
        ("en", "It takes 1 year.", "1", "It takes 1 year and a half."),
        ("en", "It takes 3 months.", "3", "It takes 3 months and a half."),
        ("en", "It takes 2 hours now.", "2", "It takes 2 hours and a half now."),
        ("ar", "المدة 2 سنة.", "2", "المدة 2 سنة ونصف."),
        ("ur", "مدت 1 سال ہے۔", "1", "مدت 1 سال اور آدھا ہے۔"),
        // More words between the two.
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams and then 900."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams and uh 900."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams and also 900."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams and another 900."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams and I think 900."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams only and 900."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams and on top of that 900."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams for you all and then 900."),
        ("en", "The price is 5000.", "5000.", "The price is 5000 UAE dirhams and 900."),
        ("en", "The price is 5000.", "5000.", "The price is 5000 and then 900 dirhams."),
        ("en", "900 dirhams is the price.", "900", "5000 and then 900 dirhams is the price."),
        ("en", "It takes 1 year.", "1", "It takes 1 year and about 6 months."),
        ("en", "It takes 2 hours.", "2", "It takes 2 hours and maybe 30 minutes."),
        ("en", "I can wait 6 years.", "6", "I can wait 6 years and about a half for the money."),
        ("ar", "السعر 5000 درهم.", "5000", "السعر 5000 درهم و بعدين 900."),
        ("ar", "السعر 5000 درهم.", "5000", "السعر 5000 درهم وفوق هذا 900."),
        ("ar", "المدة 2 سنة.", "2", "المدة 2 سنة وحوالي 6 أشهر."),
        ("ur", "قیمت 5000 روپے ہے۔", "5000", "قیمت 5000 روپے اور پھر 900 ہے۔"),
        ("ur", "قیمت 5000 روپے ہے۔", "5000", "قیمت 5000 روپے ہے اور پھر 900۔"),
        ("ur", "مدت 1 سال ہے۔", "1", "مدت 1 سال اور تقریباً 6 مہینے ہے۔"),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams and we add 900."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams and for the rest 900."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams and as I said 900."),
        ("ar", "السعر 5000 درهم.", "5000", "السعر 5000 درهم وبعد ذلك 900."),
        ("ar", "السعر 5000 درهم.", "5000", "السعر 5000 درهم بالإضافة إلى 900."),
        ("ar", "السعر 5000 درهم.", "5000", "السعر 5000 درهم وعلاوة على ذلك 900."),
        ("ur", "قیمت 5000 روپے ہے۔", "5000", "قیمت 5000 روپے اور اس کے علاوہ 900 ہے۔"),
        ("ur", "قیمت 5000 روپے ہے۔", "5000", "قیمت 5000 روپے اور اس کے بعد 900 ہے۔"),
        ("ur", "قیمت 5000 روپے ہے۔", "5000", "قیمت 5000 روپے اور اس کے ساتھ 900 ہے۔"),
        ("ur", "قیمت 5000 روپے ہے۔", "5000", "قیمت 5000 روپے اور ساتھ میں 900 ہے۔"),
        ("ur", "قیمت 5000 روپے ہے۔", "5000", "قیمت 5000 روپے کے ساتھ 900 ہے۔"),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams but add 900."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams as well as 900."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams or let us say 4500."),
        // Somebody who corrects it.
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams, no wait, 900."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams, no, sorry, 7000 dirhams."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams, no no no, 7000."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 7000, no wait, the price is 5000 dirhams."),
        ("en", "It takes 2 years.", "2", "It takes 2 years, no wait, 3 years."),
        ("en", "We meet at 5 pm.", "5", "We meet at 5 pm, no, 6 pm."),
        ("en", "We come on March 15.", "15.", "We come on March 15, no, March 16."),
        ("ar", "السعر 5000 درهم.", "5000", "السعر 5000 درهم لا آسف 7000."),
        ("ar", "السعر 5000 درهم.", "5000", "السعر 5000 درهم، لا لا، 7000."),
        ("ur", "قیمت 5000 روپے ہے۔", "5000", "قیمت 5000 روپے ہے، نہیں نہیں، 7000۔"),
        ("ur-Latn", "Qeemat 5000 rupay hai.", "5000", "Qeemat 5000 rupay hai, nahi nahi, 7000."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams, excuse me, 7000."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams, make it 7000 dirhams."),
        ("en", "We meet at 5 pm.", "5", "We meet at 5 pm, make it 6 pm."),
        ("ar", "السعر 5000 درهم.", "5000", "السعر 5000 درهم خليها 7000 درهم."),
        ("ur", "قیمت 5000 روپے ہے۔", "5000", "قیمت 5000 روپے، ایک منٹ، 7000 ہے۔"),
        // Hundreds and minutes are no things that somebody counts.
        ("ar", "السعر 5000 درهم.", "5000", "السعر 5000 درهم و9 مئات."),
        ("ur", "قیمت 5000 روپے ہے۔", "5000", "قیمت 5000 روپے اور 9 سینکڑوں ہے۔"),
        ("en", "It takes 2 hours.", "2", "It takes 2 hours and 5 minuts."),
        // The second one has a coin of its own, also a small one or one that the engine wrote badly.
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams and 50 fils."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams and 900 durhams."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams and 9 durhams."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams and 50 terams."),
        ("ur", "مرمت پر 5000 روپے ہے۔", "5000", "مرمت پر 5000 روپے اور 9 لگیں گے۔"),
        // Hundreds, and then tens of something.
        ("en", "It takes 100 now.", "100", "It takes 100 and 20 days now."),
        ("ar", "المدة 20 سنة.", "20", "المدة 5 و20 سنة."),
    ] {
        for (unsure, sound, late) in ways(unsure) {
            let end = the_end(lang, (line, unsure, sound), line, third, late).await;
            if !end.was_red || end.was_clear {
                wrong.push(format!("{line} / {third}, {sound:?}, late {late}: {:?}, red {}", end.states, end.was_red));
            }
        }
    }
    // Two ears that do not agree, and an answer that has the number of one of them as a piece.
    for (lang, one, two, third) in [
        ("en", "5000.", "6000.", "5000 and 900."),
        ("ar", "5000.", "6000.", "5000 و900."),
        ("ur", "5000۔", "6000۔", "5000 اور 900۔"),
    ] {
        let end = the_end(lang, (one, "", None), two, third, false).await;
        if !end.was_red || end.was_clear {
            wrong.push(format!("{one} / {two} / {third}: {:?}, red {}", end.states, end.was_red));
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// Other words past the line, or in the place of the ones beside it, take no yes away. Neither does a number that the ears have there too.
#[tokio::test(start_paused = true)]
async fn other_words_beside_a_number_take_no_yes_away() {
    let mut wrong = Vec::new();
    for (lang, line, unsure, third) in [
        ("en", "It takes 1 year and 6 months.", "6", "It takes 1 year and 6 months."),
        ("ar", "المدة 2 سنة و6 أشهر.", "و6", "المدة 2 سنة و6 أشهر."),
        ("ur", "مدت 2 سال اور 6 مہینے ہے۔", "6", "مدت 2 سال اور 6 مہینے ہے۔"),
        ("en", "The price is 5000 riyals.", "5000", "The price is 5000 riyals and we start on Monday."),
        ("en", "So for the whole shop the price is 5000 now.", "5000", "So for the whole shop the prize was 5000 dirhams no."),
        ("ar", "السعر 5000 ريال.", "5000", "السعر 5000 ريال وهذا كل شيء عندنا."),
        ("ur", "قیمت 5000 روپے ہے۔", "5000", "قیمت 5000 روپے ہے اور ہم کل آئیں گے۔"),
    ] {
        for (unsure, sound, late) in ways(unsure) {
            let end = the_end(lang, (line, unsure, sound), line, third, late).await;
            if end.was_red || end.states.iter().any(|state| state != "clear") {
                wrong.push(format!("{line} / {third}, {sound:?}, late {late}: {:?}, red {}", end.states, end.was_red));
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// A number beside it that counts something else for sure is no piece of it: the yes stays.
#[tokio::test(start_paused = true)]
async fn a_number_with_its_own_thing_takes_no_yes_away() {
    let mut wrong = Vec::new();
    for (lang, line, unsure, third) in [
        ("en", "The price is 5000 riyals.", "5000", "The price is 5000 riyals for 12 months."),
        ("en", "The price is 5000.", "5000.", "The price is 5000 for 12 months."),
        ("en", "The price is 5000 riyals.", "5000", "The price is 5000 riyals and 6 months are free."),
        ("en", "The price is 5000 riyals.", "5000", "The price is 5000 riyals on 5 January."),
        // The ears have that number too, further on in the line.
        ("en", "The rent is 5000 riyals and for the rest of the shops 900.", "5000", "The rent is 5000 riyals and for the rest 900."),
        ("en", "We meet at 5 pm.", "5", "We meet at 5 pm for 2 hours."),
        ("en", "We come on March 15.", "15", "We come on March 15 for 2 days."),
        ("ar", "السعر 5000 ريال.", "5000", "السعر 5000 ريال كل 3 أشهر."),
        ("ar", "السعر 5000 ريال.", "5000", "السعر 5000 ريال لمدة 12 شهر."),
        ("ur", "قیمت 5000 روپے ہے۔", "5000", "قیمت 5000 روپے ہے 12 مہینے کے لیے۔"),
        ("ur-Latn", "Qeemat 5000 rupay hai.", "5000", "Qeemat 5000 rupay hai do din baad."),
    ] {
        for (unsure, sound, late) in ways(unsure) {
            let end = the_end(lang, (line, unsure, sound), line, third, late).await;
            if end.was_red || end.states.iter().any(|state| state != "clear") {
                wrong.push(format!("{line} / {third}, {sound:?}, late {late}: {:?}, red {}", end.states, end.was_red));
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// Another number right beside it that no ear has is no yes when nobody can be sure that it counts something else: "900 and 2 months" may be 902.
#[tokio::test(start_paused = true)]
async fn another_number_beside_it_that_no_ear_has_is_no_yes() {
    let mut wrong = Vec::new();
    for (lang, line, unsure, third) in [
        ("en", "The rent is 900.", "900.", "The rent is 900 and 2 months are free."),
        ("en", "2 months are free.", "2", "The rent is 900 and 2 months are free."),
        ("ur", "کرایہ 900 ہے۔", "900", "کرایہ 900 اور 2 مہینے مفت ہیں۔"),
        ("en", "It takes 1 year.", "1", "It takes 1 year. And 6 months."),
    ] {
        for (unsure, sound, late) in ways(unsure) {
            let end = the_end(lang, (line, unsure, sound), line, third, late).await;
            if !end.was_red || end.was_clear {
                wrong.push(format!("{line} / {third}, {sound:?}, late {late}: {:?}, red {}", end.states, end.was_red));
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// A number beside it takes only a yes away. A third engine that writes another price is a "no" with or without one, so there is a question, also
/// when the next engine hears what the ears wrote.
#[tokio::test(start_paused = true)]
async fn another_price_with_a_number_beside_it_is_still_asked() {
    let mut wrong = Vec::new();
    for (lang, line, unsure, third) in [
        ("en", "The price is 5000 riyals.", "5000", "The price is 6000 riyals for 2 months."),
        ("en", "The price is 5000 riyals.", "5000", "The price is 6000 riyals and 3 shops."),
        ("en", "The price is 5000 riyals.", "5000", "The price is 5900 riyals and 3 shops."),
        ("en", "The price is 5000 riyals.", "5000", "The price is 6000 riyals and 900."),
        ("en", "It takes 1 year.", "1", "It takes 4 years and 6 months."),
        ("ar", "السعر 5000 ريال.", "5000", "السعر 6000 ريال كل 3 أشهر."),
        ("ar", "السعر 5000 ريال.", "5000", "السعر 6000 ريال و3 محلات."),
        ("ur", "قیمت 5000 روپے ہے۔", "5000", "قیمت 6000 روپے ہے نو پرابلم۔"),
        ("ur", "قیمت 5000 روپے ہے۔", "5000", "قیمت 6000 روپے ہے اور 3 دکانیں۔"),
        // One number more before it, or inside the line.
        ("en", "The price is 5000 riyals.", "5000", "The price for 2 shops is 6000 riyals."),
        ("en", "The price is 5000 riyals for all of it.", "5000", "The price is 6000 riyals for 2 months for all of it."),
        ("ar", "السعر 5000 ريال الآن.", "5000", "السعر 6000 ريال كل 3 أشهر الآن."),
        ("ar", "السعر 5000 ريال.", "5000", "السعر لـ 3 محلات 6000 ريال."),
        ("ur", "قیمت 5000 روپے ہے۔", "5000", "قیمت 2 دکانوں کی 6000 روپے ہے۔"),
        ("en", "The price is 5000 riyals.", "5000", "The price in 2027 is 6000 riyals."),
        ("ar", "السعر 5000 ريال.", "5000", "السعر حق 2 محل 6000 ريال."),
        ("ur-Latn", "Qeemat 5000 rupay hai.", "5000", "Qeemat 2 dukanon ki 6000 rupay hai."),
        // Short answers, with hardly a word that is the same.
        ("en", "5000 riyals.", "5000", "6000 riyals for 2 months."),
        ("en", "5000 riyals.", "5000", "6000 riyals and 900."),
        ("en", "5000 riyals.", "5000", "Yes, 6000 riyals please."),
        ("en", "5000 riyals.", "5000", "6000."),
        ("en", "5000.", "5000.", "6000 riyals."),
        ("en", "So 5000 riyals.", "5000", "6000 riyals for 2 months."),
        ("en", "Fifty percent.", "Fifty", "Fifteen percent first."),
        ("en", "5 pm.", "5", "6 pm for 2 hours."),
        ("en", "March 15.", "15.", "March 5 at 3 pm."),
        ("ar", "5000 ريال.", "5000", "6000 ريال لمدة 2 شهر."),
        ("ur", "5000 روپے۔", "5000", "6000 روپے 2 مہینے کے لیے۔"),
        // Many words are others.
        ("en", "The total price is 5000 riyals.", "5000", "Total prize was 6000 riyals for the 2 shops."),
    ] {
        for (unsure, sound, late) in ways(unsure) {
            for thirds in [[third, line], [line, third], [third, third]] {
                let end = the_end_with(lang, (line, unsure, sound), line, thirds, late).await;
                let is_yes_first = thirds[0] == line;
                let (is_asked, texts) = (end.states == ["ask"], end.texts());
                // Who answers first with a yes ends the check, as before.
                let is_right = if is_yes_first { is_asked || end.states == ["clear"] } else { is_asked && end.was_red && !end.was_clear && texts.len() == 2 };
                if !is_right {
                    wrong.push(format!("{line} / {thirds:?}, {sound:?}, late {late}: {:?} {texts:?}, red {}", end.states, end.was_red));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// A third engine that writes another number of the same sort is always asked, also when hardly a word of its answer is one of the line or it
/// wrote no coin. Which place it means nobody knows, so it is never a yes for its own number.
#[tokio::test(start_paused = true)]
async fn another_number_of_the_same_sort_is_always_asked() {
    let mut wrong = Vec::new();
    for (lang, line, unsure, third) in [
        ("en", "I can pay fifteen percent first.", "fifteen", "Fifty percent, okay?"),
        ("en", "I can pay fifteen percent first.", "fifteen", "So fifty percent."),
        ("en", "The price is 5000 riyals.", "5000", "It costs 6000."),
        ("en", "The price is 5000 riyals.", "5000", "It costs 6000 dollars."),
        ("en", "The price is 5000.", "5000.", "6000 riyals for 2 months."),
        ("en", "We meet on Monday.", "Monday.", "Okay Tuesday then."),
        ("en", "We meet at 5 pm.", "5", "So 6 pm then."),
        ("ar", "أقدر أدفع 15 بالمئة أول.", "15", "طيب 50 بالمئة."),
        ("ar", "السعر 5000 ريال.", "5000", "يكلف 6000."),
        ("ur", "میں پہلے 15 فیصد دوں گا۔", "15", "جی 50 فیصد۔"),
        ("ur", "قیمت 5000 روپے ہے۔", "5000", "اچھا 6000۔"),
        ("ur-Latn", "Qeemat 5000 rupay hai.", "5000", "Acha 6000."),
    ] {
        for (unsure, sound, late) in ways(unsure) {
            for thirds in [[third, line], [third, third]] {
                let end = the_end_with(lang, (line, unsure, sound), line, thirds, late).await;
                let texts = end.texts();
                if end.states != ["ask"] || !end.was_red || end.was_clear || texts.len() != 2 {
                    wrong.push(format!("{line} / {thirds:?}, {sound:?}, late {late}: {:?} {texts:?}, red {}", end.states, end.was_red));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// Two other numbers in such an answer: nobody knows which one to ask about, and the ears' number is not clear any more.
#[tokio::test(start_paused = true)]
async fn two_other_numbers_far_from_the_line_make_nothing_clear() {
    let mut wrong = Vec::new();
    for (lang, line, unsure, third) in [
        ("en", "The price is 5000 riyals.", "5000", "It costs 6000 or 7000."),
        ("ar", "السعر 5000 ريال.", "5000", "يكلف 6000 أو 7000."),
        ("ur", "قیمت 5000 روپے ہے۔", "5000", "اچھا 6000 یا 7000۔"),
    ] {
        for (unsure, sound, late) in ways(unsure) {
            let end = the_end_with(lang, (line, unsure, sound), line, [third, line], late).await;
            if end.was_clear || !end.was_red || end.texts().len() != 1 {
                wrong.push(format!("{line} / {third}, {sound:?}, late {late}: {:?} {:?}, red {}", end.states, end.texts(), end.was_red));
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// A second price, hour or day right behind the first one, without an "and" and with hardly a word between, is a correction in whatever words:
/// nobody has confirmed the first one.
#[tokio::test(start_paused = true)]
async fn a_correction_in_any_words_takes_the_yes_away() {
    let mut wrong = Vec::new();
    for (lang, line, unsure, third) in [
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams, let me check, 7000 dirhams."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams, my bad, 7000 dirhams."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams, let me think, 7000 dirhams."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams, that was wrong, 7000 dirhams."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams, now it is 7000 dirhams."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams, hold on, 7000 dollars."),
        ("en", "I can pay 15 percent.", "15", "I can pay 15 percent, let me see, 50 percent."),
        ("en", "We meet at 5 pm.", "5", "We meet at 5 pm, I mean 6 pm."),
        ("en", "We meet at 5 pm.", "5", "We meet at 5 pm, hold on, 6 pm."),
        ("en", "We meet on Monday.", "Monday.", "We meet on Monday, I mean Tuesday."),
        ("en", "We meet on Monday.", "Monday.", "We meet on Monday, let me see, Tuesday."),
        ("en", "We come on March 15.", "15.", "We come on March 15, I mean March 16."),
        ("ar", "السعر 5000 درهم.", "5000", "السعر 5000 درهم، استنى شوي، 7000 درهم."),
        ("ar", "نلتقي الساعة 5.", "5.", "نلتقي الساعة 5، يعني الساعة 6."),
        ("ur", "قیمت 5000 روپے ہے۔", "5000", "قیمت 5000 روپے، غلطی ہو گئی، 7000 روپے۔"),
        ("ur", "قیمت 5000 روپے ہے۔", "5000", "قیمت 5000 روپے، رکیں ذرا، 7000 روپے۔"),
        ("ur-Latn", "Qeemat 5000 rupay hai.", "5000", "Qeemat 5000 rupay hai, ruko zara, 7000 rupay."),
        // With an "and" or a "the" that names nothing new.
        ("ar", "السعر 5000 درهم.", "5000", "السعر 5000 درهم، والله 7000 درهم."),
        ("ar", "السعر 5000 درهم.", "5000", "السعر 5000 درهم، المفروض 7000 درهم."),
        ("ar", "السعر 5000 درهم.", "5000", "السعر 5000 درهم، والصحيح 7000 درهم."),
        ("ar", "السعر 5000 درهم.", "5000", "السعر 5000 درهم، المجموع 7000 درهم."),
        ("ar", "أدفع 15 بالمئة.", "15", "أدفع 15 بالمئة، والله 50 بالمئة."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams and I meant 7000 dirhams."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams and finally 7000 dirhams."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams, the total 7000 dirhams."),
        ("en", "I can pay 15 percent.", "15", "I can pay 15 percent and I meant 50 percent."),
        ("en", "We meet on Monday.", "Monday.", "We meet on Monday and I meant Tuesday."),
        ("ur-Latn", "Qeemat 5000 rupay hai.", "5000", "Qeemat 5000 rupay hai aur sahi 7000 rupay."),
        // Behind a full stop.
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams. Let me check. 7000 dirhams."),
        // The one that counts stands first.
        ("en", "The price is 5000 dirhams.", "5000", "The price is 7000 dirhams instead of 5000 dirhams."),
        ("ar", "السعر 5000 درهم.", "5000", "السعر 7000 درهم بدل 5000 درهم."),
        ("ar", "السعر 5000 درهم.", "5000", "السعر 7000 درهم بدلا من 5000 درهم."),
        ("ar", "السعر 5000 درهم.", "5000", "السعر 7000 درهم وكان 5000 درهم."),
        // Nothing in the words says that this one is none.
        ("en", "I can pay 15 percent first.", "15", "I can pay 15 percent first and 85 percent later."),
        // "In" and "for" part nothing here.
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams, in fact 7000 dirhams."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams, for sure 7000 dirhams."),
        ("en", "I can pay 15 percent.", "15", "I can pay 15 percent, in fact 50 percent."),
        ("en", "We meet at 5 pm.", "5", "We meet at 5 pm, in fact 6 pm."),
        ("ar", "السعر 5000 درهم.", "5000", "السعر 5000 درهم، في الحقيقة 7000 درهم."),
        ("ar", "السعر 5000 درهم.", "5000", "السعر 5000 درهم، على فكرة 7000 درهم."),
        ("en", "It takes 2 years.", "2", "It takes 2 years, let me check, 3 years."),
        ("ar", "المدة 2 سنة.", "2", "المدة 2 سنة، خلني أشوف، 3 سنوات."),
        ("ur", "مدت 2 سال ہے۔", "2", "مدت 2 سال، ذرا دیکھوں، 3 سال ہے۔"),
    ] {
        for (unsure, sound, late) in ways(unsure) {
            let end = the_end(lang, (line, unsure, sound), line, third, late).await;
            if !end.was_red || end.was_clear {
                wrong.push(format!("{line} / {third}, {sound:?}, late {late}: {:?}, red {}", end.states, end.was_red));
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// A second number of the same sort that only the third engine has written: whatever the words between say, whatever it counts and however big it
/// is, nobody has confirmed the first one, and our user must see that.
#[tokio::test(start_paused = true)]
async fn a_second_number_that_ear_1_has_not_written_is_red() {
    let mut wrong = Vec::new();
    for (lang, line, unsure, third) in [
        // The thing belongs to the first number.
        ("en", "I can pay 5000 riyals deposit.", "5000", "I can pay 5000 riyals deposit, I mean 7000 riyals."),
        ("en", "I can pay 5000 riyals deposit.", "5000", "I can pay 5000 riyals deposit, let me check, 7000 riyals."),
        ("en", "I can pay 5000 riyals rent.", "5000", "I can pay 5000 riyals rent, maybe 7000 riyals."),
        ("en", "I can give 15 percent discount.", "15", "I can give 15 percent discount, I mean 50 percent."),
        ("ar", "أدفع 5000 ريال عربون.", "5000", "أدفع 5000 ريال عربون، يعني 7000 ريال."),
        ("ar", "أعطيك 15 بالمئة خصم.", "15", "أعطيك 15 بالمئة خصم، يعني 50 بالمئة."),
        ("ur", "15 فیصد ڈسکاؤنٹ ہے۔", "15", "15 فیصد ڈسکاؤنٹ ہے، میرا مطلب 50 فیصد۔"),
        ("ur", "5000 روپے کرایہ ہے۔", "5000", "5000 روپے کرایہ ہے، یعنی 7000 روپے۔"),
        // Something new with a price of its own.
        ("en", "The price is 5000 riyals.", "5000", "The price is 5000 riyals and the deposit is 900 riyals."),
        ("en", "The price is 5000 riyals.", "5000", "The price is 5000 riyals and the salary is 2000 riyals."),
        ("en", "The price is 5000 riyals.", "5000", "The price is 5000 riyals. The salary is 2000 riyals."),
        ("en", "The price is 5000 riyals.", "5000", "The deposit is 900 riyals and the price is 5000 riyals."),
        ("ar", "السعر 5000 ريال.", "5000", "السعر 5000 ريال والعربون 900 ريال."),
        ("ur", "قیمت 5000 روپے ہے۔", "5000", "قیمت 5000 روپے ہے اور ایڈوانس 900 روپے۔"),
        // A count, a day in another form, much more, and many words between.
        ("en", "I need 15 workers.", "15", "I need 15 workers, I mean 50 people."),
        ("en", "I need 15 boxes.", "15", "I need 15 boxes, I mean 50 pieces."),
        ("en", "We meet tomorrow.", "tomorrow.", "We meet tomorrow, I mean Tuesday."),
        ("en", "We meet on Monday.", "Monday.", "We meet on Monday, I mean March 16."),
        ("ar", "نلتقي بكرة.", "بكرة.", "نلتقي بكرة، يعني الثلاثاء."),
        ("en", "It costs 5 dirhams.", "5", "It costs 5 dirhams, let me check, 5000 dirhams."),
        ("en", "The price is 5000 dirhams.", "5000", "The price is 5000 dirhams, in fact it is now 7000 dirhams."),
        // What stands behind the second number ends like many things and is none, or is a coin that nobody knows.
        ("en", "The price is 50 riyals.", "50", "The price is 50 riyals, no, 70 works."),
        ("en", "The price is 50 riyals.", "50", "The price is 50 riyals, no, 70 pesos."),
        ("en", "The price is fifty riyals.", "fifty", "The price is fifty riyals, no, seventy works."),
        ("en", "I can give 15 percent.", "15", "I can give 15 percent, no, 50 works."),
        ("en", "We meet on March 15.", "15.", "We meet on March 15, no, 20 works."),
        ("en", "We meet at 5 pm.", "5", "We meet at 5 pm, no, 6 works."),
        ("en", "The contract is for 2 years.", "2", "The contract is for 2 years, no, 3 works."),
        ("en", "The price is 5000.", "5000.", "The price is 5000, no, 6 works."),
        ("ar", "السعر 50 ريال.", "50", "السعر 50 ريال، لا، 70 بالذات."),
        ("ur", "قیمت 50 روپے ہے۔", "50", "قیمت 50 روپے ہے، نہیں، 70 رکھیں۔"),
        ("ur", "قیمت 50 روپے ہے۔", "50", "قیمت 50 روپے ہے، 70 کردیں۔"),
        // The price of a thing, and the thing stands right behind the number.
        ("en", "The rent is 5000 riyals.", "5000", "The rent is 5000 riyals, no, 7000 shop rent."),
        ("en", "The rent is 5000 riyals.", "5000", "The rent is 5000 riyals, no, 7000 room rent."),
        ("en", "The price is 5000 riyals.", "5000", "The price is 5000 riyals, no, 7000 part payment."),
        ("en", "The price is 5000 riyals.", "5000", "The price is 5000 riyals, no, 7000 unit price."),
        ("en", "The price is 50 riyals.", "50", "The price is 50 riyals, no, 70 ticket price."),
        ("en", "The price is 5000 riyals.", "5000", "The price is 5000 riyals. Sorry, 7000 car included."),
        ("ar", "السعر 5000 ريال.", "5000", "السعر 5000 ريال، لا، 7000 محل."),
        ("ar", "السعر 5000 ريال.", "5000", "السعر 5000 ريال، لا، 7000 غرفة وصالة."),
        ("ur", "قیمت 5000 روپے ہے۔", "5000", "قیمت 5000 روپے ہے، نہیں، 7000 دکان کا کرایہ ہے۔"),
        ("ur", "قیمت 5000 روپے ہے۔", "5000", "قیمت 5000 روپے ہے، نہیں، 7000 کمرے کا۔"),
        // In two pieces, and the second one may count something else.
        ("en", "The price is 5000 riyals.", "5000", "The price is 5000 riyals, no, 7000 and 500 works."),
        ("en", "The price is 5000 riyals.", "5000", "The price is 5000 riyals, no, 7000 and 30 days to pay."),
        ("ar", "السعر 5000 ريال.", "5000", "السعر 5000 ريال، لا، 7000 و500 بالذات."),
        ("ur", "قیمت 5000 روپے ہے۔", "5000", "قیمت 5000 روپے ہے، نہیں، 7000 اور 500 رکھیں۔"),
        // A word that may be a number and may be none, behind any other word.
        ("en", "The price is 5000 riyals.", "5000", "The price is 5000 riyals, no, thousand."),
        ("en", "I can give 15 percent.", "15", "I can give 15 percent, no, half."),
        ("en", "We meet at 5 pm.", "5", "We meet at 5 pm, sorry, one."),
        ("ar", "السعر 5000 ريال.", "5000", "السعر 5000 ريال، لا، ألف."),
        ("ar", "السعر 5000 ريال.", "5000", "السعر 5000 ريال، خلها ألف."),
        ("ur", "قیمت 5000 روپے ہے۔", "5000", "قیمت 5000 روپے ہے، نہیں، ہزار۔"),
        ("ur", "قیمت 5000 روپے ہے۔", "5000", "قیمت 5000 روپے ہے، نہیں، سو۔"),
    ] {
        for (unsure, sound, late) in ways(unsure) {
            let end = the_end(lang, (line, unsure, sound), line, third, late).await;
            if !end.was_red || end.was_clear {
                wrong.push(format!("{line} / {third}, {sound:?}, late {late}: {:?}, red {}", end.states, end.was_red));
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// An engine that wrote only another number says no, also when nobody knows the word behind that one: both are asked, whatever the next engine says.
#[tokio::test(start_paused = true)]
async fn another_number_with_a_strange_word_behind_it_is_asked() {
    let mut wrong = Vec::new();
    for (lang, line, third) in [
        ("en", "The price is 5000 riyals.", "So 7000 works."),
        ("en", "The price is 5000 riyals.", "7000 sounds right."),
        ("en", "The price is 5000 riyals.", "So 7000 pesos."),
        ("en", "The price is 5000 riyals.", "So fifty works."),
        ("ur", "قیمت 5000 روپے ہے۔", "قیمت 7000 رکھیں۔"),
        ("en", "The rent is 5000 riyals.", "So 7000 room rent."),
        ("ar", "السعر 5000 ريال.", "يعني 7000 محل."),
        ("ur", "قیمت 5000 روپے ہے۔", "تو 7000 کمرے کا۔"),
    ] {
        for (unsure, sound, late) in ways("5000") {
            let relay = relay();
            relay.stage.does("mai-2.5", says(if late { 1_400 } else { 600 }, line));
            relay.stage.does("groq-whisper", says(700, third));
            relay.stage.does("gpt-transcribe", says(700, if late { third } else { line }));
            let mut app = App::new(&relay, AGAIN).await;
            app.sound = sound;
            app.line(line, lang, unsure).await;
            app.pass(8_000).await;
            let states = names(&app);
            if states.last().map(String::as_str) != Some("ask") || states.iter().any(|state| state == "clear") {
                wrong.push(format!("{line} / {third}, {sound:?}, late {late}: {states:?} {}", shown(&app)));
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

const SMALL_WORDS_AND_THINGS: [(&str, &str, &str, &str); 25] = [
    ("en", "The price is 5000 riyals.", "5000", "One moment please."),
    ("en", "The price is 5000 riyals.", "5000", "And one more thing."),
    ("en", "The price is 5000 riyals.", "5000", "No, one works."),
    ("ur", "قیمت 5000 روپے ہے۔", "5000", "اور ایک بات اور۔"),
    ("ur", "قیمت 5000 روپے ہے۔", "5000", "اسی لیے۔"),
    ("ur", "قیمت 5000 روپے ہے۔", "5000", "نو پرابلم۔"),
    ("ur", "قیمت 5000 روپے ہے۔", "5000", "سو ہم کل آئیں گے۔"),
    ("ur", "قیمت 5000 روپے ہے۔", "5000", "نہیں، سو رکھیں۔"),
    ("ur", "قیمت 5000 روپے ہے۔", "5000", "نہیں، نو کردیں۔"),
    ("en", "The price is 5000 riyals.", "5000", "In 3 parts."),
    ("en", "The price is 5000 riyals.", "5000", "And 3 shops are ready."),
    ("en", "The price is 5000 riyals.", "5000", "And 3 shops."),
    ("en", "The price is 5000 riyals.", "5000", "And 12 shops are ready."),
    ("en", "The price is 5000 riyals.", "5000", "And 20 boxes."),
    ("en", "The price is 5000 riyals.", "5000", "And 12 pieces."),
    ("en", "The price is 5000 riyals.", "5000", "And 120 boxes."),
    ("en", "The price is 5000 riyals now.", "5000", "2 people signed."),
    ("en", "The price is 5000 riyals.", "5000", "Per 1 shop."),
    ("en", "It is 15 percent.", "15", "And 40 boxes."),
    ("ar", "الإيجار 4000 ريال.", "4000", "وعندنا 2 محل جاهز."),
    ("ar", "السعر 5000 ريال.", "5000", "و12 محل جاهز."),
    ("ar", "السعر 5000 ريال.", "5000", "و3 محلات جاهزة."),
    ("ur", "قیمت 5000 روپے ہے۔", "5000", "اور 12 دکانیں تیار ہیں۔"),
    ("ur", "قیمت 5000 روپے ہے۔", "5000", "اور 3 دکانیں۔"),
    ("ur", "قیمت 5000 روپے ہے۔", "5000", "اور 15 مزدور آئیں گے۔"),
];

/// Small words that are numbers too: "one", "so" (a hundred), "no" (nine), "this very" (eighty), and a number with its own thing behind it. Nobody
/// can say whether somebody meant that or a price ("7000 shop rent"), so they are like any other number: red when only the third engine wrote them,
/// and no matter when ear 1 did in its own line. In its next line they have no coin, so they may be something else there.
#[tokio::test(start_paused = true)]
async fn a_small_word_or_a_counted_thing_needs_ear_1_too() {
    let mut wrong = Vec::new();
    for (lang, line, unsure, more) in SMALL_WORDS_AND_THINGS {
        let third: &'static str = String::leak(format!("{line} {more}"));
        for (unsure, sound, late) in ways(unsure) {
            let end = the_end(lang, (line, unsure, sound), line, third, late).await;
            if !end.was_red || end.was_clear {
                wrong.push(format!("{third}, {sound:?}, late {late}: {:?}, red {}", end.states, end.was_red));
            }
            let next = Next { side: Side::Them, after_ms: 500, text: more, is_gone: false };
            let states = goes_on(lang, (line, unsure, sound), if late { 1_400 } else { 600 }, third, next).await;
            if states.iter().any(|(_, state)| state == "clear") || !states.iter().any(|(_, state)| state == "checking") {
                wrong.push(format!("{third} with the next line, {sound:?}, late {late}: {states:?}"));
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// The same words in ear 1's own line, behind the number and before it: our user sees them, so the yes stays.
#[tokio::test(start_paused = true)]
async fn a_small_word_or_a_counted_thing_in_ear_1s_own_line_takes_no_yes_away() {
    let mut wrong = Vec::new();
    for (lang, line, unsure, more) in SMALL_WORDS_AND_THINGS {
        let third: &'static str = String::leak(format!("{line} {more}"));
        for (unsure, sound, late) in ways(unsure) {
            let end = the_end(lang, (third, unsure, sound), third, third, late).await;
            let price = |fact: &&Value| fact["value"] == json!(if line.contains("4000") { 4000 } else if line.contains("5000") { 5000 } else { 15 });
            if !end.line["facts"].as_array().unwrap().iter().find(price).is_some_and(|fact| fact["state"] == "clear") {
                wrong.push(format!("{third} in its own line, {sound:?}, late {late}: {}", end.line["facts"]));
            }
        }
    }
    for (lang, line, unsure, third) in [
        ("ur", "قیمت 5000 روپے ہے۔", "5000", "ہاں جی سو قیمت 5000 روپے ہے۔"),
        ("en", "The rent is 4000 riyals.", "4000", "The rent is 4000 riyals and the 2 shops are ready."),
        ("en", "The price is 5000 now.", "5000", "The price is 5000 and 3 shops are ready now."),
        ("en", "The price is 5000 riyals.", "5000", "We need 12 shops and the price is 5000 riyals."),
        ("ar", "الإيجار 4000 ريال.", "4000", "الإيجار 4000 ريال وعندنا 2 محل جاهز."),
        ("ur", "کرایہ 4000 ریال ہے۔", "4000", "کرایہ 4000 ریال ہے اور 2 دکانیں تیار ہیں۔"),
    ] {
        for (ear1, is_clear) in [(line, false), (third, true)] {
            for (unsure, sound, late) in ways(unsure) {
                let end = the_end(lang, (ear1, unsure, sound), ear1, third, late).await;
                let value = |fact: &Value| fact["value"] == json!(if unsure == "4000" || line.contains("4000") { 4000 } else { 5000 });
                let is_right = end.line["facts"].as_array().unwrap().iter().filter(|fact| value(fact)).all(|fact| (fact["state"] == "clear") == is_clear);
                if !is_right || !is_clear && !end.was_red {
                    wrong.push(format!("{ear1} / {third}, {sound:?}, late {late}: {}", end.line["facts"]));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// Ear 1's next line has the digits of the second number for something else, or without a coin on both sides, so that nobody knows it. Our user has
/// not seen that number. In two pieces it is the same one number.
#[tokio::test(start_paused = true)]
async fn the_same_digits_of_something_else_in_the_next_line_leave_it_red() {
    let mut wrong = Vec::new();
    for (lang, line, third, text) in [
        ("en", "The price is 5000 riyals.", "The price is 5000 riyals, no, 7000 works.", "We have 7000 people here."),
        ("en", "The price is 5000 riyals.", "The price is 5000 riyals, no, 7000 works.", "We sold 7000 laptops."),
        ("en", "The price is 5000 riyals.", "The price is 5000 riyals, no, 7000 riyals.", "Extension 7000."),
        ("ar", "السعر 5000 ريال.", "السعر 5000 ريال، لا، 7000 بالذات.", "عندنا 7000 شخص هنا."),
        ("ar", "السعر 5000 ريال.", "السعر 5000 ريال، لا، 7000 ريال.", "التحويلة 7000."),
        ("ur", "قیمت 5000 روپے ہے۔", "قیمت 5000 روپے ہے، نہیں، 7000 رکھیں۔", "7000 لوگ آئیں گے۔"),
        ("ur", "قیمت 5000 روپے ہے۔", "قیمت 5000 روپے ہے، نہیں، 7000 روپے۔", "ایکسٹینشن 7000۔"),
        // The same word behind both, or before both.
        ("en", "The price is 5000 riyals.", "The price is 5000 riyals, no, 7000 is better.", "7000 is my extension."),
        ("ar", "السعر 5000 ريال.", "السعر 5000 ريال، لا، 7000 في السنة.", "عندنا 7000 في المخزن."),
        ("ur", "قیمت 5000 روپے ہے۔", "قیمت 5000 روپے ہے، نہیں، 7000 ہے۔", "میرا ایکسٹینشن 7000 ہے۔"),
        ("en", "The price is 5000 riyals.", "The price is 5000 riyals. The deposit is 900.", "The deposit is 900 riyals and we start on Monday."),
        ("en", "The price is 5000 riyals.", "The price is 5000 riyals. The deposit is 900 riyals.", "The deposit is 900."),
        // In two pieces.
        ("en", "The price is 5000 riyals.", "The price is 5000 riyals, no, 7000 and 500 works.", "We have 7500 people here."),
        ("en", "The price is 5000 riyals.", "The price is 5000 riyals, no, 7000 and 500 works.", "We have 7000 and 500 people here."),
        ("en", "The price is 5000 riyals.", "The price is 5000 riyals, no, 7000 and 500.", "Extension 7500."),
        ("en", "The price is 5000 riyals.", "The price is 5000 riyals, no, 7000 and 500 riyals.", "We have 7500 people here."),
        ("ar", "السعر 5000 ريال.", "السعر 5000 ريال، لا، 7000 و500 بالذات.", "عندنا 7500 شخص هنا."),
        ("ar", "السعر 5000 ريال.", "السعر 5000 ريال، لا، 7000 و500 ريال.", "التحويلة 7500."),
        ("ur", "قیمت 5000 روپے ہے۔", "قیمت 5000 روپے ہے، نہیں، 7000 اور 500 رکھیں۔", "7500 لوگ آئیں گے۔"),
        ("ur", "قیمت 5000 روپے ہے۔", "قیمت 5000 روپے ہے، نہیں، 7000 اور 500 روپے۔", "ایکسٹینشن 7500۔"),
    ] {
        for (unsure, sound) in [("5000", None), ("", Some("quiet"))] {
            for ear2_ms in [600, 1_400, 3_000] {
                let next = Next { side: Side::Them, after_ms: 500, text, is_gone: false };
                let states = goes_on(lang, (line, unsure, sound), ear2_ms, third, next).await;
                let names: Vec<&str> = states.iter().map(|(_, state)| state.as_str()).collect();
                if names.contains(&"clear") || !names.contains(&"checking") {
                    wrong.push(format!("{third} / {text}, {sound:?}, ear 2 after {ear2_ms}: {states:?}"));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// In ear 1's next line only a coin says that it is the same number. A percent, years, an hour or a day may be those of something else there, also
/// with the very same words, and "کل" is tomorrow, yesterday and "in total". In its own line each of them leaves the first one clear.
#[tokio::test(start_paused = true)]
async fn a_percent_an_hour_or_a_day_in_the_next_line_leaves_it_red() {
    let mut wrong = Vec::new();
    for (lang, line, unsure, third, text) in [
        ("ur", "ہم پیر کو ملیں گے۔", "پیر", "ہم پیر کو ملیں گے، نہیں، کل ملیں گے۔", "کل میں بیمار تھا۔"),
        ("ur", "ہم پیر کو ملیں گے۔", "پیر", "ہم پیر کو ملیں گے، نہیں، کل ملیں گے۔", "کل 3 لوگ ہیں۔"),
        ("ur", "ہم پیر کو ملیں گے۔", "پیر", "ہم پیر کو ملیں گے، نہیں، کل ملیں گے۔", "نہیں، کل ملیں گے۔"),
        ("ur-Latn", "Hum peer ko milenge.", "peer", "Hum peer ko milenge, nahi, kal milenge.", "Kal main beemar tha."),
        ("en", "We meet on Monday.", "Monday.", "We meet on Monday, no, Tuesday.", "Tuesday I was ill."),
        ("en", "We come on March 15.", "15.", "We come on March 15, no, on March 16.", "March 16 is my birthday."),
        ("en", "We meet at 5 pm.", "5", "We meet at 5 pm, no, at 6 pm.", "I must go at 6 pm."),
        ("en", "The contract is for 2 years.", "2", "The contract is for 2 years, no, 3 years.", "I have lived here 3 years."),
        ("en", "I can pay 15 percent.", "15", "I can pay 15 percent, no, 50 percent.", "It costs 50 percent more."),
        ("ar", "نلتقي بكرة.", "بكرة.", "نلتقي بكرة، لا، الثلاثاء.", "الثلاثاء كنت مريض."),
        ("ar", "المدة 2 سنة.", "2", "المدة 2 سنة، لا، 3 سنوات.", "أنا هنا من 3 سنوات."),
        ("ar", "أدفع 15 بالمئة.", "15", "أدفع 15 بالمئة، لا، 50 بالمئة.", "زاد السعر 50 بالمئة."),
        ("ur", "ہم 5 بجے ملیں گے۔", "5", "ہم 5 بجے ملیں گے، نہیں، 6 بجے۔", "6 بجے مجھے جانا ہے۔"),
    ] {
        for (unsure, sound, late) in ways(unsure) {
            let next = Next { side: Side::Them, after_ms: 500, text, is_gone: false };
            let states = goes_on(lang, (line, unsure, sound), if late { 1_400 } else { 600 }, third, next).await;
            let names: Vec<&str> = states.iter().map(|(_, state)| state.as_str()).collect();
            if names.contains(&"clear") || !names.contains(&"checking") {
                wrong.push(format!("{third} / {text}, {sound:?}, late {late}: {states:?}"));
            }
            let end = the_end(lang, (third, unsure, sound), third, third, late).await;
            if end.line["facts"][0]["state"] != "clear" {
                wrong.push(format!("{third} in its own line, {sound:?}, late {late}: {}", end.line["facts"]));
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// The ears do not agree, and the third engine wrote one of the two with a correction behind it. That is a vote for nobody.
#[tokio::test(start_paused = true)]
async fn a_corrected_number_decides_nothing_between_two_ears() {
    for (lang, one, two, third) in [
        ("en", "I can pay 5000 riyals deposit.", "I can pay 9000 riyals deposit.", "I can pay 5000 riyals deposit, I mean 7000 riyals."),
        ("ar", "أدفع 5000 ريال عربون.", "أدفع 9000 ريال عربون.", "أدفع 5000 ريال عربون، يعني 7000 ريال."),
        ("ur", "5000 روپے کرایہ ہے۔", "9000 روپے کرایہ ہے۔", "5000 روپے کرایہ ہے، یعنی 7000 روپے۔"),
        ("en", "The price is 50 riyals.", "The price is 90 riyals.", "The price is 50 riyals, no, 70 works."),
        ("en", "The rent is 5000 riyals.", "The rent is 9000 riyals.", "The rent is 5000 riyals, no, 7000 shop rent."),
    ] {
        let end = the_end(lang, (one, "", None), two, third, false).await;
        assert_eq!((&end.states[..], end.was_clear, end.texts().len()), (&["ask".to_owned()][..], false, 2), "{third}: {}", end.line);
    }
}

/// What the person says next, and when: so many milliseconds after the end of the first line it begins, and it is here two and a half seconds later.
struct Next {
    side: Side,
    after_ms: u64,
    text: &'static str,
    /// The app takes that line back at once.
    is_gone: bool,
}

/// The states of the first fact of the first line, each with its time after that line, when `third` is what other engines write for it.
async fn goes_on(lang: &str, (line, unsure, sound): (&'static str, &str, Option<&'static str>), ear2_ms: u64, third: &'static str, next: Next) -> Vec<(u64, String)> {
    let relay = relay();
    relay.stage.does_first("mai-2.5", &[says(ear2_ms, line), says(600, next.text)]);
    // Who is asked in the place of a second ear that is late has no answer.
    let nobody = fails(0, EngineError::BadAnswer);
    for other in ["groq-whisper", "gpt-transcribe"] {
        let then = says(700, third);
        relay.stage.does_first(other, &if ear2_ms > 1_000 { vec![nobody, then, then] } else { vec![then] });
    }
    let mut app = App::new(&relay, AGAIN).await;
    app.sound = sound;
    app.line(line, lang, unsure).await;
    let ended = app.at_ms();
    app.sound = None;
    // The line comes half a second after its end.
    app.pass(next.after_ms - 500).await;
    app.line_of(next.side, next.text, lang, "").await;
    let id = app.now_shown()["id"].clone();
    if next.is_gone {
        app.send(&json!({"type": "line.gone", "call": RECORD, "at_ms": app.at_ms(), "data": {"line_id": id, "reason": "echo"}})).await;
    }
    app.pass(8_000).await;
    let mut states: Vec<(u64, String)> = Vec::new();
    for (_, message) in &app.seen {
        let Some(line) = message.pointer("/data/line").filter(|line| line["id"] == "them-1") else { continue };
        let Some(state) = line.pointer("/facts/0/state").and_then(Value::as_str) else { continue };
        if states.last().is_none_or(|(_, last)| last != state) {
            states.push((message["at_ms"].as_u64().unwrap().saturating_sub(ended), state.to_owned()));
        }
    }
    states
}

const WITH_DEPOSIT: [(&str, &str, &str, &str); 8] = [
    ("en", "The price is 5000 riyals.", "The price is 5000 riyals and the deposit is 900 riyals.", "And the deposit is 900 riyals."),
    ("en", "The price is 5000 riyals.", "The price is 5000 riyals, I mean 7000 riyals.", "I mean 7000 riyals."),
    ("en", "The price is 5000 riyals.", "The price is 5000 riyals. The deposit is 900 riyals.", "The deposit is 900 riyals and we start on Monday."),
    ("ar", "السعر 5000 ريال.", "السعر 5000 ريال والعربون 900 ريال.", "والعربون 900 ريال."),
    ("ur", "قیمت 5000 روپے ہے۔", "قیمت 5000 روپے ہے اور ایڈوانس 900 روپے۔", "اور ایڈوانس 900 روپے۔"),
    // The engine writes it in two pieces.
    ("en", "The price is 5000 riyals.", "The price is 5000 riyals, no, 7000 and 500 riyals.", "No, 7500 riyals."),
    ("ar", "السعر 5000 ريال.", "السعر 5000 ريال، لا، 7000 و500 ريال.", "لا، 7500 ريال."),
    ("ur", "قیمت 5000 روپے ہے۔", "قیمت 5000 روپے ہے، نہیں، 7000 اور 500 روپے۔", "نہیں، 7500 روپے۔"),
];

/// Ear 1 writes the second number in the next line of the same person: our user sees both, and the first one is clear, also when the red line was
/// there meanwhile.
#[tokio::test(start_paused = true)]
async fn a_second_number_in_the_next_line_of_ear_1_leaves_the_first_one_clear() {
    let mut wrong = Vec::new();
    for (lang, line, third, text) in WITH_DEPOSIT {
        for (unsure, sound) in [("5000", None), ("", Some("quiet"))] {
            // The second ear is in time; or so late that the next line is there before anybody listens again.
            // The clip ends 1.8 seconds after the line, and that is as late as the next one may begin.
            for (ear2_ms, after_ms) in [(600, 500), (600, 1_800), (1_400, 500), (3_000, 500)] {
                let next = Next { side: Side::Them, after_ms, text, is_gone: false };
                let states = goes_on(lang, (line, unsure, sound), ear2_ms, third, next).await;
                let was_red = states.iter().any(|(_, state)| state == "checking");
                let is_right = states.last().is_some_and(|(_, state)| state == "clear") && !states.iter().any(|(_, state)| state == "not_checked");
                // The next line takes two and a half seconds: only when it is there before the third engine answers nobody sees a red one.
                if !is_right || was_red != (ear2_ms < 2_500) {
                    wrong.push(format!("{third} / {text}, {sound:?}, ear 2 after {ear2_ms}, next after {after_ms}: {states:?}"));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// It has no such number, the other person says it, the app takes it back, or it comes when the six seconds are over: the first number is red and
/// never clear.
#[tokio::test(start_paused = true)]
async fn a_next_line_that_does_not_count_makes_nothing_clear() {
    let mut wrong = Vec::new();
    for (lang, line, third, text) in WITH_DEPOSIT {
        for (what, side, after_ms, text, is_gone, ear2_ms) in [
            ("no number", Side::Them, 500, "Okay.", false, 600),
            // The same digits of something else are not that number.
            ("so many people", Side::Them, 500, "We have 900 people and 7000 people here.", false, 600),
            ("so many of something", Side::Them, 500, "We have 900 laptops and 7000 laptops here.", false, 600),
            ("so many of something, for two pieces", Side::Them, 500, "We have 900 laptops and 7500 laptops and 7000 people here.", false, 600),
            ("the other person", Side::Me, 500, text, false, 600),
            // The third engine heard 1.8 seconds more than the line, so it has nothing of this one.
            ("begins when the clip is over", Side::Them, 1_900, text, false, 600),
            ("too late", Side::Them, 5_000, text, false, 600),
            ("taken back before anybody listens again", Side::Them, 500, text, true, 3_000),
            // The third engine answers 700 ms after the second ear.
            ("taken back while the third engine listens", Side::Them, 500, text, true, 1_900),
        ] {
            let states = goes_on(lang, (line, "5000", None), ear2_ms, third, Next { side, after_ms, text, is_gone }).await;
            let names: Vec<&str> = states.iter().map(|(_, state)| state.as_str()).collect();
            if names.contains(&"clear") || !names.contains(&"checking") {
                wrong.push(format!("{what}: {third} / {text}: {states:?}"));
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// Two numbers of one line, each with another one behind it. Each of them is clear only when ear 1 has its own one too: the percent has no coin, so
/// only ear 1's own line can say it.
#[tokio::test(start_paused = true)]
async fn two_numbers_of_one_line_wait_for_the_next_line_each_for_its_own() {
    let line = "The price is 5000 riyals and we take 15 percent.";
    let third = "The price is 5000 riyals and we take 15 percent, I mean 7000 riyals and 50 percent.";
    for (line, text, want) in [
        (line, "I mean 7000 riyals and 50 percent.", ["clear", "not_checked"]),
        (line, "I mean 7000 riyals.", ["clear", "not_checked"]),
        (line, "50 percent.", ["not_checked", "not_checked"]),
        (line, "Okay.", ["not_checked", "not_checked"]),
        ("The price is 5000 riyals and we take 15 percent, I mean 50 percent.", "Okay.", ["not_checked", "clear"]),
        (third, "Okay.", ["clear", "clear"]),
    ] {
        let relay = relay();
        relay.stage.does_first("mai-2.5", &[says(600, line), says(600, text)]);
        for other in ["groq-whisper", "gpt-transcribe"] {
            relay.stage.does(other, says(700, third));
        }
        let mut app = App::new(&relay, AGAIN).await;
        app.sound = Some("quiet");
        app.line(line, "en", "").await;
        app.sound = None;
        app.line(text, "en", "").await;
        app.pass(8_000).await;
        let first = app.seen.iter().rev().filter_map(|(_, message)| message.pointer("/data/line")).find(|line| line["id"] == "them-1").expect("the first line");
        let states = [&first["facts"][0]["state"], &first["facts"][1]["state"]];
        assert_eq!(states, want, "{text}: {first}");
    }
}

/// The line itself is taken back, or the person hangs up, while its number waits for the next one: nothing more is said about it.
#[tokio::test(start_paused = true)]
async fn a_line_that_goes_away_while_it_waits_is_never_clear() {
    let (_, line, third, text) = WITH_DEPOSIT[0];
    let relay = relay();
    relay.stage.does("mai-2.5", says(600, line));
    for other in ["groq-whisper", "gpt-transcribe"] {
        relay.stage.does(other, says(700, third));
    }
    let mut app = App::new(&relay, AGAIN).await;
    app.line(line, "en", "5000").await;
    let id = app.now_shown()["id"].clone();
    app.pass(2_500).await;
    assert_eq!(names(&app).last().map(String::as_str), Some("checking"), "it waits: {:?}", app.states());
    app.send(&json!({"type": "line.gone", "call": RECORD, "at_ms": app.at_ms(), "data": {"line_id": id, "reason": "echo"}})).await;
    app.line(text, "en", "").await;
    app.pass(8_000).await;
    let says_clear = |(_, message): &&(u64, Value)| message.pointer("/data/line/id") == Some(&id) && message.pointer("/data/line/facts/0/state") == Some(&json!("clear"));
    assert_eq!(app.seen.iter().filter(says_clear).count(), 0);
}

/// The times of an engine's words go the whole way, from the word times of ear 1 and the clip of the ring to the end of the check: what stands at
/// the very moment of the number in doubt is what counts.
#[tokio::test(start_paused = true)]
async fn the_moment_of_a_number_says_which_one_it_is() {
    // Ear 1 heard the number in the first 400 ms of its line, or from 1,200 to 1,600; a clip begins 300 ms before the line.
    let mut wrong = Vec::new();
    for (lang, line, from, unsure, third, want) in [
        // Also a second later: ear 1 has not written the 900.
        ("en", "5000 riyals is the price.", 0, "5000", "|300 5000 riyals is the price |1300 and the rest 900.", "not_checked"),
        ("en", "5000 riyals is the price.", 0, "5000", "|300 5000 riyals and the rest 900.", "not_checked"),
        ("en", "5000 riyals is the price.", 0, "5000", "5000 riyals is the price and the rest 900.", "not_checked"),
        ("en", "5000 riyals is the price.", 0, "5000", "|300 5000 riyals, |1000 let me check, |1900 7000 riyals.", "not_checked"),
        ("en", "Now the price is 5000 riyals.", 1_200, "5000", "|0 5000 riyals |1500 6000 riyals.", "ask"),
        ("ar", "السعر عندنا الآن 5000 ريال.", 1_200, "5000", "|0 5000 ريال |1500 6000 ريال.", "ask"),
        ("ur", "قیمت اب تو 5000 روپے ہے۔", 1_200, "5000", "|0 5000 روپے |1500 6000 روپے ہے۔", "ask"),
    ] {
        for (unsure, sound, late) in ways(unsure) {
            let relay = relay();
            relay.stage.does("mai-2.5", says(if late { 1_400 } else { 600 }, line));
            let nobody = fails(0, EngineError::BadAnswer);
            for (other, does) in [("groq-whisper", says(700, third)), ("gpt-transcribe", fails(700, EngineError::BadAnswer))] {
                relay.stage.does_first(other, &if late { vec![nobody, does, does] } else { vec![does] });
            }
            let mut app = App::new(&relay, AGAIN).await;
            app.sound = sound;
            // The words before the number share the time until then.
            let before = line.split_whitespace().position(|word| word == "5000").unwrap() as u64;
            app.said = (0..line.split_whitespace().count() as u64)
                .map(|n| if n < before { from * n / before } else { from + (n - before) * 200 })
                .map(|at| [at, at + 200])
                .collect();
            app.line(line, lang, unsure).await;
            app.pass(10_000).await;
            let states = names(&app);
            let is_red = states.contains(&"checking".to_owned());
            if states.last().map(String::as_str) != Some(want) || !is_red {
                wrong.push(format!("{line} / {third}, {sound:?}, late {late}: {states:?} {}", shown(&app)));
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// The other price of a line stands in the answer too, and it is not the one that is asked.
#[tokio::test(start_paused = true)]
async fn another_fee_beside_the_same_rent_is_asked() {
    let line = "The rent is 5000 riyals and the fee is 600 riyals now.";
    let third = "The rent is 5000 riyals and the fee for 2 shops is 700 riyals now.";
    for late in [false, true] {
        let end = the_end_with("en", (line, "600", None), line, [third, line], late).await;
        assert_eq!((end.states.last().unwrap().as_str(), end.was_red, end.was_clear), ("ask", true, false), "late {late}: {}", end.line);
        assert_eq!(end.texts(), ["600 riyals", "700 riyals"], "late {late}: {}", end.line);
    }
}

/// "8000 riyals and 900" is a "no" to 4000 and no yes for 8,000: it may be 8,900. So two engines that both write it make nothing clear, whether
/// the two ears did not agree, or there was one ear only and our user wants to have it heard again. 4000 and 6000 sound like no other number, so
/// one vote more would be enough.
#[tokio::test(start_paused = true)]
async fn two_engines_with_the_same_piece_of_a_price_make_nothing_clear() {
    let mut wrong = Vec::new();
    for (lang, one, unsure, two, third) in [
        ("en", "The price is 4000 riyals.", "4000", "The price is 6000 riyals.", "The price is 8000 riyals and 900."),
        ("en", "The price is 4000.", "4000.", "The price is 6000.", "The price is 8000 and 900 dirhams."),
        ("en", "It takes 4 years.", "4", "It takes 6 years.", "It takes 8 years and 6 months."),
        ("ar", "السعر 4000 ريال.", "4000", "السعر 6000 ريال.", "السعر 8000 ريال و900."),
        ("ur", "قیمت 4000 روپے ہے۔", "4000", "قیمت 6000 روپے ہے۔", "قیمت 8000 روپے اور 900 ہے۔"),
    ] {
        // Ear 2 hears it again, and another company: both write it, or only one of them does and the other one has the plain number.
        let plain = match lang {
            "en" if one.contains("riyals") => "The price is 8000 riyals.",
            "en" if one.contains("years") => "It takes 8 years.",
            "en" => "The price is 8000.",
            "ar" => "السعر 8000 ريال.",
            _ => "قیمت 8000 روپے ہے۔",
        };
        for (again, other) in [(third, third), (plain, third), (third, plain)] {
            let relay = relay();
            two_heard(&relay, again, other);
            relay.stage.does_first("mai-2.5", &[says(600, two), says(700, again)]);
            let mut app = App::new(&relay, AGAIN).await;
            app.line(one, lang, "").await;
            app.pass(10_000).await;
            let states = names(&app);
            if states.contains(&"clear".to_owned()) || states.last().unwrap() != "ask" {
                wrong.push(format!("{one} / {two} / {again} / {other}: {states:?} {}", shown(&app)));
            }
        }
        // One ear, and our user asks.
        let relay = relay();
        let mut app = App::new(&relay, AGAIN).await;
        app.line(one, lang, unsure).await;
        app.pass(8_000).await;
        for engine in ["mai-2.5", "groq-whisper"] {
            relay.stage.does(engine, says(700, third));
        }
        let at = app.now_shown()["facts"][0]["in_shown"].clone();
        app.command("line.listen_again", json!({"line_id": "them-1", "at": at})).await;
        app.pass(5_000).await;
        let states = names(&app);
        if states.contains(&"clear".to_owned()) || !states.contains(&"checking".to_owned()) {
            wrong.push(format!("{one} / one ear / {third}: {states:?} {}", shown(&app)));
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// "4000 and 5" with nothing behind the 5 that is counted may be 4,005: nobody has confirmed the 4,000.
#[tokio::test(start_paused = true)]
async fn a_small_number_that_counts_nothing_may_be_a_piece_of_the_price() {
    let mut wrong = Vec::new();
    for (lang, line) in [
        ("en", "The rent is 4000 and 5."),
        ("en", "The rent is 4000 and 5 now."),
        ("en", "The rent is 4000 and 5, and the shops are ready."),
        ("en", "The rent is 4000 and 5 monthly."),
        ("en", "The rent is 4000 and 5 exactly."),
        ("en", "The rent is 4000 and 5 sir."),
        ("en", "The rent is 4000 and 5 thanks."),
        ("ar", "الإيجار 4000 و5 شهريا."),
        ("ur", "کرایہ 4000 اور 5 بنتا ہے۔"),
        ("ar", "الإيجار 4000 و5."),
        ("ar", "الإيجار 4000 و5 الآن."),
        ("ur", "کرایہ 4000 اور 5 ہے۔"),
        ("ur", "کرایہ 4000 اور 5۔"),
    ] {
        for (unsure, sound, late) in ways("4000") {
            let end = the_end(lang, (line, unsure, sound), line, line, late).await;
            if !end.was_red || end.states[0] != "not_checked" {
                wrong.push(format!("{line}, {sound:?}, late {late}: {:?}, red {}", end.states, end.was_red));
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// "At 5" and "at 5 pm" are one time, whoever wrote the "pm". "5 am" beside "5 pm" is another one.
#[tokio::test(start_paused = true)]
async fn a_time_with_and_without_its_half_of_the_day_is_one_time() {
    let mut wrong = Vec::new();
    for (lang, short, unsure, long, other) in [
        ("en", "We meet at 5 then.", "5", "We meet at 5 pm then.", "We meet at 5 am then."),
        ("en", "We meet at 5 then.", "5", "We meet at 5 pm then.", "We meet at 9 pm then."),
        ("en", "We meet at 5 then.", "5", "We meet at 5 then.", "We meet at 9 then."),
        ("en", "We meet at 5:30 then.", "5:30", "We meet at 5:30 pm then.", "We meet at 5:30 am then."),
        ("ar", "نلتقي الساعة 5 إن شاء الله.", "5", "نلتقي الساعة 5 مساء إن شاء الله.", "نلتقي الساعة 5 صباحا إن شاء الله."),
        ("ur", "ہم 5 بجے ملیں گے۔", "5", "ہم شام 5 بجے ملیں گے۔", "ہم صبح 5 بجے ملیں گے۔"),
    ] {
        for (unsure, sound, late) in ways(unsure) {
            for (one, two, third, is_one) in
                [(short, long, long, true), (long, short, long, true), (short, long, short, true), (short, short, long, true), (short, long, other, false), (long, long, other, false)]
            {
                let end = the_end(lang, (one, unsure, sound), two, third, late).await;
                if is_one == end.was_red || is_one != end.was_clear {
                    wrong.push(format!("{one} / {two} / {third}, {sound:?}, late {late}: {:?}, red {}, {:?}", end.states, end.was_red, end.texts()));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// Ear 1 wrote two pieces without a coin and ear 2 the whole price with it. The question has the words of ear 2, and its coin.
#[tokio::test(start_paused = true)]
async fn the_question_about_two_pieces_keeps_the_coin_of_the_other_ear() {
    for (lang, pieces, unsure, whole, unit, wanted) in [
        ("en", "The price is 5000 and 600 now.", "600", "The price is 5,600 dirhams now.", "dirham", ["5,600 dirhams", "5000 and 600"]),
        ("ar", "السعر 5000 و600 الآن.", "و600", "السعر 5,600 درهم الآن.", "dirham", ["5,600 درهم", "5000 و600"]),
        ("ur", "قیمت 5000 اور 600 ہے۔", "600", "قیمت 5,600 درہم ہے۔", "dirham", ["5,600 درہم", "5000 اور 600"]),
    ] {
        for (unsure, sound, late) in ways(unsure) {
            let end = the_end(lang, (pieces, unsure, sound), whole, whole, late).await;
            assert_eq!((end.states[0].as_str(), end.texts()), ("ask", wanted.to_vec()), "{sound:?}, late {late}: {}", end.line);
            assert_eq!(end.last()["readings"][0]["unit"], unit, "{sound:?}, late {late}: {}", end.line);
        }
    }
}

/// Ear 1 left the coin out, ear 2 wrote riyals and the third one dollars. The question has both coins, as it has when ear 1 wrote the riyals.
#[tokio::test(start_paused = true)]
async fn the_question_has_both_coins_also_when_ear_1_wrote_none() {
    let mut wrong = Vec::new();
    for (lang, bare, riyals, dollars, unsure, [riyal, dollar]) in [
        ("en", "The rent is 4000 now.", "The rent is 4000 riyals now.", "The rent is 4000 dollars now.", "4000", ["riyals", "dollars"]),
        ("ar", "الإيجار 4000 الآن.", "الإيجار 4000 ريال الآن.", "الإيجار 4000 دولار الآن.", "4000", ["ريال", "دولار"]),
        ("ur", "کرایہ اب 4000 ہے۔", "کرایہ اب 4000 ریال ہے۔", "کرایہ اب 4000 ڈالر ہے۔", "4000", ["ریال", "ڈالر"]),
    ] {
        for (one, two) in [(bare, riyals), (riyals, bare), (riyals, riyals)] {
            for (unsure, sound, late) in ways(unsure) {
                let end = the_end(lang, (one, unsure, sound), two, dollars, late).await;
                let texts = end.texts();
                let has_both = texts.len() == 2 && texts[0].contains(riyal) && texts[1].contains(dollar);
                if end.states != ["ask"] || end.was_clear || !has_both {
                    wrong.push(format!("{one} / {two}, {sound:?}, late {late}: {:?} {texts:?}, red {}", end.states, end.was_red));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// Made-up lines, always the same ones: a price in all the ways that engines write it, for each ear its own way.
struct MadeUp {
    seed: u64,
    lang: &'static str,
}

impl MadeUp {
    fn below(&mut self, most: usize) -> usize {
        self.seed = self.seed.wrapping_mul(6_364_136_223_846_793_005).wrapping_add(1_442_695_040_888_963_407);
        ((self.seed >> 33) as usize) % most
    }

    fn one_of<T: Copy>(&mut self, list: &[T]) -> T {
        list[self.below(list.len())]
    }

    /// A price that can be written in two pieces.
    fn price(&mut self) -> u32 {
        match self.below(4) {
            0 => (1 + self.below(9) as u32) * 100 + self.one_of(&[15, 20, 40, 50, 75]),
            1 => (2 + self.below(8) as u32) * 1_000 + (1 + self.below(9) as u32) * 100,
            _ => ((1 + self.below(9) as u32) * 100 + self.one_of(&[15, 20, 25, 40, 50, 60])) * 1_000,
        }
    }

    /// The price as an ear writes it, and whether it is in two pieces.
    fn written(&mut self, price: u32) -> (String, bool) {
        let (and, thousand) = match self.lang {
            "ar" => (" و", "ألف"),
            "ur" => (" اور ", "ہزار"),
            _ => (" and ", "thousand"),
        };
        let commas = |n: u32| if n < 1_000 { n.to_string() } else { format!("{},{:03}", n / 1_000, n % 1_000) };
        let hundreds = |n: u32| (n / 100 * 100, n % 100);
        match (price, self.below(5)) {
            (100_000.., 0) => {
                let (first, last) = hundreds(price / 1_000);
                (format!("{first}{and}{last} {thousand}"), true)
            }
            (100_000.., 1) => (format!("{} {thousand}", price / 1_000), false),
            (1_000..100_000, 0 | 1) => (format!("{}{and}{}", price / 1_000 * 1_000, price % 1_000), true),
            (..1_000, 0) => {
                let (first, last) = hundreds(price);
                (format!("{first}{and}{last}"), true)
            }
            (_, 2) => (price.to_string(), false),
            _ => (commas(price), false),
        }
    }

    /// A line with `price` as this ear wrote it, now and then without its coin. `beside`: one more number that everybody hears.
    fn line(&mut self, price: u32, coin: &str, beside: Option<&str>, frame: usize) -> (&'static str, bool) {
        let (price, is_in_two) = self.written(price);
        let price = if self.below(5) == 0 { price } else { format!("{price} {coin}") };
        let old = beside.unwrap_or_default();
        let line = match (self.lang, beside.is_some(), frame) {
            ("en", false, 0) => format!("The price is {price} now."),
            ("en", false, _) => format!("So for the whole shop we said {price} and that is all."),
            ("en", true, 0) => format!("The old price was {old}, now it is {price} for you."),
            ("en", true, _) => format!("We take {old} pieces and the price is {price} for you."),
            ("ar", false, 0) => format!("السعر {price} الآن."),
            ("ar", false, _) => format!("يعني للمحل كامل قلنا {price} وهذا كل شيء."),
            ("ar", true, 0) => format!("السعر القديم كان {old} والآن صار {price} لك."),
            ("ar", true, _) => format!("نأخذ {old} قطعة والسعر {price} لك."),
            (_, false, 0) => format!("قیمت اب {price} ہے۔"),
            (_, false, _) => format!("تو پوری دکان کے لیے ہم نے {price} کہا تھا۔"),
            (_, true, 0) => format!("پرانی قیمت {old} تھی اور اب {price} ہے۔"),
            (_, true, _) => format!("ہم {old} عدد لیں گے اور قیمت {price} ہے۔"),
        };
        (line.leak(), is_in_two)
    }
}

/// `count` made-up lines go the whole way: whatever the engines write, no number is clear that no ear wrote as it stands, no other number than the
/// one that both ears heard, and nothing that stands in two pieces or two times. A plain price that all three heard is clear and never red.
async fn made_up_lines(lang: &'static str, seed: u64, count: usize) {
    let mut make = MadeUp { seed, lang };
    let coins: &[&str] = match lang {
        "ar" => &["ريال", "درهم", "دولار"],
        "ur" => &["ریال", "درہم", "روپے"],
        _ => &["riyals", "dirhams", "dollars"],
    };
    let (mut wrong, mut clear, mut asked) = (Vec::new(), 0, 0);
    for n in 0..count {
        let (price, coin, frame) = (make.price(), make.one_of(coins), make.below(2));
        let mut other = make.price();
        while other == price {
            other = make.price();
        }
        // The same number once more in the line, another one, or none.
        let same = make.written(price).0;
        let beside = match make.below(6) {
            0 => Some(same.as_str()),
            1 => Some("37"),
            _ => None,
        };
        let (of_two, of_three) = (make.below(5) == 0, make.below(3) == 0);
        let (one, one_in_two) = make.line(price, coin, beside, frame);
        let (two, two_in_two) = make.line(if of_two { other } else { price }, coin, beside, frame);
        let (third, third_in_two) = make.line(if of_three { other } else { price }, coin, beside, frame);
        let late = make.below(2) == 0;
        let end = the_end(lang, (one, "", Some("quiet")), two, third, late).await;
        let mut say = |what: &str| wrong.push(format!("{n}: {what}\n  {one}\n  {two}\n  {third}\n  late {late}, red {}: {}", end.was_red, end.line["facts"]));
        let is_plain = !one_in_two && !two_in_two && beside.is_none_or(|beside| beside == "37");
        for fact in end.line["facts"].as_array().unwrap().iter().filter(|fact| fact["state"] == "clear") {
            let value = fact["value"].as_f64().unwrap();
            let stands = |text: &str| {
                let all = madad_core::key_facts::read(text, Some(lang));
                all.iter().any(|own| own.value.num() == Some(value) && own.pieces.is_none())
            };
            clear += 1;
            if ![one, two].into_iter().any(stands) {
                say("clear, and no ear wrote it");
            }
            if value != 37.0 && !of_two && value != f64::from(price) {
                say("clear, and the ears heard another one");
            }
            if value != 37.0 && !is_plain {
                say("clear in two pieces or two times");
            }
            if value != 37.0 && !of_two && of_three {
                say("clear, and the third one heard another one");
            }
        }
        if is_plain && !of_two && !of_three {
            if end.was_red {
                say("red for nothing");
            }
            if !third_in_two && end.last()["state"] != "clear" {
                say("plain, and not clear");
            }
        }
        asked += usize::from(end.states.iter().any(|state| state == "ask"));
    }
    assert!(wrong.is_empty(), "{} of {count}:\n{}", wrong.len(), wrong[..wrong.len().min(12)].join("\n"));
    // It is no proof when nothing is ever clear or asked.
    assert!(clear > count / 5 && asked > count / 5, "{clear} clear, {asked} asked of {count}");
}

/// `count` made-up lines whose third ear has the ears' own number as one piece of another one, at the start, in the middle and at the end of the
/// line: no yes, so the number is red and never clear.
async fn made_up_pieces_of_another_number(lang: &'static str, seed: u64, count: usize) {
    let mut make = MadeUp { seed, lang };
    let (and, thousand, years, months, coins): (_, _, _, _, &[&str]) = match lang {
        "ar" => (" و", "ألف", "سنوات", "أشهر", &["ريال", "درهم", "دولار"]),
        "ur" => (" اور ", "ہزار", "سال", "مہینے", &["ریال", "درہم", "روپے"]),
        _ => (" and ", "thousand", "years", "months", &["riyals", "dirhams", "dollars"]),
    };
    let mut wrong = Vec::new();
    for n in 0..count {
        let (big, small, coin) = (2 + make.below(8), 1 + make.below(9), make.one_of(coins));
        let ten = make.one_of(&[20, 40, 50, 60]);
        // The two pieces, and what the number has behind it.
        let (first, last, behind) = match make.below(4) {
            0 | 1 => (format!("{big}000"), format!("{small}00"), coin.to_owned()),
            2 => (format!("{small}00"), format!("{ten} {thousand}"), coin.to_owned()),
            _ => (format!("{} {years}", 3 + make.below(7)), (3 + make.below(7)).to_string(), months.to_owned()),
        };
        let is_time = behind == months;
        // "and", "plus" or a comma, and now and then the coin behind the first piece too, or only there.
        let and = match (lang, make.below(4), is_time) {
            ("en", 0, _) => " plus ",
            ("ur", 0, true) => "، ",
            ("en", 1, true) => ", ",
            _ => and,
        };
        let whole = match (is_time || last.contains(' '), make.below(3)) {
            (false, 0) => format!("{first} {behind}{and}{last}"),
            (false, 1) => format!("{first} {behind}{and}{last} {behind}"),
            _ => format!("{first}{and}{last} {behind}"),
        };
        let is_first = make.below(2) == 0;
        let own = match (is_first, make.below(2)) {
            (true, 0) if behind != months => format!("{first} {behind}"),
            (true, _) => first,
            (false, _) => format!("{last} {behind}"),
        };
        let (from, to) = match (lang, make.below(6)) {
            (_, 0) => ("", "."),
            ("en", 1) => ("", " is what we said."),
            ("en", 2) => ("We said ", "."),
            ("en", 3) => ("We said ", " now."),
            ("en", 4) => ("So for the whole shop we said ", " and that is all of it."),
            ("en", _) => ("So for the whole shop we said ", "."),
            ("ar", 1) => ("", " هذا السعر."),
            ("ar", 2) => ("قلنا ", "."),
            ("ar", 3) => ("قلنا ", " الآن."),
            ("ar", 4) => ("يعني للمحل كامل قلنا ", " وهذا كل شيء."),
            ("ar", _) => ("يعني للمحل كامل قلنا ", "."),
            (_, 1) => ("", " کہا تھا۔"),
            (_, 2) => ("ہم نے کہا ", "۔"),
            (_, 3) => ("ہم نے کہا ", " ہے۔"),
            (_, 4) => ("تو پوری دکان کے لیے ہم نے ", " کہا تھا اور بس۔"),
            (_, _) => ("تو پوری دکان کے لیے ہم نے کہا ", "۔"),
        };
        let line = |number: &str| -> &'static str { format!("{from}{number}{to}").leak() };
        let (own, third, late) = (line(&own), line(&whole), make.below(2) == 0);
        let end = the_end(lang, (own, "", Some("quiet")), own, third, late).await;
        if !end.was_red || end.was_clear {
            wrong.push(format!("{n}: {own} / {third}, late {late}: {:?}, red {}", end.states, end.was_red));
        }
    }
    assert!(wrong.is_empty(), "{} of {count}:\n{}", wrong.len(), wrong[..wrong.len().min(20)].join("\n"));
}

#[tokio::test(start_paused = true)]
async fn a_piece_of_another_number_is_never_a_yes_in_english() {
    made_up_pieces_of_another_number("en", 7, 400).await;
}

#[tokio::test(start_paused = true)]
async fn a_piece_of_another_number_is_never_a_yes_in_arabic() {
    made_up_pieces_of_another_number("ar", 77, 400).await;
}

#[tokio::test(start_paused = true)]
async fn a_piece_of_another_number_is_never_a_yes_in_urdu() {
    made_up_pieces_of_another_number("ur", 777, 400).await;
}

#[tokio::test(start_paused = true)]
async fn made_up_english_lines_are_never_clear_with_a_number_that_nobody_wrote_a() {
    made_up_lines("en", 11, 350).await;
}

#[tokio::test(start_paused = true)]
async fn made_up_english_lines_are_never_clear_with_a_number_that_nobody_wrote_b() {
    made_up_lines("en", 1111, 350).await;
}

#[tokio::test(start_paused = true)]
async fn made_up_arabic_lines_are_never_clear_with_a_number_that_nobody_wrote_a() {
    made_up_lines("ar", 22, 350).await;
}

#[tokio::test(start_paused = true)]
async fn made_up_arabic_lines_are_never_clear_with_a_number_that_nobody_wrote_b() {
    made_up_lines("ar", 2222, 350).await;
}

#[tokio::test(start_paused = true)]
async fn made_up_urdu_lines_are_never_clear_with_a_number_that_nobody_wrote_a() {
    made_up_lines("ur", 33, 350).await;
}

#[tokio::test(start_paused = true)]
async fn made_up_urdu_lines_are_never_clear_with_a_number_that_nobody_wrote_b() {
    made_up_lines("ur", 3333, 350).await;
}
