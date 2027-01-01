//! Dictation: shortcut opens a tiny unfocusable box, streams the mic, then types the cleaned text into the app
//! that still has focus (the box never takes focus). Falls back to clipboard + paste.

pub mod cleanup;
pub mod rules;
pub mod waiting;

use std::future::Future;
use std::sync::Mutex;
use std::sync::atomic::{AtomicBool, AtomicU64, Ordering};
use std::time::Duration;

use enigo::{Direction, Enigo, Key, Keyboard, Settings};
use tauri::{AppHandle, Manager};
use tauri_plugin_clipboard_manager::ClipboardExt;

use crate::audio::types::Channel;
use crate::error::AppResult;
use crate::overlay::{DICTATION, set_overlay_visible};
use crate::stt::captions::{CaptionEvent, CaptionHub};

const TARGETS: &[&str] = &[DICTATION];

pub fn is_active(app: &AppHandle) -> bool {
    app.state::<crate::AppState>().dictation.lock().map(|d| d.is_some()).unwrap_or(false)
}

/// `dictation:state`: dictation started or stopped (the box plays its start / stop sound when `sounds` is on).
#[derive(Clone, Debug, serde::Serialize)]
#[serde(rename_all = "camelCase")]
pub struct DictationState {
    pub active: bool,
    pub sounds: bool,
    /// `toggle` or `push_to_talk`, so the box says how to finish.
    pub mode: String,
    /// The permission that kept dictation from starting (`microphone`), else none. The box then stays until it is
    /// closed and opens that permission's settings (`open_privacy_settings`).
    pub permission: Option<&'static str>,
    /// The dictation shortcut (an accelerator, `CommandOrControl+Shift+D`), so the capsule names the real keys; none
    /// when no shortcut is set.
    pub shortcut: Option<String>,
}

impl DictationState {
    pub fn new(active: bool, settings: &crate::settings::Settings, permission: Option<&'static str>) -> Self {
        let shortcut = settings.shortcuts.get(&crate::shortcuts::Action::Dictation).filter(|k| !k.is_empty()).cloned();
        DictationState { active, sounds: settings.dictation_sounds, mode: settings.dictation_mode.clone(), permission, shortcut }
    }
}

fn emit_state(app: &AppHandle, active: bool) {
    emit_state_with(app, active, None);
}

fn emit_state_with(app: &AppHandle, active: bool, permission: Option<&'static str>) {
    let settings = app.state::<crate::AppState>().settings();
    crate::lifecycle::emit(app, DICTATION, "dictation:state", DictationState::new(active, &settings, permission));
}

/// Counts the dictation box's cancels (its × or Esc), so a start or a finish that was still waiting when one came gives
/// up (PILL-06): the microphone never stays on with no box, and nothing is typed after a cancel. And whether a start is
/// still opening: a press then does nothing ([`Cancels::begin`]).
#[derive(Debug, Default)]
pub struct Cancels {
    count: AtomicU64,
    opening: AtomicBool,
}

/// A start, from its press until it has opened or given up ([`Cancels::begin`]). While it lasts another press starts
/// nothing, so this start's own late cancel never stops another's stream or hides another's box. Let go however the
/// start ends.
#[derive(Debug)]
pub struct Begun<'a> {
    cancels: &'a Cancels,
    seen: u64,
}

impl Drop for Begun<'_> {
    fn drop(&mut self) {
        self.cancels.opening.store(false, Ordering::SeqCst);
    }
}

impl Cancels {
    /// The count now, read where a start or a finish begins.
    pub fn now(&self) -> u64 {
        self.count.load(Ordering::SeqCst)
    }

    /// A press starts a dictation only when no start is still opening and none runs (`running`, read once this one holds
    /// the start, so one that kept its microphone a moment ago counts).
    pub fn begin(&self, running: impl FnOnce() -> bool) -> Option<Begun<'_>> {
        self.opening.compare_exchange(false, true, Ordering::SeqCst, Ordering::SeqCst).ok()?;
        let begun = Begun { cancels: self, seen: self.now() };
        (!running()).then_some(begun)
    }

    /// Whether a cancel came since the count `seen` was read.
    pub fn since(&self, seen: u64) -> bool {
        self.now() != seen
    }

    /// Cancels: counted first, then the microphone kept in `slot` (if any) is taken out to be stopped. A start that keeps
    /// its microphone does it under the same lock ([`Cancels::keep`]), so one of the two always sees the other.
    pub fn cancel<M>(&self, slot: &Mutex<Option<M>>) -> Option<M> {
        self.count.fetch_add(1, Ordering::SeqCst);
        slot.lock().unwrap_or_else(|p| p.into_inner()).take()
    }

    /// Keeps the microphone a start opened in `slot`, unless a cancel came since `seen`: then it is handed back to be
    /// stopped.
    pub fn keep<M>(&self, seen: u64, slot: &Mutex<Option<M>>, mic: M) -> Result<(), M> {
        let mut kept = slot.lock().unwrap_or_else(|p| p.into_inner());
        if self.since(seen) {
            return Err(mic);
        }
        *kept = Some(mic);
        Ok(())
    }
}

