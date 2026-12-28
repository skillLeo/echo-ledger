//! A captioned call and the relay (`madad::call`, `madad::link`, `hearing::sender`): the app's own worker with the record of
//! the call, against a stand-in relay on this computer that is as strict as the real one
//! (services/assist-relay/PROTOCOL.md): it takes no sound before a `call.state` that says the call is recorded with checks
//! on, and one connection for a call. The app around it, the server and the window are the test's. All words are invented.

mod common;

use std::collections::HashMap;
use std::sync::atomic::{AtomicBool, AtomicU64, Ordering};
use std::sync::{Arc, Mutex, MutexGuard};
use std::time::{Duration, Instant};

use chrono::Utc;
use common::{MockServer, Reply, Router};
use desktop_lib::assist::client::RelayGrant;
use desktop_lib::audio::recorder::{CheckSink, Piece};
use desktop_lib::audio::sleep::{Reading, SleepClock};
use desktop_lib::audio::types::Channel;
use desktop_lib::hearing::app::{Choice, ticket};
use desktop_lib::hearing::sender::{Next, NoTicket, Policy, Sound, Talk};
use desktop_lib::madad::call::{Calls, Here, Person, Spoken};
use desktop_lib::madad::desk::{self, Desk};
use desktop_lib::madad::door::{self, Door, FromRelay, Order, Reader, Told, queue};
use desktop_lib::madad::link::Way;
use desktop_lib::madad::recorded::{Recorded, Time};
use desktop_lib::madad::relay::{Link, Links};
use desktop_lib::net::api::ApiClient;
use futures_util::future::BoxFuture;
use futures_util::{SinkExt, StreamExt};
use madad_record::input::{Command, Name, Relay as There};
use madad_record::keeper::Now;
use madad_record::output::{Job, Message as Told1, Out};
use madad_record::record::Captions;
use madad_sound::{Format, Side, frame};
use serde_json::{Value, json};
use tokio::net::TcpListener;
use tokio::sync::mpsc::{UnboundedSender, unbounded_channel};
use tokio_tungstenite::tungstenite::Message;
use tokio_tungstenite::tungstenite::handshake::server::{ErrorResponse, Request, Response};
use tokio_tungstenite::tungstenite::protocol::CloseFrame;

const SIDES: [Channel; 2] = [Channel::Mic, Channel::System];

fn lock<T>(of: &Mutex<T>) -> MutexGuard<'_, T> {
    of.lock().unwrap_or_else(|p| p.into_inner())
}

async fn until(what: &str, mut done: impl FnMut() -> bool) {
    let deadline = Instant::now() + Duration::from_secs(30);
    while !done() {
        assert!(Instant::now() < deadline, "timed out: {what}");
        tokio::time::sleep(Duration::from_millis(10)).await;
    }
}

/// Long enough for something that must not happen to be seen.
async fn a_moment() {
    tokio::time::sleep(Duration::from_millis(400)).await;
}

// ---- the relay

/// One connection as the relay saw it.
#[derive(Default, Clone)]
struct Line {
    ticket: String,
    messages: Vec<Value>,
    /// The pieces of sound as they came.
    sound: Vec<Heard>,
    /// Pieces that came when the relay takes none.
    unasked: usize,
    /// It takes sound now.
    takes: bool,
    /// The app's own close code, or 0 when it just went.
    closed: Option<u16>,
}

/// A piece of sound. How long each one is depends on how busy the computer is, so the tests ask for stretches of sound.
#[derive(Clone, Copy, Debug)]
struct Heard {
    side: Side,
    start: u64,
    end: u64,
    /// How many messages came before it.
    after: usize,
}

impl Line {
    /// How many milliseconds of a side came of this stretch, each once.
    fn sound_of(&self, side: Side, from: u64, to: u64) -> u64 {
        let mut pieces: Vec<(u64, u64)> = self.sound.iter().filter(|one| one.side == side).map(|one| (one.start.max(from), one.end.min(to))).filter(|(start, end)| start < end).collect();
        pieces.sort_unstable();
        assert!(pieces.windows(2).all(|two| two[0].1 <= two[1].0), "nothing comes twice: {pieces:?}");
        pieces.iter().map(|(start, end)| end - start).sum()
    }

    /// Up to where a side came.
    fn sound_to(&self, side: Side) -> u64 {
        self.sound.iter().filter(|one| one.side == side).map(|one| one.end).max().unwrap_or(0)
    }

    fn of(&self, kind: &str) -> Vec<Value> {
        self.messages.iter().filter(|message| message["type"] == kind).cloned().collect()
    }

    fn jobs(&self, what: &str) -> Vec<Value> {
        self.of("job").into_iter().filter(|job| job["do"] == what).collect()
    }
}

/// Says something on the newest connection, or ends it with a code (0: without a word).
type Say = Arc<Mutex<Option<UnboundedSender<Result<Value, u16>>>>>;

struct Relay {
    url: String,
    lines: Arc<Mutex<Vec<Line>>>,
    say: Say,
    /// It is there: `false` refuses every new connection.
    is_there: Arc<AtomicBool>,
    refused: Arc<AtomicU64>,
    /// Its next `ready` says so.
    resumes: Arc<AtomicBool>,
    /// Its next `ready` says that it takes sound. `false`: it says nothing about it.
    names_sound: Arc<AtomicBool>,
    /// Its next `ready` says that nobody can write a sentence.
    no_sentences: Arc<AtomicBool>,
}

impl Relay {
    async fn start() -> Self {
        let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let relay = Self {
            url: format!("ws://{}/v1/call", listener.local_addr().unwrap()),
            lines: Arc::default(),
            say: Arc::default(),
            is_there: Arc::new(AtomicBool::new(true)),
            refused: Arc::default(),
            resumes: Arc::default(),
            names_sound: Arc::new(AtomicBool::new(true)),
            no_sentences: Arc::default(),
        };
        let (names_sound, no_sentences) = (relay.names_sound.clone(), relay.no_sentences.clone());
        let (lines, say, is_there, refused, resumes) = (relay.lines.clone(), relay.say.clone(), relay.is_there.clone(), relay.refused.clone(), relay.resumes.clone());
        tokio::spawn(async move {
            while let Ok((tcp, _)) = listener.accept().await {
                if !is_there.load(Ordering::SeqCst) {
                    refused.fetch_add(1, Ordering::SeqCst);
                    continue;
                }
                let mut ready = json!({"type": "ready", "resumed": resumes.load(Ordering::SeqCst), "rights": ["ear2"]});
                if names_sound.load(Ordering::SeqCst) {
                    ready["sound"] = json!(true);
                }
                if no_sentences.load(Ordering::SeqCst) {
                    ready["sentences"] = json!("off");
                }
                tokio::spawn(serve(tcp, lines.clone(), say.clone(), ready));
            }
        });
        relay
    }

    fn says(&self, message: Value) {
        lock(&self.say).as_ref().expect("a connection").send(Ok(message)).expect("a connection");
    }

    fn goes(&self, code: u16) {
        let _ = lock(&self.say).as_ref().expect("a connection").send(Err(code));
    }

    fn line(&self) -> Line {
        lock(&self.lines).last().cloned().unwrap_or_default()
    }

    fn connections(&self) -> usize {
        lock(&self.lines).len()
    }
}

async fn serve(tcp: tokio::net::TcpStream, lines: Arc<Mutex<Vec<Line>>>, say: Say, ready: Value) {
    let mut ticket = String::new();
    // The handshake callback's type is tungstenite's own.
    #[allow(clippy::result_large_err)]
    let callback = |request: &Request, response: Response| -> Result<Response, ErrorResponse> {
        ticket = request.headers().get("authorization").and_then(|v| v.to_str().ok()).unwrap_or("").to_string();
        Ok(response)
    };
    let Ok(mut ws) = tokio_tungstenite::accept_hdr_async(tcp, callback).await else { return };
    let (tell, mut told) = unbounded_channel();
    let mine = {
        let mut lines = lock(&lines);
        lines.push(Line { ticket, ..Line::default() });
        *lock(&say) = Some(tell);
        lines.len() - 1
    };
    let line = |change: &mut dyn FnMut(&mut Line)| change(&mut lock(&lines)[mine]);
    let _ = ws.send(Message::Text(ready.to_string().into())).await;
    let mut takes = false;
    loop {
        tokio::select! {
            said = told.recv() => match said {
                Some(Ok(message)) => { let _ = ws.send(Message::Text(message.to_string().into())).await; }
                Some(Err(0)) => return line(&mut |line| line.takes = false),
                Some(Err(code)) => {
                    line(&mut |line| line.takes = false);
                    let _ = ws.send(Message::Close(Some(CloseFrame { code: code.into(), reason: "".into() }))).await;
                    while let Some(Ok(_)) = ws.next().await {}
                    return;
                }
                None => return,
            },
            came = ws.next() => match came {
                Some(Ok(Message::Text(text))) => {
                    assert!(text.len() <= 64 * 1024);
                    let message: Value = serde_json::from_str(&text).expect("JSON");
                    if message["type"] == "call.state" {
                        takes = matches!(message["data"]["state"].as_str(), Some("before" | "live")) && message["data"]["checks"] == "on";
                    }
                    line(&mut |line| {
                        line.messages.push(message.clone());
                        line.takes = takes;
                    });
                }
                Some(Ok(Message::Binary(bytes))) => {
                    let piece = frame::read(&bytes).expect("a piece of sound");
                    let (side, start, end) = (piece.side(), piece.start_ms(), piece.end_ms());
                    line(&mut |line| {
                        line.sound.push(Heard { side, start, end, after: line.messages.len() });
                        line.unasked += usize::from(!takes);
                    });
                }
                Some(Ok(Message::Close(close))) => line(&mut |line| (line.takes, line.closed) = (false, Some(close.as_ref().map_or(0, |close| close.code.into())))),
                Some(Ok(_)) => {}
                Some(Err(_)) | None => return line(&mut |line| (line.takes, line.closed) = (false, line.closed.or(Some(0)))),
            },
        }
    }
}

// ---- the app and the server

/// What the server answers when it is asked for a ticket.
#[derive(Clone)]
enum Server {
    /// `t1`, `t2` and so on, each good for this long.
    Gives(String, chrono::Duration),
    Says(NoTicket),
    /// A ticket only while the captions name the language of each line, else nobody knows it.
    OnlyNamed(String),
    /// The app's own question, over HTTP.
    Asks(Arc<ApiClient>, Arc<Mutex<Choice>>),
}

/// The app around a call.
struct App {
    recording: Mutex<Option<Arc<str>>>,
    session: Mutex<Option<String>>,
    server: Mutex<Server>,
    /// The sessions tickets were asked for, and with whose file.
    asked: Mutex<Vec<String>>,
    people: Mutex<Vec<Person>>,
    sinks: Mutex<[Option<CheckSink>; 2]>,
    /// The sides whose place in the live captions is silence.
    quiet: Mutex<[bool; 2]>,
    /// What a ticket would say about the languages, and what each question for one was asked with.
    spoken: Mutex<Option<Spoken>>,
    asked_in: Mutex<Vec<Option<Spoken>>>,
    /// Whether the captions name the language of each line, and what was so at each question.
    names: Mutex<Option<bool>>,
    asked_while: Mutex<Vec<Option<bool>>>,
    /// The calls whose language was open again.
    opened: Mutex<Vec<String>>,
    /// What the live engine was told, call by call.
    translated: Mutex<Vec<Option<String>>>,
    /// Everything this module did to the app.
    touched: AtomicU64,
    /// What the relay heard, connection by connection.
    heard: Arc<Mutex<Vec<Line>>>,
}

impl App {
    fn new(relay: &Relay) -> Arc<Self> {
        Arc::new(Self {
            recording: Mutex::new(Some("rec-1".into())),
            session: Mutex::new(Some("s-1".into())),
            server: Mutex::new(Server::Gives(relay.url.clone(), chrono::Duration::minutes(15))),
            asked: Mutex::default(),
            people: Mutex::default(),
            sinks: Mutex::default(),
            quiet: Mutex::default(),
            spoken: Mutex::default(),
            asked_in: Mutex::default(),
            names: Mutex::new(Some(true)),
            asked_while: Mutex::default(),
            opened: Mutex::default(),
            translated: Mutex::default(),
            touched: AtomicU64::new(0),
            heard: relay.lines.clone(),
        })
    }

    fn hears(&self, side: Channel) -> bool {
        lock(&self.sinks)[side.index()].is_some()
    }

