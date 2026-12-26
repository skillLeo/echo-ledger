//! The company of the models takes no request of our account: its credit is used up. One question of all calls hears that. Then
//! none leaves for five minutes, the app is told once and calmly, and what code alone does goes on. The first answer ends it.
//! The server and the company only pretend, on 127.0.0.1. All words, names and numbers here are invented.

mod checks;
mod common;
mod hearing;

use std::sync::atomic::{AtomicBool, AtomicU64, Ordering};
use std::sync::{Arc, Mutex};
use std::time::Duration;

use assist_relay::checks::run::Kit;
use assist_relay::checks::{missed, say};
use assist_relay::config::{RelayConfig, Secret, Shared};
use assist_relay::hearing::Calls;
use assist_relay::hearing::translate::Translator;
use assist_relay::internal::{InternalApi, Report, ReportRecorder};
use assist_relay::provider::rest::PAUSE;
use assist_relay::provider::{Refusal, Rest};
use axum::extract::State as Of;
use axum::http::StatusCode;
use axum::response::{IntoResponse, Response};
use checks::{A_MOMENT, Bills, Files, KEY, Model, cards, give, james, listen, pack, said, say_price, state, switches, total_of, with_file};
use common::SECRET;
use hearing::{App, Engine, Relay, signer, ticket};
use serde_json::{Value, json};
use tokio::io::DuplexStream;
use tokio::time::Instant;

const KEEP: &str = "For the website we agreed on 5,000 riyals. Shall we stay with that?\nاتفقنا على 5,000 ريال للموقع. هل نبقى على اتفاقنا؟";
/// However busy this machine is, by then it is there.
const AT_LAST: Duration = Duration::from_secs(20);

struct Company {
    is_empty: AtomicBool,
    model: Arc<Model>,
    /// Every question, also those it refused.
    asked: Mutex<Vec<String>>,
}

async fn company(Of(company): Of<Arc<Company>>, body: String) -> Response {
    company.asked.lock().unwrap().push(body.clone());
    if company.is_empty.load(Ordering::SeqCst) {
        let message = "Your credit balance is too low to access the Anthropic API. Please go to Plans & Billing to upgrade or purchase credits.";
        return (StatusCode::BAD_REQUEST, json!({"type": "error", "error": {"type": "invalid_request_error", "message": message}}).to_string()).into_response();
    }
    if body.contains("<line>") {
        let usage = json!({"input_tokens": 310, "output_tokens": 25});
        return json!({"content": [{"type": "text", "text": "In English."}], "stop_reason": "end_turn", "usage": usage}).to_string().into_response();
    }
    checks::answer(Of(company.model.clone()), body).await
}

struct World {
    relay: Relay,
    company: Arc<Company>,
    reports: ReportRecorder,
    bills: Arc<Bills>,
}

impl World {
    /// Everything that asks a model is on, and the company takes nothing.
    async fn without_credit() -> World {
        let model = Arc::new(Model {
            knows: Box::new(|_| total_of("t-website")),
            takes_ms: AtomicU64::new(20),
            asked: Mutex::default(),
            writes: Mutex::new(Box::new(|_| Some(KEEP.into()))),
            wrote_for: Mutex::default(),
        });
        let company_is = Arc::new(Company { is_empty: AtomicBool::new(true), model, asked: Mutex::default() });
        let at = listen(axum::Router::new().route("/v1/messages", axum::routing::post(company)).with_state(company_is.clone())).await;
        let files = Arc::new(Files::default());
        files.has(&pack("p_james", 5_000));
        let files_at = listen(axum::Router::new().route("/api/internal/madad/calls/pack", axum::routing::post(give)).with_state(files)).await;

        let mut config = RelayConfig::built_in();
        config.calls.enabled = true;
        config.calls.keys = vec![signer().public()];
        let config = Arc::new(Shared::new(config));
        let mut rows = switches();
        let row = |models: &[&str]| json!({"models": models, "timeout_ms": 3_000, "most_asks": 100, "most_cents": 15});
        let translate = &config.get().translate;
        rows["asks"]["sentence"] = row(&[say::MODEL]);
        rows["asks"]["short_reply"] = row(&[say::SHORT_MODEL]);
        rows["asks"]["missed"] = row(&[missed::MODEL]);
        rows["asks"]["translation"] = row(&[&translate.first.model, &translate.again.model]);
        let rows = serde_json::from_value(rows).expect("rows");

        let (engine, bills, reports) = (Arc::new(Engine::default()), Arc::new(Bills::default()), ReportRecorder::default());
        let rest = Rest::new(Arc::new(reports.clone()));
        let kit = Arc::new(Kit::at(&at, config.clone(), bills.clone()).sharing(rest.clone()));
        let translator = Arc::new(Translator::at(&at, config.clone(), bills.clone()).sharing(rest));
        kit.take_key(Some(Secret::new(KEY)));
        translator.take_key(Some(Secret::new(KEY)));
        kit.take_rows(&rows);
        translator.take_rows(&rows);
        let calls = Calls::with_models(config.clone(), "echoledger", engine.clone(), kit, translator);
        calls.fetch_packs(Arc::new(InternalApi::new(&files_at, vec![Secret::new(SECRET)]).unwrap()));
        World { relay: Relay { calls, config, engine }, company: company_is, reports, bills }
    }

