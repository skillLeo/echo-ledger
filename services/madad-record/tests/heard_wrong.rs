//! Lines of invented calls that the live engine heard wrong, with what the second ear and the model for every line really made of them
//! (27 December 2026). The model only translates what the live engine heard, so its good words must not hide what the second ear knows.

mod one_line;

use one_line::{Call, is_marked};
use serde::Deserialize;
use serde_json::{Value, json};

#[derive(Deserialize)]
struct Heard {
    no: u32,
    way: String,
    kind: String,
    said: String,
    ear1: String,
    ear2: String,
    names: Vec<Vec<String>>,
    live: String,
    model: String,
    /// In this stream ear 1 heard the number right.
    #[serde(default)]
    fine: bool,
    /// Two numbers, and nobody can prove that the model has them in the same places: ear 1's right text stays.
    #[serde(default)]
    own_stays: bool,
}

/// Its answer comes 0.6 s after the end of the line, that of the second ear after `ear2_at`.
fn play(row: &Heard, every_line: bool, ear2_at: u64) -> Call {
    play_with(row, Some(&row.live), every_line, ear2_at)
}

/// `live`: ear 1's own translation; `None` when it has none.
fn play_with(row: &Heard, live: Option<&str>, every_line: bool, ear2_at: u64) -> Call {
    let (from, to) = row.way.split_once('-').expect("two languages");
    let names: Vec<Vec<&str>> = row.names.iter().map(|forms| forms.iter().map(String::as_str).collect()).collect();
    let mut call = Call::new(from, to, &names);
    if every_line {
        call.put(0, "translates", json!({"every_line": true}));
    }
    call.live(&row.ear1, live);
    call.end_with(&row.ear1, from, live);
    let answer = json!({"line_id": "them-1", "made_from": row.ear1, "text": row.model, "again": false, "by": "gpt-6-luna", "every_line": true});
    if ear2_at < 2_700 {
        call.heard(ear2_at, &row.ear2);
    }
    if every_line {
        call.put(2_700, "translation", answer);
    }
    if ear2_at >= 2_700 {
        call.heard(ear2_at, &row.ear2);
    }
    call.until(20_000);
    call
}

fn all() -> impl Iterator<Item = Heard> {
    include_str!("fixtures/heard_wrong.jsonl").lines().map(|line| serde_json::from_str(line).expect("a line"))
}

/// The facts that ask, and whether both readings stand in the translation or a mark does.
fn asks(call: &Call) -> (usize, bool) {
    let line = call.now();
    let asks = line["facts"].as_array().into_iter().flatten().filter(|fact| fact["state"] == "ask").count();
    (asks, is_marked(line) || line["translation"]["text"].as_str().is_some_and(|text| text.contains(['?', '؟'])))
}

/// 840,000 for 48,000, 45 for 45,000, 1,200,000 for two million, 17 for 70 percent, and four colours nobody spoke of. With ear 1's own
/// translation beside it, and without: then the model's words stand there in every line.
#[test]
fn a_number_that_two_ears_heard_differently_asks_also_under_the_words_of_the_model() {
    let (mut wrong, mut plays) = (Vec::new(), 0);
    for row in all().filter(|row| row.kind == "number heard wrong" && row.ear1 != row.said && !row.fine) {
        for (ear2_at, live) in [2_450, 3_500].into_iter().flat_map(|at| [(at, Some(row.live.as_str())), (at, None)]) {
            let call = play_with(&row, live, true, ear2_at);
            let (asks, is_seen) = asks(&call);
            let count = call.keeper.counts().every_line;
            let is_models = count.taken + count.marked == 1;
            plays += 1;
            if asks == 0 || !is_seen || is_models == (row.own_stays && live.is_some()) {
                wrong.push(format!("{} at {ear2_at}, own {}: {asks} ask, seen {is_seen}, the model's {is_models}: {}", row.no, live.is_some(), call.now()["translation"]["text"]));
            }
        }
    }
    assert!(wrong.is_empty(), "{}", wrong.join("\n"));
    assert_eq!(plays, 48);
}

/// The model changes nothing about what the ears say of the line itself.
#[test]
fn the_words_of_the_line_and_its_facts_are_the_same_with_and_without_the_model() {
    for row in all() {
        for ear2_at in [2_450, 3_500] {
            let [with, without] = [true, false].map(|every_line| {
                let call = play(&row, every_line, ear2_at);
                let line = call.now();
                let facts: Vec<Value> = line["facts"].as_array().into_iter().flatten().map(|fact| json!([fact["kind"], fact["value"], fact["state"]])).collect();
                json!([line["state"], line["shown"]["text"], facts])
            });
            assert_eq!(with, without, "{} at {ear2_at}", row.no);
        }
    }
}
