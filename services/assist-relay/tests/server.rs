//! The relay over a real socket: the health answer, the connection limit, the rate limit on every data frame, and
//! refusals before the upgrade.

mod common;

use std::process::ExitCode;

use assist_relay::config::RelayConfig;
use common::*;
use serde_json::{Value, json};
use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio_tungstenite::tungstenite;

#[tokio::test]
async fn healthz_names_the_contract_and_that_the_relay_takes_phones_and_check_health_still_passes() {
    let relay = listen(RelayConfig::built_in()).await;
    let mut stream = tokio::net::TcpStream::connect(relay.addr).await.expect("connect");
    stream.write_all(b"GET /healthz HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n").await.expect("ask");
    let mut answer = String::new();
    stream.read_to_string(&mut answer).await.expect("an answer");
    assert!(answer.starts_with("HTTP/1.1 200"), "{answer}");
    let (head, body) = answer.split_once("\r\n\r\n").expect("a body");
    assert!(head.to_ascii_lowercase().contains("cache-control: no-store"), "{head}");
    let body: Value = serde_json::from_str(body).expect("JSON");
    // A relay that is built for the owner's trial says that too, and no other one does.
    let features = if option_env!("MADAD_ALL_ON").is_some_and(|on| !on.is_empty()) { json!(["companion", "trial"]) } else { json!(["companion"]) };
    assert_eq!(
        body,
        json!({"status": "ok", "version": env!("CARGO_PKG_VERSION"), "contract": "1.10.5", "features": features})
    );

    // The container check reads only the status line.
    let addr = relay.addr.to_string();
    let checked = tokio::task::spawn_blocking(move || assist_relay::health_check(Some(&addr))).await.expect("checked");
    assert_eq!(checked, ExitCode::SUCCESS);
}

#[tokio::test]
async fn connections_beyond_the_limit_get_503_and_a_freed_slot_is_reused() {
    let mut config = RelayConfig::built_in();
    config.limits.max_connections = 2;
    let relay = listen(config).await;
    let mut first = open(relay.addr, Some(&sign(&claims("s-limit-1")))).await.expect("first");
    assert_eq!(receive(&mut first).await["type"], "ready");
    let mut second = open(relay.addr, Some(&sign(&claims("s-limit-2")))).await.expect("second");
    assert_eq!(receive(&mut second).await["type"], "ready");

    match open(relay.addr, Some(&sign(&claims("s-limit-3")))).await {
        Err(tungstenite::Error::Http(response)) => {
            assert_eq!(response.status().as_u16(), 503);
            let body = String::from_utf8(response.body().clone().unwrap_or_default()).unwrap();
            assert!(body.contains("relay_busy"), "{body}");
        }
        other => panic!("expected 503, got {:?}", other.map(|_| "a socket")),
    }

    drop(first);
    // The slot frees when the relay sees the socket close.
    let mut third = None;
    for _ in 0..50 {
        if let Ok(socket) = open(relay.addr, Some(&sign(&claims("s-limit-3")))).await {
            third = Some(socket);
            break;
        }
        tokio::time::sleep(std::time::Duration::from_millis(20)).await;
    }
    let mut third = third.expect("a slot came free");
    assert_eq!(receive(&mut third).await["type"], "ready");
}

/// Sends `count` frames as fast as the socket takes them, binary (64 KiB of zeros) or text that isn't JSON, then waits
/// until the relay has read them all: a marker message once the bucket has refilled, answered with its own `seq` (an
/// unknown type: `bad_message`). Returns the codes of the errors the flood got, and how long it all took.
async fn flood(socket: &mut Socket, count: usize, binary: bool) -> (Vec<String>, std::time::Duration) {
    use std::time::Duration;
    let started = std::time::Instant::now();
    for _ in 0..count {
        let frame = if binary { tungstenite::Message::Binary(vec![0u8; 64 * 1024].into()) } else { tungstenite::Message::Text("not json".into()) };
        futures_util::SinkExt::send(socket, frame).await.expect("sent");
    }
    let mut codes = Vec::new();
    for marker in 1_000u64..1_020 {
        tokio::time::sleep(Duration::from_millis(1_100)).await;
        send(socket, json!({"type": "no_such_message", "seq": marker})).await;
        while let Ok(message) = tokio::time::timeout(Duration::from_millis(1_500), receive(socket)).await {
            assert_ne!(message["type"], "close", "the flood closed the connection: {codes:?}");
            if message["in_reply_to"] == marker {
                if message["code"] == "bad_message" {
                    return (codes, started.elapsed());
                }
                // The marker was over the limit too: another one, a second later.
                break;
            }
            if message["type"] == "error" {
                codes.push(message["code"].as_str().unwrap_or_default().to_owned());
            }
        }
    }
    panic!("the relay never answered the marker: {codes:?}");
}

