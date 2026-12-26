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

/// "5000 and 600 dirhams" is 5,600 when the other ear wrote it in one. It is one price then, and gets one check.
#[tokio::test(start_paused = true)]
async fn a_price_that_one_ear_wrote_in_two_gets_its_check_too() {
    let mut wrong = Vec::new();
    for (lang, (pieces, unsure), whole, other) in [
        (
            "en",
            ("The price is 5000 and 600 dirhams.", "600"),
            "The price is 5,600 dirhams.",
            "The price is 5,900 dirhams.",
        ),
        (
            "ar",
            ("السعر 5000 و600 درهم.", "و600"),
            "السعر 5,600 درهم.",
            "السعر 5,900 درهم.",
        ),
        (
            "ur",
            ("قیمت 5000 اور 600 درہم ہے۔", "600"),
            "قیمت 5,600 درہم ہے۔",
            "قیمت 5,900 درہم ہے۔",
        ),
    ] {
        for third in [(whole, "clear"), (other, "ask")] {
            for ((one, unsure), two) in [((pieces, unsure), whole), ((whole, "5,600"), pieces)] {
                wrong.extend(gets_the_quiet_check(lang, (one, unsure), two, third).await);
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

/// When nobody answers the check, the line ends as it does when both ears wrote the price in the same way. Without the right to listen
/// again, or with the checks off, nobody is asked.
#[tokio::test(start_paused = true)]
async fn a_check_that_nobody_answers_or_that_is_not_allowed_ends_the_same_however_the_price_is_written() {
    for late in [false, true] {
        for (rights, asked) in [(AGAIN, None), (EAR2, Some(if late { 2 } else { 1 }))] {
            let mut ends = Vec::new();
            for (one, unsure, two) in [
                ("The rent is 4000 riyals now.", "4000", "The rent is 4000 riyals now."),
                ("The rent is 4000 now.", "4000", "The rent is 4000 riyals now."),
                ("The rent is 4000 riyals now.", "4000", "The rent is 4000 now."),
                ("The price is 5000 and 600 dirhams.", "600", "The price is 5,600 dirhams."),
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
                ends.push((names(&app).last().unwrap().clone(), who));
            }
            assert!(ends.iter().all(|end| *end == ends[0]), "late {late}, {rights:?}: {ends:?}");
        }
    }
}

/// A line with several numbers goes the whole way. `sound` or `unsure`: why a third engine listens. The states of its facts at the end, and
/// whether one of them was in doubt on the way.
async fn after_the_check(
    lang: &str,
    (one, unsure, sound): (&'static str, &str, Option<&'static str>),
    two: &'static str,
    third: &'static str,
    late: bool,
) -> (Vec<String>, bool, Value) {
    let relay = relay();
    relay
        .stage
        .does("mai-2.5", says(if late { 1_400 } else { 600 }, two));
    let nobody = fails(0, EngineError::BadAnswer);
    for other in ["groq-whisper", "gpt-transcribe"] {
        let then = says(700, third);
        let does = if late { vec![nobody, then, then] } else { vec![then] };
        relay.stage.does_first(other, &does);
    }
    let mut app = App::new(&relay, AGAIN).await;
    app.sound = sound;
    app.line(one, lang, unsure).await;
    app.pass(10_000).await;
    let line = app.now_shown();
    let facts = line["facts"].as_array().unwrap();
    let states = facts.iter().map(|fact| fact["state"].as_str().unwrap().to_owned());
    let of_all = app.seen.iter().filter_map(|(_, message)| message.pointer("/data/line/facts")?.as_array());
    let was_red = of_all.flatten().any(|fact| fact["state"] == "checking");
    (states.collect(), was_red, line.clone())
}

/// "4000 pieces, 4000 riyals": two numbers with one value beside each other, and one ear began its line with more words than the other. What
/// the third engine heard as the price is no word about the pieces.
#[tokio::test(start_paused = true)]
async fn a_price_beside_the_same_number_is_not_taken_for_it() {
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
            for (third, wanted) in [
                (price, ["clear", "ask"]),
                (pieces, ["ask", "clear"]),
                (long, ["clear", "clear"]),
            ] {
                for (sound, unsure) in [(None, unsure), (Some("quiet"), "")] {
                    for late in [false, true] {
                        let ear1 = (one, unsure, sound);
                        let (states, _, line) = after_the_check(lang, ear1, two, third, late).await;
                        // Behind the two numbers of "5 boxes for 5 riyals each" stands the "each".
                        if states[..2] != wanted {
                            wrong.push(format!("{one} / {two} / {third}, {sound:?}, late {late}: {line}"));
                        }
                    }
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// "The old price was 5,600, now it is 5000 and 600 dirhams": the number in two pieces is the new price, and the old one is not taken for it.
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
            for (third, wanted) in [
                (whole, ["clear", "clear"]),
                (other, ["clear", "ask"]),
                (other_pieces, ["clear", "ask"]),
            ] {
                for (sound, unsure) in [(None, unsure), (Some("quiet"), "")] {
                    for late in [false, true] {
                        let ear1 = (one, unsure, sound);
                        let (states, _, line) = after_the_check(lang, ear1, two, third, late).await;
                        let other = json!((wanted[1] == "ask").then_some(5_900));
                        if states != wanted || line["facts"][1]["readings"][1]["value"] != other {
                            wrong.push(format!("{one} / {two} / {third}, {sound:?}, late {late}: {line}"));
                        }
                    }
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
}

/// The third engine writes the number in two pieces too, or without its coin. It has a vote like everybody.
#[tokio::test(start_paused = true)]
async fn a_third_engine_that_writes_two_pieces_or_no_coin_has_a_vote_too() {
    let mut wrong = Vec::new();
    for (lang, [pieces, whole], [other_pieces, other], [bare_pieces, bare], [unsure, bare_unsure]) in [
        (
            "en",
            ["The price is 5000 and 600 dirhams now.", "The price is 5,600 dirhams now."],
            ["The price is 5000 and 900 dirhams now.", "The price is 5,900 dirhams now."],
            ["The price is 5000 and 600 now.", "The price is 5,600 now."],
            ["600", "5,600"],
        ),
        (
            "ar",
            ["السعر 5000 و600 درهم الآن.", "السعر 5,600 درهم الآن."],
            ["السعر 5000 و900 درهم الآن.", "السعر 5,900 درهم الآن."],
            ["السعر 5000 و600 الآن.", "السعر 5,600 الآن."],
            ["و600", "5,600"],
        ),
        (
            "ur",
            ["قیمت 5000 اور 600 درہم ہے۔", "قیمت 5,600 درہم ہے۔"],
            ["قیمت 5000 اور 900 درہم ہے۔", "قیمت 5,900 درہم ہے۔"],
            ["قیمت 5000 اور 600 ہے۔", "قیمت 5,600 ہے۔"],
            ["600", "5,600"],
        ),
    ] {
        for (one, unsure, two) in [
            (pieces, unsure, whole),
            (whole, bare_unsure, pieces),
            (bare_pieces, unsure, whole),
            (whole, bare_unsure, bare_pieces),
            (pieces, unsure, bare),
            (bare, bare_unsure, pieces),
        ] {
            for third in [(pieces, "clear"), (other_pieces, "ask"), (other, "ask")] {
                wrong.extend(gets_the_quiet_check(lang, (one, unsure), two, third).await);
            }
        }
    }
    assert!(wrong.is_empty(), "{}:\n{}", wrong.len(), wrong.join("\n"));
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
            ["5,600 dirhams", "5,600 dollars"],
        ),
        (
            "en",
            "The price is 5000 and 600 now.",
            "The price is 5,600 now.",
            "The price is 5,900 now.",
            ["5,600", "5,900"],
        ),
        (
            "ar",
            "السعر ٥٠٠٠ و٦٠٠ درهم الآن.",
            "السعر ٥٦٠٠ درهم الآن.",
            "السعر ٥٩٠٠ درهم الآن.",
            ["5,600 درهم", "5,900 درهم"],
        ),
        (
            "en",
            "The price is 5,600 dirhams now.",
            "The price is 5,600 dirhams now.",
            "The price is 5000 and 900 dirhams now.",
            ["5,600 dirhams", "5,900 dirhams"],
        ),
        (
            "en",
            "The price is 5,600.",
            "The price is 5,600.",
            "The price is 5000 and 900.",
            ["5,600", "5,900"],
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

/// "5000 and 900" of the third engine are two numbers when the two ears heard two, and no vote when it heard one number more than they did.
#[tokio::test(start_paused = true)]
async fn two_numbers_of_a_third_engine_are_one_only_where_the_ears_have_one() {
    let two_facts = "The rent is 5000, the fee is 600 dirhams.";
    let price = "The price is 5,600 dirhams now.";
    for (line, unsure, third, wanted, readings) in [
        (two_facts, "600", "The rent is 5000 and 900 dirhams.", "ask", vec![600, 900]),
        (price, "5,600", "The price is 7,000, no, 5000 and 900 dirhams now.", "not_checked", vec![5_600]),
        (price, "5,600", "The price is 7,000 or 5000 and 900 dirhams now.", "not_checked", vec![5_600]),
        (
            "So for the whole shop the price is 5,600 dirhams now as we said.",
            "5,600",
            "So for the whole shop the price is 7,000, 5000 and 900 dirhams now as we said.",
            "not_checked",
            vec![5_600],
        ),
        // What stands behind the line belongs to the next one. The number is not cut in the middle.
        (price, "5,600", "The price is 5000 and 900 dirhams, 7,000 dirhams now.", "ask", vec![5_600, 5_900]),
    ] {
        for late in [false, true] {
            let (states, was_red, shown) = after_the_check("en", (line, unsure, None), line, third, late).await;
            assert_eq!((states.last().unwrap().as_str(), was_red), (wanted, true), "late {late}: {shown}");
            let fact = shown["facts"].as_array().unwrap().last().unwrap();
            let values = fact["readings"].as_array().unwrap().iter().map(|one| one["value"].clone());
            assert_eq!(values.collect::<Vec<_>>(), readings, "late {late}: {shown}");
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

/// The same value stands in the line two times. The third engine is asked about the one that ear 1 was not sure of.
#[tokio::test(start_paused = true)]
async fn of_two_prices_with_one_value_the_right_one_is_checked() {
    let (one, two) = (
        "We make 4000 pieces and the rent is 4000 now.",
        "We make 4000 pieces and the rent is 4000 riyals now.",
    );
    for (one, two, third, wanted) in [
        (one, two, "We make 4000 pieces and the rent is 6000 riyals now.", ["clear", "ask"]),
        (two, one, "We make 4000 pieces and the rent is 6000 riyals now.", ["clear", "ask"]),
        (one, two, "We make 6000 pieces and the rent is 4000 riyals now.", ["ask", "clear"]),
        (two, one, "We make 6000 pieces and the rent is 4000 riyals now.", ["ask", "clear"]),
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
            assert_eq!(states, wanted, "{one} / {two} / {third}, {sound:?}: {line}");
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
        (pieces, "600", whole, whole, "clear"),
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
        assert_eq!(relay.stage.who()[..2], ["mai-2.5", "groq-whisper"]);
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
