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
    let line = "We can pay from 4,000 to 5,000 riyals, or 15% on Friday";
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
        let data = json!({"line_id": "them-1", "at": [16, 21]});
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
    // So many long questions that not all of them can have it. The others are questions all the same, with both readings on their card.
    let line = |value: &str| format!("{value} okay ").repeat(50) + &"fine ".repeat(80);
    let mut call = heard("en", &line("115,500,000 riyals"), &line("150,900,000 dollars"));
    call.until(20_000);
    let facts = call.now()["facts"].as_array().unwrap();
    assert!(facts.len() == 50 && facts.iter().all(|fact| fact["state"] != "checking" && fact["state"] != "held" && fact["state"] != "clear"));
    let asked = facts.iter().filter(|fact| fact["state"] == "ask" && fact["question"].is_object()).count();
    let in_words = shown(&call).matches("115,500,000 riyals or 150,900,000 dollars?").count();
    assert!(asked == 20 && (10..20).contains(&in_words) && (1_950..=2_000).contains(&units(shown(&call))), "{asked} questions, {in_words} of them in {}", shown(&call));
}

/// A line of so many units on the screen, which is more than ear 1 wrote: the names of the list are longer. 5,000 riyals, "a month"
/// and 15% are in it, each in this state, with a second reading when it is in doubt.
fn long_line(length: usize, states: [&str; 3]) -> Call {
    let mut call = Call::new("en", "ar", &[]);
    let line = |length: usize| {
        let mut line = "We can pay 5,000 riyals a month or 15% first".to_string();
        while units(&line) + 100 <= length {
            line.push_str(&format!(" {}", "e".repeat(99)));
        }
        let room = length - units(&line);
        line + &"e".repeat(room)
    };
    let (heard, shown) = (line(1_500), line(length));
    call.end(&heard, "en");
    let all = [
        ("amount", json!(5_000), json!(9_000), Some("riyal"), "5,000 riyals", "9,000 riyals"),
        ("per", json!("month"), json!("year"), None, "a month", "a year"),
        ("percent", json!(15), json!(50), None, "15%", "50%"),
    ];
    let facts = all.into_iter().zip(states).enumerate().map(|(k, ((kind, one, two, unit, words, others), state))| {
        let from = shown.find(words).unwrap();
        let place = [from, from + words.len()];
        let mut readings = vec![json!({"value": one, "unit": unit, "text": words, "ears": 1})];
        if state != "held" {
            readings.push(json!({"value": two, "unit": unit, "text": others, "ears": 1}));
        }
        let per = (kind == "amount").then_some("month");
        json!({"id": format!("them-1/f{}", k + 1), "kind": kind, "value": one, "unit": unit, "per": per, "state": if state == "held" { "held" } else { "checking" },
            "ears": 1, "tries": 0, "in_heard": place, "in_shown": place, "sound": [1_200, 1_600], "readings": readings})
    });
    let facts: Vec<Value> = facts.collect();
    let shown = json!({"text": shown, "from": "ear1", "names": true});
    call.put(2_900, "settled", json!({"line_id": "them-1", "made_from": heard, "shown": shown, "ears": 2, "ear2": {"ms": 900, "agrees": false}, "facts": facts}));
    assert_eq!(units(self::shown(&call)), length);
    for (kind, _) in ["amount", "per"].into_iter().zip(states).filter(|(_, state)| *state == "ask") {
        stays_open(&mut call, 3_000, kind);
    }
    call
}

/// Listening again found the amount, in many more words, and it waits for its "a month". Then a question takes the room that was
/// left, or there was none from the start. Whatever has no room ends all the same, and nothing that was not heard twice turns white.
#[test]
fn what_was_found_ends_when_its_words_have_no_room_any_more() {
    for length in 1_985..=2_000 {
        for amount in ["held", "checking", "ask"] {
            for per in ["held", "checking", "ask"] {
                for percent in ["held", "checking", "ask"] {
                    for waits in [false, true] {
                        let what = format!("{length}: {amount}, {per}, {percent}, waits: {waits}");
                        let mut call = long_line(length, [amount, per, percent]);
                        if waits {
                            let mut now = fact(&call, "amount").clone();
                            let long = json!({"value": 9_000, "unit": "riyal", "text": "nine thousand riyals", "ears": 2});
                            now["readings"] = json!([now["readings"][0], long]);
                            (now["value"], now["ears"], now["state"]) = (json!(9_000), json!(2), json!("clear"));
                            let words = "nine thousand riyals";
                            let data = json!({"line_id": "them-1", "made_from": shown(&call), "round": 1, "by": "listen_again", "words": words, "fact": now});
                            call.put(3_500, "fact", data);
                        }
                        // Now the longer words had room, and "15% or 50%?" takes it.
                        if percent == "ask" {
                            stays_open(&mut call, 4_000, "percent");
                        }
                        // Our user answers the question of the "a month", so what waited for it may come in.
                        if per == "ask" {
                            let pick = json!({"line_id": "them-1", "fact_id": "them-1/f2", "reading": 0});
                            call.put(6_000, "command", json!({"command": "fact.pick", "command_id": "k-1", "call": "c_1", "data": pick}));
                        }
                        call.until(60_000);
                        assert_eq!(call.keeper.next_ms(), None, "{what}: something is due for ever");
                        assert!(units(shown(&call)) <= 2_000, "{what}");
                        for fact in call.now()["facts"].as_array().unwrap() {
                            let (state, ears) = (fact["state"].as_str().unwrap(), fact["ears"].as_u64().unwrap());
                            assert!(!["held", "checking"].contains(&state), "{what}: {fact}");
                            let is_tapped = per == "ask" && fact["kind"] == "per";
                            assert!(state != "clear" || ears >= 2 || is_tapped, "{what}: {fact}");
                            let place: Vec<usize> = fact["in_shown"].as_array().unwrap().iter().map(|at| at.as_u64().unwrap() as usize).collect();
                            let words = &shown(&call)[place[0]..place[1]];
                            assert!(state != "clear" || fact["value"] != 9_000 || words == "nine thousand riyals", "{what}: {words}");
                        }
                    }
                }
            }
        }
    }
}

