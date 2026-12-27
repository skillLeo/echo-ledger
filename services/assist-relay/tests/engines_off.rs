//! The switches of the engines and their room at each company. An engine is switched off in the middle of a call, one after the
//! other until there is none: nothing stops, nothing more goes to it, and the app hears it once, when the last one is gone.
//! And the transcripts of our customers, which run in the same accounts, always find their place there. The engines only
//! pretend; the clock is the test's own.

mod common;
mod hearing;
mod stage;

use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};
use std::time::Duration;

use assist_relay::config::RelayConfig;
use assist_relay::hearing::ears::Ears;
use assist_relay::hearing::keys::Engines;
use assist_relay::hearing::money::Money;
use assist_relay::hearing::numbers::Job;
use assist_relay::internal::ENGINE_ROWS_PATH;
use axum::http::Method;
use futures_util::future::join_all;
use madad_engines::engine::Pending;
use madad_engines::{Ask, Clip, ClipEngine, EngineError, Heard, Info, SetupError, registry};
use serde_json::{Value, json};
use tokio::time::{Instant, sleep, sleep_until, timeout};

use hearing::{SECOND, Server};
use stage::{AGAIN, App, EAR2, Relay, Says, relay, relay_without_keys, says};

/// The row for English in relay.toml, without AssemblyAI: that one has a test of its own.
const ROW: [&str; 4] = ["mai-2.5", "groq-whisper", "gpt-transcribe", "scribe-v3"];
const JUDGES: [&str; 2] = ["gemini-3.8-flash", "gpt-6.3-astra"];
const PLAIN: &str = "Good morning to all of you.";
const PAUSED: &str = "Checks are paused. Captions continue.";

/// What the server says while these are open: every company has room.
fn rows(open: &[&str]) -> Value {
    let companies = [
        "azure_mai",
        "openai",
        "elevenlabs",
        "groq",
        "echonova",
        "munsit",
        "gemini",
    ];
    let room = json!({"at_once": null, "streams": null, "a_minute": null, "a_day": null, "wait_seconds": 0});
    let engines = open.iter().map(|id| {
        let model = registry::info(id).expect("an engine").models[0];
        let row = json!({"enabled": true, "model": model, "timeout_ms": 4_000, "opted_out": true, "relays": 1});
        ((*id).to_owned(), row)
    });
    let engines: serde_json::Map<String, Value> = engines.collect();
    let companies = companies.map(|company| (company.to_owned(), room.clone()));
    let companies: serde_json::Map<String, Value> = companies.into_iter().collect();
    json!({"engines": engines, "models": {}, "companies": companies})
}

fn server_says(relay: &Relay, rows: Value) {
    let rows = serde_json::from_value(rows).expect("the server's answer");
    relay.ears.take_rows(rows);
}

/// How many lines the windows have.
fn captions(app: &App) -> usize {
    let mut ids: Vec<&str> = app
        .seen
        .iter()
        .filter(|(_, message)| message["type"] == "line.final")
        .filter_map(|(_, message)| message.pointer("/data/line/id")?.as_str())
        .collect();
    ids.sort_unstable();
    ids.dedup();
    ids.len()
}

// ---- The switch ----

#[tokio::test(start_paused = true)]
async fn each_engine_is_switched_off_in_a_call_nothing_stops_and_the_app_is_told_once() {
    let relay = relay();
    for id in ROW {
        relay.stage.does(id, says(300, PLAIN));
    }
    server_says(&relay, rows(&ROW));
    let mut app = App::new(&relay, EAR2).await;
    for off in 0..ROW.len() {
        server_says(&relay, rows(&ROW[off..]));
        app.line(PLAIN, "en", "").await;
        app.pass(3_000).await;
        assert_eq!(relay.stage.who(), [ROW[off]], "the next one hears");
        assert_eq!(app.told, [], "there is nothing to say yet");
    }

    server_says(&relay, rows(&[]));
    for _ in 0..3 {
        app.line(PLAIN, "en", "").await;
        app.pass(3_000).await;
        // The relay asks again and again, and hears the same.
        server_says(&relay, rows(&[]));
    }
    assert_eq!(relay.stage.who(), [] as [&str; 0]);
    assert_eq!(app.told, [("no_engine".to_owned(), PAUSED.to_owned())]);
    assert_eq!(captions(&app), 7, "every line is there");

    server_says(&relay, rows(&ROW[1..2]));
    app.pass(2_000).await;
    app.line(PLAIN, "en", "").await;
    app.pass(3_000).await;
    assert_eq!(relay.stage.who(), [ROW[1]]);
    let codes: Vec<&str> = app.told.iter().map(|(code, _)| code.as_str()).collect();
    assert_eq!(codes, ["no_engine", "resumed"]);
}

