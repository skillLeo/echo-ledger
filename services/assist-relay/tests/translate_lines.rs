//! One line of a call and its translation, against a pretend Claude on 127.0.0.1: what it is asked, what comes back in time,
//! what is no translation, and what every line costs. The last part goes the whole way: the app of a call gives the job, and
//! the server gives the key and the switches. The key is a made-up word, and every sentence is invented.

mod common;
mod hearing;

use std::fmt::Write as _;
use std::sync::atomic::{AtomicU64, AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};
use std::time::Duration;

use assist_relay::budget::cost_micros;
use assist_relay::checks::look::{FAULTS_IN_A_ROW, PAUSE};
use assist_relay::checks::used::{CostLine, Costs, WhyNot};
use assist_relay::config::{RelayConfig, Secret, Shared};
use assist_relay::hearing::money::Money;
use assist_relay::hearing::numbers::NUMBERS_PATH;
use assist_relay::hearing::ticket::CallClaims;
use assist_relay::hearing::translate::{
    AT_ONCE, Choice, Done, IN_TIME, MOST_OPEN, TranslateConfig, Translations, Translator, Used,
};
use assist_relay::hearing::Calls;
use assist_relay::internal::{ENGINE_KEYS_PATH, ENGINE_ROWS_PATH};
use assist_relay::provider::Usage;
use assist_relay::time::unix_now;
use axum::body::Bytes;
use axum::extract::State as Of;
use axum::http::{HeaderMap, Method, StatusCode};
use axum::response::{IntoResponse, Response};
use hearing::{App, Engine, Relay, Says, Server, number, signed, signer, ticket, until, with_file, with_rights};
use madad_core::names::NameIn;
use madad_record::output::Translate;
use madad_translate::{MOST_MARKS, UNSURE_RULE};
use serde_json::{Value, json};
use tokio::io::DuplexStream;
use tokio::time::{Instant, sleep, timeout};

const KEY: &str = "made-up-key-of-the-translations";
const FIRST: &str = "claude-sonnet-5-6";
const AGAIN: &str = "claude-sonnet-5-6";
/// It translated until 27 December 2026. A server may still name it.
const QUICK: &str = "claude-haiku-5-5";
const LINE: &str = "ہم 4000 پیس مارچ میں بھیجیں گے";
const TEXT: &str = "We will send 4000 pieces in March";

// ---- the pretend Claude

/// What it does with a line.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
enum Mood {
    Well,
    /// It thinks first, and then answers in two parts.
    Thinks,
    Never,
    Refuses,
    /// The answer is longer than it may be.
    CutOff,
    /// It stops for a reason that nobody knows yet.
    Stops,
    Empty,
    /// A 200 whose JSON stops in the middle.
    Broken,
    /// An answer without a word on what it used.
    Uncounted,
    /// It makes the sentence smooth: no mark of the line is in its answer.
    Smooth,
    /// It says as many marks as it got, but sets its one mark at another word than the unsure one.
    Moves,
    Fails(u16),
}

struct Inside {
    mood: Mutex<Mood>,
    takes_ms: AtomicU64,
    asked: Mutex<Vec<(HeaderMap, Value)>>,
    running: AtomicUsize,
    most_at_once: AtomicUsize,
}

struct Claude {
    base: String,
    inside: Arc<Inside>,
}

/// Counts a request for as long as somebody waits for it.
struct Running(Arc<Inside>);

impl Drop for Running {
    fn drop(&mut self) {
        self.0.running.fetch_sub(1, Ordering::SeqCst);
    }
}

/// What the company refuses with a 400.
fn is_wrong(headers: &HeaderMap, body: &Value) -> bool {
    let version = headers.get("anthropic-version").and_then(|value| value.to_str().ok());
    let thinking = &body["thinking"];
    version != Some("2026-10-21")
        || !(body["model"] == AGAIN && thinking.is_null())
        || !body["max_tokens"].as_u64().is_some_and(|most| most > 0)
        || ["temperature", "top_p", "top_k"].iter().any(|field| body.get(field).is_some())
        || body["system"][0]["text"].as_str().is_none_or(str::is_empty)
        || body["messages"][0]["content"][0]["text"].as_str().is_none_or(str::is_empty)
}

/// The line to translate, as it stands in a question.
fn line_of(body: &Value) -> &str {
    let text = body["messages"][0]["content"][0]["text"].as_str().expect("a text");
    let (_, rest) = text.split_once("<line>\n").expect("its beginning");
    rest.split_once("\n</line>").expect("its end").0
}

async fn reply(Of(inside): Of<Arc<Inside>>, headers: HeaderMap, raw: Bytes) -> Response {
    let running = inside.running.fetch_add(1, Ordering::SeqCst) + 1;
    let _running = Running(inside.clone());
    inside.most_at_once.fetch_max(running, Ordering::SeqCst);
    let body: Value = serde_json::from_slice(&raw).expect("JSON");
    let is_right_key = headers.get("x-api-key").is_some_and(|key| key == KEY);
    let is_wrong = is_wrong(&headers, &body);
    inside.asked.lock().unwrap().push((headers, body.clone()));
    let mood = *inside.mood.lock().unwrap();
    // An error of the company repeats what was sent: nothing of it may be in a log.
    let error = |status: u16| {
        let status = StatusCode::from_u16(status).unwrap();
        let body = json!({"type": "error", "error": {"type": "an_error", "message": body.to_string()}});
        (status, body.to_string()).into_response()
    };
    if !is_right_key {
        return error(401);
    }
    if is_wrong {
        return error(400);
    }
    let text = if line_of(&body) == LINE {
        TEXT.to_owned()
    } else if line_of(&body).contains('⟦') {
        word_by_word(line_of(&body))
    } else {
        format!("In English: {}", line_of(&body))
    };
    let part = |text: &str| json!({"type": "text", "text": text});
    let (content, stop_reason) = match mood {
        Mood::Never => std::future::pending().await,
        Mood::Fails(status) => return error(status),
        Mood::Refuses => (json!([]), "refusal"),
        Mood::CutOff => (json!([part("We will send 40")]), "max_tokens"),
        Mood::Stops => (json!([part(&text)]), "a_new_reason"),
        Mood::Empty => (json!([part(" \n ")]), "end_turn"),
        Mood::Thinks => {
            let (first, rest) = text.split_at(7);
            let thinks = json!({"type": "thinking", "thinking": "MARKTHOUGHT", "signature": "s"});
            let unknown = json!({"type": "a_new_kind", "text": "MARKTHOUGHT"});
            (json!([thinks, unknown, part(first), part(rest)]), "end_turn")
        }
        Mood::Well | Mood::Broken | Mood::Uncounted => (json!([part(&format!("\"{text}\""))]), "end_turn"),
        Mood::Smooth => (json!([part(&text.replace(['⟦', '⟧', '…'], ""))]), "end_turn"),
        Mood::Moves => {
            let moved = text.replace(['⟦', '⟧'], "").replace(other("deliver"), &format!("⟦{}⟧", other("deliver")));
            (json!([part(&moved)]), "end_turn")
        }
    };
    sleep(Duration::from_millis(inside.takes_ms.load(Ordering::SeqCst))).await;
    let mut answer = json!({
        "id": "msg_1", "type": "message", "role": "assistant", "model": body["model"], "content": content, "stop_reason": stop_reason,
        "usage": {"input_tokens": 310, "cache_creation_input_tokens": 0, "cache_read_input_tokens": 0, "output_tokens": 25},
    });
    if mood == Mood::Uncounted {
        answer.as_object_mut().unwrap().remove("usage");
    }
    let mut answer = answer.to_string();
    if mood == Mood::Broken {
        answer.truncate(answer.len() / 2);
    }
    answer.into_response()
}

/// What one answer of it uses.
fn cost(model: &str) -> u64 {
    let one = Usage { input_tokens: 310, output_tokens: 25, ..Usage::default() };
    cost_micros(RelayConfig::built_in().model(model).expect("a price"), &one)
}

impl Claude {
    async fn start() -> Claude {
        let inside = Arc::new(Inside {
            mood: Mutex::new(Mood::Well),
            takes_ms: AtomicU64::new(5),
            asked: Mutex::default(),
            running: AtomicUsize::new(0),
            most_at_once: AtomicUsize::new(0),
        });
        let app = axum::Router::new().route("/v1/messages", axum::routing::post(reply)).with_state(inside.clone());
        let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
        let base = format!("http://{}", listener.local_addr().unwrap());
        tokio::spawn(async move { axum::serve(listener, app).await.unwrap() });
        Claude { base, inside }
    }

