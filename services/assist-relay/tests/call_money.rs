//! The money of a call: whatever the engines and the judge are asked, and however much at once, it never costs more than the
//! server's ticket names. When it is gone the user is told once, and the captions go on. The engines and the judge only
//! pretend, at their real prices, and the clock is the test's own.

mod stage;

use std::sync::Arc;
use std::time::Duration;

use assist_relay::hearing::money::Money;
use assist_relay::hearing::numbers::Job;
use assist_relay::hearing::ticket::CallClaims;
use futures_util::future::join_all;
use madad_engines::price::Rate;
use madad_engines::{Ask, Clip, EngineError, Info, registry};
use madad_sound::Side;
use serde_json::json;
use tokio::time::timeout;

use stage::{AGAIN, App, CALL, EAR2, Pretends, Relay, Says, Stage, claims, fails, relay, relay_without_keys, says};

const FOUR: &str = "We can deliver 4000 pieces in March.";
const EIGHT: &str = "We can deliver 8000 pieces in March.";
/// Nothing in it that could be wrong and cost money.
const PLAIN: &str = "Good morning to all of you.";
const USED_UP: &str = "The checks for this call are used up. Captions continue.";
/// A US cent in millionths of a dollar.
const CENT: u64 = 10_000;
/// 2.5 seconds with MAI-Transcribe: three whole ones at 0.54 US dollars an hour.
const CLIP: u64 = 450;

fn engine(stage: &Arc<Stage>) -> Pretends {
    Pretends {
        info: registry::info("mai-2.5").expect("an engine"),
        stage: Arc::clone(stage),
    }
}

fn clip() -> Clip {
    Clip::new(vec![1_i16; 40_000])
}

fn with_cents(cents: Option<u64>, call: &str) -> CallClaims {
    CallClaims {
        cents,
        ..claims(AGAIN, call, "user-1")
    }
}

fn number(n: u64, claims: CallClaims) -> CallClaims {
    CallClaims {
        n,
        jti: format!("t-{n}"),
        ..claims
    }
}

/// What everything cost that left the relay, at the list prices. The judge that pretends says 1,000 for a question.
fn spent(relay: &Relay) -> u64 {
    let clips = relay.stage.asked();
    let clips = clips.iter().map(|asked| {
        let info = registry::info(asked.engine).expect("an engine");
        info.price.sound_cost(asked.clip_ms, asked.names.len())
    });
    clips.sum::<u64>() + relay.stage.judged().len() as u64 * 1_000
}

/// Every engine hears another number, and nobody ever agrees: the dearest call there is.
fn never_agrees(relay: &Relay) {
    relay.stage.does("mai-2.5", says(300, EIGHT));
    relay.stage.does(
        "gpt-transcribe",
        says(300, "We can deliver 80 pieces in March."),
    );
    relay.stage.judge_says(200, Says::CannotTell);
}

fn codes(app: &App) -> Vec<&str> {
    app.told.iter().map(|(code, _)| code.as_str()).collect()
}

/// How many lines the windows have, with the words of the live engine.
fn captions(app: &App) -> usize {
    let mut ids: Vec<&str> = (app.seen.iter())
        .filter(|(_, message)| message["type"] == "line.final")
        .filter_map(|(_, message)| message.pointer("/data/line/id")?.as_str())
        .collect();
    ids.sort_unstable();
    ids.dedup();
    ids.len()
}

// ---- One purse for everything ----

#[tokio::test(start_paused = true)]
async fn a_thousand_clips_one_by_one_or_all_at_once_never_cost_more_than_the_ticket() {
    for at_once in [1, 3, 1_000] {
        let stage = Arc::new(Stage::default());
        stage.does("mai-2.5", says(300, EIGHT));
        let (engine, clip, money) = (engine(&stage), clip(), Money::of(5));
        let ask = Ask::new("en", &[]);
        for _ in 0..1_000 / at_once {
            join_all((0..at_once).map(|_| money.hear(Job::Ear2, &engine, &clip, &ask))).await;
            assert!(money.used() <= 5 * CENT, "{at_once}: {}", money.used());
        }
        money.hear(Job::Ear2, &engine, &clip, &ask).await;
        let fit = 5 * CENT / CLIP;
        assert_eq!(money.used(), fit * CLIP, "{at_once}");
        assert_eq!(stage.asked().len() as u64, fit, "{at_once}: what left");
        assert!(money.is_used_up(), "{at_once}");
    }
}

