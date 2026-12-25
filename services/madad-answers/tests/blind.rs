//! Questions by somebody who has not seen the words of this crate, about the file of tests/questions.json. A missed one gets "I am not
//! sure", which is allowed. A wrong one is not: another source, an answer to an offer, or an answer to a question about a limit.

use madad_answers::{Answer, By, Call, From, Known, Look, Pack, Question, answer};
use madad_say::Lang;
use serde_json::Value as J;

#[test]
fn a_question_in_other_words_gets_the_right_source_or_none() {
    ask(include_str!("blind.json"));
}

#[test]
fn the_second_set_too() {
    ask(include_str!("blind2.json"));
}

/// Once as it is today, when nobody says what a line did with its value, and once where every value is known to be an offer.
fn ask(questions: &str) {
    let mut file: J = serde_json::from_str(include_str!("questions.json")).unwrap();
    let today = one_way(questions, &file);
    file["pack"]["topics"].as_array_mut().unwrap().iter_mut().filter(|t| t["last"].is_object()).for_each(|t| t["last"]["status"] = "offered".into());
    file["calls"]["busy"]["said"].as_array_mut().unwrap().iter_mut().for_each(|s| s["act"] = "offer".into());
    let offered = one_way(questions, &file);
    assert!(offered >= today);
    // And where the file says that James is the other side of this call.
    file["pack"]["names"][0]["contact"] = true.into();
    let by_name = one_way(questions, &file);
    println!("{today} right, {offered} with the offers, {by_name} with the name");
    assert!(by_name >= offered);
}

fn one_way(questions: &str, file: &J) -> usize {
    let blind: Vec<J> = serde_json::from_str(questions).unwrap();
    let pack = Pack::read(file["pack"].clone()).unwrap();
    let today = file["today"].as_str().unwrap();
    // The worst case: the first look takes an offer for a question.
    let look: Look = serde_json::from_value(serde_json::json!({"act": "question", "use": "now", "asks_me": true, "answer_from": "file"})).unwrap();
    let (mut right, mut missed, mut wrong) = (0, Vec::new(), Vec::new());
    for q in &blind {
        let (text, want, by) = (q["text"].as_str().unwrap(), q["want"].as_str().unwrap(), if q["by"] == "me" { By::Me } else { By::Them });
        let call: Call = serde_json::from_value(file["calls"][q["call"].as_str().unwrap()].clone()).unwrap();
        let speak = Lang::of(q["lang"].as_str().unwrap()).unwrap();
        let known = Known { pack: Some(&pack), call: &call, today };
        let got = match answer(&Question { by, text, lang: speak.code(), look: Some(&look) }, &known, speak, Lang::En) {
            Answer::Nothing => "nothing".to_string(),
            Answer::NotSure(_) => "none".to_string(),
            Answer::Found(from, r) => format!("{}:{}", if from == From::Call { "call" } else { "file" }, r.keys.join("+")),
        };
        match got.as_str() {
            g if g == want => right += 1,
            "none" | "nothing" => missed.push(format!("{want} -> {got}: {text}")),
            _ => wrong.push(format!("{want} -> {got}: {text}")),
        }
    }
    println!("{} questions: {right} right, {} missed, {} wrong\n-- missed\n{}\n-- wrong\n{}", blind.len(), missed.len(), wrong.len(), missed.join("\n"), wrong.join("\n"));
    assert!(wrong.is_empty());
    right
}
