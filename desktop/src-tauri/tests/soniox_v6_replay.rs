//! A call on Soniox v6 whose network drops (MA-06): both sides are heard by a pretend Soniox that keeps to Soniox's
//! documents ("WebSocket API", "Ping and keepalive", "Stream reconnect"), over a network of our own that can be cut. A
//! drop loses no line, says none twice, and gives no line the translation of another.
//!
//! The sound is a script: every 10 ms of it is the number of the word being said (0: nobody speaks), so what was said, when,
//! and what it means in the other language is known exactly.

use std::collections::BTreeMap;
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex, MutexGuard};
use std::time::Duration;

use futures_util::{SinkExt, StreamExt};
use serde_json::{Value, json};
use tokio::io::{AsyncRead, AsyncReadExt, AsyncWrite, AsyncWriteExt};
use tokio::net::{TcpListener, TcpStream};
use tokio::sync::mpsc::{UnboundedSender, unbounded_channel};
use tokio::sync::watch;
use tokio::task::JoinHandle;
use tokio::time::Instant;
use tokio_tungstenite::tungstenite::Message;
use tokio_tungstenite::tungstenite::handshake::server::{Request, Response};

use desktop_lib::audio::types::Channel;
use desktop_lib::net::models::{AudioSpec, Grant};
use desktop_lib::stt::kept::{KEPT_MAX, Kept};
use desktop_lib::stt::one_stream::{Ended, classify};
use desktop_lib::stt::protocol::SttEvent;
use desktop_lib::stt::resume::{NOT_RESUMED_ERROR, ResumeTiming};
use desktop_lib::stt::stream::{SessionOptions, run_session_with};

const KEY: &str = "a-key-of-the-test";

/// 10 ms of 16 kHz 16-bit mono.
const CELL_BYTES: usize = 320;
const CELL_MS: u64 = 10;

fn lock<T>(mutex: &Mutex<T>) -> MutexGuard<'_, T> {
    mutex.lock().unwrap_or_else(|p| p.into_inner())
}

// ---- what is said -------------------------------------------------------------------------------------------------

#[derive(Clone, Debug, PartialEq)]
struct Said {
    text: String,
    translation: String,
    start_ms: u64,
    end_ms: u64,
}

/// One side of a call: its sound, and its lines.
struct Script {
    cells: Vec<i16>,
    lines: Vec<Said>,
}

/// Numbers that look like chance and are the same in every run.
struct Chance(u64);

impl Chance {
    fn upto(&mut self, from: u64, to: u64) -> u64 {
        self.0 = self.0.wrapping_mul(6_364_136_223_846_793_005).wrapping_add(1_442_695_040_888_963_407);
        from + (self.0 >> 33) % (to - from + 1)
    }
}

impl Script {
    fn new(length: Duration, seed: u64) -> Self {
        let mut chance = Chance(seed);
        let (mut cells, mut lines, mut word) = (Vec::new(), Vec::new(), 0i16);
        let all = (length.as_millis() as u64 / CELL_MS) as usize;
        let quiet = |cells: &mut Vec<i16>, of: u64| cells.resize(cells.len() + (of / CELL_MS) as usize, 0);
        quiet(&mut cells, 500);
        loop {
            let words = chance.upto(2, 14);
            // A line takes at most 7 s, its pause 2: only whole lines.
            if cells.len() + 900 > all {
                break;
            }
            let start_ms = cells.len() as u64 * CELL_MS;
            let (mut text, mut translation) = (Vec::new(), Vec::new());
            for nth in 1..=words {
                word += 1;
                let stop = if nth == words { "." } else { "" };
                text.push(format!("w{word}{stop}"));
                translation.push(format!("t{word}{stop}"));
                cells.resize(cells.len() + chance.upto(20, 40) as usize, word);
                if nth < words {
                    quiet(&mut cells, 60);
                }
            }
            lines.push(Said { text: text.join(" "), translation: translation.join(" "), start_ms, end_ms: cells.len() as u64 * CELL_MS });
            // Longer than the 400 ms that end a line, sometimes shorter than the translation takes.
            let pause = chance.upto(60, 200) * CELL_MS;
            quiet(&mut cells, pause);
        }
        cells.resize(all, 0);
        Self { cells, lines }
    }

    /// The number of the word stands in the first sample of each cell; the others are as loud as somebody speaking.
    fn sound(&self, from: usize, to: usize) -> Vec<u8> {
        let to = to.min(self.cells.len());
        let cell = |word: &i16| {
            let loud: i16 = if *word == 0 { 0 } else { 4_000 };
            let mut samples = [loud; CELL_BYTES / 2];
            samples[0] = *word;
            samples.map(i16::to_le_bytes).concat()
        };
        self.cells[from.min(to)..to].iter().flat_map(cell).collect()
    }
}

// ---- a pretend Soniox ----------------------------------------------------------------------------------------------

/// Hears a script's words in its sound, and says them as Soniox does.
#[derive(Default)]
struct Hearing {
    rest: Vec<u8>,
    cell: u64,
    word: i16,
    word_from: u64,
    /// When the last word ended, while its line is open.
    line_open: Option<u64>,
    settled: Vec<Value>,
    /// The translation of a word comes this much of sound after it.
    owed: Vec<(u64, i16)>,
    told_at: u64,
    /// The words that end a line, as the script has them (it writes a full stop there).
    ends: Arc<Vec<i16>>,
}

