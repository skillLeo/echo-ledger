//! The relay over a real socket: the health answer, the connection limit, and refusals before the upgrade.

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
    assert_eq!(
        body,
        json!({"status": "ok", "version": env!("CARGO_PKG_VERSION"), "contract": "1.10.5", "features": ["companion"]})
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
