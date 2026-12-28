//! The names of the person whose file is open reach the second engine by themselves. A name that our user corrected after the
//! last call stands in the pack of the file, and in the next call both ears know it. Nobody else's names do: they go with the
//! file. The app gets the same list, for its own checks of the same lines. The server and the engines only pretend, and all names
//! are invented.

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
/// The pack is there.
const SOON: u64 = 300;
/// The line has settled.
const A_MOMENT: u64 = 1_500;
/// A server that takes so long is slower than a line: that one takes two and a half seconds.
const SLOW: u64 = 6_000;

/// The files of the server, by their id: their version, which grows with everything that is saved, and their names; and how long the
/// server takes for them.
#[derive(Default)]
struct Files {
    names: Mutex<std::collections::HashMap<String, (u64, Value)>>,
    takes_ms: AtomicU64,
}

impl Files {
    fn has(&self, file_id: &str, names: Value) {
        let mut files = self.names.lock().unwrap();
        let version = files.get(file_id).map_or(1, |(version, _)| version + 1);
        files.insert(file_id.into(), (version, names));
    }
}

async fn pack(Of(files): Of<Arc<Files>>, body: String) -> Response {
    let asked: Value = serde_json::from_str(&body).expect("JSON");
    let file_id = asked["file_id"].as_str().expect("a file");
    let names = files.names.lock().unwrap().get(file_id).cloned();
    sleep(Duration::from_millis(files.takes_ms.load(Ordering::SeqCst))).await;
    let Some((version, names)) = names else {
        return StatusCode::NOT_FOUND.into_response();
    };
    let user_id = if asked["call"] == "c-92" { "user-2" } else { "user-1" };
    json!({"pack": "1.2", "version": version, "workspace_id": "ws-1", "user_id": user_id, "file_id": file_id, "kind": "client",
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

/// Our user picks another person: the app says so, and has a new ticket for them.
async fn picks(app: &mut App, n: u64, file_id: &str) {
    app.command("file.pick", json!({"file_id": file_id})).await;
    app.renew(&with_file(n, file_id)).await;
}

/// What the relay told the app since the last time: the file, and the names in one line.
fn told(app: &mut App) -> Vec<(Option<String>, String)> {
    let names = std::mem::take(&mut app.names);
    names.into_iter().map(|(file_id, names)| (file_id, names.concat().join(", "))).collect()
}

fn of(file_id: &str, names: &str) -> (Option<String>, String) {
    (Some(file_id.into()), names.into())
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

/// The states of the names in the newest line, as it stands on the screen now. An older one may still be listened to again.
fn marks(app: &App) -> Vec<&str> {
    let lines = app.seen.iter().filter_map(|(_, message)| message.pointer("/data/line"));
    let newest = lines.max_by_key(|line| (line["n"].as_u64(), line["rev"].as_u64())).expect("a line");
    let facts = newest["facts"].as_array().expect("facts");
    let names = facts.iter().filter(|fact| fact["kind"] == "name");
    names.filter_map(|fact| fact["state"].as_str()).collect()
}

#[tokio::test]
async fn a_corrected_name_is_known_to_the_second_ear_in_the_next_call_and_a_wrong_one_gets_a_red_line() {
    let (relay, files) = world().await;
    files.has("p_1", zentrix());
    let mut app = App::with(&relay, CALL, with_file(1, "p_1")).await;
    app.pass(SOON).await;
    assert_eq!(told(&mut app), [of("p_1", "Zentrix")], "before the first line");
    assert_eq!(hears(&relay, &mut app, HEARD, SAID).await, ["Zentrix"]);
    assert_eq!(marks(&app), ["ask"], "two different names, and nobody guesses");
    // Both ears write it right: nothing is red.
    assert_eq!(hears(&relay, &mut app, SAID, SAID).await, ["Zentrix"]);
    assert!(!marks(&app).iter().any(|state| matches!(*state, "ask" | "checking")), "{:?}", marks(&app));
}

/// "Add this name" in the middle of a call: the server has it in the file, and the app asks for a new ticket, which says that the
/// relay's pack is older than that. The choice of the person is still the same one (`file_v`).
async fn adds(app: &mut App, files: &Files, n: u64, file_id: &str, names: Value) {
    files.has(file_id, names);
    app.renew(&CallClaims { pack_v: Some(2), file_v: Some(1), ..with_file(n, file_id) }).await;
    app.pass(SOON).await;
}

/// What the app has of a line now: its words, its facts and how sure it is. Its number (`rev`) also grows when the wait for a
/// translation ends, which this server never sends.
fn words(app: &App, id: &str) -> Value {
    let lines = app.seen.iter().filter_map(|(_, message)| message.pointer("/data/line"));
    let line = lines.rev().find(|line| line["id"] == id).expect("the line");
    json!([line["heard"], line["shown"], line["facts"], line["state"], line["ears"]])
}

#[tokio::test]
async fn a_name_that_our_user_adds_in_the_call_is_known_from_the_next_line_on() {
    let (relay, files) = world().await;
    files.has("p_1", json!([]));
    let mut app = App::with(&relay, CALL, with_file(1, "p_1")).await;
    app.pass(SOON).await;
    told(&mut app);
    // On no list it is a word like any other: no engine listens for it, and nothing in the line says that it is a name.
    assert_eq!(hears(&relay, &mut app, SAID, SAID).await, Vec::<String>::new());
    assert_eq!(marks(&app), Vec::<&str>::new());
    let id = app.now_shown()["id"].as_str().expect("an id").to_owned();
    let before = words(&app, &id);

    adds(&mut app, &files, 2, "p_1", zentrix()).await;
    assert_eq!(told(&mut app), [of("p_1", "Zentrix")]);
    assert_eq!(hears(&relay, &mut app, SAID, SAID).await, ["Zentrix"]);
    assert_eq!(marks(&app), ["clear"], "the known name looks like a checked fact");
    assert_eq!(words(&app, &id), before, "the line from before stays as it was heard");
}

#[tokio::test]
async fn a_name_that_was_heard_wrong_and_is_added_right_is_never_wrong_again_without_a_mark() {
    let (relay, files) = world().await;
    files.has("p_1", json!([]));
    let mut app = App::with(&relay, CALL, with_file(1, "p_1")).await;
    app.pass(SOON).await;
    // Both ears hear it wrong, and nobody can know: this is what "Add this name" is for.
    assert_eq!(hears(&relay, &mut app, HEARD, HEARD).await, Vec::<String>::new());
    assert_eq!(marks(&app), Vec::<&str>::new());
    let id = app.now_shown()["id"].as_str().expect("an id").to_owned();
    let before = words(&app, &id);

    adds(&mut app, &files, 2, "p_1", zentrix()).await;
    assert_eq!(hears(&relay, &mut app, HEARD, SAID).await, ["Zentrix"]);
    assert_eq!(marks(&app), ["ask"], "the first ear still hears it wrong: both readings and one question");
    assert_eq!(hears(&relay, &mut app, SAID, SAID).await, ["Zentrix"]);
    assert_eq!(marks(&app), ["clear"]);
    assert_eq!(words(&app, &id), before, "no list corrects a line backwards");
}

#[tokio::test]
async fn a_name_that_one_person_adds_reaches_nobody_else_on_the_same_server() {
    let (relay, files) = world().await;
    files.has("p_1", json!([]));
    files.has("p_2", json!([]));
    let mut mine = App::with(&relay, CALL, with_file(1, "p_1")).await;
    let other = CallClaims { sub: "user-2".into(), ..claims(RIGHTS, "c-92", "user-2") };
    let of_two = CallClaims { n: 1, file_id: Some("p_2".into()), file_v: Some(1), ..other };
    let mut theirs = App::with(&relay, "c-92", of_two).await;
    theirs.pass(SOON).await;
    // The other person says the word before it is added, and after it.
    assert_eq!(hears(&relay, &mut theirs, SAID, SAID).await, Vec::<String>::new());
    adds(&mut mine, &files, 2, "p_1", zentrix()).await;
    assert_eq!(told(&mut mine).last(), Some(&of("p_1", "Zentrix")));
    assert!(told(&mut theirs).iter().all(|(_, names)| names.is_empty()));
    assert_eq!(hears(&relay, &mut theirs, SAID, SAID).await, Vec::<String>::new());
    assert_eq!(marks(&theirs), Vec::<&str>::new());
}

#[tokio::test]
async fn every_name_goes_in_each_of_its_alphabets_and_one_that_is_broken_stops_no_other() {
    let (relay, files) = world().await;
    let names = json!([{"id": "n-c1", "kind": "person", "contact": true, "en": "Yusuf", "ar": "يوسف", "ur": "یوسف"},
        "secretword", {"kind": "person", "en": "Nobody"}, {"id": "n-k2", "kind": "product"}, {"id": "n-k3", "kind": "product", "en": 5}, {"id": "n-k4", "kind": "product", "en": "Studio 54"},
        {"id": "n-k5", "kind": "product", "en": "five thousand"}, {"id": "n-k1", "en": "Zentrix"}]);
    files.has("p_1", names);
    let mut app = App::with(&relay, CALL, with_file(1, "p_1")).await;
    app.pass(SOON).await;
    assert_eq!(told(&mut app), [of("p_1", "Yusuf, يوسف, یوسف, Zentrix")]);
    for (text, lang, names) in [("Where was he yesterday", "en", ["Yusuf", "Zentrix"]), ("وين كان أمس", "ar", ["يوسف", "Zentrix"]), ("وہ کل کہاں تھے", "ur", ["یوسف", "Zentrix"])] {
        relay.stage.does("mai-2.5", says(300, "5000"));
        app.line(text, lang, "").await;
        app.pass(A_MOMENT).await;
        assert_eq!(relay.stage.asked().last().expect("an engine").names, names, "{lang}");
    }
    assert_eq!(told(&mut app), []);
}

#[tokio::test]
async fn a_pack_that_comes_late_holds_no_line_and_the_next_one_knows_the_name() {
    let (relay, files) = world().await;
    files.has("p_1", zentrix());
    files.takes_ms.store(SLOW, Ordering::SeqCst);
    let mut app = App::with(&relay, CALL, with_file(1, "p_1")).await;
    assert_eq!(hears(&relay, &mut app, SAID, SAID).await, Vec::<String>::new());
    assert_eq!(app.now_shown()["ears"], 2, "the line has settled as always");
    assert_eq!(told(&mut app), []);
    app.pass(SLOW).await;
    assert_eq!(told(&mut app), [of("p_1", "Zentrix")]);
    assert_eq!(hears(&relay, &mut app, SAID, SAID).await, ["Zentrix"]);
    assert_eq!(told(&mut app), [], "once");
}

#[tokio::test]
async fn the_names_of_one_person_are_never_told_in_the_call_of_another() {
    let (relay, files) = world().await;
    files.has("p_1", zentrix());
    files.has("p_2", json!([{"id": "n-k9", "kind": "product", "en": "Orbitalis"}]));
    let mut app = App::with(&relay, CALL, with_file(1, "p_1")).await;
    app.pass(SOON).await;
    assert_eq!(hears(&relay, &mut app, SAID, SAID).await, ["Zentrix"]);
    assert_eq!(told(&mut app), [of("p_1", "Zentrix")]);
    // Our user picks another person. Their pack takes a while: until then nobody has names, least of all the old ones.
    files.takes_ms.store(SLOW, Ordering::SeqCst);
    picks(&mut app, 2, "p_2").await;
    app.pass(SOON).await;
    assert_eq!(told(&mut app), [(None, String::new())], "they go at once");
    assert_eq!(hears(&relay, &mut app, SAID, SAID).await, Vec::<String>::new());
    app.pass(SLOW).await;
    assert_eq!(told(&mut app), [of("p_2", "Orbitalis")]);
    assert_eq!(hears(&relay, &mut app, SAID, SAID).await, ["Orbitalis"]);
    // Three times in a row, while the packs are on their way: what comes for the one before is nobody's.
    for (n, file_id) in [(3, "p_1"), (4, "p_2"), (5, "p_1")] {
        picks(&mut app, n, file_id).await;
        app.pass(SOON).await;
    }
    app.pass(2 * SLOW).await;
    assert_eq!(told(&mut app), [(None, String::new()), of("p_1", "Zentrix")]);
    assert_eq!(hears(&relay, &mut app, SAID, SAID).await, ["Zentrix"]);
    // The file is taken away in the middle of the call.
    relay.calls.take_file(CALL, 5);
    app.pass(SOON).await;
    assert_eq!(told(&mut app), [(None, String::new())]);
    assert_eq!(hears(&relay, &mut app, SAID, SAID).await, Vec::<String>::new());
}

#[tokio::test]
async fn a_new_connection_gets_the_list_again_and_a_relay_that_knows_nothing_of_the_call_too() {
    let (relay, files) = world().await;
    files.has("p_1", zentrix());
    let mut app = App::with(&relay, CALL, with_file(1, "p_1")).await;
    app.pass(SOON).await;
    assert_eq!(told(&mut app), [of("p_1", "Zentrix")]);
    let (other, files) = world().await;
    files.has("p_1", zentrix());
    // A relay takes a new connection of the same call only after a second.
    app.pass(1_100).await;
    for relay in [&relay, &other] {
        app.moves_without_a_deal(relay, &with_file(1, "p_1")).await;
        app.pass(SOON).await;
        assert_eq!(told(&mut app), [of("p_1", "Zentrix")]);
    }
    // Between two connections the name was taken back, and nobody else is named in the file: the app may not keep it.
    let (third, files) = world().await;
    files.has("p_1", json!([]));
    app.moves_without_a_deal(&third, &with_file(1, "p_1")).await;
    app.pass(SOON).await;
    assert_eq!(told(&mut app), [of("p_1", "")]);
    // And the server gives this file no more.
    let (fourth, _) = world().await;
    app.moves_without_a_deal(&fourth, &with_file(1, "p_1")).await;
    app.pass(SOON).await;
    assert_eq!(told(&mut app), [(None, String::new())]);
}

/// The app keeps its list until this one comes, and a word before that would take it away for nothing.
#[tokio::test]
async fn while_the_pack_is_on_its_way_a_new_connection_hears_nothing_of_names() {
    let (relay, files) = world().await;
    files.has("p_1", zentrix());
    files.takes_ms.store(SLOW, Ordering::SeqCst);
    let mut app = App::with(&relay, CALL, with_file(1, "p_1")).await;
    app.pass(2_000).await;
    assert_eq!(told(&mut app), []);
    app.pass(SLOW).await;
    assert_eq!(told(&mut app), [of("p_1", "Zentrix")]);
}

#[tokio::test]
async fn a_ticket_without_the_checks_brings_no_names_and_all_is_as_before() {
    let (relay, files) = world().await;
    files.has("p_1", zentrix());
    let claims = CallClaims { file_id: Some("p_1".into()), file_v: Some(1), ..claims(&["ear2"], CALL, "user-1") };
    let mut app = App::with(&relay, CALL, claims).await;
    app.pass(SOON).await;
    assert_eq!(hears(&relay, &mut app, HEARD, SAID).await, Vec::<String>::new());
    assert_eq!((told(&mut app), marks(&app)), (vec![], vec![]));
    // The app's own names count as before, and it hears nothing of them: not when it says them, and not when the file goes.
    let own = json!({"names": [{"id": "p1", "kind": "person", "forms": ["Faisal"]}]});
    app.send(&json!({"type": "names", "call": RECORD, "at_ms": 1, "data": own})).await;
    assert_eq!(hears(&relay, &mut app, SAID, SAID).await, ["Faisal"]);
    relay.calls.take_file(CALL, 1);
    app.pass(SOON).await;
    assert_eq!(told(&mut app), []);
}

/// The right goes in the middle of the call: the names go with everything else that was known of the file, also those of a pack
/// that is still on its way. With the right they come again.
#[tokio::test]
async fn when_the_right_to_the_checks_goes_in_a_call_the_names_of_the_file_go_too() {
    let without = |n| CallClaims { file_id: Some("p_1".into()), file_v: Some(1), n, ..claims(&["ear2"], CALL, "user-1") };
    let again = |n| CallClaims { file_v: Some(1), ..with_file(n, "p_1") };
    let (relay, files) = world().await;
    files.has("p_1", zentrix());
    let mut app = App::with(&relay, CALL, with_file(1, "p_1")).await;
    app.pass(SOON).await;
    assert_eq!(hears(&relay, &mut app, HEARD, SAID).await, ["Zentrix"]);
    assert_eq!(told(&mut app), [of("p_1", "Zentrix")]);

    app.renew(&without(2)).await;
    app.pass(SOON).await;
    assert_eq!(hears(&relay, &mut app, HEARD, SAID).await, [""; 0]);
    assert_eq!(told(&mut app), [(None, String::new())]);

    app.renew(&again(3)).await;
    app.pass(SOON).await;
    assert_eq!(hears(&relay, &mut app, HEARD, SAID).await, ["Zentrix"]);
    assert_eq!(told(&mut app), [of("p_1", "Zentrix")]);

    let (relay, files) = world().await;
    files.has("p_1", zentrix());
    files.takes_ms.store(200, Ordering::SeqCst);
    let mut app = App::with(&relay, CALL, with_file(1, "p_1")).await;
    app.pass(50).await;
    app.renew(&without(2)).await;
    app.pass(SOON).await;
    assert_eq!(hears(&relay, &mut app, HEARD, SAID).await, [""; 0]);
    assert_eq!(told(&mut app), []);
}

#[tokio::test]
async fn the_names_of_the_app_and_of_the_file_count_together_each_once() {
    let (relay, files) = world().await;
    files.has("p_1", json!([{"id": "n-c1", "kind": "person", "en": "FAISAL", "ar": "فيصل"}, {"id": "n-k1", "kind": "product", "en": "Zentrix"}]));
    let mut app = App::with(&relay, CALL, with_file(1, "p_1")).await;
    let own = json!({"names": [{"id": "p1", "kind": "person", "forms": ["Faisal"]}, {"id": "p2", "kind": "product", "forms": ["Room 7"]}]});
    app.send(&json!({"type": "names", "call": RECORD, "at_ms": 1, "data": own})).await;
    app.pass(SOON).await;
    assert_eq!(told(&mut app).last(), Some(&of("p_1", "Faisal, فيصل, Zentrix")));
    assert_eq!(hears(&relay, &mut app, SAID, SAID).await, ["Faisal", "Zentrix"]);
    // The app takes its own away: those of the file stay.
    app.send(&json!({"type": "names", "call": RECORD, "at_ms": 2, "data": {"names": []}})).await;
    app.pass(SOON).await;
    assert_eq!(told(&mut app), [of("p_1", "FAISAL, فيصل, Zentrix")]);
}

#[tokio::test]
async fn a_call_without_a_file_or_without_names_is_as_before() {
    let (relay, files) = world().await;
    for (call, names) in [("c-81", Some(json!([]))), ("c-82", None)] {
        if let Some(names) = &names {
            files.has("p_1", names.clone());
        }
        let claims = CallClaims {
            file_id: names.is_some().then(|| "p_1".into()),
            file_v: names.is_some().then_some(1),
            ..claims(RIGHTS, call, "user-1")
        };
        let mut app = App::with(&relay, call, claims).await;
        app.pass(SOON).await;
        assert_eq!(hears(&relay, &mut app, HEARD, SAID).await, Vec::<String>::new());
        let none = names.map(|_| of("p_1", ""));
        assert_eq!((told(&mut app), marks(&app)), (none.into_iter().collect(), vec![]));
    }
}
