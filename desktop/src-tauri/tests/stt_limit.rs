//! A speech socket ends at its grant's `max_session_seconds` when its engine can't end a stream at a length itself
//! (Soniox, ElevenLabs): as a stop does, its last words asked for and kept, and the run then reads as dropped, so its
//! user asks for a new token, as after AssemblyAI's own end there. Against an in-process WebSocket server.

use std::future::Future;
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

use futures_util::{SinkExt, StreamExt};
use serde_json::{Value, json};
use tokio::net::TcpListener;
use tokio::sync::mpsc::unbounded_channel;
use tokio::sync::watch;
use tokio_tungstenite::WebSocketStream;
use tokio_tungstenite::tungstenite::Message;

use desktop_lib::net::models::{AudioSpec, Grant};
use desktop_lib::stt::one_stream::{Ended, classify};
use desktop_lib::stt::stream::{Protocol, SESSION_LIMIT_ERROR, run_session, session_limit, stop_at_limit};

type Ws = WebSocketStream<tokio::net::TcpStream>;
type Log = Arc<Mutex<Vec<String>>>;

async fn serve<F, Fut>(scenario: F) -> u16
where
    F: FnOnce(Ws) -> Fut + Send + 'static,
    Fut: Future<Output = ()> + Send + 'static,
{
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let port = listener.local_addr().unwrap().port();
    tokio::spawn(async move {
        let (stream, _) = listener.accept().await.unwrap();
        let ws = tokio_tungstenite::accept_async(stream).await.unwrap();
        scenario(ws).await;
    });
    port
}

/// Soniox: logs each text it gets; its end of audio (an empty text) is answered with its last reply, then it closes.
async fn soniox(mut ws: Ws, log: Log) {
    while let Some(Ok(message)) = ws.next().await {
        if let Message::Text(text) = message {
            log.lock().unwrap().push(text.as_str().to_string());
            if text.as_str().is_empty() {
                let _ = ws.send(Message::text(json!({"tokens": [], "finished": true}).to_string())).await;
                let _ = ws.close(None).await;
                return;
            }
        }
    }
}

/// ElevenLabs: starts the session, logs each text, and answers a commit with its committed transcript.
async fn elevenlabs(mut ws: Ws, log: Log) {
    ws.send(Message::text(json!({"message_type": "session_started"}).to_string())).await.unwrap();
    while let Some(Ok(message)) = ws.next().await {
        match message {
            Message::Text(text) => {
                let raw = text.as_str().to_string();
                let commit = serde_json::from_str::<Value>(&raw).ok().and_then(|v| v.get("commit").and_then(Value::as_bool)).unwrap_or(false);
                log.lock().unwrap().push(raw);
                if commit {
                    let _ = ws.send(Message::text(json!({"message_type": "committed_transcript", "text": "last words"}).to_string())).await;
                }
            }
            Message::Close(_) => return,
            _ => {}
        }
    }
}

fn grant(protocol: &str, port: u16, max_session_seconds: Option<u64>, init: Vec<Value>) -> Grant {
    Grant {
        channel: "me".into(),
        transport: "websocket".into(),
        protocol: Some(protocol.into()),
        ws_url: Some(format!("ws://127.0.0.1:{port}/stream?token=short-lived")),
        max_session_seconds,
        redeem_by: None,
        audio: Some(AudioSpec { encoding: "pcm_s16le".into(), sample_rate: 16_000, channels: 1, frame_ms: 100 }),
        init_messages: init,
        api_key: None,
        join_numbers: None,
    }
}

/// Runs a session until it ends by itself (or `stop_after`), within `within`; its result and how long it took.
async fn run(grant: Grant, stop_after: Option<Duration>, within: Duration) -> (Result<(), String>, Duration) {
    let (_pcm, pcm_rx) = unbounded_channel::<Vec<u8>>();
    let (stop, stop_rx) = watch::channel(false);
    let started = Instant::now();
    let task = tokio::spawn(run_session(grant, pcm_rx, stop_rx, |_| {}));
    if let Some(after) = stop_after {
        tokio::time::sleep(after).await;
        let _ = stop.send(true);
    }
    let result = tokio::time::timeout(within, task).await.expect("the session never ended").expect("task panicked");
    drop(stop);
    (result, started.elapsed())
}

