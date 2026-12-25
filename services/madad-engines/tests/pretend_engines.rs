//! Every driver against the pretend engines of `tools/madad-pretend-engines/`: one program that answers like the vendors'
//! own addresses, breaks on command and remembers every request. No request leaves this machine, and the sound is a tone.
//! It needs Node 22 or newer: without it these tests fail where `CI` is set, and say "NOT RUN" anywhere else.
#![allow(clippy::unwrap_used, clippy::expect_used, clippy::panic)]

use std::io::{self, BufRead, BufReader, Write};
use std::path::Path;
use std::process::{Child, Command, Stdio};
use std::time::Duration;

use madad_engines::error::EngineError;
use madad_engines::info::{Kind, Settings};
use madad_engines::judge::{Choice, JudgeAsk};
use madad_engines::registry;
use madad_engines::testing::{KEY, clip, engine_at, judge_at, patient, terms};
use madad_engines::{Ask, Heard};
use serde_json::{Value, json};
use tokio::task::JoinSet;

/// The loudness of the tone that `clip` makes: the row of an answer finds the clip by it.
const TONE: u32 = 400;
const SAID: &str = "we agreed on Sunday";
/// Longer than anything here takes. Without it a program that never answers would hold the whole run.
const PATIENCE: Duration = Duration::from_secs(30);

struct Case {
    /// In the registry, and in the pretend engines.
    engine: &'static str,
    plays: &'static str,
    language: &'static str,
}

const fn case(engine: &'static str, plays: &'static str, language: &'static str) -> Case {
    Case { engine, plays, language }
}

const ENGINES: &[Case] = &[
    case("soniox-async-v6", "soniox-async-v6", "en"),
    case("mai-2.5", "azure-mai", "en"),
    case("assemblyai-sync", "assemblyai-sync", "en"),
    case("scribe-v3", "scribe-v3", "en"),
    case("gpt-transcribe", "gpt-transcribe", "en"),
    case("groq-whisper", "groq-whisper", "en"),
    case("sada", "sada", "en"),
    case("munsit", "munsit", "ar"),
    case("munsit-en-ar", "munsit", "en"),
];
const JUDGES: &[&str] = &["gemini-3.8-flash", "gpt-6.3-astra"];

/// The running program.
struct Pretend {
    program: Child,
    port: u16,
    http: reqwest::Client,
}

impl Pretend {
    /// None where the program cannot run and nobody but the developer is waiting for it.
    async fn start(answers: Value) -> Option<Pretend> {
        // Another test may have done this already.
        let _ = rustls::crypto::ring::default_provider().install_default();
        let cli = Path::new(env!("CARGO_MANIFEST_DIR")).join("../../tools/madad-pretend-engines/cli.mjs");
        let started = Command::new("node").arg(&cli).stdin(Stdio::null()).stdout(Stdio::piped()).spawn();
        let mut program = match started {
            Ok(program) if cli.is_file() => program,
            _ => {
                let missing =
                    "NOT RUN: the drivers against the pretend engines need Node 22 or newer and tools/madad-pretend-engines";
                assert!(std::env::var_os("CI").is_none(), "{missing}");
                // Not `eprintln!`: the test runner would keep it to itself.
                io::stderr().write_all(format!("{missing}\n").as_bytes()).unwrap();
                return None;
            }
        };
        let mut told = BufReader::new(program.stdout.take().unwrap());
        let http = reqwest::Client::builder().no_proxy().timeout(PATIENCE).build().unwrap();
        // From here on the program ends with this value, also when it never says a word.
        let mut pretend = Pretend { program, port: 0, http };
        let first_line = tokio::task::spawn_blocking(move || {
            let mut line = String::new();
            told.read_line(&mut line).map(|_| line)
        });
        let line = tokio::time::timeout(PATIENCE, first_line).await.expect("the pretend engines never said that they are ready");
        let ready: Value =
            serde_json::from_str(&line.unwrap().unwrap()).expect("the pretend engines say when they are ready (Node 22 or newer)");
        pretend.port = u16::try_from(ready["port"].as_u64().unwrap()).unwrap();
        pretend.own("PUT", "answers", &answers).await;
        Some(pretend)
    }

