//! The real client against a small server on this computer that answers as the company does, and not at all.

use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::{TcpListener, TcpStream};
use tokio::sync::oneshot;

use super::*;

const KEY: &str = "invented-key-for-this-test";

/// What the small server does with its one visitor.
#[derive(Clone, Copy)]
enum Way {
    /// This status and body.
    Says(u16, &'static str),
    /// Sends the visitor to another address.
    Elsewhere(&'static str),
    /// Closes in the middle of the body.
    Breaks,
    /// Takes the question and says nothing.
    Silent,
    /// More than 4 MB.
    Floods,
}

/// Its address, and the whole request it got.
async fn server(way: Way) -> (String, oneshot::Receiver<String>) {
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let address = format!("http://{}/v1/messages", listener.local_addr().unwrap());
    let (tell, asked) = oneshot::channel();
    tokio::spawn(async move {
        let (mut visitor, _) = listener.accept().await.unwrap();
        let request = request(&mut visitor).await;
        let _ = tell.send(request);
        let head = |status: u16, length: usize, more: &str| {
            format!("HTTP/1.1 {status} X\r\ncontent-type: application/json\r\ncontent-length: {length}\r\n{more}connection: close\r\n\r\n")
        };
        match way {
            Way::Says(status, body) => {
                let _ = visitor.write_all((head(status, body.len(), "") + body).as_bytes()).await;
            }
            Way::Elsewhere(to) => {
                let _ = visitor.write_all(head(307, 0, &format!("location: {to}\r\n")).as_bytes()).await;
            }
            Way::Breaks => {
                let _ = visitor.write_all((head(200, 500, "") + "{\"content\": [").as_bytes()).await;
            }
            Way::Silent => tokio::time::sleep(Duration::from_secs(60)).await,
            Way::Floods => {
                let _ = visitor.write_all(head(200, MOST_BYTES + 1, "").as_bytes()).await;
                let _ = visitor.write_all(&vec![b' '; MOST_BYTES + 1]).await;
            }
        }
        let _ = visitor.shutdown().await;
    });
    (address, asked)
}

async fn request(visitor: &mut TcpStream) -> String {
    let mut got = Vec::new();
    let mut part = [0_u8; 4096];
    loop {
        let n = visitor.read(&mut part).await.unwrap_or(0);
        got.extend_from_slice(&part[..n]);
        let text = String::from_utf8_lossy(&got).into_owned();
        let whole = text.split_once("\r\n\r\n").is_some_and(|(head, body)| {
            let length = head.lines().find_map(|l| l.to_lowercase().strip_prefix("content-length:").and_then(|n| n.trim().parse::<usize>().ok()));
            body.len() >= length.unwrap_or(0)
        });
        if n == 0 || whole {
            return text;
        }
    }
}

async fn ask(way: Way) -> (Result<Reply, NoConnection>, String) {
    let (address, asked) = server(way).await;
    let company = Company::at(KEY, address, false).unwrap();
    let reply = company.ask("{\"model\":\"m\"}".to_owned()).await;
    (reply, asked.await.unwrap_or_default())
}

#[tokio::test]
async fn it_sends_the_question_with_the_key_and_the_version_and_gives_back_the_answer() {
    let (reply, asked) = ask(Way::Says(200, "{\"ok\":1}")).await;
    assert_eq!(reply, Ok(Reply { status: 200, body: b"{\"ok\":1}".to_vec() }));
    let small = asked.to_lowercase();
    assert!(asked.starts_with("POST /v1/messages HTTP/1.1\r\n"), "{asked}");
    for line in [&format!("x-api-key: {KEY}"), "anthropic-version: 2026-10-21", "content-type: application/json"] {
        assert!(small.contains(&format!("{line}\r\n")), "{line} is missing");
    }
    assert!(asked.ends_with("\r\n\r\n{\"model\":\"m\"}"));
}

#[tokio::test]
async fn it_gives_back_an_error_status_as_it_is() {
    assert_eq!(ask(Way::Says(429, "{}")).await.0.map(|r| r.status), Ok(429));
    assert_eq!(ask(Way::Says(500, "")).await.0.map(|r| r.status), Ok(500));
}

/// The second server must never hear anything: neither from an answer that sends us there, nor from anything else.
#[tokio::test]
async fn it_never_goes_to_another_address() {
    let other = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let to: &'static str = Box::leak(format!("http://{}/v1/messages", other.local_addr().unwrap()).into_boxed_str());
    assert_eq!(ask(Way::Elsewhere(to)).await.0.map(|r| r.status), Ok(307));
    assert!(tokio::time::timeout(Duration::from_millis(300), other.accept()).await.is_err(), "somebody came to the other address");
}

#[tokio::test]
async fn a_broken_or_endless_answer_is_no_connection() {
    assert_eq!(ask(Way::Breaks).await.0, Err(NoConnection));
    assert_eq!(ask(Way::Floods).await.0, Err(NoConnection));
}

#[tokio::test]
async fn a_silent_server_is_left_after_six_seconds() {
    let start = std::time::Instant::now();
    assert_eq!(ask(Way::Silent).await.0, Err(NoConnection));
    let took = start.elapsed();
    assert!(took >= crate::LIMIT && took < crate::LIMIT + Duration::from_secs(3), "{took:?}");
}

#[test]
fn the_real_one_goes_to_the_company_over_https_only_and_shows_no_key() {
    let company = Company::new(KEY).unwrap();
    assert_eq!(company.address, "https://api.anthropic.com/v1/messages");
    assert_eq!(format!("{company:?}"), "Company");
    assert!(!format!("{:?}", company.key).contains(KEY));
    for bad in ["", "  ", "a\nb"] {
        assert!(Company::new(bad).is_none());
    }
}

#[tokio::test]
async fn the_real_one_refuses_an_address_without_https() {
    let (address, _asked) = server(Way::Says(200, "{}")).await;
    let company = Company::at(KEY, address, true).unwrap();
    assert_eq!(company.ask(String::new()).await, Err(NoConnection));
}

#[test]
fn an_answer_shows_only_its_size() {
    assert_eq!(format!("{:?}", Reply { status: 200, body: b"SECRET".to_vec() }), "Reply { status: 200, bytes: 6 }");
}
