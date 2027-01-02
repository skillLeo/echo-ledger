//! A whole call without a window: two sides of sound in, the messages of the call window out. The server, the relay and
//! the pretend companies run beside it on 127.0.0.1; `node tools/madad-whole-call/cli.mjs run` starts them, says where
//! they are in the file `MADAD_WHOLE_CALL`, and checks what is written here. Without that file there is nothing to do.
//!
//! What is the app's own: the recorder, the speech streams, their plan, their change and the sound kept between them, the captions' echo filter, the ears, the desk with
//! the record of the call, and everything between a call and the relay: its ticket, its connection, its sound, its messages
//! and jobs, and the way back. What only stands in here, because the app has no code for it without a window, is marked
//! STAND-IN.

mod common;

use std::io::Write as _;
use std::path::{Path, PathBuf};
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex, OnceLock, mpsc as blocking};
use std::time::{Duration, Instant};

use desktop_lib::assist::client::RelayGrant;
use desktop_lib::audio::recorder::{CheckSink, Recorder, RecordingOutput};
use desktop_lib::audio::sleep::{Reading, SleepClock};
use desktop_lib::audio::types::{AudioChunk, Channel, TARGET_RATE};
use desktop_lib::audio::{RecorderLink, quiet_marker, recorder_loop};
use desktop_lib::hearing::app::{spoken, ticket, Choice};
use desktop_lib::hearing::sender::NoTicket;
use desktop_lib::madad::call::{Calls, Here, Person as Picked};
use desktop_lib::madad::languages::Pair;
use desktop_lib::madad::desk::{self, Desk};
use desktop_lib::madad::door::{Door, Order, Reader, Told};
use desktop_lib::madad::recorded::{Recorded, Time};
use desktop_lib::net::api::ApiClient;
use desktop_lib::net::models::{Grant, OpenSessionRequest, UsageReport};
use desktop_lib::stt::caption_event;
use desktop_lib::stt::captions::{CaptionBuffer, CaptionEvent, FinalTurn, Heard};
use desktop_lib::stt::echo::PartialShow;
use desktop_lib::stt::handover::{self, Chain, Opener, Run, Socket, StartNews, Timeline};
use desktop_lib::stt::heard::{Became, Ear, Ears, Recording};
use desktop_lib::stt::kept::{KEPT_MAX, Kept};
use desktop_lib::stt::one_stream::{Ended, Feature, HandoverTiming, Phase, Shown, Step, StreamPlan, classify};
use desktop_lib::stt::protocol::SttEvent;
use desktop_lib::stt::resume::ResumeTiming;
use desktop_lib::stt::seam::{Said, Words};
use desktop_lib::stt::stream::{SessionOptions, SessionUsage, run_session_into};
use futures_util::future::BoxFuture;
use madad_record::input::{Command, Name};
use madad_record::output::Message;
use madad_record::record::Captions as HowCaptionsAre;
use serde::Deserialize;
use serde_json::{Value, json};
use tokio::sync::mpsc::{self, UnboundedReceiver, UnboundedSender};
use tokio::sync::{Notify, oneshot, watch};
use tokio::task::{JoinHandle, JoinSet};

/// One packet of a sound device.
const PACKET_MS: u64 = 20;
const SAMPLES: usize = (TARGET_RATE as u64 * PACKET_MS / 1000) as usize;
/// Later than this for a packet, and the whole program stood still.
const ASLEEP: Duration = Duration::from_secs(5);
/// Later than this, and a busy computer held the program up. The report says so, and every check stays as strict as it is.
const HELD_UP: Duration = Duration::from_millis(300);
const CHANNELS: [Channel; 2] = [Channel::Mic, Channel::System];

#[derive(Clone, Deserialize)]
struct Press {
    command: String,
    at_ms: u64,
    /// The name of "Add this name".
    #[serde(default)]
    name: Option<String>,
}

