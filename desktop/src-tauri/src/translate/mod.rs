//! Live Translate on the desktop (v1.3, plan B6): one app's sound (WASAPI process loopback that includes the app's
//! process tree: a game, or a browser with all its tabs) → speech gate → Soniox real-time with a 10-minute key from
//! the server → the "translate" overlay window (click-through while locked, topmost, never focused). Windows first;
//! exclusive-fullscreen games hide every overlay, so the UI says borderless or windowed. Nothing is stored. Every key
//! gets one usage report, Live Translate's own (API 2.0.0-bx): the time its stream was open, 0 ms for one never used.

pub mod gate;
pub mod players;
pub mod protocol;

use std::sync::atomic::{AtomicBool, AtomicU64, Ordering};
use std::sync::{Arc, Mutex, OnceLock};
use std::time::{Duration, Instant};

use futures_util::{SinkExt, StreamExt};
use serde::{Deserialize, Serialize};
use tauri::{AppHandle, Emitter, Manager};
use tokio::sync::{Notify, mpsc};
use tokio_tungstenite::tungstenite::Message;

use self::gate::{FRAME_SAMPLES, SpeechGate};
use self::protocol::{LiveTranslateToken, Speed};
use crate::net::models::UsageReport;
use crate::net::uploader::{UsageSink, UsageStep};

/// Overlay window label (main.tsx routes it to the translate view).
pub const WINDOW: &str = "translate";
/// The feed event the overlay listens to.
pub const FEED_EVENT: &str = "translate-feed";
/// 30 s without speech closes the stream (Soniox bills open time); the next word opens it again.
const REST_AFTER_FRAMES: u32 = 300;
const KEEPALIVE_EVERY: Duration = Duration::from_secs(10);
const TAIL_CHARS: usize = 600;

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum Mode {
    Game,
    Watch,
}

impl Mode {
    pub fn key(self) -> &'static str {
        match self {
            Mode::Game => "game",
            Mode::Watch => "watch",
        }
    }

    /// The use case its usage reports name (`POST /api/usage`).
    pub fn use_case(self) -> &'static str {
        match self {
            Mode::Game => "game_translate",
            Mode::Watch => "watch_translate",
        }
    }
}

/// What the overlay shows (and the main window's status line).
#[derive(Debug, Clone, Default, Serialize, PartialEq)]
pub struct Feed {
    pub mode: Option<Mode>,
    pub app: String,
    pub text: String,
    pub partial: String,
    pub original: String,
    pub status: String,
    pub notice: Option<String>,
    pub locked: bool,
    pub hidden: bool,
    /// The keys that show it again and that lock or move it, as this system writes them (⌘⇧H, Ctrl+Shift+H): hidden,
    /// the window still says it is listening, and how to bring it back.
    pub hide_keys: String,
    pub lock_keys: String,
}

/// The keys of a Live Translate action as this system writes them, tight for the small window: "⌘⇧H", "Ctrl+Shift+H".
pub fn keys(action: crate::shortcuts::Action, macos: bool) -> String {
    action.default_accelerator().map(|a| crate::shortcuts::label(a, macos).replace(" + ", "+")).unwrap_or_default()
}

/// `translate_start`: which app (pid and name), Game or Watch, the language to write in, the languages people speak
/// (hints; empty = any) and the speed preset.
#[derive(Debug, Clone, Deserialize)]
pub struct StartRequest {
    pub pid: u32,
    pub name: String,
    pub mode: Mode,
    pub target: String,
    #[serde(default)]
    pub hints: Vec<String>,
    #[serde(default)]
    pub speed: Speed,
}

/// An app playing sound now.
#[derive(Debug, Clone, Serialize)]
pub struct TranslateApp {
    pub pid: u32,
    pub name: String,
}

struct Running {
    stop: Arc<AtomicBool>,
    /// Signalled once `stop` is set (Stop, the window going, the capture's own end): wakes the session out of a
    /// connect or a back-off at once ([`unless_stopped`]).
    wake: Arc<Notify>,
    feed: Arc<Mutex<Feed>>,
    /// The window it was started with ([`window_generation`]): only that window's going ends it.
    window: u64,
}

/// Numbers the Live Translate windows built: a session belongs to the window it started with, so a Stop then a quick
/// Start never loses the new session when the old window is destroyed.
static WINDOW_GEN: AtomicU64 = AtomicU64::new(0);
/// The window Stop closed and that is not destroyed yet: a Start waits for it to go instead of using it.
static CLOSING: AtomicU64 = AtomicU64::new(0);

/// A Live Translate window was built: its number.
pub fn window_built() -> u64 {
    WINDOW_GEN.fetch_add(1, Ordering::SeqCst) + 1
}

/// The number of the newest Live Translate window.
pub fn window_generation() -> u64 {
    WINDOW_GEN.load(Ordering::SeqCst)
}

/// The window there now is one Stop closed and is still going.
pub fn window_closing() -> bool {
    let current = window_generation();
    current != 0 && CLOSING.load(Ordering::SeqCst) == current
}

/// Whether window `gone` going ends the session (pure): only the session started with it; none runs, nothing to end.
pub fn gone_ends(session_window: Option<u64>, gone: u64) -> bool {
    session_window == Some(gone)
}

fn running() -> &'static Mutex<Option<Running>> {
    static R: OnceLock<Mutex<Option<Running>>> = OnceLock::new();
    R.get_or_init(|| Mutex::new(None))
}

/// The feed of the session whose capture ended on its own, until Stop (Close) or the next Start: the main window's
/// panel, opened later (closed during a game), still says it ended and why, and its Close takes the window away.
fn last_ended() -> &'static Mutex<Option<Feed>> {
    static E: OnceLock<Mutex<Option<Feed>>> = OnceLock::new();
    E.get_or_init(|| Mutex::new(None))
}

/// The session's own feed as it ended (its capture ended on its own): ended, with the reason, never hidden. Changed
/// under its lock alone, so what the session holds says ended too; the copy returned is kept ([`keep_ended`]) and sent.
fn mark_ended(feed: &Mutex<Feed>, reason: String) -> Feed {
    let mut feed = feed.lock().unwrap_or_else(|p| p.into_inner());
    feed.status = "ended".into();
    feed.notice = Some(reason);
    // Hidden, the window said it was listening: it shows why it stopped instead.
    feed.hidden = false;
    feed.clone()
}

/// Keeps an ended session's feed for the panel ([`current_feed`]) only while no session runs, decided under
/// `running`'s lock, which a Start holds while it clears it: a Start never gets an older session's ended feed back. No
/// feed lock is held here: `update_feed` and `current_feed` take `running` first and then a feed.
fn keep_ended(ended: Feed) {
    let running = running().lock().unwrap_or_else(|p| p.into_inner());
    if running.is_none() {
        *last_ended().lock().unwrap_or_else(|p| p.into_inner()) = Some(ended);
    }
}

/// The session's feed to change and send while it has not stopped (Stop, or its capture's end, set `stop` before they
/// take the feed's lock): checked under that lock, so nothing a session sends after its end reaches the panels.
fn feed_while_live<'a>(feed: &'a Mutex<Feed>, stop: &AtomicBool) -> Option<std::sync::MutexGuard<'a, Feed>> {
    let feed = feed.lock().ok()?;
    (!stop.load(Ordering::SeqCst)).then_some(feed)
}

/// No ended session to show any more (Stop or Close, or a new Start).
fn clear_ended() {
    *last_ended().lock().unwrap_or_else(|p| p.into_inner()) = None;
}

/// Why Live Translate cannot start on this computer now.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Unavailable {
    /// This system has no capture of one app's sound for it yet (a Mac).
    Platform,
    /// The workspace's plan leaves Live Translate out.
    Plan,
}

/// Whether Live Translate can start here, and why not (`live_translate_status`): the page shows it disabled with the
/// reason instead of failing at Start.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
pub struct Availability {
    pub available: bool,
    pub reason: Option<Unavailable>,
}

/// Whether this system can hear one app for Live Translate: Windows (its process loopback says so itself when the
/// build is too old), a Mac with macOS 14.2 or later (Core Audio process taps).
pub fn platform_supported() -> bool {
    #[cfg(target_os = "macos")]
    {
        mac_supports(crate::mac_check::native::version())
    }
    #[cfg(not(target_os = "macos"))]
    {
        cfg!(windows)
    }
}

/// macOS 14.2 or later has process taps (pure).
pub fn mac_supports(version: (u32, u32, u32)) -> bool {
    (version.0, version.1) >= crate::mac_check::CALL_AUDIO_FROM
}

/// The availability (pure): the system first (no plan brings it to a Mac), then the plan.
pub fn availability(platform: bool, in_plan: bool) -> Availability {
    let reason = if !platform {
        Some(Unavailable::Platform)
    } else if !in_plan {
        Some(Unavailable::Plan)
    } else {
        None
    };
    Availability { available: reason.is_none(), reason }
}

/// The apps that play sound now (EchoLedger itself left out); an error when the system could not be asked.
pub fn apps() -> Result<Vec<TranslateApp>, String> {
    #[cfg(windows)]
    {
        let mut list: Vec<TranslateApp> =
            crate::audio::platform::windows::active_playback_processes()
                .into_iter()
                .map(|(pid, image)| TranslateApp {
                    pid,
                    name: display_name(&image),
                })
                .collect();
        list.sort_by_key(|a| a.name.to_lowercase());
        list.dedup_by(|a, b| a.name == b.name);
        Ok(list)
    }
    #[cfg(target_os = "macos")]
    {
        let list = crate::audio::platform::macos::playing_apps()?;
        eprintln!("[echoledger] live translate: {} app(s) playing sound", list.len());
        Ok(list.into_iter().map(|(pid, name)| TranslateApp { pid, name }).collect())
    }
    #[cfg(not(any(windows, target_os = "macos")))]
    {
        Ok(Vec::new())
    }
}

/// "chrome.exe" → "Chrome".
pub fn display_name(image: &str) -> String {
    let stem = image.rsplit(['\\', '/']).next().unwrap_or(image);
    let stem = stem
        .strip_suffix(".exe")
        .or_else(|| stem.strip_suffix(".EXE"))
        .unwrap_or(stem);
    let mut chars = stem.chars();
    match chars.next() {
        Some(first) => first.to_uppercase().collect::<String>() + chars.as_str(),
        None => stem.to_string(),
    }
}

pub fn current_feed() -> Option<Feed> {
    let running = running().lock().ok()?.as_ref().and_then(|r| r.feed.lock().ok().map(|f| f.clone()));
    // None runs: the one that ended on its own, until it is closed.
    running.or_else(|| last_ended().lock().unwrap_or_else(|p| p.into_inner()).clone())
}

pub fn is_running() -> bool {
    running().lock().map(|r| r.is_some()).unwrap_or(false)
}

/// Edit (movable, takes the mouse) or locked (click-through); Ctrl+Shift+T.
pub fn toggle_lock(app: &AppHandle) {
    let locked = update_feed(app, |f| f.locked = !f.locked)
        .map(|f| f.locked)
        .unwrap_or(true);
    if let Some(w) = app.get_webview_window(WINDOW) {
        let _ = crate::overlay::styles::click_through(&w, locked);
    }
}

/// Hide or show the overlay; Ctrl+Shift+H.
pub fn toggle_hidden(app: &AppHandle) {
    update_feed(app, |f| f.hidden = !f.hidden);
}

fn update_feed(app: &AppHandle, change: impl FnOnce(&mut Feed)) -> Option<Feed> {
    let guard = running().lock().ok()?;
    let r = guard.as_ref()?;
    let mut feed = r.feed.lock().ok()?;
    change(&mut feed);
    let copy = feed.clone();
    let _ = app.emit(FEED_EVENT, &copy);
    Some(copy)
}

/// Ends the session, closes the window and gives Ctrl+Shift+T / H back to other apps.
pub fn stop(app: &AppHandle) {
    stop_session();
    // Also Close on an ended session: the panel and the window let it go.
    clear_ended();
    unregister_hotkeys(app);
    let _ = app.emit(
        FEED_EVENT,
        Feed {
            status: "stopped".into(),
            ..Default::default()
        },
    );
    if let Some(w) = app.get_webview_window(WINDOW) {
        CLOSING.store(window_generation(), Ordering::SeqCst);
        let _ = w.close();
    }
}

/// Before a Start builds its window: a window Stop closed is waited for (at most 2 s), so the new session gets a new
/// window instead of the one that is going.
pub async fn wait_closed(app: &AppHandle) -> Result<(), String> {
    let until = Instant::now() + Duration::from_secs(2);
    while window_closing() && app.get_webview_window(WINDOW).is_some() {
        if Instant::now() >= until {
            return Err("Live Translate is still closing. Try again in a moment.".into());
        }
        tokio::time::sleep(Duration::from_millis(50)).await;
    }
    Ok(())
}

