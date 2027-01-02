//! HTTP: `GET /healthz`, and `GET /v1/assist`, the WebSocket (contract 1.9.0-f). The session is the token's `sid`.
//! With `Authorization: Bearer <token>` the token is checked before the upgrade, so a refused app gets an HTTP answer
//! and no socket. Apps that cannot set headers send `{"type": "auth", "token": …}` as the first message instead,
//! within 5 seconds; until then nothing else is read. A companion token (`role: "companion"`, V23-33) connects the
//! person's phone to their running session, read-only, on the same address.
//!
//! `GET /v1/call` takes the sound of a captioned call (src/hearing). It is there only while the server's switch is on.
//! `POST /v1/madad/try` is for the server alone (src/checks/try_it.rs), and there while calls are.

use std::io;
use std::net::SocketAddr;
use std::pin::Pin;
use std::sync::Arc;
use std::sync::atomic::{AtomicBool, AtomicU64, AtomicUsize, Ordering};
use std::task::{Context, Poll};
use std::time::Duration;

use axum::Router;
use axum::body::{Body, to_bytes};
use axum::extract::ws::rejection::WebSocketUpgradeRejection;
use axum::extract::ws::{CloseFrame, Message, WebSocket, WebSocketUpgrade};
use axum::extract::connect_info::{ConnectInfo, Connected};
use axum::extract::{Request, State};
use axum::http::{HeaderMap, HeaderName, HeaderValue, Method, StatusCode, header};
use axum::response::{IntoResponse, Response};
use axum::routing::{any, get, post};
use axum::serve::{IncomingStream, Listener};
use futures_util::stream::{SplitSink, SplitStream};
use futures_util::task::AtomicWaker;
use futures_util::{SinkExt, StreamExt};
use serde::Serialize;
use tokio::io::{AsyncRead, AsyncWrite, ReadBuf};
use tokio::net::{TcpListener, TcpStream};
use tokio::sync::mpsc;
use tokio::time::{Instant, timeout};

use crate::auth::{AuthError, Claims, MAX_TOKEN_BYTES, TokenVerifier};
use crate::checks::try_it::{self, NoTry};
use crate::config::{Limits, RelayConfig, Shared};
use crate::hearing::{self, Calls, Refused};
use crate::internal::{SIGNATURE_HEADER, TIMESTAMP_HEADER, is_recent};
use crate::protocol::{AuthMessage, ClientEnvelope, ClientMessage, ErrorMessage, ServerEnvelope, ServerMessage};
use crate::registry::Registry;
use crate::session::{Inbound, Outbound, close};
use crate::telemetry::{SessionEvent, TelemetrySink};
use crate::time::unix_now;

/// Messages waiting for the socket writer; a client that falls this far behind is dropped.
const OUT_CAPACITY: usize = 512;
const IN_CAPACITY: usize = 256;
/// How long an app without the header has to send its `auth` message.
const AUTH_WAIT: Duration = Duration::from_secs(5);
/// How long the server has to send the body of a request.
const BODY_WAIT: Duration = Duration::from_secs(5);
/// Once a connection stops reading, what is still queued for it (its close frame first of all) gets this long to go
/// out. Then the socket is dropped, so a peer that stopped reading can't hold it open.
const FLUSH_GRACE: Duration = Duration::from_secs(2);
/// Every ping carries the count of message bytes sent before it, and one goes out after each `ACK_EVERY` bytes as well
/// as on the ping timer. A peer that reads answers with the same count (every WebSocket client echoes a ping's payload
/// once it reads it), so the writer knows how much it has read. While more than `MAX_UNREAD` bytes are unanswered the
/// writer takes nothing more from the queue: a peer that stopped reading then fills it and is let go as too slow,
/// however much the system's socket buffers take in (a Linux server's grow to megabytes, more than a whole answer).
const ACK_EVERY: u64 = 64 * 1024;
const MAX_UNREAD: u64 = 256 * 1024;

#[derive(Debug, Clone)]
pub struct AppState {
    pub registry: Arc<Registry>,
    pub verifier: Arc<TokenVerifier>,
    pub config: Arc<Shared<RelayConfig>>,
    pub telemetry: Arc<dyn TelemetrySink>,
    /// Open WebSockets, for `limits.max_connections`.
    pub connections: Arc<AtomicUsize>,
    /// Open WebSockets still waiting for their `auth` message, for `limits.max_awaiting_auth`.
    pub awaiting_auth: Arc<AtomicUsize>,
    /// The captioned calls that run here, with connections of their own beside `connections`.
    pub calls: Arc<Calls>,
}

