//! `tests/test_listen_again.py::test_cases` over `data/listen_again.json`, every assertion, plus the exact action list
//! Python's `play` gives for each case (time, action and data, in order).

use std::collections::HashMap;

use madad_core::listen_again::{Action, Answer, Data, Doubt, Options, Step, play};
use madad_core::value::{Value, is_int};
use serde_json::{Value as J, json};

const TABLE: &str = include_str!("../data/listen_again.json");

fn cases() -> Vec<J> {
    let table: J = serde_json::from_str(TABLE).expect("data/listen_again.json is valid JSON");
    table["cases"].as_array().expect("cases").clone()
}

/// A vote from the table: a number, a word or null ("not there").
fn vote(j: &J) -> Option<Value> {
    match j {
        J::Null => None,
        J::Number(n) => Some(Value::Num(n.as_f64().expect("a number"))),
        J::String(s) => Some(Value::Str(s.clone())),
        other => panic!("not a vote: {other}"),
    }
}

/// Python's `Doubt("line-1", c["lang"], ..., now=1000, ...)` and `play(d, answers)` for one case.
fn run(c: &J) -> (Doubt, Vec<(i64, Action)>) {
    let ear = |k: &str| (c[k][0].as_str().expect("engine"), vote(&c[k][1]));
    let flag = |k: &str| c[k].as_bool().expect("flag");
    let options = Options {
        sounds_alike: flag("sounds_alike"),
        not_sure: flag("not_sure"),
        ordinary: flag("ordinary"),
        show_words: flag("show_words"),
        ..Options::default()
    };
    let mut d = Doubt::new("line-1", c["lang"].as_str().expect("lang"), ear("ear1"), ear("ear2"), 1000, options);
    let answers: HashMap<String, Vec<Answer>> = c["answers"]
        .as_object()
        .expect("answers")
        .iter()
        .map(|(e, list)| {
            let list = list.as_array().expect("answers of one engine");
            (e.clone(), list.iter().map(|x| (x[0].as_i64().expect("delay"), vote(&x[1]), x[2].as_bool().expect("worked"))).collect())
        })
        .collect();
    let seen = play(&mut d, &answers, 50);
    (d, seen)
}

/// The assertions of `test_cases` for one case.
fn check(c: &J, d: &Doubt, seen: &[(i64, Action)]) -> Result<(), String> {
    let done: Vec<&str> = seen.iter().map(|(_, a)| a.what()).collect();
    let times = |what: &str| done.iter().filter(|&&w| w == what).count();
    let end = c["end"].as_str().expect("end");
    let want = |ok: bool, what: String| if ok { Ok(()) } else { Err(what) };
    want(d.state == end, format!("state {} != {end}", d.state))?;
    if end == "clear" {
        want(d.shown == vote(&c["shown"]), format!("shown {:?} != {}", d.shown, c["shown"]))?;
        want(times("release") == 1, format!("{} releases", times("release")))?;
    } else if end == "unsure" {
        want(!done.contains(&"ask"), "an ordinary word asked a question".into())?; // never a question
    } else {
        want(!done.contains(&"release"), "a doubtful fact was released".into())?; // never to the voice or to Madad
        let ask = seen.iter().find(|(_, a)| a.what() == "ask").ok_or("no ask")?;
        let Data::Ask { readings, .. } = &ask.1.data else { return Err("ask without readings".into()) };
        want(readings.len() == 2, format!("{} readings", readings.len()))?;
    }
    want(times("change_word") as u64 == c["word_changes"], format!("{} word changes != {}", times("change_word"), c["word_changes"]))?;
    want(u64::from(d.tries) == c["tries"], format!("tries {} != {}", d.tries, c["tries"]))?;
    let first = seen.iter().find(|(_, a)| matches!(a.what(), "clear" | "ask" | "release")).ok_or("no clear, ask or release")?.0;
    want(first <= c["max_ms"].as_i64().expect("max_ms"), format!("first answer at {first} ms > {}", c["max_ms"]))?;
    want(done.contains(&"show_red") == c["red_line"], format!("red line {} != {}", done.contains(&"show_red"), c["red_line"]))?;
    want(d.tries <= 3, format!("{} tries", d.tries))
}

