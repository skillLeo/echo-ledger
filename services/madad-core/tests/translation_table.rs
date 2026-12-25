//! The shared cases for a line and its translation (`data/translation_cases.json`): what the translation must not lose.

use madad_core::compare::compare;
use madad_core::value::Value;
use serde_json::Value as J;

fn value(v: Option<&Value>) -> J {
    match v {
        None => J::Null,
        Some(Value::Num(x)) if x.fract() == 0.0 => J::from(*x as i64),
        Some(Value::Num(x)) => J::from(*x),
        Some(Value::Str(s)) => J::from(s.as_str()),
    }
}

#[test]
fn cases() {
    let d: J = serde_json::from_str(include_str!("../data/translation_cases.json")).unwrap();
    let rows = d["cases"].as_array().unwrap();
    assert!(rows.len() >= 253, "the table lost cases: {}", rows.len());
    let mut bad = Vec::new();
    for r in rows {
        let text = |k: &str| r[k].as_str().unwrap();
        let got = compare(text("source"), text("translation"), r["lang"].as_str(), r["to"].as_str());
        let got: Vec<J> = got.iter().map(|d| J::from(vec![J::from(d.kind.as_str()), value(d.first.as_ref().map(|f| &f.value)), value(d.second.as_ref().map(|f| &f.value))])).collect();
        if J::from(got.clone()) != r["doubts"] {
            bad.push(format!("{} {} | {}\n   got  {}\n   want {}", r["id"], text("source"), text("translation"), J::from(got), r["doubts"]));
        }
    }
    assert!(bad.is_empty(), "{} of {} translations differ:\n{}", bad.len(), rows.len(), bad.join("\n"));
}
