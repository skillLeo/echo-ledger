//! The call uses what Me prepared (pack 2.1, contract 1.9.0-t): Me's prepared answer the moment Them asks one of the
//! prepared questions, then the answer fitted to Them's words (it replaces the prepared one only within 1.5 s and while
//! Me is silent, otherwise it comes as better_ready); the client opening when the session starts; the interview's
//! introduction on help now before anyone spoke. All on the mocked models with tokio's paused clock.

mod common;

use std::time::Duration;

use assist_relay::config::RelayConfig;
use assist_relay::domain::ProviderKind;
use assist_relay::provider::{MockBehavior, Purpose};
use common::*;
use serde_json::{Value, json};

const INTRO_ANSWER: &str = "I'm Ayesha. For two years I've sold textiles to about 40 shops in Faisalabad.";
const ROUTE_ANSWER: &str = "About 40 shops on one route, visited every week.";

fn config() -> RelayConfig {
    // No facts call or summary in the middle of the sequences.
    let mut config = RelayConfig::built_in();
    config.background.facts_every_finals = u32::MAX;
    config.background.summary_every_secs = u64::MAX / 4;
    config
}

fn interview_prep() -> Value {
    json!({"type": "context_update", "brief": {"meeting_type": "interview", "title": "Sales Executive at Mehran Foods"},
        "documents": [{"id": "cv", "title": "CV", "text": "Ayesha Khan. Sales executive, 2 years at Qureshi Textiles."}],
        "prep": {"pack": "## Your preparation\nMeeting: job interview for Sales Executive at Mehran Foods",
            "questions": [
                {"q": "Tell me about yourself.", "answer": INTRO_ANSWER, "type": "intro"},
                {"q": "How big was your route?", "answer": ROUTE_ANSWER, "type": "duty"},
                {"q": "Have you used SAP?", "answer": "That's a bit outside this role, but here's how I'd approach it.", "type": "out_of_scope"}
            ],
            "intro": "I'm Ayesha, a sales executive with two years of route sales."}})
}

fn client_prep(opening: &str) -> Value {
    json!({"type": "context_update", "brief": {"meeting_type": "existing_client", "title": "Order portal weekly"},
        "prep": {"pack": "## Your preparation\nMeeting: a call about the order portal", "questions": [], "opening": opening}})
}

async fn started(s: &mut Driver) {
    assert_eq!(s.next().await["type"], "ready");
}

fn all_late(h: &Harness, wait: Duration) {
    for mock in h.mocks.values() {
        mock.push(MockBehavior::Late(wait));
    }
}

fn answer_requests(h: &Harness) -> usize {
    h.mocks.values().flat_map(|m| m.requests()).filter(|(_, purpose)| *purpose == Purpose::Answer).count()
}

#[tokio::test(start_paused = true)]
async fn a_prepared_question_shows_the_prepared_answer_before_any_model_word_then_the_fitted_one_replaces_it_within_1_5_s() {
    let h = harness(config());
    let mut s = h.connect(claims("s-prepared"));
    started(&mut s).await;
    s.send(interview_prep()).await;
    s.drain(Duration::from_millis(200)).await;

    s.send(final_turn("o-1", "other", "So, could you introduce yourself?")).await;
    // The prepared answer first, whole, with no model word before it.
    let start = s.next().await;
    assert_eq!((start["type"].as_str(), start["kind"].as_str(), start["draft"].as_bool(), start["model"].as_str()),
        (Some("suggestion_start"), Some("prepared"), Some(true), Some("prepared")), "{start}");
    assert_eq!(start["turn_id"], "o-1");
    let draft = start["suggestion_id"].as_str().unwrap().to_owned();
    let token = s.next().await;
    assert_eq!((token["type"].as_str(), token["text"].as_str()), (Some("token"), Some(INTRO_ANSWER)));
    let end = s.next().await;
    assert_eq!((end["type"].as_str(), end["status"].as_str(), end["usage"]["cost_usd"].as_f64()), (Some("suggestion_end"), Some("done"), Some(0.0)));

    // Then the answer fitted to Them's words, at the model's first word (0.35 s): it replaces the prepared one.
    let seen = s.until("suggestion_end").await;
    let fitted = of_type(&seen, "suggestion_start");
    assert_eq!(fitted.len(), 1, "{seen:?}");
    assert_eq!((fitted[0]["kind"].as_str(), fitted[0]["replaces"].as_str()), (Some("answer"), Some(draft.as_str())));
    assert!(of_type(&seen, "better_ready").is_empty());
    assert_eq!(answer_requests(&h), 1);
}

