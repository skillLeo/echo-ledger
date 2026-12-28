//! The checks from end to end: the recording app sends the lines of a call to the relay over its connection, the relay gets the
//! pack of the person's file from the server and asks a small model, and the cards come back. The server and the model only
//! pretend, on 127.0.0.1. All words, names and numbers here are invented.

mod checks;
mod common;
mod hearing;
mod paper;

use std::sync::atomic::Ordering;
use std::sync::{Arc, Mutex};
use std::time::Duration;

use assist_relay::checks::look::FAULTS_IN_A_ROW;
use assist_relay::config::Secret;
use assist_relay::hearing::Until;
use assist_relay::hearing::ticket::CallClaims;
use assist_relay::internal::ENGINE_ROWS_PATH;
use axum::http::Method;
use checks::{A_MOMENT, KEY, World, cards, james, pack, price, said, say_price, state, story, switches, total_of, with_file};
use hearing::{App, Says, Server, number, record, signed, ticket};
use serde_json::{Value, json};
use tokio::io::DuplexStream;
use tokio::time::{Instant, sleep};

/// From the moment a number is clear and known until its card is with the app.
const CARD_WITHIN: Duration = Duration::from_millis(300);

// ---- the story

/// What came and what was planned: the cards of the checks about the deal (1 to 3) must be the same. All others have their own
/// tests, but none may come that the story does not have.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn the_pretend_call_shows_exactly_the_planned_cards() {
    // The story does not say the cities, and without them nobody knows when the sun sets there.
    let cities = |state: &mut Value| {
        for (side, city) in [("me", "riyadh"), ("them", "london")] {
            state["sides"][side]["city"] = json!(city);
        }
    };
    let calls = story::LANGS.map(|lang| tokio::spawn(async move { (lang, story::play(lang, cities).await) }));
    for call in calls {
        let (lang, played) = call.await.expect("the story of one language");
        assert_eq!(played.came(1..=3), played.planned(1..=3), "{lang}");
        // The story's file has a rule, 4,500 for the website, and "four thousand for everything" breaks it. That line has one card:
        // the one of the rule, with the agreed price that the story plans as its second line.
        let about = |card: &Value| json!([card["check"], card["why"]["line_id"], card["vars"]["now"]["value"], card["vars"]["agreed"]["value"], card["proof"][0]["rule_id"]]);
        assert_eq!(played.private().iter().map(about).collect::<Vec<_>>(), [json!([6, "them-5", 4_000, 5_000, "r-1"])], "{lang}");
        let others: Vec<Value> = played.came(4..=9).into_iter().filter(Value::is_object).collect();
        let planned = played.planned(4..=9);
        let is_planned = |card: &Value| planned.iter().any(|planned| played.is_the_planned(card, planned));
        assert!(others.iter().all(is_planned), "{lang}: a card the story does not have: {others:?}");
        // Planned, and not of this relay: the app makes the red card itself (7), and the green one (9) needs a second ear, which nobody
        // plays here (`agreed.rs`).
        let not_here: Vec<&Value> = planned.iter().filter(|card| card.is_object() && !others.iter().any(|other| played.is_the_planned(other, card))).map(|card| &card["check"]).collect();
        assert_eq!(not_here, [7, 9], "{lang}: planned, and it did not come");
        assert_eq!(played.world.files.asked.lock().unwrap()[0], json!({"call": "c-1", "file_id": "p_james"}));
        assert!(played.world.model.times() >= 9, "{lang}: {} questions", played.world.model.times());
    }
}

// ---- how fast