    /// The program's own addresses.
    async fn own(&self, method: &str, path: &str, body: &Value) -> Value {
        let url = format!("http://127.0.0.1:{}/_pretend/{path}", self.port);
        let mut request = self.http.request(method.parse().unwrap(), url);
        if !body.is_null() {
            request = request.body(body.to_string());
        }
        let text = request.send().await.unwrap().text().await.unwrap();
        let answer: Value = serde_json::from_str(&text).unwrap();
        assert!(answer.get("error").is_none(), "{method} {path}: {answer}");
        answer
    }

    /// Breaks an engine in this way only.
    async fn fail(&self, plays: &str, fault: &str, more: Value) {
        self.own("DELETE", "fault", &Value::Null).await;
        let mut wanted = json!({"engine": plays, "fault": fault});
        wanted.as_object_mut().unwrap().extend(more.as_object().unwrap().clone());
        self.own("PUT", "fault", &wanted).await;
    }

    async fn mend(&self) {
        self.own("DELETE", "fault", &Value::Null).await;
    }

    async fn holding(&self, text: &str) -> usize {
        self.own("POST", "holding?sound=no", &json!({"text": text})).await.as_array().unwrap().len()
    }

    /// What a vendor still has of us.
    async fn left_behind(&self) -> Vec<Value> {
        let copies = self.own("GET", "copies", &Value::Null).await;
        copies.as_array().unwrap().iter().filter(|copy| copy["deleted"] == false).cloned().collect()
    }
}

impl Drop for Pretend {
    fn drop(&mut self) {
        let _ = self.program.kill();
        let _ = self.program.wait();
    }
}

fn within(ms: u64) -> Settings {
    Settings { timeout_ms: Some(ms), ..patient() }
}

/// No error says the key or a word of the question or of the answer.
fn is_discreet(error: &EngineError, words: &[&str]) {
    let told = format!("{error} {error:?}");
    for secret in words.iter().chain(&[KEY]) {
        assert!(!told.contains(secret), "{told}");
    }
}

/// Every way in which a company says no.
const FAULTS: [&str; 7] = ["no-key", "no-money", "busy", "down", "broken", "gone", "repeats"];

/// Whether this is the error that belongs to the fault.
fn fits(fault: &str, error: &EngineError) -> bool {
    match fault {
        "no-key" => *error == EngineError::Auth,
        "busy" => matches!(error, EngineError::RateLimited { .. }),
        "broken" => *error == EngineError::BadAnswer,
        "gone" => *error == EngineError::Network,
        "repeats" => matches!(error, EngineError::Refused(_)),
        // A 503 that says when to come back is a "too many", not a plain "down".
        "down" => matches!(error, EngineError::Refused(_) | EngineError::RateLimited { retry_after: Some(_) }),
        // What a vendor sends for an empty account differs: 402, 403, 429 or 400.
        "no-money" => matches!(error, EngineError::Refused(_) | EngineError::Auth | EngineError::RateLimited { .. }),
        _ => false,
    }
}

/// A new engine or judge cannot be forgotten here.
#[test]
fn every_engine_and_judge_of_the_registry_is_tried() {
    let ids = |kind| registry::ALL.iter().filter(move |info| info.kind == kind).map(|info| info.id).collect::<Vec<_>>();
    assert_eq!(ids(Kind::Engine), ENGINES.iter().map(|case| case.engine).collect::<Vec<_>>());
    assert_eq!(ids(Kind::Judge), JUDGES);
}

/// The words come back, no number and no key leaves in a text, and nothing stays with a vendor.
#[tokio::test(flavor = "multi_thread")]
async fn every_engine_hears_a_clip_and_leaves_nothing_behind() {
    for Case { engine: id, plays, language } in ENGINES {
        let Some(pretend) = Pretend::start(json!([{"clip": TONE, "text": SAID}])).await else {
            return;
        };
        let engine = engine_at(pretend.port, id, &patient());
        let names = terms(&["Khalid", "SAR 98,765", "Tower 54321"]);
        let heard: Heard =
            engine.hear(&clip(1_200), &Ask::new(language, &names)).await.unwrap_or_else(|error| panic!("{id}: {error:?}"));
        assert_eq!(heard.text, SAID, "{id}");
        for number in ["98,765", "54321"] {
            assert_eq!(pretend.holding(number).await, 0, "{id}: {number}");
        }
        let takes_names = engine.info().terms.max_terms > 0;
        assert_eq!(pretend.holding("Khalid").await > 0, takes_names, "{id}");
        // No page shows how Munsit deletes a copy, so the pretend one answers 404 and keeps it.
        let deletes = *plays != "munsit";
        assert_eq!(engine.copies_gone(Duration::from_secs(60)).await, deletes, "{id}: what it says of its copies");
        let left = pretend.left_behind().await;
        assert_eq!(left.is_empty(), deletes, "{id}: {left:?}");
    }
}

