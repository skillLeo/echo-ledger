//! "Show on my phone" (V23-33): the person's signed-in phone follows their running session read-only. The desktop
//! offers it (`companion_offer`); the phone joins with a companion token of the same person and workspace; it gets the
//! card's events as the desktop does, at the same moment, and the session's end; it presses Help me now and the chips
//! only while the desktop allows it; one phone at a time; no model call and no usage of its own.

mod common;

use std::time::Duration;

use assist_relay::auth::AuthError;
use assist_relay::config::RelayConfig;
use assist_relay::domain::ProviderKind;
use assist_relay::provider::{MockBehavior, MockStats};
use base64::Engine as _;
use base64::engine::general_purpose::STANDARD;
use common::*;
use futures_util::StreamExt;
use serde_json::{Value, json};
use tokio::time::Instant;
use tokio_tungstenite::tungstenite;

const QUESTION: &str = "What is your notice period?";

/// The desktop's session `session`, shown on the phone, and the phone following it (past both `ready`s).
async fn shown(h: &Harness, session: &str) -> (Driver, Driver) {
    let mut desktop = h.connect(claims(session));
    assert_eq!(desktop.next().await["type"], "ready");
    desktop.send(json!({"type": "companion_offer"})).await;
    assert_eq!(desktop.next().await, json!({"type": "companion", "offered": true, "connected": false}));
    let mut phone = h.try_connect(companion_claims(session)).expect("the phone may follow its own session");
    assert_eq!(phone.next().await["type"], "companion_ready");
    assert_eq!(desktop.next().await, json!({"type": "companion", "offered": true, "connected": true}));
    (desktop, phone)
}

/// The card's events among `messages`: what the phone shows.
fn card(messages: &[Value]) -> Vec<Value> {
    messages.iter().filter(|m| ["suggestion_start", "token", "suggestion_end"].contains(&m["type"].as_str().unwrap_or_default())).cloned().collect()
}

#[tokio::test(start_paused = true)]
async fn a_phone_joins_a_shown_session_and_the_desktop_hears_it_join_and_leave() {
    let h = harness(RelayConfig::built_in());
    let mut desktop = h.connect(claims("s-join"));
    let ready = desktop.next().await;
    assert!(ready["features"].as_array().unwrap().contains(&json!("companion")), "the desktop offers the phone only to a relay that has it");
    desktop.send(json!({"type": "companion_offer"})).await;
    assert_eq!(desktop.next().await, json!({"type": "companion", "offered": true, "connected": false}));

    let phone_token = companion_claims("s-join");
    let mut phone = h.try_connect(phone_token.clone()).expect("joins");
    let joined = phone.next().await;
    assert_eq!(joined["type"], "companion_ready");
    assert_eq!(
        (joined["session_id"].as_str(), joined["actions"].as_bool(), joined["practice"].as_bool(), joined["mode"].as_str(), joined["key_words"].as_str()),
        (Some("s-join"), Some(true), Some(false), ready["mode"].as_str(), Some("plain"))
    );
    assert_eq!(joined["rewrites"], ready["rewrites"], "the same chips as the card");
    assert!(joined["expires_at"].as_str().is_some_and(|t| t.ends_with("+00:00")));
    assert_eq!(desktop.next().await, json!({"type": "companion", "offered": true, "connected": true}));

    // Neither starts nor takes over anything: the desktop's connection stays, and nothing else reaches it.
    assert!(desktop.next_within(Duration::from_millis(200)).await.is_none());
    drop(phone);
    assert_eq!(desktop.next().await, json!({"type": "companion", "offered": true, "connected": false}));

    // A desktop that reconnects hears where the phone stands, after its `ready`.
    let mut again = h.connect(claims("s-join"));
    assert_eq!(desktop.next().await["code"], 4409);
    assert_eq!(again.next().await["type"], "ready");
    assert_eq!(again.next().await, json!({"type": "companion", "offered": true, "connected": false}));
}

#[tokio::test(start_paused = true)]
async fn the_phone_gets_every_answer_as_the_desktop_does_with_no_extra_delay() {
    let h = harness(RelayConfig::built_in());
    let (mut desktop, mut phone) = shown(&h, "s-words").await;
    desktop.send(final_turn("o-1", "other", QUESTION)).await;

    // When the desktop has the first words, the phone has them already: the same send, not a later one.
    let first = desktop.until("token").await;
    let mut phone_first = Vec::new();
    while let Ok(assist_relay::session::Outbound::Message(message)) = phone.out.try_recv() {
        phone_first.push(to_json(&message));
    }
    assert_eq!(card(&phone_first), card(&first), "start and first words, together");

    let rest = desktop.until("suggestion_end").await;
    let phone_rest = phone.until("suggestion_end").await;
    assert_eq!(card(&phone_rest), card(&rest));
    let id = first[first.len() - 1]["suggestion_id"].as_str().unwrap().to_owned();
    assert!(!text_of(&[phone_first, phone_rest].concat(), &id).is_empty());
}