/// Where everything is, written by tools/madad-whole-call/machine.mjs.
#[derive(Deserialize)]
struct Plan {
    server: String,
    relay: String,
    companies: String,
    token: String,
    project: String,
    /// Our user picks the project's person in the window when the call begins.
    picks: bool,
    /// What our user presses in the window, each at its place in the call.
    commands: Vec<Press>,
    name: String,
    title: String,
    sides: Both<Person>,
    names: Vec<Name>,
    tapes: Both<PathBuf>,
    recording: PathBuf,
    messages: PathBuf,
    /// What a window gets that opens when the call is over.
    late: PathBuf,
    /// Written when the first sample is said, so that a fault can come at its place in the call.
    began: PathBuf,
    report: PathBuf,
    /// What our user does in the middle of the call.
    mutes: Vec<Mute>,
    /// The grants of the live streams last so long, in seconds, when the call has its own length for them: a change of streams then comes soon.
    grant_s: Option<u64>,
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
        client_picked: false,
        title: Some(plan.title.clone()),
        started_at,
        language: None,
    };
    let session = api.open_session(&request).await.unwrap().session.id;

    // ---- the record of the call, and its way to the relay
    let app = Arc::new(TheApp { recording: recording.clone(), reads: plan.sides.me.reads.clone(), speaks: plan.sides.them.speaks.clone(), began: OnceLock::new(), looked: Mutex::new(None), captions: Mutex::new(HowCaptionsAre::On), over: OnceLock::new() });
    let link = RecorderLink::default();
    let here = Arc::new(TheCall { app: app.clone(), api: api.clone(), choice: Arc::default(), session: session.clone(), relay: plan.relay.clone(), folder: plan.recording.clone(), link: link.clone(), line: Mutex::default(), linked: Notify::new() });
    let calls = Calls::new(here.clone(), tokio::runtime::Handle::current());
    let looks = app.clone();
    let desk = Desk::new(calls.links(), Box::new(move || Some(looks.recorded())), || chrono::Local::now().to_rfc3339());
    let clock = app.clone();
    let door = desk::start(desk, move || clock.time()).unwrap();
    calls.joined(door.clone());
    let (window, began, closed) = Window::new(&plan);
    door.put(Order::Follow { label: "window".into(), from: None, lines: None, reader: Box::new(window) });
    tokio::spawn({
        let (door, person, commands, app) = (door.clone(), plan.picks.then(|| plan.project.clone()), plan.commands.clone(), app.clone());
        let (api, calls, recording, project) = (api.clone(), calls.clone(), recording.clone(), plan.project.clone());
        async move {
            let Ok(call) = began.await else { return };
            let press = |n: usize, command: &str, data: Value| {
                let data = data.as_object().cloned().unwrap();
                door.put(Order::Command(Command { command: command.into(), command_id: format!("u-{n}"), call: call.clone(), data }));
            };
            if let Some(person) = person {
                press(1, "file.pick", json!({"file_id": person}));
            }
            for (n, one) in commands.into_iter().enumerate() {
                while app.began.get().is_none_or(|began| began.elapsed() < Duration::from_millis(one.at_ms)) {
                    tokio::time::sleep(Duration::from_millis(20)).await;
                }
                if let Some(name) = &one.name {
                    // STAND-IN: the app's own command for it needs its window. These are the two things it does (madad::names).
                    api.add_name(&project, name).await.unwrap();
                    calls.knows_more(&recording);
                    continue;
                }
                press(n + 2, &one.command, json!({}));
            }
        }
    });

    // ---- ear 1
    let ears = Arc::new(Ears::default());
    let mut told = ears.listen();
    let to_desk = door.clone();
    tokio::spawn(async move {
        while let Some(told) = told.recv().await {
            to_desk.put(Order::Heard(Told { recording: told.recording, input: told.input }));
        }
    });
    let plan = Arc::new(plan);
    let (stop, stopped) = watch::channel(false);
    let (first, has_started) = oneshot::channel();
    let (news, told) = mpsc::unbounded_channel();
    let ear1 = Arc::new(Ear1 { plan: plan.clone(), api, session: session.clone(), app: app.clone(), ears, link: link.clone(), door: door.clone(), captions: Arc::default(), news, live: Mutex::default(), runs: Mutex::default() });
    let listening = tokio::spawn(ear1.clone().listen(told, stopped, first));
    tokio::time::timeout(Duration::from_secs(10), has_started).await.expect("speech streams that start").unwrap().unwrap();

    // ---- the call, in its own time: its clock starts with the first sample
    let sound = Tapes { me: samples(&plan.tapes.me), them: samples(&plan.tapes.them) };
    let (dir, recorder_link) = (plan.recording.clone(), link.clone());
    app.began.get_or_init(Instant::now);
    std::fs::write(&plan.began, chrono::Utc::now().timestamp_millis().to_string()).unwrap();
    door.put(Order::Recorded(app.recorded(), app.time()));
    tokio::spawn({
        // STAND-IN: nobody in the app tells the names of a call yet.
        let (names, calls, here) = (plan.names.clone(), calls.clone(), here.clone());
        async move {
            here.linked.notified().await;
            calls.names(names);
        }
    });
    let (playing, muting, mutes) = (app.clone(), calls.clone(), plan.clone());
    let (recorded, sound, stood_still) = tokio::task::spawn_blocking(move || {
        let (device, packets) = blocking::channel();
        *here.line.lock().unwrap() = Some(device.clone());
        let recorder = Recorder::create(&dir, false).unwrap().with_sleep_clock(Box::new(ItsClock(playing.clone())));
        let writing = std::thread::spawn(move || recorder_loop(recorder, packets, &recorder_link).unwrap());
        let stood_still = sound.play(&device, |at_ms| {
            playing.clock();
            for mute in &mutes.mutes {
                if at_ms == mute.from_ms || at_ms == mute.until_ms {
                    muting.mute(Channel::Mic, at_ms == mute.from_ms);
                }
            }
        });
        here.line.lock().unwrap().take();
        drop(device);
        (writing.join().unwrap(), sound, stood_still)
    })
    .await
    .unwrap();

    // ---- its end
    let _ = stop.send(true);
    let mut streams = listening.await.unwrap();
    let _ = app.over.set(());
    let ended = app.time();
    let duration_ms = ended.steady_ms;
    door.put(Order::Recorded(None, ended));
    // The desk waits for the last results before it says that the call has ended.
    tokio::time::timeout(Duration::from_secs(20), closed).await.expect("the last message of the call").unwrap();
    let late = Late(std::fs::File::create(&plan.late).unwrap());
    door.put(Order::Follow { label: "late".into(), from: None, lines: None, reader: Box::new(late) });
    door.put(Order::Stop);

    // The way to the relay ends by itself, within a second. It says in the app's log how much went out and came back.
    tokio::time::sleep(Duration::from_millis(1_500)).await;
    // A stream that was asked for while the call ended came after the others, and is told to the server like them.
    streams.extend(ear1.reports().await);
    // The second recording is written when nobody waits any more: for a long call it takes minutes.
    let all_off = plan.recording.with_file_name("recording-all-off");
    let (recording_ms, recording_differs) = tokio::task::spawn_blocking(move || (recorded.duration_ms, differ(&recorded, &sound.with_all_off(&all_off)))).await.unwrap();
    let sides = json!({"me": {"lang": plan.sides.me.reads}, "them": {"lang": plan.sides.them.speaks}});
    let head = json!({"madad_call": madad_record::CONTRACT, "name": plan.name, "title": plan.title, "duration_ms": duration_ms, "sides": sides, "invented": true});
    let messages = std::fs::read_to_string(&plan.messages).unwrap();
    std::fs::write(&plan.messages, format!("{head}\n{messages}")).unwrap();
    let report = json!({
        "session": session,
        "streams": streams,
        "recording_ms": recording_ms,
        "recording_differs": recording_differs,
        "stood_still": stood_still,
    });
    std::fs::write(&plan.report, report.to_string()).unwrap();
}

