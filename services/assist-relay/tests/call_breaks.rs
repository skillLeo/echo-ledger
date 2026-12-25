//! A whole call in which one thing breaks at a time: the live engine stops, the relay goes away and comes back in the middle
//! of a line, the money is gone, forty numbers come in a minute, nobody speaks, music plays, somebody speaks a third
//! language. What the windows show must be right each time: every line is there once, nothing stays open, and no number
//! that only one ear heard stands there as if it were certain. The engines only pretend, all words are invented, and the
//! clock is the test's own.

mod stage;

use std::collections::BTreeMap;
use std::sync::OnceLock;

use assist_relay::hearing::Wire;
use assist_relay::hearing::ticket::CallClaims;
use futures_util::StreamExt;
use madad_engines::EngineError;
use madad_sound::{Encoder, Format, Side};
use serde_json::{Value, json};
use tokio_tungstenite::WebSocketStream;
use tokio_tungstenite::tungstenite::protocol::Role;

use stage::{App, CALL, Does, EAR2, Relay, claims, fails, relay, says, signer, voice};

const PLAIN: &str = "Good morning to all of you.";
const FIFTEEN: &str = "I can pay fifteen percent first.";
const FIFTY: &str = "I can pay fifty percent first.";
/// Another number: who says one of two readings again answers the question about them.
const THIRTEEN: &str = "We take thirteen percent off.";

// ---- What stands in the windows ----

/// One line as the windows have it at the end.
#[derive(Debug)]
struct Shown {
    text: String,
    state: String,
    facts: Vec<Value>,
    /// When the last of its states came, after its end.
    done_ms: u64,
}

/// Every line in the order in which it came. A window keeps what the newest message says about a line.
fn screen(app: &App) -> Vec<Shown> {
    let mut order: Vec<&str> = Vec::new();
    let mut lines: BTreeMap<&str, (&Value, u64)> = BTreeMap::new();
    let mut finals: Vec<&str> = Vec::new();
    for (_, message) in &app.seen {
        let kind = message["type"].as_str().unwrap();
        if kind == "line.gone" {
            let id = message["data"]["line_id"].as_str().unwrap();
            order.retain(|one| *one != id);
            lines.remove(id);
        }
        let Some(line) = message.pointer("/data/line") else {
            continue;
        };
        let id = line["id"].as_str().unwrap();
        if kind == "line.final" {
            assert!(!finals.contains(&id), "{id} ended twice");
            finals.push(id);
        }
        let at_ms = message["at_ms"].as_u64().unwrap();
        match lines.get(id) {
            None => order.push(id),
            Some((before, _)) => assert!(
                before["rev"].as_u64() < line["rev"].as_u64(),
                "{id} went back"
            ),
        }
        let same = |(before, _): &&(&Value, u64)| marks(before) == marks(line);
        let since = lines.get(id).filter(same).map_or(at_ms, |(_, at)| *at);
        lines.insert(id, (line, since));
    }
    let shown = |id: &str| {
        let (line, since) = lines[id];
        assert!(finals.contains(&id), "{id} never ended");
        Shown {
            text: line["shown"]["text"].as_str().unwrap().to_owned(),
            state: line["state"].as_str().unwrap().to_owned(),
            facts: line["facts"].as_array().cloned().unwrap_or_default(),
            done_ms: since.saturating_sub(line["end_ms"].as_u64().unwrap()),
        }
    };
    order.into_iter().map(shown).collect()
}

fn marks(line: &Value) -> Vec<&Value> {
    let facts = line["facts"].as_array().map(Vec::as_slice);
    facts
        .unwrap_or_default()
        .iter()
        .map(|fact| &fact["state"])
        .collect()
}

/// The state of a line's only fact.
fn mark(line: &Shown) -> &str {
    assert_eq!(line.facts.len(), 1, "{line:?}");
    line.facts[0]["state"].as_str().unwrap()
}

/// Whatever broke: nothing stays open, and what one ear heard alone is never shown as certain. (All numbers here have
/// one that sounds like them, as 15 and 50 do.)
fn nothing_is_certain_by_one_ear(lines: &[Shown]) {
    for line in lines {
        let open = ["moving", "held", "checking"];
        assert!(!open.contains(&line.state.as_str()), "{line:?}");
        for fact in &line.facts {
            assert!(!open.contains(&fact["state"].as_str().unwrap()), "{line:?}");
            if fact["state"] == "clear" {
                assert!(fact["ears"].as_u64() >= Some(2), "{line:?}");
            }
        }
    }
}

