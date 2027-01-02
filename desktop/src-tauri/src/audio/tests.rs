//! The recording of a call is the same, byte for byte, with every new part beside it on or off. One invented call (both
//! sides, a hole, broken packets, a side that says nothing, two pauses, three marks) goes at the speed of a real one
//! through this module's own [`CaptureController`], once with nothing beside it and once with each of [`everything`]: the
//! live captions, the words behind them, the record of the call, the relay, the call window. Then all that the recording
//! wrote is compared, and the times of its pauses and marks.
//!
//! The live engine, the server, the relay and the window are the test's own, on this computer. The recorder, the sinks, the
//! captions' streams, the kept sound, the record, its worker and the way to the relay are the app's, joined as the app
//! joins them (`stt::LiveCaptions`, `madad::follow_flag`, `hearing::app`).

use std::collections::{BTreeMap, BTreeSet};
use std::sync::LazyLock;
use std::sync::atomic::{AtomicBool, AtomicUsize};

use futures_util::future::BoxFuture;
use futures_util::{SinkExt, StreamExt};
use madad_record::keeper::Now;
use madad_record::output::{Job, Message as FromRecord, Out};
use madad_record::record::{Captions as Shown, Side};
use madad_sound::{Format, frame};
use serde_json::{Value, json};
use tokio::net::{TcpListener, TcpStream};
use tokio::sync::mpsc::unbounded_channel;
use tokio::sync::watch;
use tokio_tungstenite::tungstenite::Message;
use tokio_tungstenite::tungstenite::handshake::server::{ErrorResponse, Request, Response};
use tokio_tungstenite::tungstenite::protocol::CloseFrame;

use super::*;
use crate::assist::client::RelayGrant;
use crate::hearing::sender::{NoTicket, Policy};
use crate::madad::call::{Calls, Here, Person};
use crate::madad::desk::{self, Desk};
use crate::madad::door::{Door, Order, Reader};
use crate::madad::last_records::{self, LastRecords};
use crate::madad::recorded::{Recorded, Time};
use crate::madad::relay::{Link, Links};
use crate::madad::{hear, pass_on};
use crate::net::api::EarSide;
use crate::net::models::{AudioSpec, Grant};
use crate::stt::handover::Timeline;
use crate::stt::heard::{self, Became, Ears, Languages};
use crate::stt::kept::Kept;
use crate::stt::protocol::SttEvent;
use crate::stt::seam::Treat;
use crate::stt::stream::{Protocol, SessionOptions, run_session_with};

const SIDES: [Channel; 2] = [Channel::Mic, Channel::System];
/// Samples of a millisecond, and of a packet of 10 ms.
const PER_MS: u64 = 16;
const PACKET: usize = 160;
/// How long the devices give sound, the pause in the middle of it, and the one that is over at once.
const CALL_MS: u64 = 14_000;
const PAUSE_MS: std::ops::Range<u64> = 7_000..8_000;
const BLINK_MS: u64 = 11_000;
const MARKS: [(u64, Option<&str>, Option<&str>); 3] = [(2_500, Some("Budget"), None), (7_400, None, Some("in the pause")), (12_000, None, None)];
/// The captions start when their token is there.
const CAPTIONS_MS: u64 = 300;
/// The recorder is never further behind than this, whatever is beside it, and nobody who presses something waits longer.
const MOST_BEHIND: Duration = Duration::from_secs(3);
const MOST_WAIT: Duration = Duration::from_secs(1);

static RUNTIME: LazyLock<tokio::runtime::Runtime> = LazyLock::new(|| tokio::runtime::Builder::new_multi_thread().worker_threads(4).enable_all().build().unwrap());

/// So many calls at once. Each one runs at the speed of a real one with all its engines and relays, and what is timed here is
/// the recorder and not how much a small computer can do.
static PLACES: tokio::sync::Semaphore = tokio::sync::Semaphore::const_new(8);

fn lock<T>(of: &Mutex<T>) -> std::sync::MutexGuard<'_, T> {
    of.lock().unwrap_or_else(|p| p.into_inner())
}

// ---- The invented call

/// A sample that is another one at every place of either side, so sound that stands one sample off is seen.
fn sample(side: Channel, at: u64) -> f32 {
    let mut x = (at + 1).wrapping_mul(0x9e37_79b9_7f4a_7c15) ^ (side.index() as u64 + 1);
    x = (x ^ (x >> 30)).wrapping_mul(0xbf58_476d_1ce4_e5b9);
    f32::from((x >> 40) as u16 as i16) / 40_000.0
}

/// What the devices give at `at` ms: packets that come a little early or late, a computer's side whose clock runs a
/// thousandth too fast, and everything that goes wrong in a call.
fn packets(at: u64) -> Vec<AudioChunk> {
    let early = (at / 10 * 7_919 % 5) * 400_000;
    let whole = |channel: Channel| {
        let clock = if channel == Channel::System { at * 1_001_000 } else { at * 1_000_000 };
        let samples = (0..PACKET as u64).map(|n| sample(channel, at * PER_MS + n)).collect();
        AudioChunk { channel, samples, ts_ns: Some(5_000_000_000 + clock - early.min(clock)), discontinuity: false }
    };
    let (mut mic, mut system) = (Some(whole(Channel::Mic)), Some(whole(Channel::System)));
    match at {
        // A lost packet, and a hole.
        2_000 | 3_000..3_300 => mic = None,
        // Nobody speaks there, and that device gives nothing then.
        4_000..5_500 => system = None,
        5_800 | 5_810 => system = None,
        5_820 => system.as_mut().unwrap().discontinuity = true,
        5_900 => system.as_mut().unwrap().samples.clear(),
        6_000 => system.as_mut().unwrap().ts_ns = None,
        // It says again what it said just before.
        6_100 => system.as_mut().unwrap().ts_ns = Some(5_000_000_000 + at * 1_001_000 - 6_000_000),
        6_200 => {
            let broken = &mut system.as_mut().unwrap().samples;
            broken.iter_mut().for_each(|sample| *sample *= 9.0);
            (broken[7], broken[8], broken[9]) = (f32::NAN, f32::INFINITY, f32::NEG_INFINITY);
        }
        // Quiet, and a microphone that goes a little before the end.
        9_000..10_000 => system.as_mut().unwrap().samples.fill(0.0),
        13_800.. => mic = None,
        _ => {}
    }
    mic.into_iter().chain(system).collect()
}

/// Devices that capture nothing by themselves.
struct Devices {
    _to: Sender<AudioChunk>,
}

impl CaptureBackend for Devices {
    fn kind(&self) -> BackendKind {
        BackendKind::Mock
    }
    fn stop(&mut self) {}
}

fn devices(_: Streams, to: Sender<AudioChunk>) -> Result<Box<dyn CaptureBackend>, types::CaptureError> {
    Ok(Box::new(Devices { _to: to }))
}

// ---- What is beside it

#[derive(Clone, Copy, Debug, PartialEq)]
enum Captions {
    Off,
    /// The live captions as they are today.
    Today,
    /// The words behind them are kept, and their sound until they are finished (`gt_captions`, `md_window`).
    Words,
}

