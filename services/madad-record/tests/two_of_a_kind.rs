//! A line with two prices, and a first translation that got a mark. A second engine can have every number right and the door and the gate in
//! each other's place, and no code sees that. So its answer takes no mark away: what stands there at the end has one. All invented.

mod one_line;

use one_line::{Call, is_marked};
use serde_json::json;

const LANGS: [&str; 3] = ["en", "ar", "ur"];
const RIGHT: [&str; 3] = [
    "No problem, 500 riyals for the door but 900 riyals for the gate.",
    "ما في مشكلة، 500 ريال للباب بس 900 ريال للبوابة.",
    "کوئی مسئلہ نہیں، دروازے کے لیے 500 ریال لیکن گیٹ کے لیے 900 ریال۔",
];
const TURNED: [&str; 3] = [
    "No problem, 500 riyals for the gate but 900 riyals for the door.",
    "ما في مشكلة، 500 ريال للبوابة بس 900 ريال للباب.",
    "کوئی مسئلہ نہیں، گیٹ کے لیے 500 ریال لیکن دروازے کے لیے 900 ریال۔",
];

/// Who writes the first translation, and when.
#[derive(Clone, Copy, Debug, PartialEq)]
enum First {
    /// Ear 1, together with the end of the line.
    WithTheEnd,
    /// Ear 1, before the line is settled, or after it.
    Own(u64),
    /// The model that is asked first.
    Model,
}

const FIRSTS: [First; 4] = [First::WithTheEnd, First::Own(2_400), First::Own(3_050), First::Model];
/// When the second engine answers: before the line is settled, at once after it, after the time for a translation is over, never.
const SECONDS: [Option<u64>; 5] = [Some(2_600), Some(3_300), Some(9_000), Some(18_000), None];

fn play(line: &str, [from, to]: [&str; 2], [first, second]: [&str; 2], who: First, second_at: Option<u64>) -> Call {
    let mut call = Call::new(from, to, &[]);
    call.end_with(line, from, (who == First::WithTheEnd).then_some(first));
    if let First::Own(at) = who && at < 2_900 {
        call.own(at, first);
    }
    if let Some(at) = second_at.filter(|at| *at < 2_900 && call.asked.last().is_some_and(|job| job.again)) {
        call.answer(at, line, second);
    }
    call.heard(2_900, line);
    match who {
        First::Own(at) if at > 2_900 => call.own(at, first),
        First::Model if call.asked.last().is_some_and(|job| !job.again) => call.answer_of_try(3_100, line, first, Some(false)),
        _ => {}
    }
    if let Some(at) = second_at.filter(|at| *at > 2_900 && call.asked.last().is_some_and(|job| job.again)) {
        call.answer(at, line, second);
    }
    call.until(40_000);
    call
}

/// Whether a mark stood there, or another engine was asked because the first translation did not fit.
fn was_doubted(call: &Call) -> bool {
    call.asked.iter().any(|job| job.again) || call.sent.iter().any(|message| is_marked(&message["data"]["line"]))
}

#[test]
fn an_answer_of_a_second_engine_takes_no_mark_off_a_line_with_two_prices() {
    let (mut bad, mut doubted) = (Vec::new(), [0; 9]);
    for (from, to) in (0..3).flat_map(|from| (0..3).map(move |to| (from, to))).filter(|(from, to)| from != to) {
        for answers in [[RIGHT[to], TURNED[to]], [TURNED[to], RIGHT[to]]] {
            for who in FIRSTS {
                for second_at in SECONDS {
                    let mut call = play(RIGHT[from], [LANGS[from], LANGS[to]], answers, who, second_at);
                    if !was_doubted(&call) {
                        continue;
                    }
                    doubted[from * 3 + to] += 1;
                    // At last everybody says it once more: ear 1, and the model with and without the number of its try.
                    for late in 0..9 {
                        let now = &call.now()["translation"];
                        if !is_marked(call.now()) || now["state"] != "settled" {
                            bad.push(format!("{}-{} {who:?} {second_at:?} {late} {answers:?}: {now}", LANGS[from], LANGS[to]));
                        }
                        let (at, text) = (41_000 + 500 * late, answers[late as usize % 2]);
                        match late {
                            0 | 1 => call.own(at, text),
                            2 | 3 => call.answer_of_try(at, RIGHT[from], text, Some(true)),
                            4 | 5 => call.answer_of_try(at, RIGHT[from], text, Some(false)),
                            _ => call.answer_of_try(at, RIGHT[from], text, None),
                        }
                        call.until(at + 400);
                    }
                }
            }
        }
    }
    assert!(doubted[2] >= 40, "from English to Urdu nobody can prove the \"no\", so every one of these is asked about: {doubted:?}");
    assert!(bad.is_empty(), "{} of {doubted:?}: {:#?}", bad.len(), bad.iter().take(12).collect::<Vec<_>>());
}