/// What the windows were told about the captions or the checks, each only when it changed.
fn told_of(app: &App, what: &str) -> Vec<String> {
    let states = app.seen.iter().map(|(_, message)| message);
    let mut told: Vec<String> = states
        .filter(|message| message["type"] == "call.state")
        .map(|message| message["data"][what].as_str().unwrap().to_owned())
        .collect();
    told.dedup();
    told
}

// ---- What happens in the call ----

fn silence() -> &'static [Vec<u8>] {
    static SILENCE: OnceLock<Vec<Vec<u8>>> = OnceLock::new();
    SILENCE.get_or_init(|| {
        let mut encoder = Encoder::new(Format::Opus).unwrap();
        let mut packet = |_| encoder.encode(&[0; 320]).unwrap().as_ref().to_vec();
        (0..5).map(&mut packet).collect()
    })
}

impl App {
    /// `ms` of this sound on both sides, a piece each 100 ms.
    async fn hears(&mut self, ms: u64, them: &[Vec<u8>]) -> u64 {
        let from = self.at_ms().next_multiple_of(100);
        for n in 0..ms / 100 {
            let at = from + n * 100;
            self.piece(Side::Them, at, them).await;
            self.piece(Side::Me, at, silence()).await;
            self.pass((at + 100).saturating_sub(self.at_ms())).await;
        }
        from
    }

    /// The live engine's words so far for the line that began at `start_ms`.
    async fn words(&mut self, start_ms: u64, text: &str) {
        let words: Vec<&str> = text.split_whitespace().collect();
        let data = json!({"side": "them", "ear_line": start_ms, "start_ms": start_ms, "fixed": words, "lang": "en"});
        self.put("words", data).await;
    }

    /// The line is over, and the call goes on: the relay waits for a little sound behind a line before it listens again.
    async fn ends(&mut self, start_ms: u64, text: &str, lang: &str, conf: f64) {
        let words: Vec<Value> = text
            .split_whitespace()
            .map(|word| json!({"text": word, "conf": conf}))
            .collect();
        let end_ms = self.at_ms() / 100 * 100;
        self.put(
            "end",
            json!({"side": "them", "ear_line": start_ms, "start_ms": start_ms, "end_ms": end_ms, "text": text, "words": words, "conf": conf, "lang": lang}),
        )
        .await;
        self.hears(500, silence()).await;
    }

    /// The connection is gone. What the app says now reaches nobody.
    async fn is_cut(&mut self) {
        let (near, mut far) = tokio::io::duplex(1024 * 1024);
        self.socket = WebSocketStream::from_raw_socket(near, Role::Client, None).await;
        tokio::spawn(async move { tokio::io::copy(&mut far, &mut tokio::io::sink()).await });
        self.put("relay", json!("away")).await;
    }

    /// A new connection for the same call: to the relay that knows it, or to one that has just started.
    async fn is_back(&mut self, relay: &Relay, claims: &CallClaims) {
        let claims = relay.calls.admit(&signer().sign(claims)).unwrap();
        let (near, far) = tokio::io::duplex(1024 * 1024);
        relay.calls.connect(claims, Wire::new(Box::new(far)));
        self.socket = WebSocketStream::from_raw_socket(near, Role::Client, None).await;
        let ready = self.socket.next().await.unwrap().unwrap();
        let ready: Value = serde_json::from_str(ready.to_text().unwrap()).unwrap();
        assert_eq!(ready["type"], "ready");
        let knows_it = ready["resumed"] == true;
        self.put("relay", json!(if knows_it { "on" } else { "new" }))
            .await;
    }
}

// ---- The live engine stops ----