const TRANSLATED_AFTER_MS: u64 = 900;

impl Hearing {
    fn spelled(&self, letter: char, word: i16) -> String {
        format!(" {letter}{word}{}", if self.ends.binary_search(&word).is_ok() { "." } else { "" })
    }

    fn word_ends(&mut self, at: u64) {
        let text = self.spelled('w', self.word);
        self.settled.push(json!({"text": text, "start_ms": self.word_from, "end_ms": at, "confidence": 0.97, "language": "ar", "is_final": true, "translation_status": "original"}));
        self.owed.push((at + TRANSLATED_AFTER_MS, self.word));
        self.line_open = Some(at);
        self.word = 0;
    }

    /// The replies to more sound (without their numbers).
    fn hear(&mut self, sound: &[u8], last: bool) -> Vec<Value> {
        self.rest.extend_from_slice(sound);
        let mut replies = Vec::new();
        let whole = self.rest.len() / CELL_BYTES;
        let cells: Vec<i16> = self.rest[..whole * CELL_BYTES].chunks(CELL_BYTES).map(|cell| i16::from_le_bytes([cell[0], cell[1]])).collect();
        self.rest.drain(..whole * CELL_BYTES);
        for word in cells {
            let at = self.cell * CELL_MS;
            self.cell += 1;
            if word != self.word {
                if self.word != 0 {
                    self.word_ends(at);
                }
                (self.word, self.word_from) = (word, at);
            }
            if self.word == 0 && self.line_open.is_some_and(|ended| at >= ended + 400) {
                self.line_open = None;
                self.settled.push(json!({"text": "<end>", "is_final": true}));
            }
            while self.owed.first().is_some_and(|(due, _)| *due <= at) {
                let (_, word) = self.owed.remove(0);
                let text = self.spelled('t', word);
                self.settled.push(json!({"text": text, "confidence": 0.9, "language": "en", "is_final": true, "translation_status": "translation"}));
            }
            if at >= self.told_at + 120 {
                self.told_at = at;
                replies.extend(self.reply(at));
            }
        }
        if last {
            let at = self.cell * CELL_MS;
            if self.word != 0 {
                self.word_ends(at);
            }
            for (_, word) in std::mem::take(&mut self.owed) {
                let text = self.spelled('t', word);
                self.settled.push(json!({"text": text, "is_final": true, "translation_status": "translation"}));
            }
            let mut reply = self.reply(at).unwrap_or_else(|| json!({"tokens": [], "final_audio_proc_ms": at, "total_audio_proc_ms": at}));
            reply["finished"] = true.into();
            replies.push(reply);
        }
        replies
    }

    fn reply(&mut self, at: u64) -> Option<Value> {
        let mut tokens = std::mem::take(&mut self.settled);
        if self.word != 0 && at >= self.word_from + 100 {
            tokens.push(json!({"text": self.spelled('w', self.word), "start_ms": self.word_from, "end_ms": at, "confidence": 0.6, "is_final": false, "translation_status": "original"}));
        }
        (!tokens.is_empty() || at.is_multiple_of(1_000)).then(|| json!({"tokens": tokens, "final_audio_proc_ms": at, "total_audio_proc_ms": at}))
    }
}

struct Held {
    hearing: Hearing,
    token: String,
    /// Messages after the first one.
    requests: u64,
    replies: Vec<String>,
    finished: bool,
    last_message: Instant,
    /// The connection that has the stream.
    owner: u64,
}

/// What this Soniox is like.
#[derive(Clone, Copy)]
struct Manners {
    /// It offers to go on after a drop when it is asked for it.
    offers: bool,
    /// It refuses to go on after all.
    refuses: bool,
    window: Duration,
}

#[derive(Default)]
struct Seen {
    configurations: Vec<Value>,
    /// Pings that came, taken over streams, and messages that came for a second time.
    pings: usize,
    resumed: usize,
    /// Old connections that were closed with a goodbye.
    goodbyes: usize,
}

struct Soniox {
    streams: Mutex<BTreeMap<u64, Held>>,
    seen: Mutex<Seen>,
    ends: Vec<Arc<Vec<i16>>>,
    manners: Manners,
    /// The port it is reached at.
    public: std::sync::OnceLock<u16>,
}

impl Soniox {
    async fn start(manners: Manners, scripts: &[&Script]) -> (Arc<Self>, u16) {
        let ends = scripts
            .iter()
            .map(|script| Arc::new(script.lines.iter().map(|line| line.text.trim_end_matches('.').rsplit('w').next().unwrap().parse().unwrap()).collect::<Vec<i16>>()))
            .collect();
        let soniox = Arc::new(Self { streams: Mutex::default(), seen: Mutex::default(), ends, manners, public: std::sync::OnceLock::new() });
        let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let port = listener.local_addr().unwrap().port();
        let server = soniox.clone();
        tokio::spawn(async move {
            let mut connections = 0;
            while let Ok((stream, _)) = listener.accept().await {
                connections += 1;
                tokio::spawn(server.clone().serve(stream, connections));
            }
        });
        (soniox, port)
    }

