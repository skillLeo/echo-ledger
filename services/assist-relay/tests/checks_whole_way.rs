//! The checks from end to end: the recording app sends the lines of a call to the relay over its connection, the relay gets the
//! pack of the person's file from the server and asks a small model, and the cards come back. The server and the model only
//! pretend, on 127.0.0.1. All words, names and numbers here are invented.

mod common;
mod hearing;

use std::collections::HashMap;
use std::sync::atomic::{AtomicU64, AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};
use std::time::Duration;

use assist_relay::checks::look::{CostLine, Costs, MODEL};
use assist_relay::checks::run::Kit;
use assist_relay::config::{RelayConfig, Secret, Shared};
use assist_relay::hearing::ticket::CallClaims;
use assist_relay::hearing::{Calls, Until};
use assist_relay::internal::InternalApi;
use axum::body::Bytes;
use axum::extract::State as Of;
use axum::http::StatusCode;
use axum::response::{IntoResponse, Response};
use common::SECRET;
use hearing::{App, Engine, Relay, number, signed, signer, ticket};
use serde_json::{Value, json};
use tokio::io::DuplexStream;
use tokio::time::{Instant, sleep};

const KEY: &str = "made-up-key-of-the-checks";
/// From the moment a number is clear and known until its card is with the app.
const CARD_WITHIN: Duration = Duration::from_millis(300);
/// The relay has read all that was sent, and the answers that are on their way have come.
const A_MOMENT: Duration = Duration::from_millis(150);

const STORY: &str = include_str!("../../madad-checks/data/story.json");
const CALLS: [(&str, &str); 3] = [
    ("en", include_str!("../../../tools/madad-pretend-call/calls/story-en.jsonl")),
    ("ar", include_str!("../../../tools/madad-pretend-call/calls/story-ar.jsonl")),
    ("ur", include_str!("../../../tools/madad-pretend-call/calls/story-ur.jsonl")),
];

// ---- the pretend model

type Knows = Box<dyn Fn(&Value) -> Value + Send + Sync>;

struct Model {
    /// Its answer to the block `<call>`.
    knows: Knows,
    takes_ms: AtomicU64,
    asked: Mutex<Vec<String>>,
}

impl Model {
    fn times(&self) -> usize {
        self.asked.lock().unwrap().len()
    }
}

fn block(body: &Value, at: usize, name: &str) -> Value {
    let text = body["messages"][0]["content"][at]["text"].as_str().expect("a text");
    let (_, rest) = text.split_once(&format!("<{name}>\n")).expect("its beginning");
    let (block, _) = rest.split_once(&format!("\n</{name}>")).expect("its end");
    serde_json::from_str(block).expect("JSON")
}

async fn answer(Of(model): Of<Arc<Model>>, body: String) -> Response {
    let asked: Value = serde_json::from_str(&body).expect("JSON");
    model.asked.lock().unwrap().push(body);
    let text = (model.knows)(&block(&asked, 1, "call")).to_string();
    sleep(Duration::from_millis(model.takes_ms.load(Ordering::SeqCst))).await;
    let usage = json!({"input_tokens": 310, "cache_creation_input_tokens": 0, "cache_read_input_tokens": 2_400, "output_tokens": 75});
    json!({"id": "msg_1", "type": "message", "role": "assistant", "model": MODEL, "content": [{"type": "text", "text": text}], "stop_reason": "end_turn", "usage": usage})
        .to_string()
        .into_response()
}

// ---- the pretend server

#[derive(Default)]
struct Files {
    packs: Mutex<HashMap<String, Value>>,
    takes_ms: AtomicU64,
    /// So many times it fails first.
    faults: AtomicUsize,
    asked: Mutex<Vec<Value>>,
}

impl Files {
    fn has(&self, pack: &Value) {
        self.packs.lock().unwrap().insert(pack["file_id"].as_str().expect("a file").to_owned(), pack.clone());
    }

    fn times(&self) -> usize {
        self.asked.lock().unwrap().len()
    }
}

async fn give(Of(files): Of<Arc<Files>>, body: Bytes) -> Response {
    let asked: Value = serde_json::from_slice(&body).expect("JSON");
    files.asked.lock().unwrap().push(asked.clone());
    sleep(Duration::from_millis(files.takes_ms.load(Ordering::SeqCst))).await;
    if files.faults.try_update(Ordering::SeqCst, Ordering::SeqCst, |left| left.checked_sub(1)).is_ok() {
        return (StatusCode::BAD_GATEWAY, "MARKQUOTE").into_response();
    }
    let pack = files.packs.lock().unwrap().get(asked["file_id"].as_str().expect("a file")).cloned();
    pack.map_or_else(|| StatusCode::NOT_FOUND.into_response(), |pack| pack.to_string().into_response())
}