#[tokio::test(start_paused = true)]
async fn the_phone_is_read_only_it_never_sends_audio_context_or_screen() {
    let h = harness(RelayConfig::built_in());
    let (mut desktop, mut phone) = shown(&h, "s-read").await;
    let before = MockStats::get(&h.stats.requests);

    let refused = [
        json!({"type": "context_update", "documents": []}),
        final_turn("o-9", "other", QUESTION),
        partial("o-9", QUESTION, 900),
        json!({"type": "me_speaking", "on": true}),
        json!({"type": "practice_next"}),
        json!({"type": "cancel"}),
        json!({"type": "companion_offer", "allow_companion_actions": true}),
        json!({"type": "auth", "token": "x"}),
    ];
    for (seq, message) in refused.into_iter().enumerate() {
        phone.send(message).await;
        let error = phone.next().await;
        assert_eq!((error["code"].as_str(), error["in_reply_to"].as_u64()), (Some("companion_read_only"), Some(seq as u64 + 1)), "{error}");
    }
    // Nothing reached the session: no answer, no model, no word on the desktop.
    assert!(desktop.next_within(Duration::from_secs(2)).await.is_none());
    assert_eq!(MockStats::get(&h.stats.requests), before);
    assert!(h.reports.reports().is_empty(), "no usage of its own");
}

#[tokio::test(start_paused = true)]
async fn the_phone_presses_help_me_now_and_chips_only_while_the_desktop_allows_them() {
    let h = harness(RelayConfig::built_in());
    let (mut desktop, mut phone) = shown(&h, "s-press").await;
    desktop.send(final_turn("o-1", "other", QUESTION)).await;
    desktop.until("suggestion_end").await;
    phone.until("suggestion_end").await;

    // Help me now from the phone: the answer reaches both, as the desktop's own press would.
    phone.send(json!({"type": "help_now"})).await;
    let on_desktop = desktop.until("suggestion_end").await;
    let on_phone = phone.until("suggestion_end").await;
    assert_eq!(on_desktop[0]["kind"], "help_now");
    assert_eq!(card(&on_phone), card(&on_desktop));

    // A chip; pressed again at once, only the phone hears why nothing started.
    tokio::time::sleep(Duration::from_secs(2)).await;
    phone.send(json!({"type": "shorter"})).await;
    phone.send(json!({"type": "shorter"})).await;
    let shorter = desktop.until("suggestion_end").await;
    assert_eq!(shorter[0]["kind"], "shorter");
    assert!(of_type(&shorter, "error").is_empty(), "the desktop hears no error about the phone's press");
    let pressed = phone.until("suggestion_end").await;
    let too_soon = of_type(&pressed, "error");
    assert_eq!((too_soon.len(), too_soon[0]["code"].as_str(), too_soon[0]["in_reply_to"].as_u64()), (1, Some("rate_limited"), Some(3)));

    // The desktop turns the phone's buttons off: the phone hears it, and its presses start nothing.
    desktop.send(json!({"type": "companion_offer", "allow_companion_actions": false})).await;
    assert_eq!(phone.next().await, json!({"type": "companion_actions", "allowed": false}));
    assert_eq!(desktop.next().await, json!({"type": "companion", "offered": true, "connected": true}));
    tokio::time::sleep(Duration::from_secs(2)).await;
    let requests = MockStats::get(&h.stats.requests);
    phone.send(json!({"type": "help_now"})).await;
    assert_eq!(phone.next().await["code"], "companion_actions_off");
    assert!(desktop.next_within(Duration::from_secs(2)).await.is_none());
    assert_eq!(MockStats::get(&h.stats.requests), requests);

    // On again; while the desktop is away (reconnecting) nothing starts either, and the phone may try again.
    desktop.send(json!({"type": "companion_offer"})).await;
    assert_eq!(phone.next().await, json!({"type": "companion_actions", "allowed": true}));
    drop(desktop);
    tokio::time::sleep(Duration::from_secs(1)).await;
    phone.send(json!({"type": "help_now"})).await;
    let away = phone.next().await;
    assert_eq!((away["code"].as_str(), away["retry"].as_bool()), (Some("companion_desktop_away"), Some(true)));
}

