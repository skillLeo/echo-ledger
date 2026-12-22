//! The fast lane and Go deeper (plan V23-06): routes instead of modes, Go deeper streamed on the plan's heavier model,
//! the me-speaking signal, the hedge for a slow first word, instant tech-check replies, cancelled answers charged with
//! their cache numbers, and the cache kept warm while the session is quiet.

mod common;

use std::time::Duration;

use assist_relay::config::{RelayConfig, RoutesConfig};
use assist_relay::domain::{Mode, Plan, ProviderKind};
use assist_relay::internal::Report;
use assist_relay::provider::{MockBehavior, MockStats, Purpose};
use common::*;
use serde_json::{Value, json};

const QUESTION: &str = "What is your notice period?";

async fn ready(driver: &mut Driver) -> Value {
    let ready = driver.next().await;
    assert_eq!(ready["type"], "ready", "{ready}");
    ready
}

/// The models asked for answers and Go deeper, in order (no warm-ups or background calls).
fn asked(h: &Harness) -> Vec<String> {
    h.mock(ProviderKind::Anthropic)
        .requests()
        .into_iter()
        .filter(|(_, p)| matches!(p, Purpose::Answer | Purpose::Deeper | Purpose::Detailed))
        .map(|(m, _)| m)
        .collect()
}

#[tokio::test(start_paused = true)]
async fn ready_lists_the_new_features_and_the_built_in_routes_apply_without_a_catalog() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-features"));
    let ready = ready(&mut s).await;
    assert_eq!(ready["features"], json!(["go_deeper", "me_speaking", "task_lines_v2", "plan_limits", "prep", "prepared", "opening", "practice_feedback", "companion"]));
    let config = RelayConfig::built_in();
    assert_eq!(config.routes, RoutesConfig::default(), "relay.toml says what the defaults say");
    assert_eq!((config.routes.answer.model.as_str(), config.routes.deeper_standard.model.as_str(), config.routes.deeper_best.model.as_str()),
        ("claude-haiku-5-5", "claude-sonnet-5-5", "claude-opus-5-5"));
    let without = config.with_catalog(serde_json::from_value(json!({"usage_kinds": ["answer"]})).unwrap()).unwrap();
    assert_eq!(without.routes, RoutesConfig::default(), "a catalog without routes keeps the defaults");
    let mut routes = serde_json::to_value(json!({
        "answer": {"model": "openai/gpt-oss-120b", "max_output_tokens": 200},
        "deeper_standard": {"model": "claude-sonnet-5-5", "max_output_tokens": 900},
        "deeper_best": {"model": "claude-opus-5-5", "max_output_tokens": 900},
        "hedge_after_ms": 0, "deeper_gap_ms": 5000, "idle_refresh_secs": 270, "deeper_refresh_secs": 3000
    })).unwrap();
    routes["answer"]["fallback"] = json!(null);
    let with = config.with_catalog(serde_json::from_value(json!({"routes": routes})).unwrap()).unwrap();
    assert_eq!(with.routes.answer.model, "openai/gpt-oss-120b", "the server's routes replace them (the kill switch)");
}

