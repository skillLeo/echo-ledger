//! The record of the call for the new call window (docs/MADAD_CONTRACT.md). What ear 1 hears and what the recording does
//! goes in; numbered messages come out, the same for every window that follows. The rules are a crate of their own,
//! services/madad-record; here they are only joined to the app:
//!
//! - [`desk`]: the worker, one thread with the record of the call that is recorded.
//! - [`door`]: the queue into it. Nobody who puts something in waits, so the recording never does.
//! - [`recorded`]: what the app records, as the state of a call.
//! - [`apart`]: a fault in the record ends the record, never the app or the recording.
//! - [`last_records`]: the lines of a call that is over, until its recording is on the server and they are too.
//! - [`relay`]: what a record needs of a relay. [`link`] is that for the real one: messages and jobs out, results in.
//! - [`piece`]: an older line that is heard again, out of this app's own recording.
//! - [`call`]: where the second hearing of a call starts and ends: ticket, connection, sound and link.
//! - [`hear`]: "Hear it", the sound of a proof.
//! - [`after`]: what the pages before and after a call ask the server for, and who the call is with.
//! - [`filing`]: the call is saved in that person's file.
//! - [`names`]: "Add this name" on a word of the captions.
//! - [`languages`]: another language in the middle of a call.
//! - [`page_window`]: Check and Send of one call in a window of its own.
//! - [`share_card`]: the card of an agreement on its way to the other side.
//!
//! With the switch off ([`FLAG`]) nothing of this is there: no thread, no queue, nobody listens, and both commands do
//! nothing.
//!
//! **Before the switch goes on for anybody**, `facts::certain` and `facts::believable` in services/madad-record have to be
//! real. Today both say yes to everything, so a wrong translation of a model would count as checked.

pub mod after;
pub mod apart;
pub mod call;
pub mod desk;
pub mod door;
pub mod filing;
pub mod hear;
pub mod languages;
pub mod last_records;
pub mod link;
pub mod names;
pub mod page_window;
pub mod piece;
pub mod recorded;
pub mod relay;
pub mod share_card;
pub mod speak;
pub mod speaks;
pub mod what_now;

use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex, MutexGuard};
use std::time::Duration;

use madad_record::output::Message;
use madad_record::record::Captions;
use tauri::ipc::{Channel, InvokeResponseBody};
use tauri::{AppHandle, Emitter, EventId, Listener, Manager, WebviewWindow};
use tokio::sync::mpsc::UnboundedReceiver;

use crate::audio::RecordingMode;
use crate::audio::sleep::{SleepClock, SystemClock};
use crate::audio::types::Channel as Side;
use crate::detect::classify::SourceApp;
use crate::error::{AppError, AppResult};
use crate::hearing::app::App;
use crate::stt::heard::ears;
use crate::stt::one_stream::{Feature, Shown};
use call::Calls;
use desk::Desk;
use door::{Door, Order, Reader, Told};
use recorded::{Recorded, Time};
use speaks::Watch;

/// The switch of the call window: its record is there exactly as long as the window can be.
pub const FLAG: &str = "md_window";

/// What is there while the switch is on.
struct Runs {
    door: Door,
    calls: Arc<Calls>,
    languages: Arc<languages::Changes>,
    listens: EventId,
}

static RUNS: Mutex<Option<Runs>> = Mutex::new(None);

fn runs() -> MutexGuard<'static, Option<Runs>> {
    RUNS.lock().unwrap_or_else(|p| p.into_inner())
}

/// Whether the switch is on.
pub fn is_on() -> bool {
    runs().is_some()
}

