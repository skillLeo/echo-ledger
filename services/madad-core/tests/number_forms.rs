//! Every way to say a number (`data/number_forms.json`), with perfect ears: both wrote exactly what was said. No form may show a wrong
//! number without a mark, and none may lose a number without one. The table is made by `tools/madad-bench/number_forms.py`, which says
//! what each answer means.

use std::collections::BTreeMap;

use madad_core::key_facts::Fact;
use madad_core::settle::{State, settle};
use madad_core::value::Value;
use serde_json::Value as J;

const ANSWERS: [&str; 5] = ["right", "asks", "nothing", "lost", "wrong"];

fn table() -> J {
    serde_json::from_str(include_str!("../data/number_forms.json")).expect("number_forms.json parses")
}

fn close(a: f64, b: f64) -> bool {
    (a - b).abs() < 0.006
}

fn same(got: &Fact, want: &J) -> bool {
    let value = match (&got.value, &want[1]) {
        (Value::Num(a), J::Number(b)) => b.as_f64().is_some_and(|b| close(*a, b)),
        (Value::Str(a), J::String(b)) => a == b,
        _ => false,
    };
    want[0] == got.kind.as_str() && value && want[2].as_str() == got.unit.as_deref()
}

/// 11 for eleven o'clock, 500 for 500 dollars, 21 for the twenty first: the right number, and nobody says what it is.
fn without_its_kind(got: &Fact, want: &J) -> bool {
    if want[0] == got.kind.as_str() {
        return got.unit.is_none() && same(got, &serde_json::json!([want[0], want[1], null]));
    }
    let Some(value) = got.value.num().filter(|_| got.kind == "number") else { return false };
    match &want[1] {
        J::String(day) => want[0] == "date" && day.split('-').next().and_then(|d| d.parse().ok()) == Some(value) || want[0] == "code" && day.parse() == Ok(value),
        said => said.as_f64().is_some_and(|said| close(said, if want[0] == "time" { value * 60.0 } else { value })),
    }
}

/// `said`: what the form says. `beside`: what its frame says as well, a weekday.
fn judge(facts: &[(bool, Fact)], said: &[J], beside: &[J]) -> usize {
    let mut left: Vec<(bool, &J)> = said.iter().map(|w| (true, w)).chain(beside.iter().map(|w| (false, w))).collect();
    let mut plain = false;
    let mut clear: Vec<&Fact> = facts.iter().filter(|(clear, _)| *clear).map(|(_, f)| f).collect();
    for fits in [same, without_its_kind] {
        clear.retain(|got| match left.iter().position(|(_, w)| fits(got, w)) {
            Some(at) => {
                plain |= !same(got, left[at].1);
                left.remove(at);
                false
            }
            None => true,
        });
    }
    let answer = if !clear.is_empty() {
        "wrong"
    } else if facts.iter().any(|(clear, _)| !clear) {
        "asks"
    } else if !left.is_empty() && left.iter().filter(|(said, _)| *said).count() < said.len() {
        "lost"
    } else if plain || !left.is_empty() {
        "nothing"
    } else {
        "right"
    };
    ANSWERS.iter().position(|a| *a == answer).unwrap_or(4)
}

fn shown(facts: &[(bool, Fact)]) -> String {
    facts.iter().map(|(clear, f)| format!("{} {} {}{}", f.kind, f.value, f.unit.as_deref().unwrap_or(""), if *clear { "" } else { " (asks)" })).collect::<Vec<_>>().join(", ")
}

#[test]
fn no_form_is_wrong_and_sure() {
    let t = table();
    let known = t["known"].as_object().expect("the known mistakes");
    let (mut lines, mut bad, mut other) = (0, Vec::new(), Vec::new());
    let mut talks: BTreeMap<&str, usize> = BTreeMap::new();
    for form in t["forms"].as_array().expect("the forms") {
        let (id, lang) = (form["id"].as_str().unwrap(), form["lang"].as_str().unwrap());
        let mut count = [0u64; 5];
        let mut first = String::new();
        for said in form["said"].as_array().unwrap() {
            let words = said[0].as_str().unwrap();
            let facts = if form["fact"].is_array() { vec![serde_json::json!([form["fact"][0], said[1], form["fact"][1]])] } else { said[1].as_array().unwrap().clone() };
            for frame in t["frames"][lang][form["frame"].as_str().unwrap()].as_array().unwrap() {
                let text = frame[0].as_str().unwrap().replace("{}", words);
                let own = |n: usize| frame[n].as_array().cloned().unwrap_or_default();
                let beside: Vec<J> = own(1).into_iter().chain(own(2)).collect();
                let settled = settle(&text, Some(&text), lang, &[], None, None);
                let got: Vec<(bool, Fact)> = settled.facts.into_iter().filter_map(|s| Some((s.state == State::Clear, s.ear1.or(s.ear2)?))).filter(|(_, f)| f.kind != "yesno").collect();
                let answer = judge(&got, &facts, &beside);
                count[answer] += 1;
                lines += 1;
                if answer > 2 && first.is_empty() {
                    first = format!("{text}  =>  {}", shown(&got));
                }
            }
        }
        *talks.entry(form["talk"].as_str().unwrap()).or_default() += 1;
        // a known mistake says why it stays, and leaves the list when it is gone
        if (count[3] + count[4] > 0) != known.contains_key(id) {
            bad.push(format!("{id}: {} lost, {} wrong and sure. {first}", count[3], count[4]));
        }
        if form["answers"].as_array().unwrap().iter().map(|n| n.as_u64().unwrap()).ne(count) {
            other.push(format!("{id}: {ANSWERS:?} are {count:?}, the table says {}", form["answers"]));
        }
    }
    assert!(lines > 100_000 && talks.len() == 6 && talks.values().all(|n| *n > 50), "the table lost forms: {lines} lines, {talks:?}");
    assert!(known.values().all(|why| why.as_str().is_some_and(|w| w.len() > 20)), "a known mistake says why it stays");
    assert!(bad.is_empty(), "{} forms show or lose a number without a mark:\n{}", bad.len(), bad.join("\n"));
    assert!(other.is_empty(), "{} forms answer in another way (number_forms.py write):\n{}", other.len(), other.join("\n"));
}