    /// The recorder: sound of both sides from `from_ms` to `to_ms`, 10 ms at a time. Much faster than it is spoken, but
    /// never more than a second ahead of a relay that takes it.
    async fn records(&self, from_ms: u64, to_ms: u64) {
        for at in (from_ms..to_ms).step_by(10) {
            for side in SIDES {
                let sink = lock(&self.sinks)[side.index()].clone();
                if let Some(sink) = sink {
                    let _ = sink.try_send(Piece { channel: side, start: at * 16, silence: 0, broken: false, samples: vec![9; 160] });
                }
            }
            if at % 200 == 190 {
                tokio::time::sleep(Duration::from_millis(5)).await;
                let since = Instant::now();
                while self.is_behind(from_ms, at) && since.elapsed() < Duration::from_secs(20) {
                    tokio::time::sleep(Duration::from_millis(5)).await;
                }
            }
        }
    }

    /// The relay takes sound, and a side that is heard has not come within a second of `at` there.
    fn is_behind(&self, from_ms: u64, at: u64) -> bool {
        let heard = lock(&self.heard);
        let Some(line) = heard.last().filter(|line| line.takes) else { return false };
        let wanted = at.saturating_sub(1_000);
        wanted > from_ms && [(Channel::Mic, Side::Me), (Channel::System, Side::Them)].iter().any(|(side, of)| self.hears(*side) && line.sound_to(*of) < wanted)
    }
}

impl Here for App {
    fn recording(&self) -> Option<Arc<str>> {
        lock(&self.recording).clone()
    }

    fn session(&self, recording: &str) -> Option<String> {
        self.touched.fetch_add(1, Ordering::SeqCst);
        lock(&self.session).clone().filter(|_| lock(&self.recording).as_deref() == Some(recording))
    }

    fn spoken(&self, recording: &str) -> Option<Spoken> {
        lock(&self.spoken).clone().filter(|_| lock(&self.recording).as_deref() == Some(recording))
    }

    fn names_language(&self, recording: &str) -> Option<bool> {
        lock(&self.names).filter(|_| lock(&self.recording).as_deref() == Some(recording))
    }

    fn ticket(&self, session: String, person: Person) -> BoxFuture<'static, Result<RelayGrant, NoTicket>> {
        self.touched.fetch_add(1, Ordering::SeqCst);
        let names = *lock(&self.names);
        lock(&self.asked_while).push(names);
        lock(&self.people).push(person);
        lock(&self.asked_in).push(lock(&self.spoken).clone());
        let mut asked = lock(&self.asked);
        asked.push(session);
        let answer = match lock(&self.server).clone() {
            // As `hearing::app::App` asks.
            Server::Asks(api, choice) => {
                lock(&choice).speak(lock(&self.spoken).clone());
                lock(&choice).names(names == Some(true));
                let (session, person) = (asked.last().unwrap().clone(), lock(&self.people).last().unwrap().clone());
                return Box::pin(async move { ticket(&api, &session, &person, &choice, vec![]).await });
            }
            Server::Gives(url, long) => Ok(RelayGrant { url, token: format!("t{}", asked.len()), expires_at: Utc::now() + long, pins: vec![] }),
            Server::Says(no) => Err(no),
            // As the server answers while only the language that the call is set to is open.
            Server::OnlyNamed(url) if names == Some(true) => Ok(RelayGrant { url, token: format!("t{}", asked.len()), expires_at: Utc::now() + chrono::Duration::minutes(15), pins: vec![] }),
            Server::OnlyNamed(_) => Err(NoTicket::NotKnown),
        };
        Box::pin(async move { answer })
    }

    fn listen(&self, recording: &str, side: Channel, sink: Option<CheckSink>) {
        self.touched.fetch_add(1, Ordering::SeqCst);
        if lock(&self.recording).as_deref() == Some(recording) {
            lock(&self.sinks)[side.index()] = sink;
        }
    }

    fn quiet(&self, recording: &str, side: Channel, quiet: bool) {
        if lock(&self.recording).as_deref() == Some(recording) {
            lock(&self.quiet)[side.index()] = quiet;
        }
    }

    fn opens_again(&self, recording: &str) {
        lock(&self.opened).push(recording.to_string());
    }

    fn translate(&self, recording: Option<&str>) {
        self.touched.fetch_add(1, Ordering::SeqCst);
        lock(&self.translated).push(recording.map(str::to_string));
    }
}

// ---- the window and the worker

#[derive(Clone, Default)]
struct Window(Arc<Mutex<Vec<Value>>>);

impl Reader for Window {
    fn is_there(&self) -> bool {
        true
    }

    fn give(&self, message: &Told1) -> bool {
        lock(&self.0).push(serde_json::from_str(&message.json).expect("JSON"));
        true
    }
}

impl Window {
    fn of(&self, kind: &str) -> Vec<Value> {
        lock(&self.0).iter().filter(|message| message["type"] == kind).cloned().collect()
    }

    fn state(&self) -> Value {
        self.of("call.state").last().map(|message| message["data"].clone()).unwrap_or_default()
    }

    /// The checks of the call as the window heard of them, each change once.
    fn checks(&self) -> Vec<String> {
        let mut checks: Vec<String> = self.of("call.state").iter().map(|message| message["data"]["checks"].as_str().unwrap_or_default().to_string()).collect();
        checks.dedup();
        checks
    }

    /// Every line as it was painted last.
    fn lines(&self) -> HashMap<String, Value> {
        let mut lines = HashMap::new();
        for message in lock(&self.0).iter() {
            if let Some(line) = message["data"].get("line") {
                lines.insert(line["id"].as_str().unwrap_or_default().to_string(), line.clone());
            }
            if message["type"] == "line.gone" {
                lines.remove(message["data"]["line_id"].as_str().unwrap_or_default());
            }
        }
        lines
    }
}

/// The app's worker with the calls of this module, on a clock the test moves.
struct Stage {
    app: Arc<App>,
    calls: Arc<Calls>,
    door: Door,
    window: Window,
    ms: Arc<AtomicU64>,
    ear_line: AtomicU64,
}

/// Quick pauses between tries, patience with a busy computer, and sound as it is: packing it takes long in a test build.
fn quick() -> Policy {
    let mut policy = Policy { format: Format::Plain, ..Policy::default() };
    policy.connection.backoff = vec![Duration::from_millis(50)];
    // A busy computer is no lost relay.
    (policy.lost_after, policy.goodbye) = (Duration::from_secs(30), Duration::from_secs(20));
    policy
}

impl Stage {
    fn new(app: &Arc<App>, policy: Policy) -> Self {
        Self::with(app, policy, |links| links)
    }

    /// The links of the calls go through `change` first.
    fn with(app: &Arc<App>, policy: Policy, change: impl FnOnce(Links) -> Links) -> Self {
        Self::looking_every(app, policy, Duration::from_millis(100), change)
    }

    /// `look`: how often the call is looked at.
    fn looking_every(app: &Arc<App>, policy: Policy, look: Duration, change: impl FnOnce(Links) -> Links) -> Self {
        let calls = Calls::looking_every(app.clone(), tokio::runtime::Handle::current(), policy, look);
        let ms = Arc::new(AtomicU64::new(1_000_000));
        let clock = {
            let ms = ms.clone();
            move || time(ms.load(Ordering::SeqCst))
        };
        let door = desk::start(Desk::new(change(calls.links()), Box::new(|| None), || "2026-12-25T11:00:00.000+03:00".into()), clock).unwrap();
        calls.joined(door.clone());
        let window = Window::default();
        door.put(Order::Follow { label: "call".into(), from: None, lines: None, reader: Box::new(window.clone()) });
        Self { app: app.clone(), calls, door, window, ms, ear_line: AtomicU64::new(0) }
    }

    /// The app says how the recording is, `elapsed_ms` into it.
    fn records(&self, elapsed_ms: u64, change: impl FnOnce(&mut Recorded)) {
        let mut recorded = Recorded {
            recording: lock(&self.app.recording).clone().expect("a recording"),
            paused: false,
            elapsed_ms,
            captions: Captions::On,
            app: None,
            reads: "ar".into(),
            speaks: Some("en".into()),
            with: None,
            keeps_nothing: false,
        };
        change(&mut recorded);
        self.door.put(Order::Recorded(Some(recorded), self.time()));
    }

    fn time(&self) -> Time {
        time(self.ms.load(Ordering::SeqCst))
    }

    fn passes(&self, ms: u64) {
        self.ms.fetch_add(ms, Ordering::SeqCst);
    }

    /// The live engine finished a line of the other side.
    fn hears(&self, start_ms: u64, end_ms: u64, text: &str) {
        let ear_line = self.ear_line.fetch_add(1, Ordering::SeqCst) + 1;
        let input = json!({"in": "end", "data": {"side": "them", "ear_line": ear_line, "start_ms": start_ms, "end_ms": end_ms, "text": text, "lang": "en"}});
        self.told(input);
    }

    /// Our user picks another person in the window, or nobody.
    async fn picks(&self, file_id: Option<&str>) {
        until("a call in the window", || !self.window.of("call.state").is_empty()).await;
        let call = self.window.of("call.state")[0]["call"].as_str().expect("a call").to_string();
        let data = json!({"file_id": file_id}).as_object().cloned().unwrap_or_default();
        let command_id = format!("u-{}", self.ear_line.fetch_add(1, Ordering::SeqCst));
        self.door.put(Order::Command(Command { command: "file.pick".into(), command_id, call, data }));
    }

    fn told(&self, input: Value) {
        let recording = lock(&self.app.recording).clone().expect("a recording");
        self.door.put(Order::Heard(Told { recording, input: serde_json::from_value(input).expect("an input") }));
    }
}

fn time(ms: u64) -> Time {
    Time::of(Reading { awake_ns: ms * 1_000_000, asleep_ns: 0 })
}

/// The other engine heard `text`, and is as sure as the first one of every fact.
fn heard_the_same(call: &Value, job: &Value) -> Value {
    let data = &job["data"];
    let facts: Vec<Value> = data["facts"]
        .as_array()
        .unwrap()
        .iter()
        .map(|fact| {
            let mut fact = fact.clone();
            (fact["state"], fact["ears"]) = (json!("clear"), json!(2));
            fact["readings"][0]["ears"] = json!(2);
            fact
        })
        .collect();
    json!({"type": "result", "call": call, "line_id": data["line_id"], "text": data["heard"], "of": "ear2",
        "data": {"shown": {"text": data["heard"], "from": "ear1"}, "ears": 2, "ear2": {"ms": 900, "agrees": true}, "facts": facts}})
}

const PRICES: [&str; 11] = ["2,000", "3,000", "4,000", "5,000", "6,000", "7,000", "8,000", "9,000", "11,000", "12,000", "13,000"];

fn facts_of(line: &Value) -> Vec<(String, String)> {
    let word = |fact: &Value, of: &str| fact[of].to_string();
    line["facts"].as_array().unwrap().iter().map(|fact| (word(fact, "value"), word(fact, "state"))).collect()
}