#[derive(Clone, Copy, Debug, PartialEq)]
enum Engine {
    Speaks,
    /// Its connection goes after so many ms of sound, four times.
    Breaks(u64),
    Away,
    /// Takes the connection and never reads.
    Sleeps,
}

/// What the relay does with a connection.
#[derive(Clone, Copy, Debug, PartialEq)]
enum Does {
    /// Takes everything, and says of every line it is asked for that it heard the same.
    Listens,
    Away,
    /// A tenth of what comes.
    Slow,
    /// Says that it is ready, and never reads again.
    Sleeps,
    /// Goes without a word after so many messages.
    Dies(usize),
    Closes(usize, u16),
}

#[derive(Clone, Copy, Debug, PartialEq)]
enum Server {
    Gives,
    Says(NoTicket),
}

#[derive(Clone, Copy, Debug, PartialEq)]
enum Page {
    Stays,
    /// Closed, opened again and closed once more.
    ComesAndGoes,
    /// Takes nothing more after so many messages, and nobody says that it is gone.
    Vanishes(usize),
    /// Takes so many ms for each message.
    Slow(u64),
}

/// How the second hearing of a call ends before the call does.
#[derive(Clone, Copy, Debug, PartialEq)]
enum Ends {
    /// The switch goes off.
    Switch,
    /// The person signs out.
    SignIn,
    /// The app quits, and the recording is kept first.
    Quit,
}

/// Sinks of the test itself, in place of the captions' and the checks'.
#[derive(Clone, Copy, Debug, PartialEq)]
enum Sinks {
    /// Nobody ever takes anything out.
    Full,
    /// Whoever listened is gone.
    Gone,
    /// Others all the time.
    New,
}

#[derive(Clone)]
struct With {
    name: &'static str,
    captions: Captions,
    /// They are switched off and on again in the middle.
    captions_blink: bool,
    engine: Engine,
    /// The record of the call and its window (`md_window`).
    record: bool,
    page: Page,
    server: Server,
    relay: Vec<Does>,
    ends: Option<Ends>,
    /// So often the record breaks.
    breaks: usize,
    /// Our user mutes a side, and the other one later.
    mutes: bool,
    /// An older line is heard again from the file that is being written.
    older: bool,
    /// "Hear it", from the same file.
    hears: bool,
    /// The sound is packed for the relay, with the app's own times.
    as_in_app: bool,
    sinks: Option<Sinks>,
    /// It was there at all.
    saw: fn(&Seen) -> bool,
}

/// Nothing new is on.
fn off(name: &'static str) -> With {
    With {
        name,
        captions: Captions::Off,
        captions_blink: false,
        engine: Engine::Speaks,
        record: false,
        page: Page::Stays,
        server: Server::Gives,
        relay: vec![Does::Listens],
        ends: None,
        breaks: 0,
        mutes: false,
        older: false,
        hears: false,
        as_in_app: false,
        sinks: None,
        saw: |seen| seen.lines == 0 && seen.engine_ms == 0 && seen.asked == 0 && seen.relay_sound == 0,
    }
}

fn captions(name: &'static str, captions: Captions, engine: Engine, saw: fn(&Seen) -> bool) -> With {
    With { captions, engine, saw, ..off(name) }
}

/// The record of the call and its window, with all that belongs to them.
fn record(name: &'static str, saw: fn(&Seen) -> bool) -> With {
    With { captions: Captions::Words, record: true, saw, ..off(name) }
}

/// Everything that can be beside a recording.
fn everything() -> Vec<With> {
    vec![
        off("nothing, once more"),
        captions("today's captions", Captions::Today, Engine::Speaks, |seen| seen.engine_ms > 10_000 && seen.finals > 5 && seen.told == 0),
        captions("the words behind them", Captions::Words, Engine::Speaks, |seen| seen.engine_ms > 10_000 && seen.finals > 5 && seen.told > 5),
        captions("today's captions, a stream that breaks", Captions::Today, Engine::Breaks(1_700), |seen| seen.streams > 4),
        captions("the words, a stream that breaks", Captions::Words, Engine::Breaks(1_700), |seen| seen.streams > 4 && seen.told > 5),
        captions("the words, no engine", Captions::Words, Engine::Away, |seen| seen.streams > 4 && seen.finals == 0),
        captions("the words, an engine that sleeps", Captions::Words, Engine::Sleeps, |seen| seen.streams > 0 && seen.finals == 0),
        With { captions_blink: true, ..captions("the words, switched off and on", Captions::Words, Engine::Speaks, |seen| seen.streams > 4 && seen.told > 5) },
        record("the record and its window", |seen| seen.lines > 5 && seen.settled > 0 && seen.relay_sound > 50 && seen.answers > 0 && seen.of_soniox == seen.answers && seen.calls.len() == 1),
        With { as_in_app: true, ..record("the record, its sound packed", |seen| seen.lines > 5 && seen.relay_sound > 50 && seen.answers > 0) },
        With { relay: vec![Does::Slow], ..record("a slow relay", |seen| seen.lines > 5 && (1..100).contains(&seen.relay_sound)) },
        With { relay: vec![Does::Away], ..record("a relay that is dead", |seen| seen.lines > 5 && seen.relay_runs > 5 && seen.relay_sound == 0) },
        With { relay: vec![Does::Sleeps], ..record("a relay that never reads", |seen| seen.lines > 5 && seen.relay_runs > 0 && seen.relay_sound == 0) },
        With { relay: vec![Does::Dies(40), Does::Away, Does::Dies(60), Does::Listens], ..record("a relay cut off in the middle", |seen| seen.lines > 5 && seen.relay_runs > 3 && seen.relay_sound > 50) },
        With { relay: vec![Does::Closes(40, 1012), Does::Closes(30, 1013), Does::Listens], ..record("a relay that says goodbye", |seen| seen.lines > 5 && seen.relay_runs > 1) },
        With { ends: Some(Ends::Switch), ..record("switched off in the middle", |seen| seen.lines > 0 && seen.relay_sound > 20 && seen.states.contains("ended")) },
        With { ends: Some(Ends::SignIn), ..record("signed out in the middle", |seen| seen.lines > 5 && seen.relay_sound > 20) },
        With { ends: Some(Ends::Quit), ..record("the app quits", |seen| seen.lines > 5 && seen.relay_sound > 50) },
        With { page: Page::ComesAndGoes, ..record("a window that closes and opens", |seen| seen.lines > 2 && seen.pages == 2) },
        With { page: Page::Vanishes(9), ..record("a window that is gone without a word", |seen| seen.lines > 0 && seen.lines < 6) },
        With { page: Page::Slow(120), ..record("a slow window", |seen| seen.lines > 2) },
        With { breaks: 1, ..record("a record that breaks", |seen| seen.lines > 2 && seen.calls.len() == 2) },
        With { breaks: 99, ..record("a record that breaks each time", |seen| seen.calls.len() == 5) },
        With { server: Server::Says(NoTicket::Never), ..record("no ticket", |seen| seen.lines > 5 && seen.asked == 1 && seen.relay_runs == 0) },
        With { server: Server::Says(NoTicket::Later), ..record("no ticket for now", |seen| seen.lines > 5 && seen.asked > 5 && seen.relay_runs == 0) },
        With { server: Server::Says(NoTicket::NotYet), ..record("a call the server does not know", |seen| seen.lines > 5 && seen.asked == 0 && seen.relay_runs == 0) },
        With { mutes: true, ..record("muted sides", |seen| seen.lines > 5 && seen.relay_sound > 50) },
        With { older: true, ..record("an older line heard again", |seen| seen.relay_pieces > 5) },
        With { hears: true, ..record("a line played from the file", |seen| seen.clips == 2) },
        With { captions: Captions::Today, engine: Engine::Away, relay: vec![Does::Away], ..record("a record without words", |seen| seen.lines == 0 && !seen.states.is_empty()) },
        With { sinks: Some(Sinks::Full), saw: |seen| seen.sinks > 0, ..off("full sinks") },
        With { sinks: Some(Sinks::Gone), saw: |seen| seen.sinks > 0, ..off("sinks nobody listens to") },
        With { sinks: Some(Sinks::New), saw: |seen| seen.sinks > 100, ..off("other sinks all the time") },
        With {
            captions_blink: true,
            engine: Engine::Breaks(2_300),
            page: Page::ComesAndGoes,
            relay: vec![Does::Dies(60), Does::Slow, Does::Closes(20, 1012), Does::Listens],
            breaks: 1,
            mutes: true,
            older: true,
            hears: true,
            as_in_app: true,
            ..record("all of it at once", |seen| seen.lines > 0 && seen.streams > 4 && seen.relay_runs > 1 && seen.clips == 2 && seen.calls.len() == 2)
        },
    ]
}

