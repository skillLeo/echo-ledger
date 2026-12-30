//! "Agreed in the call" from end to end: the app with its real record sends lines and sound, the relay hears them a second time,
//! the checks say what a price is for, a yes after the reading makes the deal, and the server gets it. The engines, the model and
//! the server only pretend. The rules of a yes, and apps that lie, have their own tests beside the code. All words are invented.

mod common;
mod stage;

use std::sync::atomic::{AtomicBool, AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};
use std::time::Duration;

use assist_relay::checks::look::{CostLine, Costs, MODEL};
use assist_relay::checks::run::Kit;
use assist_relay::config::{RelayConfig, Secret};
use assist_relay::hearing::marks::{Rule, WordMarks};
use assist_relay::hearing::Calls;
use assist_relay::hearing::ticket::CallClaims;
use assist_relay::internal::InternalApi;
use axum::extract::State as Of;
use axum::http::StatusCode;
use axum::response::{IntoResponse, Response};
use axum::routing::post;
use common::SECRET;
use madad_core::word_marks::{Ear, Lang, Line, Mark, Reading, Word};
use madad_engines::EngineError;
use madad_record::Out;
use madad_sound::Side;
use serde_json::{Value, json};
use stage::{App, CALL, Does, Relay, Says, claims, fails, relay_made, says};
use tokio::time::Instant;

const OFFER: &str = "The website is 5,000 riyals.";
const LESS: &str = "The website is 4,500 riyals.";
const HOSTING: &str = "The hosting is 300 riyals.";
const YES: &str = "Yes, that works.";
const RIGHTS: &[&str] = &["ear2", "checks", "agreed"];
/// Everything that was said is with the relay, and its answer is back.
const A_MOMENT: u64 = 1_500;

// ---- the model and the server

#[derive(Default)]
struct Server {
    saved: Mutex<Vec<Value>>,
    /// So many times it fails first.
    faults: AtomicUsize,
    /// Every try, also those that failed.
    tries: AtomicUsize,
    /// In the file stands a promise that is late.
    is_owed: AtomicBool,
}

impl Server {
    fn saved(&self) -> Vec<Value> {
        self.saved.lock().unwrap().clone()
    }
}

/// Whether one was left. Two at the same moment never take the same one.
fn one_less(left: &AtomicUsize) -> bool {
    let mut now = left.load(Ordering::SeqCst);
    while now > 0 {
        match left.compare_exchange(now, now - 1, Ordering::SeqCst, Ordering::SeqCst) {
            Ok(_) => return true,
            Err(other) => now = other,
        }
    }
    false
}

async fn save(Of(server): Of<Arc<Server>>, body: String) -> Response {
    server.tries.fetch_add(1, Ordering::SeqCst);
    if one_less(&server.faults) {
        return StatusCode::BAD_GATEWAY.into_response();
    }
    let body = serde_json::from_str(&body).expect("JSON");
    server.saved.lock().unwrap().push(body);
    json!({"saved": true, "agreement": "01J", "version": 1})
        .to_string()
        .into_response()
}

/// The file of an invented supplier. Nothing is agreed in it.
async fn pack() -> String {
    json!({"pack": "1.0", "version": 1, "workspace_id": "ws-1", "user_id": "user-1", "file_id": "p_1", "kind": "supplier",
           "money": {"bare": "SAR", "riyal": "SAR", "dollar": "USD"}, "names": [], "private": {"rules": []},
           "topics": [{"id": "t-website", "kind": "price", "names": {"en": "Website", "ar": "الموقع", "ur": "ویب سائٹ"}, "words": {"en": ["website"]}},
                      {"id": "t-hosting", "kind": "price", "names": {"en": "Hosting", "ar": "الاستضافة", "ur": "ہوسٹنگ"}, "words": {"en": ["hosting"]}}]})
    .to_string()
}

/// The same file, and what was promised in it before the call.
async fn file(Of(server): Of<Arc<Server>>) -> String {
    let file = pack().await;
    if !server.is_owed.load(Ordering::SeqCst) {
        return file;
    }
    let mut file: Value = serde_json::from_str(&file).expect("JSON");
    let names = json!({"en": "Logo payment", "ar": "دفعة الشعار", "ur": "لوگو کی ادائیگی"});
    file["topics"].as_array_mut().expect("topics").push(json!({"id": "t-logo-payment", "kind": "promise", "names": names, "words": {}}));
    file["promises"] = json!([{"id": "k_logo", "topic": "t-logo-payment", "by": "them", "what": names, "due": "2026-12-20", "times": 1,
                               "proof": [{"kind": "call", "recording_id": "r_8dec", "start_ms": 224_000, "end_ms": 227_000, "said_by": "them",
                                          "quote": "I will pay for the logo next week.", "quote_lang": "en", "at": "2026-12-08T10:03:44+03:00", "playable": true}]}]);
    file.to_string()
}

/// It says of every number that it is a whole price: the 300 that of the hosting, and all others that of the website. The line about the logo
/// has no number and offers nothing.
async fn model(body: String) -> String {
    // What was said before stands in the question too, and the newest line last.
    let topic = if body.rfind(HOSTING) > body.rfind("The website is") {
        "t-hosting"
    } else {
        "t-website"
    };
    let mut look = json!({"act": "offer", "use": "now", "facts": [{"f": "f1", "topic": topic, "is": "total", "use": "now", "better": "unknown", "covers": []}],
                          "includes": [], "open": [], "new_topics": [], "asks_me": false, "answer_from": "none"});
    if body.rfind(LOGO) > body.rfind("The website is") {
        (look["act"], look["facts"]) = (json!("statement"), json!([]));
    }
    let usage = json!({"input_tokens": 310, "cache_creation_input_tokens": 0, "cache_read_input_tokens": 2_400, "output_tokens": 75});
    json!({"id": "msg_1", "type": "message", "role": "assistant", "model": MODEL, "content": [{"type": "text", "text": look.to_string()}],
           "stop_reason": "end_turn", "usage": usage})
    .to_string()
}

#[derive(Debug)]
struct NoBills;

impl Costs for NoBills {
    fn wrote(&self, _: &CostLine) {}
}

/// The relay between them.
async fn world() -> (Relay, Arc<Server>) {
    world_of(|_| {}).await
}

/// The same, with other settings of the relay.
async fn world_of(change: impl FnOnce(&mut RelayConfig)) -> (Relay, Arc<Server>) {
    let server = Arc::new(Server::default());
    let router = axum::Router::new()
        .route("/v1/messages", post(model))
        .route("/api/internal/madad/calls/pack", post(file))
        .route("/api/internal/madad/calls/agreement", post(save))
        .with_state(server.clone());
    let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
    let base = format!("http://{}", listener.local_addr().unwrap());
    tokio::spawn(async move { axum::serve(listener, router).await.unwrap() });

    let relay = relay_made(
        change,
        |config, ears| {
            let kit = Arc::new(Kit::at(&base, config.clone(), Arc::new(NoBills)));
            kit.take_key(Some(Secret::new("made-up-key")));
            let rows = json!({"engines": {}, "companies": {"anthropic": {"at_once": null, "a_minute": null, "a_day": null, "wait_seconds": 0}},
                              "asks": {"first_look": {"models": [MODEL], "timeout_ms": 1_200, "most_asks": 1_000, "most_cents": 15}}});
            kit.take_rows(&serde_json::from_value(rows).unwrap());
            let api = Arc::new(InternalApi::new(&base, vec![Secret::new(SECRET)]).unwrap());
            let calls = Calls::with_checks(config, "echoledger", ears, kit);
            calls.fetch_packs(api.clone());
            calls.save_agreements(api);
            calls
        },
    );
    relay.keys(&["azure_mai"]);
    (relay, server)
}

/// A ticket for this call, with the file of the supplier open.
fn with_file(n: u64, file_id: &str, file_v: u64) -> CallClaims {
    CallClaims {
        n,
        file_id: Some(file_id.into()),
        file_v: Some(file_v),
        ..claims(RIGHTS, CALL, "user-1")
    }
}

// ---- the call

/// The newest message of this kind that the windows have.
fn newest<'a>(app: &'a App, kind: &str) -> Option<&'a Value> {
    let mut seen = app.seen.iter().rev().map(|(_, message)| message);
    seen.find(|message| message["type"] == kind)
        .map(|message| &message["data"])
}

/// The deal on the screen: the app shows it only when its own record finds every proof.
fn state(app: &App) -> String {
    let state = newest(app, "agreed.changed").and_then(|deal| deal["state"].as_str());
    state.unwrap_or("none").to_owned()
}

/// Both ears hear the same.
async fn say(relay: &Relay, app: &mut App, side: Side, text: &'static str) {
    relay.stage.does("mai-2.5", says(300, text));
    app.line_of(side, text, "en", "").await;
    app.pass(A_MOMENT).await;
}

/// A call in which both sides agree on the website.
async fn agree(relay: &Relay) -> App {
    let mut app = App::with(relay, CALL, with_file(1, "p_1", 1)).await;
    app.pass(300).await;
    agree_on(relay, &mut app, OFFER).await;
    app
}

/// The other side says a price, our user reads it back, and the other side says yes.
async fn agree_on(relay: &Relay, app: &mut App, offer: &'static str) {
    say(relay, app, Side::Them, offer).await;
    assert_eq!(state(app), "draft");
    app.command("agreed.read_back", json!({})).await;
    app.pass(100).await;
    assert_eq!(state(app), "reading_back");
    say(relay, app, Side::Me, offer).await;
    assert_eq!(state(app), "waiting_them");
    say(relay, app, Side::Them, YES).await;
    assert_eq!(state(app), "agreed");
}

/// Both agree on the website and then on the hosting, and the server has both. What they say right after a yes still belongs to
/// that yes, so the second price comes later.
async fn agree_on_both(relay: &Relay, server: &Server) -> App {
    let mut app = agree(relay).await;
    later(&mut app, 10_000).await;
    has_saved(server, 1).await;
    agree_on(relay, &mut app, HOSTING).await;
    later(&mut app, 10_000).await;
    let saved = has_saved(server, 2).await.remove(1);
    assert_eq!(topics(&saved["items"]), ["t-website", "t-hosting"]);
    app
}

/// Every row of the deal as the windows have it.
fn rows(app: &App) -> &[Value] {
    let items = &newest(app, "agreed.changed").expect("a deal")["items"];
    items.as_array().expect("items")
}

/// What the windows show as agreed: each point with its version and its number.
fn points(app: &App) -> Vec<(String, u64, f64)> {
    let point = |item: &Value| {
        let number = item.get("deal")?["value"]["value"].as_f64();
        let id = item["topic"]["id"].as_str().expect("an id");
        Some((
            id.to_owned(),
            item["version"].as_u64().expect("a version"),
            number.expect("a number"),
        ))
    };
    rows(app).iter().filter_map(point).collect()
}

/// The points of the file that nobody has said a value for. The windows show them as "Not said yet" (contract, section 6.3).
fn not_said_yet(app: &App) -> Vec<&str> {
    let is_empty = |item: &&Value| item.get("deal").is_none() && item.get("offer").is_none();
    let empty = rows(app).iter().filter(is_empty);
    empty
        .inspect(|item| assert_eq!(item["version"], 0, "without a deal it has no version"))
        .map(|item| item["topic"]["id"].as_str().expect("an id"))
        .collect()
}