#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn ten_lines_go_out_with_their_sound_and_ten_answers_come_back_to_the_right_lines() {
    let relay = Relay::start().await;
    let app = App::new(&relay);
    // Packed, as in the app.
    let stage = Stage::new(&app, Policy { format: Policy::default().format, ..quick() });
    stage.records(0, |_| {});
    until("the checks", || stage.window.state()["checks"] == "on" && relay.line().takes).await;
    app.records(0, 12_000).await;
    stage.passes(12_000);
    // Short lines, all of the last second: a line waits 1.45 s after its end for the second ear and then settles without it,
    // and the clock stands still here from now on.
    for (n, price) in PRICES.iter().enumerate() {
        let start = 10_800 + 100 * n as u64;
        stage.hears(start, start + 100, &format!("The price is {price} riyals."));
    }
    until("eleven jobs", || relay.line().jobs("second_ear").len() == 11).await;
    until("their sound", || [Side::Me, Side::Them].iter().all(|side| relay.line().sound_to(*side) == 12_000)).await;
    let line = relay.line();
    let call = line.messages[0]["call"].clone();
    assert_eq!(line.ticket, "Bearer t1");
    assert_eq!((line.messages[0]["type"].as_str(), line.messages[0]["data"]["checks"].as_str()), (Some("call.state"), Some("on")), "the first thing the relay hears");
    assert!(call.as_str().unwrap().starts_with("c_") && line.messages.iter().all(|message| message["call"] == call), "one name, the record's own");
    assert_eq!(line.unasked, 0, "no sound before the relay takes it");
    let jobs = line.jobs("second_ear");
    for (job, price) in jobs.iter().zip(PRICES) {
        let data = &job["data"];
        assert_eq!(data["heard"], format!("The price is {price} riyals."));
        assert_eq!(job["at_ms"], 12_000);
        let (start, end) = (data["start_ms"].as_u64().unwrap(), data["end_ms"].as_u64().unwrap());
        assert_eq!(line.sound_of(Side::Them, start, end), 100, "all of its sound: {start}..{end}");
    }
    // The last line is taken back, then the answers come, the newest first.
    let gone = jobs[10]["data"]["line_id"].as_str().unwrap().to_string();
    stage.told(json!({"in": "gone", "data": {"side": "them", "ear_line": 11, "reason": "echo"}}));
    until("the line to go", || !stage.window.of("line.gone").is_empty()).await;
    for job in jobs.iter().rev() {
        relay.says(heard_the_same(&call, job));
    }
    until("ten settled lines", || stage.window.of("line.settled").len() >= 10).await;
    a_moment().await;
    let lines = stage.window.lines();
    assert!(!lines.contains_key(&gone), "nothing brings it back");
    assert_eq!(stage.window.of("line.settled").len(), 10);
    for (job, price) in jobs[..10].iter().zip(PRICES) {
        let line = &lines[job["data"]["line_id"].as_str().unwrap()];
        assert_eq!(line["shown"]["text"], format!("The price is {price} riyals."));
        assert_eq!((line["ears"].as_u64(), facts_of(line)), (Some(2), vec![(price.replace(',', ""), "\"clear\"".to_string())]));
    }
    assert_eq!(lock(&app.translated).as_slice(), [Some("rec-1".to_string())]);
    assert_eq!(*lock(&app.asked), ["s-1"], "one ticket");
}

#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn a_relay_that_goes_and_comes_back_never_stops_a_caption_and_never_clears_a_fact() {
    for away_ms in [5_000, 300_000] {
        let relay = Relay::start().await;
        let app = App::new(&relay);
        let stage = Stage::new(&app, quick());
        stage.records(0, |_| {});
        until("the checks", || stage.window.state()["checks"] == "on" && relay.line().takes).await;
        app.records(0, 3_000).await;
        stage.passes(3_000);
        stage.hears(1_000, 2_000, "The price is 2,000 riyals.");
        until("its job", || relay.line().jobs("second_ear").len() == 1).await;
        relay.is_there.store(false, Ordering::SeqCst);
        relay.goes(0);
        until("the word for it", || stage.window.checks() == ["on", "paused", "on", "paused"] || stage.window.checks() == ["paused", "on", "paused"]).await;
        // The captions go on: a line in the middle, and the one that was asked for.
        app.records(3_000, 3_000 + away_ms.min(20_000)).await;
        stage.passes(away_ms);
        stage.records(3_000 + away_ms, |_| {});
        stage.hears(3_000, 4_000, "The price is 3,000 riyals.");
        stage.passes(10_000);
        stage.records(13_000 + away_ms, |_| {});
        until("both lines without the relay", || stage.window.of("line.settled").len() == 2).await;
        until("the end of their facts", || stage.window.lines().values().all(|line| facts_of(line)[0].1 == "\"not_checked\"")).await;
        assert!(relay.refused.load(Ordering::SeqCst) > 1, "it is looked for all the time");
        relay.is_there.store(true, Ordering::SeqCst);
        until("the checks again", || stage.window.state()["checks"] == "on" && relay.line().takes).await;
        assert_eq!(relay.connections(), 2);
        let from = 13_000 + away_ms;
        app.records(from, from + 1_000).await;
        stage.passes(1_000);
        stage.hears(from, from + 900, "The price is 4,000 riyals.");
        until("the next job", || relay.line().jobs("second_ear").len() == 1).await;
        let line = relay.line();
        relay.says(heard_the_same(&line.messages[0]["call"], &line.jobs("second_ear")[0]));
        until("a line with two ears", || stage.window.lines().values().any(|line| line["ears"] == 2)).await;
        let lines = stage.window.lines();
        let states: Vec<String> = ["them-1", "them-2", "them-3"].iter().map(|id| facts_of(&lines[*id])[0].1.replace('"', "")).collect();
        assert_eq!(states, ["not_checked", "not_checked", "clear"], "only what was checked is clear");
        assert_eq!(line.unasked, 0, "it hears of the call before it gets sound");
    }
    // The pause between two tries never ends the tries.
    assert_eq!(Policy::default().connection.pause(10_000), Duration::from_secs(30));
}

/// Nobody can hear the line again: it does not wait for its time to run out (the clock stands still here), and its price
/// stays unchecked.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn a_line_the_relay_cannot_hear_again_is_done_at_once_and_its_fact_is_not_checked() {
    let relay = Relay::start().await;
    let app = App::new(&relay);
    let stage = Stage::new(&app, quick());
    stage.records(0, |_| {});
    until("the checks", || stage.window.state()["checks"] == "on" && relay.line().takes).await;
    let reasons = ["busy", "no_ear", "gap", "not_here"];
    for (n, why) in reasons.iter().enumerate() {
        let start = 1_000 * n as u64;
        stage.passes(1_000);
        stage.hears(start, start + 900, &format!("The price is {} riyals.", PRICES[n]));
        until("its job", || relay.line().jobs("second_ear").len() == n + 1).await;
        assert_eq!(stage.window.of("line.settled").len(), n, "it waits for the second ear");
        let line = relay.line();
        let (call, id) = (&line.messages[0]["call"], &line.jobs("second_ear")[n]["data"]["line_id"]);
        relay.says(match *why {
            "not_here" => json!({"type": "not_here", "call": call, "do": "second_ear", "line_id": id}),
            why => json!({"type": "result", "call": call, "line_id": id, "text": "…", "of": "ear2", "data": {"no_clip": why}}),
        });
        until("the line without it", || stage.window.of("line.settled").len() == n + 1).await;
        let line = &stage.window.lines()[id.as_str().unwrap()];
        assert_eq!((line["ears"].as_u64(), facts_of(line)), (Some(1), vec![(PRICES[n].replace(',', ""), "\"not_checked\"".to_string())]), "{why}");
    }
    assert_eq!(stage.window.state()["checks"], "on", "the checks of the call go on");
}

/// The server decides whether the second ear hears every line of our user, and can take it back in the middle of a call. Without a word
/// about it only a line in which something can hurt goes there.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn a_plain_line_of_our_user_is_heard_again_only_while_the_server_lets_it() {
    let relay = Relay::start().await;
    let app = App::new(&relay);
    let stage = Stage::new(&app, quick());
    stage.records(0, |_| {});
    until("the checks", || stage.window.state()["checks"] == "on" && relay.line().takes).await;
    let call = relay.line().messages[0]["call"].clone();
    let mut asked = 0;
    for (n, rights) in [None, Some(json!(["ear2", "ear2_me"])), Some(json!(["ear2"]))].into_iter().enumerate() {
        let lets = rights.as_ref().is_some_and(|rights| rights.as_array().unwrap().len() == 2);
        if let Some(rights) = rights {
            relay.says(json!({"type": "ticket", "call": call, "rights": rights, "sound": true}));
            // What the window shows of the next message tells that the record has read this one.
            let state = if lets { "off" } else { "on" };
            relay.says(json!({"type": "sentences", "call": call, "state": state}));
            until("the ticket", || stage.window.state()["sentences"] == state).await;
        }
        let start = 1_000 * n as u64;
        app.records(start, start + 1_000).await;
        stage.passes(1_000);
        let line = json!({"side": "me", "ear_line": n + 1, "start_ms": start, "end_ms": start + 900, "text": "That sounds good to me.", "lang": "en"});
        stage.told(json!({"in": "end", "data": line}));
        if lets {
            asked += 1;
            until("its job", || relay.line().jobs("second_ear").len() == asked).await;
            let job = relay.line().jobs("second_ear")[asked - 1].clone();
            relay.says(heard_the_same(&call, &job));
        }
        until("the line", || stage.window.of("line.settled").len() == n + 1).await;
        a_moment().await;
        assert_eq!(relay.line().jobs("second_ear").len(), asked, "line {n}");
    }
}

/// In its first message the relay says that nobody can write a sentence, later that somebody can, and in the end that this call
/// has had as many as it may. That stays so with a relay that has forgotten it, and the checks go on.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn the_window_hears_whether_answers_come_and_that_they_are_used_up() {
    let relay = Relay::start().await;
    relay.no_sentences.store(true, Ordering::SeqCst);
    let app = App::new(&relay);
    let stage = Stage::new(&app, quick());
    stage.records(0, |_| {});
    let says = || {
        let state = stage.window.state();
        (state["sentences"].clone(), state["sentences_why"].clone())
    };
    until("no sentences", || says() == (json!("off"), Value::Null) && relay.line().takes).await;
    let call = relay.line().messages[0]["call"].clone();
    relay.says(json!({"type": "sentences", "call": call, "state": "on"}));
    until("sentences", || says() == (json!("on"), Value::Null)).await;
    relay.says(json!({"type": "checks", "call": call, "state": "on", "code": "no_more_answers", "message": "…"}));
    until("the last one", || says() == (json!("off"), json!("used_up"))).await;
    assert_eq!(stage.window.state()["checks"], "on");
    relay.no_sentences.store(false, Ordering::SeqCst);
    relay.goes(0);
    until("the relay again", || relay.connections() == 2 && stage.window.state()["checks"] == "on" && relay.line().takes).await;
    assert_eq!(says(), (json!("off"), json!("used_up")));
}

/// "Nothing to fix" stands on the file, so the window hears that it is ready only while the relay says so, and never of the one before.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn the_file_of_the_call_is_ready_only_while_the_relay_has_it() {
    let relay = Relay::start().await;
    let app = App::new(&relay);
    let stage = Stage::new(&app, quick());
    stage.records(0, |_| {});
    until("the relay", || relay.line().takes).await;
    let call = relay.line().messages[0]["call"].clone();
    let pick = |id: &str, file: &str| {
        let command = json!({"command": "file.pick", "command_id": id, "call": call, "data": {"file_id": file}});
        stage.door.put(Order::Command(serde_json::from_value(command).expect("a command")));
    };
    let is = |file: &str, pack: Value| {
        let state = stage.window.state();
        (&state["file_id"], &state["pack"]["state"]) == (&json!(file), &pack)
    };
    pick("k-1", "p_james");
    until("the file, and nobody has it", || is("p_james", Value::Null)).await;
    relay.says(json!({"type": "pack", "call": call, "state": "ready", "file_id": "p_james"}));
    until("the file is ready", || is("p_james", json!("ready"))).await;
    pick("k-2", "p_sara");
    until("another file", || is("p_sara", json!("reading"))).await;
    relay.says(json!({"type": "pack", "call": call, "state": "ready", "file_id": "p_james"}));
    relay.says(json!({"type": "sentences", "call": call, "state": "off"}));
    until("what came behind it", || stage.window.state()["sentences"] == "off").await;
    assert!(is("p_sara", json!("reading")), "it was about the one before");
    relay.says(json!({"type": "pack", "call": call, "state": "ready", "file_id": "p_sara"}));
    until("the other file is ready", || is("p_sara", json!("ready"))).await;
    relay.goes(0);
    until("a relay that does not know the call", || relay.connections() == 2 && stage.window.state()["checks"] == "on" && relay.line().takes).await;
    assert!(is("p_sara", Value::Null));
}

#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn a_new_ticket_goes_over_the_same_connection_before_the_old_one_ends() {
    let relay = Relay::start().await;
    let app = App::new(&relay);
    *lock(&app.server) = Server::Gives(relay.url.clone(), chrono::Duration::seconds(3));
    let mut policy = quick();
    (policy.connection.refresh_early, policy.connection.refresh_retry) = (Duration::from_secs(2), Duration::from_millis(500));
    let stage = Stage::new(&app, policy);
    stage.records(0, |_| {});
    until("two newer tickets", || relay.line().of("ticket").len() >= 2).await;
    let line = relay.line();
    assert_eq!((relay.connections(), line.ticket.as_str()), (1, "Bearer t1"));
    let tickets: Vec<&Value> = line.messages.iter().filter(|message| message["type"] == "ticket").map(|message| &message["data"]["token"]).collect();
    assert_eq!(tickets[..2], [&json!("t2"), &json!("t3")]);
    // The server says no: this ends the checks, and nothing else.
    *lock(&app.server) = Server::Says(NoTicket::Never);
    until("the end of the connection", || relay.line().closed.is_some()).await;
    assert_eq!(relay.line().closed, Some(1_000), "the relay hears that it is over, and keeps nothing");
    until("the word for it", || stage.window.state()["checks"] == "paused").await;
    let asked = lock(&app.asked).len();
    stage.hears(0, 900, "The price is 2,000 riyals.");
    stage.passes(20_000);
    stage.records(20_000, |_| {});
    until("a line all the same", || stage.window.lines().get("them-1").is_some_and(|line| facts_of(line)[0].1 == "\"not_checked\"")).await;
    a_moment().await;
    assert_eq!((relay.connections(), lock(&app.asked).len()), (1, asked), "never asked again");
    let checks = stage.window.checks();
    assert!(checks.ends_with(&["on".into(), "paused".into()]) && checks.iter().filter(|checks| *checks == "on").count() <= 2, "said once: {checks:?}");
}

