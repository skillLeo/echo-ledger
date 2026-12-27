//! Every finished line of a call and its translation by the model that the server names, against a pretend OpenAI on 127.0.0.1: what
//! it is asked, what comes back, what is no translation, what it costs, and that its trouble is nobody else's. Without the server's
//! word, the right in the ticket and a relay that is built for it, everything is as if none of this was here. The keys are made-up
//! words, and every sentence is invented.

mod common;
mod hearing;

use std::sync::atomic::{AtomicU64, AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};
use std::time::Duration;

use assist_relay::budget::cost_micros;
use assist_relay::checks::look::FAULTS_IN_A_ROW;
use assist_relay::checks::used::{CostLine, Costs, WhyNot};
use assist_relay::config::{RelayConfig, Secret, Shared};
use assist_relay::hearing::Calls;
use assist_relay::hearing::money::Money;
use assist_relay::hearing::ticket::CallClaims;
use assist_relay::hearing::translate::{AT_ONCE, Done, Translations, Translator, Used};
use assist_relay::provider::Usage;
use axum::extract::{Path, State as Of};
use axum::http::{HeaderMap, StatusCode};
use axum::response::{IntoResponse, Response};
use axum::routing::{get, post};
use hearing::{App, Engine, Relay, signer, ticket, until, with_rights};
use madad_core::names::NameIn;
use madad_record::output::Translate;
use madad_sound::Side;
use serde_json::{Value, json};
use tokio::io::DuplexStream;
use tokio::time::{Instant, sleep, timeout};

const KEY: &str = "made-up-key-of-openai";
const OTHER_KEY: &str = "made-up-key-of-the-doubtful-lines";
const MODEL: &str = "gpt-6-luna";
const DOUBTFUL: &str = "claude-sonnet-5-6";
const LINE: &str = "ہم 4000 پیس مارچ میں بھیجیں گے";
const TEXT: &str = "We will send 4000 pieces in March";

// ---- the pretend companies: OpenAI, and beside it the one for doubtful lines

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
enum Mood {
    Well,
    Never,
    Refuses,
    CutOff,
    Empty,
    Broken,
    Fails(u16),
}

struct Inside {
    mood: Mutex<Mood>,
    takes_ms: AtomicU64,
    asked: Mutex<Vec<(HeaderMap, Value)>>,
    /// The other company: how many lines it was asked for.
    doubtful: AtomicUsize,
    /// Connections that were opened before a line needed one, by the model's name.
    opened: Mutex<Vec<String>>,
    running: AtomicUsize,
}

struct Running(Arc<Inside>);

impl Drop for Running {
    fn drop(&mut self) {
        self.0.running.fetch_sub(1, Ordering::SeqCst);
    }
}

struct Companies {
    base: String,
    inside: Arc<Inside>,
}

fn line_of(text: &str) -> &str {
    let (_, rest) = text.split_once("<line>\n").expect("its beginning");
    rest.split_once("\n</line>").expect("its end").0
}

fn in_english(line: &str) -> String {
    if line == LINE { TEXT.to_owned() } else { format!("In English: {line}") }
}

