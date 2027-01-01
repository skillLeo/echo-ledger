//! No answer without a word, and none that breaks off and looks finished: a model that thinks until its output limit (it
//! may, though thinking is off), one that is cut in the middle of a sentence, and a second model that has no word either.
//! The first tests read the providers' own streams (SSE fixtures on 127.0.0.1), the others run on the mocked models.

mod common;

use std::collections::BTreeMap;
use std::sync::Arc;
use std::time::Duration;

use assist_relay::config::RelayConfig;
use assist_relay::domain::{Mode, ProviderKind};
use assist_relay::internal::{ProviderKeys, Report, UsageRecord};
use assist_relay::provider::{MockBehavior, Providers, Purpose, Retry};
use common::mock_http::{ANTHROPIC, GROQ, MockHttp, Reply};
use common::*;
use serde_json::{Value, json};

const QUESTION: &str = "What is your notice period?";

/// A Fast session on the live clients: Haiku at Anthropic, then gpt-oss at Groq, both played by `server`.
async fn live_session(server: &MockHttp, session: &str) -> (Harness, Driver) {
    let keys = Arc::new(ProviderKeys::default());
    keys.replace(BTreeMap::from([(ProviderKind::Anthropic, "test-anthropic-key".to_owned()), (ProviderKind::Groq, "test-groq-key".to_owned())]));
    let h = harness_on(RelayConfig::built_in(), Providers::live(keys, &server.endpoints(), Retry::default()));
    let mut fast = claims(session);
    fast.modes = vec![Mode::Fast];
    let mut s = h.connect(fast);
    assert_eq!(s.next().await["type"], "ready");
    s.send(json!({"type": "context_update", "settings": {"mode": "fast"}})).await;
    s.drain(Duration::from_millis(50)).await;
    (h, s)
}

/// What the server was told of a suggestion, for its bill.
fn bills(h: &Harness, id: &str) -> Vec<UsageRecord> {
    let usage = |r| match r {
        Report::Usage(u) if u.suggestion_id == id => Some(u),
        _ => None,
    };
    h.reports.reports().into_iter().filter_map(usage).collect()
}

/// The words the server was told that the card showed.
fn shown_texts(h: &Harness) -> Vec<String> {
    let text = |r| match r {
        Report::Suggestion(s) => Some(s.text),
        _ => None,
    };
    h.reports.reports().into_iter().filter_map(text).collect()
}

/// Every message that ends a suggestion, by its type.
fn ends(seen: &[Value]) -> Vec<&str> {
    seen.iter().filter_map(|m| m["type"].as_str()).filter(|t| ["suggestion_end", "skip", "error"].contains(t)).collect()
}

#[tokio::test]
async fn a_model_that_only_thinks_gave_no_answer_so_the_second_one_answers_and_the_first_costs_nothing() {
    let server = MockHttp::start().await;
    server.push(ANTHROPIC, Reply::sse("anthropic_only_thinking.sse"));
    server.push(GROQ, Reply::sse("groq_answer.sse"));
    let (h, mut s) = live_session(&server, "s-only-thinking").await;
    let before = h.state.registry.spent("s-only-thinking");
    s.send(final_turn("o-1", "other", QUESTION)).await;
    let seen = s.until("suggestion_end").await;
    let end = seen.last().unwrap();
    let id = end["suggestion_id"].as_str().unwrap();
    assert_eq!(text_of(&seen, id), "One month, from Groq.", "{seen:?}");
    assert_eq!((end["status"].as_str(), end["model"].as_str()), (Some("done"), Some("openai/gpt-oss-120b")));
    assert_eq!(of_type(&seen, "suggestion_start").len(), 1, "nothing was on the card, so nothing is replaced");
    assert!(s.drain(Duration::from_millis(200)).await.is_empty(), "one end and no more");
    // 364 new and 1536 cached tokens in and 12 out at Groq's price: the answer the person got, and only that one.
    let bill = bills(&h, id);
    assert_eq!(bill.len(), 1, "one bill");
    assert_eq!((bill[0].tokens.input, bill[0].tokens.cached, bill[0].tokens.output, bill[0].estimated), (364, 1536, 12, false), "{bill:?}");
    assert_eq!(h.state.registry.spent("s-only-thinking") - before, (bill[0].cost_usd * 1_000_000.0).round() as u64, "his budget agrees with his bill");
}

