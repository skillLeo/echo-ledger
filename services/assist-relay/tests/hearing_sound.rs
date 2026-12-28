//! The sound of a captioned call: who gets to it, how long it stays, how much of it there may be, and that none of it is
//! left anywhere. All sound and all words here are invented.
//!
//! Most tests drive the calls over a pipe with a clock the test moves. The last ones run the relay itself, on a real
//! socket, and look at what it leaves behind.

mod common;
mod hearing;

use std::collections::BTreeSet;
use std::io::{BufRead, BufReader, Read, Write};
use std::net::SocketAddr;
use std::path::{Path, PathBuf};
use std::process::{Child, Command, Stdio};
use std::time::Duration;

use assist_relay::auth::{AuthError, TokenSigner};
use assist_relay::config::{CallsConfig, DEFAULT_CONFIG, RelayConfig, Secret};
use assist_relay::hearing::lines::Word;
use assist_relay::hearing::ticket::{CallClaims, CallSigner, Right};
use assist_relay::hearing::{Refused, Until, Wire};
use assist_relay::internal::CALL_KEYS_PATH;
use assist_relay::time::unix_now;
use axum::http::Method;
use common::{SECRET, claims, companion_claims, harness, listen, listen_with, receive, sign};
use futures_util::SinkExt;
use hearing::*;
use madad_sound::frame::write;
use madad_sound::{Format, Packet, Side};
use serde_json::{Value, json};
use tokio::io::{AsyncReadExt, AsyncWriteExt, DuplexStream};
use tokio::net::TcpStream;
use tokio::time::{Instant, sleep, timeout_at};
use tokio_tungstenite::tungstenite::client::IntoClientRequest;
use tokio_tungstenite::tungstenite::protocol::Role;
use tokio_tungstenite::tungstenite::{self, Message};
use tokio_tungstenite::{MaybeTlsStream, WebSocketStream};

// ---- The way of one line ----

#[tokio::test(start_paused = true)]
async fn a_line_is_heard_again_when_its_job_comes_and_the_result_carries_its_exact_words_and_no_number_of_the_app()
 {
    let relay = relay();
    let mut app = relay.open(&ticket("user-1", "ws-1", "c-1")).await.unwrap();
    assert_eq!(
        app.next().await,
        json!({"type": "ready", "resumed": false, "rights": ALL, "sound": true, "piece": true, "sentences": "off", "looks": "off"}),
        "no record has a name yet, and this relay has no key for a model"
    );
    app.state("live", "on").await;
    app.sounds(Side::Them, 0, 4_000).await;
    // The line alone starts nothing: the app says with a job which lines it wants to have heard again.
    app.say("line.final", json!({"line": line("them-1", 1_000, 3_000)}))
        .await;
    assert_eq!(app.stay(SECOND * 2).await, Vec::<Value>::new());
    let mut job = second_ear("them-1", 1_000, 3_000);
    job["ear1"] = json!("soniox");
    app.job("second_ear", job).await;
    let got = app.next().await;
    assert_eq!(got, heard_again("c_1", "them-1"));
    for number in ["seq", "at_ms", "rev"] {
        assert!(got.get(number).is_none(), "{number} is the app's");
    }
    let asked = Got {
        side: Side::Them,
        line_ms: (1_000, 3_000),
        lang: Some("en".into()),
        ear1: Some("soniox".into()),
        text: words("them-1"),
        words: vec![Word {
            text: "seven".into(),
            start_ms: 1_000,
            end_ms: 3_000,
            conf: Some(0.71),
        }],
        facts: vec![json!({"id": "them-1/f1", "kind": "money", "value": 7000, "state": "held"})],
        from_ms: 700,
        to_ms: 3_300,
    };
    assert_eq!(relay.engine.got(), [asked], "with 0.3 s on both sides");

    // The sound of its end comes a little later than the line: the line waits for it.
    app.finish("them-2", 3_200, 4_000).await;
    assert_eq!(
        app.stay(Duration::from_millis(200)).await,
        Vec::<Value>::new()
    );
    app.sounds(Side::Them, 4_000, 4_400).await;
    assert_eq!(app.next().await, heard_again("c_1", "them-2"));

    // Nothing more came of my side, and a piece of theirs is missing: the app is told at once, and need not wait.
    app.finish("me-1", 1_000, 3_000).await;
    assert_eq!(
        app.next().await,
        result("c_1", "me-1", json!({"no_clip": "not_yet"}))
    );
    app.sounds(Side::Them, 5_000, 7_000).await;
    app.finish("them-3", 4_000, 5_500).await;
    assert_eq!(
        app.next().await,
        result("c_1", "them-3", json!({"no_clip": "gap"}))
    );
    app.finish("them-4", 5_000, 25_000).await;
    assert_eq!(
        app.next().await,
        result("c_1", "them-4", json!({"no_clip": "too_long"}))
    );
    assert_eq!(
        relay.engine.got().len(),
        2,
        "no clip was sent for a line that has none"
    );
}

#[tokio::test(start_paused = true)]
async fn an_engine_that_fails_or_hangs_costs_the_line_its_result_and_nothing_else() {
    for how in [How::Fails, How::Hangs] {
        let relay = relay_with(how, |_| {});
        let mut app = relay
            .live(&sound_only(ticket("user-1", "ws-1", "c-1")))
            .await;
        app.sounds(Side::Them, 0, 6_000).await;
        for n in 1..=4u64 {
            app.finish(&format!("them-{n}"), n * 1_000, n * 1_000 + 500)
                .await;
        }
        assert_eq!(
            app.stay(Duration::from_secs(20)).await,
            Vec::<Value>::new(),
            "{how:?}"
        );
        assert_eq!(
            relay.engine.got().len(),
            4,
            "{how:?}: a line that hangs gives its place back"
        );
        let ring: usize = pieces(Side::Them, 0, 6_000)
            .map(|piece| piece.len() - 10)
            .sum();
        assert_eq!(relay.held(), ring, "{how:?}: the clips are gone");
    }
}

#[tokio::test(start_paused = true)]
async fn a_line_that_is_taken_back_gives_its_clip_and_its_place_back_at_once() {
    let relay = relay_with(How::Hangs, |_| {});
    let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
    app.sounds(Side::Them, 0, 6_000).await;
    for n in 1..=4u64 {
        app.finish(&format!("them-{n}"), n * 1_000, n * 1_000 + 500)
            .await;
    }
    let moment = Duration::from_millis(100);
    assert_eq!(app.stay(moment).await, Vec::<Value>::new());
    assert_eq!(relay.engine.got().len(), 3, "three at a time");
    let gone = |n: u64| json!({"line_id": format!("them-{n}"), "reason": "echo"});
    app.say("line.gone", gone(2)).await;
    assert_eq!(app.stay(moment).await, Vec::<Value>::new());
    let got = relay.engine.got();
    assert_eq!((got.len(), got[3].line_ms), (4, (4_000, 4_500)));

    for n in [1, 3, 4] {
        app.say("line.gone", gone(n)).await;
    }
    let ring: usize = pieces(Side::Them, 0, 6_000)
        .map(|piece| piece.len() - 10)
        .sum();
    relay.holds(ring, moment).await;
}

#[tokio::test(start_paused = true)]
async fn an_engine_may_answer_once_more_and_the_line_after_it_does_not_wait_for_that() {
    let relay = relay_with(How::Twice, |_| {});
    let mut app = relay
        .live(&sound_only(ticket("user-1", "ws-1", "c-1")))
        .await;
    app.sounds(Side::Them, 0, 6_000).await;
    let started = Instant::now();
    for n in 1..=5u64 {
        app.finish(&format!("them-{n}"), n * 1_000 - 500, n * 1_000)
            .await;
    }
    let first = app.stay(SECOND).await;
    assert_eq!(
        (first.len(), relay.engine.got().len()),
        (5, 5),
        "three at a time, until each has its first answer"
    );
    // A line that is taken back gets no late answer.
    app.say("line.gone", json!({"line_id": "them-2", "reason": "echo"}))
        .await;
    let late = app.stay(SECOND * 5).await;
    let of = [1, 3, 4, 5].map(|n| heard_again("c_1", &format!("them-{n}")));
    assert_eq!(late, of);
    assert!(started.elapsed() < SECOND * 7);
    let ring: usize = pieces(Side::Them, 0, 6_000)
        .map(|piece| piece.len() - 10)
        .sum();
    assert_eq!(relay.held(), ring, "the clips are gone");
}

#[tokio::test(start_paused = true)]
async fn after_a_break_the_app_gives_its_jobs_again_and_gets_the_results_it_missed() {
    let relay = relay();
    let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
    app.sounds(Side::Them, 0, 6_000).await;
    app.finish("them-1", 1_000, 2_000).await;
    assert_eq!(app.next().await, heard_again("c_1", "them-1"));
    // The connection dies right after the job: its result comes while nobody is there.
    app.finish("them-2", 2_000, 3_000).await;
    drop(app);
    sleep(SECOND * 30).await;
    assert_eq!(relay.engine.got().len(), 2);

    let mut app = relay.open(&ticket("user-1", "ws-1", "c-1")).await.unwrap();
    assert_eq!(app.next().await["resumed"], true);
    app.state("live", "on").await;
    for _ in 0..50 {
        for (line_id, from_ms) in [("them-1", 1_000), ("them-2", 2_000)] {
            app.job("second_ear", second_ear(line_id, from_ms, from_ms + 1_000))
                .await;
        }
    }
    assert_eq!(
        app.stay(SECOND * 5).await,
        [heard_again("c_1", "them-1"), heard_again("c_1", "them-2")],
        "each once, however often the job comes"
    );
    assert_eq!(relay.engine.got().len(), 2, "nothing was heard twice");

    // A line that is taken back is not heard, though its job was on its way.
    app.say("line.final", json!({"line": line("them-3", 3_000, 4_000)}))
        .await;
    for line_id in ["them-2", "them-3"] {
        app.say("line.gone", json!({"line_id": line_id, "reason": "echo"}))
            .await;
        app.job("second_ear", second_ear(line_id, 3_000, 4_000))
            .await;
    }
    assert_eq!(app.stay(SECOND * 5).await, Vec::<Value>::new());
    assert_eq!(relay.engine.got().len(), 2);
}

#[tokio::test(start_paused = true)]
async fn a_job_this_relay_cannot_do_is_answered_at_once_and_an_unknown_one_is_left_alone() {
    let relay = relay();
    let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
    // The fact in it cannot be read.
    app.job("listen_again", json!({"line_id": "them-2", "fact_id": "them-2/f1", "round": 2, "side": "them", "lang": "en",
        "sound": [21_300, 22_100], "shown": "seven thousand", "fact": {"id": "them-2/f1"}})).await;
    assert_eq!(
        app.next().await,
        json!({"type": "not_here", "call": "c_1", "do": "listen_again", "line_id": "them-2", "fact_id": "them-2/f1", "round": 2})
    );
    app.job(
        "stop_listening",
        json!({"line_id": "them-2", "fact_id": "them-2/f1", "round": 2}),
    )
    .await;
    assert_eq!(
        app.stay(SECOND).await,
        Vec::<Value>::new(),
        "it is done, and there is nothing to say about it"
    );
    app.job(
        "translate",
        json!({"line_id": "me-1", "text": "seven thousand", "from": "en", "to": "ar", "keep": []}),
    )
    .await;
    assert_eq!(
        app.next().await,
        json!({"type": "not_here", "call": "c_1", "do": "translate", "line_id": "me-1"})
    );
    app.job("command", json!({"name": "say.skip"})).await;
    app.job("dance", json!(7)).await;
    assert_eq!(app.stay(SECOND * 5).await, Vec::<Value>::new());

    // 16 KiB of empty objects are not the facts of one line.
    let mut job = second_ear("them-1", 1_000, 2_000);
    job["facts"] = json!(vec![json!({}); 5_000]);
    app.job("second_ear", job).await;
    assert_eq!(
        app.next().await,
        json!({"type": "error", "call": "c_1", "code": "bad_job", "message": "This job is more than one line."})
    );
    app.sounds(Side::Them, 0, 4_000).await;
    app.job("second_ear", second_ear("them-1", 1_000, 2_000))
        .await;
    assert_eq!(app.next().await, heard_again("c_1", "them-1"));
}

#[tokio::test(start_paused = true)]
async fn a_message_of_a_later_contract_or_a_broken_one_never_stops_the_call() {
    let relay = relay();
    let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
    app.say("line.sparkles", json!({"line": 7})).await;
    app.say("check.card", json!({"card": {}})).await;
    assert_eq!(app.stay(SECOND).await, Vec::<Value>::new());
    for broken in [
        "seven thousand riyals",
        "{}",
        r#"{"type":"line.final","call":"c_1","at_ms":0,"data":{"line":{"id":"seven thousand"}}}"#,
    ] {
        app.send(Message::Text(broken.into())).await;
        let error = app.next().await;
        assert_eq!(
            (error["type"].as_str(), error["code"].as_str()),
            (Some("error"), Some("bad_message"))
        );
        assert!(
            !error.to_string().contains("seven"),
            "an error never quotes: {error}"
        );
        sleep(SECOND).await;
    }
    app.sound(b"seven thousand riyals").await;
    assert_eq!(app.next().await["code"], "bad_sound");
    app.sounds(Side::Them, 0, 2_000).await;
    app.finish("them-1", 500, 1_500).await;
    assert_eq!(app.next().await, heard_again("c_1", "them-1"));
}

/// One piece that says it starts at `start_ms`.
fn piece_at(side: Side, start_ms: u64, format: Format) -> Vec<u8> {
    let silence = [0; 640];
    let packet = if format == Format::Opus {
        &voice()[0][..]
    } else {
        &silence
    };
    let packets: Vec<Packet> = (0..5)
        .map(|_| Packet::new(format, packet).unwrap())
        .collect();
    write(side, start_ms, &packets).unwrap().as_ref().to_vec()
}