#[tokio::test(start_paused = true)]
async fn only_the_same_person_in_the_same_workspace_may_follow_a_running_session_the_desktop_offers() {
    let h = harness(RelayConfig::built_in());
    // Not running: the phone never starts a session.
    assert_eq!(h.try_connect(companion_claims("s-who")).err(), Some(AuthError::NotLive));

    let mut desktop = h.connect(claims("s-who"));
    assert_eq!(desktop.next().await["type"], "ready");
    let mut stranger = companion_claims("s-who");
    stranger.sub = "user-2".into();
    assert_eq!(h.try_connect(stranger).err(), Some(AuthError::WrongSession));
    let mut elsewhere = companion_claims("s-who");
    elsewhere.ws = Some("ws-2".into());
    assert_eq!(h.try_connect(elsewhere).err(), Some(AuthError::WrongSession));
    let mut nowhere = companion_claims("s-who");
    nowhere.ws = None;
    assert_eq!(h.try_connect(nowhere).err(), Some(AuthError::WrongSession));

    // The person's own phone, before the desktop offers the session: turned away, with a code to show.
    let mut early = h.try_connect(companion_claims("s-who")).expect("reaches the session");
    let refused = early.next().await;
    assert_eq!((refused["code"].as_str(), refused["fatal"].as_bool()), (Some("companion_not_offered"), Some(true)));
    assert_eq!(early.next().await["code"], 4404);
    assert!(desktop.next_within(Duration::from_millis(200)).await.is_none(), "the desktop keeps its connection");

    // A phone's token never runs the session: not as the desktop's new token either.
    desktop.send(json!({"type": "token_refresh", "token": sign(&companion_claims("s-who"))})).await;
    assert_eq!(desktop.next().await["code"], "token_refresh_rejected");
}

#[tokio::test(start_paused = true)]
async fn one_phone_at_a_time_a_newer_one_takes_the_view_over() {
    let h = harness(RelayConfig::built_in());
    let (mut desktop, mut first) = shown(&h, "s-one").await;
    let mut second = h.try_connect(companion_claims("s-one")).expect("joins");
    assert_eq!(first.next().await["code"], 4409);
    assert_eq!(second.next().await["type"], "companion_ready");
    assert!(desktop.next_within(Duration::from_millis(200)).await.is_none(), "still one phone following");

    drop(first);
    desktop.send(final_turn("o-1", "other", QUESTION)).await;
    let answer = desktop.until("suggestion_end").await;
    assert_eq!(card(&second.until("suggestion_end").await), card(&answer), "the newer phone follows");
    assert!(of_type(&answer, "companion").is_empty());
}

/// No facts call or summary in the middle of the sequences.
fn quiet() -> RelayConfig {
    let mut config = RelayConfig::built_in();
    config.background.facts_every_finals = u32::MAX;
    config.background.summary_every_secs = u64::MAX / 4;
    config
}

/// A phone joining now: what it gets after `companion_ready` (the card as it is), within 200 ms.
async fn joins(h: &Harness, session: &str) -> (Driver, Vec<Value>) {
    let mut phone = h.try_connect(companion_claims(session)).expect("joins");
    let mut now = phone.drain(Duration::from_millis(200)).await;
    assert_eq!(now.remove(0)["type"], "companion_ready");
    (phone, now)
}

fn types(messages: &[Value]) -> Vec<&str> {
    messages.iter().map(|m| m["type"].as_str().unwrap_or_default()).collect()
}

const PREPARED_ANSWER: &str = "About 40 shops on one route, visited every week.";

/// Screen help on a connected project folder: the answer has edits, from the person's own file.
fn screen_help_with_edits(h: &Harness) -> Value {
    let file = "app/Http/Controllers/UserController.php";
    let reply = format!(
        "SAY: I'd add an optional ⟦phone⟧ ⟦rule⟧.\nPLAN:\n{file} (+1 line)\nFILE: {file}\nLANGUAGE: php\nCODE:\n'phone' => ['nullable'],\nEND CODE\nEDIT: {file}\nFIND:\n            'email' => ['required', 'email'],\nREPLACE:\n            'email' => ['required', 'email'],\n            'phone' => ['nullable'],\nEND EDIT"
    );
    h.mock(ProviderKind::Anthropic).push(MockBehavior::Reply(reply));
    let picture = std::fs::read(std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("eval/screen/frames/04-user-controller.png")).expect("fixture");
    json!({"type": "screen_help", "question": "Can you add an optional phone number?",
        "frame": {"media_type": "image/png", "data": STANDARD.encode(picture), "width": 1100, "height": 660, "source": "UserController.php - shop-admin"},
        "project": {"connected": true, "files": [{"path": file, "text": "<?php\n            'email' => ['required', 'email'],\n"}]}})
}

