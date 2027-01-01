//! Screen help through a session on mocked models: the picture goes to the vision model by tier, the answer comes back
//! as what to say with its plan and code, looks are counted per plan, nothing of the picture reaches a log or a report,
//! and the usual fallback, cancel and budget rules hold.

mod common;

use std::time::Duration;

use assist_relay::config::RelayConfig;
use assist_relay::domain::{Mode, Plan, ProviderKind};
use assist_relay::internal::Report;
use assist_relay::provider::{MockBehavior, ProviderError, Purpose};
use assist_relay::telemetry::SessionEvent;
use base64::Engine as _;
use base64::engine::general_purpose::STANDARD;
use common::*;
use serde_json::{Value, json};

const CHANGE_ANSWER: &str = "SAY: I'd add an optional ⟦phone⟧ field to the ⟦validation⟧ and save it with the user.\n\
WHERE: In app/Http/Controllers/UserController.php, in the store method.\n\
NEXT: NONE\n\
SEEN: app/Http/Controllers/UserController.php, store\n\
PLAN:\n\
app/Http/Controllers/UserController.php (+2 lines)\n\
FILE: app/Http/Controllers/UserController.php\n\
LANGUAGE: php\n\
NOTE: the phone is optional\n\
CODE:\n\
            'phone' => ['nullable', 'string', 'max:20'],\n\
            'phone' => $data['phone'] ?? null,\n\
END CODE";

fn frame_json(file: &str) -> Value {
    let bytes = std::fs::read(std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("eval/screen/frames").join(file)).expect("fixture");
    let media_type = if file.ends_with(".png") { "image/png" } else { "image/jpeg" };
    json!({"media_type": media_type, "data": STANDARD.encode(bytes), "width": 1100, "height": 660, "source": "UserController.php - shop-admin"})
}

fn screen_help(question: &str, frame: Option<Value>) -> Value {
    let mut message = json!({"type": "screen_help", "question": question});
    if let Some(frame) = frame {
        message["frame"] = frame;
    }
    message
}

/// A screen Go deeper: the same request on the plan's Go deeper model.
fn deeper(question: &str, frame: Option<Value>) -> Value {
    let mut message = screen_help(question, frame);
    message["deeper"] = json!(true);
    message
}

async fn ready(driver: &mut Driver) {
    let ready = driver.next().await;
    assert_eq!(ready["type"], "ready", "{ready}");
}

fn free_claims(session: &str) -> assist_relay::auth::Claims {
    let mut claims = claims(session);
    claims.plan = Plan::Free;
    claims.modes = vec![Mode::Fast];
    claims.models = vec!["claude-haiku-5-5".into(), "openai/gpt-oss-120b".into()];
    claims
}

/// The messages until the screen answer's end (or an error about it).
async fn answer(s: &mut Driver) -> Vec<Value> {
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
async fn a_plain_look_on_standard_sends_the_picture_to_sonnet_and_answers_with_say_plan_code_and_the_caveat() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-screen"));
    ready(&mut s).await;
    h.mock(ProviderKind::Anthropic).push(MockBehavior::Reply(CHANGE_ANSWER.into()));
    s.send(screen_help("Can you add an optional phone number to the signup?", Some(frame_json("04-user-controller.png")))).await;
    let messages = answer(&mut s).await;
    let start = of_type(&messages, "suggestion_start")[0];
    assert_eq!((start["kind"].as_str(), start["model"].as_str(), start["mode"].as_str()), (Some("screen_help"), Some("claude-sonnet-5-5"), Some("balanced")));
    let screen = of_type(&messages, "screen_answer")[0];
    assert_eq!(screen["suggestion_id"], start["suggestion_id"]);
    assert_eq!(screen["intent"], "change");
    assert_eq!(
        screen["say"],
        "I'd add an optional ⟦phone⟧ field to the ⟦validation⟧ and save it with the user. I've written this without going through the whole project. The logic is right. To make it exact and tested, I'd need about 15 to 30 minutes after the call."
    );
    assert_eq!(screen["where"], "In app/Http/Controllers/UserController.php, in the store method.");
    assert_eq!(screen["plan"], json!([{"file": "app/Http/Controllers/UserController.php", "change": "+2 lines"}]));
    assert_eq!(screen["code"][0]["language"], "php");
    assert_eq!(screen["code"][0]["file_hint"], "app/Http/Controllers/UserController.php");
    assert!(screen["code"][0]["code"].as_str().unwrap().contains("'phone' => ['nullable', 'string', 'max:20'],"));
    assert_eq!(screen["estimate"], json!({"min_minutes": 15, "max_minutes": 30}));
    assert!(screen.get("edits").is_none(), "no project, no edits");
    assert_eq!(screen["looks_left"], 199, "Ultra: 200 a session, one used");
    let end = of_type(&messages, "suggestion_end")[0];
    assert_eq!((end["status"].as_str(), end["model"].as_str()), (Some("done"), Some("claude-sonnet-5-5")));
    assert!(end["usage"]["cost_usd"].as_f64().unwrap() > 0.0);
    assert!(of_type(&messages, "token").is_empty(), "the words come in screen_answer only");
    let mock = h.mock(ProviderKind::Anthropic);
    assert_eq!(mock.requests().last().map(|(m, p)| (m.clone(), *p)), Some(("claude-sonnet-5-5".into(), Purpose::ScreenHelp)));
    let (media_type, length) = mock.images().last().cloned().flatten().expect("the picture went with the request");
    assert_eq!(media_type, "image/png");
    assert!(length > 10_000);
    assert_eq!(mock.outputs().last(), Some(&1500), "a change's longest answer");
}

