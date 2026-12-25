//! The checks from end to end: the recording app sends the lines of a call to the relay over its connection, the relay gets the
//! pack of the person's file from the server and asks a small model, and the cards come back. The server and the model only
//! pretend, on 127.0.0.1. All words, names and numbers here are invented.

mod checks;
mod common;
mod hearing;

use std::collections::HashMap;
use std::sync::atomic::Ordering;
use std::sync::{Arc, Mutex};
use std::time::Duration;

use assist_relay::checks::used::NO_MORE_ANSWERS;
use assist_relay::config::Secret;
use assist_relay::hearing::Until;
use assist_relay::hearing::ticket::CallClaims;
use assist_relay::internal::ENGINE_ROWS_PATH;
use axum::http::Method;
use checks::{A_MOMENT, KEY, World, cards, james, pack, price, said, say_price, state, switches, total_of, with_file};
use hearing::{App, Says, Server, number, signed, ticket};
use serde_json::{Value, json};
use tokio::io::DuplexStream;
use tokio::time::{Instant, sleep};

/// From the moment a number is clear and known until its card is with the app.
const CARD_WITHIN: Duration = Duration::from_millis(300);

const STORY: &str = include_str!("../../madad-checks/data/story.json");
const CALLS: [(&str, &str); 3] = [
    ("en", include_str!("../../../tools/madad-pretend-call/calls/story-en.jsonl")),
    ("ar", include_str!("../../../tools/madad-pretend-call/calls/story-ar.jsonl")),
    ("ur", include_str!("../../../tools/madad-pretend-call/calls/story-ur.jsonl")),
];

// ---- the story

/// The model for the story: what `story.json` says of each line, for the facts as they stood in the line when it was asked.
fn story_teller(data: &Value, lines: Arc<Mutex<HashMap<String, Value>>>) -> impl Fn(&Value) -> Value + Send + Sync + 'static {
    let looks = data["looks"].clone();
    move |asked: &Value| {
        let line = lines.lock().unwrap().get(asked["line"]["text"].as_str().expect("a text")).cloned().expect("a line of the story");
        let look = &looks[line["id"].as_str().expect("an id")];
        let mut left: Vec<&Value> = line["facts"].as_array().into_iter().flatten().collect();
        let mut facts = Vec::new();
        for told in look["facts"].as_array().into_iter().flatten() {
            let Some(at) = left.iter().position(|fact| fact["value"] == told["value"]) else { continue };
            let fact = left.remove(at)["id"].as_str().expect("an id");
            let or = |field: &str, or: Value| told.get(field).cloned().unwrap_or(or);
            facts.push(json!({"f": fact.rsplit('/').next(), "topic": told["topic"], "is": or("is", json!("total")), "use": or("use", json!("now")), "covers": or("covers", json!([]))}));
        }
        json!({"act": look["act"].as_str().unwrap_or("statement"), "use": "now", "facts": facts, "includes": look.get("includes").unwrap_or(&json!([])), "new_topics": [],
               "asks_me": false, "answer_from": "none"})
    }
}

/// What the screen shows of a card. Its number and its time are given by the recording app.
fn shown(card: &Value) -> Value {
    let mut card = card.clone();
    if let Some(fields) = card.as_object_mut() {
        fields.retain(|field, _| !matches!(field.as_str(), "id" | "since_ms" | "file_id"));
    }
    for proof in card["proof"].as_array_mut().into_iter().flatten() {
        proof.as_object_mut().expect("a proof").remove("fact_id");
    }
    card
}

/// The cards of a call in their order, and how each one ended: those of the checks about the deal (1 to 3), and those of all
/// other checks, which have their own tests.
#[derive(Debug, Default, PartialEq)]
struct Shown {
    of_the_deal: Vec<Value>,
    others: Vec<Value>,
    ids: Vec<Value>,
}

impl Shown {
    fn card(&mut self, card: &Value) {
        if card["check"].as_u64() <= Some(3) {
            self.ids.push(card["id"].clone());
            self.of_the_deal.push(shown(card));
        } else {
            self.others.push(shown(card));
        }
    }

    fn gone(&mut self, id: &Value, reason: &Value) {
        if self.ids.contains(id) {
            self.of_the_deal.push(reason.clone());
        }
    }
}