/// One open WebSocket, counted until it is dropped.
struct Slot(Arc<AtomicUsize>);

impl Slot {
    fn take(counter: &Arc<AtomicUsize>, max: usize) -> Option<Slot> {
        if counter.fetch_add(1, Ordering::AcqRel) >= max {
            counter.fetch_sub(1, Ordering::AcqRel);
            return None;
        }
        Some(Slot(counter.clone()))
    }
}

impl Drop for Slot {
    fn drop(&mut self) {
        self.0.fetch_sub(1, Ordering::AcqRel);
    }
}

pub fn router(state: AppState) -> Router {
    Router::new()
        .route("/healthz", get(health))
        .route("/v1/assist", get(connect))
        .route("/v1/call", any(connect_call))
        .route("/v1/call/view", any(view_call))
        .route(try_it::PATH, post(try_sentence))
        .fallback(not_found)
        .with_state(state)
}

/// The Live Assist contract revision this relay serves (docs/API_ASSIST.md), as `/healthz` names it.
pub const CONTRACT: &str = "1.10.5";
/// What `/healthz` says this relay can take, for the server before it mints a token for it: `companion`, a phone's
/// token (its own audience since 1.10.5). An older relay names none, and the server mints no phone token for it.
pub const HEALTH_FEATURES: [&str; 1] = ["companion"];
/// The same while the relay takes captioned calls (`calls.enabled`) and knows a key to check their tickets with: the
/// server gives out tickets only then.
pub const HEALTH_FEATURES_WITH_CALLS: [&str; 2] = ["companion", "call"];
/// Named as well by a relay that is built for the owner's trial ([`crate::IS_TRIAL`]): only a server of the trial sends anybody to it.
pub const HEALTH_TRIAL: &str = "trial";

#[derive(Serialize)]
struct Health {
    status: &'static str,
    version: &'static str,
    contract: &'static str,
    features: Vec<&'static str>,
}

fn features(takes_calls: bool, is_trial: bool) -> Vec<&'static str> {
    let named: &[&str] = if takes_calls { &HEALTH_FEATURES_WITH_CALLS } else { &HEALTH_FEATURES };
    named.iter().copied().chain(is_trial.then_some(HEALTH_TRIAL)).collect()
}

async fn health(State(state): State<AppState>) -> Response {
    let features = features(state.calls.ready(), crate::IS_TRIAL);
    json(StatusCode::OK, &Health { status: "ok", version: env!("CARGO_PKG_VERSION"), contract: CONTRACT, features })
}

#[derive(Serialize)]
struct HttpError<'a> {
    message: &'a str,
    code: &'a str,
}

fn json<T: Serialize>(status: StatusCode, body: &T) -> Response {
    let body = serde_json::to_string(body).unwrap_or_default();
    (status, [(header::CONTENT_TYPE, "application/json"), (header::CACHE_CONTROL, "no-store")], body).into_response()
}

fn http_error(status: StatusCode, code: &str, message: &str) -> Response {
    json(status, &HttpError { message, code })
}

async fn not_found() -> Response {
    http_error(StatusCode::NOT_FOUND, "not_found", "Not found.")
}

/// The token in `Authorization: Bearer …`: `None` without the header (the app sends it as its first message).
fn bearer(headers: &HeaderMap) -> Option<&str> {
    let value = headers.get(header::AUTHORIZATION)?;
    Some(value.to_str().ok().and_then(|value| value.strip_prefix("Bearer ")).map_or("", str::trim))
}

/// Checks a token, and that its session is not someone else's. A companion token's session must be running here, the
/// same person's in the same workspace; it never counts against the session's own tokens (it has its own `iat`).
fn admit(state: &AppState, token: &str) -> Result<Claims, AuthError> {
    let claims = state.verifier.verify(token, unix_now())?;
    if claims.is_companion() {
        state.registry.companion_target(&claims)?;
        return Ok(claims);
    }
    if state.registry.owner(&claims.sid).is_some_and(|owner| owner != claims.sub) {
        return Err(AuthError::WrongSession);
    }
    if !state.registry.accepts(&claims.sid, claims.iat) {
        return Err(AuthError::Superseded);
    }
    Ok(claims)
}

