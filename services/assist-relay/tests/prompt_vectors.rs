//! The shared prompt vectors (tests/fixtures/prompt_vectors.json): the relay builds each case and gives `expected`,
//! byte for byte; the server's PromptBuilder is held to the same file (web/tests/Unit/AssistPromptVectorsTest.php), so
//! both transports send the same prompt.

use std::path::PathBuf;

use assist_relay::config::{RelayConfig, TranscriptScope};
use assist_relay::context::{CallContext, ContextBuilder, RewriteKind, Task, Transcript, TranscriptTurn};
use assist_relay::domain::{AnswerLanguage, Channel, HintLevel, LanguageHelp};
use assist_relay::pack::Pack;
use assist_relay::protocol::{Brief, Document, Fact};
use serde_json::Value;

fn path() -> PathBuf {
    PathBuf::from(env!("CARGO_MANIFEST_DIR")).join("tests/fixtures/prompt_vectors.json")
}

fn text(case: &Value) -> String {
    let config = RelayConfig::built_in();
    let pack = Pack::built_in();
    let call_json = &case["call"];
    let settings = &call_json["settings"];
    let setting = |name: &str| settings.get(name).cloned().filter(|v| !v.is_null());
    let call = CallContext {
        tag: call_json["tag"].as_str().unwrap_or_default().to_owned(),
        brief: serde_json::from_value::<Brief>(call_json["brief"].clone()).unwrap(),
        hint_level: setting("hint_level").map(|v| serde_json::from_value::<HintLevel>(v).unwrap()),
        language_help: setting("language_help").map_or(LanguageHelp::Off, |v| serde_json::from_value(v).unwrap()),
        answer_language: setting("answer_language").map_or(AnswerLanguage::English, |v| serde_json::from_value(v).unwrap()),
        documents: serde_json::from_value::<Vec<Document>>(call_json["documents"].clone()).unwrap(),
        memory: call_json["memory"].as_str().unwrap_or_default().to_owned(),
        facts: call_json["facts"].as_array().unwrap().iter().map(|f| Fact { id: None, text: f.as_str().unwrap().to_owned() }).collect(),
        summary: call_json["summary"].as_str().unwrap_or_default().to_owned(),
        prep: call_json.get("prep").map(|p| serde_json::from_value(p.clone()).unwrap()).unwrap_or_default(),
    };
    let mut transcript = Transcript::new(&config.context);
    for turn in case["turns"].as_array().unwrap() {
        transcript.push(TranscriptTurn {
            turn_id: turn["id"].as_str().unwrap().to_owned(),
            channel: if turn["channel"] == "me" { Channel::Me } else { Channel::Other },
            text: turn["text"].as_str().unwrap().to_owned(),
            start_ms: turn["start_ms"].as_u64(),
        });
    }
    let origin = &case["origin"];
    let question = origin["question"].as_str().unwrap_or_default();
    let previous = origin["previous"].as_str().unwrap_or_default();
    let rewrite = |kind| Task::Rewrite { kind, question, previous };
    let task = match origin["kind"].as_str().unwrap() {
        "answer" => Task::Answer { turn_id: origin["turn_id"].as_str(), text: question, partial: false },
        "help_now" => Task::HelpNow { latest: Some(question).filter(|q| !q.is_empty()) },
        "regenerate" => rewrite(RewriteKind::Regenerate),
        "shorter" => rewrite(RewriteKind::Shorter),
        "formal" => rewrite(RewriteKind::Formal),
        "detailed" => rewrite(RewriteKind::Detailed),
        "humanize" => rewrite(RewriteKind::Humanize),
        "translate" => rewrite(RewriteKind::Translate(serde_json::from_value(origin["language"].clone()).unwrap())),
        other => panic!("no such origin kind {other}"),
    };
    let scope = if case["scope"] == "recent" { TranscriptScope::Recent } else { TranscriptScope::Full };
    ContextBuilder { pack: &pack, config: &config.context }.build(&call, &transcript, task, scope).text()
}

#[test]
fn the_relay_builds_every_shared_vector_byte_for_byte() {
    let mut file: Value = serde_json::from_str(&std::fs::read_to_string(path()).unwrap()).unwrap();
    let update = std::env::var_os("UPDATE_SNAPSHOTS").is_some();
    for case in file["cases"].as_array_mut().unwrap() {
        let built = text(case);
        assert!(!built.contains("{{"), "{}", case["name"]);
        if update {
            case["expected"] = Value::String(built);
        } else {
            assert_eq!(built, case["expected"].as_str().unwrap(), "{}", case["name"]);
        }
    }
    if update {
        std::fs::write(path(), serde_json::to_string_pretty(&file).unwrap() + "\n").unwrap();
    }
}
