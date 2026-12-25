//! `tests/test_caption_line.py` over `data/caption_lines.json` and its unit tests, plus the exact ops Python's
//! `CaptionLine.update` gives for each table message.

use madad_core::caption_line::{CaptionLine, Message, Op, whole_words, without_rules};
use serde_json::{Value as J, json};

const TABLE: &str = include_str!("../data/caption_lines.json");

fn cases() -> Vec<J> {
    let table: J = serde_json::from_str(TABLE).expect("data/caption_lines.json is valid JSON");
    table["cases"].as_array().expect("cases").clone()
}

fn words(j: &J) -> Vec<String> {
    j.as_array().expect("a list of words").iter().map(|w| w.as_str().expect("a word").to_string()).collect()
}

/// `[final words, moving words, line finished]`; Python reads the flag as `len(m) > 2 and m[2]`.
fn messages(c: &J) -> Vec<Message> {
    let list = c["messages"].as_array().expect("messages");
    list.iter()
        .map(|m| {
            let m = m.as_array().expect("a message");
            Message { final_words: words(&m[0]), moving: words(&m[1]), done: m.len() > 2 && m[2].as_bool().expect("done") }
        })
        .collect()
}

#[test]
fn test_cases() {
    let cases = cases();
    assert_eq!(cases.len(), 4);
    for c in &cases {
        let id = c["id"].as_str().expect("id");
        let messages = messages(c);
        let (mut line, mut longest) = (CaptionLine::new(), 0);
        for m in &messages {
            line.update(&m.final_words, &m.moving, m.done);
            if !line.closed {
                assert!(line.words.len() >= longest, "{id}: shorter while speaking"); // never shorter while speaking
                longest = line.words.len();
            }
        }
        assert_eq!(line.text(), c["end"].as_str().expect("end"), "{id}: nothing lost at the end");
        assert!(line.changes_behind <= without_rules(&messages), "{id}");
        println!("  {id} words that moved behind the last two: {} without the rules, {} with them", without_rules(&messages), line.changes_behind);
    }
}

#[test]
fn test_final_word_never_changes() {
    let mut line = CaptionLine::new();
    line.update(&["nine", "thousand"], &["riyal"], false);
    line.update(&["seven", "thousand"], &["riyals"], false);
    assert_eq!(line.words[0].text, "nine");
}

#[test]
fn test_one_correction_only() {
    let mut line = CaptionLine::new();
    line.update(&["seven", "thousand"], &[], true);
    assert_eq!(line.correct(0, "nine"), [Op::Correct { i: 0, from: "seven".into(), to: "nine".into() }]);
    assert_eq!(line.correct(0, "seven"), []);
    assert_eq!(line.text(), "nine thousand");
}

#[test]
fn test_settle_once() {
    let split = |s: &str| s.split_whitespace().map(str::to_string).collect::<Vec<_>>();
    let mut line = CaptionLine::new();
    line.update(&split("we can send the design on sunday"), &[], true);
    let ops = line.settle(&split("okay we can send the design on Monday"));
    let pairs: Vec<(Vec<String>, Vec<String>)> = ops
        .iter()
        .map(|o| match o {
            Op::Settle { from, to, .. } => (from.clone(), to.clone()),
            other => panic!("not a settle op: {other:?}"),
        })
        .collect();
    assert_eq!(pairs, [(vec![], split("okay")), (split("sunday"), split("Monday"))]); // the rest does not move
    assert_eq!(line.settle(&split("something else")), []);
    assert_eq!(line.text(), "okay we can send the design on Monday");
}

#[test]
fn test_whole_words() {
    let (final_words, moving) = whole_words(&[("The", true), (" thou", true), ("sand", true), (" ri", true), ("yal", false)]);
    assert_eq!(final_words, ["The", "thousand"]);
    assert_eq!(moving, ["riyal"]);
    let (final_words, moving) = whole_words(&[("خمس", true), ("ة", true), (" آلا", true)]);
    assert_eq!(final_words, ["خمسة"]);
    assert_eq!(moving, ["آلا"]);
}

/// Python's op tuple as `json.dumps(list(op))` writes it.
fn op_json(op: &Op) -> J {
    match op {
        Op::Add { i, text } => json!(["add", i, text]),
        Op::Change { i, from, to } => json!(["change", i, from, to]),
        Op::Remove { i, text } => json!(["remove", i, text]),
        Op::Settle { tag, from, to } => json!(["settle", tag, from, to]),
        Op::Correct { i, from, to } => json!(["correct", i, from, to]),
    }
}

/// What the Python reference's `update` gives for each message of each case, then `[changes_at_end, changes_behind]`.
const PYTHON: &[(&str, &str)] = &[
    ("T01", r#"[["add",0,"طيب"]]
[["add",1,"السعر"]]
[["change",1,"السعر","سعر"],["add",2,"النهائي"]]
[["change",1,"سعر","السعر"],["add",3,"سبعة"]]
[["change",3,"سبعة","تسعة"]]
[["add",4,"آلاف"]]
[["add",5,"ريال"]]
[]
[3,0]"#),
    ("T02", r#"[["add",0,"ہم"]]
[["add",1,"یہ"],["add",2,"کام"]]
[["add",3,"پچیس"],["add",4,"ہزار"]]
[["change",3,"پچیس","پچاس"]]
[["change",3,"پچاس","پچیس"],["add",5,"میں"]]
[["add",6,"کر"]]
[["add",7,"دیں"],["add",8,"گے"]]
[2,0]"#),
    ("T03", r#"[["add",0,"we"],["add",1,"can"]]
[["change",1,"can","can't"],["add",2,"deliver"]]
[["change",1,"can't","can"],["add",3,"the"]]
[["add",4,"fast"],["add",5,"part"]]
[["change",4,"fast","first"],["add",6,"in"]]
[["add",7,"fifty"]]
[["change",7,"fifty","fifteen"],["add",8,"days"]]
[]
[4,0]"#),
    ("T04", r#"[["add",0,"theek"]]
[["add",1,"hai"],["add",2,"call"]]
[["change",2,"call","kal"],["add",3,"baat"]]
[["add",4,"karte"],["add",5,"hain"],["add",6,"phir"]]
[["remove",6,"phir"]]
[1,0]"#),
];

#[test]
fn same_ops_as_python() {
    let cases = cases();
    assert_eq!(PYTHON.len(), cases.len());
    for (c, (id, want)) in cases.iter().zip(PYTHON) {
        assert_eq!(c["id"], *id);
        let mut line = CaptionLine::new();
        let mut got: Vec<String> = messages(c)
            .iter()
            .map(|m| J::Array(line.update(&m.final_words, &m.moving, m.done).iter().map(op_json).collect()).to_string())
            .collect();
        got.push(json!([line.changes_at_end, line.changes_behind]).to_string());
        assert_eq!(got.join("\n"), *want, "{id}");
    }
}
