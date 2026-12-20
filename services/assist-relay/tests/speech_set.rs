//! The speech accuracy set (eval/speech-pk, plan V23-32) runs by hand; this only keeps its manifest sound: at least 50
//! clips over the five accents, unique ids, every clip's question read as a question when heard right, and every name
//! it checks among its prep's key terms and in its words. No audio is read and nothing is called.

use std::collections::HashSet;
use std::path::PathBuf;

use assist_relay::text::looks_like_question;
use serde_json::Value;

#[test]
fn the_speech_set_manifest_is_sound() {
    let path = PathBuf::from(env!("CARGO_MANIFEST_DIR")).join("eval/speech-pk/manifest.json");
    let manifest: Value = serde_json::from_str(&std::fs::read_to_string(path).unwrap()).unwrap();
    let clips = manifest["clips"].as_array().unwrap();
    assert!(clips.len() >= 50, "{} clips", clips.len());
    let accents: HashSet<&str> = clips.iter().map(|c| c["accent"].as_str().unwrap()).collect();
    assert_eq!(accents, HashSet::from(["pk", "in", "gulf", "uk", "us"]));
    assert!(clips.iter().filter(|c| c["mix"] != "en").count() >= 10, "Urdu, Hindi or Arabic mixed with English");
    let mut ids = HashSet::new();
    for clip in clips {
        let id = clip["id"].as_str().unwrap();
        assert!(ids.insert(id), "{id} twice");
        let question = clip["question"].as_str().unwrap();
        assert!(looks_like_question(question), "{id}: {question}");
        let terms: Vec<String> = manifest["key_terms"][clip["brief"].as_str().unwrap()]
            .as_array()
            .unwrap_or_else(|| panic!("{id}: no such brief"))
            .iter()
            .map(|t| t.as_str().unwrap().to_lowercase())
            .collect();
        for name in clip["names"].as_array().unwrap() {
            let name = name.as_str().unwrap().to_lowercase();
            assert!(question.to_lowercase().contains(&name), "{id}: {name} is not in its words");
            assert!(terms.iter().any(|t| t.contains(&name)), "{id}: {name} is not among its prep's key terms");
        }
    }
}