/// Follows the switch, at the app's start, whenever it changes (`ui_flags::announce`), and when a window asks. This is the
/// only place where the worker starts.
pub fn follow_flag(app: &AppHandle, on: bool) {
    let on = on || crate::smoke::stands::made_up_call_runs();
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
    let (looks, keeps) = (app.clone(), app.clone());
    let calls = Calls::new(
        Arc::new(App(app.clone(), Arc::default())),
        tauri::async_runtime::handle().inner().clone(),
    );
    let (links, records) = (calls.links(), app.clone());
    // Asked for when the record of a call opens, so the recording that runs then is its own.
    let links = Arc::new(move |call: &Arc<str>| {
        hear::named(&records, call);
        after::opens(&records, call);
        links(call)
    });
    let desk = Desk::new(links, Box::new(move || recorded_now(&looks)), wall).keeps(Box::new(
        move |last| {
            let kept = last_records::here(&keeps.state::<crate::AppState>().data_dir);
            last_records::keep_apart(kept, last);
        },
    ));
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
    let languages = languages::Changes::new(Arc::new(App(app.clone(), Arc::default())));
    let watch = Watch::new(languages.clone());
    hears(&door, move |told| watch.hears(told));
    let (tells, to) = (app.clone(), door.clone());
    let listens = app.listen_any("recording:state", move |_| {
        tell(&tells, &to);
    });
    *runs = Some(Runs {
        door,
        calls,
        languages,
        listens,
    });
}

/// Who changes the languages of a call. `None`: the switch is off.
fn changes() -> Option<Arc<languages::Changes>> {
    runs().as_ref().map(|runs| runs.languages.clone())
}

/// The languages of the call that runs are known better, and its state shows nothing new: the server hears of them at once.
pub fn languages_known() {
    let calls = runs().as_ref().map(|runs| runs.calls.clone());
    if let Some(calls) = calls {
        calls.languages_known();
    }
}

/// Other streams hear the call that runs than before. Only some of them name the language of a line, and without that nobody
/// knows what is spoken ([`call::Here::names_language`]). On its own: whoever says so may hold what is asked here.
pub fn others_hear() {
    if runs().is_some() {
        tauri::async_runtime::spawn(async { languages_known() });
    }
}

/// Our user picked the language of the call with the button of the captions: the live engine and the server hear of it at once.
pub fn language_picked() {
    let calls = runs().as_ref().map(|runs| runs.calls.clone());
    if let Some(calls) = calls {
        calls.language_picked();
    }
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
    hear::forget();
    after::forget();
    filing::forget();
    share_card::forget();
    crate::overlay::call::sign_in_ends();
    let calls = runs().as_ref().map(|runs| runs.calls.clone());
    if let Some(calls) = calls {
        calls.end_all();
    }
}

/// From here on ear 1 speaks to the worker behind `door`. It has one listener: a worker from before gets nothing more.
fn hears(door: &Door, sees: impl Fn(&Told) + Send + 'static) {
    tauri::async_runtime::spawn(pass_on(ears().listen(), door.clone(), sees));
}

/// Ear 1's words go to the worker for as long as both are there. `sees` them on their way, and holds nothing up.
pub async fn pass_on(mut heard: UnboundedReceiver<Told>, door: Door, sees: impl Fn(&Told)) {
    while let Some(told) = heard.recv().await {
        sees(&told);
        if !door.put(Order::Heard(told)) {
            return;
        }
    }
}

/// A line of the made-up call (`smoke::stands`): the way of ear 1's words.
pub fn made_up_words(told: Told) {
    if let Some(runs) = &*runs() {
        runs.door.put(Order::Heard(told));
    }
}

/// Something our user does in the made-up call (`smoke::changes`).
pub fn made_up_order(order: Order) {
    if let Some(runs) = &*runs() {
        runs.door.put(order);
    }
}

/// Follows the made-up call beside its window (`smoke::words`).
pub fn made_up_reader(label: &str, reader: Box<dyn Reader>) {
    if let Some(runs) = &*runs() {
        let label = label.to_string();
        runs.door.put(Order::Follow {
            label,
            from: None,
            lines: Some(0),
            reader,
        });
    }
}