/// What the parts beside the recording did. No test may pass because nothing ran.
#[derive(Default, Debug)]
struct Seen {
    streams: usize,
    engine_ms: u64,
    /// Finished captions, and what the first ear told of them.
    finals: usize,
    told: usize,
    /// Tickets asked for.
    asked: usize,
    relay_runs: usize,
    relay_sound: usize,
    relay_pieces: usize,
    /// Lines the relay was asked for.
    answers: usize,
    /// Those of them that said whose stream wrote them.
    of_soniox: usize,
    /// Of the window: how often it came, finished and settled lines, the calls it saw, their states.
    pages: usize,
    lines: usize,
    settled: usize,
    calls: BTreeSet<String>,
    states: BTreeSet<String>,
    clips: usize,
    sinks: usize,
}

type Sees = Arc<Mutex<Seen>>;

// ---- The live engine

/// It says one sentence with a price for each second it hears.
async fn engine(does: Engine, seen: Sees) -> u16 {
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let port = listener.local_addr().unwrap().port();
    tokio::spawn(async move {
        while let Ok((tcp, _)) = listener.accept().await {
            let nth = {
                let mut seen = lock(&seen);
                seen.streams += 1;
                seen.streams
            };
            let does = match does {
                Engine::Breaks(_) if nth > 4 => Engine::Speaks,
                does => does,
            };
            tokio::spawn(speaks(tcp, does, seen.clone()));
        }
    });
    port
}

async fn speaks(tcp: TcpStream, does: Engine, seen: Sees) {
    if does == Engine::Away {
        return;
    }
    let Ok(mut ws) = tokio_tungstenite::accept_async(tcp).await else { return };
    if does == Engine::Sleeps {
        return tokio::time::sleep(Duration::from_secs(60)).await;
    }
    let (mut heard_ms, mut said, mut halves) = (0, 0, 0);
    while let Some(Ok(message)) = ws.next().await {
        let is_end = match &message {
            Message::Text(text) => text.as_str().is_empty(),
            Message::Binary(bytes) => bytes.is_empty(),
            _ => continue,
        };
        if is_end {
            let _ = ws.send(Message::text(json!({"tokens": [], "finished": true}).to_string())).await;
            let _ = ws.close(None).await;
            return;
        }
        let Message::Binary(bytes) = message else { continue };
        let ms = bytes.len() as u64 / (2 * PER_MS);
        heard_ms += ms;
        lock(&seen).engine_ms += ms;
        if matches!(does, Engine::Breaks(after) if heard_ms >= after) {
            return;
        }
        let token = |text: &str, from: u64, is_final: bool| json!({"text": text, "start_ms": said * 1_000 + from, "end_ms": said * 1_000 + from + 90, "confidence": 0.97, "is_final": is_final, "language": "en"});
        let reply = if heard_ms >= said * 1_000 + 900 {
            let price = format!(" {},000", 2 + said % 7);
            let end = json!({"text": "<end>", "is_final": true});
            let reply = json!({"tokens": [token("The", 100, true), token(" price", 200, true), token(" is", 300, true), token(&price, 400, true), token(" riyals.", 500, true), end]});
            said += 1;
            reply
        } else if halves == said && heard_ms >= said * 1_000 + 400 {
            halves += 1;
            json!({"tokens": [token("The", 100, false), token(" price", 200, false)]})
        } else {
            continue;
        };
        if ws.send(Message::text(reply.to_string())).await.is_err() {
            return;
        }
    }
}

fn grant(side: Channel, port: u16) -> Grant {
    let opening = json!({"api_key": "temp:short-lived", "model": "stt-rt-v6", "audio_format": "pcm_s16le", "sample_rate": 16_000, "num_channels": 1, "enable_endpoint_detection": true});
    Grant {
        channel: side.grant_name().into(),
        transport: "websocket".into(),
        protocol: Some("soniox_rt".into()),
        ws_url: Some(format!("ws://127.0.0.1:{port}/stream")),
        max_session_seconds: Some(10_800),
        audio: Some(AudioSpec { encoding: "pcm_s16le".into(), sample_rate: 16_000, channels: 1, frame_ms: 50 }),
        init_messages: vec![opening],
        ..Grant::default()
    }
}

/// The captions of one side, stream after stream until they are stopped (`stt::LiveCaptions` with its seams left out: here
/// no stream hands over to the next).
struct Hears {
    side: Channel,
    capture: Arc<CaptureController>,
    words: Option<(Arc<Kept>, heard::Recording)>,
    port: u16,
    seen: Sees,
}

impl Hears {
    async fn all(self, stopped: watch::Receiver<bool>) {
        for run in 1.. {
            if *stopped.borrow() {
                return;
            }
            let (to, sound) = unbounded_channel();
            let clock = Timeline::new(self.capture.elapsed_ms(), Instant::now());
            match &self.words {
                Some((kept, _)) => {
                    kept.hand(self.side, to);
                    kept.timed_by(self.side, clock.clone());
                }
                None => self.capture.set_live_sink(self.side, Some(to.into())),
            }
            let options = SessionOptions::LIVE.with_words(self.words.is_some());
            let _ = run_session_with(grant(self.side, self.port), sound, stopped.clone(), self.hear(run, clock), options).await;
            tokio::time::sleep(Duration::from_millis(100)).await;
        }
    }