#[tokio::test(start_paused = true)]
async fn a_draft_on_the_card_longer_than_1_5_s_is_followed_by_better_ready_never_replaces() {
    let h = harness(config());
    let mut s = h.connect(claims("s-prepared-late"));
    started(&mut s).await;
    s.send(interview_prep()).await;
    s.drain(Duration::from_millis(200)).await;

    // Every model's first word after 2 s (the hedge too): the person may be reading the prepared answer by then.
    all_late(&h, Duration::from_secs(2));
    s.send(final_turn("o-1", "other", "How big was the route?")).await;
    let seen = s.until("better_ready").await;
    let starts = of_type(&seen, "suggestion_start");
    assert_eq!(starts.len(), 1, "only the prepared answer reached the card: {seen:?}");
    assert_eq!(starts[0]["kind"], "prepared");
    assert_eq!(text_of(&seen, starts[0]["suggestion_id"].as_str().unwrap()), ROUTE_ANSWER);
    let better = seen.last().unwrap();
    assert_eq!(better["for_suggestion"], starts[0]["suggestion_id"]);
    assert!(!better["text"].as_str().unwrap().is_empty());
    assert!(seen.iter().all(|m| m["replaces"].is_null()), "{seen:?}");
}

#[tokio::test(start_paused = true)]
async fn while_me_speaks_the_fitted_answer_comes_as_better_ready_even_within_1_5_s() {
    let h = harness(config());
    let mut s = h.connect(claims("s-prepared-speaking"));
    started(&mut s).await;
    s.send(interview_prep()).await;
    s.drain(Duration::from_millis(200)).await;

    s.send(json!({"type": "me_speaking", "on": true})).await;
    s.send(final_turn("o-1", "other", "Tell me about yourself.")).await;
    let seen = s.until("better_ready").await;
    assert_eq!(seen[0]["type"], "new_question", "announced beside the card while Me speaks");
    let starts = of_type(&seen, "suggestion_start");
    assert_eq!((starts.len(), starts[0]["kind"].as_str()), (1, Some("prepared")));
    assert!(seen.iter().all(|m| m["replaces"].is_null()));
}

#[tokio::test(start_paused = true)]
async fn a_question_that_matches_nothing_prepared_is_answered_as_before_and_a_prepared_one_starts_nothing_early() {
    let h = harness(config());
    let mut s = h.connect(claims("s-prepared-none"));
    started(&mut s).await;
    s.send(interview_prep()).await;
    s.drain(Duration::from_millis(200)).await;

    s.send(final_turn("o-1", "other", "What is your notice period?")).await;
    let seen = s.until("suggestion_end").await;
    let starts = of_type(&seen, "suggestion_start");
    assert_eq!((starts.len(), starts[0]["kind"].as_str(), starts[0]["draft"].as_bool()), (1, Some("answer"), Some(false)));

    // A partial of a prepared question waits for the end of the turn: no speculative start.
    s.send(partial("o-2", "And how big was your route?", 400)).await;
    assert!(s.drain(Duration::from_millis(900)).await.is_empty());
    s.send(final_turn("o-2", "other", "And how big was your route?")).await;
    assert_eq!(s.next().await["kind"], "prepared");
}

