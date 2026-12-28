//! A captioned call as the tests see it: the tickets, a second engine that writes down what it gets, the relay's calls
//! without the relay, the app that records, and the server. All sound and all words here are invented.
#![allow(dead_code, reason = "each test file uses its own part")]

use std::sync::{Arc, Mutex, OnceLock};
use std::time::Duration;

use assist_relay::config::{CallsConfig, RelayConfig, Secret, Shared};
use assist_relay::hearing::ears::{Ask, Ears, Listening};
use assist_relay::hearing::lines::{Answer, Word};
use assist_relay::hearing::ticket::{CALL_AUDIENCE, CallClaims, CallSigner};
use assist_relay::hearing::{Calls, Refused, Wire};
use assist_relay::internal::{InternalApi, SIGNATURE_HEADER, TIMESTAMP_HEADER, verify};
use assist_relay::time::unix_now;
use axum::body::Bytes;
use axum::http::{HeaderMap, Method, StatusCode, Uri};
use futures_util::{SinkExt, StreamExt, stream};
use madad_record::input::Input;
use madad_record::way::{Says as FromRelay, Way};
use madad_sound::frame::write;
use madad_sound::{Encoder, Format, Packet, Side};
use serde_json::{Value, json};
use tokio::io::{AsyncRead, AsyncWrite, DuplexStream};
use tokio::time::{Instant, sleep, timeout_at};
use tokio_tungstenite::WebSocketStream;
use tokio_tungstenite::tungstenite::Message;
use tokio_tungstenite::tungstenite::protocol::Role;

use crate::common::SECRET;

pub const PAUSED: &str = "Checks are paused. Captions continue.";
pub const ALL: [&str; 7] = [
    "ear2",
    "again",
    "checks",
    "sentences",
    "web",
    "agreed",
    "translate",
];

// ---- What the server gives out ----

pub fn ticket(user: &str, workspace: &str, call: &str) -> CallClaims {
    let now = unix_now();
    CallClaims {
        iss: "echoledger".into(),
        aud: CALL_AUDIENCE.into(),
        sub: user.into(),
        ws: workspace.into(),
        sid: call.into(),
        dev: format!("device-of-{user}"),
        n: 1,
        rights: Some(ALL.map(str::to_owned).to_vec()),
        iat: now,
        exp: now + 600,
        jti: "t-1".into(),
        role: None,
        cents: Some(50),
        file_id: None,
        file_v: None,
        pack_v: None,
        translator: None,
        quiet: None,
        trial: None,
        langs: None,
    }
}

/// The ticket of the same call with this number.
pub fn number(n: u64, claims: CallClaims) -> CallClaims {
    CallClaims {
        n,
        jti: format!("t-{n}"),
        ..claims
    }
}

pub fn with_rights(rights: Option<&[&str]>) -> CallClaims {
    CallClaims {
        rights: rights.map(|names| names.iter().map(|name| (*name).to_owned()).collect()),
        ..ticket("user-1", "ws-1", "c-1")
    }
}

/// The same ticket without the rights that make a call keep the text of its lines: what it holds is sound and nothing else.
pub fn sound_only(claims: CallClaims) -> CallClaims {
    let rights = claims.rights.map(|mut names| {
        names.retain(|name| !["agreed", "checks"].contains(&name.as_str()));
        names
    });
    CallClaims { rights, ..claims }
}

/// What a short line of a call with the checks counts for, as long as they look back at it: 2,600 bytes there, and 400 for the
/// sentences that may be made from it.
pub const LINE: usize = 3_000;

/// What this [`line`] of such a call counts for in all: an answer to our user may be in it too, and for that its words are kept
/// once more, with its id and its language.
pub fn kept(id: &str) -> usize {
    LINE + 400 + 3 * (words(id).len() + id.len() + "en".len())
}

/// The same ticket with a person's file: our user's choice number `file_v`.
pub fn with_file(file_v: u64, claims: CallClaims) -> CallClaims {
    CallClaims {
        file_id: Some(format!("file-{file_v}")),
        file_v: Some(file_v),
        ..claims
    }
}

/// How the recording of this call names itself. The server knows the call as `c-1`, the app its record as `c_1`.
pub fn record(call: &str) -> String {
    format!("c_{}", call.strip_prefix("c-").expect("a call"))
}

/// The server's private key. The relay under test knows only the public half.
pub fn signer() -> CallSigner {
    CallSigner::new("test-key", &[7; 32]).unwrap()
}

pub fn signed(claims: &CallClaims) -> String {
    signer().sign(claims)
}

// ---- Engines that write down what they get ----