// ---- the relay between them

#[derive(Debug, Default)]
struct Bills(Mutex<Vec<CostLine>>);

impl Costs for Bills {
    fn wrote(&self, line: &CostLine) {
        self.0.lock().unwrap().push(line.clone());
    }
}

struct World {
    relay: Relay,
    kit: Arc<Kit>,
    model: Arc<Model>,
    files: Arc<Files>,
    bills: Arc<Bills>,
}

async fn listen(app: axum::Router) -> String {
    let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
    let base = format!("http://{}", listener.local_addr().unwrap());
    tokio::spawn(async move { axum::serve(listener, app).await.unwrap() });
    base
}

/// What the server says of the switches: the first look is on, with room and money.
fn switches() -> Value {
    json!({"engines": {}, "companies": {"anthropic": {"at_once": null, "a_minute": null, "a_day": null, "wait_seconds": 0}},
           "asks": {"first_look": {"models": [MODEL], "timeout_ms": 1_200, "most_asks": 1_000, "most_cents": 15}}})
}

impl World {
    async fn with(knows: impl Fn(&Value) -> Value + Send + Sync + 'static) -> World {
        let model = Arc::new(Model { knows: Box::new(knows), takes_ms: AtomicU64::new(20), asked: Mutex::default() });
        let files = Arc::new(Files::default());
        let model_at = listen(axum::Router::new().route("/v1/messages", axum::routing::post(answer)).with_state(model.clone())).await;
        let files_at = listen(axum::Router::new().route("/api/internal/madad/calls/pack", axum::routing::post(give)).with_state(files.clone())).await;
        let mut config = RelayConfig::built_in();
        config.calls.enabled = true;
        config.calls.keys = vec![signer().public()];
        let config = Arc::new(Shared::new(config));
        let (engine, bills) = (Arc::new(Engine::default()), Arc::new(Bills::default()));
        let kit = Arc::new(Kit::at(&model_at, config.clone(), bills.clone()));
        kit.take_key(Some(Secret::new(KEY)));
        kit.take_rows(&serde_json::from_value(switches()).expect("rows"));
        let calls = Calls::with_checks(config.clone(), "echoledger", engine.clone(), kit.clone());
        calls.fetch_packs(Arc::new(InternalApi::new(&files_at, vec![Secret::new(SECRET)]).unwrap()));
        World { relay: Relay { calls, config, engine }, kit, model, files, bills }
    }

    /// A model that says of every number that it is the whole price of the website.
    async fn simple() -> World {
        let world = World::with(|_| total_of("t-website")).await;
        world.files.has(&pack("p_james", 5_000));
        world
    }

    fn switch(&self, change: impl FnOnce(&mut Value)) {
        let mut rows = switches();
        change(&mut rows);
        self.kit.take_rows(&serde_json::from_value(rows).expect("rows"));
    }

    /// A call with this file open, and its pack there.
    async fn call(&self, claims: &CallClaims) -> App<DuplexStream> {
        let mut app = self.relay.open(claims).await.expect("a place");
        assert_eq!(app.next().await["type"], "ready");
        if let Some(file_id) = &claims.file_id {
            app.say("call.state", state(Some(file_id))).await;
        }
        assert_eq!(app.stay(A_MOMENT).await, Vec::<Value>::new());
        app
    }
}

/// The ticket of the invented user 31 in workspace 12, whose file this is.
fn james() -> CallClaims {
    with_file(1, "p_james", ticket("31", "12", "c-1"))
}

fn with_file(n: u64, file_id: &str, claims: CallClaims) -> CallClaims {
    CallClaims { file_id: Some(file_id.into()), file_v: Some(n), ..number(n, claims) }
}

fn state(file_id: Option<&str>) -> Value {
    json!({"contract": "1.3.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-22T11:00:00+03:00", "level": "needed", "file_id": file_id,
           "sides": {"me": {"lang": "ar", "tz": "Asia/Riyadh", "country": "SA"}, "them": {"lang": "en", "name": "MARKPERSON", "tz": "Europe/London", "country": "GB"}},
           "pack": {"state": "ready", "read": 2, "of": 2}})
}

