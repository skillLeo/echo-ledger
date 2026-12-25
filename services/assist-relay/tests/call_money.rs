//! The money of a captioned call: it is set aside before a clip leaves, and past a limit no clip leaves. Here: listening again and
//! its judge. The engines only pretend and take what their price list says.

mod stage;

use futures_util::future::join_all;
use madad_engines::registry;
use serde_json::{Value, json};

use stage::{AGAIN, App, Relay, Says, relay_with, says};

const FOUR: &str = "We can deliver 4000 pieces in March.";
const EIGHT: &str = "We can deliver 8000 pieces in March.";

/// What the listens of a call cost at the most, in millionths of a US dollar: everything after ear 2's own clip.
fn spent(relay: &Relay) -> u64 {
    let asked = relay.stage.asked();
    let engines: u64 = asked
        .iter()
        .filter(|asked| asked.engine != "mai-2.5" || asked.clip_ms > 2_600)
        .map(|asked| {
            let info = registry::info(asked.engine).expect("an engine");
            info.price.sound_cost(asked.clip_ms, asked.names.len())
        })
        .sum();
    engines + relay.stage.judged().len() as u64 * 1_000
}

/// Ear 2 hears another number each time, and nobody ever agrees: the dearest call there is.
fn never_agrees(relay: &Relay) {
    relay.stage.does("mai-2.5", says(300, EIGHT));
    relay.stage.does(
        "gpt-transcribe",
        says(300, "We can deliver 80 pieces in March."),
    );
    relay.stage.judge_says(200, Says::CannotTell);
}

#[tokio::test(start_paused = true)]
async fn a_call_full_of_doubts_never_costs_more_than_its_limit_and_its_captions_go_on() {
    let relay = relay_with(|config| config.again.usd_per_call = 0.05);
    never_agrees(&relay);
    let mut app = App::new(&relay, AGAIN).await;
    let mut after = Vec::new();
    for _ in 0..40 {
        app.line(FOUR, "en", "").await;
        app.pass(7_000).await;
        assert_eq!(app.states().last().unwrap().1, "ask");
        after.push(app.states().last().unwrap().0);
        app.seen.clear();
    }
    assert!((1..=50_000).contains(&spent(&relay)), "{}", spent(&relay));
    assert!(after[39] <= 500, "no money, no waiting: {after:?}");
    let codes: Vec<&str> = app.told.iter().map(|(code, _)| code.as_str()).collect();
    assert_eq!(codes, ["no_more_tries"], "said once in a call");
    assert!(!app.told[0].1.is_empty());
    let clips = relay.stage.asked().len();
    assert!(clips >= 40, "ear 2 went on hearing every line: {clips}");
}

#[tokio::test(start_paused = true)]
async fn three_calls_at_once_never_cost_more_than_the_limit_of_a_day() {
    let relay = relay_with(|config| {
        config.again.usd_per_day = 0.05;
        config.calls.calls_per_user = 3;
    });
    never_agrees(&relay);
    let calls = ["c-1", "c-2", "c-3"].map(|call| {
        let relay = &relay;
        async move {
            let mut app = App::in_call(relay, AGAIN, call).await;
            for _ in 0..15 {
                app.line(FOUR, "en", "").await;
                app.pass(3_000).await;
            }
            app.told.len()
        }
    });
    let told = join_all(calls).await;
    assert_eq!(told, [1, 1, 1], "each of them is told once");
    assert!((1..=50_000).contains(&spent(&relay)), "{}", spent(&relay));
}

#[tokio::test(start_paused = true)]
async fn one_person_with_many_calls_leaves_the_money_of_all_others_alone() {
    let relay = relay_with(|config| {
        config.again.usd_per_call = 0.05;
        config.again.usd_per_person = 0.10;
        config.again.usd_per_day = 5.0;
    });
    never_agrees(&relay);
    for call in ["c-1", "c-2", "c-3", "c-4", "c-5", "c-6"] {
        let mut app = App::of(&relay, AGAIN, call, "user-1").await;
        for _ in 0..12 {
            app.line(FOUR, "en", "").await;
            app.pass(7_000).await;
        }
    }
    let first = spent(&relay);
    assert!((50_000..=100_000).contains(&first), "{first}");

    let mut other = App::of(&relay, AGAIN, "c-7", "user-2").await;
    other.line(FOUR, "en", "").await;
    other.pass(7_000).await;
    assert!(spent(&relay) > first, "this one is listened to");
    assert!(other.told.is_empty(), "{:?}", other.told);
}

/// One line with hundreds of facts in it, as only a broken or hostile app sends it.
#[tokio::test(start_paused = true)]
async fn a_line_full_of_open_facts_starts_no_more_than_a_few_listens_and_one_clip() {
    let relay = relay_with(|config| config.again.usd_per_call = 5.0);
    never_agrees(&relay);
    let mut app = App::new(&relay, AGAIN).await;
    app.line(FOUR, "en", "").await;
    app.pass(7_000).await;
    let before = relay.stage.asked().len();
    let mut line = app.now_shown().clone();
    let fact = line["facts"][0].clone();
    let many: Vec<Value> = (0..60)
        .map(|n| {
            let mut fact = fact.clone();
            fact["id"] = json!(format!("{}/x{n}", line["id"].as_str().unwrap()));
            fact["state"] = json!("checking");
            fact
        })
        .collect();
    line["facts"] = json!(many);
    let settled = json!({"v": 1, "seq": 900, "type": "line.settled", "call": "c-1", "at_ms": app.at_ms(), "data": {"line": line}});
    app.send(&settled).await;
    app.quiet(7_000).await;
    let listens = relay.stage.asked().len() - before;
    assert!((1..=4 * 2).contains(&listens), "{listens}");
}