async fn openai(Of(inside): Of<Arc<Inside>>, headers: HeaderMap, raw: String) -> Response {
    inside.running.fetch_add(1, Ordering::SeqCst);
    let _running = Running(inside.clone());
    let body: Value = serde_json::from_str(&raw).expect("JSON");
    let is_right_key = headers.get("authorization").is_some_and(|key| key == &format!("Bearer {KEY}"));
    inside.asked.lock().unwrap().push((headers, body.clone()));
    // An error of the company repeats what was sent: nothing of it may be in a log.
    let error = |status: u16| (StatusCode::from_u16(status).unwrap(), json!({"error": {"message": raw}}).to_string()).into_response();
    if !is_right_key {
        return error(401);
    }
    let said = |text: &str| json!([{"type": "reasoning", "summary": []}, {"type": "message", "role": "assistant", "content": [{"type": "output_text", "text": text}]}]);
    let text = format!("\"{}\"", in_english(line_of(body["input"].as_str().expect("a text"))));
    let mood = *inside.mood.lock().unwrap();
    let (output, status) = match mood {
        Mood::Never => std::future::pending().await,
        Mood::Fails(status) => return error(status),
        Mood::Refuses => (json!([{"type": "message", "content": [{"type": "refusal", "refusal": "MARKREFUSAL"}]}]), "completed"),
        Mood::CutOff => (said("We will send 40"), "incomplete"),
        Mood::Empty => (said(" \n "), "completed"),
        Mood::Well | Mood::Broken => (said(&text), "completed"),
    };
    sleep(Duration::from_millis(inside.takes_ms.load(Ordering::SeqCst))).await;
    let mut answer = json!({"id": "resp_1", "object": "response", "status": status, "model": body["model"], "output": output,
                            "usage": {"input_tokens": 400, "input_tokens_details": {"cached_tokens": 100}, "output_tokens": 20, "total_tokens": 420}})
    .to_string();
    if mood == Mood::Broken {
        answer.truncate(answer.len() / 2);
    }
    answer.into_response()
}

async fn the_other(Of(inside): Of<Arc<Inside>>, raw: String) -> Response {
    inside.doubtful.fetch_add(1, Ordering::SeqCst);
    let body: Value = serde_json::from_str(&raw).expect("JSON");
    let text = in_english(line_of(body["messages"][0]["content"][0]["text"].as_str().expect("a text")));
    json!({"content": [{"type": "text", "text": text}], "stop_reason": "end_turn", "usage": {"input_tokens": 300, "output_tokens": 25}}).to_string().into_response()
}

async fn about(Of(inside): Of<Arc<Inside>>, Path(model): Path<String>, headers: HeaderMap) -> Response {
    assert_eq!(headers["authorization"], format!("Bearer {KEY}"));
    inside.opened.lock().unwrap().push(model);
    "{}".into_response()
}

impl Companies {
    async fn start() -> Companies {
        let inside = Arc::new(Inside {
            mood: Mutex::new(Mood::Well),
            takes_ms: AtomicU64::new(5),
            asked: Mutex::default(),
            doubtful: AtomicUsize::new(0),
            opened: Mutex::default(),
            running: AtomicUsize::new(0),
        });
        let app = axum::Router::new()
            .route("/v1/responses", post(openai))
            .route("/v1/messages", post(the_other))
            .route("/v1/models/{model}", get(about))
            .with_state(inside.clone());
        let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
        let base = format!("http://{}", listener.local_addr().unwrap());
        tokio::spawn(async move { axum::serve(listener, app).await.unwrap() });
        Companies { base, inside }
    }

    fn mood(&self, mood: Mood) {
        *self.inside.mood.lock().unwrap() = mood;
    }

    fn asked(&self) -> Vec<Value> {
        self.inside.asked.lock().unwrap().iter().map(|(_, body)| body.clone()).collect()
    }

    fn times(&self) -> usize {
        self.inside.asked.lock().unwrap().len()
    }

    fn running(&self) -> usize {
        self.inside.running.load(Ordering::SeqCst)
    }

    fn doubtful(&self) -> usize {
        self.inside.doubtful.load(Ordering::SeqCst)
    }

    /// A relay that is built for it, with both keys and the server's switches.
    fn translator(&self, config: Arc<Shared<RelayConfig>>, bills: Arc<Bills>) -> Translator {
        let translator = Translator::at(&self.base, config, bills).with_every_line(&self.base);
        translator.take_key(Some(Secret::new(OTHER_KEY)));
        translator.take_key_of_openai(Some(Secret::new(KEY)));
        translator.take_rows(&serde_json::from_value(switches()).expect("rows"));
        translator
    }
}

#[derive(Debug, Default)]
struct Bills(Mutex<Vec<CostLine>>);

impl Costs for Bills {
    fn wrote(&self, line: &CostLine) {
        self.0.lock().unwrap().push(line.clone());
    }
}