#[tokio::test(start_paused = true)]
async fn light_answers_with_haiku_and_sends_no_picture_unless_tapped() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(free_claims("s-light"));
    ready(&mut s).await;
    let mut auto = screen_help("What does this controller do?", Some(frame_json("01-dashboard-controller.png")));
    auto["trigger"] = json!("auto");
    s.send(auto).await;
    let skipped = s.next().await;
    assert_eq!((skipped["type"].as_str(), skipped["code"].as_str()), (Some("error"), Some("frame_skipped")));
    assert!(h.mock(ProviderKind::Anthropic).requests().is_empty(), "nothing sent");
    tokio::time::sleep(Duration::from_secs(2)).await;
    s.send(screen_help("What does this controller do?", Some(frame_json("01-dashboard-controller.png")))).await;
    let messages = answer(&mut s).await;
    assert_eq!(of_type(&messages, "suggestion_start")[0]["model"], "claude-haiku-5-5");
    let screen = of_type(&messages, "screen_answer")[0];
    assert_eq!(screen["intent"], "explain");
    assert_eq!(screen["looks_left"], 4, "Free: 5 looks");
    assert_eq!(h.mock(ProviderKind::Anthropic).outputs().last(), Some(&1500), "an explanation's longest answer, and the room for Haiku, which may think");
}

#[tokio::test(start_paused = true)]
async fn looks_stop_at_the_plan_s_cap_the_same_picture_is_not_a_new_look_and_text_questions_go_on() {
    let mut config = RelayConfig::built_in();
    config.screen_help.looks_per_session.free = 2;
    let h = harness(config);
    let mut s = h.connect(free_claims("s-looks"));
    ready(&mut s).await;
    let mut looks = Vec::new();
    for file in ["01-dashboard-controller.png", "01-dashboard-controller.png", "03-login-controller.png", "04-user-controller.png"] {
        s.send(screen_help("What is this?", Some(frame_json(file)))).await;
        let messages = answer(&mut s).await;
        looks.push(match of_type(&messages, "screen_answer").first() {
            Some(screen) => screen["looks_left"].to_string(),
            None => messages.last().unwrap()["code"].as_str().unwrap().to_owned(),
        });
        tokio::time::sleep(Duration::from_secs(2)).await;
    }
    assert_eq!(looks, ["1", "1", "0", "screen_help_limit"], "the same picture again costs no look");
    let triggers: Vec<&str> = h
        .reports
        .reports()
        .iter()
        .filter_map(|r| match r {
            Report::Usage(u) => Some(u.trigger),
            _ => None,
        })
        .collect();
    assert_eq!(triggers, ["screen_look", "screen_repeat", "screen_look"]);
    s.send(screen_help("Could you write the SQL for orders per customer?", None)).await;
    let messages = answer(&mut s).await;
    assert_eq!(of_type(&messages, "screen_answer")[0]["intent"], "write", "a question without the screen still works");
    assert_eq!(h.mock(ProviderKind::Anthropic).images().last(), Some(&None));
}

#[tokio::test(start_paused = true)]
async fn the_token_s_month_count_lowers_the_cap() {
    let h = harness(RelayConfig::built_in());
    let mut token = claims("s-month");
    token.screen_looks_left = Some(1);
    let mut s = h.connect(token);
    ready(&mut s).await;
    s.send(screen_help("What is this?", Some(frame_json("01-dashboard-controller.png")))).await;
    assert_eq!(of_type(&answer(&mut s).await, "screen_answer")[0]["looks_left"], 0);
    tokio::time::sleep(Duration::from_secs(2)).await;
    s.send(screen_help("And this?", Some(frame_json("03-login-controller.png")))).await;
    let refused = s.next().await;
    assert_eq!(refused["code"], "screen_help_limit");
    assert_eq!(refused["retry"], false);
}

#[tokio::test(start_paused = true)]
async fn a_picture_that_is_not_usable_is_refused_before_any_model_and_costs_nothing() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-bad-frame"));
    ready(&mut s).await;
    for (data, reason) in [
        (STANDARD.encode(b"GIF89a not a png"), "The screen picture must be a JPEG or a PNG."),
        ("%%%".to_owned(), "The screen picture is not base64."),
    ] {
        s.send(screen_help("What is this?", Some(json!({"media_type": "image/png", "data": data})))).await;
        let error = s.next().await;
        assert_eq!((error["code"].as_str(), error["message"].as_str()), (Some("frame_invalid"), Some(reason)));
    }
    s.send(json!({"type": "screen_help"})).await;
    assert_eq!(s.next().await["code"], "nothing_to_answer");
    assert!(h.mock(ProviderKind::Anthropic).requests().is_empty());
    assert!(h.reports.reports().iter().all(|r| !matches!(r, Report::Usage(_))));
}

#[tokio::test(start_paused = true)]
async fn the_picture_the_question_and_the_window_never_reach_a_log_or_a_report() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-private"));
    ready(&mut s).await;
    let frame = frame_json("04-user-controller.png");
    let data = frame["data"].as_str().unwrap().to_owned();
    let mut frame = frame;
    frame["source"] = json!("SECRET-WINDOW-TITLE");
    h.mock(ProviderKind::Anthropic).push(MockBehavior::Reply(CHANGE_ANSWER.into()));
    s.send(screen_help("SECRET-QUESTION add a phone field", Some(frame))).await;
    answer(&mut s).await;
    let events = h.telemetry.events();
    let look = events.iter().find_map(|e| match e {
        SessionEvent::ScreenHelp { frame_bytes, width, height, plan, outcome, cost_micros, .. } => Some((*frame_bytes, *width, *height, *plan, *outcome, *cost_micros)),
        _ => None,
    });
    let (bytes, width, height, plan, outcome, cost) = look.expect("a cost line per look");
    assert!(bytes > 10_000);
    assert_eq!((width, height, plan, outcome), (1100, 660, "ultra", "done"));
    assert!(cost > 0);
    let reports = h.reports.reports();
    let usage: Vec<_> = reports
        .iter()
        .filter_map(|r| match r {
            Report::Usage(u) => Some(u),
            _ => None,
        })
        .collect();
    assert_eq!(usage.len(), 1);
    assert_eq!((usage[0].trigger, usage[0].kind.as_str()), ("screen_look", "help_now"), "billed as help_now until the server takes screen_help");
    assert!(reports.iter().all(|r| !matches!(r, Report::Suggestion(_))), "no words of a screen answer are posted");
    let everything = format!("{events:?} {reports:?} {:?}", serde_json::to_string(&usage).unwrap());
    for secret in ["SECRET-WINDOW-TITLE", "SECRET-QUESTION", &data[..64], "phone"] {
        assert!(!everything.contains(secret), "{secret} leaked");
    }
}