/// The topics of a saved message.
fn topics(of: &Value) -> Vec<&str> {
    let items = of.as_array().into_iter().flatten();
    items
        .filter_map(|item| item.get("topic").unwrap_or(item)["id"].as_str())
        .collect()
}

/// The clock goes on at once, and the call goes on with it. In steps: an app that answers nothing for a minute has gone away.
async fn later(app: &mut App, ms: u64) {
    let mut left = ms;
    while left > 0 {
        let step = left.min(10_000);
        left -= step;
        tokio::time::pause();
        tokio::time::advance(Duration::from_millis(step)).await;
        tokio::time::resume();
        app.pass(50).await;
    }
}

/// The server has this many messages about the deal, soon.
async fn has_saved(server: &Server, count: usize) -> Vec<Value> {
    let until = Instant::now() + Duration::from_secs(8);
    while server.saved().len() < count && Instant::now() < until {
        tokio::time::sleep(Duration::from_millis(20)).await;
    }
    let saved = server.saved();
    assert_eq!(saved.len(), count, "{saved:#?}");
    saved
}

fn item_id(app: &App) -> Value {
    newest(app, "agreed.changed").unwrap()["items"][0]["id"].clone()
}

#[tokio::test]
async fn a_yes_from_real_sound_is_on_the_screen_and_with_the_server_once() {
    let (relay, server) = world().await;
    // The first answer gets lost: the same message goes again.
    server.faults.store(1, Ordering::SeqCst);
    let mut app = agree(&relay).await;
    let card = newest(&app, "check.card").expect("a card");
    assert_eq!(card["card"]["check"], 9);
    assert_eq!(
        server.saved(),
        Vec::<Value>::new(),
        "they may still take it back"
    );

    later(&mut app, 10_000).await;
    let saved = has_saved(&server, 1).await.remove(0);
    assert_eq!(server.tries.load(Ordering::SeqCst), 2);
    assert_eq!(
        (&saved["call"], &saved["file_v"]),
        (&json!(CALL), &json!(1))
    );
    assert_eq!(saved["langs"], json!(["ar", "en"]));
    let deal = newest(&app, "agreed.changed").unwrap();
    assert_eq!(saved["agreed_at"], deal["agreed_at"]);
    let item = &saved["items"][0];
    assert_eq!(saved["items"].as_array().unwrap().len(), 1);
    assert_eq!(item["topic"]["id"], "t-website");
    assert_eq!(
        item["words"],
        json!({"en": "5,000 SAR", "ar": "5,000 ريال", "ur": "5,000 ریال"})
    );
    assert_eq!(
        item["deal"]["value"],
        json!({"kind": "amount", "value": 5_000, "unit": "SAR"})
    );
    let proof = item["deal"]["proof"].as_array().unwrap();
    let whose: Vec<&Value> = proof.iter().map(|proof| &proof["said_by"]).collect();
    assert_eq!(whose, ["them", "me", "them"]);
    assert_eq!(proof[2]["quote"], YES);

    // Nothing new, nothing more to tell.
    later(&mut app, 60_000).await;
    assert_eq!(server.saved().len(), 1);
}

/// The green card is switched off for this person: both said yes, it stands in the deal and is saved, and no card comes. Switched off
/// while the card is open, only the card goes.
#[tokio::test]
async fn without_its_card_what_both_said_yes_to_is_agreed_and_saved_all_the_same() {
    let off = |n| CallClaims {
        quiet: Some(json!([9])),
        ..with_file(n, "p_1", 1)
    };
    let (relay, server) = world().await;
    let mut app = App::with(&relay, CALL, off(1)).await;
    app.pass(300).await;
    agree_on(&relay, &mut app, OFFER).await;
    later(&mut app, 10_000).await;
    let saved = has_saved(&server, 1).await.remove(0);
    assert_eq!(topics(&saved["items"]), ["t-website"]);
    assert_eq!(newest(&app, "check.card"), None);
    // One more yes, with a card again, and then the switch.
    app.renew(&with_file(2, "p_1", 1)).await;
    agree_on(&relay, &mut app, HOSTING).await;
    let card = newest(&app, "check.card").expect("a card")["card"].clone();
    assert_eq!(card["check"], 9);
    app.renew(&off(3)).await;
    app.pass(300).await;
    let gone = newest(&app, "check.gone").expect("it goes");
    assert_eq!((&gone["card_id"], &gone["reason"]), (&card["id"], &json!("expired")));
    assert_eq!((state(&app).as_str(), points(&app).len()), ("agreed", 2));
}

/// A person of our trial has the green card with its word, and only then.
#[tokio::test]
async fn the_green_card_says_that_it_is_only_tried() {
    for (trial, says) in [(None, None), (Some(json!([1])), None), (Some(json!([9])), Some(true))] {
        let claims = CallClaims {
            trial: trial.clone(),
            ..with_file(1, "p_1", 1)
        };
        let (relay, _server) = world().await;
        let mut app = App::with(&relay, CALL, claims).await;
        app.pass(300).await;
        agree_on(&relay, &mut app, OFFER).await;
        let card = newest(&app, "check.card").expect("a card")["card"].clone();
        assert_eq!((card["check"].as_u64(), card.get("trial").and_then(Value::as_bool)), (Some(9), says), "{trial:?}");
    }
}

#[tokio::test]
async fn a_yes_that_is_taken_back_at_once_never_reaches_the_server() {
    let (relay, server) = world().await;
    let mut app = agree(&relay).await;
    say(&relay, &mut app, Side::Them, "No wait, that is too much.").await;
    assert_ne!(state(&app), "agreed");
    later(&mut app, 60_000).await;
    app.pass(300).await;
    assert_eq!(server.tries.load(Ordering::SeqCst), 0);
}

/// The version went down again then, and the record of the app takes no lower one: "agreed" stayed on the screen.
#[tokio::test]
async fn a_new_yes_counts_after_one_that_was_taken_back() {
    let (relay, server) = world().await;
    let mut app = agree(&relay).await;
    say(&relay, &mut app, Side::Them, "No wait, that is too much.").await;
    assert_ne!(state(&app), "agreed");
    agree_on(&relay, &mut app, LESS).await;
    assert_eq!(points(&app), [("t-website".to_owned(), 2, 4_500.0)]);
    assert_eq!(not_said_yet(&app), ["t-hosting"]);
    later(&mut app, 10_000).await;
    has_saved(&server, 1).await;
}

/// The relay is another one in the middle of the call. Nothing of it is lost, on the screen and with the server.
#[tokio::test]
async fn a_relay_that_begins_in_the_call_goes_on_with_the_deal() {
    let (first, _) = world().await;
    let mut app = agree(&first).await;
    let (relay, server) = world().await;
    app.moves_to(&relay, &with_file(2, "p_1", 1)).await;
    app.pass(300).await;
    let website = |version, number| ("t-website".to_owned(), version, number);
    let hosting = ("t-hosting".to_owned(), 1, 300.0);
    assert_eq!(
        (state(&app), points(&app)),
        ("agreed".to_owned(), vec![website(1, 5_000.0)])
    );
    assert_eq!(not_said_yet(&app), ["t-hosting"]);

    // Another point: what was agreed before stays, and the server is told that it does.
    agree_on(&relay, &mut app, HOSTING).await;
    assert_eq!(points(&app), [website(1, 5_000.0), hosting.clone()]);
    assert_eq!(not_said_yet(&app), Vec::<&str>::new());
    later(&mut app, 10_000).await;
    let saved = has_saved(&server, 1).await.remove(0);
    assert_eq!(
        (topics(&saved["items"]), topics(&saved["keeps"])),
        (vec!["t-hosting"], vec!["t-website"])
    );
    assert!(
        saved["keeps"][0].get("deal").is_none(),
        "nobody here heard what it was"
    );
    // The server keeps it only when it has this one.
    let version = |of: &str| saved[of][0]["version"].clone();
    assert_eq!((version("keeps"), version("items")), (json!(1), json!(1)));

    // A new price for the first one: the record takes the new yes, as its version is higher.
    agree_on(&relay, &mut app, LESS).await;
    assert_eq!(points(&app), [website(2, 4_500.0), hosting.clone()]);
    later(&mut app, 10_000).await;
    let saved = has_saved(&server, 2).await.remove(1);
    assert_eq!(
        (topics(&saved["items"]).len(), saved.get("keeps")),
        (2, None)
    );
}

/// Our user says by hand that they agree to a new price while no relay is there. The server still has the old one, and it is
/// told which version the app has, though nothing is agreed after that.
#[tokio::test]
async fn a_yes_by_hand_while_no_relay_was_there_is_not_the_old_price() {
    let (first, before) = world().await;
    let mut app = agree(&first).await;
    later(&mut app, 10_000).await;
    let saved = has_saved(&before, 1).await.remove(0);
    assert_eq!(saved["items"][0]["version"], 1);

    say(&first, &mut app, Side::Them, LESS).await;
    app.command("agreed.read_back", json!({})).await;
    app.pass(100).await;
    say(&first, &mut app, Side::Me, LESS).await;
    assert_eq!(state(&app), "waiting_them");
    app.put("relay", json!("away")).await;
    app.command("agreed.they_said_yes", json!({})).await;
    let website = ("t-website".to_owned(), 2, 4_500.0);
    assert_eq!(points(&app), std::slice::from_ref(&website));

    let (relay, server) = world().await;
    app.moves_to(&relay, &with_file(2, "p_1", 1)).await;
    app.pass(300).await;
    assert_eq!(points(&app), [website]);
    // The relay before may still be sending its last one: it tries again after half a minute at the latest.
    later(&mut app, 30_000).await;
    assert_eq!(server.saved(), Vec::<Value>::new());
    later(&mut app, 10_000).await;
    let saved = has_saved(&server, 1).await.remove(0);
    assert_eq!(saved["items"], json!([]));
    assert_eq!(topics(&saved["keeps"]), ["t-website"]);
    let kept = &saved["keeps"][0];
    let by_hand = &rows(&app)[0]["deal"]["proof"][2];
    assert_eq!((&kept["version"], by_hand["kind"].as_str()), (&json!(2), Some("user")));
    assert_eq!(kept["yes"], by_hand["at"]);
    assert_ne!(kept["yes"], Value::Null);
    // Said once.
    later(&mut app, 60_000).await;
    assert_eq!(server.saved().len(), 1);
}

/// The call ends before the server was told: then it is told at once.
#[tokio::test]
async fn what_the_app_has_from_before_is_told_at_the_end_too() {
    let (first, _) = world().await;
    let mut app = agree(&first).await;
    let (relay, server) = world().await;
    app.moves_to(&relay, &with_file(2, "p_1", 1)).await;
    app.pass(300).await;
    let mut over = newest(&app, "call.state").expect("a state").clone();
    over["state"] = json!("ended");
    app.put("call", over).await;
    let saved = has_saved(&server, 1).await.remove(0);
    assert_eq!((&saved["items"], topics(&saved["keeps"])), (&json!([]), vec!["t-website"]));
}