impl Bills {
    fn all(&self) -> Vec<CostLine> {
        self.0.lock().unwrap().clone()
    }
}

fn switches() -> Value {
    let room = json!({"at_once": null, "a_minute": null, "a_day": null, "wait_seconds": 0});
    json!({"engines": {}, "companies": {"anthropic": room, "openai": room},
           "asks": {"translation": {"models": [DOUBTFUL], "timeout_ms": 3_000, "most_asks": 1_000, "most_cents": 1_000},
                    "every_line": {"models": [MODEL], "timeout_ms": 2_000, "most_asks": 1_000, "most_cents": 1_000}}})
}

/// What one answer of it uses: a part of it was cached.
fn cost() -> u64 {
    let one = Usage { input_tokens: 300, cached_input_tokens: 100, output_tokens: 20, ..Usage::default() };
    cost_micros(RelayConfig::built_in().model(MODEL).expect("a price"), &one)
}

// ---- a call

fn doubtful(n: u32, text: &str) -> Translate {
    serde_json::from_value(json!({"line_id": format!("them-{n}"), "text": text, "from": "ur", "to": "en", "keep": []})).expect("a job")
}

fn every(n: u32, text: &str) -> Translate {
    Translate { every_line: true, ..doubtful(n, text) }
}

struct Call {
    lines: Translations,
    translator: Arc<Translator>,
    bills: Arc<Bills>,
    money: Money,
    used: Used,
}

impl Call {
    fn new(companies: &Companies) -> Call {
        Call::with(companies, Money::of(1_000))
    }

    fn with(companies: &Companies, money: Money) -> Call {
        let (bills, used) = (Arc::new(Bills::default()), Used::default());
        let config = Arc::new(Shared::new(RelayConfig::built_in()));
        let translator = Arc::new(companies.translator(config, bills.clone()));
        let lines = Translations::new(translator.clone(), "c-1", Instant::now(), money.clone(), used.clone());
        Call { lines, translator, bills, money, used }
    }

    fn switch(&self, change: impl FnOnce(&mut Value)) {
        let mut rows = switches();
        change(&mut rows);
        self.translator.take_rows(&serde_json::from_value(rows).expect("rows"));
    }

    fn ask(&mut self, job: Translate) {
        if job.every_line {
            self.lines.ask_every_line(job, Some(Side::Them), &[], &[]);
        } else {
            self.lines.ask(job, &[], &[]);
        }
    }

    async fn next(&mut self) -> Done {
        timeout(Duration::from_secs(5), self.lines.next()).await.expect("no line waits for ever")
    }

    /// Until so many of its questions are with the company. They go on only while the call waits for the next end, as it always does.
    async fn until_running(&mut self, companies: &Companies, questions: usize) {
        tokio::select! {
            () = until("the questions", || companies.running() == questions) => {}
            done = self.lines.next() => panic!("{done:?} ended before that"),
        }
    }

    async fn answer(&mut self, job: Translate) -> Result<String, WhyNot> {
        self.ask(job);
        self.next().await.answer
    }
}