impl Plan {
    /// STAND-IN: the app asks for its two live streams inside `stt`, which needs its window.
    async fn ask(&self, path: &str, body: Value) -> Result<Value, String> {
        let request = reqwest::Client::new().post(format!("{}/api/madad/{path}", self.server)).bearer_auth(&self.token);
        let answer = request.header("Accept", "application/json").json(&body).send().await.map_err(|error| error.to_string())?;
        let status = answer.status();
        let text = answer.text().await.map_err(|error| error.to_string())?;
        if status.is_success() { serde_json::from_str(&text).map_err(|error| error.to_string()) } else { Err(format!("{path}: {status}")) }
    }
}

// ---- the sound -------------------------------------------------------------------------------------------------------

/// Sound at its full loudness: the app makes n of n / 32,767 again.
fn samples(file: &PathBuf) -> Vec<f32> {
    let bytes = std::fs::read(file).unwrap();
    bytes.as_chunks::<2>().0.iter().map(|sample| i16::from_le_bytes(*sample)).map(|n| if n < 0 { f32::from(n) / 32_768.0 } else { f32::from(n) / 32_767.0 }).collect()
}

struct Tapes {
    me: Vec<f32>,
    them: Vec<f32>,
}

impl Tapes {
    /// Both sides as a device gives them: each packet when it has been said, not before. `before` hears of each packet
    /// where it stands in the recording. A computer that slept goes on where it was: nobody hears what is said meanwhile.
    /// Says when it was held up: from which moment of the recording on, and for how long (ms).
    fn play(&self, device: &blocking::Sender<AudioChunk>, before: impl Fn(u64)) -> Vec<(u64, u64)> {
        let mut began = Instant::now();
        let (mut stood_still, mut was_late) = (Vec::new(), Duration::ZERO);
        for (n, (me, them)) in self.me.chunks(SAMPLES).zip(self.them.chunks(SAMPLES)).enumerate() {
            let at = Duration::from_millis(n as u64 * PACKET_MS);
            let said = at + Duration::from_millis(PACKET_MS);
            std::thread::sleep(said.saturating_sub(began.elapsed()));
            let late = began.elapsed().saturating_sub(said);
            let stood = if late > ASLEEP { late } else { Duration::ZERO };
            began += stood;
            // What waited comes at once, each packet less late than the one before it. Only one that is later was held up anew.
            if late > was_late + HELD_UP {
                stood_still.push((at.as_millis() as u64, (late - was_late).as_millis() as u64));
            }
            was_late = late - stood;
            before(at.as_millis() as u64);
            give(device, at, [me, them]);
        }
        stood_still
    }

    /// The same packets to a recorder that nobody listens to: no captions, no translation, no checks.
    fn with_all_off(&self, dir: &Path) -> RecordingOutput {
        let (device, packets) = blocking::channel();
        for (n, (me, them)) in self.me.chunks(SAMPLES).zip(self.them.chunks(SAMPLES)).enumerate() {
            give(&device, Duration::from_millis(n as u64 * PACKET_MS), [me, them]);
        }
        drop(device);
        recorder_loop(Recorder::create(dir, false).unwrap(), packets, &RecorderLink::default()).unwrap()
    }
}

