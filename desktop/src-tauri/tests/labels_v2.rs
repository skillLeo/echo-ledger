//! Labels v2 (docs/API.md "Labels v2", contract 2.0.0-ce, flag labels_v2) against an in-process HTTP server: a label's
//! icon on create and edit, Undo after a delete, and the default labels; and how an older server that lacks a route is
//! told apart from a real refusal. The checks made before anything is sent are unit tests in `commands/tests.rs`.

mod common;

use serde_json::json;

use common::{MockServer, Reply, Router};
use desktop_lib::net::api::ApiClient;

const TOKEN: &str = "7|eld_TOKEN_PLACEHOLDER";

fn client(server: &MockServer) -> ApiClient {
    common::init_tls();
    ApiClient::new(&server.base_url(), &[], Some(TOKEN.to_string())).expect("local client")
}

fn list(key: &str, name: &str, icon: Option<&str>) -> serde_json::Value {
    json!({"key": key, "name": name, "color": "#9159d6", "position": 3, "count": 12, "icon": icon})
}

#[tokio::test]
async fn a_new_label_takes_its_icon_and_an_older_app_s_call_stays_as_it_was() {
    let server = MockServer::start(Router::new().fixed("POST", "/api/lists", Reply::json(201, json!({"data": list("follow up", "Follow up", Some("arrow-back-up"))}))));
    let api = client(&server);

    let made = api.create_list("Follow up", Some("#9159d6"), Some("arrow-back-up")).await.unwrap();
    assert_eq!(made.data.icon.as_deref(), Some("arrow-back-up"));
    assert_eq!(server.requests()[0].json(), json!({"name": "Follow up", "color": "#9159d6", "icon": "arrow-back-up"}));

    api.create_list("Clients", None, None).await.unwrap();
    assert_eq!(server.requests()[1].json(), json!({"name": "Clients", "color": null}), "no icon key without one");
}

#[tokio::test]
async fn an_edit_sends_the_icon_or_null_for_the_dot() {
    let server = MockServer::start(Router::new().fixed("PATCH", "/api/lists/follow%20up", Reply::json(200, json!({"data": list("follow up", "Follow up", None)}))));
    let saved = client(&server).update_list("follow up", &json!({"icon": null})).await.unwrap();
    assert_eq!(saved.data.icon, None);
    assert_eq!(server.requests()[0].json(), json!({"icon": null}));
    assert_eq!(server.requests()[0].method, "PATCH");
}

#[tokio::test]
async fn a_delete_says_until_when_it_can_be_undone_and_undo_brings_it_back() {
    let server = MockServer::start(
        Router::new()
            .fixed("DELETE", "/api/lists/pending", Reply::json(200, json!({"key": "pending", "changed": 12, "restore_until": "2026-12-25T10:01:00Z"})))
            .fixed("POST", "/api/lists/pending/restore", Reply::json(200, json!({"data": list("pending", "Pending", Some("clock-hour-4")), "changed": 12}))),
    );
    let api = client(&server);

    let gone = api.delete_list("pending").await.unwrap();
    assert_eq!((gone.changed, gone.restore_until.as_deref()), (12, Some("2026-12-25T10:01:00Z")));
    let back = api.restore_list("pending").await.unwrap();
    assert_eq!((back.data.name.as_str(), back.changed), ("Pending", 12));
    assert_eq!(server.requests()[1].method, "POST");
    assert_eq!(server.requests()[1].path(), "/api/lists/pending/restore");
}

#[tokio::test]
async fn an_older_server_s_delete_has_no_undo_time() {
    let server = MockServer::start(Router::new().fixed("DELETE", "/api/lists/pending", Reply::json(200, json!({"key": "pending", "changed": 2}))));
    assert_eq!(client(&server).delete_list("pending").await.unwrap().restore_until, None);
}

#[tokio::test]
async fn undo_after_the_minute_or_over_a_new_label_is_a_refusal_not_an_older_server() {
    let late = MockServer::start(Router::new().fixed("POST", "/api/lists/pending/restore", Reply::json(410, json!({"message": "It can't be brought back any more.", "code": "restore_expired"}))));
    let err = client(&late).restore_list("pending").await.unwrap_err();
    assert!(!err.is_missing_route());
    assert_eq!(err.code(), Some("restore_expired"));

    let taken = MockServer::start(Router::new().fixed("POST", "/api/lists/pending/restore", Reply::json(409, json!({"message": "You already have a list called Pending.", "code": "list_exists"}))));
    assert_eq!(client(&taken).restore_list("pending").await.unwrap_err().code(), Some("list_exists"));

    let old = MockServer::start(Router::new().fixed("POST", "/api/lists/pending/restore", Reply::json(404, json!({"message": "Not found.", "code": "not_found"}))));
    assert!(client(&old).restore_list("pending").await.unwrap_err().is_missing_route());
}

#[tokio::test]
async fn the_defaults_come_back_as_the_whole_row_with_the_keys_added() {
    let server = MockServer::start(Router::new().fixed(
        "POST",
        "/api/lists/defaults",
        Reply::json(200, json!({"data": [list("clients", "Clients", None), list("pending", "Pending", Some("clock-hour-4"))], "added": ["pending"]})),
    ));
    let answer = client(&server).add_default_lists().await.unwrap();
    assert_eq!(answer.data.len(), 2);
    assert_eq!(answer.added, vec!["pending".to_string()]);
    assert_eq!(server.requests()[0].method, "POST");

    let off = MockServer::start(Router::new().fixed("POST", "/api/lists/defaults", Reply::json(404, json!({"message": "Not found.", "code": "not_found"}))));
    assert!(client(&off).add_default_lists().await.unwrap_err().is_missing_route());
}