    fn hear(&self, run: u64, clock: Arc<Timeline>) -> impl Fn(SttEvent) + Send + use<> {
        let (side, seen) = (self.side, self.seen.clone());
        let engine = Protocol::from_grant(&grant(side, self.port)).map(Protocol::engine);
        let words = self.words.as_ref().map(|(kept, told)| (kept.clone(), told.ear_of(side, run, engine)));
        move |event| {
            if matches!(event, SttEvent::Final { .. }) {
                lock(&seen).finals += 1;
            }
            let Some((kept, ear)) = &words else { return };
            let (base_ms, since) = clock.get();
            if matches!(event, SttEvent::Line(_) | SttEvent::Translated { .. }) {
                return ear.words(event, base_ms, false, Instant::now());
            }
            let caption = crate::stt::caption_event(side, clock.get(), &event);
            if let Some(part) = ear.part(caption.as_ref(), base_ms + since.elapsed().as_millis() as u64) {
                ear.became(part, &Treat::Whole, &Became::default(), false, Instant::now());
            }
            if let SttEvent::Final { end_ms: Some(end), .. } = event {
                kept.finished(side, base_ms + end);
            }
        }
    }
}

// ---- The relay

async fn relay(does: Vec<Does>, seen: Sees) -> String {
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let url = format!("ws://{}/v1/call", listener.local_addr().unwrap());
    tokio::spawn(async move {
        for nth in 0.. {
            let Ok((tcp, _)) = listener.accept().await else { return };
            lock(&seen).relay_runs += 1;
            tokio::spawn(serves(tcp, does[nth.min(does.len() - 1)], seen.clone()));
        }
    });
    url
}

async fn serves(tcp: TcpStream, does: Does, seen: Sees) {
    // The handshake callback's type is tungstenite's own.
    #[allow(clippy::result_large_err)]
    let callback = |_: &Request, response: Response| -> Result<Response, ErrorResponse> {
        if does == Does::Away {
            let mut refused = ErrorResponse::new(None);
            *refused.status_mut() = tokio_tungstenite::tungstenite::http::StatusCode::SERVICE_UNAVAILABLE;
            return Err(refused);
        }
        Ok(response)
    };
    let Ok(mut ws) = tokio_tungstenite::accept_hdr_async(tcp, callback).await else { return };
    let ready = json!({"type": "ready", "sound": true, "piece": true, "rights": ["ear2", "again"]});
    let _ = ws.send(Message::text(ready.to_string())).await;
    if does == Does::Sleeps {
        return tokio::time::sleep(Duration::from_secs(60)).await;
    }
    let mut taken = 0;
    while let Some(Ok(message)) = ws.next().await {
        match message {
            Message::Binary(bytes) if frame::is_piece(&bytes) => lock(&seen).relay_pieces += 1,
            Message::Binary(bytes) => {
                assert!(frame::read(&bytes).is_ok(), "a piece of sound");
                lock(&seen).relay_sound += 1;
            }
            Message::Text(text) => {
                let asked: Value = serde_json::from_str(&text).expect("JSON");
                if asked["type"] == "job" && asked["do"] == "second_ear" {
                    {
                        let mut seen = lock(&seen);
                        seen.answers += 1;
                        seen.of_soniox += usize::from(asked["data"]["ear1"] == "soniox");
                    }
                    let _ = ws.send(Message::text(heard_the_same(&asked).to_string())).await;
                }
            }
            _ => continue,
        }
        taken += 1;
        match does {
            Does::Slow => tokio::time::sleep(Duration::from_millis(400)).await,
            Does::Dies(after) if taken == after => return,
            Does::Closes(after, code) if taken == after => {
                let _ = ws.send(Message::Close(Some(CloseFrame { code: code.into(), reason: "".into() }))).await;
                while let Some(Ok(_)) = ws.next().await {}
                return;
            }
            _ => {}
        }
    }
}

/// The other engine heard the same words, and is as sure of every fact.
fn heard_the_same(job: &Value) -> Value {
    let data = &job["data"];
    let mut facts = data["facts"].as_array().cloned().unwrap_or_default();
    for fact in &mut facts {
        (fact["state"], fact["ears"]) = (json!("clear"), json!(2));
        if let Some(ears) = fact.pointer_mut("/readings/0/ears") {
            *ears = json!(2);
        }
    }
    json!({"type": "result", "call": job["call"], "line_id": data["line_id"], "text": data["heard"], "of": "ear2",
        "data": {"shown": {"text": data["heard"], "from": "ear1"}, "ears": 2, "ear2": {"ms": 900, "agrees": true}, "facts": facts}})
}

// ---- The app around the call, its record and its window

fn time() -> Time {
    Time::of(SystemClock.read())
}

/// What the second hearing needs of the app, as `hearing::app` gives it.
struct App {
    capture: Arc<CaptureController>,
    ears: Arc<Ears>,
    data: PathBuf,
    server: Server,
    relay: String,
    seen: Sees,
}

impl Here for App {
    fn recording(&self) -> Option<Arc<str>> {
        self.capture.info().map(|info| info.client_ref.into())
    }

    fn session(&self, _: &str) -> Option<String> {
        (self.server != Server::Says(NoTicket::NotYet)).then(|| "s-1".into())
    }

    fn ticket(&self, _: String, _: Person) -> BoxFuture<'static, Result<RelayGrant, NoTicket>> {
        lock(&self.seen).asked += 1;
        let answer = match self.server {
            Server::Gives => Ok(RelayGrant { url: self.relay.clone(), token: "t".into(), expires_at: Utc::now() + chrono::Duration::minutes(15), pins: vec![] }),
            Server::Says(no) => Err(no),
        };
        Box::pin(async move { answer })
    }

    fn listen(&self, recording: &str, side: Channel, sink: Option<recorder::CheckSink>) {
        self.capture.set_check_sink(recording, side, sink);
    }

    fn quiet(&self, recording: &str, side: Channel, quiet: bool) {
        self.capture.set_quiet(recording, side, quiet);
    }

    fn translate(&self, recording: Option<&str>) {
        let side = |into: &str| EarSide { language: None, chosen: false, into: into.into(), speaks: None };
        self.ears.translate(recording.map(|_| Languages { me: side("ar"), them: side("en") }));
    }

    fn folder(&self, recording: &str) -> Option<PathBuf> {
        Some(self.data.join("recordings").join(recording))
    }
}

struct Window {
    page: Page,
    is_open: Arc<AtomicBool>,
    taken: AtomicUsize,
    seen: Sees,
}

impl Reader for Window {
    fn is_there(&self) -> bool {
        self.is_open.load(Ordering::SeqCst)
    }

    fn give(&self, message: &FromRecord) -> bool {
        match self.page {
            Page::Vanishes(after) if self.taken.fetch_add(1, Ordering::SeqCst) >= after => return false,
            Page::Slow(ms) => std::thread::sleep(Duration::from_millis(ms)),
            _ if !self.is_there() => return false,
            _ => {}
        }
        let message: Value = serde_json::from_str(&message.json).expect("JSON");
        let mut seen = lock(&self.seen);
        seen.calls.insert(message["call"].as_str().unwrap_or_default().to_string());
        match message["type"].as_str() {
            Some("line.final") => seen.lines += 1,
            Some("line.settled") => seen.settled += 1,
            Some("call.state") => _ = seen.states.insert(message["data"]["state"].as_str().unwrap_or_default().to_string()),
            _ => {}
        }
        true
    }
}