#[tokio::test(start_paused = true)]
async fn when_the_live_engine_stops_in_a_line_the_line_ends_and_its_number_is_marked() {
    let cut = "I can pay fifteen percent";
    let cases: [(Does, &str); 3] = [
        // Both ears heard the same half, and nobody knows how it goes on.
        (says(600, cut), "not_checked"),
        (says(600, "I can pay fifty percent"), "ask"),
        (fails(100, EngineError::Network), "not_checked"),
    ];
    for (second_ear, state) in cases {
        let relay = relay();
        relay.stage.does("mai-2.5", says(300, PLAIN));
        let mut app = App::new(&relay, EAR2).await;
        app.line(PLAIN, "en", "").await;
        app.pass(2_000).await;

        relay.stage.does("mai-2.5", second_ear);
        let start_ms = app.hears(1_500, voice()).await;
        app.words(start_ms, cut).await;
        let stopped_ms = app.at_ms();
        app.put("break", json!({"side": "them"})).await;
        app.put("call", json!({"captions": "reconnecting"})).await;
        app.hears(10_000, voice()).await;
        let ended = (app.seen.iter())
            .filter(|(_, message)| message["type"] == "line.final")
            .map(|(_, message)| message["at_ms"].as_u64().unwrap())
            .next_back()
            .unwrap();
        assert!(ended <= stopped_ms + 2_000, "{state}: it ended at {ended}");
        let lines = screen(&app);
        nothing_is_certain_by_one_ear(&lines);
        assert_eq!(mark(&lines[1]), state);
        assert!(lines[1].done_ms <= 7_000, "{state}: {:?}", lines[1]);

        // It is back, and counts its lines from the beginning.
        app.put("call", json!({"captions": "on"})).await;
        relay.stage.does("mai-2.5", says(600, THIRTEEN));
        app.line(THIRTEEN, "en", "").await;
        app.pass(8_000).await;
        let lines = screen(&app);
        assert_eq!(lines.len(), 3, "{state}: {lines:#?}");
        nothing_is_certain_by_one_ear(&lines);
        assert_eq!((mark(&lines[1]), mark(&lines[2])), (state, "clear"));
        assert_eq!(told_of(&app, "captions"), ["on", "reconnecting", "on"]);
        assert_eq!(app.told, [], "{state}: the checks have nothing to say");
    }
}

/// People go on speaking for two minutes, and there is no line: nobody listens to all of that for money.
#[tokio::test(start_paused = true)]
async fn while_the_live_engine_is_away_the_second_ear_does_not_hear_everything() {
    let relay = relay();
    relay.stage.does("mai-2.5", says(300, PLAIN));
    let mut app = App::new(&relay, EAR2).await;
    app.line(PLAIN, "en", "").await;
    app.pass(2_000).await;
    relay.stage.who();
    app.put("call", json!({"captions": "reconnecting"})).await;
    for _ in 0..30 {
        app.hears(3_000, voice()).await;
        app.hears(1_000, silence()).await;
    }
    let asked = relay.stage.asked().len();
    assert!(asked <= 2, "{asked} clips");
    assert_eq!(screen(&app).len(), 1);
}

// ---- The relay goes away ----

#[tokio::test(start_paused = true)]
async fn when_the_relay_is_back_in_the_middle_of_a_line_no_line_is_lost_or_there_twice() {
    for restarted in [false, true] {
        let (first, second) = (relay(), relay());
        for relay in [&first, &second] {
            relay.stage.does("mai-2.5", says(600, FIFTEEN));
        }
        let mut app = App::new(&first, EAR2).await;
        app.line(FIFTEEN, "en", "").await;
        app.pass(3_000).await;

        // The connection breaks in this line, and is back before it ends.
        let start_ms = app.hears(1_000, voice()).await;
        app.words(start_ms, "I can pay").await;
        app.is_cut().await;
        app.hears(3_000, voice()).await;
        app.words(start_ms, "I can pay fifteen percent").await;
        let ticket = CallClaims {
            n: 2,
            jti: "t-2".into(),
            ..claims(EAR2, CALL, "user-1")
        };
        app.is_back(if restarted { &second } else { &first }, &ticket)
            .await;
        app.hears(1_000, voice()).await;
        app.ends(start_ms, FIFTEEN, "en", 0.97).await;
        app.pass(8_000).await;
        app.line(FIFTEEN, "en", "").await;
        app.pass(8_000).await;

        let lines = screen(&app);
        let texts: Vec<&str> = lines.iter().map(|line| line.text.as_str()).collect();
        assert_eq!(texts, [FIFTEEN; 3], "restarted: {restarted}");
        nothing_is_certain_by_one_ear(&lines);
        let states: Vec<&str> = lines.iter().map(mark).collect();
        assert_eq!(
            states,
            ["clear", "not_checked", "clear"],
            "a part of the second one was heard by nobody else; restarted: {restarted}"
        );
        assert_eq!(told_of(&app, "checks"), ["on", "paused", "on"]);
    }
}

