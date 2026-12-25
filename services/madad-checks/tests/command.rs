//! The command `madad-checks`: a pack and the messages of a call in, a line for each thing out.

mod talk;

use std::io::Write;
use std::process::{Command, Output, Stdio};

use serde_json::{Value, json};

fn run(name: &str, messages: &str) -> Output {
    let pack = std::path::Path::new(env!("CARGO_TARGET_TMPDIR")).join(format!("{name}.json"));
    std::fs::write(&pack, talk::pack().to_string()).expect("a file");
    let mut command = Command::new(env!("CARGO_BIN_EXE_madad-checks")).arg(pack).stdin(Stdio::piped()).stdout(Stdio::piped()).stderr(Stdio::piped()).spawn().expect("it starts");
    command.stdin.take().expect("stdin").write_all(messages.as_bytes()).expect("it reads");
    command.wait_with_output().expect("it ends")
}

fn told(output: &Output) -> Vec<Value> {
    String::from_utf8_lossy(&output.stdout).lines().map(|line| serde_json::from_str(line).expect("JSON")).collect()
}

fn call_with(answer: Value) -> String {
    let line = serde_json::to_value(talk::line("them-1", 250_000, "The website is four thousand riyals.")).expect("a line");
    let messages = [
        json!({"type": "call.state", "at_ms": 0, "data": talk::call(Some("p_test"))}),
        json!({"type": "line.settled", "at_ms": 251_500, "data": {"line": line, "changed": []}}),
        json!({"type": "look", "at_ms": 251_700, "data": {"question": 0, "answer": answer}}),
    ];
    messages.map(|message| format!("{message}\n")).concat()
}

#[test]
fn it_asks_and_answers_with_a_card() {
    let output = run("card", &call_with(talk::answer("offer", &[("f1", "t-website")])));
    assert!(output.status.success());
    let told = told(&output);
    assert_eq!(told[0]["question"]["line_id"], "them-1");
    assert_eq!(told[0]["question"]["call"]["line"]["facts"][0]["f"], "f1");
    let card = told.iter().find_map(|told| told.get("card")).expect("a card");
    assert_eq!((&card["item"]["check"], &card["item"]["vars"]["now"]["value"]), (&json!(1), &json!(4000)));
    assert_eq!(told.last().expect("the counts")["counts"]["answers"], 1);
}

/// Without the model the plain words are enough here.
#[test]
fn no_answer_is_an_answer_too() {
    let told = told(&run("late", &call_with(Value::Null)));
    assert!(told.iter().any(|told| told["card"]["item"]["check"] == 1));
}

#[test]
fn an_error_says_where_and_never_what() {
    let output = run("error", "{\"type\": \"line.final\", \"data\": {\"line\": \"a secret price\"}}\n");
    assert_eq!(output.status.code(), Some(1));
    let error = String::from_utf8_lossy(&output.stderr);
    assert!(error.contains("Line 1") && !error.contains("secret"), "{error}");
}
