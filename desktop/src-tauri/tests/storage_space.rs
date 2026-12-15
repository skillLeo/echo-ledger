//! The person's storage on the desktop (contract 2.0.0-al): `GET /api/v1/storage`, Free up space, Restore audio, and a
//! full storage told apart from a failure in each of its forms.

mod common;

use serde_json::json;

use common::{MockServer, Reply, Router};
use desktop_lib::net::api::ApiClient;
use desktop_lib::storage::FreeUpRequest;

const TOKEN: &str = "7|eld_TOKEN_PLACEHOLDER";

fn client(server: &MockServer) -> ApiClient {
    common::init_tls();
    ApiClient::new(&server.base_url(), &[], Some(TOKEN.to_string())).expect("local client")
}

fn space() -> serde_json::Value {
    json!({"used_bytes": 1932735283u64, "total_bytes": 2147483648u64, "free_bytes": 214748365u64, "percent": 90.0,
        "level": "warning", "hours_left": 14.6, "bytes_per_hour": 14680064,
        "breakdown": {"audio": 1800000000u64, "screens": 100000000, "files": 20000000, "trash": 12735283},
        "plan": {"key": "free", "name": "Free", "storage_bytes": 2147483648u64},
        "bonus_bytes": 0, "addon_bytes": 0, "addons_allowed": false, "full_device_days": 7,
        "levels": {"notice": 80, "warning": 90, "urgent": 95, "full": 100}, "text": "1.8 GB of 2 GB used"})
}

#[tokio::test]
async fn the_storage_is_read_and_an_older_server_says_nothing() {
    let server = MockServer::start(Router::new().fixed("GET", "/api/v1/storage", Reply::json(200, json!({"data": space()}))));
    let got = client(&server).storage_space().await.unwrap().expect("the storage");
    assert_eq!((got.level.as_str(), got.total_bytes, got.full_device_days), ("warning", Some(2_147_483_648), 7));
    assert_eq!(server.requests()[0].header("authorization"), Some(format!("Bearer {TOKEN}").as_str()));

    let older = MockServer::start(Router::new().fixed("GET", "/api/v1/storage", Reply::json(404, json!({"code": "not_found", "message": "Not found."}))));
    assert_eq!(client(&older).storage_space().await.unwrap(), None);
}

#[tokio::test]
async fn free_up_sends_the_choices_and_reads_the_counts() {
    let answer = json!({"data": {"preview": true,
        "items": {"old_audio": {"count": 3, "bytes": 31457280, "frees_now": false, "permanent": false},
                  "large_imports": {"count": 1, "bytes": 26214400, "frees_now": false, "permanent": false},
                  "empty_trash": {"count": 2, "bytes": 8388608, "frees_now": true, "permanent": true}},
        "total": {"count": 6, "bytes": 66060288}}});
    let server = MockServer::start(Router::new().fixed("POST", "/api/v1/storage/free-up", Reply::json(200, answer)));
    let request = FreeUpRequest { preview: true, old_audio_days: Some(90), large_imports: true, large_min_mb: None, empty_trash: true };
    let got = client(&server).free_up(&request).await.unwrap();
    assert_eq!(got.total.bytes, 66_060_288);
    assert!(got.items.empty_trash.permanent && got.storage.is_none());
    let sent: serde_json::Value = serde_json::from_slice(&server.requests()[0].body).unwrap();
    assert_eq!(sent, json!({"preview": true, "old_audio_days": 90, "large_imports": true, "empty_trash": true}), "large_min_mb left out: the server's default");
    assert!(sent.get("large_min_mb").is_none());
}

#[tokio::test]
async fn every_request_says_this_app_s_version() {
    let server = MockServer::start(
        Router::new()
            .fixed("GET", "/api/v1/storage", Reply::json(200, json!({"data": space()})))
            .fixed("POST", "/api/v1/storage/free-up", Reply::json(200, json!({"data": {"preview": true}}))),
    );
    let api = client(&server);
    api.storage_space().await.unwrap();
    api.free_up(&FreeUpRequest::default()).await.unwrap();
    let requests = server.requests();
    assert_eq!(requests.len(), 2);
    for r in &requests {
        assert_eq!(r.header("x-app-version"), Some(env!("CARGO_PKG_VERSION")), "{} {}", r.method, r.path());
    }
}

