//! A kind of card that is switched off (docs/MADAD_API.md, "MM-07a"): the ticket names it, and the call shows none of that kind and no
//! sentence for one. Everything else stays. The promise and the rule that are switched off are in `checks_rules.rs`, the green card is
//! in `agreed.rs`. The server and the model only pretend, on 127.0.0.1. All words, names and numbers here are invented.

mod checks;
mod common;
mod hearing;

use std::time::Duration;

use assist_relay::hearing::ticket::CallClaims;
use checks::{A_MOMENT, World, cards, james, pack, price, said, say_price, story, total_of};
use hearing::{App, number, signed};
use serde_json::{Value, json};
use tokio::io::DuplexStream;
use tokio::time::Instant;

/// However busy this machine is, by then it is there.
const AT_LAST: Duration = Duration::from_secs(20);

/// The whole story, once with everything and once for each kind that it has: exactly this kind is missing, with its sentences.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn the_same_call_has_every_card_but_those_that_are_switched_off() {
    let cities = |state: &mut Value| (state["sides"]["me"]["city"], state["sides"]["them"]["city"]) = (json!("riyadh"), json!("london"));
    let with = |lang: &'static str, off: &[u64]| tokio::spawn(story::play_with(lang, cities, true, (!off.is_empty()).then(|| json!(off))));
    for (lang, kinds) in [("en", vec![vec![1], vec![2], vec![4], vec![8]]), ("ar", vec![vec![1, 8]]), ("ur", vec![vec![2, 4]])] {
        let (all, plays) = (with(lang, &[]), kinds.iter().map(|off| with(lang, off)).collect::<Vec<_>>());
        let all = all.await.expect("the story");
        assert_eq!(all.sentences_for().difference(&all.ids()).count(), 0);
        for (off, played) in kinds.iter().zip(plays) {
            let played = played.await.expect("the story");
            for check in 1..=9 {
                let (shown, now) = (all.came(check..=check), played.came(check..=check));
                if off.contains(&check) {
                    assert!(shown.iter().any(Value::is_object), "{lang}: the story has no card {check}");
                    assert_eq!(now, Vec::<Value>::new(), "{lang}: {check} is off");
                } else {
                    assert_eq!(now, shown, "{lang}: {off:?} is off, and {check} is another one");
                }
            }
            // The card of the rule stays. One number, one card: without check 1 it has no second line with the agreed price.
            let of_the_rule = |played: &story::Played| played.private().iter().map(|card| json!([card["check"], card["why"]["line_id"], card["vars"]["now"]["value"], card["vars"]["agreed"]["value"]])).collect::<Vec<_>>();
            assert_eq!(of_the_rule(&all), [json!([6, "them-5", 4_000, 5_000])], "{lang}");
            assert_eq!(of_the_rule(&played), [json!([6, "them-5", 4_000, if off.contains(&1) { None } else { Some(5_000) }])], "{lang}: {off:?} is off");
            assert_eq!(played.sentences_for().difference(&played.ids()).collect::<Vec<_>>(), Vec::<&String>::new(), "{lang}: a sentence without its card");
        }
    }
}

/// They count the app as included for the agreed price of the website, and it has a price of its own in the file.
#[tokio::test]
async fn extra_work_that_is_switched_off_has_no_card() {
    for (quiet, checks) in [(None, vec![3]), (Some(json!([3])), vec![]), (Some(json!([1, 2])), vec![3])] {
        // Nobody has this card today, so the test asks for it.
        let world = World::with_days_off(|_| {
            let mut look = total_of("t-website");
            look["includes"] = json!(["t-app"]);
            look
        });
        let world = world.await;
        world.files.has(&pack("p_james", 5_000));
        let mut app = world.call(&CallClaims { quiet: quiet.clone(), ..james() }).await;
        let mut line = price(1, 5_000, "clear", 1);
        let text = "The website is 5,000 riyals with the mobile app.";
        (line["heard"]["text"], line["shown"]["text"], line["facts"][0]["in_shown"]) = (json!(text), json!(text), json!([15, 27]));
        app.say("line.settled", json!({"line": line})).await;
        let (end, mut came) = (Instant::now() + AT_LAST, Vec::new());
        while (world.model.times() == 0 || world.is_asked()) && Instant::now() < end {
            came.extend(app.stay(Duration::from_millis(10)).await);
        }
        came.extend(app.stay(A_MOMENT * 2).await);
        assert_eq!(cards(&came).iter().map(|card| card["check"].as_u64().unwrap_or_default()).collect::<Vec<_>>(), checks, "{quiet:?}: {came:?}");
        assert_eq!(came.iter().filter(|message| message["of"] == "say").count(), checks.len(), "{quiet:?}");
    }
}

