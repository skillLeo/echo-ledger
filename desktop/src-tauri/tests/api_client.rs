//! The typed API client against an in-process HTTP server: request shape (method, path, headers, bodies),
//! authentication, error mapping for every status the server documents, and transport failures.

mod common;

use std::time::Duration;

use serde_json::{Value, json};

use common::{Action, MockServer, Reply, Router, fixture, query_pairs, query_value, sha256_hex};
use desktop_lib::error::{AppError, Connection, NetworkFailure};
use desktop_lib::net::api::{ApiClient, ApiClientCache, multipart_file, with_client_fallback};
use desktop_lib::net::models::*;

const TOKEN: &str = "7|eld_TOKEN_PLACEHOLDER";

fn client(server: &MockServer) -> ApiClient {
    ApiClient::new(&server.base_url(), &[], Some(TOKEN.to_string())).expect("local client")
}

fn anonymous(server: &MockServer) -> ApiClient {
    ApiClient::new(&server.base_url(), &[], None).expect("local client")
}

fn server_error(result: Result<impl std::fmt::Debug, AppError>) -> (u16, String) {
    match result {
        Err(AppError::Server {
            status, message, ..
        }) => (status, message),
        other => panic!("expected a server error, got {other:?}"),
    }
}

// ---- Construction ----------------------------------------------------------------------------------------------

#[test]
fn base_urls_are_trimmed_and_normalised() {
    common::init_tls();
    let c = ApiClient::new("  https://ledger.example.com///  ", &[], None).unwrap();
    assert_eq!(c.base_url(), "https://ledger.example.com");
    let c = ApiClient::new("http://localhost:8000/", &[], None).unwrap();
    assert_eq!(c.base_url(), "http://localhost:8000");
}

#[test]
fn plain_http_to_a_remote_host_is_refused() {
    common::init_tls();
    for url in [
        "http://ledger.example.com",
        "http://192.168.1.20:8000",
        "ftp://ledger.example.com",
        "ledger.example.com",
        "",
        "   ",
        "file:///etc/passwd",
    ] {
        assert!(
            ApiClient::new(url, &[], None).is_err(),
            "{url:?} must be rejected"
        );
    }
}

#[test]
fn https_and_loopback_http_are_accepted() {
    common::init_tls();
    for url in [
        "https://ledger.example.com",
        "https://ledger.example.com:8443/base",
        "http://localhost",
        "http://localhost:8000",
        "http://127.0.0.1:8000",
        "http://[::1]:8000",
    ] {
        assert!(
            ApiClient::new(url, &[], None).is_ok(),
            "{url:?} must be accepted"
        );
    }
}

#[test]
fn hosts_that_merely_start_like_loopback_are_not_treated_as_local() {
    common::init_tls();
    let tricky = [
        "http://localhost.attacker.example",
        "http://localhost@attacker.example/",
        "http://127.0.0.1.attacker.example",
        "http://127.0.0.1@attacker.example",
        "http://localhost:80@attacker.example",
    ];
    let accepted: Vec<&str> = tricky
        .into_iter()
        .filter(|url| ApiClient::new(url, &[], None).is_ok())
        .collect();
    assert!(
        accepted.is_empty(),
        "cleartext HTTP accepted for non-loopback hosts: {accepted:?}"
    );
}

#[test]
fn without_a_token_authenticated_calls_fail_before_touching_the_network() {
    let server = MockServer::start(Router::new());
    let c = anonymous(&server);
    let rt = tokio::runtime::Runtime::new().unwrap();
    rt.block_on(async {
        assert!(matches!(c.config().await, Err(AppError::NotPaired)));
        assert!(matches!(c.clients().await, Err(AppError::NotPaired)));
        assert!(matches!(
            c.library(None, None).await,
            Err(AppError::NotPaired)
        ));
        assert!(matches!(c.complete("x").await, Err(AppError::NotPaired)));
        assert!(matches!(
            c.delete_session("x").await,
            Err(AppError::NotPaired)
        ));
    });
    assert!(server.requests().is_empty());
}

// ---- Request shape ---------------------------------------------------------------------------------------------

#[tokio::test]
async fn config_is_a_bearer_authenticated_json_get() {
    let server = MockServer::start(Router::new().fixed(
        "GET",
        "/api/config",
        Reply::json(200, fixture("config.json")),
    ));
    let config = client(&server).config().await.unwrap();
    assert_eq!(config.retention_days, 30);

    let requests = server.requests();
    assert_eq!(requests.len(), 1);
    let r = &requests[0];
    assert_eq!((r.method.as_str(), r.path()), ("GET", "/api/config"));
    assert_eq!(
        r.header("authorization"),
        Some(format!("Bearer {TOKEN}").as_str())
    );
    assert_eq!(r.header("accept"), Some("application/json"));
    assert_eq!(
        r.header("user-agent"),
        Some(concat!("EchoLedger-Desktop/", env!("CARGO_PKG_VERSION")))
    );
    // The server keeps it as the device's app version.
    assert_eq!(r.header("x-app-version"), Some(env!("CARGO_PKG_VERSION")));
}

#[tokio::test]
async fn register_sends_the_pairing_code_without_any_credentials() {
    let server = MockServer::start(Router::new().fixed(
        "POST",
        "/api/devices/register",
        Reply::json(201, fixture("register_201.json")),
    ));
    let registered = anonymous(&server)
        .register("ABCD-EFGH", "Work laptop", "windows", "build 26300")
        .await
        .unwrap();
    assert_eq!(registered.device.id, "01JB8Q3R0Z5V1K7M9N2P4S6T8W");
    assert!(registered.token.starts_with("7|"));

    let r = &server.requests()[0];
    assert_eq!(r.header("authorization"), None);
    assert_eq!(r.header("content-type"), Some("application/json"));
    assert_eq!(r.header("accept"), Some("application/json"));
    assert_eq!(
        r.json(),
        json!({"pairing_code": "ABCD-EFGH", "name": "Work laptop", "platform": "windows", "app_version": env!("CARGO_PKG_VERSION"), "os_version": "build 26300"})
    );
}

#[tokio::test]
async fn an_invalid_pairing_code_surfaces_the_server_message() {
    let body = json!({"message": "The pairing code is invalid, expired or already used.", "errors": {"pairing_code": ["The pairing code is invalid, expired or already used."]}});
    let server = MockServer::start(Router::new().fixed(
        "POST",
        "/api/devices/register",
        Reply::json(422, body),
    ));
    let (status, message) = server_error(
        anonymous(&server)
            .register("BAD", "pc", "windows", "")
            .await,
    );
    assert_eq!(
        (status, message.as_str()),
        (422, "The pairing code is invalid, expired or already used.")
    );
}

#[tokio::test]
async fn stt_token_requests_name_the_channels_and_the_sample_rate() {
    let server = MockServer::start(Router::new().fixed(
        "POST",
        "/api/stt/token",
        Reply::json(200, fixture("stt_token_assemblyai.json")),
    ));
    let token = client(&server)
        .stt_token(
            "live_captions",
            &["me", "client"],
            Some("01JB8Q4C1D2E3F4G5H6J7K8M9N"),
            None,
            None,
        )
        .await
        .unwrap();
    assert_eq!(token.grants.len(), 2);
    let r = &server.requests()[0];
    assert_eq!(
        r.json(),
        json!({"use_case": "live_captions", "channels": ["me", "client"], "client_id": "01JB8Q4C1D2E3F4G5H6J7K8M9N", "sample_rate": 16000, "protocols": ["soniox_rt_header", "soniox_rt"],
               "reports_all": true, "changes_engine": true})
    );

    client(&server)
        .stt_token("dictation", &["me"], None, None, None)
        .await
        .unwrap();
    assert_eq!(server.requests()[1].json()["client_id"], Value::Null);
}

#[tokio::test]
async fn stt_tokens_say_the_app_speaks_soniox_and_ask_for_it_only_as_the_fallback() {
    let server = MockServer::start(Router::new().fixed("POST", "/api/stt/token", Reply::json(200, fixture("stt_token_soniox.json"))));
    let c = client(&server);
    let token = c.stt_token_with("live_captions", &["me", "client"], None, Some("S1"), None, true, Some("assemblyai")).await.unwrap();
    let asked = server.requests()[0].json();
    assert_eq!((&asked["protocols"], &asked["fallback"]), (&json!(["soniox_rt_header", "soniox_rt"]), &json!("soniox")), "{asked}");
    assert_eq!(asked["refused"], "assemblyai", "the engine that turned the stream away is named: {asked}");
    c.stt_token_with("dictation", &["me"], None, None, None, false, None).await.unwrap();
    let asked = server.requests()[1].json();
    assert_eq!(asked["protocols"], json!(["soniox_rt_header", "soniox_rt"]), "every start says it speaks Soniox: {asked}");
    assert!(asked.get("fallback").is_none(), "Soniox is asked for only after the refusals: {asked}");

    // The server's Soniox grant: one temporary key per channel, in its configuration; no session limit.
    assert_eq!(token.provider.as_deref(), Some("soniox"));
    assert_eq!(token.grants.len(), 2);
    for grant in &token.grants {
        assert_eq!(desktop_lib::stt::stream::Protocol::from_grant(grant), Some(desktop_lib::stt::stream::Protocol::SonioxRt));
        assert_eq!(grant.max_session_seconds, None);
        assert_eq!(grant.init_messages.len(), 1);
        assert!(grant.init_messages[0]["api_key"].as_str().is_some_and(|k| k.starts_with("temp:")));
    }
}

/// API 2.0.0-ck (MA-01): the key comes beside the first message, and goes with the connection.
#[test]
fn a_soniox_grant_s_key_is_read_beside_its_first_message() {
    let token: SttTokenResponse = serde_json::from_value(fixture("stt_token_soniox_header.json")).unwrap();
    for (grant, key) in token.grants.iter().zip(["temp:key-one", "temp:key-two"]) {
        assert_eq!(desktop_lib::stt::stream::Protocol::from_grant(grant), Some(desktop_lib::stt::stream::Protocol::SonioxRt));
        assert_eq!(grant.api_key.as_deref(), Some(key));
        let (sent_with_connection, frames) = desktop_lib::stt::stream::soniox_opening(grant);
        assert_eq!(sent_with_connection.as_deref(), Some(key));
        assert!(!serde_json::to_string(&frames).unwrap().contains("api_key"), "{}", frames.len());
        assert_eq!(frames[0]["model"], json!("stt-rt-v6"));
    }
}

#[test]
fn a_grant_s_debug_never_holds_its_key_or_its_address() {
    for file in ["stt_token_soniox.json", "stt_token_soniox_header.json", "stt_token_assemblyai.json"] {
        let token: SttTokenResponse = serde_json::from_value(fixture(file)).unwrap();
        let said = format!("{token:?} {:?} {:#?}", token.grants[0], token.grants);
        for secret in ["temp:key-one", "temp:key-two", "token=tok-one", "wss://"] {
            assert!(!said.contains(secret), "{file}: {secret} in {said}");
        }
        // What it is stays readable.
        assert!(said.contains(&format!("{:?}", token.grants[0].protocol)) && said.contains("init_messages: 1"), "{said}");
    }
}