/// The relay opens a file only when the state of the call and the newest ticket name the same person.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn the_person_our_user_picks_stands_in_the_next_ticket_at_once() {
    let is = |id: &str| Person::Is(id.into());
    let relay = Relay::start().await;
    let app = App::new(&relay);
    let stage = Stage::new(&app, quick());
    stage.records(0, |_| {});
    until("the checks", || stage.window.state()["checks"] == "on" && relay.line().takes).await;
    assert_eq!(*lock(&app.people), [Person::AsBefore], "nobody was picked: the server is asked as always");
    let mut asked = vec![Person::AsBefore];
    for (file_id, person) in [(Some("p_james"), is("p_james")), (Some("p_sara"), is("p_sara")), (None, Person::Nobody)] {
        stage.picks(file_id).await;
        asked.push(person);
        until("a newer ticket", || relay.line().of("ticket").len() + 1 == asked.len()).await;
        assert_eq!(*lock(&app.people), asked);
        let line = relay.line();
        let newest = line.messages.iter().rposition(|message| message["type"] == "ticket").unwrap();
        let state = line.messages[..newest].iter().rfind(|message| message["type"] == "call.state").unwrap();
        assert_eq!(state["data"].get("file_id").and_then(Value::as_str), file_id, "the old file is shut before the new ticket is there");
    }
    // The same one again is no news.
    stage.picks(None).await;
    a_moment().await;
    assert_eq!((relay.connections(), *lock(&app.people) == asked), (1, true));
    assert_eq!(stage.window.state()["checks"], "on");
}

/// "Add this name": the server knows more of the file, and only a new ticket tells the relay so. The person is not named again, the
/// connection stays, and neither the sound nor a caption waits.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn a_name_that_was_added_brings_a_new_ticket_over_the_same_connection() {
    let relay = Relay::start().await;
    let app = App::new(&relay);
    let stage = Stage::new(&app, quick());
    stage.records(0, |_| {});
    stage.picks(Some("p_james")).await;
    until("the ticket with the person", || relay.line().takes && !relay.line().of("ticket").is_empty()).await;
    let (tickets, asked) = (relay.line().of("ticket").len(), lock(&app.people).len());

    stage.calls.knows_more("rec-1");
    until("a newer ticket", || relay.line().of("ticket").len() == tickets + 1).await;
    assert_eq!(lock(&app.people)[asked..], [Person::AsBefore], "who the call is with stays as the server has it");
    assert_eq!((relay.connections(), stage.window.state()["checks"].clone()), (1, json!("on")));

    // Of a call that is not the one that runs: nothing.
    stage.calls.knows_more("rec-0");
    a_moment().await;
    assert_eq!(relay.line().of("ticket").len(), tickets + 1);
}

/// Each pick is told once. The tickets after it leave the person as the server has him: the call may have been moved to another
/// one on the website since.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn a_ticket_that_is_only_renewed_never_names_the_person_again() {
    let relay = Relay::start().await;
    let app = App::new(&relay);
    *lock(&app.server) = Server::Gives(relay.url.clone(), chrono::Duration::seconds(3));
    let mut policy = quick();
    (policy.connection.refresh_early, policy.connection.refresh_retry) = (Duration::from_secs(2), Duration::from_millis(500));
    let stage = Stage::new(&app, policy);
    stage.records(0, |_| {});
    stage.picks(Some("p_james")).await;
    until("three renewed tickets", || {
        let people = lock(&app.people);
        people.iter().rposition(|person| *person != Person::AsBefore).is_some_and(|told| people.len() >= told + 4)
    })
    .await;
    let named: Vec<Person> = lock(&app.people).iter().filter(|person| **person != Person::AsBefore).cloned().collect();
    assert_eq!(named, [Person::Is("p_james".into())]);
}

#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn a_pick_is_told_until_the_server_has_it() {
    let james = Person::Is("p_james".into());
    // Before the server knows the call: the first ticket has it.
    let relay = Relay::start().await;
    let app = App::new(&relay);
    *lock(&app.session) = None;
    let stage = Stage::new(&app, quick());
    stage.records(0, |_| {});
    stage.picks(Some("p_james")).await;
    until("the pick", || stage.window.state()["file_id"] == "p_james").await;
    *lock(&app.session) = Some("s-9".into());
    until("the checks", || stage.window.state()["checks"] == "on" && relay.line().takes).await;
    assert_eq!(lock(&app.people)[0], james);

    // While the server does not answer: again and again, and once more never.
    let relay = Relay::start().await;
    let app = App::new(&relay);
    let mut policy = quick();
    policy.connection.refresh_retry = Duration::from_millis(50);
    let stage = Stage::new(&app, policy);
    stage.records(0, |_| {});
    until("the checks", || stage.window.state()["checks"] == "on" && relay.line().takes).await;
    *lock(&app.server) = Server::Says(NoTicket::Later);
    stage.picks(Some("p_james")).await;
    until("three tries", || lock(&app.people).len() >= 4).await;
    assert!(lock(&app.people)[1..].iter().all(|person| *person == james));
    assert_eq!((stage.window.state()["checks"].clone(), relay.connections()), (json!("on"), 1), "the call goes on with the ticket it has");
    *lock(&app.server) = Server::Gives(relay.url.clone(), chrono::Duration::minutes(15));
    until("the ticket", || !relay.line().of("ticket").is_empty()).await;
    let asked = lock(&app.people).len();
    a_moment().await;
    assert_eq!(lock(&app.people).len(), asked);
}

#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn a_server_that_gives_no_ticket_leaves_the_call_as_it_was() {
    for (no, most_asked) in [(NoTicket::Never, 1), (NoTicket::Later, 1_000)] {
        let relay = Relay::start().await;
        let app = App::new(&relay);
        *lock(&app.server) = Server::Says(no);
        let stage = Stage::new(&app, quick());
        stage.records(0, |_| {});
        app.records(0, 2_000).await;
        stage.hears(0, 900, "The price is 2,000 riyals.");
        stage.passes(10_000);
        stage.records(10_000, |_| {});
        until("the line", || stage.window.lines().get("them-1").is_some_and(|line| facts_of(line)[0].1 == "\"not_checked\"")).await;
        a_moment().await;
        let asked = lock(&app.asked).len();
        assert!((1..=most_asked).contains(&asked), "{asked}");
        assert_eq!((relay.connections(), relay.refused.load(Ordering::SeqCst)), (0, 0), "nothing leaves this computer");
        if no == NoTicket::Later {
            *lock(&app.server) = Server::Gives(relay.url.clone(), chrono::Duration::minutes(15));
            until("the checks", || stage.window.state()["checks"] == "on" && relay.line().takes).await;
        }
    }
}

/// Nobody knows the language yet: nothing leaves the computer, and the window does not say that it is not ready. When it is heard
/// the server is asked again at once, and the call has its checks, or the window says that this one is not ready.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn while_nobody_knows_the_language_the_window_says_that_and_not_that_it_is_not_ready() {
    for is_open in [true, false] {
        let relay = Relay::start().await;
        let app = App::new(&relay);
        *lock(&app.server) = Server::Says(NoTicket::NotKnown);
        let stage = Stage::new(&app, quick());
        let says = || (stage.window.state()["checks"].clone(), stage.window.state().get("checks_why").cloned());
        stage.records(0, |recorded| recorded.speaks = None);
        app.records(0, 2_000).await;
        until("the reason", || says() == (json!("paused"), Some(json!("language_unknown")))).await;
        a_moment().await;
        assert_eq!((lock(&app.asked).len(), relay.connections(), relay.refused.load(Ordering::SeqCst)), (1, 0, 0), "nothing leaves this computer");
        assert_eq!(stage.window.state()["captions"], "on");

        let gives = Server::Gives(relay.url.clone(), chrono::Duration::minutes(15));
        *lock(&app.server) = if is_open { gives } else { Server::Says(NoTicket::NotOpen) };
        stage.records(2_000, |recorded| recorded.speaks = Some("ur".into()));
        let then = if is_open { (json!("on"), None) } else { (json!("paused"), Some(json!("language"))) };
        until("what is true now", || says() == then).await;
        assert_eq!((lock(&app.asked).len(), relay.connections()), (2, usize::from(is_open)));
    }
}

const NOT_KNOWN: (&str, &str) = ("paused", "language_unknown");

/// The call is set to English, only English is open, and everybody speaks Urdu. Today's captions don't name the language of a line,
/// so nobody would notice: nothing of the call leaves the computer, and nobody asks the server again and again.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn sixty_urdu_lines_in_plain_captions_reach_no_relay_while_only_english_is_open() {
    common::init_tls();
    let relay = Relay::start().await;
    let app = App::new(&relay);
    // App\Services\Madad\LanguageSwitch with "English" alone.
    let url = relay.url.clone();
    let server = MockServer::start(Router::new().route("POST", "/api/madad/calls/s-1/ticket", move |request: &common::Recorded, _| {
        let langs = request.json()["langs"].clone();
        let of = |side: &str| langs[side].as_str().map(str::to_string);
        let reason = if [of("me"), of("them")].iter().flatten().any(|lang| lang != "en") { "language" } else { "language_unknown" };
        let refusal = json!({"code": "turned_off", "feature": "madad", "reason": reason, "message": "Not yet."});
        let given = json!({"url": url, "token": "t1", "expires_at": Utc::now() + chrono::Duration::minutes(15), "rights": ["ear2"]});
        if langs == json!({"me": "en", "them": "en"}) { Reply::json(200, given) } else { Reply::json(403, refusal) }.into()
    }));
    let api = ApiClient::new(&server.base_url(), &[], Some("7|eld_TOKEN_PLACEHOLDER".into())).unwrap();
    *lock(&app.server) = Server::Asks(Arc::new(api), Arc::default());
    *lock(&app.names) = Some(false);
    *lock(&app.spoken) = Some(Spoken { me: Some("en".into()), them: Some("en".into()) });
    let stage = Stage::new(&app, quick());
    let says = || { let state = stage.window.state(); (state["checks"].clone(), state["checks_why"].clone()) };
    stage.records(0, |recorded| recorded.reads = "en".into());
    until("the reason", || says() == (json!(NOT_KNOWN.0), json!(NOT_KNOWN.1))).await;
    for n in 0..60 {
        let from = 2_000 * n;
        app.records(from, from + 2_000).await;
        stage.passes(2_000);
        stage.told(json!({"in": "end", "data": {"side": "them", "ear_line": n + 1, "start_ms": from, "end_ms": from + 1_800, "text": format!("قیمت {},000 روپے ہے", n + 2)}}));
    }
    a_moment().await;
    assert_eq!((relay.connections(), relay.refused.load(Ordering::SeqCst)), (0, 0), "no question to the relay, no second of the second ear");
    assert_eq!(lock(&app.asked).len(), 1);
    assert_eq!(stage.window.state()["captions"], "on");

    // The same call once translated captions hear it: this server does give a ticket.
    *lock(&app.names) = Some(true);
    until("the checks", || says().0 == "on" && relay.line().takes).await;
}