#[derive(Debug, Clone, Copy, Default)]
pub enum How {
    #[default]
    Answers,
    /// Answers at once, and after 2 seconds once more.
    Twice,
    /// Fails: no answer.
    Fails,
    /// Never comes back, and keeps the clip.
    Hangs,
    /// Breaks the call.
    Breaks,
}

/// What an engine got: the line with its words and facts to compare with, and the clip's place.
#[derive(Debug, Clone, PartialEq)]
pub struct Got {
    pub side: Side,
    pub line_ms: (u64, u64),
    pub lang: Option<String>,
    pub ear1: Option<String>,
    pub text: String,
    pub words: Vec<Word>,
    pub facts: Vec<Value>,
    pub from_ms: u64,
    pub to_ms: u64,
}

#[derive(Debug, Default)]
pub struct Engine {
    pub how: How,
    pub got: Mutex<Vec<Got>>,
}

impl Engine {
    pub fn got(&self) -> Vec<Got> {
        self.got.lock().unwrap().clone()
    }
}

impl Ears for Engine {
    fn hear(&self, ask: Ask) -> Listening {
        let clip = &ask.clip;
        assert_eq!(
            clip.samples().len() as u64,
            (clip.to_ms() - clip.from_ms()) * 16
        );
        self.got.lock().unwrap().push(Got {
            side: ask.side,
            line_ms: (ask.start_ms, ask.end_ms),
            lang: ask.lang.clone(),
            ear1: ask.ear1.clone(),
            text: ask.text.clone(),
            words: ask.words.clone(),
            facts: ask
                .facts
                .iter()
                .map(|fact| serde_json::from_str(fact.get()).expect("a fact"))
                .collect(),
            from_ms: clip.from_ms(),
            to_ms: clip.to_ms(),
        });
        let how = self.how;
        // The clip is held for as long as an answer may come.
        Box::pin(stream::unfold((ask, 0), move |(ask, given)| async move {
            match (how, given) {
                (How::Answers | How::Twice, 0) => {}
                (How::Twice, 1) => sleep(SECOND * 2).await,
                (How::Hangs, _) => std::future::pending().await,
                (How::Breaks, _) => panic!("an engine broke"),
                _ => return None,
            }
            let answer = Answer {
                of: "ear2",
                data: json!({"words": format!("{} again", ask.text)}),
                wrote: None,
            };
            Some((answer, (ask, given + 1)))
        }))
    }
}

// ---- The relay's calls, without the relay ----

pub struct Relay {
    pub calls: Arc<Calls>,
    pub config: Arc<Shared<RelayConfig>>,
    pub engine: Arc<Engine>,
}

pub fn relay_with(how: How, change: impl FnOnce(&mut CallsConfig)) -> Relay {
    let mut config = RelayConfig::built_in();
    config.calls.enabled = true;
    config.calls.keys = vec![signer().public()];
    change(&mut config.calls);
    let config = Arc::new(Shared::new(config));
    let engine = Arc::new(Engine {
        how,
        ..Engine::default()
    });
    Relay {
        calls: Calls::new(config.clone(), "echoledger", engine.clone()),
        config,
        engine,
    }
}

pub fn relay() -> Relay {
    relay_with(How::Answers, |_| {})
}

impl Relay {
    /// Connects with this ticket, as the server does: it is checked, then the connection is given to its call.
    pub async fn open(&self, claims: &CallClaims) -> Result<App<DuplexStream>, Refused> {
        let claims = self.calls.admit(&signed(claims))?;
        let (near, far) = tokio::io::duplex(256 * 1024);
        self.calls.connect(claims.clone(), Wire::new(Box::new(far)));
        Ok(App {
            socket: WebSocketStream::from_raw_socket(near, Role::Client, None).await,
            call: record(&claims.sid),
            seq: 0,
            at_ms: 0,
            file: Vec::new(),
        })
    }

    /// Connects, and says that the recording runs with the checks on.
    pub async fn live(&self, claims: &CallClaims) -> App<DuplexStream> {
        let mut app = self.open(claims).await.expect("a place");
        assert_eq!(app.next().await["type"], "ready");
        app.state("live", "on").await;
        assert_eq!(app.has_read().await, Vec::<Value>::new());
        app
    }

    pub fn held(&self) -> usize {
        self.calls.held_bytes()
    }

    /// Waits until the relay holds `bytes` of sound.
    pub async fn holds(&self, bytes: usize, within: Duration) {
        let until = Instant::now() + within;
        while self.held() != bytes {
            assert!(
                Instant::now() < until,
                "{} bytes held, not {bytes}",
                self.held()
            );
            sleep(Duration::from_millis(10)).await;
        }
    }
}