#[tokio::test(start_paused = true)]
async fn a_piece_that_says_it_starts_far_ahead_of_the_recording_is_left_out_and_nothing_else_is_lost()
 {
    let relay = relay();
    let mut app = relay
        .live(&sound_only(ticket("user-1", "ws-1", "c-1")))
        .await;
    app.sounds(Side::Them, 0, 4_000).await;
    app.stay(SECOND * 4).await;
    app.at_ms = 4_000;
    let held = relay.held();
    // 4 seconds have gone by: up to 14 seconds is what a slow connection may explain.
    for wrong in [14_100, 95_000, 4_000_000_000] {
        app.sound(&piece_at(Side::Them, wrong, Format::Opus)).await;
        app.sound(&piece_at(Side::Me, wrong, Format::Opus)).await;
    }
    app.finish("them-1", 1_000, 3_000).await;
    assert_eq!(app.next().await, heard_again("c_1", "them-1"));
    assert_eq!(relay.held(), held);
    app.sound(&piece_at(Side::Me, 13_900, Format::Opus)).await;
    app.stay(SECOND).await;
    assert!(relay.held() > held);

    // A relay that was started again in the middle of a call begins where the recording is, not at 0.
    let mut app = relay.open(&ticket("user-1", "ws-1", "c-2")).await.unwrap();
    app.next().await;
    app.at_ms = 1_800_000;
    app.state("live", "on").await;
    for start_ms in (1_798_000..1_802_000).step_by(100) {
        app.sound(&piece_at(Side::Them, start_ms, Format::Opus))
            .await;
    }
    app.finish("them-7", 1_798_500, 1_800_500).await;
    assert_eq!(app.next().await, heard_again("c_2", "them-7"));
}

#[tokio::test(start_paused = true)]
async fn an_app_whose_clock_stands_still_keeps_no_sound_for_longer_than_90_seconds() {
    let relay = relay();
    let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
    app.sounds(Side::Them, 0, 4_000).await;
    app.stay(Duration::from_millis(100)).await;
    let held = relay.held();
    for _ in 0..880 {
        app.sound(&piece_at(Side::Them, 3_900, Format::Opus)).await;
        sleep(Duration::from_millis(100)).await;
    }
    assert!(
        relay.held() < held,
        "the first seconds are gone after 88: {} of {held}",
        relay.held()
    );
    for _ in 0..30 {
        app.sound(&piece_at(Side::Them, 2_000, Format::Opus)).await;
        sleep(Duration::from_millis(100)).await;
    }
    assert!(
        relay.held() <= 1_000,
        "at most the piece that came just now: {}",
        relay.held()
    );
    app.finish("them-1", 1_000, 3_000).await;
    assert_eq!(app.next().await["data"], json!({"no_clip": "too_old"}));
}

#[tokio::test(start_paused = true)]
async fn plain_samples_are_no_sound_here() {
    let relay = relay();
    let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
    app.sound(&piece_at(Side::Them, 0, Format::Plain)).await;
    assert_eq!(app.next().await["code"], "bad_sound");
    assert_eq!(relay.held(), 0);
}

/// The other side sends nothing for a second and a half, and then a line begins: it was quiet. When the call could not take a
/// piece in between, nobody knows what was in it, and the first word of the line may be lost.
#[tokio::test(start_paused = true)]
async fn a_hole_with_a_piece_in_it_that_the_call_did_not_take_is_no_quiet() {
    for (broken, code) in [
        (None, None),
        (Some(b"seven thousand riyals".to_vec()), Some("bad_sound")),
        (Some(piece_at(Side::Them, 2_000, Format::Plain)), Some("bad_sound")),
        (Some(piece_at(Side::Them, 3_600_000, Format::Opus)), None),
    ] {
        let relay = relay();
        let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
        app.sounds(Side::Them, 0, 2_000).await;
        sleep(SECOND * 3 / 4).await;
        if let Some(broken) = &broken {
            app.sound(broken).await;
        }
        if let Some(code) = code {
            assert_eq!(app.next().await["code"], code);
        }
        sleep(SECOND * 3 / 4).await;
        app.sounds(Side::Them, 3_500, 5_500).await;
        app.finish("them-1", 3_510, 5_000).await;
        let answer = match broken {
            None => heard_again("c_1", "them-1"),
            Some(_) => result("c_1", "them-1", json!({"no_clip": "gap"})),
        };
        assert_eq!(app.next().await, answer, "{code:?}");
    }
}

/// Without captions the app throws its sound away. A line that begins when they are back may have lost its first word, also when
/// its first piece overtakes the news.
#[tokio::test(start_paused = true)]
async fn the_time_without_captions_is_no_quiet() {
    for is_overtaken in [false, true] {
        let relay = relay();
        let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
        app.sounds(Side::Them, 0, 2_000).await;
        let state = |captions: &str| json!({"contract": "1.1.0", "state": "live", "captions": captions, "checks": "on"});
        app.say("call.state", state("off")).await;
        sleep(SECOND * 3 / 2).await;
        let first_ms = if is_overtaken { 3_600 } else { 3_500 };
        app.sounds(Side::Them, 3_500, first_ms).await;
        app.say("call.state", state("on")).await;
        app.sounds(Side::Them, first_ms, 5_500).await;
        app.finish("them-1", 3_510, 5_000).await;
        assert_eq!(app.next().await, result("c_1", "them-1", json!({"no_clip": "gap"})), "{is_overtaken}");
    }
}

#[tokio::test(start_paused = true)]
async fn a_close_with_1000_ends_the_call_and_every_other_end_is_a_break() {
    use tokio_tungstenite::tungstenite::protocol::CloseFrame;
    for (code, calls) in [
        (Some(1000u16), 0),
        (Some(1001), 1),
        (Some(1012), 1),
        (None, 1),
    ] {
        let relay = relay();
        let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
        app.sounds(Side::Them, 0, 2_000).await;
        app.stay(SECOND).await;
        let frame = code.map(|code| CloseFrame {
            code: code.into(),
            reason: "".into(),
        });
        app.send(Message::Close(frame)).await;
        app.stay(SECOND).await;
        assert_eq!(
            (relay.calls.len(), relay.held() > 0),
            (calls, calls == 1),
            "{code:?}"
        );
    }
}

// ---- A ticket reaches only its own call ----

#[tokio::test(start_paused = true)]
async fn a_ticket_for_a_call_of_somebody_else_an_old_and_a_replaced_one_open_nothing() {
    let relay = relay();
    let newest = number(5, ticket("user-1", "ws-1", "c-1"));
    let mut app = relay.live(&newest).await;
    app.sounds(Side::Them, 0, 2_000).await;
    app.finish("them-1", 500, 1_500).await;
    assert_eq!(app.next().await["type"], "result");

    let now = unix_now();
    let refused = [
        (
            AuthError::WrongSession,
            number(9, ticket("user-1", "ws-2", "c-1")),
        ),
        (
            AuthError::WrongSession,
            number(9, ticket("user-2", "ws-1", "c-1")),
        ),
        (
            AuthError::WrongSession,
            CallClaims {
                dev: "their-phone".into(),
                ..number(9, newest.clone())
            },
        ),
        (
            AuthError::Expired,
            CallClaims {
                iat: now - 700,
                exp: now - 100,
                ..newest.clone()
            },
        ),
        (AuthError::Superseded, number(4, newest.clone())),
        (
            AuthError::Superseded,
            CallClaims {
                jti: "another".into(),
                ..newest.clone()
            },
        ),
        (
            AuthError::Audience,
            CallClaims {
                aud: "assist-relay".into(),
                ..newest.clone()
            },
        ),
        (
            AuthError::Audience,
            CallClaims {
                aud: "madad-view".into(),
                role: Some("viewer".into()),
                ..newest.clone()
            },
        ),
        (
            AuthError::Claims,
            CallClaims {
                ws: String::new(),
                ..newest.clone()
            },
        ),
    ];
    for (why, claims) in refused {
        let got = relay.open(&claims).await.map(|_| ()).unwrap_err();
        assert_eq!(got, Refused::Ticket(why));
        // What the app hears is the same for all of them.
        assert_eq!(
            (got.code(), got.message()),
            (
                "ticket_refused",
                "This ticket is not valid. Ask for a new one."
            )
        );
    }

    // The same at the last moment: the ticket was good when it was checked, and the call became somebody else's since.
    for claims in [
        ticket("user-1", "ws-2", "c-1"),
        ticket("user-2", "ws-1", "c-1"),
    ]
    .map(|claims| number(9, claims))
    {
        let (near, far) = tokio::io::duplex(1024);
        relay.calls.connect(claims, Wire::new(Box::new(far)));
        let socket = WebSocketStream::from_raw_socket(near, Role::Client, None).await;
        let mut stranger = App {
            socket,
            call: "c_1".into(),
            seq: 0,
            at_ms: 0,
            file: Vec::new(),
        };
        assert_eq!(
            stranger.next().await,
            json!({"type": "close", "code": 4401, "reason": "ticket_refused"})
        );
    }
    assert_eq!(relay.engine.got().len(), 1);
    assert_eq!(
        app.stay(SECOND).await,
        Vec::<Value>::new(),
        "the call itself noticed nothing"
    );
}

