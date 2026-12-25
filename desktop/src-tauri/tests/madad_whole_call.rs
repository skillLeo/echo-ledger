//! A whole call without a window: two sides of sound in, the messages of the call window out. The server, the relay and
//! the pretend companies run beside it on 127.0.0.1; `node tools/madad-whole-call/cli.mjs run` starts them, says where
//! they are in the file `MADAD_WHOLE_CALL`, and checks what is written here. Without that file there is nothing to do.
//!
//! What is the app's own: the recorder, the speech streams, the captions' hand-over and echo filter, the ears, the desk with
//! the record of the call, and the packing of the sound for the relay. What only stands in here, because the app has no
//! code for it yet, is marked STAND-IN: the two questions to the server, and the way between the desk and the relay.

mod common;

use std::io::Write as _;
use std::path::PathBuf;
use std::sync::{Arc, Mutex, OnceLock, mpsc as blocking};
use std::time::{Duration, Instant};

use desktop_lib::audio::recorder::{Piece, Recorder};
use desktop_lib::audio::types::{AudioChunk, Channel, TARGET_RATE};
use desktop_lib::audio::{RecorderLink, recorder_loop};
use desktop_lib::hearing::line::Line;
use desktop_lib::madad::desk::{self, Desk};
use desktop_lib::madad::door::{Door, FromRelay, Order, Reader, Told};
use desktop_lib::madad::recorded::{Recorded, Time};
use desktop_lib::madad::relay::Link;
use desktop_lib::net::api::ApiClient;
use desktop_lib::net::models::{Grant, OpenSessionRequest, UsageReport};
use desktop_lib::stt::caption_event;
use desktop_lib::stt::captions::{CaptionBuffer, CaptionEvent, FinalTurn, Heard};
use desktop_lib::stt::echo::PartialShow;
use desktop_lib::stt::heard::{Became, Ears, Recording};
use desktop_lib::stt::protocol::{SttEvent, keep_words};
use desktop_lib::stt::seam::{Said, Seams, Words};
use desktop_lib::stt::stream::{SessionOptions, SessionUsage, run_session_into};
use futures_util::{SinkExt, StreamExt};
use madad_record::input::{Name, Relay};
use madad_record::record::Captions as HowCaptionsAre;
use madad_record::{Message as FromRecord, Now, Out};
use madad_sound::{Format, Side};
use serde::Deserialize;
use serde_json::{Value, json};
use tokio::sync::mpsc::{self, UnboundedReceiver, UnboundedSender};
use tokio::sync::{oneshot, watch};
use tokio_tungstenite::tungstenite::{ClientRequestBuilder, Message};

