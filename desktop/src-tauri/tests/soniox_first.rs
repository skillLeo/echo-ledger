//! A call whose captions begin at Soniox and lose it: full before the start, out of money, or gone in the middle. Both sides
//! say numbered words, and each engine writes down only the words it really heard. Every word has to be in the captions
//! once, in its order, whichever engine wrote it.
//!
//! The app's own: the recorder, the stream and its plan (`stt::shared`, `stt::one_stream`), the sound kept for the next
//! engine (`stt::kept`, `audio::live_feed`), the sockets, the seams and the times. STAND-IN, because the app has no code for
//! it without its window: what `AppHandle` does with the plan's steps, marked with the function it follows.
//!
//! The real companies, by hand, on a Mac (a computer's voice says a known Arabic text into a file; nothing is played), with
//! test keys that have a small spend limit. Two streams at once, never more; neither key is ever printed:
//! `ECHOLEDGER_SONIOX_TEST_KEY=… ECHOLEDGER_ASSEMBLYAI_TEST_KEY=… cargo test --test soniox_first -- --ignored --nocapture`

mod common;

use std::collections::{HashMap, VecDeque};
use std::sync::atomic::{AtomicBool, AtomicUsize, Ordering};
use std::sync::{Arc, LazyLock, Mutex, mpsc as blocking};
use std::time::{Duration, Instant};

use desktop_lib::audio::live_feed::LiveSink;
use desktop_lib::audio::recorder::Recorder;
use desktop_lib::audio::types::{AudioChunk, Channel, TARGET_RATE};
use desktop_lib::audio::{RecorderLink, recorder_loop};
use desktop_lib::error::AppError;
use desktop_lib::net::models::{Grant, SttTokenResponse};
use desktop_lib::stt::captions::CaptionEvent;
use desktop_lib::stt::handover::{self, Chain, Run, Socket, StartNews, Timeline};
use desktop_lib::stt::kept::{FOR_ROOM, KEPT_MAX, Kept};
use desktop_lib::stt::one_stream::{Feature, Shown};
use desktop_lib::stt::protocol::SttEvent;
use desktop_lib::stt::seam::Said;
use desktop_lib::stt::shared::{Carrier, PracticeStop, STALE_RUN, SharedStream, waits_with_its_sound};
use desktop_lib::stt::stream::{SessionOptions, SessionUsage, run_session_into};
use desktop_lib::stt::{RefusalSource, caption_event};
use futures_util::{SinkExt, StreamExt};
use serde_json::json;
use tokio::net::{TcpListener, TcpStream};
use tokio::runtime::Runtime;
use tokio::sync::mpsc::{UnboundedReceiver, UnboundedSender};
use tokio::sync::watch;
use tokio::task::JoinHandle;
use tokio_tungstenite::WebSocketStream;
use tokio_tungstenite::tungstenite::{ClientRequestBuilder, Message};
use tokio_tungstenite::tungstenite::handshake::server::{Request, Response};

const CALL: &str = "rec-1";
const CHANNELS: [Channel; 2] = [Channel::Mic, Channel::System];

// ---- what is said ----------------------------------------------------------------------------------------------------

/// The other side's words have their own numbers.
const THEIRS: u64 = 500;

/// Words of 400 ms (300 of them sound): so many without a pause make a sentence, then nothing is said for 800 ms.
#[derive(Clone, Copy)]
struct Talk {
    sentences: u64,
    words: u64,
}

const SHORT: Talk = Talk { sentences: 6, words: 8 };
/// 16 seconds in one breath.
const LONG: Talk = Talk { sentences: 2, words: 40 };

impl Talk {
    fn sentence_ms(self) -> u64 {
        self.words * 400 + 800
    }

    /// The word a side says at `ms` of the call.
    fn word(self, channel: Channel, ms: u64) -> Option<u64> {
        let (sentence, at) = (ms / self.sentence_ms(), ms % self.sentence_ms());
        (sentence < self.sentences && at < self.words * 400 && at % 400 < 300).then(|| sentence * self.words + at / 400 + 1 + if channel == Channel::System { THEIRS } else { 0 })
    }

    fn all(self, channel: Channel) -> Vec<u64> {
        let first = if channel == Channel::System { THEIRS + 1 } else { 1 };
        (first..first + self.sentences * self.words).collect()
    }
}

/// What the two sides of a call say.
#[derive(Clone)]
enum Says {
    Numbers(Talk),
    /// 16 kHz, each side its own.
    Voices([Arc<Vec<f32>>; 2]),
}

impl Says {
    fn ms(&self) -> u64 {
        match self {
            Self::Numbers(talk) => talk.sentences * talk.sentence_ms(),
            Self::Voices(sides) => sides.iter().map(|side| side.len() as u64 / 16).max().unwrap_or(0),
        }
    }

    /// 20 ms from `ms` on.
    fn sound(&self, channel: Channel, ms: u64) -> Vec<f32> {
        match self {
            Self::Numbers(talk) => vec![loudness(talk.word(channel, ms)); TARGET_RATE as usize / 50],
            Self::Voices(sides) => (0..320).map(|n| sides[channel.index()].get(ms as usize * 16 + n).copied().unwrap_or(0.0)).collect(),
        }
    }
}

/// A word is a sound of its own loudness, so an engine knows which one it heard.
fn loudness(word: Option<u64>) -> f32 {
    word.map_or(0.0, |n| (n + 20) as f32 / 1_000.0)
}

/// What an engine heard on one stream.
#[derive(Default)]
struct Ear {
    samples: u64,
    now: u64,
    began: u64,
    quiet: u64,
    line: Vec<(u64, u64, u64)>,
}

/// What it has to say about it.
enum Heard {
    Word(u64, u64, u64),
    /// Half a second of nothing behind a word: the line is over.
    End(Vec<(u64, u64, u64)>),
}

