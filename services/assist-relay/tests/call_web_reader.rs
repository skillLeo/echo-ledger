//! A web page that follows a call: that it opens in the middle and shows everything, that it can only read, that nobody else
//! can, and that no word of the person's own rules reaches it. All words here are invented.

mod common;
mod hearing;

use std::net::SocketAddr;

use assist_relay::auth::AuthError;
use assist_relay::config::RelayConfig;
use assist_relay::hearing::ticket::CallSigner;
use assist_relay::hearing::{Refused, Until, Viewing};
use assist_relay::time::unix_now;
use common::{Listening, listen, receive};
use hearing::*;
use serde_json::{Value, json};
use tokio::io::{AsyncRead, AsyncReadExt, AsyncWrite, AsyncWriteExt};
use tokio::net::TcpStream;
use tokio::time::{Duration, Instant, sleep, timeout};
use tokio_tungstenite::tungstenite::Message;
use tokio_tungstenite::tungstenite::client::IntoClientRequest;

const WEBSITE: &str = "https://calls.test";
/// Stands in every place that no page may see.
const MARKER: &str = "MARKER";

/// The ticket of a page, field by field as the server writes it.
fn page_ticket(user: &str, workspace: &str, call: &str) -> Value {
    let now = unix_now();
    json!({"iss": "echoledger", "aud": "madad-view", "sub": user, "ws": workspace, "sid": call, "dev": "web", "rights": [],
        "role": "viewer", "iat": now, "exp": now + 900, "jti": "v-1"})
}

fn with(mut ticket: Value, field: &str, value: Value) -> Value {
    ticket[field] = value;
    ticket
}

fn mine() -> Value {
    page_ticket("user-1", "ws-1", "c-1")
}

fn sign(claims: &Value) -> String {
    signer().sign(claims)
}

/// A page: what it read so far, and from which message on it would ask again.
struct Page(Viewing);

/// What a page gets with one event.
#[derive(Debug, Clone, PartialEq)]
struct Event {
    id: Option<u64>,
    /// `end`, or nothing for a message of the call.
    name: Option<String>,
    data: Value,
}

fn event(text: &str) -> Event {
    let field = |name: &str| {
        let mut all = text.lines().filter_map(|line| line.strip_prefix(name));
        let first = all.next().map(str::to_owned);
        assert_eq!(all.next(), None, "one {name} in {text}");
        first
    };
    assert!(
        text.ends_with("\n\n") && text.trim_end().lines().count() <= 2,
        "{text:?}"
    );
    Event {
        id: field("id: ").map(|id| id.parse().unwrap()),
        name: field("event: "),
        data: serde_json::from_str(&field("data: ").unwrap()).unwrap(),
    }
}

impl Page {
    /// The next event. `None`: the answer is over.
    async fn next(&mut self) -> Option<Event> {
        loop {
            let bytes = timeout(SECOND * 60, self.0.next())
                .await
                .expect("a sign of life")?;
            let text = std::str::from_utf8(&bytes).unwrap();
            if !text.starts_with(':') {
                return Some(event(text));
            }
        }
    }

    /// All that is there already.
    async fn now(&mut self) -> Vec<Event> {
        let mut all = Vec::new();
        while let Ok(Some(bytes)) = timeout(Duration::from_millis(5), self.0.next()).await {
            all.push(event(std::str::from_utf8(&bytes).unwrap()));
        }
        all
    }

    /// The numbers and the ids of what is there, for a short look.
    async fn numbers(&mut self) -> Vec<(u64, Option<u64>)> {
        let all = self.now().await;
        all.iter()
            .map(|event| (event.data["seq"].as_u64().unwrap(), event.id))
            .collect()
    }

    /// The last thing it hears, and that the answer is over then.
    async fn end(&mut self) -> String {
        let last = self.next().await.expect("an end");
        assert_eq!(
            (last.id, last.name.as_deref()),
            (None, Some("end")),
            "{last:?}"
        );
        assert_eq!(self.next().await, None);
        last.data["code"].as_str().unwrap().to_owned()
    }
}

fn page(relay: &Relay, from: Option<u64>) -> Page {
    Page(relay.calls.view(&sign(&mine()), from).expect("a place"))
}

fn refused(relay: &Relay, ticket: &str) -> Refused {
    relay
        .calls
        .view(ticket, None)
        .map(|_| ())
        .expect_err("refused")
}

/// What the app hears about its pages.
fn viewers(count: usize, whole: bool) -> Value {
    json!({"type": "viewers", "call": "c_1", "count": count, "whole": whole})
}

fn snapshot(seq: u64, part: u64, last: bool, data: &Value) -> Value {
    let mut data = data.clone();
    (data["part"], data["last"], data["older"]) = (json!(part), json!(last), json!(0));
    json!({"v": 1, "seq": seq, "type": "call.snapshot", "call": "c_1", "at_ms": 0, "data": data})
}