#[tokio::test]
async fn it_gets_the_line_the_way_it_was_measured_and_the_call_pays_for_it() {
    let companies = Companies::start().await;
    let mut call = Call::new(&companies);
    let before = [(Side::Them, "سلام"), (Side::Me, "جی بتائیں")];
    let name = NameIn { id: "n-1".to_owned(), kind: Some("person".to_owned()), forms: vec!["Kamran".to_owned(), "کامران".to_owned()] };
    call.lines.ask_every_line(every(3, LINE), Some(Side::Them), &before, &[name]);
    let done = call.next().await;
    // The quotes that the model puts around it are not said.
    assert_eq!((done.answer, done.by), (Ok(TEXT.to_owned()), Some(MODEL)));

    let (headers, body) = companies.inside.asked.lock().unwrap()[0].clone();
    assert_eq!((headers["content-type"].to_str().unwrap(), headers.get("x-api-key")), ("application/json", None));
    let mut fields: Vec<&String> = body.as_object().unwrap().keys().collect();
    fields.sort();
    assert_eq!(fields, ["input", "instructions", "max_output_tokens", "model", "reasoning", "store"]);
    assert_eq!((&body["model"], &body["reasoning"], &body["store"]), (&json!(MODEL), &json!({"effort": "none"}), &json!(false)));
    let input = "<before>\nthe other person: سلام\nour user: جی بتائیں\n</before>\n<names>\nKamran = کامران\n</names>\n<speaker>the other person, not known</speaker>\n<to>our user, not known</to>\n";
    assert_eq!(body["input"], format!("{input}<line>\n{LINE}\n</line>"));
    assert!(body["instructions"].as_str().unwrap().starts_with("Translate one line of a live business phone call from Urdu to English."));
    let most = body["max_output_tokens"].as_u64().unwrap();
    assert!((200..600).contains(&most), "room for twice the line, and not for a story: {most}");

    let bills = call.bills.all();
    let [bill] = bills.as_slice() else { panic!("one line, one bill: {bills:?}") };
    assert_eq!((bill.call.as_str(), bill.kind, bill.model, bill.how), ("c-1", "every_line", MODEL, "measured"));
    assert_eq!((bill.input, bill.cached, bill.output, bill.micro_usd), (300, 100, 20, cost()));
    assert!(cost() > 0);
    // It is a part of the money of the call, and has a count of its own beside the doubtful lines.
    assert_eq!((call.money.used(), call.used.every_line_so_far(), call.used.so_far()), (cost(), (1, cost()), (0, 0)));
}

/// The app has a translation already. So nobody asks a second time, and each line that left has its bill.
#[tokio::test]
async fn what_is_no_whole_answer_is_none() {
    use WhyNot::{Busy, Down, NoKey, Refused, Unreadable};
    let companies = Companies::start().await;
    let moods = [
        (Mood::Refuses, Refused),
        (Mood::CutOff, Unreadable),
        (Mood::Empty, Unreadable),
        (Mood::Broken, Unreadable),
        (Mood::Fails(500), Down),
        (Mood::Fails(429), Busy),
        (Mood::Fails(401), NoKey),
    ];
    for (mood, why) in moods {
        let mut call = Call::new(&companies);
        companies.mood(mood);
        let before = companies.times();
        assert_eq!(call.answer(every(1, LINE)).await, Err(why), "{mood:?}");
        assert_eq!((companies.times() - before, call.bills.all().len()), (1, 1), "{mood:?}");
        assert_eq!(call.money.used(), call.bills.all()[0].micro_usd, "{mood:?}");
    }
}

#[tokio::test]
async fn it_waits_as_long_as_the_server_says_and_never_longer_than_for_a_doubtful_line() {
    let companies = Companies::start().await;
    companies.mood(Mood::Never);
    let mut call = Call::new(&companies);
    for (says_ms, waits_ms) in [(150, 150), (60_000, 3_000)] {
        call.switch(|rows| rows["asks"]["every_line"]["timeout_ms"] = json!(says_ms));
        let from = Instant::now();
        assert_eq!(call.answer(every(1, LINE)).await, Err(WhyNot::Late));
        let took = from.elapsed().as_millis();
        // A busy machine is later, and never so late as the usual 2 seconds for the first of them.
        assert!((waits_ms..waits_ms + 1_500).contains(&took), "{took} ms and not {waits_ms}");
    }
    until("nobody waits for it any more", || companies.running() == 0).await;
}