    async fn serve(self: Arc<Self>, stream: TcpStream, connection: u64) {
        let mut side = 0;
        #[allow(clippy::result_large_err)]
        let look = |request: &Request, response: Response| {
            assert_eq!(request.headers().get("authorization").and_then(|key| key.to_str().ok()), Some(format!("Bearer {KEY}").as_str()), "the key goes with every connection");
            side = request.uri().query().and_then(|q| q.split('&').find_map(|part| part.strip_prefix("side="))).and_then(|side| side.parse().ok()).unwrap_or(0);
            Ok(response)
        };
        let Ok(mut ws) = tokio_tungstenite::accept_hdr_async(stream, look).await else { return };
        let Some(Ok(Message::Text(first))) = ws.next().await else { return };
        let first: Value = serde_json::from_str(first.as_str()).unwrap();
        let id = if first["type"] == "reconnect" {
            let answer = self.take_over(&first, connection);
            let (id, answer, missed) = match answer {
                Ok(taken) => taken,
                Err(refusal) => {
                    let _ = ws.send(Message::text(refusal.to_string())).await;
                    return;
                }
            };
            for text in std::iter::once(answer.to_string()).chain(missed) {
                if ws.send(Message::text(text)).await.is_err() {
                    return;
                }
            }
            id
        } else {
            assert!(first.get("api_key").is_none(), "no message holds the key");
            lock(&self.seen).configurations.push(first.clone());
            let token = format!("token-{connection}");
            let hearing = Hearing { ends: self.ends[side].clone(), ..Hearing::default() };
            lock(&self.streams).insert(connection, Held { hearing, token: token.clone(), requests: 0, replies: vec![], finished: false, last_message: Instant::now(), owner: connection });
            if first["enable_reconnect"] == true && self.manners.offers {
                let port = self.public.get().unwrap();
                let offer = json!({"type": "reconnect", "reconnect_token": token, "reconnect_url": format!("ws://127.0.0.1:{port}/transcribe-websocket?reconnect=true&r={connection}")});
                let _ = ws.send(Message::text(offer.to_string())).await;
            }
            connection
        };
        while let Some(Ok(message)) = ws.next().await {
            let answers = {
                let mut streams = lock(&self.streams);
                if let Message::Close(_) = &message {
                    // A goodbye ends the stream, also one on its old connection.
                    lock(&self.seen).goodbyes += 1;
                    streams.remove(&id);
                    return;
                }
                let Some(held) = streams.get_mut(&id) else { return };
                if held.owner != connection {
                    return;
                }
                held.last_message = Instant::now();
                match &message {
                    Message::Text(text) if text.contains("\"ping\"") => {
                        lock(&self.seen).pings += 1;
                        let ping: Value = serde_json::from_str(text.as_str()).unwrap();
                        vec![json!({"type": "pong", "id": ping["id"]}).to_string()]
                    }
                    Message::Binary(_) | Message::Text(_) => {
                        held.requests += 1;
                        let last = matches!(&message, Message::Text(text) if text.is_empty());
                        let sound: &[u8] = if let Message::Binary(sound) = &message { sound } else { &[] };
                        let mut answers = Vec::new();
                        for mut reply in held.hearing.hear(sound, last) {
                            reply["seq"] = (held.replies.len() as u64 + 1).into();
                            held.replies.push(reply.to_string());
                            answers.push(reply.to_string());
                        }
                        held.finished |= last;
                        answers
                    }
                    _ => vec![],
                }
            };
            for answer in answers {
                if ws.send(Message::text(answer)).await.is_err() {
                    return;
                }
            }
        }
    }

    fn take_over(&self, ask: &Value, connection: u64) -> Result<(u64, Value, Vec<String>), Value> {
        let mut streams = lock(&self.streams);
        let window = self.manners.window;
        let refused = json!({"tokens": [], "error_code": 400, "error_type": "reconnect_failed", "error_message": "The stream has ended."});
        let held = streams.iter_mut().find(|(_, held)| ask["reconnect_token"] == held.token.as_str() && held.last_message.elapsed() < window);
        let Some((id, held)) = held.filter(|_| !self.manners.refuses) else { return Err(refused) };
        let from = ask["last_seq"].as_u64().unwrap() as usize;
        (held.token, held.owner, held.last_message) = (format!("token-{connection}"), connection, Instant::now());
        lock(&self.seen).resumed += 1;
        Ok((*id, json!({"type": "reconnected", "reconnect_token": held.token, "last_request": held.requests}), held.replies[from..].to_vec()))
    }
}

// ---- a network that can be cut -------------------------------------------------------------------------------------

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
enum Line {
    Up,
    /// Nothing comes through and nobody says so: a laptop that lost its Wi-Fi. A connection begun now never gets through,
    /// not even later: the laptop has another address by then.
    Silent,
    /// The same, but the laptop keeps its address: what was begun or sent meanwhile gets through when the network is back.
    Asleep,
    /// Every connection ends, and none can be made.
    Broken,
}

struct Network {
    port: u16,
    line: watch::Sender<Line>,
}

impl Network {
    async fn to(soniox: &Soniox, port: u16) -> Self {
        let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let public = listener.local_addr().unwrap().port();
        soniox.public.set(public).unwrap();
        let (line, seen) = watch::channel(Line::Up);
        tokio::spawn(async move {
            while let Ok((client, _)) = listener.accept().await {
                tokio::spawn(carry(client, port, seen.clone()));
            }
        });
        Self { port: public, line }
    }

    fn is(&self, line: Line) {
        self.line.send_if_modified(|now| std::mem::replace(now, line) != line);
    }
}

