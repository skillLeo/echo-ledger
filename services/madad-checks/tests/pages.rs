//! Calls after a page that both sides said yes to, with the pack as the server makes it. A page is only quoted: no check knows a price or a
//! day of it, and every card is the one that the calls alone give.

mod cases;
mod talk;

use cases::{play_pack, text};
use madad_checks::Pack;
use serde_json::{Value, json};

fn rows(list: &str) -> Vec<Value> {
    let table: Value = serde_json::from_str(include_str!("../data/page_calls.json")).expect("data/page_calls.json is valid JSON");
    table[list].as_array().expect("a list of calls").clone()
}

/// The cards of a call with this pack, and what each opens: a page has a name, a call has only what was said.
fn play(pack: &Value, call: &Value) -> (Value, Value) {
    let (out, proofs) = play_pack(pack, call["lines"].as_array().expect("lines")).unwrap_or_else(|error| (vec![error], Vec::new()));
    let opens: Vec<Value> = proofs.iter().flat_map(|proof| proof.as_array().cloned().unwrap_or_default()).map(|proof| json!([proof["kind"], if proof["kind"] == "document" { &proof["name"] } else { &proof["quote"] }])).collect();
    (json!(out), json!(opens))
}

#[test]
fn a_call_after_a_page_gets_the_right_card_or_none() {
    let calls = rows("calls");
    let mut wrong = Vec::new();
    for call in &calls {
        let (cards, opens) = play(&call["pack"], call);
        if cards != call["cards"] || opens != call["proof"] {
            wrong.push(format!("{}: wanted {} with {}, got {cards} with {opens}", text(call, "id"), call["cards"], call["proof"]));
        }
    }
    assert!(calls.len() >= 19, "only {} calls", calls.len());
    assert!(wrong.is_empty(), "{} of {} calls:\n{}", wrong.len(), calls.len(), wrong.join("\n"));
}

/// The answers that need a value of a page wait for the time after the launch. Until then such a page changes no card at all.
#[test]
fn a_quoted_page_changes_no_card() {
    let mut quoted = 0;
    for call in rows("calls").iter().chain(&rows("after_launch")) {
        let mut without = call["pack"].clone();
        quoted += usize::from(without.as_object_mut().expect("a pack").remove("page").is_some());
        if let Some(names) = without["names"].as_array_mut() {
            names.retain(|name| !name["id"].as_str().is_some_and(|id| id.starts_with("n-yes") || id.starts_with("n-page")));
        }
        let (cards, opens) = play(&call["pack"], call);
        assert_eq!((&cards, &opens), (&play(&without, call).0, &play(&without, call).1), "{}", text(call, "id"));
        assert!(!opens.to_string().contains("document"), "{} opens a page: {opens}", text(call, "id"));
    }
    assert!(quoted >= 24, "only {quoted} calls with a page");
}

/// Nothing in these packs is a mistake for the checks, and only a call gives a deal.
#[test]
fn every_pack_of_the_server_is_read_whole() {
    for call in rows("calls").iter().chain(&rows("after_launch")) {
        let pack = Pack::read(&call["pack"].to_string()).expect("a pack");
        assert_eq!(pack.left_out(), 0, "{}", text(call, "id"));
        let deals = call["pack"]["topics"].as_array().map_or(0, |topics| topics.iter().filter(|topic| topic.get("deal").is_some()).count());
        assert_eq!(pack.points().filter(|(_, deal)| deal.is_some()).count(), deals, "{}", text(call, "id"));
    }
}