/// Window `gone` went, however (closed, destroyed by the system): its session ends (a newer window's never), the keys go
/// back to other apps and the main window's panel says it stopped. Blocking (giving keys back waits for the main
/// thread): run it with `spawn_blocking`, never on the main thread.
pub fn window_gone(app: &AppHandle, gone: u64) {
    let ended = match running().lock() {
        Ok(mut r) if gone_ends(r.as_ref().map(|r| r.window), gone) => r.take().inspect(halt).is_some(),
        _ => false,
    };
    if !ended {
        return;
    }
    unregister_hotkeys(app);
    let _ = app.emit(FEED_EVENT, Feed { status: "stopped".into(), ..Default::default() });
    crate::actions::emit_status(app);
}

fn stop_session() {
    if let Ok(mut r) = running().lock()
        && let Some(run) = r.take()
    {
        halt(&run);
    }
}

/// Tells a session taken out of `running` (its lock still held) to stop, then waits out a send it has under way: a
/// send checks `stop` under the feed's lock ([`feed_while_live`]), so once that lock has been taken and let go no
/// later one goes, and the "stopped" sent after this is the last thing the panels get. Lock order: running, then feed.
fn halt(run: &Running) {
    run.stop.store(true, Ordering::SeqCst);
    run.wake.notify_one();
    drop(run.feed.lock());
}

/// Ctrl+Shift+T (Edit / Lock) and Ctrl+Shift+H (hide), only while Live Translate runs: held all the time they would
/// take "reopen closed tab" and history from every browser. Returns the ones another app already holds.
pub fn register_hotkeys(app: &AppHandle) -> Vec<String> {
    use crate::shortcuts::{Action, Bindings, parse};
    use tauri_plugin_global_shortcut::GlobalShortcutExt;
    let gs = app.global_shortcut();
    let mut taken = Vec::new();
    for action in [Action::TranslateLock, Action::TranslateHide] {
        let Some(accelerator) = action.default_accelerator() else {
            continue;
        };
        match parse(accelerator).and_then(|s| gs.register(s).map(|_| s).map_err(|e| e.to_string()))
        {
            Ok(shortcut) => {
                app.state::<Bindings>()
                    .0
                    .lock()
                    .unwrap()
                    .insert(action, shortcut);
            }
            Err(_) => taken.push(crate::shortcuts::label(accelerator, cfg!(target_os = "macos"))),
        }
    }
    taken
}

fn unregister_hotkeys(app: &AppHandle) {
    use crate::shortcuts::{Action, Bindings};
    use tauri_plugin_global_shortcut::GlobalShortcutExt;
    // Out of the table first, then unregistered with no lock held: each unregister waits for the main thread, and a key
    // press there looks the table up.
    for shortcut in app.state::<Bindings>().take(&[Action::TranslateLock, Action::TranslateHide]) {
        let _ = app.global_shortcut().unregister(shortcut);
    }
}

/// Why Live Translate cannot start on this system: only a Mac older than macOS 14.2 is refused for it.
pub const PLATFORM_TEXT: &str = "Live Translate needs macOS 14.2 or later.";

/// What Live Translate says when the app picked plays nothing by the time it starts.
pub const STOPPED_PLAYING: &str = "This app stopped playing sound. Play something in it, then start Live Translate again.";

/// The capture thread: `hear` hands it one app's sound (16 kHz mono) until `stop`; it is cut into the speech gate's
/// frames for the session. Why it ended early is said in the window.
#[cfg(any(windows, target_os = "macos"))]
fn spawn_capture(
    app: AppHandle,
    feed: Arc<Mutex<Feed>>,
    stop: Arc<AtomicBool>,
    wake: Arc<Notify>,
    tx: mpsc::Sender<Vec<i16>>,
    hear: impl FnOnce(&AtomicBool, &mut dyn FnMut(Vec<f32>)) -> Result<(), String> + Send + 'static,
) -> Result<(), String> {
    std::thread::Builder::new()
        .name("el-translate-capture".into())
        .spawn(move || {
            let mut was_off = false;
            let result = capture_frames(&stop, tx, || voice_off(&app, &feed, &stop, &mut was_off), hear);
            // Stopped by the person (Stop, the window going): they already ended the session. Otherwise the capture
            // ended on its own: the session ends too, the window keeps the reason and the tray stops saying "listening".
            let Some(reason) = ended_reason(stop.load(Ordering::SeqCst), result) else { return };
            stop.store(true, Ordering::SeqCst);
            wake.notify_one();
            // Only the session still current says anything: an older one's thread never flashes "ended" on a newer
            // session's window, and never takes its keys.
            let Some(window) = end_if_current(&stop) else {
                return;
            };
            // Said before the keys go back: a Start during that wait (it waits for the main thread) is never followed
            // by this session's ended feed. The session's own feed says ended (under its lock alone; `stop` is set, so
            // `run_session` sends nothing more), then the copy is kept under `running`'s lock with no feed lock held:
            // elsewhere (`update_feed`, `current_feed`) `running` is taken first and then a feed.
            let ended = mark_ended(&feed, reason);
            keep_ended(ended.clone());
            let _ = app.emit(FEED_EVENT, &ended);
            // Its own window goes (the panel keeps the reason and Close): an unlocked window never takes clicks over a
            // game, and nothing counts it as open. Only while it is still the newest; a quick Start waits for it.
            if window_generation() == window {
                CLOSING.store(window, Ordering::SeqCst);
                if let Some(w) = app.get_webview_window(WINDOW) {
                    let _ = w.close();
                }
            }
            unregister_hotkeys(&app);
            crate::actions::emit_status(&app);
        })
        .map(|_| ())
        .map_err(|e| e.to_string())
}

/// What Live Translate says while "Their voice" is off in the call that runs: nothing they say leaves the computer.
const THEIR_VOICE_OFF: &str = "Their voice is off in the call. Turn it on to translate.";

/// Whether "Their voice" is off now. As it changes, the window is told.
fn voice_off(app: &AppHandle, feed: &Mutex<Feed>, stop: &AtomicBool, was_off: &mut bool) -> bool {
    let off = crate::madad::their_voice_off(app);
    if std::mem::replace(was_off, off) != off {
        tell_voice(feed, stop, off, |feed| {
            let _ = app.emit(FEED_EVENT, feed);
        });
    }
    off
}

/// The window says why it writes nothing, or takes that back, and only that. A session that is over says nothing.
fn tell_voice(feed: &Mutex<Feed>, stop: &AtomicBool, off: bool, emit: impl FnOnce(&Feed)) {
    let Some(mut feed) = feed_while_live(feed, stop) else { return };
    if off {
        feed.notice = Some(THEIR_VOICE_OFF.into());
    } else {
        feed.notice = feed.notice.take().filter(|notice| notice != THEIR_VOICE_OFF);
    }
    emit(&feed);
}

/// Hears the app until `stop` (`hear` checks it), cut into the speech gate's frames for the session. While `off` the
/// session gets silence in place of each frame, so a sentence that had begun closes as at any pause. A frame the
/// session has no room for is dropped, never waited for: while it connects or backs off nobody reads, and a capture
/// blocked on a full queue would never see `stop`, keeping the app's sound (and the Mac's recording light) on after
/// Stop. The queue goes when the capture does, which ends the session's wait for frames.
fn capture_frames(
    stop: &AtomicBool,
    tx: mpsc::Sender<Vec<i16>>,
    mut off: impl FnMut() -> bool,
    hear: impl FnOnce(&AtomicBool, &mut dyn FnMut(Vec<f32>)) -> Result<(), String>,
) -> Result<(), String> {
    let mut pending: Vec<i16> = Vec::with_capacity(FRAME_SAMPLES * 2);
    let mut send = |samples: Vec<f32>| {
        pending.extend(gate::to_pcm16(&samples, 16_000));
        while pending.len() >= FRAME_SAMPLES {
            let mut frame: Vec<i16> = pending.drain(..FRAME_SAMPLES).collect();
            if off() {
                frame.fill(0);
            }
            let _ = tx.try_send(frame);
        }
    };
    hear(stop, &mut send)
}

/// `work` unless the session stops first: none once `stop` is set, without waiting for `work` (a connect, a back-off).
/// `wake` keeps a signal given before this waits, so a stop between the check and the wait is never missed.
async fn unless_stopped<T>(stop: &AtomicBool, wake: &Notify, work: impl std::future::Future<Output = T>) -> Option<T> {
    if stop.load(Ordering::SeqCst) {
        return None;
    }
    tokio::select! {
        biased;
        () = wake.notified() => None,
        out = work => Some(out),
    }
}

/// What Live Translate says when the app's sound ended without a reason given.
pub const STOPPED_HEARING: &str = "Live Translate stopped hearing this app. Start it again to go on.";

/// A Start that someone signing in or out overtook: it does not go on as the sign-in before.
pub const SIGNED_IN_SINCE: &str = "You signed in or out while Live Translate started. Start it again to go on.";

/// Why the capture ended on its own (pure): none when the person stopped it; the capture's reason, else
/// [`STOPPED_HEARING`].
pub fn ended_reason(stopped_by_person: bool, result: Result<(), String>) -> Option<String> {
    if stopped_by_person {
        return None;
    }
    Some(result.err().unwrap_or_else(|| STOPPED_HEARING.to_string()))
}

/// Takes the session out of `running` when it is still the one `stop` belongs to (a newer one is left alone): the
/// number of its window, which it then closes.
fn end_if_current(stop: &Arc<AtomicBool>) -> Option<u64> {
    match running().lock() {
        Ok(mut r) if r.as_ref().is_some_and(|run| Arc::ptr_eq(&run.stop, stop)) => r.take().map(|run| run.window),
        _ => None,
    }
}

/// Starts Live Translate for `pid`; `fetch_token` asks the server for a temporary Soniox key in `sign_in`, the sign-in
/// read with its API client (and asks none once it ended, [`asking_in`]): every key's report is its account's.
#[cfg_attr(not(any(windows, target_os = "macos")), allow(unused_variables))]
#[allow(clippy::too_many_arguments)]
pub fn start<F, Fut>(
    app: AppHandle,
    pid: u32,
    name: String,
    mode: Mode,
    speed: Speed,
    sign_in: crate::owner::SignIn,
    fetch_token: F,
) -> Result<(), String>
where
    F: Fn() -> Fut + Send + Sync + 'static,
    Fut: std::future::Future<Output = Result<LiveTranslateToken, String>> + Send + 'static,
{
    stop_session();
    let stop_flag = Arc::new(AtomicBool::new(false));
    let wake = Arc::new(Notify::new());
    let feed = Arc::new(Mutex::new(Feed {
        mode: Some(mode),
        app: name,
        status: "listening".into(),
        locked: true,
        hide_keys: keys(crate::shortcuts::Action::TranslateHide, cfg!(target_os = "macos")),
        lock_keys: keys(crate::shortcuts::Action::TranslateLock, cfg!(target_os = "macos")),
        ..Default::default()
    }));
    {
        let mut running = running().lock().map_err(|_| "Live Translate is busy.".to_string())?;
        // Under `running`'s lock, as `mark_ended` decides: an older session's ended feed is gone for good.
        clear_ended();
        *running = Some(Running { stop: stop_flag.clone(), wake: wake.clone(), feed: feed.clone(), window: window_generation() });
    }

    let (tx, rx) = mpsc::channel::<Vec<i16>>(64);
    #[cfg(windows)]
    spawn_capture(app.clone(), feed.clone(), stop_flag.clone(), wake.clone(), tx, move |stop, send| {
        crate::audio::platform::windows::app_loopback(pid, stop, send)
    })?;
    #[cfg(target_os = "macos")]
    spawn_capture(app.clone(), feed.clone(), stop_flag.clone(), wake.clone(), tx, move |stop, send| {
        // The app's processes that play sound now (a browser's helpers with it), read when it starts.
        let pids = crate::audio::platform::macos::playing_pids(pid).ok_or_else(|| STOPPED_PLAYING.to_string())?;
        crate::audio::platform::macos::app_tap(&pids, stop, send)
    })?;
    #[cfg(not(any(windows, target_os = "macos")))]
    {
        drop(tx);
        return Err("Live Translate is not available on this system.".into());
    }
    #[allow(unreachable_code)]
    {
        // Every key gets its one usage report (API 2.0.0-bx), one that comes after Stop too.
        let usage = crate::actions::usage_sink(&app);
        let fetch_token = reporting_late_keys(fetch_token, mode, usage.clone(), sign_in.clone());
        let asks = app.clone();
        let emit = move |f: &Feed| {
            let _ = app.emit(FEED_EVENT, f);
        };
        tauri::async_runtime::spawn(run_session(
            emit,
            rx,
            stop_flag,
            wake,
            feed,
            move || crate::madad::their_voice_off(&asks),
            mode,
            speed,
            fetch_token,
            usage,
            sign_in,
        ));
        Ok(())
    }
}