async fn send<S: AsyncRead + AsyncWrite + Unpin>(app: &mut App<S>, message: &Value) {
    // In the order of the app, with the type before the content.
    let field = |name: &str| message[name].to_string();
    let text = format!(
        r#"{{"v":1,"seq":{},"type":{},"call":{},"at_ms":0,"data":{}}}"#,
        field("seq"),
        field("type"),
        field("call"),
        field("data"),
    );
    app.send(Message::Text(text.into())).await;
}

/// The app sends the whole call: `parts` parts, each with one line.
async fn whole<S: AsyncRead + AsyncWrite + Unpin>(app: &mut App<S>, parts: u64) {
    for part in 1..=parts {
        let lines =
            json!({"lines": [line(&format!("them-{part}"), part * 1_000, part * 1_000 + 900)]});
        send(app, &snapshot(app.seq, part, part == parts, &lines)).await;
    }
}

async fn says<S: AsyncRead + AsyncWrite + Unpin>(app: &mut App<S>, id: &str) {
    app.say("line.final", json!({"line": line(id, 1_000, 2_000)}))
        .await;
}

// ---- The way of a page ----

#[tokio::test(start_paused = true)]
async fn a_page_that_opens_in_the_middle_gets_the_whole_call_and_then_every_message() {
    let relay = relay();
    let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
    for id in ["them-1", "them-2", "me-1"] {
        says(&mut app, id).await;
    }
    assert_eq!(
        app.has_read().await,
        Vec::<Value>::new(),
        "without a page the app hears of none"
    );
    let opened = Instant::now();
    let mut page = page(&relay, None);
    assert_eq!(app.next().await, viewers(1, true));
    let first = snapshot(
        4,
        1,
        false,
        &json!({"lines": [line("them-1", 1_000, 2_000)], "say": null}),
    );
    let second = snapshot(
        4,
        2,
        true,
        &json!({"lines": [line("them-2", 1_000, 2_000)]}),
    );
    send(&mut app, &first).await;
    says(&mut app, "them-3").await;
    send(&mut app, &second).await;
    says(&mut app, "them-4").await;
    assert_eq!(app.has_read().await, Vec::<Value>::new());
    let got = page.now().await;
    assert!(opened.elapsed() < SECOND, "{:?}", opened.elapsed());
    // An event has a number when the page has everything up to there.
    let ids: Vec<Option<u64>> = got.iter().map(|event| event.id).collect();
    assert_eq!(ids, [None, None, Some(5), Some(6)]);
    assert_eq!(
        (&got[0].data, &got[2].data),
        (&first, &second),
        "word for word"
    );
    assert_eq!(got[1].data["data"]["line"], line("them-3", 1_000, 2_000));
    assert_eq!(
        (&got[3].data["seq"], &got[3].data["data"]["line"]["id"]),
        (&json!(6), &json!("them-4"))
    );
}

#[tokio::test(start_paused = true)]
async fn a_page_that_comes_back_with_the_next_number_goes_on_and_with_another_one_begins_again() {
    let relay = relay();
    let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
    // It is there from the first message on: nothing to ask for.
    let mut first = page(&relay, None);
    assert_eq!(app.next().await, viewers(1, true));
    whole(&mut app, 1).await;
    says(&mut app, "them-1").await;
    app.has_read().await;
    assert_eq!(first.numbers().await, [(1, Some(1)), (2, Some(2))]);
    drop(first);
    assert_eq!(app.stay(SECOND * 2).await, [viewers(0, false)]);
    let mut back = page(&relay, Some(3));
    assert_eq!(app.next().await, viewers(1, false), "nothing is missing");
    says(&mut app, "them-2").await;
    app.has_read().await;
    assert_eq!(back.numbers().await, [(3, Some(3))]);
    for from in [Some(1), Some(3), Some(5), Some(u64::MAX), Some(0), None] {
        drop(back);
        back = page(&relay, from);
        assert_eq!(app.next().await, viewers(1, true), "{from:?}");
        assert_eq!(back.now().await, [], "first the whole call");
        whole(&mut app, 2).await;
        app.has_read().await;
        assert_eq!(back.numbers().await, [(3, None), (3, Some(3))], "{from:?}");
    }
}