    fn asked(&self) -> usize {
        self.company.asked.lock().unwrap().len()
    }

    fn told_the_server(&self) -> usize {
        self.reports.reports().iter().filter(|report| matches!(report, Report::Refused(Refusal::NoCredit))).count()
    }
}

async fn until(app: &mut App<DuplexStream>, is_there: impl Fn(&[Value]) -> bool) -> Vec<Value> {
    let (end, mut came) = (Instant::now() + AT_LAST, Vec::new());
    while !is_there(&came) {
        assert!(Instant::now() < end, "only: {came:?}");
        came.extend(app.stay(Duration::from_millis(10)).await);
    }
    came.extend(app.stay(A_MOMENT).await);
    came
}

fn of_type<'m>(messages: &'m [Value], kind: &str) -> Vec<&'m Value> {
    messages.iter().filter(|message| message["type"] == kind).collect()
}

fn results<'m>(messages: &'m [Value], of: &str) -> Vec<&'m Value> {
    messages.iter().filter(|message| message["of"] == of).collect()
}

/// Pressed after line `n` was said.
async fn everything_that_asks_a_model(app: &mut App<DuplexStream>, n: u32) {
    app.at_ms = u64::from(n) * 2_000 + 1_500;
    let id = |kind: &str| format!("{kind}-{n}");
    let command = |command: &str, data: Value| json!({"command": command, "command_id": id(command), "call": app.call, "data": data});
    let (ask, missed) = (command("say.ask", json!({"text": ""})), command("say.missed", json!({})));
    app.job("translate", json!({"line_id": id("them"), "text": "ہم 6000 کی بات کر رہے تھے", "from": "ur", "to": "en", "keep": []})).await;
    app.job("command", ask).await;
    app.job("command", missed).await;
}

#[tokio::test]
async fn one_question_hears_it_and_then_every_call_is_quiet_and_goes_on() {
    let world = World::without_credit().await;
    let mut app = world.relay.open(&james()).await.expect("a place");
    let ready = app.next().await;
    assert_eq!((&ready["type"], ready.get("sentences"), ready.get("sentences_why")), (&json!("ready"), None, None), "nobody knows it yet");
    app.say("call.state", state(Some("p_james"))).await;
    app.stay(A_MOMENT).await;

    say_price(&mut app, 1, 5_600).await;
    let mut came = until(&mut app, |came| !of_type(came, "sentences").is_empty() && !of_type(came, "looks").is_empty()).await;
    assert_eq!((world.asked(), world.told_the_server()), (1, 1));
    for n in 2..=7 {
        say_price(&mut app, n, 5_600 + n * 10).await;
        everything_that_asks_a_model(&mut app, n).await;
        came.extend(app.stay(A_MOMENT).await);
    }
    assert_eq!((world.asked(), world.told_the_server()), (1, 1), "one question of all, and the server hears it once");

    // It is said once, calmly, and not with every line.
    assert_eq!(of_type(&came, "sentences"), [&json!({"type": "sentences", "call": app.call, "state": "off", "why": "resting"})]);
    assert_eq!(of_type(&came, "looks").len(), 1);
    assert_eq!(of_type(&came, "checks"), Vec::<&Value>::new(), "the checks of this call are not used up");
    let all = json!(came).to_string().to_lowercase();
    for word in ["credit", "balance", "billing", "anthropic", "claude"] {
        assert!(!all.contains(word), "{word}");
    }
    // What was missed is chosen by code, and every line that nobody translates is said to be so.
    let missed = results(&came, "say").into_iter().filter(|say| say["data"]["item"]["purpose"] == "missed").count();
    assert_eq!((missed, of_type(&came, "not_here").len()), (6, 6), "{came:?}");
    // The refused question has its line, and it has cost nothing.
    let bills: Vec<_> = world.bills.0.lock().unwrap().iter().map(|bill| (bill.kind, bill.micro_usd)).collect();
    assert_eq!(bills, [("first_look", 0)]);

    // Another person's call begins meanwhile: it knows at once, and asks nothing.
    let mut other = world.relay.open(&ticket("44", "15", "c-2")).await.expect("a place");
    let ready = other.next().await;
    assert_eq!((&ready["sentences"], &ready["sentences_why"], &ready["looks"]), (&json!("off"), &json!("resting"), &json!("off")));
    everything_that_asks_a_model(&mut other, 1).await;
    other.stay(A_MOMENT).await;
    assert_eq!((world.asked(), world.told_the_server()), (1, 1));
}