#[tokio::test(start_paused = true)]
async fn an_engine_that_goes_off_gets_nothing_more_of_a_line_that_is_being_heard() {
    let relay = relay();
    relay.stage.does("mai-2.5", says(5_000, PLAIN));
    relay.stage.does("groq-whisper", says(300, PLAIN));
    relay.stage.does("scribe-v3", says(300, PLAIN));
    server_says(&relay, rows(&ROW));
    let mut app = App::new(&relay, EAR2).await;
    app.line(PLAIN, "en", "").await;
    app.pass(300).await;
    assert_eq!(relay.stage.who(), ["mai-2.5"]);
    server_says(&relay, rows(&["mai-2.5", "scribe-v3"]));
    app.pass(2_500).await;
    assert_eq!(relay.stage.who(), ["scribe-v3"]);
    assert_eq!(app.told, []);
}

/// AssemblyAI learns from what it hears until the account says no. While the server does not say that this is done, no line
/// goes there, also when its row is on and its key is here. Then it is asked before Groq, whose clips of a day are soon over,
/// and Groq when it does not answer.
#[tokio::test(start_paused = true)]
async fn assemblyai_hears_a_line_only_once_its_training_is_off_and_then_before_whisper() {
    const TWO: [&str; 2] = ["assemblyai-sync", "groq-whisper"];
    for (text, lang) in [
        ("أقدر أدفع سبعة آلاف ريال", "ar"),
        ("أقدر أدفع سبعة آلاف ريال بعد launch", "ar"),
        ("میں سات ہزار ریال دے سکتا ہوں", "ur"),
        ("I can pay seven thousand riyals", "en"),
    ] {
        for (training_off, answers, asked) in [
            (false, TWO[1], &TWO[1..]),
            (true, TWO[0], &TWO[..1]),
            (true, TWO[1], &TWO[..]),
        ] {
            let relay = relay_without_keys();
            relay.keys(&["assemblyai", "groq"]);
            relay.stage.does(answers, says(400, text));
            let mut open = rows(&TWO);
            open["companies"]["assemblyai"] = open["companies"]["groq"].clone();
            open["engines"][TWO[0]]["opted_out"] = json!(training_off);
            server_says(&relay, open);
            let mut app = App::new(&relay, EAR2).await;
            app.line(text, lang, "").await;
            app.pass(5_000).await;
            assert_eq!(relay.stage.who(), asked, "{text}, off: {training_off}");
            assert_eq!(app.now_shown()["ear2"]["agrees"], true, "{text}");
        }
    }
}

/// The switch stays on, and what a clip would meet there is another thing than when the line began.
#[tokio::test(start_paused = true)]
async fn a_line_does_not_go_on_with_an_engine_whose_terms_have_changed() {
    for (what, now) in [
        ("opted_out", json!(false)),
        ("region", json!("elsewhere")),
        ("model", json!("another")),
        ("the region of the key", json!("elsewhere")),
    ] {
        let relay = relay();
        relay.stage.does("mai-2.5", says(5_000, PLAIN));
        relay.stage.does("scribe-v3", says(300, PLAIN));
        let mut open = rows(&["mai-2.5", "scribe-v3"]);
        server_says(&relay, open.clone());
        let mut app = App::new(&relay, EAR2).await;
        app.line(PLAIN, "en", "").await;
        app.pass(300).await;
        assert_eq!(relay.stage.who(), ["mai-2.5"]);
        if what == "the region of the key" {
            let keys =
                json!({"azure_mai": {"key": "a"}, "elevenlabs": {"key": "a", "region": now}});
            let keys = serde_json::from_value(json!({"keys": keys})).expect("keys");
            relay.ears.take_keys(keys);
        } else {
            open["engines"]["scribe-v3"][what] = now;
            server_says(&relay, open);
        }
        app.pass(6_000).await;
        assert_eq!(relay.stage.who(), [] as [&str; 0], "{what}");
        assert_eq!(captions(&app), 1, "{what}");
    }
}

