//! High-level actions shared by shortcuts, the tray, auto mode and UI commands.

use std::sync::atomic::Ordering;
use std::time::{Duration, Instant};

use chrono::Utc;

use tauri::{AppHandle, Emitter, Manager};
use tauri_plugin_clipboard_manager::ClipboardExt;

use crate::after_call::{AfterCallState, Before, CallChoice, CallDone, CallGroup, Outcome, OutcomeInput};
use crate::audio::{FinishedRecording, IntoProject, RecordingMode};
use crate::error::{AppError, AppResult};
use crate::net::models::{OpenSessionRequest, UsageReport};
use crate::pending::{self, Attach, DecisionFiles, DecisionInput, PendingDecision, Press};
use crate::net::sync::paths;
use crate::net::uploader::{
    AfterAttempt, CallEnd, DiscardQueue, EndQueue, PendingUpload, UploadOutcome, UploadQueue, UploadTiming, UsageQueue, after_attempt, delete_local_audio, states,
};
use crate::overlay::pill_life::{CallStart, PillAfter};
use crate::overlay::{OVERLAY, set_overlay_visible};
use crate::shortcuts::Action;
use crate::skipped::{SkipReason, SkippedCall, SkippedFiles, SkippedItem};
use crate::stt::captions::{CaptionEvent, CaptionHub};
use crate::stt::one_stream::Feature;

const CAPTION_TARGETS: &[&str] = crate::stt::shared::TARGETS;

/// "Capture screen now" (the shortcut and the pill): the running recording keeps the screen at its next sample;
/// `screens:captured` follows once it is kept (the flash). Refused in plain words, in the window's language, when nothing
/// can be captured.
pub fn capture_screen_now(app: &AppHandle) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    if let Some(why) = capture_refusal(state.capture.is_recording(), state.capture.is_paused()) {
        return Err(AppError::Message(crate::words::tr(why)));
    }
    // Held for a reason a press can't get round (a pause, the permission, an excluded app): said now, never dropped.
    if let Some(why) = state.screens.refusal() {
        return Err(AppError::msg(why));
    }
    if !state.screens.capture_now() {
        return Err(AppError::Message(crate::words::tr(CAPTURE_SCREENS_OFF)));
    }
    Ok(())
}

/// Why Capture screen now keeps nothing now (pure): no recording, or a paused one; None when it can try.
pub fn capture_refusal(recording: bool, paused: bool) -> Option<&'static str> {
    if !recording {
        Some(CAPTURE_NEEDS_RECORDING)
    } else if paused {
        Some(CAPTURE_PAUSED)
    } else {
        None
    }
}

/// Capture screen now with no recording running.
pub const CAPTURE_NEEDS_RECORDING: &str = "Start a recording to capture its screen.";
/// Capture screen now while the recording is paused (Record's menu greys it then; the shortcut says why).
pub const CAPTURE_PAUSED: &str = "The recording is paused. Resume it to capture its screen.";
/// Capture screen now while screen moments are off for this recording (Settings, the plan or a voice note).
pub const CAPTURE_SCREENS_OFF: &str = "Screen moments are off for this recording.";

pub async fn on_shortcut(app: AppHandle, action: Action, pressed: bool) {
    // A recording a shortcut starts is logged as the shortcut's (start_log).
    crate::start_log::by(crate::start_log::StartedBy::Shortcut, shortcut_action(app, action, pressed)).await;
}

async fn shortcut_action(app: AppHandle, action: Action, pressed: bool) {
    let result = match (action, pressed) {
        (Action::ToggleCaptions, true) => toggle_captions(&app).await,
        (Action::ToggleSaving, true) => toggle_recording(&app).await,
        (Action::RecordNow, true) => record_now(&app).await,
        (Action::CopyLast2Min, true) => copy_last_minutes(&app, 2).map(|_| ()),
        (Action::VoiceNote, true) => toggle_voice_note(&app).await,
        (Action::Mark, true) => mark_moment(&app, None, None).map(|_| ()),
        (Action::HideAll, true) => {
            crate::privacy::toggle_hide_all(&app);
            Ok(())
        }
        (Action::CaptureScreen, true) => capture_screen_now(&app),
        (Action::TranslateLock, true) => {
            crate::translate::toggle_lock(&app);
            Ok(())
        }
        (Action::TranslateHide, true) => {
            crate::translate::toggle_hidden(&app);
            Ok(())
        }
        (Action::HelpNow, true) => crate::assist::live::send(&app, "help_now"),
        (Action::SmallWindow | Action::MediumWindow | Action::LargeWindow, true) => {
            let app = app.clone();
            tauri::async_runtime::spawn_blocking(move || crate::overlay::floating::size_key(&app, action));
            Ok(())
        }
        (Action::LookAtScreen, true) => {
            let app = app.clone();
            tauri::async_runtime::spawn_blocking(move || crate::assist::screen_help::hotkey_pressed(&app));
            Ok(())
        }
        (Action::Dictation, true) => {
            let push_to_talk = app.state::<crate::AppState>().settings().dictation_mode == "push_to_talk";
            if crate::dictation::is_active(&app) && !push_to_talk {
                app.state::<crate::AppState>().dictation_stop_requested.store(true, Ordering::SeqCst);
                Ok(())
            } else if crate::dictation::is_active(&app) {
                Ok(())
            } else {
                crate::dictation::start(&app).await
            }
        }
        // Type only after the keys are released, so held modifiers never combine with typed text. Hold to talk
        // ends on every release; a release while the stream is still opening is picked up by `start`.
        (Action::Dictation, false) => {
            let state = app.state::<crate::AppState>();
            let push_to_talk = state.settings().dictation_mode == "push_to_talk";
            if push_to_talk && !crate::dictation::is_active(&app) {
                state.dictation_stop_requested.store(true, Ordering::SeqCst);
                Ok(())
            } else if push_to_talk || state.dictation_stop_requested.swap(false, Ordering::SeqCst) {
                state.dictation_stop_requested.store(false, Ordering::SeqCst);
                crate::dictation::finish(&app).await.map(|_| ())
            } else {
                Ok(())
            }
        }
        _ => Ok(()),
    };
    if let Err(e) = result {
        eprintln!("[echoledger] {action:?}: {e}");
        let recording = app.state::<crate::AppState>().capture.is_recording();
        crate::refusal::say(&app, &e.to_string(), crate::refusal::asked_by_shortcut(action, pressed, recording));
    }
}

/// `recording:marked`: a bookmark was added to the current recording (the pill shows the tag presets and Undo).
#[derive(Clone, Debug, PartialEq, Eq, serde::Serialize)]
#[serde(rename_all = "camelCase")]
pub struct MarkPayload {
    pub at_ms: u64,
    pub tag: Option<String>,
    pub note: Option<String>,
    /// Bookmarks in this recording so far.
    pub count: usize,
}

/// Bookmarks the current recording at the recorded time now (B3), from the shortcut or the pill.
pub fn mark_moment(app: &AppHandle, tag: Option<&str>, note: Option<&str>) -> AppResult<MarkPayload> {
    let state = app.state::<crate::AppState>();
    let marker = state.capture.mark(tag, note)?;
    let payload = MarkPayload { at_ms: marker.at_ms, tag: marker.tag, note: marker.note, count: state.capture.markers().len() };
    let _ = app.emit("recording:marked", &payload);
    Ok(payload)
}

pub fn emit_status(app: &AppHandle) {
    let _ = app.emit("app:status", crate::commands::status(app));
    // A config read that changed the interface flags is announced with the status (contract 2.0.0-a).
    crate::ui_flags::announce(app);
}

/// Live captions on/off. Captions need audio, so turning them on while idle starts a recording (captions on);
/// turning them off only hides captions — an ongoing recording keeps running and is saved as usual. Either way the
/// recording's one stream is reused: toggling never opens a new provider session (PILL-05).
pub async fn toggle_captions(app: &AppHandle) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    if state.stream.captions_on() {
        stop_captions(app);
        return Ok(());
    }
    if !state.capture.is_recording() {
        // The person sees a recording and wants its captions, not another recording.
        if in_sight(&state).is_some() {
            return Err(AppError::Message(crate::words::tr(crate::app_life::SAVING_REASON)));
        }
        return start_call_recording_with(app, "other", false, true).await.map(drop);
    }
    start_captions(app).await?;
    crate::overlay::call::captions_asked_for();
    Ok(())
}

/// Empties every caption window and the buffer, so a new session never shows the previous one's lines; a voice note a
/// call took over that is still being kept keeps its turns in the buffer (its keeping reads them), every such note.
pub fn clear_captions(app: &AppHandle) {
    let state = app.state::<crate::AppState>();
    state.captions.lock().unwrap_or_else(|p| p.into_inner()).keep_only(&still_read(&state));
    app.state::<CaptionHub>().send(CAPTION_TARGETS, CaptionEvent::Clear);
}

/// A recording is over (after its keeping read its turns): its own turns go and the caption windows empty. Another's
/// stay: a voice note a call took over may still be being kept while the call stops; and the windows, once another records.
fn forget_captions(app: &AppHandle, recording: Option<&str>) {
    let state = app.state::<crate::AppState>();
    if let Some(recording) = recording {
        state.captions.lock().unwrap_or_else(|p| p.into_inner()).forget(recording);
    }
    if !shows_another(&state, recording) {
        app.state::<CaptionHub>().send(CAPTION_TARGETS, CaptionEvent::Clear);
    }
}

/// Whether the caption windows show the lines of another recording than `recording`, which is over: one that began beside its
/// unfinished files.
fn shows_another(state: &crate::AppState, recording: Option<&str>) -> bool {
    state.capture.info().is_some_and(|now| recording != Some(now.client_ref.as_str()))
}

/// Captions off: the window hides and the stream keeps the audio back; the session ends a minute later unless captions
/// (or Live Assist) want it again.
pub fn stop_captions(app: &AppHandle) {
    let state = app.state::<crate::AppState>();
    // Turned off while a call waits for the voice note it took over: the person's choice, not the call's start, decides.
    state.captions_for_call.lock().unwrap_or_else(|p| p.into_inner()).take();
    state.stream.release(app, Feature::Captions);
    set_overlay_visible(app, OVERLAY, false);
    app.state::<CaptionHub>().send(CAPTION_TARGETS, CaptionEvent::Status { live: false, recording: state.capture.is_recording(), provider: None, message: None, retry: false, plan: None });
    emit_status(app);
}

/// Captions on for the running recording: the window shows "Connecting…" until the stream's session has started (a
/// v1.1 server hands out caption tokens only for an open session of this recording, A5.1; with captions off nothing
/// reaches the server until Keep). A failure to connect is said in the window, never stops the recording.
/// What starting the live captions did: they run, or the recording is paused and they start with its resume.
#[derive(Debug, PartialEq, Eq)]
pub enum CaptionsStart {
    Started,
    OnResume,
}

/// What a person who turns captions on during a pause is told.
const RESUME_FOR_CAPTIONS: &str = "Resume the recording to turn on live captions.";

/// Turns the live captions on (the shortcut, the tray, the captions window, Live Assist); during a pause they are left
/// for the resume and the person is told so.
pub async fn start_captions(app: &AppHandle) -> AppResult<()> {
    match start_captions_or_on_resume(app).await? {
        CaptionsStart::Started => Ok(()),
        CaptionsStart::OnResume => Err(AppError::msg(RESUME_FOR_CAPTIONS)),
    }
}

/// The live captions now, or, while the recording is paused, with its resume: a distinct answer, so a caller with
/// nothing to say about a pause (a call's captions after the voice note it took over) stays quiet on that alone.
async fn start_captions_or_on_resume(app: &AppHandle) -> AppResult<CaptionsStart> {
    let state = app.state::<crate::AppState>();
    // Turned on meanwhile (the shortcut, the tray, the captions window, Live Assist): the call's request is answered.
    state.captions_for_call.lock().unwrap_or_else(|p| p.into_inner()).take();
    if state.capture.info().is_none() {
        return Err(AppError::msg("Start a recording (or let auto mode detect a call) to see live captions."));
    }
    if state.capture.is_paused() {
        state.captions_on_resume.store(true, Ordering::SeqCst);
        return Ok(CaptionsStart::OnResume);
    }
    // One call, one window with its lines: a voice note and a room have theirs in the captions window as before.
    if !(crate::overlay::call::has_captions() && state.capture.info().is_some_and(|i| i.mode == RecordingMode::Call)) {
        set_overlay_visible(app, OVERLAY, true);
    }
    // A practice hears on the microphone alone (V23-08): a recording's captions take the stream, and the practice ends.
    if state.stream.practicing() {
        crate::assist::live::end_practice(app);
    }
    state.stream.want(app, Feature::Captions);
    emit_status(app);
    emit_recording_state(app);
    Ok(CaptionsStart::Started)
}

/// The caption window's Retry.
pub fn retry_captions(app: &AppHandle) {
    app.state::<crate::AppState>().stream.retry(app);
}

/// The main window's upgrade event: its sheet opens at `{"plan": key}` (src/views/main/MainApp.tsx).
pub const PLAN_UPGRADE_EVENT: &str = "plan:upgrade";

/// See plans (API 2.0.0-ch): the main window comes to the front with its upgrade sheet open at `plan` (the refusal's
/// `lowest_plan`; none: the plans above the person's). Only when the person asked: the caption window's See plans, or
/// a dictation they started that the plan refused.
pub fn see_plans(app: &AppHandle, plan: Option<String>) {
    let plan = plan.filter(|p| crate::plan::is_plan_key(p));
    crate::lifecycle::show_main(app);
    crate::lifecycle::emit(app, crate::lifecycle::MAIN, PLAN_UPGRADE_EVENT, serde_json::json!({ "plan": plan }));
}

/// The open server session of the running recording, opened on first use (live captions on a v1.1 server).
pub(crate) async fn ensure_server_session(app: &AppHandle, info: &crate::audio::RecordingInfo) -> AppResult<String> {
    let state = app.state::<crate::AppState>();
    if let Some(id) = state.session_link.lock().unwrap_or_else(|p| p.into_inner()).session_for(&info.client_ref) {
        return Ok(id);
    }
    // Only with the sign-in the recording started in, read once with its client: what it opens is deleted with it.
    let (api, now) = session_client(&state, &info.client_ref)?;
    let request = OpenSessionRequest {
        client_ref: info.client_ref.clone(),
        source_app: info.source_app.clone(),
        recording_mode: crate::call_guard::recording_mode(info.mode, &info.source_app).map(Into::into),
        client_id: info.client_id.clone(),
        client_picked: crate::audio::is_picked(info.client_id.as_deref(), info.picked_client.as_deref()),
        title: None,
        started_at: info.started_at.to_rfc3339(),
        language: state.recording_language(&info.client_ref),
    };
    let (response, cleared) = crate::net::api::with_client_fallback(info.client_id.clone(), |client| {
        let (api, mut request) = (api.clone(), request.clone());
        request.client_id = client;
        async move { api.open_session(&request).await }
    })
    .await
    .map_err(|e| crate::stt::token_error("live_captions", e))?;
    if let Some(client) = cleared {
        forget_client(app, &client);
        state.capture.clear_client(&client);
    }
    let id = response.session.id;
    let placed = state.session_link.lock().unwrap_or_else(|p| p.into_inner()).attach(&info.client_ref, &id);
    match placed {
        Attach::Current => Ok(id),
        // The recording stopped meanwhile: the stop flow (or its outcome) owns the session now.
        Attach::Deferred => Err(AppError::msg("The recording ended before live captions could start.")),
        Attach::Orphan => {
            // For the sign-in it was opened in (the recording's binding may be let go of by now).
            delete_sessions(&state, Some(&now), &[id])?;
            Err(AppError::msg("The recording ended before live captions could start."))
        }
    }
}

/// The client a server session of the recording `client_ref` opens with, and its sign-in, read together under the queue
/// lock: only while the sign-in the recording started in is the one here. A recording made while another account was
/// signed in, or started signed out, opens none ("unavailable"), so every session of a recording is its own sign-in's,
/// which its deletions go with (`delete_sessions`).
fn session_client(state: &crate::AppState, client_ref: &str) -> AppResult<(crate::net::api::ApiClient, crate::owner::SignIn)> {
    let (api, now) = state.api_signed_in()?;
    match state.recording_sign_ins.of(client_ref) {
        Some(started) if started.number == now.number => Ok((api, now)),
        _ => Err(AppError::msg(crate::stt::CAPTIONS_UNAVAILABLE)),
    }
}

pub async fn start_call_recording(app: &AppHandle, source_app: &str, auto: bool) -> AppResult<()> {
    let captions = app.state::<crate::AppState>().settings().captions_on_record;
    start_call_recording_with(app, source_app, auto, captions).await.map(drop)
}

/// The automatic starts that wait for the computer to open its sound, and how many calls have ended.
#[derive(Default)]
pub struct StartsByItself {
    waiting: std::sync::atomic::AtomicUsize,
    calls_over: std::sync::atomic::AtomicUsize,
}

impl StartsByItself {
    fn waits(&self) -> bool {
        self.waiting.load(Ordering::SeqCst) > 0
    }

    /// A call is over: what still waits to record it is not wanted any more, whatever it does until it looks.
    fn call_is_over(&self) {
        self.calls_over.fetch_add(1, Ordering::SeqCst);
    }
}

/// One of them, for as long as this is kept.
struct OpensByItself<'a> {
    all: &'a StartsByItself,
    calls_over: usize,
}

impl<'a> OpensByItself<'a> {
    fn now(all: &'a StartsByItself) -> Self {
        let calls_over = all.calls_over.load(Ordering::SeqCst);
        all.waiting.fetch_add(1, Ordering::SeqCst);
        Self { all, calls_over }
    }

    /// Its call is not over.
    fn goes_on(&self) -> bool {
        self.all.calls_over.load(Ordering::SeqCst) == self.calls_over
    }
}

impl Drop for OpensByItself<'_> {
    fn drop(&mut self) {
        self.all.waiting.fetch_sub(1, Ordering::SeqCst);
    }
}

/// A start by hand waits so long for the answer to a question of the computer. A yes that comes later, when the call may be over
/// long ago, records nothing. A start by itself ends with its call.
const BY_HAND_WAITS: std::time::Duration = std::time::Duration::from_secs(120);

/// Why a start did not record: the person stopped it, whatever the computer said meanwhile.
fn why_not(error: AppError, is_stopped: bool) -> AppError {
    if is_stopped { AppError::Message(crate::words::tr(crate::permissions::STOPPED_FIRST)) } else { error }
}

/// Starts a two-channel recording from a clean slate; `captions` decides whether live captions open with it. False when it began
/// none: the call is read only, or another start was first.
pub async fn start_call_recording_with(app: &AppHandle, source_app: &str, auto: bool, captions: bool) -> AppResult<bool> {
    // A call that is read only is not recorded: the call window asks whether it is to be (`read_only`).
    if !crate::read_only::app::may_record(app) {
        return Ok(false);
    }
    let state = app.state::<crate::AppState>();
    let is_stopped = state.capture.is_stopped();
    // One recording at a time: a call during a voice note saves the note and carries on in its pill.
    let mut switch = match crate::overlay::pill_life::call_start(state.capture.info().map(|i| i.mode)) {
        CallStart::AlreadyRecording => return Ok(false),
        CallStart::SaveNoteFirst => true,
        CallStart::Start => false,
    };
    begins_beside(app);
    if !state.is_paired() {
        return Err(AppError::NotPaired);
    }
    if let Some(refusal) = state.viewer_refusal() {
        return Err(AppError::Message(refusal));
    }
    // The storage is full and the plan keeps nothing on this computer for it (the safety net off): nothing is recorded.
    if crate::storage::recording_blocked(crate::storage::current(app).as_ref()) {
        return Err(AppError::Message(crate::storage::blocked_text()));
    }
    if state.updates.is_installing() {
        return Err(AppError::msg(crate::updates::INSTALLING));
    }
    let missing = checked_permissions(&state, RecordingMode::Call)?;
    // With the call window on, no sound of a call is taken before the person said there that everybody on it agreed. A call
    // that waits for that leaves a voice note recording.
    crate::said_yes::gate::before_start(app, source_app, auto, captions)?;
    let client_id = recording_project(&state);
    let waits = (!auto).then_some(BY_HAND_WAITS);
    // While the computer asks the person, or the note is stopped, somebody can say no, or choose that the call is only read: from
    // then on not one moment of it is taken, however late the computer opens its sound.
    let is_taken_back = || !crate::said_yes::gate::still_agreed() || crate::read_only::app::is_on(app);
    // The call can end, too, and the person can press Stop: then its start ends as well.
    let opening = auto.then(|| OpensByItself::now(&state.opening_by_itself));
    let goes_on = || !is_taken_back() && !is_stopped() && opening.as_ref().is_none_or(OpensByItself::goes_on);
    // The browser a start by hand is for, if any: its sound is then the one followed until this recording ends (Windows 10).
    // Asked as the recording begins, so one that waited in the call window follows the call of this moment.
    let browser = if crate::said_yes::gate::pressed_by_hand(auto) { state.detect.browser_to_follow() } else { None };
    let mut note = None;
    let info = loop {
        // Only once the call can start: a call that can't leaves the note recording. The note's capture stops here and the
        // call's starts at once, so none of the call is lost; the note is finished and kept while the call records.
        if switch {
            note = stop_note_for_call(app).await;
        }
        if note.is_none() {
            clear_captions(app); // a new recording never inherits the previous one's lines (a note still being kept keeps its own)
        }
        match state.capture.start(&paths::recordings(&state.data_dir), RecordingMode::Call, source_app, client_id.clone(), waits, &goes_on) {
            Ok(Some(info)) => break info,
            // A note began to record since this call looked, in the last moment: it is saved as every note is, and the call begins.
            Ok(None) if note.is_none() && goes_on() && state.capture.info().is_some_and(|i| i.mode != RecordingMode::Call) => switch = true,
            // Another start was first while this one waited: that one does all that belongs to the beginning, once.
            Ok(None) => {
                if let Some(note) = note {
                    state.recording_switch.store(false, Ordering::SeqCst);
                    keep_note_without_its_call(app, note);
                }
                return Ok(false);
            }
            Err(e) => {
                if switch {
                    // The call could not start: the note is still kept, and its pill closes with nothing recording.
                    state.recording_switch.store(false, Ordering::SeqCst);
                    crate::overlay::set_pill_visible(app, false);
                    emit_recording_state(app);
                }
                if let Some(note) = note {
                    let note_ref = note.stopping.info().client_ref.clone();
                    keep_note_finishing(&state, note_ref, tauri::async_runtime::spawn(finish_note_for_call(app.clone(), note)));
                }
                // Nothing went wrong then: the call window shows what the person chose.
                if !crate::said_yes::gate::still_agreed() {
                    return Err(AppError::WaitsForYes);
                }
                return if crate::read_only::app::is_on(app) { Ok(false) } else { Err(why_not(e, is_stopped())) };
            }
        }
    };
    if let Some(root_pid) = browser {
        state.detect.began_for_browser(info.client_ref.clone(), root_pid);
    }
    // A practice hears on the microphone alone (V23-08): a recording's start ends it. After the capture has started,
    // so a practice starting meanwhile either finds the recording (and refuses) or is ended here.
    crate::assist::live::end_practice(app);
    // The same for "Read only": a call is never both.
    crate::read_only::app::end(app);
    bind_recording(&state, &info.client_ref);
    if !crate::said_yes::gate::began(app, &info.client_ref) {
        // Somebody said no while the capture started: it goes before anything hears or shows it. The note is kept all the same.
        state.recording_switch.store(false, Ordering::SeqCst);
        if let Some(note) = note {
            keep_note_without_its_call(app, note);
        }
        stop_for_contact_rule(app, info.client_ref).await;
        return Err(AppError::WaitsForYes);
    }
    *state.recording_missing.lock().unwrap_or_else(|p| p.into_inner()) = missing;
    *state.system_watch.lock().unwrap_or_else(|p| p.into_inner()) = Default::default();
    *state.recording_started_at.lock().unwrap() = Some(Instant::now());
    state.auto_started.store(auto, Ordering::SeqCst);
    drop(opening);
    if crate::call_guard::by_hand(RecordingMode::Call, source_app, auto) {
        crate::recovery::mark_by_hand(&paths::recordings(&state.data_dir).join(&info.client_ref));
    }
    // "When to ask: At the start of the call": "Recording this call · Don't record" beside the pill for 5 s. The account's
    // After each call and When to ask while the call_rules flag is on (2.0.0-w).
    let settings = state.settings();
    let policy = crate::call_rules::Policy::of(&state);
    let banner = crate::after_call::start_banner(policy.after_each_call(&settings, Some(source_app)), policy.ask_when(&settings), auto, RecordingMode::Call);
    *state.start_banner.lock().unwrap_or_else(|p| p.into_inner()) = banner.then(|| (info.client_ref.clone(), Instant::now()));
    state.recording_switch.store(false, Ordering::SeqCst);
    on_recording_started(app, &info);
    // Not on a voice note turned call: its captions wait for the note (PILL-05), and the person is already there.
    if note.is_none() {
        help_on_every_call(app, auto, &info.client_ref);
    }
    match note {
        // The call's captions start once the note's last turns are in (never two sessions at once), unless the person
        // turns captions on or off meanwhile.
        Some(note) => {
            *state.captions_for_call.lock().unwrap_or_else(|p| p.into_inner()) = captions.then(|| info.client_ref.clone());
            let note_ref = note.stopping.info().client_ref.clone();
            keep_note_finishing(&state, note_ref, tauri::async_runtime::spawn(finish_note_for_call(app.clone(), note)));
        }
        None => {
            if captions && let Err(e) = start_captions(app).await {
                let _ = app.emit("app:error", e.to_string());
            }
        }
    }
    Ok(true)
}

/// What the system lets a recording of `mode` use (Phase 1B): what will be missing from it, or the refusal when it would
/// hold nothing. It never starts silently empty. A computer that does not say it in time holds no start up: whether its sound opens
/// says more, and that has a limit of its own.
fn checked_permissions(state: &crate::AppState, mode: RecordingMode) -> AppResult<Vec<crate::permissions::Missing>> {
    let Some(now) = state.permissions_in_time() else { return Ok(Vec::new()) };
    match crate::permissions::check_start(mode, &now) {
        crate::permissions::StartCheck::Go(missing) => Ok(missing),
        // Said in the window's language (permissions::REFUSALS are core words).
        crate::permissions::StartCheck::Refuse(sentence) => Err(AppError::Message(crate::words::tr(&sentence))),
    }
}

/// A voice note a call took over: its capture stopped, its files and its keeping still to come.
struct NoteForCall {
    stopping: crate::audio::Stopping,
    session: Option<String>,
    provider: Option<String>,
    /// Its live captions, closing: their last turns (its own) are waited for before it is kept.
    captions: Option<crate::stt::Closing>,
    auto: bool,
}

/// A call or meeting starts during a voice note (one recording at a time): the note's capture stops now, without
/// waiting for its captions or its files, so the call's capture can start at once ([`finish_note_for_call`] keeps the
/// note while the call records). Its pill stays up for the call: `recording_switch` keeps it from hearing "nothing
/// records" in between (the call's start clears it). None when the note had ended meanwhile.
async fn stop_note_for_call(app: &AppHandle) -> Option<NoteForCall> {
    let state = app.state::<crate::AppState>();
    state.recording_switch.store(true, Ordering::SeqCst);
    let auto = state.auto_started.load(Ordering::SeqCst);
    let provider = state.live.provider();
    // Its captions stop now; their last turns are its own (kept with it), waited for while the call records. The one
    // stream ends with the note (its session is the note's): the call's captions open their own when asked for.
    let captions = state.live.stop_run();
    state.stream.end(app);
    state.captions_on_resume.store(false, Ordering::SeqCst);
    let session = begin_stop(&state, state.capture.info().as_ref());
    // A note has no screens (they run for calls); none is left running for the call's.
    crate::screens::on_recording_ended(app).await;
    let stopping = state.capture.detach();
    if let Some(stopping) = &stopping {
        note_save_started(&state, &stopping.info().client_ref);
        // Now, and not when the call records: it may wait long for the computer, and may never record.
        crate::assist::live::end_with_note(app, &stopping.info().client_ref);
    }
    // The call's captions window starts empty; the note's turns stay in the buffer for its keeping. Only once its
    // capture stopped: until then a late turn of the note still shows as the recording's own (stt `shows_turn`).
    app.state::<CaptionHub>().send(CAPTION_TARGETS, CaptionEvent::Clear);
    recording_over(app, PillAfter::Stay);
    stopping.map(|stopping| NoteForCall { stopping, session, provider, captions, auto })
}

/// A voice note a call took over is being kept from now on (its capture was just detached), before its keeping runs:
/// Quit waits for it (`save_before_quit`) and a new recording leaves its turns ([`clear_captions`]).
fn note_save_started(state: &crate::AppState, client_ref: &str) {
    state.note_saves.lock().unwrap_or_else(|p| p.into_inner()).push((client_ref.to_string(), None));
}

/// The call that took the note over is thrown away as it begins: the note is kept as beside any other call.
fn keep_note_without_its_call(app: &AppHandle, note: NoteForCall) {
    let note_ref = note.stopping.info().client_ref.clone();
    let task = tauri::async_runtime::spawn(finish_note_for_call(app.clone(), note));
    keep_note_finishing(&app.state::<crate::AppState>(), note_ref, task);
}

/// The note's keeping runs as `task` (registered at its detach; one that was not is added).
fn keep_note_finishing(state: &crate::AppState, client_ref: String, task: tauri::async_runtime::JoinHandle<()>) {
    let mut saves = state.note_saves.lock().unwrap_or_else(|p| p.into_inner());
    match saves.iter_mut().find(|(note, task)| *note == client_ref && task.is_none()) {
        Some(save) => save.1 = Some(task),
        None => saves.push((client_ref, Some(task))),
    }
}

/// The voice notes calls took over that are still being kept (their client_refs): registered and not yet running, or
/// running. The ones done are let go here.
pub fn notes_being_kept(state: &crate::AppState) -> Vec<String> {
    let mut saves = state.note_saves.lock().unwrap_or_else(|p| p.into_inner());
    saves.retain(|(_, task)| task.as_ref().is_none_or(|task| !task.inner().is_finished()));
    saves.iter().map(|(note, _)| note.clone()).collect()
}

/// The recordings whose turns are still read, once they are kept: those notes, and every recording whose files are being finished.
fn still_read(state: &crate::AppState) -> Vec<String> {
    let mut read = notes_being_kept(state);
    read.extend_from_slice(state.session_link.lock().unwrap_or_else(|p| p.into_inner()).all_being_stopped());
    read
}

/// The rest of a voice note a call took over, while the call records: its captions' last turns, its files, and its
/// keeping, as Stop keeps it, without a card; the pill then says it was saved. One whose files could not be finished
/// waits as recovered, as after any problem. Its turns are its own: a call's captions the person turned on meanwhile
/// are neither waited for, nor kept with it, nor wiped. Then the call's captions start, when it asked for them
/// (`captions_for_call`) and none run by now; a paused call has them when it resumes.
async fn finish_note_for_call(app: AppHandle, note: NoteForCall) {
    let state = app.state::<crate::AppState>();
    if let Some(closing) = &note.captions {
        closing.wait(Duration::from_secs(3)).await; // its own final turns flush
    }
    let client_ref = note.stopping.info().client_ref.clone();
    // A voice note's, or Record now's recording in the room's (REC-02: "Recording saved").
    let saved = crate::overlay::pill_life::saved_notice(note.stopping.info().mode, &note.stopping.info().source_app);
    let stopping = note.stopping;
    let finished = tauri::async_runtime::spawn_blocking(move || stopping.finish())
        .await
        .unwrap_or_else(|e| Err(AppError::Audio(format!("finishing the recording: {e}"))));
    let kept = match finished {
        Ok(mut finished) => {
            keep_capture_notes(&state, &finished);
            mark_missing_sound(&state, &mut finished);
            decide_finished(&app, finished, note.session, note.provider, note.auto, false, None)
        }
        Err(e) => Err(e),
    };
    // After its keeping (it reads them): its turns go; the call's stay.
    state.captions.lock().unwrap_or_else(|p| p.into_inner()).forget(&client_ref);
    // Kept, or waiting as recovered; never when it went (nothing heard, a rule): no "Voice note saved" then.
    let kept = match kept {
        Ok(kept) => kept,
        Err(e) => {
            eprintln!("[echoledger] saving the recording a call took over: {e}");
            keep_unfinished(&app, &client_ref)
        }
    };
    if kept {
        crate::lifecycle::emit(&app, crate::overlay::PILL, "pill:notice", crate::words::tr(saved));
    }
    let wanted = state.captions_for_call.lock().unwrap_or_else(|p| p.into_inner()).take();
    let call = state.capture.info().map(|i| i.client_ref);
    match call_captions_after_note(wanted.as_deref(), call.as_deref(), state.live.is_live(), state.capture.is_paused()) {
        CallCaptions::Not => {}
        // Paused meanwhile: they start with its resume, as captions on at a pause do; nothing to say now.
        CallCaptions::OnResume => captions_on_resume_of_call(&app).await,
        CallCaptions::Start => {
            // Paused since the check: left for its resume (a distinct answer), with no "Resume the recording" then.
            if let Err(e) = start_captions_or_on_resume(&app).await {
                let _ = app.emit("app:error", e.to_string());
            }
        }
    }
}

/// The paused call's captions start with its resume. The flag its resume reads is set first and the pause checked
/// again after: a resume in between (it read the flag unset) leaves them to start here. Whichever takes the flag back
/// starts them, once; paused again by then, they are left for that resume, unsaid.
async fn captions_on_resume_of_call(app: &AppHandle) {
    let state = app.state::<crate::AppState>();
    state.captions_on_resume.store(true, Ordering::SeqCst);
    if !state.capture.is_paused()
        && state.captions_on_resume.swap(false, Ordering::SeqCst)
        && let Err(e) = start_captions_or_on_resume(app).await
    {
        let _ = app.emit("app:error", e.to_string());
    }
}

/// What happens to the call's captions once the voice note it took over is kept.
#[derive(Debug, PartialEq, Eq)]
enum CallCaptions {
    Start,
    /// The call is paused: they start when it resumes.
    OnResume,
    Not,
}

/// The call's captions once the voice note it took over is kept (pure): asked for by the call `wanted` (none when the
/// person turned captions on or off meanwhile), still that call recording, and no captions running (a second session
/// never starts); a paused call has them when it resumes.
fn call_captions_after_note(wanted: Option<&str>, call: Option<&str>, live: bool, paused: bool) -> CallCaptions {
    match (!live && wanted.is_some() && wanted == call, paused) {
        (false, _) => CallCaptions::Not,
        (true, true) => CallCaptions::OnResume,
        (true, false) => CallCaptions::Start,
    }
}

/// Voice note while audio plays on this computer (system audio only).
pub async fn toggle_voice_note(app: &AppHandle) -> AppResult<()> {
    toggle_note(app, RecordingMode::VoiceNote).await
}

/// Voice note spoken into the microphone (mic only, mono).
pub async fn toggle_mic_note(app: &AppHandle) -> AppResult<()> {
    toggle_note(app, RecordingMode::MicNote).await
}

async fn toggle_note(app: &AppHandle, mode: RecordingMode) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    if let Some(running) = in_sight(&state) {
        // A voice note stops; a call or Record now's recording in the room is never stopped by a voice note's command
        // (REC-02): it says to stop that first, as N does.
        if !crate::call_guard::note_stops(mode, running.mode, &running.source_app) {
            return Err(AppError::Message(crate::words::tr(crate::call_guard::STOP_FIRST)));
        }
        return stop_recording(app, false).await;
    }
    start_microphone_or_sound(app, mode, "voice_note")
}

/// Starts a recording of one side, as `source_app`: a voice note (the microphone, or the sound playing here), or Record
/// now's recording in the room (the microphone, `call_guard::IN_PERSON_SOURCE`).
pub(crate) fn start_microphone_or_sound(app: &AppHandle, mode: RecordingMode, source_app: &str) -> AppResult<()> {
    // Nor while a call is read only (`start_call_recording_with`).
    if !crate::read_only::app::may_record(app) {
        return Ok(());
    }
    let state = app.state::<crate::AppState>();
    let is_stopped = state.capture.is_stopped();
    begins_beside(app);
    if !state.is_paired() {
        return Err(AppError::NotPaired);
    }
    if let Some(refusal) = state.viewer_refusal() {
        return Err(AppError::Message(refusal));
    }
    // The storage is full and the plan keeps nothing on this computer for it (the safety net off): nothing is recorded.
    if crate::storage::recording_blocked(crate::storage::current(app).as_ref()) {
        return Err(AppError::Message(crate::storage::blocked_text()));
    }
    if state.updates.is_installing() {
        return Err(AppError::msg(crate::updates::INSTALLING));
    }
    let missing = checked_permissions(&state, mode)?;
    clear_captions(app);
    // Another start was first while this one waited, or a call takes the place of this one: that one does all that belongs to the
    // beginning, once.
    let is_read = || crate::read_only::app::is_on(app);
    let started = match state.capture.start(&paths::recordings(&state.data_dir), mode, source_app, recording_project(&state), Some(BY_HAND_WAITS), &|| !is_read() && !is_stopped()) {
        // The person chose meanwhile that the call is only read.
        Err(_) if is_read() => None,
        started => started.map_err(|e| why_not(e, is_stopped()))?,
    };
    let Some(info) = started else { return Ok(()) };
    // A recording's start ends a practice and a call that is read only (as a call's does).
    crate::assist::live::end_practice(app);
    crate::read_only::app::end(app);
    bind_recording(&state, &info.client_ref);
    *state.recording_missing.lock().unwrap_or_else(|p| p.into_inner()) = missing;
    *state.recording_started_at.lock().unwrap() = Some(Instant::now());
    state.auto_started.store(false, Ordering::SeqCst);
    // Record now's recording in the room is the person's, as a call started by hand is (decision 28), and after a crash
    // it comes back as that recording, never as a call.
    if crate::call_guard::by_hand(mode, source_app, false) {
        crate::recovery::mark_by_hand(&paths::recordings(&state.data_dir).join(&info.client_ref));
    }
    if crate::call_guard::recording_mode(mode, source_app).is_some() {
        crate::recovery::mark_in_person(&paths::recordings(&state.data_dir).join(&info.client_ref));
    }
    on_recording_started(app, &info);
    Ok(())
}

/// Record now (Phase 1C, A4), from the tray, the shortcut and the Record page: stops a running recording; else a meeting
/// or call on screen, or a browser that holds the microphone and plays sound (a call it can't name), is recorded with call
/// capture (both sides), anything else is the people in the room through the microphone, several speakers (REC-02: a
/// recording, not a voice note). It counts as started by hand: it is never skipped as a short automatic call, and pressing
/// again stops it.
/// The project a recording that starts now goes into: Record here's, once, which the person picked for it, else the default
/// one (Settings), which takes all of them by itself.
pub(crate) fn recording_project(state: &crate::AppState) -> Option<IntoProject> {
    take_once_or(&state.record_into, || state.settings().client_id.clone().map(IntoProject::by_itself))
}

/// What `once` holds, taken (so it is used once), else `default`.
fn take_once_or<T>(once: &std::sync::Mutex<Option<T>>, default: impl FnOnce() -> Option<T>) -> Option<T> {
    once.lock().unwrap_or_else(|p| p.into_inner()).take().or_else(default)
}

/// Record here (a project's page, projects_v2): Record now's recording (the meeting's call, or in the room), filed into
/// `client_id` from its start. Nothing while a recording runs (Record now would stop it); what was not used is
/// forgotten, so a later recording goes into the default project again.
pub async fn record_into(app: &AppHandle, client_id: String) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    if in_sight(&state).is_some() {
        return Err(AppError::msg("A recording is already running."));
    }
    *state.record_into.lock().unwrap_or_else(|p| p.into_inner()) = Some(IntoProject::picked(client_id));
    let started = record_now(app).await;
    state.record_into.lock().unwrap_or_else(|p| p.into_inner()).take();
    started
}

pub async fn record_now(app: &AppHandle) -> AppResult<()> {
    use crate::call_guard::RecordNow;
    let state = app.state::<crate::AppState>();
    let stops = in_sight(&state).is_some();
    let meeting = if stops { None } else { state.detect.call_to_record() };
    let plan = crate::call_guard::record_now(stops, meeting);
    match &plan {
        RecordNow::Stop => return stop_recording(app, false).await,
        RecordNow::Call(source) => start_call_recording(app, source.as_str(), false).await?,
        // No message pops up (REC-03): the pill says Recording, the window's status line Recording · in person.
        RecordNow::InPerson => start_microphone_or_sound(app, RecordingMode::MicNote, crate::call_guard::IN_PERSON_SOURCE)?,
    }
    // REC-03: only a call's start pops up; otherwise the pill, and the window's live status line, say it records. Nothing
    // does when the call is read only and the call window asks first (`read_only`).
    if state.capture.is_recording()
        && let Some(notice) = crate::call_guard::start_notice(&plan, &missing_now(&state))
    {
        toast_to(app, &notice, Target::Page("record"));
    }
    Ok(())
}

/// What the call recording that runs is missing right now, also before the first look of its check ([`check_system_side`]).
fn missing_now(state: &crate::AppState) -> Vec<crate::permissions::Missing> {
    let said = state.permissions_in_time();
    let mut watch = crate::audio::health::SystemWatch::default();
    if let Some(side) = state.capture.system_side() {
        watch.look(&side);
    }
    let known = state.recording_missing.lock().unwrap_or_else(|p| p.into_inner());
    crate::permissions::missing_in(RecordingMode::Call, said.as_ref(), &known, watch.warning())
}

/// The watchdog's start (Phase 1C, A5): a detected meeting that was not recording after 5 s.
pub async fn start_backup(app: &AppHandle, source: crate::detect::classify::SourceApp) {
    use crate::call_guard::{BACKUP_BODY, BACKUP_TITLE};
    let state = app.state::<crate::AppState>();
    // One that still waits for the computer records by itself, and says itself when it cannot.
    if state.capture.is_recording() || state.capture.is_opening() {
        return;
    }
    match start_call_recording(app, source.as_str(), true).await {
        // The call is read only: nothing started, and nothing says it did.
        Ok(()) if !state.capture.is_recording() => {}
        Ok(()) => {
            toast_to(app, BACKUP_TITLE, Target::Page("record"));
            crate::notifications::send(app, crate::notifications::Category::CallCapture, BACKUP_TITLE, BACKUP_BODY);
        }
        Err(e) => crate::refusal::say(app, &e.to_string(), crate::refusal::asked_by_meeting(&e)),
    }
}

pub async fn toggle_recording(app: &AppHandle) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    if in_sight(&state).is_some() {
        stop_recording(app, false).await
    } else {
        start_call_recording(app, "other", false).await
    }
}

/// Smaller than any real recording: the container headers alone are a few hundred bytes.
const MIN_AUDIO_BYTES: u64 = 1024;

/// A recording with nothing in it: nothing reached the app's input.
pub(crate) const NO_SOUND: &str = "No sound was captured, so nothing was saved. Check your microphone and the audio device, then try again.";
/// A recording of exact zeros on both sides (D-168): the input runs but the system hands over silence, as macOS does
/// for an app it doesn't let use the microphone and the computer's sound (a build not signed as the one allowed).
pub(crate) const WITHHELD: &str = "Your computer gave EchoLedger only silence, so nothing was saved. Allow EchoLedger in System Settings › Privacy & Security › Microphone and System Audio Recording, then try again.";

/// What the "nothing was saved" notice says (pure).
pub(crate) fn silent_recording_message(withheld: bool) -> &'static str {
    if withheld { WITHHELD } else { NO_SOUND }
}

/// Whether both sides ran for over a second and every sample was exactly zero (D-168). A microphone that is merely
/// quiet or muted still has its noise floor a few steps above zero; a moment too short to tell, or a side that wrote
/// nothing, is not counted.
pub(crate) fn input_withheld(mic_wav: &std::path::Path, system_wav: &std::path::Path) -> bool {
    let silent_for_a_second = |path: &std::path::Path| -> bool {
        let Ok(mut reader) = hound::WavReader::open(path) else { return false };
        if reader.duration() < 16_000 {
            return false;
        }
        reader.samples::<i16>().all(|s| matches!(s, Ok(0)))
    };
    silent_for_a_second(mic_wav) && silent_for_a_second(system_wav)
}

/// A recording started: fresh session link, pill shown (unless the user hides it later), state ticker running.
fn on_recording_started(app: &AppHandle, info: &crate::audio::RecordingInfo) {
    let state = app.state::<crate::AppState>();
    // Every start says what asked for it (start_log): a recording nobody remembers starting is explained by the log.
    let kind = match info.mode {
        RecordingMode::Call => "call",
        RecordingMode::VoiceNote => "voice_note",
        RecordingMode::MicNote => "mic_note",
    };
    // The chip's Record starts a call that follows its app, yet the person asked for it.
    let by = crate::start_log::current();
    let by_itself = state.auto_started.load(Ordering::SeqCst) && by != crate::start_log::StartedBy::Chip;
    crate::start_log::note(&state.data_dir, &crate::start_log::start_line(by, kind, &info.source_app, by_itself, &info.client_ref));
    state.session_link.lock().unwrap_or_else(|p| p.into_inner()).start(&info.client_ref);
    // A recording is a call for the four windows' screen-share default: hidden at once, before its windows come.
    crate::privacy::calls_changed(app);
    state.pill_hidden.store(false, Ordering::SeqCst);
    state.captions_on_resume.store(false, Ordering::SeqCst);
    *state.device_status.lock().unwrap_or_else(|p| p.into_inner()) = Default::default();
    crate::overlay::set_pill_visible(app, true);
    start_ticker(app);
    emit_status(app);
    emit_recording_state(app);
    check_bluetooth_mic(app, info);
    crate::screens::on_recording_started(app, info);
    // A prep armed for this meeting starts its Live Assist session, or the card asks (`assist::live::decide`).
    crate::assist::live::on_recording_started(app, info);
}

/// Whether the recording's microphone is Bluetooth (v1.5), asked of the system beside the start so the start does not
/// wait for it; the pill shows "Accuracy is lower with Bluetooth mics" when it is.
fn check_bluetooth_mic(app: &AppHandle, info: &crate::audio::RecordingInfo) {
    let state = app.state::<crate::AppState>();
    state.bluetooth_mic.store(false, Ordering::SeqCst);
    if info.mode == RecordingMode::VoiceNote {
        return; // this computer's sound only
    }
    let (app, client_ref) = (app.clone(), info.client_ref.clone());
    std::thread::spawn(move || {
        let devices = crate::audio::platform::input_devices();
        let preferred = crate::audio::platform::preferred_mic();
        if !crate::audio::platform::mic_in_use(&devices, preferred.as_deref()).is_some_and(|d| d.bluetooth) {
            return;
        }
        let state = app.state::<crate::AppState>();
        // Still the same recording (a very short one may have ended meanwhile).
        if state.capture.info().is_some_and(|i| i.client_ref == client_ref) {
            state.bluetooth_mic.store(true, Ordering::SeqCst);
            emit_recording_state(&app);
        }
    });
}

/// Stops captions (waiting for their final turns) and the capture. Returns the finished files, the server session
/// that captions opened (if any) and the caption provider.
async fn end_capture(app: &AppHandle) -> AppResult<Option<(FinishedRecording, Option<String>, Option<String>)>> {
    end_capture_with(app, PillAfter::Close).await
}

/// [`end_capture`], keeping the pill up when another recording takes it at once ([`PillAfter::Stay`]).
async fn end_capture_with(app: &AppHandle, pill: PillAfter) -> AppResult<Option<(FinishedRecording, Option<String>, Option<String>)>> {
    let state = app.state::<crate::AppState>();
    let provider = state.live.provider();
    let runs = state.capture.info();
    if state.stream.end(app) {
        state.live.wait_closed(Duration::from_secs(3)).await; // final turns flush
    }
    // Somebody else has stopped it meanwhile, and another one runs by now: that one is not meant.
    if state.capture.info().is_some_and(|now| runs.as_ref().is_none_or(|runs| runs.client_ref != now.client_ref)) {
        return Ok(None);
    }
    state.captions_on_resume.store(false, Ordering::SeqCst);
    let session = begin_stop(&state, runs.as_ref());
    // Screens first, while the recording's clock still runs (a screen being written keeps its moment).
    crate::screens::on_recording_ended(app).await;
    let sides = state.capture.sides_heard();
    let finished = state.capture.stop();
    // Whatever the stop answers, the recording is over: its captions and pill close with it (one whose files could not
    // be finished too, so no pill is ever left with nothing recording), unless another recording takes the pill now, or began
    // while these files were being finished: its controls and all that is its own stay ([`begins_beside`]).
    if !state.capture.is_recording() {
        recording_over(app, pill);
    }
    let mut finished = finished?;
    if let Some(done) = finished.as_mut() {
        keep_capture_notes(&state, done);
        mark_missing_sound(&state, done);
    }
    if let (Some(heard), Some(done)) = (sides, finished.as_ref()) {
        check_sides(app, done.output.duration_ms, heard, done.joined, &done.info.client_ref);
    }
    Ok(finished.map(|f| (f, session, provider)))
}

/// What a recording that is over leaves behind: its watch, its device notes, the captions overlay and (unless another
/// recording takes it now) the pill.
fn recording_over(app: &AppHandle, pill: PillAfter) {
    let state = app.state::<crate::AppState>();
    state.session_link.lock().unwrap_or_else(|p| p.into_inner()).controls_gone();
    *state.system_watch.lock().unwrap_or_else(|p| p.into_inner()) = Default::default();
    state.bluetooth_mic.store(false, Ordering::SeqCst);
    state.recording_missing.lock().unwrap_or_else(|p| p.into_inner()).clear();
    *state.device_status.lock().unwrap_or_else(|p| p.into_inner()) = Default::default();
    set_overlay_visible(app, OVERLAY, false);
    if pill == PillAfter::Close {
        crate::overlay::set_pill_visible(app, false);
    }
    *state.recording_started_at.lock().unwrap() = None;
    crate::said_yes::gate::recording_over(app);
}

/// What went wrong with a finished recording's capture: in its folder (`capture-notes.txt`, beside its audio) and for
/// Copy diagnostics. Nothing is written when nothing went wrong.
fn keep_capture_notes(state: &crate::AppState, done: &crate::audio::FinishedRecording) {
    *state.last_capture_notes.lock().unwrap_or_else(|p| p.into_inner()) = done.capture_notes.clone();
    if !done.capture_notes.is_empty() {
        let _ = std::fs::write(done.output.dir.join("capture-notes.txt"), done.capture_notes.join("\n") + "\n");
    }
}

/// A bookmark with its length wherever the computer's sound was missing for a second or more, so that nobody reads it as a
/// silence (`audio::missing_sound`). Only with Madad's switch: there the call window tells of the same holes.
fn mark_missing_sound(state: &crate::AppState, done: &mut crate::audio::FinishedRecording) {
    done.markers = with_missing_sound(&crate::ui_flags::cached(state), std::mem::take(&mut done.markers), &done.info.client_ref, &crate::words::language());
}

/// The bookmarks of a recording as they are kept with these switches (pure but for the list of holes).
fn with_missing_sound(flags: &crate::ui_flags::UiFlags, markers: Vec<crate::net::models::MarkerDto>, recording: &str, language: &str) -> Vec<crate::net::models::MarkerDto> {
    if !flags.is_on(crate::madad::FLAG) {
        return markers;
    }
    crate::audio::missing_sound::bookmarked(markers, &crate::audio::missing_sound::of(recording), language)
}

/// Coach's "Help on every call automatically": a call recorded by itself starts Live Assist on that recording, with no
/// prep, while live_assist is on. It waits out the 5 s "Recording this call · Don't record" banner, and a call stopped
/// meanwhile gets nothing, nor one chosen to be deleted. A month whose Live Assist minutes are used starts nothing more (no captions, no session) once
/// the server has said so, and says it once, calmly; the call records all the same.
fn help_on_every_call(app: &AppHandle, auto: bool, client_ref: &str) {
    let state = app.state::<crate::AppState>();
    if !assists_every_call(auto, state.settings().assist_every_call, crate::ui_flags::cached(&state).is_on("live_assist")) {
        return;
    }
    let app = app.clone();
    let client_ref = client_ref.to_string();
    tauri::async_runtime::spawn(async move {
        let state = app.state::<crate::AppState>();
        while start_banner_shows(&state, &client_ref) {
            tokio::time::sleep(Duration::from_millis(250)).await;
        }
        let still_this_call = state.capture.info().is_some_and(|i| i.client_ref == client_ref);
        if !still_this_call || !wants_auto_help(call_choice_of(&state, &client_ref)) {
            return;
        }
        // Never on a test or exam page (V23-13): recording only there.
        if !crate::detect::helps_on_every_call(true, crate::detect::assistant_held_off(&app, &client_ref)) {
            return;
        }
        let month = chrono::Utc::now().format("%Y-%m").to_string();
        if !state.auto_help_budget.lock().unwrap_or_else(|p| p.into_inner()).may_start(&month) {
            return;
        }
        // The person may have pressed Live Assist during the banner: start_automatic then leaves their session alone.
        if let Err(e) = crate::assist::live::start_automatic(&app, client_ref).await {
            eprintln!("[echoledger] Live Assist on an automatic call: {e}");
            let first = state.auto_help_budget.lock().unwrap_or_else(|p| p.into_inner()).refused(&e, &month);
            if first {
                crate::notifications::send(&app, crate::notifications::Category::Usage, &crate::words::tr(&crate::words::named(ASSIST_EVERY_CALL_OFF)), &crate::words::tr(&auto_help_notice(&e)));
            }
        }
    });
}

/// The month (UTC, "YYYY-MM") whose Live Assist minutes the server said are used (`402 budget_exhausted`): automatic
/// starts wait for the next month, the notice is said once, and the menus say no live minutes are left. It clears when a
/// session starts or a session's plan says time is left ([`AutoHelpBudget::plan_says`]: a start's or a token refresh's);
/// the config's usage carries no assistant time, so nothing else clears it before the month ends.
#[derive(Debug, Default)]
pub struct AutoHelpBudget {
    spent: Option<String>,
}

impl AutoHelpBudget {
    /// Whether an automatic start may try this month.
    pub fn may_start(&self, month: &str) -> bool {
        self.spent.as_deref() != Some(month)
    }

    /// A refused automatic start: whether its notice is said (not when this month's minutes were already known used).
    pub fn refused(&mut self, e: &AppError, month: &str) -> bool {
        let minutes_used = matches!(e, AppError::Server { status: 402, code: Some(code), .. } if code == "budget_exhausted");
        if !minutes_used {
            return true;
        }
        let first = self.may_start(month);
        self.spent = Some(month.to_string());
        first
    }

    /// A session started, or a session's plan says live time is left (a start's or a token refresh's): the minutes are
    /// not used after all (the plan changed, time was added), so automatic starts and the menus go back to normal.
    pub fn minutes_left(&mut self) {
        self.spent = None;
    }

    /// The server's word on what is left (`seconds_left`): more than nothing clears a used month (pure but for that).
    pub fn plan_says(&mut self, seconds_left: Option<u64>) {
        if seconds_left.is_some_and(|left| left > 0) {
            self.minutes_left();
        }
    }
}

/// Whether a call still gets Live Assist by itself after its start banner: not one chosen to be deleted.
pub fn wants_auto_help(choice: Option<CallChoice>) -> bool {
    choice != Some(CallChoice::Delete)
}

/// The notice's second line: for used minutes the minutes alone (no captions run for this call), else the refusal's own.
pub fn auto_help_notice(e: &AppError) -> String {
    match e {
        AppError::Server { status: 402, code: Some(code), .. } if code == "budget_exhausted" => crate::words::named(ASSIST_MINUTES_USED),
        other => other.to_string(),
    }
}

/// This month's Live Assist minutes are used, said once with ASSIST_EVERY_CALL_OFF (in the new name: through
/// `words::named`).
pub const ASSIST_MINUTES_USED: &str = "This month's Call Assistant minutes are used up. They start again next month.";

/// The one calm line when Live Assist could not join a call by itself (through `words::named`).
pub const ASSIST_EVERY_CALL_OFF: &str = "Call Assistant isn't helping on this call. The call is still recording.";

/// Whether a call that has just started gets Live Assist by itself: recorded by itself, the setting on, Live Assist on.
pub fn assists_every_call(auto: bool, setting: bool, live_assist: bool) -> bool {
    auto && setting && live_assist
}

/// After each call (Phase 1C, A5): a side that was never heard is said, with why and how to fix it, as Call capture &
/// readiness, and on the page (`capture:one_sided`).
fn check_sides(app: &AppHandle, duration_ms: u64, heard: (bool, bool), joined: crate::audio::Joined, client_ref: &str) {
    // In the window's language, on the page and in the notification; tied to its recording.
    let say = |app: &AppHandle, said: crate::call_guard::OneSidedWords, client_ref: &str| {
        let words = said.for_recording(client_ref);
        let _ = app.emit("capture:one_sided", &words);
        crate::notifications::send(app, crate::notifications::Category::CallCapture, &words.title, &format!("{} {}", words.reason, words.fix));
    };
    // A side that was not there from the beginning is said first: why it is missing is known then.
    if let Some(said) = crate::call_guard::joined_late(joined, heard.0) {
        say(app, said, client_ref);
    } else if crate::call_guard::both_sides_heard(duration_ms, heard) {
        // Both sides heard (a call long enough to tell): an earlier call's "Only your voice was recorded" is over.
        let _ = app.emit("capture:both_sides", client_ref);
    } else if crate::call_guard::is_one_sided(duration_ms, heard) {
        // What the computer allows is asked for these words only, and beside the stop: the recording is filed and sent whether it
        // answers or not.
        let (app, client_ref) = (app.clone(), client_ref.to_owned());
        tauri::async_runtime::spawn_blocking(move || {
            let state = app.state::<crate::AppState>();
            let allows = state.permissions_in_time().unwrap_or_else(|| state.permission_memory_now().overlay(crate::permissions::Permissions::UNSAID));
            let whole_system = crate::audio::platform::system_audio_note().is_some();
            if let Some(said) = crate::call_guard::one_sided(duration_ms, heard, &allows, whole_system) {
                say(&app, said.in_words(), &client_ref);
            }
        });
    }
}

/// What a press for the recording on the screen finds.
#[derive(Debug, PartialEq, Eq)]
pub(crate) enum Pressed {
    /// It records: whoever pressed goes on with it.
    Runs(String),
    /// Somebody else has stopped it and finishes its files (a quit, a Stop just before), and reads there what was pressed.
    Finishes,
    /// Another one is on the screen than the one that was meant.
    Another,
    Nothing,
}

/// The one way for everybody who stops, discards, deletes or pauses a recording, before anybody asks what records: a quit lets
/// go of the microphone first and finishes the files then, for as long as the recording was. Noted first
/// (`SessionLink::pressed`), so whoever has the files does what the person wanted, and nothing records again when the log-out
/// is called off. `meant`: only this recording; None: the one that records, else the one whose files are being finished.
pub(crate) fn press(state: &crate::AppState, press: Press, meant: Option<&str>) -> Pressed {
    // The capture knows first what records: a start tells the link only once its devices are open.
    let runs = state.capture.info().map(|info| info.client_ref);
    let mut link = state.session_link.lock().unwrap_or_else(|p| p.into_inner());
    if let Some(runs) = &runs {
        link.start(runs);
    }
    // By name also one whose files take longer than those of the next one, which was stopped since.
    let named = meant.filter(|meant| link.all_being_stopped().iter().any(|one| one == meant));
    let finishes = named.or_else(|| link.being_stopped()).map(str::to_owned);
    if let Some(one) = [&runs, &finishes].into_iter().flatten().find(|one| discards(meant, Some(one))) {
        link.pressed(press, one);
        return if runs.as_ref() == Some(one) { Pressed::Runs(one.clone()) } else { Pressed::Finishes };
    }
    // Its files are stored, and its controls close a moment later: too late for all but not to record again.
    if let Some(last) = link.last_stopped().filter(|last| discards(meant, Some(last))).map(str::to_owned) {
        link.pressed(press, &last);
    }
    if runs.is_some() || finishes.is_some() { Pressed::Another } else { Pressed::Nothing }
}

/// The recording that the person sees run. Buttons that start and stop, or that look at what runs, go by it and not by the
/// microphone alone: while a quit has let go of it and its controls still stand, they mean that recording. Once the windows were
/// told that nothing records (`start_ticker`, within a second) they start a new one at once, beside the files that are still
/// being finished.
fn in_sight(state: &crate::AppState) -> Option<crate::audio::RecordingInfo> {
    state.capture.info().or_else(|| state.session_link.lock().unwrap_or_else(|p| p.into_inner()).in_sight().cloned())
}

/// A recording's stop begins (`SessionLink::begin_stop`), also one whose start has not told the link yet. Its server session.
fn begin_stop(state: &crate::AppState, runs: Option<&crate::audio::RecordingInfo>) -> Option<String> {
    let mut link = state.session_link.lock().unwrap_or_else(|p| p.into_inner());
    if let Some(runs) = runs {
        link.start(&runs.client_ref);
        link.controls_stand(runs.clone());
    }
    link.begin_stop()
}

/// A recording is about to begin while the files of the one before are still being finished: what that one leaves behind goes
/// now, for its own end leaves everything alone once another one runs ([`end_capture_with`]).
fn begins_beside(app: &AppHandle) {
    let state = app.state::<crate::AppState>();
    let beside = !state.capture.is_recording() && state.session_link.lock().unwrap_or_else(|p| p.into_inner()).being_stopped().is_some();
    if beside {
        recording_over(app, PillAfter::Stay);
    }
}

/// Stops the recording; "After a call" decides what comes next (the Saved toast, or the chip). Auto mode never stops a
/// manual recording.
pub async fn stop_recording(app: &AppHandle, from_auto: bool) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    // The call may be over before its own start had an answer from the computer: a yes that comes later records nothing.
    if from_auto {
        state.opening_by_itself.call_is_over();
    }
    let opens = state.opening_by_itself.waits();
    if from_auto && !opens && !state.auto_started.load(Ordering::SeqCst) {
        return Ok(());
    }
    // A note is the person's own: the call that would have taken its place is over, and the note goes on. Before the press: that would
    // note a Stop on the note, and a log-out that is called off would not begin it again.
    if from_auto && in_sight(&state).is_some_and(|i| i.mode != RecordingMode::Call) {
        return Ok(());
    }
    // The person's Stop also ends a start that still waits, for the computer or for the end of a note, beside files that are being
    // finished too. Before anything else: one that gets through first is what runs, and is stopped below; none gets through later.
    if !from_auto {
        state.capture.stop_pressed();
    }
    let pressed = press(&state, Press::Stop, None);
    if pressed == Pressed::Finishes {
        return Ok(());
    }
    let auto = opens || state.auto_started.load(Ordering::SeqCst);
    let running = state.capture.info().map(|i| i.client_ref);
    let ended = match end_capture(app).await {
        Ok(Some((finished, session, provider))) => decide_finished(app, finished, session, provider, auto, true, None).map(drop),
        Ok(None) => Ok(()),
        // Its files could not be finished: what was written waits in the Library as recovered, never lost.
        Err(e) => {
            eprintln!("[echoledger] finishing a stopped recording: {e}");
            if running.as_deref().is_some_and(|r| keep_unfinished(app, r) || crate::said_yes::gate::goes(r)) { Ok(()) } else { Err(e) }
        }
    };
    forget_captions(app, running.as_deref()); // after the decision (it reads the buffered turns)
    crate::assist::live::end_with_recording(app, running.as_deref());
    emit_status(app);
    emit_recording_state(app);
    ended
}

/// Before every quit (the menu bar icon's and the app menu's Quit, ⌘Q; on a Mac also the Dock's Quit, logging out,
/// restarting and shutting down, `app_life`): a running recording is stopped and kept first, never lost. One keeping for
/// every quit: a quit that comes while it runs waits for it (`app_life::QuitSave`).
pub async fn save_before_quit(app: &AppHandle) {
    crate::app_life::quit_save()
        .run(|| async {
            let started = Instant::now();
            crate::read_only::app::end(app);
            // Before the look: a start that still waits for the computer either records already or never does.
            let state = app.state::<crate::AppState>();
            state.capture.stop_pressed();
            if state.capture.is_recording() {
                let _ = stop_recording_for_quit(app).await;
            }
            // Voice notes calls took over may still be being kept: they are saved, not left to come back as recovered,
            // in what is left of the quit's time.
            let _ = tokio::time::timeout(note_wait(started.elapsed()), async {
                while !notes_being_kept(&state).is_empty() {
                    tokio::time::sleep(NOTE_SAVES_POLL).await;
                }
            })
            .await;
        })
        .await;
}

/// How often Quit looks whether the voice notes still being kept are done.
const NOTE_SAVES_POLL: Duration = Duration::from_millis(100);

/// How long Quit waits for a voice note still being kept (pure): what is left of the quit's limit once the call's stop
/// took `spent`, so a quit never waits longer than a Mac lets it.
fn note_wait(spent: Duration) -> Duration {
    crate::app_life::SAVE_LIMIT.saturating_sub(spent)
}

/// Quit while recording: the recording is stopped and kept, or (Ask me) waits for the next start; never discarded,
/// nothing is shown.
pub async fn stop_recording_for_quit(app: &AppHandle) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    let auto = state.auto_started.load(Ordering::SeqCst);
    let running = state.capture.info().map(|i| i.client_ref);
    match end_capture(app).await {
        Ok(Some((finished, session, provider))) => decide_finished(app, finished, session, provider, auto, false, None).map(drop),
        Ok(None) => Ok(()),
        // Nobody finishes its files any more, so no quit waits for them: the next start brings back what was written, unless
        // the person wanted it gone.
        Err(e) => {
            if let Some(client_ref) = running.as_deref()
                && !(wanted_gone(&state, client_ref) && discard_unfinished(app, client_ref).is_ok())
            {
                let _ = state.session_link.lock().unwrap_or_else(|p| p.into_inner()).end_stop(client_ref);
                state.recording_sign_ins.forget(client_ref);
            }
            Err(e)
        }
    }
}

/// Whether the person discarded or deleted `client_ref` while somebody else was stopping it (a quit, a Stop just before), told
/// once to whoever could not finish its files.
fn wanted_gone(state: &crate::AppState, client_ref: &str) -> bool {
    state.session_link.lock().unwrap_or_else(|p| p.into_inner()).take_gone(client_ref).is_some()
}

/// "Stop and delete" on the pill's menu, and "Don't record" on the start banner: the recording ends and goes as the
/// card's Delete does, "Deleted · Undo" for 8 s and its files only once that time is over; Undo brings its card back.
pub async fn stop_and_delete(app: &AppHandle) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    // As every Stop: a call that takes the place of this note may still wait for the computer.
    state.capture.stop_pressed();
    let running = match press(&state, Press::Delete, None) {
        Pressed::Runs(recording) => Some(recording),
        Pressed::Finishes => return Ok(()),
        Pressed::Another | Pressed::Nothing => return Err(AppError::msg("Nothing is recording.")),
    };
    let auto = state.auto_started.load(Ordering::SeqCst);
    // Kept before the recording ends: an automatic Live Assist start waiting on this call sees it declined.
    if let Some(client_ref) = running.as_deref() {
        mark_deleting(&state, client_ref);
    }
    let ended = end_capture(app).await;
    // The Delete kept above has done its work once the capture has ended (it goes to decide_finished itself): taken
    // now, before anything can return early, so no stale entry stays behind. Whoever else has its files (a quit, a Stop just
    // before) reads the press itself.
    if let Some(client_ref) = running.as_deref() {
        let _ = take_call_choice(&state, client_ref);
    }
    match ended {
        Ok(Some((finished, session, provider))) => {
            decide_finished(app, finished, session, provider, auto, true, Some(CallChoice::Delete))?;
        }
        Ok(None) => {}
        // Its files could not be finished: what was written goes all the same (it was asked to), as Discard's, so it
        // never comes back as recovered.
        Err(e) => {
            eprintln!("[echoledger] finishing a recording stopped and deleted: {e}");
            if let Some(client_ref) = running.as_deref() {
                discard_unfinished(app, client_ref)?;
            }
        }
    }
    forget_captions(app, running.as_deref());
    crate::assist::live::end_without_last_turns(app, running.as_deref());
    emit_status(app);
    emit_recording_state(app);
    Ok(())
}

/// "Stop and delete" for the running recording `client_ref`, kept as its choice (ending its start banner) while it ends.
fn mark_deleting(state: &crate::AppState, client_ref: &str) {
    state.call_choice.set(client_ref, CallChoice::Delete);
    *state.start_banner.lock().unwrap_or_else(|p| p.into_inner()) = None;
}

/// The pill's menu during a call or meeting: "Transcribe this call" or "Save audio only" is what happens when it ends,
/// with no card then (chosen again, the last one counts); "Stop and delete" ends it now.
pub async fn call_choice_now(app: &AppHandle, choice: CallChoice) -> AppResult<()> {
    if choice == CallChoice::Delete {
        return stop_and_delete(app).await;
    }
    let state = app.state::<crate::AppState>();
    let Some(info) = state.capture.info() else { return Err(AppError::msg("Nothing is recording.")) };
    state.call_choice.set(&info.client_ref, choice);
    *state.start_banner.lock().unwrap_or_else(|p| p.into_inner()) = None;
    emit_recording_state(app);
    Ok(())
}

/// Who the running recording is with, for the sign-in here: nobody of a call that somebody else began before it. Whatever shows
/// or sends the caller asks here; the rules after a call ([`default_choice`]) are the recording's own, whoever is here.
pub fn caller_here(state: &crate::AppState, client_ref: &str) -> Option<crate::net::models::CallerDto> {
    state.recording_caller.of(client_ref).filter(|_| is_read_here(state, client_ref))
}

/// Whether the words of the recording of this run `client_ref` are for the sign-in here: it began in it, or is that account's.
fn is_read_here(state: &crate::AppState, client_ref: &str) -> bool {
    let started = state.recording_sign_ins.of(client_ref);
    // Nearly always the sign-in it began in is still here, and nothing more is read (the pill asks every second).
    started.as_ref().is_none_or(|s| s.number == state.sign_in_number())
        || crate::owner::may_read(recording_owner_locked(state, started.as_ref()).as_ref(), crate::notifications::signed_in(state).as_ref())
}

/// Which of the pill's two choices happens to the running recording `info` when none is made: the account's rules while
/// they apply, else this computer's "After a call" (`after_call::by_default`).
pub fn default_choice(state: &crate::AppState, info: &crate::audio::RecordingInfo) -> Option<CallChoice> {
    let auto = state.auto_started.load(Ordering::SeqCst);
    let caller = crate::pending::running_caller_name(state.recording_caller.of(&info.client_ref));
    let after = match crate::call_rules::Policy::of(state).after(&state.settings(), caller.as_deref(), &info.source_app, rules_apply(state, &info.client_ref, auto)) {
        crate::call_rules::CallAfter::Choose(after) => Some(after),
        crate::call_rules::CallAfter::DontRecord => None,
    };
    crate::after_call::by_default(info.mode, after)
}

/// The choice made on the pill for the running recording `client_ref`.
pub fn call_choice_of(state: &crate::AppState, client_ref: &str) -> Option<CallChoice> {
    state.call_choice.of(client_ref)
}

/// Whether the start banner shows for the running recording `client_ref` now: its first 5 s, no choice made yet.
pub fn start_banner_shows(state: &crate::AppState, client_ref: &str) -> bool {
    let banner = state.start_banner.lock().unwrap_or_else(|p| p.into_inner());
    banner.as_ref().is_some_and(|(r, at)| r == client_ref && at.elapsed() < Duration::from_secs(crate::after_call::START_BANNER_SECONDS))
        && call_choice_of(state, client_ref).is_none()
}

/// Takes the pill's choice for `client_ref` (and its start banner) when the recording ends.
fn take_call_choice(state: &crate::AppState, client_ref: &str) -> Option<CallChoice> {
    let mut banner = state.start_banner.lock().unwrap_or_else(|p| p.into_inner());
    if banner.as_ref().is_some_and(|(r, _)| r == client_ref) {
        *banner = None;
    }
    drop(banner);
    state.call_choice.take(client_ref)
}

/// Stop and discard at once (the pill's Cancel): nothing is kept, uploaded or transcribed; no card.
/// The pill's Discard (also a Live Assist start the person declined): the recording ends and nothing of it is kept or
/// uploaded; its open server session is queued for deletion.
/// `expected`: the recording meant (a declined Live Assist start names the one it started); when another runs by now,
/// nothing is discarded.
pub async fn cancel_recording(app: &AppHandle, expected: Option<&str>) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    // As every Stop. By name only that recording is meant, and no start beside it.
    if expected.is_none() {
        state.capture.stop_pressed();
    }
    let running = match press(&state, Press::Discard, expected) {
        Pressed::Runs(recording) => Some(recording),
        Pressed::Finishes | Pressed::Another => return Ok(()),
        Pressed::Nothing => return Err(AppError::msg("Nothing is recording.")),
    };
    match end_capture(app).await {
        Ok(Some((finished, session, _))) => {
            let _bound = LetGo(&state.recording_sign_ins, &finished.info.client_ref);
            let late = {
                let mut link = state.session_link.lock().unwrap_or_else(|p| p.into_inner());
                link.take_gone(&finished.info.client_ref);
                link.end_stop(&finished.info.client_ref)
            };
            pending::discard_recording_files(&state.data_dir, &finished.output.dir, &finished.info.client_ref);
            let sessions: Vec<String> = session.into_iter().chain(late).collect();
            delete_sessions(&state, state.recording_sign_ins.of(&finished.info.client_ref).as_ref(), &sessions)?;
        }
        Ok(None) => {}
        // Its files could not be finished: what was written goes all the same, so it never comes back as recovered.
        Err(e) => {
            eprintln!("[echoledger] finishing a discarded recording: {e}");
            if let Some(client_ref) = running.as_deref() {
                discard_unfinished(app, client_ref)?;
            }
        }
    }
    forget_captions(app, running.as_deref());
    crate::assist::live::end_with_recording(app, running.as_deref());
    emit_status(app);
    emit_recording_state(app);
    Ok(())
}

/// A finished recording that the person discarded while somebody else was stopping it: its files go at once, and its server
/// sessions are queued for deletion for the account it `started` in.
fn discard_finished(state: &crate::AppState, dir: &std::path::Path, client_ref: &str, sessions: &[String], started: Option<&crate::owner::SignIn>) -> AppResult<()> {
    let _ = take_call_choice(state, client_ref);
    pending::discard_recording_files(&state.data_dir, dir, client_ref);
    delete_sessions(state, started, sessions)
}

/// A recording to be discarded whose files could not be finished: what was written goes all the same, and its server
/// sessions with the text of its captions (also one opened while it stopped) are queued for deletion.
fn discard_unfinished(app: &AppHandle, client_ref: &str) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    let _bound = LetGo(&state.recording_sign_ins, client_ref);
    state.session_link.lock().unwrap_or_else(|p| p.into_inner()).take_gone(client_ref);
    let sessions = state.session_link.lock().unwrap_or_else(|p| p.into_inner()).end_failed_stop(client_ref);
    pending::discard_recording_files(&state.data_dir, &paths::recordings(&state.data_dir).join(client_ref), client_ref);
    delete_sessions(&state, state.recording_sign_ins.of(client_ref).as_ref(), &sessions)

}

/// Whether a discard meant for `expected` (any recording when `None`) applies to the recording `running` now (pure).
pub fn discards(expected: Option<&str>, running: Option<&str>) -> bool {
    match (expected, running) {
        (_, None) => false,
        (None, Some(_)) => true,
        (Some(expected), Some(running)) => expected == running,
    }
}

/// What a finished recording does next (the call choice, `after_call::outcome`): the card, a confirmation with Undo, or
/// kept at once. `interactive` is false when the app quits in the middle of a call: nothing is shown, and a recording
/// that would be asked about waits in the Library for the next start. `forced` is the pill's Stop and delete. Whether it
/// was kept (waiting for a choice, or kept): false when it went (nothing heard, a contact's Don't record, a short or
/// silent automatic call).
fn decide_finished(app: &AppHandle, finished: FinishedRecording, session: Option<String>, provider: Option<String>, auto: bool, interactive: bool, forced: Option<CallChoice>) -> AppResult<bool> {
    let state = app.state::<crate::AppState>();
    let client_ref = finished.info.client_ref.clone();
    // The sign-in it started in: whose it is is told from it as its decision is stored, and let go of on every way out.
    let started = state.recording_sign_ins.of(&client_ref);
    let _bound = LetGo(&state.recording_sign_ins, &client_ref);
    // Before it goes off the list: a recording that begins then empties the buffer of all that is not on it.
    let live_segments = state.captions.lock().unwrap().segments_of(&client_ref);
    let late = state.session_link.lock().unwrap_or_else(|p| p.into_inner()).end_stop(&client_ref);
    // Discarded while these files were being finished, by a quit or a Stop just before: nothing of it is kept.
    let gone = state.session_link.lock().unwrap_or_else(|p| p.into_inner()).take_gone(&client_ref);
    if gone == Some(Press::Discard) {
        let sessions: Vec<String> = session.into_iter().chain(late).collect();
        return discard_finished(&state, &finished.output.dir, &client_ref, &sessions, started.as_ref()).map(|()| false);
    }
    // Chosen on the pill during the call (taken whatever comes next, so it never reaches another recording).
    let pill = forced.or(gone.map(|_| CallChoice::Delete)).or_else(|| take_call_choice(&state, &client_ref));
    // A container with (almost) no audio frames means nothing was heard: tell the user instead of keeping a
    // recording the server would reject (the server enforces the same floor).
    let silent = std::fs::metadata(&finished.output.primary).map(|m| m.len() < MIN_AUDIO_BYTES).unwrap_or(true);
    // "Someone said no", pressed until now, also while these files were being finished: it goes, whatever else was chosen.
    let said_no = crate::said_yes::gate::decided(&client_ref);
    if silent {
        // Read before the folder goes: exact zeros mean the system withheld the input (D-168), not a quiet microphone.
        let withheld = input_withheld(&finished.output.mic_wav, &finished.output.system_wav);
        crate::recovery::delete_recording_folder(&finished.output.dir);
        crate::screens::forget(app, &client_ref);
        let sessions: Vec<String> = session.into_iter().chain(late).collect();
        delete_sessions(&state, started.as_ref(), &sessions)?;
        // The call is over too, so no step in its window says that a no was heard.
        if said_no && let Some(text) = crate::said_yes::gate::deleted_notice(&client_ref, crate::call_rules::STOPPED_TEXT) {
            crate::refusal::say(app, text, crate::refusal::Asked::Other);
        }
        // Deleted on purpose: nothing to say about what it held.
        if pill != Some(CallChoice::Delete) && !said_no {
            // Where Stop was pressed: the pill, still on screen as it closes, says it in plain words (a pill the person
            // hid stays hidden; a voice note a call took over is not the pill's any more, nor is this one once another
            // records); the main window has the whole of it, as before.
            if interactive && !state.capture.is_recording() && !state.pill_hidden.load(Ordering::SeqCst) {
                crate::lifecycle::emit(app, crate::overlay::PILL, "pill:nothing", crate::words::tr(crate::overlay::pill_life::nothing_recorded(withheld)));
            }
            crate::refusal::say(app, silent_recording_message(withheld), crate::refusal::Asked::Other);
        }
        return Ok(false);
    }

    let settings = state.settings();
    let mode = finished.info.mode;
    let now = Utc::now();
    let mut decision = PendingDecision::from_recording(
        &finished,
        DecisionInput {
            auto,
            client_name: None,
            live_segments,
            live_provider: provider,
            server_session_id: session,
            created_at: now,
            language: state.recording_language(&client_ref),
            language_marks: take_language_marks(&state, &client_ref),
            caller: take_caller(&state, &client_ref),
        },
    );
    let output = &finished.output;
    // The account's call rules while the flag is on (2.0.0-w), else this computer's own settings.
    // Rules apply to a call recorded by itself; one started by hand or from the "Record?" chip is the person's own
    // (decisions 28 and 29): no rule, Don't record or short call deletes it, it asks after it, and its card counts
    // for nothing toward "Always do this?".
    let end = crate::call_rules::Policy::of(&state).end_of_call(
        &settings,
        &crate::call_rules::Ended {
            caller_name: decision.caller_name(),
            source_app: &decision.source_app,
            is_call: mode == RecordingMode::Call,
            auto,
            rules_apply: rules_apply(&state, &client_ref, auto),
            pill_chosen: pill.is_some(),
        },
    );
    decision.auto = end.by_itself;
    // A contact's Don't record (decision 29: the only one that deletes a recording once made): what was written goes,
    // nothing is uploaded and nothing asks; a choice made on the pill during the call is the person's own and stands.
    // Before the short calls, so such a call is never kept for 24 hours among the skipped.
    if end.drops || said_no {
        let sessions: Vec<String> = decision.server_session_id().map(str::to_string).into_iter().chain(late).collect();
        drop_for_rule(app, &finished.output.dir, &client_ref, &sessions, started.as_ref());
        return Ok(false);
    }
    // Short or silent automatic calls go quietly, unless the person chose for this one: before every other rule.
    if pill.is_none()
        && let Some(reason) = crate::skipped::reason(end.by_itself, mode, output.duration_ms, crate::app_life::goes_on::too_short(&client_ref, end.short_call_seconds), output.speech_ms)
    {
        return skip_finished(app, decision, late, reason, now, started.as_ref()).map(|()| false);
    }
    // A Live Assist session from a prep saves its call without the after-call card (docs/API_ASSIST.md `auto_saved`).
    let assist_saved = take_assist_saved(&state, &client_ref);
    let quiet = crate::activity::in_quiet_hours(settings.quiet_hours, &settings.quiet_from, &settings.quiet_to, crate::notifications::local_minutes());
    let (setting, ask_when) = (end.setting, end.ask_when);
    let outcome = crate::after_call::outcome(OutcomeInput { setting, ask_when, mode, pill, assist_saved, interactive, quiet });
    // The end of the call (contract 2.0.0-z), before the card shows: from then on every device shows it waiting. Its
    // session, or one opened while it stopped. Not for one kept at once (its upload's finish carries ended_at); a silent
    // or skipped one sent its DELETE above. Stop and delete has it too, for its Undo.
    if !matches!(outcome, Outcome::KeepNow { .. }) {
        note_call_end(app, &finished, decision.server_session_id().or(late.as_deref()), started.as_ref());
    }
    let id = decision.id.clone();
    // The card, or (back to back: something else holds the window) one grouped card with this call saved as audio.
    let before = (outcome == Outcome::Ask && interactive).then(|| surfaces(&state).arrive(&id, !settings.card_hint_seen, Instant::now()));
    let card = before == Some(Before::Nothing);
    // A Delete chosen on the pill waits for the small card's "Deleted · Undo" (8 s) when that is what shows.
    let compact = interactive && matches!(outcome, Outcome::Confirm(CallChoice::Delete)) && crate::after_call_card::compact_now(app);
    let decision = match outcome {
        Outcome::Ask if card => decision.keeping_at(now + chrono::Duration::seconds(pending::CHIP_SECONDS)),
        Outcome::Ask if before.is_some() => decision.chosen_at(CallChoice::Audio, applied_at(now, CallChoice::Audio)),
        Outcome::Confirm(choice) => decision.chosen_at(choice, applied_after(now, choice, compact)),
        _ => decision,
    };
    let keep_at = decision.keep_at();
    let done = match outcome {
        Outcome::Confirm(choice) => Some(CallDone::of(&decision, choice, now)),
        Outcome::Ask if !card => Some(CallDone::of(&decision, CallChoice::Audio, now)),
        _ => None,
    };
    {
        let files = DecisionFiles::in_dir(&state.data_dir);
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        // Whose it is, told in the same step as it is stored: a sign-in as someone else since it started never makes it
        // the next account's (it waits for its own, or for good when that account was never known).
        let mut decision = decision;
        decision.owner = recording_owner_locked(&state, started.as_ref());
        files.add(decision)?;
        if let Some(late) = late {
            files.set_server_session(&id, &late)?;
        }
    }
    match outcome {
        Outcome::KeepNow { transcribe } => return keep_decision_as(app, &id, transcribe).map(|()| true),
        Outcome::Confirm(choice) => {
            let at = applied_after(now, choice, compact);
            if choice == CallChoice::Delete { schedule_discard(app, at) } else { schedule_keep(app, at) }
            if interactive && let Some(done) = done {
                // Never hidden: with something else in the window (another call's card above all), both are grouped.
                show_or_group(app, done);
            }
        }
        Outcome::Ask if card => {
            // The first card says where to change it, once; the small card has no room for it, so it waits for a larger
            // card (it is not seen yet).
            if !settings.card_hint_seen && !crate::after_call_card::compact_now(app) && state.update_settings(|s| s.card_hint_seen = true).is_ok() {
                // While the account's choices are kept (2.0.0-x), seen here is seen on every device.
                crate::call_prefs::queue(app, crate::call_prefs::HINT_SEEN, serde_json::Value::Bool(true));
            }
            if let Some(at) = keep_at {
                schedule_keep(app, at);
            }
        }
        Outcome::Ask => {
            if let (Some(before), Some(done)) = (before, done) {
                fold_into_group(app, before, done);
            }
        }
        Outcome::Wait => {}
    }
    emit_pending(app);
    refresh_after_call(app);
    Ok(true)
}

/// Back to back: `newest` needs the window while `before` holds it. Both go into the one grouped card, each call with its
/// Undo (a counting card's call saved as audio), and every choice in it is applied when the grouped card goes, so no
/// Undo shown there is ever too late.
fn fold_into_group(app: &AppHandle, before: Before, newest: CallDone) {
    let state = app.state::<crate::AppState>();
    let now = Utc::now();
    let store = DecisionFiles::in_dir(&state.data_dir).load();
    let calls = crate::after_call::grouped(before, |id| store.find(id).map(|d| CallDone::of(d, CallChoice::Audio, now)), newest);
    show_group(app, calls);
}

/// The grouped card with `calls` for 8 s: each call's choice is applied when it goes, a Delete's files a little later.
fn show_group(app: &AppHandle, calls: Vec<CallDone>) {
    let state = app.state::<crate::AppState>();
    let at = Utc::now() + chrono::Duration::seconds(crate::after_call::GROUP_SECONDS as i64);
    let calls = set_apply_time(&state, calls, at);
    if calls.is_empty() {
        return;
    }
    surfaces(&state).group_with(calls, Instant::now());
    schedule_keep(app, at);
    schedule_discard(app, at + discard_slack());
    refresh_after(app, Duration::from_secs(crate::after_call::GROUP_SECONDS));
}

fn discard_slack() -> chrono::Duration {
    chrono::Duration::from_std(crate::after_call::DISCARD_SLACK).unwrap_or_default()
}

/// Sets when each listed call's choice is applied (`at`; a Delete's files a little later) and returns the calls still
/// waiting, each saying so in its `until`.
fn set_apply_time(state: &crate::AppState, mut calls: Vec<CallDone>, at: chrono::DateTime<Utc>) -> Vec<CallDone> {
    let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
    let files = DecisionFiles::in_dir(&state.data_dir);
    for call in &mut calls {
        call.until = at.to_rfc3339();
        call.offer_always = None;
        let applied = if call.kind == CallChoice::Delete { files.discard_later(&call.id, at + discard_slack()) } else { files.choose(&call.id, call.kind, at) };
        if let Err(e) = applied {
            eprintln!("[echoledger] the grouped card's call {}: {e}", call.id);
        }
    }
    let store = files.load();
    calls.retain(|c| store.find(&c.id).is_some());
    calls
}

/// A card went (answered, timed out, opened or kept elsewhere): the rows held under it come back as the grouped card,
/// with `newest` (the card's own answer) when there is one; else `newest` alone shows as usual.
fn after_card(app: &AppHandle, held: Vec<CallDone>, newest: Option<CallDone>) {
    match (held.is_empty(), newest) {
        (true, Some(done)) => show_or_group(app, done),
        (true, None) => {}
        (false, newest) => show_group(app, held.into_iter().chain(newest).collect()),
    }
}

/// Applies a listed call's choice now (the grouped card's ×, Review's non-deletes).
fn apply_now(app: &AppHandle, call: &CallDone) {
    let done = if call.kind == CallChoice::Delete { discard_decision(app, &call.id) } else { keep_decision_as(app, &call.id, call.kind == CallChoice::Transcribe) };
    if let Err(e) = done {
        eprintln!("[echoledger] applying {}: {e}", call.id);
    }
}

/// When a choice made at `now` is applied: once its confirmation's Undo time is over (a deletion's files a little
/// later still, so an Undo pressed at the last moment finds them).
fn applied_at(now: chrono::DateTime<Utc>, choice: CallChoice) -> chrono::DateTime<Utc> {
    applied_after(now, choice, false)
}

/// [`applied_at`] for the confirmation that shows: on the small card (`compact`) "Deleted · Undo" has 8 s
/// (`after_call_card::confirm_for`).
fn applied_after(now: chrono::DateTime<Utc>, choice: CallChoice, compact: bool) -> chrono::DateTime<Utc> {
    let mut wait = crate::after_call_card::confirm_for(compact, choice);
    if choice == CallChoice::Delete {
        wait += crate::after_call::DISCARD_SLACK;
    }
    now + chrono::Duration::from_std(wait).unwrap_or_else(|_| chrono::Duration::seconds(7))
}

/// Tells the after-call window again once `after` is over (a confirmation or the grouped card has gone).
fn refresh_after(app: &AppHandle, after: Duration) {
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        tokio::time::sleep(after + Duration::from_millis(100)).await;
        refresh_after_call(&app);
    });
}

fn surfaces(state: &crate::AppState) -> std::sync::MutexGuard<'_, crate::after_call::Surfaces> {
    state.after_call.lock().unwrap_or_else(|p| p.into_inner())
}

/// A short or silent automatic call (v1.5): nothing is shown, kept or uploaded. It waits in `skipped.json` for 24 hours
/// so Activity can restore it; a server session captions opened for it is deleted at once (a restored call opens a
/// new one when it uploads).
fn skip_finished(app: &AppHandle, mut decision: PendingDecision, late: Option<String>, reason: SkipReason, now: chrono::DateTime<Utc>, started: Option<&crate::owner::SignIn>) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    let sessions: Vec<String> = decision.take_server_session().into_iter().chain(late).collect();
    delete_sessions(&state, started, &sessions)?;
    let mut call = SkippedCall { decision, reason, skipped_at: now };
    let expires = call.expires_at();
    {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        // Whose it is, told as it is stored (a restore from Activity uploads it for that account only).
        call.decision.owner = recording_owner_locked(&state, started);
        SkippedFiles::in_dir(&state.data_dir).add(call)?;
    }
    schedule_purge(app, expires);
    emit_skipped(app);
    Ok(())
}

/// The skipped calls Activity lists (still restorable, newest first); the ones whose 24 hours are over go first.
pub fn skipped_items(app: &AppHandle) -> Vec<SkippedItem> {
    purge_skipped(app);
    let state = app.state::<crate::AppState>();
    SkippedFiles::in_dir(&state.data_dir).load().read_by(crate::notifications::signed_in(&state).as_ref()).ui_items(Utc::now())
}

/// `skipped:changed` with the whole list.
pub fn emit_skipped(app: &AppHandle) {
    let state = app.state::<crate::AppState>();
    let items = SkippedFiles::in_dir(&state.data_dir).load().read_by(crate::notifications::signed_in(&state).as_ref()).ui_items(Utc::now());
    let _ = app.emit("skipped:changed", items);
}

/// Restore on Activity's skipped line: the call is kept like any other (upload, then the final transcript).
pub fn restore_skipped(app: &AppHandle, id: &str) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        SkippedFiles::in_dir(&state.data_dir).restore(id, Utc::now())?;
    }
    state.upload_notify.notify_one();
    emit_skipped(app);
    emit_uploads(app);
    emit_status(app);
    Ok(())
}

/// Deletes the skipped calls whose 24 hours are over.
pub fn purge_skipped(app: &AppHandle) {
    let state = app.state::<crate::AppState>();
    let done = {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        SkippedFiles::in_dir(&state.data_dir).purge(Utc::now())
    };
    match done {
        Ok(ids) if !ids.is_empty() => {
            for id in &ids {
                crate::screens::forget(app, id);
            }
            emit_skipped(app);
        }
        Ok(_) => {}
        Err(e) => eprintln!("[echoledger] removing skipped calls: {e}"),
    }
}

/// Wakes up when a skipped call's 24 hours are over (the list is also cleaned whenever it is read and at start).
fn schedule_purge(app: &AppHandle, at: chrono::DateTime<Utc>) {
    let wait = (at - Utc::now()).to_std().unwrap_or_default() + Duration::from_secs(1);
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        tokio::time::sleep(wait).await;
        purge_skipped(&app);
    });
}

/// Keep: the recording moves to the upload queue and the final transcript follows.
pub fn keep_decision(app: &AppHandle, id: &str) -> AppResult<()> {
    keep_decision_as(app, id, true)
}

/// "Save audio" (contract 1.8.0-e): kept and uploaded as audio only, not transcribed.
pub fn keep_decision_audio(app: &AppHandle, id: &str) -> AppResult<()> {
    keep_decision_as(app, id, false)
}

fn keep_decision_as(app: &AppHandle, id: &str, transcribe: bool) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        let files = DecisionFiles::in_dir(&state.data_dir);
        if transcribe { files.keep(id)? } else { files.keep_audio(id)? };
    }
    state.upload_notify.notify_one();
    after_decision(app, id);
    emit_uploads(app);
    Ok(())
}

/// The card's answer: Transcribe, its × / Esc / swipe (Save audio only) or Delete. Chosen now and applied once the
/// confirmation's 8 s are over, so Undo brings the card back with nothing uploaded or deleted. The same choice three
/// times in a row offers "Always do this?" once.
pub fn card_answer(app: &AppHandle, id: &str, choice: CallChoice) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    let now = Utc::now();
    let at = applied_after(now, choice, crate::after_call_card::compact_now(app));
    let decision = {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        let files = DecisionFiles::in_dir(&state.data_dir);
        if choice == CallChoice::Delete { files.discard_later(id, at)? } else { files.choose(id, choice, at)? }
    };
    let mut offer = None;
    // While the account's rules decide (2.0.0-w), its After each call for this app, and a card of a call the person
    // started counts for nothing (decision 28).
    let policy = crate::call_rules::Policy::of(&state);
    let counts = !policy.follows_account() || decision.auto;
    let now_after = policy.after_each_call(&state.settings(), Some(&decision.source_app));
    if counts {
        match state.update_settings(|s| {
            let streak = crate::after_call::next_streak(s.card_streak, choice);
            s.card_streak = Some(streak);
            offer = crate::after_call::offers_always(streak, s.always_offered, now_after);
            s.always_offered |= offer.is_some();
        }) {
            // While the account's choices are kept (2.0.0-x), each one that changed goes, on its own.
            Ok(settings) => {
                crate::call_prefs::queue(app, crate::call_prefs::STREAK, crate::call_prefs::streak_to_wire(settings.card_streak));
                if offer.is_some() {
                    crate::call_prefs::queue(app, crate::call_prefs::ALWAYS_OFFERED, serde_json::Value::Bool(true));
                }
            }
            Err(e) => eprintln!("[echoledger] counting the card's answers: {e}"),
        }
    }
    // The offer of a rule for this contact or app (2.0.0-x): counted only while the account's rules decide and only for a
    // call recorded by itself (never one started by hand or from the "Record?" chip, decision 28); never shown beside
    // "Always do this?" (the answer still counts).
    let rule_offer = if policy.follows_account() && decision.auto { offer_rule_for(&state, &decision, choice, offer.is_none()) } else { None };
    let held = surfaces(&state).clear_card(id).unwrap_or_default();
    if choice == CallChoice::Delete { schedule_discard(app, at) } else { schedule_keep(app, at) }
    after_card(app, held, Some(CallDone { offer_always: offer, offer_rule: rule_offer.as_ref().map(|(_, o)| o.clone()), ..CallDone::of(&decision, choice, now) }));
    if let Some((sign_in, rule)) = rule_offer {
        wait_for_rule_offer(app, id, sign_in, rule);
    }
    emit_pending(app);
    refresh_after_call(app);
    Ok(())
}

/// A confirmation in the window; when something else holds it (another call's card, confirmation or the grouped card),
/// the two are grouped instead, so no confirmation or Undo is ever hidden.
fn show_or_group(app: &AppHandle, done: CallDone) {
    // Its own time: "Deleted · Undo" stays 8 s on the small card, as its choice waits (`applied_after`).
    let time = crate::after_call_card::confirm_for(crate::after_call_card::compact_now(app), done.kind);
    let done = if time == Duration::from_secs(crate::after_call::CONFIRM_SECONDS) {
        done
    } else {
        CallDone { until: (Utc::now() + chrono::Duration::from_std(time).unwrap_or_default()).to_rfc3339(), ..done }
    };
    let before = surfaces(&app.state::<crate::AppState>()).show_done_for(done.clone(), Instant::now(), time);
    if before == Before::Nothing {
        refresh_after(app, time);
    } else {
        fold_into_group(app, before, done);
    }
}

/// Transcribe on "Saved as audio": it is transcribed instead, with "Transcribing… · Undo" for 8 s.
pub fn done_transcribe(app: &AppHandle, id: &str) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    let now = Utc::now();
    let at = applied_at(now, CallChoice::Transcribe);
    let decision = {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        DecisionFiles::in_dir(&state.data_dir).choose(id, CallChoice::Transcribe, at).map_err(|_| AppError::msg(TRANSCRIBE_TOO_LATE))?
    };
    let done = CallDone::of(&decision, CallChoice::Transcribe, now);
    // On a row (the grouped card, or under a card) it changes in place, applied when that row's time comes.
    let listed = surfaces(&state).listed(id, Instant::now()).map(|c| c.until.clone());
    match listed {
        Some(until) => {
            if let Ok(row_at) = chrono::DateTime::parse_from_rfc3339(&until) {
                let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
                let _ = DecisionFiles::in_dir(&state.data_dir).choose(id, CallChoice::Transcribe, row_at.with_timezone(&Utc));
            }
            surfaces(&state).update_listed(CallDone { until, ..done });
        }
        None => show_or_group(app, done),
    }
    schedule_keep(app, at);
    emit_pending(app);
    refresh_after_call(app);
    refresh_after(app, Duration::from_secs(crate::after_call::CONFIRM_SECONDS));
    Ok(())
}

/// Undo on a confirmation ("Transcribing…", "Saved as audio", "Deleted") or on a row: nothing was applied yet, so the call
/// is back on its card, which counts its 8 s again (then saves the audio only). Whatever else was on screen (the rest of
/// the grouped card) stays under the card with its own Undo, and none of it is applied until the card is answered. An
/// error when its time was already over.
pub fn call_undo(app: &AppHandle, id: &str) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    // The choice is taken back, and with it any offer it made: not turned down, and not spent.
    if let Some(waiting) = take_rule_offer(&state, id) {
        unoffer(&state, &waiting);
    }
    let now = Utc::now();
    let at = now + chrono::Duration::seconds(pending::CHIP_SECONDS);
    let store = {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        let files = DecisionFiles::in_dir(&state.data_dir);
        files.ask_again(id, at).map_err(|_| AppError::msg(UNDO_TOO_LATE))?;
        files.load()
    };
    let held = surfaces(&state).ask_again(id, |other| store.find(other).map(|d| CallDone::of(d, CallChoice::Audio, now)), Instant::now());
    // Paused: the rows under the card wait past its 8 s and the grouped card it comes back as.
    let paused = at + chrono::Duration::seconds(crate::after_call::GROUP_SECONDS as i64 + 1);
    let held = set_apply_time(&state, held, paused);
    {
        let mut surfaces = surfaces(&state);
        for row in held {
            surfaces.update_listed(row);
        }
    }
    schedule_keep(app, at);
    emit_pending(app);
    refresh_after_call(app);
    Ok(())
}

/// The mouse over the small card (`after_call_card`) or off it: over it, the card's time stops where it is (held for
/// at most `after_call_card::HOVER_HOLD`); off it, it counts on from there. Nothing for a card no longer on screen.
pub fn card_hover(app: &AppHandle, id: &str, over: bool) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    if surfaces(&state).card() != Some(id) {
        crate::after_call_card::hover_leave(id);
        return Ok(());
    }
    let now = Utc::now();
    let files = DecisionFiles::in_dir(&state.data_dir);
    let keep_at = if over { files.load().find(id).filter(|d| d.chosen().is_none()).and_then(PendingDecision::keep_at) } else { None };
    let Some(at) = crate::after_call_card::hover_deadline(id, over, keep_at, now) else { return Ok(()) };
    let held = {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        files.hold_card(id, at)?
    };
    if !held {
        crate::after_call_card::hover_leave(id);
        return Ok(());
    }
    schedule_keep(app, at);
    if over {
        crate::after_call_card::watch_hover(app, id);
    }
    refresh_after_call(app);
    Ok(())
}

/// The mouse over the Undo confirmation or the grouped card, or off it: over it, its time stops where it is (held for at
/// most `after_call_card::HOVER_HOLD`) and its calls' choices wait with it; off it, it counts on from there. Nothing
/// when neither is on screen.
pub fn undo_hover(app: &AppHandle, over: bool) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    let now = Instant::now();
    let shown = surfaces(&state).undo_shown(now);
    let Some((key, calls, left)) = shown else {
        crate::after_call_card::undo_hover_forget();
        return Ok(());
    };
    let Some(wait) = crate::after_call_card::undo_hover_wait(&key, over, left) else { return Ok(()) };
    let at = Utc::now() + chrono::Duration::from_std(wait).unwrap_or_default();
    {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        let files = DecisionFiles::in_dir(&state.data_dir);
        // Each call waits with the card (a Delete's files a little later); its offers stay on it.
        for call in &calls {
            let applied = if call.kind == CallChoice::Delete { files.discard_later(&call.id, at + discard_slack()) } else { files.choose(&call.id, call.kind, at) };
            if let Err(e) = applied {
                eprintln!("[echoledger] holding the Undo of {}: {e}", call.id);
            }
        }
    }
    surfaces(&state).hold_undo(now + wait, &at.to_rfc3339());
    schedule_keep(app, at);
    schedule_discard(app, at + discard_slack());
    refresh_after(app, wait);
    if over {
        crate::after_call_card::watch_undo_hover(app);
    }
    refresh_after_call(app);
    Ok(())
}

/// The offer of a rule a card's answer makes now, counted for this sign-in (2.0.0-x), with that sign-in's id: only while
/// the account's rules are kept. The answer always counts; `show` false holds the offer back.
fn offer_rule_for(state: &crate::AppState, decision: &PendingDecision, choice: CallChoice, show: bool) -> Option<(String, crate::call_prefs::RuleOffer)> {
    let rules = crate::call_rules::kept(state)?;
    let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
    // What becomes of somebody else's call is no habit of this person's.
    if !crate::owner::may_read(decision.owner.as_ref(), crate::notifications::signed_in(state).as_ref()) {
        return None;
    }
    let sign_in = state.sign_in_id()?;
    let mut offers = crate::call_prefs::Offers::load(&state.data_dir, &sign_in);
    let offer = offers.count(&rules, decision.caller_name(), &decision.source_app, choice, show);
    if let Err(e) = offers.save(&state.data_dir) {
        eprintln!("[echoledger] counting the choices for an offer: {e}");
    }
    offer.map(|o| (sign_in, o))
}

/// The confirmation showing now, if any.
fn shown_done(state: &crate::AppState) -> Option<CallDone> {
    surfaces(state).done(Instant::now()).cloned()
}

/// The offer of a rule on the confirmation of `id`, made for `sign_in`: when it shows (not grouped with other calls),
/// it waits for Yes or No; still there once the confirmation's time is over, it was ignored, and it is turned down for
/// every device of that account (never another's: a sign-in since then drops it).
fn wait_for_rule_offer(app: &AppHandle, id: &str, sign_in: String, offer: crate::call_prefs::RuleOffer) {
    let state = app.state::<crate::AppState>();
    let seconds = crate::after_call::CONFIRM_SECONDS;
    // A little before the window's own end of the confirmation, so a refresh as it ends never reads "ignored" as
    // "replaced".
    let until = Instant::now() + Duration::from_secs(seconds) - Duration::from_millis(300);
    let waiting = crate::call_prefs::WaitingOffer { id: id.to_string(), sign_in, offer, until };
    let shown = shown_done(&state);
    let unseen = state.rule_offer.lock().unwrap_or_else(|p| p.into_inner()).wait(waiting, shown.as_ref());
    // Grouped with other calls (or one before it, replaced): never seen, not spent.
    if let Some(unseen) = unseen {
        unoffer(&state, &unseen);
    }
    let (app, id) = (app.clone(), id.to_string());
    tauri::async_runtime::spawn(async move {
        tokio::time::sleep(Duration::from_secs(seconds + 1)).await;
        // Held while the mouse is over it (`undo_hover`): not ignored while it still shows.
        while shown_done(&app.state::<crate::AppState>()).is_some_and(|d| d.id == id) {
            tokio::time::sleep(Duration::from_secs(1)).await;
        }
        if let Some(ignored) = take_rule_offer(&app.state::<crate::AppState>(), &id) {
            crate::call_prefs::queue_declined(&app, &ignored.sign_in, ignored.offer.declined());
        }
    });
}

/// The window changed: an offer whose confirmation no longer shows it before its time is over (Transcribe on it, another
/// call grouped with it) leaves, unspent.
fn follow_rule_offer(state: &crate::AppState) {
    let shown = shown_done(state);
    let gone = state.rule_offer.lock().unwrap_or_else(|p| p.into_inner()).follow(shown.as_ref(), Instant::now());
    if let Some(gone) = gone {
        unoffer(state, &gone);
    }
}

/// An offer of a rule that was never answered (not seen, its choice undone, its Yes not saved): its sign-in may be
/// offered it again. Another sign-in now, nothing (its counts went with it).
fn unoffer(state: &crate::AppState, waiting: &crate::call_prefs::WaitingOffer) {
    let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
    if state.sign_in_id().as_deref() != Some(waiting.sign_in.as_str()) {
        return;
    }
    let mut offers = crate::call_prefs::Offers::load(&state.data_dir, &waiting.sign_in);
    if offers.unoffer(&waiting.offer)
        && let Err(e) = offers.save(&state.data_dir)
    {
        eprintln!("[echoledger] counting the choices for an offer: {e}");
    }
}

/// The offer of a rule waiting on the confirmation of `id`, taken (answered once).
fn take_rule_offer(state: &crate::AppState, id: &str) -> Option<crate::call_prefs::WaitingOffer> {
    state.rule_offer.lock().unwrap_or_else(|p| p.into_inner()).take(id)
}

/// The offer of a rule answered on the confirmation of `id`: Yes makes the rule (as Call rules does, checked for the
/// lock); No turns it down, never made again on any device. Only for the sign-in it was made for. A Yes that can't be
/// saved (offline) saves nothing, turns nothing down, and leaves the offer unspent.
pub async fn call_rule_offer(app: &AppHandle, id: &str, yes: bool) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    if yes {
        crate::commands::ensure_unlocked(&state)?;
    }
    let Some(waiting) = take_rule_offer(&state, id) else { return Ok(()) };
    surfaces(&state).drop_rule_offer(id);
    refresh_after_call(app);
    // The sign-in's id and its client, read together: a Yes goes with the token of the account the offer was made for,
    // or not at all.
    let Some((sign_in, api)) = crate::call_prefs::signed_in(&state) else { return Ok(()) };
    if sign_in != waiting.sign_in {
        return Ok(());
    }
    if !yes {
        crate::call_prefs::queue_declined(app, &waiting.sign_in, waiting.offer.declined());
        return Ok(());
    }
    let saved = crate::commands::call_rule_save_with(app, &api, waiting.offer.rule()).await.map(|_| ());
    if saved.is_err() {
        unoffer(&state, &waiting);
    }
    saved
}

/// "Always do this?" › Yes on a confirmation: After each call becomes that choice (Don't record calls for Delete).
pub fn call_always(app: &AppHandle, id: &str, value: crate::settings::AfterEachCall) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    surfaces(&state).drop_offer(id);
    // While the account's rules decide (2.0.0-w), its After each call, the same on every device.
    if crate::call_rules::kept(&state).is_some() {
        let app = app.clone();
        tauri::async_runtime::spawn(async move {
            if let Err(e) = crate::call_rules::set_after_call(&app, crate::call_rules::after_call_of(value)).await {
                let _ = app.emit("app:error", e.to_string());
            }
            refresh_after_call(&app);
        });
        return Ok(());
    }
    let settings = state.update_settings(|s| s.set_after_each_call(value))?;
    let _ = app.emit("settings:changed", &settings);
    emit_status(app);
    refresh_after_call(app);
    Ok(())
}

/// The grouped card's Review: the Library, where each call can be transcribed or deleted. What is kept is applied now
/// and shows there; a Delete is never applied out of sight, so its row stays in the grouped card with its Undo.
pub fn group_review(app: &AppHandle) {
    let rows = surfaces(&app.state::<crate::AppState>()).take_group(Instant::now());
    let (deletes, kept): (Vec<CallDone>, Vec<CallDone>) = rows.into_iter().partition(|c| c.kind == CallChoice::Delete);
    for call in &kept {
        apply_now(app, call);
    }
    show_group(app, deletes);
    emit_pending(app);
    refresh_after_call(app);
    navigate(app, "library", None, false);
}

/// The grouped card's ×: a deliberate dismiss, so every choice in it is applied now.
pub fn group_close(app: &AppHandle) {
    let rows = surfaces(&app.state::<crate::AppState>()).take_group(Instant::now());
    for call in &rows {
        apply_now(app, call);
    }
    emit_pending(app);
    refresh_after_call(app);
}

/// The card's Delete (kept for older windows): the same as `card_answer` with Delete.
pub fn discard_from_chip(app: &AppHandle, id: &str) -> AppResult<()> {
    card_answer(app, id, CallChoice::Delete)
}

/// The waiting list's Delete and Delete all: the recordings leave the list now and their files go once "Deleted · Undo"
/// has had its time (5 s, and a little more), never at once. Returns how many are on their way out.
pub fn pending_delete(app: &AppHandle, ids: &[String]) -> AppResult<usize> {
    let state = app.state::<crate::AppState>();
    let at = applied_at(Utc::now(), CallChoice::Delete);
    let mut done = 0;
    let mut last = None;
    {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        let files = DecisionFiles::in_dir(&state.data_dir);
        for id in ids {
            match files.discard_later(id, at) {
                Ok(_) => done += 1,
                Err(e) => last = Some(e),
            }
        }
    }
    if done == 0 && let Some(e) = last {
        return Err(e);
    }
    schedule_discard(app, at);
    emit_pending(app);
    Ok(done)
}

/// Undo on the waiting list's "Deleted · Undo": every recording still on its way out is back in the list.
pub fn pending_delete_undo(app: &AppHandle, ids: &[String]) -> AppResult<usize> {
    let state = app.state::<crate::AppState>();
    let back = {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        let files = DecisionFiles::in_dir(&state.data_dir);
        ids.iter().filter(|id| files.restore_waiting(id).is_ok()).count()
    };
    emit_pending(app);
    if back == 0 && !ids.is_empty() {
        return Err(AppError::msg(UNDO_TOO_LATE));
    }
    Ok(back)
}

/// Undo pressed after the choice was already applied.
pub const UNDO_TOO_LATE: &str = "Too late to undo: it was already done.";
/// Transcribe pressed on "Saved as audio" after it was saved.
pub const TRANSCRIBE_TOO_LATE: &str = "This call is already saved as audio. Transcribe it from the Library.";

/// Deletes every recording discarded from the chip whose Undo time is over, and sets the timer for the next one.
pub fn discard_due(app: &AppHandle) {
    let state = app.state::<crate::AppState>();
    let now = Utc::now();
    let (done, next) = {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        let files = DecisionFiles::in_dir(&state.data_dir);
        // One by one: a recording that could not go stays for the next try, and never stops the others.
        let (done, failed) = files.discard_due(now);
        for (id, e) in &failed {
            eprintln!("[echoledger] discarding {id} after the Undo time: {e} (tried again later)");
        }
        for decision in &done {
            if let (Some(owner), Some(session)) = (held_owner(&state, decision.owner.as_ref()), decision.server_session_id())
                && let Err(e) = crate::owner::hold_discard(&state.data_dir, owner, session)
            {
                eprintln!("[echoledger] holding a discarded recording's server session: {e}");
            }
        }
        (done, files.load().next_discard(now))
    };
    if let Some(at) = next {
        schedule_discard(app, at);
    }
    if !done.is_empty() {
        for decision in &done {
            crate::screens::forget(app, &decision.id);
        }
        state.upload_notify.notify_one(); // the worker deletes a queued server session
        emit_pending(app);
        refresh_after_call(app);
    }
}

/// Wakes up when a discarded recording's Undo time is over and deletes what is due then.
fn schedule_discard(app: &AppHandle, at: chrono::DateTime<Utc>) {
    let wait = (at - Utc::now()).to_std().unwrap_or_default() + Duration::from_millis(200);
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        tokio::time::sleep(wait).await;
        discard_due(&app);
    });
}

pub fn discard_decision(app: &AppHandle, id: &str) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        let decision = DecisionFiles::in_dir(&state.data_dir).discard(id)?;
        if let (Some(owner), Some(session)) = (held_owner(&state, decision.owner.as_ref()), decision.server_session_id()) {
            crate::owner::hold_discard(&state.data_dir, owner, session)?;
        }
    }
    crate::screens::forget(app, id);
    state.upload_notify.notify_one(); // the worker deletes a queued server session
    after_decision(app, id);
    Ok(())
}

/// The account a recording waits for, when it was made while another account was signed in here (v1.5): a deletion of
/// its server session waits for that account too.
fn held_owner<'a>(state: &crate::AppState, owner: Option<&'a crate::owner::Owner>) -> Option<&'a crate::owner::Owner> {
    owner.filter(|o| !crate::owner::may_upload(Some(o), state.owner().as_ref()))
}

fn after_decision(app: &AppHandle, id: &str) {
    let held = surfaces(&app.state::<crate::AppState>()).clear_card(id).unwrap_or_default();
    after_card(app, held, None);
    emit_pending(app);
    refresh_after_call(app);
    emit_status(app);
}

pub fn pending_items(app: &AppHandle) -> Vec<pending::PendingItem> {
    let state = app.state::<crate::AppState>();
    let reader = crate::notifications::signed_in(&state);
    let waiting = DecisionFiles::in_dir(&state.data_dir).load().read_by(reader.as_ref());
    let mut items = waiting.ui_items_with_screens(&crate::screens::store::ScreenStore::in_dir(&state.data_dir));
    items.sort_by(|a, b| b.ended_at.cmp(&a.ended_at));
    items
}

pub fn emit_pending(app: &AppHandle) {
    let _ = app.emit("pending:changed", pending_items(app));
    emit_status(app);
}

/// What the after-call window shows now: the card while its call counts, else the one confirmation or the grouped card.
pub fn after_call_state(app: &AppHandle) -> AfterCallState {
    let state = app.state::<crate::AppState>();
    let (card, hint, held, done, group, refused) = {
        let surfaces = surfaces(&state);
        let now = Instant::now();
        (surfaces.card().map(str::to_string), surfaces.hint(), surfaces.held().to_vec(), surfaces.done(now).cloned(), surfaces.group_calls(now).map(|(calls, left)| (calls.to_vec(), left)), surfaces.refused(now).cloned())
    };
    let screens = crate::screens::store::ScreenStore::in_dir(&state.data_dir);
    // Somebody else's call says nothing of itself here, also one that began before this sign-in and ends in it.
    let reader = crate::notifications::signed_in(&state);
    let waiting = DecisionFiles::in_dir(&state.data_dir).load().read_by(reader.as_ref());
    let uploads = UploadQueue::load(&paths::uploads(&state.data_dir));
    let read = |call: CallDone| call.read_by(&waiting, &uploads, reader.as_ref());
    let (held, done): (Vec<CallDone>, Option<CallDone>) = (held.into_iter().map(read).collect(), done.map(read));
    let group = group.map(|(calls, left)| (calls.into_iter().map(read).collect::<Vec<_>>(), left));
    let ask = card.and_then(|id| waiting.find(&id).filter(|d| d.counting() && d.chosen().is_none()).map(|d| d.item_with_screens(&screens)));
    let group = group.map(|(calls, left)| CallGroup { count: calls.len(), until: (Utc::now() + chrono::Duration::from_std(left).unwrap_or_default()).to_rfc3339(), calls });
    let held = if ask.is_some() { held } else { Vec::new() };
    AfterCallState { hint: hint && ask.is_some(), ask, held, done, group, compact: false, refused }
}

/// A detected call in `source_app` was not recorded for full storage (the safety net off): the after-call card says
/// "Not recorded · storage full" with Free up space and Not now, when nothing else is on it, and goes after its time.
pub fn show_refused(app: &AppHandle, source_app: &str) {
    let state = app.state::<crate::AppState>();
    let refused = crate::after_call::CallRefused::storage_full(source_app, Utc::now());
    if !surfaces(&state).refuse(refused, Instant::now()) {
        return;
    }
    refresh_after_call(app);
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        tokio::time::sleep(Duration::from_secs(crate::after_call::REFUSED_SECONDS) + Duration::from_millis(200)).await;
        refresh_after_call(&app);
    });
}

/// The card of a call not recorded is answered: Free up space (the main window, on the sheet) or Not now.
pub fn answer_refused(app: &AppHandle, free_up: bool) {
    let cleared = surfaces(&app.state::<crate::AppState>()).clear_refused();
    if cleared {
        refresh_after_call(app);
    }
    if free_up {
        open_free_up(app);
    }
}

/// Puts the after-call window in line with `after_call_state` (built when something is to be shown, let go when not).
pub fn refresh_after_call(app: &AppHandle) {
    // An offer of a rule whose confirmation was replaced or grouped before its time leaves, unspent (2.0.0-x).
    follow_rule_offer(&app.state::<crate::AppState>());
    // The after-call window as before, the small card, or a notification in its place (`after_call_card`).
    crate::after_call_card::show(app, after_call_state(app));
}

/// Undo on the Saved toast: as if the recording had been discarded. Still on this computer (queued or uploading), its
/// files are deleted and nothing more is sent; already uploaded, it is deleted on the server like any delete, so it
/// stays in Trash for the server's Trash hours. An upload that ends after this is deleted by the worker.
pub async fn undo_saved(app: &AppHandle, id: &str) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    let uploaded = {
        let mut surfaces = surfaces(&state);
        let session = surfaces.uploaded_session(id, Instant::now());
        surfaces.undo(id);
        session
    };
    refresh_after_call(app);
    crate::screens::forget(app, id);
    if discard_upload(app, id).is_ok() {
        return Ok(());
    }
    if let Some((session, sign_in)) = uploaded {
        // With the token of the sign-in it was uploaded in, while that one is still here.
        let here = state.api_signed_in().ok().filter(|(_, now)| now.number == sign_in.number).map(|(api, _)| api);
        let deleted = match here {
            Some(api) => match api.delete_session(&session).await {
                Ok(()) => true,
                Err(e) => e.status() == Some(404),
            },
            None => false,
        };
        // Offline or refused for now: the worker deletes it once it can. Another sign-in here since: it waits for the
        // account it was uploaded as, never sent with this token (`discard_reached`).
        if !deleted {
            discard_reached(app, session, &sign_in)?;
        }
        let _ = crate::commands::refresh_library_inner(app).await;
    }
    Ok(())
}

/// Keeps every recording whose chip time is over ("Ask me"), also one whose time ran out while the app was closed,
/// and sets the timer for the next chip still counting. That chip may have no timer of its own: a restart sets one
/// timer for all of them, and a timer that wakes early (the clock was set back) keeps nothing. Without this its
/// recording would count for ever, hidden from the Library and every count until the next start.
pub fn keep_due(app: &AppHandle) {
    let state = app.state::<crate::AppState>();
    let now = Utc::now();
    time_out_card(app, now);
    let (done, next) = {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        let files = DecisionFiles::in_dir(&state.data_dir);
        let done = files.keep_due(now);
        (done, files.load().next_wake(now))
    };
    if let Some(at) = next {
        schedule_keep(app, at);
    }
    match done {
        Ok(done) if !done.is_empty() => {
            let held: Vec<CallDone> = {
                let mut surfaces = surfaces(&state);
                done.iter().filter_map(|id| surfaces.clear_card(id)).flatten().collect()
            };
            after_card(app, held, None);
            state.upload_notify.notify_one();
            emit_pending(app);
            emit_uploads(app);
            refresh_after_call(app);
        }
        Ok(_) => {}
        Err(e) => eprintln!("[echoledger] keeping after the chip: {e}"),
    }
}

/// The card on screen whose 8 s are over with no choice: "Saved as audio · Transcribe · Undo" for 8 s, saved as audio
/// only once that is over. (A card whose time ran out while the app was closed is saved at the next start, quietly.)
fn time_out_card(app: &AppHandle, now: chrono::DateTime<Utc>) {
    let state = app.state::<crate::AppState>();
    let Some(id) = surfaces(&state).card().map(str::to_string) else { return };
    let at = applied_at(now, CallChoice::Audio);
    let decision = {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        let files = DecisionFiles::in_dir(&state.data_dir);
        match files.time_out_card(&id, now, at) {
            Ok(true) => files.load().find(&id).cloned(),
            Ok(false) => None,
            Err(e) => {
                eprintln!("[echoledger] saving the card's call as audio: {e}");
                None
            }
        }
    };
    let Some(decision) = decision else { return };
    let held = surfaces(&state).clear_card(&id).unwrap_or_default();
    schedule_keep(app, at);
    after_card(app, held, Some(CallDone::of(&decision, CallChoice::Audio, now)));
    emit_pending(app);
    refresh_after_call(app);
}

/// Wakes up when a chip's time is over and keeps what is due then.
fn schedule_keep(app: &AppHandle, at: chrono::DateTime<Utc>) {
    let wait = (at - Utc::now()).to_std().unwrap_or_default() + Duration::from_millis(200);
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        tokio::time::sleep(wait).await;
        keep_due(&app);
    });
}

/// At start: a recording whose chip time ran out while the app was closed is kept as its chip promised (audio only, or
/// kept and transcribed for a chip shown before v1.8), one whose chip still counts (a restart within 8 s) gets its
/// timer, and a pending Transcribe or Save audio only is applied when due (`keep_due`). A Delete chosen before the quit
/// and not applied is never applied out of sight: it goes back to the Library's waiting list
/// (`restore_unapplied_deletes`). Recordings that wait for the person stay as they are, whatever the setting. Skipped
/// calls past their 24 hours are deleted; the others get their timers.
pub fn restore_pending(app: &AppHandle) {
    keep_due(app);
    let state = app.state::<crate::AppState>();
    let back = {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        DecisionFiles::in_dir(&state.data_dir).restore_unapplied_deletes()
    };
    match back {
        Ok(ids) if !ids.is_empty() => eprintln!("[echoledger] {} deletion(s) not applied before the quit wait in the Library again", ids.len()),
        Ok(_) => {}
        Err(e) => eprintln!("[echoledger] putting unapplied deletions back in the waiting list: {e}"),
    }
    purge_skipped(app);
    for call in SkippedFiles::in_dir(&state.data_dir).load().items {
        schedule_purge(app, call.expires_at());
    }
    emit_pending(app);
}

/// Recordings recovered at start (since v1.3) wait in the Library. One stopped in the middle of the recording follows
/// "After a call" (`cut_short`): under "Always transcribe" or "Always save audio" it is kept at once, that way. One that
/// was already finished waits whatever the setting, as it may have been discarded, undone or uploaded before
/// (`recovery::Recovery`).
pub fn after_recovery(app: &AppHandle, cut_short: &[String]) {
    let state = app.state::<crate::AppState>();
    // The account's default while the call_rules flag is on (a Don't record waits in the Library, as Ask me).
    let policy = crate::call_rules::Policy::of(&state);
    let keeps = match policy.after(&state.settings(), None, "", true) {
        crate::call_rules::CallAfter::Choose(setting) => setting.keeps_at_once(),
        crate::call_rules::CallAfter::DontRecord => None,
    };
    if let Some(transcribe) = keeps {
        for id in crate::recovery::recovered_to_keep(cut_short, policy.follows_account(), |id| crate::recovery::started_by_hand(&paths::recordings(&state.data_dir).join(id))) {
            if let Err(e) = keep_decision_as(app, id, transcribe) {
                eprintln!("[echoledger] keeping the recovered recording {id}: {e}");
            }
        }
    }
    emit_pending(app);
}

/// Tray "Review recordings (N)": the Library with the waiting list open at the newest waiting recording.
pub fn review_waiting(app: &AppHandle) {
    let first = pending_items(app).into_iter().find(|i| i.deadline_at.is_none()).map(|i| i.id);
    navigate(app, "library", first, false);
}

pub fn pending_rename(app: &AppHandle, id: &str, title: &str) -> AppResult<pending::PendingItem> {
    let state = app.state::<crate::AppState>();
    let updated = {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        let files = DecisionFiles::in_dir(&state.data_dir);
        files.may_change(id, crate::notifications::signed_in(&state).as_ref())?;
        files.rename(id, title)?
    };
    emit_pending(app);
    refresh_after_call(app);
    Ok(updated.item_with_screens(&crate::screens::store::ScreenStore::in_dir(&state.data_dir)))
}

/// A recording starts in the sign-in here: bound to it under the queue lock a sign-in or sign-out moves the sign-in on
/// under (a hand-over that came first bound it already, and that stays), and its account and this sign-in's id are
/// written beside its audio (`owner.json`) for a start after a crash. Whose it is is told from it as its decision is
/// stored ([`recording_owner_locked`]).
fn bind_recording(state: &crate::AppState, client_ref: &str) {
    let dir = paths::recordings(&state.data_dir).join(client_ref);
    let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
    let sign_in = state.signed_in_locked();
    let kept = crate::owner::RecordingOwner { owner: sign_in.owner.clone(), sign_in: state.sign_in_id() };
    if state.recording_sign_ins.bind(client_ref, sign_in)
        && let Err(e) = kept.save(&dir)
    {
        eprintln!("[echoledger] whose a recording is stays known for this run only: {e}");
    }
}

/// Whose a recording is as its decision is stored (`owner::recording_owner`), `started` the sign-in it started in; the
/// caller holds the queue lock and stores it in the same step.
fn recording_owner_locked(state: &crate::AppState, started: Option<&crate::owner::SignIn>) -> Option<crate::owner::Owner> {
    let ended_as = started.and_then(|s| state.ended_as(s.number));
    crate::owner::recording_owner(started, &state.signed_in_locked(), ended_as.as_ref())
}

/// Who the server sessions of a recording that started in sign-in `started` are deleted for, read under the queue lock
/// the caller holds (`owner::delete_for`): with the token here only while it is the recording's account's.
pub(crate) fn delete_for_locked(state: &crate::AppState, started: Option<&crate::owner::SignIn>) -> crate::owner::DeleteFor {
    let ended_as = started.and_then(|s| state.ended_as(s.number));
    crate::owner::delete_for(started, &state.signed_in_locked(), ended_as.as_ref(), state.owner().as_ref())
}

/// Queues the server `sessions` of a recording that started in sign-in `started` to be deleted (a silent, skipped or
/// discarded one) for its account: with the token here while it is that account's, else held for it until it signs in
/// again (`owner::queue_deletes`), never sent with another account's token.
fn delete_sessions(state: &crate::AppState, started: Option<&crate::owner::SignIn>, sessions: &[String]) -> AppResult<()> {
    if sessions.is_empty() {
        return Ok(());
    }
    {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        crate::owner::queue_deletes(&state.data_dir, &delete_for_locked(state, started), sessions, false)?;
    }
    state.upload_notify.notify_one(); // the worker deletes a queued server session
    Ok(())
}

/// Lets go of a recording's sign-in on every way out of deciding it: its decision is stored, or it went.
struct LetGo<'a>(&'a crate::owner::RecordingSignIns, &'a str);

impl Drop for LetGo<'_> {
    fn drop(&mut self) {
        self.0.forget(self.1);
    }
}

/// Whether a Live Assist session from a prep saved this recording (cleared with it).
fn take_assist_saved(state: &crate::AppState, client_ref: &str) -> bool {
    state.assist_auto_saved.take(client_ref).is_some()
}

/// Who a finished recording was with (cleared with it).
fn take_caller(state: &crate::AppState, client_ref: &str) -> Option<crate::net::models::CallerDto> {
    state.recording_caller.take(client_ref)
}

/// Caller names (since v1.2): the running recording is with [name] (from the meeting app's window title). The first
/// name seen during a recording is kept; later window titles (another chat opened mid-call) do not replace it.
pub fn set_recording_caller(app: &AppHandle, name: String) {
    let state = app.state::<crate::AppState>();
    if let Some(info) = state.capture.info() {
        let mut first = false;
        state.recording_caller.change(&info.client_ref, |caller| {
            first = caller.is_none();
            caller.get_or_insert_with(|| crate::net::models::CallerDto { name: Some(name.clone()), number: None, source: Some("window_title".into()) });
        });
        if !first {
            return;
        }
        // A "Don't record" for this contact (contract 2.0.0-w, decisions 25 and 29): known only now, so the recording
        // stops at once and what was written goes; only a call recorded by itself (decision 28), and never one with a
        // choice made on the pill (the person's own, as at the end of a call).
        let apply = rules_apply(&state, &info.client_ref, state.auto_started.load(Ordering::SeqCst));
        let chosen = call_choice_of(&state, &info.client_ref).is_some();
        if crate::call_rules::Policy::of(&state).stops_for_caller(&name, apply, chosen) {
            let app = app.clone();
            tauri::async_runtime::spawn(async move { stop_for_contact_rule(&app, info.client_ref).await });
        }
    }
}

/// Whether the call rules apply to the recording `client_ref`: recorded by itself, and not from the "Record?" chip.
fn rules_apply(state: &crate::AppState, client_ref: &str, auto: bool) -> bool {
    crate::call_rules::rules_apply(auto, state.chip_recording.has(client_ref))
}

/// A contact's "Don't record" met during the call (decisions 25 and 29), or "Someone said no" pressed in the call window
/// (`said_yes::gate`, which says so itself instead of the notice). Crash-safe, in this order: the folder is
/// marked as leaving and its server session queued to be deleted and erased from the Trash; then Live Assist, Live
/// Translate and captions end; the recording stops; its folder goes. Nothing is uploaded and nothing asks. One neutral
/// notice says it was stopped and deleted: never "not recorded", as it was, for a moment.
pub(crate) async fn stop_for_contact_rule(app: &AppHandle, client_ref: String) {
    let state = app.state::<crate::AppState>();
    let runs = state.capture.info().is_some_and(|i| i.client_ref == client_ref);
    // A no at the very end of a call: its files are being finished, and `decide_finished` throws them away. What cannot wait for
    // it is done here: the mark, so a crash keeps nothing, and what still sends of the call.
    if !runs && !crate::said_yes::gate::goes(&client_ref) {
        return;
    }
    let dir = paths::recordings(&state.data_dir).join(&client_ref);
    let open = state.session_link.lock().unwrap_or_else(|p| p.into_inner()).session_of(&client_ref);
    // Its sessions are deleted for the account it started in (another account signed in since: held for it).
    let started = state.recording_sign_ins.of(&client_ref);
    if let Err(e) = crate::call_rules::mark_dropped(&state.data_dir, &dir, open.as_slice(), &state.queue_lock, || delete_for_locked(&state, started.as_ref())) {
        eprintln!("[echoledger] marking a recording a call rule stops: {e}");
    }
    // Live Assist first, at once: its session taken, so it sends nothing more of the call while captions finish (never
    // its unsent turns); only its end goes to the server, in the background. Then Live Translate, captions and the
    // capture stop.
    crate::assist::live::end_without_last_turns(app, Some(client_ref.as_str()));
    crate::translate::stop(app);
    if !runs {
        return;
    }
    let session = match end_capture(app).await {
        Ok(Some((_, session, _))) => session,
        Ok(None) => None,
        // Stopped or not, what was written goes: the marker and the queue are there already.
        Err(e) => {
            eprintln!("[echoledger] stopping a recording for a call rule: {e}");
            None
        }
    };
    // Every session it has on the server, also one that opened before a stop that failed.
    let mut sessions = state.session_link.lock().unwrap_or_else(|p| p.into_inner()).end_failed_stop(&client_ref);
    sessions.extend(session.filter(|one| !sessions.contains(one)));
    let _ = take_call_choice(&state, &client_ref);
    drop_for_rule(app, &dir, &client_ref, &sessions, started.as_ref());
    forget_captions(app, Some(client_ref.as_str()));
    emit_status(app);
    emit_recording_state(app);
}

/// A recording a contact's rule said not to keep: marked as leaving, its server sessions queued to be deleted and
/// erased from the Trash for the account it started in (`started`; offline they go later, another account's at its next
/// sign-in), then its folder goes; one neutral notice.
fn drop_for_rule(app: &AppHandle, dir: &std::path::Path, client_ref: &str, sessions: &[String], started: Option<&crate::owner::SignIn>) {
    let state = app.state::<crate::AppState>();
    if let Err(e) = crate::call_rules::drop_recording(&state.data_dir, dir, sessions, &state.queue_lock, || delete_for_locked(&state, started)) {
        eprintln!("[echoledger] deleting a recording a call rule stopped: {e}");
    }
    crate::screens::forget(app, client_ref);
    state.upload_notify.notify_one();
    if let Some(text) = crate::said_yes::gate::deleted_notice(client_ref, crate::call_rules::STOPPED_TEXT) {
        crate::refusal::say(app, text, crate::refusal::Asked::Other);
    }
}

/// The chip changes of a finished recording (cleared, so the next recording starts without marks).
fn take_language_marks(state: &crate::AppState, client_ref: &str) -> Vec<crate::net::models::LanguageMarkDto> {
    state.recording_language_marks.take(client_ref).unwrap_or_default()
}

pub fn pending_set_language(app: &AppHandle, id: &str, language: Option<String>) -> AppResult<pending::PendingItem> {
    let state = app.state::<crate::AppState>();
    let language = crate::settings::language_or_none(language.as_deref());
    let updated = {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        let files = DecisionFiles::in_dir(&state.data_dir);
        files.may_change(id, crate::notifications::signed_in(&state).as_ref())?;
        files.set_language(id, language)?
    };
    emit_pending(app);
    refresh_after_call(app);
    Ok(updated.item_with_screens(&crate::screens::store::ScreenStore::in_dir(&state.data_dir)))
}

/// The pill's language chip. With live captions on, the caption stream reconnects in the new language; the
/// recording itself never stops (captions are a side stream of the capture).
pub async fn set_recording_language(app: &AppHandle, language: Option<String>) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    let Some(info) = state.capture.info() else {
        return Err(AppError::msg("No recording is running."));
    };
    let speaks = crate::settings::language_or_none(language.as_deref());
    speaks_from(&state, &info.client_ref, speaks.clone(), state.capture.elapsed_ms());
    let reads = crate::madad::languages::reads(&info.client_ref);
    crate::madad::languages::picked_now(&info.client_ref, &crate::madad::languages::Pair { reads, speaks });
    // Before the stream is asked for: the state of the call may show nothing new.
    crate::madad::language_picked();
    // The stream reopens in the new language once the chip has rested (a few clicks through the languages reopen it
    // once), within its start window.
    state.stream.language_changed(app);
    emit_recording_state(app);
    Ok(())
}

/// Our user says that the recording `client_ref` is in `language` from `at_ms` on. That counts more than what was heard.
pub fn speaks_from(state: &crate::AppState, client_ref: &str, language: Option<String>, at_ms: u64) {
    let was_heard = state.heard_language.lock().unwrap_or_else(|p| p.into_inner()).take_if(|(of, _)| of == client_ref).is_some();
    let before = state.recording_language(client_ref);
    if was_heard || before != language {
        change_marks(state, client_ref, |marks| mark_language(marks, client_ref, before, language.clone(), at_ms));
    }
    state.recording_language.set(client_ref, language);
}

/// Changes the marks of the recording `client_ref` in one step.
fn change_marks(state: &crate::AppState, client_ref: &str, change: impl FnOnce(&mut Option<(String, Vec<crate::net::models::LanguageMarkDto>)>)) {
    state.recording_language_marks.change(client_ref, |list| {
        let mut marks = list.take().map(|list| (client_ref.to_string(), list));
        change(&mut marks);
        *list = marks.map(|(_, list)| list);
    });
}

/// They were heard to speak `language` in the recording `client_ref`, since `from_ms`.
pub fn heard_from(state: &crate::AppState, client_ref: &str, language: &str, from_ms: u64) {
    let picked = state.recording_language(client_ref);
    let before = state.heard_language(client_ref);
    change_marks(state, client_ref, |marks| mark_heard(marks, client_ref, picked, before.as_deref(), language, from_ms));
    *state.heard_language.lock().unwrap_or_else(|p| p.into_inner()) = Some((client_ref.to_string(), language.to_string()));
}

/// The mark of a heard language (pure). A mark is an order for the transcript, on both sides of the call. This language is
/// true of one side, and nobody said it: so from there on nothing is ordered, and the server finds what each side speaks.
/// Once is enough, and without an order there is none to take back.
fn mark_heard(marks: &mut Option<(String, Vec<crate::net::models::LanguageMarkDto>)>, client_ref: &str, picked: Option<String>, before: Option<&str>, language: &str, from_ms: u64) {
    let Some(order) = picked.as_deref() else { return };
    if order != language && before.is_none_or(|before| before == order) {
        mark_language(marks, client_ref, picked, None, from_ms);
    }
}

/// A timestamped mark (pure): the server cuts the audio here and transcribes each piece in its language. The first change
/// also records the language the recording started with.
fn mark_language(marks: &mut Option<(String, Vec<crate::net::models::LanguageMarkDto>)>, client_ref: &str, before: Option<String>, language: Option<String>, at_ms: u64) {
    let list = match marks.as_mut() {
        Some((of, list)) if of == client_ref => list,
        _ => {
            *marks = Some((client_ref.to_string(), vec![crate::net::models::LanguageMarkDto { at_ms: 0, language: before }]));
            &mut marks.as_mut().expect("just set").1
        }
    };
    list.retain(|m| m.at_ms < at_ms || m.at_ms == 0);
    list.push(crate::net::models::LanguageMarkDto { at_ms, language });
}

pub async fn pending_assign_client(app: &AppHandle, id: &str, client_id: Option<String>) -> AppResult<pending::PendingItem> {
    let state = app.state::<crate::AppState>();
    let files = DecisionFiles::in_dir(&state.data_dir);
    files.may_change(id, crate::notifications::signed_in(&state).as_ref())?;
    let client_name = match (&client_id, state.api()) {
        (Some(wanted), Ok(api)) => api.clients().await.ok().and_then(|list| {
            list["data"].as_array()?.iter().find(|c| c["id"].as_str() == Some(wanted.as_str()))?["name"].as_str().map(str::to_string)
        }),
        _ => None,
    };
    let updated = {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        // Somebody else may have signed in while the name was asked for.
        files.may_change(id, crate::notifications::signed_in(&state).as_ref())?;
        files.assign_client(id, client_id, client_name)?
    };
    crate::madad::filing::by_hand(updated.dir());
    emit_pending(app);
    refresh_after_call(app);
    Ok(updated.item_with_screens(&crate::screens::store::ScreenStore::in_dir(&state.data_dir)))
}

/// Shows the main window on a view (tray "Review recordings", the chip's title).
pub fn navigate(app: &AppHandle, view: &str, pending_id: Option<String>, rename: bool) {
    let payload = crate::commands::NavigatePayload { view: view.to_string(), pending_id, rename, recording_id: None, link: None, section: None };
    crate::tray::show_main(app);
    crate::lifecycle::emit(app, crate::lifecycle::MAIN, "main:navigate", payload);
}

/// Opens a Settings page (or a setting on it) in the main window.
pub fn open_settings(app: &AppHandle, section: &str) {
    let payload = crate::commands::NavigatePayload { view: "settings".into(), pending_id: None, rename: false, recording_id: None, link: None, section: Some(section.to_string()) };
    crate::tray::show_main(app);
    crate::lifecycle::emit(app, crate::lifecycle::MAIN, "main:navigate", payload);
}

/// Opens a waiting recording in the main window (the chip's title: with its title field open). Its chip stops
/// counting, so it is never kept while the person is still naming it: it waits for Keep or Discard there.
pub fn pending_open(app: &AppHandle, id: &str, rename: bool) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        DecisionFiles::in_dir(&state.data_dir).stop_countdown(id)?;
    }
    let held = surfaces(&state).clear_card(id).unwrap_or_default();
    after_card(app, held, None);
    emit_pending(app);
    refresh_after_call(app);
    navigate(app, "library", Some(id.to_string()), rename);
    Ok(())
}

/// Pause: the capture stops (the OS microphone indicator turns off) and caption sockets close, so nothing is
/// captured, streamed or billed while paused (A3.3, A5.3).
pub async fn pause_recording(app: &AppHandle) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    if !matches!(press(&state, Press::Pause, None), Pressed::Runs(_)) {
        return Err(AppError::msg("Nothing is recording."));
    }
    if state.capture.is_paused() {
        return state.capture.pause(); // a resume that still opens the devices ends with it
    }
    let captions = state.stream.captions_on();
    if captions {
        stop_captions(app);
    }
    state.capture.pause()?;
    state.captions_on_resume.store(captions, Ordering::SeqCst);
    emit_status(app);
    emit_recording_state(app);
    Ok(())
}

pub async fn resume_recording(app: &AppHandle) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    press(&state, Press::Resume, None);
    if !state.capture.is_paused() {
        return Err(AppError::msg("Nothing is paused."));
    }
    state.capture.resume()?;
    // Fresh devices: a channel that was lost before the pause is told about again only if it still is.
    *state.device_status.lock().unwrap_or_else(|p| p.into_inner()) = Default::default();
    if let Some(info) = state.capture.info() {
        crate::start_log::note(&state.data_dir, &crate::start_log::resume_line(crate::start_log::current(), &info.client_ref));
    }
    if state.captions_on_resume.swap(false, Ordering::SeqCst)
        && let Err(e) = start_captions(app).await
    {
        let _ = app.emit("app:error", e.to_string());
    }
    emit_status(app);
    emit_recording_state(app);
    Ok(())
}

pub async fn toggle_pause(app: &AppHandle) -> AppResult<()> {
    if app.state::<crate::AppState>().capture.is_paused() { resume_recording(app).await } else { pause_recording(app).await }
}

/// Hide / show the recording pill; the recording continues and the tray shows its state.
pub fn set_pill_hidden(app: &AppHandle, hidden: bool) {
    let state = app.state::<crate::AppState>();
    state.pill_hidden.store(hidden, Ordering::SeqCst);
    let visible = !hidden && state.capture.is_recording();
    crate::overlay::set_pill_visible(app, visible);
    emit_status(app);
    emit_recording_state(app);
}

pub fn emit_recording_state(app: &AppHandle) {
    // A voice note being saved for a call: the pill hears of the call when it starts, never "nothing records" between.
    if app.state::<crate::AppState>().recording_switch.load(Ordering::SeqCst) {
        return;
    }
    let now = crate::commands::recording_state_now(app);
    if !now.active {
        app.state::<crate::AppState>().session_link.lock().unwrap_or_else(|p| p.into_inner()).controls_gone();
    }
    let _ = app.emit("recording:state", now);
}

/// One task sends `recording:state` every second while a recording runs and stops when it ends.
fn start_ticker(app: &AppHandle) {
    let state = app.state::<crate::AppState>();
    if state.ticker_running.swap(true, Ordering::SeqCst) {
        return;
    }
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        let mut shown_note = None;
        let mut ticks = 0_u32;
        let mut quiet = crate::call_guard::QuietCount::default();
        loop {
            tokio::time::sleep(Duration::from_secs(1)).await;
            let state = app.state::<crate::AppState>();
            // A voice note being saved for a call: the call's start goes on from here, in the same pill.
            if state.recording_switch.load(Ordering::SeqCst) {
                continue;
            }
            if !state.capture.is_recording() {
                state.ticker_running.store(false, Ordering::SeqCst);
                // The main window as well: a quit tells it nothing else, and its controls would stand longer than the pill.
                emit_status(&app);
                emit_recording_state(&app);
                break;
            }
            // The watchdog: a recording whose writer stopped by itself is ended and kept, and its pill says so.
            if state.capture.recorder_stopped() {
                end_after_problem(&app).await;
                continue;
            }
            ticks = ticks.wrapping_add(1);
            // The menu bar icon's time and its menu's status line (FIX-11).
            crate::tray::tick(&app);
            if ticks.is_multiple_of(READ_PERMISSIONS_EVERY) {
                read_recording_permissions(&app);
            }
            take_device_notices(&app);
            check_system_side(&app);
            // A recording that started by itself and has had no sound at all for 2 minutes ends: auto mode never keeps a
            // recording of nothing going (it says "Nothing was recorded" as Stop does). Only where silence still sends
            // packets, and never counting time asleep.
            let watched = state.capture.no_sound_for(Instant::now());
            let mic_lost = state.device_status.lock().unwrap_or_else(|p| p.into_inner()).mic_lost();
            let mic_missing = state.recording_missing.lock().unwrap_or_else(|p| p.into_inner()).iter().any(|m| m.kind == crate::permissions::Kind::Microphone);
            let sends = crate::call_guard::sends_in_silence(cfg!(target_os = "macos"), watched.is_some_and(|(_, streams)| streams.mic), mic_lost, mic_missing);
            let silent = quiet.tick(Instant::now(), watched.map(|(ms, _)| ms), sends);
            if let Some(info) = state.capture.info()
                && crate::call_guard::ends_for_no_sound(rules_apply(&state, &info.client_ref, state.auto_started.load(Ordering::SeqCst)), silent, sends)
            {
                state.capture.note(crate::call_guard::NO_SOUND_STOP_NOTE);
                crate::start_log::note(&state.data_dir, &crate::start_log::stop_line(silent.unwrap_or(0), &info.client_ref));
                if let Err(e) = stop_recording(&app, true).await {
                    eprintln!("[echoledger] stopping a recording with no sound: {e}");
                }
                continue;
            }
            // No audio at all for 5 s (a device that opens and delivers nothing): said on the pill until sound comes in.
            let no_sound_line_now = state.capture.no_sound_for(Instant::now()).and_then(|(ms, streams)| {
                crate::audio::devices::no_sound_line(ms, streams.mic).map(|line| (line, streams.mic && streams.system))
            });
            state.device_status.lock().unwrap_or_else(|p| p.into_inner()).set_no_sound(no_sound_line_now);
            // The microphone alone gives not one packet, and the other side is recorded: said within 10 s. One that is not allowed has
            // its own line.
            let mic_silent = state.capture.mic_silent_for(Instant::now()).filter(|_| !mic_missing);
            state.device_status.lock().unwrap_or_else(|p| p.into_inner()).look_at_mic(mic_silent, Instant::now());
            // The Record page hears of a device note when it comes and when it goes (news lasts a few seconds).
            let note = state.device_status.lock().unwrap_or_else(|p| p.into_inner()).note(Instant::now());
            if note != shown_note {
                shown_note = note;
                emit_status(&app);
            }
            emit_recording_state(&app);
        }
    });
}

/// The running recording's writer stopped by itself (a write failed, or it panicked): nothing more is being kept, while
/// the recording still said it ran. It ends as Stop ends it; what was written is kept (as a restart keeps a recording cut
/// short, "Recovered after a problem"), and the pill says "Recording stopped · saved 0:12" for a few seconds before it
/// closes.
async fn end_after_problem(app: &AppHandle) {
    let state = app.state::<crate::AppState>();
    let Some(info) = state.capture.info() else { return };
    let elapsed_ms = state.capture.elapsed_ms();
    eprintln!("[echoledger] the recording's writer stopped by itself after {elapsed_ms} ms: the recording ends");
    // Before the pill closes, so its last words are what was saved (a pill the person hid stays hidden).
    if !state.pill_hidden.load(Ordering::SeqCst) {
        crate::lifecycle::emit(app, crate::overlay::PILL, "pill:stopped", serde_json::json!({ "elapsedMs": elapsed_ms }));
    }
    let auto = state.auto_started.load(Ordering::SeqCst);
    match end_capture(app).await {
        Ok(Some((finished, session, provider))) => {
            if let Err(e) = decide_finished(app, finished, session, provider, auto, true, None) {
                eprintln!("[echoledger] keeping a recording that stopped by itself: {e}");
            }
        }
        Ok(None) => {}
        Err(e) => {
            eprintln!("[echoledger] finishing a recording that stopped by itself: {e}");
            keep_unfinished(app, &info.client_ref);
        }
    }
    forget_captions(app, Some(info.client_ref.as_str()));
    crate::assist::live::end_with_recording(app, Some(info.client_ref.as_str()));
    emit_status(app);
    emit_recording_state(app);
}

/// A recording whose files could not be finished (its writer failed): a server session opened while it stopped goes,
/// and what was written is kept as a restart keeps a recording cut short ("Recovered after a problem"), waiting in the
/// Library or kept at once as "After a call" says. True when it is kept.
fn keep_unfinished(app: &AppHandle, client_ref: &str) -> bool {
    let state = app.state::<crate::AppState>();
    let dir = paths::recordings(&state.data_dir).join(client_ref);
    // Somebody said no to it: what was written goes, as it does where the files could be finished, and every session it has on
    // the server with it.
    if crate::said_yes::gate::decided(client_ref) {
        let sessions = state.session_link.lock().unwrap_or_else(|p| p.into_inner()).end_failed_stop(client_ref);
        drop_for_rule(app, &dir, client_ref, &sessions, state.recording_sign_ins.of(client_ref).as_ref());
        state.recording_sign_ins.forget(client_ref);
        return false;
    }
    if wanted_gone(&state, client_ref) {
        if let Err(e) = discard_unfinished(app, client_ref) {
            eprintln!("[echoledger] discarding a recording that could not be finished: {e}");
        }
        return false;
    }
    let late = state.session_link.lock().unwrap_or_else(|p| p.into_inner()).end_stop(client_ref);
    let _ = delete_sessions(&state, state.recording_sign_ins.of(client_ref).as_ref(), late.as_slice());
    // Put back for its own account (its owner.json, under the queue lock); its sign-in is let go of then.
    let kept = crate::recovery::recover_now(&state.data_dir, &dir, Utc::now(), &state.queue_lock);
    state.recording_sign_ins.forget(client_ref);
    if kept {
        after_recovery(app, &[client_ref.to_string()]);
    }
    kept
}

/// Closes the pill when nothing records (at start, and when the pill's own watchdog asks): no pill is ever left
/// without a recording. True when it closed one.
pub fn close_orphan_pill(app: &AppHandle) -> bool {
    let state = app.state::<crate::AppState>();
    let up = app.get_webview_window(crate::overlay::PILL).is_some() || crate::lifecycle::in_use(app, crate::overlay::PILL);
    let recording = state.capture.is_recording() || state.recording_switch.load(Ordering::SeqCst);
    if !crate::overlay::pill_life::orphaned(recording, up) {
        return false;
    }
    eprintln!("[echoledger] closing the recording controls: nothing is recording");
    crate::overlay::set_pill_visible(app, false);
    true
}

/// Seconds between looks at what a running recording may use.
const READ_PERMISSIONS_EVERY: u32 = 3;

/// What the running recording is missing, read again (Phase 1B): the prompt that settles "not asked yet" comes after the
/// start, and a permission can be turned off during a recording. The pill and the captions hear it with the next
/// `recording:state`, and the Record page reads the permissions when that changes. Asked beside the ticker, so it never
/// waits for the system.
fn read_recording_permissions(app: &AppHandle) {
    let app = app.clone();
    tauri::async_runtime::spawn_blocking(move || {
        if let Some(kinds) = look_at_missing(&app.state::<crate::AppState>()) {
            eprintln!("[echoledger] capture: what this recording may use changed; {kinds} kind(s) missing now");
        }
    });
}

/// Brings up to date what the running recording is missing, also when the system does not say in time what it allows. How many
/// kinds, when that changed.
fn look_at_missing(state: &crate::AppState) -> Option<usize> {
    let info = state.capture.info()?;
    let said = state.permissions_in_time();
    // The same recording: a very short one may have ended while the system was asked.
    state.capture.info().filter(|now| now.client_ref == info.client_ref)?;
    let warning = state.system_watch.lock().unwrap_or_else(|p| p.into_inner()).warning();
    let mut missing = state.recording_missing.lock().unwrap_or_else(|p| p.into_inner());
    let next = crate::permissions::missing_in(info.mode, said.as_ref(), &missing, warning);
    let kinds = (*missing != next).then_some(next.len());
    *missing = next;
    kinds
}

/// Whether the running call recording records the other side (a Mac: macOS lets a copy of EchoLedger it no longer
/// allows open a tap that delivers nothing, while its privacy call still says yes). Looked at every second: within
/// about 3 s of the start a system side that failed, delivered nothing, or only digital silence while the microphone
/// hears sound is said on the pill and in the main window, in the recording's notes, the log and Copy diagnostics. The
/// microphone records on. Windows' loopback delivers nothing while nothing plays, so it is not looked at there.
fn check_system_side(app: &AppHandle) {
    if !cfg!(target_os = "macos") {
        return;
    }
    let state = app.state::<crate::AppState>();
    let Some(mut side) = state.capture.system_side() else { return };
    // Only silence so far: whether the call plays sound (read by the detection loop) tells a quiet call from a
    // computer whose sound isn't heard.
    if crate::audio::health::wants_playing(&side) {
        side.playing = state.system_playing.load(Ordering::SeqCst);
    }
    let verdict = state.system_watch.lock().unwrap_or_else(|p| p.into_inner()).look(&side);
    if verdict == crate::audio::health::SystemVerdict::Same {
        return;
    }
    // What a change does reads the system and writes a file: beside the ticker, so it never waits for them.
    let app = app.clone();
    tauri::async_runtime::spawn_blocking(move || system_side_changed(&app, verdict));
}

/// What a change of the system-side check does: says it in the log and the recording's notes, keeps what was found for
/// Setup and the Mac check, and puts the warning on the pill and in the main window, or takes it away once the other
/// side is heard.
fn system_side_changed(app: &AppHandle, verdict: crate::audio::health::SystemVerdict) {
    use crate::audio::health::SystemVerdict;
    let state = app.state::<crate::AppState>();
    // A later look may have changed it meanwhile (the other side heard a moment after it went missing): an old verdict
    // never shows the warning again, or clears it. The watch stays held while what was found is kept, so two such
    // jobs keep it in the order of their looks.
    let watch = state.system_watch.lock().unwrap_or_else(|p| p.into_inner());
    if !watch.still(&verdict) {
        return;
    }
    match verdict {
        SystemVerdict::Same => return,
        SystemVerdict::Missing(problem) => {
            let reason = problem.reason();
            eprintln!("[echoledger] capture: the other side isn't being recorded: {reason}; the microphone records on");
            state.capture.note(&problem.note());
            // Setup, the Mac check and the next recording say System Audio Recording is missing; not for silence, which
            // only says the computer's sound was not heard.
            if problem.names_permission() {
                state.system_audio_checked(Some(Err(reason)));
            }
        }
        SystemVerdict::Recording => {
            // Silence said as a guess turned out wrong: the notes no longer say it.
            state.capture.unnote(crate::audio::health::NO_SOUND_NOTE);
            if state.permission_memory_now().system_audio_failing.is_some() {
                eprintln!("[echoledger] capture: the other side is being recorded again");
            }
            state.system_audio_checked(Some(Ok(())));
        }
    }
    drop(watch);
    look_at_missing(&state);
    emit_status(app);
}

/// "Try again" on the warning: opens the system side once more (System Audio Recording allowed meanwhile). False when
/// only quitting and reopening EchoLedger would. The warning stays until the other side is heard; when the check after
/// the try still finds it missing, it says to quit and reopen.
pub fn retry_system_audio(app: &AppHandle) -> bool {
    let state = app.state::<crate::AppState>();
    if !state.capture.retry_system() {
        return false;
    }
    state.system_watch.lock().unwrap_or_else(|p| p.into_inner()).retry();
    eprintln!("[echoledger] capture: trying the system side again");
    true
}

/// What the capture says about its devices (a headset came or went, Phase 1B) goes to the pill and the Record page; a
/// new microphone is looked at again for Bluetooth.
fn take_device_notices(app: &AppHandle) {
    use crate::audio::devices::DeviceNotice;
    let state = app.state::<crate::AppState>();
    let notices = state.capture.take_device_notices();
    if notices.is_empty() {
        return;
    }
    let now = Instant::now();
    {
        let mut status = state.device_status.lock().unwrap_or_else(|p| p.into_inner());
        for notice in &notices {
            status.apply(notice, now);
        }
    }
    let new_mic = notices.iter().any(|n| matches!(n, DeviceNotice::Moved { channel: crate::audio::types::Channel::Mic, .. } | DeviceNotice::Back { channel: crate::audio::types::Channel::Mic, .. }));
    if new_mic && let Some(info) = state.capture.info() {
        check_bluetooth_mic(app, &info);
    }
}

/// Appends an item to `uploads.json` and wakes the upload worker. An import of a file that is already queued (same
/// SHA-256, checked with the lock held) is not added: false.
pub fn queue_upload(app: &AppHandle, item: PendingUpload) -> AppResult<bool> {
    let state = app.state::<crate::AppState>();
    let path = paths::uploads(&state.data_dir);
    {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        let mut queue = UploadQueue::load(&path);
        if item.sha256.as_deref().is_some_and(|sha| queue.holds_file(sha)) {
            return Ok(false);
        }
        queue.items.push(item);
        queue.save(&path)?;
    }
    state.upload_notify.notify_one();
    emit_uploads(app);
    Ok(true)
}

/// Appends a streaming usage report to `usage.json` (sent by the worker once the server speaks v1.1) and drops its
/// run's checkpoint in the same step (API 2.0.0-bx). Called when a captions, dictation, practice or Live Translate run
/// ends, and for a grant no stream used. `sign_in` is the sign-in its token was asked for in, with its account: with
/// another account signed in now, the report waits for it (`held.json`) instead of going under this one, and one whose
/// account was not known waits too once someone else signed in (`owner::whose`).
pub fn queue_usage_report(app: &AppHandle, report: UsageReport, sign_in: &crate::owner::SignIn) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    {
        // The account signed in now is read under the queue lock, as a sign-in changes it under it.
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        let now = state.signed_in_locked();
        let (owner, switched) = crate::owner::whose(sign_in, &now, state.ended_as(sign_in.number).as_ref());
        crate::net::uploader::finish_report(&state.data_dir, report, owner.as_ref(), now.owner.as_ref(), switched)?;
    }
    state.upload_notify.notify_one();
    Ok(())
}

/// Keeps a streaming run's report as it would be sent now in `streaming.json` (API 2.0.0-bx), replacing its checkpoint
/// before, so a crash costs what the run streamed up to here ([`recover_usage_checkpoints`]); `sign_in` as above.
pub fn keep_usage_checkpoint(app: &AppHandle, report: UsageReport, sign_in: &crate::owner::SignIn) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
    let (owner, switched) = crate::owner::whose(sign_in, &state.signed_in_locked(), state.ended_as(sign_in.number).as_ref());
    crate::net::uploader::keep_checkpoint(&state.data_dir, report, owner.as_ref(), switched, crate::net::uploader::StreamingCheckpoints::this_start())
}

/// Where a streaming run's usage goes (API 2.0.0-bx): a checkpoint about every 30 s while it streams, then its report,
/// each with the account its token was asked for as. A file that cannot be written is said in the log; the run goes on.
pub fn usage_sink(app: &AppHandle) -> crate::net::uploader::UsageSink {
    use crate::net::uploader::{CHECKPOINT_EVERY, UsageSink, UsageStep};
    let app = app.clone();
    UsageSink::new(CHECKPOINT_EVERY, move |step| {
        let kept = match step {
            UsageStep::Checkpoint(report, sign_in) => keep_usage_checkpoint(&app, report, &sign_in),
            UsageStep::Final(report, sign_in) => queue_usage_report(&app, report, &sign_in),
        };
        if let Err(e) = kept {
            eprintln!("[echoledger] usage report not queued: {e}");
        }
    })
}

/// Every checkpoint a streaming run of an earlier start left (a crash or a forced quit ended it) is queued as that run's
/// report up to its last checkpoint (API 2.0.0-bx), for its own account: held when another one is signed in now
/// (`current`). Run at start, before the usage queue is first drained; the caller holds the queue lock.
fn recover_usage_checkpoints(data_dir: &std::path::Path, current: Option<&crate::owner::Owner>) {
    let start = crate::net::uploader::StreamingCheckpoints::this_start();
    match crate::net::uploader::recover_checkpoints(data_dir, start, current) {
        Ok(0) => {}
        Ok(n) => eprintln!("[echoledger] {n} live session(s) cut short by the last run queued for their usage report"),
        Err(e) => eprintln!("[echoledger] live sessions cut short by the last run not queued: {e}"),
    }
}

/// The end of a call, for every device (contract 2.0.0-z): when a recording that has an open server session (captions
/// or Live Assist opened it) ends and its choice is pending, its end is queued (`ends.json`) before the card shows, so
/// the server counts the call as waiting for its choice only once it is over. Without an open session nothing is sent.
/// A call made while another account was signed in here waits for that account (`held.json`), as its deletions do.
/// Best-effort: a hint for the server, so a file that cannot be written never stops the recording being kept.
fn note_call_end(app: &AppHandle, finished: &FinishedRecording, session: Option<&str>, started: Option<&crate::owner::SignIn>) {
    let Some(end) = crate::after_call::call_end(finished, session) else { return };
    let state = app.state::<crate::AppState>();
    let queued = {
        // Whose the call is, told in the same step as its end is queued (`started`: the sign-in it started in).
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        let owner = recording_owner_locked(&state, started);
        match held_owner(&state, owner.as_ref()) {
            Some(owner) => crate::owner::hold_end(&state.data_dir, owner, end),
            None => push_call_end(&state.data_dir, end),
        }
    };
    if let Err(e) = queued {
        eprintln!("[echoledger] keeping the end of a call to send: {e}");
        return;
    }
    state.upload_notify.notify_one();
}

/// Queues the end of a call (`ends.json`; the caller holds the queue lock); the upload loop sends it before the uploads.
fn push_call_end(data_dir: &std::path::Path, end: CallEnd) -> AppResult<()> {
    let path = paths::ends(data_dir);
    let mut queue = EndQueue::load(&path);
    queue.push(end);
    queue.save(&path)
}

/// Queues a server session for deletion (`discards.json`): a discarded recording whose session was opened.
pub fn queue_discard(app: &AppHandle, session_id: String) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    let path = paths::discards(&state.data_dir);
    {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        let mut queue = DiscardQueue::load(&path);
        queue.push(session_id);
        queue.save(&path)?;
    }
    state.upload_notify.notify_one();
    Ok(())
}

/// The Library's row for the recordings made here before this sign-in whose account was never read (the claim step): the
/// account they can be added to, whether Keep waiting hid the row in this sign-in, the sign-in it was drawn in
/// (`account`, as [`claim_account`] names it) and the recordings it lists (`ids`). Add sends the last two back.
#[derive(Clone, Debug, PartialEq, Eq, serde::Serialize)]
#[serde(rename_all = "camelCase")]
pub struct ClaimState {
    pub add_to: String,
    pub hidden: bool,
    pub account: String,
    pub ids: Vec<String>,
}

/// The claim row's state, read under the queue lock: none unless a known account of the server the settings name is
/// signed in here and something waits that it can take.
pub fn claim_state(state: &crate::AppState) -> Option<ClaimState> {
    let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
    let now = state.signed_in_locked();
    let current = now.owner.filter(|o| now.signed_in && o.is_known())?;
    let settings = state.settings();
    let server = crate::owner::Owner::new(settings.server_url.as_deref()?, None);
    if !crate::owner::claimable(Some(&server), Some(&current)) {
        return None;
    }
    let ids: Vec<String> =
        UploadQueue::load(&paths::uploads(&state.data_dir)).items.iter().filter(|i| crate::owner::claimable(i.owner.as_ref(), Some(&current))).map(|i| i.id()).collect();
    if ids.is_empty() {
        return None;
    }
    let waiting_in = std::fs::read_to_string(paths::claim_waiting(&state.data_dir)).ok();
    let hidden = waiting_in.is_some() && waiting_in == Some(this_sign_in(&settings));
    Some(ClaimState { add_to: current.label(), hidden, account: claim_account(&settings, &current), ids })
}

/// The sign-in a claim row was drawn in: this sign-in's id and its account. Another sign-in, even of the same account,
/// or another account under the same id (the moment between a hand-over and its new id) is another.
fn claim_account(settings: &crate::settings::Settings, current: &crate::owner::Owner) -> String {
    format!("{} {}", this_sign_in(settings), current.label())
}

/// The sign-in Keep waiting is kept for (an install from before sign-in ids: until the next sign-in gives it one).
fn this_sign_in(settings: &crate::settings::Settings) -> String {
    settings.sign_in_id.clone().unwrap_or_default()
}

/// Keep waiting on the claim row: hidden for the rest of this sign-in; what it lists waits as before.
pub fn claim_keep_waiting(state: &crate::AppState) -> AppResult<()> {
    std::fs::write(paths::claim_waiting(&state.data_dir), this_sign_in(&state.settings()))?;
    Ok(())
}

/// Add to <account> on the claim row: under the queue lock, only while the sign-in the row was drawn in (`account`) is
/// the one here, with a known account of the server the settings name, the recordings it listed (`ids`) that still wait
/// for an account never read become that account's (`owner::claim_listed`), and the upload worker sends them with its
/// token. Refused with `owner::CLAIM_REFUSED` otherwise, nothing moved. How many it added.
pub fn claim(state: &crate::AppState, account: &str, ids: &[String]) -> AppResult<usize> {
    let added = {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        let now = state.signed_in_locked();
        let settings = state.settings();
        let current = now.owner.filter(|o| now.signed_in && o.is_known() && claim_account(&settings, o) == account);
        crate::owner::claim_listed(&state.data_dir, current.as_ref(), settings.server_url.as_deref(), ids)?
    };
    if !added.is_empty() {
        state.upload_notify.notify_one();
    }
    Ok(added.len())
}

/// After Add on the claim row: the queue, the waiting calls, the skipped calls and the status as they are now.
pub fn claimed(app: &AppHandle) {
    emit_uploads(app);
    emit_pending(app);
    emit_skipped(app);
    emit_status(app);
}

/// `uploads:changed` with the whole queue, oldest first.
pub fn emit_uploads(app: &AppHandle) {
    let state = app.state::<crate::AppState>();
    let items = UploadQueue::load(&paths::uploads(&state.data_dir)).ui_items(state.owner().as_ref());
    let _ = app.emit("uploads:changed", items);
}

const NOT_IN_QUEUE: &str = "This upload is no longer in the queue.";

/// `upload_retry`: a failed item goes back to the queue with a fresh automatic restart.
pub fn retry_upload(app: &AppHandle, id: &str) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    let path = paths::uploads(&state.data_dir);
    {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        let mut queue = UploadQueue::load(&path);
        let item = queue.items.iter_mut().find(|i| i.id() == id).ok_or_else(|| AppError::msg(NOT_IN_QUEUE))?;
        if item.is_failed() {
            item.state = states::QUEUED.into();
            item.full_restarts = 0;
            item.attempts = 0;
            item.last_error = None;
            queue.save(&path)?;
        }
    }
    state.upload_notify.notify_one();
    emit_uploads(app);
    emit_status(app);
    Ok(())
}

/// After Retry all put `n` failed uploads back in the queue: the worker goes now and the window hears it.
pub fn retried_uploads(app: &AppHandle, n: usize) {
    if n == 0 {
        return;
    }
    app.state::<crate::AppState>().upload_notify.notify_one();
    emit_uploads(app);
    emit_status(app);
}

/// `upload_discard`: removes the item, deletes its audio, and queues its server session (if any) for deletion.
pub fn discard_upload(app: &AppHandle, id: &str) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    let path = paths::uploads(&state.data_dir);
    let item = {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        let mut queue = UploadQueue::load(&path);
        let at = queue.items.iter().position(|i| i.id() == id).ok_or_else(|| AppError::msg(NOT_IN_QUEUE))?;
        let item = queue.items.remove(at);
        queue.save(&path)?;
        item
    };
    if let Some(session_id) = item.server_session() {
        match held_owner(&state, item.owner.as_ref()) {
            Some(owner) => {
                let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
                crate::owner::hold_discard(&state.data_dir, owner, &session_id)?;
            }
            None => queue_discard(app, session_id)?,
        }
    }
    delete_local_audio(&item);
    crate::screens::forget(app, &item.id());
    emit_uploads(app);
    emit_status(app);
    Ok(())
}

/// Replaces the stored copy of an item (by id), keeping the owner stamped on it meanwhile (`UploadQueue::replace`); an
/// item discarded meanwhile is not brought back.
fn store_item(app: &AppHandle, item: &PendingUpload) {
    let state = app.state::<crate::AppState>();
    let path = paths::uploads(&state.data_dir);
    let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
    let mut queue = UploadQueue::load(&path);
    if queue.replace(item) {
        let _ = queue.save(&path);
    }
}

/// The current copy of item `id` to upload as `current` in sign-in `sign_in` (`UploadQueue::to_upload`), read under the
/// queue lock a sign-in or sign-out moves the number on under.
fn item_to_upload(app: &AppHandle, id: &str, sign_in: u64, current: Option<&crate::owner::Owner>) -> Result<Option<PendingUpload>, crate::owner::SignedInSince> {
    let state = app.state::<crate::AppState>();
    let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
    UploadQueue::load(&paths::uploads(&state.data_dir)).to_upload(id, sign_in, state.sign_in_number(), current)
}

/// Whether sign-in `sign_in` is still the one here: an upload round read in one that ended sends nothing more, and the
/// next round goes as the sign-in here now.
fn still_signed_in(state: &crate::AppState, sign_in: u64) -> bool {
    let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
    state.sign_in_number() == sign_in
}

/// Deletes `session`, which reached the server in sign-in `asked` and Undo took back: with that sign-in's token while it
/// is still the one here, else held for its account (one never read waits in its server's shared bucket), never sent
/// with the token of whoever signed in since.
fn discard_reached(app: &AppHandle, session: String, asked: &crate::owner::SignIn) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        let now = state.signed_in_locked();
        if now.number != asked.number {
            let (owner, _) = crate::owner::whose(asked, &now, state.ended_as(asked.number).as_ref());
            return match owner {
                Some(owner) => crate::owner::hold_discard(&state.data_dir, &owner, &session),
                None => {
                    eprintln!("[echoledger] a deletion of a sign-in whose server is not known was not kept");
                    Ok(())
                }
            };
        }
        let path = paths::discards(&state.data_dir);
        let mut queue = DiscardQueue::load(&path);
        queue.push(session);
        queue.save(&path)?;
    }
    state.upload_notify.notify_one();
    Ok(())
}

/// Removes an item whose sound is, or was, whole on the server, and its local audio.
fn finish_item(app: &AppHandle, item: &PendingUpload) {
    let state = app.state::<crate::AppState>();
    let path = paths::uploads(&state.data_dir);
    {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        let mut queue = UploadQueue::load(&path);
        let id = item.id();
        queue.items.retain(|i| i.id() != id);
        let _ = queue.save(&path);
    }
    delete_local_audio(item);
}

/// The server no longer knows a client (`404 client_not_found`, A6.DR7): forget it in the settings and in every
/// queued item, so nothing else is refused for it.
pub(crate) fn forget_client(app: &AppHandle, client_id: &str) {
    let state = app.state::<crate::AppState>();
    if state.settings().client_id.as_deref() == Some(client_id)
        && let Ok(settings) = state.update_settings(|s| {
            if s.client_id.as_deref() == Some(client_id) {
                s.client_id = None;
            }
        })
    {
        let _ = app.emit("settings:changed", &settings);
    }
    {
        let path = paths::uploads(&state.data_dir);
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        let mut queue = UploadQueue::load(&path);
        let mut changed = false;
        for item in queue.items.iter_mut().filter(|i| i.client_id.as_deref() == Some(client_id)) {
            item.client_id = None;
            changed = true;
        }
        if changed {
            let _ = queue.save(&path);
        }
    }
    let pending_changed = {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        DecisionFiles::in_dir(&state.data_dir).forget_client(client_id).unwrap_or(false)
    };
    if pending_changed {
        emit_pending(app);
        refresh_after_call(app);
    }
    toast_to(app, "The project chosen for keyterms was removed on the server, so no project is set now.", Target::Account("general"));
}

/// Imports files (the Import button or a drop on the main window), one recording each, with one client and language
/// for all of them. A file whose SHA-256 is already in the upload queue is skipped; the server skips files it holds.
pub fn import_files(app: &AppHandle, sources: &[std::path::PathBuf], client_id: Option<String>, language: Option<String>) -> crate::files::ImportSummary {
    let mut summary = crate::files::ImportSummary::default();
    for (done, source) in sources.iter().enumerate() {
        // FIX-12: the taskbar shows how far a long import is.
        crate::taskbar::import_progress(app, done, sources.len());
        if !crate::files::is_importable(source) || !source.is_file() {
            summary.unsupported += 1;
            continue;
        }
        match import_voice_note(app, source, client_id.clone(), language.clone()) {
            Ok(true) => summary.queued += 1,
            Ok(false) => summary.duplicates += 1,
            Err(e) => {
                eprintln!("[echoledger] import of {} failed: {e}", source.display());
                summary.failed += 1;
            }
        }
    }
    crate::taskbar::import_progress(app, sources.len(), sources.len());
    summary
}

/// Copies one file into the queue as a voice note titled after its file name. False when the same file is already
/// queued (nothing is copied then).
pub fn import_voice_note(app: &AppHandle, source: &std::path::Path, client_id: Option<String>, language: Option<String>) -> AppResult<bool> {
    let state = app.state::<crate::AppState>();
    let queue_path = paths::uploads(&state.data_dir);
    let (sha256, _) = crate::net::uploader::file_sha256(source)?;
    let queued = {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        UploadQueue::load(&queue_path).holds_file(&sha256)
    };
    if queued {
        return Ok(false);
    }
    let client_ref = uuid::Uuid::new_v4().to_string();
    let dir = paths::recordings(&state.data_dir).join(&client_ref);
    std::fs::create_dir_all(&dir)?;
    let name = source.file_name().ok_or_else(|| AppError::msg("not a file"))?;
    let primary = dir.join(name);
    // The copy runs outside the queue lock (a long video must not hold up the uploads).
    if let Err(e) = std::fs::copy(source, &primary) {
        let _ = std::fs::remove_dir_all(&dir);
        return Err(e.into());
    }
    let now = chrono::Utc::now().to_rfc3339();
    let sound_ms = crate::net::uploader::sound_ms(&primary).unwrap_or(0);
    // Duration 0 marks an import: the uploader declares only what the file's header says (A6.DR5).
    let item = PendingUpload {
        client_ref,
        source_app: "voice_note".into(),
        // Every import asks for its project in its own window.
        picked_client: client_id.clone(),
        client_id,
        started_at: now.clone(),
        ended_at: now,
        duration_ms: 0,
        dir: dir.clone(),
        primary,
        primary_channels: 1,
        title: crate::files::title_from_file_name(source),
        language,
        imported: true,
        sha256: Some(sha256),
        sound_ms,
        ..PendingUpload::default()
    };
    // Checked again on the way in: the same file may have been queued while this copy ran.
    let stored = queue_upload(app, item);
    if !matches!(stored, Ok(true)) {
        let _ = std::fs::remove_dir_all(&dir);
    }
    stored
}

/// The recording whose captions the person has before them: the one that runs, else the one that was stopped last; none of a
/// call that somebody else began.
fn whose_captions(state: &crate::AppState) -> Option<String> {
    let runs = state.capture.info().map(|info| info.client_ref);
    runs.or_else(|| state.session_link.lock().unwrap_or_else(|p| p.into_inner()).last_stopped().map(str::to_owned)).filter(|of| is_read_here(state, of))
}

pub fn copy_last_minutes(app: &AppHandle, minutes: u64) -> AppResult<String> {
    let state = app.state::<crate::AppState>();
    let text = whose_captions(&state).map(|of| state.captions.lock().unwrap_or_else(|p| p.into_inner()).text_since(&of, crate::stt::now_ms(), minutes * 60_000)).unwrap_or_default();
    if text.is_empty() {
        return Err(AppError::msg("No captions in the last minutes yet."));
    }
    app.clipboard().write_text(text.clone()).map_err(|e| AppError::msg(e.to_string()))?;
    let _ = app.emit("app:toast", format!("Copied the last {minutes} minutes of captions"));
    Ok(text)
}

/// A token the server no longer takes: the device was removed in the console, or the account signed out everywhere or
/// asked to be deleted (since v1.5).
const UNPAIRED: &str = "This computer was signed out on the server. Sign in again to upload.";

/// [`UNPAIRED`], while the sign-in of the round (`sign_in`) is still the one here: one that ended on this computer is over on
/// the server too, and whoever signed in since has nothing to do with it.
fn say_unpaired(app: &AppHandle, sign_in: u64) {
    if still_signed_in(&app.state::<crate::AppState>(), sign_in) {
        let _ = app.emit("app:error", UNPAIRED);
    }
}

/// Background worker: on notify / every 30 s it sends queued usage reports (v1.1 servers), deletes discarded
/// server sessions, then uploads the queue oldest first; refreshes the library after uploads.
pub fn spawn_upload_worker(app: AppHandle) {
    {
        // A crash in the middle of an upload leaves `uploading` behind: such items are simply queued again.
        let state = app.state::<crate::AppState>();
        let path = paths::uploads(&state.data_dir);
        let server = state.settings().server_url;
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        // And a live session it cut short is reported up to its last checkpoint, for its own account, before the usage
        // queue is drained.
        recover_usage_checkpoints(&state.data_dir, crate::owner::current(&state.data_dir, server.as_deref()).as_ref());
        let mut queue = UploadQueue::load(&path);
        let mut changed = false;
        for item in queue.items.iter_mut().filter(|i| i.state == states::UPLOADING) {
            item.state = states::QUEUED.into();
            changed = true;
        }
        if changed {
            let _ = queue.save(&path);
        }
    }
    tauri::async_runtime::spawn(async move {
        loop {
            let state = app.state::<crate::AppState>();
            let notified = state.upload_notify.notified();
            let _ = tokio::time::timeout(std::time::Duration::from_secs(30), notified).await;
            // While the server holds the queue (maintenance, a refused version) nothing is asked until the hold is over.
            if state.is_paired() && !state.uploads_held() {
                let _round = state.upload_round.lock().await;
                run_upload_cycle(&app).await;
            }
        }
    });
}

/// What one upload round works on, read together under the queue lock a sign-in or sign-out changes them under: the API
/// client and the sign-in it is (its number and account), whether the server said who that is this run, the sign-in a
/// config read is for, and every queue. What is sent, whose it is and the token it goes with belong to one sign-in.
struct Round {
    signed: AppResult<(crate::net::api::ApiClient, crate::owner::SignIn)>,
    checked: bool,
    read_for: crate::ReadFor,
    usage: Vec<crate::net::models::UsageReport>,
    discards: Vec<String>,
    ends: Vec<crate::net::uploader::CallEnd>,
    uploads: UploadQueue,
    waiting: std::collections::HashSet<String>,
    /// Whether a call waits or was skipped here whose words the sign-in here may not read.
    unread: bool,
}

/// Why a round sends nothing (never shown: the round ends quietly).
const CUT_SHORT: &str = "A sign-in a restart cut short is not finished yet.";

fn read_round(state: &crate::AppState) -> Round {
    let data_dir = &state.data_dir;
    let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
    // A sign-in a crash cut short that the start could not finish is finished first: until it is, nothing goes.
    let signed = if state.finish_cut_short_locked() { state.api_signed_in_locked() } else { Err(AppError::msg(CUT_SHORT)) };
    let checked = state.owner_checked.load(Ordering::SeqCst);
    // The sign-in a config read in this round is for, taken before its request goes out.
    let read_for = state.read_for();
    // The work set aside for this account comes back first (safe to repeat): what a hand-over a crash cut short left in
    // held.json goes now.
    if let Ok((_, crate::owner::SignIn { owner: Some(owner), .. })) = &signed
        && let Err(e) = crate::owner::bring_back(data_dir, owner, checked)
    {
        eprintln!("[echoledger] taking back the work set aside: {e}");
    }
    let uploads = UploadQueue::load(&paths::uploads(data_dir));
    let skipped = SkippedFiles::in_dir(data_dir).load().items.into_iter().map(|c| c.decision);
    let undecided: Vec<PendingDecision> = DecisionFiles::in_dir(data_dir).load().items.into_iter().chain(skipped).collect();
    let here = signed.as_ref().ok().and_then(|(_, sign_in)| sign_in.owner.as_ref());
    let unread = undecided.iter().any(|d| !crate::owner::may_read(d.owner.as_ref(), here));
    // Every recording still deciding, queued or skipped keeps its screens.
    let waiting = uploads.items.iter().map(PendingUpload::id).chain(undecided.into_iter().map(|d| d.id)).collect();
    Round {
        signed,
        checked,
        read_for,
        usage: UsageQueue::load(&paths::usage(data_dir)).items,
        // With the sessions a call rule's "Don't record" erases from the Trash (2.0.0-w), also one whose deletion a crash
        // kept out of discards.json; none of another account's (they wait for its token).
        discards: crate::net::uploader::with_purges(
            DiscardQueue::load(&paths::discards(data_dir)).items,
            &crate::net::uploader::PurgeSet::load(&paths::purges(data_dir)),
            &crate::owner::held_sessions(data_dir),
        ),
        ends: EndQueue::load(&paths::ends(data_dir)).items,
        uploads,
        waiting,
        unread,
    }
}

async fn run_upload_cycle(app: &AppHandle) {
    let state = app.state::<crate::AppState>();
    let data_dir = state.data_dir.clone();
    // Recordings kept here for full storage go again once the last word on the storage has room (no request here).
    crate::storage::release_held(app);
    let Round { signed, checked, read_for, mut usage, mut discards, mut ends, mut uploads, waiting, unread } = read_round(&state);
    crate::screens::sweep(app, waiting);
    // The lines of calls that are over wait for their recordings (madad); some go without being sent.
    let last_records = crate::madad::last_records::here(&data_dir);
    last_records.tidy(&uploads.items, &discards, std::time::SystemTime::now());
    // The client and its sign-in, read with the queues: an account read with it counts only in that sign-in, and nothing
    // of the round goes once another sign-in is here.
    let Ok((api, sign_in)) = signed else { return };
    // Failed items wait for Retry; v1 servers get no usage reports (kept until the server is upgraded). A recording made
    // while another account was signed in here waits for that account (v1.5), and one of a sign-in whose account was
    // never read waits for good (`owner::may_upload`).
    let mut current = sign_in.owner.clone();
    let mut pending_uploads = uploads.sendable(current.as_ref());
    // The account signed in here is not known yet (an install from before v1.5, or one the sign-in could not read):
    // asked for before anything that may be another account's waits for good.
    let unknown = current.as_ref().is_none_or(|c| c.email.is_none()) && !checked;
    let others_waiting = unread || uploads.held(current.as_ref()) > 0;
    let known_v1 = state.server_config.lock().unwrap_or_else(|p| p.into_inner()).as_ref().is_some_and(|c| !c.is_v1_1());
    let usage_to_send = !usage.is_empty() && !known_v1;
    let lines_to_send = |current: Option<&crate::owner::Owner>| crate::madad::is_on() && last_records.is_due(current, Instant::now());
    if pending_uploads.is_empty() && discards.is_empty() && ends.is_empty() && !usage_to_send && !crate::screens::due(app) && !lines_to_send(current.as_ref()) && !(unknown && others_waiting) {
        return;
    }
    let config = match api.config().await {
        Ok(config) => {
            state.apply_config(config.clone(), &read_for);
            config
        }
        Err(AppError::NotPaired) => {
            say_unpaired(app, sign_in.number);
            return;
        }
        Err(e) => {
            state.note_hold(&e);
            eprintln!("[echoledger] upload cycle skipped: {e}");
            return;
        }
    };
    // In maintenance or refused (v1.6, P2.7): everything waits here, quietly; the banner says why.
    if state.uploads_held() {
        emit_status(app);
        emit_uploads(app);
        return;
    }
    if unknown {
        // Someone signed in or out while it was asked: this round ends, and the next goes as that sign-in.
        if crate::owner::learn(&state, &api, sign_in.number).await.is_err() {
            return;
        }
        // What the answer changed (the account named, work set aside coming back) is read again with the sign-in.
        let again = read_round(&state);
        let Ok((_, now)) = again.signed else { return };
        if now.number != sign_in.number {
            return;
        }
        (current, usage, discards, ends, uploads) = (now.owner, again.usage, again.discards, again.ends, again.uploads);
        pending_uploads = uploads.sendable(current.as_ref());
        // Known now: their own recordings say what they are again.
        emit_uploads(app);
        emit_pending(app);
        emit_skipped(app);
    }

    if config.is_v1_1() && !usage.is_empty() {
        if !still_signed_in(&state, sign_in.number) {
            return;
        }
        let drain = crate::net::uploader::drain_usage(&api, &usage).await;
        if !drain.done.is_empty() {
            let path = paths::usage(&data_dir);
            let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
            let mut queue = UsageQueue::load(&path);
            queue.items.retain(|r| !drain.done.contains(&r.report_id));
            let _ = queue.save(&path);
        }
        if let Some(usage) = drain.usage
            && let Some(config) = state.server_config.lock().unwrap_or_else(|p| p.into_inner()).as_mut()
        {
            config.usage = Some(usage);
        }
        if matches!(drain.stopped, Some(AppError::NotPaired)) {
            say_unpaired(app, sign_in.number);
            return;
        }
        if drain.stopped.as_ref().is_some_and(|e| state.note_hold(e)) {
            emit_status(app);
            return;
        }
    }

    if !discards.is_empty() {
        if !still_signed_in(&state, sign_in.number) {
            return;
        }
        // A call rule's "Don't record" (2.0.0-w): those sessions are erased from the Trash too.
        let purge = crate::net::uploader::PurgeSet::load(&paths::purges(&data_dir));
        let drain = crate::net::uploader::drain_discards_erasing(&api, &discards, &purge).await;
        if !drain.done.is_empty() {
            let path = paths::discards(&data_dir);
            let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
            let mut queue = DiscardQueue::load(&path);
            queue.items.retain(|id| !drain.done.contains(id));
            let _ = queue.save(&path);
            if !drain.erased.is_empty() {
                let purges = paths::purges(&data_dir);
                let mut set = crate::net::uploader::PurgeSet::load(&purges);
                set.items.retain(|id| !drain.erased.contains(id));
                let _ = set.save(&purges);
            }
        }
        if matches!(drain.stopped, Some(AppError::NotPaired)) {
            say_unpaired(app, sign_in.number);
            return;
        }
        if drain.stopped.as_ref().is_some_and(|e| state.note_hold(e)) {
            emit_status(app);
            return;
        }
    }

    // The ends of calls (2.0.0-z), before the uploads: a call is waiting on every device as soon as it is over.
    if !ends.is_empty() {
        if !still_signed_in(&state, sign_in.number) {
            return;
        }
        let drain = crate::net::uploader::drain_ends(&api, &ends).await;
        if !drain.done.is_empty() {
            let path = paths::ends(&data_dir);
            let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
            let mut queue = EndQueue::load(&path);
            queue.items.retain(|e| !drain.done.contains(&e.session_id));
            let _ = queue.save(&path);
        }
        if matches!(drain.stopped, Some(AppError::NotPaired)) {
            say_unpaired(app, sign_in.number);
            return;
        }
        if drain.stopped.as_ref().is_some_and(|e| state.note_hold(e)) {
            emit_status(app);
            return;
        }
    }

    let workspace = config.workspace.as_ref().and_then(|w| w.name.as_deref());
    let mut uploaded = 0usize;
    let mut duplicates = 0usize;
    // The storage said full this cycle: no more new recordings are sent until it has room (those verifying still are).
    let mut storage_full = false;
    for id in pending_uploads {
        // Work on the current copy: the item may have been discarded or changed since the snapshot, and goes only as
        // the account of the sign-in whose token this is, while that sign-in is still the one here.
        let mut item = match item_to_upload(app, &id, sign_in.number, current.as_ref()) {
            Ok(Some(item)) => item,
            Ok(None) => continue,
            Err(crate::owner::SignedInSince) => {
                emit_uploads(app);
                emit_status(app);
                return;
            }
        };
        if item.is_failed() || item.is_storage_full() {
            continue;
        }
        let was_verifying = item.state == states::VERIFYING;
        if storage_full && !was_verifying {
            continue;
        }
        // Told once per recording, the first time the storage keeps it here.
        let first_hold = item.storage_full_at.is_none();
        if !was_verifying {
            item.state = states::UPLOADING.into();
            item.progress = None;
            store_item(app, &item);
            emit_uploads(app);
        }
        // Every stored step also reaches the Library, so an upload's progress shows as it goes.
        let persist = |p: &PendingUpload| {
            store_item(app, p);
            emit_uploads(app);
        };
        // A call goes to the file our user picked for it.
        let filed = crate::madad::filing::file(&api, &mut item, &persist).await;
        let client_before = item.client_id.clone();
        let result = match filed {
            Ok(()) => crate::net::uploader::upload_with(&api, &config, &mut item, UploadTiming::default(), &persist).await,
            Err(e) => Err(e),
        };
        // Refused for full storage: what the refusal said of the storage, and the plan's days for this recording.
        let refusal = match &result {
            Err(e) if e.is_storage_full() => {
                let refusal = crate::storage::take_refusal();
                item.storage_full_days = crate::storage::days_at_refusal(refusal.as_ref(), crate::storage::current(app).as_ref());
                Some(refusal)
            }
            _ => None,
        };
        if let (Some(old), None) = (client_before.as_deref(), item.client_id.as_deref()) {
            forget_client(app, old);
        }
        // The folder of the recording goes next: the lines of the call wait for its session from here on.
        if let Ok(UploadOutcome::Ready { session_id }) = &result {
            last_records.uploaded(&item, session_id, current.as_ref(), workspace);
        }
        let after = after_attempt(&mut item, was_verifying, &result);
        match after {
            // Every artifact is ready (the server holds the encrypted copy now), or was before it was deleted there.
            AfterAttempt::Remove => finish_item(app, &item),
            AfterAttempt::Keep => store_item(app, &item),
        }
        // Screen moments go once the recording is on the server; one deleted there (or a file it already had) has none,
        // unless its sound stays here: Try again sends them with it.
        match &result {
            Ok(UploadOutcome::Ready { session_id } | UploadOutcome::Verifying { session_id }) => crate::screens::link(app, &id, session_id),
            Ok(UploadOutcome::Deleted { .. } | UploadOutcome::Duplicate) if after == AfterAttempt::Remove => crate::screens::forget(app, &id),
            _ => {}
        }
        // A recovered recording keeps its mark in the Library and Activity after its transcript renames it.
        if item.recovered
            && let Ok(UploadOutcome::Ready { session_id } | UploadOutcome::Verifying { session_id }) = &result
            && crate::recovered::remember(&state.data_dir, session_id)
        {
            let _ = app.emit("recovered:changed", ());
        }
        emit_uploads(app);
        // Undo on the Saved toast while this attempt ran: what reached the server is deleted again (v1.5). Checked
        // under the same lock Undo takes, so a recording is either found uploaded by Undo or deleted here.
        let undone = {
            let mut surfaces = surfaces(&state);
            let undone = surfaces.take_undone(&id);
            if !undone && let Ok(UploadOutcome::Ready { session_id }) = &result {
                surfaces.uploaded(&id, session_id, sign_in.clone(), Instant::now());
            }
            undone
        };
        if undone {
            let reached = result.as_ref().ok().map(|o| o.session_id().to_string()).filter(|s| !s.is_empty()).or_else(|| item.server_session());
            if let Some(session) = reached {
                last_records.forget(&session);
                let _ = discard_reached(app, session, &sign_in);
            }
            crate::screens::forget(app, &id);
            continue;
        }
        match result {
            Ok(UploadOutcome::Ready { .. }) => uploaded += 1,
            // Tried again after its row said that it was deleted: the next round sends it, as a new recording.
            Ok(UploadOutcome::Deleted { .. }) if item.state == states::QUEUED => state.upload_notify.notify_one(),
            Ok(UploadOutcome::Deleted { .. }) => {
                let _ = app.emit("app:toast", crate::words::tr("This recording was deleted on the server, so its upload was stopped."));
            }
            // The Library already holds this file: its copy here is gone (finish_item) and nothing is retried.
            Ok(UploadOutcome::Duplicate) => duplicates += 1,
            Err(AppError::NotPaired) => {
                say_unpaired(app, sign_in.number);
                break;
            }
            // Maintenance began, or this version is refused: the rest of the queue waits too (no toast, no failure).
            Err(e) if state.note_hold(&e) => {
                emit_status(app);
                break;
            }
            // The storage is full (contract 2.0.0-al): this recording stays here, and so do the new ones after it.
            Err(e) if e.is_storage_full() => {
                storage_full = true;
                crate::storage::note_refused(app, refusal.flatten());
                if first_hold {
                    let (title, body) = crate::storage::held_notification();
                    crate::notifications::send(app, crate::notifications::Category::Usage, &title, &body);
                }
            }
            _ => {}
        }
    }
    if storage_full {
        let _ = crate::storage::refresh(app).await;
    }
    // The safety net's notifications for the recordings kept here (each once).
    crate::storage::notify_held(app);
    // Screen moments of the recordings that reached the server (this cycle or before), as this sign-in's account while
    // it is still the one here.
    let screens_sent = if still_signed_in(&state, sign_in.number) { crate::screens::send(app, &api, current.as_ref()).await } else { 0 };
    // And the lines of their calls, the same way.
    if lines_to_send(current.as_ref()) && still_signed_in(&state, sign_in.number) {
        last_records.send(&api, current.as_ref(), workspace).await;
    }
    // One notice for the cycle (a second toast would replace the first).
    let mut notices = Vec::new();
    if uploaded > 0 || screens_sent > 0 {
        let _ = crate::commands::refresh_library_inner(app).await;
    }
    if uploaded > 0 {
        notices.push(format!("Uploaded {uploaded} recording(s) for transcription"));
    }
    if duplicates > 0 {
        notices.push(crate::files::duplicates_notice(duplicates));
    }
    if !notices.is_empty() {
        // Uploaded recordings are in the Library: the toast goes there (v1.6.1).
        toast_to(app, &notices.join(". "), Target::Page("library"));
    }
    emit_status(app);
}

/// How long after an OS notification bringing the app forward opens its recording.
const NOTIFIED_WINDOW: Duration = Duration::from_secs(600);

/// Opens from outside (a second launch, a reopen) and whether the start-up is done: one that comes before is kept and
/// answered by [`started`].
pub struct Outside {
    started: bool,
    queued: Vec<Vec<String>>,
}

static OUTSIDE: std::sync::Mutex<Outside> = std::sync::Mutex::new(Outside { started: false, queued: Vec::new() });

/// Whether EchoLedger has started; if not, `args` is kept for when it has (pure on `gate`).
pub fn ready_or_queue(gate: &std::sync::Mutex<Outside>, args: &[String]) -> bool {
    let mut gate = gate.lock().unwrap_or_else(|p| p.into_inner());
    if !gate.started {
        gate.queued.push(args.to_vec());
    }
    gate.started
}

/// Marks the start-up done and gives what came before it, in order (pure on `gate`).
pub fn mark_started(gate: &std::sync::Mutex<Outside>) -> Vec<Vec<String>> {
    let mut gate = gate.lock().unwrap_or_else(|p| p.into_inner());
    gate.started = true;
    std::mem::take(&mut gate.queued)
}

/// The end of the setup: the opens from outside that came during the start-up are answered, once each.
pub fn started(app: &AppHandle) {
    for args in mark_started(&OUTSIDE) {
        show_main_from_outside(app, &args);
    }
}

/// Another start of the app (a second launch, the app opened again on a Mac from Finder, Launchpad, Spotlight or the
/// Dock, an `echoledger://open` link, or a click on one of our notifications): show the window and open the link it was
/// started with. With no main window yet it opens on the recording of a notification sent in the last ten minutes; an
/// existing window only comes to the front and keeps its page (`lifecycle::reopen_action`). The notified recording is
/// forgotten either way. A storage notification of the last ten minutes opens Free up space, in a new window or one
/// already open.
pub fn show_main_from_outside(app: &AppHandle, args: &[String]) {
    // Opened again while EchoLedger still starts (the setup may wait on the keychain's prompt): answered once started.
    if !ready_or_queue(&OUTSIDE, args) || app.try_state::<crate::AppState>().is_none() {
        return;
    }
    // FIX-12: a Jump List task runs as the menu bar's command; audio files (Open with) are imported, then shown.
    if crate::taskbar::run_jump_task(app, args) {
        return;
    }
    crate::dock::opened(app, crate::taskbar::opened_files(args));
    if handle_links(app, args) {
        return;
    }
    let notified = app.state::<crate::AppState>().notified.lock().unwrap_or_else(|p| p.into_inner()).take().filter(|(_, at)| at.elapsed() < NOTIFIED_WINDOW);
    let main_exists = app.get_webview_window(crate::lifecycle::MAIN).is_some();
    crate::tray::show_main(app);
    if let (crate::lifecycle::Reopen::OpenNotified, Some((id, _))) = (crate::lifecycle::reopen_action(main_exists, notified.is_some()), notified) {
        let payload = crate::commands::NavigatePayload { view: "library".into(), pending_id: None, rename: false, recording_id: Some(id), link: None, section: None };
        crate::lifecycle::emit(app, crate::lifecycle::MAIN, "main:navigate", payload);
        return;
    }
    // A storage notification (the safety net, a call not recorded) opens Free up space, as a recording's opens it.
    // An open window comes forward with the sheet open too (a recording's notification keeps its page).
    let storage = app.state::<crate::AppState>().storage_notified.lock().unwrap_or_else(|p| p.into_inner()).take().filter(|at| at.elapsed() < NOTIFIED_WINDOW);
    if storage.is_some() {
        crate::lifecycle::emit(app, crate::lifecycle::MAIN, "main:navigate", free_up_payload());
    }
}

/// What opens the Free up space sheet in the main window (its view "free-up").
pub fn free_up_payload() -> crate::commands::NavigatePayload {
    crate::commands::NavigatePayload { view: "free-up".into(), pending_id: None, rename: false, recording_id: None, link: None, section: None }
}

/// Shows the main window with the Free up space sheet open (the pill's Free up space).
pub fn open_free_up(app: &AppHandle) {
    crate::tray::show_main(app);
    crate::lifecycle::emit(app, crate::lifecycle::MAIN, "main:navigate", free_up_payload());
}

/// An `echoledger://signed-in` link (the browser sign-in coming back) or an `echoledger://open` link among `args`
/// (v1.5); false when there is neither.
pub fn handle_links(app: &AppHandle, args: &[String]) -> bool {
    if let Some(link) = crate::account::find_signed_in_link(args) {
        crate::tray::show_main(app);
        let app = app.clone();
        tauri::async_runtime::spawn(async move { crate::commands::finish_browser_sign_in(&app, link).await });
        return true;
    }
    if let Some(link) = crate::deep_link::find_open_link(args) {
        open_app_link(app, link);
        return true;
    }
    false
}

/// Shows the main window with a share, project or request link to open in place (v1.5). The page resolves it once it
/// is unlocked, and opens the web page instead when it is not this workspace's.
pub fn open_app_link(app: &AppHandle, link: String) {
    crate::tray::show_main(app);
    let payload = crate::commands::NavigatePayload { view: "library".into(), pending_id: None, rename: false, recording_id: None, link: Some(link), section: None };
    crate::lifecycle::emit(app, crate::lifecycle::MAIN, "main:navigate", payload);
}

/// Where a toast from the core goes when it is clicked (v1.6.1, docs/DESIGN_SYSTEM.md "Notices"); the window's
/// `NoticeTarget` (lib/notice.ts) reads it.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Target {
    /// A page of the main window (`record` is Home, `library`, `activity`…).
    Page(&'static str),
    /// A tab or a section of Account (`general`, `devices`, `plan`…).
    Account(&'static str),
}

impl Target {
    pub fn json(self) -> serde_json::Value {
        match self {
            Self::Page(page) => serde_json::json!({"kind": "page", "page": page}),
            Self::Account(section) => serde_json::json!({"kind": "account", "section": section}),
        }
    }
}

/// The payload of a toast that goes somewhere: `{"text", "target"}` (a plain string is a toast about nothing).
pub fn toast_payload(text: &str, target: Target) -> serde_json::Value {
    serde_json::json!({"text": text, "target": target.json()})
}

/// A toast in the main window that goes to `target` when clicked.
pub fn toast_to(app: &AppHandle, text: &str, target: Target) {
    let _ = app.emit("app:toast", toast_payload(text, target));
}

/// Polls the activity centre every minute and shows new notifications (B18), outside the quiet hours.
pub fn spawn_activity_poll(app: AppHandle) {
    tauri::async_runtime::spawn(async move {
        // The storage banner and the tray know the storage soon after the start, not a minute later.
        tokio::time::sleep(Duration::from_secs(3)).await;
        if app.state::<crate::AppState>().is_paired() {
            let _ = crate::storage::refresh(&app).await;
        }
        loop {
            tokio::time::sleep(Duration::from_secs(60)).await;
            // The account's choices that wait to be sent (2.0.0-x) go once the server answers again (the flag on).
            if refresh_config(&app).await {
                crate::call_prefs::drain(&app).await;
            }
            let _ = poll_activity(&app).await;
            // Days pass while nothing uploads: the safety net's notifications are due by the clock too.
            crate::storage::notify_held(&app);
        }
    });
}

/// Reads `GET /api/config` (never refused, v1.6 P2.7) so the window's update, announcement and maintenance banners
/// and the upload hold follow the server within a minute, whether or not anything waits to upload.
async fn refresh_config(app: &AppHandle) -> bool {
    let state = app.state::<crate::AppState>();
    if !state.is_paired() {
        return false;
    }
    let read_for = state.read_for();
    let Ok(api) = state.api() else { return false };
    let was_held = state.uploads_held();
    match api.config().await {
        Ok(config) => {
            state.apply_config(config, &read_for);
            // Back from maintenance: what waited goes now rather than at the next 30-second turn.
            if was_held && !state.uploads_held() {
                state.upload_notify.notify_one();
            }
            // The person's storage (2.0.0-al), for the banner, the tray and the recordings kept here for room; reading
            // it changes nothing on the server. A failure keeps the last answer.
            match api.storage_space().await {
                Ok(space) => {
                    let missing = space.is_none();
                    crate::storage::keep(app, space, missing);
                }
                Err(e) => eprintln!("[echoledger] storage not read: {e}"),
            }
            emit_status(app);
            // The account's call rules (2.0.0-w): read again when their version moved; gone with the flag.
            crate::call_rules::sync(app).await;
            // The person's sidebar (2.0.0-cg): the window reads it again when its version moved or the flag changed.
            crate::sidebar::notice(app);
            true
        }
        Err(e) => {
            state.note_hold(&e);
            false
        }
    }
}

/// Reads the config again now (a call-rules route said the flag is off): the flags and the call rules follow.
pub async fn refresh_config_now(app: &AppHandle) {
    let _ = refresh_config(app).await;
}

/// Seconds before each next try while the start's config read brought no answer (a login before the network is up). The
/// first try comes before a call that is on already is recorded (`detect::decide::START_AFTER_MS`).
const CONFIG_AGAIN_SECS: [u64; 4] = [2, 4, 8, 16];

/// Asks for the config again soon while there is none since the start: without it every window has the look of
/// everything off, and a call that starts then keeps it to its end. The minute's poll goes on from there.
pub async fn config_again_soon(app: &AppHandle) {
    for wait in CONFIG_AGAIN_SECS {
        if app.state::<crate::AppState>().server_config.lock().unwrap_or_else(|p| p.into_inner()).is_some() {
            return;
        }
        tokio::time::sleep(Duration::from_secs(wait)).await;
        let _ = refresh_config(app).await;
    }
}

async fn poll_activity(app: &AppHandle) -> AppResult<()> {
    use crate::notifications::{Category, allowed, local_minutes};
    let state = app.state::<crate::AppState>();
    // Whose answer this is: a Retry all in it is that account's, never another one signed in meanwhile.
    let asked_for = state.owner();
    let answer = state.api()?.activity(20).await?;
    let items: Vec<crate::activity::ActivityItem> = serde_json::from_value(answer.get("data").cloned().unwrap_or_default()).unwrap_or_default();
    let path = paths::activity_seen(&state.data_dir);
    let mut seen = crate::activity::Seen::load(&path);
    let fresh = seen.fresh(&items);
    let _ = seen.save(&path);
    let _ = app.emit("activity:updated", answer.get("unread_count").and_then(serde_json::Value::as_u64).unwrap_or(0));
    // A Retry all asked from any app (the phone, the web console, this window): this computer retries that account's
    // failed uploads once (BE-03), and only while the same account is signed in. A null says the account has never asked
    // (noted, so its first Retry all runs here); an older server without the field says nothing.
    let asked = match answer.get("retry_requested_at") {
        Some(serde_json::Value::Null) => Some(None),
        Some(serde_json::Value::String(at)) => Some(Some(at.as_str())),
        _ => None,
    };
    if let (Some(owner), Some(asked)) = (asked_for.as_ref(), asked)
        && state.owner().as_ref() == Some(owner)
        && let Ok(crate::activity::RetryAllStep::Ran(n)) = crate::activity::follow_retry_all(&state.data_dir, &state.queue_lock, owner, asked)
    {
        retried_uploads(app, n);
    }
    let settings = state.settings();
    let minutes = local_minutes();
    // Each item goes through its own category (Phase 1C): its switch, its sound and the quiet hours; a recording the
    // person asked about ("Notify me when ready") is said whatever they say.
    let shown: Vec<_> = {
        let mut asked = state.notify_ready.lock().unwrap_or_else(|p| p.into_inner());
        fresh.into_iter().filter(|i| crate::activity::asked_for(&mut asked, i) || allowed(&settings, Category::of_activity(i.kind.as_deref()), minutes)).collect()
    };
    if shown.is_empty() {
        return Ok(());
    }
    if let Some(id) = shown.iter().rev().find_map(|i| i.session_id.clone()) {
        *state.notified.lock().unwrap_or_else(|p| p.into_inner()) = Some((id, Instant::now()));
    }
    // Shown only to the account they were read for: nothing once it signed out or another signed in meanwhile.
    if crate::notifications::signed_in(&state) != asked_for {
        return Ok(());
    }
    // Account and security items go on their own (they never wait for a call), the rest together.
    let locked = state.lock.is_locked();
    for group in crate::activity::account_apart(shown) {
        let category = crate::activity::category_of(&group);
        for (title, body) in crate::activity::notification_text(&group, locked) {
            crate::notifications::show(app, &settings, category, &title, &body);
        }
    }
    Ok(())
}

#[cfg(test)]
mod capture_tests {
    use super::{CAPTURE_NEEDS_RECORDING, CAPTURE_PAUSED, CAPTURE_SCREENS_OFF, capture_refusal};

    #[test]
    fn capture_screen_now_is_refused_in_plain_words_with_no_recording_or_a_paused_one() {
        assert_eq!(capture_refusal(false, false), Some(CAPTURE_NEEDS_RECORDING));
        // Paused, nothing is kept: the shortcut says so (Record's menu and the menu bar grey it, notPaused).
        assert_eq!(capture_refusal(true, true), Some(CAPTURE_PAUSED));
        assert_eq!(capture_refusal(true, false), None);
        // Said in the window's language: core words, through tr.
        let known = crate::words::known();
        for line in [CAPTURE_NEEDS_RECORDING, CAPTURE_PAUSED, CAPTURE_SCREENS_OFF] {
            assert!(known.iter().any(|k| k == line), "{line}");
        }
        let code = include_str!("actions.rs").split("#[cfg(test)]").next().unwrap();
        let capture = &code[code.find("pub fn capture_screen_now(").unwrap()..];
        let capture = &capture[..capture.find("\n}\n").unwrap()];
        assert!(capture.contains("crate::words::tr(why)") && capture.contains("crate::words::tr(CAPTURE_SCREENS_OFF)"), "{capture}");
    }
}

#[cfg(test)]
mod notice_tests {
    use super::{Target, toast_payload};

    #[test]
    fn a_toast_that_goes_somewhere_carries_its_target_for_the_window() {
        assert_eq!(
            toast_payload("Uploaded 2 recording(s) for transcription", Target::Page("library")),
            serde_json::json!({"text": "Uploaded 2 recording(s) for transcription", "target": {"kind": "page", "page": "library"}})
        );
        assert_eq!(Target::Account("general").json(), serde_json::json!({"kind": "account", "section": "general"}));
    }
}

#[cfg(test)]
mod config_again_tests {
    use super::CONFIG_AGAIN_SECS;

    #[test]
    fn a_config_the_start_could_not_read_is_asked_for_again_in_seconds_not_with_the_minutes_poll() {
        assert!(CONFIG_AGAIN_SECS.first().is_some_and(|s| s * 1_000 < crate::detect::decide::START_AFTER_MS), "before a call that runs already is recorded");
        assert!(CONFIG_AGAIN_SECS.iter().sum::<u64>() < 60, "then the poll's minute goes on");
        let actions = include_str!("actions.rs");
        let again = &actions[actions.find("pub async fn config_again_soon(").unwrap()..];
        let again = &again[..again.find("\n}\n").unwrap()];
        let known = again.find(".server_config.lock()").expect("asks only while there is none");
        let wait = again.find("tokio::time::sleep(Duration::from_secs(wait)).await;").unwrap();
        assert!(known < wait && wait < again.find("refresh_config(app).await;").unwrap(), "{again}");
        // After what the start still sends and reads: that never waits for it.
        let lib = include_str!("lib.rs");
        let start = &lib[lib.find("let startup = handle.clone();").unwrap()..];
        let start = &start[..start.find("\n            });\n").unwrap()];
        let soon = start.find("actions::config_again_soon(&startup).await;").expect("asked again soon after the start");
        assert!(start.find("commands::refresh_library_inner(&startup).await;").unwrap() < soon && start.find("state.upload_notify.notify_one();").unwrap() < soon, "{start}");
    }
}

#[cfg(test)]
mod start_up_tests {
    use super::{Outside, mark_started, ready_or_queue};

    #[test]
    fn an_open_from_outside_during_the_start_up_waits_for_it_and_is_answered_once() {
        let gate = std::sync::Mutex::new(Outside { started: false, queued: Vec::new() });
        let link = vec!["EchoLedger".to_string(), "echoledger://open/library".to_string()];
        assert!(!ready_or_queue(&gate, &[]), "still starting: kept");
        assert!(!ready_or_queue(&gate, &link));
        assert_eq!(mark_started(&gate), vec![Vec::new(), link], "answered in order once started");
        assert!(ready_or_queue(&gate, &[]), "started: answered at once");
        assert!(mark_started(&gate).is_empty(), "never twice");
    }

    #[test]
    fn the_state_is_managed_before_the_keychain_is_read_and_opens_from_outside_wait_for_the_start_up() {
        // A second launch while the setup waited on the keychain's prompt found no state and crashed the running app.
        let lib = include_str!("lib.rs");
        let load = &lib[lib.find("    fn load(data_dir: PathBuf, keychain: Option<&str>) -> Self {").unwrap()..];
        let load = &load[..load.find("\n    }\n").unwrap()];
        assert!(!load.contains("token_store.load()"), "AppState::load reads no keychain: {load}");
        let setup = &lib[lib.find(".setup(move |app| {").unwrap()..];
        let manage = setup.find("app.manage(AppState::load(data_dir, (!smoke_test).then_some(app.config().identifier.as_str())));").unwrap();
        let token = setup.find("app.state::<AppState>().load_token();").expect("the token is read in the setup");
        let started = setup.find("actions::started(&handle);").expect("the setup ends by answering what came during it");
        assert!(manage < token && token < started);
        assert!(started > setup.find("actions::handle_links(&handle, &std::env::args()").unwrap() && setup[started..].find("Ok(())") < setup[started..].find(".on_window_event"));
        let actions = include_str!("actions.rs");
        let outside = &actions[actions.find("pub fn show_main_from_outside(").unwrap()..];
        let gate = outside.find("if !ready_or_queue(&OUTSIDE, args) || app.try_state::<crate::AppState>().is_none() {").expect("gated");
        assert!(gate < outside.find("handle_links(app, args)").unwrap() && gate < outside.find(".state::<crate::AppState>()").unwrap());
        assert!(lib.contains("tauri_plugin_single_instance::init(|app, argv, _cwd| actions::show_main_from_outside(app, &argv))"));
    }
}

#[cfg(test)]
mod streaming_usage_tests {
    fn code() -> &'static str {
        include_str!("actions.rs").split("\n#[cfg(test)]\nmod ").next().unwrap()
    }

    fn body<'a>(code: &'a str, start: &str) -> &'a str {
        let from = &code[code.find(start).unwrap_or_else(|| panic!("{start}"))..];
        &from[..from.find("\n}\n").unwrap()]
    }

    #[test]
    fn a_run_a_crash_cut_short_is_queued_at_start_and_a_final_report_drops_its_checkpoint_in_one_step() {
        // API 2.0.0-bx: leftover checkpoints go to usage.json under the queue lock, before the worker first drains it.
        let code = code();
        let worker = body(code, "pub fn spawn_upload_worker(");
        let lock = worker.find("let _guard = state.queue_lock.lock()").expect("the queue lock");
        let recover = worker.find("recover_usage_checkpoints(&state.data_dir, crate::owner::current(&state.data_dir, server.as_deref()).as_ref());").expect("at start, for the account signed in");
        let drains = worker.find("run_upload_cycle(&app).await;").expect("the first drain");
        assert!(lock < recover && recover < drains, "{worker}");
        let recovers = body(code, "fn recover_usage_checkpoints(");
        assert!(recovers.contains("StreamingCheckpoints::this_start()"), "never a run of this start, still streaming");
        // The final report and the drop of its checkpoint, under one lock, for the account read under it; a checkpoint
        // under the same lock.
        let queue = body(code, "pub fn queue_usage_report(");
        let held = queue.find("queue_lock.lock()").unwrap();
        let current = queue.find("let now = state.signed_in_locked();").expect("the sign-in here now");
        let whose = queue.find("crate::owner::whose(sign_in, &now, state.ended_as(sign_in.number).as_ref());").expect("whose it is");
        let finish = queue.find("finish_report(&state.data_dir, report, owner.as_ref(), now.owner.as_ref(), switched)?").unwrap();
        assert!(held < current && current < whose && whose < finish, "{queue}");
        let keep = body(code, "pub fn keep_usage_checkpoint(");
        assert!(keep.find("queue_lock.lock()") < keep.find("keep_checkpoint(") && keep.contains("StreamingCheckpoints::this_start()"), "{keep}");
        // Each step carries the account its token was asked for as; the sink never reads who is signed in later.
        let sink = body(code, "pub fn usage_sink(");
        assert!(sink.contains("UsageStep::Checkpoint(report, sign_in) => keep_usage_checkpoint(&app, report, &sign_in)"), "{sink}");
        assert!(sink.contains("UsageStep::Final(report, sign_in) => queue_usage_report(&app, report, &sign_in)"), "{sink}");
        assert!(!sink.contains("owner()"), "{sink}");
    }
}

#[cfg(test)]
mod call_end_tests {
    fn code() -> &'static str {
        include_str!("actions.rs").split("\n#[cfg(test)]\nmod ").next().unwrap()
    }

    fn body<'a>(code: &'a str, start: &str) -> &'a str {
        let from = &code[code.find(start).unwrap_or_else(|| panic!("{start}"))..];
        &from[..from.find("\n}\n").unwrap()]
    }

    #[test]
    fn the_end_of_a_call_is_queued_only_in_decide_finished_after_the_deletes_and_before_the_card() {
        // Contract 2.0.0-z: one place queues it, after a silent or skipped recording went (its DELETE instead), not for
        // one kept at once, and before the card shows or the choice is applied.
        let code = code();
        assert_eq!(code.matches("note_call_end(app,").count(), 1, "one call site");
        let decide = body(code, "fn decide_finished(");
        let end = decide.find("note_call_end(app, &finished, decision.server_session_id().or(late.as_deref()), started.as_ref());").expect("in decide_finished");
        assert!(decide.find("if silent {").unwrap() < end && decide.find("return skip_finished(").unwrap() < end, "after the silent and skipped returns");
        assert!(decide[..end].contains("if !matches!(outcome, Outcome::KeepNow { .. }) {"), "not for one kept at once");
        for later in ["surfaces(&state).arrive(", "files.add(decision)?;", "Outcome::KeepNow { transcribe } => return keep_decision_as(", "show_or_group(app, done);"] {
            assert!(end < decide.find(later).unwrap_or_else(|| panic!("{later}")), "before {later}");
        }
        // Never in the stop paths themselves: Stop and delete and the quit reach it only through decide_finished.
        for stop in ["pub async fn stop_and_delete(", "pub async fn stop_recording(", "pub async fn stop_recording_for_quit("] {
            let path = body(code, stop);
            assert!(!path.contains("note_call_end") && !path.contains("queue_call_end"), "{stop}");
            assert!(path.contains("decide_finished(app, finished, session, provider, auto, "), "{stop}");
        }
        // Best-effort: its write failing is said in the log, never returned.
        let note = body(code, "fn note_call_end(");
        assert!(!note.contains("-> AppResult") && note.contains("if let Err(e) = queued {"), "{note}");
        assert!(note.contains("crate::owner::hold_end(&state.data_dir, owner, end)"), "another account's waits for it");
        // Whose the call is, told under the queue lock in the same step as its end is queued.
        let lock = note.find("let _guard = state.queue_lock.lock()").expect("under the lock");
        assert!(lock < note.find("let owner = recording_owner_locked(&state, started);").unwrap() && lock < note.find("None => push_call_end(&state.data_dir, end),").unwrap(), "{note}");
        assert!(!note.contains("queue_call_end("), "never a second lock: {note}");
    }
}

#[cfg(test)]
mod call_rules_tests {
    fn code() -> &'static str {
        include_str!("actions.rs").split("\n#[cfg(test)]\nmod ").next().unwrap()
    }

    fn body<'a>(code: &'a str, start: &str) -> &'a str {
        let from = &code[code.find(start).unwrap_or_else(|| panic!("{start}"))..];
        &from[..from.find("\n}\n").unwrap()]
    }

    #[test]
    fn a_call_follows_the_account_s_rules_while_the_flag_is_on() {
        // Contract 2.0.0-w, decisions 28 and 29: the policy decides how the call ends (tests/call_rules.rs tests it);
        // a contact's Don't record first, so such a call is never kept among the skipped; then short calls; then the
        // card or what is kept, by the account's After each call and When to ask. A pill choice stands.
        let code = code();
        let decide = body(code, "fn decide_finished(");
        let end = decide.find("Policy::of(&state).end_of_call(").expect("the policy decides");
        assert!(decide.contains("rules_apply: rules_apply(&state, &client_ref, auto),") && decide.contains("pill_chosen: pill.is_some(),"));
        let drop = decide.find("if end.drops || said_no {").expect("a contact's Don't record");
        let skip = decide.find("crate::skipped::reason(end.by_itself, mode, output.duration_ms, crate::app_life::goes_on::too_short(&client_ref, end.short_call_seconds),").expect("short calls by the policy, and never a part that a log-out cut");
        let outcome = decide.find("OutcomeInput { setting, ask_when,").expect("the account's After each call and When to ask");
        assert!(end < drop && drop < skip && skip < outcome);
        assert!(decide.contains("decision.auto = end.by_itself;"), "a card of a call the person started counts for nothing");
        assert!(!decide.contains("settings.after_call") && !decide.contains("settings.skip_calls_shorter_than_s") && !decide.contains("ask_when: settings.ask_when"));
        let caller = body(code, "pub fn set_recording_caller(");
        assert!(caller.contains(".stops_for_caller(&name, apply, chosen)"), "the same rule during the call as at its end");
        let start = body(code, "pub async fn start_call_recording_with(");
        assert!(start.contains("policy.after_each_call(&settings, Some(source_app)), policy.ask_when(&settings), auto"), "the start banner");
        let recovery = body(code, "pub fn after_recovery(");
        assert!(recovery.contains("let policy = crate::call_rules::Policy::of(&state);") && recovery.contains("policy.after(&state.settings(), None, \"\", true)"));
        assert!(recovery.contains("recovered_to_keep(cut_short, policy.follows_account(),"), "one the person started waits");
    }

    #[test]
    fn the_card_s_memory_sends_its_own_key_and_the_offer_is_only_for_a_call_recorded_by_itself() {
        // Contract 2.0.0-x: each write sends its one key (call_prefs::queue does nothing while the flag is off): the hint
        // where it is first shown, the streak and "Always do this?" where the card is answered.
        let code = code();
        let decide = body(code, "fn decide_finished(");
        // Never marked seen by the small card (UX-12), which has no room for it.
        assert!(decide.contains("if !settings.card_hint_seen && !crate::after_call_card::compact_now(app) && state.update_settings(|s| s.card_hint_seen = true).is_ok() {"));
        assert!(decide.contains("crate::call_prefs::queue(app, crate::call_prefs::HINT_SEEN, serde_json::Value::Bool(true));"));
        let answer = body(code, "pub fn card_answer(");
        assert!(answer.contains("crate::call_prefs::queue(app, crate::call_prefs::STREAK, crate::call_prefs::streak_to_wire(settings.card_streak));"));
        assert!(answer.contains("if offer.is_some() {\n                    crate::call_prefs::queue(app, crate::call_prefs::ALWAYS_OFFERED, serde_json::Value::Bool(true));"));
        // The offer of a rule (decision 28): counted only for a call recorded by itself while the account's rules decide
        // (decision.auto is false for one started by hand or from the chip), shown only without "Always do this?". Its
        // life on the confirmation is call_prefs::OfferSlot's (behaviour tests there); the window follows it.
        assert!(answer.contains("let rule_offer = if policy.follows_account() && decision.auto { offer_rule_for(&state, &decision, choice, offer.is_none()) } else { None };"));
        assert!(body(code, "pub fn refresh_after_call(").contains("follow_rule_offer(&app.state::<crate::AppState>());"));
        // Yes goes with the client of the sign-in the offer was made for, read together with its id, or not at all.
        let answered = body(code, "pub async fn call_rule_offer(");
        let read = answered.find("let Some((sign_in, api)) = crate::call_prefs::signed_in(&state) else { return Ok(()) };").expect("read together");
        let sent = answered.find("crate::commands::call_rule_save_with(app, &api, waiting.offer.rule())").expect("with that client");
        assert!(read < answered.find("if sign_in != waiting.sign_in {").unwrap() && read < sent);
        assert!(!answered.contains("state.api()"), "never a client read on its own");
    }
}

#[cfg(test)]
mod silence_tests {
    use super::{NO_SOUND, WITHHELD, input_withheld, silent_recording_message};
    use std::path::Path;

    fn wav(path: &Path, samples: &[i16]) {
        let spec = hound::WavSpec { channels: 1, sample_rate: 16_000, bits_per_sample: 16, sample_format: hound::SampleFormat::Int };
        let mut w = hound::WavWriter::create(path, spec).unwrap();
        for &s in samples {
            w.write_sample(s).unwrap();
        }
        w.finalize().unwrap();
    }

    // D-168: an unsigned build got only zeros from macOS for 3 s of a voice note, and said "check your microphone".
    #[test]
    fn exact_zeros_on_both_sides_for_over_a_second_mean_macos_withheld_the_input() {
        let dir = tempfile::tempdir().unwrap();
        let (mic, sys) = (dir.path().join("mic.wav"), dir.path().join("system.wav"));
        wav(&mic, &vec![0; 48_000]);
        wav(&sys, &vec![0; 48_000]);
        assert!(input_withheld(&mic, &sys));
        assert_eq!(silent_recording_message(true), WITHHELD);
        assert!(WITHHELD.contains("System Settings") && WITHHELD.contains("Microphone"));
    }

    #[test]
    fn a_real_quiet_microphone_or_a_moment_too_short_is_not_withheld() {
        let dir = tempfile::tempdir().unwrap();
        let (mic, sys) = (dir.path().join("mic.wav"), dir.path().join("system.wav"));
        // A muted microphone still has its noise floor: a few steps above zero.
        let noise: Vec<i16> = (0..48_000).map(|i| [0, 2, -1, 3, -2][i % 5]).collect();
        wav(&mic, &noise);
        wav(&sys, &vec![0; 48_000]);
        assert!(!input_withheld(&mic, &sys));
        // Started and stopped at once: too short to tell.
        wav(&mic, &vec![0; 4_000]);
        wav(&sys, &vec![0; 4_000]);
        assert!(!input_withheld(&mic, &sys));
        // No files: not withheld either (the plain message).
        assert!(!input_withheld(&dir.path().join("none.wav"), &sys));
        assert_eq!(silent_recording_message(false), NO_SOUND);
    }
}

#[cfg(test)]
mod small_card_tests {
    use super::applied_after;
    use crate::after_call::{CallChoice, DISCARD_SLACK};
    use chrono::{TimeZone, Utc};

    #[test]
    fn deleted_on_the_small_card_waits_its_eight_seconds_and_the_slack() {
        let now = Utc.with_ymd_and_hms(2026, 12, 11, 10, 0, 0).unwrap();
        let after = |seconds: u64, slack: bool| now + chrono::Duration::from_std(std::time::Duration::from_secs(seconds) + if slack { DISCARD_SLACK } else { std::time::Duration::ZERO }).unwrap();
        assert_eq!(applied_after(now, CallChoice::Delete, true), after(8, true), "Deleted · Undo for 8 s, its files a little later");
        let confirm = crate::after_call::CONFIRM_SECONDS;
        assert_eq!(applied_after(now, CallChoice::Delete, false), after(confirm, true), "the larger card keeps every confirmation's time");
        assert_eq!(applied_after(now, CallChoice::Transcribe, true), after(confirm, false), "Transcribing… too");
        assert_eq!(applied_after(now, CallChoice::Audio, true), after(confirm, false));
    }
}

#[cfg(test)]
mod pill_tests {
    fn code() -> &'static str {
        include_str!("actions.rs").split("\n#[cfg(test)]\nmod ").next().unwrap()
    }

    fn body<'a>(code: &'a str, start: &str) -> &'a str {
        let from = &code[code.find(start).unwrap_or_else(|| panic!("{start}"))..];
        &from[..from.find("\n}\n").unwrap()]
    }

    #[test]
    fn every_recording_start_is_logged_with_what_asked_for_it() {
        // Both starts end in on_recording_started, which writes the line.
        assert!(body(code(), "pub async fn start_call_recording_with(").contains("on_recording_started(app, &info);"));
        assert!(body(code(), "fn start_microphone_or_sound(").contains("on_recording_started(app, &info);"));
        let started = body(code(), "fn on_recording_started(");
        assert!(started.contains("crate::start_log::note(&state.data_dir, &crate::start_log::start_line(by, kind, &info.source_app, by_itself, &info.client_ref));"));
        assert!(body(code(), "pub async fn resume_recording(").contains("crate::start_log::resume_line(crate::start_log::current(), &info.client_ref)"));
        assert!(body(code(), "pub async fn on_shortcut(").contains("crate::start_log::by(crate::start_log::StartedBy::Shortcut, shortcut_action(app, action, pressed)).await;"));
        // Every way in names itself: a window's buttons, the menus, the Jump List, the taskbar's buttons, Live Assist.
        let commands = include_str!("commands.rs");
        for start in ["toggle_captions(&app)", "start_call_recording(&app, ", "toggle_voice_note(&app)", "record_now(&app)", "toggle_mic_note(&app)", "resume_recording(&app)"] {
            assert!(commands.contains(&format!("crate::start_log::by(crate::start_log::StartedBy::Press, crate::actions::{start}")), "{start}");
        }
        assert!(include_str!("tray.rs").contains("spawn(crate::start_log::by(crate::start_log::StartedBy::Menu, async move {"));
        assert!(include_str!("native_menu.rs").contains("crate::start_log::by_unless_named(crate::start_log::StartedBy::Menu, run_core(app, step)).await"));
        assert!(include_str!("taskbar.rs").contains("crate::start_log::by(crate::start_log::StartedBy::JumpList, crate::native_menu::picked(&app, &id))"));
        assert!(include_str!("thumbs.rs").contains("crate::start_log::by(crate::start_log::StartedBy::Press, crate::native_menu::picked(&app, &item))"));
        // Signing out takes the log with the account's other traces.
        let unpair = &commands[commands.find("pub async fn unpair(app: AppHandle)").unwrap()..];
        let unpair = &unpair[..unpair.find("\n}\n").unwrap()];
        assert!(unpair.contains("crate::call_rules::clear(&state.data_dir);\n    crate::start_log::forget(&state.data_dir);"));
        assert!(include_str!("assist/live.rs").contains("crate::start_log::by(crate::start_log::StartedBy::LiveAssist, crate::actions::start_call_recording_with(app, source, false, true))"), "never a start by itself");
    }

    #[test]
    fn no_sound_of_a_call_is_taken_before_the_call_window_has_its_yes() {
        let start = body(code(), "pub async fn start_call_recording_with(");
        let place = |what: &str| start.find(what).unwrap_or_else(|| panic!("{what}"));
        let gate = place("crate::said_yes::gate::before_start(app, source_app, auto, captions)?;");
        // A call that could not start anyway never asks.
        for refuses in ["state.is_paired()", "state.viewer_refusal()", "recording_blocked(", "state.updates.is_installing()", "checked_permissions("] {
            assert!(place(refuses) < gate, "{refuses}");
        }
        // While it waits a voice note goes on, no microphone and no sound of the computer opens, and nothing listens.
        for takes in ["stop_note_for_call(app).await", "state.capture.start(", "on_recording_started(app, &info);", "help_on_every_call(", "start_captions(app).await"] {
            assert!(gate < place(takes), "{takes}");
        }
        // A no that came while the capture started: the recording goes before anything shows it, hears it or sends it.
        let began = place("if !crate::said_yes::gate::began(app, &info.client_ref) {");
        let gone = place("stop_for_contact_rule(app, info.client_ref).await;\n        return Err(AppError::WaitsForYes);");
        assert!(place("bind_recording(&state, &info.client_ref);") < began, "deleted for the account it started in");
        assert!(began < gone && gone < place("on_recording_started(app, &info);"));
        assert!(start[began..gone].contains("keep_note_without_its_call(app, note);"), "the note before it is kept");
        assert!(body(code(), "fn keep_note_without_its_call(").contains("spawn(finish_note_for_call(app.clone(), note))"));
        // There is no other way to record a call.
        let mut starts = Vec::new();
        let mut folders = vec![std::path::PathBuf::from(concat!(env!("CARGO_MANIFEST_DIR"), "/src"))];
        while let Some(folder) = folders.pop() {
            for entry in std::fs::read_dir(folder).unwrap().map(|entry| entry.unwrap().path()) {
                if entry.is_dir() {
                    folders.push(entry);
                } else if entry.extension().is_some_and(|end| end == "rs") {
                    let text = std::fs::read_to_string(&entry).unwrap();
                    let product = text.split("\n#[cfg(test)]\nmod ").next().unwrap();
                    starts.extend(product.lines().filter(|line| line.contains("capture.start(")).map(|line| line.trim().to_string()));
                }
            }
        }
        starts.sort();
        assert_eq!(starts.len(), 2, "a new start of a capture needs the gate, or its reason here: {starts:?}");
        assert!(starts[0].contains("mode, source_app, recording_project(&state)"), "a note or the room, on the microphone: {starts:?}");
        assert!(starts[1].contains("RecordingMode::Call, source_app, client_id"), "{starts:?}");
        // Whatever ends a recording ends its yes, and "Someone said no" says itself what happened.
        assert!(body(code(), "fn recording_over(").contains("crate::said_yes::gate::recording_over(app);"));
        assert!(body(code(), "fn drop_for_rule(").contains("if let Some(text) = crate::said_yes::gate::deleted_notice(client_ref, crate::call_rules::STOPPED_TEXT) {\n        crate::refusal::say(app, text,"));
    }

    #[test]
    fn a_no_while_the_files_are_being_finished_marks_them_and_they_are_never_kept() {
        let stop = body(code(), "async fn stop_for_contact_rule(");
        let place = |what: &str| stop.find(what).unwrap_or_else(|| panic!("{what}"));
        // The capture has let go of it, and `decide_finished` has not come yet.
        let over = place("if !runs && !crate::said_yes::gate::goes(&client_ref) {\n        return;");
        let left = place("if !runs {\n        return;");
        for done in ["crate::call_rules::mark_dropped(", "crate::assist::live::end_without_last_turns(app, Some(client_ref.as_str()));", "crate::translate::stop(app);"] {
            assert!(over < place(done) && place(done) < left, "{done}");
        }
        assert!(left < place("end_capture(app).await"), "a call that began since runs on");
        assert!(place("end_capture(app).await") < place(".end_failed_stop(&client_ref);"), "a session that opened before a stop that failed goes too");
        // Asked once, and before anything is stored, sent or shown.
        let decide = body(code(), "fn decide_finished(");
        let place = |what: &str| decide.find(what).unwrap_or_else(|| panic!("{what}"));
        assert_eq!(code().matches("said_yes::gate::decided(").count(), 2, "here, and where the files could not be finished");
        let keep = body(code(), "fn keep_unfinished(");
        let place_in_keep = |what: &str| keep.find(what).unwrap_or_else(|| panic!("{what}"));
        let gone = place_in_keep("if crate::said_yes::gate::decided(client_ref) {");
        let dropped = place_in_keep("drop_for_rule(app, &dir, client_ref, &sessions,");
        assert!(gone < place_in_keep(".end_failed_stop(client_ref);") && place_in_keep(".end_failed_stop(client_ref);") < dropped, "with every session it has on the server");
        assert!(gone < place_in_keep("crate::recovery::recover_now("), "it is never recovered");
        assert!(body(code(), "pub async fn stop_recording(").contains("keep_unfinished(app, r) || crate::said_yes::gate::goes(r)"), "and that is no error");
        let asked = place("let said_no = crate::said_yes::gate::decided(&client_ref);");
        let gone = place("if end.drops || said_no {");
        assert!(decide[gone..].find("drop_for_rule(app, ").unwrap() < decide[gone..].find("return Ok(false);").unwrap());
        for later in ["return skip_finished(", "note_call_end(app,", "files.add(decision)?;", "Outcome::KeepNow { transcribe } => return keep_decision_as("] {
            assert!(asked < gone && gone < place(later), "{later}");
        }
        assert!(!decide[..gone].contains("files.add(") && !decide[..gone].contains("note_call_end("));
    }

    #[test]
    fn a_recording_started_by_itself_that_hears_nothing_at_all_is_stopped_by_the_ticker() {
        let ticker = body(code(), "fn start_ticker(");
        let check = ticker.find("crate::call_guard::ends_for_no_sound(rules_apply(&state, &info.client_ref, state.auto_started.load(Ordering::SeqCst)), silent, sends)").expect("looked at every second");
        let stop = ticker[check..].find("stop_recording(&app, true).await").expect("stopped as auto mode stops a call");
        let before = &ticker[check..check + stop];
        assert!(before.contains("state.capture.note(crate::call_guard::NO_SOUND_STOP_NOTE);"), "the recording's notes say why");
        assert!(before.contains("crate::start_log::stop_line(silent.unwrap_or(0), &info.client_ref)"), "and the start log");
        assert!(ticker.find("state.capture.recorder_stopped()").unwrap() < check, "a writer that stopped by itself is kept first");
        assert!(ticker.find("take_device_notices(&app);").unwrap() < check, "with the devices as they are now");
        // Where silence sends packets, counted without time asleep.
        assert!(ticker.contains("let silent = quiet.tick(Instant::now(), watched.map(|(ms, _)| ms), sends);"), "a microphone back counts from its return");
        assert!(ticker.contains("crate::call_guard::sends_in_silence(cfg!(target_os = \"macos\"), watched.is_some_and(|(_, streams)| streams.mic), mic_lost, mic_missing)"));
    }

    #[test]
    fn the_pill_closes_with_the_recording_even_when_its_files_could_not_be_finished() {
        // A capture whose writer failed returned from `capture.stop()` before the pill was told to close: its window
        // stayed asked for, with nothing recording.
        assert!(body(code(), "async fn end_capture(").contains("end_capture_with(app, PillAfter::Close).await"), "Stop, Stop and delete, Quit and the rest close it");
        let end = body(code(), "async fn end_capture_with(");
        let stop = end.find("state.capture.stop()").expect("the capture stops here");
        let close = end.find("recording_over(app, pill);").expect("the recording is over here, whatever the stop answered");
        assert!(stop < close, "after the capture");
        assert!(!end[stop..close].contains("?;") && !end[stop..close].contains("return "), "nothing returns between the stop and the close");
        let over = body(code(), "fn recording_over(");
        assert!(over.contains("if pill == PillAfter::Close {\n        crate::overlay::set_pill_visible(app, false);"), "the pill closes here");
    }

    #[test]
    fn every_recording_start_ends_a_practice_once_its_capture_runs() {
        // V23-08: practice hears the microphone alone; a call's start and Record now's both end it, right after the
        // capture started (a practice starting meanwhile then finds the recording and refuses).
        for name in ["pub async fn start_call_recording_with(", "fn start_microphone_or_sound("] {
            let start = body(code(), name);
            let capture = start.find("state.capture.start(").unwrap_or_else(|| panic!("{name}"));
            let ends = start.find("crate::assist::live::end_practice(app);").unwrap_or_else(|| panic!("{name} ends a practice"));
            assert!(capture < ends, "{name}: after the capture started");
            assert!(ends < start.find("*state.recording_missing.lock()").unwrap(), "{name}: before anything else of the recording");
        }
        // Its end leaves the recording that ended it alone (assist::live::at_end_of).
        assert!(include_str!("assist/live.rs").contains("let plan = at_end_of(&taken, running.as_deref());"));
    }

    #[test]
    fn nothing_records_a_call_that_is_read_only_and_whatever_records_ends_one() {
        // Before anything else of the start: a call that is read only is not recorded, whoever asks (`read_only`).
        let code = code();
        // A call's start says as well that it began nothing.
        for (name, nothing) in [("pub async fn start_call_recording_with(", "Ok(false)"), ("fn start_microphone_or_sound(", "Ok(())")] {
            let start = body(code, name);
            let gate = start.find(&format!("if !crate::read_only::app::may_record(app) {{\n        return {nothing};\n    }}")).unwrap_or_else(|| panic!("{name} asks"));
            assert!(gate < start.find("let state = app.state::<crate::AppState>();").unwrap(), "{name}: first");
            // One chosen at the same moment has either seen the capture or is ended here.
            let capture = start.find("state.capture.start(").unwrap();
            let ends = start.find("crate::read_only::app::end(app);").unwrap_or_else(|| panic!("{name} ends it"));
            assert!(capture < ends && ends < start.find("bind_recording(").unwrap(), "{name}: once the capture runs");
        }
        assert_eq!(code.matches("state.capture.start(").count(), 2, "no other way to record");
        // Chosen, or a no said, while the computer still opens its sound: that start is over, and whoever pressed gets no error for it.
        let call = body(code, "pub async fn start_call_recording_with(");
        let taken = call.find("let is_taken_back = || !crate::said_yes::gate::still_agreed() || crate::read_only::app::is_on(app);").unwrap();
        let goes_on = call.find("let goes_on = || !is_taken_back() && ").unwrap();
        let begins = call.find("waits, &goes_on)").unwrap();
        assert!(taken < goes_on && goes_on < begins);
        assert!(call[begins..].contains("if !crate::said_yes::gate::still_agreed() {\n                    return Err(AppError::WaitsForYes);\n                }\n                return if crate::read_only::app::is_on(app) { Ok(false) } else { Err(why_not(e, is_stopped())) };"));
        let note = body(code, "fn start_microphone_or_sound(");
        assert!(note.contains("Some(BY_HAND_WAITS), &|| !is_read() && !is_stopped())") && note.contains("Err(_) if is_read() => None,"));
        // And what the start asks the computer before that has an end too.
        assert!(body(code, "fn checked_permissions(").contains("let Some(now) = state.permissions_in_time() else { return Ok(Vec::new()) };"));
        assert!(include_str!("lib.rs").contains("audio::in_time::allowed(permissions::read).map(|read| self.take_permissions(read))"));
        // Nothing says "recording" when nothing records.
        assert!(body(code, "pub async fn record_now(").contains("if state.capture.is_recording()\n        && let Some(notice) = "));
        assert!(body(code, "pub async fn start_backup(").contains("Ok(()) if !state.capture.is_recording() => {}"));
        assert!(include_str!("assist/live.rs").contains("if !state.capture.is_recording() && crate::read_only::app::is_on(app) {\n            return Err(start_stopped());"));
        // It ends with the app, the sign-in, the switch and its window.
        let quit = body(code, "pub async fn save_before_quit(");
        assert!(quit.contains("crate::read_only::app::end(app);"));
        let commands = include_str!("commands.rs");
        let out = body(commands, "pub async fn unpair(");
        assert!(out.find("crate::read_only::app::end(&app);").unwrap() < out.find("state.token_store.sign_out(").unwrap(), "with the token it was opened with");
        let new = body(commands, "async fn adopt_registration(");
        assert!(new.find("crate::read_only::app::end(app);").unwrap() < new.find("*state.token.lock().unwrap() = Some(registered.token);").unwrap());
        assert!(include_str!("ui_flags.rs").contains("crate::read_only::app::follow_flag(app, flags.is_on(crate::read_only::app::FLAG));"));
        assert!(include_str!("overlay/call/mod.rs").contains("            if !stands() {\n                crate::read_only::app::window_gone(&app);"));
        // "Your voice" and "Their voice" are off in it as in a recording, also for Live translation.
        let madad = include_str!("madad/mod.rs");
        assert!(body(madad, "pub fn madad_voice(").contains("|| crate::read_only::app::mute(window.app_handle(), side, off);"));
        assert!(body(madad, "fn voices_off(").contains("crate::read_only::app::muted(app)"));
        assert!(include_str!("translate/mod.rs").contains("crate::madad::their_voice_off(app)"));
        // What the last run left is known before anything can record, also from the Jump List.
        let lib = include_str!("lib.rs");
        let set_up = lib.find("read_only::app::set_up(&handle);").expect("set up");
        assert!(set_up < lib.find("taskbar::run_jump_task(").unwrap() && set_up < lib.find("detect::spawn_auto_mode(").unwrap());
        assert!(lib.contains("read_only::app::read_only,"), "the window's command");
    }

    #[test]
    fn a_call_starting_during_a_voice_note_starts_at_once_and_the_note_is_kept_while_it_records() {
        let start = body(code(), "pub async fn start_call_recording_with(");
        assert!(start.contains("crate::overlay::pill_life::call_start(state.capture.info().map(|i| i.mode))"), "one recording at a time");
        let stop = start.find("stop_note_for_call(app).await").expect("the note's capture stops");
        assert!(start.find("checked_permissions(").unwrap() < stop, "a call that can't start leaves the note recording");
        let call = start.find("state.capture.start(").unwrap();
        assert!(stop < call, "one capture at a time");
        // None of the call is lost: nothing of the note is waited for before its capture starts (its captions' last
        // turns, its files, its keeping).
        for wait in ["wait_closed", ".finish()", "decide_finished(", "capture.stop()", "save_note_for_call("] {
            assert!(!start[..call].contains(wait), "{wait} before the call starts");
        }
        let note = body(code(), "async fn stop_note_for_call(");
        assert!(note.contains("state.capture.detach()"), "the note's capture stops now; its writer finishes by itself");
        for wait in ["wait_closed", ".finish()", "decide_finished(", "capture.stop()"] {
            assert!(!note.contains(wait), "{wait} while the call waits");
        }
        assert!(note.contains("recording_over(app, PillAfter::Stay)"), "the pill stays up for the call");
        // The note is kept once the call records, in the background; a call that could not start keeps it too.
        let started = start.find("on_recording_started(app, &info);").unwrap();
        let kept = start.rfind("tauri::async_runtime::spawn(finish_note_for_call(").expect("kept in the background");
        assert!(started < kept, "after the call has started");
        assert!(start[call..started].contains("tauri::async_runtime::spawn(finish_note_for_call(app.clone(), note))"), "a call that could not start");
        let finish = body(code(), "async fn finish_note_for_call(");
        assert!(finish.contains("decide_finished(&app, finished, note.session, note.provider, note.auto, false, None)"), "kept as Stop keeps it, without a card");
        assert!(finish.contains("crate::overlay::pill_life::saved_notice("), "the same pill says the note was saved");
        assert!(finish.contains("keep_unfinished(&app, &client_ref)"), "one whose files could not be finished waits as recovered");
        let forgot = finish.find(".forget(&client_ref)").expect("its lines go with it");
        assert!(finish.find("decide_finished(").unwrap() < forgot, "the note keeps its own lines");
        assert!(forgot < finish.find("start_captions_or_on_resume(&app)").unwrap(), "the call's captions start without them");
        // Stop is the same two steps, one after the other.
        assert!(include_str!("audio/mod.rs").contains("self.detach().map(Stopping::finish).transpose()"));
    }

    #[test]
    fn a_recording_is_begun_once_also_when_two_starts_waited_for_the_computer() {
        // The one that was second leaves before anything of a beginning: whose recording it is, its clock, its captions, its notice.
        let start = body(code(), "pub async fn start_call_recording_with(");
        let second = start.find("Ok(None) => {").unwrap();
        for step in ["bind_recording(", "state.auto_started.store(", "recording_started_at", "on_recording_started(", "help_on_every_call(", "start_captions(app)"] {
            assert!(second < start.find(step).unwrap(), "{step}");
        }
        assert!(start.contains("let waits = (!auto).then_some(BY_HAND_WAITS);"), "a start by itself ends with its call");
        // What was first can be a note: then the call saves it and begins all the same, and only once more.
        let after_note = start.find("Ok(None) if note.is_none() && goes_on() && state.capture.info().is_some_and(|i| i.mode != RecordingMode::Call) => switch = true,").unwrap();
        assert!(start.find("let info = loop {").unwrap() < start.find("note = stop_note_for_call(app).await;").unwrap() && after_note < second);
        let room = body(code(), "fn start_microphone_or_sound(");
        assert!(room.find("else { return Ok(()) };").unwrap() < room.find("bind_recording(").unwrap());
        // The watchdog never starts beside a start that still waits, and is not used up by it.
        assert!(body(code(), "pub async fn start_backup(").contains("if state.capture.is_recording() || state.capture.is_opening() {\n        return;"));
        assert!(include_str!("detect/mod.rs").contains("let backup = if is_opening { None } else { lock(&detect.watchdog).tick(now_ms, detected, recording) };"));
        // Call Assistant that could not start takes back only a recording of its own.
        assert!(include_str!("assist/live.rs").contains("attempt.started_recording = state.capture.info().filter(|_| is_ours).map(|i| i.client_ref);"));
    }

    #[test]
    fn the_end_of_a_call_ends_its_start_while_that_still_waits_for_the_computer() {
        // The first call on a fresh Mac: its question stands on the screen, the call ends, and somebody allows it an hour later.
        let start = body(code(), "pub async fn start_call_recording_with(");
        let [opens, asks, known, over] = ["let opening = auto.then(|| OpensByItself::now(&state.opening_by_itself));", "state.capture.start(", "state.auto_started.store(auto, Ordering::SeqCst);", "drop(opening);"]
            .map(|step| start.find(step).unwrap_or_else(|| panic!("{step}")));
        assert!(opens < asks && asks < known && known < over, "never a moment in which the end of the call does not know whose recording it is");
        // Kept from before the note is stopped, over both beginnings, and asked by each of them.
        assert!(opens < start.find("let info = loop {").unwrap() && start.contains("client_id.clone(), waits, &goes_on)"));
        assert!(start.contains("let goes_on = || !is_taken_back() && !is_stopped() && opening.as_ref().is_none_or(OpensByItself::goes_on);"));
        // The person's Stop counts from the first step of a start on: it may wait for seconds before it comes to its devices.
        for (start, waits) in [("pub async fn start_call_recording_with(", vec!["begins_beside(app);", "checked_permissions(", "stop_note_for_call(app).await", "state.capture.start("]), ("fn start_microphone_or_sound(", vec!["begins_beside(app);", "checked_permissions(", "state.capture.start("])] {
            let start = body(code(), start);
            let counts = start.find("let state = app.state::<crate::AppState>();\n    let is_stopped = state.capture.is_stopped();\n").unwrap_or_else(|| panic!("{start}"));
            assert!(waits.iter().all(|waits| counts < start.find(waits).unwrap()), "{waits:?}");
        }
        let stop = body(code(), "pub async fn stop_recording(");
        assert!(stop.contains("if from_auto && !opens && !state.auto_started.load(Ordering::SeqCst) {\n        return Ok(());"), "one that the person started goes on");
        // The end of the call never stops the note that the person began, and is known before anything is looked at.
        let [over, waits, note, pressed, ends] = ["state.opening_by_itself.call_is_over();", "let opens = state.opening_by_itself.waits();", "if from_auto && in_sight(&state).is_some_and(|i| i.mode != RecordingMode::Call) {\n        return Ok(());", "press(&state, Press::Stop, None)", "end_capture(app).await"]
            .map(|step| stop.find(step).unwrap_or_else(|| panic!("{step}")));
        assert!(over < waits && waits < note && note < pressed && pressed < ends, "and no Stop is noted on that note");
        assert!(note < stop.find("state.capture.stop_pressed();").unwrap(), "nor does it end anything then");
        assert!(stop.contains("let auto = opens || state.auto_started.load(Ordering::SeqCst);"));
        // Two can wait at a time (the watchdog's second try): when one of them is through, the other one still waits.
        let all = super::StartsByItself::default();
        let first = super::OpensByItself::now(&all);
        drop(super::OpensByItself::now(&all));
        assert!(all.waits() && first.goes_on());
        // The call ends, in whatever moment: this start is not wanted any more, and that of the next call is.
        all.call_is_over();
        let next = super::OpensByItself::now(&all);
        assert!(!first.goes_on() && next.goes_on());
        drop(first);
        assert!(all.waits());
        drop(next);
        assert!(!all.waits());
        // Pause ends a resume that still opens.
        assert!(body(code(), "pub async fn pause_recording(").contains("if state.capture.is_paused() {\n        return state.capture.pause();"));
    }

    /// A call takes the place of a note and waits for the computer, and the note's pill still stands with its menu. What the person
    /// presses there finds a note that is being finished, and has to end the start of the call all the same.
    #[test]
    fn whatever_ends_a_recording_for_the_person_ends_a_start_that_waits_before_it_looks_what_runs() {
        // In one breath, the start first: one that gets through before is seen as what runs, and none gets through after it.
        for (way, steps) in [
            ("pub async fn stop_recording(", "    if !from_auto {\n        state.capture.stop_pressed();\n    }\n    let pressed = press(&state, Press::Stop, None);\n    if pressed == Pressed::Finishes {\n        return Ok(());"),
            ("pub async fn stop_and_delete(", "    state.capture.stop_pressed();\n    let running = match press(&state, Press::Delete, None) {"),
            // By name it means that one recording, and no start beside it.
            ("pub async fn cancel_recording(", "    if expected.is_none() {\n        state.capture.stop_pressed();\n    }\n    let running = match press(&state, Press::Discard, expected) {"),
            ("pub async fn save_before_quit(", "            state.capture.stop_pressed();\n            if state.capture.is_recording() {"),
        ] {
            assert!(body(code(), way).contains(steps), "{way}");
        }
        assert!(include_str!("native_menu.rs").contains("            state.capture.stop_pressed();\n            match crate::actions::press(&state, crate::pending::Press::Stop, None) {"));
        assert!(!code().split("mod pill_tests").next().unwrap().contains(".end_opening()"), "that one is for a pause and for a note that a call ends");
    }

    #[test]
    fn a_start_that_the_person_stopped_says_so_and_not_that_the_computer_gave_no_answer() {
        let no_answer = || crate::audio::refused(crate::audio::types::CaptureError::NoAnswer);
        assert_eq!(super::why_not(no_answer(), true).to_string(), crate::words::tr(crate::permissions::STOPPED_FIRST));
        assert_eq!(super::why_not(no_answer(), false).to_string(), crate::words::tr(crate::permissions::NOTHING_OPENED));
        // Both starts say it, after what the person chose in the call window.
        assert!(body(code(), "pub async fn start_call_recording_with(").contains("return if crate::read_only::app::is_on(app) { Ok(false) } else { Err(why_not(e, is_stopped())) };"));
        assert!(body(code(), "fn start_microphone_or_sound(").contains("Err(_) if is_read() => None,\n        started => started.map_err(|e| why_not(e, is_stopped()))?,"));
    }

    #[test]
    fn captions_pressed_while_a_note_is_kept_for_a_call_stay_the_call_s_and_never_start_twice() {
        // The call's captions wait for the note's last turns. CC pressed in that gap starts them at once: the note then
        // waits for its own sockets only, keeps only its own turns, wipes none of the call's, and no second session starts.
        let note = body(code(), "async fn stop_note_for_call(");
        assert!(note.contains("state.live.stop_run()"), "its own run, to wait for");
        assert!(note.contains("CaptionEvent::Clear"), "the call's captions window starts empty");
        let finish = body(code(), "async fn finish_note_for_call(");
        assert!(!finish.contains("clear_captions(") && !finish.contains(".clear()"), "never cleared once the call records");
        assert!(!finish.contains("state.live.wait_closed("), "never waits on the call's captions");
        assert!(finish.contains("closing.wait(Duration::from_secs(3)).await"), "its own last turns");
        let wait = finish.find("closing.wait(").unwrap();
        assert!(wait < finish.find("decide_finished(").unwrap(), "in before it is kept");
        let want = finish.find("call_captions_after_note(").expect("asked once the note is kept");
        assert!(finish.find(".forget(&client_ref)").unwrap() < want && want < finish.find("start_captions_or_on_resume(&app)").unwrap());
        assert!(finish.contains("state.live.is_live()"), "not on a live service");
        assert!(finish.contains("captions_for_call") && finish.contains(".take()"), "once, for the call that asked");
        // A call whose captions stand in the call window gets no second window for them; everything else has it as before.
        let start = body(code(), "async fn start_captions_or_on_resume(");
        assert!(start.contains("if !(crate::overlay::call::has_captions() && state.capture.info().is_some_and(|i| i.mode == RecordingMode::Call)) {\n        set_overlay_visible(app, OVERLAY, true);\n    }"), "{start}");
        // The person's own captions choice since the switch wins, from every control (the shortcut, the tray, the
        // captions window, Live Assist): starting or stopping captions takes the call's request.
        for control in ["async fn start_captions_or_on_resume(", "pub fn stop_captions("] {
            assert!(body(code(), control).contains("state.captions_for_call.lock().unwrap_or_else(|p| p.into_inner()).take();"), "{control}");
        }
        // The call stops while the note is still being kept: only the call's own turns go, never the note's (they are
        // read when it is kept). Every way a recording ends forgets that recording's turns, and only those.
        for stop in ["pub async fn stop_recording(", "pub async fn stop_and_delete(", "pub async fn cancel_recording(", "async fn stop_for_contact_rule(", "async fn end_after_problem("] {
            let stop = body(code(), stop);
            assert!(!stop.contains("clear_captions("), "{stop}");
            assert!(stop.contains("forget_captions(app, "), "{stop}");
        }
        let forget = body(code(), "fn forget_captions(");
        assert!(forget.contains(".forget(") && !forget.contains(".clear()"), "its own turns only");
        assert!(forget.contains("CaptionEvent::Clear"), "the windows start empty for the next one");
        assert!(body(code(), "fn decide_finished(").contains(".segments_of(&client_ref)"), "a recording's own turns");
        // The one stream's run (PILL-05) tags its turns with the recording it opened for.
        let shared = include_str!("stt/shared.rs");
        let open_run = &shared[shared.find("async fn open_run(").unwrap()..];
        assert!(open_run[..open_run.find("\n}\n").unwrap()].contains("info.client_ref.clone()"), "turns are tagged with their recording");
    }

    #[test]
    fn the_call_s_captions_start_after_the_note_only_when_asked_for_that_call_and_none_run() {
        use super::{CallCaptions, call_captions_after_note};
        let after = |wanted, call, live| call_captions_after_note(wanted, call, live, false);
        assert_eq!(after(Some("call"), Some("call"), false), CallCaptions::Start);
        assert_eq!(after(Some("call"), Some("call"), true), CallCaptions::Not, "turned on meanwhile: never a second session");
        assert_eq!(after(None, Some("call"), false), CallCaptions::Not, "not asked, or the person turned them off meanwhile");
        assert_eq!(after(Some("call"), Some("next"), false), CallCaptions::Not, "another recording by now");
        assert_eq!(after(Some("call"), None, false), CallCaptions::Not, "nothing records");
        // The call was paused meanwhile: they start with its resume, and nothing is said now (no "Resume the recording").
        assert_eq!(call_captions_after_note(Some("call"), Some("call"), false, true), CallCaptions::OnResume);
        assert_eq!(call_captions_after_note(None, Some("call"), false, true), CallCaptions::Not);
        let finish = body(code(), "async fn finish_note_for_call(");
        let resume = &finish[finish.find("CallCaptions::OnResume =>").expect("paused")..];
        let resume = &resume[..resume.find("CallCaptions::Start =>").unwrap_or(resume.len())];
        assert!(resume.contains("captions_on_resume_of_call(&app).await"), "{resume}");
        assert!(!resume.contains("app:error") && !resume.contains("start_captions("), "nothing said, nothing started");
        let resume = body(code(), "async fn captions_on_resume_of_call(");
        assert!(resume.contains("state.captions_on_resume.store(true, Ordering::SeqCst)"), "{resume}");
        // Started here only when the call resumed meanwhile; paused again by then, left for the resume, unsaid.
        assert!(resume.find("!state.capture.is_paused()").unwrap() < resume.find("start_captions_or_on_resume(app)").unwrap(), "{resume}");
        assert!(resume.contains("&& let Err(e) = start_captions_or_on_resume(app).await\n    {\n        let _ = app.emit(\"app:error\""), "{resume}");
    }

    #[test]
    fn stop_and_delete_whose_files_could_not_be_finished_still_deletes_them_as_discard_does() {
        // Asked to be deleted, it must never come back as "Recovered after a problem" at the next start.
        let delete = body(code(), "pub async fn stop_and_delete(");
        assert!(!delete.contains("end_capture(app).await?"), "never returns before its files go");
        assert!(delete.contains("discard_unfinished(app, client_ref)"), "what was written goes, its sessions too");
        assert!(body(code(), "pub async fn cancel_recording(").contains("discard_unfinished(app, client_ref)"), "the same as Discard");
        let gone = body(code(), "fn discard_unfinished(");
        assert!(gone.contains(".end_failed_stop(client_ref);"), "the session its captions wrote into too, which only the failed stop had");
        assert!(gone.contains("pending::discard_recording_files(") && gone.contains("delete_sessions(&state, state.recording_sign_ins.of(client_ref).as_ref(), &sessions)"));
    }

    #[test]
    fn stop_and_delete_takes_its_own_delete_choice_once_the_recording_has_ended() {
        // The Delete kept before end_capture (so an automatic Live Assist start sees it declined) is taken once the
        // capture has ended, whatever end_capture said: no stale entry is left behind in the state.
        let delete = body(code(), "pub async fn stop_and_delete(");
        let ended = delete.find("let ended = end_capture(app).await;").expect("ends the capture");
        let taken = delete.find("take_call_choice(&state, client_ref)").expect("takes the kept Delete");
        assert!(ended < taken, "{delete}");
        assert!(taken < delete.find("match ended {").unwrap(), "taken before any early return: {delete}");
        assert!(delete.contains("Some(CallChoice::Delete)"), "the choice still goes to decide_finished");
    }

    #[test]
    fn a_note_kept_for_a_call_says_saved_only_when_it_was_kept() {
        // Nothing heard (deleted), or dropped by a rule, or skipped: no "Voice note saved".
        let decide = body(code(), "fn decide_finished(");
        assert!(decide.contains("-> AppResult<bool>"), "it says whether it kept it");
        assert!(!decide.contains("return Ok(());"), "every way out says which");
        assert!(decide.contains("return Ok(false);"), "gone");
        let finish = body(code(), "async fn finish_note_for_call(");
        assert!(finish.contains("Ok(kept) => kept,"), "the notice follows the answer");
        let saved = finish.find("if kept {").expect("said only when kept");
        assert!(saved < finish.find("\"pill:notice\"").unwrap());
    }

    #[test]
    fn stop_on_a_recording_that_heard_nothing_says_so_on_the_pill_unless_it_was_deleted_on_purpose() {
        // A voice note stopped with no sound once went without a word: the pill closed and the message went to a
        // window behind others or a notification turned off. The pill, still on screen as it closes, says it now.
        let decide = body(code(), "fn decide_finished(");
        let silent = &decide[decide.find("if silent {").unwrap()..decide.find("return Ok(false);").unwrap()];
        let on_purpose = silent.find("if pill != Some(CallChoice::Delete) && !said_no {").expect("not for Stop and delete, nor after a no");
        let said = silent
            .find("crate::lifecycle::emit(app, crate::overlay::PILL, \"pill:nothing\", crate::words::tr(crate::overlay::pill_life::nothing_recorded(withheld)));")
            .expect("{silent}");
        assert!(on_purpose < said, "{silent}");
        assert!(silent.contains("if interactive && !state.capture.is_recording() && !state.pill_hidden.load(Ordering::SeqCst) {"), "a pill the person hid stays hidden, a call's pill says nothing of the note it took over, and a recording that began beside these files is not the one that heard nothing");
        assert!(body(code(), "async fn finish_note_for_call(").contains("note.auto, false, None)"), "the note a call took over is not interactive");
        assert!(silent.contains("crate::refusal::say(app, silent_recording_message(withheld), crate::refusal::Asked::Other);"), "and the main window keeps the whole of it");
    }

    #[test]
    fn a_recording_in_the_room_a_call_took_over_is_said_saved_as_a_recording_in_the_window_s_language() {
        // REC-02: Record now's recording in the room is no voice note; an auto call that takes its pill says
        // "Recording saved" (Urdu in an Urdu window), and keeps it as Stop does, in its in-person mode.
        let finish = body(code(), "async fn finish_note_for_call(");
        let kind = finish.find("let saved = crate::overlay::pill_life::saved_notice(note.stopping.info().mode, &note.stopping.info().source_app);").expect("its own kind");
        assert!(kind < finish.find("let stopping = note.stopping;").unwrap(), "read before it is finished");
        assert!(finish.contains("crate::overlay::PILL, \"pill:notice\", crate::words::tr(saved)"), "{finish}");
        assert!(finish.contains("decide_finished(&app, finished, note.session, note.provider, note.auto, false, None)"), "kept as Stop keeps it");
    }

    #[test]
    fn record_now_s_recording_in_the_room_is_marked_so_a_crash_brings_it_back_as_one() {
        let start = body(code(), "fn start_microphone_or_sound(");
        let mark = start.find("if crate::call_guard::recording_mode(mode, source_app).is_some() {\n        crate::recovery::mark_in_person(").expect("marked in its folder");
        assert!(start.find("state.capture.start(").unwrap() < mark, "its folder is there by then: {start}");
    }

    #[test]
    fn quit_waits_for_a_note_still_being_kept_for_a_call() {
        // Quit while a call records and the note it took over is still being kept: the note is saved, not recovered.
        let start = body(code(), "pub async fn start_call_recording_with(");
        assert_eq!(start.matches("keep_note_finishing(&state, note_ref, tauri::async_runtime::spawn(finish_note_for_call(").count(), 2, "both ways it is kept");
        let quit = body(code(), "pub async fn save_before_quit(");
        assert!(quit.contains("while !notes_being_kept(&state).is_empty() {") && quit.contains(".await"), "every one waited for");
        assert!(quit.find("stop_recording_for_quit(").unwrap() < quit.find("notes_being_kept(").unwrap(), "the call first");
        // Within the quit's own limit: what the call's stop took comes off the notes' wait.
        assert!(quit.contains("tokio::time::timeout(note_wait(started.elapsed()), async {"), "{quit}");
        assert!(quit.find("let started = Instant::now();").unwrap() < quit.find("stop_recording_for_quit(").unwrap());
    }

    #[test]
    fn a_new_recording_never_wipes_the_turns_of_a_note_still_being_kept() {
        // The call stopped and a new recording starts (a call, a voice note) while the note the call took over is still
        // being kept: the windows empty, the buffer keeps that note's turns.
        for start in ["pub async fn start_call_recording_with(", "fn start_microphone_or_sound("] {
            assert!(body(code(), start).contains("clear_captions(app);"), "{start}");
        }
        // A voice note and Record now's recording in the room start through it (REC-02).
        assert!(body(code(), "async fn toggle_note(").contains("start_microphone_or_sound(app, mode, \"voice_note\")"));
        let clear = body(code(), "pub fn clear_captions(");
        assert!(!clear.contains(".clear()"), "{clear}");
        assert!(clear.contains(".keep_only(&still_read(&state))") && clear.contains("CaptionEvent::Clear"), "{clear}");
        assert!(body(code(), "fn still_read(").contains("let mut read = notes_being_kept(state);\n"));
        // Every note still being kept (a second call may take over again before the first note is kept): registered
        // when its capture is detached, until its keeping is done.
        let kept = body(code(), "pub fn notes_being_kept(");
        assert!(kept.contains("saves.retain(|(_, task)| task.as_ref().is_none_or(|task| !task.inner().is_finished()));"), "{kept}");
        let note = body(code(), "async fn stop_note_for_call(");
        let detach = note.find("let stopping = state.capture.detach();").unwrap();
        let registered = note.find("note_save_started(&state, &stopping.info().client_ref);").expect("registered at its detach");
        assert!(detach < registered, "{note}");
        let started = body(code(), "fn note_save_started(");
        assert!(started.contains(".push((client_ref.to_string(), None));"), "before its keeping runs");
        let keep = body(code(), "fn keep_note_finishing(");
        assert!(keep.contains("Some(save) => save.1 = Some(task),") && keep.contains("None => saves.push((client_ref, Some(task))),"), "{keep}");
    }

    #[test]
    fn the_note_s_captions_window_empties_once_its_capture_stopped() {
        // Its last turns before the capture stops are still its own to show; emptied after, the call's window starts
        // empty and the note's later turns are not shown (the takeover gap).
        let note = body(code(), "async fn stop_note_for_call(");
        let detach = note.find("state.capture.detach()").unwrap();
        assert!(detach < note.find("CaptionEvent::Clear").expect("emptied"), "{note}");
    }

    #[test]
    fn a_call_paused_while_its_note_was_kept_gets_its_captions_on_resume_without_a_word() {
        let finish = body(code(), "async fn finish_note_for_call(");
        let start = &finish[finish.find("CallCaptions::Start =>").unwrap()..];
        // Paused after the check: left for the resume, a distinct answer, and nothing said on that alone (an error that
        // happens to come while it is paused is still said).
        assert!(start.contains("if let Err(e) = start_captions_or_on_resume(&app).await {"), "{start}");
        assert!(!start.contains("is_paused()"), "never a second read of the pause: {start}");
        assert!(finish.contains("CallCaptions::OnResume => captions_on_resume_of_call(&app).await"), "{finish}");
        let resume = body(code(), "async fn captions_on_resume_of_call(");
        let stored = resume.find("state.captions_on_resume.store(true, Ordering::SeqCst)").expect("for its resume");
        // Resumed between the check and the flag (its resume read it unset): they start now.
        let again = resume.find("state.capture.is_paused()").expect("checked again after");
        let taken = resume.find("state.captions_on_resume.swap(false, Ordering::SeqCst)").expect("taken back once");
        assert!(stored < again && again < taken && taken < resume.find("start_captions_or_on_resume(app)").unwrap(), "{resume}");
        // start_captions itself answers a pause with its message; the call's own start sees the distinct answer.
        let start = body(code(), "pub async fn start_captions(");
        assert!(start.contains("CaptionsStart::OnResume => Err(AppError::msg(RESUME_FOR_CAPTIONS)),"), "{start}");
        let inner = body(code(), "async fn start_captions_or_on_resume(");
        let paused = &inner[inner.find("if state.capture.is_paused() {").expect("a pause")..];
        assert!(paused[..paused.find("\n    }").unwrap()].contains("return Ok(CaptionsStart::OnResume);"), "{inner}");
    }

    #[test]
    fn quit_waits_for_the_note_only_as_long_as_the_quit_s_limit_leaves() {
        use super::note_wait;
        use crate::app_life::SAVE_LIMIT;
        use std::time::Duration;
        assert_eq!(note_wait(Duration::ZERO), SAVE_LIMIT, "nothing was recording: the whole limit");
        assert_eq!(note_wait(Duration::from_secs(5)), SAVE_LIMIT - Duration::from_secs(5));
        assert_eq!(note_wait(SAVE_LIMIT + Duration::from_secs(1)), Duration::ZERO, "the call's stop took it all");
    }

    #[test]
    fn while_a_call_takes_over_from_a_note_the_pill_hears_of_the_switch_not_of_nothing_recording() {
        let commands = include_str!("commands.rs");
        let now = &commands[commands.find("pub fn recording_state_now(").unwrap()..];
        let now = &now[..now.find("\n}\n").unwrap()];
        assert!(now.contains("switching: info.is_none() && state.recording_switch.load("), "pill_check and recording_state say so");
        assert!(body(code(), "pub fn close_orphan_pill(").contains("state.recording_switch.load("), "its pill is no orphan meanwhile");
        assert!(body(code(), "pub fn emit_recording_state(").contains("recording_switch.load("), "no \"nothing records\" is sent");
    }

    #[test]
    fn a_language_that_changes_in_a_recording_is_marked_where_it_begins_with_the_one_before_it() {
        let mark = |at_ms: u64, language: Option<&str>| crate::net::models::LanguageMarkDto { at_ms, language: language.map(str::to_string) };
        let of = |language: &str| Some(language.to_string());
        let mut marks = Some(("another".to_string(), vec![mark(0, None)]));
        // The captions moved to Arabic at 61.5 s; that was only known some seconds later.
        super::mark_language(&mut marks, "rec", of("en"), of("ar"), 61_500);
        assert_eq!(marks, Some(("rec".into(), vec![mark(0, Some("en")), mark(61_500, Some("ar"))])));
        super::mark_language(&mut marks, "rec", of("ar"), None, 90_000);
        assert_eq!(marks.as_ref().unwrap().1[2..], [mark(90_000, None)]);
        // One that begins before a mark takes its place: the marks only go forward.
        super::mark_language(&mut marks, "rec", None, of("ur"), 80_000);
        assert_eq!(marks.unwrap().1, [mark(0, Some("en")), mark(61_500, Some("ar")), mark(80_000, Some("ur"))]);
    }

    #[test]
    fn a_heard_language_is_no_order_for_the_transcript_and_ends_the_one_that_was_not_true_any_more() {
        let mark = |at_ms: u64, language: Option<&str>| crate::net::models::LanguageMarkDto { at_ms, language: language.map(str::to_string) };
        let of = |language: &str| Some(language.to_string());
        let mut marks = None;
        // Nobody ordered a language: there is nothing to end.
        super::mark_heard(&mut marks, "rec", None, None, "ar", 48_200);
        assert_eq!(marks, None);
        // The picked one is heard badly, but no other one was heard yet.
        super::mark_heard(&mut marks, "rec", of("en"), None, "en", 20_000);
        assert_eq!(marks, None);
        // Arabic, since their first line in it. The server finds the language of each side from there on.
        super::mark_heard(&mut marks, "rec", of("en"), Some("en"), "ar", 48_200);
        let ends = Some(("rec".to_string(), vec![mark(0, Some("en")), mark(48_200, None)]));
        assert_eq!(marks, ends);
        // Then Urdu, and English again: it is ended once.
        super::mark_heard(&mut marks, "rec", of("en"), Some("ar"), "ur", 90_000);
        super::mark_heard(&mut marks, "rec", of("en"), Some("ur"), "en", 120_000);
        assert_eq!(marks, ends);
    }

    #[test]
    fn a_recording_whose_files_could_not_be_finished_waits_as_recovered_on_stop_and_goes_on_discard() {
        let stop = body(code(), "pub async fn stop_recording(");
        assert!(!stop.contains("end_capture(app).await?"), "Stop never returns before it is kept");
        assert!(stop.contains("keep_unfinished(app, r)"), "Stop: what was written waits as recovered");
        let discard = body(code(), "pub async fn cancel_recording(");
        assert!(!discard.contains("end_capture(app).await?"), "Discard never returns before its files go");
        let failed = &discard[discard.find("Err(e) =>").expect("its files could not be finished")..];
        assert!(failed.contains("discard_unfinished(app, client_ref)"), "through the one helper (Stop and delete's too)");
        let gone = body(code(), "fn discard_unfinished(");
        assert!(gone.contains("pending::discard_recording_files("), "Discard: its folder goes, so it never comes back as recovered");
        for kept in [failed, gone] {
            assert!(!kept.contains("recover_now") && !kept.contains("keep_unfinished"), "never kept");
        }
        // One keeping for every recording whose files could not be finished: a session opened while it stopped goes,
        // and it waits as recovered (or is kept at once, as "After a call" says).
        let keep = body(code(), "fn keep_unfinished(");
        for step in ["end_stop(client_ref)", "delete_sessions(&state, state.recording_sign_ins.of(client_ref).as_ref(), late.as_slice())", "crate::recovery::recover_now(", "after_recovery(app, "] {
            assert!(keep.contains(step), "{step}");
        }
        assert!(body(code(), "async fn end_after_problem(").contains("keep_unfinished(app, &info.client_ref)"), "the writer that stopped by itself");
    }

    #[test]
    fn the_one_line_start_banner_keeps_the_pill_window_at_its_closed_size() {
        assert!(!body(code(), "pub async fn start_call_recording_with(").contains("preset_pill_open"), "no 300 px window for one line");
        assert!(!include_str!("overlay/mod.rs").contains("pub fn preset_pill_open("));
    }

    #[test]
    fn the_pill_always_marks_which_of_the_two_happens_when_nothing_is_chosen() {
        let commands = include_str!("commands.rs");
        let now = &commands[commands.find("pub fn recording_state_now(").unwrap()..];
        let now = &now[..now.find("\n}\n").unwrap()];
        assert!(now.contains("default_choice: info.as_ref().and_then(|i| crate::actions::default_choice(&state, i))"));
        let pick = body(code(), "pub fn default_choice(");
        assert!(pick.contains("crate::call_rules::Policy::of(state).after("), "the account's rules, else this computer's setting");
        assert!(pick.contains("crate::after_call::by_default("));
    }

    #[test]
    fn the_ticker_ends_a_recording_whose_writer_stopped_and_keeps_what_was_written() {
        let ticker = body(code(), "fn start_ticker(");
        assert!(ticker.contains("state.capture.recorder_stopped()"), "checked every second");
        let ended = body(code(), "async fn end_after_problem(");
        assert!(ended.contains("\"pill:stopped\""), "the pill says it stopped and what was saved");
        assert!(ended.contains("end_capture(app).await"), "it closes the pill as Stop does");
        assert!(ended.contains("keep_unfinished(app, &info.client_ref)"), "what was written is kept, never lost");
        assert!(body(code(), "fn keep_unfinished(").contains("crate::recovery::recover_now("), "as a restart keeps a recording cut short");
    }

    #[test]
    fn at_start_and_on_the_pill_s_own_check_a_pill_with_no_recording_closes() {
        let lib = include_str!("lib.rs");
        let setup = &lib[lib.find(".setup(move |app| {").unwrap()..];
        let close_at = setup.find("actions::close_orphan_pill(&handle);").expect("at start");
        // On a real start, never only in the smoke test's own block (which returns before the app runs).
        let smoke = setup.find("if smoke_test {").unwrap();
        let smoke_end = smoke + setup[smoke..].find("\n                return Ok(());\n            }\n").unwrap();
        assert!(close_at > smoke_end, "after the smoke test's block");
        assert!(close_at > setup.rfind("overlay::spawn_clickthrough_poll(handle.clone());").unwrap(), "beside the app's own poll");
        let close = body(code(), "pub fn close_orphan_pill(");
        assert!(close.contains("crate::overlay::pill_life::orphaned("));
        assert!(close.contains("crate::overlay::set_pill_visible(app, false)"));
        let commands = include_str!("commands.rs");
        let check = &commands[commands.find("pub fn pill_check(").expect("the pill's watchdog asks the core")..];
        assert!(check[..check.find("\n}\n").unwrap()].contains("crate::actions::close_orphan_pill(&app)"));
        assert!(lib.contains("commands::pill_check,"), "registered");
    }
}

#[cfg(test)]
mod help_on_every_call_tests {
    use super::*;

    fn exhausted() -> AppError {
        AppError::Server { status: 402, message: "This month's Live Assist time is used up. Captions keep working.".into(), code: Some("budget_exhausted".into()), retry_after_secs: None }
    }

    #[test]
    fn a_month_with_no_live_assist_minutes_left_starts_nothing_more_and_says_so_once() {
        let mut budget = AutoHelpBudget::default();
        // The first call of the month finds out: the server refuses, the notice is said once.
        assert!(budget.may_start("2026-12"));
        assert!(budget.refused(&exhausted(), "2026-12"), "said once");
        // Every later call that month: no start at all (no captions, no session), no second notice.
        for _ in 0..5 {
            assert!(!budget.may_start("2026-12"), "nothing starts once the month's minutes are used");
        }
        assert!(!budget.refused(&exhausted(), "2026-12"), "never a second notice");
        // A new month starts again.
        assert!(budget.may_start("2027-01"));
        // Time left after all (the plan changed, time was added): a session that starts, or the server's plan saying so,
        // clears the used month; a plan with nothing left or none said keeps it.
        let mut used = AutoHelpBudget::default();
        used.refused(&exhausted(), "2026-12");
        used.plan_says(Some(0));
        used.plan_says(None);
        assert!(!used.may_start("2026-12"), "nothing left: still used");
        used.plan_says(Some(1_800));
        assert!(used.may_start("2026-12"), "the server shows minutes left");
        used.refused(&exhausted(), "2026-12");
        used.minutes_left();
        assert!(used.may_start("2026-12"), "a session started");
        let live = include_str!("assist/live.rs");
        assert!(live.contains("state.auto_help_budget.lock().unwrap_or_else(|p| p.into_inner()).minutes_left();"));
        assert!(live.contains("state.auto_help_budget.lock().unwrap_or_else(|p| p.into_inner()).plan_says(plan.seconds_left);"));
        // Another refusal is not about minutes: said, and nothing is remembered.
        let mut other = AutoHelpBudget::default();
        assert!(other.refused(&AppError::msg("Live Assist isn't on for you yet."), "2026-12"));
        assert!(other.may_start("2026-12"));
        assert!(other.refused(&AppError::Server { status: 402, message: "Practice".into(), code: Some("other".into()), retry_after_secs: None }, "2026-12"));
        assert!(other.may_start("2026-12"));
        // help_on_every_call asks before it starts anything, and only a first refusal is said.
        let code = include_str!("actions.rs");
        let help = &code[code.find("fn help_on_every_call(").unwrap()..];
        let help = &help[..help.find("\n}\n").unwrap()];
        let asked = help.find(".may_start(&month)").expect("asks first");
        assert!(asked < help.find("assist::live::start_automatic(").unwrap(), "before Live Assist (and its captions) start");
        let refused = help.find(".refused(&e, &month)").expect("a refusal is remembered");
        assert!(help[refused..].contains("if first {\n                crate::notifications::send("), "the notice only on a first refusal");
    }

    #[test]
    fn the_used_minutes_notice_says_minutes_not_captions() {
        // Without ca_names, the old name (V23-34).
        assert_eq!(auto_help_notice(&exhausted()), crate::words::old_name_now("This month's Live Assist minutes are used up. They start again next month."));
        assert_eq!(crate::assist::stop::named(ASSIST_MINUTES_USED, true), "This month's Call Assistant minutes are used up. They start again next month.");
        assert!(!auto_help_notice(&exhausted()).contains("Captions"), "captions aren't on for this call");
        // Any other refusal keeps its own words.
        assert_eq!(auto_help_notice(&AppError::msg("Live Assist isn't on for you yet.")), "Live Assist isn't on for you yet.");
        for line in [ASSIST_MINUTES_USED.to_string(), crate::assist::stop::named(ASSIST_MINUTES_USED, false)] {
            assert!(crate::words::known().contains(&line), "{line}");
        }
        let code = include_str!("actions.rs");
        let help = &code[code.find("fn help_on_every_call(").unwrap()..];
        let help = &help[..help.find("\n}\n").unwrap()];
        assert!(help.contains("&crate::words::tr(&crate::words::named(ASSIST_EVERY_CALL_OFF)), &crate::words::tr(&auto_help_notice(&e))"));
    }

    #[test]
    fn a_call_chosen_for_delete_gets_no_live_assist() {
        assert!(!wants_auto_help(Some(CallChoice::Delete)));
        assert!(wants_auto_help(None));
        assert!(wants_auto_help(Some(CallChoice::Transcribe)));
        assert!(wants_auto_help(Some(CallChoice::Audio)));
        // "Stop and delete" is kept for its call before the recording ends: the banner wait ends at once and the
        // automatic start sees Delete while end_capture still runs.
        let dir = std::env::temp_dir().join(format!("el-delete-choice-{}", std::process::id()));
        let state = crate::AppState::load(dir.clone(), None);
        *state.start_banner.lock().unwrap() = Some(("rec-1".into(), Instant::now()));
        assert!(start_banner_shows(&state, "rec-1"));
        assert!(wants_auto_help(call_choice_of(&state, "rec-1")));
        mark_deleting(&state, "rec-1");
        assert!(!wants_auto_help(call_choice_of(&state, "rec-1")), "declined: no Live Assist");
        assert!(!start_banner_shows(&state, "rec-1"), "the wait ends at once");
        assert!(wants_auto_help(call_choice_of(&state, "rec-2")), "another call is not touched");
        let _ = std::fs::remove_dir_all(dir);
        // The pill's Delete goes to stop_and_delete, which keeps it before anything else.
        let code = include_str!("actions.rs");
        let now = &code[code.find("pub async fn call_choice_now(").unwrap()..];
        assert!(now[..now.find("\n}\n").unwrap()].contains("return stop_and_delete(app).await;"));
        let stop = &code[code.find("pub async fn stop_and_delete(").unwrap()..];
        let stop = &stop[..stop.find("\n}\n").unwrap()];
        let marked = stop.find("mark_deleting(&state, ").expect("kept first");
        assert!(marked < stop.find("end_capture(app)").unwrap());
        let help = &code[code.find("fn help_on_every_call(").unwrap()..];
        let help = &help[..help.find("\n}\n").unwrap()];
        let chosen = help.find("wants_auto_help(call_choice_of(&state, &client_ref))").expect("asks the call's choice");
        assert!(chosen > help.find("start_banner_shows(").unwrap() && chosen < help.find("assist::live::start_automatic(").unwrap());
    }

    #[test]
    fn help_on_every_call_waits_out_the_start_banner_and_skips_a_voice_note_turned_call() {
        let code = include_str!("actions.rs");
        let start = &code[code.find("pub async fn start_call_recording_with(").unwrap()..];
        let start = &start[..start.find("\n}\n").unwrap()];
        assert!(start.contains("if note.is_none() {\n        help_on_every_call(app, auto, &info.client_ref);"), "not on the voice note → call switch (PILL-05)");
        let help = &code[code.find("fn help_on_every_call(").unwrap()..];
        let help = &help[..help.find("\n}\n").unwrap()];
        let waited = help.find("start_banner_shows(&state, &client_ref)").expect("waits while \"Don't record\" can still be chosen");
        assert!(waited < help.find("assist::live::start_automatic(").unwrap());
        assert!(help.contains("still_this_call"), "a call stopped meanwhile gets nothing and no notice");
    }

    #[test]
    fn help_on_every_call_starts_live_assist_only_on_a_call_recorded_by_itself_with_the_setting_and_live_assist_on() {
        assert!(assists_every_call(true, true, true));
        assert!(!assists_every_call(false, true, true), "a call recorded by hand: the person starts it");
        assert!(!assists_every_call(true, false, true), "the setting is off unless turned on");
        assert!(!assists_every_call(true, true, false), "no Live Assist for this person");
        assert!(!crate::settings::Settings::default().assist_every_call);
        let code = include_str!("actions.rs");
        let start = &code[code.find("pub async fn start_call_recording_with(").unwrap()..];
        let start = &start[..start.find("\n}\n").unwrap()];
        assert!(start.contains("help_on_every_call(app, auto, &info.client_ref);"), "after the call's recording has started");
        let help = &code[code.find("fn help_on_every_call(").unwrap()..];
        let help = &help[..help.find("\n}\n").unwrap()];
        assert!(help.contains("assist::live::start_automatic(&app, client_ref)"), "on this recording");
        let live = include_str!("assist/live.rs");
        let automatic = &live[live.find("pub async fn start_automatic(").unwrap()..];
        assert!(automatic[..automatic.find("\n}\n").unwrap()].contains("start_as(app, None, None, false, Some(client_ref), By::Automatic)"), "no prep, not practice");
        assert!(help.contains("ASSIST_EVERY_CALL_OFF"), "a refused start says so once");
        for line in [ASSIST_EVERY_CALL_OFF.to_string(), crate::assist::stop::named(ASSIST_EVERY_CALL_OFF, false)] {
            assert!(crate::words::known().contains(&line), "{line}");
        }
        // The pill's More offers "Get help on this call" on a call while no session runs and Live Assist is on.
        let commands = include_str!("commands.rs");
        let pill = &commands[commands.find("assist_help: info.as_ref()").unwrap()..];
        let pill = &pill[..pill.find("\n    }").unwrap()];
        assert!(pill.contains("RecordingMode::Call") && pill.contains("session_id().is_none()") && pill.contains("is_on(\"live_assist\")"));
    }
}

/// Presses while somebody else stops the same recording: a quit in the seconds for its last words, or as it finishes the files, or
/// a Stop just before. The capture, its files and the presses are the real ones; only the windows are missing.
#[cfg(test)]
pub(crate) mod press_tests {
    use super::*;
    use crate::net::uploader::DiscardQueue;

    pub(crate) struct Runs {
        _dir: tempfile::TempDir,
        pub(crate) state: crate::AppState,
    }

    pub(crate) fn app() -> Runs {
        let dir = tempfile::tempdir().unwrap();
        let state = crate::AppState::load(dir.path().to_path_buf(), None);
        Runs { _dir: dir, state }
    }

    impl Runs {
        /// A recording as its start leaves it.
        pub(crate) fn begins(&self) -> String {
            let recording = self.state.capture.start_tone(&paths::recordings(&self.state.data_dir)).unwrap().client_ref;
            bind_recording(&self.state, &recording);
            self.link().start(&recording);
            recording
        }

        pub(crate) fn link(&self) -> std::sync::MutexGuard<'_, pending::SessionLink> {
            self.state.session_link.lock().unwrap()
        }

        /// The quit lets go of the microphone; its files are still to be finished (`end_capture_with`).
        pub(crate) fn quit_lets_go(&self) -> crate::audio::Stopping {
            crate::app_life::as_quit(|| begin_stop(&self.state, self.state.capture.info().as_ref()));
            self.state.capture.detach().unwrap()
        }

        /// A call takes the place of the note: its capture stops, and its files are still to be finished (`stop_note_for_call`).
        pub(crate) fn a_call_takes_over(&self) -> crate::audio::Stopping {
            begin_stop(&self.state, self.state.capture.info().as_ref());
            let note = self.state.capture.detach().unwrap();
            note_save_started(&self.state, &note.info().client_ref);
            note
        }

        /// The files are finished, and `decide_finished` begins. What it is told about them.
        pub(crate) fn decided(&self, files: crate::audio::Stopping) -> Option<Press> {
            let finished = files.finish().unwrap();
            let recording = finished.info.client_ref.clone();
            assert!(finished.output.dir.exists());
            let started = self.state.recording_sign_ins.of(&recording);
            let _bound = LetGo(&self.state.recording_sign_ins, &recording);
            let late = self.link().end_stop(&recording);
            let gone = self.link().take_gone(&recording);
            if gone == Some(Press::Discard) {
                let sessions: Vec<String> = ["S-OPEN".to_string()].into_iter().chain(late).collect();
                discard_finished(&self.state, &finished.output.dir, &recording, &sessions, started.as_ref()).unwrap();
            }
            gone
        }

        fn folder(&self, recording: &str) -> std::path::PathBuf {
            paths::recordings(&self.state.data_dir).join(recording)
        }
    }

    #[test]
    fn a_recording_discarded_before_or_while_a_quit_has_its_files_is_gone_and_never_kept() {
        for quit_first in [false, true] {
            let app = app();
            let recording = app.begins();
            let files = if quit_first {
                let files = app.quit_lets_go();
                assert_eq!(press(&app.state, Press::Discard, None), Pressed::Finishes, "the pill still stands");
                files
            } else {
                // Its last words are waited for, and the quit does not wait for them a second time.
                assert_eq!(press(&app.state, Press::Discard, None), Pressed::Runs(recording.clone()));
                app.quit_lets_go()
            };
            assert_eq!(app.decided(files), Some(Press::Discard));
            assert!(!app.folder(&recording).exists(), "its sound is gone at once, not at the next start");
            assert_eq!(DiscardQueue::load(&paths::discards(&app.state.data_dir)).items, ["S-OPEN"], "and its words on the server");
            assert!(app.state.recording_sign_ins.of(&recording).is_none(), "no quit waits for it any more");
            assert_eq!(app.link().take_gone(&recording), None, "told once");
        }
    }

    #[test]
    fn a_press_counts_for_the_recording_on_the_screen_and_for_no_other() {
        let app = app();
        assert_eq!(press(&app.state, Press::Discard, None), Pressed::Nothing);
        // Nobody pressed anything: the quit keeps it.
        let kept = app.begins();
        let files = app.quit_lets_go();
        assert_eq!(app.decided(files), None);
        assert!(std::fs::read_dir(app.folder(&kept)).unwrap().count() > 0, "with its files");
        // Too late to have it gone: the person is told so. Nothing starts it again all the same.
        assert!(!app.link().stopped_by_others(&kept));
        assert_eq!(press(&app.state, Press::Discard, None), Pressed::Nothing);
        assert!(app.link().stopped_by_others(&kept));
        assert_eq!(app.link().take_gone(&kept), None);
        // The one before is still being finished as the next one runs and is discarded.
        let before = app.begins();
        let files = app.quit_lets_go();
        let runs = app.begins();
        assert_eq!(press(&app.state, Press::Discard, None), Pressed::Runs(runs.clone()));
        assert_eq!(app.decided(files), None);
        assert!(app.folder(&before).exists() && !app.link().stopped_by_others(&before));
        // Meant for one that is over: a declined start of Live Assist names its own.
        let next = app.quit_lets_go();
        assert_eq!(app.decided(next), Some(Press::Discard));
        let other = app.begins();
        assert_eq!(press(&app.state, Press::Discard, Some(&runs)), Pressed::Another);
        assert!(!app.link().stopped_by_others(&other));
        let files = app.quit_lets_go();
        assert_eq!(app.decided(files), None);
        assert_eq!(press(&app.state, Press::Discard, Some(&runs)), Pressed::Nothing);
        assert!(!app.link().stopped_by_others(&other), "not the last one either");
    }

    #[test]
    fn a_press_as_a_recording_begins_is_that_one_s_and_never_the_one_s_before() {
        for pressed in [Press::Discard, Press::Delete, Press::Stop, Press::Pause] {
            let app = app();
            let before = app.begins();
            let files = app.quit_lets_go();
            // The devices of the next one are open, and its start has told nobody yet.
            let next = app.state.capture.start_tone(&paths::recordings(&app.state.data_dir)).unwrap().client_ref;
            assert_eq!(press(&app.state, pressed, None), Pressed::Runs(next.clone()), "{pressed:?}");
            assert_eq!(app.decided(files), None, "{pressed:?}: nobody wanted the one before gone");
            assert!(app.folder(&before).exists());
            assert!(!app.link().stopped_by_others(&before) && !app.link().paused_by_hand(&before));
            // Its start goes on, and whoever stops it reads what was pressed.
            bind_recording(&app.state, &next);
            app.link().start(&next);
            let files = app.quit_lets_go();
            assert_eq!(app.decided(files), Some(pressed).filter(|one| matches!(one, Press::Discard | Press::Delete)), "{pressed:?}");
        }
    }

    #[test]
    fn deleted_is_told_to_whoever_has_the_files_and_never_makes_a_discard_less() {
        let app = app();
        for (presses, told) in [
            (vec![Press::Delete], Some(Press::Delete)),
            (vec![Press::Delete, Press::Discard], Some(Press::Discard)),
            (vec![Press::Discard, Press::Delete], Some(Press::Discard)),
            (vec![Press::Stop], None),
            (vec![Press::Pause, Press::Resume], None),
        ] {
            app.begins();
            let files = app.quit_lets_go();
            for one in &presses {
                assert_eq!(press(&app.state, *one, None), Pressed::Finishes);
            }
            assert_eq!(app.decided(files), told, "{presses:?}");
        }
    }

    #[test]
    fn what_was_wanted_gone_does_not_come_back_as_recovered_when_its_files_could_not_be_finished() {
        let app = app();
        for one in [Press::Discard, Press::Delete, Press::Stop] {
            let recording = app.begins();
            let _files = app.quit_lets_go();
            assert_eq!(press(&app.state, one, None), Pressed::Finishes);
            assert!(!wanted_gone(&app.state, "another"));
            assert_eq!(wanted_gone(&app.state, &recording), one != Press::Stop, "{one:?}");
            assert!(!wanted_gone(&app.state, &recording), "told once");
            app.link().end_stop(&recording);
        }
    }

    #[test]
    fn a_button_that_starts_and_stops_does_what_the_person_sees() {
        let app = app();
        let sees = || in_sight(&app.state).map(|info| info.client_ref);
        assert_eq!(sees(), None, "nothing records: it starts");
        let first = app.begins();
        assert_eq!(sees().as_ref(), Some(&first));
        let files = app.quit_lets_go();
        assert_eq!(sees().as_ref(), Some(&first), "its controls still stand: it means stop");
        // The windows hear that nothing records, within a second, and the files take as long as the recording was.
        app.link().controls_gone();
        assert_eq!(sees(), None, "nobody sees a recording any more: it starts, and no press is lost");
        let second = app.begins();
        assert_eq!(sees().as_ref(), Some(&second), "it records beside the files of the first");
        assert_eq!(press(&app.state, Press::Stop, None), Pressed::Runs(second.clone()));
        assert!(!app.link().stopped_by_others(&first), "nobody stopped the first one");
        assert_eq!(app.decided(files), None);
        assert!(app.state.capture.is_recording(), "the end of the first one leaves the second one alone");
        let files = app.quit_lets_go();
        assert_eq!(app.decided(files), None);
        for recording in [&first, &second] {
            assert!(std::fs::read_dir(app.folder(recording)).unwrap().count() > 0, "both are kept");
        }
        // Pressed while the controls stand: that was the Stop. The next press is a new recording.
        app.begins();
        let files = app.quit_lets_go();
        assert_eq!(press(&app.state, Press::Stop, None), Pressed::Finishes);
        assert_eq!(sees(), None);
        assert_eq!(app.decided(files), None);
        assert_eq!(sees(), None, "stored");
        // The person's own Stop, whose files are being finished: as ever, the next press starts.
        app.begins();
        assert!(matches!(press(&app.state, Press::Stop, None), Pressed::Runs(_)));
        begin_stop(&app.state, app.state.capture.info().as_ref());
        let files = app.state.capture.detach().unwrap();
        assert_eq!(sees(), None);
        assert_eq!(app.decided(files), None);
    }

    #[test]
    fn whoever_stops_a_recording_a_second_time_brings_no_controls_back() {
        let app = app();
        app.begins();
        let info = app.state.capture.info();
        let files = app.quit_lets_go();
        app.link().controls_gone();
        crate::app_life::as_quit(|| begin_stop(&app.state, info.as_ref()));
        assert!(in_sight(&app.state).is_none());
        assert_eq!(app.link().being_stopped(), info.as_ref().map(|info| info.client_ref.as_str()));
        app.decided(files);
        crate::app_life::as_quit(|| begin_stop(&app.state, info.as_ref()));
        assert_eq!(app.link().being_stopped(), None, "it is stored: no quit waits for it again");
    }

    /// What was found out and chosen for a recording while it ran.
    fn notes_all_of(app: &Runs, recording: &str, name: &str, choice: Option<CallChoice>, language: &str) {
        let state = &app.state;
        state.chip_recording.set(recording, ());
        state.recording_caller.set(recording, crate::net::models::CallerDto { name: Some(name.into()), number: None, source: None });
        if let Some(choice) = choice {
            state.call_choice.set(recording, choice);
        }
        speaks_from(state, recording, Some(language.into()), 1_000);
        state.assist_auto_saved.set(recording, ());
    }

    #[test]
    fn what_was_asked_for_and_found_out_stays_with_its_recording_when_the_next_one_begins() {
        // Asked for by a person both times (a yes, or Record on the chip), and the files of the first take longer.
        for (action, chosen) in [("dont_record", None), ("always_transcribe", None), ("always_transcribe", Some(CallChoice::Audio))] {
            let app = app();
            let first = app.begins();
            notes_all_of(&app, &first, "Ayesha Test", chosen, "ur");
            let files = app.quit_lets_go();
            app.link().controls_gone();
            let second = app.begins();
            notes_all_of(&app, &second, "Bilal Test", Some(CallChoice::Transcribe), "ar");

            // What `decide_finished` asks about the first one.
            let rules = crate::call_rules::Policy::account(
                serde_json::from_value(serde_json::json!({"after_call": action, "rules": [{"id": "r1", "kind": "contact", "name": "Ayesha Test", "action": action}]})).unwrap(),
            );
            let end = |recording: &str, auto: bool| {
                let pill = take_call_choice(&app.state, recording);
                let caller = take_caller(&app.state, recording).and_then(|caller| caller.name);
                let ended = crate::call_rules::Ended {
                    caller_name: caller.as_deref(),
                    source_app: "zoom",
                    is_call: true,
                    auto,
                    rules_apply: rules_apply(&app.state, recording, auto),
                    pill_chosen: pill.is_some(),
                };
                (pill, caller.clone(), rules.end_of_call(&app.state.settings(), &ended))
            };
            let (pill, caller, ended) = end(&first, true);
            assert!(!ended.drops && !ended.by_itself, "{action}: no rule deletes what a person asked for");
            assert_eq!(ended.setting, crate::settings::AfterCall::Ask, "{action}: and none uploads it without asking");
            assert_eq!((pill, caller.as_deref()), (chosen, Some("Ayesha Test")));
            assert_eq!(app.state.recording_language(&first).as_deref(), Some("ur"));
            let marks = |recording: &str| take_language_marks(&app.state, recording).into_iter().map(|mark| mark.language).collect::<Vec<_>>();
            assert_eq!(marks(&first), [None, Some("ur".to_owned())]);
            assert!(take_assist_saved(&app.state, &first) && !take_assist_saved(&app.state, &first), "once");
            assert_eq!(app.decided(files), None);

            // And the second one has its own.
            let (pill, caller, _) = end(&second, true);
            assert_eq!((pill, caller.as_deref()), (Some(CallChoice::Transcribe), Some("Bilal Test")));
            assert_eq!((app.state.recording_language(&second).as_deref(), marks(&second)), (Some("ar"), vec![None, Some("ar".to_owned())]));
            assert!(take_assist_saved(&app.state, &second));
            // One that nobody asked for: the rules apply to it.
            assert!(end("another", true).2.by_itself);
        }
    }

    #[test]
    fn the_live_turns_of_a_recording_stay_until_it_is_kept_however_many_begin_beside_its_files() {
        let app = app();
        assert_eq!(whose_captions(&app.state), None);
        let first = app.begins();
        let files = app.quit_lets_go();
        assert_eq!(still_read(&app.state), std::slice::from_ref(&first), "a second one begins: `clear_captions` leaves the first one's");
        app.begins();
        let short = app.quit_lets_go();
        assert_eq!(app.decided(short), None);
        assert_eq!(still_read(&app.state), [first], "and a third one");
        let third = app.begins();
        assert_eq!(whose_captions(&app.state), Some(third.clone()));
        let last = app.quit_lets_go();
        assert_eq!(whose_captions(&app.state), Some(third), "the last one the person saw, not the one that takes longest");
        assert_eq!(app.decided(last), None);
        assert_eq!(app.decided(files), None);
        assert!(still_read(&app.state).is_empty());
        assert!(body("pub fn clear_captions(").contains(".keep_only(&still_read(&state));"));
        assert!(body("pub fn copy_last_minutes(").contains("whose_captions(&state).map(|of| "), "and nobody copies them with another one's");
    }

    #[test]
    fn the_end_of_a_recording_takes_no_lines_of_the_one_that_began_beside_its_files() {
        let app = app();
        let turn = |text: &str| crate::stt::captions::FinalTurn { wall_ms: 1_000, channel: crate::audio::types::Channel::System, text: text.into(), start_ms: 0, end_ms: 900 };
        let says = |recording: &str, text: &str| app.state.captions.lock().unwrap().push_for(recording, turn(text));
        let lines = |recording: &str| app.state.captions.lock().unwrap().segments_of(recording).len();
        let first = app.begins();
        says(&first, "the first client asks");
        assert!(shows_another(&app.state, None) && !shows_another(&app.state, Some(&first)));
        let files = app.quit_lets_go();
        assert!(!shows_another(&app.state, Some(&first)), "nothing else records: the windows empty");
        // The second one begins, as `clear_captions` does it, and the first one is decided and forgotten.
        app.state.captions.lock().unwrap().keep_only(&still_read(&app.state));
        let second = app.begins();
        says(&second, "the second client tells");
        assert_eq!((lines(&first), lines(&second)), (1, 1), "the first one's are still read");
        assert!(shows_another(&app.state, Some(&first)), "the windows show the second one's by now");
        assert_eq!(app.decided(files), None);
        in_order("fn forget_captions(", &[".forget(recording);", "if !shows_another(&state, recording) {", "CaptionEvent::Clear"]);
        // Once it is off the list, the start of a third one empties the buffer of its lines: they are read before that.
        let files = app.quit_lets_go();
        assert_eq!(still_read(&app.state), std::slice::from_ref(&second), "the first one is off the list");
        app.state.captions.lock().unwrap().keep_only(&still_read(&app.state));
        assert_eq!((lines(&first), lines(&second)), (0, 1));
        assert_eq!(app.decided(files), None);
        in_order("fn decide_finished(", &[".segments_of(&client_ref);", ".end_stop(&client_ref);", "PendingDecision::from_recording("]);
    }

    #[test]
    fn a_voice_note_s_button_never_counts_as_a_stop_of_a_call() {
        let app = app();
        let call = app.begins();
        let _files = app.quit_lets_go();
        // What `toggle_note` looks at: a call, so it says to stop that first and presses nothing.
        let seen = in_sight(&app.state).unwrap();
        assert!(!crate::call_guard::note_stops(RecordingMode::MicNote, seen.mode, &seen.source_app));
        assert!(!app.link().stopped_by_others(&call));
    }

    #[test]
    fn what_live_assist_started_is_stopped_or_discarded_by_its_name_whoever_has_it() {
        for (pressed, told) in [(Press::Stop, None), (Press::Discard, Some(Press::Discard))] {
            let app = app();
            let started = app.begins();
            let files = app.quit_lets_go();
            // The person has begun another one by now: that one is not meant.
            app.link().controls_gone();
            let other = app.begins();
            assert_eq!(press(&app.state, pressed, Some(&started)), Pressed::Finishes);
            assert!(app.link().stopped_by_others(&started) && !app.link().stopped_by_others(&other));
            // Nor when that other one is stopped too: its name counts, and the pill's buttons are for the last one.
            let other_files = app.quit_lets_go();
            assert_eq!(press(&app.state, pressed, Some(&started)), Pressed::Finishes);
            assert!(!app.link().stopped_by_others(&other));
            assert_eq!(app.decided(files), told);
            assert_eq!(app.folder(&started).exists(), told.is_none());
            // Stored already: it does not record again.
            assert_eq!(app.decided(other_files), None);
            assert_eq!(press(&app.state, pressed, Some(&other)), Pressed::Nothing);
            assert!(app.link().stopped_by_others(&other));
        }
    }

    fn body(start: &str) -> &'static str {
        let code = include_str!("actions.rs").split("\n#[cfg(test)]\nmod ").next().unwrap();
        let from = &code[code.find(start).unwrap_or_else(|| panic!("{start}"))..];
        &from[..from.find("\n}\n").unwrap()]
    }

    fn in_order(start: &str, steps: &[&str]) {
        let text = body(start);
        let mut from = 0;
        for step in steps {
            from += text[from..].find(step).unwrap_or_else(|| panic!("{step}: {text}")) + step.len();
        }
    }

    #[test]
    fn whoever_presses_is_noted_before_anybody_asks_what_records() {
        // Only the starts that wait are ended before it, once: that asks nothing.
        for (way, pressed, ends_starts) in [
            ("pub async fn stop_recording(", "press(&state, Press::Stop, None)", 1),
            ("pub async fn stop_and_delete(", "press(&state, Press::Delete, None)", 1),
            ("pub async fn cancel_recording(", "press(&state, Press::Discard, expected)", 1),
            ("pub async fn pause_recording(", "press(&state, Press::Pause, None)", 0),
            ("pub async fn resume_recording(", "press(&state, Press::Resume, None);", 0),
        ] {
            let text = body(way);
            let before = &text[..text.find(pressed).unwrap_or_else(|| panic!("{pressed}: {text}"))];
            assert_eq!(before.matches("state.capture.stop_pressed();").count(), ends_starts, "{text}");
            assert_eq!(before.matches("state.capture.").count(), ends_starts, "{text}");
        }
        // Buttons that start and stop, or look at what runs, go by what the person sees.
        for way in ["pub async fn toggle_recording(", "pub async fn record_now(", "pub async fn record_into("] {
            let text = body(way);
            assert!(!text[..text.find("in_sight(&state).is_some()").unwrap_or_else(|| panic!("{text}"))].contains("state.capture."), "{text}");
        }
        in_order("async fn toggle_note(", &["in_sight(&state)", "if !crate::call_guard::note_stops(mode, running.mode,", "return Err(", "stop_recording(app, false).await", "start_microphone_or_sound("]);
        in_order("pub async fn toggle_captions(", &["if !state.capture.is_recording() {", "if in_sight(&state).is_some() {", "return Err(", "start_call_recording_with("]);
        assert!(!body("async fn toggle_note(").contains("state.capture."));
        // The controls are gone once the windows hear that nothing records: the pill and the main window in the same moment.
        in_order("pub fn emit_recording_state(", &["recording_state_now(app)", "if !now.active {", ".controls_gone();", "emit(\"recording:state\", now)"]);
        in_order("fn start_ticker(", &["if !state.capture.is_recording() {", "emit_status(&app);", "emit_recording_state(&app);", "break;"]);
        // Another one that began beside these files keeps its pill, its time and its yes.
        in_order("async fn end_capture_with(", &["let runs = state.capture.info();", "wait_closed(", "runs.client_ref != now.client_ref)", "return Ok(None);", "begin_stop(&state, runs.as_ref());", "state.capture.stop();", "if !state.capture.is_recording() {\n        recording_over(app, pill);"]);
        in_order("fn begins_beside(", &["!state.capture.is_recording()", ".being_stopped().is_some();", "recording_over(app, PillAfter::Stay);"]);
        in_order("pub async fn start_call_recording_with(", &["begins_beside(app);", "gate::before_start(", "state.capture.start("]);
        in_order("fn start_microphone_or_sound(", &["begins_beside(app);", "state.capture.start("]);
        // Live Assist: End by name (the undo of a start: `assist::live`).
        let live = include_str!("assist/live.rs").split("\n#[cfg(test)]\nmod ").next().unwrap();
        let of = |start: &str| {
            let from = &live[live.find(start).unwrap_or_else(|| panic!("{start}"))..];
            &from[..from.find("\n}\n").unwrap()]
        };
        let end = of("pub async fn end(app: &AppHandle)");
        assert!(end.find("crate::actions::press(&state, crate::pending::Press::Stop, Some(started));").unwrap() < end.find("finish_end(app, taken).await").unwrap(), "{end}");
        assert!(!body("pub async fn toggle_recording(").contains("state.capture."));
        in_order("pub(crate) fn press(", &["state.capture.info()", "state.session_link.lock()", "link.start(runs);", "discards(meant,", "link.pressed(press, one);"]);
        let menu = include_str!("native_menu.rs");
        assert!(menu.contains("match crate::actions::press(&state, crate::pending::Press::Stop, None) {\n                crate::actions::Pressed::Runs(_) => crate::actions::stop_recording(app, false).await,\n                _ => Ok(()),"));
    }

    #[test]
    fn every_stop_reads_what_the_person_wanted_after_its_last_moment_and_before_anything_is_kept() {
        // The wish stands before the last words are waited for.
        for way in ["pub async fn cancel_recording(", "pub async fn stop_and_delete(", "pub async fn stop_recording("] {
            in_order(way, &["press(&state, ", "end_capture(app).await"]);
        }
        // Read after the end of the stop: until then a wish is still taken. Before the short, the silent and every kept one.
        in_order("fn decide_finished(", &["LetGo(", ".end_stop(&client_ref);", ".take_gone(&client_ref);", "if gone == Some(Press::Discard) {", "return discard_finished(&state,", "gone.map(|_| CallChoice::Delete)", "take_call_choice(&state, &client_ref)", "if silent {", "PendingDecision::from_recording(", "files.add(decision)?;"]);
        in_order("fn keep_unfinished(", &["if wanted_gone(&state, client_ref) {", "discard_unfinished(app, client_ref)", "return false;", "recover_now("]);
        in_order("pub async fn stop_recording_for_quit(", &["state.capture.info()", "end_capture(app).await", "Err(e) => {", "wanted_gone(&state, client_ref) && discard_unfinished(app, client_ref).is_ok()", ".end_stop(client_ref);", "recording_sign_ins.forget(client_ref);", "Err(e)"]);
        in_order("fn discard_unfinished(", &["LetGo(&state.recording_sign_ins, client_ref)", ".take_gone(client_ref);", "end_failed_stop(client_ref);"]);
        // A part of a call that a log-out cut is never too short.
        in_order("fn decide_finished(", &["crate::skipped::reason(", "crate::app_life::goes_on::too_short(&client_ref, end.short_call_seconds)", "return skip_finished("]);
    }

    /// The sound opens first, and the recording is bound to its sign-in a little later: a sign-out can fall in between, and binds it.
    #[test]
    fn signed_out_between_the_first_sound_and_the_binding_the_recording_is_still_left_alone() {
        use crate::assist::live::{Attempt, Undo, Why, undo_now};
        let app = app();
        let call = app.state.capture.start_tone(&paths::recordings(&app.state.data_dir)).unwrap().client_ref;
        // The sign-out's own steps, as `unpair` takes them under the queue lock.
        {
            let _guard = app.state.queue_lock.lock().unwrap();
            let ending = app.state.signed_in_locked();
            app.state.recording_sign_ins.bind(&call, ending);
            app.state.end_sign_in(None);
            *app.state.token.lock().unwrap() = None;
        }
        // The start goes on and binds it now: the sign-in it began in stays.
        bind_recording(&app.state, &call);
        app.link().start(&call);
        let attempt = Attempt { started_recording: Some(call.clone()), captions_turned_on: true };
        for why in [Why::Declined, Why::Failed, Why::Gone] {
            assert_eq!(undo_now(&app.state, &attempt, why), Undo::Nothing, "{why:?}");
        }
        assert!(app.state.capture.is_recording());
    }
}

#[cfg(test)]
mod upload_round_tests {
    fn code() -> &'static str {
        include_str!("actions.rs").split("\n#[cfg(test)]\nmod ").next().unwrap()
    }

    fn body<'a>(code: &'a str, start: &str) -> &'a str {
        let from = &code[code.find(start).unwrap_or_else(|| panic!("{start}"))..];
        &from[..from.find("\n}\n").unwrap()]
    }

    fn at(text: &str, needle: &str) -> usize {
        text.find(needle).unwrap_or_else(|| panic!("{needle}: {text}"))
    }

    #[test]
    fn a_recording_s_account_is_told_under_the_queue_lock_in_the_same_step_as_it_is_stored() {
        // Security review: a recording that finishes while someone signs in. Whose it is comes from the sign-in it started
        // in (bound as it started), told under the queue lock a sign-in moves the sign-in on under, in the same step as
        // its decision or skipped call is stored: the hand-over stamps it, or it is stored already stamped, never neither.
        let code = code();
        for name in ["pub async fn start_call_recording_with(", "fn start_microphone_or_sound("] {
            let start = body(code, name);
            assert!(at(start, "state.capture.start(") < at(start, "bind_recording(&state, &info.client_ref);"), "{name}");
        }
        let bind = body(code, "fn bind_recording(");
        assert!(at(bind, "let _guard = state.queue_lock.lock()") < at(bind, "let sign_in = state.signed_in_locked();"), "{bind}");
        assert!(at(bind, "if state.recording_sign_ins.bind(client_ref, sign_in)") < at(bind, "kept.save(&dir)"), "written once, by whoever bound it: {bind}");
        let decide = body(code, "fn decide_finished(");
        assert!(at(decide, "let started = state.recording_sign_ins.of(&client_ref);") < at(decide, "let _bound = LetGo(&state.recording_sign_ins, &client_ref);"));
        assert!(!code.contains("take_recording_owner"));
        assert_eq!(decide.matches("decision.owner = ").count(), 1, "told in one place: {decide}");
        let lock = at(decide, "let _guard = state.queue_lock.lock()");
        let told = at(decide, "decision.owner = recording_owner_locked(&state, started.as_ref());");
        let stored = at(decide, "files.add(decision)?;");
        assert!(lock < told && told < stored && !decide[lock..stored].contains('}'), "one step: {decide}");
        let skip = body(code, "fn skip_finished(");
        let lock = at(skip, "let _guard = state.queue_lock.lock()");
        let told = at(skip, "call.decision.owner = recording_owner_locked(&state, started);");
        let stored = at(skip, "SkippedFiles::in_dir(&state.data_dir).add(call)?;");
        assert!(lock < told && told < stored && !skip[lock..stored].contains('}'), "one step: {skip}");
        assert!(body(code, "fn recording_owner_locked(").contains("crate::owner::recording_owner(started, &state.signed_in_locked(), ended_as.as_ref())"));
        // Let go of once it is stored or went: on every way out of decide_finished, and after a recovery.
        assert!(body(code, "fn keep_unfinished(").contains("state.recording_sign_ins.forget(client_ref);"));
    }

    #[test]
    fn a_call_a_rule_drops_or_skips_after_a_switch_mid_recording_is_deleted_only_with_its_own_account_s_token() {
        // Ayesha's calls are recording when Sara signs in. A contact's "Don't record" then drops one and the short-calls
        // rule skips the other. Their server sessions are Ayesha's: no round of Sara's sends them with her token, and
        // Ayesha's first round after she signs in again does (the dropped one erased from the Trash too).
        use crate::net::sync::paths;
        use crate::net::uploader::PurgeSet;
        use crate::owner::Owner;
        let data = tempfile::tempdir().unwrap();
        let dir = data.path().to_path_buf();
        let server = "https://ledger.example.test";
        let (ayesha, sara) = (Owner::new(server, Some("ayesha@example.test")), Owner::new(server, Some("sara@example.test")));
        ayesha.save(&dir).unwrap();
        crate::settings::Settings { server_url: Some(server.into()), ..Default::default() }.save(&dir.join("settings.json")).unwrap();
        let state = crate::AppState::load(dir.clone(), None);
        *state.token.lock().unwrap() = Some("AYESHA-TOKEN".into());
        for recording in ["rec-rule", "rec-short"] {
            std::fs::create_dir_all(paths::recordings(&dir).join(recording)).unwrap();
            super::bind_recording(&state, recording);
        }
        // A sign-in as someone else, as adopt_registration takes it over (under the queue lock).
        let sign_in = |from: &Owner, to: &Owner, token: &str| {
            let _guard = state.queue_lock.lock().unwrap();
            crate::owner::hand_over(&dir, Some(from), to, true).unwrap();
            state.end_sign_in(Some(from.clone()));
            *state.token.lock().unwrap() = Some(token.into());
        };
        sign_in(&ayesha, &sara, "SARA-TOKEN");
        // As drop_for_rule and skip_finished queue them.
        let started = state.recording_sign_ins.of("rec-rule");
        let folder = paths::recordings(&dir).join("rec-rule");
        crate::call_rules::drop_recording(&dir, &folder, &["S-RULE".into()], &state.queue_lock, || super::delete_for_locked(&state, started.as_ref())).unwrap();
        assert!(!folder.exists());
        super::delete_sessions(&state, state.recording_sign_ins.of("rec-short").as_ref(), &["S-SHORT".into()]).unwrap();
        let round = super::read_round(&state);
        let (_, now) = round.signed.as_ref().expect("Sara's round");
        assert_eq!(now.owner.as_ref(), Some(&sara));
        assert!(round.discards.is_empty(), "nothing of Ayesha's with Sara's token: {:?}", round.discards);
        sign_in(&sara, &ayesha, "AYESHA-TOKEN");
        let round = super::read_round(&state);
        let (_, now) = round.signed.as_ref().expect("Ayesha's round");
        assert_eq!(now.owner.as_ref(), Some(&ayesha));
        assert_eq!(round.discards, ["S-RULE", "S-SHORT"], "deleted in Ayesha's round");
        let marks = PurgeSet::load(&paths::purges(&dir));
        assert!(marks.contains("S-RULE") && !marks.contains("S-SHORT"), "the Don't record one erased from the Trash too");
    }

    #[test]
    fn every_way_a_recording_s_session_is_deleted_goes_for_the_account_it_started_in() {
        // A call rule's "Don't record", a skipped or silent call, a discard as it ends, a recording whose files could not
        // be finished, captions that opened after it ended: each tells whose the recording is under the queue lock and
        // queues the deletion for that account (held for another one), never in the queue for the token here by itself.
        let code = code();
        let helper = body(code, "fn delete_sessions(");
        assert!(at(helper, "let _guard = state.queue_lock.lock()") < at(helper, "crate::owner::queue_deletes(&state.data_dir, &delete_for_locked(state, started), sessions, false)?;"), "{helper}");
        assert!(body(code, "fn delete_for_locked(").contains("crate::owner::delete_for(started, &state.signed_in_locked(), ended_as.as_ref(), state.owner().as_ref())"));
        for (name, call) in [
            ("fn decide_finished(", "delete_sessions(&state, started.as_ref(), &sessions)?;"),
            ("fn decide_finished(", "drop_for_rule(app, &finished.output.dir, &client_ref, &sessions, started.as_ref());"),
            ("fn skip_finished(", "delete_sessions(&state, started, &sessions)?;"),
            ("pub async fn cancel_recording(", "delete_sessions(&state, state.recording_sign_ins.of(&finished.info.client_ref).as_ref(), &sessions)?;"),
            ("fn discard_unfinished(", "delete_sessions(&state, state.recording_sign_ins.of(client_ref).as_ref(), &sessions)"),
            ("fn keep_unfinished(", "delete_sessions(&state, state.recording_sign_ins.of(client_ref).as_ref(), late.as_slice());"),
            ("pub(crate) async fn ensure_server_session(", "delete_sessions(&state, Some(&now), &[id])?;"),
            ("async fn stop_for_contact_rule(", "|| delete_for_locked(&state, started.as_ref())"),
            ("async fn stop_for_contact_rule(", "drop_for_rule(app, &dir, &client_ref, &sessions, started.as_ref());"),
            ("fn drop_for_rule(", "|| delete_for_locked(&state, started)"),
        ] {
            assert!(body(code, name).contains(call), "{name}: {call}");
        }
        // The keep of a recording that could not finish asks before it lets go of the recording's sign-in, after a no as well.
        let keep = body(code, "fn keep_unfinished(");
        let (after_a_no, kept) = keep.split_once("return false;").expect("after a no nothing is kept");
        for (way, asks) in [(after_a_no, "drop_for_rule("), (kept, "delete_sessions(")] {
            assert!(at(way, asks) < at(way, "state.recording_sign_ins.forget(client_ref);"), "{keep}");
        }
        // The live queue by itself only where the owner was told already (Discard on a queued upload of the account here).
        assert_eq!(code.matches("queue_discard(").count(), 2, "its definition and discard_upload: {code}");
        assert!(body(code, "pub fn discard_upload(").contains("None => queue_discard(app, session_id)?,"));
        // Undo on the Saved toast: with the sign-in it was uploaded in while that one is here, else as discard_reached.
        let undo = body(code, "pub async fn undo_saved(");
        assert!(at(undo, "if let Some((session, sign_in)) = uploaded {") < at(undo, ".filter(|(_, now)| now.number == sign_in.number)"), "{undo}");
        assert!(at(undo, "api.delete_session(&session).await") < at(undo, "discard_reached(app, session, &sign_in)?;"), "{undo}");
        assert!(!undo.contains("state.api()"), "{undo}");
        assert!(body(code, "async fn run_upload_cycle(").contains("surfaces.uploaded(&id, session_id, sign_in.clone(), Instant::now());"));
    }

    #[test]
    fn a_recording_deleted_there_keeps_its_pictures_while_its_sound_stays_and_tried_again_it_goes_at_once() {
        let cycle = body(code(), "async fn run_upload_cycle(");
        assert!(cycle.contains("Ok(UploadOutcome::Deleted { .. } | UploadOutcome::Duplicate) if after == AfterAttempt::Remove => crate::screens::forget(app, &id),"), "{cycle}");
        // Back in the queue: the next round starts now, and nothing says that its upload was stopped.
        let again = at(cycle, "Ok(UploadOutcome::Deleted { .. }) if item.state == states::QUEUED => state.upload_notify.notify_one(),");
        assert!(again < at(cycle, "crate::words::tr(\"This recording was deleted on the server, so its upload was stopped.\")"), "in the window's language: {cycle}");
    }

    /// A state signed in as `owner` with `token` (account.json, the settings' server), and how a sign-in as someone else
    /// takes it over (as adopt_registration, under the queue lock): the sign-in number moves on.
    fn signed_in(dir: &std::path::Path, owner: &crate::owner::Owner, token: Option<&str>) -> crate::AppState {
        owner.save(dir).unwrap();
        crate::settings::Settings { server_url: Some(owner.server.clone()), ..Default::default() }.save(&dir.join("settings.json")).unwrap();
        let state = crate::AppState::load(dir.to_path_buf(), None);
        *state.token.lock().unwrap() = token.map(str::to_string);
        state
    }

    fn sign_in_as(state: &crate::AppState, from: &crate::owner::Owner, to: &crate::owner::Owner, token: &str) {
        let _guard = state.queue_lock.lock().unwrap();
        crate::owner::hand_over(&state.data_dir, Some(from), to, true).unwrap();
        state.end_sign_in(Some(from.clone()));
        *state.token.lock().unwrap() = Some(token.into());
    }

    /// A queued upload of `owner`'s (recording folder `id` under `dir`).
    fn queued(dir: &std::path::Path, id: &str, owner: &crate::owner::Owner) -> crate::net::uploader::PendingUpload {
        crate::net::uploader::PendingUpload { client_ref: id.into(), dir: dir.join(id), primary: dir.join(id).join("recording.flac"), owner: Some(owner.clone()), ..Default::default() }
    }

    #[test]
    fn the_claim_row_adds_only_what_it_listed_in_the_sign_in_it_was_drawn_in_and_keep_waiting_lasts_one_sign_in() {
        use crate::net::sync::paths;
        use crate::net::uploader::UploadQueue;
        use crate::owner::Owner;
        let server = "https://ledger.example.test";
        let (ayesha, unknown, other) = (Owner::new(server, Some("ayesha@example.test")), Owner::new(server, None), Owner::new("https://other.example.test", None));
        let data = tempfile::tempdir().unwrap();
        let dir = data.path();
        let state = signed_in(dir, &ayesha, Some("AYESHA-TOKEN"));
        state.note_sign_in(server, &[], "D-1", "Mac").unwrap();
        UploadQueue { items: vec![queued(dir, "u1", &unknown), queued(dir, "u2", &unknown), queued(dir, "o1", &other)] }.save(&paths::uploads(dir)).unwrap();
        // The window's list says which ones the row offers; the row names Ayesha, its sign-in and what it lists.
        let listed: Vec<(String, bool)> = UploadQueue::load(&paths::uploads(dir)).ui_items(Some(&ayesha)).into_iter().map(|i| (i.id, i.claimable)).collect();
        assert_eq!(listed, [("u1".to_string(), true), ("u2".to_string(), true), ("o1".to_string(), false)]);
        let row = super::claim_state(&state).unwrap();
        assert_eq!((row.add_to.as_str(), row.hidden, row.ids.as_slice()), ("ayesha@example.test", false, ["u1".to_string(), "u2".to_string()].as_slice()));
        assert!(row.account.ends_with(" ayesha@example.test") && row.account.len() > " ayesha@example.test".len(), "{}", row.account);
        // Keep waiting: hidden for this sign-in only.
        super::claim_keep_waiting(&state).unwrap();
        assert!(super::claim_state(&state).unwrap().hidden);
        state.note_sign_in(server, &[], "D-1", "Mac").unwrap();
        assert!(!super::claim_state(&state).unwrap().hidden, "the next sign-in shows it again");
        // A row drawn in the sign-in before, even Ayesha's own, adds nothing.
        let before = std::fs::read(paths::uploads(dir)).unwrap();
        assert_eq!(super::claim(&state, &row.account, &row.ids).unwrap_err().to_string(), crate::owner::CLAIM_REFUSED);
        assert_eq!(std::fs::read(paths::uploads(dir)).unwrap(), before);
        // Drawn again; meanwhile another recording of a sign-in never read joins the queue: Add takes what the row listed.
        let row = super::claim_state(&state).unwrap();
        let mut queue = UploadQueue::load(&paths::uploads(dir));
        queue.items.push(queued(dir, "u3", &unknown));
        queue.save(&paths::uploads(dir)).unwrap();
        assert_eq!(super::claim(&state, &row.account, &row.ids).unwrap(), 2);
        let queue = UploadQueue::load(&paths::uploads(dir));
        assert_eq!(queue.sendable(Some(&ayesha)), ["u1", "u2"], "sent with her token");
        let claimable: Vec<String> = queue.ui_items(Some(&ayesha)).into_iter().filter(|i| i.claimable).map(|i| i.id).collect();
        assert_eq!(claimable, ["u3"], "the one it didn't list still waits, for the next row");
        assert_eq!(super::claim_state(&state).unwrap().ids, ["u3"]);
        // No row, and no claim, without a known account signed in here.
        let row = super::claim_state(&state).unwrap();
        *state.token.lock().unwrap() = None;
        assert_eq!(super::claim_state(&state), None);
        assert_eq!(super::claim(&state, &row.account, &row.ids).unwrap_err().to_string(), crate::owner::CLAIM_REFUSED);
        let unread = tempfile::tempdir().unwrap();
        let state = signed_in(unread.path(), &unknown, Some("TOKEN"));
        UploadQueue { items: vec![queued(unread.path(), "u1", &unknown)] }.save(&paths::uploads(unread.path())).unwrap();
        assert_eq!(super::claim_state(&state), None, "an account never read can't take them");
        assert!(super::claim(&state, " ", &["u1".to_string()]).is_err());
        // The commands: the row's state, Add with what the row showed (then the lists again) and Keep waiting, each
        // registered; the sign-in compared and the recordings taken under the queue lock, in one step.
        let commands = include_str!("commands.rs");
        let add = body(commands, "pub fn upload_claim(app: AppHandle, account: String, ids: Vec<String>) -> AppResult<usize>");
        assert!(at(add, "crate::actions::claim(&app.state::<AppState>(), &account, &ids)?;") < at(add, "crate::actions::claimed(&app);"), "{add}");
        let lib = include_str!("lib.rs");
        for name in ["commands::upload_claim_state,", "commands::upload_claim,", "commands::upload_claim_keep_waiting,"] {
            assert!(lib.contains(name), "{name}");
        }
        let claim = body(code(), "pub fn claim(");
        let lock = at(claim, "let _guard = state.queue_lock.lock()");
        assert!(lock < at(claim, "let now = state.signed_in_locked();"), "{claim}");
        assert!(at(claim, "claim_account(&settings, o) == account") < at(claim, "crate::owner::claim_listed(&state.data_dir, current.as_ref(), settings.server_url.as_deref(), ids)?"), "{claim}");
        assert!(at(body(code(), "pub fn claim_state("), "let _guard = state.queue_lock.lock()") < at(body(code(), "pub fn claim_state("), "let now = state.signed_in_locked();"));
    }

    #[test]
    fn a_claim_row_drawn_for_one_account_adds_nothing_once_another_is_signed_in() {
        // Security review: the account can change between the row being drawn and Add being pressed. The recordings go to
        // the account the row named, in the sign-in it was drawn in, or to nobody.
        use crate::net::sync::paths;
        use crate::net::uploader::UploadQueue;
        use crate::owner::Owner;
        let server = "https://ledger.example.test";
        let (ayesha, sara, unknown) = (Owner::new(server, Some("ayesha@example.test")), Owner::new(server, Some("sara@example.test")), Owner::new(server, None));
        let data = tempfile::tempdir().unwrap();
        let dir = data.path();
        let state = signed_in(dir, &ayesha, Some("AYESHA-TOKEN"));
        state.note_sign_in(server, &[], "D-1", "Mac").unwrap();
        UploadQueue { items: vec![queued(dir, "u1", &unknown), queued(dir, "u2", &unknown)] }.save(&paths::uploads(dir)).unwrap();
        let row = super::claim_state(&state).unwrap();
        assert_eq!(row.add_to, "ayesha@example.test");
        // Sara signs in; Add is pressed on Ayesha's row, before the new sign-in's id is kept and after.
        sign_in_as(&state, &ayesha, &sara, "SARA-TOKEN");
        let before = std::fs::read(paths::uploads(dir)).unwrap();
        assert_eq!(super::claim(&state, &row.account, &row.ids).unwrap_err().to_string(), crate::owner::CLAIM_REFUSED);
        state.note_sign_in(server, &[], "D-2", "Mac").unwrap();
        assert_eq!(super::claim(&state, &row.account, &row.ids).unwrap_err().to_string(), crate::owner::CLAIM_REFUSED);
        assert_eq!(std::fs::read(paths::uploads(dir)).unwrap(), before, "nothing moved");
        let queue = UploadQueue::load(&paths::uploads(dir));
        assert!(queue.sendable(Some(&sara)).is_empty() && queue.items.iter().all(|i| i.owner.as_ref() == Some(&unknown)), "they still wait");
        // Sara's own row names her.
        assert_eq!(super::claim_state(&state).unwrap().add_to, "sara@example.test");
    }

    #[test]
    fn a_recording_opens_a_server_session_only_in_the_sign_in_it_started_in() {
        // Security review: a session opened with the account signed in now would belong to it, while the recording's
        // deletions go with the account it started in. So a recording opens one only in its own sign-in: none after a
        // switch before its first caption, none for one started signed out, none for one never bound.
        use crate::owner::Owner;
        let server = "https://ledger.example.test";
        let (ayesha, sara) = (Owner::new(server, Some("ayesha@example.test")), Owner::new(server, Some("sara@example.test")));
        let data = tempfile::tempdir().unwrap();
        let state = signed_in(data.path(), &ayesha, Some("AYESHA-TOKEN"));
        super::bind_recording(&state, "rec-ayesha");
        let (_, opened) = super::session_client(&state, "rec-ayesha").expect("its own sign-in");
        assert_eq!((opened.number, opened.owner.as_ref()), (0, Some(&ayesha)));
        sign_in_as(&state, &ayesha, &sara, "SARA-TOKEN");
        let refused = super::session_client(&state, "rec-ayesha").map(|_| ()).unwrap_err();
        assert_eq!(refused.to_string(), crate::stt::CAPTIONS_UNAVAILABLE, "never under Sara's sign-in");
        assert!(super::session_client(&state, "rec-never-bound").is_err());
        // Started signed out: nothing to open with, and a sign-in afterwards is not the recording's.
        let out = tempfile::tempdir().unwrap();
        let state = signed_in(out.path(), &ayesha, None);
        super::bind_recording(&state, "rec-signed-out");
        assert!(matches!(super::session_client(&state, "rec-signed-out"), Err(crate::error::AppError::NotPaired)));
        sign_in_as(&state, &ayesha, &ayesha, "AYESHA-TOKEN");
        assert_eq!(super::session_client(&state, "rec-signed-out").map(|_| ()).unwrap_err().to_string(), crate::stt::CAPTIONS_UNAVAILABLE);
        // The opener takes its client only from there, before anything is asked of the server.
        let open = body(code(), "pub(crate) async fn ensure_server_session(");
        assert!(at(open, "let (api, now) = session_client(&state, &info.client_ref)?;") < at(open, "api.open_session(&request)"), "{open}");
        assert!(!open.contains("state.api()") && !open.contains("api_signed_in"), "{open}");
        let client = body(code(), "fn session_client(");
        assert!(at(client, "let (api, now) = state.api_signed_in()?;") < at(client, "Some(started) if started.number == now.number => Ok((api, now)),"), "{client}");
    }

    #[test]
    fn a_session_opened_as_its_recording_ended_is_deleted_for_the_sign_in_that_opened_it() {
        // Security review: captions open a session just as the recording stops (Orphan), and the stop flow has let go of
        // the recording's sign-in meanwhile. Looked up again, it would be missing and the deletion would go with whoever
        // is signed in now; it goes for the sign-in it was opened in.
        use crate::owner::Owner;
        let server = "https://ledger.example.test";
        let (ayesha, sara) = (Owner::new(server, Some("ayesha@example.test")), Owner::new(server, Some("sara@example.test")));
        let data = tempfile::tempdir().unwrap();
        let state = signed_in(data.path(), &ayesha, Some("AYESHA-TOKEN"));
        super::bind_recording(&state, "rec-ayesha");
        let (_, now) = super::session_client(&state, "rec-ayesha").unwrap();
        state.recording_sign_ins.forget("rec-ayesha");
        sign_in_as(&state, &ayesha, &sara, "SARA-TOKEN");
        assert!(state.recording_sign_ins.of("rec-ayesha").is_none(), "let go of: a lookup would find nothing");
        super::delete_sessions(&state, Some(&now), &["S-ORPHAN".into()]).unwrap();
        assert!(super::read_round(&state).discards.is_empty(), "never with Sara's token");
        sign_in_as(&state, &sara, &ayesha, "AYESHA-TOKEN");
        assert_eq!(super::read_round(&state).discards, ["S-ORPHAN"], "with Ayesha's");
        let open = body(code(), "pub(crate) async fn ensure_server_session(");
        let orphan = &open[at(open, "Attach::Orphan => {")..];
        assert!(orphan.contains("delete_sessions(&state, Some(&now), &[id])?;") && !orphan.contains("recording_sign_ins"), "{orphan}");
    }

    #[test]
    fn a_call_that_somebody_else_began_names_nobody_in_the_next_sign_in() {
        use crate::net::models::CallerDto;
        use crate::owner::Owner;
        let server = "https://ledger.example.test";
        let (ayesha, sara) = (Owner::new(server, Some("ayesha@example.test")), Owner::new(server, Some("sara@example.test")));
        let data = tempfile::tempdir().unwrap();
        let state = signed_in(data.path(), &ayesha, Some("AYESHA-TOKEN"));
        let bilal = CallerDto { name: Some("Bilal".into()), number: Some("+92 300 0000000".into()), source: None };
        super::bind_recording(&state, "rec-ayesha");
        state.recording_caller.set("rec-ayesha", bilal.clone());
        {
            let mut link = state.session_link.lock().unwrap();
            link.start("rec-ayesha");
            link.begin_stop();
        }
        // The shortcut that copies the last minutes follows the same rule.
        let named = || {
            let caller = super::caller_here(&state, "rec-ayesha");
            assert_eq!(super::whose_captions(&state).is_some(), caller.is_some());
            caller
        };
        assert_eq!(named(), Some(bilal.clone()), "her own call");
        // She signs out while it runs, then Sara signs in, then Ayesha again.
        {
            let _guard = state.queue_lock.lock().unwrap();
            state.end_sign_in(Some(ayesha.clone()));
            *state.token.lock().unwrap() = None;
        }
        assert_eq!(named(), None, "nobody is signed in");
        sign_in_as(&state, &ayesha, &sara, "SARA-TOKEN");
        assert_eq!(named(), None, "Sara sees a call, not with whom");
        sign_in_as(&state, &sara, &ayesha, "AYESHA-TOKEN");
        assert_eq!(named(), Some(bilal.clone()), "hers again");
        // Nobody signed in or out since it began, whoever that was.
        let out = tempfile::tempdir().unwrap();
        let state = signed_in(out.path(), &ayesha, None);
        super::bind_recording(&state, "rec-signed-out");
        state.recording_caller.set("rec-signed-out", bilal.clone());
        assert_eq!(super::caller_here(&state, "rec-signed-out"), Some(bilal));
        // Whoever shows or sends a caller asks there. The rules after a call are the recording's own.
        for (file, code) in [("commands.rs", include_str!("commands.rs")), ("madad/mod.rs", include_str!("madad/mod.rs")), ("madad/after.rs", include_str!("madad/after.rs")), ("assist/live.rs", include_str!("assist/live.rs"))] {
            assert!(code.contains("crate::actions::caller_here(&state, ") && !code.contains("recording_caller.of("), "{file}");
        }
        let own = code().split("\n#[cfg(test)]\nmod ").next().unwrap();
        assert_eq!(own.matches("recording_caller.of(").count(), 2, "here and in the rules after a call");
        assert!(body(own, "pub fn default_choice(").contains("recording_caller.of("));
    }

    #[test]
    fn what_becomes_of_somebody_else_s_call_is_no_habit_of_the_person_here() {
        use crate::after_call::CallChoice;
        use crate::owner::Owner;
        use crate::pending::PendingDecision;
        let server = "https://ledger.example.test";
        let (ayesha, sara) = (Owner::new(server, Some("ayesha@example.test")), Owner::new(server, Some("sara@example.test")));
        let data = tempfile::tempdir().unwrap();
        let state = signed_in(data.path(), &sara, Some("SARA-TOKEN"));
        crate::call_rules::save(data.path(), &state.sign_in_id().unwrap(), &crate::net::models::CallRules::default()).unwrap();
        let (folder, now) = (data.path().join("call"), chrono::Utc::now());
        let mut call = PendingDecision::recovered(folder.clone(), folder.join("recording.flac"), folder.join("mic.wav"), folder.join("system.wav"), 3_000, now, now, now);
        call.source_app = "whatsapp".into();
        let mut offered = |owner: Option<&Owner>| {
            call.owner = owner.cloned();
            super::offer_rule_for(&state, &call, CallChoice::Transcribe, true).is_some()
        };
        assert!(!offered(Some(&ayesha)) && !offered(Some(&ayesha)) && !offered(Some(&ayesha)));
        assert!(!offered(None), "her first");
        assert!(!offered(Some(&ayesha)) && offered(Some(&sara)), "her second");
    }

    #[test]
    fn a_title_a_project_or_a_language_is_changed_only_of_ones_own_recording() {
        // Looked at under the same lock as the change, so nobody signs in between; the project's name is asked for first,
        // and only for somebody who may change it.
        for (command, steps) in [
            ("pub fn pending_rename(", &["queue_lock.lock()", "files.may_change(id, crate::notifications::signed_in(&state).as_ref())?;", "files.rename(id, title)?"][..]),
            ("pub fn pending_set_language(", &["queue_lock.lock()", "files.may_change(id, crate::notifications::signed_in(&state).as_ref())?;", "files.set_language(id, language)?"]),
            ("pub async fn pending_assign_client(", &["files.may_change(id, crate::notifications::signed_in(&state).as_ref())?;\n    let client_name", "api.clients().await", "queue_lock.lock()", "files.may_change(id, crate::notifications::signed_in(&state).as_ref())?;\n        files.assign_client(", ]),
        ] {
            let text = body(code(), command);
            assert!(steps.iter().map(|step| at(text, step)).is_sorted(), "{text}");
        }
    }

    #[test]
    fn who_is_here_is_asked_for_while_a_call_s_words_are_left_out() {
        use crate::net::sync::paths;
        use crate::owner::Owner;
        use crate::pending::{PendingDecision, PendingStore};
        use crate::skipped::{SkipReason, SkippedCall, SkippedStore};
        let server = "https://ledger.example.test";
        let (ayesha, unread) = (Owner::new(server, Some("ayesha@example.test")), Owner::new(server, None));
        let call = |dir: &std::path::Path, owner: Option<&Owner>| {
            let (folder, now) = (dir.join("call"), chrono::Utc::now());
            let mut call = PendingDecision::recovered(folder.clone(), folder.join("recording.flac"), folder.join("mic.wav"), folder.join("system.wav"), 3_000, now, now, now);
            call.owner = owner.cloned();
            call
        };
        for (here, owner, left_out) in [(&unread, Some(&ayesha), true), (&unread, None, false), (&ayesha, Some(&ayesha), false), (&ayesha, None, false)] {
            for skipped in [false, true] {
                let data = tempfile::tempdir().unwrap();
                let state = signed_in(data.path(), here, Some("TOKEN"));
                let call = call(data.path(), owner);
                if skipped {
                    SkippedStore { items: vec![SkippedCall { decision: call, reason: SkipReason::TooShort, skipped_at: chrono::Utc::now() }] }.save(&paths::skipped(data.path())).unwrap();
                } else {
                    PendingStore { items: vec![call] }.save(&paths::pending(data.path())).unwrap();
                }
                let round = super::read_round(&state);
                assert_eq!((round.unread, round.waiting.len()), (left_out, 1), "{here:?} {owner:?} {skipped}");
            }
        }
        // With nothing at all to send: the round goes on to ask, as it does for an upload of somebody else.
        let cycle = body(code(), "async fn run_upload_cycle(");
        assert!(at(cycle, "let others_waiting = unread || uploads.held(current.as_ref()) > 0;") < at(cycle, "&& !(unknown && others_waiting) {\n        return;"), "{cycle}");
    }

    #[test]
    fn a_sign_in_cut_short_that_the_start_could_not_finish_holds_every_round_and_every_sign_in_until_it_is_finished() {
        let data = tempfile::tempdir().unwrap();
        let dir = data.path().to_path_buf();
        let server = "https://ledger.example.test";
        let a = crate::owner::Owner::new(server, Some("ayesha@example.test"));
        a.save(&dir).unwrap();
        crate::settings::Settings { server_url: Some(server.into()), ..Default::default() }.save(&dir.join("settings.json")).unwrap();
        let mut usage = crate::net::uploader::UsageQueue::default();
        usage.push(crate::net::models::UsageReport { report_id: "u-a".into(), ..Default::default() });
        usage.save(&crate::net::sync::paths::usage(&dir)).unwrap();
        crate::owner::begin_sign_in(&dir, server, &["sha256/NEW".to_string()]).unwrap();
        // held.json can't be written (its next copy is in the way): the start can't finish it.
        let blocked = crate::net::sync::paths::held(&dir).with_extension("json.tmp");
        std::fs::create_dir(&blocked).unwrap();
        let state = crate::AppState::load(dir.clone(), None);
        let unfinished = || *state.cut_short.lock().unwrap() != crate::owner::CutShort::Nothing;
        assert!(unfinished());
        let round = super::read_round(&state);
        assert!(matches!(&round.signed, Err(e) if e.to_string() == super::CUT_SHORT), "nothing goes");
        assert_eq!(crate::owner::Owner::load(&dir), Some(a.clone()), "nothing half done");
        // A sign-in now would have to finish it first, under the queue lock, and can't: it is refused, the mark kept.
        assert!(!state.finish_cut_short_locked());
        assert!(crate::owner::sign_in_cut_short(&dir));
        // Its mark going meanwhile is no sign that it is done.
        let mark = std::fs::read(crate::net::sync::paths::signing_in(&dir)).unwrap();
        std::fs::remove_file(crate::net::sync::paths::signing_in(&dir)).unwrap();
        assert!(!state.finish_cut_short_locked() && unfinished());
        std::fs::write(crate::net::sync::paths::signing_in(&dir), mark).unwrap();
        // Once it can be written, the next round finishes it first.
        std::fs::remove_dir(&blocked).unwrap();
        let round = super::read_round(&state);
        assert!(!unfinished() && !crate::owner::sign_in_cut_short(&dir));
        assert!(!matches!(&round.signed, Err(e) if e.to_string() == super::CUT_SHORT));
        assert!(round.usage.is_empty(), "Ayesha's usage waits for her");
        let settings = state.settings();
        assert!(settings.sign_in_id.is_some() && settings.pins == ["sha256/NEW"], "the sign-in's pins and a fresh id");
    }

    #[test]
    fn a_token_a_crash_left_for_another_server_is_forgotten_as_the_keychain_is_read() {
        // Security review: the keychain has a token for another server than the settings name (the app stopped before
        // they were kept): it never reaches memory, the keychain forgets it, and the queue stays the account's before.
        let data = tempfile::tempdir().unwrap();
        let dir = data.path().to_path_buf();
        let server = "https://ledger.example.test";
        let a = crate::owner::Owner::new(server, Some("ayesha@example.test"));
        a.save(&dir).unwrap();
        crate::settings::Settings { server_url: Some(server.into()), ..Default::default() }.save(&dir.join("settings.json")).unwrap();
        let mut usage = crate::net::uploader::UsageQueue::default();
        usage.push(crate::net::models::UsageReport { report_id: "u-a".into(), ..Default::default() });
        usage.save(&crate::net::sync::paths::usage(&dir)).unwrap();
        crate::owner::begin_sign_in(&dir, "https://other.example.test", &["sha256/OTHER".to_string()]).unwrap();
        let state = crate::AppState::load(dir.clone(), None);
        assert_eq!(*state.cut_short.lock().unwrap(), crate::owner::CutShort::Forget);
        state.token_store.save("OTHER-SERVER-TOKEN").unwrap();
        state.load_token();
        assert_eq!(*state.token.lock().unwrap(), None, "never used");
        assert_eq!(state.token_store.load().unwrap(), None, "forgotten");
        assert!(!crate::owner::sign_in_cut_short(&dir));
        assert_eq!(*state.cut_short.lock().unwrap(), crate::owner::CutShort::Nothing);
        assert_eq!(crate::owner::Owner::load(&dir), Some(a), "the queue stays Ayesha's for the next sign-in's hand-over");
        assert_eq!(crate::net::uploader::UsageQueue::load(&crate::net::sync::paths::usage(&dir)).items.len(), 1);
        assert_eq!(state.settings().server_url.as_deref(), Some(server));
    }

    #[test]
    fn a_round_reads_its_sign_in_with_the_queues_and_sends_nothing_more_once_another_sign_in_is_here() {
        // A sign-out or a sign-in as someone else while a round runs: what it sends, whose it is and the token it goes with
        // were read in one step under the queue lock, and nothing more goes once that sign-in has ended.
        let code = code();
        let round = body(code, "fn read_round(");
        let lock = at(round, "let _guard = state.queue_lock.lock()");
        // A sign-in a crash cut short is finished first, in the same step; until it is, the round has no client.
        let finished = at(round, "let signed = if state.finish_cut_short_locked() { state.api_signed_in_locked() } else { Err(AppError::msg(CUT_SHORT)) };");
        assert!(lock < finished, "{round}");
        for needle in [
            "state.api_signed_in_locked()",
            "let checked = state.owner_checked.load(Ordering::SeqCst);",
            "let read_for = state.read_for();",
            "let uploads = UploadQueue::load(&paths::uploads(data_dir));",
            "usage: UsageQueue::load(&paths::usage(data_dir)).items,",
            "DiscardQueue::load(&paths::discards(data_dir)).items,",
            "&crate::owner::held_sessions(data_dir),",
            "ends: EndQueue::load(&paths::ends(data_dir)).items,",
        ] {
            assert!(lock < at(round, needle), "{needle}");
        }
        assert_eq!(round.matches("queue_lock.lock()").count(), 1, "one lock for all of it: {round}");
        let cycle = body(code, "async fn run_upload_cycle(");
        // Nothing of it read again on its own: not the account, the client, or the sign-in a config read is for.
        for later in ["state.owner()", "state.api_signed_in()", "state.api()", "state.read_for()", "current_item("] {
            assert!(!cycle.contains(later), "{later}: {cycle}");
        }
        assert!(at(cycle, "read_round(&state);") < at(cycle, "let Ok((api, sign_in)) = signed else { return };"));
        assert!(cycle.contains("let mut current = sign_in.owner.clone();"), "{cycle}");
        // Right before each drain and the screens: that sign-in still the one here.
        for drain in ["drain_usage(&api, &usage)", "drain_discards_erasing(&api, &discards, &purge)", "drain_ends(&api, &ends)", "crate::screens::send(app, &api, current.as_ref())", "last_records.send(&api, current.as_ref(), workspace)"] {
            let sent = at(cycle, drain);
            let check = cycle[..sent].rfind("still_signed_in(&state, sign_in.number)").unwrap_or_else(|| panic!("{drain}"));
            assert!(!cycle[check..sent].contains(".await"), "{drain}: checked right before it");
        }
        // Each upload: its current copy, only as that sign-in's account and while it is the one here; else the round ends.
        let each = &cycle[at(cycle, "for id in pending_uploads {")..];
        assert!(at(each, "item_to_upload(app, &id, sign_in.number, current.as_ref())") < at(each, "upload_with(&api, &config, &mut item"));
        assert!(each.contains("Err(crate::owner::SignedInSince) => {"), "{each}");
        // What Undo takes back is deleted with this sign-in's token, or waits for its account.
        assert!(each.contains("discard_reached(app, session, &sign_in)") && !each.contains("queue_discard("), "{each}");
        // Once the account was asked for, the account and the queues are read again with the sign-in.
        let learned = at(cycle, "crate::owner::learn(&state, &api, sign_in.number).await");
        let again = at(cycle, "let again = read_round(&state);");
        assert!(learned < again && at(&cycle[again..], "if now.number != sign_in.number {") < at(&cycle[again..], "pending_uploads = uploads.sendable(current.as_ref());"));
        // The checks read the number under the queue lock a sign-in or sign-out moves it on under.
        let still = body(code, "fn still_signed_in(");
        assert!(at(still, "queue_lock.lock()") < at(still, "state.sign_in_number() == sign_in"));
        let item = body(code, "fn item_to_upload(");
        assert!(at(item, "queue_lock.lock()") < at(item, ".to_upload(id, sign_in, state.sign_in_number(), current)"));
        let reached = body(code, "fn discard_reached(");
        assert!(at(reached, "queue_lock.lock()") < at(reached, "let now = state.signed_in_locked();"));
        assert!(at(reached, "if now.number != asked.number {") < at(reached, "crate::owner::hold_discard(&state.data_dir, &owner, &session)"));
        // A stored copy keeps the owner a hand-over stamped on it meanwhile.
        assert!(body(code, "fn store_item(").contains("if queue.replace(item) {"));
    }
}

#[cfg(test)]
mod missing_sound_tests {
    use super::*;
    use crate::audio::missing_sound::{Missing, keep};
    use crate::net::models::MarkerDto;
    use crate::ui_flags::UiFlags;

    #[test]
    fn a_bookmark_for_missing_sound_comes_only_with_madads_switch_and_only_in_its_own_recording() {
        let flags = |on: bool| UiFlags::read_with(Some(&serde_json::json!({ crate::madad::FLAG: on, "live_assist": true })), false, false);
        let own = vec![MarkerDto { at_ms: 1_000, tag: None, note: Some("Price".into()) }];
        let of = "missing-sound-with-the-switch";
        keep(of, Missing { from_ms: 5_000, to_ms: 13_000, maybe: false });
        assert_eq!(with_missing_sound(&flags(false), own.clone(), of, "en"), own, "off: as before");
        assert_eq!(with_missing_sound(&UiFlags::default(), own.clone(), of, "en"), own, "before the first answer of the server: as before");
        let marked = with_missing_sound(&flags(true), own.clone(), of, "en");
        assert_eq!(marked.iter().map(|marker| marker.at_ms).collect::<Vec<_>>(), [1_000, 5_000]);
        assert_eq!(marked[1].note.as_deref(), Some("The computer’s sound was missing for 8 seconds"));
        assert_eq!(with_missing_sound(&flags(true), own.clone(), "another-recording-without-holes", "en"), own);
    }
}

#[cfg(test)]
mod record_here_tests {
    use super::{IntoProject, take_once_or};
    use std::sync::Mutex;

    fn code() -> &'static str {
        include_str!("actions.rs").split("\n#[cfg(test)]\nmod ").next().unwrap()
    }

    fn body<'a>(code: &'a str, start: &str) -> &'a str {
        let from = &code[code.find(start).unwrap_or_else(|| panic!("{start}"))..];
        &from[..from.find("\n}\n").unwrap()]
    }

    #[test]
    fn record_here_s_project_is_used_once_then_the_default_again() {
        let once = Mutex::new(Some("acme".to_string()));
        assert_eq!(take_once_or(&once, || Some("default".into())).as_deref(), Some("acme"));
        assert_eq!(take_once_or(&once, || Some("default".into())).as_deref(), Some("default"), "the next recording goes to the default project");
        assert_eq!(take_once_or(&once, || None), None);
    }

    #[test]
    fn only_record_here_s_project_counts_as_picked_the_default_one_never_does() {
        // Who has the share link of a project sees a picked recording at once (contract 2.0.0-dt).
        let once = Mutex::new(Some(IntoProject::picked("acme".into())));
        let default = || Some(IntoProject::by_itself("default".into()));
        assert_eq!(take_once_or(&once, default), Some(IntoProject { id: "acme".into(), is_picked: true }));
        assert_eq!(take_once_or(&once, default), Some(IntoProject { id: "default".into(), is_picked: false }));
        assert!(body(code(), "pub(crate) fn recording_project(").contains("state.settings().client_id.clone().map(IntoProject::by_itself)"));
        // A picked project that is gone when the session is opened: the person's choice all the same (2.0.0-dv).
        let opens = body(code(), "pub(crate) async fn ensure_server_session(");
        assert!(opens.contains("request.client_id = client;") && !opens.contains("client_picked &="), "{opens}");
        // Nothing else says so: every other way that sets a project for the next start hands on what it was told.
        for (file, sets) in [("app_life/goes_on.rs", "clone_from(&was.project)"), ("said_yes/gate.rs", "= wants.project;")] {
            let other = std::fs::read_to_string(std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("src").join(file)).unwrap();
            assert!(other.contains(sets) && !other.contains("IntoProject::picked("), "{file}");
        }
    }

    #[test]
    fn both_ways_a_recording_starts_take_record_here_s_project() {
        // A call (a meeting's app) and a recording in the room both start through Record now; each files the recording
        // into Record here's project when there is one, else the default one.
        let code = code();
        let call = body(code, "pub async fn start_call_recording_with(");
        assert!(call.contains("let client_id = recording_project(&state);"), "{call}");
        let room = body(code, "fn start_microphone_or_sound(");
        assert!(room.contains("source_app, recording_project(&state), Some(BY_HAND_WAITS), &|| !is_read() && !is_stopped()) {"), "{room}");
        assert!(!call.contains("settings().client_id") && !room.contains("settings().client_id"));
    }

    #[test]
    fn record_here_never_stops_a_recording_and_forgets_its_project_after_the_start() {
        let into = body(code(), "pub async fn record_into(");
        let refuse = into.find("if in_sight(&state).is_some() {").expect("refused while the person sees one");
        let set = into.find("= Some(IntoProject::picked(client_id));").expect("the project for the next start");
        let start = into.find("let started = record_now(app).await;").expect("Record now's start");
        let forget = into.rfind(".take();").expect("forgotten after");
        assert!(refuse < set && set < start && start < forget, "{into}");
    }
}