#[tokio::test]
async fn a_binary_frame_flood_is_held_to_the_rate_limit_as_a_text_flood_is_and_the_connection_stays() {
    // One message a second with bursts of 5, so what the flood gets doesn't depend on how fast this machine is.
    let mut config = RelayConfig::built_in();
    config.limits.messages_per_second = 1;
    config.limits.burst = 5;
    let relay = listen(config).await;
    for (session, binary) in [("s-flood-binary", true), ("s-flood-text", false)] {
        let mut socket = open(relay.addr, Some(&sign(&claims(session)))).await.expect("socket");
        assert_eq!(receive(&mut socket).await["type"], "ready");
        let (codes, took) = flood(&mut socket, 200, binary).await;
        let answered = codes.iter().filter(|code| *code == "bad_message").count();
        let limited = codes.iter().filter(|code| *code == "rate_limited").count();
        // The burst is answered (plus one a second the bucket refills while the flood is read); every other frame is
        // dropped unanswered, with one rate_limited a second. The marker's answer shows the connection stayed.
        let refilled = usize::try_from(took.as_secs()).unwrap_or(usize::MAX) + 1;
        assert!((5..=5 + refilled).contains(&answered), "{session}: {answered} answered in {took:?}: {codes:?}");
        assert!((1..=refilled).contains(&limited), "{session}: {limited} rate_limited in {took:?}: {codes:?}");
        assert_eq!(answered + limited, codes.len(), "{session}: no other error: {codes:?}");
    }
}

#[tokio::test]
async fn a_message_above_the_limit_closes_with_1009() {
    let relay = listen(RelayConfig::built_in()).await;
    let mut socket = open(relay.addr, Some(&sign(&claims("s-big")))).await.expect("socket");
    assert_eq!(receive(&mut socket).await["type"], "ready");
    let big = "x".repeat(3 * 1024 * 1024);
    let _ = futures_util::SinkExt::send(&mut socket, tungstenite::Message::Text(big.into())).await;
    let closed = receive_until(&mut socket, "close").await;
    assert_eq!(closed.last().unwrap()["code"], 1009, "{closed:?}");
}

#[tokio::test]
async fn sockets_waiting_for_auth_have_their_own_cap_so_they_never_take_a_signed_in_apps_place() {
    let mut config = RelayConfig::built_in();
    config.limits.max_connections = 4;
    config.limits.max_awaiting_auth = 2;
    let relay = listen(config).await;
    // Two sockets without the header may wait for their `auth`; a third is turned away though the relay has room.
    let mut waiting = open(relay.addr, None).await.expect("first waiting");
    let _silent = open(relay.addr, None).await.expect("second waiting");
    match open(relay.addr, None).await {
        Err(tungstenite::Error::Http(response)) => {
            assert_eq!(response.status().as_u16(), 503);
            let body = String::from_utf8(response.body().clone().unwrap_or_default()).unwrap();
            assert!(body.contains("relay_busy"), "{body}");
        }
        other => panic!("expected 503, got {:?}", other.map(|_| "a socket")),
    }
    // An app with the header still gets in.
    let mut app = open(relay.addr, Some(&sign(&claims("s-wait-app")))).await.expect("signed-in app");
    assert_eq!(receive(&mut app).await["type"], "ready");

    // Once a waiting socket signs in, its place among the waiting is free again.
    send(&mut waiting, json!({"type": "auth", "seq": 1, "token": sign(&claims("s-wait-1"))})).await;
    assert_eq!(receive(&mut waiting).await["type"], "ready");
    let mut next = None;
    for _ in 0..50 {
        if let Ok(socket) = open(relay.addr, None).await {
            next = Some(socket);
            break;
        }
        tokio::time::sleep(std::time::Duration::from_millis(20)).await;
    }
    let mut next = next.expect("a waiting place came free");
    send(&mut next, json!({"type": "auth", "seq": 1, "token": sign(&claims("s-wait-2"))})).await;
    assert_eq!(receive(&mut next).await["type"], "ready");
}