#[tokio::test(start_paused = true)]
async fn a_message_that_is_lost_brings_the_whole_call_again_and_one_that_comes_twice_nothing() {
    let relay = relay();
    let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
    let mut page = page(&relay, Some(2));
    assert_eq!(app.next().await, viewers(1, false));
    says(&mut app, "them-1").await;
    app.seq = 0;
    says(&mut app, "them-1").await;
    says(&mut app, "them-1").await;
    app.has_read().await;
    assert_eq!(page.numbers().await, [(2, Some(2))]);
    // Number 3 and 4 never came.
    app.seq = 4;
    says(&mut app, "them-2").await;
    assert_eq!(app.next().await, viewers(1, true));
    says(&mut app, "them-3").await;
    app.has_read().await;
    assert_eq!(page.now().await, [], "nothing with a hole in it");
    whole(&mut app, 3).await;
    says(&mut app, "them-4").await;
    app.has_read().await;
    assert_eq!(
        page.numbers().await,
        [(6, None), (6, None), (6, Some(6)), (7, Some(7))]
    );
    // A whole call that nobody asked for tells a page nothing new, and one with a hole in it is asked for again.
    whole(&mut app, 2).await;
    app.has_read().await;
    assert_eq!(page.now().await, []);
    app.seq = 9;
    whole(&mut app, 1).await;
    app.has_read().await;
    assert_eq!(
        page.numbers().await,
        [(9, Some(9))],
        "messages were lost before it"
    );
    app.seq = 11;
    says(&mut app, "them-5").await;
    // Not more often than every 2 seconds, however many are lost: it looks once a second.
    assert_eq!(app.stay(SECOND * 3).await, [viewers(1, true)]);
    send(&mut app, &snapshot(12, 1, false, &json!({"lines": []}))).await;
    send(&mut app, &snapshot(12, 3, true, &json!({"lines": []}))).await;
    assert_eq!(app.stay(SECOND * 3).await, [viewers(1, true)]);
    page.now().await;
    whole(&mut app, 1).await;
    app.has_read().await;
    assert_eq!(page.numbers().await, [(12, Some(12))]);
}

#[tokio::test(start_paused = true)]
async fn the_app_that_comes_back_and_the_next_record_hear_of_the_pages_too() {
    let relay = relay();
    let mine = ticket("user-1", "ws-1", "c-1");
    let mut app = relay.live(&mine).await;
    let mut page = page(&relay, Some(2));
    assert_eq!(app.next().await, viewers(1, false));
    drop(app);
    sleep(SECOND).await;
    // Its connection was cut. The page stays, and sees no difference.
    let mut app = relay.open(&number(2, mine)).await.unwrap();
    app.seq = 1;
    assert_eq!(app.next().await["resumed"], true);
    says(&mut app, "them-1").await;
    assert_eq!(app.next().await, viewers(1, false));
    app.has_read().await;
    assert_eq!(page.numbers().await, [(2, Some(2))]);
    // The recording was stopped and begun again: another record, counted from 1.
    (app.call, app.seq) = ("c_9".into(), 0);
    app.state("live", "on").await;
    says(&mut app, "them-1").await;
    app.has_read().await;
    let got = page.now().await;
    let names: Vec<_> = got
        .iter()
        .map(|event| (event.data["call"].as_str().unwrap(), event.id))
        .collect();
    assert_eq!(names, [("c_9", Some(1)), ("c_9", Some(2))]);
}

#[tokio::test(start_paused = true)]
async fn when_the_call_ends_its_page_hears_it_last() {
    let relay = relay();
    let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
    let mut page = page(&relay, Some(2));
    app.next().await;
    app.state("ended", "on").await;
    let last = page.next().await.unwrap();
    assert_eq!(
        (last.id, &last.data["data"]["state"]),
        (Some(2), &json!("ended"))
    );
    assert_eq!(page.end().await, "ended");
    assert_eq!(refused(&relay, &sign(&mine())), Refused::NotRunning);
    assert_eq!(relay.calls.bytes_for_pages(), 0);
}

#[tokio::test(start_paused = true)]
async fn an_app_that_does_not_know_the_question_is_asked_ten_times_and_the_page_let_go() {
    let relay = relay();
    let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
    let mut page = page(&relay, None);
    let asked = app.stay(SECOND * 40).await;
    assert_eq!(asked[..10], vec![viewers(1, true); 10]);
    assert_eq!(asked[10..], [viewers(0, false)]);
    assert_eq!(page.end().await, "not_sent");
}

#[tokio::test(start_paused = true)]
async fn a_page_gets_a_sign_of_life_every_15_seconds() {
    let relay = relay();
    let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
    let mut page = page(&relay, Some(2));
    app.next().await;
    for _ in 0..4 {
        let before = Instant::now();
        assert_eq!(page.0.next().await.unwrap(), ": \n\n");
        assert_eq!(before.elapsed().as_secs(), 15);
    }
}

// ---- What a page never gets ----

