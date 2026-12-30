//! The provider WebSocket session (`stt::stream::run_session`) against an in-process WebSocket server that plays
//! the part of AssemblyAI v3 or ElevenLabs realtime: session start, init messages, audio framing, interim and final
//! turns, termination, and failures.

use std::future::Future;
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex};
use std::time::Duration;

use base64::Engine;
use futures_util::{SinkExt, StreamExt};
use serde_json::{Value, json};
use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::TcpListener;
use tokio::sync::mpsc::{UnboundedReceiver, UnboundedSender, unbounded_channel};
use tokio::sync::watch;
use tokio::task::JoinHandle;
use tokio_tungstenite::WebSocketStream;
use tokio_tungstenite::tungstenite::Message;

use desktop_lib::audio::live_feed::{LiveFeed, LiveSink};
use desktop_lib::audio::types::Channel;
use desktop_lib::net::models::{AudioSpec, Grant};
use desktop_lib::stt::handover::Timeline;
use desktop_lib::stt::kept::{KEPT_MAX, Kept};
use desktop_lib::stt::protocol::SttEvent;
use desktop_lib::stt::one_stream::{Ended, classify};
use desktop_lib::stt::resume::ResumeTiming;
use desktop_lib::stt::stream::{Fresh, SessionOptions, SessionUsage, TOKEN_RAN_OUT_ERROR, run_session, run_session_into, run_session_with};
use desktop_lib::stt::terms::{AskNames, AssistTerms};

type Ws = WebSocketStream<tokio::net::TcpStream>;

#[derive(Clone, Debug, PartialEq)]
enum Frame {
    Text(String),
    Binary(Vec<u8>),
}

type Log = Arc<Mutex<Vec<Frame>>>;

fn texts(log: &Log) -> Vec<Value> {
    log.lock()
        .unwrap()
        .iter()
        .filter_map(|f| {
            if let Frame::Text(t) = f {
                serde_json::from_str(t).ok()
            } else {
                None
            }
        })
        .collect()
}

fn binaries(log: &Log) -> Vec<Vec<u8>> {
    log.lock()
        .unwrap()
        .iter()
        .filter_map(|f| {
            if let Frame::Binary(b) = f {
                Some(b.clone())
            } else {
                None
            }
        })
        .collect()
}

async fn serve<F, Fut>(scenario: F) -> (u16, JoinHandle<()>)
where
    F: FnOnce(Ws) -> Fut + Send + 'static,
    Fut: Future<Output = ()> + Send + 'static,
{
    serve_on(TcpListener::bind("127.0.0.1:0").await.unwrap(), scenario)
}

/// The same over a slow connection: hardly anything is on its way before the server has read what came before it.
async fn serve_slowly<F, Fut>(scenario: F) -> (u16, JoinHandle<()>)
where
    F: FnOnce(Ws) -> Fut + Send + 'static,
    Fut: Future<Output = ()> + Send + 'static,
{
    let socket = tokio::net::TcpSocket::new_v4().unwrap();
    socket.set_recv_buffer_size(4 * 1024).unwrap();
    socket.bind("127.0.0.1:0".parse().unwrap()).unwrap();
    serve_on(socket.listen(1).unwrap(), scenario)
}

fn serve_on<F, Fut>(listener: TcpListener, scenario: F) -> (u16, JoinHandle<()>)
where
    F: FnOnce(Ws) -> Fut + Send + 'static,
    Fut: Future<Output = ()> + Send + 'static,
{
    let port = listener.local_addr().unwrap().port();
    let handle = tokio::spawn(async move {
        let (stream, _) = listener.accept().await.unwrap();
        let ws = tokio_tungstenite::accept_async(stream).await.unwrap();
        scenario(ws).await;
    });
    (port, handle)
}

const BEGIN: &str = r#"{"type":"Begin","id":"session-1","expires_at":1790000000}"#;
const TERMINATION: &str =
    r#"{"type":"Termination","audio_duration_seconds":3,"session_duration_seconds":4}"#;

/// AssemblyAI-like server: sends `Begin` after `begin_delay`, logs everything it receives, answers `Terminate`
/// with `Termination` (unless told to stay silent) and then closes.
async fn assemblyai_server(
    mut ws: Ws,
    log: Log,
    begin_delay: Duration,
    answer_terminate: bool,
    extra_after_begin: Vec<String>,
) {
    tokio::time::sleep(begin_delay).await;
    ws.send(Message::text(BEGIN)).await.unwrap();
    for extra in extra_after_begin {
        ws.send(Message::text(extra)).await.unwrap();
    }
    while let Some(Ok(message)) = ws.next().await {
        match message {
            Message::Text(text) => {
                log.lock()
                    .unwrap()
                    .push(Frame::Text(text.as_str().to_string()));
                if text.as_str().contains("Terminate") && answer_terminate {
                    let _ = ws.send(Message::text(TERMINATION)).await;
                    let _ = ws.close(None).await;
                    return;
                }
            }
            Message::Binary(bytes) => log.lock().unwrap().push(Frame::Binary(bytes.to_vec())),
            Message::Close(_) => return,
            _ => {}
        }
    }
}

fn grant(protocol: &str, port: u16, frame_ms: u32, init: Vec<Value>) -> Grant {
    Grant {
        channel: "me".into(),
        transport: "websocket".into(),
        protocol: Some(protocol.into()),
        ws_url: Some(format!("ws://127.0.0.1:{port}/stream?token=short-lived")),
        max_session_seconds: Some(10_800),
        redeem_by: None,
        audio: Some(AudioSpec {
            encoding: "pcm_s16le".into(),
            sample_rate: 16_000,
            channels: 1,
            frame_ms,
        }),
        init_messages: init,
        api_key: None,
    }
}

struct Client {
    pcm: UnboundedSender<Vec<u8>>,
    stop: watch::Sender<bool>,
    events: Arc<Mutex<Vec<SttEvent>>>,
    task: JoinHandle<Result<(), String>>,
}

fn start_client(grant: Grant) -> Client {
    let (pcm, pcm_rx) = unbounded_channel();
    let (stop, stop_rx) = watch::channel(false);
    let events = Arc::new(Mutex::new(Vec::new()));
    let sink = events.clone();
    let task = tokio::spawn(run_session(grant, pcm_rx, stop_rx, move |event| {
        sink.lock().unwrap().push(event)
    }));
    Client {
        pcm,
        stop,
        events,
        task,
    }
}

impl Client {
    async fn finish(self, within: Duration) -> Result<(), String> {
        let _ = self.stop.send(true);
        tokio::time::timeout(within, self.task)
            .await
            .expect("the session did not end after the stop request")
            .expect("task panicked")
    }

    fn events(&self) -> Vec<SttEvent> {
        self.events.lock().unwrap().clone()
    }
}

async fn wait_for(what: &str, timeout: Duration, condition: impl Fn() -> bool) {
    let deadline = std::time::Instant::now() + timeout;
    while !condition() {
        assert!(
            std::time::Instant::now() < deadline,
            "timed out waiting for {what}"
        );
        tokio::time::sleep(Duration::from_millis(10)).await;
    }
}

fn pcm_bytes(len: usize, seed: u8) -> Vec<u8> {
    (0..len)
        .map(|n| (n as u8).wrapping_mul(31).wrapping_add(seed))
        .collect()
}

// ---- AssemblyAI ------------------------------------------------------------------------------------------------

#[tokio::test]
async fn init_messages_follow_the_session_start_and_precede_all_audio() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| {
        assemblyai_server(ws, server_log, Duration::from_millis(300), true, vec![])
    })
    .await;
    let keyterms =
        json!({"type": "UpdateConfiguration", "keyterms_prompt": ["Acme Holdings", "Farah Khan"]});
    let client = start_client(grant("assemblyai_v3", port, 50, vec![keyterms.clone()]));
    client.pcm.send(pcm_bytes(3_200, 1)).unwrap(); // arrives before the session has started

    wait_for("audio", Duration::from_secs(5), || {
        !binaries(&log).is_empty()
    })
    .await;
    let frames = log.lock().unwrap().clone();
    assert_eq!(
        frames[0],
        Frame::Text(keyterms.to_string()),
        "the keyterm update is the first thing the provider hears"
    );
    assert!(matches!(frames[1], Frame::Binary(_)));
    client.finish(Duration::from_secs(5)).await.unwrap();
}

#[tokio::test]
async fn audio_sent_before_and_after_the_session_start_arrives_complete_and_in_order() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| {
        assemblyai_server(ws, server_log, Duration::from_millis(300), true, vec![])
    })
    .await;
    let client = start_client(grant("assemblyai_v3", port, 50, vec![]));

    let before = pcm_bytes(4_800, 3); // exactly three frames buffered before Begin
    let after = pcm_bytes(6_400, 9); // four frames after
    client.pcm.send(before.clone()).unwrap();
    wait_for("Begin", Duration::from_secs(5), || {
        client.events().contains(&SttEvent::Started)
    })
    .await;
    client.pcm.send(after.clone()).unwrap();
    wait_for("seven frames", Duration::from_secs(5), || {
        binaries(&log).len() >= 7
    })
    .await;
    client.finish(Duration::from_secs(5)).await.unwrap();

    let received: Vec<u8> = binaries(&log).concat();
    assert_eq!(received, [before, after].concat());
    assert!(
        binaries(&log).iter().all(|f| f.len() == 1_600),
        "50 ms frames of 16 kHz s16le mono"
    );
}

#[tokio::test]
async fn audio_buffered_before_the_start_is_sent_in_provider_sized_frames() {
    // AssemblyAI closes the session (3007) on any chunk shorter than 50 ms, so the flush that follows `Begin` has to
    // hold back or pad a remainder instead of sending it as a short frame.
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| {
        assemblyai_server(ws, server_log, Duration::from_millis(300), true, vec![])
    })
    .await;
    let client = start_client(grant("assemblyai_v3", port, 50, vec![]));
    client.pcm.send(pcm_bytes(2_500, 5)).unwrap(); // 1.56 frames
    wait_for("Begin", Duration::from_secs(5), || {
        client.events().contains(&SttEvent::Started)
    })
    .await;
    wait_for("the flush", Duration::from_secs(5), || {
        !binaries(&log).is_empty()
    })
    .await;
    tokio::time::sleep(Duration::from_millis(300)).await;
    client.finish(Duration::from_secs(5)).await.unwrap();

    let sizes: Vec<usize> = binaries(&log).iter().map(Vec::len).collect();
    assert!(
        sizes.iter().all(|&len| (1_600..=32_000).contains(&len)),
        "frame sizes sent to the provider: {sizes:?}"
    );
}

#[tokio::test]
async fn a_remainder_held_back_after_the_start_joins_the_next_audio_and_the_last_one_is_padded() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| {
        assemblyai_server(ws, server_log, Duration::from_millis(300), true, vec![])
    })
    .await;
    let client = start_client(grant("assemblyai_v3", port, 50, vec![]));
    let before = pcm_bytes(2_500, 5); // one frame and 900 bytes
    let after = pcm_bytes(1_700, 8); // completes the second frame, leaves 1 000 bytes
    client.pcm.send(before.clone()).unwrap();
    wait_for("Begin", Duration::from_secs(5), || {
        client.events().contains(&SttEvent::Started)
    })
    .await;
    client.pcm.send(after.clone()).unwrap();
    wait_for("two frames", Duration::from_secs(5), || {
        binaries(&log).len() >= 2
    })
    .await;
    client.finish(Duration::from_secs(5)).await.unwrap();

    let frames = binaries(&log);
    assert!(frames.iter().all(|f| f.len() == 1_600), "{:?}", frames.iter().map(Vec::len).collect::<Vec<_>>());
    let received = frames.concat();
    let sent = [before, after].concat();
    assert_eq!(&received[..sent.len()], &sent[..], "contiguous and in order");
    assert_eq!(received.len(), 4_800, "the last 1 000 bytes are padded to a whole frame");
    assert!(received[sent.len()..].iter().all(|&b| b == 0), "padding is silence");
    let terminate_at = log
        .lock()
        .unwrap()
        .iter()
        .position(|f| matches!(f, Frame::Text(t) if t.contains("Terminate")))
        .expect("Terminate sent");
    assert_eq!(terminate_at, 3, "the padded frame precedes Terminate");
}

#[tokio::test]
async fn the_frame_size_follows_the_grant_within_the_provider_limits() {
    for (frame_ms, expected) in [
        (10u32, 1_600usize),
        (50, 1_600),
        (100, 3_200),
        (250, 8_000),
        (1_000, 8_000),
    ] {
        let log: Log = Arc::default();
        let server_log = log.clone();
        let (port, _server) = serve(move |ws| {
            assemblyai_server(ws, server_log, Duration::from_millis(0), true, vec![])
        })
        .await;
        let client = start_client(grant("assemblyai_v3", port, frame_ms, vec![]));
        wait_for("Begin", Duration::from_secs(5), || {
            client.events().contains(&SttEvent::Started)
        })
        .await;
        client.pcm.send(pcm_bytes(expected * 3, 1)).unwrap();
        wait_for("three frames", Duration::from_secs(5), || {
            binaries(&log).len() >= 3
        })
        .await;
        client.finish(Duration::from_secs(5)).await.unwrap();
        assert!(
            binaries(&log).iter().all(|f| f.len() == expected),
            "frame_ms {frame_ms}: {:?}",
            binaries(&log).iter().map(Vec::len).collect::<Vec<_>>()
        );
    }
}

#[tokio::test]
async fn a_missing_audio_spec_defaults_to_fifty_millisecond_frames() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) =
        serve(move |ws| assemblyai_server(ws, server_log, Duration::from_millis(0), true, vec![]))
            .await;
    let mut g = grant("assemblyai_v3", port, 50, vec![]);
    g.audio = None;
    let client = start_client(g);
    wait_for("Begin", Duration::from_secs(5), || {
        client.events().contains(&SttEvent::Started)
    })
    .await;
    client.pcm.send(pcm_bytes(3_200, 1)).unwrap();
    wait_for("two frames", Duration::from_secs(5), || {
        binaries(&log).len() >= 2
    })
    .await;
    client.finish(Duration::from_secs(5)).await.unwrap();
    assert_eq!(
        binaries(&log).iter().map(Vec::len).collect::<Vec<_>>(),
        [1_600, 1_600]
    );
}

#[tokio::test]
async fn at_most_one_second_of_audio_is_buffered_while_waiting_for_the_session() {
    // More would go out at once on Begin, and the provider (throttled to about 1.25x real time) would take four times
    // as long to catch up, every caption late meanwhile.
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| {
        assemblyai_server(ws, server_log, Duration::from_millis(600), true, vec![])
    })
    .await;
    let client = start_client(grant("assemblyai_v3", port, 50, vec![]));
    let pushed = pcm_bytes(500_000, 7); // 15.6 s
    for piece in pushed.chunks(25_000) {
        client.pcm.send(piece.to_vec()).unwrap();
    }
    wait_for("the flush", Duration::from_secs(10), || {
        binaries(&log).concat().len() >= 32_000
    })
    .await;
    tokio::time::sleep(Duration::from_millis(200)).await;
    client.finish(Duration::from_secs(5)).await.unwrap();
    let received = binaries(&log).concat();
    assert_eq!(received.len(), 32_000, "one second");
    assert_eq!(
        received,
        pushed[pushed.len() - 32_000..],
        "the newest audio is kept, the oldest dropped"
    );
}

#[tokio::test]
async fn events_reach_the_caller_in_order() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let extras = vec![
        json!({"type": "Turn", "end_of_turn": false, "turn_is_formatted": false, "transcript": "good mor", "words": []}).to_string(),
        "{ this is not json".to_string(),
        json!({"type": "SpeakerRevision"}).to_string(),
        json!({"type": "Turn", "end_of_turn": true, "turn_is_formatted": false, "transcript": "good morning", "words": []}).to_string(),
        json!({"type": "Turn", "end_of_turn": true, "turn_is_formatted": true, "transcript": "Good morning.", "words": [{"start": 200, "end": 900}]}).to_string(),
    ];
    let (port, _server) =
        serve(move |ws| assemblyai_server(ws, server_log, Duration::from_millis(0), true, extras))
            .await;
    let client = start_client(grant("assemblyai_v3", port, 50, vec![]));
    wait_for("the final turn", Duration::from_secs(5), || {
        client
            .events()
            .iter()
            .any(|e| matches!(e, SttEvent::Final { .. }))
    })
    .await;
    let recorded = client.events.clone();
    client.finish(Duration::from_secs(5)).await.unwrap();
    let events = recorded.lock().unwrap().clone();
    assert_eq!(
        events,
        vec![
            SttEvent::Started,
            SttEvent::Partial {
                text: "good mor".into()
            },
            SttEvent::Final {
                text: "Good morning.".into(),
                start_ms: Some(200),
                end_ms: Some(900)
            },
            SttEvent::Terminated,
        ]
    );
}

/// The events of a stream whose words are kept or not, from its start until `done` of them were finals and it was stopped.
async fn heard_with(words: bool, grant: Grant, done: usize) -> Vec<SttEvent> {
    let (_pcm, pcm_rx) = unbounded_channel();
    let (stop, stop_rx) = watch::channel(false);
    let events: Arc<Mutex<Vec<SttEvent>>> = Arc::default();
    let sink = events.clone();
    let task = tokio::spawn(run_session_with(grant, pcm_rx, stop_rx, move |event| sink.lock().unwrap().push(event), SessionOptions::LIVE.with_words(words)));
    let finals = || events.lock().unwrap().iter().filter(|event| matches!(event, SttEvent::Final { .. })).count();
    wait_for("its start and finals", Duration::from_secs(5), || events.lock().unwrap().contains(&SttEvent::Started) && finals() >= done).await;
    stop.send(true).unwrap();
    tokio::time::timeout(Duration::from_secs(8), task).await.expect("it ends").unwrap().unwrap();
    events.lock().unwrap().clone()
}

/// Each event by its kind; the words of a line with their times.
fn kinds(events: &[SttEvent]) -> Vec<String> {
    let kind = |event: &SttEvent| match event {
        SttEvent::Line(line) => format!("words {}", line.words.iter().map(|w| format!("{}@{:?}", w.text, w.start_ms.unwrap_or(0))).collect::<Vec<_>>().join(" ")),
        SttEvent::Partial { text } => format!("partial {text}"),
        SttEvent::Final { text, .. } => format!("final {text}"),
        other => format!("{other:?}"),
    };
    events.iter().map(kind).collect()
}

#[tokio::test]
async fn assemblyai_s_words_come_right_before_their_caption_and_only_when_they_are_kept() {
    let turn = |end: bool, text: &str, words: Value| json!({"type": "Turn", "end_of_turn": end, "turn_is_formatted": end, "transcript": text, "words": words}).to_string();
    let extras = vec![
        turn(false, "good", json!([{"text": "good", "start": 200, "end": 400, "confidence": 0.9, "word_is_final": true}])),
        turn(true, "Good morning.", json!([{"text": "Good", "start": 200, "end": 400, "confidence": 0.9, "word_is_final": true}, {"text": "morning.", "start": 450, "end": 900, "confidence": 0.8, "word_is_final": true}])),
    ];
    let mut told = Vec::new();
    for words in [true, false] {
        let extras = extras.clone();
        let (port, _server) = serve(move |ws| assemblyai_server(ws, Arc::default(), Duration::ZERO, true, extras)).await;
        told.push(heard_with(words, grant("assemblyai_v3", port, 50, vec![]), 1).await);
    }
    assert_eq!(kinds(&told[0]), ["Started", "words good@200", "partial good", "words Good@200 morning.@450", "final Good morning.", "Terminated"]);
    told[0].retain(|event| !matches!(event, SttEvent::Line(_)));
    assert_eq!(told[0], told[1], "without them the stream says exactly what it always said");
}