async fn carry(mut client: TcpStream, port: u16, mut line: watch::Receiver<Line>) {
    if *line.borrow_and_update() == Line::Asleep {
        let _ = line.wait_for(|now| *now != Line::Asleep).await;
    }
    let now = *line.borrow_and_update();
    if now == Line::Up {
        let Ok(mut server) = TcpStream::connect(("127.0.0.1", port)).await else { return };
        let ((from_app, to_app), (from_soniox, to_soniox)) = (client.split(), server.split());
        let _ = tokio::try_join!(pump(from_app, to_soniox, line.clone()), pump(from_soniox, to_app, line));
        return;
    }
    if now == Line::Silent {
        std::future::pending::<()>().await;
    }
}

/// One direction of a connection. `Err`: it is broken.
async fn pump(mut from: impl AsyncRead + Unpin, mut to: impl AsyncWrite + Unpin, mut line: watch::Receiver<Line>) -> Result<(), ()> {
    let mut bytes = [0; 8_192];
    loop {
        let now = *line.borrow_and_update();
        match now {
            Line::Up => {}
            Line::Asleep => {
                line.changed().await.map_err(drop)?;
                continue;
            }
            // Both ends keep a connection that carries nothing any more.
            Line::Silent => std::future::pending().await,
            Line::Broken => return Err(()),
        }
        tokio::select! {
            read = from.read(&mut bytes) => match read {
                Ok(0) | Err(_) => return to.shutdown().await.map_err(drop),
                Ok(count) => to.write_all(&bytes[..count]).await.map_err(drop)?,
            },
            changed = line.changed() => changed.map_err(drop)?,
        }
    }
}

// ---- our side ------------------------------------------------------------------------------------------------------

fn grant(network: &Network, side: usize) -> Grant {
    Grant {
        channel: "them".into(),
        transport: "websocket".into(),
        protocol: Some("soniox_rt_header".into()),
        ws_url: Some(format!("ws://127.0.0.1:{}/transcribe-websocket?side={side}", network.port)),
        max_session_seconds: Some(10_800),
        redeem_by: None,
        audio: Some(AudioSpec { encoding: "pcm_s16le".into(), sample_rate: 16_000, channels: 1, frame_ms: 120 }),
        init_messages: vec![json!({"model": "stt-rt-v6", "audio_format": "pcm_s16le"})],
        api_key: Some(KEY.into()),
    }
}

/// One side of the call as the app hears it.
struct Side {
    pcm: UnboundedSender<Vec<u8>>,
    stop: watch::Sender<bool>,
    events: Arc<Mutex<Vec<SttEvent>>>,
    task: JoinHandle<Result<(), String>>,
    fed: usize,
}

/// The times of the tests with many drops: a fiftieth of the real ones.
const QUICK: ResumeTiming = ResumeTiming { ping: Duration::from_millis(100), window: Duration::from_millis(1_500), retry: Duration::from_millis(20) };

impl Side {
    fn open(network: &Network, side: usize, options: SessionOptions) -> Self {
        let (pcm, from) = unbounded_channel();
        let (stop, stopped) = watch::channel(false);
        let events = Arc::new(Mutex::new(Vec::new()));
        let sink = events.clone();
        let task = tokio::spawn(run_session_with(grant(network, side), from, stopped, move |event| lock(&sink).push(event), options));
        Self { pcm, stop, events, task, fed: 0 }
    }

    fn calm(network: &Network, side: usize, timing: ResumeTiming) -> Self {
        Self::open(network, side, SessionOptions::LIVE.with_words(true).with_resume(Some(timing)))
    }

    /// The sound of `script` up to `to`, at once.
    fn feed(&mut self, script: &Script, to: Duration) {
        let to = ((to.as_millis() as u64 / CELL_MS) as usize).min(script.cells.len());
        while self.fed < to {
            let next = (self.fed + 10).min(to);
            let _ = self.pcm.send(script.sound(self.fed, next));
            self.fed = next;
        }
    }

    fn lines(&self) -> usize {
        lock(&self.events).iter().filter(|event| matches!(event, SttEvent::Final { .. })).count()
    }

    /// Waits until it has said every line that ended a while before `at`.
    async fn caught_up(&self, script: &Script, at: Duration, within: Duration) {
        let wanted = script.lines.iter().filter(|line| line.end_ms + 1_000 < at.as_millis() as u64).count();
        let by = Instant::now() + within;
        while self.lines() < wanted {
            assert!(Instant::now() < by, "{} of {wanted} lines after {within:?}", self.lines());
            tokio::time::sleep(Duration::from_millis(5)).await;
        }
    }

    /// The same on a machine of any speed: as long as lines come it waits on, and nothing new for `still` means that one is lost.
    async fn caught_up_in_its_own_time(&self, script: &Script, at: Duration, still: Duration) {
        let wanted = script.lines.iter().filter(|line| line.end_ms + 1_000 < at.as_millis() as u64).count();
        let (mut had, mut since) = (self.lines(), Instant::now());
        while had < wanted {
            tokio::time::sleep(Duration::from_millis(5)).await;
            let has = self.lines();
            if has > had {
                (had, since) = (has, Instant::now());
            }
            assert!(since.elapsed() < still, "{had} of {wanted} lines, and nothing new for {still:?}");
        }
    }