/// The same relay is back after our user said by hand that they agree. Another point was agreed here meanwhile, and the server
/// has the older price.
#[tokio::test]
async fn a_yes_by_hand_while_this_relay_was_away_takes_the_old_price_out() {
    let (relay, server) = world().await;
    let mut app = agree_on_both(&relay, &server).await;

    say(&relay, &mut app, Side::Them, LESS).await;
    app.command("agreed.read_back", json!({})).await;
    app.pass(100).await;
    say(&relay, &mut app, Side::Me, LESS).await;
    app.put("relay", json!("away")).await;
    app.command("agreed.they_said_yes", json!({})).await;
    app.moves_to(&relay, &with_file(2, "p_1", 1)).await;
    app.pass(300).await;
    let website = ("t-website".to_owned(), 2, 4_500.0);
    assert!(points(&app).contains(&website), "{:?}", points(&app));

    later(&mut app, 60_000).await;
    let saved = server.saved();
    let last = saved.last().expect("a message");
    let has_old = |item: &Value| item["deal"]["value"]["value"] == json!(5_000);
    assert!(!last["items"].as_array().unwrap().iter().any(has_old), "{last:#}");
    let keeps_old = |kept: &Value| kept["id"] == "t-website" && kept["version"] == json!(1);
    assert!(!last["keeps"].as_array().is_some_and(|keeps| keeps.iter().any(keeps_old)), "{last:#}");
    assert!(saved.len() > 2, "the server is told");
}

/// A line of the deal is taken back while no relay is there. The app does not have it as agreed any more, and the server is told.
#[tokio::test]
async fn a_deal_that_the_app_lost_while_no_relay_was_there_is_told() {
    let (first, before) = world().await;
    let mut app = agree(&first).await;
    later(&mut app, 10_000).await;
    has_saved(&before, 1).await;
    app.put("relay", json!("away")).await;
    let line = newest(&app, "line.settled").expect("their yes")["line"].clone();
    assert_eq!(line["side"], "them");
    let gone = json!({"side": "them", "ear_line": line["start_ms"], "reason": "echo"});
    app.put("gone", gone).await;
    assert_ne!(state(&app), "agreed");

    let (relay, server) = world().await;
    app.moves_to(&relay, &with_file(2, "p_1", 1)).await;
    app.pass(300).await;
    later(&mut app, 40_000).await;
    let saved = has_saved(&server, 1).await.remove(0);
    assert_eq!((&saved["items"], saved.get("keeps")), (&json!([]), None));
}

/// The server takes two messages with one time for the same message. So one that says less than the yes before it has its own.
#[tokio::test]
async fn a_point_that_goes_after_the_yes_is_told_in_a_message_of_its_own() {
    let (relay, server) = world().await;
    let mut app = agree_on_both(&relay, &server).await;
    let hosting = rows(&app).iter().find(|item| item["topic"]["id"] == "t-hosting");
    let id = hosting.expect("the hosting")["id"].clone();
    app.command("agreed.remove", json!({"item_id": id})).await;
    app.pass(300).await;
    assert_eq!(points(&app), [("t-website".to_owned(), 1, 5_000.0)]);
    later(&mut app, 10_000).await;
    let saved = has_saved(&server, 3).await;
    assert_eq!(topics(&saved[2]["items"]), ["t-website"]);
    let at = |of: &Value| of["agreed_at"].as_str().unwrap().to_owned();
    assert!(at(&saved[2]) > at(&saved[1]), "{} {}", at(&saved[1]), at(&saved[2]));
    // The app finds what is saved by the time that it shows itself: the one of the yes.
    let shown = &newest(&app, "agreed.changed").expect("the deal")["agreed_at"];
    assert_eq!((saved[1].get("yes_at"), &saved[1]["agreed_at"]), (None, shown));
    assert_eq!(&saved[2]["yes_at"], shown);
}

/// They take the second yes back at once. The first price counts again, by the count that the app has now and by its own yes.
#[tokio::test]
async fn an_older_price_that_counts_again_goes_with_the_count_of_the_app() {
    let (relay, server) = world().await;
    let mut app = agree(&relay).await;
    later(&mut app, 10_000).await;
    let first = has_saved(&server, 1).await.remove(0);
    agree_on(&relay, &mut app, LESS).await;
    say(&relay, &mut app, Side::Them, "No wait, that is too much.").await;
    assert_eq!(points(&app), [("t-website".to_owned(), 2, 5_000.0)]);
    later(&mut app, 10_000).await;
    let again = has_saved(&server, 2).await.remove(1);
    let of = |saved: &Value| {
        let item = &saved["items"][0];
        let deal = &item["deal"];
        (item["version"].as_u64(), deal["value"]["value"].as_f64(), deal["proof"][2]["line_id"].clone())
    };
    let yes = of(&first).2;
    assert_eq!(of(&first), (Some(1), Some(5_000.0), yes.clone()));
    assert_eq!(of(&again), (Some(2), Some(5_000.0), yes));
    assert_eq!((first.get("yes_at"), &again["yes_at"]), (None, &first["agreed_at"]));
}

/// Our user takes out what was agreed before this relay was there: the server is told, though nothing else is agreed.
#[tokio::test]
async fn a_point_from_before_can_be_taken_out() {
    let (first, _) = world().await;
    let mut app = agree(&first).await;
    let (relay, server) = world().await;
    app.moves_to(&relay, &with_file(2, "p_1", 1)).await;
    app.pass(300).await;
    let id = item_id(&app);
    app.command("agreed.remove", json!({"item_id": id})).await;
    app.pass(300).await;
    // The other point of the file stays, and nobody has said a value for it.
    assert_eq!((rows(&app).len(), state(&app)), (1, "draft".to_owned()));
    assert_eq!(not_said_yet(&app), ["t-hosting"]);
    let saved = has_saved(&server, 1).await.remove(0);
    assert_eq!((&saved["items"], saved.get("keeps")), (&json!([]), None));
}

/// He takes it out while a new yes still waits to be sent, and then the new one as well. The first is told all the same.
#[tokio::test]
async fn a_point_from_before_that_goes_beside_a_new_yes_is_told_too() {
    let (first, _) = world().await;
    let mut app = agree(&first).await;
    let (relay, server) = world().await;
    app.moves_to(&relay, &with_file(2, "p_1", 1)).await;
    app.pass(300).await;
    agree_on(&relay, &mut app, HOSTING).await;
    assert_eq!(points(&app).len(), 2);
    for left in [1, 0] {
        let id = item_id(&app);
        app.command("agreed.remove", json!({"item_id": id})).await;
        app.pass(300).await;
        assert_eq!(points(&app).len(), left);
    }
    let saved = has_saved(&server, 1).await.remove(0);
    assert_eq!((&saved["items"], saved.get("keeps")), (&json!([]), None));
}

#[tokio::test]
async fn the_end_of_the_call_sends_it_at_once() {
    let (relay, server) = world().await;
    let mut app = agree(&relay).await;
    // As the app says it: everything as before, with the same file, and the recording is over.
    let mut over = newest(&app, "call.state").expect("a state").clone();
    assert_eq!(over["file_id"], "p_1");
    over["state"] = json!("ended");
    let over =
        json!({"type": "call.state", "call": app.record, "at_ms": app.at_ms(), "data": over});
    app.send(&over).await;
    let ended = Instant::now();
    has_saved(&server, 1).await;
    assert!(ended.elapsed() < Duration::from_secs(3));
}

/// The server is away while our user takes the point out and opens the file of another person right after. What was agreed
/// before must not stay at the first one.
#[tokio::test]
async fn what_is_taken_back_is_told_also_when_another_file_follows() {
    let (relay, server) = world().await;
    let mut app = agree(&relay).await;
    later(&mut app, 10_000).await;
    has_saved(&server, 1).await;

    server.faults.store(1, Ordering::SeqCst);
    let id = item_id(&app);
    app.command("agreed.remove", json!({"item_id": id})).await;
    app.renew(&with_file(2, "p_2", 2)).await;
    app.pass(200).await;
    let taken_back = has_saved(&server, 2).await.remove(1);
    assert_eq!(
        (&taken_back["items"], &taken_back["file_v"]),
        (&json!([]), &json!(1))
    );
    let (said, over) = (&server.saved()[0]["agreed_at"], &taken_back["agreed_at"]);
    assert!(said.as_str() < over.as_str(), "{said} {over}");
}

/// The deal is saved, and only then our user sees that the wrong person is open.
async fn saved_at_the_first() -> (Relay, Arc<Server>, App) {
    let (relay, server) = world().await;
    let mut app = agree(&relay).await;
    later(&mut app, 10_000).await;
    has_saved(&server, 1).await;
    (relay, server, app)
}

/// The server hears once that nothing is agreed at the first person any more, and nothing after it.
async fn is_taken_back_at_the_first(server: &Server, app: &mut App) {
    app.pass(200).await;
    let taken_back = has_saved(server, 2).await.remove(1);
    assert_eq!(
        (&taken_back["items"], &taken_back["file_v"]),
        (&json!([]), &json!(1))
    );
    let (said, over) = (&server.saved()[0]["agreed_at"], &taken_back["agreed_at"]);
    assert!(said.as_str() < over.as_str(), "{said} {over}");
    assert_ne!(state(app), "agreed");
    later(app, 60_000).await;
    assert_eq!(server.saved().len(), 2);
}

/// Else it would stay agreed in the file of somebody who never said it, and the next call with them is compared with that.
#[tokio::test]
async fn a_saved_deal_is_taken_back_when_somebody_else_is_picked() {
    let (_relay, server, mut app) = saved_at_the_first().await;
    app.command("file.pick", json!({"file_id": "p_2"})).await;
    app.renew(&with_file(2, "p_2", 2)).await;
    is_taken_back_at_the_first(&server, &mut app).await;
}

#[tokio::test]
async fn it_is_taken_back_too_when_the_new_ticket_comes_before_the_word_of_the_app() {
    let (_relay, server, mut app) = saved_at_the_first().await;
    app.renew(&with_file(2, "p_2", 2)).await;
    app.pass(100).await;
    app.command("file.pick", json!({"file_id": "p_2"})).await;
    is_taken_back_at_the_first(&server, &mut app).await;
}

#[tokio::test]
async fn it_is_taken_back_too_when_nobody_is_picked() {
    let (_relay, server, mut app) = saved_at_the_first().await;
    app.command("file.pick", json!({"file_id": null})).await;
    is_taken_back_at_the_first(&server, &mut app).await;
}

/// Another relay saved it. It was never agreed with the person who was open by mistake, so it is told all the same.
#[tokio::test]
async fn a_deal_from_before_is_taken_back_too_when_somebody_else_is_picked() {
    let (first, _) = world().await;
    let mut app = agree(&first).await;
    let (relay, server) = world().await;
    app.moves_to(&relay, &with_file(2, "p_1", 1)).await;
    app.pass(300).await;
    assert_eq!(state(&app), "agreed");
    app.command("file.pick", json!({"file_id": "p_2"})).await;
    app.renew(&with_file(3, "p_2", 2)).await;
    app.pass(200).await;
    let saved = has_saved(&server, 1).await.remove(0);
    assert_eq!(
        (&saved["items"], saved.get("keeps"), &saved["file_v"]),
        (&json!([]), None, &json!(1))
    );
    assert_ne!(state(&app), "agreed");
    later(&mut app, 60_000).await;
    assert_eq!(server.saved().len(), 1);
}

