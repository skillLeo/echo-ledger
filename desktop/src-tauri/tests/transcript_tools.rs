//! Transcript tools on the desktop (plan B7-B12): search, edits, speaker names, exports, share links and
//! "Add to vocabulary", against an in-process HTTP server.

mod common;

use serde_json::{Value, json};

use common::{MockServer, Reply, Router, query_value};
use desktop_lib::error::AppError;
use desktop_lib::net::api::{AiExportStep, ApiClient, ai_export_fallback_name, ai_export_step, filename_from_disposition, keep_where_chosen};
use desktop_lib::net::models::AiExport;

const TOKEN: &str = "7|eld_TOKEN_PLACEHOLDER";
const ID: &str = "01JB8Q4C1D2E3F4G5H6J7K8M9N";

fn client(server: &MockServer) -> ApiClient {
    common::init_tls();
    ApiClient::new(&server.base_url(), &[], Some(TOKEN.to_string())).expect("local client")
}

#[tokio::test]
async fn search_sends_the_query_and_filters() {
    let server = MockServer::start(Router::new().fixed("GET", "/api/search", Reply::json(200, json!({"data": [], "next_page": null}))));
    let params = vec![("q".to_string(), "invoice due".to_string()), ("tag".to_string(), "Budget".to_string()), ("bookmarked".to_string(), "1".to_string())];

    client(&server).search(&params).await.unwrap();

    let r = &server.requests()[0];
    assert_eq!(query_value(r.query(), "q").as_deref(), Some("invoice due"));
    assert_eq!(query_value(r.query(), "tag").as_deref(), Some("Budget"));
    assert_eq!(query_value(r.query(), "bookmarked").as_deref(), Some("1"));
    assert_eq!(r.header("authorization"), Some(format!("Bearer {TOKEN}").as_str()));
}

#[tokio::test]
async fn an_edit_patches_one_line() {
    let path = format!("/api/transcripts/{ID}");
    let server = MockServer::start(Router::new().fixed("PATCH", &path, Reply::json(200, json!({"id": ID, "segments": []}))));

    client(&server).edit_transcript(ID, 3, "Corrected text", "Corected text").await.unwrap();

    assert_eq!(server.requests()[0].json(), json!({"edits": [{"index": 3, "text": "Corrected text", "was": "Corected text"}]}));
}

#[tokio::test]
async fn an_edit_of_a_line_that_changed_meanwhile_brings_the_transcript_as_it_is_now() {
    let path = format!("/api/transcripts/{ID}");
    let now = json!({"id": ID, "segments": [{"text": "The other device's words"}]});
    for (code, sentence) in [
        ("line_changed", "This line has a newer text now. What you typed wasn't saved."),
        ("transcript_replaced", "This recording has a newer version of its text now. What you typed wasn't saved."),
    ] {
        let server = MockServer::start(Router::new().fixed("PATCH", &path, Reply::json(409, json!({"code": code, "message": "the server's words", "index": 0, "transcript": now}))));
        let refused = client(&server).edit_transcript(ID, 0, "mine", "theirs before").await.unwrap_err();
        assert_eq!(serde_json::to_value(&refused).unwrap(), json!({"code": code, "message": sentence, "text": sentence, "transcript": now}));
    }
    // Every other refusal stays what it was: words, and no transcript.
    let server = MockServer::start(Router::new().fixed("PATCH", &path, Reply::json(409, json!({"code": "transcript_not_ready", "message": "Not ready."}))));
    let refused = client(&server).edit_transcript(ID, 0, "mine", "theirs").await.unwrap_err();
    assert_eq!((refused.status(), refused.code()), (Some(409), Some("transcript_not_ready")));
    assert!(serde_json::to_value(&refused).unwrap().is_string());
}