#[tokio::test]
async fn nobody_is_asked_without_the_row_the_key_the_room_the_money_or_a_way_to_the_company() {
    let companies = Companies::start().await;
    let mut call = Call::new(&companies);
    let shut: [(&str, fn(&mut Value)); 7] = [
        ("no row", |rows| rows["asks"]["every_line"] = Value::Null),
        ("no model", |rows| rows["asks"]["every_line"]["models"] = json!([])),
        ("nobody knows this model", |rows| rows["asks"]["every_line"]["models"] = json!(["gpt-6-lunar"])),
        ("a company without a way here", |rows| rows["asks"]["every_line"]["models"] = json!(["gemini-3.8-flash"])),
        ("the company of the other way", |rows| rows["asks"]["every_line"]["models"] = json!([DOUBTFUL])),
        ("no word on the room", |rows| rows["companies"]["openai"] = Value::Null),
        ("no money for it", |rows| rows["asks"]["every_line"]["most_cents"] = json!(0)),
    ];
    for (n, (what, change)) in (1..).zip(shut) {
        let mut rows = switches();
        change(&mut rows);
        // What the server leaves out is not there at all.
        for part in ["asks", "companies"] {
            rows[part].as_object_mut().unwrap().retain(|_, row| !row.is_null());
        }
        call.translator.take_rows(&serde_json::from_value(rows).expect("rows"));
        assert!(call.answer(every(n, LINE)).await.is_err(), "{what}");
        assert!(call.answer(doubtful(n + 50, LINE)).await.is_ok(), "{what}: the doubtful lines go on");
    }
    call.switch(|_| {});
    call.translator.take_key_of_openai(None);
    assert_eq!(call.answer(every(20, LINE)).await, Err(WhyNot::NoKey));
    call.translator.take_key_of_openai(Some(Secret::new(KEY)));
    assert!(call.answer(every(21, LINE)).await.is_ok());

    // The money of the call is one purse for all.
    let mut poor = Call::with(&companies, Money::of(0));
    assert_eq!(poor.answer(every(1, LINE)).await, Err(WhyNot::NoMoney));
    assert_eq!(companies.times(), 1);

    // A relay that is not built for it asks nobody, whatever the server says.
    if option_env!("MADAD_ALL_ON").is_none_or(str::is_empty) {
        let config = Arc::new(Shared::new(RelayConfig::built_in()));
        let plain = Arc::new(Translator::at(&companies.base, config, Arc::new(Bills::default())));
        plain.take_key_of_openai(Some(Secret::new(KEY)));
        plain.take_rows(&serde_json::from_value(switches()).expect("rows"));
        let mut lines = Translations::new(plain, "c-1", Instant::now(), Money::of(1_000), Used::default());
        lines.open_every_line();
        lines.ask_every_line(every(1, LINE), None, &[], &[]);
        assert_eq!(lines.next().await.answer, Err(WhyNot::Off));
        assert_eq!((companies.times(), companies.inside.opened.lock().unwrap().len()), (1, 0));
    }
}

#[tokio::test]
async fn a_call_has_only_so_many_lines_and_so_much_money_for_it() {
    let companies = Companies::start().await;
    let mut call = Call::new(&companies);
    call.switch(|rows| rows["asks"]["every_line"]["most_asks"] = json!(2));
    let mut answers = Vec::new();
    for n in 1..=3 {
        answers.push(call.answer(every(n, &format!("{LINE} {n}"))).await.is_ok());
    }
    assert_eq!((answers, companies.times()), (vec![true, true, false], 2));
    // That has nothing to do with the doubtful ones, and theirs nothing with these.
    assert!(call.answer(doubtful(9, LINE)).await.is_ok());
    call.switch(|rows| rows["asks"]["translation"]["most_asks"] = json!(1));
    assert_eq!(call.answer(doubtful(10, "ہم اتوار کو آئیں گے")).await, Err(WhyNot::NoMoney));
    assert!(call.answer(every(11, "ہم اتوار کو آئیں گے")).await.is_ok());
}