#[tokio::test(start_paused = true)]
async fn a_phone_that_joins_mid_call_sees_the_card_as_it_is() {
    let h = harness(quiet());
    let mut desktop = h.connect(claims("s-late"));
    desktop.next().await;
    desktop.send(json!({"type": "companion_offer"})).await;
    desktop.next().await;

    // An answer: the whole of it at once.
    desktop.send(final_turn("o-1", "other", QUESTION)).await;
    let answer = desktop.until("suggestion_end").await;
    let id = answer[0]["suggestion_id"].as_str().unwrap().to_owned();
    let (phone, now) = joins(&h, "s-late").await;
    assert_eq!(types(&now), ["suggestion_start", "token", "suggestion_end"]);
    assert_eq!(text_of(&now, &id), text_of(&answer, &id), "the whole answer at once");
    drop(phone);

    // A SKIP takes the card: nothing to show.
    desktop.send(final_turn("o-2", "other", "We will send you the contract tomorrow.")).await;
    desktop.until("skip").await;
    let (phone, now) = joins(&h, "s-late").await;
    assert!(card(&now).is_empty(), "{now:?}");
    drop(phone);

    // So does an answer that failed with its error.
    h.mock(ProviderKind::Anthropic).push(MockBehavior::Stall);
    h.mock(ProviderKind::Groq).push(MockBehavior::Stall);
    desktop.send(final_turn("o-3", "other", "When could you start?")).await;
    let failed = desktop.until("error").await;
    assert_eq!(failed.last().unwrap()["suggestion_id"], of_type(&failed, "suggestion_start")[0]["suggestion_id"]);
    let (phone, now) = joins(&h, "s-late").await;
    assert!(card(&now).is_empty(), "{now:?}");
    drop(phone);

    // Screen help: the Say sentences and the answer as the card has them, without the edits.
    desktop.send(screen_help_with_edits(&h)).await;
    let screen = desktop.until("suggestion_end").await;
    let says: Vec<&str> = of_type(&screen, "say_delta").iter().map(|m| m["text"].as_str().unwrap()).collect();
    assert!(!says.is_empty(), "{screen:?}");
    let answer = of_type(&screen, "screen_answer")[0].clone();
    assert!(answer.get("edits").is_some(), "the desktop has the edits: {answer}");
    let (phone, now) = joins(&h, "s-late").await;
    assert_eq!(types(&now), ["suggestion_start", "say_delta", "screen_answer", "suggestion_end"]);
    assert_eq!((now[1]["text"].as_str(), now[1]["reset"].as_bool()), (Some(says.join(" ").as_str()), Some(false)));
    let mut without = answer.clone();
    without.as_object_mut().unwrap().remove("edits");
    assert_eq!(now[2], without);
    drop(phone);

    // The prepared answer still on the card, with the better one offered for it.
    tokio::time::sleep(Duration::from_secs(6)).await;
    desktop.send(json!({"type": "context_update", "brief": {"meeting_type": "interview", "title": "Sales Executive"},
        "prep": {"pack": "## Your preparation", "questions": [{"q": "How big was your route?", "answer": PREPARED_ANSWER, "type": "duty"}]}}))
        .await;
    desktop.drain(Duration::from_millis(200)).await;
    for mock in h.mocks.values() {
        mock.push(MockBehavior::Late(Duration::from_secs(2)));
    }
    desktop.send(final_turn("o-4", "other", "How big was the route?")).await;
    let prepared = desktop.until("better_ready").await;
    let draft = of_type(&prepared, "suggestion_start")[0]["suggestion_id"].as_str().unwrap().to_owned();
    let better = prepared.last().unwrap().clone();
    assert_eq!(better["for_suggestion"], draft.as_str());
    let (_phone, now) = joins(&h, "s-late").await;
    assert_eq!(types(&now), ["suggestion_start", "token", "suggestion_end", "better_ready"]);
    assert_eq!((now[0]["kind"].as_str(), text_of(&now, &draft).as_str()), (Some("prepared"), PREPARED_ANSWER));
    assert_eq!(now[3], better);
}

/// The desktop's session `session`, offered to the phone, with no phone yet (past `ready` and the offer's status).
async fn offered(h: &Harness, session: &str) -> Driver {
    let mut desktop = h.connect(claims(session));
    assert_eq!(desktop.next().await["type"], "ready");
    desktop.send(json!({"type": "companion_offer"})).await;
    assert_eq!(desktop.next().await, json!({"type": "companion", "offered": true, "connected": false}));
    desktop
}