#[tokio::test(start_paused = true)]
async fn no_word_of_a_rule_and_nothing_of_a_job_or_a_ticket_reaches_a_page() {
    let relay = relay();
    let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
    let mut page = page(&relay, None);
    assert_eq!(app.next().await, viewers(1, true));
    let rule = json!({"kind": "rule", "rule_id": "rule-3", "text": MARKER});
    let private = json!({"id": "card-1", "check": 6, "level": "red", "title_key": "check.rule", "private": true, "vars": {"text": MARKER}, "proof": [rule], "say": MARKER});
    // Nobody marked these two, and they come from a rule all the same.
    let forgotten = json!({"id": "card-2", "check": 6, "level": "red", "title_key": "check.rule", "vars": {"text": MARKER}});
    let by_proof = json!({"id": "card-3", "check": 2, "level": "red", "title_key": "check.price_changed", "private": false, "vars": {"text": MARKER}, "proof": [rule]});
    let open = json!({"id": "card-4", "check": 1, "level": "amber", "title_key": "check.price_changed", "private": false, "vars": {"now": 4_000}, "proof": [{"kind": "call", "quote": "five"}]});
    send(
        &mut app,
        &snapshot(1, 1, false, &json!({"card": private, "lines": []})),
    )
    .await;
    send(
        &mut app,
        &snapshot(
            1,
            2,
            true,
            &json!({"card": by_proof, "agreed": {"items": [{"id": "ag-1", "deal": {"value": MARKER, "proof": [rule]}}]}, "say": {"text": MARKER, "sources": [rule]}, "lines": [{"id": "them-1", "meta": {"engine": MARKER}}]}),
        ),
    )
    .await;
    for card in [&private, &forgotten, &by_proof, &open] {
        app.say("check.card", json!({"card": card})).await;
    }
    app.say(
        "say.text",
        json!({"id": "say-1", "purpose": "answer", "text": MARKER, "sources": [rule]}),
    )
    .await;
    app.say("notes.private", json!({"text": MARKER})).await;
    app.say("ticket", json!({"token": format!("{MARKER}.not.a.ticket")}))
        .await;
    app.job("check", json!({"text": MARKER, "rules": [rule]}))
        .await;
    app.has_read().await;
    let got = page.now().await;
    let all = got
        .iter()
        .map(|event| event.data.to_string())
        .collect::<String>();
    assert!(
        !all.contains(MARKER) && !all.contains("rule-3") && !all.contains("rule_id"),
        "{all}"
    );
    let numbers: Vec<_> = got
        .iter()
        .map(|event| event.data["seq"].as_u64().unwrap())
        .collect();
    assert_eq!(
        numbers,
        [1, 1, 2, 3, 4, 5, 6, 7, 8],
        "no number is missing, and a job has none"
    );
    let level = |id: &str, check: u64, title: &str| json!({"id": id, "check": check, "level": "red", "title_key": title, "private": true});
    assert_eq!(
        got[2].data["data"]["card"],
        level("card-1", 6, "check.rule")
    );
    assert_eq!(
        got[3].data["data"]["card"],
        level("card-2", 6, "check.rule")
    );
    assert_eq!(
        got[4].data["data"]["card"],
        level("card-3", 2, "check.price_changed")
    );
    assert_eq!(got[5].data["data"]["card"], open, "an open card is whole");
    assert_eq!(
        (&got[6].data["type"], &got[6].data["data"]),
        (&json!("say.text"), &json!({})),
        "a sentence from a rule goes whole"
    );
    for hidden in &got[7..] {
        assert_eq!(
            (&hidden.data["type"], &hidden.data["data"]),
            (&json!("hidden"), &json!({}))
        );
    }
}

// ---- Who may read ----

#[tokio::test(start_paused = true)]
async fn only_the_person_of_the_call_reads_it_and_a_ticket_opens_one_door_only() {
    let relay = relay();
    let own = ticket("user-1", "ws-1", "c-1");
    let mut app = relay.live(&own).await;
    let now = unix_now();
    let wrong = Refused::Ticket(AuthError::WrongSession);
    // A good ticket of somebody else, for this call.
    assert_eq!(
        refused(&relay, &sign(&page_ticket("user-2", "ws-1", "c-1"))),
        wrong
    );
    assert_eq!(
        refused(&relay, &sign(&page_ticket("user-1", "ws-2", "c-1"))),
        wrong
    );
    assert_eq!(
        refused(&relay, &sign(&page_ticket("user-1", "ws-1", "c-2"))),
        Refused::NotRunning
    );
    let stranger = CallSigner::new("test-key", &[8; 32]).unwrap();
    for (what, token) in [
        ("the app's own ticket", signed(&own)),
        (
            "the app's, with the page's audience",
            sign(&with(
                serde_json::to_value(&own).unwrap(),
                "aud",
                json!("madad-view"),
            )),
        ),
        (
            "the page's, with the app's audience",
            sign(&with(mine(), "aud", json!("madad-call"))),
        ),
        ("no role", sign(&with(mine(), "role", Value::Null))),
        (
            "the phone's role",
            sign(&with(mine(), "role", json!("companion"))),
        ),
        (
            "another server",
            sign(&with(mine(), "iss", json!("somebody"))),
        ),
        (
            "over",
            sign(&with(
                with(mine(), "iat", json!(now - 900)),
                "exp",
                json!(now - 60),
            )),
        ),
        (
            "longer than 15 minutes",
            sign(&with(mine(), "exp", json!(now + 3_600))),
        ),
        (
            "a path for a call",
            sign(&with(mine(), "sid", json!("../c-1"))),
        ),
        ("another key", stranger.sign(&mine())),
        ("nothing", String::new()),
        ("no ticket", "abc".into()),
    ] {
        assert!(
            matches!(refused(&relay, &token), Refused::Ticket(_)),
            "{what}"
        );
    }
    // The page's ticket where the app connects, and where it brings a newer one.
    assert!(matches!(
        relay.calls.admit(&sign(&mine())),
        Err(Refused::Ticket(_))
    ));
    app.say(
        "ticket",
        json!({"token": sign(&with(mine(), "n", json!(5)))}),
    )
    .await;
    let said = app.next().await;
    assert_eq!(
        (&said["type"], &said["code"]),
        (&json!("error"), &json!("ticket_refused"))
    );
    assert_eq!(
        app.has_read().await,
        Vec::<Value>::new(),
        "and no page was ever there"
    );
}