#[tokio::test]
async fn when_no_model_has_a_word_the_app_hears_what_it_hears_of_a_failed_answer_and_nothing_is_paid() {
    let server = MockHttp::start().await;
    server.push(ANTHROPIC, Reply::sse("anthropic_only_thinking.sse"));
    server.push(GROQ, Reply::sse("groq_only_reasoning.sse"));
    let (h, mut s) = live_session(&server, "s-no-word").await;
    let before = h.state.registry.spent("s-no-word");
    s.send(final_turn("o-1", "other", QUESTION)).await;
    let mut seen = s.drain(Duration::from_millis(1000)).await;
    assert_eq!(ends(&seen), ["error"], "never done: {seen:?}");
    let error = seen.pop().unwrap();
    assert_eq!((error["code"].as_str(), error["retry"].as_bool(), error["fatal"].as_bool()), (Some("provider_unavailable"), Some(true), Some(false)));
    assert_eq!(error["message"], "The model is not available right now. Try again in a moment.");
    assert_eq!(error["suggestion_id"], seen[0]["suggestion_id"], "it ends the suggestion that was begun");
    assert_eq!((server.requests(ANTHROPIC).len(), server.requests(GROQ).len()), (1, 1), "each model once");
    let bill = bills(&h, error["suggestion_id"].as_str().unwrap());
    assert_eq!(bill.len(), 1, "one bill");
    assert_eq!((bill[0].outcome, bill[0].cost_usd, bill[0].tokens.output), ("error", 0.0, 0), "{bill:?}");
    assert_eq!(h.state.registry.spent("s-no-word"), before, "his budget is as before");
    assert!(shown_texts(&h).is_empty(), "no empty text goes to the server");
}

#[tokio::test]
async fn words_cut_at_the_limit_stay_on_the_card_and_never_look_finished() {
    let server = MockHttp::start().await;
    server.push(ANTHROPIC, Reply::sse("anthropic_max_tokens.sse"));
    let (h, mut s) = live_session(&server, "s-cut").await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    let seen = s.until("suggestion_end").await;
    let end = seen.last().unwrap();
    assert_eq!(text_of(&seen, end["suggestion_id"].as_str().unwrap()), "One month, and…", "{seen:?}");
    assert_eq!((end["status"].as_str(), end["text"].as_str()), (Some("done"), Some("One month, and…")), "what Copy copies says it too");
    assert_eq!(shown_texts(&h), ["One month, and…"]);
    assert!(server.requests(GROQ).is_empty(), "the words on the card are not taken away from the person who reads them");
}

#[tokio::test]
async fn a_second_model_that_is_cut_never_looks_finished_either() {
    let server = MockHttp::start().await;
    server.push(ANTHROPIC, Reply::sse("anthropic_only_thinking.sse"));
    server.push(GROQ, Reply::sse("groq_cut.sse"));
    let (_h, mut s) = live_session(&server, "s-cut-second").await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    let seen = s.until("suggestion_end").await;
    let end = seen.last().unwrap();
    assert_eq!(text_of(&seen, end["suggestion_id"].as_str().unwrap()), "One month, and…", "{seen:?}");
    assert_eq!(end["model"], "openai/gpt-oss-120b");
}