    async fn end(self) -> (Result<(), String>, Vec<SttEvent>) {
        let _ = self.stop.send(true);
        let ended = tokio::time::timeout(Duration::from_secs(10), self.task).await.expect("it ends").unwrap();
        (ended, std::mem::take(&mut lock(&self.events)))
    }
}

/// What the app had of a side at the end: every line with its times and its translation.
fn heard(events: &[SttEvent]) -> Vec<Said> {
    let mut lines: Vec<Said> = Vec::new();
    let mut numbers: Vec<u64> = Vec::new();
    let mut translations: BTreeMap<u64, String> = BTreeMap::new();
    let mut closed = None;
    for event in events {
        match event {
            SttEvent::Line(line) if line.closed => {
                let ours = line.translation.as_ref().map(|t| t.text.clone()).unwrap_or_default();
                translations.insert(line.n, ours);
                closed = Some(line.n);
            }
            SttEvent::Translated { line, translation } => {
                translations.insert(*line, translation.text.clone());
            }
            SttEvent::Final { text, start_ms, end_ms } => {
                numbers.push(closed.take().expect("the words of a line come before it"));
                lines.push(Said { text: text.clone(), translation: String::new(), start_ms: start_ms.unwrap(), end_ms: end_ms.unwrap() });
            }
            _ => {}
        }
    }
    for (line, n) in lines.iter_mut().zip(numbers) {
        line.translation = translations.remove(&n).unwrap_or_default();
    }
    lines
}

/// The first line that is not as it was said.
#[track_caller]
fn all_as_said(events: &[SttEvent], script: &Script) {
    let heard = heard(events);
    for (at, (heard, said)) in heard.iter().zip(&script.lines).enumerate() {
        assert_eq!(heard, said, "line {at} of {}", script.lines.len());
    }
    assert_eq!(heard.len(), script.lines.len());
}

const REAL: Manners = Manners { offers: true, refuses: false, window: Duration::from_secs(20) };

/// "Done when": 60 minutes, both sides, the network gone for 5 seconds in the middle. The minutes far from the drop pass
/// quickly; from 2 seconds before it until everything is caught up the sound comes as it is spoken.
#[tokio::test(flavor = "multi_thread")]
async fn an_hour_with_five_seconds_without_network_loses_no_line_and_mixes_no_translation() {
    let hour = Duration::from_secs(3_600);
    let scripts = [Script::new(hour, 11), Script::new(hour, 12)];
    let (soniox, port) = Soniox::start(REAL, &[&scripts[0], &scripts[1]]).await;
    let network = Network::to(&soniox, port).await;
    let mut sides = [Side::calm(&network, 0, ResumeTiming::SONIOX), Side::calm(&network, 1, ResumeTiming::SONIOX)];

    let half = hour / 2;
    let minute = Duration::from_secs(60);
    for (side, script) in sides.iter_mut().zip(&scripts) {
        for at in 1..=30 {
            side.feed(script, minute * at);
            side.caught_up(script, minute * at, Duration::from_secs(20)).await;
        }
    }
    assert_eq!(lock(&soniox.seen).resumed, 0);
    let (start, mut spoken) = (Instant::now(), Duration::ZERO);
    let (cut, back, end) = (Duration::from_secs(2), Duration::from_secs(7), Duration::from_secs(16));
    while spoken < end {
        spoken += Duration::from_millis(100);
        tokio::time::sleep_until(start + spoken).await;
        network.is(if spoken >= cut && spoken < back { Line::Silent } else { Line::Up });
        for (side, script) in sides.iter_mut().zip(&scripts) {
            side.feed(script, half + spoken);
        }
    }
    for (side, script) in sides.iter().zip(&scripts) {
        side.caught_up(script, half + spoken, Duration::from_secs(3)).await;
    }
    assert_eq!(lock(&soniox.seen).resumed, 2, "each side's stream went on");
    for (mut side, script) in sides.into_iter().zip(&scripts) {
        for at in 31..=60 {
            side.feed(script, minute * at);
            side.caught_up(script, minute * at, Duration::from_secs(20)).await;
        }
        let (ended, events) = side.end().await;
        assert_eq!(ended, Ok(()));
        assert!(script.lines.len() > 500, "a call of an hour, not of a few lines: {}", script.lines.len());
        all_as_said(&events, script);
    }
    let seen = lock(&soniox.seen);
    assert_eq!(seen.configurations.len(), 2, "one stream for each side, from the first word to the last");
    assert!(seen.configurations.iter().all(|first| first["enable_reconnect"] == true && first["model"] == "stt-rt-v6"));
}

/// Many drops, long and short, silent and not, wherever they fall: in a word, between a line and its translation, in the
/// middle of catching up after the last one.
#[tokio::test(flavor = "multi_thread")]
async fn drops_anywhere_lose_nothing() {
    for (seed, how) in [(1, Line::Silent), (2, Line::Broken), (3, Line::Silent), (4, Line::Broken)] {
        let length = Duration::from_secs(300);
        let script = Script::new(length, seed);
        let (soniox, port) = Soniox::start(Manners { window: QUICK.window, ..REAL }, &[&script]).await;
        let network = Network::to(&soniox, port).await;
        let mut side = Side::calm(&network, 0, QUICK);
        let mut chance = Chance(seed);
        let mut at = Duration::ZERO;
        while at < length {
            // About 30 times as fast as it is spoken.
            for _ in 0..chance.upto(4, 40) {
                at += Duration::from_millis(chance.upto(100, 500));
                side.feed(&script, at);
                tokio::time::sleep(Duration::from_millis(10)).await;
            }
            network.is(how);
            for _ in 0..chance.upto(1, 25) {
                at += Duration::from_millis(chance.upto(100, 500));
                side.feed(&script, at);
                tokio::time::sleep(Duration::from_millis(10)).await;
            }
            network.is(Line::Up);
        }
        tokio::time::sleep(QUICK.ping * 3).await;
        side.caught_up_in_its_own_time(&script, length, Duration::from_secs(20)).await;
        let (ended, events) = side.end().await;
        assert_eq!(ended, Ok(()), "{how:?} {seed}");
        all_as_said(&events, &script);
        let resumed = lock(&soniox.seen).resumed;
        assert!(resumed >= 5, "{resumed} drops noticed");
    }
}

