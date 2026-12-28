//! A call whose captions begin at Soniox and lose it: full before the start, out of money, or gone in the middle. Both sides
//! say numbered words, and each engine writes down only the words it really heard. Every word has to be in the captions
//! once, in its order, whichever engine wrote it.
//!
//! The app's own: the recorder, the stream and its plan (`stt::shared`, `stt::one_stream`), the sound kept for the next
//! engine (`stt::kept`, `audio::live_feed`), the sockets, the seams and the times. STAND-IN, because the app has no code for
//! it without its window: what `AppHandle` does with the plan's steps, marked with the function it follows.

mod common;

use std::collections::VecDeque;
use std::sync::atomic::{AtomicBool, AtomicUsize, Ordering};
use std::sync::{Arc, Mutex, mpsc as blocking};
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
use desktop_lib::stt::shared::{Carrier, PracticeStop, STALE_RUN, SharedStream};
use desktop_lib::stt::stream::{SessionOptions, SessionUsage, run_session_into};
use desktop_lib::stt::{RefusalSource, caption_event};
use futures_util::{SinkExt, StreamExt};
use serde_json::json;
use tokio::net::{TcpListener, TcpStream};
use tokio::sync::mpsc::{UnboundedReceiver, UnboundedSender};
use tokio::sync::watch;
use tokio_tungstenite::tungstenite::Message;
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
}

impl Engines {
    async fn start() -> Arc<Self> {
        let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let engines = Arc::new(Self { address: listener.local_addr().unwrap().to_string(), soniox: Mutex::new(Does::Hears), began: Mutex::new(Instant::now()) });
        let here = engines.clone();
        tokio::spawn(async move {
            while let Ok((stream, _)) = listener.accept().await {
                tokio::spawn(here.clone().listen(stream));
            }
        });
        engines
    }