/// How a start's stream and microphone ended up ([`open`]).
#[derive(Debug, PartialEq, Eq)]
pub enum Opened {
    /// The microphone is on and kept, for its shortcut (or the box) to finish or cancel.
    Kept,
    /// The stream gave no channel for the microphone.
    NoMic,
    /// Cancelled while it opened: what had opened is closed again.
    Cancelled,
}

/// A start's steps once its box shows: the stream (`stream`), then the microphone on it (`mic`), then kept in `slot`.
/// A cancel since the start `begun` closes what had opened by then (`close_stream`, `stop_mic`), whichever step it
/// lands in.
pub async fn open<S, M>(
    begun: &Begun<'_>,
    slot: &Mutex<Option<M>>,
    stream: impl Future<Output = AppResult<S>>,
    close_stream: impl Fn(),
    mic: impl FnOnce(S) -> AppResult<Option<M>>,
    stop_mic: impl FnOnce(M),
) -> AppResult<Opened> {
    let (cancels, seen) = (begun.cancels, begun.seen);
    let stream = stream.await;
    if cancels.since(seen) {
        // Cancelled while it opened (which may have ended it with an error): nothing more opens.
        close_stream();
        return Ok(Opened::Cancelled);
    }
    let stream = stream?;
    let mic = match mic(stream) {
        Ok(Some(mic)) => mic,
        Ok(None) => return Ok(Opened::NoMic),
        Err(e) => {
            close_stream(); // the socket must not stay open without audio
            return Err(e);
        }
    };
    match cancels.keep(seen, slot, mic) {
        Ok(()) => Ok(Opened::Kept),
        Err(mic) => {
            stop_mic(mic);
            close_stream();
            Ok(Opened::Cancelled)
        }
    }
}

pub async fn start(app: &AppHandle) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    // A press while a start is still opening, or while one runs, does nothing. Held until this start is done; a cancel
    // from the box's × or Esc after this point stops it.
    let Some(begun) = state.dictation_cancels.begin(|| is_active(app) || state.dictation_live.words_to_come()) else {
        return Ok(());
    };
    state.dictation_sign_in.store(state.sign_in_number(), Ordering::SeqCst);
    // Dictating without the microphone would silently type nothing (Phase 1B). The box says so where the person is
    // typing, and stays with the button that opens the microphone's settings until it is closed (DictationApp).
    if state.permissions_now().microphone == crate::permissions::Access::Denied {
        set_overlay_visible(app, DICTATION, true);
        let hub = app.state::<CaptionHub>();
        hub.send(TARGETS, CaptionEvent::Clear);
        hub.send(TARGETS, CaptionEvent::Status { live: false, recording: false, provider: None, message: Some(crate::permissions::NO_DICTATION.to_string()), retry: false, plan: None });
        emit_state_with(app, false, Some("microphone"));
        return Ok(());
    }
    state.dictation_text.lock().unwrap().clear();
    state.dictation_stop_requested.store(false, Ordering::SeqCst);
    // Before the stream opens, so the box is built while the key is still down (C9: it is built on demand).
    set_overlay_visible(app, DICTATION, true);
    emit_state(app, true);
    app.state::<CaptionHub>().send(TARGETS, CaptionEvent::Clear);

    // Dictation needs no server session; its streaming period is reported without one (A5.4).
    let level = std::sync::Arc::new(std::sync::atomic::AtomicU32::new(0));
    let opened = open(
        &begun,
        &state.dictation,
        state.dictation_live.start(app, "dictation", &[Channel::Mic], TARGETS, None, 0, None, state.settings().transcription_language),
        || {
            state.dictation_live.cancel();
        },
        |senders| senders.into_iter().next().map(|(_, sink)| crate::audio::mic_only::open(sink, Some(level.clone()))).transpose(),
        |mic| mic.stop(),
    )
    .await;
    match opened {
        Ok(Opened::Kept) => spawn_level_meter(app.clone(), level),
        Ok(Opened::NoMic) => {}
        Ok(Opened::Cancelled) => {
            // The box's × or Esc while it opened: closed again, and the box with it.
            set_overlay_visible(app, DICTATION, false);
            emit_state(app, false);
            return Ok(());
        }
        Err(e) => {
            app.state::<CaptionHub>().send(TARGETS, CaptionEvent::Status { live: false, recording: false, provider: None, message: Some(e.to_string()), retry: false, plan: None });
            emit_state(app, false);
            // Not in the plan (API 2.0.0-ch): the person started it, so the upgrade sheet opens at once.
            if let Some(offer) = crate::stt::captions::PlanOffer::of(&e) {
                crate::actions::see_plans(app, Some(offer.plan));
            } else if e.code() == Some("feature_not_in_plan") {
                crate::actions::see_plans(app, None);
            }
            return Err(e);
        }
    }
    // Hold to talk: the shortcut may have been released while the stream was still opening.
    if state.settings().dictation_mode == "push_to_talk" && state.dictation_stop_requested.swap(false, Ordering::SeqCst) {
        let app = app.clone();
        tauri::async_runtime::spawn(async move {
            let _ = finish(&app).await;
        });
    }
    Ok(())
}

