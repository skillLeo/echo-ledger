//! The sound of a call stops and goes on while the connection to the relay takes nothing: captions off and on, a pause that is over.
//! The real sender with the real way of the call (`hearing::sender`, `madad::link`), a real recorder, and a stand-in relay on this
//! computer. The relay hears that the sound had stopped before it gets any newer sound: else a line would end at the hole without its
//! last word, and nobody would know. The recording is the same byte for byte, with and without all that.

use std::path::{Path, PathBuf};
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::mpsc::{SyncSender, sync_channel};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

use chrono::Utc;
use desktop_lib::assist::client::RelayGrant;
use desktop_lib::audio::recorder::Recorder;
use desktop_lib::audio::types::{AudioChunk, Channel};
use desktop_lib::audio::writer::read_mono_i16;
use desktop_lib::audio::{RecorderLink, pause_marker, recorder_loop, resume_marker};
use desktop_lib::hearing::sender::{self, Next, Policy, Sender, Talk, Tickets};
use desktop_lib::madad::door::{Orders, queue};
use desktop_lib::madad::link::Way;
use futures_util::{SinkExt, StreamExt};
use madad_record::keeper::Now;
use madad_record::output::{Message as Said, Out};
use madad_sound::{Format, Side, frame};
use serde_json::{Value, json};
use tokio::net::TcpListener;
use tokio_tungstenite::tungstenite::Message;

const RATE: u64 = 16_000;
/// 10 ms, what a sound card gives at a time.
const PACKET: u64 = 160;
const SIDES: [Channel; 2] = [Channel::Mic, Channel::System];
const READY: &str = r#"{"type":"ready","call":"c_1","resumed":false,"rights":["ear2"],"sound":true}"#;

/// How the sound stops. It goes on with captions, live.
#[derive(Clone, Copy, Debug)]
struct Stop {
    state: &'static str,
    captions: &'static str,
    /// Where the recording is when it goes on.
    goes_on_ms: u64,
}

const STOPS: [Stop; 3] = [
    Stop { state: "live", captions: "off", goes_on_ms: 2_500 },
    // As this app says it.
    Stop { state: "paused", captions: "off", goes_on_ms: 1_200 },
    // The captions stay on: nothing is thrown away.
    Stop { state: "paused", captions: "on", goes_on_ms: 1_200 },
];

async fn until(what: &str, done: impl Fn() -> bool) {
    let deadline = Instant::now() + Duration::from_secs(20);
    while !done() {
        assert!(Instant::now() < deadline, "timed out: {what}");
        tokio::time::sleep(Duration::from_millis(5)).await;
    }
}

/// A recorder on its own thread, as in the app.
struct Recording {
    dir: PathBuf,
    link: RecorderLink,
    chunks: SyncSender<AudioChunk>,
    thread: std::thread::JoinHandle<PathBuf>,
}

impl Recording {
    /// The upload has a number that is made from its place on the disk: two recordings are compared at the same place.
    fn start(dir: &Path) -> Self {
        std::fs::create_dir(dir).unwrap();
        let recorder = Recorder::create(dir, false).unwrap();
        let link = RecorderLink::default();
        let (chunks, taken) = sync_channel(0);
        let own = link.clone();
        let thread = std::thread::spawn(move || recorder_loop(recorder, taken, &own).unwrap().primary);
        Self { dir: dir.to_path_buf(), link, chunks, thread }
    }

    /// Both sides from one packet to another. Every place has a sound of its own.
    fn gives(&self, from: u64, to: u64) {
        for packet in from..to {
            for side in SIDES {
                let sample = |n: u64| ((n * 7_919 + side.index() as u64 * 31) % 20_011) as f32 / 40_000.0;
                let samples = (packet * PACKET..(packet + 1) * PACKET).map(sample).collect();
                let ts_ns = Some(1_000_000_000 + packet * PACKET * 1_000_000_000 / RATE);
                self.chunks.send(AudioChunk { channel: side, samples, ts_ns, discontinuity: false }).unwrap();
            }
        }
        // It holds nothing: the recorder takes it when it is done with everything before it.
        self.chunks.send(AudioChunk { channel: Channel::Mic, samples: Vec::new(), ts_ns: None, discontinuity: false }).unwrap();
    }