fn soniox_config() -> Vec<Value> {
    vec![json!({"api_key": "temp:key", "model": "stt-rt-v6", "audio_format": "pcm_s16le", "sample_rate": 16000, "num_channels": 1})]
}

#[test]
fn only_an_engine_that_cannot_end_a_stream_itself_gets_the_grant_s_limit() {
    assert_eq!(session_limit(Protocol::SonioxRt, Some(4_200)), Some(Duration::from_secs(4_200)));
    assert_eq!(session_limit(Protocol::ElevenLabsRealtime, Some(60)), Some(Duration::from_secs(60)));
    assert_eq!(session_limit(Protocol::AssemblyAiV3, Some(60)), None, "AssemblyAI ends its own there");
    assert_eq!(session_limit(Protocol::SonioxRt, Some(0)), None);
    assert_eq!(session_limit(Protocol::SonioxRt, None), None);
    // The run its limit ended reads as dropped: a new token follows.
    assert_eq!(classify(SESSION_LIMIT_ERROR), Ended::Dropped);
}

#[tokio::test]
async fn a_soniox_socket_ends_at_its_limit_with_its_end_of_audio_and_reads_as_dropped() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let port = serve(move |ws| soniox(ws, server_log)).await;
    let (result, took) = run(grant("soniox_rt", port, Some(1), soniox_config()), None, Duration::from_secs(10)).await;
    assert_eq!(result, Err(SESSION_LIMIT_ERROR.to_string()));
    assert!(took >= Duration::from_millis(900) && took < Duration::from_secs(6), "ended after {took:?}");
    let texts = log.lock().unwrap().clone();
    assert_eq!(texts.last().map(String::as_str), Some(""), "its last words asked for: {texts:?}");
}

#[tokio::test]
async fn an_elevenlabs_socket_ends_at_its_limit_committing_what_it_heard() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let port = serve(move |ws| elevenlabs(ws, server_log)).await;
    let (result, _) = run(grant("elevenlabs_realtime", port, Some(1), vec![]), None, Duration::from_secs(10)).await;
    assert_eq!(result, Err(SESSION_LIMIT_ERROR.to_string()));
    let texts = log.lock().unwrap().clone();
    assert!(texts.iter().any(|t| t.contains("\"commit\":true")), "{texts:?}");
}

#[tokio::test]
async fn a_socket_stopped_before_its_limit_ends_as_a_stop() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let port = serve(move |ws| soniox(ws, server_log)).await;
    let (result, took) = run(grant("soniox_rt", port, Some(30), soniox_config()), Some(Duration::from_millis(400)), Duration::from_secs(10)).await;
    assert_eq!(result, Ok(()));
    assert!(took < Duration::from_secs(5), "{took:?}");
}

#[tokio::test]
async fn the_limit_sets_the_stop_and_its_flag_and_the_caller_s_stop_still_goes_through() {
    let (_outer, rx) = watch::channel(false);
    let (mut inner, hit) = stop_at_limit(rx, Some(Duration::from_millis(100)));
    tokio::time::timeout(Duration::from_secs(3), inner.changed()).await.expect("the limit sets the stop").unwrap();
    assert!(*inner.borrow() && hit.load(std::sync::atomic::Ordering::SeqCst));

    let (outer, rx) = watch::channel(false);
    let (mut inner, hit) = stop_at_limit(rx, Some(Duration::from_secs(60)));
    outer.send(true).unwrap();
    tokio::time::timeout(Duration::from_secs(3), inner.changed()).await.expect("the caller's stop goes through").unwrap();
    assert!(*inner.borrow() && !hit.load(std::sync::atomic::Ordering::SeqCst), "a stop, not the limit");

    // No limit: the caller's own stop, untouched.
    let (outer, rx) = watch::channel(false);
    let (mut same, hit) = stop_at_limit(rx, None);
    outer.send(true).unwrap();
    same.changed().await.unwrap();
    assert!(*same.borrow() && !hit.load(std::sync::atomic::Ordering::SeqCst));
}
