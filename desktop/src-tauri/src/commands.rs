//! IPC commands for the React UI. Tokens and provider credentials never cross this boundary.

use std::collections::HashMap;

use serde::Serialize;
use tauri::ipc::Channel as IpcChannel;
use tauri::{AppHandle, Emitter, Manager, State, WebviewWindow};

use crate::AppState;
use crate::error::{AppError, AppResult};
use crate::net::api::ApiClient;
use crate::net::models::OpenedMany;
use crate::net::sync::{LibraryCache, paths};
pub use crate::net::models::BudgetState;
use crate::net::uploader::{UploadItem, UploadQueue};
use crate::overlay::geometry::RectPx;
use crate::overlay::HitRegions;
use crate::pending::{DecisionFiles, PendingItem};
use crate::tray::TrayState;
use crate::settings::Settings;
use crate::shortcuts::{self, Action};
use crate::stt::captions::{CaptionEvent, CaptionHub};

#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct AppStatus {
    pub paired: bool,
    pub server_url: Option<String>,
    pub device_name: Option<String>,
    /// This sign-in's id, made at each sign-in (none while signed out): see Settings.sign_in_id.
    pub sign_in: Option<String>,
    pub pinned: bool,
    pub recording: Option<crate::audio::RecordingInfo>,
    pub captions_live: bool,
    /// The running recording captures screens (a call with screen moments on): Capture screen now is offered.
    pub screens_on: bool,
    pub dictation_active: bool,
    pub auto_mode: bool,
    pub pending_uploads: usize,
    pub upload_errors: Vec<String>,
    pub shortcut_errors: Vec<(Action, String)>,
    pub levels: [f32; 2],
    pub platform: &'static str,
    pub failed_uploads: usize,
    pub budget: BudgetState,
    pub paused: bool,
    pub elapsed_ms: u64,
    pub pill_hidden: bool,
    pub pending_decisions: usize,
    /// Those the server doesn't know (no session for them): the rail and the Dock add only these to the server's badge.
    pub pending_decisions_here: usize,
    pub tray_state: TrayState,
    /// What the workspace's plan and the person's role allow (v1.5).
    pub plan: crate::plan::PlanInfo,
    /// This Windows version has no per-app capture: the sentence the Record page and Settings show (Phase 1B).
    pub system_audio_note: Option<&'static str>,
    /// The running recording's devices: one that is gone, or news of a change (Phase 1B).
    pub device_note: Option<crate::audio::devices::DeviceNote>,
    /// The last Ready check (Phase 1C): ready to record calls, and how many problems; none before the first check.
    pub calls_ready: Option<bool>,
    pub ready_problems: usize,
    /// A call goes on with nothing recording it, after its "Record?" question: "Record this call?" in the window's status
    /// line, as in the menu bar icon's menu ([`crate::detect::record_offered`]).
    pub call_offered: bool,
    /// What the server says to every app (v1.6, P2.7): an update this version needs, an announcement, maintenance,
    /// and why uploads are waiting.
    pub server: crate::server_notice::ServerNotices,
    /// Said once after "Keep automatically" became Ask me ([`crate::settings::AFTER_CALL_NOTICE`]); none otherwise.
    pub after_call_notice: Option<&'static str>,
    /// Said once after the v2.0 update, on the main window, with Hide ([`crate::privacy::share::SHARE_NOTICE`]).
    pub share_notice: Option<&'static str>,
    /// Said once after "Private during calls" was turned on for someone who had the live words shown (V23-11).
    pub private_calls_notice: Option<&'static str>,
    /// The person's storage as the server last said it (contract 2.0.0-al); none before the first answer, from an older
    /// server, or signed out.
    pub storage: Option<crate::storage::StorageSpace>,
    /// The recordings kept on this computer because the storage is full: how many, and their size.
    pub storage_held: crate::storage::HeldSummary,
    /// What the assistant is doing, as the menus say it (`assist::stop`): the menu bar's Call menu follows it.
    pub assistant: crate::assist::stop::Assistant,
    /// The four windows in screen shares now, with `ca_privacy_v2` ([`share_windows_now`]): the Call menu's Show in
    /// Screen Shares › follows it.
    pub share_windows: Option<crate::tray::ShareWindows>,
}

/// The four windows in screen shares now, with `ca_privacy_v2` (V23-11): shown or not, open or not, whether a hidden one's
/// flag held, and the line under them; none without the flag. The tray's Show in Screen Shares ›, the menu bar's and the
/// pill's read it. No system call: what the last setting answered (macOS) or the watch read back (Windows).
pub fn share_windows_now(app: &AppHandle) -> Option<crate::tray::ShareWindows> {
    use crate::privacy::share::ShareFlag;
    if !crate::privacy::privacy_v2(app) {
        return None;
    }
    let choice = crate::privacy::choice_now(app);
    let flag = crate::privacy::SystemFlag { app: app.clone() };
    let windows: Vec<crate::tray::ShareWindow> = crate::privacy::share::Pinned::ALL
        .into_iter()
        .map(|which| {
            let shown = choice.shown(which);
            let held = shown || flag.set_share_flag(which.label(), true);
            crate::tray::ShareWindow { which, shown, open: app.get_webview_window(which.label()).is_some(), held }
        })
        .collect();
    let line = crate::tray::unticked_line(&windows, crate::privacy::reach_now(app));
    Some(crate::tray::ShareWindows { windows, line, names: crate::assist::stop::names(app) })
}

/// The pill's More › Show in screen shares › one of the four windows (V23-11): the same pick as the menu bar's, run by the
/// core (`native_menu::CoreStep::ToggleShare`), so the pill changes another window's switch only through the core's
/// routing, never through a window's own command.
#[tauri::command]
pub async fn pill_share_window(app: AppHandle, which: crate::privacy::share::Pinned) -> AppResult<()> {
    let Some(id) = crate::native_menu::item_id(&crate::native_menu::Pick::of(crate::native_menu::share_action(which))) else { return Ok(()) };
    crate::native_menu::picked(&app, &id).await
}

/// [`share_windows_now`] for the pill's More (V23-11).
#[tauri::command]
pub fn privacy_share_windows(app: AppHandle) -> Option<crate::tray::ShareWindows> {
    share_windows_now(&app)
}

pub fn status(app: &AppHandle) -> AppStatus {
    // Taken before anything is read: the tray drawing from a later read always wins over an earlier one queued behind it.
    let generation = crate::tray::next_generation();
    let state = app.state::<AppState>();
    let settings = state.settings();
    let queue = UploadQueue::load(&paths::uploads(&state.data_dir));
    // Recordings that wait for another account are not on their way (v1.5).
    let active = queue.sendable(state.owner().as_ref()).len();
    let budget = {
        let config = state.server_config.lock().unwrap_or_else(|p| p.into_inner());
        BudgetState::from_usage(config.as_ref().and_then(|c| c.usage.as_ref()), state.budget_blocked.load(std::sync::atomic::Ordering::SeqCst))
    };
    let recording = state.capture.info();
    let paused = state.capture.is_paused();
    let pill_hidden = state.pill_hidden.load(std::sync::atomic::Ordering::SeqCst);
    // Only recordings that wait for the person: one whose after-call chip counts down needs nothing (v1.5).
    let decisions = DecisionFiles::in_dir(&state.data_dir).load();
    let (pending_decisions, pending_decisions_here) = (decisions.waiting(), decisions.waiting_here());
    let tray_state = crate::tray::tray_state(recording.is_some(), paused, pending_decisions, queue.failed(), budget == BudgetState::Reached, active > 0);
    let mic_note = recording.as_ref().is_some_and(|r| crate::call_guard::is_mic_note(r.mode, &r.source_app));
    let (calls_ready, ready_problems) = {
        let ready = state.ready.lock().unwrap_or_else(|p| p.into_inner());
        (ready.as_ref().map(|r| r.ready), ready.as_ref().map_or(0, |r| r.problems().count()))
    };
    let main_share = Some(match settings.main_share_hide.filter(|h| crate::privacy::share::main_hidden(Some(h), crate::privacy::now_ms())) {
        Some(hide) => crate::tray::MainShare::Hidden(crate::privacy::share::menu_line(&hide, chrono::Local::now())),
        None => crate::tray::MainShare::Shown,
    });
    let hidden = app.try_state::<crate::privacy::Privacy>().and_then(|p| crate::tray::hidden_line(&p));
    let held_back = app.try_state::<crate::privacy::Privacy>().and_then(|p| p.held_back().first().map(|l| crate::privacy::held_back_line(l)));
    // While the account's call rules decide (2.0.0-w), calls record by themselves unless its After each call is Don't record.
    let auto_mode = crate::call_rules::records_by_themselves(&state, &settings);
    let auto_locked = crate::call_rules::kept(&state).is_some() && state.lock.is_locked();
    let storage = state.storage.lock().unwrap_or_else(|p| p.into_inner()).space.clone().filter(|_| state.is_paired());
    let offer = state.detect.offer().filter(|_| recording.is_none() && state.is_paired());
    let switches = crate::tray::Switches {
        captions: state.stream.captions_on(),
        auto: auto_mode,
        auto_locked,
        calls_ready: calls_ready.filter(|_| state.is_paired()),
        call_offered: offer.is_some(),
        main_share,
        held_back,
        hidden,
        translate: crate::translate::is_running(),
        storage: crate::storage::tray_line(storage.as_ref()),
        assistant: crate::assist::stop::said(),
        names: crate::assist::stop::names(app),
        share_windows: share_windows_now(app),
        call_window: recording.as_ref().is_some_and(|r| r.mode == crate::audio::RecordingMode::Call) && crate::overlay::call::switched_on(),
    };
    // Calls that will not be recorded show on the icon itself, not only in its menu (Phase 1C).
    let tray_state = crate::tray::with_readiness(tray_state, switches.calls_ready == Some(false) && state.viewer_refusal().is_none());
    // A call nobody answered the question of goes on, and nothing records it.
    let tray_state = crate::tray::with_missed_call(tray_state, offer.is_some_and(|o| o.missed));
    // The person's storage almost full or full (2.0.0-al): the dot, and its line in the menu.
    let tray_state = crate::tray::with_storage(tray_state, storage.as_ref());
    crate::tray::update(app, generation, tray_state, paused, mic_note, pending_decisions, switches.clone(), state.viewer_refusal());
    // The Dock icon's number follows the calls waiting (FIX-11).
    crate::dock::follow_with(app, pending_decisions_here);
    // The taskbar's Jump List follows the moment as the Dock's menu does (Stop recording, Stop voice note, Stop hiding).
    crate::taskbar::tasks_follow(app, crate::taskbar::JumpMoment {
        recording: recording.is_some(),
        mic_note,
        can_record: state.viewer_refusal().is_none(),
        hiding: matches!(switches.main_share, Some(crate::tray::MainShare::Hidden(_))),
    });
    // With the main window closed, the menu bar's own commands follow the status too (Pause or Resume Recording…).
    #[cfg(target_os = "macos")]
    crate::app_menu::core_follow(app);
    AppStatus {
        paired: state.is_paired(),
        sign_in: state.sign_in_id(),
        server_url: settings.server_url.clone(),
        device_name: settings.device_name.clone(),
        pinned: !settings.pins.is_empty(),
        recording,
        captions_live: state.stream.captions_on(),
        // Capture screen now is offered exactly while the running recording captures screens (none while they're off).
        screens_on: state.capture.is_recording() && state.screens.on(),
        dictation_active: crate::dictation::is_active(app),
        auto_mode,
        pending_uploads: active,
        upload_errors: queue.items.iter().filter(|i| !i.is_failed()).filter_map(|i| i.last_error.clone()).collect(),
        shortcut_errors: state.shortcut_errors.lock().unwrap().clone(),
        levels: state.capture.levels(),
        platform: if cfg!(windows) { "windows" } else if cfg!(target_os = "macos") { "macos" } else { "other" },
        failed_uploads: queue.failed(),
        budget,
        paused,
        elapsed_ms: state.capture.elapsed_ms(),
        pill_hidden,
        pending_decisions,
        pending_decisions_here,
        tray_state,
        plan: state.plan_info(),
        system_audio_note: crate::audio::platform::system_audio_note(),
        calls_ready,
        ready_problems,
        call_offered: switches.call_offered,
        device_note: state.device_status.lock().unwrap_or_else(|p| p.into_inner()).note(std::time::Instant::now()),
        server: state.server_notices(),
        after_call_notice: settings.after_call_notice.then_some(crate::settings::AFTER_CALL_NOTICE),
        share_notice: settings.share_notice.then_some(crate::privacy::share::SHARE_NOTICE),
        private_calls_notice: (settings.private_calls_notice && crate::privacy::privacy_v2(app)).then_some(crate::privacy::share::PRIVATE_CALLS_NOTICE),
        storage,
        storage_held: crate::storage::held_summary(&queue),
        assistant: switches.assistant,
        share_windows: switches.share_windows.clone(),
    }
}

/// The answer to the After a call notice: Always transcribe (one tap), or closed (Ask me stays). Said once either way.
#[tauri::command]
pub async fn after_call_notice_answer(app: AppHandle, always_transcribe: bool) -> AppResult<AppStatus> {
    let state = app.state::<AppState>();
    // While the account's rules decide (2.0.0-w), Always transcribe is the account's After each call.
    let account = always_transcribe && crate::call_rules::kept(&state).is_some();
    if account {
        crate::call_rules::set_after_call(&app, crate::call_rules::ALWAYS_TRANSCRIBE).await?;
    }
    let settings = state.update_settings(|s| {
        s.after_call_notice = false;
        if always_transcribe && !account {
            s.after_call = crate::settings::AfterCall::AlwaysTranscribe;
        }
    })?;
    let _ = app.emit("settings:changed", &settings);
    Ok(status(&app))
}

/// "Auto-record calls & meetings" from the window (the Record and Live menus, Home): one way for every control, the
/// tray's (the account's After each call while its rules are kept, this computer's own switch otherwise).
#[tauri::command]
pub async fn auto_record_set(app: AppHandle, on: bool) -> AppResult<AppStatus> {
    crate::call_rules::set_auto_record(&app, on).await?;
    Ok(status(&app))
}

/// Main-window material and system accent (C2).
#[tauri::command]
pub fn window_appearance() -> crate::material::Appearance {
    crate::material::appearance()
}

/// The native title bar and window material follow the app's theme (`light`, `dark` or `system`).
#[tauri::command]
pub fn set_window_theme(app: AppHandle, theme: String) {
    crate::material::set_theme(&app, &theme);
}

#[tauri::command]
pub fn app_status(app: AppHandle) -> AppStatus {
    status(&app)
}

/// Pairs with a server using the one-time code (typed) or the QR payload JSON.
#[tauri::command]
pub async fn pair_device(app: AppHandle, server_url: String, code: String, device_name: String) -> AppResult<AppStatus> {
    let (server_url, code, pins) = if code.trim_start().starts_with('{') {
        let payload: serde_json::Value = serde_json::from_str(code.trim())?;
        let url = payload["url"].as_str().unwrap_or(&server_url).to_string();
        let pins = payload["pins"].as_array().map(|a| a.iter().filter_map(|p| p.as_str().map(String::from)).collect()).unwrap_or_default();
        (url, payload["code"].as_str().unwrap_or_default().to_string(), pins)
    } else {
        (server_url, code, Vec::<String>::new())
    };
    let name = device_name_or_default(&device_name);

    // Pairing uses the pins from the QR (when scanned); typed codes rely on WebPKI until the server sends pins.
    let api = ApiClient::new(&server_url, &pins, None)?.with_install_id(Some(app.state::<AppState>().install_id()));
    let registered = api.register(code.trim(), &name, this_platform(), &os_version()).await?;
    adopt_registration(&app, &api, registered, pins).await
}

/// `platform` as the server knows this computer.
fn this_platform() -> &'static str {
    if cfg!(target_os = "macos") { "macos" } else if cfg!(windows) { "windows" } else { "linux" }
}

/// This computer's token from pairing or a sign-in (both answer like `POST /api/devices/register`): kept in the
/// keychain, the server, pins and device remembered, the config applied, the queue and the library started. When the
/// token is another account's than the last one here, what that account left in the queue is kept for it (`owner`).
async fn adopt_registration(app: &AppHandle, api: &ApiClient, registered: crate::net::models::RegisterResponse, pins: Vec<String>) -> AppResult<AppStatus> {
    let state = app.state::<AppState>();
    // The server's list wins over the pairing code's, which may be older; one with no readable pin keeps the code's.
    let final_pins = crate::net::pinning::follow_server(&pins, registered.config.pins.as_deref());
    // Whose token this is; an account that could not be read now is asked for again by the upload worker.
    let account = ApiClient::new(api.base_url(), &final_pins, Some(registered.token.clone()))?.account().await;
    // Whether the server answered (an account, or that it has none): an account it could not tell is not "none".
    let read = account.is_ok();
    let incoming = crate::owner::Owner::new(api.base_url(), account.ok().flatten().as_ref().map(|a| a.email.as_str()));
    // The keychain first, outside the queue's lock (it may be slow, or ask the person): the token the app uses is the one
    // in memory, set under the lock below. A keychain that refuses leaves everything as it was; so does a queue that
    // can't be handed over, the keychain given back the token before (`restore_token`).
    // One sign-in at a time from here until its mark is gone: the mark's entries follow the keychain's writes in order.
    // A sign-out waits for it too (`unpair`).
    let one_at_a_time = state.sign_in_lock.lock().await;
    // A sign-in a crash cut short that is not finished yet is finished first (its queue set aside for its account), under
    // the queue lock: a new sign-in never takes over its mark or its token before that. Then the token before and the
    // sign-in it is, which a failure below gives back to the keychain while they are still the ones here.
    let previous = {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        if !state.finish_cut_short_locked() {
            return Err(AppError::msg(LAST_SIGN_IN_UNFINISHED));
        }
        TokenBefore::now(&state)
    };
    let ends = crate::sign_outs::of(&state);
    let theirs = state.api();
    let same_person = crate::owner::same_person(state.owner().as_ref(), &incoming);
    // Its mark next, kept before the token is, naming the server the token is for: a crash before the queue is handed over
    // is finished at the next start as a sign-in whose account is not read yet, or its token is forgotten when it may be
    // another server's (`owner::cut_short`), so the queue before never goes with this token. A mark an earlier sign-in
    // left stays.
    let signing_in = crate::owner::begin_sign_in(&state.data_dir, api.base_url(), &final_pins)?;
    if let Err(e) = state.token_store.save(&registered.token) {
        forget_sign_in_mark(&state.data_dir, &signing_in, false);
        return Err(AppError::Keychain(e));
    }
    // A call that is read only was the sign-in before's: it ends with that one's token (outside the queue's lock, which it takes).
    crate::read_only::app::end(app);
    // What a hand-over that failed failed with, and whether settings.json is the sign-in before's again.
    let handed: Result<(), (AppError, bool)> = {
        // Held until the new sign-in's id is noted: whatever reads the sign-in id and the token under this lock
        // (call_prefs) finds both of the last sign-in or both of this one, never one of each.
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        let outgoing = state.owner();
        let before = state.settings();
        // The sign-in that ends now; a recording that started a moment ago and is not bound yet started in it. Every
        // recording it started whose decision is not stored yet gets its account written beside its audio, in the
        // hand-over, so a crash later never puts it back as the next account's (`owner::recovered_owner`).
        let ending = state.signed_in_locked();
        if let Some(recording) = state.capture.info() {
            state.recording_sign_ins.bind(&recording.client_ref, ending.clone());
        }
        let started_here = state.recording_sign_ins.started_in(ending.number);
        // Every step that can fail comes before the token in memory changes, and a failure takes back what was done:
        // the settings (`restore_sign_in`) here, the keychain below. The sign-in before ends as the account it was: its
        // live sessions' usage stays its own (or waits when that account was never read; a sign-out whose stamping
        // failed is stamped again here); this sign-in's server, pins, device and a fresh id are kept (what the window
        // kept for the last one is not this one's); then the queue is handed over (account.json names this one last).
        // All of it or none: a step that fails leaves every queue file as it was (`owner::all_or_nothing`).
        let taken_over = crate::owner::all_or_nothing(&state.data_dir, || {
            crate::owner::note_recording_owners(&paths::recordings(&state.data_dir), &started_here, outgoing.as_ref(), before.sign_in_id.as_deref())
                .and_then(|()| crate::owner::sign_in_ends(&state.data_dir, outgoing.as_ref()))
                .and_then(|()| state.note_sign_in(api.base_url(), &final_pins, &registered.device.id, &registered.device.name))
                .and_then(|_| crate::owner::hand_over(&state.data_dir, outgoing.as_ref(), &incoming, read))
        });
        match taken_over {
            Err(e) => {
                // A settings file that could not be written was changed in memory all the same: as it was again, on
                // disk too when it can be written.
                let settings_back = state.restore_sign_in(&before).is_ok();
                Err((e, settings_back))
            }
            Ok(_) => {
                // What was asked for in the sign-in before is told from what this one asks: ended as the account it was,
                // read before the hand-over remembered this one.
                crate::owner::forget_person_before(&state.data_dir, outgoing.as_ref(), &incoming);
                state.end_sign_in(outgoing.clone());
                state.owner_checked.store(read, std::sync::atomic::Ordering::SeqCst);
                // The last sign-in's call choices waiting to be sent (2.0.0-x), the offers counted and the one waiting for
                // it go (its id went above), before the new token is in place.
                crate::call_prefs::retire_waiting(&state);
                *state.token.lock().unwrap() = Some(registered.token);
                Ok(())
            }
        }
    };
    if let Err((e, settings_back)) = handed {
        roll_back_keychain(&state, previous, settings_back, &signing_in);
        return Err(e);
    }
    // account.json names this sign-in now, and its token replaced any a sign-in before it kept: their marks go.
    forget_sign_in_mark(&state.data_dir, &signing_in, true);
    state.cut_short_replaced();
    // Live Assist of a call that runs is the sign-in before's, whoever signed in: it ends, and the recording goes on. (Of the
    // same person the server takes only the new key from now on.)
    crate::assist::live::sign_in_ends(app, if same_person { state.api() } else { theirs });
    // No PIN of before opens this sign-in, whoever set it there: also who signs in over their own sign-in sets one again. The list
    // behind it is empty by then (nothing waits here; one that is read just now goes below).
    if !same_person && let Ok(mut library) = state.library.try_lock() {
        *library = LibraryCache::default();
    }
    let lock_ended = end_app_lock(app);
    drop(one_at_a_time);
    crate::sign_outs::replaced(&state, ends);
    // Live Translate asks for its keys in the sign-in before: it stops, whoever signed in (outside the queue's lock: it
    // closes its window).
    stop_live_translate(app);
    // So does the second hearing of a call that runs: its ticket is the last sign-in's.
    crate::madad::sign_in_ends();
    // What is in memory of the last person goes as with a sign-out (their files went under the lock above): a dictation that
    // still runs ends without a text, and a refresh of their list that was on its way leaves nothing behind.
    if !same_person {
        crate::dictation::cancel(app);
        crate::said_yes::gate::forget();
        {
            let mut library = state.library.lock().await;
            *library = LibraryCache::default();
            let _ = std::fs::remove_file(paths::library(&state.data_dir));
        }
        crate::after_call_card::clear_everything_shown(app);
        crate::taskbar::recent_now(app);
    } else {
        // Their own dictation goes on through it, and its text into their list.
        state.dictation_sign_in.store(state.sign_in_number(), std::sync::atomic::Ordering::SeqCst);
    }
    // Another account may be signing in: the last one's recordings in windows of their own close.
    crate::recording_window::close_all(app);
    crate::madad::page_window::close(app);
    // Another account may be signing in: the last one's storage, its refusals and their waits go.
    crate::storage::forget(app);
    // Another account may be signing in: the last one's WhatsApp share copies and kept pictures go.
    forget_whatsapp_shares(app);
    forget_avatars(app);
    // Its choices still count, its words are for its own person only.
    crate::actions::refresh_after_call(app);
    state.apply_config(registered.config, &state.read_for());
    state.upload_notify.notify_one();
    let _ = refresh_library_inner(app).await;
    if lock_ended {
        // About this sign-in: the window that starts anew for it keeps only this one.
        let _ = app.emit("app:toast", serde_json::json!({"text": crate::words::tr(LOCK_ENDED), "ofSignIn": true}));
    }
    Ok(status(app))
}

/// Said after a sign-in that ended an app lock (`end_app_lock`).
const LOCK_ENDED: &str = "App lock is off after a new sign-in. You can set a PIN in Settings.";

/// Why a sign-in waits: a sign-in a crash cut short could not be finished yet (its queue could not be set aside).
const LAST_SIGN_IN_UNFINISHED: &str = "The last sign-in on this computer could not be finished yet. Restart EchoLedger, then sign in again.";

/// The mark of a sign-in being taken over goes (`owner::sign_in_done`; `handed`: with the marks of sign-ins before it). One
/// that stays is dealt with as a sign-in cut short at the next start, which keeps the queue for its account all the same.
fn forget_sign_in_mark(data_dir: &std::path::Path, id: &str, handed: bool) {
    if let Err(e) = crate::owner::sign_in_done(data_dir, id, handed) {
        eprintln!("[echoledger] the mark of a sign-in stays until the next start: {e}");
    }
}

/// The token in memory and the sign-in's number as a sign-in begins (`adopt_registration`), read under the queue lock.
struct TokenBefore {
    token: Option<String>,
    sign_in: u64,
}

impl TokenBefore {
    fn now(state: &AppState) -> Self {
        Self { token: state.token.lock().unwrap_or_else(|p| p.into_inner()).clone(), sign_in: state.sign_in_number() }
    }

    /// Nobody signed in or out since: the same token in memory, the same sign-in.
    fn still_here(&self, state: &AppState) -> bool {
        let now = Self::now(state);
        now.token == self.token && now.sign_in == self.sign_in
    }
}

/// The keychain after a sign-in that could not take over (`id`, its mark; `before`, as it began). With settings.json the
/// sign-in before's again (`settings_back`) and that sign-in still the one here, it gets the token before back, and the
/// mark goes once both are back. Else the keychain forgets the token and the mark stays for the next start
/// (`owner::cut_short`): settings that could not be written back may still name this sign-in's server, where the token
/// before must never go, and after a sign-out (or another sign-in) the token before is not this computer's any more.
fn roll_back_keychain(state: &AppState, before: TokenBefore, settings_back: bool, id: &str) {
    // Looked at under the queue lock, as a sign-out or a sign-in changes them. Both hold `sign_in_lock` while they do, as
    // the sign-in rolled back here still does: nothing changes them before the keychain is written.
    let still_here = {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        before.still_here(state)
    };
    let store = state.token_store.as_ref();
    if !settings_back || !still_here {
        if let Err(e) = store.forget() {
            eprintln!("[echoledger] the keychain kept the new sign-in's token, which the next start deals with: {e}");
        }
        return;
    }
    if restore_token(store, before.token) {
        forget_sign_in_mark(&state.data_dir, id, false);
    }
}

/// The keychain gets back the token of the sign-in before (none: forgotten) when a new one could not take over: the token
/// kept never goes with a queue that is not its account's. True when it has it back.
fn restore_token(store: &dyn crate::net::keychain::TokenStore, previous: Option<String>) -> bool {
    let restored = match previous {
        Some(token) => store.save(&token),
        None => store.forget(),
    };
    if let Err(e) = &restored {
        eprintln!("[echoledger] the keychain kept the new sign-in's token: {e}");
    }
    restored.is_ok()
}

/// Live Translate stops (its window closes, the tray stops saying listening) when the account it asks for keys as goes:
/// a sign-out, or a sign-in as someone else. Nothing when it is off.
fn stop_live_translate(app: &AppHandle) {
    if crate::translate::current_feed().is_some() {
        crate::translate::stop(app);
        crate::actions::emit_status(app);
    }
}

/// What a sign-in came to (v1.5): signed in, the account wants its two-factor code, or the server only pairs.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum SignInResult {
    SignedIn,
    OtpRequired,
    PairingOnly,
}

#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct SignInOutcome {
    pub result: SignInResult,
    pub status: Option<AppStatus>,
}

/// The pins remembered for `server_url` (signed out of the same server before), else none: WebPKI until the server
/// sends its pins with the token.
fn known_pins(state: &AppState, server_url: &str) -> Vec<String> {
    let settings = state.settings();
    let same = settings.server_url.as_deref().is_some_and(|s| s.trim().trim_end_matches('/') == server_url.trim().trim_end_matches('/'));
    if same { settings.pins } else { Vec::new() }
}

/// Signs this computer in with the account's email and password (docs/API.md "Signing in with an account"); `otp` is
/// the two-factor code once the server asked for it.
#[tauri::command]
pub async fn sign_in_password(app: AppHandle, server_url: String, email: String, password: String, otp: Option<String>, device_name: String) -> AppResult<SignInOutcome> {
    let state = app.state::<AppState>();
    let name = device_name_or_default(&device_name);
    let pins = known_pins(&state, &server_url);
    let api = ApiClient::new(&server_url, &pins, None)?.with_install_id(Some(state.install_id()));
    let otp = otp.map(|o| o.trim().replace(' ', "")).filter(|o| !o.is_empty());
    let sign_in = crate::net::models::PasswordSignIn { email: email.trim(), password: &password, otp: otp.as_deref(), name: &name };
    match api.sign_in_password(&sign_in, this_platform(), &os_version()).await {
        Ok(crate::net::models::PasswordAnswer::OtpRequired) => Ok(SignInOutcome { result: SignInResult::OtpRequired, status: None }),
        Ok(crate::net::models::PasswordAnswer::SignedIn(registered)) => {
            let status = adopt_registration(&app, &api, *registered, pins).await?;
            Ok(SignInOutcome { result: SignInResult::SignedIn, status: Some(status) })
        }
        Err(e) if e.is_missing_route() => Ok(SignInOutcome { result: SignInResult::PairingOnly, status: None }),
        Err(e) => Err(e),
    }
}

// ---- Sign-up and sign-in with an email code (v1.6, P1) ------------------------------------------------------------

/// "Email → Continue": whether the email has an account and what it signs in with. A server without the route says
/// `older`, and the screen shows the v1.5 sign-in (password, browser).
#[tauri::command]
pub async fn auth_start(app: AppHandle, server_url: String, email: String) -> AppResult<crate::net::models::AuthStart> {
    let state = app.state::<AppState>();
    let api = ApiClient::new(&server_url, &known_pins(&state, &server_url), None)?;
    let email = crate::account::checked_email(&email).map_err(AppError::Message)?;
    Ok(api.auth_start(&email).await?.unwrap_or_else(|| crate::net::models::AuthStart { account: "older".into(), methods: vec!["password".into()], sign_up: false }))
}

/// Sends the 6-digit code (`purpose`: `sign_in` or `sign_up`); `sent: false` with the seconds to wait when one went out
/// a moment ago.
#[tauri::command]
pub async fn auth_code_send(app: AppHandle, server_url: String, email: String, purpose: String) -> AppResult<crate::net::models::CodeSent> {
    let state = app.state::<AppState>();
    let api = ApiClient::new(&server_url, &known_pins(&state, &server_url), None)?;
    let email = crate::account::checked_email(&email).map_err(AppError::Message)?;
    let purpose = if purpose == "sign_up" { "sign_up" } else { "sign_in" };
    api.send_code(&email, purpose).await
}

/// What an emailed code came to: signed in, the two-factor code first, or a new email's profile step (its sign-up
/// token stays in the core).
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum CodeResult {
    SignedIn,
    OtpRequired,
    Profile,
}

#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct CodeOutcome {
    pub result: CodeResult,
    pub status: Option<AppStatus>,
}

#[tauri::command]
pub async fn auth_code_verify(app: AppHandle, server_url: String, email: String, code: String, otp: Option<String>, device_name: String) -> AppResult<CodeOutcome> {
    let state = app.state::<AppState>();
    let pins = known_pins(&state, &server_url);
    let api = ApiClient::new(&server_url, &pins, None)?.with_install_id(Some(state.install_id()));
    let email = crate::account::checked_email(&email).map_err(AppError::Message)?;
    let code = crate::account::checked_code(&code).map_err(AppError::Message)?;
    let otp = otp.map(|o| o.trim().replace(' ', "")).filter(|o| !o.is_empty());
    let device = crate::net::models::ThisDevice { name: device_name_or_default(&device_name), platform: this_platform(), os_version: os_version() };
    match api.verify_code(&email, &code, otp.as_deref(), &device).await? {
        crate::net::models::CodeAnswer::SignedIn(registered) => {
            *state.pending_sign_up.lock().unwrap_or_else(|p| p.into_inner()) = None;
            let status = adopt_registration(&app, &api, *registered, pins).await?;
            Ok(CodeOutcome { result: CodeResult::SignedIn, status: Some(status) })
        }
        crate::net::models::CodeAnswer::OtpRequired => Ok(CodeOutcome { result: CodeResult::OtpRequired, status: None }),
        crate::net::models::CodeAnswer::Profile { sign_up_token } => {
            let pending = crate::account::PendingSignUp::new(api.base_url(), pins, &email, sign_up_token, device.name.clone(), std::time::Instant::now());
            *state.pending_sign_up.lock().unwrap_or_else(|p| p.into_inner()) = Some(pending);
            Ok(CodeOutcome { result: CodeResult::Profile, status: None })
        }
    }
}

/// The new account's last step: the name and "I accept the Terms and Privacy", then this computer is signed in.
#[tauri::command]
pub async fn auth_sign_up(app: AppHandle, name: String, accept_terms: bool) -> AppResult<AppStatus> {
    let state = app.state::<AppState>();
    let name = name.trim().to_string();
    if name.is_empty() || name.chars().count() > 100 {
        return Err(AppError::msg("Type your name (up to 100 characters)."));
    }
    if !accept_terms {
        return Err(AppError::msg("Tick “I accept the Terms and Privacy” to create your account."));
    }
    let pending = state.pending_sign_up.lock().unwrap_or_else(|p| p.into_inner()).clone();
    let pending = pending.filter(|p| !p.expired(std::time::Instant::now())).ok_or_else(|| AppError::msg(crate::account::SIGN_UP_EXPIRED))?;
    let api = ApiClient::new(&pending.server, &pending.pins, None)?.with_install_id(Some(state.install_id()));
    let device = crate::net::models::ThisDevice { name: pending.device_name.clone(), platform: this_platform(), os_version: os_version() };
    let registered = match api.sign_up(&pending.token, &name, &device).await {
        Ok(registered) => registered,
        Err(e) => {
            if e.to_string() == crate::account::SIGN_UP_EXPIRED {
                *state.pending_sign_up.lock().unwrap_or_else(|p| p.into_inner()) = None;
            }
            return Err(e);
        }
    };
    *state.pending_sign_up.lock().unwrap_or_else(|p| p.into_inner()) = None;
    adopt_registration(&app, &api, registered, pending.pins.clone()).await
}

/// What the sign-in screen offers on this server (Phase 1C): none from an older server, which shows the screen as before.
#[tauri::command]
pub async fn auth_options(app: AppHandle, server_url: String) -> AppResult<Option<crate::net::models::AuthOptions>> {
    let state = app.state::<AppState>();
    let pins = known_pins(&state, &server_url);
    let api = ApiClient::new(&server_url, &pins, None)?;
    Ok(api.auth_options().await?.map(|o| crate::account::checked_options(o, api.base_url())))
}

/// Create account and Forgot password: the server's page in the browser, only one on the server's own address.
#[tauri::command]
pub fn auth_page_open(app: AppHandle, server_url: String, url: String) -> AppResult<()> {
    use tauri_plugin_opener::OpenerExt;
    if !crate::account::on_server(&url, &server_url) {
        return Err(AppError::msg("That page is not on your server."));
    }
    app.opener().open_url(url, None::<&str>).map_err(|e| AppError::msg(format!("The browser could not be opened: {e}")))
}

/// "Sign in in the browser (Google, passkeys)": opens the server's sign-in page with a PKCE challenge; the page sends
/// the browser back to `echoledger://signed-in`, which `finish_browser_sign_in` takes. False (and no browser) when the
/// server has no account sign-in yet.
#[tauri::command]
pub async fn sign_in_browser(app: AppHandle, server_url: String, device_name: String) -> AppResult<bool> {
    use tauri_plugin_opener::OpenerExt;
    let state = app.state::<AppState>();
    let name = device_name_or_default(&device_name);
    let pins = known_pins(&state, &server_url);
    let api = ApiClient::new(&server_url, &pins, None)?;
    if !api.offers_account_sign_in().await? {
        return Ok(false);
    }
    let sign_in = crate::account::BrowserSignIn::start(api.base_url(), pins, &name, std::time::Instant::now()).map_err(AppError::Message)?;
    let url = sign_in.url(this_platform()).map_err(AppError::Message)?;
    *state.browser_sign_in.lock().unwrap_or_else(|p| p.into_inner()) = Some(sign_in);
    if let Err(e) = app.opener().open_url(url, None::<&str>) {
        *state.browser_sign_in.lock().unwrap_or_else(|p| p.into_inner()) = None;
        return Err(AppError::msg(format!("The browser could not be opened: {e}")));
    }
    Ok(true)
}