#[tokio::test]
async fn a_busy_start_s_wait_is_read_from_the_body_when_the_header_is_missing() {
    // docs/API.md 2.0.0-ba: `429 streaming_busy` carries `retry_after_ms` in its body as well as Retry-After.
    let busy = json!({"message": "Busy.", "code": "streaming_busy", "retry_after_ms": 4_200});
    let server = MockServer::start(Router::new().fixed("POST", "/api/stt/token", Reply::json(429, busy.clone())));
    let error = client(&server).stt_token("live_captions", &["me"], None, None, None).await.unwrap_err();
    assert_eq!((error.code(), error.retry_after_secs()), (Some("streaming_busy"), Some(5)), "rounded up to whole seconds");
    // The header wins when both are there.
    let server = MockServer::start(Router::new().fixed("POST", "/api/stt/token", Reply::json(429, busy).header("Retry-After", "2")));
    let error = client(&server).stt_token("live_captions", &["me"], None, None, None).await.unwrap_err();
    assert_eq!(error.retry_after_secs(), Some(2));
}

#[test]
fn the_stt_token_body_is_built_from_what_is_known() {
    use desktop_lib::net::api::stt_token_body;
    // Every one says the app reports every grant it is given (API 2.0.0-bx).
    assert_eq!(
        stt_token_body("practice", &["me"], Some("C1"), Some("S1"), Some("ur"), true, Some("soniox")),
        json!({"use_case": "practice", "channels": ["me"], "client_id": "C1", "sample_rate": 16000, "session_id": "S1",
               "language": "ur", "protocols": ["soniox_rt_header", "soniox_rt"], "fallback": "soniox", "reports_all": true, "changes_engine": true, "refused": "soniox"})
    );
    assert_eq!(
        stt_token_body("dictation", &["me"], None, None, None, false, None),
        json!({"use_case": "dictation", "channels": ["me"], "client_id": null, "sample_rate": 16000, "protocols": ["soniox_rt_header", "soniox_rt"], "reports_all": true, "changes_engine": true})
    );
}

#[tokio::test]
async fn a_call_s_translated_streams_are_asked_for_at_their_own_address_and_answered_as_a_token_is() {
    use desktop_lib::net::api::{EarSide, call_ear_body};
    let side = |language: Option<&str>, chosen: bool, into: &str| EarSide { language: language.map(str::to_string), chosen, into: into.into(), speaks: None };
    let sides = [("me", side(Some("ur"), true, "ar")), ("client", side(None, true, "ur"))];
    let asked = json!({"sides": {"me": {"language": "ur", "chosen": true, "into": "ar"}, "client": {"language": null, "into": "ur"}}, "file_id": "F1", "sample_rate": 16000, "reports_all": true});
    assert_eq!(call_ear_body(&sides, Some("F1")), asked, "nobody picked a language that isn't known");
    assert_eq!(call_ear_body(&sides[1..], None), json!({"sides": {"client": {"language": null, "into": "ur"}}, "sample_rate": 16000, "reports_all": true}));

    // What a side was heard to speak goes beside it, and only when there is something to say.
    let heard = [("me", EarSide { speaks: Some("en".into()), ..side(None, false, "ar") })];
    assert_eq!(call_ear_body(&heard, None)["sides"], json!({"me": {"language": null, "into": "ar", "speaks": "en"}}));

    let mut answer = fixture("stt_token_soniox_header.json");
    answer["translate"] = json!("on");
    let server = MockServer::start(Router::new().fixed("POST", "/api/madad/calls/S1/ear1", Reply::json(200, answer.clone())));
    let token = client(&server).call_ear("S1", &sides, Some("F1")).await.unwrap();
    assert_eq!(server.requests()[0].json(), asked);
    assert_eq!((token.provider.as_deref(), token.grants.len()), (Some("soniox"), 2));
    // No streams, whatever the reason: whoever asked goes on without a translation.
    (answer["mode"], answer["grants"], answer["translate"]) = (json!("off"), json!([]), json!("off"));
    let server = MockServer::start(Router::new().fixed("POST", "/api/madad/calls/S1/ear1", Reply::json(200, answer)));
    assert!(client(&server).call_ear("S1", &sides, None).await.is_err());
    let full = json!({"message": "No room.", "code": "translation_unavailable", "retry_after_ms": 20_000});
    let server = MockServer::start(Router::new().fixed("POST", "/api/madad/calls/S1/ear1", Reply::json(503, full).header("Retry-After", "20")));
    let error = client(&server).call_ear("S1", &sides, None).await.unwrap_err();
    assert_eq!((error.status(), error.retry_after_secs()), (Some(503), Some(20)));
}

#[tokio::test]
async fn the_pages_around_a_call_ask_at_fixed_addresses_and_keep_what_is_private_out_of_them() {
    let after = "/api/madad/calls/S1/after";
    let (fact, topic) = ("/api/madad/facts/F1/answer", "/api/madad/topics/T1/answer");
    let (before, place, who) = ("/api/madad/projects/P1/before", "/api/madad/projects/P1/where", "/api/madad/calls/who");
    let ok = |name: &str| Reply::json(200, json!({ "from": name }));
    let router = Router::new().fixed("GET", after, ok("after")).fixed("POST", fact, ok("fact"));
    let router = router.fixed("GET", before, ok("before")).fixed("GET", place, ok("where")).fixed("PUT", place, ok("set")).fixed("POST", who, ok("who"));
    let server = MockServer::start(router.fixed("POST", topic, ok("topic")));
    let api = client(&server);
    let this = json!({"fact_id": "F2"});
    let fix = json!({"answer": "fix", "text": "4,500"});
    let (skip, known) = (json!({"country": null}), json!({"app": "zoom", "name": "Ali Hassan"}));
    let answers = [
        api.call_after("S1").await,
        api.answer_fact("F1", &fix).await,
        api.file_before("P1").await,
        api.file_where("P1").await,
        api.set_file_where("P1", &skip).await,
        api.who_may_be_on_the_call(&known).await,
        api.answer_topic("T1", &this).await,
    ];
    let from: Vec<Value> = answers.into_iter().map(|answer| answer.unwrap()["from"].clone()).collect();
    assert_eq!(from, ["after", "fact", "before", "where", "set", "who", "topic"]);
    let asked = server.requests();
    for request in &asked {
        assert_eq!(request.header("Authorization"), Some(format!("Bearer {TOKEN}").as_str()));
        assert_eq!(request.query(), None, "what was typed, a name or a number stands in no address");
    }
    assert_eq!([1, 4, 5, 6].map(|n: usize| asked[n].json()), [fix, skip, known, this]);
    // Without a sign-in nothing goes out.
    let nobody = anonymous(&server);
    assert!(matches!(nobody.call_after("S1").await, Err(AppError::NotPaired)));
    assert!(matches!(nobody.who_may_be_on_the_call(&json!({})).await, Err(AppError::NotPaired)));
    assert_eq!(server.requests().len(), asked.len());
    // A refusal keeps the code the page has words for.
    let refusal = json!({"message": "That is not one clear value.", "code": "fix_needs_value"});
    let server = MockServer::start(Router::new().fixed("POST", fact, Reply::json(422, refusal)));
    let error = client(&server).answer_fact("F1", &json!({"answer": "fix", "text": "about 4,500"})).await.unwrap_err();
    assert_eq!((error.status(), error.code()), (Some(422), Some("fix_needs_value")));
}

#[tokio::test]
async fn a_live_translate_key_is_asked_for_reporting_every_key_and_its_grant_is_read() {
    // API 2.0.0-bx: `reports_all: true` in the body, `grant_id` in the answer (none from a server before it).
    use desktop_lib::net::api::live_translate_token_body;
    assert_eq!(
        live_translate_token_body("watch", "ur", &["ar".to_string()]),
        json!({"mode": "watch", "target_language": "ur", "language_hints": ["ar"], "reports_all": true, "protocols": ["soniox_rt_header"]})
    );
    let answer = json!({"provider": "soniox", "api_key": "temp:abc", "expires_at": "2026-12-23T04:10:00+00:00",
        "websocket_url": "wss://stt-rt.soniox.com/transcribe-websocket", "model": "stt-rt-v6",
        "translation": {"type": "one_way", "target_language": "en"}, "language_hints": ["ar"],
        "budget": {"used_usd": 0.9, "limit_usd": 10.0, "warn": false, "reached": false}, "grant_id": "01JGRANT0000000000000000LT"});
    let server = MockServer::start(Router::new().fixed("POST", "/api/live-translate/token", Reply::json(200, answer.clone())));
    let key = client(&server).live_translate_token("game", "en", &["ar".to_string()]).await.unwrap();
    assert_eq!(key.grant_id.as_deref(), Some("01JGRANT0000000000000000LT"));
    assert_eq!(server.requests()[0].json(), json!({"mode": "game", "target_language": "en", "language_hints": ["ar"], "reports_all": true, "protocols": ["soniox_rt_header"]}));
    let mut older = answer;
    older.as_object_mut().unwrap().remove("grant_id");
    let server = MockServer::start(Router::new().fixed("POST", "/api/live-translate/token", Reply::json(200, older)));
    assert_eq!(client(&server).live_translate_token("game", "en", &[]).await.unwrap().grant_id, None);
}

#[tokio::test]
async fn a_refused_live_session_is_reported_by_kind_and_source_only_and_a_refused_report_is_dropped_quietly() {
    let server = MockServer::start(Router::new().fixed("POST", "/api/v1/stt/refusals", Reply::empty(204)));
    client(&server).stt_refusal("no_credit", "captions").await.unwrap();
    let sent = server.requests_to("POST", "/api/v1/stt/refusals");
    assert_eq!(sent.len(), 1);
    assert_eq!(sent[0].json(), json!({"kind": "no_credit", "source": "captions"}), "the kind and the feature, nothing else");

    // A role that cannot record, a server before the route, a kind or source it does not take, its limit: each is Ok,
    // asked once (never again), so nothing is logged.
    for status in [403, 404, 422, 429] {
        let reply = Reply::json(status, json!({"message": "Not here.", "code": "not_allowed"})).header("Retry-After", "30");
        let server = MockServer::start(Router::new().fixed("POST", "/api/v1/stt/refusals", reply));
        let result = client(&server).stt_refusal("bad_key", "assist").await;
        assert!(result.is_ok(), "{status}: {result:?}");
        assert_eq!(server.requests().len(), 1, "{status}: asked once");
    }
    // Anything else is still an error.
    let server = MockServer::start(Router::new().fixed("POST", "/api/v1/stt/refusals", Reply::empty(500)));
    assert!(client(&server).stt_refusal("other", "dictation").await.is_err());
}

