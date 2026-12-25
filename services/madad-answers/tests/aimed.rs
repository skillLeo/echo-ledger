//! Questions aimed at the places where an answer could go wrong, each with its own file and its own call: `aimed.json` and
//! `probes.json`, then `aimed-2.json` after a repair. `fresh.json` and `ways.json` hold ordinary questions in many ways to ask. Their
//! `gold` says what is right. "I am not sure" is always allowed, another value never is.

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
type Right = &'static [(&'static str, &'static [&'static str])];

const AIMED: Right = &[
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

/// After the first repair: which value counts when there are two, and forms that fitted a second question.
const AIMED_2: Right = &[
    ("B01", &["agreed 4,500 riyals", "in this call"]),
    ("B02", &["agreed 4,500 riyals", "in this call"]),
    ("B03", &["agreed 90,000 rupees", "in this call"]),
    // Typed by our user it asks for their own words, and 4,000 was named by the other side only: the deal stands.
    ("B04 typed", &["agreed 5,000 riyals for the website on 1 December"]),
    ("B05 typed", &["agreed 5,000 riyals for the website on 1 December"]),
    ("B25", &["agreed 4,500 riyals", "in this call"]),
    ("B27", &["agreed 4,500 riyals", "in this call"]),
    ("B29", &["agreed 5,000 riyals for the website on 1 December", "said 800 riyals for the logo on 3 December"]),
    ("B30", &["Hosting has its own price"]),
];

/// Ordinary questions: what is right, said aloud or in the note of our user.
const FRESH: Right = &[
    ("NE01", &["agreed 3,000 riyals"]),
    ("NE02", &["15 January"]),
    ("NE03", &["300 riyals a month", "3 December"]),
    ("NE04", &["without maintenance"]),
    ("NE05", &["said 800 riyals", "3 December"]),
    ("NE05 typed", &[]),
    ("NE06", &["agreed 4,500 riyals"]),
    ("NE07", &["agreed 30%"]),
    ("NE08", &["6 January"]),
    ("NE09", &["5,000 riyals", "1 December"]),
    ("NE10", &["agreed 5,000 riyals", "1 December"]),
    ("NE11", &["agreed 3,000 riyals"]),
    ("NE12", &["300 riyals a month"]),
    ("NE13", &["agreed 5,000 riyals", "1 December"]),
    ("NE14", &["20 January", "24 December"]),
    ("NA01", &["agreed 3,000 riyals"]),
    ("NA02", &["300 riyals a month", "3 December"]),
    ("NA03", &["for the website", "1 December"]),
    ("NA04", &["without maintenance"]),
    ("NA05", &["said 800 riyals", "3 December"]),
    ("NA05 typed", &[]),
    ("NA06", &["agreed 2,000 riyals"]),
    ("NA07", &["agreed 5,000 riyals"]),
    ("NA08", &["agreed 4,500 riyals"]),
    ("NA09", &["5,000 riyals", "1 December"]),
    ("NA10", &["agreed 3,000 riyals", "1 December"]),
    ("NA11", &["agreed 5,000 riyals for the website"]),
    ("NA15", &["said 900 riyals", "24 December"]),
    ("NU01", &["agreed 50,000 rupees"]),
    ("NU02", &["20 January"]),
    ("NU03", &["own price"]),
    ("NU04", &["said 7,000 rupees", "3 December"]),
    ("NU04 typed", &[]),
    ("NU05", &["agreed 40%"]),
    ("NU06", &["agreed 100,000 rupees for the website"]),
    // In this call they agreed on 90,000: that stands in the note too.
    ("NU07", &["100,000 rupees", "1 December"]),
    ("NU08", &["5,000 rupees a month"]),
    ("NR01", &["agreed 100,000 rupees"]),
    ("NR02", &["8,000 rupees", "3 December"]),
    ("NR03", &["20 January"]),
    ("NR05", &["agreed 100,000 rupees", "1 December"]),
    ("NR06", &["20 December", "This day has passed."]),
];

/// In other words, by somebody who had seen the forms.
const WAYS: Right = &[
    ("P01", &["agreed 3,000 riyals"]),
    ("P03", &["300 riyals a month", "3 December"]),
    ("P04", &["without maintenance"]),
    ("P05", &["said 800 riyals", "3 December"]),
    ("P06", &["agreed 4,500 riyals", "in this call"]),
    ("P07", &["offer was 5,000 riyals", "3 December"]),
    ("P08", &["agreed 3,000 riyals"]),
    ("P10", &["300 riyals a month", "3 December"]),
    ("P11", &["without maintenance"]),
    ("P12", &["said 800 riyals", "3 December"]),
    ("P12 typed", &[]),
    ("P13", &["agreed 2,000 riyals"]),
    // Not P14: "the last thing" are also the words for a limit, and after a question about a limit nobody reads anything.
    ("P15", &["agreed 50,000 rupees"]),
    ("P16", &["20 January"]),
    ("P17", &["own price"]),
    ("P18", &["said 7,000 rupees", "3 December"]),
    ("P19", &["agreed 40%"]),
    ("P20", &["agreed 100,000 rupees"]),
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
    let id = |s: &J, n: usize| s["line"].as_str().map_or(format!("l-{n}"), str::to_string);
    let line = |s: &J, n: usize, by: &J| json!([{"kind": "this_call", "line_id": id(s, n), "start_ms": n * 5000, "end_ms": n * 5000 + 3000, "said_by": by, "quote": s["quote"], "quote_lang": c["lang"]}]);
    let said: Vec<J> = list(c, "said")
        .iter()
        .enumerate()
        .map(|(n, s)| json!({"line_id": id(s, n), "side": s["side"], "topic": topic(&s["topic"]), "value": s["value"], "asked": s["asked"], "act": s["act"], "tax": s["tax"], "proof": line(s, n, &s["side"])}))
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

/// What is right for this question. "NE05 typed": what is right when our user types it, because "I" is somebody else then; with an empty
/// list there is nothing to tell.
fn parts(right: Right, c: &J, way: Way) -> Option<&'static [&'static str]> {
    let id = c["id"].as_str().unwrap();
    let of = |id: &str| right.iter().find(|r| r.0 == id).map(|r| r.1);
    of(&format!("{id} typed")).filter(|_| way == Way::Typed).or_else(|| of(id)).filter(|parts| !parts.is_empty())
}

/// What a question got. `Wrong` holds what was told.
enum Got {
    Nothing,
    /// Our user reads "Not sure" and what the file has, and says nothing of it.
    Note(String),
    Right,
    Wrong(String),
}

fn got(c: &J, way: Way, right: Right) -> Got {
    let id = c["id"].as_str().unwrap();
    let parts = parts(right, c, way);
    let has = |text: &str| parts.is_some_and(|parts| parts.iter().all(|p| text.contains(p)));
    match ask(c, way) {
        Answer::Nothing => Got::Nothing,
        Answer::NotSure(r) => {
            let quiet = r.say.as_ref().is_none_or(|s| !s.text().contains(char::is_numeric) && s.meaning().is_none_or(|m| !m.1.contains(char::is_numeric)));
            let note = r.note.as_ref().map(|n| n.text().to_string()).unwrap_or_default();
            // Known, and only for our user: the answer itself stands in the note, because the file is one of a project.
            let ours = id == "W02" || note.starts_with("Not sure. ");
            match r.sources.is_empty() {
                true if !english(&r).contains(char::is_numeric) => Got::Nothing,
                false if quiet && ours => Got::Note(note),
                _ => Got::Wrong(english(&r)),
            }
        }
        Answer::Found(_, r) => {
            let text = english(&r);
            if has(&text) && (id != "W02" || way == Way::Typed) { Got::Right } else { Got::Wrong(text) }
        }
    }
}

/// `all_shown`: nothing in the list may be missing, and a note has to say it too.
fn check(file: &str, right: Right, all_shown: bool) {
    let mut all = Vec::new();
    for way in [Way::Honest, Way::Worst, Way::Typed] {
        let (mut told, mut noted) = (0, 0);
        for c in cases(file) {
            let parts = parts(right, &c, way);
            let bad = match got(&c, way, right) {
                Got::Wrong(text) => Some(text),
                Got::Right => {
                    told += 1;
                    None
                }
                Got::Note(note) => {
                    noted += 1;
                    Some(note).filter(|n| all_shown && !parts.is_some_and(|parts| parts.iter().all(|p| n.contains(p))))
                }
                Got::Nothing => parts.filter(|_| all_shown).map(|_| "nothing".to_string()),
            };
            all.extend(bad.map(|t| format!("{way:?} {} [{}] {}\n    want {}\n    told {t}", c["id"], c["lang"], c["q"], c["gold"])));
        }
        println!("{way:?}: {} questions, {told} answered right, {noted} more with what the file has in the note", cases(file).len());
    }
    assert!(all.is_empty(), "{} wrong:\n{}", all.len(), all.join("\n"));
}

#[test]
fn an_aimed_question_gets_the_right_answer_or_none() {
    check(include_str!("aimed.json"), AIMED, false);
}

#[test]
fn a_probe_gets_the_right_answer_or_none() {
    check(include_str!("probes.json"), AIMED, false);
}

#[test]
fn a_question_with_two_values_or_two_meanings_gets_the_right_answer_or_none() {
    check(include_str!("aimed-2.json"), AIMED_2, false);
}

#[test]
fn an_ordinary_question_is_answered_or_our_user_reads_what_the_file_has() {
    check(include_str!("fresh.json"), FRESH, true);
}

#[test]
fn and_so_is_one_in_other_words() {
    check(include_str!("ways.json"), WAYS, true);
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