async fn connect(
    State(state): State<AppState>,
    headers: HeaderMap,
    upgrade: Result<WebSocketUpgrade, WebSocketUpgradeRejection>,
) -> Response {
    let claims = match bearer(&headers) {
        Some(token) => match admit(&state, token) {
            Ok(claims) => Some(claims),
            Err(error) => return reject(&state, error),
        },
        None => None,
    };
    let Ok(upgrade) = upgrade else {
        return http_error(StatusCode::BAD_REQUEST, "websocket_required", "Connect with a WebSocket.");
    };
    let limits = state.config.get().limits.clone();
    let Some(slot) = Slot::take(&state.connections, limits.max_connections) else {
        state.telemetry.event(&SessionEvent::Refused { reason: "relay_busy" });
        return busy();
    };
    // Without the header the socket waits up to AUTH_WAIT for its `auth` message. Those sockets have their own, smaller
    // cap as well, so sockets that never sign in can't take the places signed-in apps need.
    let awaiting = match claims {
        Some(_) => None,
        None => match Slot::take(&state.awaiting_auth, limits.max_awaiting_auth) {
            Some(awaiting) => Some(awaiting),
            None => {
                state.telemetry.event(&SessionEvent::Refused { reason: "awaiting_auth_full" });
                return busy();
            }
        },
    };
    upgrade
        .max_message_size(limits.max_message_bytes)
        .max_frame_size(limits.max_message_bytes)
        .on_upgrade(move |socket| async move {
            run_socket(socket, state, claims, awaiting).await;
            drop(slot);
        })
}

/// The recording app of a captioned call. Its ticket comes in the header and is checked before anything else is: without
/// a good one there is no socket.
async fn connect_call(State(state): State<AppState>, request: Request) -> Response {
    if !state.calls.enabled() {
        return not_found().await;
    }
    let ticket = bearer(request.headers()).unwrap_or_default();
    // A request that opens no connection does not take the one its call may open in this second.
    let opens = hearing::is_upgrade(request.method(), request.headers());
    let claims = match if opens { state.calls.admit(ticket) } else { state.calls.check(ticket) } {
        Ok(claims) => claims,
        Err(refused) => return refused_call(&state, refused),
    };
    if !opens {
        return http_error(StatusCode::BAD_REQUEST, "websocket_required", "Connect with a WebSocket.");
    }
    hearing::upgrade(request, move |wire| state.calls.connect(claims, wire))
}

fn refused_call(state: &AppState, refused: Refused) -> Response {
    let status = match refused {
        Refused::Ticket(_) | Refused::Stopped => StatusCode::UNAUTHORIZED,
        Refused::NothingAllowed => StatusCode::FORBIDDEN,
        Refused::NotRunning => StatusCode::NOT_FOUND,
        Refused::TooSoon | Refused::TooManyCalls => StatusCode::TOO_MANY_REQUESTS,
        Refused::NoKeys | Refused::Busy => StatusCode::SERVICE_UNAVAILABLE,
    };
    state.telemetry.event(&SessionEvent::Refused { reason: refused.reason() });
    http_error(status, refused.code(), refused.message())
}

