//! Soniox's real service, by hand (MA-01): from 15 January 2027 Soniox refuses a stream whose key comes only in its
//! first message. These open Soniox the app's way, the key sent with the connection, for fallback captions and for
//! Live Translate, and fail on any error Soniox answers. Each mints a short-lived key as the server does (the test key
//! itself never opens a stream) and sends silence only: no speech, no words.
//!
//! Run by hand with a test key that has a small spend limit in the environment; it is never printed:
//! `ECHOLEDGER_SONIOX_TEST_KEY=… cargo test --test soniox_real -- --ignored --nocapture`

mod common;

use std::sync::{Arc, Mutex};
use std::time::Duration;

use futures_util::{SinkExt, StreamExt};
use serde_json::{Value, json};
use tokio::sync::{mpsc::unbounded_channel, watch};
use tokio_tungstenite::tungstenite::Message;

use desktop_lib::net::models::{AudioSpec, Grant};
use desktop_lib::stt::protocol::SttEvent;
use desktop_lib::stt::stream::{SessionOptions, run_session_with};
use desktop_lib::translate::protocol::{self, LiveTranslateToken, Speed, TranslationConfig};

const WS_URL: &str = "wss://stt-rt.soniox.com/transcribe-websocket";

/// A key that opens one real-time stream within a minute, minted as the server's SonioxDriver does.
async fn temporary_key() -> String {
    common::init_tls();
    let key = std::env::var("ECHOLEDGER_SONIOX_TEST_KEY").expect("ECHOLEDGER_SONIOX_TEST_KEY (see the file's first lines)");
    let answer = reqwest::Client::new()
        .post("https://api.soniox.com/v1/auth/temporary-api-key")
        .bearer_auth(key)
        .json(&json!({"usage_type": "transcribe_websocket", "expires_in_seconds": 60, "single_use": true, "max_session_duration_seconds": 60}))
        .send()
        .await
        .expect("Soniox answered");
    let status = answer.status();
    let body: Value = answer.json().await.unwrap_or(Value::Null);
    assert!(status.is_success(), "no temporary key: HTTP {status}");
    body["api_key"].as_str().filter(|k| !k.is_empty()).expect("a temporary key").to_string()
}

/// Two seconds of silence, 16 kHz mono s16le.
fn silence() -> Vec<u8> {
    vec![0; 16_000 * 2 * 2]
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
#[ignore = "against the real Soniox: run by hand with its environment (see the file's first lines)"]
async fn fallback_captions_open_the_real_soniox_with_the_key_on_the_connection() {
    let key = temporary_key().await;
    // The grant of API 2.0.0-ck: the key beside the first message, which carries none.
    let grant = Grant {
        channel: "me".into(),
        transport: "websocket".into(),
        protocol: Some("soniox_rt_header".into()),
        ws_url: Some(WS_URL.into()),
        max_session_seconds: Some(60),
        redeem_by: None,
        audio: Some(AudioSpec { encoding: "pcm_s16le".into(), sample_rate: 16_000, channels: 1, frame_ms: 50 }),
        init_messages: vec![json!({"model": "stt-rt-v5", "audio_format": "pcm_s16le", "sample_rate": 16000, "num_channels": 1,
            "enable_endpoint_detection": true, "language_hints": ["en"]})],
        api_key: Some(key),
    };
    let (pcm, pcm_rx) = unbounded_channel();
    let (stop, stop_rx) = watch::channel(false);
    let events = Arc::new(Mutex::new(Vec::new()));
    let sink = events.clone();
    let task = tokio::spawn(run_session_with(grant, pcm_rx, stop_rx, move |event| sink.lock().unwrap().push(event), SessionOptions::DICTATION));
    for chunk in silence().chunks(3_200) {
        pcm.send(chunk.to_vec()).unwrap();
        tokio::time::sleep(Duration::from_millis(100)).await;
    }
    let _ = stop.send(true);
    let ended = tokio::time::timeout(Duration::from_secs(15), task).await.expect("the stream ended after Stop").expect("no panic");
    let errors: Vec<_> = events.lock().unwrap().iter().filter(|e| matches!(e, SttEvent::Error(_))).cloned().collect();
    println!("captions: ended {:?}, {} events, errors {errors:?}", ended.as_ref().map(|_| "ok"), events.lock().unwrap().len());
    assert!(ended.is_ok() && errors.is_empty(), "Soniox refused the stream: {ended:?} {errors:?}");
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
#[ignore = "against the real Soniox: run by hand with its environment (see the file's first lines)"]
async fn live_translate_opens_the_real_soniox_with_the_key_on_the_connection() {
    let token = LiveTranslateToken {
        api_key: temporary_key().await,
        expires_at: String::new(),
        websocket_url: WS_URL.into(),
        model: "stt-rt-v5".into(),
        translation: TranslationConfig { kind: "one_way".into(), target_language: "en".into() },
        language_hints: vec!["ar".into()],
        grant_id: None,
    };
    let opening = protocol::request(&token).expect("an address");
    let (mut ws, _) = tokio_tungstenite::connect_async_tls_with_config(
        opening,
        None,
        true,
        Some(tokio_tungstenite::Connector::Rustls(desktop_lib::net::pinning::public_tls_config())),
    )
    .await
    .expect("Soniox took the connection");
    let first = protocol::config(&token, Speed::Balanced);
    assert!(!first.contains("api_key"));
    ws.send(Message::Text(first.into())).await.unwrap();
    for chunk in silence().chunks(3_200) {
        ws.send(Message::Binary(chunk.to_vec().into())).await.unwrap();
        tokio::time::sleep(Duration::from_millis(100)).await;
    }
    ws.send(Message::Text(String::new().into())).await.unwrap();
    let finished = tokio::time::timeout(Duration::from_secs(15), async {
        while let Some(frame) = ws.next().await {
            let Ok(Message::Text(text)) = frame else { continue };
            let reply: Value = serde_json::from_str(&text).unwrap_or(Value::Null);
            assert!(reply.get("error_code").is_none(), "Soniox refused the stream: {} {}", reply["error_code"], reply["error_message"]);
            if reply["finished"] == json!(true) {
                return true;
            }
        }
        false
    })
    .await
    .expect("Soniox finished within 15 s");
    println!("live translate: finished {finished}");
    assert!(finished, "the stream closed before it finished");
}