#[tokio::test(start_paused = true)]
async fn go_deeper_streams_on_the_plan_s_heavier_model_and_best_uses_opus() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-deeper"));
    ready(&mut s).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    let fast = s.until("suggestion_end").await;
    let fast_id = fast[0]["suggestion_id"].as_str().unwrap().to_owned();
    s.send(json!({"type": "go_deeper"})).await;
    let deeper = s.until("suggestion_end").await;
    let start = &deeper[0];
    assert_eq!((start["kind"].as_str(), start["model"].as_str()), (Some("deeper"), Some("claude-sonnet-5-5")));
    assert_eq!(start["replaces"], fast_id.as_str());
    let id = start["suggestion_id"].as_str().unwrap();
    let tokens = of_type(&deeper, "token");
    assert!(tokens.len() > 3, "streamed word by word, not held: {} tokens", tokens.len());
    assert!(text_of(&deeper, id).starts_with("Here is how it works"), "{}", text_of(&deeper, id));

    // Best chosen, and the plan has it: Opus.
    tokio::time::sleep(Duration::from_secs(6)).await;
    s.send(json!({"type": "context_update", "settings": {"deeper": "best"}})).await;
    s.send(json!({"type": "go_deeper", "turn_id": "o-1"})).await;
    let best = s.until("suggestion_end").await;
    assert_eq!(best[0]["model"], "claude-opus-5-5");
    assert_eq!(asked(&h), ["claude-haiku-5-5", "claude-sonnet-5-5", "claude-opus-5-5"]);
    let mock = h.mock(ProviderKind::Anthropic);
    let deeper_options: Vec<_> = mock.requests().iter().zip(mock.options()).filter(|((_, p), _)| *p == Purpose::Deeper).map(|(_, o)| o).collect();
    assert_eq!(deeper_options.len(), 2);
    assert!(deeper_options.iter().all(|o| o["effort"].as_str() == Some("medium") && o["thinking"].as_str() == Some("adaptive") && o["fallbacks"].as_str() == Some("default")), "{deeper_options:?}");
}

#[tokio::test(start_paused = true)]
async fn go_deeper_on_a_plan_without_it_is_the_upgrade_line_and_pro_asking_for_best_gets_standard() {
    // Free has no Go deeper (CA-A10): an app that shows the upgrade line (`app_features`) gets its code, and nothing
    // starts.
    let h = harness(RelayConfig::built_in());
    let mut free = claims("s-deeper-free");
    free.plan = Plan::Free;
    free.modes = vec![Mode::Fast];
    let mut s = h.connect(free.clone());
    let rewrites = ready(&mut s).await["rewrites"].clone();
    assert_eq!(rewrites, json!(["regenerate", "shorter", "detailed", "formal", "simpler", "humanize", "translate"]), "no deeper button on Free");
    s.send(json!({"type": "context_update", "settings": {"app_features": ["upgrade_hint", "something_newer"]}})).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    let asked = h.mock(ProviderKind::Anthropic).requests().len();
    s.send(json!({"type": "go_deeper"})).await;
    let hint = s.next().await;
    assert_eq!(hint, json!({"type": "upgrade_hint", "code": "tier_locked", "tier": "standard"}), "a code, never a sentence");
    assert!(s.drain(Duration::from_secs(1)).await.is_empty(), "no Go deeper starts");
    assert_eq!(h.mock(ProviderKind::Anthropic).requests().len(), asked, "no model is asked");

    // An older app, which shows no upgrade line, keeps the Light answer it always had (the code comes too; it ignores
    // it), so the press is never silent: Light only, whatever it asks for (the plan is the signed token's), no unit
    // counted, and charged to the live budget like any fast answer.
    let h = harness(RelayConfig::built_in());
    free.sid = "s-deeper-free-old".into();
    let mut s = h.connect(free);
    ready(&mut s).await;
    s.send(json!({"type": "context_update", "settings": {"deeper": "best", "mode": "max", "app_features": []}})).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    for turn in 0..2 {
        tokio::time::sleep(Duration::from_secs(10)).await;
        s.send(json!({"type": "go_deeper"})).await;
        assert_eq!(s.next().await, json!({"type": "upgrade_hint", "code": "tier_locked", "tier": "standard"}));
        let start = s.next().await;
        assert_eq!((start["kind"].as_str(), start["model"].as_str()), (Some("deeper"), Some("claude-haiku-5-5")), "{turn}: {start}");
        let end = s.until("suggestion_end").await.pop().unwrap();
        assert_eq!(end["status"], "done", "{end}");
        assert!(end["usage"]["cost_usd"].as_f64().unwrap() > 0.0, "{end}");
    }
    let deepers: Vec<_> = h
        .reports
        .reports()
        .into_iter()
        .filter_map(|r| match r {
            Report::Usage(u) if u.route == "go_deeper" => Some(u),
            _ => None,
        })
        .collect();
    assert_eq!(deepers.len(), 2);
    for record in &deepers {
        assert_eq!((record.model.as_str(), record.deeper, record.deeper_units), ("claude-haiku-5-5", false, 0.0), "Light, no unit: {record:?}");
        // A live kind the server books to the live budget (`deeper`, or `regenerate` for a server that predates it).
        assert!(record.cost_usd > 0.0 && !record.grace && matches!(record.kind.as_str(), "deeper" | "regenerate"), "on the live budget: {record:?}");
    }
    let asked: Vec<_> = h.mock(ProviderKind::Anthropic).requests().into_iter().filter(|(_, p)| *p == Purpose::Deeper).map(|(model, _)| model).collect();
    assert_eq!(asked, ["claude-haiku-5-5", "claude-haiku-5-5"], "never Standard or Best");

    // Pro asking for Best gets Standard, and the hint says so.
    let h = harness(RelayConfig::built_in());
    let mut pro = claims("s-deeper-pro");
    pro.plan = Plan::Pro;
    pro.modes = vec![Mode::Fast, Mode::Balanced];
    let mut practice = pro.clone();
    let mut s = h.connect(pro);
    assert!(ready(&mut s).await["rewrites"].as_array().unwrap().contains(&json!("deeper")), "Pro has Go deeper");
    // Pro's Practice: no Go deeper rewrite.
    practice.sid = "s-deeper-pro-practice".into();
    practice.practice = true;
    let mut p = h.connect(practice);
    assert!(!ready(&mut p).await["rewrites"].as_array().unwrap().contains(&json!("deeper")), "none in Practice");
    s.send(json!({"type": "context_update", "settings": {"deeper": "best"}})).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    s.send(json!({"type": "go_deeper"})).await;
    assert_eq!(s.next().await["tier"], "best");
    assert_eq!(s.until("suggestion_end").await[0]["model"], "claude-sonnet-5-5");
}