/// A web page that follows a call. It only reads, with a ticket of its own kind, and only a page of our own website gets an
/// answer: its browser names the website in `Origin`, and no page can change that.
async fn view_call(State(state): State<AppState>, request: Request) -> Response {
    if !state.calls.enabled() {
        return not_found().await;
    }
    let Some(website) = state.calls.website().filter(|website| request.headers().get(header::ORIGIN) == Some(*website)) else {
        state.telemetry.event(&SessionEvent::Refused { reason: "wrong_website" });
        return http_error(StatusCode::FORBIDDEN, "wrong_website", "Open this call on the EchoLedger website.");
    };
    let mut response = match *request.method() {
        Method::GET => {
            let ticket = bearer(request.headers()).unwrap_or_default();
            match state.calls.view(ticket, hearing::from_of(request.uri().query())) {
                Ok(viewing) => {
                    // A page that nobody reads keeps its connection, and with it a place that others need.
                    if let Some(ConnectInfo(cut)) = request.extensions().get::<ConnectInfo<Cut>>().cloned() {
                        let overstays = viewing.overstays();
                        tokio::spawn(async move {
                            if overstays.await {
                                cut.now();
                            }
                        });
                    }
                    let events = HeaderValue::from_static("text/event-stream; charset=utf-8");
                    let head = [
                        (header::CONTENT_TYPE, events),
                        (header::CACHE_CONTROL, HeaderValue::from_static("no-store")),
                        // A proxy that collects the answer before it passes it on would hold the words back.
                        (HeaderName::from_static("x-accel-buffering"), HeaderValue::from_static("no")),
                    ];
                    (head, Body::from_stream(viewing.into_stream())).into_response()
                }
                Err(refused) => refused_call(&state, refused),
            }
        }
        // The browser asks first whether the page may send its ticket.
        Method::OPTIONS => {
            let head = [
                (header::ACCESS_CONTROL_ALLOW_METHODS, "GET"),
                (header::ACCESS_CONTROL_ALLOW_HEADERS, "authorization"),
                (header::ACCESS_CONTROL_MAX_AGE, "600"),
            ];
            (StatusCode::NO_CONTENT, head).into_response()
        }
        _ => http_error(StatusCode::METHOD_NOT_ALLOWED, "only_reads", "A page can only read a call."),
    };
    let head = response.headers_mut();
    head.insert(header::ACCESS_CONTROL_ALLOW_ORIGIN, website.clone());
    head.insert(header::VARY, HeaderValue::from_static("origin"));
    response
}

/// One typed sentence, asked by the server for the owner of a file. Only the server can sign it, over the whole body. What
/// comes without a signature or too late is refused before its body is read, and only so many bodies are read at once.
async fn try_sentence(State(state): State<AppState>, request: Request) -> Response {
    if !state.calls.enabled() {
        return not_found().await;
    }
    let unsigned = || http_error(StatusCode::UNAUTHORIZED, "unauthenticated", "Unauthenticated.");
    let (head, body) = request.into_parts();
    let word = |name: &str| head.headers.get(name).and_then(|value| value.to_str().ok());
    let (Some(at), Some(signature)) = (word(TIMESTAMP_HEADER).and_then(seconds), word(SIGNATURE_HEADER)) else { return unsigned() };
    if head.uri.query().is_some() {
        // The signature does not cover it.
        return unsigned();
    }
    if !is_recent(at, unix_now()) {
        return unsigned();
    }
    let Some(room) = state.calls.room_to_read() else { return busy() };
    let Ok(Ok(body)) = timeout(BODY_WAIT, to_bytes(body, try_it::MOST_BYTES)).await else {
        return http_error(StatusCode::PAYLOAD_TOO_LARGE, "too_large", "The request is too large or took too long.");
    };
    if !state.verifier.signed(at, unix_now(), head.method.as_str(), try_it::PATH, &body, signature) {
        return unsigned();
    }
    drop(room);
    match state.calls.try_sentence(&body).await {
        Ok(tried) => json(StatusCode::OK, &tried),
        Err(NoTry::Unreadable) => http_error(StatusCode::UNPROCESSABLE_ENTITY, "unreadable", "The request cannot be read."),
        Err(NoTry::Busy) => busy(),
    }
}

/// The time of a signature: digits only, and not more than a date needs.
fn seconds(text: &str) -> Option<i64> {
    (text.len() <= 12 && text.bytes().all(|byte| byte.is_ascii_digit())).then(|| text.parse().ok())?
}

fn busy() -> Response {
    http_error(StatusCode::SERVICE_UNAVAILABLE, "relay_busy", "The relay is full. Try again in a moment.")
}

fn reject(state: &AppState, error: AuthError) -> Response {
    state.telemetry.event(&SessionEvent::AuthRejected { reason: error.reason() });
    let status = match error {
        AuthError::WrongSession => StatusCode::FORBIDDEN,
        AuthError::NotLive => StatusCode::CONFLICT,
        _ => StatusCode::UNAUTHORIZED,
    };
    http_error(status, error.code(), &error.to_string())
}

/// The close code after a refused sign-in on the socket.
fn close_code(error: AuthError) -> u16 {
    match error {
        AuthError::WrongSession => close::WRONG_SESSION,
        AuthError::NotLive => close::NOT_LIVE,
        _ => close::TOKEN_EXPIRED,
    }
}

/// A sign-in refused on the socket: a fatal `error` with the code, then the close.
fn refusal(error: AuthError) -> [Outbound; 2] {
    [
        Outbound::Message(ServerMessage::Error(ErrorMessage::new(error.code(), error.to_string()).fatal())),
        Outbound::Close { code: close_code(error), reason: error.code() },
    ]
}

