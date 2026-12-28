//! Check 6: our user's own rule. The rows stand in `data/rule_cases.json`.

mod rows;
mod talk;

use madad_checks::{Checks, Pack, Tap, without_the_rule};
use madad_record::record::Card;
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
                // The earlier price is its second line, with a proof of its own: that has its own tests below.
                let is = |card: &Value| {
                    let vars = &card["vars"];
                    let proof: Vec<&Value> = card["proof"].as_array().into_iter().flatten().filter(|proof| proof["kind"] == "rule").collect();
                    json!([card["check"], card["level"], card["title_key"], card["private"], card["topic"], vars["op"], vars["limit"], vars["now"], proof])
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
/// for the website, so the same card also names the agreed price, and it goes with their yes to our offer.
#[test]
fn its_card_goes_when_they_come_back_to_a_good_value() {
    let mut checks = open(&file(&[rule("r_website")]), None);
    let mut say = |at: usize, line: Value| hear(&mut checks, at, &line).expect("a line of a row");
    let gone = |out: &[Value]| out.iter().filter_map(|out| out.get("gone")).cloned().collect::<Vec<_>>();
    let first = say(0, json!(["them", "The website for 4,000 riyals.", "offer website"]));
    let cards: Vec<&Value> = first.iter().filter_map(|out| out.get("card")).map(|card| &card["item"]).collect();
    assert_eq!(cards.iter().map(|card| &card["check"]).collect::<Vec<_>>(), [&json!(6)]);
    let answered: Vec<Value> = cards.iter().map(|card| json!({"id": card["id"], "reason": "answered"})).collect();
    assert!(gone(&say(1, json!(["me", "The website for 4,800 riyals.", "offer website"]))).is_empty());
    assert!(gone(&say(2, json!(["them", "The app for 6,000 riyals.", "offer app"]))).is_empty(), "another topic");
    assert_eq!(gone(&say(3, json!(["them", "Okay, 4,800 riyals for the website.", "accept website"]))), answered);
}

const LOW: [&str; 3] = ["them", "The website for 4,000 riyals.", "offer website"];

/// What came of a line: `[id, check, the value said]` for a card, `[id, reason]` for the end of one.
fn told(out: &[Value]) -> Vec<Value> {
    let of = |out: &Value| match (out.get("card"), out.get("gone")) {
        (Some(card), _) => Some(json!([card["item"]["id"], card["item"]["check"], card["item"]["vars"]["now"]["value"]])),
        (_, Some(gone)) => Some(json!([gone["id"], gone["reason"]])),
        _ => None,
    };
    out.iter().filter_map(of).collect()
}

fn say(checks: &mut Checks, at: usize, line: [&str; 3]) -> Vec<Value> {
    hear(checks, at, &json!(line)).expect("a line of a row")
}

/// One number, one card: the rule comes first, and the price they agreed on is its second line, with its proof.
#[test]
fn a_number_that_is_new_and_breaks_a_rule_has_one_card() {
    let card = |rules: &[Value]| {
        let out = say(&mut open(&file(rules), None), 0, LOW);
        assert_eq!(told(&out).len(), 1, "{out:?}");
        out.iter().find_map(|out| out.get("card")).expect("a card").clone()
    };
    let (with, without) = (card(&[rule("r_website")]), card(&[]));
    let (one, price) = (&with["item"], &without["item"]);
    assert_eq!((&one["check"], &one["title_key"], &one["private"]), (&json!(6), &json!("check.your_rule"), &json!(true)));
    let riyals = |value: u32| json!({"kind": "amount", "value": value, "unit": "SAR"});
    assert_eq!(one["vars"], json!({"op": "at_least", "limit": riyals(4_500), "now": riyals(4_000), "agreed": riyals(5_000), "difference": riyals(1_000)}));
    let proof = |card: &Value| card["proof"].as_array().expect("proof").clone();
    assert_eq!((&proof(one)[0]["kind"], &proof(one)[1..]), (&json!("rule"), &proof(price)[..]));
    assert_eq!(with["made_from"], without["made_from"]);
    // Taken apart again, it is the card that a file without the rule gives, to the last letter.
    let read = |card: &Value| serde_json::from_value::<Card>(card.clone()).expect("a card");
    let mut half = serde_json::to_value(without_the_rule(&read(one)).expect("it names the agreed price")).expect("it can be sent");
    half["id"] = price["id"].clone();
    assert_eq!(&half, price);
    assert!(without_the_rule(&read(price)).is_none(), "there is no rule in it");
    // Two rules about the same number are one card too.
    let mut second = rule("r_website");
    (second["id"], second["text"]) = (json!("r_second"), json!("Never cheap."));
    assert_eq!(card(&[rule("r_website"), second])["item"]["proof"], one["proof"]);
}

/// The app shows one card and lets the next one wait: what matters most comes first, and a word that is only explained comes last.
#[test]
fn a_rule_comes_before_a_word_of_the_same_line() {
    let out = say(&mut open(&file(&[rule("r_discount")]), None), 0, ["them", "The discount is one lakh riyals.", "statement discount"]);
    let checks: Vec<&Value> = out.iter().filter_map(|out| out.get("card")).map(|card| &card["item"]["check"]).collect();
    assert_eq!(checks, [6, 8], "{out:?}");
}

/// The value before: the deal of the file, or what they said a few minutes ago.
#[test]
fn the_value_of_a_few_minutes_ago_is_the_second_line_too() {
    let mut checks = open(&file(&[rule("r_first")]), None);
    assert_eq!(told(&say(&mut checks, 0, ["them", "The first payment is 50%.", "statement first-payment"])), Vec::<Value>::new());
    // Two lines later it is no slip of the tongue any more.
    for (at, text) in [(1, "How are you today?"), (2, "I hope you are well.")] {
        hear(&mut checks, at, &json!(["me", text])).expect("nobody is asked about small talk of our user");
    }
    let out = say(&mut checks, 3, ["them", "The first payment is 30%.", "statement first-payment"]);
    assert_eq!(told(&out).len(), 1, "{out:?}");
    let card = &out.iter().find_map(|out| out.get("card")).expect("a card")["item"];
    assert_eq!((&card["check"], &card["vars"]["before"]["value"], &card["vars"]["now"]["value"]), (&json!(6), &json!(50), &json!(30)));
    let half = without_the_rule(&serde_json::from_value(card.clone()).expect("a card")).expect("it names the value before");
    assert_eq!((half.check, half.title_key.as_str(), half.private), (2, "check.changed_in_call", false));
}

/// Each half has its own answer. Our user sees one card all the time, and it says what is still right.
#[test]
fn the_price_stays_on_the_card_when_only_the_rule_is_kept_again() {
    let mut checks = open(&file(&[rule("r_website")]), None);
    let first = told(&say(&mut checks, 0, ["them", "The website for 4,700 riyals.", "offer website"]));
    let id = first[0][0].clone();
    assert_eq!(first, [json!([id, 1, 4_700])], "less than agreed, and the rule is kept");
    checks.shown(id.as_str().expect("an id"));
    assert_eq!(told(&say(&mut checks, 1, LOW)), [json!([id, 6, 4_000])]);
    checks.shown(id.as_str().expect("an id"));
    assert_eq!(told(&say(&mut checks, 2, ["them", "Okay, the website for 4,600 riyals.", "offer website"])), [json!([id, 1, 4_600])]);
    assert_eq!(told(&say(&mut checks, 3, ["them", "Fine, the website for 5,000 riyals.", "accept website"])), [json!([id, "answered"])]);
}

/// Our user takes the rule out of the file while its card is open. The price is still another one than agreed: the card stays, and says
/// nothing of a rule any more.
#[test]
fn the_price_stays_on_the_card_when_its_rule_leaves_the_file() {
    let mut checks = open(&file(&[rule("r_website")]), None);
    let first = told(&say(&mut checks, 0, LOW));
    let id = first[0][0].clone();
    assert_eq!(first, [json!([id, 6, 4_000])]);
    checks.shown(id.as_str().expect("an id"));
    let mut newer = file(&[]);
    newer["version"] = json!(newer["version"].as_u64().expect("a version") + 1);
    let out = talk::json(talk::give_pack(&mut checks, &newer));
    assert_eq!(told(&out), [json!([id, 1, 4_000])], "{out:?}");
    let card = &out.iter().find_map(|out| out.get("card")).expect("a card")["item"];
    assert_eq!((&card["vars"]["agreed"]["value"], card["vars"].get("limit"), card.get("private")), (&json!(5_000), None, None));
}

/// A newer file brings the agreed price while the card of the rule is open: that card says it too, and no second one comes.
#[test]
fn a_deal_that_comes_later_stands_on_the_open_card() {
    let mut newer = file(&[rule("r_website")]);
    newer["version"] = json!(newer["version"].as_u64().expect("a version") + 1);
    let mut before = file(&[rule("r_website")]);
    before["topics"][0].as_object_mut().expect("a topic").remove("deal").expect("the website has a deal");
    let mut checks = open(&before, None);
    let out = say(&mut checks, 0, LOW);
    let id = told(&out)[0][0].clone();
    assert_eq!(told(&out), [json!([id, 6, 4_000])]);
    checks.shown(id.as_str().expect("an id"));
    let out = talk::json(talk::give_pack(&mut checks, &newer));
    assert_eq!(told(&out), [json!([id, 6, 4_000])]);
    assert_eq!(out.iter().find_map(|out| out.get("card")).expect("a card")["item"]["vars"]["agreed"]["value"], json!(5_000));
}

/// A tap is about the one card that he sees, so nothing of it comes again.
#[test]
fn a_tap_on_it_closes_the_rule_and_the_price() {
    for tap in [Tap::NotImportant, Tap::Wrong, Tap::Close] {
        let mut checks = open(&file(&[rule("r_website")]), None);
        let id = told(&say(&mut checks, 0, LOW))[0][0].clone();
        checks.tap(id.as_str().expect("an id"), tap);
        assert_eq!(told(&say(&mut checks, 1, ["them", "Yes, the website for 4,000 riyals.", "offer website"])), Vec::<Value>::new(), "{tap:?}");
    }
    // Seen is enough: the same price again is no news.
    let mut checks = open(&file(&[rule("r_website")]), None);
    let id = told(&say(&mut checks, 0, LOW))[0][0].clone();
    checks.shown(id.as_str().expect("an id"));
    assert_eq!(told(&say(&mut checks, 1, ["them", "Yes, the website for 4,000 riyals.", "offer website"])), Vec::<Value>::new());
    // Its line goes, and the one card with it. The price still stands in the other line, so that one has its card now, and one only.
    let out = told(&talk::json(checks.line_gone("them-1")));
    let [gone, card] = &out[..] else { panic!("{out:?}") };
    assert_eq!((gone, &card[1], &card[2]), (&json!([id, "line_gone"]), &json!(6), &json!(4_000)));
    assert_ne!(card[0], id);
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