/// The way of a record to the relay, with a fault of the record in it, or with our user's wish to have a line heard again.
struct Way {
    inner: Box<dyn Link>,
    breaks: Arc<AtomicUsize>,
    older: bool,
}

impl Link for Way {
    fn give(&mut self, now: Now, out: &Out) -> bool {
        let is_line = matches!(out, Out::Send(message) if message.kind == "line.final");
        if is_line && self.breaks.load(Ordering::SeqCst) > 0 {
            self.breaks.fetch_sub(1, Ordering::SeqCst);
            panic!("a fault on purpose");
        }
        let is_there = self.inner.give(now, out);
        if let (true, Out::Send(message)) = (is_line && self.older && is_there, out) {
            // As late as it needs to be for the relay to have none of its sound any more.
            self.inner.give(Now { rec_ms: now.rec_ms + 100_000, ..now }, &Out::Do(again(&message.json)));
        }
        is_there
    }

    fn whole(&mut self, parts: Vec<FromRecord>) {
        self.inner.whole(parts);
    }
}

fn again(line: &str) -> Job {
    let line = &serde_json::from_str::<Value>(line).expect("JSON")["data"]["line"];
    let id = line["id"].as_str().unwrap_or_default();
    let fact = json!({"id": format!("{id}/f1"), "kind": "percent", "value": 50, "state": "checking", "ears": 1, "tries": 0, "in_heard": [0, 3], "in_shown": [0, 3]});
    let data = json!({"line_id": id, "fact_id": format!("{id}/f1"), "round": 1, "side": line["side"], "lang": "en", "sound": [line["start_ms"], line["end_ms"]], "shown": line["shown"]["text"], "fact": fact});
    serde_json::from_value(json!({"do": "listen_again", "data": data})).expect("a job")
}

/// The record of the call and what belongs to it, joined as `madad::follow_flag` joins them.
struct Record {
    calls: Arc<Calls>,
    door: Door,
    is_open: Arc<AtomicBool>,
}

impl Record {
    fn start(with: &With, app: Arc<App>) -> Self {
        let mut policy = Policy::default();
        if !with.as_in_app {
            // Quick tries, patience with a busy computer, and sound as it is.
            policy.connection.backoff = vec![Duration::from_millis(50)];
            (policy.format, policy.lost_after, policy.goodbye) = (Format::Plain, Duration::from_secs(30), Duration::from_secs(5));
        }
        let calls = Calls::looking_every(app.clone(), RUNTIME.handle().clone(), policy, Duration::from_secs(5));
        let (inner, breaks, older) = (calls.links(), Arc::new(AtomicUsize::new(with.breaks)), with.older);
        let links: Links = Arc::new(move |call: &Arc<str>| -> Box<dyn Link> { Box::new(Way { inner: inner(call), breaks: breaks.clone(), older }) });
        let kept: &'static LastRecords = Box::leak(Box::new(LastRecords::in_dir(&app.data)));
        let looks = (app.capture.clone(), with.captions != Captions::Off);
        let look = Box::new(move || Some(recorded(&looks.0, looks.1)));
        let desk = Desk::new(links, look, || "2026-12-28T16:20:05.000+05:00".into()).keeps(Box::new(move |last| last_records::keep_apart(kept, last)));
        let door = desk::start(desk, time).unwrap();
        calls.joined(door.clone());
        let (mut heard, (told, on), seen) = (app.ears.listen(), unbounded_channel(), app.seen.clone());
        RUNTIME.spawn(async move {
            while let Some(one) = heard.recv().await {
                lock(&seen).told += 1;
                let _ = told.send(one);
            }
        });
        RUNTIME.spawn(pass_on(on, door.clone(), |_| {}));
        Self { calls, door, is_open: Arc::default() }
    }

    fn opens(&mut self, page: Page, seen: &Sees) {
        lock(seen).pages += 1;
        self.is_open = Arc::new(AtomicBool::new(true));
        let reader = Window { page, is_open: self.is_open.clone(), taken: AtomicUsize::new(0), seen: seen.clone() };
        self.door.put(Order::Follow { label: "call".into(), from: None, lines: None, reader: Box::new(reader) });
    }
}

/// The call as `recording:state` has it.
fn recorded(capture: &CaptureController, captions: bool) -> Option<Recorded> {
    let now = capture.moment()?;
    Some(Recorded {
        keeps_nothing: false,
        recording: now.recording.into(),
        paused: capture.is_paused(),
        elapsed_ms: now.elapsed_ms,
        captions: if captions { Shown::On } else { Shown::Off },
        app: Some("Zoom".into()),
        reads: "ar".into(),
        speaks: Some("en".into()),
        with: None,
    })
}

// ---- One time through the call

/// The recording's clock as the test's own watch has it: the least and the most it can say.
struct Watch {
    /// Between which two moments it began to run; `None` in a pause.
    since: Option<(Instant, Instant)>,
    before: (Duration, Duration),
}

type Between = (Instant, Instant);

impl Watch {
    fn at(&self, (first, last): Between) -> (Duration, Duration) {
        self.since.map_or(self.before, |(a, b)| (self.before.0 + first.saturating_duration_since(b), self.before.1 + last.saturating_duration_since(a)))
    }
}

fn is_between(ms: u64, (least, most): (Duration, Duration)) -> bool {
    // Each of its times is cut to whole milliseconds.
    (least.as_millis() as u64).saturating_sub(2) <= ms && ms <= most.as_millis() as u64 + 1
}

/// What a recording leaves behind.
struct Left {
    files: BTreeMap<String, Vec<u8>>,
    /// All that is said of it beside its files and its times.
    said: String,
    /// What was not as it has to be, of this recording alone.
    wrong: Vec<String>,
    behind: Duration,
    seen: String,
}

/// The app's captions with their sound kept, and the line each side's sound goes into.
type KeptSound = (Arc<Kept>, [UnboundedSender<Vec<u8>>; 2]);

struct Stage<'a> {
    with: &'a With,
    capture: Arc<CaptureController>,
    recording: String,
    ears: Arc<Ears>,
    kept: Option<KeptSound>,
    port: u16,
    captions: Option<watch::Sender<bool>>,
    /// Somebody switched them off.
    are_off: bool,
    record: Option<Record>,
    /// What the test's own sinks give to.
    held: Vec<Box<dyn std::any::Any>>,
    seen: Sees,
}

