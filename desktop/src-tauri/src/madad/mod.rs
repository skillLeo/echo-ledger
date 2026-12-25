//! The record of the call for the new call window (docs/MADAD_CONTRACT.md). What ear 1 hears and what the recording does
//! goes in; numbered messages come out, the same for every window that follows. The rules are a crate of their own,
//! services/madad-record; here they are only joined to the app:
//!
//! - [`desk`]: the worker, one thread with the record of the call that is recorded.
//! - [`door`]: the queue into it. Nobody who puts something in waits, so the recording never does.
//! - [`recorded`]: what the app records, as the state of a call.
//! - [`apart`]: a fault in the record ends the record, never the app or the recording.
//! - [`hear`]: "Hear it", the sound of a proof.
//! - [`relay`]: what a record needs of a relay. [`link`] is that for the real one: messages and jobs out, results in.
//! - [`piece`]: an older line that is heard again, out of this app's own recording.
//! - [`call`]: where the second hearing of a call starts and ends: ticket, connection, sound and link.
//!
//! With the switch off ([`FLAG`]) nothing of this is there: no thread, no queue, nobody listens, and both commands do
//! nothing.
//!
//! **Before the switch goes on for anybody**, `facts::certain` and `facts::believable` in services/madad-record have to be
//! real. Today both say yes to everything, so a wrong translation of a model would count as checked.

pub mod apart;
pub mod call;
pub mod desk;
pub mod door;
pub mod hear;
pub mod link;
pub mod piece;
pub mod recorded;
pub mod relay;

use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex, MutexGuard};
use std::time::{Duration, Instant};

use madad_record::output::Message;
use madad_record::record::Captions;
use tauri::ipc::{Channel, InvokeResponseBody};
use tauri::{AppHandle, Emitter, EventId, Listener, Manager, WebviewWindow};
use tokio::sync::mpsc::UnboundedReceiver;

use crate::audio::RecordingMode;
use crate::audio::sleep::{SleepClock, SystemClock};
use crate::detect::classify::SourceApp;
use crate::hearing::app::App;
use crate::stt::one_stream::{Feature, Shown};
use call::Calls;
use desk::Desk;
use door::{Door, Order, Reader, Told};
use recorded::{Recorded, Time};

/// The switch of the call window: its record is there exactly as long as the window can be.
pub const FLAG: &str = "md_window";

/// What is there while the switch is on.
struct Runs {
    door: Door,
    calls: Arc<Calls>,
    listens: EventId,
}

static RUNS: Mutex<Option<Runs>> = Mutex::new(None);

fn runs() -> MutexGuard<'static, Option<Runs>> {
    RUNS.lock().unwrap_or_else(|p| p.into_inner())
}

/// Follows the switch, at the app's start and whenever it changes (`ui_flags::announce`). This is the only place where the
/// worker starts.
pub fn follow_flag(app: &AppHandle, on: bool) {
    let mut runs = runs();
    if on == runs.is_some() {
        return;
    }
    if let Some(ran) = runs.take() {
        app.unlisten(ran.listens);
        ran.door.put(Order::Stop);
        ran.calls.end_all();
        return;
    }
    let looks = app.clone();
    let calls = Calls::new(
        Arc::new(App(app.clone())),
        tauri::async_runtime::handle().inner().clone(),
    );
    let desk = Desk::new(calls.links(), Box::new(move || recorded_now(&looks)), wall);
    let door = match desk::start(desk, time) {
        Ok(door) => door,
        // Tried again with the next change of the flags; the recording and today's captions know nothing of it.
        Err(e) => {
            return eprintln!(
                "[echoledger] the record of calls could not start: {:?}",
                e.kind()
            );
        }
    };
    calls.joined(door.clone());
    // Ear 1 joins here with one line, once `stt::heard` is there and `door::Told` is its `Told`:
    // tauri::async_runtime::spawn(pass_on(crate::stt::heard::ears().listen(), door.clone()));
    let (tells, to) = (app.clone(), door.clone());
    let listens = app.listen_any("recording:state", move |_| {
        if let Some(recorded) = recorded_now(&tells) {
            hear::recorded(recorded.as_ref().map(|call| &*call.recording));
            to.put(Order::Recorded(recorded, time()));
        }
    });
    *runs = Some(Runs { door, calls, listens });
}

/// The app quits. A call that still runs is ended at the relay; its recording is kept as always.
pub fn app_ends() {
    const WAIT: Duration = Duration::from_millis(500);
    let ran = runs().take();
    if let Some(ran) = ran {
        ran.calls.goodbye(WAIT);
    }
}

/// A sign-in ends: the person signs out, or somebody signs in. The ticket of a call that runs belongs to it, so the second
/// hearing of that call is over at once. Its recording and its captions go on.
pub fn sign_in_ends() {
    let calls = runs().as_ref().map(|runs| runs.calls.clone());
    if let Some(calls) = calls {
        calls.end_all();
    }
}

