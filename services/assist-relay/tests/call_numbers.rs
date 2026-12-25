//! What the server gets to know of a call: how many, how fast, how often right and how much money, for each language, engine
//! and job (PROTOCOL.md, "What the server is told"). It is all that was spent, and each part counts once.

mod stage;

use std::collections::{BTreeSet, VecDeque};
use std::future::ready;
use std::sync::{Arc, Mutex};
use std::time::Duration;

use assist_relay::config::Secret;
use assist_relay::hearing::numbers::{NUMBERS_PATH, Takes};
use assist_relay::internal::{
    InternalApi, InternalError, SIGNATURE_HEADER, TIMESTAMP_HEADER, verify,
};
use assist_relay::time::unix_now;
use axum::body::Bytes;
use axum::http::{HeaderMap, StatusCode};
use madad_engines::{EngineError, registry};
use serde_json::{Value, json};
use tokio::time::sleep;

use stage::{AGAIN, App, CALL, EAR2, Relay, fails, relay, says};

const FOUR: &str = "We can deliver 4000 pieces in March.";
const EIGHT: &str = "We can deliver 8000 pieces in March.";
const ARABIC: &str = "سندفع 4000 درهم في مارس.";
const SECRET: &str = "an-invented-secret-of-the-tests";

/// Everything a row may have (docs/MADAD_API.md, `calls/numbers`): the server refuses a part with any other name in it.
const COUNTS: [&str; 17] = [
    "asked",
    "right",
    "wrong",
    "tries",
    "no_timeout",
    "no_rate_limited",
    "no_auth",
    "no_refused",
    "no_network",
    "no_bad_answer",
    "no_cannot_tell",
    "no_other",
    "within_1200",
    "within_2500",
    "within_6000",
    "sound_ms",
    "cost_micro_usd",
];

/// The server: what it was sent, and what it says to each part, one after the other. Then always yes.
#[derive(Default)]
struct Server {
    parts: Mutex<Vec<Value>>,
    says: Mutex<VecDeque<Result<(), InternalError>>>,
}

impl Takes for Server {
    fn take(&self, body: Vec<u8>) -> impl Future<Output = Result<(), InternalError>> + Send {
        let part = serde_json::from_slice(&body).unwrap();
        self.parts.lock().unwrap().push(part);
        ready(self.says.lock().unwrap().pop_front().unwrap_or(Ok(())))
    }
}

impl Server {
    fn that_says(says: &[Result<(), InternalError>]) -> Self {
        Server {
            says: Mutex::new(says.iter().copied().collect()),
            ..Server::default()
        }
    }

    async fn asks(&self, relay: &Relay) {
        relay.calls.send_numbers_to(self).await;
    }

    fn parts(&self) -> Vec<Value> {
        self.parts.lock().unwrap().clone()
    }
}

fn rows(parts: &[Value]) -> Vec<Value> {
    let rows = parts.iter().filter_map(|part| part["rows"].as_array());
    rows.flatten().cloned().collect()
}

fn count(row: &Value, name: &str) -> u64 {
    row[name].as_u64().unwrap()
}

fn all(parts: &[Value], name: &str) -> u64 {
    rows(parts).iter().map(|row| count(row, name)).sum()
}

/// All rows of this engine and job together.
fn of(parts: &[Value], engine: &str, job: &str, name: &str) -> u64 {
    let rows = rows(parts);
    let own = |row: &&Value| row["engine"] == engine && row["job"] == job;
    rows.iter().filter(own).map(|row| count(row, name)).sum()
}

/// What everything cost that left the relay, at the list prices. The judge that pretends says 1,000 for a question.
fn spent(relay: &Relay) -> u64 {
    let clips = relay.stage.asked();
    let clips = clips.iter().map(|asked| {
        let info = registry::info(asked.engine).unwrap();
        info.price.sound_cost(asked.clip_ms, asked.names.len())
    });
    clips.sum::<u64>() + relay.stage.judged().len() as u64 * 1_000
}

/// The app says that the recording has ended, and the relay lets go of the call.
async fn end(app: &mut App) {
    let state = json!({"type": "call.state", "call": app.record, "at_ms": app.at_ms(), "data": {"state": "ended", "checks": "on"}});
    app.send(&state).await;
    sleep(Duration::from_secs(1)).await;
}