#[tokio::test]
async fn elevenlabs_last_words_after_the_stop_come_with_their_caption() {
    let mut told = Vec::new();
    for words in [true, false] {
        let (port, _server) = serve(move |ws| elevenlabs_server(ws, Arc::default(), true)).await;
        told.push(heard_with(words, grant("elevenlabs_realtime", port, 100, vec![]), 0).await);
    }
    assert_eq!(kinds(&told[0]), ["Started", "words That@0 is@0 all.@0", "final That is all."]);
    assert_eq!(kinds(&told[1]), ["Started", "final That is all."]);
}

#[tokio::test]
async fn soniox_s_words_are_told_only_when_they_are_kept() {
    let mut told = Vec::new();
    for words in [true, false] {
        let (port, _server) = serve(move |mut ws: Ws| async move {
            while let Some(Ok(message)) = ws.next().await {
                // Its configuration begins it, an empty message ends it.
                let reply = match message {
                    Message::Text(text) if text.as_str().is_empty() => json!({"tokens": [], "finished": true}),
                    Message::Text(_) => json!({"tokens": [{"text": "Good", "start_ms": 200, "end_ms": 400, "confidence": 0.9, "is_final": true}, {"text": "<end>", "is_final": true}]}),
                    Message::Binary(bytes) if bytes.is_empty() => json!({"tokens": [], "finished": true}),
                    _ => continue,
                };
                ws.send(Message::text(reply.to_string())).await.unwrap();
            }
        })
        .await;
        told.push(heard_with(words, grant("soniox_rt", port, 50, vec![json!({"model": "stt-rt-v6"})]), 1).await);
    }
    assert_eq!(kinds(&told[0]).iter().filter(|kind| kind.starts_with("words")).collect::<Vec<_>>(), ["words Good@200"]);
    told[0].retain(|event| !matches!(event, SttEvent::Line(_) | SttEvent::Translated { .. }));
    assert_eq!(told[0], told[1]);
}

#[tokio::test]
async fn a_provider_error_is_reported_and_does_not_end_the_session() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let error =
        json!({"type": "Error", "error_code": 3005, "error": "Session expired"}).to_string();
    let (port, _server) = serve(move |ws| {
        assemblyai_server(ws, server_log, Duration::from_millis(0), true, vec![error])
    })
    .await;
    let client = start_client(grant("assemblyai_v3", port, 50, vec![]));
    wait_for("the error", Duration::from_secs(5), || {
        client
            .events()
            .contains(&SttEvent::Error("Session expired".into()))
    })
    .await;
    client.finish(Duration::from_secs(5)).await.unwrap();
}

#[tokio::test]
async fn stopping_sends_terminate_and_waits_for_the_provider_to_confirm() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) =
        serve(move |ws| assemblyai_server(ws, server_log, Duration::from_millis(0), true, vec![]))
            .await;
    let client = start_client(grant("assemblyai_v3", port, 50, vec![]));
    wait_for("Begin", Duration::from_secs(5), || {
        client.events().contains(&SttEvent::Started)
    })
    .await;
    let events = client.events.clone();
    client.finish(Duration::from_secs(5)).await.unwrap();
    assert!(texts(&log).contains(&json!({"type": "Terminate"})));
    assert!(
        events.lock().unwrap().contains(&SttEvent::Terminated),
        "the caller hears about the confirmed end"
    );
}

#[tokio::test]
async fn closing_the_audio_channel_also_terminates_the_session() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) =
        serve(move |ws| assemblyai_server(ws, server_log, Duration::from_millis(0), true, vec![]))
            .await;
    let client = start_client(grant("assemblyai_v3", port, 50, vec![]));
    wait_for("Begin", Duration::from_secs(5), || {
        client.events().contains(&SttEvent::Started)
    })
    .await;
    let Client {
        pcm,
        stop: _stop,
        task,
        ..
    } = client;
    drop(pcm);
    let result = tokio::time::timeout(Duration::from_secs(5), task)
        .await
        .expect("session should end when the recorder goes away")
        .unwrap();
    assert!(result.is_ok());
    assert!(texts(&log).contains(&json!({"type": "Terminate"})));
}

#[tokio::test]
async fn a_provider_that_never_confirms_the_end_does_not_hold_the_session_open_forever() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) =
        serve(move |ws| assemblyai_server(ws, server_log, Duration::from_millis(0), false, vec![]))
            .await;
    let client = start_client(grant("assemblyai_v3", port, 50, vec![]));
    wait_for("Begin", Duration::from_secs(5), || {
        client.events().contains(&SttEvent::Started)
    })
    .await;
    // The stop request must be honoured within a few seconds even if no Termination ever arrives.
    let _ = client.stop.send(true);
    let outcome = tokio::time::timeout(Duration::from_secs(8), client.task).await;
    assert!(
        outcome.is_ok(),
        "run_session is still waiting for a Termination message 8 s after the stop request"
    );
}

/// A provider that answers Terminate (`answer`) but never closes the socket itself: when the app's end of it closed,
/// as the provider sees it.
async fn closing_is_left_to_the_app(answer: bool) -> (u16, tokio::sync::oneshot::Receiver<std::time::Instant>) {
    let (closed, closed_at) = tokio::sync::oneshot::channel();
    let (port, _server) = serve(move |mut ws| async move {
        ws.send(Message::text(BEGIN)).await.unwrap();
        loop {
            match ws.next().await {
                Some(Ok(Message::Text(text))) if answer && text.as_str().contains("Terminate") => {
                    let _ = ws.send(Message::text(TERMINATION)).await;
                }
                Some(Ok(Message::Close(_)) | Err(_)) | None => break,
                Some(Ok(_)) => {}
            }
        }
        let _ = closed.send(std::time::Instant::now());
    })
    .await;
    (port, closed_at)
}

#[tokio::test]
async fn after_stop_the_provider_sees_its_socket_closed_within_two_seconds() {
    use desktop_lib::stt::stream::TERMINATE_WAIT;
    for (answer, within) in [(true, Duration::from_secs(2)), (false, TERMINATE_WAIT + Duration::from_secs(1))] {
        let (port, closed_at) = closing_is_left_to_the_app(answer).await;
        let client = start_client(grant("assemblyai_v3", port, 50, vec![]));
        wait_for("Begin", Duration::from_secs(5), || {
            client.events().contains(&SttEvent::Started)
        })
        .await;
        client.pcm.send(pcm_bytes(3_200, 1)).unwrap();
        let stopped = std::time::Instant::now();
        client.stop.send(true).unwrap();
        let closed = tokio::time::timeout(Duration::from_secs(10), closed_at)
            .await
            .expect("the socket is still open 10 s after stop")
            .unwrap();
        assert!(closed - stopped <= within, "answer {answer}: closed {:?} after stop", closed - stopped);
        tokio::time::timeout(Duration::from_secs(1), client.task).await.expect("the session ended").unwrap().unwrap();
    }
}

#[tokio::test]
async fn the_provider_hanging_up_ends_the_session_cleanly() {
    let (port, _server) = serve(|mut ws| async move {
        ws.send(Message::text(BEGIN)).await.unwrap();
        let _ = ws.close(None).await;
    })
    .await;
    let client = start_client(grant("assemblyai_v3", port, 50, vec![]));
    let result = tokio::time::timeout(Duration::from_secs(5), client.task)
        .await
        .expect("session should end")
        .unwrap();
    assert!(result.is_ok(), "{result:?}");
}

#[tokio::test]
async fn a_connection_that_drops_without_a_close_handshake_ends_the_session() {
    let (port, _server) = serve(|mut ws| async move {
        ws.send(Message::text(BEGIN)).await.unwrap();
        drop(ws); // TCP closed with no WebSocket close frame
    })
    .await;
    let client = start_client(grant("assemblyai_v3", port, 50, vec![]));
    let result = tokio::time::timeout(Duration::from_secs(5), client.task)
        .await
        .expect("session should end")
        .unwrap();
    // Either a clean end or a reported error is acceptable; hanging is not.
    let _ = result;
}

// ---- ElevenLabs ------------------------------------------------------------------------------------------------

/// ElevenLabs-like server: `session_started`, logs frames, answers a commit with a committed transcript.
async fn elevenlabs_server(mut ws: Ws, log: Log, answer_commit: bool) {
    ws.send(Message::text(
        json!({"message_type": "session_started", "session_id": "s1", "config": {}}).to_string(),
    ))
    .await
    .unwrap();
    while let Some(Ok(message)) = ws.next().await {
        match message {
            Message::Text(text) => {
                log.lock()
                    .unwrap()
                    .push(Frame::Text(text.as_str().to_string()));
                let v: Value = serde_json::from_str(text.as_str()).unwrap();
                if v["commit"] == true && answer_commit {
                    let reply =
                        json!({"message_type": "committed_transcript", "text": "That is all."});
                    ws.send(Message::text(reply.to_string())).await.unwrap();
                }
            }
            Message::Close(_) => return,
            _ => {}
        }
    }
}

fn audio_frames(log: &Log) -> Vec<Vec<u8>> {
    texts(log)
        .into_iter()
        .filter(|v| v["message_type"] == "input_audio_chunk" && v["commit"] == false)
        .map(|v| {
            base64::engine::general_purpose::STANDARD
                .decode(v["audio_base_64"].as_str().unwrap())
                .unwrap()
        })
        .collect()
}

#[tokio::test]
async fn elevenlabs_audio_is_sent_as_base64_json_frames() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| elevenlabs_server(ws, server_log, true)).await;
    let client = start_client(grant("elevenlabs_realtime", port, 100, vec![]));
    wait_for("session start", Duration::from_secs(5), || {
        client.events().contains(&SttEvent::Started)
    })
    .await;
    let pcm = pcm_bytes(9_600, 2); // three 100 ms frames
    client.pcm.send(pcm.clone()).unwrap();
    wait_for("the frames", Duration::from_secs(5), || {
        audio_frames(&log).iter().map(Vec::len).sum::<usize>() >= 9_600
    })
    .await;
    client.finish(Duration::from_secs(8)).await.unwrap();

    // Silence keep-alives may be interleaved; the speech frames in order are the audio that was sent.
    let speech: Vec<u8> = audio_frames(&log)
        .into_iter()
        .filter(|f| f.iter().any(|&b| b != 0))
        .flatten()
        .collect();
    assert_eq!(speech, pcm);
    assert!(
        audio_frames(&log).iter().all(|f| f.len() == 3_200),
        "100 ms frames"
    );
    let first = &texts(&log)[0];
    assert_eq!(first["sample_rate"], 16_000);
}

#[tokio::test]
async fn elevenlabs_stop_commits_the_last_turn_and_delivers_it_before_closing() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| elevenlabs_server(ws, server_log, true)).await;
    let client = start_client(grant("elevenlabs_realtime", port, 100, vec![]));
    wait_for("session start", Duration::from_secs(5), || {
        client.events().contains(&SttEvent::Started)
    })
    .await;
    let events = client.events.clone();
    client.finish(Duration::from_secs(8)).await.unwrap();

    assert!(
        texts(&log)
            .iter()
            .any(|v| v["commit"] == true && v["audio_base_64"] == ""),
        "an explicit commit is sent"
    );
    assert!(events.lock().unwrap().contains(&SttEvent::Final {
        text: "That is all.".into(),
        start_ms: None,
        end_ms: None
    }));
}

#[tokio::test]
async fn elevenlabs_stop_does_not_wait_forever_for_a_commit_that_never_comes() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| elevenlabs_server(ws, server_log, false)).await;
    let client = start_client(grant("elevenlabs_realtime", port, 100, vec![]));
    wait_for("session start", Duration::from_secs(5), || {
        client.events().contains(&SttEvent::Started)
    })
    .await;
    let started = std::time::Instant::now();
    client.finish(Duration::from_secs(8)).await.unwrap();
    assert!(
        started.elapsed() < Duration::from_secs(6),
        "gave up after {:?}",
        started.elapsed()
    );
}

#[tokio::test]
async fn elevenlabs_is_kept_alive_with_silence_while_nobody_speaks() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| elevenlabs_server(ws, server_log, true)).await;
    let client = start_client(grant("elevenlabs_realtime", port, 100, vec![]));
    // One right at the start and another about five seconds later: the provider drops idle sessions after 15 s.
    wait_for("two silence frames", Duration::from_secs(12), || {
        audio_frames(&log)
            .iter()
            .filter(|f| f.len() == 3_200 && f.iter().all(|&b| b == 0))
            .count()
            >= 2
    })
    .await;
    client.finish(Duration::from_secs(8)).await.unwrap();
}

// ---- Bad grants and unreachable servers ------------------------------------------------------------------------

#[tokio::test]
async fn a_grant_for_an_unsupported_engine_is_refused_before_connecting() {
    let (_pcm, rx) = unbounded_channel();
    let (_stop, stop_rx) = watch::channel(false);
    let mut g = grant("azure_speech_sdk", 1, 50, vec![]);
    let err = run_session(g.clone(), rx, stop_rx.clone(), |_| {})
        .await
        .unwrap_err();
    assert!(err.contains("unsupported streaming protocol"), "{err}");
    g.protocol = None;
    let (_pcm2, rx2) = unbounded_channel();
    let err = run_session(g, rx2, stop_rx, |_| {}).await.unwrap_err();
    assert!(err.contains("unsupported streaming protocol"), "{err}");
}

#[tokio::test]
async fn a_grant_without_a_url_or_with_a_broken_one_is_an_error() {
    let (_stop, stop_rx) = watch::channel(false);
    let mut g = grant("assemblyai_v3", 1, 50, vec![]);
    g.ws_url = None;
    let (_p, rx) = unbounded_channel();
    assert!(
        run_session(g.clone(), rx, stop_rx.clone(), |_| {})
            .await
            .unwrap_err()
            .contains("ws_url")
    );
    for bad in ["not a url", "", "ws://", "http://127.0.0.1:1/x"] {
        g.ws_url = Some(bad.into());
        let (_p, rx) = unbounded_channel();
        let outcome = tokio::time::timeout(
            Duration::from_secs(5),
            run_session(g.clone(), rx, stop_rx.clone(), |_| {}),
        )
        .await
        .expect("must fail fast");
        assert!(outcome.is_err(), "{bad:?} should not connect");
    }
}

#[tokio::test]
async fn an_unreachable_provider_is_reported_as_a_connect_error() {
    let port = {
        let l = std::net::TcpListener::bind("127.0.0.1:0").unwrap();
        l.local_addr().unwrap().port()
    };
    let (_stop, stop_rx) = watch::channel(false);
    let (_p, rx) = unbounded_channel();
    let err = tokio::time::timeout(
        Duration::from_secs(10),
        run_session(
            grant("assemblyai_v3", port, 50, vec![]),
            rx,
            stop_rx,
            |_| {},
        ),
    )
    .await
    .expect("must fail fast")
    .unwrap_err();
    assert!(err.starts_with("connect:"), "{err}");
}

#[tokio::test]
async fn a_refused_connection_never_echoes_the_session_token() {
    let port = {
        let l = std::net::TcpListener::bind("127.0.0.1:0").unwrap();
        l.local_addr().unwrap().port()
    };
    let (_stop, stop_rx) = watch::channel(false);
    let (_p, rx) = unbounded_channel();
    let err = run_session(
        grant("assemblyai_v3", port, 50, vec![]),
        rx,
        stop_rx,
        |_| {},
    )
    .await
    .unwrap_err();
    assert!(
        !err.contains("short-lived"),
        "the one-time token appears in the error shown to the user: {err}"
    );
}

#[tokio::test]
async fn a_rejected_upgrade_is_reported_with_its_status_and_without_the_token() {
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let port = listener.local_addr().unwrap().port();
    tokio::spawn(async move {
        let (mut stream, _) = listener.accept().await.unwrap();
        let mut buffer = [0u8; 4096];
        let _ = stream.read(&mut buffer).await;
        let _ = stream
            .write_all(
                b"HTTP/1.1 401 Unauthorized\r\nContent-Length: 0\r\nConnection: close\r\n\r\n",
            )
            .await;
    });
    let (_stop, stop_rx) = watch::channel(false);
    let (_p, rx) = unbounded_channel();
    let err = tokio::time::timeout(
        Duration::from_secs(5),
        run_session(
            grant("assemblyai_v3", port, 50, vec![]),
            rx,
            stop_rx,
            |_| {},
        ),
    )
    .await
    .expect("must fail fast")
    .unwrap_err();
    assert!(err.contains("401"), "{err}");
    assert!(!err.contains("short-lived"), "{err}");
}

// ---- The caption delay: frames in, caption out ------------------------------------------------------------------

/// Someone speaking: a loud 220 Hz tone, `ms` of 16 kHz 16-bit PCM.
fn speech(ms: usize) -> Vec<u8> {
    (0..16 * ms)
        .flat_map(|n| (((n as f32 * 220.0 * std::f32::consts::TAU / 16_000.0).sin() * 8_000.0) as i16).to_le_bytes())
        .collect()
}

/// A provider that never ends a turn on its own (music or noise under the voice: it never hears a pause) and sends no
/// partials: only `ForceEndpoint` brings a turn's text back. With it, captions lagged 30-60 s.
async fn turn_holding_assemblyai(mut ws: Ws, log: Log, partials_every: Option<Duration>) {
    ws.send(Message::text(BEGIN)).await.unwrap();
    let mut partial = tokio::time::interval(partials_every.unwrap_or(Duration::from_secs(3_600)));
    partial.tick().await;
    loop {
        tokio::select! {
            message = ws.next() => {
                let Some(Ok(message)) = message else { return };
                match message {
                    Message::Text(text) => {
                        log.lock().unwrap().push(Frame::Text(text.as_str().to_string()));
                        if text.as_str().contains("ForceEndpoint") {
                            let turn = json!({"type": "Turn", "end_of_turn": true, "turn_is_formatted": true, "transcript": "Hello there.", "words": []});
                            ws.send(Message::text(turn.to_string())).await.unwrap();
                        }
                        if text.as_str().contains("Terminate") {
                            let _ = ws.send(Message::text(TERMINATION)).await;
                            let _ = ws.close(None).await;
                            return;
                        }
                    }
                    Message::Binary(bytes) => log.lock().unwrap().push(Frame::Binary(bytes.to_vec())),
                    Message::Close(_) => return,
                    _ => {}
                }
            }
            _ = partial.tick(), if partials_every.is_some() => {
                let turn = json!({"type": "Turn", "end_of_turn": false, "turn_is_formatted": false, "transcript": "hello", "words": []});
                ws.send(Message::text(turn.to_string())).await.unwrap();
            }
        }
    }
}

/// Feeds `audio` in 50 ms pieces at real time; gives when the first piece went in.
fn feed_real_time(pcm: UnboundedSender<Vec<u8>>, audio: Vec<u8>) -> std::time::Instant {
    let started = std::time::Instant::now();
    tokio::spawn(async move {
        let mut tick = tokio::time::interval(Duration::from_millis(50));
        for piece in audio.chunks(1_600) {
            tick.tick().await;
            if pcm.send(piece.to_vec()).is_err() {
                return;
            }
        }
    });
    started
}

/// An engine for which each loudness is a word (1000 is "w1"). It ends a line after 0.7 s of silence and times each word by
/// the sound it got. `breaks_after` so many ms of sound the connection is gone.
async fn loudness_assemblyai(ws: Ws, breaks_after: Option<u64>) {
    loudness_engine(ws, breaks_after, None).await
}

/// The same, and it hears no faster than the real one: 1.25 times as fast as people speak.
async fn slow_assemblyai(ws: Ws) {
    loudness_engine(ws, None, Some(1.25)).await
}

