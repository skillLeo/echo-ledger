//! "Inshallah", "we will see", "God willing next week": a soft yes without a day. Our user gets the question for one, whoever he
//! is, once for each topic. The rows stand in `data/day_cases.json`. A new mistake becomes a new row first.

mod talk;

use madad_checks::{Checks, Look, Step};
use madad_record::record::{Line, State};
use serde_json::{Value, json};
use talk::{answer, asked, call, give_pack, json as json_of, later, line, open_call, pack, state};

const PAYMENT: &str = "t-first-payment";

/// Without an answer of the first look: this check needs none.
fn hear(checks: &mut Checks, line: &Line) -> Vec<Value> {
    let (step, mut out) = checks.line(line);
    if let Step::Look(id) = step {
        out.extend(checks.no_look(&id));
    }
    json_of(out)
}

/// The topics somebody has to ask a day for, `none` for an unknown one.
fn asks(out: &[Value]) -> Vec<&str> {
    out.iter().filter_map(|out| out.get("no_day")).map(|no_day| no_day["topic"].as_str().unwrap_or("none")).collect()
}

fn gone(id: &str) -> Value {
    json!({"no_day_gone": id})
}

fn no_day(id: &str, topic: &str) -> Value {
    json!({"no_day": {"line_id": id, "topic": topic}})
}