#[tokio::test(start_paused = true)]
async fn an_engine_without_a_price_is_never_asked() {
    let known = registry::info("mai-2.5").expect("an engine");
    let mut info: Info = *known;
    info.price.rate = Rate::per_hour(0);
    let stage = Arc::new(Stage::default());
    stage.does("mai-2.5", says(300, EIGHT));
    let engine = Pretends {
        info: Box::leak(Box::new(info)),
        stage: Arc::clone(&stage),
    };
    let money = Money::of(50);
    let told = money
        .hear(Job::Ear2, &engine, &clip(), &Ask::new("en", &[]))
        .await;
    assert_eq!(
        (told.sent, told.answer.err()),
        (false, Some(EngineError::Off))
    );
    assert_eq!(stage.asked(), []);
    assert_eq!(money.used(), 0);
    assert!(!money.is_used_up(), "the others still hear");
}

#[tokio::test(start_paused = true)]
async fn a_clip_that_left_without_an_answer_stays_paid_and_one_that_never_left_costs_nothing() {
    let stage = Arc::new(Stage::default());
    let (engine, clip, money) = (engine(&stage), clip(), Money::of(5));
    let ask = Ask::new("en", &[]);
    stage.does("mai-2.5", fails(0, EngineError::Off));
    assert!(!money.hear(Job::Ear2, &engine, &clip, &ask).await.sent);
    assert_eq!(money.used(), 0);

    stage.does("mai-2.5", fails(300, EngineError::Network));
    assert!(money.hear(Job::Ear2, &engine, &clip, &ask).await.sent);
    assert_eq!(money.used(), CLIP, "nobody knows whether it is billed");

    // The line is taken back while the engine has its sound.
    stage.does("mai-2.5", says(5_000, EIGHT));
    let given_up = timeout(
        Duration::from_millis(100),
        money.hear(Job::Ear2, &engine, &clip, &ask),
    )
    .await;
    assert!(given_up.is_err());
    assert_eq!(money.used(), 2 * CLIP);
}

// ---- In a call ----

#[tokio::test(start_paused = true)]
async fn when_the_money_is_gone_the_user_is_told_once_and_the_captions_go_on() {
    let relay = relay();
    never_agrees(&relay);
    let mut app = App::with(&relay, CALL, with_cents(Some(1), CALL)).await;
    for _ in 0..25 {
        app.line(FOUR, "en", "").await;
        app.pass(7_000).await;
    }
    let all = spent(&relay);
    assert!((CENT / 2..=CENT).contains(&all), "{all}");
    assert_eq!(app.told, [("no_money".to_owned(), USED_UP.to_owned())]);
    assert_eq!(captions(&app), 25, "every line is there");

    let before = relay.stage.asked().len();
    app.line(FOUR, "en", "").await;
    app.pass(7_000).await;
    assert_eq!(relay.stage.asked().len(), before, "nothing leaves any more");
    assert_eq!(app.now_shown()["heard"]["text"], FOUR);
}

#[tokio::test(start_paused = true)]
async fn three_calls_of_one_person_each_stay_inside_their_own_ticket() {
    let relay = stage::relay_with(|config| config.calls.calls_per_user = 3);
    never_agrees(&relay);
    let calls = ["c-1", "c-2", "c-3"].map(|call| {
        let relay = &relay;
        async move {
            let mut app = App::with(relay, call, with_cents(Some(1), call)).await;
            for _ in 0..20 {
                app.line(FOUR, "en", "").await;
                app.pass(3_000).await;
            }
            (codes(&app).join(" "), captions(&app))
        }
    });
    for told in join_all(calls).await {
        assert_eq!(told, ("no_money".to_owned(), 20));
    }
    let all = spent(&relay);
    assert!((CENT..=3 * CENT).contains(&all), "{all}");
}

#[tokio::test(start_paused = true)]
async fn a_ticket_that_names_no_money_buys_nothing() {
    for cents in [None, Some(0)] {
        let relay = relay();
        never_agrees(&relay);
        let mut app = App::with(&relay, CALL, with_cents(cents, CALL)).await;
        for _ in 0..3 {
            app.line(FOUR, "en", "").await;
            app.pass(7_000).await;
        }
        assert_eq!(relay.stage.asked(), [], "{cents:?}");
        assert_eq!(relay.stage.judged(), [], "{cents:?}");
        assert_eq!(codes(&app), ["no_money"], "{cents:?}");
        assert_eq!(captions(&app), 3, "{cents:?}");
    }
}