#[tokio::test]
async fn a_card_comes_within_0_3_seconds_once_the_number_is_clear_and_known() {
    let world = World::simple().await;
    world.model.takes_ms.store(200, Ordering::SeqCst);
    let mut app = world.call(&james()).await;
    let mut times = Vec::new();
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
        times.push(clear.elapsed());
    }
    println!("10 cards came so long after their number was clear: {times:?}");
    assert!(times.iter().all(|time| *time <= CARD_WITHIN), "{times:?}");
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
        json!({"act": "offer", "use": "now", "facts": [{"f": "f99", "topic": "t-website", "is": "total", "use": "now", "stance": "fixed", "better": "unknown", "covers": []}], "includes": [], "open": [], "yes_to": [], "new_topics": [], "asks_me": false, "answer_from": "none"}),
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
    for rights in [None, rights(&[])] {
        assert!(world.relay.open(&CallClaims { rights, sid: "c-3".into(), ..james() }).await.is_err(), "a ticket for nothing opens nothing");
    }
    let mut app = world.call(&CallClaims { rights: rights(&["ear2", "again", "sentences", "web", "agreed"]), sid: "c-2".into(), ..james() }).await;
    say_price(&mut app, 1, 7_000).await;
    assert_eq!(cards(&app.stay(A_MOMENT).await), Vec::<Value>::new());
    assert_eq!((world.model.times(), world.files.times()), (0, 0));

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
    world.switch(|rows| {
        with_writer(rows);
        rows["asks"]["first_look"]["most_asks"] = json!(3);
    });
    let mut app = world.call(&james()).await;
    let mut came = Vec::new();
    for n in 1..=6 {
        say_price(&mut app, n, 7_000 + n * 10).await;
        came.extend(app.stay(Duration::from_millis(60)).await);
    }
    came.extend(app.stay(A_MOMENT).await);
    assert_eq!(world.model.times(), 3);
    // Nobody waits for a first look, so nobody is told of it: "used up" is about suggestions (`checks_sentences.rs`). The rules go on alone.
    assert_eq!(cards(&came).iter().filter_map(said).next_back(), Some(7_060), "the code alone has a card for it");
    assert!(came.iter().all(|message| message["type"] != "checks"), "{came:?}");
    say_price(&mut app, 7, 7_500).await;
    let came = cards(&app.stay(A_MOMENT).await);
    assert!(came.iter().any(|card| said(card) == Some(7_500)), "{came:?}");
    assert_eq!(world.model.times(), 3);
    // Each question has its line. The sentences of these cards have their own limit and their own tests (`checks_sentences.rs`).
    let bills: Vec<String> = world.bills.0.lock().unwrap().iter().map(|bill| format!("{} {} {}", bill.call, bill.kind, bill.how)).collect();
    let (sentences, looks): (Vec<_>, Vec<_>) = bills.iter().partition(|bill| bill.starts_with("c-1 sentence "));
    assert_eq!(looks, ["c-1 first_look measured"; 3]);
    assert!(sentences.len() <= 7, "one for each price at most: {bills:?}");
}

/// The connection breaks, the call is over in the relay, and then the app comes back to it.
#[tokio::test]
async fn a_call_that_comes_back_does_not_begin_to_count_again() {
    let world = World::simple().await;
    world.switch(|rows| rows["asks"]["first_look"]["most_asks"] = json!(2));
    let mut app = world.call(&james()).await;
    for n in 1..=2 {
        say_price(&mut app, n, 7_000 + n * 10).await;
        app.stay(A_MOMENT).await;
    }
    assert_eq!(world.model.times(), 2);
    drop(app);
    // The relay sees that nobody is there. Then more time goes by than it waits for the app.
    sleep(Duration::from_millis(200)).await;
    tokio::time::pause();
    tokio::time::advance(Duration::from_secs(world.relay.config.get().calls.wait_secs + 1)).await;
    tokio::time::resume();
    sleep(Duration::from_millis(200)).await;
    let mut app = world.call(&number(2, james())).await;
    app.at_ms = 60_000;
    say_price(&mut app, 31, 7_500).await;
    assert_eq!(cards(&app.stay(A_MOMENT).await).iter().map(said).collect::<Vec<_>>(), [Some(7_500)], "the code alone has a card for it");
    assert_eq!(world.model.times(), 2, "both questions of this call were sent before");
}