/// `dictation:level` ten times a second while dictating: the flow bar's meter.
fn spawn_level_meter(app: AppHandle, level: std::sync::Arc<std::sync::atomic::AtomicU32>) {
    tauri::async_runtime::spawn(async move {
        while is_active(&app) {
            crate::lifecycle::emit(&app, DICTATION, "dictation:level", f32::from_bits(level.load(Ordering::Relaxed)));
            tokio::time::sleep(Duration::from_millis(100)).await;
        }
    });
}

/// The text to insert: the clean-up (when on), then the spoken commands, dictionary, replacements and snippets.
pub fn compose_text(turns: &[String], settings: &crate::settings::Settings) -> String {
    let cleaned = if settings.dictation_cleanup { cleanup::professionalize(turns) } else { turns.iter().map(|t| t.trim()).filter(|t| !t.is_empty()).collect::<Vec<_>>().join(" ") };
    rules::apply(&cleaned, &settings.dictation_replacements, &settings.dictation_snippets)
}

/// What a finish types once its wait for the last phrase is over: nothing when the box was cancelled meanwhile (a phrase
/// that came late is dropped with the rest), else [`compose_text`].
pub fn to_insert(cancels: &Cancels, seen: u64, turns: &[String], settings: &crate::settings::Settings) -> String {
    if cancels.since(seen) { String::new() } else { compose_text(turns, settings) }
}

/// Ends a dictation without typing anything, from its box's × or Esc over it (PILL-06), or closes the box that says why
/// one could not start.
pub fn cancel(app: &AppHandle) {
    let state = app.state::<crate::AppState>();
    // Counted first: a start or a finish still waiting gives up when it sees it.
    let mic = state.dictation_cancels.cancel(&state.dictation);
    let was_active = mic.is_some();
    if let Some(mic) = mic {
        mic.stop();
    }
    let words_to_come = state.dictation_live.cancel();
    state.dictation_text.lock().unwrap_or_else(|p| p.into_inner()).clear();
    state.dictation_stop_requested.store(false, Ordering::SeqCst);
    set_overlay_visible(app, DICTATION, false);
    if was_active || words_to_come {
        emit_state(app, false);
    }
}