#[tokio::test(start_paused = true)]
async fn a_newer_ticket_brings_the_checks_back_only_with_more_money() {
    let relay = relay();
    never_agrees(&relay);
    let mut app = App::with(&relay, CALL, with_cents(Some(1), CALL)).await;
    for _ in 0..25 {
        app.line(FOUR, "en", "").await;
        app.pass(7_000).await;
    }
    let before = spent(&relay);
    app.renew(&number(2, with_cents(Some(1), CALL))).await;
    app.line(FOUR, "en", "").await;
    app.pass(7_000).await;
    assert_eq!(
        spent(&relay),
        before,
        "the same amount is for the same call"
    );
    assert_eq!(codes(&app), ["no_money"]);

    app.renew(&number(3, with_cents(Some(3), CALL))).await;
    app.pass(2_000).await;
    app.line(FOUR, "en", "").await;
    app.pass(7_000).await;
    assert_eq!(codes(&app), ["no_money", "resumed"]);
    assert!(spent(&relay) > before);
    assert!(spent(&relay) <= 3 * CENT);
}

/// While the money is gone the relay takes no sound. The first piece that it takes again is in time, and all the same the
/// sound before it is lost and was no quiet: a line that has its first word there is given to nobody.
#[tokio::test(start_paused = true)]
async fn a_line_that_began_before_the_checks_came_back_reaches_no_engine() {
    let relay = relay();
    never_agrees(&relay);
    let mut app = App::with(&relay, CALL, with_cents(Some(1), CALL)).await;
    for _ in 0..25 {
        app.line(FOUR, "en", "").await;
        app.pass(7_000).await;
    }
    assert_eq!(codes(&app), ["no_money"]);
    // Between two of the relay's own moments: the checks come back at the next one, and no piece comes just then.
    app.pass(50).await;
    app.renew(&number(2, with_cents(Some(3), CALL))).await;
    let voice = app.voice.clone();
    while codes(&app).len() < 2 {
        let from = app.at_ms().next_multiple_of(100);
        app.piece(Side::Them, from, &voice).await;
        app.pass(100).await;
    }
    let (asked, told) = (relay.stage.asked().len(), app.no_clip.len());
    let from = app.at_ms().next_multiple_of(100);
    for n in 0..15 {
        app.piece(Side::Them, from + n * 100, &voice).await;
        app.pass(100).await;
    }
    let words: Vec<_> = FOUR.split_whitespace().map(|word| json!({"text": word, "conf": 0.97})).collect();
    // The live engine heard its first word, and puts the start of the line a little inside of it.
    let line = json!({"side": "them", "ear_line": from + 10, "start_ms": from + 10, "end_ms": from + 1_200, "text": FOUR, "words": words, "conf": 0.9, "lang": "en"});
    app.put("end", line).await;
    app.pass(3_000).await;
    assert_eq!(app.no_clip[told..], ["gap"]);
    assert_eq!(relay.stage.asked().len(), asked);
}

/// The money is gone, and then the ticket loses its sound too: nothing is on, and nobody says so.
#[tokio::test(start_paused = true)]
async fn the_checks_are_on_again_only_when_the_ticket_allows_the_sound() {
    let relay = relay();
    never_agrees(&relay);
    let mut app = App::with(&relay, CALL, with_cents(Some(1), CALL)).await;
    for _ in 0..25 {
        app.line(FOUR, "en", "").await;
        app.pass(7_000).await;
    }
    assert_eq!(codes(&app), ["no_money"]);
    let without_sound = CallClaims {
        cents: Some(1),
        ..claims(&["checks"], CALL, "user-1")
    };
    app.renew(&number(2, without_sound)).await;
    app.pass(5_000).await;
    assert_eq!(codes(&app), ["no_money"]);
    app.renew(&number(3, with_cents(Some(3), CALL))).await;
    app.pass(2_000).await;
    assert_eq!(codes(&app), ["no_money", "resumed"]);
}

/// Our user picks another person in the middle of a call, again and again: every choice comes with a ticket of its own, and
/// all of them together pay for one call.
#[tokio::test(start_paused = true)]
async fn another_persons_file_brings_no_second_amount() {
    let relay = relay();
    never_agrees(&relay);
    let mut app = App::with(&relay, CALL, with_cents(Some(1), CALL)).await;
    let mut newest = with_cents(Some(1), CALL);
    for n in 0..30_u64 {
        if n % 3 == 2 {
            let (choice, file) = (1 + n.div_ceil(3), ["p_1", "p_2"][usize::from(n % 2 == 0)]);
            newest = CallClaims {
                file_id: Some(file.into()),
                file_v: Some(choice),
                ..number(choice, with_cents(Some(1), CALL))
            };
            app.renew(&newest).await;
            let state = json!({"state": "live", "checks": "on", "file_id": file});
            let state = json!({"type": "call.state", "call": app.record, "at_ms": app.at_ms(), "data": state});
            app.send(&state).await;
        }
        app.line(FOUR, "en", "").await;
        app.pass(7_000).await;
        assert!(spent(&relay) <= CENT, "line {n}: {}", spent(&relay));
    }
    assert!(relay.calls.may_have_file(&newest));
    assert!(spent(&relay) >= CENT / 2, "{}", spent(&relay));
    assert_eq!(codes(&app), ["no_money"], "once, not for each file");
    assert_eq!(captions(&app), 30, "every line is there");
}

