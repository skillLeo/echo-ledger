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
async fn standard_sends_the_picture_to_sonnet_and_answers_with_say_plan_code_and_the_caveat() {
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
    assert_eq!(h.mock(ProviderKind::Anthropic).outputs().last(), Some(&500), "an explanation's longest answer");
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
    s.send(screen_help("Can you add an optional phone number?", Some(frame_json("04-user-controller.png")))).await;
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
    s.send(screen_help("And now?", Some(frame_json("03-login-controller.png")))).await;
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
