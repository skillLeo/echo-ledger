//! What the admin's speed and cost page reads (V23-31): every usage record names its route, the error code it ended
//! with and a refusal's category, numbers and codes only. Go deeper on a route with the provider's server-side
//! fallback holds the dearest known model's worst case, since the fallback model may cost more than the one asked.

mod common;

use std::time::Duration;

use assist_relay::config::RelayConfig;
use assist_relay::domain::{Mode, Plan, ProviderKind};
use assist_relay::internal::{Report, UsageRecord};
use assist_relay::provider::{MockBehavior, ProviderError};
use common::*;
use serde_json::{Value, json};

const QUESTION: &str = "What is your notice period?";

async fn ready(driver: &mut Driver) -> Value {
    let ready = driver.next().await;
    assert_eq!(ready["type"], "ready", "{ready}");
    ready
}

fn quiet_config() -> RelayConfig {
    let mut config = RelayConfig::built_in();
    config.background.facts_every_finals = u32::MAX;
    config.background.summary_every_secs = u64::MAX / 4;
    config
}

fn records(h: &Harness) -> Vec<UsageRecord> {
    h.reports
        .reports()
        .into_iter()
        .filter_map(|r| match r {
            Report::Usage(u) => Some(u),
            _ => None,
        })
        .collect()
}

/// The messages until the screen answer's end (or an error about it).
async fn screen_answer(s: &mut Driver) -> Vec<Value> {
    let mut seen = Vec::new();
    loop {
        let message = s.next().await;
        let done = message["type"] == "suggestion_end" || message["type"] == "error";
        seen.push(message);
        if done {
            return seen;
        }
    }
}

#[tokio::test(start_paused = true)]
async fn every_usage_record_names_its_route() {
    let mut config = quiet_config();
    config.background.facts_every_finals = 1;
    let h = harness(config);
    let mut s = h.connect(claims("s-routes"));
    ready(&mut s).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    for message in [json!({"type": "shorter"}), json!({"type": "formal"})] {
        tokio::time::sleep(Duration::from_secs(2)).await;
        s.send(message).await;
        s.until("suggestion_end").await;
    }
    tokio::time::sleep(Duration::from_secs(2)).await;
    s.send(json!({"type": "go_deeper"})).await;
    s.until("suggestion_end").await;
    s.send(json!({"type": "screen_help", "question": "What does this controller do?"})).await;
    screen_answer(&mut s).await;
    tokio::time::sleep(Duration::from_secs(3)).await;
    s.send(json!({"type": "screen_help", "question": "And in more depth?", "deeper": true})).await;
    screen_answer(&mut s).await;
    s.send(final_turn("m-1", "me", "I can start in March.")).await;
    s.drain(Duration::from_secs(3)).await;
    let routes: Vec<&str> = records(&h).iter().map(|r| r.route).collect();
    for route in ["answer", "shorter", "rewrite", "go_deeper", "screen", "screen_go_deeper", "facts"] {
        assert!(routes.contains(&route), "{route} missing: {routes:?}");
    }
    let answer = records(&h).into_iter().find(|r| r.route == "answer").unwrap();
    let serialized = serde_json::to_value(&answer).unwrap();
    assert_eq!(serialized["route"], "answer");
    assert!(serialized.get("error").is_none() && serialized.get("refusal").is_none(), "sent only when there is one: {serialized}");
}

