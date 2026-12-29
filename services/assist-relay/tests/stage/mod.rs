//! What the tests of a captioned call share: engines and a judge that only pretend, the relay as relay.toml sets it up, and the
//! app with its real keeper on the other side of the connection. All words and names are invented, and the clock is the test's own.

#![allow(
    dead_code,
    unreachable_pub,
    missing_debug_implementations,
    clippy::unwrap_used,
    clippy::expect_used,
    clippy::panic,
    reason = "not every test file uses everything, and a test may end here"
)]

use std::collections::{HashMap, VecDeque};
use std::sync::{Arc, Mutex, OnceLock};
use std::time::Duration;

use assist_relay::config::{RelayConfig, Shared};
use assist_relay::hearing::ears::SecondEars;
use assist_relay::hearing::ticket::{CALL_AUDIENCE, CallClaims, CallSigner};
use assist_relay::hearing::{Calls, Wire};
use assist_relay::time::unix_now;
use futures_util::{SinkExt, StreamExt};
use madad_engines::engine::{Pending, Word};
use madad_engines::{
    Ask, Choice, Clip, ClipEngine, EngineError, Heard, Info, Judge, JudgeAsk, Verdict, registry,
};
use madad_record::{Input, Job, Keeper, Now, Out, Settings};
use madad_sound::frame::write;
use madad_sound::{Encoder, Format, Packet, Side};
use serde_json::{Value, json};
use tokio::io::{AsyncRead, AsyncWrite, DuplexStream};
use tokio::time::{Instant, sleep, timeout_at};
use tokio_tungstenite::WebSocketStream;
use tokio_tungstenite::tungstenite::Message;
use tokio_tungstenite::tungstenite::protocol::Role;

// ---- Engines that pretend ----

/// What an engine does with a clip.
#[derive(Debug, Clone, Copy)]
pub struct Does {
    pub after_ms: u64,
    pub says: Result<&'static str, EngineError>,
}

pub fn says(after_ms: u64, words: &'static str) -> Does {
    Does {
        after_ms,
        says: Ok(words),
    }
}

pub fn fails(after_ms: u64, error: EngineError) -> Does {
    Does {
        after_ms,
        says: Err(error),
    }
}

/// "|300 The price |900 is": the words of an answer with their times in the clip. A mark says when the next word begins, and each word lasts 200
/// ms. Without a mark the engine gives no times.
fn with_times(marked: &str) -> (String, Vec<Word>) {
    let mut at = None;
    let (mut said, mut words) = (Vec::new(), Vec::new());
    for word in marked.split_whitespace() {
        if let Some(ms) = word.strip_prefix('|') {
            at = Some(ms.parse::<u64>().unwrap());
            continue;
        }
        said.push(word);
        if let Some(start_ms) = at {
            at = Some(start_ms + 200);
            words.push(Word {
                text: word.to_owned(),
                start_ms,
                end_ms: start_ms + 200,
                confidence: None,
            });
        }
    }
    if words.is_empty() {
        return (marked.to_owned(), words);
    }
    (said.join(" "), words)
}