#[tokio::test(start_paused = true)]
async fn the_client_opening_arrives_with_the_session_once_with_no_model_call() {
    let h = harness(config());
    let mut s = h.connect(claims("s-opening"));
    started(&mut s).await;
    let opening = "Hi everyone, quick update on the order portal: login, the product list and payments are done.";
    s.send(client_prep(opening)).await;
    let start = s.next().await;
    assert_eq!((start["type"].as_str(), start["kind"].as_str(), start["draft"].as_bool()), (Some("suggestion_start"), Some("opening"), Some(false)));
    assert!(start["turn_id"].is_null() && start["replaces"].is_null());
    assert_eq!(s.next().await["text"], opening);
    assert_eq!(s.next().await["status"], "done");
    assert_eq!(answer_requests(&h), 0);

    // Shorter works on it like on any suggestion.
    s.send(json!({"type": "shorter"})).await;
    let shorter = s.until("suggestion_start").await.pop().unwrap();
    assert_eq!((shorter["kind"].as_str(), shorter["replaces"].as_str()), (Some("shorter"), start["suggestion_id"].as_str()));
    s.until("suggestion_end").await;

    // A later update and a reconnect never show it again.
    s.send(client_prep(opening)).await;
    let mut again = h.connect(claims("s-opening"));
    assert_eq!(again.next().await["resumed"], true);
    again.send(client_prep("Another opening.")).await;
    assert!(of_type(&again.drain(Duration::from_millis(500)).await, "suggestion_start").is_empty());
}

#[tokio::test(start_paused = true)]
async fn no_opening_in_an_interview_after_someone_spoke_or_for_an_older_app_without_a_preparation() {
    let h = harness(config());
    let mut interview = h.connect(claims("s-no-opening-1"));
    started(&mut interview).await;
    let mut prep = client_prep("Hi everyone.");
    prep["brief"]["meeting_type"] = json!("interview");
    interview.send(prep).await;
    assert!(interview.drain(Duration::from_millis(300)).await.is_empty());

    let mut late = h.connect(claims("s-no-opening-2"));
    started(&mut late).await;
    late.send(final_turn("o-1", "other", "Okay, shall we start?")).await;
    late.drain(Duration::from_secs(3)).await;
    late.send(client_prep("Hi everyone.")).await;
    assert!(of_type(&late.drain(Duration::from_millis(300)).await, "suggestion_start").is_empty());

    // An older app sends the brief under `prep`, as it always did: nothing new happens.
    let mut old = h.connect(claims("s-no-opening-3"));
    started(&mut old).await;
    old.send(json!({"type": "context_update", "prep": {"meeting_type": "existing_client", "title": "Weekly"}})).await;
    assert!(old.drain(Duration::from_millis(300)).await.is_empty());
    old.send(final_turn("o-1", "other", "Can we demo payments today?")).await;
    let seen = old.until("suggestion_end").await;
    assert_eq!(of_type(&seen, "suggestion_start")[0]["kind"], "answer");
}

#[tokio::test(start_paused = true)]
async fn help_now_before_anyone_speaks_in_an_interview_shows_the_prepared_introduction() {
    let h = harness(config());
    let mut s = h.connect(claims("s-intro"));
    started(&mut s).await;
    s.send(interview_prep()).await;
    s.drain(Duration::from_millis(200)).await;

    s.send(json!({"type": "help_now"})).await;
    let start = s.next().await;
    assert_eq!((start["kind"].as_str(), start["model"].as_str(), start["draft"].as_bool()), (Some("prepared"), Some("prepared"), Some(false)));
    assert_eq!(s.next().await["text"], "I'm Ayesha, a sales executive with two years of route sales.");
    assert_eq!(s.next().await["type"], "suggestion_end");
    assert_eq!(h.mocks.values().flat_map(|m| m.requests()).filter(|(_, p)| *p == Purpose::HelpNow).count(), 0);

    // Once Them spoke, help now asks the model as before.
    s.send(final_turn("o-1", "other", "Okay, let's begin.")).await;
    s.drain(Duration::from_secs(2)).await;
    s.send(json!({"type": "help_now"})).await;
    let seen = s.until("suggestion_end").await;
    assert_eq!(of_type(&seen, "suggestion_start")[0]["kind"], "help_now");
}

