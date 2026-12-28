//! The computer's own words, byte for byte. `streams/*.inputs.jsonl` is what the computer's code
//! (`desktop/src-tauri/src/stt`, as it was when the parts were copied; its repair of the long lines, 7d09a9d6b, tells the
//! same) told the call's record for these calls; the same calls played here must give the same text. Four things are told in
//! another way than then. Every line says whose engine wrote it, in its last field (`ear1`). A translation that comes while the
//! next line speaks waits until it is sure whose it is ("translated late", the same rows in another order). A translation that
//! comes later says which words it was made from. And a line without times keeps the beginning of its first message ("the two
//! other engines"). `*.play.jsonl` is a call step by step, as an app sees it; the phone's library and its Kotlin play the same
//! files.

use madad_core::names::{NameIn, NameList};
use madad_ear::{Channel, Engine, FirstEar};
use madad_record::Now;
use serde_json::{Value, json};

fn name(of: &Value) -> NameIn {
    let text = |value: &Value| value.as_str().unwrap().to_string();
    NameIn { id: text(&of["id"]), kind: of["kind"].as_str().map(str::to_string), forms: of["forms"].as_array().unwrap().iter().map(text).collect() }
}

/// Everything the first ear tells about the call of `steps`, one message in each row.
fn played(steps: impl IntoIterator<Item = Value>) -> String {
    let mut ear = FirstEar::new(false);
    let mut told = Vec::new();
    for step in steps {
        let number = |key: &str| step[key].as_u64().unwrap_or_else(|| panic!("no {key} in {step}"));
        let now = Now { steady_ms: number("at"), rec_ms: number("rec") };
        let channel = if step["side"] == "me" { Channel::Mic } else { Channel::System };
        match step["do"].as_str().unwrap() {
            "names" => {
                let names = step["names"].as_array().unwrap().iter();
                ear.names(NameList::new(&names.map(name).collect::<Vec<_>>()));
            }
            "opened" => {
                let engine = match step["engine"].as_str().unwrap() {
                    "soniox" => Engine::Soniox,
                    "assemblyai" => Engine::AssemblyAi,
                    "elevenlabs" => Engine::ElevenLabs,
                    other => panic!("{other}"),
                };
                ear.opened(channel, number("run"), engine);
            }
            "level" => ear.level(channel, now, step["rms"].as_f64().unwrap() as f32),
            "heard" => told.extend(ear.heard(channel, number("run"), number("base_ms"), now, &step["raw"].to_string())),
            "moved" => told.extend(ear.moved(channel, number("from"), number("to"), now)),
            "ended" => told.extend(ear.ended(channel, number("run"), step["lost"] == true, now)),
            "tick" => told.extend(ear.tick(now)),
            other => panic!("{other}"),
        }
    }
    told.iter().map(|input| serde_json::to_string(input).unwrap() + "\n").collect()
}

fn same(name: &str, ours: &str, computer: &str) {
    // Row by row first: a whole text says nothing when it fails.
    for (n, (ours, theirs)) in ours.lines().zip(computer.lines()).enumerate() {
        assert_eq!(ours, theirs, "{name}, row {}", n + 1);
    }
    assert_eq!(ours.lines().count(), computer.lines().count(), "{name}");
    assert_eq!(ours, computer, "{name}");
}

#[test]
fn the_recorded_streams_give_the_same_as_on_the_computer() {
    let streams = [
        ("translated", include_str!("streams/soniox_translated.jsonl"), include_str!("streams/soniox_translated.inputs.jsonl")),
        ("translated late", include_str!("streams/soniox_translated_late.jsonl"), include_str!("streams/soniox_translated_late.inputs.jsonl")),
        ("words only", include_str!("streams/soniox_words_only.jsonl"), include_str!("streams/soniox_words_only.inputs.jsonl")),
    ];
    for (name, stream, computer) in streams {
        let mut steps = vec![json!({"at": 0, "rec": 60_000, "do": "opened", "side": "them", "run": 0, "engine": "soniox"})];
        for row in stream.lines() {
            let row: Value = serde_json::from_str(row).unwrap();
            let at = row["at_ms"].as_u64().unwrap();
            steps.push(json!({"at": at, "rec": 60_000 + at, "do": "heard", "side": "them", "run": 0, "base_ms": 60_000, "raw": row["reply"]}));
        }
        steps.push(json!({"at": 3_600_000, "rec": 3_660_000, "do": "tick"}));
        same(name, &played(steps), computer);
    }
}

#[test]
fn whole_calls_give_the_same_as_on_the_computer() {
    let calls = [
        ("a hand-over", include_str!("streams/hand_over.play.jsonl"), include_str!("streams/hand_over.inputs.jsonl")),
        ("a loudspeaker", include_str!("streams/loudspeaker.play.jsonl"), include_str!("streams/loudspeaker.inputs.jsonl")),
        ("the two other engines", include_str!("streams/engines.play.jsonl"), include_str!("streams/engines.inputs.jsonl")),
        ("long lines", include_str!("streams/long.play.jsonl"), include_str!("streams/long.inputs.jsonl")),
    ];
    for (name, play, computer) in calls {
        same(name, &played(play.lines().map(|row| serde_json::from_str(row).unwrap())), computer);
    }
}
