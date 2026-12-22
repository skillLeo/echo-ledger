//! "Show on my phone" (V23-33): the person's signed-in phone follows their running session read-only. The desktop
//! offers it (`companion_offer`); the phone joins with a companion token of the same person and workspace; it gets the
//! card's events as the desktop does, at the same moment, and the session's end; it presses Help me now and the chips
//! only while the desktop allows it; one phone at a time; no model call and no usage of its own.

mod common;

use std::time::Duration;

use assist_relay::auth::AuthError;
use assist_relay::config::RelayConfig;
use assist_relay::provider::MockStats;
use common::*;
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

#[tokio::test(start_paused = true)]
async fn a_phone_that_joins_mid_call_sees_the_card_as_it_is() {
    let h = harness(RelayConfig::built_in());
    let mut desktop = h.connect(claims("s-late"));
    desktop.next().await;
    desktop.send(json!({"type": "companion_offer"})).await;
    desktop.next().await;
    desktop.send(final_turn("o-1", "other", QUESTION)).await;
    let answer = desktop.until("suggestion_end").await;
    let id = answer[0]["suggestion_id"].as_str().unwrap().to_owned();

    let mut phone = h.try_connect(companion_claims("s-late")).expect("joins");
    let now = phone.drain(Duration::from_millis(200)).await;
    assert_eq!(now[0]["type"], "companion_ready");
    assert_eq!(now[1]["type"], "suggestion_start");
    assert_eq!(text_of(&now, &id), text_of(&answer, &id), "the whole answer at once");
    assert_eq!(now[now.len() - 1]["type"], "suggestion_end");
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