#[tokio::test(start_paused = true)]
async fn two_hundred_foreign_and_made_up_lines_get_one_answer_and_no_clip() {
    let relay = relay();
    let mut theirs = relay.live(&ticket("user-2", "ws-2", "c-2")).await;
    theirs.sounds(Side::Them, 0, 4_000).await;
    for n in 1..=3u64 {
        theirs
            .finish(&format!("them-{n}"), n * 1_000, n * 1_000 + 100)
            .await;
        assert_eq!(theirs.next().await["type"], "result");
    }
    let before = relay.engine.got();

    // My own call has no sound. them-1 to them-3 are lines of the other call, and their places have sound there.
    let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
    let (mut answers, mut errors) = (Vec::new(), BTreeSet::new());
    for round in 0..10u64 {
        for n in round * 10..round * 10 + 10 {
            let from_ms = (n % 3 + 1) * 1_000;
            let line_id = format!("them-{}", n + 1);
            app.job("second_ear", second_ear(&line_id, from_ms, from_ms + 100))
                .await;
            let no_id = ["c-2/them-1", "../c-2", "c-2"][n as usize % 3];
            let mut job = second_ear("them-1", 1_000, 1_100);
            job["line_id"] = json!(no_id);
            app.job("second_ear", job).await;
        }
        for answer in app.stay(Duration::from_millis(1_500)).await {
            if answer["type"] == "result" {
                answers.push(answer);
            } else {
                errors.insert(answer.to_string());
            }
        }
    }
    let same: Vec<Value> = (1..=100)
        .map(|n| result("c_1", &format!("them-{n}"), json!({"no_clip": "not_yet"})))
        .collect();
    assert_eq!(answers, same, "a line of the other call is no line here");
    let error = |code: &str, message: &str| {
        json!({"type": "error", "call": "c_1", "code": code, "message": message}).to_string()
    };
    let broken = error("bad_message", "This is not a message of the call.");
    assert_eq!(errors, BTreeSet::from([broken]));

    // The name of the other call's record, and one that nobody has: each is an empty record of my own call.
    let mut answers = BTreeSet::new();
    for name in ["c_2", "c_77"] {
        app.call = name.into();
        app.state("live", "on").await;
        app.finish("them-1", 1_000, 1_100).await;
        let answer = app.next().await;
        assert_eq!(answer["call"], name);
        answers.insert(answer["data"].to_string());
        app.say("line.gone", json!({"line_id": "them-1"})).await;
        app.state("live", "off").await;
        assert_eq!(app.stay(SECOND).await, Vec::<Value>::new());
    }
    assert_eq!(answers, BTreeSet::from([r#"{"no_clip":"not_yet"}"#.into()]));
    assert_eq!(relay.engine.got(), before, "no clip was sent");
    theirs.finish("them-4", 1_000, 2_000).await;
    assert_eq!(
        theirs.next().await,
        heard_again("c_2", "them-4"),
        "the other call still has its sound"
    );
}

// ---- The app names its record ----

/// The app takes a new name when the recording has to begin again after a fault. Times and ids of lines are the same again.
#[tokio::test(start_paused = true)]
async fn a_new_name_begins_a_new_record_and_nothing_of_the_one_before_comes_out() {
    let relay = relay_with(How::Twice, |_| {});
    let claims = ticket("user-1", "ws-1", "c-1");
    let mut app = relay.open(&claims).await.unwrap();
    app.next().await;
    // The first name is taken as it is: it has nothing to do with the name the server has for this call.
    let (first, second, third) = ("c_0b5e-first", "c_0b5e-second", "c_0b5e-third");
    app.call = first.into();
    app.state("live", "on").await;
    app.sounds(Side::Them, 0, 6_000).await;
    app.finish("them-1", 1_000, 2_000).await;
    assert_eq!(app.next().await, heard_again(first, "them-1"));

    // The engine has one more answer in 2 seconds, and another line still waits for its sound.
    app.finish("them-2", 5_000, 7_000).await;
    app.call = second.into();
    app.state("live", "on").await;
    assert_eq!(app.stay(SECOND * 5).await, Vec::<Value>::new());
    assert_eq!((relay.held(), relay.engine.got().len()), (0, 1));

    app.sounds(Side::Them, 0, 2_000).await;
    app.finish("them-1", 500, 1_500).await;
    let again = heard_again(second, "them-1");
    assert_eq!(app.stay(SECOND * 5).await, [again.clone(), again.clone()]);
    assert_eq!(relay.engine.got()[1].line_ms, (500, 1_500));

    // After a break the same name goes on with the same record.
    drop(app);
    let mut app = relay.open(&claims).await.unwrap();
    assert_eq!(app.next().await["call"], second);
    let held = relay.held();
    assert!(held > 0);
    // Before the app has said which record it is, nobody knows where its sound belongs.
    app.sounds(Side::Them, 2_000, 3_000).await;
    app.call = second.into();
    app.job("second_ear", second_ear("them-1", 500, 1_500))
        .await;
    assert_eq!(app.stay(SECOND).await, [again.clone(), again]);
    assert_eq!(relay.held(), held);

    // Another name after a break begins another record.
    drop(app);
    let mut app = relay.open(&claims).await.unwrap();
    app.next().await;
    app.call = third.into();
    app.state("live", "on").await;
    assert_eq!(app.stay(SECOND).await, Vec::<Value>::new());
    assert_eq!(relay.held(), 0);
}

#[tokio::test(start_paused = true)]
async fn the_21st_name_on_one_connection_ends_it() {
    let relay = relay();
    let claims = ticket("user-1", "ws-1", "c-1");
    let mut app = relay.live(&claims).await;
    for n in 2..=20 {
        app.call = format!("c_{n}");
        app.state("live", "on").await;
    }
    app.sounds(Side::Them, 0, 1_000).await;
    assert_eq!(app.stay(SECOND).await, Vec::<Value>::new());
    assert!(relay.held() > 0);
    // A name that was here before is a new record too.
    app.call = "c_1".into();
    app.state("live", "on").await;
    assert_eq!(
        app.stay(SECOND).await,
        [json!({"type": "close", "code": 1008, "reason": "too_much"})]
    );
    // The call waits for its app as after any other break.
    sleep(SECOND).await;
    let mut app = relay.live(&claims).await;
    app.sounds(Side::Them, 0, 2_000).await;
    app.finish("them-1", 500, 1_500).await;
    assert_eq!(app.next().await, heard_again("c_1", "them-1"));
}

#[tokio::test(start_paused = true)]
async fn a_new_name_gives_a_call_none_of_its_limits_back() {
    let relay = relay_with(How::Answers, |calls| calls.clip_secs_per_call = 3);
    let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
    app.sounds(Side::Them, 0, 3_000).await;
    app.finish("them-1", 1_000, 2_400).await;
    assert_eq!(app.next().await, heard_again("c_1", "them-1"));
    app.call = "c_2".into();
    app.state("live", "on").await;
    app.sounds(Side::Them, 0, 3_000).await;
    app.finish("them-1", 1_000, 2_400).await;
    let busy = result("c_2", "them-1", json!({"no_clip": "busy"}));
    assert_eq!(app.next().await, busy);

    // Its checks pause, and the next record hears it too.
    app.sounds(Side::Them, 3_000, 13_000).await;
    assert_eq!(app.next().await, paused("c_2", "too_much_sound"));
    app.call = "c_3".into();
    app.state("live", "on").await;
    app.sounds(Side::Me, 0, 1_000).await;
    assert_eq!(app.stay(SECOND).await, [paused("c_3", "too_much_sound")]);
    assert_eq!(relay.held(), 0);
}

#[tokio::test(start_paused = true)]
async fn a_newer_ticket_keeps_the_call_going_and_one_for_another_call_changes_nothing() {
    // Before the ticket: its time runs on the real clock.
    voice();
    let relay = relay();
    let first = CallClaims {
        iat: unix_now() - 60,
        exp: unix_now() + 60,
        ..number(2, ticket("user-1", "ws-1", "c-1"))
    };
    let mut app = relay.live(&first).await;
    app.sounds(Side::Them, 0, 1_000).await;
    for wrong in [
        number(3, ticket("user-2", "ws-1", "c-1")),
        number(3, ticket("user-1", "ws-2", "c-1")),
        number(3, ticket("user-1", "ws-1", "c-2")),
        CallClaims {
            dev: "their-phone".into(),
            ..number(3, first.clone())
        },
        number(1, first.clone()),
    ] {
        app.say("ticket", json!({"token": signed(&wrong)})).await;
        let error = app.next().await;
        assert_eq!(
            (error["type"].as_str(), error["code"].as_str()),
            (Some("error"), Some("ticket_refused"))
        );
        sleep(SECOND).await;
    }
    // Its time is over (with the 30 seconds clocks may differ): the sound goes, and the app is told to get a new one.
    let seen = app.stay(Duration::from_secs(100)).await;
    assert_eq!(
        seen,
        [json!({"type": "close", "code": 4401, "reason": "ticket_refused"})]
    );
    assert_eq!(relay.held(), 0);

    let mut app = relay.live(&first).await;
    app.say(
        "ticket",
        json!({"token": signed(&number(3, ticket("user-1", "ws-1", "c-1")))}),
    )
    .await;
    assert_eq!(
        app.next().await,
        json!({"type": "ticket", "call": "c_1", "rights": ALL, "sound": true})
    );
    app.sounds(Side::Them, 1_000, 2_000).await;
    assert_eq!(
        app.stay(Duration::from_secs(100)).await,
        Vec::<Value>::new()
    );
    assert_eq!(
        relay.open(&first).await.map(|_| ()).unwrap_err(),
        Refused::Ticket(AuthError::Superseded)
    );
}

// ---- A right that is not in the ticket is a no ----

#[tokio::test(start_paused = true)]
async fn a_ticket_that_names_no_right_is_refused_with_one_clear_message() {
    let relay = relay();
    for rights in [
        None,
        Some(&[][..]),
        Some(&["screen_help", "project_folder"][..]),
        Some(&["Ear2", "ear2 ", "listen_again", "*", "all"][..]),
    ] {
        let refused = relay
            .open(&with_rights(rights))
            .await
            .map(|_| ())
            .unwrap_err();
        assert_eq!(refused, Refused::NothingAllowed, "{rights:?}");
        assert_eq!(
            (refused.code(), refused.message()),
            ("not_allowed", "The checks are not part of this plan.")
        );
    }
    // A list that is no list is a broken ticket, not every right.
    let mut odd = serde_json::to_value(ticket("user-1", "ws-1", "c-1")).unwrap();
    odd["rights"] = json!("ear2");
    let odd = signer().sign(&odd);
    assert_eq!(
        relay.calls.admit(&odd).unwrap_err(),
        Refused::Ticket(AuthError::Claims)
    );
    assert!(relay.calls.is_empty());
}

/// Every line of our user for the second ear: the app hears of it in the first message and with each newer ticket, and the server can take it
/// back in the middle of a call.
#[tokio::test(start_paused = true)]
async fn the_app_hears_whether_all_lines_of_our_user_go_to_the_second_ear() {
    let relay = relay();
    let with = |n: u64, rights: &[&str]| CallClaims {
        rights: Some(rights.iter().map(|name| (*name).to_owned()).collect()),
        ..number(n, ticket("user-1", "ws-1", "c-2"))
    };
    let mut app = relay.open(&with(1, &["ear2", "ear2_me"])).await.unwrap();
    assert_eq!(app.next().await["rights"], json!(["ear2", "ear2_me"]));
    for (n, rights) in [(2, vec!["ear2"]), (3, vec!["ear2", "ear2_me"])] {
        app.say("ticket", json!({"token": signed(&with(n, &rights))})).await;
        assert_eq!(app.next().await["rights"], json!(rights), "ticket {n}");
    }
    relay.calls.take_right("c-2", up_to(3), "ear2_me");
    let told = app.next().await;
    assert_eq!((&told["type"], &told["rights"], &told["sound"]), (&json!("ticket"), &json!(["ear2"]), &json!(true)));
    // It was signed before that.
    app.say("ticket", json!({"token": signed(&with(3, &["ear2", "ear2_me"]))})).await;
    assert_eq!(app.next().await["rights"], json!(["ear2"]));
}

/// The relay says at once that nobody hears this line, so the app waits for nobody.
fn nobody_hears(line_id: &str) -> Value {
    result("c_1", line_id, json!({"no_clip": "no_ear"}))
}

#[tokio::test(start_paused = true)]
async fn each_right_that_is_missing_is_a_no_to_what_it_stands_for() {
    for missing in Right::ALL {
        let relay = relay();
        let named: Vec<&str> = ALL
            .into_iter()
            .filter(|name| *name != missing.as_str())
            .collect();
        let mut app = relay.open(&with_rights(Some(&named))).await.unwrap();
        let ready = app.next().await;
        assert_eq!(
            (&ready["rights"], &ready["sound"]),
            (&json!(named), &json!(true)),
            "{missing:?}"
        );
        app.state("live", "on").await;
        app.sounds(Side::Them, 0, 2_000).await;
        app.finish("them-1", 500, 1_500).await;
        let results = app.stay(SECOND * 5).await;
        let (clips, wanted) = match missing {
            Right::Ear2 => (0, nobody_hears("them-1")),
            _ => (1, heard_again("c_1", "them-1")),
        };
        assert_eq!(
            (results, relay.engine.got().len()),
            (vec![wanted], clips),
            "{missing:?}"
        );
    }
}

#[tokio::test(start_paused = true)]
async fn without_a_right_that_needs_sound_none_is_kept_and_the_app_hears_it_once() {
    let all = ["checks", "sentences", "web", "agreed"];
    for rights in [&all[..3], &all[..]] {
        let relay = relay();
        let mut app = relay.open(&with_rights(Some(rights))).await.unwrap();
        assert_eq!(app.next().await["sound"], false);
        app.state("live", "on").await;
        app.sounds(Side::Them, 0, 2_000).await;
        app.finish("them-1", 500, 1_500).await;
        let seen = app.stay(SECOND * 5).await;
        let message = "The checks are not part of this plan.";
        assert_eq!(
            seen,
            [
                json!({"type": "error", "call": "c_1", "code": "not_allowed", "message": message}),
                nobody_hears("them-1")
            ]
        );
        // The checks look back at the line, and what was agreed is found in its text. That is all this call keeps.
        let text = if rights.contains(&"agreed") { 1_000 } else { 0 };
        assert!(
            relay.held() <= kept("them-1") + text,
            "{} bytes",
            relay.held()
        );
        assert_eq!(relay.engine.got().len(), 0);
    }
}

#[tokio::test(start_paused = true)]
async fn a_right_that_the_next_ticket_leaves_out_ends_at_once() {
    let relay = relay_with(How::Hangs, |_| {});
    let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
    app.sounds(Side::Them, 0, 2_000).await;
    app.finish("them-1", 500, 1_500).await;
    app.stay(SECOND).await;
    assert_eq!(relay.engine.got().len(), 1);
    assert!(relay.held() > 0);
    app.say(
        "ticket",
        json!({"token": signed(&number(2, with_rights(Some(&["checks"]))))}),
    )
    .await;
    assert_eq!(
        app.next().await,
        json!({"type": "ticket", "call": "c_1", "rights": ["checks"], "sound": false})
    );
    assert_eq!(
        relay.held(),
        kept("them-1"),
        "the sound and the clip that was being heard are gone, the line is not"
    );
    app.sounds(Side::Them, 2_000, 3_000).await;
    assert_eq!(app.next().await["code"], "not_allowed");
    assert_eq!(relay.held(), kept("them-1"));
}

/// A line of our user in which nothing can hurt: it is heard again only with a right of its own.
fn plain(id: &str, from_ms: u64) -> Value {
    let mut job = second_ear(id, from_ms, from_ms + 500);
    job["words"][0]["conf"] = json!(0.97);
    job["facts"] = json!([]);
    job
}

const EAR2: &[&str] = &["ear2"];
const ALL_OF_ME: &[&str] = &["ear2", "ear2_me"];

fn no_ear(ids: &[&str]) -> Vec<Value> {
    ids.iter()
        .map(|id| result("c_1", id, json!({"no_clip": "no_ear"})))
        .collect()
}

/// The right to every line of our user goes while three lines are being heard and five wait. No engine gets one more of the plain ones, those
/// that have one let go of it, and the app is told of each. What can hurt and the other side go on.
#[tokio::test(start_paused = true)]
async fn plain_lines_that_wait_or_are_being_heard_end_with_their_right_and_the_others_go_on() {
    let relay = relay_with(How::Hangs, |_| {});
    let mut app = relay.live(&with_rights(Some(ALL_OF_ME))).await;
    app.sounds(Side::Me, 0, 8_000).await;
    app.sounds(Side::Them, 0, 8_000).await;
    for (n, job) in [
        plain("me-1", 500),
        second_ear("me-2", 1_000, 1_500),
        plain("me-3", 1_500),
        plain("me-4", 2_000),
        second_ear("me-5", 2_500, 3_000),
        plain("them-1", 3_000),
        // Its sound is still to come.
        plain("me-6", 9_000),
        plain("me-7", 3_500),
    ]
    .into_iter()
    .enumerate()
    {
        app.job("second_ear", job).await;
        assert_eq!(app.has_read().await, Vec::<Value>::new());
        assert_eq!(relay.engine.got().len(), (n + 1).min(3), "three at a time");
    }
    let next = number(2, with_rights(Some(EAR2)));
    app.say("ticket", json!({"token": signed(&next)})).await;
    assert_eq!(
        app.next().await,
        json!({"type": "ticket", "call": "c_1", "rights": EAR2, "sound": true})
    );
    let mut told = app.stay(Duration::from_millis(100)).await;
    told.sort_by_key(|result| result["line_id"].to_string());
    assert_eq!(told, no_ear(&["me-1", "me-3", "me-4", "me-6", "me-7"]));
    let heard: Vec<String> = relay.engine.got().into_iter().map(|got| got.text).collect();
    assert_eq!(heard, ["me-1", "me-2", "me-3", "me-5", "them-1"].map(words));

    // The sound that one of them waited for comes, and nothing happens. The right comes back, and a line is heard.
    app.sounds(Side::Me, 8_000, 10_000).await;
    assert_eq!(app.stay(SECOND).await, Vec::<Value>::new());
    assert_eq!(relay.engine.got().len(), 5);
    let next = number(3, with_rights(Some(ALL_OF_ME)));
    app.say("ticket", json!({"token": signed(&next)})).await;
    assert_eq!(app.next().await["type"], "ticket");
    app.say("line.gone", json!({"line_id": "me-2", "reason": "echo"}))
        .await;
    app.job("second_ear", plain("me-8", 5_000)).await;
    assert_eq!(app.stay(SECOND).await, Vec::<Value>::new());
    assert_eq!(relay.engine.got().last().unwrap().text, words("me-8"));
}

/// The connection is lost while a plain line waits for its turn. The app comes back with a ticket that does not allow such lines, knows
/// nothing of that yet, and asks again.
#[tokio::test(start_paused = true)]
async fn a_plain_line_that_waits_over_a_lost_connection_is_not_heard_when_the_right_is_gone() {
    let relay = relay_with(How::Hangs, |_| {});
    let mut app = relay.live(&with_rights(Some(ALL_OF_ME))).await;
    app.sounds(Side::Me, 0, 6_000).await;
    for n in 1..=3u64 {
        app.job("second_ear", second_ear(&format!("me-{n}"), n * 500, n * 500 + 500))
            .await;
    }
    app.job("second_ear", plain("me-4", 2_000)).await;
    app.job("second_ear", second_ear("me-5", 2_500, 3_000)).await;
    assert_eq!(app.has_read().await, Vec::<Value>::new());
    drop(app);
    sleep(Duration::from_millis(1_100)).await; // one connection a second

    let next = number(2, with_rights(Some(EAR2)));
    let mut app = relay.open(&next).await.unwrap();
    let ready = app.next().await;
    assert_eq!(
        (&ready["type"], &ready["resumed"]),
        (&json!("ready"), &json!(true)),
        "before any result"
    );
    app.state("live", "on").await;
    app.job("second_ear", plain("me-4", 2_000)).await;
    app.job("second_ear", second_ear("me-5", 2_500, 3_000)).await;
    assert_eq!(app.stay(SECOND).await, no_ear(&["me-4"]), "once, and nobody waits for a turn");
    // Whoever hangs gives its place back at last.
    assert_eq!(app.stay(SECOND * 60).await, Vec::<Value>::new());
    let heard: Vec<String> = relay.engine.got().into_iter().map(|got| got.text).collect();
    assert_eq!(heard, ["me-1", "me-2", "me-3", "me-5"].map(words));
}

// ---- The sound goes away ----

/// Sends 4 seconds of sound at the speed it is spoken, with a line from 1.0 to 3.0 s, and stays for `long` in all.
async fn four_seconds(app: &mut App<DuplexStream>, long: Duration) {
    let started = Instant::now();
    for piece in pieces(Side::Them, 0, 4_000) {
        sleep(Duration::from_millis(100)).await;
        app.sound(&piece).await;
    }
    let seen = app.stay(long - started.elapsed()).await;
    assert_eq!(seen, Vec::<Value>::new());
}

#[tokio::test(start_paused = true)]
async fn at_89_seconds_a_clip_works_and_at_91_it_is_too_old() {
    // The clip starts at 0.7 s, so it is 89 s old at 89.7 s.
    let relay = relay();
    let mut app = relay
        .live(&sound_only(ticket("user-1", "ws-1", "c-1")))
        .await;
    four_seconds(&mut app, Duration::from_millis(89_700)).await;
    app.finish("them-1", 1_000, 3_000).await;
    assert_eq!(app.next().await, heard_again("c_1", "them-1"));

    let mut app = relay
        .live(&sound_only(ticket("user-1", "ws-1", "c-2")))
        .await;
    four_seconds(&mut app, Duration::from_millis(91_700)).await;
    app.finish("them-1", 1_000, 3_000).await;
    assert_eq!(
        app.next().await,
        result("c_2", "them-1", json!({"no_clip": "too_old"}))
    );
    assert_eq!(relay.engine.got().len(), 1);

    // Nothing more came, so nothing is left once the last piece is 90 s old.
    relay.holds(0, SECOND * 4).await;
}

#[tokio::test(start_paused = true)]
async fn one_second_after_the_end_of_a_call_no_sound_is_held() {
    // An engine that hangs has a clip in its hands all the time.
    let ends = ["ended", "checks off", "switched off", "error"];
    for (end, agreed) in ends.into_iter().flat_map(|end| [(end, false), (end, true)]) {
        let how = if end == "error" {
            How::Breaks
        } else {
            How::Hangs
        };
        let relay = relay_with(how, |_| {});
        let claims = ticket("user-1", "ws-1", "c-1");
        let claims = if agreed { claims } else { sound_only(claims) };
        let mut app = relay.live(&claims).await;
        app.sounds(Side::Them, 0, 4_000).await;
        app.sounds(Side::Me, 0, 4_000).await;
        app.stay(Duration::from_millis(100)).await;
        assert!(relay.held() > 25_000, "{end}: {} bytes", relay.held());
        app.finish("them-1", 1_000, 3_000).await;
        match end {
            "ended" => app.state("ended", "on").await,
            "checks off" => app.state("live", "off").await,
            "switched off" => {
                let mut config = (*relay.config.get()).clone();
                config.calls.enabled = false;
                relay.config.set(config);
            }
            _ => {}
        }
        let seen = app.stay(SECOND).await;
        if agreed && end == "checks off" {
            // The call goes on, and with it its one line for the checks, the answers and what was agreed, and no sound.
            let text = kept("them-1") + 1..kept("them-1") + 1_000;
            assert!(text.contains(&relay.held()), "{} bytes", relay.held());
        } else {
            assert_eq!(relay.held(), 0, "{end}, agreed: {agreed}");
        }
        let last = seen.last().map(|last| {
            (
                last["type"].as_str().unwrap().to_owned(),
                last["reason"].clone(),
            )
        });
        match end {
            "ended" => assert_eq!(last, Some(("close".into(), json!("ended")))),
            "checks off" => assert_eq!(last, None, "the call itself goes on"),
            "switched off" => {
                assert_eq!(
                    (&seen[0]["type"], &seen[0]["message"]),
                    (&json!("checks"), &json!(PAUSED))
                );
                assert_eq!(last, Some(("close".into(), json!("switched_off"))));
            }
            _ => assert_eq!(last, Some(("gone".into(), Value::Null))),
        }
        assert_eq!(relay.calls.len(), usize::from(end == "checks off"), "{end}");
    }
}

#[tokio::test(start_paused = true)]
async fn a_lost_connection_keeps_the_call_for_120_seconds_and_100_dropped_calls_leave_nothing() {
    for agreed in [false, true] {
        let relay = relay_with(How::Hangs, |calls| calls.calls_per_user = 100);
        let started = Instant::now();
        for n in 0..100 {
            let claims = ticket("user-1", "ws-1", &format!("c-{n}"));
            let claims = if agreed { claims } else { sound_only(claims) };
            let mut app = relay.live(&claims).await;
            app.sounds(Side::Them, 0, 2_000).await;
            app.finish("them-1", 500, 1_500).await;
            app.stay(Duration::from_millis(50)).await;
        }
        assert_eq!(relay.calls.len(), 100);
        assert!(relay.held() > 100 * 10_000);
        sleep(SECOND * 60).await;
        assert_eq!(relay.calls.len(), 100, "the app may still come back");
        sleep((SECOND * 121).saturating_sub(started.elapsed())).await;
        // The text of its one line stays with a call until the call goes. Its sound does not.
        let text = if agreed {
            100 * (kept("them-1") + 1_000)
        } else {
            0
        };
        assert!(relay.held() <= text, "{} bytes", relay.held());
        sleep(SECOND * 6).await;
        assert_eq!((relay.calls.len(), relay.held()), (0, 0));
    }
}

#[tokio::test(start_paused = true)]
async fn a_recording_that_stands_still_sends_no_sound_and_keeps_the_last_only_for_its_last_line() {
    for state in ["paused", "after"] {
        let relay = relay();
        let mut app = relay
            .live(&sound_only(ticket("user-1", "ws-1", "c-1")))
            .await;
        app.sounds(Side::Them, 0, 4_000).await;
        app.state(state, "on").await;
        app.stay(SECOND).await;
        let held = relay.held();
        app.sounds(Side::Them, 4_000, 5_000).await;
        // The last line ends within 2 s, and is still heard.
        app.finish("them-1", 1_000, 3_800).await;
        assert_eq!(app.next().await, heard_again("c_1", "them-1"), "{state}");
        // Of one that ends right at the last sound nobody knows whether all of it is here: the app may have thrown a piece away.
        app.finish("them-3", 1_000, 3_900).await;
        assert_eq!(app.next().await, result("c_1", "them-3", json!({"no_clip": "not_yet"})), "{state}");
        assert_eq!(relay.held(), held, "{state}: no new sound is taken");
        app.stay(SECOND * 8).await;
        assert_eq!(relay.held(), 0, "{state}");
        // It goes on where it stopped.
        app.state("live", "on").await;
        app.sounds(Side::Them, 4_000, 6_000).await;
        app.finish("them-2", 4_100, 5_500).await;
        assert_eq!(app.next().await, heard_again("c_1", "them-2"), "{state}");
    }
}

#[tokio::test(start_paused = true)]
async fn before_the_app_has_said_that_the_checks_are_on_no_sound_is_taken() {
    let relay = relay();
    let mut app = relay.open(&ticket("user-1", "ws-1", "c-1")).await.unwrap();
    assert_eq!(app.next().await["type"], "ready");
    app.sounds(Side::Them, 0, 1_000).await;
    app.state("live", "paused").await;
    app.sounds(Side::Them, 1_000, 2_000).await;
    app.stay(SECOND).await;
    assert_eq!(relay.held(), 0);
}

// ---- Too much sound ----

#[tokio::test(start_paused = true)]
async fn a_side_that_sends_too_much_loses_its_checks_within_a_second_and_gets_them_back() {
    let relay = relay();
    let mut quiet = relay.live(&ticket("user-2", "ws-2", "c-2")).await;
    let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
    // Four times the speed of speech is allowed for a moment (what was kept while the connection was away), not on and on.
    let started = Instant::now();
    let mut told = None;
    for piece in pieces(Side::Them, 0, 60_000).chain(pieces(Side::Me, 0, 60_000)) {
        app.sound(&piece).await;
        told = app
            .next_until(Instant::now() + Duration::from_millis(1))
            .await;
        if told.is_some() {
            break;
        }
    }
    assert_eq!(told, Some(paused("c_1", "too_much_sound")));
    assert!(started.elapsed() < SECOND, "{:?}", started.elapsed());
    assert_eq!(relay.held(), 0);
    app.sounds(Side::Them, 60_000, 61_000).await;
    app.finish("them-1", 60_100, 60_500).await;

    // Another call beside it does not notice.
    quiet.sounds(Side::Them, 0, 2_000).await;
    quiet.finish("them-1", 500, 1_500).await;
    assert_eq!(quiet.next().await, heard_again("c_2", "them-1"));

    let seen = app.stay(SECOND * 12).await;
    let on = json!({"type": "checks", "call": "c_1", "state": "on", "code": "resumed", "message": "The checks are on again."});
    assert_eq!(seen, [on], "said once, and nothing was heard meanwhile");
    app.at_ms = 72_000;
    app.state("live", "on").await;
    app.sounds(Side::Them, 70_000, 72_000).await;
    app.finish("them-2", 70_500, 71_500).await;
    assert_eq!(app.next().await, heard_again("c_1", "them-2"));
}

/// The app keeps its checks paused until it hears that they are on. Those that need no sound go on without it.
#[tokio::test(start_paused = true)]
async fn a_pause_ends_also_when_the_ticket_has_lost_the_sound_meanwhile() {
    let second: usize = pieces(Side::Them, 0, 1_000)
        .map(|piece| piece.len() - 10)
        .sum();
    let relay = relay_with(How::Answers, |calls| calls.call_bytes = second * 5 / 2);
    let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
    app.sounds(Side::Them, 0, 3_000).await;
    assert_eq!(app.next().await, paused("c_1", "call_full"));

    let less = signed(&number(2, with_rights(Some(&["checks"]))));
    app.say("ticket", json!({"token": less})).await;
    assert_eq!(
        app.stay(SECOND * 12).await,
        [
            json!({"type": "ticket", "call": "c_1", "rights": ["checks"], "sound": false}),
            json!({"type": "checks", "call": "c_1", "state": "on", "code": "resumed", "message": "The checks are on again."}),
        ]
    );
}

#[tokio::test(start_paused = true)]
async fn a_call_holds_no_more_than_its_share_and_all_calls_no_more_than_the_ceiling() {
    let second: usize = pieces(Side::Them, 0, 1_000)
        .map(|piece| piece.len() - 10)
        .sum();
    // One call: 4 seconds fit, 5 do not.
    let relay = relay_with(How::Answers, |calls| calls.call_bytes = second * 9 / 2);
    let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
    app.sounds(Side::Them, 0, 4_000).await;
    assert_eq!(app.stay(SECOND).await, Vec::<Value>::new());
    app.sounds(Side::Them, 4_000, 5_000).await;
    assert_eq!(app.next().await, paused("c_1", "call_full"));
    assert_eq!(relay.held(), 0);

    // All calls: the one that comes over the edge loses its checks, the others keep theirs.
    let relay = relay_with(How::Answers, |calls| {
        calls.all_calls_bytes = second * 25 / 2;
        calls.call_bytes = second * 10;
    });
    let mut apps = Vec::new();
    for n in 1..=3 {
        let mut app = relay
            .live(&ticket(&format!("user-{n}"), "ws-1", &format!("c-{n}")))
            .await;
        app.sounds(Side::Them, 0, 4_000).await;
        assert_eq!(
            app.stay(Duration::from_millis(100)).await,
            Vec::<Value>::new()
        );
        apps.push(app);
    }
    let mut last = relay.live(&ticket("user-4", "ws-1", "c-4")).await;
    last.sounds(Side::Them, 0, 4_000).await;
    assert_eq!(last.next().await, paused("c_4", "relay_full"));
    assert!(relay.held() <= second * 25 / 2 && relay.held() > second * 11);
    // It stays so for as long as there is no room.
    assert_eq!(last.stay(SECOND * 30).await, Vec::<Value>::new());
    apps[0].state("ended", "on").await;
    assert_eq!(last.next().await["state"], "on");
}

#[tokio::test(start_paused = true)]
async fn a_person_has_three_calls_at_once_and_one_that_lost_its_app_makes_room() {
    let relay = relay();
    let mut apps = Vec::new();
    for n in 1..=3 {
        apps.push(
            relay
                .live(&ticket("user-1", &format!("ws-{n}"), &format!("c-{n}")))
                .await,
        );
    }
    let fourth = ticket("user-1", "ws-1", "c-4");
    assert_eq!(
        relay.open(&fourth).await.map(|_| ()).unwrap_err(),
        Refused::TooManyCalls
    );
    assert_eq!(Refused::TooManyCalls.message(), PAUSED);
    relay.live(&ticket("user-2", "ws-1", "c-5")).await;
    // The same call again is not another one.
    sleep(SECOND).await;
    apps[1] = relay.live(&ticket("user-1", "ws-2", "c-2")).await;

    apps[0].sounds(Side::Them, 0, 1_000).await;
    sleep(SECOND).await;
    assert!(relay.held() > 0);
    apps.remove(0);
    sleep(SECOND).await;
    let mut fourth = relay.live(&fourth).await;
    fourth.stay(SECOND).await;
    assert_eq!(relay.held(), 0, "the waiting call went with its sound");
}

#[tokio::test(start_paused = true)]
async fn a_call_that_finds_no_place_gets_its_checks_when_one_is_free() {
    let relay = relay_with(How::Answers, |calls| calls.max_calls = 1);
    let mut first = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
    let second = ticket("user-2", "ws-1", "c-2");
    // Its app asks again and again.
    for _ in 0..3 {
        let refused = relay.open(&second).await.map(|_| ()).unwrap_err();
        assert_eq!((refused, refused.code()), (Refused::Busy, "relay_busy"));
        assert_eq!(relay.calls.len(), 1, "nothing is kept of it");
        first.stay(SECOND * 4).await;
    }
    first.state("ended", "on").await;
    first.until_close().await;
    let mut app = relay.live(&second).await;
    app.sounds(Side::Them, 0, 4_000).await;
    app.finish("them-1", 1_000, 3_000).await;
    assert_eq!(app.next().await, heard_again("c_2", "them-1"));
}

// ---- The lines that the checks look back at ----

/// Lines `from` to `to` of a call, four seconds each, without their sound. Gives what the app heard meanwhile.
async fn talks(app: &mut App<DuplexStream>, lines: std::ops::Range<u64>) -> Vec<Value> {
    let mut seen = Vec::new();
    for n in lines {
        app.at_ms = n * 4_000;
        let line = line(&format!("them-{n}"), app.at_ms, app.at_ms + 2_000);
        app.say("line.final", json!({"line": line})).await;
        seen.extend(app.has_read().await);
    }
    seen
}

/// What the lines of [`talks`] count for.
fn all_kept(lines: std::ops::Range<u64>) -> usize {
    lines.map(|n| kept(&format!("them-{n}"))).sum()
}

#[tokio::test(start_paused = true)]
async fn the_lines_of_the_checks_count_in_the_memory_of_the_relay() {
    let relay = relay();
    let claims = with_rights(Some(&["ear2", "checks"]));
    let mut app = relay.live(&claims).await;
    assert_eq!(talks(&mut app, 0..10).await, Vec::<Value>::new());
    assert_eq!(relay.held(), all_kept(0..10));
    // A longer one counts for what it takes.
    let mut long = line("them-10", 40_000, 42_000);
    let text = "seven thousand riyals ".repeat(200);
    (long["heard"], long["shown"]) = (json!({"text": text}), json!({"text": text, "from": "ear1"}));
    app.say("line.final", json!({"line": long})).await;
    app.has_read().await;
    assert!(relay.held() > all_kept(0..10) + 6 * text.len());
    // It goes, and so do the others, with the line, the record, the right and the call.
    let gone = json!({"line_id": "them-10", "reason": "echo"});
    app.say("line.gone", gone).await;
    app.has_read().await;
    assert_eq!(relay.held(), all_kept(0..10));
    app.call = "c_2".into();
    app.state("live", "on").await;
    app.has_read().await;
    assert_eq!(relay.held(), 0, "another record");
    talks(&mut app, 0..3).await;
    assert_eq!(relay.held(), all_kept(0..3));
    let without = number(2, with_rights(Some(&["ear2"])));
    app.say("ticket", json!({"token": signed(&without)})).await;
    app.has_read().await;
    assert_eq!(relay.held(), 0, "a ticket without the checks");
    let again = number(3, claims);
    app.say("ticket", json!({"token": signed(&again)})).await;
    talks(&mut app, 3..5).await;
    assert_eq!(relay.held(), all_kept(3..5));
    app.state("ended", "on").await;
    app.until_close().await;
    assert_eq!((relay.held(), relay.calls.len()), (0, 0));
}

#[tokio::test(start_paused = true)]
async fn a_call_with_more_lines_than_its_room_forgets_the_oldest_and_keeps_its_checks() {
    let relay = relay_with(How::Answers, |calls| calls.call_lines_bytes = 20 * LINE);
    let mut app = relay.live(&with_rights(Some(&["ear2", "checks"]))).await;
    let mut seen = Vec::new();
    for n in 0..100 {
        seen.extend(talks(&mut app, n..n + 1).await);
        let most = 20.min(usize::try_from(n).unwrap() + 1);
        // The words that an answer may stand on have a room of their own.
        let of_answers: usize = (0..=n).map(|n| kept(&format!("them-{n}")) - LINE).sum();
        let of_checks = relay.held() - of_answers;
        assert!(of_checks <= most * LINE, "{n}: {of_checks}");
        assert!(of_checks >= most.min(16) * LINE, "{n}: {of_checks}");
    }
    assert_eq!(seen, Vec::<Value>::new(), "no pause");
}

#[tokio::test(start_paused = true)]
async fn in_a_relay_that_is_nearly_full_a_long_call_forgets_its_oldest_lines_and_nobody_loses_the_checks()
 {
    // Room for the 1 MB of lines that a call always keeps, and for a little more.
    const ALL: usize = 1_500_000;
    let relay = relay_with(How::Answers, |calls| calls.all_calls_bytes = ALL);
    let rights = with_rights(Some(&["ear2", "checks"]));
    let short = CallClaims {
        sub: "user-2".into(),
        sid: "c-2".into(),
        ..rights.clone()
    };
    let (mut long, mut short) = (relay.live(&rights).await, relay.live(&short).await);
    let mut seen = talks(&mut short, 0..20).await;
    for n in 0..80 {
        seen.extend(talks(&mut long, n * 10..n * 10 + 10).await);
        assert!(relay.held() <= ALL / 10 * 9, "{n}: {}", relay.held());
    }
    seen.extend(talks(&mut short, 20..30).await);
    short.sounds(Side::Them, 120_000, 124_000).await;
    short.finish("them-30", 121_000, 123_000).await;
    assert_eq!(short.next().await["line_id"], "them-30");
    assert_eq!(seen, Vec::<Value>::new(), "no pause");
    long.state("ended", "on").await;
    long.until_close().await;
    let sound: usize = pieces(Side::Them, 120_000, 124_000)
        .map(|piece| piece.len() - 10)
        .sum();
    assert_eq!(
        relay.held(),
        all_kept(0..31) + sound,
        "the short call has all its lines"
    );
}

/// Nobody speaks in it, so none of its lines changes. It gives the room back all the same when the others need it.
#[tokio::test(start_paused = true)]
async fn a_long_call_that_is_quiet_now_gives_its_oldest_lines_for_the_others() {
    const ALL: usize = 2_000_000;
    let relay = relay_with(How::Answers, |calls| calls.all_calls_bytes = ALL);
    let rights = with_rights(Some(&["ear2", "checks"]));
    let other = CallClaims {
        sub: "user-2".into(),
        sid: "c-2".into(),
        ..rights.clone()
    };
    let (mut quiet, mut other) = (relay.live(&rights).await, relay.live(&other).await);
    let mut seen = talks(&mut quiet, 0..500).await;
    assert_eq!(relay.held(), all_kept(0..500));
    // The other one never has more than the 1 MB that every call keeps. A quiet call looks whether it is in the way each time it
    // wakes: at the latest with its next ping, 20 seconds later. The last tenth of the room is for that time.
    let mut waits = 0;
    for n in 0..25 {
        seen.extend(talks(&mut other, n * 10..n * 10 + 10).await);
        seen.extend(quiet.stay(SECOND).await);
        assert!(relay.held() <= ALL, "{n}: {}", relay.held());
        let is_over = relay.held() > ALL / 10 * 9;
        waits = if is_over { waits + 1 } else { 0 };
        assert!(waits <= 20, "{n}: {}", relay.held());
    }
    seen.extend(quiet.stay(SECOND * 20).await);
    assert!(relay.held() <= ALL / 10 * 9, "{}", relay.held());
    assert_eq!(seen, Vec::<Value>::new(), "no pause");
    quiet.state("ended", "on").await;
    quiet.until_close().await;
    // The checks have each line of the other one. For its answers a line without a price stays two minutes at least.
    let least = 250 * LINE + all_kept(220..250) - 30 * LINE;
    assert!(
        (least..=all_kept(0..250)).contains(&relay.held()),
        "the other one has all its lines: {}",
        relay.held()
    );
}

#[tokio::test(start_paused = true)]
async fn a_job_for_every_line_of_a_long_call_ends_in_busy_and_not_in_more_cost() {
    // The clip of each line is 2 seconds long.
    async fn heard(app: &mut App<DuplexStream>, lines: std::ops::Range<u64>) -> usize {
        let mut heard = 0;
        for n in lines {
            let id = format!("them-{n}");
            app.finish(&id, 1_000, 2_400).await;
            let answer = app.next().await;
            if answer == heard_again(&app.call, &id) {
                heard += 1;
            } else {
                assert_eq!(answer, result(&app.call, &id, json!({"no_clip": "busy"})));
            }
        }
        heard
    }

    // At once: 90 seconds of clips, then as fast as two people talk.
    let relay = relay();
    let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
    app.sounds(Side::Them, 0, 4_000).await;
    assert_eq!(heard(&mut app, 0..100).await, 45);
    app.stay(SECOND * 8).await;
    assert_eq!(heard(&mut app, 100..200).await, 6);

    // In all: what one call may cost. It goes on without, and does not start again when it ends and comes back.
    let relay = relay_with(How::Answers, |calls| calls.clip_secs_per_call = 60);
    for start in [true, false] {
        let mut app = relay.live(&ticket("user-1", "ws-1", "c-1")).await;
        app.sounds(Side::Them, 0, 4_000).await;
        assert_eq!(heard(&mut app, 0..100).await, if start { 30 } else { 0 });
        app.stay(SECOND * 60).await;
        app.sounds(Side::Them, 60_000, 61_000).await;
        assert_eq!(heard(&mut app, 100..150).await, 0);
        app.state("ended", "on").await;
        app.stay(SECOND).await;
        assert!(relay.calls.is_empty());
    }
    assert_eq!(relay.engine.got().len(), 30);
}

/// As dense as a real call of 27 December 2026 that was never quiet: 13 lines a minute. With its early starts and what was
/// listened to again it had 89 seconds of clips a minute cut; here the lines are so long that they alone make as many. Its
/// second ear ended after two hours. Here a call of four hours goes on for a twelfth of its time, with a twelfth of the seconds
/// that a call may have: a test of all of it would do nothing but cut clips for minutes. This engine costs nothing: how long the
/// money of a call lasts is another question (`call_money.rs`).
#[tokio::test(start_paused = true)]
async fn the_clips_of_a_dense_call_of_four_hours_last_to_its_last_minute() {
    const PART: u64 = 12;
    const MINUTES: u64 = 4 * 60 / PART;
    const LINES_A_MINUTE: u64 = 13;
    let relay = relay_with(How::Answers, |calls| calls.clip_secs_per_call /= PART);
    let mut claims = ticket("user-1", "ws-1", "c-1");
    let mut app = relay.live(&claims).await;
    let (mut heard, mut others) = (0, Vec::new());
    for minute in 0..MINUTES {
        let from_ms = minute * 60_000;
        // The lines of one minute have the same sound: only the seconds of their clips count here.
        for side in [Side::Me, Side::Them] {
            app.sounds(side, from_ms, from_ms + 7_000).await;
        }
        if minute % 9 == 5 {
            claims = number(claims.n + 1, ticket("user-1", "ws-1", "c-1"));
            app.say("ticket", json!({"token": signed(&claims)})).await;
        }
        for n in 0..LINES_A_MINUTE {
            let side = if n % 2 == 0 { "me" } else { "them" };
            let id = format!("{side}-{}", minute * LINES_A_MINUTE + n);
            app.at_ms = from_ms + 7_000 + n * 60_000 / LINES_A_MINUTE;
            app.finish(&id, from_ms + 300, from_ms + 6_600).await;
            for message in app.stay(SECOND * 60 / LINES_A_MINUTE as u32).await {
                match message["line_id"].as_str() {
                    Some(id) if message == heard_again("c_1", id) => heard += 1,
                    _ if message["type"] == "ticket" => {}
                    _ => others.push((minute, message)),
                }
            }
        }
    }
    let clips = relay.engine.got();
    let cut_ms: u64 = clips.iter().map(|got| got.to_ms - got.from_ms).sum();
    assert_eq!(
        (others.first(), others.len(), heard),
        (None, 0, MINUTES * LINES_A_MINUTE)
    );
    assert_eq!(cut_ms / 1_000 / MINUTES, 89, "seconds a minute, as in that call");
}

/// First ordinary words, last prices. Then the app hears that the checks of this call are used up: once, and nothing brings
/// them back.
#[tokio::test(start_paused = true)]
async fn a_call_that_has_had_its_clips_ends_with_its_prices_and_says_so_once() {
    let used_up = |call: &str| {
        json!({"type": "checks", "call": call, "state": "paused", "code": "no_money",
               "message": "The checks for this call are used up. Captions continue."})
    };
    let no_clip = |call: &str, id: &str, why: &str| result(call, id, json!({"no_clip": why}));
    let relay = relay_with(How::Answers, |calls| calls.clip_secs_per_call = 100);
    let claims = ticket("user-1", "ws-1", "c-1");
    let mut app = relay.live(&claims).await;
    app.sounds(Side::Them, 0, 4_000).await;
    // The clip of each line is 2 seconds long: 90 of 100 seconds.
    for n in 0..45 {
        app.finish(&format!("them-{n}"), 1_000, 2_400).await;
        assert_eq!(app.next().await, heard_again("c_1", &format!("them-{n}")));
    }
    assert_eq!(app.stay(SECOND * 20).await, Vec::<Value>::new());
    for (id, facts) in [
        ("them-50", json!([])),
        ("them-51", json!([{"id": "them-51/f1", "kind": "word", "value": "permit", "state": "held"}])),
    ] {
        let mut job = second_ear(id, 1_000, 2_400);
        job["facts"] = facts;
        app.job("second_ear", job).await;
        assert_eq!(app.next().await, no_clip("c_1", id, "saving"));
    }
    for n in 60..65 {
        app.finish(&format!("them-{n}"), 1_000, 2_400).await;
        assert_eq!(app.next().await, heard_again("c_1", &format!("them-{n}")));
    }
    // Between two of the relay's looks, once a second.
    let between = Duration::from_millis(2_400);
    assert_eq!(app.stay(between).await, Vec::<Value>::new());

    // The first one that does not fit. A shorter pause that is there already ends first, and not with "on again".
    app.finish("them-70", 1_000, 2_400).await;
    assert_eq!(app.next().await, no_clip("c_1", "them-70", "busy"));
    app.sounds(Side::Them, 4_000, 20_000).await;
    assert_eq!(app.next().await, paused("c_1", "too_much_sound"));
    assert_eq!(app.stay(SECOND * 15).await, [used_up("c_1")]);

    // Each line still has its answer, and neither time nor a newer ticket changes anything.
    app.finish("them-71", 1_000, 2_400).await;
    assert_eq!(app.next().await, no_clip("c_1", "them-71", "busy"));
    let newer = number(2, claims);
    app.say("ticket", json!({"token": signed(&newer)})).await;
    let seen = app.stay(SECOND * 50).await;
    assert_eq!((seen.len(), &seen[0]["type"]), (1, &json!("ticket")), "{seen:?}");

    // Who comes back or begins a new record hears it too.
    drop(app);
    let mut app = relay.open(&newer).await.unwrap();
    assert_eq!(app.next().await["type"], "ready");
    assert_eq!(app.next().await, used_up("c_1"));
    app.call = "c_2".into();
    app.state("live", "on").await;
    assert_eq!(app.stay(SECOND * 30).await, [used_up("c_2")]);

    // The call ends and comes back: its first price finds out.
    app.state("ended", "on").await;
    app.stay(SECOND).await;
    assert!(relay.calls.is_empty());
    let mut app = relay.live(&newer).await;
    app.sounds(Side::Them, 0, 4_000).await;
    app.finish("them-1", 1_000, 2_400).await;
    let told = [no_clip("c_1", "them-1", "busy"), used_up("c_1")];
    assert_eq!(app.stay(SECOND * 30).await, told);
    assert_eq!(relay.engine.got().len(), 50);
}

#[tokio::test(start_paused = true)]
async fn a_call_opens_one_connection_a_second_and_no_other_call_waits_for_it() {
    let relay = relay();
    let claims = ticket("user-1", "ws-1", "c-1");
    let _app = relay.live(&claims).await;
    for _ in 0..100 {
        let refused = relay.open(&claims).await.map(|_| ()).unwrap_err();
        assert_eq!(refused, Refused::TooSoon);
    }
    assert_eq!(
        (Refused::TooSoon.code(), Refused::TooSoon.message()),
        ("too_many_connections", PAUSED)
    );
    relay.live(&ticket("user-1", "ws-1", "c-2")).await;
    sleep(SECOND).await;
    relay.live(&claims).await;
}

// ---- The server takes a call or a right back ----

/// The tickets up to number `n`, and no others by the time they were signed.
fn up_to(n: u64) -> Until {
    Until { n, signed: 0 }
}

#[tokio::test(start_paused = true)]
async fn a_call_that_was_stopped_stays_stopped_until_a_newer_ticket_comes() {
    let relay = relay_with(How::Hangs, |_| {});
    let first = ticket("user-1", "ws-1", "c-1");
    let mut app = relay.live(&first).await;
    let mut other = relay.live(&ticket("user-1", "ws-1", "c-2")).await;
    app.sounds(Side::Them, 0, 4_000).await;
    app.finish("them-1", 1_000, 3_000).await;
    app.stay(SECOND).await;
    assert!(relay.held() > 0 && relay.engine.got().len() == 1);

    relay.calls.stop("c-1", up_to(1));
    let close = json!({"type": "close", "code": 4401, "reason": "ticket_refused"});
    assert_eq!(
        app.stay(SECOND).await,
        [paused("c_1", "stopped"), close.clone()],
        "one message"
    );
    assert_eq!((relay.held(), relay.calls.len()), (0, 1));
    assert_eq!(other.stay(SECOND).await, Vec::<Value>::new());
    // Its ticket still has 10 minutes. It opens nothing, and sounds like any ticket that does not count.
    let any = Refused::Ticket(AuthError::Expired);
    for _ in 0..30 {
        sleep(SECOND * 10).await;
        let refused = relay.open(&first).await.map(|_| ()).unwrap_err();
        assert_eq!(refused, Refused::Stopped);
        assert_eq!(
            (refused.code(), refused.message()),
            (any.code(), any.message())
        );
    }
    // The server knew when it gave out a newer one. An order that was meant for the first does not end it.
    let second = number(2, first.clone());
    let mut app = relay.live(&second).await;
    relay.calls.stop("c-1", up_to(1));
    app.sounds(Side::Them, 0, 4_000).await;
    assert_eq!(app.stay(SECOND).await, Vec::<Value>::new());
    assert!(relay.held() > 0);

    // A call that is over when the order comes does not come back either.
    app.state("ended", "on").await;
    app.stay(SECOND).await;
    relay.calls.stop("c-1", up_to(2));
    let refused = relay.open(&second).await.map(|_| ()).unwrap_err();
    assert_eq!(refused, Refused::Stopped);
    relay.calls.stop("c-77", up_to(1));
}

#[tokio::test(start_paused = true)]
async fn what_the_server_takes_from_a_ticket_counts_for_all_before_it_and_for_calls_not_known_yet()
{
    let relay = relay();
    let with = |n: u64| number(n, ticket("user-1", "ws-1", "c-1"));
    // The order comes before the call has opened anything here.
    relay.calls.stop("c-1", up_to(3));
    for n in [1, 2, 3] {
        let refused = relay.open(&with(n)).await.map(|_| ()).unwrap_err();
        assert_eq!(refused, Refused::Stopped, "ticket {n}");
    }
    // An older order that comes late takes nothing back.
    relay.calls.stop("c-1", up_to(1));
    assert_eq!(
        relay.open(&with(3)).await.map(|_| ()).unwrap_err(),
        Refused::Stopped
    );
    let mut app = relay.live(&with(4)).await;

    // The call runs with a lower number than the order names: a ticket up to that number does not bring it back.
    relay.calls.stop("c-1", up_to(6));
    assert_eq!(app.stay(SECOND).await[0], paused("c_1", "stopped"));
    for n in [4, 5, 6] {
        let refused = relay.open(&with(n)).await.map(|_| ()).unwrap_err();
        assert_eq!(refused, Refused::Stopped, "ticket {n}");
    }

    // Between the check of the ticket and its connection.
    sleep(SECOND).await;
    let claims = relay.calls.admit(&signed(&with(7))).unwrap();
    relay.calls.stop("c-1", up_to(7));
    let (near, far) = tokio::io::duplex(1024);
    relay.calls.connect(claims, Wire::new(Box::new(far)));
    let mut app = App {
        socket: WebSocketStream::from_raw_socket(near, Role::Client, None).await,
        call: "c_1".into(),
        seq: 0,
        at_ms: 0,
        file: Vec::new(),
    };
    let close = json!({"type": "close", "code": 4401, "reason": "ticket_refused"});
    assert_eq!(app.next().await, close);

    // A right, and the first choice of a file, from a call that comes later.
    relay.calls.take_right("c-2", up_to(3), "ear2");
    relay.calls.take_file("c-2", 1);
    let with = |n: u64| {
        let file_v = if n == 4 { 2 } else { 1 };
        number(n, with_file(file_v, ticket("user-1", "ws-1", "c-2")))
    };
    let left: Vec<&str> = ALL.into_iter().filter(|name| *name != "ear2").collect();
    let mut app = relay.open(&with(2)).await.unwrap();
    assert_eq!(app.next().await["rights"], json!(left));
    for (n, rights) in [(3, json!(left)), (4, json!(ALL))] {
        app.say("ticket", json!({"token": signed(&with(n))})).await;
        assert_eq!(app.next().await["rights"], rights, "ticket {n}");
        assert_eq!(relay.calls.may_have_file(&with(n)), n == 4);
    }
}

/// An app may have fetched more tickets than it showed: what counts is when the server signed them.
#[tokio::test(start_paused = true)]
async fn a_ticket_that_was_signed_before_the_server_took_something_away_brings_nothing_back() {
    let relay = relay();
    let signed_at = |n: u64, call: &str, iat: i64| CallClaims {
        iat,
        exp: iat + 600,
        ..number(n, ticket("user-1", "ws-1", call))
    };
    let said = unix_now() - 50;
    let asked_about_1 = Until { n: 1, signed: said };
    let mut app = relay.live(&signed_at(1, "c-1", said - 20)).await;
    let mut other = relay.live(&signed_at(1, "c-2", said - 20)).await;
    relay.calls.stop("c-1", asked_about_1);
    assert_eq!(app.stay(SECOND).await[0], paused("c_1", "stopped"));
    for (n, iat) in [(2, said - 10), (3, said - 1), (9, said)] {
        let ticket = signed_at(n, "c-1", iat);
        let refused = relay.open(&ticket).await.map(|_| ()).unwrap_err();
        assert_eq!(refused, Refused::Stopped, "ticket {n}");
    }
    // The person may again.
    sleep(SECOND).await;
    let mut app = relay.live(&signed_at(2, "c-1", said + 1)).await;

    // The app had the next ticket already when the answer to a question about the one before came.
    let later = Until {
        n: 1,
        signed: said + 5,
    };
    relay.calls.stop("c-1", later);
    assert_eq!(app.stay(SECOND).await[0], paused("c_1", "stopped"));

    // A call that nobody stopped feels nothing: neither its old ticket nor its next one.
    other
        .say(
            "ticket",
            json!({"token": signed(&signed_at(2, "c-2", said - 10))}),
        )
        .await;
    assert_eq!(other.next().await["rights"], json!(ALL));

    // The same for a right.
    relay.calls.take_right("c-2", asked_about_1, "web");
    let left: Vec<&str> = ALL.into_iter().filter(|name| *name != "web").collect();
    assert_eq!(other.next().await["rights"], json!(left));
    for (n, iat, rights) in [(3, said, json!(left)), (4, said + 1, json!(ALL))] {
        let ticket = signed_at(n, "c-2", iat);
        other.say("ticket", json!({"token": signed(&ticket)})).await;
        assert_eq!(other.next().await["rights"], rights, "ticket {n}");
    }

    let now = Until::now(7);
    let clocks_apart = now.signed - unix_now();
    assert!(now.n == 7 && (29..=30).contains(&clocks_apart));
}

#[tokio::test(start_paused = true)]
async fn a_right_that_was_taken_away_stays_away_until_a_newer_ticket_comes() {
    let relay = relay();
    let first = ticket("user-1", "ws-1", "c-1");
    let mut app = relay.live(&first).await;
    app.sounds(Side::Them, 0, 4_000).await;
    relay.calls.take_right("c-1", up_to(1), "sparkles");
    relay.calls.take_right("c-1", up_to(1), "ear2");
    relay.calls.take_right("c-1", up_to(1), "ear2");
    let left: Vec<&str> = ALL.into_iter().filter(|name| *name != "ear2").collect();
    app.finish("them-1", 1_000, 3_000).await;
    assert_eq!(
        app.stay(SECOND * 5).await,
        [
            json!({"type": "ticket", "call": "c_1", "rights": left, "sound": true}),
            nobody_hears("them-1")
        ],
        "said once, and nothing is heard any more"
    );
    // The same ticket still names it, over this connection and over a new one.
    app.say("ticket", json!({"token": signed(&first)})).await;
    assert_eq!(app.next().await["rights"], json!(left));
    drop(app);
    let mut app = relay.open(&first).await.unwrap();
    assert_eq!(app.next().await["rights"], json!(left));
    app.state("live", "on").await;
    app.job("second_ear", second_ear("them-1", 1_000, 3_000))
        .await;
    assert_eq!(app.stay(SECOND * 5).await, [nobody_hears("them-1")]);
    assert_eq!(relay.engine.got().len(), 0);

    app.say("ticket", json!({"token": signed(&number(2, first))}))
        .await;
    assert_eq!(app.next().await["rights"], json!(ALL));
    relay.calls.take_right("c-1", up_to(1), "ear2");
    app.job("second_ear", second_ear("them-1", 1_000, 3_000))
        .await;
    assert_eq!(app.next().await, heard_again("c_1", "them-1"));

    // Without the last one there is nothing left to do here.
    for right in ALL {
        relay.calls.take_right("c-1", up_to(2), right);
    }
    let last = app.stay(SECOND).await.pop().unwrap();
    assert_eq!(
        (&last["type"], &last["code"]),
        (&json!("close"), &json!(4401))
    );
    assert_eq!((relay.held(), relay.calls.len()), (0, 0));
}

#[tokio::test(start_paused = true)]
async fn a_second_connection_of_the_call_takes_over_and_finds_its_sound() {
    for agreed in [false, true] {
        let claims = ticket("user-1", "ws-1", "c-1");
        let claims = if agreed { claims } else { sound_only(claims) };
        let relay = relay();
        let mut first = relay.live(&claims).await;
        first.sounds(Side::Them, 0, 2_000).await;
        first.stay(SECOND).await;
        let mut second = relay.live(&claims).await;
        assert_eq!(
            first.next().await,
            json!({"type": "close", "code": 4409, "reason": "replaced"})
        );
        second.finish("them-1", 500, 1_500).await;
        assert_eq!(second.next().await, heard_again("c_1", "them-1"));
        relay.calls.shutdown();
        assert_eq!(
            second.next().await,
            json!({"type": "close", "code": 1012, "reason": "service_restart"})
        );
        // The sound goes before the goodbye, the text of the lines with the call: the goodbye waits a second for the app.
        let within = if agreed { SECOND * 2 } else { SECOND };
        relay.holds(0, within).await;
    }
}

// ---- The connection itself ----

/// A frame as a client sends it, masked.
fn frame(first: u8, payload: &[u8]) -> Vec<u8> {
    let mask = [7, 77, 177, 77];
    let mut frame = vec![first];
    match payload.len() {
        len @ 0..126 => frame.push(0x80 | len as u8),
        len @ 126..65_536 => {
            frame.push(0x80 | 126);
            frame.extend((len as u16).to_be_bytes());
        }
        len => {
            frame.push(0x80 | 127);
            frame.extend((len as u64).to_be_bytes());
        }
    }
    frame.extend(mask);
    frame.extend(
        payload
            .iter()
            .zip(mask.iter().cycle())
            .map(|(byte, mask)| byte ^ mask),
    );
    frame
}

/// Everything the relay sends on `near` until it closes, as readable text.
async fn all_it_says(near: &mut DuplexStream) -> String {
    let mut said = Vec::new();
    near.read_to_end(&mut said).await.unwrap();
    String::from_utf8_lossy(&said).into_owned()
}

#[tokio::test(start_paused = true)]
async fn messages_in_pieces_byte_by_byte_and_with_pings_between_are_read_whole() {
    let relay = relay();
    let (mut near, far) = tokio::io::duplex(1024 * 1024);
    relay.calls.connect(
        relay
            .calls
            .admit(&signed(&ticket("user-1", "ws-1", "c-1")))
            .unwrap(),
        Wire::new(Box::new(far)),
    );
    let message = |kind: &str, data: Value| {
        json!({"type": kind, "call": "c_1", "at_ms": 0, "data": data})
            .to_string()
            .into_bytes()
    };
    let state = message("call.state", json!({"state": "live", "checks": "on"}));
    let mut long = line("them-1", 500, 1_500);
    long["meta"] = json!("m".repeat(60_000));
    let long = message("line.final", json!({"line": long}));
    let job = json!({"type": "job", "do": "second_ear", "call": "c_1", "at_ms": 0, "data": second_ear("them-1", 500, 1_500)});
    let job = job.to_string().into_bytes();

    let mut sent = [
        frame(0x01, &state[..9]),
        frame(0x89, b"hi"),
        frame(0x00, &state[9..20]),
        frame(0x80, &state[20..]),
    ]
    .concat();
    for piece in pieces(Side::Them, 0, 2_000) {
        let (first, rest) = piece.split_at(piece.len() / 3);
        sent.extend(frame(0x02, first));
        sent.extend(frame(0x80, rest));
    }
    for byte in &sent[..2_000] {
        near.write_all(&[*byte]).await.unwrap();
        tokio::task::yield_now().await;
    }
    near.write_all(&sent[2_000..]).await.unwrap();
    near.write_all(&frame(0x81, &long)).await.unwrap();
    near.write_all(&[frame(0x01, &job[..70]), frame(0x80, &job[70..])].concat())
        .await
        .unwrap();
    sleep(SECOND * 2).await;
    near.write_all(&frame(
        0x81,
        &message("call.state", json!({"state": "ended", "checks": "on"})),
    ))
    .await
    .unwrap();
    let said = all_it_says(&mut near).await;
    assert!(said.contains("\u{2}hi"), "the ping is answered");
    assert!(
        said.contains(&heard_again("c_1", "them-1")["data"]["words"].to_string()),
        "{said}"
    );
    assert!(said.ends_with("ended"));
}

#[tokio::test(start_paused = true)]
async fn what_is_too_long_is_refused_before_it_is_read_and_what_is_no_frame_closes_the_connection()
{
    let too_long = |first: u8, len: u64| {
        [&[first, 0x80 | 127][..], &len.to_be_bytes(), &[1, 2, 3, 4]].concat()
    };
    for (what, sent, code) in [
        ("2 MB of sound", too_long(0x82, 2_000_000), 1009u16),
        ("sound of 3,221 bytes", frame(0x82, &[0; 3_221]), 1009),
        ("a text over 64 KiB", too_long(0x81, 65_537), 1009),
        (
            "a long text in pieces",
            [frame(0x01, &[b' '; 40_000]), frame(0x80, &[b' '; 40_000])].concat(),
            1009,
        ),
        ("a ping over 125 bytes", frame(0x89, &[0; 126]), 1009),
        (
            "a length past any memory",
            too_long(0x82, u64::MAX >> 1),
            1009,
        ),
        ("a frame without a mask", vec![0x82, 0x01, 0x00], 1002),
        ("a frame of an extension", frame(0xC2, &[0; 10]), 1002),
        ("a frame of no known kind", frame(0x83, &[0; 10]), 1002),
        ("the end of nothing", frame(0x80, &[]), 1002),
        (
            "a new message inside another",
            [frame(0x01, b"{"), frame(0x81, b"{}")].concat(),
            1002,
        ),
        ("a ping in pieces", frame(0x09, b"x"), 1002),
        (
            "a message of 100,000 empty parts",
            [frame(0x02, &[1]), frame(0x00, &[]).repeat(100_000)].concat(),
            1002,
        ),
        (
            "a message of 65 parts",
            [frame(0x02, &[1]), frame(0x00, &[1]).repeat(64)].concat(),
            1002,
        ),
    ] {
        let relay = relay();
        let (mut near, far) = tokio::io::duplex(1024 * 1024);
        relay.calls.connect(
            relay
                .calls
                .admit(&signed(&ticket("user-1", "ws-1", "c-1")))
                .unwrap(),
            Wire::new(Box::new(far)),
        );
        near.write_all(&sent).await.unwrap();
        let mut said = Vec::new();
        timeout_at(Instant::now() + SECOND, near.read_to_end(&mut said))
            .await
            .expect(what)
            .unwrap();
        let close = said
            .windows(4)
            .rposition(|part| part[0] == 0x88 && part[2..] == code.to_be_bytes());
        assert!(
            close.is_some(),
            "{what}: {}",
            String::from_utf8_lossy(&said)
        );
        assert_eq!(relay.calls.len(), 1, "{what}: the call waits for its app");
    }
}

#[tokio::test(start_paused = true)]
async fn an_app_that_says_nothing_for_a_minute_is_let_go() {
    let relay = relay();
    let (mut near, far) = tokio::io::duplex(1024);
    relay.calls.connect(
        relay
            .calls
            .admit(&signed(&ticket("user-1", "ws-1", "c-1")))
            .unwrap(),
        Wire::new(Box::new(far)),
    );
    let started = Instant::now();
    let said = all_it_says(&mut near).await;
    assert!(said.ends_with("no messages"), "{said}");
    assert_eq!(started.elapsed().as_secs(), 60);
}

// ---- The keys the server names ----

fn keys(signers: &[&CallSigner]) -> Says {
    let keys: Vec<_> = signers.iter().map(|signer| signer.public()).collect();
    Says::Answer(json!({"keys": keys}))
}

#[tokio::test]
async fn the_relay_asks_the_server_for_the_keys_and_goes_on_with_the_ones_it_has() {
    let relay = relay_with(How::Answers, |calls| {
        calls.keys = Vec::new();
        calls.enabled = false;
    });
    let (old, new) = (signer(), CallSigner::new("new-key", &[9; 32]).unwrap());
    // Each for a call of its own: one call may not come back at once.
    let calls = std::cell::Cell::new(0);
    let admits = |signer: &CallSigner| {
        calls.set(calls.get() + 1);
        let claims = ticket("user-1", "ws-1", &format!("c-{}", calls.get()));
        relay.calls.admit(&signer.sign(&claims)).map(|_| ())
    };
    let unknown = Err(Refused::Ticket(AuthError::UnknownKey));

    // Without a key every ticket gets one clear answer, a good one too.
    assert_eq!(admits(&old), Err(Refused::NoKeys));
    assert_eq!(
        (Refused::NoKeys.code(), Refused::NoKeys.message()),
        ("calls_unavailable", PAUSED)
    );

    // Switched off, nothing is asked: a server that does not know the address yet hears nothing of it.
    let server = Server::at(Method::GET, CALL_KEYS_PATH);
    server.says(keys(&[&old]));
    relay.calls.fetch_keys(server.start().await);
    server.after(SECOND * 60).await;
    assert_eq!((server.asked(), relay.calls.ready()), (0, false));
    let mut config = (*relay.config.get()).clone();
    config.calls.enabled = true;
    relay.config.set(config);
    server.after(SECOND * 5).await;
    until("the first key", || relay.calls.ready()).await;
    assert_eq!((server.asked(), admits(&old)), (1, Ok(())));

    // The server changes its key: for a while both count.
    server.says(keys(&[&new, &old]));
    let minutes = SECOND * 600;
    assert!(server.asks_again(SECOND * 599).await >= minutes);
    // Asking for a key that is not here yet changes nothing: the relay forgets it with the next good answer.
    until("the second key", || admits(&new) == Ok(())).await;
    assert_eq!(admits(&old), Ok(()));

    // The server is away, or says something else: the keys stay, and it is asked again after 30 s.
    server.says(Says::Fault);
    assert!(server.asks_again(SECOND * 599).await >= minutes);
    let no_key = json!({"keys": [{"kid": "new-key", "alg": "EdDSA", "public": "seven"}]});
    let no_answer = json!({"message": "Not found"});
    // The relay asks again when it is done with the answer before: after the last round it has read all three.
    for says in [no_key, no_answer.clone(), no_answer] {
        server.says(Says::Answer(says));
        let waited = server.asks_again(SECOND * 29).await;
        assert!(waited >= SECOND * 30 && waited < minutes, "{waited:?}");
        assert_eq!((admits(&new), admits(&old)), (Ok(()), Ok(())));
    }

    // The old one is taken out: a ticket signed with it opens nothing any more.
    server.says(keys(&[&new]));
    server.asks_again(SECOND * 29).await;
    until("the old key is out", || admits(&old) == unknown).await;
    assert_eq!(admits(&new), Ok(()));

    // A key the relay does not know yet: it asks before its time, but once, and never sooner than 90 seconds after the last
    // question left it (which may have been on its way for a moment).
    let sooner = |waited: Duration| waited >= SECOND * 80 && waited < minutes;
    let newest = CallSigner::new("newest-key", &[10; 32]).unwrap();
    server.says(keys(&[&newest, &new]));
    assert_eq!(admits(&newest), unknown);
    assert!(sooner(server.asks_again(SECOND * 89).await));
    until("the newest key", || admits(&newest) == Ok(())).await;
    // Somebody who makes keys up.
    for _ in 0..100 {
        assert_eq!(admits(&old), unknown);
    }
    assert!(sooner(server.asks_again(SECOND * 89).await));

    // The server has said nothing for a day: a key may be stolen and taken out by now.
    server.says(Says::Fault);
    server.asks_again(SECOND * 3600 * 23).await;
    server.asks_again(SECOND * 29).await;
    assert_eq!(admits(&new), Ok(()));
    server.after(SECOND * 3600).await;
    until("a day is over", || !relay.calls.ready()).await;
    assert_eq!(admits(&new), Err(Refused::NoKeys));
    server.says(keys(&[&new]));
    server.asks_again(SECOND * 29).await;
    until("a key again", || relay.calls.ready()).await;
    assert_eq!(admits(&new), Ok(()));

    // The example key of the tests is known to everybody, and the server has no key any more.
    let example: Value = serde_json::from_str(include_str!("fixtures/call_ticket.json")).unwrap();
    server.says(Says::Answer(
        json!({"keys": [example["keys"][0], new.public()]}),
    ));
    for _ in 0..2 {
        assert!(server.asks_again(SECOND * 599).await >= minutes);
    }
    let ticket = example["ticket"].as_str().unwrap();
    assert_eq!(
        relay.calls.admit(ticket).unwrap_err(),
        Refused::Ticket(AuthError::UnknownKey)
    );
    assert_eq!(admits(&new), Ok(()));
    server.says(keys(&[]));
    server.asks_again(SECOND * 89).await;
    until("no key", || !relay.calls.ready()).await;
    assert_eq!(admits(&new), Err(Refused::NoKeys));
}

#[tokio::test]
async fn keys_in_the_relays_own_settings_are_used_and_the_server_is_not_asked() {
    let relay = relay();
    let server = Server::at(Method::GET, CALL_KEYS_PATH);
    server.says(keys(&[]));
    relay.calls.fetch_keys(server.start().await);
    server.after(SECOND * 700).await;
    assert_eq!((server.asked(), relay.calls.ready()), (0, true));
}

// ---- The address ----

/// The answer to a request as it is written, up to the end of the connection.
async fn ask(addr: SocketAddr, request: &str) -> String {
    let mut stream = TcpStream::connect(addr).await.unwrap();
    stream.write_all(request.as_bytes()).await.unwrap();
    let mut answer = String::new();
    let _ = stream.read_to_string(&mut answer).await;
    answer
}

fn get(path: &str, headers: &str) -> String {
    format!("GET {path} HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n{headers}\r\n")
}

/// An answer without its date, which may change from one to the next.
fn undated(answer: &str) -> String {
    answer
        .lines()
        .filter(|line| !line.starts_with("date:"))
        .collect::<Vec<_>>()
        .join("\n")
}

fn with_calls() -> RelayConfig {
    let mut config = RelayConfig::built_in();
    config.calls.enabled = true;
    config.calls.keys = vec![signer().public()];
    config
}

async fn open(
    addr: SocketAddr,
    token: &str,
) -> Result<App<MaybeTlsStream<TcpStream>>, tungstenite::Error> {
    let mut request = format!("ws://{addr}/v1/call").into_client_request()?;
    request
        .headers_mut()
        .insert("authorization", format!("Bearer {token}").parse().unwrap());
    let (socket, _) = tokio_tungstenite::connect_async(request).await?;
    Ok(App {
        socket,
        call: "c_1".into(),
        seq: 0,
        at_ms: 0,
        file: Vec::new(),
    })
}

#[tokio::test]
async fn while_the_switch_is_off_there_is_no_such_address_with_any_ticket() {
    let relay = listen(RelayConfig::built_in()).await;
    let token = signed(&ticket("user-1", "ws-1", "c-1"));
    let nowhere = undated(&ask(relay.addr, &get("/v1/nowhere", "")).await);
    assert!(nowhere.starts_with("HTTP/1.1 404"));
    assert_eq!(
        undated(&ask(relay.addr, &get("/v1/call", "")).await),
        nowhere
    );
    assert_eq!(
        undated(
            &ask(
                relay.addr,
                &get("/v1/call", &format!("Authorization: Bearer {token}\r\n"))
            )
            .await
        ),
        nowhere
    );
    assert_eq!(
        undated(&ask(relay.addr, &get("/v1/call", "").replacen("GET", "POST", 1)).await),
        nowhere
    );
    assert!(
        matches!(open(relay.addr, &token).await.map(|_| ()), Err(tungstenite::Error::Http(answer)) if answer.status() == 404)
    );
    assert!(
        ask(relay.addr, &get("/healthz", ""))
            .await
            .ends_with(r#""features":["companion"]}"#)
    );
}

#[tokio::test]
async fn without_a_key_calls_are_refused_with_one_reason_and_the_live_answers_go_on() {
    let relay = listen(RelayConfig {
        calls: CallsConfig {
            keys: Vec::new(),
            ..with_calls().calls
        },
        ..with_calls()
    })
    .await;
    let token = signed(&ticket("user-1", "ws-1", "c-1"));
    for token in [token.as_str(), "nonsense"] {
        let answer = ask(
            relay.addr,
            &get("/v1/call", &format!("Authorization: Bearer {token}\r\n")),
        )
        .await;
        assert!(
            answer.starts_with("HTTP/1.1 503")
                && answer.contains("calls_unavailable")
                && answer.contains(PAUSED),
            "{answer}"
        );
    }
    assert!(
        ask(relay.addr, &get("/healthz", ""))
            .await
            .ends_with(r#""features":["companion"]}"#),
        "no tickets for it yet"
    );
    let mut assist = common::open(relay.addr, Some(&sign(&claims("s-1"))))
        .await
        .expect("live answers");
    assert_eq!(receive(&mut assist).await["type"], "ready");
}

#[tokio::test]
async fn every_bad_ticket_gets_the_same_answer_and_only_a_good_one_a_socket() {
    let relay = listen(with_calls()).await;
    assert!(
        ask(relay.addr, &get("/healthz", ""))
            .await
            .ends_with(r#""features":["companion","call"]}"#)
    );

    let good = number(2, ticket("user-1", "ws-1", "c-1"));
    let mut app = open(relay.addr, &signed(&good)).await.expect("a socket");
    assert_eq!(app.next().await["type"], "ready");
    let again = get(
        "/v1/call",
        &format!("Authorization: Bearer {}\r\n", signed(&good)),
    );
    let second = open(relay.addr, &signed(&good)).await.map(|_| ());
    assert!(matches!(second, Err(tungstenite::Error::Http(answer))
        if answer.status() == 429 && answer.body().as_ref().is_some_and(|body| String::from_utf8_lossy(body).contains("too_many_connections"))));

    let now = unix_now();
    let mut answers = BTreeSet::new();
    for token in [
        String::new(),
        "seven.thousand.riyals".into(),
        CallSigner::new("test-key", &[8; 32]).unwrap().sign(&good),
        CallSigner::new("other-key", &[7; 32]).unwrap().sign(&good),
        TokenSigner::new(Secret::new(SECRET)).sign(&common::claims("c-1")),
        sign(&claims("c-1")),
        sign(&companion_claims("c-1")),
        signed(&number(3, ticket("user-1", "ws-2", "c-1"))),
        signed(&number(3, ticket("user-2", "ws-1", "c-1"))),
        signed(&number(1, good.clone())),
        signed(&CallClaims {
            iat: now - 700,
            exp: now - 100,
            ..good.clone()
        }),
        signed(&CallClaims {
            exp: now + 3_600,
            ..good.clone()
        }),
    ] {
        answers.insert(undated(
            &ask(
                relay.addr,
                &get("/v1/call", &format!("Authorization: Bearer {token}\r\n")),
            )
            .await,
        ));
    }
    answers.insert(undated(&ask(relay.addr, &get("/v1/call", "")).await));
    assert_eq!(answers.len(), 1, "{answers:#?}");
    let answer = answers.pop_first().unwrap();
    assert!(
        answer.starts_with("HTTP/1.1 401") && answer.contains("ticket_refused"),
        "{answer}"
    );

    let none = signed(&CallClaims {
        rights: None,
        sid: "c-9".into(),
        ..good.clone()
    });
    let answer = ask(
        relay.addr,
        &get("/v1/call", &format!("Authorization: Bearer {none}\r\n")),
    )
    .await;
    assert!(
        answer.starts_with("HTTP/1.1 403")
            && answer.contains("The checks are not part of this plan."),
        "{answer}"
    );
    sleep(SECOND).await;
    let plain = ask(relay.addr, &again).await;
    assert!(
        plain.starts_with("HTTP/1.1 400") && plain.contains("websocket_required"),
        "{plain}"
    );
    // It opened nothing, so the app need not wait for a second.
    let mut app = open(relay.addr, &signed(&good)).await.expect("a socket");
    assert_eq!(app.next().await["type"], "ready");

    // And a ticket for a call opens no live answers.
    let assist = common::open(relay.addr, Some(&signed(&good)))
        .await
        .map(|_| ());
    assert!(matches!(assist, Err(tungstenite::Error::Http(answer)) if answer.status() == 401));
}

#[tokio::test]
async fn a_call_that_floods_the_relay_is_let_go_and_the_live_answers_beside_it_go_on() {
    let harness = harness(with_calls());
    let calls = harness.state.calls.clone();
    let relay = listen_with(harness).await;
    let mut assist = common::open(relay.addr, Some(&sign(&claims("s-1"))))
        .await
        .expect("live answers");
    assert_eq!(receive(&mut assist).await["type"], "ready");

    let (token, addr) = (signed(&ticket("user-9", "ws-9", "c-1")), relay.addr);
    let flood = tokio::spawn(async move {
        for _ in 0..5 {
            // Sooner it would not even get a connection.
            sleep(SECOND).await;
            let mut app = open(addr, &token).await.expect("its place");
            let started = std::time::Instant::now();
            // The reason is on its way back, or the connection is cut: either ends it.
            while app
                .socket
                .send(Message::Binary(vec![0u8; 2_000_000].into()))
                .await
                .is_ok()
            {}
            assert!(
                started.elapsed() < SECOND,
                "limited in {:?}",
                started.elapsed()
            );
        }
    });
    for n in 0..5 {
        common::send(&mut assist, json!({"type": "help_now"})).await;
        let answered = tokio::time::timeout(
            SECOND * 30,
            common::receive_until(&mut assist, "suggestion_end"),
        )
        .await;
        assert_eq!(
            answered.expect("an answer").last().unwrap()["type"],
            "suggestion_end",
            "answer {n}"
        );
    }
    flood.await.expect("the flood");
    assert_eq!((calls.held_bytes(), calls.len()), (0, 1));
}

// ---- What is left behind ----

/// The relay itself, as its service runs it: a process of its own, with calls switched on, in an empty folder. A write of
/// one byte to any file kills it (`ulimit -f 0`), so that it cannot be missed.
struct Service {
    child: Child,
    addr: SocketAddr,
    folder: PathBuf,
    log: Option<std::thread::JoinHandle<String>>,
}

impl Service {
    fn start(name: &str) -> Self {
        let folder = std::env::temp_dir().join(format!(
            "assist-relay-hearing-{name}-{}",
            std::process::id()
        ));
        let empty = folder.join("empty");
        std::fs::create_dir_all(&empty).unwrap();
        let settings = folder.join("relay.toml");
        let public = signer().public();
        let key = format!(
            "keys = [{{ kid = {:?}, alg = \"EdDSA\", public = {:?} }}]",
            public.kid, public.public
        );
        let file = DEFAULT_CONFIG.replacen(
            "\nenabled = false\n# The server signs",
            &format!("\nenabled = true\n{key}\n# The server signs"),
            1,
        );
        assert!(RelayConfig::parse(&file).expect("settings").calls.enabled);
        std::fs::write(&settings, file).unwrap();
        let addr = common::address_for_a_program();
        let mut child = Command::new("sh")
            .args([
                "-c",
                "ulimit -f 0; exec \"$0\"",
                env!("CARGO_BIN_EXE_assist-relay"),
            ])
            .env_clear()
            .envs([
                ("RELAY_SECRET", SECRET),
                ("RELAY_PROVIDERS", "mock"),
                ("RELAY_LOG", "trace"),
            ])
            .env("RELAY_BIND", addr.to_string())
            .env("RELAY_CONFIG", &settings)
            .envs([("TMPDIR", &empty), ("HOME", &empty)])
            .current_dir(&empty)
            .stdin(Stdio::null())
            .stdout(Stdio::piped())
            .stderr(Stdio::piped())
            .spawn()
            .expect("the relay starts");
        let (mut out, mut err) = (
            BufReader::new(child.stdout.take().unwrap()),
            child.stderr.take().unwrap(),
        );
        let mut said = String::new();
        while !said.contains("\"listening\"") {
            assert!(out.read_line(&mut said).unwrap() > 0, "it stopped: {said}");
        }
        let log = std::thread::spawn(move || {
            let _ = out.read_to_string(&mut said);
            let _ = err.read_to_string(&mut said);
            said
        });
        Service {
            child,
            addr,
            folder,
            log: Some(log),
        }
    }

    /// Stops it, and gives everything it wrote to its log. The folder it ran in is still empty.
    fn stop(mut self) -> String {
        assert!(
            self.child.try_wait().unwrap().is_none(),
            "the relay stopped by itself"
        );
        let left: Vec<_> = std::fs::read_dir(self.folder.join("empty"))
            .unwrap()
            .collect();
        assert!(left.is_empty(), "files: {left:?}");
        assert!(
            Command::new("kill")
                .args(["-TERM", &self.child.id().to_string()])
                .status()
                .unwrap()
                .success()
        );
        assert_eq!(self.child.wait().unwrap().code(), Some(0));
        std::fs::remove_dir_all(&self.folder).unwrap();
        self.log.take().unwrap().join().unwrap()
    }
}

/// A test that fails leaves no relay running.
impl Drop for Service {
    fn drop(&mut self) {
        let _ = self.child.kill();
        let _ = self.child.wait();
        let _ = std::fs::remove_dir_all(&self.folder);
    }
}

/// 110 bytes that are nowhere else: pieces with them pass for sound (the first byte says 20 ms of one channel).
fn marker() -> Vec<u8> {
    let seed = std::process::id().wrapping_mul(2_654_435_761);
    let mut number = seed | 1;
    let noise = std::iter::repeat_with(move || {
        number ^= number << 13;
        number ^= number >> 17;
        number ^= number << 5;
        number.to_le_bytes()[1]
    });
    std::iter::once(0x48).chain(noise.take(109)).collect()
}

async fn a_call_with_marked_sound(addr: SocketAddr, marker: &[u8]) {
    let mut app = open(addr, &signed(&ticket("user-1", "ws-1", "c-1")))
        .await
        .expect("a socket");
    assert_eq!(app.next().await["type"], "ready");
    app.state("live", "on").await;
    for start_ms in (0..3_000).step_by(100) {
        let packets: Vec<Packet> = (0..5)
            .map(|_| Packet::new(Format::Opus, marker).unwrap())
            .collect();
        app.sound(write(Side::Them, start_ms, &packets).unwrap().as_ref())
            .await;
    }
    app.finish("them-1", 500, 2_000).await;
    app.sound(&marker[..50]).await;
    // The answer for the line comes too, before it or after it.
    let mut seen = Vec::new();
    let until = Instant::now() + SECOND * 30;
    while seen
        .last()
        .is_none_or(|message: &Value| message["type"] != "error")
    {
        let next = app.next_until(until).await;
        seen.push(next.unwrap_or_else(|| panic!("no word about it in 30 seconds: {seen:?}")));
    }
    seen.extend(app.stay(SECOND).await);
    let errors = seen.iter().filter(|message| message["type"] == "error");
    let codes: Vec<&Value> = errors.map(|error| &error["code"]).collect();
    assert_eq!(codes, ["bad_sound"], "{seen:?}");
    // More than a second after the last error.
    sleep(SECOND * 5 / 4).await;
    for _ in 0..200 {
        app.say("ticket", json!({"token": "seven.thousand.riyals"}))
            .await;
    }
    assert_eq!(app.next().await["code"], "ticket_refused");
    let more = app.stay(Duration::from_millis(500)).await;
    assert!(more.len() <= 2, "{more:?}");
}

#[tokio::test(flavor = "multi_thread")]
async fn a_whole_call_writes_no_file_and_no_word_to_the_log() {
    // The trap works: a shell in it cannot write one byte.
    let trap = std::env::temp_dir().join(format!("assist-relay-trap-{}", std::process::id()));
    let shell = ["-c", "ulimit -f 0; trap '' XFSZ; echo x > \"$0\""];
    let wrote = Command::new("sh")
        .args(shell)
        .arg(&trap)
        .stdout(Stdio::null())
        .stderr(Stdio::null())
        .status()
        .unwrap();
    let _ = std::fs::remove_file(&trap);
    assert!(!wrote.success(), "a write under the limit must fail");

    let relay = Service::start("files");
    let marker = marker();
    a_call_with_marked_sound(relay.addr, &marker).await;
    sleep(SECOND).await;
    let log = relay.stop();
    assert!(
        log.contains("call_started") && log.contains("\"call\":\"c-1\""),
        "{log}"
    );
    // The journal of the service has room for a certain number of lines, those of the live answers too.
    let lines = log.matches("call_refused").count();
    assert!((1..=3).contains(&lines), "{lines} lines for 200 tickets");
    let name = record("c-1");
    for words in [
        "Invented",
        "seven thousand",
        "riyals",
        "them-1",
        name.as_str(),
    ] {
        assert!(!log.contains(words), "{words} in the log");
    }
    for start in 0..marker.len() - 8 {
        let part = &marker[start..start + 8];
        assert!(
            !log.as_bytes().windows(8).any(|seen| seen == part),
            "sound in the log"
        );
        assert!(
            !log.contains(&format!("{part:?}")[1..25]),
            "sound as numbers in the log"
        );
    }
}

/// Where `part` lies in the memory of a process that this one started.
#[cfg(target_os = "linux")]
fn found_in_memory(process: u32, part: &[u8]) -> Vec<String> {
    use std::io::{Seek, SeekFrom};
    let maps = std::fs::read_to_string(format!("/proc/{process}/maps")).expect("its maps");
    let mut memory = std::fs::File::open(format!("/proc/{process}/mem")).expect("its memory");
    let mut found = Vec::new();
    let mut read = 0;
    for line in maps.lines().filter(|line| {
        line.split(' ')
            .nth(1)
            .is_some_and(|rights| rights.starts_with("rw"))
    }) {
        let (from, to) = line
            .split(' ')
            .next()
            .and_then(|range| range.split_once('-'))
            .unwrap();
        let (from, to) = (
            u64::from_str_radix(from, 16).unwrap(),
            u64::from_str_radix(to, 16).unwrap(),
        );
        let mut bytes = vec![0; (to - from) as usize];
        if memory.seek(SeekFrom::Start(from)).is_ok() && memory.read_exact(&mut bytes).is_ok() {
            read += bytes.len();
            found.extend(
                bytes
                    .windows(part.len())
                    .filter(|seen| *seen == part)
                    .map(|_| line.to_owned()),
            );
        }
    }
    assert!(read > 1_000_000, "read only {read} bytes of its memory");
    found
}

/// On Linux only, where a process can read the memory of one it started. That is where the relay runs.
#[cfg(target_os = "linux")]
#[tokio::test(flavor = "multi_thread")]
async fn after_the_end_the_sound_is_nowhere_in_the_memory_of_the_process() {
    let relay = Service::start("memory");
    let marker = marker();
    // 16 bytes in the middle: whole pieces and halves of them are found alike.
    let part = &marker[40..56];
    a_call_with_marked_sound(relay.addr, &marker).await;
    let during = found_in_memory(relay.child.id(), part);
    assert!(
        during.len() >= 100,
        "the search finds the sound while the call runs: {}",
        during.len()
    );

    // The app is gone, and comes back only to end the call.
    let mut app = open(relay.addr, &signed(&ticket("user-1", "ws-1", "c-1")))
        .await
        .expect("a socket");
    assert_eq!(app.next().await["resumed"], true);
    app.state("ended", "on").await;
    assert_eq!(app.until_close().await.last().unwrap()["reason"], "ended");
    sleep(SECOND * 2).await;
    let after = found_in_memory(relay.child.id(), part);
    assert!(
        after.is_empty(),
        "{} times, first in {}",
        after.len(),
        after[0]
    );
    relay.stop();
}

/// The relay's own code has no call that writes a file. The one place that does belongs to the check of the screen
/// answers' test set, which the relay never runs.
#[test]
fn the_relay_has_no_code_that_writes_a_file() {
    const WRITES: [&str; 14] = [
        "File::create",
        "File::options",
        "OpenOptions",
        "fs::write",
        "fs::copy",
        "fs::rename",
        "fs::hard_link",
        "create_dir",
        "DirBuilder",
        "tempfile",
        "temp_dir",
        "set_len",
        "memmap",
        "Command::new",
    ];
    let mut files = vec![
        Path::new(env!("CARGO_MANIFEST_DIR")).join("src"),
        Path::new(env!("CARGO_MANIFEST_DIR")).join("../madad-sound/src"),
    ];
    let (mut read, mut found) = (0, BTreeSet::new());
    while let Some(path) = files.pop() {
        if path.is_dir() {
            files.extend(
                std::fs::read_dir(&path)
                    .unwrap()
                    .map(|entry| entry.unwrap().path()),
            );
            continue;
        }
        let text = std::fs::read_to_string(&path).unwrap();
        // Unit tests stand at the end of a file.
        let code = text.split("\n#[cfg(test)]\nmod ").next().unwrap();
        read += 1;
        found.extend(
            WRITES
                .iter()
                .filter(|call| code.contains(**call))
                .map(|call| format!("{} {call}", path.file_name().unwrap().display())),
        );
    }
    assert!(read > 40, "{read} files");
    let known = [
        "sandbox.rs Command::new",
        "sandbox.rs create_dir",
        "sandbox.rs fs::write",
        "sandbox.rs temp_dir",
    ];
    assert_eq!(found, known.map(str::to_owned).into());
    let _ = std::io::stdout().flush();
}