    async fn listen(self: Arc<Self>, stream: TcpStream) {
        let mut soniox = false;
        #[allow(clippy::result_large_err)]
        let path = |request: &Request, response: Response| {
            soniox = request.uri().path() == "/transcribe-websocket";
            Ok(response)
        };
        let Ok(ws) = tokio_tungstenite::accept_hdr_async(stream, path).await else { return };
        let (mut to, mut from) = ws.split();
        let does = *self.soniox.lock().unwrap();
        let mut ear = Ear::default();
        let error = |code: i64| Message::text(json!({"tokens": [], "error_code": code, "error_message": "invented"}).to_string());
        if !soniox {
            let _ = to.send(Message::text(r#"{"type":"Begin","id":"invented","expires_at":1790000000}"#)).await;
        }
        let gone = match does {
            Does::IsGone(ms, _) if soniox => *self.began.lock().unwrap() + Duration::from_millis(ms),
            _ => Instant::now() + Duration::from_secs(3_600),
        };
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
}

/// Two words are said meanwhile.
const SOON: Duration = Duration::from_millis(900);

fn first_soniox(does: Does) -> Answer {
    Answer { soniox: Some(does), keeps_sound: true, takes: SOON }
}

/// Today's engine in Soniox's place, in the server's first answer.
fn at_once_today_s(takes: Duration) -> Answer {
    Answer { soniox: None, keeps_sound: true, takes }
}

/// Today's engine for a call that asks again.
const TODAY_S: Answer = Answer { soniox: None, keeps_sound: false, takes: SOON };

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
    talk: Talk,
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
    async fn token(&self) -> SttTokenResponse {
        let answer = self.0.answers.lock().unwrap().pop_front().expect("the app asked once more than it should");
        tokio::time::sleep(answer.takes).await;
        if let Some(does) = answer.soniox {
            *self.0.engines.soniox.lock().unwrap() = does;
        }
        let soniox = answer.soniox.is_some();
        let provider = if soniox { "soniox" } else { "assemblyai" };
        self.0.asked.lock().unwrap().push((self.0.elapsed_ms(), provider.into()));
        let grant = |channel: Channel| Grant {
            channel: channel.grant_name().into(),
            transport: "websocket".into(),
            protocol: Some(if soniox { "soniox_rt_header" } else { "assemblyai_v3" }.into()),
            ws_url: Some(format!("ws://{}/{}", self.0.engines.address, if soniox { "transcribe-websocket" } else { "v3/ws?token=invented" })),
            max_session_seconds: Some(3_600),
            init_messages: if soniox { vec![json!({"model": "stt-rt-v6", "audio_format": "pcm_s16le", "sample_rate": 16_000, "num_channels": 1})] } else { Vec::new() },
            api_key: soniox.then(|| "invented".into()),
            ..Grant::default()
        };
        SttTokenResponse {
            provider: Some(provider.into()),
            mode: "cloud".into(),
            expires_at: None,
            keyterms: Vec::new(),
            grants: CHANNELS.map(grant).to_vec(),
            grant_id: None,
            other_engine: Some(true),
            falls_back: soniox,
            keeps_sound: answer.keeps_sound,
        }
    }

    /// `shared::open_run`, `LiveCaptions::start_shared` and `RunSpec::open_first`
    async fn open_run(&self, generation: u64, gate: Arc<AtomicBool>) -> Result<(), AppError> {
        let app = &self.0;
        let base_ms = app.elapsed_ms();
        let from_the_ask = !app.stream.resumes() && self.keep_for_room([0; 2]);
        let mut sound = app.kept.lock().unwrap().clone();
        let asked_at = Instant::now();
        let token = self.token().await;
        if from_the_ask && !token.keeps_sound {
            (sound, *app.kept.lock().unwrap()) = (None, None);
            CHANNELS.into_iter().for_each(|channel| app.set_live_sink(channel, None));
        }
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

/// A call with these answers of the server. Gives the app when every word is written, or 40 seconds after the last one.
async fn call(answers: &[Answer]) -> App {
    talk(SHORT, answers).await
}

async fn talk(talk: Talk, answers: &[Answer]) -> App {
    let _ = rustls::crypto::ring::default_provider().install_default();
    let engines = Engines::start().await;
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
        talk,
        shown: Mutex::default(),
    }));
    app.0.stream.want(&app, Feature::Captions);
    let mut ms = 0;
    let all = talk.sentences * talk.sentence_ms();
    // Silence follows the last word until the captions are with the call again.
    while ms < all + 40_000 && (ms < all || CHANNELS.iter().any(|channel| app.0.written(*channel).len() < talk.all(*channel).len())) {
        for channel in CHANNELS {
            let samples = vec![loudness(talk.word(channel, ms)); TARGET_RATE as usize / 50];
            device.send(AudioChunk { channel, samples, ts_ns: Some(1_000_000_000 + ms * 1_000_000), discontinuity: false }).unwrap();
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
    let asked = app.0.asked.lock().unwrap().clone();
    println!("asked: {asked:?}");
    for channel in CHANNELS {
        let lines: Vec<_> = app.0.written.lock().unwrap().iter().filter(|(side, ..)| *side == channel).map(|(_, text, by)| format!("{by}: {text}")).collect();
        println!("{channel:?}: {lines:#?}");
        assert_eq!(app.0.written(channel), app.0.talk.all(channel), "{channel:?}");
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

#[tokio::test(flavor = "multi_thread")]
async fn soniox_hears_a_whole_call() {
    no_word_is_lost(&call(&[first_soniox(Does::Hears)]).await, &["soniox"]);
}

#[tokio::test(flavor = "multi_thread")]
async fn full_before_the_start_by_our_own_count() {
    no_word_is_lost(&call(&[at_once_today_s(SOON)]).await, &["assemblyai"]);
}

#[tokio::test(flavor = "multi_thread")]
async fn no_answer_for_four_seconds_before_the_start() {
    no_word_is_lost(&call(&[at_once_today_s(Duration::from_secs(4))]).await, &["assemblyai"]);
}

#[tokio::test(flavor = "multi_thread")]
async fn full_before_the_start_by_soniox_s_own_word() {
    no_word_is_lost(&call(&[first_soniox(Does::Refuses(429)), TODAY_S]).await, &["soniox", "assemblyai"]);
}

#[tokio::test(flavor = "multi_thread")]
async fn no_money_left_before_the_start() {
    no_word_is_lost(&call(&[first_soniox(Does::Refuses(402)), TODAY_S]).await, &["soniox", "assemblyai"]);
}

#[tokio::test(flavor = "multi_thread")]
async fn gone_in_the_middle_of_a_sentence() {
    let app = call(&[first_soniox(Does::IsGone(9_500, None)), TODAY_S]).await;
    no_word_is_lost(&app, &["soniox", "assemblyai"]);
    both_wrote(&app);
}

#[tokio::test(flavor = "multi_thread")]
async fn gone_between_two_sentences() {
    let app = call(&[first_soniox(Does::IsGone(11_900, None)), TODAY_S]).await;
    no_word_is_lost(&app, &["soniox", "assemblyai"]);
    both_wrote(&app);
}

#[tokio::test(flavor = "multi_thread")]
async fn no_money_left_in_the_middle() {
    let app = call(&[first_soniox(Does::IsGone(9_500, Some(402))), TODAY_S]).await;
    no_word_is_lost(&app, &["soniox", "assemblyai"]);
    both_wrote(&app);
}

#[tokio::test(flavor = "multi_thread")]
async fn gone_in_the_middle_and_full_when_it_is_asked_again() {
    let app = call(&[first_soniox(Does::IsGone(9_500, None)), first_soniox(Does::Refuses(429)), TODAY_S]).await;
    no_word_is_lost(&app, &["soniox", "soniox", "assemblyai"]);
    both_wrote(&app);
}

#[tokio::test(flavor = "multi_thread")]
async fn gone_while_somebody_talks_without_a_pause() {
    let app = talk(LONG, &[first_soniox(Does::IsGone(15_500, None)), TODAY_S]).await;
    no_word_is_lost(&app, &["soniox", "assemblyai"]);
}