#[tokio::test]
async fn a_first_model_that_ends_without_a_word_while_the_second_is_asked_costs_nothing() {
    let server = MockHttp::start().await;
    // It thinks for 1.6 s; the second model is asked after 1.2 s and speaks at 1.9 s.
    server.push(ANTHROPIC, Reply::Sse { fixture: "anthropic_only_thinking.sse", first: Duration::from_millis(100), gap: Duration::from_millis(250), cut_after: None });
    server.push(GROQ, Reply::Sse { fixture: "groq_answer.sse", first: Duration::from_millis(700), gap: Duration::from_millis(5), cut_after: None });
    let (h, mut s) = live_session(&server, "s-race-first").await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    let seen = s.until("suggestion_end").await;
    let end = seen.last().unwrap();
    assert_eq!((end["status"].as_str(), end["text"].as_str()), (Some("done"), Some("One month, from Groq.")), "{seen:?}");
    assert_eq!(server.requests(GROQ).len(), 1, "the one that is asked already answers");
    let bill = bills(&h, end["suggestion_id"].as_str().unwrap());
    assert_eq!((bill.len(), bill[0].tokens.input, bill[0].tokens.cached, bill[0].tokens.output), (1, 364, 1536, 12), "{bill:?}");
}

#[tokio::test]
async fn a_second_model_that_ends_without_a_word_leaves_the_first_alone_and_costs_nothing() {
    let server = MockHttp::start().await;
    server.push(ANTHROPIC, Reply::Sse { fixture: "anthropic_answer.sse", first: Duration::from_millis(1900), gap: Duration::from_millis(5), cut_after: None });
    server.push(GROQ, Reply::sse("groq_only_reasoning.sse"));
    let (h, mut s) = live_session(&server, "s-race-second").await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    let end = s.until("suggestion_end").await.pop().unwrap();
    assert_eq!((end["status"].as_str(), end["model"].as_str()), (Some("done"), Some("claude-haiku-5-5")), "{end}");
    let bill = bills(&h, end["suggestion_id"].as_str().unwrap());
    assert_eq!((bill.len(), bill[0].tokens.input, bill[0].tokens.cached, bill[0].tokens.output), (1, 42, 1830, 17), "{bill:?}");
}

/// The mocked models, with no calls of the relay's own in between.
fn quiet() -> RelayConfig {
    let mut config = RelayConfig::built_in();
    config.background.facts_every_finals = u32::MAX;
    config.background.summary_every_secs = u64::MAX / 4;
    config
}

/// The model ends its answer without a word.
fn no_word() -> MockBehavior {
    MockBehavior::Reply(String::new())
}

async fn mocked(h: &Harness, session: &str) -> Driver {
    let mut s = h.connect(claims(session));
    assert_eq!(s.next().await["type"], "ready");
    s.drain(Duration::from_millis(200)).await;
    s
}

#[tokio::test(start_paused = true)]
async fn help_me_now_and_every_rewrite_get_their_words_from_the_second_model_too() {
    let h = harness(quiet());
    let mut s = mocked(&h, "s-presses").await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    let presses = ["help_now", "shorter", "detailed", "regenerate", "formal", "humanize", "simpler", "translate"];
    for press in presses {
        tokio::time::sleep(Duration::from_millis(1600)).await;
        h.mock(ProviderKind::Anthropic).push(no_word());
        s.send(json!({"type": press, "language": "urdu"})).await;
        let seen = s.until("suggestion_end").await;
        let end = seen.last().unwrap();
        assert_eq!((end["status"].as_str(), end["model"].as_str()), (Some("done"), Some("openai/gpt-oss-120b")), "{press}: {seen:?}");
        assert!(!text_of(&seen, end["suggestion_id"].as_str().unwrap()).is_empty(), "{press}: {seen:?}");
    }
    assert_eq!(h.mock(ProviderKind::Groq).requests().len(), presses.len());
}