/// One packet of a sound device.
const PACKET_MS: u64 = 20;
const SAMPLES: usize = (TARGET_RATE as u64 * PACKET_MS / 1000) as usize;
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
    report: PathBuf,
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
    let ticket = plan
        .ask(&format!("calls/{session}/ticket"), json!({"file_id": plan.project, "langs": {"me": plan.sides.me.speaks, "them": plan.sides.them.speaks}}))
        .await;

    // ---- the record of the call and its window, and the way to the relay
    let app = Arc::new(TheApp { recording: recording.clone(), reads: plan.sides.me.reads.clone(), speaks: plan.sides.them.speaks.clone(), began: OnceLock::new(), over: OnceLock::new() });
    let (to_relay, mut from_relay) = connect(&plan.relay, ticket["token"].as_str().unwrap()).await;
    let named = Arc::new(OnceLock::new());
    let links = {
        let (names, way, session, named) = (plan.names.clone(), to_relay.clone(), session.clone(), named.clone());
        Arc::new(move |call: &Arc<str>| {
            let _ = named.set(call.clone());
            Box::new(ToRelay { call: call.clone(), session: session.clone(), names: names.clone(), way: way.clone() }) as Box<dyn Link>
        })
    };
    let looks = app.clone();
    let desk = Desk::new(links, Box::new(move || Some(looks.recorded())), || chrono::Local::now().to_rfc3339());
    let clock = app.clone();
    let door = desk::start(desk, move || clock.time()).unwrap();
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
    let link = RecorderLink::default();
    let mut sockets = Vec::new();
    for grant in serde_json::from_value::<Vec<Grant>>(streams["grants"].clone()).unwrap() {
        let channel = CHANNELS.into_iter().find(|channel| channel.grant_name() == grant.channel).unwrap();
        let grant = Grant { ws_url: Some(format!("ws://{}/transcribe-websocket", plan.companies)), ..grant };
        let (pcm, sound) = mpsc::unbounded_channel();
        link.live.lock().unwrap()[channel.index()] = Some(pcm);
        sockets.push(tokio::spawn(listen(grant, sound, stopped.clone(), captions.clone(), channel, started.clone())));
    }

    // ---- the same sound to the relay
    let mut packers = Vec::new();
    for (channel, side) in CHANNELS.into_iter().zip([Side::Me, Side::Them]) {
        let (sink, pieces) = mpsc::channel(64);
        link.checks.lock().unwrap()[channel.index()] = Some(sink);
        packers.push(tokio::spawn(send_sound(pieces, Line::new(side, Format::Opus), to_relay.clone())));
    }
    for _ in &sockets {
        tokio::time::timeout(Duration::from_secs(10), starts.recv()).await.expect("a speech stream that starts").unwrap();
    }

    // ---- the call, in its own time: its clock starts with the first sample
    let sound = Tapes { me: samples(&plan.tapes.me), them: samples(&plan.tapes.them) };
    let (dir, recorder_link) = (plan.recording.clone(), link.clone());
    app.began.get_or_init(Instant::now);
    door.put(Order::Recorded(app.recorded(), app.time()));
    let relay_said = tokio::spawn({
        let (door, app) = (door.clone(), app.clone());
        async move { read_relay(&mut from_relay, &door, &named, &app).await }
    });
    let recorded = tokio::task::spawn_blocking(move || {
        let (device, packets) = blocking::channel();
        let recorder = Recorder::create(&dir, false).unwrap();
        let writing = std::thread::spawn(move || recorder_loop(recorder, packets, &recorder_link).unwrap());
        sound.play(&device);
        drop(device);
        writing.join().unwrap()
    })
    .await
    .unwrap();

    // ---- its end
    *link.live.lock().unwrap() = [None, None];
    *link.checks.lock().unwrap() = [None, None];
    let _ = stop.send(true);
    let mut heard = Vec::new();
    for socket in sockets {
        heard.push(socket.await.unwrap());
    }
    drop(link);
    let mut sent_ms = Vec::new();
    for packer in packers {
        sent_ms.push(packer.await.unwrap());
    }
    let _ = app.over.set(());
    door.put(Order::Recorded(None, app.time()));
    // The desk waits for the last results before it says that the call has ended.
    tokio::time::timeout(Duration::from_secs(20), closed).await.expect("the last message of the call").unwrap();
    drop(to_relay);
    door.put(Order::Stop);
    let mut report = relay_said.await.unwrap();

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

    let whole = report.as_object_mut().unwrap();
    whole.insert("session".into(), json!(session));
    whole.insert("rights".into(), ticket["rights"].clone());
    whole.insert("streams".into(), heard.iter().map(|(usage, error)| json!({"open_ms": usage.streamed_ms(), "error": error})).collect());
    whole.insert("sound_sent_ms".into(), json!({"me": sent_ms[0], "them": sent_ms[1]}));
    whole.insert("usage".into(), json!({"streamed_ms": usage.streamed_ms, "duplicate": receipts.map(|receipt| receipt.duplicate)}));
    whole.insert("recording_ms".into(), json!(recorded.duration_ms));
    std::fs::write(&plan.report, report.to_string()).unwrap();
}

impl Plan {
    /// STAND-IN: the app does not ask these two addresses yet.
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
    /// Both sides as a device gives them: each packet when it has been said, not before.
    fn play(&self, device: &blocking::Sender<AudioChunk>) {
        let began = Instant::now();
        for (n, (me, them)) in self.me.chunks(SAMPLES).zip(self.them.chunks(SAMPLES)).enumerate() {
            let at = Duration::from_millis(n as u64 * PACKET_MS);
            std::thread::sleep((at + Duration::from_millis(PACKET_MS)).saturating_sub(began.elapsed()));
            for (channel, samples) in CHANNELS.into_iter().zip([me, them]) {
                let ts_ns = Some(1_000_000_000 + at.as_nanos() as u64);
                device.send(AudioChunk { channel, samples: samples.to_vec(), ts_ns, discontinuity: false }).unwrap();
            }
        }
    }
}