/// The row is made again twice while a line is heard: first another company gets a new key, then the engine goes off. The line
/// still has the engine of the first row.
#[tokio::test(start_paused = true)]
async fn a_switch_reaches_an_engine_of_a_row_that_was_made_before_the_last_one() {
    for (is_off, asked) in [(false, &["scribe-v3"][..]), (true, &[])] {
        let relay = relay();
        relay.stage.does("mai-2.5", says(5_000, PLAIN));
        relay.stage.does("scribe-v3", says(300, PLAIN));
        server_says(&relay, rows(&["mai-2.5", "scribe-v3"]));
        let mut app = App::new(&relay, EAR2).await;
        app.line(PLAIN, "en", "").await;
        app.pass(300).await;
        assert_eq!(relay.stage.who(), ["mai-2.5"]);
        let keys = json!({"azure_mai": {"key": "b"}, "elevenlabs": {"key": "a"}});
        let keys = serde_json::from_value(json!({"keys": keys})).expect("keys");
        relay.ears.take_keys(keys);
        if is_off {
            server_says(&relay, rows(&["mai-2.5"]));
        }
        app.pass(6_000).await;
        assert_eq!(relay.stage.who(), asked, "off: {is_off}");
        assert_eq!(captions(&app), 1);
    }
}

#[tokio::test(start_paused = true)]
async fn a_judge_that_goes_off_while_a_fact_is_listened_to_is_not_asked() {
    let fifteen = "I can pay fifteen percent first.";
    let everybody = [&ROW[..], &JUDGES[..]].concat();
    let mut one_learns = rows(&everybody[..=ROW.len()]);
    one_learns["engines"][JUDGES[0]]["opted_out"] = json!(false);
    for (what, then, judged, last) in [
        ("nothing changes", rows(&everybody), 1, "clear"),
        ("both are off", rows(&ROW), 0, "ask"),
        (
            "one is off, and the other would learn",
            one_learns,
            0,
            "ask",
        ),
    ] {
        let relay = relay();
        relay
            .stage
            .does("mai-2.5", says(600, "I can pay fifty percent first."));
        relay.stage.does("groq-whisper", says(700, fifteen));
        relay.stage.judge_says(300, Says::Reading("fifteen"));
        server_says(&relay, rows(&everybody));
        let mut app = App::new(&relay, AGAIN).await;
        app.line(fifteen, "en", "").await;
        app.pass(1_000).await;
        assert_eq!(relay.stage.judged(), [], "it comes last");
        server_says(&relay, then);
        app.pass(9_000).await;
        assert_eq!(relay.stage.judged().len(), judged, "{what}");
        assert_eq!(app.states().last().expect("a state").1, last, "{what}");
        assert_eq!(app.told, []);
    }
}

// ---- The room ----

#[tokio::test(start_paused = true)]
async fn after_too_many_for_our_own_transcripts_no_clip_goes_there_until_the_wait_is_over() {
    let relay = relay();
    for id in ROW {
        relay.stage.does(id, says(300, PLAIN));
    }
    let mut busy = rows(&ROW);
    busy["companies"]["azure_mai"]["wait_seconds"] = json!(60);
    server_says(&relay, busy);
    let mut app = App::new(&relay, EAR2).await;
    app.line(PLAIN, "en", "").await;
    app.pass(3_000).await;
    assert_eq!(relay.stage.who(), ["groq-whisper"], "another company");
    app.pass(60_000).await;
    app.line(PLAIN, "en", "").await;
    app.pass(3_000).await;
    assert_eq!(relay.stage.who(), ["mai-2.5"]);
    assert_eq!(app.told, []);
}

/// A company that takes eight questions at a time from one account, whoever sends them, and says "too many" to the ninth.
#[derive(Debug)]
struct Company {
    info: &'static Info,
    /// How long it works on one of them.
    works: Duration,
    open: AtomicUsize,
    refused: AtomicUsize,
}

impl Company {
    async fn takes(&self) -> Result<(), EngineError> {
        if self.open.fetch_add(1, Ordering::SeqCst) >= 8 {
            self.open.fetch_sub(1, Ordering::SeqCst);
            self.refused.fetch_add(1, Ordering::SeqCst);
            return Err(EngineError::RateLimited { retry_after: None });
        }
        sleep(self.works).await;
        self.open.fetch_sub(1, Ordering::SeqCst);
        Ok(())
    }
}

#[derive(Debug)]
struct Door(Arc<Company>);