#[tokio::test(start_paused = true)]
async fn a_second_go_deeper_within_5_s_is_rate_limited_and_a_new_question_cancels_it() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-deeper-gap"));
    ready(&mut s).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    s.send(json!({"type": "go_deeper"})).await;
    s.until("suggestion_end").await;
    tokio::time::sleep(Duration::from_secs(2)).await;
    s.send(json!({"type": "go_deeper"})).await;
    let refused = s.next().await;
    assert_eq!((refused["code"].as_str(), refused["retry"].as_bool()), (Some("rate_limited"), Some(true)));
    tokio::time::sleep(Duration::from_secs(4)).await;
    s.send(json!({"type": "go_deeper"})).await;
    let start = s.next().await;
    assert_eq!(start["kind"], "deeper");
    s.send(final_turn("o-2", "other", "When could you start?")).await;
    let end = s.until("suggestion_end").await;
    let deeper_end = end.iter().find(|m| m["suggestion_id"] == start["suggestion_id"]).expect("the deeper answer ended");
    assert_eq!(deeper_end["status"], "superseded", "a new question takes the card");
}

#[tokio::test(start_paused = true)]
async fn while_i_speak_nothing_carries_replaces() {
    // No facts call or summary to take the scripted break.
    let mut config = RelayConfig::built_in();
    config.background.facts_every_finals = u32::MAX;
    config.background.summary_every_secs = u64::MAX / 4;
    let h = harness(config);
    let mut s = h.connect(claims("s-me-speaking"));
    ready(&mut s).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    s.send(json!({"type": "me_speaking", "on": true})).await;
    // A new question while I speak: announced, and its answer doesn't take the card's place.
    s.send(final_turn("o-2", "other", "When could you start?")).await;
    let announced = s.next().await;
    assert_eq!(announced["type"], "new_question");
    let start = s.next().await;
    assert_eq!((start["type"].as_str(), start["suggestion_id"].clone()), (Some("suggestion_start"), announced["suggestion_id"].clone()));
    assert!(start["replaces"].is_null());
    s.until("suggestion_end").await;
    // An answer that breaks mid-way while I speak: the fallback's answer comes as better_ready, not as a replacement.
    h.mock(ProviderKind::Anthropic).push(MockBehavior::Break(3));
    s.send(final_turn("o-3", "other", "And your salary expectation?")).await;
    let seen = s.until("better_ready").await;
    assert!(seen.iter().all(|m| m["replaces"].is_null()), "{seen:?}");
    // Go deeper while I speak takes no card's place either.
    s.send(json!({"type": "go_deeper"})).await;
    let deeper = s.until("suggestion_start").await;
    assert!(deeper.last().unwrap()["replaces"].is_null());
    s.send(json!({"type": "me_speaking", "on": false})).await;
}