/// The streams that name the language come a moment after the call: then it has its checks at once, and the window never said that it
/// has none. When plain captions hear it again, the ticket goes back and nothing more leaves, until the others are there once more.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn a_call_has_checks_only_while_its_captions_name_the_language() {
    let relay = Relay::start().await;
    let app = App::new(&relay);
    *lock(&app.server) = Server::OnlyNamed(relay.url.clone());
    *lock(&app.names) = None;
    *lock(&app.spoken) = Some(Spoken { me: Some("en".into()), them: Some("en".into()) });
    // Nobody looks by themselves here: each change is told.
    let stage = Stage::looking_every(&app, quick(), Duration::from_secs(600), |links| links);
    let says = || { let state = stage.window.state(); (state["checks"].clone(), state["checks_why"].clone()) };
    let hear = |names: bool| {
        *lock(&app.names) = Some(names);
        stage.calls.languages_known();
    };
    stage.records(0, |_| {});
    until("the first question", || lock(&app.asked).len() == 1).await;
    a_moment().await;
    assert_ne!(says().1, NOT_KNOWN.1, "it may be over in a moment");
    hear(true);
    until("the checks", || says().0 == "on" && relay.line().takes).await;
    assert_eq!(*lock(&app.asked_while), [None, Some(true)]);
    assert!(stage.window.of("call.state").iter().all(|state| state["data"]["checks_why"] != NOT_KNOWN.1), "the window never said it");

    app.records(0, 2_000).await;
    hear(false);
    until("the reason", || says() == (json!(NOT_KNOWN.0), json!(NOT_KNOWN.1))).await;
    until("the end of the connection", || relay.line().closed.is_some()).await;
    let heard = relay.line().sound_to(Side::Them);
    app.records(2_000, 6_000).await;
    a_moment().await;
    assert_eq!((relay.connections(), relay.line().sound_to(Side::Them)), (1, heard), "not one second more");
    hear(true);
    until("the checks again", || says().0 == "on" && relay.connections() == 2 && relay.line().takes).await;
    assert_eq!(*lock(&app.asked_while), [None, Some(true), Some(false), Some(true)], "one question for each change");
}

/// No stream comes at all, and nobody tells: whoever looks at the call says it to the window, once.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn a_call_that_no_captions_hear_says_that_it_has_no_checks() {
    let relay = Relay::start().await;
    let app = App::new(&relay);
    *lock(&app.server) = Server::OnlyNamed(relay.url.clone());
    *lock(&app.names) = None;
    *lock(&app.spoken) = Some(Spoken { me: Some("en".into()), them: Some("en".into()) });
    let stage = Stage::new(&app, quick());
    stage.records(0, |_| {});
    until("the reason", || stage.window.state()["checks_why"] == NOT_KNOWN.1).await;
    a_moment().await;
    assert_eq!((lock(&app.asked).len(), relay.connections()), (1, 0));
    assert_eq!(stage.window.of("call.state").iter().filter(|state| state["data"]["checks_why"] == NOT_KNOWN.1).count(), 1);
}

/// With every language open the server gives a ticket whatever is known: whichever streams hear the call, it keeps its one connection
/// and its checks, and every second of it is heard.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn with_every_language_open_it_does_not_matter_which_captions_hear_the_call() {
    let relay = Relay::start().await;
    let app = App::new(&relay);
    *lock(&app.names) = None;
    *lock(&app.spoken) = Some(Spoken { me: Some("en".into()), them: Some("en".into()) });
    let stage = Stage::new(&app, quick());
    stage.records(0, |_| {});
    until("the checks", || stage.window.state()["checks"] == "on" && relay.line().takes).await;
    for (n, names) in [Some(true), Some(false), None, Some(true)].into_iter().enumerate() {
        *lock(&app.names) = names;
        stage.calls.languages_known();
        let from = 2_000 * n as u64;
        app.records(from, from + 2_000).await;
        a_moment().await;
    }
    until("all of the sound", || relay.line().sound_to(Side::Them) == 8_000 && relay.line().sound_to(Side::Me) == 8_000).await;
    assert_eq!((relay.connections(), relay.line().closed), (1, None));
    assert!(stage.window.of("call.state").iter().all(|state| state["data"].get("checks_why").is_none()), "never a word about the language");
    assert_eq!(stage.window.state()["checks"], "on");
    assert_eq!(*lock(&app.asked_while), [None, Some(true), Some(false), Some(true)], "the server hears of each change and of nothing else");
}

/// The language of the call is not open for this person: nothing leaves the computer, the window says why, and nobody asks again
/// and again. In an open language the call has its checks, and in the next closed one it loses them at once.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn a_call_has_checks_only_in_an_open_language_and_the_window_says_why_not() {
    let relay = Relay::start().await;
    let app = App::new(&relay);
    let gives = Server::Gives(relay.url.clone(), chrono::Duration::minutes(15));
    *lock(&app.server) = Server::Says(NoTicket::NotOpen);
    let stage = Stage::new(&app, quick());
    let speaks = |elapsed_ms: u64, lang: &str| stage.records(elapsed_ms, |recorded| recorded.speaks = Some(lang.into()));
    let says = || (stage.window.state()["checks"].clone(), stage.window.state().get("checks_why").cloned());
    let not_open = (json!("paused"), Some(json!("language")));
    speaks(0, "ur");
    app.records(0, 2_000).await;
    until("the reason", || says() == not_open).await;
    a_moment().await;
    assert_eq!((lock(&app.asked).len(), relay.connections(), relay.refused.load(Ordering::SeqCst)), (1, 0, 0), "nothing leaves this computer");
    assert_eq!(stage.window.state()["captions"], "on");

    // Our user picks an open one.
    *lock(&app.server) = gives.clone();
    speaks(2_000, "en");
    until("the checks", || says() == (json!("on"), None) && relay.line().takes).await;
    assert_eq!((lock(&app.asked).len(), relay.connections()), (2, 1));
    app.records(2_000, 4_000).await;
    until("the sound", || relay.line().sound_of(Side::Them, 2_000, 4_000) > 1_000).await;
    assert_eq!(relay.line().sound_of(Side::Them, 0, 2_000), 0, "what was said in the closed language stays here");

    // The call goes on in a closed one: the connection ends, though its ticket is good for a quarter of an hour.
    *lock(&app.server) = Server::Says(NoTicket::NotOpen);
    speaks(4_000, "ur");
    until("the reason again", || says() == not_open).await;
    until("the end of the connection", || !relay.line().takes).await;
    let (before, sound) = (relay.connections(), relay.line().sound_to(Side::Them));
    app.records(4_000, 6_000).await;
    a_moment().await;
    assert_eq!((relay.connections(), relay.line().sound_to(Side::Them), lock(&app.asked).len()), (before, sound, 3));

    // Another name of theirs is no other language.
    stage.records(6_000, |recorded| (recorded.speaks, recorded.with) = (Some("ur".into()), Some("James".into())));
    a_moment().await;
    assert_eq!(lock(&app.asked).len(), 3);

    *lock(&app.server) = gives;
    speaks(8_000, "en");
    until("the checks once more", || says() == (json!("on"), None) && relay.line().takes).await;
    app.records(8_000, 10_000).await;
    until("the sound again", || relay.line().sound_of(Side::Them, 8_000, 10_000) > 1_000).await;
    assert_eq!(relay.line().sound_of(Side::Them, 0, 8_000), 0, "nor the last seconds of it");
}

/// Nobody has said the language of the call, and the app shows it in the one our user reads. When exactly that one is heard or
/// picked, the state of the call looks as before. The server hears of it all the same: at once, and also when nobody says so.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn a_language_that_becomes_known_brings_the_checks_though_the_state_shows_nothing_new() {
    let english = || Some(Spoken { me: Some("en".into()), them: Some("en".into()) });
    for (is_told, look) in [(true, Duration::from_secs(600)), (false, Duration::from_millis(100))] {
        let relay = Relay::start().await;
        let app = App::new(&relay);
        let gives = Server::Gives(relay.url.clone(), chrono::Duration::minutes(15));
        *lock(&app.server) = Server::Says(NoTicket::NotOpen);
        *lock(&app.spoken) = Some(Spoken::default());
        let stage = Stage::looking_every(&app, quick(), look, |links| links);
        let on_auto = |elapsed_ms: u64, speaks: Option<&str>| stage.records(elapsed_ms, |recorded| (recorded.reads, recorded.speaks) = ("en".into(), speaks.map(str::to_string)));
        on_auto(0, None);
        until("the reason", || stage.window.state()["checks_why"] == "language").await;
        a_moment().await;
        stage.calls.languages_known();
        a_moment().await;
        assert_eq!(lock(&app.asked).len(), 1, "nothing is known yet, so nobody asks again");

        *lock(&app.server) = gives;
        *lock(&app.spoken) = english();
        on_auto(2_000, Some("en"));
        if is_told {
            a_moment().await;
            assert_eq!(lock(&app.asked).len(), 1, "the state alone does not say it");
            stage.calls.languages_known();
        }
        until("the checks", || stage.window.state()["checks"] == "on" && relay.line().takes).await;
        stage.calls.languages_known();
        a_moment().await;
        assert_eq!(*lock(&app.asked_in), [Some(Spoken::default()), english()], "one more ticket, and no third one");
        assert_eq!(relay.connections(), 1);
    }
}

/// The language button of the captions. The live engine hears of it also when the state of the call shows nothing new, and a
/// change that the state does show costs one ticket and not two.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn a_picked_language_reaches_the_engine_and_the_server_once() {
    let relay = Relay::start().await;
    let app = App::new(&relay);
    let spoken = |language: &str| Some(Spoken { me: Some(language.into()), them: Some(language.into()) });
    *lock(&app.spoken) = Some(Spoken::default());
    let stage = Stage::looking_every(&app, quick(), Duration::from_secs(600), |links| links);
    stage.calls.language_picked();
    assert!(lock(&app.translated).is_empty(), "without a call nothing is asked to translate");
    let picks = |elapsed_ms: u64, language: &str| {
        *lock(&app.spoken) = spoken(language);
        stage.calls.language_picked();
        stage.records(elapsed_ms, |recorded| (recorded.reads, recorded.speaks) = ("ur".into(), Some(language.into())));
    };
    stage.records(0, |recorded| (recorded.reads, recorded.speaks) = ("ur".into(), None));
    until("the first ticket", || relay.line().takes).await;
    let told = lock(&app.translated).len();

    // Until now it was shown in Urdu because our user reads that.
    picks(2_000, "ur");
    until("a ticket that says so", || lock(&app.asked_in).last() == Some(&spoken("ur"))).await;
    assert_eq!(lock(&app.translated).len(), told + 1);
    a_moment().await;
    assert_eq!(lock(&app.asked).len(), 2);

    picks(4_000, "ar");
    until("a ticket for the next one", || lock(&app.asked_in).last() == Some(&spoken("ar"))).await;
    a_moment().await;
    assert_eq!(lock(&app.asked).len(), 3, "the state shows it too, and that is no second change");
}

/// The captions of a call whose language was closed are plain ones. They are told once when it is open again, however it came to
/// be: another language, or the owner opened this one. A call that was never closed is told nothing.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn a_call_is_told_once_that_its_language_is_open_again() {
    let relay = Relay::start().await;
    let app = App::new(&relay);
    let gives = Server::Gives(relay.url.clone(), chrono::Duration::minutes(15));
    let stage = Stage::new(&app, Policy { open_again: Duration::from_millis(200), ..quick() });
    let speaks = |elapsed_ms: u64, lang: &str| stage.records(elapsed_ms, |recorded| recorded.speaks = Some(lang.into()));
    let says = |why: Value| stage.window.state().get("checks_why").cloned().unwrap_or_default() == why;
    let opened = || lock(&app.opened).clone();
    speaks(0, "en");
    until("the checks", || relay.line().takes).await;
    speaks(1_000, "ar");
    until("another ticket", || lock(&app.asked).len() == 2).await;
    a_moment().await;
    assert!(opened().is_empty(), "it was open all the time");

    *lock(&app.server) = Server::Says(NoTicket::NotOpen);
    speaks(2_000, "ur");
    until("the reason", || says(json!("language"))).await;
    let asked = lock(&app.asked).len();
    until("two more questions", || lock(&app.asked).len() >= asked + 2).await;
    assert!(opened().is_empty());
    // The owner opens it.
    *lock(&app.server) = gives.clone();
    until("the checks again", || says(Value::Null) && relay.line().takes).await;
    assert_eq!(opened(), ["rec-1"]);
    speaks(3_000, "ar");
    a_moment().await;
    assert_eq!(opened(), ["rec-1"], "once");
}

/// The languages that were open are known better now, and that one is closed: the same way back.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn a_language_that_becomes_known_and_is_closed_takes_the_checks() {
    let relay = Relay::start().await;
    let app = App::new(&relay);
    *lock(&app.spoken) = Some(Spoken::default());
    let stage = Stage::new(&app, quick());
    stage.records(0, |recorded| (recorded.reads, recorded.speaks) = ("ur".into(), None));
    until("the checks", || stage.window.state()["checks"] == "on" && relay.line().takes).await;
    *lock(&app.server) = Server::Says(NoTicket::NotOpen);
    *lock(&app.spoken) = Some(Spoken { me: Some("ur".into()), them: Some("ur".into()) });
    until("the reason", || stage.window.state()["checks_why"] == "language").await;
    a_moment().await;
    assert_eq!((lock(&app.asked).len(), relay.connections()), (2, 1));

    // The recording is over: whatever its languages are now, nobody asks for it any more.
    *lock(&app.recording) = None;
    *lock(&app.spoken) = Some(Spoken::default());
    a_moment().await;
    assert_eq!(lock(&app.asked).len(), 2);
}