/// Stops waiting for the browser: a link that comes back afterwards is not used.
#[tauri::command]
pub fn sign_in_browser_cancel(state: State<'_, AppState>) {
    *state.browser_sign_in.lock().unwrap_or_else(|p| p.into_inner()) = None;
}

/// The browser sign-in's `echoledger://signed-in` link: checked against the waiting sign-in, then its code and the
/// verifier exchanged for this computer's token. The sign-in screen hears `signin:done` (the status) or
/// `signin:failed` (what to say), and `signin:other` for a link of another sign-in (an earlier, cancelled tab, say):
/// the waiting one goes on.
pub async fn finish_browser_sign_in(app: &AppHandle, link: crate::account::Callback) {
    let state = app.state::<AppState>();
    let checked = {
        let mut pending = state.browser_sign_in.lock().unwrap_or_else(|p| p.into_inner());
        match crate::account::check(pending.as_ref(), &link, std::time::Instant::now()) {
            Ok(code) => pending.take().map(|sign_in| (sign_in, code)).ok_or(crate::account::Refused::NotStarted),
            Err(refused) => {
                if refused.ends_wait() {
                    *pending = None;
                }
                Err(refused)
            }
        }
    };
    let result = match checked {
        Err(refused) if state.is_paired() && refused == crate::account::Refused::NotStarted => return, // an old link, nothing waits for it
        Err(refused) if refused == crate::account::Refused::OtherState => {
            crate::lifecycle::emit(app, crate::lifecycle::MAIN, "signin:other", refused.text());
            return;
        }
        Err(refused) => Err(AppError::msg(refused.text())),
        Ok((sign_in, code)) => match ApiClient::new(&sign_in.server, &sign_in.pins, None).map(|api| api.with_install_id(Some(state.install_id()))) {
            Ok(api) => match api.device_token(&code, &sign_in.verifier, &sign_in.name, this_platform(), &os_version()).await {
                Ok(registered) => adopt_registration(app, &api, registered, sign_in.pins.clone()).await,
                Err(e) => Err(e),
            },
            Err(e) => Err(e),
        },
    };
    match result {
        Ok(status) => {
            crate::lifecycle::emit(app, crate::lifecycle::MAIN, "signin:done", &status);
            crate::actions::emit_status(app);
        }
        Err(e) => crate::lifecycle::emit(app, crate::lifecycle::MAIN, "signin:failed", e.to_string()),
    }
}

#[tauri::command]
pub async fn unpair(app: AppHandle) -> AppResult<AppStatus> {
    let state = app.state::<AppState>();
    // The account's recordings in windows of their own go first, before any later step can stop the sign-out.
    crate::recording_window::close_all(&app);
    crate::madad::page_window::close(&app);
    // The second hearing of a call that runs is this account's: nothing of it leaves any more, before the token goes.
    crate::madad::sign_in_ends();
    // First, so the share copies, kept pictures and copied recovery codes go even when a later step (the keychain) fails.
    forget_whatsapp_shares(&app);
    forget_avatars(&app);
    crate::secret_copy::clear_now(&app).await;
    // One sign-in or sign-out at a time (`adopt_registration`): a sign-in that fails never gives the keychain the token
    // before back after this forgot it. Held until the token in memory is gone and the settings say signed out.
    let one_at_a_time = state.sign_in_lock.lock().await;
    // A call that is read only ends as this account's (outside the queue's lock, which it takes).
    crate::read_only::app::end(&app);
    let theirs = state.api();
    // The token goes; the keychain keeps it only as what the server is still to be told of (`sign_outs`).
    state.token_store.sign_out(crate::sign_outs::of(&state)).map_err(AppError::Keychain)?;
    {
        // The sign-in ends as the account it was, under the queue lock with the token (as a sign-in does). The token
        // goes even when the stamping can't be done now: account.json still names this account until the next sign-in,
        // which stamps again before it is accepted (`adopt_registration`).
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        let outgoing = state.owner();
        // Each recording this sign-in started whose decision is not stored yet keeps the account it ended as beside its
        // audio, as a sign-in's hand-over writes it (a restart after a crash puts it back for that account).
        let ending = state.signed_in_locked();
        if let Some(recording) = state.capture.info() {
            state.recording_sign_ins.bind(&recording.client_ref, ending.clone());
        }
        let started_here = state.recording_sign_ins.started_in(ending.number);
        let sign_in_id = state.settings().sign_in_id;
        if let Err(e) = crate::owner::note_recording_owners(&paths::recordings(&state.data_dir), &started_here, outgoing.as_ref(), sign_in_id.as_deref()) {
            eprintln!("[echoledger] whose a recording is stays as it started: {e}");
        }
        if let Err(e) = crate::owner::sign_in_ends(&state.data_dir, outgoing.as_ref()) {
            eprintln!("[echoledger] live session usage not stamped, stamped at the next sign-in: {e}");
        }
        state.end_sign_in(outgoing);
        *state.token.lock().unwrap() = None;
    }
    // Live Assist of a call that runs is theirs: it ends, and the recording goes on.
    crate::assist::live::sign_in_ends(&app, theirs);
    state.sign_outs_wake.notify_one();
    // Nobody asks in this person's name any more: what was shown of theirs goes now, and nothing comes after it.
    crate::after_call_card::clear_everything_shown(&app);
    crate::actions::refresh_after_call(&app);
    // Live Translate asks for its keys in this sign-in: it stops with the sign-out.
    stop_live_translate(&app);
    // No recording of the account stays in the Jump List: asked for at once, before a later step can stop the sign-out
    // here (an older write is left out, and a write reads the token as it writes).
    crate::taskbar::recent_now(&app);
    state.api_cache.clear();
    let noted = state.note_sign_out();
    drop(one_at_a_time);
    // Nothing of this account's storage stays (the banner, the tray, the refusals).
    crate::storage::forget(&app);
    let _ = std::fs::remove_file(paths::library(&state.data_dir));
    crate::call_rules::clear(&state.data_dir);
    crate::start_log::forget(&state.data_dir);
    crate::said_yes::gate::forget();
    // The account's choices waiting to be sent, the offers counted and the one waiting (under queue_lock, so nothing
    // queued at this moment writes them back): never sent with another account's token.
    crate::call_prefs::forget(&state);
    *state.library.lock().await = LibraryCache::default();
    // The app lock was this person's, and ends with their sign-in: the next one is never behind their PIN. It opens last, once
    // nothing is left of what it hid and the window knows that nobody is signed in.
    crate::actions::emit_status(&app);
    {
        let _one_at_a_time = state.sign_in_lock.lock().await;
        end_app_lock(&app);
    }
    // Settings that can't be written are said last: until then nothing of the sign-out may be left out for them.
    noted?;
    Ok(status(&app))
}

// ---- Your account (v1.5) ------------------------------------------------------------------------------------------

/// The account page: the person, the workspace and role, two-factor and Google; none from a server without accounts.
/// The config is read again first, so the plan and the role the page shows are current.
#[tauri::command]
pub async fn account_get(app: AppHandle) -> AppResult<Option<crate::net::models::AccountDto>> {
    let state = app.state::<AppState>();
    let read_for = state.read_for();
    let api = state.api()?;
    if let Ok(config) = api.config().await {
        state.apply_config(config, &read_for);
        crate::actions::emit_status(&app);
    }
    api.account().await
}

/// Sign out everywhere: every device and console session of the account, this computer's token included, so this
/// computer is signed out too (its recordings stay queued until it signs in again).
#[tauri::command]
pub async fn account_sign_out_everywhere(app: AppHandle) -> AppResult<AppStatus> {
    let api = app.state::<AppState>().api()?;
    match api.sign_out_everywhere().await {
        // A token the server no longer knows is signed out already.
        Ok(()) | Err(AppError::NotPaired) => {}
        Err(e) => return Err(e),
    }
    unpair(app).await
}

/// Deletes the account after 7 days, confirmed with the password or a two-factor code; returns when (`deletes_at`).
#[tauri::command]
pub async fn account_delete(app: AppHandle, password: Option<String>, otp: Option<String>) -> AppResult<Option<String>> {
    let password = password.filter(|p| !p.is_empty());
    let otp = otp.map(|o| o.trim().replace(' ', "")).filter(|o| !o.is_empty());
    app.state::<AppState>().api()?.delete_account(password.as_deref(), otp.as_deref()).await
}

// Export my data starts through `account_call` ("export", 2.0.0-bq): it asks for the proof first, and a refusal comes
// back whole for the proof dialog. The page asks for its state every 5 seconds.
#[tauri::command]
pub async fn account_export_status(app: AppHandle, id: String) -> AppResult<crate::net::models::AccountExport> {
    if id.is_empty() || id.len() > 64 || !id.chars().all(|c| c.is_ascii_alphanumeric() || c == '-' || c == '_') {
        return Err(AppError::msg("That export is not one of the server's."));
    }
    app.state::<AppState>().api()?.export_status(&id).await
}

/// Opens a ready export's link in the browser, only when it is a page of the signed-in server.
#[tauri::command]
pub fn account_export_open(app: AppHandle, url: String) -> AppResult<()> {
    use tauri_plugin_opener::OpenerExt;
    let server = app.state::<AppState>().settings().server_url.ok_or(AppError::NotPaired)?;
    if !crate::account::export_link_ok(&server, &url) {
        return Err(AppError::msg("The server sent an export link of another site, so it was not opened."));
    }
    app.opener().open_url(url.trim(), None::<&str>).map_err(|e| AppError::msg(e.to_string()))
}

// ---- Your account from the app (contract 2.0.0-l) ------------------------------------------------------------------

/// One account action (`my_account::ACTIONS`) with its body (a proof, a name, a code…), answered whole so the window
/// can say each refusal in its own words. Only a signed-out computer is an error.
#[tauri::command]
pub async fn account_call(app: AppHandle, action: String, id: Option<String>, body: Option<serde_json::Value>) -> AppResult<crate::my_account::AccountReply> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    let (method, path) = crate::my_account::route(&action, id.as_deref())?;
    let body = body.unwrap_or(serde_json::Value::Null);
    if (!body.is_null() && !body.is_object()) || !crate::my_account::body_ok(&action, &body) {
        return Err(AppError::msg("That is not something this app can change."));
    }
    let reply = state.api()?.account_request(method, &path, &body).await?;
    // The name, the picture or the email changed: announced as `account:changed`. No window listens yet; the main window
    // takes each change (the language's too) from the reply it gets back.
    if reply.ok && matches!(action.as_str(), "name" | "avatar_remove" | "email_confirm") {
        let _ = app.emit("account:changed", ());
    }
    // The window's own sidebar change: its version is not news at the next config.
    if reply.ok && action == "sidebar_save" {
        crate::sidebar::saved(&reply.data);
    }
    Ok(reply)
}

/// Storage › Keep recordings for (2.0.0-al, STO-A): what a shorter choice, or What to delete set to everything, would
/// move to Trash at the server's next run, asked before the person confirms it. Days 0–3650 (0 is Never delete) and
/// "audio" or "all" only.
#[tauri::command]
pub async fn retention_preview(app: AppHandle, days: u32, scope: String) -> AppResult<crate::net::models::RetentionPreview> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    if days > crate::my_account::RETENTION_MAX_DAYS || !crate::my_account::retention_scope_ok(&scope) {
        return Err(AppError::msg("That is not something this app can change."));
    }
    state.api()?.retention_preview(days, &scope).await
}

/// Change picture…: the person picks a photo here; it is made ready (a JPEG, PNG or WebP of at most 5 MB, with no
/// place or camera details; HEIC turned into a JPEG on a Mac) and sent. `None` when they cancel the picker.
#[tauri::command]
pub async fn account_avatar_choose(app: AppHandle) -> AppResult<Option<crate::my_account::AccountReply>> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    let Some(path) = crate::files::pick_avatar(&app).await else { return Ok(None) };
    // A file over 50 MB is not read at all (and no more than that is read of a file that grows meanwhile).
    let too_large = || AppError::msg(crate::my_account::FILE_TOO_LARGE);
    if tokio::fs::metadata(&path).await?.len() > crate::my_account::MAX_AVATAR_INPUT as u64 {
        return Err(too_large());
    }
    let mut bytes = Vec::new();
    {
        use tokio::io::AsyncReadExt as _;
        tokio::fs::File::open(&path).await?.take(crate::my_account::MAX_AVATAR_INPUT as u64 + 1).read_to_end(&mut bytes).await?;
    }
    if bytes.len() > crate::my_account::MAX_AVATAR_INPUT {
        return Err(too_large());
    }
    let picture = tokio::task::spawn_blocking(move || crate::my_account::prepare_avatar(bytes, crate::my_account::heif_to_jpeg))
        .await
        .map_err(|e| AppError::msg(e.to_string()))?
        .map_err(AppError::msg)?;
    let reply = state.api()?.upload_avatar(&picture).await?;
    if reply.ok {
        let _ = app.emit("account:changed", ());
    }
    Ok(Some(reply))
}

/// A person's picture as a `data:` URL for the window (its pictures come from the app only), kept on this computer by
/// server, person and version (`my_account::avatar_cache_path`) until sign-out, so it shows again without a download.
/// `None` when there is none to show (the window draws the initials).
#[tauri::command]
pub async fn account_avatar_image(app: AppHandle, url: Option<String>, version: u64) -> AppResult<Option<String>> {
    use base64::Engine as _;
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    let Some(url) = url else { return Ok(None) };
    let server = state.settings().server_url.ok_or(AppError::NotPaired)?;
    // Kept by server, person and version: another account's or server's picture is never this one.
    let Some(cached) = crate::my_account::avatar_cache_path(&state.data_dir, &server, &url, version) else { return Ok(None) };
    let to_url = |bytes: &[u8]| {
        let mime = crate::receipts::sniff(bytes).map(|k| k.mime()).unwrap_or("image/webp");
        format!("data:{mime};base64,{}", base64::engine::general_purpose::STANDARD.encode(bytes))
    };
    if let Some(bytes) = crate::my_account::read_kept_avatar(&cached).await {
        return Ok(Some(to_url(&bytes)));
    }
    if !crate::account::on_server(&url, &server) {
        return Ok(None);
    }
    // No picture to have (403, 404, 410): the initials. Offline, a timeout or the server busy: an error, so the window
    // asks again later rather than keeping the initials.
    let Some(bytes) = state.api()?.avatar_bytes(&url).await? else { return Ok(None) };
    if crate::receipts::sniff(&bytes).is_none() {
        return Ok(None);
    }
    let _ = crate::my_account::keep_avatar(&cached, &bytes).await;
    Ok(Some(to_url(&bytes)))
}

/// Save the recovery codes as a text file where the person chooses; `None` when they cancel.
#[tauri::command]
pub async fn account_recovery_codes_save(app: AppHandle, codes: Vec<String>, email: String) -> AppResult<Option<String>> {
    ensure_unlocked(&app.state::<AppState>())?;
    recovery_codes_ok(&codes, "There are no recovery codes to save.")?;
    let Some(path) = crate::files::ask_save_path(&app, "EchoLedger recovery codes.txt", "Text").await else { return Ok(None) };
    tokio::fs::write(&path, crate::my_account::recovery_codes_text(&codes, &email)).await?;
    Ok(Some(path.to_string_lossy().into_owned()))
}

/// Copy codes: the recovery codes on the clipboard, marked so clipboard history and clipboard managers keep no copy,
/// and emptied after a minute if nothing was copied since (`secret_copy`).
#[tauri::command]
pub async fn account_recovery_codes_copy(app: AppHandle, codes: Vec<String>) -> AppResult<()> {
    ensure_unlocked(&app.state::<AppState>())?;
    recovery_codes_ok(&codes, "There are no recovery codes to copy.")?;
    let text = codes.iter().map(|c| c.trim()).collect::<Vec<_>>().join("\n");
    crate::secret_copy::copy_concealed(&app, text).await.map_err(|e| {
        eprintln!("[account] clipboard: {e}");
        AppError::msg("Could not copy. Save them as a file instead.")
    })
}

/// Recovery codes as the server makes them: 1 to 32 of them, none longer than 64.
fn recovery_codes_ok(codes: &[String], refusal: &str) -> AppResult<()> {
    if codes.is_empty() || codes.len() > 32 || codes.iter().any(|c| c.len() > 64 || c.trim().is_empty()) {
        return Err(AppError::msg(refusal));
    }
    Ok(())
}

/// The server's public pages the app links to (docs/API.md "Public pages and app downloads"), opened in the browser.
/// The server's pages the apps open in the browser (v1.6): the staff's admin panel (`admin`, the avatar menu, only for
/// the super admin) and the customer app's workspace and profile pages (`app/…`, the workspace switcher and Account →
/// Password & sign-in methods; the console moved them from `/admin` to `/app`, and old links redirect), and since
/// 2.0.0-l the passkeys page (the desktop adds passkeys on the website), and since 2.0.0-bt the free trial's page (an app
/// sign-up starts its trial there, where the anti-bot check runs). Since 2.4.1 the staff's mail settings, from Activity
/// while the site cannot send mail.
const SERVER_PAGES: [&str; 10] = ["terms", "privacy", "account/delete", "downloads", "admin", "app/workspace", "app/profile", "app/settings/security/passkeys", "app/trial", "admin/settings?tab=email"];

/// `server_url` is the server the sign-in screen talks to (Terms and Privacy before signing in, v1.6); without it the
/// signed-in server.
#[tauri::command]
pub fn server_page_open(app: AppHandle, page: String, server_url: Option<String>) -> AppResult<()> {
    use tauri_plugin_opener::OpenerExt;
    if !SERVER_PAGES.contains(&page.as_str()) {
        return Err(AppError::msg("That is not one of the server's pages."));
    }
    let server = match server_url.map(|s| s.trim().to_string()).filter(|s| !s.is_empty()) {
        Some(url) if url.starts_with("https://") || crate::net::pinning::is_local_dev(&url) => url,
        Some(_) => return Err(AppError::msg("The server address must start with https://.")),
        None => app.state::<AppState>().settings().server_url.ok_or(AppError::NotPaired)?,
    };
    let url = format!("{}/{page}", server.trim().trim_end_matches('/'));
    app.opener().open_url(url, None::<&str>).map_err(|e| AppError::msg(e.to_string()))
}

// ---- Entitlements, your own transcription key, upgrade requests (v1.6, P1) ----------------------------------------

/// What this person may use (`GET /api/me/entitlements`); none from an older server, where everything stays on.
#[tauri::command]
pub async fn entitlements_get(app: AppHandle) -> AppResult<Option<crate::net::models::Entitlements>> {
    app.state::<AppState>().api()?.entitlements().await
}

/// Account → Transcription key: the person's own Groq key, checked by the server. Never logged, never kept here.
#[tauri::command]
pub async fn transcription_key_set(app: AppHandle, key: String) -> AppResult<crate::net::models::TranscriptionKeyState> {
    let key = crate::account::checked_groq_key(&key).map_err(AppError::Message)?;
    app.state::<AppState>().api()?.set_transcription_key("groq", &key).await
}

#[tauri::command]
pub async fn transcription_key_delete(app: AppHandle) -> AppResult<()> {
    app.state::<AppState>().api()?.delete_transcription_key().await
}

/// Groq's API keys page, where the person makes their free key (the one address this opens).
pub const GROQ_KEYS_PAGE: &str = "https://console.groq.com/keys";

#[tauri::command]
pub fn groq_console_open(app: AppHandle) -> AppResult<()> {
    use tauri_plugin_opener::OpenerExt;
    app.opener().open_url(GROQ_KEYS_PAGE, None::<&str>).map_err(|e| AppError::msg(format!("The browser could not be opened: {e}")))
}

/// "Request upgrade" with an optional message; the pending request when one is waiting already.
#[tauri::command]
pub async fn upgrade_request_create(app: AppHandle, plan: String, message: Option<String>, promo_code: Option<String>) -> AppResult<crate::net::models::UpgradeRequest> {
    let plan = plan.trim().to_string();
    if !crate::plan::is_plan_key(&plan) {
        return Err(AppError::msg("That plan is not one of the server's."));
    }
    let message = message.map(|m| m.trim().chars().take(1000).collect::<String>()).filter(|m| !m.is_empty());
    let promo_code = promo_code.filter(|c| !c.trim().is_empty()).map(|c| crate::plan::promo_code_of(&c)).transpose()?;
    app.state::<AppState>().api()?.request_upgrade(&plan, message.as_deref(), promo_code.as_deref()).await
}

/// Change plan (since 2.0.0-ap): what moving to `plan` would do, before anything is asked; none from an older server.
#[tauri::command]
pub async fn plan_change_preview(app: AppHandle, plan: String) -> AppResult<Option<crate::net::models::PlanChangePreview>> {
    app.state::<AppState>().api()?.plan_change_preview(plan.trim()).await
}

/// Change plan → "Request Pro" / "Move to Free": asks for a plan, higher or lower, with `confirm_retention` once the box
/// is ticked. Not allowed, a change already waiting and the box still to tick come back as answers.
#[tauri::command]
pub async fn plan_change_request(app: AppHandle, plan: String, confirm_retention: bool) -> AppResult<crate::net::models::PlanChangeAnswer> {
    let plan = plan.trim().to_string();
    if !crate::plan::is_plan_key(&plan) {
        return Err(AppError::msg("That plan is not one of the server's."));
    }
    app.state::<AppState>().api()?.request_plan_change(&plan, confirm_retention).await
}

/// Plan & usage → Cancel this change: the plan change waiting to start is cancelled; the plan stays as it is.
#[tauri::command]
pub async fn plan_change_cancel(app: AppHandle) -> AppResult<crate::net::models::PlanCancelAnswer> {
    app.state::<AppState>().api()?.cancel_plan_change().await
}

/// "Have a promo code?" → Apply (v1.6.2): checked by the server for the plan the sheet shows.
#[tauri::command]
pub async fn promo_code_check(app: AppHandle, code: String, plan: Option<String>) -> AppResult<crate::net::models::PromoAnswer> {
    let code = crate::plan::promo_code_of(&code)?;
    let plan = plan.map(|p| p.trim().to_string()).filter(|p| crate::plan::is_plan_key(p));
    app.state::<AppState>().api()?.check_promo(&code, plan.as_deref()).await
}

#[tauri::command]
pub async fn upgrade_request_latest(app: AppHandle) -> AppResult<Option<crate::net::models::UpgradeRequest>> {
    app.state::<AppState>().api()?.latest_upgrade_request().await
}

// ---- Help (docs/API.md 2.0.0-d "Help") -----------------------------------------------------------------------------

/// The user guide's sections (`{data}` as the server sends it); with `q`, those that match, best first.
#[tauri::command]
pub async fn help_guides(app: AppHandle, q: Option<String>) -> AppResult<crate::net::models::DataList<crate::net::models::HelpGuideHit>> {
    crate::help::guides(&app.state::<AppState>().api()?, q.as_deref()).await
}

/// One section of the guide in full (its Markdown).
#[tauri::command]
pub async fn help_guide(app: AppHandle, id: String) -> AppResult<crate::net::models::HelpGuide> {
    crate::help::guide(&app.state::<AppState>().api()?, &id).await
}

/// What's new on this computer's platform (the core picks it), newest first (`{data}` as the server sends it).
#[tauri::command]
pub async fn help_whats_new(app: AppHandle) -> AppResult<crate::net::models::DataList<crate::net::models::WhatsNewRelease>> {
    crate::help::whats_new(&app.state::<AppState>().api()?).await
}

/// A message to support; nothing comes back when the server took it.
#[tauri::command]
pub async fn support_send(app: AppHandle, subject: String, message: String, include_device_report: bool) -> AppResult<()> {
    crate::help::send(&app.state::<AppState>().api()?, &subject, &message, include_device_report).await
}

/// What a message to support attaches when the person asks for the device report: the last report this computer sent
/// for the account signed in ("Send to my admin"), and when; none yet. Nothing is checked or sent here.
#[tauri::command]
pub fn last_device_report(state: State<'_, AppState>) -> crate::device_report::LastDeviceReport {
    crate::device_report::last(&state.data_dir, state.owner().as_ref())
}

// ---- Payment receipts (v1.7, docs/API.md "Payment receipts") -------------------------------------------------------

/// "Choose file…" on Send receipt: screenshots and PDFs, several at once; each path then goes to
/// `upgrade_request_proof`. Empty when cancelled.
#[tauri::command]
pub async fn upgrade_receipt_pick(app: AppHandle) -> AppResult<Vec<String>> {
    ensure_unlocked(&app.state::<AppState>())?;
    Ok(crate::files::pick_receipts(&app).await.into_iter().map(|p| p.to_string_lossy().into_owned()).collect())
}

/// Sends one receipt from a file (chosen or dropped on the window): over 5 MB or not a JPEG, PNG, WebP or PDF is refused
/// before it is read; an image loses its metadata first.
#[tauri::command]
pub async fn upgrade_request_proof(state: State<'_, AppState>, id: String, path: String) -> AppResult<crate::net::models::Proof> {
    ensure_unlocked(&state)?;
    let id = crate::receipts::checked_id(&id)?;
    let path = std::path::PathBuf::from(path);
    let size = tokio::fs::metadata(&path).await.map_err(|_| AppError::msg("That file could not be opened. Choose it again."))?.len();
    if size > crate::receipts::MAX_RECEIPT_BYTES {
        return Err(AppError::msg(crate::receipts::TOO_LARGE));
    }
    let bytes = tokio::fs::read(&path).await.map_err(|_| AppError::msg("That file could not be opened. Choose it again."))?;
    let name = path.file_name().map(|n| n.to_string_lossy().into_owned()).unwrap_or_default();
    let receipt = crate::receipts::prepare(&name, bytes)?;
    state.api()?.upload_proof(id, receipt).await.map_err(crate::receipts::calm)
}

/// Sends one receipt pasted from the clipboard (Ctrl/⌘+V on Send receipt), as base64 from the page.
#[tauri::command]
pub async fn upgrade_request_proof_data(state: State<'_, AppState>, id: String, name: Option<String>, data: String) -> AppResult<crate::net::models::Proof> {
    use base64::Engine;
    ensure_unlocked(&state)?;
    let id = crate::receipts::checked_id(&id)?;
    // Base64 is 4/3 of the bytes: anything longer is over 5 MB already.
    if data.len() as u64 > crate::receipts::MAX_RECEIPT_BYTES / 3 * 4 + 8 {
        return Err(AppError::msg(crate::receipts::TOO_LARGE));
    }
    let bytes = base64::engine::general_purpose::STANDARD.decode(data.trim()).map_err(|_| AppError::msg(crate::receipts::UNREADABLE))?;
    let receipt = crate::receipts::prepare(name.as_deref().unwrap_or("Pasted receipt"), bytes)?;
    state.api()?.upload_proof(id, receipt).await.map_err(crate::receipts::calm)
}

/// × on a receipt not sent yet.
#[tauri::command]
pub async fn upgrade_request_proof_delete(state: State<'_, AppState>, id: String, proof: String) -> AppResult<()> {
    let id = crate::receipts::checked_id(&id)?;
    let proof = crate::receipts::checked_id(&proof)?;
    state.api()?.delete_proof(id, proof).await.map_err(crate::receipts::calm)
}

/// A receipt's picture (`thumb` or `full`) for the page, as base64 it turns into a `blob:` URL; nothing is kept here.
#[tauri::command]
pub async fn upgrade_request_proof_file(state: State<'_, AppState>, id: String, proof: String, variant: Option<String>) -> AppResult<crate::net::models::ProofFile> {
    use base64::Engine;
    ensure_unlocked(&state)?;
    let id = crate::receipts::checked_id(&id)?;
    let proof = crate::receipts::checked_id(&proof)?;
    let variant = match variant.as_deref() {
        None | Some("full") => "full",
        Some("thumb") => "thumb",
        Some(_) => return Err(AppError::msg("That picture size is not one of the server's.")),
    };
    let (mime, bytes) = state.api()?.proof_file(id, proof, variant).await.map_err(crate::receipts::calm)?;
    Ok(crate::net::models::ProofFile { mime, data: base64::engine::general_purpose::STANDARD.encode(bytes) })
}

/// "Send receipt": the files of this round, the transaction ID and the payer's name when typed.
#[tauri::command]
pub async fn upgrade_request_paid(state: State<'_, AppState>, id: String, reference: Option<String>, payer_name: Option<String>) -> AppResult<crate::net::models::UpgradeRequest> {
    let id = crate::receipts::checked_id(&id)?;
    let reference = crate::receipts::reference_of(reference.as_deref())?;
    let payer_name = crate::receipts::payer_of(payer_name.as_deref())?;
    state.api()?.mark_paid(id, reference.as_deref(), payer_name.as_deref()).await.map_err(crate::receipts::calm)
}

/// "Cancel request".
#[tauri::command]
pub async fn upgrade_request_cancel(state: State<'_, AppState>, id: String) -> AppResult<crate::net::models::UpgradeRequest> {
    let id = crate::receipts::checked_id(&id)?;
    state.api()?.cancel_request(id).await.map_err(crate::receipts::calm)
}

/// Account → Devices → Rename (v1.6, P3).
#[tauri::command]
pub async fn device_rename(app: AppHandle, id: String, name: String) -> AppResult<String> {
    let name = name.split_whitespace().collect::<Vec<_>>().join(" ");
    if name.is_empty() || name.chars().count() > 64 {
        return Err(AppError::msg("Type a name of up to 64 characters."));
    }
    if id.is_empty() || id.len() > 64 || !id.chars().all(|c| c.is_ascii_alphanumeric()) {
        return Err(AppError::msg("That device is not one of the server's."));
    }
    let state = app.state::<AppState>();
    state.api()?.rename_device(&id, &name).await?;
    if state.settings().device_id.as_deref() == Some(id.as_str()) {
        state.update_settings(|s| s.device_name = Some(name.clone()))?;
        crate::actions::emit_status(&app);
    }
    Ok(name)
}

// ---- Updates (v1.5) ----------------------------------------------------------------------------------------------

/// Settings → About: where updates stand.
#[tauri::command]
pub fn update_status(state: State<'_, AppState>) -> crate::updates::UpdateStatus {
    crate::updates::shown(state.updates.status(), crate::package::packaged())
}

/// "Check for updates": the check (and the download of a newer version) runs on; `update:status` tells how it goes.
#[tauri::command]
pub fn update_check(app: AppHandle) -> crate::updates::UpdateStatus {
    let job = app.clone();
    tauri::async_runtime::spawn(async move { crate::updates::check(job, false).await });
    crate::updates::shown(app.state::<AppState>().updates.status(), crate::package::packaged())
}

/// "Restart": installs the update that is ready and starts the new version (never while recording).
#[tauri::command]
pub async fn update_install(app: AppHandle) -> AppResult<()> {
    crate::updates::install_now(&app).await
}

#[tauri::command]
pub fn get_settings(state: State<'_, AppState>) -> Settings {
    state.settings()
}

#[derive(serde::Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct SettingsPatch {
    captions_on_record: Option<bool>,
    auto_mode: Option<bool>,
    assist_every_call: Option<bool>,
    recording_reminder: Option<bool>,
    /// Switches to merge: app wire value → on/off; unknown apps are refused.
    auto_record_apps: Option<HashMap<String, bool>>,
    /// "Hide EchoLedger from screen sharing": `all` | `floating` | `off`.
    hide_from_sharing: Option<crate::settings::ShareHiding>,
    /// Windows before build 19041: `black_box` | `show`.
    old_windows_sharing: Option<crate::settings::OldWindowsSharing>,
    share_one_window: Option<bool>,
    send_diagnostics: Option<bool>,
    autostart: Option<bool>,
    menu_bar_icon: Option<bool>,
    menu_bar_timer: Option<bool>,
    dock_badge: Option<bool>,
    close_quits: Option<bool>,
    dictation_output: Option<String>,
    /// Missing = keep, `null` = clear ("No client"), a string = set (A6.DU4).
    #[serde(default, deserialize_with = "double_option")]
    client_id: Option<Option<String>>,
    consent_acknowledged: Option<bool>,
    overlay_corner: Option<crate::overlay::geometry::Corner>,
    ask_unknown_apps: Option<bool>,
    /// Full replacement of the user rules (built-ins are never stored).
    site_rules: Option<Vec<crate::detect::sites::SiteRule>>,
    browser_automation: Option<bool>,
    /// `ask` (the card), `always_transcribe` or `always_audio` (v1.5's `keep` reads as `ask`).
    after_call: Option<crate::settings::AfterCall>,
    /// "When to ask" under Ask me: `after` (the card) or `start` (the banner beside the pill).
    ask_when: Option<crate::settings::AskWhen>,
    /// "Open the call window": `always`, `with_file` or `never`.
    call_window_opens: Option<crate::settings::CallWindowOpens>,
    /// 0, 5, 10, 20 or 30; anything else is refused.
    skip_calls_shorter_than_s: Option<u32>,
    /// 2, 3 or 5; anything else is refused.
    caption_lines: Option<u8>,
    /// Full replacement; refused when a value is out of range.
    caption_style: Option<crate::settings::CaptionStyle>,
    /// Missing = keep, `null` = follow the system default, a string = that device.
    #[serde(default, deserialize_with = "double_option")]
    input_device: Option<Option<String>>,
    far_side_warning: Option<bool>,
    /// Missing = keep, `null` = automatic, else one of `settings::LANGUAGES`.
    #[serde(default, deserialize_with = "double_option")]
    transcription_language: Option<Option<String>>,
    /// `toggle` or `push_to_talk`.
    dictation_mode: Option<String>,
    dictation_cleanup: Option<bool>,
    dictation_sounds: Option<bool>,
    /// Full replacement of the dictionary and replacements.
    dictation_replacements: Option<Vec<crate::dictation::rules::Replacement>>,
    /// Full replacement of the voice snippets.
    dictation_snippets: Option<Vec<crate::dictation::rules::Snippet>>,
    app_lock: Option<bool>,
    lock_after_minutes: Option<u32>,
    activity_notifications: Option<bool>,
    quiet_hours: Option<bool>,
    quiet_from: Option<String>,
    quiet_to: Option<String>,
    /// Switches to merge: category wire name → on/off; unknown categories are refused.
    notification_categories: Option<HashMap<String, bool>>,
    notification_sounds: Option<HashMap<String, bool>>,
    onboarding_done: Option<bool>,
    screen_moments: Option<bool>,
    /// `meeting_window` or `whole_screen`; anything else is refused.
    screen_target: Option<String>,
    /// Full replacement of the excluded apps.
    screen_excluded_apps: Option<Vec<String>>,
    /// `calls` or `all_meetings` (SCR-01): which recordings start with screens on.
    screens_during: Option<crate::settings::ScreensDuring>,
    /// Screen help's "Looks at": `auto`, `meeting`, `mine` or `ask`; anything else is refused.
    screen_help_target: Option<String>,
    /// Let my phone press Help me now (V23-33): a running session's phone hears the change at once.
    assist_phone_actions: Option<bool>,
    /// Send error reports (error_reports.rs): followed at once.
    error_reports: Option<bool>,
}

/// A present key becomes `Some(value)`, so an explicit `null` reads as `Some(None)` and a missing key (via
/// `#[serde(default)]`) as `None`. Plain `Option<Option<T>>` would read `null` as `None` too.
fn double_option<'de, D: serde::Deserializer<'de>>(d: D) -> Result<Option<Option<String>>, D::Error> {
    <Option<String> as serde::Deserialize>::deserialize(d).map(Some)
}

