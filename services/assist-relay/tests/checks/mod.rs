//! What the tests of the checks share: the relay between a server and a small model that only pretend, on 127.0.0.1, an app
//! with a file open, and invented lines, prices and packs.
#![allow(dead_code, reason = "each test file uses its own part")]

#[path = "../pieces/mod.rs"]
pub mod pieces;
pub mod story;

use std::collections::HashMap;
use std::convert::Infallible;
use std::sync::atomic::{AtomicU64, AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};
use std::time::Duration;

use assist_relay::checks::look::{CostLine, Costs, MODEL};
use assist_relay::checks::run::Kit;
use assist_relay::checks::say;
use assist_relay::config::{RelayConfig, Secret, Shared};
use assist_relay::hearing::Calls;
use assist_relay::hearing::ticket::CallClaims;
use assist_relay::internal::InternalApi;
use axum::body::{Body, Bytes};
use axum::extract::State as Of;
use axum::http::StatusCode;
use axum::response::{IntoResponse, Response};
use futures_util::stream::{self, StreamExt};
use serde_json::{Value, json};
use tokio::io::DuplexStream;
use tokio::time::{Instant, sleep};

use crate::common::SECRET;
use crate::hearing::{App, Engine, Relay, number, signer, ticket};

pub const KEY: &str = "made-up-key-of-the-checks";
/// The relay has read all that was sent, and the answers that are on their way have come.
pub const A_MOMENT: Duration = Duration::from_millis(150);

// ---- the pretend model

pub type Knows = Box<dyn Fn(&Value) -> Value + Send + Sync>;
/// The two lines of a sentence for a block `<call>`. `None`: the company is down.
pub type Writes = Box<dyn Fn(&Value) -> Option<String> + Send + Sync>;

pub struct Model {
    /// Its answer to the block `<call>`.
    pub knows: Knows,
    pub takes_ms: AtomicU64,
    pub asked: Mutex<Vec<String>>,
    pub writes: Mutex<Writes>,
    /// What it was asked to write a sentence for.
    pub wrote_for: Mutex<Vec<Value>>,
}

impl Model {
    /// One that stands beside another model and is asked nothing.
    fn nobody() -> Arc<Model> {
        Arc::new(Model { knows: Box::new(|_| Value::Null), takes_ms: AtomicU64::new(0), asked: Mutex::default(), writes: Mutex::new(Box::new(|_| None)), wrote_for: Mutex::default() })
    }

    /// From now on it writes this.
    pub fn writes(&self, writes: impl Fn(&Value) -> Option<String> + Send + Sync + 'static) {
        *self.writes.lock().unwrap() = Box::new(writes);
    }

    pub fn wrote_for(&self) -> Vec<Value> {
        self.wrote_for.lock().unwrap().clone()
    }

    pub fn times(&self) -> usize {
        self.asked.lock().unwrap().len()
    }
}

pub fn block(body: &Value, name: &str) -> Value {
    let parts = body["messages"][0]["content"].as_array().expect("the parts of a question");
    let (_, rest) = parts.iter().filter_map(|part| part["text"].as_str()?.split_once(&format!("<{name}>\n"))).next().expect("its beginning");
    let (block, _) = rest.split_once(&format!("\n</{name}>")).expect("its end");
    serde_json::from_str(block).expect("JSON")
}

/// The question about a line: its last block, and in "lines" what was said before it.
pub fn asked_about(body: &Value) -> Value {
    let mut call = block(body, "call");
    let parts = body["messages"][0]["content"].as_array().expect("the parts of a question");
    let entries = parts.iter().filter_map(|part| serde_json::from_str::<Value>(part["text"].as_str()?.trim()).ok());
    call["lines"] = entries.filter(|entry| entry["text"].is_string()).map(|entry| json!({"side": entry["side"], "text": entry["text"]})).collect();
    call
}