#[tokio::test(start_paused = true)]
async fn after_a_refused_go_deeper_and_a_cancelled_shorter_a_phone_that_joins_sees_the_answer() {
    let h = harness(quiet());
    let mut desktop = offered(&h, "s-refused-deeper").await;
    desktop.send(final_turn("o-1", "other", QUESTION)).await;
    let answered = desktop.until("suggestion_end").await;
    let answer = answered[0]["suggestion_id"].as_str().unwrap().to_owned();

    // Go deeper refused with no fallback left: it ends superseded, and the card goes back to the answer.
    h.mock(ProviderKind::Anthropic).push(MockBehavior::Fail(assist_relay::provider::ProviderError::Declined));
    desktop.send(json!({"type": "go_deeper"})).await;
    let deeper = desktop.until("suggestion_end").await;
    assert_eq!(deeper[0]["replaces"], answer.as_str());
    assert_eq!(deeper.last().unwrap()["status"], "superseded", "{deeper:?}");
    let (_first, now) = joins(&h, "s-refused-deeper").await;
    assert_eq!((types(&now), now[0]["suggestion_id"].as_str()), (vec!["suggestion_start", "token", "suggestion_end"], Some(answer.as_str())));

    // Shorter of that answer, cancelled before its first word: the card is the answer again, not empty.
    h.mock(ProviderKind::Anthropic).push(MockBehavior::Stall);
    desktop.send(json!({"type": "shorter"})).await;
    let started = desktop.until("suggestion_start").await.pop().unwrap();
    assert_eq!(started["replaces"], answer.as_str());
    desktop.send(json!({"type": "cancel", "suggestion_id": started["suggestion_id"]})).await;
    assert_eq!(desktop.until("suggestion_end").await.pop().unwrap()["status"], "cancelled");
    let (_second, now) = joins(&h, "s-refused-deeper").await;
    assert_eq!(types(&now), ["suggestion_start", "token", "suggestion_end"], "{now:?}");
    assert_eq!((now[0]["suggestion_id"].as_str(), now[2]["status"].as_str()), (Some(answer.as_str()), Some("done")));
    assert_eq!(text_of(&now, &answer), text_of(&answered, &answer));
}

#[tokio::test(start_paused = true)]
async fn a_phone_that_joins_after_a_broken_rewrite_sees_its_fallback_in_its_place() {
    let h = harness(quiet());
    let mut desktop = offered(&h, "s-broken-rewrite").await;
    desktop.send(final_turn("o-1", "other", QUESTION)).await;
    desktop.until("suggestion_end").await;

    // The rewrite breaks after its first words: it ends superseded and the fallback model answers in its place.
    h.mock(ProviderKind::Anthropic).push(MockBehavior::Break(3));
    desktop.send(json!({"type": "shorter"})).await;
    let mut seen = Vec::new();
    while !seen.last().is_some_and(|m: &Value| m["type"] == "suggestion_end" && m["status"] == "done") {
        seen.push(desktop.next().await);
    }
    let starts = of_type(&seen, "suggestion_start");
    assert_eq!(starts.len(), 2, "{seen:?}");
    let (broken, fallback) = (starts[0]["suggestion_id"].as_str().unwrap().to_owned(), starts[1]["suggestion_id"].as_str().unwrap().to_owned());
    assert_eq!(starts[1]["replaces"], broken.as_str());
    assert!(seen.iter().any(|m| m["type"] == "suggestion_end" && m["suggestion_id"] == broken.as_str() && m["status"] == "superseded"));

    let (_phone, now) = joins(&h, "s-broken-rewrite").await;
    assert_eq!(types(&now), ["suggestion_start", "token", "suggestion_end"], "{now:?}");
    assert_eq!((now[0]["suggestion_id"].as_str(), now[0]["replaces"].as_str()), (Some(fallback.as_str()), Some(broken.as_str())));
    assert_eq!(text_of(&now, &fallback), text_of(&seen, &fallback));
    assert_eq!(now[2]["status"], "done");
}

#[tokio::test(start_paused = true)]
async fn a_phone_that_joins_while_i_speak_sees_the_broken_answer_with_its_fallback_offered() {
    let h = harness(quiet());
    let mut desktop = offered(&h, "s-broken-speaking").await;
    desktop.send(json!({"type": "me_speaking", "on": true})).await;
    // The answer breaks after its first words while I speak: it ends superseded, its words stay on the card, and the
    // fallback's answer comes as better_ready for it.
    h.mock(ProviderKind::Anthropic).push(MockBehavior::Break(3));
    desktop.send(final_turn("o-1", "other", QUESTION)).await;
    let seen = desktop.until("better_ready").await;
    let start = of_type(&seen, "suggestion_start")[0].clone();
    let broken = start["suggestion_id"].as_str().unwrap().to_owned();
    let better = seen.last().unwrap().clone();
    assert_eq!(better["for_suggestion"], broken.as_str());

    let (_phone, now) = joins(&h, "s-broken-speaking").await;
    assert_eq!(types(&now), ["suggestion_start", "token", "suggestion_end", "better_ready"], "{now:?}");
    assert_eq!(now[0], start);
    assert_eq!(text_of(&now, &broken), text_of(&seen, &broken), "the words the card shows");
    assert_eq!(now[2]["status"], "superseded");
    assert_eq!(now[3], better);
}