impl SettingsPatch {
    /// Applies the keys present in the patch (validation of `captionLines` happens before).
    fn apply(&self, s: &mut Settings) {
        if let Some(v) = self.captions_on_record { s.captions_on_record = v; }
        if let Some(v) = self.auto_mode { s.auto_mode = v; }
        if let Some(v) = self.assist_every_call { s.assist_every_call = v; }
        if let Some(v) = self.recording_reminder { s.recording_reminder = v; }
        if let Some(v) = &self.auto_record_apps { s.auto_record_apps.extend(v.iter().map(|(k, on)| (k.clone(), *on))); }
        if let Some(v) = self.hide_from_sharing { s.hide_from_sharing = v; }
        if let Some(v) = self.old_windows_sharing { s.old_windows_sharing = v; }
        if let Some(v) = self.share_one_window { s.share_one_window = v; }
        if let Some(v) = self.send_diagnostics { s.send_diagnostics = v; }
        if let Some(v) = self.autostart { s.autostart = v; }
        if let Some(v) = self.menu_bar_icon { s.menu_bar_icon = v; }
        if let Some(v) = self.menu_bar_timer { s.menu_bar_timer = v; }
        if let Some(v) = self.dock_badge { s.dock_badge = v; }
        if let Some(v) = self.close_quits { s.close_quits = v; }
        if let Some(v) = &self.dictation_output && (v == "type" || v == "clipboard") { s.dictation_output = v.clone(); }
        if let Some(v) = &self.client_id { s.client_id = v.clone(); }
        if let Some(v) = self.consent_acknowledged { s.consent_acknowledged = v; }
        // A corner picked in Settings is where the captions go: a place kept beside the pill or where the person left
        // them is forgotten (PILL-06).
        if let Some(v) = self.overlay_corner { s.overlay_corner = v; s.caption_offset = None; s.caption_place = None; }
        if let Some(v) = self.ask_unknown_apps { s.ask_unknown_apps = v; }
        if let Some(v) = &self.site_rules { s.site_rules = v.clone(); }
        if let Some(v) = self.browser_automation { s.browser_automation = v; }
        // Choosing After a call answers the one-time notice about it.
        if let Some(v) = self.after_call { s.after_call = v; s.after_call_notice = false; }
        if let Some(v) = self.ask_when { s.ask_when = v; }
        if let Some(v) = self.call_window_opens { s.call_window_opens = v; }
        if let Some(v) = self.skip_calls_shorter_than_s && crate::skipped::SHORTER_THAN_CHOICES.contains(&v) { s.skip_calls_shorter_than_s = v; }
        if let Some(v) = self.caption_lines { s.caption_lines = v; }
        if let Some(v) = &self.caption_style { s.caption_style = v.clone(); }
        if let Some(v) = &self.input_device { s.input_device = v.clone(); }
        if let Some(v) = self.far_side_warning { s.far_side_warning = v; }
        if let Some(v) = &self.transcription_language { s.transcription_language = crate::settings::language_or_none(v.as_deref()); }
        if let Some(v) = &self.dictation_mode && (v == "toggle" || v == "push_to_talk") { s.dictation_mode = v.clone(); }
        if let Some(v) = self.dictation_cleanup { s.dictation_cleanup = v; }
        if let Some(v) = self.dictation_sounds { s.dictation_sounds = v; }
        if let Some(v) = &self.dictation_replacements { s.dictation_replacements = crate::dictation::rules::clean_replacements(v); }
        if let Some(v) = &self.dictation_snippets { s.dictation_snippets = crate::dictation::rules::clean_snippets(v); }
        if let Some(v) = self.app_lock { s.app_lock = v; }
        if let Some(v) = self.lock_after_minutes && crate::lock::LOCK_AFTER_CHOICES.contains(&v) { s.lock_after_minutes = v; }
        if let Some(v) = self.activity_notifications { s.activity_notifications = v; }
        if let Some(v) = self.quiet_hours { s.quiet_hours = v; }
        if let Some(v) = &self.quiet_from && crate::activity::parse_hhmm(v).is_some() { s.quiet_from = v.clone(); }
        if let Some(v) = &self.quiet_to && crate::activity::parse_hhmm(v).is_some() { s.quiet_to = v.clone(); }
        if let Some(v) = &self.notification_categories { s.notification_categories.extend(v.iter().map(|(k, on)| (k.clone(), *on))); }
        if let Some(v) = &self.notification_sounds { s.notification_sounds.extend(v.iter().map(|(k, on)| (k.clone(), *on))); }
        if let Some(v) = self.onboarding_done { s.onboarding_done = v; }
        if let Some(v) = self.screen_moments { s.screen_moments = v; }
        if let Some(v) = &self.screen_target { s.screen_target = crate::settings::screen_target_or_default(Some(v)).to_string(); }
        if let Some(v) = &self.screen_excluded_apps && let Ok(clean) = crate::screens::privacy::clean_excluded(v) { s.screen_excluded_apps = clean; }
        if let Some(v) = self.screens_during { s.screens_during = v; }
        if let Some(v) = &self.screen_help_target && crate::settings::SCREEN_HELP_TARGETS.contains(&v.as_str()) { s.screen_help_target = v.clone(); }
        if let Some(v) = self.assist_phone_actions { s.assist_phone_actions = v; }
        if let Some(v) = self.error_reports { s.error_reports = v; }
    }

    /// Why the patch is refused, before anything changes (pure): for now screen help's "Looks at".
    fn problem(&self) -> Option<&'static str> {
        if self.screen_help_target.as_deref().is_some_and(|v| !crate::settings::SCREEN_HELP_TARGETS.contains(&v)) {
            return Some("Choose the meeting window, my screen, ask me each call or automatic.");
        }
        None
    }
}

#[tauri::command]
pub fn update_settings(app: AppHandle, patch: SettingsPatch) -> AppResult<Settings> {
    if let Some(lines) = patch.caption_lines
        && !crate::settings::CAPTION_LINES.contains(&lines)
    {
        return Err(AppError::msg("Choose 2, 3 or 5 lines."));
    }
    if let Some(mode) = &patch.dictation_mode
        && mode != "toggle"
        && mode != "push_to_talk"
    {
        return Err(AppError::msg("Choose press to start or hold to talk."));
    }
    if [&patch.quiet_from, &patch.quiet_to].into_iter().flatten().any(|t| crate::activity::parse_hhmm(t).is_none()) {
        return Err(AppError::msg("Use a time like 22:00."));
    }
    if let Some(minutes) = patch.lock_after_minutes
        && !crate::lock::LOCK_AFTER_CHOICES.contains(&minutes)
    {
        return Err(AppError::msg("Choose when the app locks."));
    }
    if let Some(seconds) = patch.skip_calls_shorter_than_s
        && !crate::skipped::SHORTER_THAN_CHOICES.contains(&seconds)
    {
        return Err(AppError::msg("Choose never, 5, 10, 20 or 30 seconds."));
    }
    if patch.app_lock == Some(true) && app.state::<AppState>().app_lock().map_err(AppError::Keychain)?.is_none() {
        return Err(AppError::msg("Set a PIN first. It unlocks the app when Windows Hello or Touch ID is not available."));
    }
    if let Some(Some(language)) = &patch.transcription_language
        && crate::settings::language_or_none(Some(language)).is_none()
    {
        return Err(AppError::msg("That language is not in the list. Choose Auto, English only, Urdu, Arabic or one of the other languages."));
    }
    if let Some(problem) = patch.caption_style.as_ref().and_then(|s| s.problem()) {
        return Err(AppError::msg(problem));
    }
    if let Some(apps) = &patch.auto_record_apps
        && apps.keys().any(|app| !crate::detect::classify::SourceApp::from_wire(app).is_some_and(|a| a.desktop_detects()))
    {
        return Err(AppError::msg("That app cannot be recorded automatically."));
    }
    if [&patch.notification_categories, &patch.notification_sounds].into_iter().flatten().any(|m| m.keys().any(|k| crate::notifications::Category::from_wire(k).is_none())) {
        return Err(AppError::msg("That kind of notification is not in the list."));
    }
    if let Some(target) = &patch.screen_target
        && ![crate::screens::privacy::MEETING_WINDOW, crate::screens::privacy::WHOLE_SCREEN].contains(&target.as_str())
    {
        return Err(AppError::msg("Choose the meeting window or the whole screen."));
    }
    if let Some(Err(problem)) = patch.screen_excluded_apps.as_deref().map(crate::screens::privacy::clean_excluded) {
        return Err(AppError::msg(problem));
    }
    if let Some(problem) = patch.problem() {
        return Err(AppError::msg(problem));
    }
    let state = app.state::<AppState>();
    let before = state.settings();
    let hiding_before = before.hide_from_sharing;
    let lock_before = state.settings().app_lock;
    if let Some(on) = patch.app_lock.filter(|on| *on != lock_before) {
        switch_app_lock(&state, on)?;
    }
    let mut updated = state.update_settings(|s| patch.apply(s))?;
    // FIX-12 S4: the app lock on, no recording's title stays in the Jump List; off, they come back (Windows).
    if updated.app_lock != lock_before {
        crate::taskbar::recent_now(&app);
    }
    // Hide EchoLedger's live words follows the account while its choices are kept (2.0.0-x): a change here goes.
    if let Some(hide) = crate::call_prefs::hide_live_words_changed(hiding_before, updated.hide_from_sharing) {
        crate::call_prefs::queue(&app, crate::call_prefs::HIDE_LIVE_WORDS, serde_json::Value::Bool(hide));
    }
    let _ = app.emit("settings:changed", &updated);
    // FIX-11: the menu bar (or notification area) icon shown or not, its timer, the Dock's number.
    if patch.menu_bar_icon.is_some() || patch.menu_bar_timer.is_some() || patch.dock_badge.is_some() {
        crate::tray::follow_settings(&app);
    }
    crate::readiness::wake(&app);
    if patch.hide_from_sharing.is_some() || patch.old_windows_sharing.is_some() {
        crate::privacy::apply_all(&app);
    }
    // Where this EchoLedger keeps it: the Run value, or a package's StartupTask (package.rs).
    if let Some(enable) = patch.autostart {
        match crate::package::set_start_at_login(&app, enable) {
            // A StartupTask the person turned off in Windows' Settings stays off: the setting says what Windows does.
            Ok(now) if now != enable && crate::package::packaged() => {
                updated = state.update_settings(|s| s.autostart = now)?;
                let _ = app.emit("settings:changed", &updated);
            }
            Ok(_) => {}
            Err(e) => eprintln!("[echoledger] start at login was not changed: {e}"),
        }
    }
    if patch.input_device.is_some() {
        // A recording in progress moves to it within a second or so (`audio::devices`).
        crate::audio::platform::set_preferred_mic(updated.input_device.clone());
    }
    if patch.caption_lines.is_some() || patch.caption_style.is_some() {
        // Resizes and re-docks in the setting's corner (never `show()`); captions the person placed only change size,
        // and only for their lines, text size or width.
        let shape = |s: &crate::settings::Settings| (s.caption_lines, s.caption_style.size, s.caption_style.width);
        crate::overlay::resize_captions(&app, updated.caption_lines, &updated.caption_style, updated.overlay_corner, shape(&before) != shape(&updated));
    } else if let Some(corner) = patch.overlay_corner {
        // With the pill on the screen the captions stay in its stack (PILL-06); the corner is theirs without it. Placed
        // by the person before, they take their own size again there.
        crate::overlay::resize_captions(&app, updated.caption_lines, &updated.caption_style, corner, false);
    }
    // V23-33: a phone that follows the running session hears whether it may still press Help me now.
    if before.assist_phone_actions != updated.assist_phone_actions {
        crate::assist::live::phone_actions_changed(&app, updated.assist_phone_actions);
    }
    crate::actions::emit_status(&app);
    Ok(updated)
}

#[tauri::command]
pub fn set_shortcut(app: AppHandle, action: Action, accelerator: String) -> AppResult<Settings> {
    shortcuts::rebind(&app, action, &accelerator).map_err(AppError::Message)?;
    let state = app.state::<AppState>();
    state.shortcut_errors.lock().unwrap().retain(|(a, _)| *a != action);
    let settings = state.update_settings(|s| {
        s.shortcuts.insert(action, accelerator.trim().to_string());
    })?;
    let _ = app.emit("settings:changed", &settings);
    // The call's keys: held again with the new ones when a call with screen help on holds them now.
    if Action::DURING_CALLS.contains(&action) {
        crate::assist::screen_help::keys_changed(&app);
    }
    // The window sizes' keys: held again with the new ones while the captions or the card small by default show.
    if Action::WINDOW_SIZES.contains(&action) {
        crate::overlay::floating::keys_changed(&app);
    }
    Ok(settings)
}

#[tauri::command]
pub fn reset_shortcuts(app: AppHandle) -> AppResult<Settings> {
    let state = app.state::<AppState>();
    let settings = state.update_settings(|s| s.shortcuts = shortcuts::default_map())?;
    *state.shortcut_errors.lock().unwrap() = shortcuts::register_all(&app, &settings.shortcuts);
    let _ = app.emit("settings:changed", &settings);
    crate::assist::screen_help::keys_changed(&app);
    crate::overlay::floating::keys_changed(&app);
    Ok(settings)
}

#[tauri::command]
pub fn subscribe_captions(window: WebviewWindow, on_event: IpcChannel<CaptionEvent>, hub: State<'_, CaptionHub>) {
    hub.subscribe(window.label(), on_event);
}

/// The latency probe (development only): the captions window painted word `id`. Nothing happens unless the probe runs.
#[tauri::command]
pub fn caption_probe_painted(id: u64) {
    if crate::stt::latency::enabled() {
        crate::stt::latency::painted(id);
    }
}

/// The page has attached its listeners: it gets the events kept while its window was built (C9, lifecycle.rs).
#[tauri::command]
pub fn window_ready(app: AppHandle, window: WebviewWindow) {
    crate::lifecycle::ready(&app, window.label());
}

/// Where the user was in the main window (page, recording, scroll), kept in memory while the window is closed.
#[tauri::command]
pub fn main_view_get(state: State<'_, crate::lifecycle::WindowLifecycle>) -> Option<String> {
    state.main_view()
}

#[tauri::command]
pub fn main_view_set(view: String, state: State<'_, crate::lifecycle::WindowLifecycle>) {
    state.set_main_view(view);
}

#[tauri::command]
pub fn overlay_set_hit_regions(window: WebviewWindow, regions: Vec<RectPx>, scale: f64, state: State<'_, HitRegions>) {
    // Kept in CSS px: the poll makes them physical at the window's scale then (`geometry::scale_regions`).
    let css = crate::overlay::geometry::scale_regions(&regions, 1.0 / scale);
    state.0.lock().unwrap().insert(window.label().to_string(), css);
    state.1.notify_one(); // wake the idle click-through poll at once (C9)
    // The after-call window is on the screen only while a card is drawn in it.
    crate::overlay::regions_drawn(&window, &regions);
}

/// A press on the captions' header, the Live Assist card's bar or the dictation capsule's body (moved 4 px): the system's
/// drag while the press is held; dropped, the window stays there and that place is kept (`overlay::place`).
#[tauri::command]
pub async fn overlay_drag(app: AppHandle, window: WebviewWindow) {
    // A press over an edge that the page gave to the bar (a Mac's card, its top corners by its buttons) resizes.
    match crate::overlay::place::under(window.label()) {
        Some(edge) => crate::overlay::place::start_resize(&app, &window, edge, "bar"),
        None => crate::overlay::drag::start(&app, &window),
    }
}

/// A press on an edge or a corner of the captions or the Live Assist card: the window is resized while the press is
/// held, and its size and place are kept (`overlay::place`).
#[tauri::command]
pub async fn overlay_resize(app: AppHandle, window: WebviewWindow, edge: crate::overlay::place::Edge) {
    crate::overlay::place::start_resize(&app, &window, edge, "page");
}

/// "Reset position": the captions or the card go back to their own place and size, the dictation capsule beside the pill.
#[tauri::command]
pub async fn overlay_reset_place(app: AppHandle, window: WebviewWindow) {
    crate::overlay::place::reset(&app, window.label());
}

/// RD-1: the captions or the Call Assistant card (the window that asks) at S, M or L in its language now: grown from its
/// nearest corner, kept for its display, and its page hears the size back (`floating:size`). Refused for a window that
/// isn't small by default.
#[tauri::command]
pub async fn floating_size(window: WebviewWindow, size: crate::overlay::compact::FloatSize, urdu: bool) -> Result<crate::overlay::floating::SizeNews, String> {
    crate::overlay::floating::set_size(&window, size, urdu)
}

/// RD-1: the size the window that asks has (none for a dragged size) and its language; `urdu`, the page's language now,
/// gives an S, M or L that language's height first.
#[tauri::command]
pub async fn floating_state(window: WebviewWindow, urdu: Option<bool>) -> Result<crate::overlay::floating::SizeNews, String> {
    crate::overlay::floating::state(&window, urdu)
}

/// RD-1: where the window that asks draws its toolbar tab (CSS px in the window; no size: none), so the pointer over it
/// counts as over the window (`floating:pointer`).
#[tauri::command]
pub fn floating_tab_rect(window: WebviewWindow, x: f64, y: f64, w: f64, h: f64) -> Result<(), String> {
    crate::overlay::floating::set_tab(&window, crate::overlay::floating::tab_rect(x, y, w, h))
}

#[tauri::command]
pub async fn toggle_captions(app: AppHandle) -> AppResult<AppStatus> {
    crate::said_yes::gate::asked(crate::start_log::by(crate::start_log::StartedBy::Press, crate::actions::toggle_captions(&app)).await)?;
    Ok(status(&app))
}

#[tauri::command]
pub async fn start_recording(app: AppHandle, source_app: Option<String>) -> AppResult<AppStatus> {
    let meeting = app.state::<AppState>().detect.meeting().map(|m| m.app.as_str());
    crate::said_yes::gate::asked(crate::start_log::by(crate::start_log::StartedBy::Press, crate::actions::start_call_recording(&app, source_app.as_deref().or(meeting).unwrap_or("other"), false)).await)?;
    Ok(status(&app))
}

#[tauri::command]
pub async fn stop_recording(app: AppHandle) -> AppResult<AppStatus> {
    crate::actions::stop_recording(&app, false).await?;
    Ok(status(&app))
}

#[tauri::command]
pub async fn toggle_voice_note(app: AppHandle) -> AppResult<AppStatus> {
    crate::start_log::by(crate::start_log::StartedBy::Press, crate::actions::toggle_voice_note(&app)).await?;
    Ok(status(&app))
}

/// Record now (Phase 1C): the meeting on screen with both sides, else the people in the room (REC-02); again to stop.
#[tauri::command]
pub async fn record_now(app: AppHandle) -> AppResult<AppStatus> {
    crate::said_yes::gate::asked(crate::start_log::by(crate::start_log::StartedBy::Press, crate::actions::record_now(&app)).await)?;
    Ok(status(&app))
}

/// "Record this call?" in the window's status line: the call whose question is over, with both sides.
#[tauri::command]
pub async fn record_offered(app: AppHandle) -> AppResult<AppStatus> {
    crate::said_yes::gate::asked(crate::start_log::by(crate::start_log::StartedBy::Press, crate::detect::record_offered(&app)).await)?;
    Ok(status(&app))
}

/// Record here (a project's page): Record now, into that project.
#[tauri::command]
pub async fn record_into(app: AppHandle, client_id: String) -> AppResult<AppStatus> {
    // The next recording's project: an id as the server makes them, nothing else.
    project_id(&client_id)?;
    crate::said_yes::gate::asked(crate::start_log::by(crate::start_log::StartedBy::Press, crate::actions::record_into(&app, client_id)).await)?;
    Ok(status(&app))
}

/// Settings → Notifications → Test: one notification of the category, whatever its switch and the quiet hours say, in a
/// call too; and what became of it.
#[tauri::command]
pub fn notification_test(app: AppHandle, category: crate::notifications::Category) -> crate::notifications::Shown {
    let settings = app.state::<AppState>().settings();
    crate::notifications::show_test(&app, &settings, category)
}

/// "Notify me when ready" (Phase 1C): the activity poll shows this recording's "Transcript ready" even when
/// Transcription is turned off or it is quiet hours, because the person asked for it.
#[tauri::command]
pub fn notify_when_ready(state: State<'_, AppState>, session_id: String) {
    state.notify_ready.lock().unwrap_or_else(|p| p.into_inner()).insert(session_id);
}

/// A notification from a page (a brief, call notes or an answer that is ready), through its category.
#[tauri::command]
pub fn notification_send(app: AppHandle, category: crate::notifications::Category, title: String, body: String) -> bool {
    crate::notifications::send(&app, category, &title, &body)
}

/// Record a voice note with the microphone (mono). Unlike `toggle_voice_note`, which captures audio playing here.
#[tauri::command]
pub async fn toggle_mic_note(app: AppHandle) -> AppResult<AppStatus> {
    crate::start_log::by(crate::start_log::StartedBy::Press, crate::actions::toggle_mic_note(&app)).await?;
    Ok(status(&app))
}

/// Which applications hold the microphone and what auto mode decided for each (Settings › Calls & meetings).
/// Served from the auto-mode loop's last observation (refreshed every second); never polls the system itself.
#[tauri::command]
pub async fn mic_users(app: AppHandle) -> Vec<crate::detect::MicUser> {
    app.state::<AppState>().detect.mic_users()
}

/// The last app that used the microphone without being recorded, and when (Settings › Calls & meetings explains it,
/// also for a call from before the page was opened); none since EchoLedger started.
#[tauri::command]
pub async fn mic_last_not_recorded(app: AppHandle) -> Option<crate::detect::NotRecorded> {
    app.state::<AppState>().detect.last_not_recorded()
}

/// Payload of `ask:show`: the "Record?" prompt (A1.5, CA-A6). Names and a host only: never a page's title or address.
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct AskPayload {
    pub id: String,
    /// The process (bundle id or image name), never shown.
    pub name: String,
    /// The app as people know it ("Google Chrome", "Slack"); None when nothing names it.
    pub app: Option<String>,
    /// A web browser: the prompt names its tab's site, and the browser under it.
    pub browser: bool,
    /// The browser's tab's site, by its host ("claude.ai"; a known site's domain); None when it can't be told.
    pub site: Option<String>,
    /// A web calling site's product name ("Google Meet"); None names it by its host.
    pub product: Option<String>,
    /// The `source_app` whose mark the prompt draws ("slack", "google_meet"); None draws a neutral one.
    pub mark: Option<String>,
    /// Whether a rule can be kept for it (Always record, Never for): a site that can be told, or an app of its own.
    pub can_rule: bool,
    /// An AI chat or voice site: "Never for" comes first.
    pub ai: bool,
    /// A test or exam page (the assessment group): recording only, never the Assistant.
    pub assessment: bool,
    /// The second look (`ca_mic_prompt_v2`): at the top right, Record + Assistant, 12 s that count as Not now.
    pub v2: bool,
    /// Whether the Assistant can start with it (Live Assist on).
    pub assist: bool,
    /// A prep armed for now: "Your prep '<title>' is ready", Start with Assistant.
    pub prep: Option<PromptPrep>,
    pub seconds: u64,
}

/// A prep the prompt offers to start the Assistant with.
#[derive(Clone, Debug, Serialize)]
pub struct PromptPrep {
    pub id: String,
    pub title: String,
}

/// The "Record?" prompt's answer (`detect::ANSWERS`).
#[tauri::command]
pub async fn ask_answer(app: AppHandle, id: String, answer: String) -> AppResult<()> {
    crate::start_log::by(crate::start_log::StartedBy::Chip, crate::detect::answer_ask(&app, &id, &answer)).await?;
    crate::actions::emit_status(&app);
    Ok(())
}

/// The "Record?" prompt's menu open, or its keys' focus in it (`over`), or neither: the prompt stays while it is.
#[tauri::command]
pub fn ask_hold(app: AppHandle, id: String, over: bool) {
    crate::detect::hold_ask(&app, &id, over);
}

/// Undo on "… won't be asked about again" (V23-13): the rules as they were before Never for …, and the prompt goes.
#[tauri::command]
pub fn ask_undo(app: AppHandle, id: String) -> AppResult<()> {
    crate::detect::undo_never(&app, &id)
}

/// The caption window's Retry: captions were reconnecting or unavailable; one more try (within the start window).
#[tauri::command]
pub fn retry_captions(app: AppHandle) -> AppStatus {
    crate::actions::retry_captions(&app);
    status(&app)
}

/// The caption window's See plans, beside live captions refused for the plan: the main window's upgrade sheet at
/// `plan`.
#[tauri::command]
pub fn see_plans(app: AppHandle, plan: Option<String>) {
    crate::actions::see_plans(&app, plan);
}

/// The dictation box's × (and Esc over it): the dictation ends without typing anything, or the box that says why it could
/// not start closes.
#[tauri::command]
pub fn dictation_cancel(app: AppHandle) {
    crate::dictation::cancel(&app);
}

/// The overlay's close button: always hides captions, whatever state they are in (a recording keeps running).
#[tauri::command]
pub fn hide_captions(app: AppHandle) -> AppStatus {
    crate::actions::stop_captions(&app);
    status(&app)
}

/// Imports files picked with Import or dropped on the main window: one recording each, titled from the file name,
/// with the batch's client and language (none = automatic). Hashing and copying run off the main thread.
#[tauri::command]
pub async fn import_voice_notes(app: AppHandle, paths_list: Vec<String>, client_id: Option<String>, language: Option<String>) -> AppResult<crate::files::ImportSummary> {
    may_import(&app.state::<AppState>())?;
    let client_id = client_id.map(|c| c.trim().to_string()).filter(|c| !c.is_empty());
    let language = crate::settings::language_or_none(language.as_deref());
    let sources: Vec<std::path::PathBuf> = paths_list.iter().map(std::path::PathBuf::from).collect();
    let worker = app.clone();
    let summary = tauri::async_runtime::spawn_blocking(move || crate::actions::import_files(&worker, &sources, client_id, language))
        .await
        .map_err(|e| AppError::msg(e.to_string()))?;
    crate::actions::emit_status(&app);
    Ok(summary)
}

/// The Import button's file picker (several files at once); the paths go to the batch sheet. Empty when cancelled.
#[tauri::command]
pub async fn import_pick(app: AppHandle) -> AppResult<Vec<String>> {
    ensure_unlocked(&app.state::<AppState>())?;
    Ok(crate::files::pick_import_files(&app).await.into_iter().map(|p| p.to_string_lossy().into_owned()).collect())
}

#[tauri::command]
pub fn copy_last_minutes(app: AppHandle, minutes: Option<u64>) -> AppResult<String> {
    crate::actions::copy_last_minutes(&app, minutes.unwrap_or(2))
}

#[tauri::command]
pub async fn library_list(state: State<'_, AppState>) -> AppResult<Vec<crate::net::models::LibraryItem>> {
    ensure_unlocked(&state)?;
    Ok(state.library.lock().await.items.clone())
}

pub async fn refresh_library_inner(app: &AppHandle) -> AppResult<usize> {
    refresh_library(app, true).await
}

/// Syncs the Library with the server and tells the window (library:updated) with how many recordings changed.
/// `say_unchanged`: tell it even when none did, as every sync always has; an open page's quiet check (every 10 s while
/// the window is in front, and when it comes back) tells it only a change, so the pages that read the server again on
/// the event (the projects, the lists, the account) don't each time.
async fn refresh_library(app: &AppHandle, say_unchanged: bool) -> AppResult<usize> {
    let state = app.state::<AppState>();
    let api = state.api()?;
    let mut cache = state.library.lock().await;
    // In maintenance or refused (v1.6, P2.7) the Library stays as saved here, without an error: the banner says why.
    let changed = match cache.refresh(&api).await {
        Err(e) if state.note_hold(&e) => {
            drop(cache);
            crate::actions::emit_status(app);
            return Ok(0);
        }
        other => other?,
    };
    cache.save(&paths::library(&state.data_dir))?;
    // FIX-12 S4: the Jump List's recent recordings follow (Windows; only when they changed).
    crate::taskbar::recent_maybe_changed(app, &cache.items);
    if say_unchanged || changed > 0 {
        let _ = app.emit("library:updated", changed);
    }
    Ok(changed)
}

/// `quiet`: an open page's check, which tells the window only a change (refresh_library).
#[tauri::command]
pub async fn library_refresh(app: AppHandle, quiet: Option<bool>) -> AppResult<Vec<crate::net::models::LibraryItem>> {
    ensure_unlocked(&app.state::<AppState>())?;
    refresh_library(&app, !quiet.unwrap_or(false)).await?;
    Ok(app.state::<AppState>().library.lock().await.items.clone())
}

#[tauri::command]
pub async fn session_detail(state: State<'_, AppState>, id: String) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    state.api()?.session(&id).await
}

/// "Re-transcribe as <language>": the current transcript stays until the new one is ready (since v1.2).
#[tauri::command]
pub async fn session_retranscribe(app: AppHandle, id: String, language: Option<String>) -> AppResult<serde_json::Value> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    let language = crate::settings::language_or_none(language.as_deref());
    let run = state.api()?.retranscribe(&id, language.as_deref()).await?;
    let _ = refresh_library_inner(&app).await;
    Ok(run)
}

/// Improve a transcript (contract 2.0.0-ab, RTX-01): `language` `None` runs in the recording's own language, `"auto"`
/// in Auto, else the language picked; `speakers` `None` is Auto, else 2 or 3. Answers `{"job": …}`.
#[tauri::command]
pub async fn session_improve(app: AppHandle, id: String, language: Option<String>, speakers: Option<u8>) -> AppResult<serde_json::Value> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    let language = crate::net::api::ImproveLanguage::from_choice(language.as_deref());
    let job = state.api()?.improve(&id, language, speakers.filter(|n| (2..=3).contains(n))).await?;
    let _ = refresh_library_inner(&app).await;
    Ok(job)
}

/// How far the recording's Improve is (`{"job": …}`, null when there was none, with the sheet's `estimate_minutes` and
/// `speakers_supported` since 2.0.0-ac); read every 3 s while one runs.
#[tauri::command]
pub async fn session_improve_job(state: State<'_, AppState>, id: String) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    state.api()?.improve_job(&id).await
}

/// Stops the recording's Improve; its transcript stays as it was.
#[tauri::command]
pub async fn session_improve_cancel(app: AppHandle, id: String) -> AppResult<serde_json::Value> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    let job = state.api()?.cancel_improve(&id).await?;
    let _ = refresh_library_inner(&app).await;
    Ok(job)
}

/// ⋯ › Versions: the transcript and its earlier versions (kept 30 days after an Improve replaced them).
#[tauri::command]
pub async fn session_versions(state: State<'_, AppState>, id: String) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    state.api()?.transcript_versions(&id).await
}

/// "Use this version": an earlier version becomes the recording's transcript again.
#[tauri::command]
pub async fn session_use_version(app: AppHandle, id: String, transcript_id: String) -> AppResult<serde_json::Value> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    let versions = state.api()?.use_transcript_version(&id, &transcript_id).await?;
    let _ = refresh_library_inner(&app).await;
    Ok(versions)
}

#[tauri::command]
pub async fn transcript_detail(state: State<'_, AppState>, id: String) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    state.api()?.transcript(&id).await
}

#[tauri::command]
pub async fn delete_session(app: AppHandle, id: String) -> AppResult<()> {
    app.state::<AppState>().api()?.delete_session(&id).await?;
    forget_playable(&app, Some(std::slice::from_ref(&id)));
    forget_call_lines(&app, std::slice::from_ref(&id));
    let _ = refresh_library_inner(&app).await;
    Ok(())
}

/// The projects; `archived` (the redesigned Projects, projects_v2): the archived ones too, for their own section.
#[tauri::command]
pub async fn list_clients(state: State<'_, AppState>, archived: Option<bool>) -> AppResult<serde_json::Value> {
    let api = state.api()?;
    if archived.unwrap_or(false) { api.clients_with_archived().await } else { api.clients().await }
}

/// Archives a project with every subproject in it, or brings it back (since 2.0.0-ai); an older server says it can't.
#[tauri::command]
pub async fn client_archive(state: State<'_, AppState>, id: String, archived: bool) -> AppResult<serde_json::Value> {
    let answer = state.api()?.archive_client(project_id(&id)?, archived).await;
    when_available(answer)?.ok_or_else(|| needs_newer_server("Archiving a project"))
}

/// The upload queue, oldest first.
#[tauri::command]
pub fn upload_list(app: AppHandle) -> Vec<UploadItem> {
    let state = app.state::<AppState>();
    UploadQueue::load(&paths::uploads(&state.data_dir)).ui_items(state.owner().as_ref())
}

/// Puts a failed upload back in the queue (one more automatic full restart is allowed again).
#[tauri::command]
pub fn upload_retry(app: AppHandle, id: String) -> AppResult<()> {
    crate::actions::retry_upload(&app, &id)
}

/// Deletes a queued upload and its local audio; a session already created on the server is deleted too.
#[tauri::command]
pub async fn upload_discard(app: AppHandle, id: String) -> AppResult<()> {
    crate::actions::discard_upload(&app, &id)
}

/// The Library's row for the recordings made here before this sign-in whose account was never read (the claim step):
/// the account they can be added to, whether Keep waiting hid it, the sign-in it is drawn in and the recordings it
/// lists; none without a known account of this server signed in here, or with nothing for it to take.
#[tauri::command]
pub fn upload_claim_state(app: AppHandle) -> Option<crate::actions::ClaimState> {
    crate::actions::claim_state(&app.state::<AppState>())
}

/// Add to <account> on the claim row: the recordings it listed (`ids`), with their screens and their sessions' usage
/// and ends, become the account's, only while the sign-in it was drawn in (`account`, as upload_claim_state gave it)
/// is the one here. How many it added.
#[tauri::command]
pub fn upload_claim(app: AppHandle, account: String, ids: Vec<String>) -> AppResult<usize> {
    let added = crate::actions::claim(&app.state::<AppState>(), &account, &ids)?;
    crate::actions::claimed(&app);
    Ok(added)
}

/// Keep waiting on the claim row: hidden for the rest of this sign-in.
#[tauri::command]
pub fn upload_claim_keep_waiting(app: AppHandle) -> AppResult<()> {
    crate::actions::claim_keep_waiting(&app.state::<AppState>())
}

#[tauri::command]
pub fn shortcut_defaults() -> HashMap<Action, String> {
    shortcuts::default_map()
}

/// "Windows 11 PC", "MacBook Pro", "iMac", "Mac" (v1.6, P3): never the raw host name.
fn default_device_name() -> String {
    crate::identity::device_name()
}

/// The name a sign-in gives this computer: the one typed, else the readable default.
fn device_name_or_default(typed: &str) -> String {
    let typed = typed.trim();
    if typed.is_empty() { default_device_name() } else { typed.chars().take(64).collect() }
}

fn os_version() -> String {
    #[cfg(windows)]
    {
        crate::audio::platform::windows::os_build().map(|b| format!("build {b}")).unwrap_or_default()
    }
    #[cfg(target_os = "macos")]
    {
        crate::mac_check::native::version_string()
    }
    #[cfg(not(any(windows, target_os = "macos")))]
    {
        String::new()
    }
}

#[cfg(test)]
mod tests;

/// What the recording pill shows (section 4.3).
#[derive(Clone, Debug, Default, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct RecordingState {
    pub active: bool,
    /// The recording the pill belongs to (its client ref); none when nothing records.
    pub recording_id: Option<String>,
    pub paused: bool,
    pub elapsed_ms: u64,
    pub source_app: Option<String>,
    pub mode: Option<crate::audio::RecordingMode>,
    pub captions: bool,
    pub levels: [f32; 2],
    pub auto: bool,
    pub hidden: bool,
    /// The recording's language chip (none: automatic, the client's or the console default).
    pub language: Option<String>,
    /// The recording's microphone is Bluetooth (v1.5): the pill says so when the recording starts.
    pub bluetooth_mic: bool,
    /// Screen moments of the recording (v1.5): on, or paused and why, and how many were kept; none while off.
    pub screens: Option<crate::screens::ScreensPill>,
    /// "Capture slides automatically" for this meeting's app (MOM-01; remembered per app, on by default).
    pub screens_auto: bool,
    /// What the system does not let this recording use, and what it holds without it (Phase 1B).
    pub missing: Vec<crate::permissions::Missing>,
    /// One of its devices is gone, or changed a moment ago (Phase 1B).
    pub device_note: Option<crate::audio::devices::DeviceNote>,
    /// Who the call is with, once its meeting window's title says (since v1.2's caller names); none until then.
    pub caller_name: Option<String>,
    /// Chosen on the pill's menu: what happens when the call ends (no card then).
    pub call_choice: Option<crate::after_call::CallChoice>,
    /// "Recording this call · Don't record" shows beside the pill (its first 5 s, "At the start of the call").
    pub start_banner: bool,
    /// "Let them know you're recording" (PR-H07): a call records and the person's Recording reminder is on; the pill
    /// says it once, for a few seconds, after the start banner.
    pub consent_reminder: bool,
    /// What happens when it ends if nothing is chosen on the pill (its menu marks it): "After a call", or transcribed
    /// for a voice note; none when it is not kept.
    pub default_choice: Option<crate::after_call::CallChoice>,
    /// A call is taking over from a voice note: nothing records for this moment, and the call comes next in the same pill.
    pub switching: bool,
    /// A Live Assist session runs and its card is hidden: the pill's More menu offers "Show Live Assist card" (PILL-06).
    pub assist_card_hidden: bool,
    /// A call records, Live Assist is on for this person and no session runs: More offers "Get help on this call",
    /// which starts Live Assist on this recording with no prep.
    pub assist_help: bool,
    /// A call records and Live Assist is on for this person: the pill and the captions show their Live Assist button for
    /// the whole call (`assist_open`), the same place and words whether a session runs or not.
    pub assist_button: bool,
    /// A call's Live Assist session runs on this computer (the button shows its card; else, a practice's included, it
    /// starts one on this call).
    pub assist_running: bool,
    /// A Live Assist start is under way: both buttons say they are busy, and a click shows the card when it comes.
    pub assist_starting: bool,
    /// The running session's words of the call are on their way: the speech engine's limit on new sessions holds them
    /// back for up to about a minute (CA-A9). The Live Assist buttons' tip says "Starting…"; they still show the card.
    pub assist_stream_starting: bool,
    /// The person's storage while a recording runs (contract 2.0.0-al): "urgent" (almost full) or "full", which the
    /// pill says; none otherwise.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub storage: Option<&'static str>,
}