#[tokio::test]
async fn ai_feedback_is_a_signed_in_v1_post_of_what_was_chosen_and_gives_back_its_id() {
    let server = MockServer::start(Router::new().fixed("POST", "/api/v1/ai-feedback", Reply::json(201, json!({"id": "fb_01"}))));
    let report = desktop_lib::ai_feedback::report("live_assist", Some("down"), Some("offensive"), Some("Rude words"), Some("Say it plainly.")).unwrap();
    let answer = client(&server).ai_feedback(&report).await.unwrap();
    assert_eq!(answer, json!({"id": "fb_01"}));
    let sent = server.requests_to("POST", "/api/v1/ai-feedback");
    assert_eq!(sent.len(), 1);
    assert_eq!(sent[0].header("authorization"), Some(format!("Bearer {TOKEN}").as_str()), "the same sign-in as the other v1 calls");
    assert_eq!(
        sent[0].json(),
        json!({"surface": "live_assist", "rating": "down", "reason": "offensive", "note": "Rude words", "answer_excerpt": "Say it plainly.", "client": "desktop"})
    );

    // A refusal (an older server without the route, its limit) is an error the window says in its own words.
    for status in [404, 422, 429] {
        let server = MockServer::start(Router::new().fixed("POST", "/api/v1/ai-feedback", Reply::json(status, json!({"message": "No."}))));
        let (got, _) = server_error(client(&server).ai_feedback(&report).await);
        assert_eq!(got, status);
    }
    // Signed out: nothing leaves this computer.
    let server = MockServer::start(Router::new().fixed("POST", "/api/v1/ai-feedback", Reply::json(201, json!({"id": "x"}))));
    assert!(anonymous(&server).ai_feedback(&report).await.is_err());
    assert!(server.requests().is_empty());
}

#[tokio::test]
async fn a_practice_s_speech_token_names_practice_and_its_session_and_its_refusals_read_as_a_stop() {
    use desktop_lib::stt::shared::PracticeStop;
    // API 2.0.0-ax: `use_case: "practice"` with the practice's Live Assist session, the microphone alone.
    let server = MockServer::start(Router::new().fixed("POST", "/api/stt/token", Reply::json(200, fixture("stt_token_assemblyai.json"))));
    client(&server).stt_token("practice", &["me"], None, Some("01JASSISTPRACTICE000000001"), Some("ur")).await.unwrap();
    assert_eq!(
        server.requests()[0].json(),
        json!({"use_case": "practice", "session_id": "01JASSISTPRACTICE000000001", "channels": ["me"], "client_id": null, "sample_rate": 16000, "language": "ur", "protocols": ["soniox_rt_header", "soniox_rt"],
               "reports_all": true, "changes_engine": true})
    );
    // Out of Practice time: a stop. The practice ended on the server: parked. Asked once each.
    let refusals = [
        (402, json!({"message": "This month's Practice time is used up. It starts again next month.", "code": "budget_exhausted"}), Some(PracticeStop::Budget)),
        (409, json!({"message": "This session has ended.", "code": "session_ended"}), Some(PracticeStop::Ended)),
        (503, json!({"message": "Not set up.", "code": "provider_not_configured"}), None),
        (403, json!({"message": "Monthly transcription limit reached", "code": "budget_exceeded"}), None),
    ];
    for (status, body, stop) in refusals {
        let server = MockServer::start(Router::new().fixed("POST", "/api/stt/token", Reply::json(status, body)));
        let e = client(&server).stt_token("practice", &["me"], None, Some("01JASSISTPRACTICE000000001"), None).await.unwrap_err();
        assert_eq!(PracticeStop::of(&e), stop, "{status}");
        assert_eq!(server.requests().len(), 1, "{status}: asked once");
    }
}

#[tokio::test]
async fn live_caption_tokens_name_the_open_session_when_there_is_one() {
    let server = MockServer::start(Router::new().fixed(
        "POST",
        "/api/stt/token",
        Reply::json(200, fixture("stt_token_assemblyai.json")),
    ));
    client(&server)
        .stt_token(
            "live_captions",
            &["me", "client"],
            None,
            Some("01JB8QA0M1X2C3V4B5N6M7K8J9"),
            None,
        )
        .await
        .unwrap();
    assert_eq!(
        server.requests()[0].json(),
        json!({"use_case": "live_captions", "session_id": "01JB8QA0M1X2C3V4B5N6M7K8J9", "channels": ["me", "client"], "client_id": null, "sample_rate": 16000, "protocols": ["soniox_rt_header", "soniox_rt"],
               "reports_all": true, "changes_engine": true})
    );
}

#[tokio::test]
async fn live_caption_tokens_carry_the_recording_language_chip() {
    let server = MockServer::start(Router::new().fixed(
        "POST",
        "/api/stt/token",
        Reply::json(200, fixture("stt_token_assemblyai.json")),
    ));
    client(&server)
        .stt_token("live_captions", &["me", "client"], None, Some("S1"), Some("ar"))
        .await
        .unwrap();
    assert_eq!(server.requests()[0].json()["language"], "ar");
}

#[tokio::test]
async fn an_open_session_is_a_session_request_without_artifacts() {
    let server = MockServer::start(Router::new().fixed(
        "POST",
        "/api/sessions",
        Reply::json(201, fixture("server/sessions_store_201_open.json")),
    ));
    let request = OpenSessionRequest {
        recording_mode: None,
        client_ref: "3f2b6c1e-8d4a-4d3e-9a51-2c7f0e9b1a22".into(),
        source_app: "google_meet".into(),
        client_id: None,
        client_picked: false,
        title: None,
        started_at: "2026-10-24T09:00:00Z".into(),
        language: None,
    };
    let created = client(&server).open_session(&request).await.unwrap();
    assert_eq!(created.session.rest["status"], "recording");
    assert!(created.recordings.is_empty());
    let sent = server.requests()[0].json();
    assert_eq!(
        sent,
        json!({"client_ref": "3f2b6c1e-8d4a-4d3e-9a51-2c7f0e9b1a22", "source_app": "google_meet", "client_id": null, "title": null, "started_at": "2026-10-24T09:00:00Z", "language": null})
    );
    assert!(
        sent.get("artifacts").is_none(),
        "the artifacts key is what makes a create one-shot"
    );
}

fn finish_request(client_id: Option<Option<String>>) -> FinishSessionRequest {
    FinishSessionRequest {
        transcribe: true,
        markers: vec![],
        pauses: vec![],
        language_marks: vec![],
        caller: None,
        ended_at: "2026-10-24T09:42:10Z".into(),
        duration_ms: 2_530_000,
        title: Some("Budget review".into()),
        client_id,
        client_picked: false,
        language: Some("ar".into()),
        artifacts: vec![ArtifactDto {
            role: "primary".into(),
            mime: "audio/flac".into(),
            codec: Some("flac".into()),
            channels: 2,
            sample_rate: Some(16_000),
            size_bytes: 10_485_760,
            sha256: "ab".repeat(32),
            duration_ms: Some(2_530_000),
        }],
    }
}

#[tokio::test]
async fn finish_posts_the_artifacts_to_the_open_session() {
    let server = MockServer::start(Router::new().fixed(
        "POST",
        "/api/sessions/01JB8QA0M1X2C3V4B5N6M7K8J9/finish",
        Reply::json(200, fixture("server/sessions_finish_200.json")),
    ));
    let c = client(&server);
    let finished = c
        .finish_session(
            "01JB8QA0M1X2C3V4B5N6M7K8J9",
            &finish_request(Some(Some("01JB8Q4C1D2E3F4G5H6J7K8M9N".into()))),
        )
        .await
        .unwrap();
    assert_eq!(finished.recordings.len(), 1);
    assert_eq!(finished.session.rest["status"], "uploading");
    let sent = server.requests()[0].json();
    assert_eq!(sent["client_id"], "01JB8Q4C1D2E3F4G5H6J7K8M9N");
    assert_eq!(sent["title"], "Budget review");
    assert_eq!(sent["language"], "ar", "the Keep card's language decides the final transcript");
    assert_eq!(sent["artifacts"][0]["role"], "primary");

    // A present null clears the stored client; an absent key keeps it.
    c.finish_session("01JB8QA0M1X2C3V4B5N6M7K8J9", &finish_request(Some(None)))
        .await
        .unwrap();
    let cleared = server.requests()[1].json();
    assert!(cleared.get("client_id").is_some_and(Value::is_null));
    c.finish_session("01JB8QA0M1X2C3V4B5N6M7K8J9", &finish_request(None))
        .await
        .unwrap();
    assert!(server.requests()[2].json().get("client_id").is_none());
    assert!(server.requests()[2].json().get("language_marks").is_none(), "no chip change: no marks key");
}

#[tokio::test]
async fn finish_sends_the_language_chip_changes_of_the_recording() {
    let server = MockServer::start(Router::new().fixed(
        "POST",
        "/api/sessions/01JB8QA0M1X2C3V4B5N6M7K8J9/finish",
        Reply::json(200, fixture("server/sessions_finish_200.json")),
    ));
    let mut request = finish_request(None);
    request.language_marks = vec![
        desktop_lib::net::models::LanguageMarkDto { at_ms: 0, language: Some("ur".into()) },
        desktop_lib::net::models::LanguageMarkDto { at_ms: 125_000, language: Some("en".into()) },
    ];
    client(&server).finish_session("01JB8QA0M1X2C3V4B5N6M7K8J9", &request).await.unwrap();
    assert_eq!(
        server.requests()[0].json()["language_marks"],
        json!([{"at_ms": 0, "language": "ur"}, {"at_ms": 125000, "language": "en"}])
    );
}

#[tokio::test]
async fn a_finish_for_a_lost_session_carries_its_code() {
    let server = MockServer::start(Router::new().fixed(
        "POST",
        "/api/sessions/GONE/finish",
        Reply::json(404, fixture("server/sessions_finish_404.json")),
    ));
    let error = client(&server)
        .finish_session("GONE", &finish_request(None))
        .await
        .unwrap_err();
    assert_eq!(error.code(), Some("session_not_found"));
    assert_eq!(error.status(), Some(404));
    assert!(error.is_permanent());
}

#[tokio::test]
async fn usage_reports_are_posted_and_duplicates_are_success() {
    let server = MockServer::start(Router::new().route("POST", "/api/usage", |_, nth| {
        Action::Reply(if nth == 0 {
            Reply::json(201, fixture("server/usage_201.json"))
        } else {
            Reply::json(200, fixture("server/usage_200_duplicate.json"))
        })
    }));
    let report = UsageReport {
        report_id: "6c0d0b2e-2a4e-4c8e-9a9f-0c3f1f5b7d11".into(),
        use_case: "live_captions".into(),
        provider: "assemblyai".into(),
        session_id: Some("01JB8QA0M1X2C3V4B5N6M7K8J9".into()),
        streamed_ms: 61_000,
        channels: 2,
        ended_at: "2026-10-24T09:43:00Z".into(),
        grant_id: None,
    };
    let c = client(&server);
    let first = c.report_usage(&report).await.unwrap();
    assert!(!first.report.duplicate);
    assert_eq!(first.report.billed_ms, Some(122_000));
    assert_eq!(first.usage.as_ref().map(|u| u.month.as_str()), Some("2026-10"));
    let again = c.report_usage(&report).await.unwrap();
    assert!(again.report.duplicate);
    assert_eq!(
        server.requests()[0].json(),
        json!({"report_id": "6c0d0b2e-2a4e-4c8e-9a9f-0c3f1f5b7d11", "use_case": "live_captions", "provider": "assemblyai", "session_id": "01JB8QA0M1X2C3V4B5N6M7K8J9", "streamed_ms": 61000, "channels": 2, "ended_at": "2026-10-24T09:43:00Z"})
    );
}

