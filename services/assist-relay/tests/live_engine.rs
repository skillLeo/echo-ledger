//! One company is one ear. When Soniox is full, the live captions of a call come from AssemblyAI, and AssemblyAI is an engine of the
//! second ear too: it would say its own mistake a second time, and a number that one company heard would be clear. The app says with
//! each line whose engine wrote it live, and that company never hears this line again. The engines only pretend, all words are invented,
//! and the clock is the test's own.

mod stage;

use std::sync::OnceLock;
use std::time::Duration;

use madad_record::Out;
use madad_sound::{Encoder, Format, Side};
use serde_json::{Value, json};

use stage::{AGAIN, App, EAR2, Relay, relay_of, says, voice};

const FIFTEEN: &str = "I can pay fifteen percent first.";
const FIFTY: &str = "I can pay fifty percent first.";
const FOUR: &str = "We can deliver 4000 pieces in March.";
/// It sounds like no other number, so two that heard it are enough.
const SIX: &str = "We can deliver 6000 pieces in March.";
const NOW_SIX: &str = "We can deliver 6,000 pieces in March.";

/// AssemblyAI is the first one in the row here and may hear our customers, as it will be on the day it is opened for them.
fn relay(companies: &[&str]) -> Relay {
    let relay = relay_of(|config| {
        let engine = config.ears.engines.get_mut("assemblyai-sync");
        engine.expect("its settings").opted_out = true;
    });
    relay.keys(companies);
    relay
}

const ALL: &[&str] = &["assemblyai", "openai", "elevenlabs"];

fn states(app: &App) -> Vec<String> {
    app.states().into_iter().map(|(_, state)| state).collect()
}

fn is_ever_clear(app: &App) -> bool {
    states(app).contains(&"clear".to_owned())
}

// ---- The second ear ----

/// They said 15. AssemblyAI heard 50 live, and its other engine hears 50 as well: that is one company, not two ears.
#[tokio::test(start_paused = true)]
async fn a_company_that_wrote_a_line_live_is_never_its_second_ear() {
    for live in ["assemblyai", "AssemblyAI", "assemblyai-sync", "assemblyai_v3"] {
        let relay = relay(ALL);
        relay.stage.does("assemblyai-sync", says(400, FIFTY));
        relay.stage.does("gpt-transcribe", says(400, FIFTEEN));
        let mut app = App::new(&relay, EAR2).await;
        app.live = Some(live);
        app.line(FIFTY, "en", "").await;
        app.pass(8_000).await;
        assert_eq!(relay.stage.who(), ["gpt-transcribe"], "{live}: the next company hears it");
        assert!(!is_ever_clear(&app), "{live}: {:?}", app.states());
        assert_eq!(states(&app).last().unwrap(), "ask", "{live}: {}", app.now_shown());
    }
}

/// Nobody else is there: one company heard it, and so the screen says.
#[tokio::test(start_paused = true)]
async fn a_line_that_only_its_own_company_could_hear_again_is_not_checked() {
    let relay = relay(&["assemblyai"]);
    relay.stage.does("assemblyai-sync", says(400, FIFTY));
    let mut app = App::new(&relay, EAR2).await;
    app.live = Some("assemblyai");
    app.line(FIFTY, "en", "").await;
    app.pass(8_000).await;
    assert_eq!(relay.stage.who(), Vec::<&str>::new());
    assert_eq!(states(&app).last().unwrap(), "not_checked");
    assert!(!is_ever_clear(&app), "{:?}", app.states());
    let shown = app.now_shown();
    assert_eq!((&shown["ears"], &shown["shown"]["text"]), (&json!(1), &json!(FIFTY)));
}

/// Two companies are two ears, as before. Also from an app that does not say who wrote the line, and with a name that nobody knows.
#[tokio::test(start_paused = true)]
async fn a_line_of_another_company_is_checked_by_assemblyai_as_before() {
    for live in [Some("soniox"), Some("soniox-rt-v6"), Some("elevenlabs"), Some("somebody-new"), None] {
        let relay = relay(ALL);
        relay.stage.does("assemblyai-sync", says(400, FIFTEEN));
        let mut app = App::new(&relay, EAR2).await;
        app.live = live;
        app.is_older = live.is_none();
        app.line(FIFTEEN, "en", "").await;
        app.pass(8_000).await;
        assert_eq!(relay.stage.who(), ["assemblyai-sync"], "{live:?}");
        assert_eq!(states(&app), ["held", "clear"], "{live:?}");
        assert_eq!(app.now_shown()["ears"], 2, "{live:?}");
    }
}