/// `main:navigate`: which view the main window opens on.
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct NavigatePayload {
    pub view: String,
    pub pending_id: Option<String>,
    pub rename: bool,
    /// A recording to open in the library (an OS notification was clicked, B18).
    pub recording_id: Option<String>,
    /// A share, project or request link of the server to open in place (an `echoledger://open` link, since v1.5);
    /// the page resolves it with `links_resolve`.
    pub link: Option<String>,
    /// A Settings page or setting to open ("share_privacy.check", since v1.8.1: the privacy badge opens Share Check). With the
    /// view "project": which one.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub section: Option<String>,
}

/// Whether the pill reminds the person to tell the others they record (pure): a call (or meeting) only, while the
/// Recording reminder is on.
pub fn consent_reminder(mode: Option<crate::audio::RecordingMode>, on: bool) -> bool {
    on && mode == Some(crate::audio::RecordingMode::Call)
}

pub fn recording_state_now(app: &AppHandle) -> RecordingState {
    let state = app.state::<AppState>();
    let info = state.capture.info();
    RecordingState {
        active: info.is_some(),
        recording_id: info.as_ref().map(|i| i.client_ref.clone()),
        paused: state.capture.is_paused(),
        elapsed_ms: state.capture.elapsed_ms(),
        source_app: info.as_ref().map(|i| i.source_app.clone()),
        mode: info.as_ref().map(|i| i.mode),
        captions: state.stream.captions_on(),
        levels: state.capture.levels(),
        auto: info.is_some() && state.auto_started.load(std::sync::atomic::Ordering::SeqCst),
        hidden: state.pill_hidden.load(std::sync::atomic::Ordering::SeqCst),
        language: info.as_ref().and_then(|i| state.call_language(&i.client_ref)),
        bluetooth_mic: info.is_some() && state.bluetooth_mic.load(std::sync::atomic::Ordering::SeqCst),
        screens: info.as_ref().and_then(|_| state.screens.pill()),
        screens_auto: info.as_ref().is_none_or(|i| crate::screens::automatic_for(&state.settings().screen_auto_off, &i.source_app)),
        missing: if info.is_some() { state.recording_missing.lock().unwrap_or_else(|p| p.into_inner()).clone() } else { Vec::new() },
        device_note: if info.is_some() { state.device_status.lock().unwrap_or_else(|p| p.into_inner()).note(std::time::Instant::now()) } else { None },
        caller_name: info.as_ref().and_then(|i| crate::pending::running_caller_name(crate::actions::caller_here(&state, &i.client_ref))),
        call_choice: info.as_ref().and_then(|i| crate::actions::call_choice_of(&state, &i.client_ref)),
        start_banner: info.as_ref().is_some_and(|i| crate::actions::start_banner_shows(&state, &i.client_ref)),
        consent_reminder: consent_reminder(info.as_ref().map(|i| i.mode), state.settings().recording_reminder),
        default_choice: info.as_ref().and_then(|i| crate::actions::default_choice(&state, i)),
        switching: info.is_none() && state.recording_switch.load(std::sync::atomic::Ordering::SeqCst),
        assist_card_hidden: info.is_some() && crate::assist::live::card_offered(state.assist.session_id().is_some(), crate::lifecycle::on_screen(app, crate::privacy::ASSIST)),
        storage: info.as_ref().and_then(|_| crate::storage::recording_level(crate::storage::current(app).as_ref())),
        assist_help: info.as_ref().is_some_and(|i| i.mode == crate::audio::RecordingMode::Call)
            && state.assist.session_id().is_none()
            && crate::ui_flags::cached(&state).is_on("live_assist"),
        assist_button: crate::assist::live::button_shown(info.as_ref().map(|i| i.mode), crate::ui_flags::cached(&state).is_on("live_assist")),
        assist_running: info.is_some() && state.assist.practice() == Some(false),
        assist_starting: info.is_some() && crate::assist::live::starting(),
        // The speech engine's busy minute at the start (CA-A9): the buttons say "Starting…" and still work.
        assist_stream_starting: info.is_some() && matches!(state.stream.shown(crate::stt::one_stream::Feature::Assist), crate::stt::one_stream::Shown::Starting | crate::stt::one_stream::Shown::NoRoom),
    }
}

#[tauri::command]
pub async fn pause_recording(app: AppHandle) -> AppResult<AppStatus> {
    crate::actions::pause_recording(&app).await?;
    Ok(status(&app))
}

/// A transcript search from the library or the command palette (`GET /api/search`).
#[derive(Clone, Debug, Default, serde::Deserialize)]
#[serde(default, rename_all = "camelCase")]
pub struct SearchQuery {
    pub q: String,
    pub client_id: Option<String>,
    pub source_app: Option<String>,
    pub source_device: Option<String>,
    pub from: Option<String>,
    pub to: Option<String>,
    pub tag: Option<String>,
    pub bookmarked: bool,
    pub page: Option<u32>,
}

impl SearchQuery {
    /// The query parameters the server documents; empty filters are left out.
    pub fn params(&self) -> Vec<(String, String)> {
        let mut params = vec![("q".to_string(), self.q.trim().to_string())];
        for (key, value) in [
            ("client_id", &self.client_id),
            ("source_app", &self.source_app),
            ("source_device", &self.source_device),
            ("from", &self.from),
            ("to", &self.to),
            ("tag", &self.tag),
        ] {
            if let Some(v) = value.as_deref().map(str::trim).filter(|v| !v.is_empty()) {
                params.push((key.to_string(), v.to_string()));
            }
        }
        if self.bookmarked {
            params.push(("bookmarked".into(), "1".into()));
        }
        if let Some(page) = self.page.filter(|p| *p > 1) {
            params.push(("page".into(), page.to_string()));
        }
        params
    }
}

/// Searches every recording's title and transcript on the server.
#[tauri::command]
pub async fn search_library(state: State<'_, AppState>, query: SearchQuery) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    if query.q.trim().chars().count() < 2 {
        return Ok(serde_json::json!({ "data": [], "next_page": null }));
    }
    state.api()?.search(&query.params()).await
}

#[tauri::command]
pub async fn transcript_edit(state: State<'_, AppState>, id: String, index: usize, text: String, was: String) -> AppResult<serde_json::Value> {
    state.api()?.edit_transcript(&id, index, &text, &was).await
}

#[tauri::command]
pub async fn transcript_replace(state: State<'_, AppState>, id: String, find: String, replace: String, match_case: bool, whole_word: bool) -> AppResult<serde_json::Value> {
    state.api()?.replace_in_transcript(&id, &find, &replace, match_case, whole_word).await
}

#[tauri::command]
pub async fn transcript_restore(state: State<'_, AppState>, id: String) -> AppResult<serde_json::Value> {
    state.api()?.restore_transcript(&id).await
}

#[tauri::command]
pub async fn transcript_revisions(state: State<'_, AppState>, id: String) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    state.api()?.transcript_revisions(&id).await
}

#[tauri::command]
pub async fn speakers_rename(state: State<'_, AppState>, session_id: String, transcript_id: String, names: serde_json::Map<String, serde_json::Value>, remember_for_client: bool) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    state.api()?.rename_speakers(&session_id, &transcript_id, &names, remember_for_client).await
}

/// Where an export is saved: the Downloads folder (else the app data folder), with a free name.
pub fn export_target(dir: &std::path::Path, filename: &str) -> std::path::PathBuf {
    let path = dir.join(filename);
    if !path.exists() {
        return path;
    }
    let (stem, ext) = filename.rsplit_once('.').map_or((filename, ""), |(s, e)| (s, e));
    (2..1000)
        .map(|n| dir.join(if ext.is_empty() { format!("{stem} ({n})") } else { format!("{stem} ({n}).{ext}") }))
        .find(|p| !p.exists())
        .unwrap_or(path)
}

/// "Show as" (since v1.2): the Roman Urdu and English views of a transcript and their state.
#[tauri::command]
pub async fn transcript_views(app: AppHandle, id: String) -> AppResult<serde_json::Value> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    state.api()?.transcript_views(&id).await
}

/// "Show as" (since v1.2): starts making the Roman Urdu and English views (the server writes them on its queue).
#[tauri::command]
pub async fn transcript_views_make(app: AppHandle, id: String) -> AppResult<serde_json::Value> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    state.api()?.make_transcript_views(&id).await
}

/// The Show as views a transcript export can be made in (`view` of `GET /api/transcripts/{id}/export`).
pub const EXPORT_VIEWS: [&str; 4] = ["roman", "english", "urdu", "arabic"];

/// Saves a transcript where the person chooses (the dialog offers the server's file name in Downloads) and returns
/// the path, or `None` when they cancel. The print page (`html`) opens in the browser instead: its "Save as PDF"
/// keeps Urdu and Hindi shaping right. Unsure-word markers come from the server.
#[tauri::command]
pub async fn export_transcript(app: AppHandle, id: String, format: String, timestamps: bool, speakers: bool, view: Option<String>) -> AppResult<Option<String>> {
    ensure_unlocked(&app.state::<AppState>())?;
    use tauri_plugin_opener::OpenerExt;
    const FORMATS: [&str; 7] = ["txt", "md", "srt", "vtt", "json", "docx", "html"];
    if !FORMATS.contains(&format.as_str()) {
        return Err(AppError::msg("That export format is not available."));
    }
    let state = app.state::<AppState>();
    // Show as: the view on screen instead of the original words (anything else exports the original).
    let view = view.filter(|v| EXPORT_VIEWS.contains(&v.as_str()));
    let (bytes, filename) = state.api()?.export_transcript(&id, &format, timestamps, speakers, view.as_deref()).await?;
    if format == "html" {
        let path = export_target(&std::env::temp_dir(), &filename);
        std::fs::write(&path, bytes)?;
        app.opener().open_path(path.to_string_lossy(), None::<&str>).map_err(|e| AppError::msg(e.to_string()))?;
        return Ok(Some(path.to_string_lossy().into_owned()));
    }
    let Some(path) = crate::files::ask_save_path(&app, &filename, crate::files::format_label(&format)).await else { return Ok(None) };
    std::fs::write(&path, bytes)?;
    Ok(Some(path.to_string_lossy().into_owned()))
}

/// Export ▸ For AI, with screens (since 2.1, AIX-01): the transcript and the recording's screens as one package from
/// the server (`ai_zip` for agent tools, `ai_pdf` for chat apps), saved where the person chooses. A large recording
/// is made on the server's queue first; this waits for it, downloads it into a temporary file, and only then asks where
/// to keep it. Returns the path, or `None` when they cancel (the download is deleted).
#[tauri::command]
pub async fn export_for_ai(app: AppHandle, id: String, format: String) -> AppResult<Option<String>> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    if !crate::net::api::AI_EXPORT_FORMATS.contains(&format.as_str()) {
        return Err(AppError::msg("That export format is not available."));
    }
    // Downloaded whole first, then the dialog: no answer of the server is held open while the person picks a place.
    let downloaded = state.api()?.download_ai_export(&id, &format, &std::env::temp_dir()).await?;
    let label = crate::files::format_label(&format);
    let saved = crate::net::api::keep_where_chosen(&downloaded.path, || crate::files::ask_save_path(&app, &downloaded.filename, label)).await?;
    Ok(saved.map(|path| path.to_string_lossy().into_owned()))
}

/// Saves the recording's audio (its primary file) where the person chooses; `None` when they cancel.
#[tauri::command]
pub async fn save_audio(app: AppHandle, id: String) -> AppResult<Option<String>> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    let api = state.api()?;
    let detail = api.session(&id).await?;
    let Some(url) = detail.get("playback_url").and_then(serde_json::Value::as_str).filter(|u| !u.is_empty()).map(str::to_string) else {
        return Err(AppError::msg("The audio of this recording is not on the server, so there is nothing to save yet."));
    };
    let Some(path) = crate::files::ask_save_path(&app, &crate::files::audio_file_name(&detail), "Audio").await else { return Ok(None) };
    api.download_audio(&url, &path).await?;
    Ok(Some(path.to_string_lossy().into_owned()))
}

/// A recording's audio as a FLAC file for the player, where the web view cannot play Ogg Opus (STO-E: the desktop
/// uploads Ogg Opus, as the phone always has; WebKit plays Ogg only from macOS 15.4). The signed playback link is
/// downloaded and decoded as a stream into the app's cache, once per recording (`playback_cache`); the answer is the
/// file's path, which the player reads through the asset protocol.
#[tauri::command]
pub async fn playable_audio(app: AppHandle, session: String, id: String, url: String, fresh: Option<bool>) -> AppResult<String> {
    use crate::playback_cache;
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    let name = playback_cache::file_name(&session, &id).ok_or_else(|| AppError::msg("This recording cannot be played here."))?;
    let root = playback_cache::root(&app.path().app_cache_dir().map_err(|e| AppError::msg(e.to_string()))?);
    if fresh == Some(true) {
        // The copy failed in the player: made again from the download.
        let _ = std::fs::remove_file(root.join(&name));
    } else if let Some(path) = playback_cache::cached(&root, &name) {
        return Ok(path.to_string_lossy().into_owned());
    }
    std::fs::create_dir_all(&root)?;
    // Whose copy this is: one finished after sign-out, another account's sign-in or the recording's delete is dropped.
    let (account, started) = (state.sign_in_id(), std::time::Instant::now());
    // Its own name: two players asking at once each make a copy, and the last one moved in place is the one kept.
    let download = root.join(format!("{session}.{id}.{}.ogg", uuid::Uuid::new_v4()));
    if let Err(e) = state.api()?.download_audio(&url, &download).await {
        let _ = std::fs::remove_file(&download);
        return Err(e);
    }
    let (dir, file, handle) = (root.clone(), name.clone(), app.clone());
    let path = tokio::task::spawn_blocking(move || {
        let still = || {
            account.is_some() && handle.state::<AppState>().sign_in_id() == account && !playback_cache::forgotten_since(&session, started)
        };
        let made = playback_cache::finish(&dir, &file, &download, still);
        if let Ok(path) = &made {
            playback_cache::prune(&dir, Some(path), std::time::SystemTime::now());
        }
        made
    })
    .await
    .map_err(|e| AppError::msg(e.to_string()))?
    .map_err(AppError::msg)?;
    Ok(path.to_string_lossy().into_owned())
}

/// The player's copies of these recordings go: they were deleted, or their audio went to Trash, on this computer
/// (`playback_cache`). [ids] None: all of them (Free up space moves audio the app does not list).
fn forget_playable(app: &AppHandle, ids: Option<&[String]>) {
    let Ok(cache) = app.path().app_cache_dir() else { return };
    let root = crate::playback_cache::root(&cache);
    match ids {
        Some(ids) => ids.iter().for_each(|id| crate::playback_cache::forget_session(&root, id)),
        None => crate::playback_cache::clear_all(&root),
    }
}

/// The lines of these calls that still wait to be sent go (`madad::last_records`): the recordings were deleted here, and
/// what was said in them does not stay behind or go out once more.
fn forget_call_lines(app: &AppHandle, ids: &[String]) {
    let lines = crate::madad::last_records::here(&app.state::<AppState>().data_dir);
    ids.iter().for_each(|id| lines.forget(id));
}

/// Send to WhatsApp → Text and voice (v1.6, P5.5): the recording's audio saved in Downloads under a free name, without
/// a dialog, so the person can attach it in WhatsApp; returns its path.
#[tauri::command]
pub async fn save_audio_downloads(app: AppHandle, id: String) -> AppResult<String> {
    audio_to_downloads(&app, &id).await
}

async fn audio_to_downloads(app: &AppHandle, id: &str) -> AppResult<String> {
    let state = app.state::<AppState>();
    let audio = audio_source(app, id).await?;
    let dir = app.path().download_dir().unwrap_or_else(|_| state.data_dir.clone());
    let path = export_target(&dir, &audio.name);
    state.api()?.download_audio(&audio.url, &path).await?;
    Ok(path.to_string_lossy().into_owned())
}

/// The recording's audio as the server has it now.
struct AudioSource {
    url: String,
    name: String,
    /// The audio's version and size (`share_sheet::audio_version`).
    version: String,
    size: Option<u64>,
}

/// The recording's audio link, file name and version; an error when the audio is not on the server.
async fn audio_source(app: &AppHandle, id: &str) -> AppResult<AudioSource> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    let detail = state.api()?.session(id).await?;
    let Some(url) = detail.get("playback_url").and_then(serde_json::Value::as_str).filter(|u| !u.is_empty()).map(str::to_string) else {
        return Err(AppError::msg("The audio of this recording is not on the server, so there is nothing to save yet."));
    };
    let (version, size) = crate::share_sheet::audio_version(&detail);
    Ok(AudioSource { url, name: crate::files::audio_file_name(&detail), version, size })
}

/// The pictures kept on this computer (2.0.0-l) are this account's: removed on sign-out and when an account signs in.
fn forget_avatars(app: &AppHandle) {
    crate::my_account::clear_avatars(&app.state::<AppState>().data_dir);
}

/// Send to WhatsApp's share copies (F6) are this account's: removed on sign-out and when an account signs in. So are
/// the player's copies of recordings (STO-E, `playback_cache`).
fn forget_whatsapp_shares(app: &AppHandle) {
    let state = app.state::<AppState>();
    crate::share_sheet::clear_all(&crate::share_sheet::share_root(app.path().app_cache_dir().ok(), &state.data_dir));
    crate::share_sheet::clear_all(&crate::madad::share_card::card_root(app.path().app_cache_dir().ok(), &state.data_dir));
    if let Ok(cache) = app.path().app_cache_dir() {
        crate::playback_cache::clear_all(&crate::playback_cache::root(&cache));
    }
}

/// Send to WhatsApp (v1.6, P5.5): opens `wa.me` with the text (WhatsApp, else WhatsApp Web). True when the text was
/// too long for the address and was cut (the window has put the whole text on the clipboard).
#[tauri::command]
pub fn whatsapp_open(app: AppHandle, text: String) -> AppResult<bool> {
    use tauri_plugin_opener::OpenerExt;
    if text.trim().is_empty() {
        return Err(AppError::msg("There is nothing to send yet."));
    }
    let (url, cut) = crate::whatsapp::whatsapp_url(&text);
    app.opener().open_url(url, None::<&str>).map_err(|e| AppError::msg(e.to_string()))?;
    Ok(cut)
}

/// Send to WhatsApp → Text and voice (F6): the audio kept in the app's cache (one copy per recording and audio version,
/// used again on a retry; the others removed once this share has settled, and all of them on sign-out), then the text and the file handed to the system's share (WhatsApp's share on the Mac, the Share window on
/// Windows). When that cannot be used, or `share` is false (the window's "Open WhatsApp with the text instead"): the
/// voice in Downloads (one copy per recording), wa.me with the text as before, and the file on the clipboard to paste
/// into the chat (`share_sheet`).
#[tauri::command]
pub async fn whatsapp_share_voice(app: AppHandle, id: String, text: String, share: Option<bool>) -> AppResult<crate::share_sheet::ShareOutcome> {
    use crate::share_sheet::{self, ShareOutcome};
    if text.trim().is_empty() {
        return Err(AppError::msg("There is nothing to send yet."));
    }
    let audio = audio_source(&app, &id).await?;
    let state = app.state::<AppState>();
    let root = share_sheet::share_root(app.path().app_cache_dir().ok(), &state.data_dir);
    let key = share_sheet::cache_key(&id, &audio.version);
    let cached = root.join(&key).join(&audio.name);
    if !share_sheet::is_cached(&cached, audio.size) {
        // The folder is this audio version's own; whatever is in it is a copy that did not finish.
        let _ = std::fs::remove_dir_all(root.join(&key));
        std::fs::create_dir_all(root.join(&key))?;
        state.api()?.download_audio(&audio.url, &cached).await?;
    }
    let outcome = async {
        if share.unwrap_or(true)
            && let Some(outcome) = share_sheet::settled(&share_sheet::share(&app, text.trim(), &cached.to_string_lossy()).await)
        {
            return Ok(outcome);
        }
        let downloads = app.path().download_dir().unwrap_or_else(|_| state.data_dir.clone());
        let path = share_sheet::downloads_copy(&downloads, &audio.name, &cached)?.to_string_lossy().into_owned();
        let file_on_clipboard = share_sheet::file_to_clipboard(&app, &path).await;
        let text_cut = whatsapp_open(app.clone(), text)?;
        AppResult::Ok(ShareOutcome::Fallback { path, file_on_clipboard, text_cut, paste_keys: share_sheet::paste_keys(std::env::consts::OS).into() })
    }
    .await;
    // Settled: the copies of earlier shares go (one still open until now could have been reading its copy).
    share_sheet::clear_other_shares(&root, &key);
    outcome
}

// ---- Settings export / import (B19) -----------------------------------------------------------------------------

/// Keys never exported or imported: the pairing (server, pins, device) and the client of this server.
/// `consentAcknowledged` stays out too: the recording-laws notice is acknowledged by the person using this install, never by a file.
/// `installId` (v1.6) is this install's own: another computer that imported it would sign in as this one. `signInId`
/// (2.0.0-p) is this sign-in's: imported, the window would read what it kept for another sign-in as this one's.
/// Screen help's switch and window (`call_prefs::DEVICE_ONLY`) stay on this computer: never in a file either.
/// `errorReports` is the person's choice on this computer (error_reports.rs): a file from another never turns it back on.
pub const NOT_PORTABLE: [&str; 12] = [
    "serverUrl", "pins", "deviceId", "deviceName", "installId", "signInId", "clientId", "onboardingDone", "consentAcknowledged", "assistScreenHelp",
    "screenHelpTarget", "errorReports",
];
/// The `format` marker of an exported settings file.
pub const SETTINGS_FORMAT: &str = "echoledger-settings";

/// The settings as a portable JSON document: everything but the pairing. There are no secrets in settings; the
/// device token lives in the system keychain and the PIN hash in its own file.
pub fn portable_settings(settings: &Settings) -> serde_json::Value {
    let mut value = serde_json::to_value(settings).unwrap_or_default();
    if let Some(map) = value.as_object_mut() {
        for key in NOT_PORTABLE {
            map.remove(key);
        }
    }
    serde_json::json!({ "format": SETTINGS_FORMAT, "version": 1, "settings": value })
}

/// The patch and shortcuts of an exported file; an error for anything that is not one.
pub fn read_portable(text: &str) -> AppResult<(SettingsPatch, Option<serde_json::Map<String, serde_json::Value>>)> {
    let doc: serde_json::Value = serde_json::from_str(text).map_err(|_| AppError::msg("That is not an EchoLedger settings file."))?;
    if doc.get("format").and_then(serde_json::Value::as_str) != Some(SETTINGS_FORMAT) {
        return Err(AppError::msg("That is not an EchoLedger settings file."));
    }
    let mut map = doc.get("settings").and_then(serde_json::Value::as_object).cloned().ok_or_else(|| AppError::msg("The file has no settings."))?;
    for key in NOT_PORTABLE {
        map.remove(key);
    }
    let shortcuts = map.remove("shortcuts").and_then(|v| v.as_object().cloned());
    // Values this build does not know (a newer export) are dropped one by one, like Settings::from_value does.
    let mut clean = serde_json::Map::new();
    for (key, value) in map {
        let mut probe = clean.clone();
        probe.insert(key.clone(), value.clone());
        if serde_json::from_value::<SettingsPatch>(serde_json::Value::Object(probe)).is_ok() {
            clean.insert(key, value);
        }
    }
    let patch = serde_json::from_value::<SettingsPatch>(serde_json::Value::Object(clean)).map_err(|e| AppError::msg(e.to_string()))?;
    Ok((patch, shortcuts))
}

/// Saves the settings (without the pairing) as a file in Downloads; returns its path.
#[tauri::command]
pub fn settings_export(app: AppHandle) -> AppResult<String> {
    let state = app.state::<AppState>();
    let doc = portable_settings(&state.settings());
    let dir = app.path().download_dir().unwrap_or_else(|_| state.data_dir.clone());
    let path = export_target(&dir, &format!("EchoLedger settings {}.json", chrono::Local::now().format("%Y-%m-%d")));
    std::fs::write(&path, serde_json::to_vec_pretty(&doc)?)?;
    Ok(path.to_string_lossy().into_owned())
}

/// What an exported settings file may change of the app lock (pure): on, where this computer has a PIN (it is not part of an
/// export). A file never turns it off.
fn lock_from_file(wanted: Option<bool>, has_pin: bool) -> Option<bool> {
    wanted.filter(|on| *on && has_pin)
}

/// Applies an exported settings file; the pairing stays as it is.
#[tauri::command]
pub fn settings_import(app: AppHandle, text: String) -> AppResult<Settings> {
    let (mut patch, shortcuts) = read_portable(&text)?;
    patch.app_lock = lock_from_file(patch.app_lock, app.state::<AppState>().app_lock().is_ok_and(|lock| lock.is_some()));
    let mut settings = update_settings(app.clone(), patch)?;
    if let Some(shortcuts) = shortcuts {
        let state = app.state::<AppState>();
        let mut map = settings.shortcuts.clone();
        for (key, value) in shortcuts {
            if let (Ok(action), Some(accelerator)) = (serde_json::from_value::<crate::shortcuts::Action>(serde_json::Value::String(key)), value.as_str())
                && (accelerator.is_empty() || crate::shortcuts::parse(accelerator).is_ok())
            {
                map.insert(action, accelerator.to_string());
            }
        }
        if crate::shortcuts::duplicates(&map).is_empty() {
            settings = state.update_settings(|s| s.shortcuts = map.clone())?;
            let errors = crate::shortcuts::register_all(&app, &map);
            *state.shortcut_errors.lock().unwrap_or_else(|p| p.into_inner()) = errors;
        }
    }
    Ok(settings)
}
// ---- App lock (B16) ---------------------------------------------------------------------------------------------

/// What the lock screen and Settings need. The PIN hash itself never leaves the Rust side.
#[derive(Clone, Debug, Serialize, PartialEq, Eq)]
#[serde(rename_all = "camelCase")]
pub struct LockStatus {
    pub enabled: bool,
    pub locked: bool,
    pub has_pin: bool,
    /// `windows_hello`, `touch_id` or null when the system offers neither.
    pub os_method: Option<String>,
    /// Seconds before another PIN try is accepted.
    pub retry_after_seconds: u64,
}

pub fn lock_status_of(state: &AppState) -> LockStatus {
    // First of all: a lock that could not be read at the start is read now, and then it may be open (`AppState::app_lock`).
    let lock = state.app_lock();
    let wait = state.lock.attempts.lock().unwrap_or_else(|p| p.into_inner()).wait(std::time::Instant::now());
    LockStatus {
        enabled: lock.as_ref().map_or_else(|_| state.settings().app_lock, |lock| lock.as_ref().is_some_and(|lock| lock.on)),
        locked: state.lock.is_locked(),
        has_pin: lock.is_ok_and(|lock| lock.is_some()),
        os_method: crate::lock::os::method().map(str::to_string),
        retry_after_seconds: wait.as_secs() + u64::from(wait.subsec_nanos() > 0),
    }
}

/// Library, transcript and export commands refuse to answer while the app is locked.
/// What stops an import (pure): a locked EchoLedger ("EchoLedger is locked."), or a viewer's computer (its sentence).
pub fn import_refusal(locked: bool, viewer: Option<String>) -> Option<String> {
    if locked { Some("EchoLedger is locked.".into()) } else { viewer }
}

/// Every import's guard, one for all (the Import button and a drop on the window; Open With and a drop on the Dock icon,
/// dock::opened): nothing is uploaded on the person's account while EchoLedger is locked, nor from a viewer's computer.
pub fn may_import(state: &AppState) -> AppResult<()> {
    match import_refusal(state.lock.is_locked(), state.viewer_refusal()) {
        Some(refusal) => Err(AppError::Message(refusal)),
        None => Ok(()),
    }
}

pub fn ensure_unlocked(state: &AppState) -> AppResult<()> {
    if state.lock.is_locked() { Err(AppError::msg("EchoLedger is locked.")) } else { Ok(()) }
}

fn emit_lock(app: &AppHandle) {
    let status = lock_status_of(&app.state::<AppState>());
    // A recording's own window shows what the lock covers: it closes with the lock (the main window's page locks itself).
    if status.locked {
        crate::recording_window::close_all(app);
        crate::madad::page_window::close(app);
    }
    let _ = app.emit("lock:changed", status);
}

#[tauri::command]
pub fn lock_status(state: State<'_, AppState>) -> LockStatus {
    lock_status_of(&state)
}

/// Locks now (when the lock is on). Recording, captions and uploads carry on.
#[tauri::command]
pub fn lock_now(app: AppHandle) -> LockStatus {
    let state = app.state::<AppState>();
    if state.settings().app_lock {
        state.lock.set_locked(true);
        emit_lock(&app);
        clear_copied_codes(&app);
    }
    lock_status_of(&state)
}

/// Recovery codes copied before a lock leave the clipboard with it (secret_copy.rs).
fn clear_copied_codes(app: &AppHandle) {
    let app = app.clone();
    tauri::async_runtime::spawn(async move { crate::secret_copy::clear_now(&app).await });
}

/// The UI saw the person use the app; resets the lock-after timer.
#[tauri::command]
pub fn lock_touch(state: State<'_, AppState>) {
    if !state.lock.is_locked() {
        state.lock.touch();
    }
}

/// Asks Windows Hello, Touch ID or the Mac's password; `reason` stands in the system's own window.
async fn verified_by_the_computer(app: &AppHandle, reason: &'static str) -> AppResult<bool> {
    let window = main_window_handle(app);
    tauri::async_runtime::spawn_blocking(move || crate::lock::os::verify(window, reason)).await.map_err(|e| AppError::msg(e.to_string()))?.map_err(AppError::msg)
}

/// Unlocks with Windows Hello or Touch ID.
#[tauri::command]
pub async fn lock_unlock_os(app: AppHandle) -> AppResult<LockStatus> {
    let verified = verified_by_the_computer(&app, "Unlock EchoLedger").await?;
    let state = app.state::<AppState>();
    if verified {
        state.lock.attempts.lock().unwrap_or_else(|p| p.into_inner()).succeed();
        state.lock.set_locked(false);
        emit_lock(&app);
    }
    Ok(lock_status_of(&state))
}

/// The PIN is right. Wrong ones make the next try wait.
fn check_pin(state: &AppState, pin: &str) -> AppResult<()> {
    let now = std::time::Instant::now();
    let wait = state.lock.attempts.lock().unwrap_or_else(|p| p.into_inner()).wait(now);
    if !wait.is_zero() {
        return Err(AppError::msg(format!("Too many tries. Try again in {} seconds.", wait.as_secs().max(1))));
    }
    let lock = state.app_lock().map_err(AppError::Keychain)?;
    let mut attempts = state.lock.attempts.lock().unwrap_or_else(|p| p.into_inner());
    if lock.is_some_and(|lock| crate::lock::verify_pin(&lock.pin_hash, pin)) {
        attempts.succeed();
        return Ok(());
    }
    attempts.fail(now);
    Err(AppError::msg("That PIN is not right."))
}

/// Unlocks with the PIN; wrong PINs make the next try wait.
#[tauri::command]
pub fn lock_unlock_pin(app: AppHandle, pin: String) -> AppResult<LockStatus> {
    let state = app.state::<AppState>();
    check_pin(&state, &pin)?;
    state.lock.set_locked(false);
    emit_lock(&app);
    Ok(lock_status_of(&state))
}

/// Before the lock is turned off or its PIN changed: the PIN, or without one the computer's own check. True when it was
/// right; it counts for one change, for two minutes.
#[tauri::command]
pub async fn lock_prove(app: AppHandle, pin: Option<String>) -> AppResult<bool> {
    let proven = match &pin {
        Some(pin) => check_pin(&app.state::<AppState>(), pin).map(|()| true)?,
        None => verified_by_the_computer(&app, "Change App lock").await?,
    };
    if proven {
        app.state::<AppState>().lock.prove(std::time::Instant::now());
    }
    Ok(proven)
}

/// The window asks before it changes the lock; this is what a change without the answer gets.
const PROVE_FIRST: &str = "Type your PIN first.";

/// The lock on or off, in the key store first, where it counts (`AppState::settle_app_lock`). Off only after `lock_prove`:
/// an open app is not proof that its owner sits there.
fn switch_app_lock(state: &AppState, on: bool) -> AppResult<()> {
    if !on && !state.lock.take_proof(std::time::Instant::now()) {
        return Err(AppError::msg(PROVE_FIRST));
    }
    let Some(lock) = state.app_lock().map_err(AppError::Keychain)? else { return Ok(()) };
    state.set_app_lock(Some(crate::lock::AppLock { on, ..lock })).map_err(AppError::Keychain)
}

/// Sets or changes the PIN (only while unlocked; with the lock on only after `lock_prove`).
#[tauri::command]
pub fn lock_set_pin(app: AppHandle, pin: String) -> AppResult<LockStatus> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    set_pin(&state, &pin)?;
    emit_lock(&app);
    Ok(lock_status_of(&state))
}

fn set_pin(state: &AppState, pin: &str) -> AppResult<()> {
    if !crate::lock::pin_is_valid(pin) {
        return Err(AppError::msg("Use 4 to 12 digits."));
    }
    let on = state.settings().app_lock;
    if on && !state.lock.take_proof(std::time::Instant::now()) {
        return Err(AppError::msg(PROVE_FIRST));
    }
    state.set_app_lock(Some(crate::lock::AppLock { pin_hash: crate::lock::hash_pin(pin), on })).map_err(AppError::Keychain)?;
    // One of a version before 2.4.1, which the key store could not take in until now.
    let _ = std::fs::remove_file(paths::app_lock(&state.data_dir));
    Ok(())
}

/// The PIN is forgotten: this computer is signed out, and the lock goes with the sign-in, as at every sign-out (`unpair`).
/// What opens the app is a new sign-in; a recording that runs goes on, and what waits for its upload waits for its account.
#[tauri::command]
pub async fn lock_forgotten(app: AppHandle) -> AppResult<AppStatus> {
    let state = app.state::<AppState>();
    // Without a sign-in (the key store could not be read, say) there is none to end, and nothing that could stop it.
    if state.token.lock().unwrap_or_else(|p| p.into_inner()).is_some() {
        return unpair(app.clone()).await;
    }
    let _ = std::fs::remove_file(paths::library(&state.data_dir));
    *state.library.lock().await = LibraryCache::default();
    crate::actions::emit_status(&app);
    {
        // One sign-in or sign-out at a time, as in `unpair`.
        let _one_at_a_time = state.sign_in_lock.lock().await;
        end_app_lock(&app);
    }
    Ok(status(&app))
}

/// The app lock ends with its sign-in (`AppState::forget_app_lock`), and the windows hear of it when one was there.
fn end_app_lock(app: &AppHandle) -> bool {
    let state = app.state::<AppState>();
    let there = state.settings().app_lock || state.lock.is_locked();
    state.forget_app_lock();
    if there {
        let _ = app.emit("settings:changed", state.settings());
        emit_lock(app);
    }
    there
}

/// Locks an idle app after the chosen minutes. Checks twice a minute; costs nothing while the lock is off.
pub fn spawn_idle_lock(app: AppHandle) {
    tauri::async_runtime::spawn(async move {
        loop {
            tokio::time::sleep(std::time::Duration::from_secs(30)).await;
            let state = app.state::<AppState>();
            let settings = state.settings();
            if !state.lock.is_locked() && crate::lock::idle_expired(settings.app_lock, settings.lock_after_minutes, state.lock.last_activity(), std::time::Instant::now()) {
                state.lock.set_locked(true);
                emit_lock(&app);
                crate::secret_copy::clear_now(&app).await;
            }
        }
    });
}