/// The vendor refuses every delete: the engine must not say that the copies are gone.
#[tokio::test(flavor = "multi_thread")]
async fn a_copy_that_cannot_be_deleted_is_not_called_gone() {
    // All at once: an engine tries for most of a minute before it gives a copy up.
    let mut all = JoinSet::new();
    for Case { engine: id, plays, language } in ENGINES.iter().filter(|case| registry::info(case.engine).unwrap().keeps_copy) {
        all.spawn(async move {
            let Some(pretend) = Pretend::start(json!([{"clip": TONE, "text": SAID}])).await else {
                return;
            };
            // No page shows how Munsit deletes a copy, so its pretend company refuses that address without a fault.
            if *plays != "munsit" {
                pretend.fail(plays, "down", json!({"on": "DELETE"})).await;
            }
            let engine = engine_at(pretend.port, id, &patient());
            assert_eq!(
                engine.hear(&clip(1_200), &Ask::new(language, &[])).await.expect(id).text,
                SAID,
                "{id}: the words do not wait"
            );
            assert!(!engine.copies_gone(Duration::from_secs(150)).await, "{id}");
            assert_ne!(engine.copies_left(), 0, "{id}: it has given up, and says so");
            assert!(!pretend.left_behind().await.is_empty(), "{id}");
        });
    }
    all.join_all().await;
}

/// The first delete arrives and only its answer is lost. The next try finds nothing there: that copy is gone.
#[tokio::test(flavor = "multi_thread")]
async fn a_copy_whose_delete_lost_its_answer_is_gone() {
    // Not Munsit: no page shows how it deletes a copy.
    let keepers = ENGINES.iter().filter(|case| case.plays != "munsit" && registry::info(case.engine).unwrap().keeps_copy);
    for Case { engine: id, plays, language } in keepers {
        let Some(pretend) = Pretend::start(json!([{"clip": TONE, "text": SAID}])).await else {
            return;
        };
        pretend.fail(plays, "gone", json!({"on": "DELETE", "times": 1})).await;
        let engine = engine_at(pretend.port, id, &patient());
        engine.hear(&clip(1_200), &Ask::new(language, &[])).await.expect(id);
        assert!(engine.copies_gone(Duration::from_secs(60)).await, "{id}");
        assert!(pretend.left_behind().await.is_empty(), "{id}");
    }
}

/// Each fault gives its own error, says nothing secret, and the next clip is heard again.
#[tokio::test(flavor = "multi_thread")]
async fn every_engine_survives_every_fault() {
    for Case { engine: id, plays, language } in ENGINES {
        let Some(pretend) = Pretend::start(json!([{"clip": TONE, "text": SAID}])).await else {
            return;
        };
        let names = terms(&["Khalid"]);
        let ask = Ask::new(language, &names);
        let sound = clip(1_200);
        let mut problems = Vec::new();
        for fault in FAULTS {
            pretend.fail(plays, fault, json!({})).await;
            // Each fault meets an engine of its own: one that was told "too many" rests and asks nobody for a while.
            let error = engine_at(pretend.port, id, &patient()).hear(&sound, &ask).await.expect_err(fault);
            is_discreet(&error, &[SAID, "Sunday", "Khalid"]);
            if !fits(fault, &error) {
                problems.push(format!("{fault}: {error:?}"));
            }
        }
        for fault in ["never", "stalls"] {
            pretend.fail(plays, fault, json!({})).await;
            let error = engine_at(pretend.port, id, &within(700)).hear(&sound, &ask).await.expect_err(fault);
            if error != EngineError::Timeout {
                problems.push(format!("{fault}: {error:?}"));
            }
        }
        let usual = engine_at(pretend.port, id, &patient());
        pretend.fail(plays, "empty", json!({})).await;
        let heard = usual.hear(&sound, &ask).await.unwrap_or_else(|error| panic!("{id}, empty: {error:?}"));
        assert_eq!(heard.text, "", "{id}: an empty text is an answer");
        pretend.fail(plays, "nonsense", json!({})).await;
        let heard = usual.hear(&sound, &ask).await.unwrap_or_else(|error| panic!("{id}, nonsense: {error:?}"));
        assert!(heard.text.starts_with("zub 88"), "{id}: it hears, it does not judge: {}", heard.text);
        pretend.mend().await;
        assert_eq!(usual.hear(&sound, &ask).await.unwrap().text, SAID, "{id}: whole again");
        assert!(problems.is_empty(), "{id}: {problems:#?}");
    }
}