/// Stops streaming, waits briefly for the final turn, then types (or copies) the cleaned text.
pub async fn finish(app: &AppHandle) -> AppResult<String> {
    let state = app.state::<crate::AppState>();
    let seen = state.dictation_cancels.now();
    let sign_in = state.dictation_sign_in.load(Ordering::SeqCst);
    let mic = state.dictation.lock().unwrap().take();
    if let Some(mic) = mic {
        mic.stop();
    }
    let finished = std::time::Instant::now();
    let ends = state.dictation_live.finish();
    tokio::time::sleep(Duration::from_millis(900)).await; // let the provider flush the last turn
    // It had to wait for an engine with room: its words are still on their way, and the box says so.
    let heard = !state.dictation_text.lock().unwrap().is_empty();
    let held_its_place = ends.held_its_place();
    let says_why = state.dictation_live.late_words(ends, heard).await;
    if held_its_place && state.dictation_cancels.since(seen) {
        return Ok(String::new()); // its × or Esc meanwhile: the box is gone, and may be another dictation's by now
    }
    let typed_there = waiting::typed_there(finished.elapsed());
    let turns = state.dictation_text.lock().unwrap().clone();
    let settings = state.settings();
    let text = to_insert(&state.dictation_cancels, seen, &turns, &settings);
    if (typed_there && !text.is_empty()) || (!says_why && text.is_empty()) {
        set_overlay_visible(app, DICTATION, false);
    } else if !text.is_empty() {
        let line = crate::stt::one_stream::DICTATION_COPIED.to_string();
        app.state::<CaptionHub>().send(TARGETS, CaptionEvent::Status { live: false, recording: false, provider: None, message: Some(line), retry: false, plan: None });
    }
    // A box that still stands says why nothing was typed, and goes by itself (DictationApp).
    emit_state(app, false);
    if text.is_empty() {
        return Ok(text);
    }
    remember(&state, sign_in, &text);

    let copy_only = settings.dictation_output == "clipboard" || !typed_there;
    let typed = if copy_only { false } else { type_text(&text).is_ok() };
    if !typed {
        // UIPI (elevated targets) or "clipboard" mode: copy, then paste unless copy-only was chosen. A paste puts
        // the user's own clipboard back afterwards, so dictating never loses what they had copied.
        let previous = if copy_only { None } else { app.clipboard().read_text().ok() };
        app.clipboard().write_text(text.clone()).map_err(|e| crate::error::AppError::msg(e.to_string()))?;
        if !copy_only {
            let _ = paste();
            if let Some(previous) = previous {
                let app = app.clone();
                let ours = text.clone();
                tauri::async_runtime::spawn(async move {
                    tokio::time::sleep(Duration::from_millis(600)).await; // the target app reads the clipboard first
                    if app.clipboard().read_text().ok().as_deref() == Some(ours.as_str()) {
                        let _ = app.clipboard().write_text(previous);
                    }
                });
            }
        }
    }
    Ok(text)
}

/// The history's file. It is its person's alone: another one's sign-in takes it away (`owner::forget_person_before`).
pub fn history_file(data_dir: &std::path::Path) -> std::path::PathBuf {
    data_dir.join("dictation_history.json")
}

/// Adds a finished dictation to the history on this computer (the newest 50), while the sign-in it began in is still the
/// one here. Under the queue lock, as a sign-in changes the account and the list with it: never into another person's.
fn remember(state: &crate::AppState, sign_in: u64, text: &str) {
    let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
    if state.sign_in_number() != sign_in {
        return;
    }
    let path = history_file(&state.data_dir);
    let mut history = rules::History::load(&path);
    history.push(chrono::Utc::now().to_rfc3339(), text);
    let _ = history.save(&path);
}

/// The dictation history, newest first.
pub fn history(app: &AppHandle) -> Vec<rules::HistoryEntry> {
    rules::History::load(&history_file(&app.state::<crate::AppState>().data_dir)).entries
}

pub fn clear_history(app: &AppHandle) -> AppResult<()> {
    rules::History::default().save(&history_file(&app.state::<crate::AppState>().data_dir))?;
    Ok(())
}

fn new_enigo() -> Result<Enigo, String> {
    // No repeated macOS permission prompts: we show our own one-time explanation instead.
    Enigo::new(&Settings { open_prompt_to_get_permissions: false, ..Default::default() }).map_err(|e| format!("{e:?}"))
}

fn type_text(text: &str) -> Result<(), String> {
    let mut enigo = new_enigo()?;
    enigo.text(text).map_err(|e| format!("{e:?}"))
}

fn paste() -> Result<(), String> {
    let mut enigo = new_enigo()?;
    let modifier = if cfg!(target_os = "macos") { Key::Meta } else { Key::Control };
    enigo.key(modifier, Direction::Press).map_err(|e| format!("{e:?}"))?;
    enigo.key(Key::Unicode('v'), Direction::Click).map_err(|e| format!("{e:?}"))?;
    enigo.key(modifier, Direction::Release).map_err(|e| format!("{e:?}"))
}

#[cfg(test)]
mod tests {
    use super::DictationState;