/// The owner opens the language while the call runs: nobody has to press anything.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn a_language_that_is_opened_meanwhile_brings_the_checks() {
    let relay = Relay::start().await;
    let app = App::new(&relay);
    *lock(&app.server) = Server::Says(NoTicket::NotOpen);
    let stage = Stage::new(&app, Policy { open_again: Duration::from_millis(200), ..quick() });
    stage.records(0, |_| {});
    until("a second question", || lock(&app.asked).len() >= 2).await;
    *lock(&app.server) = Server::Gives(relay.url.clone(), chrono::Duration::minutes(15));
    until("the checks", || stage.window.state()["checks"] == "on" && relay.line().takes).await;
}

/// The owner closes the language while the call runs: the server names the call to the relay, which ends the connection as for a
/// ticket that is over (docs/MADAD_API.md, MX-42). The window says why, and the captions go on.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn a_language_that_is_closed_meanwhile_takes_the_checks_and_says_why() {
    let relay = Relay::start().await;
    let app = App::new(&relay);
    let stage = Stage::new(&app, Policy { open_again: Duration::from_millis(500), ..quick() });
    stage.records(0, |recorded| recorded.speaks = Some("ur".into()));
    until("the checks", || stage.window.state()["checks"] == "on" && relay.line().takes).await;

    *lock(&app.server) = Server::Says(NoTicket::NotOpen);
    relay.says(json!({"type": "checks", "state": "stopped"}));
    relay.goes(4401);
    until("the reason", || stage.window.state()["checks_why"] == "language").await;
    assert_eq!((stage.window.state()["checks"].clone(), stage.window.state()["captions"].clone()), (json!("paused"), json!("on")));
    app.records(2_000, 4_000).await;
    until("one more question", || lock(&app.asked).len() >= 3).await;
    assert_eq!((relay.connections(), stage.window.state()["checks_why"].clone()), (1, json!("language")), "it is not tried without a ticket");

    // And opens it again.
    *lock(&app.server) = Server::Gives(relay.url.clone(), chrono::Duration::minutes(15));
    until("the checks again", || stage.window.state()["checks"] == "on" && stage.window.state().get("checks_why").is_none()).await;
    assert_eq!(relay.connections(), 2);
}

#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn no_ticket_is_asked_for_before_the_server_knows_the_call() {
    let relay = Relay::start().await;
    let app = App::new(&relay);
    *lock(&app.session) = None;
    let stage = Stage::new(&app, quick());
    stage.records(0, |_| {});
    a_moment().await;
    assert_eq!((lock(&app.asked).len(), relay.connections()), (0, 0));
    // The live engine's first streams are asked for with the session of the call, so they find its languages.
    assert_eq!(*lock(&app.translated), [Some("rec-1".to_string())]);
    *lock(&app.session) = Some("s-9".into());
    until("the checks", || stage.window.state()["checks"] == "on" && relay.line().takes).await;
    assert_eq!(*lock(&app.asked), ["s-9"]);
}

#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn a_muted_side_a_pause_and_switched_off_checks_send_nothing() {
    let relay = Relay::start().await;
    let app = App::new(&relay);
    let stage = Stage::new(&app, quick());
    stage.records(0, |_| {});
    until("the checks", || stage.window.state()["checks"] == "on" && relay.line().takes).await;
    app.records(0, 1_000).await;
    stage.calls.mute(Channel::Mic, true);
    app.records(1_000, 2_000).await;
    stage.calls.mute(Channel::Mic, false);
    app.records(2_000, 3_000).await;
    until("the last sound", || [Side::Me, Side::Them].iter().all(|side| relay.line().sound_to(*side) == 3_000)).await;
    // Paused: the recorder gives nothing by itself. What it gave before goes before the word for the pause.
    app.records(3_000, 3_050).await;
    stage.passes(3_050);
    stage.records(3_050, |recorded| recorded.paused = true);
    until("the pause", || relay.line().of("call.state").last().is_some_and(|state| state["data"]["state"] == "paused")).await;
    let line = relay.line();
    let pause = line.messages.iter().position(|message| message["data"]["state"] == "paused").unwrap();
    for side in [Side::Me, Side::Them] {
        assert_eq!(line.sound_of(side, 3_000, 4_000), 40, "what fills packets of 20 ms");
    }
    assert!(line.sound.iter().all(|one| one.after <= pause));
    // A piece that comes all the same waits, and goes once the call goes on.
    app.records(3_050, 3_100).await;
    a_moment().await;
    assert_eq!(relay.line().unasked, 0);
    stage.passes(5_000);
    stage.records(3_050, |_| {});
    app.records(3_100, 4_000).await;
    until("sound after the pause", || [Side::Me, Side::Them].iter().all(|side| relay.line().sound_to(*side) == 4_000)).await;
    let line = relay.line();
    assert_eq!((line.sound_of(Side::Me, 1_000, 2_000), line.sound_of(Side::Them, 1_000, 2_000)), (0, 1_000));
    assert_eq!((line.sound_of(Side::Me, 0, 1_000), line.sound_of(Side::Me, 2_000, 3_000), relay.connections()), (1_000, 1_000, 1));
    // Without captions there is nothing to check, so nobody gets the sound.
    stage.records(4_000, |recorded| recorded.captions = Captions::Off);
    until("no captions", || relay.line().of("call.state").last().is_some_and(|state| state["data"]["captions"] == "off")).await;
    let before = relay.line().sound.len();
    app.records(4_000, 6_000).await;
    a_moment().await;
    assert_eq!((relay.line().sound.len(), relay.line().unasked), (before, 0));
}

#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn everything_ends_with_the_call_and_the_next_one_begins_anew() {
    let relay = Relay::start().await;
    let app = App::new(&relay);
    let stage = Stage::new(&app, quick());
    stage.records(0, |_| {});
    until("the checks", || stage.window.state()["checks"] == "on" && relay.line().takes).await;
    app.records(0, 1_000).await;
    // The recording ends; the last results still come, then the record says its last word.
    stage.passes(1_000);
    stage.door.put(Order::Recorded(None, stage.time()));
    until("the end of the recording", || relay.line().of("call.state").last().is_some_and(|state| state["data"]["state"] == "after")).await;
    assert_eq!(relay.line().closed, None, "a result may still come");
    let line = relay.line();
    assert_eq!((line.sound_of(Side::Me, 0, 1_000), line.sound_of(Side::Them, 0, 1_000)), (1_000, 1_000), "all of the sound went before it");
    let after = line.messages.iter().position(|message| message["data"]["state"] == "after").unwrap();
    assert!(line.sound.iter().all(|one| one.after <= after));
    stage.passes(11_000);
    until("the goodbye", || relay.line().closed == Some(1_000)).await;
    assert_eq!(relay.line().messages.last().unwrap()["data"]["state"], "ended");
    assert!(!app.hears(Channel::Mic) && !app.hears(Channel::System));
    assert_eq!(*lock(&app.translated), [Some("rec-1".to_string()), None]);
    a_moment().await;
    assert_eq!(relay.connections(), 1);
    // The next call, and the switch goes off in the middle of it.
    *lock(&app.recording) = Some("rec-2".into());
    *lock(&app.session) = Some("s-2".into());
    stage.records(0, |_| {});
    until("the next call", || relay.connections() == 2 && !relay.line().messages.is_empty()).await;
    assert_ne!(relay.line().messages[0]["call"], lock(&relay.lines)[0].messages[0]["call"]);
    assert_eq!(*lock(&app.asked), ["s-1", "s-2"]);
    stage.door.put(Order::Stop);
    until("its goodbye", || relay.line().closed == Some(1_000)).await;
    assert!(!app.hears(Channel::Mic) && lock(&app.translated).last() == Some(&None));
}

#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn a_record_that_begins_again_gets_a_way_of_its_own_and_a_forgotten_one_ends() {
    let relay = Relay::start().await;
    let app = App::new(&relay);
    let calls = Calls::looking_every(app.clone(), tokio::runtime::Handle::current(), quick(), Duration::from_millis(100));
    let (door, _orders) = queue();
    calls.joined(door);
    let links = calls.links();
    let give = |link: &mut Box<dyn Link>, call: &str| link.give(Now { steady_ms: 0, rec_ms: 500 }, &state(call, "live", "on"));
    let mut first = links(&"c_1".into());
    assert!(!give(&mut first, "c_1"), "not connected yet");
    until("the first", || give(&mut first, "c_1") && !relay.line().messages.is_empty()).await;
    // The first record broke. In a release build its link stays where it is, so nobody drops it here either.
    let mut second = links(&"c_2".into());
    until("the end of the first", || lock(&relay.lines)[0].closed == Some(1_000)).await;
    until("the second", || relay.connections() == 2 && give(&mut second, "c_2") && !relay.line().messages.is_empty()).await;
    assert_eq!(relay.line().messages[0]["call"], "c_2");
    drop(first);
    assert!(app.hears(Channel::Mic) && app.hears(Channel::System), "the link that is over takes nothing from the new one");
    app.records(0, 500).await;
    until("its sound", || !relay.line().sound.is_empty()).await;
    // The recording ends, and this record broke too: nobody says so.
    *lock(&app.recording) = None;
    until("the goodbye", || relay.line().closed == Some(1_000)).await;
    assert_eq!(lock(&app.translated).last(), Some(&None));
}

#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn another_language_is_told_to_the_live_engine_only_while_the_call_runs() {
    let relay = Relay::start().await;
    let app = App::new(&relay);
    let calls = Calls::looking_every(app.clone(), tokio::runtime::Handle::current(), quick(), Duration::from_millis(100));
    let (door, _orders) = queue();
    calls.joined(door);
    let mut link = calls.links()(&"c_1".into());
    let mut speaks = |lang: &str| {
        let sides = json!({"me": {"lang": "ar"}, "them": {"lang": lang}});
        let state = json!({"v": 1, "seq": 1, "type": "call.state", "call": "c_1", "at_ms": 500, "data": {"state": "live", "captions": "on", "checks": "on", "sides": sides}});
        link.give(Now { steady_ms: 0, rec_ms: 500 }, &said("call.state", state));
        lock(&app.translated).len()
    };
    assert_eq!((speaks("en"), speaks("en"), speaks("ur"), speaks("ur")), (1, 1, 2, 2));
    calls.end_all();
    // Chosen in the moment in which the call ends: the one after it must not find it.
    assert_eq!(speaks("en"), 3);
    assert_eq!(*lock(&app.translated), [Some("rec-1".to_string()), Some("rec-1".to_string()), None]);
}

/// A sign-out in the middle of a call, or somebody else signs in: the ticket was of the one who is gone.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn a_sign_in_that_is_over_ends_the_second_hearing_of_its_call_for_good() {
    let relay = Relay::start().await;
    let app = App::new(&relay);
    let stage = Stage::new(&app, quick());
    stage.records(0, |_| {});
    until("the checks", || stage.window.state()["checks"] == "on" && relay.line().takes).await;
    app.records(0, 1_000).await;
    until("its sound", || relay.line().sound_to(Side::Them) == 1_000).await;
    stage.calls.end_all();
    assert!(!app.hears(Channel::Mic) && !app.hears(Channel::System), "the recorder gives nothing more");
    app.records(1_000, 2_000).await;
    until("the goodbye", || relay.line().closed == Some(1_000)).await;
    until("the word for it", || stage.window.state()["checks"] == "paused").await;
    // The captions go on, and nobody asks for a ticket again: not this record, and not another one of this recording.
    stage.passes(3_000);
    stage.hears(1_000, 2_000, "The price is 2,000 riyals.");
    until("its line", || stage.window.lines().contains_key("them-1")).await;
    let mut again = stage.calls.links()(&"c_again".into());
    assert!(!again.give(Now { steady_ms: 0, rec_ms: 3_000 }, &state("c_again", "live", "on")));
    a_moment().await;
    let sound = relay.line().sound.iter().map(|one| one.end).max();
    assert_eq!((relay.connections(), lock(&app.asked).len(), sound), (1, 1, Some(1_000)));
    assert_eq!(lock(&app.translated).last(), Some(&None));
    // The next recording is the business of whoever is signed in then.
    *lock(&app.recording) = Some("rec-2".into());
    let _next = stage.calls.links()(&"c_next".into());
    until("its connection", || relay.connections() == 2).await;
}