async fn loudness_engine(mut ws: Ws, breaks_after: Option<u64>, speed: Option<f64>) {
    ws.send(Message::text(BEGIN)).await.unwrap();
    let mut heard_at = tokio::time::Instant::now();
    let (mut ms, mut line): (u64, Vec<(i32, u64, u64)>) = (0, Vec::new());
    while let Some(Ok(message)) = ws.next().await {
        match message {
            Message::Binary(bytes) => {
                if let Some(speed) = speed {
                    // By a clock of its own: a computer that wakes it a little late each time doesn't make it slower. After a
                    // pause it begins anew.
                    let now = tokio::time::Instant::now();
                    if now.duration_since(heard_at) > Duration::from_millis(40) {
                        heard_at = now;
                    }
                    heard_at += Duration::from_millis(bytes.len() as u64 / 32).div_f64(speed);
                    tokio::time::sleep_until(heard_at).await;
                }
                for sample in bytes.chunks(32) {
                    let word = (i32::from(i16::from_le_bytes([sample[0], sample[1]])) + 500) / 1_000;
                    ms += 1;
                    match line.last_mut() {
                        Some((last, _, end)) if word == *last && *end == ms - 1 => *end = ms,
                        _ if word > 0 => line.push((word, ms - 1, ms)),
                        _ => {}
                    }
                    if line.last().is_some_and(|(_, _, end)| ms - end >= 700) {
                        let words: Vec<Value> = line.iter().map(|(_, start, end)| json!({"start": start, "end": end})).collect();
                        let text: Vec<String> = line.drain(..).map(|(word, ..)| format!("w{word}")).collect();
                        let turn = json!({"type": "Turn", "end_of_turn": true, "turn_is_formatted": true, "transcript": text.join(" "), "words": words});
                        ws.send(Message::text(turn.to_string())).await.unwrap();
                    }
                    if breaks_after == Some(ms) {
                        return;
                    }
                }
            }
            Message::Text(text) if text.as_str().contains("Terminate") => {
                let _ = ws.send(Message::text(TERMINATION)).await;
                let _ = ws.close(None).await;
                return;
            }
            Message::Close(_) => return,
            _ => {}
        }
    }
}

/// The computer's sound in a recording: where each word stands (ms; 0.3 s each, "w1" first), given to `feed` in packets of
/// 10 ms from `from` to `to`.
fn say(feed: &mut LiveFeed, words: &[u64], from: u64, to: u64) {
    for at in (from..to).step_by(10) {
        let word = words.iter().position(|start| (*start..start + 300).contains(&at)).map_or(0, |n| n + 1);
        feed.sound(Channel::System, at * 16, &[word as f32 * 1_000.0 / 32_768.0; 160]);
        feed.reached((at + 10) * 16, (at + 10) * 1_000_000);
    }
}

/// A run's lines, each with its time in the recording (ms, from and to).
type TimedLines = Arc<Mutex<Vec<(String, u64, u64)>>>;
/// What one run of a side is: its task, its lines, and what stops it.
type SideRun = (JoinHandle<Result<SessionUsage, String>>, TimedLines, watch::Sender<bool>);

/// A run's task, with what the run says of itself at its end.
fn run_task(port: u16, pcm: UnboundedReceiver<Vec<u8>>, stopped: watch::Receiver<bool>, hear: impl Fn(SttEvent) + Send + Sync + 'static, options: SessionOptions) -> JoinHandle<Result<SessionUsage, String>> {
    tokio::spawn(async move {
        let mut usage = SessionUsage::default();
        run_session_into(grant("assemblyai_v3", port, 50, vec![]), pcm, stopped, hear, options, &mut usage).await.map(|()| usage)
    })
}

/// One run of a side.
fn run_of_side(feed: &mut LiveFeed, port: u16, since: Option<u64>) -> SideRun {
    let (to, pcm) = unbounded_channel();
    let (stop, stopped) = watch::channel(false);
    let (lines, timeline) = (Arc::new(Mutex::new(Vec::new())), Timeline::new(0, std::time::Instant::now()));
    let (sink, times) = (lines.clone(), timeline.clone());
    let begins = Some(Arc::new(move |ms, behind| timeline.begins_at(ms, behind)) as Arc<dyn Fn(u64, u64) + Send + Sync>);
    feed.attach(Channel::System, Some(LiveSink { to, begins, since, listens: None, ahead: None }), 0, 0);
    let options = if since.is_some() { SessionOptions::LIVE.resumed() } else { SessionOptions::LIVE };
    let hear = move |event| {
        if let SttEvent::Final { text, start_ms: Some(start), end_ms: Some(end) } = event {
            let (base, _) = times.get();
            sink.lock().unwrap().push((text, base + start, base + end));
        }
    };
    (run_task(port, pcm, stopped, hear, options), lines, stop)
}

#[tokio::test]
async fn a_stream_that_breaks_in_a_sentence_and_opens_again_five_seconds_later_has_every_word_once_at_its_time() {
    // w1 w2, a pause, w3 w4 (it breaks in w4) w5, quiet, w6 before the next stream is there, w7 w8 after it.
    let words = [500, 1_000, 2_600, 3_100, 3_600, 7_900, 8_600, 9_100];
    let mut feed = LiveFeed::default();
    let (there, is_there) = tokio::sync::oneshot::channel();
    let (port, _first) = serve(move |ws| async move {
        let _ = there.send(());
        loudness_assemblyai(ws, Some(3_200)).await
    })
    .await;
    let (task, first, _stop) = run_of_side(&mut feed, port, None);
    // The connection is there before anybody speaks, as one second is all a stream keeps before its start.
    tokio::time::timeout(Duration::from_secs(10), is_there).await.expect("the stream opened").unwrap();
    tokio::time::sleep(Duration::from_millis(300)).await;
    // Its first line has come before it breaks: a stream that can send nothing more ends without reading what still waits,
    // and the next one would hear w1 w2 again.
    say(&mut feed, &words, 0, 2_200);
    wait_for("the first line", Duration::from_secs(10), || !first.lock().unwrap().is_empty()).await;
    say(&mut feed, &words, 2_200, 3_300);
    let _ = tokio::time::timeout(Duration::from_secs(5), task).await.expect("the stream broke");
    let lines = first.lock().unwrap().clone();
    assert_eq!(lines, [("w1 w2".to_string(), 500, 1_300)], "the sentence it broke in was never finished");

    // As the app does: the side's sound is kept, the next stream comes after five seconds.
    feed.attach(Channel::System, Some(LiveSink::from(unbounded_channel().0).broken()), 0, 0);
    say(&mut feed, &words, 3_300, 8_300);
    let (port, _second) = serve(|ws| loudness_assemblyai(ws, None)).await;
    let began = std::time::Instant::now();
    let (task, second, stop) = run_of_side(&mut feed, port, Some(lines[0].2));
    say(&mut feed, &words, 8_300, 10_500);
    wait_for("the last line", Duration::from_secs(10), || second.lock().unwrap().iter().any(|(text, ..)| text.ends_with("w8"))).await;
    let took = began.elapsed();
    stop.send(true).unwrap();
    task.await.unwrap().unwrap();

    let lines = second.lock().unwrap().clone();
    assert_eq!(lines.iter().map(|(text, ..)| text.as_str()).collect::<Vec<_>>(), ["w3 w4 w5", "w6 w7 w8"], "every word once");
    for ((text, start, end), (from, to)) in lines.iter().zip([(2_600, 3_900), (7_900, 9_400)]) {
        assert!(start.abs_diff(from) <= 60 && end.abs_diff(to) <= 60, "{text} said from {from} to {to} ms stands from {start} to {end} ms");
    }
    // Nine seconds of sound waited: neither at once nor as slowly as they were said (the long silence is left out).
    assert!((Duration::from_secs(2)..Duration::from_secs(7)).contains(&took), "{took:?}");
}

/// One run of a call whose words are kept, as the app opens it: what is kept goes to it first, and what it has finished is
/// forgotten.
fn run_of_kept(kept: &Arc<Kept>, port: u16, resumes: bool) -> SideRun {
    let (to, pcm) = unbounded_channel();
    let (stop, stopped) = watch::channel(false);
    let (lines, timeline) = (Arc::new(Mutex::new(Vec::new())), Timeline::new(0, std::time::Instant::now()));
    kept.hand(Channel::System, to);
    kept.timed_by(Channel::System, timeline.clone());
    let options = if resumes { SessionOptions::LIVE.resumed() } else { SessionOptions::LIVE };
    let options = options.with_words(true).with_resume(Some(ResumeTiming::SONIOX)).with_pre_begin(KEPT_MAX);
    let (sink, kept) = (lines.clone(), kept.clone());
    let hear = move |event| {
        if let SttEvent::Final { text, start_ms: Some(start), end_ms: Some(end) } = event {
            let (base, _) = timeline.get();
            kept.finished(Channel::System, base + end);
            sink.lock().unwrap().push((text, base + start, base + end));
        }
    };
    (run_task(port, pcm, stopped, hear, options), lines, stop)
}

/// Longer than the capture keeps anything for a stream (`live_feed::KEPT`): a call whose words are kept has its own sound,
/// and the next stream catches up with it at its pace.
#[tokio::test]
async fn a_call_whose_words_are_kept_breaks_for_half_a_minute_and_has_every_word_once_at_its_time() {
    // w1 w2, a pause, w3 (it breaks behind it) w4, then w5, w6 w7 and w8 while no stream is there, w9 when one is again.
    let words = [500, 1_000, 2_600, 3_500, 9_000, 17_000, 17_500, 26_000, 34_000];
    let mut feed = LiveFeed::default();
    let kept = Arc::new(Kept::new("call", 0));
    let input = kept.feed(Channel::System, || true);
    feed.attach(Channel::System, Some(kept.sink(Channel::System, input.clone())), 0, 0);
    let (port, _first) = serve(|ws| loudness_assemblyai(ws, Some(3_200))).await;
    let (task, first, _stop) = run_of_kept(&kept, port, false);
    say(&mut feed, &words, 0, 3_300);
    let _ = tokio::time::timeout(Duration::from_secs(5), task).await.expect("the stream broke");

    // The capture goes on giving to the same place, and the next stream gets it from there.
    kept.park();
    say(&mut feed, &words, 3_300, 33_500);
    feed.attach(Channel::System, Some(kept.sink(Channel::System, input)), 0, 0);
    let (port, _second) = serve(|ws| loudness_assemblyai(ws, None)).await;
    wait_for("all of it is kept", Duration::from_secs(5), || kept.kept(Channel::System) >= Duration::from_secs(31)).await;
    let began = std::time::Instant::now();
    let (task, second, stop) = run_of_kept(&kept, port, true);
    say(&mut feed, &words, 33_500, 36_000);
    wait_for("the last line", Duration::from_secs(20), || second.lock().unwrap().iter().any(|(text, ..)| text.ends_with("w9"))).await;
    let took = began.elapsed();
    stop.send(true).unwrap();
    task.await.unwrap().unwrap();

    let lines = [first.lock().unwrap().clone(), second.lock().unwrap().clone()].concat();
    let said = [("w1 w2", 500, 1_300), ("w3 w4", 2_600, 3_800), ("w5", 9_000, 9_300), ("w6 w7", 17_000, 17_800), ("w8", 26_000, 26_300), ("w9", 34_000, 34_300)];
    assert_eq!(lines.iter().map(|(text, ..)| text.as_str()).collect::<Vec<_>>(), said.map(|(text, ..)| text), "every word once");
    for ((text, start, end), (_, from, to)) in lines.iter().zip(said) {
        assert!(start.abs_diff(from) <= 60 && end.abs_diff(to) <= 60, "{text} said from {from} to {to} ms stands from {start} to {end} ms");
    }
    // 33 seconds waited: neither at once nor as slowly as they were said (the long silences are left out).
    assert!((Duration::from_secs(4)..Duration::from_secs(16)).contains(&took), "{took:?}");
}

/// A run that goes on for a broken one, with ten words waiting for it (12 s, each a line of its own) and an engine that hears
/// no faster than the real one.
async fn ten_words_behind() -> (Arc<Kept>, SideRun) {
    let (port, _engine) = serve(slow_assemblyai).await;
    ten_words_behind_at(port).await
}

async fn ten_words_behind_at(port: u16) -> (Arc<Kept>, SideRun) {
    let words: Vec<u64> = (0..10).map(|n| 500 + n * 1_200).collect();
    let mut feed = LiveFeed::default();
    let kept = Arc::new(Kept::new("call", 0));
    let input = kept.feed(Channel::System, || true);
    feed.attach(Channel::System, Some(kept.sink(Channel::System, input)), 0, 0);
    say(&mut feed, &words, 0, 12_300);
    wait_for("all of it is kept", Duration::from_secs(5), || kept.kept(Channel::System) >= Duration::from_millis(12_200)).await;
    let run = run_of_kept(&kept, port, true);
    wait_for("it hears", Duration::from_secs(5), || !run.1.lock().unwrap().is_empty()).await;
    (kept, run)
}

/// Another language, or the end of its grant: the sound goes to the next run from here on, and what still waits is this
/// one's. Sent in one piece, the engine would hear three seconds of it.
#[tokio::test]
async fn a_run_that_hands_over_while_it_catches_up_hears_all_that_waited_first() {
    let (kept, (task, lines, _stop)) = ten_words_behind().await;
    let (next, _hears) = unbounded_channel();
    kept.hand(Channel::System, next);
    let usage = tokio::time::timeout(Duration::from_secs(20), task).await.expect("it ends by itself").unwrap().unwrap();
    let lines = lines.lock().unwrap().clone();
    let all: Vec<String> = (1..=10).map(|n| format!("w{n}")).collect();
    assert_eq!(lines.iter().map(|(text, ..)| text.as_str()).collect::<Vec<_>>(), all, "every word once");
    assert!(!usage.unheard);
}

/// The same run is stopped while what waited goes to its engine: a stop is never waited for that long, and not longer when the
/// connection is slow and nothing more leaves before the engine has read what came before it.
#[tokio::test]
async fn a_stop_ends_a_run_that_still_catches_up_after_its_hand_over() {
    let ((fast, _engine), (slow, _slow_engine)) = (serve(slow_assemblyai).await, serve_slowly(slow_assemblyai).await);
    for port in [fast, slow] {
        let (kept, (task, lines, stop)) = ten_words_behind_at(port).await;
        kept.park();
        tokio::time::sleep(Duration::from_millis(500)).await;
        let before = lines.lock().unwrap().len();
        stop.send(true).unwrap();
        let usage = tokio::time::timeout(Duration::from_millis(3_500), task).await.expect("three seconds for its last words").unwrap().unwrap();
        assert!(usage.unheard);
        assert!(lines.lock().unwrap().len() > before, "what the engine heard in these three seconds is there");
    }
}

/// The network takes nothing more in the middle of a call: the stream waits for it, and a stop doesn't.
#[tokio::test]
async fn a_stop_ends_a_run_whose_connection_takes_nothing_any_more() {
    let (port, engine) = serve_slowly(|mut ws| async move {
        ws.send(Message::text(BEGIN)).await.unwrap();
        std::future::pending::<()>().await;
    })
    .await;
    let (to, pcm) = unbounded_channel();
    let (stop, stopped) = watch::channel(false);
    let began = Arc::new(AtomicBool::new(false));
    let seen = began.clone();
    let hear = move |event| {
        if matches!(event, SttEvent::Started) {
            seen.store(true, Ordering::SeqCst);
        }
    };
    let task = run_task(port, pcm, stopped, hear, SessionOptions::LIVE);
    wait_for("it hears", Duration::from_secs(5), || began.load(Ordering::SeqCst)).await;
    // Five minutes: more than any computer keeps on its way.
    for _ in 0..300 {
        to.send(vec![0u8; 32_000]).unwrap();
    }
    tokio::time::sleep(Duration::from_millis(500)).await;
    stop.send(true).unwrap();
    let usage = tokio::time::timeout(Duration::from_millis(3_500), task).await.expect("a stop is not held up").unwrap().unwrap();
    assert!(usage.unheard, "it says that not all was heard");
    engine.abort();
}

/// The call ends: it can't wait until the engine has caught up, so the run says that its last lines may not be all.
#[tokio::test]
async fn a_run_stopped_while_it_catches_up_says_that_not_all_was_heard() {
    let (_kept, (task, lines, stop)) = ten_words_behind().await;
    stop.send(true).unwrap();
    let usage = task.await.unwrap().unwrap();
    assert!(lines.lock().unwrap().len() < 10, "the engine had no time for all of it");
    assert!(usage.unheard);

    // One that is with the call again says nothing of the kind: its engine heard all of it.
    let (_kept, (task, lines, stop)) = ten_words_behind().await;
    wait_for("the last line", Duration::from_secs(20), || lines.lock().unwrap().len() == 10).await;
    stop.send(true).unwrap();
    assert!(!task.await.unwrap().unwrap().unheard);
}

/// Switched off and stopped in one go: the sound that still waits is not sent as the last words of the stream.
#[tokio::test]
async fn a_stop_with_captions_off_sends_nothing_of_the_sound_that_waits() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| assemblyai_server(ws, server_log, Duration::ZERO, true, vec![])).await;
    let (pcm, pcm_rx) = unbounded_channel();
    let (stop, stop_rx) = watch::channel(false);
    let listens = Arc::new(std::sync::atomic::AtomicBool::new(true));
    // A pause of the pace, so the stop is what comes next.
    let options = SessionOptions::LIVE.with_audio_gate(listens.clone()).resumed();
    let task = tokio::spawn(run_session_with(grant("assemblyai_v3", port, 250, vec![]), pcm_rx, stop_rx, |_| {}, options));
    pcm.send(speech(12_000)).unwrap();
    wait_for("the first two seconds", Duration::from_secs(5), || binaries(&log).len() >= 8).await;
    let sent = binaries(&log).len();
    listens.store(false, std::sync::atomic::Ordering::SeqCst);
    stop.send(true).unwrap();
    task.await.unwrap().unwrap();
    assert!(binaries(&log).len() <= sent + 1, "{} pieces after {sent}", binaries(&log).len());
}

#[tokio::test]
async fn sound_that_waits_goes_nowhere_once_nobody_listens() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| assemblyai_server(ws, server_log, Duration::ZERO, true, vec![])).await;
    let (pcm, pcm_rx) = unbounded_channel();
    let (stop, stop_rx) = watch::channel(false);
    let listens = Arc::new(std::sync::atomic::AtomicBool::new(true));
    let options = SessionOptions::LIVE.with_audio_gate(listens.clone()).resumed();
    let task = tokio::spawn(run_session_with(grant("assemblyai_v3", port, 50, vec![]), pcm_rx, stop_rx, |_| {}, options));
    pcm.send(speech(12_000)).unwrap();
    wait_for("the first two seconds", Duration::from_secs(5), || binaries(&log).len() >= 40).await;
    listens.store(false, std::sync::atomic::Ordering::SeqCst);
    let sent = binaries(&log).len();
    tokio::time::sleep(Duration::from_millis(500)).await;
    assert!(binaries(&log).len() <= sent + 1, "captions were switched off: the rest stays here");
    stop.send(true).unwrap();
    task.await.unwrap().unwrap();
    assert!(binaries(&log).len() <= sent + 1, "nor does it go at the end");
}

fn forced(log: &Log) -> usize {
    texts(log).iter().filter(|v| v["type"] == "ForceEndpoint" || v["commit"] == true).count()
}

#[tokio::test]
async fn a_caption_comes_out_within_the_caption_wait_even_when_the_provider_holds_its_turn() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| turn_holding_assemblyai(ws, server_log, None)).await;
    let client = start_client(grant("assemblyai_v3", port, 50, vec![]));
    let fed = feed_real_time(client.pcm.clone(), speech(6_000));
    let events = client.events.clone();
    wait_for("a caption", Duration::from_secs(5), || {
        events.lock().unwrap().iter().any(|e| matches!(e, SttEvent::Final { .. }))
    })
    .await;
    let delay = fed.elapsed();
    let cap = desktop_lib::stt::stream::CAPTION_WAIT;
    assert!(delay <= cap + Duration::from_millis(800), "frames in to caption out: {delay:?} (the cap is {cap:?})");
    assert!(delay >= cap - Duration::from_millis(100), "only after the wait: {delay:?}");
    assert_eq!(forced(&log), 1, "the turn was ended once");
    // Still speaking: the next caption comes within the wait again, not at the end of the speech.
    wait_for("the second caption", Duration::from_secs(4), || {
        events.lock().unwrap().iter().filter(|e| matches!(e, SttEvent::Final { .. })).count() >= 2
    })
    .await;
    client.finish(Duration::from_secs(5)).await.unwrap();
}