#[tokio::test]
async fn complete_reports_whether_the_file_is_ready_or_still_assembling() {
    let server = MockServer::start(
        Router::new()
            .fixed("POST", "/api/recordings/A/complete", Reply::json(202, json!({"status": "assembling"})))
            .fixed("POST", "/api/recordings/R/complete", Reply::json(202, json!({"status": "ready"})))
            .fixed("POST", "/api/recordings/E/complete", Reply::empty(202))
            .fixed("POST", "/api/recordings/V/complete", Reply::json(422, fixture("server/recordings_complete_422_verification_failed.json"))),
    );
    let c = client(&server);
    assert_eq!(c.complete("A").await.unwrap().status, "assembling");
    assert_eq!(c.complete("R").await.unwrap().status, "ready");
    assert_eq!(
        c.complete("E").await.unwrap().status,
        "assembling",
        "no readable status: assume the file is not safe yet"
    );
    let error = c.complete("V").await.unwrap_err();
    assert_eq!(error.code(), Some("verification_failed"));
    assert!(!error.is_permanent(), "a failed verification means: send it again");
}

#[tokio::test]
async fn a_503_from_the_token_endpoint_carries_the_admin_hint() {
    let server = MockServer::start(Router::new().fixed(
        "POST",
        "/api/stt/token",
        Reply::json(
            503,
            json!({"message": "No AssemblyAI API key is configured."}),
        ),
    ));
    let (status, message) = server_error(
        client(&server)
            .stt_token("live_captions", &["me"], None, None, None)
            .await,
    );
    assert_eq!(
        (status, message.as_str()),
        (503, "No AssemblyAI API key is configured.")
    );
}

#[tokio::test]
async fn library_requests_page_by_since_and_cursor() {
    let server = MockServer::start(Router::new().fixed(
        "GET",
        "/api/library",
        Reply::json(200, fixture("library_page.json")),
    ));
    let c = client(&server);
    c.library(None, None).await.unwrap();
    c.library(
        Some("2026-10-24T09:05:00+00:00"),
        Some("eyJjdXJzb3IiOiIxIn0"),
    )
    .await
    .unwrap();

    let requests = server.requests();
    assert_eq!(
        query_pairs(requests[0].query()),
        [("limit".to_string(), "100".to_string())]
    );
    // `+00:00` must reach the server as a plus sign, not as a space.
    assert_eq!(
        query_value(requests[1].query(), "since").as_deref(),
        Some("2026-10-24T09:05:00+00:00")
    );
    assert_eq!(
        query_value(requests[1].query(), "cursor").as_deref(),
        Some("eyJjdXJzb3IiOiIxIn0")
    );
    assert_eq!(
        query_value(requests[1].query(), "limit").as_deref(),
        Some("100")
    );
    assert!(requests.iter().all(|r| r.header("authorization").is_some()));
}

/// v1.5: a transcript says when a backup engine made it, or when it tries its preferred engine again. The core hands
/// the server's transcript to the page as it is, so the new fields reach it unchanged, and an older server without them
/// still reads.
#[tokio::test]
async fn a_transcript_keeps_the_backup_engine_and_retry_fields_and_reads_without_them() {
    let mut waiting = fixture("transcript.json");
    waiting["status"] = json!("pending");
    waiting["backup_engine"] = json!(false);
    waiting["backup_reason"] = Value::Null;
    waiting["retry_at"] = json!("2026-11-04T14:05:00+00:00");
    waiting["retry_reason"] = json!("rate_limited");
    let mut backup = fixture("transcript.json");
    backup["backup_engine"] = json!(true);
    backup["backup_reason"] = json!("waited");
    let server = MockServer::start(
        Router::new()
            .fixed("GET", "/api/transcripts/W1", Reply::json(200, waiting.clone()))
            .fixed("GET", "/api/transcripts/B1", Reply::json(200, backup.clone()))
            .fixed("GET", "/api/transcripts/T1", Reply::json(200, fixture("transcript.json"))),
    );
    let c = client(&server);
    assert_eq!(c.transcript("W1").await.unwrap(), waiting);
    assert_eq!(c.transcript("B1").await.unwrap(), backup);
    let old = c.transcript("T1").await.unwrap();
    assert!(old.get("backup_engine").is_none() && old.get("retry_at").is_none(), "an older server sends neither");
    assert_eq!(old["kind"], "final");
}

#[tokio::test]
async fn simple_reads_hit_the_documented_paths() {
    let server = MockServer::start(
        Router::new()
            .fixed("GET", "/api/clients", Reply::json(200, fixture("clients.json")))
            .fixed("GET", "/api/sessions/S1", Reply::json(200, fixture("session_detail.json")))
            .fixed("GET", "/api/transcripts/T1", Reply::json(200, fixture("transcript.json")))
            .fixed("GET", "/api/recordings/R1", Reply::json(200, json!({"id": "R1", "role": "primary", "upload": {"chunk_size_bytes": 10, "total_chunks": 3, "received_chunks": [0, 2], "status": "uploading"}}))),
    );
    let c = client(&server);
    assert_eq!(
        c.clients().await.unwrap()["data"][0]["name"],
        "Acme Holdings"
    );
    assert_eq!(c.session("S1").await.unwrap()["status"], "completed");
    assert_eq!(c.transcript("T1").await.unwrap()["kind"], "final");
    let status = c.recording_status("R1").await.unwrap();
    assert_eq!(
        (
            status.upload.total_chunks,
            status.upload.received_chunks.as_slice()
        ),
        (3, &[0, 2][..])
    );
}

#[tokio::test]
async fn create_session_posts_the_request_as_json() {
    let server = MockServer::start(Router::new().fixed(
        "POST",
        "/api/sessions",
        Reply::json(201, fixture("session_created.json")),
    ));
    let request = CreateSessionRequest {
        recording_mode: None,
        transcribe: true,
        markers: vec![],
        pauses: vec![],
        language_marks: vec![],
        caller: None,
        client_ref: "ref-1".into(),
        source_app: "zoom".into(),
        client_id: None,
        client_picked: false,
        title: None,
        started_at: "2026-10-24T09:00:00+00:00".into(),
        ended_at: Some("2026-10-24T09:10:00+00:00".into()),
        duration_ms: Some(600_000),
        language: None,
        artifacts: vec![],
    };
    let created = client(&server).create_session(&request).await.unwrap();
    assert_eq!(created.recordings.len(), 1);
    let sent = server.requests()[0].json();
    assert_eq!(
        (
            sent["client_ref"].as_str(),
            sent["source_app"].as_str(),
            sent["duration_ms"].as_u64()
        ),
        (Some("ref-1"), Some("zoom"), Some(600_000))
    );
}

#[tokio::test]
async fn chunk_uploads_send_raw_bytes_with_index_and_checksum_headers() {
    let server = MockServer::start(Router::new().fixed(
        "POST",
        "/api/recordings/R1/chunks",
        Reply::json(200, fixture("chunk_response.json")),
    ));
    let bytes = common::pseudo_random_bytes(300_000, 5);
    let hash = sha256_hex(&bytes);
    let state = client(&server)
        .upload_chunk("R1", 7, bytes.clone(), &hash)
        .await
        .unwrap();
    assert_eq!(
        (
            state.total_chunks,
            state.received_chunks,
            state.status.as_str()
        ),
        (2, vec![0, 1], "uploading")
    );

    let r = &server.requests()[0];
    assert_eq!(r.header("content-type"), Some("application/octet-stream"));
    assert_eq!(r.header("upload-chunk-index"), Some("7"));
    assert_eq!(r.header("upload-chunk-sha256"), Some(hash.as_str()));
    assert_eq!(
        r.header("authorization"),
        Some(format!("Bearer {TOKEN}").as_str())
    );
    assert_eq!(
        r.body, bytes,
        "the body must be the raw chunk, not multipart or JSON"
    );
}

#[tokio::test]
async fn a_full_five_mebibyte_chunk_is_delivered_intact() {
    let server = MockServer::start(Router::new().fixed(
        "POST",
        "/api/recordings/R1/chunks",
        Reply::json(200, fixture("chunk_response.json")),
    ));
    let bytes = common::pseudo_random_bytes(5 * 1024 * 1024, 77);
    client(&server)
        .upload_chunk("R1", 0, bytes.clone(), &sha256_hex(&bytes))
        .await
        .unwrap();
    assert_eq!(sha256_hex(&server.requests()[0].body), sha256_hex(&bytes));
}

#[tokio::test]
async fn complete_accepts_a_202_and_reports_missing_chunks_as_a_422() {
    let server = MockServer::start(
        Router::new()
            .fixed(
                "POST",
                "/api/recordings/OK/complete",
                Reply::json(202, json!({"status": "assembling"})),
            )
            .fixed(
                "POST",
                "/api/recordings/BAD/complete",
                Reply::json(
                    422,
                    json!({"message": "Upload is incomplete.", "missing_chunks": [3, 4]}),
                ),
            ),
    );
    let c = client(&server);
    c.complete("OK").await.unwrap();
    let (status, message) = server_error(c.complete("BAD").await);
    assert_eq!((status, message.as_str()), (422, "Upload is incomplete."));
}

#[tokio::test]
async fn transcripts_are_posted_and_deletes_accept_an_empty_204() {
    let server = MockServer::start(
        Router::new()
            .fixed("POST", "/api/sessions/S1/transcripts", Reply::json(201, fixture("transcript.json")))
            .fixed("DELETE", "/api/sessions/S1", Reply::empty(204))
            .fixed("DELETE", "/api/sessions/GONE", Reply::json(404, json!({"message": "No query results for model [App\\Models\\CaptureSession] GONE"}))),
    );
    let c = client(&server);
    let transcript = DeviceTranscript {
        kind: "live".into(),
        provider: "assemblyai".into(),
        language: None,
        segments: vec![],
    };
    c.post_transcript("S1", &transcript).await.unwrap();
    assert_eq!(server.requests()[0].json()["kind"], "live");
    c.delete_session("S1").await.unwrap();
    let (status, _) = server_error(c.delete_session("GONE").await);
    assert_eq!(status, 404);
}

#[tokio::test]
async fn the_end_of_a_call_is_a_patch_with_when_it_ended_and_how_long_it_lasted() {
    let server = MockServer::start(Router::new().fixed("PATCH", "/api/sessions/S1", Reply::json(200, json!({"data": {"id": "S1"}}))));
    let c = client(&server);
    c.end_call("S1", "2026-11-26T09:40:12.345Z", 125_000).await.unwrap();
    let sent = &server.requests()[0];
    assert_eq!((sent.method.as_str(), sent.target.as_str()), ("PATCH", "/api/sessions/S1"));
    assert_eq!(sent.json(), json!({"ended_at": "2026-11-26T09:40:12.345Z", "duration_ms": 125000}), "only the end, never an organise key");
}

