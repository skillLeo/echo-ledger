//! Check 6: our user's own rule. The rows stand in `data/rule_cases.json`.

mod rows;
mod talk;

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
        let file = file(&[rule.clone()]);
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

/// They come back to a value that is good: the card has its answer. Our own better offer does not answer theirs.
#[test]
fn its_card_goes_when_they_come_back_to_a_good_value() {
    let mut checks = open(&file(&[rule("r_website")]), None);
    let mut say = |at: usize, line: Value| hear(&mut checks, at, &line).expect("a line of a row");
    let gone = |out: &[Value]| out.iter().filter_map(|out| out.get("gone")).cloned().collect::<Vec<_>>();
    let first = say(0, json!(["them", "The website for 4,000 riyals.", "offer website"]));
    let id = first.iter().find_map(|out| out.get("card")).expect("a card")["item"]["id"].clone();
    assert!(gone(&say(1, json!(["me", "The website for 4,800 riyals.", "offer website"]))).is_empty());
    assert!(gone(&say(2, json!(["them", "The app for 6,000 riyals.", "offer app"]))).is_empty(), "another topic");
    assert_eq!(gone(&say(3, json!(["them", "Okay, 4,800 riyals for the website.", "accept website"]))), [json!({"id": id, "reason": "answered"})]);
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
