//! Runs data/names.json against the names port, exactly as the Python reference test does.

use madad_core::names::{NameIn, NameList};
use serde_json::{Value as J, json};

fn data() -> J {
    serde_json::from_str(include_str!("../data/names.json")).expect("data/names.json is valid JSON")
}

fn s<'a>(case: &'a J, key: &str) -> &'a str {
    case[key].as_str().unwrap_or_else(|| panic!("{key} is a string in {case}"))
}

fn names(d: &J) -> NameList {
    let list: Vec<NameIn> = d["names"]
        .as_array()
        .expect("names")
        .iter()
        .map(|n| NameIn {
            id: s(n, "id").to_string(),
            kind: n.get("kind").and_then(J::as_str).map(str::to_string),
            forms: n["forms"].as_array().expect("forms").iter().map(|f| f.as_str().expect("form").to_string()).collect(),
        })
        .collect();
    NameList::new(&list)
}

/// Runs every case of one section; fails once with all the differences.
fn run(section: &str, got: impl Fn(&NameList, &J) -> J, want: &str) {
    let d = data();
    let list = names(&d);
    let cases = d[section].as_array().expect("section");
    let mut wrong = Vec::new();
    for c in cases {
        let g = got(&list, c);
        if g != c[want] {
            wrong.push(format!("{}: got {g}, want {}", s(c, "id"), c[want]));
        }
    }
    println!("{section}: {} of {} pass", cases.len() - wrong.len(), cases.len());
    assert!(!cases.is_empty(), "no {section} cases");
    assert!(wrong.is_empty(), "{section}: {} of {} fail:\n{}", wrong.len(), cases.len(), wrong.join("\n"));
}

#[test]
fn find() {
    run(
        "find",
        |list, c| {
            J::Array(list.find(s(c, "text"), s(c, "lang")).iter().map(|f| json!([f.text, f.ids[0], f.how])).collect())
        },
        "want",
    );
}

#[test]
fn write() {
    run("write", |list, c| J::String(list.write(s(c, "text"), s(c, "lang"))), "want");
}

#[test]
fn compare() {
    run(
        "compare",
        |list, c| {
            let text = |f: &Option<madad_core::key_facts::Fact>| f.as_ref().map_or(J::Null, |f| J::String(f.text.clone()));
            J::Array(
                list.compare(s(c, "ear1"), s(c, "ear2"), s(c, "lang"))
                    .iter()
                    .map(|d| json!([text(&d.first), text(&d.second)]))
                    .collect(),
            )
        },
        "doubts",
    );
}