/// A file in which the website has this price. James sells to our user, so his higher price is the worse one; Sara buys, and it
/// is the other way round. A price that is better for our user has no card. The app of the file has a price of its own, so only the model can say what a
/// number is for. Whatever must never leave the relay has a word in it that stands nowhere else.
fn pack(file_id: &str, website: u32) -> Value {
    let kind = if file_id == "p_sara" { "client" } else { "supplier" };
    let proof = |quote: &str| json!([{"kind": "document", "file_id": "f_MARKDOC", "name": "MARKDOC.pdf", "page": 2, "quote": quote, "quote_lang": "en"}]);
    json!({"pack": "1.0", "version": 1, "workspace_id": 12, "user_id": 31, "file_id": file_id, "kind": kind, "money": {"bare": "SAR", "riyal": "SAR", "dollar": "USD"},
           "topics": [
               {"id": "t-website", "kind": "price", "names": {"en": "Website", "ar": "الموقع", "ur": "ویب سائٹ"}, "words": {"en": ["website", "site"]},
                "deal": {"value": {"kind": "amount", "value": website, "unit": "SAR"}, "proof": proof("MARKQUOTE for the website")}},
               {"id": "t-app", "kind": "price", "names": {"en": "Mobile app", "ar": "التطبيق", "ur": "موبائل ایپ"}, "words": {"en": ["app", "mobile app"]},
                "apart": {"how": "own_price", "proof": proof("MARKQUOTE for the app")}},
           ],
           "names": [{"id": "n-1", "kind": "person", "en": "MARKPERSON", "ar": "MARKPERSON", "ur": "MARKPERSON"}],
           "private": {"rules": [{"id": "r-MARKRULE", "topic": "t-website", "kind": "price", "op": "at_least", "value": {"kind": "amount", "value": 4_567, "unit": "SAR"},
                                  "text": "MARKRULE: not below 4,567 for the website"}]}})
}

/// The other side says a price for the website: their line number `n`, with the number in this state.
fn price(n: u32, riyals: u32, state: &str, rev: u32) -> Value {
    let (words, text) = (format!("{riyals} riyals"), format!("The website is {riyals} riyals."));
    let from = text.find(&words).expect("it stands there");
    let start_ms = u64::from(n) * 2_000;
    json!({"id": format!("them-{n}"), "side": "them", "n": n, "rev": rev, "state": state, "start_ms": start_ms, "end_ms": start_ms + 1_000, "lang": "en", "ears": 1,
           "heard": {"text": text}, "shown": {"text": text, "from": "ear1"},
           "facts": [{"id": format!("them-{n}/f1"), "kind": "amount", "value": riyals, "unit": "riyal", "state": state, "in_shown": [from, from + words.len()]}]})
}

fn total_of(topic: &str) -> Value {
    json!({"act": "offer", "use": "now", "facts": [{"f": "f1", "topic": topic, "is": "total", "use": "now", "covers": []}], "includes": [], "new_topics": [],
           "asks_me": false, "answer_from": "none"})
}

/// The line comes, and both ears agree on it.
async fn say_price(app: &mut App<DuplexStream>, n: u32, riyals: u32) {
    app.say("line.final", json!({"line": price(n, riyals, "held", 1)})).await;
    app.say("line.settled", json!({"line": price(n, riyals, "clear", 2)})).await;
}

/// The cards among these messages, and the ends of cards: only the reason of those.
fn cards(messages: &[Value]) -> Vec<Value> {
    let of = |message: &Value| match message["of"].as_str() {
        Some("card") => Some(message["data"]["item"].clone()),
        Some("card_gone") => Some(message["data"]["reason"].clone()),
        _ => None,
    };
    messages.iter().filter_map(of).collect()
}

/// The price that a card is about.
fn said(card: &Value) -> Option<u64> {
    card["vars"]["now"]["value"].as_u64().or_else(|| card["vars"]["said"]["value"].as_u64())
}

// ---- the story

/// The model for the story: what `story.json` says of each line, for the facts as they stood in the line when it was asked.
fn story_teller(data: &Value, lines: Arc<Mutex<HashMap<String, Value>>>) -> impl Fn(&Value) -> Value + Send + Sync + 'static {
    let looks = data["looks"].clone();
    move |asked: &Value| {
        let line = lines.lock().unwrap().get(asked["line"]["text"].as_str().expect("a text")).cloned().expect("a line of the story");
        let look = &looks[line["id"].as_str().expect("an id")];
        let mut left: Vec<&Value> = line["facts"].as_array().into_iter().flatten().collect();
        let mut facts = Vec::new();
        for told in look["facts"].as_array().into_iter().flatten() {
            let Some(at) = left.iter().position(|fact| fact["value"] == told["value"]) else { continue };
            let fact = left.remove(at)["id"].as_str().expect("an id");
            let or = |field: &str, or: Value| told.get(field).cloned().unwrap_or(or);
            facts.push(json!({"f": fact.rsplit('/').next(), "topic": told["topic"], "is": or("is", json!("total")), "use": or("use", json!("now")), "covers": or("covers", json!([]))}));
        }
        json!({"act": look["act"].as_str().unwrap_or("statement"), "use": "now", "facts": facts, "includes": look.get("includes").unwrap_or(&json!([])), "new_topics": [],
               "asks_me": false, "answer_from": "none"})
    }
}