/// Nobody can be asked when the line ends. The relay comes back, and with it an answer.
#[test]
fn the_mark_stays_when_the_relay_comes_back_with_an_answer() {
    for again in [Some(true), Some(false), None] {
        let mut call = Call::new("en", "ur", &[]);
        call.put(1_000, "relay", json!("away"));
        call.end_with(RIGHT[0], "en", Some(RIGHT[2]));
        call.until(9_000);
        assert_eq!((call.asked.len(), is_marked(call.now())), (0, true), "{}", call.now()["translation"]);
        call.put(10_000, "relay", json!("on"));
        call.answer_of_try(11_000, RIGHT[0], TURNED[2], again);
        call.until(40_000);
        assert!(is_marked(call.now()), "{again:?}: {}", call.now()["translation"]);
    }
}

/// The relay is away, and ear 1's own translation comes after the line is settled.
#[test]
fn the_mark_stays_when_the_first_one_came_while_the_relay_was_away() {
    let mut call = Call::new("en", "ur", &[]);
    call.put(1_000, "relay", json!("away"));
    call.end(RIGHT[0], "en");
    call.until(2_950);
    call.own(3_050, RIGHT[2]);
    assert!(is_marked(call.now()), "{}", call.now()["translation"]);
    call.put(4_000, "relay", json!("on"));
    call.answer_of_try(5_000, RIGHT[0], TURNED[2], Some(true));
    call.until(40_000);
    assert!(is_marked(call.now()), "{}", call.now()["translation"]);
}

/// Both engines have as many mistakes, so nobody has to read another text: the first one stays.
#[test]
fn the_first_one_stays_when_the_second_is_no_better() {
    for (first, second) in [(RIGHT[2], TURNED[2]), (TURNED[2], RIGHT[2])] {
        let call = play(RIGHT[0], ["en", "ur"], [first, second], First::WithTheEnd, Some(3_300));
        assert_eq!((&call.now()["translation"]["text"], is_marked(call.now())), (&json!(first), true), "{}", call.now()["translation"]);
    }
}

/// The first one lost a price. The second has both, so it is the better one, and it has the mark.
#[test]
fn a_better_second_one_takes_the_place_and_has_the_mark() {
    let line = "We pay 500 riyals for the door and 900 riyals for the gate.";
    let [lost, whole] = ["ندفع 500 ريال للباب والبوابة.", "ندفع 500 ريال للباب و900 ريال للبوابة."];
    for second_at in [2_600, 3_300, 18_000] {
        let call = play(line, ["en", "ar"], [lost, whole], First::WithTheEnd, Some(second_at));
        assert_eq!((&call.now()["translation"]["text"], is_marked(call.now())), (&json!(whole), true), "{second_at}: {}", call.now()["translation"]);
    }
}

const PRICES: &str = "We pay 500 riyals for the door and 900 riyals for the gate.";
const PRICES_LOST: &str = "ندفع 500 ريال للباب و90 ريال للبوابة.";
const PRICES_RIGHT: &str = "ندفع 500 ريال للباب و900 ريال للبوابة.";
const PRICES_TURNED: &str = "ندفع 500 ريال للبوابة و900 ريال للباب.";

/// What two engines have settled does not change any more, as before: nobody reads another text, and nobody is asked again.
#[test]
fn a_later_answer_does_not_take_the_place_of_the_kept_one() {
    for later in [PRICES_LOST, PRICES_TURNED, "السيارة جديدة."] {
        for (is_away, is_own) in [(false, true), (true, true), (false, false)] {
            let mut call = play(PRICES, ["en", "ar"], [PRICES_LOST, PRICES_RIGHT], First::WithTheEnd, Some(3_300));
            if is_away {
                call.put(41_000, "relay", json!("away"));
            }
            for at in [42_000, 60_000] {
                match is_own {
                    true => call.own(at, later),
                    false => call.answer_of_try(at, PRICES, later, Some(true)),
                }
            }
            call.until(90_000);
            let now = &call.now()["translation"];
            assert_eq!((&now["text"], is_marked(call.now()), call.asked.len()), (&json!(PRICES_RIGHT), true, 1), "{later} {is_away} {is_own}: {now}");
        }
    }
    // The relay was away for a moment, so the job went out two times and has two answers.
    let mut call = Call::new("en", "ar", &[]);
    call.end_with(PRICES, "en", Some(PRICES_LOST));
    call.heard(2_900, PRICES);
    call.put(3_000, "relay", json!("away"));
    call.put(3_200, "relay", json!("on"));
    call.answer_of_try(3_600, PRICES, PRICES_RIGHT, Some(true));
    call.answer_of_try(3_900, PRICES, PRICES_LOST, Some(true));
    call.until(40_000);
    assert_eq!((&call.now()["translation"]["text"], is_marked(call.now())), (&json!(PRICES_RIGHT), true));
}