#[tokio::test]
async fn a_provider_that_sends_partials_is_never_made_to_end_its_turn() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| turn_holding_assemblyai(ws, server_log, Some(Duration::from_millis(500)))).await;
    let client = start_client(grant("assemblyai_v3", port, 50, vec![]));
    feed_real_time(client.pcm.clone(), speech(3_500));
    tokio::time::sleep(Duration::from_millis(3_500)).await;
    assert!(client.events().iter().any(|e| matches!(e, SttEvent::Partial { .. })));
    assert_eq!(forced(&log), 0, "captions came: nothing to force");
    client.finish(Duration::from_secs(5)).await.unwrap();
}

#[tokio::test]
async fn silence_never_ends_a_turn() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| turn_holding_assemblyai(ws, server_log, None)).await;
    let client = start_client(grant("assemblyai_v3", port, 50, vec![]));
    feed_real_time(client.pcm.clone(), vec![0u8; 32_000 * 3]);
    tokio::time::sleep(Duration::from_millis(3_000)).await;
    assert_eq!(forced(&log), 0, "nobody spoke");
    client.finish(Duration::from_secs(5)).await.unwrap();
}

#[tokio::test]
async fn elevenlabs_holding_its_turn_is_committed_within_the_caption_wait() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| elevenlabs_server(ws, server_log, true)).await;
    let client = start_client(grant("elevenlabs_realtime", port, 100, vec![]));
    let fed = feed_real_time(client.pcm.clone(), speech(4_000));
    let events = client.events.clone();
    wait_for("a caption", Duration::from_secs(5), || {
        events.lock().unwrap().iter().any(|e| matches!(e, SttEvent::Final { .. }))
    })
    .await;
    let delay = fed.elapsed();
    assert!(delay <= desktop_lib::stt::stream::CAPTION_WAIT + Duration::from_millis(800), "frames in to caption out: {delay:?}");
    client.finish(Duration::from_secs(5)).await.unwrap();
}

#[test]
fn speech_is_told_from_silence_and_one_second_waits_for_the_start() {
    use desktop_lib::stt::stream::{pre_begin_bytes, voiced};
    assert!(voiced(&speech(50)));
    assert!(!voiced(&[0u8; 1_600]));
    let hum: Vec<u8> = (0..800).flat_map(|n| ((n % 7) as i16 * 20).to_le_bytes()).collect();
    assert!(!voiced(&hum), "room tone is not speech");
    let second = Duration::from_secs(1);
    assert_eq!(pre_begin_bytes(1_600, second), 32_000);
    assert_eq!(pre_begin_bytes(3_200, second), 32_000);
    assert_eq!(pre_begin_bytes(8_000, second), 32_000);
    assert_eq!(pre_begin_bytes(1_600, Duration::from_secs(10)), 320_000);
}

#[test]
fn dictation_keeps_its_first_words_and_live_sessions_one_second() {
    use desktop_lib::stt::stream::SessionOptions;
    assert_eq!(SessionOptions::for_use_case("dictation").pre_begin, Duration::from_secs(10));
    assert_eq!(SessionOptions::for_use_case("live_captions").pre_begin, Duration::from_secs(1));
    assert_eq!(SessionOptions::for_use_case("assist").pre_begin, Duration::from_secs(1));
}

#[test]
fn a_forced_end_that_brings_nothing_back_doubles_the_wait_and_a_caption_resets_it() {
    use desktop_lib::stt::stream::{Answer, CAPTION_WAIT, CAPTION_WAIT_MAX, CaptionWait, REFUSAL_WINDOW};
    let now = tokio::time::Instant::now();
    let mut waits = CaptionWait::default();
    assert_eq!(waits.due(), None, "nothing said yet");
    waits.sent_at(&[0u8; 1_600], now);
    assert_eq!(waits.due(), None, "silence starts no wait");
    waits.sent_at(&speech(50), now);
    assert_eq!(waits.due(), Some(now + CAPTION_WAIT));
    for expected in [4, 8, 8] {
        waits.forced_end_at(now);
        assert_eq!(waits.due(), None);
        assert!(!waits.answered_at(Answer::Empty, now + Duration::from_millis(300)));
        assert_eq!(waits.wait, Duration::from_secs(expected), "doubled, up to {CAPTION_WAIT_MAX:?}");
        waits.sent_at(&speech(50), now);
    }
    waits.caption();
    assert_eq!(waits.wait, CAPTION_WAIT, "a real caption starts over");
    // A refusal: kept quiet within the window of a forced end, a failure after it.
    waits.forced_end_at(now);
    assert!(waits.answered_at(Answer::Refused, now + Duration::from_secs(1)), "the forced end's answer");
    assert_eq!(waits.wait, CAPTION_WAIT * 2);
    assert!(waits.answered_at(Answer::Refused, now + REFUSAL_WINDOW), "still within the window");
    assert_eq!(waits.wait, CAPTION_WAIT * 2, "one forced end doubles the wait once");
    assert!(!waits.answered_at(Answer::Refused, now + REFUSAL_WINDOW + Duration::from_millis(1)), "after it: a real failure");
    // A VAD commit's text first, then the refusal of the forced one: the caption counts, the refusal stays quiet.
    let mut waits = CaptionWait::default();
    waits.forced_end_at(now);
    assert!(!waits.answered_at(Answer::Text, now + Duration::from_millis(100)));
    assert!(waits.answered_at(Answer::Refused, now + Duration::from_millis(200)));
    assert_eq!(waits.wait, CAPTION_WAIT, "the caption came: no back-off");
}