fn give(device: &blocking::Sender<AudioChunk>, at: Duration, sides: [&[f32]; 2]) {
    for (channel, samples) in CHANNELS.into_iter().zip(sides) {
        let ts_ns = Some(1_000_000_000 + at.as_nanos() as u64);
        device.send(AudioChunk { channel, samples: samples.to_vec(), ts_ns, discontinuity: false }).unwrap();
    }
}

/// Which files of two recordings are not the same, byte for byte, and where that begins.
fn differ(one: &RecordingOutput, two: &RecordingOutput) -> Vec<String> {
    let read = |file: &Path| std::fs::read(file).unwrap();
    let wav = |side: fn(&RecordingOutput) -> &Path| (read(side(one)), read(side(two)));
    let files = [
        ("mic.wav", wav(|of| &of.mic_wav)),
        ("system.wav", wav(|of| &of.system_wav)),
        ("the upload", (without_its_path(read(&one.primary)), without_its_path(read(&two.primary)))),
    ];
    let differs = files.into_iter().filter(|(_, (one, two))| one != two);
    differs
        .map(|(name, (one, two))| {
            let at = one.iter().zip(&two).position(|(a, b)| a != b);
            format!("{name}: {} and {} bytes, the first other one at {at:?}", one.len(), two.len())
        })
        .collect()
}

/// An Ogg file without what comes from its place on the disk: its stream number is made from its path, and the checksum of
/// each page covers that.
fn without_its_path(mut ogg: Vec<u8>) -> Vec<u8> {
    let mut page = 0;
    while page < ogg.len() {
        assert_eq!(&ogg[page..page + 4], b"OggS", "a page at {page}");
        ogg[page + 14..page + 18].fill(0);
        ogg[page + 22..page + 26].fill(0);
        let sizes = usize::from(ogg[page + 26]);
        page += 27 + sizes + ogg[page + 27..page + 27 + sizes].iter().map(|&size| usize::from(size)).sum::<usize>();
    }
    ogg
}

// ---- ear 1 -----------------------------------------------------------------------------------------------------------

/// STAND-IN for the hands of the app's one stream (`stt::shared` and `RunSpec`, `AppOpener`, `LiveCaptions`), which need its
/// window. What they carry out is the app's own: its plan says when a stream opens again (`stt::one_stream`), a grant that ends
/// hands over to the next stream (`stt::handover`), and what is said while no stream hears waits for the next (`stt::kept`).
struct Ear1 {
    plan: Arc<Plan>,
    api: ApiClient,
    session: String,
    app: Arc<TheApp>,
    ears: Arc<Ears>,
    link: RecorderLink,
    door: Door,
    captions: Arc<Mutex<CaptionBuffer>>,
    news: UnboundedSender<(u64, News)>,
    /// The start that hears now, for a stop.
    live: Mutex<Option<Live>>,
    /// Every run since the beginning; each ends with what it came to.
    runs: Mutex<Vec<JoinHandle<Value>>>,
}

/// What a run tells the plan.
enum News {
    Started { all: bool },
    Ended(Result<(), String>),
}

/// The runs of a start that a stop has to reach (`stt::Live`).
struct Live {
    chain: Arc<Chain>,
    runs: Vec<Arc<Run>>,
}

/// What every run of one start shares (`stt::RunSpec`).
#[derive(Clone)]
struct Start {
    ear1: Arc<Ear1>,
    /// Its number: what an older one still says is nothing for the plan.
    n: u64,
    heard: Recording,
    kept: Arc<Kept>,
}

/// Both sides' tokens, and the grant they are counted under.
struct Granted {
    id: Option<String>,
    grants: Vec<(Channel, Grant)>,
}

/// A new start waits so long for the last words of the one before it (`stt::LAST_WORDS`).
const LAST_WORDS: Duration = Duration::from_millis(3_500);