/// The first one may have lost a "not", and the second one surely has not: it is the better one, though no price is wrong in either.
#[test]
fn a_first_one_that_may_have_lost_a_not_does_not_stay() {
    let line = "We do not pay 500 riyals for the door and we do not pay 900 riyals for the gate.";
    let [lost, right] = ["ندفع 500 ريال للباب ولا ندفع 900 ريال للبوابة.", "لا ندفع 500 ريال للباب ولا ندفع 900 ريال للبوابة."];
    let call = play(line, ["en", "ar"], [lost, right], First::WithTheEnd, Some(3_300));
    assert_eq!((&call.now()["translation"]["text"], is_marked(call.now())), (&json!(right), true), "{}", call.now()["translation"]);
}

/// Only a price changes in the line: it changes in the translation in the same moment, and nobody has to be asked, as before.
#[test]
fn a_corrected_price_is_in_the_kept_translation_at_once() {
    let mut call = play(PRICES, ["en", "ar"], [PRICES_LOST, PRICES_RIGHT], First::WithTheEnd, Some(3_300));
    call.put(41_000, "command", json!({"command": "line.listen_again", "command_id": "1", "call": "c_1", "data": {"line_id": "them-1", "at": [7, 17]}}));
    let mut fact = call.now()["facts"].as_array().expect("facts").iter().find(|fact| fact["value"] == 500).expect("the price").clone();
    (fact["value"], fact["state"], fact["ears"]) = (json!(600), json!("clear"), json!(3));
    fact["readings"] = json!([{"value": 500, "unit": "riyal", "text": "500 riyals", "ears": 2}, {"value": 600, "unit": "riyal", "text": "600 riyals", "ears": 3}]);
    call.put(42_000, "fact", json!({"line_id": "them-1", "made_from": PRICES, "round": 2, "by": "listen_again", "words": "600 riyals", "fact": fact}));
    let now = call.now();
    assert_eq!(now["shown"]["text"], PRICES.replace("500", "600"), "{now}");
    assert_eq!(now["translation"]["text"], PRICES_RIGHT.replace("500", "600"), "{now}");
    assert_eq!((&now["translation"]["state"], is_marked(now), call.asked.len()), (&json!("settled"), true, 1), "{now}");
}

/// The names come late, and the kept translation has another one in it: somebody is asked for a better one, as before. When the name is
/// right, nobody is.
#[test]
fn a_late_name_is_looked_for_in_a_kept_translation_too() {
    let line = "Khalid pays 500 riyals for the door and 900 riyals for the gate.";
    let lost = "خالد يدفع 500 ريال للباب و90 ريال للبوابة.";
    for (text, asked) in [("سالم يدفع 500 ريال للباب و900 ريال للبوابة.", 2), ("خالد يدفع 500 ريال للباب و900 ريال للبوابة.", 1)] {
        let mut call = play(line, ["en", "ar"], [lost, text], First::WithTheEnd, Some(3_300));
        assert_eq!((&call.now()["translation"]["text"], is_marked(call.now()), call.asked.len()), (&json!(text), true, 1));
        call.put(41_000, "names", json!([{"id": "n0", "kind": "person", "forms": ["Khalid", "خالد"]}]));
        assert_eq!((is_marked(call.now()), call.asked.len()), (true, asked), "{text}");
    }
}

/// While the line was spoken, ear 1 wrote something else, so a second engine is asked although nothing looks wrong in the first text. Then
/// nobody knows which one is right: the first one stays, with a mark.
#[test]
fn a_right_one_that_only_the_live_text_speaks_against_is_not_replaced_without_a_mark() {
    for live in ["هل", "لا ندفع", "السيارة جديدة"] {
        for (first, second) in [(PRICES_RIGHT, PRICES_TURNED), (PRICES_TURNED, PRICES_RIGHT)] {
            for second_at in [3_700, 7_000] {
                let mut call = Call::new("en", "ar", &[]);
                call.live(PRICES, Some(live));
                call.end(PRICES, "en");
                call.heard(2_900, PRICES);
                call.answer(3_300, PRICES, first);
                assert_eq!(call.asked.iter().filter(|job| job.again).count(), 1, "{live}");
                call.answer(second_at, PRICES, second);
                call.until(40_000);
                assert_eq!((&call.now()["translation"]["text"], is_marked(call.now())), (&json!(first), true), "{live} {second_at}");
            }
        }
    }
}