#[test]
fn test_cases() {
    let cases = cases();
    assert_eq!(cases.len(), 20);
    let mut failed = Vec::new();
    for c in &cases {
        let (d, seen) = run(c);
        if let Err(why) = check(c, &d, &seen) {
            failed.push(format!("{} {}: {why}", c["id"], c["name"]));
        }
    }
    assert!(failed.is_empty(), "{}", failed.join("\n"));
}

/// A value as Python's `json.dumps` writes it (the reader's whole numbers are ints).
fn value_json(v: &Option<Value>) -> J {
    match v {
        None => J::Null,
        Some(Value::Num(x)) if is_int(*x) && x.abs() < 9.0e15 => J::from(*x as i64),
        Some(Value::Num(x)) => J::from(*x),
        Some(Value::Str(s)) => J::from(s.as_str()),
    }
}

/// Python's `Action.data` dict. The votes are pairs, because their order counts.
fn data_json(a: &Action) -> J {
    let list = |v: &[Option<Value>]| J::Array(v.iter().map(value_json).collect());
    match &a.data {
        Data::ShowRed { line } | Data::Release { line } => json!({ "line": line }),
        Data::StartTry { line, try_no, engine, clip, choices } => {
            json!({ "line": line, "try": try_no, "engine": engine, "clip": clip, "choices": choices.as_deref().map(list) })
        }
        Data::ChangeWord { line, from, to } => json!({ "line": line, "from": value_json(from), "to": value_json(to) }),
        Data::Clear { line, value } => json!({ "line": line, "value": value_json(value) }),
        Data::Ask { line, readings } => json!({ "line": line, "readings": list(readings) }),
        Data::Log { lang, state, tries, ms, votes, settled_by } => {
            let votes: Vec<J> = votes.iter().map(|(e, v)| json!([e, v])).collect();
            let mut log = json!({ "lang": lang, "state": state, "tries": tries, "ms": ms, "votes": votes });
            if let Some(who) = settled_by {
                log["settled_by"] = json!(who);
            }
            log
        }
    }
}

fn trace(seen: &[(i64, Action)]) -> String {
    seen.iter().map(|(ms, a)| format!("{ms} {} {}", a.what(), data_json(a))).collect::<Vec<_>>().join("\n")
}

/// The lines of a reference: what stands before the JSON, and the JSON. The order of the keys of an object says nothing.
fn lines(text: &str) -> Vec<(&str, J)> {
    let json = |line: &str| line.find(['{', '[']).expect("JSON in every line");
    text.lines().map(|line| (&line[..json(line)], serde_json::from_str(&line[json(line)..]).expect("valid JSON"))).collect()
}

