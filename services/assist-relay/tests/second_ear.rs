//! A second engine hears a finished line again: the whole way from the app's keeper to the relay, through a row of engines
//! and back. The engines only pretend, all words and names are invented, and the clock is the test's own.

use std::sync::{Arc, Mutex, OnceLock};
use std::time::Duration;

use assist_relay::config::{RelayConfig, Shared};
use assist_relay::hearing::ears::SecondEars;
use assist_relay::hearing::ticket::{CALL_AUDIENCE, CallClaims, CallSigner};
use assist_relay::hearing::{Calls, Until, Wire};
use assist_relay::time::unix_now;
use futures_util::{SinkExt, StreamExt};
use madad_engines::engine::Pending;
use madad_engines::{Ask, Clip, ClipEngine, EngineError, Heard, Info, registry};
use madad_record::{Input, Job, Keeper, Now, Out, Settings};
use madad_sound::frame::write;
use madad_sound::{Encoder, Format, Packet, Side};
use serde_json::{Value, json};
use tokio::io::DuplexStream;
use tokio::time::{Instant, sleep, timeout_at};
use tokio_tungstenite::WebSocketStream;
use tokio_tungstenite::tungstenite::Message;
use tokio_tungstenite::tungstenite::protocol::Role;

// ---- Engines that pretend ----

/// What an engine does with a clip.
#[derive(Debug, Clone, Copy)]
struct Does {
    after_ms: u64,
    says: Result<&'static str, EngineError>,
}

fn says(after_ms: u64, words: &'static str) -> Does {
    Does {
        after_ms,
        says: Ok(words),
    }
}

fn fails(after_ms: u64, error: EngineError) -> Does {
    Does {
        after_ms,
        says: Err(error),
    }
}

/// One clip an engine was asked to hear.
#[derive(Debug, Clone, PartialEq)]
struct Asked {
    engine: &'static str,
    language: String,
    names: Vec<String>,
    clip_ms: u64,
}

/// What every engine does, and what they were asked.
#[derive(Debug, Default)]
struct Stage {
    does: Mutex<Vec<(&'static str, Does)>>,
    asked: Mutex<Vec<Asked>>,
}

impl Stage {
    fn does(&self, engine: &'static str, does: Does) {
        let mut all = self.does.lock().unwrap();
        all.retain(|(id, _)| *id != engine);
        all.push((engine, does));
    }

    fn asked(&self) -> Vec<Asked> {
        self.asked.lock().unwrap().clone()
    }

    /// Which engines were asked, in their order. Forgets it.
    fn who(&self) -> Vec<&'static str> {
        let asked = std::mem::take(&mut *self.asked.lock().unwrap());
        asked.into_iter().map(|asked| asked.engine).collect()
    }
}

#[derive(Debug)]
struct Pretends {
    info: &'static Info,
    stage: Arc<Stage>,
}