/// What the server checks before it counts anything.
fn is_taken(part: &Value) {
    let names = |value: &Value| -> BTreeSet<String> {
        value.as_object().unwrap().keys().cloned().collect()
    };
    let wanted = |names: &[&str]| -> BTreeSet<String> {
        names.iter().map(|name| (*name).to_owned()).collect()
    };
    assert_eq!(names(part), wanted(&["call", "part", "rows"]));
    assert!((1..=100_000).contains(&part["part"].as_u64().unwrap()));
    assert!((1..=100).contains(&part["rows"].as_array().unwrap().len()));
    for row in part["rows"].as_array().unwrap() {
        let known = [&["language", "engine", "job"][..], &COUNTS].concat();
        assert_eq!(names(row), wanted(&known));
        assert!(
            count(row, "asked") >= count(row, "right") + count(row, "wrong"),
            "{row}"
        );
        let none: u64 = COUNTS
            .iter()
            .filter(|name| name.starts_with("no_"))
            .map(|name| count(row, name))
            .sum();
        assert!(
            count(row, "within_1200") <= count(row, "within_2500"),
            "{row}"
        );
        assert!(
            count(row, "within_2500") <= count(row, "within_6000"),
            "{row}"
        );
        assert!(
            count(row, "within_6000") + none <= count(row, "tries"),
            "{row}"
        );
    }
}

// ---- What it is told ----

#[tokio::test(start_paused = true)]
async fn everything_that_left_is_in_the_numbers_and_so_is_who_was_right() {
    let relay = relay();
    relay.stage.does("mai-2.5", says(300, EIGHT));
    relay.stage.does("gpt-transcribe", says(1_300, EIGHT));
    let mut app = App::new(&relay, AGAIN).await;
    app.line(FOUR, "en", "").await;
    app.pass(8_000).await;
    assert_eq!(app.states().last().unwrap().1, "clear");
    let server = Server::default();
    server.asks(&relay).await;
    end(&mut app).await;
    server.asks(&relay).await;
    server.asks(&relay).await;

    let parts = server.parts();
    assert!(
        (1..=2).contains(&parts.len()),
        "a part that is taken goes once"
    );
    parts.iter().for_each(is_taken);
    assert!(parts.iter().all(|part| part["call"] == CALL));
    assert!(rows(&parts).iter().all(|row| row["language"] == "en"));

    // The live engine heard 4,000, everybody else 8,000.
    let told = |engine, job| ["right", "wrong"].map(|name| of(&parts, engine, job, name));
    assert_eq!(told("soniox-rt-v6", "ear1"), [0, 1]);
    assert_eq!(told("mai-2.5", "ear2"), [1, 0]);
    assert_eq!(told("gpt-transcribe", "again"), [1, 0]);
    let asked = |engine, job| of(&parts, engine, job, "asked");
    assert!(asked("mai-2.5", "ear2") >= 1);
    assert_eq!(
        asked("soniox-rt-v6", "ear1"),
        asked("mai-2.5", "ear2"),
        "both heard the same line"
    );
    let speed =
        ["within_1200", "within_2500"].map(|name| of(&parts, "gpt-transcribe", "again", name));
    assert_eq!(speed, [0, 1]);

    let left = relay.stage.asked();
    assert_eq!(all(&parts, "tries"), left.len() as u64);
    let sound: u64 = left.iter().map(|asked| asked.clip_ms).sum();
    assert_eq!(all(&parts, "sound_ms"), sound);
    assert!(spent(&relay) > 0);
    assert_eq!(all(&parts, "cost_micro_usd"), spent(&relay));
}

#[tokio::test(start_paused = true)]
async fn a_judge_and_what_ends_in_a_question_are_counted_too() {
    let relay = relay();
    relay.stage.does("mai-2.5", says(300, EIGHT));
    let other = "We can deliver 80 pieces in March.";
    relay.stage.does("gpt-transcribe", says(300, other));
    relay.stage.judge_says(200, stage::Says::CannotTell);
    let mut app = App::new(&relay, AGAIN).await;
    app.line(FOUR, "en", "").await;
    app.pass(10_000).await;
    end(&mut app).await;
    let server = Server::default();
    server.asks(&relay).await;
    let parts = server.parts();
    parts.iter().for_each(is_taken);
    let judged = relay.stage.judged().len() as u64;
    assert!(judged > 0);
    let judge = "gemini-3.8-flash";
    assert_eq!(of(&parts, judge, "judge", "tries"), judged);
    assert_eq!(of(&parts, judge, "judge", "no_cannot_tell"), judged);
    assert_eq!(
        all(&parts, "right") + all(&parts, "wrong"),
        0,
        "nobody can tell"
    );
    assert_eq!(all(&parts, "cost_micro_usd"), spent(&relay));
}

