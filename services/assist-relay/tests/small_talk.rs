//! Small talk and repeats (contract 1.9.0-t): "Can you hear me?" and "Can you see my screen?" get an instant reply with
//! no model call; "hello", "one second" and the like start nothing; and a question said again within a short window
//! doesn't make a second answer.

mod common;

use std::time::Duration;

use assist_relay::config::RelayConfig;
use assist_relay::provider::Purpose;
use common::*;
use serde_json::json;

/// The answers asked of a model (the facts ledger's background calls left out).
fn answers_asked(h: &Harness) -> usize {
    h.mocks.values().flat_map(|mock| mock.requests()).filter(|(_, purpose)| *purpose == Purpose::Answer).count()
}

#[tokio::test(start_paused = true)]
async fn can_you_hear_me_gets_an_instant_reply_without_a_model() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-hear"));
    assert_eq!(s.next().await["type"], "ready");
    for (turn, said, reply) in [
        ("o-1", "Hello, can you hear me?", "Yes, I can hear you clearly."),
        ("o-2", "Can you see my screen?", "Yes, I can see it."),
    ] {
        // The partial of a tech check starts nothing early: the final answers at once.
        s.send(partial(turn, said, 400)).await;
        s.send(final_turn(turn, "other", said)).await;
        let seen = s.until("suggestion_end").await;
        let start = &seen[0];
        assert_eq!((start["type"].as_str(), start["kind"].as_str(), start["model"].as_str()), (Some("suggestion_start"), Some("answer"), Some("instant")), "{seen:?}");
        assert_eq!(start["turn_id"], turn);
        let id = start["suggestion_id"].as_str().unwrap();
        assert_eq!(text_of(&seen, id), reply);
        let end = seen.last().unwrap();
        assert_eq!((end["status"].as_str(), end["text"].as_str()), (Some("done"), Some(reply)));
        assert_eq!(end["usage"]["cost_usd"], 0.0);
    }
    assert_eq!(answers_asked(&h), 0, "no model was asked");
}

#[tokio::test(start_paused = true)]
async fn the_instant_reply_follows_the_answer_language() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-hear-roman"));
    assert_eq!(s.next().await["type"], "ready");
    s.send(json!({"type": "context_update", "settings": {"answer_language": "roman_urdu"}})).await;
    s.send(final_turn("o-1", "other", "Kya meri awaz aa rahi hai?")).await;
    let seen = s.until("suggestion_end").await;
    let id = seen.iter().find(|m| m["type"] == "suggestion_start").unwrap()["suggestion_id"].as_str().unwrap().to_owned();
    assert_eq!(text_of(&seen, &id), "Ji haan, aawaz bilkul saaf aa rahi hai.");
}

#[tokio::test(start_paused = true)]
async fn greetings_and_one_second_start_nothing() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-small-talk"));
    assert_eq!(s.next().await["type"], "ready");
    for (i, said) in ["Hello?", "Hi everyone", "One second.", "Just a moment please", "Give me a sec", "Let me share my screen.", "Assalam o alaikum", "Ek minute"]
        .iter()
        .enumerate()
    {
        s.send(partial(&format!("o-{i}"), said, 400)).await;
        s.send(final_turn(&format!("o-{i}"), "other", said)).await;
    }
    assert!(s.drain(Duration::from_secs(2)).await.is_empty(), "nothing on the card");
    assert_eq!(answers_asked(&h), 0, "and no model was asked");
    // A real question after the greeting is answered as usual.
    s.send(final_turn("o-9", "other", "Hello, can you hear me explain why you left your last job?")).await;
    let seen = s.until("suggestion_end").await;
    assert_ne!(seen[0]["model"], "instant", "a longer question is not a tech check");
}

#[tokio::test(start_paused = true)]
async fn a_question_said_again_soon_keeps_the_answer_on_the_card() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-repeat"));
    assert_eq!(s.next().await["type"], "ready");
    s.send(final_turn("o-1", "other", "What is your notice period?")).await;
    s.until("suggestion_end").await;
    // The line broke up and they say it again: the answer is already on the card.
    tokio::time::sleep(Duration::from_secs(5)).await;
    s.send(partial("o-2", "What's your notice period", 400)).await;
    s.send(final_turn("o-2", "other", "What's your notice period?")).await;
    assert!(s.drain(Duration::from_secs(2)).await.is_empty(), "no second answer");
    assert_eq!(answers_asked(&h), 1);
    // Can you hear me, twice: one instant reply.
    s.send(final_turn("o-3", "other", "Can you hear me?")).await;
    s.until("suggestion_end").await;
    s.send(final_turn("o-4", "other", "Can you hear me now?")).await;
    assert!(s.drain(Duration::from_secs(1)).await.is_empty());
    // Asked again much later, it is answered again (Them may really want it again).
    tokio::time::sleep(Duration::from_secs(60)).await;
    s.send(final_turn("o-5", "other", "What is your notice period?")).await;
    let seen = s.until("suggestion_end").await;
    assert_eq!(seen[0]["type"], "suggestion_start");
    assert_eq!(answers_asked(&h), 2);
}

#[tokio::test(start_paused = true)]
async fn a_repeat_after_a_failed_answer_is_answered() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-repeat-failed"));
    assert_eq!(s.next().await["type"], "ready");
    s.send(final_turn("o-1", "other", "What is your notice period?")).await;
    s.send(json!({"type": "cancel"})).await;
    s.until("suggestion_end").await;
    s.send(final_turn("o-2", "other", "What is your notice period?")).await;
    let seen = s.until("suggestion_end").await;
    assert_eq!(seen.last().unwrap()["status"], "done", "the first was cancelled, so the repeat gets its answer");
}

#[tokio::test(start_paused = true)]
async fn a_tech_check_with_a_real_ask_goes_to_the_model() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-see-explain"));
    assert_eq!(s.next().await["type"], "ready");
    s.send(final_turn("o-1", "other", "Can you see my screen? Explain this code.")).await;
    let seen = s.until("suggestion_end").await;
    assert_ne!(seen[0]["model"], "instant", "{seen:?}");
    // "Can you see it?" asks about something on the call, not the screen share: the model answers it too.
    s.send(final_turn("o-2", "other", "Can you see it?")).await;
    let seen = s.until("suggestion_end").await;
    assert_ne!(seen.iter().find(|m| m["type"] == "suggestion_start").unwrap()["model"], "instant", "{seen:?}");
    assert!(answers_asked(&h) >= 2, "the model answers both (and, for a hard one, the upgrade model too)");
}
