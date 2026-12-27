//! `tests/test_listen_again.py::test_question_closes_by_itself`: an open question closes when the other person says one
//! of the two readings again, or when the user taps one. The same test body runs twice: with the numbers Python's
//! `key_facts.said_numbers` gives for its phrases, written by hand, and with `key_facts::said_numbers` itself.
//! Plus `next_line` with more number sets written by hand.

use std::collections::HashMap;

use madad_core::listen_again::{Action, Answer, Data, Doubt, Options, play};
use madad_core::value::Value;

fn n(v: f64) -> Option<Value> {
    Some(Value::Num(v))
}

fn whats(actions: &[Action]) -> Vec<&'static str> {
    actions.iter().map(Action::what).collect()
}

fn answers(list: &[(&str, &[Answer])]) -> HashMap<String, Vec<Answer>> {
    list.iter().map(|(e, a)| (e.to_string(), a.to_vec())).collect()
}

/// Python's `open_question()`: 15 or 50, sound-alikes, still split after three tries.
fn open_question() -> Doubt {
    let mut d = Doubt::new("line-1", "en", ("soniox", n(15.0)), ("mai", n(50.0)), 0, Options { sounds_alike: true, ..Options::default() });
    let mai: &[Answer] = &[(500, n(50.0), true)];
    let gpt: &[Answer] = &[(600, n(15.0), true)];
    let judge: &[Answer] = &[(900, None, false)];
    play(&mut d, &answers(&[("mai", mai), ("gpt_transcribe", gpt), ("judge", judge)]), 50);
    assert_eq!(d.state, "ask");
    d
}

fn set(mut v: Vec<f64>) -> Vec<f64> {
    v.sort_by(f64::total_cmp);
    v.dedup();
    v
}

/// The body of Python's `test_question_closes_by_itself`, with `said_numbers` given.
fn question_closes_by_itself(said_numbers: impl Fn(&str, Option<&str>) -> Vec<f64>) {
    let mut d = open_question();
    assert_eq!(d.next_line(&said_numbers("sorry, can you repeat?", Some("en")), 9000), []);
    let done = whats(&d.next_line(&said_numbers("Fifty. Five-zero.", Some("en")), 12000));
    assert_eq!((d.state, d.shown.clone(), done), ("clear", n(50.0), vec!["change_word", "clear", "release", "log"]));
    let mut d = open_question();
    d.next_line(&said_numbers("one five", Some("en")), 9000);
    assert_eq!((d.state, d.shown.clone()), ("clear", n(15.0)));
    let mut d = open_question();
    assert_eq!(d.next_line(&said_numbers("not fifteen, fifty", Some("en")), 9000), []); // both numbers in it: do not guess
    d.user_taps(n(50.0), 9500);
    assert_eq!((d.state, d.shown.clone()), ("clear", n(50.0)));
    assert_eq!(set(said_numbers("خمسة صفر", Some("ar"))), [50.0]);
}

/// What the Python reference's `key_facts.said_numbers` gives for the phrases of the test (sets, here sorted).
fn said_numbers_by_hand(text: &str, lang: Option<&str>) -> Vec<f64> {
    match (text, lang) {
        ("sorry, can you repeat?", Some("en")) => vec![],
        ("Fifty. Five-zero.", Some("en")) => vec![50.0],
        ("one five", Some("en")) => vec![15.0],
        ("not fifteen, fifty", Some("en")) => vec![15.0, 50.0],
        ("خمسة صفر", Some("ar")) => vec![50.0],
        _ => panic!("no numbers written by hand for {text:?}"),
    }
}

#[test]
fn test_question_closes_by_itself_numbers_by_hand() {
    question_closes_by_itself(said_numbers_by_hand);
}

#[test]
fn test_question_closes_by_itself() {
    question_closes_by_itself(madad_core::key_facts::said_numbers);
}

#[test]
fn next_line_closes_only_an_open_question() {
    // still checking: a number in the next line does not settle anything
    let mut d = Doubt::new("line-1", "ar", ("soniox", n(7000.0)), ("mai", n(9000.0)), 0, Options::default());
    d.start(0);
    assert_eq!(d.next_line(&[9000.0], 100), []);
    assert_eq!(d.state, "checking");
    // settled by their answer: the log says who settled it, as the last key
    let mut d = open_question();
    let out = d.next_line(&[3.0, 50.0], 9000);
    assert_eq!(whats(&out), ["change_word", "clear", "release", "log"]);
    assert_eq!(out[0].data, Data::ChangeWord { line: "line-1".into(), from: n(15.0), to: n(50.0) });
    let Data::Log { state, settled_by, votes, .. } = &out[3].data else { panic!("no log") };
    assert_eq!((*state, settled_by.as_deref()), ("clear", Some("their answer")));
    let votes: Vec<(&str, Option<bool>)> = votes.iter().map(|(e, v)| (e.as_str(), *v)).collect();
    assert_eq!(votes, [("soniox", Some(false)), ("mai", Some(true)), ("gpt_transcribe", Some(false))]);
    // once clear, nothing moves it again
    assert_eq!(d.next_line(&[15.0], 9500), []);
    assert_eq!(d.user_taps(n(15.0), 9600), []);
    assert_eq!(d.shown, n(50.0));
    // neither reading, or both: no guess
    let mut d = open_question();
    assert_eq!(d.next_line(&[], 9000), []);
    assert_eq!(d.next_line(&[5.0, 0.0, 1.0], 9000), []);
    assert_eq!(d.next_line(&[50.0, 15.0], 9000), []);
    assert_eq!(d.state, "ask");
}

#[test]
fn next_line_never_matches_words_or_not_there() {
    // a lost "not": the readings are None and "not", which no number can be
    let mut d = Doubt::new("line-1", "ar", ("soniox", None), ("mai", Some(Value::Str("not".into()))), 0, Options::default());
    let mai: &[Answer] = &[(600, Some(Value::Str("not".into())), true)];
    let sada: &[Answer] = &[(900, None, false)];
    let judge: &[Answer] = &[(1500, None, false)];
    play(&mut d, &answers(&[("mai", mai), ("sada", sada), ("judge", judge)]), 50);
    assert_eq!(d.state, "ask");
    assert_eq!(d.readings(), [None, Some(Value::Str("not".into()))]);
    assert_eq!(d.next_line(&[0.0, 1.0, 50.0], 9000), []);
    let out = d.user_taps(Some(Value::Str("not".into())), 9500);
    assert_eq!(whats(&out), ["change_word", "clear", "release", "log"]);
    let Data::Log { settled_by, .. } = &out[3].data else { panic!("no log") };
    assert_eq!(settled_by.as_deref(), Some("the user"));
    // an ordinary word that stayed open is "unsure": the user may tap it, the next line does not close it
    let mut d = Doubt::new("line-1", "ur", ("soniox", Some(Value::Str("مال".into()))), ("mai", Some(Value::Str("سال".into()))), 0, Options { ordinary: true, ..Options::default() });
    let mai: &[Answer] = &[(500, Some(Value::Str("سال".into())), true)];
    let gpt: &[Answer] = &[(700, Some(Value::Str("حال".into())), true)];
    play(&mut d, &answers(&[("mai", mai), ("gpt_transcribe", gpt)]), 50);
    assert_eq!(d.state, "unsure");
    assert_eq!(d.next_line(&[50.0], 9000), []);
    assert_eq!(whats(&d.user_taps(Some(Value::Str("مال".into())), 9100)), ["clear", "release", "log"]);
}