/// Longer than Soniox waits, or a Soniox that takes nothing up again: the stream ends as a dropped connection, so a new
/// one is opened.
#[tokio::test(flavor = "multi_thread")]
async fn a_stream_that_cannot_go_on_ends_as_a_dropped_connection() {
    for refuses in [false, true] {
        let script = Script::new(Duration::from_secs(60), 5);
        let (soniox, port) = Soniox::start(Manners { refuses, window: QUICK.window, ..REAL }, &[&script]).await;
        let network = Network::to(&soniox, port).await;
        let mut side = Side::calm(&network, 0, QUICK);
        side.feed(&script, Duration::from_secs(20));
        side.caught_up(&script, Duration::from_secs(20), Duration::from_secs(5)).await;
        network.is(Line::Broken);
        if refuses {
            tokio::time::sleep(Duration::from_millis(100)).await;
            network.is(Line::Up);
        }
        let from = Instant::now();
        let ended = tokio::time::timeout(Duration::from_secs(5), side.task).await.expect("it gives up").unwrap();
        assert_eq!(ended, Err(NOT_RESUMED_ERROR.to_string()));
        assert_eq!(classify(NOT_RESUMED_ERROR), Ended::Dropped);
        assert!(refuses == (from.elapsed() < QUICK.window / 2), "a refusal is final at once: {:?}", from.elapsed());
    }
}

/// Stopped while the network is gone: it ends in the time every stream has for its last words; and with the network back
/// in time these come.
#[tokio::test(flavor = "multi_thread")]
async fn a_stop_during_a_drop_waits_for_the_last_words_as_long_as_any_stop() {
    for back in [false, true] {
        let script = Script::new(Duration::from_secs(40), 6);
        let (soniox, port) = Soniox::start(REAL, &[&script]).await;
        let network = Network::to(&soniox, port).await;
        let mut side = Side::calm(&network, 0, ResumeTiming { ping: Duration::from_millis(500), ..ResumeTiming::SONIOX });
        side.feed(&script, Duration::from_secs(20));
        side.caught_up(&script, Duration::from_secs(20), Duration::from_secs(5)).await;
        network.is(Line::Broken);
        side.feed(&script, Duration::from_secs(40));
        tokio::time::sleep(Duration::from_millis(300)).await;
        let from = Instant::now();
        let _ = side.stop.send(true);
        if back {
            tokio::time::sleep(Duration::from_millis(700)).await;
            network.is(Line::Up);
        }
        let (ended, events) = side.end().await;
        assert!(from.elapsed() < Duration::from_millis(3_600), "{:?}", from.elapsed());
        if back {
            assert_eq!(ended, Ok(()));
            all_as_said(&events, &script);
        } else {
            assert_eq!(ended, Err(NOT_RESUMED_ERROR.to_string()));
        }
    }
}

/// Without the option nothing is asked for, and a Soniox that doesn't offer it is left as it is: a drop ends the stream.
#[tokio::test(flavor = "multi_thread")]
async fn a_stream_without_it_is_as_it_always_was() {
    for (options, asks) in [(SessionOptions::LIVE.with_words(true), false), (SessionOptions::LIVE.with_words(true).with_resume(Some(QUICK)), true)] {
        let script = Script::new(Duration::from_secs(60), 7);
        let (soniox, port) = Soniox::start(Manners { offers: false, ..REAL }, &[&script]).await;
        let network = Network::to(&soniox, port).await;
        let mut side = Side::open(&network, 0, options);
        side.feed(&script, Duration::from_secs(20));
        side.caught_up(&script, Duration::from_secs(20), Duration::from_secs(5)).await;
        tokio::time::sleep(QUICK.ping * 3).await;
        network.is(Line::Broken);
        let ended = tokio::time::timeout(Duration::from_secs(1), side.task).await.expect("it ends at once").unwrap();
        assert_ne!(ended, Err(NOT_RESUMED_ERROR.to_string()));
        let seen = lock(&soniox.seen);
        assert_eq!(seen.configurations[0].get("enable_reconnect").is_some(), asks);
        assert_eq!((seen.pings, seen.resumed), (0, 0));
    }
}