pub async fn answer(Of(model): Of<Arc<Model>>, body: String) -> Response {
    let asked: Value = serde_json::from_str(&body).expect("JSON");
    // Both come in pieces. Only the first look has a form for its answer, and a file before it.
    let is_look = asked["output_config"]["format"].is_object();
    if asked["stream"] == true && !is_look {
        return write(&model, &asked).await;
    }
    model.asked.lock().unwrap().push(body);
    // "What did I miss?" has no block of a file: it takes the first thing it may choose.
    let is_missed = asked["messages"][0]["content"].as_array().is_some_and(|parts| parts.len() == 1);
    let text = if is_missed { json!({"points": [1]}) } else { (model.knows)(&block(&asked, "call")) }.to_string();
    // A stream begins with what was read, long before its end.
    let half = Duration::from_millis(model.takes_ms.load(Ordering::SeqCst)) / 2;
    sleep(half).await;
    let usage = json!({"input_tokens": 310, "cache_creation_input_tokens": 0, "cache_read_input_tokens": 2_400, "output_tokens": 75});
    let message = json!({"id": "msg_1", "type": "message", "role": "assistant", "model": MODEL, "content": [{"type": "text", "text": text}], "stop_reason": "end_turn", "usage": usage});
    if asked["stream"] != true {
        sleep(half).await;
        return message.to_string().into_response();
    }
    let events = pieces::events(&message);
    let (start, rest) = (pieces::written(&events[..1]), pieces::written(&events[1..]));
    let start = stream::iter([Ok::<_, Infallible>(start)]);
    let sent = start.chain(stream::once(async move {
        sleep(half).await;
        Ok(rest)
    }));
    ([("content-type", "text/event-stream; charset=utf-8")], Body::from_stream(sent)).into_response()
}

/// A sentence, as the company streams it.
async fn write(model: &Model, asked: &Value) -> Response {
    let about = block(asked, "call");
    let text = (model.writes.lock().unwrap())(&about);
    model.wrote_for.lock().unwrap().push(about);
    sleep(Duration::from_millis(model.takes_ms.load(Ordering::SeqCst))).await;
    let Some(text) = text else { return StatusCode::from_u16(529).unwrap().into_response() };
    let usage = json!({"input_tokens": 420, "cache_creation_input_tokens": 0, "cache_read_input_tokens": 1_900, "output_tokens": 1});
    let events = [
        json!({"type": "message_start", "message": {"id": "msg_1", "type": "message", "role": "assistant", "model": asked["model"], "content": [], "stop_reason": null, "usage": usage}}),
        json!({"type": "content_block_start", "index": 0, "content_block": {"type": "text", "text": ""}}),
        json!({"type": "content_block_delta", "index": 0, "delta": {"type": "text_delta", "text": text}}),
        json!({"type": "content_block_stop", "index": 0}),
        json!({"type": "message_delta", "delta": {"stop_reason": "end_turn", "stop_sequence": null}, "usage": {"output_tokens": 95}}),
        json!({"type": "message_stop"}),
    ];
    let events: String = events.iter().map(|event| format!("event: {}\ndata: {event}\n\n", event["type"].as_str().expect("its type"))).collect();
    ([("content-type", "text/event-stream; charset=utf-8")], events).into_response()
}

// ---- the pretend server

#[derive(Default)]
pub struct Files {
    pub packs: Mutex<HashMap<String, Value>>,
    pub takes_ms: AtomicU64,
    /// So many times it fails first.
    pub faults: AtomicUsize,
    pub asked: Mutex<Vec<Value>>,
}

impl Files {
    pub fn has(&self, pack: &Value) {
        self.packs.lock().unwrap().insert(pack["file_id"].as_str().expect("a file").to_owned(), pack.clone());
    }