/// What a judge does with a question.
#[derive(Debug, Clone, Copy)]
pub enum Says {
    /// It chooses the reading with these words in it.
    Reading(&'static str),
    A,
    /// Words of its own: never a vote.
    Other(&'static str),
    CannotTell,
}

/// One clip an engine was asked to hear.
#[derive(Debug, Clone, PartialEq)]
pub struct Asked {
    pub engine: &'static str,
    pub language: String,
    pub names: Vec<String>,
    pub clip_ms: u64,
}

/// One question a judge was asked: everything it got beside the clip.
#[derive(Debug, Clone, PartialEq)]
pub struct Judged {
    pub judge: &'static str,
    pub sentence: String,
    pub a: String,
    pub b: String,
    pub clip_ms: u64,
}

/// What every engine and judge does, and what they were asked.
#[derive(Debug, Default)]
pub struct Stage {
    /// One after the other; the last one for every clip after it.
    pub does: Mutex<HashMap<&'static str, VecDeque<Does>>>,
    pub asked: Mutex<Vec<Asked>>,
    pub judge: Mutex<Option<(u64, Says)>>,
    pub judged: Mutex<Vec<Judged>>,
}

impl Stage {
    pub fn does(&self, engine: &'static str, does: Does) {
        self.does_first(engine, &[does]);
    }

    /// The first clip gets the first answer, and the last answer is for every clip after it.
    pub fn does_first(&self, engine: &'static str, does: &[Does]) {
        let mut all = self.does.lock().unwrap();
        all.insert(engine, does.iter().copied().collect());
    }

    /// What the first judge does. Without this no judge answers.
    pub fn judge_says(&self, after_ms: u64, says: Says) {
        *self.judge.lock().unwrap() = Some((after_ms, says));
    }

    pub fn judged(&self) -> Vec<Judged> {
        self.judged.lock().unwrap().clone()
    }

    pub fn asked(&self) -> Vec<Asked> {
        self.asked.lock().unwrap().clone()
    }

    /// Which engines were asked, in their order. Forgets it.
    pub fn who(&self) -> Vec<&'static str> {
        let asked = std::mem::take(&mut *self.asked.lock().unwrap());
        asked.into_iter().map(|asked| asked.engine).collect()
    }
}

#[derive(Debug)]
pub struct Pretends {
    pub info: &'static Info,
    pub stage: Arc<Stage>,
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
        let does = self
            .stage
            .does
            .lock()
            .unwrap()
            .get_mut(self.info.id)
            .and_then(|does| match does.len() {
                0 | 1 => does.front().copied(),
                _ => does.pop_front(),
            })
            .unwrap_or(fails(0, EngineError::Network));
        Box::pin(async move {
            sleep(Duration::from_millis(does.after_ms)).await;
            let (text, words) = with_times(does.says?);
            Ok(Heard {
                engine: self.info.id,
                model: self.info.models[0],
                text,
                words,
                confidence: None,
                ms: does.after_ms,
                billed_ms: clip.ms(),
                cost_micro_usd: self.info.price.sound_cost(clip.ms(), ask.terms.len()),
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

#[derive(Debug)]
pub struct PretendsJudge {
    pub info: &'static Info,
    pub stage: Arc<Stage>,
}

impl Judge for PretendsJudge {
    fn info(&self) -> &'static Info {
        self.info
    }

    fn decide<'a>(
        &'a self,
        clip: &'a Clip,
        ask: &'a JudgeAsk<'a>,
    ) -> Pending<'a, Result<Verdict, EngineError>> {
        self.stage.judged.lock().unwrap().push(Judged {
            judge: self.info.id,
            sentence: ask.sentence.to_owned(),
            a: ask.a.to_owned(),
            b: ask.b.to_owned(),
            clip_ms: clip.ms(),
        });
        let does = *self.stage.judge.lock().unwrap();
        let choice = does.map(|(_, says)| match says {
            Says::Reading(words) if ask.a.contains(words) => Choice::A,
            Says::Reading(words) if ask.b.contains(words) => Choice::B,
            Says::A => Choice::A,
            Says::Other(words) => Choice::Other(words.to_owned()),
            Says::Reading(_) | Says::CannotTell => Choice::CannotTell,
        });
        Box::pin(async move {
            let (after_ms, choice) = does
                .zip(choice)
                .map(|((ms, _), choice)| (ms, choice))
                .ok_or(EngineError::Network)?;
            sleep(Duration::from_millis(after_ms)).await;
            Ok(Verdict {
                judge: self.info.id,
                model: self.info.models[0],
                choice,
                ms: after_ms,
                cost_micro_usd: 1_000,
            })
        })
    }

    fn set_enabled(&self, _: bool) {}

    fn give_way(&self, _: Duration) {}
}

// ---- The relay ----

pub struct Relay {
    pub calls: Arc<Calls>,
    pub ears: Arc<SecondEars>,
    pub stage: Arc<Stage>,
}

pub fn signer() -> CallSigner {
    CallSigner::new("test-key", &[7; 32]).unwrap()
}

/// The relay as relay.toml sets it up, with the keys of all companies in its row.
pub fn relay() -> Relay {
    relay_with(|_| {})
}

pub fn relay_with(change: impl FnOnce(&mut RelayConfig)) -> Relay {
    let relay = relay_of(change);
    relay.keys(&[
        "azure_mai",
        "openai",
        "elevenlabs",
        "groq",
        "echonova",
        "munsit",
        "gemini",
    ]);
    relay
}

pub fn relay_without_keys() -> Relay {
    relay_of(|_| {})
}

pub fn relay_of(change: impl FnOnce(&mut RelayConfig)) -> Relay {
    relay_made(change, |config, ears| {
        Calls::new(config, "echoledger", ears)
    })
}

/// The same with calls that know more than their ears: the checks, a server.
pub fn relay_made(
    change: impl FnOnce(&mut RelayConfig),
    calls: impl FnOnce(Arc<Shared<RelayConfig>>, Arc<SecondEars>) -> Arc<Calls>,
) -> Relay {
    let mut config = RelayConfig::built_in();
    config.calls.enabled = true;
    config.calls.keys = vec![signer().public()];
    change(&mut config);
    let stage = Arc::new(Stage::default());
    let (for_engines, for_judges) = (Arc::clone(&stage), Arc::clone(&stage));
    let ears = Arc::new(SecondEars::made_by(
        config.ears.clone(),
        config.again.clone(),
        Box::new(move |id, _, _| {
            Ok(Arc::new(Pretends {
                info: registry::info(id).unwrap(),
                stage: Arc::clone(&for_engines),
            }))
        }),
        Box::new(move |id, _, _| {
            Ok(Arc::new(PretendsJudge {
                info: registry::info(id).unwrap(),
                stage: Arc::clone(&for_judges),
            }))
        }),
    ));
    let calls = calls(Arc::new(Shared::new(config)), ears.clone());
    Relay { calls, ears, stage }
}

impl Relay {
    /// What the server says about the companies' keys.
    pub fn keys(&self, companies: &[&str]) {
        self.new_keys(companies, "a");
    }

    pub fn new_keys(&self, companies: &[&str], key: &str) {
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

pub const EAR2: &[&str] = &["ear2"];
pub const AGAIN: &[&str] = &["ear2", "again"];
pub const CALL: &str = "c-1";
/// The name the app gives the record of that call: another thing than the call of the ticket.
pub const RECORD: &str = "c_1";
/// The person whose file our user chose for that call.
pub const FILE: &str = "p_1";

/// Over a pipe in this process, or over any other connection ([`App::over`]).
pub struct App<S = DuplexStream> {
    /// The record of this call, as the app names it.
    pub record: String,
    pub keeper: Keeper,
    pub socket: WebSocketStream<S>,
    pub started: Instant,
    /// Where the recording was at that moment.
    pub began_at_ms: u64,
    /// Every message the windows get, with the time since the end of the last line.
    pub seen: Vec<(u64, Value)>,
    /// What came from the relay for a line that nobody can hear.
    pub no_clip: Vec<String>,
    /// Each fact the relay has listened to again, as the relay itself says it. The keeper may end it in another way.
    pub facts: Vec<Value>,
    /// Everything the relay said, as it came and in its order, apart from its tickets.
    pub results: Vec<Value>,
    /// An app of today, built before the marks of the ears' vote: its keeper does not know the word `vote` in news about a fact.
    pub of_today: bool,
    /// What the relay said about the checks of this call: the code, and the words for the user.
    pub told: Vec<(String, String)>,
    /// Which names the relay said it works with, each time: the file they are of, and every spelling.
    pub names: Vec<(Option<String>, Vec<Vec<String>>)>,
    /// What the relay itself wrote for our user, before the keeper took it.
    pub written: Vec<Value>,
    /// The jobs the keeper gave beside those for a second ear.
    pub jobs: Vec<&'static str>,
    pub line_ended: Instant,
    /// Whether the relay wants sound at all: it says so first of all, and with every ticket.
    wants_sound: bool,
    /// 100 ms of the voice that says the lines.
    pub voice: Vec<Vec<u8>>,
    /// Up to where the sound of me and of them was sent.
    sent_ms: [u64; 2],
    /// Where the recording stands still now, and how long it has stood still before.
    stands_at_ms: Option<u64>,
    stood_ms: u64,
    /// What the live engine's side says about the sound of a line, `gaps` for one.
    pub sound: Option<&'static str>,
    /// Whose engine writes the lines live from now on, as the app says it with each of them. `None`: it says nothing, and the job for the
    /// second ear says it for it, unless it is an older app.
    pub live: Option<&'static str>,
    /// An app that does not know whose engine writes: its jobs go out as they are.
    pub is_older: bool,
    /// When ear 1 heard each word of a line, from its start on. Empty: it does not say.
    pub said: Vec<[u64; 2]>,
    /// The connection takes nothing: what the keeper gives out for the relay waits here, with the time of it.
    pub held: Option<Vec<(Now, Out)>>,
}

/// What the first ticket of a call says, with all the money a call can have.
pub fn claims(rights: &[&str], call: &str, user: &str) -> CallClaims {
    let now = unix_now();
    CallClaims {
        iss: "echoledger".into(),
        aud: CALL_AUDIENCE.into(),
        sub: user.into(),
        ws: "ws-1".into(),
        sid: call.into(),
        dev: "device-1".into(),
        n: 1,
        rights: Some(rights.iter().map(|right| (*right).to_owned()).collect()),
        cents: Some(50),
        iat: now,
        exp: now + 600,
        jti: "t-1".into(),
        role: None,
        // The file that the app names in the state of the call (App::with), as the first choice of our user.
        file_id: Some(FILE.into()),
        file_v: Some(1),
        pack_v: None,
        translator: None,
        quiet: None,
        trial: None,
        langs: None,
    }
}

/// The ticket number `n` of a call.
pub fn ticket(rights: &[&str], call: &str, user: &str, n: u64) -> String {
    let claims = CallClaims {
        n,
        ..claims(rights, call, user)
    };
    signer().sign(&claims)
}

impl App {
    pub async fn new(relay: &Relay, rights: &[&str]) -> App {
        App::in_call(relay, rights, CALL).await
    }

    pub async fn in_call(relay: &Relay, rights: &[&str], call: &'static str) -> App {
        App::of(relay, rights, call, "user-1").await
    }

    pub async fn of(relay: &Relay, rights: &[&str], call: &'static str, user: &str) -> App {
        App::with(relay, call, claims(rights, call, user)).await
    }

    /// A new connection, and whether the relay wants sound.
    async fn connect(relay: &Relay, claims: &CallClaims) -> (WebSocketStream<DuplexStream>, bool) {
        let claims = relay.calls.admit(&signer().sign(claims)).unwrap();
        let (near, far) = tokio::io::duplex(1024 * 1024);
        relay.calls.connect(claims, Wire::new(Box::new(far)));
        let mut socket = WebSocketStream::from_raw_socket(near, Role::Client, None).await;
        let ready = socket.next().await.unwrap().unwrap();
        let ready: Value = serde_json::from_str(ready.to_text().unwrap()).unwrap();
        assert_eq!(ready["type"], "ready");
        (socket, ready["sound"] == true)
    }

    /// The call goes on with this relay, which knows nothing of it: the app tells it its state, and the deal behind that.
    pub async fn moves_to(&mut self, relay: &Relay, claims: &CallClaims) {
        self.goes_on_with(relay, claims, &["call.state", "agreed.changed"]).await;
    }

    /// The same in a call in which nothing was agreed yet.
    pub async fn moves_without_a_deal(&mut self, relay: &Relay, claims: &CallClaims) {
        self.goes_on_with(relay, claims, &["call.state"]).await;
    }

    async fn goes_on_with(&mut self, relay: &Relay, claims: &CallClaims, says: &[&str]) {
        self.put("relay", json!("away")).await;
        (self.socket, self.wants_sound) = App::connect(relay, claims).await;
        // It gets the sound of the recording from here on.
        self.sent_ms = [self.at_ms().next_multiple_of(100); 2];
        for kind in says {
            let mut seen = self.seen.iter().rev().map(|(_, message)| message);
            let last = seen.find(|message| message["type"] == *kind).cloned();
            self.send(&last.expect("the app has said it")).await;
        }
        self.put("relay", json!("new")).await;
    }

    /// The app with this ticket.
    pub async fn with(relay: &Relay, call: &'static str, claims: CallClaims) -> App {
        let (socket, wants_sound) = App::connect(relay, &claims).await;
        App::over(socket, wants_sound, call, 0).await
    }
}

impl<S: AsyncRead + AsyncWrite + Unpin> App<S> {
    /// The app on a connection that is open already, `began_at_ms` after the start of its recording. `wants_sound`: what the
    /// relay said first of all.
    pub async fn over(
        socket: WebSocketStream<S>,
        wants_sound: bool,
        call: &str,
        began_at_ms: u64,
    ) -> App<S> {
        let state = json!({"contract": "1.1.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-25T11:00:00+03:00", "level": "needed",
            "sides": {"me": {"lang": "ar"}, "them": {"lang": "en"}}, "file_id": FILE});
        let first = Now {
            steady_ms: 1_000_000,
            rec_ms: began_at_ms,
        };
        let state = serde_json::from_value(state).unwrap();
        let record = call.replacen("c-", "c_", 1);
        let (keeper, out) = Keeper::new(
            &record,
            first,
            state,
            Settings {
                hear_all_of_me: true,
            },
        );
        let started = Instant::now();
        let mut app = App {
            record,
            keeper,
            socket,
            started,
            began_at_ms,
            seen: Vec::new(),
            no_clip: Vec::new(),
            facts: Vec::new(),
            results: Vec::new(),
            of_today: false,
            told: Vec::new(),
            names: Vec::new(),
            written: Vec::new(),
            jobs: Vec::new(),
            line_ended: started,
            wants_sound,
            voice: voice().to_vec(),
            sent_ms: [began_at_ms; 2],
            stands_at_ms: None,
            stood_ms: 0,
            sound: None,
            live: None,
            is_older: false,
            said: Vec::new(),
            held: None,
        };
        app.give(out).await;
        app
    }

    /// Where the recording is now.
    pub fn at_ms(&self) -> u64 {
        let runs_ms = self.started.elapsed().as_millis() as u64 - self.stood_ms;
        self.stands_at_ms.unwrap_or(self.began_at_ms + runs_ms)
    }

    /// The recording is paused for `ms`, and goes on where it stopped.
    pub async fn pauses(&mut self, ms: u64) {
        self.stands().await;
        self.pass(ms).await;
        self.resumes().await;
    }

    /// The recording is paused.
    pub async fn stands(&mut self) {
        self.stands_and_says(json!({"state": "paused"})).await;
    }

    pub async fn stands_and_says(&mut self, state: Value) {
        self.stands_at_ms = Some(self.at_ms());
        self.put("call", state).await;
    }

    /// It goes on where it stopped.
    pub async fn resumes(&mut self) {
        self.resumes_and_says(json!({"state": "live"})).await;
    }

    pub async fn resumes_and_says(&mut self, state: Value) {
        let stood_at_ms = self.stands_at_ms.take().expect("it stands");
        self.stood_ms += self.at_ms() - stood_at_ms;
        self.put("call", state).await;
    }

    pub fn now(&self) -> Now {
        Now {
            steady_ms: 1_000_000 + self.started.elapsed().as_millis() as u64,
            rec_ms: self.at_ms(),
        }
    }

    pub async fn send(&mut self, message: &Value) {
        let text = Message::Text(message.to_string().into());
        self.socket.send(text).await.expect("sent");
    }

    /// What the keeper says goes to the windows and to the relay, its jobs to the relay.
    pub async fn give(&mut self, out: Vec<Out>) {
        let now = self.now();
        for out in out {
            let is_held = self.held.as_mut().map(|held| held.push((now, out.clone()))).is_some();
            match out {
                Out::Send(message) => {
                    let after = self.line_ended.elapsed().as_millis() as u64;
                    let message: Value = serde_json::from_str(&message.json).unwrap();
                    if !is_held {
                        self.send(&message).await;
                    }
                    self.seen.push((after, message));
                }
                Out::Do(_) if is_held => {}
                Out::Do(Job::SecondEar(job)) => {
                    let mut message = json!({"type": "job", "call": self.record, "at_ms": self.at_ms(), "do": "second_ear", "data": job});
                    if message["data"].get("ear1").is_none() && !self.is_older {
                        message["data"]["ear1"] = json!("soniox-rt-v6");
                    }
                    self.send(&message).await;
                }
                Out::Do(Job::ListenAgain(job)) => self.job("listen_again", &json!(job)).await,
                Out::Do(Job::StopListening {
                    line_id,
                    fact_id,
                    round,
                }) => {
                    let job = json!({"line_id": line_id, "fact_id": fact_id, "round": round});
                    self.job("stop_listening", &job).await;
                }
                Out::Do(Job::Command(command)) => {
                    let message = json!({"type": "job", "call": self.record, "at_ms": self.at_ms(), "do": "command", "data": command});
                    self.send(&message).await;
                }
                Out::Do(_) => {}
            }
        }
    }

    async fn job(&mut self, name: &'static str, data: &Value) {
        self.jobs.push(name);
        let message = json!({"type": "job", "call": self.record, "at_ms": self.at_ms(), "do": name, "data": data});
        self.send(&message).await;
    }

    /// The app has a newer ticket of the server.
    pub async fn renew(&mut self, claims: &CallClaims) {
        let data = json!({"token": signer().sign(claims)});
        self.send(
            &json!({"type": "ticket", "call": self.record, "at_ms": self.at_ms(), "data": data}),
        )
        .await;
    }

    /// Our user does something in a window.
    /// Gives back the name of the command.
    pub async fn command(&mut self, command: &str, data: Value) -> String {
        let id = format!("k-{}", self.at_ms());
        self.put(
            "command",
            json!({"command": command, "command_id": id, "call": self.record, "data": data}),
        )
        .await;
        id
    }

    pub async fn put(&mut self, name: &str, data: Value) {
        let input: Input = serde_json::from_value(json!({"in": name, "data": data})).unwrap();
        let out = self.keeper.take(self.now(), input);
        self.give(out).await;
    }

    /// A result of the relay, as the app gives it to its keeper.
    pub async fn on_result(&mut self, result: &Value) {
        self.results.push(result.clone());
        if result["type"] == "checks" {
            let word = |name: &str| result[name].as_str().unwrap_or_default().to_owned();
            self.told.push((word("code"), word("message")));
            return;
        }
        if result["type"] == "names" {
            assert_eq!(result["call"], json!(self.record), "a list is of one record");
            let names: Vec<Value> = result["names"].as_array().expect("a list").clone();
            let forms = names.into_iter().map(|name| serde_json::from_value(name["forms"].clone()).expect("spellings"));
            self.names.push((result["file_id"].as_str().map(str::to_owned), forms.collect()));
            return;
        }
        // What the relay can do now, and what it has of the file: this app shows no switch for it.
        let kind = result["type"].as_str().unwrap_or_default();
        if ["ticket", "sentences", "looks", "pack"].contains(&kind) {
            return;
        }
        assert_eq!(result["type"], "result", "{result}");
        let (name, mut data) = match result["of"].as_str().unwrap() {
            "ear2" => ("settled", result["data"].clone()),
            name @ ("fact" | "agreed" | "card" | "card_gone" | "say" | "say_gone") => {
                (name, result["data"].clone())
            }
            other => panic!("{other}"),
        };
        if let Some(why) = data.get("no_clip") {
            self.no_clip.push(why.as_str().unwrap().to_owned());
            // News of a fact is news all the same: it stays open. Of a line it is the end of the wait, and the keeper hears so, as in the apps
            // (`madad_record::way`).
            if name == "settled" {
                let ended = json!({"line_id": result["line_id"], "why": data["no_clip"]});
                return self.put("not_heard_again", ended).await;
            }
        }
        if name == "say" {
            self.written.push(data["item"].clone());
        }
        if name == "fact" {
            self.facts.push(data["fact"].clone());
            if let Some(news) = data.as_object_mut().filter(|_| self.of_today) {
                news.remove("vote");
            }
        }
        if name == "settled" {
            data["line_id"] = result["line_id"].clone();
            data["made_from"] = result["text"].clone();
        }
        self.put(name, data).await;
    }

    /// Lets `ms` go by: the keeper's clock runs, and everything the relay says is taken.
    pub async fn pass(&mut self, ms: u64) {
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
                    if message["type"] == "ticket" {
                        self.wants_sound = message["sound"] == true;
                    } else {
                        self.on_result(&message).await;
                    }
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

    /// The same while the keeper's clock stands still: it hears what the relay says, and ends nothing by itself.
    pub async fn stands_still(&mut self, ms: u64) {
        let until = Instant::now() + Duration::from_millis(ms);
        while let Ok(Some(Ok(message))) = timeout_at(until, self.socket.next()).await {
            let Message::Text(text) = message else {
                continue;
            };
            let message: Value = serde_json::from_str(text.as_str()).unwrap();
            if message["type"] != "ticket" {
                self.on_result(&message).await;
            }
        }
    }

    /// The same without the keeper: how many messages the relay sent.
    pub async fn quiet(&mut self, ms: u64) -> usize {
        let until = Instant::now() + Duration::from_millis(ms);
        let mut messages = 0;
        while let Ok(Some(Ok(_))) = timeout_at(until, self.socket.next()).await {
            messages += 1;
        }
        messages
    }

    /// The other side says `text` for two seconds, and the live engine ends the line. `unsure`: a word it is not sure of.
    pub async fn line(&mut self, text: &str, lang: &str, unsure: &str) {
        self.line_of(Side::Them, text, lang, unsure).await;
    }

    pub async fn line_of(&mut self, side: Side, text: &str, lang: &str, unsure: &str) {
        // Nobody speaks in the first half second of a call.
        let before = if self.at_ms() == 0 { 5 } else { 0 };
        let from = self.at_ms().next_multiple_of(100);
        let voice = self.voice.clone();
        // A recording has the quiet between two lines too. Only a side that plays nothing for a second and more sends nothing:
        // a shorter hole is a piece that got lost.
        let sent_ms = self.sent_ms[side as usize];
        if from < sent_ms + 1_000 {
            for quiet_ms in (sent_ms..from).step_by(100) {
                self.piece(side, quiet_ms, quiet()).await;
            }
        }
        for n in 0..before + 25 {
            self.piece(side, from + n * 100, &voice).await;
            self.pass(100).await;
        }
        let start_ms = from + before * 100;
        let end_ms = start_ms + 2_000;
        let mut words: Vec<Value> = text
            .split_whitespace()
            .map(|word| json!({"text": word, "conf": if word == unsure { 0.4 } else { 0.97 }}))
            .collect();
        for (word, [from, to]) in words.iter_mut().zip(&self.said) {
            word["start_ms"] = json!(start_ms + from);
            word["end_ms"] = json!(start_ms + to);
        }
        self.line_ended = Instant::now();
        let side = if side == Side::Me { "me" } else { "them" };
        let mut end = json!({"side": side, "ear_line": start_ms, "start_ms": start_ms, "end_ms": end_ms, "text": text, "words": words, "conf": 0.9, "lang": lang});
        if let Some(sound) = self.sound {
            end["sound"] = json!(sound);
        }
        if let Some(live) = self.live {
            end["ear1"] = json!(live);
        }
        self.put("end", end).await;
    }

    /// 100 ms of sound, when the relay wants any.
    pub async fn piece(&mut self, side: Side, from_ms: u64, packets: &[Vec<u8>]) {
        if self.wants_sound {
            self.piece_all_the_same(side, from_ms, packets).await;
        }
    }

    async fn piece_all_the_same(&mut self, side: Side, from_ms: u64, packets: &[Vec<u8>]) {
        let packets: Vec<Packet> = packets
            .iter()
            .map(|bytes| Packet::new(Format::Opus, bytes).unwrap())
            .collect();
        self.sent_ms[side as usize] = from_ms + 100;
        let piece = write(side, from_ms, &packets).unwrap().as_ref().to_vec();
        self.socket
            .send(Message::Binary(piece.into()))
            .await
            .expect("sent");
    }

    /// Five seconds of sound that the relay did not ask for, and every code it answers with.
    pub async fn sound_all_the_same(&mut self, from_ms: u64) -> Vec<Value> {
        for n in 0..50 {
            self.piece_all_the_same(Side::Them, from_ms + n * 100, voice())
                .await;
            sleep(Duration::from_millis(100)).await;
        }
        let mut told = Vec::new();
        let until = Instant::now() + Duration::from_secs(5);
        while let Ok(Some(Ok(message))) = timeout_at(until, self.socket.next()).await {
            if let Message::Text(text) = message {
                told.push(serde_json::from_str::<Value>(text.as_str()).unwrap()["code"].clone());
            }
        }
        told
    }

    /// The states the last line's only fact went through after `line.final`, each with its time after the end of the line.
    pub fn states(&self) -> Vec<(u64, String)> {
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
    pub fn now_shown(&self) -> &Value {
        let lines = self.seen.iter().rev();
        lines
            .filter_map(|(_, message)| message.pointer("/data/line"))
            .next()
            .expect("a line")
    }
}

/// 100 ms of an invented voice.
pub fn voice() -> &'static [Vec<u8>] {
    static VOICE: OnceLock<Vec<Vec<u8>>> = OnceLock::new();
    VOICE.get_or_init(|| voice_of(9_000.0))
}

/// 100 ms in which nobody speaks.
fn quiet() -> &'static [Vec<u8>] {
    static QUIET: OnceLock<Vec<Vec<u8>>> = OnceLock::new();
    QUIET.get_or_init(|| {
        let mut encoder = Encoder::new(Format::Opus).unwrap();
        let mut packet = |_| encoder.encode(&[0; 320]).unwrap().as_ref().to_vec();
        (0..5).map(&mut packet).collect()
    })
}

/// The same as loud as this. Above 32,767 its loudest parts are cut off, as by a microphone.
pub fn voice_of(loud: f32) -> Vec<Vec<u8>> {
    let mut encoder = Encoder::new(Format::Opus).unwrap();
    let mut packet = |packet: usize| {
        let samples = std::array::from_fn(|n| {
            let at = (packet * 320 + n) as f32 / 16_000.0;
            ((at * 140.0 * std::f32::consts::TAU).sin() * loud) as i16
        });
        encoder.encode(&samples).unwrap().as_ref().to_vec()
    };
    (0..5).map(&mut packet).collect()
}