    /// Every Rust file under src/, test modules left out.
    fn app_code() -> Vec<(String, String)> {
        fn walk(dir: &std::path::Path, out: &mut Vec<(String, String)>) {
            for entry in std::fs::read_dir(dir).unwrap().flatten() {
                let path = entry.path();
                if path.is_dir() {
                    walk(&path, out);
                } else if path.extension().is_some_and(|e| e == "rs") {
                    let text = std::fs::read_to_string(&path).unwrap();
                    let code = text.split("\n#[cfg(test)]\nmod tests").next().unwrap().to_string();
                    out.push((path.display().to_string(), code));
                }
            }
        }
        let mut out = Vec::new();
        walk(&std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("src"), &mut out);
        out
    }

    #[test]
    fn dictation_starts_only_when_the_person_presses_its_shortcut_never_by_itself_during_a_call() {
        // PILL-06: nothing a call does (auto mode, the pill, captions, Live Assist) starts it; its shortcut's press does.
        let starts: Vec<String> = app_code().iter().filter(|(_, code)| code.contains("dictation::start(")).map(|(file, _)| file.clone()).collect();
        assert_eq!(starts.len(), 1, "{starts:?}");
        assert!(starts[0].ends_with("actions.rs"), "{starts:?}");
        let actions = include_str!("../actions.rs");
        let press = &actions[actions.find("(Action::Dictation, true) => {").expect("its shortcut's press")..];
        let press = &press[..press.find("(Action::Dictation, false) =>").unwrap()];
        assert!(press.contains("crate::dictation::start(&app).await"), "{press}");
        // Kept built while its shortcut is bound, the box only waits there: building it never opens the microphone.
        let lifecycle = include_str!("../lifecycle.rs");
        let warm = &lifecycle[lifecycle.find("pub fn keep_dictation_warm(").unwrap()..];
        assert!(!warm[..warm.find("\n}\n").unwrap()].contains("dictation::"), "warm is not started");
        // Its × and Esc end it without typing anything.
        let cancel = include_str!("mod.rs");
        let cancel = &cancel[cancel.find("pub fn cancel(").unwrap()..];
        let cancel = &cancel[..cancel.find("\n}\n").unwrap()];
        assert!(cancel.contains(".clear();") && !cancel.contains("type_text(") && !cancel.contains("paste("), "{cancel}");
    }

    #[test]
    fn a_text_goes_into_the_list_of_the_sign_in_it_began_in_or_nowhere() {
        let data = tempfile::tempdir().unwrap();
        let state = crate::AppState::load(data.path().to_path_buf(), None);
        let texts = || super::rules::History::load(&super::history_file(data.path())).entries.into_iter().map(|e| e.text).collect::<Vec<_>>();
        let began = state.sign_in_number();
        super::remember(&state, began, "mine");
        assert_eq!(texts(), ["mine"]);
        // Somebody else signs in before it is finished.
        super::rules::History::forget(&super::history_file(data.path())).unwrap();
        state.end_sign_in(None);
        super::remember(&state, began, "mine as well");
        assert!(texts().is_empty());
        super::remember(&state, state.sign_in_number(), "theirs");
        assert_eq!(texts(), ["theirs"]);
        // The sign-in is the one the dictation began in, not the one it ends in.
        let code = include_str!("mod.rs");
        let body = |start: &str| &code[code.find(start).unwrap()..][..code[code.find(start).unwrap()..].find("\n}\n").unwrap()];
        assert!(body("pub async fn start(app: &AppHandle)").contains("state.dictation_sign_in.store(state.sign_in_number(), Ordering::SeqCst);"));
        assert!(body("pub async fn finish(app: &AppHandle)").contains("let sign_in = state.dictation_sign_in.load(Ordering::SeqCst);"));
    }

    /// A microphone in the behaviour tests: which one, so the one kept is the one handed back.
    #[derive(Debug, PartialEq)]
    struct Mic(u8);

    /// What [`super::open`] did to the stream and the microphone.
    #[derive(Default)]
    struct Seen {
        closed: std::cell::Cell<u8>,
        opened: std::cell::Cell<bool>,
        stopped: std::cell::Cell<Option<u8>>,
    }