#[tokio::test(start_paused = true)]
async fn quick_answers_read_the_preparation_and_go_deeper_reads_the_documents() {
    let h = harness(config());
    let mut s = h.connect(claims("s-prep-reader"));
    started(&mut s).await;
    s.send(interview_prep()).await;
    s.drain(Duration::from_millis(200)).await;
    s.send(final_turn("o-1", "other", "What is your notice period?")).await;
    s.until("suggestion_end").await;
    s.send(json!({"type": "go_deeper"})).await;
    s.until("suggestion_end").await;

    let anthropic = h.mock(ProviderKind::Anthropic);
    let pairs: Vec<(Purpose, String)> = anthropic.requests().into_iter().map(|(_, p)| p).zip(anthropic.contexts()).collect();
    let answer = &pairs.iter().find(|(p, _)| *p == Purpose::Answer).unwrap().1;
    let deeper = &pairs.iter().find(|(p, _)| *p == Purpose::Deeper).unwrap().1;
    assert!(answer.contains("Meeting: job interview for Sales Executive") && !answer.contains("2 years at Qureshi Textiles"));
    assert!(deeper.contains("Meeting: job interview for Sales Executive") && deeper.contains("2 years at Qureshi Textiles"));
}

#[tokio::test(start_paused = true)]
async fn a_cancel_keeps_the_prepared_answer_and_drops_the_fitted_one() {
    let h = harness(config());
    let mut s = h.connect(claims("s-prepared-cancel"));
    started(&mut s).await;
    s.send(interview_prep()).await;
    s.drain(Duration::from_millis(200)).await;
    s.send(final_turn("o-1", "other", "Tell me about yourself.")).await;
    let draft = s.until("suggestion_end").await;
    assert_eq!(draft[0]["kind"], "prepared");
    s.send(json!({"type": "cancel"})).await;
    let after = s.drain(Duration::from_secs(3)).await;
    assert!(of_type(&after, "suggestion_start").is_empty() && of_type(&after, "better_ready").is_empty(), "{after:?}");
}

#[tokio::test(start_paused = true)]
async fn the_opening_and_the_introduction_never_come_again_after_the_session_ended_and_a_reconnect() {
    let h = harness(config());
    let token = claims("s-opening-ledger");
    let mut s = h.connect(token.clone());
    started(&mut s).await;
    s.send(client_prep("Hi everyone, quick update.")).await;
    assert_eq!(s.next().await["kind"], "opening");
    drop(s);
    // Past the 120 s resume grace: a new session on the same ledger.
    tokio::time::sleep(Duration::from_secs(300)).await;
    let mut again = h.connect(token);
    assert_eq!(again.next().await["resumed"], false, "a new session");
    again.send(client_prep("Hi everyone, quick update.")).await;
    assert!(of_type(&again.drain(Duration::from_millis(500)).await, "suggestion_start").is_empty());

    // The introduction: the other side spoke before the session ended, so help now asks the model after it.
    let token = claims("s-intro-ledger");
    let mut s = h.connect(token.clone());
    started(&mut s).await;
    s.send(interview_prep()).await;
    s.drain(Duration::from_millis(200)).await;
    s.send(final_turn("o-1", "other", "Okay, let's begin.")).await;
    s.drain(Duration::from_secs(2)).await;
    drop(s);
    tokio::time::sleep(Duration::from_secs(300)).await;
    let mut again = h.connect(token);
    started(&mut again).await;
    again.send(interview_prep()).await;
    again.drain(Duration::from_millis(200)).await;
    again.send(json!({"type": "help_now"})).await;
    let seen = again.until("suggestion_start").await;
    assert_eq!(seen.last().unwrap()["kind"], "help_now");
}

#[tokio::test(start_paused = true)]
async fn near_misses_show_no_prepared_answer() {
    let h = harness(config());
    let mut s = h.connect(claims("s-near-miss"));
    started(&mut s).await;
    s.send(interview_prep()).await;
    s.drain(Duration::from_millis(200)).await;
    for (turn, asked) in [("o-1", "Describe yourself in one word?"), ("o-2", "Is the salary negotiable?"), ("o-3", "What went wrong on your route?")] {
        s.send(final_turn(turn, "other", asked)).await;
        let seen = s.drain(Duration::from_secs(2)).await;
        assert!(of_type(&seen, "suggestion_start").iter().all(|m| m["kind"] != "prepared"), "{asked}: {seen:?}");
    }
}