/// What the app is told of cards and sentences: the number and the price of a card, the reason of one that goes, or whose sentence it is.
fn told(messages: &[Value]) -> Vec<String> {
    let of = |message: &Value| {
        let (data, item) = (&message["data"], &message["data"]["item"]);
        Some(match message["of"].as_str()? {
            "card" => format!("card {} of {} at {}", item["check"], item["id"].as_str()?, said(item)?),
            "card_gone" => format!("{} goes: {}", data["id"].as_str()?, data["reason"].as_str()?),
            "say" => format!("sentence for {}", item["card_id"].as_str()?),
            "say_gone" => format!("sentence goes: {}", data["reason"].as_str()?),
            _ => return None,
        })
    };
    messages.iter().filter_map(of).collect()
}

/// All that comes for this price until the model has looked at it, and a moment more.
async fn say_and_hear(world: &World, app: &mut App<DuplexStream>, n: u32, riyals: u32) -> Vec<String> {
    let (asked, end, mut came) = (world.model.times(), Instant::now() + AT_LAST, Vec::new());
    say_price(app, n, riyals).await;
    while (world.model.times() == asked || world.is_asked()) && Instant::now() < end {
        came.extend(app.stay(Duration::from_millis(10)).await);
    }
    came.extend(app.stay(A_MOMENT * 2).await);
    told(&came)
}

/// A new ticket of the same call, which names these.
async fn with_ticket(app: &mut App<DuplexStream>, n: u64, quiet: Option<Value>) -> Vec<String> {
    app.say("ticket", json!({"token": signed(&CallClaims { quiet, ..number(n, james()) })})).await;
    told(&app.stay(A_MOMENT * 2).await)
}

/// Somebody switches it off while the call runs: it counts from the next ticket on, and the card that is open goes with its sentence.
#[tokio::test]
async fn in_the_middle_of_a_call_it_counts_from_the_next_ticket_on() {
    let world = World::simple().await;
    let mut app = world.call(&james()).await;
    // Until then nothing changes: nobody has told the call.
    assert_eq!(say_and_hear(&world, &mut app, 1, 5_600).await, ["card 1 of card-them-1-1 at 5600", "sentence for card-them-1-1"]);
    let gone = with_ticket(&mut app, 2, Some(json!([1]))).await;
    assert_eq!(gone, ["sentence goes: fact_changed", "card-them-1-1 goes: fact_changed"]);
    assert_eq!(with_ticket(&mut app, 3, Some(json!([1]))).await, Vec::<String>::new(), "the same once more says nothing");
    // Another price: check 1 is off, and check 2 is not.
    let next = say_and_hear(&world, &mut app, 2, 6_300).await;
    assert!(next.iter().all(|told| !told.starts_with("card 1 ")), "{next:?}");
    // On again: the next price has its card.
    with_ticket(&mut app, 4, None).await;
    let again = say_and_hear(&world, &mut app, 3, 7_700).await;
    assert!(again.iter().any(|told| told.starts_with("card 1 of ") && told.ends_with(" at 7700")), "{again:?}");
}

/// A price that breaks our user's rule and is another one than agreed has one card. When one of the two checks is switched off, the
/// card of the other one stands there, under the same id.
#[tokio::test]
async fn one_card_for_two_checks_goes_on_as_the_one_that_is_left() {
    let world = World::simple().await;
    let mut app = world.call(&james()).await;
    let first = say_and_hear(&world, &mut app, 1, 15_000).await;
    assert_eq!(first, ["card 6 of card-them-1-1 at 15000", "sentence for card-them-1-1"]);
    let left = with_ticket(&mut app, 2, Some(json!([6]))).await;
    assert_eq!(left.iter().filter(|told| told.starts_with("card")).collect::<Vec<_>>(), ["card 1 of card-them-1-1 at 15000"], "{left:?}");
    let left = with_ticket(&mut app, 3, Some(json!([1, 6]))).await;
    assert_eq!(left.iter().filter(|told| told.starts_with("card")).collect::<Vec<_>>(), ["card-them-1-1 goes: fact_changed"], "{left:?}");
    assert_eq!(say_and_hear(&world, &mut app, 2, 16_000).await, Vec::<String>::new());
}

/// What no relay knows, or nobody can read, changes nothing, and costs nobody the call.
#[tokio::test]
async fn a_list_with_other_things_in_it_changes_nothing() {
    for (quiet, has_card) in [(json!([7, 0, 10, 99, 300, -1, 1.5, "1", null, [1]]), true), (json!("1"), true), (json!(null), true), (json!([99, 1]), false)] {
        let world = World::simple().await;
        let mut app = world.call(&CallClaims { quiet: Some(quiet.clone()), ..james() }).await;
        let came = say_and_hear(&world, &mut app, 1, 5_600).await;
        let all: &[&str] = if has_card { &["card 1 of card-them-1-1 at 5600", "sentence for card-them-1-1"] } else { &[] };
        assert_eq!(came, all, "{quiet}");
    }
}