#[test]
fn the_answers_to_a_forced_end_are_read_from_each_provider() {
    use desktop_lib::stt::stream::{Answer, Protocol, commit_answer};
    let eleven = Protocol::ElevenLabsRealtime;
    assert_eq!(commit_answer(eleven, r#"{"message_type":"committed_transcript","text":"Hi."}"#), Some(Answer::Text));
    assert_eq!(commit_answer(eleven, r#"{"message_type":"committed_transcript","text":" "}"#), Some(Answer::Empty));
    assert_eq!(commit_answer(eleven, r#"{"message_type":"commit_throttled","error":"Commit throttled"}"#), Some(Answer::Refused));
    assert_eq!(commit_answer(eleven, r#"{"message_type":"insufficient_audio_activity","error":"Not enough audio"}"#), Some(Answer::Refused));
    assert_eq!(commit_answer(eleven, r#"{"message_type":"partial_transcript","text":"hi"}"#), None);
    assert_eq!(commit_answer(eleven, r#"{"message_type":"quota_exceeded","error":"Quota"}"#), None, "a real failure stays one");
    let assembly = Protocol::AssemblyAiV3;
    assert_eq!(commit_answer(assembly, r#"{"type":"Turn","end_of_turn":true,"turn_is_formatted":true,"transcript":"Hi."}"#), Some(Answer::Text));
    assert_eq!(commit_answer(assembly, r#"{"type":"Turn","end_of_turn":true,"turn_is_formatted":true,"transcript":""}"#), Some(Answer::Empty));
    assert_eq!(commit_answer(assembly, r#"{"type":"Turn","end_of_turn":false,"turn_is_formatted":false,"transcript":"hi"}"#), None);
}

/// An ElevenLabs stand-in under continuous noise: empty partials every 300 ms (when `empty_partials`), and each commit
/// answered with `answer` (the committed text, or a refusal) after `delay`. Logs when each commit came.
async fn noisy_elevenlabs(mut ws: Ws, commits: Arc<Mutex<Vec<std::time::Instant>>>, answers: Vec<Value>, delay: Duration, empty_partials: bool) {
    ws.send(Message::text(json!({"message_type": "session_started", "session_id": "s1", "config": {}}).to_string())).await.unwrap();
    let mut answers = answers.into_iter().cycle();
    let mut partial = tokio::time::interval(Duration::from_millis(300));
    let (reply_tx, mut reply_rx) = unbounded_channel::<Value>();
    loop {
        tokio::select! {
            message = ws.next() => {
                let Some(Ok(message)) = message else { return };
                match message {
                    Message::Text(text) => {
                        let v: Value = serde_json::from_str(text.as_str()).unwrap();
                        if v["commit"] == true {
                            commits.lock().unwrap().push(std::time::Instant::now());
                            let (answer, replies) = (answers.next().unwrap(), reply_tx.clone());
                            tokio::spawn(async move {
                                tokio::time::sleep(delay).await;
                                let _ = replies.send(answer);
                            });
                        }
                    }
                    Message::Close(_) => return,
                    _ => {}
                }
            }
            Some(reply) = reply_rx.recv() => {
                if ws.send(Message::text(reply.to_string())).await.is_err() { return; }
            }
            _ = partial.tick(), if empty_partials => {
                let _ = ws.send(Message::text(json!({"message_type": "partial_transcript", "text": ""}).to_string())).await;
            }
        }
    }
}

#[tokio::test]
async fn a_throttled_commit_is_no_failure_and_the_next_one_waits_longer() {
    let commits: Arc<Mutex<Vec<std::time::Instant>>> = Arc::default();
    let seen = commits.clone();
    let throttled = json!({"message_type": "commit_throttled", "error": "Commit throttled"});
    let (port, _server) = serve(move |ws| noisy_elevenlabs(ws, seen, vec![throttled], Duration::from_millis(50), false)).await;
    let client = start_client(grant("elevenlabs_realtime", port, 100, vec![]));
    let fed = feed_real_time(client.pcm.clone(), speech(7_500));
    tokio::time::sleep(Duration::from_millis(7_000)).await;
    let at: Vec<Duration> = commits.lock().unwrap().iter().map(|t| t.duration_since(fed)).collect();
    assert_eq!(at.len(), 2, "after 2 s, then 4 s later: {at:?}");
    assert!(at[1] - at[0] >= Duration::from_millis(3_800), "the wait doubled: {at:?}");
    assert!(!client.events().iter().any(|e| matches!(e, SttEvent::Error(_))), "never shown as stopped: {:?}", client.events());
    client.finish(Duration::from_secs(5)).await.unwrap();
}

#[tokio::test]
async fn continuous_noise_with_only_empty_partials_backs_off_and_shows_nothing() {
    let commits: Arc<Mutex<Vec<std::time::Instant>>> = Arc::default();
    let seen = commits.clone();
    let empty = json!({"message_type": "committed_transcript", "text": ""});
    let (port, _server) = serve(move |ws| noisy_elevenlabs(ws, seen, vec![empty], Duration::from_millis(50), true)).await;
    let client = start_client(grant("elevenlabs_realtime", port, 100, vec![]));
    let fed = feed_real_time(client.pcm.clone(), speech(7_500));
    tokio::time::sleep(Duration::from_millis(7_000)).await;
    let at: Vec<Duration> = commits.lock().unwrap().iter().map(|t| t.duration_since(fed)).collect();
    assert_eq!(at.len(), 2, "empty partials are no caption, empty commits double the wait: {at:?}");
    assert!(client.events().iter().all(|e| !matches!(e, SttEvent::Error(_) | SttEvent::Final { .. })), "{:?}", client.events());
    client.finish(Duration::from_secs(5)).await.unwrap();
}

#[tokio::test]
async fn stop_waits_for_every_commit_still_open_so_the_last_words_arrive() {
    let commits: Arc<Mutex<Vec<std::time::Instant>>> = Arc::default();
    let seen = commits.clone();
    let answers = vec![json!({"message_type": "committed_transcript", "text": "First part."}), json!({"message_type": "committed_transcript", "text": "Last words."})];
    let (port, _server) = serve(move |ws| noisy_elevenlabs(ws, seen, answers, Duration::from_millis(600), false)).await;
    let client = start_client(grant("elevenlabs_realtime", port, 100, vec![]));
    feed_real_time(client.pcm.clone(), speech(2_200));
    let waiting = commits.clone();
    wait_for("the forced commit", Duration::from_secs(4), || !waiting.lock().unwrap().is_empty()).await;
    // Stop while the forced commit's answer is still on its way.
    let events = client.events.clone();
    client.finish(Duration::from_secs(5)).await.unwrap();
    let finals: Vec<String> = events.lock().unwrap().iter().filter_map(|e| if let SttEvent::Final { text, .. } = e { Some(text.clone()) } else { None }).collect();
    assert_eq!(finals, ["First part.", "Last words."], "both commits answered before the close");
}

#[tokio::test]
async fn a_dictation_session_whose_start_takes_two_seconds_keeps_its_first_words() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| assemblyai_server(ws, server_log, Duration::from_millis(2_000), true, vec![])).await;
    let (pcm, pcm_rx) = unbounded_channel();
    let (stop, stop_rx) = watch::channel(false);
    let task = tokio::spawn(desktop_lib::stt::stream::run_session_with(
        grant("assemblyai_v3", port, 50, vec![]),
        pcm_rx,
        stop_rx,
        |_| {},
        desktop_lib::stt::stream::SessionOptions::DICTATION,
    ));
    let spoken = pcm_bytes(64_000, 9); // the first two seconds, said before the provider started
    for piece in spoken.chunks(3_200) {
        pcm.send(piece.to_vec()).unwrap();
        tokio::time::sleep(Duration::from_millis(100)).await;
    }
    wait_for("the first words", Duration::from_secs(5), || binaries(&log).concat().len() >= 64_000).await;
    let _ = stop.send(true);
    tokio::time::timeout(Duration::from_secs(5), task).await.unwrap().unwrap().unwrap();
    assert_eq!(binaries(&log).concat()[..64_000], spoken[..], "nothing said before the start is lost");
}

#[tokio::test]
async fn a_vad_commit_that_comes_before_the_refusal_of_a_forced_one_is_shown_and_the_refusal_is_not() {
    // ElevenLabs answers carry no id: its own VAD commit's text lands first, then the forced commit is refused.
    let commits: Arc<Mutex<Vec<std::time::Instant>>> = Arc::default();
    let seen = commits.clone();
    let (port, _server) = serve(move |ws| async move {
        let mut ws = ws;
        ws.send(Message::text(json!({"message_type": "session_started", "session_id": "s1", "config": {}}).to_string())).await.unwrap();
        while let Some(Ok(message)) = ws.next().await {
            if let Message::Text(text) = message {
                let v: Value = serde_json::from_str(text.as_str()).unwrap();
                if v["commit"] == true {
                    seen.lock().unwrap().push(std::time::Instant::now());
                    let vad = json!({"message_type": "committed_transcript", "text": "Earlier words."});
                    let refused = json!({"message_type": "commit_throttled", "error": "Commit throttled"});
                    ws.send(Message::text(vad.to_string())).await.unwrap();
                    ws.send(Message::text(refused.to_string())).await.unwrap();
                }
            }
        }
    })
    .await;
    let client = start_client(grant("elevenlabs_realtime", port, 100, vec![]));
    feed_real_time(client.pcm.clone(), speech(3_000));
    let waiting = commits.clone();
    wait_for("the forced commit", Duration::from_secs(4), || !waiting.lock().unwrap().is_empty()).await;
    tokio::time::sleep(Duration::from_millis(300)).await;
    let events = client.events();
    assert!(events.iter().any(|e| matches!(e, SttEvent::Final { text, .. } if text == "Earlier words.")), "{events:?}");
    assert!(!events.iter().any(|e| matches!(e, SttEvent::Error(_))), "the refusal is never shown: {events:?}");
    client.finish(Duration::from_secs(5)).await.unwrap();
}

#[tokio::test]
async fn stop_racing_a_vad_commit_still_delivers_the_last_words() {
    // Stop's commit and a VAD commit cross: the VAD answer comes first, Stop's own 300 ms later. Both arrive, and the
    // session closes well within the 3 s cap.
    let (port, _server) = serve(move |ws| async move {
        let mut ws = ws;
        ws.send(Message::text(json!({"message_type": "session_started", "session_id": "s1", "config": {}}).to_string())).await.unwrap();
        while let Some(Ok(message)) = ws.next().await {
            if let Message::Text(text) = message {
                let v: Value = serde_json::from_str(text.as_str()).unwrap();
                if v["commit"] == true {
                    ws.send(Message::text(json!({"message_type": "committed_transcript", "text": "VAD words."}).to_string())).await.unwrap();
                    tokio::time::sleep(Duration::from_millis(300)).await;
                    let _ = ws.send(Message::text(json!({"message_type": "committed_transcript", "text": "Last words."}).to_string())).await;
                }
            }
        }
    })
    .await;
    let client = start_client(grant("elevenlabs_realtime", port, 100, vec![]));
    client.pcm.send(speech(500)).unwrap();
    tokio::time::sleep(Duration::from_millis(600)).await;
    let events = client.events.clone();
    let stopped = std::time::Instant::now();
    client.finish(Duration::from_secs(5)).await.unwrap();
    let took = stopped.elapsed();
    let finals: Vec<String> = events.lock().unwrap().iter().filter_map(|e| if let SttEvent::Final { text, .. } = e { Some(text.clone()) } else { None }).collect();
    assert_eq!(finals, ["VAD words.", "Last words."]);
    assert!(took < Duration::from_millis(1_500), "closed after the grace, not the 3 s cap: {took:?}");
}

#[test]
fn the_wait_after_stop_is_longer_until_two_answers_have_come() {
    use desktop_lib::stt::stream::stop_grace;
    assert_eq!(stop_grace(1), Duration::from_millis(1_500));
    assert_eq!(stop_grace(2), Duration::from_millis(500));
    assert_eq!(stop_grace(5), Duration::from_millis(500));
}

#[tokio::test]
async fn stop_s_own_answer_a_second_after_an_earlier_one_is_not_lost() {
    // A commit already in flight answers first; Stop's own comes a full second later, more than the short grace.
    let (port, _server) = serve(move |ws| async move {
        let mut ws = ws;
        ws.send(Message::text(json!({"message_type": "session_started", "session_id": "s1", "config": {}}).to_string())).await.unwrap();
        while let Some(Ok(message)) = ws.next().await {
            if let Message::Text(text) = message {
                let v: Value = serde_json::from_str(text.as_str()).unwrap();
                if v["commit"] == true {
                    ws.send(Message::text(json!({"message_type": "committed_transcript", "text": "In flight."}).to_string())).await.unwrap();
                    tokio::time::sleep(Duration::from_millis(1_000)).await;
                    let _ = ws.send(Message::text(json!({"message_type": "committed_transcript", "text": "Stop's own."}).to_string())).await;
                }
            }
        }
    })
    .await;
    let client = start_client(grant("elevenlabs_realtime", port, 100, vec![]));
    client.pcm.send(speech(500)).unwrap();
    tokio::time::sleep(Duration::from_millis(600)).await;
    let events = client.events.clone();
    let stopped = std::time::Instant::now();
    client.finish(Duration::from_secs(5)).await.unwrap();
    let took = stopped.elapsed();
    let finals: Vec<String> = events.lock().unwrap().iter().filter_map(|e| if let SttEvent::Final { text, .. } = e { Some(text.clone()) } else { None }).collect();
    assert_eq!(finals, ["In flight.", "Stop's own."]);
    assert!(took < Duration::from_millis(2_000), "closed after the second answer's grace, well inside the 3 s cap: {took:?}");
}

// ---- One stream per recording: KeepAlive in silence, the audio gate, refusals with their reason -------------------

/// AssemblyAI-like server with `inactivity_timeout`: Begin, then a 3006 close once nothing (audio or a message) has come
/// for `timeout`, as the provider does. Logs what it receives; answers Terminate.
async fn inactive_closing_assemblyai(mut ws: Ws, log: Log, timeout: Duration) {
    use tokio_tungstenite::tungstenite::protocol::CloseFrame;
    use tokio_tungstenite::tungstenite::protocol::frame::coding::CloseCode;
    ws.send(Message::text(BEGIN)).await.unwrap();
    loop {
        match tokio::time::timeout(timeout, ws.next()).await {
            Err(_) => {
                let reason = format!("Session terminated due to inactivity: No messages received for {} seconds", timeout.as_secs());
                let _ = ws.close(Some(CloseFrame { code: CloseCode::from(3006), reason: reason.into() })).await;
                return;
            }
            Ok(Some(Ok(Message::Text(text)))) => {
                log.lock().unwrap().push(Frame::Text(text.as_str().to_string()));
                if text.as_str().contains("Terminate") {
                    let _ = ws.send(Message::text(TERMINATION)).await;
                    let _ = ws.close(None).await;
                    return;
                }
            }
            Ok(Some(Ok(Message::Binary(bytes)))) => log.lock().unwrap().push(Frame::Binary(bytes.to_vec())),
            Ok(Some(Ok(_))) => {}
            Ok(_) => return,
        }
    }
}

fn keepalives(log: &Log) -> usize {
    texts(log).iter().filter(|v| v["type"] == "KeepAlive").count()
}

fn start_client_with(grant: Grant, options: desktop_lib::stt::stream::SessionOptions) -> Client {
    let (pcm, pcm_rx) = unbounded_channel();
    let (stop, stop_rx) = watch::channel(false);
    let events = Arc::new(Mutex::new(Vec::new()));
    let sink = events.clone();
    let task = tokio::spawn(desktop_lib::stt::stream::run_session_with(grant, pcm_rx, stop_rx, move |event| sink.lock().unwrap().push(event), options));
    Client { pcm, stop, events, task }
}

#[tokio::test]
async fn silence_sends_keepalive_so_the_inactivity_timeout_never_ends_the_session() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| inactive_closing_assemblyai(ws, server_log, Duration::from_millis(900))).await;
    let options = desktop_lib::stt::stream::SessionOptions::LIVE.with_keepalive(Duration::from_millis(300));
    let client = start_client_with(grant("assemblyai_v3", port, 50, vec![]), options);
    // Nobody speaks and no audio comes (a quiet side, or a paused capture) for well past the provider's timeout.
    tokio::time::sleep(Duration::from_millis(2_500)).await;
    assert!(!client.task.is_finished(), "the provider ended the session for inactivity (3006)");
    assert!(keepalives(&log) >= 3, "{:?}", texts(&log));
    client.finish(Duration::from_secs(5)).await.unwrap();
}

#[tokio::test]
async fn keepalive_is_not_sent_while_audio_flows() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| assemblyai_server(ws, server_log, Duration::ZERO, true, vec![])).await;
    let options = desktop_lib::stt::stream::SessionOptions::LIVE.with_keepalive(Duration::from_millis(300));
    let client = start_client_with(grant("assemblyai_v3", port, 50, vec![]), options);
    let pcm = client.pcm.clone();
    let feeder = tokio::spawn(async move {
        for _ in 0..30 {
            if pcm.send(vec![0u8; 1_600]).is_err() {
                return;
            }
            tokio::time::sleep(Duration::from_millis(50)).await;
        }
    });
    feeder.await.unwrap();
    assert_eq!(keepalives(&log), 0, "{:?}", texts(&log));
    client.finish(Duration::from_secs(5)).await.unwrap();
}

#[tokio::test]
async fn while_no_feature_listens_the_audio_is_held_back_and_the_session_kept_alive() {
    use std::sync::atomic::{AtomicBool, Ordering};
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| inactive_closing_assemblyai(ws, server_log, Duration::from_millis(900))).await;
    let audio = Arc::new(AtomicBool::new(false));
    let options = desktop_lib::stt::stream::SessionOptions::LIVE.with_keepalive(Duration::from_millis(300)).with_audio_gate(audio.clone());
    let client = start_client_with(grant("assemblyai_v3", port, 50, vec![]), options);
    for _ in 0..30 {
        client.pcm.send(pcm_bytes(1_600, 7)).unwrap();
        tokio::time::sleep(Duration::from_millis(50)).await;
    }
    assert!(binaries(&log).is_empty(), "audio went to the provider while nothing listened");
    assert!(keepalives(&log) >= 2, "{:?}", texts(&log));
    assert!(!client.task.is_finished());
    // Captions on again: the same session hears the audio.
    audio.store(true, Ordering::SeqCst);
    client.pcm.send(pcm_bytes(3_200, 9)).unwrap();
    wait_for("audio after the gate opened", Duration::from_secs(3), || !binaries(&log).is_empty()).await;
    client.finish(Duration::from_secs(5)).await.unwrap();
}

/// An engine that closes a line after every second it hears, timed as engines do it: by the sound it got.
async fn hearing_assemblyai(mut ws: Ws, log: Log, begin_delay: Duration) {
    tokio::time::sleep(begin_delay).await;
    ws.send(Message::text(BEGIN)).await.unwrap();
    let mut heard = 0;
    while let Some(Ok(message)) = ws.next().await {
        match message {
            Message::Binary(bytes) => {
                let before = heard / 32_000;
                heard += bytes.len();
                log.lock().unwrap().push(Frame::Binary(bytes.to_vec()));
                for second in before..heard / 32_000 {
                    let words = json!([{ "text": "five", "start": second * 1_000, "end": (second + 1) * 1_000, "word_is_final": true }]);
                    let turn = json!({ "type": "Turn", "transcript": format!("five {second}"), "end_of_turn": true, "turn_is_formatted": true, "words": words });
                    ws.send(Message::text(turn.to_string())).await.unwrap();
                }
            }
            Message::Text(text) if text.as_str().contains("Terminate") => {
                let _ = ws.send(Message::text(TERMINATION)).await;
                let _ = ws.close(None).await;
                return;
            }
            Message::Close(_) => return,
            _ => {}
        }
    }
}

/// The times of the finished lines, as they leave the session.
fn line_times(client: &Client) -> Vec<(u64, u64)> {
    let times = client.events().into_iter().filter_map(|event| match event {
        SttEvent::Final { start_ms: Some(start), end_ms: Some(end), .. } => Some((start, end)),
        _ => None,
    });
    times.collect()
}

#[tokio::test]
async fn a_line_after_captions_were_off_for_half_a_minute_has_the_time_it_was_said() {
    use std::sync::atomic::{AtomicBool, Ordering};
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| hearing_assemblyai(ws, server_log, Duration::ZERO)).await;
    let on = Arc::new(AtomicBool::new(true));
    let options = desktop_lib::stt::stream::SessionOptions::LIVE.with_audio_gate(on.clone());
    let client = start_client_with(grant("assemblyai_v3", port, 50, vec![]), options);
    client.pcm.send(pcm_bytes(32_000, 7)).unwrap();
    wait_for("the first line", Duration::from_secs(5), || line_times(&client).len() == 1).await;
    on.store(false, Ordering::SeqCst);
    client.pcm.send(pcm_bytes(30 * 32_000, 7)).unwrap();
    tokio::time::sleep(Duration::from_millis(300)).await;
    on.store(true, Ordering::SeqCst);
    client.pcm.send(pcm_bytes(32_000, 7)).unwrap();
    wait_for("the second line", Duration::from_secs(5), || line_times(&client).len() == 2).await;
    assert_eq!(binaries(&log).iter().map(Vec::len).sum::<usize>(), 64_000, "nothing went out while captions were off");
    assert_eq!(line_times(&client), [(0, 1_000), (31_000, 32_000)]);
    client.finish(Duration::from_secs(5)).await.unwrap();
}

#[tokio::test]
async fn a_line_of_a_stream_that_opened_late_has_the_time_it_was_said() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| hearing_assemblyai(ws, server_log, Duration::from_millis(400))).await;
    let client = start_client(grant("assemblyai_v3", port, 50, vec![]));
    // Three seconds were said before the engine began: it hears the last one.
    for _ in 0..30 {
        client.pcm.send(pcm_bytes(3_200, 7)).unwrap();
    }
    wait_for("the first line", Duration::from_secs(5), || !line_times(&client).is_empty()).await;
    client.pcm.send(pcm_bytes(32_000, 7)).unwrap();
    wait_for("the second line", Duration::from_secs(5), || line_times(&client).len() == 2).await;
    assert_eq!(line_times(&client), [(2_000, 3_000), (3_000, 4_000)]);
    client.finish(Duration::from_secs(5)).await.unwrap();
}

/// An ElevenLabs stand-in that times a word by all it was sent, silence too: one word for each second of sound.
async fn hearing_elevenlabs(mut ws: Ws, log: Log) {
    ws.send(Message::text(json!({"message_type": "session_started"}).to_string())).await.unwrap();
    let (mut heard, mut word_from) = (0, None);
    while let Some(Ok(msg)) = ws.next().await {
        let Message::Text(text) = msg else { return };
        let frame: Value = serde_json::from_str(text.as_str()).unwrap();
        let sound = base64::engine::general_purpose::STANDARD.decode(frame["audio_base_64"].as_str().unwrap()).unwrap();
        let from = *word_from.get_or_insert(heard);
        heard += sound.len();
        log.lock().unwrap().push(Frame::Text(text.to_string()));
        if sound.iter().all(|byte| *byte == 0) {
            word_from = None;
        } else if heard - from == 32_000 {
            let words = json!([{ "text": "five", "start": from as f64 / 32_000.0, "end": heard as f64 / 32_000.0 }]);
            let line = json!({ "message_type": "committed_transcript_with_timestamps", "text": "five", "words": words });
            ws.send(Message::text(line.to_string())).await.unwrap();
            word_from = None;
        }
    }
}

#[tokio::test]
async fn silence_that_keeps_the_session_open_moves_no_line() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| hearing_elevenlabs(ws, server_log)).await;
    let client = start_client(grant("elevenlabs_realtime", port, 100, vec![]));
    wait_for("the silence", Duration::from_secs(5), || !log.lock().unwrap().is_empty()).await;
    client.pcm.send(pcm_bytes(32_000, 7)).unwrap();
    wait_for("the line", Duration::from_secs(5), || line_times(&client).len() == 1).await;
    assert_eq!(line_times(&client), [(0, 1_000)]);
}

/// A provider that refuses the session as AssemblyAI does when too many start in a minute: an Error message, then a
/// close with code 1008 (`reason` as the close reason).
async fn refusing_assemblyai(mut ws: Ws, error: Option<String>, code: u16, reason: &'static str) {
    use tokio_tungstenite::tungstenite::protocol::CloseFrame;
    use tokio_tungstenite::tungstenite::protocol::frame::coding::CloseCode;
    if let Some(error) = error {
        ws.send(Message::text(error)).await.unwrap();
    }
    let _ = ws.close(Some(CloseFrame { code: CloseCode::from(code), reason: reason.into() })).await;
    while let Some(Ok(_)) = ws.next().await {}
}

#[tokio::test]
async fn a_too_many_sessions_refusal_ends_the_session_with_its_reason() {
    use desktop_lib::stt::one_stream::{Ended, classify};
    let too_many = "Unauthorized Connection: Too many concurrent sessions";
    let cases = [
        (Some(json!({"type": "Error", "error": too_many}).to_string()), "See Error message for details"),
        (Some(json!({"error": too_many}).to_string()), "See Error message for details"),
        (None, too_many),
    ];
    for (error, reason) in cases {
        let (port, _server) = serve(move |ws| refusing_assemblyai(ws, error, 1008, reason)).await;
        let client = start_client(grant("assemblyai_v3", port, 50, vec![]));
        let result = tokio::time::timeout(Duration::from_secs(5), client.task).await.expect("the session should end").unwrap();
        let err = result.expect_err("a refused session is an error, never a clean end");
        assert!(err.contains("1008"), "{err}");
        assert_eq!(classify(&err), Ended::TooManySessions, "{err}");
        assert!(!err.contains("short-lived"), "{err}");
    }
}

#[tokio::test]
async fn a_refusal_for_the_key_or_the_balance_is_never_taken_for_a_busy_minute() {
    use desktop_lib::stt::one_stream::{Ended, classify};
    let error = json!({"type": "Error", "error": "Unauthorized Connection: Insufficient funds"}).to_string();
    let (port, _server) = serve(move |ws| refusing_assemblyai(ws, Some(error), 1008, "See Error message for details")).await;
    let client = start_client(grant("assemblyai_v3", port, 50, vec![]));
    let err = tokio::time::timeout(Duration::from_secs(5), client.task).await.unwrap().unwrap().unwrap_err();
    assert_eq!(classify(&err), Ended::Refused, "{err}");
}

#[tokio::test]
async fn a_normal_close_after_begin_is_still_a_clean_end() {
    use tokio_tungstenite::tungstenite::protocol::CloseFrame;
    use tokio_tungstenite::tungstenite::protocol::frame::coding::CloseCode;
    let (port, _server) = serve(|mut ws| async move {
        ws.send(Message::text(BEGIN)).await.unwrap();
        let _ = ws.close(Some(CloseFrame { code: CloseCode::Normal, reason: "".into() })).await;
        while let Some(Ok(_)) = ws.next().await {}
    })
    .await;
    let client = start_client(grant("assemblyai_v3", port, 50, vec![]));
    let result = tokio::time::timeout(Duration::from_secs(5), client.task).await.unwrap().unwrap();
    assert!(result.is_ok(), "{result:?}");
}

// ---- A Call Assistant session's names on the recording's captions (V23-32) ------------------------------------

/// The recording beside the sessions (its server session).
const REC: Option<&str> = Some("rec-1");

/// A client listening to `terms`, as a captions socket of the recording [`REC`] does.
fn start_captions_client(grant: Grant, terms: &AssistTerms) -> Client {
    start_captions_client_of(grant, terms, REC)
}

/// A client listening to `terms`, as a captions socket of `recording` does.
fn start_captions_client_of(grant: Grant, terms: &AssistTerms, recording: Option<&str>) -> Client {
    let (pcm, pcm_rx) = unbounded_channel();
    let (stop, stop_rx) = watch::channel(false);
    let events = Arc::new(Mutex::new(Vec::new()));
    let sink = events.clone();
    let options = SessionOptions::LIVE.with_terms(terms.listen(recording));
    let task = tokio::spawn(run_session_with(grant, pcm_rx, stop_rx, move |event| sink.lock().unwrap().push(event), options));
    Client { pcm, stop, events, task }
}

/// The session's start or refresh reply's `captions` block (docs/API_ASSIST.md 1.9.0-w).
fn captions_block(names: &[&str]) -> Value {
    json!({"keyterms": names,
           "assemblyai": {"update": {"type": "UpdateConfiguration", "keyterms_prompt": names, "min_turn_silence": 128},
                          "restore": {"type": "UpdateConfiguration", "keyterms_prompt": ["Acme Holdings"], "min_turn_silence": 80}}})
}

/// What the provider was told to change, in order (the grant's own init messages left out).
fn updates(log: &Log) -> Vec<Value> {
    texts(log).into_iter().filter(|t| t["type"] == "UpdateConfiguration" && t.get("min_turn_silence").is_some()).collect()
}

#[tokio::test]
async fn each_assemblyai_caption_stream_gets_its_own_model_s_turn_silence_with_the_names_and_back_at_the_end() {
    // API_ASSIST 1.10.8: `turn_silence` keyed by the `speech_model` in each grant's `ws_url`. A Universal-3.6 Pro
    // stream gets 128 ms while the assistant listens and its 80 again after; a Fast English one 320 both times; a
    // model the server didn't name gets the messages as they came.
    let mut block = captions_block(&["Mehran Foods", "Sara Khan"]);
    block["assemblyai"]["turn_silence"] = json!({"universal-3-6-pro": {"update": 128, "restore": 80},
                                                  "assemblyai-stt-3-7-realtime": {"update": 320, "restore": 320}});
    let terms = AssistTerms::default();
    let mut sockets = Vec::new();
    for (model, update, restore) in [("universal-3-6-pro", 128, 80), ("assemblyai-stt-3-7-realtime", 320, 320), ("universal-streaming-multilingual", 128, 80)] {
        let log: Log = Arc::default();
        let server_log = log.clone();
        let (port, server) = serve(move |ws| assemblyai_server(ws, server_log, Duration::from_millis(20), true, vec![])).await;
        let mut g = grant("assemblyai_v3", port, 50, vec![]);
        g.ws_url = Some(format!("ws://127.0.0.1:{port}/stream?speech_model={model}&encoding=pcm_s16le&token=short-lived"));
        let client = start_captions_client(g, &terms);
        wait_for("Begin", Duration::from_secs(5), || client.events().contains(&SttEvent::Started)).await;
        sockets.push((model, update, restore, log, client, server));
    }
    assert!(terms.session_started("s1", REC, Some(&block), None));
    for (model, update, _, log, _, _) in &sockets {
        wait_for("the update", Duration::from_secs(5), || updates(log).len() == 1).await;
        assert_eq!(updates(log)[0], json!({"type": "UpdateConfiguration", "keyterms_prompt": ["Mehran Foods", "Sara Khan"], "min_turn_silence": update}), "{model}");
    }
    assert!(terms.session_ended("s1"));
    for (model, _, restore, log, client, _server) in sockets {
        wait_for("the restore", Duration::from_secs(5), || updates(&log).len() == 2).await;
        assert_eq!(updates(&log)[1], json!({"type": "UpdateConfiguration", "keyterms_prompt": ["Acme Holdings"], "min_turn_silence": restore}), "{model}");
        client.finish(Duration::from_secs(5)).await.unwrap();
    }
}

#[tokio::test]
async fn an_assemblyai_caption_stream_hears_the_session_s_names_at_its_start_and_its_own_again_at_its_end() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| assemblyai_server(ws, server_log, Duration::from_millis(20), true, vec![])).await;
    let terms = AssistTerms::default();
    let own = json!({"type": "UpdateConfiguration", "keyterms_prompt": ["Acme Holdings"]});
    let client = start_captions_client(grant("assemblyai_v3", port, 50, vec![own.clone()]), &terms);
    wait_for("Begin", Duration::from_secs(5), || client.events().contains(&SttEvent::Started)).await;
    // A reply with no captions block (a server before 1.9.0-w, another engine): nothing is sent.
    assert!(!terms.session_started("s0", REC, None, None));
    assert!(!terms.session_started("s0", REC, Some(&json!({"keyterms": ["Mehran Foods"], "assemblyai": null})), None));
    assert!(!terms.session_ended("s0"));
    // The session starts: its names, and 128 ms of silence before a line ends.
    assert!(terms.session_started("s1", REC, Some(&captions_block(&["Mehran Foods", "Sara Khan"])), None));
    wait_for("the update", Duration::from_secs(5), || updates(&log).len() == 1).await;
    assert_eq!(updates(&log)[0], json!({"type": "UpdateConfiguration", "keyterms_prompt": ["Mehran Foods", "Sara Khan"], "min_turn_silence": 128}));
    // A refresh with new names sends them; the same names again send nothing.
    assert!(terms.session_refreshed("s1", Some(&captions_block(&["Mehran Foods", "Sara Khan", "Laravel"]))));
    wait_for("the refreshed names", Duration::from_secs(5), || updates(&log).len() == 2).await;
    assert!(!terms.session_refreshed("s1", Some(&captions_block(&["Mehran Foods", "Sara Khan", "Laravel"]))));
    // Audio still goes as before.
    client.pcm.send(pcm_bytes(1_600, 4)).unwrap();
    wait_for("audio", Duration::from_secs(5), || !binaries(&log).is_empty()).await;
    // The session ends: the stream's own terms and turn silence again.
    assert!(terms.session_ended("s1"));
    wait_for("the restore", Duration::from_secs(5), || updates(&log).len() == 3).await;
    assert_eq!(updates(&log)[2], json!({"type": "UpdateConfiguration", "keyterms_prompt": ["Acme Holdings"], "min_turn_silence": 80}));
    client.finish(Duration::from_secs(5)).await.unwrap();
    assert_eq!(texts(&log)[0], own, "the grant's own init message first");
    assert_eq!(updates(&log).len(), 3, "nothing else");
}

#[tokio::test]
async fn a_caption_stream_that_opens_while_the_session_runs_hears_its_names_before_any_audio() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| assemblyai_server(ws, server_log, Duration::from_millis(200), true, vec![])).await;
    let terms = AssistTerms::default();
    assert!(terms.session_started("s1", REC, Some(&captions_block(&["Mehran Foods"])), None));
    let client = start_captions_client(grant("assemblyai_v3", port, 50, vec![]), &terms);
    client.pcm.send(pcm_bytes(3_200, 2)).unwrap(); // before Begin
    wait_for("audio", Duration::from_secs(5), || !binaries(&log).is_empty()).await;
    let frames = log.lock().unwrap().clone();
    assert!(matches!(&frames[0], Frame::Text(t) if t.contains("Mehran Foods") && t.contains("\"min_turn_silence\":128")), "{frames:?}");
    assert!(matches!(frames[1], Frame::Binary(_)));
    client.finish(Duration::from_secs(5)).await.unwrap();
    // One that opens once the server answered the session's end sends nothing: its token has the plain terms.
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| assemblyai_server(ws, server_log, Duration::from_millis(20), true, vec![])).await;
    assert!(terms.session_ended("s1"));
    terms.end_answered("s1");
    let client = start_captions_client(grant("assemblyai_v3", port, 50, vec![]), &terms);
    wait_for("Begin", Duration::from_secs(5), || client.events().contains(&SttEvent::Started)).await;
    client.pcm.send(pcm_bytes(1_600, 2)).unwrap();
    wait_for("audio", Duration::from_secs(5), || !binaries(&log).is_empty()).await;
    client.finish(Duration::from_secs(5)).await.unwrap();
    assert!(updates(&log).is_empty());
}

#[tokio::test]
async fn a_caption_stream_whose_token_had_the_names_hears_the_restore_when_the_session_ended_before_its_begin() {
    let terms = AssistTerms::default();
    // Its token asked for while the session ran (the server built the names in), just before a session that started
    // and ended before the provider's Begin, or after the end here but before the server answered it (the server
    // still building the names in): either way its first frame puts the plain terms back.
    for (when, id) in [("during", "s1"), ("before", "s2"), ("after the end, unanswered", "s3")] {
        let log: Log = Arc::default();
        let server_log = log.clone();
        let (port, _server) = serve(move |ws| assemblyai_server(ws, server_log, Duration::from_millis(300), true, vec![])).await;
        if when != "before" {
            assert!(terms.session_started(id, REC, Some(&captions_block(&["Mehran Foods"])), None));
        }
        if when == "after the end, unanswered" {
            assert!(terms.session_ended(id));
        }
        let client = start_captions_client(grant("assemblyai_v3", port, 50, vec![]), &terms);
        if when == "before" {
            assert!(terms.session_started(id, REC, Some(&captions_block(&["Mehran Foods"])), None));
        }
        if when != "after the end, unanswered" {
            assert!(terms.session_ended(id));
        }
        client.pcm.send(pcm_bytes(3_200, 2)).unwrap(); // before Begin
        wait_for("audio", Duration::from_secs(5), || !binaries(&log).is_empty()).await;
        let frames = log.lock().unwrap().clone();
        assert!(matches!(&frames[0], Frame::Text(t) if t.contains("Acme Holdings") && t.contains("\"min_turn_silence\":80")), "{id}: {frames:?}");
        assert!(matches!(frames[1], Frame::Binary(_)), "{id}: before any audio");
        client.finish(Duration::from_secs(5)).await.unwrap();
        assert_eq!(updates(&log).len(), 1, "{id}: the restore only, never the ended session's names");
        terms.end_answered(id);
    }
}

#[tokio::test]
async fn the_next_recording_s_captions_never_send_the_restore_of_a_session_whose_end_was_never_answered() {
    let terms = AssistTerms::default();
    let own = json!({"type": "UpdateConfiguration", "keyterms_prompt": ["Bolt Logistics"]});
    // The session runs beside the first recording, whose captions hear its names.
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| assemblyai_server(ws, server_log, Duration::from_millis(20), true, vec![])).await;
    assert!(terms.session_started("s1", REC, Some(&captions_block(&["Mehran Foods"])), None));
    let first = start_captions_client(grant("assemblyai_v3", port, 50, vec![]), &terms);
    wait_for("the names", Duration::from_secs(5), || updates(&log).len() == 1).await;
    // The real order: the recording stops (its captions with it), then the session ends, and the server never answers
    // that end (no connection).
    first.finish(Duration::from_secs(5)).await.unwrap();
    assert!(terms.session_ended("s1"));
    // The next recording's captions begin: nothing is sent, their own project terms stay.
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| assemblyai_server(ws, server_log, Duration::from_millis(20), true, vec![])).await;
    let next = start_captions_client_of(grant("assemblyai_v3", port, 50, vec![own.clone()]), &terms, Some("rec-2"));
    wait_for("Begin", Duration::from_secs(5), || next.events().contains(&SttEvent::Started)).await;
    next.pcm.send(pcm_bytes(3_200, 2)).unwrap();
    wait_for("audio", Duration::from_secs(5), || !binaries(&log).is_empty()).await;
    next.finish(Duration::from_secs(5)).await.unwrap();
    assert_eq!(texts(&log)[0], own, "its own terms");
    assert!(updates(&log).is_empty(), "never the last session's restore: {:?}", texts(&log));
}

