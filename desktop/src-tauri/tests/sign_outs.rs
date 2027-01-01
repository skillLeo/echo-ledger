//! A sign-out told to the server (docs/API.md `POST /api/devices/sign-out`), against a scripted one: what is sent, when it
//! counts as told, and what waits for later.

mod common;

use serde_json::json;

use common::{Action, MockServer, Reply, Router};
use desktop_lib::net::keychain::{MemoryStore, TokenStore};
use desktop_lib::sign_outs::{self, Ending};

const PATH: &str = "/api/devices/sign-out";
const DAY: i64 = 24 * 60 * 60;

fn ending(server: &str, key: &str) -> Ending {
    Ending { server: server.into(), pins: Vec::new(), key: key.into(), at: 0 }
}

/// A computer that was signed in with each of `endings` and signed out again, the last one just now.
fn signed_out(endings: &[Ending]) -> MemoryStore {
    common::init_tls();
    let store = MemoryStore::default();
    for ending in endings {
        store.save(&ending.key).unwrap();
        store.sign_out(Some(ending.clone())).unwrap();
        assert_eq!(store.load().unwrap(), None, "signed out at once, whatever the server says");
    }
    store
}

/// Tells the servers what waits at `now`; whether something is left, and what.
async fn told(store: &MemoryStore, now: i64) -> (bool, Vec<String>) {
    let left = sign_outs::tell(store, sign_outs::waiting(store, None, now)).await;
    (left, sign_outs::waiting(store, None, now).into_iter().map(|e| e.key).collect())
}

#[tokio::test]
async fn the_server_hears_which_key_is_over_and_nothing_is_left() {
    let server = MockServer::start(Router::new().fixed("POST", PATH, Reply::empty(204)));
    let store = signed_out(&[ending(&server.base_url(), "7|eld_A")]);

    assert_eq!(told(&store, 1).await, (false, vec![]));
    let sent = server.requests();
    assert_eq!(sent.len(), 1);
    assert_eq!((sent[0].method.as_str(), sent[0].path(), sent[0].header("authorization")), ("POST", PATH, Some("Bearer 7|eld_A")));
    assert!(sent[0].body.is_empty(), "no id of a device goes: the server ends the key it came with");
    // Nothing waits: nothing is asked.
    assert_eq!(told(&store, 1).await, (false, vec![]));
    assert_eq!(server.requests().len(), 1);
}

#[tokio::test]
async fn a_sign_in_that_was_over_already_is_over() {
    let server = MockServer::start(Router::new().fixed("POST", PATH, Reply::json(401, json!({"code": "unauthenticated", "message": "Unauthenticated."}))));
    let store = signed_out(&[ending(&server.base_url(), "7|eld_A")]);
    assert_eq!(told(&store, 1).await, (false, vec![]));
}

#[tokio::test]
async fn every_other_answer_is_not_the_servers_word_and_it_is_told_later() {
    let elsewhere = MockServer::start(Router::new().fixed("POST", PATH, Reply::empty(204)).fixed("GET", PATH, Reply::empty(204)));
    let answers = [
        Reply::html(401, "<h1>Sign in to the network</h1>"),
        Reply::json(401, json!({"code": "otp_required"})),
        Reply::html(200, "<h1>Welcome to the hotel</h1>"),
        Reply::json(403, json!({"code": "forbidden"})),
        Reply::json(404, json!({"code": "not_found"})),
        Reply::json(405, json!({"code": "method_not_allowed"})),
        Reply::json(426, json!({"code": "app_outdated"})),
        Reply::json(429, json!({"code": "rate_limited"})),
        Reply::html(500, "error"),
        Reply::json(503, json!({"code": "maintenance"})),
        Reply::empty(307).header("Location", &format!("{}{PATH}", elsewhere.base_url())),
        Reply::empty(302).header("Location", &format!("{}{PATH}", elsewhere.base_url())),
    ];
    for answer in answers {
        let status = answer.status;
        let server = MockServer::start(Router::new().fixed("POST", PATH, answer));
        let store = signed_out(&[ending(&server.base_url(), "7|eld_A")]);
        assert_eq!(told(&store, 1).await, (true, vec!["7|eld_A".to_string()]), "{status}");
        assert_eq!(server.requests().len(), 1, "{status}: asked once, not again at once");
    }
    assert!(elsewhere.requests().is_empty(), "the key never goes to an address the server names");
}

#[tokio::test]
async fn without_internet_it_waits_and_each_server_gets_its_own_key() {
    let down = MockServer::start(Router::new().route("POST", PATH, |_, _| Action::Drop));
    let up = MockServer::start(Router::new().fixed("POST", PATH, Reply::empty(204)));
    let store = signed_out(&[ending(&down.base_url(), "7|eld_A"), ending(&up.base_url(), "8|eld_B"), ending(&up.base_url(), "9|eld_C")]);

    assert_eq!(told(&store, 1).await, (true, vec!["7|eld_A".to_string()]), "one that fails never stops the next");
    assert_eq!(up.requests().iter().map(|r| r.header("authorization").unwrap().to_string()).collect::<Vec<_>>(), ["Bearer 8|eld_B", "Bearer 9|eld_C"]);
    assert!(down.requests().iter().all(|r| r.header("authorization") == Some("Bearer 7|eld_A")));
}

#[tokio::test]
async fn a_sign_out_while_another_is_told_is_not_lost() {
    let store = std::sync::Arc::new(signed_out(&[]));
    let during = store.clone();
    let server = MockServer::start(Router::new().route("POST", PATH, move |request, _| {
        if request.header("authorization") == Some("Bearer 7|eld_A") {
            during.sign_out(Some(ending("http://127.0.0.1:9", "8|eld_B"))).unwrap();
        }
        Reply::empty(204).into()
    }));
    store.sign_out(Some(ending(&server.base_url(), "7|eld_A"))).unwrap();
    assert!(!sign_outs::tell(store.as_ref(), sign_outs::waiting(store.as_ref(), None, 1)).await);
    assert_eq!(sign_outs::waiting(store.as_ref(), None, 1).into_iter().map(|e| e.key).collect::<Vec<_>>(), ["8|eld_B"]);
}

#[tokio::test]
async fn the_sign_in_that_is_here_is_never_ended_and_an_old_one_is_let_go() {
    let store = signed_out(&[ending("https://ledger.example.test", "7|eld_A"), ending("https://ledger.example.test", "8|eld_B")]);
    // A crash between the two items of Windows leaves the token where it was: the person is still signed in with it.
    let waits = sign_outs::waiting(&store, Some("8|eld_B"), 1);
    assert_eq!(waits.iter().map(|e| e.key.as_str()).collect::<Vec<_>>(), ["7|eld_A"]);
    assert_eq!(sign_outs::waiting(&store, None, 90 * DAY - 1).len(), 1);
    assert!(sign_outs::waiting(&store, None, 90 * DAY).is_empty(), "the server has signed it out by itself");
    assert!(sign_outs::waiting(&store, None, 1).is_empty(), "and it is gone from the keychain");
}