#[tokio::test(start_paused = true)]
async fn a_page_ends_with_its_ticket_also_when_nothing_is_said() {
    let relay = relay();
    let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
    let short = with(mine(), "exp", json!(unix_now() + 100));
    let mut page = Page(relay.calls.view(&sign(&short), Some(2)).unwrap());
    let opened = Instant::now();
    let end = async {
        let end = page.end().await;
        (end, opened.elapsed().as_secs())
    };
    let ((end, lived), heard) = tokio::join!(end, app.stay(SECOND * 104));
    assert!(
        end == "ticket_over" && (98..=102).contains(&lived),
        "{end} after {lived} s"
    );
    assert_eq!(heard, [viewers(1, false), viewers(0, false)]);
}

#[tokio::test(start_paused = true)]
async fn when_the_server_stops_the_call_its_pages_end_and_the_tickets_from_before_open_nothing() {
    let relay = relay();
    let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
    let mut page = page(&relay, Some(2));
    app.next().await;
    // Signed before the stop, whatever second it is when the page shows it.
    let before = sign(&mine());
    let now = unix_now();
    relay.calls.stop("c-1", Until { n: 1, signed: now });
    let end = page.end().await;
    assert!(
        ["ticket_refused", "stopped"].contains(&end.as_str()),
        "{end}"
    );
    assert_eq!(refused(&relay, &before), Refused::Stopped);
    // The server gave out both again: it knew.
    let later = with(with(mine(), "iat", json!(now + 5)), "exp", json!(now + 300));
    assert_eq!(refused(&relay, &sign(&later)), Refused::NotRunning);
    let mut newer = number(2, ticket("user-1", "ws-1", "c-1"));
    newer.iat = now + 5;
    sleep(SECOND).await;
    let _app = relay.live(&newer).await;
    assert_eq!(refused(&relay, &before), Refused::Stopped);
    assert!(relay.calls.view(&sign(&later), None).is_ok());
}

// ---- What a page may cost ----

#[tokio::test(start_paused = true)]
async fn the_sixth_page_takes_the_place_of_the_oldest_and_the_app_hears_how_many_there_are() {
    let relay = relay();
    let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
    let mut pages = Vec::new();
    for count in 1..=5 {
        pages.push(page(&relay, Some(2)));
        assert_eq!(app.next().await, viewers(count, false));
    }
    pages.push(page(&relay, Some(2)));
    assert_eq!(pages.remove(0).end().await, "replaced");
    assert_eq!(app.has_read().await, Vec::<Value>::new(), "still five");
    says(&mut app, "them-1").await;
    app.has_read().await;
    for page in &mut pages {
        assert_eq!(page.numbers().await, [(2, Some(2))]);
    }
    pages.truncate(2);
    assert_eq!(app.stay(SECOND * 2).await, [viewers(2, false)]);
    pages.clear();
    assert_eq!(app.stay(SECOND * 2).await, [viewers(0, false)]);
    // Ten at once, then one a second: whoever opens and closes pages in a loop has to wait.
    let mut opened = 0;
    while let Ok(viewing) = relay.calls.view(&sign(&mine()), Some(3)) {
        drop(viewing);
        opened += 1;
        assert!(opened <= 12, "no end");
    }
    assert_eq!(refused(&relay, &sign(&mine())), Refused::TooSoon);
}

/// The app says `count` lines, and `quick` reads them. What the app hears meanwhile.
async fn talks<S: AsyncRead + AsyncWrite + Unpin>(
    app: &mut App<S>,
    count: usize,
    quick: &mut Page,
) -> Vec<Value> {
    let mut heard = Vec::new();
    for n in 1..=count {
        says(app, &format!("them-{n}")).await;
        if n % 50 == 0 {
            heard.extend(app.has_read().await);
            assert_eq!(quick.numbers().await.len(), 50);
        }
    }
    heard
}

