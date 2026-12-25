//! A call that must stop before its ticket ends: somebody was removed, a device was signed out, a plan is over. The server
//! knows, and the relay asks it every 15 seconds. The clock is the test's own; only the request takes the time it needs.

mod common;
mod hearing;

use std::collections::BTreeSet;
use std::time::Duration;

use assist_relay::hearing::{MUST_STOP_PATH, Refused};
use axum::http::Method;
use hearing::*;
use madad_sound::Side;
use serde_json::{Value, json};
use tokio::time::{Instant, sleep};

fn must_stop(calls: &[&str]) -> Says {
    Says::Answer(json!({"stop": calls, "without": []}))
}

/// A relay that asks this server. Nobody has to stop yet.
async fn asking(relay: &Relay) -> Server {
    let server = Server::at(Method::POST, MUST_STOP_PATH);
    server.says(must_stop(&[]));
    relay.calls.ask_who_must_stop(server.start().await);
    server
}

fn over() -> [Value; 2] {
    let close = json!({"type": "close", "code": 4401, "reason": "ticket_refused"});
    [paused("c-1", "stopped"), close]
}

#[tokio::test]
async fn a_call_that_must_stop_is_over_within_20_seconds_and_the_call_beside_it_goes_on() {
    let relay = relay_with(How::Hangs, |_| {});
    let server = asking(&relay).await;
    let claims = ticket("user-1", "ws-1", "c-1");
    let mut app = relay.live(&claims).await;
    let mut other = relay.live(&ticket("user-1", "ws-1", "c-2")).await;
    server.after(SECOND * 15).await;
    app.sounds(Side::Them, 0, 4_000).await;
    app.finish("them-1", 1_000, 3_000).await;
    assert_eq!(
        app.stay(SECOND / 5).await,
        Vec::<Value>::new(),
        "nobody has to stop"
    );
    assert!(relay.held() > 0 && relay.engine.got().len() == 1);

    // The person is removed right after the server was asked.
    server.says(must_stop(&["c-1", "c-77"]));
    let since = Instant::now();
    for _ in 0..3 {
        app.finish("them-2", 1_000, 3_000).await;
        server.after(SECOND * 5).await;
    }
    while relay.calls.len() == 2 {
        assert!(since.elapsed() < SECOND * 20, "{:?}", since.elapsed());
        sleep(SECOND / 100).await;
    }
    assert_eq!(app.stay(SECOND).await, over(), "one message, and no reason");
    assert_eq!(relay.held(), 0, "its sound, and the clip that was heard");
    // The ticket still has minutes. It does not start the call again.
    for _ in 0..4 {
        assert_eq!(other.stay(SECOND / 20).await, Vec::<Value>::new());
        server.after(SECOND * 15).await;
    }
    let refused = relay.open(&claims).await.map(|_| ()).unwrap_err();
    assert_eq!(refused, Refused::Stopped);

    let heard = relay.engine.got().len();
    other.sounds(Side::Them, 0, 4_000).await;
    other.finish("them-1", 1_000, 3_000).await;
    assert_eq!(other.stay(SECOND / 5).await, Vec::<Value>::new());
    assert_eq!(relay.engine.got().len(), heard + 1);
}

#[tokio::test]
async fn a_server_that_says_nothing_or_something_else_ends_no_call() {
    let relay = relay();
    let server = asking(&relay).await;
    let claims = ticket("user-1", "ws-1", "c-1");
    let mut app = relay.live(&claims).await;
    // 10 minutes: half of them it is there and does not answer, half of them it has a fault.
    for (says, n) in [(Says::Nothing, 2), (Says::Fault, 3)] {
        server.says(says);
        for _ in 0..20 {
            server.after(SECOND * 15).await;
            assert_eq!(app.stay(SECOND / 50).await, Vec::<Value>::new());
        }
        app.say(
            "ticket",
            json!({"token": signed(&number(n, claims.clone()))}),
        )
        .await;
        assert_eq!(app.next().await["type"], "ticket");
    }
    assert!(
        server.asked() >= 30,
        "it goes on asking: {}",
        server.asked()
    );

    for form in [
        json!({}),
        json!([]),
        json!({"stop": ["c-1"]}),
        json!({"stop": "c-1", "without": []}),
        json!({"stop": ["c-1"], "without": [], "why": "removed"}),
        json!({"stop": ["c-1"], "without": [{"call": "c-1"}]}),
        json!({"stop": ["c-1"], "without": [{"call": "c-1", "right": "ear2", "why": "plan"}]}),
        json!({"stop": [1], "without": []}),
    ] {
        server.questions();
        server.says(Says::Answer(form.clone()));
        server.after(SECOND * 15).await;
        server.is_asked(1).await;
        assert_eq!(app.stay(SECOND / 50).await, Vec::<Value>::new(), "{form}");
    }
    app.sounds(Side::Them, 0, 4_000).await;
    app.finish("them-1", 1_000, 3_000).await;
    assert_eq!(app.next().await, heard_again("c-1", "them-1"));

    server.says(must_stop(&["c-1"]));
    server.after(SECOND * 15).await;
    assert_eq!(app.stay(SECOND).await, over());
}