#[tokio::test(start_paused = true)]
async fn the_fallback_answers_when_the_vision_model_fails() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-fallback"));
    ready(&mut s).await;
    let mock = h.mock(ProviderKind::Anthropic);
    mock.push(MockBehavior::Fail(ProviderError::Declined));
    mock.push(MockBehavior::Reply(CHANGE_ANSWER.into()));
    s.send(deeper("Can you add an optional phone number?", Some(frame_json("04-user-controller.png")))).await;
    let messages = answer(&mut s).await;
    assert_eq!(of_type(&messages, "screen_answer").len(), 1);
    let end = of_type(&messages, "suggestion_end")[0];
    assert_eq!(end["model"], "claude-haiku-5-5");
    let models: Vec<String> = mock.requests().into_iter().map(|(m, _)| m).collect();
    assert_eq!(models, ["claude-sonnet-5-5", "claude-haiku-5-5"]);
    assert_eq!(mock.images().iter().filter(|i| i.is_some()).count(), 2, "the fallback sees the picture too");

    tokio::time::sleep(Duration::from_secs(2)).await;
    mock.push(MockBehavior::Fail(ProviderError::Unavailable));
    mock.push(MockBehavior::Fail(ProviderError::Unavailable));
    s.send(deeper("And now?", Some(frame_json("03-login-controller.png")))).await;
    let error = s.next().await;
    let error = if error["type"] == "suggestion_start" { s.next().await } else { error };
    assert_eq!((error["code"].as_str(), error["retry"].as_bool()), (Some("provider_unavailable"), Some(true)));
    assert!(error["suggestion_id"].is_string());
}

#[tokio::test(start_paused = true)]
async fn cancel_stops_a_screen_answer_and_a_newer_question_takes_its_place() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-cancel"));
    ready(&mut s).await;
    let mock = h.mock(ProviderKind::Anthropic);
    mock.push(MockBehavior::Stall);
    s.send(screen_help("What is this?", Some(frame_json("01-dashboard-controller.png")))).await;
    let start = s.next().await;
    assert_eq!(start["kind"], "screen_help");
    s.send(json!({"type": "cancel", "suggestion_id": start["suggestion_id"]})).await;
    let end = s.next().await;
    assert_eq!((end["type"].as_str(), end["status"].as_str()), (Some("suggestion_end"), Some("cancelled")));
    assert_eq!(end["usage"]["estimated"], true);

    tokio::time::sleep(Duration::from_secs(2)).await;
    mock.push(MockBehavior::Stall);
    s.send(screen_help("What is this?", Some(frame_json("01-dashboard-controller.png")))).await;
    let first = s.next().await;
    tokio::time::sleep(Duration::from_secs(2)).await;
    s.send(screen_help("And this one?", Some(frame_json("03-login-controller.png")))).await;
    let superseded = s.next().await;
    assert_eq!((superseded["suggestion_id"].clone(), superseded["status"].as_str()), (first["suggestion_id"].clone(), Some("superseded")));
    let messages = answer(&mut s).await;
    assert_eq!(of_type(&messages, "screen_answer").len(), 1);
}

#[tokio::test(start_paused = true)]
async fn no_budget_means_no_screen_help_and_a_plain_reason() {
    let h = harness(RelayConfig::built_in());
    let mut poor = claims("s-poor");
    poor.budget.cents_left = 0;
    let mut s = h.connect(poor);
    ready(&mut s).await;
    s.send(screen_help("What is this?", Some(frame_json("01-dashboard-controller.png")))).await;
    let error = s.next().await;
    assert_eq!(error["code"], "budget_exhausted");
    assert!(h.mock(ProviderKind::Anthropic).requests().is_empty());
}

#[tokio::test(start_paused = true)]
async fn what_was_seen_on_screen_lets_a_later_question_name_that_file() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-memory"));
    ready(&mut s).await;
    let mock = h.mock(ProviderKind::Anthropic);
    mock.push(MockBehavior::Reply("SAY: I can see the ⟦orders⟧ ⟦dashboard⟧.\nSEEN: app/Http/Controllers/DashboardController.php, index".into()));
    s.send(screen_help("What is this?", Some(frame_json("01-dashboard-controller.png")))).await;
    answer(&mut s).await;
    tokio::time::sleep(Duration::from_secs(2)).await;
    let reply = "SAY: I'd add a ⟦status⟧ ⟦filter⟧.\nPLAN:\napp/Http/Controllers/DashboardController.php (edit)\nFILE: app/Http/Controllers/DashboardController.php\nLANGUAGE: php\nCODE:\n->when($request->status, fn ($q, $s) => $q->where('status', $s))\nEND CODE";
    mock.push(MockBehavior::Reply(reply.into()));
    s.send(json!({"type": "screen_help", "question": "How would we filter those by status?", "intent": "write"})).await;
    let messages = answer(&mut s).await;
    let screen = of_type(&messages, "screen_answer")[0];
    assert_eq!(screen["code"][0]["file_hint"], "app/Http/Controllers/DashboardController.php", "seen earlier, so not invented");
}