/// What the screen shows of a card. Its number and its time are given by the recording app.
fn shown(card: &Value) -> Value {
    let mut card = card.clone();
    if let Some(fields) = card.as_object_mut() {
        fields.retain(|field, _| !matches!(field.as_str(), "id" | "since_ms" | "file_id"));
    }
    for proof in card["proof"].as_array_mut().into_iter().flatten() {
        proof.as_object_mut().expect("a proof").remove("fact_id");
    }
    card
}

/// The cards of a call in their order, and how each one ended: those of the checks about the deal (1 to 3), and those of all
/// other checks, which have their own tests.
#[derive(Debug, Default, PartialEq)]
struct Shown {
    of_the_deal: Vec<Value>,
    others: Vec<Value>,
    ids: Vec<Value>,
}

impl Shown {
    fn card(&mut self, card: &Value) {
        if card["check"].as_u64() <= Some(3) {
            self.ids.push(card["id"].clone());
            self.of_the_deal.push(shown(card));
        } else {
            self.others.push(shown(card));
        }
    }

    fn gone(&mut self, id: &Value, reason: &Value) {
        if self.ids.contains(id) {
            self.of_the_deal.push(reason.clone());
        }
    }
}

#[tokio::test]
async fn the_pretend_call_shows_exactly_the_planned_cards() {
    let data: Value = serde_json::from_str(STORY).expect("JSON");
    let calls = CALLS.map(|(lang, call)| {
        let data = data.clone();
        tokio::spawn(async move {
            let messages: Vec<Value> = call.lines().skip(1).map(|line| serde_json::from_str(line).expect("a message")).collect();
            let lines = Arc::<Mutex<HashMap<String, Value>>>::default();
            let world = World::with(story_teller(&data, lines.clone())).await;
            let mut pack = data["pack"].clone();
            for (topic, proof, quote) in [(0, "deal", 0), (1, "apart", 1)] {
                let proof = &mut pack["topics"][topic][proof]["proof"][0];
                (proof["quote"], proof["quote_lang"]) = (data["quotes"][lang][quote].clone(), json!(lang));
            }
            world.files.has(&pack);
            let mut app = world.relay.open(&james()).await.expect("a place");
            let mut came = Vec::new();
            for message in &messages {
                let kind = message["type"].as_str().expect("a type");
                // What the app's keeper makes itself, and the words that still move.
                if kind.starts_with("check.") || kind.starts_with("say.") || matches!(kind, "agreed.changed" | "line.words") {
                    continue;
                }
                if message["data"]["state"] == "ended" {
                    break;
                }
                if let Some(line) = message["data"].get("line") {
                    lines.lock().unwrap().insert(line["shown"]["text"].as_str().expect("a text").into(), line.clone());
                }
                app.at_ms = message["at_ms"].as_u64().expect("at_ms");
                app.say(kind, message["data"].clone()).await;
                let wait = if kind == "call.state" { A_MOMENT } else { Duration::from_millis(60) };
                for said in app.stay(wait).await {
                    // The keeper shows it: it comes back in the stream.
                    if said["of"] == "card" {
                        app.say("check.card", json!({"card": said["data"]["item"]})).await;
                    }
                    came.push(said);
                }
            }
            let (mut got, mut planned) = (Shown::default(), Shown::default());
            for message in &came {
                match message["of"].as_str() {
                    Some("card") => got.card(&message["data"]["item"]),
                    Some("card_gone") => got.gone(&message["data"]["id"], &message["data"]["reason"]),
                    _ => {}
                }
            }
            for message in &messages {
                match message["type"].as_str() {
                    Some("check.card") => planned.card(&message["data"]["card"]),
                    Some("check.gone") => planned.gone(&message["data"]["card_id"], &message["data"]["reason"]),
                    _ => {}
                }
            }
            assert_eq!(got.of_the_deal, planned.of_the_deal, "{lang}");
            assert!(got.others.iter().all(|card| planned.others.contains(card)), "{lang}: a card the story does not have: {:?}", got.others);
            assert_eq!(world.files.asked.lock().unwrap()[0], json!({"call": "c-1", "file_id": "p_james"}));
            assert!(world.model.times() >= 9, "{lang}: {} questions", world.model.times());
        })
    });
    for call in calls {
        call.await.expect("the story of one language");
    }
}

// ---- how fast

