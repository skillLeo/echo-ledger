//! Checks 4 and 8. The rows stand in `data/day_cases.json`; every date in them was worked out by hand. A new mistake becomes a
//! new row first.

mod talk;

use madad_checks::{Checks, Look, Step};
use madad_days::days::name;
use madad_record::record::Line;
use serde_json::{Value, json};
use talk::{answer, asked, call, give_pack, json as json_of, line, pack, state};

fn rows(list: &str) -> Vec<Value> {
    let table: Value = serde_json::from_str(include_str!("../data/day_cases.json")).expect("data/day_cases.json is valid JSON");
    table[list].as_array().expect("a list of rows").clone()
}

/// Every line of a row, with a name for it.
fn lines(row: &Value) -> Vec<(String, String)> {
    let all = row["say"].as_object().expect("lines by language");
    let of =
        |(lang, lines): (&String, &Value)| lines.as_array().into_iter().flatten().map(|text| (format!("{} {lang}: {text}", row["id"]), text.as_str().unwrap_or_default().into())).collect::<Vec<_>>();
    all.iter().flat_map(of).collect()
}

fn a_call(row: &Value) -> Value {
    let mut call = call(Some("p_test"));
    call["wall"] = row["wall"].clone();
    call["checks"] = row["look"].get("checks").cloned().unwrap_or(json!("on"));
    for side in ["me", "them"] {
        call["sides"][side] = json!({"lang": "en"});
        for field in ["country", "city"] {
            if let Some(value) = row[side].get(field) {
                call["sides"][side][field] = value.clone();
            }
        }
    }
    call
}

/// With the cards of check 4, whether the product shows them or not.
fn open(call: &Value, pack: &Value) -> Checks {
    opened(Checks::with_days_off(), call, pack)
}

fn opened(mut checks: Checks, call: &Value, pack: &Value) -> Checks {
    state(&mut checks, call, 0);
    give_pack(&mut checks, pack);
    checks
}

/// The line of a row, and all that comes out. The first look says what the row says, for every value it was asked about.
fn hear(checks: &mut Checks, line: &Line, look: &Value) -> Vec<Value> {
    let (step, mut out) = checks.line(line);
    if let Step::Look(id) = step {
        if look == "none" {
            out.extend(checks.no_look(&id));
            return json_of(out);
        }
        let question: Value = serde_json::from_str(&checks.question(&id).expect("it waits").call()).expect("a question");
        let topic = look["topic"].as_str().map_or("none", |topic| if topic == "payment" { "t-first-payment" } else { topic });
        let facts: Vec<(&str, &str)> = question["line"]["facts"].as_array().into_iter().flatten().filter_map(|fact| Some((fact["f"].as_str()?, topic))).collect();
        let mut said = answer(look["act"].as_str().unwrap_or("offer"), &facts);
        said["use"] = look.get("use").cloned().unwrap_or(json!("now"));
        for fact in said["facts"].as_array_mut().into_iter().flatten() {
            fact["use"] = look.get("fact_use").cloned().unwrap_or(json!("now"));
        }
        out.extend(checks.look(&id, Look::new(said)));
    }
    json_of(out)
}

fn cards(out: &[Value]) -> Vec<&Value> {
    out.iter().filter_map(|out| out.get("card")).map(|card| &card["item"]).collect()
}

