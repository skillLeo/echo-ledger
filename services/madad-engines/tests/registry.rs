//! Every registered id answers in one of two ways: its driver runs, or it says that it is not built.
#![allow(clippy::unwrap_used)]

use madad_engines::info::Kind;
use madad_engines::testing::{PretendVendor, clip};
use madad_engines::{Ask, EngineError, JudgeAsk, registry};

#[test]
fn every_id_is_registered() {
    let ids: Vec<&str> = registry::ALL.iter().map(|info| info.id).collect();
    assert_eq!(
        ids,
        [
            "soniox-async-v6", "mai-2.5", "assemblyai-sync", "scribe-v3", "gpt-transcribe", "groq-whisper", "sada", "munsit",
            "munsit-en-ar", "gemini-3.8-flash", "gpt-6.3-astra",
        ]
    );
}

#[tokio::test]
async fn an_engine_without_a_driver_says_so_and_sends_nothing() {
    let vendor = PretendVendor::start().await;
    let ask = JudgeAsk { language: "en", sentence: "at ___", a: "one", b: "two" };
    for info in registry::ALL.iter().filter(|info| !info.is_built()) {
        let error = match info.kind {
            Kind::Engine => vendor.engine(info.id).hear(&clip(500), &Ask::new("ar", &[])).await.err(),
            Kind::Judge => vendor.judge(info.id).decide(&clip(500), &ask).await.err(),
        };
        assert_eq!(error, Some(EngineError::NotBuilt), "{}", info.id);
    }
    assert!(vendor.requests().is_empty());
}