#[tokio::test]
async fn a_press_on_a_version_that_was_replaced_brings_the_one_of_now_and_says_why_nothing_was_changed() {
    let now = json!({"id": "01JB8Q4C1D2E3F4G5H6J7K8M9P", "segments": [{"text": "The price is four thousand."}], "suggestions": [{"id": 0}]});
    let press = async |route: &str, status: u16, body: Value| {
        let server = MockServer::start(Router::new().fixed("POST", &format!("/api/transcripts/{ID}/{route}"), Reply::json(status, body)));
        let api = client(&server);
        match route {
            "replace" => api.replace_in_transcript(ID, "4,000", "5,000", false, true).await,
            "restore" => api.restore_transcript(ID).await,
            _ => api.decide_suggestion(ID, 0, true).await,
        }
        .unwrap_err()
    };
    for (route, sentence) in [
        ("suggestions/0", "That suggestion is no longer open."),
        ("replace", "This recording has a newer version of its text now. Nothing was changed."),
        ("restore", "This recording has a newer version of its text now. Nothing was changed."),
    ] {
        let refused = press(route, 409, json!({"code": "transcript_replaced", "message": "the server's words", "transcript": now})).await;
        assert_eq!(serde_json::to_value(&refused).unwrap(), json!({"code": "transcript_replaced", "message": sentence, "text": sentence, "transcript": now}));

        // Every other refusal stays what it was: words, and no transcript.
        let refused = press(route, 409, json!({"code": "transcript_not_ready", "message": "Not ready."})).await;
        assert_eq!((refused.status(), refused.code()), (Some(409), Some("transcript_not_ready")));
        assert!(serde_json::to_value(&refused).unwrap().is_string());
    }
    let closed = press("suggestions/0", 404, json!({"code": "suggestion_not_found", "message": "That suggestion is no longer open."})).await;
    assert_eq!(serde_json::to_value(&closed).unwrap(), json!("That suggestion is no longer open."));
}

#[tokio::test]
async fn find_and_replace_restore_and_revisions_use_their_routes() {
    let server = MockServer::start(
        Router::new()
            .fixed("POST", &format!("/api/transcripts/{ID}/replace"), Reply::json(200, json!({"replaced": 2, "transcript": {}})))
            .fixed("POST", &format!("/api/transcripts/{ID}/restore"), Reply::json(200, json!({"id": ID})))
            .fixed("GET", &format!("/api/transcripts/{ID}/revisions"), Reply::json(200, json!({"data": [{"source": "original"}]}))),
    );
    let api = client(&server);

    assert_eq!(api.replace_in_transcript(ID, "acme", "Acme Ltd", false, true).await.unwrap()["replaced"], 2);
    api.restore_transcript(ID).await.unwrap();
    assert_eq!(api.transcript_revisions(ID).await.unwrap()["data"][0]["source"], "original");

    assert_eq!(server.requests()[0].json(), json!({"find": "acme", "replace": "Acme Ltd", "match_case": false, "whole_word": true}));
}

#[tokio::test]
async fn speakers_are_renamed_by_label() {
    let server = MockServer::start(Router::new().fixed("PUT", &format!("/api/sessions/{ID}/speakers"), Reply::json(200, json!({"speaker_names": {"Client": "Jane"}}))));
    let mut names = serde_json::Map::new();
    names.insert("Client".into(), Value::from("Jane"));
    names.insert("Me".into(), Value::Null);

    let answer = client(&server).rename_speakers(ID, "tr-1", &names, true).await.unwrap();

    assert_eq!(answer["speaker_names"]["Client"], "Jane");
    assert_eq!(server.requests()[0].json(), json!({"transcript_id": "tr-1", "names": {"Client": "Jane", "Me": null}, "remember_for_client": true}));
}

#[tokio::test]
async fn names_for_a_version_that_was_replaced_are_refused_with_the_one_of_now() {
    let now = json!({"id": "tr-2", "kind": "final", "segments": [{"speaker": "Speaker 1", "text": "That is too much."}]});
    let server = MockServer::start(Router::new().fixed(
        "PUT",
        &format!("/api/sessions/{ID}/speakers"),
        Reply::json(409, json!({"message": "Nothing was changed.", "code": "transcript_replaced", "transcript": now})),
    ));
    let mut names = serde_json::Map::new();
    names.insert("Speaker 1".into(), Value::from("Ahmed Khan"));

    match client(&server).rename_speakers(ID, "tr-1", &names, false).await {
        Err(AppError::Coded { code, detail }) => {
            assert_eq!(code, "transcript_replaced");
            assert_eq!(detail["transcript"], now);
            assert_eq!(detail["text"], "This recording has a newer version of its text now. Nothing was changed.");
        }
        other => panic!("expected the version of now, got {other:?}"),
    }
}

#[tokio::test]
async fn an_export_returns_the_file_and_the_server_s_name() {
    let path = format!("/api/transcripts/{ID}/export");
    let server = MockServer::start(Router::new().fixed(
        "GET",
        &path,
        Reply::html(200, "WEBVTT\n").header("Content-Disposition", "attachment; filename=\"Acme 2026-10-24.vtt\"; filename*=utf-8''%D9%82%DB%8C%D9%85%D8%AA%202026-10-24.vtt"),
    ));

    let (bytes, name) = client(&server).export_transcript(ID, "vtt", true, false, None).await.unwrap();

    assert_eq!(bytes, b"WEBVTT\n");
    assert_eq!(name, "قیمت 2026-10-24.vtt", "the UTF-8 name wins");
    let r = &server.requests()[0];
    assert_eq!(query_value(r.query(), "format").as_deref(), Some("vtt"));
    assert_eq!(query_value(r.query(), "speakers").as_deref(), Some("0"));
}