/// It was never saved, so there is nothing to take back.
#[tokio::test]
async fn a_deal_that_still_waits_is_not_told_when_somebody_else_is_picked() {
    let (relay, server) = world().await;
    let mut app = agree(&relay).await;
    app.command("file.pick", json!({"file_id": "p_2"})).await;
    app.renew(&with_file(2, "p_2", 2)).await;
    later(&mut app, 60_000).await;
    assert_eq!(server.tries.load(Ordering::SeqCst), 0);
}

/// The server took the file away, or the last message of the call leaves it out: nobody was picked, and a deal that both said yes
/// to stays.
#[tokio::test]
async fn what_is_saved_stays_when_nobody_picked_somebody_else() {
    let (relay, server, mut app) = saved_at_the_first().await;
    relay.calls.take_file(CALL, 1);
    app.pass(200).await;
    app.renew(&with_file(2, "p_1", 1)).await;
    later(&mut app, 30_000).await;
    assert_eq!(server.saved().len(), 1);

    let (_relay, server, mut app) = saved_at_the_first().await;
    let mut over = newest(&app, "call.state").expect("a state").clone();
    over["state"] = json!("ended");
    over.as_object_mut().unwrap().remove("file_id");
    let over =
        json!({"type": "call.state", "call": app.record, "at_ms": app.at_ms(), "data": over});
    app.send(&over).await;
    tokio::time::sleep(Duration::from_secs(1)).await;
    assert_eq!(server.saved().len(), 1);
}

/// The right is taken away while the yes still waits, or while the server cannot take it: then it does not leave any more.
#[tokio::test]
async fn an_agreement_that_waits_does_not_outlive_the_right() {
    let without = CallClaims {
        rights: Some(vec!["ear2".into(), "checks".into()]),
        ..with_file(2, "p_1", 1)
    };
    let (relay, server) = world().await;
    let mut app = agree(&relay).await;
    app.renew(&without).await;
    app.pass(200).await;
    assert_eq!(state(&app), "none");
    later(&mut app, 60_000).await;
    assert_eq!(server.tries.load(Ordering::SeqCst), 0);

    let (relay, server) = world().await;
    server.faults.store(1, Ordering::SeqCst);
    let mut app = agree(&relay).await;
    later(&mut app, 10_000).await;
    let until = Instant::now() + Duration::from_secs(5);
    while server.tries.load(Ordering::SeqCst) == 0 && Instant::now() < until {
        tokio::time::sleep(Duration::from_millis(10)).await;
    }
    app.renew(&without).await;
    later(&mut app, 60_000).await;
    assert_eq!(server.tries.load(Ordering::SeqCst), 1);
    assert_eq!(server.saved(), Vec::<Value>::new());
}

#[tokio::test]
async fn a_ticket_without_the_right_has_no_deal() {
    let (relay, server) = world().await;
    let ticket = CallClaims {
        rights: Some(vec!["ear2".into(), "checks".into()]),
        ..with_file(1, "p_1", 1)
    };
    let mut app = App::with(&relay, CALL, ticket).await;
    app.pass(300).await;
    say(&relay, &mut app, Side::Them, OFFER).await;
    app.command("agreed.read_back", json!({})).await;
    say(&relay, &mut app, Side::Me, OFFER).await;
    say(&relay, &mut app, Side::Them, YES).await;
    assert_eq!(state(&app), "none");
    later(&mut app, 60_000).await;
    assert_eq!(server.tries.load(Ordering::SeqCst), 0);
}

// ---- A price with a mark of the ears' vote ----

/// A stand-in for the rule of the marks: the second ear wrote the price in letters that may not be shown.
fn on_the_price(line: &Line<'_>) -> Vec<Mark> {
    let has_digit = |word: &Word<'_>| word.text.chars().any(|c| c.is_ascii_digit());
    let Some(k) = line.ear(Ear::One).iter().position(has_digit).filter(|_| !line.ear(Ear::Two).is_empty()) else { return Vec::new() };
    if line.marked.iter().any(|(from, to)| *from <= k && k < *to) {
        return Vec::new();
    }
    let own = Reading { ears: vec![Ear::One], from: k, to: k + 1 };
    vec![Mark { on: (k, k + 1), columns: (k, k + 1), readings: vec![own], hidden: vec![Ear::Two], hard: Vec::new(), chance: None }]
}

fn finds_nothing(_: &Line<'_>) -> Vec<Mark> {
    Vec::new()
}