#[tokio::test(start_paused = true)]
async fn the_phone_never_gets_screen_help_s_edits_from_the_person_s_own_files() {
    let h = harness(quiet());
    let (mut desktop, mut phone) = shown(&h, "s-edits").await;
    desktop.send(screen_help_with_edits(&h)).await;
    let on_desktop = desktop.until("suggestion_end").await;
    let on_phone = phone.until("suggestion_end").await;
    let desktop_answer = of_type(&on_desktop, "screen_answer")[0];
    let phone_answer = of_type(&on_phone, "screen_answer")[0];
    assert!(desktop_answer["edits"][0]["find"].as_str().is_some_and(|find| find.contains("'email'")), "{desktop_answer}");
    assert!(phone_answer.get("edits").is_none(), "{phone_answer}");
    assert!(!phone_answer.to_string().contains("'email' => ['required', 'email'],"), "nothing of the file: {phone_answer}");
    let mut without = desktop_answer.clone();
    without.as_object_mut().unwrap().remove("edits");
    assert_eq!(phone_answer, &without, "the rest as the desktop has it");
    assert_eq!(of_type(&on_phone, "say_delta"), of_type(&on_desktop, "say_delta"));
}

#[tokio::test(start_paused = true)]
async fn the_phones_view_closes_when_the_desktop_stops_it_or_the_session_ends() {
    let h = harness(RelayConfig::built_in());
    let (mut desktop, mut phone) = shown(&h, "s-end").await;
    desktop.send(json!({"type": "companion_offer", "on": false})).await;
    assert_eq!(phone.next().await, json!({"type": "companion_end", "reason": "stopped"}));
    assert_eq!(phone.next().await["code"], 4410);
    assert_eq!(desktop.next().await, json!({"type": "companion", "offered": false, "connected": false}));

    // The call ends (the desktop gone past the resume grace): the phone's view closes with it.
    let (desktop, mut phone) = shown(&h, "s-end-2").await;
    drop(desktop);
    tokio::time::sleep(Duration::from_secs(60)).await;
    assert!(phone.next_within(Duration::from_millis(10)).await.is_none(), "it waits out a desktop reconnecting");
    tokio::time::sleep(Duration::from_secs(61)).await;
    assert_eq!(phone.next().await, json!({"type": "companion_end", "reason": "session_ended"}));
    assert_eq!(phone.next().await["code"], 4410);
    assert_eq!(h.try_connect(companion_claims("s-end-2")).err(), Some(AuthError::NotLive));
}

#[tokio::test(start_paused = true)]
async fn the_phone_refreshes_its_own_token_and_its_view_closes_when_it_runs_out() {
    let h = harness(RelayConfig::built_in());
    let mut desktop = h.connect(claims("s-phone-token"));
    desktop.next().await;
    desktop.send(json!({"type": "companion_offer"})).await;
    desktop.next().await;
    let mut short = companion_claims("s-phone-token");
    short.exp = short.iat + 60;
    let mut phone = h.try_connect(short).expect("joins");
    phone.next().await;
    desktop.next().await;

    // Only a phone's token of the same person for this session.
    phone.send(json!({"type": "token_refresh", "token": sign(&claims("s-phone-token"))})).await;
    assert_eq!(phone.next().await["code"], "token_refresh_rejected");
    let mut stranger = companion_claims("s-phone-token");
    stranger.sub = "user-2".into();
    phone.send(json!({"type": "token_refresh", "token": sign(&stranger)})).await;
    assert_eq!(phone.next().await["code"], "token_refresh_rejected");
    let mut longer = companion_claims("s-phone-token");
    longer.exp = longer.iat + 120;
    phone.send(json!({"type": "token_refresh", "token": sign(&longer)})).await;
    assert_eq!(phone.next().await["type"], "token_refreshed");

    // Past the refreshed one (and the clock leeway) without another: closed, and the desktop hears it left.
    tokio::time::sleep(Duration::from_secs(95)).await;
    assert!(phone.next_within(Duration::from_millis(10)).await.is_none(), "the refreshed token still holds");
    tokio::time::sleep(Duration::from_secs(60)).await;
    let expired = phone.next().await;
    assert_eq!((expired["code"].as_str(), expired["fatal"].as_bool()), (Some("token_expired"), Some(true)));
    assert_eq!(phone.next().await["code"], 4401);
    assert_eq!(desktop.next().await, json!({"type": "companion", "offered": true, "connected": false}));
    assert_eq!(desktop.next_within(Duration::from_millis(10)).await, None, "the session's own token is untouched");
}

