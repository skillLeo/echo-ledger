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
use assist_relay::hearing::ticket::{CallClaims, TranslatorCents};
use assist_relay::hearing::translate::{AT_ONCE, Done, LATE, Translations, Translator, Used};
use assist_relay::provider::Usage;
use axum::extract::{Path, State as Of};
use axum::http::{HeaderMap, StatusCode};
use axum::response::{IntoResponse, Response};
use axum::routing::{get, post};
use hearing::{App, Engine, Relay, signed, signer, ticket, until, with_rights};
use madad_core::names::NameIn;
use madad_record::output::Translate;
use madad_sound::Side;
use madad_translate::UNSURE_RULE;
use serde_json::{Value, json};
use sha2::{Digest, Sha256};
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
    /// The other company: what it was asked for.
    doubtful: Mutex<Vec<Value>>,
    /// How long that one takes, and the error it answers with. 0: none.
    other_takes_ms: AtomicU64,
    other_fails: AtomicU64,
    /// What it answers, whatever it was asked.
    says: Mutex<Option<String>>,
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
    let answer = inside.says.lock().unwrap().clone().unwrap_or_else(|| in_english(line_of(body["input"].as_str().expect("a text"))));
    let text = format!("\"{answer}\"");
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

async fn the_other(Of(inside): Of<Arc<Inside>>, headers: HeaderMap, raw: String) -> Response {
    assert_eq!((headers["x-api-key"].to_str().unwrap(), headers.get("authorization")), (OTHER_KEY, None));
    let body: Value = serde_json::from_str(&raw).expect("JSON");
    inside.doubtful.lock().unwrap().push(body.clone());
    sleep(Duration::from_millis(inside.other_takes_ms.load(Ordering::SeqCst))).await;
    let status = u16::try_from(inside.other_fails.load(Ordering::SeqCst)).unwrap();
    if status > 0 {
        return (StatusCode::from_u16(status).unwrap(), "{}").into_response();
    }
    let text = in_english(line_of(body["messages"][0]["content"][0]["text"].as_str().expect("a text")));
    json!({"content": [{"type": "text", "text": text}], "stop_reason": "end_turn", "usage": {"input_tokens": 300, "cache_read_input_tokens": 700, "cache_creation_input_tokens": null, "output_tokens": 25}}).to_string().into_response()
}

async fn about(Of(inside): Of<Arc<Inside>>, Path(model): Path<String>, headers: HeaderMap) -> Response {
    match model.as_str() {
        DOUBTFUL => assert_eq!((headers["x-api-key"].to_str().unwrap(), headers.get("authorization")), (OTHER_KEY, None)),
        _ => assert_eq!((headers["authorization"].to_str().unwrap(), headers.get("x-api-key")), (format!("Bearer {KEY}").as_str(), None)),
    }
    inside.opened.lock().unwrap().push(model);
    "{}".into_response()
}