/// The session: frames to Soniox while someone speaks, its replies to the window (`emit`). Ends at once on `stop`, even
/// mid-connect or in a back-off, and drops the capture's queue as it goes. Each key fetched gets one report to `usage`
/// ([`KeyUsage`]), checkpointed while its stream is open, as `sign_in`'s (the sign-in its keys are asked for in). While
/// `voice_off`, silence leaves in place of what is heard.
#[allow(clippy::too_many_arguments)]
async fn run_session<F, Fut>(
    emit: impl Fn(&Feed) + Send + Sync,
    mut rx: mpsc::Receiver<Vec<i16>>,
    stop: Arc<AtomicBool>,
    wake: Arc<Notify>,
    feed: Arc<Mutex<Feed>>,
    voice_off: impl Fn() -> bool + Send + Sync,
    mode: Mode,
    speed: Speed,
    fetch_token: F,
    usage: UsageSink,
    sign_in: crate::owner::SignIn,
) where
    F: Fn() -> Fut + Send + Sync,
    Fut: std::future::Future<Output = Result<LiveTranslateToken, String>> + Send + 'static,
{
    let mut gate = SpeechGate::new(mode == Mode::Watch);
    let mut attempt: u32 = 0;
    'outer: while !stop.load(Ordering::SeqCst) {
        // Wait (cheaply) for speech before opening a stream.
        let mut first = Vec::new();
        while first.is_empty() {
            let Some(frame) = rx.recv().await else {
                break 'outer;
            };
            if stop.load(Ordering::SeqCst) {
                break 'outer;
            }
            first = gate.offer(frame).frames;
        }
        let Some(token) = unless_stopped(&stop, &wake, fetch_token()).await else {
            break 'outer;
        };
        let token = match token {
            Ok(t) => t,
            Err(message) => {
                if let Some(mut f) = feed_while_live(&feed, &stop) {
                    f.notice = Some(message);
                    f.status = "reconnecting".into();
                    emit(&f);
                }
                attempt += 1;
                if unless_stopped(&stop, &wake, tokio::time::sleep(back_off(attempt))).await.is_none() {
                    break 'outer;
                }
                continue;
            }
        };
        let mut token = token;
        // The key's one report goes when `key` does, however its stream ends (API 2.0.0-bx).
        let mut key = KeyUsage::new(mode, token.grant_id.clone(), sign_in.clone(), usage.clone());
        // A key that ran out before its stream opened (a slow network) is asked for again once, before anything is said.
        let mut asked_again = false;
        // Soniox refused the stream, or closed it before its first reply; once because its credit is used up.
        let mut refused = false;
        let mut no_credit = false;
        'key: loop {
            // The key goes with the connection, never in a message (MA-01). An address that can't be opened fails as a
            // connect does.
            let opening = protocol::request(&token);
            let connect = async move {
                tokio_tungstenite::connect_async_tls_with_config(
                    opening?,
                    None,
                    true,
                    Some(tokio_tungstenite::Connector::Rustls(
                        crate::net::pinning::public_tls_config(),
                    )),
                )
                .await
                .map_err(|e| e.to_string())
            };
            let Some(connected) = unless_stopped(&stop, &wake, connect).await else {
                break 'outer;
            };
            let Ok((ws, _)) = connected else {
                if !asked_again && key_ran_out(&token) {
                    asked_again = true;
                    match unless_stopped(&stop, &wake, fetch_token()).await {
                        None => break 'outer,
                        // The new key's stream opens now; the one that ran out is reported at 0 ms as it goes.
                        Some(Ok(fresh)) => {
                            token = fresh;
                            key = KeyUsage::new(mode, token.grant_id.clone(), sign_in.clone(), usage.clone());
                            continue 'key;
                        }
                        Some(Err(_)) => {}
                    }
                }
                // Its connect failed: 0 ms, reported before the back-off.
                drop(key);
                if let Some(mut f) = feed_while_live(&feed, &stop) {
                    if attempt == 0 {
                        f.notice = Some("No connection — retrying".into());
                    }
                    f.status = "reconnecting".into();
                    emit(&f);
                }
                attempt += 1;
                if unless_stopped(&stop, &wake, tokio::time::sleep(back_off(attempt))).await.is_none() {
                    break 'outer;
                }
                continue 'outer;
            };
            // Stopped while it connected: nothing captured before Stop goes out after it, not even the stream's config.
            if stop.load(Ordering::SeqCst) {
                break 'outer;
            }
            // Its stream is open: its time counts from here.
            key.connected();
            let (mut sink, mut stream) = ws.split();
            if sink
                .send(Message::Text(protocol::config(&token, speed).into()))
                .await
                .is_err()
            {
                refused = true;
                break 'key;
            }
            if let Some(mut f) = feed_while_live(&feed, &stop) {
                f.notice = f.notice.take().filter(|notice| notice == THEIR_VOICE_OFF);
                f.status = "live".into();
                emit(&f);
            }
            for frame in &first {
                if stop.load(Ordering::SeqCst) {
                    break 'outer;
                }
                let _ = sink.send(Message::Binary(to_send(frame, voice_off()).into())).await;
            }
            // Soniox has answered this key's stream (its first reply that is no error).
            let mut answered = false;
            let mut last_audio = Instant::now();
            let mut keepalive = tokio::time::interval(KEEPALIVE_EVERY);
            // About every 30 s while the stream is open, its report as it would be sent now is kept (API 2.0.0-bx).
            let mut checkpoint = tokio::time::interval_at(tokio::time::Instant::now() + usage.every, usage.every);
            loop {
                // A stop ends it at once, first: no reply or keepalive after Stop, and no frame but at most the one already
                // being sent when Stop came, which completes.
                tokio::select! {
                    biased;
                    () = wake.notified() => break 'outer,
                    frame = rx.recv() => {
                        let Some(frame) = frame else { break 'outer };
                        if stop.load(Ordering::SeqCst) { break 'outer; }
                        let out = gate.offer(frame);
                        for f in out.frames {
                            if stop.load(Ordering::SeqCst) { break 'outer; }
                            last_audio = Instant::now();
                            if sink.send(Message::Binary(to_send(&f, voice_off()).into())).await.is_err() { break; }
                        }
                        if gate.quiet_frames >= REST_AFTER_FRAMES {
                            let _ = sink.send(Message::Text(protocol::END_OF_AUDIO.into())).await;
                            let _ = sink.close().await;
                            if let Some(mut f) = feed_while_live(&feed, &stop) { f.status = "quiet".into(); f.partial.clear(); emit(&f); }
                            break 'key;
                        }
                    }
                    reply = stream.next() => {
                        let text = match reply {
                            Some(Ok(Message::Text(text))) => text,
                            // A ping (answered as the stream is read on), its answer or an empty frame says nothing and ends
                            // nothing.
                            Some(Ok(other)) if other.is_ping() || other.is_pong() || other.is_binary() && other.is_empty() => continue,
                            // Closed, broken off, or something Soniox never sends.
                            _ => {
                                refused = !answered;
                                break 'key;
                            }
                        };
                        let r = protocol::parse(&text);
                        if let Some(code) = r.error_code {
                            // Its key ran out before Soniox took the stream: a new one, once, its first words sent again,
                            // nothing said. Soniox never streamed on the one refused: 0 ms for it.
                            if !answered && !asked_again && key_ran_out(&token) {
                                asked_again = true;
                                match unless_stopped(&stop, &wake, fetch_token()).await {
                                    None => break 'outer,
                                    Some(Ok(fresh)) => {
                                        key.unused();
                                        token = fresh;
                                        key = KeyUsage::new(mode, token.grant_id.clone(), sign_in.clone(), usage.clone());
                                        continue 'key;
                                    }
                                    Some(Err(_)) => {}
                                }
                            }
                            no_credit = code == 402;
                            refused = true;
                            break 'key;
                        }
                        answered = true;
                        // Only a reply says that Soniox takes the key: a stream that opens can still be refused.
                        attempt = 0;
                        if let Some(mut f) = feed_while_live(&feed, &stop) {
                            f.text = tail(&(f.text.clone() + &r.final_translation));
                            f.partial = r.partial_translation;
                            f.original = tail(&(f.original.clone() + &r.final_original + if r.endpoint { " " } else { "" }));
                            emit(&f);
                        }
                    }
                    _ = keepalive.tick() => {
                        if last_audio.elapsed() >= KEEPALIVE_EVERY && sink.send(Message::Text(protocol::KEEPALIVE.into())).await.is_err() { break 'key; }
                    }
                    _ = checkpoint.tick() => key.checkpoint(),
                }
            }
        }
        if refused {
            // A new key at once would be refused like this one: each wait is longer until a reply comes. The key's own
            // report goes before the wait, and the window says that nothing is translated during it.
            drop(key);
            if let Some(mut f) = feed_while_live(&feed, &stop) {
                f.notice = Some(if no_credit { "Soniox has no credit left. Add credit to the Soniox account.".into() } else { "Reconnecting…".into() });
                f.status = "reconnecting".into();
                emit(&f);
            }
            attempt += 1;
            if unless_stopped(&stop, &wake, tokio::time::sleep(refusal_wait(attempt))).await.is_none() {
                break 'outer;
            }
        }
    }
    stop.store(true, Ordering::SeqCst);
}

/// Whether a key's time ran out (its `expires_at`, RFC 3339) before its stream opened (API 2.0.0-by: asked for again
/// once, before anything is said).
fn key_ran_out(token: &LiveTranslateToken) -> bool {
    crate::stt::stream::ran_out(Some(&token.expires_at), chrono::Utc::now())
}

/// The wait before a new key is asked for after Soniox refused one (pure): 1, 2, 4 and so on to 60 s.
fn refusal_wait(attempt: u32) -> Duration {
    Duration::from_secs((1u64 << attempt.saturating_sub(1).min(6)).min(60))
}

/// The wait after a key or a connection could not be had at all (pure): 2 s after the first failure, doubling, at most
/// 30 s, so that a network that is back is found soon.
fn back_off(attempt: u32) -> Duration {
    Duration::from_millis((1_000u64 << attempt.min(5)).min(30_000))
}

/// What leaves for `frame`: its sound, or silence of the same length while their voice is off. Asked as it is sent: what was
/// heard before the press may still have waited for its connection.
fn to_send(frame: &[i16], voice_off: bool) -> Vec<u8> {
    if voice_off { vec![0; frame.len() * 2] } else { pcm_bytes(frame) }
}

fn pcm_bytes(frame: &[i16]) -> Vec<u8> {
    frame.iter().flat_map(|s| s.to_le_bytes()).collect()
}

fn tail(text: &str) -> String {
    let count = text.chars().count();
    if count <= TAIL_CHARS {
        text.to_string()
    } else {
        text.chars().skip(count - TAIL_CHARS).collect()
    }
}

/// One Live Translate key's usage report (pure, API 2.0.0-bx): Game's or Watch's use case, Soniox on one channel,
/// `streamed_ms` the time its stream was open (0 for a key no stream used), naming the key's grant.
pub fn key_report(mode: Mode, report_id: &str, grant_id: Option<String>, streamed_ms: u64, ended_at: &str) -> UsageReport {
    const MAX_STREAMED_MS: u64 = 86_400_000; // docs/API.md: 0-86 400 000 per channel
    UsageReport {
        report_id: report_id.to_string(),
        use_case: mode.use_case().to_string(),
        provider: "soniox".to_string(),
        session_id: None,
        streamed_ms: streamed_ms.min(MAX_STREAMED_MS),
        channels: 1,
        ended_at: ended_at.to_string(),
        grant_id,
    }
}

/// One key while the session holds it (API 2.0.0-bx): its one report goes when it is let go, whatever ended its stream
/// (a quiet rest, an error, Stop, the capture's end), with the time from its connect to then; 0 ms for a key whose
/// connect failed or that a Stop cut before it connected. While its stream is open its checkpoints have the same
/// `report_id`. They are the account's the key was asked for as, whoever is signed in when they are sent.
struct KeyUsage {
    mode: Mode,
    report_id: String,
    grant_id: Option<String>,
    sign_in: crate::owner::SignIn,
    connected: Option<Instant>,
    usage: UsageSink,
}

impl KeyUsage {
    fn new(mode: Mode, grant_id: Option<String>, sign_in: crate::owner::SignIn, usage: UsageSink) -> Self {
        Self { mode, report_id: uuid::Uuid::new_v4().to_string(), grant_id, sign_in, connected: None, usage }
    }

    /// Its stream opened: its time counts from now.
    fn connected(&mut self) {
        self.connected = Some(Instant::now());
    }

    /// Its report as it would be sent now.
    fn report(&self) -> UsageReport {
        let streamed_ms = self.connected.map_or(0, |at| (at.elapsed().as_millis() as u64).max(1));
        key_report(self.mode, &self.report_id, self.grant_id.clone(), streamed_ms, &chrono::Utc::now().to_rfc3339())
    }

    /// Soniox refused it (it ran out before its stream opened): nothing streamed on it.
    fn unused(&mut self) {
        self.connected = None;
    }

    /// Kept while its stream is open, so a crash costs what it streamed up to here.
    fn checkpoint(&self) {
        if self.connected.is_some() {
            self.usage.send(UsageStep::Checkpoint(self.report(), self.sign_in.clone()));
        }
    }
}

impl Drop for KeyUsage {
    fn drop(&mut self) {
        self.usage.send(UsageStep::Final(self.report(), self.sign_in.clone()));
    }
}

/// `fetch_token` asked only while sign-in `number` lasts (`now` reads the number of the sign-in here): once someone signed
/// in or out, no key is asked for as the sign-in before; the session hears [`SIGNED_IN_SINCE`] until the stop the sign-in
/// sends ends it.
pub fn asking_in<N, F, Fut>(number: u64, now: N, fetch_token: F) -> impl Fn() -> futures_util::future::BoxFuture<'static, Result<LiveTranslateToken, String>> + Send + Sync
where
    N: Fn() -> u64 + Send + Sync + 'static,
    F: Fn() -> Fut + Send + Sync + 'static,
    Fut: std::future::Future<Output = Result<LiveTranslateToken, String>> + Send + 'static,
{
    move || {
        if now() != number {
            return Box::pin(async { Err(SIGNED_IN_SINCE.to_string()) });
        }
        Box::pin(fetch_token())
    }
}

/// `fetch_token` whose key is reported even when the session no longer waits for it (API 2.0.0-bx): each request runs
/// on by itself, and a key that comes after Stop (or the capture's end) let the session go gets its 0 ms report. The
/// session sees the answer it waited for, as before. Every key is `sign_in`'s, the sign-in it is asked for in.
fn reporting_late_keys<F, Fut>(fetch_token: F, mode: Mode, usage: UsageSink, sign_in: crate::owner::SignIn) -> impl Fn() -> futures_util::future::BoxFuture<'static, Result<LiveTranslateToken, String>> + Send + Sync
where
    F: Fn() -> Fut + Send + Sync + 'static,
    Fut: std::future::Future<Output = Result<LiveTranslateToken, String>> + Send + 'static,
{
    move || {
        let asked = AskedKey { request: Some(tokio::spawn(fetch_token())), mode, usage: usage.clone(), sign_in: sign_in.clone() };
        Box::pin(asked.answer())
    }
}

/// A key asked for ([`reporting_late_keys`]): the session's once it takes the answer; let go before that, the key that
/// comes is reported at 0 ms.
struct AskedKey {
    request: Option<tokio::task::JoinHandle<Result<LiveTranslateToken, String>>>,
    mode: Mode,
    usage: UsageSink,
    sign_in: crate::owner::SignIn,
}

impl AskedKey {
    async fn answer(mut self) -> Result<LiveTranslateToken, String> {
        let Some(request) = self.request.as_mut() else { return Err("No connection — retrying".into()) };
        let answer = request.await;
        // Taken, with no wait since: the session holds the key now.
        self.request = None;
        answer.unwrap_or_else(|_| Err("No connection — retrying".into()))
    }
}

impl Drop for AskedKey {
    fn drop(&mut self) {
        let Some(request) = self.request.take() else { return };
        let (mode, usage, sign_in) = (self.mode, self.usage.clone(), std::mem::take(&mut self.sign_in));
        if let Ok(runtime) = tokio::runtime::Handle::try_current() {
            runtime.spawn(async move {
                if let Ok(Ok(token)) = request.await {
                    drop(KeyUsage::new(mode, token.grant_id, sign_in, usage));
                }
            });
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn the_keys_are_written_as_each_system_writes_them() {
        use crate::shortcuts::Action;
        assert_eq!(keys(Action::TranslateHide, false), "Ctrl+Shift+H");
        assert_eq!(keys(Action::TranslateLock, false), "Ctrl+Shift+T");
        assert_eq!(keys(Action::TranslateHide, true), "⇧⌘H");
        assert_eq!(keys(Action::TranslateLock, true), "⇧⌘T");
    }

    /// The tests that set the one running session, one at a time.
    static SESSION: Mutex<()> = Mutex::new(());

    #[test]
    fn a_capture_that_ends_on_its_own_ends_its_session_and_says_why() {
        let _one = SESSION.lock().unwrap_or_else(|p| p.into_inner());
        assert_eq!(ended_reason(true, Ok(())), None, "Stop: nothing more to say");
        assert_eq!(ended_reason(true, Err("x".into())), None);
        assert_eq!(ended_reason(false, Err(STOPPED_PLAYING.into())).as_deref(), Some(STOPPED_PLAYING), "the capture's reason");
        assert_eq!(ended_reason(false, Ok(())).as_deref(), Some(STOPPED_HEARING));

        let mine = Arc::new(AtomicBool::new(true));
        *running().lock().unwrap() = Some(Running { stop: mine.clone(), wake: Arc::default(), feed: Arc::default(), window: 3 });
        assert_eq!(end_if_current(&mine), Some(3), "its own session ends (its window, 3, to close): the tray stops saying listening");
        assert!(running().lock().unwrap().is_none());
        // A newer session started meanwhile is left alone.
        let newer = Arc::new(AtomicBool::new(false));
        *running().lock().unwrap() = Some(Running { stop: newer.clone(), wake: Arc::default(), feed: Arc::default(), window: 4 });
        assert_eq!(end_if_current(&mine), None);
        assert!(running().lock().unwrap().is_some() && !newer.load(Ordering::SeqCst));
        *running().lock().unwrap() = None;
        // The capture thread does it, and says it.
        let source = include_str!("mod.rs");
        let thread = &source[source.find("fn spawn_capture(").unwrap()..];
        let thread = &thread[..thread.find("\n}").unwrap()];
        for step in ["ended_reason(", "mark_ended(&feed, reason)", "emit_status(&app)"] {
            assert!(thread.contains(step), "{step}");
        }
        // A session no longer current says nothing: the check comes before the keys, the feed and the status.
        let gate = thread.find("let Some(window) = end_if_current(&stop) else {\n                return;\n            };").expect("an old session's thread returns first");
        for step in ["unregister_hotkeys(&app)", "app.emit(FEED_EVENT", "emit_status(&app)"] {
            assert!(thread.find(step).is_some_and(|at| at > gate), "{step} only for the current session");
        }
    }

    #[test]
    fn an_ended_session_stays_on_the_panel_with_its_reason_until_it_is_closed_or_another_starts() {
        let _one = SESSION.lock().unwrap_or_else(|p| p.into_inner());
        *running().lock().unwrap() = None;
        clear_ended();
        assert_eq!(current_feed(), None);
        // Its capture ended on its own (the app stopped playing), its session left `running`.
        let feed = Mutex::new(Feed { status: "live".into(), app: "Valorant".into(), hidden: true, locked: true, ..Default::default() });
        let sent = mark_ended(&feed, STOPPED_PLAYING.into());
        keep_ended(sent.clone());
        let shown = current_feed().expect("the panel opened later still has it");
        assert_eq!(shown, sent);
        assert_eq!((shown.status.as_str(), shown.notice.as_deref(), shown.hidden), ("ended", Some(STOPPED_PLAYING), false));
        assert!(!is_running(), "the tray never says it listens");
        // A running session's own feed comes first.
        *running().lock().unwrap() = Some(Running { stop: Arc::default(), wake: Arc::default(), feed: Arc::new(Mutex::new(Feed { status: "live".into(), ..Default::default() })), window: 9 });
        assert_eq!(current_feed().map(|f| f.status), Some("live".into()));
        *running().lock().unwrap() = None;
        // Close (Stop) and a new Start let it go.
        clear_ended();
        assert_eq!(current_feed(), None);
        // A newer session already runs: an older capture's end is sent but never kept, so it can't come back later.
        *running().lock().unwrap() = Some(Running { stop: Arc::default(), wake: Arc::default(), feed: Arc::new(Mutex::new(Feed { status: "live".into(), ..Default::default() })), window: 10 });
        let old = Mutex::new(Feed { status: "live".into(), ..Default::default() });
        let ended = mark_ended(&old, STOPPED_HEARING.into());
        assert_eq!(ended.status, "ended", "still sent to its window");
        keep_ended(ended);
        *running().lock().unwrap() = None;
        assert_eq!(current_feed(), None, "not kept while another session ran");
        let source = include_str!("mod.rs");
        let stop = &source[source.find("pub fn stop(app: &AppHandle)").unwrap()..];
        let stop = &stop[..stop.find("\n}").unwrap()];
        assert!(stop.contains("clear_ended();") && stop.contains("w.close()"), "Close clears it and closes the window: {stop}");
        let start = &source[source.find("pub fn start<").unwrap()..];
        let start = &start[..start.find("let (tx, rx)").unwrap()];
        let held = start.find("let mut running = running().lock()").expect("Start takes running's lock");
        assert!(start.find("clear_ended();").is_some_and(|at| at > held), "a new Start clears it under running's lock");
        // The natural end says it ended before the keys go back.
        let thread = &source[source.find("fn spawn_capture(").unwrap()..];
        let thread = &thread[..thread.find("\n}").unwrap()];
        assert!(thread.find("mark_ended(&feed, reason)") < thread.find("unregister_hotkeys(&app)"), "ended is said before the keys go back");
        // The session's own feed says ended under its lock alone, then the copy is kept under running's: never a feed
        // held while waiting for running, which update_feed and current_feed take first.
        assert!(thread.find("let ended = mark_ended(&feed, reason);") < thread.find("keep_ended(ended.clone());"));
        assert!(!thread.contains("feed.lock()"), "no feed lock taken in the capture thread itself");
        let keep = &source[source.find("fn keep_ended(").unwrap()..];
        assert!(!keep[..keep.find("\n}").unwrap()].contains("feed.lock()"), "keep_ended holds no feed lock");
        // Nothing run_session sends gets past its end, or Stop: every send goes through `stop`, checked under the lock.
        let session = &source[source.find("async fn run_session<").unwrap()..source.find("fn pcm_bytes(").unwrap()];
        assert!(!session.contains("feed.lock()"), "every feed change is gated on stop");
        assert_eq!(session.matches("if let Some(mut f) = feed_while_live(&feed, &stop)").count(), 6, "every send");
        assert_eq!(session.matches("emit(&f)").count(), 6);
        let gate = &source[source.find("fn feed_while_live<").unwrap()..];
        let gate = &gate[..gate.find("\n}").unwrap()];
        assert!(gate.find("feed.lock()") < gate.find("stop.load("), "stop is read under the feed's lock: {gate}");
        // Then its own window closes: after the ended feed, only while it is the newest, marked closing first.
        let marked = thread.find("mark_ended(&feed, reason)").unwrap();
        let guard = thread.find("if window_generation() == window {").expect("guarded by its window's number");
        let closing = thread.find("CLOSING.store(window, Ordering::SeqCst);").expect("a quick Start waits for it");
        let close = thread.find("let _ = w.close();").expect("the window closes");
        assert!(marked < guard && guard < closing && closing < close && close < thread.find("unregister_hotkeys(&app)").unwrap());
        let thread = &source[source.find("fn spawn_capture(").unwrap()..];
        assert!(thread[..thread.find("\n}").unwrap()].contains("mark_ended(&feed, reason)"));
    }

    #[test]
    fn a_natural_end_leaves_the_session_s_own_feed_ended_and_nothing_sent_after_it() {
        let _one = SESSION.lock().unwrap_or_else(|p| p.into_inner());
        let feed = Arc::new(Mutex::new(Feed { status: "live".into(), app: "Valorant".into(), hidden: true, ..Default::default() }));
        let stop = AtomicBool::new(false);
        assert!(feed_while_live(&feed, &stop).is_some(), "running: its sends go");
        // The capture ended on its own: stop is set first, then the session's own feed says ended.
        stop.store(true, Ordering::SeqCst);
        let sent = mark_ended(&feed, STOPPED_PLAYING.into());
        let own = feed.lock().unwrap().clone();
        assert_eq!((own.status.as_str(), own.notice.as_deref(), own.hidden), ("ended", Some(STOPPED_PLAYING), false), "what the session holds says ended");
        assert_eq!(own, sent);
        // A late Soniox reply or an error finds stop set: nothing changed, nothing sent.
        assert!(feed_while_live(&feed, &stop).is_none());
        assert_eq!(feed.lock().unwrap().status, "ended");
    }

    #[test]
    fn stop_waits_out_a_send_under_way_and_none_follows() {
        let _one = SESSION.lock().unwrap_or_else(|p| p.into_inner());
        let stop = Arc::new(AtomicBool::new(false));
        let feed: Arc<Mutex<Feed>> = Arc::default();
        *running().lock().unwrap() = Some(Running { stop: stop.clone(), wake: Arc::default(), feed: feed.clone(), window: 1 });
        // A send under way: it passed the gate and holds the feed.
        let sending = feed_while_live(&feed, &stop).expect("running: its sends go");
        let stopper = std::thread::spawn(stop_session);
        std::thread::sleep(Duration::from_millis(100));
        assert!(stop.load(Ordering::SeqCst), "stop is set at once");
        assert!(!stopper.is_finished(), "Stop waits for the send under way");
        drop(sending);
        stopper.join().unwrap();
        assert!(running().lock().unwrap().is_none());
        assert!(feed_while_live(&feed, &stop).is_none(), "nothing sent after Stop");
    }

    #[test]
    fn with_their_voice_off_in_the_call_the_app_is_translated_no_more() {
        let (tx, mut rx) = mpsc::channel::<Vec<i16>>(8);
        let mut offs = [false, true, true, false].into_iter();
        capture_frames(&AtomicBool::new(false), tx, || offs.next().unwrap(), |_, send| {
            send(vec![0.5; FRAME_SAMPLES * 4]);
            Ok(())
        })
        .unwrap();
        let spoken: Vec<bool> = std::iter::from_fn(|| rx.try_recv().ok()).map(|frame| frame.len() == FRAME_SAMPLES && frame.iter().any(|s| *s != 0)).collect();
        assert_eq!(spoken, [true, false, false, true], "from the press to the press, silence");
        // What was heard before the press and still waited leaves as silence too, as long as it was.
        let frame = [1i16, -2, 300];
        assert_eq!(to_send(&frame, true), [0; 6]);
        assert_eq!(to_send(&frame, false), pcm_bytes(&frame));
        let source = include_str!("mod.rs");
        let session = &source[source.find("async fn run_session<").unwrap()..source.find("fn back_off(").unwrap()];
        assert_eq!(session.matches("Message::Binary(").count(), session.matches("Message::Binary(to_send(").count(), "no sound leaves without the question");
        // The window says why, and takes back only its own words.
        let feed = Mutex::new(Feed::default());
        let told = |over: bool, off: bool| {
            let mut told = None;
            tell_voice(&feed, &AtomicBool::new(over), off, |feed| told = Some(feed.notice.clone()));
            told
        };
        assert_eq!(told(false, true), Some(Some(THEIR_VOICE_OFF.to_string())));
        assert_eq!(told(false, false), Some(None));
        feed.lock().unwrap().notice = Some("Reconnecting…".into());
        assert_eq!(told(false, false), Some(Some("Reconnecting…".to_string())));
        assert_eq!(told(true, true), None, "a session that is over says nothing");
    }

    #[test]
    fn stop_ends_the_capture_at_once_while_the_session_backs_off() {
        let _one = SESSION.lock().unwrap_or_else(|p| p.into_inner());
        let stop = Arc::new(AtomicBool::new(false));
        let wake = Arc::new(Notify::new());
        let feed = Arc::new(Mutex::new(Feed { status: "listening".into(), ..Default::default() }));
        *running().lock().unwrap() = Some(Running { stop: stop.clone(), wake: wake.clone(), feed: feed.clone(), window: 1 });
        let (tx, rx) = mpsc::channel::<Vec<i16>>(64);
        let queue = tx.downgrade();
        // The app's sound: someone speaking (a loud 200 Hz tone), 100 ms at a time, as fast as it is taken, until stop.
        let capture_stop = stop.clone();
        let capture = std::thread::spawn(move || {
            let tone: Vec<f32> = (0..FRAME_SAMPLES).map(|i| 0.5 * (i as f32 * 200.0 * std::f32::consts::TAU / 16_000.0).sin()).collect();
            capture_frames(&capture_stop, tx, || false, |stop, send| {
                while !stop.load(Ordering::SeqCst) {
                    send(tone.clone());
                    std::thread::sleep(Duration::from_millis(1));
                }
                Ok(())
            })
        });
        let runtime = tokio::runtime::Builder::new_multi_thread().worker_threads(2).enable_all().build().unwrap();
        let (usage, kept) = kept_usage(Duration::from_secs(30));
        let session = runtime.spawn(run_session(|_: &Feed| {}, rx, stop.clone(), wake, feed.clone(), || false, Mode::Game, Speed::default(), || async {
            Err::<LiveTranslateToken, String>("No server".into())
        }, usage, crate::owner::SignIn::default()));
        // The token fails: the session backs off (2 s) and reads nothing, so the capture's queue fills.
        let until = Instant::now() + Duration::from_secs(5);
        while !(feed.lock().unwrap().status == "reconnecting" && queue.upgrade().is_some_and(|q| q.capacity() == 0)) {
            assert!(Instant::now() < until, "the session backs off with a full queue");
            std::thread::sleep(Duration::from_millis(5));
        }
        std::thread::sleep(Duration::from_millis(50));
        assert!(!capture.is_finished(), "still capturing, its frames dropped, never blocked");
        let pressed = Instant::now();
        stop_session();
        assert_eq!(capture.join().unwrap(), Ok(()));
        let captured_for = pressed.elapsed();
        runtime.block_on(async { tokio::time::timeout(Duration::from_secs(1), session).await }).expect("the session ended").unwrap();
        let session_for = pressed.elapsed();
        assert!(captured_for < Duration::from_millis(200), "the capture ended {captured_for:?} after Stop");
        assert!(session_for < Duration::from_millis(200), "the session ended {session_for:?} after Stop, not after its back-off");
        assert!(queue.upgrade().is_none(), "the queue is gone");
        assert!(kept.lock().unwrap().is_empty(), "no key came: nothing to report");
        // In the source: the capture never waits for room, and every wait of the session that reads no frames (the
        // token, the connect, the back-offs) is raced against stop; the capture's own end wakes it too.
        let source = include_str!("mod.rs");
        let frames = &source[source.find("fn capture_frames(").unwrap()..];
        let frames = &frames[..frames.find("\n}").unwrap()];
        assert!(frames.contains("tx.try_send(frame)") && !frames.contains("blocking_send"), "{frames}");
        let session = &source[source.find("async fn run_session<").unwrap()..source.find("fn back_off(").unwrap()];
        let waits = ["back_off", "refusal_wait"].map(|wait| session.matches(&format!("unless_stopped(&stop, &wake, tokio::time::sleep({wait}(attempt)))")).count());
        assert_eq!(session.matches("tokio::time::sleep(").count(), waits.iter().sum::<usize>());
        assert_eq!(session.matches("tokio::time::sleep(").count(), 3, "every back-off");
        assert!(session.contains("unless_stopped(&stop, &wake, fetch_token())") && session.matches("fetch_token()").count() == session.matches("unless_stopped(&stop, &wake, fetch_token())").count());
        assert!(session.contains("unless_stopped(&stop, &wake, connect)"));
        // Nothing captured before Stop goes out after it: stop is read after the connect, before the config, before
        // each frame, and the live loop's first arm is the stop.
        let connected = &session[session.find("let Ok((ws, _)) = connected else {").unwrap()..];
        let check = connected.find("if stop.load(Ordering::SeqCst) {\n                break 'outer;").expect("stop read after the connect");
        assert!(check < connected.find("protocol::config(&token, speed)").unwrap(), "before the config goes");
        let live = &session[session.find("loop {\n                // A stop ends it at once").unwrap()..];
        let arms = &live[live.find("tokio::select! {").unwrap()..live.find("frame = rx.recv()").unwrap()];
        assert!(arms.contains("biased;") && arms.contains("() = wake.notified() => break 'outer,"), "the stop is the live loop's first arm: {arms}");
        assert_eq!(session.matches("Message::Binary(").count(), session.matches("if stop.load(Ordering::SeqCst) { break 'outer; }\n                            last_audio").count() + 1);
        let thread = &source[source.find("fn spawn_capture(").unwrap()..];
        let thread = &thread[..thread.find("\n}").unwrap()];
        assert!(thread.find("stop.store(true, Ordering::SeqCst);") < thread.find("wake.notify_one();"), "the capture's own end wakes the session");
        let halt = &source[source.find("fn halt(run: &Running)").unwrap()..];
        let halt = &halt[..halt.find("\n}").unwrap()];
        assert!(halt.find("run.stop.store(true") < halt.find("run.wake.notify_one();"), "{halt}");
    }

    /// A usage sink that keeps what it is sent, checkpointing about every `every`.
    fn kept_usage(every: Duration) -> (UsageSink, Arc<Mutex<Vec<UsageStep>>>) {
        let kept: Arc<Mutex<Vec<UsageStep>>> = Arc::default();
        let into = kept.clone();
        (UsageSink::new(every, move |step| into.lock().unwrap().push(step)), kept)
    }

    fn finals(kept: &Mutex<Vec<UsageStep>>) -> Vec<UsageReport> {
        kept.lock().unwrap().iter().filter_map(|step| if let UsageStep::Final(report, _) = step { Some(report.clone()) } else { None }).collect()
    }

    fn checkpoints(kept: &Mutex<Vec<UsageStep>>) -> Vec<UsageReport> {
        kept.lock().unwrap().iter().filter_map(|step| if let UsageStep::Checkpoint(report, _) = step { Some(report.clone()) } else { None }).collect()
    }

    fn key_for(url: &str, grant: &str) -> LiveTranslateToken {
        LiveTranslateToken {
            api_key: "test".into(),
            expires_at: String::new(),
            websocket_url: url.into(),
            model: "stt-rt".into(),
            translation: protocol::TranslationConfig { kind: "one_way".into(), target_language: "en".into() },
            language_hints: Vec::new(),
            grant_id: Some(grant.into()),
        }
    }

    fn speech() -> Vec<i16> {
        gate::to_pcm16(&(0..FRAME_SAMPLES).map(|i| 0.5 * (i as f32 * 200.0 * std::f32::consts::TAU / 16_000.0).sin()).collect::<Vec<_>>(), 16_000)
    }

    /// Waits (at most 5 s) until `done` holds.
    fn until(what: &str, done: impl Fn() -> bool) {
        let deadline = Instant::now() + Duration::from_secs(5);
        while !done() {
            assert!(Instant::now() < deadline, "{what}");
            std::thread::sleep(Duration::from_millis(5));
        }
    }

    /// From 15 January 2027 Soniox refuses a key sent only in the first message (MA-01): a session against a stand-in on
    /// this computer opens with the key as `Authorization: Bearer` (the one way: not also in the protocols list), and its
    /// first frame, the configuration, does not carry it.
    // The handshake callback's error type is tungstenite's, as it is.
    #[allow(clippy::result_large_err)]
    #[test]
    fn the_key_goes_with_the_connection_and_the_first_frame_never_carries_it() {
        use tokio_tungstenite::tungstenite::handshake::server::{Request, Response};
        let _one = SESSION.lock().unwrap_or_else(|p| p.into_inner());
        let runtime = tokio::runtime::Builder::new_multi_thread().worker_threads(2).enable_all().build().unwrap();
        let stop = Arc::new(AtomicBool::new(false));
        let wake = Arc::new(Notify::new());
        let feed: Arc<Mutex<Feed>> = Arc::default();
        *running().lock().unwrap() = Some(Running { stop: stop.clone(), wake: wake.clone(), feed: feed.clone(), window: 1 });
        let listener = runtime.block_on(tokio::net::TcpListener::bind("127.0.0.1:0")).unwrap();
        let url = format!("ws://{}", listener.local_addr().unwrap());
        let seen: Arc<Mutex<(Option<String>, Option<String>)>> = Arc::default();
        let keep = seen.clone();
        let (got_tx, mut got_rx) = mpsc::unbounded_channel::<Message>();
        let server = runtime.spawn(async move {
            let (socket, _) = listener.accept().await.unwrap();
            let mut ws = tokio_tungstenite::accept_hdr_async(socket, move |request: &Request, response: Response| {
                let header = |name: &str| request.headers().get(name).and_then(|v| v.to_str().ok()).map(str::to_string);
                *keep.lock().unwrap() = (header("Authorization"), header("Sec-WebSocket-Protocol"));
                Ok(response)
            })
            .await
            .unwrap();
            while let Some(Ok(message)) = ws.next().await {
                if !matches!(message, Message::Close(_)) {
                    let _ = got_tx.send(message);
                }
            }
        });
        let token = LiveTranslateToken {
            api_key: "snx_temp_live".into(),
            expires_at: String::new(),
            websocket_url: url,
            model: "stt-rt-v6".into(),
            translation: protocol::TranslationConfig { kind: "one_way".into(), target_language: "en".into() },
            language_hints: Vec::new(),
            grant_id: None,
        };
        let (tx, rx) = mpsc::channel::<Vec<i16>>(64);
        tx.try_send(speech()).unwrap();
        let (usage, _kept) = kept_usage(Duration::from_secs(60));
        let session = runtime.spawn(run_session(|_: &Feed| {}, rx, stop.clone(), wake, feed, || false, Mode::Game, Speed::default(), move || {
            let token = token.clone();
            async move { Ok(token) }
        }, usage, crate::owner::SignIn::default()));
        let first = runtime.block_on(async { tokio::time::timeout(Duration::from_secs(5), got_rx.recv()).await }).expect("the config arrives");
        stop_session();
        runtime.block_on(async { tokio::time::timeout(Duration::from_secs(5), session).await }).expect("the session ended").unwrap();
        runtime.block_on(async { tokio::time::timeout(Duration::from_secs(5), server).await }).expect("the stream closed").unwrap();
        drop(tx);
        *running().lock().unwrap() = None;
        assert_eq!(*seen.lock().unwrap(), (Some("Bearer snx_temp_live".to_string()), None), "the key with the connection, one way only");
        let Some(Message::Text(config)) = first else { panic!("the config first: {first:?}") };
        assert!(!config.contains("api_key") && !config.contains("snx_temp_live"), "no frame carries the key: {config}");
    }

    /// Soniox refuses a key only after the stream opened (an error frame): the next key is asked for after a wait that
    /// grows each time, and only a reply, not an open stream, starts the waits again. A ping or an empty frame before the
    /// first reply ends nothing: a stream it ended would count as refused, and the third wait would be the longest.
    #[test]
    fn after_a_refusal_on_an_open_stream_each_wait_is_longer_until_a_reply_comes() {
        let _one = SESSION.lock().unwrap_or_else(|p| p.into_inner());
        let runtime = tokio::runtime::Builder::new_multi_thread().worker_threads(2).enable_all().build().unwrap();
        let stop = Arc::new(AtomicBool::new(false));
        let wake = Arc::new(Notify::new());
        let feed: Arc<Mutex<Feed>> = Arc::default();
        *running().lock().unwrap() = Some(Running { stop: stop.clone(), wake: wake.clone(), feed: feed.clone(), window: 1 });
        let listener = runtime.block_on(tokio::net::TcpListener::bind("127.0.0.1:0")).unwrap();
        let url = format!("ws://{}", listener.local_addr().unwrap());
        let (opened_tx, mut opened) = mpsc::unbounded_channel::<Instant>();
        let server = runtime.spawn(async move {
            const REFUSED: &str = r#"{"error_code":401,"error_message":"unauthenticated"}"#;
            const REPLY: &str = r#"{"tokens":[{"text":"Hello","is_final":true,"translation_status":"translation"}]}"#;
            // The second one is closed without a word: refused as well.
            for (replies, closed) in [(vec![REFUSED], false), (vec![], true), (vec![REPLY, REFUSED], false), (vec![], false)] {
                let (socket, _) = listener.accept().await.unwrap();
                let mut ws = tokio_tungstenite::accept_async(socket).await.unwrap();
                let _ = opened_tx.send(Instant::now());
                // The configuration first, as Soniox reads it.
                let _ = ws.next().await;
                for nothing in [Message::Ping("still there".into()), Message::Pong(Vec::new().into()), Message::Binary(Vec::new().into())] {
                    let _ = ws.send(nothing).await;
                }
                for reply in replies {
                    let _ = ws.send(Message::Text(reply.into())).await;
                }
                if closed {
                    let _ = ws.close(None).await;
                }
                while let Some(Ok(_)) = ws.next().await {}
            }
        });
        let token = LiveTranslateToken {
            api_key: "test".into(),
            expires_at: "2099-01-01T00:00:00Z".into(),
            websocket_url: url,
            model: "stt-rt".into(),
            translation: protocol::TranslationConfig { kind: "one_way".into(), target_language: "en".into() },
            language_hints: Vec::new(),
            grant_id: None,
        };
        // What the window says, each once.
        type Said = Vec<(String, Option<String>)>;
        let said: Arc<Mutex<Said>> = Arc::default();
        let says = said.clone();
        let emit = move |f: &Feed| {
            let now = (f.status.clone(), f.notice.clone());
            let mut said = says.lock().unwrap();
            if said.last() != Some(&now) {
                said.push(now);
            }
        };
        let (tx, rx) = mpsc::channel::<Vec<i16>>(64);
        let (talking, talk) = (stop.clone(), tx.clone());
        let speaker = std::thread::spawn(move || {
            while !talking.load(Ordering::SeqCst) {
                let _ = talk.try_send(speech());
                std::thread::sleep(Duration::from_millis(20));
            }
        });
        let asked = Arc::new(std::sync::atomic::AtomicUsize::new(0));
        let count = asked.clone();
        let (usage, _kept) = kept_usage(Duration::from_secs(60));
        let session = runtime.spawn(run_session(emit, rx, stop.clone(), wake, feed, || false, Mode::Game, Speed::default(), move || {
            count.fetch_add(1, Ordering::SeqCst);
            let token = token.clone();
            async move { Ok(token) }
        }, usage, crate::owner::SignIn::default()));
        let mut at = Vec::new();
        for _ in 0..4 {
            at.push(runtime.block_on(async { tokio::time::timeout(Duration::from_secs(15), opened.recv()).await }).expect("the next stream opens").unwrap());
        }
        stop_session();
        runtime.block_on(async { tokio::time::timeout(Duration::from_secs(5), session).await }).expect("the session ended").unwrap();
        runtime.block_on(async { tokio::time::timeout(Duration::from_secs(5), server).await }).expect("the stream closed").unwrap();
        speaker.join().unwrap();
        drop(tx);
        *running().lock().unwrap() = None;
        let waits: Vec<Duration> = at.windows(2).map(|two| two[1] - two[0]).collect();
        assert!(waits[0] >= refusal_wait(1) && waits[1] >= refusal_wait(2), "each refusal waits longer: {waits:?}");
        assert!(waits[2] >= refusal_wait(1) && waits[2] < refusal_wait(3), "a reply came in between: the waits start again: {waits:?}");
        let (live, wait) = (("live".to_string(), None), ("reconnecting".to_string(), Some("Reconnecting…".to_string())));
        let said = said.lock().unwrap();
        // The fourth stream is stopped as it opens: whether it still says live is chance.
        assert_eq!(said[..6], [live.clone(), wait.clone(), live.clone(), wait.clone(), live, wait], "it never says live while it waits");
        assert_eq!(asked.load(Ordering::SeqCst), 4, "one key for each stream");
    }

    /// A Soniox stand-in on this computer: runs a session against it until Stop, and gives what the session sent it after
    /// Stop, how long the session took to end after it, and the usage it reported (checkpoints about every `every`).
    /// `in_handshake`: Stop lands while the connect completes (stop set as the session's connect is decided, before its
    /// config could go); else once the session is live, `live_for` after its speech went.
    // The handshake callback's error type is tungstenite's, as it is.
    #[allow(clippy::result_large_err)]
    fn session_against_a_local_stream(in_handshake: bool, live_for: Duration, every: Duration) -> (Vec<Message>, Duration, Vec<UsageStep>) {
        let _one = SESSION.lock().unwrap_or_else(|p| p.into_inner());
        let runtime = tokio::runtime::Builder::new_multi_thread().worker_threads(2).enable_all().build().unwrap();
        let stop = Arc::new(AtomicBool::new(false));
        let wake = Arc::new(Notify::new());
        let feed: Arc<Mutex<Feed>> = Arc::default();
        *running().lock().unwrap() = Some(Running { stop: stop.clone(), wake: wake.clone(), feed: feed.clone(), window: 1 });
        let listener = runtime.block_on(tokio::net::TcpListener::bind("127.0.0.1:0")).unwrap();
        let url = format!("ws://{}", listener.local_addr().unwrap());
        let (got_tx, mut got_rx) = mpsc::unbounded_channel::<Message>();
        let server_stop = stop.clone();
        let server = runtime.spawn(async move {
            let (socket, _) = listener.accept().await.unwrap();
            let mut ws = tokio_tungstenite::accept_hdr_async(socket, |_: &_, response| {
                if in_handshake {
                    // Stop between the connect's race and what follows it: only the flag is seen from here on.
                    server_stop.store(true, Ordering::SeqCst);
                }
                Ok(response)
            })
            .await
            .unwrap();
            while let Some(Ok(message)) = ws.next().await {
                if !matches!(message, Message::Close(_)) {
                    let _ = got_tx.send(message);
                }
            }
        });
        let token = LiveTranslateToken {
            api_key: "test".into(),
            expires_at: String::new(),
            websocket_url: url,
            model: "stt-rt".into(),
            translation: protocol::TranslationConfig { kind: "one_way".into(), target_language: "en".into() },
            language_hints: Vec::new(),
            grant_id: Some("01JGRANT0000000000000000LT".into()),
        };
        let (tx, rx) = mpsc::channel::<Vec<i16>>(64);
        // One frame of speech: the session's first; the live loop then has nothing to read.
        tx.try_send(speech()).unwrap();
        let (usage, kept) = kept_usage(every);
        let session = runtime.spawn(run_session(|_: &Feed| {}, rx, stop.clone(), wake, feed, || false, Mode::Game, Speed::default(), move || {
            let token = token.clone();
            async move { Ok(token) }
        }, usage, crate::owner::SignIn::default()));
        let pressed = if in_handshake {
            Instant::now()
        } else {
            // Live: the config and the speech went out; then Stop, with the capture still open and nothing more to read.
            let first = runtime.block_on(async { tokio::time::timeout(Duration::from_secs(5), got_rx.recv()).await }).expect("the config arrives");
            assert!(matches!(first, Some(Message::Text(_))), "the config first: {first:?}");
            let audio = runtime.block_on(async { tokio::time::timeout(Duration::from_secs(5), got_rx.recv()).await }).expect("the speech arrives");
            assert!(matches!(audio, Some(Message::Binary(_))), "then the speech: {audio:?}");
            std::thread::sleep(live_for);
            let pressed = Instant::now();
            stop_session();
            pressed
        };
        runtime.block_on(async { tokio::time::timeout(Duration::from_secs(5), session).await }).expect("the session ended").unwrap();
        let ended_after = pressed.elapsed();
        runtime.block_on(async { tokio::time::timeout(Duration::from_secs(5), server).await }).expect("the stream closed").unwrap();
        drop(tx);
        *running().lock().unwrap() = None;
        let mut after = Vec::new();
        while let Ok(message) = got_rx.try_recv() {
            after.push(message);
        }
        let usage = kept.lock().unwrap().clone();
        (after, ended_after, usage)
    }

    /// A Soniox stand-in on this computer behind keys that may have run out: the first key `first` (its stream on a port
    /// nothing listens on, its time over when `ran_out`), the next ones at the stand-in, over when `next_ran_out` (then on
    /// the same dead port). Returns how many keys were asked for, the statuses the window was sent, and the usage.
    fn keys_that_ran_out(ran_out: bool, next_ran_out: bool) -> (usize, Vec<String>, Vec<UsageStep>) {
        let _one = SESSION.lock().unwrap_or_else(|p| p.into_inner());
        let runtime = tokio::runtime::Builder::new_multi_thread().worker_threads(2).enable_all().build().unwrap();
        let stop = Arc::new(AtomicBool::new(false));
        let wake = Arc::new(Notify::new());
        let feed: Arc<Mutex<Feed>> = Arc::default();
        *running().lock().unwrap() = Some(Running { stop: stop.clone(), wake: wake.clone(), feed: feed.clone(), window: 1 });
        let dead = {
            let listener = std::net::TcpListener::bind("127.0.0.1:0").unwrap();
            format!("ws://{}", listener.local_addr().unwrap())
        };
        let listener = runtime.block_on(tokio::net::TcpListener::bind("127.0.0.1:0")).unwrap();
        let url = format!("ws://{}", listener.local_addr().unwrap());
        let (got_tx, mut got_rx) = mpsc::unbounded_channel::<Message>();
        runtime.spawn(async move {
            let Ok((socket, _)) = listener.accept().await else { return };
            let mut ws = tokio_tungstenite::accept_async(socket).await.unwrap();
            while let Some(Ok(message)) = ws.next().await {
                let _ = got_tx.send(message);
            }
        });
        let over = |key: LiveTranslateToken, over: bool| LiveTranslateToken { expires_at: if over { "2000-01-01T00:00:00Z" } else { "2999-01-01T00:00:00Z" }.into(), ..key };
        let first = over(key_for(&dead, "G-OLD"), ran_out);
        let next = if next_ran_out { over(key_for(&dead, "G-NEW"), true) } else { over(key_for(&url, "G-NEW"), false) };
        let asked = Arc::new(std::sync::atomic::AtomicUsize::new(0));
        let counted = asked.clone();
        let fetch = move || {
            let key = if counted.fetch_add(1, Ordering::SeqCst) == 0 { first.clone() } else { next.clone() };
            async move { Ok(key) }
        };
        let shown = Arc::new(Mutex::new(Vec::<String>::new()));
        let seen = shown.clone();
        let (tx, rx) = mpsc::channel::<Vec<i16>>(64);
        tx.try_send(speech()).unwrap();
        let (usage, kept) = kept_usage(Duration::from_secs(30));
        let session = runtime.spawn(run_session(move |f: &Feed| seen.lock().unwrap().push(f.status.clone()), rx, stop.clone(), wake, feed, || false, Mode::Game, Speed::default(), fetch, usage, crate::owner::SignIn::default()));
        if ran_out && !next_ran_out {
            // The new key's stream: its config, then the first words, sent again.
            for what in ["the config", "the speech"] {
                runtime.block_on(async { tokio::time::timeout(Duration::from_secs(5), got_rx.recv()).await }).unwrap_or_else(|_| panic!("{what} arrives"));
            }
        } else {
            until("the window hears of the failure", || shown.lock().unwrap().iter().any(|s| s == "reconnecting"));
            // The back-off (2 s) and no speech after it: nothing more is asked for meanwhile.
            std::thread::sleep(Duration::from_millis(300));
        }
        stop_session();
        runtime.block_on(async { tokio::time::timeout(Duration::from_secs(5), session).await }).expect("the session ended").unwrap();
        drop(tx);
        *running().lock().unwrap() = None;
        let statuses = shown.lock().unwrap().clone();
        let usage = kept.lock().unwrap().clone();
        (asked.load(Ordering::SeqCst), statuses, usage)
    }

    #[test]
    fn a_key_that_ran_out_before_its_stream_opened_is_asked_for_again_once_before_anything_is_said() {
        // API 2.0.0-by: a slow network let the key's time run out; a new one opens the stream, the window never hears.
        let (asked, statuses, usage) = keys_that_ran_out(true, false);
        assert_eq!(asked, 2, "one more key");
        assert!(!statuses.iter().any(|s| s == "reconnecting"), "nothing said: {statuses:?}");
        assert!(statuses.iter().any(|s| s == "live"), "{statuses:?}");
        let reports: Vec<(Option<String>, bool)> = usage.iter().filter_map(|step| match step {
            UsageStep::Final(report, _) => Some((report.grant_id.clone(), report.streamed_ms > 0)),
            UsageStep::Checkpoint(..) => None,
        }).collect();
        assert_eq!(reports, [(Some("G-OLD".into()), false), (Some("G-NEW".into()), true)], "the key that ran out at 0 ms, the new one as it streamed");
        // Once: the new key's time ran out too, and the window hears of it as before (the back-off follows).
        let (asked, statuses, usage) = keys_that_ran_out(true, true);
        assert_eq!(asked, 2, "never a third key for it");
        assert!(statuses.iter().any(|s| s == "reconnecting"), "{statuses:?}");
        assert_eq!(usage.iter().filter(|s| matches!(s, UsageStep::Final(..))).count(), 2);
        // A key whose time has not run out: its failed connect is told as before, no new key at once.
        let (asked, statuses, _) = keys_that_ran_out(false, false);
        assert_eq!(asked, 1);
        assert!(statuses.iter().any(|s| s == "reconnecting"), "{statuses:?}");
    }

    #[test]
    fn stop_just_after_the_connect_sends_nothing() {
        let (sent, _, usage) = session_against_a_local_stream(true, Duration::ZERO, Duration::from_secs(30));
        assert!(sent.is_empty(), "nothing goes out after Stop, not even the config: {sent:?}");
        // Its key is still reported (API 2.0.0-bx): Stop cut it before its stream opened, so 0 ms, naming its grant.
        let [UsageStep::Final(report, _)] = usage.as_slice() else { panic!("one report for the one key: {usage:?}") };
        assert_eq!((report.streamed_ms, report.grant_id.as_deref()), (0, Some("01JGRANT0000000000000000LT")));
        assert_eq!((report.use_case.as_str(), report.provider.as_str(), report.channels), ("game_translate", "soniox", 1));
    }

    #[test]
    fn stop_while_live_ends_the_stream_at_once() {
        // Nothing to read, no reply, the keepalive 10 s off: only the stop arm ends it this soon.
        let (sent, ended_after, usage) = session_against_a_local_stream(false, Duration::ZERO, Duration::from_secs(30));
        assert!(ended_after < Duration::from_millis(200), "the session ended {ended_after:?} after Stop");
        assert!(sent.is_empty(), "nothing goes out after Stop: {sent:?}");
        // Its key's one report: the time its stream was open (API 2.0.0-bx).
        let [UsageStep::Final(report, _)] = usage.as_slice() else { panic!("one report for the one key: {usage:?}") };
        assert!(report.streamed_ms >= 1, "{report:?}");
        assert_eq!((report.use_case.as_str(), report.grant_id.as_deref()), ("game_translate", Some("01JGRANT0000000000000000LT")));
    }

    #[test]
    fn a_live_stream_is_checkpointed_under_the_report_id_of_its_final_report() {
        // Checkpoints every 100 ms here (30 s in the app) over a stream live for about half a second.
        let (_, _, usage) = session_against_a_local_stream(false, Duration::from_millis(550), Duration::from_millis(100));
        let kept = Mutex::new(usage);
        let (points, last) = (checkpoints(&kept), finals(&kept));
        let [last] = last.as_slice() else { panic!("one final report: {kept:?}") };
        assert!(points.len() >= 3, "checkpoints while it streamed: {points:?}");
        assert!(matches!(kept.lock().unwrap().last(), Some(UsageStep::Final(..))), "the final report comes last");
        for point in &points {
            assert_eq!(point.report_id, last.report_id, "never under another report_id");
            assert_eq!((point.grant_id.as_deref(), point.use_case.as_str(), point.channels), (Some("01JGRANT0000000000000000LT"), "game_translate", 1));
        }
        assert!(points.windows(2).all(|w| w[0].streamed_ms <= w[1].streamed_ms), "streamed so far, growing: {points:?}");
        assert!(points[0].streamed_ms >= 50 && points.last().unwrap().streamed_ms <= last.streamed_ms, "{points:?} then {last:?}");
        assert!(last.streamed_ms >= 500, "{last:?}");
    }

    #[test]
    fn a_key_whose_connect_failed_is_reported_at_0_ms_and_each_key_once() {
        let _one = SESSION.lock().unwrap_or_else(|p| p.into_inner());
        let runtime = tokio::runtime::Builder::new_multi_thread().worker_threads(2).enable_all().build().unwrap();
        // Nobody listens there: the connect is refused.
        let closed = runtime.block_on(tokio::net::TcpListener::bind("127.0.0.1:0")).unwrap();
        let url = format!("ws://{}", closed.local_addr().unwrap());
        drop(closed);
        let stop = Arc::new(AtomicBool::new(false));
        let wake = Arc::new(Notify::new());
        let feed: Arc<Mutex<Feed>> = Arc::default();
        *running().lock().unwrap() = Some(Running { stop: stop.clone(), wake: wake.clone(), feed: feed.clone(), window: 1 });
        let (tx, rx) = mpsc::channel::<Vec<i16>>(64);
        tx.try_send(speech()).unwrap();
        let (usage, kept) = kept_usage(Duration::from_secs(30));
        let fetched = Arc::new(std::sync::atomic::AtomicUsize::new(0));
        let asked = fetched.clone();
        let session = runtime.spawn(run_session(|_: &Feed| {}, rx, stop.clone(), wake, feed, || false, Mode::Game, Speed::default(), move || {
            let n = asked.fetch_add(1, Ordering::SeqCst) + 1;
            let token = key_for(&url, &format!("G{n}"));
            async move { Ok(token) }
        }, usage, crate::owner::SignIn::default()));
        until("the failed key is reported", || !finals(&kept).is_empty());
        // Reported before the back-off (2 s), not after it.
        assert_eq!(fetched.load(Ordering::SeqCst), 1);
        stop_session();
        runtime.block_on(async { tokio::time::timeout(Duration::from_secs(1), session).await }).expect("the session ended").unwrap();
        let reports = finals(&kept);
        let [report] = reports.as_slice() else { panic!("one report for the one key: {reports:?}") };
        assert_eq!((report.streamed_ms, report.grant_id.as_deref(), report.use_case.as_str()), (0, Some("G1"), "game_translate"));
        assert!(checkpoints(&kept).is_empty(), "no stream: nothing to checkpoint");
        *running().lock().unwrap() = None;
        drop(tx);
    }

    #[test]
    fn each_key_a_stream_used_gets_its_own_report_once() {
        let _one = SESSION.lock().unwrap_or_else(|p| p.into_inner());
        let runtime = tokio::runtime::Builder::new_multi_thread().worker_threads(2).enable_all().build().unwrap();
        let listener = runtime.block_on(tokio::net::TcpListener::bind("127.0.0.1:0")).unwrap();
        let url = format!("ws://{}", listener.local_addr().unwrap());
        let (got_tx, mut got_rx) = mpsc::unbounded_channel::<Message>();
        // The first key's stream is closed by the far end at once; the second's stays open until Stop.
        let server = runtime.spawn(async move {
            let (socket, _) = listener.accept().await.unwrap();
            let mut first = tokio_tungstenite::accept_async(socket).await.unwrap();
            let _ = first.close(None).await;
            while first.next().await.is_some() {}
            let (socket, _) = listener.accept().await.unwrap();
            let mut second = tokio_tungstenite::accept_async(socket).await.unwrap();
            while let Some(Ok(message)) = second.next().await {
                if !matches!(message, Message::Close(_)) {
                    let _ = got_tx.send(message);
                }
            }
        });
        let stop = Arc::new(AtomicBool::new(false));
        let wake = Arc::new(Notify::new());
        let feed: Arc<Mutex<Feed>> = Arc::default();
        *running().lock().unwrap() = Some(Running { stop: stop.clone(), wake: wake.clone(), feed: feed.clone(), window: 1 });
        let (tx, rx) = mpsc::channel::<Vec<i16>>(64);
        tx.try_send(speech()).unwrap();
        let (usage, kept) = kept_usage(Duration::from_secs(30));
        let fetched = Arc::new(std::sync::atomic::AtomicUsize::new(0));
        let asked = fetched.clone();
        let session = runtime.spawn(run_session(|_: &Feed| {}, rx, stop.clone(), wake, feed, || false, Mode::Game, Speed::default(), move || {
            let n = asked.fetch_add(1, Ordering::SeqCst) + 1;
            let token = key_for(&url, &format!("G{n}"));
            async move { Ok(token) }
        }, usage, crate::owner::SignIn::default()));
        until("the first key's stream ended and was reported", || finals(&kept).len() == 1);
        // Someone speaks again: a new key, a new stream.
        tx.try_send(speech()).unwrap();
        let config = runtime.block_on(async { tokio::time::timeout(Duration::from_secs(5), got_rx.recv()).await }).expect("the second stream's config");
        assert!(matches!(config, Some(Message::Text(_))), "{config:?}");
        stop_session();
        runtime.block_on(async { tokio::time::timeout(Duration::from_secs(1), session).await }).expect("the session ended").unwrap();
        runtime.block_on(async { tokio::time::timeout(Duration::from_secs(5), server).await }).expect("the streams closed").unwrap();
        assert_eq!(fetched.load(Ordering::SeqCst), 2);
        let reports = finals(&kept);
        let grants: Vec<Option<&str>> = reports.iter().map(|r| r.grant_id.as_deref()).collect();
        assert_eq!(grants, [Some("G1"), Some("G2")], "one report per key, each naming its own grant");
        assert_ne!(reports[0].report_id, reports[1].report_id);
        assert!(reports.iter().all(|r| r.streamed_ms >= 1 && r.use_case == "game_translate"), "{reports:?}");
        *running().lock().unwrap() = None;
        drop(tx);
    }

    #[test]
    fn a_key_that_comes_after_stop_is_reported_at_0_ms() {
        let runtime = tokio::runtime::Builder::new_multi_thread().worker_threads(2).enable_all().build().unwrap();
        let (usage, kept) = kept_usage(Duration::from_secs(30));
        let fetch = reporting_late_keys(
            || async {
                tokio::time::sleep(Duration::from_millis(100)).await;
                Ok(key_for("wss://example.test", "G9"))
            },
            Mode::Watch,
            usage,
            crate::owner::SignIn::default(),
        );
        let (stop, wake) = (AtomicBool::new(false), Notify::new());
        runtime.block_on(async {
            // Stop while the key is asked for: the session goes on without it.
            let asked = fetch();
            wake.notify_one();
            assert!(unless_stopped(&stop, &wake, asked).await.is_none());
            tokio::time::sleep(Duration::from_millis(400)).await;
        });
        let reports = finals(&kept);
        let [report] = reports.as_slice() else { panic!("the key that came is reported once: {reports:?}") };
        assert_eq!((report.streamed_ms, report.grant_id.as_deref(), report.use_case.as_str()), (0, Some("G9"), "watch_translate"));
        // A key the session takes is its own: nothing is reported for it here.
        let (usage, kept) = kept_usage(Duration::from_secs(30));
        let fetch = reporting_late_keys(|| async { Ok(key_for("wss://example.test", "G10")) }, Mode::Game, usage, crate::owner::SignIn::default());
        let token = runtime.block_on(async { fetch().await }).unwrap();
        assert_eq!(token.grant_id.as_deref(), Some("G10"));
        runtime.block_on(async { tokio::time::sleep(Duration::from_millis(100)).await });
        assert!(kept.lock().unwrap().is_empty(), "{:?}", kept.lock().unwrap());
        // The app's session asks through it.
        let source = include_str!("mod.rs");
        let start = &source[source.find("pub fn start<").unwrap()..source.find("/// The session: frames to Soniox").unwrap()];
        assert!(start.contains("let fetch_token = reporting_late_keys(fetch_token, mode, usage.clone(), sign_in.clone());"), "{start}");
        let session = &source[source.find("async fn run_session<").unwrap()..source.find("fn back_off(").unwrap()];
        assert_eq!(session.matches("KeyUsage::new(").count(), 3, "one report per key fetched: the first, and the one asked again once when it ran out (at its connect or its first reply)");
    }

    #[test]
    fn a_key_s_reports_are_the_account_s_it_was_asked_for_as() {
        use crate::owner::{Owner, SignIn};
        let a = SignIn { number: 1, signed_in: true, owner: Some(Owner::new("https://ledger.example.test", Some("ayesha@example.test"))) };
        let owners = |kept: &Arc<Mutex<Vec<UsageStep>>>| -> Vec<SignIn> {
            kept.lock().unwrap().iter().map(|step| match step {
                UsageStep::Checkpoint(_, sign_in) | UsageStep::Final(_, sign_in) => sign_in.clone(),
            }).collect()
        };
        // The session's sign-in, read with its API client at start: whoever signs in while its stream runs, its
        // checkpoint and its report stay Ayesha's.
        let (usage, kept) = kept_usage(Duration::from_secs(30));
        let mut key = KeyUsage::new(Mode::Game, Some("G1".into()), a.clone(), usage);
        key.connected();
        key.checkpoint();
        drop(key);
        assert_eq!(owners(&kept), [a.clone(), a.clone()]);
        // A key that comes after Stop let the session go: Ayesha's too.
        let runtime = tokio::runtime::Builder::new_multi_thread().worker_threads(2).enable_all().build().unwrap();
        let (usage, kept) = kept_usage(Duration::from_secs(30));
        let fetch = reporting_late_keys(
            || async {
                tokio::time::sleep(Duration::from_millis(50)).await;
                Ok(key_for("wss://example.test", "G2"))
            },
            Mode::Watch,
            usage,
            a.clone(),
        );
        runtime.block_on(async {
            drop(fetch());
            tokio::time::sleep(Duration::from_millis(300)).await;
        });
        assert_eq!(owners(&kept), [a]);
        // In the app: the sign-in is read with the client at start, never when a key comes.
        let source = include_str!("mod.rs");
        let session = &source[source.find("async fn run_session<").unwrap()..source.find("fn back_off(").unwrap()];
        assert!(session.contains("KeyUsage::new(mode, token.grant_id.clone(), sign_in.clone(), usage.clone())"), "{session}");
        let commands = include_str!("../commands.rs");
        let begin = &commands[commands.find("pub async fn translate_start(").unwrap()..];
        let begin = &begin[..begin.find("\n}\n").unwrap()];
        assert!(begin.contains("let (api, sign_in) = state.api_signed_in()?;"), "{begin}");
        assert!(begin.contains("crate::translate::start(app.clone(), pid, name, mode, speed, sign_in, fetch)"), "{begin}");
    }

    #[test]
    fn a_start_that_someone_signing_in_or_out_overtook_asks_no_key_and_does_not_go_on() {
        // Security review: the sign-in can change while the window is made; no key is asked for as the one before.
        let runtime = tokio::runtime::Builder::new_multi_thread().worker_threads(2).enable_all().build().unwrap();
        let here = Arc::new(std::sync::atomic::AtomicU64::new(7));
        let asked = Arc::new(std::sync::atomic::AtomicUsize::new(0));
        let fetch = {
            let (here, asked) = (here.clone(), asked.clone());
            asking_in(7, move || here.load(Ordering::SeqCst), move || {
                asked.fetch_add(1, Ordering::SeqCst);
                async { Ok(key_for("wss://example.test", "G1")) }
            })
        };
        runtime.block_on(async {
            assert_eq!(fetch().await.unwrap().grant_id.as_deref(), Some("G1"), "the same sign-in: asked");
            // Someone signs out (or in as anyone): the next key is not asked for.
            here.store(8, Ordering::SeqCst);
            assert_eq!(fetch().await.unwrap_err(), SIGNED_IN_SINCE);
            // Even signing in again: what the start read was the sign-in before.
            here.store(9, Ordering::SeqCst);
            assert!(fetch().await.is_err());
        });
        assert_eq!(asked.load(Ordering::SeqCst), 1, "one request, in the sign-in it was asked for in");
        // In the app: the sign-in is read with the client; each key is asked through `asking_in`; the sign-in is read
        // again once the window is made, before the session registers, and once more after (a stop the sign-in sent
        // before the session registered found nothing to stop).
        let commands = include_str!("../commands.rs");
        let begin = &commands[commands.find("pub async fn translate_start(").unwrap()..];
        let begin = &begin[..begin.find("\n}\n").unwrap()];
        let at = |needle: &str| begin.find(needle).unwrap_or_else(|| panic!("{needle}: {begin}"));
        let read = at("let (api, sign_in) = state.api_signed_in()?;");
        let fetch = at("crate::translate::asking_in(number,");
        let window = at("crate::overlay::create_translate_window(&builder, watch)");
        let before = at("if state.sign_in_number() != number {");
        let start = at("crate::translate::start(app.clone(), pid, name, mode, speed, sign_in, fetch)");
        let after = start + begin[start..].find("if state.sign_in_number() != number {").expect("checked after it registered");
        let hotkeys = at("crate::translate::register_hotkeys(&app);");
        assert!(read < fetch && fetch < window && window < before && before < start && start < after && after < hotkeys, "{begin}");
        for check in [&begin[before..start], &begin[after..hotkeys]] {
            assert!(check.contains("crate::translate::stop(&app);") && check.contains("return Err(AppError::msg(crate::translate::SIGNED_IN_SINCE));"), "{check}");
        }
    }

    #[test]
    fn a_key_s_report_is_live_translate_s_own_on_soniox_and_names_its_grant() {
        let at = "2026-12-23T04:00:00Z";
        for (mode, use_case) in [(Mode::Game, "game_translate"), (Mode::Watch, "watch_translate")] {
            assert_eq!(mode.use_case(), format!("{}_translate", mode.key()));
            let report = key_report(mode, "k1", Some("G1".into()), 61_000, at);
            assert_eq!((report.use_case.as_str(), report.provider.as_str(), report.channels, report.streamed_ms), (use_case, "soniox", 1, 61_000));
            assert_eq!((report.report_id.as_str(), report.grant_id.as_deref(), report.session_id.as_deref(), report.ended_at.as_str()), ("k1", Some("G1"), None, at));
        }
        // From a server that keeps no grant: left out of what is sent.
        let sent = serde_json::to_value(key_report(Mode::Game, "k2", None, 0, at)).unwrap();
        assert!(sent.get("grant_id").is_none(), "{sent}");
        assert_eq!(sent["streamed_ms"], 0);
        assert_eq!(key_report(Mode::Game, "k3", None, u64::MAX, at).streamed_ms, 86_400_000, "at most a day per channel");
    }

    #[test]
    fn a_stop_given_before_the_session_waits_is_not_missed() {
        let runtime = tokio::runtime::Builder::new_current_thread().enable_all().build().unwrap();
        let stop = AtomicBool::new(false);
        let wake = Notify::new();
        // Signalled between the check and the wait: the signal is kept.
        wake.notify_one();
        let started = Instant::now();
        let out = runtime.block_on(async { unless_stopped(&stop, &wake, tokio::time::sleep(Duration::from_secs(30))).await });
        assert_eq!(out, None);
        assert!(started.elapsed() < Duration::from_secs(1));
        stop.store(true, Ordering::SeqCst);
        assert_eq!(runtime.block_on(unless_stopped(&stop, &wake, async { 1 })), None, "stopped: nothing more starts");
        assert_eq!(back_off(1), Duration::from_secs(2));
        assert_eq!(back_off(9), Duration::from_secs(30));
        assert_eq!([1, 2, 3, 4, 5, 6, 7, 40].map(|attempt| refusal_wait(attempt).as_secs()), [1, 2, 4, 8, 16, 32, 60, 60]);
    }

    #[test]
    fn a_window_gone_any_way_ends_the_session_and_its_keys() {
        let _one = SESSION.lock().unwrap_or_else(|p| p.into_inner());
        let stop = Arc::new(AtomicBool::new(false));
        *running().lock().unwrap() = Some(Running { stop: stop.clone(), wake: Arc::default(), feed: Arc::default(), window: 1 });
        stop_session();
        assert!(stop.load(Ordering::SeqCst), "the capture is told to stop");
        assert!(running().lock().unwrap().is_none(), "nothing runs");
        // Stop, then a quick Start in a new window: the old window's going never ends the new session.
        assert!(gone_ends(Some(7), 7), "its own window");
        assert!(!gone_ends(Some(8), 7), "the window before the new session's");
        assert!(!gone_ends(None, 7), "nothing runs: nothing to end");
        // The window's destruction is handled whatever closed it, off the main thread.
        let lib = include_str!("../lib.rs");
        let destroyed = &lib[lib.find("WindowEvent::Destroyed =>").unwrap()..];
        // The arm ends where the match arm closes (`on_window_event` in lib.rs).
        let arm = &destroyed[..destroyed.find("\n        }\n").unwrap()];
        assert!(arm.contains("translate::WINDOW") && arm.contains("translate::window_gone(&app, gone)"), "{arm}");
        assert!(arm.contains("window_generation()") && arm.find("window_generation()") < arm.find("spawn_blocking"), "the window's number is read when it goes: {arm}");
        assert!(arm.contains("async_runtime::spawn_blocking"), "blocking, never on the main thread: {arm}");
        let gone = include_str!("mod.rs");
        let body = &gone[gone.find("pub fn window_gone").unwrap()..];
        let body = &body[..body.find("\n}").unwrap()];
        assert!(body.contains("unregister_hotkeys(app)") && body.contains("status: \"stopped\""), "{body}");
        // Stop and a window gone wait out a send under way, under running's lock, before "stopped" goes.
        assert!(body.find("r.take().inspect(halt)") < body.find("status: \"stopped\""), "{body}");
        let session = &gone[gone.find("fn stop_session()").unwrap()..];
        assert!(session[..session.find("\n}").unwrap()].contains("halt(&run);"));
        let halt = &gone[gone.find("fn halt(run: &Running)").unwrap()..];
        let halt = &halt[..halt.find("\n}").unwrap()];
        assert!(halt.find("run.stop.store(true") < halt.find("drop(run.feed.lock());"), "stop is set before the feed's lock is waited for: {halt}");
        let stop = &gone[gone.find("pub fn stop(app: &AppHandle)").unwrap()..];
        assert!(stop.find("stop_session();") < stop.find("status: \"stopped\""));
        // A Start never uses the window Stop closed.
        let commands = include_str!("../commands.rs");
        let start = &commands[commands.find("pub async fn translate_start").unwrap()..];
        assert!(start[..start.find("create_translate_window").unwrap()].contains("wait_closed(&app)"));
    }

    #[test]
    fn live_translate_says_why_it_cannot_start() {
        let none = |platform, plan| serde_json::to_value(availability(platform, plan)).unwrap();
        assert_eq!(none(true, true), serde_json::json!({"available": true, "reason": null}));
        assert_eq!(none(true, false), serde_json::json!({"available": false, "reason": "plan"}));
        assert_eq!(none(false, true), serde_json::json!({"available": false, "reason": "platform"}));
        assert_eq!(none(false, false), serde_json::json!({"available": false, "reason": "platform"}), "the system first: no plan brings it to a Mac");
        #[cfg(target_os = "macos")]
        assert_eq!(platform_supported(), mac_supports(crate::mac_check::native::version()));
        #[cfg(windows)]
        assert!(platform_supported());
        assert!(mac_supports((14, 2, 0)) && mac_supports((15, 0, 0)) && mac_supports((26, 1, 0)));
        assert!(!mac_supports((14, 1, 2)) && !mac_supports((13, 6, 0)), "below 14.2 the reason stays platform");
        // Only a Mac below 14.2 is refused for the system (Windows says its own build at the capture).
        assert_eq!(PLATFORM_TEXT, "Live Translate needs macOS 14.2 or later.");
    }

    #[test]
    fn app_names_read_like_names() {
        assert_eq!(display_name("chrome.exe"), "Chrome");
        assert_eq!(display_name(r"C:\Games\VALORANT.exe"), "VALORANT");
        assert_eq!(display_name("vlc"), "Vlc");
    }

    #[test]
    fn the_feed_keeps_only_its_recent_tail() {
        let long = "a".repeat(TAIL_CHARS + 50) + "end";
        assert!(tail(&long).ends_with("end"));
        assert_eq!(tail(&long).chars().count(), TAIL_CHARS);
        assert_eq!(pcm_bytes(&[1, -2]), vec![1, 0, 0xfe, 0xff]);
    }
}
