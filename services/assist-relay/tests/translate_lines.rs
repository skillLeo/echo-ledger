//! One line of a call and its translation, against a pretend Claude on 127.0.0.1: what it is asked, what comes back in time,
//! what is no translation, and what every line costs. The key is a made-up word, and every sentence is invented.

use std::fmt::Write as _;
use std::sync::atomic::{AtomicU64, AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};
use std::time::Duration;

use assist_relay::budget::cost_micros;
use assist_relay::checks::look::{FAULTS_IN_A_ROW, PAUSE};
use assist_relay::checks::used::{CostLine, Costs, WhyNot};
use assist_relay::config::{RelayConfig, Secret, Shared};
use assist_relay::hearing::money::Money;
use assist_relay::hearing::translate::{
    AT_ONCE, Done, IN_TIME, MOST_OPEN, TranslateConfig, Translations, Translator, Used,
};
use assist_relay::provider::Usage;
use axum::body::Bytes;
use axum::extract::State as Of;
use axum::http::{HeaderMap, StatusCode};
use axum::response::{IntoResponse, Response};
use madad_core::names::NameIn;
use madad_record::output::Translate;
use serde_json::{Value, json};
use tokio::time::{Instant, sleep, timeout};

const KEY: &str = "made-up-key-of-the-translations";
const FIRST: &str = "claude-haiku-5-5";
const AGAIN: &str = "claude-sonnet-5-6";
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
        || !(body["model"] == FIRST || (body["model"] == AGAIN && thinking.is_null()))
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
    let text = if line_of(&body) == LINE { TEXT.to_owned() } else { format!("In English: {}", line_of(&body)) };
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

/// The server's switches: both models, with room and money.
fn switches() -> Value {
    json!({"engines": {}, "companies": {"anthropic": {"at_once": null, "a_minute": null, "a_day": null, "wait_seconds": 0}},
           "asks": {"translation": {"models": [FIRST, AGAIN], "timeout_ms": 3_000, "most_asks": 1_000, "most_cents": 1_000}}})
}

fn job(n: u32, text: &str) -> Translate {
    let line_id = format!("them-{n}");
    Translate { line_id, text: text.to_owned(), from: Some("ur".to_owned()), to: "en".to_owned(), keep: Vec::new(), again: false }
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
    assert_eq!(fields, ["max_tokens", "messages", "model", "output_config", "system", "thinking"]);
    assert_eq!((&body["model"], &body["output_config"]), (&json!(FIRST), &json!({"effort": "low"})));
    assert_eq!(body["thinking"], json!({"type": "disabled"}), "it answers at once");
    assert_eq!(body["messages"], json!([{"role": "user", "content": [{"type": "text", "text": format!("<line>\n{LINE}\n</line>")}]}]));
    let instruction = body["system"][0]["text"].as_str().unwrap();
    assert!(instruction.starts_with("Translate one line of a live business call from Urdu to English."), "{instruction}");
    let most = body["max_tokens"].as_u64().unwrap();
    assert!((200..600).contains(&most), "room for twice the line, and not for a story: {most}");

    let bills = call.bills();
    let [bill] = bills.as_slice() else { panic!("one line, one bill: {bills:?}") };
    assert_eq!((bill.call.as_str(), bill.kind, bill.model, bill.how), ("c-1", "translation", FIRST, "measured"));
    assert_eq!((bill.input, bill.output, bill.micro_usd), (310, 25, cost(FIRST)));
    assert!(bill.micro_usd > 0 && bill.first_ms.is_some_and(|first| first <= bill.total_ms), "{bill:?}");
    assert_eq!(call.has_paid_its_bills(), cost(FIRST), "what it did not cost came back");
}

#[tokio::test]
async fn the_second_try_goes_to_the_other_model_with_the_words_that_must_stay() {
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
        ("only the other model", WhyNot::Off, 50, Box::new(translation("models", json!([AGAIN])))),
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

    // The highest price of a line of the other model is more than a cent: a second one does not fit into two cents while the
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
    assert_eq!((built_in.translate.first.model.as_str(), built_in.translate.first.thinking), (FIRST, false));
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