/// The result was on its way when the connection broke. The line does not wait for it, and it is never shown as certain
/// before it is there.
#[tokio::test(start_paused = true)]
async fn a_line_whose_result_is_lost_with_the_connection_is_marked_at_once() {
    let relay = relay();
    relay.stage.does("mai-2.5", says(600, FIFTY));
    let mut app = App::new(&relay, EAR2).await;
    app.line(FIFTEEN, "en", "").await;
    app.pass(200).await;
    app.is_cut().await;
    app.pass(10_000).await;
    let lines = screen(&app);
    nothing_is_certain_by_one_ear(&lines);
    assert_eq!(mark(&lines[0]), "not_checked");
    // Not the 1.5 seconds that a line waits for an ear which can still answer.
    assert!(lines[0].done_ms <= 800, "{lines:?}");

    // Nobody can listen now, and the captions go on.
    for _ in 0..3 {
        app.line(FIFTEEN, "en", "").await;
        app.pass(3_000).await;
    }
    let lines = screen(&app);
    assert_eq!(lines.len(), 4);
    nothing_is_certain_by_one_ear(&lines);
    assert_eq!(told_of(&app, "checks"), ["on", "paused"]);
}

// ---- The money is gone ----

#[tokio::test(start_paused = true)]
async fn when_the_money_is_gone_every_number_after_it_is_marked() {
    let relay = relay();
    relay.stage.does("mai-2.5", says(300, FIFTEEN));
    let ticket = CallClaims {
        cents: Some(1),
        ..claims(EAR2, CALL, "user-1")
    };
    let mut app = App::with(&relay, CALL, ticket).await;
    for _ in 0..40 {
        app.line(FIFTEEN, "en", "").await;
        app.pass(2_000).await;
    }
    app.pass(8_000).await;
    let lines = screen(&app);
    assert_eq!(lines.len(), 40, "the captions go on");
    nothing_is_certain_by_one_ear(&lines);
    let states: Vec<&str> = lines.iter().map(mark).collect();
    let paid = states.iter().take_while(|state| **state == "clear").count();
    assert!((1..40).contains(&paid), "{states:?}");
    assert!(states[paid..].iter().all(|state| *state == "not_checked"));
    assert_eq!(paid, relay.stage.asked().len(), "one clip each");
    assert_eq!(app.told.len(), 1, "one short message: {:?}", app.told);
}

// ---- Forty numbers in a minute ----

/// A line each 1.5 seconds, each with a number that sounds like another one. The live engine has every third one wrong.
#[tokio::test(start_paused = true)]
async fn forty_numbers_in_a_minute_are_each_right_or_marked() {
    const ALIKE: [(&str, &str, i64, i64); 7] = [
        ("thirteen", "thirty", 13, 30),
        ("fourteen", "forty", 14, 40),
        ("fifteen", "fifty", 15, 50),
        ("sixteen", "sixty", 16, 60),
        ("seventeen", "seventy", 17, 70),
        ("eighteen", "eighty", 18, 80),
        ("nineteen", "ninety", 19, 90),
    ];
    // In time, and so slow that the lines wait for each other.
    for (after_ms, in_time) in [(600, true), (5_000, false)] {
        let relay = relay();
        let said = |n: usize| {
            let (teen, ten, low, high) = ALIKE[n % ALIKE.len()];
            let (right, wrong, value) = if n.is_multiple_of(2) {
                (teen, ten, low)
            } else {
                (ten, teen, high)
            };
            let line = |word: &str| format!("We take {word} percent off.");
            (line(right), line(wrong), value)
        };
        let truth: Vec<Does> = (0..40)
            .map(|n| says(after_ms, Box::leak(said(n).0.into_boxed_str())))
            .collect();
        relay.stage.does_first("mai-2.5", &truth);
        let mut app = App::new(&relay, EAR2).await;
        app.hears(500, silence()).await;
        for n in 0..40 {
            let (right, wrong, _) = said(n);
            // One second of words, and half a second until the next line.
            let start_ms = app.hears(1_000, voice()).await;
            let heard = if n % 3 == 2 { wrong } else { right };
            app.ends(start_ms, &heard, "en", 0.97).await;
        }
        let spoken_ms = app.at_ms();
        assert!(spoken_ms <= 62_000, "{spoken_ms}: it is a minute");
        app.pass(10_000).await;

        let lines = screen(&app);
        assert_eq!(lines.len(), 40, "in time: {in_time}");
        nothing_is_certain_by_one_ear(&lines);
        for (n, line) in lines.iter().enumerate() {
            let (value, state) = (said(n).2, mark(line));
            assert!(line.done_ms <= 6_000, "{n}: {line:?}");
            if state == "clear" {
                assert_eq!(line.facts[0]["value"], value, "{n}: {line:?}");
            }
            if in_time && state != "not_checked" {
                let should = if n % 3 == 2 { "ask" } else { "clear" };
                assert_eq!(state, should, "{n}: {line:?}");
                assert!(line.done_ms <= 1_500, "{n}: {line:?}");
            }
        }
        // Each third line is heard again, and one call may cut only so much sound: the last lines of such a minute can be
        // without a second ear. They say so.
        let alone = lines.iter().filter(|line| mark(line) == "not_checked");
        assert!(!in_time || alone.count() <= 2, "{lines:#?}");
    }
}

