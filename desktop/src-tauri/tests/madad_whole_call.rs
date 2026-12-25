//! A whole call without a window: two sides of sound in, the messages of the call window out. The server, the relay and
//! the pretend companies run beside it on 127.0.0.1; `node tools/madad-whole-call/cli.mjs run` starts them, says where
//! they are in the file `MADAD_WHOLE_CALL`, and checks what is written here. Without that file there is nothing to do.
//!
//! What is the app's own: the recorder, the speech streams, the captions' hand-over and echo filter, the ears, the record
//! of the call and the packing of the sound for the relay. What only stands in here, because the app has no code for it
//! yet, is marked STAND-IN: the two questions to the server, and the way between the record and the relay.

mod common;

use std::io::Write as _;
use std::path::PathBuf;
use std::sync::{Arc, Mutex, OnceLock, mpsc as blocking};
use std::time::{Duration, Instant};

use desktop_lib::audio::recorder::{Piece, Recorder};
use desktop_lib::audio::types::{AudioChunk, Channel, TARGET_RATE};
use desktop_lib::audio::{RecorderLink, recorder_loop};
use desktop_lib::hearing::line::Line;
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
use madad_record::{Input, Keeper, Now, Out, Settings};
use madad_sound::{Format, Side};
use serde::Deserialize;
use serde_json::{Value, json};
use tokio::sync::mpsc::{self, UnboundedReceiver, UnboundedSender};
use tokio::sync::watch;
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

/// What reaches the record of the call.
enum News {
    In(Input),
    /// From the relay, as it came.
    Relay(Value),
    /// The call is over: nothing more comes.
    Over,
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
    let request = OpenSessionRequest {
        client_ref: uuid::Uuid::new_v4().to_string(),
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

    // ---- the way to the relay
    let (news, incoming) = mpsc::unbounded_channel();
    let way = relay_way(&plan.relay, ticket["token"].as_str().unwrap(), news.clone()).await;

    // ---- ear 1, wired as `RunSpec::spawn_run` does it for the app's windows
    keep_words(true);
    let ears = Arc::new(Ears::default());
    let mut told = ears.listen();
    let to_record = news.clone();
    tokio::spawn(async move {
        while let Some(told) = told.recv().await {
            let _ = to_record.send(News::In(told.input));
        }
    });
    let captions = Arc::new(Captions::new(ears.start(&session, false)));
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
        packers.push(tokio::spawn(send_sound(pieces, Line::new(side, Format::Opus), way.clone())));
    }
    for _ in &sockets {
        tokio::time::timeout(Duration::from_secs(10), starts.recv()).await.expect("a speech stream that starts").unwrap();
    }