impl ClipEngine for Door {
    fn info(&self) -> &'static Info {
        self.0.info
    }

    fn hear<'a>(
        &'a self,
        clip: &'a Clip,
        ask: &'a Ask<'a>,
    ) -> Pending<'a, Result<Heard, EngineError>> {
        Box::pin(async move {
            // As with every company that keeps a copy: after the time limit the call goes on by itself, with what it holds.
            let (company, held) = (Arc::clone(&self.0), ask.held.cloned());
            let call = tokio::spawn(async move {
                let answer = company.takes().await;
                drop(held);
                answer
            });
            let answer = timeout(Duration::from_secs(4), call).await;
            answer
                .map_err(|_| EngineError::Timeout)?
                .expect("the company")?;
            Ok(Heard {
                engine: self.0.info.id,
                model: self.0.info.models[0],
                text: PLAIN.to_owned(),
                words: Vec::new(),
                confidence: None,
                ms: 2_000,
                billed_ms: clip.ms(),
                cost_micro_usd: self.0.info.price.sound_cost(clip.ms(), 0),
                terms_dropped: 0,
            })
        })
    }

    fn set_enabled(&self, _: bool) {}

    fn copies_gone(&self, _: Duration) -> Pending<'_, bool> {
        Box::pin(async { true })
    }

    fn copies_left(&self) -> u64 {
        0
    }

    fn give_way(&self, _: Duration) {}
}

/// The engines of relay.toml, all at this one company's door, with a key for each.
fn engines_at(company: &Arc<Company>) -> Engines {
    let config = RelayConfig::built_in();
    let company = Arc::clone(company);
    let engines = Engines::made_by(
        config.ears.clone(),
        config.again.clone(),
        Box::new(move |_, _, _| Ok(Arc::new(Door(Arc::clone(&company))))),
        Box::new(|_, _, _| Err(SetupError::IsEngine)),
    );
    let keys = json!({"keys": {"elevenlabs": {"key": "a"}, "azure_mai": {"key": "a"}}});
    engines.take(serde_json::from_value(keys).expect("keys"));
    engines
}

fn company(id: &str, works: u64) -> Arc<Company> {
    Arc::new(Company {
        info: registry::info(id).expect("an engine"),
        works: Duration::from_secs(works),
        open: AtomicUsize::new(0),
        refused: AtomicUsize::new(0),
    })
}

#[tokio::test(start_paused = true)]
async fn however_many_clips_there_are_a_transcript_of_a_customer_finds_its_place() {
    let company = company("scribe-v3", 2);
    let engines = engines_at(&company);
    let mut rows = rows(&["scribe-v3"]);
    // Less than half of eight, as the server says it.
    rows["companies"]["elevenlabs"]["at_once"] = json!(3);
    engines.take_rows(serde_json::from_value(rows).expect("rows"));
    let engine = engines.row().for_again("en", false).remove(0);
    let (clip, ask) = (Clip::new(vec![1_i16; 40_000]), Ask::new("en", &[]));
    let money = Money::of(50);
    for _ in 0..5 {
        let clips = join_all((0..40).map(|_| money.hear(Job::Ear2, &*engine, &clip, &ask)));
        let transcripts = join_all((0..5).map(|_| company.takes()));
        let (told, transcripts) = tokio::join!(clips, transcripts);
        assert!(transcripts.iter().all(Result::is_ok), "all five");
        let sent = told.iter().filter(|told| told.sent).count();
        assert_eq!(sent, 3, "the others are dropped");
    }
    assert_eq!(company.refused.load(Ordering::SeqCst), 0);
    let price = company.info.price.sound_cost(clip.ms(), 0);
    assert_eq!(money.used(), 15 * price, "what never left costs nothing");
}