impl Ear1 {
    /// Until the call ends. Gives what each run came to. `first` hears how the first start went.
    async fn listen(self: Arc<Self>, mut news: UnboundedReceiver<(u64, News)>, mut call_ends: watch::Receiver<bool>, first: oneshot::Sender<Result<(), String>>) -> Vec<Value> {
        let recording = self.app.recording.clone();
        let kept = Arc::new(Kept::new(&recording, 0).measured_by(self.ears.start(&recording, false).sounds().clone()));
        // The recorder gives its sound here as long as it runs, whatever becomes of the streams.
        for channel in CHANNELS {
            self.link.live.lock().unwrap()[channel.index()] = Some(kept.sink(channel, kept.feed(channel, || true)));
        }
        self.link.live_version.fetch_add(1, Ordering::SeqCst);

        let mut first = Some(first);
        let mut plan = StreamPlan::default();
        let mut steps = plan.want(Feature::Captions, Instant::now());
        let (mut n, mut broke, mut shown) = (0, false, HowCaptionsAre::On);
        loop {
            for step in steps {
                match step {
                    Step::Open => {
                        n += 1;
                        let start = Start { ear1: self.clone(), n, heard: self.ears.start(&recording, false), kept: kept.clone() };
                        if let Err(error) = start.open(broke).await {
                            let _ = self.news.send((n, News::Ended(Err(error))));
                        }
                    }
                    Step::Terminate => self.terminate(&kept),
                    Step::Audio(_) => {}
                }
            }
            let now = if plan.shown(Feature::Captions) == Shown::Live { HowCaptionsAre::On } else { HowCaptionsAre::Reconnecting };
            if first.is_none() && now != shown {
                shown = now;
                self.app.captions_are(now, &self.door);
            }
            let due = plan.due();
            steps = tokio::select! {
                _ = call_ends.wait_for(|ends| *ends) => break,
                Some((of, news)) = news.recv() => {
                    if of == n && let Some(first) = first.take() {
                        let _ = first.send(match &news {
                            News::Started { .. } => Ok(()),
                            News::Ended(how) => Err(format!("{how:?}")),
                        });
                    }
                    let now = Instant::now();
                    match news {
                        _ if of != n => Vec::new(),
                        News::Started { all } => {
                            broke = false;
                            if all { plan.started(now) } else { plan.started_some(now) }
                        }
                        News::Ended(how) => {
                            let was_live = plan.phase() == Phase::Open;
                            let steps = plan.ended(how.map_or_else(|error| classify(&error), |()| Ended::Dropped), now);
                            broke |= was_live && plan.due().is_some();
                            steps
                        }
                    }
                }
                () = tokio::time::sleep_until(due.unwrap_or_else(Instant::now).into()), if due.is_some() => plan.tick(Instant::now()),
            };
        }
        self.terminate(&kept);
        self.reports().await
    }

    /// What became of the streams that were started since it was asked the last time.
    async fn reports(&self) -> Vec<Value> {
        let runs = std::mem::take(&mut *self.runs.lock().unwrap());
        let mut ended = Vec::new();
        for run in runs {
            ended.push(run.await.unwrap());
        }
        ended
    }

    /// The streams end, and what is said from here on waits for the next ones.
    fn terminate(&self, kept: &Kept) {
        kept.park();
        if let Some(live) = self.live.lock().unwrap().take() {
            live.runs.iter().for_each(|run| run.stop());
        }
    }

    async fn wait_closed(&self) {
        let until = Instant::now() + LAST_WORDS;
        while Instant::now() < until && self.runs.lock().unwrap().iter().any(|run| !run.is_finished()) {
            tokio::time::sleep(Duration::from_millis(20)).await;
        }
    }

    /// `f` on the start that hears, when it is still `chain`'s.
    fn with_live(&self, chain: &Arc<Chain>, f: impl FnOnce(&mut Live)) -> bool {
        let mut live = self.live.lock().unwrap();
        live.as_mut().filter(|live| Arc::ptr_eq(&live.chain, chain)).map(f).is_some()
    }

    /// One run is one report to the server, sent again as when no answer came: it must count once.
    async fn report(&self, grant_id: Option<String>, sockets: Vec<(SessionUsage, Option<String>)>) -> Value {
        let opened = sockets.iter().filter(|(usage, _)| usage.opened()).count();
        let usage = UsageReport {
            report_id: uuid::Uuid::new_v4().to_string(),
            use_case: "live_captions".into(),
            provider: "soniox".into(),
            session_id: Some(self.session.clone()),
            streamed_ms: sockets.iter().map(|(usage, _)| usage.streamed_ms()).max().unwrap_or(0),
            channels: if opened == 0 { sockets.len() } else { opened } as u8,
            ended_at: chrono::Utc::now().to_rfc3339(),
            grant_id,
        };
        let mut duplicate = Vec::new();
        for _ in 0..2 {
            duplicate.push(self.api.report_usage(&usage).await.unwrap().report.duplicate);
        }
        let ended: Vec<_> = sockets.into_iter().filter_map(|(_, error)| error).collect();
        json!({"streamed_ms": usage.streamed_ms, "duplicate": duplicate, "ended": ended})
    }
}

impl Start {
    async fn grants(&self) -> Result<Granted, String> {
        let plan = &self.ear1.plan;
        let side = |speaks: &Person, reads: &Person| json!({"language": speaks.speaks, "into": reads.reads});
        let wanted = json!({"sides": {"me": side(&plan.sides.me, &plan.sides.them), "client": side(&plan.sides.them, &plan.sides.me)},
            "file_id": plan.project, "sample_rate": TARGET_RATE, "reports_all": true});
        let asked = plan.ask(&format!("calls/{}/ear1", self.ear1.session), wanted).await?;
        let grants = serde_json::from_value::<Vec<Grant>>(asked["grants"].clone()).unwrap().into_iter().map(|grant| {
            let channel = CHANNELS.into_iter().find(|channel| channel.grant_name() == grant.channel).unwrap();
            let ws_url = Some(format!("ws://{}/transcribe-websocket", plan.companies));
            (channel, Grant { ws_url, max_session_seconds: plan.grant_s.or(grant.max_session_seconds), ..grant })
        });
        Ok(Granted { id: asked["grant_id"].as_str().map(str::to_owned), grants: grants.collect() })
    }