#[tokio::test]
async fn a_large_picture_fits_in_one_message_over_the_websocket() {
    let listening = listen(RelayConfig::built_in()).await;
    let token = sign(&claims("s-ws-screen"));
    let mut socket = open(listening.addr, Some(&token)).await.expect("connect");
    assert_eq!(receive(&mut socket).await["type"], "ready");
    let fixture = std::fs::read(std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("eval/screen/frames/04-user-controller.png")).unwrap();
    // A real header and 1.3 MB after it: as large as a picture may be.
    let mut bytes = fixture[..33].to_vec();
    bytes.resize(1_300_000, 0);
    let message = json!({"type": "screen_help", "seq": 2, "question": "What is this?",
                         "frame": {"media_type": "image/png", "data": STANDARD.encode(&bytes), "source": "Editor"}});
    assert!(message.to_string().len() < 2 * 1024 * 1024 && message.to_string().len() > 1_700_000);
    send(&mut socket, message).await;
    let seen = receive_until(&mut socket, "suggestion_end").await;
    assert!(seen.iter().any(|m| m["type"] == "screen_answer"), "{seen:?}");
}

/// Sends a picture and returns `looks_left` from its answer, or the error code.
async fn look(s: &mut Driver, file: &str) -> String {
    s.send(screen_help("What is this?", Some(frame_json(file)))).await;
    let messages = answer(s).await;
    tokio::time::sleep(Duration::from_secs(2)).await;
    match of_type(&messages, "screen_answer").first() {
        Some(screen) => screen["looks_left"].to_string(),
        None => messages.last().unwrap()["code"].as_str().unwrap().to_owned(),
    }
}

#[tokio::test(start_paused = true)]
async fn looks_outlive_a_reconnect_after_the_grace_period() {
    let mut config = RelayConfig::built_in();
    config.screen_help.looks_per_session.ultra = 2;
    let h = harness(config);
    let token = claims("s-grace-looks");
    let mut s = h.connect(token.clone());
    ready(&mut s).await;
    assert_eq!(look(&mut s, "01-dashboard-controller.png").await, "1");
    drop(s);
    // Past the 120 s grace: the session ends, its ledger stays.
    tokio::time::sleep(Duration::from_secs(300)).await;
    let mut again = h.connect(token);
    let ready = again.next().await;
    assert_eq!((ready["type"].as_str(), ready["resumed"].as_bool()), (Some("ready"), Some(false)), "a new session");
    assert_eq!(look(&mut again, "03-login-controller.png").await, "0", "the first look is still counted");
    assert_eq!(look(&mut again, "04-user-controller.png").await, "screen_help_limit");
}

#[tokio::test(start_paused = true)]
async fn going_back_to_an_earlier_token_never_gives_looks_back() {
    let h = harness(RelayConfig::built_in());
    let mut x = claims("s-token-looks");
    x.screen_looks_left = Some(2);
    x.jti = Some("jti-x".into());
    let mut y = x.clone();
    y.jti = Some("jti-y".into());
    let mut s = h.connect(x.clone());
    ready(&mut s).await;
    assert_eq!(look(&mut s, "01-dashboard-controller.png").await, "1");
    // A newer token: the server counted that look, so it says 1 left, from its own arrival.
    y.screen_looks_left = Some(1);
    s.send(json!({"type": "token_refresh", "token": sign(&y)})).await;
    assert_eq!(s.next().await["type"], "token_refreshed");
    assert_eq!(look(&mut s, "03-login-controller.png").await, "0");
    // Back to the first token: it counts from its own first arrival, so both looks stay used.
    s.send(json!({"type": "token_refresh", "token": sign(&x)})).await;
    assert_eq!(s.next().await["type"], "token_refreshed");
    assert_eq!(look(&mut s, "04-user-controller.png").await, "screen_help_limit");
}

#[tokio::test(start_paused = true)]
async fn without_the_month_count_no_picture_is_taken_but_text_questions_work() {
    let h = harness(RelayConfig::built_in());
    let mut token = claims("s-no-claim");
    token.screen_looks_left = None;
    let mut s = h.connect(token);
    ready(&mut s).await;
    s.send(screen_help("What is this?", Some(frame_json("01-dashboard-controller.png")))).await;
    let refused = s.next().await;
    assert_eq!((refused["code"].as_str(), refused["retry"].as_bool()), (Some("screen_help_unavailable"), Some(false)));
    assert!(h.mock(ProviderKind::Anthropic).requests().is_empty());
    s.send(screen_help("Could you write the SQL for orders per customer?", None)).await;
    let messages = answer(&mut s).await;
    let screen = of_type(&messages, "screen_answer")[0];
    assert_eq!((screen["intent"].as_str(), screen["looks_left"].is_null()), (Some("write"), true));
}

#[tokio::test(start_paused = true)]
async fn a_repeated_picture_is_recorded_as_a_repeat_and_a_failed_answer_gives_its_look_back() {
    let mut config = RelayConfig::built_in();
    config.screen_help.looks_per_session.ultra = 1;
    let h = harness(config);
    let mut s = h.connect(claims("s-repeat"));
    ready(&mut s).await;
    let mock = h.mock(ProviderKind::Anthropic);
    // Both models of the plain look fail.
    mock.push(MockBehavior::Fail(ProviderError::Unavailable));
    mock.push(MockBehavior::Fail(ProviderError::Unavailable));
    assert_eq!(look(&mut s, "01-dashboard-controller.png").await, "provider_unavailable");
    assert_eq!(look(&mut s, "01-dashboard-controller.png").await, "0", "the failed look was given back");
    assert_eq!(look(&mut s, "01-dashboard-controller.png").await, "0", "the same picture again is no new look");
    let triggers: Vec<(&str, &str)> = h
        .reports
        .reports()
        .iter()
        .filter_map(|r| match r {
            Report::Usage(u) => Some((u.trigger, u.outcome)),
            _ => None,
        })
        .collect();
    assert_eq!(triggers, [("screen_look", "error"), ("screen_look", "done"), ("screen_repeat", "done")]);
}