#[tokio::test]
async fn all_calls_that_run_are_in_one_question_and_without_a_call_there_is_none() {
    let relay = relay_with(How::Answers, |calls| {
        (calls.max_calls, calls.calls_per_user) = (2_000, 2_000);
    });
    let server = asking(&relay).await;
    server.after(SECOND * 60).await;
    assert_eq!(server.asked(), 0);

    let mut apps = Vec::new();
    let name = |n: usize| format!("c-{n}");
    for n in 0..1_000 {
        apps.push(
            relay
                .open(&ticket("user-1", "ws-1", &name(n)))
                .await
                .unwrap(),
        );
    }
    // Opening them takes a while, and the relay may have asked for the first ones already.
    server.after(SECOND * 15).await;
    server.is_asked(1).await;
    server.questions();
    server.after(SECOND * 15).await;
    server.is_asked(1).await;
    let questions = server.questions();
    assert_eq!(questions.len(), 1);
    let asked: BTreeSet<String> =
        serde_json::from_value(questions[0]["calls"].clone()).expect("ids");
    assert_eq!(asked, (0..1_000).map(name).collect());
    assert_eq!(
        questions[0].as_object().unwrap().len(),
        1,
        "the ids and nothing else"
    );

    // More than one question holds: two at the same time.
    for n in 1_000..1_100 {
        apps.push(
            relay
                .open(&ticket("user-1", "ws-1", &name(n)))
                .await
                .unwrap(),
        );
    }
    server.after(SECOND * 15).await;
    server.is_asked(2).await;
    let mut asked: Vec<usize> = server
        .questions()
        .iter()
        .map(|question| question["calls"].as_array().unwrap().len())
        .collect();
    asked.sort_unstable();
    assert_eq!(asked, [100, 1_000]);

    relay.calls.shutdown();
    server.after(SECOND * 15).await;
    server.questions();
    server.after(SECOND * 60).await;
    assert_eq!(server.asked(), 0, "nothing runs any more");
}

#[tokio::test]
async fn a_right_is_taken_from_the_call_the_server_names_and_an_unknown_one_costs_nothing() {
    let relay = relay();
    let server = asking(&relay).await;
    let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
    server.says(Says::Answer(json!({"stop": [], "without": [
        {"call": "c-1", "right": "dance"}, {"call": "c-77", "right": "again"}, {"call": "c-1", "right": "ear2"}]})));
    for _ in 0..3 {
        server.after(SECOND * 15).await;
    }
    let left: Vec<&str> = ALL.into_iter().filter(|name| *name != "ear2").collect();
    let told = json!({"type": "ticket", "call": "c-1", "rights": left, "sound": true});
    assert_eq!(app.stay(SECOND / 5).await, [told], "said once");
    app.sounds(Side::Them, 0, 4_000).await;
    app.finish("them-1", 1_000, 3_000).await;
    assert_eq!(app.stay(SECOND / 5).await, Vec::<Value>::new());
    assert_eq!((relay.engine.got().len(), relay.calls.len()), (0, 1));
}

/// A result that is kept for the next connection may be made from the person's file.
#[tokio::test]
async fn when_the_file_is_gone_nothing_made_from_it_comes_again_and_the_call_goes_on() {
    let relay = relay();
    let server = asking(&relay).await;
    let claims = ticket("user-1", "ws-1", "c-1");
    let mut app = relay.live(&claims).await;
    app.sounds(Side::Them, 0, 4_000).await;
    app.finish("them-1", 1_000, 3_000).await;
    assert_eq!(app.next().await, heard_again("c-1", "them-1"));
    drop(app);
    let without = json!({"stop": [], "without": [{"call": "c-1", "right": "file"}]});
    server.says(Says::Answer(without));
    let since = Instant::now();
    server.after(SECOND * 15).await;
    assert!(since.elapsed() < SECOND * 20);

    let mut app = relay.live(&claims).await;
    app.job("second_ear", second_ear("them-1", 1_000, 3_000))
        .await;
    assert_eq!(app.stay(SECOND / 5).await, Vec::<Value>::new());
    assert_eq!(relay.engine.got().len(), 1, "and it is not heard again");
    app.finish("them-2", 1_500, 3_500).await;
    assert_eq!(app.next().await, heard_again("c-1", "them-2"));
    // The server says it again every time. The result of a line after it is not lost with that.
    drop(app);
    server.after(SECOND * 15).await;
    let mut app = relay.live(&claims).await;
    app.job("second_ear", second_ear("them-2", 1_500, 3_500))
        .await;
    assert_eq!(app.next().await, heard_again("c-1", "them-2"));
}

/// Without a call there is nothing to wait for, so the longest wait is one round and one answer.
#[test]
fn a_round_and_its_answer_take_less_than_20_seconds() {
    let source = include_str!("../src/hearing/must_stop.rs");
    let seconds = |name: &str| -> u64 {
        let rest = source
            .split_once(&format!("const {name}: Duration = Duration::from_secs("))
            .unwrap()
            .1;
        rest.split_once(')').unwrap().0.parse().unwrap()
    };
    let longest = Duration::from_secs(seconds("ASK_EVERY") + seconds("ANSWER_WAIT"));
    assert!(longest < SECOND * 20);
}