/// The old connection is let go without a goodbye: Soniox would end the stream.
#[tokio::test(flavor = "multi_thread")]
async fn a_lost_connection_is_never_closed_with_a_goodbye() {
    // Asleep: what is written into the old connection arrives when the network is back.
    for how in [Line::Silent, Line::Asleep] {
        let script = Script::new(Duration::from_secs(60), 8);
        let (soniox, port) = Soniox::start(Manners { window: QUICK.window, ..REAL }, &[&script]).await;
        let network = Network::to(&soniox, port).await;
        let mut side = Side::calm(&network, 0, QUICK);
        side.feed(&script, Duration::from_secs(20));
        side.caught_up(&script, Duration::from_secs(20), Duration::from_secs(5)).await;
        network.is(how);
        tokio::time::sleep(QUICK.ping * 3).await;
        network.is(Line::Up);
        side.feed(&script, Duration::from_secs(60));
        side.caught_up(&script, Duration::from_secs(60), Duration::from_secs(5)).await;
        let (goodbyes, resumed) = {
            let seen = lock(&soniox.seen);
            (seen.goodbyes, seen.resumed)
        };
        assert_eq!((goodbyes, resumed), (0, 1), "{how:?}");
        let (_, events) = side.end().await;
        all_as_said(&events, &script);
    }
}

/// Longer than Soniox waits (or an engine that takes no stream up again): the next stream gets what was said since the
/// last finished line first. Every line is there once and at its time; only a translation that had not come before the
/// break may be missing, and none is on another line.
#[tokio::test(flavor = "multi_thread")]
async fn a_break_longer_than_soniox_waits_loses_no_line_and_says_none_twice() {
    for resume in [Some(QUICK), None] {
        let length = Duration::from_secs(400);
        let script = Script::new(length, 9);
        let (soniox, port) = Soniox::start(Manners { window: QUICK.window, ..REAL }, &[&script]).await;
        let network = Arc::new(Network::to(&soniox, port).await);
        let kept = Arc::new(Kept::new("call", 0));
        let capture = kept.feed(Channel::System, || true);
        let (stop, stopped) = watch::channel(false);
        let heard_all: Arc<Mutex<Vec<Said>>> = Arc::default();

        // As the app does it: one stream after the other, each from where the kept sound starts.
        let streams = {
            let (kept, network, all) = (kept.clone(), network.clone(), heard_all.clone());
            tokio::spawn(async move {
                let mut opened = 0;
                while !*stopped.borrow() {
                    let (to, from) = unbounded_channel();
                    let base = kept.hand(Channel::System, to);
                    let events = Arc::new(Mutex::new(Vec::new()));
                    let (sink, finishes) = (events.clone(), kept.clone());
                    let on_event = move |event: SttEvent| {
                        if let SttEvent::Final { end_ms: Some(end), .. } = &event {
                            finishes.finished(Channel::System, base + end);
                        }
                        lock(&sink).push(event);
                    };
                    let options = SessionOptions::LIVE.with_words(true).with_resume(resume).with_quiet(Duration::from_millis(200)).with_pre_begin(KEPT_MAX);
                    let _ = run_session_with(grant(&network, 0), from, stopped.clone(), on_event, options).await;
                    kept.park();
                    let lines = heard(&lock(&events));
                    opened += usize::from(!lines.is_empty());
                    lock(&all).extend(lines.into_iter().map(|line| Said { start_ms: line.start_ms + base, end_ms: line.end_ms + base, ..line }));
                    tokio::time::sleep(Duration::from_millis(50)).await;
                }
                opened
            })
        };

        let (mut at, mut fed, mut chance) = (Duration::ZERO, 0, Chance(9));
        let mut breaks = 0;
        while at < length {
            for _ in 0..chance.upto(40, 120) {
                at += Duration::from_millis(100);
                let to = ((at.as_millis() as u64 / CELL_MS) as usize).min(script.cells.len());
                capture.send(script.sound(fed, to)).unwrap();
                fed = to;
                tokio::time::sleep(Duration::from_millis(15)).await;
            }
            // Without pings a silent break is only noticed much later (as it always was).
            network.is(if breaks % 2 == 0 || resume.is_none() { Line::Broken } else { Line::Asleep });
            breaks += 1;
            // Two seconds: longer than the pretend Soniox keeps a stream; the sound goes on for 40 s meanwhile.
            for _ in 0..200 {
                at += Duration::from_millis(200);
                let to = ((at.as_millis() as u64 / CELL_MS) as usize).min(script.cells.len());
                capture.send(script.sound(fed, to)).unwrap();
                fed = to;
                tokio::time::sleep(Duration::from_millis(10)).await;
            }
            network.is(Line::Up);
        }
        tokio::time::sleep(Duration::from_secs(3)).await;
        stop.send_replace(true);
        let opened = tokio::time::timeout(Duration::from_secs(10), streams).await.expect("the last stream ends").unwrap();
        assert!(opened >= breaks, "{opened} streams for {breaks} breaks ({resume:?})");

        let heard = std::mem::take(&mut *lock(&heard_all));
        let mut missing = 0;
        for (at, (heard, said)) in heard.iter().zip(&script.lines).enumerate() {
            assert_eq!((&heard.text, heard.start_ms, heard.end_ms), (&said.text, said.start_ms, said.end_ms), "line {at} of {}", script.lines.len());
            assert!(said.translation.starts_with(&heard.translation), "line {at}: {} | {}", heard.translation, said.translation);
            missing += usize::from(heard.translation != said.translation);
        }
        assert_eq!(heard.len(), script.lines.len());
        assert!(missing <= breaks, "{missing} translations for {breaks} breaks");
    }
}