/// The pieces of one side, packed by the app's own packer. Gives how many ms went out.
async fn send_sound(mut pieces: mpsc::Receiver<Piece>, mut line: Line, way: Way) -> u64 {
    let mut sent = 0;
    loop {
        let piece = pieces.recv().await;
        if let Some(piece) = &piece {
            line.push(piece);
        }
        while let Some(ready) = line.take(piece.is_none()) {
            sent += ready.end_ms - ready.start_ms;
            let _ = way.send(Message::Binary(ready.bytes.as_ref().to_vec().into()));
        }
        if piece.is_none() {
            return sent;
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
    over: OnceLock<()>,
}

impl TheApp {
    fn elapsed_ms(&self) -> u64 {
        self.began.get().map_or(0, |began| began.elapsed().as_millis() as u64)
    }

    fn time(&self) -> Time {
        Time { steady_ms: self.elapsed_ms(), at: Instant::now() }
    }

    fn recorded(&self) -> Option<Recorded> {
        self.over.get().is_none().then(|| Recorded {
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

    fn give(&self, message: &FromRecord) -> bool {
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

// ---- the relay ------------------------------------------------------------------------------------------------------

type Way = UnboundedSender<Message>;
type FromSocket = futures_util::stream::SplitStream<tokio_tungstenite::WebSocketStream<tokio_tungstenite::MaybeTlsStream<tokio::net::TcpStream>>>;

/// STAND-IN: one connection for the sound, the messages and the jobs of the call. It never comes back when it breaks.
async fn connect(relay: &str, ticket: &str) -> (Way, FromSocket) {
    let address = format!("ws://{relay}/v1/call").parse().unwrap();
    let request = ClientRequestBuilder::new(address).with_header("Authorization", format!("Bearer {ticket}"));
    let (socket, _) = tokio_tungstenite::connect_async(request).await.expect("the relay takes the ticket");
    let (mut out, back) = socket.split();
    let (way, mut going) = mpsc::unbounded_channel();
    tokio::spawn(async move {
        while let Some(message) = going.recv().await {
            if out.send(message).await.is_err() {
                return;
            }
        }
        let _ = out.close().await;
    });
    (way, back)
}

/// STAND-IN: what the desk gives goes out as services/assist-relay/PROTOCOL.md has it ("App → relay, in a call").
struct ToRelay {
    call: Arc<str>,
    /// The relay knows the call by the server's id of the recording, the desk by its own.
    session: String,
    names: Vec<Name>,
    way: Way,
}

impl ToRelay {
    fn send(&self, text: &str) -> bool {
        self.way.send(Message::text(text.replace(&*self.call, &self.session))).is_ok()
    }
}

impl Link for ToRelay {
    fn give(&mut self, now: Now, out: &Out) -> bool {
        match out {
            Out::Send(message) => {
                let sent = self.send(&message.json);
                if !self.names.is_empty() {
                    // Right behind the first `call.state`. The desk itself is told no names yet.
                    let names = std::mem::take(&mut self.names);
                    self.send(&json!({"type": "names", "call": &*self.call, "at_ms": now.rec_ms, "data": {"names": names}}).to_string());
                }
                sent
            }
            Out::Do(job) => {
                let job = serde_json::to_value(job).unwrap();
                let mut frame = json!({"type": "job", "call": &*self.call, "at_ms": now.rec_ms, "do": job["do"], "data": job["data"]});
                if job["do"] == "second_ear" {
                    frame["data"]["ear1"] = json!("soniox-rt-v6");
                }
                self.send(&frame.to_string())
            }
        }
    }
}

/// STAND-IN: what the relay says ("Relay → app, in a call"), until its connection ends. A result goes to the desk's door. The
/// desk has no door for `no_clip` and `not_here`, so such a line waits for its own time limit. Gives all of it, without words.
async fn read_relay(relay: &mut FromSocket, door: &Door, call: &OnceLock<Arc<str>>, app: &TheApp) -> Value {
    let (mut results, mut no_door, mut said) = (Vec::new(), Vec::new(), Vec::new());
    let tell = |says: FromRelay| {
        if let Some(call) = call.get() {
            door.put(Order::Relay { call: call.clone(), says });
        }
    };
    while let Some(Ok(message)) = relay.next().await {
        let Message::Text(text) = message else { continue };
        let message: Value = serde_json::from_str(&text).unwrap();
        let at_ms = app.elapsed_ms();
        match message["type"].as_str().unwrap_or_default() {
            "result" if message["data"].get("no_clip").is_none() => {
                let mut answer = message["data"].clone();
                answer["line_id"] = message["line_id"].clone();
                answer["made_from"] = message["text"].clone();
                let input = if message["of"] == "ear2" { "settled" } else { "fact" };
                results.push(json!({"of": message["of"], "line_id": message["line_id"], "at_ms": at_ms}));
                tell(FromRelay::Result(json!({"in": input, "data": answer}).to_string()));
            }
            kind @ ("result" | "not_here") => {
                let why = message["data"]["no_clip"].as_str().or(message["do"].as_str());
                no_door.push(json!({"type": kind, "line_id": message["line_id"], "why": why, "at_ms": at_ms}));
            }
            "checks" => {
                tell(FromRelay::Is(if message["state"] == "on" { Relay::On } else { Relay::Away }));
                said.push(message);
            }
            _ => said.push(message),
        }
    }
    tell(FromRelay::Is(Relay::Away));
    json!({"results": results, "no_door": no_door, "relay_said": said})
}
