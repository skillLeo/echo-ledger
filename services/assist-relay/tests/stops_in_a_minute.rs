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
use tokio::time::Instant;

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

/// Goes on to the next question. The relay asks it only when it is done with the answer to the one before.
async fn next_question(server: &Server) {
    server.questions();
    server.after(SECOND * 15).await;
    server.is_asked(1).await;
}

/// The call goes on, and has no file any more.
fn no_file() -> Says {
    Says::Answer(json!({"stop": [], "without": [{"call": "c-1", "right": "file"}]}))
}

fn over() -> [Value; 2] {
    let close = json!({"type": "close", "code": 4401, "reason": "ticket_refused"});
    [paused("c_1", "stopped"), close]
}

#[tokio::test]
async fn a_call_that_must_stop_is_over_within_20_seconds_and_the_call_beside_it_goes_on() {
    let relay = relay_with(How::Hangs, |_| {});
    let server = asking(&relay).await;
    let claims = ticket("user-1", "ws-1", "c-1");
    let mut app = relay.live(&claims).await;
    let mut other = relay.live(&ticket("user-1", "ws-1", "c-2")).await;
    next_question(&server).await;
    app.sounds(Side::Them, 0, 4_000).await;
    app.finish("them-1", 1_000, 3_000).await;
    let said = app.has_read().await;
    assert_eq!(said, Vec::<Value>::new(), "nobody has to stop");
    assert!(relay.held() > 0 && relay.engine.got().len() == 1);

    // The person is removed right after the server was asked.
    server.says(must_stop(&["c-1", "c-77"]));
    let since = Instant::now();
    for n in 2..=4 {
        app.finish(&format!("them-{n}"), 1_000, 3_000).await;
        assert_eq!(app.has_read().await, Vec::<Value>::new());
        assert_eq!(relay.engine.got().len(), n);
        server.after(SECOND * 5).await;
    }
    let said = app.until_close().await;
    assert!(since.elapsed() < SECOND * 20, "{:?}", since.elapsed());
    assert_eq!(said, over(), "one message, and no reason");
    until("the call is over", || relay.calls.len() == 1).await;
    assert_eq!(relay.held(), 0, "its sound, and the clip that was heard");
    // The ticket still has minutes. It does not start the call again.
    for _ in 0..4 {
        assert_eq!(other.has_read().await, Vec::<Value>::new());
        next_question(&server).await;
    }
    // Neither does one that the app fetched before and has not shown yet.
    for n in [1, 2, 3] {
        let ticket = number(n, claims.clone());
        let refused = relay.open(&ticket).await.map(|_| ()).unwrap_err();
        assert_eq!(refused, Refused::Stopped, "ticket {n}");
    }

    let heard = relay.engine.got().len();
    other.sounds(Side::Them, 0, 4_000).await;
    other.finish("them-1", 1_000, 3_000).await;
    assert_eq!(other.has_read().await, Vec::<Value>::new());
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
            next_question(&server).await;
            assert_eq!(app.has_read().await, Vec::<Value>::new());
        }
        app.say(
            "ticket",
            json!({"token": signed(&number(n, claims.clone()))}),
        )
        .await;
        assert_eq!(app.next().await["type"], "ticket");
    }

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
        server.says(Says::Answer(form.clone()));
        for _ in 0..2 {
            next_question(&server).await;
        }
        assert_eq!(app.has_read().await, Vec::<Value>::new(), "{form}");
    }
    app.sounds(Side::Them, 0, 4_000).await;
    app.finish("them-1", 1_000, 3_000).await;
    assert_eq!(app.next().await, heard_again("c_1", "them-1"));

    server.says(must_stop(&["c-1"]));
    next_question(&server).await;
    assert_eq!(app.until_close().await, over());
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
    until("no call runs", || relay.calls.is_empty()).await;
    // A question that was on its way.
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
    next_question(&server).await;
    let left: Vec<&str> = ALL.into_iter().filter(|name| *name != "ear2").collect();
    let told = json!({"type": "ticket", "call": "c_1", "rights": left, "sound": true});
    assert_eq!(app.next().await, told);
    for _ in 0..2 {
        next_question(&server).await;
        assert_eq!(app.has_read().await, Vec::<Value>::new(), "said once");
    }
    let next = number(2, ticket("user-1", "ws-1", "c-1"));
    app.say("ticket", json!({"token": signed(&next)})).await;
    assert_eq!(app.next().await, told, "it was signed before");
    app.sounds(Side::Them, 0, 4_000).await;
    app.finish("them-1", 1_000, 3_000).await;
    // It says at once that nobody hears this line, and nobody does.
    assert_eq!(app.has_read().await, [result("c_1", "them-1", json!({"no_clip": "no_ear"}))]);
    assert_eq!((relay.engine.got().len(), relay.calls.len()), (0, 1));
}