#[tokio::test]
async fn over_the_socket_a_phone_is_refused_before_the_upgrade_and_its_first_words_come_with_the_desktops() {
    let relay = listen(RelayConfig::built_in()).await;
    let refused = |result: Result<Socket, tungstenite::Error>| match result {
        Err(tungstenite::Error::Http(response)) => {
            (response.status().as_u16(), String::from_utf8(response.body().clone().unwrap_or_default()).unwrap_or_default())
        }
        other => panic!("expected a refusal, got {:?}", other.map(|_| "a socket")),
    };
    let (status, body) = refused(open(relay.addr, Some(&sign(&companion_claims("s-sock")))).await);
    assert_eq!(status, 409);
    assert!(body.contains("session_not_live"), "{body}");

    let mut desktop = open(relay.addr, Some(&sign(&claims("s-sock")))).await.expect("desktop");
    assert_eq!(receive(&mut desktop).await["type"], "ready");
    let mut stranger = companion_claims("s-sock");
    stranger.sub = "user-2".into();
    let (status, body) = refused(open(relay.addr, Some(&sign(&stranger))).await);
    assert_eq!(status, 403);
    assert!(body.contains("wrong_session"), "{body}");
    // The phone's role without the phone's audience (1.10.4's phone token), or the audience without the role: refused
    // at auth, never taken for the desktop.
    let role_only = assist_relay::auth::Claims { aud: assist_relay::auth::AUDIENCE.into(), ..companion_claims("s-sock") };
    let audience_only = assist_relay::auth::Claims { role: None, ..companion_claims("s-sock") };
    for token in [role_only, audience_only] {
        let (status, body) = refused(open(relay.addr, Some(&sign(&token))).await);
        assert_eq!(status, 401);
        assert!(body.contains("token_invalid"), "{body}");
    }

    send(&mut desktop, json!({"type": "companion_offer", "seq": 1})).await;
    assert_eq!(receive(&mut desktop).await["connected"], false);
    let mut phone = open(relay.addr, Some(&sign(&companion_claims("s-sock")))).await.expect("phone");
    assert_eq!(receive(&mut phone).await["type"], "companion_ready");
    assert_eq!(receive(&mut desktop).await["connected"], true);

    let mut question = final_turn("o-1", "other", QUESTION);
    question["seq"] = json!(2);
    send(&mut desktop, question).await;
    async fn first_words(socket: &mut Socket) -> (Instant, String) {
        loop {
            let message = receive(socket).await;
            assert_ne!(message["type"], "close", "{message}");
            if message["type"] == "token" {
                return (Instant::now(), message["text"].as_str().unwrap_or_default().to_owned());
            }
        }
    }
    let ((desktop_at, desktop_words), (phone_at, phone_words)) = tokio::join!(first_words(&mut desktop), first_words(&mut phone));
    assert_eq!(phone_words, desktop_words);
    let apart = if phone_at > desktop_at { phone_at - desktop_at } else { desktop_at - phone_at };
    assert!(apart < Duration::from_millis(50), "the phone's first words {apart:?} from the desktop's");
}

/// A phone whose socket takes almost nothing in (a tiny receive window) and is never read.
async fn open_and_never_read(addr: std::net::SocketAddr, token: &str) -> Socket {
    use tokio_tungstenite::tungstenite::client::IntoClientRequest;
    let tcp = tokio::net::TcpSocket::new_v4().expect("socket");
    tcp.set_recv_buffer_size(4096).expect("receive window");
    let stream = tcp.connect(addr).await.expect("connect");
    let mut request = format!("ws://{addr}/v1/assist").into_client_request().expect("request");
    request.headers_mut().insert("authorization", format!("Bearer {token}").parse().expect("header"));
    let (socket, _) = tokio_tungstenite::client_async(request, tokio_tungstenite::MaybeTlsStream::Plain(stream)).await.expect("phone");
    socket
}