#[tokio::test(start_paused = true)]
async fn a_go_deeper_without_a_word_is_told_as_a_failed_one_and_uses_up_nothing() {
    let h = harness(quiet());
    let mut s = mocked(&h, "s-deeper").await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    h.mock(ProviderKind::Anthropic).push(no_word());
    s.send(json!({"type": "go_deeper"})).await;
    let seen = s.drain(Duration::from_secs(3)).await;
    assert_eq!(ends(&seen), ["error"], "{seen:?}");
    let error = of_type(&seen, "error")[0];
    assert_eq!((error["code"].as_str(), error["retry"].as_bool()), (Some("provider_unavailable"), Some(true)));
    let bill = bills(&h, error["suggestion_id"].as_str().unwrap());
    assert_eq!((bill.len(), bill[0].cost_usd, bill[0].deeper_units), (1, 0.0, 0.0), "no money and no Go deeper of the month: {bill:?}");

    // Code that is cut can look whole: it says that it is not.
    tokio::time::sleep(Duration::from_secs(6)).await;
    h.mock(ProviderKind::Anthropic).push(MockBehavior::CutOff("It runs every night.\nCode:\nrun();".into()));
    s.send(json!({"type": "go_deeper"})).await;
    let end = s.until("suggestion_end").await.pop().unwrap();
    assert_eq!((end["text"].as_str(), end["code"].as_str()), (Some("It runs every night."), Some("run();…")), "{end}");
}

#[tokio::test(start_paused = true)]
async fn a_better_second_answer_comes_whole_or_not_at_all() {
    let hard = "Can you walk me through how you would design the sync for an app that often works offline?";
    for (session, second) in [("s-better-cut", MockBehavior::CutOff("I would keep every change on the phone first, and".into())), ("s-better-none", no_word())] {
        let mut config = quiet();
        config.upgrade.automatic = true;
        let h = harness(config);
        let mut s = mocked(&h, session).await;
        h.mock(ProviderKind::Anthropic).push(MockBehavior::Reply("I save changes on the phone first.".into()));
        h.mock(ProviderKind::Anthropic).push(second);
        s.send(final_turn("o-1", "other", hard)).await;
        let seen = s.drain(Duration::from_secs(5)).await;
        assert_eq!(ends(&seen), ["suggestion_end"], "{session}: {seen:?}");
        assert_eq!(h.mock(ProviderKind::Anthropic).requests().iter().filter(|(m, _)| m == "claude-sonnet-5-5").count(), 1, "the second answer was asked for");
        assert!(of_type(&seen, "better_ready").is_empty(), "the card's whole answer stays: {seen:?}");
        assert_eq!(shown_texts(&h), ["I save changes on the phone first."]);
        let paid = |r| matches!(r, Report::Usage(u) if u.trigger == "upgrade" && u.cost_usd > 0.0);
        assert_eq!(h.reports.reports().into_iter().any(paid), session == "s-better-cut", "without a word it costs nothing");
    }
}

/// A question that Me has prepared an answer for.
const PREPARED: &str = "About 40 shops on one route, visited every week.";

async fn with_preparation(h: &Harness, session: &str) -> Driver {
    let mut s = mocked(h, session).await;
    s.send(json!({"type": "context_update", "brief": {"meeting_type": "interview"},
        "prep": {"pack": "## Your preparation", "questions": [{"q": "How big was your route?", "answer": PREPARED}]}}))
        .await;
    s.drain(Duration::from_millis(200)).await;
    s
}