/// The company of one way is down, or slow: the lines of the other way neither wait nor stop.
#[tokio::test]
async fn the_trouble_of_one_company_is_not_that_of_the_other() {
    let companies = Companies::start().await;
    let mut call = Call::new(&companies);
    companies.mood(Mood::Never);
    for n in 1..=u32::try_from(AT_ONCE).unwrap() + 2 {
        call.ask(every(n, LINE));
    }
    call.ask(doubtful(50, LINE));
    let first = call.next().await;
    assert_eq!((first.job.line_id.as_str(), first.answer), ("them-50", Ok(TEXT.to_owned())), "it waits for no place of theirs");
    call.lines.forget();

    let mut call = Call::new(&companies);
    companies.mood(Mood::Fails(500));
    let before = companies.times();
    for n in 1..=FAULTS_IN_A_ROW {
        assert_eq!(call.answer(every(n, LINE)).await, Err(WhyNot::Down));
    }
    assert_eq!(call.answer(every(40, LINE)).await, Err(WhyNot::Paused));
    assert_eq!(companies.times() - before, usize::try_from(FAULTS_IN_A_ROW).unwrap(), "it is left alone now");
    let seen = companies.doubtful();
    assert!(call.answer(doubtful(41, LINE)).await.is_ok());
    assert_eq!(companies.doubtful(), seen + 1);
}

#[tokio::test]
async fn other_words_take_the_place_of_the_ones_that_were_asked() {
    let companies = Companies::start().await;
    companies.inside.takes_ms.store(400, Ordering::SeqCst);
    let mut call = Call::new(&companies);
    call.ask(every(1, LINE));
    // The same words again are one question. Another person's line in the same moment is its own.
    call.ask(every(1, LINE));
    call.ask(Translate { line_id: "me-1".to_owned(), ..every(1, "ٹھیک ہے، ہم مارچ میں لیں گے") });
    call.until_running(&companies, 2).await;
    call.ask(every(1, "ہم 5000 پیس مارچ میں بھیجیں گے"));
    let mut ended = [call.next().await, call.next().await];
    ended.sort_by(|a, b| a.job.line_id.cmp(&b.job.line_id));
    let texts: Vec<(&str, &str)> = ended.iter().map(|done| (done.job.line_id.as_str(), done.job.text.as_str())).collect();
    assert_eq!(texts, [("me-1", "ٹھیک ہے، ہم مارچ میں لیں گے"), ("them-1", "ہم 5000 پیس مارچ میں بھیجیں گے")]);
    assert!(timeout(Duration::from_millis(500), call.lines.next()).await.is_err(), "nothing comes for the old words");
    assert_eq!((companies.times(), call.bills.all().len()), (3, 3), "the one that nobody wanted any more has its bill too");
}

#[tokio::test]
async fn no_word_and_no_key_can_be_printed() {
    let companies = Companies::start().await;
    let mut call = Call::new(&companies);
    call.ask(every(1, LINE));
    let done = call.next().await;
    let printed = format!("{:?} {:?} {done:?}", call.lines, call.translator);
    let in_line = LINE.split_whitespace().last().unwrap();
    assert!(!printed.contains(KEY) && !printed.contains(in_line) && !printed.contains(TEXT), "{printed}");
}

// ---- the whole way

const RIGHTS: &[&str] = &["translate", "every_line"];
const A_MOMENT: Duration = Duration::from_millis(250);

struct World {
    relay: Relay,
    companies: Companies,
    bills: Arc<Bills>,
}

type MakesTranslator = fn(&Companies, Arc<Shared<RelayConfig>>, Arc<Bills>) -> Translator;

impl World {
    async fn new() -> World {
        World::of(|companies, config, bills| companies.translator(config, bills)).await
    }

    async fn of(translator: MakesTranslator) -> World {
        let companies = Companies::start().await;
        let mut config = RelayConfig::built_in();
        config.calls.enabled = true;
        config.calls.keys = vec![signer().public()];
        let config = Arc::new(Shared::new(config));
        let (engine, bills) = (Arc::new(Engine::default()), Arc::new(Bills::default()));
        let translator = Arc::new(translator(&companies, config.clone(), bills.clone()));
        let calls = Calls::with_translator(config.clone(), "echoledger", engine.clone(), translator);
        World { relay: Relay { calls, config, engine }, companies, bills }
    }