#[tokio::test(start_paused = true)]
async fn a_slow_first_word_is_hedged_at_1_2_s_and_the_first_to_speak_wins() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-hedge"));
    ready(&mut s).await;
    h.mock(ProviderKind::Anthropic).push(MockBehavior::Late(Duration::from_secs(4)));
    s.send(final_turn("o-1", "other", QUESTION)).await;
    let seen = s.until("suggestion_end").await;
    let end = seen.last().unwrap();
    assert_eq!(end["model"], "openai/gpt-oss-120b");
    let first = end["latency"]["end_of_turn_to_first_token_ms"].as_f64().unwrap();
    assert!((1200.0..1700.0).contains(&first), "asked at 1.2 s, Groq's first word soon after: {first}");
    assert_eq!(h.mock(ProviderKind::Groq).requests().len(), 1);
    assert_eq!(of_type(&seen, "suggestion_start").len(), 1, "one suggestion, no replacement");

    // A first word before 1.2 s: no hedge at all.
    s.send(final_turn("o-2", "other", "When could you start?")).await;
    s.until("suggestion_end").await;
    assert_eq!(h.mock(ProviderKind::Groq).requests().len(), 1);
}

#[tokio::test(start_paused = true)]
async fn a_tech_check_gets_its_reply_at_once_with_no_model_call() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-tech-check"));
    ready(&mut s).await;
    s.send(final_turn("o-1", "other", "Hello, can you hear me?")).await;
    let seen = s.until("suggestion_end").await;
    assert_eq!(seen[0]["model"], "instant");
    let id = seen[0]["suggestion_id"].as_str().unwrap();
    assert_eq!(text_of(&seen, id), "Yes, I can hear you clearly.");
    assert_eq!(seen.last().unwrap()["usage"]["cost_usd"], 0.0);
    assert!(asked(&h).is_empty(), "no model call");
}

#[tokio::test(start_paused = true)]
async fn a_cancelled_answer_is_charged_with_its_cache_numbers() {
    let mut config = RelayConfig::built_in();
    config.models.get_mut("claude-haiku-5-5").unwrap().mock.token_ms = 500;
    let h = harness(config);
    let mut s = h.connect(claims("s-cancel-cost"));
    ready(&mut s).await;
    // A long brief, so the fixed prefix is cached by the mock (512 tokens at least).
    s.send(json!({"type": "context_update", "brief": {"goals": "Payments and refunds. ".repeat(300)}})).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    s.send(final_turn("o-2", "other", "When could you start?")).await;
    let start = s.until("token").await;
    let id = start[0]["suggestion_id"].clone();
    s.send(json!({"type": "cancel", "suggestion_id": id})).await;
    let end = s.until("suggestion_end").await.pop().unwrap();
    assert_eq!(end["status"], "cancelled");
    let usage = &end["usage"];
    assert_eq!(usage["estimated"], true);
    assert!(usage["cached_input_tokens"].as_u64().unwrap() > 512, "the input side the provider counted at the start: {usage}");
    assert!(usage["output_tokens"].as_u64().unwrap() >= 1);
}

