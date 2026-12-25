//! Plan enforcement (V23-21): the token's tiers, features and month's Go deeper (Best counts 2.5, shared with screen
//! help), the grace when the month's live minutes run out mid-call, and the time lost to our own failures, never
//! charged. Every refusal is a code; the apps hold the sentences.

mod common;

use std::time::Duration;

use assist_relay::auth::{BudgetClaim, Claims};
use assist_relay::config::RelayConfig;
use assist_relay::budget::{cost_micros, micros_to_usd};
use assist_relay::domain::{Mode, Plan, ProviderKind};
use assist_relay::internal::Report;
use assist_relay::provider::{MockBehavior, ProviderError};
use common::*;
use serde_json::{Value, json};
use tokio::time::Instant;

const QUESTION: &str = "What is your notice period?";

async fn ready(driver: &mut Driver) -> Value {
    let ready = driver.next().await;
    assert_eq!(ready["type"], "ready", "{ready}");
    ready
}

/// Only answers call models: no facts or summary call takes a scripted behaviour.
fn quiet_config() -> RelayConfig {
    let mut config = RelayConfig::built_in();
    config.background.facts_every_finals = u32::MAX;
    config.background.summary_every_secs = u64::MAX / 4;
    config
}

/// The Go deeper units in the usage records, in order (Go deeper answers only).
fn units(h: &Harness) -> Vec<f64> {
    h.reports
        .reports()
        .iter()
        .filter_map(|r| match r {
            Report::Usage(u) if u.deeper => Some(u.deeper_units),
            _ => None,
        })
        .collect()
}

fn uncharged(h: &Harness) -> Vec<(u64, &'static str)> {
    h.reports
        .reports()
        .iter()
        .filter_map(|r| match r {
            Report::Uncharged(u) => Some((u.seconds, u.reason)),
            _ => None,
        })
        .collect()
}