/// The live text has settled before the first answer comes, and the second engine answers after nobody waits for it any more.
#[test]
fn a_very_late_second_answer_does_not_stand_without_a_mark() {
    for (first, second) in [(PRICES_LOST, PRICES_TURNED), (PRICES_LOST, PRICES_RIGHT), (PRICES_RIGHT, PRICES_TURNED)] {
        for second_at in [6_000, 10_300, 10_500, 12_000, 60_000] {
            let mut call = Call::new("en", "ar", &[]);
            call.live(PRICES, Some(if first == PRICES_LOST { "ندفع" } else { "لا ندفع" }));
            call.end(PRICES, "en");
            call.heard(2_900, PRICES);
            call.until(4_300);
            assert_eq!(call.now()["translation"]["state"], "settled", "{}", call.now()["translation"]);
            call.answer(4_400, PRICES, first);
            assert_eq!(call.asked.iter().filter(|job| job.again).count(), 1);
            call.answer(second_at, PRICES, second);
            call.until(90_000);
            assert!(is_marked(call.now()), "{first} {second} {second_at}: {}", call.now()["translation"]);
        }
    }
}

/// Our user has a word heard again, and it was another one. The translation of the new words takes the place of the old one, which nobody
/// may read any more, and the mark stays.
#[test]
fn the_translation_of_corrected_words_comes_and_the_mark_stays() {
    let [old, new] = ["No problem, 500 riyals for the door but 900 riyals for the gate.", "No problem, 500 riyals for the roof but 900 riyals for the gate."];
    let roof = "کوئی مسئلہ نہیں، چھت کے لیے 500 ریال لیکن گیٹ کے لیے 900 ریال۔";
    let mut call = play(old, ["en", "ur"], [RIGHT[2], TURNED[2]], First::WithTheEnd, Some(3_300));
    let at = old.find("door").expect("the door");
    call.put(41_000, "command", json!({"command": "line.listen_again", "command_id": "1", "call": "c_1", "data": {"line_id": "them-1", "at": [at, at + 4]}}));
    let mut fact = call.now()["facts"].as_array().expect("facts").iter().find(|fact| fact["kind"] == "word").expect("the word").clone();
    (fact["value"], fact["state"], fact["ears"]) = (json!("roof"), json!("clear"), json!(2));
    fact["readings"].as_array_mut().expect("readings").push(json!({"value": "roof", "text": "roof", "ears": 2}));
    call.put(42_000, "fact", json!({"line_id": "them-1", "made_from": old, "round": 2, "by": "listen_again", "words": "roof", "fact": fact}));
    for at in [42_500, 43_000] {
        call.answer(at, new, roof);
    }
    call.until(80_000);
    let now = call.now();
    assert_eq!((&now["shown"]["text"], &now["translation"]["text"], is_marked(now)), (&json!(new), &json!(roof), true), "{now}");
    // No mark speaks of the corrected word any more: the new text is about it.
    let word = now["facts"].as_array().expect("facts").iter().find(|fact| fact["kind"] == "word").expect("the word")["id"].clone();
    assert!(now["translation"]["doubt"].as_array().expect("marks").iter().all(|mark| mark["fact_id"] != word), "{now}");
}