#[tokio::test(start_paused = true)]
async fn the_cache_is_refreshed_after_4_5_quiet_minutes_and_go_deeper_s_once_used() {
    let mut config = RelayConfig::built_in();
    // Go deeper's hour-long cache is refreshed every 50 minutes; here sooner, inside the token's 10 minutes.
    config.routes.deeper_refresh_secs = 200;
    let h = harness(config);
    let mut s = h.connect(claims("s-refresh"));
    ready(&mut s).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    let warmed = || MockStats::get(&h.stats.warmed);
    let before = warmed();
    tokio::time::sleep(Duration::from_secs(260)).await;
    assert_eq!(warmed(), before, "not yet");
    tokio::time::sleep(Duration::from_secs(20)).await;
    assert_eq!(warmed(), before + 1, "refreshed at about 4.5 minutes");
    tokio::time::sleep(Duration::from_secs(270)).await;
    assert_eq!(warmed(), before + 2, "and again while quiet");
    // A new token before the first one's ten minutes are up.
    let mut fresh = claims("s-refresh");
    fresh.jti = Some("jti-refresh-2".into());
    s.send(json!({"type": "token_refresh", "token": sign(&fresh)})).await;
    assert_eq!(s.next().await["type"], "token_refreshed");
    s.send(json!({"type": "go_deeper"})).await;
    s.until("suggestion_end").await;
    // The deeper model's prefix is refreshed once it has been used.
    tokio::time::sleep(Duration::from_secs(210)).await;
    let models = h.mock(ProviderKind::Anthropic).warms();
    assert!(models.iter().any(|m| m == "claude-sonnet-5-5"), "{models:?}");
    assert!(models.iter().all(|m| m == "claude-haiku-5-5" || m == "claude-sonnet-5-5"), "{models:?}");
}

#[tokio::test(start_paused = true)]
async fn the_automatic_upgrade_never_starts_on_a_speculative_start() {
    let mut config = RelayConfig::built_in();
    config.upgrade.automatic = true;
    config.background.facts_every_finals = u32::MAX;
    let h = harness(config);
    let mut s = h.connect(claims("s-spec-upgrade"));
    ready(&mut s).await;
    let hard = "Could you walk me through how you designed the payment system at your last company and why?";
    s.send(partial("o-1", hard, 400)).await;
    let start = s.next().await;
    assert_eq!((start["speculative"].as_bool(), start["draft"].as_bool()), (Some(true), Some(false)));
    s.until("suggestion_end").await;
    s.drain(Duration::from_secs(3)).await;
    assert!(h.mock(ProviderKind::Anthropic).requests().iter().all(|(m, _)| m != "claude-sonnet-5-5"), "no upgrade on an early start");
}

/// A config where only answers and Go deeper call models (no facts or summary call takes a scripted behaviour), and
/// Haiku writes slowly enough to act while an answer streams.
fn slow_config() -> RelayConfig {
    let mut config = RelayConfig::built_in();
    config.background.facts_every_finals = u32::MAX;
    config.background.summary_every_secs = u64::MAX / 4;
    config.models.get_mut("claude-haiku-5-5").unwrap().mock.token_ms = 500;
    config
}

#[tokio::test(start_paused = true)]
async fn go_deeper_while_the_next_answer_streams_is_told_to_retry_and_works_once_it_has_ended() {
    let h = harness(slow_config());
    let mut s = h.connect(claims("s-deeper-streaming"));
    ready(&mut s).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    tokio::time::sleep(Duration::from_secs(6)).await;
    s.send(final_turn("o-2", "other", "When could you start?")).await;
    let streaming = s.until("token").await;
    let second = streaming[0]["suggestion_id"].as_str().unwrap().to_owned();
    // The card shows the second question's answer coming in: Go deeper never reaches back to the first one.
    s.send(json!({"type": "go_deeper"})).await;
    let refused = s.until("error").await.pop().unwrap();
    assert_eq!((refused["code"].as_str(), refused["retry"].as_bool()), (Some("nothing_to_rewrite"), Some(true)), "{refused}");
    // Naming the older question changes nothing: the card shows the newer one.
    s.send(json!({"type": "go_deeper", "turn_id": "o-1"})).await;
    let refused = s.until("error").await.pop().unwrap();
    assert_eq!((refused["code"].as_str(), refused["retry"].as_bool()), (Some("nothing_to_rewrite"), Some(true)), "{refused}");
    let ended = s.until("suggestion_end").await.pop().unwrap();
    assert_eq!((ended["suggestion_id"].as_str(), ended["status"].as_str()), (Some(second.as_str()), Some("done")));
    // A refusal is not a Go deeper: the next tap starts at once, on the card's current answer.
    s.send(json!({"type": "go_deeper"})).await;
    let start = s.next().await;
    assert_eq!((start["kind"].as_str(), start["replaces"].as_str()), (Some("deeper"), Some(second.as_str())), "{start}");
}