#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn a_relay_that_does_not_say_that_it_takes_sound_gets_none() {
    let relay = Relay::start().await;
    relay.names_sound.store(false, Ordering::SeqCst);
    let app = App::new(&relay);
    let stage = Stage::new(&app, quick());
    stage.records(0, |_| {});
    until("the first message", || stage.window.state()["checks"] == "on" && !relay.line().messages.is_empty()).await;
    // This stand-in would take it: only the app decides here.
    app.records(0, 1_000).await;
    a_moment().await;
    assert_eq!((relay.line().sound.len(), relay.connections()), (0, 1), "not one piece");
}

/// The record breaks with every line, until it does not begin again.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn after_the_last_break_of_the_record_no_sound_leaves() {
    struct Breaks(Box<dyn Link>);
    impl Link for Breaks {
        fn give(&mut self, now: Now, out: &Out) -> bool {
            assert!(!matches!(out, Out::Send(message) if message.kind == "line.final"), "a fault on purpose");
            self.0.give(now, out)
        }
        fn whole(&mut self, parts: Vec<Told1>) {
            self.0.whole(parts);
        }
    }
    let relay = Relay::start().await;
    let app = App::new(&relay);
    let stage = Stage::with(&app, quick(), |links| {
        Arc::new(move |call: &Arc<str>| -> Box<dyn Link> { Box::new(Breaks(links(call))) })
    });
    stage.records(0, |_| {});
    for n in 0..4 {
        until("a record with sound", || relay.connections() == n + 1 && relay.line().takes).await;
        app.records(n as u64 * 1_000, n as u64 * 1_000 + 500).await;
        stage.passes(1_000);
        stage.hears(n as u64 * 1_000, n as u64 * 1_000 + 900, "The price is 2,000 riyals.");
        until("the end of its connection", || lock(&relay.lines)[n].closed == Some(1_000)).await;
    }
    until("the truth in the window", || stage.window.state()["captions"] == "off").await;
    app.records(4_000, 5_000).await;
    a_moment().await;
    assert!(lock(&relay.lines).iter().skip(4).all(|line| line.sound.is_empty()), "nobody could use what comes back");
    assert!(lock(&relay.lines).iter().flat_map(|line| &line.sound).all(|one| one.start < 4_000));
}

#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn an_app_that_quits_in_the_middle_of_a_call_says_goodbye() {
    let relay = Relay::start().await;
    let app = App::new(&relay);
    let stage = Stage::new(&app, quick());
    let started = Instant::now();
    stage.calls.goodbye(Duration::from_secs(20));
    assert!(started.elapsed() < Duration::from_secs(5), "nothing to wait for without a call");
    stage.records(0, |_| {});
    until("the checks", || stage.window.state()["checks"] == "on" && relay.line().takes).await;
    app.records(0, 500).await;
    let calls = stage.calls.clone();
    let took = tokio::task::spawn_blocking(move || {
        let started = Instant::now();
        calls.goodbye(Duration::from_secs(20));
        started.elapsed()
    });
    assert!(took.await.unwrap() < Duration::from_secs(5));
    assert_eq!(relay.line().closed, Some(1_000), "the relay heard it before the app was gone");
    assert!(!app.hears(Channel::Mic) && !app.hears(Channel::System));
}

/// A web page follows the call: it gets the whole call first, and then every message by its number.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn a_web_page_that_follows_gets_the_call_so_far_and_every_message_after_it() {
    let relay = Relay::start().await;
    let app = App::new(&relay);
    let stage = Stage::new(&app, quick());
    stage.records(0, |_| {});
    until("the checks", || stage.window.state()["checks"] == "on" && relay.line().takes).await;
    app.records(0, 1_000).await;
    stage.passes(1_000);
    stage.hears(0, 900, "The price is 2,000 riyals.");
    until("its line", || relay.line().of("line.final").len() == 1).await;
    assert!(relay.line().of("call.snapshot").is_empty(), "nobody has asked for it");
    let call = relay.line().messages[0]["call"].clone();
    let viewers = |count: u32, whole: bool| json!({"type": "viewers", "call": call, "count": count, "whole": whole});
    relay.says(viewers(1, true));
    until("the call so far", || !relay.line().of("call.snapshot").is_empty()).await;
    let so_far = relay.line().of("call.snapshot").remove(0);
    assert_eq!((&so_far["data"]["lines"][0]["id"], &so_far["data"]["part"]), (&json!("them-1"), &json!(1)));
    // The call goes on, with its sound, and no number is missing behind the one the page has.
    stage.passes(1_000);
    app.records(1_000, 2_000).await;
    stage.hears(1_000, 1_900, "The price is 3,000 riyals.");
    until("the next line and its sound", || relay.line().of("line.final").len() == 2 && relay.line().sound_to(Side::Them) == 2_000).await;
    let line = relay.line();
    let place = line.messages.iter().position(|message| message["type"] == "call.snapshot").unwrap();
    let numbers: Vec<u64> = line.messages[place..].iter().filter(|message| message["type"] != "job").filter_map(|message| message["seq"].as_u64()).collect();
    assert!(numbers.len() > 1 && numbers.windows(2).all(|two| two[1] == two[0] + 1), "{numbers:?}");
    // The page is gone. When one comes later it gets the call of that moment.
    relay.says(viewers(0, false));
    relay.says(viewers(2, true));
    until("the call of that moment", || relay.line().of("call.snapshot").iter().any(|part| part["data"]["lines"].as_array().is_some_and(|lines| lines.len() == 2))).await;
    assert_eq!(relay.connections(), 1);
}

/// Mute and pause belong to the recording: a second link for it, after a fault in its record, opens neither.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn a_second_link_for_the_same_recording_keeps_a_muted_side_and_a_pause() {
    let relay = Relay::start().await;
    let app = App::new(&relay);
    let calls = Calls::looking_every(app.clone(), tokio::runtime::Handle::current(), quick(), Duration::from_millis(100));
    let (door, _orders) = queue();
    calls.joined(door);
    let links = calls.links();
    let give = |link: &mut Box<dyn Link>, call: &str, moment: &str| link.give(Now { steady_ms: 0, rec_ms: 500 }, &state(call, moment, "on"));
    // Muted before there is any link.
    assert!(calls.mute(Channel::Mic, true));
    assert_eq!((calls.muted(), *lock(&app.quiet)), ([true, false], [true, false]), "the live captions do not get it either");
    let mut first = links(&"c_1".into());
    assert_eq!((app.hears(Channel::Mic), app.hears(Channel::System)), (false, true));
    until("the first", || give(&mut first, "c_1", "live") && !relay.line().messages.is_empty()).await;
    let mut second = links(&"c_2".into());
    assert_eq!((app.hears(Channel::Mic), app.hears(Channel::System)), (false, true), "still muted");
    until("the second", || relay.connections() == 2 && give(&mut second, "c_2", "live") && !relay.line().messages.is_empty()).await;
    app.records(0, 1_000).await;
    until("the other side", || relay.line().sound_to(Side::Them) == 1_000).await;
    assert!(lock(&relay.lines).iter().flat_map(|line| &line.sound).all(|one| one.side == Side::Them), "nothing of the muted side ever left");
    // Unmuted between two links, it is open in the next one.
    calls.mute(Channel::Mic, false);
    assert!(app.hears(Channel::Mic));
    calls.mute(Channel::System, true);
    assert_eq!((calls.muted(), *lock(&app.quiet)), ([false, true], [false, true]));
    // The next link comes while the recording is paused: no sound goes, though pieces lie there.
    let mut third = links(&"c_3".into());
    assert_eq!((app.hears(Channel::Mic), app.hears(Channel::System)), (true, false));
    until("the third", || relay.connections() == 3 && give(&mut third, "c_3", "paused") && !relay.line().messages.is_empty()).await;
    app.records(1_000, 2_000).await;
    a_moment().await;
    assert_eq!((relay.line().sound.len(), relay.line().unasked), (0, 0), "a pause stays a pause");
    // Another recording starts with both sides.
    *lock(&app.recording) = Some("rec-2".into());
    let _fourth = links(&"c_4".into());
    assert_eq!((app.hears(Channel::Mic), app.hears(Channel::System)), (true, true));
    assert_eq!(calls.muted(), [false, false]);
    // Without a recording there is nothing to mute, and whoever pressed hears that.
    *lock(&app.recording) = None;
    assert!(!calls.mute(Channel::Mic, true) && calls.muted() == [false, false]);
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn without_a_record_nothing_is_asked_and_nothing_connects() {
    let relay = Relay::start().await;
    let app = App::new(&relay);
    let stage = Stage::new(&app, quick());
    app.records(0, 2_000).await;
    a_moment().await;
    assert_eq!((app.touched.load(Ordering::SeqCst), lock(&app.asked).len(), relay.connections(), relay.refused.load(Ordering::SeqCst)), (0, 0, 0, 0));
    drop(stage);
}

// ---- the way alone, without a connection

fn state(call: &str, moment: &str, checks: &str) -> Out {
    said("call.state", json!({"v": 1, "seq": 1, "type": "call.state", "call": call, "at_ms": 500, "data": {"state": moment, "captions": "on", "checks": checks}}))
}

fn said(kind: &'static str, message: Value) -> Out {
    Out::Send(Told1 { seq: 1, kind, json: message.to_string().into() })
}

fn way() -> (Way, door::Orders) {
    let (door, orders) = queue();
    (Way::new("c_1".into(), door), orders)
}

fn at(rec_ms: u64) -> Now {
    Now { steady_ms: 7, rec_ms }
}

/// What the record was told since the last look.
fn told(orders: &door::Orders) -> Vec<Value> {
    let next = || match orders.next(Some(Duration::from_millis(1))) {
        door::Next::Order(Order::Relay { call, says }) => {
            assert_eq!(&*call, "c_1");
            Some(match says {
                FromRelay::Is(There::On) => json!("on"),
                FromRelay::Is(There::Away) => json!("away"),
                FromRelay::Is(There::New) => json!("new"),
                FromRelay::Is(There::UsedUp) => json!("used_up"),
                FromRelay::Is(There::Language) => json!("language"),
                FromRelay::Is(There::LanguageUnknown) => json!("language_unknown"),
                FromRelay::Result(text) => serde_json::from_str(&text).unwrap(),
                FromRelay::Whole => json!("whole"),
            })
        }
        _ => None,
    };
    std::iter::from_fn(next).collect()
}

fn taken(way: &Way) -> Vec<Value> {
    std::iter::from_fn(|| way.take()).map(|text| serde_json::from_str(&text).unwrap()).collect()
}

const READY: &str = r#"{"type":"ready","call":"c_1","resumed":false,"rights":["ear2"],"sound":true}"#;
/// What the record hears as a relay is ready. Every `ready` also says that sentences can be written and pictures looked at,
/// unless it says that nobody can, and what the checks have of the file: here none was picked.
fn told_ready(how: &str) -> Vec<Value> {
    let on = |what: &str| json!({"in": what, "data": {"state": "on"}});
    vec![json!(how), on("sentences"), on("looks"), json!({"in": "pack", "data": {"state": "none"}})]
}

/// What the way itself says to the relay has a place in the recording, which a sleep does not move.
#[test]
fn after_a_sleep_the_names_and_the_ticket_stand_where_the_recording_is() {
    /// The computer's clocks: seconds awake, and seconds asleep.
    #[derive(Clone, Default)]
    struct Hand(Arc<Mutex<(u64, u64)>>);
    impl SleepClock for Hand {
        fn read(&self) -> Reading {
            let (awake, asleep) = *lock(&self.0);
            Reading { awake_ns: awake * 1_000_000_000, asleep_ns: asleep * 1_000_000_000 }
        }
    }
    let (clocks, (way, _orders)) = (Hand::default(), way());
    let way = way.with_sleep_clock(Box::new(clocks.clone()));
    way.ready(READY);
    way.give(at(10_000), &state("c_1", "live", "on"));
    *lock(&clocks.0) = (2, 60);
    way.names(vec![Name { id: "n1".into(), kind: None, forms: vec!["Rafid".into()] }]);
    way.ticket("t2");
    let said: Vec<Value> = taken(&way).iter().skip(1).map(|text| json!([text["type"], text["at_ms"]])).collect();
    assert_eq!(said, [json!(["names", 12_000]), json!(["ticket", 12_000])]);
}