#[tokio::test(start_paused = true)]
async fn a_page_that_stops_reading_is_let_go_with_its_bytes_and_the_others_and_the_call_go_on() {
    let relay = relay();
    let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
    // Nobody reads this one, and nobody closes it either.
    let mut slow = page(&relay, Some(2));
    let mut quick = page(&relay, Some(2));
    app.next().await;
    app.next().await;
    assert_eq!(talks(&mut app, 500, &mut quick).await, Vec::<Value>::new());
    let waits = relay.calls.bytes_for_pages();
    assert!(waits > 50_000, "{waits} bytes wait for the slow one");
    let heard = talks(&mut app, 50, &mut quick).await;
    assert_eq!(heard, [viewers(1, false)], "after 512 messages");
    assert_eq!(relay.calls.bytes_for_pages(), 0);
    assert_eq!(slow.end().await, "too_slow");

    // Another one has little that waits for it, and does not take it for 20 seconds.
    let from = app.seq + 1;
    let mut slow = page(&relay, Some(from));
    assert_eq!(app.next().await, viewers(2, false));
    says(&mut app, "me-1").await;
    assert_eq!(app.stay(SECOND * 18).await, Vec::<Value>::new());
    assert!(relay.calls.bytes_for_pages() > 0);
    assert_eq!(quick.numbers().await, [(from, Some(from))]);
    assert_eq!(app.stay(SECOND * 5).await, [viewers(1, false)]);
    assert_eq!(relay.calls.bytes_for_pages(), 0);
    assert_eq!(slow.end().await, "too_slow");
    // A call in which nobody speaks makes no page slow.
    assert_eq!(app.stay(SECOND * 60).await, Vec::<Value>::new());
    says(&mut app, "me-2").await;
    app.has_read().await;
    assert_eq!(
        quick.numbers().await.last(),
        Some(&(from + 1, Some(from + 1)))
    );
}

#[tokio::test(start_paused = true)]
async fn what_waits_for_a_call_s_pages_is_counted_once_and_the_slowest_makes_room() {
    let relay = relay();
    let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
    let mut pages: Vec<_> = (0..3).map(|_| page(&relay, None)).collect();
    while app.next().await != viewers(3, true) {}
    let lines = json!({"lines": [{"id": "them-1", "text": "w ".repeat(25_000)}]});
    for part in 1..=20 {
        send(&mut app, &snapshot(1, part, part == 20, &lines)).await;
    }
    app.has_read().await;
    let held = relay.calls.bytes_for_pages();
    assert!(
        (1_000_000..1_100_000).contains(&held),
        "{held} bytes for three pages"
    );
    // Two of them read on. The first one takes so little that more waits than one call may have.
    for page in &mut pages[1..] {
        assert_eq!(page.now().await.len(), 20);
    }
    let text = "w ".repeat(25_000);
    let (mut most, mut end) = (0, None);
    for n in 0..400 {
        app.say(
            "line.words",
            json!({"id": format!("them-{n}"), "text": text}),
        )
        .await;
        if n % 5 == 4 {
            app.stay(SECOND * 4).await;
            most = most.max(relay.calls.bytes_for_pages());
            for page in &mut pages[1..] {
                let got = page.now().await;
                let ends: Vec<_> = got.iter().filter(|event| event.name.is_some()).collect();
                assert_eq!((got.len(), ends.len()), (5, 0), "after {n}: {ends:?}");
            }
            if end.is_none() {
                let event = pages[0].next().await.expect("an event");
                end = event.name.is_some().then(|| event.data["code"].clone());
            }
        }
    }
    assert!(
        (7_000_000..=8 * 1024 * 1024).contains(&most),
        "{most} bytes"
    );
    assert_eq!(end, Some(json!("too_slow")));
    assert_eq!(relay.calls.bytes_for_pages(), 0);
}

#[tokio::test(start_paused = true)]
async fn a_long_call_goes_to_its_page_whole_and_a_job_behind_it_does_not_wait() {
    let relay = relay();
    let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
    app.sounds(madad_sound::Side::Them, 0, 4_000).await;
    app.has_read().await;
    sleep(SECOND * 5).await;
    let mut page = page(&relay, None);
    assert_eq!(app.next().await, viewers(1, true));
    let asked = Instant::now();
    let parts = 30;
    for part in 1..=parts {
        let lines = json!({"lines": [{"id": format!("them-{part}"), "text": "w ".repeat(25_000)}]});
        send(&mut app, &snapshot(1, part, part == parts, &lines)).await;
    }
    app.finish("them-1", 1_000, 3_000).await;
    let result = app.next().await;
    assert_eq!(
        (&result["type"], &result["line_id"]),
        (&json!("result"), &json!("them-1")),
        "{result}"
    );
    assert!(asked.elapsed() < SECOND, "{:?}", asked.elapsed());
    let got = page.now().await;
    assert_eq!(got.len(), 31);
    assert_eq!((got[29].id, got[30].id), (Some(1), Some(2)));
    assert_eq!(relay.calls.bytes_for_pages(), 0);
}

// ---- Over the network ----

fn with_calls() -> RelayConfig {
    let mut config = RelayConfig::built_in();
    config.calls.enabled = true;
    config.calls.keys = vec![signer().public()];
    config
}

/// The answer to one request, as far as it comes within `long`.
async fn ask(
    addr: SocketAddr,
    method: &str,
    path: &str,
    headers: &[(&str, &str)],
    long: Duration,
) -> String {
    let mut stream = TcpStream::connect(addr).await.unwrap();
    let headers: String = headers
        .iter()
        .map(|(name, value)| format!("{name}: {value}\r\n"))
        .collect();
    let request = format!(
        "{method} {path} HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n{headers}\r\n"
    );
    stream.write_all(request.as_bytes()).await.unwrap();
    let mut answer = Vec::new();
    let _ = timeout(long, stream.read_to_end(&mut answer)).await;
    String::from_utf8(answer).unwrap()
}