    /// The first run of a chain, with what was kept for it (`RunSpec::open_first`, `LiveCaptions::start_shared`). `broke`: it goes
    /// on for a stream that broke.
    async fn open(&self, broke: bool) -> Result<(), String> {
        let asked_at = Instant::now();
        let granted = self.grants().await?;
        self.ear1.wait_closed().await;
        let chain = Chain::new();
        let (captions, heard) = (self.ear1.captions.clone(), self.heard.clone());
        chain.seams.keep_with(Arc::new(move |channel, words: Words| {
            let became = keep(&mut captions.lock().unwrap(), channel, &words);
            heard.kept(channel, &words, &became);
        }));
        let run = self.run(granted, chain.clone(), Some(broke), asked_at);
        let mut relays = Vec::new();
        for socket in &run.sockets {
            let (input, relay) = handover::relay(socket.take_input().unwrap(), socket.timeline.clone());
            relays.push((socket.channel, relay));
            self.kept.hand(socket.channel, input);
            self.kept.timed_by(socket.channel, socket.timeline.clone());
        }
        chain.set_relays(relays);
        *self.ear1.live.lock().unwrap() = Some(Live { chain, runs: vec![run.clone()] });
        handover::spawn_hand_over(Arc::new(self.clone()), run, HandoverTiming::GRANTS, true);
        Ok(())
    }

    /// Opens both sides as one run (`RunSpec::spawn_run`): the first of its chain, or one that may take over.
    fn run(&self, granted: Granted, chain: Arc<Chain>, first: Option<bool>, asked_at: Instant) -> Arc<Run> {
        let options = if first == Some(true) { SessionOptions::LIVE.resumed() } else { SessionOptions::LIVE };
        let options = options.with_words(true).with_resume(Some(ResumeTiming::SONIOX)).with_pre_begin(KEPT_MAX);
        let (mut sockets, mut ends) = (Vec::new(), Vec::new());
        for (channel, grant) in granted.grants {
            let (socket, sound, stop) = Socket::new(channel, grant.max_session_seconds, Timeline::new(0, Instant::now()));
            sockets.push(socket);
            ends.push((grant, sound, stop));
        }
        let make = if first.is_some() { Run::first } else { Run::next };
        let run = make(chain, sockets, "soniox".into(), asked_at);
        run.translates.store(true, Ordering::SeqCst);
        let mut tasks = JoinSet::new();
        for (index, (grant, sound, stop)) in ends.into_iter().enumerate() {
            let options = options.clone().with_clock(run.sockets[index].clock.clone());
            tasks.spawn(self.clone().socket(run.clone(), index, grant, (sound, stop), options));
        }
        let ear1 = self.ear1.clone();
        self.ear1.runs.lock().unwrap().push(tokio::spawn(async move { ear1.report(granted.id, tasks.join_all().await).await }));
        run
    }

    /// One stream from its start to its end. Gives its usage, and what went wrong.
    async fn socket(self, run: Arc<Run>, index: usize, grant: Grant, (sound, stop): (UnboundedReceiver<Vec<u8>>, watch::Receiver<bool>), options: SessionOptions) -> (SessionUsage, Option<String>) {
        let (channel, serial) = (run.sockets[index].channel, run.serial);
        let ear = Arc::new(self.heard.ear(channel, serial));
        let hear = {
            let (start, run, ear, has_started) = (self.clone(), run.clone(), ear.clone(), AtomicBool::new(false));
            move |event: SttEvent| start.hears(&run, index, &ear, &has_started, event)
        };
        let mut usage = SessionUsage::default();
        let ended = run_session_into(grant, sound, stop, hear, options, &mut usage).await;
        let is_the_streams = run.socket_ended();
        run.chain.seams.ended(channel, serial);
        // What it had not finished goes to the next stream, and what it had is a turn of its own.
        if run.chain.is_current(serial)
            && let Some(half) = ear.heard_again()
        {
            keep(&mut self.ear1.captions.lock().unwrap(), channel, &half);
        }
        ear.ended(is_the_streams && (ended.is_err() || usage.unheard));
        if is_the_streams {
            let _ = self.ear1.news.send((self.n, News::Ended(ended.clone())));
        }
        (usage, ended.err())
    }