#[tokio::test(start_paused = true)]
async fn the_spoken_part_streams_before_the_answer_on_light_and_on_standard() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(free_claims("s-stream"));
    ready(&mut s).await;
    let reply = "SAY: I can see the ⟦LoginController⟧ here. It checks the ⟦email⟧ and the password.\nNEXT: NONE\nSEEN: LoginController.php\nPLAN: NONE\nFILE: NONE\nLANGUAGE: php\nCODE:\nAuth::attempt($credentials);\nEND CODE";
    h.mock(ProviderKind::Anthropic).push(MockBehavior::Reply(reply.into()));
    s.send(screen_help("What does this do?", Some(frame_json("03-login-controller.png")))).await;
    let messages = answer(&mut s).await;
    let kinds: Vec<&str> = messages.iter().map(|m| m["type"].as_str().unwrap()).collect();
    assert_eq!(kinds, ["suggestion_start", "say_delta", "say_delta", "screen_answer", "suggestion_end"]);
    let deltas: Vec<&str> = of_type(&messages, "say_delta").iter().map(|m| m["text"].as_str().unwrap()).collect();
    assert_eq!(deltas, ["I can see the ⟦LoginController⟧ here.", "It checks the ⟦email⟧ and the password."]);
    assert!(of_type(&messages, "say_delta").iter().all(|m| m["reset"] == false));

    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-held"));
    ready(&mut s).await;
    h.mock(ProviderKind::Anthropic).push(MockBehavior::Reply(reply.into()));
    s.send(deeper("What does this do?", Some(frame_json("03-login-controller.png")))).await;
    let messages = answer(&mut s).await;
    assert_eq!(of_type(&messages, "say_delta").len(), 2, "a hold never holds back the first words");
    assert_eq!(of_type(&messages, "suggestion_start")[0]["model"], "claude-sonnet-5-5");

    let mut config = RelayConfig::built_in();
    config.screen_help.stream_held_models = false;
    let h = harness(config);
    let mut s = h.connect(claims("s-held-off"));
    ready(&mut s).await;
    h.mock(ProviderKind::Anthropic).push(MockBehavior::Reply(reply.into()));
    s.send(deeper("What does this do?", Some(frame_json("03-login-controller.png")))).await;
    assert!(of_type(&answer(&mut s).await, "say_delta").is_empty(), "turned off: Sonnet answers whole");
}

#[tokio::test(start_paused = true)]
async fn a_refusal_after_the_first_words_replaces_them_with_a_calm_line_and_is_counted() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-refused"));
    ready(&mut s).await;
    let refused = "SAY: I can see the ⟦login⟧ code here. It checks the ⟦password⟧ first.\nNEXT: NONE\nPLAN: NONE\nFILE: NONE\nLANGUAGE: php\nCODE:\nx();";
    let mock = h.mock(ProviderKind::Anthropic);
    mock.push(MockBehavior::ReplyThenFail(refused.into(), ProviderError::Declined));
    mock.push(MockBehavior::Reply("SAY: This is the ⟦LoginController⟧. It signs the ⟦user⟧ in.\nNEXT: NONE".into()));
    s.send(deeper("What does this do?", Some(frame_json("03-login-controller.png")))).await;
    let messages = answer(&mut s).await;
    let deltas: Vec<(&str, bool)> =
        of_type(&messages, "say_delta").iter().map(|m| (m["text"].as_str().unwrap(), m["reset"].as_bool().unwrap())).collect();
    assert_eq!(
        deltas,
        [
            ("I can see the ⟦login⟧ code here.", false),
            ("It checks the ⟦password⟧ first.", false),
            ("Let me take a closer look at that and come back to it.", true),
            ("This is the ⟦LoginController⟧.", true),
            ("It signs the ⟦user⟧ in.", false),
        ],
        "the refused words go at once; the fallback's words replace the calm line"
    );
    assert_eq!(of_type(&messages, "screen_answer")[0]["say"], "This is the ⟦LoginController⟧. It signs the ⟦user⟧ in.");
    assert_eq!(of_type(&messages, "suggestion_end")[0]["model"], "claude-haiku-5-5");

    // Both refuse: the calm line is the answer; the look counted when the first words were shown.
    tokio::time::sleep(Duration::from_secs(2)).await;
    mock.push(MockBehavior::ReplyThenFail(refused.into(), ProviderError::Declined));
    mock.push(MockBehavior::ReplyThenFail(refused.into(), ProviderError::Declined));
    s.send(deeper("And this?", Some(frame_json("04-user-controller.png")))).await;
    let messages = answer(&mut s).await;
    let screen = of_type(&messages, "screen_answer")[0];
    assert_eq!(screen["say"], "Let me take a closer look at that and come back to it.");
    assert_eq!(screen["looks_left"], 198, "words were shown for both pictures");
    let refusals: Vec<u32> = h
        .telemetry
        .events()
        .iter()
        .filter_map(|e| match e {
            SessionEvent::ScreenRefused { refusals, .. } => Some(*refusals),
            _ => None,
        })
        .collect();
    assert_eq!(refusals, [1, 2, 3], "each refusal after shown words is logged with the session's count");
}