impl Ear {
    fn hear(&mut self, pcm: &[u8]) -> Vec<Heard> {
        let mut heard = Vec::new();
        for sample in pcm.as_chunks::<2>().0 {
            let loud = f32::from(i16::from_le_bytes(*sample)) / 32_767.0 * 1_000.0;
            let word = if loud < 10.0 { 0 } else { loud.round() as u64 - 20 };
            let ms = self.samples / 16;
            if word != self.now {
                if self.now != 0 {
                    self.line.push((self.now, self.began, ms));
                    heard.push(Heard::Word(self.now, self.began, ms));
                }
                (self.now, self.began) = (word, ms);
            }
            self.quiet = if word == 0 { self.quiet + 1 } else { 0 };
            if self.quiet == 8_000 && !self.line.is_empty() {
                heard.push(Heard::End(std::mem::take(&mut self.line)));
            }
            self.samples += 1;
        }
        heard
    }
}

// ---- the engines -----------------------------------------------------------------------------------------------------

/// What Soniox does with a run's streams.
#[derive(Clone, Copy, Debug)]
enum Does {
    Hears,
    /// It takes the connection and answers with an error, as when it is full (429) or the account is empty (402).
    Refuses(i64),
    /// So long after the call began the connection is gone, with an error before it or without a word.
    IsGone(u64, Option<i64>),
}

struct Engines {
    address: String,
    soniox: Mutex<Does>,
    began: Mutex<Instant>,
    /// Somebody else hears: here is then only a line to them, which refuses or breaks as `Does` says.
    behind: Option<Behind>,
}

/// Where the line goes: the addresses of Soniox and of AssemblyAI.
struct Behind {
    soniox: String,
    assemblyai: String,
    keys: Option<Keys>,
}

impl Engines {
    async fn start(behind: Option<Behind>) -> Arc<Self> {
        let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let address = listener.local_addr().unwrap().to_string();
        let engines = Arc::new(Self { address, soniox: Mutex::new(Does::Hears), began: Mutex::new(Instant::now()), behind });
        let here = engines.clone();
        tokio::spawn(async move {
            while let Ok((stream, _)) = listener.accept().await {
                tokio::spawn(here.clone().listen(stream));
            }
        });
        engines
    }