/// The call the app records now, `Some(None)` when it records none; `None` while a voice note is saved because a call
/// starts. It is what `recording:state` is made of, read again: only what is needed here, and a few short locks.
fn recorded_now(app: &AppHandle) -> Option<Option<Recorded>> {
    if let Some(made_up) = crate::smoke::stands::made_up_recording() {
        return Some(Some(made_up));
    }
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
    let with = crate::pending::running_caller_name(crate::actions::caller_here(&state, &info.client_ref));
    Some(Some(Recorded {
        paused: state.capture.is_paused(),
        elapsed_ms: moment.elapsed_ms,
        captions: captions(state.stream.shown(Feature::Captions)),
        app: SourceApp::from_wire(&info.source_app).map(|app| app.label().to_string()),
        reads: languages::reads(&info.client_ref),
        speaks: state.call_language(&info.client_ref),
        with,
        recording: info.client_ref.into(),
        keeps_nothing: false,
    }))
}

/// The call that is read only now (`read_only`), while nothing is recorded.
fn read_now(app: &AppHandle) -> Option<Recorded> {
    let read = crate::read_only::app::now(app)?;
    let reads = languages::reads(&read.name);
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
        reads,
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

/// The worker hears how the call is now, recorded or read only.
fn tell(app: &AppHandle, door: &Door) {
    // The time comes first, so what is read is never older than it says.
    let at = time();
    if let Some(recorded) = recorded_now(app) {
        door.put(Order::Recorded(recorded, at));
    }
}

/// How the captions are, in the contract's words. The first moments, while they connect, are not a fault.
fn captions(shown: Shown) -> Captions {
    match shown {
        Shown::Connecting | Shown::Live => Captions::On,
        Shown::Starting | Shown::NoRoom | Shown::Reconnecting => Captions::Reconnecting,
        Shown::Off | Shown::Unavailable => Captions::Off,
    }
}

fn time() -> Time {
    Time::of(SystemClock.read())
}

fn wall() -> String {
    chrono::Local::now().to_rfc3339_opts(chrono::SecondsFormat::Millis, false)
}

/// A window of the app that follows.
struct Page {
    /// The channel itself says nothing when its window is gone.
    window: Box<dyn Fn() -> bool + Send>,
    channel: Channel<InvokeResponseBody>,
}

impl Page {
    fn of(window: &WebviewWindow, channel: Channel<InvokeResponseBody>) -> Self {
        let (app, label) = (window.app_handle().clone(), window.label().to_string());
        Self {
            window: Box::new(move || app.get_webview_window(&label).is_some()),
            channel,
        }
    }
}

impl Reader for Page {
    fn is_there(&self) -> bool {
        (self.window)()
    }

    fn give(&self, message: &Message) -> bool {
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
    // A window can be faster than the news of the switch that opened it. It asks only once.
    let app = window.app_handle();
    follow_flag(
        app,
        crate::ui_flags::cached(&app.state::<crate::AppState>()).is_on(FLAG),
    );
    if let Some(runs) = &*runs() {
        runs.door.put(Order::Follow {
            label: window.label().to_string(),
            from,
            lines,
            reader: Box::new(Page::of(&window, channel)),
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
    if let (Some(runs), Some(order)) = (&*runs(), order_of(command)) {
        runs.door.put(order);
    }
}

/// One of the two voices of a call, as the window names them.
#[derive(Clone, Copy, serde::Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Voice {
    Me,
    Them,
}

/// Which voices the person switched off in the call that runs: they are recorded, and neither written nor checked.
#[derive(Debug, Default, PartialEq, Eq, serde::Serialize)]
pub struct VoicesOff {
    me: bool,
    them: bool,
}

/// "Your voice" and "Their voice" in the bottom bar. Without a `voice` it only says how it is. The switch belongs to the
/// call that runs, recorded or only read: the next one starts with both voices.
#[tauri::command]
pub fn madad_voice(window: WebviewWindow, voice: Option<Voice>, off: bool) -> AppResult<VoicesOff> {
    after::asks(&window)?;
    let calls = runs().as_ref().map(|runs| runs.calls.clone());
    if let Some(voice) = voice {
        let side = match voice {
            Voice::Me => Side::Mic,
            Voice::Them => Side::System,
        };
        let turned = calls.as_ref().is_some_and(|calls| calls.mute(side, off))
            || crate::read_only::app::mute(window.app_handle(), side, off);
        if !turned {
            return Err(AppError::msg("No recording is running."));
        }
        if side == Side::System {
            *theirs_off() = recording_now(window.app_handle()).filter(|_| off);
        }
    }
    let off = voices_off(window.app_handle());
    Ok(VoicesOff { me: off[Side::Mic.index()], them: off[Side::System.index()] })
}

/// Which voices are off in the call that runs, recorded or only read.
fn voices_off(app: &AppHandle) -> [bool; 2] {
    let calls = runs().as_ref().map(|runs| runs.calls.clone());
    crate::read_only::app::muted(app)
        .or_else(|| calls.map(|calls| calls.muted()))
        .unwrap_or_default()
}

/// The recording in which "Their voice" is off. It stands beside [`RUNS`]: with the window's switch gone in the middle of a
/// call nobody turned the voice on again.
static THEIRS_OFF: Mutex<Option<String>> = Mutex::new(None);

fn theirs_off() -> MutexGuard<'static, Option<String>> {
    THEIRS_OFF.lock().unwrap_or_else(|p| p.into_inner())
}

fn recording_now(app: &AppHandle) -> Option<String> {
    app.try_state::<crate::AppState>()?.capture.info().map(|info| info.client_ref)
}

/// Whether "Their voice" is off in the recording that runs, from the press on until it is on again or the recording is over.
/// Whatever else hears them on this computer asks here before anything leaves.
pub fn their_voice_off(app: &AppHandle) -> bool {
    if let Some(off) = crate::read_only::app::muted(app) {
        return off[Side::System.index()];
    }
    let off = theirs_off().clone();
    is_off(off, || recording_now(app))
}

/// Off in one recording is not off in the next (pure).
fn is_off(off: Option<String>, now: impl FnOnce() -> Option<String>) -> bool {
    off.is_some_and(|off| now() == Some(off))
}

/// "Captions" in the bottom bar. The recording goes on either way, and captions that gave up connect again.
#[tauri::command]
pub async fn madad_captions(window: WebviewWindow, on: bool) -> AppResult<()> {
    after::asks(&window)?;
    let app = window.app_handle();
    if !on {
        crate::actions::stop_captions(app);
        // Said at once, not with the next second of the recording.
        crate::actions::emit_recording_state(app);
    } else if app.state::<crate::AppState>().stream.captions_on() {
        crate::actions::retry_captions(app);
    } else {
        crate::actions::start_captions(app).await?;
    }
    Ok(())
}

/// Who the call `call` is with, picked in the app itself ([`after`]): the command a page would send.
fn pick(call: String, file: Option<String>) {
    let data = serde_json::Map::from_iter([("file_id".to_string(), file.into())]);
    let command_id = format!("app-{}", uuid::Uuid::new_v4().simple());
    if let Some(runs) = &*runs() {
        runs.door.put(Order::Command(madad_record::input::Command { command: "file.pick".into(), command_id, call, data }));
    }
}

/// How the people of the call that is recorded as `recording` are spoken to ([`speak`]).
fn spoken_to(recording: String, said: madad_record::input::SpokenTo) {
    if let Some(runs) = &*runs() {
        runs.door.put(Order::SpokenTo { recording: recording.into(), said });
    }
}

/// What the worker gets for it: nothing when it is of a version this app does not know.
fn order_of(command: UserCommand) -> Option<Order> {
    (command.v == 1).then_some(Order::Command(command.command))
}

/// `{"v": 1, "command": "fact.pick", "command_id": "k-81", "call": "c_7f3k", "data": {...}}`
#[derive(serde::Deserialize)]
pub struct UserCommand {
    v: u32,
    #[serde(flatten)]
    command: madad_record::input::Command,
}

#[cfg(test)]
mod tests;
