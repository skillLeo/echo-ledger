//! The Urdu language line is written in Urdu script, and "Roman Urdu:" in English letters: the pack says so with an
//! example of each, and when a shown answer's "Urdu:" line has no Urdu-script letters the relay counts it in its
//! telemetry (a metric: the session, suggestion and model, never the words).

mod common;

use assist_relay::config::RelayConfig;
use assist_relay::domain::ProviderKind;
use assist_relay::pack::Pack;
use assist_relay::provider::mock::MockBehavior;
use assist_relay::telemetry::SessionEvent;
use common::*;
use serde_json::json;

#[test]
fn the_pack_says_which_letters_each_language_line_is_written_in_with_an_example() {
    let rules = Pack::built_in().system_rules().to_owned();
    for needed in [
        "Write Urdu: lines in Urdu script, Roman Urdu: lines in English letters and Arabic: lines in Arabic script.",
        // Work words stay as people say them at work (the eval accepts "وہ notice period پوچھ رہی ہیں۔").
        "keep work and technical words in English letters as people say them at work, for example notice period, deadline, bugs, API or database",
        "Explain the question; do not translate the answer.",
    ] {
        assert!(rules.contains(needed), "system rules lack {needed:?}");
    }
}

/// One answer with Urdu help on, the model scripted to write `reply`: the language-line events counted.
async fn counted(reply: &str) -> Vec<(String, String, &'static str)> {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims(&format!("s-urdu-line-{}", reply.len())));
    assert_eq!(s.next().await["type"], "ready");
    s.send(json!({"type": "context_update", "settings": {"mode": "fast", "language_help": "urdu"}})).await;
    s.drain(std::time::Duration::from_millis(100)).await;
    h.mock(ProviderKind::Anthropic).push(MockBehavior::Reply(reply.to_owned()));
    s.send(final_turn("o-1", "other", "What is your notice period?")).await;
    s.until("suggestion_end").await;
    h.telemetry
        .events()
        .into_iter()
        .filter_map(|e| match e {
            SessionEvent::LanguageScript { suggestion, model, line, .. } => Some((suggestion, model, line)),
            _ => None,
        })
        .collect()
}

#[tokio::test(start_paused = true)]
async fn an_urdu_line_in_english_letters_is_counted_without_its_words() {
    let events = counted("One month, as I said.\nUrdu: Woh notice period pooch rahi hain.").await;
    assert_eq!(events.len(), 1, "{events:?}");
    assert_eq!((events[0].1.as_str(), events[0].2), ("claude-haiku-5-5", "urdu_not_in_urdu_script"));
    let logged = format!("{events:?}");
    assert!(!logged.contains("Woh") && !logged.contains("notice"), "no words of the answer: {logged}");
}

#[tokio::test(start_paused = true)]
async fn an_urdu_line_in_urdu_script_or_a_roman_urdu_line_is_not_counted() {
    for reply in [
        "One month, as I said.\nUrdu: وہ نوٹس پیریڈ پوچھ رہی ہیں۔",
        "One month, as I said.\nRoman Urdu: Woh notice period pooch rahi hain.",
        "One month, as I said.",
    ] {
        assert!(counted(reply).await.is_empty(), "{reply:?}");
    }
}