#[tokio::test(start_paused = true)]
async fn an_answer_cut_at_its_output_limit_says_so() {
    let mut config = RelayConfig::built_in();
    config.screen_help.max_output_tokens.change = 30;
    let h = harness(config);
    let mut s = h.connect(claims("s-cut"));
    ready(&mut s).await;
    let cut = format!("{CHANGE_ANSWER}\n{}", "x ".repeat(40));
    h.mock(ProviderKind::Anthropic).push(MockBehavior::Reply(cut));
    s.send(screen_help("Can you add an optional phone number?", Some(frame_json("04-user-controller.png")))).await;
    let messages = answer(&mut s).await;
    assert_eq!(of_type(&messages, "screen_answer")[0]["truncated"], true);

    tokio::time::sleep(Duration::from_secs(2)).await;
    h.mock(ProviderKind::Anthropic).push(MockBehavior::Reply("SAY: I see a ⟦short⟧ ⟦answer⟧.".into()));
    s.send(screen_help("What is this?", Some(frame_json("01-dashboard-controller.png")))).await;
    assert_eq!(of_type(&answer(&mut s).await, "screen_answer")[0]["truncated"], false);
}

#[tokio::test(start_paused = true)]
async fn a_refused_picture_is_not_tried_again_or_charged_another_invalid_request_moves_on_and_a_panic_is_charged() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-invalid"));
    ready(&mut s).await;
    let mock = h.mock(ProviderKind::Anthropic);
    mock.push(MockBehavior::Fail(ProviderError::ImageRejected));
    s.send(screen_help("What is this?", Some(frame_json("01-dashboard-controller.png")))).await;
    let messages = answer(&mut s).await;
    let error = messages.last().unwrap();
    assert_eq!((error["code"].as_str(), error["retry"].as_bool()), (Some("frame_invalid"), Some(false)));
    assert_eq!(mock.requests().len(), 1, "the fallback would get the same picture");
    let usage = |h: &Harness| -> Vec<f64> {
        h.reports
            .reports()
            .iter()
            .filter_map(|r| match r {
                Report::Usage(u) => Some(u.cost_usd),
                _ => None,
            })
            .collect()
    };
    assert_eq!(usage(&h), [0.0], "refused unprocessed: nothing billed");

    // A 404 (a model the provider doesn't know): the next model answers, and the refused request costs nothing.
    tokio::time::sleep(Duration::from_secs(2)).await;
    mock.push(MockBehavior::Fail(ProviderError::Invalid));
    s.send(deeper("What is this?", Some(frame_json("03-login-controller.png")))).await;
    let messages = answer(&mut s).await;
    assert_eq!(of_type(&messages, "suggestion_end")[0]["model"], "claude-haiku-5-5");
    let answered = usage(&h)[1];
    let haiku_only = of_type(&messages, "suggestion_end")[0]["usage"]["cost_usd"].as_f64().unwrap();
    assert_eq!(answered, haiku_only, "only the answer is billed");

    tokio::time::sleep(Duration::from_secs(2)).await;
    mock.push(MockBehavior::Panic);
    s.send(screen_help("What is this?", Some(frame_json("01-dashboard-controller.png")))).await;
    let messages = answer(&mut s).await;
    assert_eq!(messages.last().unwrap()["code"], "provider_unavailable");
    assert!(usage(&h)[2] > 0.0, "the request may have been taken: its estimate is charged");
}

#[tokio::test(start_paused = true)]
async fn a_look_counts_once_its_first_words_are_shown_even_if_it_is_then_cancelled() {
    let mut config = RelayConfig::built_in();
    config.screen_help.looks_per_session.free = 2;
    // Slow words, so the cancel comes while the answer is still being written.
    config.models.get_mut("claude-haiku-5-5").unwrap().mock.token_ms = 1000;
    let h = harness(config);
    let mut s = h.connect(free_claims("s-partial"));
    ready(&mut s).await;
    let long = format!("SAY: I can see the ⟦dashboard⟧ here. {}\nNEXT: NONE", "It loads the orders. ".repeat(20));
    h.mock(ProviderKind::Anthropic).push(MockBehavior::Reply(long));
    s.send(screen_help("What is this?", Some(frame_json("01-dashboard-controller.png")))).await;
    let start = s.next().await;
    let first = s.next().await;
    assert_eq!((first["type"].as_str(), first["text"].as_str()), (Some("say_delta"), Some("I can see the ⟦dashboard⟧ here.")));
    s.send(json!({"type": "cancel", "suggestion_id": start["suggestion_id"]})).await;
    let end = s.next().await;
    assert_eq!((end["type"].as_str(), end["status"].as_str()), (Some("suggestion_end"), Some("cancelled")));
    assert!(end["usage"]["output_tokens"].as_u64().unwrap() > 0, "the words shown are charged");
    let record = h.reports.reports().into_iter().find_map(|r| match r {
        Report::Usage(u) => Some((u.trigger, u.outcome)),
        _ => None,
    });
    assert_eq!(record, Some(("screen_look", "partial")), "the server counts it too");
    tokio::time::sleep(Duration::from_secs(2)).await;
    assert_eq!(look(&mut s, "03-login-controller.png").await, "0", "one fewer left");
    assert_eq!(look(&mut s, "04-user-controller.png").await, "screen_help_limit");
}

fn pro_claims(session: &str) -> assist_relay::auth::Claims {
    let mut claims = claims(session);
    claims.plan = Plan::Pro;
    claims.modes = vec![Mode::Fast, Mode::Balanced];
    claims
}

/// The model each request went to, in order.
fn models_asked(h: &Harness) -> Vec<String> {
    h.mock(ProviderKind::Anthropic).requests().into_iter().map(|(m, _)| m).collect()
}

fn deeper_flags(h: &Harness) -> Vec<bool> {
    h.reports
        .reports()
        .iter()
        .filter_map(|r| match r {
            Report::Usage(u) => Some(u.deeper),
            _ => None,
        })
        .collect()
}