fn status(answer: &str) -> u16 {
    answer
        .split(' ')
        .nth(1)
        .and_then(|status| status.parse().ok())
        .unwrap_or(0)
}

/// Whether a script of our website may read this answer.
fn is_for(answer: &str, website: &str) -> bool {
    let head = answer.split("\r\n\r\n").next().unwrap().to_lowercase();
    let allowed: Vec<_> = head
        .lines()
        .filter(|line| line.starts_with("access-control-allow-origin:"))
        .collect();
    assert!(
        allowed.len() < 2 && !head.contains("access-control-allow-credentials"),
        "{head}"
    );
    allowed == [format!("access-control-allow-origin: {website}")]
}

async fn app_of(relay: &Listening) -> App<tokio_tungstenite::MaybeTlsStream<TcpStream>> {
    let mut request = format!("ws://{}/v1/call", relay.addr)
        .into_client_request()
        .unwrap();
    let token = signed(&ticket("user-1", "ws-1", "c-1"));
    request
        .headers_mut()
        .insert("authorization", format!("Bearer {token}").parse().unwrap());
    let (socket, _) = tokio_tungstenite::connect_async(request).await.unwrap();
    let mut app = App {
        socket,
        call: "c_1".into(),
        seq: 0,
        at_ms: 0,
        file: Vec::new(),
    };
    assert_eq!(app.next().await["type"], "ready");
    app.state("live", "on").await;
    app.has_read().await;
    app
}

const SHORT: Duration = Duration::from_millis(500);
const VIEW: &str = "/v1/call/view";

#[tokio::test]
async fn a_page_of_our_website_reads_the_call_and_every_other_one_gets_nothing() {
    let relay = listen(with_calls()).await;
    // The address of the server, with a path: the browser names only the website.
    relay
        .harness
        .state
        .calls
        .for_website(&format!("{WEBSITE}/api"));
    let mut app = app_of(&relay).await;
    let token = format!("Bearer {}", sign(&mine()));
    let auth = ("Authorization", token.as_str());

    let headers = [("Origin", WEBSITE), auth];
    let read = ask(relay.addr, "GET", "/v1/call/view?from=2", &headers, SHORT);
    let speak = async {
        assert_eq!(app.next().await, viewers(1, false));
        says(&mut app, "them-1").await;
        app.has_read().await;
    };
    let (answer, ()) = tokio::join!(read, speak);
    assert_eq!(status(&answer), 200, "{answer}");
    assert!(
        is_for(&answer, WEBSITE) && answer.contains("id: 2\ndata: {"),
        "{answer}"
    );
    let head = answer.split("\r\n\r\n").next().unwrap().to_lowercase();
    for line in [
        "content-type: text/event-stream; charset=utf-8",
        "cache-control: no-store",
        "x-accel-buffering: no",
        "vary: origin",
    ] {
        assert!(head.lines().any(|one| one == line), "{line} in {head}");
    }

    // The browser asks first.
    let asks = [
        ("Origin", WEBSITE),
        ("Access-Control-Request-Method", "GET"),
        ("Access-Control-Request-Headers", "authorization"),
    ];
    let answer = ask(relay.addr, "OPTIONS", VIEW, &asks, SHORT).await;
    assert!(
        status(&answer) == 204 && is_for(&answer, WEBSITE),
        "{answer}"
    );
    let head = answer.to_lowercase();
    assert!(
        head.contains("access-control-allow-methods: get\r\n")
            && head.contains("access-control-allow-headers: authorization\r\n"),
        "{head}"
    );

    // Another website, or none at all, with a good ticket. It hears nothing that a script could read.
    for (method, origin) in [
        ("GET", Some("https://calls.test.evil.test")),
        ("GET", Some("http://calls.test")),
        ("GET", Some("https://calls.test:8443")),
        ("GET", Some("null")),
        ("GET", Some("*")),
        ("GET", None),
        ("OPTIONS", Some("https://evil.test")),
        ("OPTIONS", None),
    ] {
        let mut headers = vec![auth];
        headers.extend(origin.map(|origin| ("Origin", origin)));
        let answer = ask(relay.addr, method, VIEW, &headers, SHORT).await;
        assert_eq!(status(&answer), 403, "{method} {origin:?}: {answer}");
        assert!(
            answer.contains("wrong_website") && !answer.to_lowercase().contains("access-control"),
            "{answer}"
        );
        assert!(!answer.contains("c_1"), "{answer}");
    }

    // It only reads.
    for method in ["POST", "PUT", "PATCH", "DELETE", "HEAD"] {
        let answer = ask(
            relay.addr,
            method,
            VIEW,
            &[("Origin", WEBSITE), auth],
            SHORT,
        )
        .await;
        assert_eq!(status(&answer), 405, "{method}: {answer}");
    }

    // The ticket stands in the header and nowhere else, and our website may read why it does not count.
    let app_ticket = format!("Bearer {}", signed(&ticket("user-1", "ws-1", "c-1")));
    let elsewhere = format!("Bearer {}", sign(&page_ticket("user-1", "ws-1", "c-7")));
    let in_address = format!("{VIEW}?token={0}&ticket={0}", sign(&mine()));
    for (path, headers, wanted, code) in [
        (VIEW, vec![("Origin", WEBSITE)], 401, "ticket_refused"),
        (
            in_address.as_str(),
            vec![("Origin", WEBSITE)],
            401,
            "ticket_refused",
        ),
        (
            VIEW,
            vec![("Origin", WEBSITE), ("Authorization", app_ticket.as_str())],
            401,
            "ticket_refused",
        ),
        (
            VIEW,
            vec![("Origin", WEBSITE), ("Authorization", elsewhere.as_str())],
            404,
            "not_running",
        ),
    ] {
        let answer = ask(relay.addr, "GET", path, &headers, SHORT).await;
        assert_eq!(status(&answer), wanted, "{answer}");
        assert!(
            is_for(&answer, WEBSITE) && answer.contains(code),
            "{answer}"
        );
    }

    // The page's ticket opens neither the app's address nor the one of the live answers.
    for path in ["/v1/call", "/v1/assist"] {
        let mut request = format!("ws://{}{path}", relay.addr)
            .into_client_request()
            .unwrap();
        request
            .headers_mut()
            .insert("authorization", token.parse().unwrap());
        match tokio_tungstenite::connect_async(request).await {
            Err(tokio_tungstenite::tungstenite::Error::Http(answer)) => {
                assert_eq!(answer.status(), 401, "{path}")
            }
            Ok((mut socket, _)) => {
                let said = receive(&mut socket).await;
                assert_ne!(said["type"], "ready", "{path}: {said}");
                let _ = socket.close(None).await;
            }
            Err(error) => panic!("{path}: {error}"),
        }
    }

    // All this time the call went on, and nothing of it came to the app but how many pages there are.
    says(&mut app, "them-2").await;
    let seen = app.has_read().await;
    assert!(
        seen.iter().all(|said| said["type"] == "viewers"),
        "{seen:?}"
    );
}