/// Every result of every test goes the way that the apps read it. One that they do not know, or that their record does not take,
/// would never be on a screen, and nobody would see why.
fn the_app_reads(text: &str, message: &Value) {
    let call = message["call"].as_str().expect("the record it is for");
    let mut way = Way::new(call.into(), 0);
    let said = way.heard(text);
    let counts = way.counts();
    let of = &message["of"];
    assert_eq!(
        (counts.results + counts.unheard, counts.unread),
        (1, 0),
        "the apps do not know this result: {of}"
    );
    for word in said {
        // The pretend engine answers with something of its own.
        if of != "ear2"
            && let FromRelay::Result(json) = word
            && let Err(why) = serde_json::from_str::<Input>(&json)
        {
            panic!("the record does not take this result: {of}, {why}");
        }
    }
}

/// The recording app of one call.
pub struct App<S> {
    pub socket: WebSocketStream<S>,
    /// The name of its record.
    pub call: String,
    pub seq: u64,
    /// Where the recording is.
    pub at_ms: u64,
    /// What came about the file, one after the other: the word, and which file. It is kept apart, for it can come between any
    /// two other messages.
    pub file: Vec<String>,
}

impl<S: AsyncRead + AsyncWrite + Unpin> App<S> {
    pub async fn send(&mut self, message: Message) {
        self.socket.send(message).await.expect("sent");
    }

    pub async fn say(&mut self, kind: &str, data: Value) {
        self.seq += 1;
        let message = json!({"v": 1, "seq": self.seq, "type": kind, "call": self.call, "at_ms": self.at_ms, "data": data});
        self.send(Message::Text(message.to_string().into())).await;
    }

    pub async fn state(&mut self, state: &str, checks: &str) {
        self.say(
            "call.state",
            json!({"contract": "1.1.0", "state": state, "captions": "on", "checks": checks}),
        )
        .await;
    }

    /// The line ends, and the app's keeper wants it heard again.
    pub async fn finish(&mut self, id: &str, from_ms: u64, to_ms: u64) {
        self.say("line.final", json!({"line": line(id, from_ms, to_ms)}))
            .await;
        self.job("second_ear", second_ear(id, from_ms, to_ms)).await;
    }

    pub async fn job(&mut self, job: &str, data: Value) {
        let message =
            json!({"type": "job", "call": self.call, "at_ms": self.at_ms, "do": job, "data": data});
        self.send(Message::Text(message.to_string().into())).await;
    }

    pub async fn sound(&mut self, piece: &[u8]) {
        self.send(Message::Binary(piece.to_vec().into())).await;
    }

    /// The pieces of `side` from `from_ms` to `to_ms`, as fast as they go.
    pub async fn sounds(&mut self, side: Side, from_ms: u64, to_ms: u64) {
        for piece in pieces(side, from_ms, to_ms) {
            self.sound(&piece).await;
        }
    }

    /// The next message, or the close of the connection.
    pub async fn next(&mut self) -> Value {
        self.next_until(Instant::now() + Duration::from_secs(300))
            .await
            .expect("a message")
    }

    /// A message of the relay, when it is not about the file.
    fn read(&mut self, text: &str) -> Option<Value> {
        let message: Value = serde_json::from_str(text).expect("JSON");
        if message["type"] == "pack" {
            let word = |field: &str| message[field].as_str().unwrap_or("-");
            self.file
                .push(format!("{} {}", word("state"), word("file_id")));
            return None;
        }
        if message["type"] == "result" {
            the_app_reads(text, &message);
        }
        Some(message)
    }

    pub async fn next_until(&mut self, until: Instant) -> Option<Value> {
        loop {
            match timeout_at(until, self.socket.next()).await.ok()? {
                Some(Ok(Message::Text(text))) => {
                    if let Some(message) = self.read(text.as_str()) {
                        return Some(message);
                    }
                }
                Some(Ok(Message::Close(frame))) => {
                    let (code, reason) = frame.map_or((1005, String::new()), |f| {
                        (f.code.into(), f.reason.to_string())
                    });
                    return Some(json!({"type": "close", "code": code, "reason": reason}));
                }
                Some(Ok(_)) => {}
                Some(Err(_)) | None => return Some(json!({"type": "gone"})),
            }
        }
    }