// ---- Status code mapping ---------------------------------------------------------------------------------------

#[tokio::test]
async fn every_documented_error_status_maps_to_a_typed_error() {
    let cases: Vec<(u16, Reply, Option<&str>)> = vec![
        (
            401,
            Reply::json(401, json!({"message": "Unauthenticated."})),
            None,
        ),
        (
            403,
            Reply::json(403, json!({"message": "Invalid ability provided."})),
            Some("Invalid ability provided."),
        ),
        (
            404,
            Reply::json(
                404,
                json!({"message": "No query results for model [App\\Models\\Recording] 01JB"}),
            ),
            Some("No query results for model [App\\Models\\Recording] 01JB"),
        ),
        (
            409,
            Reply::json(409, json!({"message": "Upload already complete."})),
            Some("Upload already complete."),
        ),
        (
            413,
            Reply::json(413, json!({"message": "Payload Too Large"})),
            Some("Payload Too Large"),
        ),
        (
            422,
            Reply::json(
                422,
                json!({"message": "The given data was invalid.", "errors": {"sha256": ["The sha256 field format is invalid."]}}),
            ),
            Some("The given data was invalid."),
        ),
        (
            429,
            Reply::json(429, json!({"message": "Too Many Attempts."})).header("Retry-After", "30"),
            Some("Too Many Attempts."),
        ),
        (
            500,
            Reply::html(500, "<!DOCTYPE html><html><body>Server Error</body></html>"),
            Some("request failed"),
        ),
        (
            502,
            Reply::html(502, "<html>Bad Gateway</html>"),
            Some("request failed"),
        ),
        (
            503,
            Reply::json(503, json!({"message": "Service Unavailable"})),
            Some("Service Unavailable"),
        ),
        (500, Reply::empty(500), Some("request failed")),
        (500, Reply::raw_json(500, "null"), Some("request failed")),
        (
            422,
            Reply::raw_json(422, "{\"message\": [\"not a string\"]}"),
            Some("request failed"),
        ),
        (
            422,
            Reply::raw_json(422, "{\"message\": "),
            Some("request failed"),
        ),
    ];
    for (status, reply, expected_message) in cases {
        let server = MockServer::start(Router::new().fixed("GET", "/api/config", reply));
        let result = client(&server).config().await;
        match expected_message {
            None => assert!(
                matches!(result, Err(AppError::NotPaired)),
                "{status}: {result:?}"
            ),
            Some(message) => {
                let (got_status, got_message) = server_error(result);
                assert_eq!(
                    (got_status, got_message.as_str()),
                    (status, message),
                    "status {status}"
                );
            }
        }
    }
}

#[tokio::test]
async fn a_401_means_the_device_was_revoked_for_every_authenticated_call() {
    let reply = Reply::json(401, json!({"message": "Unauthenticated."}));
    let server = MockServer::start(
        Router::new()
            .fixed("GET", "/api/library", reply.clone())
            .fixed("POST", "/api/recordings/R/chunks", reply.clone())
            .fixed("POST", "/api/recordings/R/complete", reply.clone())
            .fixed("DELETE", "/api/sessions/S", reply.clone())
            .fixed("POST", "/api/sessions/S/transcripts", reply),
    );
    let c = client(&server);
    assert!(matches!(
        c.library(None, None).await,
        Err(AppError::NotPaired)
    ));
    assert!(matches!(
        c.upload_chunk("R", 0, vec![1], "00").await,
        Err(AppError::NotPaired)
    ));
    assert!(matches!(c.complete("R").await, Err(AppError::NotPaired)));
    assert!(matches!(
        c.delete_session("S").await,
        Err(AppError::NotPaired)
    ));
    let transcript = DeviceTranscript {
        kind: "live".into(),
        provider: "x".into(),
        language: None,
        segments: vec![],
    };
    assert!(matches!(
        c.post_transcript("S", &transcript).await,
        Err(AppError::NotPaired)
    ));
}

#[tokio::test]
async fn a_rate_limit_error_exposes_the_retry_after_delay() {
    // docs/API.md: 429 must be honoured with Retry-After; the caller can only do that if the error carries it.
    let server = MockServer::start(Router::new().fixed(
        "GET",
        "/api/config",
        Reply::json(429, json!({"message": "Too Many Attempts."})).header("Retry-After", "37"),
    ));
    let error = client(&server).config().await.unwrap_err();
    let text = error.to_string();
    assert!(
        text.contains("37"),
        "the Retry-After value is lost: {text:?}"
    );
    assert_eq!(error.retry_after_secs(), Some(37));
    assert_eq!(
        text,
        "Server returned 429: Too Many Attempts. Try again in 37 s."
    );
}

#[tokio::test]
async fn the_error_code_and_retry_after_come_from_the_documented_places() {
    let server = MockServer::start(
        Router::new()
            .fixed(
                "GET",
                "/api/config",
                Reply::json(429, fixture("server/errors_429_retry_after.json")).header("Retry-After", "7"),
            )
            .fixed(
                "GET",
                "/api/library",
                Reply::json(429, json!({"message": "Too Many Attempts.", "code": "rate_limited"}))
                    .header("Retry-After", "Wed, 21 Oct 2026 07:28:00 GMT"),
            )
            .fixed(
                "GET",
                "/api/clients",
                Reply::json(422, json!({"message": "x", "code": ["not", "a", "string"]})),
            ),
    );
    let c = client(&server);
    let limited = c.config().await.unwrap_err();
    assert_eq!(
        (limited.status(), limited.code(), limited.retry_after_secs()),
        (Some(429), Some("rate_limited"), Some(7))
    );
    let dated = c.library(None, None).await.unwrap_err();
    assert_eq!(dated.retry_after_secs(), None, "an HTTP-date is ignored");
    // A coded answer is said in the app's words, never the server's text (D-135).
    assert_eq!(dated.to_string(), "The server is busy.");
    let odd = c.clients().await.unwrap_err();
    assert_eq!(odd.code(), None);
}

#[test]
fn permanent_and_transient_errors_follow_the_documented_table() {
    let server = |status: u16, code: Option<&str>| AppError::Server {
        status,
        message: "m".into(),
        code: code.map(String::from),
        retry_after_secs: None,
    };
    for permanent in [
        server(400, None),
        server(403, Some("missing_ability")),
        server(403, Some("budget_exceeded")),
        server(404, Some("session_not_found")),
        server(404, None),
        server(409, Some("upload_complete")),
        server(413, Some("too_large")),
        server(422, Some("validation_failed")),
        server(422, None),
        AppError::NotPaired,
    ] {
        assert!(permanent.is_permanent(), "{permanent:?}");
    }
    for transient in [
        server(408, None),
        server(429, Some("rate_limited")),
        server(422, Some("upload_incomplete")),
        server(422, Some("verification_failed")),
        server(500, None),
        server(502, Some("provider_error")),
        server(503, Some("provider_not_configured")),
        AppError::Network(NetworkFailure { kind: Connection::Unreachable, detail: "connection refused".into() }),
        AppError::msg("anything else"),
    ] {
        assert!(!transient.is_permanent(), "{transient:?}");
    }
}

#[test]
fn the_app_keeps_one_http_client_until_its_inputs_change() {
    common::init_tls();
    let cache = ApiClientCache::default();
    let pins = vec![format!("sha256/{}", "A".repeat(43) + "=")];
    let a = cache.get("https://ledger.example.test", &pins, "t1").unwrap();
    let b = cache.get("https://ledger.example.test", &pins, "t1").unwrap();
    assert_eq!(cache.builds(), 1, "the same inputs reuse the client");
    assert_eq!(a.base_url(), b.base_url());
    cache.get("https://ledger.example.test", &pins, "t2").unwrap();
    assert_eq!(cache.builds(), 2, "a new token builds a new client");
    cache.get("https://ledger.example.test", &[], "t2").unwrap();
    assert_eq!(cache.builds(), 3, "new pins build a new client");
    cache.get("https://other.example.test", &[], "t2").unwrap();
    cache.get("https://other.example.test", &[], "t2").unwrap();
    assert_eq!(cache.builds(), 4, "a new server builds a new client");
    cache.clear();
    cache.get("https://other.example.test", &[], "t2").unwrap();
    assert_eq!(cache.builds(), 5);
    assert!(
        cache.get("https://other.example.test", &["garbage".into()], "t2").is_err(),
        "unusable pins are refused, not cached"
    );
    assert_eq!(cache.builds(), 5);
}

#[tokio::test]
async fn a_deleted_client_is_dropped_and_the_call_repeated_once_without_it() {
    let server = MockServer::start(Router::new().route("POST", "/api/stt/token", |r, _| {
        Action::Reply(if r.json()["client_id"].is_null() {
            Reply::json(200, fixture("stt_token_assemblyai.json"))
        } else {
            Reply::json(404, json!({"message": "Client not found.", "code": "client_not_found"}))
        })
    }));
    let c = client(&server);
    let (token, cleared) = with_client_fallback(Some("01DELETEDCLIENT0000000000".to_string()), |client_id| {
        let c = c.clone();
        async move { c.stt_token("dictation", &["me"], client_id.as_deref(), None, None).await }
    })
    .await
    .unwrap();
    assert_eq!(token.grants.len(), 2);
    assert_eq!(cleared.as_deref(), Some("01DELETEDCLIENT0000000000"));
    assert_eq!(server.requests().len(), 2);

    // Without a client, or for another error, nothing is repeated.
    let (_, cleared) = with_client_fallback(None, |client_id| {
        let c = c.clone();
        async move { c.stt_token("dictation", &["me"], client_id.as_deref(), None, None).await }
    })
    .await
    .unwrap();
    assert_eq!(cleared, None);
    assert_eq!(server.requests().len(), 3);
}

// ---- Malformed and failing responses ---------------------------------------------------------------------------

#[tokio::test]
async fn a_success_response_that_is_not_the_expected_json_is_an_error_not_a_panic() {
    let server = MockServer::start(
        Router::new()
            .fixed(
                "GET",
                "/api/config",
                Reply::html(200, "<html>captive portal login</html>"),
            )
            .fixed(
                "GET",
                "/api/library",
                Reply::json(200, json!({"data": "not a list"})),
            )
            .fixed(
                "GET",
                "/api/recordings/R",
                Reply::json(200, json!({"id": "R"})),
            ),
    );
    let c = client(&server);
    assert!(matches!(c.config().await, Err(AppError::Network(_))));
    assert!(matches!(
        c.library(None, None).await,
        Err(AppError::Network(_))
    ));
    assert!(matches!(
        c.recording_status("R").await,
        Err(AppError::Network(_))
    ));
}