/// The same with a translation that needs no second engine, in time and too late, and with a first one that came while nobody could be asked.
#[test]
fn a_sure_translation_of_corrected_words_takes_the_place_of_the_old_one() {
    let [old, new] = ["We pay 500 riyals for the door and 900 riyals for the gate.", "We pay 500 riyals for the roof and 900 riyals for the gate."];
    let [lost, right] = ["ندفع 500 ريال للباب و90 ريال للبوابة.", "ندفع 500 ريال للباب و900 ريال للبوابة."];
    let [roof_lost, roof] = ["ندفع 500 ريال للسقف و90 ريال للبوابة.", "ندفع 500 ريال للسقف و900 ريال للبوابة."];
    for is_away in [false, true] {
        for (answer_at, answer) in [(42_500, roof), (60_000, roof), (60_000, roof_lost)] {
            let case = format!("away {is_away}, {answer_at}, {answer}");
            let mut call = Call::new("en", "ar", &[]);
            if is_away {
                call.put(1_000, "relay", json!("away"));
            }
            call.end_with(old, "en", Some(lost));
            if !is_away {
                call.heard(2_900, old);
                call.answer(3_300, old, right);
            }
            call.until(20_000);
            assert!(is_marked(call.now()), "{case}: {}", call.now()["translation"]);
            call.put(21_000, "relay", json!("on"));
            let at = old.find("door").expect("the door");
            call.put(41_000, "command", json!({"command": "line.listen_again", "command_id": "1", "call": "c_1", "data": {"line_id": "them-1", "at": [at, at + 4]}}));
            let mut fact = call.now()["facts"].as_array().expect("facts").iter().find(|fact| fact["kind"] == "word").expect("the word").clone();
            (fact["value"], fact["state"], fact["ears"]) = (json!("roof"), json!("clear"), json!(2));
            fact["readings"].as_array_mut().expect("readings").push(json!({"value": "roof", "text": "roof", "ears": 2}));
            call.put(42_000, "fact", json!({"line_id": "them-1", "made_from": old, "round": 2, "by": "listen_again", "words": "roof", "fact": fact}));
            call.answer_of_try(answer_at, new, answer, Some(answer == roof_lost));
            call.until(90_000);
            // Something else about the line changes: what is known about its translation is looked at once more.
            let mut price = call.now()["facts"].as_array().expect("facts").iter().find(|fact| fact["kind"] == "amount").expect("a price").clone();
            price["state"] = json!("checking");
            call.put(91_000, "fact", json!({"line_id": "them-1", "made_from": new, "round": 1, "by": "ears", "fact": price}));
            let now = call.now();
            assert_eq!((&now["shown"]["text"], &now["translation"]["text"], is_marked(now)), (&json!(new), &json!(answer), true), "{case}: {now}");
            let marks = now["translation"]["doubt"].as_array().expect("marks");
            assert!(marks.iter().all(|mark| mark["fact_id"] != fact["id"]), "{case}, the word that was corrected: {marks:?}");
        }
    }
}

/// The mark is still there when something else about the line changes.
#[test]
fn the_mark_stays_when_the_state_of_a_fact_changes() {
    let mut call = play(RIGHT[0], ["en", "ur"], [RIGHT[2], TURNED[2]], First::WithTheEnd, Some(3_300));
    assert!(is_marked(call.now()), "{}", call.now()["translation"]);
    let mut fact = call.now()["facts"].as_array().expect("facts").iter().find(|fact| fact["kind"] == "amount").expect("a price").clone();
    for (at, state) in [(41_000, "checking"), (42_000, "clear")] {
        fact["state"] = json!(state);
        call.put(at, "fact", json!({"line_id": "them-1", "made_from": RIGHT[0], "round": 1, "by": "ears", "fact": fact}));
        assert!(is_marked(call.now()), "{state}: {}", call.now()["translation"]);
    }
}

/// The names of the call come after the line, and its translation has another name in it.
#[test]
fn a_mark_of_a_late_name_stays_too() {
    let line = "Khalid pays 500 riyals for the door and 900 riyals for the gate.";
    let mut call = Call::new("en", "ar", &[]);
    call.end_with(line, "en", Some("سالم يدفع 500 ريال للباب و900 ريال للبوابة."));
    call.heard(2_900, line);
    call.until(6_000);
    assert!(!is_marked(call.now()), "{}", call.now()["translation"]);
    call.put(7_000, "names", json!([{"id": "n0", "kind": "person", "forms": ["Khalid", "خالد"]}]));
    assert!(is_marked(call.now()), "{}", call.now()["translation"]);
    // This one has the right name, so it is the better one.
    let turned = "خالد يدفع 500 ريال للبوابة و900 ريال للباب.";
    let again = call.asked.last().expect("somebody is asked").again;
    call.answer_of_try(8_000, line, turned, Some(again));
    call.until(40_000);
    assert_eq!((&call.now()["translation"]["text"], is_marked(call.now())), (&json!(turned), true), "{}", call.now()["translation"]);
}

/// With one price nothing can change places: a second engine that is right takes the mark away, as before.
#[test]
fn a_line_with_one_price_is_as_before() {
    let line = "No problem, but it is 500 riyals.";
    let [lost, right] = ["500 ریال ہے۔", "کوئی مسئلہ نہیں، لیکن یہ 500 ریال ہے۔"];
    let call = play(line, ["en", "ur"], [lost, right], First::WithTheEnd, Some(3_300));
    assert!(was_doubted(&call), "{:?}", call.asked.len());
    assert_eq!((call.now()["translation"]["text"].as_str(), is_marked(call.now())), (Some(right), false));
}