/// Both ends of a range are heard again. One stays a question, and nobody heard anything new about the other one: that one cannot
/// be clear without it, and it ends too.
#[test]
fn an_end_of_a_range_never_waits_for_ever() {
    let line = "We can pay from 4,000 to 5,000 riyals first";
    for first in [0, 1] {
        let mut call = heard("en", line, line);
        assert!(call.now()["facts"].as_array().unwrap().iter().all(|fact| fact["state"] == "clear"));
        let both = json!({"line_id": "them-1", "at": [16, 37]});
        call.put(5_000, "command", json!({"command": "line.listen_again", "command_id": "k-1", "call": "c_1", "data": both}));
        let mut other = call.now()["facts"][first].clone();
        assert_eq!(other["state"], "checking");
        let value = if first == 0 { 40_000 } else { 9_000 };
        other["readings"].as_array_mut().unwrap().push(json!({"value": value, "unit": "riyal", "text": format!("{value} riyals"), "ears": 1}));
        other["state"] = json!("ask");
        call.put(7_000, "fact", json!({"line_id": "them-1", "made_from": shown(&call), "round": 2, "by": "listen_again", "fact": other}));
        call.until(60_000);
        assert_eq!(call.keeper.next_ms(), None, "{first}: something is due for ever");
        let states: Vec<&Value> = call.now()["facts"].as_array().unwrap().iter().map(|fact| &fact["state"]).collect();
        assert_eq!((states[first], states[1 - first]), (&json!("ask"), &json!("not_checked")), "{}", call.now());
    }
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

/// The relay says that it found the value. More ears must have heard it than anything else in its place, or it stays a question.
#[test]
fn a_value_is_clear_only_when_more_ears_heard_it_than_the_other_one() {
    for (votes, right, state) in [([1, 1], 1, "ask"), ([1, 1], 0, "ask"), ([2, 2], 1, "ask"), ([2, 1], 1, "ask"), ([1, 2], 1, "clear"), ([2, 1], 0, "clear")] {
        let mut call = heard("en", "We can pay 15% first", "We can pay 50% first");
        let mut now = fact(&call, "percent").clone();
        for (k, ears) in votes.into_iter().enumerate() {
            now["readings"][k]["ears"] = json!(ears);
        }
        (now["value"], now["ears"], now["state"]) = (now["readings"][right]["value"].clone(), json!(votes[right]), json!("clear"));
        let words = if right == 0 { Value::Null } else { json!("50%") };
        call.put(3_500, "fact", json!({"line_id": "them-1", "made_from": shown(&call), "round": 1, "by": "listen_again", "words": words, "fact": now}));
        assert_eq!(seen(&call, "percent").1, state, "{votes:?}, {right}");
        call.until(20_000);
        assert_eq!(seen(&call, "percent").1, state, "{votes:?}, {right}");
        let words = if state == "ask" { "We can pay 15% or 50%? first" } else { ["We can pay 15% first", "We can pay 50% first"][right] };
        assert_eq!(shown(&call), words, "{votes:?}, {right}");
    }
}

/// One ear heard it, nobody else said anything, and the relay calls it clear. 15 sounds like 50, so it is not.
#[test]
fn one_ear_is_not_enough_because_the_relay_says_so() {
    for (line, other, state) in [("We can pay 15% first", None, "not_checked"), ("We can pay 15% first", Some("50%"), "ask"), ("We can pay 4% first", None, "clear")] {
        let mut call = Call::new("en", "ar", &[]);
        call.end(line, "en");
        // Ear 2 did not answer in time.
        call.until(3_600);
        let mut now = fact(&call, "percent").clone();
        now["state"] = json!("clear");
        if let Some(other) = other {
            now["readings"].as_array_mut().unwrap().push(json!({"value": 50, "text": other, "ears": 1}));
        }
        call.put(3_700, "fact", json!({"line_id": "them-1", "made_from": shown(&call), "round": 1, "by": "ear2", "fact": now}));
        call.until(20_000);
        assert_eq!(seen(&call, "percent").1, state, "{line}, {other:?}: {}", call.now());
    }
}

/// A place whose end stands before its start, or behind the text, comes from a broken message. Nothing happens because of it.
#[test]
fn a_place_that_ends_before_it_starts_is_no_place() {
    let line = "We can pay 5,000 riyals a month first";
    let mut call = heard("en", line, line);
    let (before, sent) = (call.now().clone(), call.sent.len());
    for (k, place) in [[30, 12], [23, 11], [37, 0], [11, 11], [900, 3], [40, 900]].into_iter().enumerate() {
        let at = 3_000 + 100 * k as u64;
        let readings = json!([{"value": null, "text": "first", "ears": 1}, {"value": "not", "text": "not first", "ears": 1}]);
        let new = json!({"id": "", "kind": "not", "value": "not", "state": "checking", "ears": 1, "tries": 1, "in_heard": place, "in_shown": place, "readings": readings});
        call.put(at, "fact", json!({"line_id": "them-1", "made_from": line, "round": 1, "by": "ears", "fact": new}));
        let again = json!({"line_id": "them-1", "at": place});
        call.put(at + 50, "command", json!({"command": "line.listen_again", "command_id": format!("k-{k}"), "call": "c_1", "data": again}));
    }
    assert_eq!((call.now(), call.sent.len()), (&before, sent));
}

/// "50% Friday" or "not 50% Friday": while nobody knows which one it is, no sentence stands on the Friday. When our user says that
/// there was a "not", the words are right, and so is a right translation.
#[test]
fn nothing_of_a_line_is_used_while_one_of_its_facts_may_be_a_not() {
    let rows = [
        ("en", "50% Friday", "not 50% Friday", "ليس 50% يوم الجمعة", "50% يوم الجمعة"),
        ("ar", "خمسين بالمئة يوم الخميس", "مو خمسين بالمئة يوم الخميس", "Not 50% on Thursday", "50% on Thursday"),
    ];
    for (lang, one, two, right, wrong) in rows {
        for reading in [0, 1] {
            let mut call = heard(lang, one, two);
            let say = |call: &mut Call, at: u64| {
                let why = json!({"line_id": "them-1", "fact_id": id(call, "weekday")});
                let item = json!({"id": format!("say-{at}"), "purpose": "reply", "lang": "en", "text": "Is that day good for you?", "why": why});
                let made_from = json!([{"line_id": "them-1", "text": shown(call)}]);
                call.put(at, "say", json!({"made_from": made_from, "item": item}));
                call.sent.iter().any(|message| message["type"] == "say.text" && message["data"]["id"] == format!("say-{at}"))
            };
            assert_eq!((seen(&call, "percent").1, seen(&call, "weekday").1), ("checking".into(), "clear".into()), "{}", call.now());
            assert!(!say(&mut call, 3_000), "{one}: the red line");
            stays_open(&mut call, 4_000, "percent");
            assert_eq!(seen(&call, "percent").1, "ask");
            assert!(!say(&mut call, 4_100), "{one}: the question");
            let pick = json!({"line_id": "them-1", "fact_id": id(&call, "percent"), "reading": reading});
            call.put(5_000, "command", json!({"command": "fact.pick", "command_id": "k-1", "call": "c_1", "data": pick}));
            assert_eq!(shown(&call), [one, two][reading]);
            assert!(say(&mut call, 5_100), "{one}: {}", call.now());
            if reading == 1 {
                assert_eq!(seen(&call, "not").0, "not");
                for text in [right, wrong] {
                    let mut call = heard(lang, one, two);
                    stays_open(&mut call, 4_000, "percent");
                    call.put(5_000, "command", json!({"command": "fact.pick", "command_id": "k-1", "call": "c_1", "data": pick}));
                    call.answer(5_200, two, text);
                    call.until(20_000);
                    let is_shown = call.now()["translation"]["text"] == text;
                    assert_eq!(is_shown && !one_line::is_marked(call.now()), text == right, "{text}: {}", call.now());
                }
            }
        }
    }
}

/// Nobody says so many values in the 18 seconds of a line. When a broken ear writes them, no message is too large for a reader, and
/// the ears look at a few of them only.
#[test]
fn a_line_full_of_values_stays_small() {
    let rows = [("en", "15%", "50%"), ("en", "not", "first"), ("en", "13 January 2027,", "30 January 2027,"), ("ar", "خمسة عشر ألف ريال،", "خمسين ألف ريال،"), ("ur", "پندرہ ہزار روپے،", "پچاس ہزار روپے،")];
    for (lang, one, two) in rows {
        let line = |word: &str| vec![word; 1_600 / (units(one) + 1)].join(" ");
        let mut call = Call::new(lang, if lang == "en" { "ar" } else { "en" }, &[]);
        call.live(&line(one), None);
        call.end(&line(one), lang);
        if call.ear2.is_some() {
            call.heard(2_900, &line(two));
        }
        call.put(4_000, "command", json!({"command": "line.listen_again", "command_id": "k-1", "call": "c_1", "data": {"line_id": "them-1"}}));
        call.until(60_000);
        assert_eq!(call.keeper.next_ms(), None);
        let mut is_settled = false;
        for message in &call.sent {
            assert!(message.to_string().len() <= 64 * 1_024, "{one}: {} bytes", message.to_string().len());
            is_settled |= message["type"] == "line.settled";
            let facts = message["data"]["line"]["facts"].as_array().map(Vec::as_slice).unwrap_or_default();
            let open = facts.iter().filter(|fact| fact["state"] == "held" || fact["state"] == "checking").count();
            assert!(facts.len() <= 50 && (!is_settled || open <= 20), "{one}: {open} of {} facts are open", facts.len());
        }
        assert!(call.sent.len() < 150, "{one}: {} messages", call.sent.len());
        assert!(!call.now()["facts"].as_array().unwrap().is_empty() && units(shown(&call)) <= 2_000, "{one}");
    }
}

/// Puts a sentence, a hint and a point of the deal on this clear fact of the line. How many of them the record takes.
fn rests(call: &mut Call, at: u64, kind: &str) -> u64 {
    let (line, fact) = (call.now().clone(), fact(call, kind).clone());
    let place: Vec<usize> = fact["in_shown"].as_array().unwrap().iter().map(|at| at.as_u64().unwrap() as usize).collect();
    let text: Vec<u16> = line["shown"]["text"].as_str().unwrap().encode_utf16().collect();
    let words = String::from_utf16(&text[place[0]..place[1]]).unwrap();
    let why = json!({"line_id": "them-1", "fact_id": fact["id"]});
    let made_from = json!([{"line_id": "them-1", "text": line["shown"]["text"]}]);
    let proof = json!([{"kind": "this_call", "line_id": "them-1", "start_ms": 1_000, "end_ms": 1_900, "said_by": "them", "quote": words, "quote_lang": line["lang"]}]);
    let say = json!({"id": format!("say-{at}"), "purpose": "reply", "lang": "en", "text": "Is that good for you?", "why": why});
    let card = json!({"id": format!("card-{at}"), "check": 8, "level": "amber", "title_key": "check.hint", "why": why});
    let offer = json!({"value": {"kind": fact["kind"], "value": fact["value"]}, "by": "them", "state": "proposed", "proof": proof});
    let deal = json!({"state": "draft", "items": [{"id": format!("item-{at}"), "version": 1, "topic": {"id": "t-1", "names": {"en": "Start", "ar": "البداية", "ur": "آغاز"}}, "offer": offer}]});
    let before = call.keeper.counts().old_text;
    for (kind, item) in [("say", say), ("card", card), ("agreed", deal)] {
        call.put(at, kind, json!({"made_from": made_from, "item": item}));
    }
    3 - (call.keeper.counts().old_text - before)
}

/// What the readers have of it now: the sentence, the hint (a question may stand in its place) and the point.
fn stands(call: &Call, at: u64) -> [bool; 3] {
    let newest = |kinds: [&str; 2]| call.sent.iter().rev().find(|message| kinds.contains(&message["type"].as_str().unwrap()));
    let is_open = |kinds: [&str; 2], id: &str| newest(kinds).is_some_and(|message| message["type"] == kinds[0] && message["data"].to_string().contains(id));
    let deal = newest(["agreed.changed", ""]).is_some_and(|message| message["data"]["items"][0]["offer"].is_object());
    [is_open(["say.text", "say.gone"], &format!("say-{at}")), is_open(["check.card", "check.gone"], &format!("card-{at}")), deal]
}

/// "40%" or "not 40%": who listened again says so.
fn not_it(call: &Call, words: &str) -> Value {
    let mut now = call.now()["facts"].as_array().unwrap().iter().rfind(|fact| fact["kind"] == "percent").unwrap().clone();
    now["readings"].as_array_mut().unwrap().push(json!({"kind": "not", "value": "not", "text": words, "ears": 1}));
    now["state"] = json!("checking");
    now
}

/// A "not" at the place of these words, which nobody had heard so far.
fn new_not(call: &Call, words: &str, more: usize) -> Value {
    let from = shown(call).rfind(words).unwrap() + more;
    let place = json!([from, from + words.len()]);
    let readings = json!([{"value": null, "text": words, "ears": 1}, {"value": "not", "text": format!("not {words}"), "ears": 1}]);
    json!({"id": "", "kind": "not", "value": "not", "state": "checking", "ears": 1, "tries": 1, "in_heard": place, "in_shown": place, "readings": readings})
}

fn news(call: &mut Call, at: u64, fact: Value) {
    let made_from = shown(call).to_string();
    call.put(at, "fact", json!({"line_id": "them-1", "made_from": made_from, "round": 1, "by": "ears", "fact": fact}));
}

/// Ears look at 20 doubts of a line and no more. The one behind them that may be a "not" is never lost, and nothing stands on its line.
#[test]
fn a_not_behind_many_doubts_is_not_lost() {
    for (before, between) in [(0, ""), (19, " okay"), (20, " okay"), (40, " okay"), (19, ""), (20, ""), (22, ""), (40, "")] {
        let line = |percent: &str, last: &str| format!("{}{last} Friday", format!("{percent}{between} ").repeat(before));
        let mut call = heard("en", &line("15%", "40%"), &line("50%", "not 40%"));
        for at in [3_000, 9_000, 60_000] {
            assert_eq!(seen(&call, "weekday").1, "clear");
            assert_eq!(rests(&mut call, at, "weekday"), 0, "{before}{between}, at {at}: {}", call.now()["facts"]);
        }
        // Our user sees it, and the ears look at it before all others.
        let facts = call.now()["facts"].as_array().unwrap();
        let may_be_not = |fact: &&Value| fact["kind"] == "not" || fact["readings"].as_array().unwrap().iter().any(|reading| reading["kind"] == "not");
        let last = facts.iter().find(may_be_not).unwrap_or_else(|| panic!("{before}{between}: the not is lost"));
        assert_eq!((last["state"].as_str(), last["readings"].as_array().unwrap().len()), (Some("ask"), 2), "{before}{between}: {last}");
        assert!(story(&call, last["id"].as_str().unwrap()).iter().any(|(state, _)| state == "checking"), "{before}{between}");
        assert_eq!(facts.len(), if between.is_empty() { before + 2 } else { before + 3 }, "{before}{between}");
    }
}

/// Somebody hears a "not" late, or in a line that has no room for it. When it cannot come into the record, the line is less sure all the
/// same: what stands on it goes, and nothing stands on it any more. The same with a yes that was none.
#[test]
fn a_not_that_cannot_be_kept_makes_the_line_less_sure() {
    type Late = fn(&mut Call, u64);
    let doubts = |count: usize| format!("{}40% Friday", "15% okay ".repeat(count));
    let rows: [(&str, String, u64, Late); 12] = [
        ("a full line, a known fact", doubts(20), 3_500, |call, at| news(call, at, not_it(call, "not 40%"))),
        ("a full line, a new fact", doubts(20), 3_500, |call, at| news(call, at, new_not(call, "okay", 0))),
        ("as many facts as a line may have", doubts(48), 3_500, |call, at| news(call, at, new_not(call, "okay", 0))),
        ("after 6 s, a known fact", "fine 40% Friday".into(), 8_500, |call, at| news(call, at, not_it(call, "not 40%"))),
        ("after 6 s, a new fact", "fine 40% Friday".into(), 8_500, |call, at| news(call, at, new_not(call, "fine", 0))),
        ("after 6 s, a fact that is clear all at once", "fine 40% Friday".into(), 8_500, |call, at| {
            let mut now = not_it(call, "not 40%");
            (now["state"], now["kind"], now["value"], now["ears"]) = (json!("clear"), json!("not"), json!("not"), json!(3));
            now["readings"][0]["kind"] = json!("percent");
            now["readings"][1] = json!({"value": "not", "text": "not 40%", "ears": 3});
            news(call, at, now);
        }),
        ("on top of another fact", "fine 40% Friday".into(), 3_500, |call, at| news(call, at, new_not(call, "40%", 0))),
        ("where nothing stands", "fine 40% Friday".into(), 3_500, |call, at| news(call, at, new_not(call, "Friday", 40))),
        ("made from other words", "fine 40% Friday".into(), 3_500, |call, at| {
            let now = not_it(call, "not 40%");
            call.put(at, "fact", json!({"line_id": "them-1", "made_from": "fine 14% Friday", "round": 1, "by": "ears", "fact": now}));
        }),
        ("ear 2 answers after 6 s", "fine 40% Friday".into(), 8_500, |call, at| {
            let mut now = call.now()["facts"].clone();
            now[0] = not_it(call, "not 40%");
            late_ear2(call, at, now);
        }),
        ("ear 2 answers after 6 s, with a new one", "fine 40% Friday".into(), 8_500, |call, at| {
            let mut now = call.now()["facts"].clone();
            now.as_array_mut().unwrap().insert(0, new_not(call, "fine", 0));
            late_ear2(call, at, now);
        }),
        ("a yes that was a no", "Yes, 40% Friday".into(), 8_500, |call, at| {
            let mut now = fact(call, "yesno").clone();
            now["readings"].as_array_mut().unwrap().push(json!({"value": "no", "text": "No", "ears": 1}));
            now["state"] = json!("checking");
            news(call, at, now);
        }),
    ];
    for (what, line, at, late) in rows {
        let mut call = heard("en", &line, &line.replace("15%", "50%"));
        assert_eq!((rests(&mut call, 3_000, "weekday"), stands(&call, 3_000)), (3, [true; 3]), "{what}: {}", call.now());
        late(&mut call, at);
        assert_eq!(stands(&call, 3_000), [false; 3], "{what}: {}", call.now());
        for at in [at + 100, at + 7_000, 60_000] {
            assert_eq!(rests(&mut call, at, "weekday"), 0, "{what}, at {at}");
        }
    }
}

/// The question holds the "not" already, so more ears that heard it too late change nothing: our user answers, and the line is as good as any.
#[test]
fn a_question_that_holds_the_not_can_still_be_answered() {
    for (reading, ears) in [(0, 2), (0, 3), (1, 2)] {
        let mut call = heard("en", "40% Friday", "not 40% Friday");
        call.until(9_000);
        let mut now = fact(&call, "percent").clone();
        assert_eq!((&now["state"], now["readings"].as_array().unwrap().len()), (&json!("ask"), 2));
        (now["readings"][1]["ears"], now["state"]) = (json!(ears), json!("checking"));
        news(&mut call, 9_500, now);
        let pick = json!({"line_id": "them-1", "fact_id": id(&call, "percent"), "reading": reading});
        call.put(10_000, "command", json!({"command": "fact.pick", "command_id": "k-1", "call": "c_1", "data": pick}));
        assert_eq!(shown(&call), ["40% Friday", "not 40% Friday"][reading]);
        assert_eq!(rests(&mut call, 11_000, "weekday"), 3, "{reading}, {ears}");
    }
}

/// Ear 2's answer for the line as it stands, with these facts.
fn late_ear2(call: &mut Call, at: u64, facts: Value) {
    let shown = json!({"text": shown(call), "from": "ear1"});
    let data = json!({"line_id": "them-1", "made_from": call.now()["heard"]["text"], "shown": shown, "ears": 2, "ear2": {"ms": at - 2_000, "agrees": false}, "facts": facts});
    call.put(at, "settled", data);
}

/// Nobody has to look at a grey ordinary word before its end, and whatever was found about it comes with the end and not before.
#[test]
fn a_grey_word_is_never_red_before_it_ends() {
    let line = "We need a partner for the shop";
    for third in [None, Some("pardon")] {
        let mut call = Call::new("en", "ar", &[]);
        call.end(line, "en");
        let reading = |text: &str| json!({"value": text, "text": text, "ears": 1});
        let place = [10, 17];
        let word = json!({"id": "", "kind": "word", "value": "partner", "state": "held", "ears": 1, "tries": 0, "in_heard": place, "in_shown": place, "readings": [reading("partner"), reading("part")]});
        late_ear2(&mut call, 2_900, json!([word]));
        assert_eq!(seen(&call, "word"), (json!("partner"), "held".into(), vec![1, 1]));
        let (mut now, sent) = (fact(&call, "word").clone(), call.sent.len());
        now["readings"].as_array_mut().unwrap().extend(third.map(reading));
        now["state"] = json!("unsure");
        call.put(4_000, "fact", json!({"line_id": "them-1", "made_from": line, "round": 1, "by": "listen_again", "fact": now}));
        call.until(20_000);
        let kinds: Vec<&Value> = call.sent[sent..].iter().map(|message| &message["type"]).filter(|kind| kind.as_str().unwrap().starts_with("fact.")).collect();
        assert_eq!(kinds, ["fact.unsure"], "{third:?}");
        assert_eq!(seen(&call, "word"), (json!("partner"), "unsure".into(), vec![1; if third.is_some() { 3 } else { 2 }]));
    }
}

const HARD_TO_HEAR: [&str; 3] = ["quiet", "clipped", "gaps"];

/// The other side says the line, and this is how it sounded.
fn sounded(line: &str, sound: Option<&str>) -> Call {
    let mut call = Call::new("en", "ar", &[vec!["Khalid"]]);
    let words: Vec<Value> = line.split(' ').map(|word| json!({"text": word, "conf": 0.97})).collect();
    call.put(2_100, "end", json!({"side": "them", "ear_line": 1, "start_ms": 1_000, "end_ms": 2_000, "text": line, "words": words, "lang": "en", "sound": sound}));
    call
}

/// Nobody could hear the line a second time, so its price is not checked. When the relay knows that it may be another one all the same, our user gets the red
/// line and then the question, as for a clear price: in the same time, one time, and only for a doubt. Nothing else opens it.
#[test]
fn a_price_that_nobody_checked_is_a_question_when_it_may_be_another_one() {
    for (at, state, is_opened) in [(2_600, "checking", true), (7_000, "checking", true), (9_000, "checking", false), (2_600, "clear", false), (2_600, "ask", false), (2_600, "held", false)] {
        let mut call = sounded("We can pay 470,000 riyals first", None);
        call.put(2_500, "not_heard_again", json!({"line_id": "them-1", "why": "busy"}));
        let fact_id = id(&call, "amount");
        assert_eq!(seen(&call, "amount").1, "not_checked");
        let mut news = fact(&call, "amount").clone();
        let own = news["readings"][0].clone();
        news["state"] = json!(state);
        news["readings"] = json!([own, {"value": 74_000, "unit": own["unit"], "text": "74,000 riyals", "ears": 1}]);
        // Two times, as after a break of the connection.
        for more in [0, 50] {
            call.put(at + more, "fact", json!({"line_id": "them-1", "made_from": shown(&call), "round": 1, "by": "ears", "fact": news}));
        }
        call.until(30_000);
        let states: Vec<String> = story(&call, &fact_id).into_iter().map(|(state, _)| state).collect();
        let wanted: &[&str] = if is_opened { &["held", "not_checked", "checking", "ask"] } else { &["held", "not_checked"] };
        assert_eq!(states, wanted, "{at}, {state}");
        assert_eq!(fact(&call, "amount")["readings"].as_array().unwrap().len(), if is_opened { 2 } else { 1 }, "{at}, {state}");
        assert_eq!(seen(&call, "amount").0, json!(470_000), "{at}, {state}: the value never changes by itself");
    }
}

/// Ear 1 wrote no number. One late ear put one there, and the next one hears another at the same words: a doubt with both, as when ear 1 had written
/// one, whether it is still in doubt or a check has made it clear. The same number once more changes nothing.
#[test]
fn a_second_late_ear_is_heard_also_where_ear_1_wrote_no_number() {
    let own = "We can pay riyals first";
    let two = "We can pay two million riyals first";
    for (other, value) in [("We can pay two and a half million riyals first", Some(2_500_000)), ("We can pay nine million riyals first", Some(9_000_000)), (two, None)] {
        for is_clear in [false, true] {
            let mut call = Call::new("en", "ar", &[]);
            call.end(own, "en");
            // Both engines have the same job.
            let job = call.ear2.clone();
            call.until(3_200);
            call.heard(3_400, two);
            call.ear2 = job;
            assert_eq!(seen(&call, "amount").1, "checking", "{}", call.now());
            if is_clear {
                found(&mut call, 4_000, "amount", 1);
                assert_eq!((seen(&call, "amount").0, seen(&call, "amount").1.as_str()), (json!(2_000_000), "clear"));
            }
            let what = format!("{other}, clear before: {is_clear}");
            call.heard(5_000, other);
            let of_it: Vec<&Value> = call.now()["facts"].as_array().unwrap().iter().filter(|fact| fact["kind"] == "amount").collect();
            assert_eq!(of_it.len(), 1, "{what}: one place, one fact, {}", call.now());
            let has = |value: i64| of_it[0]["readings"].as_array().unwrap().iter().any(|reading| reading["value"] == value);
            match value {
                Some(value) => {
                    assert!(has(2_000_000) && has(value), "{what}: {}", call.now());
                    assert_eq!(seen(&call, "amount").1, "checking", "{what}: {}", call.now());
                    call.until(30_000);
                    assert_eq!(seen(&call, "amount").1, "ask", "{what}: {}", call.now());
                }
                None => assert_eq!(seen(&call, "amount").1, if is_clear { "clear" } else { "checking" }, "{what}: {}", call.now()),
            }
        }
    }
}

/// The quiet check heard the same.
fn heard_the_same(call: &mut Call, at: u64, kind: &str) {
    let mut now = fact(call, kind).clone();
    (now["state"], now["ears"], now["readings"][0]["ears"]) = (json!("clear"), json!(3), json!(3));
    call.put(at, "fact", json!({"line_id": "them-1", "made_from": shown(call), "round": 1, "by": "listen_again", "fact": now}));
}

/// A price, a date, a name and a "not": what goes wrong when two ears write the same wrong word.
const KEY_FACTS: [(&str, &str); 4] = [
    ("We can pay 9,000 riyals first", "amount"),
    ("We can start on 13 January", "date"),
    ("You have to ask Khalid about it", "name"),
    ("We will not pay for the logo", "not"),
];

#[test]
fn what_both_ears_heard_in_bad_sound_waits_for_a_quiet_check() {
    for ((line, kind), sound) in KEY_FACTS.into_iter().flat_map(|row| HARD_TO_HEAR.map(|sound| (row, sound))) {
        for is_checked in [true, false] {
            let mut call = sounded(line, Some(sound));
            call.heard(2_900, line);
            let fact_id = id(&call, kind);
            let settled = call.lines("line.settled").next_back().expect("the line is settled");
            assert_eq!((&settled["sound"], &settled["state"], &settled["ears"]), (&json!(sound), &json!("held"), &json!(2)), "{line}");
            assert_eq!((seen(&call, kind).1, seen(&call, kind).2), ("held".into(), vec![2]), "{line}, {sound}");
            if is_checked {
                heard_the_same(&mut call, 3_500, kind);
            }
            call.until(20_000);
            // Nobody checked it: at the end two ears are enough, as for a word that ear 1 was not sure of.
            assert_eq!(story(&call, &fact_id), [("held".into(), 2_100), ("clear".into(), if is_checked { 3_500 } else { 7_950 })], "{line}, {sound}");
        }
    }
}

/// The relay says that somebody hears the fact once more. From then on two ears are not enough: when nobody confirms it, because the answer
/// never comes, comes too late or says nothing, it is not checked. Who heard the same makes it clear, as always.
#[test]
fn a_quiet_check_that_has_begun_has_to_confirm() {
    for (line, kind) in KEY_FACTS {
        for (says, end) in [(None, ("not_checked", 7_950)), (Some("clear"), ("clear", 3_500)), (Some("not_checked"), ("not_checked", 3_500))] {
            let mut call = sounded(line, Some("quiet"));
            call.heard(2_900, line);
            let fact_id = id(&call, kind);
            let before = call.sent.len();
            let begins = |call: &mut Call, at: u64| {
                let now = fact(call, kind).clone();
                assert_eq!(now["state"], "held", "{line}");
                call.put(at, "fact", json!({"line_id": "them-1", "made_from": shown(call), "round": 1, "by": "listen_again", "fact": now}));
            };
            // Two times, as after a break of the connection.
            begins(&mut call, 3_000);
            begins(&mut call, 3_100);
            assert_eq!(call.sent.len(), before, "{line}: nobody sees that it began");
            match says {
                Some("clear") => heard_the_same(&mut call, 3_500, kind),
                Some(state) => {
                    let mut now = fact(&call, kind).clone();
                    now["state"] = json!(state);
                    call.put(3_500, "fact", json!({"line_id": "them-1", "made_from": shown(&call), "round": 1, "by": "listen_again", "fact": now}));
                }
                None => {}
            }
            call.until(9_000);
            if end.0 == "not_checked" {
                // Too late: nothing changes any more.
                heard_the_same(&mut call, 9_100, kind);
            }
            call.until(20_000);
            assert_eq!(story(&call, &fact_id), [("held".into(), 2_100), (end.0.into(), end.1)], "{line}, {says:?}");
        }
    }
}

/// The messages of a whole call without the word for the sound.
fn without_sound(call: &Call) -> Vec<Value> {
    let mut sent = call.sent.clone();
    for message in &mut sent {
        if let Some(line) = message["data"]["line"].as_object_mut() {
            line.remove("sound");
        }
    }
    sent
}

#[test]
fn a_line_with_normal_sound_is_treated_as_one_whose_sound_nobody_knows() {
    for (line, kind) in KEY_FACTS {
        for ear2_at in [2_900, 4_500] {
            let [normal, unknown] = [Some("normal"), None].map(|sound| {
                let mut call = sounded(line, sound);
                call.heard(ear2_at, line);
                assert_eq!(seen(&call, kind).1, "clear", "{line}: at once when both ears agree");
                call.until(20_000);
                call
            });
            assert_eq!(normal.now()["sound"], "normal");
            assert!(unknown.now().get("sound").is_none());
            assert_eq!(without_sound(&normal), without_sound(&unknown));
        }
    }
}

/// One ear is not enough, however good the sound was, also for a value that sounds like no other one.
#[test]
fn one_ear_is_never_enough() {
    let line = "Can you do it for 6,000?";
    for sound in [None, Some("normal")].into_iter().chain(HARD_TO_HEAR.map(Some)) {
        // Nobody can hear it again.
        let mut call = sounded(line, sound);
        call.put(2_500, "not_heard_again", json!({"line_id": "them-1", "why": "no_ear"}));
        assert_eq!(seen(&call, "number").1, "not_checked", "{sound:?}");
        // Ear 2 is late.
        let mut call = sounded(line, sound);
        call.until(4_000);
        assert_eq!(seen(&call, "number").1, "held", "{sound:?}");
        // Somebody calls it clear whom only one ear stands behind.
        if sound.is_some_and(|sound| sound != "normal") {
            let now = fact(&call, "number").clone();
            let alone = json!({"id": now["id"], "kind": "number", "value": now["value"], "state": "clear", "ears": 1, "tries": 0,
                "in_heard": now["in_heard"], "in_shown": now["in_shown"], "readings": now["readings"]});
            call.put(4_100, "fact", json!({"line_id": "them-1", "made_from": line, "round": 1, "by": "ears", "fact": alone}));
            assert_eq!(seen(&call, "number").1, "held", "{sound:?}");
        }
    }
}

#[test]
fn a_late_second_ear_does_not_end_the_wait_of_a_line_with_bad_sound() {
    for ((line, kind), sound) in KEY_FACTS.into_iter().flat_map(|row| HARD_TO_HEAR.map(|sound| (row, sound))) {
        for is_checked in [true, false] {
            let mut call = sounded(line, Some(sound));
            call.until(4_000);
            let fact_id = id(&call, kind);
            call.heard(4_500, line);
            assert_eq!(seen(&call, kind).1, "held", "{line}, {sound}");
            if is_checked {
                heard_the_same(&mut call, 5_500, kind);
            }
            call.until(20_000);
            assert_eq!(story(&call, &fact_id), [("held".into(), 2_100), ("clear".into(), if is_checked { 5_500 } else { 7_950 })], "{line}, {sound}");
            assert_eq!(call.now()["ears"], 2);
        }
    }
}