/// The stream that goes on for a broken one catches up at its pace. When its own connection drops meanwhile, it goes on over
/// the next one: what waits, and what is said in between, is sent once and in its order.
#[tokio::test(flavor = "multi_thread")]
async fn a_drop_while_a_stream_catches_up_loses_nothing_and_says_nothing_twice() {
    let script = Script::new(Duration::from_secs(20), 11);
    let (soniox, port) = Soniox::start(Manners { window: QUICK.window, ..REAL }, &[&script]).await;
    let network = Network::to(&soniox, port).await;
    let mut side = Side::open(&network, 0, SessionOptions::LIVE.resumed().with_words(true).with_resume(Some(QUICK)).with_pre_begin(KEPT_MAX));
    side.feed(&script, Duration::from_secs(12));
    for (how, to) in [(Line::Broken, 15), (Line::Asleep, 18), (Line::Broken, 20)] {
        tokio::time::sleep(Duration::from_millis(1_500)).await;
        network.is(how);
        side.feed(&script, Duration::from_secs(to));
        tokio::time::sleep(QUICK.ping * 3).await;
        network.is(Line::Up);
    }
    side.caught_up(&script, Duration::from_secs(20), Duration::from_secs(20)).await;
    let (ended, events) = side.end().await;
    assert_eq!(ended, Ok(()));
    all_as_said(&events, &script);
    assert!(lock(&soniox.seen).resumed >= 3);
}

/// Captions go off and the call ends while the connection is gone and sound still waits: nothing of it is sent when the
/// connection is back, though it was said while captions were on.
#[tokio::test(flavor = "multi_thread")]
async fn what_waits_when_captions_go_off_and_the_call_ends_is_never_sent() {
    let script = Script::new(Duration::from_secs(20), 12);
    let (soniox, port) = Soniox::start(REAL, &[&script]).await;
    let network = Network::to(&soniox, port).await;
    let gate = Arc::new(AtomicBool::new(true));
    let timing = ResumeTiming { ping: Duration::from_millis(500), ..ResumeTiming::SONIOX };
    let options = SessionOptions::LIVE.resumed().with_words(true).with_resume(Some(timing)).with_audio_gate(gate.clone()).with_pre_begin(KEPT_MAX);
    let mut side = Side::open(&network, 0, options);
    side.feed(&script, Duration::from_secs(10));
    tokio::time::sleep(Duration::from_millis(500)).await;
    network.is(Line::Broken);
    side.feed(&script, Duration::from_secs(20));
    tokio::time::sleep(Duration::from_millis(200)).await;
    gate.store(false, Ordering::SeqCst);
    let _ = side.stop.send(true);
    network.is(Line::Up);
    let (_, events) = side.end().await;

    // Two seconds at once and then 1.25 times as fast as it was said: at most the words of the first four seconds.
    let last = script.cells[..400].iter().max().copied().unwrap_or_default();
    let words = |line: &Said| line.text.split(' ').filter_map(|word| word.trim_matches(|c: char| !c.is_ascii_digit()).parse::<i16>().ok()).max();
    let most = heard(&events).iter().filter_map(words).max().unwrap_or_default();
    assert!(most <= last, "word {most} was sent, the first four seconds end with word {last}");
}

/// Captions go off while the network is gone, somebody says something that is for nobody, and captions go on again before
/// the stream is back. None of it is sent then. What is said after it stands where it was said.
#[tokio::test(flavor = "multi_thread")]
async fn what_is_said_while_captions_are_off_is_never_sent_not_even_after_a_drop() {
    for how in [Some(Line::Broken), Some(Line::Silent), None] {
        let script = Script::new(Duration::from_secs(60), 7);
        let (soniox, port) = Soniox::start(REAL, &[&script]).await;
        let network = Network::to(&soniox, port).await;
        let gate = Arc::new(AtomicBool::new(true));
        let timing = ResumeTiming { ping: Duration::from_millis(500), ..ResumeTiming::SONIOX };
        let mut side = Side::open(&network, 0, SessionOptions::LIVE.with_words(true).with_resume(Some(timing)).with_audio_gate(gate.clone()));
        side.feed(&script, Duration::from_secs(18));
        side.caught_up(&script, Duration::from_secs(18), Duration::from_secs(5)).await;
        if let Some(how) = how {
            network.is(how);
        }
        tokio::time::sleep(Duration::from_millis(200)).await;
        gate.store(false, Ordering::SeqCst);
        side.feed(&script, Duration::from_secs(30));
        tokio::time::sleep(Duration::from_millis(500)).await;
        gate.store(true, Ordering::SeqCst);
        side.feed(&script, Duration::from_secs(45));
        network.is(Line::Up);
        side.feed(&script, Duration::from_secs(60));
        tokio::time::sleep(Duration::from_secs(3)).await;
        let (_, events) = side.end().await;

        let heard = heard(&events);
        let is_there = |line: &&Said| heard.iter().any(|heard| heard.text == line.text);
        let private: Vec<&Said> = script.lines.iter().filter(|line| line.start_ms > 18_000 && line.end_ms < 30_000).collect();
        assert!(!private.is_empty() && !private.iter().any(is_there), "{how:?}: said while captions were off");
        for said in script.lines.iter().filter(|line| line.end_ms < 18_000 || line.start_ms > 30_000) {
            let line = heard.iter().find(|heard| heard.text == said.text);
            assert_eq!(line.map(|line| (line.start_ms, line.end_ms)), Some((said.start_ms, said.end_ms)), "{how:?}");
        }
    }
}