/// Ear 1's words go to the worker for as long as both are there.
pub async fn pass_on(mut heard: UnboundedReceiver<Told>, door: Door) {
    while let Some(told) = heard.recv().await {
        if !door.put(Order::Heard(told)) {
            return;
        }
    }
}

/// The call the app records now, `Some(None)` when it records none; `None` while a voice note is saved because a call
/// starts. It is what `recording:state` is made of, read again: only what is needed here, and a few short locks.
fn recorded_now(app: &AppHandle) -> Option<Option<Recorded>> {
    let state = app.state::<crate::AppState>();
    if state.recording_switch.load(Ordering::SeqCst) {
        return None;
    }
    let info = state
        .capture
        .info()
        .filter(|info| info.mode == RecordingMode::Call);
    // Both are read one after the other: a recording that ended in between is over.
    let Some((info, moment)) = info
        .zip(state.capture.moment())
        .filter(|(info, moment)| info.client_ref == moment.recording)
    else {
        return Some(None);
    };
    let with = crate::pending::running_caller_name(
        state
            .recording_caller
            .lock()
            .unwrap_or_else(|p| p.into_inner())
            .as_ref(),
        &info.client_ref,
    );
    Some(Some(Recorded {
        paused: state.capture.is_paused(),
        elapsed_ms: moment.elapsed_ms,
        captions: captions(state.stream.shown(Feature::Captions)),
        app: SourceApp::from_wire(&info.source_app).map(|app| app.label().to_string()),
        reads: crate::words::language(),
        speaks: state.recording_language(&info.client_ref),
        with,
        recording: info.client_ref.into(),
    }))
}

/// How the captions are, in the contract's words. The first moments, while they connect, are not a fault.
fn captions(shown: Shown) -> Captions {
    match shown {
        Shown::Connecting | Shown::Live => Captions::On,
        Shown::Starting | Shown::Reconnecting => Captions::Reconnecting,
        Shown::Off | Shown::Unavailable => Captions::Off,
    }
}

fn time() -> Time {
    let read = SystemClock.read();
    Time {
        steady_ms: read.awake_ns.saturating_add(read.asleep_ns) / 1_000_000,
        at: Instant::now(),
    }
}

fn wall() -> String {
    chrono::Local::now().to_rfc3339_opts(chrono::SecondsFormat::Millis, false)
}

/// A window of the app that follows.
struct Page {
    app: AppHandle,
    label: String,
    channel: Channel<InvokeResponseBody>,
}

impl Reader for Page {
    fn is_there(&self) -> bool {
        self.app.get_webview_window(&self.label).is_some()
    }

    fn give(&self, message: &Message) -> bool {
        // The channel itself says nothing when its window is gone.
        self.is_there()
            && self
                .channel
                .send(InvokeResponseBody::Json(message.json.to_string()))
                .is_ok()
    }
}

/// The window follows the call (contract, section 8): first every message from number `from` on, or a snapshot with the
/// newest `lines` lines, then everything that comes, in order, without a gap and never twice. Asked again, the new channel
/// takes the place of the old one.
#[tauri::command]
pub fn madad_follow(
    window: WebviewWindow,
    from: Option<u64>,
    lines: Option<usize>,
    channel: Channel<InvokeResponseBody>,
) {
    if let Some(runs) = &*runs() {
        let (app, label) = (window.app_handle().clone(), window.label().to_string());
        runs.door.put(Order::Follow {
            label: label.clone(),
            from,
            lines,
            reader: Box::new(Page {
                app,
                label,
                channel,
            }),
        });
    }
}

/// Whether every finished line of the call can be heard again, not only the last ones.
static OLDER: AtomicBool = AtomicBool::new(false);

/// The windows are told when that changes. It is a thing of this app and not of the call, so it is no message of the stream.
pub fn hears_older(app: &AppHandle, can: bool) {
    if OLDER.swap(can, Ordering::SeqCst) != can {
        let _ = app.emit("madad:older", can);
    }
}

/// How it is now, for a window that just opened. After that `madad:older` says it.
#[tauri::command]
pub fn madad_hears_older() -> bool {
    OLDER.load(Ordering::SeqCst)
}

/// What the user does in a window (contract, section 7). It has no answer: what changes comes as messages.
#[tauri::command]
pub fn madad_command(command: UserCommand) {
    if let (Some(runs), UserCommand { v: 1, command }) = (&*runs(), command) {
        runs.door.put(Order::Command(command));
    }
}

/// `{"v": 1, "command": "fact.pick", "command_id": "k-81", "call": "c_7f3k", "data": {...}}`
#[derive(serde::Deserialize)]
pub struct UserCommand {
    v: u32,
    #[serde(flatten)]
    command: madad_record::input::Command,
}