    /// The call, and what the relay says first.
    async fn call(&self, claims: &CallClaims) -> (App<DuplexStream>, Value) {
        let mut app = self.relay.open(claims).await.expect("a place");
        let ready = app.next().await;
        app.state("live", "on").await;
        (app, ready)
    }
}

fn finished(side: &str, n: u64, text: &str) -> Value {
    let at = n * 2_000;
    json!({"line": {"id": format!("{side}-{n}"), "side": side, "n": n, "rev": 1, "state": "held", "start_ms": at, "end_ms": at + 1_500, "lang": "ur", "ears": 1,
                    "heard": {"text": text}, "shown": {"text": text, "from": "ear1"}, "facts": []}})
}

fn asked_for(line_id: &str, text: &str) -> Value {
    json!({"line_id": line_id, "text": text, "from": "ur", "to": "en", "keep": [], "every_line": true})
}

#[tokio::test]
async fn the_app_asks_for_a_line_and_hears_which_question_it_answers() {
    let world = World::new().await;
    let (mut app, ready) = world.call(&with_rights(Some(RIGHTS))).await;
    assert_eq!(ready["rights"], json!(RIGHTS));
    // The connection is there before the first line, and nothing of the call went along.
    until("the connection", || !world.companies.inside.opened.lock().unwrap().is_empty()).await;
    assert_eq!((*world.companies.inside.opened.lock().unwrap()).as_slice(), [MODEL]);

    for n in 1..=8 {
        app.say("line.final", finished(if n % 2 == 0 { "me" } else { "them" }, n, &format!("یہ بات نمبر {n} ہے"))).await;
    }
    app.say("line.final", finished("them", 9, LINE)).await;
    app.job("translate", asked_for("them-9", LINE)).await;
    let data = json!({"text": TEXT, "again": false, "by": MODEL, "every_line": true});
    assert_eq!(app.next().await, json!({"type": "result", "call": "c_1", "line_id": "them-9", "text": LINE, "of": "translation", "data": data}));
    let input = world.companies.asked()[0]["input"].as_str().unwrap().to_owned();
    let before: Vec<&str> = input.lines().filter(|line| line.contains("یہ بات نمبر")).collect();
    let wanted: Vec<String> = (3..=8).map(|n| format!("{}: یہ بات نمبر {n} ہے", if n % 2 == 0 { "our user" } else { "the other person" })).collect();
    assert_eq!(before, wanted, "the last six, the oldest first, each with who said it");
    assert!(input.contains("<speaker>the other person, not known</speaker>\n<to>our user, not known</to>"), "{input}");

    // Nothing comes of it: the app hears for which words, because by then the line may have others.
    world.companies.mood(Mood::Refuses);
    app.job("translate", asked_for("them-9", "ہم 5000 پیس مارچ میں بھیجیں گے")).await;
    let nobody = json!({"type": "not_here", "call": "c_1", "do": "translate", "line_id": "them-9", "every_line": true, "text": "ہم 5000 پیس مارچ میں بھیجیں گے"});
    assert_eq!(app.next().await, nobody);
    let kinds: Vec<&str> = world.bills.all().iter().map(|bill| bill.kind).collect();
    assert_eq!(kinds, ["every_line", "every_line"]);
}