/// The first message of an app that could not send the header: `auth`, within 5 seconds.
async fn first_message_auth(stream: &mut SplitStream<WebSocket>, state: &AppState) -> Result<Claims, AuthError> {
    let frame = match tokio::time::timeout(AUTH_WAIT, stream.next()).await {
        Ok(Some(Ok(Message::Text(text)))) if text.len() <= MAX_TOKEN_BYTES + 256 => text,
        Ok(Some(Ok(_))) => return Err(AuthError::Malformed),
        _ => return Err(AuthError::Missing),
    };
    match serde_json::from_str::<ClientEnvelope>(frame.as_str()) {
        Ok(ClientEnvelope { message: ClientMessage::Auth(AuthMessage { token }), .. }) => admit(state, &token),
        _ => Err(AuthError::Missing),
    }
}

/// `awaiting` is the socket's place among those waiting for `auth` (none with the header): given back once it has
/// signed in or been refused.
async fn run_socket(socket: WebSocket, state: AppState, claims: Option<Claims>, awaiting: Option<Slot>) {
    let (mut sink, mut stream) = socket.split();
    let signed_in = match claims {
        Some(claims) => Ok(claims),
        None => first_message_auth(&mut stream, &state).await,
    };
    drop(awaiting);
    let claims = match signed_in {
        Ok(claims) => claims,
        Err(error) => {
            state.telemetry.event(&SessionEvent::AuthRejected { reason: error.reason() });
            for outbound in refusal(error) {
                let frame = match outbound {
                    Outbound::Message(refused) => match serde_json::to_string(&ServerEnvelope { seq: 1, message: &refused }) {
                        Ok(text) => Message::Text(text.into()),
                        Err(_) => continue,
                    },
                    Outbound::Close { code, reason } => Message::Close(Some(CloseFrame { code, reason: reason.into() })),
                };
                let _ = sink.send(frame).await;
            }
            return;
        }
    };
    let (out_tx, out_rx) = mpsc::channel::<Outbound>(OUT_CAPACITY);
    let (in_tx, in_rx) = mpsc::channel::<Inbound>(IN_CAPACITY);
    let config = state.config.get();
    let ping_every = Duration::from_secs(config.session.ping_interval_secs);
    let idle = Duration::from_secs(config.session.idle_timeout_secs);
    if let Err(error) = state.registry.connect(claims, out_tx.clone(), in_rx) {
        // Between the check and now the session became someone else's, or (for a phone) ended.
        state.telemetry.event(&SessionEvent::AuthRejected { reason: error.reason() });
        for outbound in refusal(error) {
            let _ = out_tx.try_send(outbound);
        }
    }
    let read = Arc::new(Read::default());
    let mut writer = tokio::spawn(write_loop(sink, out_rx, ping_every, Arc::clone(&read)));
    read_loop(stream, in_tx, out_tx, &config.limits, idle, &read).await;
    if tokio::time::timeout(FLUSH_GRACE, &mut writer).await.is_err() {
        writer.abort();
    }
}

/// How many of a connection's message bytes its peer has shown it read (from its pongs), shared by its reader, which
/// sees the pongs, and its writer, which waits on them ([`MAX_UNREAD`]).
#[derive(Debug, Default)]
struct Read {
    bytes: AtomicU64,
    more: tokio::sync::Notify,
}

/// The writer's count of message bytes sent, and of those the last ping asked about (pure).
#[derive(Debug, Default)]
struct Unread {
    sent: u64,
    asked: u64,
}

impl Unread {
    /// `bytes` more went out; the count to ping with when another [`ACK_EVERY`] bytes have.
    fn sent(&mut self, bytes: usize) -> Option<u64> {
        self.sent = self.sent.saturating_add(u64::try_from(bytes).unwrap_or(u64::MAX));
        (self.sent - self.asked >= ACK_EVERY).then(|| {
            self.asked = self.sent;
            self.sent
        })
    }

    /// Whether to wait for the peer before sending more, it having shown it read `read` bytes.
    fn waits(&self, read: u64) -> bool {
        self.sent.saturating_sub(read) > MAX_UNREAD
    }
}

/// A ping that asks whether the peer has read `count` bytes.
fn ping_with(count: u64) -> Message {
    Message::Ping(axum::body::Bytes::copy_from_slice(&count.to_be_bytes()))
}

