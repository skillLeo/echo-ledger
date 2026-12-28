//! The look for problems has money of its own in a call, as in the owner's own trial (`MADAD_LOOK_CENTS`, docs/MADAD_API.md): when
//! it is over, the model looks no more, the app is told once, and nothing else ends. The checks by code still make their card, the
//! second ear still hears, and lines are still translated. The server and the models only pretend, on 127.0.0.1. All words, names
//! and numbers here are invented.

mod checks;
mod common;
mod hearing;

use std::sync::atomic::{AtomicU64, Ordering};
use std::sync::{Arc, Mutex};
use std::time::Duration;

use assist_relay::checks::run::Kit;
use assist_relay::config::{RelayConfig, Secret, Shared};
use assist_relay::hearing::Calls;
use assist_relay::hearing::ticket::CallClaims;
use assist_relay::hearing::translate::Translator;
use assist_relay::internal::InternalApi;
use axum::extract::State as Of;
use axum::routing::post;
use checks::{A_MOMENT, Bills, Files, KEY, Model, World, answer, cards, give, james, listen, pack, said, say_price, switches, total_of};
use common::SECRET;
use hearing::{App, Engine, Relay, signer};
use madad_sound::Side;
use serde_json::{Value, json};
use tokio::io::DuplexStream;

/// A US cent in millionths of a dollar.
const CENT: u64 = 10_000;
/// The trial in small: a hundredth of its money. The look has 6 cents, everything else 10.
const LOOK: u64 = 6;
const REST: u64 = 10;

/// It translates every line it is asked for, and counts them.
async fn translates(Of(asked): Of<Arc<AtomicU64>>, _raw: String) -> String {
    asked.fetch_add(1, Ordering::SeqCst);
    json!({"content": [{"type": "text", "text": "We will send 4000 pieces in March"}], "stop_reason": "end_turn",
           "usage": {"input_tokens": 300, "cache_read_input_tokens": 700, "cache_creation_input_tokens": 0, "output_tokens": 25}})
    .to_string()
}

/// A call with a file, in which the look may cost [`LOOK`] and a model translates too. And how many lines it translated.
async fn trial() -> (World, Arc<AtomicU64>) {
    let model = Arc::new(Model {
        knows: Box::new(|_| total_of("t-website")),
        takes_ms: AtomicU64::new(5),
        asked: Mutex::default(),
        writes: Mutex::new(Box::new(|_| None)),
        wrote_for: Mutex::default(),
    });
    let translated = Arc::new(AtomicU64::new(0));
    let model_at = listen(axum::Router::new().route("/v1/messages", post(answer)).with_state(model.clone())).await;
    let translator_at = listen(axum::Router::new().route("/v1/messages", post(translates)).with_state(translated.clone())).await;
    let files = Arc::new(Files::default());
    let files_at = listen(axum::Router::new().route("/api/internal/madad/calls/pack", post(give)).with_state(files.clone())).await;

    let mut config = RelayConfig::built_in();
    config.calls.enabled = true;
    config.calls.keys = vec![signer().public()];
    let config = Arc::new(Shared::new(config));
    let mut rows = switches();
    rows["asks"]["first_look"]["most_cents"] = json!(LOOK);
    rows["asks"]["first_look"]["keeps_cents"] = json!(REST);
    rows["asks"]["translation"] = json!({"models": ["claude-sonnet-5-6"], "timeout_ms": 3_000, "most_asks": 100, "most_cents": 5});
    let rows = serde_json::from_value(rows).expect("rows");

    let (engine, bills) = (Arc::new(Engine::default()), Arc::new(Bills::default()));
    let kit = Arc::new(Kit::at(&model_at, config.clone(), bills.clone()).with_help_me(true));
    kit.take_key(Some(Secret::new(KEY)));
    kit.take_rows(&rows);
    let translator = Arc::new(Translator::at(&translator_at, config.clone(), bills.clone()));
    translator.take_key(Some(Secret::new(KEY)));
    translator.take_rows(&rows);
    let calls = Calls::with_models(config.clone(), "echoledger", engine.clone(), kit.clone(), translator);
    calls.fetch_packs(Arc::new(InternalApi::new(&files_at, vec![Secret::new(SECRET)]).unwrap()));
    files.has(&pack("p_james", 5_000));
    (World { relay: Relay { calls, config, engine }, kit, model, files, bills }, translated)
}

fn paid(world: &World, kind: &str) -> u64 {
    world.bills.0.lock().unwrap().iter().filter(|bill| bill.kind == kind).map(|bill| bill.micro_usd).sum()
}

fn told<'a>(came: &'a [Value], what: &str) -> Vec<&'a Value> {
    came.iter().filter(|message| message["type"] == what).map(|message| &message["state"]).collect()
}