impl Stage<'_> {
    /// `recording:state`.
    fn says(&self) {
        if let Some(record) = &self.record {
            let at = time();
            record.door.put(Order::Recorded(recorded(&self.capture, self.with.captions != Captions::Off && !self.are_off), at));
        }
    }

    fn captions_start(&mut self) {
        if self.with.captions == Captions::Off || self.captions.is_some() {
            return;
        }
        let _within = RUNTIME.enter();
        let (stop, stopped) = watch::channel(false);
        let told = self.ears.start(&self.recording, false);
        if self.with.captions == Captions::Words && self.kept.is_none() {
            let kept = Arc::new(Kept::new(&self.recording, self.capture.elapsed_ms()));
            let feeds = SIDES.map(|side| kept.feed(side, || true));
            self.kept = Some((kept, feeds));
        }
        for side in SIDES {
            let words = self.kept.as_ref().map(|(kept, feeds)| {
                self.capture.set_live_sink(side, Some(kept.sink(side, feeds[side.index()].clone())));
                (kept.clone(), told.clone())
            });
            let hears = Hears { side, capture: self.capture.clone(), words, port: self.port, seen: self.seen.clone() };
            RUNTIME.spawn(hears.all(stopped.clone()));
        }
        self.captions = Some(stop);
    }

    fn captions_stop(&mut self) {
        let Some(stop) = self.captions.take() else { return };
        let _ = stop.send(true);
        for side in SIDES {
            self.capture.set_live_sink(side, None);
        }
        if let Some((kept, _)) = &self.kept {
            kept.park();
        }
    }

    fn sinks(&mut self, sinks: Sinks) {
        self.held.clear();
        for side in SIDES {
            let (live, out) = unbounded_channel::<Vec<u8>>();
            let (check, pieces) = tokio::sync::mpsc::channel(1);
            self.capture.set_live_sink(side, Some(live.into()));
            self.capture.set_check_sink(&self.recording, side, Some(check));
            lock(&self.seen).sinks += 1;
            if sinks != Sinks::Gone {
                self.held.push(Box::new((out, pieces)));
            }
        }
    }

    /// Somebody plays a line in the window while the call goes on.
    fn hears_it(&self, root: &Path) {
        let (dir, seen) = (root.join(&self.recording), self.seen.clone());
        std::thread::spawn(move || {
            let place = |start_ms| hear::Place { start_ms, end_ms: start_ms + 1_500 };
            // One that is written long ago, and one whose end is said only now.
            let is_there = [Side::Me, Side::Them].map(|side| hear::of_now(&dir, side, place(3_600), Duration::from_secs(5)).is_ok());
            lock(&seen).clips += usize::from(is_there == [true, true]);
        });
    }

    /// What happens beside the recording at `at` ms.
    fn beside(&mut self, at: u64, root: &Path) {
        let (seen, blinks) = (self.seen.clone(), self.with.captions_blink);
        match at {
            CAPTIONS_MS => self.captions_start(),
            5_000 if blinks => {
                self.captions_stop();
                self.are_off = true;
            }
            6_300 if blinks => {
                self.are_off = false;
                self.captions_start();
            }
            4_900 | 12_600 if self.with.hears => self.hears_it(root),
            _ => {}
        }
        match self.with.sinks {
            Some(Sinks::New) if at.is_multiple_of(50) => self.sinks(Sinks::New),
            Some(sinks) if matches!(at, CAPTIONS_MS | 3_100 | 8_500) => self.sinks(sinks),
            _ => {}
        }
        let Some(record) = &mut self.record else { return };
        match at {
            4_600 | 9_500 if self.with.page == Page::ComesAndGoes => record.is_open.store(false, Ordering::SeqCst),
            6_500 if self.with.page == Page::ComesAndGoes => record.opens(Page::ComesAndGoes, &seen),
            2_200 | 4_200 if self.with.mutes => {
                record.calls.mute(Channel::Mic, at == 2_200);
            }
            9_200 | 12_200 if self.with.mutes => {
                record.calls.mute(Channel::System, at == 9_200);
            }
            6_400 if self.with.ends == Some(Ends::Switch) => {
                record.door.put(Order::Stop);
                record.calls.end_all();
            }
            6_400 if self.with.ends == Some(Ends::SignIn) => record.calls.end_all(),
            _ => {}
        }
        if at.is_multiple_of(1_000) {
            self.says();
        }
    }
}