#[tokio::test]
async fn the_pretend_call_shows_exactly_the_planned_cards() {
    let data: Value = serde_json::from_str(STORY).expect("JSON");
    let calls = CALLS.map(|(lang, call)| {
        let data = data.clone();
        tokio::spawn(async move {
            let messages: Vec<Value> = call.lines().skip(1).map(|line| serde_json::from_str(line).expect("a message")).collect();
            let lines = Arc::<Mutex<HashMap<String, Value>>>::default();
            let world = World::with(story_teller(&data, lines.clone())).await;
            let mut pack = data["pack"].clone();
            for (topic, proof, quote) in [(0, "deal", 0), (1, "apart", 1)] {
                let proof = &mut pack["topics"][topic][proof]["proof"][0];
                (proof["quote"], proof["quote_lang"]) = (data["quotes"][lang][quote].clone(), json!(lang));
            }
            world.files.has(&pack);
            let mut app = world.relay.open(&james()).await.expect("a place");
            let mut came = Vec::new();
            for message in &messages {
                let kind = message["type"].as_str().expect("a type");
                // What the app's keeper makes itself, and the words that still move.
                if kind.starts_with("check.") || kind.starts_with("say.") || matches!(kind, "agreed.changed" | "line.words") {
                    continue;
                }
                if message["data"]["state"] == "ended" {
                    break;
                }
                if let Some(line) = message["data"].get("line") {
                    lines.lock().unwrap().insert(line["shown"]["text"].as_str().expect("a text").into(), line.clone());
                }
                app.at_ms = message["at_ms"].as_u64().expect("at_ms");
                app.say(kind, message["data"].clone()).await;
                let wait = if kind == "call.state" { A_MOMENT } else { Duration::from_millis(60) };
                for said in app.stay(wait).await {
                    // The keeper shows it: it comes back in the stream.
                    if said["of"] == "card" {
                        app.say("check.card", json!({"card": said["data"]["item"]})).await;
                    }
                    came.push(said);
                }
            }
            let (mut got, mut planned) = (Shown::default(), Shown::default());
            for message in &came {
                match message["of"].as_str() {
                    Some("card") => got.card(&message["data"]["item"]),
                    Some("card_gone") => got.gone(&message["data"]["id"], &message["data"]["reason"]),
                    _ => {}
                }
            }
            for message in &messages {
                match message["type"].as_str() {
                    Some("check.card") => planned.card(&message["data"]["card"]),
                    Some("check.gone") => planned.gone(&message["data"]["card_id"], &message["data"]["reason"]),
                    _ => {}
                }
            }
            assert_eq!(got.of_the_deal, planned.of_the_deal, "{lang}");
            // The story's file has a rule, 4,500 for the website, and "four thousand for everything" breaks it. The call has no plan
            // for that private card; madad-checks says where it belongs (tests/everyday.rs).
            let (ours, others): (Vec<Value>, Vec<Value>) = got.others.iter().cloned().partition(|card| card["private"] == true);
            let about = |card: &Value| json!([card["check"], card["why"]["line_id"], card["vars"]["now"]["value"], card["proof"][0]["rule_id"]]);
            assert_eq!(ours.iter().map(about).collect::<Vec<_>>(), [json!([6, "them-5", 4_000, "r-1"])], "{lang}");
            assert!(others.iter().all(|card| planned.others.contains(card)), "{lang}: a card the story does not have: {others:?}");
            assert_eq!(world.files.asked.lock().unwrap()[0], json!({"call": "c-1", "file_id": "p_james"}));
            assert!(world.model.times() >= 9, "{lang}: {} questions", world.model.times());
        })
    });
    for call in calls {
        call.await.expect("the story of one language");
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
        json!({"act": "offer", "use": "now", "facts": [{"f": "f99", "topic": "t-website", "is": "total", "use": "now", "covers": []}], "includes": [], "new_topics": [], "asks_me": false, "answer_from": "none"}),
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
    world.switch(|rows| rows["asks"]["first_look"]["most_asks"] = json!(3));
    let mut app = world.call(&james()).await;
    let mut told = Vec::new();
    for n in 1..=6 {
        say_price(&mut app, n, 7_000 + n * 10).await;
        told.extend(app.stay(Duration::from_millis(60)).await.into_iter().filter(|message| message["type"] == "checks"));
    }
    assert_eq!(world.model.times(), 3);
    // Our user hears it once, and the rules go on without a model.
    assert_eq!(told.iter().map(|told| (told["state"].clone(), told["code"].clone(), told["message"].clone())).collect::<Vec<_>>(), [(json!("on"), json!("no_more_answers"), json!(NO_MORE_ANSWERS))]);
    assert!(world.bills.0.lock().unwrap().iter().all(|bill| bill.call == "c-1" && bill.kind == "first_look" && bill.how == "measured"));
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

/// A switch that an admin turned off while the server is away may not stay on for ever: 15 minutes without an answer, and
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
    server.after(Duration::from_secs(13 * 60)).await;
    assert_eq!(sentences("c-2").await, Value::Null, "a short break changes nothing");
    server.after(Duration::from_secs(2 * 60)).await;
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
    let mut messages = app.has_read().await;
    messages.extend(app.has_read().await);
    messages.into_iter().filter(|message| message["type"] == "sentences").map(|message| message["state"].clone()).collect()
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

/// One price is under our user's own limit. A card may say so to our user alone, and nothing else may tell that there is one.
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
    for (n, riyals) in [(1, 4_500), (2, 7_000), (3, 4_400)] {
        say_price(&mut app, n, riyals).await;
        came.extend(app.stay(A_MOMENT).await);
    }
    // The deal's own card says what is dearer. Both prices under the rule have only the private one.
    let (ours, all): (Vec<Value>, Vec<Value>) = cards(&came).into_iter().partition(|card| card["private"] == true);
    let prices = |cards: &[Value]| cards.iter().filter_map(said).collect::<Vec<_>>();
    assert_eq!((prices(&all), prices(&ours)), (vec![7_000], vec![4_500, 4_400]));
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
        assert!(!log.contains(secret) && !asked.contains(secret), "{secret}");
    }
    for word in ["MARKPERSON", "Website", "riyals", "7000", "t-website"] {
        assert!(!log.contains(word), "{word} in a log");
    }
}