    /// What a stream says, on its way to the captions and to the record of the call.
    fn hears(&self, run: &Run, index: usize, ear: &Ear, has_started: &AtomicBool, event: SttEvent) {
        let socket = &run.sockets[index];
        let channel = socket.channel;
        match &event {
            SttEvent::Started => {
                let all = (!has_started.swap(true, Ordering::SeqCst)).then(|| run.socket_started()).and_then(|news| match news {
                    StartNews::All => Some(true),
                    StartNews::Some => Some(false),
                    StartNews::Quiet => None,
                });
                if let Some(all) = all {
                    let _ = self.ear1.news.send((self.n, News::Started { all }));
                }
            }
            SttEvent::Error(_) => return,
            SttEvent::Line(_) | SttEvent::Translated { .. } => return ear.words(event, socket.timeline.get().0, socket.moved_on(), Instant::now()),
            SttEvent::Partial { .. } if socket.moved_on() => return,
            _ => {}
        }
        let (base_ms, since) = socket.timeline.get();
        let caption = caption_event(channel, (base_ms, since), &event);
        let part = ear.part(caption.as_ref(), base_ms + since.elapsed().as_millis() as u64);
        let said = caption.as_ref().and_then(Said::of).map(|said| said.with(part.as_ref()));
        run.chain.seams.hear(channel, run.serial, said, Instant::now(), |treat| {
            let Some(caption) = caption else { return };
            let became = became(&mut self.ear1.captions.lock().unwrap(), channel, &caption, treat.kept(&caption));
            if let Some(part) = part {
                ear.became(part, &treat, &became, socket.moved_on(), Instant::now());
            }
        });
        // What is finished is never heard again.
        match &event {
            SttEvent::Final { end_ms: Some(end), .. } => self.kept.finished(channel, base_ms + end),
            SttEvent::Final { .. } => self.kept.finished_before_the_pause(channel),
            _ => {}
        }
        if let Some(to) = ear.finished_to() {
            self.kept.finished(channel, to);
        }
    }
}

/// What the change of streams asks of the app (`stt::AppOpener`).
impl Opener for Start {
    fn open_next(&self, run: &Arc<Run>) -> BoxFuture<'static, Result<Arc<Run>, String>> {
        let (start, chain) = (self.clone(), run.chain.clone());
        Box::pin(async move {
            let asked_at = Instant::now();
            Ok(start.run(start.grants().await?, chain, None, asked_at))
        })
    }

    fn list(&self, run: &Run, next: &Arc<Run>) -> bool {
        self.ear1.with_live(&run.chain, |live| live.runs.push(next.clone()))
    }

    fn unlist(&self, run: &Run) {
        self.ear1.with_live(&run.chain, |live| live.runs.retain(|listed| listed.serial != run.serial));
    }
}

/// The caption path of the app without its windows (`on_caption`, `keep_cut_half`).
fn keep(captions: &mut CaptionBuffer, channel: Channel, words: &Words) -> Heard {
    let turn = FinalTurn { wall_ms: words.end_ms, channel, text: words.text.clone(), start_ms: words.start_ms, end_ms: words.end_ms };
    captions.push_heard("call", turn, |_| [None, None])
}