/// A switch that an admin turned off while the server is away stays on for a minute at most: without an answer for so long
/// nothing is asked any more.
#[tokio::test]
async fn a_server_that_is_silent_for_long_switches_the_questions_off() {
    let world = World::simple().await;
    let server = Server::at(Method::GET, ENGINE_ROWS_PATH);
    let mut rows = switches();
    with_writer(&mut rows);
    server.says(Says::Answer(rows));
    world.relay.calls.fetch_engine_rows(server.start().await);
    server.is_asked(1).await;
    sleep(Duration::from_millis(300)).await;
    let sentences = async |call: &str| {
        let mut app = world.relay.open(&CallClaims { sid: call.into(), ..james() }).await.expect("a place");
        app.next().await["sentences"].clone()
    };
    assert_eq!(sentences("c-1").await, Value::Null, "missing means on");
    server.says(Says::Fault);
    server.after(Duration::from_secs(40)).await;
    assert_eq!(sentences("c-2").await, Value::Null, "a short break changes nothing");
    server.after(Duration::from_secs(25)).await;
    assert_eq!(sentences("c-3").await, "off");
    let mut app = world.call(&CallClaims { sid: "c-4".into(), ..james() }).await;
    say_price(&mut app, 1, 7_000).await;
    assert_eq!(cards(&app.stay(A_MOMENT).await).len(), 1, "the code alone");
    assert_eq!(world.model.times(), 0);
}

// ---- whether somebody can write a sentence

/// The kinds of the server with the one that writes, which only stands here: nobody asks it yet.
fn with_writer(rows: &mut Value) {
    rows["asks"]["sentence"] = json!({"models": ["claude-opus-5-5"], "timeout_ms": 1_500, "most_asks": 75, "most_cents": 130});
}

/// What the app is told of it until the relay has done all that was sent before.
async fn told(app: &mut App<DuplexStream>) -> Vec<Value> {
    told_of(app, "sentences").await
}