#[test]
fn the_first_thing_a_relay_hears_is_that_the_call_is_recorded() {
    let (way, orders) = way();
    let translate = Out::Do(serde_json::from_value::<Job>(json!({"do": "translate", "data": {"line_id": "them-1", "text": "Yes.", "from": "en", "to": "ar", "keep": []}})).unwrap());
    assert!(!way.give(at(0), &state("c_1", "live", "on")) && !way.give(at(0), &translate));
    assert_eq!((way.sound(), way.next()), (Sound::Waits, Next::Nothing), "the sound waits for the relay, the messages do not");
    way.ready(READY);
    assert_eq!(told(&orders), told_ready("new"));
    // The record has not heard of it yet, and still says so.
    assert!(way.give(at(10), &said("line.words", json!({"call": "c_1"}))) && way.give(at(10), &state("c_1", "live", "paused")) && way.give(at(10), &translate));
    assert_eq!((way.next(), way.sound()), (Next::Nothing, Sound::Waits));
    way.give(at(20), &state("c_1", "live", "on"));
    way.give(at(30), &translate);
    assert_eq!((way.next(), way.sound()), (Next::Text, Sound::Waits), "no sound before the state is on its way");
    let texts = taken(&way);
    assert_eq!(texts[1], json!({"type": "job", "call": "c_1", "at_ms": 30, "do": "translate", "data": {"line_id": "them-1", "text": "Yes.", "from": "en", "to": "ar", "keep": []}}));
    assert_eq!((texts[0]["type"].as_str(), texts.len(), way.sound()), (Some("call.state"), 2, Sound::Goes));
    // Lost and found again: the relay still knows the call.
    way.give(at(40), &translate);
    way.lost();
    assert_eq!((told(&orders), way.next(), way.sound()), (vec![json!("away")], Next::Nothing, Sound::Waits));
    way.ready(&READY.replace("false", "true"));
    assert_eq!(told(&orders), told_ready("on"));
    let counts = way.counts();
    assert_eq!((counts.sent, counts.dropped), (2, 4), "what could not go is counted: {counts:?}");
}

#[test]
fn a_relay_that_comes_back_hears_that_the_checks_were_switched_off() {
    let (way, _orders) = way();
    way.ready(READY);
    way.give(at(0), &state("c_1", "live", "on"));
    taken(&way);
    way.lost();
    assert!(!way.give(at(10), &state("c_1", "live", "off")));
    assert_eq!(way.sound(), Sound::Unwanted, "at once, without a relay too");
    way.ready(READY);
    assert_eq!(taken(&way)[0]["data"]["checks"], "off");
    assert_eq!(way.sound(), Sound::Unwanted);
    way.give(at(20), &state("c_1", "live", "on"));
    assert_eq!((taken(&way).len(), way.sound()), (1, Sound::Goes));
}

#[test]
fn sound_goes_only_while_the_call_is_recorded_and_the_relay_takes_it() {
    let (way, _orders) = way();
    way.ready(READY);
    way.give(at(0), &state("c_1", "live", "on"));
    taken(&way);
    for moment in ["paused", "after", "ended"] {
        way.give(at(10), &state("c_1", moment, "on"));
        assert_eq!(way.next(), Next::AfterSound, "{moment}: what was recorded before goes first");
        assert_eq!(way.sound(), if moment == "ended" { Sound::Unwanted } else { Sound::Goes });
        taken(&way);
        assert_eq!(way.sound(), if moment == "ended" { Sound::Unwanted } else { Sound::Waits }, "{moment}");
        assert_eq!(way.is_over(), moment == "ended");
        way.give(at(10), &state("c_1", "live", "on"));
        assert_eq!((way.next(), taken(&way).len(), way.sound()), (Next::Text, 1, Sound::Goes));
    }
    way.heard(r#"{"type":"ticket","call":"c_1","rights":["checks"],"sound":false}"#);
    assert_eq!(way.sound(), Sound::Unwanted, "a right that is gone");
    way.heard(r#"{"type":"ticket","call":"c_1","rights":["ear2"],"sound":true}"#);
    assert_eq!(way.sound(), Sound::Goes);
    // A relay that says nothing about it takes none.
    way.heard(r#"{"type":"ticket","call":"c_1","rights":["ear2"]}"#);
    assert_eq!(way.sound(), Sound::Unwanted);
    way.lost();
    way.ready(r#"{"type":"ready","call":"c_1","resumed":true,"rights":["ear2"]}"#);
    way.give(at(20), &state("c_1", "live", "on"));
    taken(&way);
    assert_eq!(way.sound(), Sound::Unwanted);
}

/// Checks that are off, or no captions: the relay hears that, and nothing else of the call.
#[test]
fn while_nobody_wants_it_checked_only_the_state_of_the_call_goes() {
    let line = said("line.final", json!({"type": "line.final", "call": "c_1"}));
    let job = Out::Do(serde_json::from_value::<Job>(json!({"do": "translate", "data": {"line_id": "them-1", "text": "Yes.", "from": "en", "to": "ar", "keep": []}})).unwrap());
    let mut no_captions = state("c_1", "live", "on");
    if let Out::Send(message) = &mut no_captions {
        message.json = message.json.replace(r#""captions":"on""#, r#""captions":"off""#).into();
    }
    for off in [state("c_1", "live", "off"), no_captions] {
        let (way, _orders) = way();
        let kinds = || taken(&way).iter().map(|text| text["type"].as_str().unwrap().to_string()).collect::<Vec<_>>();
        way.names(vec![Name { id: "n1".into(), kind: None, forms: vec!["Rafid".into()] }]);
        way.ready(READY);
        // From the start.
        way.give(at(0), &off);
        way.give(at(1), &line);
        way.give(at(1), &job);
        assert_eq!(kinds(), ["call.state"]);
        // Switched on: the names come too. Switched off again: what still waited of the call does not go, a ticket does.
        way.give(at(2), &state("c_1", "live", "on"));
        way.give(at(3), &line);
        assert_eq!(kinds(), ["call.state", "names", "line.final"]);
        way.give(at(4), &line);
        way.give(at(4), &job);
        way.ticket("t2");
        way.give(at(5), &off);
        way.give(at(6), &line);
        assert_eq!(kinds(), ["ticket", "call.state"]);
    }
}

#[test]
fn what_the_relay_says_reaches_the_record_as_it_reads_it() {
    let (way, orders) = way();
    way.ready(READY);
    told(&orders);
    let heard = |message: Value| {
        way.heard(&message.to_string());
        told(&orders)
    };
    let result = |of: &str, data: Value| json!({"type": "result", "call": "c_1", "line_id": "them-2", "text": "It is 15.", "of": of, "data": data});
    assert_eq!(heard(result("ear2", json!({"ears": 2, "facts": []}))), [json!({"in": "settled", "data": {"line_id": "them-2", "made_from": "It is 15.", "ears": 2, "facts": []}})]);
    let news = json!({"line_id": "them-2", "made_from": "It is 15.", "round": 1, "by": "listen_again", "fact": {}});
    assert_eq!(heard(result("fact", news.clone())), [json!({"in": "fact", "data": news})]);
    // Nothing comes for these: nobody waits any longer.
    for why in ["busy", "no_ear", "gap", "too_old"] {
        assert_eq!(heard(result("ear2", json!({"no_clip": why}))), [json!({"in": "not_heard_again", "data": {"line_id": "them-2", "why": why}})]);
    }
    let not_here = |job: &str| json!({"type": "not_here", "call": "c_1", "do": job, "line_id": "them-2", "fact_id": "them-2/f1", "round": 2});
    assert_eq!(heard(not_here("second_ear")), [json!({"in": "not_heard_again", "data": {"line_id": "them-2", "why": "not_here"}})]);
    assert_eq!(heard(not_here("listen_again")), [json!({"in": "not_heard_again", "data": {"line_id": "them-2", "fact_id": "them-2/f1", "round": 2, "why": "not_here"}})]);
    assert_eq!(heard(not_here("translate")), [json!({"in": "not_translated", "data": {"line_id": "them-2"}})]);
    assert_eq!(heard(not_here("stop_listening")), [] as [Value; 0]);
    let checks = |state: &str, code: &str| json!({"type": "checks", "call": "c_1", "state": state, "code": code, "message": "…"});
    assert_eq!((heard(checks("paused", "too_much_sound")), heard(checks("on", "resumed"))), (vec![json!("away")], vec![json!("on")]));
    // For another record, about another line, of an unknown kind, or not to be read: nothing.
    let mut other = result("ear2", json!({"ears": 2, "facts": []}));
    other["call"] = json!("c_2");
    let mixed = result("fact", json!({"line_id": "them-3", "made_from": "It is 15."}));
    for message in [other, mixed, result("weather", json!({})), json!({"type": "result", "call": "c_1"}), json!({"type": "error", "call": "c_1", "code": "bad_message"}), json!({"type": "later"})] {
        assert_eq!(heard(message.clone()), [] as [Value; 0], "{message}");
    }
    way.heard("no JSON");
    way.heard(&format!(r#"{{"type":"result","call":"c_1","line_id":"them-2","text":"{}","of":"ear2","data":{{}}}}"#, "x".repeat(70_000)));
    assert_eq!(told(&orders), [] as [Value; 0]);
    let counts = way.counts();
    assert_eq!((counts.results, counts.unread), (2, 7), "{counts:?}");
    assert_eq!((counts.unheard, counts.untranslated, counts.undone), (6, 1, 1), "{counts:?}");
}

#[test]
fn a_slow_relay_loses_the_moving_words_first_and_never_the_state() {
    let (way, _orders) = way();
    way.ready(READY);
    way.give(at(0), &state("c_1", "live", "on"));
    let words = said("line.words", json!({"type": "line.words", "call": "c_1"}));
    let last = said("line.final", json!({"type": "line.final", "call": "c_1"}));
    (0..100).for_each(|_| assert!(way.give(at(1), &words), "never waits, never says that the relay is gone"));
    (0..400).for_each(|_| assert!(way.give(at(1), &last)));
    way.give(at(2), &state("c_1", "paused", "on"));
    way.give(at(2), &said("line.final", json!({"type": "line.final", "call": "c_1", "data": "x".repeat(70_000)})));
    let texts = taken(&way);
    let count = |kind: &str| texts.iter().filter(|text| text["type"] == kind).count();
    assert_eq!((count("line.words"), count("line.final"), count("call.state")), (15, 240, 2));
    assert_eq!(texts.last().unwrap()["data"]["state"], "paused");
    assert_eq!(way.counts().dropped, 85 + 160 + 1);
    // What waited for too long is of no use to anybody.
    way.give(at(3), &last);
    way.give(at(3), &state("c_1", "live", "on"));
    way.give(at(3), &last);
    std::thread::sleep(Duration::from_millis(5_050));
    assert_eq!(way.next(), Next::Text);
    let texts = taken(&way);
    assert_eq!(texts[0]["type"], "call.state");
}

#[test]
fn names_and_tickets_carry_the_place_of_the_recording() {
    let (way, _orders) = way();
    let name = |id: &str| Name { id: id.into(), kind: None, forms: vec!["Rafid".into()] };
    way.names(vec![name("n1")]);
    way.ticket("t0");
    assert_eq!(way.next(), Next::Nothing, "not without a relay");
    way.ready(READY);
    way.give(at(60_000), &state("c_1", "live", "on"));
    std::thread::sleep(Duration::from_millis(30));
    way.ticket("t2");
    way.names(vec![name("n2")]);
    let texts = taken(&way);
    let kinds: Vec<&str> = texts.iter().map(|text| text["type"].as_str().unwrap()).collect();
    assert_eq!(kinds, ["call.state", "names", "ticket", "names"], "the state first, the names behind it");
    assert_eq!((&texts[1]["data"]["names"][0]["id"], &texts[2]["data"]["token"], &texts[3]["data"]["names"][0]["id"]), (&json!("n1"), &json!("t2"), &json!("n2")));
    for text in &texts[1..] {
        let at_ms = text["at_ms"].as_u64().unwrap();
        assert!((60_000..61_000).contains(&at_ms) && text["call"] == "c_1", "{at_ms}");
    }
    assert!(texts[2]["at_ms"].as_u64().unwrap() >= 60_030, "the recording goes on between two messages");
    way.give(at(70_000), &state("c_1", "paused", "on"));
    taken(&way);
    std::thread::sleep(Duration::from_millis(30));
    way.ticket("t3");
    assert_eq!(taken(&way)[0]["at_ms"], 70_000, "and stands still in a pause");
}