/// Devices paired with the server and its recent audit log (B16).
#[tauri::command]
pub async fn security_overview(state: State<'_, AppState>) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    state.api()?.security().await
}

/// Revokes another paired device.
#[tauri::command]
pub async fn device_revoke(state: State<'_, AppState>, id: String) -> AppResult<()> {
    ensure_unlocked(&state)?;
    state.api()?.revoke_device(&id).await
}
/// Recordings deleted within the server's Trash hours (B17).
#[tauri::command]
pub async fn bin_list(state: State<'_, AppState>) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    state.api()?.bin().await
}

/// Restores a recording from the undo bin and syncs the library so it is back everywhere.
#[tauri::command]
pub async fn session_restore(app: AppHandle, id: String) -> AppResult<serde_json::Value> {
    ensure_unlocked(&app.state::<AppState>())?;
    let item = app.state::<AppState>().api()?.restore_session(&id).await?;
    let _ = refresh_library_inner(&app).await;
    Ok(item)
}

/// Erases a binned recording now.
#[tauri::command]
pub async fn bin_erase(app: AppHandle, id: String) -> AppResult<()> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    state.api()?.erase_from_bin(&id).await?;
    forget_playable(&app, Some(std::slice::from_ref(&id)));
    forget_call_lines(&app, std::slice::from_ref(&id));
    Ok(())
}

/// The storage meter and the retention in days.
#[tauri::command]
pub async fn storage_info(state: State<'_, AppState>) -> AppResult<serde_json::Value> {
    state.api()?.storage().await
}
/// The pill's Free up space (a call not recorded for full storage): the main window with the sheet open.
#[tauri::command]
pub fn storage_open_free_up(app: AppHandle) {
    crate::actions::open_free_up(&app);
}

/// Get more storage (STO-D, 2.0.0-an): the storage's `get_more_url` in the browser, only when it is a page of the
/// signed-in server (`storage::get_more_link`); the window keeps its own upgrade otherwise.
#[tauri::command]
pub fn storage_get_more_open(app: AppHandle, url: String) -> AppResult<()> {
    use tauri_plugin_opener::OpenerExt;
    let server = app.state::<AppState>().settings().server_url;
    let page = crate::storage::get_more_link(&url, server.as_deref()).ok_or_else(|| AppError::msg("That page is not on your server."))?;
    app.opener().open_url(page, None::<&str>).map_err(|e| AppError::msg(format!("The browser could not be opened: {e}")))
}

/// The storage add-ons now and to come (`GET /api/v1/storage/addons`); none from an older server.
#[tauri::command]
pub async fn storage_addons(app: AppHandle) -> AppResult<Option<crate::storage::StorageAddons>> {
    app.state::<AppState>().api()?.storage_addons().await
}

/// The after-call card of a call not recorded is answered: Free up space (`free_up`, the main window on the sheet) or
/// Not now.
#[tauri::command]
pub fn after_call_refused(app: AppHandle, free_up: bool) {
    crate::actions::answer_refused(&app, free_up);
}

/// The person's storage now (`GET /api/v1/storage`, contract 2.0.0-al): kept, said with the status, and the held
/// recordings that fit go again. None from an older server.
#[tauri::command]
pub async fn storage_space(app: AppHandle) -> AppResult<Option<crate::storage::StorageSpace>> {
    crate::storage::refresh(&app).await
}

/// Free up space (`POST /api/v1/storage/free-up`): a preview changes nothing; applied, the new storage is kept and the
/// Library is read again (the audio of those recordings is in the Trash now).
#[tauri::command]
pub async fn storage_free_up(app: AppHandle, request: crate::storage::FreeUpRequest) -> AppResult<crate::storage::FreeUp> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    let answer = state.api()?.free_up(&request).await?;
    if !request.preview {
        forget_playable(&app, None);
        match answer.storage.clone() {
            Some(space) => crate::storage::keep(&app, Some(space), false),
            None => {
                let _ = crate::storage::refresh(&app).await;
            }
        }
        let _ = refresh_library_inner(&app).await;
    }
    Ok(answer)
}

/// Restore audio (`POST /api/sessions/{id}/audio/restore`): the recording as the Library has it now. `409 audio_gone`
/// reads as [`crate::error::AUDIO_GONE_TEXT`].
#[tauri::command]
pub async fn session_audio_restore(app: AppHandle, id: String) -> AppResult<serde_json::Value> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    let (session, storage) = state.api()?.restore_audio(&id).await?;
    match storage {
        Some(space) => crate::storage::keep(&app, Some(space), false),
        None => {
            let _ = crate::storage::refresh(&app).await;
        }
    }
    let _ = refresh_library_inner(&app).await;
    Ok(session)
}

/// The activity centre (B18): newest notifications with the unread count.
#[tauri::command]
pub async fn activity_list(state: State<'_, AppState>, limit: Option<u32>) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    state.api()?.activity(limit.unwrap_or(30).clamp(1, 100)).await
}

/// One group's items (2.0.0-r; `upload_failed` is the only one), newest first.
#[tauri::command]
pub async fn activity_group_list(state: State<'_, AppState>, group: String, limit: Option<u32>) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    if group != crate::activity::UPLOAD_FAILED_GROUP {
        return Err(AppError::msg("This group does not exist."));
    }
    state.api()?.activity_in_group(&group, limit.unwrap_or(50).clamp(1, 100)).await
}

/// The groups with an unresolved item (2.0.0-r): "3 recordings didn't finish uploading".
#[tauri::command]
pub async fn activity_groups(state: State<'_, AppState>) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    state.api()?.activity_groups().await
}

/// The one Activity number (2.0.0-r, `GET /api/badge`): the same on the phone and the web console. `null` from a server
/// older than it (the window then counts its own); any other failure is an error, and the window keeps the last number.
#[tauri::command]
pub async fn badge_get(state: State<'_, AppState>) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    match state.api()?.badge().await {
        Err(e) if e.is_missing_route() => Ok(serde_json::Value::Null),
        answer => answer,
    }
}

/// Retry all (BE-03): this computer's failed uploads go back to the queue at once, and the server asks the person's other
/// devices to do the same (`activity::retry_all`: `{retry_requested_at, count, here}`, and `others` when the server
/// couldn't be asked: `offline` or `failed`). Whose uploads and whose request are fixed before anything is sent.
#[tauri::command]
pub async fn activity_retry_all(app: AppHandle, group: String) -> AppResult<serde_json::Value> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    if group != crate::activity::UPLOAD_FAILED_GROUP {
        return Err(AppError::msg("This group does not exist."));
    }
    let owner = state.owner();
    let answer = crate::activity::retry_all(state.api(), &state.data_dir, &state.queue_lock, owner.as_ref(), &group).await;
    if let Some(n) = answer.as_ref().ok().and_then(|a| a.get("here")).and_then(serde_json::Value::as_u64) {
        crate::actions::retried_uploads(&app, usize::try_from(n).unwrap_or(0));
    }
    let _ = app.emit("activity:updated", 0u64);
    answer
}

/// Marks the given notifications read, or all of them.
#[tauri::command]
pub async fn activity_read(app: AppHandle, ids: Option<Vec<String>>) -> AppResult<serde_json::Value> {
    let answer = app.state::<AppState>().api()?.mark_activity_read(ids.as_deref()).await?;
    let _ = app.emit("activity:updated", answer.get("unread_count").and_then(serde_json::Value::as_u64).unwrap_or(0));
    Ok(answer)
}
fn main_window_handle(app: &AppHandle) -> isize {
    #[cfg(windows)]
    {
        app.get_webview_window("main").and_then(|w| w.hwnd().ok()).map(|h| h.0 as isize).unwrap_or(0)
    }
    #[cfg(not(windows))]
    {
        let _ = app;
        0
    }
}
/// Fields a recording or client-folder change may carry; anything else from the UI is dropped.
/// `language` (since v1.2) changes the recording's language without re-transcribing it.
pub const SESSION_PATCH_KEYS: [&str; 6] = ["title", "client_id", "pinned", "keep", "labels", "language"];
/// `keep_forever` since 2.0.0-am (STO-A): the project's recordings are never deleted automatically.
/// `icon`, `color_token` and `description` since contract 2.0.0-cd (the redesigned Projects).
/// `link_yes` since contract 2.0.0-dt: its share links also show what came into it by itself.
pub const CLIENT_PATCH_KEYS: [&str; 13] = ["name", "color", "avatar", "pinned", "language", "ai_notes", "parent_id", "screens", "keep_forever", "icon", "color_token", "description", "link_yes"];
/// `important` and `unimportant` since UX-22 (Mark as important; the server has taken them since contract 2.0.0-i).
pub const BULK_ACTIONS: [&str; 10] = ["move", "label", "unlabel", "pin", "unpin", "keep", "unkeep", "important", "unimportant", "delete"];
pub const BULK_EXPORT_FORMATS: [&str; 6] = ["txt", "md", "srt", "vtt", "json", "docx"];
/// The server takes at most this many recordings per bulk action.
pub const MAX_BULK: usize = 200;

/// Keeps only the allowed keys of a patch.
pub fn allowed_patch(patch: &serde_json::Map<String, serde_json::Value>, keys: &[&str]) -> serde_json::Map<String, serde_json::Value> {
    patch.iter().filter(|(k, _)| keys.contains(&k.as_str())).map(|(k, v)| (k.clone(), v.clone())).collect()
}

/// Checks a bulk request before it goes to the server: a known action, 1-200 recordings, a label when needed.
pub fn check_bulk(ids: &[String], action: &str, label: Option<&str>) -> AppResult<()> {
    if !BULK_ACTIONS.contains(&action) {
        return Err(AppError::msg("That action is not available."));
    }
    if ids.is_empty() || ids.len() > MAX_BULK {
        return Err(AppError::msg(format!("Choose between 1 and {MAX_BULK} recordings.")));
    }
    if matches!(action, "label" | "unlabel") && label.is_none_or(|l| l.trim().is_empty()) {
        return Err(AppError::msg("Type a label first."));
    }
    Ok(())
}

/// Pins, labels, renames or moves one recording, then refreshes the library so every view shows the change.
#[tauri::command]
pub async fn session_organise(app: AppHandle, id: String, patch: serde_json::Map<String, serde_json::Value>) -> AppResult<serde_json::Value> {
    let patch = allowed_patch(&patch, &SESSION_PATCH_KEYS);
    if patch.is_empty() {
        return Err(AppError::msg("Nothing to change."));
    }
    let item = app.state::<AppState>().api()?.update_session(&id, &serde_json::Value::Object(patch)).await?;
    let _ = refresh_library_inner(&app).await;
    Ok(item)
}

/// One action for the selected recordings (move, label, unlabel, pin, unpin, delete); returns how many changed.
#[tauri::command]
pub async fn sessions_bulk(app: AppHandle, ids: Vec<String>, action: String, client_id: Option<String>, label: Option<String>) -> AppResult<u64> {
    check_bulk(&ids, &action, label.as_deref())?;
    let answer = app.state::<AppState>().api()?.bulk_sessions(&ids, &action, client_id.as_deref(), label.as_deref()).await?;
    if action == "delete" {
        forget_playable(&app, Some(&ids));
        forget_call_lines(&app, &ids);
    }
    let _ = refresh_library_inner(&app).await;
    Ok(answer.get("changed").and_then(serde_json::Value::as_u64).unwrap_or(0))
}

/// Saves the finished transcripts of the selected recordings as one zip file where the person chooses; returns its
/// path, or `None` when they cancel.
#[tauri::command]
pub async fn sessions_export(app: AppHandle, ids: Vec<String>, format: String, view: Option<String>) -> AppResult<Option<String>> {
    ensure_unlocked(&app.state::<AppState>())?;
    // Show as: each transcript in the view on screen where it is ready (anything else: their own words).
    let view = view.filter(|v| EXPORT_VIEWS.contains(&v.as_str()));
    if !BULK_EXPORT_FORMATS.contains(&format.as_str()) {
        return Err(AppError::msg("That export format is not available."));
    }
    if ids.is_empty() || ids.len() > MAX_BULK {
        return Err(AppError::msg(format!("Choose between 1 and {MAX_BULK} recordings.")));
    }
    let state = app.state::<AppState>();
    let (bytes, filename) = state.api()?.export_sessions_as(&ids, &format, view.as_deref()).await?;
    let Some(path) = crate::files::ask_save_path(&app, &filename, "Zip archive").await else { return Ok(None) };
    std::fs::write(&path, bytes)?;
    Ok(Some(path.to_string_lossy().into_owned()))
}

/// The most recordings one Transcribe selected or estimate takes (the server's limit).
pub const MAX_TRANSCRIBE: usize = 50;

/// Checks a selection to transcribe or estimate before anything is sent (pure).
pub fn check_transcribe(ids: &[String]) -> AppResult<()> {
    if ids.is_empty() || ids.len() > MAX_TRANSCRIBE {
        return Err(AppError::msg(format!("Choose between 1 and {MAX_TRANSCRIBE} recordings.")));
    }
    Ok(())
}

/// Transcribe on an audio-only recording (since v1.8): its transcript starts now; the library shows it processing.
#[tauri::command]
pub async fn session_transcribe(app: AppHandle, id: String) -> AppResult<serde_json::Value> {
    let answer = app.state::<AppState>().api()?.transcribe_session(&id).await?;
    let _ = refresh_library_inner(&app).await;
    Ok(answer)
}

/// Transcribe selected (since v1.8): `{started, skipped, minutes}`; nothing starts when the minutes left can't cover
/// them all.
#[tauri::command]
pub async fn sessions_transcribe(app: AppHandle, ids: Vec<String>) -> AppResult<serde_json::Value> {
    check_transcribe(&ids)?;
    let answer = app.state::<AppState>().api()?.transcribe_sessions(&ids).await?;
    let _ = refresh_library_inner(&app).await;
    Ok(answer)
}

/// What Transcribe selected would use, shown before it starts: `{minutes, minutes_left, items}`.
#[tauri::command]
pub async fn sessions_transcribe_estimate(app: AppHandle, ids: Vec<String>) -> AppResult<serde_json::Value> {
    check_transcribe(&ids)?;
    app.state::<AppState>().api()?.transcribe_estimate(&ids).await
}

/// The body of `POST /api/clients`: a trimmed name, and `parent_id` only for a subfolder (a top-level project sends
/// exactly the v1.1 body).
pub fn new_client_body(name: &str, color: Option<String>, avatar: Option<String>, parent_id: Option<String>) -> AppResult<serde_json::Value> {
    let name = name.trim();
    if name.is_empty() {
        return Err(AppError::msg("Give the project a name."));
    }
    let mut body = serde_json::json!({ "name": name, "color": color, "avatar": avatar });
    if let Some(parent) = parent_id.map(|p| p.trim().to_string()).filter(|p| !p.is_empty()) {
        body["parent_id"] = serde_json::json!(parent);
    }
    Ok(body)
}

/// The redesigned Projects' looks a new project may be made with (contract 2.0.0-cd).
pub const CLIENT_LOOKS_KEYS: [&str; 3] = ["icon", "color_token", "description"];

/// The icons a project may have (contract 2.0.0-cd "Project looks and Overview": Tabler names).
pub const PROJECT_ICONS: [&str; 30] = [
    "briefcase", "building", "building-store", "user", "users", "phone", "device-mobile", "code", "heart", "home", "star", "rocket", "school",
    "stethoscope", "scale", "shopping-cart", "truck", "plane", "camera", "microphone", "music", "palette", "book", "file-text", "chart-bar",
    "coin", "tool", "leaf", "world", "flag",
];
/// The colours a project may have (contract 2.0.0-cd), the label presets of the same names.
pub const PROJECT_COLOURS: [&str; 8] = ["teal", "blue", "indigo", "purple", "pink", "red", "amber", "green"];
/// The longest line a project's description may be, in characters.
pub const PROJECT_DESCRIPTION_MAX: usize = 140;

/// A project's id as it goes into a path (`clients/{id}/…`): letters, digits, `-` and `_` only, as the server makes them.
pub fn project_id(id: &str) -> AppResult<&str> {
    if crate::my_account::safe_id(id) {
        Ok(id)
    } else {
        Err(AppError::msg("That is no longer on the server."))
    }
}

/// A project's looks as the page gives them, checked before they are sent, as a server older than 2.0.0-cd has no rules
/// for them: `icon` one of [`PROJECT_ICONS`], `color_token` one of [`PROJECT_COLOURS`], `description` at most
/// [`PROJECT_DESCRIPTION_MAX`] characters; each may be `null` (back to the default). Other keys pass as they are.
pub fn checked_looks(patch: serde_json::Map<String, serde_json::Value>) -> AppResult<serde_json::Map<String, serde_json::Value>> {
    for (key, value) in &patch {
        let named = |list: &[&str]| value.is_null() || value.as_str().is_some_and(|v| list.contains(&v));
        let refusal = match key.as_str() {
            "icon" if !named(&PROJECT_ICONS) => Some("Choose an icon from the list."),
            "color_token" if !named(&PROJECT_COLOURS) => Some("Choose one of the colours."),
            "description" if !(value.is_null() || value.as_str().is_some_and(|v| v.chars().count() <= PROJECT_DESCRIPTION_MAX)) => {
                Some("Use at most 140 characters.")
            }
            _ => None,
        };
        if let Some(text) = refusal {
            return Err(AppError::msg(text));
        }
    }
    Ok(patch)
}

/// A new project's body with the looks it was given (only [`CLIENT_LOOKS_KEYS`], checked; nothing else from the page).
pub fn with_looks(mut body: serde_json::Value, looks: Option<&serde_json::Map<String, serde_json::Value>>) -> AppResult<serde_json::Value> {
    for (key, value) in checked_looks(looks.map(|l| allowed_patch(l, &CLIENT_LOOKS_KEYS)).unwrap_or_default())? {
        body[key] = value;
    }
    Ok(body)
}

/// A new client folder (a project; since v1.5 inside another one with `parent_id`; since 2.0.0-cd with its looks).
#[tauri::command]
pub async fn client_create(
    state: State<'_, AppState>,
    name: String,
    color: Option<String>,
    avatar: Option<String>,
    parent_id: Option<String>,
    looks: Option<serde_json::Map<String, serde_json::Value>>,
) -> AppResult<serde_json::Value> {
    let body = with_looks(new_client_body(&name, color, avatar, parent_id)?, looks.as_ref())?;
    state.api()?.create_client(&body).await
}

/// Renames, recolours, sets the avatar of or pins a client folder, switches its automatic call notes, or (since v1.5)
/// moves the project into another one (`parent_id`, `null` = the top level).
#[tauri::command]
pub async fn client_update(app: AppHandle, id: String, patch: serde_json::Map<String, serde_json::Value>) -> AppResult<serde_json::Value> {
    let patch = checked_looks(allowed_patch(&patch, &CLIENT_PATCH_KEYS))?;
    if patch.is_empty() {
        return Err(AppError::msg("Nothing to change."));
    }
    let client = app.state::<AppState>().api()?.update_client(&id, &serde_json::Value::Object(patch)).await?;
    let _ = refresh_library_inner(&app).await;
    Ok(client)
}

// ---- Projects, smart folders, filing rules, sharing and links (v1.5) ---------------------------------------------

/// What a feature that the server does not have yet says when it is used anyway.
fn needs_newer_server(what: &str) -> AppError {
    AppError::msg(format!("{what} needs a newer EchoLedger server. Ask the person who runs it to update."))
}

/// An answer from a route a server older than the feature does not have: `None` then, and the UI hides the feature.
pub fn when_available(answer: AppResult<serde_json::Value>) -> AppResult<Option<serde_json::Value>> {
    match answer {
        Ok(value) => Ok(Some(value)),
        Err(e) if e.is_missing_route() => Ok(None),
        Err(e) => Err(e),
    }
}

/// An IANA time zone name as the webview reports it (`Asia/Karachi`, `UTC`, `Etc/GMT+5`).
pub fn is_time_zone(zone: &str) -> bool {
    (1..=64).contains(&zone.len()) && zone.chars().all(|c| c.is_ascii_alphanumeric() || matches!(c, '/' | '_' | '-' | '+'))
}

// ---- Lists (contract 2.0.0-m) -------------------------------------------------------------------------------------

/// The longest list name (a list is a label).
pub const MAX_LIST_NAME: usize = 40;

/// A list name as the server stores it: trimmed, single spaces, 1 to 40 characters.
pub fn list_name(name: &str) -> AppResult<String> {
    let clean = name.split_whitespace().collect::<Vec<_>>().join(" ");
    if clean.is_empty() {
        return Err(AppError::msg("Type a name for the list."));
    }
    if clean.chars().count() > MAX_LIST_NAME {
        return Err(AppError::msg(format!("A list name is at most {MAX_LIST_NAME} characters.")));
    }
    Ok(clean)
}

/// "#rrggbb", or an error.
pub fn list_colour(color: &str) -> AppResult<String> {
    let ok = color.len() == 7 && color.starts_with('#') && color[1..].chars().all(|c| c.is_ascii_hexdigit());
    if ok { Ok(color.to_ascii_lowercase()) } else { Err(AppError::msg("Choose one of the list colours.")) }
}

/// A label's icon (contract 2.0.0-ce): a name from the shared icon list (lower case letters, digits and dashes). The
/// server checks it is in the list; this only keeps anything else from being sent.
pub fn list_icon(icon: &str) -> AppResult<String> {
    let ok = !icon.is_empty() && icon.len() <= 64 && icon.chars().all(|c| c.is_ascii_lowercase() || c.is_ascii_digit() || c == '-');
    if ok { Ok(icon.to_string()) } else { Err(AppError::msg("Choose an icon from the list.")) }
}

/// The person's lists in their order; `None` on a server without lists yet (the Library shows its fixed chips only).
#[tauri::command]
pub async fn lists_get(app: AppHandle) -> AppResult<Option<Vec<crate::net::models::ListDto>>> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    match state.api()?.lists().await {
        Ok(answer) => Ok(Some(answer.data)),
        Err(e) if e.is_missing_route() => Ok(None),
        Err(e) => Err(e),
    }
}

/// "+" in the Library's list row: a new, empty list at the end; without a colour the server picks the least used.
#[tauri::command]
pub async fn list_create(app: AppHandle, name: String, color: Option<String>, icon: Option<String>) -> AppResult<crate::net::models::ListDto> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    let name = list_name(&name)?;
    let color = color.as_deref().map(list_colour).transpose()?;
    let icon = icon.as_deref().map(list_icon).transpose()?;
    match state.api()?.create_list(&name, color.as_deref(), icon.as_deref()).await {
        Err(e) if e.is_missing_route() => Err(needs_newer_server("Lists")),
        other => Ok(other?.data),
    }
}

/// Rename… and Change colour… on a list chip, and the label editor (labels_v2). A rename or a recolour changes every
/// recording in the list: the Library syncs once afterwards (the page asks for it), not here as well. `icon` sets the
/// label's icon; an empty one takes it off (its dot then).
#[tauri::command]
pub async fn list_update(app: AppHandle, key: String, name: Option<String>, color: Option<String>, icon: Option<String>) -> AppResult<crate::net::models::ListDto> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    let patch = list_patch(name.as_deref(), color.as_deref(), icon.as_deref())?;
    if patch.is_empty() {
        return Err(AppError::msg("There is nothing to change."));
    }
    let answer = match state.api()?.update_list(&key, &serde_json::Value::Object(patch)).await {
        Err(e) if e.is_missing_route() => return Err(needs_newer_server("Lists")),
        other => other?,
    };
    Ok(answer.data)
}

/// What `PATCH /api/lists/{key}` is sent: only what changes; an empty icon is `null` (the dot).
pub fn list_patch(name: Option<&str>, color: Option<&str>, icon: Option<&str>) -> AppResult<serde_json::Map<String, serde_json::Value>> {
    let mut patch = serde_json::Map::new();
    if let Some(name) = name {
        patch.insert("name".into(), list_name(name)?.into());
    }
    if let Some(color) = color {
        patch.insert("color".into(), list_colour(color)?.into());
    }
    match icon {
        Some("") => {
            patch.insert("icon".into(), serde_json::Value::Null);
        }
        Some(icon) => {
            patch.insert("icon".into(), list_icon(icon)?.into());
        }
        None => {}
    }
    Ok(patch)
}

/// Delete list…: the label comes off its recordings (they stay); says how many changed and, from a 2.0.0-ce server,
/// until when Undo can bring it back. The page syncs the Library once afterwards.
#[tauri::command]
pub async fn list_delete(app: AppHandle, key: String) -> AppResult<crate::net::models::ListDeleted> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    match state.api()?.delete_list(&key).await {
        Err(e) if e.is_missing_route() => Err(needs_newer_server("Lists")),
        other => other,
    }
}

/// Undo after a delete (labels_v2, contract 2.0.0-ce): within the minute, the label comes back with its name, colour,
/// icon and place, and goes back on the recordings that lost it. The page syncs the Library once afterwards.
#[tauri::command]
pub async fn list_restore(app: AppHandle, key: String) -> AppResult<crate::net::models::ListRestored> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    match state.api()?.restore_list(&key).await {
        Err(e) if e.is_missing_route() => Err(needs_newer_server("Undoing a delete")),
        other => other,
    }
}

/// "Add suggested labels" and "Restore default labels" (labels_v2, contract 2.0.0-ce): the server adds the defaults
/// the person lacks and answers the whole row.
#[tauri::command]
pub async fn lists_defaults(app: AppHandle) -> AppResult<crate::net::models::ListDefaults> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    match state.api()?.add_default_lists().await {
        Err(e) if e.is_missing_route() => Err(needs_newer_server("Suggested labels")),
        other => other,
    }
}

/// The person opened a recording here (`POST /api/sessions/{id}/opened`, since v1.3): it is no longer unread, on
/// every device. The saved Library says so at once, as the server doesn't send the recording again for it. A server
/// before v1.3 has no unread recordings: nothing to do.
#[tauri::command]
pub async fn session_opened(app: AppHandle, id: String) -> AppResult<()> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    match state.api()?.session_opened(&id).await {
        Err(e) if e.is_missing_route() => return Ok(()),
        other => other?,
    }
    let mut cache = state.library.lock().await;
    if cache.mark_opened(&id) {
        cache.save(&paths::library(&state.data_dir))?;
    }
    Ok(())
}

/// Mark as unread (`DELETE /api/sessions/{id}/opened`, contract 2.0.0-t): the person's own open taken back, on every
/// device. The saved Library says so at once, as the server doesn't send the recording again for it. A server before
/// 2.0.0-t has the route for opening only (405): it says it needs a newer server.
#[tauri::command]
pub async fn session_unopen(app: AppHandle, id: String) -> AppResult<()> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    match state.api()?.session_unopen(&id).await {
        Err(AppError::Server { status: 405, .. }) => return Err(needs_newer_server("Mark as unread")),
        other => other?,
    }
    let mut cache = state.library.lock().await;
    if cache.mark_unopened(&id) {
        cache.save(&paths::library(&state.data_dir))?;
    }
    Ok(())
}

/// Mark as read for many (`POST /api/sessions/opened`, contract 2.0.0-y): one request per 200 ids. The saved Library
/// follows the server's `done` only. `null` only for an older server's own answer to the first request (`405`, `404`,
/// `403` for `DELETE`, or a success without `done`): the page then marks them one by one, 200 at most. Any other
/// failure (a 5xx, 408, 429, the network) is an error, never `null`.
#[tauri::command]
pub async fn sessions_opened(app: AppHandle, ids: Vec<String>) -> AppResult<Option<OpenedMany>> {
    opened_many(&app, ids, true).await
}

/// Mark as unread for many (`DELETE /api/sessions/opened`, contract 2.0.0-y), as [`sessions_opened`].
#[tauri::command]
pub async fn sessions_unopened(app: AppHandle, ids: Vec<String>) -> AppResult<Option<OpenedMany>> {
    opened_many(&app, ids, false).await
}

async fn opened_many(app: &AppHandle, ids: Vec<String>, opened: bool) -> AppResult<Option<OpenedMany>> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    let api = state.api()?;
    let answer = if opened { api.sessions_opened(&ids).await? } else { api.sessions_unopened(&ids).await? };
    let Some(answer) = answer else { return Ok(None) };
    let mut cache = state.library.lock().await;
    // The server took them: a saved copy that can't be written now is caught up by the next sync, never sent again.
    if cache.mark_opened_many(&answer, opened)
        && let Err(e) = cache.save(&paths::library(&state.data_dir))
    {
        eprintln!("[echoledger] saving the Library after Mark as read or unread: {e}");
    }
    Ok(Some(answer))
}

/// Call rules (contract 2.0.0-w): the account's answer kept for this sign-in, read now when none is kept yet; `null`
/// while the person's `call_rules` flag is off (this computer's own settings apply).
#[tauri::command]
pub async fn call_rules_get(app: AppHandle) -> AppResult<Option<crate::net::models::CallRules>> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    if !crate::call_rules::flag_on(&state) {
        return Ok(None);
    }
    if let Some(kept) = crate::call_rules::kept(&state) {
        return Ok(Some(kept));
    }
    crate::call_rules::sync(&app).await;
    Ok(crate::call_rules::kept(&state))
}

/// The account's After each call, When to ask and Short calls (`PUT /api/call-rules/settings`); the answer is kept.
#[tauri::command]
pub async fn call_rules_settings_set(app: AppHandle, settings: serde_json::Value) -> AppResult<crate::net::models::CallRules> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    let answer = state.api()?.put_call_rule_settings(&settings).await;
    let rules = call_rule_answer(&app, answer).await?;
    crate::call_rules::keep(&app, &rules)?;
    Ok(rules)
}

/// One rule for a contact or a Source (`POST /api/call-rules`, `201` new or `200` replaced): the kept answer with it.
#[tauri::command]
pub async fn call_rule_save(app: AppHandle, rule: serde_json::Value) -> AppResult<crate::net::models::CallRules> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    let api = state.api()?;
    call_rule_save_with(&app, &api, rule).await
}

/// [`call_rule_save`] with the client given: the after-call offer's Yes sends it with the client of the sign-in the offer
/// was made for, read together with its id (call_prefs::signed_in).
pub(crate) async fn call_rule_save_with(app: &AppHandle, api: &ApiClient, rule: serde_json::Value) -> AppResult<crate::net::models::CallRules> {
    ensure_unlocked(&app.state::<AppState>())?;
    let answer = api.create_call_rule(&rule).await;
    let saved = call_rule_answer(app, answer).await?;
    with_kept_rules(app, |rules| crate::call_rules::with_rule(rules, saved)).await
}

/// A rule's choice or name (`PATCH /api/call-rules/{id}`). One another device removed: the rules are read again and
/// it says so.
#[tauri::command]
pub async fn call_rule_update(app: AppHandle, id: String, patch: serde_json::Value) -> AppResult<crate::net::models::CallRules> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    use crate::call_rules::RuleChanged;
    match call_rule_answer(&app, crate::call_rules::update_rule(&state.api()?, &id, &patch).await).await? {
        RuleChanged::Gone(reread) => {
            crate::call_rules::apply_reread(&app, reread);
            Err(AppError::msg(crate::call_rules::RULE_GONE_TEXT))
        }
        RuleChanged::Saved(saved) => with_kept_rules(&app, |rules| crate::call_rules::with_rule(rules, saved)).await,
        RuleChanged::Removed { .. } => Err(AppError::msg(crate::call_rules::RULE_GONE_TEXT)),
    }
}

/// The core's own words in the window's language (D-252, `words`): the window sends them whenever its language changes
/// (none in English). Kept for the next start; the tray's menu is drawn again, the Dock's is made from them when it
/// opens, and Windows' Jump List is set again.
#[tauri::command]
pub fn core_words_set(app: AppHandle, language: String, lines: std::collections::HashMap<String, String>) -> AppResult<()> {
    let words = crate::words::accept(&language, lines);
    if !crate::words::set(words.clone()) {
        return Ok(());
    }
    if let Err(e) = crate::words::save(&app.state::<AppState>().data_dir, &words) {
        eprintln!("[echoledger] keeping the core's words: {e}");
    }
    crate::tray::words_changed(&app);
    crate::actions::emit_status(&app);
    crate::taskbar::jump_list_again(&app);
    Ok(())
}

/// The offer of a rule on a confirmation (contract 2.0.0-x): Yes makes it, No turns it down for every device.
#[tauri::command]
pub async fn call_rule_offer(app: AppHandle, id: String, yes: bool) -> AppResult<()> {
    crate::actions::call_rule_offer(&app, &id, yes).await
}

/// "Show these offers again" (contract 2.0.0-x, `DELETE /api/call-rules/declined`): every offer turned down, on any
/// device, can be made again, here too; the account's answer read again.
#[tauri::command]
pub async fn call_offers_reset(app: AppHandle) -> AppResult<crate::net::models::CallRules> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    let answer = state.api()?.clear_declined().await;
    call_rule_answer(&app, answer).await?;
    let guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
    if let Some(sign_in) = state.sign_in_id() {
        let mut offers = crate::call_prefs::Offers::load(&state.data_dir, &sign_in);
        offers.offered.clear();
        if let Err(e) = offers.save(&state.data_dir) {
            eprintln!("[echoledger] forgetting the offers made here: {e}");
        }
        let mut waiting = crate::call_prefs::Outbox::load(&state.data_dir, &sign_in);
        if !waiting.declined.is_empty() {
            waiting.declined.clear();
            let _ = waiting.save(&state.data_dir);
        }
    }
    drop(guard);
    // The reset is done. The account's answer read again has it; not read now, the kept answer without its turned-down
    // offers stands for it, and the next sync reads it again (the DELETE moved its version).
    let fresh = match state.api()?.call_rules().await {
        Ok(fresh) => fresh,
        Err(e) => match crate::call_rules::kept(&state) {
            Some(kept) => crate::net::models::CallRules { declined: Vec::new(), ..kept },
            None => return Err(crate::call_rules::change_error(e)),
        },
    };
    crate::call_rules::keep(&app, &fresh)?;
    Ok(fresh)
}

/// Removes a rule (`DELETE /api/call-rules/{id}`); one already gone counts as removed.
#[tauri::command]
pub async fn call_rule_delete(app: AppHandle, id: String) -> AppResult<crate::net::models::CallRules> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    if let crate::call_rules::RuleChanged::Removed { reread: Some(reread) } = call_rule_answer(&app, crate::call_rules::delete_rule(&state.api()?, &id).await).await? {
        crate::call_rules::apply_reread(&app, reread);
    }
    with_kept_rules(&app, |rules| crate::call_rules::without_rule(rules, &id)).await
}

/// A change's answer: in the app's words when it failed; a `404 not_found` (the flag turned off) forgets the kept rules
/// and reads the config again, so this computer's own settings apply.
async fn call_rule_answer<T>(app: &AppHandle, answer: AppResult<T>) -> AppResult<T> {
    match answer {
        Err(e) if crate::call_rules::flag_is_off(&e) => {
            crate::call_rules::forget(app);
            crate::actions::refresh_config_now(app).await;
            Err(crate::call_rules::change_error(e))
        }
        other => other.map_err(crate::call_rules::change_error),
    }
}

/// The kept rules changed by `change`, kept and returned (read first when none is kept yet). With none to change, the
/// flag off says so; otherwise the answer is read afresh (it has the change), never one rule alone.
async fn with_kept_rules(app: &AppHandle, change: impl FnOnce(crate::net::models::CallRules) -> crate::net::models::CallRules) -> AppResult<crate::net::models::CallRules> {
    let state = app.state::<AppState>();
    if crate::call_rules::kept(&state).is_none() {
        crate::call_rules::sync(app).await;
    }
    let Some(kept) = crate::call_rules::kept(&state) else {
        if !crate::call_rules::flag_on(&state) {
            return Err(AppError::msg(crate::call_rules::FLAG_OFF_TEXT));
        }
        // The change is on the server: a fresh read has it, with everything else.
        let fresh = state.api()?.call_rules().await.map_err(crate::call_rules::change_error)?;
        crate::call_rules::keep(app, &fresh)?;
        return Ok(fresh);
    };
    let rules = change(kept);
    crate::call_rules::keep(app, &rules)?;
    Ok(rules)
}