#[test]
fn a_soft_yes_without_a_day_asks_for_one_in_every_country() {
    let table: Value = serde_json::from_str(include_str!("../data/day_cases.json")).expect("data/day_cases.json is valid JSON");
    let mut wrong = Vec::new();
    for row in table["soft_yes"].as_array().expect("a list of rows") {
        for text in row["say"].as_object().expect("lines by language").values().filter_map(Value::as_array).flatten().filter_map(Value::as_str) {
            for country in ["SA", "PK", "GB", ""] {
                let mut call = call(Some("p_test"));
                call["sides"]["me"] = if country.is_empty() { json!({"lang": "en"}) } else { json!({"lang": "en", "country": country}) };
                let mut checks = Checks::new().with_extra_work();
                state(&mut checks, &call, 0);
                give_pack(&mut checks, &pack());
                let before = row["before"].as_array().expect("the lines before");
                for (i, said) in before.iter().enumerate() {
                    let id = format!("{}-{}", said[0].as_str().expect("a side"), i + 1);
                    assert!(asks(&hear(&mut checks, &line(&id, 4_000 * i as u64, said[1].as_str().expect("a text")))).is_empty(), "{}", row["id"]);
                }
                let id = format!("{}-{}", row["side"].as_str().unwrap_or("them"), before.len() + 1);
                let out = hear(&mut checks, &line(&id, 4_000 * before.len() as u64, text));
                if asks(&out) != Vec::from_iter(row["asks"].as_str()) {
                    wrong.push(format!("{} for {country:?}: {text} gives {:?}, not {}", row["id"], asks(&out), row["asks"]));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{} lines are wrong\n{}", wrong.len(), wrong.join("\n"));
}

/// Our question for the first payment, and their soft yes to it.
fn asked_for_the_payment() -> Checks {
    let mut checks = open_call();
    assert!(hear(&mut checks, &line("me-1", 0, "Can you send the first payment?")).is_empty());
    // Nothing else comes: our user is in Riyadh and knows the word, so check 8 has no card for it.
    assert_eq!(hear(&mut checks, &line("them-2", 4_000, "Inshallah.")), [no_day("them-2", PAYMENT)]);
    checks
}

#[test]
fn once_for_each_topic() {
    let mut checks = asked_for_the_payment();
    assert!(hear(&mut checks, &line("them-3", 30_000, "The first payment, inshallah.")).is_empty(), "asked for already");
    assert_eq!(asks(&hear(&mut checks, &line("them-4", 34_000, "And the app, inshallah."))), ["t-app"], "another topic");
    // The line that brought it is gone, so the next one may bring it again.
    assert_eq!(json_of(checks.line_gone("them-2")), [gone("them-2")]);
    assert_eq!(asks(&hear(&mut checks, &line("them-5", 60_000, "The first payment, inshallah."))), [PAYMENT]);
    // Another file is another person.
    state(&mut checks, &call(Some("p_other")), 70_000);
    state(&mut checks, &call(Some("p_test")), 71_000);
    give_pack(&mut checks, &pack());
    assert_eq!(asks(&hear(&mut checks, &line("them-6", 80_000, "The first payment, inshallah."))), [PAYMENT]);
}

/// Their line runs on over the moment in which our user picks another file and comes back, and is not settled again yet. What was asked
/// because of it belongs to the file of before.
#[test]
fn what_was_asked_for_another_file_is_forgotten() {
    let mut checks = asked_for_the_payment();
    for (file, at_ms) in [("p_other", 4_400), ("p_test", 4_600)] {
        state(&mut checks, &call(Some(file)), at_ms);
    }
    give_pack(&mut checks, &pack());
    let again = later(&line("them-2", 4_000, "The first"), 2, State::Held);
    assert!(hear(&mut checks, &again).is_empty());
    assert_eq!(asks(&hear(&mut checks, &line("them-3", 9_000, "The first payment, inshallah."))), [PAYMENT]);
}

/// Check 8 has its card for a user in London, who may not know the word, and it is as it was. The question comes in the same step:
/// so whoever shows them never has two for one line.
#[test]
fn the_card_with_the_meaning_and_the_question_come_together() {
    let mut call = call(Some("p_test"));
    call["sides"]["me"] = json!({"lang": "en", "tz": "Europe/London", "country": "GB"});
    let mut checks = Checks::new().with_extra_work();
    state(&mut checks, &call, 0);
    give_pack(&mut checks, &pack());
    hear(&mut checks, &line("me-1", 0, "Can you send the first payment?"));
    let (step, out) = checks.line(&line("them-2", 4_000, "Inshallah."));
    assert_eq!(step, Step::Quiet, "neither of them asks a model");
    let out = json_of(out);
    assert_eq!((out.len(), asks(&out)), (2, vec![PAYMENT]));
    assert!(out.iter().any(|out| out.get("card").is_some()));
    // The day is there: the question goes. The word still means what it means.
    assert_eq!(hear(&mut checks, &line("them-3", 8_000, "On Sunday.")).iter().filter(|out| out.get("gone").is_none()).collect::<Vec<_>>(), [&gone("them-2")]);
}

/// Whoever names the day: there is nothing left to ask, and it is not asked again later.
#[test]
fn a_day_named_later_takes_it_back_for_good() {
    for (id, text) in [("them-3", "On Sunday."), ("me-3", "Is Sunday good for you?"), ("them-3", "بكرة."), ("them-3", "اتوار کو۔")] {
        let mut checks = asked_for_the_payment();
        assert_eq!(hear(&mut checks, &line(id, 8_000, text)).first(), Some(&gone("them-2")), "{text}");
        for n in 4..8 {
            hear(&mut checks, &line(&format!("me-{n}"), 8_000 + 4_000 * n, "All right."));
        }
        assert!(asks(&hear(&mut checks, &line("them-9", 60_000, "The first payment, inshallah."))).is_empty(), "{text}");
    }
    let mut checks = asked_for_the_payment();
    assert!(hear(&mut checks, &line("them-3", 8_000, "Next week.")).is_empty(), "a week is no day");
}

/// The second ear hears a day in our question, or other words in theirs.
#[test]
fn what_it_stands_on_may_change() {
    let mut checks = asked_for_the_payment();
    let mut ours = line("me-1", 0, "Can you send the first payment on Sunday?");
    ours.rev = 2;
    assert!(hear(&mut checks, &ours).contains(&gone("them-2")), "the day was in our question");
    let mut checks = asked_for_the_payment();
    let mut theirs = line("them-2", 4_000, "In Sharjah.");
    theirs.rev = 2;
    assert_eq!(hear(&mut checks, &theirs), [gone("them-2")]);
    // The same words once more: nothing new.
    let mut checks = asked_for_the_payment();
    assert!(hear(&mut checks, &later(&line("them-2", 4_000, "Inshallah."), 2, State::Clear)).is_empty());
}

/// A price in the same line stays as it was said: given again it would look like the newest one.
#[test]
fn a_price_beside_it_is_not_said_again() {
    let mut checks = open_call();
    let (step, _) = checks.line(&line("them-1", 0, "Four thousand riyals for the website, inshallah."));
    let out = json_of(checks.look(&asked(step), Look::new(answer("offer", &[("f1", "t-website")]))));
    assert!(out.iter().any(|out| out.get("said").is_some()), "a price");
    assert_eq!(asks(&out), ["t-website"]);
    assert_eq!(hear(&mut checks, &line("them-2", 4_000, "On Sunday.")), [gone("them-1")]);
    // The whole line goes: one word for all of it.
    let out = json_of(checks.line_gone("them-1"));
    assert!(out.contains(&json!({"unsaid": "them-1"})) && !out.contains(&gone("them-1")));
}

#[test]
fn quiet_while_the_checks_do_not_speak() {
    for (field, value) in [("checks", "off"), ("checks", "paused"), ("level", "captions")] {
        let mut checks = open_call();
        let mut call = call(Some("p_test"));
        call[field] = json!(value);
        state(&mut checks, &call, 0);
        assert!(hear(&mut checks, &line("them-1", 0, "The first payment, inshallah.")).is_empty(), "{field} {value}");
    }
}

/// A line comes from outside, and its words are compared with each other.
#[test]
fn a_line_longer_than_anybody_speaks_is_quiet_and_asks_no_model() {
    let mut checks = asked_for_the_payment();
    let long = |times: usize| format!("{}the app is 4000 riyals, inshallah.", "and we will see ".repeat(times));
    let many = line("them-4", 8_000, &("5 riyals. ".repeat(250) + "And the app, inshallah."));
    assert!(many.facts.len() > 100, "{} facts", many.facts.len());
    for too_long in [line("them-3", 8_000, &long(400)), many] {
        let (step, out) = checks.line(&too_long);
        assert!(step == Step::Quiet && out.is_empty(), "{}", too_long.id);
    }
    assert_eq!(asks(&hear(&mut checks, &line("them-5", 16_000, &long(20)))), ["t-app"], "a long one that somebody can say");
    // It grew after it was finished: what it brought goes.
    let mut longer = line("them-5", 16_000, &long(400));
    longer.rev = 2;
    assert_eq!(hear(&mut checks, &longer), [gone("them-5")]);
}

#[test]
fn it_costs_no_question_to_a_model() {
    let mut checks = asked_for_the_payment();
    assert_eq!(checks.counts().looks, 0);
    assert_eq!(checks.line(&line("them-3", 8_000, "We will see.")).0, Step::Quiet);
}