/// What a price in a call comes to: whether the deal on the screen has an offer made of it, Madad's card about the line, the state of
/// the fact, and after our user read it back and the other side said yes, the state of the deal and what the server has.
async fn price(position: WordMarks, marks: fn(&Line<'_>) -> Vec<Mark>, ear2: &'static str) -> (bool, Option<Value>, Value, String, usize) {
    let (relay, server) = world_of(|config| {
        config.ears.word_marks = position;
        config.ears.engines.get_mut("assemblyai-sync").expect("its settings").opted_out = true;
    })
    .await;
    relay.keys(&["assemblyai", "openai"]);
    relay.ears.vote_by(Rule { marks, needs_ear3: |_: Lang, _: &[Word<'_>], _: &[Word<'_>]| false });
    let mut app = App::with(&relay, CALL, with_file(1, "p_1", 1)).await;
    app.pass(300).await;
    relay.stage.does("assemblyai-sync", says(300, ear2));
    app.line_of(Side::Them, OFFER, "en", "").await;
    app.pass(A_MOMENT).await;
    later(&mut app, 8_000).await;
    let has_offer = rows(&app).iter().any(|item| item.get("offer").is_some());
    let card = newest(&app, "check.card").map(|card| card["card"]["check"].clone());
    let fact = app.now_shown()["facts"][0]["state"].clone();

    app.command("agreed.read_back", json!({})).await;
    app.pass(100).await;
    for (side, text) in [(Side::Me, OFFER), (Side::Them, YES)] {
        relay.stage.does("assemblyai-sync", says(300, text));
        app.line_of(side, text, "en", "").await;
        app.pass(A_MOMENT).await;
    }
    later(&mut app, 10_000).await;
    (has_offer, card, fact, state(&app), server.saved().len())
}

/// The marks of the ears' vote (the switch `word_marks`, off until the owner says yes) never touch a price: a number is today's alone.
/// A rule that names the price both ears wrote in the same way changes nothing of what was agreed: the offer, the yes, the deal and
/// what the server gets are those of the switch "off". And a price that two ears heard in two ways is the doubt it always was.
#[tokio::test]
async fn a_rule_of_the_marks_that_names_a_price_changes_nothing_of_what_was_agreed() {
    let in_doubt = price(WordMarks::Off, finds_nothing, LESS).await;
    assert_eq!((in_doubt.0, &in_doubt.2, in_doubt.4), (false, &json!("ask"), 0), "a doubt of before: {in_doubt:?}");
    assert!(in_doubt.1.is_some() && in_doubt.3 != "agreed", "a doubt of before: {in_doubt:?}");
    assert_eq!(price(WordMarks::AsToday, on_the_price, LESS).await, in_doubt, "and with the switch on");

    let sure = price(WordMarks::Off, finds_nothing, OFFER).await;
    assert_eq!(sure, (true, None, json!("clear"), "agreed".to_owned(), 1), "the price that both ears wrote alike, today");
    assert_eq!(price(WordMarks::AsToday, on_the_price, OFFER).await, sure, "a rule that names the price");
    assert_eq!(price(WordMarks::AsToday, finds_nothing, OFFER).await, sure);
}

// ---- A mark of the ears' vote on an ordinary word of a line that a deal stands on ----

/// A stand-in for the rule of the marks: the second ear wrote the word at `K` in letters that may not be shown.
fn on_word<const K: usize>(line: &Line<'_>) -> Vec<Mark> {
    let is_taken = line.marked.iter().any(|(from, to)| *from <= K && K < *to);
    if K >= line.ear(Ear::One).len() || line.ear(Ear::Two).is_empty() || is_taken {
        return Vec::new();
    }
    let own = Reading { ears: vec![Ear::One], from: K, to: K + 1 };
    vec![Mark { on: (K, K + 1), columns: (K, K + 1), readings: vec![own], hidden: vec![Ear::Two], hard: Vec::new(), chance: None }]
}

type Votes = fn(&Line<'_>) -> Vec<Mark>;

/// One line of a deal: the word that the live engine is not sure of, and after how many ms the second ear writes what. The third
/// ear writes the same, where it is asked.
type Heard = (&'static str, u64, &'static str);

const ALIKE: [Heard; 3] = [("", 300, OFFER), ("", 300, OFFER), ("", 300, YES)];

/// What the windows and the server have of a deal, and the lines with a word that is in doubt.
#[derive(Debug, PartialEq)]
struct Told {
    windows: Vec<String>,
    saved: Vec<Value>,
    tries: usize,
}

/// Every word about the deal, about Madad's cards and about its sentences that the windows got, in its order.
fn told(app: &App) -> Vec<String> {
    let point = |item: &Value| {
        let of = |key: &str| item.get(key).map(|at| format!("{} {} {} with {} proofs", key, at["state"], at["value"], at["proof"].as_array().map_or(0, Vec::len)));
        format!("{}: {:?} {:?}", item["topic"]["id"], of("offer"), of("deal"))
    };
    let word = |(_, message): &(u64, Value)| {
        let (kind, data) = (message["type"].as_str()?, &message["data"]);
        Some(match kind {
            "agreed.changed" => format!("deal {} {:?}", data["state"], data["items"].as_array().into_iter().flatten().map(point).collect::<Vec<_>>()),
            "check.card" => format!("card {} {}", data["card"]["check"], data["card"]["level"]),
            "check.gone" | "say.gone" => format!("{kind} {}", data["reason"]),
            "say.text" => format!("sentence {}", data["purpose"]),
            _ => return None,
        })
    };
    app.seen.iter().filter_map(word).collect()
}

/// The clock of the stage is the clock of this computer, and a line begins a tenth of a second sooner or later in each run.
fn without_the_times(mut saved: Value) -> Value {
    match &mut saved {
        Value::Object(all) => {
            all.retain(|key, _| !matches!(key.as_str(), "agreed_at" | "start_ms" | "end_ms"));
            all.values_mut().for_each(|value| *value = without_the_times(value.take()));
        }
        Value::Array(all) => all.iter_mut().for_each(|value| *value = without_the_times(value.take())),
        _ => {}
    }
    saved
}

/// A whole deal: the other side names the price, our user reads it back, and the other side says yes.
async fn deal(position: WordMarks, rule: Option<Votes>, [offer, read, yes]: [Heard; 3]) -> (Told, Vec<String>) {
    let (relay, server) = world_of(|config| {
        config.ears.word_marks = position;
        config.ears.engines.get_mut("assemblyai-sync").expect("its settings").opted_out = true;
    })
    .await;
    relay.keys(&["assemblyai", "openai"]);
    if let Some(marks) = rule {
        relay.ears.vote_by(Rule { marks, needs_ear3: |_: Lang, _: &[Word<'_>], _: &[Word<'_>]| false });
    }
    let mut app = App::with(&relay, CALL, with_file(1, "p_1", 1)).await;
    app.pass(300).await;
    relay.stage.does("assemblyai-sync", says(offer.1, offer.2));
    relay.stage.does("gpt-transcribe", says(200, offer.2));
    app.line_of(Side::Them, OFFER, "en", offer.0).await;
    app.pass(A_MOMENT).await;
    later(&mut app, 8_000).await;
    app.command("agreed.read_back", json!({})).await;
    app.pass(100).await;
    for (side, text, (unsure, after, wrote)) in [(Side::Me, OFFER, read), (Side::Them, YES, yes)] {
        relay.stage.does("assemblyai-sync", says(after, wrote));
        relay.stage.does("gpt-transcribe", says(200, wrote));
        app.line_of(side, text, "en", unsure).await;
        app.pass(A_MOMENT).await;
    }
    later(&mut app, 10_000).await;
    let in_doubt = |(_, message): &(u64, Value)| (message["type"] == "fact.unsure").then(|| message["data"]["line"]["id"].as_str().unwrap_or("?").to_owned());
    let told = Told { windows: told(&app), saved: server.saved().into_iter().map(without_the_times).collect(), tries: server.tries.load(Ordering::SeqCst) };
    (told, app.seen.iter().filter_map(in_doubt).collect())
}

/// A mark of the ears' vote is a hint beside a word, and no rule of Madad reads it: the relay hands a line to its rules without such
/// marks, and the app's keeper takes no proof away because of one. So the deal is the deal of the switch "off", on the screen and
/// at the server: the offer, the reading back, the yes, the green card, and what is saved. Here the stand-in rule marks the first,
/// the second or the third word of every line: "The", "website" and "is" beside the price in the offer and in what our user reads
/// back, "that" and "works." behind the yes. The price and the yes are today's, and the vote leaves them alone.
#[tokio::test]
async fn a_mark_of_the_ears_vote_on_an_ordinary_word_changes_nothing_of_a_deal() {
    let (off, doubts) = deal(WordMarks::Off, None, ALIKE).await;
    assert_eq!((off.windows.last().map(String::as_str), off.saved.len(), off.tries, doubts.len()), (Some("card 9 \"green\""), 1, 1, 0), "{off:#?}");
    let marked: [(Votes, &[&str]); 3] =
        [(on_word::<0>, &["them-1", "me-1"]), (on_word::<1>, &["them-1", "me-1", "them-2"]), (on_word::<2>, &["them-1", "me-1", "them-2"])];
    for (k, (rule, lines)) in marked.into_iter().enumerate() {
        let (on, doubts) = deal(WordMarks::AsToday, Some(rule), ALIKE).await;
        assert_eq!(doubts, lines, "word {k}: the marks are on the screen");
        assert_eq!(on, off, "word {k}");
    }
}

/// The same with the rule of the product, and an ear that writes one ordinary word of a line in another way: in the offer, in what
/// our user reads back, where the second ear is late as well, and behind the yes. With the switch on, the word has its mark, and
/// the deal is that of the switch "off" with the same ears. Also in the position "every line", where the third ear hears the other
/// side's lines too and writes what the second one wrote.
#[tokio::test]
async fn a_word_that_an_ear_wrote_in_another_way_changes_nothing_of_a_deal() {
    const WAS: &str = "The website was 5,000 riyals.";
    let cases = [
        ("in the offer", "them-1", [("", 1_300, WAS), ALIKE[1], ALIKE[2]]),
        ("in what our user reads back", "me-1", [ALIKE[0], ("", 1_300, WAS), ALIKE[2]]),
        ("behind the yes", "them-2", [ALIKE[0], ALIKE[1], ("", 1_300, "Yes, that walks.")]),
    ];
    for (name, line, heard) in cases {
        let (off, doubts) = deal(WordMarks::Off, None, heard).await;
        assert!(doubts.is_empty(), "{name}: today nobody doubts the word: {doubts:?}");
        for position in [WordMarks::AsToday, WordMarks::EveryLine] {
            let (on, doubts) = deal(position, None, heard).await;
            assert_eq!(doubts, [line], "{name}, {position:?}: the mark is on the screen");
            assert_eq!(on, off, "{name}, {position:?}");
        }
    }
}

// ---- "Listen again" on a word with a mark of the ears' vote ----

/// It comes up in the call that this payment is late.
const LOGO: &str = "The logo payment is coming.";
const LOGO_IN_ARABIC: &str = "دفعة الشعار في الطريق.";
const EVERY_LINE: &[WordMarks] = &[WordMarks::EveryLine];

/// No answer comes any more.
fn never() -> Does {
    says(600_000, "")
}

/// A call in which the stand-in rule marks the same word of every line, or with the switch "off", where that word is a plain one. Our user
/// may have a word heard again, and in the file stands a promise that is late.
struct Talk {
    position: WordMarks,
    marks: Votes,
    relay: Relay,
    /// The one behind this relay last.
    servers: Vec<Arc<Server>>,
    app: App,
}

impl Talk {
    async fn begins(position: WordMarks, marks: Votes) -> Talk {
        let (relay, server) = Talk::world(position, marks).await;
        let mut app = App::with(&relay, CALL, Talk::ticket(1)).await;
        app.pass(300).await;
        Talk { position, marks, relay, servers: vec![server], app }
    }

    async fn world(position: WordMarks, marks: Votes) -> (Relay, Arc<Server>) {
        let (relay, server) = world_of(|config| {
            config.ears.word_marks = position;
            config.ears.engines.get_mut("assemblyai-sync").expect("its settings").opted_out = true;
        })
        .await;
        server.is_owed.store(true, Ordering::SeqCst);
        relay.keys(&["assemblyai", "openai"]);
        relay.ears.vote_by(Rule { marks, needs_ear3: |_: Lang, _: &[Word<'_>], _: &[Word<'_>]| false });
        (relay, server)
    }

    fn ticket(n: u64) -> CallClaims {
        CallClaims { rights: Some(["ear2", "again", "checks", "agreed"].map(str::to_owned).to_vec()), ..with_file(n, "p_1", 1) }
    }

    /// The call goes on with a relay that was never in it.
    async fn moves(&mut self) {
        let (relay, server) = Talk::world(self.position, self.marks).await;
        if newest(&self.app, "agreed.changed").is_some() {
            self.app.moves_to(&relay, &Talk::ticket(2)).await;
        } else {
            self.app.moves_without_a_deal(&relay, &Talk::ticket(2)).await;
        }
        self.app.pass(300).await;
        self.relay = relay;
        self.servers.push(server);
    }

    /// What both ears do from now on.
    fn ears(&self, does: Does) {
        self.relay.stage.does("assemblyai-sync", does);
        self.relay.stage.does("gpt-transcribe", does);
    }

    /// A line that all ears hear alike, and the moment behind it.
    async fn says(&mut self, side: Side, text: &'static str) {
        self.ears(says(300, text));
        self.app.line_of(side, text, "en", "").await;
        self.app.pass(A_MOMENT).await;
    }

    /// The other side names the price, and our user reads it back.
    async fn offers(&mut self) {
        self.says(Side::Them, OFFER).await;
        later(&mut self.app, 8_000).await;
        self.reads_back().await;
    }

    async fn reads_back(&mut self) {
        self.app.command("agreed.read_back", json!({})).await;
        self.app.pass(100).await;
        self.says(Side::Me, OFFER).await;
        self.has("waiting_them", "our user has read it back");
    }

    async fn agree(&mut self) {
        self.offers().await;
        self.says(Side::Them, YES).await;
        self.has("agreed", "both have said yes");
    }

    /// Our user has a word of this line heard again, or without a word the whole line.
    async fn taps(&mut self, line: &str, word: Option<&str>) {
        self.relay.stage.who();
        let mut about = json!({"line_id": line});
        if let Some(word) = word {
            let from = self.line(line)["shown"]["text"].as_str().and_then(|text| text.find(word)).expect("the word");
            about["at"] = json!([from, from + word.len()]);
        }
        self.app.command("line.listen_again", about).await;
        self.app.pass(100).await;
    }

    /// The translation of an old line comes.
    async fn is_translated(&mut self, line: &str, text: &str) {
        let made_from = self.line(line)["shown"]["text"].clone();
        self.app.put("translation", json!({"line_id": line, "made_from": made_from, "text": text, "by": "a-model"})).await;
        self.app.pass(300).await;
    }

    /// This line as the windows have it.
    fn line(&self, id: &str) -> &Value {
        let mut lines = self.app.seen.iter().rev().filter_map(|(_, message)| message.pointer("/data/line"));
        lines.find(|line| line["id"] == id).expect("the line")
    }

    /// The states of the words in doubt that this line has or had.
    fn words(&self, line: &str) -> Vec<&str> {
        let facts = self.line(line)["facts"].as_array().into_iter().flatten();
        facts.filter(|fact| fact["kind"] == "word").map(|fact| fact["state"].as_str().expect("a state")).collect()
    }

    /// The same of the only one.
    fn word(&self, line: &str) -> &str {
        let words = self.words(line);
        assert_eq!(words.len(), 1, "{:?}: {words:?}", self.position);
        words[0]
    }

    /// The ears' vote is over, and the relay has sent its mark for a word of this line. With the switch "off" nobody votes.
    fn has_voted(&self, line: &str) {
        let marks = self.app.results.iter().filter(|result| result["line_id"] == line && result["data"]["vote"] == true && result["data"]["by"] == "ears");
        assert_eq!(marks.count(), usize::from(self.position != WordMarks::Off), "{:?}: the vote is over", self.position);
    }

    /// The deal on the screen.
    fn has(&self, deal: &str, when: &str) {
        assert_eq!(state(&self.app), deal, "{:?}: {when}", self.position);
    }

    fn saved(&self) -> Vec<Value> {
        self.servers.iter().flat_map(|server| server.saved()).map(without_the_times).collect()
    }

    fn tries(&self) -> usize {
        self.servers.iter().map(|server| server.tries.load(Ordering::SeqCst)).sum()
    }
}

/// The same talk with the switch "off" and in these positions of it. In the end the windows and the server have the same.
async fn as_with_off(positions: &[WordMarks], marks: Votes, talk: impl AsyncFn(&mut Talk)) -> Told {
    let mut off = None;
    for position in [&[WordMarks::Off], positions].concat() {
        let mut now = Talk::begins(position, marks).await;
        talk(&mut now).await;
        let now = Told { windows: told(&now.app), saved: now.saved(), tries: now.tries() };
        assert_eq!(&now, off.get_or_insert_with(|| Told { windows: now.windows.clone(), saved: now.saved.clone(), tries: now.tries }), "{position:?}");
    }
    off.expect("the talk with the switch off")
}

/// Both have said yes, and our user has the marked word of the yes heard again. That is a doubt of their own and no quiet hint any more:
/// nothing is agreed from the tap on, as with a word without a mark and the switch "off". Whatever the ears answer, nobody has said yes since,
/// so it does not come back by itself, and nothing goes to the server.
async fn the_word_of_the_yes_is_heard_again(answer: Does, ends: &str) {
    as_with_off(EVERY_LINE, on_word::<2>, async |talk: &mut Talk| {
        talk.agree().await;
        talk.ears(answer);
        talk.taps("them-2", Some("works")).await;
        talk.has("draft", "from the tap on");
        talk.app.pass(1_000).await;
        talk.has("draft", "an answer that is fast has come");
        // The keeper waits no longer than six seconds.
        for ms in [6_000, 4_000, 20_000] {
            later(&mut talk.app, ms).await;
            talk.has("draft", "nobody has said yes since");
        }
        assert_eq!(talk.word("them-2"), ends, "{:?}", talk.position);
        let mut asked = talk.relay.stage.who();
        asked.sort_unstable();
        assert_eq!(asked, ["assemblyai-sync", "gpt-transcribe"], "{:?}: each ear hears it once", talk.position);
        assert_eq!(talk.tries(), 0, "{:?}", talk.position);
    })
    .await;
}

#[tokio::test]
async fn a_marked_word_of_the_yes_that_is_heard_again_and_never_answered_takes_the_deal_back() {
    the_word_of_the_yes_is_heard_again(never(), "unsure").await;
}

#[tokio::test]
async fn a_marked_word_of_the_yes_that_is_heard_the_same_again_takes_the_deal_back() {
    the_word_of_the_yes_is_heard_again(says(300, YES), "clear").await;
}

#[tokio::test]
async fn a_marked_word_of_the_yes_that_is_heard_as_another_word_takes_the_deal_back() {
    the_word_of_the_yes_is_heard_again(says(300, "Yes, that walks."), "clear").await;
}

#[tokio::test]
async fn a_marked_word_of_the_yes_whose_answer_comes_too_late_takes_the_deal_back() {
    the_word_of_the_yes_is_heard_again(says(8_000, YES), "unsure").await;
}

#[tokio::test]
async fn a_marked_word_of_the_yes_that_no_ear_can_hear_again_takes_the_deal_back() {
    the_word_of_the_yes_is_heard_again(fails(100, EngineError::Network), "unsure").await;
}

/// The other position of the switch that shows marks. And the way to the deal is open: a new reading back and a new yes.
#[tokio::test]
async fn a_new_yes_counts_after_a_marked_word_of_the_old_one_was_heard_again() {
    let told = as_with_off(&[WordMarks::AsToday, WordMarks::EveryLine], on_word::<2>, async |talk: &mut Talk| {
        talk.agree().await;
        talk.ears(never());
        talk.taps("them-2", Some("works")).await;
        talk.has("draft", "from the tap on");
        talk.reads_back().await;
        talk.says(Side::Them, YES).await;
        talk.has("agreed", "they have said yes once more");
        later(&mut talk.app, 10_000).await;
        has_saved(&talk.servers[0], 1).await;
    })
    .await;
    assert_eq!(told.tries, 1);
}

/// Two taps, and one on the word of a yes that no deal stands on any more.
#[tokio::test]
async fn every_tap_on_a_marked_word_of_the_yes_that_counts_takes_the_deal_back() {
    as_with_off(EVERY_LINE, on_word::<2>, async |talk: &mut Talk| {
        talk.agree().await;
        talk.ears(says(300, YES));
        talk.taps("them-2", Some("works")).await;
        talk.has("draft", "the first tap");
        talk.app.pass(A_MOMENT).await;
        assert_eq!(talk.word("them-2"), "clear", "{:?}", talk.position);
        talk.reads_back().await;
        talk.says(Side::Them, YES).await;
        talk.has("agreed", "they have said yes once more");

        talk.taps("them-2", Some("works")).await;
        talk.app.pass(A_MOMENT).await;
        talk.has("agreed", "nothing stands on the old yes");

        talk.ears(never());
        for tap in ["the word of the new yes", "the same word once more"] {
            talk.taps("them-3", Some("works")).await;
            talk.has("draft", tap);
        }
        for _ in 0..3 {
            later(&mut talk.app, 7_000).await;
            talk.has("draft", "nobody has said yes since");
        }
        assert_eq!(talk.tries(), 0, "{:?}", talk.position);
    })
    .await;
}

/// The word of the old yes is still being heard again while our user reads the price back and the other side says yes once more.
#[tokio::test]
async fn an_answer_for_the_old_yes_does_not_touch_the_new_one() {
    let told = as_with_off(EVERY_LINE, on_word::<2>, async |talk: &mut Talk| {
        talk.agree().await;
        talk.ears(says(4_500, "Yes, that walks."));
        talk.taps("them-2", Some("works")).await;
        talk.has("draft", "from the tap on");
        talk.app.command("agreed.read_back", json!({})).await;
        talk.ears(says(300, OFFER));
        talk.app.line_of(Side::Me, OFFER, "en", "").await;
        talk.app.pass(800).await;
        talk.has("waiting_them", "read back");
        assert_eq!(talk.word("them-2"), "checking", "{:?}: nobody has answered yet", talk.position);
        talk.says(Side::Them, YES).await;
        assert_eq!(talk.line("them-2")["shown"]["text"], "Yes, that walks.", "{:?}: now it is answered", talk.position);
        talk.has("agreed", "they have said yes once more");
        later(&mut talk.app, 10_000).await;
        has_saved(&talk.servers[0], 1).await;
        talk.has("agreed", "to the end");
    })
    .await;
    assert_eq!(told.tries, 1);
}

/// Without a word of the line the app chooses what is heard again: the word with the mark, or with the switch "off" the word that the live
/// engine is the least sure of.
#[tokio::test]
async fn a_whole_line_with_the_yes_that_is_heard_again_takes_the_deal_back() {
    as_with_off(EVERY_LINE, on_word::<2>, async |talk: &mut Talk| {
        talk.agree().await;
        talk.ears(never());
        talk.taps("them-2", None).await;
        talk.has("draft", "from the tap on");
        for _ in 0..3 {
            later(&mut talk.app, 7_000).await;
            talk.has("draft", "nobody has said yes since");
        }
        assert_eq!(talk.tries(), 0, "{:?}", talk.position);
    })
    .await;
}

/// The word that names what the price is for, in the line with the offer.
#[tokio::test]
async fn a_marked_name_in_the_offer_that_is_heard_again_takes_the_deal_back() {
    as_with_off(EVERY_LINE, on_word::<1>, async |talk: &mut Talk| {
        talk.agree().await;
        talk.ears(never());
        talk.taps("them-1", Some("website")).await;
        talk.has("draft", "from the tap on");
        for _ in 0..3 {
            later(&mut talk.app, 7_000).await;
            talk.has("draft", "nobody has said yes since");
        }
        assert_eq!(talk.tries(), 0, "{:?}", talk.position);
    })
    .await;
}

/// However that ends, and also when what the app said of the tap was lost on the way: a relay that sends nothing with a word in doubt in it must
/// not leave the deal on the screen.
#[tokio::test]
async fn a_marked_name_in_the_offer_takes_the_deal_back_however_the_listening_ends() {
    for (what, answer, has_keys, is_lost) in [
        ("no ear can hear it", fails(0, EngineError::Network), true, false),
        ("no engine can be asked", never(), false, false),
        ("the ears hear another word", says(300, "webcam"), true, false),
        ("the ears hear the same", says(300, OFFER), true, false),
        ("the tap is lost, and nobody answers", never(), true, true),
        ("the tap is lost, and no engine can be asked", never(), false, true),
    ] {
        as_with_off(&[WordMarks::AsToday, WordMarks::EveryLine], on_word::<1>, async |talk: &mut Talk| {
            talk.agree().await;
            talk.ears(answer);
            if !has_keys {
                talk.relay.keys(&[]);
            }
            if is_lost {
                talk.app.held = Some(Vec::new());
            }
            talk.taps("them-1", Some("website")).await;
            for (_, out) in talk.app.held.take().into_iter().flatten().filter(|(_, out)| matches!(out, Out::Do(_))) {
                talk.app.give(vec![out]).await;
            }
            talk.app.pass(300).await;
            talk.has("draft", what);
            for _ in 0..3 {
                later(&mut talk.app, 7_000).await;
                talk.has("draft", what);
            }
            assert_eq!(talk.tries(), 0, "{:?}: {what}", talk.position);
        })
        .await;
    }
}

/// The other lines and moments of a deal in which our user can tap: what they read back themselves, and when the server has the deal already.
#[tokio::test]
async fn a_marked_word_of_the_reading_back_that_is_heard_again_is_a_plain_word_of_it() {
    as_with_off(EVERY_LINE, on_word::<1>, async |talk: &mut Talk| {
        talk.agree().await;
        talk.ears(never());
        talk.taps("me-1", Some("website")).await;
        for _ in 0..3 {
            later(&mut talk.app, 7_000).await;
        }
        talk.app.pass(300).await;
    })
    .await;
}

#[tokio::test]
async fn a_marked_word_of_a_yes_that_the_server_has_is_heard_again_as_a_plain_word() {
    as_with_off(EVERY_LINE, on_word::<2>, async |talk: &mut Talk| {
        talk.agree().await;
        later(&mut talk.app, 10_000).await;
        has_saved(&talk.servers[0], 1).await;
        talk.ears(never());
        talk.taps("them-2", Some("works")).await;
        talk.has("draft", "from the tap on");
        for _ in 0..3 {
            later(&mut talk.app, 7_000).await;
            talk.has("draft", "nobody has said yes since");
        }
        let saved = has_saved(&talk.servers[0], 2).await;
        let points: Vec<usize> = saved.iter().map(|saved| saved["items"].as_array().expect("the points").len()).collect();
        assert_eq!(points, [1, 0], "{:?}: what the server has is taken back", talk.position);
    })
    .await;
}

/// While the word is heard again, our user says themselves that it is right. That settles the word, and it is no yes of the other side.
#[tokio::test]
async fn a_marked_word_that_our_user_settles_themselves_is_no_new_yes() {
    as_with_off(EVERY_LINE, on_word::<2>, async |talk: &mut Talk| {
        talk.agree().await;
        talk.ears(never());
        talk.taps("them-2", Some("works")).await;
        talk.has("draft", "from the tap on");
        let fact_id = newest(&talk.app, "fact.checking").expect("it is heard again")["fact_id"].clone();
        talk.app.command("fact.pick", json!({"line_id": "them-2", "fact_id": fact_id, "reading": 0})).await;
        talk.app.pass(300).await;
        assert_eq!(talk.word("them-2"), "clear", "{:?}", talk.position);
        talk.has("draft", "our user has settled it");
        later(&mut talk.app, 20_000).await;
        talk.has("draft", "nobody has said yes since");
        assert_eq!(talk.tries(), 0, "{:?}", talk.position);
    })
    .await;
}

/// Our user is faster than the vote: they have the word heard again while the second ear still hears the line with the yes for the first time.
/// The mark of the vote comes in the middle of that, and the keeper leaves it out, for the word is taken. Then it turns out that each of the three
/// ears has another word there. So a judge is asked, and the word stays our user's doubt until it has answered.
async fn a_word_is_heard_again_before_the_vote(judge: Option<Says>, ends: &str) {
    as_with_off(EVERY_LINE, on_word::<2>, async |talk: &mut Talk| {
        talk.relay.keys(&["assemblyai", "openai", "gemini"]);
        talk.offers().await;
        talk.ears(says(2_000, YES));
        talk.app.line_of(Side::Them, YES, "en", "").await;
        talk.app.pass(1_200).await;
        talk.relay.stage.does("assemblyai-sync", says(2_500, "Yes, that walks."));
        // In the position "every line" the third ear hears the line as well, once the second one has answered.
        talk.relay.stage.does_first("gpt-transcribe", &[says(2_500, "Yes, that hurts."), says(300, YES)]);
        talk.relay.stage.judge_says(if judge.is_some() { 1_500 } else { 600_000 }, judge.unwrap_or(Says::CannotTell));
        talk.taps("them-2", Some("works")).await;
        talk.app.pass(2_000).await;
        talk.has_voted("them-2");
        assert_eq!(talk.relay.stage.judged().len(), 0, "{:?}: the vote is first", talk.position);
        talk.has("waiting_them", "the word is being heard");
        let mut waited = 0;
        while talk.relay.stage.judged().is_empty() && waited < 3_000 {
            talk.app.pass(50).await;
            waited += 50;
        }
        talk.app.pass(300).await;
        assert_eq!((talk.relay.stage.judged().len(), talk.word("them-2")), (1, "checking"), "{:?}: the judge hears it", talk.position);
        talk.has("waiting_them", "nobody knows yet what they said");
        talk.app.pass(1_500).await;
        later(&mut talk.app, 6_000).await;
        talk.has(ends, "it is over");
        later(&mut talk.app, 10_000).await;
        talk.app.pass(300).await;
        talk.has(ends, "to the end");
        assert_eq!(talk.tries(), usize::from(ends == "agreed"), "{:?}: the server gets what is agreed, and nothing else", talk.position);
    })
    .await;
}

#[tokio::test]
async fn a_word_of_the_yes_that_was_heard_again_before_the_vote_is_a_doubt_until_it_is_settled() {
    a_word_is_heard_again_before_the_vote(Some(Says::Reading("works")), "agreed").await;
}

#[tokio::test]
async fn a_word_of_the_yes_that_was_heard_again_before_the_vote_and_not_settled_makes_no_deal() {
    a_word_is_heard_again_before_the_vote(None, "waiting_them").await;
}

/// Our user has two words of the yes heard again: a plain one before the vote, and then the one that the vote marked. What the app says of the
/// second tap is lost on the way to the relay, as the app leaves out texts that wait for too long. The first word is settled, and the yes does not
/// count all the same, because of the other word.
async fn a_tap_is_lost_on_the_way(but_not_its_job: bool, second: [&str; 2]) {
    as_with_off(EVERY_LINE, on_word::<2>, async |talk: &mut Talk| {
        talk.offers().await;
        talk.ears(says(2_000, YES));
        talk.app.line_of(Side::Them, YES, "en", "").await;
        talk.app.pass(1_200).await;
        talk.relay.stage.does("assemblyai-sync", says(3_500, YES));
        talk.relay.stage.does_first("gpt-transcribe", &[says(3_500, YES), says(300, YES)]);
        talk.taps("them-2", Some("that")).await;
        talk.app.pass(2_000).await;
        talk.has_voted("them-2");
        talk.app.held = Some(Vec::new());
        talk.taps("them-2", Some("works")).await;
        let lost = talk.app.held.take().expect("what the app said of the tap");
        talk.has("waiting_them", "both words are being heard");
        assert_eq!(talk.words("them-2"), ["checking", "checking"], "{:?}", talk.position);
        if but_not_its_job {
            // And no engine can be asked now, so the doubt is over at once.
            talk.relay.keys(&[]);
            for (_, out) in lost.into_iter().filter(|(_, out)| matches!(out, Out::Do(_))) {
                talk.app.give(vec![out]).await;
            }
            talk.app.pass(300).await;
        }
        let mut waited = 0;
        while talk.words("them-2")[0] == "checking" && waited < 3_000 {
            talk.app.pass(50).await;
            waited += 50;
        }
        talk.app.pass(100).await;
        assert_eq!(talk.words("them-2"), ["clear", second[0]], "{:?}: the first word is settled", talk.position);
        talk.has("waiting_them", "the other word is not");
        for _ in 0..3 {
            later(&mut talk.app, 7_000).await;
            talk.has("waiting_them", "nobody could hear it again");
        }
        assert_eq!(talk.words("them-2"), ["clear", second[1]], "{:?}", talk.position);
        assert_eq!(talk.tries(), 0, "{:?}", talk.position);
    })
    .await;
}

/// By the line that the app says with the first word, the other one is being heard again. So it is no quiet hint any more.
#[tokio::test]
async fn a_tap_on_a_marked_word_that_was_lost_on_the_way_is_known_from_the_line() {
    a_tap_is_lost_on_the_way(false, ["checking", "unsure"]).await;
}

/// The other word is in doubt as a mark is that nobody has touched. Only the job says that our user wanted it heard again.
#[tokio::test]
async fn a_tap_on_a_marked_word_of_which_only_the_job_comes_is_known_from_the_job() {
    a_tap_is_lost_on_the_way(true, ["unsure", "unsure"]).await;
}

/// The relay is another one in the middle of the call. The vote of before marked a word of a line whose translation comes only now, and by
/// that translation the app tells the mark from a doubt. So the card about the late promise comes back, as with the switch "off".
#[tokio::test]
async fn a_relay_that_begins_in_the_call_takes_a_mark_of_before_for_no_doubt_in_its_cards() {
    let told = as_with_off(EVERY_LINE, on_word::<1>, async |talk: &mut Talk| {
        talk.says(Side::Them, LOGO).await;
        talk.moves().await;
        talk.app.pass(3_000).await;
        talk.is_translated("them-1", LOGO_IN_ARABIC).await;
        // Twenty seconds behind the first one there is room for a card.
        later(&mut talk.app, 10_000).await;
        later(&mut talk.app, 7_000).await;
    })
    .await;
    let cards: Vec<&String> = told.windows.iter().filter(|word| word.starts_with("card") || word.starts_with("check.gone")).collect();
    assert_eq!(cards, ["card 5 \"amber\"", "check.gone \"expired\"", "card 5 \"amber\""], "{told:#?}");
}

/// The same when our user had the marked word heard again before, and nobody could hear it: that is a doubt, for the new relay too.
#[tokio::test]
async fn a_relay_that_begins_in_the_call_takes_no_doubt_for_a_mark() {
    let told = as_with_off(EVERY_LINE, on_word::<1>, async |talk: &mut Talk| {
        talk.says(Side::Them, LOGO).await;
        talk.ears(fails(100, EngineError::Network));
        talk.taps("them-1", Some("logo")).await;
        talk.app.pass(500).await;
        assert_eq!(talk.word("them-1"), "unsure", "{:?}", talk.position);
        talk.moves().await;
        talk.app.pass(2_000).await;
        talk.is_translated("them-1", LOGO_IN_ARABIC).await;
        later(&mut talk.app, 10_000).await;
        later(&mut talk.app, 7_000).await;
    })
    .await;
    let cards: Vec<&String> = told.windows.iter().filter(|word| word.starts_with("card") || word.starts_with("check.gone")).collect();
    assert_eq!(cards, ["card 5 \"amber\"", "check.gone \"fact_changed\""], "{told:#?}");
}

/// Our user has a marked word of the offer heard again before anything is read back, and it does not get clear. The app's keeper takes no offer
/// whose own words are in doubt, but it still knows this one as a quiet mark. So the relay does not send what stands on such a word: no offer
/// comes back to the screen, and without one nothing is read back and nothing is agreed, as with the switch "off". It is the same for a relay
/// that begins behind the tap.
#[tokio::test]
async fn a_marked_word_of_the_offer_that_is_heard_again_before_the_reading_back_makes_no_deal() {
    for (what, answer, wait, moves) in [
        ("while the ears listen", never(), 300, false),
        ("when nobody has answered", never(), 9_000, false),
        ("when no ear can hear it", fails(100, EngineError::Network), 9_000, false),
        ("when the ears hear another word", says(300, "webcam"), 9_000, false),
        ("with a relay that begins behind it", never(), 9_000, true),
    ] {
        let told = as_with_off(&[WordMarks::AsToday, WordMarks::EveryLine], on_word::<1>, async |talk: &mut Talk| {
            talk.says(Side::Them, OFFER).await;
            talk.has_voted("them-1");
            talk.ears(answer);
            talk.taps("them-1", Some("website")).await;
            talk.app.pass(wait).await;
            if moves {
                talk.moves().await;
            }
            talk.app.command("agreed.read_back", json!({})).await;
            talk.app.pass(100).await;
            for (side, text) in [(Side::Me, OFFER), (Side::Them, YES)] {
                talk.says(side, text).await;
                talk.has("draft", what);
            }
            later(&mut talk.app, 12_000).await;
            talk.has("draft", what);
        })
        .await;
        assert!(!told.windows.iter().any(|word| word.starts_with("card 9")), "{what}: {told:#?}");
    }
}

/// And when nobody touches the marked word of the offer, the deal is that of the switch "off": the relay holds nothing back because of a mark.
#[tokio::test]
async fn a_marked_word_of_the_offer_that_nobody_touches_holds_nothing_back() {
    let told = as_with_off(&[WordMarks::AsToday, WordMarks::EveryLine], on_word::<1>, async |talk: &mut Talk| {
        talk.agree().await;
        later(&mut talk.app, 12_000).await;
        talk.has("agreed", "to the end");
    })
    .await;
    assert_eq!((told.tries, told.windows.last().map(String::as_str)), (1, Some("card 9 \"green\"")), "{told:#?}");
}

/// The website is agreed, and right behind their yes our user names a price for the hosting as well. They have the marked word of that
/// one heard again, and no ear can: the offer is in doubt, and it stays so.
async fn agrees_beside_an_offer_in_doubt(talk: &mut Talk) {
    talk.agree().await;
    talk.says(Side::Me, HOSTING).await;
    talk.ears(fails(50, EngineError::Network));
    talk.taps("me-2", Some("hosting")).await;
    talk.app.pass(400).await;
    assert_ne!(talk.word("me-2"), "clear", "{:?}: nobody has heard it", talk.position);
    let at = format!("{:?}: {:#?}", talk.position, told(&talk.app));
    assert_eq!((agreed_on(&talk.app), offered(&talk.app)), (vec!["t-website"], vec![]), "{at}");
}

/// The points that the windows show as agreed, and those with an offer that is open.
fn agreed_on(app: &App) -> Vec<&str> {
    rows(app).iter().filter(|item| item.get("deal").is_some()).filter_map(|item| item["topic"]["id"].as_str()).collect()
}

fn offered(app: &App) -> Vec<&str> {
    rows(app).iter().filter(|item| item.get("offer").is_some()).filter_map(|item| item["topic"]["id"].as_str()).collect()
}

/// What takes a deal back goes out at once, whatever else is in doubt: all points go in one message, and only the one in doubt is left out of it.
#[tokio::test]
async fn a_deal_is_taken_back_also_while_another_offer_is_in_doubt() {
    for says_no in [false, true] {
        as_with_off(&[WordMarks::AsToday, WordMarks::EveryLine], on_word::<1>, async |talk: &mut Talk| {
            agrees_beside_an_offer_in_doubt(talk).await;
            if says_no {
                talk.says(Side::Them, "No, wait.").await;
            } else {
                talk.ears(never());
                talk.taps("them-2", Some("that")).await;
            }
            talk.app.pass(300).await;
            for _ in 0..3 {
                let at = format!("{:?}, says no: {says_no}: {:#?}", talk.position, told(&talk.app));
                assert_eq!((agreed_on(&talk.app), offered(&talk.app)), (vec![], vec!["t-website"]), "{at}");
                talk.has("draft", "nothing is agreed any more");
                later(&mut talk.app, 7_000).await;
            }
        })
        .await;
    }
}

/// The offer that was left out comes again when its word is settled. Nobody has said yes to it, so it is an offer and no more.
#[tokio::test]
async fn an_offer_that_was_in_doubt_comes_again_when_its_word_is_settled() {
    as_with_off(&[WordMarks::AsToday, WordMarks::EveryLine], on_word::<1>, async |talk: &mut Talk| {
        agrees_beside_an_offer_in_doubt(talk).await;
        later(&mut talk.app, 8_000).await;
        assert_eq!(talk.word("me-2"), "unsure", "{:?}: nobody has heard it", talk.position);
        talk.ears(says(2_000, HOSTING));
        talk.taps("me-2", Some("hosting")).await;
        assert_eq!((talk.word("me-2"), offered(&talk.app)), ("checking", vec![]), "{:?}", talk.position);
        talk.app.pass(3_000).await;
        assert_eq!(talk.word("me-2"), "clear", "{:?}", talk.position);
        let at = format!("{:?}: {:#?}", talk.position, told(&talk.app));
        assert_eq!((agreed_on(&talk.app), offered(&talk.app)), (vec!["t-website"], vec!["t-hosting"]), "{at}");
        talk.has("draft", "the hosting is open");
    })
    .await;
}

/// The windows and the server have the same points as agreed, and the windows these offers.
async fn is_everywhere(talk: &Talk, state: &str, deals: &[&str], offers: &[&str], when: &str) {
    is_in_the_windows(talk, state, deals, offers, when);
    is_at_the_server(talk, deals, when).await;
}

fn is_in_the_windows(talk: &Talk, state: &str, deals: &[&str], offers: &[&str], when: &str) {
    talk.has(state, when);
    let at = format!("{:?}, {when}: {:#?}", talk.position, told(&talk.app));
    assert_eq!((agreed_on(&talk.app), offered(&talk.app)), (deals.to_vec(), offers.to_vec()), "{at}");
}

async fn is_at_the_server(talk: &Talk, deals: &[&str], when: &str) {
    let until = Instant::now() + Duration::from_secs(8);
    let newest = || talk.servers[0].saved().last().map(|saved| topics(&saved["items"]).into_iter().map(str::to_owned).collect::<Vec<_>>());
    while newest().is_none_or(|saved| saved != deals) && Instant::now() < until {
        tokio::time::sleep(Duration::from_millis(20)).await;
    }
    assert_eq!(newest().unwrap_or_default(), deals, "{:?}, {when}: the server", talk.position);
}

/// They agree on the hosting too, or not, and the server has it.
async fn agree_and_save(talk: &mut Talk, with_hosting: bool) -> &'static [&'static str] {
    talk.agree().await;
    later(&mut talk.app, 10_000).await;
    is_everywhere(talk, "agreed", &["t-website"], &[], "the website").await;
    if !with_hosting {
        return &["t-website"];
    }
    talk.says(Side::Them, HOSTING).await;
    talk.app.command("agreed.read_back", json!({})).await;
    talk.app.pass(100).await;
    talk.says(Side::Me, HOSTING).await;
    talk.says(Side::Them, YES).await;
    later(&mut talk.app, 10_000).await;
    is_everywhere(talk, "agreed", &["t-website", "t-hosting"], &[], "the hosting too").await;
    &["t-website", "t-hosting"]
}

/// Our user has an ordinary word of their own reading heard again. The rules keep the deal, so the windows and the server keep it at
/// every moment, whatever the ears hear. And the way back is open: the other side takes its yes back, that goes everywhere, and the same
/// price counts again with the next yes.
#[tokio::test]
async fn an_ordinary_word_of_the_reading_back_that_is_heard_again_takes_nothing_back() {
    for (what, answer, with_hosting) in [
        ("it is heard the same", says(1_000, OFFER), false),
        ("it is heard the same", says(1_000, OFFER), true),
        ("it is heard as another word", says(1_000, "Our"), false),
        ("it is heard as another word", says(1_000, "Our"), true),
        ("nobody answers", never(), false),
        ("no ear can hear it", fails(100, EngineError::Network), true),
    ] {
        as_with_off(&[WordMarks::AsToday, WordMarks::EveryLine], on_word::<0>, async |talk: &mut Talk| {
            let all = agree_and_save(talk, with_hosting).await;
            talk.ears(answer);
            talk.taps("me-1", Some("The")).await;
            is_everywhere(talk, "agreed", all, &[], &format!("{what}: from the tap on")).await;
            for ms in [2_000, 7_000] {
                talk.app.pass(1_200).await;
                later(&mut talk.app, ms).await;
                is_everywhere(talk, "agreed", all, &[], what).await;
            }
            if with_hosting {
                return;
            }
            talk.says(Side::Them, "No, wait.").await;
            is_everywhere(talk, "draft", &[], &["t-website"], &format!("{what}: they take it back")).await;
            later(&mut talk.app, 8_000).await;
            talk.reads_back().await;
            talk.says(Side::Them, YES).await;
            later(&mut talk.app, 10_000).await;
            is_everywhere(talk, "agreed", all, &[], &format!("{what}: the same price and a new yes")).await;
        })
        .await;
    }
}

/// The same with a word of the other side's offer. While anything of that line is in doubt, the checks take back what it said, and the rules
/// lose the deal. So it goes everywhere at once and does not come back by itself, and the same price counts again with the next yes. Of two
/// points the other one stays on the screen, in a draft, and the server has only what is agreed as a whole: nothing until that yes.
#[tokio::test]
async fn an_ordinary_word_of_the_offer_that_is_heard_again_takes_the_deal_back_everywhere() {
    for (what, answer, with_hosting) in [
        ("it is heard the same", says(1_000, OFFER), false),
        ("it is heard the same", says(1_000, OFFER), true),
        ("it is heard as another word", says(1_000, "Our"), false),
        ("nobody answers", never(), false),
    ] {
        as_with_off(&[WordMarks::AsToday, WordMarks::EveryLine], on_word::<0>, async |talk: &mut Talk| {
            let all = agree_and_save(talk, with_hosting).await;
            let stays = &all[1..];
            talk.ears(answer);
            talk.taps("them-1", Some("The")).await;
            is_in_the_windows(talk, "draft", stays, &["t-website"], &format!("{what}: from the tap on"));
            is_at_the_server(talk, &[], &format!("{what}: from the tap on")).await;
            for ms in [2_000, 7_000] {
                talk.app.pass(1_200).await;
                later(&mut talk.app, ms).await;
                is_in_the_windows(talk, "draft", stays, &["t-website"], what);
                is_at_the_server(talk, &[], what).await;
            }
            talk.reads_back().await;
            talk.says(Side::Them, YES).await;
            later(&mut talk.app, 10_000).await;
            is_everywhere(talk, "agreed", all, &[], &format!("{what}: the same price and a new yes")).await;
        })
        .await;
    }
}

/// The word that names what the price is for matters to the rules. With it the deal goes everywhere at once, a single point or one of two,
/// also while an ordinary word of the reading back is in doubt. The same price counts again with the next yes.
#[tokio::test]
async fn a_word_that_matters_takes_the_deal_back_everywhere_and_a_next_yes_counts() {
    for with_ordinary in [false, true] {
        as_with_off(&[WordMarks::AsToday, WordMarks::EveryLine], on_word::<1>, async |talk: &mut Talk| {
            agree_and_save(talk, false).await;
            talk.ears(never());
            if with_ordinary {
                talk.taps("me-1", Some("The")).await;
                is_everywhere(talk, "agreed", &["t-website"], &[], "an ordinary word").await;
            }
            talk.taps("them-1", Some("website")).await;
            assert_eq!(agreed_on(&talk.app), Vec::<&str>::new(), "{:?}", talk.position);
            talk.has("draft", "a word that matters");
            later(&mut talk.app, 8_000).await;
            let saved = has_saved(&talk.servers[0], 2).await;
            assert!(topics(&saved[1]["items"]).is_empty(), "{:?}", talk.position);

            talk.says(Side::Them, OFFER).await;
            later(&mut talk.app, 8_000).await;
            talk.reads_back().await;
            talk.says(Side::Them, YES).await;
            later(&mut talk.app, 10_000).await;
            is_everywhere(talk, "agreed", &["t-website"], &[], "the same price and a new yes").await;
        })
        .await;
    }
}

/// "What did I miss?" tells our user a line with a mark as it tells it with the switch "off", in the relay that has sent the mark and in one that
/// begins behind it. The app lays a doubt over the whole translation because of the mark, and Madad's rules read the line without the one and
/// without the other. When our user has the word heard again, the line is in doubt, and nobody tells it, with the switch "off" neither.
#[tokio::test]
async fn what_did_i_miss_tells_a_line_with_a_mark_that_nobody_has_touched() {
    for (what, moves, taps) in [("the same relay", false, false), ("a relay that begins in the call", true, false), ("heard again", false, true)] {
        let told = as_with_off(&[WordMarks::AsToday, WordMarks::EveryLine], on_word::<1>, async |talk: &mut Talk| {
            talk.says(Side::Them, OFFER).await;
            talk.has_voted("them-1");
            if moves {
                talk.moves().await;
            }
            let rights = ["ear2", "again", "checks", "agreed", "sentences"].map(str::to_owned).to_vec();
            talk.app.renew(&CallClaims { rights: Some(rights), ..Talk::ticket(3) }).await;
            if taps {
                talk.ears(never());
                talk.taps("them-1", Some("website")).await;
            }
            talk.is_translated("them-1", "الموقع 5,000 ريال.").await;
            talk.app.command("say.missed", json!({})).await;
            talk.app.pass(2_500).await;
        })
        .await;
        assert_eq!(told.windows.iter().any(|word| word == "sentence \"missed\""), !taps, "{what}: {told:#?}");
    }
}

/// Another record begins on the same connection, and the app names its lines and its words from the first one on again. What our user had heard
/// again in the record before says nothing about them.
#[tokio::test]
async fn a_word_that_was_heard_again_is_one_of_its_own_record_only() {
    let mut both = Vec::new();
    for position in [WordMarks::Off, WordMarks::EveryLine] {
        let mut talk = Talk::begins(position, on_word::<1>).await;
        talk.says(Side::Them, LOGO).await;
        talk.ears(fails(100, EngineError::Network));
        talk.taps("them-1", Some("logo")).await;
        talk.app.pass(500).await;
        assert_eq!(talk.word("them-1"), "unsure", "{position:?}: our user's own doubt");
        let mut talk = Talk { app: App::over(talk.app.socket, true, "c-2", 0).await, ..talk };
        talk.app.pass(300).await;
        talk.says(Side::Them, LOGO).await;
        talk.has_voted("them-1");
        later(&mut talk.app, 10_000).await;
        both.push(told(&talk.app));
    }
    assert_eq!(both[1], both[0]);
    assert_eq!(both[0].last().map(String::as_str), Some("card 5 \"amber\""), "the card of the second record: {both:#?}");
}

/// And the same with a deal: both said yes before the change, and the translation of the yes comes only now. The deal stays, and the server
/// gets it once.
#[tokio::test]
async fn a_relay_that_begins_behind_a_yes_with_a_mark_saves_the_deal_once() {
    let told = as_with_off(EVERY_LINE, on_word::<2>, async |talk: &mut Talk| {
        talk.agree().await;
        talk.moves().await;
        talk.is_translated("them-2", "نعم، هذا يناسبني.").await;
        talk.has("agreed", "with the new relay");
        later(&mut talk.app, 20_000).await;
        talk.app.pass(300).await;
        talk.has("agreed", "to the end");
    })
    .await;
    assert_eq!(told.tries, 1);
}