/// The third ear at OpenAI is paid by the second of sound: US$0.27 an hour of it, with no shortest length. All of it is in the money of the
/// call, also a clip that came too late, and when that is used up nobody gets another one.
#[tokio::test(start_paused = true)]
async fn an_hour_of_sound_at_openai_takes_27_cents_from_the_money_of_the_call() {
    let price = registry::info("gpt-transcribe").expect("an engine").price;
    assert_eq!(price.sound_cost(3_600_000, 0), 270_000, "millionths of a US dollar for an hour");
    assert_eq!(price.sound_cost(3_600_000, 0), 10 * price.sound_cost(360_000, 0));
    let relay = relay_without_keys();
    relay.keys(&["openai"]);
    relay.stage.does("gpt-transcribe", says(300, FOUR));
    let mut app = App::with(&relay, CALL, with_cents(Some(1), CALL)).await;
    for _ in 0..60 {
        app.line(FOUR, "en", "").await;
        app.pass(7_000).await;
    }
    let clips = relay.stage.asked();
    assert!(clips.iter().all(|asked| asked.engine == "gpt-transcribe"));
    let sound: u64 = clips.iter().map(|asked| asked.clip_ms).sum();
    let paid = sound * 270_000 / 3_600_000;
    assert!((CENT * 9 / 10..=CENT).contains(&paid), "one cent is {CENT}, the clips cost {paid}");
    assert_eq!(codes(&app), ["no_money"]);
    assert_eq!(captions(&app), 60, "every line is there");
}

/// A judge costs up to 3.4 cents, and most of that comes back. Without the money for it the clips are still heard.
#[tokio::test(start_paused = true)]
async fn a_judge_is_asked_only_when_its_highest_price_fits() {
    for (cents, judged) in [(3, 0), (50, 1)] {
        let relay = relay();
        let (fifteen, fifty) = (
            "I can pay fifteen percent first.",
            "I can pay fifty percent first.",
        );
        relay.stage.does("mai-2.5", says(600, fifty));
        relay.stage.does("gpt-transcribe", says(700, fifteen));
        relay.stage.judge_says(300, Says::Reading("fifteen"));
        let mut app = App::with(&relay, CALL, with_cents(Some(cents), CALL)).await;
        app.line(fifteen, "en", "").await;
        app.pass(10_000).await;
        assert_eq!(relay.stage.judged().len(), judged, "{cents} cents");
        let who = relay.stage.who();
        assert!(who.contains(&"gpt-transcribe"), "{cents} cents: {who:?}");
        let (_, last) = app.states().last().expect("a state").clone();
        assert_eq!(last, if judged == 0 { "ask" } else { "clear" });
        assert_eq!(app.told, [], "{cents} cents");
    }
}

#[tokio::test(start_paused = true)]
async fn the_last_part_of_the_money_is_for_lines_with_a_fact() {
    let relay = relay();
    relay.stage.does("mai-2.5", says(300, PLAIN));
    let claims = CallClaims {
        cents: Some(1),
        ..claims(EAR2, CALL, "user-1")
    };
    let mut app = App::with(&relay, CALL, claims).await;
    app.line(PLAIN, "en", "").await;
    app.pass(7_000).await;
    assert_eq!(relay.stage.who(), ["mai-2.5"], "there is enough for all");
    relay.stage.does("mai-2.5", says(300, FOUR));
    let mut lines = 1;
    while spent_by(lines) <= CENT * 4 / 5 {
        app.line(FOUR, "en", "").await;
        app.pass(7_000).await;
        lines += 1;
    }
    relay.stage.who();
    app.no_clip.clear();

    app.line(PLAIN, "en", "").await;
    app.pass(7_000).await;
    assert_eq!(relay.stage.who(), [] as [&str; 0]);
    assert_eq!(app.no_clip, ["saving"], "the app need not wait for it");
    app.line(FOUR, "en", "").await;
    app.pass(7_000).await;
    assert_eq!(relay.stage.who(), ["mai-2.5"]);
    assert_eq!(app.told, [], "nothing is used up yet");
}

/// What so many lines cost that one engine heard once.
fn spent_by(lines: u64) -> u64 {
    lines * CLIP
}