    async fn listen(self: Arc<Self>, stream: TcpStream) {
        let (mut soniox, mut path, mut key) = (false, String::new(), None);
        #[allow(clippy::result_large_err)]
        let asked = |request: &Request, response: Response| {
            soniox = request.uri().path() == "/transcribe-websocket";
            path = request.uri().path_and_query().map(ToString::to_string).unwrap_or_default();
            key = request.headers().get("Authorization").and_then(|key| key.to_str().ok()).map(str::to_string);
            Ok(response)
        };
        let Ok(ws) = tokio_tungstenite::accept_hdr_async(stream, asked).await else { return };
        let does = *self.soniox.lock().unwrap();
        if let Some(behind) = &self.behind
            && !(soniox && matches!(does, Does::Refuses(_)))
        {
            let to = format!("{}{path}", if soniox { &behind.soniox } else { &behind.assemblyai });
            return self.pass_on(ws, to, key, if soniox { does } else { Does::Hears }).await;
        }
        let (mut to, mut from) = ws.split();
        let mut ear = Ear::default();
        if !soniox {
            let _ = to.send(Message::text(r#"{"type":"Begin","id":"invented","expires_at":1790000000}"#)).await;
        }
        let gone = self.gone(if soniox { does } else { Does::Hears });
        loop {
            let message = tokio::select! {
                message = from.next() => message,
                () = tokio::time::sleep_until(gone.into()) => {
                    if let Does::IsGone(_, Some(code)) = does {
                        let _ = to.send(error(code)).await;
                    }
                    return; // the connection is cut, without a goodbye
                }
            };
            match message {
                Some(Ok(Message::Binary(pcm))) if !pcm.is_empty() => {
                    for heard in ear.hear(&pcm) {
                        let said = if soniox { in_tokens(&heard) } else { in_a_turn(&heard) };
                        if let Some(said) = said
                            && to.send(Message::text(said)).await.is_err()
                        {
                            return;
                        }
                    }
                }
                Some(Ok(Message::Text(text))) if soniox && text.contains("audio_format") => {
                    if let Does::Refuses(code) = does {
                        let _ = to.send(error(code)).await;
                        return;
                    }
                    let _ = to.send(Message::text(r#"{"tokens":[],"final_audio_proc_ms":0,"total_audio_proc_ms":0}"#)).await;
                }
                Some(Ok(Message::Text(text))) if text.contains("Terminate") => {
                    let _ = to.send(Message::text(r#"{"type":"Termination","audio_duration_seconds":1,"session_duration_seconds":1}"#)).await;
                    return;
                }
                Some(Ok(Message::Binary(_))) => {
                    let _ = to.send(Message::text(r#"{"tokens":[],"finished":true}"#)).await;
                    return;
                }
                Some(Ok(_)) => {}
                _ => return,
            }
        }
    }
}

impl Engines {
    fn gone(&self, does: Does) -> Instant {
        match does {
            Does::IsGone(ms, _) => *self.began.lock().unwrap() + Duration::from_millis(ms),
            _ => Instant::now() + Duration::from_secs(3_600),
        }
    }

    /// Every message goes on to the company at `address` and back, until the line breaks.
    async fn pass_on(&self, app: WebSocketStream<TcpStream>, address: String, key: Option<String>, does: Does) {
        let mut request = ClientRequestBuilder::new(address.parse().unwrap());
        if let Some(key) = key {
            request = request.with_header("Authorization", key);
        }
        let (company, _) = tokio_tungstenite::connect_async(request).await.unwrap_or_else(|_| panic!("the company took no connection"));
        let ((mut to_app, mut from_app), (mut to_company, mut from_company)) = (app.split(), company.split());
        let gone = self.gone(does);
        loop {
            // Either side that hangs up ends both: no stream stays open at a company.
            let went = tokio::select! {
                message = from_app.next() => match message {
                    Some(Ok(message)) => to_company.send(message).await,
                    _ => return,
                },
                message = from_company.next() => match message {
                    Some(Ok(message)) => to_app.send(message).await,
                    _ => return,
                },
                () = tokio::time::sleep_until(gone.into()) => {
                    if let Does::IsGone(_, Some(code)) = does {
                        let _ = to_app.send(error(code)).await;
                    }
                    return;
                }
            };
            if went.is_err() {
                return;
            }
        }
    }
}

/// Soniox's words when it ends a stream.
fn error(code: i64) -> Message {
    Message::text(json!({"tokens": [], "error_code": code, "error_message": "invented"}).to_string())
}

/// The test keys of the real companies. As our server does, each stream gets a key of its own that is good for minutes.
struct Keys {
    soniox: String,
    assemblyai: String,
}

impl Keys {
    fn given() -> Self {
        let key = |name: &str| std::env::var(name).unwrap_or_else(|_| panic!("{name} (see the file's first lines)"));
        Self { soniox: key("ECHOLEDGER_SONIOX_TEST_KEY"), assemblyai: key("ECHOLEDGER_ASSEMBLYAI_TEST_KEY") }
    }

    async fn for_a_stream(&self, soniox: bool) -> String {
        let client = reqwest::Client::new();
        let (request, name) = if soniox {
            let body = json!({"usage_type": "transcribe_websocket", "expires_in_seconds": 60, "single_use": true, "max_session_duration_seconds": 180});
            (client.post("https://api.soniox.com/v1/auth/temporary-api-key").bearer_auth(&self.soniox).json(&body), "api_key")
        } else {
            let url = "https://streaming.assemblyai.com/v3/token?expires_in_seconds=60&max_session_duration_seconds=180";
            (client.get(url).header("Authorization", &self.assemblyai), "token")
        };
        let answer = request.send().await.expect("the company answered");
        let status = answer.status();
        let body: serde_json::Value = answer.json().await.unwrap_or_default();
        body[name].as_str().unwrap_or_else(|| panic!("no key for a stream: HTTP {status}")).to_string()
    }
}

/// Soniox is sure of a word as soon as it has heard it, and says the line's end behind it.
fn in_tokens(heard: &Heard) -> Option<String> {
    let (token, ms) = match heard {
        Heard::Word(n, from, to) => (json!({"text": format!(" w{n}"), "start_ms": from, "end_ms": to, "confidence": 0.9, "is_final": true}), *to),
        Heard::End(line) => (json!({"text": "<end>", "is_final": true}), line.last()?.2 + 500),
    };
    Some(json!({"tokens": [token], "final_audio_proc_ms": ms, "total_audio_proc_ms": ms}).to_string())
}

/// AssemblyAI says a line when it is over.
fn in_a_turn(heard: &Heard) -> Option<String> {
    let Heard::End(line) = heard else { return None };
    let text = line.iter().map(|(n, ..)| format!("w{n}")).collect::<Vec<_>>().join(" ");
    let words: Vec<_> = line.iter().map(|(n, from, to)| json!({"text": format!("w{n}"), "start": from, "end": to, "confidence": 0.9, "word_is_final": true})).collect();
    Some(json!({"type": "Turn", "end_of_turn": true, "turn_is_formatted": true, "transcript": text, "words": words}).to_string())
}

// ---- the server ------------------------------------------------------------------------------------------------------

/// One answer of the server: the engine, whether today's engine stands behind it, and how long the answer takes.
#[derive(Clone, Copy)]
struct Answer {
    soniox: Option<Does>,
    keeps_sound: bool,
    takes: Duration,
    /// Neither engine can take it: `429 engines_full`.
    full: bool,
}

/// Two words are said meanwhile.
const SOON: Duration = Duration::from_millis(900);

const fn first_soniox(does: Does) -> Answer {
    Answer { soniox: Some(does), keeps_sound: true, takes: SOON, full: false }
}

/// Today's engine in Soniox's place, in the server's first answer.
const fn at_once_today_s(takes: Duration) -> Answer {
    Answer { soniox: None, keeps_sound: true, takes, full: false }
}

/// Today's engine for a call that asks again.
const TODAY_S: Answer = Answer { soniox: None, keeps_sound: false, takes: SOON, full: false };

/// Soniox takes its time and gives no key, and today's engine can't take the start either.
const NOBODY: Answer = Answer { soniox: None, keeps_sound: false, takes: Duration::from_secs(4), full: true };

// ---- the app ---------------------------------------------------------------------------------------------------------

#[derive(Clone)]
struct App(Arc<Inner>);

struct Inner {
    stream: SharedStream,
    link: RecorderLink,
    engines: Arc<Engines>,
    answers: Mutex<VecDeque<Answer>>,
    began: Instant,
    kept: Mutex<Option<KeptSound>>,
    live: Mutex<Option<(u64, Arc<Run>)>>,
    sockets: AtomicUsize,
    /// The finished lines of each side, and which engine wrote them.
    written: Mutex<Vec<(Channel, String, String)>>,
    asked: Mutex<Vec<(u64, String)>>,
    shown: Mutex<Vec<Shown>>,
}

/// `stt::KeptCall`
#[derive(Clone)]
struct KeptSound {
    kept: Arc<Kept>,
    inputs: [UnboundedSender<Vec<u8>>; 2],
}

impl Inner {
    fn elapsed_ms(&self) -> u64 {
        self.began.elapsed().as_millis() as u64
    }

    /// `CaptureController::set_live_sink`
    fn set_live_sink(&self, channel: Channel, sink: Option<LiveSink>) {
        self.link.live.lock().unwrap()[channel.index()] = sink;
        self.link.live_version.fetch_add(1, Ordering::SeqCst);
    }

    /// `CaptureController::change_live`
    fn change_live(&self, change: impl Fn(LiveSink) -> Option<LiveSink>) {
        for sink in self.link.live.lock().unwrap().iter_mut() {
            *sink = sink.take().and_then(&change);
        }
        self.link.live_version.fetch_add(1, Ordering::SeqCst);
    }

    /// `LiveCaptions::keep_sound`
    fn keep_sound(&self, goes_on: bool) -> bool {
        let mut kept = self.kept.lock().unwrap();
        if !goes_on {
            *kept = None;
        }
        kept.iter().for_each(|sound| sound.kept.park());
        kept.is_some()
    }

    fn written(&self, channel: Channel) -> Vec<u64> {
        self.written.lock().unwrap().iter().filter(|(side, ..)| *side == channel).flat_map(|(_, text, _)| numbers(text)).collect()
    }
}

fn numbers(text: &str) -> Vec<u64> {
    text.split_whitespace().map(|word| word.trim_start_matches('w').trim_end_matches('.').parse().unwrap_or_else(|_| panic!("a word nobody said: {word}"))).collect()
}

/// `impl Carrier for AppHandle`
impl Carrier for App {
    fn recording(&self) -> Option<String> {
        Some(CALL.into())
    }

    fn terminate(&self, end: &dyn Fn() -> u64) {
        let kept = self.0.keep_sound(self.0.stream.call_wants());
        self.stop_through(end);
        if !kept {
            CHANNELS.into_iter().for_each(|channel| self.0.set_live_sink(channel, None));
        }
    }

    fn terminate_and_keep(&self, end: &dyn Fn() -> u64) {
        let kept = self.0.keep_sound(self.0.stream.call_wants());
        self.stop_through(end);
        if !kept {
            self.0.change_live(|sink| Some(sink.broken()));
        }
    }

    fn wait_for_room(&self) {
        self.keep_for_room(CHANNELS.map(|channel| self.0.stream.heard_until(CALL, channel)));
    }

    fn forget_sound(&self) {
        self.0.change_live(LiveSink::unless_broken);
        if self.0.kept.lock().unwrap().take().is_some() {
            CHANNELS.into_iter().for_each(|channel| self.0.set_live_sink(channel, None));
        }
    }

    fn open(&self, generation: u64, gate: Arc<AtomicBool>, _fallback: bool) {
        let app = self.clone();
        tokio::spawn(async move {
            if let Err(error) = app.open_run(generation, gate).await {
                app.0.stream.open_failed(&app, generation, error);
            }
        });
    }

    fn announce(&self, shown: Shown, _line: Option<String>) {
        self.0.shown.lock().unwrap().push(shown);
    }

    fn refused(&self, _kind: &'static str, _source: RefusalSource) {}
    fn assist_trouble(&self, _code: &'static str) {}
    fn assist_hearing(&self) {}
    fn practice_stopped(&self, _stop: PracticeStop, _practice: Option<String>) {}

    fn start_ticking(&self) {
        let app = self.clone();
        tokio::spawn(async move {
            loop {
                tokio::time::sleep(Duration::from_secs(1)).await;
                if !app.0.stream.tick(&app, Instant::now(), false) {
                    return;
                }
            }
        });
    }
}

impl App {
    fn stop_through(&self, end: &dyn Fn() -> u64) {
        let mut live = self.0.live.lock().unwrap();
        let ended = end();
        if let Some((_, run)) = live.take_if(|(generation, _)| *generation <= ended) {
            run.stop();
        }
    }

    /// `LiveCaptions::keep_for_room`
    fn keep_for_room(&self, since: [u64; 2]) -> bool {
        let mut sound = self.0.kept.lock().unwrap();
        if sound.is_some() {
            return false;
        }
        let kept = Arc::new(Kept::new(CALL, self.0.elapsed_ms()).at_most(FOR_ROOM));
        let inputs = CHANNELS.map(|channel| {
            let app = self.clone();
            kept.feed(channel, move || app.0.stream.call_wants())
        });
        for channel in CHANNELS {
            self.0.set_live_sink(channel, Some(kept.sink_since(channel, inputs[channel.index()].clone(), since[channel.index()])));
        }
        *sound = Some(KeptSound { kept, inputs });
        true
    }

    /// The server's next answer (`RunSpec::grants`).
    async fn token(&self) -> Result<SttTokenResponse, AppError> {
        let answer = self.0.answers.lock().unwrap().pop_front().expect("the app asked once more than it should");
        tokio::time::sleep(answer.takes).await;
        if let Some(does) = answer.soniox {
            *self.0.engines.soniox.lock().unwrap() = does;
        }
        if answer.full {
            self.0.asked.lock().unwrap().push((self.0.elapsed_ms(), "nobody".into()));
            return Err(AppError::Server { status: 429, message: "No engine has room.".into(), code: Some("engines_full".into()), retry_after_secs: Some(5) });
        }
        let soniox = answer.soniox.is_some();
        let provider = if soniox { "soniox" } else { "assemblyai" };
        self.0.asked.lock().unwrap().push((self.0.elapsed_ms(), provider.into()));
        let mut grants = Vec::new();
        for channel in CHANNELS {
            let key = match self.0.engines.behind.as_ref().and_then(|behind| behind.keys.as_ref()) {
                Some(keys) => keys.for_a_stream(soniox).await,
                None => "invented".into(),
            };
            let (path, first) = if soniox {
                let config = json!({"model": "stt-rt-v6", "audio_format": "pcm_s16le", "sample_rate": 16_000, "num_channels": 1, "enable_endpoint_detection": true, "language_hints": ["ar", "en"]});
                ("transcribe-websocket".into(), config)
            } else {
                let path = format!("v3/ws?speech_model=universal-3-6-pro&encoding=pcm_s16le&sample_rate=16000&inactivity_timeout=30&token={key}");
                (path, json!({"type": "UpdateConfiguration", "language_codes": ["ar"]}))
            };
            grants.push(Grant {
                channel: channel.grant_name().into(),
                transport: "websocket".into(),
                protocol: Some(if soniox { "soniox_rt_header" } else { "assemblyai_v3" }.into()),
                ws_url: Some(format!("ws://{}/{path}", self.0.engines.address)),
                max_session_seconds: Some(3_600),
                init_messages: vec![first],
                api_key: soniox.then_some(key),
                ..Grant::default()
            });
        }
        Ok(SttTokenResponse {
            provider: Some(provider.into()),
            mode: "cloud".into(),
            expires_at: None,
            keyterms: Vec::new(),
            grants,
            grant_id: None,
            other_engine: Some(true),
            falls_back: soniox,
            keeps_sound: answer.keeps_sound,
        })
    }

    /// `shared::open_run`, `LiveCaptions::start_shared` and `RunSpec::open_first`
    async fn open_run(&self, generation: u64, gate: Arc<AtomicBool>) -> Result<(), AppError> {
        let app = &self.0;
        let base_ms = app.elapsed_ms();
        let from_the_ask = !app.stream.resumes() && self.keep_for_room([0; 2]);
        let mut sound = app.kept.lock().unwrap().clone();
        let asked_at = Instant::now();
        let token = self.token().await;
        let needed = match &token {
            Ok(token) => token.keeps_sound,
            Err(error) => waits_with_its_sound(error) && app.stream.is_current(generation),
        };
        if from_the_ask && !needed {
            (sound, *app.kept.lock().unwrap()) = (None, None);
            CHANNELS.into_iter().for_each(|channel| app.set_live_sink(channel, None));
        }
        let token = token?;
        let until = Instant::now() + Duration::from_millis(3_500);
        while sound.is_some() && app.sockets.load(Ordering::SeqCst) > 0 && Instant::now() < until {
            tokio::time::sleep(Duration::from_millis(20)).await;
        }
        let run = {
            let mut live = app.live.lock().unwrap();
            if !app.stream.is_current(generation) {
                return Err(AppError::msg(STALE_RUN));
            }
            app.stream.other_engine(token.other_engine);
            app.stream.falls_back(generation, token.falls_back);
            let chain = Chain::new();
            let written = self.clone();
            chain.seams.keep_with(Arc::new(move |channel, words| written.0.written.lock().unwrap().push((channel, words.text, "a cut line".into()))));
            let run = self.spawn_run(generation, gate.clone(), token, chain.clone(), base_ms, sound.as_ref(), asked_at);
            *live = Some((generation, run.clone()));
            run
        };
        let mut relays = Vec::new();
        for socket in &run.sockets {
            let (channel, timeline) = (socket.channel, socket.timeline.clone());
            let (input, relay) = handover::relay(socket.take_input().unwrap(), timeline.clone());
            relays.push((channel, relay));
            if let Some(sound) = &sound {
                sound.kept.hand(channel, input);
                sound.kept.timed_by(channel, timeline);
                app.set_live_sink(channel, Some(sound.kept.sink(channel, sound.inputs[channel.index()].clone())));
            } else {
                let since = app.stream.resumes().then(|| app.stream.heard_until(CALL, channel));
                let begins: Arc<dyn Fn(u64, u64) + Send + Sync> = Arc::new(move |ms, behind| timeline.begins_at(ms, behind));
                app.set_live_sink(channel, Some(LiveSink { to: input, begins: Some(begins), since, listens: Some(gate.clone()) }));
            }
        }
        run.chain.set_relays(relays);
        Ok(())
    }

    /// `RunSpec::spawn_run`
    #[allow(clippy::too_many_arguments)]
    fn spawn_run(&self, generation: u64, gate: Arc<AtomicBool>, token: SttTokenResponse, chain: Arc<Chain>, base_ms: u64, sound: Option<&KeptSound>, asked_at: Instant) -> Arc<Run> {
        let mut options = SessionOptions::for_use_case("live_captions").with_audio_gate(gate);
        if self.0.stream.resumes() {
            options = options.resumed();
        }
        if sound.is_some() {
            options = options.with_pre_begin(KEPT_MAX);
        }
        let (mut sockets, mut ends) = (Vec::new(), Vec::new());
        for (channel, grant) in CHANNELS.into_iter().zip(token.grants) {
            let (socket, pcm, stop) = Socket::new(channel, grant.max_session_seconds, Timeline::new(base_ms, Instant::now()));
            sockets.push(socket);
            ends.push((grant, pcm, stop));
        }
        let run = Run::first(chain, sockets, token.provider.unwrap(), asked_at);
        for (index, (grant, pcm, stop)) in ends.into_iter().enumerate() {
            let options = options.clone().with_clock(run.sockets[index].clock.clone());
            self.0.sockets.fetch_add(1, Ordering::SeqCst);
            tokio::spawn(self.clone().socket(generation, run.clone(), index, grant, (pcm, stop), options, sound.map(|sound| sound.kept.clone()), token.falls_back));
        }
        run
    }

    #[allow(clippy::too_many_arguments)]
    async fn socket(self, generation: u64, run: Arc<Run>, index: usize, grant: Grant, (pcm, stop): (UnboundedReceiver<Vec<u8>>, watch::Receiver<bool>), options: SessionOptions, kept: Option<Arc<Kept>>, falls_back: bool) {
        let (channel, serial) = (run.sockets[index].channel, run.serial);
        let hear = {
            let (app, run, started) = (self.clone(), run.clone(), AtomicBool::new(false));
            move |event: SttEvent| {
                let socket = &run.sockets[index];
                if matches!(event, SttEvent::Started) && !started.swap(true, Ordering::SeqCst) {
                    match run.socket_started() {
                        StartNews::All => app.0.stream.started(&app, generation),
                        StartNews::Some => app.0.stream.started_some(&app, generation),
                        StartNews::Quiet => {}
                    }
                }
                if matches!(event, SttEvent::Error(_)) || matches!(event, SttEvent::Partial { .. }) && socket.moved_on() {
                    return;
                }
                let caption = caption_event(channel, socket.timeline.get(), &event);
                if let Some(CaptionEvent::Final { text, end_ms, .. }) = &caption
                    && !text.is_empty()
                {
                    app.0.stream.heard(CALL, channel, *end_ms);
                }
                let said = caption.as_ref().and_then(Said::of);
                run.chain.seams.hear(channel, serial, said, Instant::now(), |treat| {
                    if let Some(Said::Final(words)) = caption.as_ref().and_then(|caption| treat.kept(caption)) {
                        app.0.written.lock().unwrap().push((channel, words.text, run.provider.clone()));
                    }
                });
                if let Some(kept) = &kept {
                    match &event {
                        SttEvent::Final { end_ms: Some(end), .. } => kept.finished(channel, socket.timeline.get().0 + end),
                        SttEvent::Final { .. } => kept.finished_before_the_pause(channel),
                        _ => {}
                    }
                }
            }
        };
        let mut usage = SessionUsage::default();
        let ended = run_session_into(grant, pcm, stop, hear, options, &mut usage).await;
        let is_the_streams = run.socket_ended();
        run.chain.seams.ended(channel, serial);
        self.0.sockets.fetch_sub(1, Ordering::SeqCst);
        if is_the_streams {
            self.0.stream.falls_back(generation, falls_back);
            self.0.stream.session_ended(&self, generation, Some(&run.provider), ended);
        }
    }
}

// ---- the calls -------------------------------------------------------------------------------------------------------

/// What is said in each call and what the server answers. Its name is its test's.
const CALLS: [(&str, Talk, &[Answer]); 11] = [
    ("soniox_hears_a_whole_call", SHORT, &[first_soniox(Does::Hears)]),
    ("full_before_the_start_by_our_own_count", SHORT, &[at_once_today_s(SOON)]),
    ("no_answer_for_four_seconds_before_the_start", SHORT, &[at_once_today_s(Duration::from_secs(4))]),
    ("no_answer_for_four_seconds_and_then_nobody_can_take_it", SHORT, &[NOBODY, TODAY_S]),
    ("full_before_the_start_by_soniox_s_own_word", SHORT, &[first_soniox(Does::Refuses(429)), TODAY_S]),
    ("no_money_left_before_the_start", SHORT, &[first_soniox(Does::Refuses(402)), TODAY_S]),
    ("gone_in_the_middle_of_a_sentence", SHORT, &[first_soniox(Does::IsGone(9_500, None)), TODAY_S]),
    ("gone_between_two_sentences", SHORT, &[first_soniox(Does::IsGone(11_900, None)), TODAY_S]),
    ("no_money_left_in_the_middle", SHORT, &[first_soniox(Does::IsGone(9_500, Some(402))), TODAY_S]),
    ("gone_in_the_middle_and_full_when_it_is_asked_again", SHORT, &[first_soniox(Does::IsGone(9_500, None)), first_soniox(Does::Refuses(429)), TODAY_S]),
    ("gone_while_somebody_talks_without_a_pause", LONG, &[first_soniox(Does::IsGone(15_500, None)), TODAY_S]),
];

/// The call `name` of [`CALLS`], when it is over. A call takes the time that it really takes, so all that this run is asked
/// for by name begin together, however few tests this machine runs at once.
fn call(name: &str) -> App {
    type Running = HashMap<&'static str, JoinHandle<App>>;
    static RUNTIME: LazyLock<Runtime> = LazyLock::new(|| Runtime::new().unwrap());
    static RUNNING: LazyLock<Mutex<Running>> = LazyLock::new(|| {
        let asked_for = std::env::args().skip(1).find(|word| !word.starts_with('-')).unwrap_or_default();
        Mutex::new(CALLS.iter().filter(|(name, ..)| name.contains(&asked_for)).map(|(name, says, answers)| (*name, RUNTIME.spawn(talk(*says, None, answers)))).collect())
    });
    let begun = RUNNING.lock().unwrap().remove(name);
    let (_, says, answers) = CALLS.iter().find(|call| call.0 == name).expect("a call of the table");
    RUNTIME.block_on(begun.unwrap_or_else(|| RUNTIME.spawn(talk(*says, None, answers)))).expect("the call came to its end")
}

/// Gives the app when every word is written, or 40 seconds after the last one.
async fn talk(talk: Talk, behind: Option<Behind>, answers: &[Answer]) -> App {
    let all_written = |app: &App| CHANNELS.iter().all(|channel| app.0.written(*channel).len() >= talk.all(*channel).len());
    a_call(Says::Numbers(talk), behind, answers, Duration::from_secs(40), all_written).await
}

/// Silence follows the last word until `over`, or for as long as `silence`.
async fn a_call(says: Says, behind: Option<Behind>, answers: &[Answer], silence: Duration, over: impl Fn(&App) -> bool) -> App {
    let _ = rustls::crypto::ring::default_provider().install_default();
    let engines = Engines::start(behind).await;
    let folder = tempfile::tempdir().unwrap();
    let link = RecorderLink::default();
    let (device, packets) = blocking::channel::<AudioChunk>();
    let recorder = Recorder::create(folder.path(), false).unwrap();
    let writes = {
        let link = link.clone();
        std::thread::spawn(move || recorder_loop(recorder, packets, &link).map(|recording| recording.duration_ms))
    };
    let began = Instant::now();
    *engines.began.lock().unwrap() = began;
    let app = App(Arc::new(Inner {
        stream: SharedStream::default(),
        link,
        engines,
        answers: Mutex::new(answers.iter().copied().collect()),
        began,
        kept: Mutex::default(),
        live: Mutex::default(),
        sockets: AtomicUsize::new(0),
        written: Mutex::default(),
        asked: Mutex::default(),
        shown: Mutex::default(),
    }));
    app.0.stream.want(&app, Feature::Captions);
    let mut ms = 0;
    let all = says.ms();
    while ms < all || ms < all + silence.as_millis() as u64 && !over(&app) {
        for channel in CHANNELS {
            device.send(AudioChunk { channel, samples: says.sound(channel, ms), ts_ns: Some(1_000_000_000 + ms * 1_000_000), discontinuity: false }).unwrap();
        }
        ms += 20;
        tokio::time::sleep_until((began + Duration::from_millis(ms)).into()).await;
    }
    app.0.stream.end(&app);
    drop(device);
    let recorded = tokio::task::spawn_blocking(move || writes.join().unwrap().unwrap()).await.unwrap();
    assert!(recorded.abs_diff(ms) <= 20, "the recording has every moment of the call: {recorded} of {ms} ms");
    app
}

/// Every word of both sides once and in its order, and these engines were asked for.
fn no_word_is_lost(app: &App, engines: &[&str]) {
    no_word_of(SHORT, app, engines);
}

fn no_word_of(talk: Talk, app: &App, engines: &[&str]) {
    let asked = app.0.asked.lock().unwrap().clone();
    println!("asked: {asked:?}");
    for channel in CHANNELS {
        let lines: Vec<_> = app.0.written.lock().unwrap().iter().filter(|(side, ..)| *side == channel).map(|(_, text, by)| format!("{by}: {text}")).collect();
        println!("{channel:?}: {lines:#?}");
        assert_eq!(app.0.written(channel), talk.all(channel), "{channel:?}");
    }
    assert_eq!(asked.iter().map(|(_, engine)| engine.as_str()).collect::<Vec<_>>(), engines);
    assert!(!app.0.shown.lock().unwrap().contains(&Shown::Unavailable), "it never said that captions are not available");
}

/// Both engines wrote a part of it: the change was in the middle.
fn both_wrote(app: &App) {
    let written = app.0.written.lock().unwrap();
    for engine in ["soniox", "assemblyai"] {
        assert!(written.iter().any(|(.., by)| by == engine), "{engine} wrote nothing");
    }
}

#[test]
fn soniox_hears_a_whole_call() {
    no_word_is_lost(&call("soniox_hears_a_whole_call"), &["soniox"]);
}

#[test]
fn full_before_the_start_by_our_own_count() {
    no_word_is_lost(&call("full_before_the_start_by_our_own_count"), &["assemblyai"]);
}

#[test]
fn no_answer_for_four_seconds_before_the_start() {
    no_word_is_lost(&call("no_answer_for_four_seconds_before_the_start"), &["assemblyai"]);
}

#[test]
fn no_answer_for_four_seconds_and_then_nobody_can_take_it() {
    no_word_is_lost(&call("no_answer_for_four_seconds_and_then_nobody_can_take_it"), &["nobody", "assemblyai"]);
}

#[test]
fn full_before_the_start_by_soniox_s_own_word() {
    no_word_is_lost(&call("full_before_the_start_by_soniox_s_own_word"), &["soniox", "assemblyai"]);
}

#[test]
fn no_money_left_before_the_start() {
    no_word_is_lost(&call("no_money_left_before_the_start"), &["soniox", "assemblyai"]);
}

#[test]
fn gone_in_the_middle_of_a_sentence() {
    let app = call("gone_in_the_middle_of_a_sentence");
    no_word_is_lost(&app, &["soniox", "assemblyai"]);
    both_wrote(&app);
}

#[test]
fn gone_between_two_sentences() {
    let app = call("gone_between_two_sentences");
    no_word_is_lost(&app, &["soniox", "assemblyai"]);
    both_wrote(&app);
}

#[test]
fn no_money_left_in_the_middle() {
    let app = call("no_money_left_in_the_middle");
    no_word_is_lost(&app, &["soniox", "assemblyai"]);
    both_wrote(&app);
}

#[test]
fn gone_in_the_middle_and_full_when_it_is_asked_again() {
    let app = call("gone_in_the_middle_and_full_when_it_is_asked_again");
    no_word_is_lost(&app, &["soniox", "soniox", "assemblyai"]);
    both_wrote(&app);
}

#[test]
fn gone_while_somebody_talks_without_a_pause() {
    let app = call("gone_while_somebody_talks_without_a_pause");
    no_word_of(LONG, &app, &["soniox", "assemblyai"]);
}

// ---- the real companies ----------------------------------------------------------------------------------------------

/// The line to a company, with pretended companies behind it: it changes nothing until it breaks.
#[tokio::test(flavor = "multi_thread")]
async fn a_line_that_breaks_between_the_app_and_the_companies() {
    let companies = Engines::start(None).await;
    let there = format!("ws://{}", companies.address);
    let app = talk(SHORT, Some(Behind { soniox: there.clone(), assemblyai: there, keys: None }), &[first_soniox(Does::IsGone(9_500, None)), TODAY_S]).await;
    no_word_is_lost(&app, &["soniox", "assemblyai"]);
    both_wrote(&app);
}

/// Invented, and without a number: each engine writes numbers in its own way.
const THEY_SAY: [&str; 2] = [
    "صباح الخير. أريد أن أشتري سيارة جديدة لعائلتي قبل بداية الصيف. زرت المعرض القريب من البيت ولم يعجبني اللون الأزرق. البائع كان لطيفا وشرح لنا كل شيء عن المحرك والمقاعد. بعد ذلك ذهبنا إلى المطعم وأكلنا السمك مع الأرز. الطقس كان جميلا والبحر هادئا والأطفال لعبوا على الرمل حتى المساء. سوف نرجع يوم الجمعة لنرى السيارة البيضاء.",
    "مساء النور. المكتبة الكبيرة تفتح أبوابها في الصباح وتغلق بعد صلاة العشاء. أختي تدرس الطب وتقرأ هناك كل يوم. المدير طلب منا أن نرتب الكتب القديمة ونكتب أسماءها في الدفتر. وجدنا كتابا نادرا عن تاريخ السفن والتجارة. الشاي كان ساخنا والغرفة باردة لأن النافذة بقيت مفتوحة. غدا نسافر بالقطار إلى الجبل ونزور جدتي في القرية الصغيرة.",
];

/// What a side's words became: words of the text that nobody wrote, how many of them in one place, and words too many.
#[derive(Debug, Default, PartialEq)]
struct Compared {
    lost: usize,
    in_one_place: usize,
    too_many: usize,
}

fn compared(said: &str, heard: &str) -> Compared {
    let words = |text: &str| -> Vec<String> {
        let letter = |c: char| match c {
            'أ' | 'إ' | 'آ' => 'ا',
            'ة' => 'ه',
            'ى' => 'ي',
            c => c,
        };
        text.split_whitespace().map(|word| word.chars().filter(|c| c.is_alphabetic() && *c != '\u{640}').map(letter).collect::<String>()).filter(|word| !word.is_empty()).collect()
    };
    let (said, heard) = (words(said), words(heard));
    let mut same = vec![vec![0_usize; heard.len() + 1]; said.len() + 1];
    for a in (0..said.len()).rev() {
        for b in (0..heard.len()).rev() {
            same[a][b] = if said[a] == heard[b] { same[a + 1][b + 1] + 1 } else { same[a + 1][b].max(same[a][b + 1]) };
        }
    }
    // Between two words that both have: another word is a mistake of the engine, a missing one is lost.
    let (mut at, mut here, mut found) = ((0, 0), (0_usize, 0_usize), Compared::default());
    loop {
        let (a, b) = at;
        let end = a == said.len() && b == heard.len();
        if end || a < said.len() && b < heard.len() && said[a] == heard[b] {
            let lost = here.0.saturating_sub(here.1);
            found.lost += lost;
            found.in_one_place = found.in_one_place.max(lost);
            found.too_many += here.1.saturating_sub(here.0);
            here = (0, 0);
            if end {
                return found;
            }
            at = (a + 1, b + 1);
        } else if b == heard.len() || a < said.len() && same[a + 1][b] >= same[a][b + 1] {
            (at.0, here.0) = (a + 1, here.0 + 1);
        } else {
            (at.1, here.1) = (b + 1, here.1 + 1);
        }
    }
}

#[test]
fn a_lost_word_is_told_from_a_wrong_one() {
    let of = |heard: &str| compared("one two three four five six", heard);
    assert_eq!(of("one two three four five six"), Compared::default());
    assert_eq!(of("one two tree four five six"), Compared::default());
    assert_eq!(of("one two five six"), Compared { lost: 2, in_one_place: 2, too_many: 0 });
    assert_eq!(of("two three five six"), Compared { lost: 2, in_one_place: 1, too_many: 0 });
    assert_eq!(of("one two three two three four five six"), Compared { lost: 0, in_one_place: 0, too_many: 2 });
    assert_eq!(of(""), Compared { lost: 6, in_one_place: 6, too_many: 0 });
}

/// The computer's voice, into a file.
fn spoken(text: &str) -> Arc<Vec<f32>> {
    let folder = tempfile::tempdir().unwrap();
    let file = folder.path().join("said.wav");
    let done = std::process::Command::new("say").args(["-v", "Majed", "--data-format=LEI16@16000", "-o"]).arg(&file).arg(text).status().expect("a Mac");
    assert!(done.success(), "the voice Majed is there");
    Arc::new(hound::WavReader::open(file).unwrap().samples::<i16>().map(|sample| f32::from(sample.unwrap()) / 32_768.0).collect())
}

#[tokio::test(flavor = "multi_thread")]
#[ignore = "the real Soniox and AssemblyAI: run by hand with its environment (see the file's first lines)"]
async fn the_real_companies_lose_no_word_when_soniox_is_full_or_gone() {
    common::init_tls();
    let voices = Says::Voices(THEY_SAY.map(spoken));
    let mut worst = 1;
    let calls: [(&str, Vec<Answer>, &[&str]); 4] = [
        ("Soniox alone", vec![first_soniox(Does::Hears)], &["soniox"]),
        ("today's engine alone", vec![at_once_today_s(SOON)], &["assemblyai"]),
        ("Soniox full before the start", vec![first_soniox(Does::Refuses(429)), TODAY_S], &["soniox", "assemblyai"]),
        ("Soniox gone after 15 seconds", vec![first_soniox(Does::IsGone(15_000, None)), TODAY_S], &["soniox", "assemblyai"]),
    ];
    for (name, answers, engines) in calls {
        let behind = Behind { soniox: "wss://stt-rt.soniox.com".into(), assemblyai: "wss://streaming.assemblyai.com".into(), keys: Some(Keys::given()) };
        let app = a_call(voices.clone(), Some(behind), &answers, Duration::from_secs(20), |_| false).await;
        assert_eq!(app.0.asked.lock().unwrap().iter().map(|(_, engine)| engine.as_str()).collect::<Vec<_>>(), engines, "{name}");
        for channel in CHANNELS {
            let written = app.0.written.lock().unwrap();
            let lines: Vec<_> = written.iter().filter(|(side, ..)| *side == channel).collect();
            let heard = lines.iter().map(|(_, text, _)| text.as_str()).collect::<Vec<_>>().join(" ");
            let found = compared(THEY_SAY[channel.index()], &heard);
            println!("{name}, {channel:?}: {found:?}, lines {:?}", lines.iter().map(|(.., by)| by.as_str()).collect::<Vec<_>>());
            // What an engine leaves out by itself, with nobody's help, is the measure for the two changes.
            if engines.len() == 1 {
                worst = worst.max(found.in_one_place);
            } else {
                assert!(found.in_one_place <= worst, "{name}, {channel:?}: {} words are gone in one place", found.in_one_place);
                assert!(found.too_many <= 2, "{name}, {channel:?}: said twice");
            }
        }
        if name.contains("gone") {
            both_wrote(&app);
        }
    }
}