fn became(captions: &mut CaptionBuffer, channel: Channel, caption: &CaptionEvent, said: Option<Said>) -> Became {
    let (mut heard, mut partial) = (Heard::Kept, None);
    match caption {
        CaptionEvent::Partial { text, .. } => partial = Some(captions.gate.partial(channel, text)),
        CaptionEvent::Final { text, .. } => {
            if let Some(Said::Final(words)) = &said {
                heard = keep(captions, channel, words);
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

// ---- what the app knows of its recording -----------------------------------------------------------------------------

struct TheApp {
    recording: Arc<str>,
    reads: String,
    speaks: String,
    /// When the first sample was said. The recording and the streams count from there.
    began: OnceLock<Instant>,
    /// When somebody last looked at the clock, and for how long the computer has slept since the beginning.
    looked: Mutex<Option<(Instant, Duration)>>,
    captions: Mutex<HowCaptionsAre>,
    over: OnceLock<()>,
}

impl TheApp {
    /// `recording:state` of the app: the record of the call hears of it.
    fn captions_are(&self, now: HowCaptionsAre, door: &Door) {
        *self.captions.lock().unwrap() = now;
        if let Some(recorded) = self.recorded() {
            door.put(Order::Recorded(Some(recorded), self.time()));
        }
    }

    /// STAND-IN for a computer that sleeps: the whole program was stopped. A Mac's `Instant` stands still in a sleep; here it
    /// goes on, so the first one to look at it afterwards, whoever that is, takes the sleep out. The tape looks at each packet.
    /// How long the call lasts: awake, and asleep.
    fn clock(&self) -> Reading {
        let mut looked = self.looked.lock().unwrap();
        let now = Instant::now();
        let Some(began) = self.began.get() else { return Reading::default() };
        let (last, mut slept) = looked.unwrap_or((now, Duration::ZERO));
        let gap = now - last;
        if gap > ASLEEP && self.over.get().is_none() {
            slept += gap;
        }
        *looked = Some((now, slept));
        let ns = |long: Duration| long.as_nanos() as u64;
        Reading { awake_ns: ns((now - *began).saturating_sub(slept)), asleep_ns: ns(slept) }
    }

    fn elapsed_ms(&self) -> u64 {
        self.clock().awake_ns / 1_000_000
    }

    fn time(&self) -> Time {
        Time::of(self.clock())
    }

    fn recorded(&self) -> Option<Recorded> {
        (self.began.get().is_some() && self.over.get().is_none()).then(|| Recorded {
            recording: self.recording.clone(),
            paused: false,
            elapsed_ms: self.elapsed_ms(),
            captions: *self.captions.lock().unwrap(),
            app: None,
            reads: self.reads.clone(),
            speaks: Some(self.speaks.clone()),
            with: None,
            keeps_nothing: false,
        })
    }
}

/// The recorder's clock. The computer only seems to sleep (see [`TheApp::clock`]): by its own clock it was awake, and the recorder
/// would give the captions a minute of silence that never was, when it looks before the next packet comes.
struct ItsClock(Arc<TheApp>);

impl SleepClock for ItsClock {
    fn read(&self) -> Reading {
        self.0.clock()
    }
}

/// What a call's way to the relay asks of the app (`madad::call::Here`), as `hearing::app::App` answers it.
struct TheCall {
    app: Arc<TheApp>,
    api: ApiClient,
    /// What the app knows of the file of the call at the server.
    choice: Arc<Mutex<Choice>>,
    session: String,
    relay: String,
    folder: PathBuf,
    link: RecorderLink,
    /// The line of the sound while it is recorded: a voice that is switched off is said in it.
    line: Mutex<Option<blocking::Sender<AudioChunk>>>,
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

    fn ticket(&self, session: String, person: Picked) -> BoxFuture<'static, Result<RelayGrant, NoTicket>> {
        let (api, relay, choice) = (self.api.clone(), self.relay.clone(), self.choice.clone());
        // The server gives a ticket only for a language that is open, so it hears the ones of this call, as from the app.
        let pair = Pair { reads: self.app.reads.clone(), speaks: Some(self.app.speaks.clone()) };
        choice.lock().unwrap().speak(Some(spoken(&pair, None)));
        Box::pin(async move {
            let grant = ticket(&api, &session, &person, &choice, vec![]).await?;
            // The server knows its relay by a public name and a pinned key; this one is on 127.0.0.1.
            Ok(RelayGrant { url: format!("ws://{relay}/v1/call"), ..grant })
        })
    }

    fn listen(&self, _recording: &str, side: Channel, sink: Option<CheckSink>) {
        self.link.checks.lock().unwrap()[side.index()] = sink;
        self.link.live_version.fetch_add(1, Ordering::SeqCst);
    }

    fn quiet(&self, _recording: &str, side: Channel, quiet: bool) {
        if let Some(line) = &*self.line.lock().unwrap() {
            line.send(quiet_marker(side, quiet)).unwrap();
        }
    }

    fn folder(&self, _recording: &str) -> Option<PathBuf> {
        Some(self.folder.clone())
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
    /// While the recording stands still: since when the last message is there.
    still: Mutex<Option<Instant>>,
    /// Told the call's name with its first message.
    began: Mutex<Option<oneshot::Sender<String>>>,
    closed: Mutex<Option<oneshot::Sender<()>>>,
}

impl Window {
    fn new(plan: &Plan) -> (Self, oneshot::Receiver<String>, oneshot::Receiver<()>) {
        let file = std::fs::File::create(&plan.messages).unwrap();
        let ((began, begins), (closed, waits)) = (oneshot::channel(), oneshot::channel());
        (Self { file, still: Mutex::default(), began: Mutex::new(Some(began)), closed: Mutex::new(Some(closed)) }, begins, waits)
    }
}

/// A window that opens when the call is over: what it gets is the record of the call as it is kept.
struct Late(std::fs::File);

impl Reader for Late {
    fn is_there(&self) -> bool {
        true
    }

    fn give(&self, message: &Message) -> bool {
        writeln!(&self.0, "{}", message.json).unwrap();
        true
    }
}

impl Reader for Window {
    fn is_there(&self) -> bool {
        true
    }

    fn give(&self, message: &Message) -> bool {
        let state = (message.kind == "call.state").then(|| serde_json::from_str::<Value>(&message.json).unwrap()["data"]["state"].take());
        let mut still = self.still.lock().unwrap();
        // The recording clock says nothing of this time, so the saved call says it beside the message.
        let waited = still.map_or(0, |since| since.elapsed().as_millis());
        let row = if waited == 0 { message.json.to_string() } else { message.json.replacen(r#","type":"#, &format!(r#","wait_ms":{waited},"type":"#), 1) };
        writeln!(&self.file, "{row}").unwrap();
        let stands = state.as_ref().map_or(still.is_some(), |state| state == "paused" || state == "after");
        *still = stands.then(Instant::now);
        drop(still);
        if let Some(began) = self.began.lock().unwrap().take() {
            let _ = began.send(serde_json::from_str::<Value>(&message.json).unwrap()["call"].as_str().unwrap().into());
        }
        if state.is_some_and(|state| state == "ended")
            && let Some(closed) = self.closed.lock().unwrap().take()
        {
            let _ = closed.send(());
        }
        true
    }
}