    /// The samples of the two sides, and the bytes of the three files.
    fn end(self) -> ([Vec<i16>; 2], [Vec<u8>; 3]) {
        drop(self.chunks);
        let upload = self.thread.join().unwrap();
        let wavs = ["mic.wav", "system.wav"].map(|name| self.dir.join(name));
        let bytes = [&wavs[0], &wavs[1], &upload].map(|path| std::fs::read(path).unwrap());
        let samples = wavs.map(|wav| read_mono_i16(&wav).unwrap());
        std::fs::remove_dir_all(&self.dir).unwrap();
        (samples, bytes)
    }
}

enum Got {
    Text(Value),
    /// Side, start on the recording clock, samples.
    Sound(Side, u64, Vec<i16>),
}

struct Relay {
    url: String,
    got: Arc<Mutex<Vec<Got>>>,
    /// It reads nothing.
    holds: Arc<AtomicBool>,
}

impl Relay {
    async fn start() -> Relay {
        let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let relay = Relay { url: format!("ws://{}/v1/call", listener.local_addr().unwrap()), got: Arc::default(), holds: Arc::default() };
        let (got, holds) = (relay.got.clone(), relay.holds.clone());
        tokio::spawn(async move {
            let (tcp, _) = listener.accept().await.unwrap();
            let mut ws = tokio_tungstenite::accept_async(tcp).await.unwrap();
            ws.send(Message::Text(READY.into())).await.unwrap();
            while let Some(Ok(message)) = ws.next().await {
                match message {
                    Message::Text(text) => got.lock().unwrap().push(Got::Text(serde_json::from_str(&text).unwrap())),
                    Message::Binary(bytes) => {
                        let piece = frame::read(&bytes).unwrap_or_else(|why| panic!("a broken message: {why}"));
                        let samples = piece.packets().flat_map(|p| p.as_chunks::<2>().0.iter().map(|b| i16::from_le_bytes(*b)).collect::<Vec<_>>());
                        got.lock().unwrap().push(Got::Sound(piece.side(), piece.start_ms(), samples.collect()));
                    }
                    _ => {}
                }
                while holds.load(Ordering::SeqCst) {
                    tokio::time::sleep(Duration::from_millis(2)).await;
                }
            }
        });
        relay
    }

    fn tickets(&self) -> Tickets {
        let grant = RelayGrant { url: self.url.clone(), token: "t1".into(), expires_at: Utc::now() + chrono::Duration::hours(1), pins: vec![] };
        Arc::new(move || {
            let grant = grant.clone();
            Box::pin(async move { Ok(grant) })
        })
    }

    /// How many sides have come to this place.
    fn sides_at(&self, ms: u64) -> usize {
        let is_there = |got: &&Got| matches!(got, Got::Sound(_, start_ms, samples) if start_ms + samples.len() as u64 / 16 >= ms);
        self.got.lock().unwrap().iter().filter(is_there).count()
    }
}

/// What the app has beside the recording.
struct App {
    relay: Relay,
    way: Arc<Way>,
    sender: Sender,
    _orders: Orders,
}

impl App {
    async fn start(recording: &Recording) -> App {
        let relay = Relay::start().await;
        let (door, orders) = queue();
        let way = Arc::new(Way::new("c_1".into(), door));
        let policy = Policy { format: Format::Plain, ..Policy::default() };
        let sender = sender::spawn(relay.tickets(), way.clone(), policy, Arc::new(|_| {}));
        for side in SIDES {
            recording.link.checks.lock().unwrap()[side.index()] = Some(sender.sink());
        }
        recording.link.live_version.fetch_add(1, Ordering::SeqCst);
        let app = App { relay, way, sender, _orders: orders };
        until("the relay to be there", || app.says(0, "live", "on")).await;
        app
    }

    /// The record says what the call is at. `false`: the relay is away.
    fn says(&self, rec_ms: u64, state: &str, captions: &str) -> bool {
        self.gives(rec_ms, "call.state", json!({"state": state, "captions": captions, "checks": "on"}))
    }

    fn gives(&self, rec_ms: u64, kind: &'static str, data: Value) -> bool {
        let json = json!({"v": 1, "seq": 1, "type": kind, "call": "c_1", "at_ms": rec_ms, "data": data}).to_string();
        self.way.give(Now { steady_ms: 0, rec_ms }, &Out::Send(Said { seq: 1, kind, json: json.into() }))
    }

    /// The relay stops reading, and the connection is filled until it takes nothing more.
    async fn blocks(&self) {
        self.relay.holds.store(true, Ordering::SeqCst);
        let long = "x".repeat(60_000);
        let (mut sent, mut since) = (0, Instant::now());
        while since.elapsed() < Duration::from_millis(500) {
            if self.way.next() == Next::Nothing {
                (0..4).for_each(|_| assert!(self.gives(1_000, "line.final", json!({"text": long}))));
            }
            tokio::time::sleep(Duration::from_millis(2)).await;
            let now = self.way.counts().sent;
            if now != sent {
                (sent, since) = (now, Instant::now());
            }
        }
    }

