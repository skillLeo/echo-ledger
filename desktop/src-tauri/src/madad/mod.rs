//! The record of the call for the new call window (docs/MADAD_CONTRACT.md). What ear 1 hears and what the recording does
//! goes in; numbered messages come out, the same for every window that follows. The rules are a crate of their own,
//! services/madad-record; here they are only joined to the app:
//!
//! - [`desk`]: the worker, one thread with the record of the call that is recorded.
//! - [`door`]: the queue into it. Nobody who puts something in waits, so the recording never does.
//! - [`recorded`]: what the app records, as the state of a call.
//! - [`apart`]: a fault in the record ends the record, never the app or the recording.
//! - [`hear`]: "Hear it", the sound of a proof.
//! - [`relay`]: where the relay will be joined. Until then it counts as one that can't be reached.
//!
//! With the switch off ([`FLAG`]) nothing of this is there: no thread, no queue, nobody listens, and both commands do
//! nothing.
//!
//! **Before the switch goes on for anybody**, `facts::certain` and `facts::believable` in services/madad-record have to be
//! real. Today both say yes to everything, so a wrong translation of a model would count as checked.

pub mod apart;
pub mod desk;
pub mod door;
pub mod hear;
pub mod recorded;
pub mod relay;

use std::sync::atomic::Ordering;
use std::sync::{Arc, Mutex, MutexGuard};
use std::time::Instant;

use madad_record::output::Message;
use madad_record::record::Captions;
use tauri::ipc::{Channel, InvokeResponseBody};
use tauri::{AppHandle, EventId, Listener, Manager, WebviewWindow};
use tokio::sync::mpsc::UnboundedReceiver;

use crate::audio::RecordingMode;
use crate::audio::sleep::{SleepClock, SystemClock};
use crate::detect::classify::SourceApp;
use crate::stt::one_stream::{Feature, Shown};
use desk::Desk;
use door::{Door, Order, Reader, Told};
use recorded::{Recorded, Time};

/// The switch of the call window: its record is there exactly as long as the window can be.
pub const FLAG: &str = "md_window";

/// What is there while the switch is on.
struct Runs {
    door: Door,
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
        return;
    }
    let looks = app.clone();
    let desk = Desk::new(
        relay::none(),
        Box::new(move || recorded_now(&looks)),
        wall,
    );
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
    // Ear 1 joins here with one line, once `stt::heard` is there and `door::Told` is its `Told`:
    // tauri::async_runtime::spawn(pass_on(crate::stt::heard::ears().listen(), door.clone()));
    let (tells, to) = (app.clone(), door.clone());
    let listens = app.listen_any("recording:state", move |_| {
        tell(&tells, &to);
    });
    *runs = Some(Runs { door, listens });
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
        return Some(read_now(app));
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
        keeps_nothing: false,
    }))
}

/// The call that is read only now (`read_only`), while nothing is recorded.
fn read_now(app: &AppHandle) -> Option<Recorded> {
    let read = crate::read_only::app::now(app)?;
    Some(Recorded {
        recording: read.name.into(),
        paused: read.paused,
        elapsed_ms: read.elapsed_ms,
        captions: if read.captions {
            Captions::On
        } else {
            Captions::Reconnecting
        },
        app: None,
        reads: crate::words::language(),
        speaks: app
            .state::<crate::AppState>()
            .settings()
            .transcription_language,
        with: None,
        keeps_nothing: true,
    })
}

/// Something about the call that is read only changed: no `recording:state` tells of it.
pub fn look_again(app: &AppHandle) {
    let Some(door) = runs().as_ref().map(|runs| runs.door.clone()) else {
        return;
    };
    tell(app, &door);
}

/// A call that is read only is the last call for "Hear it" too: it has no files, so nothing of it is heard, and never the
/// sound of the call before it.
fn tell(app: &AppHandle, door: &Door) {
    if let Some(recorded) = recorded_now(app) {
        hear::recorded(recorded.as_ref().map(|call| &*call.recording));
        door.put(Order::Recorded(recorded, time()));
    }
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
