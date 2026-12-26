//! The names of the person whose file is open reach the second engine by themselves. A name that our user corrected after the
//! last call stands in the pack of the file, and in the next call both ears know it. Nobody else's names do: they go with the
//! file. The server and the engines only pretend, and all names are invented.

mod common;
mod stage;

use std::sync::atomic::{AtomicU64, Ordering};
use std::sync::{Arc, Mutex};
use std::time::Duration;

use assist_relay::checks::look::{CostLine, Costs};
use assist_relay::checks::run::Kit;
use assist_relay::config::Secret;
use assist_relay::hearing::Calls;
use assist_relay::hearing::ticket::CallClaims;
use assist_relay::internal::InternalApi;
use axum::extract::State as Of;
use axum::http::StatusCode;
use axum::response::{IntoResponse, Response};
use axum::routing::post;
use common::SECRET;
use serde_json::{Value, json};
use stage::{App, CALL, RECORD, Relay, claims, relay_made, says};
use tokio::time::sleep;

const RIGHTS: &[&str] = &["ear2", "checks"];
const HEARD: &str = "We work with Centrics on this.";
const SAID: &str = "We work with Zentrix on this.";
/// The pack is there, or the line has settled.
const A_MOMENT: u64 = 1_500;

/// The files of the server, by their id: their names, and how long the server takes for them.
#[derive(Default)]
struct Files {
    names: Mutex<std::collections::HashMap<String, Value>>,
    takes_ms: AtomicU64,
}

impl Files {
    fn has(&self, file_id: &str, names: Value) {
        self.names.lock().unwrap().insert(file_id.into(), names);
    }
}

async fn pack(Of(files): Of<Arc<Files>>, body: String) -> Response {
    let asked: Value = serde_json::from_str(&body).expect("JSON");
    let file_id = asked["file_id"].as_str().expect("a file");
    let names = files.names.lock().unwrap().get(file_id).cloned();
    sleep(Duration::from_millis(files.takes_ms.load(Ordering::SeqCst))).await;
    let Some(names) = names else {
        return StatusCode::NOT_FOUND.into_response();
    };
    json!({"pack": "1.2", "version": 1, "workspace_id": "ws-1", "user_id": "user-1", "file_id": file_id, "kind": "client",
           "money": {}, "topics": [], "names": names, "private": {"rules": []}})
    .to_string()
    .into_response()
}

#[derive(Debug)]
struct NoBills;

impl Costs for NoBills {
    fn wrote(&self, _: &CostLine) {}
}

async fn world() -> (Relay, Arc<Files>) {
    let files = Arc::new(Files::default());
    let router = axum::Router::new()
        .route("/api/internal/madad/calls/pack", post(pack))
        .with_state(files.clone());
    let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
    let base = format!("http://{}", listener.local_addr().unwrap());
    tokio::spawn(async move { axum::serve(listener, router).await.unwrap() });
    let relay = relay_made(
        |_| {},
        |config, ears| {
            let kit = Arc::new(Kit::at(&base, config.clone(), Arc::new(NoBills)));
            let api = Arc::new(InternalApi::new(&base, vec![Secret::new(SECRET)]).unwrap());
            let calls = Calls::with_checks(config, "echoledger", ears, kit);
            calls.fetch_packs(api);
            calls
        },
    );
    relay.keys(&["azure_mai"]);
    (relay, files)
}

fn with_file(n: u64, file_id: &str) -> CallClaims {
    CallClaims {
        n,
        file_id: Some(file_id.into()),
        file_v: Some(n),
        ..claims(RIGHTS, CALL, "user-1")
    }
}

fn zentrix() -> Value {
    json!([{"id": "n-k1", "kind": "product", "en": "Zentrix"}])
}

/// Ear 1 writes `one`, and the second engine `two`. Gives what the second engine was told to listen for.
async fn hears(relay: &Relay, app: &mut App, one: &str, two: &'static str) -> Vec<String> {
    relay.stage.does("mai-2.5", says(300, two));
    let before = relay.stage.asked().len();
    app.line(one, "en", "").await;
    app.pass(A_MOMENT).await;
    let asked = relay.stage.asked();
    assert_eq!(asked.len(), before + 1, "one engine, one time");
    asked[before].names.clone()
}

/// The states of the names in the line that stands on the screen now.
fn marks(app: &App) -> Vec<&str> {
    let facts = app.now_shown()["facts"].as_array().expect("facts");
    let names = facts.iter().filter(|fact| fact["kind"] == "name");
    names.filter_map(|fact| fact["state"].as_str()).collect()
}

#[tokio::test]
async fn a_corrected_name_is_known_to_the_second_ear_in_the_next_call_and_a_wrong_one_gets_a_red_line() {
    let (relay, files) = world().await;
    files.has("p_1", zentrix());
    let mut app = App::with(&relay, CALL, with_file(1, "p_1")).await;
    app.pass(A_MOMENT).await;
    assert_eq!(hears(&relay, &mut app, HEARD, SAID).await, ["Zentrix"]);
    assert_eq!(marks(&app), ["ask"], "two different names, and nobody guesses");
    // Both ears write it right: nothing is red.
    assert_eq!(hears(&relay, &mut app, SAID, SAID).await, ["Zentrix"]);
    assert!(!marks(&app).iter().any(|state| matches!(*state, "ask" | "checking")), "{:?}", marks(&app));
}