    /// The sender has all that was recorded.
    async fn takes_it_in(&self) {
        let sink = self.sender.sink();
        until("the sender to take the sound", || sink.capacity() == sink.max_capacity()).await;
        tokio::time::sleep(Duration::from_millis(20)).await;
    }
}

/// A call of 3 seconds in which the sound stops at 1.2 s, and for the app beside it the connection takes nothing from 1 s on until
/// the sound goes on again. What the relay got, and the recording.
async fn recorded(dir: &Path, stop: Stop, with_app: bool) -> (Vec<Got>, [Vec<i16>; 2], [Vec<u8>; 3]) {
    let recording = Recording::start(dir);
    let app = if with_app { Some(App::start(&recording).await) } else { None };
    recording.gives(0, 100);
    if let Some(app) = &app {
        until("the first second", || app.relay.sides_at(1_000) == 2).await;
        app.blocks().await;
    }
    // The end of what somebody says. It waits in the app.
    recording.gives(100, 120);
    let is_paused = stop.state == "paused";
    if is_paused {
        recording.chunks.send(pause_marker()).unwrap();
    }
    if let Some(app) = &app {
        app.takes_it_in().await;
        app.says(1_200, stop.state, stop.captions);
    }
    recording.gives(120, 250);
    if is_paused {
        recording.chunks.send(resume_marker()).unwrap();
    }
    if let Some(app) = &app {
        app.takes_it_in().await;
        app.says(stop.goes_on_ms, "live", "on");
    }
    recording.gives(250, 300);
    let mut got = Vec::new();
    if let Some(app) = app {
        app.takes_it_in().await;
        app.relay.holds.store(false, Ordering::SeqCst);
        until("the end of both sides", || app.relay.sides_at(stop.goes_on_ms + 480) == 2).await;
        app.sender.stop();
        got = std::mem::take(&mut *app.relay.got.lock().unwrap());
    }
    let (samples, bytes) = recording.end();
    (got, samples, bytes)
}

#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn the_relay_hears_that_the_sound_had_stopped_before_it_gets_any_newer_sound() {
    let dir = tempfile::tempdir().unwrap();
    for stop in STOPS {
        let place = dir.path().join("call");
        let (_, _, without) = recorded(&place, stop, false).await;
        let (got, samples, with) = recorded(&place, stop, true).await;
        for (name, n) in [("the microphone", 0), ("the computer", 1), ("the upload", 2)] {
            assert!(with[n].len() > 1_000 && with[n] == without[n], "{stop:?}: {name} is another file");
        }

        let is_state = |got: &Got| matches!(got, Got::Text(text) if text["type"] == "call.state");
        let states: Vec<usize> = (0..got.len()).filter(|n| is_state(&got[*n])).collect();
        assert_eq!(states.len(), 3, "{stop:?}: live, the stop, live");
        let mut waited = Vec::new();
        for (n, got) in got.iter().enumerate() {
            let Got::Sound(side, start_ms, sound) = got else { continue };
            let side = usize::from(*side == Side::Them);
            let at = *start_ms as usize * 16;
            assert!(samples[side][at..at + sound.len()] == sound[..], "{stop:?}: side {side} at {start_ms} ms is not what was recorded");
            if *start_ms >= 1_000 {
                assert!(n > states[2], "{stop:?}: sound from {start_ms} ms went before the news of the stop");
                waited.push((side, *start_ms, start_ms + sound.len() as u64 / 16));
            }
        }
        for side in 0..2 {
            let mut waited = waited.iter().filter(|(of, ..)| *of == side).map(|(_, from_ms, to_ms)| (*from_ms, *to_ms));
            let first = waited.next().expect("new sound");
            // Without captions the app may keep nothing. Else what waited goes on where the relay has the sound to.
            let from_ms = if stop.captions == "off" { stop.goes_on_ms } else { 1_000 };
            assert!((from_ms..from_ms + 20).contains(&first.0), "{stop:?}: side {side} goes on at {} ms", first.0);
            let end_ms = waited.fold(first.1, |end_ms, (from_ms, to_ms)| {
                assert_eq!(from_ms, end_ms, "{stop:?}: a hole in side {side}");
                to_ms
            });
            assert!(end_ms >= stop.goes_on_ms + 480, "{stop:?}: side {side} ends at {end_ms} ms");
        }
    }
}
