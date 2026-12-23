//! HTTP: `GET /healthz`, and `GET /v1/assist`, the WebSocket (contract 1.9.0-f). The session is the token's `sid`.
//! With `Authorization: Bearer <token>` the token is checked before the upgrade, so a refused app gets an HTTP answer
//! and no socket. Apps that cannot set headers send `{"type": "auth", "token": …}` as the first message instead,
//! within 5 seconds; until then nothing else is read. A companion token (`role: "companion"`, V23-33) connects the
//! person's phone to their running session, read-only, on the same address.

use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};
use std::time::Duration;

use axum::Router;
use axum::extract::ws::rejection::WebSocketUpgradeRejection;
use axum::extract::ws::{CloseFrame, Message, WebSocket, WebSocketUpgrade};
use axum::extract::State;
use axum::http::{HeaderMap, StatusCode, header};
use axum::response::{IntoResponse, Response};
use axum::routing::get;
use axum::serve::ListenerExt;
use futures_util::stream::{SplitSink, SplitStream};
use futures_util::{SinkExt, StreamExt};
use serde::Serialize;
use tokio::sync::mpsc;
use tokio::time::Instant;

use crate::auth::{AuthError, Claims, MAX_TOKEN_BYTES, TokenVerifier};
use crate::config::{Limits, RelayConfig, Shared};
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
/// Once a connection stops reading, what is still queued for it (its close frame first of all) gets this long to go
/// out. Then the socket is dropped, so a peer that stopped reading can't hold it open.
const FLUSH_GRACE: Duration = Duration::from_secs(2);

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
    Router::new().route("/healthz", get(health)).route("/v1/assist", get(connect)).fallback(not_found).with_state(state)
}

/// The Live Assist contract revision this relay serves (docs/API_ASSIST.md), as `/healthz` names it.
pub const CONTRACT: &str = "1.10.5";
/// What `/healthz` says this relay can take, for the server before it mints a token for it: `companion`, a phone's
/// token (its own audience since 1.10.5). An older relay names none, and the server mints no phone token for it.
pub const HEALTH_FEATURES: [&str; 1] = ["companion"];

#[derive(Serialize)]
struct Health {
    status: &'static str,
    version: &'static str,
    contract: &'static str,
    features: &'static [&'static str],
}

async fn health() -> Response {
    json(StatusCode::OK, &Health { status: "ok", version: env!("CARGO_PKG_VERSION"), contract: CONTRACT, features: &HEALTH_FEATURES })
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
    let mut writer = tokio::spawn(write_loop(sink, out_rx, ping_every));
    read_loop(stream, in_tx, out_tx, &config.limits, idle).await;
    if tokio::time::timeout(FLUSH_GRACE, &mut writer).await.is_err() {
        writer.abort();
    }
}

async fn write_loop(mut sink: SplitSink<WebSocket, Message>, mut out: mpsc::Receiver<Outbound>, ping_every: Duration) {
    let mut ping = tokio::time::interval_at(Instant::now() + ping_every, ping_every);
    let mut seq = 0u64;
    loop {
        tokio::select! {
            next = out.recv() => match next {
                Some(Outbound::Message(message)) => {
                    seq += 1;
                    let Ok(text) = serde_json::to_string(&ServerEnvelope { seq, message: &message }) else { continue };
                    if sink.send(Message::Text(text.into())).await.is_err() {
                        break;
                    }
                }
                Some(Outbound::Close { code, reason }) => {
                    let _ = sink.send(Message::Close(Some(CloseFrame { code, reason: reason.into() }))).await;
                    break;
                }
                None => break,
            },
            _ = ping.tick() => {
                if sink.send(Message::Ping(Default::default())).await.is_err() {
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
            Message::Ping(_) | Message::Pong(_) => continue,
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

/// Serves until `shutdown` completes, then closes every session's connection (1012) and waits briefly for them.
pub async fn serve(
    listener: tokio::net::TcpListener,
    state: AppState,
    shutdown: impl std::future::Future<Output = ()> + Send + 'static,
) -> std::io::Result<()> {
    let registry = state.registry.clone();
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
    let closing = registry.clone();
    // No Nagle: a suggestion is many small frames (start, then a token a word), and a frame held back until the last
    // one is acknowledged costs tens of milliseconds.
    let listener = listener.tap_io(|tcp| {
        let _ = tcp.set_nodelay(true);
    });
    let result = axum::serve(listener, router(state))
        .with_graceful_shutdown(async move {
            shutdown.await;
            closing.shutdown();
        })
        .await;
    let deadline = Instant::now() + Duration::from_secs(5);
    while !registry.is_empty() && Instant::now() < deadline {
        tokio::time::sleep(Duration::from_millis(50)).await;
    }
    sweeper.abort();
    result
}
