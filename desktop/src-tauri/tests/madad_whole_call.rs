//! A whole call without a window: two sides of sound in, the messages of the call window out. The server, the relay and
//! the pretend companies run beside it on 127.0.0.1; `node tools/madad-whole-call/cli.mjs run` starts them, says where
//! they are in the file `MADAD_WHOLE_CALL`, and checks what is written here. Without that file there is nothing to do.
//!
//! What is the app's own: the recorder, the speech streams, the captions' hand-over and echo filter, the ears, the desk with
//! the record of the call, and everything between a call and the relay: its ticket, its connection, its sound, its messages
//! and jobs, and the way back. What only stands in here, because the app has no code for it without a window, is marked
//! STAND-IN.

mod common;

use std::io::Write as _;
use std::path::PathBuf;
use std::sync::atomic::{AtomicU64, Ordering};
use std::sync::{Arc, Mutex, OnceLock, mpsc as blocking};
use std::time::{Duration, Instant};

use desktop_lib::assist::client::RelayGrant;
use desktop_lib::audio::recorder::{CheckSink, Recorder};
use desktop_lib::audio::types::{AudioChunk, Channel, TARGET_RATE};
use desktop_lib::audio::{RecorderLink, recorder_loop};
use desktop_lib::hearing::app::ticket;
use desktop_lib::hearing::sender::NoTicket;
use desktop_lib::madad::call::{Calls, Here};
use desktop_lib::madad::desk::{self, Desk};
use desktop_lib::madad::door::{Order, Reader, Told};
use desktop_lib::madad::recorded::{Recorded, Time};
use desktop_lib::net::api::ApiClient;
use desktop_lib::net::models::{Grant, OpenSessionRequest, UsageReport};
use desktop_lib::stt::caption_event;
use desktop_lib::stt::captions::{CaptionBuffer, CaptionEvent, FinalTurn, Heard};
use desktop_lib::stt::echo::PartialShow;
use desktop_lib::stt::heard::{Became, Ears, Recording};
use desktop_lib::stt::protocol::{SttEvent, keep_words};
use desktop_lib::stt::seam::{Said, Seams, Words};
use desktop_lib::stt::stream::{SessionOptions, SessionUsage, run_session_into};
use futures_util::future::BoxFuture;
use madad_record::input::Name;
use madad_record::output::Message;
use madad_record::record::Captions as HowCaptionsAre;
use serde::Deserialize;
use serde_json::{Value, json};
use tokio::sync::mpsc::{self, UnboundedReceiver, UnboundedSender};
use tokio::sync::{Notify, oneshot, watch};

/// One packet of a sound device.
const PACKET_MS: u64 = 20;
const SAMPLES: usize = (TARGET_RATE as u64 * PACKET_MS / 1000) as usize;
/// Later than this for a packet, and the whole program stood still.
const ASLEEP: Duration = Duration::from_secs(5);
const CHANNELS: [Channel; 2] = [Channel::Mic, Channel::System];

/// Where everything is, written by tools/madad-whole-call/machine.mjs.
#[derive(Deserialize)]
struct Plan {
    server: String,
    relay: String,
    companies: String,
    token: String,
    project: String,
    name: String,
    title: String,
    sides: Both<Person>,
    names: Vec<Name>,
    tapes: Both<PathBuf>,
    recording: PathBuf,
    messages: PathBuf,
    /// Written when the first sample is said, so that a fault can come at its place in the call.
    began: PathBuf,
    report: PathBuf,
    /// What our user does in the middle of the call.
    mutes: Vec<Mute>,
}

/// Our user is muted between two moments of the recording.
#[derive(Deserialize)]
struct Mute {
    from_ms: u64,
    until_ms: u64,
}

#[derive(Deserialize)]
struct Both<T> {
    me: T,
    them: T,
}

#[derive(Deserialize)]
struct Person {
    speaks: String,
    reads: String,
}