#[test]
fn a_day_off_gets_its_card_and_nothing_else_does() {
    let mut wrong = Vec::new();
    for row in rows("days") {
        for (name_of_line, text) in lines(&row) {
            let mut checks = open(&a_call(&row), &pack());
            let id = format!("{}-1", row["side"].as_str().expect("a side"));
            let out = hear(&mut checks, &line(&id, 0, &text), &row["look"]);
            let cards = cards(&out);
            let expected = &row["card"];
            if expected.is_null() || cards.len() != 1 {
                if !(expected.is_null() && cards.is_empty()) {
                    wrong.push(format!("{name_of_line}: {} cards, {}", cards.len(), json!(cards)));
                }
                continue;
            }
            let vars = &cards[0]["vars"];
            let off: Vec<&Value> = vars["days"].as_array().into_iter().flatten().filter(|day| day["off"] == true).map(|day| &day["date"]).collect();
            let country = expected["country"].as_str().expect("a country");
            let holiday = expected["holiday"].as_str().map(|day| json!({"en": name(country, day, "en"), "ar": name(country, day, "ar"), "ur": name(country, day, "ur")}));
            let is = json!({"date": vars["date"], "country": vars["country"], "reason": vars["reason"], "holiday": vars["holiday"], "expected": vars["expected"], "better": vars["better"], "off": off, "week": vars["days"].as_array().map(Vec::len)});
            let must = json!({"date": expected["date"], "country": country, "reason": expected["reason"], "holiday": holiday, "expected": expected["expected"], "better": expected["better"], "off": expected["off"], "week": 7});
            let proof = &cards[0]["proof"][0];
            let is_proved = proof["kind"] == "calendar" && proof["country"] == country && proof["date"] == expected["date"] && proof["names"] == vars["holiday"];
            let is_right = (&cards[0]["check"], &cards[0]["level"], &cards[0]["title_key"]) == (&json!(4), &json!("amber"), &json!("check.day_off"));
            if is != must || !is_proved || !is_right {
                wrong.push(format!("{name_of_line}:\n    is   {is}\n    must {must}\n    proof {proof}"));
            }
            let id = cards[0]["id"].as_str().expect("an id");
            for (date, answers) in row["tap"].as_object().into_iter().flatten() {
                let again = json_of(checks.day(id, date));
                let is = again.first().map(|out| (&out["card"]["item"]["id"], &out["card"]["item"]["vars"]["better"]));
                if is != answers.as_bool().expect("yes or no").then_some((&json!(id), &json!(date))) {
                    wrong.push(format!("{name_of_line}: {date} on the small week gives {}", json!(again)));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{} lines are wrong\n{}", wrong.len(), wrong.join("\n"));
}

/// Check 4 is switched off: no card, and the counts say why, for exactly the lines that would have one.
#[test]
fn switched_off_a_day_off_has_no_card_and_says_why() {
    let mut wrong = Vec::new();
    for row in rows("days") {
        for (name_of_line, text) in lines(&row) {
            let mut checks = opened(Checks::new().with_extra_work(), &a_call(&row), &pack());
            let id = format!("{}-1", row["side"].as_str().expect("a side"));
            let out = hear(&mut checks, &line(&id, 0, &text), &row["look"]);
            let is_told = checks.counts().quiet.contains_key("day_off_is_switched_off");
            if !cards(&out).is_empty() || is_told == row["card"].is_null() {
                wrong.push(format!("{name_of_line}: {}, told: {is_told}", json!(cards(&out))));
            }
        }
    }
    assert!(wrong.is_empty(), "{} lines are wrong\n{}", wrong.len(), wrong.join("\n"));
}

/// The same lines for a person of our trial: exactly the cards that the check has when it is on. For everybody else the check says that
/// it had one, so nobody is told that all is well.
#[test]
fn on_trial_a_day_off_has_its_card_and_without_it_the_check_says_that_it_hid_one() {
    let mut wrong = Vec::new();
    for row in rows("days") {
        for (name_of_line, text) in lines(&row) {
            let play = |mut checks: Checks, trial: &[u8]| {
                checks.try_out(trial);
                let mut checks = opened(checks, &a_call(&row), &pack());
                let out = hear(&mut checks, &line(&format!("{}-1", row["side"].as_str().expect("a side")), 0, &text), &row["look"]);
                (json!(cards(&out)), checks.hid_a_card())
            };
            let (shown, tried, others) = (play(Checks::with_days_off(), &[]), play(Checks::new(), &[3, 4]), play(Checks::new(), &[3]));
            if tried != shown || shown.1 || others != (json!([]), !row["card"].is_null()) {
                wrong.push(format!("{name_of_line}:\n    on      {shown:?}\n    tried   {tried:?}\n    others  {others:?}"));
            }
        }
    }
    assert!(wrong.is_empty(), "{} lines are wrong\n{}", wrong.len(), wrong.join("\n"));
}

#[test]
fn a_word_the_other_side_may_not_know() {
    let mut wrong = Vec::new();
    for row in rows("other_words") {
        for (name_of_line, text) in lines(&row) {
            let mut checks = opened(Checks::new().with_extra_work(), &a_call(&row), &pack());
            let id = format!("{}-1", row["side"].as_str().expect("a side"));
            let out = hear(&mut checks, &line(&id, 0, &text), &row["look"]);
            let is: Vec<Value> = cards(&out).into_iter().map(|card| json!([card["check"], card["level"], card["title_key"], card["vars"]["clock"], card["vars"]["number"]])).collect();
            let expected = row["card"].as_object().map(|card| json!([8, "teal", "check.other_words", card.get("clock"), card.get("number")]));
            if is != Vec::from_iter(expected.clone()) {
                wrong.push(format!("{name_of_line}:\n    is   {}\n    must {}", json!(is), json!(expected)));
            }
            for card in cards(&out) {
                let said = card["vars"]["said"].as_str().unwrap_or_default();
                if said.is_empty() || !text.contains(said) || card["proof"][0]["kind"] != "this_call" {
                    wrong.push(format!("{name_of_line}: it says {said:?} with {}", card["proof"]));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{} lines are wrong\n{}", wrong.len(), wrong.join("\n"));
}

const GO_LIVE: &str = "t-go-live";

fn pack_with_a_launch() -> Value {
    let mut pack = pack();
    let launch = json!({"id": GO_LIVE, "kind": "date", "names": {"en": "Go live", "ar": "الإطلاق", "ur": "لائیو ہونا"}, "words": {"en": ["go live"], "ar": ["الإطلاق"]}});
    pack["topics"].as_array_mut().expect("topics").push(launch);
    pack
}

/// The three calls of the story, with the very lines they hold.
#[test]
fn the_story_gives_its_two_cards_and_takes_the_first_one_back() {
    for lang in ["en", "ar", "ur"] {
        let path = format!("{}/../../tools/madad-pretend-call/calls/story-{lang}.jsonl", env!("CARGO_MANIFEST_DIR"));
        let story: Vec<Value> = std::fs::read_to_string(&path).expect(&path).lines().filter_map(|line| serde_json::from_str(line).ok()).collect();
        let first = story.iter().find(|message| message["type"] == "call.state").expect("a state of the call");
        let mut call = first["data"].clone();
        (call["state"], call["file_id"]) = (json!("live"), json!("p_test"));
        // The story does not say yet in which city they are, and without it there is no clock.
        (call["sides"]["me"]["city"], call["sides"]["them"]["city"]) = (json!("riyadh"), json!("london"));
        let mut checks = open(&call, &pack_with_a_launch());
        let line = |id: &str| -> Line {
            let mut lines = story.iter().filter_map(|message| message["data"].as_object()).flat_map(|data| data.values()).chain(story.iter().map(|message| &message["data"]));
            let last = lines.rfind(|line| line["id"] == id && line["shown"].is_object() && line["state"] == "clear").expect("a clear line");
            serde_json::from_value(last.clone()).expect("a line")
        };
        let of_story = |check: u32| story.iter().map(|message| &message["data"]["card"]).find(|card| card["check"] == check).expect("a card of the story");
        let same = |card: &Value, check: u32, fields: &[&str]| {
            for field in fields {
                assert_eq!(card[field], of_story(check)[field], "{lang}: {field} of check {check}");
            }
        };
        let out = hear(&mut checks, &line("them-7"), &json!({"topic": GO_LIVE}));
        let [card] = cards(&out)[..] else { panic!("{lang}: {out:?}") };
        same(card, 4, &["check", "level", "title_key", "topic", "vars", "proof", "why"]);
        let id = card["id"].clone();
        let out = hear(&mut checks, &line("me-6"), &json!({"topic": GO_LIVE}));
        assert!(out.contains(&json!({"gone": {"id": id, "reason": "answered"}})), "{lang}: {out:?}");
        let [card] = cards(&out)[..] else { panic!("{lang}: {out:?}") };
        same(card, 8, &["check", "level", "title_key", "vars", "why"]);
        assert_eq!(card["proof"][0]["quote"], of_story(8)["proof"][0]["quote"], "{lang}");
    }
}

fn story_call() -> Value {
    let mut call = call(Some("p_test"));
    (call["sides"]["me"]["city"], call["sides"]["them"]["city"]) = (json!("riyadh"), json!("london"));
    call
}

#[test]
fn most_lines_with_a_day_cost_nothing() {
    let mut checks = open(&story_call(), &pack());
    for (i, text) in ["Let's talk on Wednesday.", "I will call you tomorrow.", "نتكلم يوم الخميس.", "جمعرات کو بات کرتے ہیں۔", "We spoke last Friday.", "Every Friday."].into_iter().enumerate()
    {
        let (step, out) = checks.line(&line(&format!("them-{i}"), 5_000 * i as u64, text));
        assert!(step == Step::Quiet && out.is_empty(), "{text}");
    }
    assert_eq!(checks.counts().looks, 0);
    assert!(checks.line(&line("them-9", 60_000, "Let's talk on Friday.")).0 != Step::Quiet, "Friday is off in Riyadh");
}

#[test]
fn one_card_for_one_day() {
    let look = json!({"topic": GO_LIVE});
    let friday = line("them-1", 0, "Can it be live on Friday the 15th of January?");
    let mut checks = open(&story_call(), &pack_with_a_launch());
    let out = hear(&mut checks, &friday, &look);
    let id = cards(&out)[0]["id"].clone();
    let again = hear(&mut checks, &line("them-2", 5_000, "So Friday the 15th of January, yes?"), &look);
    assert!(cards(&again).is_empty(), "the card is there: {again:?}");
    // A good day for something else is no answer, a good day for the same thing is one.
    let payment = hear(&mut checks, &line("me-1", 9_000, "The first payment is on the 13th of January."), &json!({"topic": "payment"}));
    assert!(!payment.iter().any(|out| out.get("gone").is_some()), "{payment:?}");
    let good = hear(&mut checks, &line("me-2", 13_000, "Thursday the 14th of January is better."), &look);
    assert!(good.contains(&json!({"gone": {"id": id, "reason": "answered"}})), "{good:?}");
}

#[test]
fn each_word_once_in_a_call() {
    let mut checks = open(&story_call(), &pack());
    let maghrib = |id: &str, start_ms: u64| line(id, start_ms, "Let's talk after Maghrib.");
    let none = Value::Null;
    assert_eq!(cards(&hear(&mut checks, &maghrib("me-1", 0), &none)).len(), 1);
    assert!(hear(&mut checks, &maghrib("me-2", 5_000), &none).is_empty(), "the second time everybody knows it");
    // The line that said it is gone, and its card with it: the next one may say it again.
    checks.line_gone("me-1");
    assert_eq!(cards(&hear(&mut checks, &maghrib("me-3", 9_000), &none)).len(), 1);
    // Another file: another person.
    state(&mut checks, &call(Some("p_other")), 20_000);
    let mut other = story_call();
    other["file_id"] = json!("p_third");
    state(&mut checks, &other, 21_000);
    assert_eq!(cards(&hear(&mut checks, &maghrib("me-4", 25_000), &none)).len(), 1);
}

#[test]
fn a_card_of_the_small_week_only_while_it_is_open() {
    let mut checks = open(&story_call(), &pack());
    let out = hear(&mut checks, &line("them-1", 0, "Can it be live on Friday the 15th of January?"), &Value::Null);
    let id = cards(&out)[0]["id"].as_str().expect("an id").to_string();
    assert_eq!(checks.day(&id, "2027-01-12").len(), 1);
    assert!(checks.day("card-of-nobody", "2027-01-12").is_empty());
    for date in ["", "2027-01-32", "12 January", "2027-01-1", "2027-02-12"] {
        assert!(checks.day(&id, date).is_empty(), "{date:?}");
    }
    checks.line_gone("them-1");
    assert!(checks.day(&id, "2027-01-12").is_empty());
}

/// The look is asked while everything is fine, and what is known changes before its answer comes.
#[test]
fn what_is_known_when_the_answer_comes_counts() {
    let friday = line("them-1", 0, "Let's talk on Friday.");
    for (what, value) in [("country", json!("GB")), ("country", Value::Null), ("country", json!("??"))] {
        let mut checks = open(&story_call(), &pack());
        let id = asked(checks.line(&friday).0);
        let mut call = story_call();
        call["sides"]["me"] = json!({"lang": "ar"});
        if !value.is_null() {
            call["sides"]["me"][what] = value;
        }
        state(&mut checks, &call, 0);
        assert!(checks.look(&id, Look::new(answer("offer", &[("f1", "none")]))).is_empty(), "{call}");
    }
}

/// Nothing a message holds may stop the relay.
#[test]
fn a_wall_that_is_none_is_quiet() {
    for wall in [
        "",
        "2026-12-22",
        "2026-12-22T",
        "2026-12-22T11:05",
        "2026-12-22T11:05:00",
        "2026-12-22T11:05:00+",
        "2026-12-22T11:05:00+3",
        "2026-12-22T11:05:00+999999999:00",
        "2026-12-22T99999999+03:00",
        "٢٠٢٦-١٢-٢٢T11:05:00+03:00",
        "2026-12-22Tأأأأ+03:00",
    ] {
        let mut call = story_call();
        call["wall"] = json!(wall);
        let mut checks = open(&call, &pack());
        assert!(checks.line(&line("them-1", 0, "Let's talk on Friday.")).0 == Step::Quiet, "{wall}");
    }
    for wall in ["2026-12-22T11:05:00.250+03:00", "2026-12-22T08:05:00Z", "2026-12-22T03:05:00-05:00"] {
        let mut call = story_call();
        call["wall"] = json!(wall);
        let mut checks = open(&call, &pack());
        assert!(checks.line(&line("them-1", 0, "Let's talk on Friday.")).0 != Step::Quiet, "{wall}");
    }
}