#[tokio::test(start_paused = true)]
async fn me_speaking_lapses_without_a_refresh_and_a_reconnect_clears_it() {
    let h = harness(slow_config());
    let token = claims("s-me-speaking-ttl");
    let mut s = h.connect(token.clone());
    ready(&mut s).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    s.send(json!({"type": "me_speaking", "on": true})).await;
    tokio::time::sleep(Duration::from_secs(5)).await;
    // No refresh for 5 s: I am taken to have stopped, so the new question is not announced as one I talked over.
    s.send(final_turn("o-2", "other", "When could you start?")).await;
    assert_eq!(s.next().await["type"], "suggestion_start", "no new_question");
    s.until("suggestion_end").await;

    // Refreshed every few seconds, it holds.
    s.send(json!({"type": "me_speaking", "on": true})).await;
    tokio::time::sleep(Duration::from_secs(3)).await;
    s.send(json!({"type": "me_speaking", "on": true})).await;
    tokio::time::sleep(Duration::from_secs(3)).await;
    s.send(final_turn("o-3", "other", "And your salary expectation?")).await;
    assert_eq!(s.next().await["type"], "new_question");
    s.until("suggestion_end").await;

    // A connection that drops while I speak comes back with the signal off.
    s.send(json!({"type": "me_speaking", "on": true})).await;
    let mut again = h.connect(token);
    assert_eq!(s.next().await["code"], 4409);
    assert_eq!(again.next().await["resumed"], true);
    again.send(final_turn("o-4", "other", "Why do you want to leave?")).await;
    assert_eq!(again.next().await["type"], "suggestion_start", "no new_question after a reconnect");
}

#[tokio::test(start_paused = true)]
async fn while_i_speak_the_shown_answer_finishes_instead_of_being_superseded() {
    let h = harness(slow_config());
    let mut s = h.connect(claims("s-me-speaking-finish"));
    ready(&mut s).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    let first = s.until("token").await[0]["suggestion_id"].as_str().unwrap().to_owned();
    s.send(json!({"type": "me_speaking", "on": true})).await;
    s.send(final_turn("o-2", "other", "When could you start?")).await;
    let mut ends = Vec::new();
    while ends.len() < 2 {
        let end = s.until("suggestion_end").await.pop().unwrap();
        ends.push((end["suggestion_id"].as_str().unwrap().to_owned(), end["status"].as_str().unwrap().to_owned()));
    }
    let shown = ends.iter().find(|(id, _)| *id == first).expect("the shown answer ended");
    assert_eq!(shown.1, "done", "it was read out to the end: {ends:?}");
}

#[tokio::test(start_paused = true)]
async fn the_idle_refresh_waits_while_suggestions_are_paused() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-refresh-paused"));
    ready(&mut s).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    let warmed = || MockStats::get(&h.stats.warmed);
    let before = warmed();
    s.send(json!({"type": "context_update", "settings": {"assist": "paused"}})).await;
    tokio::time::sleep(Duration::from_secs(400)).await;
    assert_eq!(warmed(), before, "nothing is kept warm while I paused suggestions");
    s.send(json!({"type": "context_update", "settings": {"assist": "on"}})).await;
    tokio::time::sleep(Duration::from_secs(5)).await;
    assert!(warmed() > before, "the refresh is due again once suggestions are back on");
}

