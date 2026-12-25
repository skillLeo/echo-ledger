//! No word, name, number or key of a call is in a log, nor in what the server is told of it: not when everything goes well,
//! and not when every engine fails in every way it can. Everything here is invented, and rare enough to be found.

mod stage;

use std::future::ready;
use std::io;
use std::sync::{Arc, Mutex};
use std::time::Duration;

use assist_relay::hearing::numbers::Takes;
use assist_relay::internal::InternalError;
use futures_util::SinkExt;
use madad_engines::EngineError;
use madad_sound::frame::write_piece;
use madad_sound::{Format, Packet, Side};
use serde_json::{Value, json};
use tokio::time::sleep;
use tokio_tungstenite::tungstenite::Message;

use stage::{AGAIN, App, Says, fails, relay, says, voice};

const HEARD: &str = "Vostok pays 73519 riyals to Quillon, call 0501234987.";
const HEARD_AGAIN: &str = "Vostok pays 73591 riyals to Quillon, call 0501234987.";
const KEY: &str = "sk-marker-of-a-key";
const NAME: &str = "Zarqa Quillon";
const SECRETS: [&str; 8] = [
    "vostok",
    "riyal",
    "73519",
    "73591",
    "quillon",
    "zarqa",
    "0501234987",
    "sk-marker",
];

/// Everything that is written to the log.
#[derive(Clone, Default)]
struct Log(Arc<Mutex<Vec<u8>>>);

impl io::Write for Log {
    fn write(&mut self, bytes: &[u8]) -> io::Result<usize> {
        self.0.lock().unwrap().extend_from_slice(bytes);
        Ok(bytes.len())
    }

    fn flush(&mut self) -> io::Result<()> {
        Ok(())
    }
}

impl Log {
    /// The lines without their time, whose digits are anybody's.
    fn lines(&self) -> Vec<String> {
        let all = String::from_utf8(self.0.lock().unwrap().clone()).unwrap();
        let line = |line: &str| {
            let mut line: Value = serde_json::from_str(line).unwrap();
            line.as_object_mut().unwrap().remove("timestamp");
            line.to_string()
        };
        all.lines().map(line).collect()
    }
}

/// A server that says one thing to every part, and keeps what it was sent.
struct Server<'a>(Result<(), InternalError>, &'a Mutex<Vec<String>>);

impl Takes for Server<'_> {
    fn take(&self, body: Vec<u8>) -> impl Future<Output = Result<(), InternalError>> + Send {
        self.1
            .lock()
            .unwrap()
            .push(String::from_utf8(body).unwrap());
        ready(self.0)
    }
}

/// Every way in which an engine can have no answer.
fn faults() -> [EngineError; 15] {
    let retry_after = Some(Duration::from_secs(1));
    [
        EngineError::Off,
        EngineError::NotBuilt,
        EngineError::NotOptedOut,
        EngineError::NotForCustomers,
        EngineError::Unsupported,
        EngineError::BadAsk,
        EngineError::TooShort,
        EngineError::TooLarge,
        EngineError::Auth,
        EngineError::RateLimited { retry_after },
        EngineError::Timeout,
        EngineError::Refused(400),
        EngineError::Refused(500),
        EngineError::BadAnswer,
        EngineError::Network,
    ]
}

/// The last line is asked for again, long after the relay forgot it, and the app hands over its sound.
async fn an_older_line(app: &mut App) {
    let line = app.now_shown().clone();
    app.pass(100_000).await;
    let (from, to) = (
        line["start_ms"].as_u64().unwrap(),
        line["end_ms"].as_u64().unwrap(),
    );
    let start_ms = from.saturating_sub(1_800);
    let frames = (to + 1_820 - start_ms).div_ceil(100);
    let (heard, shown) = (&line["heard"]["text"], &line["shown"]["text"]);
    let data = json!({"line_id": line["id"], "fact_id": line["facts"][0]["id"], "round": 1, "side": "them", "lang": "en",
        "start_ms": from, "end_ms": to, "heard": heard, "shown": shown, "ear1": "soniox-rt-v6", "sound": [from, to],
        "fact": line["facts"][0], "piece": {"start_ms": start_ms, "frames": frames}});
    let job = json!({"type": "job", "call": app.record, "at_ms": app.at_ms(), "do": "listen_again", "data": data});
    app.send(&job).await;
    let packets: Vec<Packet> = voice()
        .iter()
        .map(|bytes| Packet::new(Format::Opus, bytes).unwrap())
        .collect();
    for n in 0..frames {
        let bytes = write_piece(Side::Them, start_ms + n * 100, &packets).unwrap();
        let message = Message::Binary(bytes.as_ref().to_vec().into());
        app.socket.send(message).await.unwrap();
    }
    app.pass(12_000).await;
}

/// The only test here: it reads the log of the whole process, at the level that says the most.
#[tokio::test(start_paused = true)]
async fn whatever_happens_no_word_of_a_call_is_in_a_log_or_in_its_numbers() {
    let log = Log::default();
    let writer = log.clone();
    let subscriber = assist_relay::logging::with_reports("trace", move || writer.clone());
    tracing::subscriber::set_global_default(subscriber).unwrap();
    let sent = Mutex::default();
    let answers = [
        Ok(()),
        Err(InternalError::Network),
        Err(InternalError::Body),
        Err(InternalError::Status(404)),
        Err(InternalError::Status(422)),
        Err(InternalError::Status(500)),
    ];
    for (n, fault) in faults().into_iter().enumerate() {
        let relay = relay();
        relay.new_keys(
            &["azure_mai", "openai", "elevenlabs", "groq", "gemini"],
            KEY,
        );
        // The first two clips fail, and then this engine and the next one hear something else.
        let fails = fails(200, fault);
        relay
            .stage
            .does_first("mai-2.5", &[fails, fails, says(300, HEARD_AGAIN)]);
        relay
            .stage
            .does_first("gpt-transcribe", &[says(300, HEARD_AGAIN), fails]);
        if n % 2 == 0 {
            relay.stage.judge_says(200, Says::Other("Vostok 73519"));
        }
        let mut app = App::new(&relay, AGAIN).await;
        let names = json!([{"id": "p1", "kind": "person", "forms": [NAME]}]);
        app.send(
            &json!({"type": "names", "call": app.record, "at_ms": 1, "data": {"names": names}}),
        )
        .await;
        for _ in 0..3 {
            app.line(HEARD, "en", "riyals").await;
            app.pass(8_000).await;
        }
        assert!(!relay.stage.asked().is_empty(), "{fault:?}");
        an_older_line(&mut app).await;
        let state = json!({"type": "call.state", "call": app.record, "at_ms": app.at_ms(), "data": {"state": "ended", "checks": "on"}});
        app.send(&state).await;
        sleep(Duration::from_secs(1)).await;
        let server = Server(answers[n % answers.len()], &sent);
        relay.calls.send_numbers_to(&server).await;
    }

    let (lines, sent) = (log.lines(), sent.into_inner().unwrap());
    let said = |event: &str| lines.iter().any(|line| line.contains(event));
    for event in [
        "listened_again",
        "call_older_line",
        "ear_rests",
        "call_numbers_refused",
        "call_numbers_not_sent",
    ] {
        assert!(said(event), "{event}: the log is not the one we mean");
    }
    assert_eq!(sent.len(), faults().len());
    for text in lines.iter().chain(&sent) {
        let small = text.to_lowercase();
        for secret in SECRETS {
            assert!(!small.contains(secret), "{secret} in {text}");
        }
    }
}
