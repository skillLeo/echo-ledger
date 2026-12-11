//! Improve a transcript (RTX-01, contract 2.0.0-ab "Improve a transcript"), the core's side: start one (Auto or a picked
//! language, Auto · 2 · 3 or more speakers), read how far it is, stop it, list the versions and use an earlier one,
//! against an in-process HTTP server.

mod common;

use serde_json::json;

use common::{MockServer, Reply, Router};
use desktop_lib::net::api::{ApiClient, ImproveLanguage};

const TOKEN: &str = "7|eld_TOKEN_PLACEHOLDER";
const A: &str = "01JB8Q4C1D2E3F4G5H6J7K8M9N";
const T: &str = "01JT8Q4C1D2E3F4G5H6J7K8M9N";

fn client(server: &MockServer) -> ApiClient {
    common::init_tls();
    ApiClient::new(&server.base_url(), &[], Some(TOKEN.to_string())).expect("local client")
}

fn job(status: &str, progress: u8) -> serde_json::Value {
    json!({"id": "01JJ", "session_id": A, "status": status, "progress": progress, "language": "ur", "speakers": null, "minutes": 24,
        "transcript_id": "01JN", "previous_transcript_id": T, "error_code": null, "started_at": "2026-12-11T09:00:00+00:00", "finished_at": null})
}

#[tokio::test]
async fn improve_starts_in_auto_a_picked_or_the_recordings_own_language_with_its_speakers() {
    let path = format!("/api/sessions/{A}/improve");
    let server = MockServer::start(Router::new().fixed("POST", &path, Reply::json(202, json!({"job": job("waiting", 0)}))));
    let api = client(&server);
    assert_eq!(api.improve(A, ImproveLanguage::Auto, None).await.unwrap(), json!({"job": job("waiting", 0)}));
    api.improve(A, ImproveLanguage::Picked("ur".into()), Some(2)).await.unwrap();
    api.improve(A, ImproveLanguage::Own, Some(3)).await.unwrap();
    let sent = server.requests_to("POST", &path);
    assert_eq!(sent[0].header("authorization"), Some(format!("Bearer {TOKEN}").as_str()));
    assert_eq!(sent[0].json(), json!({"language": "auto", "speakers": "auto"}));
    assert_eq!(sent[1].json(), json!({"language": "ur", "speakers": 2}));
    // The recording's own language: no `language` at all, so the server never runs it in English by itself.
    assert_eq!(sent[2].json(), json!({"speakers": 3}));
}

#[tokio::test]
async fn the_job_is_read_and_stopped() {
    let path = format!("/api/sessions/{A}/improve");
    let server = MockServer::start(
        Router::new()
            .fixed("GET", &path, Reply::json(200, json!({"job": job("running", 35), "estimate_minutes": null, "speakers_supported": false})))
            .fixed("DELETE", &path, Reply::json(200, json!({"job": job("cancelled", 35)}))),
    );
    let api = client(&server);
    let answer = api.improve_job(A).await.unwrap();
    assert_eq!(answer["job"]["progress"], 35);
    // 2.0.0-ac: what the sheet offers reaches the app as the server sent it (no minutes billed, no Speakers).
    assert!(answer["estimate_minutes"].is_null());
    assert_eq!(answer["speakers_supported"], json!(false));
    assert_eq!(api.cancel_improve(A).await.unwrap()["job"]["status"], "cancelled");
    assert_eq!(server.requests_to("DELETE", &path).len(), 1);
}

#[tokio::test]
async fn nothing_running_and_a_busy_recording_say_so_in_the_apps_words() {
    let path = format!("/api/sessions/{A}/improve");
    let server = MockServer::start(
        Router::new()
            .fixed("DELETE", &path, Reply::json(409, json!({"code": "not_running", "message": "No improve job is running for this session."})))
            .fixed("POST", &format!("/api/sessions/{A}/versions/{T}/use"), Reply::json(409, json!({"code": "busy", "message": "Busy."}))),
    );
    let api = client(&server);
    let stopped = api.cancel_improve(A).await.unwrap_err();
    assert_eq!(stopped.code(), Some("not_running"));
    assert_eq!(stopped.to_string(), "The transcript isn't being improved any more.");
    let busy = api.use_transcript_version(A, T).await.unwrap_err();
    assert_eq!(busy.code(), Some("busy"));
    assert_eq!(busy.to_string(), "The transcript is being improved. Try again when it is done.");
}

#[tokio::test]
async fn the_versions_are_listed_and_an_earlier_one_used() {
    let versions = json!({"versions": [
        {"transcript_id": "01JN", "current": true, "language": "ur", "provider": "assemblyai", "provider_label": "AssemblyAI", "completed_at": "2026-12-11T09:05:00+00:00", "kept_until": null},
        {"transcript_id": T, "current": false, "language": "en", "provider": "groq", "provider_label": "Groq", "completed_at": "2026-12-10T09:05:00+00:00", "kept_until": "2027-01-10T09:05:00+00:00"},
    ]});
    let server = MockServer::start(
        Router::new()
            .fixed("GET", &format!("/api/sessions/{A}/versions"), Reply::json(200, versions.clone()))
            .fixed("POST", &format!("/api/sessions/{A}/versions/{T}/use"), Reply::json(200, versions.clone())),
    );
    let api = client(&server);
    assert_eq!(api.transcript_versions(A).await.unwrap(), versions);
    assert_eq!(api.use_transcript_version(A, T).await.unwrap(), versions);
    assert_eq!(server.requests_to("POST", &format!("/api/sessions/{A}/versions/{T}/use")).len(), 1);
}