/// My views (contract 2.0.0-p "Saved views"): the person's saved filter sets, the same on every device. The page keeps
/// a copy and works offline (v2/library/myViews.ts); these send its changes and read the server's list. The server
/// checks every field; the core passes the JSON through. `None` from `views_get` on a server without saved views yet.
#[tauri::command]
pub async fn views_get(app: AppHandle) -> AppResult<Option<serde_json::Value>> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    match state.api()?.views().await {
        Ok(answer) => Ok(Some(answer)),
        Err(e) if e.is_missing_route() => Ok(None),
        Err(e) => Err(e),
    }
}

/// What these routes say about a view change itself, for good: the change can never go as it is. Any other answer
/// (another 4xx such as 403 `account_suspended`, a 4xx without a code from a captive portal or a proxy, 429, 426, 5xx,
/// offline) is not about the view, so it stays an error and the change waits to be sent again.
const VIEW_REFUSALS: [&str; 3] = ["validation_failed", "views_limit", "view_not_found"];

/// A view change the server refused for good comes back as data, `{"refused": {"status", "code", "message"}}` (the
/// message in the app's words), so the page's sync drops or restores that one view and goes on with the next.
pub(crate) fn view_answer(result: AppResult<serde_json::Value>) -> AppResult<serde_json::Value> {
    match result {
        Err(e) if e.is_missing_route() => Err(needs_newer_server("Saved views")),
        Err(e @ AppError::Server { .. }) if e.code().is_some_and(|c| VIEW_REFUSALS.contains(&c)) => {
            Ok(serde_json::json!({ "refused": { "status": e.status(), "code": e.code(), "message": e.to_string() } }))
        }
        other => other,
    }
}

/// Save as view: `{name, filters, search, sort, group, density, client_ref}`; the same `client_ref` again answers the
/// view it made, so a view saved offline and sent twice is made once.
#[tauri::command]
pub async fn view_create(app: AppHandle, view: serde_json::Value) -> AppResult<serde_json::Value> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    view_answer(state.api()?.create_view(&view).await)
}

/// Rename… or Save changes on a view: any of its fields.
#[tauri::command]
pub async fn view_update(app: AppHandle, id: String, patch: serde_json::Value) -> AppResult<serde_json::Value> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    view_answer(state.api()?.update_view(&id, &patch).await)
}

/// Delete view…
#[tauri::command]
pub async fn view_delete(app: AppHandle, id: String) -> AppResult<serde_json::Value> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    view_answer(state.api()?.delete_view(&id).await)
}

/// A view dragged, or Move up / Move down: every view's id once, in the new order.
#[tauri::command]
pub async fn views_order(app: AppHandle, ids: Vec<String>) -> AppResult<serde_json::Value> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    view_answer(state.api()?.order_views(&ids).await)
}

/// The saved views' version the last library sync carried (None before a sync did, or from an older server): the page
/// reads `GET /api/views` again when it differs from its own.
#[tauri::command]
pub async fn library_views_version(app: AppHandle) -> AppResult<Option<u64>> {
    let state = app.state::<AppState>();
    let cache = state.library.lock().await;
    Ok(cache.views_version)
}

/// Move left / Move right on a list chip: every list's key once, in the new order.
#[tauri::command]
pub async fn lists_order(app: AppHandle, keys: Vec<String>) -> AppResult<Vec<crate::net::models::ListDto>> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    match state.api()?.order_lists(&keys).await {
        Err(e) if e.is_missing_route() => Err(needs_newer_server("Lists")),
        other => Ok(other?.data),
    }
}

/// Deletes a project. Nothing in it is lost: its recordings go to the Inbox and its subfolders up a level (its files,
/// brief, notes, memory and rules go with it). Returns `{"moved_sessions", "moved_projects"}`.
#[tauri::command]
pub async fn client_delete(app: AppHandle, id: String) -> AppResult<serde_json::Value> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    let answer = match state.api()?.delete_client(&id).await {
        Err(e) if e.is_missing_route() => return Err(needs_newer_server("Deleting a project")),
        other => other?,
    };
    // New recordings stop going to a project that is gone.
    if state.settings().client_id.as_deref() == Some(id.as_str()) {
        let settings = state.update_settings(|s| s.client_id = None)?;
        let _ = app.emit("settings:changed", settings);
    }
    let _ = refresh_library_inner(&app).await;
    Ok(answer)
}

/// The smart views' counts and the labels and, since v1.5, the smart folders' counts (`folders`).
#[tauri::command]
pub async fn library_views(state: State<'_, AppState>, tz: Option<String>) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    let tz = tz.filter(|zone| is_time_zone(zone));
    state.api()?.library_views(tz.as_deref()).await
}

/// Every recording of one smart folder (Inbox, WhatsApp, Imported, …), read page by page from the server.
#[tauri::command]
pub async fn library_folder(state: State<'_, AppState>, folder: String) -> AppResult<Vec<crate::net::models::LibraryItem>> {
    ensure_unlocked(&state)?;
    let folder = crate::projects::check_folder(&folder)?;
    let api = state.api()?;
    let mut items = Vec::new();
    let mut cursor: Option<String> = None;
    let mut seen = std::collections::HashSet::new();
    for _ in 0..crate::projects::MAX_FOLDER_PAGES {
        let page = api.library_folder(folder, cursor.as_deref()).await?;
        items.extend(page.data.into_iter().filter(|item| !item.deleted));
        match page.next_cursor {
            Some(next) if seen.insert(next.clone()) => cursor = Some(next),
            _ => break,
        }
    }
    Ok(items)
}

/// A project's filing rules, or `None` on a server without them (the project page then hides its rules).
#[tauri::command]
pub async fn client_rules(state: State<'_, AppState>, id: String) -> AppResult<Option<serde_json::Value>> {
    ensure_unlocked(&state)?;
    when_available(state.api()?.client_rules(&id).await)
}

/// Adds a filing rule (title contains, app, or a contact's number or email). When another project already has it,
/// the refusal says which one.
#[tauri::command]
pub async fn client_rule_add(state: State<'_, AppState>, id: String, kind: String, value: String) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    let value = crate::projects::check_rule(&kind, &value)?;
    let api = state.api()?;
    match api.add_client_rule(&id, &kind, &value).await {
        Err(AppError::Server { code: Some(code), message, .. }) if code == "rule_exists" => {
            Err(AppError::msg(crate::projects::rule_exists_text(&api, &id, &kind, &value, &message).await))
        }
        other => other,
    }
}

/// Removes a filing rule; one that is already gone (removed on another device) counts as removed.
#[tauri::command]
pub async fn client_rule_delete(state: State<'_, AppState>, id: String, rule: String) -> AppResult<()> {
    ensure_unlocked(&state)?;
    match state.api()?.delete_client_rule(&id, &rule).await {
        Err(e) if e.code() == Some("rule_not_found") => Ok(()),
        other => other,
    }
}

/// A share link for a recording (`kind` session) or a project (`kind` project): who may open it, downloads, expiry.
/// The answer carries the link's URL, shown once.
#[tauri::command]
pub async fn share_link_create(state: State<'_, AppState>, kind: String, id: String, options: crate::sharing::ShareOptions) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    let target = crate::sharing::target_path(&kind)?;
    let body = options.body(chrono::Utc::now())?;
    let api = state.api()?;
    let link = match api.create_link_share(target, &id, &body).await {
        Err(e) if e.is_missing_route() => return Err(needs_newer_server("Sharing a project")),
        other => other?,
    };
    // Never hand out a link more open than the one asked for: revoke it at once.
    if !crate::sharing::link_as_asked(&options, &link) {
        if let Some(made) = link["id"].as_str() {
            let _ = api.revoke_share(made).await;
        }
        return Err(AppError::msg(crate::sharing::LINK_NOT_AS_ASKED));
    }
    Ok(link)
}

/// The share links of a recording or a project, newest first, or `None` on a server older than v1.5 (the share
/// dialog then offers the v1.1 link with `share_list`).
#[tauri::command]
pub async fn shares_of(state: State<'_, AppState>, session_id: Option<String>, client_id: Option<String>) -> AppResult<Option<serde_json::Value>> {
    ensure_unlocked(&state)?;
    when_available(state.api()?.shares(session_id.as_deref(), client_id.as_deref()).await)
}

/// Who can open one of the person's projects (the people, each with every way they have, and the open links), the
/// projects it sits in counted as on the web; `None` on a server before 2.0.0-bp (Members then reads `shares_of` and
/// `sent_of`).
#[tauri::command]
pub async fn project_members(state: State<'_, AppState>, client_id: String) -> AppResult<Option<serde_json::Value>> {
    ensure_unlocked(&state)?;
    when_available(state.api()?.project_members(&client_id).await)
}

/// What this person sent of a recording or a project; `None` on a server older than this list.
#[tauri::command]
pub async fn sent_of(state: State<'_, AppState>, session_id: Option<String>, client_id: Option<String>) -> AppResult<Option<serde_json::Value>> {
    ensure_unlocked(&state)?;
    when_available(state.api()?.sent(session_id.as_deref(), client_id.as_deref()).await)
}

/// Stops sharing what was sent; a copy the person saved stays theirs.
#[tauri::command]
pub async fn stop_sharing(state: State<'_, AppState>, id: String) -> AppResult<()> {
    ensure_unlocked(&state)?;
    state.api()?.stop_sharing(&id).await
}

/// Sends a recording or a project to teammates with an account on this server, with a note; returns how many
/// people it went to. An address without an account is named, and then nothing is sent.
#[tauri::command]
pub async fn send_to_teammate(state: State<'_, AppState>, kind: String, id: String, to: Vec<String>, note: Option<String>) -> AppResult<u64> {
    ensure_unlocked(&state)?;
    let target = crate::sharing::target_path(&kind)?;
    let body = crate::sharing::send_body(&to, note.as_deref())?;
    let emails: Vec<String> = body["to"].as_array().map(|list| list.iter().filter_map(|e| e.as_str().map(str::to_string)).collect()).unwrap_or_default();
    match state.api()?.send_to(target, &id, &body).await {
        Ok(answer) => Ok(answer.get("sent").and_then(serde_json::Value::as_u64).unwrap_or(emails.len() as u64)),
        Err(AppError::Server { code: Some(code), message, .. }) if code == "recipient_not_found" => Err(AppError::msg(crate::sharing::recipient_text(&emails, &message))),
        Err(e) if e.is_missing_route() => Err(needs_newer_server("Sending to a teammate")),
        Err(e) => Err(e),
    }
}

/// What teammates sent: recordings and projects, or `None` on a server without it (Shared with me is then hidden).
#[tauri::command]
pub async fn shared_with_me(state: State<'_, AppState>) -> AppResult<Option<serde_json::Value>> {
    ensure_unlocked(&state)?;
    when_available(state.api()?.shared_with_me().await)
}

/// "Save to my library": a copy of what was sent, in this workspace and independent of the original.
#[tauri::command]
pub async fn shared_save(app: AppHandle, id: String) -> AppResult<serde_json::Value> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    let answer = state.api()?.save_shared(&id).await?;
    let _ = refresh_library_inner(&app).await;
    Ok(answer)
}

/// Takes something off Shared with me (the sender keeps theirs).
#[tauri::command]
pub async fn shared_remove(state: State<'_, AppState>, id: String) -> AppResult<()> {
    ensure_unlocked(&state)?;
    state.api()?.remove_shared(&id).await
}

/// A request link: a page where anyone can send voice notes and files into a project or the Inbox. The answer
/// carries its URL, shown once.
#[tauri::command]
pub async fn request_link_create(state: State<'_, AppState>, options: crate::sharing::RequestLinkOptions) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    let body = options.body(chrono::Utc::now())?;
    match state.api()?.create_request_link(&body).await {
        Err(e) if e.is_missing_route() => Err(needs_newer_server("Requesting files")),
        other => other,
    }
}

/// The request links with what each one received, or `None` on a server without them (Request files is hidden).
#[tauri::command]
pub async fn request_links(state: State<'_, AppState>) -> AppResult<Option<serde_json::Value>> {
    ensure_unlocked(&state)?;
    when_available(state.api()?.request_links().await)
}

/// What the app says when a request link to change is not the person's any more (deleted on another device).
pub const REQUEST_LINK_GONE: &str = "That request link is gone. It may have been deleted on another device.";

/// Changes what a request link's message page asks of the sender (`request_messages`, 2.0.0-cc): only the
/// settings given, each checked first. The answer is the link as the server now has it.
#[tauri::command]
pub async fn request_link_update(state: State<'_, AppState>, id: String, settings: crate::sharing::RequestLinkSettings) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    let id = crate::sharing::request_link_id(&id)?;
    let body = settings.change_body()?;
    // The route shares its path with revoke, so a server without it answers 405; 404 is a link that is not yours.
    match state.api()?.update_request_link(id, &body).await {
        Err(e) if e.status() == Some(405) => Err(needs_newer_server("Changing a request link")),
        Err(e) if e.status() == Some(404) => Err(AppError::msg(REQUEST_LINK_GONE)),
        other => other,
    }
}

#[tauri::command]
pub async fn request_link_revoke(state: State<'_, AppState>, id: String) -> AppResult<()> {
    ensure_unlocked(&state)?;
    state.api()?.revoke_request_link(&id).await
}

/// A page of request-link submissions (`request_messages`, 2.0.0-cc): a project's (`client_id`), the Library's
/// Submissions (`"none"`) or all; `None` when the server has none for this person (a server before them, or the flag
/// off: every owner call answers `404 not_found`), and the window shows nothing.
#[tauri::command]
pub async fn request_submissions(state: State<'_, AppState>, client_id: Option<String>, request_link_id: Option<String>, cursor: Option<String>) -> AppResult<Option<serde_json::Value>> {
    ensure_unlocked(&state)?;
    let query = crate::sharing::submissions_query(client_id.as_deref(), request_link_id.as_deref(), cursor.as_deref())?;
    when_available(state.api()?.request_submissions(&query).await)
}

/// One submission by itself, its message always whole: the list cuts a very long one (`message_cut`, 2.0.0-cn), and
/// the window reads it here when it is opened or copied.
#[tauri::command]
pub async fn request_submission(state: State<'_, AppState>, id: String) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    state.api()?.request_submission(crate::sharing::submission_id(&id)?).await
}

/// Moves a submission, or only the parts named, into a project (none: back to the submission; a recording to the
/// Inbox). The answer is the submission as it now is.
#[tauri::command]
pub async fn request_submission_move(state: State<'_, AppState>, id: String, client_id: Option<String>, part_ids: Vec<String>) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    let body = crate::sharing::submission_move_body(client_id.as_deref(), &part_ids)?;
    state.api()?.move_request_submission(crate::sharing::submission_id(&id)?, &body).await
}

/// Takes one part of a submission out to Trash (7 days; a recording as any recording).
#[tauri::command]
pub async fn request_submission_part_remove(state: State<'_, AppState>, id: String, part: String) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    state.api()?.remove_submission_part(crate::sharing::submission_id(&id)?, crate::sharing::submission_id(&part)?).await
}

#[tauri::command]
pub async fn request_submission_part_restore(state: State<'_, AppState>, id: String, part: String) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    state.api()?.restore_submission_part(crate::sharing::submission_id(&id)?, crate::sharing::submission_id(&part)?).await
}

#[tauri::command]
pub async fn request_submission_delete(state: State<'_, AppState>, id: String) -> AppResult<()> {
    ensure_unlocked(&state)?;
    state.api()?.delete_request_submission(crate::sharing::submission_id(&id)?).await
}

/// Opens a link of a request message in the browser or the mail app: only http, https and mailto, checked here
/// ([`crate::sharing::message_link`]) whatever the window asked.
#[tauri::command]
pub fn message_link_open(app: AppHandle, url: String) -> AppResult<()> {
    use tauri_plugin_opener::OpenerExt;
    let link = crate::sharing::message_link(&url)?;
    app.opener().open_url(link.as_str(), None::<&str>).map_err(|e| AppError::msg(e.to_string()))
}

/// Download all: the submission's ZIP saved where the person chooses (the save dialog, named from the server's own
/// copy of the submission, never from the window's words), streamed beside it and renamed once complete. `None` when
/// they cancel: only the submission itself is read before they choose, the ZIP after.
#[tauri::command]
pub async fn request_submission_zip(app: AppHandle, id: String) -> AppResult<Option<String>> {
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    let id = crate::sharing::submission_id(&id)?;
    let api = state.api()?;
    let submission = api.request_submission(id).await?;
    let name = crate::sharing::submission_zip_name(submission.get("data").unwrap_or(&submission));
    let Some(path) = crate::files::ask_save_path(&app, &name, crate::files::format_label("zip")).await else { return Ok(None) };
    api.save_request_submission_zip(id, &path).await?;
    Ok(Some(path.to_string_lossy().into_owned()))
}

/// What a share, project or request link is in this workspace (`GET /api/links/resolve`), or `None` when the app
/// cannot open it in place: a link of another server (never sent there), someone else's, revoked or expired, or a
/// server without the route. The window then opens the page in the browser.
#[tauri::command]
pub async fn links_resolve(state: State<'_, AppState>, url: String) -> AppResult<Option<serde_json::Value>> {
    ensure_unlocked(&state)?;
    let link = crate::deep_link::app_link(&url).ok_or_else(|| AppError::msg("That is not an EchoLedger link."))?;
    let server = state.settings().server_url.ok_or(AppError::NotPaired)?;
    if !crate::deep_link::same_server(&link, &server) {
        return Ok(None);
    }
    match state.api()?.resolve_link(&link).await {
        Ok(answer) => Ok(Some(answer)),
        Err(e) if e.status() == Some(404) => Ok(None),
        Err(e) => Err(e),
    }
}

/// Opens a share, project or request page in the browser (a link the app cannot open in place).
#[tauri::command]
pub fn link_open(app: AppHandle, url: String) -> AppResult<()> {
    use tauri_plugin_opener::OpenerExt;
    let link = crate::deep_link::app_link(&url).ok_or_else(|| AppError::msg("That is not an EchoLedger link."))?;
    app.opener().open_url(link, None::<&str>).map_err(|e| AppError::msg(e.to_string()))
}

// ---- Screen moments and the meeting pack (v1.5) ------------------------------------------------------------------

/// What Settings → Screen moments says about this computer and the server.
#[tauri::command]
pub fn screens_status(state: State<'_, AppState>) -> crate::screens::ScreensStatus {
    state.screens.status()
}

/// The pill's Screens chip: pauses or resumes screens for the running recording (the recording goes on).
#[tauri::command]
pub fn screens_pause(app: AppHandle, paused: bool) -> RecordingState {
    app.state::<AppState>().screens.set_paused(paused);
    let now = recording_state_now(&app);
    let _ = app.emit("recording:state", &now);
    now
}

/// "Capture screen now" in the pill: the running recording keeps the screen at its next sample (about a second), whatever it
/// shows; `recording:state` then carries the new count. A press while screens are paused or held keeps nothing.
#[tauri::command]
pub fn screens_capture_now(app: AppHandle) -> AppResult<RecordingState> {
    // A press that can't keep a screen says why (the pill shows it), never nothing at all.
    let asked = crate::actions::capture_screen_now(&app);
    let now = recording_state_now(&app);
    let _ = app.emit("recording:state", &now);
    asked.map(|()| now)
}

/// The pill's "Capture slides automatically": on or off for the running meeting's app, remembered for its next calls.
#[tauri::command]
pub fn screens_set_automatic(app: AppHandle, on: bool) -> AppResult<RecordingState> {
    let state = app.state::<AppState>();
    let Some(info) = state.capture.info() else { return Err(AppError::msg("No recording is running.")) };
    let settings = state.update_settings(|s| s.screen_auto_off = crate::screens::with_automatic(&s.screen_auto_off, &info.source_app, on))?;
    let _ = app.emit("settings:changed", &settings);
    let now = recording_state_now(&app);
    let _ = app.emit("recording:state", &now);
    Ok(now)
}

/// macOS: asks for Screen Recording (the system asks once; after that only System Settings changes it, which opens
/// then). True when it is allowed now; always true on Windows.
#[tauri::command]
pub fn screens_permission(app: AppHandle) -> bool {
    use tauri_plugin_opener::OpenerExt;
    let state = app.state::<AppState>();
    let system = state.screens.system();
    let granted = system.permission() || system.request_permission();
    if !granted && let Some(url) = privacy_settings_url("screen", cfg!(target_os = "macos")) {
        let _ = app.opener().open_url(url, None::<&str>);
    }
    granted
}

/// A recording's screens in time order, or `None` on a server (or plan) without screen moments.
#[tauri::command]
pub async fn session_screens(state: State<'_, AppState>, id: String) -> AppResult<Option<serde_json::Value>> {
    ensure_unlocked(&state)?;
    let answer = state.api()?.session_screens(&id).await;
    state.screens.listed(answer)
}

/// A page of a project's screens (newest recording first, 60 a page), or `None` on a server (or plan) without them.
#[tauri::command]
pub async fn client_screens(state: State<'_, AppState>, id: String, include_subfolders: bool, cursor: Option<String>) -> AppResult<Option<serde_json::Value>> {
    ensure_unlocked(&state)?;
    let answer = state.api()?.client_screens(&id, include_subfolders, cursor.as_deref()).await;
    state.screens.listed(answer)
}

/// Deletes one screen of a recording (the others keep their numbers until the list is read again).
#[tauri::command]
pub async fn screen_delete(state: State<'_, AppState>, session_id: String, screen: String) -> AppResult<()> {
    ensure_unlocked(&state)?;
    state.api()?.delete_screen(&session_id, &screen).await
}

/// A screen's picture as a `data:` URL, fetched through the pinned client from its signed link (the page shows no
/// picture from anywhere else).
#[tauri::command]
pub async fn screen_image(state: State<'_, AppState>, url: String) -> AppResult<String> {
    use base64::Engine as _;
    ensure_unlocked(&state)?;
    let (bytes, mime) = state.api()?.screen_image(&url).await?;
    Ok(format!("data:{mime};base64,{}", base64::engine::general_purpose::STANDARD.encode(bytes)))
}

/// Export → Meeting pack: `pdf` opens the server's print page of the pack in the browser (Save as PDF there shapes
/// Urdu correctly), `zip` saves the pack where the person chooses (`None` when they cancel). The view on screen goes
/// with it; `include_audio` adds the recording to the ZIP.
#[tauri::command]
pub async fn meeting_pack(app: AppHandle, id: String, format: String, view: Option<String>, include_audio: bool) -> AppResult<Option<String>> {
    use tauri_plugin_opener::OpenerExt;
    let state = app.state::<AppState>();
    ensure_unlocked(&state)?;
    let wire = match format.as_str() {
        "pdf" => "html",
        "zip" => "zip",
        _ => return Err(AppError::msg("That export format is not available.")),
    };
    let view = view.filter(|v| EXPORT_VIEWS.contains(&v.as_str())).unwrap_or_else(|| "original".into());
    let (bytes, filename) = match state.api()?.meeting_pack(&id, wire, Some(&view), include_audio && wire == "zip").await {
        Err(e) if e.is_missing_route() => return Err(needs_newer_server("The meeting pack")),
        Err(e) if e.code() == Some("nothing_to_export") => return Err(AppError::msg("The meeting pack needs the finished transcript. Try again once it is ready.")),
        other => other?,
    };
    if wire == "html" {
        let path = export_target(&std::env::temp_dir(), &filename);
        std::fs::write(&path, bytes)?;
        app.opener().open_path(path.to_string_lossy(), None::<&str>).map_err(|e| AppError::msg(e.to_string()))?;
        return Ok(Some(path.to_string_lossy().into_owned()));
    }
    let Some(path) = crate::files::ask_save_path(&app, &filename, "Zip archive").await else { return Ok(None) };
    std::fs::write(&path, bytes)?;
    Ok(Some(path.to_string_lossy().into_owned()))
}
#[tauri::command]
pub async fn share_create(state: State<'_, AppState>, session_id: String, expires_in: u64, password: Option<String>, include_audio: bool) -> AppResult<serde_json::Value> {
    let password = password.filter(|p| !p.is_empty());
    state.api()?.create_share(&session_id, expires_in, password.as_deref(), include_audio).await
}

#[tauri::command]
pub async fn share_list(state: State<'_, AppState>, session_id: String) -> AppResult<serde_json::Value> {
    state.api()?.list_shares(&session_id).await
}

#[tauri::command]
pub async fn share_revoke(state: State<'_, AppState>, id: String) -> AppResult<()> {
    state.api()?.revoke_share(&id).await
}

/// "Add to vocabulary" after an edit: for the recording's client, else for every recording.
#[tauri::command]
pub async fn vocabulary_add(state: State<'_, AppState>, term: String, client_id: Option<String>) -> AppResult<serde_json::Value> {
    state.api()?.add_keyterm(&term, client_id.as_deref()).await
}

/// "Always write X as Y" after an edit (the transcript's `learn` offer): for the recording's client, else for every
/// recording.
#[tauri::command]
pub async fn vocabulary_replace_add(state: State<'_, AppState>, from: String, to: String, client_id: Option<String>) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    let (from, to) = (from.trim(), to.trim());
    if from.is_empty() || to.is_empty() {
        return Err(AppError::msg("Type the words to replace and what to write instead."));
    }
    let client_id = client_id.map(|c| c.trim().to_string()).filter(|c| !c.is_empty());
    state.api()?.add_replacement(from, to, client_id.as_deref()).await
}

/// Accepts (the words are replaced in that line) or dismisses a suggested fix; returns the transcript.
#[tauri::command]
pub async fn transcript_suggestion(state: State<'_, AppState>, id: String, suggestion: u64, accept: bool) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    state.api()?.decide_suggestion(&id, suggestion, accept).await
}

// ---- Client workspaces (v1.4) -----------------------------------------------------------------------------------

/// The kinds of a client's memory line.
pub const MEMORY_KINDS: [&str; 4] = ["scope", "decision", "question", "change"];
/// What a memory line edit may change; anything else from the UI is dropped.
pub const MEMORY_PATCH_KEYS: [&str; 2] = ["text", "pinned"];
/// The languages Ask answers and call notes are written in.
pub const NOTES_LANGUAGES: [&str; 2] = ["en", "roman_urdu"];
/// The longest memory line and pasted instructions the server keeps.
pub const MAX_MEMORY_CHARS: usize = 500;
pub const MAX_INSTRUCTIONS_CHARS: usize = 100_000;

/// A memory line's trimmed text, once its kind and text are known to be ones the server takes.
pub fn check_memory_line(kind: &str, text: &str) -> AppResult<String> {
    if !MEMORY_KINDS.contains(&kind) {
        return Err(AppError::msg("Choose scope, decision, question or change."));
    }
    let text = text.trim();
    if text.is_empty() {
        return Err(AppError::msg("Write the line first."));
    }
    if text.chars().count() > MAX_MEMORY_CHARS {
        return Err(AppError::msg(format!("Keep the line under {MAX_MEMORY_CHARS} characters.")));
    }
    Ok(text.to_string())
}

/// The language of an Ask answer or of call notes: `en` or `roman_urdu`. None stays none (the server writes English).
pub fn notes_language(language: Option<&str>) -> AppResult<Option<&'static str>> {
    match language {
        None => Ok(None),
        Some(language) => NOTES_LANGUAGES.iter().find(|l| **l == language).map(|l| Some(*l)).ok_or_else(|| AppError::msg("Choose English or Roman Urdu.")),
    }
}

/// An Ask question, trimmed to 3-500 characters, and its answer language (English unless Roman Urdu is chosen).
pub fn check_question(question: &str, language: Option<&str>) -> AppResult<(String, &'static str)> {
    let question = question.trim();
    if !(3..=500).contains(&question.chars().count()) {
        return Err(AppError::msg("Ask a question of 3 to 500 characters."));
    }
    Ok((question.to_string(), notes_language(language)?.unwrap_or("en")))
}

/// Pasted instructions, trimmed: not empty and at most 100 000 characters.
pub fn check_instructions(text: &str) -> AppResult<String> {
    let text = text.trim();
    if text.is_empty() {
        return Err(AppError::msg("Paste the instructions first."));
    }
    if text.chars().count() > MAX_INSTRUCTIONS_CHARS {
        return Err(AppError::msg("Instructions can be up to 100 000 characters. Add a longer text as a file."));
    }
    Ok(text.to_string())
}

/// The type a file goes to a client's workspace as, or why it cannot go: checked before anything is read or sent.
pub fn check_client_file(path: &std::path::Path, size: u64) -> AppResult<&'static str> {
    let name = path.file_name().map(|n| n.to_string_lossy().into_owned()).unwrap_or_else(|| "That file".into());
    let mime = crate::files::client_file_mime(path).ok_or_else(|| AppError::msg(format!("{name} cannot be added. Add a PDF, Word (.docx), Excel (.xlsx), text or Markdown file, or a photo.")))?;
    if size > crate::files::MAX_CLIENT_FILE_BYTES {
        return Err(AppError::msg(format!("{name} is larger than 20 MB.")));
    }
    if size == 0 {
        return Err(AppError::msg(format!("{name} is empty.")));
    }
    Ok(mime)
}

/// A recording's call notes, or `None` when the server has none for it yet (`404 notes_not_found`).
pub fn notes_or_none(answer: AppResult<serde_json::Value>) -> AppResult<Option<serde_json::Value>> {
    match answer {
        Ok(notes) => Ok(Some(notes)),
        Err(e) if e.code() == Some("notes_not_found") => Ok(None),
        Err(e) => Err(e),
    }
}

/// A client's workspace: brief, memory, the last call notes, files and the AI budget.
#[tauri::command]
pub async fn client_workspace(state: State<'_, AppState>, id: String) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    state.api()?.client_workspace(&id).await
}

/// Saves a person's edit of the brief; the server no longer rewrites it by itself.
#[tauri::command]
pub async fn client_brief_save(state: State<'_, AppState>, id: String, sections: serde_json::Map<String, serde_json::Value>) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    state.api()?.save_client_brief(&id, &serde_json::Value::Object(sections)).await
}

/// Writes the brief again from the client's files (or its call notes), replacing an edited one.
#[tauri::command]
pub async fn client_brief_refresh(state: State<'_, AppState>, id: String) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    state.api()?.refresh_client_brief(&id).await
}

/// A memory line written by the person; `happened_on` (YYYY-MM-DD) defaults to today on the server.
#[tauri::command]
pub async fn client_memory_add(state: State<'_, AppState>, id: String, kind: String, text: String, happened_on: Option<String>) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    let text = check_memory_line(&kind, &text)?;
    let happened_on = happened_on.map(|d| d.trim().to_string()).filter(|d| !d.is_empty());
    state.api()?.add_client_memory(&id, &kind, &text, happened_on.as_deref()).await
}

/// New text for a memory line, or pins it (pinned lines stay when a call's notes are written again).
#[tauri::command]
pub async fn client_memory_update(state: State<'_, AppState>, id: String, item: String, patch: serde_json::Map<String, serde_json::Value>) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    let patch = allowed_patch(&patch, &MEMORY_PATCH_KEYS);
    if patch.is_empty() {
        return Err(AppError::msg("Nothing to change."));
    }
    state.api()?.update_client_memory(&id, &item, &serde_json::Value::Object(patch)).await
}

#[tauri::command]
pub async fn client_memory_delete(state: State<'_, AppState>, id: String, item: String) -> AppResult<()> {
    ensure_unlocked(&state)?;
    state.api()?.delete_client_memory(&id, &item).await
}

/// The picker of a client's Add files (several at once); each path then goes to `client_file_upload`. Empty when
/// cancelled.
#[tauri::command]
pub async fn client_files_pick(app: AppHandle) -> AppResult<Vec<String>> {
    ensure_unlocked(&app.state::<AppState>())?;
    Ok(crate::files::pick_client_files(&app).await.into_iter().map(|p| p.to_string_lossy().into_owned()).collect())
}

/// Sends one PDF, Word, text or Markdown file to a client's workspace. A file of another type or over 20 MB is refused
/// here, before it is read.
#[tauri::command]
pub async fn client_file_upload(state: State<'_, AppState>, id: String, path: String) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    let path = std::path::PathBuf::from(path);
    let size = tokio::fs::metadata(&path).await?.len();
    let mime = check_client_file(&path, size)?;
    let bytes = tokio::fs::read(&path).await?;
    let name = path.file_name().map(|n| n.to_string_lossy().into_owned()).unwrap_or_else(|| "File".into());
    state.api()?.upload_client_file(&id, &name, mime, bytes).await
}

/// Pasted instructions for a client, kept with its files.
#[tauri::command]
pub async fn client_instructions_add(state: State<'_, AppState>, id: String, name: Option<String>, text: String) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    let text = check_instructions(&text)?;
    let name = name.map(|n| n.trim().to_string()).filter(|n| !n.is_empty());
    state.api()?.add_client_instructions(&id, name.as_deref(), &text).await
}

#[tauri::command]
pub async fn client_file_delete(state: State<'_, AppState>, id: String, file: String) -> AppResult<()> {
    ensure_unlocked(&state)?;
    state.api()?.delete_client_file(&id, &file).await
}

/// Ask: an answer from the client's calls and files, with the lines and pages it rests on.
#[tauri::command]
pub async fn client_ask(state: State<'_, AppState>, id: String, question: String, language: Option<String>) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    let (question, language) = check_question(&question, language.as_deref())?;
    state.api()?.ask_client(&id, &question, language).await
}

/// Thumbs up or down, or "Report this answer", on an AI answer (Ask, the Live Assist card, practice): checked here, sent
/// as `POST /api/v1/ai-feedback`; the server's `{"id": …}` back.
#[tauri::command]
pub async fn ai_feedback(
    state: State<'_, AppState>,
    surface: String,
    rating: Option<String>,
    reason: Option<String>,
    note: Option<String>,
    answer_excerpt: Option<String>,
) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    let report = crate::ai_feedback::report(&surface, rating.as_deref(), reason.as_deref(), note.as_deref(), answer_excerpt.as_deref())?;
    state.api()?.ai_feedback(&report).await
}

/// Send feedback (Settings › Help): `POST /api/v1/feedback` with this app's version; too many at once and no connection
/// come back coded (`too_many_attempts` with `retry_after`, `offline`) for the window's own words.
#[tauri::command]
pub async fn app_feedback(state: State<'_, AppState>, message: String, kind: String) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    let feedback = crate::app_feedback::feedback(&message, &kind, Some(env!("CARGO_PKG_VERSION")))?;
    state.api()?.app_feedback(&feedback).await.map_err(crate::app_feedback::refusal)
}

/// The support contact from the last config read, with no request: none before the first one, from an older server,
/// or when its link isn't WhatsApp's on https (Help then hides WhatsApp support).
#[tauri::command]
pub fn support_contact(state: State<'_, AppState>) -> Option<crate::app_feedback::SupportContact> {
    crate::app_feedback::contact(state.server_config.lock().unwrap_or_else(|p| p.into_inner()).as_ref().and_then(|c| c.support.as_ref()))
}

/// WhatsApp support: opens the config's own WhatsApp link in the browser (WhatsApp, else WhatsApp Web); the window
/// passes no address, so nothing else can be opened from here.
#[tauri::command]
pub fn support_whatsapp_open(app: AppHandle) -> AppResult<()> {
    use tauri_plugin_opener::OpenerExt;
    let url = support_contact(app.state::<AppState>()).and_then(|c| c.whatsapp_url).ok_or_else(|| AppError::msg(crate::words::tr("WhatsApp support isn't available right now.")))?;
    app.opener().open_url(url, None::<&str>).map_err(|e| AppError::msg(e.to_string()))
}

/// "Copy for AI": the client's brief, memory and last call notes as one text, ready to paste into a chat project.
#[tauri::command]
pub async fn client_bundle(state: State<'_, AppState>, id: String, notes: Option<u32>) -> AppResult<String> {
    ensure_unlocked(&state)?;
    let answer = state.api()?.client_bundle(&id, notes.map(|n| n.min(20))).await?;
    answer.pointer("/data/text").and_then(serde_json::Value::as_str).map(str::to_string).ok_or_else(|| AppError::msg("The server sent nothing to copy."))
}

/// The call notes of a recording (`{"data": …}`), or `None` when none were written yet.
#[tauri::command]
pub async fn session_notes(state: State<'_, AppState>, id: String) -> AppResult<Option<serde_json::Value>> {
    ensure_unlocked(&state)?;
    notes_or_none(state.api()?.session_notes(&id).await)
}

/// Writes a recording's call notes again (in English or Roman Urdu; none lets the server choose).
#[tauri::command]
pub async fn session_notes_write(state: State<'_, AppState>, id: String, language: Option<String>) -> AppResult<serde_json::Value> {
    ensure_unlocked(&state)?;
    let language = notes_language(language.as_deref())?;
    state.api()?.write_session_notes(&id, language).await
}