/// Without the right, and in a relay that is not built for it, a call is as it was: no word of the right, and a doubtful line goes the
/// way it always went.
#[tokio::test]
async fn without_the_right_or_the_build_nothing_of_it_is_there() {
    let told = json!({"text": TEXT, "again": false, "by": DOUBTFUL});
    let wanted = json!({"type": "result", "call": "c_1", "line_id": "them-1", "text": LINE, "of": "translation", "data": told});
    let plain = |companies: &Companies, config: Arc<Shared<RelayConfig>>, bills: Arc<Bills>| {
        let translator = Translator::at(&companies.base, config, bills);
        translator.take_key(Some(Secret::new(OTHER_KEY)));
        translator.take_key_of_openai(Some(Secret::new(KEY)));
        translator.take_rows(&serde_json::from_value(switches()).expect("rows"));
        translator
    };
    let is_built = option_env!("MADAD_ALL_ON").is_some_and(|on| !on.is_empty());
    let mut worlds = vec![(World::new().await, &["translate"] as &[&str]), (World::new().await, &["every_line", "checks"])];
    if !is_built {
        worlds.push((World::of(plain).await, RIGHTS));
    }
    for (world, rights) in worlds {
        let (mut app, ready) = world.call(&with_rights(Some(rights))).await;
        let without: Vec<&str> = rights.iter().copied().filter(|right| *right != "every_line").collect();
        assert_eq!(ready["rights"], json!(without));
        app.job("translate", asked_for("them-1", LINE)).await;
        assert_eq!(app.next().await["type"], "not_here");
        if rights.contains(&"translate") {
            let mut job = asked_for("them-1", LINE);
            job.as_object_mut().unwrap().remove("every_line");
            app.job("translate", job).await;
            assert_eq!(app.next().await, wanted);
        }
        assert_eq!((world.companies.times(), world.companies.inside.opened.lock().unwrap().len()), (0, 0), "{rights:?}");
    }
}

/// The other person's file, our user's name and everything else the relay knows of a call stay here.
#[tokio::test]
async fn nothing_but_the_lines_who_speaks_and_the_names_goes_to_the_company() {
    let world = World::new().await;
    let claims = CallClaims { sub: "MARKPERSON".into(), ws: "MARKSPACE".into(), dev: "MARKDEVICE".into(), rights: with_rights(Some(RIGHTS)).rights, ..ticket("user-1", "ws-1", "c-1") };
    let (mut app, _) = world.call(&claims).await;
    let sides = json!({"me": {"lang": "ur", "name": "MARKME"}, "them": {"lang": "ur", "name": "MARKTHEM"}});
    app.say("call.state", json!({"contract": "1.3.0", "state": "live", "captions": "on", "checks": "on", "title": "MARKTITLE", "brief": "MARKBRIEF", "sides": sides})).await;
    app.say("names", json!({"names": [{"id": "n-1", "kind": "person", "forms": ["Kamran", "کامران"]}, {"id": "n-2", "kind": "person", "forms": ["MARKNAME", "مارکنیم"]}]})).await;
    for n in 1..=40_u64 {
        let text = format!("کامران نے {n} پیس مانگے ہیں");
        let mut line = finished("them", n, &text);
        line["line"]["shown"]["note"] = json!("MARKNOTE");
        app.say("line.final", line).await;
        let mut job = asked_for(&format!("them-{n}"), &text);
        job["brief"] = json!("MARKBRIEF");
        app.job("translate", job).await;
        while app.next().await["of"] != "translation" {}
    }
    let asked = world.companies.asked();
    assert_eq!(asked.len(), 40);
    for (n, body) in asked.iter().enumerate() {
        let body = body.to_string();
        assert!(!body.contains("MARK") && !body.contains("مارکنیم") && !body.contains("c-1") && !body.contains("c_1") && !body.contains("them-"), "question {n}: {body}");
        assert!(body.contains("Kamran = کامران"), "the name that is said goes along: {body}");
        assert_eq!(body.matches("پیس مانگے ہیں").count() - 1, n.min(6), "question {n}");
    }
}

/// The server takes the right away in the middle of a call. Whoever waits is told, and the doubtful lines go on.
#[tokio::test]
async fn a_newer_ticket_without_the_right_ends_it() {
    let world = World::new().await;
    let (mut app, _) = world.call(&with_rights(Some(RIGHTS))).await;
    let newer = hearing::number(2, with_rights(Some(&["translate"])));
    app.say("ticket", json!({"token": hearing::signed(&newer)})).await;
    assert_eq!(app.next().await["rights"], json!(["translate"]));
    app.job("translate", asked_for("them-1", LINE)).await;
    assert_eq!(app.next().await["type"], "not_here");
    assert_eq!(world.companies.times(), 0);
    assert_eq!(app.stay(A_MOMENT).await, Vec::<Value>::new());
}