/// What our user asks in words is looked for in the file and in the call by code. The pause takes nothing of that away, and what
/// is not known says so and asks nobody. After the pause a wish in words is a question that tries, like every other.
#[tokio::test]
async fn a_question_in_words_has_its_answer_from_the_file_all_the_time() {
    let world = World::without_credit().await;
    let mut app = world.relay.open(&james()).await.expect("a place");
    app.next().await;
    app.say("call.state", state(Some("p_james"))).await;
    app.stay(A_MOMENT).await;
    say_price(&mut app, 1, 5_600).await;
    until(&mut app, |came| !of_type(came, "sentences").is_empty()).await;

    let answered = async |app: &mut App<DuplexStream>, id: &str, text: &str| {
        app.job("command", json!({"command": "say.ask", "command_id": id, "call": app.call, "data": {"text": text}})).await;
        let is_it = |say: &&Value| say["data"]["item"]["command_id"] == id;
        let came = until(app, |came| results(came, "say").iter().any(is_it)).await;
        results(&came, "say").into_iter().find(is_it).expect("an answer")["data"]["item"].clone()
    };
    let known = answered(&mut app, "k-1", "What did we agree for the website?").await;
    assert!(known["note"]["text"].as_str().is_some_and(|text| text.contains("5,000")), "{known}");
    assert!(known["sources"].as_array().is_some_and(|sources| !sources.is_empty()), "with its proof: {known}");
    const WISH: &str = "tell them I will send the plan on Monday";
    for (id, text) in [("k-2", WISH), ("k-3", "What is the VAT in Saudi Arabia?")] {
        let unknown = answered(&mut app, id, text).await;
        assert!(unknown["note"].is_object() && unknown.get("text").is_none() && unknown.get("sources").is_none(), "nothing is guessed: {unknown}");
    }
    assert_eq!((world.asked(), world.told_the_server()), (1, 1));

    world.company.is_empty.store(false, Ordering::SeqCst);
    after_the_pause().await;
    let mut app = world.relay.open(&with_file(1, "p_james", ticket("31", "12", "c-2"))).await.expect("a place");
    assert_eq!(app.next().await["sentences_why"], "resting");
    app.say("call.state", state(Some("p_james"))).await;
    app.stay(A_MOMENT).await;
    app.job("command", json!({"command": "say.ask", "command_id": "k-4", "call": app.call, "data": {"text": WISH}})).await;
    let came = until(&mut app, |came| !of_type(came, "sentences").is_empty()).await;
    assert_eq!((of_type(&came, "sentences")[0]["state"].as_str(), world.asked()), (Some("on"), 2), "{came:?}");
}

#[tokio::test]
async fn after_the_pause_one_question_tries_and_the_first_answer_ends_it_for_all() {
    let world = World::without_credit().await;
    let mut app = world.relay.open(&james()).await.expect("a place");
    app.next().await;
    app.say("call.state", state(Some("p_james"))).await;
    app.stay(A_MOMENT).await;
    say_price(&mut app, 1, 5_600).await;
    until(&mut app, |came| !of_type(came, "sentences").is_empty()).await;

    // Five minutes later it is still so: one more question, one more word to the server, and nothing new for our user.
    let later = |n: u64| with_file(1, "p_james", ticket("31", "12", &format!("c-{n}")));
    after_the_pause().await;
    let mut app = world.relay.open(&later(2)).await.expect("a place");
    assert_eq!(app.next().await["sentences_why"], "resting", "nobody has heard an answer");
    app.say("call.state", state(Some("p_james"))).await;
    app.stay(A_MOMENT).await;
    let mut came = Vec::new();
    for n in 2..=4 {
        say_price(&mut app, n, 5_600 + n * 10).await;
        came.extend(app.stay(A_MOMENT).await);
    }
    assert_eq!((world.asked(), world.told_the_server()), (2, 2));
    assert_eq!((of_type(&came, "sentences").len(), of_type(&came, "looks").len()), (0, 0), "{came:?}");

    // The credit is back.
    world.company.is_empty.store(false, Ordering::SeqCst);
    after_the_pause().await;
    let mut app = world.relay.open(&later(3)).await.expect("a place");
    assert_eq!(app.next().await["sentences_why"], "resting");
    app.say("call.state", state(Some("p_james"))).await;
    app.stay(A_MOMENT).await;
    say_price(&mut app, 5, 5_650).await;
    let mut came = until(&mut app, |came| !of_type(came, "sentences").is_empty() && !of_type(came, "looks").is_empty()).await;
    say_price(&mut app, 6, 5_700).await;
    let wrote = KEEP.lines().next().expect("a sentence");
    let is_there = |came: &[Value]| results(came, "say").iter().any(|say| say["data"]["item"]["text"] == wrote);
    came.extend(until(&mut app, is_there).await);
    assert_eq!(of_type(&came, "sentences"), [&json!({"type": "sentences", "call": app.call, "state": "on"})]);
    assert_eq!(of_type(&came, "looks").iter().map(|told| &told["state"]).collect::<Vec<_>>(), ["on"]);
    assert_eq!(cards(&came).iter().filter_map(said).next_back(), Some(5_700));
    everything_that_asks_a_model(&mut app, 6).await;
    let came = until(&mut app, |came| !results(came, "translation").is_empty()).await;
    assert_eq!((of_type(&came, "not_here").len(), world.told_the_server()), (0, 2));
}

/// The clock goes on, and nothing else has to wait for it.
async fn after_the_pause() {
    tokio::time::pause();
    tokio::time::advance(PAUSE + Duration::from_secs(1)).await;
    tokio::time::resume();
}