/// An [`AskNames`] that says each time it is asked, for the test to answer as the server would.
fn asking() -> (AskNames, tokio::sync::mpsc::UnboundedReceiver<()>) {
    let (tx, rx) = unbounded_channel();
    (Arc::new(move || {
        let _ = tx.send(());
    }), rx)
}

#[tokio::test]
async fn a_caption_stream_that_begins_before_the_session_brought_names_asks_for_them_and_gets_its_own_back_however_soon_it_ends() {
    let terms = AssistTerms::default();
    let restore = json!({"type": "UpdateConfiguration", "keyterms_prompt": ["Acme Holdings"], "min_turn_silence": 80});
    // The session started with no recording beside it (no names); the recording's captions begin on AssemblyAI while
    // it runs, their token built with its names: they ask the session for them, once.
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| assemblyai_server(ws, server_log, Duration::from_millis(20), true, vec![])).await;
    let (ask, mut asks) = asking();
    assert!(!terms.session_started("s1", REC, None, Some(ask)));
    let client = start_captions_client(grant("assemblyai_v3", port, 50, vec![]), &terms);
    tokio::time::timeout(Duration::from_secs(5), asks.recv()).await.expect("asked at Begin").unwrap();
    // The answer's names go to the stream; its end, long before the session's first refresh, puts its own back.
    assert!(terms.session_refreshed("s1", Some(&captions_block(&["Mehran Foods"]))));
    wait_for("the names", Duration::from_secs(5), || updates(&log).len() == 1).await;
    assert_eq!(updates(&log)[0]["keyterms_prompt"], json!(["Mehran Foods"]));
    assert!(terms.session_ended("s1"));
    wait_for("the restore", Duration::from_secs(5), || updates(&log).len() == 2).await;
    assert_eq!(updates(&log)[1], restore);
    client.finish(Duration::from_secs(5)).await.unwrap();
    assert!(asks.try_recv().is_err(), "asked once");
    terms.end_answered("s1");
    // The session ends before the answer comes: the answer's restore goes all the same, never its names.
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| assemblyai_server(ws, server_log, Duration::from_millis(20), true, vec![])).await;
    let (ask, mut asks) = asking();
    assert!(!terms.session_started("s2", REC, None, Some(ask)));
    let client = start_captions_client(grant("assemblyai_v3", port, 50, vec![]), &terms);
    tokio::time::timeout(Duration::from_secs(5), asks.recv()).await.expect("asked at Begin").unwrap();
    assert!(!terms.session_ended("s2"), "nothing to put back yet");
    assert!(terms.session_refreshed("s2", Some(&captions_block(&["Mehran Foods"]))));
    wait_for("the restore", Duration::from_secs(5), || updates(&log).len() == 1).await;
    client.pcm.send(pcm_bytes(1_600, 2)).unwrap();
    wait_for("audio", Duration::from_secs(5), || !binaries(&log).is_empty()).await;
    client.finish(Duration::from_secs(5)).await.unwrap();
    assert_eq!(updates(&log), vec![restore]);
}

#[tokio::test]
async fn a_caption_stream_on_another_engine_never_hears_of_the_session_s_names() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| elevenlabs_server(ws, server_log, true)).await;
    let terms = AssistTerms::default();
    let client = start_captions_client(grant("elevenlabs_realtime", port, 100, vec![]), &terms);
    wait_for("the session start", Duration::from_secs(5), || client.events().contains(&SttEvent::Started)).await;
    assert!(terms.session_started("s1", REC, Some(&captions_block(&["Mehran Foods"])), None));
    client.pcm.send(pcm_bytes(3_200, 5)).unwrap();
    wait_for("audio", Duration::from_secs(5), || !audio_frames(&log).is_empty()).await;
    assert!(terms.session_ended("s1"));
    tokio::time::sleep(Duration::from_millis(150)).await;
    client.finish(Duration::from_secs(5)).await.unwrap();
    assert!(texts(&log).iter().all(|t| t["type"] != "UpdateConfiguration" && t.get("keyterms_prompt").is_none()), "{:?}", texts(&log));
}

// ---- Soniox (CA-A9: the server's stream when AssemblyAI is busy) -----------------------------------------------

/// The configuration a Soniox grant carries as its one init message (docs/API.md 2.0.0-ba).
fn soniox_config() -> Value {
    json!({"api_key": "temp:short-lived", "model": "stt-rt-v6", "audio_format": "pcm_s16le", "sample_rate": 16000,
           "num_channels": 1, "enable_endpoint_detection": true, "language_hints": ["ur", "en"]})
}

/// What Soniox hears first from [`soniox_config`]'s grant: the configuration without the key, which goes with the
/// connection (MA-01).
fn soniox_frame() -> Value {
    let mut frame = soniox_config();
    frame.as_object_mut().unwrap().remove("api_key");
    frame
}

/// [`serve`], keeping the opening request's `Authorization` and `Sec-WebSocket-Protocol` headers.
// The handshake callback's type is tungstenite's own.
#[allow(clippy::result_large_err)]
async fn serve_seeing_headers<F, Fut>(scenario: F) -> (u16, JoinHandle<()>, Arc<Mutex<(Option<String>, Option<String>)>>)
where
    F: FnOnce(Ws) -> Fut + Send + 'static,
    Fut: Future<Output = ()> + Send + 'static,
{
    use tokio_tungstenite::tungstenite::handshake::server::{Request, Response};
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let port = listener.local_addr().unwrap().port();
    let seen: Arc<Mutex<(Option<String>, Option<String>)>> = Arc::default();
    let keep = seen.clone();
    let handle = tokio::spawn(async move {
        let (stream, _) = listener.accept().await.unwrap();
        let header = |request: &Request, name: &str| request.headers().get(name).and_then(|v| v.to_str().ok()).map(str::to_string);
        let ws = tokio_tungstenite::accept_hdr_async(stream, move |request: &Request, response: Response| {
            *keep.lock().unwrap() = (header(request, "Authorization"), header(request, "Sec-WebSocket-Protocol"));
            Ok(response)
        })
        .await
        .unwrap();
        scenario(ws).await;
    });
    (port, handle, seen)
}

/// Soniox-like server: sends nothing first, logs every frame, answers the first text frame (the configuration) with
/// `replies`, and the empty frame that ends the audio with `last` (its `finished` reply) before closing; without
/// `last` it never answers.
async fn soniox_server(mut ws: Ws, log: Log, replies: Vec<Value>, last: Option<Value>) {
    let mut configured = false;
    while let Some(Ok(message)) = ws.next().await {
        match message {
            Message::Text(text) => {
                let text = text.as_str().to_string();
                log.lock().unwrap().push(Frame::Text(text.clone()));
                if !configured {
                    configured = true;
                    for reply in &replies {
                        ws.send(Message::text(reply.to_string())).await.unwrap();
                    }
                }
                if text.is_empty()
                    && let Some(last) = &last
                {
                    let _ = ws.send(Message::text(last.to_string())).await;
                    let _ = ws.close(None).await;
                    return;
                }
            }
            Message::Binary(bytes) => log.lock().unwrap().push(Frame::Binary(bytes.to_vec())),
            Message::Close(_) => return,
            _ => {}
        }
    }
}

fn finished() -> Option<Value> {
    Some(json!({"tokens": [], "final_audio_proc_ms": 900, "total_audio_proc_ms": 900, "finished": true}))
}

/// From 15 January 2027 Soniox refuses a key sent only in the first message (MA-01): a grant's key goes with the
/// connection as `Authorization: Bearer`, the one way (Soniox refuses the header and the protocols list together), and no
/// frame carries it. `grant`: the stream's grant; `key`: the key it carries.
async fn soniox_keeps_the_key_out_of_every_frame(grant: Grant, key: &str) {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server, seen) = serve_seeing_headers(move |ws| soniox_server(ws, server_log, vec![], finished())).await;
    let mut grant = grant;
    grant.ws_url = Some(format!("ws://127.0.0.1:{port}/transcribe-websocket"));
    let client = start_client(grant);
    wait_for("the start", Duration::from_secs(5), || client.events().contains(&SttEvent::Started)).await;
    client.pcm.send(pcm_bytes(3_200, 7)).unwrap();
    wait_for("the audio", Duration::from_secs(5), || !binaries(&log).is_empty()).await;
    client.finish(Duration::from_secs(5)).await.unwrap();
    let (authorization, protocols) = seen.lock().unwrap().clone();
    assert_eq!(authorization.as_deref(), Some(format!("Bearer {key}").as_str()), "the key goes with the connection");
    assert_eq!(protocols, None, "one way only: not also in the protocols list");
    let frames = log.lock().unwrap().clone();
    assert_eq!(frames[0], Frame::Text(soniox_frame().to_string()), "the configuration first, without the key");
    for frame in &frames {
        if let Frame::Text(text) = frame {
            assert!(!text.contains("api_key") && !text.contains(key), "no frame carries the key: {text}");
        }
    }
}

#[test]
fn a_soniox_grant_sends_one_key_with_the_connection_its_own_first_and_no_frame_keeps_one() {
    use desktop_lib::stt::stream::soniox_opening;
    // A grant of API 2.0.0-ck: its key, and frames as they are.
    let mut new = grant("soniox_rt_header", 1, 50, vec![soniox_frame()]);
    new.api_key = Some("snx_temp_a".into());
    assert_eq!(soniox_opening(&new), (Some("snx_temp_a".into()), vec![soniox_frame()]));
    // An older server's: the key out of its first message.
    assert_eq!(soniox_opening(&grant("soniox_rt", 1, 50, vec![soniox_config()])), (Some("temp:short-lived".into()), vec![soniox_frame()]));
    // Both (a server mid-change): the grant's own key, and still none in a frame.
    new.init_messages = vec![soniox_config()];
    assert_eq!(soniox_opening(&new), (Some("snx_temp_a".into()), vec![soniox_frame()]));
    // Neither: no key to send (Soniox refuses the stream, as it would any without a key).
    assert_eq!(soniox_opening(&grant("soniox_rt", 1, 50, vec![soniox_frame()])), (None, vec![soniox_frame()]));
}

#[tokio::test]
async fn a_soniox_grant_of_api_2_0_0_ck_sends_its_key_with_the_connection_never_in_a_message() {
    let mut grant = grant("soniox_rt_header", 0, 50, vec![soniox_frame()]);
    grant.api_key = Some("snx_temp_short-lived".into());
    soniox_keeps_the_key_out_of_every_frame(grant, "snx_temp_short-lived").await;
}

#[tokio::test]
async fn an_older_servers_soniox_grant_has_its_key_moved_from_the_first_message_to_the_connection() {
    soniox_keeps_the_key_out_of_every_frame(grant("soniox_rt", 0, 50, vec![soniox_config()]), "temp:short-lived").await;
}

#[tokio::test]
async fn soniox_hears_its_configuration_first_then_binary_audio_and_starts_without_waiting_for_a_reply() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| soniox_server(ws, server_log, vec![], finished())).await;
    let client = start_client(grant("soniox_rt", port, 50, vec![soniox_config()]));
    // Soniox sends nothing first: the session has started once its configuration went.
    wait_for("the start", Duration::from_secs(5), || client.events().contains(&SttEvent::Started)).await;
    let audio = pcm_bytes(3_200, 7);
    client.pcm.send(audio.clone()).unwrap();
    wait_for("the audio", Duration::from_secs(5), || binaries(&log).concat().len() >= audio.len()).await;
    let frames = log.lock().unwrap().clone();
    assert_eq!(frames[0], Frame::Text(soniox_frame().to_string()), "the configuration is the first frame, without the key");
    assert_eq!(binaries(&log), vec![audio[..1_600].to_vec(), audio[1_600..].to_vec()], "binary PCM in the grant's 50 ms frames");
    assert_eq!(texts(&log), vec![soniox_frame()], "nothing else as text while audio flows");
    client.finish(Duration::from_secs(5)).await.unwrap();
}

#[tokio::test]
async fn soniox_gets_shorter_pieces_than_the_others_take_as_short_as_the_grant_says_and_never_under_20_ms() {
    for (frame_ms, expected) in [(10u32, 640usize), (20, 640), (50, 1_600), (1_000, 8_000)] {
        let log: Log = Arc::default();
        let server_log = log.clone();
        let (port, _server) = serve(move |ws| soniox_server(ws, server_log, vec![], finished())).await;
        let client = start_client(grant("soniox_rt", port, frame_ms, vec![soniox_config()]));
        client.pcm.send(pcm_bytes(expected * 3, 1)).unwrap();
        wait_for("three pieces", Duration::from_secs(5), || binaries(&log).len() >= 3).await;
        client.finish(Duration::from_secs(5)).await.unwrap();
        assert_eq!(binaries(&log).iter().map(Vec::len).collect::<Vec<_>>(), [expected; 3], "frame_ms {frame_ms}");
    }
}

/// A weak line with the short pieces of a translated call: whoever hands the sound over never waits for the line, and once
/// it takes something again every piece arrives, once and in its order.
#[tokio::test]
async fn on_a_weak_line_short_pieces_hold_nobody_up_and_none_is_lost() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve_slowly(move |mut ws| async move {
        let Some(Ok(Message::Text(_))) = ws.next().await else { panic!("the configuration comes first") };
        ws.send(Message::text(json!({"tokens": [], "final_audio_proc_ms": 0, "total_audio_proc_ms": 0}).to_string())).await.unwrap();
        // For two seconds it takes nothing.
        tokio::time::sleep(Duration::from_secs(2)).await;
        soniox_server(ws, server_log, vec![], finished()).await;
    })
    .await;
    let options = desktop_lib::stt::stream::SessionOptions::LIVE.with_resume(Some(ResumeTiming::SONIOX));
    let client = start_client_with(grant("soniox_rt_header", port, 20, vec![soniox_config()]), options);
    wait_for("it hears", Duration::from_secs(5), || client.events().contains(&SttEvent::Started)).await;
    // A minute in the recorder's steps of 10 ms, each with its number: more than is on its way at one time.
    let said: Vec<Vec<u8>> = (0..6_000u32).map(|n| n.to_le_bytes().repeat(80)).collect();
    let begins = std::time::Instant::now();
    for step in &said {
        client.pcm.send(step.clone()).unwrap();
    }
    assert!(begins.elapsed() < Duration::from_secs(1), "the recorder waited {:?}", begins.elapsed());
    wait_for("the line takes nothing", Duration::from_secs(1), || binaries(&log).is_empty()).await;
    wait_for("all of it", Duration::from_secs(20), || binaries(&log).len() >= 3_000).await;
    client.finish(Duration::from_secs(5)).await.unwrap();
    let heard = binaries(&log);
    assert!(heard.iter().all(|piece| piece.len() == 640), "whole pieces of 20 ms");
    assert!(heard.concat() == said.concat(), "every step, once and in its order");
}