#[tokio::test]
async fn a_card_comes_within_0_3_seconds_once_the_number_is_clear_and_known() {
    let world = World::simple().await;
    world.model.takes_ms.store(200, Ordering::SeqCst);
    let mut app = world.call(&james()).await;
    let mut slowest = Duration::ZERO;
    for n in 1..=10 {
        // Another price each time. The model is asked while the second ear still listens.
        let riyals = 5_000 + n * 100;
        app.say("line.final", json!({"line": price(n, riyals, "held", 1)})).await;
        assert_eq!(cards(&app.stay(Duration::from_millis(300)).await), Vec::<Value>::new(), "a number that is not clear has no card");
        let clear = Instant::now();
        app.say("line.settled", json!({"line": price(n, riyals, "clear", 2)})).await;
        loop {
            let message = app.next().await;
            if message["of"] == "card" {
                assert_eq!(said(&message["data"]["item"]), Some(u64::from(riyals)), "{message}");
                break;
            }
        }
        slowest = slowest.max(clear.elapsed());
    }
    println!("the slowest of 10 cards came {slowest:?} after its number was clear");
    assert!(slowest <= CARD_WITHIN, "{slowest:?}");
}

// ---- when the model is not there

#[tokio::test]
async fn without_the_model_the_cards_of_the_code_alone_come_and_nothing_is_sent_or_paid() {
    type Change = fn(&World);
    let ways: [(&str, Option<u64>, Change); 5] = [
        ("switched off", Some(50), |world| world.switch(|rows| rows["asks"] = json!({}))),
        ("no word on the room at the company", Some(50), |world| world.switch(|rows| rows["companies"] = json!({}))),
        ("the server was told too many", Some(50), |world| world.switch(|rows| rows["companies"]["anthropic"]["wait_seconds"] = json!(60))),
        ("no key", Some(50), |world| world.kit.take_key(None)),
        ("no money", Some(0), |_| {}),
    ];
    for (why, cents, change) in ways {
        let world = World::simple().await;
        change(&world);
        let claims = CallClaims { cents, ..james() };
        let mut app = world.call(&claims).await;
        say_price(&mut app, 1, 12_000).await;
        assert_eq!(cards(&app.stay(A_MOMENT).await), Vec::<Value>::new(), "{why}: more than double may be another thing, and nobody says so");
        say_price(&mut app, 2, 7_100).await;
        let came = cards(&app.stay(A_MOMENT).await);
        assert_eq!(came.iter().map(said).collect::<Vec<_>>(), [Some(7_100)], "{why}: {came:?}");
        assert_eq!((world.model.times(), world.bills.0.lock().unwrap().len()), (0, 0), "{why}");
    }
}

#[tokio::test]
async fn a_model_that_lies_gives_no_card() {
    let lies: [Value; 4] = [
        json!({"act": "offer", "use": "now", "facts": [{"f": "f99", "topic": "t-website", "is": "total", "use": "now", "covers": []}], "includes": [], "new_topics": [], "asks_me": false, "answer_from": "none"}),
        total_of("t-of-another-file"),
        json!("The website costs 9,000 riyals."),
        json!({"act": "offer", "facts": []}),
    ];
    for lie in lies {
        let answer = lie.clone();
        let world = World::with(move |_| answer.clone()).await;
        world.files.has(&pack("p_james", 5_000));
        let mut app = world.call(&james()).await;
        for n in 1..=3 {
            say_price(&mut app, n, 7_000 + n).await;
        }
        assert_eq!(cards(&app.stay(A_MOMENT * 2).await), Vec::<Value>::new(), "{lie}");
        assert_eq!(world.model.times(), 3, "it was asked: {lie}");
    }
}

// ---- what a call may do

#[tokio::test]
async fn without_the_right_there_are_no_checks_and_when_it_is_taken_away_the_card_goes() {
    let world = World::simple().await;
    let rights = |names: &[&str]| Some(names.iter().map(|name| (*name).to_owned()).collect::<Vec<_>>());
    for rights in [None, rights(&[]), rights(&["ear2", "again", "sentences", "web", "agreed"])] {
        let mut app = world.call(&CallClaims { rights: rights.clone(), sid: "c-2".into(), ..james() }).await;
        say_price(&mut app, 1, 7_000).await;
        assert_eq!(cards(&app.stay(A_MOMENT).await), Vec::<Value>::new());
        assert_eq!((world.model.times(), world.files.times()), (0, 0), "{rights:?}");
        // One connection a second.
        drop(app);
        sleep(Duration::from_millis(1_100)).await;
    }

    let mut app = world.call(&james()).await;
    say_price(&mut app, 1, 7_000).await;
    let came = cards(&app.stay(A_MOMENT).await);
    assert_eq!(came.iter().map(said).collect::<Vec<_>>(), [Some(7_000)]);
    world.relay.calls.take_right("c-1", Until::now(9), "checks");
    assert_eq!(cards(&app.stay(A_MOMENT).await), [json!("expired")]);
    let asked = world.model.times();
    say_price(&mut app, 2, 7_200).await;
    assert_eq!(cards(&app.stay(A_MOMENT).await), Vec::<Value>::new());
    assert_eq!(world.model.times(), asked, "nothing is asked any more");
}