#[tokio::test]
async fn audio_comes_back_from_the_trash_or_is_said_gone() {
    let server = MockServer::start(
        Router::new()
            .fixed("POST", "/api/sessions/s1/audio/restore", Reply::json(200, json!({"data": {"id": "s1", "audio_deleted_at": null}, "storage": space()})))
            .fixed("POST", "/api/sessions/s2/audio/restore", Reply::json(409, json!({"code": "audio_gone", "message": "The audio is gone."}))),
    );
    let api = client(&server);
    let (session, storage) = api.restore_audio("s1").await.unwrap();
    assert_eq!(session["id"], "s1");
    assert_eq!(storage.unwrap().level, "warning");
    let gone = api.restore_audio("s2").await.unwrap_err();
    assert_eq!(gone.to_string(), desktop_lib::error::AUDIO_GONE_TEXT);
}

#[tokio::test]
async fn every_form_of_a_full_storage_reads_as_full() {
    let body = |code: &str, limit: Option<&str>| {
        let mut b = json!({"message": "Storage full: new recordings can't be saved to your account. Free up space or get more storage.", "code": code,
            "used_bytes": 2147483648u64, "total_bytes": 2147483648u64, "level": "full", "full_device_days": 7});
        if let Some(limit) = limit {
            b["limit"] = json!(limit);
        }
        b
    };
    let server = MockServer::start(
        Router::new()
            .fixed("GET", "/api/v1/storage", Reply::json(507, body("storage_full", Some("storage_bytes"))))
            .fixed("POST", "/api/v1/storage/free-up", Reply::json(403, body("limit_reached", Some("storage_bytes"))))
            .fixed("POST", "/api/sessions/a/audio/restore", Reply::json(403, body("storage_limit_reached", None)))
            .fixed("POST", "/api/sessions/b/audio/restore", Reply::json(403, body("limit_reached", Some("monthly_minutes")))),
    );
    let api = client(&server);
    let e507 = api.storage_space().await.unwrap_err();
    // What the refusal said of the storage, for the upload that got it: the storage then and the plan's days.
    let refusal = desktop_lib::storage::take_refusal().expect("the refusal's storage");
    assert_eq!(refusal.full_device_days, Some(7));
    assert_eq!(refusal.snapshot.map(|s| (s.used_bytes, s.total_bytes)), Some((2_147_483_648, Some(2_147_483_648))));
    let e403 = api.free_up(&FreeUpRequest::default()).await.unwrap_err();
    let old = api.restore_audio("a").await.unwrap_err();
    let minutes = api.restore_audio("b").await.unwrap_err();
    assert!(e507.is_storage_full() && e403.is_storage_full() && old.is_storage_full());
    assert_eq!(e403.code(), Some("storage_full"), "403 limit_reached for storage_bytes is read as storage_full");
    assert!(!minutes.is_storage_full(), "another limit stays what it was");
    assert_eq!(minutes.code(), Some("limit_reached"));
}

#[tokio::test]
async fn the_storage_add_ons_are_read_with_the_upcoming_ones_and_an_older_server_says_nothing() {
    let addon = |id: u64, starts: &str, ends: &str| json!({"id": id, "name": "+5 GB", "bytes": 5368709120u64, "period": "month", "starts_at": starts, "ends_at": ends});
    let answer = json!({"data": {"allowed": true, "plan": {"key": "pro", "name": "Pro"},
        "packs": [{"id": 3, "name": "+5 GB", "bytes": 5368709120u64, "currency": "PKR", "price": 500, "yearly_price": null, "price_text": "Rs 500 a month", "yearly_price_text": null}],
        "active": [addon(7, "2026-12-15T10:00:00+00:00", "2027-01-15T10:00:00+00:00")],
        "upcoming": [addon(8, "2027-01-15T10:00:00+00:00", "2027-02-15T10:00:00+00:00")],
        "request": null, "buy_url": "https://x/app/settings/storage/more", "upgrade_url": "https://x/app/settings/plan/upgrade"}});
    let server = MockServer::start(Router::new().fixed("GET", "/api/v1/storage/addons", Reply::json(200, answer)));
    let got = client(&server).storage_addons().await.unwrap().expect("the add-ons");
    assert!(got.allowed);
    assert_eq!(got.active.iter().map(|a| a.id).collect::<Vec<_>>(), vec![Some(7)]);
    assert_eq!(got.upcoming.len(), 1);
    assert_eq!(got.upcoming[0].starts_at.as_deref(), Some("2027-01-15T10:00:00+00:00"));

    let older = MockServer::start(Router::new().fixed("GET", "/api/v1/storage/addons", Reply::json(404, json!({"code": "not_found", "message": "Not found."}))));
    assert_eq!(client(&older).storage_addons().await.unwrap(), None);
}