#[tokio::test(start_paused = true)]
async fn a_prepared_answer_is_replaced_by_words_or_stays() {
    // The first model has no word: the second one fits the answer to the question.
    let h = harness(quiet());
    let mut s = with_preparation(&h, "s-fitted").await;
    h.mock(ProviderKind::Anthropic).push(no_word());
    s.send(final_turn("o-1", "other", "How big was the route?")).await;
    let seen = s.drain(Duration::from_secs(3)).await;
    assert_eq!(ends(&seen), ["suggestion_end", "suggestion_end"], "{seen:?}");
    assert_eq!(seen.last().unwrap()["model"], "openai/gpt-oss-120b", "{seen:?}");

    // Neither has one: the prepared answer stays, and nothing is said about it.
    let h = harness(quiet());
    let mut s = with_preparation(&h, "s-not-fitted").await;
    h.mock(ProviderKind::Anthropic).push(no_word());
    h.mock(ProviderKind::Groq).push(no_word());
    s.send(final_turn("o-1", "other", "How big was the route?")).await;
    let seen = s.drain(Duration::from_secs(3)).await;
    assert_eq!(ends(&seen), ["suggestion_end"], "{seen:?}");
    assert_eq!(text_of(&seen, seen[0]["suggestion_id"].as_str().unwrap()), PREPARED);

    // While Me speaks it would be offered beside the prepared one: not with words that break off.
    let h = harness(quiet());
    let mut s = with_preparation(&h, "s-fitted-cut").await;
    h.mock(ProviderKind::Anthropic).push(MockBehavior::CutOff("It was about 40 shops, and every".into()));
    s.send(json!({"type": "me_speaking", "on": true})).await;
    s.send(final_turn("o-1", "other", "How big was the route?")).await;
    let seen = s.drain(Duration::from_secs(3)).await;
    assert!(of_type(&seen, "better_ready").is_empty(), "{seen:?}");
}

#[tokio::test(start_paused = true)]
async fn when_the_answer_on_the_card_broke_while_i_speak_even_words_that_break_off_are_offered_and_say_so() {
    let h = harness(quiet());
    let mut s = mocked(&h, "s-speaking").await;
    s.send(json!({"type": "me_speaking", "on": true})).await;
    h.mock(ProviderKind::Anthropic).push(MockBehavior::Break(3));
    h.mock(ProviderKind::Groq).push(MockBehavior::CutOff("One month, and".into()));
    s.send(final_turn("o-1", "other", QUESTION)).await;
    let better = s.until("better_ready").await.pop().unwrap();
    assert_eq!(better["text"], "One month, and…");
}

fn practising(session: &str) -> assist_relay::auth::Claims {
    let mut claims = claims(session);
    claims.practice = true;
    claims.modes = vec![Mode::Fast];
    claims
}

#[tokio::test(start_paused = true)]
async fn practice_asks_a_whole_question_and_gives_whole_feedback_or_says_that_it_could_not() {
    let h = harness(quiet());
    let mut s = h.connect(practising("s-practice"));
    assert_eq!(s.next().await["type"], "ready");
    s.send(json!({"type": "context_update", "settings": {"assist": "paused"}})).await;
    s.drain(Duration::from_millis(200)).await;
    let groq_answered = |h: &Harness, purpose| h.mock(ProviderKind::Groq).requests().iter().filter(|(_, p)| *p == purpose).count();
    for (n, first) in [no_word(), MockBehavior::CutOff("Tell me about a project where you".into())].into_iter().enumerate() {
        h.mock(ProviderKind::Anthropic).push(first);
        s.send(json!({"type": "practice_next"})).await;
        let question = s.until("practice_question").await.pop().unwrap();
        assert!(question["text"].as_str().unwrap().ends_with('?'), "{question}");
        assert_eq!(groq_answered(&h, Purpose::PracticeQuestion), n + 1, "the second model wrote it");
        s.drain(Duration::from_millis(200)).await;
    }
    s.send(final_turn("m-1", "me", "I led the payments work for two years.")).await;
    for (press, answer, purpose) in [("practice_answered", "practice_feedback", Purpose::PracticeFeedback), ("practice_in_english", "practice_english", Purpose::PracticeEnglish)] {
        h.mock(ProviderKind::Anthropic).push(no_word());
        s.send(json!({"type": press})).await;
        s.until(answer).await;
        assert_eq!(groq_answered(&h, purpose), 1, "{press}");
    }
    // Neither model has a word: the same message as for any failure, he may ask again, and it costs nothing.
    let before = h.state.registry.spent("s-practice");
    h.mock(ProviderKind::Anthropic).push(no_word());
    h.mock(ProviderKind::Groq).push(no_word());
    s.send(json!({"type": "practice_next"})).await;
    let error = s.until("error").await.pop().unwrap();
    assert_eq!((error["code"].as_str(), error["retry"].as_bool()), (Some("provider_unavailable"), Some(true)), "{error}");
    assert_eq!(h.state.registry.spent("s-practice"), before);
}