#[tokio::test(flavor = "multi_thread")]
async fn a_whole_call() {
    let Ok(plan) = std::env::var("MADAD_WHOLE_CALL") else {
        println!("nothing to play: node tools/madad-whole-call/cli.mjs run");
        return;
    };
    common::init_tls();
    let plan: Plan = serde_json::from_str(&std::fs::read_to_string(plan).unwrap()).unwrap();

    // ---- what the app asks the server for
    let api = ApiClient::new(&plan.server, &[], Some(plan.token.clone())).unwrap();
    let started_at = chrono::Utc::now().to_rfc3339();
    let recording: Arc<str> = uuid::Uuid::new_v4().to_string().into();
    let request = OpenSessionRequest {
        client_ref: recording.to_string(),
        source_app: "other".into(),
        recording_mode: None,
        client_id: Some(plan.project.clone()),
        title: Some(plan.title.clone()),
        started_at,
        language: None,
    };
    let session = api.open_session(&request).await.unwrap().session.id;
    let side = |speaks: &Person, reads: &Person| json!({"language": speaks.speaks, "into": reads.reads});
    let streams = plan
        .ask(
            &format!("calls/{session}/ear1"),
            json!({"sides": {"me": side(&plan.sides.me, &plan.sides.them), "client": side(&plan.sides.them, &plan.sides.me)},
                "file_id": plan.project, "sample_rate": TARGET_RATE, "reports_all": true}),
        )
        .await;

    // ---- the record of the call, and its way to the relay
    let app = Arc::new(TheApp { recording: recording.clone(), reads: plan.sides.me.reads.clone(), speaks: plan.sides.them.speaks.clone(), began: OnceLock::new(), stood_ms: AtomicU64::new(0), over: OnceLock::new() });
    let link = RecorderLink::default();
    let here = Arc::new(TheCall { app: app.clone(), api: api.clone(), session: session.clone(), relay: plan.relay.clone(), link: link.clone(), linked: Notify::new() });
    let calls = Calls::new(here.clone(), tokio::runtime::Handle::current());
    let looks = app.clone();
    let desk = Desk::new(calls.links(), Box::new(move || Some(looks.recorded())), || chrono::Local::now().to_rfc3339());
    let clock = app.clone();
    let door = desk::start(desk, move || clock.time()).unwrap();
    calls.joined(door.clone());
    let (window, closed) = Window::new(&plan);
    door.put(Order::Follow { label: "window".into(), from: None, lines: None, reader: Box::new(window) });

    // ---- ear 1, wired as `RunSpec::spawn_run` does it for the app's windows
    keep_words(true);
    let ears = Arc::new(Ears::default());
    let mut told = ears.listen();
    let to_desk = door.clone();
    tokio::spawn(async move {
        while let Some(told) = told.recv().await {
            to_desk.put(Order::Heard(Told { recording: told.recording, input: told.input }));
        }
    });
    let captions = Arc::new(Captions::new(ears.start(&recording, false), app.clone()));
    let (stop, stopped) = watch::channel(false);
    let (started, mut starts) = mpsc::unbounded_channel();
    let mut sockets = Vec::new();
    for grant in serde_json::from_value::<Vec<Grant>>(streams["grants"].clone()).unwrap() {
        let channel = CHANNELS.into_iter().find(|channel| channel.grant_name() == grant.channel).unwrap();
        let grant = Grant { ws_url: Some(format!("ws://{}/transcribe-websocket", plan.companies)), ..grant };
        let (pcm, sound) = mpsc::unbounded_channel();
        link.live.lock().unwrap()[channel.index()] = Some(pcm);
        sockets.push(tokio::spawn(listen(grant, sound, stopped.clone(), captions.clone(), channel, started.clone())));
    }

    for _ in &sockets {
        tokio::time::timeout(Duration::from_secs(10), starts.recv()).await.expect("a speech stream that starts").unwrap();
    }

    // ---- the call, in its own time: its clock starts with the first sample
    let sound = Tapes { me: samples(&plan.tapes.me), them: samples(&plan.tapes.them) };
    let (dir, recorder_link) = (plan.recording.clone(), link.clone());
    app.began.get_or_init(Instant::now);
    std::fs::write(&plan.began, chrono::Utc::now().timestamp_millis().to_string()).unwrap();
    door.put(Order::Recorded(app.recorded(), app.time()));
    tokio::spawn({
        // STAND-IN: nobody in the app tells the names of a call yet.
        let (names, calls) = (plan.names.clone(), calls.clone());
        async move {
            here.linked.notified().await;
            calls.names(names);
        }
    });
    let (playing, muting, mutes) = (app.clone(), calls.clone(), plan.mutes);
    let recorded = tokio::task::spawn_blocking(move || {
        let (device, packets) = blocking::channel();
        let recorder = Recorder::create(&dir, false).unwrap();
        let writing = std::thread::spawn(move || recorder_loop(recorder, packets, &recorder_link).unwrap());
        sound.play(&device, |at_ms, stood_ms| {
            playing.stood_ms.fetch_add(stood_ms, Ordering::SeqCst);
            for mute in &mutes {
                if at_ms == mute.from_ms || at_ms == mute.until_ms {
                    muting.mute(Channel::Mic, at_ms == mute.from_ms);
                }
            }
        });
        drop(device);
        writing.join().unwrap()
    })
    .await
    .unwrap();

    // ---- its end
    *link.live.lock().unwrap() = [None, None];
    let _ = stop.send(true);
    let mut heard = Vec::new();
    for socket in sockets {
        heard.push(socket.await.unwrap());
    }
    let _ = app.over.set(());
    door.put(Order::Recorded(None, app.time()));
    // The desk waits for the last results before it says that the call has ended.
    tokio::time::timeout(Duration::from_secs(20), closed).await.expect("the last message of the call").unwrap();
    door.put(Order::Stop);

    // One run of streams is one report, sent again when no answer came: it must count once.
    let usage = UsageReport {
        report_id: uuid::Uuid::new_v4().to_string(),
        use_case: "live_captions".into(),
        provider: "soniox".into(),
        session_id: Some(session.clone()),
        streamed_ms: heard.iter().map(|(usage, _)| usage.streamed_ms()).max().unwrap_or(0),
        channels: heard.len() as u8,
        ended_at: chrono::Utc::now().to_rfc3339(),
        grant_id: streams["grant_id"].as_str().map(str::to_owned),
    };
    let receipts = [api.report_usage(&usage).await.unwrap().report, api.report_usage(&usage).await.unwrap().report];

    // The way to the relay ends by itself, within a second. It says in the app's log how much went out and came back.
    tokio::time::sleep(Duration::from_millis(1_500)).await;
    let report = json!({
        "session": session,
        "streams": heard.iter().map(|(usage, error)| json!({"open_ms": usage.streamed_ms(), "error": error})).collect::<Vec<_>>(),
        "usage": {"streamed_ms": usage.streamed_ms, "duplicate": receipts.map(|receipt| receipt.duplicate)},
        "recording_ms": recorded.duration_ms,
    });
    std::fs::write(&plan.report, report.to_string()).unwrap();
}