/// What one more question could cost at the most, in millionths of a dollar: as the last one that was asked, with so many lines more as it
/// has room for (there are never more than forty before the new one) and its longest answer, all of it written into the cache.
fn most_for_one_more(world: &World) -> u64 {
    const A_LINE: u64 = 120;
    let asked = world.model.asked.lock().unwrap();
    let last = asked.last().expect("a question");
    let answer = serde_json::from_str::<Value>(last).expect("JSON")["max_tokens"].as_u64().expect("its longest answer");
    let more_lines = 41_u64.saturating_sub(last.matches(r#"\"side\""#).count() as u64);
    u64::from(assist_relay::text::upper_tokens(last)) * 5 / 2 + answer * 10 + more_lines * A_LINE
}

/// It ends when what is left is less than one more question could cost, not before, and it never costs a cent more than it has.
fn had_all_of_its_money(world: &World) {
    let (cost, more) = (paid(world, "first_look"), most_for_one_more(world));
    println!("{cost} of {} for {} questions, and {more} at the most for one more", LOOK * CENT, world.model.times());
    assert!(cost <= LOOK * CENT && cost + more > LOOK * CENT, "{cost} for {} questions, and {more} for one more", world.model.times());
    assert!(more < LOOK * CENT / 2, "a question for {more} says nothing about the end");
}

/// What comes until all of it is there. A slow machine gets ten seconds.
async fn until(app: &mut App<DuplexStream>, came: &mut Vec<Value>, is_there: impl Fn(&[Value]) -> bool) {
    for _ in 0..100 {
        if is_there(came) {
            return;
        }
        came.extend(app.stay(Duration::from_millis(100)).await);
    }
    panic!("it did not come: {came:?}");
}

/// Prices, one after the other, until the look has no money for one more. All that came meanwhile. Some of the lines behind it would
/// cost less than the one that found no money: nobody is asked about them either, and the app hears "off" one time.
async fn until_it_looks_no_more(world: &World, app: &mut App<DuplexStream>) -> Vec<Value> {
    let mut came = Vec::new();
    for n in 1..=200 {
        say_price(app, n, 7_000 + n).await;
        came.extend(app.stay(Duration::from_millis(40)).await);
        if !told(&came, "looks").is_empty() {
            // The answers that are on their way.
            until(app, &mut came, |_| world.bills.0.lock().unwrap().len() >= world.model.times()).await;
            came.extend(app.stay(4 * A_MOMENT).await);
            let asked = world.model.times();
            for n in 261..=264 {
                say_price(app, n, if n % 2 == 0 { n } else { 700 + n }).await;
                came.extend(app.stay(A_MOMENT).await);
            }
            assert_eq!((world.model.times(), told(&came, "looks")), (asked, vec![&json!("off")]));
            return came;
        }
    }
    panic!("it still looks after {} questions and {} millionths", world.model.times(), paid(world, "first_look"));
}

#[tokio::test]
async fn when_the_money_of_the_look_is_over_only_the_look_ends() {
    let (world, translated) = trial().await;
    let mut app = world.call(&CallClaims { cents: Some(LOOK + REST), ..james() }).await;
    let came = until_it_looks_no_more(&world, &mut app).await;

    had_all_of_its_money(&world);
    let (asked, cost) = (world.model.times(), paid(&world, "first_look"));
    // The app hears it one time, and the checks are not over: no word of a pause.
    assert_eq!(told(&came, "looks"), [&json!("off")]);
    assert!(told(&came, "checks").is_empty(), "{came:?}");

    // Another price than the one of the file: code alone sees it, and nobody is asked.
    say_price(&mut app, 291, 7_900).await;
    let came = cards(&app.stay(A_MOMENT).await);
    assert!(came.iter().any(|card| said(card) == Some(7_900)), "{came:?}");
    assert_eq!((world.model.times(), paid(&world, "first_look")), (asked, cost));

    // The second ear hears a line, and a line is translated.
    app.sounds(Side::Them, 0, 4_000).await;
    app.finish("them-400", 1_000, 3_000).await;
    app.job("translate", json!({"line_id": "them-400", "text": "ہم 4000 پیس مارچ میں بھیجیں گے", "from": "ur", "to": "en", "keep": []})).await;
    let mut came = Vec::new();
    let has = |came: &[Value], what: &str| came.iter().any(|message| message["type"] == "result" && message["of"] == what);
    until(&mut app, &mut came, |came| has(came, "ear2") && has(came, "translation")).await;
    came.extend(app.stay(A_MOMENT).await);
    assert_eq!((world.relay.engine.got().len(), translated.load(Ordering::SeqCst)), (1, 1));
    assert!(told(&came, "looks").is_empty() && told(&came, "checks").is_empty(), "{came:?}");
}

/// The money of everything else is never the look's: a ticket that has no more than that brings no look, and all the rest goes on.
#[tokio::test]
async fn a_look_never_takes_what_is_for_the_others() {
    let (world, _) = trial().await;
    let mut app = world.call(&CallClaims { cents: Some(REST), ..james() }).await;
    say_price(&mut app, 1, 7_100).await;
    let came = app.stay(A_MOMENT).await;
    assert_eq!((world.model.times(), told(&came, "checks").len()), (0, 0));
    assert!(cards(&came).iter().any(|card| said(card) == Some(7_100)), "the code alone has a card for it: {came:?}");
    app.sounds(Side::Them, 0, 4_000).await;
    app.finish("them-100", 1_000, 3_000).await;
    app.stay(Duration::from_millis(600)).await;
    assert_eq!(world.relay.engine.got().len(), 1);
}

/// The other way round: what the look may cost in a call is the same with money for much more. And it does not begin anew when the
/// app comes back.
#[tokio::test]
async fn more_money_of_the_call_gives_the_look_no_more() {
    let (world, _) = trial().await;
    let mut app = world.call(&CallClaims { cents: Some(1_000), ..james() }).await;
    until_it_looks_no_more(&world, &mut app).await;
    had_all_of_its_money(&world);
    let (asked, cost) = (world.model.times(), paid(&world, "first_look"));

    drop(app);
    tokio::time::sleep(Duration::from_millis(1_100)).await;
    let mut app = world.relay.open(&hearing::number(2, CallClaims { cents: Some(1_000), ..james() })).await.expect("its place");
    assert_eq!(app.next().await["looks"], "off", "who comes back hears it in the first message");
    say_price(&mut app, 295, 8_100).await;
    app.stay(A_MOMENT).await;
    assert_eq!((world.model.times(), paid(&world, "first_look")), (asked, cost));
}