#[tokio::test]
async fn an_unfinished_transcript_cannot_be_exported() {
    let server = MockServer::start(Router::new().fixed(
        "GET",
        &format!("/api/transcripts/{ID}/export"),
        Reply::json(409, json!({"message": "The transcript is not finished yet.", "code": "transcript_not_ready"})),
    ));

    match client(&server).export_transcript(ID, "txt", true, true, None).await {
        Err(AppError::Server { status, code, .. }) => assert_eq!((status, code.as_deref()), (409, Some("transcript_not_ready"))),
        other => panic!("expected a refusal, got {other:?}"),
    }
}

#[tokio::test]
async fn share_links_are_made_listed_and_revoked() {
    let server = MockServer::start(
        Router::new()
            .fixed("POST", &format!("/api/sessions/{ID}/shares"), Reply::json(201, json!({"id": "s1", "url": "https://ledger.example.com/s/abc"})))
            .fixed("GET", &format!("/api/sessions/{ID}/shares"), Reply::json(200, json!({"data": [{"id": "s1", "active": true}]})))
            .fixed("DELETE", "/api/shares/s1", Reply::empty(204)),
    );
    let api = client(&server);

    assert_eq!(api.create_share(ID, 86_400, Some("secret12"), true).await.unwrap()["url"], "https://ledger.example.com/s/abc");
    assert_eq!(api.list_shares(ID).await.unwrap()["data"][0]["active"], true);
    api.revoke_share("s1").await.unwrap();

    assert_eq!(server.requests()[0].json(), json!({"expires_in": 86400, "password": "secret12", "include_audio": true}));
}

#[tokio::test]
async fn a_keyterm_is_added_for_the_client() {
    let server = MockServer::start(Router::new().fixed("POST", "/api/vocabulary/keyterms", Reply::json(201, json!({"keyterms": ["Farah Khan"]}))));

    client(&server).add_keyterm("Farah Khan", Some(ID)).await.unwrap();

    assert_eq!(server.requests()[0].json(), json!({"term": "Farah Khan", "client_id": ID}));
}

#[test]
fn export_names_are_safe_for_the_file_system() {
    assert_eq!(filename_from_disposition("attachment; filename=\"a.txt\"").as_deref(), Some("a.txt"));
    assert_eq!(filename_from_disposition("attachment; filename=\"../../evil.txt\"").as_deref(), Some("evil.txt"));
    assert_eq!(filename_from_disposition("attachment; filename*=utf-8''a%2Fb%3A.md").as_deref(), Some("ab.md"));
    assert_eq!(filename_from_disposition("attachment").as_deref(), None);
    assert_eq!(filename_from_disposition("attachment; filename=\"...\"").as_deref(), None);
}

// ---- Export ▸ For AI, with screens (since 2.1, AIX-01) ---------------------------------------------------------------

const QUICK: std::time::Duration = std::time::Duration::from_millis(10);
const LONG: std::time::Duration = std::time::Duration::from_secs(30);

fn zip_reply(bytes: &[u8]) -> Reply {
    Reply { status: 200, headers: vec![("Content-Type".into(), "application/zip".into())], body: bytes.to_vec() }
}

#[tokio::test]
async fn an_export_for_ai_of_a_small_recording_is_the_answer_s_file_streamed_to_disk() {
    let package = b"PK\x03\x04 the package \x00\xff".to_vec();
    let server = MockServer::start(Router::new().fixed(
        "GET",
        &format!("/api/transcripts/{ID}/export"),
        zip_reply(&package).header("Content-Disposition", "attachment; filename=\"Acme 2026-10-24 (for AI).zip\""),
    ));
    let api = client(&server);

    let ready = api.export_for_ai_paced(ID, "ai_zip", QUICK, LONG).await.unwrap();
    assert_eq!(ready.filename, "Acme 2026-10-24 (for AI).zip");
    let dir = tempfile::tempdir().unwrap();
    let path = dir.path().join(&ready.filename);
    assert_eq!(api.save_ai_export(ready.file, &path).await.unwrap(), package.len() as u64);
    assert_eq!(std::fs::read(&path).unwrap(), package);
    assert!(!dir.path().join("Acme 2026-10-24 (for AI).zip.part").exists(), "no half-written file is left");

    let r = &server.requests()[0];
    assert_eq!(query_value(r.query(), "format").as_deref(), Some("ai_zip"));
    assert!(r.header("authorization").is_some_and(|a| a.starts_with("Bearer ")));
}