/// The call, once through the app's own recording with this beside it. `change`: what somebody does to a packet on its way.
fn goes_through(with: &With, change: impl Fn(u64, &mut AudioChunk)) -> Result<Left, String> {
    let place = RUNTIME.block_on(PLACES.acquire()).unwrap();
    let data = tempfile::tempdir().unwrap();
    let root = data.path().join("recordings");
    let (seen, capture, ears) = (Sees::default(), Arc::new(CaptureController::default()), Arc::<Ears>::default());
    let (port, url) = RUNTIME.block_on(async { (engine(with.engine, seen.clone()).await, relay(with.relay.clone(), seen.clone()).await) });
    let app = App { capture: capture.clone(), ears: ears.clone(), data: data.path().into(), server: with.server, relay: url, seen: seen.clone() };
    let mut record = with.record.then(|| Record::start(with, Arc::new(app)));
    if let Some(record) = &mut record {
        record.opens(with.page, &seen);
    } else if with.captions == Captions::Words {
        let (mut heard, seen) = (ears.listen(), seen.clone());
        RUNTIME.spawn(async move {
            while heard.recv().await.is_some() {
                lock(&seen).told += 1;
            }
        });
    }

    let mut wrong = Vec::new();
    let mut press = |what: &str, press: &mut dyn FnMut()| -> Between {
        let first = Instant::now();
        press();
        let last = Instant::now();
        if last - first > MOST_WAIT {
            wrong.push(format!("{what} took {:?}", last - first));
        }
        (first, last)
    };
    let mut info = None;
    let began = press("the start", &mut || info = Some(capture.start_on(&root, RecordingMode::Call, "Zoom", Some(IntoProject::by_itself("client-1".into())), devices).unwrap()));
    let info = info.unwrap();
    let mut watch = Watch { since: Some(began), before: (Duration::ZERO, Duration::ZERO) };
    let mut stage = Stage { with, capture: capture.clone(), recording: info.client_ref.clone(), ears, kept: None, port, captions: None, are_off: false, record, held: Vec::new(), seen: seen.clone() };
    let (to, taken) = capture.lock().as_ref().map(|active| (active.keepalive.clone(), active.link.system_frames.clone())).unwrap();
    // How much of the computer's side was given, and when; the marks and the pauses, and when each can have been.
    let (mut given, mut gave, mut behind) = (0, std::collections::VecDeque::new(), Duration::ZERO);
    let (mut marks, mut pauses) = (Vec::new(), Vec::new());
    let start = Instant::now();
    for at in (0..CALL_MS).step_by(10) {
        std::thread::sleep((start + Duration::from_millis(at)).saturating_duration_since(Instant::now()));
        if at == PAUSE_MS.start || at == BLINK_MS {
            // As the pill does it: the captions stop first, and start again once it goes on.
            stage.captions_stop();
            let paused = press("a pause", &mut || capture.pause().unwrap());
            watch = Watch { since: None, before: watch.at(paused) };
            pauses.push((watch.before, paused, None));
            stage.says();
        }
        if at == PAUSE_MS.end || at == BLINK_MS {
            let resumed = press("a resume", &mut || capture.resume_on(devices).unwrap());
            watch.since = Some(resumed);
            pauses.last_mut().unwrap().2 = Some(resumed);
            stage.says();
            stage.captions_start();
        }
        stage.beside(at, &root);
        if let Some((_, tag, note)) = MARKS.iter().find(|(ms, ..)| *ms == at) {
            let pressed = press("a mark", &mut || _ = capture.mark(*tag, *note).unwrap());
            marks.push(watch.at(pressed));
        }
        // What a device still gives in a pause belongs to nobody.
        let is_paused = PAUSE_MS.contains(&at);
        for mut chunk in packets(at).into_iter().filter(|_| !is_paused || at < PAUSE_MS.start + 50) {
            change(at, &mut chunk);
            if chunk.channel == Channel::System && !is_paused {
                given += chunk.samples.len() as u64;
                gave.push_back((given, Instant::now()));
            }
            to.send(chunk).unwrap();
        }
        let taken = taken.load(Ordering::Relaxed);
        while gave.front().is_some_and(|(frames, _)| *frames <= taken) {
            gave.pop_front();
        }
        behind = behind.max(gave.front().map_or(Duration::ZERO, |(_, since)| since.elapsed()));
    }
    if behind > MOST_BEHIND {
        wrong.push(format!("the recorder was {behind:?} behind"));
    }
    // A recorder that waits for something must not make the test wait with it.
    let until = Instant::now() + Duration::from_secs(20);
    while taken.load(Ordering::Relaxed) < given {
        if Instant::now() > until {
            std::mem::forget(data);
            return Err(format!("the recorder waits: it took {} of {given} samples", taken.load(Ordering::Relaxed)));
        }
        std::thread::sleep(Duration::from_millis(5));
    }
    drop(to);
    if with.ends == Some(Ends::Quit) {
        stage.record.as_ref().unwrap().calls.goodbye(Duration::from_millis(500));
    }
    stage.captions_stop();
    let (done, finished) = channel();
    let stops = capture.clone();
    std::thread::spawn(move || _ = done.send(stops.stop()));
    let Ok(finished) = finished.recv_timeout(Duration::from_secs(120)) else {
        std::mem::forget(data);
        return Err("the recording does not end".into());
    };
    let finished = finished.map_err(|e| format!("the recording failed: {e}"))?.ok_or("there was no recording")?;
    stage.says();
    // What comes now only waits: the next call can begin.
    drop(place);

    // The record of the call has its last words, and what is kept of it lies beside the files.
    let dir = root.join(&info.client_ref);
    let lines_kept = with.record && with.breaks == 0 && with.ends != Some(Ends::Switch) && with.captions == Captions::Words;
    if with.record {
        let until = Instant::now() + Duration::from_secs(if lines_kept { 60 } else { 4 });
        while !dir.join(last_records::FILE).is_file() && Instant::now() < until {
            std::thread::sleep(Duration::from_millis(50));
        }
        std::thread::sleep(Duration::from_millis(200));
    }
    drop(stage);

    let mut files = BTreeMap::new();
    for entry in std::fs::read_dir(&dir).unwrap() {
        let entry = entry.unwrap();
        files.insert(entry.file_name().into_string().unwrap(), std::fs::read(entry.path()).unwrap());
    }
    // The one thing that comes beside the recording's own files, once it is over: the lines of the record.
    if files.remove(last_records::FILE).is_some() != lines_kept {
        wrong.push(format!("{} is there: {}", last_records::FILE, !lines_kept));
    }
    if marks.len() != finished.markers.len() {
        wrong.push(format!("{} marks and not {}", finished.markers.len(), marks.len()));
    }
    for (mark, times) in finished.markers.iter().zip(marks) {
        if !is_between(mark.at_ms, times) {
            wrong.push(format!("a mark at {} ms, pressed in {times:?}", mark.at_ms));
        }
    }
    let mut noted = finished.pauses.iter().peekable();
    for (times, paused, resumed) in pauses {
        let resumed = resumed.unwrap();
        let long = (resumed.0.saturating_duration_since(paused.1), resumed.1 - paused.0);
        let is_noted = noted.next_if(|pause| is_between(pause.at_ms, times) && is_between(pause.paused_ms, long)).is_some();
        // One that is over within a millisecond may be none (`notes`).
        if !is_noted && long.0 >= Duration::from_millis(1) {
            wrong.push(format!("no pause for the one pressed in {times:?} for {long:?}: {:?}", finished.pauses));
        }
    }
    if noted.next().is_some() {
        wrong.push(format!("a pause nobody pressed: {:?}", finished.pauses));
    }
    let seen = lock(&seen);
    if !(with.saw)(&seen) {
        wrong.push(format!("what is beside the recording did not run as it should: {seen:?}"));
    }
    let output = &finished.output;
    let name = |path: &Path| path.strip_prefix(&dir).unwrap().display().to_string();
    let names: Vec<_> = finished.markers.iter().map(|mark| (&mark.tag, &mark.note)).collect();
    let said = format!(
        "{:?} {} {:?}; {} {} {}; {} channels, {} ms, {:?} ms of speech; marks {names:?}; notes {:?}",
        finished.info.mode,
        finished.info.source_app,
        finished.info.client_id,
        name(&output.mic_wav),
        name(&output.system_wav),
        name(&output.primary),
        output.channels,
        output.duration_ms,
        output.speech_ms,
        finished.capture_notes,
    );
    Ok(Left { files, said, wrong, behind, seen: format!("{seen:?}") })
}

// ---- The comparison

/// How long the head of a WAV file is.
const HEAD: usize = 44;

/// The pages of an Ogg file: where each begins, and at which second of the recording it ends.
fn pages(ogg: &[u8]) -> Vec<(usize, f64)> {
    let (mut pages, mut page) = (Vec::new(), 0);
    while page + 27 <= ogg.len() {
        assert_eq!(&ogg[page..page + 4], b"OggS", "a page at {page}");
        let place = u64::from_le_bytes(ogg[page + 6..page + 14].try_into().unwrap());
        pages.push((page, place as f64 / 48_000.0));
        let sizes = usize::from(ogg[page + 26]);
        page += 27 + sizes + ogg[page + 27..page + 27 + sizes].iter().map(|&size| usize::from(size)).sum::<usize>();
    }
    pages
}

/// A file without what comes from its own place on the disk: the stream number of an Ogg file is made from its path
/// (`audio::opus`), and the checksum of each page covers that. All else stays as it is.
fn without_its_path(name: &str, file: &[u8]) -> Vec<u8> {
    let mut file = file.to_vec();
    if name.ends_with(".ogg") {
        for (page, _) in pages(&file.clone()) {
            file[page + 14..page + 18].fill(0);
            file[page + 22..page + 26].fill(0);
        }
    }
    file
}

/// The second of the recording at byte `at` of a file.
fn second(name: &str, file: &[u8], at: usize) -> f64 {
    if name.ends_with(".ogg") {
        return pages(file).iter().rev().find(|(page, _)| *page <= at).map_or(0.0, |(_, second)| *second);
    }
    at.saturating_sub(HEAD) as f64 / (2_000 * PER_MS) as f64
}

