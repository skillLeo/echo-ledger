//! Runs `data/settle.json`, case for case as the Python reference test does. A case with `facts` says what stands in the
//! line: `[state, kind, ear 1's value, ear 2's value, the words in the shown line]`, null for an ear that did not hear it.

use madad_core::key_facts::Fact;
use madad_core::names::{NameIn, NameList};
use madad_core::settle::{Settled, Stood, settle, wants_ear2};
use madad_core::value::Value;
use serde_json::{Value as J, json};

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

fn value(f: Option<&Fact>) -> J {
    match f.map(|f| &f.value) {
        None => J::Null,
        Some(Value::Num(x)) if x.fract() == 0.0 => J::from(*x as i64),
        Some(Value::Num(x)) => J::from(*x),
        Some(Value::Str(s)) => J::from(s.as_str()),
    }
}

fn stood(s: &Stood, shown: &str) -> J {
    let words: Option<String> = s.in_shown.map(|(start, end)| shown.chars().skip(start).take(end - start).collect());
    let kind = s.ear1.as_ref().or(s.ear2.as_ref()).map(|f| f.kind.as_str());
    let mut row = json!([format!("{:?}", s.state).to_lowercase(), kind, value(s.ear1.as_ref()), value(s.ear2.as_ref()), words]);
    if s.odd {
        row.as_array_mut().unwrap().push(J::from("odd"));
    }
    row
}

/// The line of the screen, put together from the ear's own words and `changes`.
fn rewritten(s: &Settled, own: &str) -> String {
    let [own, shown] = [own, &s.shown].map(|text| text.chars().collect::<Vec<char>>());
    let (mut out, mut at) = (String::new(), 0);
    for c in &s.changes {
        out.extend(own[at..c.from.0].iter().chain(&shown[c.to.0..c.to.1]));
        at = c.from.1;
    }
    out.extend(&own[at..]);
    out
}

/// Every place of an entry holds the words of its reading.
fn places_hold(s: &Stood, ear1: &str, ear2: Option<&str>) -> bool {
    // a "not" that was written into a name stands apart in the reading, not in the ear's own text
    let joined = |text: &str| text.replace('ؤ', "و").replace(' ', "");
    let holds = |text: &str, f: &Option<Fact>, place: Option<(usize, usize)>| {
        f.as_ref().is_none_or(|f| {
            place.is_some_and(|(start, end)| {
                f.text.is_empty() || joined(&text.chars().skip(start).take(end - start).collect::<String>()) == joined(&f.text) || f.start != start as i64
            })
        })
    };
    holds(ear1, &s.ear1, s.in_ear1) && ear2.is_none_or(|e| holds(e, &s.ear2, s.in_ear2))
}

#[test]
fn cases() {
    let d = data();
    let list = names(&d);
    let cases = d["cases"].as_array().unwrap();
    assert!(cases.len() >= 120, "the table lost cases: {}", cases.len());
    let (mut bad, mut changed) = (Vec::new(), 0);
    for c in cases {
        let confidence: Vec<(String, f64)> =
            c["confidence"].as_object().map(|m| m.iter().map(|(w, v)| (w.clone(), v.as_f64().unwrap())).collect()).unwrap_or_default();
        let (ear1, ear2) = (c["ear1"].as_str().unwrap(), c["ear2"].as_str());
        let s = settle(ear1, ear2, c["lang"].as_str().unwrap(), &confidence, c["show_from"].as_str(), Some(&list));
        let counts = (s.came_from, s.doubts.len() as u64, s.quiet.len() as u64, s.clear.len() as u64);
        let want = (c["came_from"].as_str().unwrap(), c["doubts"].as_u64().unwrap(), c["quiet"].as_u64().unwrap(), c["clear"].as_u64().unwrap());
        let word: J = match &s.word {
            Some(w) => json!([w.first.as_ref().unwrap().text, w.second.as_ref().map(|f| &f.text)]),
            None => J::Null,
        };
        if counts != want || s.shown != c["shown"].as_str().unwrap() || word != c["word"] {
            bad.push(format!("{} {}: got {counts:?} {:?} {word}, want {want:?} {} {}", c["id"], c["name"], s.shown, c["shown"], c["word"]));
        }
        let own = if s.came_from == "ear2" { ear2.unwrap() } else { ear1 };
        changed += usize::from(!s.changes.is_empty());
        if rewritten(&s, own) != s.shown {
            bad.push(format!("{} {}: {:?} do not make {:?} of {own:?}", c["id"], c["name"], s.changes, s.shown));
        }
        let facts: Vec<J> = s.facts.iter().map(|f| stood(f, &s.shown)).collect();
        if c["facts"].is_array() && c["facts"] != J::from(facts.clone()) {
            bad.push(format!("{} {}: facts\n   got  {}\n   want {}", c["id"], c["name"], J::from(facts), c["facts"]));
        }
        // nothing that is clear, quiet or in doubt is missing in `facts`, and every place is a place
        let entries = s.doubts.len() + s.quiet.len() + s.clear.len() + usize::from(s.word.is_some());
        let yes_or_no = s.facts.iter().filter(|f| f.ear1.iter().chain(&f.ear2).any(|f| f.kind == "yesno") && format!("{:?}", f.state) != "Checking").count();
        if s.facts.len() - yes_or_no != entries || s.facts.iter().any(|f| f.in_shown.is_none() || !places_hold(f, ear1, ear2)) {
            bad.push(format!("{} {}: {} entries for {entries}: {:?}", c["id"], c["name"], s.facts.len() - yes_or_no, s.facts));
        }
    }
    assert!(bad.is_empty(), "{} of {} settle cases differ:\n{}", bad.len(), cases.len(), bad.join("\n"));
    assert!(changed >= 25, "only {changed} cases write something in another way");
}

#[test]
fn our_own_side_asks_ear_2_only_when_something_can_be_wrong() {
    let list = names(&data());
    let asks = |text: &str, lang: &str| wants_ear2(text, lang, &[], Some(&list));
    let yes = [("I can pay nine thousand", "en"), ("we don't need it", "en"), ("no", "en"), ("okay then", "en"), ("please tell Hamdan", "en"), ("نقدر يوم الأحد", "ar"), ("مو الحين", "ar"), ("دو دے دیں", "ur"), ("ہاں جی", "ur")];
    let no = [("we will look at the plan together", "en"), ("this one looks good to me", "en"), ("نشوف الموضوع مع بعض", "ar"), ("ہم مل کر دیکھتے ہیں", "ur")];
    for (text, lang) in yes {
        assert!(asks(text, lang), "{lang}: {text}");
    }
    for (text, lang) in no {
        assert!(!asks(text, lang), "{lang}: {text}");
    }
    let unsure = |word: &str| wants_ear2("we will look at the plan together", "en", &[(word.to_string(), 0.5)], None);
    assert!(unsure("plan") && !unsure("the"), "a word ear 1 was not sure of counts, a small one does not");
    assert!(asks("हम कल आएंगे", "ur"), "the wrong letters");
}