#[tokio::test]
async fn every_name_goes_in_each_of_its_alphabets_and_one_that_is_broken_stops_no_other() {
    let (relay, files) = world().await;
    let names = json!([{"id": "n-c1", "kind": "person", "contact": true, "en": "Yusuf", "ar": "يوسف", "ur": "یوسف"},
        "secretword", {"kind": "person", "en": "Nobody"}, {"id": "n-k2", "kind": "product"}, {"id": "n-k3", "kind": "product", "en": 5}, {"id": "n-k1", "en": "Zentrix"}]);
    files.has("p_1", names);
    let mut app = App::with(&relay, CALL, with_file(1, "p_1")).await;
    app.pass(A_MOMENT).await;
    for (text, lang, told) in [("Where was he yesterday", "en", ["Yusuf", "Zentrix"]), ("وين كان أمس", "ar", ["يوسف", "Zentrix"]), ("وہ کل کہاں تھے", "ur", ["یوسف", "Zentrix"])] {
        relay.stage.does("mai-2.5", says(300, "5000"));
        app.line(text, lang, "").await;
        app.pass(A_MOMENT).await;
        assert_eq!(relay.stage.asked().last().expect("an engine").names, told, "{lang}");
    }
}

#[tokio::test]
async fn a_pack_that_comes_late_holds_no_line_and_the_next_one_knows_the_name() {
    let (relay, files) = world().await;
    files.has("p_1", zentrix());
    files.takes_ms.store(2_500, Ordering::SeqCst);
    let mut app = App::with(&relay, CALL, with_file(1, "p_1")).await;
    assert_eq!(hears(&relay, &mut app, SAID, SAID).await, Vec::<String>::new());
    assert_eq!(app.now_shown()["ears"], 2, "the line has settled as always");
    app.pass(2_500).await;
    assert_eq!(hears(&relay, &mut app, SAID, SAID).await, ["Zentrix"]);
}

#[tokio::test]
async fn the_names_of_one_person_are_never_told_in_the_call_of_another() {
    let (relay, files) = world().await;
    files.has("p_1", zentrix());
    files.has("p_2", json!([{"id": "n-k9", "kind": "product", "en": "Orbitalis"}]));
    let mut app = App::with(&relay, CALL, with_file(1, "p_1")).await;
    app.pass(A_MOMENT).await;
    assert_eq!(hears(&relay, &mut app, SAID, SAID).await, ["Zentrix"]);
    // Our user picks another person. Their pack takes a while: until then nobody has names, least of all the old ones.
    files.takes_ms.store(2_500, Ordering::SeqCst);
    app.renew(&with_file(2, "p_2")).await;
    assert_eq!(hears(&relay, &mut app, SAID, SAID).await, Vec::<String>::new());
    app.pass(2_500).await;
    assert_eq!(hears(&relay, &mut app, SAID, SAID).await, ["Orbitalis"]);
    // And back again, before the pack is there: what was on its way for the other one is nobody's.
    app.renew(&with_file(3, "p_1")).await;
    app.renew(&with_file(4, "p_2")).await;
    app.renew(&with_file(5, "p_1")).await;
    app.pass(4_000).await;
    assert_eq!(hears(&relay, &mut app, SAID, SAID).await, ["Zentrix"]);
    // The file is taken away in the middle of the call.
    relay.calls.take_file(CALL, 5);
    app.pass(200).await;
    assert_eq!(hears(&relay, &mut app, SAID, SAID).await, Vec::<String>::new());
}

#[tokio::test]
async fn what_the_app_says_itself_counts_and_a_call_without_a_file_or_without_names_is_as_before() {
    let (relay, files) = world().await;
    files.has("p_1", zentrix());
    let mut app = App::with(&relay, CALL, with_file(1, "p_1")).await;
    let own = json!({"names": [{"id": "p1", "kind": "person", "forms": ["Faisal"]}]});
    app.send(&json!({"type": "names", "call": RECORD, "at_ms": 1, "data": own})).await;
    app.pass(A_MOMENT).await;
    assert_eq!(hears(&relay, &mut app, SAID, SAID).await, ["Faisal"], "the pack came after it");

    for (call, names) in [("c-81", Some(json!([]))), ("c-82", None)] {
        if let Some(names) = &names {
            files.has("p_0", names.clone());
        }
        let claims = CallClaims {
            file_id: names.is_some().then(|| "p_0".into()),
            file_v: names.is_some().then_some(1),
            ..claims(RIGHTS, call, "user-1")
        };
        let mut app = App::with(&relay, call, claims).await;
        app.pass(A_MOMENT).await;
        assert_eq!(hears(&relay, &mut app, HEARD, SAID).await, Vec::<String>::new());
        assert_eq!(marks(&app), Vec::<&str>::new());
    }
}