#[tokio::test]
async fn soniox_tokens_make_a_growing_partial_and_end_closes_the_line_as_a_final_with_its_times() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let replies = vec![
        json!({"tokens": [{"text": "Hello", "start_ms": 120, "end_ms": 480, "confidence": 0.98, "is_final": true, "language": "en"},
                          {"text": " wor", "start_ms": 520, "end_ms": 640, "confidence": 0.6, "is_final": false, "language": "en"}]}),
        // The same changing part again: nothing new to show.
        json!({"tokens": [{"text": " wor", "start_ms": 520, "end_ms": 640, "is_final": false}]}),
        json!({"tokens": [{"text": " world", "start_ms": 520, "end_ms": 900, "is_final": true}, {"text": "<end>", "is_final": true}]}),
        json!({"tokens": [{"text": "Next", "start_ms": 1_400, "end_ms": 1_600, "is_final": false}]}),
    ];
    let (port, _server) = serve(move |ws| soniox_server(ws, server_log, replies, finished())).await;
    let client = start_client(grant("soniox_rt", port, 50, vec![soniox_config()]));
    wait_for("the lines", Duration::from_secs(5), || client.events().len() >= 4).await;
    tokio::time::sleep(Duration::from_millis(100)).await;
    assert_eq!(
        client.events(),
        vec![
            SttEvent::Started,
            SttEvent::Partial { text: "Hello wor".into() },
            SttEvent::Final { text: "Hello world".into(), start_ms: Some(120), end_ms: Some(900) },
            SttEvent::Partial { text: "Next".into() },
        ]
    );
    client.finish(Duration::from_secs(5)).await.unwrap();
}

#[tokio::test]
async fn stopping_soniox_sends_the_last_audio_then_an_empty_frame_and_its_finished_reply_ends_the_session() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let last = json!({"tokens": [{"text": "Thank", "start_ms": 0, "end_ms": 300, "is_final": true},
                                 {"text": " you", "start_ms": 300, "end_ms": 500, "is_final": true}], "finished": true});
    let (port, _server) = serve(move |ws| soniox_server(ws, server_log, vec![], Some(last))).await;
    let client = start_client(grant("soniox_rt", port, 50, vec![soniox_config()]));
    wait_for("the start", Duration::from_secs(5), || client.events().contains(&SttEvent::Started)).await;
    client.pcm.send(pcm_bytes(2_000, 3)).unwrap(); // one whole frame and a remainder
    wait_for("the first frame", Duration::from_secs(5), || binaries(&log).len() == 1).await;
    let events = client.events.clone();
    client.finish(Duration::from_secs(5)).await.unwrap();
    let frames = log.lock().unwrap().clone();
    assert_eq!(frames.last(), Some(&Frame::Text(String::new())), "an empty frame ends the stream");
    assert_eq!(binaries(&log).concat().len(), 3_200, "the remainder went, padded to a whole frame, before the end");
    let events = events.lock().unwrap().clone();
    assert_eq!(
        events[1..],
        [SttEvent::Final { text: "Thank you".into(), start_ms: Some(0), end_ms: Some(500) }, SttEvent::Terminated],
        "the last line, then the confirmed end"
    );
}

#[tokio::test]
async fn soniox_that_never_finishes_does_not_hold_the_session_open() {
    let (port, _server) = serve(move |ws| soniox_server(ws, Arc::default(), vec![], None)).await;
    let client = start_client(grant("soniox_rt", port, 50, vec![soniox_config()]));
    wait_for("the start", Duration::from_secs(5), || client.events().contains(&SttEvent::Started)).await;
    client.finish(Duration::from_secs(8)).await.unwrap();
}

#[tokio::test]
async fn a_busy_soniox_ends_the_session_with_its_code_and_is_taken_as_a_busy_provider() {
    use desktop_lib::stt::one_stream::{Ended, classify};
    use desktop_lib::stt::protocol::soniox_code;
    for (code, ended) in [(429, Ended::TooManySessions), (503, Ended::TooManySessions), (401, Ended::Refused), (408, Ended::Dropped)] {
        let error = json!({"tokens": [], "error_code": code, "error_message": "Refused for now."});
        let (port, _server) = serve(move |ws| soniox_server(ws, Arc::default(), vec![error], None)).await;
        let client = start_client(grant("soniox_rt", port, 50, vec![soniox_config()]));
        let events = client.events.clone();
        let ended_with = tokio::time::timeout(Duration::from_secs(5), client.task)
            .await
            .expect("the error ends the session")
            .expect("task panicked")
            .expect_err("an error reply is the session's error");
        assert_eq!(soniox_code(&ended_with), Some(code), "{ended_with}");
        assert_eq!(classify(&ended_with), ended, "{ended_with}");
        assert!(!events.lock().unwrap().contains(&SttEvent::Started), "refused at once: never started ({code})");
    }
}

#[tokio::test]
async fn a_quiet_soniox_stream_is_kept_alive_with_its_own_message() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| soniox_server(ws, server_log, vec![], finished())).await;
    let options = desktop_lib::stt::stream::SessionOptions::LIVE.with_keepalive(Duration::from_millis(300));
    let client = start_client_with(grant("soniox_rt", port, 50, vec![soniox_config()]), options);
    tokio::time::sleep(Duration::from_millis(1_100)).await;
    let alive = texts(&log).iter().filter(|v| **v == json!({"type": "keepalive"})).count();
    assert!(alive >= 2, "{:?}", texts(&log));
    assert_eq!(keepalives(&log), 0, "never AssemblyAI's KeepAlive");
    client.finish(Duration::from_secs(5)).await.unwrap();
}

#[tokio::test]
async fn a_soniox_stream_never_hears_of_a_call_assistant_session_s_names() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| soniox_server(ws, server_log, vec![], finished())).await;
    let terms = AssistTerms::default();
    let client = start_captions_client(grant("soniox_rt", port, 50, vec![soniox_config()]), &terms);
    wait_for("the start", Duration::from_secs(5), || client.events().contains(&SttEvent::Started)).await;
    assert!(terms.session_started("s1", REC, Some(&captions_block(&["Mehran Foods"])), None));
    client.pcm.send(pcm_bytes(1_600, 1)).unwrap();
    wait_for("the audio", Duration::from_secs(5), || !binaries(&log).is_empty()).await;
    assert!(terms.session_ended("s1"));
    tokio::time::sleep(Duration::from_millis(150)).await;
    client.finish(Duration::from_secs(5)).await.unwrap();
    let frames = log.lock().unwrap().clone();
    let said: Vec<_> = frames.iter().filter_map(|f| if let Frame::Text(t) = f { Some(t.clone()) } else { None }).collect();
    assert_eq!(said, [soniox_frame().to_string(), String::new()], "its configuration and its end only");
}

#[tokio::test]
async fn soniox_has_started_at_its_first_reply_never_at_its_setup_frame_and_hears_the_audio_meanwhile() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |mut ws: Ws| async move {
        // The configuration, then the first audio, and only then a first (empty) reply.
        let mut frames = 0;
        while let Some(Ok(message)) = ws.next().await {
            match message {
                Message::Text(text) => server_log.lock().unwrap().push(Frame::Text(text.as_str().to_string())),
                Message::Binary(bytes) => server_log.lock().unwrap().push(Frame::Binary(bytes.to_vec())),
                _ => return,
            }
            frames += 1;
            if frames == 2 {
                tokio::time::sleep(Duration::from_millis(400)).await;
                let hi = json!({"tokens": [{"text": "Hi", "start_ms": 0, "end_ms": 240, "confidence": 0.9, "is_final": false}],
                                "final_audio_proc_ms": 0, "total_audio_proc_ms": 300});
                ws.send(Message::text(hi.to_string())).await.unwrap();
            }
        }
    })
    .await;
    let client = start_client(grant("soniox_rt", port, 50, vec![soniox_config()]));
    client.pcm.send(pcm_bytes(1_600, 2)).unwrap();
    wait_for("the audio", Duration::from_secs(5), || !binaries(&log).is_empty()).await;
    assert!(!client.events().contains(&SttEvent::Started), "the audio goes at once, the start waits for Soniox");
    let asked = std::time::Instant::now();
    wait_for("the first reply", Duration::from_secs(5), || client.events().len() >= 2).await;
    assert!(asked.elapsed() < desktop_lib::stt::stream::SONIOX_GRACE, "at its first reply, not the grace's end");
    // The start comes with that reply, right before its words: never the grace's own.
    assert_eq!(client.events(), [SttEvent::Started, SttEvent::Partial { text: "Hi".into() }]);
    client.finish(Duration::from_secs(8)).await.unwrap();
}

#[tokio::test]
async fn a_soniox_that_reads_and_never_replies_starts_at_the_grace_and_still_ends_on_a_stop_with_its_end_frame() {
    use desktop_lib::stt::stream::{SONIOX_GRACE, TERMINATE_WAIT};
    let log: Log = Arc::default();
    let server_log = log.clone();
    let (port, _server) = serve(move |ws| soniox_server(ws, server_log, vec![], None)).await;
    let asked = std::time::Instant::now();
    let client = start_client(grant("soniox_rt", port, 50, vec![soniox_config()]));
    client.pcm.send(pcm_bytes(3_200, 3)).unwrap();
    wait_for("the start", Duration::from_secs(5), || client.events().contains(&SttEvent::Started)).await;
    assert!(asked.elapsed() >= SONIOX_GRACE, "only once the grace passed");
    assert_eq!(client.events(), [SttEvent::Started]);
    client.finish(TERMINATE_WAIT + Duration::from_secs(1)).await.unwrap();
    let frames = log.lock().unwrap().clone();
    assert_eq!(frames.first(), Some(&Frame::Text(soniox_frame().to_string())));
    assert_eq!(frames.last(), Some(&Frame::Text(String::new())), "the empty frame that ends the audio is the last: {frames:?}");
}

#[tokio::test]
async fn a_quiet_soniox_that_answers_its_ping_goes_on() {
    use std::sync::atomic::{AtomicUsize, Ordering::SeqCst};
    // It reads everything and never replies, but answers each ping (as a quiet Soniox does during silence).
    let pings = Arc::new(AtomicUsize::new(0));
    let counted = pings.clone();
    let (port, _server) = serve(move |mut ws: Ws| async move {
        while let Some(Ok(message)) = ws.next().await {
            match message {
                Message::Ping(data) => {
                    counted.fetch_add(1, SeqCst);
                    let _ = ws.send(Message::Pong(data)).await;
                }
                Message::Close(_) => return,
                _ => {}
            }
        }
    })
    .await;
    let options = SessionOptions::LIVE.with_quiet(Duration::from_millis(800));
    let client = start_client_with(grant("soniox_rt", port, 50, vec![soniox_config()]), options);
    tokio::time::sleep(Duration::from_millis(3_500)).await;
    assert!(pings.load(SeqCst) >= 3, "a ping each quiet 800 ms: {}", pings.load(SeqCst));
    assert!(!client.task.is_finished(), "each pong keeps it");
    assert_eq!(client.events(), [SttEvent::Started], "started by the grace, nothing else");
    client.finish(Duration::from_secs(5)).await.unwrap();
}

#[tokio::test]
async fn a_soniox_that_answers_neither_its_audio_nor_a_ping_has_dropped() {
    use desktop_lib::stt::one_stream::{Ended, classify};
    // It takes the connection and reads nothing more: no reply, no pong.
    let (port, _server) = serve(move |ws: Ws| async move {
        tokio::time::sleep(Duration::from_secs(20)).await;
        drop(ws);
    })
    .await;
    let quiet = Duration::from_secs(2);
    let asked = std::time::Instant::now();
    let client = start_client_with(grant("soniox_rt", port, 50, vec![soniox_config()]), SessionOptions::LIVE.with_quiet(quiet));
    client.pcm.send(pcm_bytes(3_200, 4)).unwrap();
    let events = client.events.clone();
    let ended = tokio::time::timeout(Duration::from_secs(8), client.task).await.expect("it ends by itself").unwrap();
    let error = ended.expect_err("dropped");
    assert_eq!(classify(&error), Ended::Dropped, "{error}");
    assert!(asked.elapsed() >= quiet + quiet / 2, "the ping, then half as long again: {:?}", asked.elapsed());
    assert_eq!(*events.lock().unwrap(), [SttEvent::Started], "live once the grace passed, until then");
}

#[tokio::test]
async fn every_soniox_reply_puts_its_ping_off() {
    use desktop_lib::stt::one_stream::{Ended, classify};
    // It never reads (so never answers a ping) but replies every 500 ms for 3 s, then goes quiet.
    let (port, _server) = serve(move |ws: Ws| async move {
        let (mut write, _read) = ws.split();
        for _ in 0..6 {
            tokio::time::sleep(Duration::from_millis(500)).await;
            let reply = json!({"tokens": [], "final_audio_proc_ms": 0, "total_audio_proc_ms": 100});
            if write.send(Message::text(reply.to_string())).await.is_err() {
                return;
            }
        }
        tokio::time::sleep(Duration::from_secs(20)).await;
    })
    .await;
    let quiet = Duration::from_millis(900);
    let client = start_client_with(grant("soniox_rt", port, 50, vec![soniox_config()]), SessionOptions::LIVE.with_quiet(quiet));
    tokio::time::sleep(Duration::from_millis(2_800)).await;
    assert!(!client.task.is_finished(), "each reply within 900 ms: never pinged unanswered");
    // Quiet from about 3 s: pinged at 3.9 s, dropped at about 4.35 s.
    let asked = std::time::Instant::now();
    let ended = tokio::time::timeout(Duration::from_secs(5), client.task).await.expect("it ends by itself").unwrap();
    assert_eq!(classify(&ended.expect_err("dropped")), Ended::Dropped);
    assert!(asked.elapsed() >= Duration::from_millis(1_000), "counted from its last reply, not from the start: {:?}", asked.elapsed());
}

#[tokio::test]
async fn a_quiet_soniox_has_started_once_the_grace_passed_with_no_error_and_no_close() {
    let (port, _server) = serve(move |ws| soniox_server(ws, Arc::default(), vec![], finished())).await;
    let client = start_client(grant("soniox_rt", port, 50, vec![soniox_config()]));
    let asked = std::time::Instant::now();
    tokio::time::sleep(desktop_lib::stt::stream::SONIOX_GRACE - Duration::from_millis(400)).await;
    assert!(!client.events().contains(&SttEvent::Started), "not before the grace");
    wait_for("the start", Duration::from_secs(5), || client.events().contains(&SttEvent::Started)).await;
    assert!(asked.elapsed() >= desktop_lib::stt::stream::SONIOX_GRACE);
    client.finish(Duration::from_secs(5)).await.unwrap();
    // Closed before the grace: never started.
    let (port, _server) = serve(move |mut ws: Ws| async move {
        let _ = ws.next().await;
        let _ = ws.close(None).await;
    })
    .await;
    let client = start_client(grant("soniox_rt", port, 50, vec![soniox_config()]));
    let events = client.events.clone();
    let _ = tokio::time::timeout(Duration::from_secs(5), client.task).await.expect("the close ends it");
    assert!(!events.lock().unwrap().contains(&SttEvent::Started));
}

#[tokio::test]
async fn a_soniox_that_hangs_before_its_stream_opens_never_starts() {
    // Its socket takes the connection and never answers: the session never says it started (the stream's open timeout
    // ends it, one_stream's OPEN_TIMEOUT).
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let port = listener.local_addr().unwrap().port();
    let _held = tokio::spawn(async move {
        let (socket, _) = listener.accept().await.unwrap();
        tokio::time::sleep(Duration::from_secs(30)).await;
        drop(socket);
    });
    let client = start_client(grant("soniox_rt", port, 50, vec![soniox_config()]));
    tokio::time::sleep(desktop_lib::stt::stream::SONIOX_GRACE + Duration::from_millis(500)).await;
    assert!(client.events().is_empty(), "{:?}", client.events());
    assert!(!client.task.is_finished(), "it waits: the stream's open timeout decides");
    // Stopped meanwhile: it ends by itself at once, nothing opened (the stream never waits out its limit for it).
    let events = client.events.clone();
    client.finish(Duration::from_secs(1)).await.expect("nothing to close");
    assert!(events.lock().unwrap().is_empty());
}

#[tokio::test]
async fn a_provider_that_never_finishes_opening_is_given_up_after_the_limit_as_a_dropped_connection() {
    use desktop_lib::stt::one_stream::{Ended, OPEN_TIMEOUT, classify};
    use desktop_lib::stt::stream::open_within;
    let (stop, stop_rx) = watch::channel(false);
    // A handshake that never ends: the limit ends the wait, a dropped connection (opened again later).
    let limit = Duration::from_millis(200);
    let started = std::time::Instant::now();
    let error = open_within(std::future::pending::<Result<(), String>>(), limit, &stop_rx).await.expect_err("given up");
    assert!(started.elapsed() >= limit && started.elapsed() < Duration::from_secs(2), "{:?}", started.elapsed());
    assert_eq!(classify(&error), Ended::Dropped, "{error}");
    // Opened: its socket. Stopped meanwhile: nothing, at once, whatever the limit.
    assert_eq!(open_within(async { Ok::<_, String>(7) }, limit, &stop_rx).await, Ok(Some(7)));
    let waiting = tokio::spawn(async move { open_within(std::future::pending::<Result<(), String>>(), OPEN_TIMEOUT, &stop_rx).await });
    tokio::time::sleep(Duration::from_millis(50)).await;
    stop.send(true).unwrap();
    assert_eq!(tokio::time::timeout(Duration::from_secs(1), waiting).await.expect("at once").unwrap(), Ok(None));
    // A refused connection is its error, as before.
    let (_kept, stopped_not) = watch::channel(false);
    let refused = open_within(async { Err::<(), _>("HTTP error: 401 Unauthorized") }, limit, &stopped_not).await.expect_err("refused");
    assert_eq!(refused, "connect: HTTP error: 401 Unauthorized");
}

#[tokio::test]
async fn dictation_on_soniox_sends_its_configuration_and_its_last_words_come_within_the_wait_after_the_empty_frame() {
    let log: Log = Arc::default();
    let server_log = log.clone();
    let dictation = json!({"api_key": "temp:short-lived", "model": "stt-rt-v6", "audio_format": "pcm_s16le", "sample_rate": 16000,
                           "num_channels": 1, "enable_endpoint_detection": true, "language_hints": ["en"]});
    let (port, _server) = serve(move |mut ws: Ws| async move {
        while let Some(Ok(message)) = ws.next().await {
            match message {
                Message::Text(text) => {
                    let end = text.as_str().is_empty();
                    server_log.lock().unwrap().push(Frame::Text(text.as_str().to_string()));
                    if end {
                        // Soniox finishes what it heard, then its last reply.
                        tokio::time::sleep(Duration::from_millis(1_200)).await;
                        let last = json!({"tokens": [{"text": "Send the invoice today.", "start_ms": 0, "end_ms": 1400, "is_final": true}], "finished": true});
                        let _ = ws.send(Message::text(last.to_string())).await;
                        let _ = ws.close(None).await;
                        return;
                    }
                }
                Message::Binary(bytes) => server_log.lock().unwrap().push(Frame::Binary(bytes.to_vec())),
                _ => return,
            }
        }
    })
    .await;
    let client = start_client_with(grant("soniox_rt", port, 50, vec![dictation.clone()]), SessionOptions::DICTATION);
    client.pcm.send(pcm_bytes(3_200, 4)).unwrap();
    wait_for("the audio", Duration::from_secs(5), || binaries(&log).len() == 2).await;
    let events = client.events.clone();
    let stopped = std::time::Instant::now();
    client.finish(Duration::from_secs(5)).await.unwrap();
    assert!(stopped.elapsed() < Duration::from_secs(3), "within TERMINATE_WAIT");
    let mut keyless = dictation.clone();
    keyless.as_object_mut().unwrap().remove("api_key");
    assert_eq!(texts(&log)[0], keyless, "the dictation's configuration first, without the key (MA-01)");
    assert_eq!(log.lock().unwrap().last(), Some(&Frame::Text(String::new())));
    let events = events.lock().unwrap().clone();
    assert!(events.contains(&SttEvent::Final { text: "Send the invoice today.".into(), start_ms: Some(0), end_ms: Some(1400) }), "{events:?}");
    assert_eq!(events.last(), Some(&SttEvent::Terminated));
}