impl Companies {
    async fn start() -> Companies {
        let inside = Arc::new(Inside {
            mood: Mutex::new(Mood::Well),
            takes_ms: AtomicU64::new(5),
            asked: Mutex::default(),
            doubtful: Mutex::default(),
            other_takes_ms: AtomicU64::new(0),
            other_fails: AtomicU64::new(0),
            says: Mutex::default(),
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
        self.inside.doubtful.lock().unwrap().len()
    }

    /// A relay with both keys and the server's switches.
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

/// What a test does to the server's rows.
type Change = fn(&mut Value);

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
        timeout(Duration::from_secs(8), self.lines.next()).await.expect("no line waits for ever")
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
    let input = "<before>\nthe other person: سلام\nour user: جی بتائیں\n</before>\n<names>\nKamran = کامران\n</names>\n<speaker>the other person</speaker>\n";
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

/// The server names the model of the other company: it gets its own question over the way of that company, with its key, and the line
/// has the same bill and the same count.
#[tokio::test]
async fn a_model_of_the_other_company_is_asked_over_its_own_way() {
    let companies = Companies::start().await;
    let mut call = Call::new(&companies);
    let by_the_other = |rows: &mut Value| rows["asks"]["every_line"]["models"] = json!([DOUBTFUL]);
    call.switch(by_the_other);
    // It needs nothing of the first company.
    call.translator.take_key_of_openai(None);
    let before = [(Side::Them, "سلام"), (Side::Me, "جی بتائیں")];
    call.lines.ask_every_line(every(3, LINE), Some(Side::Them), &before, &[]);
    let done = call.next().await;
    assert_eq!((done.answer, done.by), (Ok(TEXT.to_owned()), Some(DOUBTFUL)));
    assert_eq!((companies.times(), companies.doubtful()), (0, 1));

    let body = companies.inside.doubtful.lock().unwrap()[0].clone();
    let mut fields: Vec<&String> = body.as_object().unwrap().keys().collect();
    fields.sort();
    assert_eq!(fields, ["max_tokens", "messages", "model", "output_config", "system"]);
    assert_eq!((&body["model"], &body["output_config"]), (&json!(DOUBTFUL), &json!({"effort": "low"})));
    // Its question also says who is spoken to, and has examples behind it.
    let input = "<before>\nthe other person: سلام\nour user: جی بتائیں\n</before>\n<speaker>the other person, not known</speaker>\n<to>our user, not known</to>\n";
    assert!(body["system"][0]["text"].as_str().unwrap().contains("Examples of good translations"));
    assert_eq!(body["messages"], json!([{"role": "user", "content": [{"type": "text", "text": format!("{input}<line>\n{LINE}\n</line>")}]}]));
    assert!(body["system"][0]["text"].as_str().unwrap().starts_with("Translate one line of a live business phone call from Urdu to English."));
    // Behind the fixed part the company may keep it: every line reads it again, for a twentieth of its price.
    assert_eq!(body["system"].as_array().unwrap().len(), 1);
    assert_eq!(body["system"][0]["cache_control"], json!({"type": "ephemeral"}));
    // It always thinks before it writes, and that needs room too.
    let most = body["max_tokens"].as_u64().unwrap();
    assert!((1_200..1_600).contains(&most), "{most}");

    let bills = call.bills.all();
    let [bill] = bills.as_slice() else { panic!("one line, one bill: {bills:?}") };
    let one = cost_micros(RelayConfig::built_in().model(DOUBTFUL).expect("a price"), &Usage { input_tokens: 300, cached_input_tokens: 700, output_tokens: 25, ..Usage::default() });
    assert_eq!((bill.kind, bill.model, bill.how, bill.micro_usd), ("every_line", DOUBTFUL, "measured", one));
    assert_eq!((bill.input, bill.cached, bill.written), (300, 700, 0));
    assert_eq!((call.money.used(), call.used.every_line_so_far(), call.used.so_far()), (one, (1, one), (0, 0)));

    // Its connection is opened there, and again when the server names another model.
    call.lines.open_every_line();
    until("the connection", || companies.inside.opened.lock().unwrap().len() == 1).await;
    call.lines.open_every_line();
    call.translator.take_key_of_openai(Some(Secret::new(KEY)));
    call.switch(|_| {});
    call.lines.open_every_line();
    until("the other connection", || companies.inside.opened.lock().unwrap().len() == 2).await;
    assert_eq!((*companies.inside.opened.lock().unwrap()).as_slice(), [DOUBTFUL, MODEL]);

    // Without the key or the room of its company it is asked nothing, whatever the other one has.
    call.switch(|rows| {
        by_the_other(rows);
        rows["companies"].as_object_mut().unwrap().remove("anthropic");
    });
    assert_eq!(call.answer(every(4, LINE)).await, Err(WhyNot::Off));
    call.switch(by_the_other);
    call.translator.take_key(None);
    assert_eq!(call.answer(every(5, LINE)).await, Err(WhyNot::NoKey));
    assert_eq!((companies.times(), companies.doubtful()), (0, 1));
}

/// What the company may keep is the same for every line of a direction, whatever was said, by whom and about whom. A doubtful line asks
/// for none: such lines are too rare, and its question stays what it was.
#[tokio::test]
async fn the_fixed_part_of_the_question_is_the_same_for_every_line() {
    let companies = Companies::start().await;
    let mut call = Call::new(&companies);
    call.switch(|rows| rows["asks"]["every_line"]["models"] = json!([DOUBTFUL]));
    call.lines.ask_every_line(every(1, LINE), Some(Side::Them), &[(Side::Me, "جی بتائیں")], &[]);
    assert!(call.next().await.answer.is_ok());
    call.lines.ask_every_line(every(2, "ہم کل ملتے ہیں۔"), Some(Side::Me), &[(Side::Them, "سلام"), (Side::Me, LINE)], &[]);
    assert!(call.next().await.answer.is_ok());
    let doubtful = || Translate { every_line: false, ..every(3, "وہ پرسوں آئے گا۔") };
    call.lines.ask(doubtful(), &[], &[]);
    let _ = call.next().await;
    let asked = companies.inside.doubtful.lock().unwrap().clone();
    assert_eq!(asked.len(), 3);
    assert_eq!(asked[0]["system"], asked[1]["system"]);
    assert_ne!(asked[0]["messages"], asked[1]["messages"]);
    assert!(!asked[2].to_string().contains("cache_control"), "{}", asked[2]);
}

fn sha(text: &str) -> String {
    Sha256::digest(text.as_bytes()).iter().map(|byte| format!("{byte:02x}")).collect()
}

/// The short question, in each direction, letter for letter as it was measured (28 December 2026).
#[tokio::test]
async fn the_short_question_is_the_measured_one_in_every_direction() {
    let measured = [
        ("ar", "en", "4efe40f104349b283fe892825ae21ea11378f3d04aae5b220685d23052de71ff"),
        ("en", "ar", "b3efe3c2b83abf82e9c4b8b5f27a3166ef15b9ef484ff8695539da01731dba50"),
        ("en", "ur", "2489210ff6017e4957e33ed62e9f0da73a804ae3528a7fd7d47a876d2fd70e82"),
        ("ur", "en", "e6f1d5d246fb883a839dc69d2de0b2fdf2754a9e4a0aa3a742eda1a029431149"),
        ("ar", "ur", "5c16b6f13df8aaaa2fc5423663464617432a16e7274c2c2bcfcc007715a22d5d"),
        ("ur", "ar", "93770e4e176291b673d9d380e5d0deddcb41984a08eb91ebac42d4871f305b68"),
    ];
    let companies = Companies::start().await;
    let mut call = Call::new(&companies);
    for (n, (from, to, wanted)) in (1..).zip(measured) {
        call.ask(Translate { from: Some(from.to_owned()), to: to.to_owned(), ..every(n, LINE) });
        call.next().await;
        let told = companies.asked().last().unwrap()["instructions"].as_str().unwrap().to_owned();
        assert_eq!(sha(&told), wanted, "{from}-{to}");
    }
}

/// The fixed part of the long question, in each direction, letter for letter as it was measured (28 December 2026). A changed letter is
/// another question, and then nobody knows how good and how fast it is. Into Urdu it is the one with the owner's rules.
#[tokio::test]
async fn the_long_question_is_the_measured_one_in_every_direction() {
    let measured = [
        ("ar", "en", "171952985d46401351fa56ce46a31a0a6c8aa0b229477a18f09751fc295fc065"),
        ("en", "ar", "78a1204324211944d249e075ca72bcc4f6bb3c6b92d19050a12f823b627e5fe1"),
        ("en", "ur", "f8ee1980ee58c81fb9e9137ac55abf90361fa75ef7d903a67b94ae1e61ba4664"),
        ("ur", "en", "ce8334e0a6b403cdc07d88c8ca7111fca3ab4b4006920841be5714b0a3db7234"),
        ("ar", "ur", "db35c6c322d248c4a325526654953514b7b653471631c294b2c2a3e59c521331"),
        ("ur", "ar", "c9e715c7c63e14f13221664f9b0d99610a6342267d0415252c528c2a4b7d01ae"),
    ];
    let companies = Companies::start().await;
    let mut call = Call::new(&companies);
    call.switch(|rows| rows["asks"]["every_line"]["models"] = json!([DOUBTFUL]));
    for (n, (from, to, wanted)) in (1..).zip(measured) {
        call.ask(Translate { from: Some(from.to_owned()), to: to.to_owned(), ..every(n, LINE) });
        call.next().await;
        let told = companies.inside.doubtful.lock().unwrap().last().unwrap()["system"][0]["text"].as_str().unwrap().to_owned();
        assert_eq!(sha(&told), wanted, "{from}-{to}");
    }
}

/// Our user has said of both people whether they are a man or a woman: every model is told so in all six directions, and none for a
/// translation into English, which has no such forms.
#[tokio::test]
async fn a_man_and_a_woman_are_told_apart_in_every_direction() {
    let companies = Companies::start().await;
    let mut call = Call::new(&companies);
    call.switch(|rows| rows["asks"]["every_line"]["models"] = json!([MODEL, DOUBTFUL]));
    for (n, (from, to)) in (1..).zip([("ar", "en"), ("en", "ar"), ("en", "ur"), ("ur", "en"), ("ar", "ur"), ("ur", "ar")]) {
        let job = |n, every_line, forms: Value| {
            let mut job = json!({"line_id": format!("them-{n}"), "text": LINE, "from": from, "to": to, "keep": [], "every_line": every_line});
            job.as_object_mut().unwrap().extend(forms.as_object().unwrap().clone());
            serde_json::from_value::<Translate>(job).expect("a job")
        };
        // The app sends no form for English. Should one come, it goes to nobody.
        let known = json!({"said_by": "him", "said_to": "her"});
        call.ask(job(n, true, known.clone()));
        let _ = (call.next().await, call.next().await);
        let short = companies.asked().last().unwrap().clone();
        let long = companies.inside.doubtful.lock().unwrap().last().unwrap().clone();
        call.ask(job(n + 10, false, known));
        call.next().await;
        let doubtful = companies.inside.doubtful.lock().unwrap().last().unwrap().clone();
        let words = |question: &Value| question["messages"][0]["content"][0]["text"].as_str().unwrap().to_owned();
        let (short, told) = (short["input"].as_str().unwrap().to_owned(), short["instructions"].as_str().unwrap().to_owned());
        if to == "en" {
            for text in [&short, &told, &words(&doubtful)] {
                assert!(!text.contains("a man") && !text.contains("a woman"), "{from}-{to}: {text}");
            }
            continue;
        }
        for text in [&short, &words(&long)] {
            assert!(text.contains("<speaker>the other person, a man</speaker>\n<to>our user, a woman</to>"), "{from}-{to}: {text}");
        }
        assert!(told.contains("whether that is a man or a woman: choose the verbs"), "{from}-{to}: {told}");
        assert!(words(&doubtful).contains("<speaker>a man</speaker>\n<to>a woman</to>"), "{from}-{to}");
    }
    // Only one of the two is known, and a word that this relay does not know counts as not said.
    let one = json!({"line_id": "me-40", "text": "Yes, I will do it myself.", "from": "en", "to": "ur", "keep": [], "every_line": true, "said_by": "her", "said_to": "both"});
    call.ask(serde_json::from_value(one).expect("a job"));
    let _ = (call.next().await, call.next().await);
    assert!(companies.asked().last().unwrap()["input"].as_str().unwrap().contains("a woman</speaker>\n<to>our user, not known</to>"));
}

/// A greeting waits for no model, and it has the form all the same.
#[tokio::test]
async fn a_greeting_has_the_form_and_asks_nobody() {
    let companies = Companies::start().await;
    let mut call = Call::new(&companies);
    let rows = [
        ("How are you?", "ur", json!({"said_to": "her"}), "آپ کیسی ہیں؟"),
        ("How are you?", "ur", json!({"said_to": "him", "said_by": "her"}), "آپ کیسے ہیں؟"),
        ("How are you?", "ur", json!({}), "آپ کیسے ہیں؟"),
        ("Can you hear me?", "ar", json!({"said_to": "her"}), "هل تسمعينني؟"),
        ("Sorry", "ar", json!({"said_by": "her"}), "آسفة"),
    ];
    for (n, (text, to, forms, wanted)) in rows.into_iter().enumerate() {
        for every_line in [true, false] {
            let mut job = json!({"line_id": format!("them-{n}-{every_line}"), "text": text, "from": "en", "to": to, "keep": [], "every_line": every_line});
            job.as_object_mut().unwrap().extend(forms.as_object().unwrap().clone());
            assert_eq!(call.answer(serde_json::from_value(job).expect("a job")).await.as_deref(), Ok(wanted), "{text} {forms}");
        }
    }
    assert_eq!((companies.times(), companies.doubtful()), (0, 0));
}

/// The server may give another text for the question. One that is no question is not asked, and nobody asks ours in its place.
#[tokio::test]
async fn the_question_may_be_another_text_of_the_server() {
    let companies = Companies::start().await;
    let mut call = Call::new(&companies);
    let text = "Say it in {into}, from {from} to {to}.\n<line> is the line.";
    for model in [MODEL, DOUBTFUL] {
        call.switch(|rows| {
            rows["asks"]["every_line"]["models"] = json!([model]);
            rows["asks"]["every_line"]["question"] = json!({"text": text, "into": {"en": "polite English"}});
        });
        assert!(call.answer(every(1, &format!("{LINE} {}", model.len()))).await.is_ok(), "{model}");
    }
    let wanted = json!("Say it in polite English, from Urdu to English.\n<line> is the line.");
    assert_eq!(companies.asked()[0]["instructions"], wanted);
    assert_eq!(companies.inside.doubtful.lock().unwrap()[0]["system"][0]["text"], wanted);

    call.switch(|rows| rows["asks"]["every_line"]["question"] = json!({"text": "Say it.", "into": {"en": "English"}}));
    assert_eq!(call.answer(every(2, LINE)).await, Err(WhyNot::Off));
    assert_eq!((companies.times(), companies.doubtful()), (1, 1));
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

/// How long the line waits is the app's thing. An answer that comes later may still take the place of a mark, but nobody waits for ever.
#[tokio::test]
async fn an_answer_may_come_later_than_the_line_waits_and_not_for_ever() {
    let companies = Companies::start().await;
    let mut call = Call::new(&companies);
    call.switch(|rows| rows["asks"]["every_line"]["timeout_ms"] = json!(150));
    companies.inside.takes_ms.store(3_300, Ordering::SeqCst);
    assert_eq!(call.answer(every(1, LINE)).await, Ok(TEXT.to_owned()));
    companies.mood(Mood::Never);
    let from = Instant::now();
    assert_eq!(call.answer(every(2, LINE)).await, Err(WhyNot::Late));
    let took = from.elapsed();
    // A busy machine is later.
    assert!((LATE..LATE + Duration::from_millis(1_500)).contains(&took), "{took:?}");
    until("nobody waits for it any more", || companies.running() == 0).await;
}

/// The server names two: the second one stands in for the first.
fn two(rows: &mut Value) {
    rows["asks"]["every_line"]["models"] = json!([DOUBTFUL, MODEL]);
}

/// Who answered, as which of the two, and whether the other one may still come.
fn told(done: &Done) -> (Option<&'static str>, bool, bool) {
    (done.by, done.stands_in, done.more)
}

#[tokio::test]
async fn two_models_get_the_line_at_the_same_moment() {
    let companies = Companies::start().await;
    for (first_ms, second_ms) in [(0, 400), (400, 0)] {
        let mut call = Call::new(&companies);
        call.switch(two);
        companies.inside.other_takes_ms.store(first_ms, Ordering::SeqCst);
        companies.inside.takes_ms.store(second_ms, Ordering::SeqCst);
        let before = (companies.times(), companies.doubtful());
        call.ask(every(1, LINE));
        // The same words again are no new question.
        call.ask(every(1, LINE));
        let ended = [call.next().await, call.next().await];
        let (named, stand_in) = (Some(DOUBTFUL), Some(MODEL));
        let wanted = if first_ms < second_ms { [(named, false, true), (stand_in, true, false)] } else { [(stand_in, true, true), (named, false, false)] };
        assert_eq!(ended.each_ref().map(told), wanted);
        assert!(ended.iter().all(|done| done.answer == Ok(TEXT.to_owned())));
        assert_eq!((companies.times() - before.0, companies.doubtful() - before.1), (1, 1));
        // Each has its bill, and both are paid by the same purse.
        let bills = call.bills.all();
        assert_eq!(bills.iter().map(|bill| bill.kind).collect::<Vec<_>>(), ["every_line", "every_line"]);
        let cost: u64 = bills.iter().map(|bill| bill.micro_usd).sum();
        assert_eq!((call.used.every_line_so_far(), call.money.used()), ((2, cost), cost));

        // The app lost its connection, and asks again: it gets both, and nobody is asked a second time.
        call.ask(every(1, LINE));
        assert_eq!([call.next().await, call.next().await].each_ref().map(told), wanted);
        assert_eq!((companies.times() - before.0, companies.doubtful() - before.1), (1, 1));
        assert!(timeout(A_MOMENT, call.lines.next()).await.is_err(), "nothing more comes");
    }
}

/// One of them is down, is not there or has no room: the other one goes on, and only the last word on a line is a no.
#[tokio::test]
async fn the_trouble_of_one_model_is_not_that_of_the_one_that_stands_in() {
    let companies = Companies::start().await;
    let mut call = Call::new(&companies);
    call.switch(two);
    companies.inside.takes_ms.store(100, Ordering::SeqCst);
    companies.inside.other_fails.store(500, Ordering::SeqCst);
    for n in 1..=FAULTS_IN_A_ROW {
        call.ask(every(n, LINE));
        let ended = [call.next().await, call.next().await];
        assert_eq!(ended.each_ref().map(told), [(None, false, true), (Some(MODEL), true, false)]);
        assert_eq!((&ended[0].answer, &ended[1].answer), (&Err(WhyNot::Down), &Ok(TEXT.to_owned())));
    }
    // The first one is left alone now, and the second is asked as before.
    let seen = companies.doubtful();
    call.ask(every(20, LINE));
    let ended = [call.next().await, call.next().await];
    assert_eq!((&ended[0].answer, ended.each_ref().map(told)), (&Err(WhyNot::Paused), [(None, false, true), (Some(MODEL), true, false)]));
    assert_eq!(companies.doubtful(), seen);

    // Without the key or the room of its company the first one is not asked, and the other way round.
    let mut call = Call::new(&companies);
    call.switch(two);
    call.translator.take_key(None);
    call.ask(every(21, LINE));
    assert_eq!([call.next().await, call.next().await].each_ref().map(told), [(None, false, true), (Some(MODEL), true, false)]);
    call.switch(|rows| {
        two(rows);
        rows["companies"].as_object_mut().unwrap().remove("anthropic");
    });
    call.ask(every(22, LINE));
    assert_eq!(told(&call.next().await), (Some(MODEL), true, false));
    call.switch(|rows| {
        two(rows);
        rows["companies"].as_object_mut().unwrap().remove("openai");
    });
    call.translator.take_key(Some(Secret::new(OTHER_KEY)));
    companies.inside.other_fails.store(0, Ordering::SeqCst);
    call.ask(every(23, LINE));
    assert_eq!(told(&call.next().await), (Some(DOUBTFUL), false, false));

    // Named two times it is one model, and a third one is nobody.
    call.switch(|rows| rows["asks"]["every_line"]["models"] = json!([MODEL, MODEL, DOUBTFUL]));
    let seen = (companies.times(), companies.doubtful());
    call.ask(every(24, LINE));
    assert_eq!(told(&call.next().await), (Some(MODEL), false, false));
    assert!(timeout(A_MOMENT, call.lines.next()).await.is_err());
    assert_eq!((companies.times(), companies.doubtful()), (seen.0 + 1, seen.1));
}

/// Each direction may have a translator of its own. All others get the one for every line.
fn by_direction(rows: &mut Value) {
    rows["asks"]["every_line"]["by_direction"] = json!({"ar-en": [DOUBTFUL], "ar-ur": [DOUBTFUL, MODEL], "ur-ar": [DOUBTFUL], "en-ar": []});
}

fn in_direction(n: u32, from: &str, to: &str) -> Translate {
    let text = format!("{LINE} {n}");
    serde_json::from_value(json!({"line_id": format!("them-{n}"), "text": text, "from": from, "to": to, "keep": [], "every_line": true})).expect("a job")
}

#[tokio::test]
async fn each_direction_has_the_translator_that_the_server_names_for_it() {
    let companies = Companies::start().await;
    let mut call = Call::new(&companies);
    companies.inside.takes_ms.store(100, Ordering::SeqCst);
    call.switch(by_direction);
    let (dear, cheap) = ((Some(DOUBTFUL), false, false), (Some(MODEL), false, false));
    let rows = [
        ("ar", "en", vec![dear]),
        ("ar-AE", "en", vec![dear]),
        ("ar", "ur", vec![(Some(DOUBTFUL), false, true), (Some(MODEL), true, false)]),
        ("ur", "ar", vec![dear]),
        ("ur-Latn", "ar", vec![dear]),
        ("ur", "en", vec![cheap]),
        ("en", "ur", vec![cheap]),
        ("hi", "en", vec![cheap]),
        // Nobody is named for this one, so what the engine that hears wrote stays there.
        ("en", "ar", vec![(None, false, false)]),
    ];
    for (n, (from, to, wanted)) in (1..).zip(rows) {
        call.ask(in_direction(n, from, to));
        for wanted in wanted {
            let done = call.next().await;
            assert_eq!(told(&done), wanted, "{from}-{to}");
            assert_eq!(done.answer.as_ref().err(), wanted.0.is_none().then_some(&WhyNot::Off), "{from}-{to}");
        }
    }
    // Both are paid by the same purse, and each question counts.
    assert_eq!((call.used.every_line_so_far().0, companies.doubtful(), companies.times()), (9, 5, 4));

    // Only directions are named: every other line is nobody's.
    call.switch(|rows| {
        by_direction(rows);
        rows["asks"]["every_line"]["models"] = json!([]);
    });
    call.ask(in_direction(20, "ar", "en"));
    assert_eq!(told(&call.next().await), dear);
    call.ask(in_direction(21, "en", "ur"));
    assert_eq!(call.next().await.answer, Err(WhyNot::Off));
}

/// The model of one direction is down. That is no trouble of the other directions, and in the calls of its own it is left alone.
#[tokio::test]
async fn the_trouble_of_one_direction_is_not_that_of_another() {
    let companies = Companies::start().await;
    let mut call = Call::new(&companies);
    call.switch(by_direction);
    companies.inside.other_fails.store(500, Ordering::SeqCst);
    for n in 1..=FAULTS_IN_A_ROW {
        call.ask(in_direction(n, "ar", "en"));
        assert_eq!(call.next().await.answer, Err(WhyNot::Down));
        // A good answer of the other model says nothing of this one.
        call.ask(in_direction(100 + n, "en", "ur"));
        assert_eq!(told(&call.next().await), (Some(MODEL), false, false));
    }
    let seen = companies.doubtful();
    call.ask(in_direction(50, "ur", "ar"));
    assert_eq!((call.next().await.answer, companies.doubtful()), (Err(WhyNot::Paused), seen));
    call.ask(in_direction(51, "en", "ur"));
    assert!(call.next().await.answer.is_ok());
    // Where it is named beside the other one, that one goes on.
    call.ask(in_direction(52, "ar", "ur"));
    assert_eq!([call.next().await, call.next().await].each_ref().map(told), [(None, false, true), (Some(MODEL), true, false)]);
}

/// Another question of the server is for one model, the first one for every line, and it goes with it into every direction.
#[tokio::test]
async fn the_servers_question_stays_with_its_model_in_every_direction() {
    let companies = Companies::start().await;
    let mut call = Call::new(&companies);
    call.switch(|rows| {
        by_direction(rows);
        rows["asks"]["every_line"]["question"] = json!({"text": "Say it in {into}, from {from} to {to}.\n<line> is the line.", "into": {"en": "polite English"}});
    });
    call.ask(in_direction(1, "en", "ur"));
    call.next().await;
    call.ask(in_direction(2, "ar", "ur"));
    let _ = (call.next().await, call.next().await);
    let told: Vec<Value> = companies.asked().iter().map(|body| body["instructions"].clone()).collect();
    assert_eq!(told, ["Say it in Urdu, from English to Urdu.\n<line> is the line.", "Say it in Urdu, from Arabic to Urdu.\n<line> is the line."]);
    let other = companies.inside.doubtful.lock().unwrap()[0]["system"][0]["text"].as_str().unwrap().to_owned();
    assert!(other.starts_with("Translate one line of a live business phone call from Arabic to Urdu."), "the other model keeps ours: {other}");
}

/// The app has the right also when only directions are named, and the connection to every company is there before the first line.
#[tokio::test]
async fn a_call_opens_the_connections_of_all_directions() {
    let world = World::new().await;
    let mut rows = switches();
    by_direction(&mut rows);
    rows["asks"]["every_line"]["models"] = json!([]);
    world.translator.take_rows(&serde_json::from_value(rows).expect("rows"));
    let (_app, ready) = world.call(&with_rights(Some(RIGHTS))).await;
    assert_eq!((&ready["rights"], &ready["every_line_ms"]), (&json!(RIGHTS), &json!(2_000)));
    until("both connections", || world.companies.inside.opened.lock().unwrap().len() == 2).await;
}

/// The money for every line is one purse for both. When the dear one has no room in it any more, the cheap one goes on.
#[tokio::test]
async fn the_cheap_one_goes_on_when_the_money_for_the_dear_one_is_over() {
    let companies = Companies::start().await;
    let mut call = Call::new(&companies);
    call.switch(|rows| {
        two(rows);
        rows["asks"]["every_line"]["most_cents"] = json!(1);
    });
    call.ask(every(1, LINE));
    let ended = [call.next().await, call.next().await];
    assert_eq!((&ended[0].answer, told(&ended[1])), (&Err(WhyNot::NoMoney), (Some(MODEL), true, false)));
    assert_eq!((companies.times(), companies.doubtful()), (1, 0));
}

/// A ticket with money for the translator beside that of the call, in US cents.
fn with_purse(claims: &CallClaims, n: u64, cents: u64, ar_ur: u64) -> CallClaims {
    CallClaims { n, translator: Some(TranslatorCents { cents, ar_ur }), ..claims.clone() }
}

/// Asks for one line after the other until the dear one has no money, and says how many of them it had.
async fn until_the_dear_one_is_over(call: &mut Call, from: u32) -> u32 {
    for n in from..from + 400 {
        call.ask(every(n, &format!("{LINE} {n}")));
        let ended = [call.next().await, call.next().await];
        let luna = ended.iter().find(|done| done.by == Some(MODEL)).expect("no line is lost");
        assert!(luna.answer.is_ok(), "line {n}");
        if ended.iter().any(|done| done.answer == Err(WhyNot::NoMoney)) {
            return n - from;
        }
    }
    panic!("it is never over");
}

/// The translator has money of its own: the call pays nothing for a line, whatever is left of it, and the other way round. When it is
/// over in the middle of the call, the cheap one has every line that comes after.
#[tokio::test]
async fn the_translator_pays_with_its_own_money_and_the_cheap_one_goes_on_alone() {
    let companies = Companies::start().await;
    // The call itself has no cent.
    let money = Money::of(0);
    money.translator_ticket(Some(TranslatorCents { cents: 10, ar_ur: 20 }), 0);
    let mut call = Call::with(&companies, money);
    call.switch(two);
    let had = until_the_dear_one_is_over(&mut call, 1).await;
    assert!(had > 3, "{had}");
    let seen = companies.doubtful();
    for n in 500..520 {
        call.ask(every(n, &format!("{LINE} {n}")));
        assert_eq!([call.next().await, call.next().await].each_ref().map(told), [(None, false, true), (Some(MODEL), true, false)]);
    }
    assert_eq!(companies.doubtful(), seen, "the dear one does not come back for a line that is shorter");
    let paid: u64 = call.bills.all().iter().map(|bill| bill.micro_usd).sum();
    assert_eq!((call.money.used(), call.money.used_by_translator()), (0, Some(paid)));
    assert!(paid <= 100_000, "never more than its 10 cents: {paid}");
    // A doubtful line is a translation too.
    assert_eq!(call.answer(doubtful(900, LINE)).await, Err(WhyNot::NoMoney));

    // The other way round: the translator has none, and the money of the call is not touched for it.
    let money = Money::of(150);
    money.translator_ticket(Some(TranslatorCents { cents: 0, ar_ur: 0 }), 0);
    let mut call = Call::with(&companies, money);
    assert_eq!(call.answer(every(1, LINE)).await, Err(WhyNot::NoMoney));
    assert_eq!(call.money.used(), 0);
}

/// Our user says only "yes" and "ok" in a call between Arabic and Urdu: a line of one or two words tells nobody which language it is, and
/// for many of them no model is asked. What the lines of the others are translated into does. Whoever says nothing at all is not known.
#[tokio::test]
async fn a_call_in_which_our_user_says_only_yes_has_the_sum_of_its_languages() {
    let companies = Companies::start().await;
    let (me, them) = (Side::Me, Side::Them);
    let short = |n: u32, text: &str, from: &str, to: &str| Translate { text: text.into(), ..in_direction(n, from, to) };
    let rows: [(&str, &[&str], &str, bool); 7] = [
        ("words that no model is asked for", &["yes", "ok"], "ur", true),
        ("other short ones", &["جی بالکل", "ٹھیک ہے"], "ur", true),
        ("in the wrong language for the ear", &["okay sir", "hmm yes"], "ur", true),
        ("a whole sentence once", &["yes", "I will send it to you today"], "ur", true),
        ("and two of them", &["yes", "I will send it to you today", "And the price is the same"], "ur", false),
        ("nothing at all", &[], "ur", false),
        ("our user reads English", &["yes", "ok"], "en", false),
    ];
    for (what, says, reads, is_larger) in rows {
        let money = Money::of(150);
        money.translator_ticket(Some(TranslatorCents { cents: 0, ar_ur: 100 }), 0);
        let mut call = Call::with(&companies, money);
        for n in 1..=3 {
            call.lines.ask_every_line(in_direction(n, "ar", reads), Some(them), &[], &[]);
            call.next().await;
        }
        for (n, text) in (10..).zip(says.iter().copied()) {
            let from = if text.is_ascii() { "en" } else { "ur" };
            call.lines.ask_every_line(short(n, text, from, "ar"), Some(me), &[], &[]);
            call.next().await;
        }
        call.lines.ask_every_line(in_direction(90, "ar", reads), Some(them), &[], &[]);
        assert_eq!(call.next().await.answer.is_ok(), is_larger, "{what}");
    }
}

/// Who said the lines of a call, and in which languages, in their order.
type Said<'a> = &'a [(Side, &'a str)];

/// Both sides speak Arabic and Urdu with each other: then the translator has the larger sum, also when they began in English, and it stays
/// so. One line that was heard as Urdu by mistake makes no such call.
#[tokio::test]
async fn the_languages_of_the_two_sides_say_how_much_the_translator_has() {
    let companies = Companies::start().await;
    let (me, them) = (Side::Me, Side::Them);
    let rows: [(&str, Said, bool); 9] = [
        ("Arabic and Urdu", &[(me, "ar"), (them, "ur"), (me, "ar"), (them, "ur")], true),
        ("the other way round, and by country", &[(me, "ur-PK"), (me, "ur-Latn"), (them, "ar-AE"), (them, "ar")], true),
        ("it began in English", &[(me, "en"), (me, "en"), (them, "ur"), (them, "ur"), (me, "ar"), (me, "ar")], true),
        ("and went on in English", &[(me, "ar"), (me, "ar"), (them, "ur"), (them, "ur"), (me, "en"), (me, "en"), (them, "en"), (them, "en")], true),
        ("English on one side", &[(me, "en"), (me, "en"), (them, "ar"), (them, "ar"), (them, "ar")], false),
        ("one line of our user was heard as Urdu", &[(me, "en"), (me, "en"), (me, "ur"), (them, "ar"), (them, "ar"), (them, "ar"), (me, "en"), (me, "ur"), (them, "ar")], false),
        ("both speak Arabic", &[(me, "ar"), (me, "ar"), (them, "ar"), (them, "ar")], false),
        ("only one side has spoken", &[(them, "ur"), (them, "ur"), (them, "ar"), (them, "ar")], false),
        ("another language", &[(me, "hi"), (me, "hi"), (them, "ar"), (them, "ar")], false),
    ];
    for (what, said, is_larger) in rows {
        let money = Money::of(150);
        money.translator_ticket(Some(TranslatorCents { cents: 0, ar_ur: 100 }), 0);
        let mut call = Call::with(&companies, money);
        for (n, (side, from)) in (1..).zip(said) {
            let to = if from.starts_with("ar") { "ur" } else { "ar" };
            call.lines.ask_every_line(in_direction(n, from, to), Some(*side), &[], &[]);
            call.next().await;
        }
        call.ask(in_direction(90, "ar", "ur"));
        assert_eq!(call.next().await.answer.is_ok(), is_larger, "{what}");
    }
    // Nobody knows who said the lines: the smaller sum.
    let money = Money::of(150);
    money.translator_ticket(Some(TranslatorCents { cents: 0, ar_ur: 100 }), 0);
    let mut call = Call::with(&companies, money);
    for (n, from) in (1..).zip(["ar", "ur", "ar", "ur", "ar"]) {
        call.lines.ask_every_line(in_direction(n, from, if from == "ar" { "ur" } else { "ar" }), None, &[], &[]);
        assert_eq!(call.next().await.answer, Err(WhyNot::NoMoney));
    }
}

#[tokio::test]
async fn nobody_is_asked_without_the_row_the_key_the_room_the_money_or_a_way_to_the_company() {
    let companies = Companies::start().await;
    let mut call = Call::new(&companies);
    let shut: [(&str, Change); 6] = [
        ("no row", |rows| rows["asks"]["every_line"] = Value::Null),
        ("no model", |rows| rows["asks"]["every_line"]["models"] = json!([])),
        ("nobody knows this model", |rows| rows["asks"]["every_line"]["models"] = json!(["gpt-6-lunar"])),
        ("a company without a way here", |rows| rows["asks"]["every_line"]["models"] = json!(["gemini-3.8-flash"])),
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

    // Nobody is asked while the server names no model for every line, also with every key there.
    let mut rows = switches();
    rows["asks"].as_object_mut().unwrap().remove("every_line");
    let config = Arc::new(Shared::new(RelayConfig::built_in()));
    let plain = Arc::new(Translator::at(&companies.base, config, Arc::new(Bills::default())).with_every_line(&companies.base));
    plain.take_key_of_openai(Some(Secret::new(KEY)));
    plain.take_rows(&serde_json::from_value(rows).expect("rows"));
    let mut lines = Translations::new(plain, "c-1", Instant::now(), Money::of(1_000), Used::default());
    lines.open_every_line();
    lines.ask_every_line(every(1, LINE), None, &[], &[]);
    assert_eq!(lines.next().await.answer, Err(WhyNot::Off));
    assert_eq!((companies.times(), companies.inside.opened.lock().unwrap().len()), (1, 0));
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
    translator: Arc<Translator>,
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
        let calls = Calls::with_translator(config.clone(), "echoledger", engine.clone(), translator.clone());
        World { relay: Relay { calls, config, engine }, translator, companies, bills }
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
    // So long the server lets a line wait: the app has to know it too.
    assert_eq!(ready["every_line_ms"], json!(2_000));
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
    assert!(input.contains("<speaker>the other person</speaker>\n"), "{input}");

    // Nothing comes of it: the app hears for which words, because by then the line may have others.
    world.companies.mood(Mood::Refuses);
    app.job("translate", asked_for("them-9", "ہم 5000 پیس مارچ میں بھیجیں گے")).await;
    let nobody = json!({"type": "not_here", "call": "c_1", "do": "translate", "line_id": "them-9", "every_line": true, "text": "ہم 5000 پیس مارچ میں بھیجیں گے"});
    assert_eq!(app.next().await, nobody);
    let kinds: Vec<&str> = world.bills.all().iter().map(|bill| bill.kind).collect();
    assert_eq!(kinds, ["every_line", "every_line"]);
}

/// The app hears of each answer, as which of the two, and whether the other one may still come. A failure it hears only at the end.
#[tokio::test]
async fn the_app_hears_which_of_two_models_answered() {
    let world = World::new().await;
    let mut rows = switches();
    two(&mut rows);
    world.translator.take_rows(&serde_json::from_value(rows).expect("rows"));
    world.companies.inside.takes_ms.store(150, Ordering::SeqCst);
    let (mut app, _) = world.call(&with_rights(Some(RIGHTS))).await;
    until("both connections", || world.companies.inside.opened.lock().unwrap().len() == 2).await;
    app.say("line.final", finished("them", 1, LINE)).await;
    let result = |data: Value| json!({"type": "result", "call": "c_1", "line_id": "them-1", "text": LINE, "of": "translation", "data": data});
    let of_first = result(json!({"text": TEXT, "again": false, "by": DOUBTFUL, "every_line": true, "more": true}));
    let of_second = |data: Value| {
        let mut all = json!({"text": TEXT, "again": false, "by": MODEL, "every_line": true, "stands_in": true});
        all.as_object_mut().unwrap().extend(data.as_object().unwrap().clone());
        result(all)
    };
    app.job("translate", asked_for("them-1", LINE)).await;
    assert_eq!([app.next().await, app.next().await], [of_first, of_second(json!({}))]);

    // The first one fails before the other one answers, and after it.
    world.companies.inside.other_fails.store(500, Ordering::SeqCst);
    let nobody = |text: &str| json!({"type": "not_here", "call": "c_1", "do": "translate", "line_id": "them-1", "every_line": true, "text": text});
    let other = format!("{LINE} جی");
    app.job("translate", asked_for("them-1", &other)).await;
    let told = app.next().await;
    assert_eq!((&told["data"]["by"], &told["data"]["stands_in"], told["data"].get("more")), (&json!(MODEL), &json!(true), None));
    world.companies.inside.other_takes_ms.store(400, Ordering::SeqCst);
    let third = format!("{LINE} ہاں");
    app.job("translate", asked_for("them-1", &third)).await;
    let told = app.next().await;
    assert_eq!((&told["data"]["by"], &told["data"]["more"]), (&json!(MODEL), &json!(true)));
    assert_eq!(app.next().await, nobody(&third));
    // Neither can.
    world.companies.mood(Mood::Refuses);
    app.job("translate", asked_for("them-1", &format!("{LINE} نہیں"))).await;
    assert_eq!(app.next().await, nobody(&format!("{LINE} نہیں")));
    assert_eq!(app.stay(A_MOMENT).await, Vec::<Value>::new());
}

/// The purse of the translator is over in the middle of a call. The app hears it once on each connection, in a message that an older one
/// leaves out, and every line goes on with the cheap one: also after the app was away, and with a newer ticket that brings a few cents back.
#[tokio::test]
async fn the_app_hears_that_the_first_translator_is_used_up_and_no_line_is_lost() {
    let world = World::new().await;
    let mut rows = switches();
    two(&mut rows);
    world.translator.take_rows(&serde_json::from_value(rows).expect("rows"));
    // Slower than the other one, so that the order of the answers is always the same.
    world.companies.inside.takes_ms.store(60, Ordering::SeqCst);
    let mine = with_rights(Some(RIGHTS));
    let (mut app, _) = world.call(&with_purse(&mine, 1, 10, 20)).await;
    let (mut told, mut by) = (Vec::new(), Vec::new());
    let line = async |app: &mut App<DuplexStream>, n: u64, told: &mut Vec<Value>, by: &mut Vec<String>| {
        let text = format!("{LINE} {n}");
        app.say("line.final", finished("them", n, &text)).await;
        app.job("translate", asked_for(&format!("them-{n}"), &text)).await;
        loop {
            let said = app.next().await;
            match said["type"].as_str() {
                Some("translator") => told.push(said),
                Some("result") => {
                    by.push(said["data"]["by"].as_str().unwrap().to_owned());
                    if said["data"].get("more").is_none() {
                        break;
                    }
                }
                other => panic!("line {n}: {other:?}"),
            }
        }
    };
    let mut n = 0;
    while told.is_empty() {
        n += 1;
        assert!(n < 300, "it is never over");
        line(&mut app, n, &mut told, &mut by).await;
    }
    let message = "The best translator is used up for this call. Translation goes on with a simpler one.";
    assert_eq!(told, [json!({"type": "translator", "call": "c_1", "state": "used_up", "message": message})]);
    assert_eq!(by.iter().filter(|by| *by == MODEL).count() as u64, n, "every line has a translation");

    // A newer ticket brings a cent more: neither the dear one nor the sentence comes again.
    let seen = world.companies.doubtful();
    app.say("ticket", json!({"token": signed(&with_purse(&mine, 2, 11, 21))})).await;
    assert_eq!(app.next().await["type"], "ticket");
    for n in n + 1..n + 6 {
        line(&mut app, n, &mut told, &mut by).await;
    }
    assert_eq!((told.len(), world.companies.doubtful()), (1, seen));
    // The app was away: the word may have been lost with the old connection, so it comes again, and the dear one does not.
    drop(app);
    let (mut app, _) = world.call(&with_purse(&mine, 3, 11, 21)).await;
    for n in n + 6..n + 12 {
        line(&mut app, n, &mut told, &mut by).await;
    }
    assert_eq!((told.len(), world.companies.doubtful()), (2, seen));
}

/// A line of a call, asked for in its direction. What came until the last answer: every word of the relay about its translator, and who
/// translated the line.
async fn words_and_line(app: &mut App<DuplexStream>, side: &str, n: u64, [from, to]: [&str; 2]) -> (Vec<String>, Vec<String>) {
    let text = format!("{LINE} {n}");
    let mut line = finished(side, n, &text);
    line["line"]["lang"] = json!(from);
    app.say("line.final", line).await;
    let mut job = asked_for(&format!("{side}-{n}"), &text);
    (job["from"], job["to"]) = (json!(from), json!(to));
    app.job("translate", job).await;
    let (mut words, mut by) = (Vec::new(), Vec::new());
    loop {
        let said = app.next().await;
        match said["type"].as_str() {
            Some("translator") => {
                assert!(said["call"] == "c_1" && said["message"].as_str().is_some_and(|message| !message.is_empty()), "{said}");
                words.push(said["state"].as_str().unwrap().to_owned());
            }
            Some("result") => {
                by.push(said["data"]["by"].as_str().unwrap().to_owned());
                if said["data"].get("more").is_none() {
                    return (words, by);
                }
            }
            Some("not_here") => return (words, by),
            other => panic!("line {n}: {other:?}"),
        }
    }
}

/// The same in a call whose translator never comes back: how often the app was told that it is used up.
async fn line_between(app: &mut App<DuplexStream>, side: &str, n: u64, way: [&str; 2]) -> (usize, Vec<String>) {
    let (words, by) = words_and_line(app, side, n, way).await;
    assert!(words.iter().all(|word| word == "used_up"), "line {n}: {words:?}");
    (words.len(), by)
}

/// Each line from Arabic and from Urdu goes to the dear model, and the cheap one stands in for it: the setting for customers.
fn for_customers(rows: &mut Value) {
    let both = json!([DOUBTFUL, MODEL]);
    rows["asks"]["every_line"]["by_direction"] = json!({"ar-en": both, "ar-ur": both, "ur-ar": both, "ur-en": both});
}

/// 70 of the 120 cents of a call between Arabic and Urdu are spent, and the relay starts again. It does not know the languages yet, and the
/// 60 cents of a call with English are over: nothing is said, and the dear one goes on. When only the 12 cents of the cheap one are left the
/// app hears it once.
#[tokio::test]
async fn a_relay_that_starts_again_says_nothing_before_the_money_of_this_call_is_used_up() {
    let mut rows = switches();
    for_customers(&mut rows);
    let ways = [("me", ["ur", "ar"]), ("them", ["ar", "ur"])];
    let world = World::new().await;
    world.translator.take_rows(&serde_json::from_value(rows.clone()).expect("rows"));
    let (mut app, _) = world.call(&with_purse(&with_rights(Some(RIGHTS)), 7, 0, 50)).await;
    let (mut n, mut told) = (0, 0);
    while told == 0 {
        n += 1;
        assert!(n < 900, "it is never over");
        let (side, way) = ways[usize::try_from(n % 2).unwrap()];
        let (now, by) = line_between(&mut app, side, n, way).await;
        assert!(now == 0 || n > 100, "line {n}: told too early");
        // Two lines of each side, and then everybody knows.
        assert!(n < 4 || by.iter().any(|by| by == MODEL), "line {n} has no translation");
        assert!(n < 4 || now > 0 || by.iter().any(|by| by == DOUBTFUL), "line {n}: the dear one is not there");
        told += now;
    }
    let paid: u64 = world.bills.all().iter().map(|bill| bill.micro_usd).sum();
    assert!((340_000..=380_000).contains(&paid), "{paid}");
    for n in n + 1..n + 9 {
        let (side, way) = ways[usize::try_from(n % 2).unwrap()];
        assert_eq!(line_between(&mut app, side, n, way).await, (0, vec![MODEL.to_owned()]), "line {n}");
    }

    // The relay starts again when all 120 are spent.
    let world = World::new().await;
    world.translator.take_rows(&serde_json::from_value(rows).expect("rows"));
    let (mut app, _) = world.call(&with_purse(&with_rights(Some(RIGHTS)), 8, 0, 0)).await;
    let mut all = 0;
    for n in 1..=6 {
        let (side, way) = ways[usize::try_from(n % 2).unwrap()];
        all += line_between(&mut app, side, n, way).await.0;
    }
    assert_eq!(all, 1);
}

fn in_languages(claims: CallClaims, me: &str, them: &str) -> CallClaims {
    CallClaims { langs: Some(json!({"me": me, "them": them})), ..claims }
}

/// The same restart, and the ticket names the languages: the dear one is there with the first line, or its end is told with it. Then the
/// cheap one has the line, for as long as a cent is left: the 12 cents that were kept for it stay its own. With nothing left nobody is asked,
/// also not out of the larger sum.
#[tokio::test]
async fn a_relay_that_starts_again_knows_the_languages_from_the_ticket() {
    let mut rows = switches();
    for_customers(&mut rows);
    for (them, cents, told, who) in [("ar", 0, 0, &[DOUBTFUL, MODEL] as &[&str]), ("en", 12, 1, &[MODEL]), ("en", 1, 1, &[MODEL]), ("en", 0, 1, &[])] {
        let world = World::new().await;
        world.translator.take_rows(&serde_json::from_value(rows.clone()).expect("rows"));
        // The cheap one is slower, so that the order of the answers is always the same.
        world.companies.inside.takes_ms.store(60, Ordering::SeqCst);
        let ticket = in_languages(with_purse(&with_rights(Some(RIGHTS)), 7, cents, 50), "ur", them);
        let (mut app, _) = world.call(&ticket).await;
        let (now, by) = line_between(&mut app, "me", 1, ["ur", them]).await;
        assert_eq!((now, by.iter().map(String::as_str).collect::<Vec<_>>()), (told, who.to_vec()), "{them}, {cents} cents");
        assert_eq!(world.companies.doubtful(), usize::from(them == "ar"), "{them}, {cents} cents");
    }
}

/// From the line after `n` on, until the relay says something of its translator.
async fn until_a_word(app: &mut App<DuplexStream>, n: &mut u64, ways: [(&str, [&str; 2]); 2]) -> Vec<String> {
    let from = *n;
    loop {
        *n += 1;
        assert!(*n < from + 300, "no word of it");
        let (side, way) = ways[usize::try_from(*n % 2).unwrap()];
        let (words, _) = words_and_line(app, side, *n, way).await;
        if !words.is_empty() {
            return words;
        }
    }
}

/// Arabic with English until the dear one is used up, and then Arabic with Urdu, which has more: the dear one is there again. So the relay
/// takes its word back, on each connection, and says it again at the real end. A call that never heard of an end hears no "on".
#[tokio::test]
async fn a_translator_that_comes_back_is_told_and_its_real_end_too() {
    let world = World::new().await;
    let mut rows = switches();
    for_customers(&mut rows);
    world.translator.take_rows(&serde_json::from_value(rows).expect("rows"));
    let ways = |me: &'static str| [("me", [me, "ar"]), ("them", ["ar", me])];
    let mine = with_rights(Some(RIGHTS));
    let (mut app, _) = world.call(&in_languages(with_purse(&mine, 1, 10, 20), "en", "ar")).await;
    let mut n = 0;
    assert_eq!(until_a_word(&mut app, &mut n, ways("en")).await, ["used_up"]);
    let ended = n;
    app.say("ticket", json!({"token": signed(&in_languages(with_purse(&mine, 2, 10, 20), "ur", "ar"))})).await;
    // With the ticket, before the next line is asked for.
    let (first, second) = (app.next().await, app.next().await);
    assert_eq!((&first["type"], &second["type"], &second["state"]), (&json!("ticket"), &json!("translator"), &json!("on")));
    assert_eq!(until_a_word(&mut app, &mut n, ways("ur")).await, ["used_up"]);
    assert!(n > ended + 6, "the dear one never came back");
    for n in n + 1..n + 5 {
        let (side, way) = ways("ur")[usize::try_from(n % 2).unwrap()];
        assert_eq!(words_and_line(&mut app, side, n, way).await.0, [] as [&str; 0], "line {n}: once");
    }
}

/// The word that it is back can be lost with the connection. So the next one says it too, as it does with the end.
#[tokio::test]
async fn a_new_connection_hears_that_the_translator_is_back() {
    let world = World::new().await;
    let mut rows = switches();
    for_customers(&mut rows);
    world.translator.take_rows(&serde_json::from_value(rows).expect("rows"));
    let mine = with_rights(Some(RIGHTS));
    let ticket = |n: u64, me: &str| in_languages(with_purse(&mine, n, 1, 100), me, "ar");
    let (mut app, _) = world.call(&ticket(1, "en")).await;
    // One cent is not enough for one line.
    assert_eq!(words_and_line(&mut app, "them", 1, ["ar", "en"]).await.0, ["used_up"]);
    drop(app);
    // The connection breaks, and the next one begins with a ticket that names other languages.
    tokio::time::sleep(Duration::from_millis(1_100)).await;
    for n in [2, 3] {
        let (mut app, ready) = world.call(&ticket(n, "ur")).await;
        assert_eq!(ready["resumed"], json!(true));
        let said = app.next().await;
        assert_eq!((&said["type"], &said["state"]), (&json!("translator"), &json!("on")), "connection {n}");
        assert_eq!(words_and_line(&mut app, "them", n + 10, ["ar", "ur"]).await.0, [] as [&str; 0], "connection {n}");
        drop(app);
        tokio::time::sleep(Duration::from_millis(1_100)).await;
    }

    // A call that has its translator from the beginning to the end hears nothing.
    let world = World::new().await;
    let mut rows = switches();
    for_customers(&mut rows);
    world.translator.take_rows(&serde_json::from_value(rows).expect("rows"));
    let (mut app, _) = world.call(&in_languages(with_purse(&mine, 1, 60, 120), "en", "ar")).await;
    app.say("ticket", json!({"token": signed(&in_languages(with_purse(&mine, 2, 60, 120), "ur", "ar"))})).await;
    assert_eq!(app.next().await["type"], "ticket");
    assert_eq!(words_and_line(&mut app, "them", 1, ["ar", "ur"]).await.0, [] as [&str; 0]);
}

/// The app asks for one more ticket whenever the languages of a call change: here from Arabic with English to Arabic with Urdu, and back. What
/// was spent before counts in both sums. The app hears once that a simpler one goes on, once that the dear one is there again, and once of the
/// real end.
#[tokio::test]
async fn a_ticket_after_a_change_of_language_brings_no_money_and_no_sentence_twice() {
    let world = World::new().await;
    let mut rows = switches();
    for_customers(&mut rows);
    world.translator.take_rows(&serde_json::from_value(rows).expect("rows"));
    let english = [("me", ["en", "ar"]), ("them", ["ar", "en"])];
    let urdu = [("me", ["ur", "ar"]), ("them", ["ar", "ur"])];
    let paid = || world.bills.all().iter().map(|bill| bill.micro_usd).sum::<u64>();
    let mine = with_rights(Some(RIGHTS));
    let (mut app, _) = world.call(&with_purse(&mine, 1, 10, 20)).await;
    let (mut n, mut told) = (0, Vec::new());
    while told.is_empty() {
        n += 1;
        assert!(n < 300, "it is never over");
        let (side, way) = english[usize::try_from(n % 2).unwrap()];
        told.extend(words_and_line(&mut app, side, n, way).await.0);
    }
    assert_eq!(told, ["used_up"]);
    assert!(paid() <= 100_000, "{}", paid());

    // The larger sum holds now, for the whole call.
    app.say("ticket", json!({"token": signed(&with_purse(&mine, 2, 10, 20))})).await;
    assert_eq!(app.next().await["type"], "ticket");
    let changed_at = n;
    let mut is_dear = true;
    while is_dear {
        n += 1;
        assert!(n < changed_at + 300, "it is never over");
        let (side, way) = urdu[usize::try_from(n % 2).unwrap()];
        let (now, by) = words_and_line(&mut app, side, n, way).await;
        told.extend(now);
        // Two lines of each side, and then everybody knows.
        is_dear = n <= changed_at + 4 || by.iter().any(|by| by == DOUBTFUL);
    }
    assert!(n > changed_at + 6, "the dear one never came back");
    assert!((100_001..=200_000).contains(&paid()), "{}", paid());

    app.say("ticket", json!({"token": signed(&with_purse(&mine, 3, 10, 20))})).await;
    assert_eq!(app.next().await["type"], "ticket");
    for n in n + 1..n + 9 {
        let (side, way) = english[usize::try_from(n % 2).unwrap()];
        assert_eq!(line_between(&mut app, side, n, way).await, (0, vec![MODEL.to_owned()]), "line {n}");
    }
    assert_eq!(told, ["used_up", "on", "used_up"]);
    assert!(paid() <= 200_000, "{}", paid());
}

/// In the setting for customers the cheap one steps in wherever the dear one is late, silent or down, and has the lines from English alone.
#[tokio::test]
async fn in_the_setting_for_customers_every_direction_has_somebody_who_steps_in() {
    let companies = Companies::start().await;
    for (what, takes_ms, fails) in [("late", 700, 0), ("silent", 60_000, 0), ("down", 300, 500)] {
        companies.inside.other_takes_ms.store(takes_ms, Ordering::SeqCst);
        companies.inside.other_fails.store(fails, Ordering::SeqCst);
        for (n, (from, to)) in (1..).zip([("ar", "en"), ("ar", "ur"), ("ur", "ar"), ("ur", "en")]) {
            let mut call = Call::new(&companies);
            call.switch(for_customers);
            call.ask(in_direction(n, from, to));
            let done = call.next().await;
            assert!(done.answer.is_ok(), "{what} {from}-{to}");
            assert_eq!(told(&done), (Some(MODEL), true, true), "{what} {from}-{to}");
            if what == "late" {
                assert_eq!(told(&call.next().await), (Some(DOUBTFUL), false, false), "{from}-{to}");
            }
        }
        for (n, to) in [(8, "ar"), (9, "ur")] {
            let mut call = Call::new(&companies);
            call.switch(for_customers);
            call.ask(in_direction(n, "en", to));
            assert_eq!(told(&call.next().await), (Some(MODEL), false, false), "{what} en-{to}");
        }
    }
}

/// Where the dear one has its directions alone, nobody steps in. But it leaves the cheap one its cents there too, and its end is told.
#[tokio::test]
async fn the_dear_one_never_takes_the_cents_of_the_cheap_one() {
    let world = World::new().await;
    let mut rows = switches();
    rows["asks"]["every_line"]["by_direction"] = json!({"ar-en": [DOUBTFUL], "ar-ur": [DOUBTFUL], "ur-ar": [DOUBTFUL], "ur-en": [DOUBTFUL]});
    world.translator.take_rows(&serde_json::from_value(rows).expect("rows"));
    let (mut app, _) = world.call(&with_purse(&with_rights(Some(RIGHTS)), 1, 20, 20)).await;
    let (mut n, mut told, mut is_over) = (0, 0, false);
    while !is_over {
        n += 1;
        assert!(n < 400, "it is never over");
        let (now, by) = line_between(&mut app, "them", n, ["ar", "en"]).await;
        told += now;
        is_over = by.is_empty();
    }
    // A fifth of the 20 cents is for the cheap one.
    let paid: u64 = world.bills.all().iter().map(|bill| bill.micro_usd).sum();
    assert!((120_000..=160_000).contains(&paid), "{paid}");
    for n in n + 1..n + 9 {
        let (now, by) = line_between(&mut app, "me", n, ["en", "ar"]).await;
        told += now;
        assert_eq!(by, [MODEL], "line {n}");
    }
    assert_eq!(told, 1);
}

/// The server's row gives no more than the ticket does. Its limit and the end of the purse come with the same line, and the app hears of it.
#[tokio::test]
async fn a_purse_that_is_too_small_for_one_line_is_told_with_the_first_one() {
    let world = World::new().await;
    let mut rows = switches();
    two(&mut rows);
    rows["asks"]["every_line"]["most_cents"] = json!(1);
    world.translator.take_rows(&serde_json::from_value(rows).expect("rows"));
    let (mut app, _) = world.call(&with_purse(&with_rights(Some(RIGHTS)), 1, 1, 1)).await;
    app.say("line.final", finished("them", 1, LINE)).await;
    app.job("translate", asked_for("them-1", LINE)).await;
    let (first, second) = (app.next().await, app.next().await);
    let mut kinds = [first["type"].as_str().unwrap(), second["type"].as_str().unwrap()];
    kinds.sort_unstable();
    assert_eq!(kinds, ["result", "translator"]);
    let result = if first["type"] == "result" { first } else { second };
    assert_eq!((&result["data"]["by"], &result["data"]["text"]), (&json!(MODEL), &json!(TEXT)));
    assert_eq!(world.companies.doubtful(), 0);
}

/// The server alone says who has it, person by person: the relay of every customer translates each line for a ticket with the right, and
/// for one without it a call beside it is as it always was. Sonnet alone, as long as our privacy page does not name OpenAI: then the
/// server names no model of theirs, and nothing goes there, however late Sonnet is.
#[tokio::test]
async fn in_the_relay_of_every_customer_the_ticket_alone_opens_it() {
    let world = World::of(|companies, config, bills| {
        // As main.rs makes it, but for the address of the company. It has no key of OpenAI.
        let translator = Translator::at(&companies.base, config, bills);
        translator.take_key(Some(Secret::new(OTHER_KEY)));
        let mut rows = switches();
        rows["asks"]["every_line"]["models"] = json!([]);
        rows["asks"]["every_line"]["by_direction"] = json!({"ur-en": [DOUBTFUL]});
        translator.take_rows(&serde_json::from_value(rows).expect("rows"));
        translator
    })
    .await;
    let (mut with, ready) = world.call(&with_rights(Some(RIGHTS))).await;
    assert_eq!((&ready["rights"], &ready["every_line_ms"]), (&json!(RIGHTS), &json!(2_000)));
    with.job("translate", asked_for("them-1", LINE)).await;
    let told = json!({"text": TEXT, "again": false, "by": DOUBTFUL, "every_line": true});
    assert_eq!(with.next().await, json!({"type": "result", "call": "c_1", "line_id": "them-1", "text": LINE, "of": "translation", "data": told}));
    assert_eq!((world.companies.doubtful(), world.companies.times()), (1, 0));

    let without = CallClaims { sub: "user-2".into(), sid: "c-2".into(), rights: with_rights(Some(&["translate"])).rights, ..ticket("user-2", "ws-1", "c-2") };
    let (mut other, ready) = world.call(&without).await;
    assert_eq!((&ready["rights"], ready.get("every_line_ms")), (&json!(["translate"]), None));
    other.job("translate", asked_for("them-1", LINE)).await;
    assert_eq!(other.next().await["type"], "not_here");
    assert_eq!((world.companies.doubtful(), world.companies.times()), (1, 0));
}

/// Sonnet alone, and its money ends in the middle of the call: the app hears that a simpler one goes on, which is the translation of the
/// captions then. It hears so once, it is true from there on, and all of the money was for Sonnet, because nobody else needs some.
#[tokio::test]
async fn a_translator_that_is_named_alone_says_too_when_its_money_is_over() {
    let world = World::new().await;
    let mut rows = switches();
    rows["asks"]["every_line"]["models"] = json!([DOUBTFUL]);
    world.translator.take_rows(&serde_json::from_value(rows).expect("rows"));
    let (mut app, _) = world.call(&with_purse(&with_rights(Some(RIGHTS)), 1, 10, 20)).await;
    let (mut told, mut here, mut n) = (0, 0, 0);
    let mut after = 0;
    while after < 5 {
        n += 1;
        assert!(n < 300, "it is never over");
        let text = format!("{LINE} {n}");
        app.say("line.final", finished("them", n, &text)).await;
        app.job("translate", asked_for(&format!("them-{n}"), &text)).await;
        let is_here = loop {
            let said = app.next().await;
            match said["type"].as_str() {
                Some("translator") => told += 1,
                Some("result") => break true,
                Some("not_here") => break false,
                other => panic!("line {n}: {other:?}"),
            }
        };
        assert!(!is_here || after == 0, "line {n}: it is over, and comes back");
        here += u64::from(is_here);
        after += u64::from(!is_here);
    }
    assert_eq!((told, here), (1, n - 5));
    assert_eq!(world.companies.doubtful() as u64, here, "nobody is asked after the end");
}

/// Without the right a call is as it was: no word of the right, and a doubtful line goes the way it always went.
#[tokio::test]
async fn without_the_right_nothing_of_it_is_there() {
    let told = json!({"text": TEXT, "again": false, "by": DOUBTFUL});
    let wanted = json!({"type": "result", "call": "c_1", "line_id": "them-1", "text": LINE, "of": "translation", "data": told});
    for (world, rights) in [(World::new().await, &["translate"] as &[&str]), (World::new().await, &["every_line", "checks"])] {
        let (mut app, ready) = world.call(&with_rights(Some(rights))).await;
        let without: Vec<&str> = rights.iter().copied().filter(|right| *right != "every_line").collect();
        assert_eq!(ready["rights"], json!(without));
        assert_eq!(ready.get("every_line_ms"), None);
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
    let told = app.next().await;
    assert_eq!((&told["rights"], told.get("every_line_ms")), (&json!(["translate"]), None));
    app.job("translate", asked_for("them-1", LINE)).await;
    assert_eq!(app.next().await["type"], "not_here");
    assert_eq!(world.companies.times(), 0);
    assert_eq!(app.stay(A_MOMENT).await, Vec::<Value>::new());
}

/// The server gives a slower model more time in the middle of a call: the next ticket tells the app. Never more than a line may wait here.
#[tokio::test]
async fn the_app_hears_how_long_a_line_may_wait() {
    let world = World::new().await;
    let (mut app, ready) = world.call(&with_rights(Some(RIGHTS))).await;
    assert_eq!(ready["every_line_ms"], json!(2_000));
    for (n, (says_ms, told_ms)) in (2..).zip([(2_600, 2_600), (9_000, 3_000)]) {
        let mut rows = switches();
        rows["asks"]["every_line"]["timeout_ms"] = json!(says_ms);
        world.translator.take_rows(&serde_json::from_value(rows).expect("rows"));
        app.say("ticket", json!({"token": hearing::signed(&hearing::number(n, with_rights(Some(RIGHTS))))})).await;
        assert_eq!(app.next().await["every_line_ms"], json!(told_ms));
    }
    // Nobody is named any more: the right is there, and no time.
    world.translator.take_rows(&serde_json::from_value(json!({"engines": {}, "companies": {}, "asks": {}})).expect("rows"));
    app.say("ticket", json!({"token": hearing::signed(&hearing::number(4, with_rights(Some(RIGHTS))))})).await;
    let told = app.next().await;
    assert_eq!((&told["rights"], told.get("every_line_ms")), (&json!(RIGHTS), None));
}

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

impl Paper {
    fn text(&self) -> String {
        String::from_utf8(self.0.lock().unwrap().clone()).unwrap()
    }
}

/// How often an answer has a word of one region: a number in the log at the end of the call, and never the word. The answer goes to the app.
#[tokio::test]
async fn an_answer_that_is_not_polite_is_counted_without_its_words() {
    let paper = Paper::default();
    let writer = paper.clone();
    // Why there are two of them: tests/first_look.rs.
    let _second = tracing::Dispatch::new(assist_relay::logging::subscriber("trace", std::io::sink));
    let _log = tracing::subscriber::set_default(assist_relay::logging::subscriber("trace", move || writer.clone()));
    let world = World::new().await;
    let (mut app, _) = world.call(&with_rights(Some(RIGHTS))).await;
    app.say("names", json!({"names": [{"id": "n-1", "kind": "company", "forms": ["Zain", "زين"]}]})).await;
    let lines = ["وقعنا العقد مع زين أمس.", "السعر وايد مرتفع.", "السعر مرتفع."];
    for (n, text) in (1..).zip(lines) {
        app.say("line.final", finished("them", n, LINE)).await;
        *world.companies.inside.says.lock().unwrap() = Some(text.to_owned());
        let mut job = asked_for(&format!("them-{n}"), LINE);
        job["to"] = json!("ar");
        app.job("translate", job).await;
        assert_eq!(app.next().await["data"]["text"], json!(text));
    }
    app.state("ended", "off").await;
    until("the last line of the log", || paper.text().contains("\"call_ended\"")).await;
    let log = paper.text();
    let ended: Value = serde_json::from_str(log.lines().find(|line| line.contains("\"call_ended\"")).unwrap()).unwrap();
    assert_eq!((&ended["every_line"], &ended["off_style"], &ended["no_every_line"]), (&json!(3), &json!(1), &json!(0)));
    assert!(!log.contains("وايد") && !log.contains("زين") && !log.contains("مرتفع") && !log.contains(KEY));
}

// ---- words that an ear is not sure of, and a word that nobody heard

/// An invented line, two words of it that an ear is not sure of, and the word before which one was not heard.
const UNSURE_LINE: &str = "ہم جمعہ سے پہلے پندرہ یونٹ نہیں بھیج سکتے";

fn place(word: &str) -> [usize; 2] {
    let from = UNSURE_LINE[..UNSURE_LINE.find(word).expect("a word of the line")].encode_utf16().count();
    [from, from + word.encode_utf16().count()]
}

fn with_unsure_words(line_id: &str) -> Value {
    let mut job = asked_for(line_id, UNSURE_LINE);
    job["unsure"] = json!([place("پندرہ"), place("نہیں")]);
    job["missing"] = json!([place("بھیج")[0]]);
    job
}

async fn world_that_shows_marks() -> World {
    let world = World::new().await;
    let mut config = (*world.relay.config.get()).clone();
    config.translate.unsure = true;
    world.relay.config.set(config);
    world
}

#[tokio::test]
async fn the_app_says_which_words_are_unsure_and_hears_where_they_stand_in_the_translation() {
    let world = world_that_shows_marks().await;
    let (mut app, _) = world.call(&with_rights(Some(RIGHTS))).await;

    // A model that says the marks again: the two words are still the unsure ones, and the hole is shown.
    app.say("line.final", finished("them", 1, UNSURE_LINE)).await;
    *world.companies.inside.says.lock().unwrap() = Some("We ⟦can't⟧ ⟦…⟧ send ⟦fifteen⟧ units before Friday.".to_owned());
    app.job("translate", with_unsure_words("them-1")).await;
    let told = app.next().await;
    let text = "We can't … send fifteen units before Friday.";
    assert_eq!(told["data"], json!({"text": text, "again": false, "by": MODEL, "every_line": true, "unsure": [[3, 8], [16, 23]], "missing": [9]}));
    let input = world.companies.asked()[0]["input"].as_str().unwrap().to_owned();
    assert!(input.contains(&format!("{UNSURE_RULE}\n<line>\n")), "the model is told what the marks are, right before the line");
    assert_eq!(line_of(&input), "ہم جمعہ سے پہلے ⟦پندرہ⟧ یونٹ ⟦نہیں⟧ ⟦…⟧ بھیج سکتے");

    // A model that makes the sentence smooth: nobody knows where the unsure words are, and no word of it is sure.
    app.say("line.final", finished("them", 2, UNSURE_LINE)).await;
    let smooth = "We can't send fifteen units before Friday.";
    *world.companies.inside.says.lock().unwrap() = Some(smooth.to_owned());
    app.job("translate", with_unsure_words("them-2")).await;
    let told = app.next().await;
    assert_eq!(told["data"], json!({"text": smooth, "again": false, "by": MODEL, "every_line": true, "unsure_all": true}));
}

#[tokio::test]
async fn without_the_switch_the_model_that_translates_every_line_sees_no_mark() {
    let world = World::new().await;
    let (mut app, _) = world.call(&with_rights(Some(RIGHTS))).await;
    for (n, job) in [(1, with_unsure_words("them-1")), (2, asked_for("them-2", UNSURE_LINE))] {
        app.say("line.final", finished("them", n, UNSURE_LINE)).await;
        app.job("translate", job).await;
        let told = app.next().await;
        // Only the line whose words are unsure says so, and of all of its translation.
        let mut data = json!({"text": format!("In English: {UNSURE_LINE}"), "again": false, "by": MODEL, "every_line": true});
        if n == 1 {
            data["unsure_all"] = json!(true);
        }
        assert_eq!(told["data"], data);
    }
    let asked = world.companies.asked();
    assert!(!asked[0].to_string().contains('⟦') && !asked[0].to_string().contains(UNSURE_RULE));
    let line = |body: &Value| line_of(body["input"].as_str().unwrap()).to_owned();
    assert_eq!((line(&asked[0]), line(&asked[1])), (UNSURE_LINE.to_owned(), UNSURE_LINE.to_owned()));
}

#[tokio::test]
async fn an_answer_of_marks_alone_is_no_translation() {
    let companies = Companies::start().await;
    *companies.inside.says.lock().unwrap() = Some("⟧ ⟧".to_owned());
    let mut call = Call::new(&companies);
    call.ask(serde_json::from_value(with_unsure_words("them-1")).expect("a job"));
    let done = call.next().await;
    assert_eq!(done.answer, Err(WhyNot::Unreadable), "nothing is left to read, and no sign is ever shown");
    assert!(done.by.is_none() && done.unsure.is_empty() && !done.all_unsure);
}