/// The count a pong answers (pure): the 8 bytes of a [`ping_with`]; none for any other pong.
fn pong_count(payload: &[u8]) -> Option<u64> {
    <[u8; 8]>::try_from(payload).ok().map(u64::from_be_bytes)
}

async fn write_loop(mut sink: SplitSink<WebSocket, Message>, mut out: mpsc::Receiver<Outbound>, ping_every: Duration, read: Arc<Read>) {
    let mut ping = tokio::time::interval_at(Instant::now() + ping_every, ping_every);
    let mut seq = 0u64;
    let mut unread = Unread::default();
    loop {
        // Too much unanswered: the queue waits (and fills, for a peer that stopped reading) until the peer catches up.
        let waits = unread.waits(read.bytes.load(Ordering::Acquire));
        tokio::select! {
            next = out.recv(), if !waits => match next {
                Some(Outbound::Message(message)) => {
                    seq += 1;
                    let Ok(text) = serde_json::to_string(&ServerEnvelope { seq, message: &message }) else { continue };
                    let ask = unread.sent(text.len());
                    if sink.send(Message::Text(text.into())).await.is_err() {
                        break;
                    }
                    if let Some(count) = ask
                        && sink.send(ping_with(count)).await.is_err()
                    {
                        break;
                    }
                }
                Some(Outbound::Close { code, reason }) => {
                    let _ = sink.send(Message::Close(Some(CloseFrame { code, reason: reason.into() }))).await;
                    break;
                }
                None => break,
            },
            () = read.more.notified(), if waits => {}
            _ = ping.tick() => {
                if sink.send(ping_with(unread.sent)).await.is_err() {
                    break;
                }
            }
        }
    }
    let _ = sink.close().await;
}

/// Allows `rate` messages a second with bursts up to `burst`.
struct Bucket {
    tokens: f64,
    rate: f64,
    burst: f64,
    at: Instant,
}

impl Bucket {
    fn new(limits: &Limits) -> Self {
        let burst = f64::from(limits.burst);
        Bucket { tokens: burst, rate: f64::from(limits.messages_per_second), burst, at: Instant::now() }
    }

    fn take(&mut self, now: Instant) -> bool {
        self.tokens = (self.tokens + now.saturating_duration_since(self.at).as_secs_f64() * self.rate).min(self.burst);
        self.at = now;
        if self.tokens >= 1.0 {
            self.tokens -= 1.0;
            true
        } else {
            false
        }
    }
}

async fn read_loop(
    mut stream: SplitStream<WebSocket>,
    inbound: mpsc::Sender<Inbound>,
    out: mpsc::Sender<Outbound>,
    limits: &Limits,
    idle: Duration,
    peer_read: &Read,
) {
    let mut bucket = Bucket::new(limits);
    let mut last_limit_notice: Option<Instant> = None;
    let reply = |error: ErrorMessage| {
        let _ = out.try_send(Outbound::Message(ServerMessage::Error(error)));
    };
    /// Only the `seq` of a message that did not parse, to quote it in the error.
    #[derive(serde::Deserialize)]
    struct SeqOnly {
        #[serde(default)]
        seq: Option<u64>,
    }
    let seq_of = |text: &str| serde_json::from_str::<SeqOnly>(text).ok().and_then(|s| s.seq);
    loop {
        let read = tokio::select! {
            // The session let this connection go (a newer one took over, or a phone fell behind or its view closed):
            // stop reading, so the socket closes even while its peer keeps it alive with pongs.
            () = inbound.closed() => break,
            read = tokio::time::timeout(idle, stream.next()) => read,
        };
        let frame = match read {
            Err(_) => {
                let _ = out.try_send(Outbound::Close { code: close::IDLE, reason: "no messages" });
                break;
            }
            Ok(Some(Err(error))) => {
                if too_big(error) {
                    let _ = out.try_send(Outbound::Close { code: close::TOO_BIG, reason: "message too big" });
                }
                break;
            }
            Ok(None) => break,
            Ok(Some(Ok(frame))) => frame,
        };
        let received_at = Instant::now();
        // Every data frame counts against the rate limit, binary ones too (they are never used, but a client could
        // send them to be answered without limit); control frames don't.
        let text = match frame {
            Message::Text(text) => Some(text),
            Message::Binary(_) => None,
            Message::Pong(payload) => {
                if let Some(count) = pong_count(&payload) {
                    peer_read.bytes.fetch_max(count, Ordering::AcqRel);
                    peer_read.more.notify_one();
                }
                continue;
            }
            Message::Ping(_) => continue,
            Message::Close(_) => break,
        };
        if !bucket.take(received_at) {
            if last_limit_notice.is_none_or(|at| received_at.saturating_duration_since(at) >= Duration::from_secs(1)) {
                last_limit_notice = Some(received_at);
                let seq = text.as_ref().and_then(|text| seq_of(text.as_str()));
                reply(ErrorMessage::new("rate_limited", "Too many messages; some were dropped.").retry().in_reply_to(seq));
            }
            continue;
        }
        let Some(text) = text else {
            reply(ErrorMessage::new("bad_message", "Send JSON text frames; binary frames are not used."));
            continue;
        };
        // Parse errors are answered with a fixed sentence: the parser's own message can quote the text.
        let Ok(ClientEnvelope { seq, message }) = serde_json::from_str::<ClientEnvelope>(text.as_str()) else {
            reply(ErrorMessage::new("bad_message", "The message is not JSON of a known type.").in_reply_to(seq_of(text.as_str())));
            continue;
        };
        if let Err(reason) = message.validate(limits) {
            reply(ErrorMessage::new("bad_message", reason).in_reply_to(seq));
            continue;
        }
        if inbound.send(Inbound { message, seq, received_at }).await.is_err() {
            break;
        }
    }
}