#[tokio::test(start_paused = true)]
async fn each_language_has_its_own_rows() {
    let relay = relay();
    relay
        .stage
        .does_first("mai-2.5", &[says(300, FOUR), says(300, ARABIC)]);
    let mut app = App::new(&relay, EAR2).await;
    app.line(FOUR, "en", "").await;
    app.pass(2_000).await;
    app.line(ARABIC, "ar-AE", "").await;
    app.pass(2_000).await;
    end(&mut app).await;
    let server = Server::default();
    server.asks(&relay).await;
    let rows = rows(&server.parts());
    let tries: BTreeSet<(&str, u64)> = rows
        .iter()
        .filter(|row| row["job"] == "ear2")
        .map(|row| (row["language"].as_str().unwrap(), count(row, "tries")))
        .collect();
    assert_eq!(tries, BTreeSet::from([("ar-AE", 1), ("en", 1)]));
}

#[tokio::test(start_paused = true)]
async fn why_there_was_no_answer_is_counted_by_its_name() {
    let busy = EngineError::RateLimited { retry_after: None };
    for (error, name) in [
        (EngineError::Timeout, "no_timeout"),
        (busy, "no_rate_limited"),
        (EngineError::Auth, "no_auth"),
        (EngineError::Refused(500), "no_refused"),
        (EngineError::Network, "no_network"),
        (EngineError::BadAnswer, "no_bad_answer"),
        (EngineError::TooShort, "no_other"),
    ] {
        let relay = relay();
        relay.stage.does("mai-2.5", fails(100, error));
        relay.stage.does("gpt-transcribe", says(300, FOUR));
        let mut app = App::new(&relay, EAR2).await;
        app.line(FOUR, "en", "").await;
        app.pass(3_000).await;
        end(&mut app).await;
        let server = Server::default();
        server.asks(&relay).await;
        let parts = server.parts();
        parts.iter().for_each(is_taken);
        let mai = |count| of(&parts, "mai-2.5", "ear2", count);
        assert_eq!(
            (mai("tries"), mai(name), mai("within_6000")),
            (1, 1, 0),
            "{name}"
        );
        assert_eq!(mai("asked"), 0, "{name}: who heard nothing is not asked");
        assert_eq!(
            of(&parts, "gpt-transcribe", "ear2", "within_1200"),
            1,
            "{name}"
        );
    }
}

/// The call ends while an engine has the sound: nobody will ever say what that cost, so it counts at its highest price.
#[tokio::test(start_paused = true)]
async fn a_question_nobody_waited_for_is_counted_with_its_price() {
    let relay = relay();
    relay.stage.does("mai-2.5", says(5_000, FOUR));
    let mut app = App::new(&relay, EAR2).await;
    app.line(FOUR, "en", "").await;
    app.pass(300).await;
    assert_eq!(relay.stage.asked().len(), 1);
    end(&mut app).await;
    let server = Server::default();
    server.asks(&relay).await;
    let parts = server.parts();
    parts.iter().for_each(is_taken);
    let mai = |count| of(&parts, "mai-2.5", "ear2", count);
    assert_eq!((mai("tries"), mai("no_other")), (1, 1));
    assert_eq!(mai("cost_micro_usd"), spent(&relay));
}

// ---- Each part counts once ----

#[tokio::test(start_paused = true)]
async fn a_part_that_did_not_get_through_comes_again_as_it_was() {
    let relay = relay();
    relay.stage.does("mai-2.5", says(300, FOUR));
    let away = [Err(InternalError::Network), Err(InternalError::Status(503))];
    let server = Server::that_says(&away);
    let mut app = App::new(&relay, EAR2).await;
    app.line(FOUR, "en", "").await;
    app.pass(2_000).await;
    server.asks(&relay).await;
    app.line(FOUR, "en", "").await;
    app.pass(2_000).await;
    server.asks(&relay).await;
    end(&mut app).await;
    for _ in 0..4 {
        server.asks(&relay).await;
    }
    let parts = server.parts();
    assert_eq!(
        parts.len(),
        4,
        "three times the first, once the rest: {parts:?}"
    );
    assert!(parts[0] == parts[1] && parts[1] == parts[2]);
    assert!(parts[3]["part"].as_u64() > parts[2]["part"].as_u64());
    assert_eq!(all(&parts[2..], "cost_micro_usd"), spent(&relay));
}

#[tokio::test(start_paused = true)]
async fn a_part_the_server_never_takes_is_not_sent_for_ever() {
    // Of a call that is gone there, no part comes again. One it cannot read comes once more, as nothing but its money.
    for (status, comes) in [(404, 1), (422, 2)] {
        let relay = relay();
        relay.stage.does("mai-2.5", says(300, FOUR));
        let server = Server::that_says(&vec![Err(InternalError::Status(status)); comes]);
        let mut app = App::new(&relay, EAR2).await;
        app.line(FOUR, "en", "").await;
        app.pass(2_000).await;
        for _ in 0..4 {
            server.asks(&relay).await;
        }
        let parts = server.parts();
        assert_eq!(parts.len(), comes, "{status}");
        if let [first, money] = &parts[..] {
            let row = &money["rows"][0];
            assert_eq!(
                [&row["language"], &row["within_6000"]],
                [&json!("other"), &json!(0)]
            );
            assert_eq!(row["cost_micro_usd"], first["rows"][0]["cost_micro_usd"]);
        }
        app.line(FOUR, "en", "").await;
        app.pass(2_000).await;
        server.asks(&relay).await;
        let parts = server.parts();
        assert_eq!(parts.len(), comes + 1, "{status}");
        let numbers = parts.iter().map(|part| part["part"].as_u64());
        assert!(numbers.is_sorted_by(|one, next| one < next), "{status}");
    }
}