/// Soniox is full in the middle of the call, and has room again later.
#[tokio::test(start_paused = true)]
async fn when_the_captions_change_their_engine_each_line_has_its_own() {
    let relay = relay(ALL);
    relay.stage.does("assemblyai-sync", says(400, FIFTEEN));
    relay.stage.does("gpt-transcribe", says(400, FIFTEEN));
    let mut app = App::new(&relay, EAR2).await;
    for (live, second) in [
        ("soniox", "assemblyai-sync"),
        ("assemblyai", "gpt-transcribe"),
        ("assemblyai", "gpt-transcribe"),
        ("soniox", "assemblyai-sync"),
    ] {
        app.live = Some(live);
        app.line(FIFTEEN, "en", "").await;
        app.pass(3_000).await;
        assert_eq!(relay.stage.who(), [second], "{live}");
        assert_eq!(app.now_shown()["ears"], 2, "{live}");
    }
}

/// The captions changed in the middle of a sentence: two companies wrote one line, and neither of them hears it again.
#[tokio::test(start_paused = true)]
async fn a_line_that_two_companies_wrote_is_heard_by_a_third_one() {
    for live in ["assemblyai+soniox", "soniox+assemblyai"] {
        let relay = relay(ALL);
        relay.stage.does("assemblyai-sync", says(400, FOUR));
        relay.stage.does("gpt-transcribe", says(400, SIX));
        relay.stage.does("scribe-v3", says(400, SIX));
        let mut app = App::new(&relay, AGAIN).await;
        app.live = Some(live);
        app.line(FOUR, "en", "").await;
        app.pass(10_000).await;
        let who = relay.stage.who();
        assert!(!who.contains(&"assemblyai-sync"), "{live}: {who:?}");
        assert!(who.contains(&"gpt-transcribe") && who.contains(&"scribe-v3"), "{live}: {who:?}");
        assert_eq!(states(&app).last().unwrap(), "clear", "{live}: {:?}", app.states());
        assert_eq!(app.now_shown()["shown"]["text"], NOW_SIX, "{live}");
    }
}

// ---- An early start ----

fn silence() -> &'static [Vec<u8>] {
    static SILENCE: OnceLock<Vec<Vec<u8>>> = OnceLock::new();
    SILENCE.get_or_init(|| {
        let mut encoder = Encoder::new(Format::Opus).unwrap();
        let mut packet = |_| encoder.encode(&[0; 320]).unwrap().as_ref().to_vec();
        (0..5).map(&mut packet).collect()
    })
}

/// `ms` of this sound from the other side. Where it began.
async fn plays(app: &mut App, ms: u64, packets: &[Vec<u8>]) -> u64 {
    let start_ms = app.at_ms().next_multiple_of(100);
    for n in 0..ms / 100 {
        let from_ms = start_ms + n * 100;
        app.pass((from_ms + 100).saturating_sub(app.at_ms())).await;
        app.piece(Side::Them, from_ms, packets).await;
    }
    start_ms
}

/// They speak for `ms`, and 0.7 s later the live engine ends the line.
async fn they_say(app: &mut App, ms: u64, text: &str) {
    let start_ms = plays(app, ms, voice()).await;
    plays(app, 700, silence()).await;
    app.line_ended = app.started + Duration::from_millis(start_ms + ms);
    let words: Vec<Value> = text.split_whitespace().map(|word| json!({"text": word, "conf": 0.97})).collect();
    let mut end = json!({"side": "them", "ear_line": start_ms, "start_ms": start_ms, "end_ms": start_ms + ms, "text": text, "words": words, "conf": 0.9, "lang": "en"});
    if let Some(live) = app.live {
        end["ear1"] = json!(live);
    }
    app.put("end", end).await;
}