#[tokio::test]
async fn while_calls_are_off_or_no_website_is_known_there_is_nothing_to_read() {
    let token = format!("Bearer {}", sign(&mine()));
    let headers = [("Origin", WEBSITE), ("Authorization", token.as_str())];
    let off = listen(RelayConfig::built_in()).await;
    off.harness.state.calls.for_website(WEBSITE);
    let answer = ask(off.addr, "GET", VIEW, &headers, SHORT).await;
    let unknown = ask(off.addr, "GET", "/v1/no-such-address", &headers, SHORT).await;
    let undated = |answer: &str| {
        answer
            .lines()
            .filter(|line| !line.starts_with("date:"))
            .collect::<Vec<_>>()
            .join("\n")
    };
    assert_eq!(
        (status(&answer), undated(&answer)),
        (404, undated(&unknown))
    );
    let nowhere = listen(with_calls()).await;
    for website in ["", "not an address", "data:text/html,x"] {
        nowhere.harness.state.calls.for_website(website);
        for origin in [WEBSITE, "null", ""] {
            let headers = [("Origin", origin), ("Authorization", token.as_str())];
            assert_eq!(
                status(&ask(nowhere.addr, "GET", VIEW, &headers, SHORT).await),
                403,
                "{website:?} {origin:?}"
            );
        }
    }
}

#[tokio::test]
async fn a_connection_that_nobody_reads_is_cut_when_its_page_is_let_go() {
    let relay = listen(with_calls()).await;
    let calls = relay.harness.state.calls.clone();
    calls.for_website(WEBSITE);
    let mut app = app_of(&relay).await;
    let mut unread = TcpStream::connect(relay.addr).await.unwrap();
    let request = format!(
        "GET {VIEW} HTTP/1.1\r\nHost: localhost\r\nOrigin: {WEBSITE}\r\nAuthorization: Bearer {}\r\n\r\n",
        sign(&mine())
    );
    unread.write_all(request.as_bytes()).await.unwrap();
    assert_eq!(app.next().await, viewers(1, true));
    // More than the two ends of a connection keep for themselves, so that the relay waits for a reader.
    let lines = json!({"lines": [{"id": "them-1", "text": "w ".repeat(30_000)}]});
    for part in 1..=120 {
        send(&mut app, &snapshot(1, part, part == 120, &lines)).await;
    }
    app.has_read().await;
    assert!(
        calls.bytes_for_pages() > 1_000_000,
        "{} bytes wait",
        calls.bytes_for_pages()
    );
    assert_eq!(calls.pages(), 1);
    app.state("ended", "on").await;
    until("its connection is cut", || calls.pages() == 0).await;
    assert_eq!(calls.bytes_for_pages(), 0);
    // All it can still read is what was on its way. Then the line is dead.
    let mut rest = Vec::new();
    let read = timeout(SECOND * 10, unread.read_to_end(&mut rest))
        .await
        .expect("over");
    assert!(rest.len() < 7_000_000, "{read:?}: {} bytes", rest.len());
}