    // ---- the call, in its own time: its clock starts with the first sample
    let sound = Tapes { me: samples(&plan.tapes.me), them: samples(&plan.tapes.them) };
    let (dir, recorder_link) = (plan.recording.clone(), link.clone());
    let t0 = *captions.began.get_or_init(Instant::now);
    let record = tokio::spawn(keep_record(incoming, way, t0, session.clone(), CallFiles::new(&plan)));
    let recording = tokio::task::spawn_blocking(move || {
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
    let wall = || json!(chrono::Local::now().to_rfc3339());
    for state in ["after", "ended"] {
        let changed = json!({"state": state, "wall": wall()});
        let _ = news.send(News::In(Input::Call(changed.as_object().unwrap().clone())));
        tokio::time::sleep(Duration::from_millis(300)).await;
    }
    let _ = news.send(News::Over);
    let mut report = record.await.unwrap();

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
    whole.insert("recording_ms".into(), json!(recording.duration_ms));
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
    /// When the first sample was said: the streams and the recording began with it.
    began: OnceLock<Instant>,
}

fn keep(captions: &mut CaptionBuffer, channel: Channel, words: &Words) -> Heard {
    let turn = FinalTurn { wall_ms: words.end_ms, channel, text: words.text.clone(), start_ms: words.start_ms, end_ms: words.end_ms };
    captions.push_heard("call", turn, |_| [None, None])
}

impl Captions {
    fn new(heard: Recording) -> Self {
        let (seams, kept) = (Arc::new(Seams::default()), Arc::new(Mutex::new(CaptionBuffer::default())));
        let (keeping, of) = (kept.clone(), heard.clone());
        seams.keep_with(Arc::new(move |channel, words: Words| {
            let became = keep(&mut keeping.lock().unwrap(), channel, &words);
            of.kept(channel, &words, &became);
        }));
        Self { heard, seams, kept, began: OnceLock::new() }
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
            let began = captions.began.get().copied().unwrap_or(now);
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

// ---- the relay ------------------------------------------------------------------------------------------------------

type Way = UnboundedSender<Message>;

/// STAND-IN: one connection for the sound, the messages and the jobs of the call. What the relay says is news for the record.
async fn relay_way(relay: &str, ticket: &str, news: UnboundedSender<News>) -> Way {
    let address = format!("ws://{relay}/v1/call").parse().unwrap();
    let request = ClientRequestBuilder::new(address).with_header("Authorization", format!("Bearer {ticket}"));
    let (socket, _) = tokio_tungstenite::connect_async(request).await.expect("the relay takes the ticket");
    let (mut out, mut back) = socket.split();
    let ready = tokio::time::timeout(Duration::from_secs(5), back.next()).await.expect("the relay says that it is ready").unwrap().unwrap();
    let _ = news.send(News::Relay(serde_json::from_str(ready.to_text().unwrap()).unwrap()));
    let (way, mut going) = mpsc::unbounded_channel();
    tokio::spawn(async move {
        while let Some(message) = going.recv().await {
            if out.send(message).await.is_err() {
                return;
            }
        }
        let _ = out.close().await;
    });
    tokio::spawn(async move {
        while let Some(Ok(message)) = back.next().await {
            if let Message::Text(text) = message {
                let _ = news.send(News::Relay(serde_json::from_str(&text).unwrap()));
            }
        }
        let _ = news.send(News::In(Input::Relay(Relay::Away)));
    });
    way
}

// ---- the record -----------------------------------------------------------------------------------------------------

/// The saved call (docs/MADAD_CONTRACT.md, "Saved calls"), and how it begins.
struct CallFiles {
    messages: std::fs::File,
    state: Value,
    names: Vec<Name>,
}

impl CallFiles {
    fn new(plan: &Plan) -> Self {
        let sides = json!({"me": {"lang": plan.sides.me.reads}, "them": {"lang": plan.sides.them.reads}});
        let mut messages = std::fs::File::create(&plan.messages).unwrap();
        writeln!(messages, "{}", json!({"madad_call": "1.3.0", "name": plan.name, "title": plan.title, "sides": sides, "invented": true})).unwrap();
        let state = json!({"contract": "1.3.0", "state": "live", "captions": "on", "checks": "on", "wall": chrono::Local::now().to_rfc3339(), "level": "needed",
            "sides": sides, "file_id": plan.project});
        Self { messages, state, names: plan.names.clone() }
    }
}

/// Everything that is told goes to the keeper; what it answers goes to the file and to the relay. Gives what it counted, and
/// what the relay said that the keeper has no door for.
async fn keep_record(mut news: UnboundedReceiver<News>, way: Way, t0: Instant, call: String, mut files: CallFiles) -> Value {
    // No pause and no sleep here: the recording's clock is the steady one.
    let now = || {
        let ms = t0.elapsed().as_millis() as u64;
        Now { steady_ms: ms, rec_ms: ms }
    };
    let (mut results, mut no_door, mut said) = (Vec::new(), Vec::new(), Vec::new());
    let (mut keeper, first) = Keeper::new(&call, now(), serde_json::from_value(files.state.take()).unwrap(), Settings { hear_all_of_me: false });
    let mut write = |out: Vec<Out>| {
        for one in out {
            let text = match one {
                Out::Send(message) => {
                    writeln!(files.messages, "{}", message.json).unwrap();
                    message.json.to_string()
                }
                Out::Do(job) => job_frame(&call, now().rec_ms, &serde_json::to_value(&job).unwrap()),
            };
            let _ = way.send(Message::text(text));
        }
    };
    write(first);
    let _ = way.send(Message::text(json!({"type": "names", "call": call, "at_ms": 0, "data": {"names": files.names}}).to_string()));
    write(keeper.take(now(), Input::Names(std::mem::take(&mut files.names))));
    loop {
        let due = keeper.next_ms().map_or(Duration::from_secs(3600), Duration::from_millis);
        let one = tokio::select! {
            one = news.recv() => one,
            () = tokio::time::sleep_until((t0 + due).into()) => {
                write(keeper.tick(now()));
                continue;
            }
        };
        match one {
            Some(News::In(input)) => write(keeper.take(now(), input)),
            // Each answer of the relay is one flat message (services/assist-relay/PROTOCOL.md, "Relay → app, in a call").
            Some(News::Relay(message)) => match message["type"].as_str().unwrap_or_default() {
                "result" if message["data"].get("no_clip").is_none() => {
                    let mut answer = message["data"].clone();
                    answer["line_id"] = message["line_id"].clone();
                    answer["made_from"] = message["text"].clone();
                    let input = if message["of"] == "ear2" { "settled" } else { "fact" };
                    results.push(json!({"of": message["of"], "line_id": message["line_id"], "at_ms": now().rec_ms}));
                    write(keeper.take_json(now(), &json!({"in": input, "data": answer}).to_string()));
                }
                // The keeper has no input for these yet: the line waits for its own time limit.
                kind @ ("result" | "not_here") => {
                    let why = message["data"]["no_clip"].as_str().or(message["do"].as_str());
                    no_door.push(json!({"type": kind, "line_id": message["line_id"], "why": why, "at_ms": now().rec_ms}));
                }
                "checks" => {
                    let relay = if message["state"] == "on" { Relay::On } else { Relay::Away };
                    said.push(message);
                    write(keeper.take(now(), Input::Relay(relay)));
                }
                _ => said.push(message),
            },
            Some(News::Over) | None => break,
        }
    }
    let counts = keeper.counts();
    json!({"results": results, "no_door": no_door, "relay_said": said,
        "keeper": {"messages": counts.messages, "lines": counts.lines, "unreadable": counts.unreadable, "late": counts.late, "old_text": counts.old_text}})
}

/// STAND-IN: how a job is written for the relay (services/assist-relay/PROTOCOL.md, "App → relay, in a call").
fn job_frame(call: &str, at_ms: u64, job: &Value) -> String {
    let mut frame = json!({"type": "job", "call": call, "at_ms": at_ms, "do": job["do"], "data": job["data"]});
    if job["do"] == "second_ear" {
        frame["data"]["ear1"] = json!("soniox-rt-v6");
    }
    frame.to_string()
}
