//! Check 6: our user's own rule. The rows stand in `data/rule_cases.json`.

mod rows;
mod talk;

use madad_checks::Pack;
use rows::{all, hear, open};
use serde_json::{Value, json};

fn table() -> Value {
    serde_json::from_str(include_str!("../data/rule_cases.json")).expect("data/rule_cases.json is valid JSON")
}

fn the_rows() -> Vec<Value> {
    table()["rows"].as_array().expect("rows").clone()
}

fn rule(id: &str) -> Value {
    table()["rules"].as_array().into_iter().flatten().find(|rule| rule["id"] == id).expect("a rule of the table").clone()
}

fn file(rules: &[Value]) -> Value {
    let mut file = table()["file"].clone();
    file["private"] = json!({"rules": rules});
    file
}

#[test]
fn a_value_against_a_rule_gets_its_private_card_and_nothing_else_does() {
    let mut wrong = Vec::new();
    for row in the_rows() {
        let name = format!("{}, {}", row["lang"].as_str().unwrap_or_default(), row["about"].as_str().unwrap_or_default());
        let rule = rule(row["rule"].as_str().expect("the id of a rule"));
        let file = file(std::slice::from_ref(&rule));
        match all(&file, None, &row["speaks"]) {
            Err(why) => wrong.push(format!("{name}: {why}")),
            Ok(heard) => {
                let topic = file["topics"].as_array().into_iter().flatten().find(|topic| topic["id"] == row["topic"]).map(|topic| json!({"id": topic["id"], "names": topic["names"]}));
                let now = if row["now"] == "included" { json!({"kind": "text", "names": {"en": "Included", "ar": "ضمن السعر", "ur": "قیمت میں شامل"}}) } else { row["now"].clone() };
                let proof = json!([{"kind": "rule", "rule_id": rule["id"], "text": rule["text"]}]);
                let limit = if rule["op"] == "never" { &Value::Null } else { &rule["value"] };
                let must = json!([6, "amber", "check.your_rule", true, topic, rule["op"], limit, now, proof]);
                let is = |card: &Value| {
                    let vars = &card["vars"];
                    json!([card["check"], card["level"], card["title_key"], card["private"], card["topic"], vars["op"], vars["limit"], vars["now"], card["proof"]])
                };
                let cards: Vec<Value> = heard.cards(6).into_iter().map(is).collect();
                if cards != [must.clone()] {
                    wrong.push(format!("{name}: {}\n    is   {}\n    must {must}\n    quiet {:?}", row["speaks"], json!(cards), heard.counts.quiet));
                }
            }
        }
        match all(&file, None, &row["quiet"]) {
            Err(why) => wrong.push(format!("{name}, quiet: {why}")),
            Ok(heard) => {
                let is_known = row["because"].as_str().is_none_or(|rule| heard.counts.quiet.contains_key(rule));
                if !heard.cards(6).is_empty() || !is_known {
                    wrong.push(format!("{name}, quiet: {}\n    {}\n    quiet {:?}", row["quiet"], json!(heard.cards(6)), heard.counts.quiet));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{} are wrong\n{}", wrong.len(), wrong.join("\n"));
}

#[test]
fn enough_rows_in_three_languages() {
    let rows = the_rows();
    assert!(rows.len() >= 30, "{} rows", rows.len());
    for lang in ["en", "ar", "ur"] {
        assert!(rows.iter().filter(|row| row["lang"] == lang).count() >= 8, "too few rows in {lang}");
    }
    for rule in table()["rules"].as_array().into_iter().flatten() {
        assert!(rows.iter().any(|row| row["rule"] == rule["id"]), "no row for {}", rule["id"]);
    }
}

/// They come back to a value that is good: the card has its answer. Our own better offer does not answer theirs. The file has a deal
/// for the website, so the same line has a card for that too, and it goes with their yes to our offer.
#[test]
fn its_card_goes_when_they_come_back_to_a_good_value() {
    let mut checks = open(&file(&[rule("r_website")]), None);
    let mut say = |at: usize, line: Value| hear(&mut checks, at, &line).expect("a line of a row");
    let gone = |out: &[Value]| out.iter().filter_map(|out| out.get("gone")).cloned().collect::<Vec<_>>();
    let first = say(0, json!(["them", "The website for 4,000 riyals.", "offer website"]));
    let cards: Vec<&Value> = first.iter().filter_map(|out| out.get("card")).map(|card| &card["item"]).collect();
    assert_eq!(cards.iter().map(|card| &card["check"]).collect::<Vec<_>>(), [&json!(1), &json!(6)]);
    let answered: Vec<Value> = cards.iter().map(|card| json!({"id": card["id"], "reason": "answered"})).collect();
    assert!(gone(&say(1, json!(["me", "The website for 4,800 riyals.", "offer website"]))).is_empty());
    assert!(gone(&say(2, json!(["them", "The app for 6,000 riyals.", "offer app"]))).is_empty(), "another topic");
    assert_eq!(gone(&say(3, json!(["them", "Okay, 4,800 riyals for the website.", "accept website"]))), answered);
}

/// A rule that nobody can ever compare with anything is not used: it would only look as if it watched.
#[test]
fn a_rule_that_can_never_speak_is_not_used() {
    let lines = json!([["them", "The website for 4,000 riyals.", "offer website"]]);
    let mut words = rule("r_website");
    words["value"] = json!({"kind": "text", "names": {"en": "cheap", "ar": "رخيص", "ur": "سستا"}});
    let mut nothing = rule("r_website");
    nothing.as_object_mut().expect("a rule").remove("value");
    let mut never = rule("r_instalments");
    never.as_object_mut().expect("a rule").remove("value");
    for rule in [words, nothing, never] {
        let heard = all(&file(&[rule]), None, &lines).expect("a row");
        assert!(heard.cards(6).is_empty());
    }
}

/// The counts go into a log: no name in them may tell that this person has a rule.
#[test]
fn the_counts_are_the_same_with_and_without_a_rule_but_for_the_card() {
    for row in the_rows() {
        let rule = rule(row["rule"].as_str().expect("the id of a rule"));
        let with = all(&file(&[rule]), None, &row["quiet"]).expect("a row").counts;
        let without = all(&file(&[]), None, &row["quiet"]).expect("a row").counts;
        assert!(with == without, "{}", row["about"]);
    }
}

#[test]
fn an_entry_that_cannot_be_used_is_counted_and_does_not_say_which_list_it_was_in() {
    let left_out = |file: &Value| Pack::read(&file.to_string()).expect("a pack").left_out();
    let every_rule: Vec<Value> = table()["rules"].as_array().expect("rules").clone();
    assert_eq!(left_out(&file(&every_rule)), 0, "all rules of the table can be used");
    // A "never" with nothing to compare, a limit without a value, a word that is no rule, and a rule without its text.
    let neither = json!({"id": "r_1", "kind": "price", "op": "never", "text": "Never work at night."});
    let no_limit = json!({"id": "r_2", "topic": "website", "kind": "price", "op": "at_least", "text": "Not too cheap."});
    let other_op = json!({"id": "r_3", "topic": "website", "kind": "price", "op": "about", "value": {"kind": "amount", "value": 5000, "unit": "SAR"}, "text": "About five thousand."});
    let no_text = json!({"id": "r_4", "topic": "website", "kind": "price", "op": "at_least", "value": {"kind": "amount", "value": 5000, "unit": "SAR"}});
    for broken in [&neither, &no_limit, &other_op, &no_text] {
        assert_eq!(left_out(&file(&[every_rule[0].clone(), broken.clone()])), 1, "{broken}");
    }
    assert_eq!(left_out(&file(&[neither, no_limit, other_op, no_text])), 4);
    let mut promise = file(&[]);
    promise["promises"] = json!([{"id": "p_1", "by": "them", "due": "2026-12-08"}]);
    assert_eq!(left_out(&promise), 1, "a promise that does not say what was promised");
    let mut topic = file(&[]);
    let twice = topic["topics"][0].clone();
    topic["topics"].as_array_mut().expect("topics").push(twice);
    assert_eq!(left_out(&topic), 1, "a topic that stands there twice");
}