/// The relay waits four seconds for an answer, and the company works on for twenty. The clip keeps its place until then.
#[tokio::test(start_paused = true)]
async fn a_clip_the_company_still_works_on_keeps_its_place() {
    let company = company("scribe-v3", 20);
    let engines = engines_at(&company);
    let mut rows = rows(&["scribe-v3"]);
    rows["companies"]["elevenlabs"]["at_once"] = json!(3);
    engines.take_rows(serde_json::from_value(rows).expect("rows"));
    let engine = engines.row().for_again("en", false).remove(0);
    let (clip, ask) = (Clip::new(vec![1_i16; 40_000]), Ask::new("en", &[]));
    let money = Money::of(50);
    let start = Instant::now();
    let transcripts = join_all((0..5).map(|_| company.takes()));
    let clips = async {
        let mut sent = Vec::new();
        for round in 0..5 {
            sleep_until(start + Duration::from_secs(6 * round)).await;
            let told = join_all((0..3).map(|_| money.hear(Job::Ear2, &*engine, &clip, &ask))).await;
            let left = told.iter().filter(|told| told.sent).count();
            let waited = (start + Duration::from_secs(6 * round)).elapsed();
            assert!(
                left > 0 || waited.is_zero(),
                "the next engine is asked at once"
            );
            sent.push(left);
        }
        sent
    };
    let (transcripts, sent) = tokio::join!(transcripts, clips);
    assert!(transcripts.iter().all(Result::is_ok), "all five");
    assert_eq!(sent, [3, 0, 0, 0, 3], "free again after twenty seconds");
    assert_eq!(company.refused.load(Ordering::SeqCst), 0);
}

#[tokio::test(start_paused = true)]
async fn an_engine_that_would_learn_from_our_customers_has_no_place_in_the_row() {
    let engines = engines_at(&company("scribe-v3", 2));
    for (opted_out, there) in [
        (json!(true), true),
        (json!(false), false),
        (json!(null), false),
    ] {
        let mut rows = rows(&["scribe-v3"]);
        rows["engines"]["scribe-v3"]["opted_out"] = opted_out;
        engines.take_rows(serde_json::from_value(rows).expect("rows"));
        assert_eq!(!engines.row().is_empty(), there);
    }
}

#[tokio::test(start_paused = true)]
async fn an_engine_that_is_not_fully_set_up_has_no_place_in_the_row() {
    let company = company("mai-2.5", 2);
    let engines = engines_at(&company);
    assert!(
        !engines.row().is_empty(),
        "relay.toml alone, without a server"
    );
    let there = |rows: Value| {
        engines.take_rows(serde_json::from_value(rows).expect("rows"));
        !engines.row().is_empty()
    };
    let whole = rows(&["mai-2.5"]);
    assert!(there(whole.clone()));
    for part in ["enabled", "model", "timeout_ms", "relays"] {
        let mut rows = whole.clone();
        let row = rows["engines"]["mai-2.5"].as_object_mut().expect("a row");
        row.remove(part);
        assert!(!there(rows), "without {part}");
        assert!(there(whole.clone()));
    }
    let mut off = whole.clone();
    off["engines"]["mai-2.5"]["enabled"] = json!(false);
    assert!(!there(off));
    assert!(there(whole.clone()));
    let mut unknown = whole.clone();
    let row = unknown["engines"]["mai-2.5"].take();
    unknown["engines"] = json!({"an-engine-of-tomorrow": row});
    assert!(!there(unknown), "this relay does not know it");
    assert!(there(whole.clone()));
    let mut no_room = whole;
    let companies = no_room["companies"].as_object_mut().expect("companies");
    companies.remove("azure_mai");
    assert!(!there(no_room), "nobody knows what it may take there");
}

// ---- The server ----

#[tokio::test]
async fn only_the_server_opens_an_engine_and_one_that_is_silent_for_long_opens_none() {
    use hearing::Says::{Answer, Fault, Nothing};
    let relay = relay();
    let open = || relay.ears.anybody();
    let server = Server::at(Method::GET, ENGINE_ROWS_PATH);
    server.says(Answer(rows(&ROW)));
    relay.calls.fetch_engine_rows(server.start().await);
    assert!(!open(), "it has not answered yet");
    server.is_asked(1).await;
    sleep(Duration::from_millis(300)).await;
    assert!(open());

    server.says(Answer(rows(&[])));
    server.after(SECOND * 15).await;
    assert!(!open(), "switched off, 15 seconds later");
    server.says(Answer(rows(&ROW)));
    server.after(SECOND * 15).await;
    assert!(open());

    // What is no answer changes nothing for a minute.
    server.says(Answer(json!({"engines": []})));
    server.after(SECOND * 15).await;
    server.says(Fault);
    server.after(SECOND * 19).await;
    server.says(Nothing);
    server.after(SECOND * 19).await;
    assert!(open());
    // Then it is over, also between two questions and while one waits for its answer.
    server.after(SECOND * 9 / 2).await;
    server.after(SECOND * 2).await;
    assert!(!open(), "a switch may be off for a minute now");
    server.says(Answer(rows(&ROW)));
    server.after(SECOND * 15).await;
    assert!(open(), "it is back");
}