/// The caller has gone on long ago, and the copy is deleted all the same.
#[tokio::test(flavor = "multi_thread")]
async fn a_late_answer_leaves_no_copy() {
    for Case { engine: id, plays, language } in ENGINES.iter().filter(|case| case.plays != "munsit") {
        let Some(pretend) = Pretend::start(json!([{"clip": TONE, "text": SAID}])).await else {
            return;
        };
        pretend.fail(plays, "slow", json!({"ms": 1_500, "times": 1})).await;
        let engine = engine_at(pretend.port, id, &within(500));
        assert_eq!(engine.hear(&clip(1_200), &Ask::new(language, &[])).await.expect_err(id), EngineError::Timeout, "{id}");
        assert!(engine.copies_gone(Duration::from_secs(60)).await, "{id}");
        assert!(pretend.left_behind().await.is_empty(), "{id}: {:?}", pretend.left_behind().await);
    }
}

#[tokio::test(flavor = "multi_thread")]
async fn every_judge_decides_by_the_sound_and_leaves_nothing_behind() {
    let ask = JudgeAsk { language: "en", sentence: "the price is ___", a: "seven", b: "nine" };
    for id in JUDGES {
        let Some(pretend) = Pretend::start(json!([{"clip": TONE, "hears": "nine"}])).await else {
            return;
        };
        let judge = judge_at(pretend.port, id, &patient());
        let sound = clip(1_200);
        let choice = async || judge.decide(&sound, &ask).await.map(|verdict| verdict.choice);
        assert_eq!(choice().await, Ok(Choice::B), "{id}");
        assert_eq!(pretend.own("GET", "copies", &Value::Null).await, json!([]), "{id}: nothing is stored");

        for (row, why) in [
            (json!({"writes": r#"{"answer":"A","words":"seven"}"#}), "it always likes the first one"),
            (json!({"writes": "nine, I think"}), "no JSON"),
            (json!({"writes": r#"{"answer":"B","wor"#}), "cut off"),
        ] {
            pretend.own("PUT", "answers", &json!([row])).await;
            assert_eq!(choice().await, Ok(Choice::CannotTell), "{id}: {why}");
        }
        pretend.own("PUT", "answers", &json!([{"hears": "nine"}])).await;
        for fault in ["refuses", "empty", "nonsense"] {
            pretend.fail(id, fault, json!({})).await;
            let choice = choice().await;
            assert!(matches!(choice, Ok(Choice::CannotTell | Choice::Other(_))), "{id}, {fault}: {choice:?}");
        }
        let mut problems = Vec::new();
        for fault in FAULTS {
            pretend.fail(id, fault, json!({})).await;
            // A judge of its own for each, as for the engines.
            let error = judge_at(pretend.port, id, &patient()).decide(&sound, &ask).await.expect_err(fault);
            is_discreet(&error, &[ask.sentence, ask.a, ask.b]);
            if !fits(fault, &error) {
                problems.push(format!("{fault}: {error:?}"));
            }
        }
        for fault in ["never", "stalls"] {
            pretend.fail(id, fault, json!({})).await;
            let error = judge_at(pretend.port, id, &within(700)).decide(&sound, &ask).await.expect_err(fault);
            if error != EngineError::Timeout {
                problems.push(format!("{fault}: {error:?}"));
            }
        }
        assert!(problems.is_empty(), "{id}: {problems:#?}");
    }
}