#[tokio::test(start_paused = true)]
async fn plain_looks_use_the_tier_s_model_and_go_deeper_the_plan_s() {
    // Pro on Standard: plain on Sonnet, deeper on Sonnet; Best asked for but not in the plan stays Sonnet.
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(pro_claims("s-route-pro"));
    ready(&mut s).await;
    s.send(json!({"type": "context_update", "settings": {"mode": "deep"}})).await;
    s.send(screen_help("What is this?", Some(frame_json("01-dashboard-controller.png")))).await;
    answer(&mut s).await;
    tokio::time::sleep(Duration::from_secs(2)).await;
    s.send(deeper("What is this?", Some(frame_json("01-dashboard-controller.png")))).await;
    answer(&mut s).await;
    assert_eq!(models_asked(&h), ["claude-sonnet-5-5", "claude-sonnet-5-5"], "Best needs a plan with mode deep");
    assert_eq!(deeper_flags(&h), [false, true], "the usage record says which was a Go deeper");
    let serialized = h
        .reports
        .reports()
        .iter()
        .filter_map(|r| match r {
            Report::Usage(u) => Some(serde_json::to_value(u).unwrap()),
            _ => None,
        })
        .collect::<Vec<_>>();
    assert!(serialized[0].get("deeper").is_none() && serialized[1]["deeper"] == true);

    // Business with Best chosen: plain on Sonnet, deeper on Opus.
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-route-best"));
    ready(&mut s).await;
    s.send(json!({"type": "context_update", "settings": {"mode": "deep"}})).await;
    s.send(screen_help("What is this?", Some(frame_json("01-dashboard-controller.png")))).await;
    answer(&mut s).await;
    tokio::time::sleep(Duration::from_secs(2)).await;
    s.send(deeper("What is this?", Some(frame_json("01-dashboard-controller.png")))).await;
    answer(&mut s).await;
    assert_eq!(models_asked(&h), ["claude-sonnet-5-5", "claude-opus-5-5"]);

    // Free (Light): plain on Haiku, and no Go deeper.
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(free_claims("s-route-free"));
    ready(&mut s).await;
    s.send(screen_help("What is this?", Some(frame_json("01-dashboard-controller.png")))).await;
    answer(&mut s).await;
    tokio::time::sleep(Duration::from_secs(2)).await;
    s.send(deeper("What is this?", Some(frame_json("01-dashboard-controller.png")))).await;
    assert_eq!(s.next().await, json!({"type": "upgrade_hint", "code": "tier_locked", "tier": "standard"}), "the upgrade line");
    let refused = s.next().await;
    assert_eq!((refused["code"].as_str(), refused["retry"].as_bool()), (Some("tier_locked"), Some(false)));
    assert_eq!(models_asked(&h), ["claude-haiku-5-5"]);
}

#[tokio::test(start_paused = true)]
async fn the_super_admin_s_looks_have_no_session_cap() {
    let mut config = RelayConfig::built_in();
    config.screen_help.looks_per_session.ultra = 1;
    let h = harness(config);
    // Every tier and feature, a large month count and no Go deeper count: the super admin's token.
    let mut token = claims("s-super-looks");
    token.tiers = Some(vec!["light".into(), "standard".into(), "best".into()]);
    token.screen_looks_left = Some(100_000);
    let mut s = h.connect(token);
    ready(&mut s).await;
    assert_eq!(look(&mut s, "01-dashboard-controller.png").await, "99999");
    assert_eq!(look(&mut s, "03-login-controller.png").await, "99998", "past the session's cap of 1");
}

#[tokio::test(start_paused = true)]
async fn go_deeper_stops_at_the_session_s_cap_even_after_a_reconnect_and_plain_looks_go_on() {
    let mut config = RelayConfig::built_in();
    config.screen_help.deeper_per_session.pro = 1;
    let h = harness(config);
    let token = pro_claims("s-deeper-cap");
    let mut s = h.connect(token.clone());
    ready(&mut s).await;
    s.send(deeper("What is this?", Some(frame_json("01-dashboard-controller.png")))).await;
    assert_eq!(of_type(&answer(&mut s).await, "screen_answer").len(), 1);
    drop(s);
    // Past the 120 s grace: a new session on the same ledger.
    tokio::time::sleep(Duration::from_secs(300)).await;
    let mut s = h.connect(token);
    ready(&mut s).await;
    s.send(deeper("And this?", Some(frame_json("03-login-controller.png")))).await;
    let refused = s.next().await;
    assert_eq!((refused["code"].as_str(), refused["retry"].as_bool()), (Some("deeper_used_up"), Some(false)));
    let mut with_files = screen_help("And this?", None);
    with_files["project"] = project(false, json!([{"path": "a.php", "text": "<?php"}]));
    s.send(with_files).await;
    assert_eq!(s.next().await["code"], "deeper_used_up", "project files go deeper too");
    s.send(screen_help("What is this?", Some(frame_json("03-login-controller.png")))).await;
    assert_eq!(of_type(&answer(&mut s).await, "screen_answer").len(), 1, "plain looks go on");
}

#[tokio::test(start_paused = true)]
async fn a_picture_sent_on_its_own_is_refused_on_every_plan() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-auto-business"));
    ready(&mut s).await;
    let mut auto = screen_help("What does this do?", Some(frame_json("01-dashboard-controller.png")));
    auto["trigger"] = json!("auto");
    s.send(auto).await;
    assert_eq!(s.next().await["code"], "frame_skipped");
    assert!(models_asked(&h).is_empty());
}

fn project(connected: bool, files: Value) -> Value {
    json!({"connected": connected, "files": files})
}