/// The answer's usage for the first question, with the scripted behaviours for Haiku and the hedge (gpt-oss at Groq).
async fn hedged_usage(session: &str, primary: MockBehavior, hedge: MockBehavior, cancel_after: Option<Duration>) -> (Value, Harness) {
    let h = harness(slow_config());
    let mut s = h.connect(claims(session));
    ready(&mut s).await;
    h.mock(ProviderKind::Anthropic).push(primary);
    h.mock(ProviderKind::Groq).push(hedge);
    s.send(final_turn("o-1", "other", QUESTION)).await;
    if let Some(after) = cancel_after {
        tokio::time::sleep(after).await;
        s.send(json!({"type": "cancel"})).await;
    }
    let end = s.until("suggestion_end").await.pop().unwrap();
    (end, h)
}

#[tokio::test(start_paused = true)]
async fn a_first_model_failing_mid_race_hands_over_to_the_running_hedge_and_is_charged() {
    use assist_relay::provider::ProviderError;
    let (end, h) = hedged_usage(
        "s-hedge-switch",
        MockBehavior::FailAfter(Duration::from_millis(1500), ProviderError::Unavailable),
        MockBehavior::Late(Duration::from_millis(400)),
        None,
    )
    .await;
    assert_eq!((end["status"].as_str(), end["model"].as_str()), (Some("done"), Some("openai/gpt-oss-120b")), "{end}");
    assert_eq!(asked(&h), ["claude-haiku-5-5"], "no new attempt on Haiku");
    assert_eq!(h.mock(ProviderKind::Groq).requests().len(), 1, "the hedge already running answered, no second Groq call");
    assert_eq!(end["usage"]["estimated"], true, "the first model's request is charged too: {end}");

    // A first model turned away unprocessed costs nothing.
    let (refused, _) = hedged_usage(
        "s-hedge-switch-refused",
        MockBehavior::FailAfter(Duration::from_millis(1500), ProviderError::RateLimited),
        MockBehavior::Late(Duration::from_millis(400)),
        None,
    )
    .await;
    assert_eq!(refused["model"], "openai/gpt-oss-120b");
    assert!(refused["usage"]["input_tokens"].as_u64() < end["usage"]["input_tokens"].as_u64(), "{refused} vs {end}");
}

#[tokio::test(start_paused = true)]
async fn a_failed_hedge_leaves_the_first_model_alone_and_costs_only_if_it_was_processed() {
    use assist_relay::provider::ProviderError;
    let late = || MockBehavior::Late(Duration::from_millis(1500));
    let (turned_away, h) = hedged_usage("s-hedge-refused", late(), MockBehavior::Fail(ProviderError::RateLimited), None).await;
    assert_eq!((turned_away["status"].as_str(), turned_away["model"].as_str()), (Some("done"), Some("claude-haiku-5-5")), "{turned_away}");
    assert_eq!(asked(&h).len(), 1);
    let (failed, _) = hedged_usage("s-hedge-failed", late(), MockBehavior::Fail(ProviderError::Unavailable), None).await;
    assert_eq!(failed["model"], "claude-haiku-5-5");
    let input = |end: &Value| end["usage"]["input_tokens"].as_u64().unwrap();
    assert!(input(&failed) > input(&turned_away), "a hedge the provider worked on is charged, one turned away is not: {failed} vs {turned_away}");
}

#[tokio::test(start_paused = true)]
async fn a_hedge_cut_short_by_a_cancel_is_charged() {
    let late = || MockBehavior::Late(Duration::from_secs(4));
    let (before_hedge, _) = hedged_usage("s-hedge-cancel-early", late(), late(), Some(Duration::from_millis(1000))).await;
    let (mid_race, h) = hedged_usage("s-hedge-cancel-race", late(), late(), Some(Duration::from_millis(1600))).await;
    assert_eq!((before_hedge["status"].as_str(), mid_race["status"].as_str()), (Some("cancelled"), Some("cancelled")));
    assert_eq!(h.mock(ProviderKind::Groq).requests().len(), 1, "the hedge was asked");
    let input = |end: &Value| end["usage"]["input_tokens"].as_u64().unwrap();
    assert!(input(&mid_race) > input(&before_hedge), "the hedge's request is charged as its context: {mid_race} vs {before_hedge}");
}
