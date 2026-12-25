//! Runs `data/settle.json`, case for case as the Python reference test does.

use madad_core::names::{NameIn, NameList};
use madad_core::settle::settle;
use serde_json::Value as J;

fn data() -> J {
    serde_json::from_str(include_str!("../data/settle.json")).expect("settle.json parses")
}

fn names(d: &J) -> NameList {
    let list: Vec<NameIn> = d["names"]
        .as_array()
        .unwrap()
        .iter()
        .map(|n| NameIn {
            id: n["id"].as_str().unwrap().to_string(),
            kind: n.get("kind").and_then(J::as_str).map(str::to_string),
            forms: n["forms"].as_array().unwrap().iter().map(|f| f.as_str().unwrap().to_string()).collect(),
        })
        .collect();
    NameList::new(&list)
}

#[test]
fn cases() {
    let d = data();
    let list = names(&d);
    let cases = d["cases"].as_array().unwrap();
    assert!(cases.len() >= 50, "the table lost cases: {}", cases.len());
    let mut bad = Vec::new();
    for c in cases {
        let confidence: Vec<(String, f64)> =
            c["confidence"].as_object().map(|m| m.iter().map(|(w, v)| (w.clone(), v.as_f64().unwrap())).collect()).unwrap_or_default();
        let s = settle(c["ear1"].as_str().unwrap(), c["ear2"].as_str(), c["lang"].as_str().unwrap(), &confidence, None, Some(&list));
        let counts = (s.came_from, s.doubts.len() as u64, s.quiet.len() as u64, s.clear.len() as u64);
        let want = (c["came_from"].as_str().unwrap(), c["doubts"].as_u64().unwrap(), c["quiet"].as_u64().unwrap(), c["clear"].as_u64().unwrap());
        let word: J = match &s.word {
            Some(w) => J::from(vec![w.first.as_ref().unwrap().text.clone(), w.second.as_ref().unwrap().text.clone()]),
            None => J::Null,
        };
        if counts != want || s.shown != c["shown"].as_str().unwrap() || word != c["word"] {
            bad.push(format!("{} {}: got {counts:?} {:?} {word}, want {want:?} {} {}", c["id"], c["name"], s.shown, c["shown"], c["word"]));
        }
    }
    assert!(bad.is_empty(), "{} of {} settle cases differ:\n{}", bad.len(), cases.len(), bad.join("\n"));
}
