//! "Agreed in the call" from end to end: the app with its real record sends lines and sound, the relay hears them a second time,
//! the checks say what a price is for, a yes after the reading makes the deal, and the server gets it. The engines, the model and
//! the server only pretend. The rules of a yes, and apps that lie, have their own tests beside the code. All words are invented.

mod common;
mod stage;

use std::sync::atomic::{AtomicUsize, Ordering};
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
use madad_sound::Side;
use serde_json::{Value, json};
use stage::{App, CALL, Relay, claims, relay_made, says};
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

/// It says of every number that it is a whole price: the 300 that of the hosting, and all others that of the website.
async fn model(body: String) -> String {
    // What was said before stands in the question too, and the newest line last.
    let topic = if body.rfind(HOSTING) > body.rfind("The website is") {
        "t-hosting"
    } else {
        "t-website"
    };
    let look = json!({"act": "offer", "use": "now", "facts": [{"f": "f1", "topic": topic, "is": "total", "use": "now", "better": "unknown", "covers": []}],
                      "includes": [], "open": [], "new_topics": [], "asks_me": false, "answer_from": "none"});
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
        .route("/api/internal/madad/calls/pack", post(pack))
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