/// The dictation history on this computer, newest first (B14).
#[tauri::command]
pub fn dictation_history(app: AppHandle) -> AppResult<Vec<crate::dictation::rules::HistoryEntry>> {
    ensure_unlocked(&app.state::<AppState>())?;
    Ok(crate::dictation::history(&app))
}

#[tauri::command]
pub fn dictation_history_clear(app: AppHandle) -> AppResult<()> {
    crate::dictation::clear_history(&app)
}

/// The connected microphones for the device picker (B5), the default first.
#[tauri::command]
pub async fn input_devices() -> AppResult<Vec<crate::audio::platform::InputDevice>> {
    tauri::async_runtime::spawn_blocking(crate::audio::platform::input_devices).await.map_err(|e| AppError::msg(e.to_string()))
}

/// The 10-second test recording (B5): both sides are recorded, `capture:test_level` reports the meters every
/// 100 ms, and the result carries the recording to play back. Refused while recording or dictating.
#[tauri::command]
pub async fn test_capture(app: AppHandle, seconds: Option<u32>) -> AppResult<crate::audio::health::TestResult> {
    let state = app.state::<AppState>();
    if state.capture.is_recording() || crate::dictation::is_active(&app) {
        return Err(AppError::msg("Finish the current recording before testing the microphone."));
    }
    if state.capture_test.swap(true, std::sync::atomic::Ordering::SeqCst) {
        return Err(AppError::msg("A test recording is already running."));
    }
    let seconds = seconds.unwrap_or(crate::audio::health::TEST_SECONDS).clamp(3, 30);
    let emitter = app.clone();
    let result = tauri::async_runtime::spawn_blocking(move || {
        crate::audio::health::run_test(seconds, |levels| {
            let _ = emitter.emit("capture:test_level", levels);
        })
    })
    .await;
    state.capture_test.store(false, std::sync::atomic::Ordering::SeqCst);
    result.map_err(|e| AppError::msg(e.to_string()))?.map_err(AppError::Audio)
}

/// What the permissions centre shows (B5).
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct PermissionsStatus {
    /// `allowed` | `denied` | `unknown` | `reopen` (Screen Recording only: allowed in System Settings, used once EchoLedger
    /// is quit and reopened).
    pub microphone: &'static str,
    /// The same for this Mac's sound (Phase 1B); always `allowed` on Windows.
    pub system_audio: &'static str,
    /// The same for Screen Recording (Phase 1B); always `allowed` on Windows.
    pub screen: &'static str,
    /// macOS: reading browser tabs through Automation is switched on in EchoLedger.
    pub browser_automation: bool,
    pub platform: &'static str,
    /// What is off now and what a recording holds without it (Phase 1B).
    pub missing: Vec<crate::permissions::Missing>,
    /// A permission that was granted and has gone: the one calm sentence, until the person dismisses it or it returns.
    pub lost: Option<String>,
    /// macOS: what this computer allowed before but macOS now calls "not asked" (D-120): said as a possibility.
    pub allowed_before: Vec<crate::permissions::Kind>,
    /// macOS: Screen Recording still reads `reopen` although EchoLedger was quit and reopened since it was allowed:
    /// reopening again would not help, switching EchoLedger off and on in System Settings may.
    pub reopen_did_not_apply: bool,
    /// macOS: system audio and Screen Recording are read through the privacy call that tells "not asked" apart; without
    /// it their `unknown` says nothing (D-136).
    pub can_tell_not_asked: bool,
}

fn access_word(access: crate::permissions::Access) -> &'static str {
    match access {
        crate::permissions::Access::Allowed => "allowed",
        crate::permissions::Access::Denied => "denied",
        crate::permissions::Access::Unknown => "unknown",
        crate::permissions::Access::Reopen => "reopen",
    }
}

#[tauri::command]
pub async fn permissions_status(app: AppHandle) -> AppResult<PermissionsStatus> {
    tauri::async_runtime::spawn_blocking(move || permissions_status_of(&app.state::<AppState>())).await.map_err(|e| AppError::msg(e.to_string()))
}

/// What `permissions_status` answers (blocking: it reads the system). Each lock of the permission memory is its own
/// statement and is let go before the next: a guard left alive in the literal below froze the app on its next lock.
pub fn permissions_status_of(state: &AppState) -> PermissionsStatus {
    let now = state.permissions_now();
    let settings = state.settings();
    let can_tell = crate::permissions::can_tell_not_asked();
    let lost = state.permission_memory_now().sentence(can_tell);
    let allowed_before = state.permissions_allowed_before(&now);
    let reopen_did_not_apply = state.screen_reopen_did_not_apply(&now);
    PermissionsStatus {
        microphone: access_word(now.microphone),
        system_audio: access_word(now.system_audio),
        screen: access_word(now.screen),
        browser_automation: settings.browser_automation,
        platform: if cfg!(windows) { "windows" } else if cfg!(target_os = "macos") { "macos" } else { "other" },
        missing: crate::permissions::missing_now(&now, settings.screen_moments),
        lost,
        allowed_before,
        reopen_did_not_apply,
        can_tell_not_asked: can_tell,
    }
}

/// The person pressed Allow: macOS shows its prompt the first time (later only System Settings can change it).
#[tauri::command]
pub async fn permission_request(app: AppHandle, kind: crate::permissions::Kind) -> AppResult<PermissionsStatus> {
    let refused = crate::mac_check::refusal(app.state::<AppState>().capture.is_recording(), crate::dictation::is_active(&app), false);
    if refused.is_none() {
        tauri::async_runtime::spawn_blocking(move || crate::permissions::request(kind)).await.map_err(|e| AppError::msg(e.to_string()))?;
        if kind == crate::permissions::Kind::SystemAudio {
            verify_system_audio(&app).await;
        }
    }
    permissions_status(app).await
}

/// Records system audio for a moment to see whether macOS lets this copy of EchoLedger through, and keeps the answer
/// (the privacy call can say yes for a copy macOS no longer lets record). Only while nothing records, and only when the
/// privacy call says yes: otherwise it says what is missing itself.
pub async fn verify_system_audio(app: &AppHandle) {
    let state = app.state::<AppState>();
    if state.capture.is_recording() || crate::dictation::is_active(app) || crate::permissions::read().system_audio != crate::permissions::Access::Allowed {
        return;
    }
    let checked = app.clone();
    if let Ok(result) = tauri::async_runtime::spawn_blocking(crate::permissions::probe_system_audio).await {
        if let Some(Err(why)) = &result {
            eprintln!("[echoledger] permissions: macOS says system audio is allowed, but {why}");
        }
        checked.state::<AppState>().system_audio_checked(result);
    }
}

/// "Quit & reopen": Screen Recording allowed in System Settings while EchoLedger ran takes effect when it opens again.
/// Never in the middle of a recording or of dictation.
#[tauri::command]
pub async fn quit_and_reopen(app: AppHandle) -> AppResult<()> {
    let recording = app.state::<AppState>().capture.is_recording();
    if let Some(sentence) = crate::permissions::reopen_refusal(recording, crate::dictation::is_active(&app)) {
        return Err(AppError::msg(sentence));
    }
    app.restart()
}

/// Windows' menu's Quit (PARITY 46, v2/actions/windowsMenu.ts): as the tray's Quit, asked first while recording, the
/// recording kept, then the app ends.
#[tauri::command]
pub async fn app_quit(app: AppHandle) {
    crate::app_life::quit(&app).await;
}

/// The interface flags (contract 2.0.0-a) from the last config read, with no request: all off before the first one or
/// from an older server. `{"ui_flags": {"<name>": bool, …}, "ui_classic": bool}`.
#[tauri::command]
pub fn ui_flags(state: State<'_, AppState>) -> crate::ui_flags::UiFlags {
    crate::ui_flags::cached(&state)
}

/// How many hours a deleted recording can be restored (contract 2.0.0-b), from the last config read, with no request:
/// 168 (the server's default, 7 days) before the first one or from an older server. Trash says this number, never a fixed one.
#[tauri::command]
pub fn trash_keep_hours(state: State<'_, AppState>) -> u64 {
    state.server_config.lock().unwrap_or_else(|p| p.into_inner()).as_ref().map_or(crate::net::models::TRASH_KEEP_HOURS, crate::net::models::ServerConfig::trash_keep_hours)
}

/// "Switch back to classic" on or off: `PUT /api/account/ui`, its answer kept in the cached config and returned in the
/// same shape; the config is then read again in the background, as the contract asks.
#[tauri::command]
pub async fn ui_classic_set(app: AppHandle, classic: bool) -> AppResult<crate::ui_flags::UiFlags> {
    let state = app.state::<AppState>();
    let api = state.api()?;
    let answer = api.set_ui_classic(classic).await?;
    Ok(took_ui_answer(&app, answer))
}

/// The design switch (contract 2.0.0-g): `v2` is Try the new design, `classic` is Switch back to classic, none is the
/// default. `PUT /api/account/ui`, its answer kept in the cached config and returned in the `ui_flags` shape; the config
/// is then read again in the background. `422 design_not_available` comes back as it is (nothing open to try).
#[tauri::command]
pub async fn ui_design_set(app: AppHandle, design: Option<String>) -> AppResult<crate::ui_flags::UiFlags> {
    check_design(design.as_deref())?;
    let answer = app.state::<AppState>().api()?.set_ui_design(design.as_deref()).await?;
    Ok(took_ui_answer(&app, answer))
}

/// The design switch's value before anything is sent (pure): `v2`, `classic` or none.
pub fn check_design(design: Option<&str>) -> AppResult<()> {
    if design.is_some_and(|d| !matches!(d, "v2" | "classic")) {
        return Err(AppError::msg("That design is not one of the choices."));
    }
    Ok(())
}

/// A `PUT /api/account/ui` answer: kept in the cached config, the window told, the config read again in the background
/// (the contract asks for it right after the PUT); the flags as the window reads them.
fn took_ui_answer(app: &AppHandle, answer: crate::net::models::UiAnswer) -> crate::ui_flags::UiFlags {
    let state = app.state::<AppState>();
    if let Some(config) = state.server_config.lock().unwrap_or_else(|p| p.into_inner()).as_mut() {
        config.ui_flags = answer.ui_flags.clone();
        config.ui_classic = answer.ui_classic;
        if answer.ui_design.is_some() {
            config.ui_design = answer.ui_design.clone();
        }
        // The core's own lines follow the new flags at once too (V23-34), as apply_config does.
        crate::words::follow_names(config.ui().is_on("ca_names"));
    }
    crate::actions::emit_status(app);
    let reader = app.clone();
    tauri::async_runtime::spawn(async move {
        let state = reader.state::<AppState>();
        let read_for = state.read_for();
        if let Ok(api) = state.api()
            && let Ok(config) = api.config().await
        {
            state.apply_config(config, &read_for);
            crate::actions::emit_status(&reader);
        }
    });
    crate::ui_flags::UiFlags::read(answer.ui_flags.as_ref(), answer.ui_classic).with_design(answer.ui_design.as_ref())
}

// ---- Live Assist (docs/API_ASSIST.md 1.10.2; the card's commands, desktop/src/v2/assist/adapter.ts) -----------------

/// The person's preps (`GET /api/assist/preps?status=`): with no status, what is coming up (since 1.10.2).
#[tauri::command]
pub async fn assist_preps_list(app: AppHandle, status: Option<String>) -> AppResult<Vec<crate::net::models::Prep>> {
    crate::assist::live::preps(&app, status).await
}

/// Saves a prep: a new one, or the one its id names.
#[tauri::command]
pub async fn assist_prep_save(app: AppHandle, prep: crate::net::models::PrepDraft) -> AppResult<crate::net::models::Prep> {
    crate::assist::live::prep_save(&app, prep).await
}

#[tauri::command]
pub async fn assist_prep_delete(app: AppHandle, id: String) -> AppResult<()> {
    crate::assist::live::prep_delete(&app, &id).await
}

/// Project files join a prep; the prep as it is now.
#[tauri::command]
pub async fn assist_prep_documents_add(app: AppHandle, id: String, file_ids: Vec<String>) -> AppResult<crate::net::models::Prep> {
    crate::assist::live::prep_documents_add(&app, &id, &file_ids).await
}

#[tauri::command]
pub async fn assist_prep_document_remove(app: AppHandle, id: String, file_id: String) -> AppResult<crate::net::models::Prep> {
    crate::assist::live::prep_document_remove(&app, &id, &file_id).await
}

// ---- Get ready (V23-22, docs/API_ASSIST.md "Get ready"; desktop/src/v2/assistant) ---------------------------------

/// A prep as it is now, with its bubbles and Get ready's result.
#[tauri::command]
pub async fn assist_prep_get(app: AppHandle, prep_id: String) -> AppResult<crate::net::models::Prep> {
    crate::assist::prep::get(&app, &prep_id).await
}

/// A typed or pasted bubble in a box.
#[tauri::command]
pub async fn assist_prep_add_text(app: AppHandle, prep_id: String, section: String, text: String) -> AppResult<crate::net::models::PrepItem> {
    crate::assist::prep::add_text(&app, &prep_id, &section, &text).await
}

/// A picked or dropped file in a box; refused before it is read when the plan's size for its type is passed.
#[tauri::command]
pub async fn assist_prep_add_file(app: AppHandle, prep_id: String, section: String, path: String, sizes: Option<crate::assist::prep::Sizes>) -> AppResult<crate::net::models::PrepItem> {
    crate::assist::prep::add_file(&app, &prep_id, &section, std::path::Path::new(&path), sizes.unwrap_or_default()).await
}

/// A pasted picture in a box, as base64.
#[tauri::command]
pub async fn assist_prep_add_data(app: AppHandle, prep_id: String, section: String, name: String, data: String, sizes: Option<crate::assist::prep::Sizes>) -> AppResult<crate::net::models::PrepItem> {
    crate::assist::prep::add_data(&app, &prep_id, &section, &name, &data, sizes.unwrap_or_default()).await
}

/// A saved CV in a box.
#[tauri::command]
pub async fn assist_prep_add_saved(app: AppHandle, prep_id: String, section: String, library_file_id: String) -> AppResult<crate::net::models::PrepItem> {
    crate::assist::prep::add_saved(&app, &prep_id, &section, &library_file_id).await
}

/// A bubble's ⋯: Edit (its words), Move (its box) or its place.
#[tauri::command]
pub async fn assist_prep_item_change(app: AppHandle, prep_id: String, item: String, text: Option<String>, section: Option<String>, position: Option<i64>) -> AppResult<crate::net::models::PrepItem> {
    let fields = crate::assist::prep::item_change(text.as_deref(), section.as_deref(), position)?;
    crate::assist::prep::change_item(&app, &prep_id, &item, &fields).await
}

#[tauri::command]
pub async fn assist_prep_item_delete(app: AppHandle, prep_id: String, item: String) -> AppResult<()> {
    crate::assist::prep::delete_item(&app, &prep_id, &item).await
}

/// Get ready, at the tier chosen within the plan (the server's default without one); the prep as it is now.
#[tauri::command]
pub async fn assist_prep_prepare(app: AppHandle, prep_id: String, tier: Option<String>) -> AppResult<crate::net::models::Prep> {
    crate::assist::prep::prepare(&app, &prep_id, tier.as_deref()).await
}

/// "Something wrong? Tell me", and the answers to the quick questions.
#[tauri::command]
pub async fn assist_prep_correct(app: AppHandle, prep_id: String, text: String) -> AppResult<crate::net::models::Prep> {
    crate::assist::prep::correct(&app, &prep_id, &text).await
}

/// A prepared answer in the person's own words (`n` from 0).
#[tauri::command]
pub async fn assist_prep_own_answer(app: AppHandle, prep_id: String, n: u32, text: String) -> AppResult<crate::net::models::Prep> {
    crate::assist::prep::own_answer(&app, &prep_id, n, &text).await
}

/// How Me introduces themself, whether a client call reads its project, and Keep.
#[tauri::command]
pub async fn assist_prep_set_fields(app: AppHandle, prep_id: String, my_name: Option<String>, use_project: Option<bool>, keep: Option<bool>) -> AppResult<crate::net::models::Prep> {
    let fields = crate::assist::prep::prep_fields(my_name.as_deref(), use_project, keep);
    crate::assist::prep::set_fields(&app, &prep_id, &fields).await
}

/// The composer's 📎: the files chosen, none when cancelled.
#[tauri::command]
pub async fn assist_prep_pick_files(app: AppHandle) -> Vec<String> {
    crate::assist::prep::pick(&app).await.into_iter().map(|p| p.to_string_lossy().into_owned()).collect()
}

/// The saved CVs.
#[tauri::command]
pub async fn assist_library_list(app: AppHandle) -> AppResult<Vec<crate::net::models::LibraryFile>> {
    crate::assist::prep::library(&app).await
}

/// A CV saved for next time.
#[tauri::command]
pub async fn assist_library_save(app: AppHandle, path: String, sizes: Option<crate::assist::prep::Sizes>) -> AppResult<crate::net::models::LibraryFile> {
    crate::assist::prep::save_cv(&app, std::path::Path::new(&path), sizes.unwrap_or_default()).await
}

#[tauri::command]
pub async fn assist_library_delete(app: AppHandle, id: String) -> AppResult<()> {
    crate::assist::prep::delete_saved(&app, &id).await
}

/// The answer language chosen under this prep's boxes; none: English.
#[tauri::command]
pub fn assist_answer_language(app: AppHandle, prep_id: String) -> Option<String> {
    crate::assist::live::Remembered::of(&app.state::<AppState>().settings(), Some(&prep_id)).answer_language
}

/// Sets this prep's answer language, for its calls only (a language a relay doesn't take is refused); none: English.
#[tauri::command]
pub fn assist_answer_language_set(app: AppHandle, prep_id: String, language: Option<String>) -> AppResult<Option<String>> {
    // Refused before anything is kept; then kept within the settings' own change, so no other change is lost.
    crate::assist::live::keep_answer_language(&mut Default::default(), &prep_id, language.as_deref())?;
    let saved = app.state::<AppState>().update_settings(|s| {
        let _ = crate::assist::live::keep_answer_language(&mut s.assist_answer_languages, &prep_id, language.as_deref());
    })?;
    Ok(saved.assist_answer_languages.get(&prep_id).cloned())
}

/// "Check my setup" (V23-27): about 20 s of both sides' levels for the meters (`assist:setup_level`, to the main window
/// only), then what was heard. Local only: nothing is recorded or sent, and no minutes are used. `run` names this check
/// (the core's own number, from [`assist_setup_check_start`]), so its Stop never stops another. Refused (`setup_check_busy`) while a
/// recording, a dictation, a voice note, a Call Assistant session, a test recording or another check runs.
#[tauri::command]
pub async fn assist_setup_check(app: AppHandle, run: u64) -> AppResult<crate::assist::setup_check::SetupResult> {
    use crate::assist::setup_check::{self as check, Begin};
    let state = app.state::<AppState>();
    let busy = state.capture.is_recording()
        || crate::dictation::is_active(&app)
        || crate::assist::voice_note::recording()
        || state.assist.session_id().is_some()
        || state.capture_test.load(std::sync::atomic::Ordering::SeqCst);
    let begun = if busy || run == 0 { Begin::Busy } else { check::begin_after_stop(run, check::STOPPING_WAIT).await };
    match begun {
        Begin::Started => {}
        Begin::Stopped => return Ok(check::not_run()),
        Begin::Busy => return Err(AppError::coded("setup_check_busy", serde_json::json!({"text": SETUP_BUSY}))),
    }
    let emitter = app.clone();
    tauri::async_runtime::spawn_blocking(move || {
        let headphones = crate::audio::devices::headphones_now();
        let looks = std::cell::Cell::new(0u32);
        check::run(run, headphones, |levels| {
            let _ = emitter.emit_to(crate::lifecycle::MAIN, check::EVENT, levels);
            // The main window hidden (minimised, put away, or EchoLedger hidden) stops the check, as closing it does; one
            // only covered by another window (the video playing) does not.
            looks.set(looks.get() + 1);
            if looks.get().is_multiple_of(SETUP_HIDDEN_LOOKS) && main_put_away(&emitter) {
                check::stop(Some(run));
            }
        })
    })
    .await
    .map_err(|e| AppError::msg(e.to_string()))?
    .map_err(AppError::Audio)
}

/// The card has drawn "Headphones stop that" (V23-27): it is never suggested again on this computer.
#[tauri::command]
pub fn assist_headphones_shown(state: State<'_, AppState>) -> AppResult<()> {
    state.update_settings(|s| s.assist_headphones_tip = true).map(|_| ())
}

/// Why Check my setup can't start now.
pub const SETUP_BUSY: &str = "Finish the call, recording, dictation or voice note first, then check your setup.";
/// Every this many of the check's level looks (100 ms each), whether the main window is still shown.
const SETUP_HIDDEN_LOOKS: u32 = 5;

/// The main window is gone, hidden or minimised: put away by the person (not `privacy::share::main_hidden`, the share
/// hiding).
fn main_put_away(app: &AppHandle) -> bool {
    app.get_webview_window(crate::lifecycle::MAIN).is_none_or(|w| w.is_minimized().unwrap_or(false) || !w.is_visible().unwrap_or(true))
}

/// A new "Check my setup" run's number, from the core's own counter: the page names its check by it, runs it with
/// [`assist_setup_check`] and stops it with [`assist_setup_check_stop`].
#[tauri::command]
pub fn assist_setup_check_start() -> u64 {
    crate::assist::setup_check::next_run()
}

/// Stops "Check my setup" run `run` now (its page closed, Stop, or run again), or keeps it from beginning: it answers
/// with what it heard so far.
#[tauri::command]
pub fn assist_setup_check_stop(run: u64) {
    crate::assist::setup_check::stop(Some(run));
}

/// A voice note for a box starts: the microphone, its level as `voice_note:level`, and `voice_note:full` when it
/// reaches the server's longest (`longest_secs`, the plan's `voice_seconds`).
#[tauri::command]
pub fn voice_note_start(app: AppHandle, longest_secs: Option<u64>) -> AppResult<()> {
    crate::assist::voice_note::start(&app, longest_secs)
}

/// The voice note goes to its box; its file is deleted whether or not it was sent.
#[tauri::command]
pub async fn voice_note_send(app: AppHandle, prep_id: String, section: String) -> AppResult<crate::net::models::PrepItem> {
    crate::assist::voice_note::send_to(&app, &prep_id, &section).await
}

/// The voice note's words for a quick question's answer (`voice-words`): nothing is added to the prep, and its file is
/// deleted whether or not it was sent. Empty when nothing was heard.
#[tauri::command]
pub async fn voice_note_words(app: AppHandle, prep_id: String) -> AppResult<String> {
    crate::assist::voice_note::words_for(&app, &prep_id).await
}

/// The voice note is dropped and deleted.
#[tauri::command]
pub fn voice_note_cancel() {
    crate::assist::voice_note::cancel();
}

/// Schedules a prep for `at` (RFC 3339); it is armed 2 minutes before and waits up to 10 minutes for the meeting.
#[tauri::command]
pub async fn assist_schedule(app: AppHandle, prep_id: String, at: String) -> AppResult<crate::net::models::Prep> {
    crate::assist::live::schedule(&app, &prep_id, &at).await
}

/// Starts Live Assist, only while the server's `live_assist` flag is on: the recording first (Practice has none), then
/// the server session linked to it, then the relay pinned with the config's `relay_pins` (none refuses the connection
/// in plain words). The card opens and hears the session as `assist:message`. `client_ref`: the recording an offer was
/// about; refused when another recording runs now. `practice_from`: where a practice starts (a prepared question, or
/// a client meeting's opening).
#[tauri::command]
pub async fn assist_start(app: AppHandle, prep_id: Option<String>, mode: Option<String>, practice: Option<bool>, client_ref: Option<String>, practice_from: Option<crate::assist::live::PracticeFrom>) -> AppResult<crate::assist::session::AssistStarted> {
    crate::assist::live::practice_from(practice_from);
    crate::assist::live::start(&app, prep_id, mode, practice.unwrap_or(false), client_ref).await
}

/// "End it and start this one" after a `session_active`: the named session ends, then this start is tried once more.
#[tauri::command]
pub async fn assist_start_replacing(app: AppHandle, session_id: String, prep_id: Option<String>, mode: Option<String>, practice: Option<bool>, client_ref: Option<String>, practice_from: Option<crate::assist::live::PracticeFrom>) -> AppResult<crate::assist::session::AssistStarted> {
    crate::assist::live::practice_from(practice_from);
    crate::assist::live::start_replacing(&app, &session_id, prep_id, mode, practice.unwrap_or(false), client_ref).await
}

/// "Keep running" after `session_active`: the other session goes on, and the recording and captions this start
/// turned on are undone.
#[tauri::command]
pub async fn assist_keep_running(app: AppHandle) {
    crate::assist::live::keep_running(&app).await;
}

/// Ends the session that runs (`POST /api/assist/sessions/{id}/end`) and stops the recording.
#[tauri::command]
pub async fn assist_end(app: AppHandle) -> AppResult<()> {
    crate::assist::live::end(&app).await
}

/// A button on the card: `help_now`, `regenerate`, `shorter`, `formal`, `translate` or `cancel`.
#[tauri::command]
pub fn assist_send(app: AppHandle, kind: String) -> AppResult<()> {
    crate::assist::live::send(&app, &kind)
}

/// A practice card's action (V23-23): `begin` with its `level`, `answered`, `retry` or `in_english` for `question_id`.
#[tauri::command]
pub fn assist_practice(app: AppHandle, kind: String, question_id: Option<String>, level: Option<String>) -> AppResult<()> {
    crate::assist::live::practice(&app, &kind, question_id, level)
}

/// Show on my phone (V23-33, the card's ⋯ menu): the running session offered to the person's phone, or no longer.
#[tauri::command]
pub fn assist_phone_view(app: AppHandle, on: bool) -> AppResult<()> {
    crate::assist::live::phone_view(&app, on)
}

/// The practice card reads its question aloud (`on`) or stopped: the practice's microphone is held back meanwhile.
#[tauri::command]
pub fn assist_practice_voice(app: AppHandle, on: bool) {
    crate::assist::live::practice_voice(&app, on);
}

/// Say it in Urdu first is on or over (V23-23): practice listens in Urdu with English meanwhile.
#[tauri::command]
pub fn assist_practice_language(app: AppHandle, urdu: bool) {
    crate::assist::live::practice_language(&app, urdu);
}

/// The card's mode, hint level, pause or mute (`context_update.settings`); the card's state comes back.
#[tauri::command]
pub fn assist_set(app: AppHandle, settings: crate::assist::live::CardSettings) -> AppResult<crate::assist::card::Snapshot> {
    crate::assist::live::set(&app, settings)
}

/// What the person did with a suggestion: `used` or `dismissed` (and the rewrites' names).
#[tauri::command]
pub async fn assist_feedback(app: AppHandle, suggestion_id: String, action: String) -> AppResult<()> {
    crate::assist::live::feedback(&app, &suggestion_id, &action).await
}

/// The card drew a suggestion's first text `render_ms` after its `suggestion_start` (`POST …/action` `shown`).
#[tauri::command]
pub async fn assist_shown(app: AppHandle, suggestion_id: String, render_ms: u64, painted_at_ms: Option<u64>) -> AppResult<()> {
    crate::assist::live::shown(&app, &suggestion_id, render_ms, painted_at_ms).await
}

/// The card hides: a call's session goes on; a practice's ends.
#[tauri::command]
pub fn assist_card_hide(app: AppHandle) {
    crate::assist::live::hide_card(&app);
}

/// The card's Ask field is in use (`on`: a press on it) or done with (Esc, sent, left): the card takes the keyboard only
/// meanwhile, and gives it back to the app that had it (`overlay::keyboard`).
/// Only the card itself asks: any other window's call changes nothing.
#[tauri::command]
pub fn assist_keyboard(window: WebviewWindow, app: AppHandle, on: bool) {
    if window.label() != crate::overlay::ASSIST {
        return;
    }
    crate::overlay::keyboard::set(&app, on);
}

/// Screen help's state for the card (PROTOCOL.md "Screen help"); also sent as `screen_help:state` on every change.
#[tauri::command]
pub fn screen_help_state(app: AppHandle) -> crate::assist::screen_help::HelpState {
    crate::assist::screen_help::state(&app)
}

/// Turns screen help on or off for this call (behind the `ca_screen_help` flag).
#[tauri::command]
pub async fn screen_help_set(app: AppHandle, on: bool) -> AppResult<crate::assist::screen_help::HelpState> {
    tauri::async_runtime::spawn_blocking(move || crate::assist::screen_help::set_on(&app, on)).await.map_err(|e| AppError::msg(e.to_string()))?
}

/// The windows screen help may look at now (never an app kept out of screens).
#[tauri::command]
pub async fn screen_help_windows(app: AppHandle) -> Vec<crate::screens::platform::Pickable> {
    tauri::async_runtime::spawn_blocking(move || crate::assist::screen_help::windows(&app)).await.unwrap_or_default()
}

/// One window from the app's list.
#[tauri::command]
pub async fn screen_help_pick(app: AppHandle, id: i64) -> AppResult<crate::assist::screen_help::HelpState> {
    tauri::async_runtime::spawn_blocking(move || crate::assist::screen_help::pick(&app, id as isize)).await.map_err(|e| AppError::msg(e.to_string()))?
}

/// The system's own window picker; an error when there is none (the card shows its list then).
#[tauri::command]
pub async fn screen_help_pick_system(app: AppHandle) -> AppResult<crate::assist::screen_help::HelpState> {
    tauri::async_runtime::spawn_blocking(move || crate::assist::screen_help::pick_with_system(&app)).await.map_err(|e| AppError::msg(e.to_string()))?
}

/// Look at screen (`trigger` `button` or `hotkey`), with the person's question if they typed one.
#[tauri::command]
pub async fn screen_help_look(app: AppHandle, question: Option<String>, trigger: Option<String>, closer: Option<bool>, send_anyway: Option<bool>) -> crate::assist::screen_help::HelpState {
    let trigger = trigger.as_deref().and_then(crate::assist::screen_help::Trigger::parse);
    let trigger = trigger.unwrap_or(crate::assist::screen_help::Trigger::Button);
    let handle = app.clone();
    tauri::async_runtime::spawn_blocking(move || crate::assist::screen_help::look_with(&handle, trigger, question.as_deref().unwrap_or(""), crate::assist::screen_help::Look { closer: closer.unwrap_or(false), send_anyway: send_anyway.unwrap_or(false) }))
        .await
        .unwrap_or_else(|_| crate::assist::screen_help::state(&app))
}

/// The person dropped the look the card asked about (Don't send): it is forgotten.
#[tauri::command]
pub fn screen_help_drop_look(app: AppHandle) -> crate::assist::screen_help::HelpState {
    crate::assist::screen_help::drop_held(&app)
}

/// Go deeper on the last look, or one of its answer's chips (`kind`: deeper, shorter, detailed, urdu; `of`: the answer
/// a chip rewrites): the same picture again, never a new capture.
#[tauri::command]
pub fn screen_help_again(app: AppHandle, kind: String, of: Option<String>) -> crate::assist::screen_help::HelpState {
    crate::assist::screen_help::again(&app, &kind, of.as_deref().unwrap_or(""))
}

/// Keep: the last look's picture as a screen moment of the running recording.
#[tauri::command]
pub async fn screen_help_keep(app: AppHandle) -> AppResult<crate::assist::screen_help::HelpState> {
    let handle = app.clone();
    tauri::async_runtime::spawn_blocking(move || crate::assist::screen_help::keep(&handle)).await.map_err(|e| AppError::msg(e.to_string()))?
}

/// The prep's switch: screen help on as each call starts (off by default).
#[tauri::command]
pub fn screen_help_default(app: AppHandle) -> bool {
    app.state::<AppState>().settings().assist_screen_help
}

#[tauri::command]
pub fn screen_help_default_set(app: AppHandle, on: bool) -> AppResult<bool> {
    app.state::<AppState>().update_settings(|s| s.assist_screen_help = on).map(|s| s.assist_screen_help)
}

/// "Connect project folder": the person picks a folder (read-only), listed on a worker thread. Cancelled: no change.
#[tauri::command]
pub async fn screen_help_folder_connect(app: AppHandle) -> AppResult<crate::assist::screen_help::HelpState> {
    #[cfg(any(windows, target_os = "macos"))]
    {
        let Some(path) = crate::files::pick_folder(&app, crate::assist::live::WINDOW, "Connect project folder").await else {
            return Ok(crate::assist::screen_help::state(&app));
        };
        tauri::async_runtime::spawn_blocking(move || crate::assist::screen_help::connect_folder(&app, &path)).await.map_err(|e| AppError::msg(e.to_string()))?
    }
    #[cfg(not(any(windows, target_os = "macos")))]
    Err(AppError::msg("Connecting a project folder isn't available on this system."))
}

/// Disconnect, on a worker thread: it waits for an Apply or an Undo writing to the folder.
#[tauri::command]
pub async fn screen_help_folder_forget(app: AppHandle) -> AppResult<crate::assist::screen_help::HelpState> {
    tauri::async_runtime::spawn_blocking(move || crate::assist::screen_help::forget_folder(&app)).await.map_err(|e| AppError::msg(e.to_string()))
}

/// Files of the connected folder by name, then by what they hold.
#[tauri::command]
pub async fn screen_help_search(app: AppHandle, query: String) -> Vec<crate::assist::project::Hit> {
    tauri::async_runtime::spawn_blocking(move || crate::assist::screen_help::search(&app, &query)).await.unwrap_or_default()
}

/// A file to send with the next questions, or not any more.
#[tauri::command]
pub fn screen_help_pin(app: AppHandle, path: String, pinned: bool) -> crate::assist::screen_help::HelpState {
    crate::assist::screen_help::pin(&app, &path, pinned)
}

/// What Apply would write for an answer, as a diff of each file now and after (shown before Apply; writes nothing).
#[tauri::command]
pub async fn screen_help_preview(app: AppHandle, request_id: String) -> AppResult<crate::assist::screen_help::Preview> {
    tauri::async_runtime::spawn_blocking(move || crate::assist::screen_help::preview(&app, &request_id)).await.map_err(|e| AppError::msg(e.to_string()))?
}

/// Apply to my project: the answer's edits written to the connected folder, all or none, with Undo.
#[tauri::command]
pub async fn screen_help_apply(app: AppHandle, request_id: String, shown: String, confirmed: Option<bool>) -> AppResult<Vec<String>> {
    tauri::async_runtime::spawn_blocking(move || crate::assist::screen_help::apply(&app, &request_id, &shown, confirmed.unwrap_or(false))).await.map_err(|e| AppError::msg(e.to_string()))?
}

#[tauri::command]
pub async fn screen_help_undo(app: AppHandle, request_id: String) -> AppResult<()> {
    tauri::async_runtime::spawn_blocking(move || crate::assist::screen_help::undo(&app, &request_id)).await.map_err(|e| AppError::msg(e.to_string()))?
}

/// The card's upgrade line: the plans in the main window.
#[tauri::command]
pub fn screen_help_plans(app: AppHandle) {
    crate::assist::screen_help::open_plans(&app);
}

/// The pill's More › Show Live Assist card: the running session's card comes back (PILL-06).
#[tauri::command]
pub fn assist_card_show(app: AppHandle) {
    crate::assist::live::show_card(&app);
}

/// The Live Assist button on the pill and on the captions, during a call: the running session's card comes on the
/// screen, or Live Assist starts on this call and its card opens (`assist_plan` when the plan doesn't give it).
#[tauri::command]
pub async fn assist_open(app: AppHandle) -> AppResult<()> {
    crate::assist::live::open_for_call(&app).await
}

/// The card's state for a window opened mid-session (with the prep's `meeting_type`); `null` when none runs.
#[tauri::command]
pub fn assist_state(app: AppHandle) -> Option<crate::assist::card::Snapshot> {
    crate::assist::live::snapshot(&app)
}

/// "Once per loss": the person has read the sentence.
#[tauri::command]
pub fn permission_notice_dismiss(app: AppHandle) {
    let state = app.state::<AppState>();
    let mut memory = state.permission_memory.lock().unwrap_or_else(|p| p.into_inner());
    memory.notice.clear();
    memory.save(&crate::permissions::Memory::path(&state.data_dir));
}