#[tokio::test]
async fn a_call_never_asks_more_than_its_money_and_its_limits_let_it() {
    let world = World::simple().await;
    world.switch(|rows| rows["asks"]["first_look"]["most_asks"] = json!(3));
    let mut app = world.call(&james()).await;
    for n in 1..=6 {
        say_price(&mut app, n, 7_000 + n * 10).await;
        app.stay(Duration::from_millis(60)).await;
    }
    assert_eq!(world.model.times(), 3);
    assert!(world.bills.0.lock().unwrap().iter().all(|bill| bill.call == "c-1" && bill.kind == "first_look" && bill.how == "measured"));
}

// ---- whether somebody can write a sentence

/// The kinds of the server with the one that writes, which only stands here: nobody asks it yet.
fn with_writer(rows: &mut Value) {
    rows["asks"]["sentence"] = json!({"models": ["claude-opus-5-5"], "timeout_ms": 1_500, "most_asks": 75, "most_cents": 130});
}

/// What the app is told of it until the relay has done all that was sent before.
async fn told(app: &mut App<DuplexStream>) -> Vec<Value> {
    let mut messages = app.has_read().await;
    messages.extend(app.has_read().await);
    messages.into_iter().filter(|message| message["type"] == "sentences").map(|message| message["state"].clone()).collect()
}

#[tokio::test]
async fn the_app_is_told_once_each_way_whether_somebody_can_write_a_sentence() {
    let world = World::simple().await;
    world.switch(with_writer);
    let mut app = world.relay.open(&james()).await.expect("a place");
    assert_eq!(app.next().await["sentences"], Value::Null, "missing means on");
    assert_eq!(told(&mut app).await, Vec::<Value>::new());

    let (off, on) = ([json!("off")], [json!("on")]);
    // Switched off by an admin: the first look alone writes nothing.
    world.switch(|_| ());
    assert_eq!(told(&mut app).await, off);
    assert_eq!(told(&mut app).await, Vec::<Value>::new(), "once");
    world.switch(with_writer);
    assert_eq!(told(&mut app).await, on);
    assert_eq!(told(&mut app).await, Vec::<Value>::new(), "once");
    // The key is gone, and is there again.
    world.kit.take_key(None);
    assert_eq!(told(&mut app).await, off);
    world.kit.take_key(Some(Secret::new(KEY)));
    assert_eq!(told(&mut app).await, on);
    // The company is busy for a moment: the next question may have its answer.
    world.switch(|rows| {
        with_writer(rows);
        rows["companies"]["anthropic"]["wait_seconds"] = json!(30);
    });
    assert_eq!(told(&mut app).await, Vec::<Value>::new());
    // The server takes the right away.
    world.relay.calls.take_right("c-1", Until::now(9), "sentences");
    assert_eq!(told(&mut app).await, off);
}

#[tokio::test]
async fn a_new_connection_begins_with_whether_somebody_can_write_a_sentence() {
    let world = World::simple().await;
    world.switch(with_writer);
    // The month's money is used: the server gives this call none.
    let mut app = world.relay.open(&CallClaims { cents: Some(0), ..james() }).await.expect("a place");
    assert_eq!(app.next().await["sentences"], "off");
    assert_eq!(told(&mut app).await, Vec::<Value>::new());
    drop(app);
    sleep(Duration::from_millis(1_100)).await;
    // There is money again.
    let mut app = world.relay.open(&number(2, james())).await.expect("its place");
    assert_eq!(app.next().await["sentences"], Value::Null);
    assert_eq!(told(&mut app).await, Vec::<Value>::new());
    drop(app);

    for (call, rights, says) in [("c-2", vec!["checks"], json!("off")), ("c-3", vec!["sentences"], Value::Null)] {
        let rights = Some(rights.into_iter().map(str::to_owned).collect());
        let mut app = world.relay.open(&CallClaims { rights, sid: call.into(), ..james() }).await.expect("a place");
        assert_eq!(app.next().await["sentences"], says);
    }
}

// ---- whose file