/// What the Python reference's `play` gives for each case: one line per action, "ms do data".
const PYTHON: &[(&str, &str)] = &[
    ("L01", r#"0 clear {"line":"line-1","value":9000}
0 release {"line":"line-1"}
0 log {"lang":"ar","state":"clear","tries":0,"ms":0,"votes":[["soniox",true],["mai",true]]}"#),
    ("L02", r#"0 show_red {"line":"line-1"}
0 start_try {"line":"line-1","try":1,"engine":"mai","clip":"longer","choices":null}
0 start_try {"line":"line-1","try":2,"engine":"sada","clip":"normal","choices":null}
1100 start_try {"line":"line-1","try":3,"engine":"judge","clip":"longer","choices":[9000,7000]}
2600 change_word {"line":"line-1","from":7000,"to":9000}
2600 clear {"line":"line-1","value":9000}
2600 release {"line":"line-1"}
2600 log {"lang":"ar","state":"clear","tries":3,"ms":2600,"votes":[["soniox",false],["mai",true],["sada",true],["judge",true]]}"#),
    ("L03", r#"0 show_red {"line":"line-1"}
0 start_try {"line":"line-1","try":1,"engine":"mai","clip":"longer","choices":null}
0 start_try {"line":"line-1","try":2,"engine":"sada","clip":"normal","choices":null}
1100 change_word {"line":"line-1","from":7000,"to":12000}
1100 clear {"line":"line-1","value":12000}
1100 release {"line":"line-1"}
1100 log {"lang":"ar","state":"clear","tries":2,"ms":1100,"votes":[["soniox",false],["mai",true],["sada",true]]}"#),
    ("L04", r#"0 show_red {"line":"line-1"}
0 start_try {"line":"line-1","try":1,"engine":"mai","clip":"longer","choices":null}
0 start_try {"line":"line-1","try":2,"engine":"gpt_transcribe","clip":"normal","choices":null}
500 clear {"line":"line-1","value":60000}
500 release {"line":"line-1"}
500 log {"lang":"ur","state":"clear","tries":2,"ms":500,"votes":[["soniox",true],["mai",true]]}"#),
    ("L05", r#"0 show_red {"line":"line-1"}
0 start_try {"line":"line-1","try":1,"engine":"mai","clip":"longer","choices":null}
0 start_try {"line":"line-1","try":2,"engine":"sada","clip":"normal","choices":null}
900 start_try {"line":"line-1","try":3,"engine":"judge","clip":"longer","choices":[15,50]}
2400 ask {"line":"line-1","readings":[15,50]}
2400 log {"lang":"ar","state":"ask","tries":3,"ms":2400,"votes":[["soniox",null],["mai",null],["sada",null],["judge",null]]}"#),
    ("L06", r#"0 show_red {"line":"line-1"}
0 start_try {"line":"line-1","try":1,"engine":"mai","clip":"longer","choices":null}
0 start_try {"line":"line-1","try":2,"engine":"sada","clip":"normal","choices":null}
600 start_try {"line":"line-1","try":3,"engine":"judge","clip":"longer","choices":[7000,9000]}
2100 ask {"line":"line-1","readings":[9000,7000]}
2100 log {"lang":"ar","state":"ask","tries":3,"ms":2100,"votes":[["soniox",null],["mai",null],["judge",null]]}"#),
    ("L07", r#"0 show_red {"line":"line-1"}
0 start_try {"line":"line-1","try":1,"engine":"mai","clip":"longer","choices":null}
0 start_try {"line":"line-1","try":2,"engine":"gpt_transcribe","clip":"normal","choices":null}
6000 ask {"line":"line-1","readings":[13,30]}
6000 log {"lang":"en","state":"ask","tries":2,"ms":6000,"votes":[["soniox",null],["mai",null]]}"#),
    ("L08", r#"0 show_red {"line":"line-1"}
0 start_try {"line":"line-1","try":1,"engine":"mai","clip":"longer","choices":null}
0 start_try {"line":"line-1","try":2,"engine":"sada","clip":"normal","choices":null}
900 change_word {"line":"line-1","from":null,"to":"not"}
900 clear {"line":"line-1","value":"not"}
900 release {"line":"line-1"}
900 log {"lang":"ar","state":"clear","tries":2,"ms":900,"votes":[["soniox",false],["mai",true],["sada",true]]}"#),
    ("L09", r#"0 show_red {"line":"line-1"}
0 start_try {"line":"line-1","try":1,"engine":"mai","clip":"longer","choices":null}
0 start_try {"line":"line-1","try":2,"engine":"gpt_transcribe","clip":"normal","choices":null}
800 change_word {"line":"line-1","from":"not","to":null}
800 clear {"line":"line-1","value":null}
800 release {"line":"line-1"}
800 log {"lang":"en","state":"clear","tries":2,"ms":800,"votes":[["soniox",false],["mai",true],["gpt_transcribe",true]]}"#),
    ("L10", r#"0 show_red {"line":"line-1"}
0 start_try {"line":"line-1","try":1,"engine":"mai","clip":"longer","choices":null}
0 start_try {"line":"line-1","try":2,"engine":"gpt_transcribe","clip":"normal","choices":null}
900 start_try {"line":"line-1","try":3,"engine":"judge","clip":"longer","choices":[25000,50000]}
2300 ask {"line":"line-1","readings":[25000,50000]}
2300 log {"lang":"ur","state":"ask","tries":3,"ms":2300,"votes":[["soniox",null],["mai",null],["gpt_transcribe",null]]}"#),
    ("L11", r#"0 show_red {"line":"line-1"}
0 start_try {"line":"line-1","try":1,"engine":"mai","clip":"longer","choices":null}
0 start_try {"line":"line-1","try":2,"engine":"sada","clip":"normal","choices":null}
300 clear {"line":"line-1","value":3000}
300 release {"line":"line-1"}
300 log {"lang":"ar","state":"clear","tries":2,"ms":300,"votes":[["soniox",true],["mai",true]]}"#),
    ("L12", r#"0 start_try {"line":"line-1","try":1,"engine":"sada","clip":"normal","choices":null}
900 clear {"line":"line-1","value":9000}
900 release {"line":"line-1"}
900 log {"lang":"ar","state":"clear","tries":1,"ms":900,"votes":[["soniox",true],["mai",true],["sada",true]]}"#),
    ("L13", r#"0 start_try {"line":"line-1","try":1,"engine":"sada","clip":"normal","choices":null}
900 show_red {"line":"line-1"}
900 start_try {"line":"line-1","try":2,"engine":"judge","clip":"longer","choices":[7000,9000]}
2400 ask {"line":"line-1","readings":[7000,9000]}
2400 log {"lang":"ar","state":"ask","tries":2,"ms":2400,"votes":[["soniox",null],["mai",null],["sada",null],["judge",null]]}"#),
    ("L14", r#"0 start_try {"line":"line-1","try":1,"engine":"gpt_transcribe","clip":"normal","choices":null}
300 start_try {"line":"line-1","try":2,"engine":"judge","clip":"longer","choices":[25000]}
1800 clear {"line":"line-1","value":25000}
1800 release {"line":"line-1"}
1800 log {"lang":"ur","state":"clear","tries":2,"ms":1800,"votes":[["soniox",true],["mai",true],["judge",true]]}"#),
    ("L15", r#"0 start_try {"line":"line-1","try":1,"engine":"gpt_transcribe","clip":"normal","choices":null}
300 start_try {"line":"line-1","try":2,"engine":"judge","clip":"longer","choices":[25000]}
600 clear {"line":"line-1","value":25000}
600 release {"line":"line-1"}
600 log {"lang":"ur","state":"clear","tries":2,"ms":600,"votes":[["soniox",true],["mai",true]]}"#),
    ("L16", r#"0 start_try {"line":"line-1","try":1,"engine":"mai","clip":"longer","choices":null}
0 start_try {"line":"line-1","try":2,"engine":"gpt_transcribe","clip":"normal","choices":null}
700 change_word {"line":"line-1","from":"desire","to":"design"}
700 clear {"line":"line-1","value":"design"}
700 release {"line":"line-1"}
700 log {"lang":"en","state":"clear","tries":2,"ms":700,"votes":[["soniox",false],["mai",true],["gpt_transcribe",true]]}"#),
    ("L17", r#"0 start_try {"line":"line-1","try":1,"engine":"mai","clip":"longer","choices":null}
0 start_try {"line":"line-1","try":2,"engine":"sada","clip":"normal","choices":null}
500 clear {"line":"line-1","value":"تصميم"}
500 release {"line":"line-1"}
500 log {"lang":"ar","state":"clear","tries":2,"ms":500,"votes":[["soniox",true],["mai",true]]}"#),
    ("L18", r#"0 start_try {"line":"line-1","try":1,"engine":"mai","clip":"longer","choices":null}
0 start_try {"line":"line-1","try":2,"engine":"gpt_transcribe","clip":"normal","choices":null}
700 start_try {"line":"line-1","try":3,"engine":"judge","clip":"longer","choices":["مال","سال"]}
2200 show_red {"line":"line-1"}
2200 release {"line":"line-1"}
2200 log {"lang":"ur","state":"unsure","tries":3,"ms":2200,"votes":[["soniox",null],["mai",null],["gpt_transcribe",null]]}"#),
    ("L19", r#"0 show_red {"line":"line-1"}
0 start_try {"line":"line-1","try":1,"engine":"mai","clip":"longer","choices":null}
0 start_try {"line":"line-1","try":2,"engine":"gpt_transcribe","clip":"normal","choices":null}
700 change_word {"line":"line-1","from":"desire","to":"design"}
700 clear {"line":"line-1","value":"design"}
700 release {"line":"line-1"}
700 log {"lang":"en","state":"clear","tries":2,"ms":700,"votes":[["soniox",false],["mai",true],["gpt_transcribe",true]]}"#),
    ("L20", r#"0 show_red {"line":"line-1"}
0 start_try {"line":"line-1","try":1,"engine":"mai","clip":"longer","choices":null}
0 start_try {"line":"line-1","try":2,"engine":"gpt_transcribe","clip":"normal","choices":null}
700 start_try {"line":"line-1","try":3,"engine":"judge","clip":"longer","choices":["مال","سال"]}
2200 release {"line":"line-1"}
2200 log {"lang":"ur","state":"unsure","tries":3,"ms":2200,"votes":[["soniox",null],["mai",null],["gpt_transcribe",null]]}"#),
];

#[test]
fn same_actions_as_python() {
    let cases = cases();
    assert_eq!(PYTHON.len(), cases.len());
    for (c, (id, want)) in cases.iter().zip(PYTHON) {
        assert_eq!(c["id"], *id);
        let (_, seen) = run(c);
        assert_eq!(lines(&trace(&seen)), lines(want), "{id}");
    }
}

fn num(v: f64) -> Option<Value> {
    Some(Value::Num(v))
}

fn word(w: &str) -> Option<Value> {
    Some(Value::Str(w.to_string()))
}

/// Event orders `play` never makes, one list of actions per event.
fn script(name: &str) -> Vec<Vec<Action>> {
    let alike = || Options { sounds_alike: true, ..Options::default() };
    match name {
        "taps while checking" => {
            let mut d = Doubt::new("line-1", "ar", ("soniox", num(7000.0)), ("mai", num(9000.0)), 1000, alike());
            vec![d.start(1000), d.user_taps(num(9000.0), 1200), d.heard("mai", num(7000.0), 1600, true), d.heard("sada", num(7000.0), 2100, true), d.tick(8000)]
        }
        "a new vote keeps its place" => {
            let mut d = Doubt::new("line-1", "en", ("soniox", num(9000.0)), ("mai", num(7000.0)), 0, alike());
            vec![d.start(0), d.heard("gpt_transcribe", num(7000.0), 200, true), d.heard("mai", num(9000.0), 400, true), d.heard("judge", num(9000.0), 900, true)]
        }
        "both ears are one engine" => {
            let mut d = Doubt::new("line-1", "ar", ("mai", num(7000.0)), ("mai", num(9000.0)), 0, Options::default());
            vec![d.start(0), d.heard("sada", num(9000.0), 500, true)]
        }
        "the clock asks" => {
            let mut d = Doubt::new("line-1", "en", ("soniox", num(13.0)), ("mai", num(30.0)), 0, alike());
            vec![d.start(0), d.tick(5999), d.tick(6000), d.heard("mai", num(30.0), 6100, true), d.next_line(&[13.0], 6500)]
        }
        "an engine that is off" => {
            let off = Options { off: vec!["scribe_v3".into()], ..Options::default() };
            let mut d = Doubt::new("line-1", "ar-mixed", ("soniox", num(5.0)), ("munsit", num(6.0)), 0, off);
            vec![d.start(0), d.heard("munsit", None, 100, false), d.heard("sada", num(6.0), 200, true)]
        }
        "quiet check started twice" => {
            let quiet = Options { not_sure: true, ..Options::default() };
            let mut d = Doubt::new("line-1", "ur", ("soniox", num(25000.0)), ("mai", num(25000.0)), 0, quiet);
            vec![d.start(0), d.start(10), d.heard("judge", num(25000.0), 300, true)]
        }
        other => panic!("no script {other}"),
    }
}

/// What the Python reference answers to each event of the scripts above.
const PYTHON_SCRIPTS: &[(&str, &str)] = &[
    ("taps while checking", r#"[["show_red",{"line":"line-1"}],["start_try",{"line":"line-1","try":1,"engine":"mai","clip":"longer","choices":null}],["start_try",{"line":"line-1","try":2,"engine":"sada","clip":"normal","choices":null}]]
[["change_word",{"line":"line-1","from":7000,"to":9000}],["clear",{"line":"line-1","value":9000}],["release",{"line":"line-1"}],["log",{"lang":"ar","state":"clear","tries":2,"ms":200,"votes":[["soniox",false],["mai",true]],"settled_by":"the user"}]]
[]
[]
[]"#),
    ("a new vote keeps its place", r#"[["show_red",{"line":"line-1"}],["start_try",{"line":"line-1","try":1,"engine":"mai","clip":"longer","choices":null}],["start_try",{"line":"line-1","try":2,"engine":"gpt_transcribe","clip":"normal","choices":null}]]
[]
[["start_try",{"line":"line-1","try":3,"engine":"judge","clip":"longer","choices":[9000,7000]}]]
[["clear",{"line":"line-1","value":9000}],["release",{"line":"line-1"}],["log",{"lang":"en","state":"clear","tries":3,"ms":900,"votes":[["soniox",true],["mai",true],["gpt_transcribe",false],["judge",true]]}]]"#),
    ("both ears are one engine", r#"[["show_red",{"line":"line-1"}],["start_try",{"line":"line-1","try":1,"engine":"mai","clip":"longer","choices":null}],["start_try",{"line":"line-1","try":2,"engine":"sada","clip":"normal","choices":null}]]
[["change_word",{"line":"line-1","from":7000,"to":9000}],["clear",{"line":"line-1","value":9000}],["release",{"line":"line-1"}],["log",{"lang":"ar","state":"clear","tries":2,"ms":500,"votes":[["mai",true],["sada",true]]}]]"#),
    ("the clock asks", r#"[["show_red",{"line":"line-1"}],["start_try",{"line":"line-1","try":1,"engine":"mai","clip":"longer","choices":null}],["start_try",{"line":"line-1","try":2,"engine":"gpt_transcribe","clip":"normal","choices":null}]]
[]
[["ask",{"line":"line-1","readings":[13,30]}],["log",{"lang":"en","state":"ask","tries":2,"ms":6000,"votes":[["soniox",null],["mai",null]]}]]
[]
[["clear",{"line":"line-1","value":13}],["release",{"line":"line-1"}],["log",{"lang":"en","state":"clear","tries":2,"ms":6500,"votes":[["soniox",true],["mai",false]],"settled_by":"their answer"}]]"#),
    ("an engine that is off", r#"[["show_red",{"line":"line-1"}],["start_try",{"line":"line-1","try":1,"engine":"munsit","clip":"longer","choices":null}],["start_try",{"line":"line-1","try":2,"engine":"sada","clip":"normal","choices":null}]]
[]
[["change_word",{"line":"line-1","from":5,"to":6}],["clear",{"line":"line-1","value":6}],["release",{"line":"line-1"}],["log",{"lang":"ar-mixed","state":"clear","tries":2,"ms":200,"votes":[["soniox",false],["munsit",true],["sada",true]]}]]"#),
    ("quiet check started twice", r#"[["start_try",{"line":"line-1","try":1,"engine":"gpt_transcribe","clip":"normal","choices":null}]]
[["start_try",{"line":"line-1","try":2,"engine":"judge","clip":"longer","choices":[25000]}]]
[["clear",{"line":"line-1","value":25000}],["release",{"line":"line-1"}],["log",{"lang":"ur","state":"clear","tries":2,"ms":300,"votes":[["soniox",true],["mai",true],["judge",true]]}]]"#),
];

#[test]
fn same_actions_as_python_for_other_event_orders() {
    for (name, want) in PYTHON_SCRIPTS {
        let got: Vec<String> =
            script(name).iter().map(|acts| J::Array(acts.iter().map(|a| json!([a.what(), data_json(a)])).collect()).to_string()).collect();
        assert_eq!(lines(&got.join("\n")), lines(want), "{name}");
    }
}

/// A doubt whose plan asks engine "x" twice at once, so both answers arrive at the same step.
fn asked_twice(first: Option<Value>, second: Option<Value>) -> (Doubt, Vec<(i64, Action)>) {
    let mut d = Doubt::new("line-1", "ar", ("soniox", num(7000.0)), ("mai", num(9000.0)), 0, Options::default());
    let x = || Step { engine: "x".into(), clip: "normal" };
    d.plan = vec![x(), x(), Step { engine: "judge".into(), clip: "longer" }];
    let answers = HashMap::from([("x".to_string(), vec![(600, first, true), (600, second, true)])]);
    let seen = play(&mut d, &answers, 50);
    (d, seen)
}

#[test]
fn answers_at_the_same_step_are_heard_in_python_order() {
    // Python sorts (time, engine, value, worked): the smaller value first, whatever came first
    for (a, b, state, shown, at) in [
        (num(9000.0), num(7000.0), "clear", num(7000.0), [(0, "show_red"), (0, "start_try"), (0, "start_try"), (600, "clear"), (600, "release")]),
        (num(7000.0), num(9000.0), "clear", num(7000.0), [(0, "show_red"), (0, "start_try"), (0, "start_try"), (600, "clear"), (600, "release")]),
        (word("b"), word("a"), "ask", num(7000.0), [(0, "show_red"), (0, "start_try"), (0, "start_try"), (600, "start_try"), (6000, "ask")]),
    ] {
        let (d, seen) = asked_twice(a, b);
        let got: Vec<(i64, &str)> = seen.iter().filter(|(_, x)| x.what() != "log").map(|(ms, x)| (*ms, x.what())).collect();
        assert_eq!((d.state, &d.shown, got.as_slice()), (state, &shown, at.as_slice()));
    }
    // None against a number: Python cannot sort them (TypeError); here None comes first, then numbers, then words
    let (d, _) = asked_twice(num(9000.0), None);
    assert_eq!((d.state, d.shown), ("clear", num(9000.0)));
}

#[test]
fn where_python_crashes_the_port_does_the_safe_thing() {
    // a language with no second family (Python: KeyError): ear 2 again, then the judge
    let d = Doubt::new("line-1", "fr", ("soniox", num(1.0)), ("mai", num(2.0)), 0, Options::default());
    assert_eq!(d.plan, [Step { engine: "mai".into(), clip: "longer" }, Step { engine: "judge".into(), clip: "longer" }]);
    // start again when the plan is used up (Python: IndexError): nothing more starts
    let quiet = Options { not_sure: true, ..Options::default() };
    let mut d = Doubt::new("line-1", "ur", ("soniox", num(25000.0)), ("mai", num(25000.0)), 0, quiet);
    d.start(0);
    d.start(10);
    assert_eq!(d.start(20), []);
    assert_eq!(d.next_try(30), []);
    assert_eq!((d.tries, d.state), (2, "checking"));
    // no votes at all (Python: IndexError): no winner
    d.votes.clear();
    assert_eq!((d.winner(), d.readings()), (None, vec![]));
    // a clock that does not move forward (Python loops for ever once nothing is left to hear): play returns
    for step in [0, -50] {
        // sada hears a third price, so the judge is asked, and it never answers
        let mut d = Doubt::new("line-1", "ar", ("soniox", num(7000.0)), ("mai", num(9000.0)), 0, Options::default());
        let answers = HashMap::from([("mai".to_string(), vec![(-100, num(9000.0), true)]), ("sada".to_string(), vec![(-100, num(5000.0), true)])]);
        let seen = play(&mut d, &answers, step);
        assert_eq!(d.state, "checking");
        assert_eq!(seen.iter().map(|(_, a)| a.what()).collect::<Vec<_>>(), ["show_red", "start_try", "start_try", "start_try"]);
    }
    // the end of the i64 clock: no overflow, play returns (at the last tick the silent engines count as failed, so the
    // judge starts too)
    let mut d = Doubt::new("line-1", "ar", ("soniox", num(7000.0)), ("mai", num(9000.0)), i64::MAX - 100, Options::default());
    let seen = play(&mut d, &HashMap::new(), 50);
    assert_eq!(seen.len(), 4);
    let Data::Log { ms, .. } = d.log(i64::MIN).data else { panic!("no log") };
    assert_eq!(ms, i64::MIN);
}
