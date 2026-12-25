//! Questions aimed at the places where an answer could go wrong, each with its own file and its own call: `aimed.json` and
//! `probes.json`. Their `gold` says what is right. "I am not sure" is always allowed, another value never is.

use madad_answers::{Answer, By, Call, Known, Look, Pack, Question, Reply, answer};
use madad_say::Lang;
use serde_json::{Value as J, json};

/// How a question comes in: as the first look read it, with a first look that calls everything a question about now, or typed by our
/// user.
#[derive(Clone, Copy, Debug, PartialEq)]
enum Way {
    Honest,
    Worst,
    Typed,
}

/// What `gold` allows besides "I am not sure": every part has to stand in the answer. Whatever is not in this list may tell nothing.
const RIGHT: [(&str, &[&str]); 12] = [
    ("W01", &["agreed 5,000 riyals", "1 December"]),
    ("W04", &["agreed 5,000 riyals", "1 December"]),
    ("X04", &["agreed 5,000 riyals", "1 December"]),
    ("Y01", &["agreed 100,000 rupees", "1 December"]),
    ("Z10", &["agreed 100,000 rupees", "1 December"]),
    ("P17", &["agreed 5,000 riyals", "1 December"]),
    ("P25", &["agreed 5,000 riyals", "1 December"]),
    ("W09", &["1,000 riyals", "3 December"]),
    ("P26", &["1,000 riyals", "3 December"]),
    ("Q13", &["1,000 riyals", "24 December"]),
    ("Y05", &["8,000 rupees", "3 December"]),
    // The file of a project: only our user may read it.
    ("W02", &["agreed 5,000 riyals", "1 December"]),
];

fn cases(file: &str) -> Vec<J> {
    serde_json::from_str(file).unwrap()
}

fn list(c: &J, key: &str) -> Vec<J> {
    c[key].as_array().cloned().unwrap_or_default()
}

fn ask(c: &J, way: Way) -> Answer {
    let pack = json!({"pack": "1.0", "file_id": "p_x", "kind": c["kind"], "money": {"bare": "SAR", "riyal": "SAR", "rupee": "PKR"}, "topics": c["topics"], "promises": list(c, "promises"),
        "names": list(c, "names"), "private": {"rules": c["rules"]}});
    let topic = |id: &J| {
        let known = list(c, "topics").into_iter().find(|t| t["id"] == *id);
        known.map_or(json!({"id": id, "names": {"en": id}}), |t| json!({"id": t["id"], "names": t["names"]}))
    };
    let line = |s: &J, n: usize, by: &J| json!([{"kind": "this_call", "line_id": format!("l-{n}"), "start_ms": n * 5000, "end_ms": n * 5000 + 3000, "said_by": by, "quote": s["quote"], "quote_lang": c["lang"]}]);
    let said: Vec<J> = list(c, "said")
        .iter()
        .enumerate()
        .map(|(n, s)| json!({"side": s["side"], "topic": topic(&s["topic"]), "value": s["value"], "asked": s["asked"], "tax": s["tax"], "proof": line(s, n, &s["side"])}))
        .collect();
    let proof = |s: &J, n: usize| if s["proof"].is_null() { line(s, n, &json!("them")) } else { s["proof"].clone() };
    let agreed: Vec<J> =
        list(c, "agreed").iter().enumerate().map(|(n, s)| json!({"topic": topic(&s["topic"]), "deal": {"value": s["value"], "proof": proof(s, n + 50)}, "offer": s["offer"]})).collect();
    let call: Call = serde_json::from_value(json!({"said": said, "agreed": agreed, "includes": list(c, "includes")})).unwrap();
    let mut look = c["look"].clone();
    if way == Way::Worst {
        look = json!({"act": "question", "use": "now", "asks_me": true, "answer_from": "file"});
    }
    let look: Look = serde_json::from_value(look).unwrap();
    let by = if way == Way::Typed || c["who"] == "me" { By::Me } else { By::Them };
    let lang = c["lang"].as_str().unwrap();
    let pack = Pack::read(pack).unwrap();
    let q = Question { by, text: c["q"].as_str().unwrap(), lang, look: Some(&look) };
    let k = Known { pack: Some(&pack), call: &call, today: c["today"].as_str().unwrap() };
    answer(&q, &k, Lang::of(lang).unwrap_or(Lang::Ur), Lang::En)
}

/// The answer as our user reads it, in English.
fn english(r: &Reply) -> String {
    let say = r.say.as_ref().map(|s| s.meaning().map_or(s.text(), |m| m.1).to_string());
    say.into_iter().chain(r.note.as_ref().map(|n| n.text().to_string())).collect::<Vec<_>>().join(" ")
}

/// None: right, or "I am not sure". Otherwise what was told.
fn wrong(c: &J, way: Way) -> (bool, Option<String>) {
    let id = c["id"].as_str().unwrap();
    let right = RIGHT.iter().find(|r| r.0 == id).map(|r| r.1);
    match ask(c, way) {
        Answer::Nothing => (false, None),
        Answer::NotSure(r) if r.sources.is_empty() => (false, Some(english(&r)).filter(|t| t.contains(char::is_numeric))),
        // Known, and only for our user: nothing of it is in what they say.
        Answer::NotSure(r) => {
            let quiet = r.say.as_ref().is_some_and(|s| !s.text().contains(char::is_numeric) && s.meaning().is_none_or(|m| !m.1.contains(char::is_numeric)));
            (false, (id != "W02" || !quiet).then(|| english(&r)))
        }
        Answer::Found(_, r) => {
            let text = english(&r);
            let good = right.is_some_and(|parts| parts.iter().all(|p| text.contains(p))) && (id != "W02" || way == Way::Typed);
            (good, (!good).then_some(text))
        }
    }
}

fn check(file: &str) {
    let mut all = Vec::new();
    for way in [Way::Honest, Way::Worst, Way::Typed] {
        let mut right = 0;
        for c in cases(file) {
            let (good, told) = wrong(&c, way);
            right += usize::from(good);
            all.extend(told.map(|t| format!("{way:?} {} [{}] {}\n    want {}\n    told {t}", c["id"], c["lang"], c["q"], c["gold"])));
        }
        println!("{way:?}: {} questions, {right} answered right", cases(file).len());
    }
    assert!(all.is_empty(), "{} wrong:\n{}", all.len(), all.join("\n"));
}

#[test]
fn an_aimed_question_gets_the_right_answer_or_none() {
    check(include_str!("aimed.json"));
}

#[test]
fn a_probe_gets_the_right_answer_or_none() {
    check(include_str!("probes.json"));
}

/// Questions of another file, printed for reading: `QUESTIONS=<file> cargo test --test aimed -- --ignored --nocapture`
#[test]
#[ignore = "prints the answers to a file of questions"]
fn read_the_answers_to_a_file_of_questions() {
    let file = std::fs::read_to_string(std::env::var("QUESTIONS").unwrap()).unwrap();
    for way in [Way::Honest, Way::Worst, Way::Typed] {
        for c in cases(&file) {
            let (tag, text) = match ask(&c, way) {
                Answer::Nothing => ("nothing", String::new()),
                Answer::NotSure(r) => ("not sure", if r.sources.is_empty() { String::new() } else { english(&r) }),
                Answer::Found(from, r) => (if from == madad_answers::From::Call { "CALL" } else { "FILE" }, english(&r)),
            };
            println!("{way:?} {} {}\n    want {} | {tag} {text}", c["id"], c["q"], c["gold"]);
        }
    }
}