#[tokio::test]
async fn connection_failures_are_network_errors_and_never_leak_the_token() {
    let port = {
        let listener = std::net::TcpListener::bind("127.0.0.1:0").unwrap();
        listener.local_addr().unwrap().port()
    };
    let c = ApiClient::new(
        &format!("http://127.0.0.1:{port}"),
        &[],
        Some(TOKEN.to_string()),
    )
    .unwrap();
    match c.config().await {
        Err(AppError::Network(failure)) => {
            assert!(!failure.detail.contains(TOKEN), "token leaked into the log: {failure:?}");
            assert!(!failure.to_string().contains(TOKEN), "token leaked into: {failure}");
        }
        other => panic!("expected a network error, got {other:?}"),
    }
}

#[tokio::test]
async fn a_server_that_hangs_up_without_answering_is_a_network_error() {
    let server = MockServer::start(Router::new().route("GET", "/api/config", |_, _| Action::Drop));
    assert!(matches!(
        client(&server).config().await,
        Err(AppError::Network(_))
    ));
}

#[tokio::test]
async fn a_response_cut_off_mid_body_is_a_network_error() {
    let body = fixture("config.json").to_string();
    let server = MockServer::start(Router::new().route("GET", "/api/config", move |_, _| {
        Action::Truncated {
            reply: Reply::raw_json(200, &body[..body.len() / 2]),
            claimed: body.len(),
        }
    }));
    assert!(matches!(
        client(&server).config().await,
        Err(AppError::Network(_))
    ));
}

#[tokio::test]
async fn concurrent_requests_are_all_answered() {
    let server = MockServer::start(Router::new().fixed(
        "GET",
        "/api/config",
        Reply::json(200, fixture("config.json")),
    ));
    let c = client(&server);
    let tasks: Vec<_> = (0..24)
        .map(|_| {
            let c = c.clone();
            tokio::spawn(async move { c.config().await.map(|cfg| cfg.retention_days) })
        })
        .collect();
    for task in tasks {
        assert_eq!(task.await.unwrap().unwrap(), 30);
    }
    assert_eq!(server.requests().len(), 24);
}

// ---- Redirects -------------------------------------------------------------------------------------------------

#[tokio::test]
async fn the_bearer_token_is_not_forwarded_to_a_different_origin_on_redirect() {
    let elsewhere = MockServer::start(Router::new().fixed(
        "GET",
        "/api/config",
        Reply::json(200, fixture("config.json")),
    ));
    let target = format!("{}/api/config", elsewhere.base_url());
    let origin = MockServer::start(Router::new().route("GET", "/api/config", move |_, _| {
        Action::Reply(Reply::empty(302).header("Location", &target))
    }));
    let result = client(&origin).config().await;
    assert!(result.is_ok(), "{result:?}");
    let forwarded = &elsewhere.requests()[0];
    assert_eq!(
        forwarded.header("authorization"),
        None,
        "credentials followed the redirect to another origin"
    );
}

#[tokio::test]
async fn a_picture_link_that_redirects_is_refused_and_nothing_is_fetched_from_elsewhere() {
    let picture = vec![0xFF, 0xD8, 0xFF, 0xE0, 1, 2, 3];
    let served = Reply { status: 200, headers: vec![("Content-Type".into(), "image/jpeg".into())], body: picture.clone() };
    let elsewhere = MockServer::start(Router::new().fixed("GET", "/evil.jpg", served.clone()));
    let target = format!("{}/evil.jpg", elsewhere.base_url());
    let origin = MockServer::start(
        Router::new()
            .route("GET", "/api/avatars/1/1795276846", move |_, _| Action::Reply(Reply::empty(302).header("Location", &target)))
            .fixed("GET", "/api/avatars/2/1795276846", served),
    );
    let api = client(&origin);
    let redirected = api.avatar_bytes(&format!("{}/api/avatars/1/1795276846?signature=a", origin.base_url())).await;
    assert!(matches!(redirected, Ok(None)), "{redirected:?}");
    assert!(elsewhere.requests().is_empty(), "the redirect was followed");
    let direct = api.avatar_bytes(&format!("{}/api/avatars/2/1795276846?signature=a", origin.base_url())).await.unwrap();
    assert_eq!(direct, Some(picture));
}

#[tokio::test]
async fn a_picture_that_is_gone_is_none_and_one_that_cant_be_had_now_is_an_error() {
    // None only when there is no picture to have (the window may keep that); offline or the server busy is an error, so
    // the window asks again later.
    let server = MockServer::start(
        Router::new()
            .fixed("GET", "/api/avatars/1/1", Reply::empty(403))
            .fixed("GET", "/api/avatars/2/1", Reply::empty(404))
            .fixed("GET", "/api/avatars/3/1", Reply::empty(410))
            .fixed("GET", "/api/avatars/4/1", Reply::json(503, json!({"message": "Service Unavailable"})))
            .fixed("GET", "/api/avatars/5/1", Reply::json(429, json!({"message": "Too Many Attempts."}))),
    );
    let api = client(&server);
    let at = |n: u32| format!("{}/api/avatars/{n}/1?signature=a", server.base_url());
    for n in [1, 2, 3] {
        assert!(matches!(api.avatar_bytes(&at(n)).await, Ok(None)), "{n}");
    }
    for n in [4, 5] {
        assert!(api.avatar_bytes(&at(n)).await.is_err(), "{n}");
    }
    let offline = ApiClient::new("http://127.0.0.1:9", &[], Some(TOKEN.to_string())).expect("local client");
    assert!(offline.avatar_bytes("http://127.0.0.1:9/api/avatars/6/1?signature=a").await.is_err());
}

// ---- Save audio ------------------------------------------------------------------------------------------------

#[tokio::test]
async fn saved_audio_is_the_signed_file_written_whole_without_the_token() {
    let audio = common::pseudo_random_bytes(70_000, 9);
    let served = Reply { status: 200, headers: vec![("Content-Type".into(), "audio/flac".into())], body: audio.clone() };
    let server = MockServer::start(Router::new().fixed("GET", "/api/recordings/REC1/audio", served));
    let dir = tempfile::tempdir().unwrap();
    let target = dir.path().join("Zoom with Acme 2026-10-24.flac");
    let url = format!("{}/api/recordings/REC1/audio?expires=1&signature=abc", server.base_url());
    let size = client(&server).download_audio(&url, &target).await.unwrap();
    assert_eq!(size, audio.len() as u64);
    assert_eq!(std::fs::read(&target).unwrap(), audio);
    assert_eq!(std::fs::read_dir(dir.path()).unwrap().count(), 1, "no partial file is left next to it");
    assert_eq!(server.requests()[0].header("authorization"), None, "the signed link needs no token");
}

#[tokio::test]
async fn an_expired_audio_link_saves_nothing() {
    let server = MockServer::start(Router::new().fixed(
        "GET",
        "/api/recordings/REC1/audio",
        Reply::json(403, json!({"message": "Invalid signature."})),
    ));
    let dir = tempfile::tempdir().unwrap();
    let target = dir.path().join("call.flac");
    let url = format!("{}/api/recordings/REC1/audio?expires=1&signature=old", server.base_url());
    let result = client(&server).download_audio(&url, &target).await;
    assert!(matches!(result, Err(AppError::Server { status: 403, .. })), "{result:?}");
    assert_eq!(std::fs::read_dir(dir.path()).unwrap().count(), 0);
    let insecure = client(&server).download_audio("http://ledger.example.test/audio", &target).await;
    assert!(insecure.is_err(), "plain http is only allowed for a local server");
}

// ---- Client workspaces (v1.4) ----------------------------------------------------------------------------------

fn bearer() -> String {
    format!("Bearer {TOKEN}")
}

#[tokio::test]
async fn workspace_reads_hit_the_documented_paths() {
    let server = MockServer::start(
        Router::new()
            .fixed("GET", "/api/clients/C1/workspace", Reply::json(200, json!({"data": {"client": {"id": "C1", "name": "Acme", "ai_notes": true}, "memory": [], "notes": [], "files": []}})))
            .fixed("GET", "/api/clients/C1/bundle", Reply::json(200, json!({"data": {"text": "# Acme: project context\n\n## Brief\n"}})))
            .fixed("GET", "/api/sessions/S1/notes", Reply::json(200, json!({"data": {"status": "ready", "sections": [], "session": {"id": "S1"}}}))),
    );
    let c = client(&server);
    assert_eq!(c.client_workspace("C1").await.unwrap()["data"]["client"]["name"], "Acme");
    assert_eq!(c.client_bundle("C1", None).await.unwrap()["data"]["text"], "# Acme: project context\n\n## Brief\n");
    c.client_bundle("C1", Some(0)).await.unwrap();
    assert_eq!(c.session_notes("S1").await.unwrap()["data"]["status"], "ready");

    let requests = server.requests();
    let sent: Vec<(&str, &str)> = requests.iter().map(|r| (r.method.as_str(), r.path())).collect();
    assert_eq!(sent, [("GET", "/api/clients/C1/workspace"), ("GET", "/api/clients/C1/bundle"), ("GET", "/api/clients/C1/bundle"), ("GET", "/api/sessions/S1/notes")]);
    assert!(requests.iter().all(|r| r.header("authorization") == Some(bearer().as_str())));
    assert_eq!(requests[0].query(), None);
    assert_eq!(requests[1].query(), None, "without a count the server takes its default");
    assert_eq!(query_pairs(requests[2].query()), [("notes".to_string(), "0".to_string())]);
}

#[tokio::test]
async fn the_brief_is_saved_whole_and_refreshed_on_the_queue() {
    let server = MockServer::start(
        Router::new()
            .fixed("PUT", "/api/clients/C1/brief", Reply::json(200, json!({"data": {"edited": true, "status": "ready"}})))
            .fixed("POST", "/api/clients/C1/brief/refresh", Reply::json(202, json!({"data": {"edited": false, "status": "working"}}))),
    );
    let c = client(&server);
    let sections = json!({"goal": "An online shop", "scope": ["Login", "Checkout"], "people": ["Ali (owner)"], "glossary": []});
    assert_eq!(c.save_client_brief("C1", &sections).await.unwrap()["data"]["edited"], true);
    assert_eq!(c.refresh_client_brief("C1").await.unwrap()["data"]["status"], "working");

    let requests = server.requests();
    assert_eq!((requests[0].method.as_str(), requests[0].path()), ("PUT", "/api/clients/C1/brief"));
    assert_eq!(requests[0].json(), json!({"sections": sections}));
    assert_eq!((requests[1].method.as_str(), requests[1].path()), ("POST", "/api/clients/C1/brief/refresh"));
    assert!(requests.iter().all(|r| r.header("authorization") == Some(bearer().as_str())));
}