/// A result that is kept for the next connection may be made from the person's file.
#[tokio::test]
async fn when_the_file_is_gone_nothing_made_from_it_comes_again_and_the_call_goes_on() {
    let relay = relay();
    let server = asking(&relay).await;
    let claims = with_file(1, ticket("user-1", "ws-1", "c-1"));
    let mut app = relay.live(&claims).await;
    app.sounds(Side::Them, 0, 4_000).await;
    app.finish("them-1", 1_000, 3_000).await;
    assert_eq!(app.next().await, heard_again("c_1", "them-1"));
    drop(app);
    server.says(no_file());
    let since = Instant::now();
    server.after(SECOND * 15).await;
    until("the file is gone", || !relay.calls.may_have_file(&claims)).await;
    assert!(since.elapsed() < SECOND * 20, "{:?}", since.elapsed());

    let mut app = relay.live(&claims).await;
    app.job("second_ear", second_ear("them-1", 1_000, 3_000))
        .await;
    assert_eq!(app.has_read().await, Vec::<Value>::new());
    assert_eq!(relay.engine.got().len(), 1, "and it is not heard again");
    app.finish("them-2", 1_500, 3_500).await;
    assert_eq!(app.next().await, heard_again("c_1", "them-2"));
    // The server says it again every time. The result of a line after it is not lost with that.
    drop(app);
    for _ in 0..2 {
        next_question(&server).await;
    }
    let mut app = relay.live(&claims).await;
    app.job("second_ear", second_ear("them-2", 1_500, 3_500))
        .await;
    assert_eq!(app.next().await, heard_again("c_1", "them-2"));
}

/// Our user goes from one person to nobody. The server says so again and again, until they pick the next one: that one
/// counts at once, although the server has just said it.
#[tokio::test]
async fn the_person_picked_after_nobody_counts_at_once() {
    let relay = relay();
    let server = asking(&relay).await;
    let first = with_file(1, ticket("user-1", "ws-1", "c-1"));
    let _app = relay.live(&first).await;
    assert!(relay.calls.may_have_file(&first));
    server.says(no_file());
    server.after(SECOND * 15).await;
    until("the file is gone", || !relay.calls.may_have_file(&first)).await;
    let again = number(2, first.clone());
    assert!(!relay.calls.may_have_file(&again), "the same choice");
    let nobody = number(3, ticket("user-1", "ws-1", "c-1"));
    assert!(!relay.calls.may_have_file(&nobody));
    assert!(relay.calls.may_have_file(&with_file(3, nobody)));
}

/// An answer is about the file the call had when the server was asked.
#[tokio::test]
async fn an_answer_about_the_person_before_leaves_the_next_one_who_can_be_deleted_too() {
    let relay = relay();
    let server = asking(&relay).await;
    let first = with_file(1, ticket("user-1", "ws-1", "c-1"));
    let next = with_file(2, number(2, first.clone()));
    let mut app = relay.live(&first).await;
    app.say("ticket", json!({"token": signed(&next)})).await;
    assert_eq!(app.next().await["type"], "ticket");
    app.sounds(Side::Them, 0, 4_000).await;
    app.finish("them-1", 1_000, 3_000).await;
    assert_eq!(app.next().await, heard_again("c_1", "them-1"));
    drop(app);

    relay.calls.take_file("c-1", 1);
    assert!(relay.calls.may_have_file(&next) && !relay.calls.may_have_file(&first));
    server.after(SECOND * 2).await;
    let mut app = relay.live(&next).await;
    let asked = second_ear("them-1", 1_000, 3_000);
    app.job("second_ear", asked.clone()).await;
    let said = app.next().await;
    assert_eq!(said, heard_again("c_1", "them-1"), "nothing was forgotten");
    drop(app);

    server.says(no_file());
    let since = Instant::now();
    server.after(SECOND * 15).await;
    until("the next file is gone", || {
        !relay.calls.may_have_file(&next)
    })
    .await;
    assert!(since.elapsed() < SECOND * 20, "{:?}", since.elapsed());
    let mut app = relay.live(&next).await;
    app.job("second_ear", asked).await;
    assert_eq!(
        app.has_read().await,
        Vec::<Value>::new(),
        "the call was told"
    );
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