/// A read that failed on the size limit (`limits.max_message_bytes`).
fn too_big(error: axum::Error) -> bool {
    use tokio_tungstenite::tungstenite;
    matches!(error.into_inner().downcast_ref::<tungstenite::Error>(), Some(tungstenite::Error::Capacity(_)))
}

/// Ends one connection from outside. Whoever writes to a peer that does not read waits for it, and sees nothing else.
#[derive(Debug, Clone, Default)]
struct Cut(Arc<(AtomicBool, AtomicWaker)>);

impl Cut {
    fn now(&self) {
        self.0.0.store(true, Ordering::Release);
        self.0.1.wake();
    }

    /// Whether it was cut. If not, `cx` is woken when it is.
    fn is(&self, cx: &Context<'_>) -> bool {
        self.0.1.register(cx.waker());
        self.0.0.load(Ordering::Acquire)
    }
}

impl Connected<IncomingStream<'_, Door>> for Cut {
    fn connect_info(stream: IncomingStream<'_, Door>) -> Self {
        stream.io().cut.clone()
    }
}

struct Door(TcpListener);

impl Listener for Door {
    type Io = Line;
    type Addr = SocketAddr;

    async fn accept(&mut self) -> (Line, SocketAddr) {
        let (tcp, addr) = Listener::accept(&mut self.0).await;
        // No Nagle: a suggestion is many small frames (start, then a token a word), and a frame held back until the last
        // one is acknowledged costs tens of milliseconds.
        let _ = tcp.set_nodelay(true);
        (Line { tcp, cut: Cut::default() }, addr)
    }

    fn local_addr(&self) -> io::Result<SocketAddr> {
        self.0.local_addr()
    }
}

/// A connection that can be cut.
struct Line {
    tcp: TcpStream,
    cut: Cut,
}

impl AsyncRead for Line {
    fn poll_read(mut self: Pin<&mut Self>, cx: &mut Context<'_>, buf: &mut ReadBuf<'_>) -> Poll<io::Result<()>> {
        if self.cut.is(cx) {
            return Poll::Ready(Err(io::ErrorKind::ConnectionAborted.into()));
        }
        Pin::new(&mut self.tcp).poll_read(cx, buf)
    }
}

impl AsyncWrite for Line {
    fn poll_write(mut self: Pin<&mut Self>, cx: &mut Context<'_>, bytes: &[u8]) -> Poll<io::Result<usize>> {
        if self.cut.is(cx) {
            return Poll::Ready(Err(io::ErrorKind::ConnectionAborted.into()));
        }
        Pin::new(&mut self.tcp).poll_write(cx, bytes)
    }