    #[tokio::test]
    async fn a_cancel_while_the_stream_opens_closes_it_and_never_turns_the_microphone_on() {
        // PILL-06: the box's × (or Esc) before the stream is open; the start then finds the cancel and gives up.
        let (cancels, slot, seen) = (super::Cancels::default(), std::sync::Mutex::new(None), Seen::default());
        let start = cancels.begin(|| false).expect("a press with nothing opening");
        let stream = async {
            assert_eq!(cancels.cancel(&slot), None, "no microphone to stop yet");
            Ok(())
        };
        let opened = super::open(&start, &slot, stream, || seen.closed.set(seen.closed.get() + 1), |()| {
            seen.opened.set(true);
            Ok(Some(Mic(1)))
        }, |mic: Mic| seen.stopped.set(Some(mic.0)))
        .await;
        assert_eq!(opened.unwrap(), super::Opened::Cancelled);
        assert_eq!(seen.closed.get(), 1, "the stream is closed again");
        assert!(!seen.opened.get(), "the microphone is never turned on");
        assert_eq!(*slot.lock().unwrap(), None, "nothing is kept with no box");
    }

    #[tokio::test]
    async fn a_cancel_while_the_microphone_opens_stops_it_and_a_stream_ended_by_the_cancel_is_no_error() {
        let (cancels, slot, seen) = (super::Cancels::default(), std::sync::Mutex::new(None), Seen::default());
        let start = cancels.begin(|| false).expect("a press with nothing opening");
        let opened = super::open(&start, &slot, async { Ok(()) }, || seen.closed.set(seen.closed.get() + 1), |()| {
            assert_eq!(cancels.cancel(&slot), None, "not kept yet");
            Ok(Some(Mic(2)))
        }, |mic: Mic| seen.stopped.set(Some(mic.0)))
        .await;
        assert_eq!(opened.unwrap(), super::Opened::Cancelled);
        assert_eq!(seen.stopped.get(), Some(2), "the microphone just opened is stopped again");
        assert_eq!(seen.closed.get(), 1);
        assert_eq!(*slot.lock().unwrap(), None);

        // The cancel's own stop ended the stream with an error: the start was cancelled, it did not fail.
        let (cancels, slot) = (super::Cancels::default(), std::sync::Mutex::new(None::<Mic>));
        let start = cancels.begin(|| false).expect("a press with nothing opening");
        let stream = async {
            cancels.cancel(&slot);
            Err::<(), _>(crate::error::AppError::msg("closed"))
        };
        let opened = super::open(&start, &slot, stream, || {}, |()| Ok(Some(Mic(3))), |_| {}).await;
        assert_eq!(opened.unwrap(), super::Opened::Cancelled);
    }

    #[tokio::test]
    async fn a_start_with_no_cancel_keeps_its_microphone_for_the_next_cancel_and_an_earlier_cancel_is_not_its_own() {
        let (cancels, slot, seen) = (super::Cancels::default(), std::sync::Mutex::new(None), Seen::default());
        cancels.cancel(&slot); // the box closed before this start began
        let start = cancels.begin(|| false).expect("a press with nothing opening");
        let opened = super::open(&start, &slot, async { Ok(()) }, || seen.closed.set(seen.closed.get() + 1), |()| Ok(Some(Mic(4))), |mic: Mic| seen.stopped.set(Some(mic.0))).await;
        assert_eq!(opened.unwrap(), super::Opened::Kept);
        assert_eq!((seen.closed.get(), seen.stopped.get()), (0, None));
        assert!(cancels.begin(|| slot.lock().unwrap().is_some()).is_none(), "a press while it runs starts nothing");
        drop(start);
        assert!(cancels.begin(|| slot.lock().unwrap().is_some()).is_none(), "nor once it is done opening");
        assert_eq!(cancels.cancel(&slot), Some(Mic(4)), "the × takes out the microphone to stop it");
        // A stream with no channel for the microphone keeps nothing.
        let start = cancels.begin(|| false).expect("a press with nothing opening");
        let opened = super::open(&start, &slot, async { Ok(()) }, || {}, |()| Ok(None::<Mic>), |_| {}).await;
        assert_eq!(opened.unwrap(), super::Opened::NoMic);
    }