#[tokio::test]
async fn memory_lines_are_added_changed_and_deleted() {
    let line = json!({"data": {"id": "M1", "kind": "decision", "text": "Use Stripe", "pinned": false, "source": {"type": "user"}}});
    let server = MockServer::start(
        Router::new()
            .fixed("POST", "/api/clients/C1/memory", Reply::json(201, line.clone()))
            .fixed("PATCH", "/api/clients/C1/memory/M1", Reply::json(200, line))
            .fixed("DELETE", "/api/clients/C1/memory/M1", Reply::empty(204))
            .fixed("DELETE", "/api/clients/C1/memory/GONE", Reply::json(404, json!({"message": "Memory line not found.", "code": "memory_not_found"}))),
    );
    let c = client(&server);
    assert_eq!(c.add_client_memory("C1", "decision", "Use Stripe", Some("2026-10-31")).await.unwrap()["data"]["id"], "M1");
    c.add_client_memory("C1", "question", "Which hosting?", None).await.unwrap();
    c.update_client_memory("C1", "M1", &json!({"pinned": true})).await.unwrap();
    c.delete_client_memory("C1", "M1").await.unwrap();
    let gone = c.delete_client_memory("C1", "GONE").await.unwrap_err();
    assert_eq!((gone.status(), gone.code()), (Some(404), Some("memory_not_found")));

    let requests = server.requests();
    assert_eq!(requests[0].json(), json!({"kind": "decision", "text": "Use Stripe", "happened_on": "2026-10-31"}));
    assert_eq!(requests[1].json(), json!({"kind": "question", "text": "Which hosting?"}), "no day: the server takes today");
    assert_eq!((requests[2].method.as_str(), requests[2].path()), ("PATCH", "/api/clients/C1/memory/M1"));
    assert_eq!(requests[2].json(), json!({"pinned": true}));
    assert_eq!((requests[3].method.as_str(), requests[3].path()), ("DELETE", "/api/clients/C1/memory/M1"));
}

#[test]
fn the_multipart_body_is_one_file_part_between_the_boundaries() {
    let body = multipart_file("XyZ123", "file", "Scope \"v2\"\r\n.txt", "text/plain", b"Login\r\nCheckout");
    let expected = "--XyZ123\r\nContent-Disposition: form-data; name=\"file\"; filename=\"Scope v2.txt\"\r\nContent-Type: text/plain\r\n\r\nLogin\r\nCheckout\r\n--XyZ123--\r\n";
    assert_eq!(String::from_utf8(body).unwrap(), expected, "quotes and line breaks never reach the part's header");
    let empty = multipart_file("b", "file", "a.md", "text/markdown", b"");
    assert!(empty.ends_with(b"\r\n\r\n\r\n--b--\r\n"));
}

#[tokio::test]
async fn a_client_file_goes_up_as_one_multipart_file_part() {
    let server = MockServer::start(Router::new().fixed("POST", "/api/clients/C1/files", Reply::json(201, json!({"data": {"id": "F1", "name": "Scope v2.pdf", "status": "extracting"}}))));
    let bytes = common::pseudo_random_bytes(300_000, 11);
    let c = client(&server);
    let file = c.upload_client_file("C1", "Scope \"v2\".pdf", "application/pdf", bytes.clone()).await.unwrap();
    assert_eq!(file["data"]["status"], "extracting");
    c.upload_client_file("C1", "notes.md", "text/markdown", b"# Notes".to_vec()).await.unwrap();

    let requests = server.requests();
    let r = &requests[0];
    assert_eq!((r.method.as_str(), r.path()), ("POST", "/api/clients/C1/files"));
    assert_eq!(r.header("authorization"), Some(bearer().as_str()));
    let content_type = r.header("content-type").unwrap();
    let boundary = content_type.strip_prefix("multipart/form-data; boundary=").unwrap_or_else(|| panic!("{content_type}"));
    assert!(!boundary.is_empty());
    let head = format!("--{boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"Scope v2.pdf\"\r\nContent-Type: application/pdf\r\n\r\n");
    let tail = format!("\r\n--{boundary}--\r\n");
    assert!(r.body.starts_with(head.as_bytes()), "{:?}", String::from_utf8_lossy(&r.body[..200]));
    assert!(r.body.ends_with(tail.as_bytes()));
    assert_eq!(sha256_hex(&r.body[head.len()..r.body.len() - tail.len()]), sha256_hex(&bytes), "the file's bytes, untouched");
    assert_ne!(requests[1].header("content-type"), Some(content_type), "every upload has a boundary of its own");
}

#[tokio::test]
async fn pasted_instructions_and_file_deletes_use_the_files_endpoint() {
    let server = MockServer::start(
        Router::new()
            .fixed("POST", "/api/clients/C1/files", Reply::json(201, json!({"data": {"id": "F2", "status": "ready", "instructions": true}})))
            .fixed("DELETE", "/api/clients/C1/files/F1", Reply::empty(204)),
    );
    let c = client(&server);
    assert_eq!(c.add_client_instructions("C1", Some("Rules"), "Always copy Ali on invoices.").await.unwrap()["data"]["instructions"], true);
    c.add_client_instructions("C1", None, "Use metric units.").await.unwrap();
    c.delete_client_file("C1", "F1").await.unwrap();

    let requests = server.requests();
    assert!(requests[0].header("content-type").is_some_and(|t| t.starts_with("application/json")));
    assert_eq!(requests[0].json(), json!({"text": "Always copy Ali on invoices.", "name": "Rules"}));
    assert_eq!(requests[1].json(), json!({"text": "Use metric units.", "name": null}));
    assert_eq!((requests[2].method.as_str(), requests[2].path()), ("DELETE", "/api/clients/C1/files/F1"));
}

#[tokio::test]
async fn ask_sends_the_question_and_language_and_keeps_the_budget_code() {
    let server = MockServer::start(Router::new().route("POST", "/api/clients/C1/ask", |_, nth| {
        Action::Reply(if nth == 0 {
            Reply::json(200, json!({"data": {"answer": "Launch is on November 15.", "citations": [{"type": "call", "session_id": "S1", "at_ms": 125000}]}}))
        } else {
            Reply::json(403, json!({"message": "This month's AI budget ($5.00) is used up. Raise it in Settings → AI.", "code": "ai_budget_reached"}))
        })
    }));
    let c = client(&server);
    let answer = c.ask_client("C1", "When do we launch?", "roman_urdu").await.unwrap();
    assert_eq!(answer["data"]["answer"], "Launch is on November 15.");
    assert_eq!(answer["data"]["citations"][0]["at_ms"], 125000);
    let spent = c.ask_client("C1", "And the budget?", "en").await.unwrap_err();
    assert_eq!((spent.status(), spent.code()), (Some(403), Some("ai_budget_reached")));
    assert_eq!(spent.to_string(), "This month's AI budget ($5.00) is used up. Raise it in Settings → AI.", "the server's sentence is shown as it is");

    let requests = server.requests();
    assert_eq!(requests[0].json(), json!({"question": "When do we launch?", "language": "roman_urdu"}));
    assert_eq!(requests[1].json(), json!({"question": "And the budget?", "language": "en"}));
}

#[tokio::test]
async fn notes_that_were_never_written_are_a_404_with_their_code() {
    let server = MockServer::start(Router::new().fixed("GET", "/api/sessions/S2/notes", Reply::json(404, json!({"message": "This recording has no notes yet.", "code": "notes_not_found"}))));
    let result = client(&server).session_notes("S2").await;
    assert_eq!(result.as_ref().err().and_then(|e| e.code()), Some("notes_not_found"));
    let (status, message) = server_error(result);
    assert_eq!((status, message.as_str()), (404, "This recording has no notes yet."));
}

#[tokio::test]
async fn notes_are_written_again_with_or_without_a_language() {
    let server = MockServer::start(
        Router::new()
            .fixed("POST", "/api/sessions/S1/notes", Reply::json(202, json!({"data": {"status": "pending"}})))
            .fixed("POST", "/api/sessions/S3/notes", Reply::json(409, json!({"message": "File this recording under a client first.", "code": "no_client"}))),
    );
    let c = client(&server);
    assert_eq!(c.write_session_notes("S1", Some("roman_urdu")).await.unwrap()["data"]["status"], "pending");
    c.write_session_notes("S1", None).await.unwrap();
    assert_eq!(c.write_session_notes("S3", None).await.unwrap_err().code(), Some("no_client"));

    let requests = server.requests();
    assert_eq!(requests[0].json(), json!({"language": "roman_urdu"}));
    assert_eq!(requests[1].json(), json!({}), "no language: the server keeps its default");
}

#[tokio::test]
async fn always_write_x_as_y_is_a_whole_word_rule_for_the_client() {
    let server = MockServer::start(Router::new().fixed("POST", "/api/vocabulary/replacements", Reply::json(201, json!({"replacements": [{"from": "la ravel", "to": "Laravel", "match_case": false, "whole_word": true}]}))));
    let c = client(&server);
    let answer = c.add_replacement("la ravel", "Laravel", Some("01JB8Q4C1D2E3F4G5H6J7K8M9N")).await.unwrap();
    assert_eq!(answer["replacements"][0]["to"], "Laravel");
    c.add_replacement("acme limited", "Acme Ltd", None).await.unwrap();

    let requests = server.requests();
    assert_eq!(requests[0].json(), json!({"from": "la ravel", "to": "Laravel", "match_case": false, "whole_word": true, "client_id": "01JB8Q4C1D2E3F4G5H6J7K8M9N"}));
    assert_eq!(requests[1].json(), json!({"from": "acme limited", "to": "Acme Ltd", "match_case": false, "whole_word": true, "client_id": null}));
}

#[tokio::test]
async fn a_suggested_fix_is_accepted_or_dismissed_by_its_number() {
    let server = MockServer::start(
        Router::new()
            .fixed("POST", "/api/transcripts/T1/suggestions/0", Reply::json(200, json!({"id": "T1", "suggestions": [{"id": 0, "status": "accepted"}]})))
            .fixed("POST", "/api/transcripts/T1/suggestions/2", Reply::json(200, json!({"id": "T1", "suggestions": [{"id": 2, "status": "dismissed"}]})))
            .fixed("POST", "/api/transcripts/T1/suggestions/9", Reply::json(404, json!({"message": "That suggestion is no longer open.", "code": "suggestion_not_found"}))),
    );
    let c = client(&server);
    assert_eq!(c.decide_suggestion("T1", 0, true).await.unwrap()["id"], "T1");
    c.decide_suggestion("T1", 2, false).await.unwrap();
    let gone = c.decide_suggestion("T1", 9, true).await.unwrap_err();
    assert_eq!((gone.status(), gone.code()), (Some(404), Some("suggestion_not_found")));

    let requests = server.requests();
    assert_eq!(requests[0].json(), json!({"accept": true}));
    assert_eq!(requests[1].json(), json!({"accept": false}));
    assert!(requests.iter().all(|r| r.method == "POST" && r.header("authorization") == Some(bearer().as_str())));
}

// ---- Timeouts (slow) -------------------------------------------------------------------------------------------

