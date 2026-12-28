//! Calls after a page that both sides said yes to: the pack as the server makes it, and the right proof on the card. Above all, a page
//! that is not agreed, or that belongs to somebody else, says nothing.

mod cases;
mod talk;

use cases::{play_pack, text};
use madad_checks::Pack;
use serde_json::{Value, json};

fn calls() -> Vec<Value> {
    let table: Value = serde_json::from_str(include_str!("../data/page_calls.json")).expect("data/page_calls.json is valid JSON");
    table["calls"].as_array().expect("calls").clone()
}

#[test]
fn an_old_price_or_day_opens_the_page_that_counts() {
    let calls = calls();
    let mut wrong = Vec::new();
    for call in &calls {
        let (out, proofs) = play_pack(&call["pack"], call["lines"].as_array().expect("lines")).unwrap_or_else(|error| (vec![error], Vec::new()));
        // A page has a name, a call has only what was said.
        let opens: Vec<Value> = proofs.iter().flat_map(|proof| proof.as_array().cloned().unwrap_or_default()).map(|proof| json!([proof["kind"], if proof["kind"] == "document" { &proof["name"] } else { &proof["quote"] }])).collect();
        if json!(out) != call["cards"] || json!(opens) != call["proof"] {
            wrong.push(format!("{}: wanted {} with {}, got {out:?} with {}", text(call, "id"), call["cards"], call["proof"], json!(opens)));
        }
    }
    assert!(calls.len() >= 20, "only {} calls", calls.len());
    assert!(wrong.is_empty(), "{} of {} calls:\n{}", wrong.len(), calls.len(), wrong.join("\n"));
}

/// Nothing in these packs is unknown to the checks, and a deal says where it comes from.
#[test]
fn every_pack_of_the_server_is_read_whole() {
    for call in calls() {
        let pack = Pack::read(&call["pack"].to_string()).expect("a pack");
        assert_eq!(pack.left_out(), 0, "{}", text(&call, "id"));
        assert_eq!(pack.points().any(|(_, deal)| deal.is_some()), call["proof"] != json!([]) || text(&call, "id").starts_with("the agreed"), "{}", text(&call, "id"));
    }
}