// ---- A token that ran out before its stream opened (API 2.0.0-by) --------------------------------------------------

/// A port nothing listens on: a socket to it fails to open.
fn dead_port() -> u16 {
    std::net::TcpListener::bind("127.0.0.1:0").unwrap().local_addr().unwrap().port()
}

/// `grant` whose time to open is over (`over`) or still to come.
fn opening_by(grant: Grant, over: bool) -> Grant {
    Grant { redeem_by: Some(if over { "2000-01-01T00:00:00Z" } else { "2999-01-01T00:00:00Z" }.into()), ..grant }
}

/// A new grant from `next`, counting the asks in `asked`.
fn fresh_from(next: Grant, asked: &Arc<std::sync::atomic::AtomicUsize>) -> Fresh {
    let asked = asked.clone();
    Fresh::new(move || {
        asked.fetch_add(1, std::sync::atomic::Ordering::SeqCst);
        let next = next.clone();
        Box::pin(async move { Some(next) })
    })
}

#[tokio::test]
async fn a_token_that_ran_out_before_its_stream_opened_is_asked_for_again_once_before_anything_is_said() {
    use std::sync::atomic::{AtomicUsize, Ordering};
    let (port, server) = serve(|mut ws| async move {
        ws.send(Message::text(BEGIN)).await.unwrap();
        while let Some(Ok(message)) = ws.next().await {
            if let Message::Text(text) = &message
                && text.as_str().contains("Terminate")
            {
                ws.send(Message::text(TERMINATION)).await.unwrap();
                break;
            }
        }
    })
    .await;
    // The slow network let the first token's 15 s pass: a new one opens the stream; nothing went to the caller first.
    let asked = Arc::new(AtomicUsize::new(0));
    let first = opening_by(grant("assemblyai_v3", dead_port(), 50, vec![]), true);
    let (_pcm, pcm_rx) = unbounded_channel::<Vec<u8>>();
    let (stop, stop_rx) = watch::channel(false);
    let events: Arc<Mutex<Vec<SttEvent>>> = Arc::default();
    let heard = events.clone();
    let options = SessionOptions::LIVE.with_fresh(fresh_from(opening_by(grant("assemblyai_v3", port, 50, vec![]), false), &asked));
    let session = tokio::spawn(run_session_with(first, pcm_rx, stop_rx, move |event| heard.lock().unwrap().push(event), options));
    wait_for("the new token's stream starts", Duration::from_secs(5), || events.lock().unwrap().contains(&SttEvent::Started)).await;
    assert_eq!(events.lock().unwrap()[0], SttEvent::Started, "nothing before it");
    stop.send(true).unwrap();
    assert_eq!(session.await.unwrap(), Ok(()));
    server.await.unwrap();
    assert_eq!(asked.load(Ordering::SeqCst), 1);

    // Once: the new token's time ran out too; no third, and the end reads as a dropped connection (a new token later).
    let asked = Arc::new(AtomicUsize::new(0));
    let again = opening_by(grant("assemblyai_v3", dead_port(), 50, vec![]), true);
    let (_pcm, pcm_rx) = unbounded_channel::<Vec<u8>>();
    let (_stop, stop_rx) = watch::channel(false);
    let options = SessionOptions::LIVE.with_fresh(fresh_from(again.clone(), &asked));
    let ended = run_session_with(again, pcm_rx, stop_rx, |_| {}, options).await.expect_err("it never opened");
    assert_eq!(asked.load(Ordering::SeqCst), 1);
    assert_eq!(classify(&ended), Ended::Dropped, "{ended}");

    // A token whose time has not run out: its own failure, no new token.
    let asked = Arc::new(AtomicUsize::new(0));
    for not_yet in [opening_by(grant("assemblyai_v3", dead_port(), 50, vec![]), false), grant("assemblyai_v3", dead_port(), 50, vec![])] {
        let (_pcm, pcm_rx) = unbounded_channel::<Vec<u8>>();
        let (_stop, stop_rx) = watch::channel(false);
        let options = SessionOptions::LIVE.with_fresh(fresh_from(grant("assemblyai_v3", port, 50, vec![]), &asked));
        assert!(run_session_with(not_yet, pcm_rx, stop_rx, |_| {}, options).await.is_err());
    }
    assert_eq!(asked.load(Ordering::SeqCst), 0);
}

#[tokio::test]
async fn a_token_refused_once_its_time_ran_out_reads_as_a_dropped_stream_not_a_refusal_for_good() {
    use tokio_tungstenite::tungstenite::protocol::CloseFrame;
    use tokio_tungstenite::tungstenite::protocol::frame::coding::CloseCode;
    // An engine that refuses a token whose time is over (a 1008 at the start) and no new token to be had.
    let (port, _server) = serve(|mut ws| async move {
        let _ = ws.close(Some(CloseFrame { code: CloseCode::Policy, reason: "Unauthorized connection: token expired".into() })).await;
    })
    .await;
    let (_pcm, pcm_rx) = unbounded_channel::<Vec<u8>>();
    let (_stop, stop_rx) = watch::channel(false);
    let ended = run_session_with(opening_by(grant("assemblyai_v3", port, 50, vec![]), true), pcm_rx, stop_rx, |_| {}, SessionOptions::LIVE).await.expect_err("refused");
    assert_eq!(ended, TOKEN_RAN_OUT_ERROR);
    assert_eq!(classify(&ended), Ended::Dropped);
}

// ---- An engine that is full ----------------------------------------------------------------------------------------

/// Soniox with no room: it takes the key and the configuration, hears sound for a moment, then refuses.
async fn full_soniox(mut ws: Ws, log: Log) {
    while let Some(Ok(message)) = ws.next().await {
        if let Message::Binary(bytes) = message {
            log.lock().unwrap().push(Frame::Binary(bytes.to_vec()));
            break;
        }
    }
    let full = r#"{"error_code":429,"error_message":"Concurrent requests limit for real-time transcription has been exceeded for your organization"}"#;
    let _ = ws.send(Message::text(full)).await;
    let _ = ws.close(None).await;
}

/// A dictation on a full Soniox. `next`: the grant its server gives instead, `after` so long.
fn dictation_on_a_full_engine(full: u16, next: Option<Grant>, after: Duration) -> Client {
    let (pcm, pcm_rx) = unbounded_channel();
    let (stop, stop_rx) = watch::channel(false);
    let events = Arc::new(Mutex::new(Vec::new()));
    let sink = events.clone();
    let another = Fresh::new(move || {
        let next = next.clone();
        Box::pin(async move {
            tokio::time::sleep(after).await;
            next
        })
    });
    let task = tokio::spawn(async move {
        let mut usage = SessionUsage::default();
        let options = SessionOptions::DICTATION.with_another(another);
        run_session_into(grant("soniox_rt_header", full, 60, vec![json!({"model": "stt-rt-v6"})]), pcm_rx, stop_rx, move |event| sink.lock().unwrap().push(event), options, &mut usage).await
    });
    Client { pcm, stop, events, task }
}

/// Loud sound, so that no piece of it counts as silence that may be left out.
fn loud_speech(pieces: usize) -> Vec<Vec<u8>> {
    (0..pieces).map(|n| (0..1_600u32).flat_map(|i| (((i * 37 + n as u32 * 101) % 12_000) as i16 + 3_000).to_le_bytes()).collect()).collect()
}

#[tokio::test]
async fn a_dictation_on_a_full_engine_goes_on_at_another_one_with_every_piece_of_its_sound_once() {
    let (refused, heard): (Log, Log) = Default::default();
    let (full, _) = serve({ let log = refused.clone(); move |ws| full_soniox(ws, log) }).await;
    let (other, server) = serve({ let log = heard.clone(); move |ws| assemblyai_server(ws, log, Duration::from_millis(50), true, vec![]) }).await;
    let client = dictation_on_a_full_engine(full, Some(grant("assemblyai_v3", other, 50, vec![])), Duration::from_millis(300));
    let said = loud_speech(12);
    for piece in &said {
        client.pcm.send(piece.clone()).unwrap();
        tokio::time::sleep(Duration::from_millis(40)).await;
    }
    wait_for("the other engine", Duration::from_secs(5), || !binaries(&heard).is_empty()).await;
    assert!(!binaries(&refused).is_empty(), "the full engine had got some of it");
    client.finish(Duration::from_secs(10)).await.unwrap();
    server.await.unwrap();
    assert_eq!(binaries(&heard).concat(), said.concat(), "nothing missing, nothing twice, in order");
}

#[tokio::test]
async fn a_dictation_that_is_over_before_another_engine_came_is_still_heard_whole() {
    let (refused, heard): (Log, Log) = Default::default();
    let (full, _) = serve({ let log = refused.clone(); move |ws| full_soniox(ws, log) }).await;
    let turn = r#"{"type":"Turn","turn_order":0,"end_of_turn":true,"turn_is_formatted":true,"transcript":"Hello there.","words":[]}"#;
    let (other, server) = serve({ let log = heard.clone(); move |ws| assemblyai_server(ws, log, Duration::from_millis(50), true, vec![turn.into()]) }).await;
    let client = dictation_on_a_full_engine(full, Some(grant("assemblyai_v3", other, 50, vec![])), Duration::from_millis(700));
    let said = loud_speech(6);
    for piece in &said {
        client.pcm.send(piece.clone()).unwrap();
    }
    wait_for("the refusal", Duration::from_secs(5), || !binaries(&refused).is_empty()).await;
    let events = client.events.clone();
    // Let go now: the microphone is closed, and no engine hears yet.
    client.finish(Duration::from_secs(10)).await.unwrap();
    server.await.unwrap();
    assert_eq!(binaries(&heard).concat(), said.concat());
    assert!(events.lock().unwrap().iter().any(|event| matches!(event, SttEvent::Final { text, .. } if text == "Hello there.")), "its words come late, but they come");
}

/// A dictation whose server counts its engines' streams, on an engine that is not full.
fn dictation_that_may_move_on(first: Grant) -> Client {
    let (pcm, pcm_rx) = unbounded_channel();
    let (stop, stop_rx) = watch::channel(false);
    let events = Arc::new(Mutex::new(Vec::new()));
    let sink = events.clone();
    let options = SessionOptions::DICTATION.with_another(Fresh::new(|| Box::pin(async { None })));
    let task = tokio::spawn(async move { run_session_into(first, pcm_rx, stop_rx, move |event| sink.lock().unwrap().push(event), options, &mut SessionUsage::default()).await });
    Client { pcm, stop, events, task }
}

#[tokio::test]
async fn a_dictation_let_go_before_its_engine_has_begun_is_heard_whole() {
    // Its engine takes the connection and begins 900 ms later: the person has let go long before.
    for microphone_closes_first in [false, true] {
        let heard: Log = Default::default();
        let (port, server) = serve({ let log = heard.clone(); move |ws| assemblyai_server(ws, log, Duration::from_millis(900), true, vec![]) }).await;
        let Client { pcm, stop, events, task } = dictation_that_may_move_on(grant("assemblyai_v3", port, 50, vec![]));
        let said = loud_speech(6);
        said.iter().for_each(|piece| pcm.send(piece.clone()).unwrap());
        tokio::time::sleep(Duration::from_millis(200)).await;
        if microphone_closes_first {
            drop(pcm);
            tokio::time::sleep(Duration::from_millis(50)).await;
        }
        stop.send(true).unwrap();
        tokio::time::timeout(Duration::from_secs(10), task).await.unwrap().unwrap().unwrap();
        server.await.unwrap();
        assert_eq!(binaries(&heard).concat(), said.concat(), "{microphone_closes_first}: nothing missing, nothing twice");
        assert!(events.lock().unwrap().contains(&SttEvent::Terminated), "its engine said that all of it was heard");
    }
}

#[tokio::test]
async fn a_dictation_let_go_while_its_engine_is_still_being_opened_is_heard_whole() {
    // The connection itself takes 600 ms.
    let heard: Log = Default::default();
    let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
    let port = listener.local_addr().unwrap().port();
    let server = tokio::spawn({
        let log = heard.clone();
        async move {
            let (socket, _) = listener.accept().await.unwrap();
            tokio::time::sleep(Duration::from_millis(600)).await;
            assemblyai_server(tokio_tungstenite::accept_async(socket).await.unwrap(), log, Duration::from_millis(400), true, vec![]).await;
        }
    });
    let client = dictation_that_may_move_on(grant("assemblyai_v3", port, 50, vec![]));
    let said = loud_speech(6);
    said.iter().for_each(|piece| client.pcm.send(piece.clone()).unwrap());
    tokio::time::sleep(Duration::from_millis(200)).await;
    client.finish(Duration::from_secs(10)).await.unwrap();
    server.await.unwrap();
    assert_eq!(binaries(&heard).concat(), said.concat());
}

#[tokio::test]
async fn a_dictation_let_go_while_its_full_engine_is_opened_is_heard_whole_by_a_slow_second_one() {
    let (refused, heard): (Log, Log) = Default::default();
    let (full, _) = serve({ let log = refused.clone(); move |ws| full_soniox(ws, log) }).await;
    let (other, server) = serve({ let log = heard.clone(); move |ws| assemblyai_server(ws, log, Duration::from_millis(1_200), true, vec![]) }).await;
    let client = dictation_on_a_full_engine(full, Some(grant("assemblyai_v3", other, 50, vec![])), Duration::from_millis(100));
    let said = loud_speech(6);
    said.iter().for_each(|piece| client.pcm.send(piece.clone()).unwrap());
    client.finish(Duration::from_secs(10)).await.unwrap();
    tokio::time::timeout(Duration::from_secs(5), server).await.expect("the second engine was opened").unwrap();
    assert_eq!(binaries(&heard).concat(), said.concat());
}

#[tokio::test]
async fn a_dictation_cancelled_or_not_counted_is_let_go_at_once_while_its_engine_begins() {
    // Cancelled: its gate is closed, and none of its sound goes anywhere. Without a server that counts: as always.
    for cancelled in [true, false] {
        let heard: Log = Default::default();
        let (port, _server) = serve({ let log = heard.clone(); move |ws| assemblyai_server(ws, log, Duration::from_secs(5), true, vec![]) }).await;
        let (pcm, pcm_rx) = unbounded_channel();
        let (stop, stop_rx) = watch::channel(false);
        let gate = Arc::new(std::sync::atomic::AtomicBool::new(true));
        let options = SessionOptions::DICTATION.with_audio_gate(gate.clone());
        let options = if cancelled { options.with_another(Fresh::new(|| Box::pin(async { None }))) } else { options };
        let task = tokio::spawn(async move { run_session_into(grant("assemblyai_v3", port, 50, vec![]), pcm_rx, stop_rx, |_| (), options, &mut SessionUsage::default()).await });
        loud_speech(3).into_iter().for_each(|piece| pcm.send(piece).unwrap());
        tokio::time::sleep(Duration::from_millis(200)).await;
        gate.store(!cancelled, std::sync::atomic::Ordering::SeqCst);
        stop.send(true).unwrap();
        tokio::time::timeout(Duration::from_secs(4), task).await.expect("ended soon").unwrap().unwrap();
        assert!(binaries(&heard).is_empty(), "{cancelled}");
    }
}

#[tokio::test]
async fn a_dictation_no_engine_has_room_for_ends_with_the_refusal_never_in_silence() {
    let refused: Log = Default::default();
    let (full, _) = serve({ let log = refused.clone(); move |ws| full_soniox(ws, log) }).await;
    let client = dictation_on_a_full_engine(full, None, Duration::from_millis(50));
    client.pcm.send(loud_speech(1).concat()).unwrap();
    let end = tokio::time::timeout(Duration::from_secs(5), client.task).await.unwrap().unwrap();
    assert_eq!(classify(&end.unwrap_err()), Ended::TooManySessions);
}

#[tokio::test]
async fn a_dictation_whose_server_has_no_engine_yet_waits_with_its_sound() {
    // No grant came with the start (429): the microphone is open already, and the first engine that has room hears it all.
    let heard: Log = Default::default();
    let (other, server) = serve({ let log = heard.clone(); move |ws| assemblyai_server(ws, log, Duration::from_millis(50), true, vec![]) }).await;
    let (pcm, pcm_rx) = unbounded_channel();
    let (stop, stop_rx) = watch::channel(false);
    let another = Fresh::new(move || {
        let next = grant("assemblyai_v3", other, 50, vec![]);
        Box::pin(async move {
            tokio::time::sleep(Duration::from_millis(400)).await;
            Some(next)
        })
    });
    let task = tokio::spawn(async move { run_session_into(Grant::default(), pcm_rx, stop_rx, |_| (), SessionOptions::DICTATION.with_another(another), &mut SessionUsage::default()).await });
    let said = loud_speech(5);
    said.iter().for_each(|piece| pcm.send(piece.clone()).unwrap());
    wait_for("the engine", Duration::from_secs(5), || !binaries(&heard).is_empty()).await;
    stop.send(true).unwrap();
    task.await.unwrap().unwrap();
    server.await.unwrap();
    assert_eq!(binaries(&heard).concat(), said.concat());
}

#[tokio::test]
async fn captions_keep_their_own_way_a_full_engine_ends_their_session() {
    // The one stream opens its next session itself (`one_stream`): nothing here may do it a second time.
    let refused: Log = Default::default();
    let (full, _) = serve({ let log = refused.clone(); move |ws| full_soniox(ws, log) }).await;
    let client = start_client(grant("soniox_rt_header", full, 60, vec![json!({"model": "stt-rt-v6"})]));
    client.pcm.send(loud_speech(1).concat()).unwrap();
    let end = tokio::time::timeout(Duration::from_secs(5), client.task).await.unwrap().unwrap();
    assert_eq!(classify(&end.unwrap_err()), Ended::TooManySessions);
}

#[tokio::test]
async fn a_dictation_cancelled_while_it_waits_sends_nothing_to_the_next_engine_and_ends_soon() {
    let (refused, heard): (Log, Log) = Default::default();
    let (full, _) = serve({ let log = refused.clone(); move |ws| full_soniox(ws, log) }).await;
    let (other, server) = serve({ let log = heard.clone(); move |ws| assemblyai_server(ws, log, Duration::from_millis(50), true, vec![]) }).await;
    let gate = Arc::new(std::sync::atomic::AtomicBool::new(true));
    let another = Fresh::new({
        let gate = gate.clone();
        move || {
            let (gate, next) = (gate.clone(), grant("assemblyai_v3", other, 50, vec![]));
            Box::pin(async move {
                // The person cancels in the moment the other engine says yes.
                gate.store(false, std::sync::atomic::Ordering::SeqCst);
                Some(next)
            })
        }
    });
    let (pcm, pcm_rx) = unbounded_channel();
    let (_stop, stop_rx) = watch::channel(false);
    let options = SessionOptions::DICTATION.with_audio_gate(gate).with_another(another);
    let task = tokio::spawn(async move { run_session_into(grant("soniox_rt_header", full, 60, vec![json!({"model": "stt-rt-v6"})]), pcm_rx, stop_rx, |_| (), options, &mut SessionUsage::default()).await });
    loud_speech(4).into_iter().for_each(|piece| pcm.send(piece).unwrap());
    let _ = tokio::time::timeout(Duration::from_secs(6), task).await.expect("it ends by itself, soon").unwrap();
    let _ = tokio::time::timeout(Duration::from_secs(6), server).await;
    assert_eq!(binaries(&heard).concat(), Vec::<u8>::new(), "what was said before the cancel stays on this computer");
}