#[tokio::test]
async fn the_save_dialog_opens_only_once_the_export_is_on_disk_and_cancelling_leaves_nothing() {
    // The answer is never held open while the person picks a place: the package is downloaded first, then asked about.
    let package = b"PK\x03\x04 the whole package".to_vec();
    let server = MockServer::start(Router::new().fixed(
        "GET",
        &format!("/api/transcripts/{ID}/export"),
        zip_reply(&package).header("Content-Disposition", "attachment; filename=\"Acme 2026-10-24 (for AI).zip\""),
    ));
    let api = client(&server);
    let temp = tempfile::tempdir().unwrap();
    let chosen = tempfile::tempdir().unwrap();
    let target = chosen.path().join("Acme 2026-10-24 (for AI).zip");

    let downloaded = api.download_ai_export_paced(ID, "ai_zip", temp.path(), QUICK, LONG).await.unwrap();
    assert_eq!(downloaded.filename, "Acme 2026-10-24 (for AI).zip");
    let saved = keep_where_chosen(&downloaded.path, || {
        // By the time the dialog is up the request is over and the file is complete.
        assert_eq!(server.requests().len(), 1);
        assert_eq!(std::fs::read(&downloaded.path).unwrap(), package);
        let target = target.clone();
        async move { Some(target) }
    })
    .await
    .unwrap();
    assert_eq!(saved.as_deref(), Some(target.as_path()));
    assert_eq!(std::fs::read(&target).unwrap(), package);
    assert!(!downloaded.path.exists(), "moved, not copied");

    // Cancelled: the downloaded file goes, nothing is saved.
    let again = api.download_ai_export_paced(ID, "ai_zip", temp.path(), QUICK, LONG).await.unwrap();
    assert_eq!(keep_where_chosen(&again.path, || async { None }).await.unwrap(), None);
    assert!(!again.path.exists());
    assert_eq!(std::fs::read_dir(temp.path()).unwrap().count(), 0, "nothing left in the temporary folder");
}

#[tokio::test]
async fn a_large_one_is_waited_for_on_the_queue_then_fetched_from_its_signed_link_without_the_token() {
    let pdf = b"%PDF-1.7 made on the queue".to_vec();
    let link_pdf = pdf.clone();
    let server = MockServer::start(
        Router::new()
            .fixed(
                "GET",
                &format!("/api/transcripts/{ID}/export"),
                Reply::json(202, json!({"id": "01JFAIEXPORT", "status": "making", "url": null, "filename": "Acme 2026-10-24 (for AI).pdf", "expires_at": null})),
            )
            .route("GET", "/api/ai-exports/01JFAIEXPORT", |r, nth| {
                let host = r.header("host").unwrap_or_default().to_string();
                if nth < 2 {
                    Reply::json(200, json!({"id": "01JFAIEXPORT", "status": "making", "url": null, "filename": "Acme 2026-10-24 (for AI).pdf"})).into()
                } else {
                    Reply::json(200, json!({"id": "01JFAIEXPORT", "status": "ready", "url": format!("http://{host}/ai-exports/01JFAIEXPORT/download?signature=abc"),
                        "filename": "Acme 2026-10-24 (for AI).pdf", "expires_at": "2026-12-15T10:00:00+00:00"})).into()
                }
            })
            .route("GET", "/ai-exports/01JFAIEXPORT/download", move |_, _| {
                Reply { status: 200, headers: vec![("Content-Type".into(), "application/pdf".into())], body: link_pdf.clone() }.into()
            }),
    );
    let api = client(&server);

    let ready = api.export_for_ai_paced(ID, "ai_pdf", QUICK, LONG).await.unwrap();
    assert_eq!(ready.filename, "Acme 2026-10-24 (for AI).pdf");
    let dir = tempfile::tempdir().unwrap();
    let path = dir.path().join(&ready.filename);
    api.save_ai_export(ready.file, &path).await.unwrap();
    assert_eq!(std::fs::read(&path).unwrap(), pdf);

    assert_eq!(server.requests_to("GET", "/api/ai-exports/01JFAIEXPORT").len(), 3, "asked until it was ready");
    let download = &server.requests_to("GET", "/ai-exports/01JFAIEXPORT/download")[0];
    assert_eq!(query_value(download.query(), "signature").as_deref(), Some("abc"));
    assert!(download.header("authorization").is_none(), "the signed link goes without the token");
}