// ---- When ----

/// The server itself, behind a real connection: it reads only what is signed.
async fn listens(parts: Arc<Mutex<Vec<Value>>>) -> Arc<InternalApi> {
    let answer = move |headers: HeaderMap, body: Bytes| async move {
        let header = |name: &str| {
            let value = headers.get(name).and_then(|value| value.to_str().ok());
            value.unwrap_or_default()
        };
        let at = header(TIMESTAMP_HEADER).parse().unwrap_or(0);
        let secret = Secret::new(SECRET);
        let signature = header(SIGNATURE_HEADER);
        if !verify(
            &secret,
            at,
            unix_now(),
            "POST",
            NUMBERS_PATH,
            &body,
            signature,
        ) {
            return (StatusCode::UNAUTHORIZED, "");
        }
        parts
            .lock()
            .unwrap()
            .push(serde_json::from_slice(&body).unwrap());
        (StatusCode::OK, r#"{"counted": true}"#)
    };
    let app = axum::Router::new().route(NUMBERS_PATH, axum::routing::post(answer));
    let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
    let addr = listener.local_addr().unwrap();
    tokio::spawn(async move { axum::serve(listener, app).await });
    let server = InternalApi::new(&format!("http://{addr}"), vec![Secret::new(SECRET)]);
    Arc::new(server.unwrap())
}

/// Lets `long` go by on the test's clock, and gives a request that starts then the time it really needs.
async fn after(long: Duration) {
    tokio::time::pause();
    tokio::time::advance(long).await;
    tokio::time::resume();
    sleep(Duration::from_millis(300)).await;
}

/// Waits for something a real connection brings, on the real clock.
async fn until(is_there: impl Fn() -> bool) {
    for _ in 0..100 {
        if is_there() {
            return;
        }
        sleep(Duration::from_millis(50)).await;
    }
    panic!("it did not come within five seconds");
}

/// One line on the test's clock. Then the real one goes on.
async fn heard(relay: &Relay, call: &'static str) -> App {
    let mut app = App::in_call(relay, EAR2, call).await;
    app.line(FOUR, "en", "").await;
    app.pass(2_000).await;
    app
}

#[tokio::test(start_paused = true)]
async fn the_server_hears_every_minute_at_the_end_of_a_call_and_before_the_relay_ends() {
    let relay = relay();
    relay.stage.does("mai-2.5", says(300, FOUR));
    let parts = Arc::<Mutex<Vec<Value>>>::default();
    // The calls it has heard of, in their order.
    let calls = || -> Vec<String> {
        let mut calls = Vec::new();
        for part in parts.lock().unwrap().iter() {
            let call = part["call"].as_str().unwrap().to_owned();
            if !calls.contains(&call) {
                calls.push(call);
            }
        }
        calls
    };
    let _first = heard(&relay, "c-1").await;
    tokio::time::resume();
    relay.calls.send_numbers(listens(Arc::clone(&parts)).await);
    // Its minute begins when it runs for the first time.
    sleep(Duration::from_millis(10)).await;
    after(Duration::from_secs(50)).await;
    assert_eq!(calls(), Vec::<String>::new(), "not with every line");
    after(Duration::from_secs(10)).await;
    until(|| !calls().is_empty()).await;
    assert_eq!(calls(), ["c-1"], "after a minute");

    tokio::time::pause();
    let mut second = heard(&relay, "c-2").await;
    tokio::time::resume();
    end(&mut second).await;
    until(|| calls().len() == 2).await;
    assert_eq!(
        calls(),
        ["c-1", "c-2"],
        "a call that ends does not wait for the minute"
    );

    tokio::time::pause();
    let _third = heard(&relay, "c-3").await;
    tokio::time::resume();
    relay.calls.send_last_numbers().await;
    assert_eq!(calls(), ["c-1", "c-2", "c-3"], "nor does a relay that ends");
    let parts = parts.lock().unwrap();
    parts.iter().for_each(is_taken);
    assert_eq!(all(&parts, "cost_micro_usd"), spent(&relay));
}
