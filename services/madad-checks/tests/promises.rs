//! Check 5: a promise that was not kept. The rows stand in `data/promise_cases.json`.

mod rows;
mod talk;

use rows::{all, hear, open};
use serde_json::{Value, json};

fn table() -> Value {
    serde_json::from_str(include_str!("../data/promise_cases.json")).expect("data/promise_cases.json is valid JSON")
}

fn the_rows() -> Vec<Value> {
    table()["rows"].as_array().expect("rows").clone()
}

fn promise(id: &Value) -> Value {
    table()["file"]["promises"].as_array().into_iter().flatten().find(|promise| promise["id"] == *id).expect("a promise of the file").clone()
}

#[test]
fn a_promise_that_was_not_kept_gets_its_card_and_nothing_else_does() {
    let file = &table()["file"];
    let mut wrong = Vec::new();
    for row in the_rows() {
        let name = format!("{}, {}", row["lang"].as_str().unwrap_or_default(), row["about"].as_str().unwrap_or_default());
        match all(file, None, &row["speaks"]) {
            Err(why) => wrong.push(format!("{name}: {why}")),
            Ok(heard) => {
                let promise = promise(&row["card"][0]);
                let must = json!([5, "amber", "check.promise", promise["by"], promise["what"], promise["due"], row["card"][1], row["card"][2], promise["proof"]]);
                let is = |card: &Value| {
                    let vars = &card["vars"];
                    json!([card["check"], card["level"], card["title_key"], vars["by"], vars["what"], vars["due"], vars["new_due"], vars["times"], card["proof"]])
                };
                let cards: Vec<Value> = heard.cards(5).into_iter().map(is).collect();
                if cards != [must.clone()] {
                    wrong.push(format!("{name}: {}\n    is   {}\n    must {must}\n    quiet {:?}", row["speaks"], json!(cards), heard.counts.quiet));
                }
            }
        }
        match all(file, None, &row["quiet"]) {
            Err(why) => wrong.push(format!("{name}, quiet: {why}")),
            Ok(heard) => {
                let is_known = row["because"].as_str().is_none_or(|rule| heard.counts.quiet.contains_key(rule));
                if !heard.cards(5).is_empty() || !is_known {
                    wrong.push(format!("{name}, quiet: {}\n    {}\n    quiet {:?}", row["quiet"], json!(heard.cards(5)), heard.counts.quiet));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{} are wrong\n{}", wrong.len(), wrong.join("\n"));
}

/// A card says that somebody broke their word. The plain name of the thing in an everyday line says nothing like it.
#[test]
fn everyday_words_about_it_say_nothing_about_a_promise() {
    let table = table();
    let (everyday, mut loud) = (&table["everyday"], Vec::new());
    for line in everyday["lines"].as_array().expect("lines") {
        match all(&table["file"], everyday["wall"].as_str(), &json!([[line[1], line[2], line[3]]])) {
            Err(why) => loud.push(format!("{line}: {why}")),
            Ok(heard) if !heard.cards(5).is_empty() => loud.push(format!("{line}: {}", json!(heard.cards(5)))),
            Ok(_) => {}
        }
    }
    assert!(loud.is_empty(), "{} are wrong\n{}", loud.len(), loud.join("\n"));
}

#[test]
fn enough_rows_in_three_languages() {
    let rows = the_rows();
    assert!(rows.len() >= 30, "{} rows", rows.len());
    for lang in ["en", "ar", "ur"] {
        assert!(rows.iter().filter(|row| row["lang"] == lang).count() >= 8, "too few rows in {lang}");
    }
}

/// On its last day a promise is not late yet, whatever the clock of the other side says. The day after, it is.
#[test]
fn it_is_late_only_when_its_last_day_is_over_where_the_one_lives_who_promised() {
    let file = &table()["file"];
    let lines = json!([["me", "When will you pay for the logo?", "question"]]);
    let cards = |wall: &str, lines: &Value| all(file, Some(wall), lines).map(|heard| heard.cards(5).len());
    // 20 December is over in Riyadh, but not yet in London.
    let not_asked = json!([["me", "When will you pay for the logo?"]]);
    assert_eq!(cards("2026-12-21T01:30:00+03:00", &not_asked), Ok(0));
    assert_eq!(cards("2026-12-21T03:30:00+03:00", &lines), Ok(1));
}

#[test]
fn once_in_a_call_and_its_card_goes_when_it_was_kept() {
    let file = &table()["file"];
    let mut checks = open(file, None);
    let mut say = |at: usize, line: Value| hear(&mut checks, at, &line).expect("a line of a row");
    let first = say(0, json!(["me", "When will you pay for the logo?", "question"]));
    assert_eq!(first[0]["card"]["item"]["vars"]["what"]["en"], "Logo payment");
    let id = first[0]["card"]["item"]["id"].clone();
    // The same again, and a new day: the card was there.
    assert!(say(1, json!(["me", "Please, when will you pay for the logo?"])).is_empty());
    assert!(say(2, json!(["them", "I'll pay for the logo next week."])).iter().all(|out| out.get("card").is_none()));
    // Asked about because of its number.
    assert!(say(3, json!(["them", "I'll pay the 900 riyals for the logo next week.", "promise logo-payment"])).iter().all(|out| out.get("card").is_none()));
    let paid = say(4, json!(["them", "Sorry, I have already paid for the logo."]));
    assert_eq!(paid, [json!({"gone": {"id": id, "reason": "answered"}})]);
    assert!(say(5, json!(["me", "When will you pay for the logo?"])).is_empty(), "it was kept");
    assert_eq!(checks.counts().cards, 1);
}

/// The line that brought the card is heard differently: then nobody has been told, and the next line may tell it.
#[test]
fn a_card_that_went_away_may_come_again() {
    let mut checks = open(&table()["file"], None);
    hear(&mut checks, 0, &json!(["me", "When will you pay for the logo?", "question"])).expect("a line of a row");
    assert_eq!(checks.line_gone("me-1").len(), 1);
    let again = hear(&mut checks, 1, &json!(["me", "When will you pay for the logo?", "question"])).expect("a line of a row");
    assert_eq!(again[0]["card"]["item"]["id"], "card-me-2-1");
}

/// Nothing tells when somebody speaks of it.
#[test]
fn a_promise_without_a_topic_or_a_day_stays_quiet() {
    let file = &table()["file"];
    let heard = all(file, None, &json!([["me", "When will you send me the brand colours?"]])).expect("a row");
    assert!(heard.cards(5).is_empty());
    let mut file = file.clone();
    file["promises"][0].as_object_mut().expect("a promise").remove("due");
    let heard = all(&file, None, &json!([["me", "When will you pay for the logo?"]])).expect("a row");
    assert!(heard.cards(5).is_empty());
}
