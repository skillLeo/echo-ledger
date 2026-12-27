//! Lines of invented calls that translators got wrong, with what the live engine and the model for every line really wrote of them
//! (27 December 2026). What must stand there in the end is written beside each: whose text, and whether it has a mark.
//! `still_wrong` says of a few what our check cannot see yet: whoever makes one of them right changes its row.

mod one_line;

use one_line::{Call, is_marked};
use serde::Deserialize;
use serde_json::json;

#[derive(Deserialize)]
struct Hard {
    no: u32,
    /// Two languages: "en-ur".
    way: String,
    said: String,
    names: Vec<Vec<String>>,
    /// What the live engine wrote, when it was there.
    live: Option<String>,
    model: String,
    /// "model" or "live". What our check does not like of the model stands there with a mark (28 December 2026).
    stands: String,
    #[serde(default)]
    marked: bool,
}

#[test]
fn every_hard_line_ends_as_it_did_when_somebody_looked_at_it() {
    let lines = include_str!("fixtures/hard_lines.jsonl").lines().map(|line| serde_json::from_str(line).expect("a hard line"));
    let mut others = Vec::new();
    for Hard { no, way, said, names, live, model, stands, marked } in lines {
        let (from, to) = way.split_once('-').expect("two languages");
        let names: Vec<Vec<&str>> = names.iter().map(|forms| forms.iter().map(String::as_str).collect()).collect();
        let mut call = Call::new(from, to, &names);
        call.put(0, "translates", json!({"every_line": true}));
        call.live(&said, live.as_deref());
        call.end_with(&said, from, live.as_deref());
        call.put(2_700, "translation", json!({"line_id": "them-1", "made_from": said, "text": model, "again": false, "by": "gpt-6-luna", "every_line": true}));
        call.until(20_000);
        let now = call.now();
        let text = now["translation"]["text"].as_str().unwrap_or_default();
        let whose = if text == model { "model" } else if Some(text) == live.as_deref() { "live" } else { "nobody" };
        if (whose, is_marked(now)) != (stands.as_str(), marked) {
            others.push(json!({"no": no, "way": way, "stands": whose, "marked": is_marked(now), "text": text}).to_string());
        }
    }
    assert!(others.is_empty(), "these end in another way:\n{}", others.join("\n"));
}