#[tokio::test(start_paused = true)]
async fn a_typed_question_gets_words_or_the_message_of_a_failed_answer() {
    let typed = || json!({"type": "screen_help", "question": "What did we agree about the price?", "intent": "explain", "trigger": "tap"});
    let h = harness(quiet());
    let mut s = mocked(&h, "s-typed").await;
    // Sonnet has no word: Haiku answers, and only Haiku is paid.
    h.mock(ProviderKind::Anthropic).push(no_word());
    s.send(typed()).await;
    let seen = s.until("suggestion_end").await;
    let end = seen.last().unwrap();
    assert_eq!((end["status"].as_str(), end["model"].as_str()), (Some("done"), Some("claude-haiku-5-5")), "{seen:?}");
    assert!(!of_type(&seen, "screen_answer")[0]["say"].as_str().unwrap().is_empty());
    assert_eq!(bills(&h, end["suggestion_id"].as_str().unwrap())[0].tokens.output, end["usage"]["output_tokens"].as_u64().unwrap() as u32);
    assert_eq!(end["usage"]["estimated"], false, "one model on the bill: {end}");

    // Cut in the middle of a sentence: the flag that the card knows, and the words themselves say so.
    tokio::time::sleep(Duration::from_secs(2)).await;
    h.mock(ProviderKind::Anthropic).push(MockBehavior::CutOff("SAY: We agreed on 4,500 dollars, and".into()));
    s.send(typed()).await;
    let seen = s.until("suggestion_end").await;
    let answer = of_type(&seen, "screen_answer")[0];
    assert_eq!((answer["say"].as_str(), answer["truncated"].as_bool()), (Some("We agreed on 4,500 dollars, and…"), Some(true)), "{answer}");

    // On Light there is no second model for it.
    let h = harness(quiet());
    let mut light = claims("s-typed-light");
    light.plan = assist_relay::domain::Plan::Free;
    light.modes = vec![Mode::Fast];
    light.models = vec!["claude-haiku-5-5".into(), "openai/gpt-oss-120b".into()];
    let mut s = h.connect(light);
    assert_eq!(s.next().await["type"], "ready");
    s.drain(Duration::from_millis(200)).await;
    let before = h.state.registry.spent("s-typed-light");
    h.mock(ProviderKind::Anthropic).push(no_word());
    s.send(typed()).await;
    let seen = s.drain(Duration::from_secs(3)).await;
    assert_eq!(ends(&seen), ["error"], "{seen:?}");
    let error = of_type(&seen, "error")[0];
    assert_eq!((error["code"].as_str(), error["retry"].as_bool()), (Some("provider_unavailable"), Some(true)));
    assert_eq!(h.state.registry.spent("s-typed-light"), before, "it costs nothing");
    assert_eq!(bills(&h, error["suggestion_id"].as_str().unwrap())[0].cost_usd, 0.0);
}