    fn mood(&self, mood: Mood) {
        *self.inside.mood.lock().unwrap() = mood;
    }

    fn takes(&self, ms: u64) {
        self.inside.takes_ms.store(ms, Ordering::SeqCst);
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
}

#[derive(Debug, Default)]
struct Bills(Mutex<Vec<CostLine>>);

impl Costs for Bills {
    fn wrote(&self, line: &CostLine) {
        self.0.lock().unwrap().push(line.clone());
    }
}

// ---- a call

/// The server's switches, also with the model that nobody asks any more, with room and money.
fn switches() -> Value {
    json!({"engines": {}, "companies": {"anthropic": {"at_once": null, "a_minute": null, "a_day": null, "wait_seconds": 0}},
           "asks": {"translation": {"models": [QUICK, AGAIN], "timeout_ms": 3_000, "most_asks": 1_000, "most_cents": 1_000}}})
}

fn job(n: u32, text: &str) -> Translate {
    let line_id = format!("them-{n}");
    Translate { line_id, text: text.to_owned(), from: Some("ur".to_owned()), to: "en".to_owned(), keep: Vec::new(), again: false, every_line: false, said_by: None, said_to: None, unsure: Vec::new(), missing: Vec::new() }
}

fn person(forms: &[&str]) -> NameIn {
    let forms = forms.iter().map(|form| (*form).to_owned()).collect();
    NameIn { id: "n-1".to_owned(), kind: Some("person".to_owned()), forms }
}

struct Call {
    lines: Translations,
    translator: Arc<Translator>,
    bills: Arc<Bills>,
    money: Money,
    used: Used,
}

impl Call {
    fn new(claude: &Claude) -> Call {
        Call::with(claude, Money::of(1_000), RelayConfig::built_in())
    }

    fn with(claude: &Claude, money: Money, config: RelayConfig) -> Call {
        let (bills, used) = (Arc::new(Bills::default()), Used::default());
        let translator = Arc::new(Translator::at(&claude.base, Arc::new(Shared::new(config)), bills.clone()));
        translator.take_key(Some(Secret::new(KEY)));
        let lines = Translations::new(translator.clone(), "c-1", Instant::now(), money.clone(), used.clone());
        let call = Call { lines, translator, bills, money, used };
        call.switch(|_| {});
        call
    }

    fn switch(&self, change: impl FnOnce(&mut Value)) {
        let mut rows = switches();
        change(&mut rows);
        self.translator.take_rows(&serde_json::from_value(rows).expect("rows"));
    }

    fn ask(&mut self, job: Translate) {
        self.lines.ask(job, &[], &[]);
    }

    async fn next(&mut self) -> Done {
        timeout(Duration::from_secs(5), self.lines.next()).await.expect("no line waits for ever")
    }

    /// Asks for a line and waits for what comes of it.
    async fn answer(&mut self, job: Translate) -> Result<String, WhyNot> {
        let line_id = job.line_id.clone();
        self.ask(job);
        let done = self.next().await;
        assert_eq!(done.job.line_id, line_id);
        done.answer
    }

    /// For a while nothing ends.
    async fn is_quiet(&mut self) {
        let done = timeout(Duration::from_millis(60), self.lines.next()).await;
        assert!(done.is_err(), "nothing ends now: {done:?}");
    }

    /// Until the pretend Claude works on so many lines.
    async fn until_it_works_on(&mut self, claude: &Claude, lines: usize) {
        for _ in 0..100 {
            self.is_quiet().await;
            if claude.running() == lines {
                return;
            }
        }
        panic!("it works on {} lines, not on {lines}", claude.running());
    }

    fn bills(&self) -> Vec<CostLine> {
        self.bills.0.lock().unwrap().clone()
    }