    pub fn times(&self) -> usize {
        self.asked.lock().unwrap().len()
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

pub async fn give(Of(files): Of<Arc<Files>>, body: Bytes) -> Response {
    let asked: Value = serde_json::from_slice(&body).expect("JSON");
    files.asked.lock().unwrap().push(asked.clone());
    sleep(Duration::from_millis(files.takes_ms.load(Ordering::SeqCst))).await;
    if one_less(&files.faults) {
        return (StatusCode::BAD_GATEWAY, "MARKQUOTE").into_response();
    }
    let pack = files.packs.lock().unwrap().get(asked["file_id"].as_str().expect("a file")).cloned();
    pack.map_or_else(|| StatusCode::NOT_FOUND.into_response(), |pack| pack.to_string().into_response())
}

// ---- the relay between them

#[derive(Debug, Default)]
pub struct Bills(pub Mutex<Vec<CostLine>>);

impl Costs for Bills {
    fn wrote(&self, line: &CostLine) {
        self.0.lock().unwrap().push(line.clone());
    }
}

pub struct World {
    pub relay: Relay,
    pub kit: Arc<Kit>,
    pub model: Arc<Model>,
    pub files: Arc<Files>,
    pub bills: Arc<Bills>,
}

pub async fn listen(app: axum::Router) -> String {
    let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
    let base = format!("http://{}", listener.local_addr().unwrap());
    tokio::spawn(async move { axum::serve(listener, app).await.unwrap() });
    base
}

/// What the server says of the switches: the first look is on, with room and money.
pub fn switches() -> Value {
    json!({"engines": {}, "companies": {"anthropic": {"at_once": null, "a_minute": null, "a_day": null, "wait_seconds": 0}},
           "asks": {"first_look": {"models": [MODEL], "timeout_ms": 5_000, "most_asks": 1_000, "most_cents": 320}}})
}

impl World {
    pub async fn with(knows: impl Fn(&Value) -> Value + Send + Sync + 'static) -> World {
        World::knowing(knows, |kit| kit.with_help_me(true)).await
    }

    /// The same with nothing switched on that people do not have today. The others answer an empty "Help me".
    pub async fn as_people_have_it(knows: impl Fn(&Value) -> Value + Send + Sync + 'static) -> World {
        World::knowing(knows, |kit| kit).await
    }

    /// The same with the cards of check 4, whether the product shows them or not.
    pub async fn with_days_off(knows: impl Fn(&Value) -> Value + Send + Sync + 'static) -> World {
        World::knowing(knows, |kit| kit.with_days_off().with_help_me(true)).await
    }

    async fn knowing(knows: impl Fn(&Value) -> Value + Send + Sync + 'static, kit: fn(Kit) -> Kit) -> World {
        let model = Arc::new(Model { knows: Box::new(knows), takes_ms: AtomicU64::new(20), asked: Mutex::default(), writes: Mutex::new(Box::new(|_| None)), wrote_for: Mutex::default() });
        let model_at = listen(axum::Router::new().route("/v1/messages", axum::routing::post(answer)).with_state(model.clone())).await;
        World::at(&model_at, model, kit).await
    }

    /// The same with somebody else in the place of the model: this one is asked nothing.
    pub async fn asking(model_at: &str) -> World {
        World::at(model_at, Model::nobody(), |kit| kit.with_help_me(true)).await
    }

    /// [`World::asking`] with the cards of check 4, whether the product shows them or not.
    pub async fn asking_with_days_off(model_at: &str) -> World {
        World::at(model_at, Model::nobody(), |kit| kit.with_days_off().with_help_me(true)).await
    }

    async fn at(model_at: &str, model: Arc<Model>, kit: fn(Kit) -> Kit) -> World {
        let files = Arc::new(Files::default());
        let files_at = listen(axum::Router::new().route("/api/internal/madad/calls/pack", axum::routing::post(give)).with_state(files.clone())).await;
        let mut config = RelayConfig::built_in();
        config.calls.enabled = true;
        config.calls.keys = vec![signer().public()];
        let config = Arc::new(Shared::new(config));
        let (engine, bills) = (Arc::new(Engine::default()), Arc::new(Bills::default()));
        let kit = Arc::new(kit(Kit::at(model_at, config.clone(), bills.clone())));
        kit.take_key(Some(Secret::new(KEY)));
        kit.take_rows(&serde_json::from_value(switches()).expect("rows"));
        let calls = Calls::with_checks(config.clone(), "echoledger", engine.clone(), kit.clone());
        calls.fetch_packs(Arc::new(InternalApi::new(&files_at, vec![Secret::new(SECRET)]).unwrap()));
        World { relay: Relay { calls, config, engine }, kit, model, files, bills }
    }

    /// A model that says of every number that it is the whole price of the website.
    pub async fn simple() -> World {
        let world = World::with(|_| total_of("t-website")).await;
        world.files.has(&pack("p_james", 5_000));
        world
    }

    /// Sentences are on too, and the model writes these.
    pub fn sentences(&self, writes: impl Fn(&Value) -> Option<String> + Send + Sync + 'static) {
        self.model.writes(writes);
        let row = |model: &str| json!({"models": [model], "timeout_ms": 1_500, "most_asks": 100, "most_cents": 15});
        self.switch(|rows| (rows["asks"]["sentence"], rows["asks"]["short_reply"]) = (row(say::MODEL), row(say::SHORT_MODEL)));
    }

    /// "What did I miss?" is on too.
    pub fn missed(&self) {
        self.switch(|rows| rows["asks"]["missed"] = json!({"models": [assist_relay::checks::missed::MODEL], "timeout_ms": 1_500, "most_asks": 20, "most_cents": 5}));
    }

    /// Whether a first look has a question whose answer the relay does not have yet: each one that is over has its line of money.
    pub fn is_asked(&self) -> bool {
        self.bills.0.lock().unwrap().iter().filter(|bill| bill.kind == "first_look").count() < self.model.times()
    }

    pub fn switch(&self, change: impl FnOnce(&mut Value)) {
        let mut rows = switches();
        change(&mut rows);
        self.kit.take_rows(&serde_json::from_value(rows).expect("rows"));
    }

    /// A call with this file open, and its pack there.
    pub async fn call(&self, claims: &CallClaims) -> App<DuplexStream> {
        let mut app = self.relay.open(claims).await.expect("a place");
        assert_eq!(app.next().await["type"], "ready");
        if let Some(file_id) = &claims.file_id {
            app.say("call.state", state(Some(file_id))).await;
        }
        // What was agreed before the call is told as soon as the file is there. That has its own tests (`agreed.rs`).
        let came = match &claims.file_id {
            Some(file_id) if self.tells_the_file(claims, file_id) => file_is_there(&mut app, file_id).await,
            _ => app.stay(A_MOMENT).await,
        };
        // And the names of this file, never of another one (`names_of_the_file.rs`).
        let is_its_names = |message: &Value| message["type"] == "names" && message["file_id"].as_str() == claims.file_id.as_deref();
        assert!(came.iter().all(|message| message["of"] == "agreed" || is_its_names(message)), "{came:?}");
        assert!(came.iter().filter(|message| message["type"] == "names").count() <= 1, "told once: {came:?}");
        app
    }

    /// Whether the app hears of this file when its pack comes: the pack has a deal, and the call may know of it.
    fn tells_the_file(&self, claims: &CallClaims, file_id: &str) -> bool {
        let may = |name: &str| claims.rights.iter().flatten().any(|right| right == name);
        let packs = self.files.packs.lock().unwrap();
        // The file of somebody else is not used, and without the checks nobody asks for one.
        let is = |sent: &Value, claimed: &str| sent.as_u64().is_some_and(|id| claimed.parse() == Ok(id));
        let is_theirs = |pack: &&Value| is(&pack["user_id"], &claims.sub) && is(&pack["workspace_id"], &claims.ws);
        let topics = packs.get(file_id).filter(is_theirs).and_then(|pack| pack["topics"].as_array());
        may("agreed") && may("checks") && topics.is_some_and(|topics| topics.iter().any(|topic| topic["deal"].is_object()))
    }
}

/// What comes until the pack of this file is there, and a moment longer. The relay tells with it what was agreed before the call,
/// so no test has to guess how long a busy computer takes: a line that is said before the pack is not compared with it.
pub async fn file_is_there(app: &mut App<DuplexStream>, file_id: &str) -> Vec<Value> {
    let mut came = came_until(app, |message| message["of"] == "agreed" && message["data"]["item"]["file_id"] == file_id).await;
    came.extend(app.stay(A_MOMENT).await);
    came
}

/// Every message up to the first one that is meant.
pub async fn came_until(app: &mut App<DuplexStream>, is_meant: impl Fn(&Value) -> bool) -> Vec<Value> {
    let until = Instant::now() + Duration::from_secs(10);
    let mut came = Vec::new();
    while !came.last().is_some_and(&is_meant) {
        let next = app.next_until(until).await;
        came.push(next.unwrap_or_else(|| panic!("not in 10 seconds, only: {came:?}")));
    }
    came
}

/// The ticket of the invented user 31 in workspace 12, whose file this is.
pub fn james() -> CallClaims {
    with_file(1, "p_james", ticket("31", "12", "c-1"))
}

pub fn with_file(n: u64, file_id: &str, claims: CallClaims) -> CallClaims {
    CallClaims { file_id: Some(file_id.into()), file_v: Some(n), ..number(n, claims) }
}

pub fn state(file_id: Option<&str>) -> Value {
    json!({"contract": "1.3.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-22T11:00:00+03:00", "level": "needed", "file_id": file_id,
           "sides": {"me": {"lang": "ar", "tz": "Asia/Riyadh", "country": "SA"}, "them": {"lang": "en", "name": "MARKPERSON", "tz": "Europe/London", "country": "GB"}},
           "pack": {"state": "ready", "read": 2, "of": 2}})
}

/// A file in which the website has this price. James sells to our user, so his higher price is the worse one; Sara buys, and it
/// is the other way round. A price that is better for our user has no card. The app of the file has a price of its own, so only the model can say what a
/// number is for. Whatever must never leave the relay has a word in it that stands nowhere else.
pub fn pack(file_id: &str, website: u32) -> Value {
    // Who sells has a lowest price, who buys a highest one.
    let (kind, op, limit, rule) = match file_id {
        "p_sara" => ("client", "at_least", 4_567, "MARKRULE: not below 4,567 for the website"),
        _ => ("supplier", "at_most", 14_567, "MARKRULE: not above 14,567 for the website"),
    };
    let proof = |quote: &str| json!([{"kind": "document", "file_id": "f_MARKDOC", "name": "MARKDOC.pdf", "page": 2, "quote": quote, "quote_lang": "en"}]);
    json!({"pack": "1.0", "version": 1, "workspace_id": 12, "user_id": 31, "file_id": file_id, "kind": kind, "money": {"bare": "SAR", "riyal": "SAR", "dollar": "USD"},
           "topics": [
               {"id": "t-website", "kind": "price", "names": {"en": "Website", "ar": "الموقع", "ur": "ویب سائٹ"}, "words": {"en": ["website", "site"]},
                "deal": {"value": {"kind": "amount", "value": website, "unit": "SAR"}, "proof": proof("MARKQUOTE for the website")}},
               {"id": "t-app", "kind": "price", "names": {"en": "Mobile app", "ar": "التطبيق", "ur": "موبائل ایپ"}, "words": {"en": ["app", "mobile app"]},
                "apart": {"how": "own_price", "proof": proof("MARKQUOTE for the app")}},
           ],
           "names": [{"id": "n-1", "kind": "person", "en": "MARKPERSON", "ar": "MARKPERSON", "ur": "MARKPERSON"}],
           "private": {"rules": [{"id": "r-MARKRULE", "topic": "t-website", "kind": "price", "op": op, "value": {"kind": "amount", "value": limit, "unit": "SAR"}, "text": rule}]}})
}

/// The other side says a price for the website: their line number `n`, with the number in this state.
pub fn price(n: u32, riyals: u32, state: &str, rev: u32) -> Value {
    let (words, text) = (format!("{riyals} riyals"), format!("The website is {riyals} riyals."));
    let from = text.find(&words).expect("it stands there");
    let start_ms = u64::from(n) * 2_000;
    json!({"id": format!("them-{n}"), "side": "them", "n": n, "rev": rev, "state": state, "start_ms": start_ms, "end_ms": start_ms + 1_000, "lang": "en", "ears": 1,
           "heard": {"text": text}, "shown": {"text": text, "from": "ear1"},
           "facts": [{"id": format!("them-{n}/f1"), "kind": "amount", "value": riyals, "unit": "riyal", "state": state, "in_shown": [from, from + words.len()]}]})
}

pub fn total_of(topic: &str) -> Value {
    json!({"act": "offer", "use": "now", "facts": [{"f": "f1", "topic": topic, "is": "total", "use": "now", "stance": "fixed", "better": "unknown", "covers": []}], "includes": [], "open": [], "yes_to": [], "new_topics": [],
           "asks_me": false, "answer_from": "none"})
}

/// The line comes, and both ears agree on it.
pub async fn say_price(app: &mut App<DuplexStream>, n: u32, riyals: u32) {
    app.say("line.final", json!({"line": price(n, riyals, "held", 1)})).await;
    app.say("line.settled", json!({"line": price(n, riyals, "clear", 2)})).await;
}

/// The cards among these messages, and the ends of cards: only the reason of those.
pub fn cards(messages: &[Value]) -> Vec<Value> {
    let of = |message: &Value| match message["of"].as_str() {
        Some("card") => Some(message["data"]["item"].clone()),
        Some("card_gone") => Some(message["data"]["reason"].clone()),
        _ => None,
    };
    messages.iter().filter_map(of).collect()
}

/// The price that a card is about.
pub fn said(card: &Value) -> Option<u64> {
    card["vars"]["now"]["value"].as_u64().or_else(|| card["vars"]["said"]["value"].as_u64())
}