#[tokio::test(start_paused = true)]
async fn minutes_in_which_no_model_has_a_word_are_not_charged() {
    let h = harness(quiet());
    let mut s = mocked(&h, "s-minutes").await;
    for (turn, question) in [("o-1", QUESTION), ("o-2", "And when could you start?")] {
        h.mock(ProviderKind::Anthropic).push(no_word());
        h.mock(ProviderKind::Groq).push(no_word());
        s.send(final_turn(turn, "other", question)).await;
        s.until("error").await;
    }
    tokio::time::sleep(Duration::from_secs(50)).await;
    s.send(final_turn("o-3", "other", "Do you know Kotlin?")).await;
    s.until("suggestion_end").await;
    let seconds = h.reports.reports().into_iter().find_map(|r| match r {
        Report::Uncharged(time) => Some(time.seconds),
        _ => None,
    });
    assert!(seconds.is_some_and(|seconds| (50..54).contains(&seconds)), "{seconds:?}");
}

#[tokio::test]
async fn a_model_that_is_seen_thinking_gets_its_time_when_the_second_one_has_no_answer() {
    let server = MockHttp::start().await;
    // Thinking from the first moment, words after 3 s: later than the 2.5 s that a silent model gets.
    server.push(ANTHROPIC, Reply::sse("anthropic_thinking_then_words.sse"));
    for _ in 0..3 {
        server.push(GROQ, Reply::Status { code: 429, retry_after: None });
    }
    let (h, mut s) = live_session(&server, "s-thinks-first").await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    let mut seen = s.drain(Duration::from_millis(3600)).await;
    assert_eq!(ends(&seen), ["suggestion_end"], "{seen:?}");
    let end = seen.pop().unwrap();
    assert_eq!((end["text"].as_str(), end["model"].as_str()), (Some("One month, and I can start in March."), Some("claude-haiku-5-5")));
    let bill = bills(&h, end["suggestion_id"].as_str().unwrap());
    assert_eq!((bill.len(), bill[0].tokens.output), (1, 359), "its thinking is part of the answer that he got: {bill:?}");
}

/// What a fast answer may cost at its longest is held back from the budget, its room to think too.
#[tokio::test(start_paused = true)]
async fn the_room_to_think_is_in_the_request_of_a_model_that_may_think_and_in_the_budget() {
    // Output at 100 US dollars a million, input free. An answer of 120 tokens costs 1.2 cents a model at most, one of 1120
    // tokens 11.2 cents, and both models can bill: 22.4 cents.
    let started = |cents_left: u64, room: u32| async move {
        let mut config = quiet();
        for spec in config.models.values_mut() {
            (spec.price.input, spec.price.cache_read, spec.price.cache_write, spec.price.output) = (0.0, 0.0, 0.0, 100.0);
            spec.long_context = None;
        }
        config.answers.room = room;
        let h = harness(config);
        let mut token = claims("s-room");
        token.modes = vec![Mode::Fast];
        token.budget.cents_left = cents_left;
        let mut s = h.connect(token);
        s.drain(Duration::from_millis(200)).await;
        s.send(final_turn("o-1", "other", QUESTION)).await;
        s.drain(Duration::from_secs(3)).await;
        h.mock(ProviderKind::Anthropic).outputs()
    };
    assert_eq!(started(3, 0).await, [120]);
    assert_eq!(started(22, 1000).await, [0u32; 0], "the room does not fit into 22 cents, so nothing is asked");
    assert_eq!(started(23, 1000).await, [1120]);

    // Practice and the relay's own calls think with the same model. Sonnet without thinking needs no room.
    let config = RelayConfig::built_in();
    let room = |model: &str| config.room(config.model(model).unwrap());
    assert_eq!(["claude-haiku-5-5", "openai/gpt-oss-120b", "claude-opus-5-5", "claude-sonnet-5-5"].map(room), [1000, 1000, 1000, 0]);
    let h = harness(quiet());
    let mut s = h.connect(practising("s-room-practice"));
    assert_eq!(s.next().await["type"], "ready");
    s.send(json!({"type": "context_update", "settings": {"assist": "paused"}})).await;
    s.send(json!({"type": "practice_next"})).await;
    s.until("practice_question").await;
    assert_eq!(h.mock(ProviderKind::Anthropic).outputs().last(), Some(&1120));
}