impl Plan {
    /// STAND-IN: the app asks for its two live streams inside `stt`, which needs its window.
    async fn ask(&self, path: &str, body: Value) -> Value {
        let request = reqwest::Client::new().post(format!("{}/api/madad/{path}", self.server)).bearer_auth(&self.token);
        let answer = request.header("Accept", "application/json").json(&body).send().await.unwrap();
        let (status, text) = (answer.status(), answer.text().await.unwrap());
        assert!(status.is_success(), "{path}: {status} {text}");
        serde_json::from_str(&text).unwrap()
    }
}

// ---- the sound -------------------------------------------------------------------------------------------------------

/// Sound at its full loudness: the app makes n of n / 32,767 again.
fn samples(file: &PathBuf) -> Vec<f32> {
    let bytes = std::fs::read(file).unwrap();
    let whole = |sample: &[u8]| i16::from_le_bytes([sample[0], sample[1]]);
    bytes.chunks_exact(2).map(whole).map(|n| if n < 0 { f32::from(n) / 32_768.0 } else { f32::from(n) / 32_767.0 }).collect()
}

struct Tapes {
    me: Vec<f32>,
    them: Vec<f32>,
}

impl Tapes {
    /// Both sides as a device gives them: each packet when it has been said, not before. `before` hears of each packet
    /// where it stands in the recording, and for how long the recording stood still. A computer that slept goes on where
    /// it was: nobody hears what is said meanwhile.
    fn play(&self, device: &blocking::Sender<AudioChunk>, before: impl Fn(u64, u64)) {
        let mut began = Instant::now();
        for (n, (me, them)) in self.me.chunks(SAMPLES).zip(self.them.chunks(SAMPLES)).enumerate() {
            let at = Duration::from_millis(n as u64 * PACKET_MS);
            let said = at + Duration::from_millis(PACKET_MS);
            std::thread::sleep(said.saturating_sub(began.elapsed()));
            let late = began.elapsed().saturating_sub(said);
            let stood = if late > ASLEEP { late } else { Duration::ZERO };
            began += stood;
            before(at.as_millis() as u64, stood.as_millis() as u64);
            for (channel, samples) in CHANNELS.into_iter().zip([me, them]) {
                let ts_ns = Some(1_000_000_000 + at.as_nanos() as u64);
                device.send(AudioChunk { channel, samples: samples.to_vec(), ts_ns, discontinuity: false }).unwrap();
            }
        }
    }
}