// ---- Nobody speaks, or no words ----

#[tokio::test(start_paused = true)]
async fn ten_minutes_of_silence_cost_nothing_and_the_line_after_them_is_heard() {
    let relay = relay();
    relay.stage.does("mai-2.5", says(600, FIFTEEN));
    let mut app = App::new(&relay, EAR2).await;
    app.line(FIFTEEN, "en", "").await;
    app.pass(15_000).await; // its translation, which nobody makes here, is given up

    relay.stage.who();
    let before = app.seen.len();
    app.hears(600_000, silence()).await;
    assert_eq!(relay.stage.asked().len(), 0);
    assert_eq!(&app.seen[before..], [], "there is nothing to say");
    assert_eq!(app.told, []);

    app.line(FIFTEEN, "en", "").await;
    app.pass(3_000).await;
    let lines = screen(&app);
    assert_eq!(lines.len(), 2);
    nothing_is_certain_by_one_ear(&lines);
    assert_eq!(mark(&lines[1]), "clear");
}

/// Loud sound without words, and the live engine writes something all the same.
#[tokio::test(start_paused = true)]
async fn a_number_that_was_only_music_is_never_certain() {
    for second_ear in [says(600, ""), says(600, "La la la."), says(600, FIFTY)] {
        let relay = relay();
        relay.stage.does("mai-2.5", says(300, PLAIN));
        let mut app = App::new(&relay, EAR2).await;
        app.line(PLAIN, "en", "").await;
        app.pass(2_000).await;
        relay.stage.who();
        relay.stage.does("mai-2.5", second_ear);
        for _ in 0..15 {
            app.hears(3_500, voice()).await;
            app.hears(500, silence()).await;
        }
        let asked = relay.stage.asked().len();
        assert!(asked <= 2, "{asked} clips of a minute of music");
        assert_eq!(screen(&app).len(), 1, "music is no line");

        let start_ms = app.hears(2_000, voice()).await;
        app.ends(start_ms, FIFTEEN, "en", 0.35).await;
        app.pass(8_000).await;
        assert!(
            relay.stage.asked().len() > asked,
            "the second ear hears it too"
        );
        let lines = screen(&app);
        nothing_is_certain_by_one_ear(&lines);
        for fact in &lines[1].facts {
            assert_ne!(fact["state"], "clear", "{:?}", lines[1]);
        }
        assert!(!lines[1].facts.is_empty(), "{:?}", lines[1]);
    }
}

// ---- A third language ----

/// The other side changes to a language we have no word lists for. The captions go on, and a number in digits that two
/// ears heard differently says so. Its number words are not read as numbers: nothing here says that they are right.
#[tokio::test(start_paused = true)]
async fn a_line_in_a_third_language_is_there_and_its_numbers_are_checked() {
    const DIGITS: &str = "Je peux payer 15 % au début.";
    const OTHERS: &str = "Je peux payer 50 % au début.";
    const WORDS: &str = "Je peux payer quinze pour cent au début.";
    for (one, two, differs) in [
        (DIGITS, DIGITS, false),
        (DIGITS, OTHERS, true),
        (WORDS, WORDS, false),
    ] {
        let relay = relay();
        relay.stage.does("mai-2.5", says(600, two));
        let mut app = App::new(&relay, EAR2).await;
        app.line(one, "fr", "").await;
        app.pass(8_000).await;
        let lines = screen(&app);
        assert_eq!(lines.len(), 1, "{one}");
        assert!(differs || lines[0].text == one, "{:?}", lines[0]);
        nothing_is_certain_by_one_ear(&lines);
        let marked = lines[0].facts.iter().any(|fact| fact["state"] != "clear");
        assert_eq!(marked, differs, "{one} / {two}: {:?}", lines[0]);
        assert_eq!(relay.stage.who()[0], "mai-2.5", "{one}");
    }
}
