//! Checks 5 and 6 in ordinary talks and in the three story calls: silence, but for the one line that breaks a rule.

mod rows;
mod talk;

use madad_checks::{Checks, Look, Step};
use madad_record::record::{Line, State};
use rows::{everything, look, open};
use serde_json::{Value, json};
use talk::{give_pack, json as json_of, later, line, state};

/// One line of a talk. A line that is asked about gets this answer, or that it is a statement about nothing.
fn say(checks: &mut Checks, line: &Line, says: &Value) -> Vec<Value> {
    let (step, mut out) = checks.line(line);
    if let Step::Look(id) = step {
        let question: Value = serde_json::from_str(&checks.question(&id).expect("it waits").call()).expect("JSON");
        let says = if says.is_null() { json!("statement") } else { says.clone() };
        out.extend(checks.look(&id, Look::new(look(&question["line"], &says))));
    }
    json_of(out)
}

fn cards(out: &[Value]) -> Vec<(u64, String)> {
    let card = |out: &Value| Some((out["card"]["item"]["check"].as_u64()?, out["card"]["item"]["why"]["line_id"].as_str()?.to_string()));
    out.iter().filter_map(card).filter(|(check, _)| matches!(check, 5 | 6)).collect()
}

fn talks() -> Vec<Value> {
    let table: Value = serde_json::from_str(include_str!("../data/everyday_talks.json")).expect("data/everyday_talks.json is valid JSON");
    table["talks"].as_array().expect("talks").clone()
}

fn lines(talk: &Value) -> impl Iterator<Item = (Line, &Value)> {
    talk["lines"].as_array().expect("lines").iter().enumerate().map(|(at, said)| {
        let id = format!("{}-{}", said[0].as_str().expect("a side"), at + 1);
        (line(&id, 4_000 * at as u64, said[1].as_str().expect("a text")), &said[2])
    })
}

#[test]
fn ordinary_talks_get_no_card() {
    let file = everything(|_| true);
    for talk in talks() {
        let mut checks = open(&file, None);
        for (line, says) in lines(&talk) {
            let out = say(&mut checks, &line, says);
            assert!(cards(&out).is_empty(), "{}: \"{}\" gives {}", talk["id"], line.shown.text, json!(out));
            assert!(!out.iter().any(|out| out.get("no_day").is_some()), "{}: nobody has to name a day after \"{}\"", talk["id"], line.shown.text);
        }
        assert_eq!(checks.counts().lies, 0, "{}: an answer does not fit", talk["id"]);
    }
}

/// A model that is wrong about everything makes no promise late: the words of the line decide.
#[test]
fn no_answer_of_the_model_makes_a_promise_card_in_an_ordinary_talk() {
    let file = everything(|_| false);
    for talk in talks() {
        for act in ["offer", "accept", "refuse", "question", "promise", "condition", "statement"] {
            for topic in ["logo-payment", "photos", "contract", "website"] {
                let mut checks = open(&file, None);
                for (line, _) in lines(&talk) {
                    let out = say(&mut checks, &line, &json!(format!("{act} {topic}")));
                    assert!(cards(&out).is_empty(), "{}, {act} {topic}: \"{}\"", talk["id"], line.shown.text);
                }
            }
        }
    }
}

/// Every line of a story call as it stood at the end, all of it clear.
fn story(text: &str) -> (Value, Vec<Line>) {
    let messages: Vec<Value> = text.lines().filter_map(|line| serde_json::from_str(line).ok()).collect();
    let of = |kind: &'static str| messages.iter().filter(move |message| message["type"] == kind);
    let call = of("call.state").map(|message| message["data"].clone()).find(|call| call["state"] == "live").expect("the call is live");
    let mut lines: Vec<Line> = Vec::new();
    for message in of("line.settled") {
        let line: Line = serde_json::from_value(message["data"]["line"].clone()).expect("a line");
        lines.retain(|known| known.id != line.id);
        lines.push(later(&line, line.rev + 1, State::Clear));
    }
    (call, lines)
}

/// What the first look says in the story: which number is the website's and which one is the first payment's.
fn in_the_story(id: &str) -> Value {
    match id {
        "them-5" => json!({"act": "question", "topic": "website", "covers": ["website", "app"], "includes": ["app"]}),
        "me-4" | "me-9" => json!({"act": "statement", "topic": "website"}),
        "them-6" => json!({"act": "statement", "topics": ["website", "first-payment"]}),
        "me-5" | "me-8" => json!("question first-payment"),
        "them-7" | "them-9" | "them-10" => json!("offer first-payment"),
        _ => json!("statement"),
    }
}

#[test]
fn the_story_calls_get_only_the_card_of_the_rule_they_break() {
    let calls = [
        ("en", include_str!("../../../tools/madad-pretend-call/calls/story-en.jsonl")),
        ("ar", include_str!("../../../tools/madad-pretend-call/calls/story-ar.jsonl")),
        ("ur", include_str!("../../../tools/madad-pretend-call/calls/story-ur.jsonl")),
    ];
    for (name, text) in calls {
        let (mut call, lines) = story(text);
        call["file_id"] = json!("p_test");
        assert!(lines.len() >= 20, "{name}: {} lines", lines.len());
        let hear = |rules: &dyn Fn(&str) -> bool| {
            let mut checks = Checks::new().with_extra_work();
            state(&mut checks, &call, 0);
            give_pack(&mut checks, &everything(rules));
            let out: Vec<Value> = lines.iter().flat_map(|line| say(&mut checks, line, &in_the_story(&line.id))).collect();
            assert_eq!(checks.counts().lies, 0, "{name}: an answer does not fit");
            out
        };
        // "Never the app" and "at least 40 percent first" are broken in the story, so they are not among these.
        let kept = |id: &str| !["r_website", "r_app", "r_first"].contains(&id);
        assert_eq!(cards(&hear(&kept)), [], "{name}");
        // "So it's four thousand for everything": less than the website may cost. Five thousand is good again.
        let out = hear(&|id| id == "r_website");
        assert_eq!(cards(&out), [(6, "them-5".to_string())], "{name}");
        let card = out.iter().find_map(|out| out.get("card")).expect("a card")["item"].clone();
        assert!(out.contains(&json!({"gone": {"id": card["id"], "reason": "answered"}})), "{name}: the card stays");
    }
}