#[tokio::test]
async fn a_phone_that_stops_reading_is_let_go_its_socket_closes_and_the_desktop_gets_every_word_on_time() {
    let mut config = quiet();
    config.models.get_mut("claude-haiku-5-5").expect("the answer model").mock = assist_relay::config::MockLatency { first_token_ms: 50, token_ms: 1 };
    let relay = listen(config).await;
    // Long words, one a millisecond: far more than the phone's socket and its queue of 512 hold.
    let reply: String = (0..3000).map(|i| format!("{i}{} ", "w".repeat(200))).collect();
    relay.harness.mock(ProviderKind::Anthropic).push(MockBehavior::Reply(reply.clone()));

    let mut desktop = open(relay.addr, Some(&sign(&claims("s-stuck")))).await.expect("desktop");
    assert_eq!(receive(&mut desktop).await["type"], "ready");
    send(&mut desktop, json!({"type": "companion_offer", "seq": 1})).await;
    assert_eq!(receive(&mut desktop).await["connected"], false);
    let mut phone = open_and_never_read(relay.addr, &sign(&companion_claims("s-stuck"))).await;
    assert_eq!(receive(&mut desktop).await["connected"], true);

    let mut question = final_turn("o-1", "other", QUESTION);
    question["seq"] = json!(2);
    send(&mut desktop, question).await;
    let (mut text, mut slowest, mut let_go) = (String::new(), Duration::ZERO, None);
    let mut last = Instant::now();
    loop {
        let message = receive(&mut desktop).await;
        let now = Instant::now();
        if message["type"] == "token" {
            slowest = slowest.max(now - last);
            text.push_str(message["text"].as_str().unwrap());
        }
        last = now;
        if message["type"] == "companion" && message["connected"] == false {
            let_go.get_or_insert(text.len());
        }
        assert_ne!(message["type"], "close", "{message}");
        if message["type"] == "suggestion_end" {
            assert_eq!(message["status"], "done");
            break;
        }
    }
    assert!(text.trim_end() == reply.trim_end(), "every word reached the desktop: {} of {} bytes", text.len(), reply.len());
    assert!(slowest < Duration::from_secs(1), "a word waited {slowest:?}: the phone held the desktop back");
    let let_go = let_go.expect("the desktop hears the phone is gone");
    assert!(let_go < reply.len(), "during the answer: after {let_go} of {} bytes", reply.len());

    // The phone's socket is closed by the relay: reading it now gives what was buffered, then the end, never pings
    // for ever.
    let closed = tokio::time::timeout(Duration::from_secs(20), async {
        loop {
            match phone.next().await {
                Some(Ok(tungstenite::Message::Close(_))) | Some(Err(_)) | None => return,
                Some(Ok(_)) => {}
            }
        }
    })
    .await;
    assert!(closed.is_ok(), "the phone's socket is still open");
}

/// A phone whose socket is emptied as fast as the words come, but that never reads them as WebSocket messages, so it
/// answers no ping: what a Linux server sees of a phone that stopped reading while its socket buffers still take the
/// whole answer in (they grow to megabytes there). The relay lets it go during the answer all the same, on any system.
#[tokio::test]
async fn a_phone_that_takes_the_bytes_but_reads_no_message_is_let_go_whatever_the_socket_buffers_hold() {
    use tokio::io::AsyncReadExt;
    let mut config = quiet();
    config.models.get_mut("claude-haiku-5-5").expect("the answer model").mock = assist_relay::config::MockLatency { first_token_ms: 50, token_ms: 1 };
    let relay = listen(config).await;
    let reply: String = (0..3000).map(|i| format!("{i}{} ", "w".repeat(200))).collect();
    relay.harness.mock(ProviderKind::Anthropic).push(MockBehavior::Reply(reply.clone()));

    let mut desktop = open(relay.addr, Some(&sign(&claims("s-drained")))).await.expect("desktop");
    assert_eq!(receive(&mut desktop).await["type"], "ready");
    send(&mut desktop, json!({"type": "companion_offer", "seq": 1})).await;
    assert_eq!(receive(&mut desktop).await["connected"], false);
    let mut phone = open_and_never_read(relay.addr, &sign(&companion_claims("s-drained"))).await;
    assert_eq!(receive(&mut desktop).await["connected"], true);
    // Every byte taken off the socket and dropped, never parsed: no pong ever goes back.
    let drained = tokio::spawn(async move {
        let mut buffer = vec![0u8; 64 * 1024];
        let mut total = 0usize;
        loop {
            match phone.get_mut().read(&mut buffer).await {
                Ok(0) | Err(_) => return total,
                Ok(n) => total += n,
            }
        }
    });

    let mut question = final_turn("o-1", "other", QUESTION);
    question["seq"] = json!(2);
    send(&mut desktop, question).await;
    let (mut text, mut slowest, mut let_go) = (String::new(), Duration::ZERO, None);
    let mut last = Instant::now();
    loop {
        let message = receive(&mut desktop).await;
        let now = Instant::now();
        if message["type"] == "token" {
            slowest = slowest.max(now - last);
            text.push_str(message["text"].as_str().unwrap());
        }
        last = now;
        if message["type"] == "companion" && message["connected"] == false {
            let_go.get_or_insert(text.len());
        }
        assert_ne!(message["type"], "close", "{message}");
        if message["type"] == "suggestion_end" {
            assert_eq!(message["status"], "done");
            break;
        }
    }
    assert!(text.trim_end() == reply.trim_end(), "every word reached the desktop: {} of {} bytes", text.len(), reply.len());
    assert!(slowest < Duration::from_secs(1), "a word waited {slowest:?}: the phone held the desktop back");
    let let_go = let_go.expect("the desktop hears the phone is gone");
    assert!(let_go < reply.len(), "during the answer: after {let_go} of {} bytes", reply.len());
    // The relay closed the phone's socket, after far less than the answer: what it sent waited for pongs.
    let taken = tokio::time::timeout(Duration::from_secs(20), drained).await.expect("the phone's socket is still open").expect("drain");
    assert!(taken < reply.len(), "the phone was sent {taken} of {} bytes", reply.len());
}