#[tokio::test(start_paused = true)]
async fn project_files_go_deeper_and_edits_come_only_when_the_folder_is_connected() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-project"));
    ready(&mut s).await;
    let file = "app/Http/Controllers/UserController.php";
    let text = "<?php\n            'email' => ['required', 'email'],\n";
    let reply = format!(
        "SAY: I'd add an optional ⟦phone⟧ ⟦rule⟧.\nPLAN:\n{file} (+1 line)\nFILE: {file}\nLANGUAGE: php\nCODE:\n'phone' => ['nullable'],\nEND CODE\nEDIT: {file}\nFIND:\n            'email' => ['required', 'email'],\nREPLACE:\n            'email' => ['required', 'email'],\n            'phone' => ['nullable'],\nEND EDIT"
    );
    let files = json!([{"path": file, "text": text}]);
    for (connected, session_edits) in [(true, true), (false, false)] {
        h.mock(ProviderKind::Anthropic).push(MockBehavior::Reply(reply.clone()));
        let mut message = screen_help("Can you add an optional phone number?", Some(frame_json("04-user-controller.png")));
        message["project"] = project(connected, files.clone());
        s.send(message).await;
        let messages = answer(&mut s).await;
        assert_eq!(of_type(&messages, "suggestion_start")[0]["model"], "claude-sonnet-5-5", "project files go deeper");
        let screen = of_type(&messages, "screen_answer")[0];
        assert_eq!(screen.get("edits").is_some(), session_edits, "{screen}");
        if session_edits {
            assert_eq!(screen["edits"], json!([{"path": file, "find": "            'email' => ['required', 'email'],", "replace": "            'email' => ['required', 'email'],\n            'phone' => ['nullable'],"}]));
        }
        tokio::time::sleep(Duration::from_secs(2)).await;
    }
    assert_eq!(deeper_flags(&h), [true, true]);

    let big = json!([{"path": "a.php", "text": "x".repeat(49_153)}]);
    let mut message = screen_help("And this?", None);
    message["project"] = project(true, big);
    s.send(message).await;
    assert_eq!(s.next().await["code"], "project_too_large");
    let nine: Vec<Value> = (0..9).map(|i| json!({"path": format!("f{i}.php"), "text": "x"})).collect();
    let mut message = screen_help("And this?", None);
    message["project"] = project(true, json!(nine));
    s.send(message).await;
    assert_eq!(s.next().await["code"], "project_too_large");
    assert!(!format!("{:?} {:?}", h.telemetry.events(), h.reports.reports()).contains("'email'"), "file text is never logged");
}

#[tokio::test(start_paused = true)]
async fn a_text_request_s_413_is_not_called_a_picture_problem_and_stopped_words_charge_all_they_wrote() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-minors"));
    ready(&mut s).await;
    h.mock(ProviderKind::Anthropic).push(MockBehavior::Fail(ProviderError::ImageRejected));
    s.send(screen_help("Could you write the SQL for orders per customer?", None)).await;
    assert_eq!(answer(&mut s).await.last().unwrap()["code"], "provider_unavailable");

    // The model writes a sentence, then a long code block the card never shows; the cancel charges all of it.
    let mut config = RelayConfig::built_in();
    config.models.get_mut("claude-sonnet-5-5").unwrap().mock.token_ms = 1000;
    let h = harness(config);
    let mut s = h.connect(claims("s-raw-charge"));
    ready(&mut s).await;
    let code = "let value = 1; ".repeat(40);
    let reply = format!("SAY: I'd use a ⟦loop⟧. It's ⟦short⟧.\nNEXT: NONE\nFILE: NONE\nLANGUAGE: javascript\nCODE:\n{code}\nEND CODE");
    h.mock(ProviderKind::Anthropic).push(MockBehavior::Reply(reply));
    s.send(screen_help("Write a loop", None)).await;
    let start = s.next().await;
    while s.next().await["type"] != "say_delta" {}
    // Half a minute of code the card never shows (within the 45 s answer limit).
    tokio::time::sleep(Duration::from_secs(30)).await;
    s.send(json!({"type": "cancel", "suggestion_id": start["suggestion_id"]})).await;
    let end = loop {
        let message = s.next().await;
        assert_ne!(message["type"], "error", "{message}");
        if message["type"] == "suggestion_end" {
            break message;
        }
    };
    assert!(end["usage"]["output_tokens"].as_u64().unwrap() > 20, "more than the shown sentence: {end}");
}

#[tokio::test]
async fn the_largest_screen_help_fits_in_one_message() {
    let listening = listen(RelayConfig::built_in()).await;
    let token = sign(&claims("s-ws-largest"));
    let mut socket = open(listening.addr, Some(&token)).await.expect("connect");
    assert_eq!(receive(&mut socket).await["type"], "ready");
    // A real JPEG header, then 1.4 MB in all: the largest picture allowed.
    let jpeg = std::fs::read(std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("eval/screen/frames/06-shared-checkout-button.jpg")).unwrap();
    let mut bytes = jpeg[..jpeg.len().min(4096)].to_vec();
    bytes.resize(1_400_000, 0);
    let files: Vec<Value> =
        (0..8).map(|i| json!({"path": format!("app/File{i}.php"), "text": "<?php echo 'a';\n".repeat(384)})).collect();
    let text_bytes: usize = files.iter().map(|f| f["text"].as_str().unwrap().len()).sum();
    assert_eq!(text_bytes, 49_152, "48 KB of project files");
    let message = json!({"type": "screen_help", "seq": 2, "question": "q".repeat(1000), "deeper": false,
                         "project": {"connected": true, "files": files},
                         "frame": {"media_type": "image/jpeg", "data": STANDARD.encode(&bytes), "source": "s".repeat(200)}});
    let size = message.to_string().len();
    assert!(size < 2_097_152, "{size} bytes: under max_message_bytes");
    send(&mut socket, message).await;
    let seen = receive_until(&mut socket, "suggestion_end").await;
    assert!(seen.iter().any(|m| m["type"] == "screen_answer"), "{seen:?}");
}