// ---- ear 1 -----------------------------------------------------------------------------------------------------------

/// The caption path of the app without its windows (`on_caption`, `keep_cut_half`).
struct Captions {
    heard: Recording,
    seams: Arc<Seams>,
    kept: Arc<Mutex<CaptionBuffer>>,
    app: Arc<TheApp>,
}

fn keep(captions: &mut CaptionBuffer, channel: Channel, words: &Words) -> Heard {
    let turn = FinalTurn { wall_ms: words.end_ms, channel, text: words.text.clone(), start_ms: words.start_ms, end_ms: words.end_ms };
    captions.push_heard("call", turn, |_| [None, None])
}

impl Captions {
    fn new(heard: Recording, app: Arc<TheApp>) -> Self {
        let (seams, kept) = (Arc::new(Seams::default()), Arc::new(Mutex::new(CaptionBuffer::default())));
        let (keeping, of) = (kept.clone(), heard.clone());
        seams.keep_with(Arc::new(move |channel, words: Words| {
            let became = keep(&mut keeping.lock().unwrap(), channel, &words);
            of.kept(channel, &words, &became);
        }));
        Self { heard, seams, kept, app }
    }

    fn caption(&self, channel: Channel, caption: &CaptionEvent, said: Option<Said>) -> Became {
        let mut captions = self.kept.lock().unwrap();
        let (mut heard, mut partial) = (Heard::Kept, None);
        match caption {
            CaptionEvent::Partial { text, .. } => partial = Some(captions.gate.partial(channel, text)),
            CaptionEvent::Final { text, .. } => {
                if let Some(Said::Final(words)) = &said {
                    heard = keep(&mut captions, channel, words);
                }
                partial = Some(match &heard {
                    Heard::Echo { .. } => captions.gate.echo(channel, text),
                    _ => {
                        captions.gate.kept(channel);
                        PartialShow::Nothing
                    }
                });
            }
            _ => {}
        }
        Became { heard, partial }
    }
}

/// One speech stream from its start to its end. Gives its usage, and what went wrong.
async fn listen(
    grant: Grant,
    sound: UnboundedReceiver<Vec<u8>>,
    stop: watch::Receiver<bool>,
    captions: Arc<Captions>,
    channel: Channel,
    started: UnboundedSender<()>,
) -> (SessionUsage, Option<String>) {
    let ear = Arc::new(captions.heard.ear(channel, 0));
    let hear = {
        let (captions, ear) = (captions.clone(), ear.clone());
        move |event: SttEvent| {
            let now = Instant::now();
            let began = captions.app.began.get().copied().unwrap_or(now);
            match event {
                SttEvent::Started => {
                    let _ = started.send(());
                }
                SttEvent::Line(_) | SttEvent::Translated { .. } => ear.words(event, 0, false, now),
                event => {
                    let caption = caption_event(channel, (0, began), &event);
                    let part = ear.part(caption.as_ref(), (now - began).as_millis() as u64);
                    let said = caption.as_ref().and_then(Said::of).map(|said| said.with(part.as_ref()));
                    captions.seams.hear(channel, 0, said, now, |treat| {
                        let Some(caption) = caption else { return };
                        let became = captions.caption(channel, &caption, treat.kept(&caption));
                        if let Some(part) = part {
                            ear.became(part, &treat, &became, false, now);
                        }
                    });
                }
            }
        }
    };
    let mut usage = SessionUsage::default();
    let ended = run_session_into(grant, sound, stop, hear, SessionOptions::LIVE, &mut usage).await;
    captions.seams.ended(channel, 0);
    ear.ended(ended.is_err());
    (usage, ended.err())
}