    /// Everything that left has its bill, and the call paid exactly that.
    fn has_paid_its_bills(&self) -> u64 {
        let sum = self.bills().iter().map(|bill| bill.micro_usd).sum();
        assert_eq!((self.money.used(), self.used.so_far()), (sum, (u32::try_from(self.bills().len()).unwrap(), sum)));
        sum
    }
}

/// The clock goes on by itself.
async fn later(time: Duration) {
    tokio::time::pause();
    tokio::time::advance(time).await;
    tokio::time::resume();
}

// ---- the question

#[tokio::test]
async fn one_line_goes_in_and_its_translation_comes_back_with_its_price() {
    let claude = Claude::start().await;
    let mut call = Call::new(&claude);
    // The quotes that the model puts around it are not said.
    assert_eq!(call.answer(job(1, LINE)).await, Ok(TEXT.to_owned()));

    let (headers, body) = claude.inside.asked.lock().unwrap()[0].clone();
    let header = |name: &str| headers[name].to_str().unwrap();
    assert_eq!((header("x-api-key"), header("content-type")), (KEY, "application/json"));
    assert!(headers.get("anthropic-beta").is_none());
    let mut fields: Vec<&String> = body.as_object().unwrap().keys().collect();
    fields.sort();
    assert_eq!(fields, ["max_tokens", "messages", "model", "output_config", "system"], "this model takes no word on its thinking");
    assert_eq!((&body["model"], &body["output_config"]), (&json!(FIRST), &json!({"effort": "low"})));
    assert_eq!(body["messages"], json!([{"role": "user", "content": [{"type": "text", "text": format!("<line>\n{LINE}\n</line>")}]}]));
    let instruction = body["system"][0]["text"].as_str().unwrap();
    assert!(instruction.starts_with("Translate one line of a live business call from Urdu to English."), "{instruction}");
    let most = body["max_tokens"].as_u64().unwrap();
    assert!((1_200..1_600).contains(&most), "room for twice the line and for what it thinks, and not for a story: {most}");

    let bills = call.bills();
    let [bill] = bills.as_slice() else { panic!("one line, one bill: {bills:?}") };
    assert_eq!((bill.call.as_str(), bill.kind, bill.model, bill.how), ("c-1", "translation", FIRST, "measured"));
    assert_eq!((bill.input, bill.output, bill.micro_usd), (310, 25, cost(FIRST)));
    assert!(bill.micro_usd > 0 && bill.first_ms.is_some_and(|first| first <= bill.total_ms), "{bill:?}");
    assert_eq!(call.has_paid_its_bills(), cost(FIRST), "what it did not cost came back");
}

/// The quick one was the weakest on hard lines: relay.toml cannot name it, and no line goes to it, also when the server still allows it.
#[tokio::test]
async fn the_quick_one_translates_nothing_any_more() {
    let claude = Claude::start().await;
    for thinking in [false, true] {
        let quick = Choice { model: QUICK.to_owned(), effort: "low".to_owned(), thinking };
        let mut config = RelayConfig::built_in();
        config.translate = TranslateConfig { first: quick.clone(), again: quick, ..TranslateConfig::default() };
        assert!(config.translate.check().is_err());
        let mut call = Call::with(&claude, Money::of(1_000), config);
        for (n, again) in [(1, false), (2, true)] {
            call.ask(Translate { again, ..job(n, LINE) });
            assert_eq!(call.next().await.answer, Err(WhyNot::Off));
        }
        assert_eq!(call.has_paid_its_bills(), 0);
    }
    assert_eq!(claude.times(), 0);
}

#[tokio::test]
async fn the_second_try_goes_to_its_own_model_with_the_words_that_must_stay() {
    let claude = Claude::start().await;
    claude.mood(Mood::Thinks);
    let mut call = Call::new(&claude);
    let again = Translate { again: true, keep: vec!["4000".to_owned(), "مارچ".to_owned()], ..job(1, LINE) };
    // Its two parts together, and nothing of what it thought.
    assert_eq!(call.answer(again).await, Ok(TEXT.to_owned()));
    let body = &claude.asked()[0];
    assert_eq!((&body["model"], &body["output_config"]), (&json!(AGAIN), &json!({"effort": "low"})));
    assert!(body.get("thinking").is_none(), "this model takes no word on its thinking");
    let text = body["messages"][0]["content"][0]["text"].as_str().unwrap();
    assert!(text.contains("<keep>\n4000\nمارچ\n</keep>"), "{text}");
    assert!(body["max_tokens"].as_u64().unwrap() >= 1_200, "what it thinks needs room too");
    assert_eq!((call.bills()[0].model, call.has_paid_its_bills()), (AGAIN, cost(AGAIN)));
}

#[tokio::test]
async fn the_four_lines_before_go_along_and_the_names_and_never_a_fifth_line() {
    let claude = Claude::start().await;
    let mut call = Call::new(&claude);
    let before = ["MARKFIFTH line", "the second", "the third", "the fourth", "the last"];
    call.lines.ask(job(6, LINE), &before, &[person(&["Kamran", "کامران"])]);
    assert!(call.next().await.answer.is_ok());
    let text = claude.asked()[0]["messages"][0]["content"][0]["text"].as_str().unwrap().to_owned();
    let expected = "<before>\nthe second\nthe third\nthe fourth\nthe last\n</before>\n<names>\nKamran = کامران\n</names>\n";
    assert_eq!(text, format!("{expected}<line>\n{LINE}\n</line>"));
}

#[tokio::test]
async fn without_a_language_the_words_themselves_tell_it() {
    let claude = Claude::start().await;
    let mut call = Call::new(&claude);
    let nobody_says = Translate { from: None, ..job(1, "ہم کل فیصلہ کریں گے") };
    assert!(call.answer(nobody_says).await.is_ok());
    let instruction = claude.asked()[0]["system"][0]["text"].as_str().unwrap().to_owned();
    assert!(instruction.contains("from Urdu to English"), "{instruction}");
}

#[tokio::test]
async fn a_line_that_is_only_a_yes_asks_nobody() {
    let claude = Claude::start().await;
    let mut call = Call::with(&claude, Money::of(0), RelayConfig::built_in());
    // Not even a key or a switch is needed for it.
    call.translator.take_key(None);
    call.switch(|rows| rows["asks"] = json!({}));
    for (n, (text, from)) in [("جی ہاں", "ur"), ("نعم", "ar"), ("Okay.", "en")].into_iter().enumerate() {
        let to = if from == "en" { "ur" } else { "en" };
        let yes = Translate { from: Some(from.to_owned()), to: to.to_owned(), ..job(u32::try_from(n).unwrap(), text) };
        let answer = call.answer(yes).await;
        assert!(answer.as_ref().is_ok_and(|text| !text.is_empty()), "{text}: {answer:?}");
    }
    assert_eq!((claude.times(), call.bills().len(), call.money.used()), (0, 0, 0));
}

// ---- what is no translation

#[tokio::test]
async fn a_refused_cut_off_empty_or_broken_answer_is_no_translation() {
    let claude = Claude::start().await;
    let faults = [
        (Mood::Refuses, WhyNot::Refused, true),
        (Mood::CutOff, WhyNot::Unreadable, true),
        (Mood::Stops, WhyNot::Unreadable, true),
        (Mood::Empty, WhyNot::Unreadable, true),
        (Mood::Broken, WhyNot::Unreadable, false),
        (Mood::Fails(400), WhyNot::Refused, true),
        (Mood::Fails(402), WhyNot::Refused, true),
        (Mood::Fails(429), WhyNot::Busy, true),
        (Mood::Fails(500), WhyNot::Down, false),
        (Mood::Fails(529), WhyNot::Down, false),
    ];
    for (mood, why, is_measured) in faults {
        let mut call = Call::new(&claude);
        claude.mood(mood);
        let before = claude.times();
        assert_eq!(call.answer(job(1, LINE)).await, Err(why), "{mood:?}");
        assert_eq!(claude.times() - before, 1, "{mood:?}: the app asks again, and not the relay");
        let bills = call.bills();
        assert_eq!((bills.len(), bills[0].how == "measured"), (1, is_measured), "{mood:?}: {bills:?}");
        // An answer has to be paid, also one that nobody can use. A plain no of the company costs nothing.
        assert_eq!(bills[0].micro_usd == 0, matches!(mood, Mood::Fails(status) if status < 500), "{mood:?}: {bills:?}");
        call.has_paid_its_bills();
        // The next line is asked again.
        claude.mood(Mood::Well);
        if why != WhyNot::Busy {
            assert_eq!(call.answer(job(2, LINE)).await, Ok(TEXT.to_owned()), "after {mood:?}");
        }
    }
}

#[tokio::test]
async fn an_answer_that_does_not_say_what_it_used_is_paid_as_if_in_full() {
    let claude = Claude::start().await;
    claude.mood(Mood::Uncounted);
    let mut call = Call::new(&claude);
    assert_eq!(call.answer(job(1, LINE)).await, Ok(TEXT.to_owned()));
    assert_eq!(call.bills()[0].how, "estimated");
    assert!(call.has_paid_its_bills() > cost(FIRST));
}

#[tokio::test]
async fn never_later_than_three_seconds() {
    let claude = Claude::start().await;
    claude.mood(Mood::Never);
    let mut call = Call::new(&claude);
    // The server may not name more than that either.
    call.switch(|rows| rows["asks"]["translation"]["timeout_ms"] = json!(60_000));
    let began = Instant::now();
    assert_eq!(call.answer(job(1, LINE)).await, Err(WhyNot::Late));
    let took = began.elapsed();
    assert!(took >= IN_TIME - Duration::from_millis(50) && took < IN_TIME + Duration::from_millis(400), "{took:?}");
    assert_eq!(IN_TIME, Duration::from_secs(3));
    // Nobody waits for it any more, and it is paid as if it had been answered in full.
    call.until_it_works_on(&claude, 0).await;
    assert_eq!((call.bills().len(), call.bills()[0].how), (1, "estimated"));
    assert!(call.has_paid_its_bills() > 0);
}

#[tokio::test]
async fn the_server_and_the_settings_can_give_less_time() {
    let claude = Claude::start().await;
    claude.takes(1_500);
    let mut short = RelayConfig::built_in();
    short.translate.in_time_ms = 200;
    for (server_ms, config) in [(200, RelayConfig::built_in()), (3_000, short)] {
        let mut call = Call::with(&claude, Money::of(1_000), config);
        call.switch(|rows| rows["asks"]["translation"]["timeout_ms"] = json!(server_ms));
        let began = Instant::now();
        assert_eq!(call.answer(job(1, LINE)).await, Err(WhyNot::Late));
        assert!(began.elapsed() < Duration::from_millis(1_000), "{:?}", began.elapsed());
    }
}

#[tokio::test]
async fn an_answer_that_nobody_took_in_time_is_late_too() {
    let claude = Claude::start().await;
    claude.takes(100);
    let mut call = Call::new(&claude);
    call.ask(job(1, LINE));
    call.until_it_works_on(&claude, 1).await;
    // The answer comes, and the call is busy with something else for longer than a line may take.
    sleep(Duration::from_millis(300)).await;
    later(IN_TIME).await;
    assert_eq!(call.next().await.answer, Err(WhyNot::Late));
    call.has_paid_its_bills();
    // It was busy before it could even ask: then nothing leaves any more.
    call.ask(job(2, LINE));
    later(IN_TIME).await;
    assert_eq!(call.next().await.answer, Err(WhyNot::Late));
    assert_eq!((claude.times(), call.bills().len(), call.lines.open()), (1, 1, 0));
}

// ---- who may ask, and what it costs

#[tokio::test]
async fn without_a_switch_a_key_room_or_money_no_line_leaves() {
    let claude = Claude::start().await;
    let translation = |field: &'static str, value: Value| move |rows: &mut Value| rows["asks"]["translation"][field] = value;
    type Change = Box<dyn FnOnce(&mut Value)>;
    let closed: [(&str, WhyNot, u64, Change); 7] = [
        ("off", WhyNot::Off, 50, Box::new(|rows| rows["asks"] = json!({}))),
        ("only the other model", WhyNot::Off, 50, Box::new(translation("models", json!([QUICK])))),
        ("no word on the company", WhyNot::Off, 50, Box::new(|rows| rows["companies"] = json!({}))),
        ("no room", WhyNot::Busy, 50, Box::new(|rows| rows["companies"]["anthropic"]["a_minute"] = json!(0))),
        ("no money in the ticket", WhyNot::NoMoney, 0, Box::new(|_| {})),
        ("no money for this kind", WhyNot::NoMoney, 50, Box::new(translation("most_cents", json!(0)))),
        ("no lines for this kind", WhyNot::NoMoney, 50, Box::new(translation("most_asks", json!(0)))),
    ];
    for (what, why, cents, change) in closed {
        let mut call = Call::with(&claude, Money::of(cents), RelayConfig::built_in());
        call.switch(change);
        assert_eq!(call.answer(job(1, LINE)).await, Err(why), "{what}");
        assert_eq!((claude.times(), call.bills().len(), call.money.used()), (0, 0, 0), "{what}");
        assert_eq!(call.used.so_far(), (0, 0), "{what}");
        // As soon as it is there again, the next line is asked.
        if cents > 0 {
            call.switch(|_| {});
            assert_eq!(call.answer(job(2, LINE)).await, Ok(TEXT.to_owned()), "after {what}");
            claude.inside.asked.lock().unwrap().clear();
        }
    }
    for key in [None, Some(Secret::new(""))] {
        let mut call = Call::new(&claude);
        call.translator.take_key(key);
        assert_eq!(call.answer(job(1, LINE)).await, Err(WhyNot::NoKey));
        assert_eq!((claude.times(), call.bills().len(), call.money.used()), (0, 0, 0));
    }
}

#[tokio::test]
async fn a_line_that_waited_until_its_time_was_over_is_no_fault_of_the_company() {
    let claude = Claude::start().await;
    let mut call = Call::new(&claude);
    claude.mood(Mood::Never);
    for n in 1..=4 {
        call.ask(job(n, LINE));
    }
    call.until_it_works_on(&claude, AT_ONCE).await;
    // Five more find no place.
    for n in 5..=9 {
        call.ask(job(n, LINE));
    }
    call.is_quiet().await;
    later(IN_TIME).await;
    for _ in 1..=9 {
        assert_eq!(call.next().await.answer, Err(WhyNot::Late));
    }
    assert_eq!((claude.times(), call.bills().len()), (4, 4), "five never left");
    // Four faults are no reason to stop asking.
    claude.mood(Mood::Well);
    assert_eq!(call.answer(job(10, LINE)).await, Ok(TEXT.to_owned()));
}

#[tokio::test]
async fn a_call_has_only_so_many_lines_and_so_much_money_for_them() {
    let claude = Claude::start().await;
    let mut call = Call::new(&claude);
    call.switch(|rows| rows["asks"]["translation"]["most_asks"] = json!(2));
    for n in 1..=2 {
        assert!(call.answer(job(n, LINE)).await.is_ok());
    }
    assert_eq!(call.answer(job(3, LINE)).await, Err(WhyNot::NoMoney));
    // The same call after a break goes on with the same count.
    let clock = Instant::now();
    call.lines = Translations::new(call.translator.clone(), "c-1", clock, call.money.clone(), call.used.clone());
    assert_eq!(call.answer(job(4, LINE)).await, Err(WhyNot::NoMoney));
    assert_eq!(claude.times(), 2);

    // The highest price of a line of this model is more than a cent: a second one does not fit into two cents while the
    // first is on its way, and does when it was cheaper than that.
    let mut call = Call::new(&claude);
    call.switch(|rows| rows["asks"]["translation"]["most_cents"] = json!(2));
    claude.takes(150);
    let again = |n| Translate { again: true, ..job(n, LINE) };
    call.ask(again(1));
    call.ask(again(2));
    let (one, two) = (call.next().await, call.next().await);
    assert_eq!((one.job.line_id.as_str(), one.answer), ("them-2", Err(WhyNot::NoMoney)));
    assert_eq!((two.job.line_id.as_str(), two.answer), ("them-1", Ok(TEXT.to_owned())));
    assert!(call.answer(again(3)).await.is_ok());
    assert_eq!(call.has_paid_its_bills(), 2 * cost(AGAIN));
}

#[tokio::test]
async fn translations_take_only_a_part_of_the_room_at_the_company() {
    let claude = Claude::start().await;
    let mut call = Call::new(&claude);
    call.switch(|rows| rows["companies"]["anthropic"]["a_minute"] = json!(8));
    let mut left = 0;
    for n in 1..=8 {
        left += usize::from(call.answer(job(n, LINE)).await != Err(WhyNot::Busy));
    }
    assert_eq!((left, claude.times()), (2, 2), "a quarter of eight");
}

#[tokio::test]
async fn after_too_many_all_calls_leave_the_company_alone() {
    let claude = Claude::start().await;
    let mut call = Call::new(&claude);
    claude.mood(Mood::Fails(429));
    assert_eq!(call.answer(job(1, LINE)).await, Err(WhyNot::Busy));
    claude.mood(Mood::Well);
    let clock = Instant::now();
    let mut other = Translations::new(call.translator.clone(), "c-2", clock, Money::of(50), Used::default());
    other.ask(job(1, LINE), &[], &[]);
    assert_eq!(other.next().await.answer, Err(WhyNot::Busy));
    assert_eq!(claude.times(), 1);
}

#[tokio::test]
async fn after_five_faults_in_a_row_a_call_asks_nothing_for_a_while() {
    let claude = Claude::start().await;
    let mut call = Call::new(&claude);
    // What a model does not want to translate, or not to the end, is no fault of the company.
    for (n, mood) in [Mood::Refuses, Mood::CutOff, Mood::Empty].into_iter().cycle().take(9).enumerate() {
        claude.mood(mood);
        assert!(call.answer(job(u32::try_from(n).unwrap(), LINE)).await.is_err());
    }
    assert_eq!(claude.times(), 9);
    claude.mood(Mood::Fails(529));
    for n in 0..FAULTS_IN_A_ROW {
        assert_eq!(call.answer(job(100 + n, LINE)).await, Err(WhyNot::Down));
    }
    claude.mood(Mood::Well);
    let times = claude.times();
    assert_eq!(call.answer(job(200, LINE)).await, Err(WhyNot::Paused));
    assert_eq!(claude.times(), times);
    later(PAUSE).await;
    assert_eq!(call.answer(job(201, LINE)).await, Ok(TEXT.to_owned()));
}

// ---- many lines, and lines that change

#[tokio::test]
async fn at_most_four_lines_of_a_call_are_with_the_model_at_once() {
    let claude = Claude::start().await;
    claude.takes(100);
    let mut call = Call::new(&claude);
    for n in 1..=12 {
        call.ask(job(n, LINE));
    }
    for _ in 1..=12 {
        assert!(call.next().await.answer.is_ok());
    }
    assert_eq!((claude.times(), claude.inside.most_at_once.load(Ordering::SeqCst)), (12, AT_ONCE));

    // More than anybody says in three seconds is not taken.
    claude.mood(Mood::Never);
    for n in 0..=u32::try_from(MOST_OPEN).unwrap() {
        call.ask(job(100 + n, LINE));
    }
    let first = call.next().await;
    assert_eq!((first.job.line_id.as_str(), first.answer), ("them-120", Err(WhyNot::Busy)));
    assert_eq!(call.lines.open(), MOST_OPEN);
}

#[tokio::test]
async fn the_same_job_twice_is_one_question() {
    let claude = Claude::start().await;
    claude.takes(200);
    let mut call = Call::new(&claude);
    call.ask(job(1, LINE));
    call.until_it_works_on(&claude, 1).await;
    call.ask(job(1, LINE));
    assert_eq!(call.next().await.answer, Ok(TEXT.to_owned()));
    call.is_quiet().await;
    // An app that lost its connection asks again, and gets the same answer for nothing.
    assert_eq!(call.answer(job(1, LINE)).await, Ok(TEXT.to_owned()));
    assert_eq!((claude.times(), call.bills().len()), (1, 1));
    // The second try is another question.
    assert!(call.answer(Translate { again: true, ..job(1, LINE) }).await.is_ok());
    assert_eq!(claude.times(), 2);
    // And a line that got no translation may be asked again.
    claude.mood(Mood::Refuses);
    assert!(call.answer(job(2, LINE)).await.is_err());
    claude.mood(Mood::Well);
    assert!(call.answer(job(2, LINE)).await.is_ok());
}

#[tokio::test]
async fn other_words_in_the_line_replace_the_ones_that_were_asked() {
    let claude = Claude::start().await;
    claude.takes(200);
    let mut call = Call::new(&claude);
    call.ask(job(1, "ہم 6000 پیس بھیجیں گے"));
    call.until_it_works_on(&claude, 1).await;
    call.ask(job(1, LINE));
    let done = call.next().await;
    assert_eq!((done.job.text.as_str(), done.answer), (LINE, Ok(TEXT.to_owned())));
    call.is_quiet().await;
    assert_eq!((claude.times(), claude.running()), (2, 0));
    // Both left, so both are paid.
    assert_eq!(call.bills().len(), 2);
    call.has_paid_its_bills();
}

#[tokio::test]
async fn a_line_that_is_taken_back_and_another_record_end_without_a_word() {
    let claude = Claude::start().await;
    let mut call = Call::new(&claude);
    assert!(call.answer(job(1, LINE)).await.is_ok());
    claude.mood(Mood::Never);
    call.ask(job(2, LINE));
    call.ask(job(3, LINE));
    call.until_it_works_on(&claude, 2).await;
    call.lines.gone("them-2");
    call.until_it_works_on(&claude, 1).await;
    call.lines.forget();
    call.until_it_works_on(&claude, 0).await;
    call.is_quiet().await;
    assert_eq!(call.bills().len(), 3, "what left is paid");
    call.has_paid_its_bills();
    // The ids of the new record are the same ones again, and mean other lines.
    claude.mood(Mood::Well);
    assert!(call.answer(job(1, LINE)).await.is_ok());
    assert_eq!(claude.times(), 4);
}

#[tokio::test]
async fn when_nobody_may_translate_any_more_whoever_waits_is_told() {
    let claude = Claude::start().await;
    let mut call = Call::new(&claude);
    assert!(call.answer(job(1, LINE)).await.is_ok());
    // This one is ready, and nobody has taken it yet.
    call.ask(job(2, "جی ہاں"));
    claude.mood(Mood::Never);
    call.ask(job(3, LINE));
    let ready = call.next().await;
    assert_eq!(ready.job.line_id, "them-2");
    call.until_it_works_on(&claude, 1).await;
    call.ask(job(4, "جی ہاں"));
    call.lines.stop();
    for line_id in ["them-4", "them-3"] {
        let done = call.next().await;
        assert_eq!((done.job.line_id.as_str(), done.answer), (line_id, Err(WhyNot::Off)));
    }
    call.until_it_works_on(&claude, 0).await;
    // And nothing that was there before is given again without a question.
    claude.mood(Mood::Well);
    assert!(call.answer(job(1, LINE)).await.is_ok());
    assert_eq!(claude.times(), 3);
}

// ---- no words, and the settings

#[tokio::test]
async fn no_word_of_the_call_and_no_key_can_be_printed() {
    let claude = Claude::start().await;
    let mut call = Call::new(&claude);
    let secret = Translate { keep: vec!["MARKWORD".to_owned()], ..job(1, "MARKWORD ہم کل ملیں گے") };
    call.lines.ask(secret, &["MARKWORD before"], &[person(&["MARKWORD"])]);
    let mut printed = format!("{:?} {:?} {:?}", call.lines, call.translator, call.used);
    let done = call.next().await;
    assert!(done.answer.as_ref().is_ok_and(|text| text.contains("MARKWORD")));
    write!(printed, "{done:?} {:?} {:?}", call.lines, call.bills()).unwrap();
    assert!(printed.contains("them-1"), "{printed}");
    for word in ["MARKWORD", KEY] {
        assert!(!printed.contains(word), "{printed}");
    }
}

#[test]
fn the_settings_name_the_two_models_and_nothing_else_is_taken() {
    let built_in = RelayConfig::built_in();
    assert_eq!(built_in.translate, TranslateConfig::default(), "relay.toml and a file without the part say the same");
    assert_eq!((built_in.translate.first.model.as_str(), built_in.translate.first.thinking), (FIRST, true));
    assert_eq!((built_in.translate.again.model.as_str(), built_in.translate.again.thinking), (AGAIN, true));
    assert_eq!(built_in.translate.check(), Ok(()));
    let second = built_in.model(AGAIN).expect("its price");
    assert!(!second.enabled, "nobody can pick it for live answers");

    let changes: [fn(&mut TranslateConfig); 5] = [
        |config| config.first.model = "claude-opus-5-5".to_owned(),
        |config| config.first.effort = "max".to_owned(),
        |config| config.again.thinking = false,
        |config| config.in_time_ms = 3_001,
        |config| config.in_time_ms = 0,
    ];
    for (n, change) in changes.into_iter().enumerate() {
        let mut config = TranslateConfig::default();
        change(&mut config);
        assert!(config.check().is_err(), "change {n}");
    }
}

// ---- the whole way

const RIGHT: &[&str] = &["translate"];
/// The relay has read all that was sent, and the answers that are on their way have come.
const A_MOMENT: Duration = Duration::from_millis(250);

struct World {
    relay: Relay,
    claude: Claude,
    translator: Arc<Translator>,
    bills: Arc<Bills>,
}

impl World {
    async fn new() -> World {
        let claude = Claude::start().await;
        let mut config = RelayConfig::built_in();
        config.calls.enabled = true;
        config.calls.keys = vec![signer().public()];
        let config = Arc::new(Shared::new(config));
        let (engine, bills) = (Arc::new(Engine::default()), Arc::new(Bills::default()));
        let translator = Arc::new(Translator::at(&claude.base, config.clone(), bills.clone()));
        translator.take_key(Some(Secret::new(KEY)));
        translator.take_rows(&serde_json::from_value(switches()).expect("rows"));
        let calls = Calls::with_translator(config.clone(), "echoledger", engine.clone(), translator.clone());
        World { relay: Relay { calls, config, engine }, claude, translator, bills }
    }