/// Everything in which a recording is not the one with nothing beside it.
fn differences(plain: &Left, other: &Left) -> Vec<String> {
    let mut found = Vec::new();
    let names: BTreeSet<&String> = plain.files.keys().chain(other.files.keys()).collect();
    for name in names {
        match (plain.files.get(name), other.files.get(name)) {
            (Some(one), Some(two)) => {
                let (one, two) = (without_its_path(name, one), without_its_path(name, two));
                if one != two {
                    // The head of a file that is longer or shorter is another one too: the sound says more.
                    let head = if name.ends_with(".wav") && one[HEAD..] != two[HEAD..] { HEAD } else { 0 };
                    let at = head + one[head..].iter().zip(&two[head..]).position(|(a, b)| a != b).unwrap_or(one.len().min(two.len()) - head);
                    found.push(format!("{name}: the first other byte is {at} of {} and {}, {:.3} s into the recording", one.len(), two.len(), second(name, &one, at)));
                }
            }
            (one, _) => found.push(format!("{name} is there only with {}", if one.is_some() { "nothing beside it" } else { "this" })),
        }
    }
    if plain.said != other.said {
        found.push(format!("it says\n      {}\n    and not\n      {}", other.said, plain.said));
    }
    found
}

/// The call is the one that was meant: its hole, its silent side and its pauses are in the files.
fn is_the_call(left: &Left) {
    let of = |name: &str, from_ms: usize, to_ms: usize| {
        let sound = &left.files[name][HEAD..];
        sound[from_ms * 32..to_ms * 32].as_chunks::<2>().0.iter().filter(|sample| **sample != [0, 0]).count() * 1_000 / ((to_ms - from_ms) * 16)
    };
    assert_eq!(left.files.keys().collect::<Vec<_>>(), ["mic.wav", "recording.ogg", "system.wav"]);
    assert!(of("mic.wav", 0, 1_990) > 990 && of("system.wav", 0, 3_990) > 990, "both sides");
    assert_eq!((of("mic.wav", 3_010, 3_290), of("system.wav", 4_020, 5_480)), (0, 0), "the hole, and the side that says nothing");
    assert!(of("mic.wav", 4_020, 5_480) > 990, "the other one goes on");
    // Second 9 of the devices is second 8 of the recording: one second of it was a pause.
    assert!(of("system.wav", 8_040, 8_960) == 0 && of("mic.wav", 8_040, 8_960) > 990, "quiet behind the pause");
    let long = left.files["mic.wav"].len();
    assert!(long == left.files["system.wav"].len() && (12_990 * 32..13_060 * 32).contains(&long), "{long}");
    assert!(left.said.contains("in the pause") && left.said.contains("notes []"), "{}", left.said);
}

#[test]
fn the_recording_is_the_same_byte_for_byte_with_every_new_part_on_or_off() {
    let everything = everything();
    let (plain, others) = std::thread::scope(|all| {
        let plain = all.spawn(|| goes_through(&off("nothing"), |_, _| {}));
        let others: Vec<_> = everything.iter().map(|with| (with.name, all.spawn(move || goes_through(with, |_, _| {})))).collect();
        (plain.join().unwrap(), others.into_iter().map(|(name, left)| (name, left.join())).collect::<Vec<_>>())
    });
    let plain = plain.unwrap();
    is_the_call(&plain);
    assert!(plain.wrong.is_empty(), "with nothing beside it: {:?}", plain.wrong);
    let mut found = Vec::new();
    for (name, left) in &others {
        let wrong: Vec<String> = match left {
            Ok(Ok(left)) => {
                println!("{name}: {} bytes, {:?} behind, {}", left.files.values().map(Vec::len).sum::<usize>(), left.behind, left.seen);
                differences(&plain, left).into_iter().chain(left.wrong.clone()).collect()
            }
            Ok(Err(why)) => vec![why.clone()],
            Err(_) => vec!["it panicked".to_string()],
        };
        found.extend(wrong.iter().map(|wrong| format!("\n  with {name}: {wrong}")));
    }
    assert!(found.is_empty(), "the recording is not the same{}", found.concat());
}

/// The comparison sees one sample that is two steps louder and one packet that is missing, and says where.
#[test]
fn a_single_other_sample_is_found() {
    let louder = |at: u64, chunk: &mut AudioChunk| {
        if at == 8_500 && chunk.channel == Channel::System {
            chunk.samples[80] += 2.0 / 32_767.0;
        }
    };
    let gone = |at: u64, chunk: &mut AudioChunk| {
        if at == 8_700 {
            chunk.samples.clear();
        }
    };
    let (plain, louder, gone) = std::thread::scope(|all| {
        let plain = all.spawn(|| goes_through(&off("nothing"), |_, _| {}).unwrap());
        let louder = all.spawn(|| goes_through(&off("one sample"), louder).unwrap());
        let gone = all.spawn(|| goes_through(&off("one packet"), gone).unwrap());
        (plain.join().unwrap(), louder.join().unwrap(), gone.join().unwrap())
    });
    // Its own packet is second 8.5 of the devices, and one second of that was a pause.
    let found = differences(&plain, &louder);
    assert!(found.iter().any(|one| one.starts_with("system.wav") && one.contains(" 7.5")) && found.iter().all(|one| !one.starts_with("mic.wav")), "{found:?}");
    let found = differences(&plain, &gone);
    assert!(["mic.wav", "system.wav"].iter().all(|name| found.iter().any(|one| one.starts_with(name) && one.contains(" 7.7"))), "{found:?}");
}

/// Every switch of the new parts, and what stands for it above. A new one has to come here too.
#[test]
fn no_switch_of_the_new_parts_is_left_out() {
    let switches = [
        ("md_window", "the record and its window"),
        ("gt_captions", "the words behind them"),
        // The next ones change what the relay is asked for and what comes back, over the same way.
        ("md_check", "the record and its window"),
        ("md_agreed", "the record and its window"),
        ("gt_doubt", "an older line heard again"),
        // Nothing beside a recording: files of people and their names, asked for over the web alone.
        ("md_people", ""),
        // Nothing beside a recording: the page after a call and its question begin when the recording has ended, and only read the record. A page
        // of the server in a window of its own has no sound in its hands.
        ("md_page", ""),
        // No code of its own in the app yet.
        ("gt_voice", ""),
        // It reads what others share, and records nothing.
        ("gt_read_only", ""),
        // Which names a speech engine is told of: the window and the server leave out those with a number.
        ("gt_numbers", ""),
    ];
    let names: Vec<_> = everything().iter().map(|with| with.name).collect();
    assert!(switches.iter().all(|(_, name)| name.is_empty() || names.contains(name)), "{names:?}");
    let known: BTreeSet<_> = crate::ui_flags::KNOWN.into_iter().filter(|name| name.starts_with("md_") || name.starts_with("gt_")).collect();
    assert_eq!(known, switches.iter().map(|(flag, _)| *flag).collect());
    assert!(heard::FLAGS.iter().all(|flag| switches.iter().any(|(name, with)| name == flag && !with.is_empty())));
}