#[tokio::test(start_paused = true)]
async fn a_refusal_is_counted_with_its_error_code_and_never_its_words() {
    let mut config = quiet_config();
    config.routes.answer.fallback = None;
    let h = harness(config);
    let mut s = h.connect(claims("s-refusal-count"));
    ready(&mut s).await;
    h.mock(ProviderKind::Anthropic).push(MockBehavior::Fail(ProviderError::Declined));
    s.send(final_turn("o-1", "other", QUESTION)).await;
    assert_eq!(s.until("error").await.pop().unwrap()["code"], "model_declined");
    let record = records(&h).pop().unwrap();
    assert_eq!((record.route, record.outcome, record.error, record.refusal.as_deref()), ("answer", "error", Some("model_declined"), Some("unspecified")));

    // Refused, then answered by the fallback: the answer is done, and the refusal still counted.
    let h = harness(quiet_config());
    let mut s = h.connect(claims("s-refusal-fallback"));
    ready(&mut s).await;
    h.mock(ProviderKind::Anthropic).push(MockBehavior::Fail(ProviderError::Declined));
    s.send(final_turn("o-1", "other", QUESTION)).await;
    assert_eq!(s.until("suggestion_end").await.pop().unwrap()["status"], "done");
    let record = records(&h).pop().unwrap();
    assert_eq!((record.outcome, record.fallback, record.error, record.refusal.as_deref()), ("done", true, None, Some("unspecified")));
}

/// A Pro session (Standard Go deeper on Sonnet) on a config where Opus is priced so high that its worst case is more
/// than the budget: the dearest known model.
async fn deeper_model_with(server_fallback: bool) -> String {
    let mut config = quiet_config();
    config.models.get_mut("claude-opus-5-5").unwrap().price.output = 20_000.0;
    if !server_fallback {
        config.routes.deeper_standard.options.remove("fallbacks");
    }
    let h = harness(config);
    let mut token = claims(if server_fallback { "s-hold-dearest" } else { "s-hold-own" });
    token.plan = Plan::Pro;
    token.modes = vec![Mode::Fast, Mode::Balanced];
    token.budget.cents_left = 2_000;
    let mut s = h.connect(token);
    ready(&mut s).await;
    s.send(json!({"type": "context_update", "settings": {"mode": "balanced"}})).await;
    s.drain(Duration::from_millis(200)).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    tokio::time::sleep(Duration::from_secs(2)).await;
    s.send(json!({"type": "go_deeper"})).await;
    let start = s.until("suggestion_start").await.pop().unwrap();
    s.until("suggestion_end").await;
    start["model"].as_str().unwrap().to_owned()
}

#[tokio::test(start_paused = true)]
async fn go_deeper_with_the_server_side_fallback_holds_the_dearest_known_model_s_worst_case() {
    assert_eq!(deeper_model_with(false).await, "claude-sonnet-5-5", "Sonnet's own worst case fits the budget");
    assert_ne!(deeper_model_with(true).await, "claude-sonnet-5-5", "the fallback may be dearer: the dearest model's worst case doesn't fit");
}

#[tokio::test(start_paused = true)]
async fn a_better_answer_counts_for_its_route_and_a_refusal_the_hedge_answered_is_kept() {
    // A fallback's answer while I speak (better_ready) is counted as the answer it is, not as an upgrade.
    let h = harness(quiet_config());
    let mut s = h.connect(claims("s-better-route"));
    ready(&mut s).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    s.send(json!({"type": "me_speaking", "on": true})).await;
    h.mock(ProviderKind::Anthropic).push(MockBehavior::Break(3));
    s.send(final_turn("o-2", "other", "And your salary expectation?")).await;
    s.until("better_ready").await;
    s.drain(Duration::from_millis(200)).await;
    let better = records(&h).into_iter().filter(|r| r.fallback).last().expect("the better answer's record");
    assert_eq!(better.route, "answer");

    // Haiku refuses while the hedge is racing it; the hedge answers. The refusal still counts.
    let h = harness(quiet_config());
    let mut s = h.connect(claims("s-hedge-refusal"));
    ready(&mut s).await;
    h.mock(ProviderKind::Anthropic).push(MockBehavior::FailAfter(Duration::from_millis(1500), ProviderError::Declined));
    h.mock(ProviderKind::Groq).push(MockBehavior::Late(Duration::from_millis(400)));
    s.send(final_turn("o-1", "other", QUESTION)).await;
    let end = s.until("suggestion_end").await.pop().unwrap();
    assert_eq!(end["model"], "openai/gpt-oss-120b");
    let record = records(&h).pop().unwrap();
    assert_eq!((record.outcome, record.refusal.as_deref()), ("done", Some("unspecified")));
}