    async fn call(&self, claims: &CallClaims) -> App<DuplexStream> {
        let mut app = self.relay.open(claims).await.expect("a place");
        assert_eq!(app.next().await["type"], "ready");
        app.state("live", "on").await;
        app
    }
}

/// The line `them-<n>` as the app sends it when it is finished.
fn finished(n: u64, text: &str) -> Value {
    let at = n * 2_000;
    json!({"line": {"id": format!("them-{n}"), "side": "them", "n": n, "rev": 1, "state": "held", "start_ms": at, "end_ms": at + 1_500, "lang": "ur", "ears": 1,
                    "heard": {"text": text}, "shown": {"text": text, "from": "ear1"}, "facts": []}})
}

fn asked_for(n: u64, text: &str) -> Value {
    json!({"line_id": format!("them-{n}"), "text": text, "from": "ur", "to": "en", "keep": []})
}

fn translated(n: u64, text: &str, translation: &str) -> Value {
    json!({"type": "result", "call": "c_1", "line_id": format!("them-{n}"), "text": text, "of": "translation", "data": {"text": translation, "again": false, "by": FIRST}})
}

fn not_here(n: u64) -> Value {
    json!({"type": "not_here", "call": "c_1", "do": "translate", "line_id": format!("them-{n}")})
}

#[tokio::test]
async fn the_app_gives_the_job_and_gets_the_text_with_the_words_it_was_made_from() {
    let world = World::new().await;
    // Not one other right, no sound, and checks that are off: nothing of that stands in the way.
    let mut app = world.call(&with_rights(Some(RIGHT))).await;
    app.state("live", "off").await;
    app.say("line.final", finished(1, "ہم 6000 کی بات کر رہے تھے")).await;
    app.say("line.final", finished(2, LINE)).await;
    app.job("translate", asked_for(2, LINE)).await;
    assert_eq!(app.next().await, translated(2, LINE, TEXT));
    let text = world.claude.asked()[0]["messages"][0]["content"][0]["text"].as_str().unwrap().to_owned();
    assert_eq!(text, format!("<before>\nہم 6000 کی بات کر رہے تھے\n</before>\n<line>\n{LINE}\n</line>"));
    app.job("translate", asked_for(3, "جی ہاں")).await;
    let yes = app.next().await;
    assert_eq!((&yes["line_id"], &yes["of"], &yes["data"]["again"]), (&json!("them-3"), &json!("translation"), &json!(false)));
    assert_eq!(yes["data"].get("by"), None, "no model wrote it");
    assert_eq!(world.claude.times(), 1, "a yes asks nobody");
}

/// The app has to know whether a second engine wrote it: after a break the first job goes out twice.
#[tokio::test]
async fn every_translation_says_whether_it_answers_the_second_try() {
    let world = World::new().await;
    let mut app = world.call(&with_rights(Some(RIGHT))).await;
    for again in [false, true] {
        let mut job = asked_for(1, LINE);
        if again {
            job["again"] = json!(true);
        }
        let mut wanted = translated(1, LINE, TEXT);
        wanted["data"]["again"] = json!(again);
        // The second time it is the kept answer, and it says the same, also who wrote it.
        for _ in 0..2 {
            app.job("translate", job.clone()).await;
            assert_eq!(app.next().await, wanted);
        }
    }
    assert_eq!(world.claude.times(), 2);
}

#[tokio::test]
async fn without_the_right_the_switch_the_key_or_an_answer_the_app_hears_not_here_and_the_captions_go_on() {
    let world = World::new().await;
    let mut app = world.call(&with_rights(Some(&["ear2", "again", "checks", "sentences", "web", "agreed"]))).await;
    app.job("translate", asked_for(1, LINE)).await;
    // Not even a line that needs no model.
    app.job("translate", asked_for(2, "جی ہاں")).await;
    assert_eq!((app.next().await, app.next().await), (not_here(1), not_here(2)));

    // The next ticket gives it.
    let all = |n| number(n, ticket("user-1", "ws-1", "c-1"));
    app.say("ticket", json!({"token": signed(&all(2))})).await;
    assert_eq!(app.next().await["rights"], json!(hearing::ALL));
    app.job("translate", asked_for(3, LINE)).await;
    assert_eq!(app.next().await, translated(3, LINE, TEXT));

    world.translator.take_key(None);
    app.job("translate", asked_for(4, LINE)).await;
    assert_eq!(app.next().await, not_here(4));
    world.translator.take_key(Some(Secret::new(KEY)));
    world.claude.mood(Mood::Refuses);
    app.job("translate", asked_for(5, LINE)).await;
    assert_eq!(app.next().await, not_here(5));

    // The right goes while a line is with the model: whoever waits is told, and nobody waits for the model any more.
    world.claude.mood(Mood::Never);
    app.job("translate", asked_for(6, LINE)).await;
    until("the question", || world.claude.running() == 1).await;
    app.say("ticket", json!({"token": signed(&number(3, with_rights(Some(&["checks"]))))})).await;
    let seen = app.stay(A_MOMENT).await;
    assert!(seen.contains(&not_here(6)) && seen.iter().any(|message| message["rights"] == json!(["checks"])), "{seen:?}");
    assert_eq!(world.claude.running(), 0);
    // The captions of the call never stopped.
    app.say("line.final", finished(7, LINE)).await;
    assert_eq!(app.has_read().await, Vec::<Value>::new());
}

#[tokio::test]
async fn no_money_in_the_ticket_is_not_here_and_costs_nothing() {
    let world = World::new().await;
    let mut app = world.call(&CallClaims { cents: Some(0), ..with_rights(Some(RIGHT)) }).await;
    app.job("translate", asked_for(1, LINE)).await;
    assert_eq!(app.next().await, not_here(1));
    assert_eq!((world.claude.times(), world.bills.0.lock().unwrap().len()), (0, 0));
}

#[tokio::test]
async fn a_line_that_is_gone_and_another_record_get_no_word() {
    let world = World::new().await;
    let mut app = world.call(&with_rights(Some(RIGHT))).await;
    app.say("line.final", finished(1, LINE)).await;
    app.say("line.gone", json!({"line_id": "them-1"})).await;
    app.job("translate", asked_for(1, LINE)).await;
    assert_eq!(app.stay(A_MOMENT).await, Vec::<Value>::new());
    assert_eq!(world.claude.times(), 0, "it was taken back before the job came");

    world.claude.mood(Mood::Never);
    app.say("line.final", finished(2, LINE)).await;
    app.job("translate", asked_for(2, LINE)).await;
    app.job("translate", asked_for(3, LINE)).await;
    until("both questions", || world.claude.running() == 2).await;
    app.say("line.gone", json!({"line_id": "them-2"})).await;
    until("one question", || world.claude.running() == 1).await;
    app.call = "c_1-b".to_owned();
    app.state("live", "on").await;
    until("no question", || world.claude.running() == 0).await;
    assert_eq!(app.stay(A_MOMENT).await, Vec::<Value>::new());
}

#[tokio::test]
async fn when_the_persons_file_or_the_ticket_is_gone_nobody_waits_for_a_model() {
    let world = World::new().await;
    world.claude.mood(Mood::Never);
    let mut app = world.call(&with_file(1, with_rights(Some(RIGHT)))).await;
    app.say("names", json!({"names": [{"id": "n-1", "kind": "person", "forms": ["کامران"]}]})).await;
    let said = "کامران نے 40 پیس مانگے ہیں";
    app.job("translate", asked_for(1, said)).await;
    until("the question", || world.claude.running() == 1).await;
    world.relay.calls.take_file("c-1", 1);
    assert_eq!(app.next().await, not_here(1));
    until("no question", || world.claude.running() == 0).await;
    let took = world.bills.0.lock().unwrap()[0].total_ms;
    assert!(took < 2_900, "it ended with the file, and not with its own time: {took}");
    // The names of the call may have come from that file: the next question has none.
    world.claude.mood(Mood::Well);
    app.job("translate", asked_for(2, said)).await;
    assert_eq!(app.next().await["of"], "translation");
    let has_names = |body: &Value| body["messages"].to_string().contains("<names>");
    let asked: Vec<bool> = world.claude.asked().iter().map(has_names).collect();
    assert_eq!(asked, [true, false]);

    // A ticket that ends two seconds from now, and 30 s are added for clocks that differ.
    let world = World::new().await;
    world.claude.mood(Mood::Never);
    let now = unix_now();
    let mut app = world.call(&CallClaims { iat: now - 600, exp: now - 28, ..with_rights(Some(RIGHT)) }).await;
    app.job("translate", asked_for(1, LINE)).await;
    let seen = app.until_close().await;
    assert_eq!((seen.len(), &seen[0]["code"]), (1, &json!(4401)), "{seen:?}");
    until("its bill", || world.bills.0.lock().unwrap().len() == 1).await;
    let took = world.bills.0.lock().unwrap()[0].total_ms;
    assert!(took < 2_900, "it ended with the ticket, and not with its own time: {took}");
}

#[tokio::test]
async fn an_app_that_comes_back_asks_again_and_nobody_is_asked_twice() {
    let world = World::new().await;
    let claims = with_rights(Some(RIGHT));
    let mut app = world.call(&claims).await;
    world.claude.takes(100);
    app.job("translate", asked_for(1, LINE)).await;
    until("the question", || world.claude.times() == 1).await;
    drop(app);
    sleep(Duration::from_millis(1_100)).await; // one connection a second
    let mut app = world.call(&claims).await;
    app.job("translate", asked_for(1, LINE)).await;
    assert_eq!(app.next().await, translated(1, LINE, TEXT));
    assert_eq!((world.claude.times(), world.bills.0.lock().unwrap().len()), (1, 1));
}

/// D-36, point 4: whoever translates gets the line, the lines before it and the names in them. Every other thing the relay
/// knows of a call has a word in it here that stands nowhere else, and none of them is in one of 200 questions.
#[tokio::test]
async fn nothing_but_the_line_the_lines_before_it_and_their_names_is_in_200_questions() {
    let world = World::new().await;
    let claims = CallClaims {
        sub: "MARKPERSON".into(),
        ws: "MARKSPACE".into(),
        dev: "MARKDEVICE".into(),
        file_id: Some("MARKFILE".into()),
        file_v: Some(1),
        ..ticket("user-1", "ws-1", "c-1")
    };
    let mut app = world.call(&claims).await;
    let sides = json!({"me": {"lang": "ur", "name": "MARKME"}, "them": {"lang": "ur", "name": "MARKTHEM", "email": "MARKMAIL@example.test"}});
    app.say("call.state", json!({"contract": "1.3.0", "state": "live", "captions": "on", "checks": "on", "file_id": "MARKFILE", "title": "MARKTITLE",
                                 "brief": "MARKBRIEF", "pack": {"id": "MARKPACK", "rules": ["MARKRULE"]}, "sides": sides})).await;
    let names = json!([{"id": "n-1", "kind": "person", "forms": ["Kamran", "کامران"]}, {"id": "n-2", "kind": "person", "forms": ["MARKNAME", "مارکنیم"]},
                       {"id": "n-3", "kind": "company", "forms": ["MARKFIRM"]}]);
    app.say("names", json!({"names": names})).await;
    for n in 1..=200_u64 {
        let text = format!("کامران نے {n} پیس مانگے ہیں");
        let mut line = finished(n, &text);
        line["line"]["facts"] = json!([{"id": format!("them-{n}/f1"), "kind": "amount", "value": "MARKFACT", "state": "clear", "topic": "MARKTOPIC"}]);
        line["line"]["shown"]["note"] = json!("MARKNOTE");
        app.say("line.final", line).await;
        let mut job = asked_for(n, &text);
        job["brief"] = json!("MARKBRIEF");
        job["facts"] = json!(["MARKFACT"]);
        (job["again"], job["keep"]) = if n % 4 == 0 { (json!(true), json!([n.to_string()])) } else { (json!(false), json!([])) };
        app.job("translate", job).await;
        loop {
            let message = app.next().await;
            if message["of"] == "translation" {
                assert_eq!(message["line_id"], format!("them-{n}"));
                break;
            }
            assert_ne!(message["type"], "not_here", "line {n}");
        }
    }
    let asked = world.claude.asked();
    assert_eq!(asked.len(), 200);
    for (n, body) in asked.iter().enumerate() {
        let body = body.to_string();
        assert!(!body.contains("MARK") && !body.contains("مارکنیم") && !body.contains("c-1") && !body.contains("c_1"), "question {n}: {body}");
        assert!(body.contains("Kamran = کامران"), "the name that is said goes along: {body}");
        assert!(body.contains(&format!("کامران نے {} پیس", n + 1)) && !body.contains("them-"), "{body}");
        // Four lines before it, and no fifth.
        let before = body.matches("پیس مانگے ہیں").count() - 1;
        assert_eq!(before, n.min(4), "question {n}");
    }
    let bills = world.bills.0.lock().unwrap();
    assert!(bills.iter().all(|bill| !format!("{bill:?}").contains("MARK")));
}

#[tokio::test]
async fn the_server_gives_the_key_and_the_switch_and_hears_what_the_lines_cost() {
    let world = World::new().await;
    let (keys, rows) = (Server::at(Method::GET, ENGINE_KEYS_PATH), Server::at(Method::GET, ENGINE_ROWS_PATH));
    keys.says(Says::Answer(json!({"keys": {"anthropic": {"key": KEY}}})));
    rows.says(Says::Answer(switches()));
    world.translator.take_key(None);
    world.translator.take_rows(&serde_json::from_value(json!({"engines": {}, "companies": {}, "asks": {}})).expect("rows"));
    let mut app = world.call(&with_rights(Some(RIGHT))).await;
    app.job("translate", asked_for(1, LINE)).await;
    assert_eq!(app.next().await, not_here(1), "nobody has switched it on yet");

    world.relay.calls.fetch_engine_keys(keys.start().await);
    world.relay.calls.fetch_engine_rows(rows.start().await);
    keys.is_asked(1).await;
    rows.is_asked(1).await;
    let mut n = 1;
    let answer = loop {
        n += 1;
        app.job("translate", asked_for(n, LINE)).await;
        let answer = app.next().await;
        if answer["type"] == "result" || n > 50 {
            break answer;
        }
        sleep(Duration::from_millis(20)).await;
    };
    assert_eq!(answer, translated(n, LINE, TEXT));

    let numbers = Server::at(Method::POST, NUMBERS_PATH);
    numbers.says(Says::Answer(json!({"counted": true})));
    world.relay.calls.send_numbers(numbers.start().await);
    app.state("ended", "on").await;
    numbers.is_asked(1).await;
    let told = numbers.questions();
    let row = &told[0]["rows"][0];
    assert_eq!((&row["language"], &row["engine"], &row["job"]), (&json!("ur"), &json!(FIRST), &json!("translation")), "{told:?}");
    assert_eq!((&row["tries"], &row["cost_micro_usd"]), (&json!(1), &json!(cost(FIRST))), "{told:?}");
}

// ---- words that an ear is not sure of, and a word that nobody heard

/// A line in each language, two words of it that an ear is not sure of, and the word before which one was not heard. All invented.
const UNSURE: [(&str, &str, [&str; 2], &str); 3] = [
    ("en", "we can't deliver fifteen units before Friday", ["can't", "fifteen"], "before"),
    ("ur", "ہم جمعہ سے پہلے پندرہ یونٹ نہیں بھیج سکتے", ["پندرہ", "نہیں"], "بھیج"),
    ("ar", "ما نقدر نسلم خمسطعش قطعة قبل الجمعة", ["ما", "خمسطعش"], "قبل"),
];

/// The words of the three lines in the language they are translated into here.
const OTHER: [(&str, &str); 23] = [
    ("we", "ہم"), ("can't", "نہیں"), ("deliver", "بھیجنا"), ("fifteen", "پندرہ"), ("units", "یونٹ"), ("before", "پہلے"), ("Friday", "جمعہ"),
    ("ہم", "we"), ("جمعہ", "Friday"), ("سے", "from"), ("پہلے", "before"), ("پندرہ", "fifteen"), ("یونٹ", "units"), ("نہیں", "not"), ("بھیج", "send"), ("سکتے", "can"),
    ("ما", "not"), ("نقدر", "can"), ("نسلم", "deliver"), ("خمسطعش", "fifteen"), ("قطعة", "pieces"), ("قبل", "before"), ("الجمعة", "Friday"),
];

fn other(word: &str) -> &str {
    OTHER.iter().find(|(from, _)| *from == word).map_or(word, |(_, to)| to)
}

/// What a model that keeps every mark answers to a line with marks: the line word by word in the other language, each sign where it
/// was. No sentence a person would say, but a "not" is a "not" in it and a number is a number.
fn word_by_word(marked: &str) -> String {
    let word = |token: &str| {
        let bare = token.trim_start_matches('⟦').trim_end_matches('⟧');
        token.replace(bare, other(bare))
    };
    marked.split_whitespace().map(word).collect::<Vec<_>>().join(" ")
}

/// Where a word stands in a text, as the app says it: in UTF-16 units.
fn place(text: &str, word: &str) -> [usize; 2] {
    let byte = text.find(word).expect("the word is in the line");
    let from = text[..byte].encode_utf16().count();
    [from, from + word.encode_utf16().count()]
}

fn words_at(text: &str, places: &[[usize; 2]]) -> Vec<String> {
    let units: Vec<u16> = text.encode_utf16().collect();
    places.iter().map(|[from, to]| String::from_utf16(&units[*from..*to]).expect("whole characters")).collect()
}

fn unsure_job(n: u32, (from, line, words, hole): (&str, &str, [&str; 2], &str)) -> Translate {
    let to = if from == "en" { "ur" } else { "en" };
    let unsure = words.iter().map(|word| place(line, word)).collect();
    Translate { from: Some(from.to_owned()), to: to.to_owned(), unsure, missing: vec![place(line, hole)[0]], ..job(n, line) }
}

/// A relay whose relay.toml says that a model is shown these words.
fn shows_marks() -> RelayConfig {
    let mut config = RelayConfig::built_in();
    config.translate.unsure = true;
    config
}

fn question(body: &Value) -> &str {
    body["messages"][0]["content"][0]["text"].as_str().expect("a text")
}

#[tokio::test]
async fn the_model_is_shown_the_unsure_words_and_they_stay_unsure_in_the_translation() {
    let claude = Claude::start().await;
    let mut call = Call::with(&claude, Money::of(1_000), shows_marks());
    for (n, row) in (1..).zip(UNSURE) {
        let (from, line, words, hole) = row;
        call.ask(unsure_job(n, row));
        let done = call.next().await;
        let text = done.answer.clone().expect("a translation");

        let body = claude.asked().pop().expect("a question");
        assert!(question(&body).contains(UNSURE_RULE), "{from}: the model is told what the marks are");
        let asked = line_of(&body).to_owned();
        for word in words {
            assert!(asked.contains(&format!("⟦{word}⟧")), "{from}: {asked}");
        }
        assert!(asked.contains(&format!("⟦…⟧ {hole}")), "{from}: {asked}");
        assert_eq!(asked.replace(['⟦', '⟧', '…'], "").split_whitespace().collect::<Vec<_>>(), line.split_whitespace().collect::<Vec<_>>(), "{from}: nothing else changed");

        // This model says every mark again. Code reads where they stand, and no person ever reads a sign.
        assert!(!text.contains(['⟦', '⟧']), "{from}: {text}");
        assert!(!done.all_unsure, "{from}");
        assert_eq!(words_at(&text, &done.unsure.words), words.map(other), "{from}: the unsure words are still the unsure ones");
        let holes: Vec<[usize; 2]> = done.unsure.holes.iter().map(|at| [*at, at + 1]).collect();
        assert_eq!(words_at(&text, &holes), ["…"], "{from}: the hole is shown and nothing stands in it");
        assert_eq!(text.replace('…', "").split_whitespace().collect::<Vec<_>>(), line.split_whitespace().map(other).collect::<Vec<_>>(), "{from}: {text}");
    }
    assert_eq!(claude.times(), UNSURE.len());
}

#[tokio::test]
async fn a_model_that_moves_a_mark_away_from_the_not_makes_all_of_it_unsure() {
    // The pretend model answers word by word, so a mark at "deliver" comes back at its word. Here the app says that "can't" is the
    // unsure word, and the model is one that answers the line as if "deliver" had been it: the mark count is right, the word is not.
    let claude = Claude::start().await;
    let mut call = Call::with(&claude, Money::of(1_000), shows_marks());
    let (_, line, ..) = UNSURE[0];
    claude.mood(Mood::Moves);
    call.ask(Translate { unsure: vec![place(line, "can't")], missing: Vec::new(), ..unsure_job(1, UNSURE[0]) });
    let done = call.next().await;
    let text = done.answer.clone().expect("a translation");
    assert!(question(&claude.asked()[0]).contains("⟦can't⟧"));
    assert!(text.contains(other("can't")) && text.contains(other("deliver")) && !text.contains(['⟦', '⟧']), "{text}");
    assert!(done.all_unsure && done.unsure.is_empty(), "the doubt about the not is not lost: all of it is unsure");
}

#[tokio::test]
async fn a_model_that_loses_the_marks_makes_no_word_sure() {
    let claude = Claude::start().await;
    claude.mood(Mood::Smooth);
    let mut call = Call::with(&claude, Money::of(1_000), shows_marks());
    for (n, row) in (1..).zip(UNSURE) {
        let (from, line, ..) = row;
        call.ask(unsure_job(n, row));
        let done = call.next().await;
        let text = done.answer.clone().expect("a translation");
        assert!(done.all_unsure, "{from}: nobody knows where the unsure words are, so all of it is unsure");
        assert!(done.unsure.is_empty(), "{from}: and no place says anything else");
        assert!(!text.contains(['⟦', '⟧']) && line.split_whitespace().all(|word| text.contains(other(word))), "{from}: {text}");
    }
}

#[tokio::test]
async fn without_the_switch_no_mark_leaves_and_all_of_such_a_translation_is_unsure() {
    let claude = Claude::start().await;
    let mut call = Call::new(&claude);
    let marked = unsure_job(1, UNSURE[1]);
    let plain = Translate { line_id: "them-2".to_owned(), unsure: Vec::new(), missing: Vec::new(), ..marked.clone() };
    call.ask(marked);
    let with = call.next().await;
    call.ask(plain.clone());
    let without = call.next().await;
    let asked = claude.asked();
    assert_eq!(asked[0], asked[1], "the line with unsure words is asked as any other, to the letter");
    assert!(!asked[0].to_string().contains('⟦') && !question(&asked[0]).contains(UNSURE_RULE));
    assert_eq!(with.answer, without.answer);
    assert!(with.all_unsure && with.unsure.is_empty(), "nobody was shown the words: all of it is unsure");
    assert!(!without.all_unsure && without.unsure.is_empty(), "a line without such words is as before");

    // And with the switch a line without such words is asked and answered as before, to the letter.
    let mut shows = Call::with(&claude, Money::of(1_000), shows_marks());
    shows.ask(plain);
    let same = shows.next().await;
    assert_eq!(claude.asked()[2], asked[1]);
    assert_eq!((same.answer, same.all_unsure, same.unsure.is_empty()), (without.answer, false, true));
}

#[tokio::test]
async fn signs_in_an_answer_say_nothing_when_no_mark_was_set_in_the_question() {
    // A line that holds our signs itself, which no ear writes. The switch is off, so no mark was set in the question: a mark in the
    // answer is no place then, though there are as many as the line has unsure words.
    let claude = Claude::start().await;
    let mut call = Call::new(&claude);
    let line = "⟦fifteen⟧ units";
    let asked = Translate { from: Some("en".to_owned()), to: "ur".to_owned(), unsure: vec![place(line, "units")], missing: Vec::new(), ..job(1, line) };
    call.ask(asked.clone());
    let done = call.next().await;
    assert!(done.all_unsure && done.unsure.is_empty(), "nobody was shown a mark");
    assert!(!done.answer.clone().expect("a translation").contains(['⟦', '⟧']), "and no sign is shown to a person");
    // The app asks again after a break: the kept answer is read in the same way.
    call.ask(asked.clone());
    let again = call.next().await;
    assert_eq!(claude.times(), 1);
    assert!(again.all_unsure && again.unsure.is_empty());

    // With the switch, places that set no mark are the same: here the hole lies inside the word.
    let mut shows = Call::with(&claude, Money::of(1_000), shows_marks());
    let inside = place(line, "units")[0] + 2;
    shows.ask(Translate { line_id: "them-9".to_owned(), missing: vec![inside], ..asked });
    let done = shows.next().await;
    assert!(done.all_unsure && done.unsure.is_empty());
}

#[tokio::test]
async fn a_kept_translation_says_its_unsure_words_again_and_other_words_are_another_question() {
    let claude = Claude::start().await;
    let mut call = Call::with(&claude, Money::of(1_000), shows_marks());
    let job = unsure_job(1, UNSURE[0]);
    call.ask(job.clone());
    let first = call.next().await;
    // The app lost its connection and asks again: nobody is asked, and the same words are unsure.
    call.ask(job.clone());
    let second = call.next().await;
    assert_eq!(claude.times(), 1);
    assert_eq!((&second.answer, &second.unsure, second.all_unsure), (&first.answer, &first.unsure, false));
    assert_eq!(first.unsure.words.len(), 2);

    // The same line with one unsure word less is another question.
    let fewer = Translate { unsure: vec![job.unsure[0]], missing: Vec::new(), ..job.clone() };
    call.ask(fewer);
    let third = call.next().await;
    assert_eq!(claude.times(), 2);
    assert_eq!(words_at(third.answer.as_deref().unwrap(), &third.unsure.words), [other("can't")]);
    assert!(third.unsure.holes.is_empty() && !third.all_unsure);
}

#[tokio::test]
async fn places_that_do_not_fit_the_line_and_a_ready_answer_leave_all_of_it_unsure() {
    let claude = Claude::start().await;
    let mut call = Call::with(&claude, Money::of(1_000), shows_marks());
    let (_, line, ..) = UNSURE[0];
    let far = Translate { unsure: vec![[3, 4_000]], ..unsure_job(1, UNSURE[0]) };
    let many = Translate { unsure: Vec::new(), missing: (0..=MOST_MARKS).collect(), ..unsure_job(2, UNSURE[0]) };
    for job in [far, many] {
        call.ask(job);
        let done = call.next().await;
        assert!(done.all_unsure && done.unsure.is_empty());
        assert_eq!(line_of(&claude.asked().pop().unwrap()), line, "no mark is set by a place that nobody understands");
    }
    // A line that is only a "yes" has its translation here. Nobody was shown that the word is unsure, so it stays unsure.
    let yes = Translate { from: Some("en".to_owned()), to: "ur".to_owned(), unsure: vec![[0, 4]], ..job(3, "Okay.") };
    call.ask(yes);
    let done = call.next().await;
    assert!(done.answer.is_ok() && done.by.is_none() && done.all_unsure);
    assert_eq!(claude.times(), 2);
}