// ---- what the app knows of its recording -----------------------------------------------------------------------------

struct TheApp {
    recording: Arc<str>,
    reads: String,
    speaks: String,
    /// When the first sample was said. The recording and the streams count from there.
    began: OnceLock<Instant>,
    /// For how long it stood still because the computer slept.
    stood_ms: AtomicU64,
    over: OnceLock<()>,
}

impl TheApp {
    fn elapsed_ms(&self) -> u64 {
        self.began.get().map_or(0, |began| began.elapsed().as_millis() as u64).saturating_sub(self.stood_ms.load(Ordering::SeqCst))
    }

    fn time(&self) -> Time {
        Time { steady_ms: self.began.get().map_or(0, |began| began.elapsed().as_millis() as u64), at: Instant::now() }
    }

    fn recorded(&self) -> Option<Recorded> {
        (self.began.get().is_some() && self.over.get().is_none()).then(|| Recorded {
            recording: self.recording.clone(),
            paused: false,
            elapsed_ms: self.elapsed_ms(),
            captions: HowCaptionsAre::On,
            app: None,
            reads: self.reads.clone(),
            speaks: Some(self.speaks.clone()),
            with: None,
        })
    }
}

/// What a call's way to the relay asks of the app (`madad::call::Here`), as `hearing::app::App` answers it.
struct TheCall {
    app: Arc<TheApp>,
    api: ApiClient,
    session: String,
    relay: String,
    link: RecorderLink,
    /// The call has its link.
    linked: Notify,
}

impl Here for TheCall {
    fn recording(&self) -> Option<Arc<str>> {
        self.app.recorded().map(|recorded| recorded.recording)
    }

    fn session(&self, _recording: &str) -> Option<String> {
        Some(self.session.clone())
    }

    fn ticket(&self, session: String) -> BoxFuture<'static, Result<RelayGrant, NoTicket>> {
        let (api, relay) = (self.api.clone(), self.relay.clone());
        Box::pin(async move {
            let grant = ticket(&api, &session, vec![]).await?;
            // The server knows its relay by a public name and a pinned key; this one is on 127.0.0.1.
            Ok(RelayGrant { url: format!("ws://{relay}/v1/call"), ..grant })
        })
    }

    fn listen(&self, _recording: &str, side: Channel, sink: Option<CheckSink>) {
        self.link.checks.lock().unwrap()[side.index()] = sink;
        self.link.live_version.fetch_add(1, Ordering::SeqCst);
    }

    fn translate(&self, recording: Option<&str>) {
        if recording.is_some() {
            self.linked.notify_one();
        }
    }
}

/// The window: every message it gets stands in the file of the saved call (docs/MADAD_CONTRACT.md, "Saved calls").
struct Window {
    file: std::fs::File,
    closed: Mutex<Option<oneshot::Sender<()>>>,
}

impl Window {
    fn new(plan: &Plan) -> (Self, oneshot::Receiver<()>) {
        let mut file = std::fs::File::create(&plan.messages).unwrap();
        let sides = json!({"me": {"lang": plan.sides.me.reads}, "them": {"lang": plan.sides.them.speaks}});
        writeln!(file, "{}", json!({"madad_call": "1.3.0", "name": plan.name, "title": plan.title, "sides": sides, "invented": true})).unwrap();
        let (closed, waits) = oneshot::channel();
        (Self { file, closed: Mutex::new(Some(closed)) }, waits)
    }
}

impl Reader for Window {
    fn is_there(&self) -> bool {
        true
    }

    fn give(&self, message: &Message) -> bool {
        writeln!(&self.file, "{}", message.json).unwrap();
        if message.kind == "call.state"
            && serde_json::from_str::<Value>(&message.json).unwrap()["data"]["state"] == "ended"
            && let Some(closed) = self.closed.lock().unwrap().take()
        {
            let _ = closed.send(());
        }
        true
    }
}