/// The system settings page for a permission: `microphone`, `system_audio` (macOS screen and system audio
/// recording), `screen` (screen moments: macOS Screen Recording, Windows 11 borderless capture) or `automation`
/// (macOS); the Mac and Windows checks' `sound` and `software_update`.
pub fn privacy_settings_url(kind: &str, macos: bool) -> Option<&'static str> {
    match (kind, macos) {
        ("microphone", false) => Some("ms-settings:privacy-microphone"),
        ("microphone", true) => Some("x-apple.systempreferences:com.apple.preference.security?Privacy_Microphone"),
        // System Audio Recording has a pane of its own (macOS 14.4+).
        ("system_audio", true) => Some("x-apple.systempreferences:com.apple.preference.security?Privacy_AudioCapture"),
        // The other side of a call (V23-27's Fix it and setup check): on a Mac, System Audio Recording; on Windows, the
        // sound output, where the call's speakers or headphones are chosen.
        ("call_audio", true) => Some("x-apple.systempreferences:com.apple.preference.security?Privacy_AudioCapture"),
        ("call_audio", false) => Some("ms-settings:sound"),
        ("screen", true) => Some("x-apple.systempreferences:com.apple.preference.security?Privacy_ScreenCapture"),
        ("screen", false) => Some("ms-settings:privacy-graphicscapturewithoutborder"),
        ("automation", true) => Some("x-apple.systempreferences:com.apple.preference.security?Privacy_Automation"),
        ("sound", true) => Some("x-apple.systempreferences:com.apple.Sound-Settings.extension"),
        ("sound", false) => Some("ms-settings:sound"),
        ("software_update", true) => Some("x-apple.systempreferences:com.apple.Software-Update-Settings.extension"),
        ("software_update", false) => Some("ms-settings:windowsupdate"),
        _ => None,
    }
}

/// "Try again" on "The other side isn't being recorded": opens the system side of the running call again. False when
/// only quitting and reopening EchoLedger would (the warning then says so).
#[tauri::command]
pub fn capture_retry_system(app: AppHandle) -> bool {
    let tried = crate::actions::retry_system_audio(&app);
    crate::actions::emit_recording_state(&app);
    tried
}

#[tauri::command]
pub fn open_privacy_settings(app: AppHandle, kind: String) -> AppResult<()> {
    use tauri_plugin_opener::OpenerExt;
    let url = privacy_settings_url(&kind, cfg!(target_os = "macos")).ok_or_else(|| AppError::msg("There is no setting for that here."))?;
    app.opener().open_url(url, None::<&str>).map_err(|e| AppError::msg(e.to_string()))
}

/// The Ready check (Phase 1C): runs it now.
#[tauri::command]
pub async fn ready_check(app: AppHandle) -> AppResult<crate::readiness::ReadyReport> {
    tauri::async_runtime::spawn_blocking(move || crate::readiness::run(&app)).await.map_err(|e| AppError::msg(e.to_string()))
}

/// The last Ready check, without running it; none before the first.
#[tauri::command]
pub fn ready_last(state: State<'_, AppState>) -> Option<crate::readiness::ReadyReport> {
    state.ready.lock().unwrap_or_else(|p| p.into_inner()).clone()
}

/// A Ready check's one-click fix, then the check again.
#[tauri::command]
pub async fn ready_fix(app: AppHandle, action: crate::readiness::FixAction) -> AppResult<crate::readiness::ReadyReport> {
    crate::readiness::apply_fix(&app, action)?;
    ready_check(app).await
}

/// Help & diagnostics → Run Mac check (Phase 1B), and on Windows the Windows check (`win_check.rs`): every check, one at
/// a time, each step told as `mac_check:progress`. Never during a recording or a dictation, and it stops if one starts
/// meanwhile, the running test and its tone at once.
#[tauri::command]
pub async fn mac_check_run(app: AppHandle) -> AppResult<crate::mac_check::CheckReport> {
    #[cfg(not(any(target_os = "macos", windows)))]
    {
        let _ = app;
        Err(AppError::msg("The Mac check runs on a Mac."))
    }
    #[cfg(any(target_os = "macos", windows))]
    {
        let state = app.state::<AppState>();
        let busy = state.capture_test.load(std::sync::atomic::Ordering::SeqCst);
        let (recording, dictating) = (state.capture.is_recording(), crate::dictation::is_active(&app));
        #[cfg(target_os = "macos")]
        let refused = crate::mac_check::refusal(recording, dictating, busy);
        #[cfg(windows)]
        let refused = crate::win_check::refusal(recording, dictating, busy);
        if let Some(refusal) = refused {
            return Err(AppError::msg(refusal));
        }
        if state.capture_test.swap(true, std::sync::atomic::Ordering::SeqCst) {
            return Err(AppError::msg(crate::mac_check::TEST_RUNNING));
        }
        let runner = app.clone();
        let result = tauri::async_runtime::spawn_blocking(move || {
            let emitter = runner.clone();
            let watcher = runner.clone();
            let on_step = move |progress: crate::mac_check::CheckProgress| {
                let _ = emitter.emit("mac_check:progress", progress);
            };
            let stop = move || crate::mac_check::interrupted(watcher.state::<AppState>().capture.is_recording(), crate::dictation::is_active(&watcher)).map(str::to_string);
            // The maker and model are read here too, off the async runtime: the firmware and registry calls block.
            #[cfg(target_os = "macos")]
            {
                (crate::mac_check::run_all(&crate::mac_check::native::NativeProbe { app: runner.clone() }, on_step, stop), ("Apple".to_string(), crate::mac_check::native::model()))
            }
            #[cfg(windows)]
            {
                (crate::win_check::run_all(&crate::win_check::native::NativeProbe { app: runner.clone() }, on_step, stop), crate::win_check::native::brand_and_model())
            }
        })
        .await;
        state.capture_test.store(false, std::sync::atomic::Ordering::SeqCst);
        let ((items, stopped), (brand, model)) = result.map_err(|e| AppError::msg(e.to_string()))?;
        #[cfg(target_os = "macos")]
        let (platform, os_version) = ("macos", os_version());
        #[cfg(windows)]
        let (platform, os_version) = ("windows", crate::audio::platform::windows::os_build().map(crate::win_check::windows_named).unwrap_or_default());
        let report = crate::mac_check::CheckReport {
            platform,
            items,
            stopped,
            finished_at: chrono::Utc::now(),
            app_version: app.package_info().version.to_string(),
            os_version,
            model,
            brand,
            sent_at: None,
        };
        *state.mac_check.lock().unwrap_or_else(|p| p.into_inner()) = Some(report.clone());
        Ok(report)
    }
}

/// Setup & health › the diagnostic report (both platforms): the Ready check, screen-sharing privacy and the last Share
/// Check, the shortcuts and the versions, as plain text with no secrets, audio or transcripts.
#[tauri::command]
pub fn diagnostic_report(app: AppHandle) -> String {
    crate::diagnostics::report_text(&crate::diagnostics::gather(&app))
}

/// Setup & health › Copy the report.
#[tauri::command]
pub fn diagnostic_report_copy(app: AppHandle) -> AppResult<()> {
    use tauri_plugin_clipboard_manager::ClipboardExt;
    let text = crate::diagnostics::report_text(&crate::diagnostics::gather(&app));
    app.clipboard().write_text(text).map_err(|e| AppError::msg(e.to_string()))
}

/// A window's uncaught error (src/lib/errorReports.ts): its kind, its error's name and its stack's lines, sent as an error
/// report while Send error reports is on, in a build with a DSN (error_reports.rs). The window is the one Tauri says sent
/// it; nothing of the error's text is read. Nothing is answered.
#[tauri::command]
pub fn error_report(window: WebviewWindow, kind: String, name: String, stack: String) {
    crate::error_reports::report_window_error(&crate::error_reports::WindowError { kind, name, stack, window: window.label().to_owned() });
}

/// The last Mac check of this run, to show it again when the page opens.
#[tauri::command]
pub fn mac_check_last(state: State<'_, AppState>) -> Option<crate::mac_check::CheckReport> {
    state.mac_check.lock().unwrap_or_else(|p| p.into_inner()).clone()
}

/// Copy report: plain text with no names, no paths and no account.
#[tauri::command]
pub fn mac_check_copy(app: AppHandle) -> AppResult<()> {
    use tauri_plugin_clipboard_manager::ClipboardExt;
    let report = app.state::<AppState>().mac_check.lock().unwrap_or_else(|p| p.into_inner()).clone();
    let report = report.ok_or_else(|| AppError::msg("Run the check first."))?;
    app.clipboard().write_text(crate::mac_check::report_text(&report)).map_err(|e| AppError::msg(e.to_string()))
}

/// Send to my admin: `POST /api/devices/report`, only on this tap. Returns when it was sent.
#[tauri::command]
pub async fn mac_check_send(app: AppHandle) -> AppResult<String> {
    let state = app.state::<AppState>();
    let report = state.mac_check.lock().unwrap_or_else(|p| p.into_inner()).clone();
    let report = report.ok_or_else(|| AppError::msg("Run the check first."))?;
    let api = state.api()?;
    let reported_at = api.device_report(&crate::net::models::DeviceReport::of_check(&report)).await?;
    // Remembered across restarts: the support form says this report goes with a message.
    if let Err(e) = crate::device_report::remember(&state.data_dir, &reported_at, state.owner()) {
        eprintln!("[echoledger] remembering the device report: {e}");
    }
    if let Some(last) = state.mac_check.lock().unwrap_or_else(|p| p.into_inner()).as_mut() {
        last.sent_at = Some(reported_at.clone());
    }
    Ok(reported_at)
}

/// Bookmarks the current recording now (B3); `tag` is one of the presets or none.
#[tauri::command]
pub fn mark_moment(app: AppHandle, tag: Option<String>, note: Option<String>) -> AppResult<crate::actions::MarkPayload> {
    crate::actions::mark_moment(&app, tag.as_deref(), note.as_deref())
}

/// Sets the tag (and optionally the note) of the latest bookmark: the pill's tag chips after a plain Mark.
#[tauri::command]
pub fn tag_last_mark(app: AppHandle, tag: Option<String>, note: Option<String>) -> AppResult<()> {
    if app.state::<AppState>().capture.tag_last_mark(Some(tag.as_deref().unwrap_or("")), note.as_deref()) {
        Ok(())
    } else {
        Err(AppError::msg("There is no bookmark to tag yet."))
    }
}

/// Removes the latest bookmark of the current recording (Undo on the pill).
#[tauri::command]
pub fn undo_mark(app: AppHandle) -> AppResult<()> {
    app.state::<AppState>().capture.undo_mark().map(|_| ()).ok_or_else(|| AppError::msg("There is no bookmark to undo."))
}

/// The bookmark tags offered during a call: the console's presets, else the defaults.
#[tauri::command]
pub fn marker_tags(state: State<'_, AppState>) -> Vec<String> {
    let config = state.server_config.lock().unwrap_or_else(|p| p.into_inner());
    crate::audio::notes::tag_presets(config.as_ref().and_then(|c| c.markers.as_ref()).map(|m| m.tags.as_slice()))
}

/// How unsure words appear in copied text (the server's `config.unsure`, defaults before the first config).
#[tauri::command]
pub fn unsure_markers(state: State<'_, AppState>) -> crate::net::models::UnsureConfig {
    let config = state.server_config.lock().unwrap_or_else(|p| p.into_inner());
    let mut unsure = config.as_ref().and_then(|c| c.unsure.clone()).unwrap_or_default();
    if unsure.note_text.is_empty() {
        unsure.note_text = crate::net::models::UnsureConfig::default().note_text;
    }
    unsure
}

#[tauri::command]
pub async fn resume_recording(app: AppHandle) -> AppResult<AppStatus> {
    crate::start_log::by(crate::start_log::StartedBy::Press, crate::actions::resume_recording(&app)).await?;
    Ok(status(&app))
}

#[tauri::command]
pub async fn cancel_recording(app: AppHandle) -> AppResult<AppStatus> {
    crate::actions::cancel_recording(&app, None).await?;
    Ok(status(&app))
}

/// The pill's own watchdog (it heard nothing from the recorder for 3 s while it showed a recording): the recording as
/// it stands, after the pill was closed if nothing records.
#[tauri::command]
pub fn pill_check(app: AppHandle) -> RecordingState {
    crate::actions::close_orphan_pill(&app);
    recording_state_now(&app)
}

#[tauri::command]
pub fn set_pill_hidden(app: AppHandle, hidden: bool) -> AppStatus {
    crate::actions::set_pill_hidden(&app, hidden);
    status(&app)
}

/// The pill's Hide from screen shares ›: the main window hidden from screen shares for one of the menus' times, or
/// shown in them again (`None`: Stop hiding), as the menu bar's and the tray's. The pill may call it (the other privacy
/// commands answer the main window only); a failure is said on the pill.
#[tauri::command]
pub fn pill_hide_from_shares(app: AppHandle, window: WebviewWindow, choice: Option<crate::privacy::share::HideFor>) -> AppResult<()> {
    if ![crate::overlay::PILL, crate::lifecycle::MAIN].contains(&window.label()) {
        return Err(AppError::msg("Only the recording controls can do that."));
    }
    match choice {
        Some(choice) => crate::privacy::hide_main(&app, choice).map(|_| ()),
        None => crate::privacy::show_main_in_shares(&app, None),
    }
}

/// A press on the pill's body moved 4 px: the system's drag while the press is held, then the drop (`overlay::drag`).
#[tauri::command]
pub async fn pill_drag(app: AppHandle, window: WebviewWindow) {
    crate::overlay::drag::start(&app, &window);
}

#[tauri::command]
pub fn pill_moved(app: AppHandle, window: WebviewWindow) -> AppResult<()> {
    let Some(position) = crate::overlay::pill_position(&window) else { return Ok(()) };
    let settings = app.state::<AppState>().update_settings(|s| s.pill_position = Some(position))?;
    let _ = app.emit("settings:changed", &settings);
    Ok(())
}

#[tauri::command]
pub fn recording_state(app: AppHandle) -> RecordingState {
    recording_state_now(&app)
}

#[tauri::command]
pub fn pending_list(app: AppHandle) -> Vec<PendingItem> {
    crate::actions::pending_items(&app)
}

#[tauri::command]
pub async fn pending_keep(app: AppHandle, id: String) -> AppResult<()> {
    crate::actions::keep_decision(&app, &id)
}

/// "Save audio" on a waiting call: kept and uploaded as audio only, not transcribed (contract 1.8.0-e); it lands in
/// "Not transcribed", where "Transcribe" starts its transcript later.
#[tauri::command]
pub async fn pending_keep_audio(app: AppHandle, id: String) -> AppResult<()> {
    crate::actions::keep_decision_audio(&app, &id)
}

#[tauri::command]
pub async fn pending_discard(app: AppHandle, id: String) -> AppResult<()> {
    crate::actions::discard_decision(&app, &id)
}

/// Discard on the after-call chip: one click, so the files stay until its Undo time is over.
#[tauri::command]
pub fn after_call_discard(app: AppHandle, id: String) -> AppResult<()> {
    crate::actions::discard_from_chip(&app, &id)
}

/// Undo on "Deleted": the call is back on its card.
#[tauri::command]
pub fn after_call_discard_undo(app: AppHandle, id: String) -> AppResult<()> {
    crate::actions::call_undo(&app, &id)
}

/// The card's answer: `transcribe`, `audio` (its ×, Esc or a swipe: Save audio only) or `delete`. Applied once the
/// confirmation's 5 s are over.
#[tauri::command]
pub fn call_card_answer(app: AppHandle, id: String, choice: crate::after_call::CallChoice) -> AppResult<()> {
    crate::actions::card_answer(&app, &id, choice)
}

/// The waiting list's Delete / Delete all: gone from the list now, the files only once "Deleted · Undo" has had its time.
#[tauri::command]
pub fn pending_delete(app: AppHandle, ids: Vec<String>) -> AppResult<usize> {
    crate::actions::pending_delete(&app, &ids)
}

/// Undo on the waiting list's "Deleted · Undo": the recordings are back in the list.
#[tauri::command]
pub fn pending_delete_undo(app: AppHandle, ids: Vec<String>) -> AppResult<usize> {
    crate::actions::pending_delete_undo(&app, &ids)
}

/// Undo on any confirmation: the call is back on its card, nothing was uploaded or deleted.
#[tauri::command]
pub fn call_undo(app: AppHandle, id: String) -> AppResult<()> {
    crate::actions::call_undo(&app, &id)
}

/// The mouse over the Undo confirmation or the grouped card, or off it: its time held, then counting on (`actions`).
#[tauri::command]
pub fn call_undo_hover(app: AppHandle, over: bool) -> AppResult<()> {
    crate::actions::undo_hover(&app, over)
}

/// The mouse over the small after-call card (`over`) or off it: its 8 s stop while it is over it.
#[tauri::command]
pub fn call_card_hover(app: AppHandle, id: String, over: bool) -> AppResult<()> {
    crate::actions::card_hover(&app, &id, over)
}

/// The small after-call card drew `needed` CSS px in a view `view` tall (Urdu, a larger text size): its window grows to
/// hold it. Async: the window's size is set on the main thread.
#[tauri::command]
pub async fn call_card_fit(app: AppHandle, needed: f64, view: f64) -> AppResult<()> {
    crate::overlay::fit_review_to(&app, needed, view);
    Ok(())
}

/// The Live Assist card's page says how tall its card needs to be (`needed` CSS px of a view `view` tall; `menu`: ⋯ open)
/// in `session`'s call (none: no call), with screen help showing an answer or not: its window follows it
/// (`overlay::follow`). Async: the window's size is set on the main thread.
#[tauri::command]
pub async fn assist_card_fit(app: AppHandle, needed: f64, menu: Option<f64>, view: f64, session: Option<String>, screen_answer: Option<bool>) -> AppResult<()> {
    crate::overlay::follow::card_needs(&app, needed, menu, view, session.as_deref(), screen_answer.unwrap_or(false));
    Ok(())
}

/// Transcribe on "Saved as audio".
#[tauri::command]
pub fn call_done_transcribe(app: AppHandle, id: String) -> AppResult<()> {
    crate::actions::done_transcribe(&app, &id)
}

/// "Always do this?" › Yes: After each call becomes `value`.
#[tauri::command]
pub fn call_always(app: AppHandle, id: String, value: crate::settings::AfterEachCall) -> AppResult<()> {
    crate::actions::call_always(&app, &id, value)
}

/// The grouped card: Review (the Library) or × (`review: false`).
#[tauri::command]
pub fn call_group_close(app: AppHandle, review: bool) {
    if review { crate::actions::group_review(&app) } else { crate::actions::group_close(&app) }
}

/// The pill page opens or closes the call choice's menu or the start banner: its window grows for it (this returns once
/// it has, so the page draws the menu into the room it needs) and shrinks back after.
/// `warning`: a warning row (the other side not being recorded) shows under the pill as well.
#[tauri::command]
pub async fn pill_expanded(app: AppHandle, expanded: bool, warning: Option<bool>) -> Option<crate::overlay::geometry::PillAnchor> {
    crate::overlay::set_pill_expanded(&app, expanded, warning.unwrap_or(false))
}

/// The pill's controls show or hide, however they opened: Esc closes them while they show. Plain: it only stores a flag.
#[tauri::command]
pub fn pill_controls(open: bool) {
    crate::overlay::set_pill_controls(open);
}

/// Where the pill opens towards (asked when the pointer comes onto it, before it opens): its menu over it when it is
/// low on the screen, its controls growing towards the middle.
#[tauri::command]
pub async fn pill_anchor(app: AppHandle) -> Option<crate::overlay::geometry::PillAnchor> {
    crate::overlay::pill_anchor_now(&app)
}

/// The pill page names the shapes it draws on the material (the pill, its open menu, a notice row) in its CSS pixels,
/// with its viewport's size. Answers `hud` (a Mac: the HUD material is under them; Windows 11: the system's blur) or
/// `solid` (Reduce transparency or Transparency effects off, Windows 10, any window but the pill's, or no answer: the
/// page draws its dark surface). PILL-07, docs/v2/pill.md.
#[tauri::command]
pub async fn pill_material(window: WebviewWindow, shapes: Vec<crate::overlay::hud::Shape>, viewport: (f64, f64)) -> String {
    crate::overlay::hud::apply(&window, shapes, viewport).await.to_string()
}

/// The pill's menu during a call: `transcribe` (Transcribe this call), `audio` (Save audio only) or `delete` (Stop and
/// delete; also the start banner's Don't record).
#[tauri::command]
pub async fn call_choice(app: AppHandle, choice: crate::after_call::CallChoice) -> AppResult<AppStatus> {
    crate::actions::call_choice_now(&app, choice).await?;
    Ok(status(&app))
}

#[tauri::command]
pub fn pending_rename(app: AppHandle, id: String, title: String) -> AppResult<PendingItem> {
    crate::actions::pending_rename(&app, &id, &title)
}

/// The language chip of a waiting recording (the waiting list): Keep transcribes in it.
#[tauri::command]
pub fn pending_set_language(app: AppHandle, id: String, language: Option<String>) -> AppResult<PendingItem> {
    crate::actions::pending_set_language(&app, &id, language)
}

/// The language chip on the pill: live captions reconnect in it, and Keep transcribes in it.
#[tauri::command]
pub async fn set_recording_language(app: AppHandle, language: Option<String>) -> AppResult<()> {
    crate::actions::set_recording_language(&app, language).await
}

#[tauri::command]
pub async fn pending_assign_client(app: AppHandle, id: String, client_id: Option<String>) -> AppResult<PendingItem> {
    crate::actions::pending_assign_client(&app, &id, client_id).await
}

#[tauri::command]
pub async fn pending_open(app: AppHandle, id: String, rename: bool) -> AppResult<()> {
    crate::actions::pending_open(&app, &id, rename)
}

/// What the after-call window shows now (its page reads this when it starts, then follows `aftercall:state`).
#[tauri::command]
pub fn after_call_state(app: AppHandle) -> crate::after_call::AfterCallState {
    // As `refresh_after_call` shows it: the small card's look, and nothing that went in a notification instead.
    crate::after_call_card::window_state(&app, crate::actions::after_call_state(&app))
}

/// Undo on the "Saved" toast: the recording goes, from this computer or (once uploaded) to Trash.
#[tauri::command]
pub async fn saved_undo(app: AppHandle, id: String) -> AppResult<()> {
    crate::actions::undo_saved(&app, &id).await?;
    crate::actions::emit_status(&app);
    Ok(())
}

/// Short or silent automatic calls skipped in the last 24 hours (Activity's "Skipped 3 short calls"), newest first.
#[tauri::command]
pub fn skipped_list(app: AppHandle) -> Vec<crate::skipped::SkippedItem> {
    crate::actions::skipped_items(&app)
}

/// The server sessions of recordings recovered after a restart (the Library's and Activity's "Recovered" mark).
#[tauri::command]
pub fn recovered_sessions(app: AppHandle) -> Vec<String> {
    crate::recovered::sessions(&app.state::<crate::AppState>().data_dir)
}

/// Restore on the skipped line: the call is kept and uploaded like any other.
#[tauri::command]
pub fn skipped_restore(app: AppHandle, id: String) -> AppResult<()> {
    crate::actions::restore_skipped(&app, &id)
}

// ---- Live Translate (v1.3, plan B6) ---------------------------------------------------------------------------------

/// The apps playing sound now, to pick one for Live Translate.
#[tauri::command]
pub fn translate_apps() -> AppResult<Vec<crate::translate::TranslateApp>> {
    crate::translate::apps().map_err(AppError::Message)
}

/// Whether Live Translate can start on this computer, and why not: `platform` (a Mac, for now) or `plan`.
#[tauri::command]
pub fn live_translate_status(state: State<'_, AppState>) -> crate::translate::Availability {
    crate::translate::availability(crate::translate::platform_supported(), state.plan_info().live_translate)
}

/// What Live Translate shows now (null when it is off).
#[tauri::command]
pub fn translate_status() -> Option<crate::translate::Feed> {
    crate::translate::current_feed()
}

/// Starts Game or Watch translate for one app: a 10-minute Soniox key from the server, the app's own sound, and the
/// click-through overlay. Returns the hotkeys another app already holds (empty when both are ours).
#[tauri::command]
pub async fn translate_start(app: AppHandle, state: State<'_, AppState>, request: crate::translate::StartRequest) -> AppResult<Vec<String>> {
    let crate::translate::StartRequest { pid, name, mode, target, hints, speed } = request;
    if !crate::translate::platform_supported() {
        return Err(AppError::msg(crate::translate::PLATFORM_TEXT));
    }
    if !state.plan_info().live_translate {
        return Err(AppError::Message(crate::plan::feature_text(Some("live_translate"))));
    }
    // The client and the sign-in it is, together: every key is that sign-in's account's. A sign-in or sign-out stops the
    // session, and no key is asked for as the sign-in before.
    let (api, sign_in) = state.api_signed_in()?;
    let number = sign_in.number;
    let here = app.clone();
    let fetch = crate::translate::asking_in(number, move || here.state::<AppState>().sign_in_number(), move || {
        let (api, target, hints) = (api.clone(), target.clone(), hints.clone());
        async move { api.live_translate_token(mode.key(), &target, &hints).await.map_err(|e| e.to_string()) }
    });
    // The window a Stop just closed is waited for: the new session gets its own.
    crate::translate::wait_closed(&app).await.map_err(AppError::Message)?;
    // Built on a blocking thread: the build waits for the main thread to make its webview, never on an async worker.
    let builder = app.clone();
    let watch = mode == crate::translate::Mode::Watch;
    tauri::async_runtime::spawn_blocking(move || crate::overlay::create_translate_window(&builder, watch))
        .await
        .map_err(|e| AppError::Message(e.to_string()))?
        .map_err(|e| AppError::Message(e.to_string()))?;
    // Someone signed in or out while it waited: it does not start as the sign-in before (its window goes).
    if state.sign_in_number() != number {
        crate::translate::stop(&app);
        return Err(AppError::msg(crate::translate::SIGNED_IN_SINCE));
    }
    crate::translate::start(app.clone(), pid, name, mode, speed, sign_in, fetch).map_err(AppError::Message)?;
    // Or just as it registered, its stop coming before there was a session to stop: stopped now.
    if state.sign_in_number() != number {
        crate::translate::stop(&app);
        crate::actions::emit_status(&app);
        return Err(AppError::msg(crate::translate::SIGNED_IN_SINCE));
    }
    let taken = crate::translate::register_hotkeys(&app);
    // The tray says it is listening (with Stop) for as long as it does.
    crate::actions::emit_status(&app);
    Ok(taken)
}

#[tauri::command]
pub fn translate_stop(app: AppHandle) {
    crate::translate::stop(&app);
    crate::actions::emit_status(&app);
}

/// Edit (move the overlay with the mouse) or lock it again (click-through), like Ctrl+Shift+T.
#[tauri::command]
pub fn translate_toggle_lock(app: AppHandle) {
    crate::translate::toggle_lock(&app);
}

// ---- Screen-share privacy (v1.8.1) -------------------------------------------------------------------------------------

/// The privacy badge and Settings → Screen-share privacy. Asynchronous: every badge asks again on each change, and the
/// status reads files and the system, which never happens on the main thread.
#[tauri::command]
pub async fn privacy_status(app: AppHandle) -> crate::privacy::check::PrivacyStatus {
    crate::privacy::check::status(&app)
}

/// "Check screen-share privacy" now (Settings, onboarding). Only the main window: the result carries a picture of the
/// whole screen.
#[tauri::command]
pub async fn share_check_run(app: AppHandle, window: WebviewWindow, why: Option<crate::privacy::check::Why>) -> AppResult<crate::privacy::check::View> {
    crate::privacy::from_main_window(window.label())?;
    crate::privacy::check::run(&app, why.unwrap_or(crate::privacy::check::Why::Asked)).await
}

/// The check's test and control windows say they have drawn (any other page saying so is not counted).
#[tauri::command]
pub fn share_check_drawn(window: WebviewWindow) {
    if ![crate::privacy::CHECK_TEST, crate::privacy::CHECK_CONTROL].contains(&window.label()) {
        return;
    }
    let app = window.app_handle();
    let privacy = app.state::<crate::privacy::Privacy>();
    privacy.drawn_labels.lock().unwrap_or_else(|p| p.into_inner()).insert(window.label().to_string());
    privacy.drawn.notify_waiters();
}

/// The guided test's big card (Mac). A sync command runs on the main thread, where building a window deadlocks on
/// Windows (WebView2), so it opens on a Mac only.
#[tauri::command]
pub fn share_check_card(app: AppHandle, window: WebviewWindow, open: bool) -> AppResult<()> {
    crate::privacy::from_main_window(window.label())?;
    if !open {
        crate::privacy::check::guided_close(&app);
        return Ok(());
    }
    crate::privacy::check::guided_here(cfg!(target_os = "macos"))?;
    crate::privacy::check::guided_open(&app)
}

/// "I can see it" (`visible`) or "I can't see it" for a meeting app.
#[tauri::command]
pub fn share_check_answer(app: AppHandle, window: WebviewWindow, meeting_app: crate::privacy::apps::MeetingApp, visible: bool) -> AppResult<crate::privacy::check::PrivacyStatus> {
    crate::privacy::from_main_window(window.label())?;
    crate::privacy::check::guided_answer(&app, meeting_app, visible)?;
    Ok(crate::privacy::check::status(&app))
}

/// The tray's demo from Settings: `minutes` > 0 starts it, 0 ends it.
#[tauri::command]
pub fn privacy_show_in_shares(app: AppHandle, window: WebviewWindow, minutes: u64) -> AppResult<()> {
    crate::privacy::from_main_window(window.label())?;
    if minutes == 0 {
        crate::privacy::end_demo(&app);
    } else {
        crate::privacy::show_in_shares_for(&app, std::time::Duration::from_secs(minutes.min(10) * 60));
    }
    Ok(())
}

/// Whether EchoLedger's windows are off the screen now (their pages draw nothing then).
#[tauri::command]
pub fn privacy_concealed(app: AppHandle) -> bool {
    app.state::<crate::privacy::Privacy>().concealed()
}

/// "Hide EchoLedger windows" from the main window.
#[tauri::command]
pub fn privacy_hide_all(app: AppHandle, window: WebviewWindow) -> AppResult<()> {
    crate::privacy::from_main_window(window.label())?;
    crate::privacy::toggle_hide_all(&app);
    Ok(())
}

/// Settings › Screen-share privacy: "Hide EchoLedger windows" (`hidden`) or "Show EchoLedger windows".
#[tauri::command]
pub fn privacy_set_hidden(app: AppHandle, window: WebviewWindow, hidden: bool) -> AppResult<()> {
    crate::privacy::from_main_window(window.label())?;
    if hidden {
        crate::privacy::set_hidden(&app, crate::privacy::HideReason::Person, true);
    } else {
        crate::privacy::show_windows(&app);
    }
    Ok(())
}

/// "Hide again" (Windows): after something else on the computer changed an EchoLedger window's capture flag, the person
/// sets every flag again. Only the main window's privacy page asks.
#[tauri::command]
pub fn privacy_hide_again(app: AppHandle, window: WebviewWindow) -> AppResult<()> {
    crate::privacy::from_main_window(window.label())?;
    crate::privacy::hide_again(&app);
    Ok(())
}

/// A tap on the privacy badge: Share Check in the main window.
#[tauri::command]
pub fn privacy_open_check(app: AppHandle) {
    crate::actions::open_settings(&app, "share_privacy.check");
}

/// A window's "Set for your account · Change" (V23-11): Settings › Screen-share privacy, at the account's switch.
#[tauri::command]
pub fn privacy_open_share_settings(app: AppHandle) {
    crate::actions::open_settings(&app, "share_privacy.calls");
}

/// "Copy diagnostics" on the privacy page: the text to copy (nothing is sent). Only the main window.
#[tauri::command]
pub async fn privacy_diagnostics(app: AppHandle, window: WebviewWindow) -> AppResult<String> {
    crate::privacy::from_main_window(window.label())?;
    Ok(crate::privacy::check::diagnostics_text(&app))
}

/// "Hide from screen shares" for the main window, until the time chosen (Settings, the one-time notice). Only the main
/// window asks.
#[tauri::command]
pub fn privacy_main_hide(app: AppHandle, window: WebviewWindow, choice: crate::privacy::share::HideFor) -> AppResult<crate::privacy::check::PrivacyStatus> {
    crate::privacy::from_main_window(window.label())?;
    crate::privacy::hide_main(&app, choice)?;
    Ok(crate::privacy::check::status(&app))
}

/// "Show now": the main window is in screen shares again.
#[tauri::command]
pub fn privacy_main_show(app: AppHandle, window: WebviewWindow) -> AppResult<crate::privacy::check::PrivacyStatus> {
    crate::privacy::from_main_window(window.label())?;
    crate::privacy::show_main_in_shares(&app, None)?;
    Ok(crate::privacy::check::status(&app))
}

/// One of the four windows' toggle and line: the window's real state, read back from the system. A window asks about
/// itself; the main window asks about itself or names the one it means (Settings).
#[tauri::command]
pub async fn privacy_window_share(app: AppHandle, window: WebviewWindow, which: Option<crate::privacy::share::Pinned>) -> AppResult<crate::privacy::WindowShareView> {
    let which = pinned_for(window.label(), which)?;
    Ok(crate::privacy::window_share_now(&app, which).await)
}

/// One of the four windows' toggle: shown in or hidden from screen shares, kept until the person changes it. From that
/// window itself, or from the main window (its own toggle, Settings). No other window.
#[tauri::command]
pub async fn privacy_window_share_set(app: AppHandle, window: WebviewWindow, which: Option<crate::privacy::share::Pinned>, shown: bool) -> AppResult<crate::privacy::WindowShareView> {
    let which = pinned_for_set(window.label(), which, shown, crate::privacy::privacy_v2(&app))?;
    crate::privacy::set_shown_in_shares(&app, which, shown)?;
    Ok(crate::privacy::window_share_now(&app, which).await)
}

/// Which window a per-window toggle is about (pure): a window with a toggle about itself; the main window about itself or
/// the one it names (Settings); any other window, or a window naming another, is refused.
pub fn pinned_for(label: &str, which: Option<crate::privacy::share::Pinned>) -> AppResult<crate::privacy::share::Pinned> {
    use crate::privacy::share::Pinned;
    match (Pinned::of_label(label), which) {
        (Some(Pinned::Main), asked) => Ok(asked.unwrap_or(Pinned::Main)),
        (Some(own), None) => Ok(own),
        (Some(own), Some(asked)) if own == asked => Ok(own),
        _ => Err(AppError::msg("Only that window, or EchoLedger's main window, can change this.")),
    }
}

/// Which window a per-window toggle changes (pure): as [`pinned_for`], and showing only from that window itself unless
/// `v2` (`ca_privacy_v2`: Settings has the same switches as the windows). Without it the main window may hide the card
/// or the captions again, never show them.
pub fn pinned_for_set(label: &str, which: Option<crate::privacy::share::Pinned>, shown: bool, v2: bool) -> AppResult<crate::privacy::share::Pinned> {
    let pinned = pinned_for(label, which)?;
    if shown && !v2 && crate::privacy::share::Pinned::of_label(label) != Some(pinned) {
        return Err(AppError::msg("Show it in screen shares from its own badge, on that window."));
    }
    Ok(pinned)
}

/// CA-A5: whether the card shows the Mac tip for this Live Assist session (true once per session, whichever card window
/// asks). Only the card itself.
#[tauri::command]
pub fn privacy_share_tip_once(window: WebviewWindow, app: AppHandle, session: String) -> AppResult<bool> {
    if window.label() != crate::privacy::ASSIST {
        return Err(AppError::msg(crate::words::named("Only the Call Assistant card can ask this.")));
    }
    Ok(app.state::<crate::privacy::Privacy>().share_tip_once(&session))
}

/// The one-time line after "Private during calls" was turned on for this person (V23-11) was closed. Only the main
/// window asks.
#[tauri::command]
pub fn private_calls_notice_dismiss(app: AppHandle, window: WebviewWindow) -> AppResult<()> {
    crate::privacy::from_main_window(window.label())?;
    app.state::<AppState>().update_settings(|s| s.private_calls_notice = false)?;
    crate::actions::emit_status(&app);
    Ok(())
}

/// The one-time notice ("EchoLedger now shows in screen shares unless you hide it.") was closed. Only the main window.
#[tauri::command]
pub fn share_notice_dismiss(app: AppHandle, window: WebviewWindow) -> AppResult<()> {
    crate::privacy::from_main_window(window.label())?;
    crate::privacy::dismiss_share_notice(&app)
}

/// Moves the floating windows to the display that isn't the main one (so the main one can be shared).
#[tauri::command]
pub fn privacy_move_to_other_display(app: AppHandle, window: WebviewWindow) -> AppResult<()> {
    crate::privacy::from_main_window(window.label())?;
    crate::overlay::move_to_other_display(&app).map_err(AppError::msg)
}