#[tokio::test]
async fn a_failed_export_for_ai_says_why_and_a_link_of_another_site_is_never_fetched() {
    let failed = MockServer::start(
        Router::new()
            .fixed("GET", &format!("/api/transcripts/{ID}/export"), Reply::json(202, json!({"id": "01JF", "status": "making", "url": null})))
            .fixed("GET", "/api/ai-exports/01JF", Reply::json(200, json!({"id": "01JF", "status": "failed", "url": null, "error": "A screen could not be read."}))),
    );
    match client(&failed).export_for_ai_paced(ID, "ai_zip", QUICK, LONG).await {
        Err(e) => assert_eq!(e.to_string(), "A screen could not be read."),
        Ok(_) => panic!("a failed export must not be saved"),
    }

    let foreign = MockServer::start(
        Router::new()
            .fixed("GET", &format!("/api/transcripts/{ID}/export"), Reply::json(202, json!({"id": "01JF", "status": "making", "url": null})))
            .fixed("GET", "/api/ai-exports/01JF", Reply::json(200, json!({"id": "01JF", "status": "ready", "url": "https://elsewhere.example.com/x.zip"}))),
    );
    match client(&foreign).export_for_ai_paced(ID, "ai_zip", QUICK, LONG).await {
        Err(e) => assert_eq!(e.to_string(), "The server sent an export link of another site."),
        Ok(_) => panic!("a link of another site must not be fetched"),
    }

    let slow = MockServer::start(
        Router::new()
            .fixed("GET", &format!("/api/transcripts/{ID}/export"), Reply::json(202, json!({"id": "01JF", "status": "making", "url": null})))
            .fixed("GET", "/api/ai-exports/01JF", Reply::json(200, json!({"id": "01JF", "status": "making", "url": null}))),
    );
    match client(&slow).export_for_ai_paced(ID, "ai_zip", QUICK, std::time::Duration::from_millis(50)).await {
        Err(e) => assert!(e.to_string().contains("taking too long"), "{e}"),
        Ok(_) => panic!("it gives up after its wait"),
    }
}

#[tokio::test]
async fn an_export_for_ai_is_refused_for_another_format_and_passes_the_server_s_refusal_on() {
    let server = MockServer::start(Router::new().fixed(
        "GET",
        &format!("/api/transcripts/{ID}/export"),
        Reply::json(404, json!({"message": "Transcript not found.", "code": "transcript_not_found"})),
    ));
    let api = client(&server);
    assert!(api.export_for_ai_paced(ID, "zip", QUICK, LONG).await.is_err());
    assert!(server.requests().is_empty(), "nothing is asked for an unknown format");
    match api.export_for_ai_paced(ID, "ai_pdf", QUICK, LONG).await {
        Err(AppError::Server { status, code, .. }) => assert_eq!((status, code.as_deref()), (404, Some("transcript_not_found"))),
        other => panic!("expected the server's refusal, got {:?}", other.err()),
    }
}

#[test]
fn a_queued_export_s_next_step_and_its_fallback_name() {
    let base = "https://ledger.example.com";
    let export = |status: &str, url: Option<&str>, error: Option<&str>| AiExport {
        id: "01JF".into(), status: status.into(), url: url.map(str::to_string), error: error.map(str::to_string), ..Default::default()
    };
    assert_eq!(ai_export_step(base, &export("making", None, None)), AiExportStep::Wait);
    assert_eq!(ai_export_step(base, &export("queued", None, None)), AiExportStep::Wait, "an unknown state waits");
    assert_eq!(
        ai_export_step(base, &export("ready", Some("https://ledger.example.com/ai-exports/01JF/download?signature=x"), None)),
        AiExportStep::Ready("https://ledger.example.com/ai-exports/01JF/download?signature=x".into())
    );
    for bad in ["http://ledger.example.com/x", "https://ledger.example.com.evil.test/x", "https://user@ledger.example.com/x", "javascript:alert(1)"] {
        assert!(matches!(ai_export_step(base, &export("ready", Some(bad), None)), AiExportStep::Failed(_)), "{bad}");
    }
    assert!(matches!(ai_export_step(base, &export("ready", None, None)), AiExportStep::Failed(_)));
    assert_eq!(ai_export_step(base, &export("failed", None, Some("Out of space."))), AiExportStep::Failed("Out of space.".into()));
    assert!(matches!(ai_export_step(base, &export("failed", None, Some("  "))), AiExportStep::Failed(m) if m.contains("could not be made")));
    assert_eq!(ai_export_fallback_name("ai_pdf"), "transcript (for AI).pdf");
    assert_eq!(ai_export_fallback_name("ai_zip"), "transcript (for AI).zip");
}