/// The files of the two invented people have other prices for the same thing. With James open 5,000 is right and 8,000 is a
/// card, and with Sara it is the other way round. Whatever is on its way when our user picks the other one is of no use.
#[tokio::test]
async fn after_a_change_of_the_file_nothing_of_the_old_one_comes_however_late() {
    let world = World::simple().await;
    world.files.has(&pack("p_sara", 8_000));
    world.model.takes_ms.store(40, Ordering::SeqCst);
    world.files.takes_ms.store(15, Ordering::SeqCst);
    let mut app = world.call(&james()).await;
    let (mut n, mut line, mut of_each) = (1, 0, HashMap::<String, u32>::new());
    for round in 0..24u64 {
        let (file_id, wrong) = if round % 2 == 0 { ("p_sara", 5_000) } else { ("p_james", 8_000) };
        let old = if round % 2 == 0 { 8_000 } else { 5_000 };
        // A question for the old file is on its way, at another place each time.
        line += 1;
        app.at_ms += 2_000;
        say_price(&mut app, line, old + line).await;
        sleep(Duration::from_millis(round * 5 % 60)).await;
        n += 1;
        app.say("call.state", state(Some(file_id))).await;
        app.say("ticket", json!({"token": signed(&with_file(n, file_id, james()))})).await;
        app.has_read().await;
        // From here on the relay knows. What follows was made for the new one, or not at all.
        let asked = world.model.times();
        app.at_ms += 2_000;
        let mut came = app.stay(Duration::from_millis(80)).await;
        line += 1;
        say_price(&mut app, line, wrong).await;
        came.extend(app.stay(Duration::from_millis(120)).await);
        for card in cards(&came).iter().filter(|card| card.is_object()) {
            assert_eq!(card["file_id"], file_id, "round {round}: {card}");
            *of_each.entry(file_id.into()).or_default() += 1;
        }
        let price = json!(if file_id == "p_sara" { 8_000 } else { 5_000 });
        for body in &world.model.asked.lock().unwrap()[asked..] {
            let file = block(&serde_json::from_str(body).expect("JSON"), 0, "file");
            assert_eq!(file["topics"][0]["value"]["value"], price, "round {round}: a question with the old file");
        }
    }
    assert!(of_each["p_sara"] >= 10 && of_each["p_james"] >= 10, "the checks went on for both: {of_each:?}");
}

#[tokio::test]
async fn a_new_connection_is_told_the_open_card_and_never_one_of_the_old_file() {
    let world = World::simple().await;
    world.files.has(&pack("p_sara", 8_000));
    let mut app = world.call(&james()).await;
    say_price(&mut app, 1, 7_000).await;
    let first = cards(&app.stay(A_MOMENT).await);
    assert_eq!(first.len(), 1);

    // The line broke. The same card comes again, once the app has named its record.
    drop(app);
    sleep(Duration::from_millis(1_100)).await;
    let mut app = world.relay.open(&with_file(2, "p_james", james())).await.expect("its place");
    assert_eq!(app.stay(A_MOMENT).await.iter().map(|message| message["type"].clone()).collect::<Vec<_>>(), ["ready"]);
    app.at_ms = 4_000;
    app.say("call.state", state(Some("p_james"))).await;
    assert_eq!(cards(&app.stay(A_MOMENT).await), first);

    // While the line was broken our user picked somebody else.
    drop(app);
    sleep(Duration::from_millis(1_100)).await;
    let mut app = world.relay.open(&with_file(3, "p_sara", james())).await.expect("its place");
    app.at_ms = 6_000;
    app.say("call.state", state(Some("p_sara"))).await;
    assert_eq!(cards(&app.stay(A_MOMENT * 2).await), [json!("file_changed")]);
    app.at_ms = 9_000;
    say_price(&mut app, 4, 7_500).await;
    let came = cards(&app.stay(A_MOMENT).await);
    assert_eq!(came.iter().map(|card| (said(card), card["file_id"].clone())).collect::<Vec<_>>(), [(Some(7_500), json!("p_sara"))]);
}

#[tokio::test]
async fn a_file_that_no_ticket_allows_stays_closed_and_one_the_server_gives_no_more_goes() {
    let world = World::simple().await;
    // The app names somebody whom the ticket does not: no pack, no question.
    let mut app = world.relay.open(&ticket("31", "12", "c-1")).await.expect("a place");
    app.say("call.state", state(Some("p_james"))).await;
    say_price(&mut app, 1, 7_000).await;
    assert_eq!(cards(&app.stay(A_MOMENT).await), Vec::<Value>::new());
    assert_eq!((world.files.times(), world.model.times()), (0, 0));
    // The ticket for it comes: the pack is asked for, and the next line has its card.
    app.say("ticket", json!({"token": signed(&with_file(2, "p_james", james()))})).await;
    app.stay(A_MOMENT).await;
    app.at_ms = 4_000;
    say_price(&mut app, 3, 7_000).await;
    assert_eq!(cards(&app.stay(A_MOMENT).await).len(), 1);
    assert_eq!(world.files.times(), 1);

    // It was deleted. The app says that more was read, the relay asks, and the server has it no more.
    world.files.packs.lock().unwrap().clear();
    let mut more = state(Some("p_james"));
    more["pack"] = json!({"state": "reading", "read": 2, "of": 3});
    app.say("call.state", more).await;
    let came = cards(&app.stay(Duration::from_millis(2_500)).await);
    assert_eq!(came, [json!("file_changed")]);
    let asked = world.model.times();
    app.at_ms = 9_000;
    say_price(&mut app, 5, 7_300).await;
    assert_eq!(cards(&app.stay(A_MOMENT).await), Vec::<Value>::new());
    assert_eq!(world.model.times(), asked);
}