fn screen_deeper(question: &str) -> Value {
    json!({"type": "screen_help", "question": question, "deeper": true})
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
async fn best_counts_two_and_a_half_units_and_steps_to_standard_when_only_one_is_left() {
    let h = harness(quiet_config());
    let mut token = claims("s-units-best");
    token.deeper_left = Some(3.0);
    let mut s = h.connect(token);
    ready(&mut s).await;
    s.send(json!({"type": "context_update", "settings": {"deeper": "best"}})).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    s.send(json!({"type": "go_deeper"})).await;
    assert_eq!(s.until("suggestion_end").await[0]["model"], "claude-opus-5-5");
    assert_eq!(units(&h), [2.5]);
    // Half a unit left: not even Standard's one. Refused at once, with a code; fast answers go on.
    tokio::time::sleep(Duration::from_secs(6)).await;
    s.send(json!({"type": "go_deeper"})).await;
    assert_eq!(s.next().await, json!({"type": "upgrade_hint", "code": "deeper_used_up", "tier": "standard"}));
    assert!(s.drain(Duration::from_secs(1)).await.is_empty(), "no Go deeper starts");
    s.send(final_turn("o-2", "other", "When could you start?")).await;
    assert_eq!(s.until("suggestion_end").await.pop().unwrap()["status"], "done");

    // 1.5 left with Best chosen: Standard's unit is there, so Go deeper runs on Sonnet and counts 1.
    let h = harness(quiet_config());
    let mut token = claims("s-units-step");
    token.deeper_left = Some(1.5);
    let mut s = h.connect(token);
    ready(&mut s).await;
    s.send(json!({"type": "context_update", "settings": {"deeper": "best"}})).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    s.send(json!({"type": "go_deeper"})).await;
    assert_eq!(s.until("suggestion_end").await[0]["model"], "claude-sonnet-5-5");
    assert_eq!(units(&h), [1.0]);
}

#[tokio::test(start_paused = true)]
async fn a_screen_go_deeper_draws_on_the_same_month_s_count() {
    let h = harness(quiet_config());
    let mut token = claims("s-units-screen");
    token.deeper_left = Some(1.0);
    let mut s = h.connect(token);
    ready(&mut s).await;
    s.send(screen_deeper("What does this controller do?")).await;
    let seen = screen_answer(&mut s).await;
    assert_eq!(seen.last().unwrap()["status"], "done", "{seen:?}");
    assert_eq!(units(&h), [1.0], "a screen Go deeper on Standard is one unit");
    // The card's Go deeper now finds the month's count used up.
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    s.send(json!({"type": "go_deeper"})).await;
    assert_eq!(s.next().await["code"], "deeper_used_up");
    // And so does another screen Go deeper.
    tokio::time::sleep(Duration::from_secs(3)).await;
    s.send(screen_deeper("And this one?")).await;
    let refused = s.next().await;
    assert_eq!((refused["type"].as_str(), refused["code"].as_str()), (Some("error"), Some("deeper_used_up")));
}

#[tokio::test(start_paused = true)]
async fn tiers_and_features_come_from_the_token_and_refusals_are_codes() {
    // An Ultra token whose tiers say Light only (Free's), in an app that shows the upgrade line: Go deeper is that line
    // and nothing starts, on the card and on the screen; fast answers and plain looks go on.
    let h = harness(quiet_config());
    let mut token = claims("s-tiers");
    token.tiers = Some(vec!["light".into()]);
    let mut s = h.connect(token);
    ready(&mut s).await;
    s.send(json!({"type": "context_update", "settings": {"app_features": ["upgrade_hint"]}})).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    s.send(json!({"type": "go_deeper"})).await;
    assert_eq!(s.next().await, json!({"type": "upgrade_hint", "code": "tier_locked", "tier": "standard"}));
    assert!(s.drain(Duration::from_secs(1)).await.is_empty(), "no Go deeper starts");
    s.send(json!({"type": "deeper"})).await;
    assert_eq!(s.next().await["code"], "tier_locked", "the deeper rewrite too");
    assert!(s.drain(Duration::from_secs(1)).await.is_empty());
    s.send(screen_deeper("What does this controller do?")).await;
    assert_eq!(s.next().await, json!({"type": "upgrade_hint", "code": "tier_locked", "tier": "standard"}));
    let refused = s.next().await;
    assert_eq!((refused["type"].as_str(), refused["code"].as_str(), refused["retry"].as_bool()), (Some("error"), Some("tier_locked"), Some(false)));
    s.send(json!({"type": "screen_help", "question": "What does this controller do?"})).await;
    assert_eq!(screen_answer(&mut s).await.last().unwrap()["status"], "done", "a plain look goes on");

    // A plan without screen help: refused at once, no model asked.
    let h = harness(quiet_config());
    let mut token = claims("s-no-screen");
    token.features = Some(vec![]);
    let mut s = h.connect(token);
    ready(&mut s).await;
    s.send(json!({"type": "screen_help", "question": "What is this?"})).await;
    assert_eq!(s.next().await, json!({"type": "upgrade_hint", "code": "tier_locked", "tier": "standard", "feature": "screen_help"}));
    let refused = s.next().await;
    assert_eq!((refused["code"].as_str(), refused["retry"].as_bool()), (Some("tier_locked"), Some(false)));
    s.send(screen_deeper("What is this?")).await;
    assert_eq!(s.next().await["feature"], "screen_help", "a screen Go deeper too");
    assert_eq!(s.next().await["code"], "tier_locked");
    assert!(h.mock(ProviderKind::Anthropic).requests().is_empty());

    // Screen help but no project folder: project files are refused, plain questions go on.
    let h = harness(quiet_config());
    let mut token = claims("s-no-project");
    token.features = Some(vec!["screen_help".into()]);
    let mut s = h.connect(token);
    ready(&mut s).await;
    let files = json!({"connected": false, "files": [{"path": "a.php", "text": "<?php"}]});
    s.send(json!({"type": "screen_help", "question": "What is this?", "project": files})).await;
    assert_eq!(s.next().await["feature"], "project_folder");
    assert_eq!(s.next().await["code"], "tier_locked");
    s.send(json!({"type": "screen_help", "question": "What does this controller do?"})).await;
    assert_eq!(screen_answer(&mut s).await.last().unwrap()["status"], "done");
}

#[tokio::test(start_paused = true)]
async fn live_minutes_running_out_mid_call_keep_light_answers_for_the_grace_then_say_so() {
    let mut config = quiet_config();
    config.budget.grace_minutes = 2;
    let h = harness(config);
    let mut token = claims("s-grace");
    token.budget.seconds_left = 90;
    let started = Instant::now();
    let mut s = h.connect(token.clone());
    ready(&mut s).await;
    s.send(final_turn("o-0", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    assert!(h.reports.reports().iter().all(|r| !matches!(r, Report::Usage(u) if u.grace)), "not in the grace yet");
    let changed = s.next_within(Duration::from_secs(100)).await.expect("the minutes ran out");
    assert_eq!((changed["type"].as_str(), changed["to"].as_str(), changed["reason"].as_str()), (Some("mode_changed"), Some("fast"), Some("assist_time")));
    // Light answers go on, marked as the grace's for the server.
    s.send(final_turn("o-1", "other", "When could you start?")).await;
    let end = s.until("suggestion_end").await;
    assert_eq!((end[0]["model"].as_str(), end.last().unwrap()["status"].as_str()), (Some("claude-haiku-5-5"), Some("done")));
    let graced = h.reports.reports().iter().filter(|r| matches!(r, Report::Usage(u) if u.grace)).count();
    assert_eq!(graced, 1, "the usage record says it was in the grace");
    // Go deeper is not part of the grace, on the card or on the screen.
    s.send(json!({"type": "go_deeper"})).await;
    let refused = s.next().await;
    assert_eq!((refused["code"].as_str(), refused["retry"].as_bool()), (Some("deeper_unavailable_in_grace"), Some(false)), "{refused}");
    s.send(screen_deeper("What does this controller do?")).await;
    assert_eq!(s.next().await["code"], "deeper_unavailable_in_grace");
    // Then the grace is over: the code, and captions only.
    let notice = s.next_within(Duration::from_secs(150)).await.expect("the grace ended");
    assert_eq!(notice, json!({"type": "notice", "code": "live_minutes_used"}));
    let elapsed = started.elapsed();
    assert!((Duration::from_secs(208)..Duration::from_secs(215)).contains(&elapsed), "90 s, then 2 minutes of grace: {elapsed:?}");
    let off = s.next().await;
    assert_eq!((off["to"].as_str(), off["reason"].as_str()), (Some("captions_only"), Some("assist_time")));

    // Once per session: more minutes, used up again, and no second grace.
    token.budget.seconds_left = 30;
    token.jti = Some("jti-grace-2".into());
    s.send(json!({"type": "token_refresh", "token": sign(&token)})).await;
    s.until("token_refreshed").await;
    let mut seen = Vec::new();
    loop {
        let message = s.next_within(Duration::from_secs(60)).await.expect("the new minutes ran out");
        let done = message["type"] == "notice";
        seen.push(message);
        if done {
            break;
        }
    }
    assert_eq!(seen.last().unwrap()["code"], "live_minutes_used", "{seen:?}");
    assert!(seen.iter().all(|m| m["to"] != "fast"), "no second grace: {seen:?}");
}

#[tokio::test(start_paused = true)]
async fn no_grace_without_a_minute_of_live_time_in_this_session_and_the_token_caps_it() {
    // A fresh session with 1 s left: no grace at all.
    let h = harness(quiet_config());
    let mut token = claims("s-grace-fresh");
    token.budget.seconds_left = 1;
    let mut s = h.connect(token);
    ready(&mut s).await;
    assert_eq!(s.next_within(Duration::from_secs(5)).await.unwrap(), json!({"type": "notice", "code": "live_minutes_used"}));
    assert_eq!(s.next().await["to"], "captions_only");

    // The token's grace_left_secs (30 s) is less than the relay's 10 minutes.
    let h = harness(quiet_config());
    let mut token = claims("s-grace-claim");
    token.budget.seconds_left = 70;
    token.grace_left_secs = Some(30);
    let started = Instant::now();
    let mut s = h.connect(token);
    ready(&mut s).await;
    assert_eq!(s.next_within(Duration::from_secs(80)).await.unwrap()["to"], "fast");
    assert_eq!(s.next().await["type"], "thinking", "the fast model's waits");
    assert_eq!(s.next_within(Duration::from_secs(60)).await.unwrap()["code"], "live_minutes_used");
    let elapsed = started.elapsed().as_secs();
    assert!((100..103).contains(&elapsed), "70 s, then 30 s of grace: {elapsed}");

    // None left this month: no grace.
    let h = harness(quiet_config());
    let mut token = claims("s-grace-none");
    token.budget.seconds_left = 70;
    token.grace_left_secs = Some(0);
    let mut s = h.connect(token);
    ready(&mut s).await;
    assert_eq!(s.next_within(Duration::from_secs(80)).await.unwrap()["code"], "live_minutes_used");
}

#[tokio::test(start_paused = true)]
async fn without_a_month_count_the_card_s_go_deeper_still_counts_against_the_session_cap_across_a_reconnect() {
    let mut config = quiet_config();
    config.screen_help.deeper_per_session.ultra = 1;
    let h = harness(config);
    let token = claims("s-deeper-session-cap");
    assert!(token.deeper_left.is_none());
    let mut s = h.connect(token.clone());
    ready(&mut s).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    s.send(json!({"type": "go_deeper"})).await;
    assert_eq!(s.until("suggestion_end").await.pop().unwrap()["status"], "done");
    drop(s);
    // Past the 120 s grace: a new session on the same ledger.
    tokio::time::sleep(Duration::from_secs(300)).await;
    let mut s = h.connect(token);
    ready(&mut s).await;
    s.send(final_turn("o-2", "other", "When could you start?")).await;
    s.until("suggestion_end").await;
    s.send(json!({"type": "deeper"})).await;
    let hint = s.next().await;
    assert_eq!((hint["type"].as_str(), hint["code"].as_str()), (Some("upgrade_hint"), Some("deeper_used_up")), "the deeper rewrite too: {hint}");
    s.send(screen_deeper("What does this controller do?")).await;
    assert_eq!(s.next().await["code"], "deeper_used_up", "and screen help's Go deeper");
}

/// Two answers in a row that fail on Haiku and on its fallback, gpt-oss.
async fn two_outage_failures(h: &Harness, s: &mut Driver, turn: &str, error: ProviderError) {
    for i in 0..2 {
        h.mock(ProviderKind::Anthropic).push(MockBehavior::Fail(error));
        h.mock(ProviderKind::Groq).push(MockBehavior::Fail(error));
        s.send(final_turn(&format!("{turn}-{i}"), "other", &format!("Question number {i} about {turn}, what do you think?"))).await;
        let failed = s.until("error").await.pop().unwrap();
        assert!(failed["suggestion_id"].is_string(), "{failed}");
    }
}

#[tokio::test(start_paused = true)]
async fn time_lost_while_every_model_fails_is_posted_uncharged_and_left_out_of_assist_time() {
    let mut config = quiet_config();
    config.budget.grace_minutes = 0;
    let h = harness(config);
    let mut token = claims("s-outage");
    token.budget.seconds_left = 100;
    let started = Instant::now();
    let mut s = h.connect(token);
    ready(&mut s).await;
    two_outage_failures(&h, &mut s, "o", ProviderError::Unavailable).await;
    tokio::time::sleep(Duration::from_secs(50)).await;
    assert!(uncharged(&h).is_empty(), "posted when it ends");
    s.send(final_turn("o-ok", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    let posted = uncharged(&h);
    assert_eq!(posted.len(), 1, "{posted:?}");
    assert!((50..53).contains(&posted[0].0) && posted[0].1 == "provider_outage", "{posted:?}");
    // The 100 s of assist time last that much longer.
    s.drain(Duration::from_millis(500)).await;
    let used = s.next_within(Duration::from_secs(150)).await.expect("assist time ran out");
    assert_eq!(used["code"], "live_minutes_used", "{used}");
    let off = s.next().await;
    assert_eq!(off["to"], "captions_only", "{off}");
    let elapsed = started.elapsed().as_secs();
    assert!(elapsed >= 100 + posted[0].0, "assist time ran out at {elapsed} s");
}

#[tokio::test(start_paused = true)]
async fn errors_a_client_can_bring_about_and_single_failures_are_never_an_outage() {
    for (session, error) in [("s-declined", ProviderError::Declined), ("s-rate", ProviderError::RateLimited), ("s-invalid", ProviderError::Invalid)] {
        let h = harness(quiet_config());
        let mut s = h.connect(claims(session));
        ready(&mut s).await;
        two_outage_failures(&h, &mut s, "o", error).await;
        tokio::time::sleep(Duration::from_secs(30)).await;
        s.send(final_turn("o-ok", "other", QUESTION)).await;
        s.until("suggestion_end").await;
        assert!(uncharged(&h).is_empty(), "{error:?}: {:?}", uncharged(&h));
    }

    // One failed answer between good ones is not an outage.
    let h = harness(quiet_config());
    let mut s = h.connect(claims("s-single"));
    ready(&mut s).await;
    h.mock(ProviderKind::Anthropic).push(MockBehavior::Fail(ProviderError::Unavailable));
    h.mock(ProviderKind::Groq).push(MockBehavior::Fail(ProviderError::Unavailable));
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("error").await;
    tokio::time::sleep(Duration::from_secs(30)).await;
    s.send(final_turn("o-2", "other", "When could you start?")).await;
    s.until("suggestion_end").await;
    assert!(uncharged(&h).is_empty());

    // Timeouts on a context above the size cap: maybe the context's doing, not an outage.
    let mut config = quiet_config();
    config.budget.outage_timeout_max_tokens = 100;
    let h = harness(config);
    let mut s = h.connect(claims("s-big-timeout"));
    ready(&mut s).await;
    two_outage_failures(&h, &mut s, "o", ProviderError::Timeout).await;
    tokio::time::sleep(Duration::from_secs(30)).await;
    s.send(final_turn("o-ok", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    assert!(uncharged(&h).is_empty());

    // Without a fallback to try, not every model failed.
    let mut config = quiet_config();
    config.routes.answer.fallback = None;
    let h = harness(config);
    let mut s = h.connect(claims("s-no-fallback"));
    ready(&mut s).await;
    for i in 0..2 {
        h.mock(ProviderKind::Anthropic).push(MockBehavior::Fail(ProviderError::Unavailable));
        s.send(final_turn(&format!("o-{i}"), "other", &format!("Question number {i}, what do you think?"))).await;
        s.until("error").await;
    }
    tokio::time::sleep(Duration::from_secs(30)).await;
    s.send(final_turn("o-ok", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    assert!(uncharged(&h).is_empty());
}

#[tokio::test(start_paused = true)]
async fn an_outage_ends_on_a_mode_change_or_a_cancel_and_is_capped_per_outage_and_per_session() {
    let mut config = quiet_config();
    config.budget.uncharged_per_outage_secs = 20;
    config.budget.uncharged_per_session_secs = 30;
    let h = harness(config);
    let mut s = h.connect(claims("s-outage-caps"));
    ready(&mut s).await;
    // 60 s, capped at 20, ended by a mode change.
    two_outage_failures(&h, &mut s, "a", ProviderError::Unavailable).await;
    tokio::time::sleep(Duration::from_secs(60)).await;
    s.send(json!({"type": "context_update", "settings": {"mode": "fast"}})).await;
    assert_eq!(s.next().await["type"], "mode_changed");
    assert_eq!(uncharged(&h), [(20, "provider_outage")]);
    // 60 s again, ended by a cancel: only the session's 10 s left.
    two_outage_failures(&h, &mut s, "b", ProviderError::Timeout).await;
    tokio::time::sleep(Duration::from_secs(60)).await;
    s.send(json!({"type": "cancel"})).await;
    s.drain(Duration::from_millis(200)).await;
    assert_eq!(uncharged(&h), [(20, "provider_outage"), (10, "provider_outage")]);
    // The session's 30 s are used: nothing more.
    two_outage_failures(&h, &mut s, "c", ProviderError::Unavailable).await;
    tokio::time::sleep(Duration::from_secs(60)).await;
    s.send(final_turn("c-ok", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    assert_eq!(uncharged(&h).len(), 2);
}

#[tokio::test(start_paused = true)]
async fn the_project_memory_needs_the_project_folder() {
    let h = harness(quiet_config());
    let mut token = claims("s-memory-locked");
    token.features = Some(vec!["screen_help".into()]);
    let mut s = h.connect(token.clone());
    ready(&mut s).await;
    s.send(json!({"type": "context_update", "memory": "PROJECT-MEMORY-NOTE", "settings": {"mode": "fast"}})).await;
    let seen = s.drain(Duration::from_millis(200)).await;
    assert!(seen.contains(&json!({"type": "upgrade_hint", "code": "tier_locked", "tier": "standard", "feature": "project_folder"})), "{seen:?}");
    let refused = of_type(&seen, "error");
    assert_eq!((refused[0]["code"].as_str(), refused[0]["retry"].as_bool()), (Some("tier_locked"), Some(false)));
    assert!(of_type(&seen, "mode_changed").iter().any(|m| m["to"] == "fast"), "the rest of the update applies: {seen:?}");
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    let memory_sent = |h: &Harness| h.mock(ProviderKind::Anthropic).contexts().iter().any(|c| c.contains("PROJECT-MEMORY-NOTE"));
    assert!(!memory_sent(&h), "the memory never reaches the model");

    // With the folder, the memory is used; a refreshed token without it drops the memory.
    let h = harness(quiet_config());
    let mut token = claims("s-memory-open");
    token.features = Some(vec!["screen_help".into(), "project_folder".into()]);
    let mut s = h.connect(token.clone());
    ready(&mut s).await;
    s.send(json!({"type": "context_update", "memory": "PROJECT-MEMORY-NOTE"})).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    assert!(memory_sent(&h));
    token.features = Some(vec!["screen_help".into()]);
    token.jti = Some("jti-memory-2".into());
    s.send(json!({"type": "token_refresh", "token": sign(&token)})).await;
    s.until("token_refreshed").await;
    let before = h.mock(ProviderKind::Anthropic).contexts().len();
    tokio::time::sleep(Duration::from_secs(6)).await;
    s.send(final_turn("o-2", "other", "When could you start?")).await;
    s.until("suggestion_end").await;
    assert!(h.mock(ProviderKind::Anthropic).contexts()[before..].iter().all(|c| !c.contains("PROJECT-MEMORY-NOTE")));
}

#[tokio::test(start_paused = true)]
async fn two_go_deepers_started_together_on_the_last_unit_get_one_and_a_cancel_gives_it_back() {
    let mut config = quiet_config();
    // Slow enough that both are in flight before either shows a word.
    config.models.get_mut("claude-sonnet-5-5").unwrap().mock.first_token_ms = 3000;
    let h = harness(config);
    let mut token = claims("s-units-race");
    token.deeper_left = Some(1.0);
    let mut s = h.connect(token);
    ready(&mut s).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    // The card's Go deeper starts and holds the unit; screen help's Go deeper right after is refused.
    s.send(json!({"type": "go_deeper"})).await;
    let start = s.next().await;
    assert_eq!(start["kind"], "deeper");
    s.send(screen_deeper("What does this controller do?")).await;
    let refused = s.next().await;
    assert_eq!((refused["type"].as_str(), refused["code"].as_str()), (Some("error"), Some("deeper_used_up")), "{refused}");
    // Cancelled before its first word: the unit is given back, and screen help's Go deeper runs.
    s.send(json!({"type": "cancel", "suggestion_id": start["suggestion_id"]})).await;
    assert_eq!(s.until("suggestion_end").await.pop().unwrap()["status"], "cancelled");
    s.send(screen_deeper("What does this controller do?")).await;
    let seen = screen_answer(&mut s).await;
    assert_eq!(seen.last().unwrap()["status"], "done", "{seen:?}");
    assert_eq!(units(&h), [0.0, 1.0], "the cancelled one counted nothing");

    // The other way round: a screen Go deeper in flight holds the unit against the card's.
    let mut config = quiet_config();
    config.models.get_mut("claude-sonnet-5-5").unwrap().mock.first_token_ms = 3000;
    let h = harness(config);
    let mut token = claims("s-units-race-screen");
    token.deeper_left = Some(1.0);
    let mut s = h.connect(token);
    ready(&mut s).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    s.send(screen_deeper("What does this controller do?")).await;
    assert_eq!(s.next().await["kind"], "screen_help");
    s.send(json!({"type": "go_deeper"})).await;
    assert_eq!(s.next().await, json!({"type": "upgrade_hint", "code": "deeper_used_up", "tier": "standard"}));
}

/// $100 for the month (the Light line at $10 left), and `cents_left` of it left. The fast model's every token costs $10
/// a million (a few cents an answer), so a few answers cross the line.
fn month_of_100_usd(session: &str, cents_left: u64) -> (RelayConfig, Claims) {
    let mut config = quiet_config();
    let price = &mut config.models.get_mut("claude-haiku-5-5").unwrap().price;
    (price.input, price.cache_write, price.cache_read) = (10.0, 10.0, 10.0);
    let mut token = claims(session);
    token.budget = BudgetClaim { seconds_left: 36_000, cents_left, light_at_cents: Some(1_000) };
    token.deeper_left = Some(5.0);
    (config, token)
}

#[tokio::test(start_paused = true)]
async fn at_ninety_percent_of_the_month_s_money_the_deep_jobs_run_light_with_one_line() {
    // Two cents above the line ($10 of $100 left): the mode asked for, until an answer crosses it.
    let (config, token) = month_of_100_usd("s-light-line", 1_002);
    let h = harness(config);
    let mut s = h.connect(token);
    assert_eq!(ready(&mut s).await["mode"], "balanced", "above the line");
    let mut seen = Vec::new();
    let questions = ["How would you handle a late delivery?", "Why did you leave your last job?", "What salary do you expect?", "How do you test your code?", "Where do you see yourself in five years?"];
    for (turn, question) in questions.into_iter().enumerate() {
        s.send(final_turn(&format!("o-{turn}"), "other", question)).await;
        seen.extend(s.until("suggestion_end").await);
        seen.extend(s.drain(Duration::from_millis(200)).await);
        if !of_type(&seen, "notice").is_empty() {
            break;
        }
    }
    let changed = of_type(&seen, "mode_changed");
    assert_eq!(changed.len(), 1, "{seen:?}");
    assert_eq!((changed[0]["to"].as_str(), changed[0]["reason"].as_str()), (Some("fast"), Some("budget")));
    assert_eq!(of_type(&seen, "notice"), [&json!({"type": "notice", "code": "budget_light"})], "one line, a code");
    // Fast answers go on; Go deeper runs on Light, quietly: the fast model, no upgrade line, no unit counted.
    s.send(final_turn("o-late", "other", QUESTION)).await;
    assert_eq!(s.until("suggestion_end").await.pop().unwrap()["status"], "done");
    s.send(json!({"type": "context_update", "settings": {"deeper": "best"}})).await;
    s.send(json!({"type": "go_deeper"})).await;
    let deeper = s.until("suggestion_end").await;
    assert_eq!((deeper[0]["kind"].as_str(), deeper[0]["model"].as_str()), (Some("deeper"), Some("claude-haiku-5-5")), "{deeper:?}");
    assert!(of_type(&deeper, "upgrade_hint").is_empty(), "{deeper:?}");
    // Screen help's Go deeper too.
    tokio::time::sleep(Duration::from_secs(6)).await;
    let asked = h.mock(ProviderKind::Anthropic).requests().len();
    s.send(screen_deeper("What does this controller do?")).await;
    let screen = screen_answer(&mut s).await;
    assert_eq!(screen.last().unwrap()["status"], "done", "{screen:?}");
    assert_eq!(h.mock(ProviderKind::Anthropic).requests()[asked..].iter().map(|(m, _)| m.as_str()).collect::<Vec<_>>(), ["claude-haiku-5-5"]);
    assert!(units(&h).is_empty(), "a Light Go deeper is not a counted one: {:?}", units(&h));
    let later = s.drain(Duration::from_secs(1)).await;
    assert!(of_type(&later, "notice").is_empty(), "the line comes once: {later:?}");

    // A session that starts past the line (Light already asked for): the line once, after ready.
    let (config, token) = month_of_100_usd("s-light-start", 1_000);
    let h = harness(config);
    let mut s = h.connect(token.clone());
    assert_eq!(ready(&mut s).await["mode"], "fast");
    assert_eq!(s.next().await, json!({"type": "notice", "code": "budget_light"}));
    // A newer token above the line (the month topped up): the mode asked for again, and Go deeper on Standard.
    let mut topped = token;
    topped.budget.cents_left = 5_000;
    topped.jti = Some("jti-light-topped".into());
    s.send(json!({"type": "token_refresh", "token": sign(&topped)})).await;
    let back = s.until("mode_changed").await.pop().unwrap();
    assert_eq!((back["to"].as_str(), back["reason"].as_str()), (Some("balanced"), Some("budget_restored")), "{back}");
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    s.send(json!({"type": "go_deeper"})).await;
    assert_eq!(s.until("suggestion_end").await[0]["model"], "claude-sonnet-5-5");
    assert_eq!(units(&h), [1.0]);

    // Free and Practice have nothing above Light: past the line, no line.
    for (session, free, practice) in [("s-light-free", true, false), ("s-light-practice", false, true)] {
        let (config, mut token) = month_of_100_usd(session, 1_000);
        if free {
            token.tiers = Some(vec!["light".into()]);
        }
        token.practice = practice;
        let h = harness(config);
        let mut s = h.connect(token);
        ready(&mut s).await;
        let seen = s.drain(Duration::from_secs(1)).await;
        assert!(of_type(&seen, "notice").is_empty(), "{session}: {seen:?}");
    }

    // Pro asking for Best past the line: Light, and no upgrade line for the tier it doesn't have (the line decides
    // first).
    let (config, mut token) = month_of_100_usd("s-light-pro", 1_000);
    token.plan = Plan::Pro;
    token.modes = vec![Mode::Fast, Mode::Balanced];
    token.tiers = Some(vec!["light".into(), "standard".into()]);
    let h = harness(config);
    let mut s = h.connect(token);
    ready(&mut s).await;
    s.send(json!({"type": "context_update", "settings": {"deeper": "best", "app_features": ["upgrade_hint"]}})).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    s.send(json!({"type": "go_deeper"})).await;
    let deeper = s.until("suggestion_end").await;
    assert!(of_type(&deeper, "upgrade_hint").is_empty(), "{deeper:?}");
    let start = deeper.iter().find(|m| m["kind"] == "deeper").expect("a Go deeper starts");
    assert_eq!(start["model"], "claude-haiku-5-5", "{deeper:?}");
    assert_eq!(deeper.last().unwrap()["status"], "done");
    assert!(units(&h).is_empty(), "{:?}", units(&h));
}

#[tokio::test(start_paused = true)]
async fn the_super_admin_s_token_counts_no_go_deeper_and_no_session_cap_applies() {
    let mut config = quiet_config();
    config.screen_help.deeper_per_session.ultra = 1;
    let h = harness(config);
    // Every tier and feature, and no month counts: the super admin's token.
    let mut token = claims("s-super-admin");
    token.tiers = Some(vec!["light".into(), "standard".into(), "best".into()]);
    token.features = Some(vec!["screen_help".into(), "project_folder".into()]);
    let mut s = h.connect(token);
    ready(&mut s).await;
    for (turn, question) in [QUESTION, "When could you start?"].into_iter().enumerate() {
        s.send(final_turn(&format!("o-{turn}"), "other", question)).await;
        s.until("suggestion_end").await;
        s.send(json!({"type": "go_deeper"})).await;
        let deeper = s.until("suggestion_end").await;
        assert_eq!((deeper[0]["kind"].as_str(), deeper.last().unwrap()["status"].as_str()), (Some("deeper"), Some("done")), "{deeper:?}");
        tokio::time::sleep(Duration::from_secs(6)).await;
    }
    s.send(screen_deeper("What does this controller do?")).await;
    assert_eq!(screen_answer(&mut s).await.last().unwrap()["status"], "done", "past the session's cap of 1");
}

#[tokio::test(start_paused = true)]
async fn a_cancelled_go_deeper_bills_its_thinking_room_and_every_attempt_at_its_own_model() {
    // Sonnet thinks before its first word; cancelled meanwhile, its thinking room (2,048 tokens) is billed as output.
    let mut config = quiet_config();
    config.models.get_mut("claude-sonnet-5-5").unwrap().mock.first_token_ms = 4000;
    let h = harness(config);
    let mut s = h.connect(claims("s-cancel-thinking"));
    ready(&mut s).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    s.send(json!({"type": "go_deeper"})).await;
    let start = s.next().await;
    assert_eq!((start["kind"].as_str(), start["model"].as_str()), (Some("deeper"), Some("claude-sonnet-5-5")));
    tokio::time::sleep(Duration::from_secs(1)).await;
    s.send(json!({"type": "cancel", "suggestion_id": start["suggestion_id"]})).await;
    let end = s.until("suggestion_end").await.pop().unwrap();
    assert_eq!((end["status"].as_str(), end["usage"]["estimated"].as_bool()), (Some("cancelled"), Some(true)), "{end}");
    assert!(end["usage"]["output_tokens"].as_u64().unwrap() >= 2048, "{end}");
    assert!(end["usage"]["cost_usd"].as_f64().unwrap() >= 0.02048, "2,048 tokens at Sonnet's $10 a million: {end}");

    // Sonnet hands over to Opus mid-answer (the provider's server-side fallback) and the answer is cancelled before the
    // final counts: both attempts are billed, each at its own model, each with its thinking room (Opus reads the whole
    // context again, as uncached input).
    let h = harness(quiet_config());
    let mut s = h.connect(claims("s-cancel-handoff"));
    ready(&mut s).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    h.mock(ProviderKind::Anthropic).push(MockBehavior::HandoffThenStall(4, "claude-opus-5-5".into()));
    s.send(json!({"type": "go_deeper"})).await;
    let start = s.next().await;
    assert_eq!(start["model"], "claude-sonnet-5-5");
    tokio::time::sleep(Duration::from_secs(3)).await;
    s.send(json!({"type": "cancel", "suggestion_id": start["suggestion_id"]})).await;
    let end = s.until("suggestion_end").await.pop().unwrap();
    assert_eq!(end["status"], "cancelled", "{end}");
    assert!(end["usage"]["output_tokens"].as_u64().unwrap() >= 2 * 2048, "{end}");
    // Sonnet's thinking room at $10 a million and Opus's at $20, at least (Opus priced as Sonnet would be $0.041).
    assert!(end["usage"]["cost_usd"].as_f64().unwrap() >= 0.02048 + 0.04096, "{end}");
    let record = h
        .reports
        .reports()
        .into_iter()
        .find_map(|r| match r {
            Report::Usage(u) if u.suggestion_id == start["suggestion_id"].as_str().unwrap() => Some(u),
            _ => None,
        })
        .expect("its usage record");
    assert_eq!(record.cost_usd, end["usage"]["cost_usd"].as_f64().unwrap(), "the server is told the same");
}

#[tokio::test(start_paused = true)]
async fn go_deeper_pays_for_an_hour_of_cache_and_the_quick_answer_for_five_minutes() {
    let config = quiet_config();
    let price = |model: &str| config.models[model].price;
    let (haiku, sonnet) = (price("claude-haiku-5-5"), price("claude-sonnet-5-5"));
    let h = harness(config);
    let mut s = h.connect(claims("s-hour"));
    ready(&mut s).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    let quick = s.until("suggestion_end").await.pop().unwrap();
    s.send(json!({"type": "go_deeper"})).await;
    let deeper = s.until("suggestion_end").await.pop().unwrap();
    let paid = |end: &Value, price: assist_relay::config::Price, write: f64| {
        let count = |name: &str| end["usage"][name].as_u64().unwrap() as f64;
        (count("input_tokens") * price.input + count("cached_input_tokens") * price.cache_read + count("cache_write_tokens") * write + count("output_tokens") * price.output).ceil()
            / 1_000_000.0
    };
    assert_eq!(deeper["model"], "claude-sonnet-5-5");
    assert!(deeper["usage"]["cache_write_tokens"].as_u64().unwrap() > 0, "its first use writes the cache: {deeper}");
    assert_eq!(deeper["usage"]["cost_usd"].as_f64().unwrap(), paid(&deeper, sonnet, 2.0 * sonnet.input), "{deeper}");
    assert_eq!(quick["usage"]["cost_usd"].as_f64().unwrap(), paid(&quick, haiku, haiku.cache_write), "{quick}");
}

#[tokio::test(start_paused = true)]
async fn a_handed_over_answer_with_only_the_total_counts_is_billed_at_the_dearest_model_involved() {
    // Sonnet hands over to Opus and the answer completes with the whole answer's counts but not each attempt's: the
    // whole of it at Opus's price, never at Sonnet's.
    let config = quiet_config();
    let opus = config.models["claude-opus-5-5"].clone();
    let sonnet = config.models["claude-sonnet-5-5"].clone();
    let h = harness(config);
    let mut s = h.connect(claims("s-handoff-total"));
    ready(&mut s).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    h.mock(ProviderKind::Anthropic).push(MockBehavior::HandoffThenDone(4, "claude-opus-5-5".into()));
    s.send(json!({"type": "go_deeper"})).await;
    let start = s.next().await;
    assert_eq!(start["model"], "claude-sonnet-5-5");
    let end = s.until("suggestion_end").await.pop().unwrap();
    assert_eq!((end["status"].as_str(), end["usage"]["estimated"].as_bool()), (Some("done"), Some(false)), "{end}");
    let usage = assist_relay::provider::Usage {
        input_tokens: end["usage"]["input_tokens"].as_u64().unwrap() as u32,
        cached_input_tokens: end["usage"]["cached_input_tokens"].as_u64().unwrap() as u32,
        cache_write_tokens: end["usage"]["cache_write_tokens"].as_u64().unwrap() as u32,
        // Go deeper keeps its cache for an hour.
        cache_write_hour_tokens: end["usage"]["cache_write_tokens"].as_u64().unwrap() as u32,
        output_tokens: end["usage"]["output_tokens"].as_u64().unwrap() as u32,
    };
    assert!(cost_micros(&opus, &usage) > cost_micros(&sonnet, &usage), "Opus is the dearer one here");
    assert_eq!(end["usage"]["cost_usd"].as_f64().unwrap(), micros_to_usd(cost_micros(&opus, &usage)), "{end}");
}