    #[tokio::test]
    async fn a_press_while_a_start_still_opens_does_nothing_so_that_start_s_late_cancel_never_reaches_another() {
        // PILL-06 review: A's × while A still opens, then a press. Had it started B, A giving up would stop the one
        // shared stream (B's) and hide B's box, leaving B's microphone on with no box. The press does nothing instead.
        let (cancels, slot, a_seen) = (super::Cancels::default(), std::sync::Mutex::new(None), Seen::default());
        let (open_a, a_opens) = tokio::sync::oneshot::channel::<()>();
        let a = async {
            let start = cancels.begin(|| slot.lock().unwrap().is_some()).expect("A's press starts it");
            let stream = async {
                a_opens.await.ok();
                Ok(())
            };
            super::open(&start, &slot, stream, || a_seen.closed.set(a_seen.closed.get() + 1), |()| {
                a_seen.opened.set(true);
                Ok(Some(Mic(1)))
            }, |mic: Mic| a_seen.stopped.set(Some(mic.0)))
            .await
        };
        let b = async {
            tokio::task::yield_now().await; // A is opening
            assert_eq!(cancels.cancel(&slot), None, "A's ×");
            // The next press, while A still opens: its open() is never reached.
            let b = cancels.begin(|| slot.lock().unwrap().is_some());
            assert!(b.is_none(), "a press while a start is opening does nothing");
            open_a.send(()).unwrap();
        };
        let (a, ()) = tokio::join!(a, b);
        assert_eq!(a.unwrap(), super::Opened::Cancelled);
        assert_eq!(a_seen.closed.get(), 1, "A closed its own stream, the only one");
        assert!(!a_seen.opened.get());
        assert_eq!(*slot.lock().unwrap(), None);

        // Once A is done, the next press starts B, and nothing of A's reaches it.
        let start = cancels.begin(|| slot.lock().unwrap().is_some()).expect("B's press starts it");
        let b_seen = Seen::default();
        let opened = super::open(&start, &slot, async { Ok(()) }, || b_seen.closed.set(b_seen.closed.get() + 1), |()| Ok(Some(Mic(2))), |mic: Mic| b_seen.stopped.set(Some(mic.0))).await;
        assert_eq!(opened.unwrap(), super::Opened::Kept);
        assert_eq!((b_seen.closed.get(), b_seen.stopped.get()), (0, None));
        assert_eq!(*slot.lock().unwrap(), Some(Mic(2)), "B's microphone, kept for its box");
    }

    #[test]
    fn a_start_is_let_go_however_it_ends() {
        let cancels = super::Cancels::default();
        assert!(cancels.begin(|| true).is_none(), "one runs: nothing starts");
        let start = cancels.begin(|| false).expect("let go by the refused press");
        assert!(cancels.begin(|| false).is_none(), "held while it opens");
        drop(start); // opened, cancelled, failed or refused for the microphone: each returns, and lets go
        assert!(cancels.begin(|| false).is_some());
    }

    #[test]
    fn a_finish_cancelled_during_its_wait_types_nothing_not_even_a_phrase_that_came_late() {
        let (cancels, slot) = (super::Cancels::default(), std::sync::Mutex::new(None::<Mic>));
        let settings = crate::settings::Settings::default();
        let turns = vec!["please send the file".to_string()];
        let finish = cancels.now();
        assert!(!super::to_insert(&cancels, finish, &turns, &settings).is_empty(), "not cancelled: typed");
        cancels.cancel(&slot); // during the 900 ms wait for the last phrase
        let late = vec!["please send the file".to_string(), "and the late phrase".to_string()];
        assert_eq!(super::to_insert(&cancels, finish, &late, &settings), "");
    }

    #[test]
    fn the_box_hears_which_permission_kept_dictation_from_starting() {
        let settings = crate::settings::Settings::default();
        let refused = serde_json::to_value(DictationState::new(false, &settings, Some("microphone"))).unwrap();
        assert_eq!(refused["active"], false);
        assert_eq!(refused["permission"], "microphone", "the box offers that permission's settings");
        let started = serde_json::to_value(DictationState::new(true, &settings, None)).unwrap();
        assert_eq!(started["permission"], serde_json::Value::Null, "nothing refused: the box keeps its usual timing");
        assert_eq!(started["mode"], settings.dictation_mode.as_str());
        assert_eq!(started["shortcut"], "CommandOrControl+Shift+D", "the capsule names the real keys");
        assert_eq!(started.as_object().unwrap().len(), 5);
        let unset = crate::settings::Settings { shortcuts: std::collections::HashMap::new(), ..settings };
        assert_eq!(serde_json::to_value(DictationState::new(true, &unset, None)).unwrap()["shortcut"], serde_json::Value::Null, "none set: it only says it listens");
    }
}