    fn poll_write_vectored(mut self: Pin<&mut Self>, cx: &mut Context<'_>, bytes: &[io::IoSlice<'_>]) -> Poll<io::Result<usize>> {
        if self.cut.is(cx) {
            return Poll::Ready(Err(io::ErrorKind::ConnectionAborted.into()));
        }
        Pin::new(&mut self.tcp).poll_write_vectored(cx, bytes)
    }

    fn is_write_vectored(&self) -> bool {
        self.tcp.is_write_vectored()
    }

    fn poll_flush(mut self: Pin<&mut Self>, cx: &mut Context<'_>) -> Poll<io::Result<()>> {
        Pin::new(&mut self.tcp).poll_flush(cx)
    }

    fn poll_shutdown(mut self: Pin<&mut Self>, cx: &mut Context<'_>) -> Poll<io::Result<()>> {
        Pin::new(&mut self.tcp).poll_shutdown(cx)
    }
}

/// Serves until `shutdown` completes, then closes every session's connection (1012) and waits briefly for them: for the
/// sessions, and for their connections, which send the goodbye after the session has ended.
pub async fn serve(
    listener: TcpListener,
    state: AppState,
    shutdown: impl std::future::Future<Output = ()> + Send + 'static,
) -> std::io::Result<()> {
    let registry = state.registry.clone();
    let calls = state.calls.clone();
    let sweeper = {
        let registry = registry.clone();
        tokio::spawn(async move {
            let mut every = tokio::time::interval(Duration::from_secs(600));
            loop {
                every.tick().await;
                registry.sweep(Duration::from_secs(24 * 3600));
            }
        })
    };
    let (connections, awaiting_auth) = (state.connections.clone(), state.awaiting_auth.clone());
    // Those that never signed in have no session, so nobody says goodbye to them: they are not waited for.
    let signed_in = move || connections.load(Ordering::Acquire) > awaiting_auth.load(Ordering::Acquire);
    let closing = (registry.clone(), calls.clone());
    let service = router(state).into_make_service_with_connect_info::<Cut>();
    let result = axum::serve(Door(listener), service)
        .with_graceful_shutdown(async move {
            shutdown.await;
            closing.0.shutdown();
            closing.1.shutdown();
        })
        .await;
    let deadline = Instant::now() + Duration::from_secs(5);
    while (!registry.is_empty() || !calls.is_empty() || signed_in()) && Instant::now() < deadline {
        tokio::time::sleep(Duration::from_millis(10)).await;
    }
    calls.send_last_numbers().await;
    sweeper.abort();
    result
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn the_writer_asks_after_each_64_kib_and_waits_past_256_kib_unanswered() {
        let mut unread = Unread::default();
        // Words of 200 bytes: a ping after 64 KiB of them, with the count so far.
        let asks: Vec<u64> = (0..2000).filter_map(|_| unread.sent(200)).collect();
        assert_eq!(asks.len(), 2000 * 200 / 65_536);
        assert!(asks.windows(2).all(|pair| pair[1] - pair[0] >= ACK_EVERY && pair[1] - pair[0] < ACK_EVERY + 200));
        assert_eq!(unread.sent, 400_000);
        // Nothing answered: 400 kB out, more than 256 KiB unread, so the writer waits; answered up to the last ask, it
        // goes on.
        assert!(unread.waits(0));
        assert!(!unread.waits(*asks.last().unwrap()));
        assert!(!unread.waits(400_000 - MAX_UNREAD), "exactly the limit unread still sends");
        assert!(unread.waits(400_000 - MAX_UNREAD - 1));
        // A count from a peer ahead of the writer (it can't be, but a client can send any pong) never wraps.
        assert!(!unread.waits(u64::MAX));
    }

    /// The server sends nobody to a relay that names `trial`, unless it is the trial's own (web: `CallTicket::RELAY_OF_THE_TRIAL`).
    #[test]
    fn only_a_relay_that_is_built_for_the_trial_names_it() {
        assert_eq!(features(false, false), ["companion"]);
        assert_eq!(features(true, false), ["companion", "call"]);
        assert_eq!(features(false, true), ["companion", "trial"]);
        assert_eq!(features(true, true), ["companion", "call", "trial"]);
    }

    #[test]
    fn a_pong_answers_only_the_count_its_ping_carried() {
        let Message::Ping(payload) = ping_with(1_234_567) else { panic!("a ping") };
        assert_eq!(pong_count(&payload), Some(1_234_567));
        assert_eq!(pong_count(&[]), None, "a pong to no count");
        assert_eq!(pong_count(b"hello"), None);
        assert_eq!(pong_count(&[0; 9]), None);
    }
}