    /// Waits until the relay has read all that was sent, however busy this machine is, and gives what came meanwhile. The
    /// relay reads one message after the other: when it answers a ping, it is done with all before it, the cut of a line
    /// whose sound is there too.
    pub async fn has_read(&mut self) -> Vec<Value> {
        self.send(Message::Ping(Vec::<u8>::new().into())).await;
        let until = Instant::now() + Duration::from_secs(300);
        let mut seen = Vec::new();
        loop {
            match timeout_at(until, self.socket.next()).await.expect("a pong") {
                Some(Ok(Message::Pong(_))) => return seen,
                Some(Ok(Message::Text(text))) => {
                    seen.extend(self.read(text.as_str()));
                }
                Some(Ok(Message::Ping(_))) => {}
                over => panic!("the connection is over: {over:?}, after {seen:?}"),
            }
        }
    }

    /// All that comes until the connection is over, with its close.
    pub async fn until_close(&mut self) -> Vec<Value> {
        let mut seen = Vec::new();
        loop {
            let message = self.next().await;
            let over = message["type"] == "gone" || message["type"] == "close";
            seen.push(message);
            if over {
                return seen;
            }
        }
    }

    /// Stays connected for a while, and gives what came meanwhile.
    pub async fn stay(&mut self, long: Duration) -> Vec<Value> {
        let until = Instant::now() + long;
        let mut seen = Vec::new();
        while let Some(message) = self.next_until(until).await {
            let over = message["type"] == "gone" || message["type"] == "close";
            seen.push(message);
            if over {
                break;
            }
        }
        seen
    }
}

pub fn line(id: &str, from_ms: u64, to_ms: u64) -> Value {
    let side = id.split('-').next().unwrap();
    json!({"id": id, "side": side, "n": 1, "rev": 5, "state": "held", "start_ms": from_ms, "end_ms": to_ms, "lang": "en",
           "ears": 1, "heard": {"text": words(id)}, "shown": {"text": words(id), "from": "ear1"}, "facts": []})
}

/// The job for a line, as the app's keeper writes it.
pub fn second_ear(id: &str, from_ms: u64, to_ms: u64) -> Value {
    let side = id.split('-').next().unwrap();
    json!({"line_id": id, "side": side, "start_ms": from_ms, "end_ms": to_ms, "lang": "en", "heard": words(id),
           "words": [{"text": "seven", "start_ms": from_ms, "end_ms": to_ms, "conf": 0.71}],
           "facts": [{"id": format!("{id}/f1"), "kind": "money", "value": 7000, "state": "held"}]})
}

pub fn words(id: &str) -> String {
    format!("Invented words of {id}, seven thousand riyals")
}

pub fn result(call: &str, line_id: &str, data: Value) -> Value {
    json!({"type": "result", "call": call, "line_id": line_id, "text": words(line_id), "of": "ear2", "data": data})
}

pub fn heard_again(call: &str, line_id: &str) -> Value {
    result(
        call,
        line_id,
        json!({"words": format!("{} again", words(line_id))}),
    )
}

/// 8 seconds of an invented voice in packets of 20 ms, which then begin again. Packed once, because it takes a while.
pub const VOICE_PACKETS: usize = 400;

pub fn voice() -> &'static [Vec<u8>] {
    static VOICE: OnceLock<Vec<Vec<u8>>> = OnceLock::new();
    VOICE.get_or_init(|| {
        let mut encoder = Encoder::new(Format::Opus).unwrap();
        (0..VOICE_PACKETS)
            .map(|packet| {
                let samples = std::array::from_fn(|n| {
                    let at = (packet * 320 + n) as f32 / 16_000.0;
                    let pitch = 130.0 + 40.0 * (at * 2.0).sin();
                    let voice: f32 = (1..6u8)
                        .map(|k| (at * pitch * f32::from(k) * std::f32::consts::TAU).sin())
                        .sum();
                    (voice * 2_500.0 * (at * 7.0).sin().abs()) as i16
                });
                encoder.encode(&samples).unwrap().as_ref().to_vec()
            })
            .collect()
    })
}

pub fn pieces(side: Side, from_ms: u64, to_ms: u64) -> impl Iterator<Item = Vec<u8>> {
    (from_ms..to_ms).step_by(100).map(move |start_ms| {
        let first = (start_ms / 20) as usize % VOICE_PACKETS;
        let packets = &voice()[first..first + 5];
        let packets: Vec<Packet> = packets
            .iter()
            .map(|bytes| Packet::new(Format::Opus, bytes).unwrap())
            .collect();
        write(side, start_ms, &packets).unwrap().as_ref().to_vec()
    })
}

pub const SECOND: Duration = Duration::from_secs(1);

pub fn paused(call: &str, code: &str) -> Value {
    json!({"type": "checks", "call": call, "state": "paused", "code": code, "message": PAUSED})
}