async fn told_of(app: &mut App<DuplexStream>, what: &str) -> Vec<Value> {
    let mut messages = app.has_read().await;
    messages.extend(app.has_read().await);
    messages.into_iter().filter(|message| message["type"] == what).map(|message| message["state"].clone()).collect()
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

/// While no model looks at the lines, a line without a card means nothing. So the app hears it: once when it begins, whatever the
/// reason is, and once when it is over.
#[tokio::test]
async fn the_app_is_told_once_each_way_whether_the_lines_are_looked_at() {
    let world = World::simple().await;
    let mut app = world.relay.open(&james()).await.expect("a place");
    assert_eq!(app.next().await["looks"], Value::Null, "missing means on");
    assert_eq!(told_of(&mut app, "looks").await, Vec::<Value>::new());
    let (off, on) = ([json!("off")], [json!("on")]);
    // Switched off by an admin, and the key is gone.
    world.switch(|rows| rows["asks"] = json!({}));
    assert_eq!(told_of(&mut app, "looks").await, off);
    assert_eq!(told_of(&mut app, "looks").await, Vec::<Value>::new(), "once");
    world.switch(|_| ());
    assert_eq!(told_of(&mut app, "looks").await, on);
    world.kit.take_key(None);
    assert_eq!(told_of(&mut app, "looks").await, off);
    world.kit.take_key(Some(Secret::new(KEY)));
    assert_eq!(told_of(&mut app, "looks").await, on);

    // The company is late with every answer. A few are nothing yet; so many in a row, and the call asks no more for a while.
    app.say("call.state", state(Some("p_james"))).await;
    app.stay(A_MOMENT).await;
    world.model.takes_ms.store(9_000, Ordering::SeqCst);
    for (lines, hears) in [(1..FAULTS_IN_A_ROW, &[][..]), (FAULTS_IN_A_ROW..FAULTS_IN_A_ROW + 1, &off[..])] {
        for n in lines {
            say_price(&mut app, n, 7_000 + n).await;
        }
        // A question ends after 5 seconds.
        let came = app.stay(Duration::from_millis(5_500)).await;
        let heard: Vec<Value> = came.into_iter().filter(|message| message["type"] == "looks").map(|message| message["state"].clone()).collect();
        assert_eq!(heard, hears);
    }
    assert_eq!(world.model.times(), FAULTS_IN_A_ROW as usize);
    // Who connects meanwhile hears it in the first message.
    drop(app);
    sleep(Duration::from_millis(1_100)).await;
    let mut app = world.relay.open(&number(2, james())).await.expect("its place");
    assert_eq!(app.next().await["looks"], "off");
    // The next record begins anew.
    app.call = record("c-9");
    app.say("call.state", state(Some("p_james"))).await;
    assert_eq!(told_of(&mut app, "looks").await, on);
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
    let mut app = world.relay.open(&number(2, james())).await.expect("its place");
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
    // The app names somebody whom the ticket does not: no pack, and a question knows no topic of theirs.
    let mut app = world.relay.open(&ticket("31", "12", "c-1")).await.expect("a place");
    app.say("call.state", state(Some("p_james"))).await;
    say_price(&mut app, 1, 7_000).await;
    assert_eq!(cards(&app.stay(A_MOMENT).await), Vec::<Value>::new());
    assert_eq!(world.files.times(), 0);
    assert!(world.model.asked.lock().unwrap().iter().all(|asked| !asked.contains("t-website")), "nothing of the file");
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
    // What is said now is still looked at, but nothing of the file is left to compare it with or to tell the model.
    let asked = world.model.times();
    app.at_ms = 9_000;
    say_price(&mut app, 5, 7_300).await;
    assert_eq!(cards(&app.stay(A_MOMENT).await), Vec::<Value>::new());
    assert!(world.model.asked.lock().unwrap()[asked..].iter().all(|asked| !asked.contains("t-website")));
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

/// Our user drops a contract into the app during the call, and the server reads it. The next ticket says when: the relay asks for
/// the file once more, and the new price counts. A ticket that says nothing new asks for nothing.
#[tokio::test]
async fn what_the_server_reads_during_the_call_counts_from_the_next_ticket_on() {
    let world = World::simple().await;
    let mut app = world.call(&james()).await;
    let ticket = |n: u64, at: Option<u64>| json!({"token": signed(&CallClaims { pack_v: at, ..number(n, james()) })});
    let mut newer = pack("p_james", 7_000);
    newer["version"] = json!(5);
    world.files.has(&newer);
    for (n, at) in [(2, None), (3, Some(1))] {
        app.say("ticket", ticket(n, at)).await;
    }
    app.stay(A_MOMENT * 2).await;
    assert_eq!(world.files.times(), 1, "nothing newer than what is here");
    app.say("ticket", ticket(4, Some(5))).await;
    let end = Instant::now() + Duration::from_secs(20);
    while world.files.times() < 2 && Instant::now() < end {
        app.stay(Duration::from_millis(10)).await;
    }
    app.stay(A_MOMENT * 2).await;
    app.say("ticket", ticket(5, Some(5))).await;
    say_price(&mut app, 1, 7_600).await;
    let mut came = Vec::new();
    while cards(&came).is_empty() && Instant::now() < end {
        came.extend(app.stay(Duration::from_millis(10)).await);
    }
    let cards = cards(&came);
    assert_eq!((said(&cards[0]), &cards[0]["vars"]["agreed"]["value"]), (Some(7_600), &json!(7_000)), "{cards:?}");
    app.stay(A_MOMENT * 2).await;
    assert_eq!(world.files.times(), 2, "once for what is new");
}

/// The server fails once, so the file comes a second later than the first prices. They are compared with it then, all together:
/// the one that was put right has no card, the last one has.
#[tokio::test]
async fn a_price_from_before_the_file_came_has_its_card() {
    let world = World::simple().await;
    world.files.faults.store(1, Ordering::SeqCst);
    let mut app = world.relay.open(&james()).await.expect("a place");
    app.say("call.state", state(Some("p_james"))).await;
    for (n, riyals) in [(1, 5_900), (2, 5_000), (3, 5_600)] {
        say_price(&mut app, n, riyals).await;
    }
    let (end, mut came) = (Instant::now() + Duration::from_secs(20), Vec::new());
    while cards(&came).is_empty() && Instant::now() < end {
        came.extend(app.stay(Duration::from_millis(10)).await);
    }
    came.extend(app.stay(A_MOMENT * 2).await);
    let cards: Vec<Option<u64>> = cards(&came).iter().filter(|card| card.is_object()).map(said).collect();
    assert_eq!((world.files.times(), cards), (2, vec![Some(5_600)]), "{came:?}");
}

/// Without the file no price is compared, and no card looks like "all is well". So the app hears each time whether the relay has it.
#[tokio::test]
async fn the_app_hears_whether_the_relay_has_the_file() {
    let world = World::simple().await;
    world.files.faults.store(1, Ordering::SeqCst);
    let mut app = world.relay.open(&james()).await.expect("a place");
    assert_eq!(app.next().await["pack"], Value::Null, "the app has not said yet whose file is open");
    app.say("call.state", state(Some("p_james"))).await;
    app.stay(Duration::from_millis(1_400)).await;
    assert_eq!(app.file, ["reading p_james", "none p_james", "ready p_james"], "the server failed once, and a second later it had it");
    // A new connection hears it in the first message.
    drop(app);
    sleep(Duration::from_millis(1_100)).await;
    let mut app = world.relay.open(&number(2, james())).await.expect("its place");
    let ready = app.next().await;
    assert_eq!((&ready["pack"], &ready["file_id"]), (&json!("ready"), &json!("p_james")));
    // The server fails while a newer one is on its way: the old one counts.
    world.files.faults.store(1, Ordering::SeqCst);
    let mut more = state(Some("p_james"));
    more["pack"] = json!({"state": "reading", "read": 2, "of": 3});
    app.say("call.state", more).await;
    app.stay(Duration::from_millis(2_500)).await;
    assert!(app.file.is_empty(), "{:?}", app.file);
    // Another person is picked. Each word says whose file it is about, so nobody takes one for the other.
    world.files.has(&pack("p_sara", 5_000));
    app.say("call.state", state(Some("p_sara"))).await;
    app.say("ticket", json!({"token": signed(&with_file(3, "p_sara", james()))})).await;
    app.stay(A_MOMENT * 2).await;
    assert_eq!(app.file.last().map(String::as_str), Some("ready p_sara"));
    assert!(app.file.iter().all(|told| told == "none -" || told.ends_with(" p_sara")), "{:?}", app.file);

    // One that nobody can read, a file the server gives no more, and a call without one.
    let mut foreign = pack("p_james", 5_000);
    foreign["user_id"] = json!(32);
    world.files.has(&foreign);
    for (n, file_id, hears) in [(2, "p_james", "none"), (3, "p_nobody", "none")] {
        let mut app = world.relay.open(&with_file(1, file_id, ticket("31", "12", &format!("c-{n}")))).await.expect("a place");
        assert_eq!(app.next().await["pack"], Value::Null);
        app.say("call.state", state(Some(file_id))).await;
        app.stay(A_MOMENT * 2).await;
        assert_eq!(app.file, [format!("reading {file_id}"), format!("{hears} {file_id}")]);
    }
    let mut app = world.relay.open(&ticket("31", "12", "c-4")).await.expect("a place");
    assert_eq!(app.next().await["pack"], Value::Null);
    app.stay(A_MOMENT).await;
    assert!(app.file.is_empty());
}

/// A price is heard while James's file is open, and nobody is sure of it. Our user picks Sara, and the new ticket comes before the
/// `call.state`. Then the doubt ends: it was still said to James.
#[tokio::test]
async fn a_price_said_to_james_is_not_held_against_the_file_of_sara() {
    let world = World::simple().await;
    world.files.has(&pack("p_sara", 8_000));
    for is_ticket_first in [true, false] {
        let call = if is_ticket_first { "c-1" } else { "c-2" };
        let mut app = world.call(&with_file(1, "p_james", ticket("31", "12", call))).await;
        app.at_ms = 11_000;
        app.say("line.settled", json!({"line": price(5, 7_500, "checking", 2)})).await;
        app.stay(A_MOMENT).await;
        app.at_ms = 20_000;
        let to_sara = json!({"token": signed(&with_file(2, "p_sara", number(2, ticket("31", "12", call))))});
        if is_ticket_first {
            app.say("ticket", to_sara).await;
            app.say("call.state", state(Some("p_sara"))).await;
        } else {
            app.say("call.state", state(Some("p_sara"))).await;
            app.say("ticket", to_sara).await;
        }
        app.stay(A_MOMENT * 3).await;
        app.at_ms = 21_000;
        app.say("fact.clear", json!({"line": price(5, 7_500, "clear", 3), "fact_id": "them-5/f1", "changed": false, "by": "listen_again"})).await;
        assert_eq!(cards(&app.stay(A_MOMENT * 2).await), Vec::<Value>::new(), "{is_ticket_first}");
        // What she says now is.
        app.at_ms = 25_000;
        say_price(&mut app, 12, 7_500).await;
        assert_eq!(cards(&app.stay(A_MOMENT * 2).await).len(), 1, "{is_ticket_first}");
    }
}

/// The ids of the lines begin anew with every record. What was said and shown in the one before says nothing about them.
#[tokio::test]
async fn the_next_record_begins_with_nothing_of_the_one_before() {
    let world = World::simple().await;
    let mut app = world.call(&james()).await;
    for call in [app.call.clone(), record("c-9")] {
        app.call = call;
        app.at_ms = 0;
        app.say("call.state", state(Some("p_james"))).await;
        app.stay(A_MOMENT).await;
        app.at_ms = 3_000;
        say_price(&mut app, 1, 7_000).await;
        let came = cards(&app.stay(A_MOMENT).await);
        assert_eq!(came.iter().map(said).collect::<Vec<_>>(), [Some(7_000)], "{}", app.call);
    }
}

/// Our user switches the checks off while a question is on its way. It ends there, and is not waited for and paid to its end.
#[tokio::test]
async fn a_question_ends_when_our_user_switches_the_checks_off() {
    let world = World::simple().await;
    world.model.takes_ms.store(1_000, Ordering::SeqCst);
    let mut app = world.call(&james()).await;
    say_price(&mut app, 1, 7_000).await;
    app.stay(A_MOMENT).await;
    assert_eq!((world.model.times(), world.bills.0.lock().unwrap().len()), (1, 0), "it is on its way");
    let mut off = state(Some("p_james"));
    off["checks"] = json!("off");
    app.say("call.state", off).await;
    let came = app.stay(Duration::from_millis(1_500)).await;
    assert_eq!(cards(&came), Vec::<Value>::new());
    let ends: Vec<&str> = world.bills.0.lock().unwrap().iter().map(|bill| bill.how).collect();
    assert_eq!(ends, ["estimated"], "nobody read its end");
}

// ---- an answer that takes longer than the line waits

/// More than double is a price that only the model takes for the same thing, so its card comes with the answer. The other one has
/// its card without the model, when the line has waited long enough, and the answer brings no second one.
#[tokio::test]
async fn a_slow_answer_brings_its_card_and_none_comes_twice() {
    for (riyals, is_seen_by_code) in [(12_000, false), (7_100, true)] {
        let world = World::simple().await;
        world.model.takes_ms.store(2_000, Ordering::SeqCst);
        let mut app = world.call(&james()).await;
        say_price(&mut app, 1, riyals).await;
        let first = cards(&app.stay(Duration::from_millis(1_600)).await);
        assert_eq!(first.iter().map(said).collect::<Vec<_>>(), if is_seen_by_code { vec![Some(riyals.into())] } else { vec![] }, "{first:?}");
        let then = cards(&app.stay(Duration::from_millis(900)).await);
        assert_eq!(then.iter().map(said).collect::<Vec<_>>(), if is_seen_by_code { vec![] } else { vec![Some(riyals.into())] }, "{then:?}");
        assert_eq!(world.bills.0.lock().unwrap().iter().map(|bill| bill.how).collect::<Vec<_>>(), ["measured"], "nobody paid for an answer that was thrown away");
    }
}

#[tokio::test]
async fn a_slow_answer_does_not_bring_back_what_our_user_closed() {
    let world = World::simple().await;
    world.model.takes_ms.store(2_000, Ordering::SeqCst);
    let mut app = world.call(&james()).await;
    say_price(&mut app, 1, 7_100).await;
    let card = cards(&app.stay(Duration::from_millis(1_600)).await).remove(0);
    app.say("check.card", json!({"card": card})).await;
    app.job("command", json!({"command": "card.close", "command_id": "k-1", "call": app.call, "data": {"card_id": card["id"]}})).await;
    assert_eq!(cards(&app.stay(Duration::from_millis(900)).await), Vec::<Value>::new());
    assert_eq!(world.bills.0.lock().unwrap().len(), 1, "the answer was there");
}

/// Two lines about one price. The answer about the second one is there first, and it is the agreed price again.
#[tokio::test]
async fn slow_answers_in_the_wrong_order_show_no_old_price() {
    for (newest, wanted) in [(5_000, vec![]), (12_500, vec![Some(12_500)])] {
        let world = World::simple().await;
        world.model.takes_ms.store(2_200, Ordering::SeqCst);
        let mut app = world.call(&james()).await;
        say_price(&mut app, 1, 12_000).await;
        app.stay(A_MOMENT).await;
        world.model.takes_ms.store(20, Ordering::SeqCst);
        say_price(&mut app, 2, newest).await;
        let came = cards(&app.stay(Duration::from_millis(2_800)).await);
        assert_eq!(came.iter().map(said).collect::<Vec<_>>(), wanted, "{came:?}");
        assert_eq!(world.bills.0.lock().unwrap().len(), 2, "both answers were there");
    }
}

/// The line is taken back while its answer is on the way, or our user opens another file.
#[tokio::test]
async fn a_slow_answer_about_a_line_that_is_gone_says_nothing() {
    for is_other_file in [false, true] {
        let world = World::simple().await;
        world.files.has(&pack("p_sara", 5_000));
        world.model.takes_ms.store(2_000, Ordering::SeqCst);
        let mut app = world.call(&james()).await;
        say_price(&mut app, 1, 12_000).await;
        assert_eq!(cards(&app.stay(Duration::from_millis(1_500)).await), Vec::<Value>::new());
        if is_other_file {
            app.say("call.state", state(None)).await;
        } else {
            app.say("line.gone", json!({"line_id": "them-1", "reason": "echo"})).await;
        }
        assert_eq!(cards(&app.stay(Duration::from_millis(1_200)).await), Vec::<Value>::new());
        assert_eq!(world.bills.0.lock().unwrap().iter().map(|bill| bill.how).collect::<Vec<_>>(), ["estimated"], "the question ended there");
    }
}

/// The model reads the file when it opens, before anybody has said anything.
#[tokio::test]
async fn the_file_is_read_before_the_first_line() {
    let world = World::simple().await;
    world.switch(|rows| rows["asks"]["keep_warm"] = json!({"models": [assist_relay::checks::look::MODEL], "timeout_ms": 2_000, "most_asks": 60, "most_cents": 30}));
    let mut app = world.call(&james()).await;
    app.stay(A_MOMENT).await;
    let kinds = |world: &World| world.bills.0.lock().unwrap().iter().map(|bill| bill.kind).collect::<Vec<_>>();
    assert_eq!(kinds(&world), ["keep_warm"]);
    say_price(&mut app, 1, 12_000).await;
    assert_eq!(cards(&app.stay(A_MOMENT).await).iter().map(said).collect::<Vec<_>>(), [Some(12_000)]);
    assert_eq!(kinds(&world), ["keep_warm", "first_look"]);
}

/// The ticket runs out while the file is on its way. With the file nothing goes to the model any more: not the file, and no line that
/// was said before it.
#[tokio::test]
async fn a_file_that_comes_after_the_ticket_is_over_stays_here() {
    let world = World::simple().await;
    world.switch(|rows| {
        rows["asks"]["keep_warm"] = json!({"models": [assist_relay::checks::look::MODEL], "timeout_ms": 2_000, "most_asks": 60, "most_cents": 30});
        rows["asks"]["sentence"] = json!({"models": [assist_relay::checks::say::MODEL], "timeout_ms": 1_500, "most_asks": 1_000, "most_cents": 100});
    });
    world.files.takes_ms.store(3_500, Ordering::SeqCst);
    let now = std::time::SystemTime::now().duration_since(std::time::UNIX_EPOCH).expect("a clock").as_secs() as i64;
    // Half a minute more is always allowed.
    let mut app = world.relay.open(&CallClaims { iat: now - 600, exp: now - 28, rights: Some(["checks", "sentences"].map(String::from).to_vec()), ..james() }).await.expect("a place");
    app.say("call.state", state(Some("p_james"))).await;
    // The rules alone make a card of it when the file is here, and a card wants a sentence.
    say_price(&mut app, 1, 7_100).await;
    app.stay(A_MOMENT).await;
    assert_eq!((world.files.times(), world.model.times()), (1, 1), "the line was asked about while there was a ticket");
    let came = app.stay(Duration::from_secs(3)).await;
    assert_eq!(came.last().map(|last| last["reason"].clone()), Some(json!("ticket_refused")), "{came:?}");
    sleep(Duration::from_millis(2_000)).await;
    assert_eq!(world.files.times(), 1);
    assert_eq!((world.model.times(), world.model.wrote_for()), (1, vec![]), "and nothing after it");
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
    let mut app = world.relay.open(&number(2, james())).await.expect("its place");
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

/// One price is over our user's own limit. A card may say so to our user alone, and nothing else may tell that there is one.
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
    for (n, riyals) in [(1, 4_500), (2, 7_000), (3, 15_000)] {
        say_price(&mut app, n, riyals).await;
        came.extend(app.stay(A_MOMENT).await);
    }
    let (deal, own): (Vec<Value>, Vec<Value>) = cards(&came).into_iter().filter(Value::is_object).partition(|card| card["check"] == 1);
    assert_eq!(deal.iter().filter_map(said).collect::<Vec<_>>(), [7_000]);
    // One card for one number: the one that was open for the price says now that the rule is broken, and still names the agreed price.
    let one = |card: &Value| (card["id"].clone(), card["check"].clone(), card["private"].clone(), said(card), card["vars"]["agreed"]["value"].clone());
    assert_eq!(own.iter().map(one).collect::<Vec<_>>(), [(deal[0]["id"].clone(), json!(6), json!(true), Some(15_000), json!(5_000))], "{own:?}");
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
        assert_eq!(paper::line_with(&log, secret), None, "{secret} in a log");
        assert!(!asked.contains(secret), "{secret} in a question");
    }
    for word in ["MARKPERSON", "Website", "riyals", "7000", "t-website"] {
        assert_eq!(paper::line_with(&log, word), None, "{word} in a log");
    }
}