#[tokio::test]
#[ignore = "waits for the 120 s request timeout; run with --ignored"]
async fn a_server_that_never_answers_times_out_after_two_minutes() {
    let server = MockServer::start(Router::new().route("GET", "/api/config", |_, _| {
        Action::Stall(Duration::from_secs(300))
    }));
    let started = std::time::Instant::now();
    let result = client(&server).config().await;
    let elapsed = started.elapsed();
    assert!(matches!(result, Err(AppError::Network(_))), "{result:?}");
    assert!(
        elapsed >= Duration::from_secs(115) && elapsed <= Duration::from_secs(135),
        "timed out after {elapsed:?}"
    );
}

// ---- POST /api/devices/report (v1.5) -----------------------------------------------------------------------------

fn device_report() -> desktop_lib::net::models::DeviceReport {
    use desktop_lib::mac_check::{CheckItem, CheckReport, CheckState};
    desktop_lib::net::models::DeviceReport::of_check(&CheckReport {
        platform: "macos",
        items: vec![CheckItem { key: "macos_version", title: "macOS version", state: CheckState::Ok, detail: "macOS 15.1.".into(), sentence: None, fix: None }],
        stopped: None,
        finished_at: chrono::Utc::now(),
        app_version: "1.5.0".into(),
        os_version: "15.1".into(),
        model: "Mac14,2".into(),
        brand: "Apple".into(),
        sent_at: None,
    })
}

#[tokio::test]
async fn a_device_report_is_a_bearer_json_post_and_answers_when_it_was_taken() {
    let server = MockServer::start(Router::new().fixed("POST", "/api/devices/report", Reply::json(201, serde_json::json!({"data": {"reported_at": "2026-11-06T12:00:00Z"}}))));
    let sent = client(&server).device_report(&device_report()).await.unwrap();
    assert_eq!(sent, "2026-11-06T12:00:00Z");
    let requests = server.requests_to("POST", "/api/devices/report");
    assert_eq!(requests.len(), 1);
    assert_eq!(requests[0].header("authorization"), Some(format!("Bearer {TOKEN}").as_str()));
    let body = requests[0].json();
    assert_eq!(body["platform"], "macos");
    assert_eq!(body["brand"], "Apple");
    assert_eq!(body["checks"][0]["key"], "macos_version");
}

#[tokio::test]
async fn an_older_server_says_it_takes_no_reports() {
    let server = MockServer::start(Router::new());
    let error = client(&server).device_report(&device_report()).await.unwrap_err();
    assert!(error.to_string().contains("does not take device reports"), "{error}");
}

#[tokio::test]
async fn too_many_reports_surface_the_server_s_answer() {
    let server = MockServer::start(Router::new().fixed("POST", "/api/devices/report", Reply::json(429, serde_json::json!({"error": {"code": "rate_limited", "message": "Too many reports."}}))));
    let (status, _) = server_error(client(&server).device_report(&device_report()).await);
    assert_eq!(status, 429);
}

// ---- Screen-share privacy (v1.8.1) -------------------------------------------------------------------------------

#[tokio::test]
async fn share_bars_are_fetched_with_the_kept_etag_and_a_304_keeps_them() {
    let body = std::fs::read_to_string(std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("../../web/resources/data/share-bars.json")).unwrap();
    let served = body.clone();
    let server = MockServer::start(Router::new().route("GET", "/api/config/share-bars", move |req, _| {
        if req.header("if-none-match") == Some("\"v1\"") {
            Action::Reply(Reply::empty(304))
        } else {
            Action::Reply(Reply::raw_json(200, &served).header("ETag", "\"v1\""))
        }
    }));
    let (text, etag) = client(&server).share_bars(None).await.unwrap().expect("new patterns");
    assert_eq!(text, body, "the body is kept as it came");
    assert_eq!(etag.as_deref(), Some("\"v1\""));
    assert_eq!(client(&server).share_bars(Some("\"v1\"")).await.unwrap(), None, "304: the kept ones stay");
    let requests = server.requests_to("GET", "/api/config/share-bars");
    assert_eq!(requests[1].header("if-none-match"), Some("\"v1\""));
    assert_eq!(requests[0].header("authorization"), Some(format!("Bearer {TOKEN}").as_str()));
}

#[tokio::test]
async fn a_server_without_share_bars_leaves_the_built_in_ones() {
    let server = MockServer::start(Router::new().fixed("GET", "/api/config/share-bars", Reply::json(404, json!({"message": "Not found", "code": "not_found"}))));
    assert_eq!(client(&server).share_bars(None).await.unwrap(), None);
}

#[tokio::test]
async fn a_share_check_result_is_posted_with_only_the_documented_fields() {
    let server = MockServer::start(Router::new().fixed("POST", "/api/diagnostics/share-checks", Reply::json(201, json!({"data": {"id": "01JC"}}))));
    let report = ShareCheckReport {
        platform: "macos".into(),
        os_build: "27.3 (26C5035r)".into(),
        app_version: "1.8.1".into(),
        method: "sck".into(),
        result: "pass".into(),
        reason: None,
        meeting_app: None,
        meeting_app_version: None,
        share_mode: None,
    };
    client(&server).share_check_report(&report).await.unwrap();
    let sent = server.requests_to("POST", "/api/diagnostics/share-checks");
    assert_eq!(sent.len(), 1);
    assert_eq!(
        sent[0].json(),
        json!({"platform": "macos", "os_build": "27.3 (26C5035r)", "app_version": "1.8.1", "method": "sck", "result": "pass", "reason": null, "meeting_app": null, "meeting_app_version": null, "share_mode": null})
    );
    let refused = MockServer::start(Router::new().fixed("POST", "/api/diagnostics/share-checks", Reply::json(422, json!({"message": "The given data was invalid.", "code": "validation_failed"}))));
    assert_eq!(server_error(client(&refused).share_check_report(&report).await).0, 422);
}

// ---- Mark as read / unread for many (contract 2.0.0-y) ------------------------------------------------------------

/// The server's answer for a chunk: every id done but those starting with "x", which it does not find.
fn opened_answer(request: &common::Recorded) -> Action {
    let ids: Vec<String> = serde_json::from_value(request.json()["ids"].clone()).unwrap();
    let (gone, done): (Vec<String>, Vec<String>) = ids.into_iter().partition(|id| id.starts_with('x'));
    Reply::json(200, json!({"done": done, "not_found": gone})).into()
}

#[tokio::test]
async fn mark_as_read_and_unread_for_many_send_one_request_per_200_ids_and_join_the_answers() {
    let server = MockServer::start(
        Router::new().route("POST", "/api/sessions/opened", |r, _| opened_answer(r)).route("DELETE", "/api/sessions/opened", |r, _| opened_answer(r)),
    );
    let mut ids: Vec<String> = (0..449).map(|n| format!("r{n:03}")).collect();
    ids.insert(300, "x-gone".into());
    let read = client(&server).sessions_opened(&ids).await.unwrap().expect("a 2.0.0-y server");
    let sent = server.requests_to("POST", "/api/sessions/opened");
    assert_eq!(sent.iter().map(|r| r.json()["ids"].as_array().unwrap().len()).collect::<Vec<_>>(), vec![200, 200, 50]);
    assert_eq!(sent[0].json()["ids"][0], json!("r000"));
    assert_eq!(sent[1].json()["ids"][100], json!("x-gone"), "in the order given");
    assert_eq!(read.done.len(), 449);
    assert_eq!(read.not_found, vec!["x-gone".to_string()]);

    let unread = client(&server).sessions_unopened(&ids[..3]).await.unwrap().unwrap();
    assert_eq!(server.requests_to("DELETE", "/api/sessions/opened")[0].json(), json!({"ids": ["r000", "r001", "r002"]}));
    assert_eq!(unread, OpenedMany { done: vec!["r000".into(), "r001".into(), "r002".into()], not_found: vec![] });
    assert!(server.requests().iter().all(|r| r.path() == "/api/sessions/opened"), "never DELETE /api/sessions/{{id}}");
}

#[tokio::test]
async fn an_older_server_without_the_bulk_route_gives_none_so_the_page_goes_one_by_one() {
    // Today's live server: POST answers 405; DELETE reaches DELETE /api/sessions/{id} with the id "opened" (404, or 403
    // for someone who may not record); a 200 without `done` is not this answer either.
    let server = MockServer::start(
        Router::new()
            .fixed("POST", "/api/sessions/opened", Reply::json(405, json!({"error": {"code": "method_not_allowed", "message": "Method not allowed."}})))
            .fixed("DELETE", "/api/sessions/opened", Reply::json(404, json!({"error": {"code": "not_found", "message": "Session not found."}}))),
    );
    let ids: Vec<String> = (0..450).map(|n| format!("r{n}")).collect();
    assert_eq!(client(&server).sessions_opened(&ids).await.unwrap(), None);
    assert_eq!(client(&server).sessions_unopened(&ids).await.unwrap(), None);
    assert_eq!(server.requests().len(), 2, "one try each, not one per chunk");
    for (status, body) in [(403, json!({"error": {"code": "forbidden", "message": "No."}})), (200, json!({"changed": 3})), (204, Value::Null)] {
        let reply = if status == 204 { Reply::empty(204) } else { Reply::json(status, body) };
        let other = MockServer::start(Router::new().fixed("DELETE", "/api/sessions/opened", reply));
        assert_eq!(client(&other).sessions_unopened(&ids[..2]).await.unwrap(), None, "{status}");
    }
}

#[tokio::test]
async fn a_server_down_busy_or_out_of_reach_is_an_error_never_an_older_server() {
    // Only an older server's answers make the page go one by one; anything else must not turn into a request per
    // recording (the device's requests are limited).
    let ids: Vec<String> = (0..450).map(|n| format!("r{n}")).collect();
    for (method, status) in [("POST", 503), ("POST", 429), ("POST", 408), ("POST", 403), ("POST", 422), ("DELETE", 500)] {
        let server = MockServer::start(Router::new().fixed(method, "/api/sessions/opened", Reply::json(status, json!({"message": "No."}))));
        let api = client(&server);
        let answer = if method == "POST" { api.sessions_opened(&ids).await } else { api.sessions_unopened(&ids).await };
        assert!(matches!(answer, Err(AppError::Server { status: s, .. }) if s == status), "{method} {status}: {answer:?}");
        assert_eq!(server.requests().len(), 1, "{method} {status}: one try");
    }
    // Out of reach: nothing listens there.
    let gone = ApiClient::new("http://127.0.0.1:9", &[], Some(TOKEN.to_string())).expect("local client");
    assert!(gone.sessions_opened(&ids[..2]).await.is_err());
}

#[tokio::test]
async fn a_later_chunk_that_fails_keeps_what_was_done_and_its_ids_are_in_neither_list() {
    let server = MockServer::start(Router::new().route("POST", "/api/sessions/opened", |r, nth| {
        if nth == 0 { opened_answer(r) } else { Reply::json(503, json!({"error": {"code": "unavailable", "message": "Try later."}})).into() }
    }));
    let ids: Vec<String> = (0..250).map(|n| format!("r{n}")).collect();
    let answer = client(&server).sessions_opened(&ids).await.unwrap().unwrap();
    assert_eq!(answer.done, ids[..200].to_vec());
    assert!(answer.not_found.is_empty());
}