/// At their pause nobody has said yet who writes this line. AssemblyAI begins to hear it, because the line before was one of Soniox: that
/// answer counts for nothing once the line turns out to be AssemblyAI's own.
#[tokio::test(start_paused = true)]
async fn what_was_heard_before_the_line_said_whose_it_is_counts_for_nothing() {
    let relay = relay(ALL);
    relay.stage.does("assemblyai-sync", says(100, "Good morning."));
    let mut app = App::new(&relay, EAR2).await;
    app.live = Some("soniox");
    they_say(&mut app, 1_000, "Good morning.").await;
    plays(&mut app, 2_000, silence()).await;
    assert_eq!(relay.stage.who(), ["assemblyai-sync"]);
    app.seen.clear();

    relay.stage.does("assemblyai-sync", says(100, FIFTY));
    relay.stage.does("gpt-transcribe", says(400, FIFTEEN));
    app.live = Some("assemblyai");
    they_say(&mut app, 2_000, FIFTY).await;
    plays(&mut app, 8_000, silence()).await;
    assert_eq!(relay.stage.who(), ["assemblyai-sync", "gpt-transcribe"], "it began at the pause, and the next one hears the line");
    assert!(!is_ever_clear(&app), "{:?}", app.states());
    assert_eq!(states(&app).last().unwrap(), "ask");

    // From here on the relay knows, and AssemblyAI does not even begin.
    app.seen.clear();
    relay.stage.does("gpt-transcribe", says(400, FIFTY));
    they_say(&mut app, 2_000, FIFTY).await;
    plays(&mut app, 8_000, silence()).await;
    assert_eq!(relay.stage.who(), ["gpt-transcribe"]);
    assert_eq!(states(&app).last().unwrap(), "clear");
}

// ---- Listening again ----

/// The two ears do not agree. Whoever listens now is no part of AssemblyAI, however long it takes.
#[tokio::test(start_paused = true)]
async fn a_company_that_wrote_a_line_live_never_listens_to_it_again() {
    let relay = relay(ALL);
    relay.stage.does("assemblyai-sync", says(400, FOUR));
    relay.stage.does("gpt-transcribe", says(400, SIX));
    relay.stage.does("scribe-v3", says(400, SIX));
    let mut app = App::new(&relay, AGAIN).await;
    app.live = Some("assemblyai");
    app.line(FOUR, "en", "").await;
    app.pass(10_000).await;
    let who = relay.stage.who();
    assert!(!who.contains(&"assemblyai-sync"), "{who:?}");
    assert_eq!(states(&app).last().unwrap(), "clear", "{:?}", app.states());
    assert_eq!(app.now_shown()["shown"]["text"], NOW_SIX);
}

/// The job of the second ear was lost on its way (the connection broke, the checks stood still), so the relay has the line and does not
/// know who wrote it. When our user has a number heard again, that job says it too.
#[tokio::test(start_paused = true)]
async fn a_tap_on_a_line_says_whose_it_is_when_nothing_said_it_before() {
    let relay = relay(ALL);
    relay.stage.does("assemblyai-sync", says(400, FOUR));
    relay.stage.does("gpt-transcribe", says(400, SIX));
    relay.stage.does("scribe-v3", says(400, SIX));
    let mut app = App::new(&relay, AGAIN).await;
    app.live = Some("assemblyai");
    app.held = Some(Vec::new());
    app.line(FOUR, "en", "").await;
    for (_, out) in app.held.take().expect("it was held") {
        if let Out::Send(message) = out {
            let message: Value = serde_json::from_str(&message.json).unwrap();
            app.send(&message).await;
        }
    }
    app.pass(8_000).await;
    assert_eq!(states(&app).last().unwrap(), "not_checked");
    assert_eq!(relay.stage.who(), Vec::<&str>::new());

    let (line, at) = (app.now_shown()["id"].clone(), app.now_shown()["facts"][0]["in_shown"].clone());
    app.command("line.listen_again", json!({"line_id": line, "at": at})).await;
    app.pass(8_000).await;
    assert_eq!(app.jobs, ["listen_again"]);
    assert_eq!(relay.stage.who(), ["gpt-transcribe", "scribe-v3"]);
    assert_eq!(states(&app).last().unwrap(), "clear", "{:?}", app.states());
    assert_eq!(app.now_shown()["shown"]["text"], NOW_SIX);
}