impl ClipEngine for Pretends {
    fn info(&self) -> &'static Info {
        self.info
    }

    fn hear<'a>(
        &'a self,
        clip: &'a Clip,
        ask: &'a Ask<'a>,
    ) -> Pending<'a, Result<Heard, EngineError>> {
        self.stage.asked.lock().unwrap().push(Asked {
            engine: self.info.id,
            language: ask.language.to_owned(),
            names: ask.terms.to_vec(),
            clip_ms: clip.ms(),
        });
        let does = self.stage.does.lock().unwrap().clone();
        let does = does
            .into_iter()
            .find(|(id, _)| *id == self.info.id)
            .map_or(fails(0, EngineError::Network), |(_, does)| does);
        Box::pin(async move {
            sleep(Duration::from_millis(does.after_ms)).await;
            Ok(Heard {
                engine: self.info.id,
                model: self.info.models[0],
                text: does.says?.to_owned(),
                words: Vec::new(),
                confidence: None,
                ms: does.after_ms,
                billed_ms: clip.ms(),
                cost_micro_usd: 0,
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

// ---- The relay ----

struct Relay {
    calls: Arc<Calls>,
    ears: Arc<SecondEars>,
    stage: Arc<Stage>,
}

fn signer() -> CallSigner {
    CallSigner::new("test-key", &[7; 32]).unwrap()
}

/// The relay as relay.toml sets it up, with the keys of all companies in its row.
fn relay() -> Relay {
    relay_with(|_| {})
}

fn relay_with(change: impl FnOnce(&mut RelayConfig)) -> Relay {
    let relay = relay_of(change);
    relay.keys(&[
        "azure_mai",
        "openai",
        "elevenlabs",
        "groq",
        "echonova",
        "munsit",
    ]);
    relay
}

fn relay_without_keys() -> Relay {
    relay_of(|_| {})
}

fn relay_of(change: impl FnOnce(&mut RelayConfig)) -> Relay {
    let mut config = RelayConfig::built_in();
    config.calls.enabled = true;
    config.calls.keys = vec![signer().public()];
    change(&mut config);
    let stage = Arc::new(Stage::default());
    let for_engines = Arc::clone(&stage);
    let ears = Arc::new(SecondEars::made_by(
        config.ears.clone(),
        Box::new(move |id, _, _| {
            Ok(Arc::new(Pretends {
                info: registry::info(id).unwrap(),
                stage: Arc::clone(&for_engines),
            }))
        }),
    ));
    let calls = Calls::new(Arc::new(Shared::new(config)), "echoledger", ears.clone());
    Relay { calls, ears, stage }
}

impl Relay {
    /// What the server says about the companies' keys.
    fn keys(&self, companies: &[&str]) {
        self.new_keys(companies, "a");
    }

    fn new_keys(&self, companies: &[&str], key: &str) {
        use assist_relay::hearing::ears::Ears;
        let keys: serde_json::Map<String, Value> = companies
            .iter()
            .map(|company| ((*company).to_owned(), json!({"key": key})))
            .collect();
        let given = serde_json::from_value(json!({"keys": keys})).unwrap();
        self.ears.take_keys(given);
    }
}

// ---- The app: its keeper on one side of the connection, the relay on the other ----

const EAR2: &[&str] = &["ear2"];
const CALL: &str = "c-1";
/// The name the app gives its record: another thing than the call of the ticket.
const RECORD: &str = "c_1";

struct App {
    keeper: Keeper,
    socket: WebSocketStream<DuplexStream>,
    started: Instant,
    /// Every message the windows get, with the time since the end of the last line.
    seen: Vec<(u64, Value)>,
    /// What came from the relay for a line that nobody can hear.
    no_clip: Vec<String>,
    line_ended: Instant,
    /// Whether the relay wants sound at all: it says so first of all, and with every ticket.
    wants_sound: bool,
}

impl App {
    async fn new(relay: &Relay, rights: &[&str]) -> App {
        let now = unix_now();
        let claims = CallClaims {
            iss: "echoledger".into(),
            aud: CALL_AUDIENCE.into(),
            sub: "user-1".into(),
            ws: "ws-1".into(),
            sid: CALL.into(),
            dev: "device-1".into(),
            n: 1,
            rights: Some(rights.iter().map(|right| (*right).to_owned()).collect()),
            iat: now,
            exp: now + 600,
            jti: "t-1".into(),
            role: None,
        };
        let claims = relay.calls.admit(&signer().sign(&claims)).unwrap();
        let (near, far) = tokio::io::duplex(1024 * 1024);
        relay.calls.connect(claims, Wire::new(Box::new(far)));
        let state = json!({"contract": "1.1.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-25T11:00:00+03:00", "level": "needed",
            "sides": {"me": {"lang": "ar"}, "them": {"lang": "en"}}, "file_id": "p_1"});
        let first = Now {
            steady_ms: 1_000_000,
            rec_ms: 0,
        };
        let state = serde_json::from_value(state).unwrap();
        let (keeper, out) = Keeper::new(
            RECORD,
            first,
            state,
            Settings {
                hear_all_of_me: true,
            },
        );
        let started = Instant::now();
        let mut app = App {
            keeper,
            socket: WebSocketStream::from_raw_socket(near, Role::Client, None).await,
            started,
            seen: Vec::new(),
            no_clip: Vec::new(),
            line_ended: started,
            wants_sound: false,
        };
        let ready = app.socket.next().await.unwrap().unwrap();
        let ready: Value = serde_json::from_str(ready.to_text().unwrap()).unwrap();
        assert_eq!(ready["type"], "ready");
        app.wants_sound = ready["sound"] == true;
        app.give(out).await;
        app
    }

    fn at_ms(&self) -> u64 {
        self.started.elapsed().as_millis() as u64
    }

    fn now(&self) -> Now {
        Now {
            steady_ms: 1_000_000 + self.at_ms(),
            rec_ms: self.at_ms(),
        }
    }

    async fn send(&mut self, message: &Value) {
        let text = Message::Text(message.to_string().into());
        self.socket.send(text).await.expect("sent");
    }

    /// What the keeper says goes to the windows and to the relay, its jobs to the relay.
    async fn give(&mut self, out: Vec<Out>) {
        for out in out {
            match out {
                Out::Send(message) => {
                    let after = self.line_ended.elapsed().as_millis() as u64;
                    let message: Value = serde_json::from_str(&message.json).unwrap();
                    self.send(&message).await;
                    self.seen.push((after, message));
                }
                Out::Do(Job::SecondEar(job)) => {
                    let mut message = json!({"type": "job", "call": RECORD, "at_ms": self.at_ms(), "do": "second_ear", "data": job});
                    message["data"]["ear1"] = json!("soniox-rt-v6");
                    self.send(&message).await;
                }
                Out::Do(_) => {}
            }
        }
    }

    async fn put(&mut self, name: &str, data: Value) {
        let input: Input = serde_json::from_value(json!({"in": name, "data": data})).unwrap();
        let out = self.keeper.take(self.now(), input);
        self.give(out).await;
    }

    /// A result of the relay, as the app gives it to its keeper.
    async fn on_result(&mut self, result: &Value) {
        assert_eq!(result["type"], "result", "{result}");
        let (name, mut data) = match result["of"].as_str().unwrap() {
            "ear2" => ("settled", result["data"].clone()),
            "fact" => ("fact", result["data"].clone()),
            other => panic!("{other}"),
        };
        if let Some(why) = data.get("no_clip") {
            self.no_clip.push(why.as_str().unwrap().to_owned());
            return;
        }
        if name == "settled" {
            data["line_id"] = result["line_id"].clone();
            data["made_from"] = result["text"].clone();
        }
        self.put(name, data).await;
    }

    /// Lets `ms` go by: the keeper's clock runs, and everything the relay says is taken.
    async fn pass(&mut self, ms: u64) {
        let until = Instant::now() + Duration::from_millis(ms);
        loop {
            let due = self
                .keeper
                .next_ms()
                .map(|due| self.started + Duration::from_millis(due.saturating_sub(1_000_000)));
            let wake = due.map_or(until, |due| due.min(until));
            match timeout_at(wake, self.socket.next()).await {
                Ok(Some(Ok(Message::Text(text)))) => {
                    let message: Value = serde_json::from_str(text.as_str()).unwrap();
                    self.on_result(&message).await;
                }
                Ok(Some(Ok(_))) => {}
                Ok(other) => panic!("the connection ended: {other:?}"),
                Err(_) => {
                    let out = self.keeper.tick(self.now());
                    self.give(out).await;
                    if Instant::now() >= until {
                        return;
                    }
                    // The keeper's clock counts whole milliseconds.
                    sleep(Duration::from_millis(1)).await;
                }
            }
        }
    }

    /// The other side says `text` for two seconds, and the live engine ends the line. `unsure`: a word it is not sure of.
    async fn line(&mut self, text: &str, lang: &str, unsure: &str) {
        // Nobody speaks in the first half second of a call.
        let before = if self.at_ms() == 0 { 5 } else { 0 };
        let from = self.at_ms().next_multiple_of(100);
        for n in 0..before + 25 {
            self.piece(Side::Them, from + n * 100, voice()).await;
            self.pass(100).await;
        }
        let start_ms = from + before * 100;
        let end_ms = start_ms + 2_000;
        let words: Vec<Value> = text
            .split_whitespace()
            .map(|word| json!({"text": word, "conf": if word == unsure { 0.4 } else { 0.97 }}))
            .collect();
        self.line_ended = Instant::now();
        self.put(
            "end",
            json!({"side": "them", "ear_line": start_ms, "start_ms": start_ms, "end_ms": end_ms, "text": text, "words": words, "conf": 0.9, "lang": lang}),
        )
        .await;
    }

    /// 100 ms of sound, when the relay wants any.
    async fn piece(&mut self, side: Side, from_ms: u64, packets: &[Vec<u8>]) {
        if self.wants_sound {
            self.piece_all_the_same(side, from_ms, packets).await;
        }
    }

    async fn piece_all_the_same(&mut self, side: Side, from_ms: u64, packets: &[Vec<u8>]) {
        let packets: Vec<Packet> = packets
            .iter()
            .map(|bytes| Packet::new(Format::Opus, bytes).unwrap())
            .collect();
        let piece = write(side, from_ms, &packets).unwrap().as_ref().to_vec();
        self.socket
            .send(Message::Binary(piece.into()))
            .await
            .expect("sent");
    }

    /// The states the last line's only fact went through after `line.final`, each with its time after the end of the line.
    fn states(&self) -> Vec<(u64, String)> {
        let mut states: Vec<(u64, String)> = Vec::new();
        for (after, message) in &self.seen {
            let kind = message["type"].as_str().unwrap();
            let Some(fact) = message.pointer("/data/line/facts/0") else {
                continue;
            };
            if kind.starts_with("line.") || kind.starts_with("fact.") {
                let state = fact["state"].as_str().unwrap().to_owned();
                if states.last().is_none_or(|(_, last)| *last != state) {
                    states.push((*after, state));
                }
            }
        }
        states
    }

    /// The last line as the windows have it now.
    fn now_shown(&self) -> &Value {
        let lines = self.seen.iter().rev();
        lines
            .filter_map(|(_, message)| message.pointer("/data/line"))
            .next()
            .expect("a line")
    }
}

/// 100 ms of an invented voice.
fn voice() -> &'static [Vec<u8>] {
    static VOICE: OnceLock<Vec<Vec<u8>>> = OnceLock::new();
    VOICE.get_or_init(|| {
        let mut encoder = Encoder::new(Format::Opus).unwrap();
        let mut packet = |packet: usize| {
            let samples = std::array::from_fn(|n| {
                let at = (packet * 320 + n) as f32 / 16_000.0;
                ((at * 140.0 * std::f32::consts::TAU).sin() * 9_000.0) as i16
            });
            encoder.encode(&samples).unwrap().as_ref().to_vec()
        };
        (0..5).map(&mut packet).collect()
    })
}

const FIFTEEN: &str = "I can pay fifteen percent first.";
const FIFTY: &str = "I can pay fifty percent first.";

// ---- One line ----

#[tokio::test(start_paused = true)]
async fn two_ears_that_heard_the_same_make_the_price_clear() {
    let relay = relay();
    relay.stage.does("mai-2.5", says(600, FIFTEEN));
    let mut app = App::new(&relay, EAR2).await;
    app.line(FIFTEEN, "en", "").await;
    app.pass(8_000).await;
    let states = app.states();
    assert_eq!(states.len(), 2, "{states:?}");
    assert_eq!(
        (states[0].1.as_str(), states[1].1.as_str()),
        ("held", "clear")
    );
    assert!(states[1].0 <= 700, "{states:?}");
    let line = app.now_shown();
    assert_eq!(
        (&line["ears"], &line["ear2"]["agrees"]),
        (&json!(2), &json!(true))
    );
    let asked = relay.stage.asked();
    assert_eq!((asked.len(), asked[0].engine), (1, "mai-2.5"));
    assert_eq!(asked[0].clip_ms, 2_600, "the line with 0.3 s on both sides");
}

#[tokio::test(start_paused = true)]
async fn a_price_that_two_ears_heard_differently_is_a_question_at_once_and_never_clear() {
    let relay = relay();
    relay.stage.does("mai-2.5", says(600, FIFTY));
    let mut app = App::new(&relay, EAR2).await;
    app.line(FIFTEEN, "en", "").await;
    app.pass(10_000).await;
    let states = app.states();
    let names: Vec<&str> = states.iter().map(|(_, state)| state.as_str()).collect();
    assert_eq!(names, ["held", "checking", "ask"]);
    assert!(
        states[2].0 <= 750,
        "nobody waits for a third ear that is not there: {states:?}"
    );
    let fact = &app.now_shown()["facts"][0];
    let readings: Vec<&Value> = fact["readings"]
        .as_array()
        .unwrap()
        .iter()
        .map(|reading| &reading["value"])
        .collect();
    assert_eq!(readings, [&json!(15), &json!(50)]);
}

#[tokio::test(start_paused = true)]
async fn an_ordinary_word_that_stays_open_is_unsure_and_no_question() {
    let relay = relay();
    relay.stage.does(
        "mai-2.5",
        says(600, "We need the payment before the opening."),
    );
    let mut app = App::new(&relay, EAR2).await;
    app.line("We need the permit before the opening.", "en", "permit")
        .await;
    app.pass(10_000).await;
    let states = app.states();
    let last = states.last().map(|(_, state)| state.as_str());
    assert_eq!(last, Some("unsure"), "{states:?}");
    assert!(
        states
            .iter()
            .all(|(_, state)| state != "ask" && state != "clear")
    );
}

#[tokio::test(start_paused = true)]
async fn a_not_that_only_the_second_ear_heard_is_a_question() {
    let relay = relay();
    relay
        .stage
        .does("mai-2.5", says(600, "We will not deliver on Friday."));
    let mut app = App::new(&relay, EAR2).await;
    app.line("We will deliver on Friday.", "en", "").await;
    app.pass(10_000).await;
    let facts = app.now_shown()["facts"].as_array().unwrap().clone();
    let not = facts
        .iter()
        .find(|fact| fact["kind"] == "not")
        .expect("the lost not");
    assert_eq!(not["state"], "ask", "{facts:?}");
    let asked_at = app
        .seen
        .iter()
        .find(|(_, message)| message["type"] == "fact.ask")
        .map(|(after, _)| *after);
    assert!(asked_at.is_some_and(|after| after <= 750), "{asked_at:?}");
}

// ---- The row ----

#[tokio::test(start_paused = true)]
async fn a_late_engine_gets_help_after_900_ms_and_its_own_answer_can_still_open_a_doubt() {
    let relay = relay();
    relay.stage.does("mai-2.5", says(2_500, FIFTY));
    relay.stage.does("gpt-transcribe", says(250, FIFTEEN));
    let mut app = App::new(&relay, EAR2).await;
    app.line(FIFTEEN, "en", "").await;
    app.pass(2_000).await;
    let states = app.states();
    assert_eq!(states.last().unwrap().1, "clear");
    assert!(
        (1_150..=1_250).contains(&states.last().unwrap().0),
        "{states:?}"
    );
    let words = app.now_shown()["shown"]["text"].clone();
    app.pass(6_000).await;
    assert_eq!(
        app.states().last().unwrap().1,
        "ask",
        "the first engine heard fifty"
    );
    assert!(
        app.now_shown()["shown"]["text"]
            .as_str()
            .unwrap()
            .contains("fifteen")
            || words != app.now_shown()["shown"]["text"]
    );
    assert_eq!(relay.stage.who(), ["mai-2.5", "gpt-transcribe"]);
}

#[tokio::test(start_paused = true)]
async fn an_engine_that_is_down_busy_or_has_a_refused_key_is_passed_over() {
    for error in [
        EngineError::Network,
        EngineError::RateLimited { retry_after: None },
        EngineError::Auth,
    ] {
        let relay = relay();
        relay.stage.does("mai-2.5", fails(50, error));
        relay.stage.does("gpt-transcribe", says(500, FIFTEEN));
        let mut app = App::new(&relay, EAR2).await;
        app.line(FIFTEEN, "en", "").await;
        app.pass(7_000).await;
        let states = app.states();
        assert_eq!(states.last().unwrap().1, "clear", "{error:?}");
        assert!(states.last().unwrap().0 <= 700, "{error:?}: {states:?}");
    }
}

#[tokio::test(start_paused = true)]
async fn a_refused_key_is_not_tried_again_until_the_server_gives_another() {
    let relay = relay();
    relay.stage.does("mai-2.5", fails(50, EngineError::Auth));
    relay.stage.does("gpt-transcribe", says(300, FIFTEEN));
    let mut app = App::new(&relay, EAR2).await;
    app.line(FIFTEEN, "en", "").await;
    app.pass(2_000).await;
    assert_eq!(relay.stage.who(), ["mai-2.5", "gpt-transcribe"]);
    app.line(FIFTEEN, "en", "").await;
    app.pass(2_000).await;
    assert_eq!(relay.stage.who(), ["gpt-transcribe"]);
    relay.stage.does("mai-2.5", says(300, FIFTEEN));
    relay.new_keys(&["azure_mai", "openai"], "b");
    app.line(FIFTEEN, "en", "").await;
    app.pass(2_000).await;
    assert_eq!(relay.stage.who(), ["mai-2.5"]);
}

#[tokio::test(start_paused = true)]
async fn when_nobody_can_hear_a_line_the_app_is_told_at_once() {
    let relay = relay_without_keys();
    let mut app = App::new(&relay, EAR2).await;
    app.line(FIFTEEN, "en", "").await;
    app.pass(100).await;
    assert_eq!(app.no_clip, ["no_ear"], "no company has a key");

    relay.keys(&["azure_mai", "openai"]);
    app.line(FIFTEEN, "en", "").await;
    app.pass(300).await;
    assert_eq!(app.no_clip, ["no_ear", "no_ear"], "both are down");
    assert_eq!(relay.stage.who(), ["mai-2.5", "gpt-transcribe"]);
    app.pass(8_000).await;
    assert_eq!(
        app.states().last().unwrap().1,
        "not_checked",
        "one ear is not enough for a price"
    );
}

#[tokio::test(start_paused = true)]
async fn words_in_the_wrong_letters_are_no_answer() {
    let relay = relay();
    relay
        .stage
        .does("mai-2.5", says(300, "मैं पहले पंद्रह फीसद दे सकता हूँ"));
    relay.stage.does(
        "gpt-transcribe",
        says(300, "میں پہلے پندرہ فیصد دے سکتا ہوں"),
    );
    let mut app = App::new(&relay, EAR2).await;
    app.line("میں پہلے پندرہ فیصد دے سکتا ہوں", "ur", "").await;
    app.pass(7_000).await;
    assert_eq!(relay.stage.who(), ["mai-2.5", "gpt-transcribe"]);
    assert_eq!(app.states().last().unwrap().1, "clear");
    assert_eq!(app.now_shown()["ear2"]["agrees"], true);
}

#[tokio::test(start_paused = true)]
async fn each_language_has_its_own_row() {
    for (text, lang, row) in [
        ("أقدر أدفع سبعة آلاف ريال", "ar", ["mai-2.5", "sada"]),
        (
            "أقدر أدفع سبعة آلاف ريال بعد launch",
            "ar",
            ["mai-2.5", "munsit-en-ar"],
        ),
        (
            "میں سات ہزار ریال دے سکتا ہوں",
            "ur",
            ["mai-2.5", "gpt-transcribe"],
        ),
    ] {
        let relay = relay();
        let mut app = App::new(&relay, EAR2).await;
        app.line(text, lang, "").await;
        app.pass(1_000).await;
        let asked = relay.stage.asked();
        let who: Vec<&str> = asked.iter().take(2).map(|asked| asked.engine).collect();
        assert_eq!(who, row, "{text}");
        assert!(
            asked.iter().all(|asked| asked.language == lang),
            "{asked:?}"
        );
    }
}

// ---- The call ----

#[tokio::test(start_paused = true)]
async fn the_names_of_the_call_reach_the_engine_those_in_the_letters_of_the_line_first() {
    let relay = relay();
    relay
        .stage
        .does("mai-2.5", says(300, "Has Faisal seen it?"));
    let mut app = App::new(&relay, EAR2).await;
    app.line("Has Faisal seen it?", "en", "").await;
    app.pass(2_000).await;
    assert_eq!(
        relay.stage.asked()[0].names,
        Vec::<String>::new(),
        "most calls have none"
    );
    let names = json!({"names": [
        {"id": "p1", "kind": "person", "forms": ["فيصل", "Faisal"]},
        {"id": "c1", "kind": "company", "forms": ["Noor Trading"]},
    ]});
    let message = json!({"type": "names", "call": RECORD, "at_ms": 1, "data": names});
    app.send(&message).await;
    app.line("Has Faisal seen it?", "en", "").await;
    app.pass(2_000).await;
    assert_eq!(
        relay.stage.asked()[1].names,
        ["Faisal", "Noor Trading", "فيصل"]
    );

    // The person's file is taken away, and the names may be from it: what an engine makes with them now is not wanted any
    // more, and the next line is heard without them.
    relay
        .stage
        .does("mai-2.5", says(3_000, "Has Faisal seen it?"));
    app.line("Has Faisal seen it?", "en", "").await;
    app.pass(1_000).await;
    assert_eq!(relay.stage.asked().len(), 3);
    relay.calls.take_right(CALL, Until::now(1), "file");
    app.pass(8_000).await;
    assert_eq!(app.now_shown()["ears"], 1, "one ear, and no answer");
    relay
        .stage
        .does("mai-2.5", says(300, "Has Faisal seen it?"));
    app.line("Has Faisal seen it?", "en", "").await;
    app.pass(2_000).await;
    assert_eq!(relay.stage.asked()[3].names, Vec::<String>::new());
    assert_eq!(app.now_shown()["ears"], 2);

    // The app sends them again and then begins a new record: they were for the one before.
    app.send(&message).await;
    let say = |kind: &str, data: Value| json!({"type": kind, "call": "c_2", "at_ms": 0, "do": "second_ear", "data": data});
    app.send(&say("call.state", json!({"state": "live", "checks": "on"})))
        .await;
    for n in 0..30 {
        app.piece(Side::Them, n * 100, voice()).await;
        sleep(Duration::from_millis(100)).await;
    }
    let line = json!({"line_id": "them-1", "side": "them", "start_ms": 500, "end_ms": 2_500, "lang": "en", "heard": "Has Faisal seen it?"});
    app.send(&say("job", line)).await;
    sleep(Duration::from_secs(1)).await;
    assert_eq!(relay.stage.asked()[4].names, Vec::<String>::new());
}

#[tokio::test(start_paused = true)]
async fn without_the_right_no_engine_hears_anything_and_the_captions_are_the_same() {
    let relay = relay();
    relay.stage.does("mai-2.5", says(300, FIFTY));
    let mut without = App::new(&relay, &["checks"]).await;
    without.line(FIFTEEN, "en", "").await;
    without.pass(8_000).await;
    assert_eq!(relay.stage.who(), Vec::<&str>::new());

    // An app that sends sound all the same hears once that it may not, and not with every piece.
    for n in 0..50 {
        without
            .piece_all_the_same(Side::Them, 20_000 + n * 100, voice())
            .await;
        sleep(Duration::from_millis(100)).await;
    }
    let mut told = Vec::new();
    let until = Instant::now() + Duration::from_secs(5);
    while let Ok(Some(Ok(message))) = timeout_at(until, without.socket.next()).await {
        if let Message::Text(text) = message {
            told.push(serde_json::from_str::<Value>(text.as_str()).unwrap()["code"].clone());
        }
    }
    assert_eq!(told, ["not_allowed"]);
    assert_eq!(relay.stage.who(), Vec::<&str>::new());

    // The same call with a relay that has no engine: every message to the windows is the same.
    let nobody = relay_without_keys();
    let mut beside = App::new(&nobody, EAR2).await;
    beside.line(FIFTEEN, "en", "").await;
    beside.pass(8_000).await;
    let messages = |app: &App| -> Vec<Value> {
        app.seen
            .iter()
            .map(|(_, message)| message.clone())
            .collect()
    };
    assert_eq!(messages(&without), messages(&beside));
}

// ---- An early start ----

impl App {
    /// The other side speaks for `voice_ms`. 0.7 s after that, without going on, the live engine ends the line.
    async fn says(&mut self, voice_ms: u64, text: &str, lang: &str) {
        let start_ms = self.speaks(voice_ms).await;
        self.is_quiet(700).await;
        self.ends(start_ms, start_ms + voice_ms, text, lang).await;
    }

    async fn speaks(&mut self, ms: u64) -> u64 {
        self.plays(ms, voice()).await
    }

    async fn is_quiet(&mut self, ms: u64) -> u64 {
        self.plays(ms, silence()).await
    }

    /// `ms` of this sound, a piece each 100 ms, each sent when it is over. Where it began.
    async fn plays(&mut self, ms: u64, packets: &[Vec<u8>]) -> u64 {
        let start_ms = self.at_ms().next_multiple_of(100);
        for n in 0..ms / 100 {
            let from_ms = start_ms + n * 100;
            let wait = (from_ms + 100).saturating_sub(self.at_ms());
            self.pass(wait).await;
            self.piece(Side::Them, from_ms, packets).await;
        }
        start_ms
    }

    async fn ends(&mut self, start_ms: u64, end_ms: u64, text: &str, lang: &str) {
        let words: Vec<Value> = text
            .split_whitespace()
            .map(|word| json!({"text": word, "conf": 0.97}))
            .collect();
        self.line_ended = self.started + Duration::from_millis(end_ms);
        self.put(
            "end",
            json!({"side": "them", "ear_line": start_ms, "start_ms": start_ms, "end_ms": end_ms, "text": text, "words": words, "conf": 0.9, "lang": lang}),
        )
        .await;
    }
}

fn silence() -> &'static [Vec<u8>] {
    static SILENCE: OnceLock<Vec<Vec<u8>>> = OnceLock::new();
    SILENCE.get_or_init(|| {
        let mut encoder = Encoder::new(Format::Opus).unwrap();
        let mut packet = |_| encoder.encode(&[0; 320]).unwrap().as_ref().to_vec();
        (0..5).map(&mut packet).collect()
    })
}

/// A call whose language is known, and its engines have heard one line.
async fn after_a_line(relay: &Relay) -> App {
    relay.stage.does("mai-2.5", says(600, "Good morning."));
    let mut app = App::new(relay, EAR2).await;
    app.says(1_000, "Good morning.", "en").await;
    app.is_quiet(2_000).await;
    assert_eq!(
        relay.stage.who(),
        ["mai-2.5"],
        "the first line has no early start"
    );
    app.seen.clear();
    app
}

#[tokio::test(start_paused = true)]
async fn an_engine_that_starts_at_the_pause_has_the_answer_when_the_line_is_finished() {
    for (early, after) in [(true, 1_000), (false, 1_400)] {
        let relay = relay_with(|config| config.ears.early = early);
        let mut app = after_a_line(&relay).await;
        relay.stage.does("mai-2.5", says(600, FIFTEEN));
        app.says(2_000, FIFTEEN, "en").await;
        app.is_quiet(2_000).await;
        let states = app.states();
        assert_eq!(states.last().unwrap().1, "clear");
        assert!(
            (after - 200..=after).contains(&states.last().unwrap().0),
            "early: {early}, {states:?}"
        );
        let asked = relay.stage.asked();
        assert_eq!(asked.len(), 1, "one clip in both cases: {asked:?}");
        assert!((2_550..=2_700).contains(&asked[0].clip_ms), "{asked:?}");
    }
}

#[tokio::test(start_paused = true)]
async fn who_goes_on_is_heard_again_as_a_whole_and_the_early_words_count_for_nothing() {
    let relay = relay();
    let mut app = after_a_line(&relay).await;
    relay.stage.does("mai-2.5", says(600, "I can pay fifty."));
    let start_ms = app.speaks(1_000).await;
    app.is_quiet(400).await;
    relay.stage.does("mai-2.5", says(600, FIFTEEN));
    app.speaks(1_000).await;
    app.is_quiet(700).await;
    app.ends(start_ms, start_ms + 2_400, FIFTEEN, "en").await;
    app.is_quiet(2_000).await;
    assert_eq!(app.states().last().unwrap().1, "clear");
    assert!(
        app.now_shown()["facts"][0]["readings"]
            .as_array()
            .unwrap()
            .len()
            == 1
    );
    let clips: Vec<u64> = relay
        .stage
        .asked()
        .iter()
        .map(|asked| asked.clip_ms)
        .collect();
    assert_eq!(clips.len(), 2, "{clips:?}");
    assert!(clips[0] < 1_700 && clips[1] > 2_900, "{clips:?}");
}

#[tokio::test(start_paused = true)]
async fn a_line_in_another_language_or_place_gets_a_clip_of_its_own() {
    // They change to Arabic; or the live engine makes two lines of what was said without a pause.
    // What is left of it is the beginning of the next one, for which an engine starts again.
    for (cut_ms, text, lang, clips) in [
        (0, "أقدر أدفع سبعة آلاف ريال", "ar", 2),
        (900, FIFTEEN, "en", 3),
    ] {
        let relay = relay();
        let mut app = after_a_line(&relay).await;
        relay.stage.does("mai-2.5", says(600, text));
        let start_ms = app.speaks(2_000).await;
        app.is_quiet(700).await;
        app.ends(start_ms, start_ms + 2_000 - cut_ms, text, lang)
            .await;
        app.is_quiet(2_000).await;
        let asked = relay.stage.asked();
        assert_eq!(asked.len(), clips, "{asked:?}");
        assert_eq!(asked[1].language, lang);
        assert_eq!(asked[1].clip_ms, 2_600 - cut_ms);
        assert_eq!(app.states().last().unwrap().1, "clear", "{text}");
    }
}

#[tokio::test(start_paused = true)]
async fn nothing_starts_early_without_the_right_or_for_our_own_user() {
    let relay = relay();
    relay.stage.does("mai-2.5", says(600, FIFTEEN));
    let mut app = App::new(&relay, &["checks"]).await;
    app.says(1_000, "Good morning.", "en").await;
    app.says(2_000, FIFTEEN, "en").await;
    app.is_quiet(1_000).await;
    assert_eq!(relay.stage.who(), Vec::<&str>::new());

    let relay = self::relay();
    let mut app = after_a_line(&relay).await;
    let start_ms = app.at_ms().next_multiple_of(100);
    for n in 0..30 {
        let packets = if n < 20 { voice() } else { silence() };
        app.piece(Side::Me, start_ms + n * 100, packets).await;
        app.pass(100).await;
    }
    assert_eq!(relay.stage.who(), Vec::<&str>::new());
}

#[tokio::test(start_paused = true)]
async fn a_new_record_starts_early_in_its_own_language_and_from_its_own_beginning() {
    let relay = relay();
    let mut app = after_a_line(&relay).await;
    app.says(3_000, FIFTEEN, "en").await;
    app.is_quiet(1_000).await;
    relay.stage.who();
    relay.stage.does("mai-2.5", says(600, "صباح الخير"));

    let say = |kind: &str, data: Value| json!({"type": kind, "call": "c_2", "at_ms": 0, "do": "second_ear", "data": data});
    let state = json!({"state": "live", "checks": "on"});
    app.send(&say("call.state", state)).await;
    let pieces = [(1_000, voice()), (1_000, silence()), (1_500, voice())];
    let mut at_ms = 0;
    for (ms, packets) in pieces {
        if at_ms == 2_000 {
            // Its first line is over before the last one of the other record was.
            let line = json!({"line_id": "them-1", "side": "them", "start_ms": 0, "end_ms": 1_000, "lang": "ar", "heard": "صباح الخير"});
            app.send(&say("job", line)).await;
            sleep(Duration::from_secs(1)).await;
            assert_eq!(relay.stage.who().len(), 1);
        }
        for _ in 0..ms / 100 {
            app.piece(Side::Them, at_ms, packets).await;
            sleep(Duration::from_millis(100)).await;
            at_ms += 100;
        }
    }
    for n in 0..8 {
        app.piece(Side::Them, at_ms + n * 100, silence()).await;
        sleep(Duration::from_millis(100)).await;
    }
    let asked = relay.stage.asked();
    assert_eq!(asked.len(), 1, "it starts before the line is over");
    assert_eq!(asked[0].language, "ar");
}