#[tokio::test]
async fn a_pack_of_somebody_else_is_not_used_and_a_server_that_fails_is_asked_again() {
    let world = World::simple().await;
    let mut foreign = pack("p_james", 5_000);
    foreign["user_id"] = json!(32);
    world.files.has(&foreign);
    let mut app = world.call(&james()).await;
    say_price(&mut app, 1, 7_000).await;
    assert_eq!(cards(&app.stay(A_MOMENT).await), Vec::<Value>::new());

    let world = World::simple().await;
    world.files.faults.store(1, Ordering::SeqCst);
    let mut app = world.call(&james()).await;
    app.stay(Duration::from_millis(1_200)).await;
    assert_eq!(world.files.times(), 2);
    say_price(&mut app, 1, 7_000).await;
    assert_eq!(cards(&app.stay(A_MOMENT).await).len(), 1);
}

// ---- what our user answers

#[tokio::test]
async fn a_card_that_our_user_closed_does_not_come_again_with_the_next_connection() {
    let world = World::simple().await;
    let mut app = world.call(&james()).await;
    say_price(&mut app, 1, 7_000).await;
    let card = cards(&app.stay(A_MOMENT).await).remove(0);
    app.say("check.card", json!({"card": card})).await;
    app.job("command", json!({"command": "card.close", "command_id": "k-1", "call": app.call, "data": {"card_id": card["id"]}})).await;
    app.has_read().await;
    drop(app);
    sleep(Duration::from_millis(1_100)).await;
    let mut app = world.relay.open(&with_file(2, "p_james", james())).await.expect("its place");
    app.at_ms = 4_000;
    app.say("call.state", state(Some("p_james"))).await;
    assert_eq!(cards(&app.stay(A_MOMENT).await), Vec::<Value>::new());
}

// ---- what nobody else may read

#[derive(Clone, Default)]
struct Paper(Arc<Mutex<Vec<u8>>>);

impl std::io::Write for Paper {
    fn write(&mut self, bytes: &[u8]) -> std::io::Result<usize> {
        self.0.lock().unwrap().extend_from_slice(bytes);
        Ok(bytes.len())
    }

    fn flush(&mut self) -> std::io::Result<()> {
        Ok(())
    }
}

/// One price is under our user's own limit. A card may say so to our user alone, and nothing else may tell that there is one.
#[tokio::test]
async fn our_users_own_rule_stands_only_on_a_private_card() {
    let paper = Paper::default();
    let writer = paper.clone();
    // With one listener only, `tracing` asks the thread that logs first, and that may be another test's: then it is silent for
    // all. A second listener keeps it from that.
    let _second = tracing::Dispatch::new(assist_relay::logging::subscriber("trace", std::io::sink));
    let _log = tracing::subscriber::set_default(assist_relay::logging::subscriber("trace", move || writer.clone()));
    let world = World::simple().await;
    world.files.faults.store(1, Ordering::SeqCst);
    let mut app = world.call(&james()).await;
    app.stay(Duration::from_millis(1_200)).await;
    let mut came = Vec::new();
    for (n, riyals) in [(1, 4_500), (2, 7_000), (3, 4_400)] {
        say_price(&mut app, n, riyals).await;
        came.extend(app.stay(A_MOMENT).await);
    }
    assert_eq!(cards(&came).iter().filter_map(said).collect::<Vec<_>>(), [7_000]);
    let private: Vec<&Value> = came.iter().filter(|message| message.to_string().contains("MARKRULE")).collect();
    assert!(private.iter().all(|message| message["of"] == "card" && message["data"]["item"]["private"] == true));
    let asked = world.model.asked.lock().unwrap().join("\n");
    assert!(world.model.times() >= 3);
    app.say("call.state", {
        let mut over = state(Some("p_james"));
        (over["state"], over["checks"]) = (json!("ended"), json!("off"));
        over
    })
    .await;
    app.until_close().await;
    sleep(A_MOMENT).await;
    let log = String::from_utf8(paper.0.lock().unwrap().clone()).expect("text");
    assert!(log.contains("checks_ended") && log.contains("pack_not_fetched"), "the log is there: {log}");
    for secret in ["MARKRULE", "MARKQUOTE", "MARKDOC", "4567", "4,567", KEY] {
        assert!(!log.contains(secret) && !asked.contains(secret), "{secret}");
    }
    for word in ["MARKPERSON", "Website", "riyals", "7000", "t-website"] {
        assert!(!log.contains(word), "{word} in a log");
    }
}