/// Waits until something has happened, however busy this machine is.
pub async fn until(what: &str, mut happened: impl FnMut() -> bool) {
    let until = Instant::now() + SECOND * 10;
    while !happened() {
        assert!(Instant::now() < until, "not in 10 seconds: {what}");
        sleep(Duration::from_millis(10)).await;
    }
}

// ---- The server ----

/// What the server does with a question.
#[derive(Clone)]
pub enum Says {
    Answer(Value),
    /// It has a fault.
    Fault,
    /// It takes the question and never answers.
    Nothing,
}

/// The server, at one address: what it says next, and what it was asked. Only a signed request is answered.
#[derive(Clone)]
pub struct Server {
    at: (Method, &'static str),
    says: Arc<Mutex<Says>>,
    /// When it was asked, on the test's clock, and what.
    asked: Arc<Mutex<Vec<(Instant, Bytes)>>>,
}

impl Server {
    pub fn at(method: Method, path: &'static str) -> Self {
        Server {
            at: (method, path),
            says: Arc::new(Mutex::new(Says::Fault)),
            asked: Arc::default(),
        }
    }

    pub async fn start(&self) -> Arc<InternalApi> {
        let server = self.clone();
        let app = axum::Router::new().fallback(
            move |method: Method, uri: Uri, headers: HeaderMap, body: Bytes| async move {
                server.answer(&method, uri.path(), &headers, body).await
            },
        );
        let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
        let addr = listener.local_addr().unwrap();
        tokio::spawn(async move { axum::serve(listener, app).await });
        let api = InternalApi::new(&format!("http://{addr}"), vec![Secret::new(SECRET)]);
        Arc::new(api.unwrap())
    }

    async fn answer(
        &self,
        method: &Method,
        path: &str,
        headers: &HeaderMap,
        body: Bytes,
    ) -> (StatusCode, String) {
        let header = |name: &str| {
            let value = headers.get(name).and_then(|value| value.to_str().ok());
            value.unwrap_or_default().to_owned()
        };
        if (method, path) != (&self.at.0, self.at.1) {
            return (StatusCode::NOT_FOUND, String::new());
        }
        let at = header(TIMESTAMP_HEADER).parse().unwrap_or(0);
        let (secret, signature) = (Secret::new(SECRET), header(SIGNATURE_HEADER));
        if !verify(
            &secret,
            at,
            unix_now(),
            method.as_str(),
            path,
            &body,
            &signature,
        ) {
            return (StatusCode::UNAUTHORIZED, String::new());
        }
        self.asked.lock().unwrap().push((Instant::now(), body));
        let says = self.says.lock().unwrap().clone();
        match says {
            Says::Answer(answer) => (StatusCode::OK, answer.to_string()),
            Says::Fault => (StatusCode::BAD_GATEWAY, "seven thousand riyals".to_owned()),
            Says::Nothing => std::future::pending().await,
        }
    }

    pub fn says(&self, says: Says) {
        *self.says.lock().unwrap() = says;
    }

    /// How often it was asked.
    pub fn asked(&self) -> usize {
        self.asked.lock().unwrap().len()
    }

    /// The questions since the last time, as they were sent.
    pub fn questions(&self) -> Vec<Value> {
        let asked = std::mem::take(&mut *self.asked.lock().unwrap());
        asked
            .iter()
            .map(|(_, body)| serde_json::from_slice(body).expect("JSON"))
            .collect()
    }

    /// Waits until it was asked `count` times since [`Server::questions`], however busy this machine is.
    pub async fn is_asked(&self, count: usize) {
        until("the question", || self.asked() >= count).await;
    }

    /// Lets `long` go by, and then a second at a time, until the relay asks once more. Gives how long after its last question
    /// that is. The relay asks again only when it is done with the answer before, and waits from then on: however long a busy
    /// machine takes for that, two questions are never closer to each other than the relay has to wait.
    pub async fn asks_again(&self, long: Duration) -> Duration {
        let before = self.asked();
        self.after(long).await;
        let until = std::time::Instant::now() + SECOND * 20;
        while self.asked() == before {
            assert!(std::time::Instant::now() < until, "it does not ask again");
            self.after(SECOND).await;
        }
        let asked = self.asked.lock().unwrap();
        assert_eq!(asked.len(), before + 1, "one question");
        asked[before].0 - asked[before - 1].0
    }

    /// Lets `long` go by on the test's clock, and gives a request that starts then the time it really needs.
    pub async fn after(&self, long: Duration) {
        tokio::time::pause();
        tokio::time::advance(long).await;
        tokio::time::resume();
        sleep(Duration::from_millis(300)).await;
    }
}
